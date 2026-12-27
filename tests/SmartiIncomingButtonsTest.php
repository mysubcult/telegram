<?php

use LiveHelperChatExtension\lhctelegram\providers\SmartiIncomingButtons;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3));
require 'lib/vendor/autoload.php';
require 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once __DIR__ . '/../providers/SmartiIncomingButtons.php';

function ensureButton($check, $description) {
    if (!$check) { throw new RuntimeException($description); }
}

$db = ezcDbInstance::get();
$webhooks = [];
foreach ([11,12] as $id) {
    $webhooks[$id] = erLhcoreClassModelChatIncomingWebhook::fetch($id, false);
}
foreach (['lh_chat','lh_msg','lh_chat_incoming','lh_chat_online_user','lh_generic_bot_trigger',
    'lh_generic_bot_chat_workflow','lh_generic_bot_pending_event','lh_audits'] as $table) {
    $schema = $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
    $db->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $schema));
}
$db->exec('SET SESSION TRANSACTION READ ONLY');
$dispatcher = erLhcoreClassChatEventDispatcher::getInstance();
$dispatcher->webhooksSet = true;
$dispatcher->globalListenersSet = true;
$dispatcher->listen('chat.webhook_incoming', SmartiIncomingButtons::class . '::filter');
$db->prepare('INSERT INTO lh_generic_bot_trigger(id,bot_id,name,actions,group_id,`default`,default_always,default_unknown)
    VALUES (2087,121,"Consent",?,1,0,0,0)')->execute([json_encode([['type'=>'command', 'content'=>[
        'command'=>'chatvariable','payload'=>'{"pd_consent":"1"}'
    ]]])]);

