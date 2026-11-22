<?php

use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator as Operator;
use Longman\TelegramBot\Request;
use Longman\TelegramBot\Telegram;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(dirname(__DIR__, 3));
require_once __DIR__ . '/../../../lib/vendor/autoload.php';
require_once __DIR__ . '/../bootstrap/bootstrap.php';
require_once __DIR__ . '/../providers/TelegramLiveHelperChatOperator.php';

// Exercise failure paths without writing simulated incidents to the LHC audit log.
class TelegramPhotoRecoveryTestLog
{
    const SUCCESS_AUDIT = 0;
    public static function write(...$args) {}
}
class_alias(TelegramPhotoRecoveryTestLog::class, 'erLhcoreClassLog');
class_alias(TelegramPhotoRecoveryTestLog::class, 'ezcLog');


function checkPhotoRecovery($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

new Telegram('123456:ABC-DEF1234ghIkl-zyx57W2v1u123ew11', 'contract_bot');
$topic = (object)['id' => 1, 'bot' => (object)['group_chat_id' => -100], 'tchat_id' => 77];
$path = tempnam(sys_get_temp_dir(), 'tg_photo_');
$bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC');
file_put_contents($path, $bytes);
$file = (object)['file_path_server' => $path, 'extension' => 'png', 'upload_name' => 'fixture.png',
    'id' => 1, 'hash' => 'fixture', 'security_hash' => 'fixture', 'type' => 'image/png'];

$accepted = ['ok' => true, 'result' => ['message_id' => 901, 'date' => 1, 'chat' => ['id' => -100]]];
$rejected = ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: IMAGE_PROCESS_FAILED'];
$otherError = ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'];
$ambiguous = ['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway'];
$cases = [
    [[$accepted], ['sendPhoto']],
    [[$rejected, $accepted], ['sendPhoto', 'sendDocument']],
    [[$ambiguous, $accepted], ['sendPhoto', 'sendMessage']],
    [[null, $accepted], ['sendPhoto', 'sendMessage']],
    [[$otherError, $accepted], ['sendPhoto', 'sendMessage']],
    [[$rejected, $otherError, $accepted], ['sendPhoto', 'sendDocument', 'sendMessage']],
];

try {
    foreach ($cases as [$responses, $expectedMethods]) {
        $methods = [];
        $bodies = [];
        $handler = function ($request) use (&$responses, &$methods, &$bodies) {
            $methods[] = basename($request->getUri()->getPath());
            $bodies[] = (string)$request->getBody();
            $response = array_shift($responses);
            if ($response === null) {
                return Create::rejectionFor(new GuzzleHttp\Exception\ConnectException('Simulated timeout', $request));
            }
            return Create::promiseFor(new Response($response['error_code'] ?? 200, [], json_encode($response)));
        };
        Request::setClient(new Client(['handler' => $handler]));
        $id = Operator::sendTelegramChatFile($topic, $file, 'sample caption', true, ['reply_to_message_id' => 17]);
        checkPhotoRecovery($id === 901 && $methods === $expectedMethods, 'Unexpected delivery sequence: ' . implode(', ', $methods));
        if (in_array('sendDocument', $methods, true)) {
            $body = $bodies[1];
            checkPhotoRecovery(strpos($body, 'name="document"; filename="fixture.png"') !== false
                && strpos($body, 'name="photo"') === false && strpos($body, $bytes) !== false, 'Expected original document bytes and filename');
            foreach (['caption' => 'sample caption', 'chat_id' => '-100', 'message_thread_id' => '77',
                'disable_notification' => '1', 'disable_content_type_detection' => '1', 'reply_parameters' => '{"message_id":17}'] as $field => $value) {
                $part = 'name="' . $field . '"' . "\r\nContent-Length: " . strlen($value) . "\r\n\r\n" . $value . "\r\n";
                checkPhotoRecovery(strpos($body, $part) !== false, 'Missing document field ' . $field);
            }
        }
    }
} finally {
    unlink($path);
}

echo "Telegram photo recovery tests: OK\n";
