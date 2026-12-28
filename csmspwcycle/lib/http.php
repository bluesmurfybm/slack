<?php

class PwcError extends RuntimeException {
    /**
     * @param string $detail
     * @param int $status
     */
    public function __construct($detail, $status = 400) {
        parent::__construct($detail, $status);
    }

    /**
     * @return int
     */
    public function status() {
        return $this->getCode() ?: 400;
    }
}

/**
 * @return array
 */
function pwc_request_from_globals() {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'HEAD') $method = 'GET';

    $path = trim((string)($_GET['p'] ?? ''), '/');
    $seg = $path === '' ? [] : explode('/', $path);

    $raw = file_get_contents('php://input');
    $body = [];
    if ($raw !== '' && $raw !== false) {
        $body = json_decode($raw, true);
        if (!is_array($body)) throw new PwcError('본문을 읽을 수 없습니다', 422);
    }

    return ['method' => $method, 'seg' => $seg, 'body' => $body, 'query' => $_GET];
}

/**
 * @param mixed $data
 * @param int $status
 * @return array
 */
function pwc_json($data, $status = 200) {
    return ['status' => $status, 'data' => $data];
}

/**
 * @param array $res
 */
function pwc_send($res) {
    http_response_code($res['status']);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($res['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * @param array $ctx
 * @param array $req
 * @return array
 */
function pwc_handle($ctx, $req) {
    try {
        return pwc_route($ctx, $req);
    } catch (PwcError $e) {
        return pwc_json(['detail' => $e->getMessage()], $e->status());
    } catch (Throwable $e) {
        // 비밀번호가 든 값이 예외 문구에 섞이지 않게 종류와 위치만 남긴다
        error_log('[csmspwcycle] ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine() . ' ' . $e->getMessage());
        return pwc_json(['detail' => '요청이 실패했습니다'], 500);
    }
}

/**
 * @param array $ctx
 * @param array $req
 * @return array
 */
function pwc_route($ctx, $req) {
    if (!$ctx['identity']) throw new PwcError('로그인이 필요합니다', 401);

    return match ($req['seg'][0] ?? '') {
        'runs' => pwc_route_runs($ctx, $req),
        'settings', 'schools', 'exclude' => pwc_route_settings($ctx, $req),
        'worker' => pwc_route_worker($ctx, $req),
        default => throw new PwcError('없는 API 입니다', 404),
    };
}

/**
 * @param mixed $value
 * @param string $label
 * @param int $max
 * @return string
 */
function pwc_want_text($value, $label, $max) {
    if (is_array($value)) throw new PwcError("{$label} 은(는) 글자여야 합니다", 422);
    $text = trim((string)$value);
    if (mb_strlen($text) > $max) $text = mb_substr($text, 0, $max);
    return $text;
}

/**
 * @param mixed $value
 * @return int[] 양의 정수만, 중복 없이
 */
function pwc_want_ids($value) {
    if (!is_array($value)) return [];
    $out = [];
    foreach ($value as $v) {
        $n = (int)$v;
        if ($n > 0) $out[$n] = $n;
    }
    return array_values($out);
}
