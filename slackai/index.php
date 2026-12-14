<?php
/**
 * 티켓 AI 목록 (slackai 모듈). 로그인 필요.
 *  - 왼쪽: AI 가 다룬 티켓 목록(할 일 · 진행 중 · 완료 · 전체)
 *  - 오른쪽: 티켓 한 건을 분석 → 수정안(diff) → 반영 → 답변 순서로 처리한다
 * 화면은 static/app.js 가 api.php 를 불러 그린다. 기존 업무 화면(slack/)은 건드리지 않는다.
 */
$__bwBase = '../slack/';   // 공통 상단바(slack/header.php)가 포털 루트를 찾는 접두사
$__bwCurrent = 'slackai';
require_once __DIR__ . '/../slack/auth.php';
require_once __DIR__ . '/enabled.php';
require_login();
session_release();
if (!slackai_enabled()) { http_response_code(404); exit('없는 화면입니다'); }
$cfg = require __DIR__ . '/../config.php';
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
$v = fn(string $f) => (int)@filemtime(__DIR__ . '/' . $f);
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Coursemos AI-WorkHub (Beta)</title>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/slackai.svg">
<link rel="stylesheet" href="../slack/styles/header.css">
<link rel="stylesheet" href="../slack/styles/common.css">
<link rel="stylesheet" href="static/app.css?v=<?= $v('static/app.css') ?>">
</head>
<body class="sa-body">
<?php include __DIR__ . '/../slack/header.php'; ?>
<div class="sa">
  <aside class="sa-side">
    <div class="sa-side-head">
      <h1>Coursemos AI-WorkHub <small style="font-size:.6em;font-weight:600;opacity:.65">Beta</small></h1>
      <nav><a href="playbooks.php" title="자주 오는 문의의 정해진 안내·조치·수정 지침">📘 처리 지침</a><a href="coach.php" title="ai-coach 로 처리한 기록과 자동화 후보">🧠 처리 기록</a><a href="stats.php" title="분석 건수·비용·답변 채택률">📊 지표</a><a href="settings.php" title="모델 · 비용 상한">⚙ 설정</a></nav>
    </div>
    <div class="sa-filters" id="filters" role="tablist"></div>
    <input type="search" id="q" class="sa-search" placeholder="제목 · 고객사 · 티켓 ID 검색" autocomplete="off">
    <div class="sa-facets" id="facets"></div>
    <div class="sa-list" id="list"><div class="sa-empty">불러오는 중…</div></div>
  </aside>
  <main class="sa-main" id="main">
    <div class="sa-blank">왼쪽에서 티켓을 고르세요.</div>
  </main>
</div>
<script>
const SA_LIST_URL = <?= json_encode((string)($cfg['list_url'] ?? '')) ?>;
</script>
<script src="static/app.js?v=<?= $v('static/app.js') ?>"></script>
</body>
</html>
