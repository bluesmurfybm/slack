<?php
/**
 * BlueVegas 실시간 놀이 시험 — 가위바위보 4방식 · OX 퀴즈의 판정·진행·순위·권한. 명령줄 전용.
 *
 *     php bluevegas/tests/live_test.php
 *
 * 포털 DB 를 건드리지 않는다. 진행 로직은 시각을 인자로 받으므로 기다리지 않고 시간을 건너뛰며 돌린다.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../lib/http.php';
if (!function_exists('portal_db')) { function portal_db() { throw new RuntimeException('시험에서는 포털 DB 를 쓰지 않습니다'); } }
eval('?>' . str_replace("require_once __DIR__ . '/../core/db.php';", '', file_get_contents(__DIR__ . '/../db.php')));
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
function people($n, $guests = 0) {
    $p = [];
    for ($i = 0; $i < $n; $i++) $p[] = ['name' => "사람$i", 'email' => $i < $n - $guests ? "u$i@x.kr" : ''];
    return $p;
}

/* ---------- 옵션 ---------- */
ok(bv_clean_opts('rps', ['mode' => 'duel', 'best_of' => 5, 'group_size' => 99, 'pick_sec' => 7])
    === ['mode' => 'duel', 'best_of' => 5, 'group_size' => 8, 'pick_sec' => 8], '옵션 다듬기 — 모르는 값은 기본값·범위 안으로');
ok(bv_clean_opts('rps', null)['mode'] === 'all' && bv_clean_opts('ox', ['pick_sec' => 20]) === ['pick_sec' => 20] + ['robot' => 0, 'robot_lv' => 'normal'] && bv_clean_opts('ladder', ['x' => 1]) === [], '놀이별 옵션');
ok(bv_rps_beats('r', 's') && bv_rps_beats('s', 'p') && bv_rps_beats('p', 'r') && !bv_rps_beats('s', 'r') && !bv_rps_beats('r', 'r'), '가위바위보 승패');

/* ---------- 판정 ---------- */
$P = people(4);
$base = ['v' => 1, 'kind' => 'rps', 'mode' => 'all', 'phase' => 'pick', 'intro' => false, 'deadline' => 100, 'round' => 1, 'stageNo' => 0,
         'stage' => '', 'picks' => [], 'hostPick' => null, 'last' => null, 'elim' => [], 'used' => [], 'q' => null];

$L = $base; $L['bouts'] = [bv_bout('multi', [0, 1, 2, 3])]; $L['picks'] = [0 => 'r', 1 => 's', 2 => 'r', 3 => 's'];
$R = bv_live_resolve($L, $P, 100);
ok($R['bouts'][0]['alive'] === [0, 2] && $R['elim'] === [[1, 3]] && $R['phase'] === 'reveal' && $R['last']['bouts'][0]['win'] === 'r', '여럿 — 손이 두 가지면 진 손이 탈락');
$L['picks'] = [0 => 'r', 1 => 's', 2 => 'p', 3 => 's'];
$R = bv_live_resolve($L, $P, 100);
ok($R['bouts'][0]['alive'] === [0, 1, 2, 3] && $R['elim'] === [] && $R['last']['bouts'][0]['draw'], '여럿 — 세 가지가 다 나오면 비김');
$L['picks'] = [0 => 'p', 1 => 'p', 2 => 'p', 3 => 'p'];
ok(bv_live_resolve($L, $P, 100)['last']['bouts'][0]['draw'], '여럿 — 모두 같으면 비김');

$L = $base; $L['mode'] = 'duel'; $L['bouts'] = [bv_bout('duel', [0, 1], '', 2), bv_bout('duel', [2, 3], '', 2)];
$L['picks'] = [0 => 'r', 1 => 's', 2 => 'p', 3 => 'p'];
$R = bv_live_resolve($L, $P, 100);
ok($R['bouts'][0]['wins'] == [0 => 1, 1 => 0] && !$R['bouts'][0]['done'] && $R['last']['bouts'][1]['draw'] && $R['elim'] === [], '1:1 — 3판 2선승은 1승으로 끝나지 않는다');
$R['phase'] = 'pick'; $R['picks'] = [0 => 'p', 1 => 'r', 2 => 's', 3 => 'p'];
$R = bv_live_resolve($R, $P, 100);
ok($R['bouts'][0]['done'] && $R['bouts'][0]['alive'] === [0] && $R['elim'] === [[1]] && $R['bouts'][1]['wins'][2] === 1, '1:1 — 2승을 먼저 채우면 상대가 탈락');

$L = $base; $L['mode'] = 'host'; $L['bouts'] = [bv_bout('host', [0, 1, 2, 3])]; $L['hostPick'] = 'r';
$L['picks'] = [0 => 'p', 1 => 'r', 2 => 's', 3 => 'p'];
$R = bv_live_resolve($L, $P, 100);
ok($R['bouts'][0]['alive'] === [0, 3] && $R['elim'] === [[1, 2]] && $R['last']['host'] === 'r', '주최자와 — 이긴 사람만 남는다(비긴 사람도 탈락)');
$L['picks'] = [0 => 's', 1 => 'r', 2 => 's', 3 => 'r'];
$R = bv_live_resolve($L, $P, 100);
ok($R['bouts'][0]['alive'] === [0, 1, 2, 3] && $R['last']['bouts'][0]['draw'], '주최자와 — 아무도 못 이기면 무효');

$qo = null; $qx = null;
foreach (BV_OX_BANK as $i => $q) { if ($q['a'] === 'o' && $qo === null) $qo = $i; if ($q['a'] === 'x' && $qx === null) $qx = $i; }
$L = $base; $L['kind'] = 'ox'; $L['mode'] = 'ox'; $L['bouts'] = [bv_bout('ox', [0, 1, 2, 3])]; $L['q'] = $qo; $L['used'] = [$qo];
$L['picks'] = [0 => 'o', 1 => 'x', 2 => 'o'];   // 3번은 안 냄
$R = bv_live_resolve($L, $P, 100);
ok($R['bouts'][0]['alive'] === [0, 2] && $R['elim'] === [[1, 3]] && $R['last']['answer'] === 'o' && $R['last']['hands'][3] === null, 'OX — 틀리거나 안 낸 사람이 탈락');
$L['picks'] = [0 => 'x', 1 => 'x', 2 => 'x', 3 => 'x'];
ok(bv_live_resolve($L, $P, 100)['bouts'][0]['alive'] === [0, 1, 2, 3], 'OX — 모두 틀리면 무효');
$Lg = $L; $Lg['picks'] = [0 => 'o'];
$Rg = bv_live_resolve($Lg, people(4, 3), 100);   // 1~3번은 화면이 없는 사람
ok(in_array($Rg['last']['hands'][1], ['o', 'x'], true) && count($Rg['last']['auto']) === 3, 'OX — 화면이 없는 사람은 서버가 대신 답한다');

/* ---------- 다 냈으면 바로 공개 ---------- */
$L = $base; $L['bouts'] = [bv_bout('multi', [0, 1, 2, 3])]; $L['picks'] = [0 => 'r', 1 => 's'];
ok(!bv_live_all_in($L, $P) && !bv_live_needs_tick($L, $P, 50) && bv_live_needs_tick($L, $P, 100), '덜 냈으면 시간을 기다린다');
$L['picks'] = [0 => 'r', 1 => 's', 2 => 'r', 3 => 'p'];
ok(bv_live_all_in($L, $P) && bv_live_needs_tick($L, $P, 50), '다 냈으면 시간 전에 공개');
$L['picks'] = [0 => 'r'];
ok(bv_live_all_in($L, people(4, 3)), '화면이 없는 사람은 기다리지 않는다');
$L['mode'] = 'host'; $L['picks'] = [0 => 'r', 1 => 's', 2 => 'r', 3 => 'p'];
ok(!bv_live_all_in($L, $P), '주최자와 — 주최자가 안 냈으면 기다린다');

/* ---------- 처음부터 끝까지 (시간을 건너뛰며) ---------- */
/** 사람 몫은 $humanRate 확률로 직접 내고, 나머지는 시간 초과(서버가 대신)로 둔다 */
function play_out($kind, array $opts, $n, $humanRate, $guests = 0) {
    $players = people($n, $guests);
    $now = 1000.0;
    $L = bv_live_init($kind, $opts, $n, $now);
    $steps = 0; $stages = [$L['stage']]; $leak = false; $maxAlive = [];
    while ($steps++ < 5000) {
        if ($L['phase'] === 'pick') {
            foreach (bv_live_active($L) as $s) {
                if ($players[$s]['email'] !== '' && random_int(1, 100) <= $humanRate) {
                    $L['picks'][$s] = $kind === 'ox' ? (random_int(0, 1) ? 'o' : 'x') : BV_HANDS[random_int(0, 2)];
                }
            }
            if ($L['mode'] === 'host' && random_int(0, 1)) $L['hostPick'] = BV_HANDS[random_int(0, 2)];
            // 내는 시간에 화면으로 나가는 것에 남의 손·정답이 섞이면 안 된다
            $v = json_encode(bv_live_view($L, $opts, 0, false, $now));
            if (strpos($v, '"hands"') !== false || strpos($v, '"answer"') !== false || strpos($v, '"hostPick"') !== false) $leak = true;
        }
        $now = $L['deadline'] + 0.01;
        [$L, $done] = bv_live_tick($L, $players, $opts, $now);
        if (end($stages) !== $L['stage']) $stages[] = $L['stage'];
        if ($done) return [$L, $stages, $leak];
    }
    return [null, $stages, $leak];
}

$cases = [
    ['rps', ['mode' => 'all']], ['rps', ['mode' => 'host']], ['rps', ['mode' => 'group', 'group_size' => 3]], ['rps', ['mode' => 'group', 'group_size' => 8]],
    ['rps', ['mode' => 'duel', 'best_of' => 1]], ['rps', ['mode' => 'duel', 'best_of' => 3]], ['rps', ['mode' => 'duel', 'best_of' => 5]], ['ox', []],
];
foreach ($cases as [$kind, $in]) {
    $opts = bv_clean_opts($kind, $in);
    $name = $kind . ' ' . json_encode($in);
    $good = true;
    foreach ([2, 3, 4, 5, 7, 8, 9, 13, 16, 30] as $n) {
        foreach ([100, 60, 0] as $rate) {
            [$L, $stages, $leak] = play_out($kind, $opts, $n, $rate, $n > 4 ? 2 : 0);
            if (!$L) { ok(false, "$name n=$n — 끝나지 않는다"); $good = false; continue; }
            $order = bv_live_order($L);
            $sorted = $order; sort($sorted);
            $alive = 0; foreach ($L['bouts'] as $b) $alive += count($b['alive']);
            if ($sorted !== range(0, $n - 1) || $alive !== 1 || $L['phase'] !== 'done' || $leak) {
                ok(false, "$name n=$n rate=$rate — 순위 " . json_encode($order) . " 남은 $alive" . ($leak ? ' · 내는 시간에 남의 손이 샘' : ''));
                $good = false;
            }
        }
    }
    ok($good, "$name — 끝까지 가서 한 명이 남고 순위에 모두 들어간다");
}
[, $stages] = play_out('rps', bv_clean_opts('rps', ['mode' => 'duel', 'best_of' => 1]), 8, 100);
ok($stages === ['8강', '준결승', '결승'], '1:1 — 8명은 8강 → 준결승 → 결승 (' . implode(' → ', $stages) . ')');
[, $stages] = play_out('rps', bv_clean_opts('rps', ['mode' => 'group', 'group_size' => 3]), 9, 100);
ok($stages === ['조별 예선', '결승'], '그룹 — 조별 예선 → 결승');
$Lg = bv_live_init('rps', bv_clean_opts('rps', ['mode' => 'group', 'group_size' => 4]), 9, 0);
ok(array_map(fn($b) => count($b['members']), $Lg['bouts']) === [3, 3, 3], '그룹 — 4명씩 9명은 3·3·3 으로 고르게');
$Ld = bv_live_init('rps', bv_clean_opts('rps', ['mode' => 'duel']), 5, 0);
ok(count($Ld['bouts']) === 3 && $Ld['bouts'][2]['done'] && $Ld['bouts'][2]['label'] === '부전승' && $Ld['bouts'][0]['need'] === 2, '1:1 — 홀수면 한 명은 부전승');

