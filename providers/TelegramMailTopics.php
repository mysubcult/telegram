<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/**
 * Mail conversations in forum topics (bot option "Create topics for mail conversations").
 *
 * A new e-mail in a department the operator bot serves opens a topic with a card (who wrote,
 * subject, text, attachments, link to the back office); further e-mails of that conversation
 * are posted into the same topic. Text an operator writes in the topic is sent to the customer
 * as a reply e-mail through erLhcoreClassMailconvValidator::sendReply — the same call the back
 * office uses, so the reply is threaded, sent from the mailbox and copied to its Sent folder.
 *
 * Topics are lhc_telegram_chat rows with type = 2 and chat_id = mail conversation id
 * (chats use type = 1). last_msg_id is the last mail message posted into the topic.
 */
class TelegramMailTopics
{
    const TYPE_MAIL = 2;

    // Longer e-mails are cut; the full text is one click away in the back office.
    const BODY_LIMIT = 3000;
    const ATTACHMENT_LIMIT = 52428800;

    public static function registerListeners($dispatcher)
    {
        $dispatcher->listen('mail.conversation_started', self::class . '::mailReceived');
        $dispatcher->listen('mail.conversation_reply', self::class . '::mailReceived');
    }

    public static function mailReceived($params)
    {
        $mail = $params['mail'] ?? null;
        $conversation = $params['conversation'] ?? null;

        if (!($mail instanceof \erLhcoreClassModelMailconvMessage) || !($conversation instanceof \erLhcoreClassModelMailconvConversation)) {
            return;
        }

        foreach (\erLhcoreClassModelTelegramBotDep::getList(array('filter' => array('dep_id' => $conversation->dep_id))) as $botDep) {
            $bot = $botDep->bot;
            if (!($bot instanceof \erLhcoreClassModelTelegramBot) || $bot->bot_client != 1 || $bot->mail_topics != 1 || (int)$bot->group_chat_id === 0) {
                continue;
            }

            try {
                self::postMail($bot, $conversation, $mail);
            } catch (\Throwable $e) {
                self::log('Mail topic: ' . $e->getMessage(), $conversation->id);
            }
        }
    }

    public static function postMail($bot, $conversation, $mail)
    {
        // Serialize the entire conversation for this bot, including topic creation.
        $namespace = 'mail_topic_' . (int)$bot->id . '_' . (string)$bot->group_chat_id;
        if (!TelegramLiveHelperChatOperator::acquireTelegramMessageLock($conversation->id, $namespace, 30)) {
            self::log('Mail topic delivery lock unavailable', $conversation->id);
            return;
        }
        try {
            self::postMailLocked($bot, $conversation, $mail);
        } finally {
            TelegramLiveHelperChatOperator::releaseTelegramMessageLock($conversation->id, $namespace);
        }
    }

    private static function postMailLocked($bot, $conversation, $mail)
    {
        new \Longman\TelegramBot\Telegram($bot->bot_api, $bot->bot_username);

        $tChat = \erLhcoreClassModelTelegramChat::findOne(array('filter' => array('bot_id' => $bot->id, 'chat_id' => $conversation->id, 'type' => self::TYPE_MAIL)));

        if (!($tChat instanceof \erLhcoreClassModelTelegramChat)) {
            $tChat = new \erLhcoreClassModelTelegramChat();
            $tChat->bot_id = $bot->id;
            $tChat->chat_id = $conversation->id;
            $tChat->chat_id_internal = $conversation->id;
            $tChat->type = self::TYPE_MAIL;
            $tChat->tchat_id = 0;
            $tChat->ctime = time();
            $tChat->utime = time();
            $tChat->saveThis();
        }

        // A mailbox sync can hand over the same message again
        if ($tChat->last_msg_id >= $mail->id) {
            return;
        }

        $isNewTopic = $tChat->tchat_id == 0;
        if ($isNewTopic && !self::createTopic($bot, $tChat, $conversation, $mail)) {
            return;
        }

        $data = array(
            'chat_id' => $bot->group_chat_id,
            'message_thread_id' => $tChat->tchat_id,
            'parse_mode' => 'HTML',
            'link_preview_options' => json_encode(array('is_disabled' => true)),
            'text' => $isNewTopic ? self::buildCard($conversation, $mail) : self::buildMessage($conversation, $mail)
        );

        $sendData = \Longman\TelegramBot\Request::sendMessage($data);

        // The topic was deleted in Telegram: open a new one with the full card
        if (!$sendData->isOk() && $sendData->getErrorCode() == 400 && (str_contains($sendData->getDescription(), 'message thread not found') || str_contains($sendData->getDescription(), 'TOPIC_DELETED'))) {
            if (!self::createTopic($bot, $tChat, $conversation, $mail)) {
                return;
            }
            $data['message_thread_id'] = $tChat->tchat_id;
            $data['text'] = self::buildCard($conversation, $mail);
            $sendData = \Longman\TelegramBot\Request::sendMessage($data);
        }

        if (!$sendData->isOk()) {
            self::log('Mail topic sendMessage [' . $sendData->getErrorCode() . '] ' . $sendData->getDescription(), $conversation->id);
            return;
        }

        $tChat->last_msg_id = $mail->id;
        $tChat->utime = time();
        $tChat->updateThis(array('update' => array('last_msg_id', 'utime')));

        // Commit the acknowledged text cursor first: a replay must never resend files
        // that Telegram may already have accepted. Failed files remain available in LHC.
        if ((int)$mail->conversation_id === (int)$conversation->id && (int)$mail->response_type !== \erLhcoreClassModelMailconvMessage::RESPONSE_INTERNAL) {
            self::forwardAttachments($bot, $tChat, $conversation, $mail, $sendData->getResult()->getMessageId());
        }
    }

