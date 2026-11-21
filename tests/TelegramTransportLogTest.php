<?php

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator as Operator;
use Longman\TelegramBot\Telegram;

require_once __DIR__ . '/../../../lib/vendor/autoload.php';
require_once __DIR__ . '/../providers/TelegramLiveHelperChatOperator.php';

// Capture the audit at its boundary. No database or external Telegram account is needed.
class ezcLog
{
    const SUCCESS_AUDIT = 1;
}

class erLhcoreClassLog
{
    public static $messages = [];

    public static function write($message, $level, $attributes)
    {
        self::$messages[] = $message;
    }
}

$secret = str_repeat('A', 32) . '_-Z';
$testToken = '123456789:' . $secret;
$uri = 'https://example.invalid/bot' . $testToken . '/createForumTopic';
new Telegram($testToken, 'mock_bot');
$mock = new MockHandler([new ConnectException('cURL error 28: timeout for ' . $uri, new Request('POST', $uri))]);
\Longman\TelegramBot\Request::setClient(new Client(['handler' => $mock]));
$response = Operator::sendTelegramRequest('createForumTopic', ['chat_id' => 1, 'name' => 'test']);
if ($response->isOk() || erLhcoreClassLog::$messages !== ['Telegram request exception cURL error 28: timeout for https://example.invalid/bot[redacted]/createForumTopic']) {
    throw new RuntimeException('The transport error must retain the method and timeout while masking its credential');
}

Operator::logTopicError('/file/bot' . rawurlencode($testToken) . '/photo.jpg and ' . rawurlencode(rawurlencode($testToken)), 1);
Operator::logTopicError('sendMessage [429] Too Many Requests: retry after 41', 1);
if (erLhcoreClassLog::$messages[1] !== '/file/bot[redacted]/photo.jpg and [redacted]' ||
    erLhcoreClassLog::$messages[2] !== 'sendMessage [429] Too Many Requests: retry after 41') {
    throw new RuntimeException('Encoded credentials must be masked and rate-limit diagnostics retained');
}
echo "PASS: operator transport audit masks plain and encoded bot credentials, preserving method and error\n";
