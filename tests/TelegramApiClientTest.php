<?php

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use LiveHelperChatExtension\lhctelegram\providers\TelegramApiClient;

if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/../../../lib/vendor/autoload.php';
require_once __DIR__ . '/../providers/TelegramApiClient.php';

function checkTelegramRetry($method, array $responses, array $expectedDelays)
{
    $delays = [];
    $request = new Request('POST', 'https://example.invalid/' . $method, [], 'payload');
    $transport = function ($request, $options) use (&$responses, &$delays) {
        if (!$responses || $request->getBody()->getContents() !== 'payload') {
            throw new RuntimeException('Unexpected attempt or incomplete request body');
        }
        $delays[] = $options['delay'] ?? 0;
        $reply = array_shift($responses);
        return $reply instanceof ConnectException ? Create::rejectionFor($reply) : Create::promiseFor($reply);
    };
    $retry = Middleware::retry([TelegramApiClient::class, 'shouldRetry'], [TelegramApiClient::class, 'retryDelay']);
    $expectedResult = end($responses);
    try {
        $result = $retry($transport)($request, [])->wait();
    } catch (ConnectException $e) {
        $result = $e;
    }
    if ($result !== $expectedResult || $delays !== $expectedDelays || $responses) {
        throw new RuntimeException('Unexpected retry result for ' . $method);
    }
}

function telegramRateLimitResponse($seconds)
{
    return new Response(429, [], json_encode(['parameters' => ['retry_after' => $seconds]]));
}

checkTelegramRetry('sendMessage', [telegramRateLimitResponse(2), new Response(200)], [0, 2000]);
checkTelegramRetry('sendMessage', [telegramRateLimitResponse(2), telegramRateLimitResponse(2), telegramRateLimitResponse(2)], [0, 2000, 2000]);
checkTelegramRetry('sendMessage', [telegramRateLimitResponse(41)], [0]);
checkTelegramRetry('createForumTopic', [telegramRateLimitResponse(43)], [0]);
checkTelegramRetry('sendPhoto', [new Response(500)], [0]);
checkTelegramRetry('createForumTopic', [new Response(502)], [0]);
checkTelegramRetry('sendMessage', [new ConnectException('Mock timeout', new Request('POST', 'https://example.invalid'))], [0]);

echo "PASS: short 429 retries rewind the body, long 429 responses reach the caller, ambiguous results are not retried\n";
