<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/** Selected fields of the current visitor for Smarti's REST template. */
class SmartiVisitorContext
{
    public static function populate($params)
    {
        $chat = $params['chat'];
        $params['dynamic_array']['smarti_visitor'] = '';
        if (!in_array((int)$chat->dep_id, [1, 2, 4, 8, 13, 14, 15], true)) {
            return;
        }

        $channel = (int)$chat->iwh_id;
        $fields = [];
        if ($channel === 0) {
            $fields = ['Имя/ник' => $chat->nick, 'Город по GeoIP' => $chat->city];
        } elseif ($channel === 11 || $channel === 12) {
            $incoming = $chat->incoming_chat;
            $payload = $incoming && (int)$incoming->chat_id === (int)$chat->id &&
                (int)$incoming->incoming_id === $channel ? $incoming->payload_array : [];
            if ($channel === 11) {
                $actor = $payload['callback_query']['from'] ?? $payload['message']['from'] ??
                    $payload['edited_message']['from'] ?? $payload['message_reaction']['user'] ?? [];
                $locale = $actor['language_code'] ?? '';
            } else {
                $actor = match ($payload['update_type'] ?? '') {
                    'message_created' => $payload['message']['sender'] ?? [],
                    'message_callback' => $payload['callback']['user'] ?? [],
                    'bot_started' => $payload['user'] ?? [],
                    default => [],
                };
                $locale = $payload['user_locale'] ?? '';
            }
            if (!is_array($actor) || !empty($actor['is_bot'])) {
                $actor = [];
            }
            $displayName = trim(self::plain($actor['first_name'] ?? '') . ' ' . self::plain($actor['last_name'] ?? ''));
            $fields = [
                'Имя/ник' => $displayName ?: (self::plain($actor['name'] ?? '') ?: $chat->nick),
                'Username' => $actor['username'] ?? '',
                'Язык приложения' => $actor ? $locale : '',
            ];
        }

        $lines = [];
        foreach ($fields as $label => $value) {
            $value = self::plain($value);
            if ($value !== '' && !($label === 'Имя/ник' && in_array($value, ['Visitor', 'Гость'], true))) {
                $lines[] = $label . ': ' . $value;
            }
        }
        $params['dynamic_array']['smarti_visitor'] = implode("\n", $lines);
    }

    private static function plain($value)
    {
        // LHC makes another placeholder substitution after JSON escaping.
        return is_string($value) ? mb_substr(trim(preg_replace('/[\p{C}\s{}]+/u', ' ', $value) ?? ''), 0, 128) : '';
    }
}
