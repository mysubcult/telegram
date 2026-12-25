<?php
/**
 * Isolated test for SmartiMenu provider, triggers, pdGate, and Telegram/MAX button templates.
 * Always rolls back synthetic DB data; sends no network requests.
 */

$root = getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3);
chdir($root);
require_once 'lib/vendor/autoload.php';
require_once 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once 'extension/lhctelegram/bootstrap/bootstrap.php';
require_once 'extension/lhctelegram/providers/SmartiConfig.php';
require_once 'extension/lhctelegram/providers/SmartiMenu.php';

use LiveHelperChatExtension\lhctelegram\providers\SmartiMenu;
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

// 1. Substantive answer detection
assertTrue(!SmartiMenu::isSubstantiveAnswer(''), 'empty text is not substantive');
assertTrue(!SmartiMenu::isSubstantiveAnswer('Как называется приложение в разделе «О программе»?'), 'short clarifying question is not substantive');
assertTrue(!SmartiMenu::isSubstantiveAnswer('Ожидайте, пожалуйста.'), 'short ack is not substantive');
assertTrue(SmartiMenu::isSubstantiveAnswer('Подробнее: https://смартдиаг.рф/subscriptions'), 'short text with link is substantive');
assertTrue(
    SmartiMenu::isSubstantiveAnswer(str_repeat('Проверьте подключение по Bluetooth и зажигание автомобиля, затем выберите нужный блок управления для диагностики. ', 2)),
    'long answer is substantive'
);

// 2. Database trigger & Telegram callback_data audit
$db = ezcDbInstance::get();
$botId = SmartiConfig::botId();
$stmt = $db->prepare('SELECT id FROM lh_generic_bot_group WHERE bot_id = :bot AND name = :name LIMIT 1');
$stmt->execute([':bot' => $botId, ':name' => '12. 📋 Интерактивное меню и оценка ответов']);
$groupId = (int)$stmt->fetchColumn();
assertTrue($groupId > 0, 'menu group exists in Bot 121');

$tStmt = $db->prepare('SELECT id, name, actions FROM lh_generic_bot_trigger WHERE bot_id = :bot AND group_id = :gid');
$tStmt->execute([':bot' => $botId, ':gid' => $groupId]);
$triggers = $tStmt->fetchAll(PDO::FETCH_ASSOC);
assertEq(count($triggers), 24, 'all 24 menu triggers exist');

$byId = [];
foreach ($triggers as $t) {
    $byId[(int)$t['id']] = $t;
    $actions = json_decode($t['actions'], true);
    assertTrue(is_array($actions) && count($actions) > 0, "trigger #{$t['id']} has valid actions JSON");

    // Every menu/feedback trigger except ai_reply_feedback must start with pdGate
    if ($t['name'] !== 'ИИ · Показать ответ с кнопками оценки') {
        assertEq($actions[0]['_id'] ?? '', 'pdGate', "trigger #{$t['id']} ({$t['name']}) starts with pdGate");
    }

    foreach ($actions as $a) {
        if (($a['type'] ?? '') === 'text' && !empty($a['content']['quick_replies'])) {
            foreach ($a['content']['quick_replies'] as $qr) {
                $label = (string)($qr['content']['name'] ?? '');
                $payload = (string)($qr['content']['payload'] ?? '');
                assertTrue(mb_strlen($label, 'UTF-8') <= 32, "button label <= 32 chars: {$label}");
                assertTrue((int)$payload > 0, "button payload is valid trigger ID: {$label} -> {$payload}");
                // Telegram callback_data format: trigger__<16hex>__<16hex>__<msgId>
                $cb = 'trigger__' . substr(md5($payload), 0, 16) . '__' . substr(md5($qr['_id']), 0, 16) . '__9999999';
                assertTrue(strlen($cb) <= 64, "Telegram callback_data <= 64 bytes: {$cb}");
                // Simulate MAX inline_keyboard JSON encoding
                $maxBtn = json_encode(['text' => $label, 'type' => 'callback', 'payload' => $cb], JSON_UNESCAPED_UNICODE);
                assertTrue($maxBtn !== false && is_array(json_decode($maxBtn, true)), "MAX button JSON valid for {$label}");
            }
        }
    }
}

// 3. Entry triggers (#2087, #2038, #2166, #2031) wired properly
foreach ([2087, 2038, 2166, 2031] as $tid) {
    $st = $db->prepare('SELECT actions FROM lh_generic_bot_trigger WHERE id = :id');
    $st->execute([':id' => $tid]);
    $acts = json_decode((string)$st->fetchColumn(), true);
    assertTrue(is_array($acts), "entry trigger #{$tid} valid JSON");
    if ($tid === 2031) {
        $hasCheck = false;
        foreach ($acts as $a) {
            if (($a['_id'] ?? '') === 'sdAiFeedbackCheck') {
                $hasCheck = true;
            }
        }
        assertTrue($hasCheck, 'trigger #2031 contains sdAiFeedbackCheck');
    } else {
        $hasButtons = false;
        foreach ($acts as $a) {
            if (($a['type'] ?? '') === 'text' && count($a['content']['quick_replies'] ?? []) === 5) {
                $hasButtons = true;
            }
        }
        assertTrue($hasButtons, "entry trigger #{$tid} has 5 main menu quick_replies");
    }
}

