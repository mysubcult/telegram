<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function digestCheck(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

// Test local native condition and state actions only, without invoking senders.
function digestRoutingChecks(): void
{
    $triggers = [];
    $actions = [];
    foreach ([2086, 2089, 2087, 2078, 2082] as $id) {
        $triggers[$id] = erLhcoreClassModelGenericBotTrigger::fetch($id, false);
        $actions[$id] = array_column($triggers[$id]->actions_front, null, '_id');
    }
    $leaf = (int)$actions[2078]['testSoftwareGuard']['content']['attr_options']['callback_match'];
    digestCheck($leaf > 0 && (int)$actions[2082]['testButtonSoftwareGuard']['content']['attr_options']['callback_match'] === $leaf, 'Both test entry paths need the same clarification');
    $triggers[$leaf] = erLhcoreClassModelGenericBotTrigger::fetch($leaf, false);
    $actions[$leaf] = array_column($triggers[$leaf]->actions_front, null, '_id');
    digestCheck(array_keys($actions[$leaf]) === ['clearTestSelection','askTestSoftware','serialProcessPending'], 'Test clarification must preserve the pending turn');
    digestCheck(array_keys($actions[2086]) === ['pdReqDedup','pdReqMark','pdReqFile','pdReqQ','pdReqAlreadySent','pdReqMarkPrompt','pdReqText'], 'Consent must collect every message before suppressing repeated cards');

    $chat = new erLhcoreClassModelChat();
    $chat->gbot_id = 121;
    $chat->dep_id = 4;
    $chat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
    $chat->nick = 'Synthetic consent and test software';
    $chat->hash = sha1(random_bytes(24));
    $chat->time = time();
    $chat->saveThis();
    $reset = static function(array $state) use ($chat): void {
        $chat->chat_variables = json_encode($state, JSON_THROW_ON_ERROR);
        $chat->chat_variables_array = $state;
        $chat->updateThis(['update' => ['chat_variables']]);
    };
    $msg = static function(string $text) use ($chat) {
        $m = new erLhcoreClassModelmsg();
        $m->chat_id = $chat->id;
        $m->user_id = 0;
        $m->time = time();
        $m->msg = $text;
        $m->saveThis();
        return $m;
    };
    $run = static function(int $id, string $key, $m) use ($chat,$triggers,$actions) {
        $a = $actions[$id][$key];
        $p = ['chat'=>$chat, 'msg'=>$m];
        if ($a['type'] === 'conditions') return erLhcoreClassGenericBotActionConditions::process($chat, $a, $triggers[$id], $p);
        digestCheck($a['type'] === 'command' && $a['content']['command'] === 'chatvariable', 'Only local chat variable actions are allowed');
        erLhcoreClassGenericBotActionCommand::process($chat, $a, $triggers[$id], $p);
        return null;
    };
    $reset([]);
    $first = $msg('Как настроить прибор?');
    digestCheck(empty($run(2086, 'pdReqDedup', $first)['status']), 'First message must not be deduplicated');
    $run(2086, 'pdReqMark', $first);
    digestCheck((int)$run(2086, 'pdReqQ', $first)['trigger_id'] === 2089, 'Original question must be retained');
    $run(2089, 'pdQMark', $first);
    digestCheck(empty($run(2086, 'pdReqAlreadySent', $first)['status']), 'First consent card must be sent');
    $run(2086, 'pdReqMarkPrompt', $first);
    digestCheck(($run(2086, 'pdReqDedup', $first)['status'] ?? '') === 'stop', 'Repeated event must stop');
    $second = $msg('Здравствуйте');
    digestCheck(empty($run(2086, 'pdReqDedup', $second)['status']), 'Second message still needs local processing');
    $run(2086, 'pdReqMark', $second);
    digestCheck($chat->chat_variables_array['pd_consent_q'] === '1', 'A greeting must not erase the earlier question');
    digestCheck(($run(2086, 'pdReqAlreadySent', $second)['status'] ?? '') === 'stop', 'Second message must not send another consent card');
    $third = $msg('Ещё вопрос');
    $run(2086, 'pdReqMark', $third);
    digestCheck((int)$run(2086, 'pdReqQ', $third)['trigger_id'] === 2089, 'New text still records a question');
    digestCheck(($run(2086, 'pdReqAlreadySent', $third)['status'] ?? '') === 'stop', 'Third message must not repeat consent card');
    $run(2087, 'pdAgreeSet', $third);
    digestCheck((int)$run(2087, 'pdAgreeQ', $third)['trigger_id'] === 2090, 'Granting consent must resume the original question');
    $reset(['pd_consent_req_msg' => '123']);
    digestCheck(($run(2086, 'pdReqAlreadySent', $third)['status'] ?? '') === 'stop', 'Existing pre-upgrade cards are respected');

    foreach (['', 'Other', 'Diagzone', 'X-DIAG', 'ProDiag', 'X-PRO5', 'ADS'] as $program) {
        $valid = in_array($program, ['Diagzone','X-DIAG','ProDiag','X-PRO5','ADS'], true);
        foreach (['test_access', 'renewal', 'activation_after_payment', 'test_account_help'] as $task) {
            $reset(['pd_consent'=>'1','ai_action_args'=>['task'=>$task,'software'=>$program,'serial_number'=>'123456789012']]);
            $actual = (int)($run(2078, 'testSoftwareGuard', $third)['trigger_id'] ?? 0);
            digestCheck($actual === ($task === 'test_access' && !$valid ? $leaf : 0), 'Unexpected software decision for '.$task.' / '.$program);
        }
        $reset(['pd_consent'=>'1','sd_activation_task'=>'test_access','ai_action_args'=>['software'=>$program]]);
        digestCheck((int)($run(2082, 'testButtonSoftwareGuard', $third)['trigger_id'] ?? 0) === ($valid ? 0 : $leaf), 'Button software guard differs from model guard');
    }
    $reset(['pd_consent'=>'1','sd_activation_task'=>'test_access','smarty_ai_pending'=>'1','ai_function_name'=>'handoff_serial_operator','ai_action_args'=>['task'=>'test_access','serial_number'=>'123456789012']]);
    $run($leaf, 'clearTestSelection', $third);
    digestCheck($chat->chat_variables_array['smarty_ai_pending'] === '1' && $chat->chat_variables_array['ai_action_args']['serial_number'] === '123456789012', 'Clarification lost pending visitor message or serial');
    digestCheck($chat->chat_variables_array['sd_activation_task'] === '', 'A stale button choice must not override a subsequent model decision');
    echo "Smarti consent deduplication and test software native routing passed.\n";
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
    try { digestRoutingChecks(); } finally { $db->rollback(); }
}
