<?php
/**
 * SiteBlog 가드 — 포털 로그인만 본다(sitehub 와 같다). 화면은 ?need_login=siteblog, API 는 401.
 * 초안은 로그인한 누구나 만들고, 홈페이지에 등록 · 출력하는 일은 지정 계정만 한다(sb_can_publish) — 회사 대표 홈페이지가 바뀌기 때문.
 */

require_once __DIR__ . '/../sitehub/guard.php';   // core/auth.php(Asia/Seoul·세션) + sitehub_h · sitehub_can_manage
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

/** SiteHub 관리 계정 말고도 등록 · 출력을 할 수 있는 계정 */
const SB_DEFAULT_PUBLISHERS = ['jun0@bluesoft.co.kr'];

/** config.local.php 의 'siteblog_publisher_emails' 목록, 없으면 SiteHub 관리 계정 + SB_DEFAULT_PUBLISHERS */
function sb_can_publish(?array $u): bool {
  if ($u === null || empty($u['email'])) return false;
  $list = sb_local('siteblog_publisher_emails');
  if (is_array($list) && $list) {
    return in_array(strtolower((string)$u['email']), array_map(fn($e) => strtolower(trim((string)$e)), $list), true);
  }
  return sitehub_can_manage($u) || in_array(strtolower((string)$u['email']), SB_DEFAULT_PUBLISHERS, true);
}
