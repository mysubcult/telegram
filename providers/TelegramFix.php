<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/**
 * Operator corrections of the AI assistant from Telegram topics.
 *
 * "/fix what is wrong" in a chat topic (as a reply to the wrong message, or plain) or any text in the digest topic
 * (while no pack is open) stores a note for the evening digest in lhc_telegram_fix (status note): no AI runs now.
 * A text reply to the note adds to it; "✖️ Убрать" (fxu) drops it. The service (/root/smartdiag-fix/fixbot.py, runs
 * as root because it holds the AI keys and the git access) turns the notes into taken items of the digest pack when
 * the review runs (status merged), so they are built and applied together with the review's items.
 * Older proposals made right away (before 29.10.2026) keep their flow: "/fix ..." or plain text as a reply to a proposal
 * asks for a revised proposal by the same AI (the text never goes to the visitor); the "✏️ Дополнить" button only explains
 * this; ✅ / ✖️ only change the status, the service applies an approved edit and reports the result in the same message.
 * "/fix" without text in the digest topic, or the button under the digest, lists the proposals waiting for a decision.
 * Statuses: note → merged | dismissed; new → working → proposed → approved → applying → [deploying →] applied | failed;
 * proposed → rejected; new/working/proposed → revised (a child request).
 * target_text keeps the replied topic message and the operator's quote: suggestions are not chat messages.
 * The digest topic is a control panel, not a log: operators' messages there are deleted once taken, a dismissed or rejected
 * fix disappears at once, results come as short notices with "👌 Понятно" (deletes it), the service clears the rest before
 * the next digest. Topics of chats keep the full history as before.
 * Digest pack (statuses pack*, rows of the digest topic): the review's suggestions are items of one pack (vote → taken | dropped,
 * buttons pkt / pkd / pku), the pack message has "🧩 Собрать" (pkb → pack_build); the service builds all taken items into one set of
 * edits (pack_ready: ✅ pka → pack_apply, 🔙 pkv → pack_back, 🗑 pkx → pack_cancel) and applies it at once; ↩️ pkr → pack_revert.
 * A text reply to an item or to the pack, and any text in the digest topic while a pack is open, becomes a child request with the
 * pack's AI (the service rewrites the item, adds an item of the owner or rebuilds the pack); these parents are never "revised".
 * "/digest" asks for the digest now: the request goes to cache/telegram_digest_request_<bot>.json, the service sends
 * the digest (since the previous one) within a minute.
 * Under the digest the service sends a file for the owner's AI (no AI on the server since 03.11.2026). "✅ Разобрано" under it
 * (dgd) is written to cache/telegram_digest_done_<bot>.json with the file message id: the service closes the notes of that
 * export, and the next export starts from new chats.
 */
class TelegramFix
{
    const CALLBACK_APPLY = 'fxa';
    const CALLBACK_REJECT = 'fxr';
    const CALLBACK_LIST = 'fxl';
    const CALLBACK_EDIT = 'fxe';
    const CALLBACK_EXPORT_DONE = 'dgd'; // "✅ Разобрано" under the export file for the owner's AI
    // Buttons of removed features, still under old messages: "🛠 Сделать правку" / "✖️ Не нужно" of digest suggestions
    // (replaced by the pack), the global /fix engine switch, the AI choice under a /fix (/fix is a note since 29.10.2026)
    // and the AI review question under the digest (the export file since 03.11.2026).
    // Kept here so a click gets an answer, not another handler.
    const CALLBACKS_OBSOLETE = array('fxs', 'fxn', 'dgm', 'fxd', 'fxc', 'dge');
    const CALLBACK_NOTE_DROP = 'fxu';    // "✖️ Убрать" under a note for the digest
    const CALLBACK_OK = 'fxk';           // "👌 Понятно" under a result in the digest topic: deletes that message
    // Digest pack: votes under an item, the pack buttons (the service does the work, these only change the status)
    const PACK_ITEM_ACTIONS = array('pkt' => 'taken', 'pkd' => 'dropped', 'pku' => 'vote');
    const PACK_ACTIONS = array(
        'pkb' => array(array('pack'), 'pack_build'),
        'pka' => array(array('pack_ready'), 'pack_apply'),
        'pkv' => array(array('pack_ready'), 'pack_back'),
        'pkx' => array(array('pack', 'pack_ready'), 'pack_cancel'),
        'pkr' => array(array('pack_applied'), 'pack_revert'),
    );
    const PACK_OPEN = array('pack', 'pack_ready');
    const CALLBACKS = array(self::CALLBACK_APPLY, self::CALLBACK_REJECT, self::CALLBACK_LIST, self::CALLBACK_EDIT,
        self::CALLBACK_EXPORT_DONE, self::CALLBACK_NOTE_DROP, self::CALLBACK_OK,
        'pkt', 'pkd', 'pku', 'pkb', 'pka', 'pkv', 'pkx', 'pkr', 'fxs', 'fxn', 'dgm', 'fxd', 'fxc', 'dge');
    const ENGINES = array('deepseek' => '🐋 DeepSeek');
    const EDIT_HINT = 'Ответьте на это сообщение текстом: что добавить или изменить в правке. ИИ переделает её с учётом ваших слов, клиенту ответ не уйдёт.';
    const USAGE = 'Напишите после /fix, что не так, например: «/fix нельзя менять подписку на другую, только новая оплата». Лучше ответом на неверное сообщение. Заметка попадёт в следующую сводку по команде /digest.';

    private const PROMPT = '📝 Заметка к сводке';
    private const NOTES = '/var/lib/smartdiag-notes/';

    public static function fixText($text, $username)
    {
        if (!preg_match('~^/(?:fix|фикс)(?:@([A-Za-z0-9_]+))?(?:\s+|$)(.*)$~isuD', trim((string)$text), $m)) return null;
        return empty($m[1]) || strcasecmp($m[1], $username) === 0 ? trim($m[2]) : null;
    }

    private static function pendingFile($bot, $message)
    {
        return self::NOTES . 'pending/' . (int)$bot->id . '-' . (int)$message->getMessageThreadId() . '-' . (int)$message->getFrom()->getId();
    }

    private static function isPrompt($message, $bot)
    {
        $reply = $message->getReplyToMessage();
        return $reply && $reply->getFrom() && (int)$reply->getFrom()->getId() === (int)$bot->bot_api &&
            str_starts_with((string)$reply->getText(), self::PROMPT);
    }

