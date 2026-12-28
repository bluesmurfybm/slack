<?php
/**
 * SiteBlog 가드 — 포털 로그인만 본다(sitehub 와 같다). 화면은 ?need_login=siteblog, API 는 401.
 * 쓰기 · 홈페이지 등록 · 수정은 로그인한 누구나 하고, 출력(공개) 켜기 · 끄기는 지정 계정만 한다(sb_can_print) — 등록은 늘 출력안함이다.
 */

require_once __DIR__ . '/../sitehub/guard.php';   // core/auth.php(Asia/Seoul·세션) + sitehub_h
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lib.php';

function sb_require_login(): array {
  $u = current_portal_user();
  if (!$u) {
    header('Location: ../index.php?need_login=siteblog');
    exit;
  }
  return $u;
}

function sb_asset(string $rel): string {
  return $rel . '?v=' . ((int)@filemtime(__DIR__ . '/' . $rel));
}

/** SiteBlog 관리자 — 홈페이지 출력을 켜고 끌 수 있는 계정. SiteHub 관리 계정과는 따로다 */
const SB_ADMINS = [
  'kimhy@bluesoft.co.kr',     // 김호영
  'jun0@bluesoft.co.kr',      // 이준영
  'jian@bluesoft.co.kr',      // 김지안
  'lenda83@bluesoft.co.kr',   // 진소현
  'pink@bluesoft.co.kr',      // 김태주
];

/** config.local.php 의 'siteblog_publisher_emails' 목록, 없으면 SB_ADMINS */
function sb_can_print(?array $u): bool {
  if ($u === null || empty($u['email'])) return false;
  $list = sb_local('siteblog_publisher_emails');
  $list = is_array($list) && $list ? array_map(fn($e) => strtolower(trim((string)$e)), $list) : SB_ADMINS;
  return in_array(strtolower((string)$u['email']), $list, true);
}
