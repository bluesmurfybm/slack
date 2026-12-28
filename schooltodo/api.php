<?php
/**
 *   GET    /whoami                로그인 사용자 · 상태 목록
 *   GET    /sheets                시트 목록 + 상태별 대학 수
 *   POST   /sheets                시트 만들기 {title, description, visibility, viewers}
 *   GET    /sheets/{id}           시트 + 대학별 행 (?status=미조치 로 거르기)
 *   PUT    /sheets/{id}           시트 이름·설명·공개 범위(visibility)·명단(viewers) 수정
 *   GET    /members               계정 후보 목록 {email, name, bot}
 *   DELETE /sheets/{id}           시트 삭제
 *   PUT    /sheets/{id}/cells     대학별 상태 채우기 {items: [{school_id | school[, ver], status, note}]}
 *   GET    /sheets/{id}/cells/{school_id}/history   셀이 바뀌기 전 값 (최근 10건)
 *   GET    /sheets/{id}/versions  버전별 대학 상태·갱신 날짜 (?ver=4.5 ?status=미조치)
 *   PUT    /sheets/{id}/favorite  내 즐겨찾기 켜고 끄기 {favorite: true|false}
 *   PUT    /sheets/{id}/status    대학별 상태 변경 {items: [{school_id | school[, ver], status, note}]}
 *                                 — status 는 영문 코드·한글 둘 다
 *   GET    /schools               대학 목록 + 대학별 시트 상태, 완료·대상 시트 수 (?all=1 이면 보관한 시트도)
 *   GET    /schools/{school_id}   그 대학의 시트별 상태·메모 (?all=1 이면 보관한 시트도)
 *
 * 모든 경로가 로그인 세션 또는 Authorization: Bearer <개인 API 토큰> 을 받는다.
 */

const PORTAL_API_SCOPES = ['GET' => 'tasksheet.read'];

require_once __DIR__ . '/bootstrap.php';

try {
    $req = schooltodo_request_from_globals();
} catch (SchooltodoError $e) {
    schooltodo_send(schooltodo_json(['detail' => $e->getMessage()], $e->status()));
    exit;
}

$config = schooltodo_config_from_portal();
$identity = schooltodo_api_identity($config);
// 세션 잠금을 쥐고 있으면 동시 요청이 직렬화된다
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$pdo = schooltodo_connect($config);
schooltodo_migrate($pdo);

schooltodo_send(schooltodo_handle([
    'config' => $config,
    'pdo' => $pdo,
    'identity' => $identity,
], $req));
