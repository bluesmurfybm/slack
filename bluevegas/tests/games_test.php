<?php
/**
 * BlueVegas 시험 — 검증·추첨·권한·통계. 명령줄 전용.
 *
 *     php bluevegas/tests/games_test.php
 *
 * 포털 DB 를 건드리지 않는다. 메모리 SQLite 에 같은 스키마(BV_SCHEMA)를 만들어 돌린다.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../lib/http.php';
// db.php 는 core/db.php(포털 접속)를 싣는다. 시험은 접속하지 않으므로 그 줄 없이 스키마 부분만 쓴다.
if (!function_exists('portal_db')) { function portal_db() { throw new RuntimeException('시험에서는 포털 DB 를 쓰지 않습니다'); } }
$src = file_get_contents(__DIR__ . '/../db.php');
eval('?>' . str_replace("require_once __DIR__ . '/../core/db.php';", '', $src));
require_once __DIR__ . '/../lib/games.php';

$pass = 0; $fail = 0;
function ok($cond, $name) {
    global $pass, $fail;
    if ($cond) { $pass++; } else { $fail++; echo "  실패: $name\n"; }
}
function throws(callable $fn, $needle, $name) {
    try { $fn(); ok(false, "$name (예외가 나지 않음)"); }
    catch (BvError $e) { ok($needle === '' || mb_strpos($e->getMessage(), $needle) !== false, "$name — " . $e->getMessage()); }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
bv_install($pdo);
bv_install($pdo);   // 두 번 돌려도 된다

$members = ['a@x.kr' => '가영', 'b@x.kr' => '나래', 'c@x.kr' => '다솜', 'd@x.kr' => '라온'];
$alice = ['id' => 1, 'email' => 'a@x.kr', 'name' => '가영', 'admin' => false];
$bob   = ['id' => 2, 'email' => 'b@x.kr', 'name' => '나래', 'admin' => false];
$admin = ['id' => 9, 'email' => 'z@x.kr', 'name' => '관리자', 'admin' => true];

$base = [
    'title' => '금요일 간식', 'kind' => 'ladder', 'purpose' => 'gift', 'budget' => 30000, 'cap' => 15000, 'blank_count' => 2,
    'players' => [['email' => 'a@x.kr'], ['email' => 'B@X.KR'], ['email' => 'c@x.kr'], ['email' => 'd@x.kr'], ['name' => '손님']],
    'prizes'  => [['label' => '', 'amount' => '15,000', 'qty' => 1], ['label' => '커피', 'amount' => 5000, 'qty' => 2]],
];

/* ---------- 검증 ---------- */
$g = bv_clean_game($base, $members);
ok(count($g['players']) === 5 && $g['players'][1]['email'] === 'b@x.kr' && $g['players'][1]['name'] === '나래', '구성원은 이메일로 찾고 이름은 명단 것을 쓴다');
ok($g['players'][4] === ['name' => '손님', 'email' => ''], '외부 사람은 이름만');
ok($g['prizes'][0]['label'] === '15,000원' && $g['prizes'][0]['amount'] === 15000, '이름이 비면 금액이 이름');
throws(fn() => bv_clean_game(['title' => ''] + $base, $members), '판 이름', '이름 없음');
throws(fn() => bv_clean_game(['kind' => 'dice'] + $base, $members), '놀이 종류', '모르는 종류');
throws(fn() => bv_clean_game(['players' => []] + $base, $members), '한 명 이상', '참가자 없음');
throws(fn() => bv_clean_game(['kind' => 'race', 'players' => [['email' => 'a@x.kr']]] + $base, $members), '2명 이상', '달리기 경주는 혼자 못 한다');
// 혼자 하기 — 자리는 몇 개든 되고 그 가운데 하나를 받는다
$solo = bv_clean_game(['players' => [['email' => 'a@x.kr']]] + $base, $members);
ok(count($solo['players']) === 1 && $solo['blank_count'] === 2 && count($solo['prizes']) === 2, '혼자 하기 — 자리 수를 참가자 수에 맞추지 않아도 된다');
foreach (['wheel', 'card', 'plinko', 'slot', 'balloon'] as $k) {
    $seen = [];
    for ($i = 0; $i < 80; $i++) {
        $r = bv_build_result($k, 1, $solo['prizes'], 2);
        if (count($r['slots']) !== 5 || count($r['assign']) !== 1) { $seen = ['bad' => 1]; break; }
        $seen[$r['assign'][0]] = 1;
    }
    ok(!isset($seen['bad']) && count($seen) === 5, "혼자 하기($k) — 자리 5개 가운데 아무거나 하나");
}
$r = bv_build_result('ladder', 1, $solo['prizes'], 2, [3]);
ok(count($r['slots']) === 5 && $r['cols'] === [3] && $r['assign'] === [bv_ladder_trace($r['rungs'], $r['rows'], 3)], '혼자 하기(사다리) — 자리 수만큼 세로줄을 놓고 고른 줄을 탄다');
$sid = bv_save_game($pdo, $alice, ['title' => '혼자 사다리', 'kind' => 'ladder', 'pick_number' => 1, 'players' => [['email' => 'a@x.kr']]] + $base, $members);
throws(fn() => bv_pick_number($pdo, $alice, $sid, null, 5), '없는 번호', '혼자 하기 — 자리 수를 넘는 번호');
bv_pick_number($pdo, $alice, $sid, null, 4);
ok(bv_one_game($pdo, $alice, $sid)['picks'] === [4], '혼자 하기 — 참가자보다 큰 번호(자리 번호)를 고를 수 있다');
$sd = bv_run_game($pdo, $alice, $sid);
$sr = json_decode($sd['result'], true);
$sg = bv_one_game($pdo, $alice, $sid);
ok($sr['cols'] === [4] && count($sg['results']) === 1 && $sg['results'][0]['label'] === $sr['slots'][$sr['assign'][0]]['label'], '혼자 하기 — 고른 줄로 추첨하고 결과는 한 줄');
bv_delete_game($pdo, $admin, $sid);
throws(fn() => bv_clean_game(['cap' => 10000] + $base, $members), '상한액', '상한액 초과');
throws(fn() => bv_clean_game(['budget' => 20000] + $base, $members), '전체금액', '전체금액 초과');
throws(fn() => bv_clean_game(['blank_count' => 1] + $base, $members), '참가자 수에 맞춰', '자리 수 불일치');
throws(fn() => bv_clean_game(['prizes' => []] + $base, $members), '하나 이상', '상품 없음');
$dup = bv_clean_game(['players' => [['email' => 'a@x.kr'], ['email' => 'a@x.kr'], ['email' => 'b@x.kr'], ['email' => 'c@x.kr'], ['email' => 'd@x.kr'], ['name' => '손님']]] + $base, $members);
ok(count($dup['players']) === 5, '같은 구성원을 두 번 넣지 못한다');
$fake = bv_clean_game(['players' => [['email' => 'nobody@x.kr', 'name' => '유령'], ['email' => 'b@x.kr'], ['email' => 'c@x.kr'], ['email' => 'd@x.kr'], ['name' => '손님']]] + $base, $members);
ok($fake['players'][0] === ['name' => '유령', 'email' => ''], '명단에 없는 이메일은 외부 사람으로');

