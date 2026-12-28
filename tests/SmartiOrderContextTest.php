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
    [
        'marketplace' => 'wb',
        'order_number' => 'ab12cd34ef56.0123456789.01234567.01234567',
        'base_order_number' => '9876543210123456789',
        'status_code' => 'delivered',
        'status_label' => 'Доставлен / выкуплен',
        'items_summary' => 'Автосканер ELM327',
        'created_at' => '2026-12-18',
        'updated_at' => '2026-12-21',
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
                'deviceGroups' => ['Mucar BT200 / Ediag Mini / Thinkcar Pro'],
                'serialNumbers' => ['989140775450'],
                'orderComment' => 'Продление прошлой подписки',
                'isRenewalHint' => true,
                'activationStatus' => 'pending',
                'shipmentStatus' => 'pending',
                'deliveryLabel' => 'Ozon Доставка',
            ];
        }
        return ['found' => false, 'source' => 'site'];
    };

    $raw = json_encode(['contents' => [['role' => 'user', 'parts' => [['text' => $m1->msg]]]]]);
    $res = SmartiOrderContext::augment($raw, $chat, (int)$m1->id, 20);
    assertOrderCtx(is_array($res) && $res['count'] === 3, 'Expected 3 order hints');
    assertOrderCtx(str_contains($res['body'], 'SD-20261223-FC41C6') && str_contains($res['body'], 'Оплачен'), 'Site order missing');
    assertOrderCtx(str_contains($res['body'], 'группа прибора: Mucar BT200 / Ediag Mini / Thinkcar Pro'), 'Site deviceGroup missing');
    assertOrderCtx(str_contains($res['body'], 'серийник в заказе: 989140775450'), 'Site serial missing');
    assertOrderCtx(str_contains($res['body'], 'комментарий к заказу: Продление прошлой подписки') && str_contains($res['body'], '(указано продление)'), 'Site comment/renewal missing');
    assertOrderCtx(str_contains($res['body'], 'доставка: готовится к отправке (Ozon Доставка)'), 'Site deliveryLabel missing on pending shipment');
    // Done shipment without carrier falls back to deliveryLabel
    SmartiOrderContext::$siteLookupOverride = fn(array $q) => ($q['orderId'] ?? '') === 'SD-20261223-FC41C6'
        ? ['found' => true, 'source' => 'site', 'orderId' => 'SD-20261223-FC41C6', 'paymentLabel' => 'Оплачен', 'shipmentStatus' => 'done', 'shippedAt' => '2026-12-27', 'deliveryLabel' => 'Ozon Доставка']
        : ['found' => false, 'source' => 'site'];
    $doneRes = SmartiOrderContext::augment($raw, $chat, (int)$m1->id, 20);
    assertOrderCtx(is_array($doneRes) && str_contains($doneRes['body'], 'отправлен 2026-12-27 (Ozon Доставка)'), 'Site deliveryLabel fallback missing on done shipment');
    assertOrderCtx(str_contains($res['body'], 'Autocom CDP+ 1PCB') && str_contains($res['body'], 'Доставлен (FBO)'), 'Ozon order missing');
    assertOrderCtx(str_contains($res['body'], 'Thinkdiag 2 Diagzone PRO') && str_contains($res['body'], 'В доставке (FBS)'), 'YM order missing');

    // YM shorthand "ЯМ" without word "заказ" must still match
    $ymShortMsg = new erLhcoreClassModelmsg();
    $ymShortMsg->chat_id = $chat->id;
    $ymShortMsg->user_id = 0;
    $ymShortMsg->time = time();
    $ymShortMsg->msg = 'Приобрел Thinkdiag 2, 66732202752, ЯМ';
    $ymShortMsg->saveThis();
    $ymShortRes = SmartiOrderContext::augment(json_encode(['contents' => [['role' => 'user', 'parts' => [['text' => $ymShortMsg->msg]]]]]), $chat, (int)$ymShortMsg->id, 1);
    assertOrderCtx(is_array($ymShortRes) && str_contains($ymShortRes['body'], 'Thinkdiag 2 Diagzone PRO'), 'YM shorthand "ЯМ" order missing');

    // WB srid (dotted, >40 chars) and gNumber must both match
    $wbSridMsg = new erLhcoreClassModelmsg();
    $wbSridMsg->chat_id = $chat->id;
    $wbSridMsg->user_id = 0;
    $wbSridMsg->time = time();
    $wbSridMsg->msg = 'Заказ WB ab12cd34ef56.0123456789.01234567.01234567 и проверьте docs.smartdiag.rf';
    $wbSridMsg->saveThis();
    $wbRes = SmartiOrderContext::augment(json_encode(['contents' => [['role' => 'user', 'parts' => [['text' => $wbSridMsg->msg]]]]]), $chat, (int)$wbSridMsg->id, 1);
    assertOrderCtx(is_array($wbRes) && str_contains($wbRes['body'], 'Доставлен / выкуплен') && str_contains($wbRes['body'], 'Автосканер ELM327'), 'WB srid order missing');

    $wbGnumMsg = new erLhcoreClassModelmsg();
    $wbGnumMsg->chat_id = $chat->id;
    $wbGnumMsg->user_id = 0;
    $wbGnumMsg->time = time();
    $wbGnumMsg->msg = 'Мой заказ на Wildberries 9876543210123456789';
    $wbGnumMsg->saveThis();
    $wbGRes = SmartiOrderContext::augment(json_encode(['contents' => [['role' => 'user', 'parts' => [['text' => $wbGnumMsg->msg]]]]]), $chat, (int)$wbGnumMsg->id, 1);
    assertOrderCtx(is_array($wbGRes) && str_contains($wbGRes['body'], 'Доставлен / выкуплен'), 'WB gNumber order missing');

    // No consent -> null
    $chat->chat_variables_array = [];
    assertOrderCtx(SmartiOrderContext::augment($raw, $chat, (int)$m1->id, 20) === null, 'Must require consent');

    // Excluded OzReply dept -> null
    $chat->chat_variables_array = ['pd_consent' => '1'];
    $chat->dep_id = 6;
    assertOrderCtx(SmartiOrderContext::augment($raw, $chat, (int)$m1->id, 20) === null, 'Must exclude OzReply');

    // Serial lookup triggered by "подписка" / "срок" (chat #28298)
    $chat->dep_id = 13;
    SmartiOrderContext::$siteLookupOverride = fn(array $q) => ($q['serialNumber'] ?? '') === '988431026816'
        ? ['found' => true, 'source' => 'site', 'orderId' => 'SD-20260110-112233', 'paymentLabel' => 'Оплачен', 'activationStatus' => 'done', 'expiresOn' => '2027-01-10']
        : ['found' => false, 'source' => 'site'];
    $expiryMsg = new erLhcoreClassModelmsg();
    $expiryMsg->chat_id = $chat->id;
    $expiryMsg->user_id = 0;
    $expiryMsg->time = time();
    $expiryMsg->msg = 'Хочу узнать срок, действует ли подписка на 988431026816?';
    $expiryMsg->saveThis();
    $expiryRes = SmartiOrderContext::augment(json_encode(['contents' => [['role' => 'user', 'parts' => [['text' => $expiryMsg->msg]]]]]), $chat, (int)$expiryMsg->id, 1);
    assertOrderCtx(is_array($expiryRes) && str_contains($expiryRes['body'], 'SD-20260110-112233') && str_contains($expiryRes['body'], '2027-01-10'), 'Serial lookup must trigger on подписка/срок');

    // Direct marketplace lookup helper + short status formatting
    $mpFound = SmartiOrderContext::lookupMarketplace('66630986-0473');
    assertOrderCtx(is_array($mpFound) && ($mpFound['order_number'] ?? '') === '66630986-0473-2', 'lookupMarketplace should match base_order_number');
    $mpShort = SmartiOrderContext::formatMpShortStatus($mpFound);
    assertOrderCtx(str_contains($mpShort, 'Ozon: Доставлен (FBO)') && str_contains($mpShort, 'Autocom CDP+ 1PCB'), 'formatMpShortStatus mismatch: ' . $mpShort);
    assertOrderCtx(SmartiOrderContext::lookupMarketplace('00000000-9999') === null, 'Unknown mp order must return null');

    // In-memory index must reload automatically when cache file changes (mtime/size)
    $updatedRows = [
        [
            'marketplace' => 'ozon',
            'order_number' => '11112222-3333-1',
            'base_order_number' => '11112222-3333',
            'status_code' => 'delivering',
            'status_label' => 'В доставке (FBS)',
            'items_summary' => 'Thinkdiag 2',
            'created_at' => '2026-12-28',
            'updated_at' => '2026-12-28',
        ],
    ];
    file_put_contents($tmpCache, json_encode($updatedRows, JSON_UNESCAPED_UNICODE));
    touch($tmpCache, time() + 2);
    $reloaded = SmartiOrderContext::lookupMarketplace('11112222-3333');
    assertOrderCtx(is_array($reloaded) && ($reloaded['status_label'] ?? '') === 'В доставке (FBS)', 'Index cache must reload after file update');
    assertOrderCtx(SmartiOrderContext::lookupMarketplace('66630986-0473') === null, 'Old order should be gone after reload');

    echo "PASS: SmartiOrderContext augments site + Ozon + YM + WB (srid/gNumber) orders without PII and respects consent/scope\n";
} finally {
    SmartiOrderContext::$siteLookupOverride = null;
    SmartiOrderContext::$mpCacheOverride = null;
    @unlink($tmpCache);
    $db->rollback();
}
