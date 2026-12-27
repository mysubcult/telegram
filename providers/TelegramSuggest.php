<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/**
 * Reply suggestions for operators working from Telegram topics.
 *
 * "!?" typed in the topic (any mode): as a Telegram reply to a visitor message -> suggestion for that message,
 * otherwise for the latest visitor message. History sent to the REST API ends at that message.
 * mode 'command' (default): only "!?".
 * mode 'button': every visitor message in the topic gets a "💡 Ответ" button; pressing it queues a resque job
 * that asks the configured REST API (bot prompt lives in LHC) for a draft reply to that message.
 * mode 'auto': the job is queued by itself after each visitor message in a chat an operator already handles,
 * waits 'delay' seconds and gives up if anyone wrote meanwhile or the model answers SKIP.
 * The draft is posted into the chat topic with "Send" / "Dismiss" buttons. All buttons are handled in CallbackqueryCommand.
 * "!?" also works in pending and bot chats: "Send" then accepts the chat for the operator who pressed it.
 *
 * settings/settings.ini.php:
 *  'suggest' => array('enabled' => true, 'mode' => 'command', 'rest_api_id' => 105, 'dep_ids' => array(4), 'delay' => 4)
 */
#[\AllowDynamicProperties]
class TelegramSuggest
{
    const QUEUE = 'lhc_telegram_suggest';
    const HEADER = '💡 Подсказка:';
    const CALLBACK_SEND = 'sgs';
    const CALLBACK_DISMISS = 'sgx';
    const CALLBACK_GENERATE = 'sgg';
    const CALLBACK_EDIT = 'sge';
    const COMMAND = '!?';
    const NO_SUGGESTION = '💡 Подсказки нет';
    const REQUEST_FAILED = '⚠️ Не удалось получить подсказку: ИИ не ответил. Попробуйте «!?» ещё раз.';
    const CHAT_CLOSED = '💡 Подсказки нет: чат уже закрыт.';
    const MAX_FILES = 4;
    const MAX_FILE_BYTES = 10485760;

    // inlineData parts the next REST request gets, see requestSuggestion()
    private static $pendingFiles = array();
    private static $listening = false;

    public static function getSettings()
    {
        $settings = \erLhcoreClassModule::getExtensionInstance('erLhcoreClassExtensionLhctelegram')->settings;
        $suggest = isset($settings['suggest']) && is_array($settings['suggest']) ? $settings['suggest'] : array();

        return array(
            'enabled' => !empty($suggest['enabled']),
            'mode' => in_array($suggest['mode'] ?? 'command', array('auto', 'button'), true) ? $suggest['mode'] : 'command',
            'rest_api_id' => (int)($suggest['rest_api_id'] ?? 0),
            'dep_ids' => array_map('intval', (array)($suggest['dep_ids'] ?? array())),
            'delay' => max(0, (int)($suggest['delay'] ?? 4)),
        );
    }

    // Visitor text worth a suggestion: not empty, not a bare file, not a /command
    public static function isSuggestableText($text)
    {
        $text = trim(preg_replace('/\[file=[^\]]+\]/i', '', (string)$text));
        return mb_strlen($text) >= 2 && strpos($text, '/') !== 0;
    }

    // "SKIP" or "SKIP: reason for the operator"
    public static function isSkip($text)
    {
        $text = trim((string)$text);
        return $text === '' || preg_match('/^\W*SKIP(?:\W*$|\s*[:\-—–])/iu', $text) === 1;
    }

    public static function skipReason($text)
    {
        if (preg_match('/^\W*SKIP\s*[:\-—–]\s*(.+)$/isu', trim((string)$text), $m)) {
            $reason = trim(preg_replace('/\s+/u', ' ', $m[1]), " \t.");
            return mb_strlen($reason) > 120 ? rtrim(mb_substr($reason, 0, 119)) . '…' : $reason;
        }
        return '';
    }

    public static function buildNoSuggestion($reason)
    {
        return self::NO_SUGGESTION . ($reason !== '' ? ': ' . $reason : '') . '. Ответьте сами.';
    }

    // "💡 Подсказка на «visitor text»:" — shows which message the suggestion answers
    public static function buildHeader($visitorText)
    {
        $visitorText = trim(preg_replace('/\s+/u', ' ', preg_replace('/\[file=[^\]]+\]/i', '📎', (string)$visitorText)));
        if (mb_strlen($visitorText) > 60) {
            $visitorText = rtrim(mb_substr($visitorText, 0, 59)) . '…';
        }
        return $visitorText === '' ? self::HEADER : mb_substr(self::HEADER, 0, -1) . ' на «' . $visitorText . '»:';
    }

    // Suggestion text back from the topic message the button belongs to (header line + blank line + text)
    public static function extractSuggestion($messageText)
    {
        $messageText = (string)$messageText;
        $headerStart = mb_substr(self::HEADER, 0, -1);
        if (strpos($messageText, $headerStart) === 0) {
            $parts = explode("\n\n", $messageText, 2);
            $messageText = $parts[1] ?? '';
        }
        return trim($messageText);
    }

    public static function buildKeyboard($chatId, $withSend = true, $revision = 0)
    {
        $buttons = array();
        if ($withSend === true) {
            $suffix = $revision > 0 ? '||' . (int)$revision : '';
            $buttons[] = ['text' => '✅ Отправить', 'callback_data' => self::CALLBACK_SEND . '||' . (int)$chatId . $suffix];
            $buttons[] = ['text' => '✏️ Изменить', 'callback_data' => self::CALLBACK_EDIT . '||' . (int)$chatId . $suffix];
        }
        $buttons[] = ['text' => '✖️', 'callback_data' => self::CALLBACK_DISMISS . '||' . (int)$chatId];
        return new \Longman\TelegramBot\Entities\InlineKeyboard($buttons);
    }

    public static function buildGenerateKeyboard($chatId, $msgId)
    {
        return new \Longman\TelegramBot\Entities\InlineKeyboard([
            ['text' => '💡 Ответ', 'callback_data' => self::CALLBACK_GENERATE . '||' . (int)$chatId . '||' . (int)$msgId],
        ]);
    }