/* ---------- 사다리 ---------- */
for ($n = 2; $n <= 30; $n++) {
    $rows = max(10, min(26, $n + 8));
    $rungs = bv_ladder_rungs($n, $rows);
    $has = [];
    foreach ($rungs as [$r, $c]) $has["$r:$c"] = true;
    $adjacent = false; $cols = [];
    foreach ($rungs as [$r, $c]) { $cols[$c] = true; if (isset($has["$r:" . ($c + 1)])) $adjacent = true; }
    $ends = [];
    for ($i = 0; $i < $n; $i++) $ends[] = bv_ladder_trace($rungs, $rows, $i);
    sort($ends);
    if ($adjacent || count($cols) !== $n - 1 || $ends !== range(0, $n - 1)) { ok(false, "사다리 {$n}명 — 나란한 가로줄/빈 칸/겹친 도착"); continue; }
    ok(true, '');
}

/* ---------- 추첨 결과 ---------- */
foreach (array_keys(BV_KINDS) as $kind) {
    $r = bv_build_result($kind, 5, $g['prizes'], 2);
    $a = $r['assign']; sort($a);
    ok($a === [0, 1, 2, 3, 4], "$kind — 모두 서로 다른 자리를 뽑는다");
    ok(count($r['slots']) === 5 && array_sum(array_column($r['slots'], 'amount')) === 25000
        && array_sum(array_column($r['slots'], 'blank')) === 2, "$kind — 자리는 상품 3 + 꽝 2");
}
throws(fn() => bv_build_result('card', 4, $g['prizes'], 2), '맞지 않습니다', '자리 수가 다르면 뽑지 않는다');
// 돌림판 — 칸 수가 참가자 수와 달라도 된다
$wo = ['face' => 'prize', 'from_last' => 0];
ok(bv_clean_opts('wheel', null) === ['remove' => 1, 'catch' => 2] + $wo && bv_clean_opts('wheel', ['remove' => 0, 'catch' => 9, 'face' => 'x']) === ['remove' => 0, 'catch' => 3] + $wo && bv_clean_opts('wheel', ['remove' => '1', 'catch' => 0, 'face' => 'name', 'from_last' => 1]) === ['remove' => 1, 'catch' => 0, 'face' => 'name', 'from_last' => 1], '돌림판 옵션 — 뽑힌 칸을 뺄지 · 못에 걸리는 정도 · 판에 적는 것');
$wb = ['kind' => 'wheel', 'budget' => 0, 'cap' => 0] + $base;
throws(fn() => bv_clean_game(['blank_count' => 0, 'prizes' => [['label' => '1등', 'qty' => 1], ['label' => '2등', 'qty' => 1]]] + $wb, $members), '참가자 수만큼', '빼고 돌리는 판 — 칸이 참가자보다 적으면 안 된다');
$wk = bv_clean_game(['opts' => ['remove' => 0], 'blank_count' => 1, 'prizes' => [['label' => '1등', 'qty' => 1], ['label' => '2등', 'qty' => 1]]] + $wb, $members);
ok(count($wk['players']) === 5 && $wk['opts'] === ['remove' => 0, 'catch' => 2] + $wo &&$wk['blank_count'] === 1, '그대로 두는 판 — 세 칸으로 다섯 명이 돌린다');
ok(count(bv_clean_game(['blank_count' => 6, 'prizes' => [['label' => '1등', 'qty' => 1], ['label' => '2등', 'qty' => 1]]] + $wb, $members)['players']) === 5, '빼고 돌리는 판 — 칸이 참가자보다 많아도 된다');
throws(fn() => bv_clean_game(['opts' => ['remove' => 0], 'blank_count' => 30, 'prizes' => [['label' => '상', 'qty' => 7]]] + $wb, $members), '36개까지', '돌림판 칸은 36개까지');
$wp = [['label' => '1등', 'amount' => 0, 'qty' => 1], ['label' => '2등', 'amount' => 0, 'qty' => 1]];
$bad = ''; $rep = false;
for ($i = 0; $i < 60; $i++) {
    $r = bv_build_result('wheel', 5, $wp, 6, null, ['remove' => 1]);   // 여덟 칸, 다섯 명 — 서로 다른 칸
    if (count($r['slots']) !== 8 || count($r['assign']) !== 5 || count(array_unique($r['assign'])) !== 5 || max($r['assign']) > 7) $bad = '빼고 돌리기';
    $r = bv_build_result('wheel', 5, $wp, 1, null, ['remove' => 0]);   // 세 칸, 다섯 명 — 같은 칸이 또 나온다
    if (count($r['slots']) !== 3 || count($r['assign']) !== 5 || max($r['assign']) > 2) $bad = '그대로 두기';
    if (count(array_unique($r['assign'])) < 5) $rep = true;
}
ok($bad === '' && $rep, "돌림판 추첨 — 빼고 돌리면 서로 다른 칸, 그대로 두면 같은 칸이 또 나온다 $bad");
throws(fn() => bv_build_result('wheel', 5, $wp, 1, null, ['remove' => 1]), '적습니다', '빼고 돌리는데 칸이 모자라면 뽑지 않는다');
$wid = bv_save_game($pdo, $alice, ['title' => '돌림판', 'opts' => ['remove' => 0], 'blank_count' => 1, 'prizes' => $wp] + $wb, $members);
$wd = bv_one_game($pdo, $alice, bv_run_game($pdo, $alice, $wid)['id']);
ok($wd['status'] === 'done' && count($wd['results']) === 5 && count($wd['result']['slots']) === 3 && $wd['opts'] === ['remove' => 0, 'catch' => 2] + $wo, '돌림판 판 — 세 칸으로 다섯 명 결과가 나온다');
bv_delete_game($pdo, $admin, $wid);
// 이름 돌림판 — 판에 사람 이름, 상품마다 돌려 받을 사람을 뽑는다
$wn = bv_clean_game(['opts' => ['face' => 'name'], 'blank_count' => 9, 'prizes' => $wp] + $wb, $members);
ok($wn['blank_count'] === 3 && $wn['opts']['face'] === 'name', '이름 돌림판 — 꽝은 참가자에서 뽑을 것을 뺀 나머지로 정해진다');
throws(fn() => bv_clean_game(['opts' => ['face' => 'name'], 'prizes' => [['label' => '상', 'qty' => 6]]] + $wb, $members), '보다 많습니다', '이름 돌림판 — 뽑을 것이 참가자보다 많으면 안 된다');
$bad = ''; $first = [];
for ($i = 0; $i < 60; $i++) {
    $r = bv_build_result('wheel', 5, $wp, 3, null, ['face' => 'name', 'from_last' => 0]);
    $a = $r['assign']; sort($a);
    if ($a !== [0, 1, 2, 3, 4] || count($r['spins']) !== 2 || $r['slots'][0]['label'] !== '1등' || $r['slots'][1]['label'] !== '2등') $bad = '모양';
    foreach ($r['spins'] as $k => [$slot, $seq]) if ($slot !== $k || $r['assign'][$seq] !== $slot) $bad = '차례';
    $first[$r['spins'][0][1]] = true;
    $r = bv_build_result('wheel', 5, $wp, 3, null, ['face' => 'name', 'from_last' => 1]);
    if ($r['spins'][0][0] !== 1 || $r['spins'][1][0] !== 0) $bad = '거꾸로';
}
ok($bad === '' && count($first) >= 4, "이름 돌림판 추첨 — 상품마다 서로 다른 사람, 적은 순서(또는 거꾸로)로 돌린다 $bad");
$nid = bv_save_game($pdo, $alice, ['title' => '이름 돌림판', 'opts' => ['face' => 'name', 'from_last' => 1], 'blank_count' => 0, 'prizes' => $wp] + $wb, $members);
$nd = bv_one_game($pdo, $alice, bv_run_game($pdo, $alice, $nid)['id']);
ok($nd['status'] === 'done' && count($nd['results']) === 5 && count(array_filter($nd['results'], fn($r) => !$r['blank'])) === 2 && count($nd['result']['spins']) === 2, '이름 돌림판 판 — 다섯 명 가운데 두 명이 뽑힌다');
bv_delete_game($pdo, $admin, $nid);

