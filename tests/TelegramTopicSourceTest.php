<?php
// Isolated transport identity checks: no database or Telegram requests.
class erLhcoreClassModelTelegramBotDep {
    public static function findOne($query) {
        return in_array($query['filter']['dep_id'], [1, 2, 8], true) ? new self() : null;
    }
}
class erLhcoreClassModelDepartament {
    public static function fetch($id) { return (object)['id'=>$id]; }
}
require_once __DIR__ . '/../providers/TelegramTopicIcons.php';
use LiveHelperChatExtension\lhctelegram\providers\TelegramTopicIcons as Icons;
$settings=[1=>['departments'=>[1,2,8,13,14,15], 'scopes'=>[''=>1,'telegram'=>2,'max'=>8]]];
$count=0;
foreach ([1,2,8,13,14,15] as $dep) {
    foreach ([''=>1,'telegram'=>2,'max'=>8,'unknown'=> $dep] as $scope=>$expected) {
        $chat=(object)['dep_id'=>$dep,'department'=>(object)['id'=>$dep],
            'incoming_chat'=>$scope === '' ? null : (object)['incoming'=>(object)['scope'=>$scope]]];
        $actual=Icons::departmentForChat((object)['id'=>1], $chat, $settings);
        if ($actual->id !== $expected) throw new RuntimeException("Wrong source for $dep/$scope");
        $count++;
    }
}
foreach ([[1,4],[1,9],[1,10],[1,11],[3,6]] as [$bot,$dep]) {
    $chat=(object)['dep_id'=>$dep,'department'=>(object)['id'=>$dep],'incoming_chat'=>null];
    if (Icons::departmentForChat((object)['id'=>$bot],$chat,$settings)->id !== $dep)
        throw new RuntimeException('Unrelated department was changed');
    $count++;
}
// Short operator topic titles: "<prefix> <nick> #<id>", no IP/country/referrer/page_title, max 128 UTF-8 chars.
require_once __DIR__ . '/../providers/TelegramLiveHelperChatOperator.php';
$labels = [1 => 'Сайт', 2 => 'TG', 8 => 'Max'];
$ref = new ReflectionProperty(Icons::class, 'botDeps');
$ref->setAccessible(true);
foreach ($labels as $depId => $label) {
    $row = new stdClass();
    $row->topic_label = $label;
    $ref->setValue(null, ['1_' . $depId => $row]);
    $chat = (object)[
        'id' => 28225 + $depId,
        'nick' => 'Иван',
        'ip' => '109.1.2.3',
        'country_code' => 'ru',
        'referrer' => '/catalog/thinkdiag',
        'online_user' => (object)['page_title' => 'СмартДиаг'],
    ];
    $title = \LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::buildOperatorTopicTitle(
        (object)['id' => 1],
        $chat,
        (object)['id' => $depId]
    );
    $expected = $label . ' · Иван #' . (28225 + $depId);
    if ($title !== $expected) {
        throw new RuntimeException("Unexpected topic title: '$title' !== '$expected'");
    }
    $count++;
}
$longNick = str_repeat('ДлинноеИмя', 20);
$longTitle = \LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::buildOperatorTopicTitle(
    (object)['id' => 1],
    (object)['id' => 99999, 'nick' => $longNick],
    (object)['id' => 8]
);
if (mb_strlen($longTitle, 'UTF-8') !== 128 || strpos($longTitle, 'Max · ') !== 0) {
    throw new RuntimeException('Topic title truncation failed: len=' . mb_strlen($longTitle, 'UTF-8'));
}
$count++;
echo "PASS: $count source/routing/unknown/mail/partner/test/topic-title cases; no outbound\n";
