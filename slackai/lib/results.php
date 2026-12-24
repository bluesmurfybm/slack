<?php
/**
 * 처리 결과: 처리 지침이 한 일(테스트면 "했을 일")의 기록. 처리 결과 화면(results.php)이 보여 준다.
 * 시험 채널에는 짧은 요약과 이 화면의 주소만 올리고, 전체 내용(달았을 답변 · 미리 보기 · 시험 실행 출력)은 여기에 둔다.
 *   kind  reply(안내 답변) | action(서버 조치) | fix(코드 수정)
 *   mode  test(테스트 — 실제로는 하지 않음) | auto(자동화) | manual(사람이 승인)
 *   ok    1 성공 | 0 실패 | NULL 해당 없음
 */

/** @return int 기록 번호 */
function slackai_result_add(PDO $pdo, int $now, string $rid, ?array $pb, string $kind, string $mode, ?bool $ok, string $title, string $summary, string $body, ?int $jobId = null): int {
    $pdo->prepare("INSERT INTO slackai_results (request_id, playbook_id, playbook_name, kind, mode, ok, title, summary, body_md, job_id, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$rid, $pb ? (int)$pb['id'] : null, $pb ? slackai_cut((string)$pb['name'], 120) : null, $kind, $mode, $ok === null ? null : (int)$ok,
                   slackai_cut($title, 200), slackai_cut($summary, 500), mb_strcut(mb_scrub($body, 'UTF-8'), 0, 60000, 'UTF-8'), $jobId, slackai_dt($now)]);
    return (int)$pdo->lastInsertId();
}

