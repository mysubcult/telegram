<?php

/**
 * Isolated contract checks for Telegram reply parsing, namespace isolation,
 * long-message splitting, and stale-reply fallback decisions.
 * Run with: php tests/TelegramReplyContractTest.php
 */

require_once __DIR__ . '/../bootstrap/bootstrap.php';

function expectTelegramContract($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$message = (object)[
    'raw_data' => [
        'message_id' => 101,
        'message_thread_id' => 50,
        'reply_to_message' => ['message_id' => 90],
        'quote' => ['text' => 'quoted text']
    ]
];
$reply = erLhcoreClassExtensionLhctelegram::extractTelegramReplyData($message);
expectTelegramContract($reply['message_id'] === 101, 'message id must come from raw_data');
expectTelegramContract($reply['reply_message_id'] === 90, 'reply id must come from reply_to_message');
expectTelegramContract($reply['is_explicit_reply'] === true, 'ordinary reply must be explicit');
expectTelegramContract($reply['quote_text'] === 'quoted text', 'top-level quote must be read from raw_data');

$nestedQuote = (object)[
    'raw_data' => [
        'message_id' => 102,
        'message_thread_id' => 50,
        'reply_to_message' => [
            'message_id' => 91,
            'quote' => ['text' => 'nested quoted text']
        ]
    ]
];
$reply = erLhcoreClassExtensionLhctelegram::extractTelegramReplyData($nestedQuote);
expectTelegramContract($reply['quote_text'] === 'nested quoted text', 'nested quote must be supported');

$topicRoot = (object)[
    'raw_data' => [
        'message_id' => 103,
        'message_thread_id' => 50,
        'reply_to_message' => [
            'message_id' => 50,
            'forum_topic_created' => ['name' => 'Topic']
        ]
    ]
];
$reply = erLhcoreClassExtensionLhctelegram::extractTelegramReplyData($topicRoot);
expectTelegramContract($reply['is_explicit_reply'] === false, 'topic root service message is not a quote');

$topicRootReply = (object)[
    'raw_data' => [
        'message_id' => 105,
        'message_thread_id' => 50,
        'reply_to_message' => [
            'message_id' => 50
        ]
    ]
];
$reply = erLhcoreClassExtensionLhctelegram::extractTelegramReplyData($topicRootReply);
expectTelegramContract($reply['is_explicit_reply'] === true, 'ordinary reply to a topic root must be explicit');

$referenceMethod = new ReflectionMethod('erLhcoreClassExtensionLhctelegram', 'buildTelegramReplyReference');
$referenceMethod->setAccessible(true);
$localReference = $referenceMethod->invoke(null, 12, 90, '');
expectTelegramContract(
    $localReference['db_msg_id'] === 12
    && $localReference['telegram_message_id'] === 90
    && !array_key_exists('iwh_msg_id', $localReference),
    'local-only quote must not create an empty external reply ID'
);
$externalReference = $referenceMethod->invoke(null, 12, 90, 'tg-90');
expectTelegramContract($externalReference['iwh_msg_id'] === 'tg-90', 'external reply ID is preserved');
$formatMethod = new ReflectionMethod('erLhcoreClassExtensionLhctelegram', 'formatTelegramQuotedText');
$formatMethod->setAccessible(true);
expectTelegramContract(
    $formatMethod->invoke(null, 'reply body', 12, 'local quote', '') === '[quote]local quote[/quote]reply body',
    'local-only quote must keep a display marker without a core reply ID'
);
expectTelegramContract(
    preg_match('#\[quote="?([0-9]+)"?\]#i', $formatMethod->invoke(null, 'reply body', 12, 'local quote', '')) !== 1,
    'local-only quote must not add a numeric core reply marker'
);
expectTelegramContract(
    $formatMethod->invoke(null, 'reply body', 12, 'external quote', 'tg-90') === '[quote=12]external quote[/quote]reply body',
    'external quote keeps the core reply marker'
);
expectTelegramContract(
    erLhcoreClassExtensionLhctelegram::normalizeTelegramQuoteText('[quote=99]nested[/quote] text') === 'nested text',
    'nested quote markers must not be injected from Telegram text'
);

$stored = (object)[
    'msg' => 'fallback [file=12_0123456789abcdef0123456789abcdef]',
    'meta_msg_array' => [
        'tg_topic_msg_map' => [
            '90' => ['caption' => 'stored caption']
        ]
    ]
];
expectTelegramContract(
    erLhcoreClassExtensionLhctelegram::getStoredTelegramMessageText($stored, 90) === 'stored caption',
    'stored caption must win when Telegram omits quote'
);
expectTelegramContract(
    erLhcoreClassExtensionLhctelegram::getStoredTelegramMessageText($stored, 91) === 'fallback',
    'file embeds must be removed from fallback text'
);

$namespaceA = erLhcoreClassExtensionLhctelegram::getTelegramTopicNamespace(7, '-100123');
$namespaceB = erLhcoreClassExtensionLhctelegram::getTelegramTopicNamespace(8, '-100123');
expectTelegramContract($namespaceA !== $namespaceB, 'bot namespaces must be distinct');
$namespaced = (object)[
    'msg' => 'legacy fallback',
    'meta_msg_array' => [
        'tg_topic_msg_contexts' => [
            $namespaceA => ['map' => ['90' => ['text' => 'source A text']], 'latest_id' => 90],
            $namespaceB => ['map' => ['90' => ['text' => 'source B text']], 'latest_id' => 90]
        ]
    ]
];
expectTelegramContract(
    erLhcoreClassExtensionLhctelegram::getStoredTelegramMessageText($namespaced, 90, ['bot_id' => 7, 'group_chat_id' => '-100123']) === 'source A text',
    'source A namespace must resolve its own text'
);
expectTelegramContract(
    erLhcoreClassExtensionLhctelegram::getStoredTelegramMessageText($namespaced, 90, ['bot_id' => 8, 'group_chat_id' => '-100123']) === 'source B text',
    'source B namespace must resolve its own text'
);
$namespaced->meta_msg_array['tg_topic_msg_contexts'][$namespaceA]['map']['91'] = [
    'caption' => 'caption &amp; [file=12_0123456789abcdef0123456789abcdef]'
];
expectTelegramContract(
    erLhcoreClassExtensionLhctelegram::getStoredTelegramMessageText($namespaced, 91, ['bot_id' => 7, 'group_chat_id' => '-100123']) === 'caption &',
    'stored HTML captions and file embeds must be normalized for fallback quotes'
);
$namespaced->meta_msg_array['tg_topic_msg_contexts'][$namespaceA]['map']['92'] = [
    'text' => null,
    'kind' => 'text'
];
expectTelegramContract(
    erLhcoreClassExtensionLhctelegram::getStoredTelegramMessageText($namespaced, 92, ['bot_id' => 7, 'group_chat_id' => '-100123']) === 'legacy fallback',
    'null namespaced map text must fall back to the stored message body'
);
expectTelegramContract(
    erLhcoreClassExtensionLhctelegram::stripTelegramFileEmbedsText('operator body [file=12_0123456789abcdef0123456789abcdef]') === 'operator body',
    'Telegram command text helper must strip file embeds without Update delegation'
);
$genericMessageSource = file_get_contents(__DIR__ . '/../classes/Commands/GenericmessageCommand.php');
expectTelegramContract(
    is_string($genericMessageSource) && strpos($genericMessageSource, '::stripTelegramFileEmbedsText($text)') !== false,
    'Telegram generic command must use the extension text helper explicitly'
);

$extension = new erLhcoreClassExtensionLhctelegram();
$sendFileMethod = new ReflectionMethod($extension, 'sendTelegramChatFile');
$sendFileMethod->setAccessible(true);
$missingFile = (object)['file_path_server' => sys_get_temp_dir() . '/telegram-contract-missing-file'];
expectTelegramContract(
    $sendFileMethod->invoke($extension, (object)[], ['file' => $missingFile], '') === false,
    'missing local files must not be sent as broken download URLs'
);
$splitMethod = new ReflectionMethod($extension, 'getTelegramMessageChunks');
$splitMethod->setAccessible(true);
$lengthMethod = new ReflectionMethod($extension, 'getTelegramTextLength');
$lengthMethod->setAccessible(true);
$chunks = $splitMethod->invoke($extension, [
    'chat_id' => -100,
    'message_thread_id' => 77,
    'parse_mode' => 'HTML',
    'reply_parameters' => array('message_id' => 91),
    'text' => str_repeat('A&B <i>quoted</i> ', 400)
]);
expectTelegramContract(count($chunks) > 1, 'long text must be split');
foreach ($chunks as $index => $chunk) {
    expectTelegramContract($lengthMethod->invoke($extension, $chunk['text']) <= 4000, 'split chunk must be within Telegram limit');
    expectTelegramContract(strpos($chunk['text'], '&apos;') === false, 'split HTML must not emit unsupported apostrophe entity');
    if ($index > 0) {
        expectTelegramContract(!isset($chunk['reply_parameters']), 'only first split chunk keeps reply target');
    }
}

$emojiChunks = $splitMethod->invoke($extension, [
    'chat_id' => -100,
    'text' => str_repeat('😀', 3000)
]);
expectTelegramContract(count($emojiChunks) > 1, 'surrogate-pair text must be split by UTF-16 length');
foreach ($emojiChunks as $chunk) {
    expectTelegramContract($lengthMethod->invoke($extension, $chunk['text']) <= 4000, 'emoji split chunk must be within UTF-16 limit');
}

$ampChunks = $splitMethod->invoke($extension, [
    'chat_id' => -100,
    'parse_mode' => 'HTML',
    'text' => str_repeat('&', 4096)
]);
expectTelegramContract(count($ampChunks) > 1, 'HTML entities must be measured after escaping');
foreach ($ampChunks as $chunk) {
    expectTelegramContract($lengthMethod->invoke($extension, $chunk['text']) <= 4000, 'escaped HTML chunk must be within UTF-16 limit');
}

$literalLessThanChunks = $splitMethod->invoke($extension, [
    'chat_id' => -100,
    'parse_mode' => 'HTML',
    'text' => str_repeat('<', 5000)
]);
expectTelegramContract(count($literalLessThanChunks) > 1, 'literal HTML less-than signs must be split');
foreach ($literalLessThanChunks as $chunk) {
    expectTelegramContract($lengthMethod->invoke($extension, $chunk['text']) <= 4000, 'literal less-than chunk must be within UTF-16 limit');
    expectTelegramContract(strpos($chunk['text'], '&lt;') !== false, 'literal less-than signs must be escaped');
}

$shortHtml = $splitMethod->invoke($extension, [
    'chat_id' => -100,
    'parse_mode' => 'HTML',
    'text' => '<i>short valid HTML</i>'
]);
expectTelegramContract(count($shortHtml) === 1 && $shortHtml[0]['text'] === '<i>short valid HTML</i>', 'short valid HTML must keep its markup');


$ezcBase = (getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3)) . '/ezcomponents/Base/src/base.php';
if (is_file($ezcBase)) {
    require_once $ezcBase;
    spl_autoload_register(array('ezcBase','autoload'), true, false);
    if (class_exists('erLhcoreClassSystem')) {
        erLhcoreClassSystem::init();
        ezcBaseInit::setCallback('ezcInitDatabaseInstance','erLhcoreClassLazyDatabaseConfiguration');
    }
}

