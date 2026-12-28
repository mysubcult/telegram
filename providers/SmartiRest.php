<?php

namespace LiveHelperChatExtension\lhctelegram\providers;

/** REST 104 returns structured tool arguments that LHC also passes to text actions. */
final class SmartiToolValue implements \JsonSerializable, \Stringable
{
    public function __construct(private array $value) {}

    public function jsonSerialize(): array
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return json_encode($this->value, JSON_THROW_ON_ERROR);
    }
}

final class SmartiRest
{
    private const TOOL_OUTPUT = 'temp1736423057534';
    public const TELEMETRY_FILE = '/var/lib/smarti-telemetry/events.jsonl';
    /** @var string|null Override for isolated unit tests */
    public static ?string $telemetryPathOverride = null;

    public static function beforeRequest($event)
    {
        if ((int)$event['restapi']->id !== SmartiConfig::restApiId()) {
            return;
        }
        // The method is a request-local copy. Its trace is shared with makeRequest.
        $event['method']['_smarti_trace'] = (object)[
            'start' => hrtime(true),
            'source' => $event['params']['current_trigger']->id ?? null,
            'outputs' => [],
        ];
    }

    public static function sending($event)
    {
        $trace = $event['method_settings']['_smarti_trace'] ?? null;
        if ($trace === null) {
            return;
        }
        $action = $event['params_customer']['action']['content'];
        // Resque saves the action but drops the surrounding trigger object.
        $trace->source ??= $action['attr_options']['smarti_source_trigger'] ?? null;
        $trace->outputs = $action['rest_api_method_output'] ?? [];

        $limit = match ($event['method_settings']['id'] ?? '') {
            'temp1707815934109' => 40, 'followupMethod1' => 20, default => 0,
        };
        $chat = $event['params_customer']['chat'] ?? null;
        if ($limit > 0 && is_object($chat) && isset($event['params_request']['body'], $event['ch'])) {
            $bodyToSend = $event['params_request']['body'];
            $modified = false;
            try {
                $cutoff = max((int)$chat->last_msg_id, (int)($event['params_customer']['msg']->id ?? 0));
                $context = SmartiMediaContext::augment($bodyToSend, $chat, $cutoff, $limit);
                if ($context !== null) {
                    $bodyToSend = $context['body'];
                    $modified = true;
                    $trace->media_context = ['captions' => $context['captions'], 'images' => $context['images']];
                }
            } catch (\Throwable $e) {
                // Keep the original request usable if local file lookup fails.
                $trace->media_context = ['error' => true];
            }
            try {
                $cutoff = max((int)$chat->last_msg_id, (int)($event['params_customer']['msg']->id ?? 0));
                $orderCtx = SmartiOrderContext::augment($bodyToSend, $chat, $cutoff, max(40, $limit));
                if ($orderCtx !== null) {
                    $bodyToSend = $orderCtx['body'];
                    $modified = true;
                    $trace->order_context = ['count' => $orderCtx['count']];
                }
            } catch (\Throwable $e) {
                $trace->order_context = ['error' => true];
            }
            if ($modified) {
                curl_setopt($event['ch'], CURLOPT_POSTFIELDS, $bodyToSend);
            }
        }
    }