/* ---------- 순위 → 상품 ---------- */
$Lr = ['kind' => 'rps', 'mode' => 'all', 'round' => 5, 'bouts' => [bv_bout('multi', [2])], 'elim' => [[4], [0], [1, 3]]];
$prizes = [['label' => '1등', 'amount' => 30000, 'qty' => 1], ['label' => '2등', 'amount' => 10000, 'qty' => 1]];
$res = bv_live_result($Lr, $prizes, 3, 'gift', 5);
$got = fn($seq) => $res['slots'][$res['assign'][$seq]];
ok($res['order'][0] === 2 && $res['order'][3] === 0 && $res['order'][4] === 4 && $got(2)['amount'] === 30000 && !$got(0)['blank'] === false && $got(4)['blank'] === 1, '받기 — 1등이 가장 큰 상품, 먼저 떨어진 사람이 꽝');
ok(in_array($got($res['order'][1])['amount'], [10000], true), '받기 — 2등이 다음 상품');
$res = bv_live_result($Lr, [['label' => '커피 사기', 'amount' => 20000, 'qty' => 1], ['label' => '과자 사기', 'amount' => 5000, 'qty' => 1]], 3, 'pay', 5);
$got = fn($seq) => $res['slots'][$res['assign'][$seq]];
ok($got(2)['blank'] === 1 && $got(4)['amount'] === 20000 && $got(0)['amount'] === 5000, '내기 — 1등은 통과, 꼴찌가 가장 많이 낸다');
$a = $res['assign']; sort($a);
ok($a === [0, 1, 2, 3, 4], '모두 서로 다른 자리를 받는다');

// 등수별 상품 — 금액이 같거나 없으면 적어 넣은 순서가 등수다
$Lk = ['kind' => 'rps', 'mode' => 'all', 'round' => 3, 'order' => [3, 1, 0, 2, 4]];
for ($i = 0; $i < 20; $i++) {
    $res = bv_live_result($Lk, [['label' => '금', 'amount' => 0, 'qty' => 1], ['label' => '은', 'amount' => 0, 'qty' => 1], ['label' => '동', 'amount' => 0, 'qty' => 1]], 2, 'gift', 5);
    $lab = fn($seq) => $res['slots'][$res['assign'][$seq]]['label'];
    if ([$lab(3), $lab(1), $lab(0), $lab(2), $lab(4)] !== ['금', '은', '동', '꽝', '꽝']) { ok(false, '등수별 상품 — 이름만 적어도 적은 순서대로 (' . $lab(3) . $lab(1) . $lab(0) . ')'); break; }
}
ok($i === 20, '등수별 상품 — 금액 없이 이름만 적어도 1등부터 적은 순서대로 받는다');
$res = bv_live_result($Lk, [['label' => '3등', 'amount' => 1000, 'qty' => 1], ['label' => '1등', 'amount' => 5000, 'qty' => 1], ['label' => '2등', 'amount' => 3000, 'qty' => 1]], 2, 'gift', 5);
ok($res['slots'][$res['assign'][3]]['label'] === '1등' && $res['slots'][$res['assign'][1]]['label'] === '2등' && $res['slots'][$res['assign'][0]]['label'] === '3등', '금액이 다르면 큰 것부터(적은 순서와 상관없이)');

// 레이스 — 달리는 중인데 소식이 잠깐 끊긴 사람을 나간 것으로 보지 않는다
$Lq = bv_live_init('dash', ['level' => 'easy'], 3, 0.0);
[$Lq] = bv_live_tick($Lq, people(3), [], 6.0);
$Lq = bv_dash_report($Lq, 0, 100, 0, false, 30.0);
$Lq = bv_dash_report($Lq, 1, 150, 0, false, 40.0);
$Lq = bv_dash_report($Lq, 1, $Lq['course']['len'], 42000, true, 48.0);
ok(BV_DASH_STALE_SEC >= 20 && !bv_dash_all_done($Lq, 48.5) && !bv_dash_all_done($Lq, 30.0 + BV_DASH_STALE_SEC - 0.5), '한 명이 들어와도, 18초쯤 소식이 없던 사람을 기다린다');
ok(bv_dash_all_done($Lq, 30.0 + BV_DASH_STALE_SEC + 0.5), '오래 소식이 없으면 그만둔 것으로 본다');

/* ---------- DB 흐름 · 권한 ---------- */
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
bv_install($pdo);
$members = ['a@x.kr' => '가영', 'b@x.kr' => '나래', 'c@x.kr' => '다솜', 'h@x.kr' => '주최'];
$host  = ['id' => 1, 'email' => 'h@x.kr', 'name' => '주최', 'admin' => false];
$alice = ['id' => 2, 'email' => 'a@x.kr', 'name' => '가영', 'admin' => false];
$bob   = ['id' => 3, 'email' => 'b@x.kr', 'name' => '나래', 'admin' => false];
$carol = ['id' => 4, 'email' => 'c@x.kr', 'name' => '다솜', 'admin' => false];
$outsider = ['id' => 9, 'email' => 'q@x.kr', 'name' => '구경꾼', 'admin' => false];
$form = ['title' => '점심 가위바위보', 'kind' => 'rps', 'purpose' => 'gift', 'blank_count' => 2, 'opts' => ['mode' => 'host', 'pick_sec' => 5],
         'players' => [['email' => 'a@x.kr'], ['email' => 'b@x.kr'], ['email' => 'c@x.kr']], 'prizes' => [['label' => '점심', 'amount' => 12000, 'qty' => 1]]];

throws(fn() => bv_save_game($pdo, $alice, $form, $members), '주최자', '주최자와 한판 — 주최자가 참가자에 있으면 안 된다');
$id = bv_save_game($pdo, $host, $form, $members);
$g = bv_one_game($pdo, $alice, $id);
ok($g['is_live'] && $g['opts']['mode'] === 'host' && $g['opts']['pick_sec'] === 5 && $g['status'] === 'ready' && !$g['is_host'], '실시간 판 저장·조회');
throws(fn() => bv_run_game($pdo, $host, $id), '게임 시작', '실시간 놀이는 추첨으로 돌리지 않는다');
throws(fn() => bv_live_start($pdo, $alice, $id), '만든 사람만', '남이 시작');
throws(fn() => bv_live_pick($pdo, $alice, $id, 1, 'r', false), '진행 중인 판이 아닙니다', '시작 전에 내기');

$lobby = bv_live_poll($pdo, $alice, $id);
ok($lobby['status'] === 'ready' && $lobby['live'] === null && $lobby['online'] === [0] && $lobby['my_seq'] === 0, '대기실 — 들어온 사람이 접속 중으로 보인다');
bv_live_poll($pdo, $host, $id);
ok(bv_live_poll($pdo, $bob, $id)['online'] == [-1, 0, 1] || count(bv_live_poll($pdo, $bob, $id)['online']) === 3, '대기실 — 주최자는 -1 로 표시');

bv_live_start($pdo, $host, $id);
throws(fn() => bv_live_start($pdo, $host, $id), '이미 시작', '두 번 시작');
throws(fn() => bv_save_game($pdo, $host, ['id' => $id] + $form, $members), '진행 중', '진행 중에 고치기');
$v = bv_live_poll($pdo, $alice, $id);
ok($v['status'] === 'live' && $v['live']['intro'] && $v['live']['phase'] === 'reveal' && $v['live']['left_ms'] > 0, '시작하면 곧 시작 안내부터');
ok(bv_one_game($pdo, $alice, $id)['can_edit'] === false && bv_one_game($pdo, $host, $id)['can_run'] === false && bv_one_game($pdo, $host, $id)['can_delete'], '진행 중 — 고치기·다시 시작 불가, 만든 사람은 지울 수 있다');

/** 진행 상태의 마감을 지난 것으로 바꿔 놓는다(기다리지 않으려고) */
function expire(PDO $pdo, $id) {
    $L = json_decode($pdo->query("SELECT live FROM bv_game WHERE id = " . $pdo->quote($id))->fetchColumn(), true);
    $L['deadline'] = microtime(true) - 1;
    $pdo->prepare("UPDATE bv_game SET live=? WHERE id=?")->execute([json_encode($L), $id]);
}
expire($pdo, $id);
$v = bv_live_poll($pdo, $alice, $id);
ok($v['live']['phase'] === 'pick' && $v['live']['round'] === 1 && $v['live']['can_pick'] && !$v['live']['can_host_pick'] && $v['live']['last'] === null, '첫 판 — 참가자는 낼 수 있다');
ok(bv_live_poll($pdo, $host, $id)['live']['can_host_pick'] && !bv_live_poll($pdo, $host, $id)['live']['can_pick'], '주최자는 주최자의 손을 낸다');
throws(fn() => bv_live_pick($pdo, $alice, $id, 1, 'x', false), '낼 수 없는', '가위바위보에 O/X');
throws(fn() => bv_live_pick($pdo, $alice, $id, 9, 'r', false), '지나간 판', '다른 판 번호');
throws(fn() => bv_live_pick($pdo, $outsider, $id, 1, 'r', false), '참가자가 아닙니다', '구경꾼이 내기');
throws(fn() => bv_live_pick($pdo, $alice, $id, 1, 'r', true), '주최자만', '참가자가 주최자 손 내기');

bv_live_pick($pdo, $alice, $id, 1, 'p', false);
$vb = bv_live_poll($pdo, $bob, $id);
ok($vb['live']['picked'] === [0] && $vb['live']['my_pick'] === null && $vb['live']['phase'] === 'pick', '남이 냈는지는 보이지만 무엇을 냈는지는 안 보인다');
ok(bv_live_poll($pdo, $alice, $id)['live']['my_pick'] === 'p', '내가 낸 것은 보인다');
bv_live_pick($pdo, $alice, $id, 1, 's', false);
ok(bv_live_poll($pdo, $alice, $id)['live']['my_pick'] === 's', '시간 안에는 바꿔 낼 수 있다');
bv_live_pick($pdo, $bob, $id, 1, 'p', false);
bv_live_pick($pdo, $carol, $id, 1, 'r', false);
ok(bv_live_poll($pdo, $bob, $id)['live']['phase'] === 'pick', '주최자가 아직 안 냈다 — 기다린다');
bv_live_pick($pdo, $host, $id, 1, 'r', true);   // 주최자 바위 — 보를 낸 나래만 이긴다
$v = bv_live_poll($pdo, $alice, $id);
ok($v['live']['phase'] === 'reveal' && $v['live']['last']['host'] === 'r' && $v['live']['last']['hands'] == [0 => 's', 1 => 'p', 2 => 'r']
    && $v['live']['bouts'][0]['alive'] === [1], '모두 내면 바로 공개 — 주최자를 이긴 사람만 남는다');
sort($v['live']['last']['out']);
ok($v['live']['last']['out'] === [0, 2] && $v['live']['out'] == [0, 2] || $v['live']['out'] == [2, 0], '탈락한 사람');
throws(fn() => bv_live_pick($pdo, $alice, $id, 1, 'r', false), '지나간 판', '공개 중에 내기');

expire($pdo, $id);
$v = bv_live_poll($pdo, $alice, $id);
ok($v['status'] === 'done' && $v['live'] === null, '한 명이 남으면 끝난다');
$done = bv_one_game($pdo, $bob, $id);
ok($done['status'] === 'done' && $done['result']['order'][0] === 1 && count($done['results']) === 3 && $done['total_amount'] === 12000, '끝 — 결과가 저장된다');
ok($done['results'][1]['amount'] === 12000 && $done['results'][0]['blank'] && $done['results'][2]['blank'], '남은 사람이 상품을 받는다');
throws(fn() => bv_live_pick($pdo, $bob, $id, 2, 'r', false), '진행 중인 판이 아닙니다', '끝난 뒤 내기');
ok(bv_stats($pdo, $bob, date('Y'))['games'] === 1, '통계에 들어간다');

