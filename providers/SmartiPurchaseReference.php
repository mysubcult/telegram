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
        $paidActivation = ($state['sd_order_return'] ?? '') === 'activation'
            && (($state['sd_activation_task'] ?? '') ?: ($state['ai_action_args']['task'] ?? '')) === 'activation_after_payment';
        $support = ($state['sd_order_return'] ?? '') === 'support'
            && ($state['ai_function_name'] ?? '') === 'call_operator';
        if ((int)$chat->gbot_id === 121 && (int)$chat->status === \erLhcoreClassModelChat::STATUS_BOT_CHAT
            && (string)($state['pd_consent'] ?? '') === '1' && (string)($state['sd_order_pending'] ?? '') === '1'
            && ($paidActivation || $support)) {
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
                $reference = self::uniqueSerial($messages, $paidActivation ? (string)($state['ai_action_args']['serial_number'] ?? '') : null);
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
            if (stripos($message, '[quote') !== false || str_contains($message, '↪️ Пересланное сообщение')) {
                continue;
            }
            $message = preg_replace('~https?://\S+~iu', '', $message);
            if (preg_match_all('~(?<![\pL\pN_-])(' . $pattern . ')(?![\pL\pN_-])~iu', $message, $matches)) {
                foreach ($matches[1] as $match) {
                    if ($reference !== '' && strcasecmp($reference, $match) !== 0) {
                        return '';
                    }
                    $reference = $match;
                }
            }
            // Recognize an actual supplied order number, not an incidental reference in a URL or prose.
            $greeting = '(?:(?:здравствуйте|добрый\s+(?:день|вечер)|доброе\s+утро|привет)[\s!,.]+)?';
            $software = '(?:Diagzone|CanDiag|X-DIAG|X-PRO\s*5|ProDiag|ADS)';
            $paymentPrefix = '(?:(?:я\s+)?(?:оплатил[аи]?|оплачено|подписка\s+оплачена|подписку\s+оплатил[аи]?)(?:\s+подписку)?(?:\s+' . $software . ')?[\s,.:;]+)?';
            if (preg_match('~^\s*' . $greeting . $paymentPrefix . '(?:(?:мой\s+)?заказ\s*|номер\s+заказа\s*)?[:#№\s]*' . $pattern . '(?=\s|[.,;!?]|$)~iu', $message)) {
                $given = true;
            }
        }
        return $given ? $reference : '';
    }

    // Paid activation requires a match with the current tool call. Ordinary
    // support has no serial argument, so accept only one explicitly supplied
    // visitor number, with the same conservative conflict checks.
    private static function uniqueSerial(array $messages, ?string $expected): string
    {
        if ($expected !== null && !preg_match('/\A[0-9]{12}\z/', $expected)) {
            return '';
        }
        $candidate = $expected;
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
                    if ($candidate !== null && $match !== $candidate) {
                        return '';
                    }
                    $candidate = $match;
                }
                $label = '(?:серийн(?:ый|ого)\s+номер|серийник|номер\s+(?:прибора|адаптера)|s/?n|serial(?:\s+number)?)';
                if (preg_match('~\A\s*' . $candidate . '\s*\z~u', $message)
                    || preg_match('~(?<![\pL\pN])' . $label . '\s*[:№#=\-]?\s*' . $candidate . '(?![\pL\pN_-])~iu', $message)
                    || preg_match('~\A\s*(?:Diagzone|CanDiag|X-DIAG|X-PRO\s*5|ProDiag|ADS)(?:\s*[,;:]\s*|\s+)' . $candidate . '\s*\z~iu', $message)) {
                    $given = true;
                }
            }
        }
        return $given ? (string)$candidate : '';
    }
}
