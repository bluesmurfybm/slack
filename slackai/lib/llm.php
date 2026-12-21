<?php
/**
 * Claude(Anthropic) Messages API 호출. 서버가 회사 API 키(config.php 의 slackai_api_key)로 직접 부른다.
 * SDK 없이 curl 을 쓴다(포털의 다른 모듈 — envlog/ai.php, studio — 과 같은 방식).
 *
 *  - 출력은 구조화 출력(output_config.format = json_schema)으로 받는다. 스키마가 받지 않는 제약(minimum 등)은 떼고 보낸다.
 *  - 429 · 529 · 5xx 는 Retry-After 만큼(최대 30초) 쉬고 두 번까지 다시 부른다.
 *  - 모델이 거절(stop_reason = refusal)하면 서버 쪽 대체 모델로 넘기도록 fallbacks 를 함께 보낸다(지원하는 모델만).
 *    그 요청 모양을 받지 않으면(400) fallbacks 없이 한 번 더 부른다.
 *  - 비용은 응답의 사용량과 아래 단가로 계산한다. 단가는 바뀔 수 있다 — 모르는 모델은 0 으로 적힌다.
 */

const SLACKAI_LLM_ENDPOINT = 'https://api.anthropic.com/v1/messages';
const SLACKAI_LLM_VERSION  = '2023-06-01';
const SLACKAI_LLM_FALLBACK_BETA = 'server-side-fallback-2026-07-01';

/** 설정 화면의 짧은 이름 → API 모델 ID */
const SLACKAI_LLM_MODELS = ['haiku' => 'claude-haiku-5-5', 'sonnet' => 'claude-sonnet-5-5', 'opus' => 'claude-opus-5-5'];
/** 단가(USD / 100만 토큰) */
const SLACKAI_LLM_PRICING = [
    'claude-haiku-5-5'  => ['in' => 0.10, 'out' => 0.50],
    'claude-sonnet-5-5' => ['in' => 2.00, 'out' => 10.00],
    'claude-opus-5-5'   => ['in' => 4.00, 'out' => 20.00],
    'claude-fable-5-2'  => ['in' => 8.00, 'out' => 40.00],
];
/** 거절했을 때 서버 쪽 대체 모델로 넘길 수 있는 모델 */
const SLACKAI_LLM_FALLBACK_MODELS = ['claude-sonnet-5-5', 'claude-opus-5-5', 'claude-fable-5-2'];

class SlackAiLlmError extends RuntimeException {
    public bool $retryable;
    public function __construct(string $message, bool $retryable = false) {
        parent::__construct($message);
        $this->retryable = $retryable;   // true 면 잠시 뒤 다시 해 볼 만하다(혼잡·일시 오류)
    }
}

/** 호출은 됐지만(비용이 나갔지만) 쓸 수 없는 답. 사용량을 함께 들고 있다 */
class SlackAiLlmUsageError extends SlackAiLlmError {
    public array $usage;
    public function __construct(string $message, array $usage) {
        parent::__construct($message, false);
        $this->usage = $usage;
    }
}

function slackai_llm_model(string $name): string {
    return SLACKAI_LLM_MODELS[$name] ?? $name;
}

function slackai_llm_cost(string $model, int $in, int $out): float {
    $p = SLACKAI_LLM_PRICING[$model] ?? ['in' => 0.0, 'out' => 0.0];
    return round(($in * $p['in'] + $out * $p['out']) / 1000000, 6);
}

/** 구조화 출력이 받지 않는 제약을 뗀다(숫자 범위·배열 길이). 뗀 것은 글로 돌려준다 */
function slackai_llm_schema(array $schema, string $path = '', array &$dropped = []): array {
    foreach (['minimum', 'maximum', 'multipleOf', 'minItems', 'maxItems', 'minLength', 'maxLength'] as $k) {
        if (array_key_exists($k, $schema)) {
            $dropped[] = '- ' . ($path !== '' ? $path : '(전체)') . ": $k = " . json_encode($schema[$k]);
            unset($schema[$k]);
        }
    }
    foreach ($schema['properties'] ?? [] as $name => $sub) {
        if (is_array($sub)) $schema['properties'][$name] = slackai_llm_schema($sub, ltrim("$path.$name", '.'), $dropped);
    }
    if (is_array($schema['items'] ?? null)) $schema['items'] = slackai_llm_schema($schema['items'], $path . '[]', $dropped);
    return $schema;
}