// 쏠림 — 5명·1등 하나를 6천 번 뽑으면 각자 1,200번 언저리여야 한다(세 놀이 모두)
foreach (array_keys(BV_KINDS) as $kind) {
    $hit = array_fill(0, 5, 0);
    for ($i = 0; $i < 6000; $i++) {
        $r = bv_build_result($kind, 5, [['label' => '1등', 'amount' => 1, 'qty' => 1]], 4);
        foreach ($r['assign'] as $p => $s) if (!$r['slots'][$s]['blank']) $hit[$p]++;
    }
    ok(min($hit) > 1050 && max($hit) < 1350, "$kind — 고르게 뽑힌다 (" . implode(',', $hit) . ')');
}

/* ---------- 저장·권한·추첨 ---------- */
$id = bv_save_game($pdo, $alice, $base, $members);
$view = bv_one_game($pdo, $alice, $id);
ok($view['status'] === 'ready' && $view['can_run'] && $view['can_edit'] && $view['result'] === null, '만든 사람은 고치고 추첨할 수 있다');
$viewB = bv_one_game($pdo, $bob, $id);
ok(!$viewB['can_run'] && !$viewB['can_edit'] && !$viewB['can_delete'], '남은 보기만 한다');
throws(fn() => bv_save_game($pdo, $bob, ['id' => $id] + $base, $members), '만든 사람만', '남이 고치기');
throws(fn() => bv_run_game($pdo, $bob, $id), '만든 사람만', '남이 추첨');
throws(fn() => bv_set_paid($pdo, $alice, $id, 0, true), '아직 추첨', '추첨 전 지급 표시');
bv_save_game($pdo, $alice, ['id' => $id, 'title' => '금요일 간식 2'] + $base, $members);
ok(bv_one_game($pdo, $alice, $id)['title'] === '금요일 간식 2', '대기 중에는 고칠 수 있다');

