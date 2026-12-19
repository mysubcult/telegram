<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/** Public handoff context, rendered inside the existing LHC notification. No API calls. */
class SmartiHandoff
{
    const MARKER = '{smartdiag.handoff_summary}';

    public static function cleanSummary($value, $testAccess = false)
    {
        if (!is_string($value)) {
            return '';
        }
        $value = strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $value = preg_replace('~https?://\S+|\[(?:file|quote|img|url)[^\]]*\].*?(?:\[/[^\]]+\]|$)~isu', '', $value);

        // Values can follow a label across several words or sentences. Keep only
        // complete sentences before it and describe test access from the task.
        $sensitive = '/\b(?:парол\p{L}*|логин\p{L}*|токен\p{L}*|passwords?|logins?|(?:access[_ -]?|refresh[_ -]?)?tokens?|api[_ -]?keys?|данные\s+скрыты)\b/iu';
        if (preg_match($sensitive, $value, $match, PREG_OFFSET_CAPTURE)) {
            $prefix = substr($value, 0, $match[0][1]);
            $sentences = preg_split('/(?<=[.!?…])\s+/u', $prefix);
            array_pop($sentences);
            $value = implode(' ', $sentences);
            if ($testAccess && !preg_match('/тестов\p{L}*\s+доступ/iu', $value)) {
                $value = rtrim($value) . ' Для проверки прибора нужен тестовый доступ по EOBD.';
            }
        }
        $value = str_replace(['{', '}', '[', ']', '<', '>'], '', $value);
        $value = trim(preg_replace('/\s+/u', ' ', $value));
        return mb_strlen($value) > 700 ? rtrim(mb_substr($value, 0, 699)) . '…' : $value;
    }

    public static function replaceSummary($params)
    {
        if (!isset($params['msg']) || strpos($params['msg'], self::MARKER) === false) {
            return;
        }
        $chat = $params['chat'];
        $vars = $chat->chat_variables_array;
        $summary = '';
        $allowedSoftware = ['Diagzone', 'X-DIAG', 'ProDiag', 'X-PRO5', 'ADS'];
        if ((int)$chat->gbot_id === SmartiConfig::botId() && ($vars['sd_summary_ready'] ?? '') === '1' &&
            in_array($vars['ai_function_name'] ?? '', ['call_operator', 'call_sales', 'call_service', 'handoff_serial_operator'], true)) {
            $args = $vars['ai_action_args'] ?? [];
            $task = ($vars['sd_activation_task'] ?? '') ?: ($args['task'] ?? '');
            $testAccess = $vars['ai_function_name'] === 'handoff_serial_operator' && $task === 'test_access';
            $summary = self::cleanSummary($args['summary'] ?? '', $testAccess);
            if ($testAccess) {
                // A credential label can remove the whole first sentence. Never
                // copy its contents back into a visitor-visible notification.
                $software = is_string($args['software'] ?? null) ? trim($args['software']) : null;
                if ($software === '' && is_string($args['summary'] ?? null)
                    && preg_match('/\AКлиент просит логин и пароль для теста в (Diagzone|X-DIAG|ProDiag|X-PRO5|ADS)\.(?:\s|$)/u', $args['summary'], $match)) {
                    $software = $match[1]; // Legacy call without the structured field.
                }
                if (in_array($software, $allowedSoftware, true)
                    && !preg_match('/\b' . preg_quote($software, '/') . '\b/iu', $summary)) {
                    $summary = trim($summary . ' Программа для теста — ' . $software . '.');
                }
            }
            $serial = $args['serial_number'] ?? '';
            if ($vars['ai_function_name'] === 'handoff_serial_operator' && is_string($serial)
                && preg_match('/^[0-9]{12}$/D', $serial) && !str_contains($summary, $serial)
                && !str_contains($params['msg'], $serial)) {
                $summary = trim($summary . ' Серийный номер прибора: ' . $serial . '.');
            }
        }
        // The legacy explicit task button invalidates the old free-text summary.
        // Retain only the structured, allowlisted software from that serial turn.
        if ($summary === '' && (int)$chat->gbot_id === SmartiConfig::botId()
            && ($vars['sd_summary_ready'] ?? '') === '0'
            && ($vars['ai_function_name'] ?? '') === 'handoff_serial_operator'
            && ($vars['sd_activation_task'] ?? '') === 'test_access') {
            $software = $vars['ai_action_args']['software'] ?? null;
            if (is_string($software) && in_array(trim($software), $allowedSoftware, true)) {
                $summary = 'Программа для теста — ' . trim($software) . '.';
            }
        }
        $block = $summary === '' ? '' : "\n\nПодведу итог нашего разговора:\n\n" . $summary . "\n\nЕсли я что-то упустил, дополните меня здесь.";
        $params['msg'] = str_replace(self::MARKER, $block, $params['msg']);
    }
}
