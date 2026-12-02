<?php

namespace LiveHelperChatExtension\lhctelegram\tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator as Operator;
use LiveHelperChatExtension\lhctelegram\providers\TelegramTopicRetry as Retry;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(dirname(__DIR__, 3));
require_once 'lib/vendor/autoload.php';
require_once 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
\erLhcoreClassSystem::init();
\ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once 'extension/lhctelegram/bootstrap/bootstrap.php';
require_once 'extension/lhcphpresque/bootstrap/bootstrap.php';
require_once 'extension/lhcphpresque/classes/lhpredis.php';

$telegram = new \erLhcoreClassExtensionLhctelegram();
$telegram->settings = ['topic_sources' => []];
$extensions = new \ReflectionProperty(\erLhcoreClassModule::class, 'extensionsBootstraps');
$extensions->setValue(null, [
    'erLhcoreClassExtensionLhctelegram' => $telegram,
    'erLhcoreClassExtensionLhcphpresque' => new \erLhcoreClassExtensionLhcphpresque(),
]);

function check($condition, $message)
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function makeChat($departmentId)
{
    $chat = new \erLhcoreClassModelChat();
    $chat->nick = 'Fixture visitor';
    $chat->dep_id = $departmentId;
    $chat->time = time();
    $chat->status = \erLhcoreClassModelChat::STATUS_CLOSED_CHAT;
    $chat->hash = sha1(random_bytes(20));
    $chat->saveThis();
    return $chat;
}

function addMessage($chat, $text)
{
    $message = new \erLhcoreClassModelmsg();
    $message->chat_id = $chat->id;
    $message->time = time();
    $message->msg = $text;
    $message->user_id = 0;
    $message->saveThis();
    return $message;
}

function errorResponse($code, $seconds = 0)
{
    $data = ['ok' => false, 'error_code' => $code, 'description' => 'Synthetic Bot API refusal'];
    if ($code === 429) {
        $data['parameters'] = ['retry_after' => $seconds];
    }
    return new Response($code, [], json_encode($data));
}

function successResponse($result)
{
    return new Response(200, [], json_encode(['ok' => true, 'result' => $result]));
}

function sentMessage($id)
{
    return successResponse(['message_id' => $id, 'date' => time(), 'text' => 'fixture',
        'chat' => ['id' => -1001234500123, 'type' => 'supergroup']]);
}

function methods($history)
{
    return array_map(static fn($h) => basename($h['request']->getUri()->getPath()), $history);
}

function requestText($historyItem)
{
    parse_str((string)$historyItem['request']->getBody(), $fields);
    return $fields['text'] ?? '';
}

function expireRetry($redis, $key, $earliest)
{
    $members = $redis->zrange($key, 0, -1);
    check(count($members) === 1, 'Expected exactly one deferred job');
    check((float)$redis->zscore($key, $members[0]) >= $earliest, 'Sender shortened retry_after');
    $redis->zadd($key, microtime(true) - 1, $members[0]);
}

$db = \ezcDbInstance::get();
foreach (['lh_chat', 'lh_msg', 'lh_departament', 'lh_chat_incoming', 'lh_audits',
    'lhc_telegram_bot', 'lhc_telegram_bot_dep', 'lhc_telegram_chat'] as $table) {
    $schema = $db->query("SHOW CREATE TABLE `$table`")->fetch(\PDO::FETCH_NUM)[1];
    $db->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $schema));
    // Avoid collisions with live topic advisory locks or ORM cache entries.
    $db->exec("ALTER TABLE `$table` AUTO_INCREMENT=1500000000");
}
$department = new \erLhcoreClassModelDepartament();
$department->name = 'Fixture department';
$department->saveThis();
$bot = new \erLhcoreClassModelTelegramBot();
$bot->bot_client = 1;
$bot->group_chat_id = -1001234500123;
$bot->bot_api = '123456:ABCDEFGHIJKLMNOPQRSTUVWXYZ';
$bot->bot_username = 'fixture_bot';
$bot->dep_id = $department->id;
$bot->delete_on_close = 0;
$bot->saveThis();
$mapping = new \erLhcoreClassModelTelegramBotDep();
$mapping->bot_id = $bot->id;
$mapping->dep_id = $department->id;
$mapping->saveThis();

