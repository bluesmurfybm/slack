<?php
/**
 * BlueVegas 실시간 놀이 — 가위바위보 · OX 퀴즈 · 장애물 레이스(lib/dash.php).
 *
 *  다른 놀이는 서버가 결과를 한 번에 뽑고 화면은 그것을 보여 주기만 한다. 여기는 다르다 —
 *  참가자가 각자 화면에서 손(또는 O/X)을 내고, 판마다 누가 살아남는지가 그 선택으로 정해진다.
 *
 *  진행 상태는 bv_game.live(JSON) 한 칸에 든다. 웹소켓은 쓰지 않는다 — 화면이 1초마다 묻고(api: live),
 *  묻는 요청이 올 때 시간이 다 됐으면 그 자리에서 다음 단계로 넘긴다(bv_live_tick). 따로 도는 배치가 없다.
 *
 *      lobby(판 status=ready) → [시작] → reveal(곧 시작) → pick(내는 시간) → reveal(공개) → pick → … → done
 *
 *  한 판(round)에 여러 '대결(bout)'이 같이 돈다. 방식마다 대결을 짜는 법만 다르고 판정은 넷뿐이다.
 *    multi — 여럿이 같이 낸다. 손이 딱 두 가지면 진 손이 탈락, 한 가지·세 가지면 비김
 *    duel  — 둘이 낸다. 이기면 1승, 정한 승수(need)를 먼저 채우면 상대가 탈락
 *    host  — 주최자의 손을 이긴 사람만 남는다. 아무도 못 이기면 무효(다시)
 *    ox    — 정답을 맞힌 사람만 남는다. 아무도 못 맞히면 무효(다음 문제)
 *
 *  끝나면 탈락한 순서로 순위를 매기고(늦게 탈락할수록 높다), 좋은 상품부터 순위대로 준다.
 *  결과는 다른 놀이와 같은 모양(slots·assign)으로 저장해 결과 표·통계·지급 표시를 그대로 쓴다.
 *
 *  안 낸 사람: 가위바위보는 서버가 아무 손이나 대신 낸다(판이 멈추지 않게). OX 는 틀린 것으로 본다.
 *  포털에 없는 참가자(이메일 없음)는 자기 화면이 없으므로 늘 서버가 대신 낸다.
 */

require_once __DIR__ . '/ox_bank.php';
require_once __DIR__ . '/dash.php';   // 장애물 레이스 — 판이 없고 한 번 달려 시간으로 순위를 매긴다
require_once __DIR__ . '/bak.php';    // 박 터트리기 — 팀끼리 콩주머니를 던져 먼저 터트린다
require_once __DIR__ . '/dart.php';   // 풍선 다트 — 다트를 던져 먼저 터트린 사람이 그 풍선의 것을 받는다

const BV_LIVE_KINDS = ['rps', 'ox', 'dash', 'bak', 'dart'];
const BV_LIVE_EXT   = ['dash' => 'bv_run', 'bak' => 'bv_toss', 'dart' => 'bv_toss'];   // 진행을 판 밖(한 사람 한 줄)에 적는 놀이 => 그 표

/**
 * 혼자 하기(참가자 1명) — 상대가 없으니 '도전'이 된다. 성공하면 가장 좋은 것을, 실패하면 가장 나쁜 것을 받는다.
 *   가위바위보: 컴퓨터와 붙어 정한 승수를 먼저 채운다      OX: 문제 BV_OX_SOLO[0]개 가운데 [1]개 이상 맞힌다
 *   장애물 레이스: 목표 기록(무사고 기록 × BV_DASH_SOLO) 안에 들어온다      박 터트리기: 제한 시간 안에 터트린다
 */
const BV_OX_SOLO   = [5, 3];
const BV_DASH_SOLO = 1.15;

/**
 * 로봇과 대결(옵션 robot, 솜씨 robot_lv) — 혼자 하는 판에서 기록 도전 대신 로봇과 겨룬다. 로봇은 참가자가 아니다(상품을 받지 않는다).
 *   가위바위보: 혼자면 늘 컴퓨터와 붙는다(옵션 없이)        OX: 로봇도 같은 문제를 푼다 — 더 많이 맞히면 성공, 같으면 한 문제씩 더(연장)
 *   장애물 레이스: 로봇 차가 같이 달린다 — 먼저 들어오면 성공     풍선 다트: 로봇이 좋은 풍선부터 가져간다(lib/dart.php)
 *   박 터트리기: 로봇 팀과 붙는다. 여럿이 한 팀이 되어 붙을 수도 있다(lib/bak.php)
 * 솜씨 이름은 BV_BAK_ROBOT_LV 의 것(약함·보통·강함)을 같이 쓴다.
 */
const BV_OX_ROBOT   = ['easy' => 45, 'normal' => 60, 'hard' => 75];                          // 로봇이 한 문제를 맞힐 확률(%)
const BV_OX_ROBOT_EXTRA = 5;                                                               // 비기면 이만큼까지 더 푼다. 그래도 비기면 성공으로 친다
const BV_DASH_ROBOT = ['easy' => [125, 140], 'normal' => [108, 120], 'hard' => [96, 106]];   // 로봇의 기록 — 무사고 기록의 몇 %(최소·최대)
const BV_RPS_MODES  = [
    'duel'  => '1:1 토너먼트',
    'group' => '그룹 예선 → 결승',
    'all'   => '전체 서바이벌',
    'host'  => '주최자와 한판',
];
const BV_HANDS = ['r', 's', 'p'];   // 바위 · 가위 · 보