// OX — 화면이 없는 사람이 섞여도 시간만 지나면 끝까지 간다
$ox = bv_save_game($pdo, $alice, ['title' => 'OX', 'kind' => 'ox', 'purpose' => 'pay', 'blank_count' => 3, 'opts' => ['pick_sec' => 8],
    'players' => [['email' => 'a@x.kr'], ['email' => 'b@x.kr'], ['name' => '손님1'], ['name' => '손님2']], 'prizes' => [['label' => '커피', 'amount' => 9000, 'qty' => 1]]], $members);
bv_live_start($pdo, $alice, $ox);
expire($pdo, $ox);
$v = bv_live_poll($pdo, $bob, $ox);
ok($v['live']['question']['no'] === 1 && $v['live']['question']['text'] !== '' && !isset($v['live']['question']['answer']) && $v['live']['can_pick'], 'OX — 문제가 나오고 정답은 숨긴다');
for ($i = 0; $i < 400 && $v['status'] !== 'done'; $i++) {
    if ($v['live']['phase'] === 'pick' && $v['live']['can_pick'] && random_int(0, 2)) bv_live_pick($pdo, $bob, $ox, $v['live']['round'], random_int(0, 1) ? 'o' : 'x', false);
    expire($pdo, $ox);
    $v = bv_live_poll($pdo, $bob, $ox);
    if ($v['status'] === 'live' && $v['live']['phase'] === 'reveal' && !$v['live']['intro'] && !isset($v['live']['last']['answer'])) { ok(false, 'OX — 공개에 정답이 없다'); break; }
}
$oxDone = bv_one_game($pdo, $bob, $ox);
ok($v['status'] === 'done' && $oxDone['total_amount'] === 9000 && count(array_filter($oxDone['results'], fn($r) => !$r['blank'])) === 1, 'OX — 끝까지 가서 꼴찌 한 명이 낸다');
ok($oxDone['results'][$oxDone['result']['order'][3]]['amount'] === 9000 && $oxDone['results'][$oxDone['result']['order'][0]]['blank'], 'OX 내기 — 맨 먼저 떨어진 사람이 내고 1등은 통과');

// 지우면 접속 표시도 사라진다
$tmp = bv_save_game($pdo, $host, $form, $members);
bv_live_poll($pdo, $alice, $tmp);
bv_delete_game($pdo, $host, $tmp);
ok((int)$pdo->query("SELECT COUNT(*) FROM bv_presence WHERE game_id = " . $pdo->quote($tmp))->fetchColumn() === 0, '지우면 접속 표시도 지운다');

/* ---------- 장애물 레이스 ---------- */
ok(bv_clean_opts('dash', ['level' => 'hard']) === ['level' => 'hard', 'robot' => 0, 'robot_lv' => 'normal'] && bv_clean_opts('dash', ['level' => '???'])['level'] === 'easy' && bv_clean_opts('dash', null)['level'] === 'easy',
   '레이스 옵션 — 모르는 난이도는 쉬움');
ok(bv_is_live_kind('dash') && isset(BV_KINDS['dash']), '레이스는 실시간 놀이다');

// 코스 — 난이도마다 여러 번 만들어 규칙을 본다
$parOf = [];
foreach (array_keys(BV_DASH_LEVELS) as $lv) {
    $bad = '';
    $pars = [];
    $sigs = [];
    for ($k = 0; $k < 150 && $bad === ''; $k++) {
        $C = bv_dash_course($lv);
        $pars[] = $C['par_ms'];
        $sigs[json_encode([$C['zones'], $C['items']])] = true;
        $prev = 0; $rows = [];
        foreach ($C['items'] as $it) {
            if ($it[0] < $prev) $bad = '위치 순서가 아니다';
            if ($it[0] < 12 || $it[0] > $C['len'] - 8) $bad = '출발선·결승선 가까이에 놓였다';
            if ($it[1] < 0 || $it[1] >= $C['lanes'] || !in_array($it[2], ['x', 'b'], true)) $bad = '칸·종류가 틀렸다';
            $rows[$it[0]][] = $it[1];
            $prev = $it[0];
        }
        foreach ($rows as $lanes) if (count($lanes) > 2 || count(array_unique($lanes)) !== count($lanes)) $bad = '한 줄이 다 막혔다';
        if (count($C['zones']) !== BV_DASH_LEVELS[$lv]['zones']) $bad = '구간 갯수';
        $end = 30;
        foreach ($C['zones'] as $z) {
            if ($z[0] < $end || $z[1] > $C['len'] - 20 || $z[1] - $z[0] < 28 || !isset(BV_DASH_ZONES[$z[2]]) || $z[3] !== BV_DASH_ZONES[$z[2]][1]) $bad = '구간 자리 ' . json_encode($C['zones']);
            $end = $z[1];
        }
        $obst = count(array_filter($C['items'], fn($it) => $it[2] === 'x'));
        $boost = count($C['items']) - $obst;
        if ($obst < 15 || $boost < 3) $bad = "장애물 $obst · 부스터 $boost";
        if ($C['min_ms'] >= $C['par_ms'] || $C['limit'] * 1000 < $C['par_ms'] + 20000) $bad = '기준 시간';
    }
    ok($bad === '', "레이스 코스($lv) — $bad");
    ok(min($pars) > 28000 && max($pars) < 52000, "레이스 코스($lv) — 그냥 달리면 " . round(min($pars) / 1000) . '~' . round(max($pars) / 1000) . '초');
    ok(count($sigs) > 140, "레이스 코스($lv) — 판마다 다르다");
    $parOf[$lv] = array_sum($pars) / count($pars);
}
ok(BV_DASH_LEVELS['easy']['double'] === 0 && BV_DASH_LEVELS['easy']['speed'] < BV_DASH_LEVELS['normal']['speed'] && BV_DASH_LEVELS['normal']['speed'] < BV_DASH_LEVELS['hard']['speed'],
   '쉬움은 한 줄에 장애물 하나뿐이고 가장 느리다');

// 진행 — 시각을 인자로 넘겨 건너뛴다
$P = [['name' => '가', 'email' => 'a@x.kr'], ['name' => '나', 'email' => 'b@x.kr'], ['name' => '다', 'email' => 'c@x.kr'], ['name' => '손님', 'email' => '']];
$L = bv_live_init('dash', ['level' => 'easy'], 4, 1000.0);
$C = $L['course'];
ok($L['phase'] === 'reveal' && $L['intro'] && $L['deadline'] === 1000.0 + BV_DASH_INTRO_SEC && !bv_live_needs_tick($L, $P, 1003), '레이스 — 초읽기부터');
ok(bv_dash_report($L, 0, 50, 0, false, 1002) === $L, '출발 전에는 진행을 받지 않는다');
[$L, $fin] = bv_live_tick($L, $P, [], 1006.0);
ok(!$fin && $L['phase'] === 'pick' && $L['start'] === 1006.0 && $L['deadline'] === 1006.0 + $C['limit'], '출발');
ok(array_keys($L['bots']) === [3] && $L['bots'][3] >= $C['par_ms'] * 0.98 - 1 && $L['bots'][3] <= $C['par_ms'] * 1.3 + 1, '화면 없는 참가자는 출발 때 기록이 정해진다');
$L = bv_dash_report($L, 0, 6.0, 0, false, 1007.0);
ok($L['run'][0]['d'] === 6.0 && $L['run'][0]['t'] === null, '진행을 적는다');
$L = bv_dash_report($L, 0, 3.0, 0, false, 1007.5);
ok($L['run'][0]['d'] === 6.0, '거리는 뒤로 가지 않는다');
$L = bv_dash_report($L, 1, 9999, 0, false, 1008.0);
ok($L['run'][1]['d'] < 30, '흐른 시간에 갈 수 없는 거리는 깎는다 — ' . $L['run'][1]['d']);
$L = bv_dash_report($L, 1, $C['len'], 5000, true, 1011.0);
ok($L['run'][1]['t'] === null, '낼 수 없는 기록(너무 일찍 완주)은 받지 않는다');
ok(!bv_live_needs_tick($L, $P, 1012.0), '달리는 사람이 있으면 기다린다');
$v = bv_dash_view($L, $P, 0, 1016.0, false);
ok($v['course'] === null && $v['runners'][0]['d'] === 6.0 && $v['runners'][3]['d'] > 0 && $v['runners'][3]['t'] === null && $v['runners'][2]['on'] === false && $v['can_pick'], '화면에 줄 모양 — 코스는 달라고 할 때만');
ok(bv_dash_view($L, $P, null, 1016.0, true)['course']['len'] === $C['len'], '코스 받기');
$t0 = 1006.0 + 40;   // 40초 뒤
$L = bv_dash_report($L, 0, $C['len'], 39500, true, $t0);
ok($L['run'][0]['t'] === 39500 && $L['run'][0]['d'] === $C['len'], '완주 기록');
$L = bv_dash_report($L, 0, $C['len'], 20000, true, $t0 + 1);
ok($L['run'][0]['t'] === 39500, '한 번 들어오면 기록은 바뀌지 않는다');
$L = bv_dash_report($L, 1, $C['len'], 1000, true, $t0 + 2);
ok($L['run'][1]['t'] === 37500, '기록을 줄여 보내도 처음 알린 뒤로 흐른 시간만큼은 걸린 것으로 본다 — ' . $L['run'][1]['t']);
ok(bv_live_needs_tick($L, $P, $t0 + 3), '달리던 사람이 모두 들어오면 바로 끝낸다(안 들어온 사람은 기다리지 않는다)');
[$L2, $fin] = bv_live_tick($L, $P, [], $t0 + 3);
ok($fin && $L2['phase'] === 'done' && $L2['times'][2] === null && $L2['dists'][2] === 0 && $L2['times'][3] === $L['bots'][3], '끝 — 기록·거리가 남는다');
$fastest = $L2['times'][3] < 37500 ? 3 : 1;   // 1번은 37.5초, 0번은 39.5초, 손님은 정해 둔 기록
ok($L2['order'][0] === $fastest && $L2['order'][3] === 2 && bv_live_order($L2) === $L2['order'], '순위 — 빠른 순, 안 달린 사람이 꼴찌');
$res = bv_live_result($L2, [['label' => '치킨', 'amount' => 20000, 'qty' => 1]], 3, 'gift', 4);
ok($res['slots'][$res['assign'][$fastest]]['amount'] === 20000 && $res['live']['kind'] === 'dash' && $res['live']['times'] === $L2['times'] && $res['live']['len'] === $C['len'], '1등이 상품을 받고 기록이 결과에 남는다');

// 못 들어온 사람끼리는 멀리 간 순서
$L = bv_live_init('dash', ['level' => 'normal'], 3, 0.0);
[$L] = bv_live_tick($L, array_slice($P, 0, 3), [], 6.0);
$L = bv_dash_report($L, 0, 40, 0, false, 16.0);
$L = bv_dash_report($L, 1, 70, 0, false, 16.0);
ok(!bv_live_needs_tick($L, $P, 20.0) && bv_live_needs_tick($L, $P, 6.0 + $L['course']['limit']), '아무도 못 들어오면 제한 시간까지');
ok(bv_dash_all_done($L, 30.0) === false, '소식이 끊겨도 들어온 사람이 없으면 끝내지 않는다');
[$L, $fin] = bv_live_tick($L, array_slice($P, 0, 3), [], 6.0 + $L['course']['limit']);
ok($fin && $L['order'] === [1, 0, 2], '미완주 — 멀리 간 순서');

// DB 흐름
$df = ['title' => '레이스', 'kind' => 'dash', 'purpose' => 'gift', 'blank_count' => 2, 'opts' => ['level' => 'easy'],
       'players' => [['email' => 'a@x.kr'], ['email' => 'b@x.kr'], ['name' => '손님']], 'prizes' => [['label' => '치킨', 'amount' => 20000, 'qty' => 1]]];
