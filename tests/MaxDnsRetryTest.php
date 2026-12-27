<?php

declare(strict_types=1);

use LiveHelperChatExtension\lhctelegram\providers\MaxDnsRetry as Retry;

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
require_once __DIR__ . '/../providers/MaxDnsRetry.php';

function expectRetry($actual, string $message): void
{
    if (!$actual) {
        throw new RuntimeException($message);
    }
}

$dispatcher = erLhcoreClassChatEventDispatcher::getInstance();
$dispatcher->webhooksSet = true;
$dispatcher->globalListenersSet = true;
$dispatcher->listen('chat.rest_api_make_request', Retry::class . '::sending');
$requests = [];
$answers = [];
// This listener replaces the HTTP boundary. No external requests, chats or messages are written.
$dispatcher->listen('chat.rest_api_make_request', static function ($event) use (&$requests, &$answers) {
    curl_setopt($event['ch'], CURLOPT_URL, 'http://127.0.0.1:1/no-network');
    $requests[] = ['url' => $event['url'], 'body' => json_decode($event['params_request']['body'], true)];
    expectRetry(count($answers) > 0, 'Unexpected additional HTTP request');
    $next = array_shift($answers);
    return ['status' => erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'processed' => true, 'http_code' => $next[0], 'http_error' => $next[2] ?? '', 'http_response' => $next[1]];
});

$rest = new erLhcoreClassModelGenericBotRestAPI();
$rest->id = 85;
$rest->name = 'Synthetic MAX';
$rest->configuration = json_encode(['host' => 'https://platform-api2.max.ru']);
$chat = new erLhcoreClassModelChat();
$chat->id = 0;
$chat->dep_id = 4;
$chat->nick = 'Synthetic';
$chat->chat_variables = '{}';
$method = [
    'id' => 'temp1767254647970', 'name' => 'Send', 'method' => 'POST', 'authorization' => '',
    'query' => [], 'conditions' => [], 'postparams' => [], 'userparams' => [],
    'suburl' => '/messages?chat_id=123', 'body_request_type' => 'raw', 'body_request_type_content' => 'json',
    'body_raw' => '{"text":{{msg_html_nobr}},"format":"html","link":{"type":"reply","mid":"test123"}}',
    'output' => [['id' => 'success', 'success_header' => '200', 'key' => '', 'value' => '']],
    'remote_message_id' => 'message:body:mid',
];

$run = static function ($first, $second = null, $patch = [], $api = 85, $host = 'https://platform-api2.max.ru')
    use (&$requests, &$answers, $rest, $chat, $method) {
    $requests = [];
    $answers = $second === null ? [$first] : [$first, $second];
    $rest->id = $api;
    $current = array_replace($method, $patch);
    $params = ['msg_text_direct' => 'Только синтетическая проверка.'];
    $event = ['restapi' => $rest, 'method' => &$current, 'chat' => $chat, 'params' => $params];
    Retry::beforeRequest($event);
    $customer = ['rest_api' => $rest, 'chat' => $chat, 'action' => ['content' => ['attr_options' => []]], 'rest_api_method_params' => [], 'params' => $params];
    $response = erLhcoreClassGenericBotActionRestapi::makeRequest($host, $current, $customer);
    $event['response'] =& $response;
    Retry::afterRequest($event);
    Retry::afterRequest($event);
    expectRetry($answers === [], 'Missing retry');
    return $response;
};

$slept = [];
Retry::setSleeper(static function (int $seconds) use (&$slept): void {
    $slept[] = $seconds;
});

$dns = [0, '', 'Resolving timed out after 5001 milliseconds'];
$success = [200, '{"message":{"body":{"mid":"synthetic-mid"}}}'];
$result = $run($dns, $success);
expectRetry(count($requests) === 2 && $requests[0] === $requests[1] && $slept === [], 'Payload or URL changed or DNS retry slept');
expectRetry($result['id'] === 'success' && json_decode($result['content_raw'], true)['message']['body']['mid'] === 'synthetic-mid', 'Lost MAX message id');
$failed = $run($dns, $dns);
expectRetry(count($requests) === 2 && $failed['http_error'] === $dns[2], 'Keep final error, never try a third time');

$slept = [];
$rateRes = $run([429, '{"code":"too.many.requests"}'], $success);
expectRetry(count($requests) === 2 && $slept === [1] && $requests[0] === $requests[1], '429 retry must sleep 1s and preserve payload/URL');
expectRetry($rateRes['id'] === 'success' && json_decode($rateRes['content_raw'], true)['message']['body']['mid'] === 'synthetic-mid', 'Lost MAX message id after 429 retry');

$slept = [];
$rateFailed = $run([429, ''], [429, '']);
expectRetry(count($requests) === 2 && $slept === [1] && $rateFailed['http_code'] === 429, 'Repeated 429 must stop at 2 attempts');

$slept = [];
foreach ([$success, [0, '', 'Operation timed out after 5001 milliseconds'], [0, '', 'Connection timed out'],
          [0, '{}', $dns[2]], [403, '', $dns[2]], [500, '']] as $answer) {
    $run($answer);
    expectRetry(count($requests) === 1 && $slept === [], 'Unsafe retry');
}
foreach ([['id' => 'other'], ['suburl' => '/uploads'], ['split_into_parts' => true],
          ['polling_n_times' => 2], ['body_raw' => '{"attachments":[]}']] as $patch) {
    $run($dns, null, $patch);
}
$run($dns, null, [], 12);
$run($dns, null, [], 85, 'https://example.invalid');
Retry::setSleeper(null);
echo "MAX DNS and 429 retry checks passed.\n";
