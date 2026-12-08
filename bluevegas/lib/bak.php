<?php
/**
 * BlueVegas 박 터트리기 — 실시간 놀이의 하나(lib/live.php 가 부른다).
 *
 *  운동회의 그 놀이다. 팀마다 장대 끝에 박이 하나씩 달려 있고, 팀원들이 콩주머니를 던져 맞힌다.
 *  박은 한 번에 터지지 않는다 — 맞을 때마다 두 쪽을 이어 붙인 둘레가 조금씩 약해지고(체력이 깎이고),
 *  다 깎이면 벌어지면서 현수막과 색종이가 쏟아진다. 먼저 터트린 팀이 이긴다.
 *
 *      lobby(판 status=ready) → [시작] → reveal+intro(초읽기) → pick(던지는 중) → done
 *
 *  던지기는 각도와 세기 둘뿐이고, 둘 다 던질 때마다 새로 맞춰야 한다 — 세기는 누르고 있는 동안 차오르는 값을 떼는 순간에 잡고
 *  (세게 던지려면 오래 모아야 해서 그만큼 덜 던진다), 각도는 던질 때마다 반동으로 조금 틀어진다. 한 번 맞춰 놓고 잇달아 쏘는 놀이가 아니다.
 *  화면(static/bak.js)이 날아가는 모습을 그리고, 떨어지면 서버에 알린다(live/throw).
 *  서버는 화면이 '맞았다'고 하는 말을 믿지 않는다 — 받은 각도·세기·던진 때로 같은 계산(bv_bak_sim)을 다시 해서
 *  맞았는지, 얼마나 깎이는지를 정한다. 그래서 화면과 서버의 계산식은 글자 그대로 같아야 한다(tests/bak_test.js 가 견준다).
 *
 *  타격 = 정확도 × 세기.  정확도는 콩주머니가 박 한가운데를 향해 들어왔는가(스치면 낮다),
 *  세기는 맞는 순간의 속도다(높이 띄워 떨어뜨리면 약하고, 곧게 세게 꽂으면 세다).
 *
 *  판마다 바람과 박 높이가 몇 초마다 바뀐다(코스의 segs) — 한 번 맞힌 각도를 그대로 되풀이할 수 없다.
 *  던진 기록은 판(bv_game.live)이 아니라 bv_toss 에 한 사람 한 줄로 적는다 — 여럿이 쉴 새 없이 던져도
 *  판 한 줄을 두고 줄을 서지 않는다. 계산할 때만 읽어 $L['toss'] 에 얹는다(bv_bak_load).
 *
 *  화면이 없는 참가자(이메일 없음)는 서버가 대신 던진다(무난한 솜씨로). 혼자 하면 팀이 하나고,
 *  제한 시간 안에 터트리면 성공이다.
 *
 *  로봇과 대결(옵션 robot) — 사람은 모두 한 팀이 되고, 맞은편에 로봇 팀이 선다. 로봇은 참가자가 아니다(상품을 받지 않는다):
 *  사람 수만큼의 로봇이 서버에서 던지고($L['robot']), 그 팀의 박 체력도 사람 팀과 같다. 사람이 모자라 팀을 못 나눌 때나
 *  혼자 시험 삼아 해 볼 때 쓴다. 혼자서 로봇과 붙으면 로봇보다 먼저 터트려야 성공이다.
 */

const BV_BAK_INTRO_SEC = 6;       // 시작을 누른 뒤 던지기 시작까지
const BV_BAK_COOL_MS   = 450;     // 한 사람이 이보다 자주 던질 수 없다(화면은 600ms 로 막는다). 세게 던지면 더 길다 — bv_bak_gap
const BV_BAK_BOT_SEC   = 1.5;     // 화면 없는 참가자가 던지는 간격
const BV_BAK_STALE_SEC = 8;       // 이만큼 던진 소식이 없으면 '자리에 없음'으로 표시만 한다
const BV_BAK_MAX_DMG   = 22;      // 한 번에 깎을 수 있는 가장 큰 값

/** 팀 — 이름·색. 팀 수는 옵션(2~4)이고 참가자가 그보다 적으면 사람 수만큼만 만든다. */
const BV_BAK_TEAMS = [['청팀', '#2f6fed'], ['홍팀', '#e8553e'], ['황팀', '#e0a100'], ['녹팀', '#12a071']];

