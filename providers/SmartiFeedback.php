<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/**
 * Atomic guards for the native feedback triggers, never a sender or an AI client.
 * Native conditions cannot atomically claim a message, validate an asynchronous
 * result against a newer visitor reply, merge metadata into original messages,
 * or restore bot status atomically after an asynchronous REST callback.
 * Timer triggers already hold LHC's chat row lock until their native actions finish.
 */
class SmartiFeedback
{
    private const INVITE_DELAY = 43200;
    private const SILENT_DELAY = 86400;
    private const THANKS_DELAY = 60;
    private const REQUEST_TIMEOUT = 90;
    private const MAX_REQUESTS = 3;
    private static $templates;

    public static function handle($params)
    {
        $events = [
            'smarti_feedback_claim_invite' => 'claimInvite',
            'smarti_feedback_mark_invite' => 'markInvite',
            'smarti_feedback_claim' => 'claim',
            'smarti_feedback_apply' => 'apply',
            'smarti_feedback_close' => 'close',
        ];
        $event = $params['render'] ?? '';
        if (!isset($events[$event]) || !isset($params['chat'])) {
            return;
        }
        $chat = $params['chat'];
        $db = \ezcDbInstance::get();
        $db->beginTransaction();
        try {
            $chat->syncAndLock();
            unset($chat->chat_variables_array);
            $vars = (array)$chat->chat_variables_array;
            $before = $vars;
            $route = self::{$events[$event]}($chat, $vars, time());
            if ($vars !== $before) {
                $chat->chat_variables = json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $chat->chat_variables_array = $vars;
                $chat->updateThis(['update' => ['chat_variables']]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
        return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => $route];
    }

    private static function scope($chat): bool
    {
        // Department 4 is LHC's dedicated synthetic-test department.
        return in_array((int)$chat->dep_id, SmartiConfig::depIds(), true)
            && in_array((int)$chat->iwh_id, [0, 11, 12], true)
            && !in_array((int)$chat->theme_id, SmartiConfig::excludedThemeIds(), true)
            && in_array((int)$chat->gbot_id, [0, SmartiConfig::botId()], true);
    }

    private static function available($chat, array $vars): bool
    {
        if (!self::scope($chat) || (string)($vars['pd_consent'] ?? '') !== '1'
            || !in_array((int)$chat->status, [1, 5], true)
            || !in_array((int)$chat->status_sub, [0, 1, 4], true)
            || !empty($vars['smarty_ai_busy']) || !empty($vars['smarty_ai_pending'])
            || !empty($vars['sd_order_pending'])) {
            return false;
        }
        $stmt = \ezcDbInstance::get()->prepare('SELECT content FROM lh_generic_bot_chat_event WHERE chat_id = :chat');
        $stmt->execute([':chat' => (int)$chat->id]);
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $content) {
            $callbacks = json_decode($content, true)['callback_list'] ?? [];
            if (!$callbacks) {
                return false;
            }
            foreach ($callbacks as $callback) {
                $event = $callback['content'] ?? [];
                // The classifier itself is an asynchronous native REST chat event.
                // It must keep suppressing duplicate/burst webhooks while queued.
                if (($event['type'] ?? '') !== 'rest_api'
                    || ($event['action']['content']['rest_api_method'] ?? '') !== 'feedbackClassify'
                    || !in_array((int)($event['msg_id'] ?? 0), array_merge(
                        $vars['sd_feedback']['claimed_ids'] ?? [], $vars['sd_feedback']['source_ids'] ?? []
                    ), true)) {
                    return false;
                }
            }
        }
        $stmt = \ezcDbInstance::get()->prepare('SELECT 1 FROM lh_generic_bot_pending_event WHERE chat_id = :chat LIMIT 1');
        $stmt->execute([':chat' => (int)$chat->id]);
        if ($stmt->fetchColumn()) {
            return false;
        }
        return true;
    }

    private static function messages($chat): array
    {
        $stmt = \ezcDbInstance::get()->prepare('SELECT id, time, user_id, msg, meta_msg FROM lh_msg WHERE chat_id = :chat ORDER BY id DESC LIMIT 128');
        $stmt->execute([':chat' => (int)$chat->id]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private static function meta(array $msg): array
    {
        $meta = json_decode($msg['meta_msg'] ?: '{}', true);
        return is_array($meta) ? $meta : [];
    }

    private static function notice(array $msg): bool
    {
        $content = self::meta($msg)['content'] ?? [];
        return !empty($content['auto_responder']) || !empty($content['attr_options']['smarti_feedback_notice'])
            || !empty($content['attr_options']['ignore_rest_api']);
    }

    private static function normalize(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/[*_`>#\s]+/u', ' ', $text)));
    }

    private static function template(array $msg): bool
    {
        if ((int)$msg['user_id'] !== -2) {
            return false;
        }
        if (self::$templates === null) {
            self::$templates = [];
            $stmt = \ezcDbInstance::get()->prepare('SELECT t.actions FROM lh_generic_bot_trigger t JOIN lh_generic_bot_group g ON g.id=t.group_id WHERE g.bot_id=?');
            $stmt->execute([SmartiConfig::botId()]);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $actions) {
                foreach (json_decode($actions ?: '[]', true) ?: [] as $action) {
                    if (($action['type'] ?? '') !== 'text') {
                        continue;
                    }
                    foreach (preg_split('/\n|\{[a-z0-9_]+__|\|[a-z0-9_]+__|\}/u', $action['content']['text'] ?? '') as $line) {
                        $line = self::normalize($line);
                        if (mb_strlen($line) >= 25 && strpos($line, '{') === false && strpos($line, 'args.') === false) {
                            self::$templates[$line] = true;
                        }
                    }
                }
            }
        }
        foreach (explode("\n", $msg['msg']) as $line) {
            if (isset(self::$templates[self::normalize($line)])) {
                return true;
            }
        }
        return false;
    }

    private static function answer(array $msgs): ?array
    {
        foreach ($msgs as $msg) {
            if (((int)$msg['user_id'] > 0 || (int)$msg['user_id'] === -2)
                && trim($msg['msg']) !== '' && !self::notice($msg) && !self::template($msg)) {
                return $msg;
            }
        }
        return null;
    }

    private static function promise(string $text): bool
    {
        // Native pending/handoff flags are checked separately; an operator's free
        // text promise has no structured LHC field and must conservatively wait.
        return (bool)preg_match('/(?:\b(?:проверю|уточню|посмотрю|пришлю|перезвоню|подождите|ожидайте|подпишем)\b|верн(?:усь|ёмся|емся)\s+с\s+ответом|переда(?:м|л[аи]?)\s+(?:вопрос|запрос|информацию)|ожида(?:ем|ется)\s+ответ)/iu', $text);
    }

    private static function awaitsDetails(string $text): bool
    {
        // Explicit requests for diagnostic facts indicate that the answer is
        // provisional. Do not treat generic offers of further help as a block.
        $text = self::normalize($text);
        return (bool)preg_match('~(*UCP)\b(?:уточните|сообщите|напишите|пришлите|скажите)\b.{0,90}\b(?:в\s+каких|в\s+каком|куда|какая|какие|какой|где|что\s+важнее|марки\s+и\s+годы|имя\s+сбойного|скриншот\s+(?:ошибки|результатов))\b~iu', $text);
    }

    private static function awaitingTest(array $msgs, array $vars): bool
    {
        // The !setup card asks the customer to confirm the EOBD test. Login
        // details alone are not confirmation that the requested test completed.
        if ((($vars['sd_activation_task'] ?? '') ?: ($vars['ai_action_args']['task'] ?? '')) !== 'test_access') {
            return false;
        }
        foreach ($msgs as $msg) {
            if ((int)$msg['user_id'] === 0) {
                return false;
            }
            if (preg_match('~подтвердить\s+тест\s+EOBD.{0,100}пришлите\s+экран~iu', $msg['msg'])) {
                return true;
            }
        }
        return false;
    }

    private static function acknowledgement(array $msg): bool
    {
        return !self::media($msg) && (bool)preg_match('/^(?:(?:спасибо(?:\s+большое)?|большое\s+спасибо|благодарю|ок(?:ей)?|ok|понятно|хорошо|ясно|вс[её]\s+(?:понятно|работает)|помогло|получилось|до\s+свидания|thank\s*you|thanks)[\s,.!👍🙏🙂😊]*)+$/iu', trim($msg['msg']));
    }

    // A customer waiting for staff to be available still has an open request,
    // even when the message begins with thanks or says the explanation was clear.
    private static function waitingForWork(array $batch): bool
    {
        $text = self::normalize(implode("\n", array_column($batch, 'msg')));
        $wait = '(?:жду|жд[её]м|ожидаю|ожидаем|буду\s+ждать|будем\s+ждать|дождусь|дожд[её]мся|подожду|подожд[её]м)';
        $work = '(?:рабоч(?:ее|его|ему|ие|их)\s+(?:врем(?:я|ени)|час(?:ы|ов)|д(?:ень|ня|ней))|начала\s+работы|открытия\s+(?:отдела|магазина)|понедельника|утра|ответа\s+(?:оператора|специалиста|менеджера))';
        return (bool)preg_match('~(*UCP)\b' . $wait . '\b.{0,80}\b' . $work . '\b~iu', $text)
            || (bool)preg_match('~(*UCP)\b(?:в\s+рабочее\s+время|в\s+понедельник|завтра)\s+(?:оформлю|оплачу|напишу|обращусь|активирую|продлю)\b~iu', $text);
    }

    // A standalone EOBD result is an activation checkpoint, not an opinion
    // about the quality of our support. Keep the next step with the assistant/operator.
    private static function testResult(array $batch): bool
    {
        foreach ($batch as $msg) {
            $text = self::normalize($msg['msg']);
            if (preg_match('~(*UCP)^(?:(?:подключение|проверка|тест|связь|диагностика)\s+(?:по\s+|через\s+|в\s+)?eobd\s+(?:(?:прош[её]л|прошла|прошло)\s+)?(?:успешн\pL*|есть|работает|не\s+(?:работает|прош[её]л|прошла|прошло))|eobd\s+(?:подключился|работает|не\s+(?:работает|подключается)|успешн\pL*))[\s.!👍]*$~iu', $text)) {
                return true;
            }
        }
        return false;
    }

    private static function media(array $msg): bool
    {
        $content = self::meta($msg)['content'] ?? [];
        return trim($msg['msg']) === '' || (bool)preg_match('/\[(?:file|img|audio|video|voice)(?:[=\s\]])/iu', $msg['msg'])
            || !empty($content['files']) || !empty($content['file']) || !empty($content['attachments']);
    }

    private static function claimInvite($chat, array &$vars, int $now): string
    {
        if (!empty($vars['sd_feedback']) || !self::available($chat, $vars)
            || ((int)$chat->status === 5 && (int)$chat->gbot_id !== SmartiConfig::botId())) {
            return 'continue';
        }
        $msgs = self::messages($chat);
        $answer = self::answer($msgs);
        if (!$answer || (int)$answer['time'] > $now - self::INVITE_DELAY || self::promise($answer['msg']) || self::awaitsDetails($answer['msg']) || self::awaitingTest($msgs, $vars)) {
            return 'continue';
        }
        foreach ($msgs as $msg) {
            if ((int)$msg['user_id'] === 0 && (int)$msg['time'] > $now - self::INVITE_DELAY) {
                return 'continue';
            }
            if ((int)$msg['id'] > (int)$answer['id'] && (int)$msg['user_id'] === 0) {
                $menuFb = self::meta($msg)['content']['sd_menu_feedback'] ?? null;
                if (is_array($menuFb) && ($menuFb['outcome'] ?? '') === 'helped') {
                    return 'continue';
                }
                if (!self::acknowledgement($msg)) {
                    return 'continue';
                }
            }
        }
        $vars['sd_feedback'] = [
            'phase' => 'inviting', 'origin_status' => (int)$chat->status, 'origin_user_id' => (int)$chat->user_id,
            'anchor_id' => (int)$answer['id'], 'anchor_at' => (int)$answer['time'],
            'reserved_at' => $now, 'attempts' => 0, 'claimed_ids' => [], 'processed_msg_id' => 0,
        ];
        return 'invite';
    }

    private static function markInvite($chat, array &$vars, int $now): string
    {
        $state = &$vars['sd_feedback'];
        if (!is_array($state) || ($state['phase'] ?? '') !== 'inviting') {
            return 'continue';
        }
        foreach (self::messages($chat) as $msg) {
            $attr = self::meta($msg)['content']['attr_options'] ?? [];
            if ((int)$msg['user_id'] === -2 && ($attr['sd_feedback_notice'] ?? '') === 'invite'
                && (int)$msg['id'] > $state['anchor_id']) {
                $state['phase'] = 'waiting';
                $state['invited_at'] = (int)$msg['time'];
                $state['invite_msg_id'] = (int)$msg['id'];
                $state['silent_close_at'] = max($state['anchor_at'] + self::SILENT_DELAY, $state['invited_at'] + self::INVITE_DELAY);
                self::tagNotice($chat, $msg);
                return 'marked';
            }
        }
        return 'continue';
    }

    private static function interrupted($chat, array $state, array $msgs): bool
    {
        $answer = self::answer($msgs);
        return (int)$chat->status !== 1 || (int)$chat->user_id !== (int)$state['origin_user_id']
            || !$answer || (int)$answer['id'] !== (int)$state['anchor_id'];
    }

    private static function resume($chat, array &$vars, bool $human = false): string
    {
        $bot = !$human && (int)($vars['sd_feedback']['origin_status'] ?? 1) === 5
            && self::available($chat, $vars)
            && !self::interrupted($chat, $vars['sd_feedback'], self::messages($chat));
        $vars['sd_feedback']['phase'] = 'continued';
        $vars['sd_feedback_route'] = 'continue';
        unset($vars['sd_feedback_input'], $vars['sd_feedback_result']);
        if ($bot) {
            // An asynchronous REST callback has no outer transaction. Restore
            // status under this lock so a subsequent native action cannot undo
            // an operator takeover or closure that happened after validation.
            $chat->status = 5;
            $chat->updateThis(['update' => ['status']]);
            return 'resume_bot';
        }
        return (int)$chat->status === 1 && self::scope($chat) ? 'resume_human' : 'ignore';
    }

    private static function visitors(array $msgs, array $state): array
    {
        $batch = [];
        foreach ($msgs as $msg) {
            if ((int)$msg['user_id'] === 0 && (int)$msg['id'] > (int)$state['invite_msg_id']
                && (int)$msg['id'] > (int)$state['processed_msg_id']) {
                $batch[] = $msg;
            }
        }
        return array_reverse($batch);
    }

    private static function signature(array $batch): string
    {
        return hash('sha256', json_encode(array_map(static function ($msg) {
            // Delivery/topic mappings are independently updated while REST runs.
            // Only a semantic text/media change invalidates this classification.
            return [(int)$msg['id'], $msg['msg'], self::media($msg)];
        }, $batch), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private static function claim($chat, array &$vars, int $now): string
    {
        if (!isset($vars['sd_feedback']) || ($vars['sd_feedback']['phase'] ?? '') === 'continued') {
            if (isset($vars['sd_feedback_route'])) {
                $vars['sd_feedback_route'] = 'continue';
            }
            return 'continue';
        }
        $route = self::claimRoute($chat, $vars, $now);
        $vars['sd_feedback_route'] = $route;
        return $route;
    }

    private static function claimRoute($chat, array &$vars, int $now): string
    {
        $state = &$vars['sd_feedback'];
        $msgs = self::messages($chat);
        if ((int)$chat->status === 0) {
            self::resume($chat, $vars, true);
            return 'continue';
        }
        if (!self::available($chat, $vars) || self::interrupted($chat, $state, $msgs)) {
            return self::resume($chat, $vars, true);
        }
        if (in_array($state['phase'], ['inviting', 'closing'], true) || empty($state['invite_msg_id'])) {
            return 'wait';
        }
        $batch = self::visitors($msgs, $state);
        if (!$batch) {
            return 'wait';
        }
        if ($state['phase'] === 'classifying' && $now - (int)$state['claimed_at'] <= self::REQUEST_TIMEOUT) {
            return 'wait';
        }
        $latest = (int)end($batch)['id'];
        if ((int)$state['attempts'] >= self::MAX_REQUESTS || in_array($latest, $state['claimed_ids'], true)) {
            return self::resume($chat, $vars);
        }
        // Truncation would silently lose earlier feedback or an unresolved question.
        // Oversized/media batches are therefore returned to the ordinary workflow.
        $text = implode("\n\n", array_column($batch, 'msg'));
        if (count($batch) > 8 || mb_strlen($text) > 8000 || array_filter($batch, [self::class, 'media']) || self::waitingForWork($batch) || self::testResult($batch)) {
            return self::resume($chat, $vars);
        }
        $state['phase'] = 'classifying';
        $state['attempts']++;
        $state['claimed_ids'][] = $latest;
        $state['request_id'] = $latest;
        $state['source_ids'] = array_map('intval', array_column($batch, 'id'));
        $state['source_hash'] = self::signature($batch);
        $state['claimed_at'] = $now;
        $answer = self::answer($msgs);
        $vars['sd_feedback_input'] = json_encode([
            'request_id' => $latest, 'message' => $text,
            'context' => mb_substr($answer['msg'] ?? '', 0, 2000),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $vars['sd_feedback_result'] = '';
        return 'classify';
    }

    private static function apply($chat, array &$vars, int $now): string
    {
        $route = self::applyRoute($chat, $vars, $now);
        $vars['sd_feedback_apply_route'] = $route;
        return $route;
    }

    private static function applyRoute($chat, array &$vars, int $now): string
    {
        if (!isset($vars['sd_feedback']) || ($vars['sd_feedback']['phase'] ?? '') !== 'classifying') {
            return 'ignore';
        }
        $state = &$vars['sd_feedback'];
        $msgs = self::messages($chat);
        if (!self::available($chat, $vars) || self::interrupted($chat, $state, $msgs)) {
            return self::resume($chat, $vars, true);
        }
        $raw = $vars['sd_feedback_result'] ?? '';
        $result = is_array($raw) ? $raw : json_decode((string)$raw, true);
        if (is_array($result) && isset($result['request_id']) && (int)$result['request_id'] !== (int)$state['request_id']) {
            return 'ignore';
        }
        $batch = self::visitors($msgs, $state);
        if (self::signature($batch) !== $state['source_hash']) {
            $state['phase'] = 'waiting';
            unset($vars['sd_feedback_input'], $vars['sd_feedback_result']);
            return 'stale';
        }
        if (self::waitingForWork($batch) || self::testResult($batch)) {
            return self::resume($chat, $vars);
        }
        $valid = is_array($result) && isset($result['request_id'], $result['kind'], $result['sentiment'], $result['needs_help'])
            && is_int($result['request_id']) && $result['request_id'] === $state['request_id']
            && in_array($result['kind'], ['feedback_only', 'question', 'mixed', 'uncertain'], true)
            && in_array($result['sentiment'], ['positive', 'negative', 'neutral', 'suggestion'], true)
            && is_bool($result['needs_help']);
        if (!$valid) {
            $state['kind'] = 'uncertain';
            return self::resume($chat, $vars);
        }
        if ($result['kind'] === 'feedback_only' && $result['needs_help']) {
            $result['kind'] = 'mixed';
        }
        if ($result['kind'] !== 'feedback_only') {
            $result['needs_help'] = true;
        }
        $state['kind'] = $result['kind'];
        $state['needs_help'] = $result['needs_help'];
        $state['processed_msg_id'] = $state['request_id'];
        if (in_array($result['kind'], ['feedback_only', 'mixed'], true)) {
            foreach ($batch as $msg) {
                self::tagFeedback($chat, $msg, [
                    'kind' => $result['kind'], 'sentiment' => $result['sentiment'], 'needs_help' => $result['needs_help'],
                    'invite_msg_id' => $state['invite_msg_id'], 'requested_at' => $state['claimed_at'], 'classified_at' => $now,
                ]);
            }
        }
        unset($vars['sd_feedback_input'], $vars['sd_feedback_result']);
        if ($result['kind'] !== 'feedback_only') {
            return self::resume($chat, $vars);
        }
        $state['phase'] = 'feedback';
        $state['close_after'] = $now + self::THANKS_DELAY;
        foreach ($batch as $msg) {
            $state['processed_source_hashes'][(int)$msg['id']] = self::signature([$msg]);
        }
        $vars['sd_feedback_route'] = 'wait';
        if (!empty($state['thanks_reserved_at'])) {
            return 'ignore';
        }
        $state['thanks_reserved_at'] = $now;
        return 'feedback_only';
    }

    private static function tagFeedback($chat, array $msg, array $feedback): void
    {
        self::saveMeta($chat, $msg, ['smarti_feedback' => $feedback]);
    }

    private static function tagNotice($chat, array $msg): void
    {
        self::saveMeta($chat, $msg, ['auto_responder' => true]);
    }

    private static function saveMeta($chat, array $msg, array $patch, array $remove = []): void
    {
        $stmt = \ezcDbInstance::get()->prepare('SELECT meta_msg FROM lh_msg WHERE id=:id AND chat_id=:chat AND user_id=:user FOR UPDATE');
        $keys = [':id' => (int)$msg['id'], ':chat' => (int)$chat->id, ':user' => (int)$msg['user_id']];
        $stmt->execute($keys);
        $raw = $stmt->fetchColumn();
        if ($raw === false) {
            return;
        }
        $meta = json_decode($raw ?: '{}', true);
        $meta = is_array($meta) ? $meta : [];
        $meta['content'] = array_replace(is_array($meta['content'] ?? null) ? $meta['content'] : [], $patch);
        foreach ($remove as $key) {
            unset($meta['content'][$key]);
        }
        $stmt = \ezcDbInstance::get()->prepare('UPDATE lh_msg SET meta_msg=:meta WHERE id=:id AND chat_id=:chat AND user_id=:user');
        $stmt->execute([':meta' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)] + $keys);
    }

    private static function close($chat, array &$vars, int $now): string
    {
        $state = $vars['sd_feedback'] ?? [];
        $route = self::closeRoute($chat, $vars, $now);
        if ($state) {
            $vars['sd_feedback_close_route'] = $route;
        }
        return $route;
    }

    private static function closeRoute($chat, array &$vars, int $now): string
    {
        $state = $vars['sd_feedback'] ?? [];
        $started = ($state['phase'] ?? '') === 'inviting' ? ($state['reserved_at'] ?? $now) : ($state['claimed_at'] ?? $now);
        if (in_array($state['phase'] ?? '', ['inviting', 'classifying'], true) && $now - (int)$started > self::REQUEST_TIMEOUT) {
            if (!self::available($chat, $vars)) {
                self::resume($chat, $vars, true);
                return 'continue';
            }
            $msgs = self::messages($chat);
            $route = self::resume($chat, $vars, self::interrupted($chat, $state, $msgs));
            if ($route === 'resume_bot') {
                $hasVisitor = false;
                foreach ($msgs as $msg) {
                    if ((int)$msg['user_id'] === 0 && (int)$msg['id'] > (int)($state['processed_msg_id'] ?? 0)
                        && (!empty($state['invite_msg_id']) ? (int)$msg['id'] > (int)$state['invite_msg_id'] : (int)$msg['time'] >= (int)$state['reserved_at'])) {
                        $hasVisitor = true;
                        break;
                    }
                }
                return $hasVisitor ? 'resume_bot' : 'restore_bot';
            }
            return $route;
        }
        if (!in_array($state['phase'] ?? '', ['waiting', 'feedback'], true) || !self::available($chat, $vars)) {
            return 'continue';
        }
        $msgs = self::messages($chat);
        if (self::interrupted($chat, $state, $msgs) || self::visitors($msgs, $state)) {
            return 'continue';
        }
        if ($state['phase'] === 'waiting') {
            $answer = self::answer($msgs);
            if ($answer && (self::promise($answer['msg']) || self::awaitsDetails($answer['msg']) || self::awaitingTest($msgs, $vars))) {
                $route = self::resume($chat, $vars);
                return $route === 'resume_bot' ? 'restore_bot' : $route;
            }
        }
        if ($state['phase'] === 'feedback') {
            $byId = array_column($msgs, null, 'id');
            $changed = false;
            foreach ($state['processed_source_hashes'] ?? [] as $id => $hash) {
                if (!isset($byId[$id]) || self::signature([$byId[$id]]) !== $hash) {
                    if (isset($byId[$id])) {
                        self::saveMeta($chat, $byId[$id], [], ['smarti_feedback']);
                    }
                    $changed = true;
                }
            }
            if ($changed) {
                return self::resume($chat, $vars);
            }
            $sources = array_values(array_filter($msgs, static function ($msg) use ($state) {
                return in_array((int)$msg['id'], $state['source_ids'] ?? [], true) && (int)$msg['user_id'] === 0;
            }));
            if (self::signature(array_reverse($sources)) !== ($state['source_hash'] ?? '')) {
                foreach ($sources as $msg) {
                    self::saveMeta($chat, $msg, [], ['smarti_feedback']);
                }
                return self::resume($chat, $vars);
            }
        }
        $due = ($state['phase'] === 'feedback') ? ($state['close_after'] ?? PHP_INT_MAX) : ($state['silent_close_at'] ?? PHP_INT_MAX);
        if ($now < (int)$due) {
            return 'continue';
        }
        $vars['sd_feedback']['phase'] = 'closing';
        return 'close';
    }
}