const BV_LIVE_INTRO_SEC  = 5;     // 시작을 누른 뒤 첫 판까지
const BV_LIVE_REVEAL_SEC = ['rps' => 4, 'ox' => 6];
const BV_LIVE_MAX_ROUNDS = ['rps' => 60, 'ox' => 40];   // 이만큼 해도 안 끝나면 남은 사람끼리 추첨한다
const BV_ONLINE_SEC      = 12;    // 이 안에 화면이 물어 왔으면 '접속 중'

function bv_is_live_kind($kind) {
    return in_array($kind, BV_LIVE_KINDS, true);
}

/** 화면이 보낸 옵션을 다듬는다. 모르는 값은 기본값으로. */
function bv_clean_opts($kind, $in) {
    $in = is_array($in) ? $in : [];
    $pick = function ($v, array $allowed, $default) {
        return in_array((int)$v, $allowed, true) ? (int)$v : $default;
    };
    $robot = ['robot' => empty($in['robot']) ? 0 : 1,
              'robot_lv' => isset(BV_BAK_ROBOT_LV[(string)($in['robot_lv'] ?? '')]) ? (string)$in['robot_lv'] : 'normal'];
    if ($kind === 'rps') {
        $mode = (string)($in['mode'] ?? 'all');
        return [
            'mode'       => isset(BV_RPS_MODES[$mode]) ? $mode : 'all',
            'best_of'    => $pick($in['best_of'] ?? 3, [1, 3, 5], 3),          // 1:1 — 몇 판으로 승부를 가를지
            'group_size' => max(2, min(8, (int)($in['group_size'] ?? 4))),     // 그룹 — 한 조에 몇 명
            'pick_sec'   => $pick($in['pick_sec'] ?? 8, [5, 8, 12], 8),
        ];
    }
    if ($kind === 'wheel') {
        // 돌림판 — 뽑힌 칸을 다음부터 빼고 돌릴지(1, 칸이 점점 줄어든다) 그대로 둘지(0, 같은 것이 또 나올 수 있다)
        // catch — 멈출 즈음 바늘이 칸 경계의 못에 걸려 넘어갈 듯 말 듯 하는 정도(0 없음 · 1 약하게 · 2 보통 · 3 세게). 연출일 뿐 결과와는 무관하다
        // face — 판에 적는 것. prize: 상품·등수(사람이 차례로 돌려 상품을 뽑는다) · name: 사람 이름(상품마다 돌려 받을 사람을 뽑는다)
        // from_last — 이름 판에서 뽑는 순서. 0: 적은 순서대로(1등부터) · 1: 마지막 것부터(1등이 맨 나중)
        return ['remove' => isset($in['remove']) && !(int)$in['remove'] ? 0 : 1,
                'catch'  => isset($in['catch']) ? max(0, min(3, (int)$in['catch'])) : 2,
                'face'   => ($in['face'] ?? '') === 'name' ? 'name' : 'prize',
                'from_last' => empty($in['from_last']) ? 0 : 1];
    }
    if ($kind === 'ox') {
        return ['pick_sec' => $pick($in['pick_sec'] ?? 12, [8, 12, 20], 12)] + $robot;
    }
    if ($kind === 'dash') {
        $level = (string)($in['level'] ?? 'easy');
        return ['level' => isset(BV_DASH_LEVELS[$level]) ? $level : 'easy'] + $robot;   // 기본은 쉬움 — 처음 하는 사람도 들어올 수 있게
    }
    if ($kind === 'dart') {
        $dist = (string)($in['dist'] ?? 'mid');
        return ['dist' => isset(BV_DART_DIST[$dist]) ? $dist : 'mid',   // 던지는 거리 = 난이도
                'balloons' => max(0, min(BV_DART_MAX, (int)($in['balloons'] ?? 0))),             // 풍선 갯수. 0 이면 참가자 수만큼
                'darts'    => max(0, min(BV_DART_MAX_DARTS, (int)($in['darts'] ?? 5))),            // 한 사람이 던질 수 있는 다트 수. 0 이면 무제한
                'time'     => $pick($in['time'] ?? 60, BV_DART_TIMES, 60)] + $robot;               // 제한 시간(초)
    }
    if ($kind === 'bak') {
        $level = (string)($in['level'] ?? 'easy');
        return [
            'level'  => isset(BV_BAK_LEVELS[$level]) ? $level : 'easy',
            'teams'  => $pick($in['teams'] ?? 2, [2, 3, 4], 2),
            'banner' => trim(bv_clip($in['banner'] ?? '', 16)),   // 박이 터지면 펼쳐지는 현수막 글귀. 비우면 아무거나
            'robot'    => empty($in['robot']) ? 0 : 1,            // 로봇과 대결 — 사람은 한 팀, 맞은편은 로봇 팀
            'robot_lv' => isset(BV_BAK_ROBOT_LV[(string)($in['robot_lv'] ?? '')]) ? (string)$in['robot_lv'] : 'normal',
        ];
    }
    return [];
}

