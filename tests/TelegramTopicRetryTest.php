<?php

namespace LiveHelperChatExtension\lhctelegram\providers {
    // No Telegram client or application listener runs in this test.
    class TelegramLiveHelperChatOperator
    {
        public static $calls = [];

        public static function retryDeferredTopic($tchatId, $chatId)
        {
            self::$calls[] = [$tchatId, $chatId, TelegramTopicRetry::claimDue($tchatId, $chatId)];
        }
    }
}

namespace {
    use LiveHelperChatExtension\lhctelegram\providers\TelegramLiveHelperChatOperator as Operator;
    use LiveHelperChatExtension\lhctelegram\providers\TelegramTopicRetry as Retry;

    if (PHP_SAPI !== 'cli') {
        exit(1);
    }
    chdir(dirname(__DIR__, 3));
    require_once 'lib/vendor/autoload.php';
    require_once 'extension/lhcphpresque/bootstrap/bootstrap.php';
    require_once __DIR__ . '/../providers/TelegramTopicRetry.php';

    class erLhcoreClassModule
    {
        public static function getExtensionInstance($name)
        {
            return new erLhcoreClassExtensionLhcphpresque();
        }
    }

    function check($condition, $message)
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    $testKey = 'lhctelegram:topic-retry:test:' . bin2hex(random_bytes(12));
    (new \ReflectionProperty(Retry::class, 'queueKey'))->setValue(null, $testKey);
    check(!Retry::defer(11, 101, 'start', 41), 'missing extension must not interrupt delivery');
    check(!Retry::pending(11, 101), 'missing extension must not block the topic');
    Retry::runDue([]);

    require_once 'extension/lhcphpresque/classes/lhpredis.php';
    $redis = erLhcoreClassRedis::instance();
    try {
        $before = microtime(true);
        check(Retry::defer(11, 101, 'messages', 43), '429 must schedule a retry');
        $first = $redis->zScore($testKey, '11:101:messages');
        check($first >= $before + 43, 'retry would run before retry_after');
        check(Retry::pending(11, 101), 'pending retry missed');
        check(!Retry::claimDue(11, 101), 'early claim');
        check(!Retry::pending(11, 102), 'mapping reused in a different chat');
        Retry::runDue([]);
        check(Operator::$calls === [], 'cron retried too early');

        Retry::defer(11, 101, 'start', 2);
        check($redis->zScore($testKey, '11:101:start') == $first, 'start shortened a longer delay');
        check($redis->zCard($testKey) === 1, 'competing phases left duplicate jobs');
        Retry::defer(11, 101, 'messages', 51);
        check($redis->zScore($testKey, '11:101:start') > $first, 'new cooldown did not extend higher-priority job');
        check(!Retry::defer(11, 101, 'other', 1), 'unknown operation accepted');

        $redis->zAdd($testKey, 1, '11:101:start');
        check(Retry::pending(11, 101), 'due but unclaimed job must still hold back a live event');
        Retry::defer(11, 101, 'messages', 42);
        check(!Retry::claimDue(11, 101), 'stale cron scan ignored the newer rejection');
        $redis->zAdd($testKey, 1, '11:101:start');
        Retry::runDue([]);
        check(Operator::$calls === [[11, 101, 'start']], 'wrong phase claimed by the worker');
        check(!Retry::claimDue(11, 101) && !Retry::pending(11, 101), 'duplicate claim');

        for ($i = 1; $i <= 5; $i++) {
            Retry::defer($i, 201, 'messages', 41);
            $redis->zAdd($testKey, $i, "$i:201:messages");
        }
        Retry::runDue([]);
        check($redis->zCard($testKey) === 2, 'one cron pass must be bounded');
        Retry::runDue([]);
        check($redis->zCard($testKey) === 0 && count(Operator::$calls) === 6, 'ready topics not drained exactly once');

        $singleton = new \ReflectionProperty(erLhcoreClassRedis::class, 'instance');
        $singleton->setValue(null, new class {
            public function eval($script, $keys, $args) { throw new \RuntimeException('simulated Redis outage'); }
        });
        try {
            check(!Retry::defer(11, 101, 'messages', 41), 'defer reported success during outage');
            check(!Retry::pending(11, 101) && !Retry::claimDue(11, 101), 'storage outage blocked delivery');
            Retry::runDue([]);
        } finally {
            $singleton->setValue(null, $redis);
        }
        echo "PASS: deferred Telegram 429, phase ordering, cooldown extension, single claim, batch limit and Redis outage\n";
    } finally {
        $redis->del($testKey);
    }
}
