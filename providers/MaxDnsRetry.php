<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/** One native retry for a MAX text message that hit DNS resolution timeout or HTTP 429 rate limiting. */
final class MaxDnsRetry
{
    private const TRACE = '_max_dns_retry';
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
        $cfg = SmartiConfig::maxDnsRetry();
        if (empty($cfg['enabled'])) {
            return;
        }
        $method = $event['method'];
        if ((int)$event['restapi']->id === (int)$cfg['rest_api_id'] && ($method['id'] ?? '') === (string)$cfg['method_id']
            && ($method['method'] ?? '') === 'POST' && empty($method['split_into_parts'])
            && empty($method['polling_n_times']) && !isset($method[self::TRACE])) {
            $event['method'][self::TRACE] = (object)['attempts' => 0, 'customer' => null];
        }
    }

    public static function sending($event)
    {
        $trace = $event['method_settings'][self::TRACE] ?? null;
        if ($trace === null || ++$trace->attempts !== 1) {
            return;
        }
        $cfg = SmartiConfig::maxDnsRetry();
        $url = parse_url($event['url']);
        if (($url['scheme'] ?? '') !== 'https' || ($url['host'] ?? '') !== (string)$cfg['host']
            || ($url['path'] ?? '') !== '/messages') {
            return;
        }
        $payload = json_decode((string)($event['params_request']['body'] ?? ''), true);
        if (is_string($payload['text'] ?? null) && $payload['text'] !== '') {
            $trace->customer = $event['params_customer'];
        }
    }

    public static function afterRequest($event)
    {
        $trace = $event['method'][self::TRACE] ?? null;
        $response =& $event['response'];
        // A generic timeout, even with HTTP 0, may follow a successful delivery.
        $cfg = SmartiConfig::maxDnsRetry();
        if ($trace === null || $trace->attempts !== 1 || $trace->customer === null
            || (int)$event['restapi']->id !== (int)$cfg['rest_api_id']) {
            return;
        }
        $httpCode = (int)($response['http_code'] ?? -1);
        $isDnsTimeout = $httpCode === 0
            && (string)($response['content_raw'] ?? '') === ''
            && preg_match('/\AResolving timed out after [0-9]+ milliseconds\z/', (string)($response['http_error'] ?? ''));
        $isRateLimit = $httpCode === 429;
        if (!$isDnsTimeout && !$isRateLimit) {
            return;
        }
        $customer = $trace->customer;
        $trace->customer = null;
        if ($isRateLimit) {
            self::waitSeconds(1);
        }
        // The native handler uses the final response for both message ID and warning.
        $response = \erLhcoreClassGenericBotActionRestapi::makeRequest(
            $event['restapi']->configuration_array['host'], $event['method'], $customer
        );
        syslog(LOG_INFO, ($isRateLimit ? 'max-rest-429-retry' : 'max-rest-dns-retry') . ' http=' . (int)($response['http_code'] ?? 0));
    }
}