/** $a 가 $b 를 이기는가 — 바위>가위, 가위>보, 보>바위 */
function bv_rps_beats($a, $b) {
    return ($a === 'r' && $b === 's') || ($a === 's' && $b === 'p') || ($a === 'p' && $b === 'r');
}

/* ================= 대결 짜기 ================= */

function bv_bout($type, array $members, $label = '', $need = 1) {
    $b = ['type' => $type, 'label' => $label, 'members' => array_values($members), 'alive' => array_values($members),
          'done' => count($members) <= 1];
    if ($type === 'duel') {
        $b['need'] = $need;
        $b['wins'] = [];
        foreach ($members as $s) $b['wins'][$s] = 0;
    }
    return $b;
}

/** 1:1 — 앞에서부터 둘씩. 한 명이 남으면 부전승(혼자인 대결은 처음부터 끝나 있다) */
function bv_duel_bouts(array $seqs, $need) {
    $bouts = [];
    foreach (array_chunk($seqs, 2) as $pair) $bouts[] = bv_bout('duel', $pair, count($pair) < 2 ? '부전승' : '', $need);
    return $bouts;
}

function bv_duel_stage_label($count) {
    if ($count <= 2) return '결승';
    if ($count <= 4) return '준결승';
    $size = 8;
    while ($size < $count) $size *= 2;   // 7명이면 한 명이 부전승인 8강이다
    return $size . '강';
}

/** 시작 상태. 자리는 섞어서 짠다(누가 누구와 붙을지·어느 조인지). */
function bv_live_init($kind, array $opts, $playerCount, $now) {
    if ($kind === 'dash') return bv_dash_init($opts, $now, $playerCount);
    if ($kind === 'bak')  return bv_bak_init($opts, $playerCount, $now);
    if ($kind === 'dart') return bv_dart_init($opts, $now, $playerCount);
    $seqs = bv_shuffle(range(0, $playerCount - 1));
    $mode = $kind === 'ox' ? 'ox' : $opts['mode'];
    // 혼자 하는 가위바위보는 컴퓨터와 붙는다('주최자와 한판'은 주최자가 상대라 그대로 둔다)
    if ($kind === 'rps' && $playerCount === 1 && $mode !== 'host') $mode = 'cpu';
    $L = [
        'v' => 1, 'kind' => $kind, 'mode' => $mode,
        'phase' => 'reveal', 'intro' => true, 'deadline' => $now + BV_LIVE_INTRO_SEC,
        'round' => 0, 'stageNo' => 0, 'stage' => '',
        'bouts' => [], 'picks' => [], 'hostPick' => null, 'last' => null,
        'elim' => [],      // 탈락한 순서대로, 같은 판에 떨어진 사람끼리 한 묶음
        'used' => [], 'q' => null,   // OX — 낸 문제 번호들, 지금 문제
    ];
    if ($mode === 'cpu') {
        $need = intdiv($opts['best_of'], 2) + 1;
        $L['bouts'] = [['type' => 'cpu', 'label' => '', 'members' => [0], 'alive' => [0], 'done' => false, 'need' => $need, 'wins' => [0, 0]]];   // wins — [나, 컴퓨터]
        $L['stage'] = '컴퓨터와 한판';
        return $L;
    }
    if ($mode === 'ox' && $playerCount === 1) {
        $b = bv_bout('ox', [0]);
        $b['done'] = false;   // 혼자라도 문제를 다 풀 때까지는 끝나지 않는다
        $L['bouts'] = [$b];
        $L['solo']  = ['n' => BV_OX_SOLO[0], 'need' => BV_OX_SOLO[1], 'right' => 0];
        if (!empty($opts['robot'])) $L['solo']['robot'] = ['lv' => $opts['robot_lv'], 'right' => 0];   // 로봇도 같이 푼다
        $L['stage'] = 'OX 퀴즈 도전';
        return $L;
    }
    if ($mode === 'duel') {
        $L['bouts'] = bv_duel_bouts($seqs, intdiv($opts['best_of'], 2) + 1);
        $L['stage'] = bv_duel_stage_label($playerCount);
    } elseif ($mode === 'group') {
        $groups = (int)ceil($playerCount / $opts['group_size']);
        if ($groups <= 1) {
            $L['bouts'] = [bv_bout('multi', $seqs, '결승')];
            $L['stage'] = '결승';
        } else {
            // 고르게 나눈다 — 4명씩 9명이면 4·4·1 이 아니라 3·3·3
            $buckets = array_fill(0, $groups, []);
            foreach ($seqs as $i => $s) $buckets[$i % $groups][] = $s;
            foreach ($buckets as $i => $m) $L['bouts'][] = bv_bout('multi', $m, chr(65 + $i) . '조');
            $L['stage'] = '조별 예선';
        }
    } else {
        sort($seqs);
        $L['bouts'] = [bv_bout($mode === 'all' ? 'multi' : $mode, $seqs)];
        $L['stage'] = $mode === 'host' ? '주최자와 한판' : ($mode === 'ox' ? 'OX 퀴즈' : '전체 서바이벌');
    }
    return $L;
}

