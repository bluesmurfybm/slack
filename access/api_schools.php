<?php
/**
 * Coursemos EnvHub 외부 대학 API.
 *
 *   GET access/api_schools.php
 *   Authorization: Bearer <개인 API 토큰>   (포털 로그인 세션도 받는다)
 *
 *   쿼리(모두 선택)
 *     all=1         미사용(schools.active=0) 학교도 포함
 *     ver=4.5       버전이 정확히 같은 학교만
 *     q=강원        대학명에 들어간 글자로 거르기
 *     school_id=12  그 학교만
 *
 *   응답 {ok:true, count:N, rows:[{
 *          name, ver, dev, ops, repo, sso, vpn, os, ops_os,
 *          test_server: {ip, port, username, password, project_root},
 *          ops_server: {username, password, servers: [{server, username, password}]},
 *          ops_db_server: {ip, port, username, password},
 *          cache_server: {ip, port, username, password},
 *          session_server: {ip, port, username, password}
 *        }]}
 *   dev=개발 URL, ops=운영 URL(schools.dev·ops 에 적은 그대로).
 *   sso=운영 SSO 제품명(ops_sso), vpn=VPN/접근제어 프로그램명, os=테스트 서버 OS, ops_os=운영 서버 OS.
 *   값이 없으면 ''. 접속정보가 두 벌인 학교는 행도 둘이라 칸마다 그 행의 값이다.
 *   test_server 는 school_access.test_srv 를 칸별로 나눈 것(access_parse_test_srv()). 비어 있으면
 *   각 칸이 ''(port 는 null). 포트를 안 적은 곳도 null 이다 — 기본값(22)은 쓰는 쪽이 정한다.
 *
 *   ops_server 는 테스트 서버에서 운영 서버로 들어가는 SSH 계정이다. username·password 는 모든 운영 서버
 *   공통 계정이고, servers 는 비밀번호가 다른 서버만 따로 적은 것이다(server = ssh 별칭이나 아이피[:포트]).
 *   쓰는 쪽은 servers 에 맞는 서버가 있으면 그것을, 없으면 공통 계정을 쓴다(access_parse_ops_srv()).
 *   ops_db_server·cache_server·session_server 는 운영 DB 서버·캐시(redis) 서버·세션(redis) 서버의 SSH 접속 정보다.
 *
 *   POST access/api_schools.php  {school_id: 12 또는 [12, 13], active: 0|1}
 *   응답 {ok:true, rows:[{school_id, name, ver, before, active}]}  before=바꾸기 전 active
 *
 * ※ 테스트 서버·운영 DB 서버·캐시 서버의 비밀번호를 평문으로 싣는다. 그래서 HTTPS 요청만 받는다
 *   (localhost 는 개발용으로 예외).
 */
require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/notice_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function api_schools_fail($code, $msg) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) api_schools_fail(405, 'GET·POST 만 지원합니다');
if (!portal_request_is_https()) api_schools_fail(403, 'HTTPS 로만 호출할 수 있습니다');

$me = current_portal_user();
if (!$me) {
    header('WWW-Authenticate: Bearer');
    api_schools_fail(401, '로그인하거나 개인 API 토큰을 보내 주세요');
}
access_session_release();

if ($method === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in) || !array_key_exists('active', $in)) api_schools_fail(400, 'active 를 주세요');
    try {
        $rows = access_schools_set_active(access_db(), (array)($in['school_id'] ?? []), $in['active'], date('Y-m-d H:i:s'));
    } catch (InvalidArgumentException $e) {
        api_schools_fail(400, $e->getMessage());
    } catch (Throwable $e) {
        error_log('[envhub api_schools] ' . $e->getMessage());
        api_schools_fail(500, '저장 중 오류가 났습니다');
    }
    foreach ($rows as $r) {
        foreach (access_notice_changed(['active' => $r['before']], ['active' => $r['active']]) as $label) {
            access_notice_add($me, $r['school_id'], $label . ' 수정');
        }
    }
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

try {
    $pdo  = access_db();
    $where = [];
    $args  = [];
    if (!isset($_GET['all']))                   { $where[] = 's.active = 1'; }
    if (($v = trim((string)($_GET['ver'] ?? ''))) !== '')  { $where[] = 's.ver = ?';    $args[] = $v; }
    if (($q = trim((string)($_GET['q'] ?? ''))) !== '')    { $where[] = 's.name LIKE ?'; $args[] = '%' . addcslashes($q, '%_\\') . '%'; }
    if (($id = (int)($_GET['school_id'] ?? 0)) > 0)        { $where[] = 's.id = ?';     $args[] = $id; }
    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

    // 접속 정보가 아직 없는 학교도 목록에 있어야 한다 — access_api.php 와 같이 schools 기준 LEFT JOIN
    // 필요한 칸만 고른다: 대학명·버전·개발/운영 URL(schools) + 저장소·테스트 서버 정보(school_access)
    $st  = $pdo->prepare("
        SELECT s.name, s.ver, s.dev, s.ops, a.repo, a.test_srv, a.ops_srv, a.ops_db_srv, a.cache_srv, a.session_srv, a.ops_sso, a.vpn, a.os, a.ops_os
        FROM schools s
        LEFT JOIN school_access a ON a.school_id = s.id
        {$whereSql}
        ORDER BY s.ver+0, s.ver, a.sort_no, s.name
    ");
    $st->execute($args);

    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $rows[] = [
            'name'        => (string)$r['name'],
            'ver'         => (string)$r['ver'],
            'dev'         => trim((string)($r['dev'] ?? '')),
            'ops'         => trim((string)($r['ops'] ?? '')),
            'repo'        => trim((string)($r['repo'] ?? '')),
            'sso'         => trim((string)($r['ops_sso'] ?? '')),
            'vpn'         => trim((string)($r['vpn'] ?? '')),
            'os'          => trim((string)($r['os'] ?? '')),
            'ops_os'      => trim((string)($r['ops_os'] ?? '')),
            // test_srv 는 암호화돼 있다(access_secret_cols) — 풀고 나서 칸별로 나눈다
            'test_server' => access_parse_test_srv(access_dec((string)($r['test_srv'] ?? ''))),
            'ops_server' => access_parse_ops_srv(access_dec((string)($r['ops_srv'] ?? ''))),
            'ops_db_server' => access_parse_ssh_srv(access_dec((string)($r['ops_db_srv'] ?? ''))),
            'cache_server' => access_parse_ssh_srv(access_dec((string)($r['cache_srv'] ?? ''))),
            'session_server' => access_parse_ssh_srv(access_dec((string)($r['session_srv'] ?? ''))),
        ];
    }

    echo json_encode(['ok' => true, 'count' => count($rows), 'rows' => $rows],
                     JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    error_log('[envhub api_schools] ' . $e->getMessage());
    api_schools_fail(500, '조회 중 오류가 났습니다');
}
