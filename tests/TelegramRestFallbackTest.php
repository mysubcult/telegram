<?php

declare(strict_types=1);

use LiveHelperChatExtension\lhctelegram\providers\TelegramRestFallback as Fallback;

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
require_once __DIR__ . '/../providers/TelegramRestFallback.php';

function expectFallback($actual, string $message): void
{
    if (!$actual) {
        throw new RuntimeException($message);
    }
}

$dispatcher = erLhcoreClassChatEventDispatcher::getInstance();
$dispatcher->webhooksSet = true;
$dispatcher->globalListenersSet = true;
$dispatcher->listen('chat.rest_api_make_request', Fallback::class . '::sending');
$requests = [];
$answers = [];
// This listener replaces the HTTP boundary. No external requests, chats or messages are written.
$dispatcher->listen('chat.rest_api_make_request', static function ($event) use (&$requests, &$answers) {
    curl_setopt($event['ch'], CURLOPT_URL, 'http://127.0.0.1:1/no-network');
    $requests[] = ['url' => $event['url'], 'body' => json_decode($event['params_request']['body'], true)];
    expectFallback(count($answers) > 0, 'Unexpected additional HTTP request');
    $next = array_shift($answers);
    return ['status' => erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'processed' => true, 'http_code' => $next[0], 'http_error' => $next[2] ?? '', 'http_response' => is_string($next[1]) ? $next[1] : ($next[1] === null ? '' : json_encode($next[1]))];
});

$rest = new erLhcoreClassModelGenericBotRestAPI();
$rest->id = 12;
$rest->name = 'Synthetic Telegram';
$rest->configuration = json_encode(['host' => 'https://api.telegram.org']);
$chat = new erLhcoreClassModelChat();
$chat->id = 0;
$chat->dep_id = 4;
$chat->nick = 'Synthetic';
$chat->chat_variables = '{}';
$source = file_get_contents(__DIR__ . '/fixtures/telegram-html-underscores.txt');
$method = [
    'id' => 'synthetic', 'name' => 'Send', 'method' => 'POST', 'authorization' => '',
    'query' => [], 'conditions' => [], 'postparams' => [], 'userparams' => [],
    'suburl' => '/bot123:synthetic/sendMessage', 'body_request_type' => 'raw', 'body_request_type_content' => 'json',
    'body_raw' => '{"chat_id":123,"parse_mode":"HTML","text":{{msg_html_nobr}},"reply_parameters":{"message_id":71},"reply_markup":{"inline_keyboard":[[{"text":"Button","callback_data":"test"}]]},"link_preview_options":{"is_disabled":true}}',
    'output' => [['id' => 'success', 'success_header' => '200', 'key' => '', 'value' => '']],
    'remote_message_id' => 'result:message_id',
];
$parseError = [400, ['ok' => false, 'error_code' => 400, 'description' => "Bad Request: can't parse entities: Unexpected end tag at byte offset 1392"]];
$success = [200, ['ok' => true, 'result' => ['message_id' => 72]]];

$run = static function ($first, $second = null, $text = null, $patch = [], $api = 12) use (&$requests, &$answers, $rest, $chat, $source, $method) {
    $requests = [];
    $answers = $second === null ? [$first] : [$first, $second];
    $rest->id = $api;
    $current = array_replace($method, $patch);
    $params = ['msg_text_direct' => $text ?? $source];
    $event = ['restapi' => $rest, 'method' => &$current, 'chat' => $chat, 'params' => $params];
    Fallback::beforeRequest($event);
    $customer = ['rest_api' => $rest, 'chat' => $chat, 'action' => ['content' => ['attr_options' => []]], 'rest_api_method_params' => [], 'params' => $params];
    $response = erLhcoreClassGenericBotActionRestapi::makeRequest('https://api.telegram.org', $current, $customer);
    $event['response'] =& $response;
    Fallback::afterRequest($event);
    Fallback::afterRequest($event); // A second callback must never retry the same request again.
    expectFallback($answers === [], 'Expected fallback was not performed');
    return $response;
};