/* ================= 진행 ================= */

/** 아직 대결 중인 사람들 */
function bv_live_active(array $L) {
    $out = [];
    foreach ($L['bouts'] as $b) if (!$b['done']) foreach ($b['alive'] as $s) $out[] = $s;
    return $out;
}

/** 낼 사람이 다 냈는가 — 다 냈으면 시간을 기다리지 않고 바로 공개한다. 화면이 없는 사람(이메일 없음)은 세지 않는다. */
function bv_live_all_in(array $L, array $players) {
    if ($L['phase'] !== 'pick') return false;
    if ($L['mode'] === 'host' && $L['hostPick'] === null) return false;
    $waiting = 0;
    foreach (bv_live_active($L) as $s) {
        if (($players[$s]['email'] ?? '') === '') continue;
        if (!isset($L['picks'][$s])) return false;
        $waiting++;
    }
    return $waiting > 0 || $L['mode'] === 'host';
}

function bv_live_needs_tick(array $L, array $players, $now) {
    if ($L['kind'] === 'dash') return bv_dash_needs_tick($L, $now);
    if ($L['kind'] === 'bak')  return bv_bak_needs_tick($L, $now);
    if ($L['kind'] === 'dart') return bv_dart_needs_tick($L, $players, $now);
    if ($L['phase'] === 'done') return false;
    return $now >= $L['deadline'] || bv_live_all_in($L, $players);
}

/**
 * 시간이 됐으면 다음 단계로 넘긴다. 돌려주는 것은 [새 상태, 끝났는가].
 * 한 번에 여러 단계를 건너뛰지 않는다 — 공개 화면을 아무도 못 보고 지나가면 안 된다.
 */
function bv_live_tick(array $L, array $players, array $opts, $now) {
    if ($L['kind'] === 'dash') return bv_dash_tick($L, $players, $now);
    if ($L['kind'] === 'bak')  return bv_bak_tick($L, $players, $now);
    if ($L['kind'] === 'dart') return bv_dart_tick($L, $players, $now);
    if ($L['phase'] === 'pick' && ($now >= $L['deadline'] || bv_live_all_in($L, $players))) {
        return [bv_live_resolve($L, $players, $now), false];
    }
    if ($L['phase'] === 'reveal' && $now >= $L['deadline']) {
        return bv_live_advance($L, $opts, $now);
    }
    return [$L, false];
}

