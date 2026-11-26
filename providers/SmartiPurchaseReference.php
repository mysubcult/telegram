<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

class SmartiPurchaseReference
{
    // A named LHC condition can inspect visitor history; the normal purchase trigger
    // still validates and records the result as unverified, then routes it to a human.
    public static function fromVisitorMessages($params)
    {
        if (($params['render'] ?? '') !== 'smarti_visitor_order') {
            return;
        }

        $chat = $params['chat'];
        $state = $chat->chat_variables_array;
        $reference = '';
        if ((int)$chat->gbot_id === 121 && (int)$chat->status === \erLhcoreClassModelChat::STATUS_BOT_CHAT
            && (string)($state['pd_consent'] ?? '') === '1' && (string)($state['sd_order_pending'] ?? '') === '1'
            && ($state['sd_order_return'] ?? '') === 'activation'
            && (($state['sd_activation_task'] ?? '') ?: ($state['ai_action_args']['task'] ?? '')) === 'activation_after_payment') {
            $cutoff = (int)$chat->last_msg_id;
            if ((int)($params['msg']->chat_id ?? 0) === (int)$chat->id && (int)($params['msg']->id ?? 0) > 0) {
                $cutoff = (int)$params['msg']->id;
            }
            $query = \ezcDbInstance::get()->prepare(
                "SELECT msg FROM lh_msg WHERE chat_id = :chat AND user_id = 0 AND id <= :cutoff AND msg LIKE '%SD-%' ORDER BY id DESC"
            );
            $query->execute([':chat' => (int)$chat->id, ':cutoff' => $cutoff]);
            $reference = self::uniqueOrder($query->fetchAll(\PDO::FETCH_COLUMN));
        }

        // Request-local only. A direct/stale button cannot supply this property.
        $chat->smarti_visitor_order = $reference;
        return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => $reference !== '' ? 'valid' : ''];
    }

    private static function uniqueOrder(array $messages)
    {
        $reference = '';
        $given = false;
        $pattern = 'SD-[0-9]{8}-[A-F0-9]{6}';
        foreach ($messages as $message) {
            // A native LHC quote contains someone else's words.
            if (stripos($message, '[quote') !== false) {
                continue;
            }
            if (preg_match_all('~(?<![\pL\pN_-])(' . $pattern . ')(?![\pL\pN_-])~iu', $message, $matches)) {
                foreach ($matches[1] as $match) {
                    if ($reference !== '' && strcasecmp($reference, $match) !== 0) {
                        return '';
                    }
                    $reference = $match;
                }
            }
            // Recognize an actual supplied order number, not an incidental reference in a URL or prose.
            if (preg_match('~^\s*(?:(?:мой\s+)?заказ\s*|номер\s+заказа\s*)?[:#№\s]*' . $pattern . '(?=\s|[.,;!?]|$)~iu', $message)) {
                $given = true;
            }
        }
        return $given ? $reference : '';
    }
}
