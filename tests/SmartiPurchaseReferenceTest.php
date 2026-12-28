<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run from lhc_web. The fixture and the native purchase actions all roll back.
chdir(getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3));
require_once __DIR__.'/../providers/SmartiPurchaseReference.php';
require 'lib/vendor/autoload.php';
require 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once __DIR__.'/../bootstrap/bootstrap.php';
(new erLhcoreClassExtensionLhctelegram())->run();

function checkVisitorOrder($pass, string $message): void
{
    if (!$pass) {
        throw new RuntimeException($message);
    }
}

$db = ezcDbInstance::get();
$db->beginTransaction();
try {
    $chat = new erLhcoreClassModelChat();
    $chat->gbot_id = 121;
    $chat->dep_id = 4;
    $chat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
    $chat->nick = 'Synthetic paid activation';
    $chat->hash = sha1(random_bytes(24));
    $chat->time = time();
    $chat->saveThis();

    $intake = erLhcoreClassModelGenericBotTrigger::fetch(2176);
    $collect = erLhcoreClassModelGenericBotTrigger::fetch(2183);
    $actions = array_column($intake->actions_front, null, '_id');
    $collectActions = array_column($collect->actions_front, null, '_id');
    checkVisitorOrder(array_slice(array_keys($actions), -3) === ['rememberActivation', 'priorVisitorOrder', 'purchaseRequest'], 'Fallback prompt ordering');
    $helper = erLhcoreClassModelGenericBotTrigger::fetch((int)$actions['priorVisitorOrder']['content']['attr_options']['callback_match']);
    checkVisitorOrder((int)$helper->actions_front[1]['content']['payload'] === 2183, 'History goes through native purchase validation');

    $state = ['pd_consent' => '1', 'sd_order_pending' => '1', 'sd_order_return' => 'activation', 'sd_activation_task' => 'activation_after_payment',
        'ai_function_name' => 'handoff_serial_operator', 'ai_action_args' => ['task' => 'activation_after_payment', 'summary' => 'Прислал серийный номер.']];
    $reset = function (array $changes = []) use ($chat, $state) {
        $chat->chat_variables_array = array_replace($state, $changes);
        $chat->chat_variables = json_encode($chat->chat_variables_array);
        $chat->updateThis(['update' => ['chat_variables']]);
    };
    $msg = function ($user, $text, $chatId = null) use ($chat) {
        $m = new erLhcoreClassModelmsg();
        $m->chat_id = $chatId ?? $chat->id;
        $m->user_id = $user;
        $m->time = time();
        $m->msg = $text;
        $m->saveThis();
        return $m;
    };
    $branch = function ($m) use ($chat,$actions,$intake) {
        return erLhcoreClassGenericBotActionConditions::process($chat,$actions['priorVisitorOrder'],$intake,['chat'=>$chat,'msg'=>$m])['trigger_id'] ?? null;
    };

    $reset();
    $number = '123456789012';
    $serialState = ['ai_action_args' => array_merge($state['ai_action_args'], ['serial_number' => $number])];
    $reset($serialState);
    $msg(0, $number, $chat->id + 10);
    $msg(-2, $number);
    $msg(1, $number);
    $serialQuote = $msg(0, "[quote=123]{$number}[/quote]Подскажите");
    checkVisitorOrder(!$branch($serialQuote), 'Do not reuse serial from other chat, operator, bot or quote');
    $forward = $msg(0, "↪️ Пересланное сообщение:\n$number");
    checkVisitorOrder(!$branch($forward), 'Do not reuse forwarded serial');
    $link = $msg(0, "https://example.test/$number");
    checkVisitorOrder(!$branch($link), 'Do not reuse serial embedded in URL');
    $serialText = $msg(0, "Diagzone $number");
    $paid = $msg(0, 'Оплатил подписку');
    $params = ['chat'=>$chat,'msg'=>$paid];
    checkVisitorOrder(!$branch($serialQuote), 'Later serial stays outside the turn');
    $reset(['ai_action_args' => array_merge($state['ai_action_args'], ['serial_number' => '222222222222'])]);
    checkVisitorOrder(!$branch($paid), 'Serial must match the current paid activation tool call');
    foreach (['pd_consent'=>'', 'sd_order_pending'=>'', 'sd_order_return'=>'support', 'sd_activation_task'=>'test_access'] as $key=>$value) {
        $reset(array_merge($serialState, [$key=>$value]));
        checkVisitorOrder(!$branch($paid), 'Unexpected serial reuse for '.$key);
    }
    $support = ['sd_order_return'=>'support', 'sd_activation_task'=>'', 'ai_function_name'=>'call_operator',
        'ai_action_args'=>['summary'=>'Восстановить данные аккаунта.']];
    $reset($support);
    checkVisitorOrder((int)$branch($paid) === (int)$helper->id, 'Support may reuse an explicit unique serial without a paid-activation tool argument');
    checkVisitorOrder($chat->smarti_visitor_order === $number && $chat->smarti_visitor_purchase_kind === 'serial', 'Support uses the exact unverified serial');
    $reset(array_merge($support, ['pd_consent'=>'']));
    checkVisitorOrder(!$branch($paid), 'Support reuse requires consent');
    $reset($serialState);
    erLhcoreClassGenericBotActionCommand::process($chat,$actions['rememberActivation'],$intake,$params);
    checkVisitorOrder((int)$branch($paid) === (int)$helper->id, 'Unique earlier serial reaches native helper');
    erLhcoreClassGenericBotActionCommand::process($chat,$helper->actions_front[0],$helper,$params);
    checkVisitorOrder($chat->chat_variables_array['ai_action_args']['kind'] === 'serial' && $chat->chat_variables_array['ai_action_args']['reference'] === $number, 'Native helper preserves exact serial kind and reference');
    foreach ($collectActions as $action) {
        if ($action['_id'] === 'removePurchaseProcess') break;
        if ($action['type'] === 'conditions') {
            $decision = erLhcoreClassGenericBotActionConditions::process($chat,$action,$collect,$params);
            checkVisitorOrder(empty($decision['status']), 'Serial rejected by '.$action['_id']);
        } else {
            erLhcoreClassGenericBotActionCommand::process($chat,$action,$collect,$params);
        }
    }
    $attributes = array_column($chat->additional_data_array, 'value', 'identifier');
    checkVisitorOrder($chat->chat_variables_array['sd_purchase_ready'] === '1' && $chat->chat_variables_array['sd_order_pending'] === '', 'Serial intake completed');
    checkVisitorOrder($attributes['sd_purchase_number'] === $number && str_contains($attributes['sd_purchase_context'], 'Данные покупки:'), 'Purchase context saved cleanly');
    checkVisitorOrder($chat->chat_variables_array['ai_action_args']['summary'] === $state['ai_action_args']['summary'], 'Original handoff summary preserved');
    $resume = erLhcoreClassGenericBotActionConditions::process($chat,$collectActions['purchaseResume'],$collect,$params);
    checkVisitorOrder((int)$resume['trigger_id'] === 2082, 'Serial uses existing activation route');
    $reset($serialState);
    $other = $msg(0, 'Серийный номер: 222222222222');
    checkVisitorOrder(!$branch($other), 'Conflicting serials require clarification');
    $reset($support);
    checkVisitorOrder(!$branch($other), 'Support never guesses between different visitor serials');
    $reset();
    $order = 'SD-20261125-A9C1E0';
    $msg(0, "Заказ $order", $chat->id + 10);
    $msg(-2, "Заказ $order");
    $msg(1, "Заказ $order");
    $quoted = $msg(0, "[quote=123]Заказ {$order}[/quote]Подскажите");
    checkVisitorOrder(!$branch($quoted), 'No references from a quote, bot, operator or other chat');
    checkVisitorOrder(!$branch($msg(0, "Подписка не оплачена заказ $order")), 'Negative payment mention must not trigger reuse');
    checkVisitorOrder(!$branch($msg(0, "Здравствуйте! Заказ не оплачен: $order")), 'Greeting cannot turn unpaid mention into supplied order');
    checkVisitorOrder(!$branch($msg(0, "https://example.test/$order")), 'An order embedded in a link is not evidence');
    $greetingOrder = $msg(0, "Здравствуйте! Оплатил подписку Diagzone, заказ № $order. Серийный номер адаптера: $number. Жду логин и пароль для активации.");
    checkVisitorOrder((int)$branch($greetingOrder) === (int)$helper->id && $chat->smarti_visitor_order === $order, 'Greeting and software name must not hide a supplied order');
    $paidOrder = $msg(0, "Подписка оплачена заказ $order");
    checkVisitorOrder((int)$branch($paidOrder) === (int)$helper->id && $chat->smarti_visitor_order === $order, 'Supplied order lost after payment statement');
    $msg(0, "оплатил подписку Заказ #$order, как я понял необходима активация");
    $msg(0, 'Подписку оплатил');
    $serial = $msg(0, 'X-PRO5, 123456789012');
    $ambiguous = $msg(0, 'Заказ SD-20261125-ABCDEF');
    checkVisitorOrder(!$branch($quoted), 'Later visitor messages stay outside the turn');
    checkVisitorOrder(!$branch($ambiguous), 'Multiple order numbers require clarification');
    foreach (['pd_consent'=>'', 'sd_order_pending'=>'', 'sd_order_return'=>'support', 'sd_activation_task'=>'test_access'] as $key=>$value) {
        $reset([$key=>$value]);
        checkVisitorOrder(!$branch($serial), 'Unexpected history reuse for '.$key);
    }
    $reset();
    $params = ['chat'=>$chat,'msg'=>$serial];
    erLhcoreClassGenericBotActionCommand::process($chat,$actions['rememberActivation'],$intake,$params);
    checkVisitorOrder((int)$branch($serial) === (int)$helper->id, 'Unique reference reaches the native helper');
    erLhcoreClassGenericBotActionCommand::process($chat,$helper->actions_front[0],$helper,$params);
    checkVisitorOrder($chat->chat_variables_array['ai_action_args']['reference'] === $order, 'Saved reference exactly matches visitor entry');
    foreach ($collectActions as $action) {
        if ($action['_id'] === 'removePurchaseProcess') break;
        if ($action['type'] === 'conditions') {
            $decision = erLhcoreClassGenericBotActionConditions::process($chat,$action,$collect,$params);
            checkVisitorOrder(empty($decision['status']), 'Order rejected by '.$action['_id']);
        } else {
            erLhcoreClassGenericBotActionCommand::process($chat,$action,$collect,$params);
        }
    }
    checkVisitorOrder($chat->chat_variables_array['sd_purchase_ready'] === '1' && $chat->chat_variables_array['sd_order_pending'] === '', 'Native intake completed');
    $attributes = array_column($chat->additional_data_array, 'value', 'identifier');
    checkVisitorOrder($attributes['sd_purchase_number'] === $order && str_contains($attributes['sd_purchase_context'],'Данные покупки:'), 'Purchase context saved cleanly');
    checkVisitorOrder($chat->chat_variables_array['ai_action_args']['summary'] === $state['ai_action_args']['summary'], 'Original handoff summary restored');
    $resume = erLhcoreClassGenericBotActionConditions::process($chat,$collectActions['purchaseResume'],$collect,$params);
    checkVisitorOrder((int)$resume['trigger_id'] === 2082, 'Original activation route restored');

    // Marketplace order numbers and Russian serial abbreviations (case #27733).
    $mpChat = new erLhcoreClassModelChat();
    $mpChat->gbot_id = 121;
    $mpChat->dep_id = 4;
    $mpChat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
    $mpChat->nick = 'Synthetic marketplace';
    $mpChat->hash = sha1(random_bytes(24));
    $mpChat->time = time();
    $mpChat->saveThis();
    $mpState = ['pd_consent' => '1', 'sd_order_pending' => '1', 'sd_order_return' => 'activation',
        'sd_activation_task' => 'activation_after_payment', 'ai_function_name' => 'handoff_serial_operator',
        'ai_action_args' => ['task' => 'activation_after_payment', 'serial_number' => '988431153336', 'summary' => 'Активация.']];
    $mpReset = function (array $changes = []) use ($mpChat, $mpState) {
        $mpChat->chat_variables_array = array_replace($mpState, $changes);
        $mpChat->chat_variables = json_encode($mpChat->chat_variables_array);
        $mpChat->updateThis(['update' => ['chat_variables']]);
    };
    $mpMsg = function ($text) use ($mpChat) {
        $m = new erLhcoreClassModelmsg();
        $m->chat_id = $mpChat->id;
        $m->user_id = 0;
        $m->time = time();
        $m->msg = $text;
        $m->saveThis();
        return $m;
    };
    $mpBranch = function ($m) use ($mpChat, $actions, $intake) {
        return erLhcoreClassGenericBotActionConditions::process($mpChat, $actions['priorVisitorOrder'], $intake, ['chat' => $mpChat, 'msg' => $m])['trigger_id'] ?? null;
    };
    $mpReset();
    $ymMsg = $mpMsg('Здравствуйте номер заказа 65443149697 сн 988431153336');
    checkVisitorOrder((int)$mpBranch($ymMsg) === (int)$helper->id && $mpChat->smarti_visitor_order === '65443149697' && $mpChat->smarti_visitor_purchase_kind === 'order', 'Yandex Market order number not recognized');
    // Phone number must not be treated as order
    $mpMsg('Заказ не оплачен, телефон +79829126776');
    checkVisitorOrder((int)$mpBranch($ymMsg) === (int)$helper->id && $mpChat->smarti_visitor_order === '65443149697', 'Phone number confused with order');
    // Conflicting marketplace order -> empty
    $mpConflict = $mpMsg('Заказ № 66630986-0473');
    checkVisitorOrder(!$mpBranch($mpConflict), 'Conflicting marketplace orders should return empty');
    // Single Ozon order on a fresh chat
    $ozChat = new erLhcoreClassModelChat();
    $ozChat->gbot_id = 121;
    $ozChat->dep_id = 4;
    $ozChat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
    $ozChat->nick = 'Synthetic Ozon';
    $ozChat->hash = sha1(random_bytes(24));
    $ozChat->time = time();
    $ozChat->chat_variables = json_encode($mpState);
    $ozChat->saveThis();
    $ozMsg = new erLhcoreClassModelmsg();
    $ozMsg->chat_id = $ozChat->id;
    $ozMsg->user_id = 0;
    $ozMsg->time = time();
    $ozMsg->msg = 'Заказ № 66630986-0473';
    $ozMsg->saveThis();
    $ozRes = erLhcoreClassGenericBotActionConditions::process($ozChat, $actions['priorVisitorOrder'], $intake, ['chat' => $ozChat, 'msg' => $ozMsg])['trigger_id'] ?? null;
    checkVisitorOrder((int)$ozRes === (int)$helper->id && $ozChat->smarti_visitor_order === '66630986-0473', 'Ozon order number not recognized');
    // Russian serial abbreviations (сн / с/н)
    foreach (['сн 988431153336', 'с/н 988431153336', 'S.N. 988431153336'] as $abbrText) {
        $snChat = new erLhcoreClassModelChat();
        $snChat->gbot_id = 121;
        $snChat->dep_id = 4;
        $snChat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
        $snChat->nick = 'Synthetic SN';
        $snChat->hash = sha1(random_bytes(24));
        $snChat->time = time();
        $snChat->chat_variables = json_encode($mpState);
        $snChat->saveThis();
        $snMsg = new erLhcoreClassModelmsg();
        $snMsg->chat_id = $snChat->id;
        $snMsg->user_id = 0;
        $snMsg->time = time();
        $snMsg->msg = $abbrText;
        $snMsg->saveThis();
        $snRes = erLhcoreClassGenericBotActionConditions::process($snChat, $actions['priorVisitorOrder'], $intake, ['chat' => $snChat, 'msg' => $snMsg])['trigger_id'] ?? null;
        checkVisitorOrder((int)$snRes === (int)$helper->id && $snChat->smarti_visitor_order === '988431153336' && $snChat->smarti_visitor_purchase_kind === 'serial', 'Serial abbreviation not recognized: ' . $abbrText);
    }
    // Multiline Ozon order + standalone serial (case #27862)
    $ozMultiChat = new erLhcoreClassModelChat();
    $ozMultiChat->gbot_id = 121;
    $ozMultiChat->dep_id = 4;
    $ozMultiChat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
    $ozMultiChat->nick = 'Synthetic Ozon multiline';
    $ozMultiChat->hash = sha1(random_bytes(24));
    $ozMultiChat->time = time();
    $ozMultiChat->chat_variables = json_encode(array_replace($mpState, [
        'ai_action_args' => ['task' => 'activation_after_payment', 'serial_number' => '988431137679', 'summary' => 'Активация.']
    ]));
    $ozMultiChat->saveThis();
    $ozMultiMsg = new erLhcoreClassModelmsg();
    $ozMultiMsg->chat_id = $ozMultiChat->id;
    $ozMultiMsg->user_id = 0;
    $ozMultiMsg->time = time();
    $ozMultiMsg->msg = "988431137679\n41690325-0565-1\nOzon";
    $ozMultiMsg->saveThis();
    $ozMultiRes = erLhcoreClassGenericBotActionConditions::process($ozMultiChat, $actions['priorVisitorOrder'], $intake, ['chat' => $ozMultiChat, 'msg' => $ozMultiMsg])['trigger_id'] ?? null;
    checkVisitorOrder((int)$ozMultiRes === (int)$helper->id && $ozMultiChat->smarti_visitor_order === '41690325-0565-1' && $ozMultiChat->smarti_visitor_purchase_kind === 'order', 'Multiline Ozon order not recognized');
    // Negative: "не оплачен" blocks multiline Ozon order
    $ozUnpaidMsg = new erLhcoreClassModelmsg();
    $ozUnpaidMsg->chat_id = $ozMultiChat->id;
    $ozUnpaidMsg->user_id = 0;
    $ozUnpaidMsg->time = time();
    $ozUnpaidMsg->msg = "41690325-0565-2 Ozon не оплачен";
    $ozUnpaidMsg->saveThis();
    $ozUnpaidRes = erLhcoreClassGenericBotActionConditions::process($ozMultiChat, $actions['priorVisitorOrder'], $intake, ['chat' => $ozMultiChat, 'msg' => $ozUnpaidMsg])['trigger_id'] ?? null;
    checkVisitorOrder((int)$ozUnpaidRes === (int)$helper->id && $ozMultiChat->smarti_visitor_order === '41690325-0565-1', 'Unpaid Ozon mention must not override valid order');
    // Negative: conflicting Ozon orders block auto-reuse
    $ozConflictMsg = new erLhcoreClassModelmsg();
    $ozConflictMsg->chat_id = $ozMultiChat->id;
    $ozConflictMsg->user_id = 0;
    $ozConflictMsg->time = time();
    $ozConflictMsg->msg = "41690325-0565-9\nOzon";
    $ozConflictMsg->saveThis();
    $ozConflictRes = erLhcoreClassGenericBotActionConditions::process($ozMultiChat, $actions['priorVisitorOrder'], $intake, ['chat' => $ozMultiChat, 'msg' => $ozConflictMsg])['trigger_id'] ?? null;
    checkVisitorOrder(!$ozConflictRes, 'Conflicting multiline Ozon orders must return empty');

    // Note #2 & #3 (chat #28295): Ozon order lookup via mp_orders cache + serial_number/software preserved across #2176 -> #2183 -> SmartiHandoff
    $tmpMp = tempnam(sys_get_temp_dir(), 'sd-mp-ref-');
    file_put_contents($tmpMp, json_encode([[
        'marketplace' => 'ozon',
        'order_number' => '12937918-0474-1',
        'base_order_number' => '12937918-0474',
        'status_code' => 'delivered',
        'status_label' => 'Доставлен (FBS)',
        'items_summary' => 'Thinkdiag 2 Diagzone PRO 1 год',
        'created_at' => '2026-12-18',
    ]], JSON_UNESCAPED_UNICODE));
    \LiveHelperChatExtension\lhctelegram\providers\SmartiOrderContext::$mpCacheOverride = $tmpMp;
    try {
        $note2Chat = new erLhcoreClassModelChat();
        $note2Chat->gbot_id = 121;
        $note2Chat->dep_id = 13;
        $note2Chat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
        $note2Chat->nick = 'Synthetic Note 2/3';
        $note2Chat->hash = sha1(random_bytes(24));
        $note2Chat->time = time();
        $note2Chat->chat_variables_array = [
            'pd_consent' => '1',
            'sd_order_pending' => '1',
            'sd_order_return' => 'activation',
            'sd_activation_task' => 'activation_after_payment',
            'ai_function_name' => 'handoff_serial_operator',
            'ai_action_args' => [
                'task' => 'activation_after_payment',
                'serial_number' => '988431153357',
                'software' => 'Diagzone',
                'summary' => 'Вы сообщили об оплате активации Diagzone PRO по заказу 12937918-0474-1 (Ozon).',
            ],
        ];
        $note2Chat->chat_variables = json_encode($note2Chat->chat_variables_array);
        $note2Chat->saveThis();
        $note2Msg = new erLhcoreClassModelmsg();
        $note2Msg->chat_id = $note2Chat->id;
        $note2Msg->user_id = 0;
        $note2Msg->time = time();
        $note2Msg->msg = '12937918-0474-1 OZON';
        $note2Msg->saveThis();
        $note2Params = ['chat' => $note2Chat, 'msg' => $note2Msg];
        erLhcoreClassGenericBotActionCommand::process($note2Chat, $actions['rememberActivation'], $intake, $note2Params);
        $note2Hit = erLhcoreClassGenericBotActionConditions::process($note2Chat, $actions['priorVisitorOrder'], $intake, $note2Params)['trigger_id'] ?? null;
        checkVisitorOrder((int)$note2Hit === (int)$helper->id, 'Ozon 12937918-0474-1 should match priorVisitorOrder');
        checkVisitorOrder(str_contains($note2Chat->smarti_visitor_purchase_details, 'Ozon: Доставлен (FBS)') && str_contains($note2Chat->smarti_visitor_purchase_details, 'Thinkdiag 2 Diagzone PRO 1 год'), 'MP lookup status missing: ' . $note2Chat->smarti_visitor_purchase_details);
        erLhcoreClassGenericBotActionCommand::process($note2Chat, $helper->actions_front[0], $helper, $note2Params);
        foreach ($collectActions as $action) {
            if ($action['_id'] === 'removePurchaseProcess') break;
            if ($action['type'] === 'conditions') {
                $decision = erLhcoreClassGenericBotActionConditions::process($note2Chat, $action, $collect, $note2Params);
                checkVisitorOrder(empty($decision['status']), 'Note 2/3 rejected by ' . $action['_id']);
            } else {
                erLhcoreClassGenericBotActionCommand::process($note2Chat, $action, $collect, $note2Params);
            }
        }
        checkVisitorOrder(($note2Chat->chat_variables_array['ai_action_args']['serial_number'] ?? '') === '988431153357', 'serial_number lost in #2183');
        checkVisitorOrder(($note2Chat->chat_variables_array['ai_action_args']['software'] ?? '') === 'Diagzone', 'software lost in #2183');
        $note2Vars = $note2Chat->chat_variables_array;
        $note2Vars['sd_summary_ready'] = '1';
        $note2Chat->chat_variables_array = $note2Vars;
        $note2Chat->chat_variables = json_encode($note2Vars);
        $handoffMsg = 'Передано.{smartdiag.handoff_summary}';
        \LiveHelperChatExtension\lhctelegram\providers\SmartiHandoff::replaceSummary(['chat' => $note2Chat, 'msg' => &$handoffMsg]);
        checkVisitorOrder(str_contains($handoffMsg, 'Серийный номер прибора: 988431153357.'), 'Serial missing in rendered handoff summary: ' . $handoffMsg);
        // Also check call_operator (no serial_number / software) survives #2176 -> #2183 cleanly
        $callOpVars = [
            'pd_consent' => '1', 'sd_order_pending' => '1', 'sd_order_return' => 'support',
            'sd_activation_task' => '', 'ai_function_name' => 'call_operator',
            'ai_action_args' => ['summary' => 'Нужна помощь с настройкой.'],
        ];
        $note2Chat->chat_variables_array = $callOpVars;
        $note2Chat->chat_variables = json_encode($callOpVars);
        $note2Chat->updateThis(['update' => ['chat_variables']]);
        erLhcoreClassGenericBotActionCommand::process($note2Chat, $actions['rememberActivation'], $intake, $note2Params);
        erLhcoreClassGenericBotActionCommand::process($note2Chat, $collectActions['purchaseCollected'], $collect, $note2Params);
        checkVisitorOrder(($note2Chat->chat_variables_array['ai_action_args']['summary'] ?? '') === 'Нужна помощь с настройкой.', 'call_operator summary corrupted: ' . json_encode($note2Chat->chat_variables_array['ai_action_args'], JSON_UNESCAPED_UNICODE));
        checkVisitorOrder(empty($note2Chat->chat_variables_array['ai_action_args']['serial_number']), 'call_operator serial_number should be empty');
    } finally {
        \LiveHelperChatExtension\lhctelegram\providers\SmartiOrderContext::$mpCacheOverride = null;
        @unlink($tmpMp);
    }
    echo "Smarti visitor order checks passed.\n";
} finally {
    $db->rollback();
}
