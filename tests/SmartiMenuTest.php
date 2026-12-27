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
erLhcoreClassSystem::instance()->SiteDir = rtrim($root, '/') . '/';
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
assertEq(count($triggers), 43, 'all 43 native menu triggers exist (no page stubs)');

$pageStubCount = (int)$db->query('SELECT COUNT(*) FROM lh_generic_bot_trigger WHERE bot_id = ' . (int)$botId . ' AND id IN (2375, 2385)')->fetchColumn();
assertEq($pageStubCount, 0, 'page stub triggers #2375 and #2385 are deleted');

$arg2166 = (int)$db->query('SELECT as_argument FROM lh_generic_bot_trigger WHERE bot_id = ' . (int)$botId . ' AND id = 2166')->fetchColumn();
assertEq($arg2166, 1, 'widget greeting trigger #2166 allows as_argument = 1');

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
        assertEq($actions[1]['_id'] ?? '', 'botOnly', "trigger #{$t['id']} ({$t['name']}) guards operator chats with botOnly");
        assertEq($actions[1]['content']['conditions'][0]['content']['attr'] ?? '', 'lhc.status', "botOnly checks lhc.status in #{$t['id']}");
        assertEq($actions[1]['content']['conditions'][0]['content']['comp'] ?? '', 'neq', "botOnly uses neq in #{$t['id']}");
        assertEq($actions[1]['content']['conditions'][0]['content']['val'] ?? '', '5', "botOnly requires STATUS_BOT_CHAT (5) in #{$t['id']}");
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
            assertTrue(count($qrs) <= 10, "at most 10 buttons on flat screen in #{$t['id']} ({$t['name']})");
            foreach ($qrs as $qr) {
                $label = (string)($qr['content']['name'] ?? '');
                $payload = (string)($qr['content']['payload'] ?? '');
                if ($t['name'] !== 'ИИ · Показать ответ с кнопками оценки') {
                    assertTrue(
                        $label !== '✅ Помогло' && $label !== '👎 Ответ не помог',
                        "static menu trigger #{$t['id']} ({$t['name']}) must not contain rating button: {$label}"
                    );
                }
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

// 3. Entry triggers (#2087, #2038, #2166, #2374) & native regex condition checks
foreach ([2087, 2038, 2166, 2374] as $tid) {
    $st = $db->prepare('SELECT actions FROM lh_generic_bot_trigger WHERE id = :id');
    $st->execute([':id' => $tid]);
    $acts = json_decode((string)$st->fetchColumn(), true);
    $found = false;
    foreach ($acts as $a) {
        if (($a['type'] ?? '') === 'text' && count($a['content']['quick_replies'] ?? []) === 10) {
            $found = true;
        }
    }
    assertTrue($found, "entry trigger #{$tid} has 10 flat main menu buttons");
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
assertEq(count($checkAction['content']['conditions'] ?? []), 3, 'sdAiFeedbackCheck has 3 AND conditions');
$condIds = array_column($checkAction['content']['conditions'], '_id');
assertEq($condIds, ['sdAiFbNoOrder', 'sdAiFbNoPending', 'sdAiFbEligible'], 'sdAiFeedbackCheck checks order/pending/sd_feedback');
assertEq($checkAction['content']['conditions'][2]['content']['attr'] ?? '', '{content_2}', 'sdAiFbEligible reads {content_2}');
assertEq($checkAction['content']['conditions'][2]['content']['comp'] ?? '', 'eq', 'sdAiFbEligible uses eq');
assertEq($checkAction['content']['conditions'][2]['content']['val'] ?? '', '1', 'sdAiFbEligible expects 1');

$stRest = $db->prepare('SELECT configuration FROM lh_generic_bot_rest_api WHERE id = 104');
$stRest->execute();
$restCfg = json_decode((string)$stRest->fetchColumn(), true);
$fbMapped = 0;
foreach ($restCfg['parameters'] ?? [] as $param) {
    foreach ($param['output'] ?? [] as $out) {
        if (($out['id'] ?? '') === 'temp1707816009806' && ($out['success_location_2'] ?? '') === 'sd_feedback') {
            $fbMapped++;
        }
    }
}
assertEq($fbMapped, 2, 'REST 104 maps sd_feedback to success_location_2 in both methods');

// 4. End-to-end DB-transactional simulation of pre-chat button click on #2166 (rolled back)
$db->beginTransaction();
try {
    $chat = new erLhcoreClassModelChat();
    $chat->dep_id = 1;
    $chat->theme_id = 10;
    $chat->gbot_id = $botId;
    $chat->nick = 'Visitor Menu Click Test';
    $chat->hash = sha1(random_bytes(20));
    $chat->time = time();
    $chat->status = erLhcoreClassModelChat::STATUS_PENDING_CHAT;
    $chat->saveThis();

    erLhcoreClassChatValidator::setBot($chat, [
        'bot_id' => $botId,
        'trigger_id' => 2166,
        'trigger_button_id' => substr(md5('2381'), 0, 16) . '__' . substr(md5('🔑 Подписка и тест'), 0, 16),
        'processed' => false,
    ]);

    $msgs = $db->query('SELECT user_id, msg FROM lh_msg WHERE chat_id = ' . (int)$chat->id . ' ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
    assertTrue(count($msgs) >= 3, 'pre-chat click on #2166 creates greeting + click + PD consent prompt (got ' . count($msgs) . ')');
    $allText = implode("\n", array_column($msgs, 'msg'));
    assertTrue(str_contains($allText, 'Подписка и тест'), 'click message recorded');
    assertTrue(str_contains($allText, 'согласие на обработку персональных данных'), 'PD consent prompt shown');

    $cv = json_decode((string)$db->query('SELECT chat_variables FROM lh_chat WHERE id = ' . (int)$chat->id)->fetchColumn(), true) ?: [];
    assertEq((string)($cv['pd_consent_q'] ?? ''), '', 'menu click before consent must NOT set pd_consent_q=1');

    // Now simulate clicking "Даю согласие" (#2087) -> must open main menu directly without calling AI
    $t2087 = erLhcoreClassModelGenericBotTrigger::fetch(2087);
    erLhcoreClassGenericBotWorkflow::processTrigger($chat, $t2087, false, ['args' => []]);
    $msgsAfter = $db->query('SELECT user_id, msg, meta_msg FROM lh_msg WHERE chat_id = ' . (int)$chat->id . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    assertTrue(str_contains((string)($msgsAfter['msg'] ?? ''), 'согласие получено'), 'consent confirmation message shown');
    $metaAfter = json_decode((string)($msgsAfter['meta_msg'] ?? ''), true);
    assertEq(count($metaAfter['content']['quick_replies'] ?? []), 10, '10 menu buttons shown after consent');
} finally {
    $db->rollback();
}

echo "SmartiMenuTest (100% native + #2166 e2e) OK\n";
