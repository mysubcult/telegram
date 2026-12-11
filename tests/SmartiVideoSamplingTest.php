<?php
declare(strict_types=1);

namespace {
    // Standalone fixtures: no database, no network, no production attachments.
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    final class erLhcoreClassModelmsg {
        public static array $messages = [];
        public static function getList(array $params): array {
            $messages = array_filter(self::$messages, fn($m) => $m->chat_id === $params['filter']['chat_id'] && $m->id <= $params['filterlte']['id']);
            usort($messages, fn($a, $b) => $b->id <=> $a->id);
            return array_slice($messages, 0, $params['limit']);
        }
    }
    final class erLhcoreClassModelChatFile {
        public static array $files = [];
        public function __construct(public int $id, public int $chat_id, public int $user_id, public string $security_hash,
            public string $type, public string $file_path_server, public string $caption_ocr = '') {}
        public static function fetch(int $id): ?self { return self::$files[$id] ?? null; }
    }
}
namespace LiveHelperChat\Models\LHCAbstract {
    final class ChatMessagesGhosting {
        public const MSG_TYPE_REST = 1;
        public static function maskMessage(string $s, array $params): string { return $s; }
    }
}
namespace {
    require_once __DIR__ . '/../providers/SmartiVideoSampler.php';
    require_once __DIR__ . '/../providers/SmartiMediaContext.php';
    require_once __DIR__ . '/../providers/SmartiRest.php';
    use LiveHelperChatExtension\lhctelegram\providers\SmartiVideoSampler as Sampler;
    use LiveHelperChatExtension\lhctelegram\providers\SmartiMediaContext as Context;
    use LiveHelperChatExtension\lhctelegram\providers\SmartiRest;

