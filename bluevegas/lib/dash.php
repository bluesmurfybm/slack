<?php
/**
 * BlueVegas 장애물 레이스 — 실시간 놀이의 하나(lib/live.php 가 부른다).
 *
 *  가위바위보·OX 와 달리 '판'이 없다. 모두 같은 코스를 각자 화면에서 한 번 달리고, 들어온 시간으로 순위를 매긴다.
 *
 *      lobby(판 status=ready) → [시작] → reveal+intro(카운트다운) → pick(달리는 중) → done
 *
 *  코스는 시작할 때 서버가 한 번 만든다(bv_dash_course) — 장애물·부스터 자리와 난이도 구간이 판마다 다르다.
 *  달리는 것 자체는 화면(static/dash.js)이 한다. 화면은 0.5초마다 어디까지 갔는지·어느 칸인지(live/run) 알리고,
 *  남의 화면은 그것으로 상대 차를 같은 길 위에 그린다. 진행은 판(bv_game.live)이 아니라 bv_run 에 한 사람 한 줄로
 *  적는다 — 여럿이 자주 적어도 판 한 줄을 두고 줄을 서지 않는다. 계산할 때만 읽어서 $L['run'] 에 얹는다(bv_dash_load).
 *  결승선을 넘으면 걸린 시간을 보낸다. 서버는 그 값이 말이 되는지만 본다:
 *    - 거리는 뒤로 가지 않고, 흐른 시간에 최고 속도로 갈 수 있는 만큼을 넘지 못한다
 *    - 기록은 코스에서 낼 수 있는 가장 빠른 시간보다 짧을 수 없고, 처음 알린 뒤로 실제 흐른 시간보다 (거의) 짧을 수 없다
 *      — 화면을 새로 고쳐 다시 달려도 시계는 처음부터 이어진다
 *
 *  화면이 없는 참가자(이메일 없음)는 출발할 때 서버가 기록을 정해 둔다(무난한 중간 기록).
 *  달리던 사람이 모두 들어오면(또는 소식이 끊기면) 제한 시간을 기다리지 않고 끝낸다.
 *  못 들어온 사람은 완주한 사람 뒤에, 멀리 간 순서로 선다.
 */

const BV_DASH_LANES     = 3;
const BV_DASH_INTRO_SEC = 6;      // 시작을 누른 뒤 출발까지
const BV_DASH_MIN_SEC   = 10;     // 출발하고 이만큼은 '다 들어왔다'로 끝내지 않는다(늦게 들어온 사람이 달리기 시작할 틈)
// 이만큼 소식이 없으면 그만둔 것으로 본다. 짧게 잡으면 안 된다 — 달리는 중인데 통신이 잠깐 막힌 사람을 나간 것으로 보고,
// 다른 사람이 들어온 순간 레이스를 끝내 버린다(그 사람은 자기 화면에서 완주하고도 '미완주'가 된다). 2026-12-02 에 6초에서 늘렸다.
const BV_DASH_STALE_SEC = 20;
const BV_DASH_STUN_RATE = 0.3;    // 부딪힌 동안의 속도 배율
const BV_DASH_BOOST     = [1.45, 1.6];   // 부스터 — 속도 배율, 지속 초

/**
 * 난이도. speed 는 1초에 가는 칸 수, len 은 코스 길이(칸), gap 은 장애물 줄 사이의 칸 수(최소·최대),
 * double 은 한 줄에 장애물이 둘 놓일 확률(%), stun 은 부딪혔을 때 느려지는 초, boost_every 는 몇 줄마다 부스터인지.
 * 어느 난이도든 40초 안팎이면 들어온다.
 */
const BV_DASH_LEVELS = [
    'easy'   => ['name' => '쉬움',   'speed' => 6.5,  'len' => 260, 'gap' => [5, 7], 'double' => 0,  'stun' => 0.5, 'boost_every' => 5, 'zones' => 2],
    'normal' => ['name' => '보통',   'speed' => 8.5,  'len' => 340, 'gap' => [4, 6], 'double' => 25, 'stun' => 0.7, 'boost_every' => 6, 'zones' => 3],
    'hard'   => ['name' => '어려움', 'speed' => 10.5, 'len' => 420, 'gap' => [4, 5], 'double' => 50, 'stun' => 0.9, 'boost_every' => 7, 'zones' => 3],
];

