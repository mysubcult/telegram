<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

use erLhcoreClassChatWebhookIncoming as Incoming;
use erLhcoreClassGenericBotActionRestapi as Rest;
use erLhcoreClassGenericBotWorkflow as Workflow;
use erLhcoreClassModelChat as Chat;

class SmartiIncomingButtons
{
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

        // The incoming record moves to the latest chat; the original visitor ID still identifies earlier chats.
        $stmt = \ezcDbInstance::get()->prepare('SELECT m.meta_msg FROM lh_msg m
            JOIN lh_chat c ON c.id = m.chat_id
            JOIN lh_chat_incoming i ON i.incoming_id = c.iwh_id AND i.chat_external_id = :remote
            LEFT JOIN lh_chat_online_user u ON u.id = c.online_user_id
            WHERE m.id = :msg AND m.user_id = -2 AND c.iwh_id = :webhook AND c.gbot_id = 121 AND c.status = :closed
                AND (i.chat_id = c.id OR u.vid = MD5(CONCAT(i.incoming_id, \'_\', i.chat_external_id)))');
        $stmt->execute([':remote' => (string)$remoteChat, ':msg' => $parts[3], ':webhook' => $webhook->id, ':closed' => Chat::STATUS_CLOSED_CHAT]);
        $meta = json_decode((string)$stmt->fetchColumn(), true);
        if (!isset($meta['content']['quick_replies']) || (string)($meta['iwh_msg_id'] ?? '') !== (string)$remoteMessage
            || Workflow::getClickPayload($meta, $parts[1], ['payload_hash' => $parts[2]]) !== null) {
            return;
        }

        // processEvent accepts an empty batch after its normal request checks and before creating a chat.
        $params['data']['messages'] = [];
        $params['webhook'] = clone $webhook;
        $params['webhook']->conditions_array = array_merge($conditions, ['messages' => 'messages', 'message_direct' => false]);
    }
}
