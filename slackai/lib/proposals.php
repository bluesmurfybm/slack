<?php
/**
 * 수정안 → 코드 반영(commit) → 적용·긴급 패치(deploy).
 *
 * 수정안: 패치(diff) 한 건. 봇이 소스를 읽고 처음부터 쓰던 기능은 뺐고, ai-coach 처리 기록의 패치를 이 대학 소스에 맞춰 옮긴 것(lib/port.php)이 여기로 올라온다(slackai_save_fix).
 *   화면에는 개발자 PC 까지 가지 않고 고칠 수 있다고 판단된 것만 보인다(slackai_fix_visible).
 *   proposed(검토 대기) → [승인하고 코드 반영] → committing(워커가 커밋·push 하는 중) → committed(커밋 아이디가 자동으로 기록됨)
 *                       → [반려] rejected
 *   커밋하는 곳: base 가 csms45(고친 파일이 모두 csms45 와 같음)면 csms45 저장소, 아니면 그 대학 저장소.
 *   커밋·push 뒤에 워커가 지식방(blue-knowledge)에도 기록한다(/blue-app:know-record <커밋> --auto). 결과는 commit_info.record.
 *   코드 반영이 꺼져 있거나(slackai_commit_enabled) svn 대학이면 approved 로만 두고, 개발자가 직접 커밋한 뒤 커밋 아이디를 기록한다.
 *
 * 적용·긴급 패치: 커밋이 기록된(committed) 수정안만, 미리 보기 → 확인의 두 번 누름으로.
 *   one = 적용(해당 대학에만): 티켓의 대학 하나.   all = 모든 대학에 긴급 패치: 등록된 git 대학 전체(csms45 커밋일 때만).
 *   워커가 blue-app 의 deploy.py(deploy-lxp-projects)를 정해진 인자로 실행한다. 병합(cherry-pick)·push·운영 배포,
 *   허용 스위치·목록 밖 변경 차단·VPN 제외는 deploy.py 가 하는 그대로다.
 *
 * 답변: 코드 적용이 끝난 뒤 반영 내용으로 완료 답변 초안을 만든다(아래 slackai_reply_*).
 *
 * 설정(config.php): slackai_fix_enabled, slackai_commit_enabled, slackai_deploy_enabled (모두 기본 false).
 * 워커 .env 도 각각 허용해야 한다.
 */
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/school.php';

const SLACKAI_FIX_TAGS     = ['improve', 'bugfix', 'security'];
const SLACKAI_DEPLOY_TARGETS = ['one', 'all'];
const SLACKAI_FIX_DIFF_MAX = 300000;

/**
 * 수정안을 화면에 보일지. 수정안은 항상 보이는 것이 아니라, 개발자 PC 까지 가지 않고 고칠 수 있다고 판단된 티켓에만 보인다:
 * 패치가 있고 · 문법 검사를 통과했고(타 업체 플러그인을 건드린 것은 blocked) · 대학이 하나로 정해져 저장소를 받을 수 있을 때.
 * 이미 승인·반영에 들어간 수정안은 끝까지 보인다.
 * @param array|null $p slackai_fix_get() 의 결과(lint 는 배열)
 * @return array{show: bool, why: string} why 는 수정안이 있는데도 보이지 않는 이유(없으면 빈 글)
 */
function slackai_fix_visible(?array $p, array $school, array $cfg): array {
    if (empty($cfg['fix_enabled']) || !$p) return ['show' => false, 'why' => ''];
    if (in_array($p['status'], ['committing', 'approved', 'committed'], true)) return ['show' => true, 'why' => ''];
    if ($p['status'] === 'rejected') return ['show' => false, 'why' => '반려한 코드 수정입니다'];
    if ($p['status'] !== 'proposed' || (int)($p['diff_size'] ?? strlen((string)($p['diff'] ?? ''))) === 0) {
        return ['show' => false, 'why' => '이 문의는 자동으로 고칠 수 있는 코드 수정이 없습니다' . (!empty($p['lint']) ? ' (' . implode(', ', array_slice($p['lint'], 0, 3)) . ')' : '')];
    }
    if (!empty($p['lint'])) return ['show' => false, 'why' => '코드 수정에 php 문법 오류가 있어 쓰지 않습니다'];
    if (($school['status'] ?? '') !== 'confirmed') return ['show' => false, 'why' => '대학이 하나로 정해지지 않아 코드 수정을 쓰지 않습니다'];
    if (($school['repo'] ?? '') === '') return ['show' => false, 'why' => '이 대학의 저장소 주소가 없어 코드 수정을 쓰지 않습니다'];
    return ['show' => true, 'why' => ''];
}

