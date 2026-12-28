<?php
/**
 * BlueVegas 풍선 다트 — 실시간 놀이의 하나(lib/live.php 가 부른다). '풍선 터뜨리기'의 다른 방식이다.
 *
 *  풍선 터뜨리기는 서버가 미리 뽑아 둔 결과를 눌러서 열어 보는 추첨이다. 이것은 다르다 — 벽에 풍선이 여기저기 걸려 있고
 *  풍선마다 상품(또는 꽝)이 하나씩 걸려 있다. 참가자는 제한 시간 안에 정해진 수의 다트를 던지고(옵션 darts, 0 이면 무제한),
 *  터트린 풍선에 걸린 것을 모두 받는다. 같은 풍선은 먼저 터트린 사람 것이다. 하나도 못 맞히면 꽝이다.
 *
 *      lobby(판 status=ready) → [시작] → reveal+intro(초읽기) → pick(던지는 중) → done
 *
 *  끝나는 때: 제한 시간(옵션 time)이 다 됐거나, 풍선이 다 터졌거나, 모두가 다트를 다 던졌을 때.
 *
 *  풍선은 참가자보다 많아도 된다(옵션 balloons, BV_DART_MAX 까지). 무엇이 걸렸는지는 터질 때까지 보여 주지 않는다 —
 *  풍선에는 번호만 적혀 있고, 터지면 그 자리에 걸려 있던 것과 터트린 사람이 나온다(show 는 늘 false 로 시작한다. lib/live.php).
 *
 *  자리는 '칸' 단위로 센다. 벽은 cols × rows 칸이고, 풍선은 칸마다 많아야 하나씩 — 어느 칸에 걸릴지와 칸 안에서 얼마나
 *  비껴 걸릴지를 판마다 무작위로 정한다(pos). 던지기는 화면(static/darts.js)이 한다: 겨눈 자리에서 손이 조금 떨리고,
 *  힘을 모아 던지는데 모자라면 아래로 떨어지고 넘치면 위로 뜬다(멀수록 심하다). 화면은 다트가 꽂힌 자리(x, y)를 알린다(live/dart).
 *  서버는 그 자리가 어느 풍선 안인지, 그 풍선이 아직 남아 있는지, 그 사람에게 다트가 남았는지를 본다.
 *  같은 풍선을 둘이 거의 같이 맞히면 먼저 닿은 요청이 가져간다(판 행을 잠그고 정한다).
 *
 *  던진 횟수는 빗나간 것까지 세어야 하므로 판(bv_game.live)이 아니라 bv_toss 에 한 사람 한 줄로 적는다(n 던진 수, hits 맞힌 수) —
 *  박 터트리기와 같은 표를 같이 쓴다. 계산할 때만 읽어 $L['thrown'] 에 얹는다(bv_dart_load).
 *
 *  손이 얼마나 떨렸는지·힘을 얼마나 모았는지는 서버가 알 수 없다 — 꽂힌 자리는 화면이 알려 준 대로 믿는다.
 *  재미로 하는 놀이라 거기까지만 한다(그래도 다트 수를 넘겨 던지거나 남이 터트린 풍선을 가져갈 수는 없다).
 *
 *  화면이 없는 참가자(이메일 없음)는 서버가 대신 던진다(몇 초마다 하나, 반쯤 맞힌다).
 *  로봇과 대결(혼자 하는 판의 옵션 robot) — 로봇이 일정한 간격으로 남은 풍선을 하나씩 터트려 가져간다(무엇이 걸렸는지 모르니
 *  아무거나). 로봇은 참가자가 아니다(pops 에 순번 -1 로 남을 뿐이다). 로봇이 가져가기 전에 많이 터트려야 한다.
 *
 *  결과는 다른 놀이와 모양을 맞춘다 — 참가자 한 사람에 자리 하나. 여러 개를 터트렸으면 합쳐서 한 자리로 적는다
 *  ('치킨 외 2개', 금액은 합). 풍선 하나하나는 결과의 live.balloons·pops 에 남는다.
 */

