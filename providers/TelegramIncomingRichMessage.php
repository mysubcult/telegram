<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

use erLhcoreClassChatWebhookIncoming as Incoming;

class TelegramIncomingRichMessage
{
    private const MEDIA_LABELS = [
        'photo' => 'Фото', 'animation' => 'Анимация', 'video' => 'Видео', 'audio' => 'Аудио',
        'voice_note' => 'Голосовое сообщение', 'document' => 'Документ', 'map' => 'Карта',
    ];

    public static function normalize($params)
    {
        if ($params['webhook']->scope !== 'telegram' || !is_array($params['data'])) {
            return;
        }

        foreach (['message', 'edited_message'] as $field) {
            $message = $params['data'][$field] ?? [];
            $blocks = $message['rich_message']['blocks'] ?? null;
            if (($message['chat']['type'] ?? '') !== 'private' || isset($message['text']) || !is_array($blocks)) {
                continue;
            }
            // The core cleans each input string before this event. Inline spans can join into new tags.
            $text = Incoming::stripHtmlBBCode(self::blocks($blocks));
            if (trim($text) !== '') {
                $params['data'][$field]['text'] = $text;
            }
        }
    }

    private static function inline($value)
    {
        if (is_string($value)) {
            return $value;
        }
        if (!is_array($value)) {
            return '';
        }
        if (array_is_list($value)) {
            return implode('', array_map([self::class, 'inline'], $value));
        }
        $text = self::inline($value['text'] ?? $value['alternative_text'] ?? $value['expression'] ?? $value['button']['text'] ?? null);
        if (($value['type'] ?? '') === 'url' && is_string($value['url'] ?? null)
            && preg_match('~^https?://~i', $value['url']) && $text !== $value['url']) {
            return $text === '' ? $value['url'] : $text . ' (' . $value['url'] . ')';
        }
        return $text;
    }

    private static function blocks(array $blocks)
    {
        $lines = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $lines[] = self::inline($block['summary'] ?? null);
            $lines[] = self::inline($block['text'] ?? $block['expression'] ?? null);
            if (is_array($block['blocks'] ?? null)) {
                $lines[] = self::blocks($block['blocks']);
            }
            foreach ((array)($block['items'] ?? []) as $item) {
                if (is_array($item['blocks'] ?? null)) {
                    $lines[] = ltrim(self::inline($item['label'] ?? null) . ' ' . self::blocks($item['blocks']));
                }
            }
            foreach ((array)($block['cells'] ?? []) as $row) {
                if (is_array($row)) {
                    $lines[] = implode("\t", array_map([self::class, 'inline'], $row));
                }
            }
            foreach ((array)($block['buttons'] ?? []) as $button) {
                $lines[] = self::inline($button['text'] ?? null);
            }
            $type = $block['type'] ?? '';
            if (is_string($type) && isset(self::MEDIA_LABELS[$type])) {
                $lines[] = '(' . self::MEDIA_LABELS[$type] . ' в Telegram)';
            }
            $lines[] = self::inline($block['credit'] ?? null);
            $caption = $block['caption'] ?? null;
            $lines[] = self::inline($caption);
            $lines[] = self::inline($caption['credit'] ?? null);
        }
        return implode("\n", array_filter($lines, static fn($line) => $line !== ''));
    }
}
