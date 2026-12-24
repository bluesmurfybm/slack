<?php
/**
 * 홈페이지 수신 시험 — 서명한 문의 한 건을 보낸다. 홈페이지에 넣을 전송 코드의 견본이기도 하다.
 *   php sitequote/tools/send_test.php http://127.0.0.1:8080/sitequote/inbound.php [견적문의|상담문의]
 * 비밀키는 config.local.php 의 siteblog_api_secret 을 읽는다.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../db.php';

$url = $argv[1] ?? '';
if ($url === '') { fwrite(STDERR, "주소를 주세요: php sitequote/tools/send_test.php <inbound.php 주소> [문의 종류]\n"); exit(1); }
$secret = (string)bq_local('siteblog_api_secret', '');
if (strlen($secret) < 32) { fwrite(STDERR, "config.local.php 에 siteblog_api_secret(32자 이상)이 없습니다.\n"); exit(1); }

$body = json_encode([
  'kind' => $argv[2] ?? '견적문의', 'ext_id' => 'test-' . time(), 'company' => '시험업체', 'name' => '홍길동',
  'phone' => '010-0000-0000', 'email' => 'test@example.com', 'title' => '홈페이지 제작 견적 문의 (시험)',
  'message' => "수신 시험입니다.\n기업 홈페이지 리뉴얼 견적을 받고 싶습니다.", 'url' => '',
], JSON_UNESCAPED_UNICODE);
$ts = (string)time();
$ctx = stream_context_create(['http' => [
  'method' => 'POST', 'timeout' => 5, 'ignore_errors' => true, 'content' => $body,
  'header' => "Content-Type: application/json\r\nX-BQ-Timestamp: {$ts}\r\nX-BQ-Signature: " . hash_hmac('sha256', $ts . '.' . $body, $secret) . "\r\n",
]]);
echo ($http_response_header[0] ?? ''), "\n", file_get_contents($url, false, $ctx), "\n";