function slackai_fix_get(PDO $pdo, string $rid, bool $withDiff = true) {
    $st = $pdo->prepare("SELECT * FROM slackai_proposals WHERE request_id = ?");
    $st->execute([$rid]);
    $p = $st->fetch();
    if (!$p) return null;
    foreach (['files', 'lint', 'deploy', 'commit_info'] as $k) $p[$k] = json_decode((string)($p[$k] ?? ''), true) ?: (in_array($k, ['deploy', 'commit_info'], true) ? null : []);
    $p['diff_size'] = strlen((string)$p['diff']);
    if (!$withDiff) unset($p['diff']);
    return $p;
}

/**
 * 티켓의 대학과 저장소. 커밋·적용·완료 답변이 쓴다. 대학이 하나로 정해지지 않았거나 저장소 주소가 없으면 SlackAiError.
 * @param callable|null $comments fn(array $requestRow): string
 * @return array{request: array, school: array}
 */
function slackai_school_input(PDO $pdo, string $rid, ?callable $comments = null) {
    $st = $pdo->prepare("SELECT id, list_id, board, title, body, lms, status, priority, team, cmt_count, `date`, created FROM requests WHERE id = ?");
    $st->execute([$rid]);
    $req = $st->fetch();
    if (!$req) throw new SlackAiError('티켓이 없습니다', 404);
    $req['comments'] = ($comments && (int)$req['cmt_count'] > 0) ? (string)$comments($req) : '';

    $school = slackai_school_resolve($pdo, $req['title'], $req['lms'], $req['body']);
    if ($school['status'] === 'ambiguous') throw new SlackAiError('대학이 하나로 정해지지 않습니다: ' . implode(', ', $school['candidates']));
    if ($school['status'] !== 'confirmed') throw new SlackAiError('티켓의 대학을 EnvHub 에서 찾지 못했습니다(제목의 [대학] 표기와 LMS 주소를 확인하세요)');
    if ($school['repo'] === '') throw new SlackAiError("EnvHub 에 {$school['name']} 의 저장소 주소가 없습니다");
    return ['request' => $req,
            'school' => ['id' => $school['id'], 'name' => $school['name'], 'ver' => $school['ver'], 'repo' => $school['repo'], 'vcs' => $school['vcs'], 'vpn' => $school['vpn']]];
}

/** 저장소 안의 상대 경로만 받는다 */
function slackai_repo_path($p) {
    $p = str_replace('\\', '/', trim((string)$p));
    while (strncmp($p, './', 2) === 0) $p = substr($p, 2);
    if ($p === '' || strlen($p) > 300 || strpos($p, '..') !== false || preg_match('~^[a-z]:|^/|[\x00-\x1f<>"|?*]~i', $p)) return '';
    return $p;
}

/**
 * 수정안 한 건을 저장한다(티켓당 1행, 다시 저장하면 승인·커밋·적용 기록을 지우고 검토 대기로 돌아간다).
 * 지금은 이것을 부르는 일감이 없다 — 봇이 소스를 읽고 수정안을 쓰던 기능을 뺐다. ai-coach 처리 기록의 패치를 수정안으로 올릴 때 쓴다.
 * @param array $job    ['id' => 일감 번호(없으면 0), 'request_id' => 티켓]
 * @param array $result ['proposal' => [diff, files, blocked, lint, base, commit_msg, summary_md], 'basis' => [school, repo, vcs, revision]]
 */
