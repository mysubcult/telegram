<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/** Retry a Telegram text request only after Telegram explicitly rejects its HTML entities. */
final class TelegramRestFallback
{
    private const TRACE = '_telegram_plain_fallback';

    public static function beforeRequest($event)
    {
        if ((int)$event['restapi']->id === 12 && !isset($event['method'][self::TRACE])) {
            // Request-local object survives the native method copy and split-message calls.
            $event['method'][self::TRACE] = (object)['used' => false, 'request' => null];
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
        if ((int)$event['restapi']->id !== 12 || $trace === null || $trace->used || $trace->request === null ||
            (int)($response['http_code'] ?? 0) !== 400) {
            return;
        }
        $error = json_decode((string)($response['content_raw'] ?? ''), true);
        $payload = json_decode((string)($trace->request['body'] ?? ''), true);
        $url = parse_url($trace->url);
        if (($error['ok'] ?? null) !== false || (int)($error['error_code'] ?? 0) !== 400 ||
            stripos((string)($error['description'] ?? ''), "can't parse entities") === false ||
            ($url['host'] ?? '') !== 'api.telegram.org' ||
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