    private static function askForNote($message, $bot)
    {
        $raw = \erLhcoreClassExtensionLhctelegram::getTelegramRawMessageData($message);
        $reply = \erLhcoreClassExtensionLhctelegram::extractTelegramReplyData($message);
        $target = !empty($reply['is_explicit_reply']) ? ($raw['reply_to_message'] ?? []) : [];
        $draft = ['time' => time(), 'target' => (int)($target['message_id'] ?? 0),
            'text' => mb_substr((string)($target['text'] ?? $target['caption'] ?? ''), 0, 3000),
            'quote' => mb_substr((string)($reply['quote_text'] ?? ''), 0, 1000)];
        $ok = file_put_contents(self::pendingFile($bot, $message), json_encode($draft, JSON_UNESCAPED_UNICODE), LOCK_EX);
        return self::send($bot, [
            'chat_id' => $bot->group_chat_id, 'message_thread_id' => $message->getMessageThreadId(),
            'reply_parameters' => ['message_id' => $message->getMessageId()],
            'text' => self::PROMPT . ($ok ? "\nОтветьте текстом или голосом до 60 секунд. Следующее сообщение в этой теме в течение 10 минут станет заметкой. Для отмены — /cancel." : "\nНапишите /fix и текст в одном сообщении."),
            'reply_markup' => ['force_reply' => true, 'selective' => true, 'input_field_placeholder' => 'Заметка для внутренней сводки'],
        ]);
    }

    private static function recorded($bot, $id)
    {
        $stmt = \ezcDbInstance::get()->prepare('SELECT id FROM lhc_telegram_fix WHERE bot_id=1 AND group_chat_id=? AND request_msg_id=? LIMIT 1');
        $stmt->execute([(string)$bot->group_chat_id, (int)$id]);
        return (bool)$stmt->fetchColumn();
    }

    // Before any support reply, including the mail send path. Returning null
    // alone means the message belongs to the existing LHC routing.
    public static function route($message, $bot)
    {
        $thread = (int)$message->getMessageThreadId();
        if ((int)$bot->id !== 1 || (int)$bot->bot_client !== 1 || $thread <= 0 ||
            (int)$message->getChat()->getId() !== (int)$bot->group_chat_id || !$message->getFrom()) return null;

        $text = trim((string)$message->getText());
        $fix = self::fixText($text, $bot->bot_username);
        $notes = $thread === (int)@file_get_contents(self::NOTES . 'topic');
        $file = self::pendingFile($bot, $message);
        $draft = is_file($file) ? json_decode((string)file_get_contents($file), true) : [];
        if (($draft['time'] ?? 0) < time() - 600) $draft = [];
        $prompt = self::isPrompt($message, $bot);
        if (!$notes && !$draft && !$prompt && $fix === null) {
            // A retry of a plain note can arrive after the draft was consumed.
            return self::recorded($bot, $message->getMessageId()) ? \Longman\TelegramBot\Request::emptyResponse() : null;
        }
        $cancel = preg_match('~^/cancel(?:@' . preg_quote($bot->bot_username, '~') . ')?$~iD', $text);
        if (!$cancel && $fix === null && str_starts_with($text, '/') && !$prompt) {
            return $notes && !preg_match('~^/digest(?:@\w+)?$~iuD', $text) ? \Longman\TelegramBot\Request::emptyResponse() : null;
        }
        $operator = \erLhcoreClassModelTelegramOperator::findOne(['filter' => [
            'bot_id' => 1, 'confirmed' => 1, 'tuser_id' => $message->getFrom()->getId()]]);
        if (!($operator instanceof \erLhcoreClassModelTelegramOperator)) return \Longman\TelegramBot\Request::emptyResponse();
        $dest = ['chat_id' => $bot->group_chat_id, 'message_thread_id' => $thread];
        if ($cancel) {
            @unlink($file);
            return self::send($bot, $dest + ['text' => 'Ввод заметки отменён.']);
        }
        if ($fix === '' && $thread !== self::digestTopicId($bot)) return self::askForNote($message, $bot);
        $voice = $message->getVoice();
        $id = (int)$message->getMessageId();
        $scope = 'sd_fix_1_' . $thread;
        if (!TelegramLiveHelperChatOperator::acquireTelegramMessageLock($id, $scope, 1)) return \Longman\TelegramBot\Request::emptyResponse();
        try {
            if (self::recorded($bot, $id)) return \Longman\TelegramBot\Request::emptyResponse();
            if ($voice) {
                $text = self::voiceNote($voice, $bot);
                if ($text === '') return self::send($bot, $dest + ['text' => 'Голос не распознан. Запишите до 60 секунд или отправьте текст через /fix.']);
                $text = '🎙 ' . $text;
            } elseif ($text === '') {
                return \Longman\TelegramBot\Request::emptyResponse();
            }
            $result = self::handleRequest($message, $bot, $fix ?? $text, $fix === null ? $draft : []);
            if ($draft) @unlink($file);
            return $result;
        } finally {
            TelegramLiveHelperChatOperator::releaseTelegramMessageLock($id, $scope);
        }
    }

    private static function voiceNote($voice, $bot)
    {
        if ((int)$voice->getDuration() > 60 || (int)$voice->getFileSize() > 2000000) return '';
        try {
            $info = \Longman\TelegramBot\Request::getFile(['file_id' => $voice->getFileId()]);
            if (!$info->isOk()) return '';
            $path = (string)$info->getResult()->getFilePath();
            if (!preg_match('~^voice/[a-zA-Z0-9_-]+\.(?:oga|ogg|opus)$~D', $path)) return '';
            $client = new \GuzzleHttp\Client(['timeout' => 6, 'connect_timeout' => 2, 'allow_redirects' => false, 'proxy' => '']);
            $response = $client->get('https://api.telegram.org/file/bot' . $bot->bot_api . '/' . $path, ['stream' => true]);
            if ($response->getStatusCode() !== 200) return '';
            $bytes = \GuzzleHttp\Psr7\Utils::copyToString($response->getBody(), 2000001);
            return self::decodeVoice($bytes);
        } catch (\Throwable $e) {
            return '';
        }
    }

