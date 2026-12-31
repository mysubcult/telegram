<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

#[\AllowDynamicProperties]
class TelegramLiveHelperChatOperator {

    private static $lastTelegramSendResponses = array();
    private static $lastTelegramSendData = null;
    private static $linkPreviewDisabled = array();
    private static array $deferredTriggerChats = [];

    public static function registerListeners($dispatcher)
    {
        $dispatcher->listen('chat.rest_api_before_request', TelegramReplyHistory::class . '::prepareRestReply');
        $dispatcher->listen('chat.validate_external_reply', TelegramReplyHistory::class . '::validateExternalReply');
        $dispatcher->listen('chat.delete', self::class . '::deleteChat');
        $dispatcher->listen('chat.close', self::class . '::closeChat');
        $dispatcher->listen('chat.workflow', TelegramTopicRetry::class . '::runDue');
        $dispatcher->listen('chat.chat_started', self::class . '::chatStarted');
        $dispatcher->listen('chat.web_add_msg_admin', self::class . '::messageAddedAdmin');
        $dispatcher->listen('chat.before_auto_responder_msg_saved', self::class . '::messageAddedResponder');
        $dispatcher->listen('chat.addmsguser', self::class . '::messageAdded');
        $dispatcher->listen('chat.messages_added_passive', self::class . '::messageAdded');
        $dispatcher->listen('chat.genericbot_get_trigger_click_processed', self::class . '::triggerClicked');
        $dispatcher->listen('onlineuser.pageview_logged', self::class . '::pageViewLogged');

        $dispatcher->listen('chat.replace_message_bot', SmartiHandoff::class . '::replaceSummary');

        // Reply suggestions in operator topics (after messageAdded, so the topic already exists)
        $dispatcher->listen('chat.addmsguser', TelegramSuggest::class . '::visitorMessageAdded');
        $dispatcher->listen('chat.messages_added_passive', TelegramSuggest::class . '::visitorMessageAdded');

        // Text descriptions of visitor files for the suggestions
        $dispatcher->listen('file.uploadfile.file_store', TelegramFileCaption::class . '::fileStored');

        // E-mails in forum topics (bot option mail_topics)
        TelegramMailTopics::registerListeners($dispatcher);
    }

    public static function messageAddedAdmin($params)
    {
        if (isset($params['chat']) && $params['chat'] instanceof \erLhcoreClassModelChat && isset($params['msg']) && $params['msg']->user_id > 0) {
            $chatVariables = $params['chat']->chat_variables_array;
            if (isset($chatVariables['specialist_offline_notified']) && $chatVariables['specialist_offline_notified'] == '1') {
                unset($chatVariables['specialist_offline_notified']);
                $params['chat']->chat_variables = json_encode($chatVariables);
                $params['chat']->chat_variables_array = $chatVariables;
                $params['chat']->updateThis(['update' => ['chat_variables']]);
            }
        }

        if (isset($params['lhc_caller']['class']) && $params['lhc_caller']['class'] == 'Longman\\TelegramBot\\Commands\\SystemCommands\\GenericmessageCommand' && (!isset($params['always_process']) || $params['always_process'] === false)) {
            return;
        }

        // We want to by pass resque worker messages from rest_api
        if (isset($params['source']) && $params['source'] == 'webhook' && (!isset($params['sub_source']) || $params['sub_source'] != 'rest_api_worker')) {
            return;
        }

        self::messageAdded($params);
    }

    public static function messageAddedResponder($params)
    {
        if (isset($params['source']) && $params['source'] == 'webhook') {
            return;
        }

        // Auto responder system notes (e.g. "auto responder was reset because of sync timeout") are not chat messages
        if (isset($params['msg']) && (int)$params['msg']->user_id === -1) {
            return;
        }

        $params['no_afterwards_messages'] = true;

        self::messageAdded($params);
    }

    public static function pageViewLogged($params)
    {
        if (($params['ou']->id > 0 && $params['ou']->chat_id > 0) !== true) {
            return;
        }

        if (!isset($params['url_changed']) || $params['url_changed'] === false) {
            return;
        }

        foreach (\erLhcoreClassModelTelegramChat::getList(['filter' => ['chat_id_internal' => ($params['ou']->id > 0 ? ($params['ou']->id * -1) : $params['ou']->chat_id), 'type' => 1]]) as $tchat) {
            if ($tchat->bot->bot_client == 0 || $tchat->bot->notify_page_change == 0) {
                continue;
            }

            $chat = $params['ou']->chat;
            if (!is_object($chat)) {
                continue;
            }

            $telegram = new \Longman\TelegramBot\Telegram($tchat->bot->bot_api, $tchat->bot->bot_username);

            $sendData = \Longman\TelegramBot\Request::send('editForumTopic', [
                'chat_id' => $tchat->bot->group_chat_id,
                'message_thread_id' => $tchat->tchat_id,
                'name' => self::buildOperatorTopicTitle($tchat->bot, $chat)
            ]);

            if (!$sendData->isOk()) {
                \erLhcoreClassLog::write(self::redactTelegramBotTokens('editForumTopic ['.$sendData->getErrorCode().']'. $sendData->getDescription()),
                    \ezcLog::SUCCESS_AUDIT,
                    array(
                        'source' => 'lhc',
                        'category' => 'telegram_exception',
                        'line' => __LINE__,
                        'file' => __FILE__,
                        'object_id' => $params['ou']->id
                    )
                );
            }
        }
    }

    public static function stripTelegramFileEmbeds($text)
    {
        return \erLhcoreClassExtensionLhctelegram::stripTelegramFileEmbedsText($text);
    }

    public static function getTelegramMessageFiles($msg)
    {
        $files = array();
        $seen = array();

        if (isset($msg->meta_msg_array['content']['attachements']) && is_array($msg->meta_msg_array['content']['attachements'])) {
            foreach ($msg->meta_msg_array['content']['attachements'] as $messageAttachment) {
                if (isset($messageAttachment['id']) && isset($messageAttachment['security_hash'])) {
                    self::appendTelegramMessageFile($files, $seen, $messageAttachment['id'], $messageAttachment['security_hash']);
                }
            }
        }

        if (preg_match_all('/\[file=(\d+)_([a-f0-9]{32})\]/i', (string)$msg->msg, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                self::appendTelegramMessageFile($files, $seen, $match[1], $match[2]);
            }
        }

        return $files;
    }

    private static function appendTelegramMessageFile(& $files, & $seen, $id, $hash)
    {
        $id = (int)$id;
        $hash = (string)$hash;
        $key = $id . '_' . $hash;

        if (isset($seen[$key])) {
            return;
        }

        try {
            $file = \erLhcoreClassModelChatFile::fetch($id);
        } catch (\Exception $e) {
            return;
        }

        if (!($file instanceof \erLhcoreClassModelChatFile) || strtolower($file->security_hash) !== strtolower($hash)) {
            return;
        }

        $seen[$key] = true;
        $files[] = array(
            'file' => $file,
            'embed' => '[file=' . $file->id . '_' . $file->security_hash . ']'
        );
    }

    public static function getTelegramFileCaption($msg, $chat, $file, $messageText = null)
    {
        $sender = $msg->name_support != '' ? '🤖 [' . $msg->name_support . ']' : '👤 [' . $chat->nick . ']';
        $messageText = $messageText === null ? self::stripTelegramFileEmbeds($msg->msg) : trim((string)$messageText);

        if ($messageText !== '') {
            $caption = $sender . ': ' . $messageText;
        } elseif (strpos(strtolower((string)$file->type), 'image/') === 0) {
            $caption = $sender;
        } elseif (self::isMeaningfulTelegramUploadName($file)) {
            $caption = $sender . ': ' . $file->upload_name;
        } else {
            $caption = $sender;
        }

        return htmlspecialchars(mb_substr($caption, 0, 900), ENT_QUOTES, 'UTF-8');
    }

    public static function isMeaningfulTelegramUploadName($file)
    {
        $uploadName = trim((string)$file->upload_name);

        if ($uploadName === '') {
            return false;
        }

        if (mb_strlen($uploadName) <= 2 && strpos($uploadName, '.') === false) {
            return false;
        }

        return true;
    }

    public static function getTelegramChatFileUrl($file)
    {
        $fileId = 0;
        $fileChatId = 0;
        $fileHash = '';
        $fileSecurityHash = '';

        if (is_object($file)) {
            $fileId = (int)($file->id ?? 0);
            $fileChatId = (int)($file->chat_id ?? 0);
            $fileHash = (string)($file->hash ?? '');
            try {
                // erLhcoreClassModelChatFile computes security_hash dynamically via __get('security_hash')
                // without declaring __isset(), so isset($file->security_hash) evaluates to false.
                // We must read $file->security_hash directly to invoke the getter.
                $fileSecurityHash = (string)$file->security_hash;
            } catch (\Throwable $e) {
                $fileSecurityHash = '';
            }
        } elseif (is_array($file)) {
            $fileId = (int)($file['id'] ?? 0);
            $fileChatId = (int)($file['chat_id'] ?? 0);
            $fileHash = (string)($file['hash'] ?? '');
            $fileSecurityHash = (string)($file['security_hash'] ?? '');
        }

        if ($fileSecurityHash === '' && $fileId > 0 && class_exists('\\erLhcoreClassModelChatFile')) {
            try {
                $chatFileObj = \erLhcoreClassModelChatFile::fetch($fileId);
                if ($chatFileObj instanceof \erLhcoreClassModelChatFile) {
                    $fileSecurityHash = (string)$chatFileObj->security_hash;
                    if ($fileChatId <= 0) {
                        $fileChatId = (int)$chatFileObj->chat_id;
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        $URLHash = '';
        if ($fileChatId > 0) {
            $tsHash = time();
            $secretHash = '';
            try {
                $secretHash = (string)\erConfigClassLhConfig::getInstance()->getSetting('site', 'secrethash');
            } catch (\Throwable $e) {
                $secretHash = '';
            }
            $temporaryHash = sha1($fileId . '_' . $fileHash . '_' . $tsHash . '_' . $secretHash);
            $URLHash = "/(vhash)/{$temporaryHash}/(vts)/{$tsHash}";
        }

        $host = '';
        try {
            $host = (string)\erLhcoreClassSystem::getHost();
        } catch (\Throwable $e) {
            $host = '';
        }

        $baseUri = '/index.php/file/downloadfile';
        try {
            $baseUri = (string)\erLhcoreClassDesign::baseurldirect('file/downloadfile');
        } catch (\Throwable $e) {
            $baseUri = '/index.php/file/downloadfile';
        }

        $securityHashPart = ($fileSecurityHash !== '') ? "/{$fileSecurityHash}" : '';

        return $host . $baseUri . "/{$fileId}" . $securityHashPart . "{$URLHash}";
    }

    public static function formatTelegramFileSize($bytes)
    {
        $bytes = (float)$bytes;
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 1, '.', '') . ' ГБ';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1, '.', '') . ' МБ';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1, '.', '') . ' КБ';
        }
        return $bytes . ' Б';
    }

    public static function getTelegramFileIcon($file)
    {
        $ext = strtolower((string)(is_object($file) ? ($file->extension ?? '') : ($file['extension'] ?? '')));
        $type = strtolower((string)(is_object($file) ? ($file->type ?? '') : ($file['type'] ?? '')));

        if ($ext === 'mp4' || $ext === 'mov' || strpos($type, 'video/') === 0) {
            return '🎥';
        }
        if (in_array($ext, array('jpg', 'jpeg', 'png', 'webp', 'gif', 'heic')) || strpos($type, 'image/') === 0) {
            return '🖼';
        }
        if (in_array($ext, array('mp3', 'm4a', 'ogg', 'wav', 'oga')) || strpos($type, 'audio/') === 0) {
            return '🎵';
        }
        if (in_array($ext, array('zip', 'rar', '7z', 'tar', 'gz', 'bz2'))) {
            return '📦';
        }
        return '📎';
    }

