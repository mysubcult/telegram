<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function callOpCheck(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

function callOpRoutingChecks(): void
{
    $trigger2045 = erLhcoreClassModelGenericBotTrigger::fetch(2045, false);
    callOpCheck($trigger2045 instanceof erLhcoreClassModelGenericBotTrigger, 'Trigger 2045 not found');
    $actions2045 = array_column($trigger2045->actions_front, null, '_id');
    callOpCheck(isset($actions2045['callOpCondition1']), 'callOpCondition1 missing in trigger 2045');

    $condAction = $actions2045['callOpCondition1'];
    $cond = $condAction['content']['conditions'][0]['content'] ?? [];
    $ao = $condAction['content']['attr_options'] ?? [];
    callOpCheck(($cond['attr'] ?? '') === '{condition.support_work_hours}', 'Unexpected condition attr in 2045');
    callOpCheck(($cond['comp'] ?? '') === 'neq', '2045 callOpCondition1 must use neq so online hours fall through');
    callOpCheck(($cond['val'] ?? '') === 'valid', 'Unexpected condition val in 2045');
    callOpCheck((string)($ao['callback_match'] ?? '') === '2047', 'Offline branch must route to 2047');
    callOpCheck((string)($ao['callback_unmatch'] ?? '') === '', 'Online branch must not define callback_unmatch');
    callOpCheck(($ao['continue_all'] ?? false) === false, 'Offline branch must stop after calling 2047');

    // Ensure offline templates keep expected conditional branches and explain the handoff attempt.
    foreach ([2047 => 4, 2079 => 7] as $tid => $expectedCount) {
        $tr = erLhcoreClassModelGenericBotTrigger::fetch($tid, false);
        callOpCheck($tr instanceof erLhcoreClassModelGenericBotTrigger, "Trigger {$tid} not found");
        $text = '';
        foreach ($tr->actions_front as $act) {
            if (($act['type'] ?? '') === 'text') {
                $text = (string)($act['content']['text'] ?? '');
                break;
            }
        }
        $matches = [];
        preg_match_all('/\{[a-z0-9_]+__[\s\S]*?__c\[\[[\s\S]*?\]\]\}/u', $text, $matches);
        callOpCheck(count($matches[0]) === $expectedCount, "Trigger {$tid} must keep {$expectedCount} conditional blocks");
        callOpCheck(str_contains($text, 'нерабочее время') || str_contains($text, 'не работает'), "Trigger {$tid} must mention non-working hours");
        callOpCheck(str_contains($text, 'попытался подключить'), "Trigger {$tid} must explain Smarti tried to connect a specialist");
    }

    $tr2193 = erLhcoreClassModelGenericBotTrigger::fetch(2193, false);
    callOpCheck($tr2193 instanceof erLhcoreClassModelGenericBotTrigger, 'Trigger 2193 not found');
    $text2193 = '';
    foreach ($tr2193->actions_front as $act) {
        if (($act['type'] ?? '') === 'text') {
            $text2193 = (string)($act['content']['text'] ?? '');
            break;
        }
    }
    callOpCheck(str_contains($text2193, 'попытался подключить'), 'Trigger 2193 must explain Smarti tried to connect a specialist');

    // Exercise actual LHC condition evaluation in both online and offline states inside the rolled-back transaction.
    $db = ezcDbInstance::get();
    $chat = new erLhcoreClassModelChat();
    $chat->gbot_id = 121;
    $chat->dep_id = 8;
    $chat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
    $chat->nick = 'Synthetic call_operator routing';
    $chat->hash = sha1(random_bytes(24));
    $chat->time = time();
    $chat->chat_variables = json_encode(['pd_consent' => '1'], JSON_THROW_ON_ERROR);
    $chat->chat_variables_array = ['pd_consent' => '1'];
    $chat->saveThis();

    $msg = new erLhcoreClassModelmsg();
    $msg->chat_id = $chat->id;
    $msg->user_id = 0;
    $msg->time = time();
    $msg->msg = 'Нужна помощь оператора';
    $msg->saveThis();

    $params = ['chat' => $chat, 'msg' => $msg];

    // Force department 14 offline (all days -1)
    $db->query('UPDATE lh_departament SET online_hours_active=1, mod_start_hour=-1, mod_end_hour=-1, tud_start_hour=-1, tud_end_hour=-1, wed_start_hour=-1, wed_end_hour=-1, thd_start_hour=-1, thd_end_hour=-1, frd_start_hour=-1, frd_end_hour=-1, sad_start_hour=-1, sad_end_hour=-1, sud_start_hour=-1, sud_end_hour=-1 WHERE id=14');
    $offlineRes = erLhcoreClassGenericBotActionConditions::process($chat, $condAction, $trigger2045, $params);
    callOpCheck(($offlineRes['status'] ?? '') === 'stop', 'Offline call_operator must stop on match');
    callOpCheck((int)($offlineRes['trigger_id'] ?? 0) === 2047, 'Offline call_operator must jump to 2047');

    // Force department 14 online (all days 0..2359)
    $db->query('UPDATE lh_departament SET online_hours_active=1, mod_start_hour=0, mod_end_hour=2359, tud_start_hour=0, tud_end_hour=2359, wed_start_hour=0, wed_end_hour=2359, thd_start_hour=0, thd_end_hour=2359, frd_start_hour=0, frd_end_hour=2359, sad_start_hour=0, sad_end_hour=2359, sud_start_hour=0, sud_end_hour=2359 WHERE id=14');
    $onlineRes = erLhcoreClassGenericBotActionConditions::process($chat, $condAction, $trigger2045, $params);
    callOpCheck($onlineRes === null, 'Online call_operator must fall through to subsequent actions instead of stopping');

    echo "Smarti call_operator routing checks passed.\n";
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    chdir(getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3));
    require 'lib/vendor/autoload.php';
    require 'ezcomponents/Base/src/base.php';
    spl_autoload_register(['ezcBase', 'autoload'], true, false);
    erLhcoreClassSystem::init();
    ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
    $db = ezcDbInstance::get();
    $db->beginTransaction();
    try {
        callOpRoutingChecks();
    } finally {
        $db->rollback();
    }
}
