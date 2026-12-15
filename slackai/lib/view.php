<?php
/**
 * 목록 화면(slackai/index.php)이 받는 티켓 한 건의 전체 상태. slackai_state 에 처리 지침·대학·수정안·게시 대상을 더한다.
 */
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/coach.php';
require_once __DIR__ . '/files.php';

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
    $jobs = slackai_view_jobs($pdo, $rid, ['port', 'ship', 'commit', 'deploy', 'reply']);

    return $state + [
        // 목록 화면이 문의 원문을 보여 줄 때 쓴다
        'request' => $req ? ['id' => $rid, 'title' => (string)$req['title'], 'body' => mb_strcut((string)($req['body'] ?? ''), 0, 12000, 'UTF-8'),
                             'lms' => (string)($req['lms'] ?? ''), 'board' => (string)($req['board'] ?? ''), 'status' => (string)($req['status'] ?? ''),
                             'req' => (string)($req['req'] ?? ''), 'asg' => (string)($req['asg'] ?? ''), 'created' => (int)($req['created'] ?? 0),
                             // 진행상태 · 처리담당자 · 예상완료일을 티켓 화면에서 바꿀 때 쓴다(저장은 기존 slack/update.php)
                             'asg_id' => (string)($req['asg_id'] ?? ''), 'date' => (string)($req['date'] ?? ''), 'eta' => (string)($req['eta'] ?? ''),
                             'done' => (string)($req['done'] ?? ''), 'updated' => (int)($req['updated'] ?? 0), 'archived' => (int)($req['archived'] ?? 0),
                             // 문의에 붙은 파일(그림은 화면이 slack/file.php 로 받아 보여 준다)
                             'files' => slackai_request_files((string)($req['attachments'] ?? ''))] : null,
        // 저장소 주소는 화면으로 보내지 않는다(이름과 버전, 받을 수 있는지만)
        'school' => ['status' => $school['status'], 'name' => $school['name'] ?? '', 'ver' => $school['ver'] ?? '',
                     'vcs' => $school['vcs'] ?? '', 'has_repo' => ($school['repo'] ?? '') !== '', 'vpn' => $school['vpn'] ?? '',
                     'candidates' => $school['candidates'] ?? []],
        // [접속정보] 버튼이 열어 볼 대학(번호와 이름만). 접속 정보는 화면이 버튼을 누를 때 EnvHub 에서 그 대학 것만 받는다
        'access' => $req ? slackai_access_schools($pdo, $school, (string)($req['lms'] ?? '')) : [],
        // 이 티켓을 사람이 ai-coach 로 처리한 기록(있으면 티켓 맨 위에 바로 보인다)
        'coach' => slackai_coach_for_ticket($pdo, $rid),
        // 티켓에 직접 붙인 커밋(ai-coach 없이 처리한 티켓용). 봇이 만든 수정안이 있으면 그것과 견준다
        'commits' => slackai_ticket_commits($pdo, $rid, (string)($proposal['diff'] ?? '')),
        // 새 티켓을 처리 기록과 대조한 결과(갈래와 근거 기록). 대조하지 않은 티켓은 null
        'match' => slackai_view_match($pdo, $state['analysis']),
        'playbook' => slackai_playbook_for_analysis($pdo, $state['analysis'], $school),
        'action' => slackai_action_get($pdo, $rid),
        // 보이지 않는 수정안은 패치를 화면으로 보내지 않는다
        'proposal' => $fixVisible['show'] ? slackai_view_proposal($proposal) : null,
        // 패치 옮기기(수정안 만들기): 가장 최근 일감과, 지금 [수정안 만들기] 를 누를 수 있는지
        'port_job' => $jobs['port'],
        'port' => $req ? slackai_port_can($pdo, $cfg, $rid) : ['can' => false, 'why' => ''],
        'port_cancel' => !empty($cfg['fix_enabled']) && slackai_port_cancellable($pdo, $rid),
        // 커밋·운영 배포(lib/ship.php): 상태·결과, 가장 최근 일감, 이 패치를 만든 수정 지침, 켜져 있는 단계
        'ship' => slackai_ship_of($proposal) ?: null,
        'ship_job' => $jobs['ship'],
        'fix_playbook' => slackai_ship_playbook($pdo, $proposal),
        'fix_status' => $proposal ? (string)$proposal['status'] : '',
        'fix_commit' => $proposal ? (string)($proposal['commit_id'] ?? '') : '',
        'ship_can' => ['commit' => !empty($cfg['commit_enabled']) && empty($cfg['practice']), 'deploy' => !empty($cfg['deploy_enabled']) && empty($cfg['practice']),
                       // live: 이 티켓의 수정 지침이 "자동화" 라 승인하면 실제로 커밋·배포한다. 아니면(테스트) 시험 실행만 한다
                       'live' => (function ($pb) { return (bool)($pb && $pb['enabled'] && $pb['auto']); })(slackai_ship_playbook($pdo, $proposal))],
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

function slackai_view_match(PDO $pdo, ?array $a) {
    require_once __DIR__ . '/match.php';
    $route = (string)($a['match_route'] ?? '');
    if (!isset(SLACKAI_MATCH_ROUTES[$route])) return null;
    $run = null;
    if ((int)($a['match_run_id'] ?? 0) > 0) {
        $st = $pdo->prepare("SELECT r.id, r.ticket_id, r.title, r.school_name, r.user_name, r.handling, r.updated_at, t.label AS topic_label
                             FROM slackai_coach_runs r LEFT JOIN slackai_coach_topics t ON t.topic_key = r.topic_key WHERE r.id = ?");
        $st->execute([(int)$a['match_run_id']]);
        if ($r = $st->fetch()) {
            $run = ['id' => (int)$r['id'], 'ticket_id' => (string)$r['ticket_id'], 'title' => (string)$r['title'], 'school' => (string)$r['school_name'],
                    'by' => (string)$r['user_name'], 'at' => substr((string)$r['updated_at'], 0, 10), 'topic' => (string)$r['topic_label'],
                    'handling' => SLACKAI_COACH_HANDLINGS[$r['handling']]['label'] ?? (string)$r['handling']];
        }
    }
    return ['route' => $route, 'label' => SLACKAI_MATCH_ROUTES[$route], 'conf' => (float)$a['match_conf'], 'reason' => (string)($a['match_reason'] ?? ''), 'run' => $run];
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