$vendorAutoload = (getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3)) . '/lib/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
    $entity = new \Longman\TelegramBot\Entities\Message([
        'message_id' => 104,
        'message_thread_id' => 50,
        'reply_to_message' => ['message_id' => 92],
        'quote' => ['text' => 'entity quote']
    ], 'contract_bot');
    $reply = erLhcoreClassExtensionLhctelegram::extractTelegramReplyData($entity);
    expectTelegramContract($reply['reply_message_id'] === 92 && $reply['quote_text'] === 'entity quote', 'installed telegram-core entity compatibility');

    $fixture = tempnam(sys_get_temp_dir(), 'tg_contract_');
    file_put_contents($fixture, 'file');
    $handle = \Longman\TelegramBot\Request::encodeFile($fixture);
    expectTelegramContract(is_resource($handle), 'Request::encodeFile must return a readable resource');
    fclose($handle);
    unlink($fixture);

    // Guzzle consumes and closes multipart resources. The wrapper must reopen
    // the local file before retrying a stale reply target.
    $responses = [
        new \GuzzleHttp\Psr7\Response(200, [], '{"ok":false,"error_code":400,"description":"Bad Request: message to be replied not found"}'),
        new \GuzzleHttp\Psr7\Response(200, [], '{"ok":true,"result":{"message_id":123,"date":1,"chat":{"id":-100}}}')
    ];
    $requestBodies = [];
    $handler = function ($request, $options) use (&$responses, &$requestBodies) {
        $requestBodies[] = $request->getBody()->getContents();
        return \GuzzleHttp\Promise\Create::promiseFor(array_shift($responses));
    };
    new \Longman\TelegramBot\Telegram('123456:ABC-DEF1234ghIkl-zyx57W2v1u123ew11', 'contract_bot');
    \Longman\TelegramBot\Request::setClient(new \GuzzleHttp\Client(['handler' => $handler]));

    $retryFixture = tempnam(sys_get_temp_dir(), 'tg_retry_');
    file_put_contents($retryFixture, 'retry-fixture-payload');
    $retryHandle = \Longman\TelegramBot\Request::encodeFile($retryFixture);
    $retryMethod = new ReflectionMethod($extension, 'sendTelegramRequest');
    $retryMethod->setAccessible(true);
    $retryResponse = $retryMethod->invoke($extension, 'sendDocument', [
        'chat_id' => -100,
        'message_thread_id' => 77,
        'document' => $retryHandle,
        'reply_parameters' => array('message_id' => 91)
    ], $retryFixture, 'document');
    expectTelegramContract($retryResponse->isOk(), 'multipart stale-reply retry must succeed');
    expectTelegramContract(count($requestBodies) === 2, 'multipart stale-reply retry must make two requests');
    expectTelegramContract(strpos($requestBodies[0], 'retry-fixture-payload') !== false && strpos($requestBodies[1], 'retry-fixture-payload') !== false, 'multipart retry must include the file payload twice');
    expectTelegramContract(strpos($requestBodies[1], 'reply_parameters') === false, 'multipart retry must remove stale reply target');
    if (is_resource($retryHandle)) {
        fclose($retryHandle);
    }
    unlink($retryFixture);
}