bv_run_game($pdo, $alice, $id);
$done = bv_one_game($pdo, $bob, $id);
ok($done['status'] === 'done' && count($done['results']) === 5 && $done['total_amount'] === 25000, '추첨하면 결과 5줄, 합 25,000');
ok(count(array_filter($done['results'], fn($r) => $r['blank'])) === 2, '꽝은 2명');
ok(count(array_filter($done['results'], fn($r) => $r['mine'])) === 1 && $done['results'][1]['mine'], '내 줄 표시');
$same = true;
foreach ($done['results'] as $r) {
    $slot = $done['result']['slots'][$done['result']['assign'][$r['seq']]];
    if ($slot['amount'] !== $r['amount'] || (bool)$slot['blank'] !== $r['blank']) $same = false;
    if (bv_ladder_trace($done['result']['rungs'], $done['result']['rows'], $r['seq']) !== $done['result']['assign'][$r['seq']]) $same = false;
}
ok($same, '결과 표와 사다리(화면이 그릴 것)가 같은 답을 낸다');
throws(fn() => bv_run_game($pdo, $alice, $id), '이미 추첨', '두 번 추첨');
throws(fn() => bv_save_game($pdo, $alice, ['id' => $id] + $base, $members), '고칠 수 없습니다', '끝난 판 고치기');
throws(fn() => bv_delete_game($pdo, $alice, $id), '관리자만', '끝난 판은 만든 사람도 못 지운다');
throws(fn() => bv_set_paid($pdo, $bob, $id, 0, true), '만든 사람만', '남이 지급 표시');

