<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

class SmartiSerialFollowup
{
    public static function claim($params)
    {
        if (($params['render'] ?? '') !== 'smarti_claim_serial_followup') {
            return;
        }

        $chat = $params['chat'];
        $db = \ezcDbInstance::get();
        $db->beginTransaction();
        try {
            $chat->syncAndLock('`status`, `gbot_id`, `chat_variables`');
            unset($chat->chat_variables_array);
            $state = (array)$chat->chat_variables_array;
            $pending = (int)$chat->gbot_id === SmartiConfig::botId() && (int)$chat->status === \erLhcoreClassModelChat::STATUS_BOT_CHAT
                && (string)($state['pd_consent'] ?? '') === '1' && (string)($state['smarty_ai_pending'] ?? '') === '1'
                && empty($state['smarty_ai_busy']);
            if ($pending) {
                // Reserve the existing follow-up before another completion can consume the same message.
                $state['smarty_ai_pending'] = '';
                $state['smarty_ai_busy'] = 'followup';
                $state['smarty_ai_busy_ts'] = time();
                $chat->chat_variables = json_encode($state);
                $chat->chat_variables_array = $state;
                $chat->updateThis(['update' => ['chat_variables']]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
        return ['status' => \erLhcoreClassChatEventDispatcher::STOP_WORKFLOW, 'validation_result' => $pending ? 'valid' : ''];
    }
}