    public static function sendTelegramChatFileAsLinkMessage($tchat, $file, $caption = '', $disableNotification = false, $params = array(), $msg = null, $topicContext = array(), $reason = 'oversized')
    {
        $fileUrl = self::getTelegramChatFileUrl($file);
        $filename = !empty($file->upload_name) ? $file->upload_name : ($file->name . (!empty($file->extension) ? '.' . $file->extension : ''));
        $safeFilename = htmlspecialchars($filename, ENT_QUOTES, 'UTF-8');
        $fileSizeFormatted = self::formatTelegramFileSize($file->size ?? (is_file($file->file_path_server ?? '') ? filesize($file->file_path_server) : 0));
        $fileIcon = self::getTelegramFileIcon($file);

        $replyTopicMsgId = is_array($params) ? ($params['reply_to_message_id'] ?? null) : $params;

        $lines = array();
        if (!empty($caption)) {
            $lines[] = $caption;
        }

        $lines[] = "{$fileIcon} <a href=\"{$fileUrl}\"><b>{$safeFilename}</b></a> ({$fileSizeFormatted})";

        if ($reason === 'oversized') {
            $lines[] = '⚠️ <i>Файл превышает лимит Telegram для ботов (50 МБ). Доступен для скачивания по ссылке выше.</i>';
        } else {
            $lines[] = '⚠️ <i>Не удалось доставить как вложение в Telegram. Файл доступен для скачивания по ссылке выше.</i>';
        }

        $text = implode("\n", $lines);

        $data = array(
            'chat_id' => $tchat->bot->group_chat_id,
            'message_thread_id' => $tchat->tchat_id,
            'parse_mode' => 'HTML',
            'text' => $text
        );

        if ($disableNotification) {
            $data['disable_notification'] = true;
        }

        if ($replyTopicMsgId !== null && (int)$replyTopicMsgId > 0) {
            $data['reply_parameters'] = array('message_id' => (int)$replyTopicMsgId);
        }

        $sendData = self::sendTelegramRequest('sendMessage', $data);
        self::$lastTelegramSendData = $sendData;

        if ($sendData->isOk()) {
            $msgIds = self::getTelegramSendMessageIds($sendData);
            return !empty($msgIds) ? (int)$msgIds[0] : true;
        }

        return false;
    }

    public static function formatFailedTelegramFiles(array $failedEmbedCodes, array $telegramFiles = array())
    {
        $fileMap = array();
        foreach ($telegramFiles as $tf) {
            if (is_array($tf)) {
                if (isset($tf['embed']) && isset($tf['file'])) {
                    $fileMap[$tf['embed']] = $tf['file'];
                } elseif (isset($tf['id']) && isset($tf['security_hash'])) {
                    $fileMap['[file=' . $tf['id'] . '_' . $tf['security_hash'] . ']'] = $tf;
                }
            }
        }

        $formatted = array();
        foreach ($failedEmbedCodes as $embed) {
            if (isset($fileMap[$embed])) {
                $file = $fileMap[$embed];
                $url = self::getTelegramChatFileUrl($file);
                $name = is_object($file)
                    ? (!empty($file->upload_name) ? $file->upload_name : ($file->name . (!empty($file->extension) ? '.' . $file->extension : '')))
                    : (!empty($file['upload_name']) ? $file['upload_name'] : ($file['name'] ?? 'File'));
                $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
                $size = self::formatTelegramFileSize(
                    is_object($file)
                        ? ($file->size ?? (is_file($file->file_path_server ?? '') ? filesize($file->file_path_server) : 0))
                        : ($file['size'] ?? 0)
                );
                $icon = self::getTelegramFileIcon($file);
                $formatted[] = "{$icon} <a href=\"{$url}\"><b>{$safeName}</b></a> ({$size})";
            } else {
                $formatted[] = $embed;
            }
        }

        return implode("\n", $formatted);
    }

    public static function sendTelegramChatFile($tchat, $fileData, $caption, $disableNotification = false, $params = array(), $msg = null, $topicContext = array())
    {
        self::$lastTelegramSendData = null;
        $file = is_object($fileData) ? $fileData : ($fileData['file'] ?? null);

        if (!is_object($file)
            || !is_string($file->file_path_server ?? null)
            || !is_file($file->file_path_server)
            || !is_readable($file->file_path_server)) {
            return false;
        }

        $extension = strtolower((string)$file->extension);
        $type = strtolower((string)$file->type);
        $fileSize = (int)($file->size ?? (is_file($file->file_path_server ?? '') ? filesize($file->file_path_server) : 0));
        $method = 'sendDocument';
        $field = 'document';
        $isStickerCandidate = false;
        $isVoiceRecording = false;
        $tempVoiceFile = null;

        if ($extension === 'tgs') {
            $method = 'sendSticker';
            $field = 'sticker';
            $isStickerCandidate = true;
        } elseif ($extension === 'webm' || $type === 'video/webm') {
            if ($fileSize <= 262144 && (preg_match('/^file_\d+\.webm$/i', (string)$file->upload_name) || !empty($caption))) {
                $method = 'sendSticker';
                $field = 'sticker';
                $isStickerCandidate = true;
            } else {
                $method = 'sendVideo';
                $field = 'video';
            }
        } elseif ($extension === 'webp' || $type === 'image/webp') {
            if ($fileSize <= 524288 && preg_match('/^file_\d+\.webp$/i', (string)$file->upload_name)) {
                $method = 'sendSticker';
                $field = 'sticker';
                $isStickerCandidate = true;
            } else {
                $method = 'sendPhoto';
                $field = 'photo';
            }
        } elseif (in_array($extension, array('jpg', 'jpeg', 'png')) || in_array($type, array('image/jpeg', 'image/png'))) {
            $method = 'sendPhoto';
            $field = 'photo';
        } elseif ($extension === 'ogg' || $type === 'audio/ogg') {
            $method = 'sendVoice';
            $field = 'voice';
        } elseif (in_array($extension, array('mp3', 'm4a')) || in_array($type, array('audio/mpeg', 'audio/mp4'))) {
            $method = 'sendAudio';
            $field = 'audio';
            if (self::isWidgetVoiceRecording($file) && self::getVoiceRecordSetting('send_as_voice', true)) {
                $method = 'sendVoice';
                $field = 'voice';
                $isVoiceRecording = true;
            }
        } elseif ($extension === 'mp4' || $type === 'video/mp4') {
            $method = 'sendVideo';
            $field = 'video';
        }

        $multipartFilePath = '';
        $multipartFileField = '';
        $tempUploadDir = null;
        $tempUploadFile = null;
        $fileSize = is_file($file->file_path_server) ? filesize($file->file_path_server) : 0;

        // Telegram Bot API maximum file size for uploads is 50 MB (52,428,800 bytes).
        // Files larger than 50 MB cannot be uploaded via standard Bot API.
        // Attempting to send them by URL fails with [400] Bad Request: failed to get HTTP URL content (Telegram limit for URLs is 20 MB).
        // If file is oversized (> 50 MB), deliver direct clickable download link immediately without doomed Telegram media call.
        if ($fileSize > 52428800) {
            return self::sendTelegramChatFileAsLinkMessage($tchat, $file, $caption, $disableNotification, $params, $msg, $topicContext, 'oversized');
        }

        try {
            $data = array(
                'chat_id' => $tchat->bot->group_chat_id,
                'message_thread_id' => $tchat->tchat_id,
                'parse_mode' => 'HTML'
            );

            $originalFilename = !empty($file->upload_name) ? $file->upload_name : ($file->name . (!empty($file->extension) ? '.' . $file->extension : ''));
            if (!empty($file->extension) && !preg_match('/\\.' . preg_quote($file->extension, '/') . '$/i', $originalFilename)) {
                $originalFilename .= '.' . $file->extension;
            }
            $cleanFilename = preg_replace('/[^\\w\\.\\-\\s\\(\\)\\[\\]]/u', '_', $originalFilename);
            if (empty($cleanFilename) || $cleanFilename === '.' . $file->extension) {
                $cleanFilename = $file->name . (!empty($file->extension) ? '.' . $file->extension : '');
            }
            $tempUploadDir = sys_get_temp_dir() . '/lhc_tg_upload_' . uniqid('', true);
            if (@mkdir($tempUploadDir, 0755, true)) {
                $tempUploadFile = $tempUploadDir . '/' . $cleanFilename;
                if (@copy($file->file_path_server, $tempUploadFile)) {
                    $multipartFilePath = $tempUploadFile;
                    $multipartFileField = $field;
                }
            }
            if (empty($multipartFilePath)) {
                $multipartFilePath = $file->file_path_server;
                $multipartFileField = $field;
            }
            // Voice recorded in the widget: an OGG/Opus copy is what Telegram itself records (waveform, speed, transcription).
            // Without a converter the MP3 goes as a voice message as it is. The LHC file is never changed.
            if ($isVoiceRecording && $tempUploadDir && is_dir($tempUploadDir)) {
                $tempVoiceFile = self::convertVoiceRecording($multipartFilePath, $tempUploadDir);
                if ($tempVoiceFile !== null) {
                    $multipartFilePath = $tempVoiceFile;
                }
            }
            $fileHandle = \Longman\TelegramBot\Request::encodeFile($multipartFilePath);
            if (is_resource($fileHandle)) {
                $data[$field] = $fileHandle;
            } else {
                return self::sendTelegramChatFileAsLinkMessage($tchat, $file, $caption, $disableNotification, $params, $msg, $topicContext, 'unreadable');
            }

            if (!empty($caption) && $method !== 'sendSticker') {
                $data['caption'] = $caption;
            }

            if ($disableNotification) {
                $data['disable_notification'] = true;
            }

            $replyTopicMsgId = is_array($params) ? ($params['reply_to_message_id'] ?? null) : $params;
            if ($replyTopicMsgId !== null && (int)$replyTopicMsgId > 0) {
                $data['reply_parameters'] = array('message_id' => (int)$replyTopicMsgId);
            }

            $sendData = self::sendTelegramRequest($method, $data, $multipartFilePath, $multipartFileField);
            if ($method === 'sendPhoto' && !$sendData->isOk() && (int)$sendData->getErrorCode() === 400
                && in_array($sendData->getDescription(), array('Bad Request: IMAGE_PROCESS_FAILED', 'IMAGE_PROCESS_FAILED'), true)) {
                // Telegram rejected the photo before posting it. Reopen the original bytes as a document.
                unset($data['photo']);
                $data['disable_content_type_detection'] = true;
                $sendData = self::sendTelegramRequest('sendDocument', $data, $multipartFilePath, 'document');
            }

            self::$lastTelegramSendData = $sendData;

            if ($sendData->isOk()) {
                $msgIds = self::getTelegramSendMessageIds($sendData);
                return !empty($msgIds) ? (int)$msgIds[0] : true;
            }

            if ($isVoiceRecording) {
                \erLhcoreClassLog::write(self::redactTelegramBotTokens('SendVoice rejected ['.$sendData->getErrorCode().'] '. $sendData->getDescription() . ', sending as audio'),
                    \ezcLog::SUCCESS_AUDIT,
                    array(
                        'source' => 'lhc',
                        'category' => 'telegram_exception',
                        'line' => __LINE__,
                        'file' => __FILE__,
                        'object_id' => $tchat->id
                    )
                );
                if (isset($data['voice']) && is_resource($data['voice'])) {
                    @fclose($data['voice']);
                }
                unset($data['voice']);
                $audioPath = ($tempUploadFile && file_exists($tempUploadFile)) ? $tempUploadFile : $file->file_path_server;
                $fallbackSendData = self::sendTelegramRequest('sendAudio', $data, $audioPath, 'audio');
                if ($fallbackSendData->isOk()) {
                    self::$lastTelegramSendData = $fallbackSendData;
                    $msgIds = self::getTelegramSendMessageIds($fallbackSendData);
                    return !empty($msgIds) ? (int)$msgIds[0] : true;
                }
            }

            if ($isStickerCandidate) {
                \erLhcoreClassLog::write(self::redactTelegramBotTokens('SendSticker rejected ['.$sendData->getErrorCode().'] '. $sendData->getDescription() . ', retrying fallback'),
                    \ezcLog::SUCCESS_AUDIT,
                    array(
                        'source' => 'lhc',
                        'category' => 'telegram_exception',
                        'line' => __LINE__,
                        'file' => __FILE__,
                        'object_id' => $tchat->id
                    )
                );
                $fallbackMethod = ($extension === 'webm' ? 'sendVideo' : ($extension === 'webp' ? 'sendPhoto' : 'sendDocument'));
                $fallbackField = ($fallbackMethod === 'sendVideo' ? 'video' : ($fallbackMethod === 'sendPhoto' ? 'photo' : 'document'));
                if (isset($data['sticker']) && is_resource($data['sticker'])) {
                    @fclose($data['sticker']);
                }
                unset($data['sticker']);
                if (!empty($caption)) {
                    $data['caption'] = $caption;
                }
                $fallbackSendData = self::sendTelegramRequest($fallbackMethod, $data, $multipartFilePath, $fallbackField);
                if ($fallbackSendData->isOk()) {
                    self::$lastTelegramSendData = $fallbackSendData;
                    $msgIds = self::getTelegramSendMessageIds($fallbackSendData);
                    return !empty($msgIds) ? (int)$msgIds[0] : true;
                }
            }

            \erLhcoreClassLog::write(self::redactTelegramBotTokens('SendFile ['.$sendData->getErrorCode().']'. $sendData->getDescription()),
                \ezcLog::SUCCESS_AUDIT,
                array(
                    'source' => 'lhc',
                    'category' => 'telegram_exception',
                    'line' => __LINE__,
                    'file' => __FILE__,
                    'object_id' => $tchat->id
                )
            );

            // If Telegram rejected media sending (e.g. format/transcoding issue or transient error),
            // deliver as a link message so the operator still receives the file and can download it.
            return self::sendTelegramChatFileAsLinkMessage($tchat, $file, $caption, $disableNotification, $params, $msg, $topicContext, 'api_failed');
        } catch (\Exception $e) {
            \erLhcoreClassLog::write(self::redactTelegramBotTokens('SendFile exception '.$e->getMessage()),
                \ezcLog::SUCCESS_AUDIT,
                array(
                    'source' => 'lhc',
                    'category' => 'telegram_exception',
                    'line' => __LINE__,
                    'file' => __FILE__,
                    'object_id' => $tchat->id
                )
            );

            return self::sendTelegramChatFileAsLinkMessage($tchat, $file, $caption, $disableNotification, $params, $msg, $topicContext, 'exception');
        } finally {
            if ($tempVoiceFile && file_exists($tempVoiceFile)) {
                @unlink($tempVoiceFile);
            }
            if ($tempUploadFile && file_exists($tempUploadFile)) {
                @unlink($tempUploadFile);
            }
            if ($tempUploadDir && is_dir($tempUploadDir)) {
                @rmdir($tempUploadDir);
            }
        }

        return false;
    }

