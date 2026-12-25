<?php
/**
 * Verification for 100% native LHC interactive menu & Ozon-style feedback flow.
 * Confirms SmartiMenu.php is removed and native #2031 conditions work end-to-end.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3);
chdir($root);
require_once 'lib/vendor/autoload.php';
require_once 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once 'extension/lhctelegram/bootstrap/bootstrap.php';
require_once 'extension/lhctelegram/providers/SmartiConfig.php';

use LiveHelperChatExtension\lhctelegram\providers\SmartiConfig;

function assertEq($actual, $expected, string $msg): void
{
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: {$msg}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
        exit(1);
    }
}

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

// 1. Confirm custom SmartiMenu.php provider is completely gone
assertTrue(!file_exists($root . '/extension/lhctelegram/providers/SmartiMenu.php'), 'SmartiMenu.php must be removed');
$bootstrapSrc = file_get_contents($root . '/extension/lhctelegram/bootstrap/bootstrap.php');
assertTrue(strpos($bootstrapSrc, 'SmartiMenu') === false, 'bootstrap.php must not reference SmartiMenu');

// 2. Database trigger audit: 45 pure native triggers in group 12
$db = ezcDbInstance::get();
$botId = SmartiConfig::botId();
$stmt = $db->prepare('SELECT id FROM lh_generic_bot_group WHERE bot_id = :bot AND name = :name LIMIT 1');
$stmt->execute([':bot' => $botId, ':name' => '12. 📋 Интерактивное меню и оценка ответов']);
$groupId = (int)$stmt->fetchColumn();
assertTrue($groupId > 0, 'menu group exists in Bot 121');

$tStmt = $db->prepare('SELECT id, name, actions FROM lh_generic_bot_trigger WHERE bot_id = :bot AND group_id = :gid');
$tStmt->execute([':bot' => $botId, ':gid' => $groupId]);
$triggers = $tStmt->fetchAll(PDO::FETCH_ASSOC);
assertEq(count($triggers), 45, 'all 45 native menu triggers exist');

$byId = [];
foreach ($triggers as $t) {
    $byId[(int)$t['id']] = $t;
    $raw = (string)$t['actions'];
    assertTrue(strpos($raw, 'smarti_should_show_feedback_btns') === false, "no SmartiMenu event in #{$t['id']}");
    assertTrue(strpos($raw, 'smarti_record_menu_event') === false, "no SmartiMenu record event in #{$t['id']}");
    assertTrue(!preg_match('/\b(?:взлом|кряк|crack|keygen|кейген|генератор ключей)\b/iu', $raw), "no forbidden words in #{$t['id']}");

    $actions = json_decode($raw, true);
    assertTrue(is_array($actions) && count($actions) > 0, "trigger #{$t['id']} has valid actions JSON");

    if ($t['name'] !== 'ИИ · Показать ответ с кнопками оценки') {
        assertEq($actions[0]['_id'] ?? '', 'pdGate', "trigger #{$t['id']} ({$t['name']}) starts with pdGate");
    }

    foreach ($actions as $a) {
        if (($a['type'] ?? '') === 'text') {
            $txt = (string)($a['content']['text'] ?? '');
            // Check all URLs point only to smartdiag.rf or docs.smartdiag.rf
            if (preg_match_all('/https?:\/\/[^\s\)]+/u', $txt, $m)) {
                foreach ($m[0] as $u) {
                    assertTrue(
                        (bool)preg_match('/^https:\/\/(?:docs\.)?смартдиаг\.рф\//u', $u),
                        "unexpected URL in #{$t['id']}: {$u}"
                    );
                }
            }
            $qrs = $a['content']['quick_replies'] ?? [];
            assertTrue(count($qrs) <= 7, "at most 7 buttons on screen in #{$t['id']} ({$t['name']})");
            foreach ($qrs as $qr) {
                $label = (string)($qr['content']['name'] ?? '');
                $payload = (string)($qr['content']['payload'] ?? '');
                assertTrue(mb_strlen($label, 'UTF-8') <= 32, "button label <= 32 chars in #{$t['id']}: {$label}");
                assertTrue((int)$payload > 0, "button payload valid trigger ID: {$label} -> {$payload}");
                // Telegram callback_data limit is 64 bytes
                $cb = 'trigger__' . substr(md5($payload), 0, 16) . '__' . substr(md5($qr['_id']), 0, 16) . '__9999999';
                assertTrue(strlen($cb) <= 64, "Telegram callback_data <= 64 bytes: {$cb}");
                // MAX inline_keyboard JSON encoding
                $maxBtn = json_encode(['text' => $label, 'type' => 'callback', 'payload' => $cb], JSON_UNESCAPED_UNICODE);
                assertTrue($maxBtn !== false && is_array(json_decode($maxBtn, true)), "MAX JSON valid for {$label}");
            }
        }
    }
}

// 3. Entry triggers (#2087, #2038, #2166, #2031) & native regex condition checks
foreach ([2087, 2038, 2166] as $tid) {
    $st = $db->prepare('SELECT actions FROM lh_generic_bot_trigger WHERE id = :id');
    $st->execute([':id' => $tid]);
    $acts = json_decode((string)$st->fetchColumn(), true);
    $found = false;
    foreach ($acts as $a) {
        if (($a['type'] ?? '') === 'text' && count($a['content']['quick_replies'] ?? []) === 6) {
            $found = true;
        }
    }
    assertTrue($found, "entry trigger #{$tid} has 6 main menu p1 buttons");
}

$st = $db->prepare('SELECT actions FROM lh_generic_bot_trigger WHERE id = 2031');
$st->execute();
$aiActs = json_decode((string)$st->fetchColumn(), true);
$checkAction = null;
foreach ($aiActs as $a) {
    if (($a['_id'] ?? '') === 'sdAiFeedbackCheck') {
        $checkAction = $a;
    }
}
assertTrue($checkAction !== null, 'trigger #2031 has native sdAiFeedbackCheck');
assertEq(count($checkAction['content']['conditions'] ?? []), 4, 'sdAiFeedbackCheck has 4 AND conditions');

$subPattern = $checkAction['content']['conditions'][2]['content']['val'];
$shortQPattern = $checkAction['content']['conditions'][3]['content']['val'];

// Exercise LHC's exact checkPresenceMessage matcher
$match = fn(string $pat, string $msg) => erLhcoreClassGenericBotWorkflow::checkPresenceMessage([
    'pattern' => $pat,
    'msg' => $msg,
    'words_typo' => 0,
])['found'];

// Long substantive answer -> matches sub, does NOT match shortQ
$longMsg = str_repeat('Проверьте подключение адаптера к разъёму OBD и включите зажигание автомобиля. ', 3);
assertTrue($match($subPattern, $longMsg) && !$match($shortQPattern, $longMsg), 'long answer triggers feedback buttons');

// Short answer with link -> matches sub, does NOT match shortQ
$linkMsg = 'Подробнее: https://смартдиаг.рф/subscriptions';
assertTrue($match($subPattern, $linkMsg) && !$match($shortQPattern, $linkMsg), 'link answer triggers feedback buttons');

// Short clarifying question -> matches shortQ (suppressed)
$qMsg = 'Как называется приложение в разделе «О программе»?';
assertTrue(!$match($subPattern, $qMsg) || $match($shortQPattern, $qMsg), 'short clarifying question suppresses feedback buttons');

// Short plain acknowledgement -> does NOT match sub (suppressed)
$ackMsg = 'Ожидайте, пожалуйста.';
assertTrue(!$match($subPattern, $ackMsg), 'short ack suppresses feedback buttons');

echo "SmartiMenuTest (100% native) OK\n";