/**
 * 난이도. hp 는 팀원 한 사람 몫의 박 체력(팀 체력 = hp × 팀원 수 — 사람 수가 달라도 걸리는 시간이 비슷하다),
 * wind 는 바람의 가장 센 값(가로 가속), lift 는 박이 오르내리는 폭, seg 는 바람·높이가 바뀌는 간격(초),
 * guide 는 미리 보여 주는 길의 길이(1 이면 끝까지), limit 은 제한 시간(초),
 * charge 는 세기가 끝까지 차는 데 걸리는 ms(짧을수록 떼는 때를 맞추기 어렵다), recoil 은 던진 뒤 손이 틀어지는 폭(0.1도, 최소·최대).
 */
const BV_BAK_LEVELS = [
    'easy'   => ['name' => '쉬움',   'hp' => 110, 'wind' => 0,   'lift' => 14, 'seg' => 10, 'guide' => 1.0,  'limit' => 150, 'charge' => 1300, 'recoil' => [15, 40]],
    'normal' => ['name' => '보통',   'hp' => 150, 'wind' => 110, 'lift' => 30, 'seg' => 8,  'guide' => 0.55, 'limit' => 180, 'charge' => 1100, 'recoil' => [30, 65]],
    'hard'   => ['name' => '어려움', 'hp' => 190, 'wind' => 200, 'lift' => 46, 'seg' => 6,  'guide' => 0.28, 'limit' => 210, 'charge' => 900,  'recoil' => [45, 90]],
];

/** 로봇 팀 — 이름·색, 그리고 솜씨별 [맞힐 확률(%), 깎는 값 최소, 최대]. 로봇 하나는 BV_BAK_ROBOT_SEC 마다 던진다. */
const BV_BAK_ROBOT     = ['로봇팀', '#6b7280'];
const BV_BAK_ROBOT_SEC = 1.8;
const BV_BAK_ROBOT_LV  = [
    'easy'   => ['name' => '약함', 'hit' => 55, 'dmg' => [3, 8]],
    'normal' => ['name' => '보통', 'hit' => 65, 'dmg' => [5, 11]],
    'hard'   => ['name' => '강함', 'hit' => 75, 'dmg' => [7, 14]],
];

/** 현수막 글귀를 비워 두면 이 가운데 하나가 나온다 */
const BV_BAK_BANNERS = ['경축! 우리 팀 승리', '오늘 간식은 우리가 접수', '모두 칼퇴 하세요', '대박 나세요', '올해도 수고했어요', '우승은 역시 우리 팀'];

/* ================= 코스 · 계산 ================= */

/** 판의 생김새와 바람·높이 차례. 길이는 화면 기준(가로 330 × 세로 520)의 점 단위다. */
function bv_bak_course($level) {
    $c = BV_BAK_LEVELS[$level];
    $segs = [];
    $n = (int)ceil($c['limit'] / $c['seg']) + 1;
    $prev = 0;
    for ($i = 0; $i < $n; $i++) {
        // 첫 구간은 바람 없이 가운데 높이 — 손을 풀 틈. 그 뒤로는 앞 구간과 확실히 다르게 뽑는다
        $wind = 0;
        $lift = 0;
        if ($i > 0) {
            if ($c['wind'] > 0) $wind = random_int(-10, 10) * intdiv($c['wind'], 10);
            do { $lift = random_int(-$c['lift'], $c['lift']); } while (abs($lift - $prev) < $c['lift'] / 2);
        }
        $prev = $lift;
        $segs[] = [$wind, $lift];
    }
    return [
        'level' => $level, 'w' => 330, 'h' => 520,
        'x0' => 56, 'y0' => 452,          // 던지는 자리
        'cx' => 222, 'cy' => 140,         // 박 한가운데(높이는 구간마다 lift 만큼 오르내린다)
        'r' => 44, 'bag' => 8,            // 박·콩주머니의 반지름
        'g' => 700,                       // 중력
        'vmin' => 600, 'vmax' => 1050,    // 세기 0~100 이 이 속도 사이가 된다
        'amin' => 300, 'amax' => 880,     // 각도(0.1도) — 30도~88도
        'seg' => $c['seg'], 'segs' => $segs, 'guide' => $c['guide'], 'limit' => $c['limit'],
        'max_dmg' => BV_BAK_MAX_DMG, 'cool' => BV_BAK_COOL_MS, 'charge' => $c['charge'], 'recoil' => $c['recoil'],
    ];
}

