<?php
/**
 * BlueVegas JSON API — 프런트 컨트롤러. 경로는 ?p= 로 받는다.
 *
 *   GET  state&year=      로그인 사용자 + 구성원 명단 + 판 목록(결과 포함) + 그해 통계
 *   POST games            판 저장 — 새로 만들기·(대기 중인 판) 고치기
 *   POST games/pick       사다리 번호 고르기 — {id, col, seq?}. col<0 이면 내려놓기 (참가자 본인 / 만든 사람은 누구 것이든)
 *   POST games/run        추첨 (만든 사람·포털 관리자, 한 판에 한 번)
 *   GET  live&id=&c=      실시간 놀이 상태 — 화면이 1초마다 묻는다. 시간이 됐으면 이 요청이 다음 단계로 넘긴다
 *   POST live/start       실시간 놀이 시작 (만든 사람·포털 관리자)
 *   POST live/pick        손(r/s/p)·O/X 내기 — {id, round, pick, host?}
 *   POST live/run         장애물 레이스 진행 알림 — {id, dist, lane, ms, done, course?}. 달리는 화면이 0.5초마다 + 결승선에서
 *   POST live/throw       박 터트리기 던지기 — {id, t, a, p, course?}. 콩주머니가 떨어질 때마다. 맞았는지는 서버가 다시 계산한다
 *   POST live/dart        풍선 다트 — {id, x, y}. 다트가 꽂힌 자리(칸). 먼저 닿은 사람이 그 풍선을 가져간다
 *   POST games/delete     지우기 (대기: 만든 사람 / 끝난 판: 포털 관리자)
 *   POST results/paid     지급·납부 끝 표시 (만든 사람·포털 관리자)
 *
 * POST 는 모두 X-CSRF-Token 머리가 있어야 한다.
 */

require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/lib/games.php';
require_once __DIR__ . '/lib/notify.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'HEAD') $method = 'GET';
$path = trim((string)($_GET['p'] ?? ''), '/');

try {
    $me = bv_identity();
    if (!$me) throw new BvError('로그인이 필요합니다', 401);
    if ($method === 'POST') bv_verify_csrf();
    // 세션은 더 쓰지 않는다. 쥐고 있으면 같은 사람의 동시 요청이 줄을 선다.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $pdo = bv_db();

    switch ("$method $path") {
        case 'GET state':
            bv_send([
                'me'      => ['name' => $me['name'], 'email' => $me['email'], 'admin' => $me['admin']],
                'members' => bv_members($pdo),
                'games'   => bv_list_games($pdo, $me),
                'stats'   => bv_stats($pdo, $me, $_GET['year'] ?? ''),
                'limits'  => ['min_players' => BV_MIN_PLAYERS, 'max_players' => BV_MAX_PLAYERS, 'min_by_kind' => BV_MIN_PLAYERS_KIND, 'max_balloons' => BV_DART_MAX, 'max_darts' => BV_DART_MAX_DARTS, 'max_wheel' => BV_WHEEL_MAX],
            ]);

        case 'POST games':
            $body  = bv_body();
            $isNew = (string)($body['id'] ?? '') === '';
            $id    = bv_save_game($pdo, $me, $body, array_column(bv_members($pdo), 'name', 'email'));
            $game  = bv_one_game($pdo, $me, $id);
            if ($isNew) bv_notify_game($me, $game, 'open');
            bv_send(['ok' => true, 'game' => $game]);

        case 'POST games/pick':
            $body = bv_body();
            bv_pick_number($pdo, $me, $body['id'] ?? '', isset($body['seq']) ? (int)$body['seq'] : null, $body['col'] ?? -1);
            bv_send(['ok' => true, 'game' => bv_one_game($pdo, $me, $body['id'])]);

        case 'POST games/run':
            bv_run_game($pdo, $me, bv_body()['id'] ?? '');
            $game = bv_one_game($pdo, $me, bv_body()['id']);
            bv_notify_game($me, $game, 'done');
            bv_send(['ok' => true, 'game' => $game]);

        case 'GET live':
            $id   = (string)($_GET['id'] ?? '');
            $out  = bv_live_poll($pdo, $me, $id, !empty($_GET['c']));   // c=1 — 장애물 레이스 코스를 같이 달라
            // 끝났으면(또는 방금 끝났으면) 결과가 든 판을 같이 준다 — 화면이 결과 표로 넘어간다
            if ($out['status'] === 'done') $out['game'] = bv_one_game($pdo, $me, $id);
            bv_send($out);

        case 'POST live/start':
            $id = (string)(bv_body()['id'] ?? '');
            bv_live_start($pdo, $me, $id);
            $game = bv_one_game($pdo, $me, $id);
            bv_notify_game($me, $game, 'live');
            bv_send(['ok' => true, 'game' => $game] + bv_live_poll($pdo, $me, $id));

        case 'POST live/pick':
            $body = bv_body();
            $id   = (string)($body['id'] ?? '');
            bv_live_pick($pdo, $me, $id, $body['round'] ?? -1, (string)($body['pick'] ?? ''), !empty($body['host']));
            $out = bv_live_poll($pdo, $me, $id);   // 다 냈으면 여기서 바로 공개로 넘어간다
            if ($out['status'] === 'done') $out['game'] = bv_one_game($pdo, $me, $id);
            bv_send($out);

        case 'POST live/run':
            $body = bv_body();
            $id   = (string)($body['id'] ?? '');
            bv_live_run($pdo, $me, $id, $body['dist'] ?? 0, $body['ms'] ?? 0, !empty($body['done']), $body['lane'] ?? 1);
            $out = bv_live_poll($pdo, $me, $id, !empty($body['course']));   // 모두 들어왔으면 여기서 바로 끝난다
            if ($out['status'] === 'done') $out['game'] = bv_one_game($pdo, $me, $id);
            bv_send($out);

        case 'POST live/throw':
            $body = bv_body();
            $id   = (string)($body['id'] ?? '');
            $shot = bv_live_throw($pdo, $me, $id, $body['t'] ?? 0, $body['a'] ?? 0, $body['p'] ?? 0);
            $out  = bv_live_poll($pdo, $me, $id, !empty($body['course']));   // 이 던지기로 터졌으면 여기서 바로 끝난다
            $out['shot'] = $shot;
            if ($out['status'] === 'done') $out['game'] = bv_one_game($pdo, $me, $id);
            bv_send($out);

        case 'POST live/dart':
            $body = bv_body();
            $id   = (string)($body['id'] ?? '');
            $shot = bv_live_dart($pdo, $me, $id, $body['x'] ?? -1, $body['y'] ?? -1);
            $out  = bv_live_poll($pdo, $me, $id);   // 마지막 사람이 터트렸으면 여기서 바로 끝난다
            $out['shot'] = $shot;
            if ($out['status'] === 'done') $out['game'] = bv_one_game($pdo, $me, $id);
            bv_send($out);

        case 'POST games/delete':
            bv_delete_game($pdo, $me, bv_body()['id'] ?? '');
            bv_send(['ok' => true]);

        case 'POST results/paid':
            $body = bv_body();
            bv_set_paid($pdo, $me, $body['id'] ?? '', $body['seq'] ?? -1, !empty($body['paid']));
            bv_send(['ok' => true, 'game' => bv_one_game($pdo, $me, $body['id'])]);
    }
    throw new BvError('없는 주소입니다', 404);
} catch (BvError $e) {
    bv_fail($e->getMessage(), $e->getCode() ?: 400);
} catch (Throwable $e) {
    error_log('[bluevegas] ' . $e);
    bv_fail('요청을 처리하지 못했습니다', 500);
}