/** 난이도 구간 — 종류 => [이름, 속도 배율]. 어느 구간이 어디에 나올지는 판마다 다르다. */
const BV_DASH_ZONES = [
    'fast'  => ['고속 구간', 1.3],     // 빨라진다 — 장애물 사이는 조금 넓다
    'mud'   => ['진흙 구간', 0.75],    // 느려진다
    'dense' => ['장애물 밭', 1.0],     // 장애물이 촘촘하다
];

/** 코스를 만든다. 위치는 출발선에서부터 센 칸 수. */
function bv_dash_course($level) {
    $c   = BV_DASH_LEVELS[$level];
    $len = $c['len'];

    // 구간 — 출발 직후와 결승선 앞은 비워 두고, 그 사이를 고르게 나눠 칸마다 하나씩 아무 데나 놓는다
    $types = array_slice(bv_shuffle(array_keys(BV_DASH_ZONES)), 0, $c['zones']);
    $from  = 30;
    $room  = intdiv($len - 20 - $from, count($types));
    $zones = [];
    foreach ($types as $i => $t) {
        $zl = random_int(28, min(42, $room - 6));
        $z0 = $from + $i * $room + random_int(0, $room - $zl - 4);
        $zones[] = [$z0, $z0 + $zl, $t, BV_DASH_ZONES[$t][1]];
    }
    $zoneAt = function ($pos) use ($zones) {
        foreach ($zones as $z) if ($pos >= $z[0] && $pos < $z[1]) return $z[2];
        return '';
    };

    // 장애물(x)·부스터(b). 한 줄에 장애물은 많아야 둘 — 한 칸은 늘 비어 있다
    $items = [];
    $pos = 12;
    $row = 0;
    $rows = 0;          // 장애물이 놓인 줄 수
    $wide = false;      // 바로 앞줄에 장애물이 둘이었다 — 다음 줄은 한 칸 더 띄운다
    while (true) {
        $z = $zoneAt($pos);
        [$g0, $g1] = $c['gap'];
        if ($z === 'dense') { $g0 = max(3, $g0 - 2); $g1 = $g0 + 1; }
        if ($z === 'fast')  { $g0++; $g1++; }
        $pos += random_int($g0, $g1) + ($wide ? 1 : 0);
        $wide = false;
        if ($pos > $len - 8) break;
        $row++;
        if ($row % $c['boost_every'] === 0) {
            $items[] = [$pos, random_int(0, BV_DASH_LANES - 1), 'b'];
            continue;
        }
        $two = random_int(1, 100) <= $c['double'] + ($zoneAt($pos) === 'dense' ? 25 : 0);
        $lanes = bv_shuffle(range(0, BV_DASH_LANES - 1));
        $items[] = [$pos, $lanes[0], 'x'];
        if ($two) { $items[] = [$pos, $lanes[1], 'x']; $wide = true; }
        $rows++;
    }

    // 아무것도 안 부딪히고 부스터도 안 먹었을 때 걸리는 시간
    $par = 0.0;
    $at  = 0;
    $sorted = $zones;
    usort($sorted, fn($a, $b) => $a[0] <=> $b[0]);
    foreach ($sorted as $z) {
        $par += ($z[0] - $at) / $c['speed'] + ($z[1] - $z[0]) / ($c['speed'] * $z[3]);
        $at = $z[1];
    }
    $par += ($len - $at) / $c['speed'];

    return [
        'level' => $level, 'len' => $len, 'lanes' => BV_DASH_LANES, 'speed' => $c['speed'],
        'stun' => $c['stun'], 'stun_rate' => BV_DASH_STUN_RATE, 'boost' => BV_DASH_BOOST,
        'zones' => $sorted, 'items' => $items,
        'par_ms' => (int)round($par * 1000),
        'min_ms' => (int)round($par * 1000 / BV_DASH_BOOST[0] * 0.9),          // 이보다 빠를 수는 없다
        'limit'  => (int)ceil($par + $rows * $c['stun'] + 20),                  // 제한 시간(초) — 전부 부딪혀도 들어온다
    ];
}