/**
 * 그 세기로 던지려면 앞의 던지기에서 적어도 얼마나 지나야 하는가(ms). 세기는 누르고 있어야 차므로 세게 던질수록 길다.
 * 화면이 실제로 모으는 시간의 4할만 본다 — 통신이 밀려도 제대로 던진 것이 버려지지 않게.
 */
function bv_bak_gap(array $C, $p) {
    return BV_BAK_COOL_MS + $p / 100 * $C['charge'] * 0.4;
}

/** 던진 때(ms) → 그때의 [바람, 높이] */
function bv_bak_seg(array $C, $t) {
    $i = (int)floor(max(0, $t) / 1000 / $C['seg']);
    return $C['segs'][min($i, count($C['segs']) - 1)];
}

/**
 * 콩주머니 하나를 끝까지 날려 본다. static/bak.js 의 sim 과 줄 단위로 같다 — 한쪽을 고치면 다른 쪽도 고친다.
 * 돌려주는 것: hit(맞았는가), dmg(깎는 값), acc(정확도 0~1), spd(세기 0~1), steps(날아간 걸음 수)
 */
function bv_bak_sim(array $C, $t, $a10, $p) {
    [$wind, $lift] = bv_bak_seg($C, $t);
    $ang = $a10 * M_PI / 1800;
    $v   = $C['vmin'] + ($C['vmax'] - $C['vmin']) * $p / 100;
    $vx  = $v * cos($ang);
    $vy  = -$v * sin($ang);
    $x   = (float)$C['x0'];
    $y   = (float)$C['y0'];
    $cx  = $C['cx'];
    $cy  = $C['cy'] + $lift;
    $rr  = $C['r'] + $C['bag'];
    $dt  = 1 / 120;
    for ($i = 1; $i <= 480; $i++) {
        $vx += $wind * $dt;
        $vy += $C['g'] * $dt;
        $x  += $vx * $dt;
        $y  += $vy * $dt;
        $dx = $cx - $x;
        $dy = $cy - $y;
        if ($dx * $dx + $dy * $dy <= $rr * $rr) {
            $speed = sqrt($vx * $vx + $vy * $vy);
            $off   = $speed > 0 ? abs($vx * $dy - $vy * $dx) / $speed / $rr : 1;   // 가운데를 향하면 0, 스치면 1
            $acc   = max(0, 1 - $off);
            $spd   = min(1, $speed / 800);
            $dmg   = (int)max(1, round($C['max_dmg'] * (0.2 + 0.8 * $acc * $acc) * (0.3 + 0.7 * $spd)));
            return ['hit' => true, 'dmg' => $dmg, 'acc' => $acc, 'spd' => $spd, 'steps' => $i];
        }
        if ($y > $C['h'] + 20 || $x < -40 || $x > $C['w'] + 40) break;
    }
    return ['hit' => false, 'dmg' => 0, 'acc' => 0, 'spd' => 0, 'steps' => $i];
}

/* ================= 진행 ================= */