    public static function afterRequest($event)
    {
        if ((int)$event['restapi']->id !== SmartiConfig::restApiId()) {
            return;
        }
        $response =& $event['response'];
        $output = $response['id'] ?? '';
        if ($output === self::TOOL_OUTPUT) {
            foreach (['content_3', 'content_4'] as $key) {
                if (is_array($response[$key] ?? null)) {
                    // chatvariable serializes objects, chatattribute uses str_replace directly.
                    // Both must see the same JSON, including in the native {content_N_json} slot.
                    $response[$key] = new SmartiToolValue($response[$key]);
                }
            }
        }

        $trace = $event['method']['_smarti_trace'] ?? null;
        if (!$trace) {
            return;
        }
        $code = (int)($response['http_code'] ?? 0);
        $body = json_decode((string)($response['content_raw'] ?? ''), true);
        $result = match (true) {
            !empty($response['http_error']), $code === 0 => 'transport_error',
            $code < 200, $code >= 300 => 'http_error',
            json_last_error() !== JSON_ERROR_NONE => 'invalid_json',
            !is_array($body) => 'unexpected_response',
            !empty($body['debug']['noReply']) => 'no_reply',
            $output === self::TOOL_OUTPUT => 'tool_call',
            str_starts_with($output, 'malformed_') => 'malformed_tool_call',
            $output === 'temp1707816009806' => 'answer',
            default => 'unexpected_response',
        };
        $target = isset($response['id']) ? ($trace->outputs[$output] ?? null) : ($trace->outputs['default_trigger'] ?? null);
        // Only controlled labels and numeric metadata belong in the system journal.
        $method = match ($event['method']['id'] ?? '') {
            'temp1707815934109' => 'main', 'followupMethod1' => 'followup', default => 'other',
        };
        $elapsedMs = (int)round((hrtime(true) - $trace->start) / 1e6);
        syslog(LOG_INFO, 'smarti-rest ' . json_encode([
            'api' => SmartiConfig::restApiId(),
            'method' => $method,
            'source_trigger' => is_numeric($trace->source) ? (int)$trace->source : null,
            'target_trigger' => is_numeric($target) ? (int)$target : null,
            'elapsed_ms' => $elapsedMs,
            'http' => $code,
            'result' => $result,
            ...(isset($trace->media_context) ? ['media_context' => $trace->media_context] : []),
            ...(isset($trace->order_context) ? ['order_context' => $trace->order_context] : []),
        ]));
        self::recordTelemetry($method, $code, $result, $elapsedMs, is_array($body) ? $body : null, $response);
    }

    private static function recordTelemetry(string $method, int $http, string $result, int $elapsedMs, ?array $body, array $response): void
    {
        try {
            $path = self::$telemetryPathOverride ?? self::TELEMETRY_FILE;
            $dir = dirname($path);
            if (is_file($path) ? !is_writable($path) : (!is_dir($dir) || !is_writable($dir))) {
                return;
            }
            $usage = is_array($body['usageMetadata'] ?? null) ? $body['usageMetadata'] : [];
            $debug = is_array($body['debug'] ?? null) ? $body['debug'] : [];
            $searches = is_array($debug['searches'] ?? null) ? $debug['searches'] : [];
            $toolName = null;
            $call = $response['content_4'] ?? null;
            if ($call instanceof SmartiToolValue) {
                $decoded = $call->jsonSerialize();
                $toolName = isset($decoded['name']) && is_string($decoded['name']) ? $decoded['name'] : null;
            } elseif (is_array($call) && isset($call['name']) && is_string($call['name'])) {
                $toolName = $call['name'];
            }
            $guardrails = [];
            if (is_array($debug['guardrails'] ?? null)) {
                foreach ($debug['guardrails'] as $g) {
                    if (is_string($g) && preg_match('/^[a-z0-9_]{1,40}$/', $g)) {
                        $guardrails[] = $g;
                    }
                }
            }
            $record = [
                'ts' => time(),
                'api' => SmartiConfig::restApiId(),
                'method' => $method,
                'http' => $http,
                'result' => $result,
                'elapsed_ms' => $elapsedMs,
                'effort' => isset($debug['effort']) && is_string($debug['effort']) ? $debug['effort'] : null,
                'tokens_in' => (int)($usage['promptTokenCount'] ?? 0),
                'tokens_cached' => (int)($usage['cachedContentTokenCount'] ?? 0),
                'tokens_out' => (int)($usage['candidatesTokenCount'] ?? 0),
                'reasoning_tokens' => (int)($usage['thoughtsTokenCount'] ?? 0),
                'searches' => count($searches),
                'zero_hits' => isset($debug['zeroHits']) ? (int)$debug['zeroHits'] : 0,
                'search_cache_hits' => isset($debug['searchCacheHits']) ? (int)$debug['searchCacheHits'] : 0,
                'top_score' => isset($debug['topScore']) && is_numeric($debug['topScore']) ? (float)$debug['topScore'] : null,
                'guardrails' => $guardrails,
                'sd_feedback' => isset($body['sd_feedback']) ? (string)$body['sd_feedback'] : null,
                'tool_name' => $toolName,
            ];
            $line = json_encode($record, JSON_UNESCAPED_SLASHES) . "\n";
            @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // Never let telemetry affect chat delivery.
        }
    }
}