const BV_DART_INTRO_SEC = 5;
const BV_DART_MAX       = 36;    // 풍선은 많아야 이만큼(여섯 줄 × 여섯 칸)
const BV_DART_MAX_DARTS = 99;    // 한 사람 다트 수의 위쪽 끝(0 은 무제한). 화면에서 고르거나 직접 적는다
const BV_DART_TIMES     = [30, 60, 90, 120];   // 고를 수 있는 제한 시간(초)
const BV_DART_ROBOT_GAP = ['easy' => 14, 'normal' => 9, 'hard' => 6];   // 로봇이 풍선 하나를 가져가는 간격(초)
const BV_DART_NEVER     = 9.0e15;   // '다시는 안 던진다' — 화면 없는 참가자가 다트를 다 썼을 때의 다음 던질 때
const BV_DART_BOT       = ['gap' => [25, 50], 'hit' => 50, 'darts' => 10];   // 화면 없는 참가자 — 던지는 간격(0.1초), 맞힐 확률(%), 무제한일 때 던지는 수

/**
 * 거리 = 난이도. r 은 풍선의 반지름(칸), sway 는 손이 떨리는 폭(칸), scatter 는 던질 때 더 흩어지는 폭(칸),
 * drop 은 힘이 어긋났을 때 위아래로 벗어나는 정도(칸 — 힘이 딱 맞는 값에서 100 만큼 어긋났을 때),
 * charge 는 힘이 0 에서 끝까지 차는 ms(짧을수록 떼는 때를 맞추기 어렵다), guide 는 떼면 꽂힐 자리를 미리 짚어 주는가,
 * fly 는 다트가 날아가는 ms, cool 은 다시 던질 수 있을 때까지의 ms(화면이 지킨다).
 */
const BV_DART_IDEAL = 70;   // 겨눈 자리에 그대로 꽂히는 힘
const BV_DART_DIST = [
    'near' => ['name' => '가까이', 'm' => 2, 'r' => 0.40, 'sway' => 0.09, 'scatter' => 0.03, 'drop' => 1.3, 'charge' => 1300, 'guide' => true,  'fly' => 360, 'cool' => 500],
    'mid'  => ['name' => '보통',   'm' => 4, 'r' => 0.33, 'sway' => 0.15, 'scatter' => 0.05, 'drop' => 2.1, 'charge' => 1100, 'guide' => false, 'fly' => 500, 'cool' => 600],
    'far'  => ['name' => '멀리',   'm' => 7, 'r' => 0.26, 'sway' => 0.22, 'scatter' => 0.08, 'drop' => 3.0, 'charge' => 900,  'guide' => false, 'fly' => 660, 'cool' => 700],
];

/** 벽을 몇 칸 너비로 할지 — 한 줄에 많아야 여섯(휴대폰 화면에도 들어가게) */
function bv_dart_cols($n) {
    return (int)max(1, min(6, $n, ceil(sqrt($n * 1.4))));
}

function bv_dart_init(array $opts, $now, $playerCount = 0) {
    return [
        'v' => 2, 'kind' => 'dart', 'mode' => 'dart',
        'phase' => 'reveal', 'intro' => true, 'deadline' => $now + BV_DART_INTRO_SEC,
        'round' => 0, 'stageNo' => 0, 'stage' => '풍선 다트', 'bouts' => [], 'elim' => [],
        'dist'  => $opts['dist'],
        'darts' => (int)($opts['darts'] ?? 5),    // 한 사람이 던질 수 있는 다트 수. 0 이면 무제한
        'time'  => (int)($opts['time'] ?? 60),    // 제한 시간(초)
        'slots' => [],     // 풍선 번호 => 그 풍선에 걸린 것. 시작할 때 섞어 넣는다(bv_dart_setup)
        'pos'   => [],     // 풍선 번호 => [x, y] 한가운데(칸)
        'cols'  => 1, 'rows' => 1,
        'show'  => true,   // 무엇이 걸렸는지 풍선에 적어 보여 주는가
        'pay'   => false,  // 내기인가 — 로봇이 '가장 좋은 풍선'을 고를 때 쓴다
        'start' => null,
        'pops'  => [],     // 터진 순서대로 [풍선 번호, 참가자 순번(로봇은 -1), 터진 때(ms)]
        'thrown' => [],    // 참가자 순번 => 던진 다트 수 — 저장은 bv_toss
        'bots'  => [],     // 화면이 없는 참가자 순번 => ['at' 다음에 던질 때(초), 'n' 던진 수]
        'robot' => $playerCount === 1 && !empty($opts['robot']) ? ['lv' => $opts['robot_lv'], 'at' => null] : null,
    ];
}

