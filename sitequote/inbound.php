<?php
/**
 * 홈페이지 견적문의·상담문의 수신 — 로그인 없이 서명으로 확인한다.
 *
 *   POST inbound.php   본문 JSON {kind, ext_id, company, name, phone, email, title, message, url}
 *     X-BQ-Timestamp: <unix 초>
 *     X-BQ-Signature: hex( HMAC-SHA256( "<timestamp>.<본문 그대로>", 비밀키 ) )
 *
 * 비밀키는 config.local.php 의 'siteblog_api_secret' — 홈페이지와의 연동은 모두 이 키 하나를 쓴다. 없거나 32자보다 짧으면 수신을 받지 않는다(503).
 * 시각이 5분 넘게 어긋난 요청은 버린다 — 가로챈 요청을 나중에 다시 보내는 것을 막는다.
 */

date_default_timezone_set('Asia/Seoul');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib.php';

function bq_in_out(int $status, array $o): void {
  http_response_code($status);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($o, JSON_UNESCAPED_UNICODE);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { bq_in_out(405, ['ok' => false, 'error' => 'POST 만 받습니다']); exit; }
$secret = (string)bq_local('siteblog_api_secret', '');
if (strlen($secret) < 32) { bq_in_out(503, ['ok' => false, 'error' => '수신 비밀키가 설정되지 않았습니다']); exit; }

$raw = (string)file_get_contents('php://input');
$ts  = (string)($_SERVER['HTTP_X_BQ_TIMESTAMP'] ?? '');
$sig = strtolower((string)($_SERVER['HTTP_X_BQ_SIGNATURE'] ?? ''));
if (!ctype_digit($ts) || abs(time() - (int)$ts) > 300 || !hash_equals(hash_hmac('sha256', $ts . '.' . $raw, $secret), $sig)) {
  bq_in_out(401, ['ok' => false, 'error' => '서명이 맞지 않습니다']);
  exit;
}
$p = json_decode($raw, true);
if (!is_array($p) || strlen($raw) > 200000) { bq_in_out(400, ['ok' => false, 'error' => '본문 형식이 올바르지 않습니다']); exit; }

try {
  $r = bq_inbound(bq_db(), $p);
} catch (Throwable $e) {
  error_log('[sitequote] 수신 실패: ' . $e->getMessage());
  bq_in_out($e instanceof PDOException ? 500 : 400, ['ok' => false, 'error' => $e instanceof PDOException ? '저장하지 못했습니다' : $e->getMessage()]);
  exit;
}
bq_in_out(200, ['ok' => true, 'id' => $r['id'], 'duplicate' => $r['duplicate']]);
if (!$r['duplicate']) {
  // 홈페이지가 응답을 기다리지 않게 알림은 응답을 보낸 뒤에
  if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
  bq_notify_inquiry($r);
}