    public static function decodeVoice(string $bytes): string
    {
        if (!str_starts_with($bytes, 'OggS') || strlen($bytes) > 2000000) return '';
        $proc = proc_open(['/usr/bin/timeout', '-k', '1', '22', '/usr/bin/prlimit', '--stack=1048576:1048576',
            '/usr/bin/python3', '-I', '-B', '/opt/smartdiag-notes/transcribe.py'],
            [['pipe','r'], ['pipe','w'], ['file','/dev/null','a']], $pipes);
        if (!is_resource($proc)) return '';
        fwrite($pipes[0], $bytes);
        fclose($pipes[0]);
        $result = trim(stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        return proc_close($proc) === 0 ? $result : '';
    }

    public static function getSession()
    {
        return \erLhcoreClassExtensionLhctelegram::getSession();
    }

    // "/digest": the service (fixbot.py) sees the request within a minute and sends the digest since the previous one
    public static function requestDigest($message, $bot)
    {
        $operator = \erLhcoreClassModelTelegramOperator::findOne(array('filter' => array('bot_id' => $bot->id, 'confirmed' => 1, 'tuser_id' => $message->getFrom()->getId())));
        if (!($operator instanceof \erLhcoreClassModelTelegramOperator)) {
            return \Longman\TelegramBot\Request::emptyResponse();
        }

        $file = 'cache/telegram_digest_request_' . (int)$bot->id . '.json';
        $data = array('ts' => time(), 'operator' => (string)$operator->user->name_support);
        $ok = file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX) !== false;
        $digestTopicId = self::digestTopicId($bot);

        self::dropInDigest($message, $bot);
        $ack = self::send($bot, array(
            'chat_id' => $message->getChat()->getId(),
            'message_thread_id' => (int)$message->getMessageThreadId(),
            'text' => $ok
                ? '📊 Сводка с прошлой будет в течение минуты' . ($digestTopicId > 0 && (int)$message->getMessageThreadId() !== $digestTopicId ? ' — в теме «Сводка»' : '') . ', под ней — файл для ИИ.'
                : 'Не удалось запросить сводку.',
        ));
        // The service deletes this notice together with the previous digest
        if ($ok && $ack->isOk()) {
            $data['ack_msg_id'] = (int)$ack->getResult()->getMessageId();
            file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
        }
        return $ack;
    }

    private static function deleteMessage($bot, $chatId, $msgId)
    {
        if ((int)$msgId > 0) {
            new \Longman\TelegramBot\Telegram($bot->bot_api, $bot->bot_username);
            $response = \Longman\TelegramBot\Request::deleteMessage(array('chat_id' => $chatId, 'message_id' => (int)$msgId));
            if (!$response->isOk()) { // older than 48 h: bots cannot delete it, at least no buttons
                self::clearButtons($bot, $chatId, (int)$msgId);
            }
        }
    }

    // An operator's message in the digest topic is a command to the bot: once taken it is not needed there
    private static function dropInDigest($message, $bot)
    {
        $threadId = (int)$message->getMessageThreadId();
        if ($threadId > 0 && $threadId === self::digestTopicId($bot)) {
            self::deleteMessage($bot, $message->getChat()->getId(), $message->getMessageId());
        }
    }

    // Every message of a fix: the proposal, its copies from the pending list, the full-text file and screenshot previews
    private static function deleteFixMessages($bot, $row)
    {
        $proposal = json_decode((string)($row['proposal'] ?? ''), true);
        $ids = array_merge(array((int)$row['status_msg_id']), array_map('intval', array_filter(explode(',', (string)($row['extra_msg_ids'] ?? '')))),
            array_map('intval', is_array($proposal) && isset($proposal['_attach']) && is_array($proposal['_attach']) ? $proposal['_attach'] : array()));
        foreach (array_unique($ids) as $msgId) {
            self::deleteMessage($bot, $row['group_chat_id'], $msgId);
        }
    }

    public static function digestTopicId($bot)
    {
        $file = 'cache/telegram_digest_topic_' . (int)$bot->id . '.json';
        if (!is_file($file)) {
            return 0;
        }
        $data = json_decode((string)file_get_contents($file), true);
        return (int)($data['thread_id'] ?? 0);
    }

    private static function send($bot, $data)
    {
        new \Longman\TelegramBot\Telegram($bot->bot_api, $bot->bot_username);
        return \Longman\TelegramBot\Request::sendMessage($data + array('link_preview_options' => array('is_disabled' => true)));
    }

    // A reply in a topic to one of the fix messages (proposal, result) — a correction of that fix, not a message to the visitor
    public static function isReplyToFix($message, $bot)
    {
        $replyData = \erLhcoreClassExtensionLhctelegram::extractTelegramReplyData($message);
        if (empty($replyData['is_explicit_reply'])) {
            return false;
        }
        return self::findByStatusMessage($bot, (int)$replyData['reply_message_id']) !== null;
    }