/**
 * 시작할 때 — 풍선마다 상품을 걸고 벽에 건다. 자리(상품+꽝)는 섞어서 풍선 번호 순으로 넣는다.
 * 벽은 풍선 수보다 칸이 조금 많다(빈 칸이 드문드문 있어야 흩어 건 것처럼 보인다). 풍선은 칸 안에서도 조금씩 비껴 건다.
 */
function bv_dart_setup(array $L, array $prizes, $blankCount, $show = true, $pay = false) {
    $L['slots'] = bv_shuffle(bv_slots($prizes, $blankCount));
    $n = count($L['slots']);
    $cells = min(BV_DART_MAX, $n + (int)ceil($n * 0.3));
    $L['cols'] = bv_dart_cols($cells);
    $L['rows'] = (int)ceil($cells / $L['cols']);
    $L['show'] = (bool)$show;
    $L['pay']  = (bool)$pay;
    $r = BV_DART_DIST[$L['dist']]['r'];
    $jit = (int)round(max(0, 0.47 - $r) * 100);   // 칸 밖으로는 안 나간다
    $where = array_slice(bv_shuffle(range(0, $L['cols'] * $L['rows'] - 1)), 0, $n);
    $L['pos'] = [];
    foreach ($where as $cell) {
        $L['pos'][] = [
            round($cell % $L['cols'] + 0.5 + random_int(-$jit, $jit) / 100, 2),
            round(intdiv($cell, $L['cols']) + 0.5 + random_int(-$jit, $jit) / 100, 2),
        ];
    }
    return $L;
}

/** 터진 풍선 번호들 */
function bv_dart_popped(array $L) {
    return array_map(fn($p) => $p[0], $L['pops']);
}

/** 아직 안 터진 풍선 번호들 */
function bv_dart_free(array $L) {
    return array_values(array_diff(array_keys($L['slots']), bv_dart_popped($L)));
}

/** 그 사람이 지금까지 던진 다트 수 */
function bv_dart_thrown(array $L, $seq) {
    return isset($L['bots'][$seq]) ? $L['bots'][$seq]['n'] : (int)($L['thrown'][$seq] ?? 0);
}

/** 그 사람에게 남은 다트 수. 무제한이면 null */
function bv_dart_left(array $L, $seq) {
    return $L['darts'] > 0 ? max(0, $L['darts'] - bv_dart_thrown($L, $seq)) : null;
}

/** 모두가 다트를 다 던졌는가(무제한이면 그럴 일이 없다) */
function bv_dart_all_out(array $L, array $players) {
    if ($L['darts'] <= 0) return false;
    foreach ($players as $s => $_) if (bv_dart_left($L, $s) > 0) return false;
    return true;
}

function bv_dart_over(array $L, array $players, $now) {
    return $now >= $L['deadline'] || !bv_dart_free($L) || bv_dart_all_out($L, $players);
}

function bv_dart_needs_tick(array $L, array $players, $now) {
    if ($L['phase'] === 'done') return false;
    if ($now >= $L['deadline']) return true;
    if ($L['phase'] !== 'pick') return false;
    if (bv_dart_over($L, $players, $now)) return true;
    foreach ($L['bots'] as $s => $b) if ($now >= $b['at'] && bv_dart_left($L, $s) !== 0) return true;
    return !empty($L['robot']) && $now >= $L['robot']['at'];
}

/** 남은 풍선 가운데 가장 좋은 것 — 받기는 금액이 큰 것, 내기는 통과(없으면 적게 내는 것). 가려 둔 판이면 아무거나 */
function bv_dart_best(array $L, array $free) {
    if (!$L['show']) return $free[random_int(0, count($free) - 1)];
    $best = null;
    $key  = null;
    foreach ($free as $b) {
        $s = $L['slots'][$b];
        $k = $L['pay'] ? [$s['blank'] ? 0 : 1, $s['amount']] : [$s['blank'] ? 1 : 0, -$s['amount']];
        if ($key === null || $k < $key) { $key = $k; $best = $b; }
    }
    return $best;
}