function slackai_save_fix(PDO $pdo, int $now, array $job, array $result, array $usage) {
    $p = is_array($result['proposal'] ?? null) ? $result['proposal'] : null;
    if (!$p) throw new SlackAiError('코드 수정이 없습니다');
    $diff = (string)($p['diff'] ?? '');
    if (strlen($diff) > SLACKAI_FIX_DIFF_MAX) throw new SlackAiError('패치가 너무 큽니다');
    $files = [];
    foreach ((array)($p['files'] ?? []) as $f) {
        if (!is_array($f)) continue;
        $file = slackai_repo_path($f['file'] ?? '');
        if ($file === '') continue;
        $files[] = ['file' => $file, 'csms45' => in_array($f['csms45'] ?? '', ['same', 'differs', 'missing', 'new'], true) ? $f['csms45'] : ''];
        if (count($files) >= 30) break;
    }
    $blocked = array_values(array_filter(array_map('slackai_repo_path', (array)($p['blocked'] ?? []))));
    $lint = [];
    foreach (array_slice((array)($p['lint'] ?? []), 0, 20) as $l) if (is_string($l)) $lint[] = slackai_cut($l, 300);
    $basis = is_array($result['basis'] ?? null) ? $result['basis'] : [];
    $vcs = in_array($basis['vcs'] ?? '', ['git', 'svn'], true) ? $basis['vcs'] : null;
    // 타 업체 플러그인을 건드렸거나 패치가 없으면 검토 대상이 아니다(보고만)
    $status = ($blocked || $diff === '') ? 'blocked' : 'proposed';
    $base = ($p['base'] ?? '') === 'csms45' && $vcs === 'git' ? 'csms45' : 'school';
    $at = slackai_dt($now);
    $msg = slackai_fix_message((string)($p['commit_msg'] ?? ''), false);
    $pdo->prepare("INSERT INTO slackai_proposals (request_id, status, summary_md, diff, files, lint, base, scope, school, repo, vcs, revision,
                       commit_id, decided_by, decided_at, deploy, commit_msg, commit_info, reply_md, model, cost_usd, job_id, created_at, updated_at)
                   VALUES (?,?,?,?,?,?,?, NULL, ?,?,?,?, NULL, NULL, NULL, NULL, ?, NULL, NULL, ?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE status=VALUES(status), summary_md=VALUES(summary_md), diff=VALUES(diff), files=VALUES(files), lint=VALUES(lint),
                    base=VALUES(base), scope=NULL, school=VALUES(school), repo=VALUES(repo), vcs=VALUES(vcs), revision=VALUES(revision),
                    commit_id=NULL, decided_by=NULL, decided_at=NULL, deploy=NULL, commit_msg=VALUES(commit_msg), commit_info=NULL, reply_md=NULL, model=VALUES(model), cost_usd=VALUES(cost_usd),
                    job_id=VALUES(job_id), updated_at=VALUES(updated_at)")
        ->execute([(string)$job['request_id'], $status, slackai_cut($p['summary_md'] ?? '', 3000) ?: null, $blocked ? '' : $diff,
                   json_encode($files, JSON_UNESCAPED_UNICODE), json_encode($blocked ? array_map(fn($b) => "타 업체 플러그인: {$b}", $blocked) : $lint, JSON_UNESCAPED_UNICODE),
                   $base, slackai_cut($basis['school'] ?? '', 120) ?: null, slackai_cut($basis['repo'] ?? '', 300) ?: null, $vcs,
                   slackai_cut($basis['revision'] ?? '', 80) ?: null, $msg !== '' ? $msg : null, $usage[0], $usage[3], (int)($job['id'] ?? 0) ?: null, $at, $at]);
    return ['kind' => 'fix', 'status' => $status, 'files' => count($files), 'base' => $base];
}

/**
 * 커밋 메시지를 다듬는다. $strict 면 비었거나 끝에 #improve·#bugfix·#security 가 없을 때 거절한다.
 * 공동 작성자(Co-Authored-By) 줄은 넣지 않는 것이 규칙이라 있으면 뺀다.
 */
function slackai_fix_message(string $msg, bool $strict = true) {
    $lines = [];
    foreach (preg_split('/\r\n|\r|\n/', $msg) as $l) {
        $l = rtrim(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/u', '', $l) ?? '');
        if (preg_match('/^\s*co-authored-by\s*:/i', $l)) continue;
        $lines[] = $l;
    }
    $msg = slackai_cut(trim(implode("\n", $lines)), 1000);
    if (!$strict) return $msg;
    if ($msg === '') throw new SlackAiError('커밋 메시지를 적어 주세요');
    if (!preg_match('/#(' . implode('|', SLACKAI_FIX_TAGS) . ')$/', $msg)) throw new SlackAiError('커밋 메시지 끝에 #bugfix · #improve · #security 중 하나를 붙여 주세요');
    if (mb_strlen(explode("\n", $msg)[0], 'UTF-8') > 100) throw new SlackAiError('커밋 메시지 첫 줄은 100자까지입니다');
    return $msg;
}

/**
 * [승인하고 코드 반영] · [반려].
 * 승인: 코드 반영이 켜져 있고 git 저장소면 워커에게 커밋·push 일감을 준다(committing). 아니면 approved 로만 두고 개발자가 직접 커밋한다.
 */
function slackai_fix_decide(PDO $pdo, int $now, array $cfg, string $rid, string $decision, string $message, string $by) {
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p) throw new SlackAiError('코드 수정이 없습니다');
    if (!in_array($p['status'], ['proposed', 'approved', 'rejected'], true)) throw new SlackAiError('지금 상태에서는 바꿀 수 없습니다');
    $at = slackai_dt($now);
    if ($decision === 'reject') {
        $pdo->prepare("UPDATE slackai_proposals SET status='rejected', scope=NULL, decided_by=?, decided_at=?, updated_at=? WHERE request_id=?")
            ->execute([slackai_cut($by, 190), $at, $at, $rid]);
        slackai_event($pdo, $now, $by, 'fix.rejected', $rid, null, []);
        return null;
    }
    if ($decision !== 'approve') throw new SlackAiError('모르는 결정입니다');
    if ($p['lint']) throw new SlackAiError('php 문법 오류가 있는 코드 수정은 승인할 수 없습니다');
    $bot = !empty($cfg['commit_enabled']) && $p['vcs'] === 'git';
    $msg = slackai_fix_message($message, $bot);
    if (!$bot) {
        $pdo->prepare("UPDATE slackai_proposals SET status='approved', commit_msg=COALESCE(?, commit_msg), decided_by=?, decided_at=?, updated_at=? WHERE request_id=?")
            ->execute([$msg !== '' ? $msg : null, slackai_cut($by, 190), $at, $at, $rid]);
        slackai_event($pdo, $now, $by, 'fix.approved', $rid, null, ['commit' => 'manual']);
        return null;
    }
    slackai_school_input($pdo, $rid);   // 대학·저장소가 하나로 정해져 있어야 한다
    $job = slackai_enqueue($pdo, $now, 'commit', $rid, [], $by, 7);
    $info = ['state' => 'wait', 'target' => $p['base'] === 'csms45' ? 'csms45' : 'school', 'by' => $by, 'at' => $now];
    if (!empty($cfg['practice'])) $info['practice'] = true;   // 연습: 워커에 패치·저장소를 주지 않고, 워커는 가짜 결과만 돌려준다
    $pdo->prepare("UPDATE slackai_proposals SET status='committing', commit_msg=?, commit_info=?, decided_by=?, decided_at=?, updated_at=? WHERE request_id=?")
        ->execute([$msg, json_encode($info, JSON_UNESCAPED_UNICODE), slackai_cut($by, 190), $at, $at, $rid]);
    if ($job['created']) slackai_event($pdo, $now, $by, 'fix.approved', $rid, $job['id'], ['commit' => 'bot', 'target' => $info['target']]);
    return $job;
}

/**
 * 완료 답변 초안(일감 종류 reply). 코드 적용이 끝난 뒤에 만든다 — 그래야 조치 사항과 반영 시점이 들어간다.
 *   자동: 적용·긴급 패치가 실행됐을 때(deployed). 적용 기능을 쓰지 않는 설정이면 커밋이 기록됐을 때.
 *   수동: 목록 화면 답변 칸의 [반영 내용으로 답변 만들기] (커밋만 하고 정기 병합에 맡긴 경우 등).
 * 슬랙에는 올리지 않는다. 답변 칸에 초안으로 들어가고, 개발자가 고친 뒤 [슬랙에 등록] 을 눌러야 올라간다(시험 중에는 시험 채널).
 */
function slackai_reply_request(PDO $pdo, int $now, string $rid, string $by, string $source = 'user') {
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p || $p['status'] !== 'committed') throw new SlackAiError('코드가 반영(커밋)된 뒤에 답변을 만들 수 있습니다');
    $st = $pdo->prepare("SELECT 1 FROM slackai_analysis WHERE request_id = ?");
    $st->execute([$rid]);
    if (!$st->fetchColumn()) throw new SlackAiError('접수 분석이 없는 티켓입니다. 먼저 분석을 요청하세요');
    $job = slackai_enqueue($pdo, $now, 'reply', $rid, ['source' => $source], $by, 6);
    if ($job['created']) slackai_event($pdo, $now, $by, 'reply.requested', $rid, $job['id'], ['source' => $source]);
    return $job;
}

