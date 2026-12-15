<?php
/**
 * 처리 지침 실행의 뒤 절반: 커밋 → 운영 배포 (일감 종류 ship).
 *
 * 앞 절반(lib/port.php)이 수정 지침에 따라 그 대학 소스에 맞는 패치를 만들어 둔다. 여기서는 그 패치를
 *   1. 그 대학 저장소에 커밋하고(svn 은 svn commit, git 은 commit 뒤 push)
 *   2. blue-app 의 safepush 로 그 커밋의 파일만 운영 서버에 올린다.
 * 실행은 사무실 작업기(slackai/worker/wk/ship.py)가 한다. 모델은 쓰지 않는다.
 *
 * 언제, 어떻게 실행되나 — 수정 지침의 설정(처리 지침 화면)
 *   미사용(enabled=0)            쓰지 않는다
 *   테스트(enabled=1, auto=0)    시험 실행만 한다: 패치가 만들어지면 지금 소스에 들어가는지만 확인하고 결과를 시험 채널에 알린다.
 *                                화면의 [승인] 도 시험 실행이다. 저장소와 운영 서버는 건드리지 않는다
 *   자동화(enabled=1, auto=1)    패치가 만들어지고 안전 조건(문법 검사 통과, 타 업체 플러그인 미포함)을 채우면 사람 없이 커밋·배포한다.
 *                                조건을 못 채우면 화면에서 개발자가 [승인] 을 눌러 커밋·배포한다. 자동 실행이 실패하면 그 주제의 자동 처리를 끈다
 *
 * 상태(slackai_proposals.ship, JSON)
 *   wait            작업기가 실행 중
 *   committed       커밋만 됨(배포를 쓰지 않는 설정이거나 작업기가 배포를 허용하지 않음)
 *   deployed        커밋되고 운영에 반영됨
 *   commit_failed   커밋하지 못함 → 패치는 다시 확인 대기로 돌아간다
 *   deploy_failed   커밋은 됐는데 배포가 실패함           → [재배포]
 *   mismatch        커밋은 됐는데 배포 계획의 파일이 이번 커밋의 파일과 다름(배포하지 않았다) → [재배포]
 * 실패 글은 화면에 남고, [메시지 지우기] 로 사람이 지운다(상태는 그대로다).
 *
 * 시험 실행(수정 지침이 테스트일 때): 위 흐름을 그대로 타되 작업기는 패치가 지금 소스에 들어가는지만 확인하고
 * 커밋·배포를 하지 않는다. 상태는 dry 가 되고 패치는 확인 대기 그대로다. 결과는 시험 채널(slackai_post_channel)에 알린다.
 *
 * 스위치: slackai_fix_enabled · slackai_commit_enabled(커밋) · slackai_deploy_enabled(배포) + 작업기 SLACKAI_SHIP_ALLOW(commit|deploy).
 * svn 대학과 git 대학을 모두 한다.
 */
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/port.php';

const SLACKAI_SHIP_FAILED = ['commit_failed', 'deploy_failed', 'mismatch'];

function slackai_ship_of(?array $p): array {
    $s = $p ? json_decode((string)($p['ship'] ?? ''), true) : null;
    return is_array($s) ? $s : [];
}

function slackai_ship_set(PDO $pdo, int $now, string $rid, array $ship, array $more = []): void {
    $sets = ['ship = ?', 'updated_at = ?'];
    $vals = [json_encode($ship, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), slackai_dt($now)];
    foreach ($more as $col => $v) { $sets[] = "`{$col}` = ?"; $vals[] = $v; }
    $vals[] = $rid;
    $pdo->prepare("UPDATE slackai_proposals SET " . implode(', ', $sets) . " WHERE request_id = ?")->execute($vals);
}

/** 화면용: 이 티켓의 패치를 만든(만들) 수정 지침 */
function slackai_ship_playbook(PDO $pdo, ?array $p): ?array {
    $pb = $p && (int)($p['playbook_id'] ?? 0) ? slackai_playbook($pdo, (int)$p['playbook_id']) : null;
    return $pb ? ['id' => (int)$pb['id'], 'name' => (string)$pb['name'], 'auto' => (int)$pb['auto'], 'enabled' => (int)$pb['enabled']] : null;
}

