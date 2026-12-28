<?php
/**
 * MoodleUp? 주목 플러그인 — Moodle Marketplace 에서 새로 등록됐거나 많이 쓰이는 플러그인.
 *  - 데이터: moodle/watch/market.py 가 주 1회(주간 배치 뒤) 수집·검토해 넣는다. 이 페이지는 SELECT 만 한다.
 *  - ?cat=new|top|all  ?days=7|14|30|90|0(전체)  ?sort=watch|dl|inst|grow|new
 *  - 주목도·분류 칩은 이미 그려 둔 행을 브라우저에서 걸러 보인다(새 요청 없음).
 *  - 좋아요(즐겨찾기) 수는 Marketplace 가 공개하지 않아 설치 사이트 수와 90일 다운로드로 본다.
 */
date_default_timezone_set('Asia/Seoul');
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/worksystems.php';
require_once __DIR__ . '/db.php';

$me = current_portal_user();
if (!$me) {
    header('Location: ../index.php?need_login=moodle');
    exit;
}
$isAdmin = moodle_is_admin($me['email']);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$CATS  = ['new' => '신규 등록', 'top' => '설치 상위', 'all' => '전체'];
$DAYS  = [7 => '7일', 14 => '14일', 30 => '30일', 90 => '90일', 0 => '전체 기간'];
$SORTS = ['watch' => '주목도', 'dl' => '90일 다운로드', 'inst' => '설치 사이트', 'grow' => '설치 증가', 'new' => '최근 등록'];
$WATCH_CLASS = ['고' => 'hi', '중' => 'mid', '저' => 'lo'];

