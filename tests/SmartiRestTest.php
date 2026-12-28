<?php

namespace LiveHelperChatExtension\lhctelegram\providers {
    // Keep synthetic results out of production telemetry.
    function syslog($priority, $line) {
        $GLOBALS['smartiTestRecords'][] = json_decode(substr($line, strlen('smarti-rest ')), true, 512, JSON_THROW_ON_ERROR);
    }
}

namespace {
    use LiveHelperChatExtension\lhctelegram\providers\SmartiRest;

    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    require __DIR__ . '/../providers/SmartiRest.php';
    chdir(getenv('LHC_TEST_ROOT') ?: dirname(__DIR__, 3));
    require 'lib/vendor/autoload.php';
    require 'ezcomponents/Base/src/base.php';
    spl_autoload_register(['ezcBase', 'autoload'], true, false);
    erLhcoreClassSystem::init();
    ezcBaseInit::setCallback('ezcInitDatabaseInstance', 'erLhcoreClassLazyDatabaseConfiguration');
    ezcDbInstance::get()->exec('SET SESSION TRANSACTION READ ONLY');

    // Both command implementations run unchanged. Their record stays in memory.
    class IsolatedSmartiChat extends erLhcoreClassModelChat {
        public function updateThis($params = []) {}
        public function syncAndLock($columnsToSync = '*') {}
    }

    function check($condition, $message) {
        if (!$condition) { throw new RuntimeException($message); }
    }
    function callback(&$response, $methodId, $source, $routes, $api = 104) {
        $method = ['id' => $methodId];
        $event = ['method' => &$method, 'restapi' => (object)['id' => $api], 'params' => [], 'response' => &$response];
        SmartiRest::beforeRequest($event);
        SmartiRest::sending(['method_settings' => $method, 'params_customer' => ['action' => ['content' => [
            'attr_options' => ['smarti_source_trigger' => $source], 'rest_api_method_output' => $routes,
        ]]]]);
        SmartiRest::afterRequest($event);
    }

    $telemetryFile = tempnam(sys_get_temp_dir(), 'sd-tel-test-');
    SmartiRest::$telemetryPathOverride = $telemetryFile;
    $args = ['reference' => '000123', 'details' => 'Синтетика "А"'];
    $call = ['name' => 'call_operator', 'args' => $args];
    $tool = 'temp1736423057534';
    $resp = ['id' => $tool, 'http_code' => 200, 'content_3' => $args, 'content_4' => $call, 'content_raw' => json_encode([
        'candidates' => [],
        'sd_feedback' => '0',
        'usageMetadata' => ['promptTokenCount' => 1000, 'cachedContentTokenCount' => 800, 'candidatesTokenCount' => 50, 'thoughtsTokenCount' => 20],
        'debug' => ['effort' => 'low', 'searches' => [['query' => 'x']], 'zeroHits' => 0, 'searchCacheHits' => 1, 'topScore' => 0.812, 'guardrails' => ['fake_handoff']],
    ])];
    callback($resp, 'temp1707815934109', 2170, [$tool => '2068']);
    $record = end($GLOBALS['smartiTestRecords']);
    check($record['source_trigger'] === 2170 && $record['target_trigger'] === 2068 && $record['result'] === 'tool_call', 'Wrong routing metadata');
    check($record['elapsed_ms'] >= 0 && array_keys($record) === ['api','method','source_trigger','target_trigger','elapsed_ms','http','result'], 'Unexpected log shape');
    $telLines = array_filter(explode("\n", (string)file_get_contents($telemetryFile)));
    check(count($telLines) === 1, 'Expected 1 telemetry JSONL line');
    $tel = json_decode(reset($telLines), true, 512, JSON_THROW_ON_ERROR);
    check($tel['effort'] === 'low' && $tel['tokens_cached'] === 800 && $tel['search_cache_hits'] === 1 && $tel['tool_name'] === 'call_operator' && $tel['guardrails'] === ['fake_handoff'], 'Unexpected telemetry payload');

