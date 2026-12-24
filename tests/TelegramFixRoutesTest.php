<?php
// Synthetic Telegram input, stubbed bot/roles and connection-private tables.
namespace Longman\TelegramBot {
    class Telegram {}
    class Request {
        public static $sent = [];
        public static function sendMessage($data) {
            self::$sent[] = $data;
            return new class {
                function isOk() { return true; }
                function getResult() { return $this; }
                function getMessageId() { return 900008; }
            };
        }
        public static function emptyResponse() {return 'ignored';}
    }
}
namespace {
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
use LiveHelperChatExtension\lhctelegram\providers\TelegramFix;
use Longman\TelegramBot\Entities\Message;
use Longman\TelegramBot\Request;
class erLhcoreClassModelTelegramOperator {
    public $user;
    public $user_id=10;
    public static function findOne($params) {
        if ($params['filter']['tuser_id'] !== 9999911) return null;
        $op = new self;
        $op->user = (object)['id'=>10,'name_support'=>'Тест'];
        return $op;
    }
}
class erLhcoreClassModelTelegramChat {
    public $chat_id=777;
    public static function findOne($params) {return $params['filter']['type']===2 && $params['filter']['tchat_id']===900007 ? new self : null;}
}
chdir(getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3));
require 'lib/vendor/autoload.php';
require 'ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase', 'autoload'], true, false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
require_once 'extension/lhctelegram/bootstrap/bootstrap.php';
require_once 'extension/lhctelegram/providers/TelegramLiveHelperChatOperator.php';
require_once getenv('FIX_PROVIDER') ?: 'extension/lhctelegram/providers/TelegramFix.php';
$db=ezcDbInstance::get();
foreach (['lhc_telegram_fix','lhc_telegram_fix_note_sequence'] as $name) {
    $ddl=$db->query('SHOW CREATE TABLE '.$name)->fetchColumn(1);
    if(!str_starts_with($ddl,'CREATE TABLE ')) throw new Exception('Unexpected schema');
    $db->exec('CREATE TEMPORARY TABLE '.substr($ddl,13));
}
$bot=(object)['id'=>1,'bot_client'=>1,'bot_username'=>'fixture_bot','bot_api'=>'123456:fixture','group_chat_id'=>-1000000007];
function input($text,$id,$thread=900007,$actor=9999911,$reply=false) {
    $msg=['text'=>$text,'message_id'=>$id,'message_thread_id'=>$thread,'from'=>['id'=>$actor,'first_name'=>'Operator','is_bot'=>false],
        'chat'=>['id'=>-1000000007,'type'=>'supergroup'],'date'=>time(),'is_topic_message'=>true];
    if ($reply) $msg['reply_to_message']=['message_id'=>1234,'text'=>'Письмо mail@example.test','from'=>['id'=>123456,'is_bot'=>true,'first_name'=>'Bot']];
    return new Message($msg,'fixture_bot');
}
function verify($ok) { if (!$ok) throw new Exception('Failed case at line '.debug_backtrace()[0]['line']); }
verify(TelegramFix::fixText('/fix@other_bot test','fixture_bot')===null);
verify(TelegramFix::route(input('/fix bad',900001,900007,999999),$bot)==='ignored');
verify(TelegramFix::route(input('Текст клиенту',900002),$bot)===null);
TelegramFix::route(input('/fix@fixture_bot Проверка',900003,900007,9999911,true),$bot);
TelegramFix::route(input('/fix@fixture_bot Проверка',900003),$bot);
TelegramFix::route(input('/fix',900004,900007,9999911,true),$bot);
verify(end(Request::$sent)['reply_markup']['force_reply']===true);
TelegramFix::route(input('Вторая заметка',900005),$bot);
verify(TelegramFix::route(input('Вторая заметка',900005),$bot)==='ignored');
TelegramFix::route(input('/fix',900012),$bot);
TelegramFix::route(input('/cancel',900013),$bot);
verify(TelegramFix::route(input('Обычный ответ',900006),$bot)===null);
$rows=$db->query('SELECT * FROM lhc_telegram_fix ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
verify(count($rows)===2);
foreach($rows as $row){
    verify($row['status']==='note' && !$row['chat_id']);
    $context=json_decode($row['target_text'],true);
    verify($context['mail_conversation_id']===777 && $context['text']==='Письмо [почта]');
}
verify($rows[1]['comment']==='Вторая заметка');
$topic=(int)@file_get_contents('/var/lib/smartdiag-notes/topic');
if ($topic>0) {
    TelegramFix::route(input('Наблюдение',900011,$topic),$bot);
    $last=$db->query('SELECT target_text FROM lhc_telegram_fix ORDER BY id DESC LIMIT 1')->fetchColumn();
    verify(json_decode($last,true)['source']==='notes');
}
echo "Operator note routing OK\n";
}