/** 모델 출력에서 JSON 객체 하나를 꺼낸다(앞뒤에 글이나 ```json 이 붙어 있어도 된다) */
function slackai_llm_json(string $text): ?array {
    $raw = trim($text);
    if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $raw, $m)) $raw = $m[1];
    elseif ($raw === '' || $raw[0] !== '{') {
        $a = strpos($raw, '{'); $b = strrpos($raw, '}');
        if ($a !== false && $b !== false && $b > $a) $raw = substr($raw, $a, $b - $a + 1);
    }
    $d = json_decode($raw, true);
    return is_array($d) && !array_is_list($d) ? $d : null;
}

/** 실제 HTTP 호출. @return array{status:int, body:string, retry_after:int} */
function slackai_llm_http(array $headers, string $body, int $timeout): array {
    $retryAfter = 0;
    $ch = curl_init(SLACKAI_LLM_ENDPOINT);
    $opt = [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$retryAfter) {
            if (stripos($line, 'retry-after:') === 0) $retryAfter = (int)trim(substr($line, 12));
            return strlen($line);
        },
    ];
    $ca = __DIR__ . '/../../core/cacert.pem';   // 로컬 PHP 에는 CA 묶음이 없을 수 있다
    if (is_file($ca)) $opt[CURLOPT_CAINFO] = $ca;
    curl_setopt_array($ch, $opt);
    $res = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false) throw new SlackAiLlmError('Claude API 에 연결하지 못했습니다: ' . $err, true);
    return ['status' => $status, 'body' => (string)$res, 'retry_after' => $retryAfter];
}

/**
 * 요청 하나를 보내고 답(JSON)과 사용량을 받는다. 혼잡·일시 오류는 쉬었다 다시 부르고, 거절에 대비한 fallbacks 를 붙인다(위 설명).
 * @return array{0: array, 1: array{model:string, tokens_in:int, tokens_out:int, cost_usd:float}}
 * @throws SlackAiLlmError
 */
