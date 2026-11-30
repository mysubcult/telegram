<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/** Called inside the migration's rollback transaction. Transport is isolated. */
function smarti_feedback_verify_native(array $manifest): void
{
    if (($manifest['mode'] ?? '') !== 'preview') throw new RuntimeException('Synthetic integration requires rollback preview mode');
    require_once '/var/www/html/livehelperchat/lhc_web/extension/lhctelegram/providers/SmartiFeedback.php';
    $assert = static function ($ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
    $ids = $manifest['ids'];
    $db = ezcDbInstance::get();
    erLhcoreClassSystem::instance()->SiteDir = '/var/www/html/livehelperchat/lhc_web/';
    erLhcoreClassSystem::setSiteAccess('site_admin');
    $property = new ReflectionProperty(erLhcoreClassChatEventDispatcher::class, 'evenDispather');
    $previousDispatcher = $property->getValue();
    $dispatcher = new erLhcoreClassChatEventDispatcher();
    $dispatcher->webhooksSet = true;
    $dispatcher->globalListenersSet = true;
    $property->setValue(null, $dispatcher);
    $dispatcher->listen('chat.genericbot_event_handler', \LiveHelperChatExtension\lhctelegram\providers\SmartiFeedback::class . '::handle');
    $previousBackground = erLhcoreClassSystem::instance()->backgroundMode;
    erLhcoreClassSystem::instance()->backgroundMode = true;
    $kind = 'feedback_only'; $httpCalls = 0; $duringHttp = null; $failure = '';
    $dispatcher->listen('chat.rest_api_make_request', static function ($params) use (&$kind, &$httpCalls, &$duringHttp, &$failure, $ids, $assert) {
        $assert((int)$params['params_customer']['rest_api']->id === $ids['rest_api'], 'Unexpected outbound REST request blocked');
        $body = json_decode($params['params_request']['body'] ?? '', true, 512, JSON_THROW_ON_ERROR);
        $assert(is_string($body['messages'][1]['content'] ?? null), 'Native REST must send escaped scalar input');
        $input = json_decode($body['messages'][1]['content'], true, 512, JSON_THROW_ON_ERROR);
        $assert(is_int($input['request_id'] ?? null) && is_string($input['message'] ?? null), 'Native REST input shape');
        $httpCalls++;
        $replyKind = $kind;
        if ($duringHttp) { $callback = $duringHttp; $duringHttp = null; $callback($params['params_customer']['chat']); }
        $result = ['request_id'=>$input['request_id'], 'kind'=>$replyKind, 'sentiment'=>'suggestion', 'needs_help'=>$replyKind !== 'feedback_only'];
        $content = $failure === 'json' ? '{broken' : ($failure === 'injection' ? '{},"pd_consent":"forged"' : json_encode($result));
        if ($failure === 'empty') $content = '';
        return ['status'=>erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'processed'=>true,
            'http_response'=>json_encode(['choices'=>[['message'=>['content'=>$content]]]]), 'http_error'=>'', 'http_code'=>$failure === 'http' ? 503 : 200];
    });
    $run = static function ($chat, int $id, $msg = null): void {
        $trigger = erLhcoreClassModelGenericBotTrigger::fetch($id);
        unset($trigger->actions_front);
        erLhcoreClassGenericBotWorkflow::processTrigger($chat, $trigger, true, ['args'=>['chat'=>$chat,'msg'=>$msg]]);
    };
    $saveVars = static function ($chat, array $vars): void {
        $chat->chat_variables = json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $chat->chat_variables_array = $vars;
        $chat->updateThis(['update'=>['chat_variables']]);
    };
    $fresh = static function ($chat) { $chat->syncAndLock(); unset($chat->chat_variables_array); return $chat->chat_variables_array; };
    $message = static function ($chat, int $role, string $text, ?int $at = null) {
        $msg = new erLhcoreClassModelmsg(); $msg->chat_id = $chat->id; $msg->user_id = $role;
        $msg->msg = $text; $msg->time = $at ?? time(); $msg->name_support = 'Synthetic'; $msg->saveThis();
        $chat->last_msg_id = $msg->id;
        if ($role === 0) $chat->last_user_msg_time = $msg->time;
        else $chat->last_op_msg_time = $msg->time;
        $chat->updateThis(['update'=>['last_msg_id','last_user_msg_time','last_op_msg_time']]);
        return $msg;
    };
    $fixture = static function (int $status = 5) use ($saveVars, $message) {
        $chat = new erLhcoreClassModelChat(); $chat->dep_id = 4; $chat->gbot_id = 121;
        $chat->status = $status; $chat->user_id = $status === 1 ? 1 : 0; $chat->time = time() - 50000;
        $chat->nick = 'Synthetic feedback verification'; $chat->hash = sha1(random_bytes(24)); $chat->saveThis();
        $saveVars($chat, ['pd_consent'=>'1']);
        $message($chat, 0, 'Как подключить прибор?', time() - 49010);
        $message($chat, $status === 1 ? 1 : -2, 'Для подключения откройте настройки Bluetooth и выберите диагностический прибор.', time() - 49000);
        return $chat;
    };
    try {
        // Retain each production path in the receipt, replace only its leaf for this isolated test.
        foreach ([2033=>'sd_test_bot_continued',2057=>'sd_test_human_continued'] as $id=>$variable) {
            $trigger = erLhcoreClassModelGenericBotTrigger::fetch($id);
            $actions = $id === 2057 ? array_slice($trigger->actions_front, 0, 3) : [];
            $actions[] = ['_id'=>'syntheticContinuation','type'=>'command','content'=>['command'=>'chatvariable','payload'=>json_encode([$variable=>'1'])]];
            $trigger->actions = json_encode($actions); $trigger->saveThis(); unset($trigger->actions_front);
        }
        // Full native invite -> REST output mapping -> tag -> thanks -> close.
        $chat = $fixture(); $run($chat, $ids['timer']); $vars = $fresh($chat);
        $assert($chat->status == 1 && $vars['sd_feedback']['phase'] === 'waiting', 'Native invitation must pause bot and mark waiting');
        $inviteId = $vars['sd_feedback']['invite_msg_id'];
        $run($chat, $ids['timer']);
        $assert($fresh($chat)['sd_feedback']['invite_msg_id'] === $inviteId, 'Repeated timer must not invite twice');
        $msg = $message($chat, 0, 'Отзыв: второй шаг с кавычками "Bluetooth" был непонятен, но теперь всё работает.');
        $run($chat, 2057, $msg); $vars = $fresh($chat);
        $assert($vars['sd_feedback']['phase'] === 'feedback', 'Native REST result must enter feedback grace');
        $tag = erLhcoreClassModelmsg::fetch($msg->id)->meta_msg_array['content']['smarti_feedback'] ?? [];
        $assert(($tag['kind'] ?? '') === 'feedback_only' && ($tag['needs_help'] ?? true) === false, 'Original visitor message must be tagged');
        $assert(isset($tag['classified_at']), 'Feedback timestamp must be available for digest');
        $before = erLhcoreClassModelmsg::getCount(['filter'=>['chat_id'=>$chat->id]]);
        $run($chat, 2057, $msg);
        $assert(erLhcoreClassModelmsg::getCount(['filter'=>['chat_id'=>$chat->id]]) === $before, 'Duplicate incoming callback must not thank twice');
        $vars = $fresh($chat); $vars['sd_feedback']['close_after'] = time() - 1; $saveVars($chat, $vars);
        $run($chat, $ids['timer']); $fresh($chat); $assert($chat->status == 2, 'Native close must close pure feedback after grace');

        // A question goes back to the existing assistant entry.
        $kind = 'question'; $chat = $fixture(); $run($chat, $ids['timer']);
        $msg = $message($chat, 0, 'Как обновить прошивку?'); $run($chat, 2057, $msg); $vars = $fresh($chat);
        $assert($chat->status == 5 && ($vars['sd_test_bot_continued'] ?? '') === '1', 'Question must restore existing bot path');

        foreach (['http','empty','json','injection'] as $failure) {
            $chat = $fixture(); $run($chat, $ids['timer']);
            $msg = $message($chat, 0, 'У меня остался вопрос, помогите.'); $run($chat, 2057, $msg); $vars = $fresh($chat);
            $assert($chat->status == 5 && ($vars['sd_test_bot_continued'] ?? '') === '1', 'REST failure must restore assistance: '.$failure);
            $assert(($vars['pd_consent'] ?? '') === '1', 'Untrusted classifier text must not alter adjacent chat variables');
        }
        $failure = '';

        // Mixed feedback remains visible, while the human assistance path continues.
        $kind = 'mixed'; $chat = $fixture(1); $run($chat, $ids['timer']);
        $msg = $message($chat, 0, 'Инструкция непонятна, подключение не работает. Помогите.');
        $run($chat, 2057, $msg); $vars = $fresh($chat);
        $assert($chat->status == 1 && ($vars['sd_test_human_continued'] ?? '') === '1', 'Mixed response must retain human assistance');
        $assert((erLhcoreClassModelmsg::fetch($msg->id)->meta_msg_array['content']['smarti_feedback']['kind'] ?? '') === 'mixed', 'Mixed feedback must be tagged');

        // A newer question during classification must defeat the older pure-feedback result.
        $kind = 'feedback_only'; $chat = $fixture(); $run($chat, $ids['timer']);
        $msg = $message($chat, 0, 'Спасибо, всё понятно.');
        $duringHttp = static function ($chat) use ($message, &$kind) { $message($chat, 0, 'А как оплатить продление?'); $kind = 'mixed'; };
        $run($chat, 2057, $msg); $vars = $fresh($chat);
        $assert($chat->status == 5 && ($vars['sd_test_bot_continued'] ?? '') === '1', 'Burst question must continue assistance');
        $assert(($vars['sd_feedback']['phase'] ?? '') === 'continued', 'Stale feedback result must not schedule closure');

        // Silent closure is native; a later visitor message cancels pure-feedback closure.
        $chat = $fixture(); $run($chat, $ids['timer']); $vars = $fresh($chat);
        $vars['sd_feedback']['silent_close_at'] = time() - 1; $saveVars($chat, $vars);
        $run($chat, $ids['timer']); $fresh($chat); $assert($chat->status == 2, 'Silence deadline must use native close');
        $kind = 'feedback_only'; $chat = $fixture(); $run($chat, $ids['timer']);
        $msg = $message($chat, 0, 'Спасибо, всё получилось.'); $run($chat, 2057, $msg); $vars = $fresh($chat);
        $vars['sd_feedback']['close_after'] = time() - 1; $saveVars($chat, $vars);
        $message($chat, 0, 'Ещё один вопрос!'); $run($chat, $ids['timer']); $fresh($chat);
        $assert($chat->status == 1, 'Unprocessed visitor message must cancel closure');
        // The actual continuous-hook prefilter includes both idle candidates and recent feedback.
        $hook = erLhcoreClassModelChatWebhook::fetch($ids['webhook']);
        $matchesHook = static function ($chat) use ($hook): bool {
            erLhcoreClassGenericBotWorkflow::$triggerNameDebug = [];
            erLhcoreClassChatWebhookContinuous::processEvent(['log'=>true,'chat'=>$chat,'webhook'=>$hook]);
            return in_array('VALID', erLhcoreClassGenericBotWorkflow::$triggerNameDebug, true);
        };
        $chat = $fixture(); $chat->dep_id = 1;
        $assert($matchesHook($chat), 'Idle support candidate must reach timer');
        $chat->last_user_msg_time = time();
        $assert(!$matchesHook($chat), 'Fresh conversation must not reach timer');
        $saveVars($chat, ['pd_consent'=>'1','sd_feedback'=>['phase'=>'feedback']]);
        $assert($matchesHook($chat), 'Recent feedback must reach timer despite recent visitor message');
        $chat->dep_id = 6; $assert(!$matchesHook($chat), 'Partner chat must not reach timer');
        $chat->dep_id = 1; $chat->status = 0; $assert(!$matchesHook($chat), 'Pending human chat must not reach timer');
        // Rollback must resume only untouched bot pauses, preserving human takeovers.
        $paused = [];
        foreach (['untouched','takeover','human_reply','closed'] as $case) {
            $item = $fixture(); $item->dep_id = 1; $item->updateThis(['update'=>['dep_id']]);
            $run($item, $ids['timer']);
            if ($case === 'takeover') { $item->user_id = 1; $item->updateThis(['update'=>['user_id']]); }
            if ($case === 'human_reply') $message($item, 1, 'Специалист продолжает помощь.');
            if ($case === 'closed') { $item->status = 2; $item->updateThis(['update'=>['status']]); }
            $paused[$case] = $item;
        }
        $rollback = new ReflectionMethod(SmartiFeedbackNativeMigration::class, 'resumePausedBotsForRollback');
        $rollback->invoke(null);
        $vars = $fresh($paused['untouched']);
        $assert($paused['untouched']->status == 5 && $vars['sd_feedback']['phase'] === 'continued', 'Rollback must resume untouched bot pause');
        foreach (['takeover','human_reply'] as $case) { $fresh($paused[$case]); $assert($paused[$case]->status == 1, 'Rollback must preserve '.$case); }
        $fresh($paused['closed']); $assert($paused['closed']->status == 2, 'Rollback must preserve closed chat');
        echo 'Native feedback integration passed: invite, JSON escaping/output, duplicate, pure close, question, mixed, burst, silence, close cancellation; fake HTTP calls=' . $httpCalls . ".\n";
    } finally {
        erLhcoreClassSystem::instance()->backgroundMode = $previousBackground;
        $property->setValue(null, $previousDispatcher);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    chdir(dirname(__DIR__, 3));
    require 'lib/vendor/autoload.php';
    require 'ezcomponents/Base/src/base.php';
    spl_autoload_register(['ezcBase', 'autoload'], true, false);
    erLhcoreClassSystem::init();
    ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
    define('SMARTI_FEEDBACK_MIGRATION_LIBRARY', true);
    require __DIR__ . '/../tools/smarti-feedback-native.php';
    SmartiFeedbackNativeMigration::install('preview', 'smarti_feedback_verify_native');
    echo "All synthetic messages and configuration changes rolled back.\n";
}
