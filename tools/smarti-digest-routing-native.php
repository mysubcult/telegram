<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3));
require 'lib/vendor/autoload.php'; require 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase','autoload'],true,false); erLhcoreClassSystem::init(); ezcBaseInit::setCallback('ezcInitDatabaseInstance','erLhcoreClassLazyDatabaseConfiguration');
$apply = in_array('--apply', $argv,true);
function cond($id,$items,$callback='') {
    $conditions=[]; foreach ($items as $i=>$item) { $content=$item===['start_or']?['comp'=>'start_or']:['attr'=>$item[0],'comp'=>$item[1],'val'=>$item[2]]; $conditions[]=['_id'=>$id.$i,'type'=>'condition','content'=>$content]; }
    return ['_id'=>$id,'type'=>'conditions','content'=>['conditions'=>$conditions,'attr_options'=>['continue_all'=>false,'callback_match'=>(string)$callback,'callback_unmatch'=>'']]];
}
function stateCmd($id,$data) { return ['_id'=>$id,'type'=>'command','content'=>['command'=>'chatvariable','payload'=>json_encode($data,JSON_THROW_ON_ERROR),'attr_options'=>['as_system'=>true]]]; }
function saveActions($trigger,$actions) { $trigger->actions=json_encode(array_values($actions),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); $trigger->updateThis(['update'=>['actions']]); }
$db=ezcDbInstance::get(); $db->beginTransaction();
try {
    $triggers=[]; $before=[];
    foreach ([2086,2078,2082] as $i) { $triggers[$i]=erLhcoreClassModelGenericBotTrigger::fetch($i,false); $before[$i]=$triggers[$i]->getState(); }
    $a=array_column($triggers[2086]->actions_front,null,'_id'); $b=array_column($triggers[2078]->actions_front,null,'_id'); $c=array_column($triggers[2082]->actions_front,null,'_id');
    if(array_keys($a)!==['pdReqDedup','pdReqMark','pdReqFile','pdReqQ','pdReqText'] || isset($b['testSoftwareGuard']) || isset($c['testButtonSoftwareGuard']) || !isset($b['serialFinishClearPending'],$c['pdGate'])) throw new RuntimeException('Unexpected native trigger state');
    $leaf=new erLhcoreClassModelGenericBotTrigger(); $leaf->bot_id=121; $leaf->group_id=$triggers[2078]->group_id; $leaf->name='Уточнить программу для бесплатного теста EOBD';
    $leaf->actions=json_encode([stateCmd('clearTestSelection',['sd_summary_ready'=>'0','sd_activation_task'=>'']),['_id'=>'askTestSoftware','type'=>'text','content'=>['text'=>'Для бесплатного теста EOBD уточните, пожалуйста, какая программа нужна: Diagzone, X-DIAG, ProDiag, X-PRO5 или ADS?','attr_options'=>['hide_on_next'=>false,'as_json'=>false]]],array_column(erLhcoreClassModelGenericBotTrigger::fetch(2081,false)->actions_front,null,'_id')['serialProcessPending']],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $leaf->saveThis();
    $a['pdReqDedup']['content']['conditions'][1]['content']['attr']='pd_consent_last_seen_msg';
    $a['pdReqMark']=stateCmd('pdReqMark',['pd_consent_last_seen_msg'=>'{args.msg.id}']);
    $last=array_pop($a); $a['pdReqAlreadySent']=cond('pdReqAlreadySent',[['pd_consent_requested','eq','1'],['start_or'],['pd_consent_req_msg','notempty','']]);
    $a['pdReqMarkPrompt']=stateCmd('pdReqMarkPrompt',['pd_consent_requested'=>'1','pd_consent_req_msg'=>'{args.msg.id}']); $a['pdReqText']=$last;
    $enum='Diagzone||X-DIAG||ProDiag||X-PRO5||ADS';
    array_splice($b,array_search('serialFinishClearPending',array_keys($b),true),0,[cond('testSoftwareGuard',[['ai_action_args:task','eq','test_access'],['ai_action_args:software','not_in_list',$enum]],$leaf->id)]);
    array_splice($c,1,0,[cond('testButtonSoftwareGuard',[['sd_activation_task','eq','test_access'],['ai_action_args:software','not_in_list',$enum]],$leaf->id)]);
    saveActions($triggers[2086],$a); saveActions($triggers[2078],$b); saveActions($triggers[2082],$c);
    $db->exec('SAVEPOINT digest_fixture');
    require __DIR__.'/../tests/SmartiDigestRoutingTest.php'; digestRoutingChecks();
    $db->exec('ROLLBACK TO SAVEPOINT digest_fixture'); $db->exec('RELEASE SAVEPOINT digest_fixture');
    if($apply) { $path='/root/lhc-production-backups/digest-20261215-worker2/native-before.json'; if(file_exists($path)) throw new RuntimeException('Backup already exists'); file_put_contents($path,json_encode(['triggers'=>$before,'new_trigger_id'=>$leaf->id],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),LOCK_EX); chmod($path,0600); $db->commit(); echo 'Applied native triggers, clarification ID '.$leaf->id.PHP_EOL; }
    else {$db->rollback(); echo 'Dry run rolled back, clarification ID '.$leaf->id.PHP_EOL;}
} catch(Throwable $e) { $db->rollback(); throw $e; }
