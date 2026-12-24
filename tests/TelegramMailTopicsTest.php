<?php

/**
 * Checks of the mail topic text: quoted history is cut, HTML-only e-mails become text,
 * the customer is taken from Reply-To when a form sends from its own address.
 * Run with: php tests/TelegramMailTopicsTest.php
 */

require_once __DIR__ . '/../providers/TelegramMailTopics.php';

use LiveHelperChatExtension\lhctelegram\providers\TelegramMailTopics;

function expectMailTopic($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// Keep buildBody independent of the live back office and Telegram.
class erConfigClassLhConfig
{
    public static function getInstance() { return new self(); }
    public function getSetting(...$args) { return ''; }
}

$receipt = [
    'mailbox_id' => 7, 'is_external' => 1, 'has_attachment' => 0, 'attachments' => [],
    'alt_body' => '', 'body' => '<h1>Квитанция по заказу</h1><p>№&nbsp;SD-20260101-ABC123</p><p>от 1 января 2026 г. в 12:00</p>'
];
$render = static fn(array $changes) => TelegramMailTopics::buildBody((object)[], (object)($changes + $receipt));
$note = 'Файла и ссылки на квитанцию нет';
$plain = TelegramMailTopics::getMailText((object)$receipt);
expectMailTopic(str_contains($render([]), $note) && str_contains($render([]), 'ABC123'), 'explain heading without losing order number');
expectMailTopic(str_contains($render(['alt_body' => $plain, 'body' => '']), $note), 'plain text heading');
foreach ([
    ['mailbox_id' => 5], ['is_external' => 0], ['has_attachment' => 1],
    ['attachments' => [['name' => 'receipt.pdf', 'size' => 100]]],
    ['body' => $receipt['body'] . '<img src="cid:test">'],
    ['body' => '<a href="/receipt">' . $receipt['body'] . '</a>', 'alt_body' => $plain],
    ['body' => $receipt['body'] . '<p>Итого 200</p>', 'alt_body' => $plain],
    ['alt_body' => $plain . "\n> https://example.com/receipt"],
    ['body' => ''], ['body' => 'Квитанция по заказу']
] as $idx => $changes) {
    expectMailTopic(!str_contains($render($changes), $note), 'unexpected heading notice in case ' . $idx);
}

$mail = (object)[
    'alt_body' => "Thanks, it works now.\n\nOn Mon, 26 Oct 2026 at 10:00, Support <support@example.com> wrote:\n> Please try again",
    'body' => ''
];
expectMailTopic(TelegramMailTopics::getMailText($mail) === 'Thanks, it works now.', 'quoted history after "wrote:" must be cut');

$mail = (object)['alt_body' => "Спасибо!\n\n> цитата\n> ещё", 'body' => ''];
expectMailTopic(TelegramMailTopics::getMailText($mail) === 'Спасибо!', 'lines starting with ">" must be cut');

$mail = (object)['alt_body' => '', 'body' => '<html><head><style>p{color:red}</style></head><body><p>Hello</p><p>World &amp; more</p></body></html>'];
expectMailTopic(TelegramMailTopics::getMailText($mail) === "Hello\nWorld & more", 'HTML-only e-mail must become plain text');

$mail = (object)['alt_body' => str_repeat('a', TelegramMailTopics::BODY_LIMIT + 50), 'body' => ''];
expectMailTopic(mb_strlen(TelegramMailTopics::getMailText($mail)) === TelegramMailTopics::BODY_LIMIT, 'long e-mail must be cut to the limit');

$mailbox = (object)['mail' => 'support@example.com'];
$mail = (object)[
    'mailbox' => $mailbox,
    'from_address' => 'site@example.com',
    'from_name' => 'Ivan (site)',
    'reply_to_data_keyed' => ['ivan@customer.test' => null]
];
$customer = TelegramMailTopics::getCustomer($mail);
expectMailTopic($customer['email'] === 'ivan@customer.test' && $customer['name'] === 'Ivan (site)', 'customer must come from Reply-To');

$mail = (object)[
    'mailbox' => $mailbox,
    'from_address' => 'ivan@customer.test',
    'from_name' => 'Ivan',
    'reply_to_data_keyed' => ['ivan@customer.test' => 'Ivan']
];
$customer = TelegramMailTopics::getCustomer($mail);
expectMailTopic($customer['email'] === 'ivan@customer.test', 'plain e-mail: customer is the sender');

expectMailTopic(TelegramMailTopics::formatAttachments([]) === '', 'no attachment line without files');
expectMailTopic(TelegramMailTopics::formatAttachments([['name' => 'Счёт & <документ>.pdf']]) === '📎 Вложения (1): Счёт &amp; &lt;документ&gt;.pdf', 'array descriptors and safe HTML names');
expectMailTopic(TelegramMailTopics::formatAttachments([['name' => '']]) === '📎 Вложения (1): Файл без названия', 'unnamed attachment is visible');
expectMailTopic(str_contains(TelegramMailTopics::formatAttachments(array_fill(0, 5, ['name' => 'test.pdf'])), 'и ещё 2'), 'long list has an explicit remainder');

// No network, database or production mail files are used. Build synthetic storage
// in an isolated private temp directory and inject the Telegram transport.
require_once __DIR__ . '/../../../lib/vendor_lhc/LiveHelperChat/mailConv/helpers/ValidationHelper.php';
$cwd = getcwd();
$fixtureDir = sys_get_temp_dir() . '/lhc_mail_test_' . bin2hex(random_bytes(12));
mkdir($fixtureDir, 0700);
mkdir($fixtureDir . '/var/storagemail', 0700, true);
chdir($fixtureDir);
try {
    $files = [];
    $makeFile = static function ($id, $name, $extension, $content, $conv = 123) use (&$files) {
        $path = 'var/storagemail/' . $id;
        file_put_contents($path, $content);
        $files[] = (object)['id' => $id, 'message_id' => 456, 'conversation_id' => $conv,
            'name' => $name, 'extension' => $extension, 'file_path_server' => $path];
        return $path;
    };
    $makeFile(1, 'Счёт & данные.txt', 'txt', 'synthetic data');
    $makeFile(2, 'restricted.zip', 'zip', 'restricted type');
    $makeFile(3, 'danger.pdf', 'pdf', "%PDF-1.4\n/JavaScript\n");
    $makeFile(4, 'wrong.txt', 'txt', 'other conversation', 987);
    $makeFile(5, 'failed.txt', 'txt', 'failed upload');
    $makeFile(6, 'last.txt', 'txt', 'last upload');
    $large = $makeFile(7, 'large.txt', 'txt', 'x');
    $handle = fopen($large, 'r+');
    ftruncate($handle, TelegramMailTopics::ATTACHMENT_LIMIT + 1);
    fclose($handle);
    $makeFile(8, 'restricted-descriptor.txt', 'txt', 'blocked');
    $makeFile(9, '../safe.txt', 'txt', 'safe name');
    $makeFile(10, 'absent.txt', 'txt', 'removed');
    unlink('var/storagemail/10');
    $makeFile(11, 'outside.txt', 'txt', 'outside');
    rename('var/storagemail/11', 'outside');
    $files[count($files)-1]->file_path_server = 'outside';
    $makeFile(12, 'native-unassigned.txt', 'txt', 'native mail file with no conversation field', 0);
    $makeFile(13, 'wrong-message.txt', 'txt', 'different message', 0);
    $files[count($files)-1]->message_id = 987;
    $descriptors = array_map(static function ($f) {
        return ['id' => $f->id, 'name' => $f->name, 'restricted_file' => $f->id === 8];
    }, $files);
    $descriptors[] = $descriptors[0]; // duplicated LHC descriptor
    $target = ['chat_id' => -100123, 'message_thread_id' => 111, 'reply_parameters' => ['message_id' => 222]];
    $uploads = [];
    $notices = [];
    TelegramMailTopics::deliverAttachments($descriptors, $files, 456, 123,
        ['file_download_mode' => 1, 'allowed_extensions_public' => 'txt|pdf',
            'allowed_extensions_restricted' => 'zip', 'check_suspicious_pdf' => 1], [], $target,
        static function ($path, $data) use (&$uploads, $target) {
            expectMailTopic($data === $target, 'all files must stay in the acknowledged mail topic');
            $uploads[basename($path)] = [$path, file_get_contents($path), fileperms(dirname($path)) & 0777];
            return basename($path) !== 'failed.txt';
        },
        static function ($name, $reason, $id) use (&$notices) {
            $notices[$id] = $reason;
        });
    expectMailTopic(array_keys($uploads) === ['Счёт & данные.txt', 'failed.txt', 'last.txt', '_safe.txt', 'native-unassigned.txt'],
        'only eligible files upload, duplicate descriptor ignored and later uploads continue after failure');
    expectMailTopic($uploads['Счёт & данные.txt'][1] === 'synthetic data', 'actual file content is sent');
    expectMailTopic(count($notices) === 9,
        'failure notices are emitted for blocked, missing and failed files');
    foreach ([2, 3, 4, 5, 7, 8, 10, 11, 13] as $failed) {
        expectMailTopic(isset($notices[$failed]), 'missing notice for attachment ' . $failed);
    }
    expectMailTopic(str_contains($notices[3], 'PDF'), 'suspicious PDF must remain in LHC');
    expectMailTopic(str_contains($notices[7], '50'), 'actual upload size must be enforced');
    foreach ($uploads as [$path, $contents, $permissions]) {
        expectMailTopic($permissions === 0700 && !file_exists($path) && !is_dir(dirname($path)), 'private staging files must be cleaned');
    }
    expectMailTopic(strlen(TelegramMailTopics::attachmentFilename(str_repeat('я', 200), 'pdf')) <= 200, 'multibyte filename fits filesystem');
} finally {
    foreach (glob('var/storagemail/*') as $path) {
        unlink($path);
    }
    unlink('outside');
    rmdir('var/storagemail');
    rmdir('var');
    chdir($cwd);
    rmdir($fixtureDir);
}

echo "TelegramMailTopicsTest: OK\n";
