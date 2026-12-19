<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/**
 * Reads Smarti, order bridge, and MAX DNS retry IDs from lhctelegram
 * settings/settings.ini.php ('smarti' section), falling back to defaults
 * so isolated unit tests keep working without a live settings file.
 */
final class SmartiConfig
{
    private const DEFAULTS = [
        'bot_id' => 121,
        'rest_api_id' => 104,
        'dep_ids' => [1, 2, 4, 8, 13, 14, 15],
        'excluded_theme_ids' => [15, 21, 22],
        'consent_trigger_id' => '2087',
        'order_bridge_endpoint' => 'http://127.0.0.1:3000/api/telegram/orders',
        'max_dns_retry' => [
            'enabled' => true,
            'rest_api_id' => 85,
            'method_id' => 'temp1767254647970',
            'host' => 'platform-api2.max.ru',
        ],
    ];

    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $config = self::DEFAULTS;
        $liveFile = dirname(__DIR__) . '/settings/settings.ini.php';
        if (is_file($liveFile) && is_readable($liveFile)) {
            $loaded = include $liveFile;
            if (is_array($loaded) && isset($loaded['smarti']) && is_array($loaded['smarti'])) {
                foreach ($loaded['smarti'] as $k => $v) {
                    if ($k === 'max_dns_retry' && is_array($v)) {
                        $config['max_dns_retry'] = array_replace(self::DEFAULTS['max_dns_retry'], $v);
                    } else {
                        $config[$k] = $v;
                    }
                }
            }
        }
        self::$cache = $config;
        return self::$cache;
    }

    public static function botId(): int
    {
        return (int)(self::all()['bot_id'] ?? self::DEFAULTS['bot_id']);
    }

    public static function restApiId(): int
    {
        return (int)(self::all()['rest_api_id'] ?? self::DEFAULTS['rest_api_id']);
    }

    public static function depIds(): array
    {
        return array_map('intval', (array)(self::all()['dep_ids'] ?? self::DEFAULTS['dep_ids']));
    }

    public static function excludedThemeIds(): array
    {
        return array_map('intval', (array)(self::all()['excluded_theme_ids'] ?? self::DEFAULTS['excluded_theme_ids']));
    }

    public static function consentTriggerId(): string
    {
        return (string)(self::all()['consent_trigger_id'] ?? self::DEFAULTS['consent_trigger_id']);
    }

    public static function orderBridgeEndpoint(): string
    {
        return (string)(self::all()['order_bridge_endpoint'] ?? self::DEFAULTS['order_bridge_endpoint']);
    }

    public static function maxDnsRetry(): array
    {
        return (array)(self::all()['max_dns_retry'] ?? self::DEFAULTS['max_dns_retry']);
    }
}