/** 커밋·적용 일감이 끝난 뒤: 코드 적용이 완료됐으면 완료 답변 초안을 만든다 */
function slackai_reply_after(PDO $pdo, int $now, array $cfg, array $job) {
    $kind = (string)($job['kind'] ?? '');
    if ($kind !== 'deploy' && $kind !== 'commit') return;
    $rid = (string)$job['request_id'];
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p || $p['status'] !== 'committed') return;
    $done = $kind === 'deploy' ? ($p['deploy']['state'] ?? '') === 'deployed'
                               : empty($cfg['deploy_enabled']);   // 적용 버튼을 쓰지 않는 설정이면 커밋이 곧 완료다
    if (!$done) return;
    try {
        slackai_reply_request($pdo, $now, $rid, 'auto', 'auto');
    } catch (SlackAiError $e) {
        // 접수 분석이 없는 티켓 등: 답변 칸이 없으므로 만들지 않는다
    }
}

function slackai_reply_input(PDO $pdo, string $rid, ?callable $comments = null) {
    $p = slackai_fix_get($pdo, $rid);
    if (!$p || $p['status'] !== 'committed') throw new SlackAiError('반영된 코드 수정이 없습니다');
    $in = slackai_school_input($pdo, $rid, $comments);
    $ci = $p['commit_info'] ?: [];
    $d = $p['deploy'] ?: [];
    $at = fn($t) => (int)$t > 0 ? date('Y-m-d H:i', (int)$t) : '';
    $deployed = ($d['state'] ?? '') === 'deployed' && ($d['commit'] ?? '') === $p['commit_id'];
    $applied = [
        '소스 반영(커밋) 시각' => $at($ci['at'] ?? 0),
        '소스 반영한 곳' => ($ci['target'] ?? '') === 'csms45' || $p['base'] === 'csms45' ? '공통 소스(모든 대학 공통)' : '이 대학 소스',
        '운영 반영' => $deployed ? (($d['target'] ?? 'one') === 'all' ? '모든 대학 운영 서버에 긴급 패치 실행' : '이 대학 운영 서버에 적용 실행') : '',
        '운영 반영 시각' => $deployed ? $at($d['at'] ?? 0) : '',
        '운영 반영 결과' => $deployed ? (string)($d['summary'] ?? '') : '',
        '참고' => $deployed ? '' : '아직 운영 서버에는 반영하지 않았다(소스에만 반영됨)',
    ];
    return ['request' => $in['request'], 'fix' => ['summary_md' => (string)$p['summary_md'], 'diff' => mb_strcut((string)$p['diff'], 0, 12000, 'UTF-8')],
            'applied' => $applied];
}

