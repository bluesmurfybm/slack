<?php
/**
 * 코드 수정(패치) 한 건과 완료 답변.
 *
 * 코드 수정: ai-coach 처리 기록의 패치를 이 대학 소스에 맞춰 옮긴 것(lib/port.php)이 여기로 올라온다(slackai_save_fix). 티켓당 1행(slackai_proposals).
 *   화면에는 개발자 PC 까지 가지 않고 고칠 수 있다고 판단된 것만 보인다(slackai_fix_visible).
 *   proposed(확인 대기) → 처리 지침 실행(lib/ship.php)이 커밋·운영 배포 → committing → committed.   [반려] → rejected
 *
 * 답변: 코드가 반영(커밋)된 뒤 화면의 [반영 내용으로 답변 만들기] 로 완료 답변 초안을 만든다(아래 slackai_reply_*).
 *
 * 설정(config.php): slackai_fix_enabled, slackai_commit_enabled, slackai_deploy_enabled (모두 기본 false).
 */
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/school.php';

const SLACKAI_FIX_TAGS     = ['improve', 'bugfix', 'security'];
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
    foreach (['files', 'lint'] as $k) $p[$k] = json_decode((string)($p[$k] ?? ''), true) ?: [];
    unset($p['deploy'], $p['commit_info'], $p['scope']);   // 옛 반영 흐름의 칸: 더 쓰지 않는다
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
 * 패치 옮기기(lib/port.php)가 부른다.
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

/** [반려]: 확인 대기인 코드 수정을 쓰지 않기로 한다 */
function slackai_fix_reject(PDO $pdo, int $now, string $rid, string $by): void {
    $p = slackai_fix_get($pdo, $rid, false);
    if (!$p) throw new SlackAiError('코드 수정이 없습니다');
    if (!in_array($p['status'], ['proposed', 'approved', 'rejected'], true)) throw new SlackAiError('지금 상태에서는 바꿀 수 없습니다');
    $at = slackai_dt($now);
    $pdo->prepare("UPDATE slackai_proposals SET status='rejected', scope=NULL, decided_by=?, decided_at=?, updated_at=? WHERE request_id=?")
        ->execute([slackai_cut($by, 190), $at, $at, $rid]);
    slackai_event($pdo, $now, $by, 'fix.rejected', $rid, null, []);
}

/**
 * 완료 답변 초안(일감 종류 reply). 코드가 반영(커밋)된 뒤 목록 화면 답변 칸의 [반영 내용으로 답변 만들기] 로 만든다 — 그래야 조치 사항과 반영 시점이 들어간다.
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

function slackai_reply_input(PDO $pdo, string $rid, ?callable $comments = null) {
    $p = slackai_fix_get($pdo, $rid);
    if (!$p || $p['status'] !== 'committed') throw new SlackAiError('반영된 코드 수정이 없습니다');
    $in = slackai_school_input($pdo, $rid, $comments);
    $ship = json_decode((string)($p['ship'] ?? ''), true) ?: [];   // 처리 지침 실행의 커밋·운영 배포 결과(lib/ship.php)
    $deployed = ($ship['state'] ?? '') === 'deployed';
    $applied = [
        '소스 반영(커밋) 시각' => (string)($p['decided_at'] ?? '') !== '' ? substr((string)$p['decided_at'], 0, 16) : '',
        '소스 반영한 곳' => $p['base'] === 'csms45' ? '공통 소스(모든 대학 공통)' : '이 대학 소스',
        '운영 반영' => $deployed ? '이 대학 운영 서버에 반영' : '',
        '운영 반영 시각' => $deployed && (int)($ship['at'] ?? 0) > 0 ? date('Y-m-d H:i', (int)$ship['at']) : '',
        '운영 반영 결과' => $deployed ? (string)(($ship['deploy'] ?? [])['summary'] ?? '') : '',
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