    function check(bool $pass, string $label): void {
        if (!$pass) throw new RuntimeException($label);
        echo "PASS $label\n";
    }
    function fixture(array $args): void {
        $p = proc_open(array_merge(['/usr/bin/ffmpeg', '-v', 'error', '-nostdin', '-y'], $args), [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>STDERR], $pipes);
        if (!is_resource($p) || proc_close($p) !== 0) throw new RuntimeException('Fixture creation failed');
    }
    function addFile(int $id, string $path, string $type = 'video/mp4', int $chat = 42, int $user = 0): erLhcoreClassModelChatFile {
        return erLhcoreClassModelChatFile::$files[$id] = new erLhcoreClassModelChatFile($id, $chat, $user, md5((string)$id), $type, $path);
    }
    function mark(erLhcoreClassModelChatFile $file): string { return '[file=' . $file->id . '_' . $file->security_hash . ']'; }
    function message(int $id, int $user, string $msg): object { return (object)['id'=>$id, 'chat_id'=>42, 'user_id'=>$user, 'msg'=>$msg]; }
    function body(array $parts = [['text'=>'Что видно на видео?']]): string { return json_encode(['contents'=>[['role'=>'user','parts'=>$parts]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE); }
    function videoPart(string $data): array { return ['inlineData'=>['mimeType'=>'video/mp4','data'=>base64_encode($data)]]; }

    $dir = sys_get_temp_dir() . '/smarti-video-fixture-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $video = $dir . '/sample.mp4';
    $bad = $dir . '/bad.mp4';
    $big = $dir . '/big.mp4';
    $long = $dir . '/long.mp4';
    $wide = $dir . '/wide.mp4';
    $audio = $dir . '/audio.mp4';
    $playlist = $dir . '/playlist.mp4';
    $photo = $dir . '/photo.jpg';
    $link = $dir . '/link.mp4';
    try {
        fixture(['-f','lavfi','-i','testsrc2=size=320x240:rate=10','-f','lavfi','-i','sine=frequency=440','-t','4','-threads','1','-c:v','libx264','-preset','ultrafast','-pix_fmt','yuv420p','-c:a','aac',$video]);
        $start = hrtime(true);
        $sample = Sampler::sample($video, 'video/mp4');
        $elapsed = (hrtime(true)-$start)/1e9;
        check($sample !== null && $sample['frames'] === 4 && $elapsed < 7.0, 'four distinct frames within decoder budget (' . round($elapsed, 2) . ' s)');
        $size = getimagesizefromstring($sample['jpeg']);
        check($size[0] === 1440 && $size[1] === 1488 && $size['mime'] === 'image/jpeg' && strlen($sample['jpeg']) <= Sampler::MAX_SHEET_BYTES, 'contact sheet bounded JPEG, no video/audio payload');
        file_put_contents($photo, $sample['jpeg']);
        file_put_contents($bad, 'not a video');
        $fh = fopen($big, 'wb'); ftruncate($fh, Sampler::MAX_INPUT_BYTES + 1); fclose($fh);
        fixture(['-f','lavfi','-i','color=c=red:size=64x64:rate=1','-t','121','-threads','1','-c:v','libx264','-preset','ultrafast',$long]);
        fixture(['-f','lavfi','-i','color=c=red:size=4200x32:rate=1','-t','1','-threads','1','-c:v','libx264','-preset','ultrafast',$wide]);
        fixture(['-f','lavfi','-i','sine=frequency=440','-t','1','-c:a','aac',$audio]);
        file_put_contents($playlist, "#EXTM3U\n#EXT-X-TARGETDURATION:1\n#EXTINF:1,\nhttp://127.0.0.1:9/no-access\n#EXT-X-ENDLIST\n");
        symlink($video, $link);
        foreach ([$bad, $big, $long, $wide, $audio, $playlist, $link, $dir . '/missing.mp4'] as $path) {
            check(Sampler::sample($path, 'video/mp4') === null, 'reject ' . basename($path));
        }
        check(Sampler::sample($video, 'video/unsupported') === null, 'unsupported MIME rejected');
        $lockPath = sys_get_temp_dir() . '/smarti-video-' . posix_geteuid() . '/lock';
        $lock = fopen($lockPath, 'c'); flock($lock, LOCK_EX);
        $start = hrtime(true);
        check(Sampler::sample($video, 'video/mp4') === null && (hrtime(true)-$start)/1e9 < 0.25, 'busy decoder fails fast, no queued decode');
        flock($lock, LOCK_UN); fclose($lock);
        check(count(scandir(dirname($lockPath))) === 3, 'only lock file remains, no frame or probe files');

        $chat = (object)['id'=>42,'gbot_id'=>121,'dep_id'=>4,'theme_id'=>10,'iwh_id'=>0,'chat_variables_array'=>['pd_consent'=>'1'],'last_msg_id'=>10];
        $file = addFile(1, $video);
        $foreign = addFile(2, $video, 'video/mp4', 43);
        $operator = addFile(3, $video, 'video/mp4', 42, 17);
        $corrupt = addFile(4, $bad);
        $other = addFile(5, $video);
        $image = addFile(6, $photo, 'image/jpeg');
        $native = body([['text'=>'Посмотрите'], videoPart('full-video-fixture'), ['inline_data'=>['mime_type'=>'audio/ogg','data'=>'EXISTING_AUDIO']]]);
        $stripped = Context::stripNativeVideos($native, $chat);
        check($stripped !== null && !str_contains($stripped, base64_encode('full-video-fixture')) && str_contains($stripped, 'EXISTING_AUDIO'), 'native video stripped, existing non-video media unchanged');
        erLhcoreClassModelmsg::$messages = [message(10,0,mark($file)."\n".mark($file))];
        $r = Context::augment($native, $chat, 10, 40);
        check($r !== null && $r['video_sheets'] === 1 && $r['images'] === 1 && $r['video_fallbacks'] === 0, 'valid current video sampled once, duplicate reference ignored');
        check(!str_contains($r['body'], base64_encode('full-video-fixture')) && str_contains($r['body'], 'звук не обрабатывался') && str_contains($r['body'], 'не просмотр всего ролика'), 'honest frame-only note and no original video');
        $decoded = json_decode($r['body'], true, 512, JSON_THROW_ON_ERROR);
        $parts = $decoded['contents'][0]['parts'];
        $last = end($parts);
        check($last['inlineData']['mimeType'] === 'image/jpeg' && getimagesizefromstring(base64_decode($last['inlineData']['data']))['mime'] === 'image/jpeg', 'actual inline sheet accepted by image path');
        $method = ['id'=>'followupMethod1'];
        SmartiRest::beforeRequest(['restapi'=>(object)['id'=>104], 'method'=>&$method, 'params'=>[]]);
        $curl = curl_init();
        SmartiRest::sending(['method_settings'=>$method,'params_customer'=>['chat'=>$chat,'msg'=>(object)['id'=>10],'action'=>['content'=>[]]],'params_request'=>['body'=>$native],'ch'=>$curl]);
        curl_close($curl);
        check($method['_smarti_trace']->media_context['video_sheets'] === 1, 'follow-up REST hook applies video sheet without sending request');

        erLhcoreClassModelmsg::$messages = [message(10,0,mark($file)."\n".mark($other))];
        $r = Context::augment(body(),$chat,10,40);
        check($r['video_sheets'] === 1 && $r['video_fallbacks'] === 1, 'one video per request, other video gets fallback');
        erLhcoreClassModelmsg::$messages = [message(10,0,mark($corrupt))];
        $r = Context::augment(body(),$chat,10,40);
        check($r['video_sheets'] === 0 && $r['video_fallbacks'] === 1 && $r['images'] === 0 && str_contains($r['body'],'ролик не просмотрен'), 'corrupt input falls back explicitly');
        erLhcoreClassModelmsg::$messages = [message(10,0,mark($foreign)."\n".mark($operator)."\n".'[file=1_'.str_repeat('0',32).']'),message(11,0,mark($file))];
        check(Context::augment(body(),$chat,10,40) === null, 'foreign chat/operator/bad hash/future file excluded');
        erLhcoreClassModelmsg::$messages = [message(8,0,mark($file)),message(9,-2,'Ответ'),message(10,0,'Уточнение')];
        $r = Context::augment(body(),$chat,10,40);
        check($r['video_sheets'] === 0 && $r['images'] === 0 && str_contains($r['body'],'ранее присланное видео'), 'historical video not decoded again');
        erLhcoreClassModelmsg::$messages = [message(10,0,mark($file)."\n".mark($image))];
        $r = Context::augment(body(),$chat,10,40);
        check($r['video_sheets'] === 1 && $r['images'] === 2, 'mixed photo/video album retained');
        $largeBody = body([['text'=>str_repeat('x', 16*1024*1024-50000)]]);
        erLhcoreClassModelmsg::$messages = [message(10,0,mark($file))];
        $r = Context::augment($largeBody,$chat,10,40);
        check($r !== null && $r['video_sheets'] === 0 && $r['video_fallbacks'] === 1 && strlen($r['body']) <= 16*1024*1024, 'request budget prevents decode and payload growth');
        $chat->chat_variables_array = ['pd_consent'=>'0'];
        check(Context::augment(body(),$chat,10,40) === null && Context::stripNativeVideos($native,$chat) !== null, 'no consent: no sampling, native video still removed');
        $chat->chat_variables_array = ['pd_consent'=>'1'];
        foreach (['dep_id'=>6,'theme_id'=>21,'iwh_id'=>99,'gbot_id'=>120] as $prop=>$value) {
            $old=$chat->$prop; $chat->$prop=$value;
            check(Context::augment(body(),$chat,10,40) === null && Context::stripNativeVideos($native,$chat) === null, 'out of scope: '.$prop);
            $chat->$prop=$old;
        }
        foreach ([11,12] as $channel) {
            $chat->iwh_id=$channel;
            check(Context::stripNativeVideos($native,$chat) !== null, 'allowed channel '.$channel);
        }
        echo "All video sampling tests passed.\n";
    } finally {
        foreach ([$video,$bad,$big,$long,$wide,$audio,$playlist,$photo,$link] as $p) if (is_file($p)||is_link($p)) unlink($p);
        rmdir($dir);
    }
}