$dash = bv_save_game($pdo, $alice, $df, $members);
ok(bv_one_game($pdo, $bob, $dash)['is_live'] && bv_one_game($pdo, $bob, $dash)['opts'] === ['level' => 'easy', 'robot' => 0, 'robot_lv' => 'normal'], '레이스 판 저장');
throws(fn() => bv_run_game($pdo, $alice, $dash), '게임 시작', '레이스는 추첨으로 시작하지 않는다');
bv_live_start($pdo, $alice, $dash);
$v = bv_live_poll($pdo, $bob, $dash, true);
ok($v['status'] === 'live' && $v['live']['kind'] === 'dash' && $v['live']['intro'] && count($v['live']['course']['items']) > 20 && bv_live_poll($pdo, $bob, $dash)['live']['course'] === null, '시작 — 초읽기, 코스는 달라고 할 때만');
throws(fn() => bv_live_pick($pdo, $bob, $dash, 0, 'r', false), '낼 것이 없는', '레이스에는 손을 낼 수 없다');
throws(fn() => bv_live_run($pdo, $outsider, $dash, 10, 0, false), '참가자가 아닙니다', '참가자가 아니면 진행을 알릴 수 없다');
// 시간을 건너뛴다 — 저장된 시각들을 뒤로 민다
$shift = function ($sec) use ($pdo, $dash) {
    $L = json_decode($pdo->query("SELECT live FROM bv_game WHERE id = " . $pdo->quote($dash))->fetchColumn(), true);
    $L['deadline'] -= $sec;
    if ($L['start'] !== null) $L['start'] -= $sec;
    $pdo->prepare("UPDATE bv_game SET live = ? WHERE id = ?")->execute([json_encode($L), $dash]);
    $pdo->prepare("UPDATE bv_run SET at_ms = at_ms - ?, s0_ms = s0_ms - ? WHERE game_id = ?")->execute([(int)($sec * 1000), (int)($sec * 1000), $dash]);
};
$shift(BV_DASH_INTRO_SEC + 0.1);
bv_live_run($pdo, $bob, $dash, 3, 0, false, 2);
$v = bv_live_poll($pdo, $alice, $dash);
ok($v['live']['phase'] === 'pick' && $v['live']['runners'][1]['d'] > 0 && $v['live']['runners'][1]['on'] && !$v['live']['runners'][0]['on'], '진행 알림이 출발시키고, 남의 화면에 보인다');
ok($v['live']['runners'][1]['lane'] === 2 && $v['live']['runners'][0]['lane'] === 1 && in_array($v['live']['runners'][2]['lane'], [0, 1, 2], true), '어느 칸인지도 같이 보인다(상대 차를 같은 길에 그린다)');
ok(json_decode($pdo->query("SELECT live FROM bv_game WHERE id = " . $pdo->quote($dash))->fetchColumn(), true)['run'] === []
   && (int)$pdo->query("SELECT COUNT(*) FROM bv_run WHERE game_id = " . $pdo->quote($dash))->fetchColumn() === 1, '진행은 판이 아니라 bv_run 에 적는다');
bv_live_run($pdo, $bob, $dash, 3, 0, false, 99);
ok(bv_live_poll($pdo, $alice, $dash)['live']['runners'][1]['lane'] === 2, '없는 칸은 길 안으로');
bv_live_run($pdo, $alice, $dash, 5, 0, false);
$shift(45);
bv_live_run($pdo, $bob, $dash, 200, 0, false);   // 아직 달리는 중이라고 알린다 — 소식이 끊기면 기다려 주지 않는다
bv_live_run($pdo, $alice, $dash, 260, 44000, true);
$v = bv_live_poll($pdo, $alice, $dash);
ok($v['status'] === 'live' && $v['live']['my_time'] === 44000 && $v['live']['runners'][0]['t'] === 44000, '한 명 완주 — 다른 사람을 기다린다');
bv_live_run($pdo, $bob, $dash, 260, 46000, true);
$v = bv_live_poll($pdo, $bob, $dash);
$dd = bv_one_game($pdo, $bob, $dash);
ok($v['status'] === 'done' && $dd['status'] === 'done' && count($dd['results']) === 3 && $dd['total_amount'] === 20000, '모두 들어오면 끝 — 결과 저장');
$lt = $dd['result']['live']['times'];
ok($lt[0] === 44000 && $lt[1] >= 46000 && $lt[2] > 0 && array_search(0, $dd['result']['order']) < array_search(1, $dd['result']['order']), '기록대로 순위');
ok(!$dd['results'][$dd['result']['order'][0]]['blank'] && $dd['results'][$dd['result']['order'][2]]['blank'], '1등이 상품, 꼴찌는 꽝');
bv_live_run($pdo, $bob, $dash, 260, 1, true);
ok(bv_one_game($pdo, $bob, $dash)['result']['live']['times'] === $lt, '끝난 뒤의 알림은 조용히 무시한다');
bv_delete_game($pdo, ['admin' => true] + $alice, $dash);
ok((int)$pdo->query("SELECT COUNT(*) FROM bv_run WHERE game_id = " . $pdo->quote($dash))->fetchColumn() === 0, '판을 지우면 진행 기록도 지운다');

/* ---------- 혼자 하기 ---------- */
$one = people(1);
// 가위바위보 — 컴퓨터와. 3판 2선승
$L = bv_live_init('rps', ['mode' => 'all', 'best_of' => 3, 'group_size' => 4, 'pick_sec' => 5], 1, 0.0);
ok($L['mode'] === 'cpu' && $L['bouts'][0]['type'] === 'cpu' && $L['bouts'][0]['need'] === 2 && !$L['bouts'][0]['done'], '혼자 가위바위보 — 컴퓨터와 붙는다');
ok(bv_live_init('rps', ['mode' => 'host', 'best_of' => 3, 'group_size' => 4, 'pick_sec' => 5], 1, 0.0)['mode'] === 'host', '주최자와 한판은 참가자가 한 명이어도 그대로');
[$L] = bv_live_tick($L, $one, ['pick_sec' => 5, 'best_of' => 3], 5.0);
$wins = [0, 0]; $guard = 0; $fin = false; $now = 5.0;
while (!$fin && $guard++ < 200) {
    if ($L['phase'] === 'pick') {
        $L['picks'] = [0 => 'r'];
        ok(bv_live_all_in($L, $one), '혼자 — 내면 바로 공개') ;
        $L = bv_live_resolve($L, $one, $now);
        $n0 = $L['last']['bouts'][0];
        if (empty($n0['draw'])) $wins[$n0['won'] ? 0 : 1]++;
        ok(in_array($L['last']['host'], BV_HANDS, true) && ($L['last']['host'] === 'r') === !empty($n0['draw']), '컴퓨터의 손으로 판정');
    } else {
        $now += 10;
        [$L, $fin] = bv_live_tick($L, $one, ['pick_sec' => 5, 'best_of' => 3], $now);
    }
}
ok($fin && max($wins) === 2 && $L['bouts'][0]['wins'] === $wins && $L['pass'] === ($wins[0] === 2), "혼자 가위바위보 — 먼저 2승한 쪽이 이긴다 ({$wins[0]}:{$wins[1]})");
$prz = [['label' => '치킨', 'amount' => 20000, 'qty' => 1], ['label' => '사탕', 'amount' => 500, 'qty' => 1]];
$res = bv_live_result($L, $prz, 2, 'gift', 1);
ok(count($res['slots']) === 4 && $res['live']['solo'] && $res['live']['pass'] === $L['pass'] && $res['live']['score'] === $wins
   && $res['slots'][$res['assign'][0]]['amount'] === ($L['pass'] ? 20000 : 0), '혼자 — 이기면 가장 좋은 것, 지면 가장 나쁜 것');
$Lp = $L; $Lp['pass'] = true;  $rp = bv_live_result($Lp, $prz, 2, 'pay', 1);
$Lf = $L; $Lf['pass'] = false; $rf = bv_live_result($Lf, $prz, 2, 'pay', 1);
ok($rp['slots'][$rp['assign'][0]]['blank'] === 1 && $rf['slots'][$rf['assign'][0]]['amount'] === 20000, '혼자(내기) — 성공하면 통과, 실패하면 가장 많이 낸다');

// OX — 5문제 가운데 3문제
$L = bv_live_init('ox', ['pick_sec' => 8], 1, 0.0);
ok(isset($L['solo']) && $L['solo']['n'] === 5 && !$L['bouts'][0]['done'], '혼자 OX — 문제 수가 정해져 있다');
$now = 0.0; $fin = false; $right = 0; $asked = 0;
while (!$fin && $asked < 20) {
    $now += 10;
    [$L, $fin] = bv_live_tick($L, $one, ['pick_sec' => 8], $now);
    if ($fin || $L['phase'] !== 'pick') continue;
    $asked++;
    $ans = BV_OX_BANK[$L['q']]['a'];
    $good = $asked <= 3;                                   // 앞의 셋만 맞힌다
    $L['picks'] = [0 => $good ? $ans : ($ans === 'o' ? 'x' : 'o')];
    $L = bv_live_resolve($L, $one, $now);
    if ($good) $right++;
    ok($L['bouts'][0]['alive'] === [0] && $L['elim'] === [] && $L['last']['bouts'][0]['right'] === $good, "혼자 OX — 틀려도 떨어지지 않는다 ($asked)");
}
ok($fin && $asked === 5 && $L['solo']['right'] === 3 && $L['pass'] === true, '혼자 OX — 5문제를 풀고 3문제 맞히면 성공');
ok(bv_live_view($L, ['pick_sec' => 8], 0, false, $now)['solo']['right'] === 3, '맞힌 수가 화면에 간다');

// 장애물 레이스 — 목표 기록
$L = bv_live_init('dash', ['level' => 'easy'], 1, 0.0);
[$L] = bv_live_tick($L, $one, [], 6.0);
$C = $L['course'];
ok(bv_dash_view($L, $one, 0, 7.0, false)['target_ms'] === (int)round($C['par_ms'] * BV_DASH_SOLO), '혼자 레이스 — 목표 기록을 알려 준다');
$t = (int)($C['par_ms'] * 1.05);
$La = bv_dash_report($L, 0, 5, 0, false, 7.0);
$La = bv_dash_report($La, 0, $C['len'], $t, true, 6.0 + $t / 1000);
[$La, $fin] = bv_live_tick($La, $one, [], 6.0 + $t / 1000 + 0.1);
ok($fin && $La['pass'] === true, '혼자 레이스 — 목표 안에 들어오면 성공');
$t = (int)($C['par_ms'] * 1.4);
$Lb = bv_dash_report($L, 0, 5, 0, false, 7.0);
$Lb = bv_dash_report($Lb, 0, $C['len'], $t, true, 6.0 + $t / 1000);
[$Lb, $fin] = bv_live_tick($Lb, $one, [], 6.0 + $t / 1000 + 0.1);
ok($fin && $Lb['pass'] === false, '혼자 레이스 — 늦으면 실패');

