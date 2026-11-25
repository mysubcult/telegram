<?php


if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3));
require 'lib/vendor/autoload.php';
require 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once __DIR__ . '/../bootstrap/bootstrap.php';

$dispatcher = erLhcoreClassChatEventDispatcher::getInstance();
$dispatcher->webhooksSet = true;
$dispatcher->globalListenersSet = true;
(new erLhcoreClassExtensionLhctelegram())->run();
$db = ezcDbInstance::get();
$db->exec('SET SESSION TRANSACTION READ ONLY');
$webhook = erLhcoreClassModelChatIncomingWebhook::fetch(11, false);

function normalizeRichFixture($webhook, $data) {
    $data = erLhcoreClassChatWebhookIncoming::stripHtmlBBCode($data);
    erLhcoreClassChatEventDispatcher::getInstance()->dispatch('chat.webhook_incoming', ['webhook' => &$webhook, 'data' => &$data]);
    return $data;
}
function checkRichFixture($pass, $description) {
    if (!$pass) { throw new RuntimeException($description); }
}

$message = ['chat' => ['type' => 'private'], 'message_id' => 41, 'rich_message' => ['blocks' => [
    ['type' => 'paragraph', 'text' => 'Первый абзац'],
    ['type' => 'details', 'summary' => 'Список', 'blocks' => [
        ['type' => 'list', 'items' => [['label' => '1.', 'blocks' => [
            ['type' => 'paragraph', 'text' => ['Номер ', ['type' => 'bold', 'text' => '0']]],
        ]]]],
    ]],
    ['type' => 'photo', 'photo' => [['file_id' => 'private-id']], 'caption' => ['text' => 'Описание']],
]]];
$event = normalizeRichFixture($webhook, ['message' => $message]);
$parsed = erLhcoreClassChatWebhookIncoming::processMessage($webhook, $event, $event, true);
$expected = "Первый абзац\nСписок\n1. Номер 0\n(Фото в Telegram)\nОписание";
checkRichFixture($parsed['type'] === 'text' && $parsed['sender'] === 0 &&
    erLhcoreClassChatWebhookIncoming::extractMessageBody($parsed['body'], $event) === $expected,
    'Rich text did not reach the visitor text parser');
checkRichFixture($event['message']['message_id'] === 41 && $event['message']['rich_message'] === $message['rich_message'],
    'Incoming metadata changed');
checkRichFixture(normalizeRichFixture($webhook, ['edited_message' => $message])['edited_message']['text'] === $expected,
    'Rich edit lost its text');
$ordinary = ['message' => ['text' => 'Обычный текст'] + $message];
checkRichFixture(normalizeRichFixture($webhook, $ordinary) === $ordinary, 'Existing text changed');
$message['chat']['type'] = 'group';
checkRichFixture(normalizeRichFixture($webhook, ['message' => $message]) === ['message' => $message], 'Group chat changed');
$message['chat']['type'] = 'private';
$other = clone $webhook;
$other->scope = 'max';
checkRichFixture(normalizeRichFixture($other, ['message' => $message]) === ['message' => $message], 'Other channel changed');
echo "OK — rich incoming Telegram messages, edits, channel isolation and core text extraction\n";