function bv_dash_init(array $opts, $now, $playerCount = 0) {
    return [
        'v' => 1, 'kind' => 'dash', 'mode' => 'dash',
        'phase' => 'reveal', 'intro' => true, 'deadline' => $now + BV_DASH_INTRO_SEC,
        'round' => 0, 'stageNo' => 0, 'stage' => '장애물 레이스', 'bouts' => [], 'elim' => [],
        'course' => bv_dash_course($opts['level']),
        'start' => null,
        'run'  => [],     // 참가자 순번 => ['d' 간 거리, 'lane' 칸, 't' 기록(ms)|null, 'at' 마지막 소식, 's0' 처음 알린 때] — 저장은 bv_run
        'bots' => [],     // 화면이 없는 참가자 순번 => 기록(ms)
        // 로봇과 대결(혼자 하는 판) — 로봇 차가 같이 달린다. t 는 로봇의 기록(ms), 출발할 때 정한다
        'robot' => $playerCount === 1 && !empty($opts['robot']) ? ['lv' => $opts['robot_lv'], 't' => null] : null,
    ];
}

/** 달리던 사람이 모두 들어왔거나 소식이 끊겼는가 */
function bv_dash_all_done(array $L, $now) {
    if ($L['phase'] !== 'pick' || $now - $L['start'] < BV_DASH_MIN_SEC) return false;
    $in = 0;
    foreach ($L['run'] as $r) {
        if ($r['t'] !== null) { $in++; continue; }
        if ($now - $r['at'] <= BV_DASH_STALE_SEC) return false;
    }
    return $in > 0;
}

function bv_dash_needs_tick(array $L, $now) {
    if ($L['phase'] === 'done') return false;
    return $now >= $L['deadline'] || bv_dash_all_done($L, $now);
}

/** [새 상태, 끝났는가] */
function bv_dash_tick(array $L, array $players, $now) {
    if ($L['phase'] === 'reveal' && $now >= $L['deadline']) {   // 출발
        $L['phase'] = 'pick';
        $L['intro'] = false;
        $L['round'] = 1;
        $L['start'] = $now;
        $L['deadline'] = $now + $L['course']['limit'];
        foreach ($players as $s => $p) {
            if (($p['email'] ?? '') === '') $L['bots'][$s] = (int)round($L['course']['par_ms'] * random_int(98, 130) / 100);
        }
        if (!empty($L['robot'])) {
            [$lo, $hi] = BV_DASH_ROBOT[$L['robot']['lv']];
            $L['robot']['t'] = (int)round($L['course']['par_ms'] * random_int($lo, $hi) / 100);
        }
        return [$L, false];
    }
    if ($L['phase'] === 'pick' && ($now >= $L['deadline'] || bv_dash_all_done($L, $now))) {
        return [bv_dash_finish($L, $players), true];
    }
    return [$L, false];
}

/** 화면이 알려 온 진행을 적는다. 말이 안 되는 값은 되는 데까지만 받는다. */
function bv_dash_report(array $L, $seq, $dist, $ms, $done, $now, $lane = 1) {
    if ($L['phase'] !== 'pick') return $L;
    $C = $L['course'];
    $r = $L['run'][$seq] ?? ['d' => 0, 't' => null, 'at' => $now, 's0' => $now];
    $r['lane'] = max(0, min($C['lanes'] - 1, (int)$lane));
    if ($r['t'] !== null) return $L;   // 이미 들어왔다
    $elapsed = ($now - $L['start']) * 1000;
    $top  = $C['speed'] * 1.3 * $C['boost'][0];                       // 가장 빠른 구간에서 부스터까지 썼을 때
    $d    = max((float)$r['d'], min((float)$C['len'], max(0.0, (float)$dist), $elapsed / 1000 * $top + 2));
    $r['d']  = round($d, 1);
    $r['at'] = $now;
    if ($done && $d >= $C['len'] - 0.5 && $elapsed >= $C['min_ms']) {
        $lo = max($C['min_ms'], ($now - $r['s0']) * 1000 - 2500);
        $r['t'] = (int)round(max($lo, min((float)$ms, $elapsed + 1000)));
        $r['d'] = $C['len'];
    }
    $L['run'][$seq] = $r;
    return $L;
}