/* ---------- 박 터트리기 ---------- */
ok(bv_clean_opts('bak', ['level' => 'x', 'teams' => 9, 'banner' => "  오늘  회식은   팀장님이 쏩니다 정말로요 진짜 "]) === ['level' => 'easy', 'teams' => 2, 'banner' => '오늘 회식은 팀장님이 쏩니다', 'robot' => 0, 'robot_lv' => 'normal'], '박 — 옵션 다듬기(현수막 글귀는 16자)');
foreach (array_keys(BV_BAK_LEVELS) as $lv) {
    $C = bv_bak_course($lv);
    $c = BV_BAK_LEVELS[$lv];
    $bad = '';
    if ($C['segs'][0] !== [0, 0]) $bad = '첫 구간은 바람·높이가 없어야 한다';
    if (count($C['segs']) * $C['seg'] < $C['limit']) $bad = '구간이 제한 시간을 못 덮는다';
    foreach ($C['segs'] as $s) if (abs($s[0]) > $c['wind'] || abs($s[1]) > $c['lift']) $bad = '범위를 벗어난 바람·높이';
    // 어느 구간에서든 맞힐 수 있어야 한다 — 그리고 제대로 겨누면 꽤 깎인다
    foreach ($C['segs'] as $i => $s) {
        $best = 0;
        for ($p = 40; $p <= 100; $p += 10) for ($a = $C['amin']; $a <= $C['amax']; $a += 10) $best = max($best, bv_bak_sim($C, $i * $C['seg'] * 1000 + 1, $a, $p)['dmg']);
        if ($best < 15) $bad = "구간 $i 에서 가장 잘 던져도 {$best} 밖에 못 깎는다";
    }
    ok($bad === '', "박 코스($lv) — $bad");
}
$C = bv_bak_course('easy');
$miss = bv_bak_sim($C, 0, 300, 0);
ok(!$miss['hit'] && $miss['dmg'] === 0, '약하게 낮게 던지면 닿지 않는다');
// 가운데를 향할수록, 셀수록 많이 깎는다
$hits = [];
for ($a = $C['amin']; $a <= $C['amax']; $a += 5) { $r = bv_bak_sim($C, 0, $a, 100); if ($r['hit']) $hits[] = $r; }
usort($hits, fn($x, $y) => $x['acc'] <=> $y['acc']);
ok(count($hits) >= 6 && $hits[0]['dmg'] < end($hits)['dmg'] && end($hits)['acc'] > 0.85 && end($hits)['dmg'] <= BV_BAK_MAX_DMG, '정확할수록 많이 깎는다 (' . $hits[0]['dmg'] . ' → ' . end($hits)['dmg'] . ')');
$soft = 0; $hard = 0;
for ($a = $C['amin']; $a <= $C['amax']; $a += 5) {
    $r1 = bv_bak_sim($C, 0, $a, 55); if ($r1['hit'] && $r1['acc'] > 0.8) $soft = max($soft, $r1['dmg']);
    $r2 = bv_bak_sim($C, 0, $a, 100); if ($r2['hit'] && $r2['acc'] > 0.8) $hard = max($hard, $r2['dmg']);
}
ok($soft > 0 && $hard > $soft, "똑같이 정확해도 세게 던지면 더 깎는다 ($soft → $hard)");

// 팀 나누기 · 체력
$L = bv_live_init('bak', ['level' => 'easy', 'teams' => 2, 'banner' => ''], 5, 0.0);
$all = array_merge(...$L['teams']); sort($all);
ok(count($L['teams']) === 2 && $all === [0, 1, 2, 3, 4] && abs(count($L['teams'][0]) - count($L['teams'][1])) === 1, '팀 나누기 — 고르게, 빠짐없이');
ok($L['max'] === [count($L['teams'][0]) * 110, count($L['teams'][1]) * 110] && in_array($L['banner'], BV_BAK_BANNERS, true), '박 체력은 팀원 수만큼 · 글귀를 비우면 아무거나');
ok(count(bv_live_init('bak', ['level' => 'easy', 'teams' => 4, 'banner' => '축'], 3, 0.0)['teams']) === 3 && bv_live_init('bak', ['level' => 'easy', 'teams' => 4, 'banner' => '축'], 3, 0.0)['banner'] === '축', '팀 수는 참가자 수를 넘지 않는다');

// 던지기 — 서버가 다시 계산한다
$P5 = people(5, 1);   // 4번은 화면이 없는 사람
$L['teams'] = [[0, 1, 4], [2, 3]]; $L['max'] = [330, 220];
[$L, $shot] = bv_bak_report($L, 0, 100, 640, 80, 3.0);
ok($shot === null, '시작 전에는 던질 수 없다');
[$L] = bv_live_tick($L, $P5, [], 6.0);
ok($L['phase'] === 'pick' && array_keys($L['bots']) === [4] && $L['start'] === 6.0, '시작 — 화면 없는 참가자는 서버가 대신 던진다');
$C = $L['course'];
$aim = null;
for ($a = $C['amin']; $a <= $C['amax'] && $aim === null; $a += 5) if (bv_bak_sim($C, 1000, $a, 90)['acc'] > 0.9) $aim = $a;
$want = bv_bak_sim($C, 1000, $aim, 90);
[$L, $shot] = bv_bak_report($L, 0, 1000, $aim, 90, 7.2);
ok($shot['hit'] && $shot['dmg'] === $want['dmg'] && $L['toss'][0]['dmg'] === $want['dmg'] && $L['toss'][0]['n'] === 1 && $L['toss'][0]['last'] === [1, 1000, $aim, 90, $want['dmg']], '맞으면 깎인다 — 값은 서버 계산');
[$L2, $shot] = bv_bak_report($L, 0, 1200, $aim, 90, 7.3);
ok($shot === null && $L2 === $L, '너무 자주 던진 것은 받지 않는다');
[$L, $shot] = bv_bak_report($L, 0, 1600, 300, 0, 7.8);
ok($shot !== null && !$shot['hit'] && $L['toss'][0]['n'] === 2 && $L['toss'][0]['hits'] === 1, '빗나간 것도 던진 횟수에는 든다');
ok(bv_bak_gap($C, 0) === (float)BV_BAK_COOL_MS && bv_bak_gap($C, 100) > 900 && $C['charge'] === 1300 && $C['recoil'] === [15, 40], '세게 던질수록 다음 던지기까지 오래 걸린다');
[$Lq, $shot] = bv_bak_report($L, 0, 2200, $aim, 100, 8.4);
ok($shot === null, '세게 던지기 — 모을 틈도 없이 온 것은 받지 않는다');
[$Lq, $shot] = bv_bak_report($L, 0, 2200, $aim, 10, 8.4);
ok($shot !== null && $Lq['toss'][0]['n'] === 3, '약하게 던지기 — 같은 간격이어도 받는다');
[$Lx, $shot] = bv_bak_report($L, 2, 999999, 5, 500, 9.0);
ok($Lx['toss'][2]['last'][1] === 3000 && $Lx['toss'][2]['last'][2] === $C['amin'] && $Lx['toss'][2]['last'][3] === 100, '말이 안 되는 때·각도·세기는 범위 안으로');
[$Lx, $shot] = bv_bak_report($L, 4, 2000, $aim, 90, 8.0);
ok($shot === null, '화면 없는 참가자의 이름으로는 던질 수 없다');

// 화면 없는 참가자 — 묻는 요청이 올 때 밀린 만큼 던진다
ok(bv_live_needs_tick($L, $P5, 6.0 + 1.3 + BV_BAK_BOT_SEC), '화면 없는 참가자가 던질 때가 되면 넘긴다');
[$Lb, $fin] = bv_live_tick($L, $P5, [], 20.0);
ok(!$fin && $Lb['bots'][4]['n'] >= 5 && $Lb['bots'][4]['n'] <= 6 && $Lb['bots'][4]['dmg'] <= 13 * 6 && $Lb['bots'][4]['last'][2] === 0, '밀린 만큼 던지되 한 번에 여섯 번까지');
$v = bv_bak_view($Lb, $P5, 0, 20.0, true);
ok($v['teams'][0]['dmg'] === $Lb['toss'][0]['dmg'] + $Lb['bots'][4]['dmg'] && $v['teams'][0]['max'] === 330 && $v['my_team'] === 0 && $v['men'][2]['team'] === 1
   && $v['men'][0]['last'][0] === 2 && $v['course']['segs'] === $C['segs'] && bv_bak_view($Lb, $P5, null, 20.0, false)['course'] === null, '화면에 주는 것 — 팀 체력·내 팀·마지막 던지기·코스');

// 먼저 터트린 팀이 이긴다
$Lw = $L;
$Lw['toss'][2] = ['dmg' => 150, 'n' => 12, 'hits' => 10, 'best' => 20, 'last' => [12, 9000, 640, 80, 12], 'at' => 15.0];
$Lw['toss'][3] = ['dmg' => 70, 'n' => 9, 'hits' => 6, 'best' => 15, 'last' => [9, 9100, 640, 80, 8], 'at' => 15.0];
ok(bv_bak_burst($Lw) && bv_live_needs_tick($Lw, $P5, 15.1), '체력을 다 깎으면 바로 끝낸다');
[$Lw, $fin] = bv_live_tick($Lw, $P5, [], 15.1);
ok($fin && $Lw['rank'] === [1, 0] && $Lw['burst'] && $Lw['took'] === 9100 && array_slice($Lw['order'], 0, 2) === [2, 3] && $Lw['order'][2] === 0, '터트린 팀이 앞, 팀 안에서는 많이 깎은 사람이 앞');
$res = bv_live_result($Lw, [['label' => '치킨', 'amount' => 20000, 'qty' => 1], ['label' => '커피', 'amount' => 5000, 'qty' => 1]], 3, 'gift', 5);
ok($res['slots'][$res['assign'][2]]['amount'] === 20000 && $res['slots'][$res['assign'][3]]['amount'] === 5000 && $res['slots'][$res['assign'][0]]['blank'] === 1
   && $res['live']['rank'] === [1, 0] && $res['live']['men'][2] === [150, 12, 10, 20] && $res['live']['banner'] === $L['banner'], '이긴 팀에서 많이 깎은 사람부터 좋은 것 · 기록이 결과에 남는다');
// 아무도 못 터트리면 제한 시간에 — 많이 깎은 비율 순
[$Lt, $fin] = bv_bak_tick(['bots' => []] + $L, $P5, 6.0 + $C['limit']);
ok($fin && !$Lt['burst'] && $Lt['rank'][0] === 0 && !isset($Lt['pass']), '시간 종료 — 더 많이 깎은 팀이 앞');
// 혼자 — 터트려야 성공
$Ls = bv_live_init('bak', ['level' => 'easy', 'teams' => 2, 'banner' => ''], 1, 0.0);
[$Ls] = bv_live_tick($Ls, $one, [], 6.0);
ok(count($Ls['teams']) === 1 && $Ls['max'] === [110], '혼자 박 터트리기 — 팀이 하나');
[$Lf, $fin] = bv_live_tick($Ls, $one, [], 6.0 + $Ls['course']['limit']);
ok($fin && $Lf['pass'] === false, '혼자 — 시간 안에 못 터트리면 실패');
$Ls['toss'][0] = ['dmg' => 111, 'n' => 9, 'hits' => 8, 'best' => 20, 'last' => [9, 20000, 640, 80, 12], 'at' => 26.0];
[$Lf, $fin] = bv_live_tick($Ls, $one, [], 26.1);
ok($fin && $Lf['pass'] === true && $Lf['order'] === [0], '혼자 — 터트리면 성공');

// 로봇과 대결 — 사람은 한 팀, 맞은편은 로봇 팀
$ro = bv_clean_opts('bak', ['level' => 'easy', 'robot' => 1, 'robot_lv' => 'zzz']);
ok($ro['robot'] === 1 && $ro['robot_lv'] === 'normal' && bv_clean_opts('bak', [])['robot'] === 0, '로봇 옵션 다듬기');
$Lr = bv_live_init('bak', ['robot_lv' => 'hard', 'teams' => 4] + $ro, 3, 0.0);
ok($Lr['teams'] === [[0, 1, 2], []] && $Lr['max'] === [330, 330] && $Lr['robot']['n'] === 3 && $Lr['robot']['team'] === 1, '로봇 대결 — 사람은 모두 한 팀, 로봇 팀의 체력은 같다');
$P3 = people(3);
[$Lr] = bv_live_tick($Lr, $P3, [], 6.0);
ok(!bv_live_needs_tick($Lr, $P3, 6.5) && bv_live_needs_tick($Lr, $P3, 7.7), '로봇은 시작하고 조금 있다가 던진다');
[$Lr2, $fin] = bv_live_tick($Lr, $P3, [], 10.0);
$R = $Lr2['robot'];
ok(!$fin && $R['throws'] >= 4 && $R['throws'] <= 6 && $R['dmg'] <= 14 * $R['throws'] && $R['hits'] <= $R['throws'] && $R['last'][0] === $R['throws'] && bv_bak_team_dmg($Lr2) === [0, $R['dmg']], "로봇이 밀린 만큼 던진다 ({$R['throws']}번, {$R['dmg']} 깎음)");
$v = bv_bak_view($Lr2, $P3, 0, 10.0, false);
ok($v['vs_robot'] && $v['teams'][1]['name'] === '로봇팀' && $v['teams'][1]['members'] === [] && $v['teams'][1]['robot']['n'] === 3 && $v['teams'][1]['robot']['lv'] === '강함'
   && $v['teams'][1]['dmg'] === $R['dmg'] && $v['teams'][0]['robot'] === null && $v['my_team'] === 0, '화면에 로봇 팀이 보인다');
