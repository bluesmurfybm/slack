<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../core/worksystems.php';

$page = pwc_page_begin();
$me = $page['identity'];
$bootJson = json_encode([
    'me' => ['email' => $me['email'], 'name' => $me['name']],
    'ops_id_from' => PWC_OPS_ID_FROM,
    'ops_id_to' => PWC_OPS_ID_TO,
    'interval_max' => PWC_INTERVAL_MAX,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
?>
<!DOCTYPE html>
<html lang="ko">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Coursemos PwdCycle</title>
  <link rel="icon" type="image/svg+xml" href="../styles/favicons/csmspwcycle.svg">
  <?php require_once __DIR__ . '/../core/pwa.php'; echo pwa_head_tags('../'); ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet"
    href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">
  <link rel="stylesheet" href="../styles/topbar.css?v=<?= (int)@filemtime(__DIR__ . '/../styles/topbar.css') ?>">
  <link rel="stylesheet" href="<?= pwc_asset('styles/style.css') ?>">
</head>

<body>
  <div class="topbar">
    <div class="topbar-in">
      <a class="logo" href="<?= pwc_h($page['portal']) ?>/" style="text-decoration:none"><b>blue</b><span
          class="dash">-</span>iWorks</a>
      <div class="top-right">
        <?= portal_user_menu('../', 'csmspwcycle') ?>
      </div>
    </div>
  </div>

  <header class="site">
    <div class="site-inner">
      <div class="brand">
        <span class="eyebrow">관리자 비밀번호 정기 변경 · Password Cycle</span>
        <h1>Coursemos PwdCycle</h1>
      </div>
      <div class="site-act">
        <span class="state-pill" id="workerPill" title=""></span>
        <span class="state-pill" id="autoPill" title="설정에서 바꿉니다"></span>
        <button class="btn-ghost" onclick="openSettings()">⚙ 설정</button>
        <button class="btn-new" onclick="openRunForm()">▶ 지금 실행</button>
      </div>
    </div>
  </header>

  <div class="wrap">
    <div class="tabs" id="tabs"></div>

    <div class="empty-all" id="emptyAll">
      <div class="big">아직 실행한 회차가 없어요</div>
      <div>오른쪽 위 <b>지금 실행</b>에서 <b>사전 점검</b>부터 돌려 보세요. 사전 점검은 아무것도 바꾸지 않습니다.</div>
    </div>

    <div id="sheetArea">
      <div class="sheet-info">
        <div class="sheet-desc" id="runDesc"></div>
        <div class="run-act" id="runAct"></div>
      </div>

      <div class="progress">
        <div class="bar"><i id="progressBar"></i></div>
        <span class="progress-text" id="progressText"></span>
      </div>

      <div class="toolbar">
        <div class="search">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <circle cx="11" cy="11" r="7" />
            <path d="M21 21l-4.3-4.3" />
          </svg>
          <input id="q" type="text" placeholder="대학 이름·사유 검색" oninput="renderGrid()" autocomplete="off">
        </div>
        <div class="chips" id="statusFilter"></div>
        <div class="toolbar-right">
          <label class="hide-ex" title="이 회차의 대상이 아니었던 대학(회차 뒤에 추가된 대학 등)을 표에서 감춥니다">
            <input type="checkbox" id="hideNone" onchange="setHideNone(this.checked)"> 대상 없음 제외</label>
        </div>
      </div>

      <div class="grid-wrap">
        <table class="grid">
          <thead>
            <tr>
              <th class="c-no"></th>
              <th class="c-name">대학</th>
              <th class="c-ver">버전</th>
              <th class="c-st">테스트</th>
              <th class="c-st">운영</th>
              <th class="c-id">운영 아이디</th>
              <th class="c-reason">사유</th>
              <th class="c-at">처리 시각</th>
            </tr>
          </thead>
          <tbody id="gridBody"></tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- 설정: 자동 변경·주기 + 변경 제외 대학 -->
  <div class="overlay" id="settingsOverlay" onclick="if(event.target===this)closeSettings()">
    <div class="sheet wide">
      <div class="sheet-head">
        <h2>설정</h2>
        <button class="x" onclick="closeSettings()" aria-label="닫기">×</button>
      </div>
      <div class="sheet-body">
        <div class="field">
          <label>자동 변경</label>
          <label class="switch-row">
            <input type="checkbox" id="s-enabled" onchange="onEnabledToggle()">
            <span>주기가 되면 사용 중인 대학 전부의 관리자 비밀번호를 자동으로 바꿉니다</span>
          </label>
        </div>
        <div class="field-row">
          <div class="field">
            <label for="s-interval">주기 (개월)</label>
            <input id="s-interval" type="number" min="1" max="<?= PWC_INTERVAL_MAX ?>" step="1" onchange="onIntervalChange()">
          </div>
          <div class="field">
            <label for="s-next">다음 실행일 <span class="hint">자동이 켜져 있을 때</span></label>
            <input id="s-next" type="date">
          </div>
        </div>
        <div class="worker-note" id="s-worker"></div>
        <div class="field grow">
          <label>변경 제외 대학 <span class="hint">체크한 대학은 자동·수동 모두 바꾸지 않습니다</span></label>
          <div class="picker" id="excludePicker"></div>
        </div>
      </div>
      <div class="sheet-foot">
        <span class="vb-count" id="s-count"></span>
        <button class="btn-ghost" onclick="closeSettings()">취소</button>
        <button class="btn-submit" id="s-save" onclick="saveSettings()">저장</button>
      </div>
    </div>
  </div>

  <!-- 지금 실행 -->
  <div class="overlay" id="runOverlay" onclick="if(event.target===this)closeRunForm()">
    <div class="sheet wide">
      <div class="sheet-head">
        <h2>지금 실행</h2>
        <button class="x" onclick="closeRunForm()" aria-label="닫기">×</button>
      </div>
      <div class="sheet-body">
        <div class="field">
          <label>종류</label>
          <div class="seg" id="r-kind">
            <label><input type="radio" name="r-kind" value="check" checked onchange="updateRunForm()"><span>사전 점검 <em>아무것도 바꾸지 않음</em></span></label>
            <label><input type="radio" name="r-kind" value="manual" onchange="updateRunForm()"><span>실제 변경</span></label>
          </div>
        </div>
        <div class="field">
          <label>대상 환경</label>
          <div class="seg" id="r-env">
            <label><input type="radio" name="r-env" value="dev" checked onchange="updateRunForm()"><span>테스트만</span></label>
            <label><input type="radio" name="r-env" value="ops" onchange="updateRunForm()"><span>운영만</span></label>
            <label><input type="radio" name="r-env" value="both" onchange="updateRunForm()"><span>테스트 + 운영</span></label>
          </div>
        </div>
        <div class="field grow">
          <label>대상 대학</label>
          <div class="seg" id="r-scope">
            <label><input type="radio" name="r-scope" value="pick" checked onchange="updateRunForm()"><span>고른 대학만</span></label>
            <label><input type="radio" name="r-scope" value="all" onchange="updateRunForm()"><span>사용 중인 대학 전부</span></label>
          </div>
          <div class="picker" id="runPicker"></div>
        </div>
        <div class="run-warn" id="r-warn"></div>
      </div>
      <div class="sheet-foot">
        <span class="vb-count" id="r-count"></span>
        <button class="btn-ghost" onclick="closeRunForm()">취소</button>
        <button class="btn-submit" id="r-submit" onclick="submitRunForm()">실행</button>
      </div>
    </div>
  </div>

  <div class="overlay" id="confirmOverlay" onclick="if(event.target===this)closeConfirm()">
    <div class="cdialog">
      <h3 id="confirmTitle"></h3>
      <p id="confirmText"></p>
      <div class="row-btn">
        <button class="btn-ghost" onclick="closeConfirm()">취소</button>
        <button class="btn-submit" id="confirmOk">확인</button>
      </div>
    </div>
  </div>

  <div class="toast" id="toast"></div>

  <script>const PWC_BOOT = <?= $bootJson ?>;</script>
  <?php foreach (['core', 'grid', 'dialogs', 'main'] as $script): ?>
  <script src="<?= pwc_asset("static/{$script}.js") ?>"></script>
  <?php endforeach; ?>
</body>

</html>