function bv_bak_init(array $opts, $playerCount, $now) {
    $c = BV_BAK_LEVELS[$opts['level']];
    // 팀 나누기 — 섞어서 한 명씩 돌아가며. 5명 두 팀이면 3·2
    $robot = !empty($opts['robot']);
    $count = $robot ? 1 : max(1, min((int)$opts['teams'], $playerCount, count(BV_BAK_TEAMS)));
    $teams = array_fill(0, $count, []);
    foreach (bv_shuffle(range(0, $playerCount - 1)) as $i => $s) $teams[$i % $count][] = $s;
    foreach ($teams as &$m) sort($m);
    unset($m);
    $max = array_map(fn($m) => count($m) * $c['hp'], $teams);   // 팀마다 박 체력
    if ($robot) { $teams[] = []; $max[] = $max[0]; }             // 로봇 팀 — 사람은 없고 체력은 사람 팀과 같다
    $banner = $opts['banner'] !== '' ? $opts['banner'] : BV_BAK_BANNERS[random_int(0, count(BV_BAK_BANNERS) - 1)];
    return [
        'v' => 1, 'kind' => 'bak', 'mode' => 'bak',
        'phase' => 'reveal', 'intro' => true, 'deadline' => $now + BV_BAK_INTRO_SEC,
        'round' => 0, 'stageNo' => 0, 'stage' => '박 터트리기', 'bouts' => [], 'elim' => [],
        'course' => bv_bak_course($opts['level']),
        'teams' => $teams,
        'max'   => $max,
        // 로봇 팀 — team 은 팀 번호, n 은 로봇 수(사람 수와 같다), at 은 마지막으로 던진 때
        'robot' => $robot ? ['team' => 1, 'lv' => $opts['robot_lv'], 'n' => $playerCount, 'dmg' => 0, 'throws' => 0, 'hits' => 0, 'at' => 0, 'last' => null] : null,
        'banner' => $banner,
        'start' => null,
        'toss' => [],     // 참가자 순번 => 던진 기록 — 저장은 bv_toss
        'bots' => [],     // 화면이 없는 참가자 순번 => ['dmg','n','hits','best','at','last']
    ];
}

/** 참가자 순번 => 지금까지의 기록(없으면 0 으로 채운 것). 화면 없는 참가자는 bots 에서 온다. */
function bv_bak_man(array $L, $seq) {
    $r = $L['bots'][$seq] ?? $L['toss'][$seq] ?? null;
    return $r ?: ['dmg' => 0, 'n' => 0, 'hits' => 0, 'best' => 0, 'last' => null, 'at' => 0];
}

/** 팀마다 깎은 값의 합 */
function bv_bak_team_dmg(array $L) {
    $out = [];
    foreach ($L['teams'] as $i => $members) {
        $sum = 0;
        foreach ($members as $s) $sum += bv_bak_man($L, $s)['dmg'];
        if (!empty($L['robot']) && $L['robot']['team'] === $i) $sum += $L['robot']['dmg'];
        $out[$i] = $sum;
    }
    return $out;
}

function bv_bak_burst(array $L) {
    foreach (bv_bak_team_dmg($L) as $i => $d) if ($d >= $L['max'][$i]) return true;
    return false;
}

function bv_bak_bot_due(array $L, $now) {
    foreach ($L['bots'] as $b) if ($now - $b['at'] >= BV_BAK_BOT_SEC) return true;
    return !empty($L['robot']) && $now - $L['robot']['at'] >= bv_bak_robot_gap($L['robot']);
}

/** 로봇 팀이 던지는 간격(초) — 로봇이 많으면 그만큼 자주. 판을 너무 자주 고쳐 쓰지 않게 0.5초 아래로는 안 내려간다(밀린 것은 한꺼번에 던진다). */
function bv_bak_robot_gap(array $R) {
    return BV_BAK_ROBOT_SEC / max(1, $R['n']);
}

function bv_bak_needs_tick(array $L, $now) {
    if ($L['phase'] === 'done') return false;
    if ($now >= $L['deadline']) return true;
    return $L['phase'] === 'pick' && (bv_bak_burst($L) || bv_bak_bot_due($L, $now));
}