$fallbackMethod = new ReflectionMethod($extension, 'shouldRetryTelegramWithoutReply');
$fallbackMethod->setAccessible(true);
$topicMethod = new ReflectionMethod($extension, 'isTelegramTopicUnavailable');
$topicMethod->setAccessible(true);
$staleReply = new class {
    public function isOk() { return false; }
    public function getErrorCode() { return 400; }
    public function getDescription() { return 'Bad Request: message to be replied not found'; }
};
$otherError = new class {
    public function isOk() { return false; }
    public function getErrorCode() { return 400; }
    public function getDescription() { return 'Bad Request: chat not found'; }
};
expectTelegramContract($fallbackMethod->invoke($extension, $staleReply) === true, 'stale reply must trigger fallback');
expectTelegramContract($fallbackMethod->invoke($extension, $otherError) === false, 'unrelated API error must not retry');
expectTelegramContract($topicMethod->invoke($extension, $staleReply) === false, 'stale reply is not a deleted topic');
$deletedTopic = new class {
    public function isOk() { return false; }
    public function getErrorCode() { return 400; }
    public function getDescription() { return 'Bad Request: message thread not found'; }
};
expectTelegramContract($topicMethod->invoke($extension, $deletedTopic) === true, 'deleted topic must be detected');

$testExtension = new erLhcoreClassExtensionLhctelegram();
$getSendMessageIdsMethod = new ReflectionMethod($testExtension, 'getTelegramSendMessageIds');
$getSendMessageIdsMethod->setAccessible(true);
if (class_exists('\\Longman\\TelegramBot\\Entities\\ServerResponse')) {
    $mockResponse = new \Longman\TelegramBot\Entities\ServerResponse([
        'ok' => true,
        'result' => [
            'message_id' => 182537,
            'date' => 1789114996,
            'chat' => ['id' => -1001946886605]
        ]
    ], 'contract_bot');
    $extractedIds = $getSendMessageIdsMethod->invoke($testExtension, $mockResponse);
    expectTelegramContract($extractedIds === [182537], 'getTelegramSendMessageIds must extract message_id from ServerResponse');
}