$hitSeq = null; $blankSeq = null;
foreach ($done['results'] as $r) { if ($r['blank']) $blankSeq = $r['seq']; else $hitSeq = $r['seq']; }
bv_set_paid($pdo, $alice, $id, $hitSeq, true);
bv_set_paid($pdo, $alice, $id, $blankSeq, true);
$paid = array_column(bv_one_game($pdo, $alice, $id)['results'], 'paid', 'seq');
ok($paid[$hitSeq] === true && $paid[$blankSeq] === false, '지급 표시는 당첨자에게만');

/* ---------- 통계 ---------- */
$payId = bv_save_game($pdo, $bob, ['title' => '커피 내기', 'kind' => 'wheel', 'purpose' => 'pay', 'blank_count' => 1,
    'players' => [['email' => 'a@x.kr'], ['email' => 'b@x.kr']], 'prizes' => [['label' => '커피 사기', 'amount' => 9000, 'qty' => 1]]], $members);
bv_run_game($pdo, $bob, $payId);
$st = bv_stats($pdo, $alice, date('Y'));
ok($st['games'] === 2 && $st['gift_total'] === 25000 && $st['pay_total'] === 9000, '통계 합계 — 받은 것과 낸 것을 따로');
ok(count($st['people']) === 5 && array_sum(array_column($st['people'], 'plays')) === 7, '사람별 참여 횟수');
ok(array_sum(array_column($st['people'], 'picked')) === 1 && array_sum(array_column($st['people'], 'paid')) === 9000, '내기에 걸린 사람');
ok(bv_stats($pdo, $alice, '1999')['people'] === [], '다른 해는 비어 있다');
ok(count(bv_list_games($pdo, $alice)) === 2, '목록');