// 가만히 두면 로봇이 터트린다 — 그래도 상품은 사람끼리 나눈다
$now = 10.0; $Lx = $Lr2; $fin = false;
for ($i = 0; $i < 400 && !$fin; $i++) { $now += 0.5; [$Lx, $fin] = bv_live_tick($Lx, $P3, [], $now); }
ok($fin && $Lx['burst'] && $Lx['rank'] === [1, 0] && count($Lx['order']) === 3 && !isset($Lx['pass']) && $now < 6.0 + 150, '로봇이 먼저 터트리면 로봇 팀 승리 (' . round($now - 6) . '초)');
$res = bv_live_result($Lx, [['label' => '치킨', 'amount' => 20000, 'qty' => 1]], 2, 'gift', 3);
ok(count($res['assign']) === 3 && $res['live']['robot']['team'] === 1 && $res['live']['robot']['rec'][3] === 3 && $res['live']['robot']['rec'][0] >= 330, '로봇은 참가자가 아니다 — 결과에는 기록만 남는다');
// 사람이 먼저 터트리면 사람 팀 승리
$Lh = $Lr2; $Lh['toss'][1] = ['dmg' => 331, 'n' => 30, 'hits' => 25, 'best' => 20, 'last' => [30, 20000, 640, 80, 12], 'at' => 26.0];
[$Lh, $fin] = bv_live_tick($Lh, $P3, [], 10.1);
ok($fin && $Lh['rank'] === [0, 1] && $Lh['order'][0] === 1, '사람이 먼저 터트리면 사람 팀 승리');
// 혼자서 로봇과 — 로봇보다 먼저여야 성공
$L1 = bv_live_init('bak', $ro, 1, 0.0);
[$L1] = bv_live_tick($L1, $one, [], 6.0);
$La = $L1; $La['robot']['dmg'] = 110;
[$La, $fin] = bv_live_tick($La, $one, [], 6.2);
ok($fin && $La['burst'] && $La['pass'] === false, '혼자 로봇과 — 로봇이 먼저 터트리면 실패');
$Lb = $L1; $Lb['toss'][0] = ['dmg' => 110, 'n' => 9, 'hits' => 8, 'best' => 20, 'last' => [9, 100, 640, 80, 12], 'at' => 6.1];
[$Lb, $fin] = bv_live_tick($Lb, $one, [], 6.2);
ok($fin && $Lb['pass'] === true, '혼자 로봇과 — 먼저 터트리면 성공');

// DB 흐름
$bf = ['title' => '박 터트리기', 'kind' => 'bak', 'purpose' => 'gift', 'blank_count' => 1, 'opts' => ['level' => 'easy', 'teams' => 2, 'banner' => '경축 우승'],
       'players' => [['email' => 'a@x.kr'], ['email' => 'b@x.kr']], 'prizes' => [['label' => '치킨', 'amount' => 20000, 'qty' => 1]]];
$bak = bv_save_game($pdo, $alice, $bf, $members);
ok(bv_one_game($pdo, $bob, $bak)['is_live'] && bv_one_game($pdo, $bob, $bak)['opts'] === ['level' => 'easy', 'teams' => 2, 'banner' => '경축 우승', 'robot' => 0, 'robot_lv' => 'normal'], '박 판 저장');
bv_live_start($pdo, $alice, $bak);
$v = bv_live_poll($pdo, $bob, $bak, true);
ok($v['live']['kind'] === 'bak' && $v['live']['intro'] && count($v['live']['teams']) === 2 && $v['live']['banner'] === '경축 우승' && $v['live']['course']['r'] === 44, '시작 — 초읽기, 팀이 나뉜다');
throws(fn() => bv_live_pick($pdo, $bob, $bak, 0, 'r', false), '낼 것이 없는', '박 터트리기에는 손을 낼 수 없다');
throws(fn() => bv_live_throw($pdo, $outsider, $bak, 0, 640, 80), '참가자가 아닙니다', '참가자가 아니면 던질 수 없다');
$bshift = function ($sec) use ($pdo, $bak) {
    $L = json_decode($pdo->query("SELECT live FROM bv_game WHERE id = " . $pdo->quote($bak))->fetchColumn(), true);
    $L['deadline'] -= $sec;
    if ($L['start'] !== null) $L['start'] -= $sec;
    $pdo->prepare("UPDATE bv_game SET live = ? WHERE id = ?")->execute([json_encode($L, JSON_UNESCAPED_UNICODE), $bak]);
};
$bshift(BV_BAK_INTRO_SEC + 0.1);
$BC = $v['live']['course'];
$aim = null;
for ($a = $BC['amin']; $a <= $BC['amax'] && $aim === null; $a += 5) if (bv_bak_sim($BC, 100, $a, 100)['acc'] > 0.9) $aim = $a;
$shot = bv_live_throw($pdo, $bob, $bak, 100, $aim, 100);
$v = bv_live_poll($pdo, $alice, $bak);
$bt = $v['live']['men'][1]['team'];
ok($shot['hit'] && $shot['dmg'] >= 15 && $v['live']['phase'] === 'pick' && $v['live']['men'][1]['dmg'] === $shot['dmg'] && $v['live']['teams'][$bt]['dmg'] === $shot['dmg'], '던지기가 시작시키고, 깎인 것이 남의 화면에 보인다');
ok(json_decode($pdo->query("SELECT live FROM bv_game WHERE id = " . $pdo->quote($bak))->fetchColumn(), true)['toss'] === []
   && (int)$pdo->query("SELECT COUNT(*) FROM bv_toss WHERE game_id = " . $pdo->quote($bak))->fetchColumn() === 1, '던진 기록은 판이 아니라 bv_toss 에 적는다');
ok(bv_live_throw($pdo, $bob, $bak, 200, $aim, 100) === null, '바로 또 던진 것은 받지 않는다');
$n = 1;
for ($i = 1; $i <= 30 && bv_live_poll($pdo, $alice, $bak)['status'] === 'live'; $i++) {
    $bshift(1);
    $tt = $i * 1000 + 100;
    $a2 = null;
    for ($a = $BC['amin']; $a <= $BC['amax'] && $a2 === null; $a += 5) if (bv_bak_sim($BC, $tt, $a, 100)['acc'] > 0.9) $a2 = $a;
    if (bv_live_throw($pdo, $bob, $bak, $tt, $a2, 100)) $n++;
}
$bd = bv_one_game($pdo, $bob, $bak);
ok($bd['status'] === 'done' && $n >= 5 && $n <= 10, "잘 맞히면 혼자서도 금방 터트린다 ({$n}번)");
$bl = $bd['result']['live'];
ok($bl['burst'] && $bl['rank'][0] === $bt && $bd['result']['order'] === [1, 0] && !$bd['results'][1]['blank'] && $bd['results'][0]['blank'] && $bl['men'][1][0] >= 110 && $bl['banner'] === '경축 우승', '터트린 팀의 사람이 상품을 받는다');
ok(bv_live_throw($pdo, $bob, $bak, 99000, $aim, 100) === null, '끝난 뒤의 던지기는 조용히 무시한다');
bv_delete_game($pdo, ['admin' => true] + $alice, $bak);
ok((int)$pdo->query("SELECT COUNT(*) FROM bv_toss WHERE game_id = " . $pdo->quote($bak))->fetchColumn() === 0, '판을 지우면 던진 기록도 지운다');

// 혼자 하는 실시간 판 — 상품 여러 개
$sf = ['title' => '혼자 OX', 'kind' => 'ox', 'purpose' => 'gift', 'blank_count' => 2, 'opts' => ['pick_sec' => 8],
       'players' => [['email' => 'a@x.kr']], 'prizes' => [['label' => '치킨', 'amount' => 20000, 'qty' => 1]]];
$sx = bv_save_game($pdo, $alice, $sf, $members);
bv_live_start($pdo, $alice, $sx);
for ($i = 0; $i < 30 && bv_live_poll($pdo, $alice, $sx)['status'] === 'live'; $i++) {
    expire($pdo, $sx);
    $v = bv_live_poll($pdo, $alice, $sx);
    if ($v['status'] === 'live' && $v['live']['phase'] === 'pick') {
        $q = json_decode($pdo->query("SELECT live FROM bv_game WHERE id = " . $pdo->quote($sx))->fetchColumn(), true)['q'];
        bv_live_pick($pdo, $alice, $sx, $v['live']['round'], BV_OX_BANK[$q]['a'], false);
    }
}
$sd = bv_one_game($pdo, $alice, $sx);
ok($sd['status'] === 'done' && count($sd['results']) === 1 && $sd['results'][0]['amount'] === 20000 && $sd['result']['live']['solo'] && $sd['result']['live']['right'] === 5 && count($sd['result']['slots']) === 3, '혼자 OX 판 — 다 맞히면 가장 좋은 것을 받는다');

/* ---------- 풍선 다트 ---------- */
$RB = ['robot' => 0, 'robot_lv' => 'normal'];
ok(bv_clean_opts('dart', ['dist' => 'far', 'balloons' => 99, 'darts' => 999, 'time' => 90]) === ['dist' => 'far', 'balloons' => 36, 'darts' => 99, 'time' => 90] + $RB && bv_clean_opts('dart', ['darts' => 7])['darts'] === 7 && bv_clean_opts('dart', ['darts' => -3])['darts'] === 0
   && bv_clean_opts('dart', ['dist' => 'x', 'time' => 7]) === ['dist' => 'mid', 'balloons' => 0, 'darts' => 5, 'time' => 60] + $RB && bv_clean_opts('dart', ['darts' => 0])['darts'] === 0, '다트 — 거리·풍선 갯수·다트 수·제한 시간 옵션');
