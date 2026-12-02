<?php

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use LiveHelperChatExtension\lhctelegram\providers\TelegramApiClient;

if (PHP_SAPI !== 'cli') {
    exit;
}
// Run with the LHC Composer autoloader: php tests/TelegramApiClientTest.php /path/to/lhc_web/lib/vendor/autoload.php
require_once $argv[1] ?? __DIR__ . '/../../../lib/vendor/autoload.php';
require_once __DIR__ . '/../providers/TelegramApiClient.php';

class ezcLog { const SUCCESS_AUDIT = 1; }
class erLhcoreClassLog {
    public static $messages = [];
    public static function write($message, $level, $attributes) { self::$messages[] = $message; }
}

function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

function exercise(array $outcomes, array $expectedDelays, $expectedAudit = [], $seekable = true) {
    erLhcoreClassLog::$messages = [];
    $uri = 'https://example.invalid/bot123456789:ABCDEFGHIJKLMNOPQRSTUVWXYZ/sendMessage';
    $request = new Request('POST', $uri, [], $seekable ? 'payload' : new NoSeekStream(Utils::streamFor('payload')));
    $delays = [];
    $transport = function ($request, $options) use (&$outcomes, &$delays) {
        check(count($outcomes) > 0, 'Unexpected retry');
        check($request->getBody()->getContents() === 'payload', 'Request body was not rewound');
        $delays[] = $options['delay'] ?? 0;
        $outcome = array_shift($outcomes);
        return is_int($outcome) ? Create::rejectionFor(new ConnectException(
            'Transport failure containing ' . $request->getUri(), $request, null, ['errno' => $outcome]
        )) : Create::promiseFor($outcome);
    };
    $stack = HandlerStack::create($transport);
    $log = new ReflectionMethod(TelegramApiClient::class, 'logMiddleware');
    $log->setAccessible(true);
    $stack->push($log->invoke(null));
    $stack->push(Middleware::retry([TelegramApiClient::class, 'shouldRetry'], [TelegramApiClient::class, 'retryDelay']));
    $client = new Client(['handler' => $stack, 'http_errors' => false]);
    $expected = end($outcomes);
    try {
        $result = $client->send($request);
    } catch (ConnectException $error) {
        $result = $error->getHandlerContext()['errno'];
    }
    check($result === $expected && !$outcomes && $delays === $expectedDelays, 'Incorrect retry behavior');
    check(erLhcoreClassLog::$messages === $expectedAudit, 'Incorrect or unsafe audit output');
}

function rateLimit($seconds) {
    return new Response(429, [], json_encode(['description' => 'Rate limit', 'parameters' => ['retry_after' => $seconds]]));
}

exercise([6, new Response(200)], [0, 1000]);
exercise([7, 7, new Response(200)], [0, 1000, 1000]);
exercise([7, 7, 7], [0, 1000, 1000], ['sendMessage: connection failure (cURL 7)']);
exercise([28], [0], ['sendMessage: connection failure (cURL 28)']);
exercise([0], [0], ['sendMessage: connection failure (cURL 0)']);
exercise([7], [0], ['sendMessage: connection failure (cURL 7)'], false);
exercise([rateLimit(2), 7, new Response(200)], [0, 2000, 1000]);
exercise([rateLimit(41)], [0], ['sendMessage: 429 Rate limit']);
exercise([new Response(500, [], '{"description":"123456789%3AABCDEFGHIJKLMNOPQRSTUVWXYZ"}')], [0], ['sendMessage: 500 [redacted]']);
echo "PASS: bounded DNS/connect retries, seekability, timeout safety, rate limits and redacted audit\n";