/**
 * 커밋·배포를 건다.
 *   $step 'all'     승인: 커밋하고 (배포가 켜져 있으면) 운영에 올린다. 확인 대기 · 반려 · 승인(직접 커밋) 상태에서
 *   $step 'deploy'  재배포: 이미 커밋된 것을 운영에 다시 올린다
 * @return array{id:int, created:bool}
 */
function slackai_ship_request(PDO $pdo, int $now, array $cfg, string $rid, string $step, string $message, string $by, bool $auto = false): array {
    if (empty($cfg['fix_enabled'])) throw new SlackAiError('코드 수정 처리 지침이 꺼져 있습니다(slackai_fix_enabled)');
    if (empty($cfg['commit_enabled'])) throw new SlackAiError('커밋·배포 실행이 꺼져 있습니다(slackai_commit_enabled)');
    $p = slackai_fix_get($pdo, $rid);
    if (!$p) throw new SlackAiError('실행할 코드 수정이 없습니다');
    $in = slackai_school_input($pdo, $rid);
    if (!in_array($in['school']['vcs'] ?? '', ['svn', 'git'], true)) throw new SlackAiError('저장소 종류(svn · git)를 알 수 없습니다(EnvHub 의 저장소 칸을 확인하세요)');
    $ship = slackai_ship_of($p);
    if (($ship['state'] ?? '') === 'wait') throw new SlackAiError('이미 실행 중입니다');
    $base = ['by' => $by, 'auto' => (int)$auto, 'at' => $now, 'hidden' => false];

    if ($step === 'deploy') {
        if (empty($cfg['deploy_enabled'])) throw new SlackAiError('운영 배포가 꺼져 있습니다(slackai_deploy_enabled)');
        if ($p['status'] !== 'committed' || (string)$p['commit_id'] === '') throw new SlackAiError('커밋된 뒤에만 배포할 수 있습니다');
        $job = slackai_enqueue($pdo, $now, 'ship', $rid, ['step' => 'deploy', 'deploy' => true], $by, 7);
        slackai_ship_set($pdo, $now, $rid, ['state' => 'wait', 'step' => 'deploy', 'commit' => $ship['commit'] ?? null, 'was' => $ship['state'] ?? ''] + $base);
    } elseif ($step === 'all') {
        if (!in_array($p['status'], ['proposed', 'rejected', 'approved'], true)) throw new SlackAiError('지금 상태에서는 실행할 수 없습니다');
        if ($p['lint']) throw new SlackAiError('php 문법 오류가 있어 실행할 수 없습니다');
        if ((string)$p['diff'] === '') throw new SlackAiError('바뀐 내용이 없습니다');
        $msg = slackai_fix_message($message !== '' ? $message : (string)$p['commit_msg'], true);
        // 시험 실행: 수정 지침이 "자동화" 가 아니면 저장소·서버를 건드리지 않는다. 패치는 확인 대기 그대로 둔다
        $pb = slackai_ship_playbook($pdo, $p);
        $dry = !($pb && $pb['enabled'] && $pb['auto']);
        if ($dry && $p['status'] === 'approved') throw new SlackAiError('지금 상태에서는 실행할 수 없습니다');
        $job = slackai_enqueue($pdo, $now, 'ship', $rid, ['step' => 'all', 'deploy' => !empty($cfg['deploy_enabled']), 'dry' => $dry], $by, 7);
        slackai_ship_set($pdo, $now, $rid, ['state' => 'wait', 'step' => 'all', 'dry' => $dry, 'deploy_on' => !empty($cfg['deploy_enabled'])] + $base,
                         $dry ? ['commit_msg' => $msg]
                              : ['status' => 'committing', 'commit_msg' => $msg, 'decided_by' => slackai_cut($by, 190), 'decided_at' => slackai_dt($now)]);
    } else {
        throw new SlackAiError('모르는 단계입니다');
    }
    // 실제 커밋·배포를 시작한다: 티켓을 진행중으로, 처리담당자에 봇을 넣는다(시험 실행은 건드리지 않는다)
    if ($job['created'] && $step === 'all' && empty($dry)) slackai_ticket_mark_quiet($pdo, $now, $cfg, $rid, 'start');
    if ($job['created']) slackai_event($pdo, $now, $by, 'ship.requested', $rid, $job['id'], ['step' => $step, 'auto' => (int)$auto, 'deploy' => (int)!empty($cfg['deploy_enabled'])]);
    return $job;
}