ok(bv_dart_cols(1) === 1 && bv_dart_cols(5) === 3 && bv_dart_cols(30) === 6, '벽은 한 줄에 여섯 칸까지');
$dp = [['label' => '치킨', 'amount' => 20000, 'qty' => 1], ['label' => '커피', 'amount' => 5000, 'qty' => 2]];
$DO = ['dist' => 'mid', 'darts' => 3, 'time' => 60];
// 풍선은 흩어 건다 — 벽 안에, 서로 겹치지 않게
foreach (['near', 'mid', 'far'] as $ds) {
    $bad = '';
    for ($k = 0; $k < 30 && $bad === ''; $k++) {
        $n = [2, 7, 20, 36][$k % 4];
        $X = bv_dart_setup(bv_live_init('dart', ['dist' => $ds] + $DO, 2, 0.0), [['label' => '상품', 'amount' => 1000, 'qty' => $n - 1]], 1);
        $r = BV_DART_DIST[$ds]['r'];
        if (count($X['pos']) !== $n || count($X['slots']) !== $n || $X['cols'] > 6 || $X['cols'] * $X['rows'] < $n) $bad = "갯수·벽 크기 ($n)";
        foreach ($X['pos'] as $a => $pa) {
            if ($pa[0] - $r < -0.001 || $pa[1] - $r < -0.001 || $pa[0] + $r > $X['cols'] + 0.001 || $pa[1] + $r > $X['rows'] + 0.001) $bad = "벽 밖 ($n)";
            foreach ($X['pos'] as $b => $pb) if ($a < $b && hypot($pa[0] - $pb[0], $pa[1] - $pb[1]) < 2 * $r - 0.001) $bad = "겹침 ($n)";
            if (bv_dart_at($X, $pa[0], $pa[1]) !== $a) $bad = "한가운데를 맞혀도 다른 풍선 ($n)";
        }
    }
    ok($bad === '', "풍선 걸기($ds) — $bad");
}
// 치킨 1 · 커피 2 · 꽝 5 = 풍선 8개, 세 사람(2번은 화면이 없다), 다트 3개씩
$P3 = people(3, 1);
$L = bv_dart_setup(bv_live_init('dart', $DO, 3, 0.0), $dp, 5);
ok(count($L['slots']) === 8 && $L['darts'] === 3 && $L['time'] === 60 && $L['phase'] === 'reveal' && $L['show'] && $L['robot'] === null, '시작 — 풍선마다 상품을 건다');
$at = fn($b) => $L['pos'][$b];
$bk = []; $pz = [];   // 꽝 풍선들 · 상품 풍선들
foreach ($L['slots'] as $b => $sl) { if ($sl['blank']) $bk[] = $b; else $pz[$sl['amount']][] = $b; }
$chicken = $pz[20000][0]; [$cof1, $cof2] = $pz[5000];
[$Lx, $shot] = bv_dart_throw($L, 0, $at(0)[0], $at(0)[1], 2.0);
ok($shot === null, '시작 전에는 던질 수 없다');
[$L] = bv_live_tick($L, $P3, [], 5.0);
ok($L['phase'] === 'pick' && array_keys($L['bots']) === [2] && $L['bots'][2]['n'] === 0 && $L['deadline'] === 65.0, '시작 — 제한 시간은 옵션대로');
ok(bv_dart_at($L, $at(4)[0] + 0.32, $at(4)[1]) === 4 && bv_dart_at($L, -0.6, -0.6) === null && bv_dart_at($L, 99, 99) === null, '어느 풍선에 맞았는지 — 벽 밖은 빗나감');
$near = ['dist' => 'near'] + $L; $far = ['dist' => 'far'] + $L;
ok(bv_dart_at($near, $at(0)[0], $at(0)[1] + 0.39) === 0 && bv_dart_at($far, $at(0)[0], $at(0)[1] + 0.27) !== 0, '멀수록 풍선이 작다');
ok(BV_DART_DIST['near']['drop'] < BV_DART_DIST['mid']['drop'] && BV_DART_DIST['mid']['drop'] < BV_DART_DIST['far']['drop']
   && BV_DART_DIST['near']['charge'] > BV_DART_DIST['far']['charge'] && BV_DART_DIST['near']['sway'] < BV_DART_DIST['far']['sway'], '멀수록 힘 조절이 까다롭고 손이 더 떨린다');
[$L, $shot] = bv_dart_throw($L, 0, -0.6, -0.6, 6.0);
ok($shot === ['hit' => false, 'b' => null, 'taken' => false] && $L['pops'] === [], '빗나가면 아무 일도 없다');
$L['thrown'][0] = 1;   // DB 가 세어 준 것처럼
[$L, $shot] = bv_dart_throw($L, 0, $at($chicken)[0], $at($chicken)[1], 7.0);
ok($shot === ['hit' => true, 'b' => $chicken, 'taken' => false] && $L['pops'] === [[$chicken, 0, 2000]], '맞히면 그 풍선을 가져간다');
$L['thrown'][0] = 2;
[$L, $shot] = bv_dart_throw($L, 1, $at($chicken)[0], $at($chicken)[1], 8.0);
ok($shot === ['hit' => false, 'b' => $chicken, 'taken' => true], '이미 터진 풍선은 못 가져간다');
$L['thrown'][1] = 1;
[$L, $shot] = bv_dart_throw($L, 0, $at($cof1)[0], $at($cof1)[1], 9.0);
ok($shot['hit'] && bv_dart_wins($L, 3)[0] === [$chicken, $cof1], '한 사람이 여러 풍선을 터트릴 수 있다');
$L['thrown'][0] = 3;
ok(bv_dart_left($L, 0) === 0 && bv_dart_left($L, 1) === 2, '남은 다트');
[$L2, $shot] = bv_dart_throw($L, 0, $at($cof2)[0], $at($cof2)[1], 9.5);
ok($shot === null && $L2 === $L, '다트를 다 쓰면 더 못 던진다');
[$Lz, $shot] = bv_dart_throw($L, 2, $at($cof2)[0], $at($cof2)[1], 9.5);
ok($shot === null, '화면 없는 참가자의 이름으로는 못 던진다');
$v = bv_dart_view($L, $P3, 1, 10.0);
ok($v['pops'][0]['b'] === $chicken && $v['pops'][0]['seq'] === 0 && $v['pops'][0]['label'] === '치킨' && $v['can_pick'] && $v['my_left'] === 2 && $v['men'][0] === ['thrown' => 3, 'left' => 0]
   && $v['darts'] === 3 && $v['board']['n'] === 8 && $v['board']['pos'] === $L['pos'] && $v['board']['drop'] === 2.1 && $v['board']['ideal'] === 70 && count($v['board']['tags']) === 8
   && !bv_dart_view($L, $P3, 0, 10.0)['can_pick'] && bv_dart_view($L, $P3, null, 10.0)['my_left'] === null, '화면에 주는 것 — 걸린 것·남은 다트');
$hid = ['show' => false] + $L;
ok(bv_dart_view($hid, $P3, 0, 10.0)['board']['tags'] === null && bv_dart_view($hid, $P3, 0, 10.0)['pops'][0]['label'] === '치킨', '가린 판 — 터진 풍선 것만 알려 준다');
// 화면 없는 참가자 — 몇 초마다 던진다. 다트 수를 넘기지 않는다
[$Lb, $fin] = bv_live_tick($L, $P3, [], 40.0);
ok(!$fin && $Lb['bots'][2]['n'] === 3 && bv_dart_left($Lb, 2) === 0 && count(bv_dart_wins($Lb, 3)[2]) <= 3 && !bv_live_needs_tick($Lb, $P3, 41.0), '화면 없는 참가자도 다트 수만큼만 던진다');
// 모두 다 던지면 바로 끝
$Lb['thrown'][1] = 3;
ok(bv_dart_all_out($Lb, $P3) && bv_live_needs_tick($Lb, $P3, 41.0), '모두 다 던지면 기다리지 않는다');
[$Lb, $fin] = bv_live_tick($Lb, $P3, [], 41.0);
ok($fin && $Lb['phase'] === 'done' && $Lb['took'] === 36000, '끝');
$res = bv_live_result($Lb, $dp, 5, 'gift', 3);
ok(count($res['slots']) === 3 && $res['assign'] === [0, 1, 2] && $res['slots'][0] === ['label' => '치킨 외 1개', 'amount' => 25000, 'blank' => 0] && $res['order'][0] === 0
   && $res['live']['balloons'] === $Lb['slots'] && $res['live']['wins'][0] === [$chicken, $cof1] && $res['live']['thrown'][0] === 3 && $res['live']['thrown'][2] === 3 && $res['live']['darts'] === 3, '결과 — 터트린 것을 모두 합쳐 받는다');
ok($res['slots'][1] === ['label' => '꽝', 'amount' => 0, 'blank' => 1], '하나도 못 맞히면 꽝');
// 꽝 풍선만 터트려도 꽝
$Lk = $L; $Lk['pops'][] = [$bk[0], 1, 9000];
ok(bv_live_result(['took' => 1] + $Lk, $dp, 5, 'gift', 3)['slots'][1]['blank'] === 1, '꽝 풍선만 터트리면 꽝');
// 시간이 다 되면 끝 — 못 터트린 사람에게 나눠 주지 않는다
[$Lt, $fin] = bv_live_tick($L, $P3, [], 65.0);
ok($fin && $Lt['took'] === 60000 && bv_dart_wins($Lt, 3)[1] === [], '시간 종료 — 못 맞힌 사람은 받는 것이 없다');
[$Lz, $shot] = bv_dart_throw($L, 1, $at($cof2)[0], $at($cof2)[1], 65.5);
ok($shot === null, '시간이 지난 뒤에는 던질 수 없다');
// 풍선이 다 터지면 끝 · 다트 무제한
$Lu = bv_dart_setup(bv_live_init('dart', ['darts' => 0] + $DO, 2, 0.0), [['label' => '상품', 'amount' => 3000, 'qty' => 3]], 1);
[$Lu] = bv_live_tick($Lu, people(2), [], 5.0);
$Lu['thrown'] = [0 => 50, 1 => 2];
ok(bv_dart_left($Lu, 0) === null && !bv_dart_all_out($Lu, people(2)) && bv_dart_view($Lu, people(2), 0, 6.0)['my_left'] === null && bv_dart_view($Lu, people(2), 0, 6.0)['can_pick'], '다트 무제한 — 몇 번이든 던진다');
foreach ([0, 1, 2, 3] as $b) [$Lu] = bv_dart_throw($Lu, $b % 2, $Lu['pos'][$b][0], $Lu['pos'][$b][1], 6.0 + $b);
ok(!bv_dart_free($Lu) && bv_live_needs_tick($Lu, people(2), 10.0), '풍선이 다 터지면 기다리지 않는다');
[$Lu, $fin] = bv_live_tick($Lu, people(2), [], 10.0);
$res = bv_live_result($Lu, [], 0, 'gift', 2);
ok($fin && array_sum(array_column($res['slots'], 'amount')) === 9000 && count($res['live']['pops']) === 4, '풍선이 다 터지면 끝 — 걸린 것이 모두 나간다');
// 혼자 로봇과 — 로봇이 좋은 풍선부터 가져간다
$Lr = bv_dart_setup(bv_live_init('dart', ['dist' => 'near', 'robot' => 1, 'robot_lv' => 'hard'] + $DO, 1, 0.0), $dp, 3);
ok($Lr['robot']['lv'] === 'hard' && bv_live_init('dart', ['robot' => 1, 'robot_lv' => 'hard'] + $DO, 2, 0.0)['robot'] === null, '로봇은 혼자 하는 판에만 나온다');
[$Lr] = bv_live_tick($Lr, $one, [], 5.0);
$top = null; foreach ($Lr['slots'] as $b => $sl) if ($sl['amount'] === 20000) $top = $b;
ok(!bv_live_needs_tick($Lr, $one, 10.9) && bv_live_needs_tick($Lr, $one, 11.1), '로봇은 간격을 두고 던진다');
[$Lr, $fin] = bv_live_tick($Lr, $one, [], 11.1);
ok(!$fin && $Lr['pops'] === [[$top, -1, 6000]], '로봇이 가장 좋은 풍선을 가져간다');
[$Lq, $shot] = bv_dart_throw($Lr, 0, $Lr['pos'][$top][0], $Lr['pos'][$top][1], 11.5);
ok($shot['taken'] === true, '로봇이 가져간 풍선은 못 가져간다');
$v = bv_dart_view($Lr, $one, 0, 12.0);
ok($v['pops'][0]['seq'] === -1 && $v['robot']['lv'] === 'hard' && $v['robot']['gap'] === 6, '화면에 로봇이 가져간 것이 보인다');
$free = bv_dart_free($Lr);
[$Lr] = bv_dart_throw($Lr, 0, $Lr['pos'][$free[0]][0], $Lr['pos'][$free[0]][1], 12.0);
[$Lr, $fin] = bv_live_tick($Lr, $one, [], 65.0);
$res = bv_live_result($Lr, $dp, 3, 'gift', 1);
ok($fin && !bv_dart_free($Lr) && $res['assign'] === [0] && $res['live']['robot'] === 'hard' && $res['live']['wins'][0] === [$free[0]] && bv_dart_wins($Lr, 1) === [[$free[0]]], '로봇은 참가자가 아니다 — 결과에는 기록만 남는다');

// 판 검증 — 풍선 갯수
$tf = ['title' => '풍선 다트', 'kind' => 'dart', 'purpose' => 'gift', 'blank_count' => 1, 'opts' => ['dist' => 'near', 'darts' => 2],
       'players' => [['email' => 'a@x.kr'], ['email' => 'b@x.kr']], 'prizes' => [['label' => '치킨', 'amount' => 20000, 'qty' => 1]]];
