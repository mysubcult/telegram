<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/**
 * Adds a compact, strictly non-PII order status reference to Smarti REST requests.
 * Site orders use loopback HMAC endpoint /api/orders/smarti-lookup.
 * Marketplace orders (Ozon, YM, WB) are read from /var/lib/smartdiag-orders-cache/mp_orders.json.
 */
final class SmartiOrderContext
{
    public const MP_CACHE_FILE = '/var/lib/smartdiag-orders-cache/mp_orders.json';
    public const SITE_LOOKUP_URL = 'http://127.0.0.1:3000/api/orders/smarti-lookup';
    private const MAX_LOOKUPS_PER_CHAT = 3;
    private const HTTP_TIMEOUT_SEC = 1.5;

    /** @var callable|null Override for isolated unit tests */
    public static $siteLookupOverride = null;
    /** @var string|null Override for isolated unit tests */
    public static ?string $mpCacheOverride = null;
    /** @var array{path:string,mtime:int,size:int,byMpOrder:array<string,array>,byOrder:array<string,array>}|null */
    private static ?array $mpIndexCache = null;

    public static function augment(string $raw, $chat, int $cutoff, int $historyLimit = 40): ?array
    {
        if ((int)$chat->gbot_id !== SmartiConfig::botId() || (int)$chat->id <= 0 || $cutoff <= 0
            || !in_array((int)$chat->dep_id, SmartiConfig::depIds(), true)
            || !in_array((int)$chat->iwh_id, [0, 11, 12], true)
            || in_array((int)$chat->theme_id, SmartiConfig::excludedThemeIds(), true)
            || (string)($chat->chat_variables_array['pd_consent'] ?? '') !== '1') {
            return null;
        }
        $body = json_decode($raw, true);
        if (!is_array($body) || !isset($body['contents']) || !is_array($body['contents'])) {
            return null;
        }

        $texts = self::collectVisitorTexts((int)$chat->id, $cutoff, $historyLimit);
        if (!$texts) {
            return null;
        }
        $joined = implode("\n", $texts);

        $sdOrders = self::extractSdOrders($joined);
        $ozonOrders = self::extractOzonOrders($joined);
        $ymOrders = self::extractYmOrders($joined);
        $wbOrders = self::extractWbOrders($joined);
        $serials = [];
        if (!$sdOrders && preg_match('/заказ|оплат|актив|продл|статус|трек|достав|подписк|срок/iu', $joined)) {
            $serials = self::extractSerials($joined);
        }

        $lines = [];
        $used = 0;

        foreach ($sdOrders as $orderId) {
            if ($used >= self::MAX_LOOKUPS_PER_CHAT) break;
            ++$used;
            $res = self::lookupSite(['orderId' => $orderId]);
            if (is_array($res)) {
                $lines[] = self::formatSiteLine($res, $orderId);
            }
        }
        foreach ($serials as $serial) {
            if ($used >= self::MAX_LOOKUPS_PER_CHAT) break;
            ++$used;
            $res = self::lookupSite(['serialNumber' => $serial]);
            if (is_array($res) && !empty($res['found'])) {
                $lines[] = self::formatSiteLine($res, $serial, true);
            }
        }

        $mpCandidates = array_merge(
            array_map(fn($n) => ['mp' => 'ozon', 'num' => $n], $ozonOrders),
            array_map(fn($n) => ['mp' => 'ym', 'num' => $n], $ymOrders),
            array_map(fn($n) => ['mp' => 'wb', 'num' => $n], $wbOrders)
        );
        if ($mpCandidates && $used < self::MAX_LOOKUPS_PER_CHAT) {
            foreach ($mpCandidates as $cand) {
                if ($used >= self::MAX_LOOKUPS_PER_CHAT) break;
                $match = self::findMpOrder($cand['mp'], $cand['num']);
                if ($match !== null) {
                    ++$used;
                    $lines[] = self::formatMpLine($match);
                }
            }
        }

        if (!$lines) {
            return null;
        }

        $note = "[Справка по заказам из базы СМАРТДИАГ — только статусы, без ПДн]\n"
            . implode("\n", $lines)
            . "\nИспользуй эти факты для точного ответа (не раскрывай внутренние поля и не выдумывай отсутствующие данные).";

        $last = count($body['contents']) - 1;
        for (; $last >= 0; --$last) {
            if (($body['contents'][$last]['role'] ?? '') === 'user') {
                $body['contents'][$last]['parts'][] = ['text' => $note];
                break;
            }
        }
        if ($last < 0) {
            $body['contents'][] = ['role' => 'user', 'parts' => [['text' => $note]]];
        }

        return [
            'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'count' => count($lines),
        ];
    }