    $replacements = ['{content_1}' => $call['name'], '{content_2}' => $call['name']];
    foreach ([3,4] as $i) {
        $value = $resp['content_' . $i];
        $replacements['{content_' . $i . '}'] = $value;
        $replacements['{content_' . $i . '_json}'] = json_encode($value);
        check(json_decode((string)$value, true) === ($i === 3 ? $args : $call), 'Plain slot lost typed data');
        check((string)$value === json_encode($value), 'JSON slot encoded twice');
    }
    $chat = new IsolatedSmartiChat();
    $chat->gbot_id = 121;
    $chat->chat_variables = '{}';
    $chat->additional_data = json_encode([['identifier' => 'sd_purchase_context', 'key' => 'Existing', 'value' => '']]);
    $params = ['chat' => $chat, 'replace_array' => $replacements];
    set_error_handler(static function ($severity, $message) {
        if (str_contains($message, 'Array to string conversion')) { throw new RuntimeException($message); }
        return false;
    });
    try {
        $t = erLhcoreClassModelGenericBotTrigger::fetch(2068);
        $commands = array_filter($t->actions_front, static fn($a) => ($a['content']['command'] ?? '') === 'chatvariable' && str_contains($a['content']['payload'], '{content_3}'));
        check(count($commands) === 1, 'Missing structured tool callback');
        erLhcoreClassGenericBotActionCommand::process($chat, reset($commands), $t, $params);
        check($chat->chat_variables_array['ai_action_args'] === $args && $chat->chat_variables_array['ai_tool_call'] === $call, 'Tool arguments changed');
        $t = erLhcoreClassModelGenericBotTrigger::fetch(2183);
        $attributes = array_filter($t->actions_front, static fn($a) => ($a['content']['command'] ?? '') === 'chatattribute');
        check(count($attributes) === 2, 'Missing purchase attributes');
        foreach ($attributes as $a) { erLhcoreClassGenericBotActionCommand::process($chat, $a, $t, $params); }
        $values = array_column($chat->additional_data_array, 'value', 'identifier');
        check(($values['sd_purchase_number'] ?? null) === '000123', 'Attribute insert corrupted reference');
        check(str_contains($values['sd_purchase_context'] ?? '', $args['details']), 'Attribute update corrupted details');
    } finally {
        restore_error_handler();
    }

    foreach ([
        [200,'{}','temp1707816009806','','answer'], [200,'{"debug":{"noReply":true}}','','','no_reply'],
        [200,'not-json','','','invalid_json'], [200,'{}','unknown','','unexpected_response'],
        [503,'{}','','','http_error'], [0,'','','timeout','transport_error'],
    ] as [$http,$raw,$id,$error,$expect]) {
        $r = ['http_code' => $http, 'content_raw' => $raw, 'id' => $id, 'http_error' => $error];
        callback($r, 'followupMethod1', null, []);
        $record = end($GLOBALS['smartiTestRecords']);
        check($record['result'] === $expect && $record['method'] === 'followup' && $record['source_trigger'] === null, 'Wrong outcome or legacy trigger source');
    }
    $other = ['id' => $tool, 'content_3' => $args];
    $count = count($GLOBALS['smartiTestRecords']);
    callback($other, 'temp1707815934109', null, [], 105);
    check(count($GLOBALS['smartiTestRecords']) === $count && $other['content_3'] === $args, 'Affected a different API');

    // Verify telemetry still appends to a writable file inside a non-writable directory (mirrors 0750 dir / 0660 file prod layout).
    $roDir = sys_get_temp_dir() . '/sd-tel-ro-' . bin2hex(random_bytes(4));
    mkdir($roDir, 0755);
    $roFile = $roDir . '/events.jsonl';
    touch($roFile);
    chmod($roFile, 0666);
    chmod($roDir, 0555);
    try {
        SmartiRest::$telemetryPathOverride = $roFile;
        $roResp = ['http_code' => 200, 'content_raw' => json_encode(['candidates' => []]), 'id' => 'temp1707816009806', 'http_error' => ''];
        callback($roResp, 'temp1707815934109', 2170, []);
        $roLines = array_filter(explode("\n", (string)file_get_contents($roFile)));
        check(count($roLines) === 1, 'Telemetry must write to writable file inside non-writable dir');
    } finally {
        chmod($roDir, 0755);
        @unlink($roFile);
        @rmdir($roDir);
    }

    SmartiRest::$telemetryPathOverride = null;
    @unlink($telemetryFile);
    echo "OK — native tool callback, attribute insert/update and operational outcomes\n";
}
