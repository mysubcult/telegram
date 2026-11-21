<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

class TelegramTopicRetry
{
    // The member contains identifiers and a phase. Its score is the earliest safe retry time.
    private static $queueKey = 'lhctelegram:topic-retry:v1';
    private const BATCH = 3;

    private static function key()
    {
        $instance = class_exists('erLhcoreClassInstance') ? (\erLhcoreClassInstance::$instanceChat->id ?? null) : null;
        return $instance ? self::$queueKey . ':' . (int)$instance : self::$queueKey;
    }

    public static function defer($tchatId, $chatId, $phase, $seconds)
    {
        if ($tchatId <= 0 || $chatId <= 0 || !in_array($phase, ['start', 'messages'], true)) {
            return false;
        }
        $script = <<<'LUA'
local start = ARGV[1] .. ':start'
local messages = ARGV[1] .. ':messages'
local previousStart = redis.call('ZSCORE', KEYS[1], start)
local previousMessages = redis.call('ZSCORE', KEYS[1], messages)
local due = math.max(tonumber(ARGV[3]), tonumber(previousStart) or 0, tonumber(previousMessages) or 0)
if previousStart or ARGV[2] == 'start' then
    redis.call('ZREM', KEYS[1], messages)
    redis.call('ZADD', KEYS[1], due, start)
else
    redis.call('ZADD', KEYS[1], due, messages)
end
return 1
LUA;
        // Round the deadline up; Redis clients may stringify subsecond timestamps at lower precision.
        $due = time() + max(1, (int)$seconds) + 1;
        return (bool)self::evaluate($script, [(int)$tchatId . ':' . (int)$chatId, $phase, $due]);
    }

    public static function pending($tchatId, $chatId)
    {
        $script = <<<'LUA'
return (redis.call('ZSCORE', KEYS[1], ARGV[1] .. ':start')
     or redis.call('ZSCORE', KEYS[1], ARGV[1] .. ':messages')) and 1 or 0
LUA;
        return (bool)self::evaluate($script, [(int)$tchatId . ':' . (int)$chatId]);
    }

    // Only the holder of the topic's delivery lock may claim. A lost response must not be replayed.
    public static function claimDue($tchatId, $chatId)
    {
        $script = <<<'LUA'
for _, phase in ipairs({'start', 'messages'}) do
    local member = ARGV[1] .. ':' .. phase
    local due = redis.call('ZSCORE', KEYS[1], member)
    if due then
        if tonumber(due) > tonumber(ARGV[2]) then return false end
        redis.call('ZREM', KEYS[1], member)
        return phase
    end
end
return false
LUA;
        return self::evaluate($script, [(int)$tchatId . ':' . (int)$chatId, time()]) ?: false;
    }

    public static function runDue($params)
    {
        // The operator rechecks the due time and the phase under its lock. A newer 429 can extend either.
        $members = self::evaluate("return redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', ARGV[1], 'LIMIT', 0, ARGV[2])", [time(), self::BATCH]);
        foreach ($members ?: [] as $member) {
            [$tchatId, $chatId] = explode(':', $member);
            try {
                TelegramLiveHelperChatOperator::retryDeferredTopic((int)$tchatId, (int)$chatId);
            } catch (\Throwable $error) {
                // Transport exception messages may include the bot token.
                error_log('Telegram topic retry failed for chat ' . (int)$chatId . ' (' . get_class($error) . ')');
            }
        }
    }

    private static function evaluate($script, array $args)
    {
        if (!class_exists('erLhcoreClassRedis')) {
            return false;
        }
        try {
            return \erLhcoreClassRedis::instance()->eval($script, [self::key()], $args);
        } catch (\Throwable $error) {
            // Redis is optional. A refused send keeps its normal audit entry and its unacknowledged cursor.
            return false;
        }
    }
}
