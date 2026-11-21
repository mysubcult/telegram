<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(dirname(__DIR__, 3));
require_once 'lib/vendor/autoload.php';
require_once 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once 'extension/lhctelegram/bootstrap/bootstrap.php';

function expectConsent($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = ezcDbInstance::get();
foreach (['lh_chat', 'lh_msg', 'lh_generic_bot_trigger', 'lh_generic_bot_chat_workflow',
    'lh_generic_bot_pending_event', 'lh_audits'] as $table) {
    $schema = $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
    $db->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $schema));
}
$dispatcher = erLhcoreClassChatEventDispatcher::getInstance();
$dispatcher->webhooksSet = true;
$dispatcher->globalListenersSet = true;
$extension = new erLhcoreClassExtensionLhctelegram();
// No operator delivery, webhook dispatch, or HTTP clients are invoked in this fixture.
$extension->settings = ['disable_op_flow' => true];
$extension->run();
$template = '{previous_visitor_messages_list_url__20__0}{separator},{/separator}{not_item_empty__args.item.msg}sensitive_{{args.item.msg}}{/not_item_empty}{/previous_visitor_messages_list_url}';
function restHistory($chat, $template)
{
    $values = erLhcoreClassGenericBotActionRestapi::extractDynamicVariables(['body_raw' => $template], $chat);
    return $values[$template];
}

// This runs as an action INSIDE processTriggerClick, before the transaction commits or the processed event fires.
class erLhcoreClassGenericBotActionConsenttesthistory
{
    public static $history;
    public static function process($chat, $action, $trigger, $params)
    {
        self::$history = restHistory($chat, $action['content']['template']);
    }
}
$db->prepare('INSERT INTO lh_generic_bot_trigger (id,bot_id,name,actions,group_id,`default`,default_always,default_unknown) VALUES(?,?,?,?,1,0,0,0)')
    ->execute([2087, 121, 'Fixture', json_encode([
        ['type' => 'command', 'content' => ['command' => 'chatvariable', 'payload' => '{"pd_consent":"1"}']],
        ['type' => 'consenttesthistory', 'content' => ['template' => $template]]
    ])]);
$db->prepare('INSERT INTO lh_generic_bot_trigger (id,bot_id,name,actions,group_id,`default`,default_always,default_unknown) VALUES(?,?,?,?,1,0,0,0)')
    ->execute([3000, 121, 'Other button', '[]']);

foreach ([[121, '2087', true], [121, '3000', false], [122, '2087', false]] as [$botId, $target, $technical]) {
    $chat = new erLhcoreClassModelChat();
    $chat->nick = 'Synthetic visitor';
    $chat->time = time();
    $chat->gbot_id = $botId;
    $chat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
    $chat->hash = sha1(random_bytes(20));
    $chat->saveThis();
    $label = 'Localized button label';
    $question = 'Original support question';
    erLhcoreClassGenericBotWorkflow::sendAsUser($chat, $question);
    $card = new erLhcoreClassModelmsg();
    $card->chat_id = $chat->id;
    $card->user_id = -2;
    $card->time = time();
    $card->msg = 'Consent card';
    $card->meta_msg = json_encode(['content' => ['attr_options' => ['ignore_rest_api' => true],
        'quick_replies' => [['type' => 'trigger', 'content' => ['payload' => $target, 'name' => $label, 'no_name' => false]]]]]);
    $card->saveThis();
    $payload = substr(md5($target), 0, 16) . '__' . substr(md5($label), 0, 16);
    erLhcoreClassGenericBotWorkflow::processTriggerClick($chat, $card, $payload, [
        'processed' => true,
        'meta_msg_meta' => ['iwh_msg_id' => 'fixture-click', 'content' => ['attr_options' => ['fixture' => 'keep']]]
    ]);
    $click = erLhcoreClassModelmsg::findOne(['filter' => ['chat_id' => $chat->id, 'user_id' => 0], 'sort' => 'id DESC']);
    expectConsent($click->msg === $label && $click->meta_msg_array['iwh_msg_id'] === 'fixture-click'
        && $click->meta_msg_array['content']['attr_options']['fixture'] === 'keep', 'Click text or delivery metadata changed');
    expectConsent(!empty($click->meta_msg_array['content']['attr_options']['ignore_rest_api']) === $technical, 'Wrong click marked');
    if ($technical) {
        expectConsent(erLhcoreClassModelChat::fetch($chat->id, false)->chat_variables_array['pd_consent'] === '1', 'Consent was not recorded');
        $history = erLhcoreClassGenericBotActionConsenttesthistory::$history;
        expectConsent(str_contains($history, $question) && !str_contains($history, $label), 'REST context included the button or lost the original question');
    }
    $freeText = erLhcoreClassGenericBotWorkflow::sendAsUser($chat, $label);
    expectConsent(empty($freeText->meta_msg_array['content']['attr_options']['ignore_rest_api'])
        && str_contains(restHistory($chat, $template), $label), 'Manually entered text was excluded');
}

echo "PASS: real consent clicks stay visible, only the resolved Smarti consent label is excluded from REST history before trigger completion\n";
