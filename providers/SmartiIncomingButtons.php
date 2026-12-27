<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

use erLhcoreClassChatWebhookIncoming as Incoming;
use erLhcoreClassGenericBotActionRestapi as Rest;
use erLhcoreClassGenericBotWorkflow as Workflow;
use erLhcoreClassModelChat as Chat;

class SmartiIncomingButtons
{
    /** @var string[] */
    private static array $heldLocks = [];
    private static bool $shutdownRegistered = false;
    /** @var callable|null */
    private static $clickDedupClaimer = null;

    public static function setClickDedupClaimer(?callable $claimer): void
    {
        self::$clickDedupClaimer = $claimer;
    }

    private static function claimMessageClick(int $webhookId, string $remoteChat, string $remoteMessage, int $ttl = 8): bool
    {
        $instance = class_exists('erLhcoreClassInstance') ? (\erLhcoreClassInstance::$instanceChat->id ?? null) : null;
        $prefix = $instance ? 'lhctelegram:btn_click:v1:' . (int)$instance : 'lhctelegram:btn_click:v1';
        $key = $prefix . ':' . $webhookId . ':' . $remoteChat . ':' . $remoteMessage;

        if (self::$clickDedupClaimer !== null) {
            try {
                return (bool)(self::$clickDedupClaimer)($key, $ttl);
            } catch (\Throwable $e) {
                return true;
            }
        }

        if (!class_exists('erLhcoreClassRedis')) {
            return true;
        }
        try {
            $res = \erLhcoreClassRedis::instance()->eval(
                "return redis.call('SET', KEYS[1], '1', 'NX', 'EX', ARGV[1]) and 1 or 0",
                [$key],
                [$ttl]
            );
            return (int)$res === 1;
        } catch (\Throwable $e) {
            return true;
        }
    }

    private static function swallowEvent(array &$params, $webhook, array $conditions): void
    {
        $params['data']['messages'] = [];
        $params['webhook'] = clone $webhook;
        $params['webhook']->conditions_array = array_merge($conditions, ['messages' => 'messages', 'message_direct' => false]);
    }

    public static function releaseLocks(): void
    {
        if (empty(self::$heldLocks)) {
            return;
        }
        try {
            $db = \ezcDbInstance::get();
            foreach (array_splice(self::$heldLocks, 0) as $lockName) {
                $stmt = $db->prepare('SELECT RELEASE_LOCK(:lock)');
                $stmt->execute([':lock' => $lockName]);
            }
        } catch (\Throwable $e) {
            self::$heldLocks = [];
        }
    }

