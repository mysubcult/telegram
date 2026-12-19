<?php

use LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator as Operator;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../providers/SmartiConfig.php';
require_once __DIR__ . '/../providers/TelegramLiveHelperChatOperator.php';

// The real shutdown callback runs at process exit. No database, Redis or Telegram transport is loaded.
class erLhcoreClassModule
{
    public static $module = 'genericbot';
    public static $view = 'buttonclicked';
    public static function getModuleName() { return self::$module; }
    public static function getCurrentView() { return self::$view; }
}

class erLhcoreClassModelChat
{
    public static $chats = [];
    public static function fetch($id, $useCache)
    {
        if ($useCache) {
            throw new RuntimeException('The shutdown callback reused a stale chat');
        }
        return self::$chats[$id] ?? false;
    }
}

class erLhcoreClassModelTelegramChat
{
    public static $attempts = [];
    public static function getList($params)
    {
        self::$attempts[] = $params['filter']['chat_id_internal'];
        return [];
    }
}

function click($id, $payload = '2087', $bot = 121, $webhook = 0)
{
    $chat = (object)['id' => $id, 'online_user_id' => 0, 'gbot_id' => $bot, 'iwh_id' => $webhook];
    erLhcoreClassModelChat::$chats[$id] = $chat;
    Operator::triggerClicked(['chat' => $chat, 'payload' => $payload]);
}

function expectAttempts(array $expected)
{
    if (erLhcoreClassModelTelegramChat::$attempts !== $expected) {
        throw new RuntimeException('Unexpected delivery attempts: ' . json_encode(erLhcoreClassModelTelegramChat::$attempts));
    }
}

click(10); // Consent in Smarti's web widget.
expectAttempts([]);
click(11, '2088'); // Another button.
click(12, '2087', 120); // A different bot.
click(13, '2087', 121, 7); // Incoming webhook chat.
erLhcoreClassModule::$module = 'webhooks';
click(14);
erLhcoreClassModule::$module = 'genericbot';
erLhcoreClassModule::$view = 'other';
click(15);
expectAttempts([11, 12, 13, 14, 15]);

erLhcoreClassModule::$view = 'buttonclicked';
click(16);
unset(erLhcoreClassModelChat::$chats[16]); // Chat removed after commit.
$directory = getcwd();
chdir(sys_get_temp_dir());
register_shutdown_function(static function () use ($directory) {
    if (getcwd() !== $directory) {
        throw new RuntimeException('LHC working directory was not restored');
    }
    expectAttempts([11, 12, 13, 14, 15, 10]);
    echo "PASS: only Smarti web consent mirrors after request shutdown; removed chat skipped\n";
});