/* ---------- 사다리 번호 고르기 ---------- */
$carol = ['id' => 3, 'email' => 'c@x.kr', 'name' => '다솜', 'admin' => false];
$outsider = ['id' => 7, 'email' => 'q@x.kr', 'name' => '구경꾼', 'admin' => false];
$pk = bv_save_game($pdo, $alice, ['pick_number' => 1] + $base, $members);
$v = bv_one_game($pdo, $bob, $pk);
ok($v['pick_number'] && $v['picks'] === [null, null, null, null, null] && $v['my_seq'] === 1 && $v['can_pick'] && !$v['can_pick_all'], '번호 판 — 참가자는 자기 번호만 고를 수 있다');
ok(bv_one_game($pdo, $alice, $pk)['can_pick_all'] && !bv_one_game($pdo, $outsider, $pk)['can_pick'], '만든 사람은 모두의 번호를, 구경꾼은 못 고른다');
bv_pick_number($pdo, $bob, $pk, null, 3);
ok(bv_one_game($pdo, $bob, $pk)['picks'] === [null, 3, null, null, null], '내 번호 고르기');
throws(fn() => bv_pick_number($pdo, $carol, $pk, null, 3), '먼저 골랐습니다', '남이 고른 번호');
throws(fn() => bv_pick_number($pdo, $carol, $pk, 0, 1), '자기 번호만', '남의 번호를 대신 고르기');
throws(fn() => bv_pick_number($pdo, $outsider, $pk, null, 1), '참가자가 아닙니다', '참가자가 아닌 사람');
throws(fn() => bv_pick_number($pdo, $bob, $pk, null, 5), '없는 번호', '범위 밖 번호');
bv_pick_number($pdo, $bob, $pk, null, 0);
ok(bv_one_game($pdo, $bob, $pk)['picks'] === [null, 0, null, null, null], '번호 바꾸기 — 앞서 고른 번호는 풀린다');
bv_pick_number($pdo, $alice, $pk, 4, 2);   // 만든 사람이 손님 몫을 고른다
bv_pick_number($pdo, $carol, $pk, null, 4);
bv_pick_number($pdo, $carol, $pk, null, -1);
ok(bv_one_game($pdo, $bob, $pk)['picks'] === [null, 0, null, null, 2], '대신 고르기 · 내려놓기');
bv_save_game($pdo, $alice, ['id' => $pk, 'pick_number' => 1, 'memo' => '메모만 고침'] + $base, $members);
ok(bv_one_game($pdo, $bob, $pk)['picks'] === [null, 0, null, null, 2], '참가자가 그대로면 고른 번호도 남는다');
throws(fn() => bv_pick_number($pdo, $bob, $id, null, 1), '', '번호 판이 아니거나 끝난 판');