expectTelegramContract(is_callable('erLhcoreClassExtensionLhctelegram::getTelegramTopicContextForChat'), 'getTelegramTopicContextForChat must be callable');
expectTelegramContract(is_callable('LiveHelperChatExtension\\lhctelegram\\providers\\TelegramLiveHelperChatOperator::getTelegramTopicContextForChat'), 'Operator getTelegramTopicContextForChat must be callable');
expectTelegramContract(is_callable('erLhcoreClassExtensionLhctelegram::getTelegramTopicNamespaceFromContext'), 'getTelegramTopicNamespaceFromContext must be callable');
expectTelegramContract(is_callable('LiveHelperChatExtension\\lhctelegram\\providers\\TelegramLiveHelperChatOperator::getTelegramTopicNamespaceFromContext'), 'Operator getTelegramTopicNamespaceFromContext must be callable');

$mockTchat = (object)['bot_id' => 2, 'bot' => (object)['group_chat_id' => '-100999']];
$ctx = erLhcoreClassExtensionLhctelegram::getTelegramTopicContextForChat($mockTchat);
expectTelegramContract($ctx === ['bot_id' => 2, 'group_chat_id' => '-100999'], 'topic context extraction must match');
$ctxOp = \LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::getTelegramTopicContextForChat($mockTchat);
expectTelegramContract($ctxOp === ['bot_id' => 2, 'group_chat_id' => '-100999'], 'operator topic context extraction must match');


