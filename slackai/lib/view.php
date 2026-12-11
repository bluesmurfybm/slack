<?php
/**
 * 목록 화면(slackai/index.php)이 받는 티켓 한 건의 전체 상태. slackai_state 에 플레이북·대학·수정안·게시 대상을 더한다.
 */
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/coach.php';

/** @param array $cfg slackai_cfg() + board_channels + list_url */
function slackai_view(PDO $pdo, array $cfg, string $rid) {
    $state = slackai_state($pdo, $rid);

    $st = $pdo->prepare("SELECT * FROM requests WHERE id = ?");
    $st->execute([$rid]);
    $req = $st->fetch() ?: [];
    $school = $req ? slackai_school_resolve($pdo, $req['title'], $req['lms'], $req['body']) : ['status' => 'none'];

    $target = slackai_notify_target($cfg, $req);
    $proposal = slackai_fix_get($pdo, $rid);
    $fixVisible = slackai_fix_visible($proposal, $school, $cfg);
    $jobs = slackai_view_jobs($pdo, $rid, ['commit', 'deploy', 'reply']);

    return $state + [
        // 목록 화면이 문의 원문을 보여 줄 때 쓴다
        'request' => $req ? ['id' => $rid, 'title' => (string)$req['title'], 'body' => mb_strcut((string)($req['body'] ?? ''), 0, 12000, 'UTF-8'),
                             'lms' => (string)($req['lms'] ?? ''), 'board' => (string)($req['board'] ?? ''), 'status' => (string)($req['status'] ?? ''),
                             'req' => (string)($req['req'] ?? ''), 'asg' => (string)($req['asg'] ?? ''), 'created' => (int)($req['created'] ?? 0)] : null,
        // 저장소 주소는 화면으로 보내지 않는다(이름과 버전, 받을 수 있는지만)
        'school' => ['status' => $school['status'], 'name' => $school['name'] ?? '', 'ver' => $school['ver'] ?? '',
                     'vcs' => $school['vcs'] ?? '', 'has_repo' => ($school['repo'] ?? '') !== '', 'vpn' => $school['vpn'] ?? '',
                     'candidates' => $school['candidates'] ?? []],
        // 이 티켓을 사람이 ai-coach 로 처리한 기록(있으면 티켓 맨 위에 바로 보인다)
        'coach' => slackai_coach_for_ticket($pdo, $rid),
        'playbook' => slackai_playbook_for_analysis($pdo, $state['analysis'], $school),
        'action' => slackai_action_get($pdo, $rid),
        // 보이지 않는 수정안은 패치를 화면으로 보내지 않는다
        'proposal' => $fixVisible['show'] ? slackai_view_proposal($proposal) : null,
        'commit_job' => $jobs['commit'],
        'deploy_job' => $jobs['deploy'],
        'reply_job' => $jobs['reply'],
        'fix_enabled' => !empty($cfg['fix_enabled']),
        // 수정안은 자동으로 고칠 수 있다고 판단된 티켓에만 보인다(slackai_fix_visible)
        'fix_show' => $fixVisible['show'],
        'fix_why' => $fixVisible['why'],
        'user_key' => $cfg['user_key'] ?? 'off',
        'my_key' => !empty($cfg['my_key']),
        'practice' => !empty($cfg['practice']),
        'commit_enabled' => !empty($cfg['commit_enabled']),
        'deploy_enabled' => !empty($cfg['deploy_enabled']),
        'action_mode' => $cfg['action_mode'] ?? 'off',
        'post' => ['mode' => $target['mode']],   // ticket(실제 티켓 스레드) | channel(시험 채널) | off
        // 슬랙 리스트에서 이 티켓을 여는 주소
        'ticket_url' => $req ? slackai_ticket_url((string)($cfg['list_url'] ?? ''), (string)($req['list_id'] ?? ''), $rid) : '',
        'can_post' => $target['mode'] !== 'off',
    ];
}

/** 화면에는 패치의 앞부분만 보낸다(전체는 ?r=patch 로 받는다) */
function slackai_view_proposal(?array $p) {
    if (!$p) return null;
    $p['diff_cut'] = strlen((string)$p['diff']) > 60000;
    if ($p['diff_cut']) $p['diff'] = mb_strcut((string)$p['diff'], 0, 60000, 'UTF-8');
    unset($p['repo']);
    return $p;
}

/** 종류별 가장 최근 일감을 한 번에 읽는다. @return array<string, array|null> */
function slackai_view_jobs(PDO $pdo, string $rid, array $kinds) {
    $out = array_fill_keys($kinds, null);
    $in = implode(',', array_fill(0, count($kinds), '?'));
    $st = $pdo->prepare("SELECT id, kind, status, progress, error, cost_usd, created_at, started_at, finished_at FROM slackai_jobs
                         WHERE id IN (SELECT MAX(id) FROM slackai_jobs WHERE request_id = ? AND kind IN ($in) GROUP BY kind)");
    $st->execute(array_merge([$rid], $kinds));
    foreach ($st->fetchAll() as $j) {
        $kind = $j['kind'];
        unset($j['kind']);
        $out[$kind] = $j;
    }
    return $out;
}
