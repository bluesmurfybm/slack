<?php
/**
 * 화면
 *   GET    /runs                 회차 목록 + 설정·작업기 상태
 *   POST   /runs                 지금 실행 {kind: check|manual, env: dev|ops|both, school_ids: [..]|null}
 *                                또는 {from_check: 회차 id} — 사전 점검에서 변경 가능했던 곳만 실제 변경
 *   GET    /runs/{id}            회차 + 대학별 행(테스트·운영 한 줄)
 *   DELETE /runs/{id}            회차 삭제(끝난 회차만. 저장 안 된 새 비밀번호가 남은 회차는 409)
 *   POST   /runs/{id}/archive    보관 {on: true|false} — 보관한 회차는 탭에서 빠지고 보관함에 보인다
 *   POST   /runs/{id}/retry      실패한 줄 다시 시도 {item_ids: [..]|null}
 *   POST   /runs/{id}/cancel     아직 시작하지 않은 줄 취소
 *   GET    /settings             자동 여부·주기·다음 실행일·작업기 상태
 *   PUT    /settings             {enabled, interval_months, next_run_at}
 *   GET    /schools              사용 중인 대학 + 제외 여부
 *   PUT    /exclude              변경 제외 대학 {excluded: [{school_id, reason}]}
 * 작업기 (사무실 envlog 엔진 안에서 도는 worker/worker.py)
 *   POST   /worker/poll          살아 있음 알림. 주기가 됐으면 자동 회차를 만든다
 *   POST   /worker/claim         대기 줄 가져가기 {limit}
 *   POST   /worker/report        단계별 결과 {item_id, event, …}
 *
 * 모든 경로가 로그인 세션 또는 Authorization: Bearer <개인 API 토큰> 을 받는다.
 */

require_once __DIR__ . '/bootstrap.php';

try {
    $req = pwc_request_from_globals();
} catch (PwcError $e) {
    pwc_send(pwc_json(['detail' => $e->getMessage()], $e->status()));
    exit;
}

$config = pwc_config_from_portal();
$identity = pwc_session_identity();
// 세션 잠금을 쥐고 있으면 동시 요청이 직렬화된다
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$pdo = pwc_connect($config);
pwc_migrate($pdo);
$ctx = ['config' => $config, 'pdo' => $pdo, 'identity' => $identity];
if ($identity) pwc_exclude_seed($ctx);

pwc_send(pwc_handle($ctx, $req));