    private static function forwardAttachments($bot, $tChat, $conversation, $mail, $replyId)
    {
        $descriptors = (array)$mail->attachments;
        if (!$descriptors) {
            return;
        }
        $options = (array)\erLhcoreClassModelChatConfig::fetch('mailconv_options')->data;
        $fileOptions = (array)\erLhcoreClassModelChatConfig::fetch('file_configuration')->data;
        $target = array(
            'chat_id' => $bot->group_chat_id,
            'message_thread_id' => $tChat->tchat_id,
            'reply_parameters' => array('message_id' => (int)$replyId)
        );
        self::deliverAttachments($descriptors, (array)$mail->files, (int)$mail->id, (int)$conversation->id,
            $options, $fileOptions, $target,
            static function ($path, $data) {
                return TelegramLiveHelperChatOperator::sendTelegramRequest('sendDocument', $data, $path, 'document')->isOk();
            },
            static function ($name, $reason, $fileId) use ($conversation, $target) {
                self::log('Mail attachment #' . $fileId . ' not forwarded: ' . $reason, $conversation->id);
                $data = $target;
                $data['text'] = '⚠️ Вложение «' . $name . '» не отправлено: ' . $reason . '. Откройте письмо в Live Helper Chat.';
                TelegramLiveHelperChatOperator::sendTelegramRequest('sendMessage', $data);
            });
    }

