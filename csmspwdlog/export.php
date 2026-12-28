<?php
/**
 * 요청 이력 엑셀 내려받기 — 화면에 걸린 검색 조건(q, result, from, to)을 그대로 받아 같은 조건의 전체 목록을 내보낸다.
 *  GET export.php?q=&result=&from=YYYY-MM-DD&to=YYYY-MM-DD
 * 화면의 페이지 나눔(limit/offset)은 따르지 않는다. 한 번에 최대 CSMSPWDLOG_EXPORT_MAX 건.
 */
require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/../bluecart/includes/XlsxWriter.php';

const CSMSPWDLOG_EXPORT_MAX = 50000;

// 파일 응답이라 오류도 JSON 이 아니라 글자로 보여 준다
$fail = function (int $status, string $msg) {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    exit($msg);
};

if (!current_portal_user()) $fail(401, '로그인이 필요합니다.');
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

try {
    $pdo = portal_db();
    csmspwdlog_table($pdo);
    $res = csmspwdlog_list($pdo, ['limit' => CSMSPWDLOG_EXPORT_MAX, 'offset' => 0] + $_GET, CSMSPWDLOG_EXPORT_MAX);
} catch (Throwable $e) {
    error_log('[csmspwdlog] export: ' . $e->getMessage());
    $fail(500, '내려받기에 실패했습니다.');
}

$env = ['ops' => '운영', 'dev' => '테스트'];
$rows = [];
$no = (int)$res['total'];   // 화면과 같은 순번: 최신이 가장 큰 번호
foreach ($res['rows'] as $r) {
    $rows[] = [
        $no--,
        (string)$r['created_at'],
        (string)($r['portal_name'] ?: $r['slack_name'] ?: $r['slack_user_id']),
        (string)$r['slack_name'],
        (string)$r['slack_email'],
        (string)$r['school_name'],
        (string)$r['ver'],
        $env[$r['env']] ?? (string)$r['env'],
        (string)$r['host'],
        (string)$r['url_raw'],
        CSMSPWDLOG_RESULTS[$r['result']] ?? (string)$r['result'],
        (string)$r['detail'],
    ];
}

$x = new XlsxWriter();
$x->addSheet('요청 이력',
    ['순번', '요청 시각', '요청자', '슬랙 이름', '슬랙 이메일', '대학', '버전', '구분', '주소', '입력 원문', '결과', '비고'],
    $rows, [8, 20, 14, 16, 28, 26, 8, 8, 30, 44, 10, 26]);
$x->download('PwdLog_요청이력_' . date('Ymd_His') . '.xlsx');