/** [새 상태, 끝났는가] */
function bv_dart_tick(array $L, array $players, $now) {
    if ($L['phase'] === 'reveal') {
        if ($now < $L['deadline']) return [$L, false];
        $L['phase'] = 'pick';
        $L['intro'] = false;
        $L['round'] = 1;
        $L['start'] = $now;
        $L['deadline'] = $now + $L['time'];
        foreach ($players as $s => $p) {
            if (($p['email'] ?? '') === '') $L['bots'][$s] = ['at' => $now + random_int(15, 45) / 10, 'n' => 0];
        }
        if (!empty($L['robot'])) $L['robot']['at'] = $now + BV_DART_ROBOT_GAP[$L['robot']['lv']];
        return [$L, false];
    }
    if ($L['phase'] !== 'pick') return [$L, false];

    // 화면 없는 참가자 — 몇 초마다 하나씩 던지고 반쯤 맞힌다. 맞히면 남은 풍선 가운데 아무거나
    $cap = $L['darts'] > 0 ? $L['darts'] : BV_DART_BOT['darts'];
    foreach ($L['bots'] as $s => $b) {
        for ($k = 0; $k < 12 && $now >= $b['at'] && $b['at'] < $L['deadline'] && $b['n'] < $cap; $k++) {
            $free = bv_dart_free($L);
            if (!$free) break;
            $b['n']++;
            if (random_int(1, 100) <= BV_DART_BOT['hit']) $L['pops'][] = [$free[random_int(0, count($free) - 1)], $s, (int)round(($b['at'] - $L['start']) * 1000)];
            $b['at'] += random_int(BV_DART_BOT['gap'][0], BV_DART_BOT['gap'][1]) / 10;
        }
        if ($b['n'] >= $cap) $b['at'] = BV_DART_NEVER;
        $L['bots'][$s] = $b;
    }
    // 로봇 — 때가 될 때마다 가장 좋은 풍선을 하나씩
    if (!empty($L['robot'])) {
        $gap = BV_DART_ROBOT_GAP[$L['robot']['lv']];
        for ($k = 0; $k < 12 && $now >= $L['robot']['at'] && $L['robot']['at'] < $L['deadline']; $k++) {
            $free = bv_dart_free($L);
            if (!$free) break;
            $L['pops'][] = [bv_dart_best($L, $free), -1, (int)round(($L['robot']['at'] - $L['start']) * 1000)];
            $L['robot']['at'] += $gap;
        }
    }
    if (bv_dart_over($L, $players, $now)) {
        $L['took']  = (int)max(0, round((min($now, $L['deadline']) - $L['start']) * 1000));
        $L['phase'] = 'done';
        return [$L, true];
    }
    return [$L, false];
}

/** 그 자리(칸)에 걸린 풍선 번호. 어느 풍선에도 안 맞았으면 null */
function bv_dart_at(array $L, $x, $y) {
    $r = BV_DART_DIST[$L['dist']]['r'];
    foreach ($L['pos'] as $b => $p) {
        $dx = $x - $p[0];
        $dy = $y - $p[1];
        if ($dx * $dx + $dy * $dy <= $r * $r) return $b;
    }
    return null;
}

/**
 * 다트 하나. 돌려주는 것은 [새 상태, 결과] — 결과는 ['hit' 터트렸는가, 'b' 풍선 번호|null, 'taken' 이미 터진 풍선이었는가].
 * 던질 수 없는 때(시작 전·다트를 다 씀)는 결과가 null. $counted 는 이 다트를 던진 수에 이미 넣었다는 뜻이다(다트 수를 다시 따지지 않는다).
 */
function bv_dart_throw(array $L, $seq, $x, $y, $now, $counted = false) {
    if ($L['phase'] !== 'pick' || $now >= $L['deadline'] || isset($L['bots'][$seq])) return [$L, null];
    if (!$counted && bv_dart_left($L, $seq) === 0) return [$L, null];
    $b = bv_dart_at($L, (float)$x, (float)$y);
    if ($b === null) return [$L, ['hit' => false, 'b' => null, 'taken' => false]];
    if (in_array($b, bv_dart_popped($L), true)) return [$L, ['hit' => false, 'b' => $b, 'taken' => true]];
    $L['pops'][] = [$b, $seq, (int)round(max(0, $now - $L['start']) * 1000)];
    return [$L, ['hit' => true, 'b' => $b, 'taken' => false]];
}

/** 참가자 순번 => 그 사람이 터트린 풍선 번호들(터트린 순서) */
function bv_dart_wins(array $L, $playerCount) {
    $wins = array_fill(0, $playerCount, []);
    foreach ($L['pops'] as $p) if ($p[1] >= 0 && $p[1] < $playerCount) $wins[$p[1]][] = $p[0];
    return $wins;
}

