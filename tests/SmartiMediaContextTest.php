<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3));
require 'lib/vendor/autoload.php';
require 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once __DIR__ . '/../providers/SmartiMediaContext.php';
require_once __DIR__ . '/../providers/SmartiVideoSampler.php';
require_once __DIR__ . '/../providers/SmartiRest.php';

use LiveHelperChatExtension\lhctelegram\providers\SmartiMediaContext;
use LiveHelperChatExtension\lhctelegram\providers\SmartiRest;

function verifyMedia($pass, string $message): void {
    if (!$pass) throw new RuntimeException($message);
}

$db = ezcDbInstance::get();
$db->beginTransaction();
$paths = [];
try {
    $chat = new erLhcoreClassModelChat();
    $chat->gbot_id = 121; $chat->dep_id = 4; $chat->status = 5;
    $chat->nick = 'Synthetic media context'; $chat->hash = sha1(random_bytes(24)); $chat->time = time();
    $chat->chat_variables = '{"pd_consent":"1"}';
    $chat->saveThis();
    $makeFile = function (string $content, string $caption, int $chatId, string $type = 'image/webp') use (&$paths) {
        $path = tempnam(sys_get_temp_dir(), 'smarti-media-');
        $paths[] = $path; file_put_contents($path, $content);
        $file = new erLhcoreClassModelChatFile();
        $file->chat_id = $chatId; $file->user_id = 0; $file->name = basename($path);
        $file->file_path = dirname($path) . '/'; $file->upload_name = 'synthetic.webp';
        $file->size = strlen($content); $file->type = $type; $file->extension = 'webp';
        $file->date = time(); $file->caption_ocr = $caption; $file->saveThis();
        return $file;
    };
    $mark = fn($file) => '[file=' . $file->id . '_' . $file->security_hash . ']';
    $message = function (int $user, string $text) use ($chat) {
        $m = new erLhcoreClassModelmsg(); $m->chat_id = $chat->id; $m->user_id = $user;
        $m->time = time(); $m->msg = $text; $m->meta_msg = '{}'; $m->saveThis();
        return $m;
    };
    $first = $makeFile('fixture-first', 'MUCAR BT200', (int)$chat->id);
    $second = $makeFile('fixture-second', 'Экран ошибки', (int)$chat->id);
    $video = $makeFile('fixture-video', '', (int)$chat->id, 'video/mp4');
    $foreign = $makeFile('fixture-foreign', 'foreign caption', (int)$chat->id + 1);
    $photo = $message(0, $mark($video) . "\n" . $mark($first) . "\n" . $mark($second) . "\n" . $mark($foreign) . "\n" . '[file=' . $first->id . '_' . str_repeat('0', 32) . ']');
    $body = json_encode(['contents'=>[['role'=>'user','parts'=>[['text'=>'Что здесь?'], ['inlineData'=>['mimeType'=>'image/webp','data'=>base64_encode('fixture-first')]]]]]]);
    $result = SmartiMediaContext::augment($body, $chat, (int)$photo->id, 40);
    verifyMedia($result['captions'] === 2 && $result['images'] === 1, 'Album retains all descriptions, sends second image and deduplicates first');
    $decoded = json_decode($result['body'], true);
    verifyMedia($decoded['contents'][0]['parts'][3]['inlineData']['data'] === base64_encode('fixture-second'), 'Second image survives a video-first album');
    verifyMedia(!str_contains($result['body'], 'foreign caption') && !str_contains($result['body'], base64_encode('fixture-foreign')), 'Foreign chat files are excluded');

    $message(-2, 'Какой вопрос?');
    $question = $message(0, 'Такой есть у вас?');
    $textOnly = '{"contents":[{"role":"user","parts":[{"text":"Такой есть у вас?"}]}]}';
    $history = SmartiMediaContext::augment($textOnly, $chat, (int)$question->id, 20);
    verifyMedia($history['captions'] === 2 && $history['images'] === 0 && str_contains($history['body'], 'MUCAR BT200'), 'Follow-up receives earlier recognized model without resending originals');

    $uncaptioned = $makeFile('fixture-pending', '', (int)$chat->id);
    $pending = $message(0, $mark($uncaptioned));
    $message(-2, 'Уточните вопрос');
    $afterPending = $message(0, 'Что на фото?');
    $fallback = SmartiMediaContext::augment($textOnly, $chat, (int)$afterPending->id, 20);
    verifyMedia($fallback['images'] === 1 && str_contains($fallback['body'], base64_encode('fixture-pending')), 'Recent original survives asynchronous OCR lag');
    verifyMedia(!str_contains(SmartiMediaContext::augment($textOnly, $chat, (int)$question->id, 20)['body'], base64_encode('fixture-pending')), 'Future attachment excluded at snapshot cutoff');
    $chat->last_msg_id = $pending->id;
    $method = ['id'=>'followupMethod1'];
    SmartiRest::beforeRequest(['restapi'=>(object)['id'=>104], 'method'=>&$method, 'params'=>[]]);
    $curl = curl_init();
    SmartiRest::sending(['method_settings'=>$method, 'params_customer'=>['chat'=>$chat, 'msg'=>$pending, 'action'=>['content'=>[]]], 'params_request'=>['body'=>$textOnly], 'ch'=>$curl]);
    curl_close($curl);
    verifyMedia($method['_smarti_trace']->media_context['images'] === 1, 'REST hook applies context to actual curl request handle without sending it');

    $chat->chat_variables_array = ['pd_consent'=>''];
    verifyMedia(SmartiMediaContext::augment($textOnly, $chat, (int)$afterPending->id, 20) === null, 'Consent required');
    $chat->chat_variables_array = ['pd_consent'=>'1']; $chat->dep_id = 6;
    verifyMedia(SmartiMediaContext::augment($textOnly, $chat, (int)$afterPending->id, 20) === null, 'Partner department excluded');
    echo "Smarti media context: album, historical model, OCR lag, cutoff, dedupe, scope and REST hook passed.\n";
} finally {
    $db->rollback();
    foreach ($paths as $path) unlink($path);
}
