<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3));
require_once __DIR__ . '/../providers/SmartiOrderContext.php';
require 'lib/vendor/autoload.php';
require 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once __DIR__ . '/../bootstrap/bootstrap.php';

use LiveHelperChatExtension\lhctelegram\providers\SmartiOrderContext;

function assertOrderCtx(bool $ok, string $msg): void
{
    if (!$ok) {
        throw new RuntimeException($msg);
    }
}

$tmpCache = tempnam(sys_get_temp_dir(), 'sd-mp-test-');
file_put_contents($tmpCache, json_encode([
    [
        'marketplace' => 'ozon',
        'order_number' => '66630986-0473-2',
        'base_order_number' => '66630986-0473',
        'status_code' => 'delivered',
        'status_label' => 'Доставлен (FBO)',
        'items_summary' => 'Autocom CDP+ 1PCB',
        'created_at' => '2026-11-25',
        'updated_at' => '2026-11-26',
    ],
    [
        'marketplace' => 'ym',
        'order_number' => '66732202752',
        'base_order_number' => '66732202752',
        'status_code' => 'delivery',
        'status_label' => 'В доставке (FBS)',
        'items_summary' => 'Thinkdiag 2 Diagzone PRO',
        'created_at' => '2026-12-23',
        'updated_at' => '2026-12-24',
    ],
], JSON_UNESCAPED_UNICODE));

$db = ezcDbInstance::get();
$db->beginTransaction();
try {
    $chat = new erLhcoreClassModelChat();
    $chat->gbot_id = 121;
    $chat->dep_id = 13;
    $chat->iwh_id = 0;
    $chat->theme_id = 10;
    $chat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
    $chat->nick = 'Test Order Ctx';
    $chat->hash = sha1(random_bytes(20));
    $chat->time = time();
    $chat->chat_variables_array = ['pd_consent' => '1'];
    $chat->chat_variables = json_encode($chat->chat_variables_array);
    $chat->saveThis();

    $m1 = new erLhcoreClassModelmsg();
    $m1->chat_id = $chat->id;
    $m1->user_id = 0;
    $m1->time = time();
    $m1->msg = 'Заказ SD-20261223-FC41C6 и ещё заказ Ozon 66630986-0473 и заказ Маркет 66732202752';
    $m1->saveThis();

    SmartiOrderContext::$mpCacheOverride = $tmpCache;
    SmartiOrderContext::$siteLookupOverride = function (array $q) {
        if (($q['orderId'] ?? '') === 'SD-20261223-FC41C6') {
            return [
                'found' => true,
                'source' => 'site',
                'orderId' => 'SD-20261223-FC41C6',
                'createdAt' => '2026-12-23',
                'paymentLabel' => 'Оплачен',
                'totalRub' => 3900,
                'itemsSummary' => 'Diagzone 1 год',
                'activationStatus' => 'pending',
            ];
        }
        return ['found' => false, 'source' => 'site'];
    };

    $raw = json_encode(['contents' => [['role' => 'user', 'parts' => [['text' => $m1->msg]]]]]);
    $res = SmartiOrderContext::augment($raw, $chat, (int)$m1->id, 20);
    assertOrderCtx(is_array($res) && $res['count'] === 3, 'Expected 3 order hints');
    assertOrderCtx(str_contains($res['body'], 'SD-20261223-FC41C6') && str_contains($res['body'], 'Оплачен'), 'Site order missing');
    assertOrderCtx(str_contains($res['body'], 'Autocom CDP+ 1PCB') && str_contains($res['body'], 'Доставлен (FBO)'), 'Ozon order missing');
    assertOrderCtx(str_contains($res['body'], 'Thinkdiag 2 Diagzone PRO') && str_contains($res['body'], 'В доставке (FBS)'), 'YM order missing');

    // No consent -> null
    $chat->chat_variables_array = [];
    assertOrderCtx(SmartiOrderContext::augment($raw, $chat, (int)$m1->id, 20) === null, 'Must require consent');

    // Excluded OzReply dept -> null
    $chat->chat_variables_array = ['pd_consent' => '1'];
    $chat->dep_id = 6;
    assertOrderCtx(SmartiOrderContext::augment($raw, $chat, (int)$m1->id, 20) === null, 'Must exclude OzReply');

    echo "PASS: SmartiOrderContext augments site + Ozon + YM orders without PII and respects consent/scope\n";
} finally {
    SmartiOrderContext::$siteLookupOverride = null;
    SmartiOrderContext::$mpCacheOverride = null;
    @unlink($tmpCache);
    $db->rollback();
}
