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
erLhcoreClassSystem::instance()->SiteDir = dirname(__DIR__, 3) . '/';
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once 'extension/lhctelegram/bootstrap/bootstrap.php';

function expectConsent($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = ezcDbInstance::get();
foreach (['lh_chat', 'lh_chat_online_user', 'lh_msg', 'lh_generic_bot_trigger', 'lh_generic_bot_chat_workflow',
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

// Prior consent inheritance (checkPriorConsent)
$ou = 987654321;
$prev = new erLhcoreClassModelChat();
$prev->nick = 'Returning visitor';
$prev->time = time() - 600;
$prev->gbot_id = 121;
$prev->dep_id = 13;
$prev->iwh_id = 11;
$prev->online_user_id = $ou;
$prev->status = erLhcoreClassModelChat::STATUS_CLOSED_CHAT;
$prev->hash = sha1(random_bytes(20));
$prev->chat_variables = json_encode(['pd_consent' => '1', 'pd_consent_doc' => \LiveHelperChatExtension\lhctelegram\providers\SmartiConsent::CURRENT_CONSENT_DOC], JSON_UNESCAPED_UNICODE);
$prev->saveThis();

$next = new erLhcoreClassModelChat();
$next->nick = 'Returning visitor';
$next->time = time();
$next->gbot_id = 121;
$next->dep_id = 13;
$next->iwh_id = 11;
$next->online_user_id = $ou;
$next->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
$next->hash = sha1(random_bytes(20));
$next->chat_variables = '{}';
$next->saveThis();

$r = \LiveHelperChatExtension\lhctelegram\providers\SmartiConsent::checkPriorConsent(['render' => 'smarti_prior_consent', 'chat' => $next]);
expectConsent(($r['validation_result'] ?? '') === 'valid', 'Expected inherited consent for same online_user_id');
$reloaded = erLhcoreClassModelChat::fetch($next->id, false);
expectConsent(($reloaded->chat_variables_array['pd_consent'] ?? '') === '1'
    && ($reloaded->chat_variables_array['pd_consent_inherited_from'] ?? '') === (string)$prev->id, 'Inherited metadata missing');

// Different doc revision must NOT inherit (use fresh online_user_id)
$ouOld = 987654322;
$prevOld = new erLhcoreClassModelChat();
$prevOld->nick = 'Old rev visitor';
$prevOld->time = time() - 600;
$prevOld->gbot_id = 121;
$prevOld->dep_id = 13;
$prevOld->iwh_id = 11;
$prevOld->online_user_id = $ouOld;
$prevOld->status = erLhcoreClassModelChat::STATUS_CLOSED_CHAT;
$prevOld->hash = sha1(random_bytes(20));
$prevOld->chat_variables = json_encode(['pd_consent' => '1', 'pd_consent_doc' => 'old-revision'], JSON_UNESCAPED_UNICODE);
$prevOld->saveThis();
$next2 = new erLhcoreClassModelChat();
$next2->nick = 'Old rev visitor';
$next2->time = time();
$next2->gbot_id = 121;
$next2->dep_id = 13;
$next2->iwh_id = 11;
$next2->online_user_id = $ouOld;
$next2->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
$next2->hash = sha1(random_bytes(20));
$next2->chat_variables = '{}';
$next2->saveThis();
$r2 = \LiveHelperChatExtension\lhctelegram\providers\SmartiConsent::checkPriorConsent(['render' => 'smarti_prior_consent', 'chat' => $next2]);
expectConsent(($r2['validation_result'] ?? '') === '', 'Old consent revision must not inherit');

// OzReply dep_id=6 must NOT inherit
$next3 = clone $next2;
$next3->id = null;
$next3->dep_id = 6;
$next3->hash = sha1(random_bytes(20));
$next3->saveThis();
$r3 = \LiveHelperChatExtension\lhctelegram\providers\SmartiConsent::checkPriorConsent(['render' => 'smarti_prior_consent', 'chat' => $next3]);
expectConsent(($r3['validation_result'] ?? '') === '', 'OzReply must not inherit consent');

echo "PASS: prior consent inheritance checks doc revision, online_user_id, and department scope\n";

// TG/MAX incoming chat with online_user_id = 0 resolves visitor via fetchOnlineVisitor()
$extId = 'tg_fixture_user_987';
$vid = erLhcoreClassChatWebhookIncoming::getOnlineVisitorVid(11, $extId);
$tgOu = new erLhcoreClassModelChatOnlineUser();
$tgOu->vid = $vid;
$tgOu->first_visit = time() - 3600;
$tgOu->last_visit = time() - 600;
$tgOu->dep_id = 13;
$tgOu->saveThis();
$tgPrev = new erLhcoreClassModelChat();
$tgPrev->nick = 'TG returning';
$tgPrev->time = time() - 600;
$tgPrev->gbot_id = 121;
$tgPrev->dep_id = 13;
$tgPrev->iwh_id = 11;
$tgPrev->online_user_id = $tgOu->id;
$tgPrev->status = erLhcoreClassModelChat::STATUS_CLOSED_CHAT;
$tgPrev->hash = sha1(random_bytes(20));
$tgPrev->chat_variables = json_encode(['pd_consent' => '1', 'pd_consent_doc' => \LiveHelperChatExtension\lhctelegram\providers\SmartiConsent::CURRENT_CONSENT_DOC], JSON_UNESCAPED_UNICODE);
$tgPrev->saveThis();

$tgNext = new erLhcoreClassModelChat();
$tgNext->nick = 'TG returning';
$tgNext->time = time();
$tgNext->gbot_id = 121;
$tgNext->dep_id = 13;
$tgNext->iwh_id = 11;
$tgNext->online_user_id = 0;
$tgNext->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
$tgNext->hash = sha1(random_bytes(20));
$tgNext->chat_variables = '{}';
$tgNext->saveThis();
$tgNext->incoming_chat = (object)['incoming_id' => 11, 'chat_external_id' => $extId];
$rTg = \LiveHelperChatExtension\lhctelegram\providers\SmartiConsent::checkPriorConsent(['render' => 'smarti_prior_consent', 'chat' => $tgNext]);
expectConsent(($rTg['validation_result'] ?? '') === 'valid', 'Expected TG/MAX consent inheritance when online_user_id=0 via incoming_chat');
$tgReloaded = erLhcoreClassModelChat::fetch($tgNext->id, false);
expectConsent(($tgReloaded->chat_variables_array['pd_consent_inherited_from'] ?? '') === (string)$tgPrev->id, 'Expected TG inherited_from to reference previous chat');

// Unknown TG/MAX visitor with online_user_id = 0 returns empty string
$tgUnknown = clone $tgNext;
$tgUnknown->id = null;
$tgUnknown->hash = sha1(random_bytes(20));
$tgUnknown->chat_variables = '{}';
$tgUnknown->chat_variables_array = [];
$tgUnknown->saveThis();
$tgUnknown->incoming_chat = (object)['incoming_id' => 11, 'chat_external_id' => 'tg_unknown_user_000'];
$rTgUnknown = \LiveHelperChatExtension\lhctelegram\providers\SmartiConsent::checkPriorConsent(['render' => 'smarti_prior_consent', 'chat' => $tgUnknown]);
expectConsent(($rTgUnknown['validation_result'] ?? '') === '', 'Expected empty result for unknown TG/MAX visitor');

echo "PASS: TG/MAX incoming_chat fallback resolves online_user_id before assignOnlineVisitor\n";

// Pending menu trigger replay after consent (group 280)
$db->prepare('INSERT INTO lh_generic_bot_trigger (id,bot_id,name,actions,group_id,`default`,default_always,default_unknown) VALUES(?,?,?,?,280,0,0,0)')
    ->execute([2381, 121, 'Menu Sub', json_encode([
        ['type' => 'text', 'content' => ['text' => 'SUBMENU_2381_OPENED', 'attr_options' => ['hide_on_next' => false]]]
    ])]);
$db->prepare('INSERT INTO lh_generic_bot_trigger (id,bot_id,name,actions,group_id,`default`,default_always,default_unknown) VALUES(?,?,?,?,280,0,0,0)')
    ->execute([2374, 121, 'Main Menu', '[]']);

// 1. Unconsented SmartDiag visitor clicks group-280 submenu trigger 2381 -> saved in pd_consent_trigger
$mChat = new erLhcoreClassModelChat();
$mChat->nick = 'Menu visitor';
$mChat->time = time();
$mChat->gbot_id = 121;
$mChat->dep_id = 1;
$mChat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
$mChat->hash = sha1(random_bytes(20));
$mChat->chat_variables = '{}';
$mChat->saveThis();

\LiveHelperChatExtension\lhctelegram\providers\SmartiConsent::onTriggerClick([
    'chat' => $mChat,
    'payload' => '2381',
    'button_payload' => ['payload' => '2381', 'name' => '🔑 Подписка и тест', 'no_name' => false],
]);
$mChatReloaded = erLhcoreClassModelChat::fetch($mChat->id, false);
expectConsent(($mChatReloaded->chat_variables_array['pd_consent_trigger'] ?? '') === '2381', 'Expected pd_consent_trigger=2381');

// 2. After consent is set, smarti_consent_replay clears pd_consent_trigger, runs 2381, and returns replayed
$vars = $mChatReloaded->chat_variables_array;
$vars['pd_consent'] = '1';
$mChatReloaded->chat_variables_array = $vars;
$mChatReloaded->chat_variables = json_encode($vars, JSON_UNESCAPED_UNICODE);
$mChatReloaded->updateThis(['update' => ['chat_variables']]);

$replay = \LiveHelperChatExtension\lhctelegram\providers\SmartiConsent::replayPendingTrigger([
    'render' => 'smarti_consent_replay',
    'chat' => $mChatReloaded,
]);
expectConsent(($replay['validation_result'] ?? '') === 'replayed', 'Expected validation_result=replayed');
$mChatAfter = erLhcoreClassModelChat::fetch($mChat->id, false);
expectConsent(!isset($mChatAfter->chat_variables_array['pd_consent_trigger']), 'Expected pd_consent_trigger cleared');
$replayedMsg = erLhcoreClassModelmsg::findOne(['filter' => ['chat_id' => $mChat->id, 'user_id' => -2], 'sort' => 'id DESC']);
expectConsent($replayedMsg && $replayedMsg->msg === 'SUBMENU_2381_OPENED', 'Expected submenu trigger 2381 message');

// 3. Without pending trigger, smarti_consent_replay returns empty string (falls through to pdAgreeText)
$replayEmpty = \LiveHelperChatExtension\lhctelegram\providers\SmartiConsent::replayPendingTrigger([
    'render' => 'smarti_consent_replay',
    'chat' => $mChatAfter,
]);
expectConsent(($replayEmpty['validation_result'] ?? '') === '', 'Expected empty result without pending trigger');

// 4. Excluded triggers (2374, non-group-280 3000) and OzReply (dep_id=6) must NOT be saved
foreach ([
    [1, '2374'],
    [1, '3000'],
    [6, '2381'],
] as [$depId, $tid]) {
    $xChat = new erLhcoreClassModelChat();
    $xChat->nick = 'Excluded visitor';
    $xChat->time = time();
    $xChat->gbot_id = 121;
    $xChat->dep_id = $depId;
    $xChat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
    $xChat->hash = sha1(random_bytes(20));
    $xChat->chat_variables = '{}';
    $xChat->saveThis();
    \LiveHelperChatExtension\lhctelegram\providers\SmartiConsent::onTriggerClick([
        'chat' => $xChat,
        'payload' => $tid,
        'button_payload' => ['payload' => $tid, 'name' => 'Test', 'no_name' => false],
    ]);
    $xReloaded = erLhcoreClassModelChat::fetch($xChat->id, false);
    expectConsent(empty($xReloaded->chat_variables_array['pd_consent_trigger']), "Trigger {$tid} dep {$depId} must not be stored");
}

echo "PASS: pending menu trigger capture and replay work for group 280 and respect exclusions/OzReply scope\n";
