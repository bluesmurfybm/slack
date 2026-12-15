<?php
/**
 * 목록 화면(slackai/index.php)의 티켓 목록. 전체·미지정·진행 중·완료는 티켓의 담당자·진행상태 기준이고(업무 화면의 티켓 전부),
 * AI 확인 필요는 AI 가 다룬 티켓 중 사람 확인을 기다리거나 워커가 실행 중인 것이다. 진행상태가 완료·처리불가로 바뀐 티켓은 빠진다.
 *
 * 단계(stage) — 사람이 지금 무엇을 해야 하는지로 나눈다:
 *   review   수정안 검토      수정안(diff)이 검토 대기
 *   apply    적용 대기        코드가 반영(커밋)됐고 아직 대학에 적용하지 않았다
 *   reply    답변 등록        답변 초안이 있고 아직 슬랙에 올리지 않았다
 *   working  진행 중          워커가 분석·커밋·적용을 하고 있다
 *   done     완료             답변을 등록했다
 *   idle     할 일 없음       분석만 있고 답변 초안이 없거나 반려한 분석
 *   new      미분석           AI 가 아직 다루지 않은 티켓(전체 목록에만 나온다). 열어서 [분석 요청] 을 누를 수 있다
 */
require_once __DIR__ . '/jobs.php';

const SLACKAI_INBOX_TODO = ['review', 'apply', 'reply'];
const SLACKAI_INBOX_MAX  = 300;

function slackai_inbox_stage(array $r, array $cfg) {
    $deploy = json_decode((string)($r['deploy'] ?? ''), true) ?: [];
    $dstate = (string)($deploy['state'] ?? '');
    $ship = (string)((json_decode((string)($r['ship'] ?? ''), true) ?: [])['state'] ?? '');   // 처리 지침 실행의 커밋·운영 배포(lib/ship.php)
    if ($ship === 'deployed') $dstate = 'deployed';
    if ((int)$r['busy'] > 0 || $ship === 'wait' || $r['fix_status'] === 'committing' || in_array($dstate, ['preview_wait', 'deploy_wait'], true)) return 'working';
    // 문법 오류가 있는 수정안은 화면에 보이지 않으므로 검토할 일도 아니다(slackai_fix_visible)
    if (!empty($cfg['fix_enabled']) && $r['fix_status'] === 'proposed' && in_array((string)($r['fix_lint'] ?? ''), ['', '[]', 'null'], true)) return 'review';
    if ($r['posted_at'] !== null && !((string)($r['drafted_at'] ?? '') > (string)$r['posted_at'])) return 'done';   // 등록 뒤에 새 초안이 생겼으면 다시 할 일
    if ($r['fix_status'] === 'committed' && in_array($ship, ['deploy_failed', 'mismatch'], true)) return 'apply';   // 커밋은 됐는데 운영에 올라가지 않았다
    if (!empty($cfg['deploy_enabled']) && $r['fix_status'] === 'committed' && $dstate !== 'deployed') return 'apply';
    if ((int)$r['has_reply'] === 1 && $r['rejected_at'] === null) return 'reply';
    return 'idle';
}

const SLACKAI_INBOX_DONE_STATUS = ['완료', '처리불가'];     // 끝난 티켓의 진행상태
const SLACKAI_INBOX_INIT_STATUS = ['등록', '시작 전'];   // 보드별 처음 상태(블루소프트 / 와이오즈)
const SLACKAI_INBOX_FIELDS = ['status', 'priority', 'team', 'kind'];   // 여러 개 고르는 필터(업무 화면의 필터와 같은 칸)

/** 화면이 보낸 필터를 다듬는다: {board, status[], priority[], team[], kind[], asg[], arch} */
function slackai_inbox_filters($raw) {
    $raw = is_array($raw) ? $raw : [];
    $list = function ($v) {
        $out = [];
        foreach (is_array($v) ? $v : [] as $x) {
            if (is_string($x) && $x !== '' && mb_strlen($x, 'UTF-8') <= 60) $out[$x] = true;
        }
        return array_slice(array_keys($out), 0, 30);
    };
    $f = ['board' => is_string($raw['board'] ?? null) ? mb_substr($raw['board'], 0, 40, 'UTF-8') : '', 'asg' => $list($raw['asg'] ?? []), 'arch' => !empty($raw['arch'])];
    foreach (SLACKAI_INBOX_FIELDS as $k) $f[$k] = $list($raw[$k] ?? []);
    return $f;
}

