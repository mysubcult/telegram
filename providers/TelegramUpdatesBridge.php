<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/** Only the dedicated editorial topic on the authenticated operator webhook. */
final class TelegramUpdatesBridge
{
    public static function identify(array $update, int $chat, int $topic): ?array
    {
        $cb = $update['callback_query'] ?? [];
        $m = $cb['message'] ?? $update['message'] ?? [];
        $ours = str_starts_with((string)($cb['data'] ?? ''), 'su:');
        if ($topic < 1 || $chat >= 0 || ($m['chat']['id'] ?? null) !== $chat ||
            ($m['message_thread_id'] ?? null) !== $topic || empty($m['is_topic_message'])) {
            // A stale or forwarded editor button must never reach LHC's generic chat callback.
            return $ours ? [] : null;
        }
        // Never forward editorial replies to support, mail or orders.
        $actor = ($cb ?: $m)['from'] ?? [];
        if (empty($actor['id']) || !empty($actor['is_bot']) || (!$cb && isset($m['sender_chat'])) ||
            ($cb && !str_starts_with((string)($cb['data'] ?? ''), 'su:'))) {
            return [];
        }
        $photos = $m['photo'] ?? [];
        return [
            'chat' => $chat, 'topic' => $topic, 'actor' => $actor['id'],
            'update' => $update['update_id'] ?? 0, 'callback' => $cb['id'] ?? '',
            'action' => $cb['data'] ?? '', 'text' => $cb ? '' : ($m['text'] ?? ''),
            'reply' => $m['reply_to_message']['message_id'] ?? 0,
            'photo' => !$cb && $photos ? (end($photos)['file_id'] ?? '') : '',
        ];
    }

    public static function handle($bot): bool
    {
        if ((int)$bot->id !== 1 || (int)$bot->bot_client !== 1 || (int)$bot->webhook_set !== 2 ||
            (string)$bot->webhook_secret === '' ||
            !hash_equals($bot->webhook_secret, (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) {
            return false;
        }
        $topic = (int)@file_get_contents('/var/lib/smartdiag-updates/topic');
        $update = json_decode(file_get_contents('php://input', false, null, 0, 262145), true, 64);
        if (!is_array($update)) return false;
        $event = self::identify($update, (int)$bot->group_chat_id, $topic);
        if ($event === null) return false;
        if ($event) {
            $socket = @stream_socket_client('unix:///run/smartdiag-updates.sock', $errno, $errstr, 1);
            $payload = json_encode($event, JSON_UNESCAPED_UNICODE) . "\n";
            if (!$socket || fwrite($socket, $payload) !== strlen($payload)) {
                http_response_code(503);
            }
            if ($socket) fclose($socket);
        }
        return true;
    }
}