function slackai_save_reply(PDO $pdo, int $now, array $job, array $result, array $usage) {
    $rid = (string)$job['request_id'];
    $reply = slackai_cut($result['reply']['reply_md'] ?? '', SLACKAI_REPLY_MAX);
    if ($reply === '') throw new SlackAiError('답변 초안이 없습니다');
    $pdo->prepare("UPDATE slackai_analysis SET reply_md = ? WHERE request_id = ?")->execute([$reply, $rid]);
    $pdo->prepare("UPDATE slackai_proposals SET reply_md = ?, updated_at = ? WHERE request_id = ?")->execute([$reply, slackai_dt($now), $rid]);
    slackai_event($pdo, $now, (string)($job['requested_by'] ?? 'auto'), 'reply.drafted', $rid, (int)$job['id'], ['from' => 'applied']);
    return ['kind' => 'reply', 'chars' => mb_strlen($reply, 'UTF-8')];
}

/** 워커에게 줄 입력: 커밋할 패치와 메시지, 커밋할 곳 */
function slackai_commit_input(PDO $pdo, string $rid) {
    $p = slackai_fix_get($pdo, $rid);
    if (!$p || $p['status'] !== 'committing' || (string)$p['diff'] === '') throw new SlackAiError('반영할 코드 수정이 없습니다');
    $in = slackai_school_input($pdo, $rid);
    if (!empty($p['commit_info']['practice'])) {
        // 연습: 패치도 저장소 주소도 주지 않는다. 워커가 무엇을 하려 해도 할 수 없다
        return ['practice' => true, 'request' => ['id' => $rid, 'title' => $in['request']['title']],
                'school' => ['name' => $in['school']['name'], 'vcs' => $in['school']['vcs']],
                'proposal' => ['base' => $p['base'], 'files' => array_column($p['files'], 'file'), 'message' => (string)$p['commit_msg']]];
    }
    return ['request' => ['id' => $rid, 'title' => $in['request']['title']], 'school' => $in['school'],
            'proposal' => ['diff' => (string)$p['diff'], 'base' => $p['base'], 'files' => array_column($p['files'], 'file'),
                           'revision' => (string)$p['revision'], 'message' => (string)$p['commit_msg']]];
}