$history = [];
$http = new MockHandler();
$stack = HandlerStack::create($http);
$stack->push(Middleware::history($history));
\Longman\TelegramBot\Request::setClient(new Client(['handler' => $stack, 'base_uri' => 'https://example.invalid']));
$key = 'lhctelegram:test:topic-retry:' . bin2hex(random_bytes(16));
(new \ReflectionProperty(Retry::class, 'queueKey'))->setValue(null, $key);
$redis = \erLhcoreClassRedis::instance();
try {
    $chat = makeChat($department->id);
    $first = addMessage($chat, 'first fixture message');
    $http->append(errorResponse(429, 41));
    $earliest = microtime(true) + 41;
    Operator::chatStarted(['chat' => $chat]);
    $topic = \erLhcoreClassModelTelegramChat::findOne(['filter' => ['chat_id' => $chat->id]]);
    check($topic && !$topic->tchat_id && Retry::pending($topic->id, $chat->id), 'Topic creation was not deferred');
    $second = addMessage($chat, 'second fixture message');
    Operator::messageAdded(['chat' => $chat, 'msg' => $second]);
    Retry::runDue([]);
    check(methods($history) === ['createForumTopic'], 'Retried before the topic deadline');

    expireRetry($redis, $key, $earliest);
    $http->append(successResponse(['message_thread_id' => 1001, 'name' => 'fixture']), sentMessage(2001), sentMessage(2002), errorResponse(429, 43));
    $earliest = microtime(true) + 43;
    Retry::runDue([]);
    check(methods($history) === ['createForumTopic', 'createForumTopic', 'sendMessage', 'sendMessage', 'sendMessage'],
        'Deferred chat creation must send one card then drain both messages in order');
    check(str_contains(requestText($history[3]), $first->msg) && str_contains(requestText($history[4]), $second->msg), 'Wrong message order');
    $topic = \erLhcoreClassModelTelegramChat::fetch($topic->id, false);
    check((int)$topic->last_msg_id === (int)$first->id && Retry::pending($topic->id, $chat->id), 'Unconfirmed send advanced delivery cursor');
    $third = addMessage($chat, 'third fixture message');
    Operator::messageAdded(['chat' => $chat, 'msg' => $third]);
    Retry::runDue([]);
    check(count($history) === 5, 'Message arrival bypassed the send cooldown');

    expireRetry($redis, $key, $earliest);
    $http->append(sentMessage(2003), sentMessage(2004));
    Retry::runDue([]);
    Retry::runDue([]);
    Operator::retryDeferredTopic($topic->id, $chat->id);
    $topic = \erLhcoreClassModelTelegramChat::fetch($topic->id, false);
    check(count($history) === 7 && str_contains(requestText($history[5]), $second->msg) && str_contains(requestText($history[6]), $third->msg),
        'Retry must drain only the unacknowledged messages, once each');
    check((int)$topic->last_msg_id === (int)$third->id && !Retry::pending($topic->id, $chat->id), 'Completed delivery remained pending');

    // A definite pre-connect failure can be retried even when the chat goes quiet.
    $fourth = addMessage($chat, 'message waiting for connection');
    $before = count($history);
    $earliest = microtime(true) + 60;
    $http->append(new ConnectException('Mock connection refused', new Request('POST', 'https://example.invalid/'), null, ['errno' => 7]));
    Operator::messageAdded(['chat' => $chat, 'msg' => $fourth]);
    $topic = \erLhcoreClassModelTelegramChat::fetch($topic->id, false);
    check((int)$topic->last_msg_id === (int)$third->id && Retry::pending($topic->id, $chat->id), 'Connection refusal did not retain and defer cursor');
    Retry::runDue([]);
    check(count($history) === $before + 1, 'Connection retry ran before its deadline');
    expireRetry($redis, $key, $earliest);
    $http->append(sentMessage(2005));
    Retry::runDue([]);
    Retry::runDue([]);
    $topic = \erLhcoreClassModelTelegramChat::fetch($topic->id, false);
    check((int)$topic->last_msg_id === (int)$fourth->id && !Retry::pending($topic->id, $chat->id)
        && count($history) === $before + 2, 'Connection recovery did not deliver exactly once');

    $fifth = addMessage($chat, 'message with unknown delivery outcome');
    $before = count($history);
    $http->append(new ConnectException('Mock timeout', new Request('POST', 'https://example.invalid/'), null, ['errno' => 28]));
    Operator::messageAdded(['chat' => $chat, 'msg' => $fifth]);
    Retry::runDue([]);
    $topic = \erLhcoreClassModelTelegramChat::fetch($topic->id, false);
    check((int)$topic->last_msg_id === (int)$fourth->id && !Retry::pending($topic->id, $chat->id)
        && count($history) === $before + 1, 'Ambiguous timeout was acknowledged or scheduled');

    $chat = makeChat($department->id);
    $first = addMessage($chat, 'waiting for the initial card');
    $before = count($history);
    $earliest = microtime(true) + 41;
    $http->append(successResponse(['message_thread_id' => 1003, 'name' => 'fixture']), errorResponse(429, 41));
    Operator::chatStarted(['chat' => $chat]);
    $topic = \erLhcoreClassModelTelegramChat::findOne(['filter' => ['chat_id' => $chat->id]]);
    check((int)$topic->tchat_id === 1003 && Retry::pending($topic->id, $chat->id), 'Initial card was not deferred');
    $second = addMessage($chat, 'arrived while the initial card was waiting');
    Operator::messageAdded(['chat' => $chat, 'msg' => $second]);
    expireRetry($redis, $key, $earliest);
    $http->append(sentMessage(2010), sentMessage(2011), sentMessage(2012));
    Retry::runDue([]);
    Retry::runDue([]);
    check(array_slice(methods($history), $before) === ['createForumTopic', 'sendMessage', 'sendMessage', 'sendMessage', 'sendMessage'],
        'Deferred card recreated the existing topic or sent duplicate messages');
    check(str_contains(requestText($history[$before + 3]), $first->msg) && str_contains(requestText($history[$before + 4]), $second->msg),
        'Card retry lost messages accumulated during the pause');

    foreach ([errorResponse(500), new ConnectException('Mock ambiguous timeout', new Request('POST', 'https://example.invalid/'))] as $failure) {
        $chat = makeChat($department->id);
        addMessage($chat, 'ambiguous initial delivery');
        $before = count($history);
        $http->append(successResponse(['message_thread_id' => 1002, 'name' => 'fixture']), $failure);
        Operator::chatStarted(['chat' => $chat]);
        $topic = \erLhcoreClassModelTelegramChat::findOne(['filter' => ['chat_id' => $chat->id]]);
        Retry::runDue([]);
        Operator::retryDeferredTopic($topic->id, $chat->id);
        check(array_slice(methods($history), $before) === ['createForumTopic', 'sendMessage'], 'Ambiguous card send was replayed');
        check(!Retry::pending($topic->id, $chat->id) && (int)$topic->last_msg_id === 0, 'Ambiguous card recorded as delivered or scheduled');
    }
    echo "PASS: deferred topic creation and ordered delivery, no premature or ambiguous retry\n";
} finally {
    $redis->del($key);
}
