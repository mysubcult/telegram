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
    checkVisitorOrder($attributes['sd_purchase_number'] === $number && str_contains($attributes['sd_purchase_context'], 'не проверены'), 'Serial remains unverified');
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
    checkVisitorOrder($attributes['sd_purchase_number'] === $order && str_contains($attributes['sd_purchase_context'],'не проверены'), 'Evidence remains unverified');
    checkVisitorOrder($chat->chat_variables_array['ai_action_args']['summary'] === $state['ai_action_args']['summary'], 'Original handoff summary restored');
    $resume = erLhcoreClassGenericBotActionConditions::process($chat,$collectActions['purchaseResume'],$collect,$params);
    checkVisitorOrder((int)$resume['trigger_id'] === 2082, 'Original activation route restored');
    echo "Smarti visitor order checks passed.\n";
} finally {
    $db->rollback();
}