function fixtureDispatch($webhook, $data) {
    erLhcoreClassChatEventDispatcher::getInstance()->dispatch('chat.webhook_incoming', ['webhook'=>&$webhook, 'data'=>&$data]);
    return [$webhook, $data];
}
function fixtureState($db) {
    $out = [];
    foreach (['lh_chat','lh_msg','lh_chat_incoming','lh_chat_online_user'] as $table) {
        $out[$table] = $db->query("SELECT * FROM `$table` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $out;
}
function unchangedButton($wh,$data,$why) {
    [$next, $event] = fixtureDispatch($wh,$data);
    ensureButton($next === $wh && $event === $data, $why);
}
function fixtureData($id,$callback,$mid,$remote) {
    if ($id === 11) {
        return ['callback_query'=>['id'=>'fixture', 'data'=>$callback,
            'message'=>['message_id'=>$mid,'chat'=>['id'=>$remote,'type'=>'private']]]];
    }
    return ['update_type'=>'message_callback','callback'=>['callback_id'=>'fixture','payload'=>$callback],
        'message'=>['recipient'=>['chat_id'=>$remote],'body'=>['mid'=>$mid]]];
}

function applyMatchingHeaderCond($wh): array {
    $added = [];
    $cond = (string)($wh->conditions_array['header_cond'] ?? '');
    if ($cond === '') {
        return $added;
    }
    foreach (explode('||', $cond) as $pair) {
        if (strpos($pair, '!=') !== false || strpos($pair, '=') === false) {
            continue;
        }
        [$name, $value] = explode('=', $pair, 2);
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', trim($name)));
        $added[$key] = array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null;
        $_SERVER[$key] = $value;
    }
    return $added;
}
function restoreServerKeys(array $saved): void {
    foreach ($saved as $key => $value) {
        if ($value === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $value;
        }
    }
}

$seenDedupKeys = [];
SmartiIncomingButtons::setClickDedupClaimer(static function (string $key, int $ttl) use (&$seenDedupKeys): bool {
    if (isset($seenDedupKeys[$key])) {
        return false;
    }
    $seenDedupKeys[$key] = $ttl;
    return true;
});

foreach ($webhooks as $id=>$wh) {
    $seenDedupKeys = [];
    $savedHeaders = applyMatchingHeaderCond($wh);
    $remote = 80000+$id;
    $mid = $id === 11 ? 123 : 'mid.fixture';
    $label = 'Consent';
    $chat = new erLhcoreClassModelChat();
    $chat->gbot_id=121;
    $chat->status=erLhcoreClassModelChat::STATUS_CLOSED_CHAT;
    $chat->iwh_id=$id;
    $chat->hash=sha1(random_bytes(20));
    $chat->online_user_id=$id;
    $chat->chat_variables='{"pd_consent":"0"}';
    $chat->saveThis();
    $visitor = new erLhcoreClassModelChatOnlineUser();
    $legacyVid = md5($id.'_'.$remote);
    $signedVid = erLhcoreClassChatWebhookIncoming::getOnlineVisitorVid($id, (string)$remote);
    ensureButton(strlen($signedVid) === 40, 'Signed vid must be 40 chars');
    // Cover signed vid for Telegram and legacy md5 vid for MAX first, then verify the other format too.
    $visitor->vid = $id === 11 ? $signedVid : $legacyVid;
    $visitor->saveThis();
    $chat->online_user_id = $visitor->id;
    $chat->updateThis(['update'=>['online_user_id']]);
    // Cover direct lookup and historical cards whose visitor now has a different latest chat.
    $db->prepare('INSERT INTO lh_chat_incoming(chat_id,incoming_id,chat_external_id,payload,utime)
        VALUES (?,?,?,"{}",0)')->execute([999999,$id,$remote]);
    $msg = new erLhcoreClassModelmsg();
    $msg->user_id=-2;
    $msg->chat_id=$chat->id;
    $msg->msg='Card';
    $msg->meta_msg=json_encode(['iwh_msg_id'=>$mid,'content'=>['quick_replies'=>[
        ['type'=>'trigger','content'=>['name'=>$label,'payload'=>2087]]]]]);
    $msg->saveThis();
    $current = substr(md5('2087'),0,16).'__'.substr(md5($label),0,16);
    $stale = 'trigger__'.substr(md5('removed'),0,16).'__'.substr(md5('removed label'),0,16).'__'.$msg->id;
    $old = fixtureData($id,$stale,$mid,$remote);
    $valid = fixtureData($id,'trigger__'.$current.'__'.$msg->id,$mid,$remote);
    $before = fixtureState($db);
    [$filtered, $data] = fixtureDispatch($wh,$old);
    ensureButton($filtered !== $wh && empty($wh->conditions_array['messages']) && $data['messages'] === [], 'Stale callback not consumed locally');
    erLhcoreClassChatWebhookIncoming::processEvent($filtered,$data);
    ensureButton(erLhcoreClassChatWebhookIncoming::$chatInstance === null && fixtureState($db) === $before,
        'Stale callback created a chat, sent a message, or changed stored consent/history');

    // Also verify the alternate vid format (legacy for TG, signed for MAX) and reject mismatched vid.
    $altVid = $id === 11 ? $legacyVid : $signedVid;
    $updVid = $db->prepare('UPDATE lh_chat_online_user SET vid = ? WHERE id = ?');
    $updVid->execute([$altVid, $visitor->id]);
    [$altFiltered, $altData] = fixtureDispatch($wh, $old);
    ensureButton($altFiltered !== $wh && empty($wh->conditions_array['messages']) && $altData['messages'] === [],
        'Stale callback not consumed locally for alternate vid format');
    $updVid->execute(['mismatched_vid_value', $visitor->id]);
    $seenDedupKeys = [];
    unchangedButton($wh, $old, 'Mismatched vid must not swallow historical callback');
    $updVid->execute([$id === 11 ? $signedVid : $legacyVid, $visitor->id]);

    $seenDedupKeys = [];
    unchangedButton($wh, fixtureData($id,$stale,$mid,$remote+1), 'Different remote chat affected');
    $seenDedupKeys = [];
    unchangedButton($wh, fixtureData($id,$stale,'other-mid',$remote), 'Different remote message affected');
    unchangedButton($wh, fixtureData($id,'other_action',$mid,$remote), 'Nontrigger callback affected');
    unchangedButton($wh, fixtureData($id,'trigger__incomplete',$mid,$remote), 'Malformed callback affected');
    unchangedButton($wh,['message'=>['text'=>'hello']], 'Text affected');
    unchangedButton($wh,['message_reaction'=>['chat'=>['id'=>$remote]]], 'Delivery event affected');
    $other = clone $wh;
    $other->id=88;
    unchangedButton($other,$old,'Different webhook affected');
    foreach (['header_cond'=>'X-Fixture-Secret=absent','main_cond'=>'event_type=missing'] as $key=>$value) {
        $locked = clone $wh;
        $locked->conditions_array = array_merge($wh->conditions_array,[$key=>$value]);
        unchangedButton($locked,$old,"Failed $key bypassed");
    }
    $db->exec('UPDATE lh_chat SET gbot_id=120 WHERE id='.(int)$chat->id);
    $seenDedupKeys = [];
    unchangedButton($wh,$old,'Other bot affected');
    $db->exec('UPDATE lh_chat SET status=0, gbot_id=121 WHERE id='.(int)$chat->id);
    $seenDedupKeys = [];
    unchangedButton($wh,$old,'Open chat affected');
    $db->exec('UPDATE lh_chat SET status=2 WHERE id='.(int)$chat->id);

    $seenDedupKeys = [];
    unchangedButton($wh,$valid,'Current consent button affected');
    ensureButton(erLhcoreClassChatWebhookIncoming::processMessage($wh,$valid,$valid,true)['type'] === 'button',
        'Live conditions do not recognize valid callback');
    erLhcoreClassGenericBotWorkflow::processTriggerClick($chat,$msg,$current);
    $saved=erLhcoreClassModelChat::fetch($chat->id,false);
    ensureButton($saved->chat_variables_array['pd_consent'] === '1' &&
        erLhcoreClassModelmsg::getCount(['filter'=>['chat_id'=>$chat->id,'user_id'=>0,'msg'=>$label]]) === 1,
        'Valid callback failed to execute actual consent action');

    // Duplicate consent click (2087) while an active chat already has pd_consent=1 must be absorbed.
    $openChat = new erLhcoreClassModelChat();
    $openChat->gbot_id = 121;
    $openChat->status = erLhcoreClassModelChat::STATUS_BOT_CHAT;
    $openChat->iwh_id = $id;
    $openChat->hash = sha1(random_bytes(20));
    $openChat->chat_variables = '{"pd_consent":"1"}';
    $openChat->saveThis();
    $openRemote = 90000 + $id;
    $db->prepare('INSERT INTO lh_chat_incoming(chat_id,incoming_id,chat_external_id,payload,utime)
        VALUES (?,?,?,"{}",0)')->execute([$openChat->id, $id, $openRemote]);
    $consentClick = fixtureData($id, 'trigger__' . $current . '__' . $msg->id, $mid, $openRemote);
    $seenDedupKeys = [];
    [$cFiltered, $cData] = fixtureDispatch($wh, $consentClick);
    ensureButton($cFiltered !== $wh && empty($wh->conditions_array['messages']) && $cData['messages'] === [],
        'Duplicate consent click on active chat with pd_consent=1 was not absorbed');
    SmartiIncomingButtons::releaseLocks();

    // Open chat with pd_consent=0 must still let the consent click pass through.
    $openChat->chat_variables = '{"pd_consent":"0"}';
    $openChat->updateThis(['update' => ['chat_variables']]);
    $seenDedupKeys = [];
    unchangedButton($wh, $consentClick, 'Consent click blocked while pd_consent=0 in active chat');
    SmartiIncomingButtons::releaseLocks();

    // Rapid double/triple tap dedup on active chat menu message (same or different button on same remoteMessage).
    $seenDedupKeys = [];
    $menu1 = fixtureData($id, 'trigger__' . substr(md5('2381'),0,16) . '__' . substr(md5('Menu1'),0,16) . '__' . $msg->id, $mid, $openRemote);
    $menu2 = fixtureData($id, 'trigger__' . substr(md5('2384'),0,16) . '__' . substr(md5('Menu2'),0,16) . '__' . $msg->id, $mid, $openRemote);
    $nextMsg = fixtureData($id, 'trigger__' . substr(md5('2381'),0,16) . '__' . substr(md5('Menu1'),0,16) . '__' . $msg->id, $id === 11 ? 456 : 'mid.next', $openRemote);
    unchangedButton($wh, $menu1, 'First tap on active-chat menu message must pass through');
    [$dupFiltered, $dupData] = fixtureDispatch($wh, $menu1);
    ensureButton($dupFiltered !== $wh && $dupData['messages'] === [], 'Immediate repeat tap on same message must be swallowed');
    [$dup2Filtered, $dup2Data] = fixtureDispatch($wh, $menu2);
    ensureButton($dup2Filtered !== $wh && $dup2Data['messages'] === [], 'Immediate tap on another button of same message must be swallowed');
    unchangedButton($wh, $nextMsg, 'Tap on a different remote message must pass through');

    // Redis error must fail open so valid clicks are never dropped.
    SmartiIncomingButtons::setClickDedupClaimer(static function () {
        throw new RuntimeException('redis down');
    });
    unchangedButton($wh, $menu1, 'Click dedup must fail open when Redis throws');
    SmartiIncomingButtons::setClickDedupClaimer(static function (string $key, int $ttl) use (&$seenDedupKeys): bool {
        if (isset($seenDedupKeys[$key])) {
            return false;
        }
        $seenDedupKeys[$key] = $ttl;
        return true;
    });

    restoreServerKeys($savedHeaders);
}
SmartiIncomingButtons::setClickDedupClaimer(null);
echo "OK — stale Telegram/MAX callbacks preserved chat, consent and history; valid consent, duplicate active consent, rapid-tap dedup, fail-open and unrelated inputs passed\n";
