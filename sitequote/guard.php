<?php
/**
 * SiteQuote 가드 — 포털 로그인만 본다(sitehub 와 같다). 화면은 ?need_login=sitequote, API 는 401.
 * 홈페이지 수신(inbound.php)은 로그인 없이 서명으로 확인하므로 이 파일을 거치지 않는다.
 */

require_once __DIR__ . '/../sitehub/guard.php';   // core/auth.php(Asia/Seoul·세션) + sitehub_h · sitehub_config
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib.php';

function bq_require_login(): array {
  $u = current_portal_user();
  if (!$u) {
    header('Location: ../index.php?need_login=sitequote');
    exit;
  }
  return $u;
}

function bq_asset(string $rel): string {
  return $rel . '?v=' . ((int)@filemtime(__DIR__ . '/' . $rel));
}