    public static function lookupSite(array $query): ?array
    {
        if (is_callable(self::$siteLookupOverride)) {
            return (self::$siteLookupOverride)($query);
        }
        try {
            $token = self::botToken();
            if ($token === '') {
                return null;
            }
            $raw = json_encode($query, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $ts = (string)time();
            $sig = hash_hmac('sha256', "smarti-order-v1\n" . $ts . "\n" . $raw, $token);
            $ch = curl_init(self::SITE_LOOKUP_URL);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $raw,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'X-Smarti-Time: ' . $ts,
                    'X-Smarti-Signature: ' . $sig,
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 800,
                CURLOPT_TIMEOUT_MS => (int)(self::HTTP_TIMEOUT_SEC * 1000),
                CURLOPT_PROXY => '',
            ]);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($code !== 200 || !is_string($resp)) {
                return null;
            }
            $decoded = json_decode($resp, true);
            return is_array($decoded) ? $decoded : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function lookupMarketplace(string $orderNumber): ?array
    {
        $needle = strtoupper(trim($orderNumber));
        if ($needle === '') {
            return null;
        }
        $index = self::loadMpIndex();
        return $index['byOrder'][$needle] ?? null;
    }

    public static function formatMpShortStatus(array $row): string
    {
        $mpName = match ($row['marketplace'] ?? '') {
            'ozon' => 'Ozon',
            'ym' => 'Яндекс Маркет',
            'wb' => 'Wildberries',
            default => (string)($row['marketplace'] ?? 'Маркетплейс'),
        };
        $status = trim((string)($row['status_label'] ?? ''));
        $head = $status !== '' ? "{$mpName}: {$status}" : $mpName;
        $parts = [$head];
        if (!empty($row['created_at'])) {
            $parts[] = 'от ' . trim((string)$row['created_at']);
        }
        if (!empty($row['items_summary'])) {
            $parts[] = 'товар: ' . trim((string)$row['items_summary']);
        }
        return implode(', ', $parts);
    }

    public static function formatSiteShortStatus(array $res): string
    {
        if (empty($res['found'])) {
            return '';
        }
        $parts = [];
        if (!empty($res['paymentLabel'])) {
            $parts[] = (string)$res['paymentLabel'];
        }
        if (!empty($res['activationStatus'])) {
            $parts[] = $res['activationStatus'] === 'done' ? 'подписка активирована' : 'подписка ожидает активации';
        }
        if (!empty($res['shipmentStatus'])) {
            $parts[] = !empty($res['receivedAt'])
                ? 'доставлен'
                : ($res['shipmentStatus'] === 'done' ? 'отправлен' : 'готовится к отправке');
        }
        return implode(', ', $parts);
    }

    private static function formatSiteLine(array $res, string $requested, bool $bySerial = false): string
    {
        if (empty($res['found'])) {
            return "Заказ сайта {$requested} не найден в базе магазина (проверьте номер или передайте менеджеру).";
        }
        $orderId = (string)($res['orderId'] ?? $requested);
        $prefix = $bySerial ? "По серийному номеру {$requested} найден заказ сайта {$orderId}" : "Заказ сайта {$orderId}";
        $parts = [];
        if (!empty($res['createdAt'])) $parts[] = "от {$res['createdAt']}";
        if (!empty($res['paymentLabel'])) $parts[] = "оплата: {$res['paymentLabel']}";
        if (isset($res['totalRub']) && is_numeric($res['totalRub'])) $parts[] = "сумма: {$res['totalRub']} ₽";
        if (!empty($res['itemsSummary'])) $parts[] = "состав: {$res['itemsSummary']}";
        if (!empty($res['deviceGroups']) && is_array($res['deviceGroups'])) {
            $groups = array_values(array_filter(array_map('trim', array_map('strval', $res['deviceGroups']))));
            if ($groups) $parts[] = 'группа прибора: ' . implode(', ', $groups);
        }
        if (!empty($res['serialNumbers']) && is_array($res['serialNumbers'])) {
            $sns = array_values(array_filter(array_map('trim', array_map('strval', $res['serialNumbers']))));
            if ($sns) $parts[] = 'серийник в заказе: ' . implode(', ', $sns);
        }
        if (!empty($res['subscriptionDuration'])) $parts[] = "срок: {$res['subscriptionDuration']}";
        if (!empty($res['orderComment']) && is_string($res['orderComment'])) {
            $parts[] = 'комментарий к заказу: ' . trim($res['orderComment']);
        }
        if (!empty($res['isRenewalHint'])) {
            $parts[] = '(указано продление)';
        }
        if (($res['activationStatus'] ?? null) === 'done') {
            $act = 'активирована' . (!empty($res['activatedAt']) ? " {$res['activatedAt']}" : '') . (!empty($res['expiresOn']) ? ", до {$res['expiresOn']}" : '');
            $parts[] = "подписка: {$act}";
        } elseif (($res['activationStatus'] ?? null) === 'pending') {
            $parts[] = 'подписка: ожидает активации';
        }
        $deliveryLabel = !empty($res['deliveryLabel']) && is_string($res['deliveryLabel'])
            ? trim($res['deliveryLabel'])
            : '';
        $carrier = !empty($res['carrier']) && is_string($res['carrier'])
            ? trim($res['carrier'])
            : $deliveryLabel;
        if (($res['shipmentStatus'] ?? null) === 'done') {
            $ship = !empty($res['receivedAt']) ? "получен {$res['receivedAt']}" : ('отправлен' . (!empty($res['shippedAt']) ? " {$res['shippedAt']}" : ''));
            if ($carrier !== '') $ship .= " ({$carrier})";
            if (!empty($res['trackNumber'])) $ship .= ", трек: {$res['trackNumber']}";
            $parts[] = "доставка: {$ship}";
        } elseif (($res['shipmentStatus'] ?? null) === 'pending') {
            $parts[] = 'доставка: готовится к отправке' . ($carrier !== '' ? " ({$carrier})" : '');
        } elseif ($carrier !== '') {
            $parts[] = "способ доставки: {$carrier}";
        }
        if (!empty($res['matchedOrdersCount']) && (int)$res['matchedOrdersCount'] > 1) {
            $parts[] = "показан последний из {$res['matchedOrdersCount']} заказов";
        }
        return $prefix . ' — ' . implode('; ', $parts) . '.';
    }

    private static function formatMpLine(array $row): string
    {
        $mpName = match ($row['marketplace'] ?? '') {
            'ozon' => 'Ozon',
            'ym' => 'Яндекс Маркет',
            'wb' => 'Wildberries',
            default => (string)($row['marketplace'] ?? 'Маркетплейс'),
        };
        $num = (string)($row['order_number'] ?? '');
        $parts = ["статус: " . ($row['status_label'] ?? '')];
        if (!empty($row['created_at'])) $parts[] = "от {$row['created_at']}";
        if (!empty($row['items_summary'])) $parts[] = "товар: {$row['items_summary']}";
        return "Заказ {$mpName} {$num} — " . implode('; ', $parts) . '.';
    }

    private static function collectVisitorTexts(int $chatId, int $cutoff, int $limit): array
    {
        $db = \ezcDbInstance::get();
        $stmt = $db->prepare('SELECT msg FROM lh_msg WHERE chat_id = :chat AND user_id = 0 AND id <= :cutoff ORDER BY id DESC LIMIT ' . max(1, min(60, $limit)));
        $stmt->execute([':chat' => $chatId, ':cutoff' => $cutoff]);
        $messages = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $texts = [];
        $fileIds = [];
        foreach ($messages as $msg) {
            $msg = (string)$msg;
            if (stripos($msg, '[quote') !== false || str_contains($msg, '↪️ Пересланное сообщение')) {
                continue;
            }
            $texts[] = preg_replace('~https?://\S+~iu', '', $msg);
            if (preg_match_all('/\[file="?([0-9]+)_[a-f0-9]{32}"?\]/i', $msg, $m)) {
                foreach ($m[1] as $fid) {
                    $fileIds[(int)$fid] = true;
                }
            }
        }
        if ($fileIds) {
            $ids = array_slice(array_keys($fileIds), 0, 10);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $fstmt = $db->prepare("SELECT caption_ocr FROM lh_chat_file WHERE chat_id = ? AND user_id = 0 AND id IN ($placeholders) AND caption_ocr IS NOT NULL AND caption_ocr <> ''");
            $fstmt->execute(array_merge([$chatId], $ids));
            foreach ($fstmt->fetchAll(\PDO::FETCH_COLUMN) as $caption) {
                $texts[] = (string)$caption;
            }
        }
        return $texts;
    }

    private static function loadMpIndex(): array
    {
        $path = self::$mpCacheOverride ?? self::MP_CACHE_FILE;
        clearstatcache(true, $path);
        if (!is_file($path) || !is_readable($path)) {
            return ['byMpOrder' => [], 'byOrder' => []];
        }
        $mtime = (int)(@filemtime($path) ?: 0);
        $size = (int)(@filesize($path) ?: 0);
        if (self::$mpIndexCache !== null
            && self::$mpIndexCache['path'] === $path
            && self::$mpIndexCache['mtime'] === $mtime
            && self::$mpIndexCache['size'] === $size) {
            return self::$mpIndexCache;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return ['byMpOrder' => [], 'byOrder' => []];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['byMpOrder' => [], 'byOrder' => []];
        }
        $byMpOrder = [];
        $byOrder = [];
        foreach ($data as $row) {
            if (!is_array($row)) {
                continue;
            }
            $mp = (string)($row['marketplace'] ?? '');
            $num = strtoupper(trim((string)($row['order_number'] ?? '')));
            $base = strtoupper(trim((string)($row['base_order_number'] ?? '')));
            if ($num !== '') {
                $byOrder[$num] ??= $row;
                if ($mp !== '') {
                    $byMpOrder[$mp . '|' . $num] ??= $row;
                }
            }
            if ($base !== '') {
                $byOrder[$base] ??= $row;
                if ($mp !== '') {
                    $byMpOrder[$mp . '|' . $base] ??= $row;
                }
            }
        }
        self::$mpIndexCache = [
            'path' => $path,
            'mtime' => $mtime,
            'size' => $size,
            'byMpOrder' => $byMpOrder,
            'byOrder' => $byOrder,
        ];
        return self::$mpIndexCache;
    }

    private static function findMpOrder(string $mp, string $num): ?array
    {
        $needle = strtoupper(trim($num));
        if ($needle === '') {
            return null;
        }
        $index = self::loadMpIndex();
        return $index['byMpOrder'][$mp . '|' . $needle] ?? null;
    }

    private static function extractSdOrders(string $text): array
    {
        preg_match_all('~(?<![\pL\pN_-])(SD-[0-9]{8}-[A-F0-9]{6})(?![\pL\pN_-])~iu', $text, $m);
        return array_values(array_unique(array_map('strtoupper', $m[1] ?? [])));
    }

    private static function extractOzonOrders(string $text): array
    {
        preg_match_all('~(?<![\pL\pN_-])([0-9]{6,10}-[0-9]{4}(?:-[0-9]{1,3})?)(?![\pL\pN_-])~u', $text, $m);
        return array_values(array_unique($m[1] ?? []));
    }

    private static function extractYmOrders(string $text): array
    {
        if (!preg_match('/заказ|маркет|market|яндекс|yandex|(?<![\pL])ям(?![\pL])/iu', $text)) {
            return [];
        }
        preg_match_all('~(?<![\pL\pN_-])([0-9]{9,11})(?![\pL\pN_-])~u', $text, $m);
        $out = [];
        foreach ($m[1] ?? [] as $cand) {
            // Exclude phone numbers (7XXXXXXXXXX / 8XXXXXXXXXX)
            if (preg_match('/^[78]\d{10}$/', $cand)) continue;
            $out[$cand] = $cand;
        }
        return array_values($out);
    }

    private static function extractWbOrders(string $text): array
    {
        if (!preg_match('/заказ|wb|wildberries|вайлдберр|вб/iu', $text)) {
            return [];
        }
        preg_match_all('~(?<![\pL\pN._-])([A-Za-z0-9]{16,40}|[A-Za-z0-9]+(?:\.[A-Za-z0-9]+){2,6})(?![\pL\pN._-])~u', $text, $m);
        $out = [];
        foreach ($m[1] ?? [] as $cand) {
            $len = strlen($cand);
            if ($len < 16 || $len > 64 || !preg_match('/\d/', $cand)) {
                continue;
            }
            $out[$cand] = $cand;
        }
        return array_values($out);
    }

    private static function extractSerials(string $text): array
    {
        preg_match_all('~(?<![\pL\pN_-])([0-9]{12})(?![\pL\pN_-])~u', $text, $m);
        return array_values(array_unique($m[1] ?? []));
    }

    private static function botToken(): string
    {
        if (!class_exists('\erLhcoreClassModelTelegramBot')) {
            return '';
        }
        $bot = \erLhcoreClassModelTelegramBot::fetch(1);
        return ($bot instanceof \erLhcoreClassModelTelegramBot) ? (string)$bot->bot_api : '';
    }
}
