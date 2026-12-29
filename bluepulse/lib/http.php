<?php

class BpulseError extends RuntimeException {
    public function __construct(string $detail, public readonly int $status = 400) {
        parent::__construct($detail);
    }
}

function bpulse_request_from_globals(): array {
    $path = trim((string)($_GET['p'] ?? ''), '/');
    $raw = (string)file_get_contents('php://input');
    $body = $raw === '' ? [] : json_decode($raw, true);
    if (!is_array($body)) throw new BpulseError('본문을 읽을 수 없습니다', 422);

    return [
        'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
        'seg' => $path === '' ? [] : explode('/', $path),
        'body' => $body,
        'xhr' => ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'bluepulse',
    ];
}

function bpulse_json(mixed $data, int $status = 200): array {
    return ['status' => $status, 'data' => $data];
}

function bpulse_send(array $res): void {
    http_response_code($res['status']);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($res['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function bpulse_handle(array $ctx, array $req): array {
    try {
        return bpulse_route($ctx, $req);
    } catch (BpulseError $e) {
        return bpulse_json(['detail' => $e->getMessage()], $e->status);
    } catch (Throwable $e) {
        error_log('[bluepulse] ' . $e);
        return bpulse_json(['detail' => '요청이 실패했습니다'], 500);
    }
}

/**
 * 남에게 열린 경로는 GET /shared 와, 고른 평가위원에게만 열리는 /review 둘이다. 나머지는 여기서 한 번에 막으므로 새 경로를 더해도
 * 저절로 대표 전용이 되고 잠금도 걸린다. 권한이 없다고 말하지 않고 없는 경로와 똑같이 답한다.
 */
function bpulse_route(array $ctx, array $req): array {
    $me = $ctx['identity'];
    if (!$me) throw new BpulseError('로그인이 필요합니다', 401);

    if ($req['seg'] === ['shared'] && $req['method'] === 'GET') {
        return bpulse_json(array_map('bpulse_share_view', bpulse_shares_for($ctx['pdo'], $me['id'])));
    }
    if ($req['seg'] === ['review'] && ($res = bpulse_route_judge($ctx, $req))) return $res;
    if ($me['owner'] !== true) throw new BpulseError('없는 API 입니다', 404);
    // 다른 사이트의 폼이 대표의 로그인으로 설정을 바꾸지 못하게 한다. 이 머리글은 폼으로 보낼 수 없다
    if ($req['method'] !== 'GET' && !$req['xhr']) throw new BpulseError('잘못된 요청입니다', 403);

    if (($req['seg'][0] ?? '') === 'lock') return bpulse_route_lock($ctx, $req);
    bpulse_require_unlocked($ctx);
    // 세션을 쥐고 있으면 동시 요청이 줄을 선다. 잠금을 확인했으면 더 쓸 일이 없다
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

    return match ($req['seg'][0] ?? '') {
        'periods' => bpulse_route_periods($ctx, $req),
        'slack-map' => bpulse_route_slack_map($ctx, $req),
        'leaves' => bpulse_route_leaves($ctx, $req),
        'aliases' => bpulse_route_aliases($ctx, $req),
        'candidates' => bpulse_route_candidates($ctx, $req),
        default => throw new BpulseError('없는 API 입니다', 404),
    };
}