    // Bot option "Disable link previews in topics": text sent to the operators group goes without the link preview
    public static function applyLinkPreviewOption(array $data)
    {
        if (!isset($data['chat_id']) || isset($data['link_preview_options']) || isset($data['disable_web_page_preview'])) {
            return $data;
        }

        // Cached for a minute only: resque workers live long and the option can be switched any time.
        // Without a database (isolated tests) the message goes as it is.
        $groupChatId = (string)$data['chat_id'];
        if (!isset(self::$linkPreviewDisabled[$groupChatId]) || self::$linkPreviewDisabled[$groupChatId]['time'] < time() - 60) {
            try {
                $disabled = \erLhcoreClassModelTelegramBot::getCount(array('filter' => array('group_chat_id' => $groupChatId, 'disable_link_preview' => 1))) > 0;
            } catch (\Throwable $e) {
                $disabled = false;
            }
            self::$linkPreviewDisabled[$groupChatId] = array('time' => time(), 'disabled' => $disabled);
        }

        if (self::$linkPreviewDisabled[$groupChatId]['disabled']) {
            $data['link_preview_options'] = array('is_disabled' => true);
        }

        return $data;
    }

    // The widget uploads a recorded voice message as «record.mp3» (VoiceMessage.js)
    public static function isWidgetVoiceRecording($file)
    {
        $extension = strtolower((string)$file->extension);
        $type = strtolower((string)$file->type);
        return (string)$file->upload_name === 'record.mp3' && ($extension === 'mp3' || $type === 'audio/mpeg');
    }

    public static function getVoiceRecordSetting($key, $default)
    {
        $settings = \erLhcoreClassModule::getExtensionInstance('erLhcoreClassExtensionLhctelegram')->settings;
        return (isset($settings['voice_record']) && is_array($settings['voice_record']) && array_key_exists($key, $settings['voice_record'])) ? $settings['voice_record'][$key] : $default;
    }

    // Converts a widget voice recording with settings voice_record.convert_command ({file_orig}, {file_dest}).
    // Returns the converted file in $dir or null (no command, converter missing or failed).
    public static function convertVoiceRecording($sourcePath, $dir)
    {
        $command = (string)self::getVoiceRecordSetting('convert_command', '');
        if ($command === '' || !is_file($sourcePath)) {
            return null;
        }
        $destination = $dir . '/voice.ogg';
        $cmd = str_replace(array('{file_orig}', '{file_dest}'), array(escapeshellarg($sourcePath), escapeshellarg($destination)), $command);
        $output = array();
        $exitCode = 1;
        @exec($cmd . ' 2>&1', $output, $exitCode);
        if ($exitCode === 0 && is_file($destination) && filesize($destination) > 0) {
            return $destination;
        }
        if (is_file($destination)) {
            @unlink($destination);
        }
        \erLhcoreClassLog::write('Voice recording conversion failed [' . $exitCode . '] ' . mb_substr(implode(' ', $output), 0, 300),
            \ezcLog::SUCCESS_AUDIT,
            array(
                'source' => 'lhc',
                'category' => 'telegram_exception',
                'line' => __LINE__,
                'file' => __FILE__,
                'object_id' => 0
            )
        );
        return null;
    }

    public static function sendTelegramRequest($method, array $data, $multipartFilePath = '', $multipartFileField = '')
    {
        if ($method === 'sendMessage') {
            $data = self::applyLinkPreviewOption($data);
        }

        $multipartFilePath = (string)$multipartFilePath;
        $multipartFileField = (string)$multipartFileField;
        $allowMessageSplit = ($method === 'sendMessage' && $multipartFilePath === '' && $multipartFileField === '');
        self::$lastTelegramSendResponses = array();

        if ($multipartFilePath !== '' && $multipartFileField !== '' && (!isset($data[$multipartFileField]) || !is_resource($data[$multipartFileField])) && file_exists($multipartFilePath)) {
            $fileHandle = \Longman\TelegramBot\Request::encodeFile($multipartFilePath);
            if (is_resource($fileHandle)) {
                $data[$multipartFileField] = $fileHandle;
            }
        }

        try {
            $sendData = self::sendTelegramRequestOnce($method, $data, $allowMessageSplit);
        } catch (\Throwable $e) {
            self::closeTelegramResources($data);
            self::$lastTelegramSendResponses = array();
            \erLhcoreClassLog::write(self::redactTelegramBotTokens('Telegram request exception ' . $e->getMessage()), \ezcLog::SUCCESS_AUDIT, array('source' => 'lhc', 'category' => 'telegram_exception', 'line' => __LINE__, 'file' => __FILE__));
            return new \Longman\TelegramBot\Entities\ServerResponse(array('ok' => false, 'error_code' => 500, 'description' => 'Telegram request failed'));
        }

        if (!$allowMessageSplit && self::hasTelegramStaleReplyResponse($sendData) && isset($data['reply_parameters'])) {
            unset($data['reply_parameters']);
            try {
                if ($multipartFilePath !== '' && $multipartFileField !== '') {
                    if (isset($data[$multipartFileField]) && is_resource($data[$multipartFileField])) {
                        @fclose($data[$multipartFileField]);
                    }
                    $data[$multipartFileField] = \Longman\TelegramBot\Request::encodeFile($multipartFilePath);
                } else {
                    self::rewindTelegramResources($data);
                }
                $sendData = self::sendTelegramRequestOnce($method, $data, $allowMessageSplit);
            } catch (\Throwable $e) {
                self::closeTelegramResources($data);
                self::$lastTelegramSendResponses = array();
                \erLhcoreClassLog::write(self::redactTelegramBotTokens('Telegram reply fallback exception ' . $e->getMessage()), \ezcLog::SUCCESS_AUDIT, array('source' => 'lhc', 'category' => 'telegram_exception', 'line' => __LINE__, 'file' => __FILE__));
                return new \Longman\TelegramBot\Entities\ServerResponse(array('ok' => false, 'error_code' => 500, 'description' => 'Telegram reply fallback failed'));
            }
        }

        self::closeTelegramResources($data);
        return $sendData;
    }

    public static function sendTelegramRequestOnce($method, array &$data, $allowMessageSplit = false)
    {
        self::rewindTelegramResources($data);

        if ($method === 'sendMessage' && $allowMessageSplit) {
            return self::sendTelegramMessageWithSplit($data);
        }

        if ($method === 'sendMessage') {
            $data = self::applyLinkPreviewOption($data);
        }

        $sendData = \Longman\TelegramBot\Request::send($method, $data);
        self::$lastTelegramSendResponses = array($sendData);
        return $sendData;
    }

    public static function sendTelegramMessageWithSplit(array &$data, $msg = null, $tchat = null, $topicContext = array())
    {
        // Bot replies come here directly, not through sendTelegramRequest()
        $data = self::applyLinkPreviewOption($data);

        $responses = array();
        $lastResponse = null;

        $chunks = self::getTelegramMessageChunks($data);
        $namespace = self::getTelegramTopicNamespaceFromContext($topicContext);
        $saved = $msg !== null ? ($msg->meta_msg_array['tg_topic_msg_contexts'][$namespace]['map'] ?? []) : [];
        foreach ($chunks as $index => $chunkData) {
            $sentPart = false;
            foreach ($saved as $part) {
                if (($part['kind'] ?? '') === 'text-part' && isset($part['part_index']) && (int)$part['part_index'] === $index && ($part['text'] ?? '') === $chunkData['text']) {
                    $sentPart = true;
                    break;
                }
            }
            if ($sentPart) continue;
            $response = \Longman\TelegramBot\Request::sendMessage($chunkData);
            if (self::shouldRetryTelegramWithoutReply($response) && isset($chunkData['reply_parameters'])) {
                unset($chunkData['reply_parameters']);
                $response = \Longman\TelegramBot\Request::sendMessage($chunkData);
            }
            $responses[] = $response;
            $lastResponse = $response;
            if (!$response->isOk()) break;
            if ($msg !== null) {
                self::saveTelegramTopicMessageIds($msg, $response, [
                    'text' => $chunkData['text'] ?? '',
                    'kind' => $index === count($chunks) - 1 ? 'text' : 'text-part',
                    'part_index' => $index
                ], $topicContext);
            }
        }
        self::$lastTelegramSendResponses = $responses;

        return $lastResponse !== null ? $lastResponse : \Longman\TelegramBot\Request::sendMessage($data);
    }

    public static function getTelegramMessageChunks(array $data)
    {
        $text = isset($data['text']) ? (string)$data['text'] : '';
        $parseMode = isset($data['parse_mode']) ? strtoupper((string)$data['parse_mode']) : '';
        $limit = 4000;

        if ($parseMode === 'HTML') {
            $plainText = preg_replace('/^((?:🤖|👤)\\s*\\[[^\\]]+\\]:\\s*(?:<i>)?)(.*?)((?:<\\/i>)?)$/su', '$2', $text);
            $prefix = '';
            $suffix = '';
            if (preg_match('/^((?:🤖|👤)\\s*\\[[^\\]]+\\]:\\s*(?:<i>)?)(.*?)((?:<\\/i>)?)$/su', $text, $matches)) {
                $prefix = $matches[1];
                $suffix = $matches[3];
            }

            if (self::getTelegramTextLength(\erLhcoreClassExtensionLhctelegram::escapeTelegramHtmlText($plainText)) <= 4096) {
                return array($data);
            }

            $chunks = self::splitTelegramHtmlText($plainText, $limit);
            $result = array();
            foreach ($chunks as $index => $chunk) {
                $chunkData = $data;
                $chunkData['text'] = ($index === 0 ? $prefix : '') . \erLhcoreClassExtensionLhctelegram::escapeTelegramHtmlText($chunk) . ($index === count($chunks) - 1 ? $suffix : '');
                if ($index > 0) {
                    unset($chunkData['reply_parameters']);
                }
                $result[] = $chunkData;
            }
            return !empty($result) ? $result : array($data);
        }

        if (self::getTelegramTextLength($text) <= 4096) {
            return array($data);
        }

        $chunks = self::splitTelegramText($text, $limit);
        $result = array();
        foreach ($chunks as $index => $chunk) {
            $chunkData = $data;
            $chunkData['text'] = $chunk;
            if ($index > 0) {
                unset($chunkData['reply_parameters']);
            }
            $result[] = $chunkData;
        }

        return !empty($result) ? $result : array($data);
    }

    public static function splitTelegramHtmlText($text, $limit = 4000)
    {
        $chars = preg_split('//u', (string)$text, -1, PREG_SPLIT_NO_EMPTY);
        return is_array($chars) ? self::splitTelegramCharacters($chars, $limit, true) : array((string)$text);
    }

    public static function splitTelegramText($text, $limit = 4000)
    {
        $chars = preg_split('//u', (string)$text, -1, PREG_SPLIT_NO_EMPTY);
        return is_array($chars) ? self::splitTelegramCharacters($chars, $limit, false) : array((string)$text);
    }

