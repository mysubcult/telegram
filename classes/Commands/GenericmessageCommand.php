<?php
/**
 * This file is part of the TelegramBot package.
 *
 * (c) Avtandil Kikabidze aka LONGMAN <akalongman@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Longman\TelegramBot\Commands\SystemCommands;

use Longman\TelegramBot\Commands\SystemCommand;
use Longman\TelegramBot\Conversation;
use Longman\TelegramBot\Request;
use GuzzleHttp\Client;
use Longman\TelegramBot\Entities\ServerResponse;

/**
 * Generic message command
 *
 * Gets executed when any type of message is sent.
 */
class GenericmessageCommand extends SystemCommand
{
    /**
     * @var string
     */
    protected $name = 'genericmessage';

    /**
     * @var string
     */
    protected $description = 'Handle generic message';

    /**
     * @var string
     */
    protected $version = '1.1.0';

    /**
     * @var bool
     */
    protected $need_mysql = false;

    // Why the last file could not be taken from Telegram, '' when it was taken
    private $fileError = '';

    /**
     * Command execute method if MySQL is required but not available
     *
     * @return \Longman\TelegramBot\Entities\ServerResponse
     * @throws \Longman\TelegramBot\Exception\TelegramException
     */
    public function executeNoDb(): ServerResponse
    {
        // Do nothing
        return Request::emptyResponse();
    }