/** @return array{0: string, 1: array} requests r (+ slackai_analysis a) 에 거는 조건과 인자 */
function slackai_inbox_where(array $f, string $q, array $skip = []) {
    $where = [];
    $args = [];
    if (empty($f['arch'])) $where[] = "r.archived = 0";
    if (($f['board'] ?? '') !== '') { $where[] = "r.board = ?"; $args[] = $f['board']; }
    foreach (SLACKAI_INBOX_FIELDS as $k) {
        if (empty($f[$k]) || in_array($k, $skip, true)) continue;
        $where[] = "r.`{$k}` IN (" . implode(',', array_fill(0, count($f[$k]), '?')) . ")";
        array_push($args, ...$f[$k]);
    }
    if (!empty($f['asg']) && !in_array('asg', $skip, true)) {
        $or = [];
        foreach ($f['asg'] as $name) {
            if ($name === '—') { $or[] = "(r.asg = '—' OR r.asg = '')"; continue; }   // 미지정
            $or[] = "r.asg LIKE ?";
            $args[] = '%' . addcslashes($name, '%_\\') . '%';
        }
        $where[] = '(' . implode(' OR ', $or) . ')';
    }
    // 미지정 탭: 담당자가 없고 아직 처리 전(업무 화면의 미지정 패널과 같은 기준)인 티켓
    $unasg = "((r.asg = '—' OR r.asg = '') AND r.status IN ('" . implode("','", SLACKAI_INBOX_INIT_STATUS) . "'))";
    $done = "r.status IN ('" . implode("','", SLACKAI_INBOX_DONE_STATUS) . "')";
    $tab = (string)($f['tab'] ?? '');
    if ($tab === 'unasg') $where[] = $unasg;
    elseif ($tab === 'done') $where[] = $done;
    elseif ($tab === 'todo') $where[] = "NOT {$done}";                     // 끝난 티켓은 AI 쪽에 할 일이 남아 있어도 처리중이 아니다
    elseif ($tab === 'open') $where[] = "NOT {$done} AND NOT {$unasg}";   // 담당자가 있거나 처리가 시작된, 아직 안 끝난 티켓
    if ($q !== '') {
        $where[] = "(r.title LIKE ? OR r.id = ? OR a.customer LIKE ? OR r.req LIKE ? OR r.asg LIKE ?)";
        $like = '%' . addcslashes($q, '%_\\') . '%';
        array_push($args, $like, $q, $like, $like, $like);
    }
    return [$where ? implode(' AND ', $where) : '1 = 1', $args];
}

/** 필터에 고를 수 있는 값(많이 쓰인 것부터). 보드·보관 선택에 따라 달라지고, 그 칸 자신의 선택에는 영향받지 않는다 */
function slackai_inbox_facets(PDO $pdo, array $f) {
    $out = ['board' => $pdo->query("SELECT board FROM requests WHERE board IS NOT NULL AND board <> '' GROUP BY board ORDER BY COUNT(*) DESC")->fetchAll(PDO::FETCH_COLUMN)];
    $base = ['board' => $f['board'] ?? '', 'arch' => !empty($f['arch'])];
    [$where, $args] = slackai_inbox_where($base, '');
    foreach (SLACKAI_INBOX_FIELDS as $k) {
        $st = $pdo->prepare("SELECT r.`{$k}` FROM requests r WHERE {$where} AND r.`{$k}` IS NOT NULL AND r.`{$k}` NOT IN ('', '—') GROUP BY r.`{$k}` ORDER BY COUNT(*) DESC LIMIT 40");
        $st->execute($args);
        $out[$k] = $st->fetchAll(PDO::FETCH_COLUMN);
    }
    $st = $pdo->prepare("SELECT r.asg, COUNT(*) n FROM requests r WHERE {$where} GROUP BY r.asg");
    $st->execute($args);
    $names = [];
    foreach ($st as $r) {
        foreach (preg_split('/\s*[,\/]\s*/u', (string)$r['asg']) as $name) {
            if ($name !== '' && $name !== '—') $names[$name] = ($names[$name] ?? 0) + (int)$r['n'];
        }
    }
    arsort($names);
    $out['asg'] = array_merge(['—'], array_slice(array_map('strval', array_keys($names)), 0, 60));
    return $out;
}

