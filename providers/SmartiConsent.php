<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

class SmartiConsent
{
    public const CURRENT_CONSENT_DOC = 'смартдиаг.рф/legal/consent ред. 12.11.2026';

    private const MENU_GROUP_ID = 280;
    private const SKIP_REPLAY_TRIGGERS = [2038, 2086, 2087, 2337, 2374];

    // LHC resolves the button before creating its visible visitor message. The trigger receives only its label.
    private static ?\WeakMap $clickLabels = null;

    /**
     * Inherits valid personal-data consent from an earlier chat of the same
     * online_user_id + channel when the exact current document revision matches.
     */
    public static function checkPriorConsent($params)
    {
        if (($params['render'] ?? '') !== 'smarti_prior_consent') {
            return;
        }
        $chat = $params['chat'] ?? null;
        if (!is_object($chat)
            || (int)$chat->gbot_id !== SmartiConfig::botId()
            || !in_array((int)$chat->dep_id, SmartiConfig::depIds(), true)
            || !in_array((int)$chat->iwh_id, [0, 11, 12], true)
            || in_array((int)$chat->theme_id, SmartiConfig::excludedThemeIds(), true)) {
            return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => ''];
        }

        $vars = is_array($chat->chat_variables_array) ? $chat->chat_variables_array : [];
        if ((string)($vars['pd_consent'] ?? '') === '1'
            && (string)($vars['pd_consent_doc'] ?? '') === self::CURRENT_CONSENT_DOC) {
            return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => 'valid'];
        }

        // On TG/MAX incoming webhooks, LHC executes initial bot triggers before assignOnlineVisitor().
        // Resolve the permanent visitor record natively from lh_chat_incoming (signed/legacy vid, never IP).
        $onlineUserId = (int)$chat->online_user_id;
        if ($onlineUserId <= 0 && (int)$chat->iwh_id > 0) {
            $incoming = ($chat instanceof \erLhcoreClassModelChat || isset($chat->incoming_chat)) ? $chat->incoming_chat : null;
            $externalId = is_object($incoming) ? (string)($incoming->chat_external_id ?? '') : '';
            if ($externalId !== '' && class_exists('\erLhcoreClassChatWebhookIncoming')) {
                $onlineUser = \erLhcoreClassChatWebhookIncoming::fetchOnlineVisitor((int)$chat->iwh_id, $externalId);
                if (is_object($onlineUser) && (int)$onlineUser->id > 0) {
                    $onlineUserId = (int)$onlineUser->id;
                }
            }
        }
        if ($onlineUserId <= 0) {
            return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => ''];
        }

        $db = \ezcDbInstance::get();
        $stmt = $db->prepare(
            "SELECT id, chat_variables FROM lh_chat
             WHERE online_user_id = :ou AND iwh_id = :iwh AND id < :chat_id
               AND gbot_id = :bot
               AND chat_variables LIKE '%\"pd_consent\":\"1\"%'
             ORDER BY id DESC LIMIT 10"
        );
        $stmt->execute([
            ':ou' => $onlineUserId,
            ':iwh' => (int)$chat->iwh_id,
            ':chat_id' => (int)$chat->id,
            ':bot' => SmartiConfig::botId(),
        ]);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $prevVars = json_decode((string)($row['chat_variables'] ?? ''), true);
            if (is_array($prevVars)
                && (string)($prevVars['pd_consent'] ?? '') === '1'
                && (string)($prevVars['pd_consent_doc'] ?? '') === self::CURRENT_CONSENT_DOC) {
                $vars['pd_consent'] = '1';
                $vars['pd_consent_doc'] = self::CURRENT_CONSENT_DOC;
                $vars['pd_consent_inherited_from'] = (string)$row['id'];
                $chat->chat_variables_array = $vars;
                $chat->chat_variables = json_encode($vars, JSON_UNESCAPED_UNICODE);
                if ((int)$chat->id > 0) {
                    $chat->updateThis(['update' => ['chat_variables']]);
                }
                return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => 'valid'];
            }
        }

        return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => ''];
    }

    public static function onTriggerClick($params)
    {
        $chat = $params['chat'];
        if (self::$clickLabels !== null) {
            unset(self::$clickLabels[$chat]);
        }
        $button = $params['button_payload'] ?? null;
        $botId = SmartiConfig::botId();
        $consentId = SmartiConfig::consentTriggerId();
        $payload = (string)($params['payload'] ?? '');
        if ((int)$chat->gbot_id === $botId && $payload === $consentId
            && (string)($button['payload'] ?? '') === $consentId && !empty($button['name']) && empty($button['no_name'])) {
            self::$clickLabels ??= new \WeakMap();
            self::$clickLabels[$chat] = trim($button['name']);
            return;
        }

        // Remember the clicked menu trigger so consenting immediately opens that section
        // instead of showing the same main menu again.
        if ((int)$chat->gbot_id !== $botId
            || !in_array((int)$chat->dep_id, SmartiConfig::depIds(), true)
            || in_array((int)$chat->theme_id, SmartiConfig::excludedThemeIds(), true)) {
            return;
        }
        $vars = is_array($chat->chat_variables_array) ? $chat->chat_variables_array : [];
        if (!empty($vars['pd_consent']) || !ctype_digit($payload)) {
            return;
        }
        $targetId = (int)$payload;
        if ($targetId <= 0 || in_array($targetId, self::SKIP_REPLAY_TRIGGERS, true)) {
            return;
        }
        $target = \erLhcoreClassModelGenericBotTrigger::fetch($targetId);
        if (!($target instanceof \erLhcoreClassModelGenericBotTrigger)
            || (int)$target->bot_id !== $botId
            || (int)$target->group_id !== self::MENU_GROUP_ID) {
            return;
        }
        $vars['pd_consent_trigger'] = (string)$targetId;
        $chat->chat_variables_array = $vars;
        $chat->chat_variables = json_encode($vars, JSON_UNESCAPED_UNICODE);
        if ((int)$chat->id > 0) {
            $chat->updateThis(['update' => ['chat_variables']]);
        }
    }

    public static function replayPendingTrigger($params)
    {
        if (($params['render'] ?? '') !== 'smarti_consent_replay') {
            return;
        }
        $chat = $params['chat'] ?? null;
        $botId = SmartiConfig::botId();
        if (!is_object($chat)
            || (int)$chat->gbot_id !== $botId
            || !in_array((int)$chat->dep_id, SmartiConfig::depIds(), true)
            || in_array((int)$chat->theme_id, SmartiConfig::excludedThemeIds(), true)) {
            return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => ''];
        }

        $vars = is_array($chat->chat_variables_array) ? $chat->chat_variables_array : [];
        $rawTarget = (string)($vars['pd_consent_trigger'] ?? '');
        if ((string)($vars['pd_consent'] ?? '') !== '1' || $rawTarget === '' || !ctype_digit($rawTarget)) {
            return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => ''];
        }

        $targetId = (int)$rawTarget;
        // Clear before execution so any nested condition or error cannot loop.
        unset($vars['pd_consent_trigger']);
        $chat->chat_variables_array = $vars;
        $chat->chat_variables = json_encode($vars, JSON_UNESCAPED_UNICODE);
        if ((int)$chat->id > 0) {
            $chat->updateThis(['update' => ['chat_variables']]);
        }

        if ($targetId <= 0 || in_array($targetId, self::SKIP_REPLAY_TRIGGERS, true)) {
            return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => ''];
        }
        $target = \erLhcoreClassModelGenericBotTrigger::fetch($targetId);
        if (!($target instanceof \erLhcoreClassModelGenericBotTrigger)
            || (int)$target->bot_id !== $botId
            || (int)$target->group_id !== self::MENU_GROUP_ID) {
            return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => ''];
        }

        \erLhcoreClassGenericBotWorkflow::processTrigger($chat, $target, true);
        return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => 'replayed'];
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
