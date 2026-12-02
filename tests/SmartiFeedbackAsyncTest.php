<?php
if (PHP_SAPI !== 'cli') { exit; }
chdir(dirname(__DIR__, 3));
require 'lib/vendor/autoload.php';
require 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
erLhcoreClassSystem::instance()->SiteDir = getcwd() . '/';
erLhcoreClassSystem::setSiteAccess('site_admin');
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once __DIR__ . '/../providers/SmartiFeedback.php';

// The native action queues the same worker arguments as production. Capture them
// instead of enqueuing a live job; run the actual core worker against isolated data.
class erLhcoreClassExtensionLhcphpresque {
    public $jobs = [];
    public function enqueue($queue, $class, $args) { $this->jobs[] = [$queue, $class, $args]; }
}
function checkAsync($ok, $message) { if (!$ok) throw new RuntimeException($message); }
$queue = new erLhcoreClassExtensionLhcphpresque();
(new ReflectionProperty(erLhcoreClassModule::class, 'extensionsBootstraps'))->setValue(null, ['erLhcoreClassExtensionLhcphpresque'=>$queue]);
$dispatcher = new erLhcoreClassChatEventDispatcher();
$dispatcher->webhooksSet = true;
$dispatcher->globalListenersSet = true;
(new ReflectionProperty(erLhcoreClassChatEventDispatcher::class, 'evenDispather'))->setValue(null, $dispatcher);
$dispatcher->listen('chat.genericbot_event_handler', \LiveHelperChatExtension\lhctelegram\providers\SmartiFeedback::class . '::handle');
$db = ezcDbInstance::get();
// Connection-local tables prevent even accidental writes to real messages or events.
foreach (['lh_chat','lh_msg','lh_generic_bot_chat_event','lh_generic_bot_pending_event','lh_audits'] as $table) {
    $schema = $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
    $db->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $schema));
    $db->exec("ALTER TABLE `$table` AUTO_INCREMENT=1500000000");
}
$requestSeen = 0;
$liveSynthetic = in_array('--live-synthetic', $argv, true);
$dispatcher->listen('chat.rest_api_make_request', static function ($p) use (&$requestSeen, $liveSynthetic) {
    checkAsync((int)$p['params_customer']['rest_api']->id === 116, 'Unexpected API blocked');
    $body = json_decode($p['params_request']['body'], true, 512, JSON_THROW_ON_ERROR);
    $input = json_decode($body['messages'][1]['content'], true, 512, JSON_THROW_ON_ERROR);
    checkAsync(is_int($input['request_id'] ?? null), 'Missing request identity');
    $requestSeen++;
    $contentTypes = array_values(array_filter($p['params_request']['headers'], static fn($header) => stripos($header, 'Content-Type:') === 0));
    echo 'Content-Type header count=' . count($contentTypes) . "\n";
    checkAsync($contentTypes === ['Content-Type: application/json'], 'Native raw JSON mode must emit exactly one Content-Type');
    checkAsync($p['url'] === 'https://api.deepseek.com/chat/completions' && $requestSeen === 1, 'Unexpected endpoint or second request blocked');
    if ($liveSynthetic) {
        checkAsync($input['message'] === 'Спасибо, всё заработало.' && $input['context'] === 'Для подключения откройте настройки Bluetooth и выберите диагностический прибор.', 'Only the synthetic input may be sent');
        return;
    }
    $result = ['request_id'=>$input['request_id'], 'kind'=>'feedback_only', 'sentiment'=>'positive', 'needs_help'=>false];
    return ['status'=>erLhcoreClassChatEventDispatcher::STOP_WORKFLOW,'processed'=>true,'http_response'=>json_encode(['choices'=>[['message'=>['content'=>json_encode($result, JSON_PRETTY_PRINT)]]]]),'http_error'=>'','http_code'=>200];
});
$dispatcher->listen('chat.rest_api_after_request', static function ($p) {
    checkAsync((int)$p['restapi']->id === 116, 'Unexpected REST result');
    $r = $p['response'];
    $result=json_decode((string)$r['content'],true);
    $raw=json_decode((string)$r['content_raw'],true);
    echo 'REST code=' . (int)$r['http_code'] . ' route=' . ($r['id'] ?? 'none') . ' valid_json=' . (int)is_array($result)
        . ' response_json=' . (int)is_array($raw) . ' transport_error=' . (int)!empty($r['http_error'])
        . ' id_type=' . get_debug_type($result['request_id']??null) . ' help_type=' . get_debug_type($result['needs_help']??null) . "\n";
});
$run = static function($chat, $id, $msg=null) {
    $t=erLhcoreClassModelGenericBotTrigger::fetch($id);
    erLhcoreClassGenericBotWorkflow::processTrigger($chat, $t, true, ['args'=>['chat'=>$chat,'msg'=>$msg]]);
};
$msg = static function($chat,$role,$text,$age=0) {
    $m=new erLhcoreClassModelmsg(); $m->chat_id=$chat->id; $m->user_id=$role; $m->msg=$text; $m->time=time()-$age; $m->saveThis();
    $chat->last_msg_id=$m->id; $chat->updateThis(['update'=>['last_msg_id']]); return $m;
};
$chat=new erLhcoreClassModelChat(); $chat->dep_id=4; $chat->gbot_id=121; $chat->status=5; $chat->time=time()-50000;
$chat->nick='Synthetic'; $chat->hash=sha1(random_bytes(24)); $chat->chat_variables='{"pd_consent":"1"}'; $chat->saveThis();
$msg($chat,0,'Как подключить прибор?',49010);
$msg($chat,-2,'Для подключения откройте настройки Bluetooth и выберите диагностический прибор.',49000);
erLhcoreClassSystem::instance()->backgroundMode=false;
$run($chat,2279);
$chat->refreshThis(); unset($chat->chat_variables_array);
checkAsync(($chat->chat_variables_array['sd_feedback']['phase']??null)==='waiting','Invitation failed');
$reply=$msg($chat,0,'Спасибо, всё заработало.');
$run($chat,2057,$reply);
checkAsync(count($queue->jobs)===1,'Expected a single native queued job');
[$queueName,$class,$args]=$queue->jobs[0];
checkAsync($queueName==='lhc_rest_api_queue' && $class==='erLhcoreClassLHCBotWorker','Unexpected queue');
erLhcoreClassSystem::instance()->backgroundMode=true;
$worker=new $class(); $worker->args=$args; $worker->perform();
$chat->refreshThis(); unset($chat->chat_variables_array);
$state=$chat->chat_variables_array['sd_feedback'];
$tag=erLhcoreClassModelmsg::fetch($reply->id,false)->meta_msg_array['content']['smarti_feedback']??[];
echo 'phase=' . $state['phase'] . ' kind=' . ($state['kind']??'none') . ' processed=' . (int)!empty($state['processed_msg_id']) . ' tag=' . ($tag['kind']??'none') . "\n";
checkAsync($requestSeen===1 && ($tag['kind']??null)==='feedback_only' && $state['phase']==='feedback','Actual async worker did not tag feedback');
echo 'PASS: native queued feedback worker; isolated synthetic tables and ' . ($liveSynthetic ? 'real synthetic-only HTTP' : 'mocked HTTP') . "\n";