    public static function getOperatorTopics($chat)
    {
        $topics = array();
        foreach (\erLhcoreClassModelTelegramChat::getList(['filter' => ['chat_id_internal' => ($chat->online_user_id > 0 ? ($chat->online_user_id * -1) : $chat->id), 'type' => 1]]) as $tchat) {
            if ($tchat->bot->bot_client != 0 && (int)$tchat->tchat_id > 0) {
                $topics[] = $tchat;
            }
        }
        return $topics;
    }

    // Puts "💡 Ответ" under the visitor message the operator topic already shows
    public static function attachGenerateButton($chat, $msg)
    {
        foreach (self::getOperatorTopics($chat) as $tchat) {
            new \Longman\TelegramBot\Telegram($tchat->bot->bot_api, $tchat->bot->bot_username);
            $topicContext = TelegramLiveHelperChatOperator::getTelegramTopicContextForChat($tchat);

            // Re-reads meta_msg, messageAdded has just stored the topic message id there
            if (!TelegramLiveHelperChatOperator::isTopicMessageAlreadySent($msg, $topicContext)) {
                continue;
            }

            \Longman\TelegramBot\Request::editMessageReplyMarkup([
                'chat_id' => $tchat->bot->group_chat_id,
                'message_id' => TelegramLiveHelperChatOperator::getStoredTopicMessageId($msg, null, $topicContext),
                'reply_markup' => self::buildGenerateKeyboard($chat->id, $msg->id),
            ]);
        }
    }

    /**
     * Listener for chat.addmsguser and chat.messages_added_passive
     */
    public static function visitorMessageAdded($params)
    {
        if (!isset($params['chat'], $params['msg']) || !($params['chat'] instanceof \erLhcoreClassModelChat) || !is_object($params['msg'])) {
            return;
        }

        $chat = $params['chat'];
        $msg = $params['msg'];
        $settings = self::getSettings();

        if ($settings['enabled'] === false || $settings['rest_api_id'] <= 0 || (int)$msg->user_id !== 0 || (int)$msg->id <= 0) {
            return;
        }

        if ($settings['mode'] === 'command') {
            return;
        }

        if (!self::isDepartmentEnabled($chat, $settings)) {
            return;
        }

        if (!self::isSuggestableText($msg->msg)) {
            return;
        }

        // Only chats an operator already accepted: "Send" posts a plain operator message and does not accept pending chats
        if ((int)$chat->status !== \erLhcoreClassModelChat::STATUS_ACTIVE_CHAT || (int)$chat->user_id <= 0) {
            return;
        }

        if ($settings['mode'] === 'button') {
            self::attachGenerateButton($chat, $msg);
            return;
        }

        self::enqueue($chat->id, $msg->id, false);
    }

    public static function isDepartmentEnabled($chat, $settings)
    {
        return empty($settings['dep_ids']) || in_array((int)$chat->dep_id, $settings['dep_ids'], true);
    }

    public static function isSuggestCommand($text)
    {
        return trim((string)$text) === self::COMMAND;
    }

    // LHC message shown as the given topic message (same lookup as replies in GenericmessageCommand)
    public static function findMessageByTopicId($chatId, $topicMsgId, $topicNamespace)
    {
        $db = \ezcDbInstance::get();
        $msg = \erLhcoreClassModelmsg::findOne([
            'filter' => ['chat_id' => (int)$chatId],
            'customfilter' => ['`meta_msg` != \'\' AND JSON_VALID(`meta_msg`) AND JSON_CONTAINS(JSON_EXTRACT(meta_msg, ' . $db->quote('$.tg_topic_msg_contexts.' . $topicNamespace . '.ids') . '), ' . $db->quote(json_encode(array((int)$topicMsgId))) . ')']
        ]);

        if (!($msg instanceof \erLhcoreClassModelmsg)) {
            $msg = \erLhcoreClassModelmsg::findOne([
                'filter' => ['chat_id' => (int)$chatId],
                'customfilter' => ['meta_msg != \'\' AND JSON_VALID(meta_msg) AND (JSON_EXTRACT(meta_msg, \'$.tg_topic_msg_id\') = ' . (int)$topicMsgId . ' OR JSON_CONTAINS(JSON_EXTRACT(meta_msg, \'$.tg_topic_msg_ids\'), \'[' . (int)$topicMsgId . ']\'))']
            ]);
        }

        return $msg instanceof \erLhcoreClassModelmsg ? $msg : null;
    }

    // Visitor message the suggestion is for: the replied one (or the last visitor message before it), else the latest
    public static function findTargetMessage($chat, $replyTopicMsgId, $topicNamespace)
    {
        $filter = array('filter' => array('chat_id' => $chat->id, 'user_id' => 0), 'sort' => 'id DESC');

        if ($replyTopicMsgId > 0) {
            $replied = self::findMessageByTopicId($chat->id, $replyTopicMsgId, $topicNamespace);
            if ($replied instanceof \erLhcoreClassModelmsg) {
                $filter['filterlte'] = array('id' => $replied->id);
            }
        }

        $msg = \erLhcoreClassModelmsg::findOne($filter);
        return $msg instanceof \erLhcoreClassModelmsg ? $msg : null;
    }

    /**
     * "!?" typed by the operator in the chat topic. Returns an error text for the topic or '' when queued.
     */
    public static function handleCommand(\erLhcoreClassModelChat $chat, $message, $topicNamespace)
    {
        $settings = self::getSettings();

        if ($settings['enabled'] === false || $settings['rest_api_id'] <= 0 || !self::isDepartmentEnabled($chat, $settings)) {
            return 'Подсказки выключены для этого отдела.';
        }

        // Pending and bot chats are fine too: "Send" accepts them like an answer typed into the topic
        if ((int)$chat->status === \erLhcoreClassModelChat::STATUS_CLOSED_CHAT) {
            return 'Чат уже закрыт.';
        }

        $replyData = \erLhcoreClassExtensionLhctelegram::extractTelegramReplyData($message);
        $replyTopicMsgId = !empty($replyData['is_explicit_reply']) ? (int)$replyData['reply_message_id'] : 0;

        $target = self::findTargetMessage($chat, $replyTopicMsgId, $topicNamespace);
        if ($target === null) {
            return 'В чате нет сообщений клиента.';
        }

        // One LHC message can be several topic messages (an album): keep the one the operator replied to
        $replied = $replyTopicMsgId > 0 ? self::findMessageByTopicId($chat->id, $replyTopicMsgId, $topicNamespace) : null;
        $targetTopicMsgId = $replied instanceof \erLhcoreClassModelmsg && (int)$replied->id === (int)$target->id ? $replyTopicMsgId : 0;

        if (!self::enqueue($chat->id, $target->id, true, $targetTopicMsgId)) {
            return 'Фоновые задачи недоступны.';
        }

        // Keep the topic clean, the suggestion arrives as a reply to the chosen message
        \Longman\TelegramBot\Request::deleteMessage(['chat_id' => $message->getChat()->getId(), 'message_id' => $message->getMessageId()]);

        return '';
    }

