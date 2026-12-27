<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/**
 * Telegram REST API 12 resilience:
 * - Retries once on strictly pre-connect failures (DNS/TCP connect timeout, HTTP 0, empty body),
 *   so zero bytes were sent and duplicate delivery is impossible.
 * - Retries once with original plain text when Telegram explicitly rejects HTML entities (HTTP 400).
 */
final class TelegramRestFallback
{
    private const TRACE = '_telegram_plain_fallback';
    private const PRECONNECT_ERROR_RE = '/\A(?:Failed to connect to api\.telegram\.org\b|Resolving timed out\b|Connection timed out\b)/i';
    private const MAX_RETRY_AFTER_SECONDS = 5;
    /** @var callable|null */
    private static $sleeper = null;

    public static function setSleeper(?callable $sleeper): void
    {
        self::$sleeper = $sleeper;
    }

    private static function waitSeconds(int $seconds): void
    {
        if (self::$sleeper !== null) {
            (self::$sleeper)($seconds);
            return;
        }
        sleep($seconds);
    }

    public static function beforeRequest($event)
    {
        if ((int)$event['restapi']->id === 12 && !isset($event['method'][self::TRACE])) {
            // Request-local object survives the native method copy and split-message calls.
            $event['method'][self::TRACE] = (object)[
                'used' => false,
                'connectRetried' => false,
                'rateLimitRetried' => false,
                'request' => null,
                'customer' => null,
                'url' => '',
            ];
        }
    }

    public static function sending($event)
    {
        $trace = $event['method_settings'][self::TRACE] ?? null;
        if ($trace === null || $trace->used) {
            return;
        }
        // In a split message the native response belongs to the last part: retain that exact input.
        $trace->request = $event['params_request'];
        $trace->customer = $event['params_customer'];
        $trace->url = $event['url'];
    }

    public static function afterRequest($event)
    {
        $trace = $event['method'][self::TRACE] ?? null;
        $response =& $event['response'];
        if ((int)$event['restapi']->id !== 12 || $trace === null || $trace->request === null) {
            return;
        }
        $url = parse_url($trace->url);
        if (($url['host'] ?? '') !== 'api.telegram.org') {
            return;
        }

        // 1. Safe pre-connect retry (DNS / TCP connect timeout only — never post-connect Operation timed out).
        if (!$trace->connectRetried
            && (int)($response['http_code'] ?? -1) === 0
            && (string)($response['content_raw'] ?? '') === ''
            && preg_match(self::PRECONNECT_ERROR_RE, (string)($response['http_error'] ?? ''))) {
            $trace->connectRetried = true;
            $response = \erLhcoreClassGenericBotActionRestapi::makeRequest(
                $event['restapi']->configuration_array['host'], $event['method'], $trace->customer
            );
            syslog(LOG_INFO, 'telegram-rest-connect-retry http=' . (int)($response['http_code'] ?? 0));
        }

        // 2. Safe single retry on HTTP 429 when Telegram provides a bounded parameters.retry_after (1..5s).
        if (!$trace->rateLimitRetried && !$trace->used && (int)($response['http_code'] ?? 0) === 429) {
            $error = json_decode((string)($response['content_raw'] ?? ''), true);
            $retryAfter = is_array($error) && isset($error['parameters']['retry_after']) && is_numeric($error['parameters']['retry_after'])
                ? (int)$error['parameters']['retry_after']
                : 0;
            if (is_array($error)
                && ($error['ok'] ?? null) === false
                && (int)($error['error_code'] ?? 0) === 429
                && $retryAfter >= 1
                && $retryAfter <= self::MAX_RETRY_AFTER_SECONDS) {
                $trace->rateLimitRetried = true;
                self::waitSeconds($retryAfter);
                $response = \erLhcoreClassGenericBotActionRestapi::makeRequest(
                    $event['restapi']->configuration_array['host'], $event['method'], $trace->customer
                );
                syslog(LOG_INFO, 'telegram-rest-429-retry wait=' . $retryAfter . ' http=' . (int)($response['http_code'] ?? 0));
            }
        }

        // 3. Plain-text fallback only when Telegram explicitly rejects HTML entities.
        if ($trace->used || (int)($response['http_code'] ?? 0) !== 400) {
            return;
        }
        $error = json_decode((string)($response['content_raw'] ?? ''), true);
        $payload = json_decode((string)($trace->request['body'] ?? ''), true);
        if (($error['ok'] ?? null) !== false || (int)($error['error_code'] ?? 0) !== 400 ||
            stripos((string)($error['description'] ?? ''), "can't parse entities") === false ||
            !preg_match('~/(?:sendMessage|editMessageText)$~', $url['path'] ?? '') ||
            !is_array($payload) || strtoupper((string)($payload['parse_mode'] ?? '')) !== 'HTML' ||
            !is_string($payload['text'] ?? null)) {
            return;
        }

        $method = $event['method'];
        // Reuse the native input, reply processing, buttons and success/remote-id mapping.
        // Stripping rendered HTML would lose filename underscores already consumed by the renderer.
        $body = preg_replace('/("text"\s*:\s*)\{\{msg_html(?:_nobr)?\}\}/', '$1{{msg}}', $method['body_raw'] ?? '', -1, $texts);
        $body = preg_replace_callback('/(,\s*)?"parse_mode"\s*:\s*"HTML"(\s*,)?/i',
            static fn($match) => !empty($match[1]) && !empty($match[2]) ? ',' : '', $body, -1, $modes);
        if ($texts !== 1 || $modes !== 1) {
            return; // Only the known native HTML text template has a safe original-text replacement.
        }
        $method['body_raw'] = $body;
        $trace->used = true;
        $response = \erLhcoreClassGenericBotActionRestapi::makeRequest(
            $event['restapi']->configuration_array['host'], $method, $trace->customer
        );
        // Only final response reaches the native delivery-warning and remote-message-id actions.
        syslog(LOG_INFO, 'telegram-rest-plain-fallback http=' . (int)($response['http_code'] ?? 0));
    }
}
