<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/**
 * SmartDiag interactive menu and Ozon-style answer feedback events.
 * Pure local state & metadata handler: never sends messages or calls external APIs.
 */
class SmartiMenu
{
    private const MAX_LOG_ITEMS = 30;
    private const SUBSTANTIVE_MIN_LEN = 110;
    private const QUESTION_MAX_LEN = 180;

    public static function handle($params)
    {
        $render = $params['render'] ?? '';
        if ($render === 'smarti_should_show_feedback_btns') {
            return [
                'status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW,
                'validation_result' => self::shouldShowFeedbackButtons($params) ? 'valid' : '',
            ];
        }
        if ($render === 'smarti_record_menu_event') {
            $ok = self::recordMenuEvent($params);
            return [
                'status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW,
                'validation_result' => $ok ? 'valid' : '',
            ];
        }
        return;
    }

    private static function inScope($chat): bool
    {
        if (!is_object($chat)) {
            return false;
        }
        return (int)$chat->gbot_id === SmartiConfig::botId()
            && in_array((int)$chat->dep_id, SmartiConfig::depIds(), true)
            && in_array((int)$chat->iwh_id, [0, 11, 12], true)
            && !in_array((int)$chat->theme_id, SmartiConfig::excludedThemeIds(), true);
    }

    public static function isSubstantiveAnswer(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return false;
        }
        $len = mb_strlen($trimmed, 'UTF-8');
        // Never attach feedback buttons to a short clarifying question.
        if ($len < self::QUESTION_MAX_LEN && preg_match('/\?\s*$/u', $trimmed)) {
            return false;
        }
        if ($len >= self::SUBSTANTIVE_MIN_LEN) {
            return true;
        }
        return (bool)preg_match('/(?:https?:\/\/|смартдиаг\.рф|Подробнее:)/iu', $trimmed);
    }

    private static function shouldShowFeedbackButtons($params): bool
    {
        $chat = $params['chat'] ?? null;
        if (!self::inScope($chat)) {
            return false;
        }
        $vars = is_array($chat->chat_variables_array) ? $chat->chat_variables_array : [];
        if ((string)($vars['sd_order_pending'] ?? '') === '1'
            || (string)($vars['smarty_ai_pending'] ?? '') === '1') {
            return false;
        }
        $text = '';
        if (isset($params['replace_array']['{content_1}']) && is_string($params['replace_array']['{content_1}'])) {
            $text = $params['replace_array']['{content_1}'];
        } elseif (isset($params['content_1']) && is_string($params['content_1'])) {
            $text = $params['content_1'];
        }
        return self::isSubstantiveAnswer($text);
    }

    private static function recordMenuEvent($params): bool
    {
        $chat = $params['chat'] ?? null;
        if (!self::inScope($chat) || (int)$chat->id <= 0) {
            return false;
        }

        $db = \ezcDbInstance::get();
        $startedTx = false;
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        try {
            $chat->syncAndLock('`status`, `gbot_id`, `dep_id`, `iwh_id`, `theme_id`, `chat_variables`');
            unset($chat->chat_variables_array);
            $vars = is_array($chat->chat_variables_array) ? $chat->chat_variables_array : [];
            $raw = trim((string)($vars['sd_menu_pending_event'] ?? ''));
            $vars['sd_menu_pending_event'] = '';

            if ($raw === '' || !preg_match('/^([a-z_]{2,24}):([a-z0-9_]{1,40})$/i', $raw, $m)) {
                $chat->chat_variables = json_encode($vars, JSON_UNESCAPED_UNICODE);
                $chat->chat_variables_array = $vars;
                $chat->updateThis(['update' => ['chat_variables']]);
                if ($startedTx) {
                    $db->commit();
                }
                return false;
            }

            $type = strtolower($m[1]);
            $topic = strtolower($m[2]);
            $now = time();

            $log = $vars['sd_menu_log'] ?? [];
            if (!is_array($log)) {
                $log = [];
            }

            // Look up the latest bot message and latest visitor message in this chat.
            $botStmt = $db->prepare('SELECT id, time, meta_msg FROM lh_msg WHERE chat_id = :chat AND user_id = -2 ORDER BY id DESC LIMIT 1');
            $botStmt->execute([':chat' => (int)$chat->id]);
            $lastBot = $botStmt->fetch(\PDO::FETCH_ASSOC) ?: null;

            $refMsgId = $lastBot ? (int)$lastBot['id'] : 0;
            $source = '';

            if ($topic === 'auto' && in_array($type, ['helped', 'not_helped'], true)) {
                $botMeta = $lastBot ? (json_decode((string)($lastBot['meta_msg'] ?? ''), true) ?: []) : [];
                $botMenuTopic = (string)($botMeta['content']['attr_options']['sd_menu_topic'] ?? '');
                if ($botMenuTopic !== '') {
                    $source = 'menu';
                    $topic = $botMenuTopic;
                } else {
                    $lastLeaf = null;
                    for ($i = count($log) - 1; $i >= 0; $i--) {
                        $item = $log[$i];
                        if (is_array($item) && ($item['type'] ?? '') === 'leaf') {
                            $lastLeaf = $item;
                            break;
                        }
                    }
                    if ($lastLeaf && $lastBot && (int)($lastLeaf['ref_msg_id'] ?? 0) === $refMsgId) {
                        $source = 'menu';
                        $topic = (string)($lastLeaf['topic'] ?? 'menu');
                    } else {
                        $source = 'ai';
                        $topic = 'ai';
                    }
                }
            } elseif ($type === 'leaf') {
                $source = 'menu';
            } elseif ($type === 'to_human' || $type === 'to_ai') {
                $source = $topic;
            }

            $entry = [
                't' => $now,
                'type' => $type,
                'topic' => $topic,
                'source' => $source,
                'ref_msg_id' => $refMsgId,
            ];
            $log[] = $entry;
            if (count($log) > self::MAX_LOG_ITEMS) {
                $log = array_slice($log, -self::MAX_LOG_ITEMS);
            }
            $vars['sd_menu_log'] = $log;

            $chat->chat_variables = json_encode($vars, JSON_UNESCAPED_UNICODE);
            $chat->chat_variables_array = $vars;
            $chat->updateThis(['update' => ['chat_variables']]);

            if (in_array($type, ['helped', 'not_helped'], true)) {
                $userStmt = $db->prepare('SELECT id, meta_msg FROM lh_msg WHERE chat_id = :chat AND user_id = 0 ORDER BY id DESC LIMIT 1');
                $userStmt->execute([':chat' => (int)$chat->id]);
                $lastUser = $userStmt->fetch(\PDO::FETCH_ASSOC) ?: null;
                if ($lastUser) {
                    $meta = json_decode((string)($lastUser['meta_msg'] ?? ''), true);
                    if (!is_array($meta)) {
                        $meta = [];
                    }
                    $meta['content']['sd_menu_feedback'] = [
                        'outcome' => $type,
                        'source' => $source !== '' ? $source : 'ai',
                        'topic' => $topic,
                        'ref_msg_id' => $refMsgId,
                        'ts' => $now,
                    ];
                    $upd = $db->prepare('UPDATE lh_msg SET meta_msg = :meta WHERE id = :id AND chat_id = :chat');
                    $upd->execute([
                        ':meta' => json_encode($meta, JSON_UNESCAPED_UNICODE),
                        ':id' => (int)$lastUser['id'],
                        ':chat' => (int)$chat->id,
                    ]);
                }
            }

            if ($startedTx) {
                $db->commit();
            }
            return true;
        } catch (\Throwable $e) {
            if ($startedTx) {
                $db->rollback();
            }
            throw $e;
        }
    }
}
