<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../core/worksystems.php';

$me = bpulse_identity();
if (!$me) {
    header('Location: ../index.php');
    exit;
}
bpulse_migrate(portal_db());
if (!bpulse_can_enter(portal_db(), $me)) {
    http_response_code(404);
    exit('Not Found');
}
header('Cache-Control: no-store');
// 잠겨 있으면 여기서 끝난다. 평가 화면의 틀도 내려보내지 않는다
$locked = $me['owner'] && !bpulse_unlocked(bpulse_ctx($me));
$enrolled = $locked && bpulse_passkeys(portal_db(), $me['id']) !== [];
$bootJson = json_encode(['owner' => $me['owner'], 'idle' => BPULSE_LOCK_IDLE, 'areas' => BPULSE_AREAS, 'grades' => BPULSE_GRADES,
    'kinds' => BPULSE_BUILD_KINDS, 'levels' => BPULSE_BUILD_LEVELS, 'bonusMethods' => BPULSE_BONUS_METHODS],
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
?>
<!DOCTYPE html>
<html lang="ko">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex">
  <title>BluePulse</title>
  <?php require_once __DIR__ . '/../core/pwa.php'; echo pwa_head_tags('../'); ?>
  <link rel="stylesheet"
    href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">
  <link rel="stylesheet" href="../styles/topbar.css?v=<?= (int)@filemtime(__DIR__ . '/../styles/topbar.css') ?>">
  <link rel="stylesheet" href="<?= bpulse_asset('styles/style.css') ?>">
</head>

<body>
  <div class="topbar">
    <div class="topbar-in">
      <a class="logo" href="../" style="text-decoration:none"><b>blue</b><span class="dash">-</span>iWorks</a>
      <div class="top-right"><?= portal_user_menu('../', 'bluepulse') ?></div>
    </div>
  </div>

  <main class="wrap">
    <div class="head title">
      <h1>BluePulse</h1>
      <?php if ($me['owner'] && !$locked): ?>
      <a href="#settings" id="openSettings" class="gear"><span aria-hidden="true">⚙</span> 설정</a>
      <?php endif; ?>
    </div>
    <?php if ($locked): ?>
    <section class="card lockbox">
      <?php if ($enrolled): ?>
      <h2>🔒 잠겨 있습니다</h2>
      <p>등록한 기기의 지문·얼굴·PIN으로 본인 확인을 하면 열립니다.</p>
      <button type="button" id="unlock">본인 확인하고 열기</button>
      <div class="newdevice">
        <h3>이 기기를 아직 등록하지 않았다면</h3>
        <p class="hint">등록된 기기에서 ⚙ 설정 → 기기 추가를 눌러 등록 코드를 받은 뒤 여기에 넣어 주세요. 위 버튼을 눌러 QR 코드가 떴다면 취소하면 됩니다.</p>
        <form id="codeForm" class="row">
          <label>등록 코드 <input name="code" inputmode="numeric" autocomplete="off" maxlength="12" placeholder="숫자 8자리" required></label>
          <button type="submit" class="plain">코드 확인</button>
        </form>
        <form id="enrollForm" class="row" hidden>
          <label>기기 이름 <input name="label" maxlength="40" placeholder="예: 휴대폰" required></label>
          <button type="submit">이 기기 등록</button>
        </form>
      </div>
      <?php else: ?>
      <h2>🔒 이 기기를 등록해 주세요</h2>
      <p>한 번 등록하면 다음부터는 지문·얼굴·PIN으로 엽니다. 본인 확인을 위해 iWorks 비밀번호를 먼저 입력해 주세요.</p>
      <form id="passwordForm" class="row">
        <label>iWorks 비밀번호 <input name="password" type="password" autocomplete="current-password" required></label>
        <button type="submit">확인</button>
      </form>
      <form id="enrollForm" class="row" hidden>
        <label>기기 이름 <input name="label" maxlength="40" placeholder="예: 사무실 PC" required></label>
        <button type="submit">이 기기 등록</button>
      </form>
      <?php endif; ?>
    </section>
    <?php elseif ($me['owner']): ?>
    <p class="lock">🔒 이 화면은 대표님만 볼 수 있습니다. 공유하지 않은 결과는 누구에게도 보이지 않습니다.</p>

    <div id="evalView">
    <section class="card">
      <div class="head"><h2>평가</h2><button type="button" id="newPeriod">+ 새 평가</button></div>
      <div id="periods" class="chips"></div>
    </section>

    <div id="evalBody" hidden>
    <div class="head evalhead">
      <div><h2 id="evalTitle"></h2><p id="evalInfo" class="hint"></p></div>
      <button type="button" id="editPeriod" class="plain">정보 수정</button>
    </div>
    <nav class="tabs" aria-label="평가 안의 화면">
      <a href="#result">결과</a>
      <a href="#setup">지표 설정</a>
      <a href="#review">리더 평가</a>
      <a href="#bonus">성과급</a>
      <a href="#access">권한 설정</a>
    </nav>

    <div class="panel" data-panel="result" hidden>
      <div>
        <section class="card">
          <div class="head"><h2>결과</h2>
            <label><input type="checkbox" id="byScore"> 점수 높은 순</label></div>
          <table id="results"></table>
          <p class="hint">이름을 누르면 근거를 볼 수 있습니다. '해당 없음'은 0점이 아니라 계산에서 뺀 지표입니다.</p>
          <div id="person" hidden></div>
        </section>
        <details id="candBox" class="card">
          <summary>AI 개발 실적 후보 <small>저장소 기록에서 찾아 골라 등록하기</small></summary>
          <p class="hint">사내 플러그인과 iWorks 저장소의 기록에서 스킬·에이전트·모듈을 모은 목록입니다. 골라서 등록하기 전에는 점수가 바뀌지 않습니다.
            처음 올린 사람을 만든 사람으로 보여 주므로 실제와 다를 수 있고, 개인 PC에만 있는 것과 아티팩트는 나오지 않습니다.</p>
          <div class="row"><label>후보 파일 불러오기 <input type="file" id="candFile" accept=".json,application/json"></label></div>
          <p id="candCount" class="hint"></p>
          <div id="candBody" hidden>
            <details id="gitMapBox"><summary>저장소 계정과 구성원 연결</summary>
              <p class="hint">이름이나 메일이 같은 사람은 미리 골라 두었습니다. 확인하고 저장해 주세요.</p>
              <div id="gitMap" class="map"></div>
              <button type="button" id="saveGitMap" class="plain">연결 저장</button></details>
            <div class="row">
              <label class="grow">찾기 <input id="candFind" placeholder="예: bcve"></label>
              <button type="button" id="candPickAll" class="plain">보이는 것 모두 고르기 / 풀기</button>
              <label>보기 <select id="candView"><option value="todo">등록할 후보</option><option value="used">등록한 것</option><option value="hidden">제외한 것</option></select></label>
            </div>
            <div class="candscroll"><table id="candList"></table></div>
            <form id="candForm" hidden>
              <h3 id="candPicked"></h3>
              <div id="bundleBox">
                <label><input type="radio" name="bundle" value="1" checked> 한 건으로 묶어 등록 <small>비슷한 것을 여러 개 만들었을 때 권합니다.</small></label>
                <label><input type="radio" name="bundle" value="0"> 하나씩 따로 등록 <small>연결해 둔 구성원에게 각각 등록합니다.</small></label>
              </div>
              <div class="row">
                <div id="bundleFields" class="row">
                  <label>누구의 실적 <select name="user_id"></select></label>
                  <label class="grow">실적 이름 <input name="title" maxlength="150" placeholder="예: 보안 취약점 점검 스킬 묶음"></label>
                </div>
                <label id="levelBox">활용 수준 <select name="level"><option value="">고르기</option><?php foreach (BPULSE_BUILD_LEVELS as $n => $text): ?><option value="<?= $n ?>"><?= $n ?>점 · <?= $text ?></option><?php endforeach; ?></select></label>
                <button type="submit" id="candGo">실적으로 등록</button>
                <button type="button" id="candHide" class="plain">후보에서 제외</button>
                <button type="button" id="candUndo" class="danger-line">등록 취소</button>
              </div>
              <p id="candMixed" class="warn" hidden></p>
              <p id="candEffect" class="hint"></p>
            </form>
          </div>
        </details>
      </div>
    </div>

    <div class="panel" data-panel="review" hidden>
      <div>
        <section class="card">
          <div class="head"><h2>리더 평가</h2><button type="button" id="refreshReview" class="plain">새로 불러오기</button></div>
          <p id="reviewState" class="hint top"></p>
          <p id="reviewProgress"></p>
          <div class="row">
            <button type="button" id="reviewOpen" hidden></button>
            <button type="button" id="copyReview" class="plain" hidden>평가 주소 복사</button>
            <button type="button" id="clearReview" class="plain" hidden>받은 답변 모두 지우기</button>
          </div>
          <div id="reviewResults"></div>
          <form id="reviewForm">
            <fieldset><legend>평가위원 (책임급 이상)</legend><div id="reviewJudges" class="people"></div></fieldset>
            <fieldset><legend>평가받을 사람 (선임 이하)</legend><div id="reviewTargets" class="people"></div></fieldset>
            <fieldset><legend>척도와 마감일</legend>
              <label><input type="radio" name="scale" value="5"> 5점</label>
              <label><input type="radio" name="scale" value="10"> 10점</label>
              <label>마감일 <input type="date" name="due_on" required></label></fieldset>
            <fieldset><legend>문항</legend>
              <p id="reviewLocked" class="warn" hidden>답변이 들어와 문항과 척도는 바꿀 수 없습니다.</p>
              <div id="reviewItems"></div>
              <button type="button" id="addArea" class="plain">분류 추가</button></fieldset>
            <button type="submit">리더 평가 설정 저장</button>
          </form>
          <p class="hint">평가 화면은 여기서 고른 평가위원에게만 열리고, 홈에 카드가 생기거나 알림이 가지 않습니다. 평가위원은 자기 답변만 봅니다.
            결과를 공유하면 분류별 평균만 나가며, 위원 이름과 의견은 나가지 않습니다. 위원이 적으면 누구의 점수인지 짐작할 수 있습니다.</p>
        </section>
      </div>
    </div>

    <div class="panel" data-panel="setup" hidden>
      <div>
        <section class="card">
          <h2>지표 설정</h2>
          <p class="hint top">고치면 아래에 바뀔 점수가 나옵니다. '설정 저장'을 누르기 전에는 바뀌지 않으며, 이 평가에만 적용됩니다.</p>
          <table class="settings">
            <thead><tr><th>영역</th><th>사용</th><th>비중</th><th>실제 반영</th><th>분기 기준량</th></tr></thead>
            <tbody id="indicators"></tbody>
          </table>
          <p id="areaSum" class="sum"></p>
          <p id="indNote" role="status"></p>
          <div class="row">
            <button type="button" id="saveInd" disabled>설정 저장</button>
            <button type="button" id="resetInd" class="plain" hidden>되돌리기</button>
          </div>
          <table id="preview"></table>
          <p class="hint">기준량은 한 분기에 이만큼이면 100점이 되는 양입니다. 꺼진 지표의 몫은 같은 영역이 나눠 갖고,
            영역이 모두 꺼지면 AX를 뺀 다른 영역이 나눠 갖습니다. AX 지표는 하나 이상 켜 두어야 합니다.<br>
            'AI 개발 실적'의 건수는 평가 기간 전체에서 활용 수준이 높은 것부터 셉니다. 비워 두면 모두 더합니다.
            너무 적게 두면 모두 3점이어도 기준량에 못 미쳐 만점이 나오지 않습니다(1년이면 기준량 4 × 4분기 = 16점, 6건이면 최고 18점).</p>
        </section>
      </div>
    </div>

    <div class="panel" data-panel="bonus" hidden>
      <p id="bonusDone" class="note" hidden></p>
      <form id="bonusForm" autocomplete="off">
        <fieldset id="bonusFields" class="bare">
          <section class="card">
            <h2>지급 규모</h2>
            <label class="total">총액 <input name="total" class="won" inputmode="numeric" placeholder="예: 18,000,000"> 원</label>
            <p><label><input type="checkbox" name="byDept"> 부서별로 금액을 나눕니다</label></p>
            <div id="deptBox" hidden>
              <table id="bonusDeptTable"><tbody id="bonusDepts"></tbody></table>
              <p id="deptSum" class="hint"></p>
              <button type="button" id="splitDepts" class="plain">인원수대로 나누기</button>
              <p class="hint">부서 안에서만 나누므로, 점수가 같아도 부서에 따라 금액이 다를 수 있습니다.</p>
            </div>
          </section>
          <section class="card">
            <h2>산정 방식</h2>
            <div class="ways">
              <label><input type="radio" name="method" value="mix"> <b>기본 + 성과</b><small>일부는 똑같이, 나머지는 점수에 비례해 나눕니다. 기록에 남지 않는 일이 많을 때 권합니다.</small></label>
              <label><input type="radio" name="method" value="score"> <b>개별 비례</b><small>모두 점수에 비례해 나눕니다. 점수 차이가 금액에 그대로 옮겨집니다.</small></label>
              <label><input type="radio" name="method" value="group"> <b>A~D 그룹</b><small>최고점을 100%, 최저점을 0%로 환산해 그룹을 나누고 그룹마다 배수를 줍니다. 경계에서는 작은 차이로도 금액이 크게 달라집니다.</small></label>
            </div>
            <div id="mixBox"><label>똑같이 나눌 몫 <input type="number" name="base" min="0" max="100" step="1"> %</label></div>
            <div id="groupBox" hidden>
              <div class="note plainnote"><b>아래 %는 평가 점수가 아니라 환산 %입니다.</b>
                <p>평가 대상 가운데 최고점을 100%, 최저점을 0%로 놓고, 각자의 점수가 그 사이 어디쯤인지 나타냅니다. 판단 보류인 분은 빼고 계산합니다.</p>
                <p>예: 최고 50점, 최저 10점이면 30점은 한가운데라 50%입니다. 계산식은 (내 점수 − 최저점) ÷ (최고점 − 최저점)입니다.</p>
                <p id="groupRange"></p></div>
              <table id="bonusGroups"><thead><tr><th>그룹</th><th>환산 %</th><th>배수</th><th>인원</th></tr></thead><tbody></tbody></table></div>
            <details><summary>단위와 상한·하한</summary>
              <div class="row">
                <label>금액 단위 <select name="unit"><option value="1000">1,000원</option><option value="10000">1만 원</option><option value="100000">10만 원</option></select></label>
                <label>1인 하한 (선택) <input name="min" class="won" inputmode="numeric"></label>
                <label>1인 상한 (선택) <input name="max" class="won" inputmode="numeric"></label>
              </div>
              <p class="hint">단위 아래는 버리고, 버린 돈은 '남는 금액'에 모입니다. 상한·하한은 직접 넣은 금액에는 적용하지 않습니다.</p></details>
          </section>
          <section class="card">
            <h2>성과급 안</h2>
            <p class="hint top">'산정안'을 참고해 '직접 입력'에 금액을 넣으면 그 금액으로 정해집니다. 비워 두면 자동으로 계산합니다. 모두 세전 금액입니다.</p>
            <div class="scroll"><table id="bonusPeople"></table></div>
            <p><label><input type="checkbox" name="spread"> 직접 넣은 금액을 뺀 나머지를 다른 분들에게 다시 나눕니다</label></p>
            <p class="hint">개인별 배수는 직급처럼 사람마다 기준을 달리할 때 씁니다(기본 1). 일한 기간은 중간 입사와 휴직을 뺀 비율입니다.
              육아휴직이나 출산휴가를 이유로 금액을 줄이는 것은 법적으로 문제가 될 수 있으니 확정 전에 노무사에게 확인해 주세요.</p>
          </section>
        </fieldset>
        <section class="card">
          <p id="bonusSum" class="sum"></p>
          <div id="bonusStop" class="warn"></div>
          <details><summary>세 방식 비교</summary><p class="hint">직접 넣은 금액을 빼고, 같은 총액과 조건으로 계산한 산정안입니다.</p><div class="scroll"><table id="bonusCompare"></table></div></details>
          <p id="bonusNote" role="status"></p>
          <div class="row">
            <button type="submit" id="saveBonus" class="plain" disabled>안 저장</button>
            <button type="button" id="resetBonus" class="plain" hidden>되돌리기</button>
            <button type="button" id="confirmBonus" disabled>금액 확정</button>
            <button type="button" id="reopenBonus" class="plain" hidden>확정 취소</button>
            <button type="button" id="exportBonus" class="plain" disabled>엑셀용 파일 받기</button>
          </div>
          <p class="hint">확정하기 전에는 '안'입니다. 성과급 금액은 결과를 공유해도 나가지 않습니다.</p>
        </section>
      </form>
    </div>

    <div class="panel" data-panel="access" hidden>
      <div>
        <section class="card">
          <div class="head"><h2>결과 공유</h2><button type="button" id="copyLink" class="plain">공유 주소 복사</button></div>
          <p id="shareNone" class="hint top">이 평가의 결과는 아직 아무에게도 공유하지 않았습니다.</p>
          <table id="shareList"></table>
          <form id="shareForm">
            <fieldset><legend>누구의 결과를</legend>
              <div id="shareSubjects" class="people"></div>
              <button type="button" id="shareAll" class="link">모두 고르기 / 풀기</button></fieldset>
            <fieldset><legend>누구에게</legend>
              <label><input type="radio" name="audience" value="none" checked> 비공개</label>
              <label><input type="radio" name="audience" value="self"> 본인에게만</label>
              <label><input type="radio" name="audience" value="users"> 지정한 사람에게</label>
              <label><input type="radio" name="audience" value="all"> 전체 공개</label>
              <p id="privateNote" class="hint">대표님만 봅니다. 이미 공유한 사람을 골라 저장하면 그 공유를 모두 거둡니다.</p>
              <div id="viewerBox" hidden><p class="hint">볼 사람</p><div id="shareViewers" class="people"></div></div></fieldset>
            <fieldset id="depthBox" hidden><legend>어디까지</legend>
              <label><input type="radio" name="depth" value="total" checked> 종합 점수만</label>
              <label><input type="radio" name="depth" value="indicators"> 지표 점수까지</label>
              <label><input type="radio" name="depth" value="evidence"> 근거까지</label>
              <div id="reasonBox" hidden><p class="hint">근거에는 티켓·과제·발표의 제목이 그대로 보입니다.</p>
                <label><input type="checkbox" name="show_reason"> 대표 인정 사유도 보이기</label></div></fieldset>
            <button type="submit" id="shareNext">비공개로 저장</button>
          </form>
          <div id="sharePreview" hidden>
            <h3>받는 사람에게 이렇게 보입니다</h3>
            <p id="shareWho" class="warn"></p>
            <div id="shareRows"></div>
            <button type="button" id="shareGo">이대로 공유하기</button>
          </div>
          <p class="hint">공유한 순간의 결과가 그대로 고정됩니다. 나중에 설정을 바꿔도 공유한 내용은 바뀌지 않으니, 고치려면 다시 공유해 주세요.
            받는 사람의 홈에는 카드가 생기지 않고 알림도 가지 않습니다. 공유 주소로 들어와야 볼 수 있습니다.</p>
        </section>
      </div>
    </div>
    </div>
    </div>

    <div class="panel" data-panel="settings" hidden>
      <p><a href="#result">← 평가로 돌아가기</a></p>
      <section class="card">
        <div class="head"><h2>잠금과 기기</h2><button type="button" id="lockNow" class="plain">지금 잠그기</button></div>
        <p class="hint top"><?= BPULSE_LOCK_IDLE / 60 ?>분 동안 쓰지 않으면 저절로 잠깁니다.</p>
        <p id="deviceWarn" class="warn" hidden>등록된 기기가 한 대뿐입니다. 잃어버리면 서버에서 초기화해야 하니 휴대폰도 등록해 주세요.</p>
        <table><thead><tr><th>기기</th><th>마지막 사용</th><th></th></tr></thead><tbody id="devices"></tbody></table>
        <div class="row">
          <button type="button" id="addDevice">기기 추가</button>
        </div>
        <div id="addBox" hidden>
          <button type="button" id="getCode">등록 코드 받기</button>
          <details class="howto"><summary>코드 대신 QR이나 보안 키로 등록하기</summary>
            <p class="hint">QR은 이 기기와 휴대폰에 모두 블루투스가 있어야 합니다. 이름을 적고 누른 뒤, 저장할 곳으로 휴대폰이나 보안 키를 골라 주세요.</p>
            <form id="addForm" class="row">
              <label>새 기기 이름 <input name="label" maxlength="40" placeholder="예: 휴대폰" required></label>
              <button type="submit">새 기기 등록</button>
            </form>
          </details>
        </div>
        <div id="codeBox" class="note" hidden>
          <p id="codeText" class="code"></p>
          <p id="codeState"></p>
          <button type="button" id="codeCancel" class="plain">코드 버리기</button>
        </div>
        <details class="howto"><summary>휴대폰이나 노트북을 등록하는 방법</summary>
          <ol>
            <li>이 화면에서 <b>기기 추가</b>를 눌러 본인 확인을 하고 <b>등록 코드 받기</b>를 누릅니다.</li>
            <li><b>등록할 휴대폰이나 노트북에서</b> iWorks에 로그인해 BluePulse를 열고, 잠금 화면에 코드를 넣습니다.</li>
            <li>기기 이름을 적고 <b>이 기기 등록</b>을 누른 뒤, 그 기기의 지문·얼굴·PIN으로 확인합니다.</li>
          </ol>
          <p class="hint">코드는 <?= BPULSE_CODE_TTL / 60 ?>분 동안 한 번만 쓸 수 있습니다. 누구에게도 알려 주지 마세요. 기기에 화면 잠금(지문·얼굴·PIN)이 설정되어 있어야 합니다.</p>
        </details>
        <details><summary>최근 기록</summary><table id="lockLog"></table></details>
      </section>
      <section class="card">
        <h2>구성원 입사일</h2>
        <p class="hint top">평가 기간 중간에 입사한 분만 적으면 됩니다. 기준량을 입사한 날부터의 일수에 맞춰 줄이며, 모든 평가에 함께 쓰입니다.
          입사 후 <?= BPULSE_WORKED_MIN ?>일이 안 되는 분은 판단을 보류합니다. 리더 평가 점수에는 영향이 없습니다.</p>
        <div id="joined" class="map"></div>
        <button type="button" id="saveJoined">입사일 저장</button>
      </section>
      <section class="card">
        <h2>휴직 기간</h2>
        <p class="hint top">쉰 날만큼 기준량을 줄이며, 모든 평가에 함께 쓰입니다. 아직 휴직 중이면 종료일을 비워 두세요.
          평가 기간 안에서 일한 날이 <?= BPULSE_WORKED_MIN ?>일이 안 되면 판단을 보류합니다. 휴직 사유는 적지 않습니다.</p>
        <table id="leaves"></table>
        <form id="leaveForm" class="row">
          <label>이름 <select name="user_id" required></select></label>
          <label>시작일 <input name="start_on" type="date" required></label>
          <label>종료일 <input name="end_on" type="date"></label>
          <button type="submit">휴직 추가</button>
        </form>
      </section>
      <section class="card">
        <h2>구성원 부서</h2>
        <p class="hint top">성과급을 부서별로 나눌 때만 씁니다. 같은 부서는 이름을 똑같이 적어 주세요. 점수에는 영향이 없습니다.</p>
        <div id="depts" class="map"></div>
        <datalist id="deptNames"></datalist>
        <button type="button" id="saveDepts">부서 저장</button>
      </section>
      <section class="card">
        <h2>같은 사람 계정 연결</h2>
        <p class="hint top">메일을 새로 등록해 포털 계정이 둘이 된 분을 한 사람으로 합칩니다. 두 계정의 기록을 함께 세고, 합친 계정은 대상자 목록에서 빠집니다.
          합친 계정으로 로그인해도 그분에게 공유한 결과와 리더 평가가 보이므로, 같은 분인지 꼭 확인해 주세요. 원래 기록은 바뀌지 않아 언제든 끊을 수 있습니다.</p>
        <p id="aliasTwins" class="warn"></p>
        <div class="scroll"><table id="aliases"></table></div>
        <form id="aliasForm" class="row">
          <label>평가에 쓸 계정 <select name="user_id" required></select></label>
          <label>합칠 계정 <select name="alias_id" required></select></label>
          <button type="submit">연결</button>
        </form>
      </section>
      <section class="card">
        <h2>WorkHub 담당자 연결</h2>
        <p class="hint top">유지보수 실적은 여기서 저장한 연결로만 세며, 모든 평가에 함께 쓰입니다. 이름이 같은 사람은 미리 골라 두었으니 확인하고 저장해 주세요.</p>
        <div id="slackMap" class="map"></div>
        <button type="button" id="saveSlack">연결 저장</button>
      </section>
    </div>

    <dialog id="drawer" class="drawer" aria-labelledby="drawerTitle">
      <form id="periodForm">
        <div class="drawer-head"><h2 id="drawerTitle"></h2><button type="button" id="closeDrawer" class="link" aria-label="닫기">✕</button></div>
        <div class="drawer-body">
          <label class="wide">평가 이름 <input name="title" maxlength="100" placeholder="예: 2026년 4분기" required></label>
          <div class="row">
            <label>시작일 <input name="start_date" type="date" required></label>
            <label>종료일 <input name="end_date" type="date" required></label>
          </div>
          <h3>평가 대상 <small id="memberCount"></small></h3>
          <div id="members" class="people"></div>
        </div>
        <div class="drawer-foot">
          <p id="drawerMsg" role="status"></p>
          <button type="button" id="askDelete" class="danger-line">평가 지우기</button>
          <button type="button" id="cancelDrawer" class="plain">취소</button>
          <button type="submit" id="savePeriod"></button>
        </div>
      </form>
    </dialog>

    <dialog id="deleteDialog" class="confirm" role="alertdialog" aria-labelledby="deleteTitle" aria-describedby="deleteWhat">
      <h2 id="deleteTitle">이 평가를 지울까요?</h2>
      <div id="deleteWhat"></div>
      <div class="confirm-foot">
        <button type="button" id="cancelDelete" class="plain">그만두기</button>
        <button type="button" id="doDelete" class="danger">영구히 지우기</button>
      </div>
    </dialog>
    <?php else: ?>
    <section class="card">
      <h2>공유받은 결과</h2>
      <div id="shared"></div>
    </section>
    <?php endif; ?>
    <p id="msg" role="status"></p>
  </main>

  <script>const BPULSE_BOOT = <?= $bootJson ?>;</script>
  <script src="<?= bpulse_asset('static/common.js') ?>"></script>
  <?php foreach ($locked ? ['lock'] : ['share', 'review', 'bonus', 'cands', 'main', 'devices', 'tabs'] as $js): ?>
  <script src="<?= bpulse_asset("static/$js.js") ?>"></script>
  <?php endforeach; ?>
</body>

</html>