// formatTelegramMessageText quote contract tests
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::formatTelegramMessageText('[quote=287986]цитата[/quote]ответ') === '<blockquote>цитата</blockquote>ответ', 'formatTelegramMessageText must format numeric BBCode quote as blockquote');
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::formatTelegramMessageText('[quote="287986"]цитата[/quote]ответ') === '<blockquote>цитата</blockquote>ответ', 'formatTelegramMessageText must format quoted numeric BBCode quote as blockquote');
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::formatTelegramMessageText('[quote]цитата[/quote]ответ') === '<blockquote>цитата</blockquote>ответ', 'formatTelegramMessageText must format plain BBCode quote as blockquote');

// Raw chat text is escaped for Telegram HTML before links and quotes are added
$op = '\\LiveHelperChatExtension\\lhctelegram\\providers\\TelegramLiveHelperChatOperator';
expectTelegramContract($op::formatTelegramMessageText('a < b & c > d') === 'a &lt; b &amp; c &gt; d', 'formatTelegramMessageText must escape <, > and &');
expectTelegramContract($op::formatTelegramMessageText('[quote]<b>x</b>[/quote]y') === '<blockquote>&lt;b&gt;x&lt;/b&gt;</blockquote>y', 'visitor HTML inside a quote must stay text');
$mockVisitorMsg = (object)['name_support' => '', 'msg' => 'x'];
$mockBotMsg = (object)['name_support' => 'Bot <1>', 'msg' => 'x'];
$mockChatNick = (object)['nick' => 'Ivan <&>'];
expectTelegramContract($op::getTopicSenderPrefix($mockVisitorMsg, $mockChatNick) === '👤 [Ivan &lt;&amp;&gt;]:', 'visitor nick must be escaped in the topic prefix');
expectTelegramContract($op::formatTopicLine($mockBotMsg, $mockChatNick, 'ok') === '🤖 [Bot &lt;1&gt;]: <i>ok</i>', 'bot answer line keeps the italic format');
expectTelegramContract($op::formatTopicLine($mockVisitorMsg, $mockChatNick, 'hi') === '👤 [Ivan &lt;&amp;&gt;]: hi', 'visitor line has the nick prefix');
$notice = (object)['name_support' => 'Bot', 'user_id' => -2, 'msg' => "⚠️ **MAX не подтвердил доставку сообщения.**\nОшибка DNS.",
    'meta_msg_array' => ['content' => ['attr_options' => ['ignore_rest_api' => true]]]];
