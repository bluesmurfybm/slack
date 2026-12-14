<?php
/**
 * 티켓 AI 지표. 최근 N일 동안의 분석·답변·비용을 센다. 읽기만 한다.
 */

/**
 * @return array 화면(stats.php)과 API(?r=stats)가 그대로 쓴다
 */
function slackai_stats(PDO $pdo, array $cfg, int $now, int $days = 30) {
    $days = max(1, min(365, $days));
    $from = slackai_dt($now - $days * 86400);
    $one = function (string $sql, array $args = []) use ($pdo) {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    };

    // 일감
    $jobs = [];
    foreach (SLACKAI_KINDS as $k) $jobs[$k] = ['done' => 0, 'failed' => 0];
    $st = $pdo->prepare("SELECT kind, status, COUNT(*) c FROM slackai_jobs WHERE finished_at >= ? GROUP BY kind, status");
    $st->execute([$from]);
    foreach ($st->fetchAll() as $r) {
        if (isset($jobs[$r['kind']][$r['status']])) $jobs[$r['kind']][$r['status']] = (int)$r['c'];
    }
    $cost = (float)$one("SELECT COALESCE(SUM(cost_usd), 0) FROM slackai_jobs WHERE finished_at >= ?", [$from]);
    $tickets = (int)$one("SELECT COUNT(DISTINCT request_id) FROM slackai_jobs WHERE finished_at >= ? AND status = 'done'", [$from]);

    // 답변: 봇이 스스로 / 사람이 등록(그대로 · 고쳐서)
    $auto = 0; $manual = 0; $unedited = 0; $first = [];
    $st = $pdo->prepare("SELECT e.request_id, e.detail, e.created_at, r.created FROM slackai_events e
                         LEFT JOIN requests r ON r.id = e.request_id WHERE e.type = 'reply.posted' AND e.created_at >= ? ORDER BY e.id");
    $st->execute([$from]);
    foreach ($st->fetchAll() as $r) {
        $d = json_decode((string)$r['detail'], true) ?: [];
        if (!empty($d['auto'])) $auto++;
        else { $manual++; if (empty($d['edited'])) $unedited++; }
        if (!isset($first[$r['request_id']]) && (int)$r['created'] > 0) {
            $first[$r['request_id']] = max(0, strtotime($r['created_at']) - (int)$r['created']);
        }
    }
    sort($first);
    $median = $first ? $first[intdiv(count($first), 2)] : null;

    $rejected = (int)$one("SELECT COUNT(*) FROM slackai_events WHERE type = 'analysis.rejected' AND created_at >= ?", [$from]);

    // 유형별
    $types = [];
    $st = $pdo->prepare("SELECT problem_type, COUNT(*) c, SUM(can_answer = 1) can_answer, SUM(needs_dev = 1) needs_dev, SUM(playbook_id IS NOT NULL) playbook
                         FROM slackai_analysis WHERE updated_at >= ? GROUP BY problem_type ORDER BY c DESC");
    $st->execute([$from]);
    foreach ($st->fetchAll() as $r) {
        $types[] = ['type' => (string)$r['problem_type'], 'count' => (int)$r['c'], 'can_answer' => (int)$r['can_answer'],
                    'needs_dev' => (int)$r['needs_dev'], 'playbook' => (int)$r['playbook']];
    }

    // 처리 지침에 없는데 자주 들어오는 영역(반복 유형 제안)
    $st = $pdo->prepare("SELECT affected_area, problem_type, COUNT(*) c FROM slackai_analysis
                         WHERE updated_at >= ? AND playbook_id IS NULL AND affected_area IS NOT NULL AND affected_area <> ''
                         GROUP BY affected_area, problem_type HAVING c >= 2 ORDER BY c DESC LIMIT 10");
    $st->execute([$from]);
    $repeats = array_map(fn($r) => ['area' => (string)$r['affected_area'], 'type' => (string)$r['problem_type'], 'count' => (int)$r['c']], $st->fetchAll());

    // 봇이 답변한 뒤에 다시 손이 간 티켓(다시 분석했거나 사람이 답변을 또 등록)
    $followups = (int)$one("SELECT COUNT(DISTINCT e2.request_id) FROM slackai_events e1 JOIN slackai_events e2
                              ON e2.request_id = e1.request_id AND e2.id > e1.id
                            WHERE e1.type = 'reply.posted' AND e1.detail LIKE '%\"auto\":1%' AND e1.created_at >= ?
                              AND (e2.type = 'reanalyze' OR (e2.type = 'reply.posted' AND e2.detail LIKE '%\"auto\":0%'))", [$from]);
    $st = $pdo->prepare("SELECT COALESCE(SUM(up), 0) up, COALESCE(SUM(down), 0) down FROM slackai_feedback WHERE posted_at >= ?");
    $st->execute([$from]);
    $fb = $st->fetch();
    $actions = [];
    $st = $pdo->prepare("SELECT state, COUNT(*) c FROM slackai_actions WHERE updated_at >= ? GROUP BY state");
    $st->execute([$from]);
    foreach ($st->fetchAll() as $r) $actions[$r['state']] = (int)$r['c'];

    return [
        'followups' => $followups,
        'reactions' => ['up' => (int)$fb['up'], 'down' => (int)$fb['down']],
        'actions' => (object)$actions,
        'days' => $days,
        'jobs' => $jobs,
        'tickets' => $tickets,
        'cost_usd' => round($cost, 4),
        'cost_per_ticket' => $tickets ? round($cost / $tickets, 4) : null,
        'daily_cost' => round(slackai_daily_cost($pdo, $now), 4),
        'daily_usd' => (float)($cfg['daily_usd'] ?? 0),
        'replies' => ['auto' => $auto, 'manual' => $manual, 'unedited' => $unedited,
                      'adoption_rate' => $manual ? round($unedited / $manual, 3) : null],
        'rejected' => $rejected,
        'first_reply_median_sec' => $median,
        'types' => $types,
        'repeats' => $repeats,
    ];
}


const SLACKAI_REPEATS_EVERY_SEC   = 7 * 86400;
const SLACKAI_REACTION_CHECK_SEC  = 6 * 3600;   // 같은 글의 반응을 다시 세는 간격
const SLACKAI_REACTION_WATCH_DAYS = 14;         // 이보다 오래된 답변은 더 세지 않는다

/**
 * 반복 유형 제안: 처리 지침에 없는데 자주 들어오는 유형을 주 1회 slackai_post_channel 에 알린다. 처리 지침 등록은 사람이 정한다.
 * @param callable $post fn(string $method, string $token, array $fields): ?array
 * @return string posted | none(알릴 것이 없음) | wait(아직 한 주가 안 됨) | off | 실패 이유
 */
function slackai_repeats_notify(PDO $pdo, int $now, array $cfg, callable $post) {
    if (empty($cfg['repeats_weekly']) || ($cfg['post_token'] ?? '') === '' || ($cfg['post_channel'] ?? '') === '') return 'off';
    $st = $pdo->prepare("SELECT 1 FROM slackai_events WHERE type = 'repeats.checked' AND created_at > ? LIMIT 1");
    $st->execute([slackai_dt($now - SLACKAI_REPEATS_EVERY_SEC)]);
    if ($st->fetchColumn()) return 'wait';
    $repeats = slackai_stats($pdo, $cfg, $now, 30)['repeats'];
    $out = 'none';
    if ($repeats) {
        $lines = [':repeat: *처리 지침에 없는데 자주 들어오는 문의 (최근 30일)*'];
        foreach ($repeats as $r) $lines[] = '• ' . slackai_mrkdwn_escape($r['area']) . " ({$r['type']}) — {$r['count']}건";
        $lines[] = '_처리 지침으로 등록하면 다음부터 정해진 방식으로 처리합니다._';
        try {
            $res = $post('chat.postMessage', $cfg['post_token'], ['channel' => $cfg['post_channel'], 'text' => implode("\n", $lines),
                                                                  'unfurl_links' => 'false', 'unfurl_media' => 'false']);
            $out = is_array($res) && !empty($res['ok']) ? 'posted' : (string)($res['error'] ?? 'no_response');
        } catch (Throwable $e) {
            $out = 'exception: ' . $e->getMessage();
        }
    }
    // 실패해도 적어 둔다 — 다음 주에 다시 해 본다(폴링마다 다시 부르지 않게)
    slackai_event($pdo, $now, 'notify', 'repeats.checked', null, null, ['result' => slackai_cut($out, 100), 'count' => count($repeats)]);
    return $out;
}

/**
 * 봇이 스스로 단 답변의 👍/👎 반응을 센다. 봇 토큰에 reactions:read 가 있어야 한다.
 * @param callable $get fn(string $method, string $token, array $params): array
 * @return int 이번에 확인한 글 수
 */
function slackai_reactions_check(PDO $pdo, int $now, array $cfg, callable $get, int $max = 3) {
    if (empty($cfg['reactions']) || ($cfg['post_token'] ?? '') === '') return 0;
    $st = $pdo->prepare("SELECT request_id, detail, created_at FROM slackai_events WHERE type = 'reply.posted' AND created_at >= ? ORDER BY id DESC LIMIT 300");
    $st->execute([slackai_dt($now - SLACKAI_REACTION_WATCH_DAYS * 86400)]);
    $seen = $pdo->prepare("SELECT checked_at FROM slackai_feedback WHERE channel = ? AND ts = ?");
    $n = 0;
    foreach ($st->fetchAll() as $e) {
        $d = json_decode((string)$e['detail'], true) ?: [];
        if (empty($d['auto']) || empty($d['channel']) || empty($d['ts'])) continue;
        $seen->execute([$d['channel'], $d['ts']]);
        $last = $seen->fetchColumn();
        if ($last && strtotime($last) > $now - SLACKAI_REACTION_CHECK_SEC) continue;
        $up = 0; $down = 0;
        try {
            $r = $get('reactions.get', $cfg['post_token'], ['channel' => $d['channel'], 'timestamp' => $d['ts']]);
            if (empty($r['ok'])) { error_log('slackai reactions: ' . ($r['error'] ?? 'unknown')); return $n; }   // 권한이 없으면 더 부르지 않는다
            foreach (($r['message']['reactions'] ?? []) as $x) {
                $name = explode('::', (string)($x['name'] ?? ''))[0];
                if ($name === '+1' || $name === 'thumbsup') $up += (int)($x['count'] ?? 0);
                if ($name === '-1' || $name === 'thumbsdown') $down += (int)($x['count'] ?? 0);
            }
        } catch (Throwable $ex) {
            return $n;
        }
        $pdo->prepare("INSERT INTO slackai_feedback (channel, ts, request_id, up, down, posted_at, checked_at) VALUES (?,?,?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE up=VALUES(up), down=VALUES(down), checked_at=VALUES(checked_at)")
            ->execute([$d['channel'], $d['ts'], (string)$e['request_id'], $up, $down, $e['created_at'], slackai_dt($now)]);
        if (++$n >= $max) break;
    }
    return $n;
}