    public static function splitTelegramCharacters(array $chars, $limit, $escape)
    {
        $chunks = array();
        $current = '';
        $currentLength = 0;

        foreach ($chars as $char) {
            $value = $escape ? \erLhcoreClassExtensionLhctelegram::escapeTelegramHtmlText($char) : $char;
            $charLength = self::getTelegramTextLength($value);

            if ($currentLength + $charLength > $limit && $current !== '') {
                $chunks[] = $current;
                $current = '';
                $currentLength = 0;
            }

            $current .= $char;
            $currentLength += $charLength;
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return !empty($chunks) ? $chunks : array('');
    }

    public static function getTelegramTextLength($text)
    {
        $text = (string)$text;
        if (function_exists('mb_convert_encoding')) {
            return (int)(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) / 2);
        }

        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    public static function getTelegramTextSlice($text, $offset, $length)
    {
        return function_exists('mb_substr')
            ? mb_substr((string)$text, (int)$offset, (int)$length, 'UTF-8')
            : substr((string)$text, (int)$offset, (int)$length);
    }

    public static function rewindTelegramResources(array &$data)
    {
        foreach ($data as &$value) {
            if (is_resource($value)) {
                @rewind($value);
            }
        }
        unset($value);
    }

    public static function closeTelegramResources(array &$data)
    {
        foreach ($data as &$value) {
            if (is_resource($value)) {
                @fclose($value);
            }
        }
        unset($value);
    }

    public static function shouldRetryTelegramWithoutReply($sendData)
    {
        if (!is_object($sendData) || $sendData->isOk() || (int)$sendData->getErrorCode() !== 400) {
            return false;
        }

        $description = strtolower((string)$sendData->getDescription());
        foreach (array('message to be replied not found', 'reply message not found', 'message_id_invalid', "message can't be replied", 'message cannot be replied') as $needle) {
            if (strpos($description, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * The topic of the chat was deleted in Telegram (an operator removed it): forget it and post the chat again
     * into a new topic (chatStarted creates it and sends the chat card with all messages, the new one included).
     * Without $sendData the responses of the last request (e.g. a file) are checked.
     */
    public static function reopenDeletedTopic($tchat, $chat, $sendData = null)
    {
        $isDeleted = $sendData !== null && self::isTelegramTopicUnavailable($sendData);
        if (!$isDeleted && $sendData === null) {
            foreach (self::$lastTelegramSendResponses as $response) {
                if (self::isTelegramTopicUnavailable($response)) {
                    $isDeleted = true;
                    break;
                }
            }
        }

        if (!$isDeleted || !($chat instanceof \erLhcoreClassModelChat)) {
            return false;
        }

        $tchat->tchat_id = 0;
        $tchat->updateThis(['update' => ['tchat_id']]);

        self::chatStarted(['chat' => $chat]);
        return true;
    }

    public static function isTelegramTopicUnavailable($sendData)
    {
        if (!is_object($sendData) || $sendData->isOk() || (int)$sendData->getErrorCode() !== 400) {
            return false;
        }

        $description = strtolower((string)$sendData->getDescription());
        return strpos($description, 'message thread not found') !== false
            || strpos($description, 'topic_deleted') !== false
            || strpos($description, 'thread not found') !== false;
    }

    public static function hasTelegramStaleReplyResponse($sendData)
    {
        if (self::shouldRetryTelegramWithoutReply($sendData)) {
            return true;
        }

        foreach (self::$lastTelegramSendResponses as $response) {
            if (self::shouldRetryTelegramWithoutReply($response)) {
                return true;
            }
        }

        return false;
    }

    public static function getTelegramSendMessageIds($sendData)
    {
        $responses = (!empty(self::$lastTelegramSendResponses) && in_array($sendData, self::$lastTelegramSendResponses, true))
            ? self::$lastTelegramSendResponses
            : array($sendData);
        $messageIds = array();

        foreach ($responses as $response) {
            if (is_object($response) && method_exists($response, 'isOk') && $response->isOk()) {
                $result = is_callable(array($response, 'getResult')) ? $response->getResult() : (method_exists($response, 'getProperty') ? $response->getProperty('result') : null);
                $msgId = 0;
                if (is_object($result)) {
                    if (is_callable(array($result, 'getMessageId'))) {
                        $msgId = (int)$result->getMessageId();
                    } elseif (method_exists($result, 'getProperty')) {
                        $msgId = (int)$result->getProperty('message_id');
                    }
                } elseif (is_array($result) && isset($result['message_id'])) {
                    $msgId = (int)$result['message_id'];
                }
                if ($msgId > 0) {
                    $messageIds[] = $msgId;
                }
            }
        }

        return array_values(array_unique($messageIds));
    }

    public static function saveTelegramTopicMessageIds($msg, $sendData, $messageData = array(), $topicContext = array())
    {
        foreach (self::getTelegramSendMessageIds($sendData) as $topicMsgId) {
            self::saveTopicMsgId($msg, $topicMsgId, $messageData, $topicContext);
        }
    }

    public static function saveTopicMsgId($msg, $topicMsgId, $messageData = array(), $topicContext = array())
    {
        if (!($msg instanceof \erLhcoreClassModelmsg) || !(int)$topicMsgId || $msg->id <= 0) {
            return;
        }

        $db = \ezcDbInstance::get();
        $startedTransaction = method_exists($db, 'inTransaction') && !$db->inTransaction();
        if ($startedTransaction) {
            $db->beginTransaction();
        }

        try {
            $select = $db->prepare('SELECT meta_msg FROM lh_msg WHERE id = :id FOR UPDATE');
            $select->bindValue(':id', (int)$msg->id, \PDO::PARAM_INT);
            $select->execute();
            $row = $select->fetch(\PDO::FETCH_ASSOC);

            $meta = array();
            if (is_array($row) && isset($row['meta_msg']) && $row['meta_msg'] !== '') {
                $decoded = json_decode($row['meta_msg'], true);
                if (is_array($decoded)) {
                    $meta = $decoded;
                }
            }
            if (empty($meta) && is_array($msg->meta_msg_array)) {
                $meta = $msg->meta_msg_array;
            }

            $topicMsgIds = isset($meta['tg_topic_msg_ids']) && is_array($meta['tg_topic_msg_ids']) ? array_map('intval', $meta['tg_topic_msg_ids']) : array();
            $topicMsgIds[] = (int)$topicMsgId;
            $topicMsgIds = array_values(array_unique(array_filter($topicMsgIds, function ($id) { return (int)$id > 0; })));
            $meta['tg_topic_msg_ids'] = $topicMsgIds;
            $meta['tg_topic_msg_id'] = (int)$topicMsgId;

            $topicMap = isset($meta['tg_topic_msg_map']) && is_array($meta['tg_topic_msg_map']) ? $meta['tg_topic_msg_map'] : array();
            $entry = array();
            foreach (array('text', 'caption', 'embed', 'kind', 'part_index') as $key) {
                if (isset($messageData[$key]) && is_scalar($messageData[$key])) {
                    $entry[$key] = (string)$messageData[$key];
                }
            }
            if (isset($messageData['file_id']) && (int)$messageData['file_id'] > 0) {
                $entry['file_id'] = (int)$messageData['file_id'];
            }
            if (isset($messageData['security_hash']) && is_scalar($messageData['security_hash'])) {
                $entry['security_hash'] = (string)$messageData['security_hash'];
            }
            $mapKey = (string)(int)$topicMsgId;
            if (!isset($topicMap[$mapKey]) || !is_array($topicMap[$mapKey])) {
                $topicMap[$mapKey] = array();
            }
            if (!empty($entry)) {
                $topicMap[$mapKey] = array_merge($topicMap[$mapKey], $entry);
            }
            $meta['tg_topic_msg_map'] = $topicMap;

            $namespace = self::getTelegramTopicNamespaceFromContext($topicContext);
            if ($namespace !== null) {
                if (!isset($meta['tg_topic_msg_contexts']) || !is_array($meta['tg_topic_msg_contexts'])) {
                    $meta['tg_topic_msg_contexts'] = array();
                }
                if (!isset($meta['tg_topic_msg_contexts'][$namespace]) || !is_array($meta['tg_topic_msg_contexts'][$namespace])) {
                    $meta['tg_topic_msg_contexts'][$namespace] = array(
                        'ids' => array(),
                        'latest_id' => 0,
                        'bot_id' => $topicContext['bot_id'] ?? 0,
                        'group_chat_id' => $topicContext['group_chat_id'] ?? '',
                        'map' => array()
                    );
                }
                if (!empty($topicContext['thread_id'])) {
                    $entry['thread_id'] = (int)$topicContext['thread_id'];
                }
                $context = &$meta['tg_topic_msg_contexts'][$namespace];
                $contextIds = isset($context['ids']) && is_array($context['ids']) ? array_map('intval', $context['ids']) : array();
                $contextIds[] = (int)$topicMsgId;
                $context['ids'] = array_values(array_unique(array_filter($contextIds, function ($id) { return (int)$id > 0; })));
                $context['latest_id'] = (int)$topicMsgId;
                if (!isset($context['map']) || !is_array($context['map'])) {
                    $context['map'] = array();
                }
                if (!isset($context['map'][$mapKey]) || !is_array($context['map'][$mapKey])) {
                    $context['map'][$mapKey] = array();
                }
                if (!empty($entry)) {
                    $context['map'][$mapKey] = array_merge($context['map'][$mapKey], $entry);
                }
                unset($context);
            }

            $encoded = json_encode($meta);
            $msg->meta_msg = $encoded;
            $msg->meta_msg_array = $meta;

            $update = $db->prepare('UPDATE lh_msg SET meta_msg = :meta_msg WHERE id = :id');
            $update->bindValue(':meta_msg', $encoded, \PDO::PARAM_STR);
            $update->bindValue(':id', (int)$msg->id, \PDO::PARAM_INT);
            $update->execute();

            if ($startedTransaction) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTransaction) {
                $db->rollback();
            }
        }
    }

    public static function saveTelegramFileTopicMsgId($msg, $topicMsgId, $telegramFile, $caption = '', $topicContext = array())
    {
        if (!($msg instanceof \erLhcoreClassModelmsg) || !(int)$topicMsgId) {
            return;
        }

        $file = is_array($telegramFile) ? ($telegramFile['file'] ?? null) : null;
        $embed = is_array($telegramFile) ? ($telegramFile['embed'] ?? '') : '';

        self::saveTopicMsgId($msg, $topicMsgId, array(
            'caption' => (string)$caption,
            'embed' => (string)$embed,
            'file_id' => is_object($file) ? (int)$file->id : 0,
            'security_hash' => is_object($file) ? (string)$file->security_hash : '',
            'kind' => 'file'
        ), $topicContext);
    }

    public static function getTelegramTopicContextForChat($tchat)
    {
        if (!is_object($tchat) || !isset($tchat->bot_id) || !is_object($tchat->bot)) {
            return array();
        }

        $context = [
            'bot_id' => (int)$tchat->bot_id,
            'group_chat_id' => (string)$tchat->bot->group_chat_id
        ];
        if (!empty($tchat->tchat_id)) {
            $context['thread_id'] = (int)$tchat->tchat_id;
        }
        return $context;
    }

    public static function getTelegramTopicNamespaceFromContext($topicContext)
    {
        if (!is_array($topicContext)) {
            return '';
        }

        $botId = isset($topicContext['bot_id']) ? (int)$topicContext['bot_id'] : 0;
        $groupChatId = isset($topicContext['group_chat_id']) ? (string)$topicContext['group_chat_id'] : '';

        return \erLhcoreClassExtensionLhctelegram::getTelegramTopicNamespace($botId, $groupChatId);
    }

    public static function getStoredTopicMessageId($msg, $preferredId = null, $topicContext = array())
    {
        if (!($msg instanceof \erLhcoreClassModelmsg)) {
            return null;
        }

        $meta = is_array($msg->meta_msg_array) ? $msg->meta_msg_array : array();
        if (empty($meta) && isset($msg->meta_msg) && is_string($msg->meta_msg) && $msg->meta_msg !== '') {
            $decoded = json_decode($msg->meta_msg, true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }

        $namespace = self::getTelegramTopicNamespaceFromContext($topicContext);
        if ($namespace !== null && isset($meta['tg_topic_msg_contexts'][$namespace]) && is_array($meta['tg_topic_msg_contexts'][$namespace])) {
            $context = $meta['tg_topic_msg_contexts'][$namespace];
            $contextIds = isset($context['ids']) && is_array($context['ids']) ? array_filter(array_map('intval', $context['ids'])) : array();
            $knownContextIds = array_fill_keys($contextIds, true);

            if ($preferredId !== null && isset($knownContextIds[(int)$preferredId])) {
                return (int)$preferredId;
            }
            if (isset($context['latest_id']) && (int)$context['latest_id'] > 0) {
                return (int)$context['latest_id'];
            }
            if (!empty($contextIds)) {
                return (int)end($contextIds);
            }
        }

        if (!empty($topicContext['bot_id']) && !empty($meta['tg_topic_msg_contexts'])) {
            return null;
        }

        $knownIds = array();
        if (isset($meta['tg_topic_msg_ids']) && is_array($meta['tg_topic_msg_ids'])) {
            foreach ($meta['tg_topic_msg_ids'] as $id) {
                if ((int)$id > 0) {
                    $knownIds[(int)$id] = true;
                }
            }
        }
        if (isset($meta['tg_topic_msg_map']) && is_array($meta['tg_topic_msg_map'])) {
            foreach (array_keys($meta['tg_topic_msg_map']) as $id) {
                if ((int)$id > 0) {
                    $knownIds[(int)$id] = true;
                }
            }
        }

        if ($preferredId !== null && isset($knownIds[(int)$preferredId])) {
            return (int)$preferredId;
        }
        if (isset($meta['tg_topic_msg_id']) && (int)$meta['tg_topic_msg_id'] > 0) {
            return (int)$meta['tg_topic_msg_id'];
        }
        if (!empty($knownIds)) {
            return (int)array_key_last($knownIds);
        }

        return null;
    }

    public static function isTopicMessageAlreadySent($msg, $topicContext = array())
    {
        if (!($msg instanceof \erLhcoreClassModelmsg) || (int)$msg->id <= 0) {
            return false;
        }

        $db = \ezcDbInstance::get();
        $select = $db->prepare('SELECT meta_msg FROM lh_msg WHERE id = :id');
        $select->bindValue(':id', (int)$msg->id, \PDO::PARAM_INT);
        $select->execute();
        $row = $select->fetch(\PDO::FETCH_ASSOC);

        if (is_array($row) && isset($row['meta_msg']) && $row['meta_msg'] !== '') {
            $decoded = json_decode($row['meta_msg'], true);
            if (is_array($decoded)) {
                $msg->meta_msg = $row['meta_msg'];
                $msg->meta_msg_array = $decoded;
            }
        }

        $namespace = self::getTelegramTopicNamespaceFromContext($topicContext);
        $parts = $msg->meta_msg_array['tg_topic_msg_contexts'][$namespace]['map'] ?? [];
        $partial = false;
        $complete = false;
        foreach ($parts as $part) {
            $partial = $partial || ($part['kind'] ?? '') === 'text-part';
            $complete = $complete || ($part['kind'] ?? '') === 'text';
        }
        if ($partial && !$complete) return false;

        $storedId = self::getStoredTopicMessageId($msg, null, $topicContext);
        return ($storedId !== null && (int)$storedId > 0);
    }

    public static function acquireTelegramMessageLock($msgId, $namespace, $timeout = 5)
    {
        if ((int)$msgId <= 0) {
            return true;
        }
        $lockKey = 'tg_msg_send_' . (int)$msgId . '_' . md5((string)$namespace);
        try {
            $db = \ezcDbInstance::get();
            $stmt = $db->prepare('SELECT GET_LOCK(:lock_key, :timeout)');
            $stmt->bindValue(':lock_key', $lockKey, \PDO::PARAM_STR);
            $stmt->bindValue(':timeout', (int)$timeout, \PDO::PARAM_INT);
            $stmt->execute();
            return (int)$stmt->fetchColumn() === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function releaseTelegramMessageLock($msgId, $namespace)
    {
        if ((int)$msgId <= 0) {
            return;
        }
        $lockKey = 'tg_msg_send_' . (int)$msgId . '_' . md5((string)$namespace);
        try {
            $db = \ezcDbInstance::get();
            $stmt = $db->prepare('SELECT RELEASE_LOCK(:lock_key)');
            $stmt->bindValue(':lock_key', $lockKey, \PDO::PARAM_STR);
            $stmt->execute();
        } catch (\Throwable $e) {
            // Ignore
        }
    }

    // Chat text is stored raw: <, > and & are escaped before links and quotes become Telegram HTML,
    // otherwise Telegram rejects the whole message ("can't parse entities")
    public static function formatTelegramMessageText($messageText)
    {
        $formatted = \erLhcoreClassBBCodePlain::make_clickable(self::escapeTelegramHtml($messageText), array('sender' => 0));
        return preg_replace('#\[quote(?:="?[^"\]]*"?)?\](.*?)\[/quote\]#is', '<blockquote>$1</blockquote>', $formatted);
    }

    public static function escapeTelegramHtml($text)
    {
        return htmlspecialchars((string)$text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    // Who wrote a chat message, as the topic shows it: «🤖 [bot name]:» or «👤 [visitor nick]:»
    public static function getTopicSenderPrefix($msg, $chat)
    {
        if ((int)($msg->user_id ?? 0) === -2
            && ($msg->meta_msg_array['content']['attr_options']['ignore_rest_api'] ?? false) === true
            && preg_match('/\A⚠️ \*\*(?:MAX не подтвердил доставку сообщения|Сообщение не доставлено в (?:MAX|Telegram))\.\*\*\R/u', $msg->msg ?? '')) {
            return '📭 [Доставка LHC]:';
        }
        if ($msg->name_support != '') {
            return '🤖 [' . self::escapeTelegramHtml($msg->name_support) . ']:';
        }

        return '👤 [' . \erLhcoreClassBBCodePlain::make_clickable(self::escapeTelegramHtml($chat->nick), array('sender' => 0)) . ']:';
    }

    // One chat message as a topic line: sender prefix and the text, bot answers in italics
    public static function formatTopicLine($msg, $chat, $messageText)
    {
        $text = self::formatTelegramMessageText($messageText);
        $line = trim(self::getTopicSenderPrefix($msg, $chat) . ' ' . ($msg->name_support != '' ? '<i>' . $text . '</i>' : $text));
        if (!class_exists('SmartdiagContactHandoffWebhook', false)) return $line;
        $source = \SmartdiagContactHandoffWebhook::forOperatorMessage($msg, $chat);
        if (!$source || (!empty($source['first']) && $source['page'] === $chat->referrer && $source['ip'] === $chat->ip)) {
            return $line;
        }
        $page = self::contactPageLink($source['page'], $source['title']);
        if ($page === '') return $line;
        return $line . "\n📄 Страница при переходе: " . $page . "\nIP при переходе: <code>" .
            htmlspecialchars((string)$source['ip'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>';
    }

    /**
     * Posts one chat message into the chat topic: its text, or its files with the text as the first caption.
     * Files Telegram did not take are listed as download links; topic message ids are stored on the message.
     * $replyTopicMsgId — topic message to reply to; null takes the reply/quote of the message itself.
     * Returns false when the topic was deleted in Telegram and the chat was posted again into a new one:
     * that repost already contains this message, the caller stops.
     */
    public static function forwardMessageToTopic($tchat, $chat, $msg, $topicContext, $replyTopicMsgId = null)
    {
        if ($replyTopicMsgId === null) {
            $replyTopicMsgId = self::getTopicReplyId($msg, $chat->id, $topicContext);
        }

        $silent = $chat->status == \erLhcoreClassModelChat::STATUS_BOT_CHAT;
        $telegramFiles = self::getTelegramMessageFiles($msg);
        $messageText = self::stripTelegramFileEmbeds($msg->msg);
        $prefix = self::getTopicSenderPrefix($msg, $chat);

        if ($messageText !== '' && empty($telegramFiles)) {
            $data = [
                'chat_id' => $tchat->bot->group_chat_id,
                'message_thread_id' => $tchat->tchat_id,
                'parse_mode' => 'HTML',
                'text' => self::formatTopicLine($msg, $chat, $messageText)
            ];

            if ($silent) {
                $data['disable_notification'] = true;
            }

            if ($replyTopicMsgId !== null && (int)$replyTopicMsgId > 0) {
                $data['reply_parameters'] = array('message_id' => (int)$replyTopicMsgId);
            }

            $sendData = self::sendTelegramMessageWithSplit($data, $msg, $tchat, $topicContext);

            if (!$sendData->isOk()) {
                if (self::deferRateLimit($sendData, $tchat, $chat, 'messages')) {
                    return false;
                }
                // Topic deleted in Telegram ("message thread not found" / TOPIC_DELETED): post the chat into a new one
                if (self::reopenDeletedTopic($tchat, $chat, $sendData)) {
                    return false;
                }
                self::logTopicError('sendMessage [' . $sendData->getErrorCode() . '] ' . $sendData->getDescription(), $chat->id);
                return false;
            }

            return true;
        }

        $failedEmbedCodes = array();
        foreach ($telegramFiles as $index => $telegramFile) {
            $caption = self::getTelegramFileCaption($msg, $chat, $telegramFile['file'], $index === 0 ? $messageText : '');
            $sentFileMsgId = self::sendTelegramChatFile($tchat, $telegramFile, $caption, $silent, $replyTopicMsgId, $msg, $topicContext);
            if ($sentFileMsgId === false) {
                $failedEmbedCodes[] = $telegramFile['embed'];
            } elseif (is_int($sentFileMsgId)) {
                self::saveTelegramFileTopicMsgId($msg, $sentFileMsgId, $telegramFile, $caption, $topicContext);
            }
        }

        if (!empty($failedEmbedCodes)) {
            if (self::reopenDeletedTopic($tchat, $chat)) {
                return false;
            }

            $fallback = array(
                'chat_id' => $tchat->bot->group_chat_id,
                'message_thread_id' => $tchat->tchat_id,
                'parse_mode' => 'HTML',
                'text' => trim($prefix . "\n" . self::formatFailedTelegramFiles($failedEmbedCodes, $telegramFiles))
            );
            if ((int)$replyTopicMsgId > 0) {
                $fallback['reply_parameters'] = ['message_id' => (int)$replyTopicMsgId];
            }
            $response = self::sendTelegramMessageWithSplit($fallback, $msg, $tchat, $topicContext);
            if (!$response->isOk()) {
                self::logTopicError('File fallback failed: ' . $response->getDescription(), $chat->id);
                return false;
            }
        }

        return true;
    }

    private static function redactTelegramBotTokens($message)
    {
        // Telegram puts the credential in the path, also included in cURL and file-download errors.
        return preg_replace('~[0-9]+(?::|%(?:25)*3a)[a-z0-9_-]{20,}~i', '[redacted]', (string)$message);
    }

    public static function logTopicError($text, $chatId)
    {
        \erLhcoreClassLog::write(self::redactTelegramBotTokens($text),
            \ezcLog::SUCCESS_AUDIT,
            array(
                'source' => 'lhc',
                'category' => 'telegram_exception',
                'line' => __LINE__,
                'file' => __FILE__,
                'object_id' => $chatId
            )
        );
    }

    public static function getTopicReplyId($msg, $chatId, $topicContext = array())
    {
        if (!($msg instanceof \erLhcoreClassModelmsg)) {
            return null;
        }

        $meta = is_array($msg->meta_msg_array) ? $msg->meta_msg_array : array();
        if (empty($meta) && !empty($msg->meta_msg)) {
            $decoded = json_decode($msg->meta_msg, true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }

        if (isset($meta['content']['reply_to']['db_msg_id']) && (int)$meta['content']['reply_to']['db_msg_id'] > 0) {
            $targetMsg = \erLhcoreClassModelmsg::fetch((int)$meta['content']['reply_to']['db_msg_id']);
            if ($targetMsg instanceof \erLhcoreClassModelmsg && (int)$targetMsg->chat_id === (int)$chatId) {
                $preferredId = $meta['content']['reply_to']['telegram_message_id'] ?? ($meta['content']['reply_to']['tg_topic_msg_id'] ?? null);
                $resolvedId = self::getStoredTopicMessageId($targetMsg, $preferredId, $topicContext);
                if ($resolvedId !== null) {
                    return $resolvedId;
                }
            }
        }

        if (isset($meta['content']['reply_to']['telegram_message_id']) && (int)$meta['content']['reply_to']['telegram_message_id'] > 0) {
            return (int)$meta['content']['reply_to']['telegram_message_id'];
        }

        if (isset($meta['content']['reply_to']['tg_topic_msg_id']) && (int)$meta['content']['reply_to']['tg_topic_msg_id'] > 0) {
            return (int)$meta['content']['reply_to']['tg_topic_msg_id'];
        }

        if (isset($meta['content']['reply_to']['iwh_msg_id']) && $meta['content']['reply_to']['iwh_msg_id'] != '') {
            $iwhId = (string)$meta['content']['reply_to']['iwh_msg_id'];
            $quoted = \ezcDbInstance::get()->quote($iwhId);
            $targetMsg = \erLhcoreClassModelmsg::findOne([
                'filter' => ['chat_id' => $chatId],
                'customfilter' => ["JSON_VALID(meta_msg) AND BINARY JSON_UNQUOTE(JSON_EXTRACT(meta_msg,'$.iwh_msg_id')) = $quoted"]
            ]);
            if ($targetMsg instanceof \erLhcoreClassModelmsg && (int)$targetMsg->chat_id === (int)$chatId) {
                $resolvedId = self::getStoredTopicMessageId($targetMsg, null, $topicContext);
                if ($resolvedId !== null) {
                    return $resolvedId;
                }
            }
            if (!empty($topicContext['thread_id'])) {
                $target = TelegramReplyHistory::find($chatId, $topicContext, $iwhId);
                if ($target !== null) {
                    return $target['topic_id'];
                }
            }
        }

        if (isset($meta['content']['quote']['id']) && (int)$meta['content']['quote']['id'] > 0) {
            $targetMsg = \erLhcoreClassModelmsg::fetch((int)$meta['content']['quote']['id']);
            if ($targetMsg instanceof \erLhcoreClassModelmsg && (int)$targetMsg->chat_id === (int)$chatId) {
                $resolvedId = self::getStoredTopicMessageId($targetMsg, null, $topicContext);
                if ($resolvedId !== null) {
                    return $resolvedId;
                }
            }
        }

        if (preg_match('#\[quote="?([0-9]+)"?\]#is', (string)$msg->msg, $m)) {
            $targetMsg = \erLhcoreClassModelmsg::fetch((int)$m[1]);
            if ($targetMsg instanceof \erLhcoreClassModelmsg && (int)$targetMsg->chat_id === (int)$chatId) {
                $resolvedId = self::getStoredTopicMessageId($targetMsg, null, $topicContext);
                if ($resolvedId !== null) {
                    return $resolvedId;
                }
            }
        }

        return null;
    }

    public static function getTopicMessageId($msg, $chatId, $topicContext = array())
    {
        if (!($msg instanceof \erLhcoreClassModelmsg) || (int)$msg->chat_id !== (int)$chatId) {
            return null;
        }

        return self::getStoredTopicMessageId($msg, null, $topicContext);
    }

    /**
     * The visitor pressed the same messenger button twice (double tap, or the update was delivered again):
     * same incoming message id and text as the previous visitor message. The bot ignores the repeat,
     * so the operator topic does not need it either.
     */
    public static function isRepeatedButtonPress($msg)
    {
        $incomingId = $msg->meta_msg_array['iwh_msg_id'] ?? '';
        if ((int)$msg->user_id !== 0 || $incomingId === '') {
            return false;
        }

        $previous = \erLhcoreClassModelmsg::findOne(['filter' => ['chat_id' => $msg->chat_id, 'user_id' => 0], 'filterlt' => ['id' => $msg->id], 'sort' => 'id DESC']);

        return $previous instanceof \erLhcoreClassModelmsg
            && $previous->msg === $msg->msg
            && ($previous->meta_msg_array['iwh_msg_id'] ?? '') === $incomingId
            && abs((int)$msg->time - (int)$previous->time) <= 120;
    }

    private static function isRepeatedMaxAutoCloseFailure($msg, $topicContext)
    {
        if ((int)$msg->user_id !== -2 || empty($msg->meta_msg_array['content']['attr_options']['ignore_rest_api'])
            || !str_contains($msg->msg, '"code":"chat.denied"') || empty($topicContext['thread_id'])) {
            return false;
        }

        // Reminder → denial → closing message → identical denial. Any intervening
        // human message, different error, or missing receipt keeps the alert visible.
        $previous = array_values(\erLhcoreClassModelmsg::getList([
            'filter' => ['chat_id' => $msg->chat_id], 'filterlt' => ['id' => $msg->id],
            'filternotin' => ['user_id' => [-1]], 'sort' => 'id DESC', 'limit' => 3
        ]));
        if (count($previous) !== 3 || empty($previous[0]->meta_msg_array['content']['auto_responder_cl_msg'])
            || (int)$previous[1]->user_id !== -2 || $previous[1]->msg !== $msg->msg
            || empty($previous[1]->meta_msg_array['content']['attr_options']['ignore_rest_api'])
            || empty($previous[2]->meta_msg_array['content']['auto_responder'])) {
            return false;
        }

        $namespace = self::getTelegramTopicNamespaceFromContext($topicContext);
        foreach ($previous[1]->meta_msg_array['tg_topic_msg_contexts'][$namespace]['map'] ?? [] as $receipt) {
            if ((int)($receipt['thread_id'] ?? 0) === (int)$topicContext['thread_id']
                && in_array($receipt['kind'] ?? '', ['text', 'aggregate'], true)) {
                return true;
            }
        }
        return false;
    }

    private static function deferRateLimit($response, $tchat, $chat, $phase)
    {
        if ((int)$response->getErrorCode() !== 429) {
            return false;
        }
        $parameters = $response->getParameters();
        $wait = max(1, (int)($parameters['retry_after'] ?? 1));
        return TelegramTopicRetry::defer($tchat->id, $chat->id, $phase, $wait);
    }

    public static function buildOperatorTopicTitle($bot, $chat, $department = null): string
    {
        $department = $department ?? TelegramTopicIcons::departmentForChat($bot, $chat);
        return mb_substr(
            TelegramTopicIcons::topicPrefix($bot, $department) . ' ' . $chat->nick . ' #' . $chat->id,
            0,
            128
        );
    }

    private static function createOperatorTopic($tchat, $chat, $phase)
    {
        $bot = $tchat->bot;
        $department = TelegramTopicIcons::departmentForChat($bot, $chat);
        $title = self::buildOperatorTopicTitle($bot, $chat, $department);
        $response = \Longman\TelegramBot\Request::send('createForumTopic', TelegramTopicIcons::addIcon($bot, $department, [
            'chat_id' => $bot->group_chat_id,
            'name' => $title,
        ]));
        if ($response->isOk()) {
            $tchat->tchat_id = $response->getResult()->getMessageThreadId();
            $tchat->updateThis(['update' => ['tchat_id']]);
            return true;
        }
        if (!self::deferRateLimit($response, $tchat, $chat, $phase)) {
            self::logTopicError('createForumTopic [' . $response->getErrorCode() . '] ' . $response->getDescription(), $chat->id);
        }
        return false;
    }

    public static function retryDeferredTopic($tchatId, $chatId)
    {
        $namespace = 'topic_drain_' . $tchatId;
        if (!self::acquireTelegramMessageLock($tchatId, $namespace, 0)) {
            return;
        }
        try {
            // Claim after taking the same lock as live events. Another poll may already have sent it.
            $phase = TelegramTopicRetry::claimDue($tchatId, $chatId);
            if (!$phase) {
                return;
            }
            $tchat = \erLhcoreClassModelTelegramChat::fetch($tchatId, false);
            $chat = \erLhcoreClassModelChat::fetch($chatId, false);
            if (!$chat || !$tchat || (int)$tchat->chat_id !== (int)$chatId || (int)$tchat->type !== 1
                || !$tchat->bot || !$tchat->bot->bot_client
                || ($tchat->bot->delete_on_close && $chat->status == \erLhcoreClassModelChat::STATUS_CLOSED_CHAT)) {
                return;
            }
            if ($phase === 'start') {
                self::chatStarted(['chat' => $chat], $tchat);
            } else {
                self::messageAdded(['chat' => $chat], $tchat);
            }
        } finally {
            self::releaseTelegramMessageLock($tchatId, $namespace);
        }
    }

    public static function messageAdded($params, $retryTopic = null)
    {
        $chat = $params['chat'];
        foreach (\erLhcoreClassModelTelegramChat::getList(['filter' => ['chat_id_internal' => ($chat->online_user_id > 0 ? $chat->online_user_id * -1 : $chat->id), 'type' => 1]]) as $tchat) {
            if (($retryTopic !== null && (int)$retryTopic->id !== (int)$tchat->id) || $tchat->bot->bot_client == 0) {
                continue;
            }
            // Serialize the entire topic, not individual message ids. A later event
            // must drain earlier messages before it can advance the delivery cursor.
            $namespace = 'topic_drain_' . $tchat->id;
            if (!self::acquireTelegramMessageLock($tchat->id, $namespace, 30)) {
                self::logTopicError('Topic delivery lock unavailable; cursor retained', $chat->id);
                continue;
            }
            try {
                $tchat->syncAndLock('`last_msg_id`, `tchat_id`, `chat_id`');
                if (TelegramTopicRetry::pending($tchat->id, $chat->id)) {
                    continue;
                }
                if ((int)$tchat->chat_id !== (int)$chat->id) {
                    if ($retryTopic !== null || !empty($params['existing_chat_only'])) {
                        continue;
                    }
                    $tchat->chat_id = (int)$chat->id;
                    $tchat->utime = time();
                    $tchat->updateThis(['update' => ['chat_id', 'utime']]);
                }
                $telegram = new \Longman\TelegramBot\Telegram($tchat->bot->bot_api, $tchat->bot->bot_username);
                if (!$tchat->tchat_id && !self::createOperatorTopic($tchat, $chat, 'messages')) {
                    continue;
                }

                $topicContext = self::getTelegramTopicContextForChat($tchat);
                if (!self::drainTopic($tchat, $chat, $topicContext, $retryTopic !== null)) {
                    return;
                }
            } catch (\GuzzleHttp\Exception\TransferException | \Longman\TelegramBot\Exception\TelegramException $e) {
                // A missing operator-topic receipt must not fail a visitor webhook or a delivered bot reply.
                // DNS and connection refusal cannot have delivered the request. Let the workflow resume
                // from the last receipt even if the visitor never sends another message. Timeouts and
                // unknown transport errors can have delivered it, so do not schedule their replay.
                $errno = $e instanceof \GuzzleHttp\Exception\ConnectException
                    ? (int)($e->getHandlerContext()['errno'] ?? 0) : 0;
                $deferred = in_array($errno, [6, 7], true)
                    && TelegramTopicRetry::defer($tchat->id, $chat->id, 'messages', 60);
                // Log only a numeric transport code: exception URLs contain the bot token.
                self::logTopicError('Operator topic delivery failed (' . get_class($e)
                    . ($errno ? ', cURL ' . $errno : '') . '); cursor retained'
                    . ($deferred ? '; retry deferred' : ''), $chat->id);
            } finally {
                self::releaseTelegramMessageLock($tchat->id, $namespace);
            }
        }
    }

    private static function drainTopic($tchat, $chat, $topicContext, $deferred)
    {
        $messages = \erLhcoreClassModelmsg::getList([
            'filter' => ['chat_id' => $chat->id],
            'filtergt' => ['id' => $tchat->last_msg_id],
            'filternotin' => ['user_id' => [-1]],
            'sort' => '`id` ASC',
            'limit' => 1000
        ]);
        if (!self::forwardPendingMessages($messages, $tchat, $chat, $topicContext)) {
            return false;
        }
        if ($deferred && count($messages) === 1000) {
            TelegramTopicRetry::defer($tchat->id, $chat->id, 'messages', 1);
        }
        return true;
    }

    private static function forwardPendingMessages($messages, $tchat, $chat, $topicContext)
    {
        foreach ($messages as $msg) {
            $suppressed = isset($msg->meta_msg_array['content']['auto_responder']) || self::isRepeatedButtonPress($msg)
                || self::isRepeatedMaxAutoCloseFailure($msg, $topicContext);
            if (!$suppressed && !self::isTopicMessageAlreadySent($msg, $topicContext)) {
                if (!self::forwardMessageToTopic($tchat, $chat, $msg, $topicContext)) {
                    // A later event retries from here. Never mark a failed send as delivered.
                    return false;
                }
            }
            $tchat->last_msg_id = (int)$msg->id;
            $tchat->updateThis(['update' => ['last_msg_id']]);
        }
        return true;
    }

    public static function triggerClicked($params)
    {
        $chat = $params['chat'];
        $module = class_exists('\\erLhcoreClassModule') ? \erLhcoreClassModule::getModuleName() : '';
        $view = class_exists('\\erLhcoreClassModule') ? \erLhcoreClassModule::getCurrentView() : '';
        $deferrable = ($module === 'genericbot' && $view === 'buttonclicked')
            || ($module === 'webhooks' && $view === 'incoming');

        if ($deferrable && isset($chat->id) && (int)$chat->id > 0) {
            $chatId = (int)$chat->id;
            $existingOnly = ((string)($params['payload'] ?? '') === SmartiConfig::consentTriggerId()
                && (int)$chat->gbot_id === SmartiConfig::botId()
                && (int)$chat->iwh_id === 0
                && $module === 'genericbot'
                && $view === 'buttonclicked');

            if (!isset(self::$deferredTriggerChats[$chatId])) {
                // Defer operator-topic mirroring until after the visitor HTTP response
                // (genericbot/buttonclicked) or bot reply dispatch (webhooks/incoming).
                self::$deferredTriggerChats[$chatId] = $existingOnly;
                $directory = getcwd();
                register_shutdown_function(static function () use ($chatId, $directory) {
                    try {
                        if ($directory !== false) {
                            chdir($directory);
                        }
                        $freshChat = \erLhcoreClassModelChat::fetch($chatId, false);
                        if ($freshChat) {
                            $onlyExisting = self::$deferredTriggerChats[$chatId] ?? false;
                            self::messageAdded($onlyExisting ? ['chat' => $freshChat, 'existing_chat_only' => true] : ['chat' => $freshChat]);
                        }
                    } catch (\Throwable $error) {
                        error_log('Telegram trigger mirror failed for chat ' . $chatId . ' (' . get_class($error) . ')');
                    }
                });
            } elseif (!$existingOnly) {
                self::$deferredTriggerChats[$chatId] = false;
            }
            return;
        }

        self::messageAdded($params);
    }

    // ISO country code → flag emoji
    public static function countryFlag($countryCode)
    {
        $countryCode = strtoupper(trim((string)$countryCode));
        if (!preg_match('/^[A-Z]{2}$/', $countryCode)) {
            return '';
        }
        return mb_chr(0x1F1E6 + ord($countryCode[0]) - 65) . mb_chr(0x1F1E6 + ord($countryCode[1]) - 65);
    }

    // Language of the default site access (ru_RU → ru): names in the chat card are shown in it
    public static function cardLanguage()
    {
        $cfg = \erConfigClassLhConfig::getInstance();
        $options = $cfg->getSetting('site_access_options', $cfg->getSetting('site', 'default_site_access'), false);
        $locale = is_array($options) && !empty($options['locale']) ? (string)$options['locale'] : 'en_EN';
        return strtolower(substr($locale, 0, 2));
    }

    // Visitor location from the MaxMind City database of LHC geo detection, names in the card language:
    // «🇷🇺 Россия, Чита · Забайкальский край». The city is shown only when the database is sure about it
    // (accuracy radius under 200 km), otherwise country + region. Falls back to the stored English country name.
    public static function formatChatLocation($chat)
    {
        $lang = self::cardLanguage();
        $flag = self::countryFlag($chat->country_code);
        $country = (string)$chat->country_name;
        $place = array();

        if (!empty($chat->ip) && class_exists('\MaxMind\Db\Reader')) {
            $geoData = \erLhcoreClassModelChatConfig::fetch('geo_data')->data;
            $file = is_array($geoData) && !empty($geoData['max_mind_city_location']) ? $geoData['max_mind_city_location'] : 'var/external/geoip/GeoLite2-City.mmdb';
            try {
                $record = null;
                if (is_file($file)) {
                    $reader = new \MaxMind\Db\Reader($file);
                    $record = $reader->get((string)$chat->ip);
                    $reader->close();
                }
                if (is_array($record)) {
                    $name = function ($node) use ($lang) {
                        return isset($node['names'][$lang]) ? $node['names'][$lang] : (isset($node['names']['en']) ? $node['names']['en'] : '');
                    };
                    if (isset($record['country'])) {
                        $iso = isset($record['country']['iso_code']) ? (string)$record['country']['iso_code'] : (string)$chat->country_code;
                        $flag = self::countryFlag($iso);
                        // intl gives the everyday names (MaxMind says «ФРГ» for Germany in Russian)
                        $country = class_exists('\Locale') && $iso !== '' ? (string)\Locale::getDisplayRegion('-' . strtoupper($iso), $lang) : '';
                        if ($country === '' || strcasecmp($country, $iso) === 0) {
                            $country = $name($record['country']);
                        }
                    }
                    $radius = isset($record['location']['accuracy_radius']) ? (int)$record['location']['accuracy_radius'] : 0;
                    $city = isset($record['city']) && $radius < 200 ? $name($record['city']) : '';
                    $region = isset($record['subdivisions'][0]) ? self::regionCase($name($record['subdivisions'][0]), $lang) : '';
                    if ($city !== '') {
                        $place[] = $city;
                    }
                    // Region only repeating the city (Moscow · Moscow) is noise
                    if ($region !== '' && mb_strtolower($region) !== mb_strtolower($city)) {
                        $place[] = $region;
                    }
                }
            } catch (\Exception $e) {
                // Broken or missing database: keep what LHC stored
            }
        }

        $location = trim($flag . ' ' . $country);
        if (!empty($place)) {
            $location .= ($location !== '' ? ', ' : '') . implode(' · ', $place);
        }

        return $location;
    }

    // MaxMind Russian names capitalise «Край», «Область»; Russian spelling wants them in lower case
    public static function regionCase($region, $lang)
    {
        if ($lang !== 'ru') {
            return $region;
        }
        return preg_replace_callback('/(?<=\s)(Край|Область|Автономный Округ|Округ)(?=\s|$)/u', function ($m) {
            return mb_strtolower($m[1]);
        }, $region);
    }

    // Messenger visitor details LHC does not keep: language and username from the stored incoming
    // webhook payload of the chat (Telegram: message.from / callback_query.from, Max: user_locale + sender/user)
    public static function messengerVisitor($chat)
    {
        $info = array('lang' => '', 'username' => '', 'user_id' => '', 'network' => '');

        if (empty($chat->iwh_id)) {
            return $info;
        }

        $incoming = \erLhcoreClassModelChatIncoming::findOne(array('filter' => array('chat_id' => $chat->id)));
        $payload = is_object($incoming) ? json_decode((string)$incoming->payload, true) : null;
        if (!is_array($payload)) {
            return $info;
        }

        foreach (array('message', 'callback_query', 'edited_message') as $key) {
            if (isset($payload[$key]['from']) && is_array($payload[$key]['from'])) {
                $from = $payload[$key]['from'];
                $info['network'] = 'telegram';
                $info['lang'] = isset($from['language_code']) ? (string)$from['language_code'] : '';
                $info['username'] = isset($from['username']) ? (string)$from['username'] : '';
                $info['user_id'] = isset($from['id']) ? (string)$from['id'] : '';
                return $info;
            }
        }

        if (isset($payload['update_type'])) {
            if (isset($payload['message']['sender']) && empty($payload['message']['sender']['is_bot'])) {
                $user = $payload['message']['sender'];
            } elseif (isset($payload['callback']['user'])) {
                $user = $payload['callback']['user'];
            } else {
                $user = isset($payload['user']) ? $payload['user'] : array();
            }
            $info['network'] = 'max';
            $info['lang'] = isset($payload['user_locale']) ? (string)$payload['user_locale'] : '';
            $info['username'] = isset($user['username']) ? (string)$user['username'] : '';
            $info['user_id'] = isset($user['user_id']) ? (string)$user['user_id'] : '';
        }

        return $info;
    }

    // Language code → «🗣 English» in the card language; the card language itself is the norm and is not shown
    public static function formatLanguage($code)
    {
        $lang = self::cardLanguage();
        $code = strtolower(str_replace('_', '-', trim((string)$code)));
        if ($code === '' || !preg_match('/^[a-z]{2,3}(-[a-z0-9]+)*$/', $code) || strpos($code, $lang) === 0) {
            return '';
        }
        $name = class_exists('\Locale') ? (string)\Locale::getDisplayLanguage($code, $lang) : '';
        return '🗣 ' . htmlspecialchars($name !== '' && $name !== $code ? $name : $code, ENT_NOQUOTES);
    }

    // A saved messenger handoff links an operator to the public page where the visitor started.
    private static function contactPageLink($url, $title)
    {
        $parts = parse_url((string)$url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) ||
            isset($parts['pass']) || isset($parts['port']) ||
            !in_array($parts['host'] ?? '', ['xn--80aajcuv3afm.xn--p1ai', 'docs.xn--80aajcuv3afm.xn--p1ai'], true)) return '';
        $title = trim((string)$title);
        $title = $title !== '' ? $title : rawurldecode($parts['host'] . ($parts['path'] ?? '/'));
        if (mb_strlen($title) > 110) $title = rtrim(mb_substr($title, 0, 109)) . '…';
        return '<a href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' .
            htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>';
    }

    // Visitor page as an HTML link: page title (or readable address) as the text, the full referrer as the target
    public static function formatChatPage($chat)
    {
        $source = $chat->additional_data_array['sd_contact_source'] ?? null;
        if (isset($source['visit_id']) && in_array((int)$chat->iwh_id, [11, 12], true)) {
            return self::contactPageLink((string)$chat->referrer, $source['value'] ?? '');
        }
        $referrer = ltrim(trim((string)$chat->referrer), '/');
        $title = is_object($chat->online_user) ? trim((string)$chat->online_user->page_title) : '';

        if ($referrer === '') {
            return $title !== '' ? htmlspecialchars($title, ENT_NOQUOTES) : '';
        }

        $url = preg_match('#^https?://#i', $referrer) ? $referrer : 'https://' . $referrer;
        $host = (string)parse_url($url, PHP_URL_HOST);

        if ($title === '') {
            $readableHost = function_exists('idn_to_utf8') ? (idn_to_utf8($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host) : $host;
            $title = $readableHost . rawurldecode((string)parse_url($url, PHP_URL_PATH));
        }

        if (mb_strlen($title) > 80) {
            $title = rtrim(mb_substr($title, 0, 79)) . '…';
        }

        return '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . htmlspecialchars($title, ENT_NOQUOTES) . '</a>';
    }

    // First message of a new chat topic: who, where from, which page — then the chat messages follow
    public static function buildChatCard($chat)
    {
        $lines = array('🆕 <b>#' . (int)$chat->id . '</b> · ' . htmlspecialchars((string)$chat->department, ENT_NOQUOTES));

        $messenger = self::messengerVisitor($chat);
        $username = isset($chat->chat_variables_array['iwh_field']) && $chat->chat_variables_array['iwh_field'] != '' ? (string)$chat->chat_variables_array['iwh_field'] : $messenger['username'];

        // Telegram visitor without a username: the name links to the profile by id
        $nick = htmlspecialchars((string)$chat->nick, ENT_NOQUOTES);
        if ($username === '' && $messenger['network'] == 'telegram' && ctype_digit($messenger['user_id'])) {
            $nick = '<a href="tg://user?id=' . $messenger['user_id'] . '">' . $nick . '</a>';
        }

        $who = array('👤 ' . $nick);
        if ($username !== '') {
            $who[] = '@' . htmlspecialchars($username, ENT_NOQUOTES);
        }
        if (!empty($chat->phone)) {
            $who[] = '+' . htmlspecialchars((string)$chat->phone, ENT_NOQUOTES);
        }
        $language = self::formatLanguage($messenger['lang']);
        if ($language !== '') {
            $who[] = $language;
        }
        $lines[] = implode(' · ', $who);

        $where = array();
        $location = self::formatChatLocation($chat);
        if ($location !== '') {
            $where[] = htmlspecialchars($location, ENT_NOQUOTES);
        }
        if (!empty($chat->ip)) {
            $fromSite = isset($chat->additional_data_array['sd_contact_source']['visit_id']) && in_array((int)$chat->iwh_id, [11, 12], true);
            $where[] = ($fromSite ? 'IP при переходе: ' : '') . '<code>' . htmlspecialchars((string)$chat->ip, ENT_NOQUOTES) . '</code>';
        }
        if (!empty($where)) {
            $lines[] = implode(' · ', $where);
        }

        $page = self::formatChatPage($chat);
        if ($page !== '') {
            $lines[] = '📄 ' . $page;
        }

        return implode("\n", $lines);
    }

    public static function chatStarted($params, $retryTopic = null)
    {
        $db = \ezcDbInstance::get();

        foreach (\erLhcoreClassModelTelegramBotDep::getList(array('filter' => array('dep_id' => $params['chat']->dep_id))) as $bot) {
            if ($bot->bot->bot_client == 1 && ($retryTopic === null || (int)$retryTopic->bot_id === (int)$bot->bot->id)) {

                $db->beginTransaction();

                $chatInternal = $params['chat']->online_user_id > 0 ? ($params['chat']->online_user_id * -1) : $params['chat']->id;

                $stmt = $db->prepare('SELECT id, tchat_id, last_msg_id, chat_id FROM lhc_telegram_chat WHERE bot_id = :bot_id AND chat_id_internal = :chat_id_internal AND type = 1 FOR UPDATE;');
                $stmt->bindValue(':bot_id', $bot->bot->id, \PDO::PARAM_INT);
                $stmt->bindValue(':chat_id_internal', $chatInternal, \PDO::PARAM_INT);
                $stmt->execute();
                $tChatData = $stmt->fetch(\PDO::FETCH_ASSOC);

                if ($retryTopic !== null && ((int)($tChatData['id'] ?? 0) !== (int)$retryTopic->id ||
                    (int)($tChatData['chat_id'] ?? 0) !== (int)$params['chat']->id)) {
                    $db->commit();
                    continue;
                }
                if (is_array($tChatData)) {
                    $tChat = \erLhcoreClassModelTelegramChat::fetch($tChatData['id']);
                    $tChat->chat_id = $params['chat']->id;
                    $tChat->utime = time();
                    $tChat->updateThis(['update' => ['chat_id', 'utime']]);
                } else {
                    $tChat = new \erLhcoreClassModelTelegramChat();
                    $tChat->bot_id = $bot->bot->id;
                    $tChat->chat_id_internal = $chatInternal;
                    $tChat->chat_id = $params['chat']->id;
                    $tChat->type = 1;
                    $tChat->ctime = time();
                    $tChat->utime = time();
                    $tChat->tchat_id = 0;
                    $tChat->saveThis();
                }
                $db->commit();

                $namespace = 'topic_drain_' . $tChat->id;
                if (!self::acquireTelegramMessageLock($tChat->id, $namespace, 30)) continue;
                try {
                    $telegram = new \Longman\TelegramBot\Telegram($bot->bot->bot_api, $bot->bot->bot_username);
                    $tChat->syncAndLock('`tchat_id`, `chat_id`, `last_msg_id`');
                    if ((int)$tChat->chat_id !== (int)$params['chat']->id) {
                        continue;
                    }
                    if (TelegramTopicRetry::pending($tChat->id, $params['chat']->id)) {
                        TelegramTopicRetry::defer($tChat->id, $params['chat']->id, 'start', 1);
                        continue;
                    }
                    if (!$tChat->tchat_id && !self::createOperatorTopic($tChat, $params['chat'], 'start')) {
                        continue;
                    }

                    $topicContext = self::getTelegramTopicContextForChat($tChat);
                    $previousChatMessages = '';

                    if ($bot->bot->delete_on_close == 1 && $params['chat']->online_user_id > 0 && is_object($params['chat']->online_user) && is_object($params['chat']->online_user->previous_chat)) {
                        $previousChatMessagesList = [];
                        foreach (array_reverse(\erLhcoreClassModelmsg::getList(array('limit' => 15, 'sort' => 'id DESC', 'filternotin' => ['user_id' => [-1]], 'filter' => array('chat_id' => $params['chat']->online_user->previous_chat->id)))) as $botMessage) {
                            if (empty($botMessage->msg)) {
                                continue;
                            }
                            $previousChatMessagesList[] = self::formatTopicLine($botMessage, $params['chat'], $botMessage->msg);
                        }

                        if (!empty($previousChatMessagesList)){
                            $previousChatMessages = "\n🕘 #" . $params['chat']->online_user->previous_chat->id . ":\n" . implode("\n", $previousChatMessagesList);
                        }
                    }

                    $additionalDataFormatted = '';
                    if (isset($params['chat']->additional_data) && !empty($params['chat']->additional_data)) {
                        $additionalData = json_decode($params['chat']->additional_data, true);
                        if (is_array($additionalData) && !empty($additionalData)) {
                            $additionalDataLines = [];
                            foreach ($additionalData as $dataItem) {
                                if (($dataItem['identifier'] ?? '') === 'sd_contact_source') continue;
                                if (isset($dataItem['key']) && isset($dataItem['value']) && $dataItem['key'] !== '' && $dataItem['value'] !== '') {
                                    $additionalDataLines[] = "▫️ " . htmlspecialchars($dataItem['key'], ENT_NOQUOTES) . ": " . htmlspecialchars($dataItem['value'], ENT_NOQUOTES);
                                }
                            }
                            if (!empty($additionalDataLines)) {
                                $additionalDataFormatted = "\n" . implode("\n", $additionalDataLines);
                            }
                        }
                    }

                    $visitor = array();
                    $visitor[] = self::buildChatCard($params['chat']) . $additionalDataFormatted . $previousChatMessages . "\n─────────────";

                    // Collect all chat messages including bot
                    $initialTelegramFiles = array();
                    $initialAggregateMessages = array();
                    $botMessages = $retryTopic === null ? \erLhcoreClassModelmsg::getList(array('filterin' => ['user_id' => [0, -2]], 'filter' => array('chat_id' => $params['chat']->id), 'sort' => 'id ASC')) : [];
                    // A card cannot carry the individual reply links of several messages.
                    // Keep their order and source IDs by posting them separately when one is a reply.
                    // Messages may have accumulated or already have receipts while the card was deferred.
                    $separateMessages = $retryTopic !== null;
                    foreach ($botMessages as $botMessage) {
                        $meta = $botMessage->meta_msg_array;
                        if (!empty($meta['content']['reply_to']) || (count($botMessages) > 1 && !empty($meta['iwh_msg_id']))) {
                            $separateMessages = true;
                            break;
                        }
                    }
                    foreach ($separateMessages ? [] : $botMessages as $botMessage) {
                        $telegramFiles = self::getTelegramMessageFiles($botMessage);
                        $messageText = self::stripTelegramFileEmbeds($botMessage->msg);

                        if ($messageText !== '' && empty($telegramFiles)) {
                            $visitor[] = self::formatTopicLine($botMessage, $params['chat'], $messageText);
                            $initialAggregateMessages[] = array('msg' => $botMessage, 'text' => $messageText);
                        }

                        $fileIndex = 0;
                        foreach ($telegramFiles as $telegramFile) {
                            $initialTelegramFiles[] = array(
                                'file' => $telegramFile,
                                'text' => $fileIndex === 0 ? $messageText : '',
                                'msg' => $botMessage
                            );
                            $fileIndex++;
                        }
                    }

                    $data = [
                        'chat_id' => $tChat->bot->group_chat_id,
                        'message_thread_id' => $tChat->tchat_id,
                        'parse_mode' => 'HTML',
                        'text' => implode("\n", $visitor)
                    ];

                    if ($params['chat']->status == \erLhcoreClassModelChat::STATUS_BOT_CHAT) {
                        $data['disable_notification'] = true;
                    }

                    $sendData = self::sendTelegramRequest('sendMessage', $data);
                    if (self::isTelegramTopicUnavailable($sendData)) {
                        $tChat->tchat_id = 0;
                        $tChat->updateThis(['update' => ['tchat_id']]);
                        if (!self::createOperatorTopic($tChat, $params['chat'], 'start')) {
                            continue;
                        }
                        $topicContext = self::getTelegramTopicContextForChat($tChat);
                        $data['message_thread_id'] = $tChat->tchat_id;
                        $sendData = self::sendTelegramRequest('sendMessage', $data);
                    }
                    if (!$sendData->isOk()) {
                        // Aggregate cards have no per-part receipts. Only replay a wholly rejected card.
                        if (count(self::$lastTelegramSendResponses) !== 1 || !self::deferRateLimit($sendData, $tChat, $params['chat'], 'start')) {
                            self::logTopicError('Chat card [' . $sendData->getErrorCode() . '] ' . $sendData->getDescription(), $params['chat']->id);
                        }
                        continue;
                    }
                    foreach ($initialAggregateMessages as $aggregateMessage) {
                        self::saveTelegramTopicMessageIds($aggregateMessage['msg'], $sendData, array('text' => $aggregateMessage['text'], 'kind' => 'aggregate'), $topicContext);
                    }
                    if (!$separateMessages && empty($initialAggregateMessages)) {
                        $firstMsg = \erLhcoreClassModelmsg::findOne(['filter' => ['chat_id' => $params['chat']->id], 'sort' => 'id ASC']);
                        if ($firstMsg instanceof \erLhcoreClassModelmsg) {
                            self::saveTelegramTopicMessageIds($firstMsg, $sendData, array('text' => $data['text'], 'kind' => 'aggregate'), $topicContext);
                        }
                    }

                    if ($retryTopic !== null) {
                        self::drainTopic($tChat, $params['chat'], $topicContext, true);
                        continue;
                    }
                    if ($separateMessages) {
                        if (!self::forwardPendingMessages($botMessages, $tChat, $params['chat'], $topicContext)) {
                            return;
                        }
                        continue;
                    }

                    if (!empty($initialTelegramFiles)) {
                        $failedEmbedCodes = array();

                        foreach ($initialTelegramFiles as $initialTelegramFile) {
                            $sentFileMsgId = self::sendTelegramChatFile(
                                $tChat,
                                $initialTelegramFile['file'],
                                self::getTelegramFileCaption($initialTelegramFile['msg'], $params['chat'], $initialTelegramFile['file']['file'], $initialTelegramFile['text']),
                                $params['chat']->status == \erLhcoreClassModelChat::STATUS_BOT_CHAT,
                                array(),
                                $initialTelegramFile['msg'] ?? null,
                                $topicContext
                            );
                            if ($sentFileMsgId === false) {
                                $failedEmbedCodes[] = $initialTelegramFile['file']['embed'];
                            } else if (isset($initialTelegramFile['msg']) && $initialTelegramFile['msg'] instanceof \erLhcoreClassModelmsg) {
                                self::saveTelegramFileTopicMsgId($initialTelegramFile['msg'], $sentFileMsgId, $initialTelegramFile['file'], self::getTelegramFileCaption($initialTelegramFile['msg'], $params['chat'], $initialTelegramFile['file']['file'], $initialTelegramFile['text']), $topicContext);
                            }
                        }

                        if (!empty($failedEmbedCodes)) {
                            $initialFilesList = array();
                            foreach ($initialTelegramFiles as $itf) {
                                if (isset($itf['file'])) {
                                    $initialFilesList[] = $itf['file'];
                                }
                            }
                            $failedText = self::formatFailedTelegramFiles($failedEmbedCodes, $initialFilesList);
                            self::sendTelegramRequest('sendMessage', array(
                                'chat_id' => $tChat->bot->group_chat_id,
                                'message_thread_id' => $tChat->tchat_id,
                                'parse_mode' => 'HTML',
                                'text' => trim('👤 [' . \erLhcoreClassBBCodePlain::make_clickable(self::escapeTelegramHtml($params['chat']->nick), array('sender' => 0)) . ']:' . "\n" . $failedText)
                            ));
                        }
                    }

                    if (empty($failedEmbedCodes) && !empty($botMessages)) {
                        $tChat->last_msg_id = max(array_map(fn($message) => (int)$message->id, $botMessages));
                        $tChat->updateThis(['update' => ['last_msg_id']]);
                    }
                } catch (\Exception $e) {
                    \erLhcoreClassLog::write(self::redactTelegramBotTokens($e->getMessage()),
                        \ezcLog::SUCCESS_AUDIT,
                        array(
                            'source' => 'lhc',
                            'category' => 'telegram_exception',
                            'line' => __LINE__,
                            'file' => __FILE__,
                            'object_id' => $params['chat']->id
                        )
                    );
                } finally {
                    self::releaseTelegramMessageLock($tChat->id, $namespace);
                }
            }
        }
    }

    public static function deleteChat($params)
    {
        foreach (\erLhcoreClassModelTelegramChat::getList(['filter' => ['chat_id_internal' => ($params['chat']->online_user_id > 0 ? ($params['chat']->online_user_id * -1) : $params['chat']->id), 'type' => 1]]) as $tchat) {
            $telegram = new \Longman\TelegramBot\Telegram($tchat->bot->bot_api, $tchat->bot->bot_username);
            \Longman\TelegramBot\Request::send('deleteForumTopic', [
                'chat_id' => $tchat->bot->group_chat_id,
                'message_thread_id' => $tchat->tchat_id
            ]);
            $tchat->removeThis();
        }
    }

    /*
     * Delete forum topic if configured
     * */
    public static function closeChat($params)
    {
        foreach (\erLhcoreClassModelTelegramChat::getList(['filter' => ['chat_id_internal' => ($params['chat']->online_user_id > 0 ? ($params['chat']->online_user_id * -1) : $params['chat']->id), 'type' => 1]]) as $tchat) {

            if ($tchat->bot->bot_client == 0 || $tchat->bot->delete_on_close == 0) {
                continue;
            }

            if ($tchat->tchat_id > 0) {

                $telegram = new \Longman\TelegramBot\Telegram($tchat->bot->bot_api, $tchat->bot->bot_username);

                $sendData = \Longman\TelegramBot\Request::send('deleteForumTopic', [
                    'chat_id' => $tchat->bot->group_chat_id,
                    'message_thread_id' => $tchat->tchat_id
                ]);

                $tchat->tchat_id = 0;
                $tchat->updateThis(['update' => ['tchat_id']]);

                if (!$sendData->isOk()) {
                    \erLhcoreClassLog::write(self::redactTelegramBotTokens('deleteForumTopic ['.$sendData->getErrorCode().']'. $sendData->getDescription()),
                        \ezcLog::SUCCESS_AUDIT,
                        array(
                            'source' => 'lhc',
                            'category' => 'telegram_exception',
                            'line' => __LINE__,
                            'file' => __FILE__,
                            'object_id' => $params['chat']->id
                        )
                    );
                }
            }
        }
    }
}