function slackai_save_commit(PDO $pdo, int $now, array $job, array $result, array $usage) {
    $rid = (string)$job['request_id'];
    $r = is_array($result['commit'] ?? null) ? $result['commit'] : null;
    if (!$r) throw new SlackAiError('커밋 결과가 없습니다');
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p || $p['status'] !== 'committing') throw new SlackAiError('반영 중인 코드 수정이 없습니다');
    $commit = strtolower((string)($r['commit_id'] ?? ''));
    $ok = !empty($r['ok']) && preg_match('/^[0-9a-f]{7,40}$/', $commit);
    $info = ['state' => $ok ? 'ok' : 'failed', 'target' => in_array($r['target'] ?? '', ['csms45', 'school'], true) ? $r['target'] : ($p['commit_info']['target'] ?? ''),
             'branch' => slackai_cut($r['branch'] ?? '', 80), 'summary' => slackai_cut($r['summary'] ?? '', 1000),
             'output' => slackai_cut($r['output'] ?? '', 3000),
             // 지식방(blue-knowledge) 기록 결과: ok | failed | off
             'record' => is_array($r['record'] ?? null) && in_array($r['record']['state'] ?? '', ['ok', 'failed', 'off'], true)
                 ? ['state' => $r['record']['state'], 'summary' => slackai_cut($r['record']['summary'] ?? '', 600)] : null,
             'by' => (string)($p['commit_info']['by'] ?? ''), 'at' => $now];
    $practice = !empty($p['commit_info']['practice']);
    if ($practice !== !empty($r['practice'])) throw new SlackAiError('연습 여부가 요청과 다른 커밋 결과입니다');
    if ($practice) $info['practice'] = true;
    $pdo->prepare("UPDATE slackai_proposals SET status=?, commit_id=?, commit_info=?, deploy=NULL, updated_at=? WHERE request_id=?")
        ->execute([$ok ? 'committed' : 'proposed', $ok ? $commit : null, json_encode($info, JSON_UNESCAPED_UNICODE), slackai_dt($now), $rid]);
    if ($ok) slackai_event($pdo, $now, $info['by'] ?: 'bot', 'fix.committed', $rid, (int)$job['id'], ['commit' => $commit, 'by' => 'bot', 'target' => $info['target']]);
    return ['kind' => 'commit', 'ok' => (bool)$ok, 'commit' => $ok ? $commit : '', 'target' => $info['target']];
}

/** 커밋 일감이 실패로 끝나면 수정안을 다시 검토 대기로 돌려 사유를 보여 준다 */
function slackai_commit_job_failed(PDO $pdo, int $now, string $rid, string $error) {
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p || $p['status'] !== 'committing') return;
    $info = ['state' => 'failed', 'summary' => slackai_cut($error, 1000), 'at' => $now] + ($p['commit_info'] ?: []);
    $pdo->prepare("UPDATE slackai_proposals SET status='proposed', commit_info=?, updated_at=? WHERE request_id=?")
        ->execute([json_encode($info, JSON_UNESCAPED_UNICODE), slackai_dt($now), $rid]);
}

/** 봇이 커밋하지 않는 경우(코드 반영 꺼짐 · svn): 개발자가 직접 커밋한 뒤 커밋 아이디(git)나 리비전(svn)을 기록한다 */
function slackai_fix_commit(PDO $pdo, int $now, string $rid, string $commit, string $by) {
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p || !in_array($p['status'], ['approved', 'committed'], true)) throw new SlackAiError('수정 허용한 코드 수정만 커밋을 기록할 수 있습니다');
    $commit = trim($commit);
    $ok = $p['vcs'] === 'svn' ? preg_match('/^r?\d{1,9}$/', $commit) : preg_match('/^[0-9a-f]{7,40}$/', $commit);
    if (!$ok) throw new SlackAiError($p['vcs'] === 'svn' ? '리비전 번호를 적어 주세요(예: r1234)' : '커밋 아이디를 적어 주세요(7~40자리)');
    if ($p['vcs'] === 'svn') $commit = 'r' . ltrim($commit, 'r');
    $info = ['state' => 'ok', 'target' => $p['base'] === 'csms45' ? 'csms45' : 'school', 'manual' => true, 'by' => $by, 'at' => $now];
    $pdo->prepare("UPDATE slackai_proposals SET status='committed', commit_id=?, commit_info=?, deploy=NULL, updated_at=? WHERE request_id=?")
        ->execute([$commit, json_encode($info, JSON_UNESCAPED_UNICODE), slackai_dt($now), $rid]);
    slackai_event($pdo, $now, $by, 'fix.committed', $rid, null, ['commit' => $commit, 'by' => 'manual']);
}