/** 이번 판을 판정한다 → 공개(reveal) 단계 */
function bv_live_resolve(array $L, array $players, $now) {
    $kind  = $L['kind'];
    $hands = [];   // 참가자 순번 => 낸 것 (OX 에서 안 냈으면 null)
    $auto  = [];   // 서버가 대신 낸 사람
    foreach (bv_live_active($L) as $s) {
        if (isset($L['picks'][$s])) { $hands[$s] = $L['picks'][$s]; continue; }
        $guest = ($players[$s]['email'] ?? '') === '';
        if ($kind === 'ox') {
            $hands[$s] = $guest ? (random_int(0, 1) ? 'o' : 'x') : null;   // 화면이 있는데 안 낸 사람은 틀린 것
        } else {
            $hands[$s] = BV_HANDS[random_int(0, 2)];
        }
        $auto[] = $s;
    }
    $host = null;
    if ($L['mode'] === 'host') $host = $L['hostPick'] ?? BV_HANDS[random_int(0, 2)];
    if ($L['mode'] === 'cpu')  $host = BV_HANDS[random_int(0, 2)];   // 컴퓨터의 손 — 내는 시간이 끝난 뒤에야 뽑는다
    $answer = $kind === 'ox' ? BV_OX_BANK[$L['q']]['a'] : null;

    $outAll = [];
    $notes  = [];   // 대결마다 한 줄 — 화면이 그대로 보여 준다
    foreach ($L['bouts'] as $i => $b) {
        if ($b['done']) { $notes[$i] = null; continue; }
        $out = [];
        $note = ['draw' => false];
        if ($b['type'] === 'multi') {
            $kinds = array_values(array_unique(array_map(fn($s) => $hands[$s], $b['alive'])));
            if (count($kinds) === 2) {
                $win = bv_rps_beats($kinds[0], $kinds[1]) ? $kinds[0] : $kinds[1];
                foreach ($b['alive'] as $s) if ($hands[$s] !== $win) $out[] = $s;
                $note['win'] = $win;
            } else {
                $note['draw'] = true;
            }
        } elseif ($b['type'] === 'duel') {
            [$a, $c] = $b['alive'];
            if ($hands[$a] === $hands[$c]) {
                $note['draw'] = true;
            } else {
                $w = bv_rps_beats($hands[$a], $hands[$c]) ? $a : $c;
                $b['wins'][$w]++;
                $note['winner'] = $w;
                if ($b['wins'][$w] >= $b['need']) $out[] = $w === $a ? $c : $a;
            }
        } elseif ($b['type'] === 'cpu') {
            $mine = $hands[$b['alive'][0]];
            if ($mine === $host) {
                $note['draw'] = true;
            } else {
                $won = bv_rps_beats($mine, $host);
                $b['wins'][$won ? 0 : 1]++;
                $note['won'] = $won;
                if (max($b['wins']) >= $b['need']) { $b['done'] = true; $L['pass'] = $b['wins'][0] >= $b['need']; }
            }
        } elseif (isset($L['solo'])) {   // 혼자 푸는 OX — 틀려도 떨어지지 않고 맞힌 수만 센다
            $right = $hands[$b['alive'][0]] === $answer;
            if ($right) $L['solo']['right']++;
            $note['right'] = $right;
            if (isset($L['solo']['robot'])) {
                // 로봇과 대결 — 로봇도 답한다. 정한 문제 수를 다 풀었을 때 더 많이 맞힌 쪽이 이기고, 같으면 한 문제씩 더 푼다
                $bot = random_int(1, 100) <= BV_OX_ROBOT[$L['solo']['robot']['lv']];
                if ($bot) $L['solo']['robot']['right']++;
                $note['robot'] = $bot;
                $me = $L['solo']['right'];
                $it = $L['solo']['robot']['right'];
                if ($L['round'] >= $L['solo']['n'] && ($me !== $it || $L['round'] >= $L['solo']['n'] + BV_OX_ROBOT_EXTRA)) { $b['done'] = true; $L['pass'] = $me >= $it; }
            } elseif ($L['round'] >= $L['solo']['n']) { $b['done'] = true; $L['pass'] = $L['solo']['right'] >= $L['solo']['need']; }
        } elseif ($b['type'] === 'host') {
            $keep = array_values(array_filter($b['alive'], fn($s) => bv_rps_beats($hands[$s], $host)));
            if ($keep) $out = array_values(array_diff($b['alive'], $keep));
            else $note['draw'] = true;   // 아무도 못 이겼다 — 다 떨어뜨리면 남는 사람이 없으니 무효
        } else {   // ox
            $keep = array_values(array_filter($b['alive'], fn($s) => $hands[$s] === $answer));
            if ($keep) $out = array_values(array_diff($b['alive'], $keep));
            else $note['draw'] = true;
        }
        if ($out) {
            $b['alive'] = array_values(array_diff($b['alive'], $out));
            $outAll = array_merge($outAll, $out);
        }
        if (count($b['alive']) <= 1 && count($b['members']) > 1) $b['done'] = true;   // 혼자 하는 대결은 위에서 끝을 정한다
        $L['bouts'][$i] = $b;
        $notes[$i] = $note;
    }
    if ($outAll) $L['elim'][] = array_values($outAll);

    $L['last'] = ['round' => $L['round'], 'hands' => $hands, 'auto' => $auto, 'host' => $host, 'out' => array_values($outAll), 'bouts' => $notes];
    if ($kind === 'ox') {
        $L['last']['answer'] = $answer;
        $L['last']['note']   = BV_OX_BANK[$L['q']]['n'];
    }
    $L['picks'] = [];
    $L['hostPick'] = null;
    $L['intro'] = false;
    $L['phase'] = 'reveal';
    $L['deadline'] = $now + BV_LIVE_REVEAL_SEC[$kind];
    return $L;
}

/** 공개가 끝났다 → 다음 판, 다음 단계(8강 → 준결승, 예선 → 결승), 또는 끝 */
function bv_live_advance(array $L, array $opts, $now) {
    $open = false;
    foreach ($L['bouts'] as $b) if (!$b['done']) $open = true;

    if (!$open) {
        $winners = [];
        foreach ($L['bouts'] as $b) $winners[] = $b['alive'][0];
        if (count($winners) === 1) return [bv_live_finish($L), true];
        $L['stageNo']++;
        if ($L['mode'] === 'duel') {
            $L['bouts'] = bv_duel_bouts($winners, intdiv($opts['best_of'], 2) + 1);
            $L['stage'] = bv_duel_stage_label(count($winners));
        } else {   // group — 조 1등끼리 결승
            $L['bouts'] = [bv_bout('multi', $winners, '결승')];
            $L['stage'] = '결승';
        }
    }

    // 너무 오래 끌면(계속 비기거나, OX 문제가 바닥나면) 남은 사람끼리 추첨으로 끝낸다
    $bankOut = $L['kind'] === 'ox' && count($L['used']) >= count(BV_OX_BANK);
    if ($L['round'] >= BV_LIVE_MAX_ROUNDS[$L['kind']] || $bankOut) {
        return [bv_live_finish(bv_live_force($L)), true];
    }

    $L['round']++;
    if ($L['kind'] === 'ox') {
        $free = array_values(array_diff(array_keys(BV_OX_BANK), $L['used']));
        $L['q'] = $free[random_int(0, count($free) - 1)];
        $L['used'][] = $L['q'];
    }
    $L['phase'] = 'pick';
    $L['intro'] = false;
    $L['picks'] = [];
    $L['hostPick'] = null;
    $L['deadline'] = $now + $opts['pick_sec'];
    return [$L, false];
}

/** 남은 사람 가운데 한 명만 남기고 나머지를 한 묶음으로 떨어뜨린다(추첨) */
function bv_live_force(array $L) {
    $left = [];
    foreach ($L['bouts'] as $b) foreach ($b['alive'] as $s) $left[] = $s;
    $left = bv_shuffle($left);
    $winner = array_shift($left);
    if ($left) $L['elim'][] = $left;
    $L['bouts'] = [bv_bout('multi', [$winner], '추첨')];
    $L['forced'] = true;
    return $L;
}

