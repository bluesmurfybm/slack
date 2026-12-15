<?php
/**
 * 자동화 지침이 실제로 처리한 티켓의 진행상태와 처리담당자를 슬랙 리스트에 적는다(기존 업무 화면 slack/update.php 와 같은 칸).
 *   start  실제 처리를 시작함   → 진행상태 "진행중"                  (아직 손대지 않은 티켓일 때만)
 *   done   처리를 끝냄          → 진행상태 "확인요청(운영서버반영)"   (완료 · 처리불가로 끝난 티켓은 그대로 둔다)
 * 두 때 모두 처리담당자에 봇(workhubai — slackai_post_token 의 계정)을 더한다. 있던 담당자는 그대로 둔다.
 * "완료" 로는 바꾸지 않는다 — 완료는 확인한 쪽이 한다. 테스트 지침은 실제로 한 일이 없으므로 부르지 않는다.
 * 그 리스트에 해당 진행상태가 없으면(보드마다 이름이 다르다) 진행상태는 건드리지 않는다.
 * config.php 의 slackai_ticket_mark 로 끈다(기본 켜짐).
 */

const SLACKAI_MARK = ['start' => ['진행중', ['', '등록', '시작 전', '공수산정요청']], 'done' => ['확인요청(운영서버반영)', null]];
const SLACKAI_MARK_KEEP = ['완료', '처리불가', '작업불가'];   // 이미 끝난 티켓의 진행상태는 바꾸지 않는다

/**
 * @param string     $stage start | done
 * @param array|null $io    테스트용: ['post' => fn(method, token, fields), 'maps' => fn(token, list, rid), 'col' => ['status' => …, 'asg' => …]]
 * @return array{ok:bool, reason?:string, status?:string, asg?:bool, errors?:string[]}
 */
function slackai_ticket_mark(PDO $pdo, int $now, array $cfg, string $rid, string $stage, ?array $io = null): array {
    if (empty($cfg['ticket_mark']) || !isset(SLACKAI_MARK[$stage])) return ['ok' => false, 'reason' => 'off'];
    $bot = (string)($cfg['post_token'] ?? '');
    // 봇 토큰으로 먼저 적고(누가 바꿨는지가 workhubai 로 남는다), 권한이 없으면 댓글을 읽는 토큰으로 적는다
    $tokens = array_values(array_unique(array_filter([$bot, (string)($cfg['slack_token'] ?? '')])));
    if ($bot === '' || !$tokens) return ['ok' => false, 'reason' => 'off'];
    $post = $io['post'] ?? 'slackPost';
    $maps = $io['maps'] ?? 'slackSelectMaps';
    $st = $pdo->prepare("SELECT list_id, status, asg_id, asg FROM requests WHERE id = ?");
    $st->execute([$rid]);
    $r = $st->fetch();
    if (!$r) return ['ok' => false, 'reason' => 'no_ticket'];
    $list = (string)$r['list_id'];
    $col = $io['col'] ?? null;
    if (!$col) {
        $boards = require __DIR__ . '/../../slack/boards.php';
        $col = $boards[$list]['col'] ?? SLACK_COL;
    }
    $errors = [];
    $update = function (string $column, string $key, array $value) use ($post, $tokens, $list, $rid, &$errors): bool {
        $error = '';
        foreach ($tokens as $tok) {
            try {
                $res = $post('slackLists.items.update', $tok, ['list_id' => $list, 'cells' => json_encode([['row_id' => $rid, 'column_id' => $column, $key => $value]])]);
            } catch (Throwable $e) {
                $res = ['ok' => false, 'error' => 'exception: ' . $e->getMessage()];
            }
            if (!empty($res['ok'])) return true;
            $error = is_array($res) ? (string)($res['error'] ?? 'unknown') : 'no_response';
        }
        $errors[] = "{$key}: {$error}";
        return false;
    };
    $out = ['ok' => true, 'status' => '', 'asg' => false];

    // 처리담당자: 봇을 더한다
    try {
        $me = $post('auth.test', $bot, []);
    } catch (Throwable $e) {
        $me = null;
    }
    $botId = is_array($me) && !empty($me['ok']) ? (string)($me['user_id'] ?? '') : '';
    $ids = array_values(array_filter(array_map('trim', explode(',', (string)($r['asg_id'] ?? '')))));
    if ($botId === '') $errors[] = 'user: 봇 계정을 알 수 없음';
    elseif (!in_array($botId, $ids, true) && $update((string)($col['asg'] ?? ''), 'user', array_merge($ids, [$botId]))) {
        $name = trim((string)($r['asg'] ?? ''));
        $name = ($name === '' || $name === '—' ? '' : $name . ', ') . (string)($me['user'] ?? 'workhubai');
        $pdo->prepare("UPDATE requests SET asg_id = ?, asg = ? WHERE id = ?")->execute([implode(',', array_merge($ids, [$botId])), $name, $rid]);
        $out['asg'] = true;
    }

    // 진행상태
    [$label, $from] = SLACKAI_MARK[$stage];
    $cur = (string)($r['status'] ?? '');
    if ($cur !== $label && !in_array($cur, SLACKAI_MARK_KEEP, true) && ($from === null || in_array($cur, $from, true))) {
        $opt = false;
        foreach ($tokens as $tok) {
            try {
                $map = (array)(($maps($tok, $list, $rid) ?: [])[(string)($col['status'] ?? '')] ?? []);
            } catch (Throwable $e) {
                $map = [];
            }
            $opt = array_search($label, $map, true);
            if ($opt !== false) break;
        }
        if ($opt === false) $errors[] = "select: 이 리스트에 진행상태 \"{$label}\" 이 없음";
        elseif ($update((string)$col['status'], 'select', [$opt])) {
            $pdo->prepare("UPDATE requests SET status_id = ?, status = ? WHERE id = ?")->execute([$opt, $label, $rid]);
            $out['status'] = $label;
        }
    }
    if ($errors) $out['errors'] = $errors;
    if ($out['status'] !== '' || $out['asg'] || $errors) {
        slackai_event($pdo, $now, 'bot', $errors ? 'ticket.mark_failed' : 'ticket.marked', $rid, null, ['stage' => $stage, 'status' => $out['status'], 'asg' => (int)$out['asg']] + ($errors ? ['errors' => $errors] : []));
    }
    return $out;
}

/** 훅에서 부르는 것: 실패해도 처리 흐름을 막지 않는다 */
function slackai_ticket_mark_quiet(PDO $pdo, int $now, array $cfg, string $rid, string $stage): void {
    try {
        slackai_ticket_mark($pdo, $now, $cfg, $rid, $stage);
    } catch (Throwable $e) {
        error_log('slackai ticket mark: ' . $e->getMessage());
    }
}
