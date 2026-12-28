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
        if ((int)$chat->gbot_id === SmartiConfig::botId() && (int)$chat->status === \erLhcoreClassModelChat::STATUS_BOT_CHAT
            && (string)($state['pd_consent'] ?? '') === '1' && (string)($state['sd_order_pending'] ?? '') === '1'
            && ($paidActivation || $support)) {
            $cutoff = (int)$chat->last_msg_id;
            if ((int)($params['msg']->chat_id ?? 0) === (int)$chat->id && (int)($params['msg']->id ?? 0) > 0) {
                $cutoff = (int)$params['msg']->id;
            }
            $query = \ezcDbInstance::get()->prepare(
                "SELECT msg FROM lh_msg WHERE chat_id = :chat AND user_id = 0 AND id <= :cutoff ORDER BY id DESC LIMIT 40"
            );
            $query->execute([':chat' => (int)$chat->id, ':cutoff' => $cutoff]);
            $messages = $query->fetchAll(\PDO::FETCH_COLUMN);
            // Also read OCR captions of visitor screenshots/photos (chats #27960, #27969).
            $ocrMessages = [];
            $fileIds = [];
            foreach ($messages as $mText) {
                if (preg_match_all('/\[file="?([0-9]+)_[a-f0-9]{32}"?\]/i', (string)$mText, $fm)) {
                    foreach ($fm[1] as $fid) {
                        $fileIds[(int)$fid] = true;
                    }
                }
            }
            if ($fileIds) {
                $ids = array_slice(array_keys($fileIds), 0, 12);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $fstmt = \ezcDbInstance::get()->prepare(
                    "SELECT caption_ocr FROM lh_chat_file WHERE chat_id = ? AND user_id = 0 AND id IN ($placeholders) AND caption_ocr IS NOT NULL AND caption_ocr <> ''"
                );
                $fstmt->execute(array_merge([(int)$chat->id], $ids));
                foreach ($fstmt->fetchAll(\PDO::FETCH_COLUMN) as $cap) {
                    $ocrMessages[] = (string)$cap;
                }
            }
            $orderConflict = false;
            $reference = self::uniqueOrder($messages);
            if ($reference === null) {
                $reference = '';
                $orderConflict = true;
            } elseif ($reference !== '') {
                $kind = 'order';
            } elseif ($ocrMessages) {
                $ocrOrder = self::uniqueOrderFromOcr($ocrMessages);
                if ($ocrOrder !== '') {
                    $reference = $ocrOrder;
                    $kind = 'order';
                }
            }
            if (!$orderConflict && $reference === '') {
                $expectedSerial = $paidActivation ? (string)($state['ai_action_args']['serial_number'] ?? '') : null;
                $reference = self::uniqueSerial($messages, $expectedSerial);
                if ($reference !== '') {
                    $kind = 'serial';
                } elseif ($ocrMessages) {
                    $ocrSerial = self::uniqueSerialFromOcr($ocrMessages, $expectedSerial);
                    if ($ocrSerial !== '') {
                        $reference = $ocrSerial;
                        $kind = 'serial';
                    }
                }
            }
            // If Smarti passed order_number in handoff_serial_operator and it appears in visitor text/OCR, accept it.
            if (!$orderConflict && $reference === '' && $paidActivation) {
                $argOrder = trim((string)($state['ai_action_args']['order_number'] ?? ''));
                if ($argOrder !== '' && preg_match('~\ASD-[0-9]{8}-[A-F0-9]{6}\z~i', $argOrder)) {
                    $haystack = implode("\n", array_merge($messages, $ocrMessages));
                    if (stripos($haystack, $argOrder) !== false) {
                        $reference = strtoupper($argOrder);
                        $kind = 'order';
                    }
                }
            }
        }

        // Request-local only. A direct/stale button cannot supply this property.
        $chat->smarti_visitor_order = $reference;
        $chat->smarti_visitor_purchase_kind = $kind;
        $details = $kind === 'order'
            ? (!empty($ocrMessages) ? 'Номер заказа указан в этом обращении.' : 'Номер заказа указан посетителем в этом обращении.')
            : ($kind === 'serial' ? 'Серийный номер со слов или фото покупателя в этом обращении.' : '');
        if ($kind === 'order' && preg_match('~\ASD-[0-9]{8}-[A-F0-9]{6}\z~i', $reference)
            && class_exists(SmartiOrderContext::class)) {
            $siteRes = SmartiOrderContext::lookupSite(['orderId' => strtoupper($reference)]);
            if (is_array($siteRes)) {
                $short = SmartiOrderContext::formatSiteShortStatus($siteRes);
                if ($short !== '') {
                    $details = 'Статус заказа: ' . $short . '.';
                }
            }
        } elseif ($kind === 'order' && class_exists(SmartiOrderContext::class)) {
            $mpRow = SmartiOrderContext::lookupMarketplace($reference);
            if (is_array($mpRow)) {
                $short = SmartiOrderContext::formatMpShortStatus($mpRow);
                if ($short !== '') {
                    $details = 'Статус заказа: ' . $short . '.';
                }
            }
        }
        $chat->smarti_visitor_purchase_details = $details;
        return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => $reference !== '' ? 'valid' : ''];
    }

    private static function uniqueOrderFromOcr(array $captions): string
    {
        $sdMatches = [];
        $mpMatches = [];
        foreach ($captions as $cap) {
            if (preg_match_all('~(?<![\pL\pN_-])(SD-[0-9]{8}-[A-F0-9]{6})(?![\pL\pN_-])~iu', $cap, $m)) {
                foreach ($m[1] as $id) {
                    $sdMatches[strtoupper($id)] = strtoupper($id);
                }
            }
            if (preg_match('/смарт\s*диаг|smartdiag|diagzone|thinkdiag/iu', $cap)) {
                if (preg_match_all('~(?<![\pL\pN_-])([0-9]{6,10}-[0-9]{4}(?:-[0-9]{1,3})?)(?![\pL\pN_-])~u', $cap, $om)) {
                    foreach ($om[1] as $id) {
                        $mpMatches[$id] = $id;
                    }
                }
                if (preg_match_all('~заказ[^\d]{0,18}([0-9]{8,13})(?![\pL\pN_-])~iu', $cap, $zm)) {
                    foreach ($zm[1] as $id) {
                        if (!preg_match('/^[78]\d{10}$/', $id) && strlen($id) !== 12) {
                            $mpMatches[$id] = $id;
                        }
                    }
                }
            }
        }
        if (count($sdMatches) === 1) {
            return (string)reset($sdMatches);
        }
        if (count($sdMatches) === 0 && count($mpMatches) === 1) {
            return (string)reset($mpMatches);
        }
        return '';
    }

    private static function uniqueSerialFromOcr(array $captions, ?string $expected): string
    {
        if ($expected !== null && !preg_match('/\A[0-9]{12}\z/', $expected)) {
            return '';
        }
        $found = [];
        $hasSmartDiagMarker = false;
        foreach ($captions as $cap) {
            if (preg_match('/смарт\s*диаг|smartdiag|thinkdiag|mucar|ediag|dbscar|diagzone/iu', $cap)) {
                $hasSmartDiagMarker = true;
            }
            if (preg_match_all('~(?<![\pL\pN_-])([0-9]{12})(?![\pL\pN_-])~u', $cap, $m)) {
                foreach ($m[1] as $s) {
                    $found[$s] = $s;
                }
            }
        }
        if (!$hasSmartDiagMarker || count($found) !== 1) {
            return '';
        }
        $serial = (string)reset($found);
        if ($expected !== null && $serial !== $expected) {
            return '';
        }
        return $serial;
    }

    private static function uniqueOrder(array $messages): ?string
    {
        $sdReference = '';
        $sdGiven = false;
        $sdPattern = 'SD-[0-9]{8}-[A-F0-9]{6}';
        $mpReference = '';
        $mpConflict = false;
        $greeting = '(?:(?:здравствуйте|добрый\s+(?:день|вечер)|доброе\s+утро|привет)[\s!,.]+)?';
        $software = '(?:Diagzone|CanDiag|X-DIAG|X-PRO\s*5|ProDiag|ADS)';
        $paymentPrefix = '(?:(?:я\s+)?(?:оплатил[аи]?|оплачено|подписка\s+оплачена|подписку\s+оплатил[аи]?)(?:\s+подписку)?(?:\s+' . $software . ')?[\s,.:;]+)?';
        $mpMarker = '(?:номер\s+заказа|заказ(?:\s*(?:№|#|:))?|order(?:\s*(?:number|#|№|:))?)';

        foreach ($messages as $message) {
            // A native LHC quote contains someone else's words.
            if (stripos($message, '[quote') !== false || str_contains($message, '↪️ Пересланное сообщение')) {
                continue;
            }
            $message = preg_replace('~https?://\S+~iu', '', $message);
            if (preg_match_all('~(?<![\pL\pN_-])(' . $sdPattern . ')(?![\pL\pN_-])~iu', $message, $matches)) {
                foreach ($matches[1] as $match) {
                    if ($sdReference !== '' && strcasecmp($sdReference, $match) !== 0) {
                        return null;
                    }
                    $sdReference = $match;
                }
            }
            // Recognize an actual supplied order number, not an incidental reference in a URL or prose.
            if (preg_match('~^\s*' . $greeting . $paymentPrefix . '(?:(?:мой\s+)?заказ\s*|номер\s+заказа\s*)?[:#№\s]*' . $sdPattern . '(?=\s|[.,;!?]|$)~iu', $message)) {
                $sdGiven = true;
            }
            // Marketplace order numbers (e.g., Yandex Market 65443149697, Ozon 66630986-0473),
            // accepted after an explicit order label, excluding 12-digit serials/phones.
            if (preg_match_all('~(?<![\pL\pN])' . $mpMarker . '\s*[:#№]?\s*([A-Z0-9][A-Z0-9\-]{5,31})(?![\pL\pN_\-])~iu', $message, $mpMatches)) {
                foreach ($mpMatches[1] as $candidate) {
                    if (preg_match('~^' . $sdPattern . '$~iu', $candidate)) {
                        continue;
                    }
                    if (preg_match('~^\d{12}$~', $candidate)) {
                        continue;
                    }
                    if (preg_match('~^[78]\d{10}$~', $candidate)) {
                        continue;
                    }
                    if (strlen(preg_replace('/\D/', '', $candidate)) < 5) {
                        continue;
                    }
                    if (preg_match('/не\s+оплачен/iu', $message)) {
                        continue;
                    }
                    if ($mpReference !== '' && strcasecmp($mpReference, $candidate) !== 0) {
                        $mpConflict = true;
                    }
                    $mpReference = $candidate;
                }
            } elseif (preg_match('/\b(?:ozon|озон)\b/iu', $message)
                && !preg_match('/не\s+оплачен/iu', $message)
                && preg_match_all('~(?<![\pL\pN_-])(\d{6,10}-\d{4}(?:-\d{1,3})?)(?![\pL\pN_-])~u', $message, $ozonMatches)) {
                foreach ($ozonMatches[1] as $candidate) {
                    if ($mpReference !== '' && strcasecmp($mpReference, $candidate) !== 0) {
                        $mpConflict = true;
                    }
                    $mpReference = $candidate;
                }
            }
        }
        if ($sdReference !== '') {
            return $sdGiven ? $sdReference : '';
        }
        return $mpConflict ? null : $mpReference;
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
                $label = '(?:серийн(?:ый|ого)\s+номер|серийник|номер\s+(?:прибора|адаптера)|с\s*/?\s*н\.?|s\.?\s*/?\s*n\.?|serial(?:\s+number)?)';
                if (preg_match('~\A\s*' . $candidate . '\s*\z~u', $message)
                    || preg_match('~(?:\A|\R)\s*' . $candidate . '\s*(?:\R|\z)~u', $message)
                    || preg_match('~(?<![\pL\pN])' . $label . '\s*[:№#=\-]?\s*' . $candidate . '(?![\pL\pN_-])~iu', $message)
                    || preg_match('~\A\s*(?:Diagzone|CanDiag|X-DIAG|X-PRO\s*5|ProDiag|ADS)(?:\s*[,;:]\s*|\s+)' . $candidate . '\s*\z~iu', $message)) {
                    $given = true;
                }
            }
        }
        return $given ? (string)$candidate : '';
    }
}