/** [새 상태, 끝났는가] */
function bv_bak_tick(array $L, array $players, $now) {
    if ($L['phase'] === 'reveal') {
        if ($now < $L['deadline']) return [$L, false];
        $L['phase'] = 'pick';
        $L['intro'] = false;
        $L['round'] = 1;
        $L['start'] = $now;
        $L['deadline'] = $now + $L['course']['limit'];
        foreach ($players as $s => $p) {
            if (($p['email'] ?? '') !== '') continue;
            // 첫 던지기는 저마다 조금씩 어긋나게
            $L['bots'][$s] = ['dmg' => 0, 'n' => 0, 'hits' => 0, 'best' => 0, 'last' => null, 'at' => $now + random_int(0, 12) / 10];
        }
        if (!empty($L['robot'])) $L['robot']['at'] = $now + 1.0;   // 사람이 첫 콩주머니를 집을 틈
        return [$L, false];
    }
    if ($L['phase'] !== 'pick') return [$L, false];

    // 화면 없는 참가자 몫 — 밀린 만큼 던진다(오래 아무도 안 물었어도 한 번에 여섯 번까지만)
    foreach ($L['bots'] as $s => $b) {
        for ($k = 0; $k < 6 && $now - $b['at'] >= BV_BAK_BOT_SEC && !bv_bak_burst($L); $k++) {
            $b['at'] += BV_BAK_BOT_SEC;
            $b['n']++;
            $d = random_int(1, 100) <= 65 ? random_int(3, 13) : 0;   // 셋에 둘은 맞힌다. 정통으로는 못 맞힌다
            if ($d) { $b['hits']++; $b['dmg'] += $d; $b['best'] = max($b['best'], $d); }
            $b['last'] = [$b['n'], (int)round(($b['at'] - $L['start']) * 1000), 0, 0, $d];
            $L['bots'][$s] = $b;
        }
        if ($now - $b['at'] >= BV_BAK_BOT_SEC) { $b['at'] = $now; $L['bots'][$s] = $b; }
    }
    // 로봇 팀 몫 — 밀린 만큼 던진다(한 번에 로봇 하나가 여섯 번 던질 만큼까지만)
    if (!empty($L['robot'])) {
        $R   = $L['robot'];
        $lv  = BV_BAK_ROBOT_LV[$R['lv']];
        $gap = bv_bak_robot_gap($R);
        for ($k = 0; $k < 6 * $R['n'] && $now - $R['at'] >= $gap && !bv_bak_burst($L); $k++) {
            $R['at'] += $gap;
            $R['throws']++;
            $d = random_int(1, 100) <= $lv['hit'] ? random_int($lv['dmg'][0], $lv['dmg'][1]) : 0;
            if ($d) { $R['hits']++; $R['dmg'] += $d; }
            $R['last'] = [$R['throws'], (int)round(($R['at'] - $L['start']) * 1000), 0, 0, $d];
            $L['robot'] = $R;
        }
        if ($now - $R['at'] >= $gap) { $R['at'] = $now; $L['robot'] = $R; }
    }
    if ($now >= $L['deadline'] || bv_bak_burst($L)) return [bv_bak_finish($L, $players, $now), true];
    return [$L, false];
}

/**
 * 화면이 알려 온 던지기 하나를 적는다. 돌려주는 것은 [새 상태, 결과|null] — 받아 주지 않았으면 null.
 * $t 는 던진 때(시작부터 ms). 서버 시계에서 너무 벗어나면 서버 시계로 맞춘다.
 */
function bv_bak_report(array $L, $seq, $t, $a10, $p, $now) {
    if ($L['phase'] !== 'pick' || isset($L['bots'][$seq])) return [$L, null];
    $C = $L['course'];
    $elapsed = (int)round(($now - $L['start']) * 1000);
    $t = (int)$t;
    if ($t > $elapsed + 300 || $t < $elapsed - 5000) $t = $elapsed;   // 날아가는 데 길어야 4초다
    $r = bv_bak_man($L, $seq);
    $a10 = max($C['amin'], min($C['amax'], (int)$a10));
    $p   = max(0, min(100, (int)$p));
    if ($r['last'] !== null && $t - $r['last'][1] < bv_bak_gap($C, $p)) return [$L, null];   // 너무 자주 던졌다(세게 던질수록 오래 모아야 한다)
    $shot = bv_bak_sim($C, $t, $a10, $p);
    $r['n']++;
    if ($shot['hit']) {
        $r['hits']++;
        $r['dmg'] += $shot['dmg'];
        $r['best'] = max($r['best'], $shot['dmg']);
    }
    $r['last'] = [$r['n'], $t, $a10, $p, $shot['dmg']];
    $r['at']   = $now;
    $L['toss'][$seq] = $r;
    return [$L, $shot];
}

/**
 * 끝 — 팀 순위(많이 깎은 비율 순, 다 깎았으면 터진 것)를 정하고, 그 차례로 사람을 세운다.
 * 팀 안에서는 많이 깎은 사람이 앞이다. 같으면 추첨.
 */
