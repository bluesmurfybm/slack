<?php
/**
 * AI 초안 시험 — 화면 없이 실제 Anthropic API 를 한 번 불러 키 · 모델 · 응답을 확인한다 (한 번에 수십~수백 원).
 *   php sitequote/tools/ai_test.php                    → B(bluon-s 구축형) · 예산 없음 · 견본 범위
 *   php sitequote/tools/ai_test.php C 22000000         → C(bluon 공공기관형) · 예산 2,200만원(VAT 포함) · 견본 범위
 *   php sitequote/tools/ai_test.php B 0 "범위 글 …"     → 범위를 직접
 * 요약을 화면에 찍고, 초안 전체를 var/sitequote/tmp/ai_test_<프리셋>.json 에 남긴다(키는 남기지 않는다).
 * 키는 화면과 같게 config.local.php 의 anthropic_api_key 를 쓴다(개인 키는 로그인한 사람 것이라 여기서는 안 쓴다).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('Asia/Seoul');
if (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_cp_set')) @sapi_windows_cp_set(65001);   // 명령 창에서 한글이 깨지지 않게
require __DIR__ . '/../db.php';
require __DIR__ . '/../lib.php';
require __DIR__ . '/../ai_lib.php';

$preset = strtoupper((string)($argv[1] ?? 'B'));
$budget = (int)preg_replace('/[^\d]/', '', (string)($argv[2] ?? '0'));
$samples = [
  'A' => ['(주)테스트상사', 'Wix 홈페이지 구축 견적의 건', "Wix 로 회사 소개 홈페이지 구축. 메인 + 서브 8p, 국문, 문의 폼, 기존 사이트 글·사진 이관(약 30건), 도메인 연결."],
  'B' => ['(주)테스트정밀', '기업 홈페이지 신규 구축 견적의 건', "기업 홈페이지 신규 구축. 메인 + 서브 20p, 국·영문, 게시판 4종(공지·뉴스·자료실·문의), 제품 DB(약 120건) 이관, 반응형. 문의 폼은 담당자 메일로 발송."],
  'C' => ['○○문화재단', '홈페이지 재구축 용역', "공공기관 홈페이지 재구축. 현행 ASP 사이트를 PHP 로 전환. 메뉴 40p 내외, 게시판 6종, 대관 예약(관리자 승인형), 기존 게시물 약 3,000건 이관, 웹 접근성 준수(인증마크 획득은 선택), 반응형, 보안취약점 점검 대응, 산출물 일체 납품, 무상 유지보수 1년."],
];
if (!isset($samples[$preset])) { fwrite(STDERR, "프리셋은 A · B · C 중 하나입니다.\n"); exit(1); }
[$customer, $subject, $scope] = $samples[$preset];
if (trim((string)($argv[3] ?? '')) !== '') $scope = (string)$argv[3];

$won = fn($n) => number_format((float)$n);
$out = ['at' => date('Y-m-d H:i:s'), 'preset' => $preset, 'budget' => $budget, 'scope' => $scope, 'php' => PHP_VERSION . ' ' . PHP_OS_FAMILY,
        'effort' => (string)bq_local('sitequote_ai_effort', '') ?: '(모델 기본값)'];
echo "프리셋 {$preset} · 예산 " . ($budget ? $won($budget) . '원(VAT 포함)' : '없음') . " · 모델 " . bq_ai_model() . " · 생각 {$out['effort']}\n범위: {$scope}\n부르는 중… (보통 1~3분)\n";
$t = microtime(true);
try {
  $res = bq_ai_draft([], ['preset' => $preset, 'budget' => (string)$budget, 'scope' => $scope, 'customer' => $customer, 'subject' => $subject], null,
                     function () use ($t) { echo '  … ' . (int)round(microtime(true) - $t) . "초\n"; });
  $doc = bq_clean_doc($res['draft'] + ['cost_public' => 1]);
  $calc = bq_calc($doc);
  $out += ['ok' => true, 'model' => $res['model'], 'key_source' => $res['key_source'], 'seconds' => $res['seconds'], 'usage' => $res['usage'],
           'draft' => $doc, 'calc' => $calc, 'notes' => $res['notes'], 'summary' => $res['summary']];
  echo "\n성공 — {$res['seconds']}초 · 토큰 입력 {$won($res['usage']['input'])} / 출력 {$won($res['usage']['output'])} · 키 " . ($res['key_source'] === 'config' ? '회사 공용' : '개인') . "\n";
  echo '품목 ' . count($doc['items']) . "줄 · 소계 {$won($calc['sub'])} · 할인 {$won($calc['disc'])} · 단수 {$won($calc['rnd'])} → 공급가 {$won($calc['supply'])} + 부가세 {$won($calc['vat'])} = 총계 {$won($calc['total'])}원\n";
  if ($budget > 0) {
    $gap = $calc['total'] - $budget;
    $out['budget_gap'] = $gap;
    echo '예산 대비 ' . ($gap === 0 ? '정확히 맞음' : ($gap > 0 ? '+' : '') . $won($gap) . '원') . "\n";
  }
  $g = '';
  foreach ($doc['items'] as $x) {
    if ($x['group'] !== $g) { $g = $x['group']; echo "  [{$g}]\n"; }
    echo sprintf("    %s · %s%s × %s = %s%s\n", $x['name'], rtrim(rtrim(number_format((float)$x['qty'], 2), '0'), '.'), $x['unit'], $won($x['price']), $won((float)$x['qty'] * (float)$x['price']), $x['note'] !== '' ? "  ({$x['note']})" : '');
  }
  echo "기간: {$doc['schedule']}\n요약: {$res['summary']}\n";
} catch (Throwable $e) {
  $out += ['ok' => false, 'error' => $e->getMessage(), 'seconds' => (int)round(microtime(true) - $t)];
  echo "\n실패 — " . $e->getMessage() . "\n";
}
$file = bq_dir('tmp') . "/ai_test_{$preset}.json";
file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
echo "결과 파일: var/sitequote/tmp/ai_test_{$preset}.json\n";
exit(empty($out['ok']) ? 1 : 0);