$cat  = isset($CATS[$_GET['cat'] ?? '']) ? $_GET['cat'] : 'new';
$days = isset($_GET['days']) && isset($DAYS[(int)$_GET['days']]) ? (int)$_GET['days'] : 30;
$sort = isset($SORTS[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'watch';

$run  = moodle_market_run();
$rows = $run ? moodle_market_plugins($cat, $days, (int)$run['id']) : [];

$watchRank = ['고' => 3, '중' => 2, '저' => 1];
$key = [
    'watch' => function ($r) use ($watchRank) { return [$watchRank[$r['watch'] ?? ''] ?? 0, (int)$r['downloads_90d'], (int)$r['installs']]; },
    'dl'    => function ($r) { return [$r['downloads_90d'] === null ? -1 : (int)$r['downloads_90d'], (int)$r['installs']]; },
    'inst'  => function ($r) { return [$r['installs'] === null ? -1 : (int)$r['installs'], (int)$r['downloads_90d']]; },
    'grow'  => function ($r) { return [$r['grow'] === null ? PHP_INT_MIN : (int)$r['grow'], (int)$r['installs']]; },
    'new'   => function ($r) { return [(string)($r['registered_at'] ?: $r['first_seen_at']), (int)$r['installs']]; },
][$sort];
usort($rows, function ($a, $b) use ($key) { return $key($b) <=> $key($a); });

$counts = ['고' => 0, '중' => 0, '저' => 0, '' => 0];
$types = [];
foreach ($rows as $r) {
    $counts[$r['watch'] ?? '']++;
    if ($r['plugin_type'] !== '') $types[$r['plugin_type']] = ($types[$r['plugin_type']] ?? 0) + 1;
}
arsort($types);

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function qs(array $over) {
    global $cat, $days, $sort;
    return '?' . http_build_query($over + ['cat' => $cat, 'days' => $days, 'sort' => $sort]);
}
function num($v) { return $v === null ? '–' : number_format((int)$v); }
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>주목 플러그인 · MoodleUp?</title>
<link rel="icon" type="image/svg+xml" href="../styles/favicons/moodle.svg">
<?php require_once __DIR__ . '/../core/pwa.php'; echo pwa_head_tags('../'); ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">
<link rel="stylesheet" href="../styles/topbar.css?v=<?= (int)@filemtime(__DIR__ . '/../styles/topbar.css') ?>">
<link rel="stylesheet" href="styles/moodle.css?v=<?= (int)@filemtime(__DIR__ . '/styles/moodle.css') ?>">
</head>
<body>
<div class="topbar">
  <div class="topbar-in">
    <a class="logo" href="../index.php" style="text-decoration:none"><b>blue</b><span class="dash">-</span>iWorks</a>
    <div class="top-right">
      <?= work_systems_bell('../', 'moodle') ?>
      <?= portal_user_menu('../', 'moodle') ?>
    </div>
  </div>
</div>

<div class="wrap">
  <div class="hero">
    <div>
      <h1>🧩 주목 플러그인</h1>
      <p><a href="https://marketplace.moodle.com/" target="_blank" rel="noopener">Moodle Marketplace</a> 에 새로 등록됐거나 많이 쓰이는 플러그인을 매주 모아, 설치 사이트 수·90일 다운로드와 함께 코스모스 관점으로 검토합니다.</p>
    </div>
    <div class="hero-links">
      <a class="back" href="index.php">← MoodleUp?</a>
    </div>
  </div>

<?php if (!$run || !$run['id']): ?>
  <div class="card empty">
    <h2>아직 수집된 플러그인이 없습니다</h2>
    <p>주간 배치가 돌면 리포트 뒤에 이어서 수집합니다(약 10분).<br>
    바로 보려면 서버에서 <code>python run_weekly.py --market</code> 를 한 번 실행하세요.</p>
    <?php if ($isAdmin && $run && $run['last_failure']): ?><div class="note">마지막 실행 실패(<?= h(moodle_kst($run['last_failure']['ran_at'])) ?>): <?= h($run['last_failure']['note']) ?></div><?php endif; ?>
  </div>
<?php else: $st = $run['stats']; ?>
  <section class="card mk-over">
    <div class="report-head">
      <h2>이번 검토</h2>
      <span class="meta">수집 <?= h(moodle_kst($run['ran_at'])) ?> (KST)</span>
      <span class="meta">최근 <?= (int)$run['window_days'] ?>일 신규 <?= (int)($st['new'] ?? 0) ?>개 · 설치 상위 <?= (int)($st['top'] ?? 0) ?>개 · 상세 검토 <?= (int)($st['detailed'] ?? 0) ?>개</span>
      <?php if ($isAdmin && $run['model']): ?><span class="meta"><?= h($run['model']) ?></span><?php endif; ?>
    </div>
    <?php if ($run['headline']): ?><div class="headline"><?= moodle_md_inline($run['headline']) ?></div><?php endif; ?>
    <?php if ($isAdmin && $run['note']): ?><div class="note"><?= h($run['note']) ?></div><?php endif; ?>
    <?php if ($isAdmin && $run['last_failure']): ?><div class="note">마지막 실행 실패(<?= h(moodle_kst($run['last_failure']['ran_at'])) ?>): <?= h($run['last_failure']['note']) ?> — 아래는 그 전 실행의 결과입니다.</div><?php endif; ?>
    <?php if ($run['overview_md']): ?><div class="summary"><?= moodle_md($run['overview_md']) ?></div><?php endif; ?>
  </section>

  <section class="card mk-list">
    <form class="mk-bar" method="get" action="market.php">
      <div class="mk-seg" role="group" aria-label="목록">
        <?php foreach ($CATS as $k => $label): ?>
          <a class="<?= $k === $cat ? 'on' : '' ?>" href="<?= h(qs(['cat' => $k])) ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
      </div>
      <label>등록 기간
        <select name="days" onchange="this.form.submit()" <?= $cat === 'top' ? 'disabled title="설치 상위 목록에는 기간을 걸지 않습니다"' : '' ?>>
          <?php foreach ($DAYS as $k => $label): ?><option value="<?= $k ?>" <?= $k === $days ? 'selected' : '' ?>>최근 <?= h($label) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label>정렬
        <select name="sort" onchange="this.form.submit()">
          <?php foreach ($SORTS as $k => $label): ?><option value="<?= h($k) ?>" <?= $k === $sort ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
        </select>
      </label>
      <input type="hidden" name="cat" value="<?= h($cat) ?>">
      <span class="tiny mk-count"><b id="mkShown"><?= count($rows) ?></b> / <?= count($rows) ?>개</span>
    </form>

    <div class="chips" id="mkChips">
      <button class="chip on" type="button" data-f="all">전체</button>
      <?php foreach (['고', '중', '저'] as $w): if (!$counts[$w]) continue; ?>
        <button class="chip" type="button" data-f="watch:<?= h($w) ?>">주목 <?= h($w) ?><span class="n"><?= $counts[$w] ?></span></button>
      <?php endforeach; ?>
      <?php if ($counts['']): ?><button class="chip" type="button" data-f="watch:" title="설치 수가 적어 아직 상세를 읽지 않은 플러그인. 매주 일부씩 검토합니다">검토 전<span class="n"><?= $counts[''] ?></span></button><?php endif; ?>
      <button class="chip" type="button" data-f="v45" title="지원 버전에 Moodle 4.5 가 들어 있는 것">4.5 지원</button>
      <button class="chip" type="button" data-f="free">무료</button>
      <?php foreach (array_slice($types, 0, 8, true) as $t => $n): ?>
        <button class="chip" type="button" data-f="type:<?= h($t) ?>"><?= h($t) ?><span class="n"><?= $n ?></span></button>
      <?php endforeach; ?>
    </div>

    <?php if (!$rows): ?>
      <div class="empty"><h2>이 조건에 맞는 플러그인이 없습니다</h2><p>등록 기간을 넓혀 보세요.</p></div>
    <?php else: ?>
    <div class="mk-table-wrap">
    <table class="mk-table">
      <thead><tr>
        <th>주목</th><th>플러그인</th><th>검토</th><th class="r">설치 사이트</th><th class="r">90일 다운로드</th><th>지원</th><th>가격</th><th>등록</th>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $r):
        $w = $r['watch'] ?? '';
        // 지원 버전 '4.3–5.3' 같은 범위에 4.5 가 들어가는지
        $has45 = false;
        if (preg_match_all('/\d+\.\d+/', (string)$r['versions'], $m) && $m[0]) {
            $lo = (float)$m[0][0]; $hi = (float)end($m[0]);
            $has45 = $lo <= 4.5 && 4.5 <= $hi;
        }
        $free = stripos((string)$r['price'], 'free') !== false;
        $isNew = $r['category'] === 'new';
      ?>
        <tr data-watch="<?= h($w) ?>" data-type="<?= h($r['plugin_type']) ?>" data-v45="<?= $has45 ? 1 : 0 ?>" data-free="<?= $free ? 1 : 0 ?>">
          <td><?php if ($w): ?><span class="imp <?= $WATCH_CLASS[$w] ?? '' ?>"><?= h($w) ?></span><?php else: ?><span class="tiny">–</span><?php endif; ?></td>
          <td class="mk-name">
            <a href="<?= h($r['url']) ?>" target="_blank" rel="noopener"><?= h($r['name'] ?: $r['component']) ?></a>
            <div class="tiny"><code><?= h($r['component']) ?></code><?= $r['plugin_type'] !== '' ? ' · ' . h($r['plugin_type']) : '' ?><?= $r['maintainer'] !== '' ? ' · ' . h($r['maintainer']) : '' ?></div>
            <div class="mk-tags">
              <?php if (!$isNew): ?><span class="mk-tag top">설치 상위 <?= (int)$r['list_rank'] ?>위</span><?php endif; ?>
              <?php foreach (array_filter(array_map('trim', explode(',', (string)$r['tags']))) as $t): ?><span class="mk-tag"><?= h($t) ?></span><?php endforeach; ?>
              <?php foreach ($r['awards'] as $a): ?><span class="mk-tag award" title="Marketplace 배지"><?= h($a) ?></span><?php endforeach; ?>
            </div>
          </td>
          <td class="mk-review">
            <?php if ($r['summary_ko']): ?>
              <div><?= h($r['summary_ko']) ?></div>
              <?php if ($r['reason']): ?><div class="why"><?= h($r['reason']) ?></div><?php endif; ?>
            <?php else: ?>
              <div class="tiny"><?= h($r['short_desc'] ?: '설명 없음') ?></div>
            <?php endif; ?>
          </td>
          <td class="r"><?= num($r['installs']) ?><?php if ($r['grow']): ?><div class="mk-grow <?= $r['grow'] > 0 ? 'up' : 'down' ?>" title="<?= h($r['grow_since']) ?> 기록 대비"><?= $r['grow'] > 0 ? '+' : '' ?><?= number_format($r['grow']) ?></div><?php endif; ?></td>
          <td class="r"><?= num($r['downloads_90d']) ?></td>
          <td class="nw <?= $has45 ? '' : 'mk-no45' ?>" title="<?= $has45 ? '' : 'Moodle 4.5 미지원' ?>"><?= h($r['versions'] ?: '–') ?></td>
          <td class="nw"><?= h($r['price'] ?: '–') ?></td>
          <td class="nw tiny"><?= $r['registered_at'] ? h(moodle_kst($r['registered_at'], 'y.m.d')) : '–' ?><?php if ($r['released_at']): ?><div title="최근 릴리스">↻ <?= h(moodle_kst($r['released_at'], 'm.d')) ?></div><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
    <p class="tiny mk-foot">등록일은 가장 이른 버전의 날짜로 추정한 값입니다. 설치 사이트 수는 Marketplace 가 월 단위로 집계해 새 플러그인은 0 으로 보일 수 있습니다. 설치 증가는 이 화면이 매주 남긴 기록끼리 비교한 값이라 두 번째 수집부터 보입니다. 좋아요(즐겨찾기) 수는 Marketplace 가 공개하지 않습니다.</p>
  </section>
<?php endif; ?>
</div>

<script>
// 칩: 서버가 그려 둔 행을 data-* 로 걸러 보인다
(function(){
  var chips = document.getElementById("mkChips");
  if(!chips) return;
  var rows = document.querySelectorAll(".mk-table tbody tr"), shown = document.getElementById("mkShown");
  chips.addEventListener("click", function(e){
    var btn = e.target.closest(".chip"); if(!btn) return;
    chips.querySelectorAll(".chip").forEach(function(c){ c.classList.remove("on"); });
    btn.classList.add("on");
    var f = btn.dataset.f, n = 0;
    rows.forEach(function(tr){
      var ok = f === "all"
        || (f === "v45" && tr.dataset.v45 === "1")
        || (f === "free" && tr.dataset.free === "1")
        || (f.indexOf("watch:") === 0 && tr.dataset.watch === f.slice(6))
        || (f.indexOf("type:") === 0 && tr.dataset.type === f.slice(5));
      tr.hidden = !ok;
      if(ok) n++;
    });
    shown.textContent = n;
  });
})();
</script>
</body>
</html>