function bv_live_finish(array $L) {
    $L['phase'] = 'done';
    $L['picks'] = [];
    $L['hostPick'] = null;
    return $L;
}

/** 순위(참가자 순번의 목록, 1등부터). 같은 판에 떨어진 사람끼리는 추첨으로 순서를 정한다. */
function bv_live_order(array $L) {
    if (isset($L['order'])) return $L['order'];   // 장애물 레이스 — 들어온 시간으로 이미 정했다
    $order = [];
    foreach ($L['bouts'] as $b) foreach ($b['alive'] as $s) $order[] = $s;
    foreach (array_reverse($L['elim']) as $group) foreach (bv_shuffle($group) as $s) $order[] = $s;
    return $order;
}

/**
 * 순위 → 결과. 좋은 것부터 순위대로 준다.
 *   받기: 금액 큰 상품 → 작은 상품 → 꽝.   내기: 통과 → 적게 내는 것 → 많이 내는 것(꼴찌가 제일 많이 낸다)
 *   금액이 같으면 상품 목록에 적은 순서대로 — 등수별 상품을 금액 없이 이름만 적어도(1등·2등·3등) 그 순서로 돌아간다.
 */
function bv_live_result(array $L, array $prizes, $blankCount, $purpose, $playerCount) {
    if ($L['kind'] === 'dart') return bv_dart_result($L, $playerCount);   // 풍선 다트는 순위가 아니라 자기가 터트린 풍선으로 정해진다
    // 자리는 섞지 않는다 — 금액이 같은(또는 금액 없이 이름만 적은) 상품끼리는 적어 넣은 순서가 곧 등수다('1등·2등·3등', '금·은·동')
    $slots = bv_slots($prizes, $blankCount);
    $solo  = $playerCount === 1;   // 혼자 하기 — 자리는 몇 개든 된다. 성공하면 가장 좋은 것, 실패하면 가장 나쁜 것
    if (!$solo && count($slots) !== $playerCount) throw new BvError('상품·꽝 갯수가 참가자 수와 맞지 않습니다');
    if (!$slots) throw new BvError('상품(또는 걸릴 것)이 없습니다');
    $idx = array_keys($slots);
    $pay = $purpose === 'pay';
    usort($idx, function ($a, $b) use ($slots, $pay) {
        $ka = $pay ? [$slots[$a]['blank'] ? 0 : 1, $slots[$a]['amount']] : [$slots[$a]['blank'] ? 1 : 0, -$slots[$a]['amount']];
        $kb = $pay ? [$slots[$b]['blank'] ? 0 : 1, $slots[$b]['amount']] : [$slots[$b]['blank'] ? 1 : 0, -$slots[$b]['amount']];
        return [$ka[0], $ka[1], $a] <=> [$kb[0], $kb[1], $b];
    });
    $order  = bv_live_order($L);
    $assign = array_fill(0, $playerCount, 0);
    foreach ($order as $rank => $seq) $assign[$seq] = $idx[$rank];
    $meta = ['kind' => $L['kind'], 'mode' => $L['mode'], 'rounds' => $L['round'], 'forced' => !empty($L['forced'])];
    if ($solo) {
        $pass = !isset($L['pass']) || $L['pass'];
        $assign = [$pass ? $idx[0] : $idx[count($idx) - 1]];
        $meta += ['solo' => true, 'pass' => $pass];
        if (isset($L['solo'])) $meta['right'] = $L['solo']['right'];
        if (isset($L['solo']['robot'])) $meta['robot_right'] = $L['solo']['robot']['right'];
        if ($L['mode'] === 'cpu') $meta['score'] = $L['bouts'][0]['wins'];
    }
    if ($L['kind'] === 'dash') $meta += bv_dash_meta($L);
    if ($L['kind'] === 'bak')  $meta += bv_bak_meta($L);
    return ['slots' => $slots, 'assign' => $assign, 'order' => $order, 'live' => $meta];
}

/* ================= 화면에 줄 모양 ================= */

/**
 * 진행 상태에서 화면에 보여 줄 것만 추린다.
 * 내는 시간에는 남이 무엇을 냈는지(그리고 OX 정답을) 싣지 않는다 — 냈는지 여부만 준다.
 */