function bv_bak_finish(array $L, array $players, $now) {
    $dmg  = bv_bak_team_dmg($L);
    $luck = array_flip(bv_shuffle(array_keys($L['teams'])));
    $rank = array_keys($L['teams']);
    usort($rank, function ($a, $b) use ($dmg, $L, $luck) {
        $ra = min(1, $dmg[$a] / $L['max'][$a]);
        $rb = min(1, $dmg[$b] / $L['max'][$b]);
        return [$rb, $luck[$a]] <=> [$ra, $luck[$b]];
    });
    $pl    = array_flip(bv_shuffle(array_keys($players)));
    $order = [];
    $men   = [];
    foreach ($players as $s => $_) $men[$s] = bv_bak_man($L, $s);
    foreach ($rank as $ti) {
        $m = $L['teams'][$ti];
        usort($m, fn($a, $b) => [$men[$b]['dmg'], $pl[$a]] <=> [$men[$a]['dmg'], $pl[$b]]);
        foreach ($m as $s) $order[] = $s;
    }
    $L['order'] = $order;
    $L['rank']  = $rank;
    $L['team_dmg'] = $dmg;
    $L['burst'] = $dmg[$rank[0]] >= $L['max'][$rank[0]];
    $L['took']  = (int)round(($now - $L['start']) * 1000);
    $L['men']   = array_map(fn($r) => [$r['dmg'], $r['n'], $r['hits'], $r['best']], $men);
    // 혼자 하기 — 제한 시간 안에 터트렸는가. 로봇과 붙었으면 로봇보다 먼저여야 한다
    if (count($players) === 1) $L['pass'] = $L['burst'] && $rank[0] === 0;
    $L['phase'] = 'done';
    return $L;
}

/** 결과에 같이 남길 것 — 끝난 화면이 팀 순위·기록을 보여 준다 */
function bv_bak_meta(array $L) {
    return [
        'level' => $L['course']['level'], 'teams' => $L['teams'], 'rank' => $L['rank'], 'max' => $L['max'],
        'team_dmg' => $L['team_dmg'], 'burst' => $L['burst'], 'took' => $L['took'], 'men' => $L['men'], 'banner' => $L['banner'],
        // 로봇 팀이 있었으면 그 팀 번호와 솜씨·던진 기록 [깎은 값, 던진 횟수, 맞힌 횟수, 로봇 수]
        'robot' => empty($L['robot']) ? null : ['team' => $L['robot']['team'], 'lv' => $L['robot']['lv'],
                                                'rec' => [$L['robot']['dmg'], $L['robot']['throws'], $L['robot']['hits'], $L['robot']['n']]],
    ];
}

/** 화면에 줄 모양. 코스는 화면이 달라고 할 때만 싣는다. */
function bv_bak_view(array $L, array $players, $mySeq, $now, $withCourse) {
    $C   = $L['course'];
    $run = $L['phase'] === 'pick';
    $dmg = bv_bak_team_dmg($L);
    $teams = [];
    $teamOf = [];
    foreach ($L['teams'] as $i => $m) {
        $bot  = !empty($L['robot']) && $L['robot']['team'] === $i ? $L['robot'] : null;
        $name = $bot ? BV_BAK_ROBOT : BV_BAK_TEAMS[$i];
        $teams[] = ['name' => $name[0], 'color' => $name[1], 'members' => $m, 'max' => $L['max'][$i], 'dmg' => min($dmg[$i], $L['max'][$i]),
                    // 로봇 팀 — 로봇 수·솜씨와, 화면이 콩주머니를 그리는 데 쓸 마지막 던지기
                    'robot' => $bot ? ['n' => $bot['n'], 'lv' => BV_BAK_ROBOT_LV[$bot['lv']]['name'], 'hits' => $bot['hits'], 'throws' => $bot['throws'], 'last' => $bot['last']] : null];
        foreach ($m as $s) $teamOf[$s] = $i;
    }
    $men = [];
    foreach ($players as $s => $p) {
        $r = bv_bak_man($L, $s);
        $men[] = ['team' => $teamOf[$s], 'dmg' => $r['dmg'], 'n' => $r['n'], 'hits' => $r['hits'], 'last' => $r['last'],
                  'on' => isset($L['bots'][$s]) ? $run : ($r['n'] > 0 && $now - $r['at'] <= BV_BAK_STALE_SEC)];
    }
    return [
        'kind' => 'bak', 'mode' => 'bak', 'phase' => $L['phase'], 'intro' => !empty($L['intro']),
        'round' => $L['round'], 'stage' => $L['stage'],
        'left_ms'  => (int)max(0, round(($L['deadline'] - $now) * 1000)),
        'total_ms' => (int)((!empty($L['intro']) ? BV_BAK_INTRO_SEC : $C['limit']) * 1000),
        'bouts' => [], 'out' => [], 'picked' => [], 'my_pick' => null,
        'can_pick' => $mySeq !== null,
        'host_picked' => false, 'my_host_pick' => null, 'can_host_pick' => false, 'last' => null, 'question' => null,
        'level' => $C['level'],
        'elapsed_ms' => $run ? (int)round(($now - $L['start']) * 1000) : 0,
        'teams' => $teams,
        'my_team' => $mySeq !== null ? $teamOf[$mySeq] : null,
        'men' => $men,
        'solo' => count($players) === 1,
        'vs_robot' => !empty($L['robot']),
        'banner' => $L['banner'],
        'course' => $withCourse ? $C : null,
    ];
}