expectTelegramContract($op::getTopicSenderPrefix($notice, $mockChatNick) === '📭 [Доставка LHC]:', 'Transport warning labelled as assistant reply');
$notice->meta_msg_array = [];
expectTelegramContract($op::getTopicSenderPrefix($notice, $mockChatNick) === '🤖 [Bot]:', 'Text alone cannot identify a transport warning');
$opCode = file_get_contents(__DIR__ . '/../providers/TelegramLiveHelperChatOperator.php');
expectTelegramContract(substr_count($opCode, 'self::forwardMessageToTopic(') === 1, 'visitor and callback events share ordered delivery');
expectTelegramContract(strpos($opCode, 'exclude_bot_chats') === false, 'no reference to the non-existent exclude_bot_chats option');

// getTopicReplyId contract tests
$mockMsgDirect = new \erLhcoreClassModelmsg();
$mockMsgDirect->meta_msg_array = ['content' => ['reply_to' => ['telegram_message_id' => 9988]]];
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::getTopicReplyId($mockMsgDirect, 1) === 9988, 'getTopicReplyId must return telegram_message_id');

$mockMsgTopic = new \erLhcoreClassModelmsg();
$mockMsgTopic->meta_msg_array = ['content' => ['reply_to' => ['tg_topic_msg_id' => 7755]]];
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::getTopicReplyId($mockMsgTopic, 1) === 7755, 'getTopicReplyId must return tg_topic_msg_id');

$mockMsgNonReply = new \erLhcoreClassModelmsg();
$mockMsgNonReply->meta_msg_array = ['tg_topic_msg_id' => 6644];
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::getTopicReplyId($mockMsgNonReply, 1) === null, 'getTopicReplyId must not return own tg_topic_msg_id when not replying');


// formatTelegramFileSize contract tests
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::formatTelegramFileSize(500) === '500 Б', 'formatTelegramFileSize bytes');
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::formatTelegramFileSize(2048) === '2 КБ' || \LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::formatTelegramFileSize(2048) === '2.0 КБ', 'formatTelegramFileSize KB');
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::formatTelegramFileSize(112855947) === '107.6 МБ', 'formatTelegramFileSize MB');
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::formatTelegramFileSize(2147483648) === '2.0 ГБ' || \LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::formatTelegramFileSize(2147483648) === '2 ГБ', 'formatTelegramFileSize GB');

// getTelegramFileIcon contract tests
$mockVideo = (object)['extension' => 'mp4', 'type' => 'video/mp4'];
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::getTelegramFileIcon($mockVideo) === '🎥', 'getTelegramFileIcon video');
$mockImage = (object)['extension' => 'png', 'type' => 'image/png'];
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::getTelegramFileIcon($mockImage) === '🖼', 'getTelegramFileIcon image');
$mockZip = (object)['extension' => 'zip', 'type' => 'application/zip'];
expectTelegramContract(\LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::getTelegramFileIcon($mockZip) === '📦', 'getTelegramFileIcon zip');

// formatFailedTelegramFiles contract tests
$mockFailFile = (object)[
    'id' => 9002,
    'security_hash' => 'c04ccba0dcf25a797b1382fb219f6b72',
    'hash' => 'dummy',
    'chat_id' => 24869,
    'name' => 'testvideo',
    'upload_name' => 'myvideo.mp4',
    'extension' => 'mp4',
    'size' => 112855947,
    'type' => 'video/mp4',
    'file_path_server' => '/tmp/dummy'
];
$failedResult = \LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::formatFailedTelegramFiles(
    ['[file=9002_c04ccba0dcf25a797b1382fb219f6b72]'],
    [['embed' => '[file=9002_c04ccba0dcf25a797b1382fb219f6b72]', 'file' => $mockFailFile]]
);
expectTelegramContract(strpos($failedResult, '[file=') === false, 'formatFailedTelegramFiles must not output raw BBCode');
expectTelegramContract(strpos($failedResult, 'myvideo.mp4') !== false, 'formatFailedTelegramFiles must include filename');
expectTelegramContract(strpos($failedResult, '107.6 МБ') !== false, 'formatFailedTelegramFiles must include formatted size');
expectTelegramContract(strpos($failedResult, 'href=') !== false, 'formatFailedTelegramFiles must include clickable link');

