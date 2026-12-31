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

function expectAttempts(array $expected, string $label)
{
    if (erLhcoreClassModelTelegramChat::$attempts !== $expected) {
        throw new RuntimeException("Unexpected delivery attempts ({$label}): " . json_encode(erLhcoreClassModelTelegramChat::$attempts));
    }
}

// All genericbot/buttonclicked clicks must defer to shutdown (consent and menu buttons alike).
click(10); // Smarti web consent
click(11, '2088'); // Regular menu button
click(11, '2089'); // Duplicate click on same chat id in one request -> deduplicated
click(12, '2087', 120); // Another bot
click(13, '2087', 121, 7); // Incoming webhook chat via buttonclicked
expectAttempts([], 'buttonclicked deferred');

// webhooks/incoming must also defer to shutdown.
erLhcoreClassModule::$module = 'webhooks';
erLhcoreClassModule::$view = 'incoming';
click(14, '2088', 121, 11);
expectAttempts([], 'webhooks/incoming deferred');

// Other modules/views stay synchronous.
erLhcoreClassModule::$module = 'genericbot';
erLhcoreClassModule::$view = 'other';
click(15);
erLhcoreClassModule::$module = 'chat';
erLhcoreClassModule::$view = 'other';
click(17);
expectAttempts([15, 17], 'non-deferrable sync');

// Deleted chat after commit must be skipped cleanly.
erLhcoreClassModule::$module = 'genericbot';
erLhcoreClassModule::$view = 'buttonclicked';
click(16);
unset(erLhcoreClassModelChat::$chats[16]);

$directory = getcwd();
chdir(sys_get_temp_dir());
register_shutdown_function(static function () use ($directory) {
    if (getcwd() !== $directory) {
        throw new RuntimeException('LHC working directory was not restored');
    }
    expectAttempts([15, 17, 10, 11, 12, 13, 14], 'shutdown order & dedupe');
    echo "PASS: buttonclicked and webhooks/incoming defer and deduplicate; non-deferrable stays sync; removed chat skipped\n";
});