$result = $run($parseError, $success);
expectFallback(count($requests) === 2, 'Rejected HTML must be followed by one plain attempt');
expectFallback(str_contains($requests[0]['body']['text'], 'target="<em>blank"') && str_contains($requests[0]['body']['text'], 'DIAGZONE</em>'), 'Fixture must reproduce native HTML corruption');
$expected = $requests[0]['body'];
unset($expected['parse_mode']);
$expected['text'] = $source;
expectFallback($requests[1]['body'] === $expected && $requests[1]['url'] === $requests[0]['url'], 'Fallback must retain source text, recipient, reply, buttons and preview');
expectFallback($result['http_code'] === 200 && $result['id'] === 'success' && json_decode($result['content_raw'], true)['result']['message_id'] === 72, 'Final native response must carry success and remote message id, not failure notification');
expectFallback(str_contains($requests[1]['body']['text'], 'DIAGZONE_PRO_V2_200033.APK'), 'Original filename must remain intact');

foreach (["Текст с </b> и <b>незакрытым тегом", 'Символы & < >, **жирный** и foo_bar.apk', '[url=https://example.com/a_b]ссылка[/url]'] as $text) {
    $run($parseError, $success, $text);
    expectFallback($requests[1]['body']['text'] === $text && !isset($requests[1]['body']['parse_mode']), 'Malformed entities must remain harmless literal source text');
}
foreach ([
    $success,
    [400, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']],
    [403, ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked']],
    [429, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests']],
    [500, ['ok' => false, 'error_code' => 500, 'description' => "can't parse entities"]],
    [0, null, 'timeout'],
] as $response) {
    $run($response);
    expectFallback(count($requests) === 1, 'Non-entity failure or success must never be repeated');
}
$result = $run($parseError, [429, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests']]);
expectFallback(count($requests) === 2 && $result['http_code'] === 429 && !isset($result['id']), 'Failed fallback must remain a final failure, without a third attempt');
$result = $run($parseError, $parseError);
expectFallback(count($requests) === 2 && $result['http_code'] === 400, 'A second entity rejection must remain final, without recursive retries');
$run($parseError, $success, 'Second independent message');
expectFallback($requests[1]['body']['text'] === 'Second independent message', 'Separate requests must not reuse stale source');
$run($parseError, $success, 'Edited message', ['suburl' => '/bot123:synthetic/editMessageText']);
expectFallback(str_ends_with($requests[1]['url'], '/editMessageText'), 'Editing must retain the original method');
$run($parseError, null, null, ['suburl' => '/bot123:synthetic/sendPhoto']);
$run($parseError, null, null, ['body_raw' => '{"chat_id":123,"caption":{{msg}},"photo":"https://example.invalid/a.jpg"}']);
$run($parseError, null, null, [], 105);
$run($parseError, null, null, ['body_raw' => '{"chat_id":123,"text":{{msg}}}']);
expectFallback(count($requests) === 1, 'Already plain payload must not be repeated');

// Pre-connect failures must retry once without losing HTML/buttons; post-connect timeouts must not.
foreach ([
    'Failed to connect to api.telegram.org port 443 after 5001 ms: Timeout was reached',
    'Resolving timed out after 5001 milliseconds',
    'Connection timed out after 5000 milliseconds',
] as $preConnectErr) {
    $result = $run([0, null, $preConnectErr], $success);
    expectFallback(count($requests) === 2 && $result['http_code'] === 200 && $result['id'] === 'success',
        "Pre-connect error must retry once and succeed: {$preConnectErr}");
    expectFallback(($requests[1]['body']['parse_mode'] ?? '') === 'HTML',
        'Pre-connect retry must preserve original HTML mode and buttons');

    $failedTwice = $run([0, null, $preConnectErr], [0, null, $preConnectErr]);
    expectFallback(count($requests) === 2 && $failedTwice['http_code'] === 0,
        'Pre-connect retry must stop after second failure');
}
$result = $run([0, null, 'Operation timed out after 10000 milliseconds']);
expectFallback(count($requests) === 1 && $result['http_code'] === 0,
    'Post-connect Operation timed out must never be retried');

// Pre-connect retry succeeded, then Telegram rejected HTML -> one plain-text fallback still works.
$requests = [];
$answers = [
    [0, null, 'Failed to connect to api.telegram.org port 443 after 5001 ms: Timeout was reached'],
    $parseError,
    $success,
];
$rest->id = 12;
$current = $method;
$params = ['msg_text_direct' => $source];
$event = ['restapi' => $rest, 'method' => &$current, 'chat' => $chat, 'params' => $params];
Fallback::beforeRequest($event);
$customer = ['rest_api' => $rest, 'chat' => $chat, 'action' => ['content' => ['attr_options' => []]], 'rest_api_method_params' => [], 'params' => $params];
$resp = erLhcoreClassGenericBotActionRestapi::makeRequest('https://api.telegram.org', $current, $customer);
$event['response'] =& $resp;
Fallback::afterRequest($event);
expectFallback(count($requests) === 3 && $resp['http_code'] === 200 && !isset($requests[2]['body']['parse_mode']),
    'Pre-connect retry followed by HTML rejection must fall back cleanly to plain text');

$slept = [];
Fallback::setSleeper(static function (int $seconds) use (&$slept): void {
    $slept[] = $seconds;
});

$result = $run($parseError, [429, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 2]]]);
expectFallback(count($requests) === 2 && $result['http_code'] === 429 && !isset($result['id']) && $slept === [],
    'Failed plain-text fallback returning 429 must remain a final failure, without a third attempt or sleep');

// Bounded HTTP 429 retry honoring parameters.retry_after (1..5s).
$slept = [];
$rateLimit2 = [429, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 2]]];
$result = $run($rateLimit2, $success);
expectFallback(count($requests) === 2 && $slept === [2] && $result['http_code'] === 200 && $result['id'] === 'success',
    '429 with retry_after=2 must sleep 2s, retry once and succeed');
expectFallback(($requests[1]['body']['parse_mode'] ?? '') === 'HTML',
    '429 retry must preserve HTML mode and buttons');

$slept = [];
$failedTwice429 = $run($rateLimit2, $rateLimit2);
expectFallback(count($requests) === 2 && $slept === [2] && $failedTwice429['http_code'] === 429,
    'Repeated 429 must stop after 2 attempts');

$slept = [];
$overCap429 = $run([429, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 30]]]);
expectFallback(count($requests) === 1 && $slept === [] && $overCap429['http_code'] === 429,
    '429 with retry_after > 5 must not sleep or retry');

