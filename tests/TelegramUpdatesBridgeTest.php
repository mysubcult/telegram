<?php
require_once __DIR__.'/../providers/TelegramUpdatesBridge.php';
use LiveHelperChatExtension\lhctelegram\providers\TelegramUpdatesBridge as Bridge;
$m = ['chat'=>['id'=>-123], 'from'=>['id'=>10], 'message_thread_id'=>42, 'is_topic_message'=>true,
      'text'=>'/updates', 'reply_to_message'=>['message_id'=>5], 'photo'=>[['file_id'=>'small'],['file_id'=>'large']]];
$e=['message'=>$m];
assert(Bridge::identify($e,-123,41)===null);
assert(Bridge::identify($e,-124,42)===null);
assert(Bridge::identify($e,-123,42)['photo']==='large');
assert(Bridge::identify($e,-123,42)['reply']===5);
assert(Bridge::identify(['message'=>['sender_chat'=>[]]+$m],-123,42)===[]);
$cb=['message'=>$m,'id'=>'ok','data'=>'su:list','from'=>['id'=>2]];
assert(Bridge::identify(['callback_query'=>$cb],-123,42)['actor']===2);
assert(Bridge::identify(['callback_query'=>['data'=>'ord:1']+$cb],-123,42)===[]);
assert(Bridge::identify(['callback_query'=>$cb],-123,0)===[]);
assert(Bridge::identify(['callback_query'=>$cb],-123,99)===[]);
assert(Bridge::identify(['message'=>['text'=>'/newpost']+$m],-123,42)['text']==='/newpost');
foreach (['su:new','su:attach:abc','su:publish:abc','su:discard:abc'] as $action) {
    $event = ['callback_query'=>['data'=>$action]+$cb];
    assert(Bridge::identify($event,-123,42)['action']===$action);
    assert(Bridge::identify($event,-123,99)===[]);
}
assert(!Bridge::handle((object)['id'=>1,'bot_client'=>1,'webhook_set'=>1]));
echo "OK\n";