/** 순위를 정하고 끝낸다 — 완주한 사람은 빠른 순, 못 들어온 사람은 멀리 간 순. 같으면 추첨. */
function bv_dash_finish(array $L, array $players) {
    $len = $L['course']['len'];
    $times = [];
    $dists = [];
    foreach ($players as $s => $p) {
        if (isset($L['bots'][$s])) { $times[$s] = (int)$L['bots'][$s]; $dists[$s] = $len; continue; }
        $r = $L['run'][$s] ?? null;
        $times[$s] = $r ? $r['t'] : null;
        $dists[$s] = $r ? ($r['t'] !== null ? $len : $r['d']) : 0;
    }
    $luck  = array_flip(bv_shuffle(array_keys($players)));
    $order = array_keys($players);
    usort($order, function ($a, $b) use ($times, $dists, $luck) {
        $ka = [$times[$a] === null ? 1 : 0, $times[$a] ?? 0, -$dists[$a], $luck[$a]];
        $kb = [$times[$b] === null ? 1 : 0, $times[$b] ?? 0, -$dists[$b], $luck[$b]];
        return $ka <=> $kb;
    });
    $L['order'] = $order;
    $L['times'] = $times;
    $L['dists'] = $dists;
    // 혼자 하기 — 목표 기록 안에 들어왔는가
    if (count($players) === 1) {
        $L['pass'] = !empty($L['robot']) ? $times[0] !== null && $times[0] < $L['robot']['t']          // 로봇보다 먼저 들어왔는가
                                        : $times[0] !== null && $times[0] <= $L['course']['par_ms'] * BV_DASH_SOLO;
    }
    $L['phase'] = 'done';
    return $L;
}

/** 결과에 같이 남길 것 — 순위 화면이 기록을 보여 준다 */
function bv_dash_meta(array $L) {
    return ['level' => $L['course']['level'], 'len' => $L['course']['len'], 'times' => $L['times'], 'dists' => $L['dists'],
            'robot_t' => !empty($L['robot']) ? $L['robot']['t'] : null];
}

/** 화면에 줄 모양. 코스는 화면이 달라고 할 때만 싣는다(한 번 받으면 다시 안 받는다). */
function bv_dash_view(array $L, array $players, $mySeq, $now, $withCourse) {
    $C   = $L['course'];
    $run = $L['phase'] === 'pick';
    $el  = $run ? ($now - $L['start']) * 1000 : 0;
    $runners = [];
    foreach ($players as $s => $p) {
        if (($p['email'] ?? '') === '') {
            $t = $L['bots'][$s] ?? null;
            $in = $t !== null && $el >= $t;
            $d = $in ? $C['len'] : ($t ? round($C['len'] * $el / $t, 1) : 0);
            // 칸은 몇 칸마다 바꿔 탄다 — 거리로 정해 두어 어느 화면에서 봐도 같다
            $runners[] = ['d' => $d, 'lane' => (intdiv((int)$d, 9) * 7 + $s) % $C['lanes'], 't' => $in ? $t : null, 'on' => $run];
        } else {
            $r = $L['run'][$s] ?? null;
            $runners[] = ['d' => $r ? $r['d'] : 0, 'lane' => $r ? ($r['lane'] ?? 1) : 1, 't' => $r ? $r['t'] : null,
                          'on' => $r !== null && ($r['t'] !== null || $now - $r['at'] <= BV_DASH_STALE_SEC)];
        }
    }
    $mine = $mySeq !== null ? ($L['run'][$mySeq] ?? null) : null;
    $robot = null;   // 로봇 차 — 화면 없는 참가자와 같은 식으로, 정해 둔 기록에 맞춰 고르게 달린다
    if (!empty($L['robot'])) {
        $t  = $L['robot']['t'];
        $in = $t !== null && $el >= $t;
        $d  = $in ? $C['len'] : ($t ? round($C['len'] * $el / $t, 1) : 0);
        $robot = ['d' => $d, 'lane' => (intdiv((int)$d, 9) * 7 + 1) % $C['lanes'], 't' => $in ? $t : null, 'lv' => BV_BAK_ROBOT_LV[$L['robot']['lv']]['name']];
    }
    return [
        'kind' => 'dash', 'mode' => 'dash', 'phase' => $L['phase'], 'intro' => !empty($L['intro']),
        'round' => $L['round'], 'stage' => $L['stage'],
        'left_ms'  => (int)max(0, round(($L['deadline'] - $now) * 1000)),
        'total_ms' => (int)((!empty($L['intro']) ? BV_DASH_INTRO_SEC : $C['limit']) * 1000),
        'bouts' => [], 'out' => [], 'picked' => [], 'my_pick' => null,
        'can_pick' => $mySeq !== null,
        'host_picked' => false, 'my_host_pick' => null, 'can_host_pick' => false, 'last' => null, 'question' => null,
        'level' => $C['level'], 'len' => $C['len'], 'par_ms' => $C['par_ms'],
        'elapsed_ms' => (int)round($el),
        'runners' => $runners,
        'my_time' => $mine ? $mine['t'] : null,
        'target_ms' => count($players) === 1 && !$robot ? (int)round($C['par_ms'] * BV_DASH_SOLO) : null,   // 혼자 하기의 목표 기록
        'robot' => $robot,
        'course'  => $withCourse ? $C : null,
    ];
}