    // $topicMsgId: topic message of $msgId the operator pointed at (0 = the message as a whole)
    public static function enqueue($chatId, $msgId, $manual, $topicMsgId = 0)
    {
        $resque = \erLhcoreClassModule::getExtensionInstance('erLhcoreClassExtensionLhcphpresque');
        if (!is_object($resque)) {
            return false;
        }

        $resque->enqueue(self::QUEUE, '\\' . self::class, array('chat_id' => (int)$chatId, 'msg_id' => (int)$msgId, 'manual' => $manual ? 1 : 0, 'topic_msg_id' => (int)$topicMsgId));
        return true;
    }

    // True when anyone (visitor or operator) wrote after the message we are suggesting for
    public static function hasNewerMessages($chatId, $msgId)
    {
        $db = \ezcDbInstance::get();
        $stmt = $db->prepare('SELECT id FROM lh_msg WHERE chat_id = :chat_id AND id > :msg_id AND user_id >= 0 LIMIT 1');
        $stmt->bindValue(':chat_id', (int)$chatId, \PDO::PARAM_INT);
        $stmt->bindValue(':msg_id', (int)$msgId, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }

    public static function shiftHistory($bodyRaw, $offset)
    {
        return preg_replace_callback('/\{previous_visitor_messages_list_url__([0-9]+)(?:__([0-9]+))?\}/', function ($m) use ($offset) {
            return '{previous_visitor_messages_list_url__' . $m[1] . '__' . ((int)($m[2] ?? 0) + (int)$offset) . '}';
        }, (string)$bodyRaw);
    }

    // System prompt of a REST API body as an escaped JSON string content, '' when there is none
    public static function extractSystemText($bodyRaw)
    {
        if (preg_match('/"system_instruction"\s*:\s*\{\s*"parts"\s*:\s*\[\s*\{\s*"text"\s*:\s*"((?:[^"\\\\]++|\\\\.)*+)"/s', (string)$bodyRaw, $m)) {
            return $m[1];
        }
        return '';
    }

    // {suggest_prompt_from_rest_api__N} → system prompt of REST API N, so suggestions follow the main bot's prompt
    public static function injectPrompts($bodyRaw)
    {
        return preg_replace_callback('/\{suggest_prompt_from_rest_api__([0-9]+)\}/', function ($m) {
            $restAPI = \erLhcoreClassModelGenericBotRestAPI::fetch((int)$m[1]);
            if (!($restAPI instanceof \erLhcoreClassModelGenericBotRestAPI) || empty($restAPI->configuration_array['parameters'][0]['body_raw'])) {
                return '';
            }
            return self::extractSystemText($restAPI->configuration_array['parameters'][0]['body_raw']);
        }, (string)$bodyRaw);
    }

    // Files of the visitor's turn the suggestion is for: the target message and the visitor messages right before it
    // (photo first, question after). The bot sees files through its media trigger, which does not run once an operator
    // took the chat, so the history placeholder drops them.
    public static function collectFiles($chat, $msg)
    {
        $files = array();
        $messages = \erLhcoreClassModelmsg::getList(array('filter' => array('chat_id' => $chat->id), 'filterlte' => array('id' => $msg->id), 'sort' => 'id DESC', 'limit' => 10));

        foreach ($messages as $item) {
            if ((int)$item->user_id !== 0) {
                // Bot service messages (typing, as_json media) do not end the visitor's turn
                if ((int)$item->user_id === -1 || ((int)$item->user_id === -2 && trim($item->msg) === '')) {
                    continue;
                }
                break;
            }
            preg_match_all('/\[file="?([0-9]+)_([a-f0-9]+)"?\]/i', (string)$item->msg, $matches);
            foreach (array_reverse(array_keys($matches[1])) as $index) {
                $file = \erLhcoreClassModelChatFile::fetch((int)$matches[1][$index]);
                if (!($file instanceof \erLhcoreClassModelChatFile) || $file->security_hash !== $matches[2][$index] || (int)$file->chat_id !== (int)$chat->id) {
                    continue;
                }
                $type = strtolower((string)$file->type);
                if (!preg_match('#^(image/(jpeg|png|webp|gif)|audio/|application/pdf$)#', $type) || !is_file($file->file_path_server) || filesize($file->file_path_server) > self::MAX_FILE_BYTES) {
                    continue;
                }
                $files[] = $file;
                if (count($files) >= self::MAX_FILES) {
                    break 2;
                }
            }
        }

        return array_reverse($files);
    }

    // Gemini-style parts for the worker: images go to the model, voice is transcribed, PDF is read as text
    public static function buildFileParts(array $files)
    {
        if (empty($files)) {
            return array();
        }
        $parts = array(array('text' => 'Вложения клиента к этому сообщению (' . count($files) . '):'));
        foreach ($files as $file) {
            $parts[] = array('inlineData' => array('mimeType' => strtolower((string)$file->type), 'data' => base64_encode(file_get_contents($file->file_path_server))));
        }
        return $parts;
    }

    // Album: the operator replied to one of its files — tell the model which one the suggestion is about
    public static function pointedFileNote($msg, array $files, $topicMsgId)
    {
        if ($topicMsgId <= 0 || count($files) < 2) {
            return '';
        }

        $meta = json_decode((string)$msg->meta_msg, true);
        $maps = array((array)($meta['tg_topic_msg_map'] ?? array()));
        foreach ((array)($meta['tg_topic_msg_contexts'] ?? array()) as $context) {
            $maps[] = (array)($context['map'] ?? array());
        }

        $fileId = 0;
        foreach ($maps as $map) {
            if (isset($map[$topicMsgId]['file_id'])) {
                $fileId = (int)$map[$topicMsgId]['file_id'];
                break;
            }
        }

        foreach ($files as $index => $file) {
            if ((int)$file->id === $fileId) {
                return 'Оператор указал на вложение №' . ($index + 1) . ' из ' . count($files) . ': подсказка — прежде всего о нём, остальные вложения — контекст.';
            }
        }

        return '';
    }

    // Descriptions (caption_ocr) of the visitor's earlier files in the chat — the history itself shows them only as [file=…]
    public static function buildEarlierFilesText($chat, $msg, array $attachedFiles, $limit = 40)
    {
        $attachedIds = array_map(function ($file) { return (int)$file->id; }, $attachedFiles);
        $lines = array();

        $messages = \erLhcoreClassModelmsg::getList(array('filter' => array('chat_id' => $chat->id, 'user_id' => 0), 'filterlte' => array('id' => $msg->id), 'sort' => 'id DESC', 'limit' => $limit));
        foreach (array_reverse($messages) as $item) {
            preg_match_all('/\[file="?([0-9]+)_([a-f0-9]+)"?\]/i', (string)$item->msg, $matches);
            foreach (array_keys($matches[1]) as $index) {
                if (in_array((int)$matches[1][$index], $attachedIds, true)) {
                    continue;
                }
                $file = \erLhcoreClassModelChatFile::fetch((int)$matches[1][$index]);
                if (!($file instanceof \erLhcoreClassModelChatFile) || $file->security_hash !== $matches[2][$index] || trim((string)$file->caption_ocr) === '') {
                    continue;
                }
                $kind = strpos((string)$file->type, 'audio/') === 0 ? 'голосовое' : ((string)$file->type === 'application/pdf' ? 'PDF' : 'фото');
                $lines[] = '- ' . date('d.m H:i', $item->time) . ', ' . $kind . ': ' . preg_replace('/\s+/u', ' ', trim($file->caption_ocr));
            }
        }

        return empty($lines) ? '' : "Файлы, которые клиент присылал раньше в этом чате (описание каждого):\n" . implode("\n", $lines);
    }

    // Listener for chat.rest_api_make_request: appends the pending files to the last turn of the request body
    public static function attachPendingFiles($params)
    {
        if (empty(self::$pendingFiles) || !isset($params['params_request']['body'], $params['ch'])) {
            return;
        }

        $parts = self::$pendingFiles;
        self::$pendingFiles = array();

        $body = json_decode((string)$params['params_request']['body'], true);
        if (!is_array($body) || empty($body['contents'])) {
            return;
        }

        $last = count($body['contents']) - 1;
        $body['contents'][$last]['parts'] = array_merge((array)($body['contents'][$last]['parts'] ?? array()), $parts);
        curl_setopt($params['ch'], CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function requestSuggestion($chat, $msg, $restApiId, $topicMsgId = 0)
    {
        $restAPI = \erLhcoreClassModelGenericBotRestAPI::fetch($restApiId);
        if (!($restAPI instanceof \erLhcoreClassModelGenericBotRestAPI) || empty($restAPI->configuration_array['parameters'][0])) {
            return '';
        }

        $method = $restAPI->configuration_array['parameters'][0];

        // History placeholder counts back from the newest chat message; shift it so the history ends at $msg
        // (same filters as the placeholder in erLhcoreClassGenericBotActionRestapi::extractDynamicVariables)
        $newer = \erLhcoreClassModelmsg::getCount(array(
            'filter' => array('chat_id' => $chat->id),
            'filtergt' => array('id' => $msg->id),
            'filternotlikefields' => [['meta_msg' => '"debug":true'], ['meta_msg' => '{"content":{"typing"'], ['meta_msg' => '{"content":{"execute_js"']]
        ));
        $method['body_raw'] = self::shiftHistory(self::injectPrompts($method['body_raw']), $newer);

        if (self::$listening === false) {
            \erLhcoreClassChatEventDispatcher::getInstance()->listen('chat.rest_api_make_request', self::class . '::attachPendingFiles');
            self::$listening = true;
        }
        $files = self::collectFiles($chat, $msg);
        self::$pendingFiles = self::buildFileParts($files);
        $pointed = self::pointedFileNote($msg, $files, $topicMsgId);
        if ($pointed !== '') {
            self::$pendingFiles[] = array('text' => $pointed);
        }
        $earlierFiles = self::buildEarlierFilesText($chat, $msg, $files);
        if ($earlierFiles !== '') {
            array_unshift(self::$pendingFiles, array('text' => $earlierFiles));
        }

        $response = \erLhcoreClassGenericBotActionRestapi::makeRequest(
            $restAPI->configuration_array['host'],
            $method,
            array('rest_api' => $restAPI, 'action' => array(), 'rest_api_method_params' => array(), 'chat' => $chat, 'params' => array('msg' => $msg))
        );

        self::$pendingFiles = array();

        if ((int)($response['http_code'] ?? 0) !== 200) {
            return array('text' => '', 'reason' => '', 'error' => true);
        }

        $data = json_decode((string)($response['content_raw'] ?? ''), true);
        $text = '';
        foreach ((array)($data['candidates'][0]['content']['parts'] ?? array()) as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            }
        }

        if (self::isSkip($text)) {
            return array('text' => '', 'reason' => self::skipReason($text), 'error' => trim($text) === '');
        }

        return array('text' => trim($text), 'reason' => '', 'error' => false);
    }

    // Resque job
    public function perform()
    {
        $settings = self::getSettings();
        $manual = !empty($this->args['manual']);

        if ($settings['enabled'] === false) {
            return;
        }

        if ($manual === false && $settings['delay'] > 0) {
            sleep($settings['delay']);
        }

        $db = \ezcDbInstance::get();
        $db->reconnect();

        $chatId = (int)$this->args['chat_id'];
        $msgId = (int)$this->args['msg_id'];
        $topicMsgId = (int)($this->args['topic_msg_id'] ?? 0);

        $chat = \erLhcoreClassModelChat::fetch($chatId);
        $msg = \erLhcoreClassModelmsg::fetch($msgId);

        if (!($chat instanceof \erLhcoreClassModelChat) || !($msg instanceof \erLhcoreClassModelmsg) || (int)$msg->chat_id !== $chatId) {
            return;
        }

        if ((int)$chat->status === \erLhcoreClassModelChat::STATUS_CLOSED_CHAT) {
            if ($manual === true) {
                self::postSuggestion($chat, $msg, '', self::CHAT_CLOSED, $topicMsgId);
            }
            return;
        }

        // Auto mode: operator already answered or visitor keeps typing (the newer message has its own job)
        if ($manual === false && ((int)$chat->status !== \erLhcoreClassModelChat::STATUS_ACTIVE_CHAT || self::hasNewerMessages($chatId, $msgId))) {
            return;
        }

        $result = self::requestSuggestion($chat, $msg, $settings['rest_api_id'], $topicMsgId);

        if ($manual === false && ($result['text'] === '' || self::hasNewerMessages($chatId, $msgId))) {
            return;
        }

        // Operator asked explicitly, so an empty answer or a failure is reported too
        $note = $result['error'] === true ? self::REQUEST_FAILED : self::buildNoSuggestion($result['reason']);
        self::postSuggestion($chat, $msg, $result['text'], $note, $topicMsgId);
    }

    // $suggestion with Send/Dismiss buttons, or $note (no suggestion) with Dismiss only
    public static function postSuggestion($chat, $msg, $suggestion, $note = '', $topicMsgId = 0)
    {
        if (mb_strlen($suggestion) > 3500) {
            $suggestion = '';
            $note = '💡 Ответ слишком длинный. Запросите более короткую подсказку или ответьте сами.';
        }
        foreach (self::getOperatorTopics($chat) as $tchat) {

            new \Longman\TelegramBot\Telegram($tchat->bot->bot_api, $tchat->bot->bot_username);
            $topicContext = TelegramLiveHelperChatOperator::getTelegramTopicContextForChat($tchat);

            $data = array(
                'chat_id' => $tchat->bot->group_chat_id,
                'message_thread_id' => $tchat->tchat_id,
                'text' => $suggestion !== '' ? self::buildHeader($msg->msg) . "\n\n" . $suggestion : ($note !== '' ? $note : self::buildNoSuggestion('')),
                'link_preview_options' => array('is_disabled' => true),
                'reply_markup' => self::buildKeyboard($chat->id, $suggestion !== ''),
            );

            $replyId = TelegramLiveHelperChatOperator::getStoredTopicMessageId($msg, $topicMsgId > 0 ? $topicMsgId : null, $topicContext);
            if ($replyId !== null) {
                $data['reply_parameters'] = array('message_id' => (int)$replyId);
                $data['allow_sending_without_reply'] = true;
            }

            $result = \Longman\TelegramBot\Request::sendMessage($data);

            if ($result->isOk() && $suggestion !== '') {
                self::saveDraft($tchat->bot->id, $tchat->bot->group_chat_id, $result->getResult()->getMessageId(),
                    self::initialDraft($chat->id, $tchat->tchat_id, self::HEADER . "\n\n" . $suggestion));
            }

            if (!$result->isOk()) {
                \erLhcoreClassLog::write('Suggestion sendMessage failed: ' . $result->getDescription(),
                    \ezcLog::SUCCESS_AUDIT,
                    array(
                        'source' => 'lhc',
                        'category' => 'telegram_exception',
                        'line' => __LINE__,
                        'file' => __FILE__,
                        'object_id' => $chat->id
                    )
                );
            }
        }
    }

    public static function draftPath($botId, $groupId, $topicMsgId)
    {
        return 'cache/telegram_suggest_draft_' . hash('sha256', (int)$botId . ':' . $groupId . ':' . (int)$topicMsgId) . '.json';
    }

    public static function loadDraft($botId, $groupId, $topicMsgId)
    {
        $path = self::draftPath($botId, $groupId, $topicMsgId);
        return is_file($path) ? (json_decode(file_get_contents($path), true) ?: null) : null;
    }

    public static function saveDraft($botId, $groupId, $topicMsgId, array $draft)
    {
        $path = self::draftPath($botId, $groupId, $topicMsgId);
        $tmp = tempnam(dirname($path), 'sgdraft_');
        if ($tmp === false || file_put_contents($tmp, json_encode($draft, JSON_UNESCAPED_UNICODE), LOCK_EX) === false || !rename($tmp, $path)) {
            if ($tmp && is_file($tmp)) { unlink($tmp); }
            throw new \RuntimeException('Не удалось сохранить черновик');
        }
        @chmod($path, 0600);
        // Opportunistically prune stale draft files older than 7 days.
        $cutoff = time() - 7 * 86400;
        foreach (glob(dirname($path) . '/telegram_suggest_draft_*.json') ?: [] as $old) {
            if (@filemtime($old) < $cutoff) {
                @unlink($old);
            }
        }
    }

    public static function initialDraft($chatId, $threadId, $text)
    {
        return ['chat_id' => (int)$chatId, 'thread_id' => (int)$threadId, 'text' => self::extractSuggestion($text),
            'revision' => 0, 'status' => 'draft', 'updated' => time()];
    }

    public static function isBotDraftMessage($message, $tBot)
    {
        if (!is_object($message) || !is_object($message->getFrom()) || !$message->getFrom()->getIsBot() ||
            strcasecmp((string)$message->getFrom()->getUsername(), ltrim((string)$tBot->bot_username, '@')) !== 0) {
            return false;
        }
        // Sent answers are normal quote targets, even after the draft cache is cleared.
        return preg_match('/^(?:💡 Подсказка|✏️ Черновик №|⏳ Отправляю|⚠️ Не отправлено)/u', (string)$message->getText()) === 1;
    }

    // Unsent drafts and edit prompts are consumed. Replies to saved answers use normal quote delivery.
    public static function handleDraftReply($chat, $message, $tBot, $text)
    {
        $reply = $message->getReplyToMessage();
        if (!self::isBotDraftMessage($reply, $tBot)) {
            return false;
        }
        $groupId = $message->getChat()->getId();
        $threadId = (int)$message->getMessageThreadId();
        $draftId = (int)$reply->getMessageId();
        $isPrompt = preg_match('/^✏️ Черновик №(\d+)/u', (string)$reply->getText(), $match) === 1;
        if ($isPrompt) { $draftId = (int)$match[1]; }
        $lock = 'suggest_' . $tBot->id . '_' . $groupId;
        if (!TelegramLiveHelperChatOperator::acquireTelegramMessageLock($draftId, $lock)) {
            return true; // Another operation owns this draft; never fall through to visitor delivery.
        }
        $notice = '';
        $replyMarkup = json_decode(json_encode($reply->getReplyMarkup()), true);
        $replySend = explode('||', $replyMarkup['inline_keyboard'][0][0]['callback_data'] ?? '');
        $replyRevision = isset($replySend[0], $replySend[1]) && $replySend[0] === self::CALLBACK_SEND && (int)$replySend[1] === (int)$chat->id ? (int)($replySend[2] ?? 0) : -1;
        try {
            $draft = self::loadDraft($tBot->id, $groupId, $draftId);
            // Telegram may still expose an older draft header after the LHC message was saved.
            // Edit prompts remain private; a direct reply to the saved answer is a normal reply.
            if (!$isPrompt && self::isTopicMessageUsed($chat->id, $draftId)) {
                return false;
            }
            if (!$draft && !$isPrompt && strpos((string)$reply->getText(), '💡 Подсказка') === 0) {
                // A draft generated before editing was deployed has no server state yet.
                $markup = json_decode(json_encode($reply->getReplyMarkup()), true);
                $send = $markup['inline_keyboard'][0][0]['callback_data'] ?? '';
                if ($send === self::CALLBACK_SEND . '||' . $chat->id) {
                    $draft = self::initialDraft($chat->id, $threadId, $reply->getText());
                }
            }
            if (!$draft || $draft['chat_id'] !== (int)$chat->id || $draft['thread_id'] !== $threadId ||
                (!$isPrompt && $replyRevision !== (int)$draft['revision']) ||
                ($isPrompt && ((int)($draft['edit_prompt_id'] ?? 0) !== (int)$reply->getMessageId() ||
                    (int)($draft['editor_id'] ?? 0) !== (int)$message->getFrom()->getId() ||
                    (int)($draft['edit_revision'] ?? -1) !== (int)$draft['revision']))) {
                $notice = 'Это устаревший черновик. Нажмите «Изменить» под актуальной подсказкой. Текст клиенту не отправлен.';
            } elseif ($draft['status'] !== 'draft' || self::isTopicMessageUsed($chat->id, $draftId)) {
                $notice = 'Подсказка уже отправлена или скрыта. Правка клиенту не отправлена.';
            } elseif ((int)$chat->status === \erLhcoreClassModelChat::STATUS_CLOSED_CHAT) {
                $notice = 'Чат уже закрыт. Правка клиенту не отправлена.';
            } elseif (in_array(mb_strtolower(trim($text)), ['отмена', '/cancel'], true)) {
                unset($draft['edit_prompt_id'], $draft['editor_id'], $draft['edit_revision']);
                self::saveDraft($tBot->id, $groupId, $draftId, $draft);
                $notice = 'Редактирование отменено. Черновик сохранён.';
            } elseif (trim($text) === '' || mb_strlen($text) > 3500 || !in_array($message->getType(), ['text', 'message'], true)) {
                $notice = 'Нужен текст целиком, до 3500 символов. Вложения в черновик не добавляются. Клиенту ничего не отправлено.';
            } else {
                $next = $draft;
                $next['text'] = trim($text);
                $next['revision']++;
                $next['updated'] = time();
                unset($next['edit_prompt_id'], $next['editor_id'], $next['edit_revision']);
                // Persist first: an old queued Send must never publish stale text if Telegram editing fails.
                self::saveDraft($tBot->id, $groupId, $draftId, $next);
                $result = self::editSuggestion($groupId, $draftId, self::HEADER . "\n\n" . $next['text'], self::buildKeyboard($chat->id, true, $next['revision']));
                if (!$result->isOk()) {
                    self::saveDraft($tBot->id, $groupId, $draftId, $draft);
                    $notice = 'Telegram не обновил подсказку. Правка клиенту не отправлена. Попробуйте ещё раз.';
                } else {
                    \Longman\TelegramBot\Request::deleteMessage(['chat_id' => $groupId, 'message_id' => $message->getMessageId()]);
                    if ($isPrompt) { \Longman\TelegramBot\Request::deleteMessage(['chat_id' => $groupId, 'message_id' => $reply->getMessageId()]); }
                }
            }
        } catch (\Throwable $e) {
            $notice = 'Не удалось обновить черновик. Клиенту ничего не отправлено. Попробуйте ещё раз.';
        } finally {
            TelegramLiveHelperChatOperator::releaseTelegramMessageLock($draftId, $lock);
        }
        if ($notice !== '') {
            \Longman\TelegramBot\Request::sendMessage(['chat_id' => $groupId, 'message_thread_id' => $threadId, 'text' => $notice]);
        }
        return true;
    }

    public static function isTopicMessageUsed($chatId, $topicMsgId)
    {
        $db = \ezcDbInstance::get();
        $stmt = $db->prepare('SELECT id FROM lh_msg WHERE chat_id = :chat_id AND meta_msg != \'\' AND JSON_VALID(meta_msg) AND JSON_EXTRACT(meta_msg, \'$.tg_topic_msg_id\') = :topic_msg_id LIMIT 1');
        $stmt->bindValue(':chat_id', (int)$chatId, \PDO::PARAM_INT);
        $stmt->bindValue(':topic_msg_id', (int)$topicMsgId, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Inline button pressed under a suggestion. Returns the text for answerCallbackQuery.
     */
    public static function handleCallback($callbackQuery, $tBot, $action, $chatId, $msgId = 0)
    {
        $message = $callbackQuery->getMessage();
        $groupChatId = $message->getChat()->getId();
        $topicMsgId = (int)$message->getMessageId();
        $operator = \erLhcoreClassModelTelegramOperator::findOne(['filter' => ['bot_id' => $tBot->id, 'confirmed' => 1, 'tuser_id' => $callbackQuery->getFrom()->getId()]]);
        if (!($operator instanceof \erLhcoreClassModelTelegramOperator)) { return 'Оператор не найден'; }
        $chat = \erLhcoreClassModelChat::fetch((int)$chatId);
        if (!($chat instanceof \erLhcoreClassModelChat)) { return 'Чат не найден'; }
        $matched = false;
        foreach (self::getOperatorTopics($chat) as $topic) {
            if ((int)$topic->bot_id === (int)$tBot->id && (string)$topic->bot->group_chat_id === (string)$groupChatId &&
                (int)$topic->tchat_id === (int)$message->getMessageThreadId()) { $matched = true; break; }
        }
        if (!$matched) { return 'Подсказка относится к другому чату'; }
        if ($action === self::CALLBACK_GENERATE) {
            if (self::getSettings()['enabled'] === false) { return 'Подсказки выключены'; }
            return self::enqueue((int)$chatId, (int)$msgId, true, $topicMsgId) ? 'Готовлю ответ…' : 'Фоновые задачи недоступны';
        }
        if (!in_array($action, [self::CALLBACK_SEND, self::CALLBACK_EDIT, self::CALLBACK_DISMISS], true)) { return 'Кнопка устарела'; }
        $topicContext = ['bot_id' => (int)$tBot->id, 'group_chat_id' => (string)$groupChatId, 'thread_id' => (int)$message->getMessageThreadId()];
        $lockNamespace = 'suggest_' . $tBot->id . '_' . $groupChatId;
        $started = microtime(true);
        if (!TelegramLiveHelperChatOperator::acquireTelegramMessageLock($topicMsgId, $lockNamespace)) {
            return 'Черновик занят. Повторите нажатие через несколько секунд';
        }
        try {
            $draft = self::loadDraft($tBot->id, $groupChatId, $topicMsgId);
            if (!$draft && ((int)$msgId > 0 || !self::isBotDraftMessage($message, $tBot) || strpos((string)$message->getText(), '💡 Подсказка') !== 0)) {
                return 'Черновик недоступен. Запросите новую подсказку';
            }
            if (!$draft) {
                $draft = self::initialDraft($chat->id, $topicContext['thread_id'], $message->getText());
                self::saveDraft($tBot->id, $groupChatId, $topicMsgId, $draft);
            }
            if ($draft['chat_id'] !== (int)$chat->id || $draft['thread_id'] !== $topicContext['thread_id']) { return 'Другой черновик'; }
            if ($draft['status'] !== 'draft' || self::isTopicMessageUsed($chat->id, $topicMsgId)) { return 'Уже отправлено или скрыто'; }
            if ($action === self::CALLBACK_DISMISS) {
                $draft['status'] = 'dismissed';
                self::saveDraft($tBot->id, $groupChatId, $topicMsgId, $draft);
                $deleted = \Longman\TelegramBot\Request::deleteMessage(['chat_id' => $groupChatId, 'message_id' => $topicMsgId]);
                if (!$deleted->isOk()) {
                    \Longman\TelegramBot\Request::editMessageReplyMarkup(['chat_id' => $groupChatId, 'message_id' => $topicMsgId, 'reply_markup' => new \Longman\TelegramBot\Entities\InlineKeyboard([])]);
                }
                return 'Подсказка скрыта';
            }
            if ((int)$chat->status === \erLhcoreClassModelChat::STATUS_CLOSED_CHAT) { return 'Чат уже закрыт'; }
            if ((int)$msgId !== (int)$draft['revision']) { return 'Черновик изменён. Нажмите кнопку под обновлённым текстом'; }
            $text = $draft['text'];
            if ($text === '') { return 'Пустая подсказка'; }
            if ($action === self::CALLBACK_EDIT) {
                $result = \Longman\TelegramBot\Request::sendMessage([
                    'chat_id' => $groupChatId, 'message_thread_id' => $topicContext['thread_id'],
                    'text' => '✏️ Черновик №' . $topicMsgId . "\n" . '<a href="tg://user?id=' . (int)$callbackQuery->getFrom()->getId() . '">Оператор</a>, ответьте на это сообщение новым текстом целиком. Клиент его не увидит. Затем нажмите «Отправить» под обновлённой подсказкой. Для отмены ответьте «Отмена».',
                    'parse_mode' => 'HTML', 'reply_parameters' => ['message_id' => $topicMsgId],
                    'reply_markup' => ['force_reply' => true, 'selective' => true, 'input_field_placeholder' => 'Новый текст ответа или Отмена'],
                ]);
                if (!$result->isOk()) { return 'Не удалось открыть редактирование. Попробуйте ещё раз'; }
                $draft['edit_prompt_id'] = (int)$result->getResult()->getMessageId();
                $draft['editor_id'] = (int)$callbackQuery->getFrom()->getId();
                $draft['edit_revision'] = $draft['revision'];
                self::saveDraft($tBot->id, $groupChatId, $topicMsgId, $draft);
                return 'Ответьте новым текстом на запрос редактирования';
            }
            \Longman\TelegramBot\Request::answerCallbackQuery(['callback_query_id' => $callbackQuery->getId(), 'text' => 'Отправляю…']);
            self::editSuggestion($groupChatId, $topicMsgId, '⏳ Отправляю…' . "\n\n" . $text);
            $answered = microtime(true);
            try {
                self::sendAsOperator($chat, $operator, $text, $topicMsgId, $topicContext);
                $draft['status'] = 'sent';
                self::saveDraft($tBot->id, $groupChatId, $topicMsgId, $draft);
            } catch (\Throwable $e) {
                // A delivery listener can fail after saving the LHC message. Never insert it a second time.
                $saved = self::isTopicMessageUsed($chat->id, $topicMsgId);
                $draft['status'] = $saved ? 'sent' : 'draft';
                self::saveDraft($tBot->id, $groupChatId, $topicMsgId, $draft);
                self::editSuggestion($groupChatId, $topicMsgId, ($saved ? '⚠️ Ответ сохранён в чате. Доставку нужно проверить.' : '⚠️ Не отправлено, попробуйте ещё раз:') . "\n\n" . $text, $saved ? null : self::buildKeyboard($chat->id, true, $draft['revision']));
                self::logTiming($chat->id, $started, $answered, microtime(true), $saved ? 'delivery_error' : 'save_error');
                return null;
            }
            self::editSuggestion($groupChatId, $topicMsgId, '✅ Отправлено (' . $operator->user->name_support . '):' . "\n\n" . $text);
            self::logTiming($chat->id, $started, $answered, microtime(true), 'ok');
            return null;
        } finally {
            TelegramLiveHelperChatOperator::releaseTelegramMessageLock($topicMsgId, $lockNamespace);
        }
    }

    public static function editSuggestion($groupChatId, $topicMsgId, $text, $keyboard = null)
    {
        return \Longman\TelegramBot\Request::editMessageText([
            'chat_id' => $groupChatId,
            'message_id' => $topicMsgId,
            'text' => $text,
            'link_preview_options' => array('is_disabled' => true),
            'reply_markup' => $keyboard ?? new \Longman\TelegramBot\Entities\InlineKeyboard([]),
        ]);
    }

    /**
     * One line per sent suggestion in cache/telegram_suggest_send.log: how long the operator waited for the
     * first reaction and how long delivery to the visitor took.
     */
    public static function logTiming($chatId, $started, $answered, $sent, $result)
    {
        $line = sprintf("%s chat=%d answer_ms=%d send_ms=%d result=%s\n", date('Y-m-d H:i:s'), $chatId, ($answered - $started) * 1000, ($sent - $answered) * 1000, $result);
        @file_put_contents('cache/telegram_suggest_send.log', $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Posts the suggestion to the visitor as the operator's own message, the same way GenericmessageCommand does
     * for text typed into the topic. The topic message is mapped to the new message so it is not echoed back.
     */
    public static function sendAsOperator(\erLhcoreClassModelChat $chat, $operator, $text, $topicMsgId, $topicContext)
    {
        $topicNamespace = \erLhcoreClassExtensionLhctelegram::getTelegramTopicNamespace($topicContext['bot_id'], $topicContext['group_chat_id']);

        $metaMsg = array(
            'tg_topic_msg_id' => (int)$topicMsgId,
            'tg_topic_msg_contexts' => array(
                $topicNamespace => array(
                    'ids' => array((int)$topicMsgId),
                    'latest_id' => (int)$topicMsgId,
                    'bot_id' => $topicContext['bot_id'],
                    'group_chat_id' => $topicContext['group_chat_id'],
                    'map' => array((string)(int)$topicMsgId => array('text' => $text, 'kind' => 'text'))
                )
            )
        );

        $msg = new \erLhcoreClassModelmsg();
        $msg->msg = $text;
        $msg->meta_msg = json_encode($metaMsg);
        $msg->meta_msg_array = $metaMsg;
        $msg->chat_id = $chat->id;
        $msg->user_id = $operator->user_id;
        $msg->time = time();
        $msg->name_support = $operator->user->name_support;

        \erLhcoreClassChat::getSession()->save($msg);

        $db = \ezcDbInstance::get();
        $stmt = $db->prepare('UPDATE lh_chat SET last_msg_id = :last_msg_id, last_op_msg_time = :last_op_msg_time, has_unread_op_messages = 1, unread_op_messages_informed = 0 WHERE id = :id');
        $stmt->bindValue(':id', $chat->id, \PDO::PARAM_INT);
        $stmt->bindValue(':last_msg_id', $msg->id, \PDO::PARAM_INT);
        $stmt->bindValue(':last_op_msg_time', time(), \PDO::PARAM_INT);
        $stmt->execute();

        $chat->last_msg_id = $msg->id;
        $chat->last_op_msg_time = time();
        $chat->has_unread_op_messages = 1;
        $chat->unread_op_messages_informed = 0;
        $chat->last_message = $msg;

        if (in_array((int)$chat->status, array(\erLhcoreClassModelChat::STATUS_PENDING_CHAT, \erLhcoreClassModelChat::STATUS_BOT_CHAT), true)) {
            self::acceptChat($chat, $operator, $topicContext);
        }

        \erLhcoreClassChatEventDispatcher::getInstance()->dispatch('chat.web_add_msg_admin', array(
            'chat' => & $chat,
            'msg' => & $msg
        ));

        \erLhcoreClassChatEventDispatcher::getInstance()->dispatch('chat.nodjshelper_notify_delay', array(
            'chat' => & $chat
        ));

        return $msg;
    }

    /**
     * The operator answered a pending or bot chat with a suggestion: take the chat the same way
     * GenericmessageCommand does when the operator types into the topic.
     */
    public static function acceptChat(\erLhcoreClassModelChat $chat, $operator, $topicContext)
    {
        $userData = $operator->user;

        if ($userData->invisible_mode != 0) {
            return false;
        }

        $db = \ezcDbInstance::get();
        $db->beginTransaction();

        $chat->syncAndLock('status');

        if (!in_array((int)$chat->status, array(\erLhcoreClassModelChat::STATUS_PENDING_CHAT, \erLhcoreClassModelChat::STATUS_BOT_CHAT), true)) {
            $db->commit();
            return false;
        }

        $chat->status = \erLhcoreClassModelChat::STATUS_ACTIVE_CHAT;
        $chat->pnd_time = time() - 2;
        $chat->wait_time = 1;
        $chat->user_id = $operator->user_id;
        $chat->usaccept = $userData->hide_online;
        $chat->operation_admin = "lhinst.updateVoteStatus(" . $chat->id . ");";
        $chat->saveThis();

        $db->commit();

        \erLhcoreClassGenericBotWorkflow::removePreviousEvents($chat->id);

        \erLhcoreClassChatEventDispatcher::getInstance()->dispatch('chat.data_changed', array('chat' => & $chat, 'user_data' => $userData));
        \erLhcoreClassChatEventDispatcher::getInstance()->dispatch('chat.accept', array('chat' => & $chat, 'user_data' => $userData));

        \erLhcoreClassChat::updateActiveChats($chat->user_id);

        if ($chat->department !== false) {
            \erLhcoreClassChat::updateDepartmentStats($chat->department);
        }

        \erLhcoreClassChatWorkflow::chatAcceptedWorkflow(array('department' => $chat->department, 'options' => $chat->department->inform_options_array), $chat);

        $data = array(
            'chat_id' => $topicContext['group_chat_id'],
            'parse_mode' => 'HTML',
            'text' => "<b>[System assistant]</b> <i>" . htmlspecialchars($userData->name_official) . "</i> " . \erTranslationClassLhTranslation::getInstance()->getTranslation('module/telegram', 'was assigned as a chat operator! Type /chat for more information.'),
        );
        if (!empty($topicContext['thread_id'])) {
            $data['message_thread_id'] = $topicContext['thread_id'];
        }
        \Longman\TelegramBot\Request::sendMessage($data);

        return true;
    }
}