/**
 * 결과 — 저마다 자기가 터트린 풍선에 걸린 것을 모두 받는다. 참가자 한 사람에 자리 하나로 합쳐 적는다:
 * 이름은 '치킨' 또는 '치킨 외 2개', 금액은 합. 꽝만 터트렸거나 하나도 못 맞혔으면 꽝이다.
 * 순서는 많이 받은 사람부터(내기는 적게 걸린 사람부터). 풍선 하나하나는 live.balloons·pops 에 남긴다.
 */
function bv_dart_result(array $L, $playerCount) {
    $wins  = bv_dart_wins($L, $playerCount);
    $slots = [];
    $first = [];   // 처음 터트린 때 — 같은 금액이면 먼저 터트린 사람이 앞
    foreach ($L['pops'] as $i => $p) if ($p[1] >= 0 && !isset($first[$p[1]])) $first[$p[1]] = $i;
    foreach ($wins as $s => $bs) {
        $got = array_values(array_filter(array_map(fn($b) => $L['slots'][$b], $bs), fn($x) => !$x['blank']));
        usort($got, fn($a, $b) => $b['amount'] <=> $a['amount']);
        $sum = array_sum(array_column($got, 'amount'));
        if (!$got) $slots[] = ['label' => BV_BLANK_LABEL, 'amount' => 0, 'blank' => 1];
        else $slots[] = ['label' => count($got) === 1 ? $got[0]['label'] : mb_substr($got[0]['label'], 0, 40) . ' 외 ' . (count($got) - 1) . '개', 'amount' => $sum, 'blank' => 0];
    }
    $order = range(0, $playerCount - 1);
    $pay = $L['pay'];
    usort($order, function ($a, $b) use ($slots, $first, $pay) {
        $ka = [$pay ? $slots[$a]['amount'] : -$slots[$a]['amount'], $first[$a] ?? PHP_INT_MAX, $a];
        $kb = [$pay ? $slots[$b]['amount'] : -$slots[$b]['amount'], $first[$b] ?? PHP_INT_MAX, $b];
        return $ka <=> $kb;
    });
    $thrown = [];
    for ($s = 0; $s < $playerCount; $s++) $thrown[] = bv_dart_thrown($L, $s);
    return ['slots' => $slots, 'assign' => range(0, $playerCount - 1), 'order' => $order,
            'live' => ['kind' => 'dart', 'mode' => 'dart', 'rounds' => 1, 'forced' => false, 'dist' => $L['dist'], 'cols' => $L['cols'],
                       'darts' => $L['darts'], 'time' => $L['time'], 'took' => $L['took'], 'balloons' => $L['slots'], 'pops' => $L['pops'],
                       'wins' => $wins, 'thrown' => $thrown, 'solo' => $playerCount === 1, 'robot' => !empty($L['robot']) ? $L['robot']['lv'] : null]];
}

/** 화면에 줄 모양. 풍선에 걸린 것은 보여 주는 판이면 모두, 가린 판이면 터진 것만 알려 준다. */
function bv_dart_view(array $L, array $players, $mySeq, $now) {
    $d = BV_DART_DIST[$L['dist']];
    $pops = [];
    foreach ($L['pops'] as $p) {
        $slot = $L['slots'][$p[0]];
        $pops[] = ['b' => $p[0], 'seq' => $p[1], 't' => $p[2], 'label' => $slot['label'], 'amount' => $slot['amount'], 'blank' => (bool)$slot['blank']];
    }
    $tags = null;
    if ($L['show']) {
        $tags = [];
        foreach ($L['slots'] as $slot) $tags[] = ['label' => $slot['label'], 'amount' => $slot['amount'], 'blank' => (bool)$slot['blank']];
    }
    $run = $L['phase'] === 'pick';
    $men = [];   // 참가자마다 던진 수·남은 다트(무제한이면 null)
    foreach ($players as $s => $_) $men[] = ['thrown' => bv_dart_thrown($L, $s), 'left' => bv_dart_left($L, $s)];
    $myLeft = $mySeq !== null ? bv_dart_left($L, $mySeq) : 0;
    return [
        'kind' => 'dart', 'mode' => 'dart', 'phase' => $L['phase'], 'intro' => !empty($L['intro']),
        'round' => $L['round'], 'stage' => $L['stage'],
        'left_ms'  => (int)max(0, round(($L['deadline'] - $now) * 1000)),
        'total_ms' => (int)((!empty($L['intro']) ? BV_DART_INTRO_SEC : $L['time']) * 1000),
        'bouts' => [], 'out' => [], 'picked' => [], 'my_pick' => null,
        'can_pick' => $run && $mySeq !== null && $myLeft !== 0,
        'host_picked' => false, 'my_host_pick' => null, 'can_host_pick' => false, 'last' => null, 'question' => null,
        'dist' => $L['dist'], 'dist_name' => $d['name'], 'darts' => $L['darts'], 'time' => $L['time'],
        'board' => ['n' => count($L['slots']), 'cols' => $L['cols'], 'rows' => $L['rows'], 'pos' => $L['pos'], 'tags' => $tags,
                    'r' => $d['r'], 'sway' => $d['sway'], 'scatter' => $d['scatter'], 'drop' => $d['drop'], 'ideal' => BV_DART_IDEAL,
                    'charge' => $d['charge'], 'guide' => $d['guide'], 'fly' => $d['fly'], 'cool' => $d['cool']],
        'pops' => $pops,
        'men'  => $men,
        'my_left' => $mySeq !== null ? $myLeft : null,   // 내게 남은 다트. 무제한이면 null
        'solo' => count($players) === 1,
        'robot' => !empty($L['robot']) ? ['lv' => $L['robot']['lv'], 'gap' => BV_DART_ROBOT_GAP[$L['robot']['lv']]] : null,
    ];
}

