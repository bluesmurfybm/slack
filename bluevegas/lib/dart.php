<?php
/**
 * BlueVegas 풍선 다트 — 실시간 놀이의 하나(lib/live.php 가 부른다). '풍선 터뜨리기'의 다른 방식이다.
 *
 *  풍선 터뜨리기는 서버가 미리 뽑아 둔 결과를 눌러서 열어 보는 추첨이다. 이것은 다르다 — 풍선마다 상품(또는 꽝)이
 *  하나씩 숨어 있고, 참가자가 각자 화면에서 다트를 던져 맞힌다. 먼저 터트린 사람이 그 풍선의 것을 받는다.
 *  하나 터트린 사람은 끝이고, 아직 못 터트린 사람은 하나 터트릴 때까지 계속 던진다.
 *
 *      lobby(판 status=ready) → [시작] → reveal+intro(초읽기) → pick(던지는 중) → done
 *
 *  풍선은 벽에 격자로 걸려 있다. 자리는 '칸' 단위로 센다 — b 번 풍선의 한가운데는 (b % cols + 0.5, intdiv(b, cols) + 0.5).
 *  화면(static/dart.js)이 조준점을 흔들고(멀수록 크게), 던지면 다트가 꽂힌 자리(x, y)를 알린다(live/dart).
 *  서버는 그 자리가 어느 풍선 안인지, 그 풍선이 아직 남아 있는지, 그 사람이 아직 못 터트렸는지를 본다.
 *  같은 풍선을 둘이 거의 같이 맞히면 먼저 닿은 요청이 가져간다(판 행을 잠그고 정한다).
 *
 *  조준점이 얼마나 흔들렸는지는 서버가 알 수 없다 — 꽂힌 자리는 화면이 알려 준 대로 믿는다.
 *  재미로 하는 놀이라 거기까지만 한다(그래도 한 사람이 풍선을 둘 가져갈 수는 없다).
 *
 *  화면이 없는 참가자(이메일 없음)는 서버가 정해 둔 때에 남은 풍선 가운데 하나를 터트린다.
 *  제한 시간이 지나면 못 터트린 사람에게 남은 풍선을 아무거나 준다.
 *  혼자 하는 판은 풍선(상품+꽝)이 참가자보다 많다 — 그 가운데 하나를 직접 맞혀 고른다.
 */

const BV_DART_INTRO_SEC = 5;

/**
 * 거리 = 난이도. r 은 풍선의 반지름(칸), sway 는 조준점이 흔들리는 폭(칸), scatter 는 던질 때 더 흩어지는 폭(칸),
 * fly 는 다트가 날아가는 ms, cool 은 다시 던질 수 있을 때까지의 ms(화면이 지킨다).
 */
const BV_DART_DIST = [
    'near' => ['name' => '가까이',  'm' => 2, 'r' => 0.40, 'sway' => 0.20, 'scatter' => 0.03, 'fly' => 360, 'cool' => 700],
    'mid'  => ['name' => '보통',    'm' => 4, 'r' => 0.33, 'sway' => 0.42, 'scatter' => 0.06, 'fly' => 500, 'cool' => 850],
    'far'  => ['name' => '멀리',    'm' => 7, 'r' => 0.26, 'sway' => 0.66, 'scatter' => 0.10, 'fly' => 660, 'cool' => 1000],
];

/** 풍선을 몇 줄로 걸지 — 한 줄에 많아야 여섯(휴대폰 화면에도 들어가게) */
function bv_dart_cols($n) {
    return (int)max(1, min(6, $n, ceil(sqrt($n * 1.4))));
}

function bv_dart_init(array $opts, $now) {
    return [
        'v' => 1, 'kind' => 'dart', 'mode' => 'dart',
        'phase' => 'reveal', 'intro' => true, 'deadline' => $now + BV_DART_INTRO_SEC,
        'round' => 0, 'stageNo' => 0, 'stage' => '풍선 다트', 'bouts' => [], 'elim' => [],
        'dist'  => $opts['dist'],
        'slots' => [],     // 풍선 번호 => 그 안에 든 것. 시작할 때 섞어 넣는다(bv_dart_setup)
        'cols'  => 1,
        'start' => null,
        'pops'  => [],     // 터진 순서대로 [풍선 번호, 참가자 순번, 터진 때(ms), 서버가 대신 줬는가]
        'got'   => [],     // 참가자 순번 => 풍선 번호
        'bots'  => [],     // 화면이 없는 참가자 순번 => 터트릴 때(초)
    ];
}