// Oversized file dispatch via sendTelegramChatFile
$oversizedFixture = tempnam(sys_get_temp_dir(), 'tg_oversized_');
// Create a sparse file or mock oversized
$mockOversizedFile = (object)[
    'id' => 9002,
    'security_hash' => 'c04ccba0dcf25a797b1382fb219f6b72',
    'hash' => 'dummy',
    'chat_id' => 24869,
    'name' => '98124cdf4fb0498b8b04f517c12ba2a5',
    'upload_name' => '',
    'extension' => 'mp4',
    'size' => 112855947,
    'type' => 'video/mp4',
    'file_path_server' => $oversizedFixture
];
file_put_contents($oversizedFixture, 'test');
// Truncate to 55 MB to test > 50MB
$fp = fopen($oversizedFixture, 'r+');
ftruncate($fp, 55000000);
fclose($fp);

$mockTchatBot = (object)[
    'bot' => (object)['group_chat_id' => -1001946886605],
    'tchat_id' => 182943
];
$sentRequests = [];
$mockHandler = function ($request, $options) use (&$sentRequests) {
    $sentRequests[] = [
        'uri' => (string)$request->getUri(),
        'body' => $request->getBody()->getContents()
    ];
    return \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(200, [], '{"ok":true,"result":{"message_id":999,"date":1,"chat":{"id":-100}}}'));
};
\Longman\TelegramBot\Request::setClient(new \GuzzleHttp\Client(['handler' => $mockHandler]));

$resOversized = \LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::sendTelegramChatFile(
    $mockTchatBot,
    ['file' => $mockOversizedFile],
    '👤 [Вадим]:'
);
expectTelegramContract($resOversized === 999, 'sendTelegramChatFile for oversized file must succeed via link message');
expectTelegramContract(count($sentRequests) === 1, 'oversized file must make exactly one sendMessage request');
expectTelegramContract(strpos($sentRequests[0]['uri'], 'sendMessage') !== false, 'oversized file must use sendMessage action, not sendVideo/sendDocument');
expectTelegramContract(strpos($sentRequests[0]['body'], '50') !== false, 'oversized file must mention 50 MB limit');
$decodedBody = urldecode($sentRequests[0]['body']);
expectTelegramContract(strpos($decodedBody, '98124cdf4fb0498b8b04f517c12ba2a5.mp4') !== false, 'oversized file must include safe filename');
expectTelegramContract(strpos($decodedBody, '9002//') === false, 'oversized file URL must not contain double slash /9002//');
expectTelegramContract(strpos($decodedBody, '9002/c04ccba0dcf25a797b1382fb219f6b72') !== false, 'oversized file URL must contain security_hash');

unlink($oversizedFixture);

// Test magic property object mimicking erLhcoreClassModelChatFile (__get without __isset)
class MockChatFileMagic {
    public $id = 9002;
    public $chat_id = 24869;
    public $name = '98124cdf4fb0498b8b04f517c12ba2a5';
    public $upload_name = '';
    public $extension = 'mp4';
    public $size = 112855947;
    public $type = 'video/mp4';
    public function __get($var) {
        if ($var === 'security_hash') {
            return 'c04ccba0dcf25a797b1382fb219f6b72';
        }
        return null;
    }
}
$mockMagicFile = new MockChatFileMagic();
$magicUrl = \LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::getTelegramChatFileUrl($mockMagicFile);
expectTelegramContract(strpos($magicUrl, '9002//') === false, 'getTelegramChatFileUrl with magic getter must not have double slash');
expectTelegramContract(strpos($magicUrl, '9002/c04ccba0dcf25a797b1382fb219f6b72') !== false, 'getTelegramChatFileUrl with magic getter must contain security_hash');