/* ================= DB ================= */

/** bv_toss 에 적어 둔 기록을 읽어 $L['toss'] 에 얹는다. $seq 를 주면 그 사람 것만. */
function bv_bak_load(PDO $pdo, $gameId, array $L, $seq = null) {
    $sql = "SELECT seq, dmg, n, hits, best, last_t, last_a, last_p, last_d, at_ms FROM bv_toss WHERE game_id = ?" . ($seq === null ? '' : ' AND seq = ?');
    $st  = $pdo->prepare($sql);
    $st->execute($seq === null ? [$gameId] : [$gameId, (int)$seq]);
    $L['toss'] = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $L['toss'][(int)$r['seq']] = [
            'dmg' => (int)$r['dmg'], 'n' => (int)$r['n'], 'hits' => (int)$r['hits'], 'best' => (int)$r['best'],
            'last' => [(int)$r['n'], (int)$r['last_t'], (int)$r['last_a'], (int)$r['last_p'], (int)$r['last_d']],
            'at' => $r['at_ms'] / 1000,
        ];
    }
    return $L;
}

/** 판에 저장할 모양 — 던진 기록(toss)은 bv_toss 에 있으므로 뺀다 */
function bv_bak_pack(array $L) {
    $L['toss'] = [];
    return json_encode($L, JSON_UNESCAPED_UNICODE);
}

/**
 * 던지기 알림(live/throw) — 콩주머니가 떨어질 때마다 화면이 부른다.
 * 판(bv_game)은 읽기만 하고 자기 줄(bv_toss)만 쓴다. 돌려주는 것은 서버가 계산한 결과(받아 주지 않았으면 null).
 */
function bv_live_throw(PDO $pdo, array $me, $id, $t, $a10, $p) {
    $row = bv_live_step($pdo, $id);   // 시작 시각이 지났으면 먼저 시작시킨다
    if ($row['kind'] !== 'bak') throw new BvError('박 터트리기가 아닙니다');
    if ($row['status'] !== 'live') return null;   // 그 사이 끝났으면 조용히 넘어간다 — 화면은 곧 결과를 받는다
    $players = json_decode((string)$row['players'], true) ?: [];
    $seq = bv_live_my_seq($players, $me);
    if ($seq === null) throw new BvError('이 판의 참가자가 아닙니다', 403);
    $L = bv_bak_load($pdo, $row['id'], json_decode((string)$row['live'], true), $seq);
    [$L, $shot] = bv_bak_report($L, $seq, $t, $a10, $p, microtime(true));
    if ($shot === null) return null;
    $r = $L['toss'][$seq];
    bv_upsert($pdo, 'bv_toss', [
        'game_id' => $row['id'], 'seq' => $seq, 'dmg' => $r['dmg'], 'n' => $r['n'], 'hits' => $r['hits'], 'best' => $r['best'],
        'last_t' => $r['last'][1], 'last_a' => $r['last'][2], 'last_p' => $r['last'][3], 'last_d' => $r['last'][4],
        'at_ms' => (int)round($r['at'] * 1000),
    ], ['game_id', 'seq']);
    return ['hit' => $shot['hit'], 'dmg' => $shot['dmg']];
}