/** 화면용 목록(최신부터). @param array $f mode · kind · rid · id */
function slackai_results(PDO $pdo, array $f = [], int $limit = 300): array {
    $where = []; $vals = [];
    foreach (['mode' => ['test', 'auto', 'manual'], 'kind' => ['reply', 'action', 'fix']] as $col => $allowed) {
        if (in_array($f[$col] ?? '', $allowed, true)) { $where[] = "s.`{$col}` = ?"; $vals[] = $f[$col]; }
    }
    if (preg_match('/^[A-Za-z0-9]{1,32}$/', (string)($f['rid'] ?? ''))) { $where[] = 's.request_id = ?'; $vals[] = $f['rid']; }
    $st = $pdo->prepare("SELECT s.*, r.title AS ticket FROM slackai_results s LEFT JOIN requests r ON r.id = s.request_id"
                        . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY s.id DESC LIMIT " . max(1, min(1000, $limit)));
    $st->execute($vals);
    return array_map(function ($r) {
        $r['id'] = (int)$r['id'];
        $r['playbook_id'] = $r['playbook_id'] === null ? null : (int)$r['playbook_id'];
        $r['ok'] = $r['ok'] === null ? null : (int)$r['ok'];
        return $r;
    }, $st->fetchAll());
}

/**
 * 포털의 slackai 주소(끝에 /). 실행기는 명령줄에서 돌아 주소를 모르므로, 화면이 열릴 때 적어 둔 것을 쓴다.
 * config.php 의 slackai_portal_url 이 있으면 그것이 우선이다.
 */
function slackai_portal_url(PDO $pdo, array $cfg): string {
    $u = trim((string)($cfg['portal_url'] ?? ''));
    if ($u === '') {
        try {
            $u = (string)$pdo->query("SELECT v FROM slackai_settings WHERE k = 'portal_url'")->fetchColumn();
        } catch (Throwable $e) {
            $u = '';
        }
    }
    return preg_match('~^https?://[^\s<>|]+$~', $u) ? rtrim($u, '/') . '/' : '';
}

/** 화면 요청에서 포털 주소를 적어 둔다(바뀌었을 때만 쓴다) */
function slackai_portal_url_learn(PDO $pdo, int $now): void {
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (!preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/', $host)) return;
    $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    $url = ($https ? 'https' : 'http') . '://' . $host . $dir . '/';
    try {
        if ((string)$pdo->query("SELECT v FROM slackai_settings WHERE k = 'portal_url'")->fetchColumn() === $url) return;
        $pdo->prepare("INSERT INTO slackai_settings (k, v, updated_by, updated_at) VALUES ('portal_url', ?, 'auto', ?)
                       ON DUPLICATE KEY UPDATE v = VALUES(v), updated_at = VALUES(updated_at)")->execute([$url, slackai_dt($now)]);
    } catch (Throwable $e) {
    }
}

require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/ticket.php';

/**
 * 자동화 지침이 실제로 처리한 건을 시험 채널에 알린다(답변이 실제 티켓에 나가면 시험 채널에는 아무 흔적이 없으므로).
 * @param array  $r    slackai_notify_reply() 의 결과
 * @param string $what 한 일의 이름: '안내 답변' | '서버 조치'
 */
function slackai_result_auto_note(PDO $pdo, int $now, array $cfg, string $rid, int $resultId, string $what, array $pb, array $r, string $reply,
                                  string $listUrl, ?int $jobId, callable $post): array {
    if (!empty($r['posted']) && ($r['mode'] ?? '') !== 'ticket') {
        // 봇이 실제 티켓에 쓸 수 없는 리스트: 처리는 끝났으니 사람이 티켓에 답변을 달도록 채널을 부른다. 달 답변을 통째로 적어 준다
        $st = $pdo->prepare("SELECT list_id FROM requests WHERE id = ?");
        $st->execute([$rid]);
        $url = slackai_ticket_url($listUrl, (string)$st->fetchColumn(), $rid);
        $text = slackai_result_note($pdo, $cfg, $resultId, "[자동화] {$what} — 처리 완료: 아래 답변을 티켓에 달아 주세요",
                                    ["처리 지침: {$pb['name']} (자동화)", $url !== '' ? "티켓: {$url}" : '',
                                     '봇은 이 티켓에 글을 쓸 수 없습니다. 아래 답변을 티켓 댓글로 달고 진행상태를 「' . SLACKAI_MARK['done'][0] . '」으로 바꿔 주세요']);
        return slackai_notify_note($pdo, $now, $cfg, $rid, $text . "\n\n**티켓에 달 답변**\n" . trim($reply), $listUrl, $jobId, $post, true);
    }
    $where = empty($r['posted']) ? '답변을 달지 못했습니다' . ((string)($r['reason'] ?? '') !== '' ? " ({$r['reason']})" : '') : '실제 티켓에 답변을 달았습니다';
    $text = slackai_result_note($pdo, $cfg, $resultId, "[자동화] {$what} — {$where}", ["처리 지침: {$pb['name']} (자동화)", '답변: ' . slackai_cut($reply, 150)]);
    return slackai_notify_note($pdo, $now, $cfg, $rid, $text, $listUrl, $jobId, $post);
}

/** 자동화 지침이 실제 처리를 시작했다: 시험 채널의 그 티켓 스레드에 진행중이라고 적는다(끝나면 같은 스레드에 결과가 달린다) */
function slackai_result_start_note(PDO $pdo, int $now, array $cfg, string $rid, string $what, array $pb, string $listUrl, ?int $jobId, callable $post): array {
    try {
        return slackai_notify_note($pdo, $now, $cfg, $rid, "**[자동화] {$what} — 진행중**\n- 처리 지침: {$pb['name']} (자동화)\n"
                                   . '- 실제 처리를 시작했습니다. 끝나면 이 스레드에 결과와 티켓에 달 답변을 올립니다', $listUrl, $jobId, $post);
    } catch (Throwable $e) {
        return ['posted' => false, 'reason' => $e->getMessage()];
    }
}

const SLACKAI_TEST_NOTICE = ':warning: **테스트 실행입니다 — 실제 작업은 하지 않았고, 티켓에도 아무것도 전송하지 않았습니다.** 실행 방식을 자동화로 바꾸면 아래 내용대로 처리되고 전송됩니다.';

/** 시험 채널에 올릴 짧은 글(md): 제목 + 몇 줄 + 처리 결과 화면의 주소 */
function slackai_result_note(PDO $pdo, array $cfg, int $id, string $title, array $lines): string {
    $out = ["**{$title}**"];
    // 테스트 보고는 실제로 한 일이 아니라는 것을 첫머리에 눈에 띄게 적는다
    if (str_starts_with($title, '[테스트]')) $out[] = SLACKAI_TEST_NOTICE;
    foreach (array_slice(array_values(array_filter($lines, fn($l) => trim((string)$l) !== '')), 0, 4) as $l) {
        $out[] = '- ' . slackai_cut(str_replace(["\r", "\n"], ['', ' '], (string)$l), 200);
    }
    $base = slackai_portal_url($pdo, $cfg);
    $out[] = '- 자세히: ' . ($base !== '' ? "{$base}results.php#r{$id}" : "AI-WorkHub › 처리 결과 #{$id}");
    return implode("\n", $out);
}
