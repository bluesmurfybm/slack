<?php
/**
 * 티켓 화면 (slackai 모듈). 로그인 필요. 세 영역으로 나뉜다:
 *  - 왼쪽: 티켓 목록(전체 · 미지정 · 진행 중 · 완료 · AI 확인 필요), 검색, 필터
 *  - 가운데: 티켓 한 건 — 문의 · 댓글 / 분석(· 코드 수정 · 반영) / 처리 기록
 *  - 오른쪽: 티켓 정보 — 내 PC 에서 처리(/ai-coach 명령), 진행 상황, 담당자·요청자 등, 처리한 커밋
 * 화면은 static/app.js 가 api.php 를 불러 그린다. 기존 업무 화면(slack/)은 건드리지 않는다.
 */
$__bwBase = '../slack/';   // 공통 상단바(slack/header.php)가 포털 루트를 찾는 접두사
$__bwCurrent = 'slackai';
require_once __DIR__ . '/../slack/auth.php';
require_once __DIR__ . '/enabled.php';
require_once __DIR__ . '/lib/nav.php';
require_login();
session_release();
if (!slackai_enabled()) { http_response_code(404); exit('없는 화면입니다'); }
$cfg = require __DIR__ . '/../config.php';
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Coursemos AI-WorkHub (Beta)</title>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/slackai.svg">
<?= slackai_head_css('static/app.css') ?>
</head>
<body class="sa-body sa-shell">
<?php include __DIR__ . '/../slack/header.php'; ?>
<?= slackai_nav('tickets') ?>
<div class="sa">
  <aside class="sa-side" aria-label="티켓 목록">
    <div class="sa-side-top">
      <div class="sa-views" id="filters" role="tablist" aria-label="보기"></div>
      <div class="sa-searchrow">
        <label class="sa-search">
          <svg class="sa-ic" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
          <input type="search" id="q" placeholder="제목 · 고객사 · 담당자 · 티켓 ID" aria-label="티켓 검색" autocomplete="off">
        </label>
        <button type="button" class="sa-fbtn" id="f-toggle" aria-expanded="false" aria-controls="facets" title="보드 · 진행상태 · 담당자 · 우선순위 · 담당팀 · 종류로 좁힙니다">
          <svg class="sa-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M7 12h10M10 18h4"/></svg>필터<b hidden></b>
        </button>
      </div>
      <div class="sa-facets" id="facets" hidden></div>
    </div>
    <div class="sa-list" id="list"><div class="sa-empty">불러오는 중…</div></div>
  </aside>
  <main class="sa-main" id="main">
    <div class="sa-blank">왼쪽 목록에서 티켓을 고르세요.</div>
  </main>
</div>
<script>
const SA_LIST_URL = <?= json_encode((string)($cfg['list_url'] ?? '')) ?>;
</script>
<script src="static/diff.js?v=<?= (int)@filemtime(__DIR__ . '/static/diff.js') ?>"></script>
<script src="static/app.js?v=<?= (int)@filemtime(__DIR__ . '/static/app.js') ?>"></script>
</body>
</html>