/** 작업기에게 줄 입력 */
function slackai_ship_input(PDO $pdo, string $rid, array $params): array {
    $p = slackai_fix_get($pdo, $rid);
    $step = ($params['step'] ?? '') === 'deploy' ? 'deploy' : 'all';
    $dry = $step === 'all' && !empty($params['dry']);
    $want = $dry ? ['proposed', 'rejected'] : [$step === 'all' ? 'committing' : 'committed'];
    if (!$p || !in_array($p['status'], $want, true)) throw new SlackAiError('실행할 코드 수정이 없습니다');
    $in = slackai_school_input($pdo, $rid);
    return ['request' => ['id' => $rid, 'title' => (string)$in['request']['title']], 'school' => $in['school'],
            'step' => $step, 'deploy' => !empty($params['deploy']), 'dry' => $dry, 'commit_id' => (string)($p['commit_id'] ?? ''),
            'proposal' => ['diff' => (string)$p['diff'], 'files' => array_values(array_filter(array_column($p['files'], 'file'))),
                           'revision' => (string)$p['revision'], 'message' => (string)$p['commit_msg']]];
}

/** 자동으로 실행한 것이 실패하면 그 주제의 자동 처리를 끈다(사람이 처리 기록 화면에서 다시 켠다) */
function slackai_ship_auto_off(PDO $pdo, array $p, string $rid, string $why): void {
    if (!(int)($p['playbook_id'] ?? 0)) return;
    $pdo->prepare("UPDATE slackai_coach_topics t JOIN slackai_playbooks pb ON pb.topic_key = t.topic_key SET t.auto_off = 1, t.auto_off_reason = ? WHERE pb.id = ?")
        ->execute([slackai_cut("자동 커밋·배포 실패({$rid}): {$why}", 300), (int)$p['playbook_id']]);
}

