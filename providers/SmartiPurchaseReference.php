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
        $kind = '';
        if ((int)$chat->gbot_id === 121 && (int)$chat->status === \erLhcoreClassModelChat::STATUS_BOT_CHAT
            && (string)($state['pd_consent'] ?? '') === '1' && (string)($state['sd_order_pending'] ?? '') === '1'
            && ($state['sd_order_return'] ?? '') === 'activation'
            && (($state['sd_activation_task'] ?? '') ?: ($state['ai_action_args']['task'] ?? '')) === 'activation_after_payment') {
            $cutoff = (int)$chat->last_msg_id;
            if ((int)($params['msg']->chat_id ?? 0) === (int)$chat->id && (int)($params['msg']->id ?? 0) > 0) {
                $cutoff = (int)$params['msg']->id;
            }
            $query = \ezcDbInstance::get()->prepare(
                "SELECT msg FROM lh_msg WHERE chat_id = :chat AND user_id = 0 AND id <= :cutoff AND (msg LIKE '%SD-%' OR msg REGEXP '[0-9]{12}') ORDER BY id DESC"
            );
            $query->execute([':chat' => (int)$chat->id, ':cutoff' => $cutoff]);
            $messages = $query->fetchAll(\PDO::FETCH_COLUMN);
            $reference = self::uniqueOrder($messages);
            if ($reference !== '') {
                $kind = 'order';
            } else {
                $reference = self::uniqueSerial($messages, (string)($state['ai_action_args']['serial_number'] ?? ''));
                if ($reference !== '') {
                    $kind = 'serial';
                }
            }
        }

        // Request-local only. A direct/stale button cannot supply this property.
        $chat->smarti_visitor_order = $reference;
        $chat->smarti_visitor_purchase_kind = $kind;
        $chat->smarti_visitor_purchase_details = $kind === 'order' ? 'Номер заказа указан посетителем в этом обращении.' : ($kind === 'serial' ? 'Серийный номер со слов покупателя, ранее указан в этом обращении.' : '');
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

    // Reuse only a serial that the visitor actually supplied and that matches the
    // current paid-activation tool call. Any other possible device/order reference
    // leaves the normal purchase prompt in place rather than guessing.
    private static function uniqueSerial(array $messages, string $expected): string
    {
        if (!preg_match('/\A[0-9]{12}\z/', $expected)) {
            return '';
        }
        $given = false;
        foreach ($messages as $message) {
            if (stripos($message, '[quote') !== false || str_contains($message, '↪️ Пересланное сообщение')) {
                continue;
            }
            if (preg_match('~(?<![\pL\pN_-])SD-[0-9]{8}-[A-F0-9]{6}(?![\pL\pN_-])~iu', $message)) {
                return '';
            }
            $message = preg_replace('~https?://\S+~iu', '', $message);
            if (preg_match_all('~(?<![\pL\pN_-])([0-9]{12})(?![\pL\pN_-])~u', $message, $matches)) {
                foreach ($matches[1] as $match) {
                    if ($match !== $expected) {
                        return '';
                    }
                }
                $label = '(?:серийн(?:ый|ого)\s+номер|серийник|номер\s+(?:прибора|адаптера)|s/?n|serial(?:\s+number)?)';
                if (preg_match('~\A\s*' . $expected . '\s*\z~u', $message)
                    || preg_match('~(?<![\pL\pN])' . $label . '\s*[:№#=\-]?\s*' . $expected . '(?![\pL\pN_-])~iu', $message)
                    || preg_match('~\A\s*(?:Diagzone|CanDiag|X-DIAG|X-PRO\s*5|ProDiag|ADS)\s*[,;:]\s*' . $expected . '\s*\z~iu', $message)) {
                    $given = true;
                }
            }
        }
        return $given ? $expected : '';
    }
}