bv_run_game($pdo, $alice, $pk);
$pd = bv_one_game($pdo, $bob, $pk);
$cols = $pd['result']['cols'];
$sorted = $cols; sort($sorted);
ok($cols[1] === 0 && $cols[4] === 2 && $sorted === [0, 1, 2, 3, 4], '추첨 — 고른 번호는 그대로, 안 고른 사람은 남은 번호');
$same = true;
foreach ($pd['results'] as $r) {
    $col = bv_ladder_trace($pd['result']['rungs'], $pd['result']['rows'], $cols[$r['seq']]);
    $slot = $pd['result']['slots'][$col];
    if ($col !== $pd['result']['assign'][$r['seq']] || $slot['amount'] !== $r['amount'] || (bool)$slot['blank'] !== $r['blank']) $same = false;
}
ok($same && $pd['picks'] === [] && !$pd['can_pick'], '고른 번호에서 사다리를 탄 결과가 표와 같다');
throws(fn() => bv_pick_number($pdo, $bob, $pk, null, 1), '이미 추첨', '추첨 뒤 번호 고르기');
$chg = bv_save_game($pdo, $alice, ['pick_number' => 1] + $base, $members);
bv_pick_number($pdo, $bob, $chg, null, 2);
bv_save_game($pdo, $alice, ['id' => $chg, 'pick_number' => 1, 'blank_count' => 1, 'players' => array_slice($base['players'], 1)] + $base, $members);
ok(bv_one_game($pdo, $bob, $chg)['picks'] === [null, null, null, null], '참가자가 바뀌면 고른 번호를 비운다');
ok(bv_clean_game(['kind' => 'wheel', 'pick_number' => 1] + $base, $members)['pick_number'] === 0, '번호 고르기는 사다리에만');

// 컬럼이 늘기 전에 만든 표 — 다시 설치하면 컬럼이 붙고 옛 행은 그대로 읽힌다
$old = new PDO('sqlite::memory:');
$old->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$oldDef = BV_SCHEMA['bv_game'];
unset($oldDef['cols']['pick_number'], $oldDef['cols']['picks'], $oldDef['cols']['price_only']);
foreach (bv_ddl($old, 'bv_game', $oldDef) as $sql) $old->exec($sql);
$old->exec("INSERT INTO bv_game (id, title, players, prizes) VALUES ('gold', '옛 판', '[]', '[]')");
bv_install($old);
$oldRow = bv_find_game($old, 'gold');
ok(array_key_exists('picks', $oldRow) && (int)$oldRow['pick_number'] === 0, '옛 표에 새 컬럼을 더한다');

/* ---------- 가격만 표시 ---------- */
$po = bv_clean_game(['price_only' => 1] + $base, $members);
ok($po['price_only'] === 1 && $po['prizes'][1]['label'] === '커피', '가격만 표시 — 이름은 지우지 않고 남긴다');
throws(fn() => bv_clean_game(['price_only' => 1, 'prizes' => [['label' => '피자', 'amount' => 0, 'qty' => 3]]] + $base, $members), '금액을 적어', '가격만 표시인데 금액이 없음');
$poId = bv_save_game($pdo, $alice, ['price_only' => 1] + $base, $members);
ok(bv_one_game($pdo, $alice, $poId)['price_only'] === true && bv_one_game($pdo, $alice, $pk)['price_only'] === false, '가격만 표시 저장·조회');
bv_save_game($pdo, $alice, ['id' => $poId] + $base, $members);
ok(bv_one_game($pdo, $alice, $poId)['price_only'] === false, '가격만 표시 끄기');
bv_delete_game($pdo, $alice, $poId);

/* ---------- 지우기 ---------- */
$tmp = bv_save_game($pdo, $alice, $base, $members);
throws(fn() => bv_delete_game($pdo, $bob, $tmp), '만든 사람만', '남이 지우기');
bv_delete_game($pdo, $alice, $tmp);
throws(fn() => bv_find_game($pdo, $tmp), '없는 판', '지운 판');
bv_delete_game($pdo, $admin, $id);
ok((int)$pdo->query("SELECT COUNT(*) FROM bv_result WHERE game_id = " . $pdo->quote($id))->fetchColumn() === 0, '관리자가 지우면 결과도 사라진다');

echo "\nBlueVegas: 통과 $pass · 실패 $fail\n";
exit($fail ? 1 : 0);