/** 작업기 보고(done) 저장 */
function slackai_save_ship(PDO $pdo, int $now, array $job, array $result, array $usage): array {
    $rid = (string)$job['request_id'];
    $r = is_array($result['ship'] ?? null) ? $result['ship'] : null;
    if (!$r) throw new SlackAiError('커밋·배포 결과가 없습니다');
    $p = slackai_fix_get($pdo, $rid, false);
    $ship = slackai_ship_of($p);
    if (!$p || ($ship['state'] ?? '') !== 'wait') throw new SlackAiError('실행 중인 커밋·배포가 없습니다');
    $step = $ship['step'] ?? 'all';
    $more = [];
    if (!empty($ship['dry'])) {
        // 시험 실행: 저장소·서버에는 아무것도 하지 않았다. 패치는 확인 대기 그대로다
        $d = is_array($r['dry'] ?? null) ? $r['dry'] : ['ok' => false, 'summary' => '시험 실행 결과가 없습니다'];
        $ship = ['state' => 'dry', 'at' => $now, 'hidden' => false,
                 'result' => ['ok' => !empty($d['ok']), 'summary' => slackai_cut($d['summary'] ?? '', 1000), 'output' => slackai_cut($d['output'] ?? '', 6000),
                              'files' => array_slice(array_values(array_filter(array_map('slackai_repo_path', (array)($d['files'] ?? [])))), 0, 50)]] + $ship;
        slackai_ship_set($pdo, $now, $rid, $ship);
        slackai_event($pdo, $now, (string)($ship['by'] ?? 'bot'), 'ship.dry', $rid, (int)$job['id'], ['ok' => (int)$ship['result']['ok'], 'auto' => (int)!empty($ship['auto'])]);
        return ['kind' => 'ship', 'state' => 'dry', 'commit' => ''];
    }
    $text = fn($a) => ['summary' => slackai_cut($a['summary'] ?? '', 1000), 'output' => slackai_cut($a['output'] ?? '', 6000)];

    if ($step === 'all') {
        $c = is_array($r['commit'] ?? null) ? $r['commit'] : [];
        $id = strtolower(trim((string)($c['id'] ?? '')));
        $ok = !empty($c['ok']) && preg_match('/^(r\d{1,9}|[0-9a-f]{7,40})$/', $id);   // svn 리비전 또는 git 커밋
        $ship['commit'] = ['ok' => (bool)$ok, 'id' => $ok ? $id : ''] + $text($c);
        if (!$ok) {
            $ship['state'] = 'commit_failed';
            $more = ['status' => 'proposed'];
        } else {
            $ship['state'] = 'committed';
            $more = ['status' => 'committed', 'commit_id' => $id];
            slackai_event($pdo, $now, (string)($ship['by'] ?? 'bot'), 'fix.committed', $rid, (int)$job['id'], ['commit' => $id, 'by' => 'bot', 'target' => 'school']);
        }
    }
    if ($ship['state'] !== 'commit_failed' && is_array($r['deploy'] ?? null)) {
        $d = $r['deploy'];
        $state = in_array($d['state'] ?? '', ['deployed', 'failed', 'mismatch', 'skipped'], true) ? $d['state'] : 'failed';
        $names = fn($k) => array_slice(array_values(array_filter(array_map('slackai_repo_path', (array)($d[$k] ?? [])))), 0, 50);
        $ship['deploy'] = ['state' => $state, 'files' => $names('files'), 'missing' => $names('missing')] + $text($d);
        $ship['state'] = ['deployed' => 'deployed', 'failed' => 'deploy_failed', 'mismatch' => 'mismatch', 'skipped' => 'committed'][$state];
    } elseif ($step === 'deploy') {
        $ship['deploy'] = ['state' => 'failed', 'summary' => '배포 결과가 없습니다', 'output' => '', 'files' => [], 'missing' => []];
        $ship['state'] = 'deploy_failed';
    }
    $ship['at'] = $now;
    $ship['hidden'] = false;
    unset($ship['was']);
    slackai_ship_set($pdo, $now, $rid, $ship, $more);
    $failed = in_array($ship['state'], SLACKAI_SHIP_FAILED, true);
    if ($failed && !empty($ship['auto'])) slackai_ship_auto_off($pdo, $p, $rid, (string)(($ship['deploy'] ?? $ship['commit'] ?? [])['summary'] ?? ''));
    slackai_event($pdo, $now, (string)($ship['by'] ?? 'bot'), $failed ? 'ship.failed' : 'ship.done', $rid, (int)$job['id'], ['state' => $ship['state'], 'auto' => (int)!empty($ship['auto'])]);
    return ['kind' => 'ship', 'state' => $ship['state'], 'commit' => (string)($ship['commit']['id'] ?? '')];
}

/** 일감이 실패로 끝났을 때(작업기 오류): 커밋 전이면 다시 확인 대기로, 배포 단계면 배포 실패로 둔다 */
function slackai_ship_job_failed(PDO $pdo, int $now, string $rid, string $error): void {
    $p = slackai_fix_get($pdo, $rid, false);
    $ship = slackai_ship_of($p);
    if (!$p || ($ship['state'] ?? '') !== 'wait') return;
    $msg = ['summary' => slackai_cut($error, 1000), 'output' => ''];
    if (!empty($ship['dry'])) {
        slackai_ship_set($pdo, $now, $rid, ['state' => 'dry', 'at' => $now, 'hidden' => false, 'result' => ['ok' => false, 'files' => []] + $msg] + $ship);
        return;
    }
    if ($p['status'] === 'committing') {
        $ship = ['state' => 'commit_failed', 'commit' => ['ok' => false, 'id' => ''] + $msg] + $ship;
        $more = ['status' => 'proposed'];
    } else {
        $ship = ['state' => 'deploy_failed', 'deploy' => ['state' => 'failed', 'files' => [], 'missing' => []] + $msg] + $ship;
        $more = [];
    }
    $ship['at'] = $now; $ship['hidden'] = false;
    slackai_ship_set($pdo, $now, $rid, $ship, $more);
    if (!empty($ship['auto'])) slackai_ship_auto_off($pdo, $p, $rid, $msg['summary']);
}