function slackai_llm_send(string $key, array $body, int $timeout, callable $http, callable $sleep): array {
    $model = (string)$body['model'];
    $headers = ['Content-Type: application/json', 'x-api-key: ' . $key, 'anthropic-version: ' . SLACKAI_LLM_VERSION];
    $fallback = in_array($model, SLACKAI_LLM_FALLBACK_MODELS, true);

    $in = 0; $out = 0; $used = $model;
    for ($try = 0; ; $try++) {
        $send = $body; $hs = $headers;
        if ($fallback) { $send['fallbacks'] = 'default'; $hs[] = 'anthropic-beta: ' . SLACKAI_LLM_FALLBACK_BETA; }
        $r = $http($hs, json_encode($send, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $timeout);
        $status = (int)$r['status'];
        $d = json_decode((string)$r['body'], true);
        $msg = is_array($d) ? (string)($d['error']['message'] ?? '') : '';

        if ($status === 400 && $fallback && preg_match('/fallback|anthropic-beta|beta/i', $msg)) { $fallback = false; continue; }   // 이 요청 모양을 받지 않는다
        if (in_array($status, [429, 500, 502, 503, 504, 529], true)) {
            if ($try >= 2) throw new SlackAiLlmError("Claude API 가 혼잡하거나 일시 오류입니다(HTTP $status)" . ($msg !== '' ? ": $msg" : ''), true);
            $sleep(min(30, max(2, (int)($r['retry_after'] ?? 0))));
            continue;
        }
        if ($status !== 200 || !is_array($d)) {
            // 401(키 오류) · 400(요청 오류) · 403 · 404(모델 없음) 는 다시 해도 같다
            throw new SlackAiLlmError("Claude API 오류(HTTP $status)" . ($msg !== '' ? ": $msg" : ''));
        }
        $in += (int)($d['usage']['input_tokens'] ?? 0) + (int)($d['usage']['cache_read_input_tokens'] ?? 0) + (int)($d['usage']['cache_creation_input_tokens'] ?? 0);
        $out += (int)($d['usage']['output_tokens'] ?? 0);
        $used = (string)($d['model'] ?? $model);
        break;
    }
    return [$d, ['model' => $used, 'tokens_in' => $in, 'tokens_out' => $out, 'cost_usd' => slackai_llm_cost($model, $in, $out)]];
}

/**
 * 한 번 묻고 스키마에 맞는 JSON 을 받는다.
 * @param array $opt  model(짧은 이름이나 ID) · system · user · schema · max_tokens(기본 16000) · effort(low|medium|high) · timeout(초)
 * @param callable|null $http  fn(array $headers, string $body, int $timeout): array — 테스트에서 바꿔 끼운다
 * @param callable|null $sleep fn(int $sec): void
 * @return array{data:array, model:string, tokens_in:int, tokens_out:int, cost_usd:float}
 * @throws SlackAiLlmError
 */
function slackai_llm_generate(string $key, array $opt, ?callable $http = null, ?callable $sleep = null): array {
    if ($key === '') throw new SlackAiLlmError('Claude API 키가 없습니다(config.php 의 slackai_api_key)');
    $http = $http ?? 'slackai_llm_http';
    $sleep = $sleep ?? 'sleep';
    $model = slackai_llm_model((string)($opt['model'] ?? 'sonnet'));
    $dropped = [];
    $schema = slackai_llm_schema((array)$opt['schema'], '', $dropped);
    $system = (string)$opt['system'] . ($dropped ? "\n\n## 지켜야 할 한도\n" . implode("\n", $dropped) : '');

    $body = [
        'model' => $model,
        'max_tokens' => max(1024, (int)($opt['max_tokens'] ?? 16000)),
        'system' => $system,
        'messages' => [['role' => 'user', 'content' => (string)$opt['user']]],
        'output_config' => ['format' => ['type' => 'json_schema', 'schema' => $schema],
                            'effort' => in_array($opt['effort'] ?? '', ['low', 'medium', 'high'], true) ? $opt['effort'] : 'medium'],
    ];
    [$d, $usage] = slackai_llm_send($key, $body, max(30, (int)($opt['timeout'] ?? 300)), $http, $sleep);
    $stop = (string)($d['stop_reason'] ?? '');
    if ($stop === 'refusal') throw new SlackAiLlmUsageError('모델이 이 요청에 답하지 않았습니다(refusal)', $usage);
    if ($stop === 'max_tokens') throw new SlackAiLlmUsageError('답이 길이 한도에서 잘렸습니다(max_tokens)', $usage);
    $text = '';
    foreach ((array)($d['content'] ?? []) as $b) {
        if (is_array($b) && ($b['type'] ?? '') === 'text') $text .= (string)($b['text'] ?? '');
    }
    $data = slackai_llm_json($text);
    if ($data === null) throw new SlackAiLlmUsageError('모델 답에서 JSON 을 읽지 못했습니다', $usage);
    return ['data' => $data] + $usage;
}

/**
 * 도구를 쓰는 대화의 한 차례. 지금까지의 대화(messages)를 보내고 모델의 답(content 블록 그대로)을 받는다.
 * 모델이 도구를 부르면 stop_reason 이 tool_use 다 — 부른 쪽이 도구를 실행해 tool_result 를 붙여 다시 부른다.
 * 답의 content 는 고치지 않고 다음 차례의 assistant 글로 그대로 돌려보내야 한다(생각 블록 포함).
 * @param array $opt model · system · messages · tools · schema(마지막 답의 JSON 틀) · max_tokens · effort · timeout
 * @return array{content:array, stop:string, model:string, tokens_in:int, tokens_out:int, cost_usd:float}
 * @throws SlackAiLlmError
 */
function slackai_llm_turn(string $key, array $opt, ?callable $http = null, ?callable $sleep = null): array {
    if ($key === '') throw new SlackAiLlmError('Claude API 키가 없습니다(config.php 의 slackai_api_key)');
    $dropped = [];
    $schema = slackai_llm_schema((array)$opt['schema'], '', $dropped);
    $body = [
        'model' => slackai_llm_model((string)($opt['model'] ?? 'opus')),
        'max_tokens' => max(1024, (int)($opt['max_tokens'] ?? 16000)),
        'system' => (string)$opt['system'],
        'messages' => array_values((array)$opt['messages']),
        'tools' => array_values((array)$opt['tools']),
        'cache_control' => ['type' => 'ephemeral'],   // 차례마다 앞부분이 같다: 다시 읽는 값을 줄인다
        'output_config' => ['format' => ['type' => 'json_schema', 'schema' => $schema],
                            'effort' => in_array($opt['effort'] ?? '', ['low', 'medium', 'high'], true) ? $opt['effort'] : 'medium'],
    ];
    [$d, $usage] = slackai_llm_send($key, $body, max(30, (int)($opt['timeout'] ?? 300)), $http ?? 'slackai_llm_http', $sleep ?? 'sleep');
    $stop = (string)($d['stop_reason'] ?? '');
    if ($stop === 'refusal') throw new SlackAiLlmUsageError('모델이 이 요청에 답하지 않았습니다(refusal)', $usage);
    if ($stop === 'max_tokens') throw new SlackAiLlmUsageError('답이 길이 한도에서 잘렸습니다(max_tokens)', $usage);
    $content = array_values(array_filter((array)($d['content'] ?? []), 'is_array'));
    if (!$content) throw new SlackAiLlmUsageError('모델의 답이 비어 있습니다', $usage);
    return ['content' => $content, 'stop' => $stop] + $usage;
}