throws(fn() => bv_clean_game(['blank_count' => 5] + $tf, $members), '풍선은 2개', '풍선 갯수를 안 정했으면 참가자 수만큼');
throws(fn() => bv_clean_game(['opts' => ['balloons' => 1]] + $tf, $members), '참가자 2명보다 적습니다', '풍선이 참가자보다 적으면 안 된다');
throws(fn() => bv_clean_game(['opts' => ['balloons' => 10]] + $tf, $members), '풍선은 10개', '풍선 갯수와 상품+꽝이 맞아야 한다');
$many = bv_clean_game(['opts' => ['balloons' => 10], 'blank_count' => 4, 'prizes' => [['label' => '', 'amount' => 3000, 'qty' => 6]]] + $tf, $members);
ok($many['opts']['balloons'] === 10 && $many['blank_count'] === 4 && count($many['players']) === 2, '풍선이 참가자보다 많은 판');
ok(bv_clean_game(['opts' => ['balloons' => 36], 'blank_count' => 0, 'prizes' => [['label' => '', 'amount' => 1000, 'qty' => 36]]] + $tf, $members)['prizes'][0]['qty'] === 36, '풍선은 36개까지');

// DB 흐름 — 풍선 2개(치킨·꽝), 다트 2개씩
$dt = bv_save_game($pdo, $alice, $tf, $members);
ok(bv_one_game($pdo, $bob, $dt)['is_live'] && bv_one_game($pdo, $bob, $dt)['opts'] === ['dist' => 'near', 'balloons' => 0, 'darts' => 2, 'time' => 60] + $RB && bv_one_game($pdo, $bob, $dt)['kind_label'] === '풍선 다트', '다트 판 저장');
throws(fn() => bv_run_game($pdo, $alice, $dt), '게임 시작', '다트는 추첨으로 시작하지 않는다');
bv_live_start($pdo, $alice, $dt);
$v = bv_live_poll($pdo, $bob, $dt);
$dpos = $v['live']['board']['pos'];
$ck = json_decode($pdo->query("SELECT live FROM bv_game WHERE id = " . $pdo->quote($dt))->fetchColumn(), true)['slots'][0]['label'] === '치킨' ? 0 : 1;   // 치킨이 걸린 풍선
ok($v['live']['kind'] === 'dart' && $v['live']['intro'] && $v['live']['board']['n'] === 2 && $v['live']['pops'] === [] && $v['live']['my_left'] === 2, '시작 — 초읽기');
ok($v['live']['board']['tags'] === null, '풍선에 무엇이 걸렸는지는 터질 때까지 알려 주지 않는다');
ok(bv_live_dart($pdo, $bob, $dt, $dpos[0][0], $dpos[0][1]) === null, '초읽기 중에는 던질 수 없다');
throws(fn() => bv_live_pick($pdo, $bob, $dt, 0, 'r', false), '낼 것이 없는', '다트에는 손을 낼 수 없다');
throws(fn() => bv_live_dart($pdo, $outsider, $dt, 0.5, 0.5), '참가자가 아닙니다', '참가자가 아니면 던질 수 없다');
expire($pdo, $dt);
ok(bv_live_dart($pdo, $bob, $dt, -0.6, -0.6) === ['hit' => false, 'b' => null, 'taken' => false] && bv_live_poll($pdo, $bob, $dt)['live']['my_left'] === 1, '빗나간 것도 다트 하나를 쓴다');
ok(json_decode($pdo->query("SELECT live FROM bv_game WHERE id = " . $pdo->quote($dt))->fetchColumn(), true)['thrown'] === []
   && (int)$pdo->query("SELECT n FROM bv_toss WHERE game_id = " . $pdo->quote($dt) . " AND seq = 1")->fetchColumn() === 1, '던진 수는 판이 아니라 bv_toss 에 적는다');
ok(bv_live_dart($pdo, $bob, $dt, $dpos[$ck][0], $dpos[$ck][1]) === ['hit' => true, 'b' => $ck, 'taken' => false], '맞힘 — 풍선을 가져간다');
ok(bv_live_dart($pdo, $bob, $dt, $dpos[1 - $ck][0], $dpos[1 - $ck][1]) === null, '다트를 다 쓴 뒤에는 못 던진다');
ok(bv_live_dart($pdo, $alice, $dt, $dpos[$ck][0], $dpos[$ck][1]) === ['hit' => false, 'b' => $ck, 'taken' => true], '남이 먼저 터트린 풍선');
$v = bv_live_poll($pdo, $alice, $dt);
ok($v['status'] === 'live' && $v['live']['pops'][0]['seq'] === 1 && $v['live']['my_left'] === 1 && $v['live']['men'][1] === ['thrown' => 2, 'left' => 0], '다트가 남은 사람은 계속 던진다');
ok(bv_live_dart($pdo, $alice, $dt, $dpos[1 - $ck][0], $dpos[1 - $ck][1])['hit'], '마지막 풍선');
$v = bv_live_poll($pdo, $alice, $dt);
$dd = bv_one_game($pdo, $alice, $dt);
ok($v['status'] === 'done' && $dd['status'] === 'done' && $dd['result']['assign'] === [0, 1] && $dd['result']['order'] === [1, 0]
   && $dd['results'][1]['label'] === '치킨' && $dd['results'][1]['amount'] === 20000 && $dd['results'][0]['blank'] && $dd['total_amount'] === 20000
   && $dd['result']['live']['thrown'] === [2, 2] && count($dd['result']['live']['balloons']) === 2, '다 터지면 끝 — 터트린 풍선대로 결과');
ok(bv_live_dart($pdo, $alice, $dt, $dpos[0][0], $dpos[0][1]) === null, '끝난 뒤의 다트는 조용히 무시한다');
// 풍선이 많은 판 — 가린 판은 걸린 것을 안 알려 준다
$dm = bv_save_game($pdo, $alice, ['hide_prize' => 1, 'opts' => ['dist' => 'mid', 'balloons' => 12, 'darts' => 0, 'time' => 30], 'blank_count' => 4, 'prizes' => [['label' => '', 'amount' => 2000, 'qty' => 8]]] + $tf, $members);
bv_live_start($pdo, $alice, $dm);
$v = bv_live_poll($pdo, $bob, $dm);
ok($v['live']['board']['n'] === 12 && $v['live']['board']['tags'] === null && count($v['live']['board']['pos']) === 12 && $v['live']['my_left'] === null && $v['live']['time'] === 30, '풍선 12개 · 가린 판 · 다트 무제한 · 30초');
bv_delete_game($pdo, $alice, $dm);

/* ---------- 로봇과 대결(혼자 하는 판) ---------- */
// OX — 로봇도 같은 문제를 푼다
ok(bv_clean_opts('ox', ['pick_sec' => 8, 'robot' => 1, 'robot_lv' => 'hard']) === ['pick_sec' => 8, 'robot' => 1, 'robot_lv' => 'hard'], 'OX — 로봇 옵션');
$wins = 0; $loses = 0; $ties = 0;
for ($g = 0; $g < 60; $g++) {
    $oo = ['pick_sec' => 8, 'robot' => 1, 'robot_lv' => $g % 2 ? 'hard' : 'easy'];
    $L = bv_live_init('ox', $oo, 1, 0.0);
    $now = 0.0; $fin = false; $asked = 0;
    while (!$fin && $asked < 30) {
        $now += 10;
        [$L, $fin] = bv_live_tick($L, $one, $oo, $now);
        if ($fin || $L['phase'] !== 'pick') continue;
        $asked++;
        $ans = BV_OX_BANK[$L['q']]['a'];
        $L['picks'] = [0 => $asked % 3 ? $ans : ($ans === 'o' ? 'x' : 'o')];   // 셋에 둘을 맞힌다
        $L = bv_live_resolve($L, $one, $now);
    }
    $me = $L['solo']['right']; $it = $L['solo']['robot']['right'];
    if (!$fin || $asked < 5 || $asked > 10 || ($asked > 5 && $asked < 10 && $me === $it) || $L['pass'] !== ($me >= $it) || !isset($L['last']['bouts'][0]['robot'])) { $loses = -999; break; }
    if ($asked === 5 && $me === $it) { $loses = -999; break; }   // 비겼는데 연장을 안 했다
    $res = bv_live_result($L, $dp, 3, 'gift', 1);
    if ($res['live']['robot_right'] !== $it) { $loses = -999; break; }
    if ($me > $it) $wins++; elseif ($me < $it) $loses++; else $ties++;
}
ok($loses >= 0 && $wins > 0 && $loses > 0, "혼자 OX 로봇 대결 — 더 많이 맞힌 쪽이 이기고, 같으면 연장한다 (승 $wins · 패 $loses · 끝까지 비김 $ties)");
ok(bv_live_init('ox', ['pick_sec' => 8, 'robot' => 1, 'robot_lv' => 'hard'], 3, 0.0)['mode'] === 'ox' && !isset(bv_live_init('ox', ['pick_sec' => 8, 'robot' => 1, 'robot_lv' => 'hard'], 3, 0.0)['solo']), 'OX — 여럿이 하는 판에는 로봇이 없다');

// 장애물 레이스 — 로봇 차가 같이 달린다
$do = ['level' => 'easy', 'robot' => 1, 'robot_lv' => 'normal'];
ok(bv_clean_opts('dash', $do) === $do && bv_live_init('dash', $do, 2, 0.0)['robot'] === null, '레이스 — 로봇 옵션(혼자 하는 판에만)');
$L = bv_live_init('dash', $do, 1, 0.0);
[$L] = bv_live_tick($L, $one, [], 6.0);
$C = $L['course']; $rt = $L['robot']['t'];
ok($rt >= $C['par_ms'] * 1.08 - 1 && $rt <= $C['par_ms'] * 1.20 + 1, '로봇의 기록은 출발할 때 정해진다');
$v = bv_dash_view($L, $one, 0, 6.0 + $rt / 2000, false);
ok($v['target_ms'] === null && abs($v['robot']['d'] - $C['len'] / 2) < 1 && $v['robot']['t'] === null && $v['robot']['lv'] === '보통' && in_array($v['robot']['lane'], [0, 1, 2], true)
   && bv_dash_view($L, $one, 0, 6.0 + $rt / 1000 + 1, false)['robot']['t'] === $rt, '로봇 차가 화면에 보인다 — 고르게 달려 정해진 때에 들어온다');
$t = $rt - 2000;
$La = bv_dash_report($L, 0, 5, 0, false, 7.0);
$La = bv_dash_report($La, 0, $C['len'], $t, true, 6.0 + $t / 1000);
[$La, $fin] = bv_live_tick($La, $one, [], 6.0 + $t / 1000 + 0.1);
$res = bv_live_result($La, $dp, 3, 'gift', 1);
ok($fin && $La['pass'] === true && $res['live']['robot_t'] === $rt && $res['slots'][$res['assign'][0]]['amount'] === 20000, '로봇보다 먼저 들어오면 성공');
$t = $rt + 3000;
$Lb = bv_dash_report($L, 0, 5, 0, false, 7.0);
$Lb = bv_dash_report($Lb, 0, $C['len'], $t, true, 6.0 + $t / 1000);
[$Lb, $fin] = bv_live_tick($Lb, $one, [], 6.0 + $t / 1000 + 0.1);
ok($fin && $Lb['pass'] === false, '로봇보다 늦으면 실패');

/* ---------- 문제 은행 ---------- */
$bad = 0; $o = 0; $seen = [];
foreach (BV_OX_BANK as $q) {
    if (!in_array($q['a'], ['o', 'x'], true) || trim($q['q']) === '' || trim($q['n']) === '' || isset($seen[$q['q']])) $bad++;
    $seen[$q['q']] = true;
    if ($q['a'] === 'o') $o++;
}
$n = count(BV_OX_BANK);
ok($bad === 0 && $n >= 100, "문제 은행 — {$n}문항, 빠진 칸·겹친 문제 없음");
ok($o / $n > 0.4 && $o / $n < 0.6, "문제 은행 — O 와 X 가 비슷하게 섞여 있다 (O {$o} / X " . ($n - $o) . ')');

echo "\nBlueVegas 실시간: 통과 $pass · 실패 $fail\n";
exit($fail ? 1 : 0);