/** [메시지 지우기]: 실패 글을 화면에서 지운다. 상태(커밋됨 · 배포 안 됨)는 그대로다 */
function slackai_ship_dismiss(PDO $pdo, int $now, string $rid, string $by): void {
    $p = slackai_fix_get($pdo, $rid, false);
    $ship = slackai_ship_of($p);
    if (!$p || !in_array($ship['state'] ?? '', array_merge(SLACKAI_SHIP_FAILED, ['dry']), true) || !empty($ship['hidden'])) throw new SlackAiError('지울 메시지가 없습니다');
    $ship['hidden'] = true;
    slackai_ship_set($pdo, $now, $rid, $ship);
    slackai_event($pdo, $now, $by, 'ship.dismissed', $rid, null, ['state' => $ship['state']]);
}

/**
 * 패치가 만들어진 뒤: 안전 조건을 채우면 사람 없이 건다 — 수정 지침이 "자동화" 면 커밋·배포, "테스트" 면 시험 실행(결과를 시험 채널에 알림).
 * @return string 무엇을 했는지(테스트·기록용)
 */
function slackai_ship_after(PDO $pdo, int $now, array $cfg, int $jobId): string {
    $st = $pdo->prepare("SELECT kind, status, request_id FROM slackai_jobs WHERE id = ?");
    $st->execute([$jobId]);
    $job = $st->fetch();
    if (!$job || $job['kind'] !== 'port' || $job['status'] !== 'done') return 'skip';
    if (empty($cfg['fix_enabled']) || empty($cfg['commit_enabled'])) return 'off';
    $rid = (string)$job['request_id'];
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p || $p['status'] !== 'proposed' || $p['lint'] || slackai_ship_of($p)) return 'review';   // 못 만든 것, 문법 오류, 이미 한 번 실행한 것은 사람이 본다
    $pb = slackai_ship_playbook($pdo, $p);
    if (!$pb || !$pb['enabled']) return 'review';
    foreach (array_column($p['files'], 'file') as $f) if (slackai_port_third_party((string)$f)) return 'review';
    try {
        // 테스트 지침이면 여기서 걸리는 것은 시험 실행이다(slackai_ship_request 가 지침의 설정을 보고 정한다)
        return slackai_ship_request($pdo, $now, $cfg, $rid, 'all', '', 'auto', true)['created'] ? ($pb['auto'] ? 'queued' : 'test') : 'open';
    } catch (SlackAiError $e) {
        return 'review: ' . $e->getMessage();
    }
}

/**
 * 커밋·배포 일감이 끝나면 그 결과를 시험 채널(slackai_post_channel)의 그 티켓 스레드에 알린다. 시험 실행이면 "실제였다면 무엇을 했을지" 를 적는다.
 * 실제 티켓 스레드에는 쓰지 않는다(slackai_notify_note).
 */
function slackai_ship_notify(PDO $pdo, int $now, array $cfg, int $jobId, string $listUrl, callable $post): array {
    $st = $pdo->prepare("SELECT kind, status, request_id FROM slackai_jobs WHERE id = ?");
    $st->execute([$jobId]);
    $job = $st->fetch();
    if (!$job || $job['kind'] !== 'ship' || $job['status'] !== 'done') return ['posted' => false, 'reason' => 'skip'];
    $rid = (string)$job['request_id'];
    $p = slackai_fix_get($pdo, $rid, false);
    $ship = slackai_ship_of($p);
    if (!$p || !$ship || ($ship['state'] ?? '') === 'wait') return ['posted' => false, 'reason' => 'skip'];
    // 운영 서버까지 반영됐으면 티켓을 확인요청(운영서버반영)으로 바꾼다
    if (($ship['state'] ?? '') === 'deployed') slackai_ticket_mark_quiet($pdo, $now, $cfg, $rid, 'done');
    // 전체 내용은 처리 결과 화면에 두고, 채널에는 요약과 그 주소만 올린다
    require_once __DIR__ . '/results.php';
    $full = slackai_ship_note($pdo, $p, $ship);
    $lines = explode("\n", $full);
    $dry = ($ship['state'] ?? '') === 'dry';
    $ok = $dry ? !empty($ship['result']['ok']) : in_array($ship['state'], ['committed', 'deployed'], true);
    $out = (string)(($ship['result'] ?? [])['output'] ?? '') ?: (string)(($ship['deploy'] ?? [])['output'] ?? '') ?: (string)(($ship['commit'] ?? [])['output'] ?? '');
    $pb = (int)($p['playbook_id'] ?? 0) ? slackai_playbook($pdo, (int)$p['playbook_id']) : null;
    $title = trim($lines[0], '*');
    $id = slackai_result_add($pdo, $now, $rid, $pb, 'fix', $dry ? 'test' : (!empty($ship['auto']) ? 'auto' : 'manual'), $ok, $title, ltrim((string)($lines[1] ?? ''), '- '),
                             implode("\n", array_slice($lines, 1)) . ($out !== '' ? "\n\n" . $out : ''), $jobId);
    $short = array_values(array_filter($lines, fn($l) => str_starts_with($l, '- 확인 결과') || str_starts_with($l, '- 커밋:') || str_starts_with($l, '- 처리 지침') || str_starts_with($l, '- 파일(')));
    return slackai_notify_note($pdo, $now, $cfg, $rid, slackai_result_note($pdo, $cfg, $id, $title, array_map(fn($l) => substr($l, 2), $short)), $listUrl, $jobId, $post);
}