/** 시작할 때 — 풍선마다 상품을 숨긴다. 자리(상품+꽝)는 섞어서 풍선 번호 순으로 넣는다. */
function bv_dart_setup(array $L, array $prizes, $blankCount) {
    $L['slots'] = bv_shuffle(bv_slots($prizes, $blankCount));
    $L['cols']  = bv_dart_cols(count($L['slots']));
    return $L;
}

/** 제한 시간(초) — 사람이 많을수록 풍선이 줄어 맞히기 어려워지니 조금씩 더 준다 */
function bv_dart_limit(array $L) {
    return (int)min(180, 60 + 4 * count($L['slots']));
}

/** 아직 안 터진 풍선 번호들 */
function bv_dart_free(array $L) {
    return array_values(array_diff(array_keys($L['slots']), array_values($L['got'])));
}

function bv_dart_all_got(array $L, array $players) {
    return count($L['got']) >= count($players);
}

function bv_dart_needs_tick(array $L, array $players, $now) {
    if ($L['phase'] === 'done') return false;
    if ($now >= $L['deadline']) return true;
    if ($L['phase'] !== 'pick') return false;
    if (bv_dart_all_got($L, $players)) return true;
    foreach ($L['bots'] as $s => $at) if (!isset($L['got'][$s]) && $now >= $at) return true;
    return false;
}

/** 풍선 하나를 그 사람 몫으로 터트린다 */
function bv_dart_pop(array $L, $seq, $b, $now, $forced = false) {
    $L['got'][$seq] = $b;
    $L['pops'][] = [$b, $seq, (int)round(max(0, $now - $L['start']) * 1000), $forced ? 1 : 0];
    return $L;
}

/** [새 상태, 끝났는가] */
function bv_dart_tick(array $L, array $players, $now) {
    if ($L['phase'] === 'reveal') {
        if ($now < $L['deadline']) return [$L, false];
        $L['phase'] = 'pick';
        $L['intro'] = false;
        $L['round'] = 1;
        $L['start'] = $now;
        $L['deadline'] = $now + bv_dart_limit($L);
        foreach ($players as $s => $p) {
            if (($p['email'] ?? '') === '') $L['bots'][$s] = $now + random_int(40, 220) / 10;   // 4~22초 사이 아무 때나
        }
        return [$L, false];
    }
    if ($L['phase'] !== 'pick') return [$L, false];

    // 화면 없는 참가자 — 때가 되면 남은 풍선 가운데 아무거나
    foreach ($L['bots'] as $s => $at) {
        if (isset($L['got'][$s]) || $now < $at) continue;
        $free = bv_dart_free($L);
        if ($free) $L = bv_dart_pop($L, $s, $free[random_int(0, count($free) - 1)], $at);
    }
    $timeUp = $now >= $L['deadline'];
    if ($timeUp) {
        // 시간이 다 됐다 — 못 터트린 사람에게 남은 풍선을 아무거나 준다
        $free = bv_shuffle(bv_dart_free($L));
        foreach ($players as $s => $_) {
            if (!isset($L['got'][$s]) && $free) $L = bv_dart_pop($L, $s, array_shift($free), $now, true);
        }
    }
    if ($timeUp || bv_dart_all_got($L, $players)) {
        $L['order'] = array_map(fn($p) => $p[1], $L['pops']);   // 터트린 순서
        $L['took']  = (int)round(($now - $L['start']) * 1000);
        $L['phase'] = 'done';
        return [$L, true];
    }
    return [$L, false];
}

/** 그 자리(칸)에 걸린 풍선 번호. 어느 풍선에도 안 맞았으면 null */
function bv_dart_at(array $L, $x, $y) {
    $r = BV_DART_DIST[$L['dist']]['r'];
    $col = (int)floor($x);
    $row = (int)floor($y);
    if ($col < 0 || $row < 0 || $col >= $L['cols']) return null;
    $b = $row * $L['cols'] + $col;
    if ($b >= count($L['slots'])) return null;
    $dx = $x - ($col + 0.5);
    $dy = $y - ($row + 0.5);
    return $dx * $dx + $dy * $dy <= $r * $r ? $b : null;
}

/**
 * 다트 하나. 돌려주는 것은 [새 상태, 결과] — 결과는 ['hit' 터트렸는가, 'b' 풍선 번호|null, 'taken' 이미 터진 풍선이었는가].
 * 던질 수 없는 때(시작 전·이미 하나 터트림)는 결과가 null.
 */
function bv_dart_throw(array $L, $seq, $x, $y, $now) {
    if ($L['phase'] !== 'pick' || isset($L['got'][$seq]) || isset($L['bots'][$seq])) return [$L, null];
    $b = bv_dart_at($L, (float)$x, (float)$y);
    if ($b === null) return [$L, ['hit' => false, 'b' => null, 'taken' => false]];
    if (in_array($b, $L['got'], true)) return [$L, ['hit' => false, 'b' => $b, 'taken' => true]];
    return [bv_dart_pop($L, $seq, $b, $now), ['hit' => true, 'b' => $b, 'taken' => false]];
}