    // The descriptor list excludes embedded signature images. Resolve only files
    // belonging to this message and conversation, never a descriptor download URL.
    public static function deliverAttachments(array $descriptors, array $files, $mailId, $conversationId,
        array $options, array $fileOptions, array $target, callable $send, callable $notice)
    {
        $byId = array();
        foreach ($files as $file) {
            // Some native LHC file rows keep conversation_id=0. The parent
            // mail's conversation was checked before forwardAttachments; the
            // exact message_id still binds this file to that mail. A nonzero
            // conflicting conversation is never accepted.
            if (is_object($file) && (int)$file->message_id === $mailId
                && in_array((int)$file->conversation_id, [0, $conversationId], true)) {
                $byId[(int)$file->id] = $file;
            }
        }
        $seen = array();
        foreach ($descriptors as $descriptor) {
            $id = (int)($descriptor['id'] ?? 0);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $file = $byId[$id] ?? null;
            $name = self::attachmentFilename($file->name ?? $descriptor['name'] ?? '', $file->extension ?? '');
            $reason = 'файл недоступен';
            $dir = null;
            $upload = null;
            try {
                if ($file !== null) {
                    $path = realpath((string)$file->file_path_server);
                    $root = realpath('var/storagemail');
                    if (!empty($descriptor['restricted_file'])) {
                        $reason = 'ограничение скачивания LHC';
                    } elseif ($path !== false && $root !== false && str_starts_with($path, $root . DIRECTORY_SEPARATOR)
                        && is_file($path) && is_readable($path)) {
                        $reason = self::attachmentRestriction($file, $path, $options, $fileOptions);
                        if ($reason === '') {
                            $reason = 'не удалось подготовить файл';
                            $dir = sys_get_temp_dir() . '/lhc_mail_tg_' . bin2hex(random_bytes(16));
                            if (mkdir($dir, 0700)) {
                                $upload = $dir . DIRECTORY_SEPARATOR . $name;
                                if (copy($path, $upload)) {
                                    $reason = 'Telegram не подтвердил отправку';
                                    if ($send($upload, $target)) {
                                        $reason = '';
                                    }
                                }
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Do not log exceptions that might contain credentials or file paths.
                $reason = 'ошибка обработки или отправки файла';
            } finally {
                if ($upload !== null) {
                    @unlink($upload);
                }
                if ($dir !== null) {
                    @rmdir($dir);
                }
            }
            if ($reason !== '') {
                try {
                    $notice($name, $reason, $id);
                } catch (\Throwable $e) {
                    // A failed warning must not prevent processing later attachments.
                }
            }
        }
    }

    public static function attachmentFilename($name, $extension)
    {
        $name = trim(preg_replace('/[\x00-\x1f\x7f\/\\\\]/u', '_', (string)$name) ?? '', ". ");
        $extension = preg_replace('/[^a-z0-9]/i', '', (string)$extension);
        if ($name === '') {
            $name = 'attachment';
        }
        if ($extension !== '' && !str_ends_with(strtolower($name), '.' . strtolower($extension))) {
            $name .= '.' . $extension;
        }
        // Leave room for multibyte names on Linux and preserve the extension.
        if (strlen($name) > 200) {
            $suffix = $extension !== '' ? '.' . $extension : '';
            $name = mb_strcut($name, 0, 200 - strlen($suffix), 'UTF-8') . $suffix;
        }
        return $name;
    }

    public static function attachmentRestriction($file, $path, array $options, array $fileOptions)
    {
        $extension = strtolower((string)$file->extension);
        // A shared Telegram group cannot assert any individual operator's restricted
        // download permission. Only publicly allowed types may leave LHC.
        if (($options['file_download_mode'] ?? 0) == 1
            && (isset($options['allowed_extensions_public']) || isset($options['allowed_extensions_restricted']))
            && !in_array($extension, explode('|', strtolower((string)($options['allowed_extensions_public'] ?? ''))), true)) {
            return 'ограничение скачивания LHC';
        }
        $size = filesize($path);
        if ($size === false || $size === 0) {
            return 'файл недоступен';
        }
        if ($size > self::ATTACHMENT_LIMIT) {
            return 'размер превышает 50 МБ';
        }
        if (($options['check_suspicious_pdf'] ?? 0) == 1 && $extension === 'pdf'
            && !\LiveHelperChat\mailConv\helpers\ValidationHelper::isValidPDF($path)) {
            return 'подозрительное содержимое PDF';
        }
        if (($fileOptions['mail_img_download_policy'] ?? 0) == 1
            && in_array($extension, \erLhcoreClassMailconvParser::IMAGE_EXTENSIONS, true)
            && !in_array($extension, explode('|', (string)($fileOptions['mail_img_verify_skip'] ?? '')), true)) {
            $dimensions = @getimagesize($path);
            if ($dimensions === false) {
                return 'изображение не проверено LHC';
            }
            $minimum = (int)($fileOptions['mail_img_verify_min_dim'] ?? 100);
            if ($dimensions[0] > $minimum || $dimensions[1] > $minimum) {
                $verification = $file->meta_msg_array['verified'] ?? array();
                if (empty($verification['success']) || !empty($verification['sensitive'])) {
                    return 'изображение не разрешено к скачиванию LHC';
                }
            }
        }
        return '';
    }

    public static function createTopic($bot, $tChat, $conversation, $mail)
    {
        $customer = self::getCustomer($mail);

        $data = array(
            'chat_id' => $bot->group_chat_id,
            'name' => mb_substr((class_exists(TelegramTopicIcons::class) && method_exists(TelegramTopicIcons::class, 'topicPrefix') ? TelegramTopicIcons::topicPrefix($bot, $conversation->department) : '[' . (string)$conversation->department . ']') . ' ' . ($customer['name'] !== '' ? $customer['name'] : $customer['email']) . ' #' . $conversation->id . ' | ' . (string)$mail->subject, 0, 128)
        );

        // Topic icon chosen for the department of the bot, when providers/TelegramTopicIcons.php is present
        if (class_exists(TelegramTopicIcons::class)) {
            $data = TelegramTopicIcons::addIcon($bot, $conversation->department, $data);
        }

        $sendData = \Longman\TelegramBot\Request::send('createForumTopic', $data);

        if (!$sendData->isOk()) {
            self::log('Mail topic createForumTopic [' . $sendData->getErrorCode() . '] ' . $sendData->getDescription(), $conversation->id);
            return false;
        }

        $tChat->tchat_id = $sendData->getResult()->getMessageThreadId();
        $tChat->updateThis(array('update' => array('tchat_id')));

        return true;
    }

    // First message of a mail topic: who, subject, text, attachments, link — like the chat card
    public static function buildCard($conversation, $mail)
    {
        $customer = self::getCustomer($mail);

        $lines = array('✉️ <b>#' . (int)$conversation->id . '</b> · ' . self::html((string)$conversation->department));

        $who = array();
        if ($customer['name'] !== '') {
            $who[] = '👤 ' . self::html($customer['name']);
        }
        $who[] = '<code>' . self::html($customer['email']) . '</code>';
        $lines[] = implode(' · ', $who);

        if (trim((string)$mail->subject) !== '') {
            $lines[] = '📝 <b>' . self::html((string)$mail->subject) . '</b>';
        }

        $lines[] = '─────────────';

        return implode("\n", $lines) . "\n" . self::buildBody($conversation, $mail);
    }

    // Next e-mails of the conversation
    public static function buildMessage($conversation, $mail)
    {
        $customer = self::getCustomer($mail);

        return '👤 [' . self::html($customer['name'] !== '' ? $customer['name'] : $customer['email']) . ']:' . "\n" . self::buildBody($conversation, $mail);
    }

    public static function buildBody($conversation, $mail)
    {
        $lines = array();

        $text = self::getMailText($mail);
        if ($text !== '') {
            $lines[] = self::html($text);
        }

        $attachments = self::formatAttachments((array)$mail->attachments);
        if ($attachments !== '') {
            $lines[] = $attachments;
        } elseif (self::isReceiptHeadingOnly($mail)) {
            $lines[] = 'ℹ️ <i>В письме только заголовок квитанции, номер и дата заказа. Файла и ссылки на квитанцию нет.</i>';
        }

        $url = self::getConversationUrl($conversation);
        if ($url !== '') {
            $lines[] = '🔗 <a href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . ($attachments !== '' ? 'Открыть письмо и вложения в Live Helper Chat' : 'Live Helper Chat') . '</a>';
        }

        return implode("\n\n", $lines);
    }

    // LHC exposes attachment descriptors as arrays. The list and authenticated
    // conversation link remain useful for files that cannot be sent to Telegram.
    public static function formatAttachments(array $files)
    {
        if (!$files) {
            return '';
        }
        $names = array();
        foreach (array_slice($files, 0, 3) as $file) {
            $name = trim((string)(((array)$file)['name'] ?? ''));
            if ($name === '') {
                $name = 'Файл без названия';
            }
            if (mb_strlen($name) > 80) {
                $name = mb_substr($name, 0, 79) . '…';
            }
            $names[] = self::html($name);
        }
        $more = count($files) - count($names);
        return '📎 Вложения (' . count($files) . '): ' . implode(', ', $names) . ($more > 0 ? ' и ещё ' . $more : '');
    }

    /**
     * Who to answer: the first Reply-To address that is not the mailbox itself, else the sender.
     * Forms and shops usually send from their own address with the customer in Reply-To.
     */
    public static function getCustomer($mail)
    {
        $mailboxAddress = is_object($mail->mailbox) ? mb_strtolower((string)$mail->mailbox->mail) : '';

        foreach ((array)$mail->reply_to_data_keyed as $email => $name) {
            if (mb_strtolower((string)$email) !== $mailboxAddress && mb_strtolower((string)$email) !== mb_strtolower((string)$mail->from_address)) {
                return array('email' => (string)$email, 'name' => trim((string)$name) !== '' ? trim((string)$name) : trim((string)$mail->from_name));
            }
        }

        return array('email' => (string)$mail->from_address, 'name' => trim((string)$mail->from_name));
    }

    // Plain text of the e-mail without the quoted history of previous messages
    private static function plainHtml($body)
    {
        $html = preg_replace('#<(style|script|head)\b[^>]*>.*?</\1>#is', '', $body);
        $html = preg_replace('#<(br|/p|/div|/tr|/li|/h[1-6])\b[^>]*>#i', "\n", $html);
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function isReceiptHeadingOnly($mail)
    {
        // SmartDiag orders inbox only. Check both full parts before removing quotes or truncating.
        if ((int)($mail->mailbox_id ?? 0) !== 7 || (int)($mail->is_external ?? 0) !== 1 ||
            (int)($mail->has_attachment ?? 1) !== 0 || !empty($mail->attachments)) {
            return false;
        }
        $html = (string)$mail->body;
        if (preg_match('~<(?:img|a|object|svg|picture|iframe|embed|video|audio)\b|href\s*=|https?:|www\.|cid:|data:|url\s*\(~i', $html)) {
            return false;
        }
        $pattern = '~^\s*Квитанция\s+по\s+заказу\s*№\s*SD-\d{8}-[A-F0-9]{6}\s+от\s+\d{1,2}\s+[а-яё]+\s+\d{4}\s+г\.?\s+в\s+\d{1,2}:\d{2}\s*$~iuD';
        $plain = trim((string)$mail->alt_body);
        return ($plain !== '' || trim($html) !== '') &&
            ($plain === '' || preg_match($pattern, $plain)) &&
            (trim($html) === '' || preg_match($pattern, self::plainHtml($html)));
    }

    public static function getMailText($mail)
    {
        $text = trim((string)$mail->alt_body);
        if ($text === '') {
            $text = self::plainHtml((string)$mail->body);
        }

        $lines = array();
        foreach (preg_split('/\R/u', $text) as $line) {
            $trimmed = trim($line);
            if (
                strpos($trimmed, '>') === 0 ||
                preg_match('/^-{2,}\s*(Original Message|Forwarded message|Исходное сообщение|Пересылаемое сообщение)/iu', $trimmed) ||
                (preg_match('/:$/u', $trimmed) && strpos($trimmed, '@') !== false && count($lines) > 0)
            ) {
                break;
            }
            $lines[] = rtrim($line);
        }

        $text = trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));

        if (mb_strlen($text) > self::BODY_LIMIT) {
            $text = rtrim(mb_substr($text, 0, self::BODY_LIMIT - 1)) . '…';
        }

        return $text;
    }

    public static function getConversationUrl($conversation)
    {
        $siteAddress = rtrim((string)\erConfigClassLhConfig::getInstance()->getSetting('site', 'site_address', false), '/');
        if ($siteAddress === '') {
            return '';
        }

        return $siteAddress . \erLhcoreClassDesign::baseurl('mailconv/single') . '/' . (int)$conversation->id;
    }

    /**
     * Operator wrote in a mail topic. Returns null when the topic is not a mail topic of this bot,
     * so the caller goes on with its own handling.
     */
    public static function operatorReply($tBot, $message, $operator, $text, $type)
    {
        if ($tBot->mail_topics != 1) {
            return null;
        }

        $chatId = $message->getChat()->getId();

        $tChat = \erLhcoreClassModelTelegramChat::findOne(array('filter' => array('bot_id' => $tBot->id, 'tchat_id' => $message->getMessageThreadId(), 'type' => self::TYPE_MAIL)));
        // Telegram thread ids are unique only within one group
        if (!($tChat instanceof \erLhcoreClassModelTelegramChat) || (int)$tBot->group_chat_id !== (int)$chatId) {
            return null;
        }

        // Commands are for the bot, not for the customer
        if (strpos($text, '/') === 0 || strpos($text, '!') === 0) {
            return \Longman\TelegramBot\Request::emptyResponse();
        }

        if ($text === '' || !in_array($type, array('message', 'text'), true)) {
            return self::answer($message, '⚠️ ' . \erTranslationClassLhTranslation::getInstance()->getTranslation('module/telegram', 'Only text is sent by e-mail. Attach files in Live Helper Chat.'));
        }

        $conversation = \erLhcoreClassModelMailconvConversation::fetch($tChat->chat_id);
        if (!($conversation instanceof \erLhcoreClassModelMailconvConversation)) {
            return self::answer($message, '⚠️ ' . \erTranslationClassLhTranslation::getInstance()->getTranslation('module/telegram', 'Mail conversation could not be found!'));
        }

        // Reply to the last e-mail of the customer, as the back office does
        $mail = \erLhcoreClassModelMailconvMessage::findOne(array(
            'filter' => array('conversation_id' => $conversation->id),
            'filternot' => array('response_type' => \erLhcoreClassModelMailconvMessage::RESPONSE_INTERNAL),
            'sort' => 'id DESC'
        ));
        if (!($mail instanceof \erLhcoreClassModelMailconvMessage)) {
            return self::answer($message, '⚠️ ' . \erTranslationClassLhTranslation::getInstance()->getTranslation('module/telegram', 'Mail conversation could not be found!'));
        }

        $customer = self::getCustomer($mail);

        $content = nl2br(htmlspecialchars($text, ENT_QUOTES));
        $mailbox = $conversation->mailbox;
        if (is_object($mailbox) && trim((string)$mailbox->signature) !== '') {
            $content .= '<br /><br /><div class="gmail_signature">' . self::signature($mailbox, $conversation, $operator) . '</div>';
        }

        $response = array();
        \erLhcoreClassMailconvValidator::sendReply(array(
            'content' => $content,
            'recipients' => array('reply' => array(array('email' => $customer['email'], 'name' => $customer['name'])), 'cc' => array(), 'bcc' => array()),
            'attatchements' => array()
        ), $response, $mail, $operator->user_id);

        if (empty($response['send'])) {
            $error = !empty($response['errors']) ? implode('; ', array_map('strval', $response['errors'])) : 'unknown error';
            self::log('Mail topic reply: ' . $error, $conversation->id);
            return self::answer($message, '⚠️ ' . \erTranslationClassLhTranslation::getInstance()->getTranslation('module/telegram', 'E-mail was not sent') . ': ' . self::html($error));
        }

        $conversation->lr_time = time();
        $update = array('lr_time');
        if ($conversation->status == \erLhcoreClassModelMailconvConversation::STATUS_PENDING) {
            $conversation->status = \erLhcoreClassModelMailconvConversation::STATUS_ACTIVE;
            $update[] = 'status';
        }
        if ($conversation->user_id == 0) {
            $conversation->user_id = $operator->user_id;
            $update[] = 'user_id';
        }
        $conversation->updateThis(array('update' => $update));

        \erLhcoreClassMailconvWorkflow::logInteraction('[Telegram] ' . \erTranslationClassLhTranslation::getInstance()->getTranslation('module/mailconv', 'Operator replied from Telegram topic'), is_object($operator->user) ? (string)$operator->user->name_support : '', $conversation->id);

        return self::answer($message, '✅ ✉️ <code>' . self::html($customer['email']) . '</code>');
    }

    // Mailbox signature with the same placeholders the back office reply form fills in (mailconv/getreplydata)
    public static function signature($mailbox, $conversation, $operator)
    {
        $user = is_object($operator->user) ? $operator->user : null;

        $signature = str_replace(array(
            '{operator}',
            '{department}',
            '{operator_chat_name}'
        ), array(
            $user !== null ? (string)$user->name_official : '',
            (string)$conversation->department_name,
            $user !== null ? (string)$user->name_support : ''
        ), (string)$mailbox->signature);

        return \erLhcoreClassGenericBotWorkflow::translateMessage($signature, array('chat' => $conversation));
    }

    public static function answer($message, $text)
    {
        return \Longman\TelegramBot\Request::sendMessage(array(
            'chat_id' => $message->getChat()->getId(),
            'message_thread_id' => $message->getMessageThreadId(),
            'reply_parameters' => array('message_id' => $message->getMessageId()),
            'parse_mode' => 'HTML',
            'text' => $text
        ));
    }

    public static function html($text)
    {
        return htmlspecialchars((string)$text, ENT_NOQUOTES);
    }

    public static function log($text, $objectId = 0)
    {
        \erLhcoreClassLog::write($text, \ezcLog::SUCCESS_AUDIT, array(
            'source' => 'lhc',
            'category' => 'telegram_exception',
            'line' => __LINE__,
            'file' => __FILE__,
            'object_id' => $objectId
        ));
    }
}