// ---------------------------------------------------------------------------------------------- 긴급 배포

/**
 * 적용·긴급 패치 단계를 일감으로 등록한다. 1번째 누름 = preview(병합 가능 여부·checkWeb 까지), 2번째 누름 = deploy(병합·push·운영 배포).
 * @param string $target one(티켓의 대학 하나) | all(등록된 git 대학 전체. csms45 에 커밋된 git 수정안만)
 */
function slackai_deploy_request(PDO $pdo, int $now, array $cfg, string $rid, string $step, string $target, string $by) {
    if (empty($cfg['deploy_enabled'])) throw new SlackAiError('적용·긴급 패치가 꺼져 있습니다(slackai_deploy_enabled)');
    if (!in_array($step, ['preview', 'deploy'], true)) throw new SlackAiError('모르는 단계입니다');
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p || $p['status'] !== 'committed' || (string)$p['commit_id'] === '') {
        throw new SlackAiError('커밋이 기록된 코드 수정만 적용할 수 있습니다');
    }
    // 연습으로 만든 가짜 커밋은 연습 모드에서만, 실제 커밋은 연습 모드가 아닐 때만 적용한다
    $practice = !empty($p['commit_info']['practice']);
    if ($practice && empty($cfg['practice'])) throw new SlackAiError('연습 모드에서 만든 가짜 커밋입니다. 연습을 되돌린 뒤 진행하세요');
    if (!$practice && !empty($cfg['practice'])) throw new SlackAiError('연습 모드에서는 실제 커밋을 적용하지 않습니다(slackai_practice 를 끄고 진행하세요)');
    $d = $p['deploy'] ?: [];
    if (in_array($d['state'] ?? '', ['preview_wait', 'deploy_wait'], true)) throw new SlackAiError('진행 중인 적용이 있습니다');
    if ($step === 'deploy') {
        $target = (string)($d['target'] ?? 'one');   // 미리 본 대상 그대로만 실행한다
        if (($d['state'] ?? '') !== 'previewed' || ($d['commit'] ?? '') !== $p['commit_id']) throw new SlackAiError('미리 보기를 먼저 해야 합니다');
        if (empty($d['ok'])) throw new SlackAiError('미리 보기가 통과하지 않았습니다');
        if ($now - (int)($d['at'] ?? 0) > 3600) throw new SlackAiError('미리 보기가 1시간을 넘었습니다. 다시 미리 보기를 하세요');
    }
    if (!in_array($target, SLACKAI_DEPLOY_TARGETS, true)) throw new SlackAiError('모르는 대상입니다');
    if ($target === 'all' && ($p['vcs'] !== 'git' || $p['base'] !== 'csms45')) {
        throw new SlackAiError('모든 대학 긴급 패치는 csms45 에 커밋된 코드 수정만 할 수 있습니다(이 코드 수정은 이 대학 저장소에만 해당)');
    }
    slackai_school_input($pdo, $rid);   // 대학이 하나로 정해져 있어야 한다
    $job = slackai_enqueue($pdo, $now, 'deploy', $rid, ['step' => $step, 'target' => $target], $by, 7);
    if ($job['created']) {
        $d = ['state' => $step . '_wait', 'target' => $target, 'commit' => $p['commit_id'], 'run_id' => $step === 'deploy' ? ($d['run_id'] ?? '') : '', 'by' => $by, 'at' => $now];
        $pdo->prepare("UPDATE slackai_proposals SET deploy=?, updated_at=? WHERE request_id=?")
            ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), slackai_dt($now), $rid]);
        slackai_event($pdo, $now, $by, 'deploy.' . $step . '.requested', $rid, $job['id'], ['commit' => $p['commit_id'], 'target' => $target]);
    }
    return $job;
}