function bv_live_view(array $L, array $opts, $mySeq, $isHost, $now) {
    $pick = $L['phase'] === 'pick';
    $bouts = [];
    foreach ($L['bouts'] as $b) {
        $bouts[] = ['type' => $b['type'], 'label' => $b['label'], 'members' => $b['members'], 'alive' => $b['alive'], 'done' => $b['done'],
                    'wins' => $b['wins'] ?? null, 'need' => $b['need'] ?? null];
    }
    $active = bv_live_active($L);
    $out = [];
    foreach ($L['elim'] as $g) foreach ($g as $s) $out[] = $s;
    $v = [
        'kind' => $L['kind'], 'mode' => $L['mode'], 'phase' => $L['phase'], 'intro' => !empty($L['intro']),
        'round' => $L['round'], 'stage' => $L['stage'],
        'left_ms'  => (int)max(0, round(($L['deadline'] - $now) * 1000)),
        'total_ms' => (int)(($pick ? $opts['pick_sec'] : (!empty($L['intro']) ? BV_LIVE_INTRO_SEC : BV_LIVE_REVEAL_SEC[$L['kind']])) * 1000),
        'bouts' => $bouts,
        'out'   => $out,
        'picked'   => $pick ? array_map('intval', array_keys($L['picks'])) : [],
        'my_pick'  => $pick && $mySeq !== null ? ($L['picks'][$mySeq] ?? null) : null,
        'can_pick' => $pick && $mySeq !== null && in_array($mySeq, $active, true),
        'host_picked'   => $pick && $L['hostPick'] !== null,
        'my_host_pick'  => $pick && $isHost ? $L['hostPick'] : null,
        'can_host_pick' => $pick && $isHost && $L['mode'] === 'host',
        'last' => $L['phase'] === 'reveal' && !$L['intro'] ? $L['last'] : null,
        'question' => null,
        'solo' => $L['solo'] ?? null,   // 혼자 푸는 OX — 몇 문제 가운데 몇 개를 맞혔는지
    ];
    if ($L['kind'] === 'ox' && $L['q'] !== null && !$L['intro']) {
        $v['question'] = ['no' => count($L['used']), 'text' => BV_OX_BANK[$L['q']]['q']];
    }
    return $v;
}

/* ================= DB ================= */

function bv_live_my_seq(array $players, array $me) {
    foreach ($players as $i => $p) if ($p['email'] !== '' && $p['email'] === $me['email']) return $i;
    return null;
}

/** 접속 표시. 4초에 한 번만 적는다(1초마다 묻는 요청이 매번 쓰지 않게). 주최자는 순번 -1 로 적는다. */
function bv_presence_touch(PDO $pdo, $gameId, $seq) {
    $st = $pdo->prepare("SELECT seen_at FROM bv_presence WHERE game_id = ? AND seq = ?");
    $st->execute([$gameId, (int)$seq]);
    $seen = $st->fetchColumn();
    if ($seen !== false && time() - (int)$seen < 4) return;
    bv_upsert($pdo, 'bv_presence', ['game_id' => $gameId, 'seq' => (int)$seq, 'seen_at' => time()], ['game_id', 'seq']);
}

