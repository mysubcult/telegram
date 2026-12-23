<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3));
require 'lib/vendor/autoload.php';
require 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');

function expectOga($result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

$db = ezcDbInstance::get();
$dispatcher = erLhcoreClassChatEventDispatcher::getInstance();
$dispatcher->webhooksSet = true;
$dispatcher->globalListenersSet = true;
// Only fixtures are written. Trigger definitions and the REST history template come from the installed bot.
foreach (['lh_chat','lh_msg','lh_chat_file'] as $table) {
    $schema = $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
    $db->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $schema));
}
expectOga(erLhcoreClassChatWebhookIncoming::getExtensionByMime('oga', true) === 'audio/ogg', 'Missing OGA MIME alias');
expectOga(erLhcoreClassChatWebhookIncoming::getExtensionByMime('audio/ogg') === 'ogg', 'Canonical Ogg extension changed');

// 50 ms of silence, mono Ogg Opus. Optionally pipe a longer synthetic OGA into the test.
$bytes = stream_isatty(STDIN) ? '' : stream_get_contents(STDIN);
if ($bytes === '') {
    $bytes = base64_decode('T2dnUwACAAAAAAAAAACgli21AAAAANNnsj0BE09wdXNIZWFkAQE4AYA+AAAAAABPZ2dTAAAAAAAAAAAAAKCWLbUBAAAANearYwE+T3B1c1RhZ3MNAAAATGF2ZjYwLjE2LjEwMAEAAAAdAAAAZW5jb2Rlcj1MYXZjNjAuMzEuMTAyIGxpYm9wdXNPZ2dTAASYCgAAAAAAAKCWLbUCAAAApml3CwMDAwO4//64//64//4=', true);
}
expectOga((new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) === 'audio/ogg', 'Fixture must contain genuine Ogg audio');
$path = tempnam(sys_get_temp_dir(), 'smarti-oga-');
try {
    file_put_contents($path, $bytes);
    $triggers = [];
    $steps = [];
    foreach ([2033, 2034, 2035, 2069, 2086, 2087, 2089, 2090, 2164] as $id) {
        $triggers[$id] = erLhcoreClassModelGenericBotTrigger::fetch($id);
        $steps[$id] = array_column($triggers[$id]->actions_front, null, '_id');
    }
    $rest = erLhcoreClassModelGenericBotRestAPI::fetch(104);
    $methods = array_column($rest->configuration_array['parameters'], null, 'id');
    foreach ([false, true] as $consented) {
        $chat = new erLhcoreClassModelChat();
        $chat->dep_id = 4;
        $chat->gbot_id = 121;
        $chat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
        $chat->nick = 'Synthetic OGA';
        $chat->time = time();
        $chat->hash = sha1(random_bytes(20));
        $chat->chat_variables = json_encode(['pd_consent' => $consented ? '1' : '']);
        $chat->saveThis();
        $file = new erLhcoreClassModelChatFile();
        $file->chat_id = $chat->id;
        $file->file_path = dirname($path).'/';
        $file->name = basename($path);
        $file->upload_name = 'voice.oga';
        $file->extension = 'oga';
        $file->type = 'audio/ogg';
        $file->size = strlen($bytes);
        $file->date = time();
        $file->user_id = 0;
        $file->saveThis();
        $msg = new erLhcoreClassModelmsg();
        $msg->chat_id = $chat->id;
        $msg->user_id = 0;
        $msg->time = time();
        $msg->msg = '[file='.$file->id.'_'.$file->security_hash.']';
        if ($consented) {
            $msg->msg = 'Synthetic voice caption';
            $msg->meta_msg = json_encode(['content' => ['attachements' => [['id' => $file->id, 'security_hash' => $file->security_hash]]]]);
        }
        $msg->saveThis();
        $params = ['chat' => $chat, 'msg' => $msg, 'override_nick' => 'Synthetic'];
        $route = static function (int $id, string $step) use ($chat, $params, $steps, $triggers): int {
            $result = erLhcoreClassGenericBotActionConditions::process($chat, $steps[$id][$step], $triggers[$id], $params);
            return (int)($result['trigger_id'] ?? 0);
        };
        $gate = $route(2033, 'pdGate');
        if ($consented) {
            expectOga($gate === 0 && $route(2033, 'pRe_LqZjE') === 2034, 'Consented OGA missed the media branch');
            erLhcoreClassGenericBotActionText::process($chat, $steps[2034]['geminiMultimodalInput'], $triggers[2034], $params);
            $restTrigger = (int)$steps[2034]['geminiMultimodalCallAI']['content']['payload'];
            expectOga($restTrigger === 2069, 'Media branch missed its normal REST trigger');
        } else {
            expectOga($gate === 2086 && $route(2086, 'pdReqFile') === 2164, 'Pre-consent OGA missed local storage');
            expectOga(array_column($steps[2164], 'type') === ['text','command','conditions'], 'Pre-consent file trigger acquired an external action');
            erLhcoreClassGenericBotActionText::process($chat, $steps[2164]['pdFileInput'], $triggers[2164], $params);
            erLhcoreClassGenericBotActionCommand::process($chat, $steps[2164]['pdFileQ'], $triggers[2164], $params);
            // A saved file can only lead to the local consent reminder until the visitor agrees.
            expectOga($route(2164, 'pdFileReminder') === 2089, 'Saved file missed the consent reminder');
            expectOga(empty($steps[2164]['pdFileReminder']['content']['attr_options']['callback_unmatch']), 'Unsafe fallback for a pre-consent file');
            expectOga(array_column($steps[2089], 'type') === ['command', 'conditions', 'conditions', 'conditions', 'command', 'text'], 'Unexpected reminder action');
            foreach ($steps[2089] as $step) {
                $content = $step['content'];
                if ($step['type'] === 'command') {
                    expectOga($content['command'] === 'chatvariable', 'Unexpected reminder command');
                } elseif ($step['type'] === 'conditions') {
                    $options = $content['attr_options'];
                    expectOga(empty($options['callback_match']) && empty($options['callback_unmatch']), 'Unexpected reminder callback');
                } else {
                    expectOga(!empty($content['attr_options']['ignore_rest_api']), 'Reminder must stay out of REST history');
                }
            }
            expectOga($route(2090, 'pdQNext') === 0, 'Pending OGA reached REST before consent');
            erLhcoreClassGenericBotActionCommand::process($chat, $steps[2087]['pdAgreeSet'], $triggers[2087], $params);
            expectOga($route(2087, 'pdAgreeQ') === 2090, 'Granting consent lost the saved file');
            $restTrigger = $route(2090, 'pdQNext');
            expectOga($restTrigger === 2035, 'Granted consent did not resume the saved request');
        }
        $actions = array_column($steps[$restTrigger], null, 'type');
        $restAction = $actions['restapi']['content'];
        expectOga((int)$restAction['rest_api'] === 104, 'Unexpected REST API');
        $body = $methods[$restAction['rest_api_method']]['body_raw'];
        expectOga(preg_match('~\{previous_visitor_messages_list_url__[^}]+\}.*?\{/previous_visitor_messages_list_url\}~s', $body, $match) === 1, 'Missing history template');
        $history = erLhcoreClassGenericBotActionRestapi::extractDynamicVariables(['body_raw' => $match[0]], $chat)[$match[0]];
        $items = json_decode('['.$history.']', true, 512, JSON_THROW_ON_ERROR);
        $media = [];
        foreach ($items as $item) {
            foreach (($item['parts'] ?? []) as $part) {
                if (isset($part['inlineData'])) {
                    $media[] = $part['inlineData'];
                }
            }
        }
        expectOga(count($media) === 1 && $media[0]['mimeType'] === 'audio/ogg' && base64_decode($media[0]['data'], true) === $bytes, 'REST history lost or duplicated the OGA audio');
    }
    echo "Smarti OGA routing, consent and REST audio checks passed.\n";
} finally {
    unlink($path);
}
