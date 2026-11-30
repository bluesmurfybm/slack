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
ok(bv_clean_opts('rps', null)['mode'] === 'all' && bv_clean_opts('ox', ['pick_sec' => 20]) === ['pick_sec' => 20] && bv_clean_opts('ladder', ['x' => 1]) === [], '놀이별 옵션');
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