    private static function findByStatusMessage($bot, $topicMsgId)
    {
        if ($topicMsgId <= 0) {
            return null;
        }
        $db = \ezcDbInstance::get();
        $stmt = $db->prepare('SELECT * FROM lhc_telegram_fix WHERE bot_id = :bot_id AND (status_msg_id = :msg_id OR FIND_IN_SET(:msg_id_set, extra_msg_ids) > 0) ORDER BY id DESC LIMIT 1');
        $stmt->bindValue(':msg_id_set', (string)(int)$topicMsgId, \PDO::PARAM_STR);
        $stmt->bindValue(':bot_id', (int)$bot->id, \PDO::PARAM_INT);
        $stmt->bindValue(':msg_id', (int)$topicMsgId, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * "/fix ..." in a topic or text in the digest topic. Returns the ServerResponse of the reply.
     */
    public static function handleRequest($message, $bot, $comment, $draft = [])
    {
        $groupChatId = $message->getChat()->getId();
        $threadId = (int)$message->getMessageThreadId();
        if ((int)$bot->id === 1 && (int)$bot->group_chat_id !== (int)$groupChatId) return \Longman\TelegramBot\Request::emptyResponse();
        $comment = trim((string)$comment);

        $operator = \erLhcoreClassModelTelegramOperator::findOne(array('filter' => array('bot_id' => $bot->id, 'confirmed' => 1, 'tuser_id' => $message->getFrom()->getId())));
        if (!($operator instanceof \erLhcoreClassModelTelegramOperator)) {
            return \Longman\TelegramBot\Request::emptyResponse();
        }

        if ($comment === '' && $threadId > 0 && $threadId === self::digestTopicId($bot)) {
            self::dropInDigest($message, $bot);
            return self::listPending($bot, $groupChatId, $threadId);
        }

        if ($comment === '') {
            return self::send($bot, array('chat_id' => $groupChatId, 'message_thread_id' => $threadId, 'reply_parameters' => array('message_id' => $message->getMessageId()), 'text' => self::USAGE));
        }

        $replyData = \erLhcoreClassExtensionLhctelegram::extractTelegramReplyData($message);
        $replyTopicMsgId = !empty($replyData['is_explicit_reply']) ? (int)$replyData['reply_message_id'] : 0;

        if ($draft) $replyTopicMsgId = (int)$draft['target'];

        // A reply to a proposal asks to rework it
        $parent = self::findByStatusMessage($bot, $replyTopicMsgId);
        // A reply arriving after a manual note was closed belongs to the new
        // digest. It must not turn into a legacy AI proposal.
        $closedNote = (int)$bot->id === 1 && self::isClosedManualNote($parent);
        if ($closedNote) {
            $parent = null;
        }
        // Text in the digest topic while a pack is open goes to the pack (a new item of the owner, or a remark on the built pack)
        if (!$closedNote && $parent === null && $threadId > 0 && $threadId === self::digestTopicId($bot)) {
            $parent = self::openPack($bot, $threadId);
        }
        $packParent = $parent !== null && (in_array($parent['status'], array('vote', 'taken', 'dropped'), true) || strpos((string)$parent['status'], 'pack') === 0);

        // A reply to a note adds to that note: still nothing runs until the digest
        if ($parent !== null && $parent['status'] === 'note') {
            return self::addToNote($message, $bot, $parent, $comment, $operator);
        }

        // The replied message as the operator saw it: a suggestion or a service message is not in the chat history
        $raw = \erLhcoreClassExtensionLhctelegram::getTelegramRawMessageData($message);
        $replied = $replyTopicMsgId > 0 && $parent === null && isset($raw['reply_to_message']) && is_array($raw['reply_to_message']) ? $raw['reply_to_message'] : array();
        $targetText = array_filter(array(
            'text' => mb_substr((string)($replied['text'] ?? $replied['caption'] ?? ''), 0, 3000),
            'quote' => $parent === null ? mb_substr((string)($replyData['quote_text'] ?? ''), 0, 1000) : '',
        ), 'strlen');

        if ($draft) $targetText = array_filter(['text' => $draft['text'], 'quote' => $draft['quote']], 'strlen');
        elseif ((int)$bot->id === 1 && self::isPrompt($message, $bot)) $targetText = [];

        $chatId = 0;
        $filter = ['bot_id' => $bot->id, 'tchat_id' => $threadId];
        $mail = (int)$bot->id === 1 ? \erLhcoreClassModelTelegramChat::findOne(['filter' => $filter + ['type' => 2]]) : null;
        if ($mail instanceof \erLhcoreClassModelTelegramChat) {
            $targetText['mail_conversation_id'] = (int)$mail->chat_id;
            foreach (['text', 'quote'] as $key) {
                if (isset($targetText[$key])) {
                    $targetText[$key] = preg_replace(['~https?://\S+~iu', '~[^\s<>]+@[^\s<>]+~u'], ['[ссылка]', '[почта]'], $targetText[$key]);
                }
            }
        } elseif ((int)$bot->id === 1 && $threadId === (int)@file_get_contents(self::NOTES . 'topic')) {
            $targetText['source'] = 'notes';
        } else {
            $tchat = \erLhcoreClassModelTelegramChat::findOne(['filter' => $filter + ['type' => 1]]);
            if ($tchat instanceof \erLhcoreClassModelTelegramChat) $chatId = (int)$tchat->chat_id;
        }
        if ($parent !== null) {
            $chatId = (int)$parent['chat_id'];
        }

        $targetMsgId = 0;
        if ($chatId > 0 && $replyTopicMsgId > 0 && $parent === null) {
            $topicNamespace = \erLhcoreClassExtensionLhctelegram::getTelegramTopicNamespace($bot->id, $bot->group_chat_id);
            $target = TelegramSuggest::findMessageByTopicId($chatId, $replyTopicMsgId, $topicNamespace);
            $targetMsgId = $target instanceof \erLhcoreClassModelmsg ? (int)$target->id : 0;
        }

        $db = \ezcDbInstance::get();
        $stmt = $db->prepare('INSERT INTO lhc_telegram_fix (status, engine, bot_id, group_chat_id, thread_id, chat_id, target_msg_id, target_text, request_msg_id, status_msg_id, parent_id, operator_user_id, operator_name, comment, proposal, result, ctime, utime, display_no) VALUES (:status, :engine, :bot_id, :group_chat_id, :thread_id, :chat_id, :target_msg_id, :target_text, :request_msg_id, :status_msg_id, :parent_id, :operator_user_id, :operator_name, :comment, \'\', \'\', :ctime, :utime, :display_no)');
        // A new request is a note for the digest; a revision of an older proposal is made by the AI of its parent
        $engine = $parent !== null ? ((string)$parent['engine'] !== '' ? (string)$parent['engine'] : 'deepseek') : '';
        $stmt->bindValue(':status', $parent === null ? 'note' : 'new', \PDO::PARAM_STR);
        $stmt->bindValue(':engine', $engine, \PDO::PARAM_STR);
        $stmt->bindValue(':bot_id', (int)$bot->id, \PDO::PARAM_INT);
        $stmt->bindValue(':group_chat_id', (string)$groupChatId, \PDO::PARAM_STR);
        $stmt->bindValue(':thread_id', $threadId, \PDO::PARAM_INT);
        $stmt->bindValue(':chat_id', $chatId, \PDO::PARAM_INT);
        $stmt->bindValue(':target_msg_id', $targetMsgId, \PDO::PARAM_INT);
        $stmt->bindValue(':target_text', empty($targetText) ? '' : json_encode($targetText, JSON_UNESCAPED_UNICODE), \PDO::PARAM_STR);
        $stmt->bindValue(':request_msg_id', (int)$message->getMessageId(), \PDO::PARAM_INT);
        $stmt->bindValue(':status_msg_id', 0, \PDO::PARAM_INT);
        $stmt->bindValue(':parent_id', $parent !== null ? (int)$parent['id'] : 0, \PDO::PARAM_INT);
        $stmt->bindValue(':operator_user_id', (int)$operator->user_id, \PDO::PARAM_INT);
        $stmt->bindValue(':operator_name', (string)$operator->user->name_support, \PDO::PARAM_STR);
        $stmt->bindValue(':comment', mb_substr($comment, 0, 4000), \PDO::PARAM_STR);
        $numberedNote = $parent === null && self::isSmartDiagNote($db, $bot, $chatId);
        $displayNo = 0;
        if ($numberedNote) {
            $db->beginTransaction();
        }
        try {
            if ($numberedNote) {
                $displayNo = self::allocateNoteNumber($db, (int)$bot->id);
            }
            $stmt->bindValue(':display_no', $displayNo, \PDO::PARAM_INT);
            $now = time();
            $stmt->bindValue(':ctime', $now, \PDO::PARAM_INT);
            $stmt->bindValue(':utime', $now, \PDO::PARAM_INT);
            $stmt->execute();
            $fixId = (int)$db->lastInsertId();
            if ($numberedNote) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($numberedNote) {
                $db->rollBack();
            }
            throw $e;
        }

        $ack = self::send($bot, array_filter(array(
            'chat_id' => $groupChatId,
            'message_thread_id' => $threadId,
            'reply_parameters' => array('message_id' => $message->getMessageId()),
            'parse_mode' => $parent === null ? 'HTML' : null,
            'text' => $parent === null ? self::noteText($displayNo ?: $fixId, $operator->user->name_support, $comment) : ($packParent
                ? ($parent['status'] === 'pack' ? '➕ Добавляю ваш пункт в пакет' : ($parent['status'] === 'pack_ready' ? '🧩 Учитываю замечание, пакет пересоберётся' : '✍️ Учитываю уточнение в пункте')) . ' (' . self::engineName($engine) . ')…'
                : '🛠 Переделываю правку с учётом комментария (' . self::engineName($engine) . ')…'),
            'reply_markup' => $parent === null ? self::noteKeyboard($fixId) : null,
        )));
        if ($ack->isOk()) {
            $update = $db->prepare('UPDATE lhc_telegram_fix SET status_msg_id = :msg_id WHERE id = :id');
            $update->bindValue(':msg_id', (int)$ack->getResult()->getMessageId(), \PDO::PARAM_INT);
            $update->bindValue(':id', $fixId, \PDO::PARAM_INT);
            $update->execute();
            if ($numberedNote) {
                // If the digest closed while Telegram was acknowledging the
                // new note, do not leave a stale active control button.
                $status = $db->prepare('SELECT status FROM lhc_telegram_fix WHERE id=:id');
                $status->execute(array(':id' => $fixId));
                if ($status->fetchColumn() !== 'note') {
                    $msgId = (int)$ack->getResult()->getMessageId();
                    if ($threadId > 0 && $threadId === self::digestTopicId($bot)) {
                        self::deleteMessage($bot, $groupChatId, $msgId);
                    } else {
                        self::clearButtons($bot, $groupChatId, $msgId);
                    }
                }
            }
        }

        // A proposal or a request still in work is replaced by the child (the service drops a late result of the parent)
        if (!$packParent && $parent !== null && in_array($parent['status'], array('choose', 'new', 'working', 'proposed'), true)) {
            self::setStatus((int)$parent['id'], 'revised');
            if ($threadId > 0 && $threadId === self::digestTopicId($bot) && (int)$parent['thread_id'] === $threadId) {
                // The digest topic keeps only what waits for a decision: the replaced fix goes, its revision comes as a new message
                self::deleteFixMessages($bot, $parent);
            } elseif ($parent['status'] === 'proposed') {
                self::clearAllButtons($bot, $parent);
            }
        }

        self::dropInDigest($message, $bot);
        return $ack;
    }

    // Keep partner/OzReply notes outside the SmartDiag digest's numbering.
    private static function isSmartDiagNote($db, $bot, $chatId)
    {
        if ((int)$bot->id !== 1) {
            return false;
        }
        if (!$chatId) {
            return true;
        }
        // Same scope as SMARTDIAG_FIX in smartdiag-fix/digest_ai.py.
        $stmt = $db->prepare('SELECT c.id FROM lh_chat c WHERE c.id = :chat_id AND c.dep_id <> 6 AND c.theme_id NOT IN (15,21,22)
            AND NOT EXISTS (SELECT 1 FROM lhc_telegram_chat partner WHERE partner.chat_id=c.id AND partner.type=1 AND partner.bot_id=3)
            AND NOT EXISTS (SELECT 1 FROM lh_incoming_webhook incoming WHERE incoming.id=c.iwh_id AND incoming.dep_id=6)');
        $stmt->bindValue(':chat_id', $chatId, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }

    // The caller holds a transaction. The digest closer takes this same row lock
    // before closing notes/resetting the sequence. Zero means the first new-style
    // digest has not been closed yet; keep the existing displayed IDs until then.
    private static function allocateNoteNumber($db, $botId)
    {
        $stmt = $db->prepare('INSERT INTO lhc_telegram_fix_note_sequence (bot_id) VALUES (:bot_id) ON DUPLICATE KEY UPDATE bot_id=bot_id');
        $stmt->execute(array(':bot_id' => $botId));
        $stmt = $db->prepare('SELECT next_no FROM lhc_telegram_fix_note_sequence WHERE bot_id=:bot_id FOR UPDATE');
        $stmt->execute(array(':bot_id' => $botId));
        $number = (int)$stmt->fetchColumn();
        if ($number === 0) {
            return 0;
        }

        // Notes that survived the previous cut keep their displayed number.
        $stmt = $db->prepare("SELECT COALESCE(NULLIF(display_no,0),id) FROM lhc_telegram_fix WHERE bot_id=:bot_id AND status='note'");
        $stmt->execute(array(':bot_id' => $botId));
        $occupied = array_fill_keys($stmt->fetchAll(\PDO::FETCH_COLUMN), true);
        while (isset($occupied[$number])) {
            ++$number;
        }
        $stmt = $db->prepare('UPDATE lhc_telegram_fix_note_sequence SET next_no=:next_no WHERE bot_id=:bot_id');
        $stmt->execute(array(':next_no' => $number + 1, ':bot_id' => $botId));
        return $number;
    }

    private static function noteText($displayNo, $operatorName, $comment)
    {
        $e = function ($text) { return htmlspecialchars((string)$text, ENT_NOQUOTES); };
        return '📝 <b>Заметка #' . (int)$displayNo . '</b> для следующей сводки (' . $e($operatorName) . '): «' . $e(self::short($comment, 1500)) . "»\n"
            . '<i>Сейчас ничего не правится: заметка попадёт в файл для ИИ под сводкой. Дополнить — ответьте на это сообщение.</i>';
    }

    private static function noteKeyboard($fixId)
    {
        return new \Longman\TelegramBot\Entities\InlineKeyboard(array(array('text' => '✖️ Убрать', 'callback_data' => self::CALLBACK_NOTE_DROP . '||' . (int)$fixId)));
    }

    private static function isClosedManualNote($row)
    {
        return is_array($row) && (string)$row['engine'] === '' &&
            ($row['status'] === 'dismissed' ||
                ($row['status'] === 'applied' && strpos((string)$row['result'], 'разобрано по выгрузке ') === 0));
    }

    private static function addToNote($message, $bot, $note, $comment, $operator)
    {
        $db = \ezcDbInstance::get();
        $db->beginTransaction();
        try {
            // Read the latest text and status under the same row lock as the
            // digest closer, so simultaneous replies cannot overwrite each other.
            $stmt = $db->prepare('SELECT * FROM lhc_telegram_fix WHERE id=:id AND bot_id=:bot_id FOR UPDATE');
            $stmt->execute(array(':id' => (int)$note['id'], ':bot_id' => (int)$bot->id));
            $current = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($current && $current['status'] === 'note') {
                $note = $current;
                $stmt = $db->prepare("UPDATE lhc_telegram_fix SET comment = :comment, utime = :utime WHERE id = :id AND status = 'note'");
                $text = mb_substr($note['comment'] . "\n" . $comment, 0, 4000);
                $stmt->bindValue(':comment', $text, \PDO::PARAM_STR);
                $stmt->bindValue(':utime', time(), \PDO::PARAM_INT);
                $stmt->bindValue(':id', (int)$note['id'], \PDO::PARAM_INT);
                $stmt->execute();
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        if (!$current || $current['status'] !== 'note') {
            if ((int)$bot->id === 1) {
                // Re-read the parent; a just-closed manual note becomes a
                // new note rather than silently dropping the operator's reply.
                return self::handleRequest($message, $bot, $comment);
            }
            self::dropInDigest($message, $bot);
            return \Longman\TelegramBot\Request::emptyResponse();
        }
        new \Longman\TelegramBot\Telegram($bot->bot_api, $bot->bot_username);
        if ($stmt->rowCount() > 0) {
            \Longman\TelegramBot\Request::editMessageText(array(
                'chat_id' => $note['group_chat_id'],
                'message_id' => (int)$note['status_msg_id'],
                'parse_mode' => 'HTML',
                'text' => self::noteText((int)($note['display_no'] ?? 0) ?: $note['id'], $note['operator_name'], $text),
                'link_preview_options' => array('is_disabled' => true),
                'reply_markup' => self::noteKeyboard($note['id']),
            ));
        }
        self::dropInDigest($message, $bot); // in a chat topic the reply stays: the note above already shows the added text
        return \Longman\TelegramBot\Request::emptyResponse();
    }

    private static function dropNote($callbackQuery, $bot, $fixId)
    {
        $db = \ezcDbInstance::get();
        $stmt = $db->prepare("UPDATE lhc_telegram_fix SET status = 'dismissed', result = 'заметку убрали', utime = :utime WHERE id = :id AND bot_id = :bot_id AND status = 'note'");
        $stmt->bindValue(':utime', time(), \PDO::PARAM_INT);
        $stmt->bindValue(':id', (int)$fixId, \PDO::PARAM_INT);
        $stmt->bindValue(':bot_id', (int)$bot->id, \PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->rowCount() === 0) {
            return 'Заметка уже в пакете или убрана';
        }
        $message = $callbackQuery->getMessage();
        self::deleteMessage($bot, $message->getChat()->getId(), $message->getMessageId());
        return 'Заметка убрана';
    }

    public static function topicLink($groupChatId, $threadId, $msgId)
    {
        return 'https://t.me/c/' . preg_replace('/^-100/', '', (string)$groupChatId) . '/' . (int)$threadId . '/' . (int)$msgId;
    }

    private static function short($text, $limit)
    {
        $text = trim((string)$text);
        return mb_strlen($text) <= $limit ? $text : rtrim(mb_substr($text, 0, $limit - 1)) . '…';
    }

    // The whole proposal as HTML (same layout as the service posts under the /fix request)
    public static function proposalHtml($row)
    {
        $proposal = json_decode((string)$row['proposal'], true);
        // The service stores the message it posted (a diff that fits Telegram's limit)
        if (!empty($proposal['_html'])) {
            return (string)$proposal['_html'];
        }
        $labels = array('prompt' => 'Промпт ассистента', 'suggest_prompt' => 'Промпт подсказок оператору', 'site' => 'Сайт', 'doc' => 'База знаний');
        $where = $labels[$proposal['target'] ?? ''] ?? '';
        if (!empty($proposal['path'])) {
            $where .= ': ' . htmlspecialchars($proposal['path'], ENT_NOQUOTES);
        }
        $e = function ($text) { return htmlspecialchars((string)$text, ENT_NOQUOTES); };

        return '🛠 <b>Правка #' . (int)$row['id'] . '</b>: ' . $e($proposal['summary'] ?? '') . "\n"
            . '📍 ' . $where . "\n"
            . '💬 ' . $e($proposal['why'] ?? '') . "\n"
            . '✍️ ' . $e($row['operator_name']) . ', ' . date('d.m H:i', $row['ctime']) . ((int)$row['chat_id'] > 0 ? ', чат #' . (int)$row['chat_id'] : '') . ': «' . $e(self::short($row['comment'], 300)) . "»\n\n"
            . (!empty($proposal['replace_all']) ? "🔁 Во всех одинаковых местах файла\n" : '')
            . "<b>Было:</b>\n<blockquote expandable>" . $e(self::short($proposal['old'] ?? '', 1300)) . "</blockquote>\n"
            . "<b>Станет:</b>\n<blockquote expandable>" . $e(self::short($proposal['new'] ?? '', 1500)) . "</blockquote>\n"
            . '<i>Дополнить или поправить — ответьте на это сообщение текстом.</i>';
    }

    public static function proposalKeyboard($fixId)
    {
        return new \Longman\TelegramBot\Entities\InlineKeyboard(
            [['text' => '✅ Применить', 'callback_data' => self::CALLBACK_APPLY . '||' . (int)$fixId], ['text' => '✖️ Отклонить', 'callback_data' => self::CALLBACK_REJECT . '||' . (int)$fixId]],
            [['text' => '✏️ Дополнить', 'callback_data' => self::CALLBACK_EDIT . '||' . (int)$fixId]]
        );
    }

    // Every proposal waiting for a decision, in full, with the same buttons; a text reply to it revises it right there.
    // The copies are remembered in extra_msg_ids, so replies and the final result reach them too.
    public static function listPending($bot, $groupChatId, $threadId)
    {
        $db = \ezcDbInstance::get();
        $stmt = $db->prepare("SELECT * FROM lhc_telegram_fix WHERE bot_id = :bot_id AND status = 'proposed' ORDER BY id LIMIT 15");
        $stmt->bindValue(':bot_id', (int)$bot->id, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if (empty($rows)) {
            return self::send($bot, array('chat_id' => $groupChatId, 'message_thread_id' => $threadId, 'text' => '✅ Правок, ждущих решения, нет.', 'reply_markup' => self::okKeyboard()));
        }

        $response = null;
        foreach ($rows as $row) {
            $response = self::send($bot, array(
                'chat_id' => $groupChatId,
                'message_thread_id' => $threadId,
                'disable_notification' => true,
                'parse_mode' => 'HTML',
                'text' => self::proposalHtml($row),
                'reply_markup' => self::proposalKeyboard($row['id']),
            ));

            if ($response->isOk()) {
                $ids = array_filter(explode(',', (string)$row['extra_msg_ids']));
                $ids[] = (int)$response->getResult()->getMessageId();
                $update = $db->prepare('UPDATE lhc_telegram_fix SET extra_msg_ids = :ids WHERE id = :id');
                $update->bindValue(':ids', implode(',', array_slice($ids, -20)), \PDO::PARAM_STR);
                $update->bindValue(':id', (int)$row['id'], \PDO::PARAM_INT);
                $update->execute();
            }
        }

        return $response;
    }

    public static function setStatus($id, $status)
    {
        $db = \ezcDbInstance::get();
        $stmt = $db->prepare('UPDATE lhc_telegram_fix SET status = :status, utime = :utime WHERE id = :id');
        $stmt->bindValue(':status', $status, \PDO::PARAM_STR);
        $stmt->bindValue(':utime', time(), \PDO::PARAM_INT);
        $stmt->bindValue(':id', (int)$id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    // Buttons off on the proposal and on every copy of it in the digest topic, except $exceptMsgId
    private static function clearAllButtons($bot, $row, $exceptMsgId = 0)
    {
        $ids = array_merge(array((int)$row['status_msg_id']), array_map('intval', array_filter(explode(',', (string)($row['extra_msg_ids'] ?? '')))));
        foreach (array_unique($ids) as $msgId) {
            if ($msgId !== (int)$exceptMsgId) {
                self::clearButtons($bot, $row['group_chat_id'], $msgId);
            }
        }
    }

    private static function clearButtons($bot, $groupChatId, $msgId)
    {
        if ($msgId > 0) {
            new \Longman\TelegramBot\Telegram($bot->bot_api, $bot->bot_username);
            \Longman\TelegramBot\Request::editMessageReplyMarkup(array('chat_id' => $groupChatId, 'message_id' => $msgId, 'reply_markup' => new \Longman\TelegramBot\Entities\InlineKeyboard([])));
        }
    }

    /**
     * ✅ / ✖️ under a proposal. Returns the text for answerCallbackQuery.
     */
    public static function handleCallback($callbackQuery, $bot, $action, $fixId)
    {
        if ($action === self::CALLBACK_EDIT) {
            return self::EDIT_HINT;
        }

        if ($action === self::CALLBACK_OK) {
            $message = $callbackQuery->getMessage();
            self::deleteMessage($bot, $message->getChat()->getId(), $message->getMessageId());
            return 'Убрано';
        }

        if ($action === self::CALLBACK_LIST) {
            $message = $callbackQuery->getMessage();
            self::listPending($bot, $message->getChat()->getId(), (int)$message->getMessageThreadId());
            return 'Список правок ниже';
        }

        $operator = \erLhcoreClassModelTelegramOperator::findOne(array('filter' => array('bot_id' => $bot->id, 'confirmed' => 1, 'tuser_id' => $callbackQuery->getFrom()->getId())));
        if (!($operator instanceof \erLhcoreClassModelTelegramOperator)) {
            return 'Оператор не найден';
        }

        if (isset(self::PACK_ITEM_ACTIONS[$action]) || isset(self::PACK_ACTIONS[$action])) {
            return self::handlePack($callbackQuery, $bot, $action, (int)$fixId);
        }

        if (in_array($action, self::CALLBACKS_OBSOLETE, true)) {
            return 'Кнопка устарела';
        }

        if ($action === self::CALLBACK_EXPORT_DONE) {
            return self::exportDone($callbackQuery, $bot, $operator);
        }

        if ($action === self::CALLBACK_NOTE_DROP) {
            return self::dropNote($callbackQuery, $bot, $fixId);
        }

        $db = \ezcDbInstance::get();
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT status FROM lhc_telegram_fix WHERE id = :id AND bot_id = :bot_id FOR UPDATE');
        $stmt->bindValue(':id', (int)$fixId, \PDO::PARAM_INT);
        $stmt->bindValue(':bot_id', (int)$bot->id, \PDO::PARAM_INT);
        $stmt->execute();
        $status = $stmt->fetchColumn();

        if ($status !== 'proposed') {
            $db->commit();
            return $status === false ? 'Правка не найдена' : 'Уже обработано';
        }

        self::setStatus($fixId, $action === self::CALLBACK_APPLY ? 'approved' : 'rejected');
        $db->commit();

        // The other copies of the proposal must not keep their buttons (the service reports the result in all of them)
        $stmt = $db->prepare('SELECT * FROM lhc_telegram_fix WHERE id = :id');
        $stmt->bindValue(':id', (int)$fixId, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $message = $callbackQuery->getMessage();
        $digestTopicId = self::digestTopicId($bot);

        // ✖️ in the digest topic: the fix is gone from it at once (a fix of a chat topic keeps its message there, its copies go)
        if ($action === self::CALLBACK_REJECT && is_array($row) && $digestTopicId > 0) {
            if ((int)$row['thread_id'] === $digestTopicId) {
                self::deleteFixMessages($bot, $row);
                return 'Правка отклонена';
            }
            foreach (array_filter(explode(',', (string)$row['extra_msg_ids'])) as $copyId) {
                self::deleteMessage($bot, $row['group_chat_id'], (int)$copyId);
            }
            if ((int)$message->getMessageThreadId() === $digestTopicId) {
                self::clearButtons($bot, $row['group_chat_id'], (int)$row['status_msg_id']);
                return 'Правка отклонена';
            }
        }

        if (is_array($row)) {
            self::clearAllButtons($bot, $row, (int)$message->getMessageId());
        }

        new \Longman\TelegramBot\Telegram($bot->bot_api, $bot->bot_username);
        \Longman\TelegramBot\Request::editMessageText(array(
            'chat_id' => $message->getChat()->getId(),
            'message_id' => $message->getMessageId(),
            'text' => ($action === self::CALLBACK_APPLY ? '⏳ Применяю (' : '✖️ Отклонено (') . $operator->user->name_support . ")\n\n" . $message->getText(),
            'link_preview_options' => array('is_disabled' => true),
            'reply_markup' => new \Longman\TelegramBot\Entities\InlineKeyboard([]),
        ));

        return $action === self::CALLBACK_APPLY ? 'Применяю правку' : 'Правка отклонена';
    }

    private static function openPack($bot, $threadId)
    {
        $db = \ezcDbInstance::get();
        $stmt = $db->prepare("SELECT * FROM lhc_telegram_fix WHERE bot_id = :bot_id AND thread_id = :thread_id AND status IN ('pack', 'pack_ready') ORDER BY id DESC LIMIT 1");
        $stmt->bindValue(':bot_id', (int)$bot->id, \PDO::PARAM_INT);
        $stmt->bindValue(':thread_id', (int)$threadId, \PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    // Same keyboards as digest_pack.item_buttons in the service
    private static function packItemKeyboard($itemId, $status)
    {
        if ($status === 'taken') {
            return new \Longman\TelegramBot\Entities\InlineKeyboard(array(array('text' => '✅ Взято · передумать', 'callback_data' => 'pku||' . (int)$itemId)));
        }
        if ($status === 'dropped') {
            return new \Longman\TelegramBot\Entities\InlineKeyboard(array(array('text' => '✖️ Не берём · передумать', 'callback_data' => 'pku||' . (int)$itemId)));
        }
        return new \Longman\TelegramBot\Entities\InlineKeyboard(array(
            array('text' => '✅ Взять', 'callback_data' => 'pkt||' . (int)$itemId),
            array('text' => '✖️ Не надо', 'callback_data' => 'pkd||' . (int)$itemId),
        ));
    }

    // Digest pack buttons: a vote under an item (only while the pack is voted on) or a step of the pack; the service does the rest
    private static function handlePack($callbackQuery, $bot, $action, $id)
    {
        $db = \ezcDbInstance::get();
        $message = $callbackQuery->getMessage();

        if (isset(self::PACK_ITEM_ACTIONS[$action])) {
            $stmt = $db->prepare("UPDATE lhc_telegram_fix i JOIN lhc_telegram_fix p ON p.id = i.parent_id AND p.status = 'pack' SET i.status = :status, i.utime = :utime WHERE i.id = :id AND i.bot_id = :bot_id AND i.status IN ('vote', 'taken', 'dropped')");
            $stmt->bindValue(':status', self::PACK_ITEM_ACTIONS[$action], \PDO::PARAM_STR);
            $stmt->bindValue(':utime', time(), \PDO::PARAM_INT);
            $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
            $stmt->bindValue(':bot_id', (int)$bot->id, \PDO::PARAM_INT);
            $stmt->execute();
            if ($stmt->rowCount() === 0) {
                return 'Пакет уже собирается или закрыт — голос не принят';
            }
            new \Longman\TelegramBot\Telegram($bot->bot_api, $bot->bot_username);
            \Longman\TelegramBot\Request::editMessageReplyMarkup(array('chat_id' => $message->getChat()->getId(), 'message_id' => $message->getMessageId(),
                'reply_markup' => self::packItemKeyboard($id, self::PACK_ITEM_ACTIONS[$action])));
            return array('pkt' => 'Взято в пакет', 'pkd' => 'Не берём', 'pku' => 'Можно решить заново')[$action];
        }

        list($from, $to) = self::PACK_ACTIONS[$action];
        if ($action === 'pkb') {
            $stmt = $db->prepare("SELECT COUNT(*) FROM lhc_telegram_fix WHERE parent_id = :id AND status = 'taken'");
            $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
            $stmt->execute();
            if ((int)$stmt->fetchColumn() === 0) {
                return 'Сначала возьмите хотя бы один пункт (✅ под ним)';
            }
        }
        $stmt = $db->prepare('UPDATE lhc_telegram_fix SET status = :to, utime = :utime WHERE id = :id AND bot_id = :bot_id AND status IN (' . implode(',', array_map(function ($s) { return "'" . $s . "'"; }, $from)) . ')');
        $stmt->bindValue(':to', $to, \PDO::PARAM_STR);
        $stmt->bindValue(':utime', time(), \PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
        $stmt->bindValue(':bot_id', (int)$bot->id, \PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->rowCount() === 0) {
            return 'Уже обработано';
        }

        $texts = array(
            'pkb' => '🧩 Собираю пакет правок — начну в течение минуты, пакет придёт сюда же.',
            'pka' => '⏳ Применяю пакет правок…',
            'pkv' => '🔙 Возвращаю пакет на голосование…',
            'pkx' => '🗑 Отменяю пакет…',
            'pkr' => '↩️ Откатываю пакет правок…',
        );
        new \Longman\TelegramBot\Telegram($bot->bot_api, $bot->bot_username);
        \Longman\TelegramBot\Request::editMessageText(array(
            'chat_id' => $message->getChat()->getId(),
            'message_id' => $message->getMessageId(),
            'text' => $texts[$action] . "\n\n" . $message->getText(),
            'link_preview_options' => array('is_disabled' => true),
            'reply_markup' => new \Longman\TelegramBot\Entities\InlineKeyboard([]),
        ));
        return array('pkb' => 'Собираю пакет', 'pka' => 'Применяю пакет', 'pkv' => 'Снова голосование', 'pkx' => 'Пакет отменён', 'pkr' => 'Откатываю пакет')[$action];
    }

    private static function okKeyboard()
    {
        return new \Longman\TelegramBot\Entities\InlineKeyboard(array(array('text' => '👌 Понятно', 'callback_data' => self::CALLBACK_OK . '||0')));
    }

    // The AI of the old digest pack (replies to its items)
    private static function engineName($engine)
    {
        return self::ENGINES[$engine] ?? self::ENGINES['deepseek'];
    }

    // The service (root) closes the notes of the export: it sees the file within a minute
    private static function exportDone($callbackQuery, $bot, $operator)
    {
        $message = $callbackQuery->getMessage();
        $data = array('msg_id' => (int)$message->getMessageId(), 'ts' => time(), 'operator' => (string)$operator->user->name_support);
        if (file_put_contents('cache/telegram_digest_done_' . (int)$bot->id . '.json', json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
            return 'Не удалось отметить';
        }

        new \Longman\TelegramBot\Telegram($bot->bot_api, $bot->bot_username);
        \Longman\TelegramBot\Request::editMessageReplyMarkup(array(
            'chat_id' => $message->getChat()->getId(),
            'message_id' => $message->getMessageId(),
            'reply_markup' => new \Longman\TelegramBot\Entities\InlineKeyboard([]),
        ));

        return 'Отмечено: заметки закроются в течение минуты';
    }
}