    private function processObject($fileId, $chat, $tBot, $params = array())
    {
        //Download the photo after send message response to speedup response
        $response2 = Request::getFile(['file_id' => $fileId]);

        if (!$response2->isOk()) {
            $this->fileError = (string)$response2->getDescription();
            return '';
        }

        if ($response2->isOk()) {
            $photo_file = $response2->getResult();

            try {

                $path = 'var/storage/' . date('Y') . 'y/' . date('m') . '/' . date('d') . '/' . $chat->id . '/';
                \erLhcoreClassChatEventDispatcher::getInstance()->dispatch('file.uploadfile.file_path', array('path' => & $path, 'storage_id' => $chat->id));
                \erLhcoreClassFileUpload::mkdirRecursive($path);

                $filePath = $photo_file->getFilePath();

                if (!isset($params['ext'])) {
                    $parts = explode('.', $filePath);
                    $ext = array_pop($parts);
                } else {
                    $ext = $params['ext'];
                }

                $mimeTypes = array(
                    'mp3' => 'audio/mpeg',
                    'ogg' => 'audio/ogg',
                    'oga' => 'audio/ogg',
                    'wav' => 'audio/wav',
                    'mp4' => 'video/mp4',
                    'webm'=> 'video/webm',
                    'tgs' => 'application/gzip',
                    'webp'=> 'image/webp',
                    'gif' => 'image/gif',
                    'png' => 'image/png',
                    'jpg' => 'image/jpeg',
                    'pdf' => 'application/pdf',
                    'docx'=> 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'dotx'=> 'application/vnd.openxmlformats-officedocument.wordprocessingml.template',
                    'xls' => 'application/vnd.ms-excel',
                    'xlsx'=> 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                );

                $partsNames = explode('/',$filePath);
                $fallbackUploadName = array_pop($partsNames);
                $uploadName = (!empty($params['file_name'])) ? $params['file_name'] : $fallbackUploadName;

                if (!empty($params['mime_type'])) {
                    $mimeTypeResolved = $params['mime_type'];
                } elseif (isset($mimeTypes[$ext])) {
                    $mimeTypeResolved = $mimeTypes[$ext];
                } else {
                    $mimeTypeResolved = 'application/octet-stream';
                }

                $fileUpload = new \erLhcoreClassModelChatFile();
                $fileUpload->size = $photo_file->getFileSize();
                $fileUpload->type = $mimeTypeResolved;
                $fileUpload->name = md5($filePath . time() . rand(0,100));
                $fileUpload->date = time();
                $fileUpload->user_id = 0;
                $fileUpload->upload_name = $uploadName;
                $fileUpload->file_path = $path;
                $fileUpload->extension = $ext;
                $fileUpload->chat_id = $chat->id;
                $fileUpload->saveThis();

                if (isset($params['convert'])) {

                    $client = new Client(['base_uri' => 'https://api.telegram.org']);
                    $client->get(
                        '/file/bot' . $tBot->bot_api . '/' . $photo_file->getFilePath(),
                        ['sink' => $path .  'convert_' . $fileUpload->name . '.ogg' ]
                    );

                    $cmd = str_replace(array('{file_orig}','{file_dest}'),array(escapeshellarg($path .  'convert_' . $fileUpload->name . '.ogg'), escapeshellarg($path .  $fileUpload->name . '.' . $ext)), $params['cmd']);
                    @exec($cmd, $output, $error);
                    rename($path .  $fileUpload->name . '.' . $ext, $path .  $fileUpload->name);
                    unlink($path .  'convert_' . $fileUpload->name . '.ogg');

                } else {
                    $client = new Client(['base_uri' => 'https://api.telegram.org']);
                    $client->get(
                        '/file/bot' . $tBot->bot_api . '/' . $photo_file->getFilePath(),
                        ['sink' => $path .  $fileUpload->name ]
                    );
                }

                if (!empty($params['thumb_file_id'])) {
                    try {
                        $thumbResp = Request::getFile(['file_id' => $params['thumb_file_id']]);
                        if ($thumbResp->isOk()) {
                            $thumbPhoto = $thumbResp->getResult();
                            $thumbRemotePath = (string)$thumbPhoto->getFilePath();
                            $thumbExt = strtolower(pathinfo($thumbRemotePath, PATHINFO_EXTENSION) ?: 'webp');
                            if (!in_array($thumbExt, ['jpg', 'jpeg', 'png', 'webp'])) {
                                $thumbExt = 'webp';
                            }
                            $thumbMime = in_array($thumbExt, ['jpg', 'jpeg']) ? 'image/jpeg' : ($thumbExt === 'png' ? 'image/png' : 'image/webp');
                            $thumbFileName = $fileUpload->name . '_thumb.' . $thumbExt;
                            $thumbLocalPath = $path . $thumbFileName;
                            if (!isset($client)) {
                                $client = new Client(['base_uri' => 'https://api.telegram.org']);
                            }
                            $client->get(
                                '/file/bot' . $tBot->bot_api . '/' . $thumbRemotePath,
                                ['sink' => $thumbLocalPath]
                            );
                            if (is_file($thumbLocalPath) && filesize($thumbLocalPath) > 0) {
                                $metaData = $fileUpload->meta_msg_array;
                                $metaData['thumb'] = [
                                    'path' => $thumbLocalPath,
                                    'file_name' => $thumbFileName,
                                    'ext' => $thumbExt,
                                    'type' => $thumbMime,
                                    'size' => filesize($thumbLocalPath),
                                ];
                                $fileUpload->meta_msg = json_encode($metaData);
                                $fileUpload->saveThis();
                            }
                        }
                    } catch (\Throwable $te) {
                        \erLhcoreClassLog::write('Sticker thumbnail download error: ' . $te->getMessage(),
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

                \erLhcoreClassChatEventDispatcher::getInstance()->dispatch('file.uploadfile.file_store', array('chat_file' => $fileUpload));

                return '[file='.$fileUpload->id.'_'.$fileUpload->security_hash.']';

            } catch (\Exception $e) {
                return $e->getMessage();
            }
        }
    }

    /*
     * Process photo
     */
    private function processPhoto($chat, $message, $tBot) {
        $photos = $message->getPhoto();
        $photo = array_pop($photos);
        return $this->processObject($photo->getFileId(), $chat, $tBot);
    }

    /**
     * @param $fileId
     * @param $chat
     * @param $tBot
     * @return string
     */
    private function processVoice($fileId, $chat, $tBot) {

        $telegramExt = \erLhcoreClassModule::getExtensionInstance('erLhcoreClassExtensionLhctelegram');
        $settings = $telegramExt->settings;

        if (isset($settings['convert_ogg']) && $settings['convert_ogg'] == true) {
            return $this->processObject($fileId, $chat, $tBot, array('cmd' => $settings['convert_command'], 'ext' => $settings['convert_to'], 'convert' => true));
        } else {
            return $this->processObject($fileId, $chat, $tBot, array('ext' => 'ogg'));
        }
    }

    private function appendCaptionToFileEmbed($message, $fileEmbed)
    {
        $caption = '';

        if (method_exists($message, 'getProperty')) {
            $caption = trim((string)$message->getProperty('caption', ''));
        }

        if ($caption === '' && isset($message->raw_data) && is_array($message->raw_data) && isset($message->raw_data['caption'])) {
            $caption = trim((string)$message->raw_data['caption']);
        }

        if ($caption === '') {
            $caption = trim((string)$message->getCaption());
        }

        if ($caption !== '' && trim((string)$fileEmbed) !== '') {
            return $caption . ' ' . $fileEmbed;
        }

        return $fileEmbed;
    }

    private function getAnimationExtension($message)
    {
        $extension = 'gif';
        $animation = $message->getAnimation();

        if (is_object($animation)) {
            $fileName = method_exists($animation, 'getFileName') ? (string)$animation->getFileName() : '';
            $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

            if ($fileExtension !== '') {
                return $fileExtension;
            }

            $mimeType = method_exists($animation, 'getMimeType') ? strtolower((string)$animation->getMimeType()) : '';

            if ($mimeType === 'video/mp4') {
                $extension = 'mp4';
            } elseif ($mimeType === 'image/gif') {
                $extension = 'gif';
            }
        }

        return $extension;
    }

    /**
     * Command execute method
     *
     * @return \Longman\TelegramBot\Entities\ServerResponse
     * @throws \Longman\TelegramBot\Exception\TelegramException
     */
    public function execute(): ServerResponse
    {
        $message = $this->getMessage();

        if (!is_object($message)) {
            return Request::emptyResponse();
        }

        $chat_id = $message->getChat()->getId();
        $type = $message->getType();

        $serviceTypes = [
            'forum_topic_created',
            'forum_topic_edited',
            'forum_topic_closed',
            'forum_topic_reopened',
            'general_forum_topic_hidden',
            'general_forum_topic_unhidden',
            'pinned_message',
            'new_chat_members',
            'left_chat_member',
            'new_chat_title',
            'new_chat_photo',
            'delete_chat_photo',
            'group_chat_created',
            'supergroup_chat_created',
            'channel_chat_created',
            'migrate_to_chat_id',
            'migrate_from_chat_id',
        ];

        if (in_array($type, $serviceTypes, true)) {
            return Request::emptyResponse();
        }

        if ($type === 'message' || $type === 'text') {
            $text = trim($message->getText(true));
        } elseif ($type === 'photo' || $type === 'video' || $type === 'voice' || $type === 'sticker' || $type === 'document' || $type === 'audio' || $type === 'animation') {
            $text = '';
        } elseif ($type === 'location') {
            $text = 'https://www.google.com/maps/@'.$message->getLocation()->getLatitude().','.$message->getLocation()->getLongitude().',15z';
        } else {
            $text = 'Unsupported type - '.$type;
        }

        $telegramExt = \erLhcoreClassModule::getExtensionInstance('erLhcoreClassExtensionLhctelegram');
        $tBot = $telegramExt->getBot();

        if ($tBot->bot_client == 1) {

            $note = \LiveHelperChatExtension\lhctelegram\providers\TelegramFix::route($message, $tBot);
            if ($note !== null) return $note;

            // Keep the "/" menu of the group in line with the LHC commands (sent only when they changed)
            \LiveHelperChatExtension\lhctelegram\providers\TelegramTopicCommands::sync($tBot);

            // Text in the digest topic is a correction of the AI assistant without a chat (providers/TelegramFix.php)
            $digestTopicId = \LiveHelperChatExtension\lhctelegram\providers\TelegramFix::digestTopicId($tBot);
            if ($digestTopicId > 0 && (int)$message->getMessageThreadId() === $digestTopicId) {
                if ($text !== '' && strpos($text, '/') !== 0 && strpos($text, '!') !== 0) {
                    return \LiveHelperChatExtension\lhctelegram\providers\TelegramFix::handleRequest($message, $tBot, $text);
                }
                return Request::emptyResponse();
            }

            // Text as a reply to a /fix proposal adds to that fix and is never sent to the visitor
            if ($text !== '' && strpos($text, '/') !== 0 && \LiveHelperChatExtension\lhctelegram\providers\TelegramFix::isReplyToFix($message, $tBot)) {
                return \LiveHelperChatExtension\lhctelegram\providers\TelegramFix::handleRequest($message, $tBot, $text);
            }

            $operator = \erLhcoreClassModelTelegramOperator::findOne(array('filter' => array('tuser_id' => $message->getFrom()->getId(), 'confirmed' => 1, 'bot_id' => $tBot->id)));

            if ($operator instanceof \erLhcoreClassModelTelegramOperator) {

                foreach (\erLhcoreClassModelTelegramChat::getList(['filter' => ['bot_id' => $tBot->id, 'tchat_id' => $message->getMessageThreadId(), 'type' => 1]]) as $tchat) {

                    // Telegram message/thread IDs are only unique within one chat.
                    if (!\erLhcoreClassExtensionLhctelegram::isTelegramForumChatMessage($tchat, $chat_id)) {
                        continue;
                    }

                    $chat = $tchat->chat;

                    if ($chat instanceof \erLhcoreClassModelChat) {
                        $topicContext = array(
                            'bot_id' => (int)$tBot->id,
                            'group_chat_id' => (string)$chat_id,
                            'thread_id' => (int)$tchat->tchat_id
                        );
                        $topicNamespace = \erLhcoreClassExtensionLhctelegram::getTelegramTopicNamespace($topicContext['bot_id'], $topicContext['group_chat_id']);

                        // Replies to a draft edit only the draft, before any upload or command processing.
                        if (\LiveHelperChatExtension\lhctelegram\providers\TelegramSuggest::handleDraftReply($chat, $message, $tBot, (string)$message->getText())) {
                            return Request::emptyResponse();
                        }

                        if ($type === 'photo') {
                            $text = $this->appendCaptionToFileEmbed($message, $this->processPhoto($chat, $message, $tBot));
                        } elseif ($type === 'animation') {
                            $animation = $message->getAnimation();
                            $animName = is_object($animation) ? (string)($animation->getProperty('file_name', '') ?: $animation->getFileName()) : '';
                            $animMime = is_object($animation) ? (string)($animation->getProperty('mime_type', '') ?: $animation->getMimeType()) : '';
                            $text = $this->appendCaptionToFileEmbed($message, $this->processObject($animation->getFileId(), $chat, $tBot, array('ext' => $this->getAnimationExtension($message), 'file_name' => $animName, 'mime_type' => $animMime)));
                        } elseif ($type === 'document') {
                            $doc = $message->getDocument();
                            $docName = is_object($doc) ? (string)($doc->getProperty('file_name', '') ?: $doc->getFileName()) : '';
                            $docMime = is_object($doc) ? (string)($doc->getProperty('mime_type', '') ?: $doc->getMimeType()) : '';
                            $text = $this->appendCaptionToFileEmbed($message, $this->processObject($doc->getFileId(), $chat, $tBot, array('file_name' => $docName, 'mime_type' => $docMime)));
                        } elseif ($type === 'video') {
                            $video = $message->getVideo();
                            $vidName = is_object($video) ? (string)($video->getProperty('file_name', '') ?: $video->getFileName()) : '';
                            $vidMime = is_object($video) ? (string)($video->getProperty('mime_type', '') ?: $video->getMimeType()) : '';
                            $text = $this->appendCaptionToFileEmbed($message, $this->processObject($video->getFileId(), $chat, $tBot, array('ext' => 'mp4', 'file_name' => $vidName, 'mime_type' => $vidMime)));
                        } elseif ($message->getVideoNote()) {
                            $text = $this->processObject($message->getVideoNote()->getFileId(), $chat, $tBot, array('ext' => 'mp4'));
                        } elseif ($type === 'voice') {
                            $text = $this->appendCaptionToFileEmbed($message, $this->processVoice($message->getVoice()->getFileId(), $chat, $tBot));
                        } elseif ($type === 'sticker') {
                            $sticker = $message->getSticker();
                            $ext = 'webp';
                            $mime = 'image/webp';
                            $thumbFileId = null;
                            if (is_object($sticker)) {
                                if ($sticker->getIsVideo()) {
                                    $ext = 'webm';
                                    $mime = 'video/webm';
                                } elseif ($sticker->getIsAnimated()) {
                                    $ext = 'tgs';
                                    $mime = 'application/gzip';
                                }
                                $thumbnail = $sticker->getThumbnail();
                                if ($thumbnail instanceof \Longman\TelegramBot\Entities\PhotoSize) {
                                    $thumbFileId = $thumbnail->getFileId();
                                }
                            }
                            $text = $this->processObject($message->getSticker()->getFileId(), $chat, $tBot, array(
                                'ext' => $ext,
                                'mime_type' => $mime,
                                'thumb_file_id' => $thumbFileId,
                            ));
                        } elseif ($type === 'audio') {
                            $audio = $message->getAudio();
                            $audName = is_object($audio) ? (string)($audio->getProperty('file_name', '') ?: $audio->getFileName()) : '';
                            $audMime = is_object($audio) ? (string)($audio->getProperty('mime_type', '') ?: $audio->getMimeType()) : '';
                            $text = $this->appendCaptionToFileEmbed($message, $this->processObject($audio->getFileId(), $chat, $tBot, array('file_name' => $audName, 'mime_type' => $audMime)));
                        }

                        // Bots can download files up to 20 MB only, the visitor would get an empty message
                        if ($this->fileError !== '') {
                            $tooBig = stripos($this->fileError, 'too big') !== false;
                            return Request::sendMessage([
                                'chat_id' => $chat_id,
                                'message_thread_id' => $message->getMessageThreadId(),
                                'text' => '[[System Assistant]] ' . ($tooBig
                                    ? 'Файл не отправлен клиенту: Telegram даёт боту скачать файл только до 20 МБ. Сожмите файл или пришлите ссылку на него.'
                                    : 'Файл не отправлен клиенту: Telegram не отдал файл (' . $this->fileError . '). Попробуйте ещё раз.'),
                            ]);
                        }

                        $ignoreMessage = false;
                        $messageUserId = $operator->user_id;
                        $messagesProcessed = [];
                        $alwaysProcess = false;

                        // "!?" asks for a reply suggestion, it never reaches the visitor
                        if (\LiveHelperChatExtension\lhctelegram\providers\TelegramSuggest::isSuggestCommand($text)) {
                            $suggestError = \LiveHelperChatExtension\lhctelegram\providers\TelegramSuggest::handleCommand($chat, $message, $topicNamespace);
                            if ($suggestError !== '') {
                                return Request::sendMessage([
                                    'chat_id' => $chat_id,
                                    'message_thread_id' => $message->getMessageThreadId(),
                                    'text' => '[[System Assistant]] ' . $suggestError,
                                ]);
                            }
                            return Request::emptyResponse();
                        }

                        if (strpos(trim($text), '!') === 0) {

                            $lastMessageId = $chat->last_msg_id;

                            $statusCommand = \erLhcoreClassChatCommand::processCommand(array(
                                'no_ui_update' => true,
                                'msg' => $text,
                                'chat' => & $chat,
                                'user' => $operator->user
                            ));

                            if ($statusCommand['processed'] === true) {
                                $messageUserId = -1; // Message was processed set as internal message

                                // Find a new possible bot messages and trigger message added events for third party integrations
                                $botMessages = \erLhcoreClassModelmsg::getList(array('filterin' => ['user_id' => [($chat->user_id > 0 ? $chat->user_id : -2), -2]],'filter' => array( 'chat_id' => $chat->id), 'filtergt' => array('id' => $lastMessageId)));

                                foreach ($botMessages as $botMessage) {
                                    $messagesProcessed[] = $botMessage->id;
                                    $chat->last_message = $botMessage;
                                    \erLhcoreClassChatEventDispatcher::getInstance()->dispatch('chat.web_add_msg_admin', array(
                                        'chat' => & $chat,
                                        'msg' => $botMessage,
                                        'no_afterwards_messages' => true,
                                        'always_process' => true,
                                        'no_auto_events' => true    // Some triggers updates last message and webhooks them self sends this event, we want to avoid that
                                    ));
                                }

                                $rawMessage = !isset($statusCommand['raw_message']) ? $text : $statusCommand['raw_message'];

                                $text = '[' . $operator->user->name_support . ']: ' . $rawMessage . ' ' . ($statusCommand['process_status'] != '' ? '|| ' . $statusCommand['process_status'] : '');

                                $alwaysProcess = true;
                            }

                            if (isset($statusCommand['ignore']) && $statusCommand['ignore'] == true) {
                                $ignoreMessage = true;
                                if (isset($statusCommand['last_message'])) {
                                    $msg = $statusCommand['last_message'];
                                    $chat->last_message = $msg;
                                    if (is_object($msg)) {
                                        $chat->last_msg_id = $msg->id;
                                        $chat->updateThis(['update' => ['last_msg_id']]);
                                    }
                                }
                            }

                            if (isset($statusCommand['info'])) {
                                $data = [
                                    'chat_id' => $chat_id,
                                    'message_thread_id' => $message->getMessageThreadId(),
                                    'text'    => '[[System Assistant]] ' . $statusCommand['info'],
                                ];

                                return Request::sendMessage($data);
                            }
                        }

                        if ($ignoreMessage == false) {
                            $msg = new \erLhcoreClassModelmsg();
                            $msgText = $text;
                            $metaMsg = [];

                            $replyData = \erLhcoreClassExtensionLhctelegram::extractTelegramReplyData($message);
                            $isExplicitReply = !empty($replyData['is_explicit_reply']) && (int)($replyData['reply_message_id'] ?? 0) > 0;
                            $telegramMessageId = (int)($replyData['message_id'] ?? 0);

                            if ($telegramMessageId > 0) {
                                $metaMsg['tg_topic_msg_id'] = $telegramMessageId;
                                $metaMsg['tg_topic_msg_contexts'] = array(
                                    $topicNamespace => array(
                                        'ids' => array($telegramMessageId),
                                        'latest_id' => $telegramMessageId,
                                        'bot_id' => $topicContext['bot_id'],
                                        'group_chat_id' => $topicContext['group_chat_id'],
                                        'map' => array(
                                            (string)$telegramMessageId => array(
                                                'text' => \erLhcoreClassExtensionLhctelegram::stripTelegramFileEmbedsText($text),
                                                'thread_id' => $topicContext['thread_id'],
                                                'kind' => 'text'
                                            )
                                        )
                                    )
                                );
                            }

                            if ($isExplicitReply) {
                                $replyTopicMsgId = (int)$replyData['reply_message_id'];
                                $db = \ezcDbInstance::get();
                                $topicMessageIdsPath = '$.tg_topic_msg_contexts.' . $topicNamespace . '.ids';
                                $replyMsg = \erLhcoreClassModelmsg::findOne([
                                    'filter' => ['chat_id' => $chat->id],
                                    'customfilter' => [
                                        '`meta_msg` != \'\' AND JSON_VALID(`meta_msg`) AND JSON_CONTAINS(JSON_EXTRACT(meta_msg, ' . $db->quote($topicMessageIdsPath) . '), ' . $db->quote(json_encode(array($replyTopicMsgId))) . ')'
                                    ]
                                ]);

                                if (!($replyMsg instanceof \erLhcoreClassModelmsg)) {
                                    $replyMsg = \erLhcoreClassModelmsg::findOne([
                                        'filter' => ['chat_id' => $chat->id],
                                        'customfilter' => [
                                            'meta_msg != \'\' AND JSON_VALID(meta_msg) AND JSON_EXTRACT(meta_msg, \'$.tg_topic_msg_contexts\') IS NULL AND (JSON_EXTRACT(meta_msg, \'$.tg_topic_msg_id\') = ' . $replyTopicMsgId . ' OR JSON_CONTAINS(JSON_EXTRACT(meta_msg, \'$.tg_topic_msg_ids\'), \'[' . $replyTopicMsgId . ']\'))'
                                        ]
                                    ]);
                                }

                                $history = null;
                                if (!($replyMsg instanceof \erLhcoreClassModelmsg)) {
                                    $history = \LiveHelperChatExtension\lhctelegram\providers\TelegramReplyHistory::find($chat->id, $topicContext, null, $replyTopicMsgId);
                                    $replyMsg = $history['msg'] ?? null;
                                }

                                if ($replyMsg) {
                                    $replyMsgMeta = is_array($replyMsg->meta_msg_array) ? $replyMsg->meta_msg_array : array();
                                    if (empty($replyMsgMeta) && isset($replyMsg->meta_msg) && is_string($replyMsg->meta_msg)) {
                                        $decodedReplyMeta = json_decode($replyMsg->meta_msg, true);
                                        if (is_array($decodedReplyMeta)) {
                                            $replyMsgMeta = $decodedReplyMeta;
                                        }
                                    }
                                    $replyExternalId = $history['external_id'] ?? trim((string)($replyMsgMeta['iwh_msg_id'] ?? ''));
                                    $replyReference = \erLhcoreClassExtensionLhctelegram::buildTelegramReplyReference(
                                        $replyMsg->id,
                                        $replyTopicMsgId,
                                        $replyExternalId
                                    );

                                    // Keep the local quote/reply target even when the
                                    // original LHC message has no external visitor ID.
                                    // The REST core only consumes iwh_msg_id from its
                                    // numeric quote marker; this metadata is consumed
                                    // by the Telegram extension for direct topic replies.
                                    if ($history !== null) {
                                        $replyReference['history_topic'] = $topicContext;
                                    }
                                    $metaMsg['content']['reply_to'] = $replyReference;
                                    $quoteText = trim((string)($replyData['quote_text'] ?? ''));
                                    if ($quoteText === '') {
                                        $quoteText = \erLhcoreClassExtensionLhctelegram::getStoredTelegramMessageText($replyMsg, $replyTopicMsgId, $topicContext);
                                    }
                                    if ($quoteText === '') {
                                        $quoteText = html_entity_decode(
                                            preg_replace('/\[file=\d+_[a-z0-9]+\]/i', '', (string)$replyMsg->msg),
                                            ENT_QUOTES | ENT_HTML5,
                                            'UTF-8'
                                        );
                                        $quoteText = trim($quoteText);
                                    }
                                    $quoteText = \erLhcoreClassExtensionLhctelegram::normalizeTelegramQuoteText($quoteText);
                                    $replyNick = $replyMsg->name_support != '' ? $replyMsg->name_support : $chat->nick;
                                    if ($history === null) {
                                        $msgText = \erLhcoreClassExtensionLhctelegram::formatTelegramQuotedText(
                                            $msgText,
                                            $replyMsg->id,
                                            $quoteText,
                                            $replyExternalId
                                        );
                                    }
                                    $metaMsg['content']['quote'] = [
                                        'id' => $replyMsg->id,
                                        'text' => $quoteText,
                                        'nick' => $replyNick
                                    ];
                                }
                            }

                            $msg->msg = $msgText;
                            if (!empty($metaMsg)) {
                                $msg->meta_msg = json_encode($metaMsg);
                                $msg->meta_msg_array = $metaMsg;
                            }
                            $msg->chat_id = $chat->id;
                            $msg->user_id = $messageUserId;
                            $msg->time = time();
                            $msg->name_support = $operator->user->name_support;
                            \LiveHelperChat\Models\Departments\UserDepAlias::getAlias(['scope' => 'msg', 'msg' => &$msg, 'chat' => &$chat, 'user_id' => $messageUserId]);

                            \erLhcoreClassChat::getSession()->save($msg);

                            $db = \ezcDbInstance::get();
                            $stmt = $db->prepare('UPDATE lh_chat SET status = :status, user_status = :user_status, last_msg_id = :last_msg_id, last_op_msg_time = :last_op_msg_time, has_unread_op_messages = :has_unread_op_messages, unread_op_messages_informed = :unread_op_messages_informed WHERE id = :id');
                            $stmt->bindValue(':id',$chat->id,\PDO::PARAM_INT);
                            $stmt->bindValue(':last_msg_id',$msg->id,\PDO::PARAM_INT);
                            $stmt->bindValue(':last_op_msg_time',time(),\PDO::PARAM_INT);
                            $stmt->bindValue(':has_unread_op_messages',1,\PDO::PARAM_INT);
                            $stmt->bindValue(':unread_op_messages_informed',0,\PDO::PARAM_INT);

                            $chat->last_msg_id = $msg->id;
                            $chat->last_op_msg_time = time();
                            $chat->has_unread_op_messages = 1;
                            $chat->unread_op_messages_informed = 0;

                            $ownerChanged = false;
                            if ($operator->user->invisible_mode == 0) { // Change status only if it's not internal command
                                if ($chat->status == \erLhcoreClassModelChat::STATUS_PENDING_CHAT) {
                                    $chat->status = \erLhcoreClassModelChat::STATUS_ACTIVE_CHAT;
                                    $chat->wait_time = time() - ($chat->pnd_time > 0 ? $chat->pnd_time : $chat->time);
                                    $chat->user_id = $operator->user_id;
                                    $ownerChanged = true;
                                }
                            }

                            $stmt->bindValue(':user_status',$chat->user_status,\PDO::PARAM_INT);
                            $stmt->bindValue(':status',$chat->status,\PDO::PARAM_INT);
                            $stmt->execute();

                            if ($chat->status == \erLhcoreClassModelChat::STATUS_CLOSED_CHAT) {
                                $data = [
                                    'chat_id' => $chat_id,
                                    'message_thread_id' => $message->getMessageThreadId(),
                                    'text'    => "You sent a message to a closed chat!",
                                ];
                                Request::sendMessage($data);
                            }

                            if ($ownerChanged === true || $chat->status == \erLhcoreClassModelChat::STATUS_BOT_CHAT || $chat->status == \erLhcoreClassModelChat::STATUS_PENDING_CHAT) {

                                $userData = $operator->user;

                                if ($userData->invisible_mode == 0) {

                                    $db = \ezcDbInstance::get();
                                    $db->beginTransaction();
                                    
                                    $chat->syncAndLock('status');

                                    $chat->status = \erLhcoreClassModelChat::STATUS_ACTIVE_CHAT;

                                    $chat->pnd_time = time() - 2;
                                    $chat->wait_time = 1;

                                    $chat->user_id = $operator->user_id;

                                    // User status in event of chat acceptance
                                    $chat->usaccept = $userData->hide_online;
                                    $chat->operation_admin = "lhinst.updateVoteStatus(".$chat->id.");";
                                    $chat->saveThis();

                                    $db->commit();

                                    // If chat is transferred to pending state we don't want to process any old events
                                    \erLhcoreClassGenericBotWorkflow::removePreviousEvents($chat->id);

                                    \erLhcoreClassChatEventDispatcher::getInstance()->dispatch('chat.data_changed',array('chat' => & $chat, 'user_data' => $userData ));

                                    \erLhcoreClassChatEventDispatcher::getInstance()->dispatch('chat.accept',array('chat' => & $chat, 'user_data' => $userData ));

                                    \erLhcoreClassChat::updateActiveChats($chat->user_id);

                                    if ($chat->department !== false) {
                                        \erLhcoreClassChat::updateDepartmentStats($chat->department);
                                    }

                                    $options = $chat->department->inform_options_array;

                                    \erLhcoreClassChatWorkflow::chatAcceptedWorkflow(array('department' => $chat->department,'options' => $options),$chat);




                                    $data = [
                                        'chat_id' => $chat_id,
                                        'message_thread_id' => $message->getMessageThreadId(),
                                        'parse_mode' => 'HTML',
                                        'text'    => "<b>[System assistant]</b> <i>" . htmlspecialchars($userData->name_official) . "</i> " . \erTranslationClassLhTranslation::getInstance()->getTranslation('module/telegram','was assigned as a chat operator! Type /chat for more information.'),
                                    ];
                                    Request::sendMessage($data);
                                }
                            }

                            // We dispatch same event as we were using desktop client, because it force admins and users to resync chat for new messages
                            // This allows NodeJS users to know about new message. In this particular case it's admin users
                            // If operator has opened chat instantly sync
                            if (isset($msg) && !in_array($msg->id, $messagesProcessed)) {
                                $chat->last_message = $msg;
                                \erLhcoreClassChatEventDispatcher::getInstance()->dispatch('chat.web_add_msg_admin', array(
                                    'chat' => & $chat,
                                    'msg' => & $msg,
                                    'always_process' => $alwaysProcess
                                ));
                            }

                            // If operator has closed a chat we need force back office sync
                            \erLhcoreClassChatEventDispatcher::getInstance()->dispatch('chat.nodjshelper_notify_delay', array(
                                'chat' => & $chat
                            ));

                        } else {

                            if (isset($msg)) {
                                $chat->last_message = $msg;
                            }

                            if (isset($msg) && !in_array($msg->id, $messagesProcessed)) {
                                \erLhcoreClassChatEventDispatcher::getInstance()->dispatch('chat.web_add_msg_admin', array('msg' => & $msg,'chat' => & $chat));
                            }

                        }

                        return Request::emptyResponse();

                    } else {
                        $data = [
                            'chat_id' => $chat_id,
                            'message_thread_id' => $message->getMessageThreadId(),
                            'text'    => \erTranslationClassLhTranslation::getInstance()->getTranslation('module/telegram','Chat could not be found!'),
                        ];

                        return Request::sendMessage($data);
                    }
                }

                // A mail topic: the text goes to the customer as a reply e-mail
                $mailReply = \LiveHelperChatExtension\lhctelegram\providers\TelegramMailTopics::operatorReply($tBot, $message, $operator, $text, $type);
                if ($mailReply !== null) {
                    return $mailReply;
                }

            } elseif ($type != 'forum_topic_created' && $type != 'forum_topic_edited') {
                $data = [
                    'chat_id' => $chat_id,
                    'message_thread_id' => $message->getMessageThreadId(),
                    'text'    => "Operator could not be found! Have you registered yourself within Live Helper Chat [".$type."]",
                ];
                return Request::sendMessage($data);
            }
        }

        return Request::emptyResponse();
    }
}