/** 결과 — 저마다 자기가 터트린 풍선에 든 것을 받는다. 다른 실시간 놀이와 달리 순위가 상품을 정하지 않는다. */
function bv_dart_result(array $L, $playerCount) {
    $assign = [];
    for ($s = 0; $s < $playerCount; $s++) {
        if (!isset($L['got'][$s])) throw new BvError('풍선을 못 받은 참가자가 있습니다');
        $assign[] = $L['got'][$s];
    }
    return ['slots' => $L['slots'], 'assign' => $assign, 'order' => $L['order'],
            'live' => ['kind' => 'dart', 'mode' => 'dart', 'rounds' => 1, 'forced' => false, 'dist' => $L['dist'], 'cols' => $L['cols'],
                       'took' => $L['took'], 'pops' => $L['pops'], 'solo' => $playerCount === 1]];
}

/** 화면에 줄 모양. 풍선 속은 터진 것만 알려 준다. */
function bv_dart_view(array $L, array $players, $mySeq, $now) {
    $d = BV_DART_DIST[$L['dist']];
    $pops = [];
    foreach ($L['pops'] as [$b, $s, $t, $forced]) {
        $slot = $L['slots'][$b];
        $pops[] = ['b' => $b, 'seq' => $s, 't' => $t, 'forced' => (bool)$forced, 'label' => $slot['label'], 'amount' => $slot['amount'], 'blank' => (bool)$slot['blank']];
    }
    $run = $L['phase'] === 'pick';
    return [
        'kind' => 'dart', 'mode' => 'dart', 'phase' => $L['phase'], 'intro' => !empty($L['intro']),
        'round' => $L['round'], 'stage' => $L['stage'],
        'left_ms'  => (int)max(0, round(($L['deadline'] - $now) * 1000)),
        'total_ms' => (int)((!empty($L['intro']) ? BV_DART_INTRO_SEC : bv_dart_limit($L)) * 1000),
        'bouts' => [], 'out' => [], 'picked' => [], 'my_pick' => null,
        'can_pick' => $run && $mySeq !== null && !isset($L['got'][$mySeq]),
        'host_picked' => false, 'my_host_pick' => null, 'can_host_pick' => false, 'last' => null, 'question' => null,
        'dist' => $L['dist'], 'dist_name' => $d['name'],
        'board' => ['n' => count($L['slots']), 'cols' => $L['cols'], 'r' => $d['r'], 'sway' => $d['sway'], 'scatter' => $d['scatter'], 'fly' => $d['fly'], 'cool' => $d['cool']],
        'pops' => $pops,
        'my_b' => $mySeq !== null && isset($L['got'][$mySeq]) ? $L['got'][$mySeq] : null,
        'left' => count($players) - count($L['got']),
        'solo' => count($players) === 1,
    ];
}

/* ================= DB ================= */

/**
 * 다트 알림(live/dart) — 다트가 꽂힐 때마다 화면이 부른다. 돌려주는 것은 서버가 본 결과(던질 수 없는 때면 null).
 * 빗나간 것은 판을 건드리지 않는다. 풍선에 맞았을 때만 판을 잠그고, 그 사이 남이 먼저 터트렸는지 다시 본다.
 */
function bv_live_dart(PDO $pdo, array $me, $id, $x, $y) {
    $row = bv_live_step($pdo, $id);   // 시작 시각이 지났으면 먼저 시작시킨다
    if ($row['kind'] !== 'dart') throw new BvError('풍선 다트가 아닙니다');
    if ($row['status'] !== 'live') return null;
    $players = json_decode((string)$row['players'], true) ?: [];
    $seq = bv_live_my_seq($players, $me);
    if ($seq === null) throw new BvError('이 판의 참가자가 아닙니다', 403);
    [, $shot] = bv_dart_throw(json_decode((string)$row['live'], true), $seq, $x, $y, microtime(true));
    if ($shot === null || !$shot['hit']) return $shot;

    $pdo->beginTransaction();
    try {
        $row = bv_find_game($pdo, $id, true);
        if ($row['status'] !== 'live') { $pdo->commit(); return null; }
        [$L, $shot] = bv_dart_throw(json_decode((string)$row['live'], true), $seq, $x, $y, microtime(true));
        if ($shot !== null && $shot['hit']) {
            $pdo->prepare("UPDATE bv_game SET live=?, updated_at=? WHERE id=?")->execute([json_encode($L, JSON_UNESCAPED_UNICODE), bv_now(), $row['id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $shot;
}