// 429 retry succeeded with HTTP 400 entity error -> plain-text fallback still runs once (3 requests total).
$requests = [];
$slept = [];
$answers = [
    [429, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 1]]],
    $parseError,
    $success,
];
$rest->id = 12;
$current = $method;
$params = ['msg_text_direct' => $source];
$event = ['restapi' => $rest, 'method' => &$current, 'chat' => $chat, 'params' => $params];
Fallback::beforeRequest($event);
$customer = ['rest_api' => $rest, 'chat' => $chat, 'action' => ['content' => ['attr_options' => []]], 'rest_api_method_params' => [], 'params' => $params];
$resp429 = erLhcoreClassGenericBotActionRestapi::makeRequest('https://api.telegram.org', $current, $customer);
$event['response'] =& $resp429;
Fallback::afterRequest($event);
expectFallback(count($requests) === 3 && $slept === [1] && $resp429['http_code'] === 200 && !isset($requests[2]['body']['parse_mode']),
    '429 retry followed by HTML rejection must fall back cleanly to plain text');

Fallback::setSleeper(null);
echo "PASS: native Telegram HTML rejection retries once with original plain text; pre-connect timeouts and bounded 429 retry_after retry once safely; successful, denied, unbounded 429, post-connect timeout and media requests are not duplicated\n";