/** 시험 채널에 올릴 글(md) */
function slackai_ship_note(PDO $pdo, array $p, array $ship): string {
    $pb = slackai_ship_playbook($pdo, $p);
    $files = array_values(array_filter(array_column($p['files'], 'file')));
    $who = !empty($ship['auto']) ? '처리 지침이 자동으로 실행' : '승인: ' . (string)($ship['by'] ?? '');
    $lines = [];
    if (($ship['state'] ?? '') === 'dry') {
        $r = $ship['result'] ?? [];
        $lines[] = '**[테스트] 코드 수정 커밋·배포 시험 실행 — 실제 저장소와 운영 서버에는 아무것도 하지 않았습니다**';
        $lines[] = '- 확인 결과: ' . (!empty($r['ok']) ? '패치가 지금 소스에 그대로 들어갑니다' : '실패 — ' . (string)($r['summary'] ?? ''));
        if (!empty($r['ok']) && ($r['summary'] ?? '') !== '') $lines[] = '- ' . $r['summary'];
        $lines[] = '- 실제였다면: ' . strtoupper((string)$p['vcs']) . ' 저장소에 커밋' . (!empty($ship['deploy_on']) ? ' → safepush 로 아래 파일만 운영 서버에 배포' : '(운영 배포는 꺼져 있음)');
    } else {
        $label = ['committed' => '커밋됨(운영 배포 안 함)', 'deployed' => '커밋하고 운영 서버에 반영함', 'commit_failed' => '커밋 실패',
                  'deploy_failed' => '커밋됨 · 운영 배포 실패', 'mismatch' => '커밋됨 · 배포 계획이 달라 운영에 올리지 않음'][$ship['state']] ?? (string)$ship['state'];
        $lines[] = "**코드 수정 커밋·배포 — {$label}**";
        if ((string)($p['commit_id'] ?? '') !== '') $lines[] = '- 커밋: ' . $p['commit_id'];
        $why = (string)(($ship['deploy'] ?? [])['summary'] ?? '') ?: (string)(($ship['commit'] ?? [])['summary'] ?? '');
        if ($why !== '') $lines[] = '- ' . $why;
        $missing = (array)(($ship['deploy'] ?? [])['missing'] ?? []);
        if ($missing) $lines[] = '- 배포 계획에 없는 파일: ' . implode(', ', $missing);
    }
    $lines[] = '- 처리 지침: ' . ($pb ? $pb['name'] . ' (' . ($pb['auto'] ? '자동화' : '테스트') . ')' : '-');
    $lines[] = '- 실행: ' . $who;
    $lines[] = '- 커밋 메시지: ' . str_replace("\n", ' / ', (string)$p['commit_msg']);
    $lines[] = '- 파일(' . count($files) . '): ' . implode(', ', array_slice($files, 0, 10));
    $lines[] = '- 기준 리비전: ' . ((string)$p['revision'] ?: '-');
    return implode("\n", $lines);
}