// Test sticker dispatch via sendTelegramChatFile (.tgs)
$stickerTgsFixture = tempnam(sys_get_temp_dir(), 'tg_sticker_tgs_');
file_put_contents($stickerTgsFixture, 'tgs_content');
$mockTgsFile = (object)[
    'id' => 9027,
    'security_hash' => 'hash_tgs',
    'hash' => 'dummy',
    'chat_id' => 24922,
    'name' => '1900d00ca3aff38ff7bdf113d936b268',
    'upload_name' => 'file_2633.tgs',
    'extension' => 'tgs',
    'size' => 30205,
    'type' => 'application/gzip',
    'file_path_server' => $stickerTgsFixture
];

$sentRequests = [];
$mockHandler = function ($request, $options) use (&$sentRequests) {
    $sentRequests[] = [
        'uri' => (string)$request->getUri(),
        'body' => $request->getBody()->getContents()
    ];
    return \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(200, [], '{"ok":true,"result":{"message_id":1001,"date":1,"chat":{"id":-100},"sticker":{"is_animated":true}}}'));
};
\Longman\TelegramBot\Request::setClient(new \GuzzleHttp\Client(['handler' => $mockHandler]));

$resTgs = \LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::sendTelegramChatFile(
    $mockTchatBot,
    ['file' => $mockTgsFile],
    'Sticker Flame'
);
expectTelegramContract($resTgs === 1001, 'sendTelegramChatFile for .tgs sticker must succeed with message ID');
expectTelegramContract(count($sentRequests) === 1, '.tgs sticker must make exactly one request');
expectTelegramContract(strpos($sentRequests[0]['uri'], 'sendSticker') !== false, '.tgs sticker must call sendSticker');
expectTelegramContract(strpos($sentRequests[0]['body'], 'name="sticker"') !== false, '.tgs sticker must upload field sticker');
expectTelegramContract(strpos($sentRequests[0]['body'], 'name="caption"') === false, '.tgs sticker must not include caption in sendSticker payload');
unlink($stickerTgsFixture);

// Test video sticker (.webm)
$stickerWebmFixture = tempnam(sys_get_temp_dir(), 'tg_sticker_webm_');
file_put_contents($stickerWebmFixture, 'webm_content');
$mockWebmFile = (object)[
    'id' => 9028,
    'security_hash' => 'hash_webm',
    'hash' => 'dummy',
    'chat_id' => 24922,
    'name' => '26d5bb25dc0f66dc5ab62119d17cbdd8',
    'upload_name' => 'file_2634.webm',
    'extension' => 'webm',
    'size' => 90668,
    'type' => 'video/webm',
    'file_path_server' => $stickerWebmFixture
];

$sentRequests = [];
$resWebm = \LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator::sendTelegramChatFile(
    $mockTchatBot,
    ['file' => $mockWebmFile],
    'Sticker Gachi'
);
expectTelegramContract($resWebm === 1001, 'sendTelegramChatFile for .webm sticker must succeed with message ID');
expectTelegramContract(count($sentRequests) === 1, '.webm sticker must make exactly one request');
expectTelegramContract(strpos($sentRequests[0]['uri'], 'sendSticker') !== false, '.webm sticker must call sendSticker');
expectTelegramContract(strpos($sentRequests[0]['body'], 'name="sticker"') !== false, '.webm sticker must upload field sticker');
expectTelegramContract(strpos($sentRequests[0]['body'], 'name="caption"') === false, '.webm sticker must not include caption in sendSticker payload');
unlink($stickerWebmFixture);


$gmCode = file_get_contents(__DIR__ . '/../classes/Commands/GenericmessageCommand.php');
expectTelegramContract(strpos($gmCode, 'thumb_file_id') !== false, 'GenericmessageCommand must pass thumb_file_id');
expectTelegramContract(strpos($gmCode, "'_thumb.'") !== false, 'GenericmessageCommand must store companion thumbnail');

fwrite(STDOUT, "Telegram reply contract tests: OK\n");