/* ================= DB ================= */

/** bv_toss 에 적어 둔 던진 수를 읽어 $L['thrown'] 에 얹는다 */
function bv_dart_load(PDO $pdo, $gameId, array $L) {
    $st = $pdo->prepare("SELECT seq, n FROM bv_toss WHERE game_id = ?");
    $st->execute([$gameId]);
    $L['thrown'] = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $L['thrown'][(int)$r['seq']] = (int)$r['n'];
    return $L;
}

/** 판에 저장할 모양 — 던진 수(thrown)는 bv_toss 에 있으므로 뺀다 */
function bv_dart_pack(array $L) {
    $L['thrown'] = [];
    return json_encode($L, JSON_UNESCAPED_UNICODE);
}

/**
 * 다트 알림(live/dart) — 다트가 꽂힐 때마다 화면이 부른다. 돌려주는 것은 서버가 본 결과(던질 수 없는 때면 null).
 * 던진 수는 자기 줄(bv_toss)에 적는다. 풍선에 맞았을 때만 판을 잠그고, 그 사이 남이 먼저 터트렸는지 다시 본다.
 */
function bv_live_dart(PDO $pdo, array $me, $id, $x, $y) {
    $row = bv_live_step($pdo, $id);   // 시작 시각이 지났으면 먼저 시작시킨다
    if ($row['kind'] !== 'dart') throw new BvError('풍선 다트가 아닙니다');
    if ($row['status'] !== 'live') return null;
    $players = json_decode((string)$row['players'], true) ?: [];
    $seq = bv_live_my_seq($players, $me);
    if ($seq === null) throw new BvError('이 판의 참가자가 아닙니다', 403);
    $L = bv_dart_load($pdo, $row['id'], json_decode((string)$row['live'], true));
    [, $shot] = bv_dart_throw($L, $seq, $x, $y, microtime(true));
    if ($shot === null) return null;

    // 던진 수 — 빗나간 것도 센다
    $st = $pdo->prepare("SELECT n, hits FROM bv_toss WHERE game_id = ? AND seq = ?");
    $st->execute([$row['id'], $seq]);
    $cur = $st->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'hits' => 0];
    $count = function ($hits) use ($pdo, $row, $seq, $cur) {
        bv_upsert($pdo, 'bv_toss', ['game_id' => $row['id'], 'seq' => $seq, 'n' => (int)$cur['n'] + 1, 'hits' => (int)$cur['hits'] + $hits,
                                    'at_ms' => (int)round(microtime(true) * 1000)], ['game_id', 'seq']);
    };
    if (!$shot['hit']) { $count(0); return $shot; }

    $pdo->beginTransaction();
    try {
        $row = bv_find_game($pdo, $id, true);
        if ($row['status'] !== 'live') { $pdo->commit(); return null; }
        [$L, $shot] = bv_dart_throw(json_decode((string)$row['live'], true), $seq, $x, $y, microtime(true), true);
        if ($shot !== null) {
            $count($shot['hit'] ? 1 : 0);
            if ($shot['hit']) $pdo->prepare("UPDATE bv_game SET live=?, updated_at=? WHERE id=?")->execute([bv_dart_pack($L), bv_now(), $row['id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $shot;
}
