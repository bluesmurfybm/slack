<?php
/**
 * 로그인 사용자. 브라우저 세션만 받는다 — API 토큰으로는 이 모듈을 볼 수 없다.
 * 대표 판정은 포털 고정 관리자(board_is_owner)다. 일반 포털 관리자는 대표가 아니다.
 *
 * @return array{id:int, email:string, name:string, owner:bool}|null
 */
function bpulse_identity(): ?array {
    require_once __DIR__ . '/../core/auth.php';
    require_once __DIR__ . '/../core/board.php';

    if (portal_auth_via_token()) return null;
    $user = current_portal_user();
    if (!$user) return null;

    return [
        'id' => (int)$user['id'],
        'email' => strtolower(trim($user['email'])),
        'name' => (string)$user['name'],
        'owner' => board_is_owner(trim($user['email'])),
    ];
}

/** 요청 처리에 넘길 것. session 은 참조라 고치면 로그인 세션에 남는다. */
function bpulse_ctx(?array $identity): array {
    return ['pdo' => portal_db(), 'identity' => $identity, 'session' => &$_SESSION, 'host' => (string)($_SERVER['HTTP_HOST'] ?? '')];
}

/** 볼 것이 없는 사람에게는 모듈이 없는 것처럼 답한다. */
function bpulse_can_enter(PDO $pdo, ?array $identity): bool {
    return $identity !== null && ($identity['owner'] || bpulse_shares_for($pdo, $identity['id']) !== []);
}

function bpulse_asset(string $rel): string {
    return $rel . '?v=' . (int)@filemtime(__DIR__ . '/' . $rel);
}
