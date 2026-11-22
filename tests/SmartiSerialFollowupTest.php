<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Integration check for the configured Smarti triggers. All fixture writes roll back.
// Only native conditions and local chat-variable actions are executed.
chdir(dirname(__DIR__, 3));
require 'lib/vendor/autoload.php';
require 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once 'extension/lhctelegram/bootstrap/bootstrap.php';
(new erLhcoreClassExtensionLhctelegram())->run();

function checkSerialFollowup($passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

$db = ezcDbInstance::get();
$db->beginTransaction();
try {
    $triggers = [];
    $actions = [];
    foreach ([2068, 2078, 2080, 2081, 2085, 2162, 2163] as $id) {
        $triggers[$id] = erLhcoreClassModelGenericBotTrigger::fetch($id);
        $actions[$id] = array_column($triggers[$id]->actions_front, null, '_id');
    }

    $chat = new erLhcoreClassModelChat();
    $chat->gbot_id = 121;
    $chat->dep_id = 4;
    $chat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
    $chat->nick = 'Synthetic serial follow-up';
    $chat->time = time();
    $chat->hash = sha1(random_bytes(24));
    $chat->saveThis();

    $msg = new erLhcoreClassModelmsg();
    $msg->chat_id = $chat->id;
    $msg->user_id = 0;
    $msg->time = time();
    $msg->msg = 'Синтетическое уточнение';
    $msg->saveThis();

    $reset = function (string $pending = '1', string $consent = '1', int $status = 5, string $busy = 'original') use (&$chat): void {
        $state = ['pd_consent' => $consent, 'smarty_ai_pending' => $pending, 'smarty_ai_busy' => $busy, 'smarty_ai_busy_ts' => time()];
        $chat->status = $status;
        $chat->chat_variables = json_encode($state);
        $chat->chat_variables_array = $state;
        $chat->updateThis(['update' => ['chat_variables', 'status']]);
    };

    $run = function (int $id, string $key, array $replace = []) use (&$chat, $msg, $actions, $triggers) {
        $action = $actions[$id][$key];
        $params = ['chat' => $chat, 'msg' => $msg, 'replace_array' => $replace];
        $condition = $action['content']['trigger_condition'] ?? '';
        if ($condition !== '' && !erLhcoreClassGenericBotWorkflow::evaluateTriggerCondition($condition, $chat, ['args' => $params])) {
            return null;
        }
        if ($action['type'] === 'conditions') {
            return erLhcoreClassGenericBotActionConditions::process($chat, $action, $triggers[$id], $params)['trigger_id'] ?? null;
        }
        checkSerialFollowup($action['type'] === 'command' && $action['content']['command'] === 'chatvariable', 'Test accepts only local state actions');
        erLhcoreClassGenericBotActionCommand::process($chat, $action, $triggers[$id], $params);
        return null;
    };

    $tool = function (string $function, array $args) use ($run, $actions): void {
        $replace = ['{content_1}' => 'synthetic', '{content_2}' => $function, '{content_3}' => $args, '{content_4}' => ['name' => $function]];
        $run(2068, array_key_first($actions[2068]), $replace);
        $run(2068, 'busyClearAll');
    };

    foreach ([
        ['AB12', 'renewal', 'serialGuardLetters', 2080],
        ['123', 'renewal', 'serialGuardFormat', 2081],
        ['', 'renewal', 'serialGuardEmpty', 2081],
        ['123456789012', 'unknown', 'serialGuardTask', 2085],
    ] as [$serial, $task, $branch, $leaf]) {
        $reset('');
        checkSerialFollowup((int)$run(2163, 'busyCheck') === 2162, 'Second visitor message must be marked');
        $run(2162, 'busyPending');
        $tool('handoff_serial_operator', ['serial_number' => $serial, 'task' => $task]);
        $run(2078, 'busyClearAll');
        checkSerialFollowup((int)$run(2078, $branch) === $leaf, 'Unexpected clarification route for '.$branch);
        $stale = clone $chat;
        checkSerialFollowup((int)$run($leaf, 'serialProcessPending') === 2161, 'Clarification must run the existing follow-up');
        $chat = $stale;
        checkSerialFollowup(!$run($leaf, 'serialProcessPending'), 'A stale callback must not claim the same follow-up');
    }

    foreach (['call_operator', 'call_sales', 'call_service', 'submit_purchase_details', 'unknown'] as $function) {
        $reset();
        $tool($function, ['summary' => 'Synthetic']);
        checkSerialFollowup(empty($chat->chat_variables_array['smarty_ai_pending']), 'Non-serial tool must clear pending');
    }
    $reset();
    $tool('handoff_serial_operator', ['serial_number' => '123456789012', 'task' => 'renewal']);
    $run(2078, 'busyClearAll');
    $run(2078, 'serialFinishClearPending');
    checkSerialFollowup((int)$run(2078, 'sdAlways') === 2082 && empty($chat->chat_variables_array['smarty_ai_pending']), 'Valid serial must keep the native handoff');

    foreach ([['', '1', 5, ''], ['1', '', 5, ''], ['1', '1', 1, ''], ['1', '1', 0, ''], ['1', '1', 5, 'newer']] as $state) {
        $reset(...$state);
        checkSerialFollowup(!$run(2081, 'serialProcessPending'), 'No claim for missing pending/consent, human routing or superseding work');
    }
    echo "Smarti serial follow-up checks passed.\n";
} finally {
    $db->rollback();
}