function bv_presence_online(PDO $pdo, $gameId) {
    $st = $pdo->prepare("SELECT seq FROM bv_presence WHERE game_id = ? AND seen_at >= ?");
    $st->execute([$gameId, time() - BV_ONLINE_SEC]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** 시작 — 만든 사람·포털 관리자. 대기실에서 실시간 진행으로 넘어간다. */
function bv_live_start(PDO $pdo, array $me, $id) {
    $pdo->beginTransaction();
    try {
        $row = bv_find_game($pdo, $id, true);
        if (!bv_can_manage($row, $me)) throw new BvError('만든 사람만 시작할 수 있습니다', 403);
        if (!bv_is_live_kind($row['kind'])) throw new BvError('실시간 놀이가 아닙니다');
        if ($row['status'] !== 'ready') throw new BvError('이미 시작한 판입니다');
        $players = json_decode((string)$row['players'], true) ?: [];
        $opts    = bv_clean_opts($row['kind'], json_decode((string)$row['opts'], true));
        $L       = bv_live_init($row['kind'], $opts, count($players), microtime(true));
        if ($row['kind'] === 'dart') $L = bv_dart_setup($L, json_decode((string)$row['prizes'], true) ?: [], (int)$row['blank_count'], false, $row['purpose'] === 'pay');   // 풍선에 무엇이 걸렸는지는 터질 때까지 보여 주지 않는다
        $up = $pdo->prepare("UPDATE bv_game SET status='live', live=?, run_by_name=?, updated_at=? WHERE id=? AND status='ready'");
        $up->execute([json_encode($L), $me['name'], bv_now(), $row['id']]);
        if ($up->rowCount() !== 1) throw new BvError('이미 시작한 판입니다');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * 진행 중이면 시간이 됐는지 보고 넘긴다. 끝났으면 결과를 저장한다.
 * 넘길 것이 있을 때만 행을 잠근다 — 대부분의 요청(1초마다 묻기)은 읽기만 한다.
 */
function bv_live_step(PDO $pdo, $id) {
    $row = bv_find_game($pdo, $id);
    if ($row['status'] !== 'live') return $row;
    $players = json_decode((string)$row['players'], true) ?: [];
    $L = json_decode((string)$row['live'], true);
    $kind = $row['kind'];   // 레이스·박 터트리기의 진행은 판 밖(bv_run·bv_toss)에 있다 — 계산할 때만 얹고, 판에 저장할 때는 뺀다
    if (is_array($L)) $L = bv_live_load($pdo, $row, $L);
    if (!is_array($L) || !bv_live_needs_tick($L, $players, microtime(true))) return $row;

    $pdo->beginTransaction();
    try {
        $row = bv_find_game($pdo, $id, true);
        if ($row['status'] === 'live') {
            $L    = json_decode((string)$row['live'], true);
            $L    = bv_live_load($pdo, $row, $L);
            $pack = fn($x) => $kind === 'dash' ? bv_dash_pack($x) : ($kind === 'bak' ? bv_bak_pack($x) : ($kind === 'dart' ? bv_dart_pack($x) : json_encode($x)));
            $opts = bv_clean_opts($row['kind'], json_decode((string)$row['opts'], true));
            [$L2, $finished] = bv_live_tick($L, $players, $opts, microtime(true));
            if ($finished) {
                $prizes = json_decode((string)$row['prizes'], true) ?: [];
                $result = bv_live_result($L2, $prizes, (int)$row['blank_count'], $row['purpose'], count($players));
                $pdo->prepare("UPDATE bv_game SET live=? WHERE id=?")->execute([$pack($L2), $row['id']]);
                bv_store_result($pdo, $row, $players, $result, $row['run_by_name'], 'live');
            } elseif ($L2 !== $L) {
                $pdo->prepare("UPDATE bv_game SET live=?, updated_at=? WHERE id=?")->execute([$pack($L2), bv_now(), $row['id']]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return bv_find_game($pdo, $id);
}

/** 판 밖에 적어 둔 진행을 얹는다(레이스·박 터트리기). 다른 놀이는 그대로 돌려준다. */
function bv_live_load(PDO $pdo, array $row, array $L) {
    if ($row['kind'] === 'dash') return bv_dash_load($pdo, $row['id'], $L);
    if ($row['kind'] === 'bak')  return bv_bak_load($pdo, $row['id'], $L);
    if ($row['kind'] === 'dart') return bv_dart_load($pdo, $row['id'], $L);
    return $L;
}

/** 화면이 1초마다 묻는 것 — 대기실·진행·끝 어느 때든 같은 모양으로 답한다 */
function bv_live_poll(PDO $pdo, array $me, $id, $withCourse = false) {
    $row = bv_live_step($pdo, $id);
    if (!bv_is_live_kind($row['kind'])) throw new BvError('실시간 놀이가 아닙니다');
    $players = json_decode((string)$row['players'], true) ?: [];
    $mySeq   = bv_live_my_seq($players, $me);
    $isHost  = $row['created_by'] !== '' && $row['created_by'] === $me['email'];
    if ($row['status'] !== 'done') {
        if ($mySeq !== null) bv_presence_touch($pdo, $row['id'], $mySeq);
        if ($isHost) bv_presence_touch($pdo, $row['id'], -1);
    }
    $out = ['status' => $row['status'], 'online' => $row['status'] === 'done' ? [] : bv_presence_online($pdo, $row['id']),
            'my_seq' => $mySeq, 'is_host' => $isHost, 'live' => null];
    if ($row['status'] === 'live') {
        $opts = bv_clean_opts($row['kind'], json_decode((string)$row['opts'], true));
        $L = bv_live_load($pdo, $row, json_decode((string)$row['live'], true));
        $now = microtime(true);
        $out['live'] = $row['kind'] === 'dart' ? bv_dart_view($L, $players, $mySeq, $now)
                     : ($row['kind'] === 'dash' ? bv_dash_view($L, $players, $mySeq, $now, $withCourse)
                     : ($row['kind'] === 'bak' ? bv_bak_view($L, $players, $mySeq, $now, $withCourse)
                                               : bv_live_view($L, $opts, $mySeq, $isHost, $now)));
    }
    return $out;
}

/**
 * 손(또는 O/X)을 낸다. 시간 안에는 바꿔 낼 수 있다.
 * $asHost — 주최자와 한판에서 주최자의 손. 만든 사람만 낸다.
 */
function bv_live_pick(PDO $pdo, array $me, $id, $round, $pick, $asHost) {
    $pdo->beginTransaction();
    try {
        $row = bv_find_game($pdo, $id, true);
        if ($row['status'] !== 'live') throw new BvError('진행 중인 판이 아닙니다');
        if (isset(BV_LIVE_EXT[$row['kind']])) throw new BvError('낼 것이 없는 놀이입니다');
        $L = json_decode((string)$row['live'], true);
        if ($L['phase'] !== 'pick' || (int)$round !== (int)$L['round']) throw new BvError('이미 지나간 판입니다');
        $allowed = $L['kind'] === 'ox' ? ['o', 'x'] : BV_HANDS;
        if (!in_array($pick, $allowed, true)) throw new BvError('낼 수 없는 값입니다');
        $players = json_decode((string)$row['players'], true) ?: [];
        if ($asHost) {
            if ($L['mode'] !== 'host' || $row['created_by'] === '' || $row['created_by'] !== $me['email']) {
                throw new BvError('주최자만 낼 수 있습니다', 403);
            }
            $L['hostPick'] = $pick;
        } else {
            $seq = bv_live_my_seq($players, $me);
            if ($seq === null) throw new BvError('이 판의 참가자가 아닙니다', 403);
            if (!in_array($seq, bv_live_active($L), true)) throw new BvError('이미 탈락했거나 이번 판을 쉬는 중입니다');
            $L['picks'][$seq] = $pick;
        }
        $pdo->prepare("UPDATE bv_game SET live=? WHERE id=?")->execute([json_encode($L), $row['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
