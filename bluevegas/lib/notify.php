<?php
/**
 * BlueVegas 알림 — 포털 알림함·웹 푸시(core/push.php). 종류는 bluevegas.game 하나다.
 *  - 판이 열리면 참가자에게 "참가자로 들어갔습니다"
 *  - 추첨이 끝나면 참가자에게 "결과가 나왔습니다" — 무엇을 뽑았는지는 싣지 않는다(들어와서 보는 재미)
 * 포털 구성원(이메일이 있는 참가자)에게만 가고, 누른 본인은 뺀다. 실패해도 놀이는 막지 않는다.
 */

function bv_game_url($id) {
    return 'bluevegas/index.php?g=' . rawurlencode((string)$id);
}

/** $event: 'open'(판 열림) | 'done'(추첨 끝) | 'live'(실시간 놀이 시작 — 지금 들어와야 한다). 보내기는 응답을 돌려준 뒤에 한다. */
function bv_notify_game(array $me, array $game, $event) {
    $to = [];
    foreach ($game['players'] as $p) if (!empty($p['email'])) $to[] = $p['email'];
    if (!$to) return;
    register_shutdown_function(function () use ($me, $game, $event, $to) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        try {
            require_once __DIR__ . '/../../core/push.php';
            $kind = $game['kind_label'];
            if ($event === 'live') {
                push_send([
                    'kind'   => 'bluevegas.game',
                    'title'  => "🔴 {$game['title']} — 지금 시작합니다",
                    'body'   => "{$kind} 이(가) 시작됐습니다. 바로 들어와서 참여하세요.",
                    'url'    => bv_game_url($game['id']),
                    'to'     => $to,
                    'except' => [$me['email']],
                    'tag'    => 'bluevegas-' . $game['id'],
                    'urgency' => 'high',
                ]);
                return;
            }
            push_send([
                'kind'   => 'bluevegas.game',
                'title'  => $event === 'done' ? "🎉 {$game['title']} — 결과가 나왔습니다" : "🎲 {$game['title']} — 참가자로 들어갔습니다",
                'body'   => $event === 'done' ? "{$kind} 추첨이 끝났습니다. 무엇을 뽑았는지 확인해 보세요."
                                              : "{$me['name']} 님이 {$kind} 판을 열었습니다.",
                'url'    => bv_game_url($game['id']),
                'to'     => $to,
                'except' => [$me['email']],
                'tag'    => 'bluevegas-' . $game['id'],
            ]);
        } catch (Throwable $e) {
            error_log('[bluevegas] 알림 실패: ' . $e->getMessage());
        }
    });
}

/** 판을 열어 봤으면 그 판의 알림을 읽음으로 */
function bv_notice_seen($uid, $gameId) {
    try {
        require_once __DIR__ . '/../../core/push.php';
        push_inbox_mark_read_url((int)$uid, 'bluevegas.', bv_game_url($gameId));
    } catch (Throwable $e) {
        error_log('[bluevegas] 알림 읽음: ' . $e->getMessage());
    }
}