/* ================= DB ================= */

/** bv_run 에 적어 둔 진행을 읽어 $L['run'] 에 얹는다. $seq 를 주면 그 사람 것만. */
function bv_dash_load(PDO $pdo, $gameId, array $L, $seq = null) {
    $sql = "SELECT seq, d10, lane, t, at_ms, s0_ms FROM bv_run WHERE game_id = ?" . ($seq === null ? '' : ' AND seq = ?');
    $st  = $pdo->prepare($sql);
    $st->execute($seq === null ? [$gameId] : [$gameId, (int)$seq]);
    $L['run'] = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $L['run'][(int)$r['seq']] = ['d' => $r['d10'] / 10, 'lane' => (int)$r['lane'], 't' => $r['t'] === null ? null : (int)$r['t'],
                                     'at' => $r['at_ms'] / 1000, 's0' => $r['s0_ms'] / 1000];
    }
    return $L;
}

/** 판에 저장할 모양 — 진행(run)은 bv_run 에 있으므로 뺀다 */
function bv_dash_pack(array $L) {
    $L['run'] = [];
    return json_encode($L);
}

/**
 * 진행 알림(live/run) — 달리는 중인 참가자의 화면이 0.5초마다, 그리고 결승선을 넘을 때 부른다.
 * 판(bv_game)은 읽기만 하고 자기 줄(bv_run)만 쓴다. 한 사람의 줄은 그 사람만 쓰므로 잠그지 않는다.
 */
function bv_live_run(PDO $pdo, array $me, $id, $dist, $ms, $done, $lane = 1) {
    $row = bv_live_step($pdo, $id);   // 출발 시각이 지났으면 먼저 출발시킨다
    if ($row['kind'] !== 'dash') throw new BvError('장애물 레이스가 아닙니다');
    if ($row['status'] !== 'live') return;   // 그 사이 끝났으면 조용히 넘어간다 — 화면은 곧 결과를 받는다
    $players = json_decode((string)$row['players'], true) ?: [];
    $seq = bv_live_my_seq($players, $me);
    if ($seq === null) throw new BvError('이 판의 참가자가 아닙니다', 403);
    $L = bv_dash_load($pdo, $row['id'], json_decode((string)$row['live'], true), $seq);
    $before = $L['run'][$seq] ?? null;
    $L = bv_dash_report($L, $seq, $dist, $ms, $done, microtime(true), $lane);
    $r = $L['run'][$seq] ?? null;
    if ($r === null || $r === $before) return;
    bv_upsert($pdo, 'bv_run', [
        'game_id' => $row['id'], 'seq' => $seq, 'd10' => (int)round($r['d'] * 10), 'lane' => $r['lane'], 't' => $r['t'],
        'at_ms' => (int)round($r['at'] * 1000), 's0_ms' => (int)round($r['s0'] * 1000),
    ], ['game_id', 'seq']);
}
