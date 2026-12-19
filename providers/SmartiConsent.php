<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

class SmartiConsent
{
    // LHC resolves the button before creating its visible visitor message. The trigger receives only its label.
    private static ?\WeakMap $clickLabels = null;

    public static function onTriggerClick($params)
    {
        $chat = $params['chat'];
        if (self::$clickLabels !== null) {
            unset(self::$clickLabels[$chat]);
        }
        $button = $params['button_payload'] ?? null;
        $botId = SmartiConfig::botId();
        $consentId = SmartiConfig::consentTriggerId();
        if ((int)$chat->gbot_id === $botId && (string)$params['payload'] === $consentId
            && (string)($button['payload'] ?? '') === $consentId && !empty($button['name']) && empty($button['no_name'])) {
            self::$clickLabels ??= new \WeakMap();
            self::$clickLabels[$chat] = trim($button['name']);
        }
    }

    public static function beforeVisitorMessageSaved($params)
    {
        $chat = $params['chat'];
        $label = self::$clickLabels[$chat] ?? null;
        if ($label === null) {
            return;
        }
        unset(self::$clickLabels[$chat]);
        $msg = $params['msg'];
        $caller = $params['lhc_caller'] ?? [];
        if (($caller['class'] ?? '') !== 'erLhcoreClassGenericBotWorkflow' || ($caller['function'] ?? '') !== 'sendAsUser'
            || (int)$msg->user_id !== 0 || (int)$msg->chat_id !== (int)$chat->id || $msg->msg !== $label) {
            return;
        }
        $meta = $msg->meta_msg_array;
        $meta['content']['attr_options']['ignore_rest_api'] = true;
        $msg->meta_msg_array = $meta;
        $msg->meta_msg = json_encode($meta);
    }
}