// 4. Isolated DB transaction: test smarti_should_show_feedback_btns and smarti_record_menu_event
$db->beginTransaction();
try {
    $chat = new erLhcoreClassModelChat();
    $chat->nick = 'Test Menu';
    $chat->dep_id = 1;
    $chat->gbot_id = $botId;
    $chat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
    $chat->time = time();
    $chat->iwh_id = 0;
    $chat->theme_id = 10;
    $chat->chat_variables = json_encode(['pd_consent' => '1']);
    $chat->saveThis();

    $botMsg = new erLhcoreClassModelmsg();
    $botMsg->chat_id = $chat->id;
    $botMsg->user_id = -2;
    $botMsg->time = time();
    $botMsg->msg = 'Тестовый ответ меню с инструкцией https://docs.смартдиаг.рф/installation/elm/';
    $botMsg->saveThis();

    $userMsg = new erLhcoreClassModelmsg();
    $userMsg->chat_id = $chat->id;
    $userMsg->user_id = 0;
    $userMsg->time = time();
    $userMsg->msg = '👎 Ответ не помог';
    $userMsg->saveThis();

    // Long answer should show feedback buttons
    $r1 = SmartiMenu::handle([
        'render' => 'smarti_should_show_feedback_btns',
        'chat' => $chat,
        'replace_array' => ['{content_1}' => str_repeat('Подробная инструкция по настройке адаптера. ', 4)],
    ]);
    assertEq($r1['validation_result'], 'valid', 'long AI reply shows feedback buttons');

    // Short clarifying question must NOT show feedback buttons
    $r2 = SmartiMenu::handle([
        'render' => 'smarti_should_show_feedback_btns',
        'chat' => $chat,
        'replace_array' => ['{content_1}' => 'Какая у вас программа?'],
    ]);
    assertEq($r2['validation_result'], '', 'short clarifying question hides feedback buttons');

    // When sd_order_pending=1 must NOT show feedback buttons
    $chat->chat_variables = json_encode(['pd_consent' => '1', 'sd_order_pending' => '1']);
    unset($chat->chat_variables_array);
    $r3 = SmartiMenu::handle([
        'render' => 'smarti_should_show_feedback_btns',
        'chat' => $chat,
        'replace_array' => ['{content_1}' => str_repeat('Текст про заказ и оплату. ', 6)],
    ]);
    assertEq($r3['validation_result'], '', 'sd_order_pending=1 hides feedback buttons');

    // Record leaf event then auto not_helped -> detects source=menu and topic=docs_dz
    $chat->chat_variables = json_encode(['pd_consent' => '1', 'sd_menu_pending_event' => 'leaf:docs_dz']);
    unset($chat->chat_variables_array);
    $chat->updateThis(['update' => ['chat_variables']]);
    $rec1 = SmartiMenu::handle(['render' => 'smarti_record_menu_event', 'chat' => $chat]);
    assertEq($rec1['validation_result'], 'valid', 'leaf event recorded');

    $chat->chat_variables_array['sd_menu_pending_event'] = 'not_helped:auto';
    $chat->chat_variables = json_encode($chat->chat_variables_array);
    $chat->updateThis(['update' => ['chat_variables']]);
    $rec2 = SmartiMenu::handle(['render' => 'smarti_record_menu_event', 'chat' => $chat]);
    assertEq($rec2['validation_result'], 'valid', 'not_helped:auto recorded');

    $st = $db->prepare('SELECT meta_msg FROM lh_msg WHERE id = :id');
    $st->execute([':id' => $userMsg->id]);
    $meta = json_decode((string)$st->fetchColumn(), true);
    assertEq($meta['content']['sd_menu_feedback']['outcome'] ?? '', 'not_helped', 'meta outcome saved');
    assertEq($meta['content']['sd_menu_feedback']['source'] ?? '', 'menu', 'auto-detected source=menu');
    assertEq($meta['content']['sd_menu_feedback']['topic'] ?? '', 'docs_dz', 'auto-detected topic=docs_dz');
    assertEq((int)($meta['content']['sd_menu_feedback']['ref_msg_id'] ?? 0), (int)$botMsg->id, 'ref_msg_id matches last bot msg');

    // OzReply department 6 is strictly excluded
    $ozChat = new erLhcoreClassModelChat();
    $ozChat->dep_id = 6;
    $ozChat->gbot_id = $botId;
    $ozChat->theme_id = 15;
    $rOz = SmartiMenu::handle([
        'render' => 'smarti_should_show_feedback_btns',
        'chat' => $ozChat,
        'replace_array' => ['{content_1}' => str_repeat('OzReply message. ', 10)],
    ]);
    assertEq($rOz['validation_result'], '', 'OzReply dep 6 excluded');

    $db->rollback();
} catch (\Throwable $e) {
    $db->rollback();
    throw $e;
}

echo "SmartiMenuTest OK\n";