function slackai_deploy_input(PDO $pdo, string $rid, array $params) {
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p || $p['status'] !== 'committed') throw new SlackAiError('적용할 코드 수정이 없습니다');
    $in = slackai_school_input($pdo, $rid);
    $files = array_column($p['files'], 'file');
    $target = ($p['deploy']['target'] ?? 'one') === 'all' && $p['base'] === 'csms45' && $p['vcs'] === 'git' ? 'all' : 'one';
    if (!empty($p['commit_info']['practice'])) {
        return ['practice' => true, 'request' => ['id' => $rid, 'title' => $in['request']['title']], 'step' => (string)($params['step'] ?? 'preview'),
                'target' => $target, 'school' => ['name' => $in['school']['name'], 'vcs' => $in['school']['vcs']], 'files' => $files];
    }
    return ['request' => ['id' => $rid, 'title' => $in['request']['title']], 'step' => (string)($params['step'] ?? 'preview'), 'target' => $target,
            'school' => ['id' => $in['school']['id'], 'name' => $in['school']['name'], 'vcs' => $in['school']['vcs'], 'ver' => $in['school']['ver']],
            'commit' => (string)$p['commit_id'], 'files' => $files, 'run_id' => (string)($p['deploy']['run_id'] ?? '')];
}

function slackai_save_deploy(PDO $pdo, int $now, array $job, array $result, array $usage) {
    $rid = (string)$job['request_id'];
    $r = is_array($result['deploy'] ?? null) ? $result['deploy'] : null;
    if (!$r) throw new SlackAiError('배포 결과가 없습니다');
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p) throw new SlackAiError('코드 수정이 없습니다');
    $step = (string)(json_decode((string)$job['params'], true)['step'] ?? 'preview');
    if (!empty($p['commit_info']['practice']) !== !empty($r['practice'])) throw new SlackAiError('연습 여부가 요청과 다른 적용 결과입니다');
    $ok = !empty($r['ok']);
    $d = ['state' => $step === 'preview' ? 'previewed' : ($ok ? 'deployed' : 'failed'), 'ok' => $ok, 'commit' => (string)$p['commit_id'],
          'target' => ($p['deploy']['target'] ?? 'one') === 'all' ? 'all' : 'one',
          'run_id' => preg_match('/^[A-Za-z0-9_.-]{1,80}$/', (string)($r['run_id'] ?? '')) ? $r['run_id'] : '',
          'summary' => slackai_cut($r['summary'] ?? '', 1500), 'output' => slackai_cut($r['output'] ?? '', 6000),
          'by' => (string)($p['deploy']['by'] ?? ''), 'at' => $now];
    $pdo->prepare("UPDATE slackai_proposals SET deploy=?, updated_at=? WHERE request_id=?")
        ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), slackai_dt($now), $rid]);
    return ['kind' => 'deploy', 'step' => $step, 'target' => $d['target'], 'ok' => $ok, 'state' => $d['state']];
}

function slackai_deploy_job_failed(PDO $pdo, int $now, string $rid, string $error) {
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p || !in_array($p['deploy']['state'] ?? '', ['preview_wait', 'deploy_wait'], true)) return;
    $d = ['state' => 'failed', 'ok' => false, 'summary' => slackai_cut($error, 1500), 'at' => $now] + $p['deploy'];
    $pdo->prepare("UPDATE slackai_proposals SET deploy=?, updated_at=? WHERE request_id=?")
        ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), slackai_dt($now), $rid]);
}

/** 연습 되돌리기: 연습으로 진행한 승인·가짜 커밋·가짜 적용을 지우고 수정안을 다시 검토 대기로 돌린다 */
function slackai_practice_reset(PDO $pdo, int $now, array $cfg, string $rid, string $by) {
    if (empty($cfg['practice'])) throw new SlackAiError('연습 모드가 아닙니다');
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p) throw new SlackAiError('코드 수정이 없습니다');
    if (empty($p['commit_info']['practice']) && $p['status'] !== 'approved') throw new SlackAiError('연습으로 진행한 코드 수정이 아닙니다');
    $st = $pdo->prepare("SELECT COUNT(*) FROM slackai_jobs WHERE request_id = ? AND kind IN ('commit', 'deploy', 'reply') AND status IN ('queued', 'running')");
    $st->execute([$rid]);
    if ((int)$st->fetchColumn() > 0) throw new SlackAiError('진행 중인 일감이 끝난 뒤에 되돌리세요');
    $pdo->prepare("UPDATE slackai_proposals SET status='proposed', commit_id=NULL, commit_info=NULL, deploy=NULL, reply_md=NULL, decided_by=NULL, decided_at=NULL, updated_at=? WHERE request_id=?")
        ->execute([slackai_dt($now), $rid]);
    slackai_event($pdo, $now, $by, 'practice.reset', $rid, null, []);
}