/** 목록 한 벌을 읽는다. $aiOnly 면 AI 가 다룬 티켓만 */
function slackai_inbox_rows(PDO $pdo, bool $aiOnly, string $q, array $f = ['arch' => true]) {
    [$where, $args] = slackai_inbox_where($f, $q);
    if ($aiOnly) $where = "(a.request_id IS NOT NULL OR p.request_id IS NOT NULL OR EXISTS (SELECT 1 FROM slackai_jobs j0 WHERE j0.request_id = r.id)) AND {$where}";
    $st = $pdo->prepare("
        SELECT r.id, r.title, r.board, r.status, r.req, r.asg, r.created, r.archived, r.priority,
               a.customer, a.problem_type, a.urgency, a.needs_dev, a.can_answer, a.rejected_at,
               (a.request_id IS NOT NULL) AS has_a,
               (a.reply_md IS NOT NULL AND a.reply_md <> '') AS has_reply,
               p.status AS fix_status, p.lint AS fix_lint, p.deploy, p.ship,
               (SELECT COUNT(*) FROM slackai_jobs j WHERE j.request_id = r.id) AS jobs,
               (SELECT COUNT(*) FROM slackai_jobs j WHERE j.request_id = r.id AND j.status IN ('queued', 'running')) AS busy,
               (SELECT MAX(e.created_at) FROM slackai_events e WHERE e.request_id = r.id AND e.type = 'reply.posted') AS posted_at,
               (SELECT MAX(e.created_at) FROM slackai_events e WHERE e.request_id = r.id AND e.type = 'reply.drafted') AS drafted_at
        FROM requests r
        LEFT JOIN slackai_analysis a ON a.request_id = r.id
        LEFT JOIN slackai_proposals p ON p.request_id = r.id
        WHERE {$where}
        ORDER BY r.created DESC, r.id DESC
        LIMIT " . SLACKAI_INBOX_MAX);
    $st->execute($args);
    return $st->fetchAll();
}

/**
 * @param array|null $f slackai_inbox_filters() 로 다듬은 필터(보드·진행상태·우선순위·담당팀·종류·담당자·보관 포함)
 * @param string $filter todo(AI 가 다룬 티켓 중 할 일·처리 중, 끝난 티켓 제외) | unasg(담당자 없는 처리 전) | open(진행 중) | done(완료·처리불가) | all (업무 화면의 티켓 전부, 최근 것부터)
 * @return array{items: array, counts: array, more: bool} more: 전체 목록이 한도(SLACKAI_INBOX_MAX)에서 잘렸다
 */
function slackai_inbox(PDO $pdo, array $cfg, string $filter = 'todo', string $q = '', ?array $f = null) {
    $q = trim($q);
    $f = $f ?? ['arch' => true];   // 필터를 주지 않으면 보관된 것까지 전부
    $item = function (array $r, string $stage) {
        return ['id' => $r['id'], 'title' => $r['title'], 'board' => (string)$r['board'], 'status' => $r['status'], 'req' => $r['req'], 'asg' => $r['asg'],
                'created' => (int)$r['created'], 'archived' => (int)$r['archived'], 'priority' => (string)$r['priority'], 'customer' => (string)$r['customer'],
                'problem_type' => (string)$r['problem_type'], 'urgency' => (string)$r['urgency'],
                'needs_dev' => $r['needs_dev'] === null ? null : (int)$r['needs_dev'], 'stage' => $stage, 'fix_status' => $r['fix_status'],
                'posted_at' => $r['posted_at']];
    };
    // 할 일: AI 가 다룬 티켓 중 사람이 봐야 하는 것(수정안 검토·적용·답변)과 워커가 처리 중인 것. 진행상태가 완료·처리불가인 티켓은 뺀다
    $counts = ['todo' => 0, 'unasg' => 0, 'open' => 0, 'done' => 0, 'all' => 0];
    $items = [];
    foreach (slackai_inbox_rows($pdo, true, $q, ['tab' => 'todo'] + $f) as $r) {
        $stage = slackai_inbox_stage($r, $cfg);
        if (!in_array($stage, SLACKAI_INBOX_TODO, true) && $stage !== 'working') continue;
        $counts['todo']++;
        if ($filter === 'todo') $items[] = $item($r, $stage);
    }
    // 미지정·진행 중·완료·전체: 티켓의 담당자·진행상태 기준(업무 화면의 티켓 전부). 미지정은 담당자·진행상태 필터와 상관없다
    $more = false;
    foreach (['unasg', 'open', 'done', 'all'] as $tab) {
        $ft = $tab === 'all' ? $f : ['tab' => $tab] + $f;
        if ($tab === 'unasg') $ft = ['asg' => [], 'status' => []] + $ft;
        [$where, $args] = slackai_inbox_where($ft, $q);
        $st = $pdo->prepare("SELECT COUNT(*) FROM requests r LEFT JOIN slackai_analysis a ON a.request_id = r.id WHERE {$where}");
        $st->execute($args);
        $counts[$tab] = (int)$st->fetchColumn();
        if ($filter !== $tab) continue;
        foreach (slackai_inbox_rows($pdo, false, $q, $ft) as $r) {
            $new = (int)$r['has_a'] === 0 && (int)$r['jobs'] === 0 && $r['fix_status'] === null;   // 수정안은 일감 없이도 올라온다
            $items[] = $item($r, $new ? 'new' : slackai_inbox_stage($r, $cfg));
        }
        $more = $counts[$tab] > count($items);
    }
    return ['items' => $items, 'counts' => $counts, 'more' => $more, 'facets' => slackai_inbox_facets($pdo, $f)];
}