    public static function filter($params)
    {
        $webhook = $params['webhook'];
        $data = $params['data'];
        $conditions = $webhook->conditions_array;

        if (!empty($conditions['messages']) || empty($conditions['msg_btn_payload_1']) || !is_array($data)) {
            return;
        }
        if ((int)$webhook->id === 11 && $webhook->scope === 'telegram' && isset($data['callback_query'])
            && ($data['callback_query']['message']['chat']['type'] ?? '') === 'private') {
            $source = $data['callback_query']['message'];
            $remoteChat = $source['chat']['id'] ?? null;
            $remoteMessage = $source['message_id'] ?? null;
        } elseif ((int)$webhook->id === 12 && $webhook->scope === 'max' && ($data['update_type'] ?? '') === 'message_callback') {
            $remoteChat = $data['message']['recipient']['chat_id'] ?? $data['chat_id'] ?? null;
            $remoteMessage = $data['message']['body']['mid'] ?? null;
        } else {
            return;
        }
        $payload = Rest::extractAttribute($data, $conditions['msg_btn_payload_1'], '.')['value'];
        if (!is_scalar($remoteChat) || !is_scalar($remoteMessage) || (string)$remoteMessage === '' || !is_string($payload)
            || !preg_match('/^trigger__([0-9a-f]{16})__([0-9a-f]{16})__([1-9][0-9]{0,18})$/D', $payload, $parts)) {
            return;
        }
        if (!empty($conditions['main_cond']) && !Incoming::isValidCondition('main_cond', $conditions, $data)) {
            return;
        }
        if (!empty($conditions['header_cond']) && !Incoming::isValidCondition('header_cond',
            ['header_cond' => Incoming::normalizeHeaderCondition($conditions['header_cond'])], Incoming::getRequestHeadersPayload())) {
            return;
        }

        $db = \ezcDbInstance::get();

        // Serialize concurrent consent button clicks (e.g., MAX sending 3-4 parallel
        // webhook deliveries with the same message id) and swallow duplicates once
        // pd_consent is already saved in the active chat.
        $botId = SmartiConfig::botId();
        $consentId = SmartiConfig::consentTriggerId();
        if ($parts[1] === substr(md5($consentId), 0, 16)) {
            $lockName = 'sd_consent_' . md5($webhook->id . ':' . $remoteChat . ':' . $consentId);
            if (!in_array($lockName, self::$heldLocks, true)) {
                $lockStmt = $db->prepare('SELECT GET_LOCK(:lock, 10)');
                $lockStmt->execute([':lock' => $lockName]);
                if ((int)$lockStmt->fetchColumn() === 1) {
                    self::$heldLocks[] = $lockName;
                    if (!self::$shutdownRegistered) {
                        self::$shutdownRegistered = true;
                        register_shutdown_function([self::class, 'releaseLocks']);
                    }
                }
            }
            $activeStmt = $db->prepare('SELECT c.chat_variables FROM lh_chat_incoming i
                JOIN lh_chat c ON c.id = i.chat_id
                WHERE i.incoming_id = :webhook AND i.chat_external_id = :remote
                    AND c.gbot_id = :bot AND c.status <> :closed
                LIMIT 1');
            $activeStmt->execute([':webhook' => $webhook->id, ':remote' => (string)$remoteChat, ':bot' => $botId, ':closed' => Chat::STATUS_CLOSED_CHAT]);
            $varsJson = $activeStmt->fetchColumn();
            if ($varsJson !== false && $varsJson !== null) {
                $vars = json_decode((string)$varsJson, true);
                if (is_array($vars) && (string)($vars['pd_consent'] ?? '') === '1') {
                    self::swallowEvent($params, $webhook, $conditions);
                    return;
                }
            }
        }

        // The incoming record moves to the latest chat; the original visitor ID (signed HMAC vid or legacy md5) still identifies earlier chats.
        $vidLegacy = method_exists(Incoming::class, 'getLegacyOnlineVisitorVid')
            ? Incoming::getLegacyOnlineVisitorVid($webhook->id, (string)$remoteChat)
            : md5($webhook->id . '_' . (string)$remoteChat);
        $vidSigned = method_exists(Incoming::class, 'getOnlineVisitorVid')
            ? Incoming::getOnlineVisitorVid($webhook->id, (string)$remoteChat)
            : $vidLegacy;
        $stmt = $db->prepare('SELECT m.meta_msg FROM lh_msg m
            JOIN lh_chat c ON c.id = m.chat_id
            JOIN lh_chat_incoming i ON i.incoming_id = c.iwh_id AND i.chat_external_id = :remote
            LEFT JOIN lh_chat_online_user u ON u.id = c.online_user_id
            WHERE m.id = :msg AND m.user_id = -2 AND c.iwh_id = :webhook AND c.gbot_id = :bot AND c.status = :closed
                AND (i.chat_id = c.id OR u.vid IN (:vid_signed, :vid_legacy))');
        $stmt->execute([
            ':remote' => (string)$remoteChat,
            ':msg' => $parts[3],
            ':webhook' => $webhook->id,
            ':bot' => $botId,
            ':closed' => Chat::STATUS_CLOSED_CHAT,
            ':vid_signed' => $vidSigned,
            ':vid_legacy' => $vidLegacy,
        ]);
        $meta = json_decode((string)$stmt->fetchColumn(), true);
        if (isset($meta['content']['quick_replies']) && (string)($meta['iwh_msg_id'] ?? '') === (string)$remoteMessage
            && Workflow::getClickPayload($meta, $parts[1], ['payload_hash' => $parts[2]]) === null) {
            // processEvent accepts an empty batch after its normal request checks and before creating a chat.
            self::swallowEvent($params, $webhook, $conditions);
            return;
        }

        // Deduplicate rapid double/triple taps on the same inline keyboard message while the client hides the keyboard.
        if (!self::claimMessageClick((int)$webhook->id, (string)$remoteChat, (string)$remoteMessage)) {
            self::swallowEvent($params, $webhook, $conditions);
            return;
        }
    }
}
