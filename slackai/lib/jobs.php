<?php
/**
 * 티켓 AI 일감 큐. 워커(사내망 PC)가 poll → claim → report 로 가져가 처리한다.
 * 모든 함수가 PDO 와 현재 시각(unixtime)을 인자로 받는다 — 테스트에서 시각을 바꿔 끼운다.
 */
require_once __DIR__ . '/similar.php';

const SLACKAI_LEASE_SEC      = 900;   // 워커가 이 시간 동안 소식이 없으면 멈춘 것으로 본다
const SLACKAI_RETRY_WAIT_SEC = 60;
const SLACKAI_BASELINE_ID    = '__baseline__';
// 접수 분석 · 운영 조치 · 패치 옮기기 · 커밋·운영 배포 · 완료 답변 · 지침 문서대로 실행
require_once __DIR__ . '/ticket.php';

const SLACKAI_KINDS          = ['triage', 'action', 'port', 'ship', 'reply', 'docrun'];
const SLACKAI_PROBLEM_TYPES  = ['bug', 'feature', 'question', 'data', 'ops', 'other'];
const SLACKAI_URGENCIES      = ['low', 'normal', 'high', 'critical'];

class SlackAiError extends RuntimeException {
    private int $status;
    public function __construct(string $message, int $status = 400) {
        parent::__construct($message);
        $this->status = $status;
    }
    public function status(): int { return $this->status; }
}

function slackai_dt(int $now) {
    return date('Y-m-d H:i:s', $now);
}

function slackai_cut($s, int $n) {
    $s = trim((string)$s);
    return mb_strlen($s, 'UTF-8') <= $n ? $s : mb_substr($s, 0, $n - 1, 'UTF-8') . '…';
}

function slackai_event(PDO $pdo, int $now, string $actor, string $type, ?string $rid = null, ?int $jobId = null, array $detail = []) {
    $pdo->prepare("INSERT INTO slackai_events (request_id, job_id, actor, type, detail, created_at) VALUES (?,?,?,?,?,?)")
        ->execute([$rid, $jobId, slackai_cut($actor, 190), $type,
                   $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null, slackai_dt($now)]);
}

/**
 * 일감 등록. 같은 티켓에 열려 있는(queued/running) 같은 종류의 일감이 있으면 새로 만들지 않고 그 id 를 준다.
 * @return array{id:int, created:bool}
 */
function slackai_enqueue(PDO $pdo, int $now, string $kind, string $rid, array $params, string $by, int $priority = 0, int $runAfter = 0) {
    if (!in_array($kind, SLACKAI_KINDS, true)) throw new SlackAiError('모르는 일감 종류입니다');
    $key = $kind . ':' . $rid;
    try {
        $pdo->prepare("INSERT INTO slackai_jobs (kind, request_id, dedupe_key, open_key, params, status, priority, run_after, requested_by, created_at)
                       VALUES (?,?,?,1,?, 'queued', ?,?,?,?)")
            ->execute([$kind, $rid, $key, $params ? json_encode($params, JSON_UNESCAPED_UNICODE) : null,
                       $priority, $runAfter > $now ? slackai_dt($runAfter) : null, slackai_cut($by, 190), slackai_dt($now)]);
        return ['id' => (int)$pdo->lastInsertId(), 'created' => true];
    } catch (PDOException $e) {
        if ($e->getCode() !== '23000') throw $e;
        $st = $pdo->prepare("SELECT id FROM slackai_jobs WHERE dedupe_key = ? AND open_key = 1");
        $st->execute([$key]);
        return ['id' => (int)$st->fetchColumn(), 'created' => false];
    }
}

/**
 * 새 티켓 찾기. requests 는 읽기만 한다.
 *  - 처음 한 번은 지금 있는 티켓을 모두 '이미 본 것'으로 적는다(켜자마자 과거 티켓이 한꺼번에 분석되지 않게).
 *  - 그 뒤로는 slackai_boards 에 든 리스트의 티켓 중 slackai_seen 에 없는 것이 새 티켓이다.
 *  - 제목이 비었거나 보관됐거나 new_days 보다 오래된 것은 분석하지 않고 본 것으로만 적는다.
 *  - 새 티켓은 전체 분석이 아니라 ai-coach 처리 기록과의 대조 일감으로 올린다(lib/match.php: 가벼운 모델로 주제 선별 → 맞을 때만 대조).
 *    처리 기록도 켜져 있는 처리 지침도 없으면 'nomatch' 로 적고 일감을 만들지 않는다(모델을 부르지 않는다). 화면에서 [분석 요청] 을 누르면 전체 분석을 한다.
 * @return int 새로 등록한 일감 수
 */
function slackai_scan_new(PDO $pdo, array $cfg, int $now) {
    $at = slackai_dt($now);
    $st = $pdo->prepare("SELECT 1 FROM slackai_seen WHERE request_id = ?");
    $st->execute([SLACKAI_BASELINE_ID]);
    if (!$st->fetchColumn()) {
        $pdo->prepare("INSERT IGNORE INTO slackai_seen (request_id, reason, created_at) SELECT id, 'baseline', ? FROM requests")->execute([$at]);
        $pdo->prepare("INSERT IGNORE INTO slackai_seen (request_id, reason, created_at) VALUES (?, 'baseline', ?)")->execute([SLACKAI_BASELINE_ID, $at]);
        return 0;
    }
    if (!$cfg['boards']) return 0;

    $in = implode(',', array_fill(0, count($cfg['boards']), '?'));
    require_once __DIR__ . '/match.php';
    // 대조할 것: 처리 기록의 주제, 또는 켜져 있는 처리 지침("어떤 문의에 쓰는지" 로 직접 맞춘다)
    $hasRecords = (bool)slackai_match_topics($pdo) || (bool)slackai_playbooks($pdo, true);
    $st = $pdo->prepare("SELECT r.id, r.title, r.archived, r.created FROM requests r
                         LEFT JOIN slackai_seen s ON s.request_id = r.id
                         WHERE s.request_id IS NULL AND r.list_id IN ($in) ORDER BY r.created LIMIT 200");
    $st->execute($cfg['boards']);
    $oldest = $now - $cfg['new_days'] * 86400;
    $mark = $pdo->prepare("INSERT IGNORE INTO slackai_seen (request_id, reason, created_at) VALUES (?,?,?)");
    $queued = 0;
    foreach ($st->fetchAll() as $r) {
        $ok = trim((string)$r['title']) !== '' && !(int)$r['archived'] && (int)$r['created'] >= $oldest;
        $hit = $ok && $hasRecords;
        $mark->execute([$r['id'], !$ok ? 'skipped' : ($hit ? 'queued' : 'nomatch'), $at]);
        if ($hit && $mark->rowCount() && slackai_enqueue($pdo, $now, 'triage', $r['id'], ['source' => 'scan', 'mode' => 'match'], 'scan')['created']) {
            $queued++;
        }
    }
    return $queued;
}

/** 소식이 끊긴 일감 정리: 재시도가 남았으면 다시 대기로, 아니면 실패로 */
function slackai_stale_sweep(PDO $pdo, int $now) {
    $st = $pdo->prepare("SELECT id, attempts, max_attempts, request_id FROM slackai_jobs WHERE status = 'running' AND lease_until < ?");
    $st->execute([slackai_dt($now)]);
    foreach ($st->fetchAll() as $j) {
        if ((int)$j['attempts'] < (int)$j['max_attempts']) {
            $pdo->prepare("UPDATE slackai_jobs SET status='queued', worker=NULL, lease_until=NULL, run_after=?, error='워커 응답 없음(다시 시도)' WHERE id=? AND status='running'")
                ->execute([slackai_dt($now + SLACKAI_RETRY_WAIT_SEC), $j['id']]);
        } else {
            $pdo->prepare("UPDATE slackai_jobs SET status='failed', open_key=NULL, lease_until=NULL, finished_at=?, error='워커 응답 없음' WHERE id=? AND status='running'")
                ->execute([slackai_dt($now), $j['id']]);
            slackai_event($pdo, $now, 'sweep', 'job.failed', $j['request_id'], (int)$j['id'], ['error' => '워커 응답 없음']);
            slackai_action_job_failed($pdo, $now, (string)$j['request_id'], '워커 응답 없음');
        }
    }
}

/** 오늘(서버 시각 기준 자정부터) 끝난 일감의 비용 합 */
function slackai_daily_cost(PDO $pdo, int $now) {
    $st = $pdo->prepare("SELECT COALESCE(SUM(cost_usd), 0) FROM slackai_jobs WHERE finished_at >= ?");
    $st->execute([date('Y-m-d 00:00:00', $now)]);
    return (float)$st->fetchColumn();
}

function slackai_over_budget(PDO $pdo, array $cfg, int $now) {
    return $cfg['daily_usd'] > 0 && slackai_daily_cost($pdo, $now) >= $cfg['daily_usd'];
}

/**
 * 대기 일감 하나를 워커에게 준다. 없거나 비용 상한을 넘었으면 null.
 * @return array|null slackai_jobs 행
 */
/** @param string[] $kinds 비어 있지 않으면 그 종류의 일감만 잡는다(질문처럼 빨리 끝나는 일감 전용 워커) */
function slackai_claim(PDO $pdo, array $cfg, int $now, string $worker, array $kinds = []) {
    if (slackai_over_budget($pdo, $cfg, $now)) return null;
    $pdo->beginTransaction();
    try {
        $kinds = array_values(array_intersect(SLACKAI_KINDS, $kinds));
        $only = $kinds ? " AND kind IN ('" . implode("','", $kinds) . "')" : '';
        $st = $pdo->prepare("SELECT * FROM slackai_jobs WHERE status = 'queued' AND (run_after IS NULL OR run_after <= ?){$only}
                             ORDER BY priority DESC, id LIMIT 1 FOR UPDATE");
        $st->execute([slackai_dt($now)]);
        $job = $st->fetch();
        if (!$job) { $pdo->commit(); return null; }
        $pdo->prepare("UPDATE slackai_jobs SET status='running', attempts=attempts+1, worker=?, progress=NULL, error=NULL,
                       lease_until=?, started_at=?, run_after=NULL WHERE id=?")
            ->execute([slackai_cut($worker, 60), slackai_dt($now + SLACKAI_LEASE_SEC), slackai_dt($now), $job['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $job['status'] = 'running';
    $job['attempts'] = (int)$job['attempts'] + 1;
    $job['worker'] = $worker;
    return $job;
}

/** 실행 중인 내 일감인지 확인하고 행을 준다 */
function slackai_running_job(PDO $pdo, int $jobId, string $worker) {
    $st = $pdo->prepare("SELECT * FROM slackai_jobs WHERE id = ?");
    $st->execute([$jobId]);
    $job = $st->fetch();
    if (!$job) throw new SlackAiError('없는 일감입니다', 404);
    if ($job['status'] !== 'running' || $job['worker'] !== slackai_cut($worker, 60)) {
        throw new SlackAiError('이 워커가 실행 중인 일감이 아닙니다(시간이 지나 다른 워커로 넘어갔을 수 있습니다)', 409);
    }
    return $job;
}

/**
 * 워커 보고.
 *   {job_id, worker, event:'progress', progress}
 *   {job_id, worker, event:'done', result:{analysis:{…, cause_md, action_md, reply_md, can_answer}, similar:[…]}, usage:{model,tokens_in,tokens_out,cost_usd}}
 *   {job_id, worker, event:'failed', error, retryable, usage}
 */
function slackai_report(PDO $pdo, int $now, array $body) {
    $jobId = (int)($body['job_id'] ?? 0);
    $worker = (string)($body['worker'] ?? '');
    $event = (string)($body['event'] ?? '');
    $job = slackai_running_job($pdo, $jobId, $worker);
    $actor = 'worker:' . slackai_cut($worker, 60);

    if ($event === 'progress') {
        $pdo->prepare("UPDATE slackai_jobs SET progress=?, lease_until=? WHERE id=?")
            ->execute([slackai_cut($body['progress'] ?? '', 200), slackai_dt($now + SLACKAI_LEASE_SEC), $jobId]);
        return ['ok' => true];
    }

    $u = is_array($body['usage'] ?? null) ? $body['usage'] : [];
    $usage = [slackai_cut($u['model'] ?? '', 60) ?: null, max(0, (int)($u['tokens_in'] ?? 0)), max(0, (int)($u['tokens_out'] ?? 0)),
              round(max(0.0, (float)($u['cost_usd'] ?? 0)), 4)];

    if ($event === 'failed') {
        $error = slackai_cut($body['error'] ?? '알 수 없는 오류', 2000);
        $retry = !empty($body['retryable']) && (int)$job['attempts'] < (int)$job['max_attempts'];
        if ($retry) {
            // 실패한 시도의 비용도 같은 행에 더해 둔다. 하루 상한에는 일감이 끝났을 때 합쳐서 들어간다
            $pdo->prepare("UPDATE slackai_jobs SET status='queued', worker=NULL, lease_until=NULL, run_after=?, error=?,
                           model=?, tokens_in=COALESCE(tokens_in,0)+?, tokens_out=COALESCE(tokens_out,0)+?, cost_usd=COALESCE(cost_usd,0)+? WHERE id=?")
                ->execute([slackai_dt($now + SLACKAI_RETRY_WAIT_SEC), $error, $usage[0], $usage[1], $usage[2], $usage[3], $jobId]);
        } else {
            $pdo->prepare("UPDATE slackai_jobs SET status='failed', open_key=NULL, lease_until=NULL, finished_at=?, error=?,
                           model=?, tokens_in=COALESCE(tokens_in,0)+?, tokens_out=COALESCE(tokens_out,0)+?, cost_usd=COALESCE(cost_usd,0)+? WHERE id=?")
                ->execute([slackai_dt($now), $error, $usage[0], $usage[1], $usage[2], $usage[3], $jobId]);
            slackai_event($pdo, $now, $actor, 'job.failed', $job['request_id'], $jobId, ['error' => slackai_cut($error, 300)]);
            if ($job['kind'] === 'action') slackai_action_job_failed($pdo, $now, (string)$job['request_id'], $error);
            if ($job['kind'] === 'ship') slackai_ship_job_failed($pdo, $now, (string)$job['request_id'], $error);
        }
        return ['ok' => true, 'retry' => $retry];
    }

    if ($event !== 'done') throw new SlackAiError('모르는 보고입니다');

    $result = is_array($body['result'] ?? null) ? $body['result'] : [];
    $pdo->beginTransaction();
    try {
        $summary = [];
        if ($job['kind'] === 'triage' && !empty($result['skip'])) {
            // 처리 기록과 대조했지만 맞는 주제가 없었다: 분석을 저장하지 않고 끝낸다
            $summary = ['skipped' => 1, 'match_route' => 'none', 'reason' => slackai_cut($result['reason'] ?? '', 300)];
        } elseif ($job['kind'] === 'triage') {
            $summary = slackai_save_triage($pdo, $now, $job, $result, $usage);
        } elseif ($job['kind'] === 'action') {
            $summary = slackai_save_action($pdo, $now, $job, $result, $usage);
        } elseif ($job['kind'] === 'port') {
            $summary = slackai_save_port($pdo, $now, $job, $result, $usage);
        } elseif ($job['kind'] === 'ship') {
            $summary = slackai_save_ship($pdo, $now, $job, $result, $usage);
        } elseif ($job['kind'] === 'reply') {
            $summary = slackai_save_reply($pdo, $now, $job, $result, $usage);
        } elseif ($job['kind'] === 'docrun') {
            $summary = slackai_save_docrun($pdo, $now, $job, $result, $usage);
        }
        $pdo->prepare("UPDATE slackai_jobs SET status='done', open_key=NULL, lease_until=NULL, finished_at=?, progress=NULL, result=?,
                       model=?, tokens_in=COALESCE(tokens_in,0)+?, tokens_out=COALESCE(tokens_out,0)+?, cost_usd=COALESCE(cost_usd,0)+? WHERE id=?")
            ->execute([slackai_dt($now), json_encode($summary, JSON_UNESCAPED_UNICODE), $usage[0], $usage[1], $usage[2], $usage[3], $jobId]);
        slackai_event($pdo, $now, $actor, 'job.done', $job['request_id'], $jobId, $summary);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['ok' => true];
}

/** 접수 분석 결과 저장. 워커가 보낸 값은 형식을 확인하고 길이를 자른다. */
function slackai_save_triage(PDO $pdo, int $now, array $job, array $result, array $usage) {
    $rid = (string)$job['request_id'];
    $a = is_array($result['analysis'] ?? null) ? $result['analysis'] : null;
    if (!$a) throw new SlackAiError('분석 결과가 없습니다');

    $type = in_array($a['problem_type'] ?? '', SLACKAI_PROBLEM_TYPES, true) ? $a['problem_type'] : 'other';
    $urg = in_array($a['urgency'] ?? '', SLACKAI_URGENCIES, true) ? $a['urgency'] : 'normal';
    $diff = min(5, max(1, (int)($a['difficulty'] ?? 3)));
    $summary = slackai_cut($a['summary_md'] ?? '', 4000);
    $first = '';
    foreach (preg_split('/\R/u', $summary) as $ln) {
        $ln = trim(ltrim(trim($ln), '-*• '));
        if ($ln !== '') { $first = $ln; break; }
    }
    $questions = [];
    foreach ((array)($a['questions'] ?? []) as $q) {
        if (is_string($q) && trim($q) !== '') $questions[] = slackai_cut($q, 300);
        if (count($questions) >= 10) break;
    }
    $needsDev = array_key_exists('needs_dev', $a) && $a['needs_dev'] !== null ? (int)!empty($a['needs_dev']) : null;
    $hash = preg_match('/^[0-9a-f]{32}$/', (string)($a['content_hash'] ?? '')) ? $a['content_hash'] : null;
    // 바로 답변: 워커가 참(true)이라고 했고 답변이 있을 때만 1
    $reply = slackai_cut($a['reply_md'] ?? '', 3000);
    $canAnswer = (int)(($a['can_answer'] ?? null) === true && $reply !== '');

    // 처리 지침: 실제로 있고 켜져 있는 것만. 인자는 규칙에 있는 이름의 글자 값만 남긴다.
    // 맞은 처리 지침이 있으면 답변 초안은 그 틀로 만들고, 봇이 스스로 답변할지는 처리 지침의 조건으로 정한다
    $pbId = null; $pbArgs = null; $pbConf = null;
    $pb = slackai_playbook($pdo, (int)($a['playbook_id'] ?? 0));
    if ($pb && $pb['enabled']) {
        $pbId = $pb['id'];
        $vals = [];
        foreach ($pb['args'] as $rule) {
            $v = is_array($a['playbook_args'] ?? null) ? ($a['playbook_args'][$rule['name']] ?? null) : null;
            if (is_scalar($v) && trim((string)$v) !== '') $vals[$rule['name']] = slackai_cut((string)$v, 300);
        }
        $pbArgs = json_encode($vals, JSON_UNESCAPED_UNICODE);
        $pbConf = round(min(1, max(0, (float)($a['playbook_conf'] ?? 0))), 3);
        $view = slackai_playbook_for_analysis($pdo, ['playbook_id' => $pbId, 'playbook_args' => $pbArgs, 'playbook_conf' => $pbConf]);
        if ($view && $view['reply'] !== '') $reply = slackai_cut($view['reply'], 3000);
        $canAnswer = (int)($view && $view['auto_ready'] && $reply !== '');
    }
    $at = slackai_dt($now);
    $pbResult = $pbId ? slackai_cut(trim((string)($a['playbook_result'] ?? '')), 2000) : '';

    $pdo->prepare("INSERT INTO slackai_analysis
            (request_id, version, summary_md, summary_short, customer, problem_type, urgency, affected_area, difficulty, difficulty_reason,
             needs_dev, needs_dev_reason, questions, cause_md, action_md, reply_md, can_answer, can_answer_reason,
             ask_md, playbook_id, playbook_args, playbook_conf, content_hash, model, cost_usd, job_id, created_at, updated_at)
            VALUES (?,1,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE version=version+1, summary_md=VALUES(summary_md), summary_short=VALUES(summary_short),
             customer=VALUES(customer), problem_type=VALUES(problem_type), urgency=VALUES(urgency), affected_area=VALUES(affected_area),
             difficulty=VALUES(difficulty), difficulty_reason=VALUES(difficulty_reason), needs_dev=VALUES(needs_dev),
             needs_dev_reason=VALUES(needs_dev_reason), questions=VALUES(questions), cause_md=VALUES(cause_md), action_md=VALUES(action_md), reply_md=VALUES(reply_md),
             can_answer=VALUES(can_answer), can_answer_reason=VALUES(can_answer_reason), ask_md=VALUES(ask_md),
             playbook_id=VALUES(playbook_id), playbook_args=VALUES(playbook_args), playbook_conf=VALUES(playbook_conf),
             rejected_at=NULL, rejected_by=NULL, reject_reason=NULL, content_hash=VALUES(content_hash),
             model=VALUES(model), cost_usd=VALUES(cost_usd), job_id=VALUES(job_id), updated_at=VALUES(updated_at)")
        ->execute([$rid, $summary, slackai_cut($first ?: $summary, 300), slackai_cut($a['customer'] ?? '', 120) ?: null, $type, $urg,
                   slackai_cut($a['affected_area'] ?? '', 200) ?: null, $diff, slackai_cut($a['difficulty_reason'] ?? '', 300) ?: null,
                   $needsDev, slackai_cut($a['needs_dev_reason'] ?? '', 300) ?: null,
                   json_encode($questions, JSON_UNESCAPED_UNICODE),
                   slackai_cut($a['cause_md'] ?? '', 2000) ?: null, slackai_cut($a['action_md'] ?? '', 2000) ?: null, $reply ?: null,
                   $canAnswer, slackai_cut($a['can_answer_reason'] ?? '', 300) ?: null,
                   slackai_cut($a['ask_md'] ?? '', 1500) ?: null, $pbId, $pbArgs, $pbConf,
                   $hash, $usage[0], $usage[3], (int)$job['id'], $at, $at]);
    // 지침을 실행했다면 나올 결과물(모델이 지침 문서의 틀을 문의의 값으로 채운 것). 테스트 보고에 쓴다
    $pdo->prepare("UPDATE slackai_analysis SET playbook_result = ? WHERE request_id = ?")->execute([$pbResult !== '' ? $pbResult : null, $rid]);

    // 처리 기록 대조 결과(대조하지 않은 분석이면 모두 비운다). 기록 id 는 실제로 있는 것만
    $m = is_array($a['match'] ?? null) ? $a['match'] : null;
    $mRoute = $m && in_array($m['route'] ?? '', ['answer', 'action', 'code', 'text', 'manual', 'none'], true) ? $m['route'] : null;
    $mRun = null;
    if ($mRoute !== null && (int)($m['run_id'] ?? 0) > 0) {
        $st = $pdo->prepare("SELECT id FROM slackai_coach_runs WHERE id = ? AND wrong = 0");
        $st->execute([(int)$m['run_id']]);
        $mRun = (int)$st->fetchColumn() ?: null;
    }
    if ($mRoute !== null && $mRoute !== 'none' && !$mRun) $mRoute = 'none';
    $pdo->prepare("UPDATE slackai_analysis SET match_run_id = ?, match_conf = ?, match_route = ?, match_reason = ? WHERE request_id = ?")
        ->execute([$mRun, $mRoute === null ? null : round(min(1, max(0, (float)($m['conf'] ?? 0))), 3), $mRoute,
                   $mRoute === null ? null : (slackai_cut($m['reason'] ?? '', 300) ?: null), $rid]);
    if ($mRoute !== null && $mRoute !== 'answer' && $canAnswer) {   // 봇이 스스로 답하는 것은 안내·설정 갈래뿐이다
        $pdo->prepare("UPDATE slackai_analysis SET can_answer = 0 WHERE request_id = ?")->execute([$rid]);
        $canAnswer = 0;
    }

    // 유사 문의: 실제로 있는 티켓만, 자기 자신은 빼고 저장한다
    $rows = [];
    foreach ((array)($result['similar'] ?? []) as $s) {
        if (!is_array($s)) continue;
        $sid = (string)($s['id'] ?? '');
        if ($sid === '' || $sid === $rid || isset($rows[$sid])) continue;
        $rows[$sid] = $s;
        if (count($rows) >= 30) break;
    }
    $top = 0;
    $pdo->prepare("DELETE FROM slackai_similar WHERE request_id = ?")->execute([$rid]);
    if ($rows) {
        $in = implode(',', array_fill(0, count($rows), '?'));
        $st = $pdo->prepare("SELECT id FROM requests WHERE id IN ($in)");
        $st->execute(array_keys($rows));
        $exists = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
        $ins = $pdo->prepare("INSERT INTO slackai_similar (request_id, similar_id, score_tfidf, score_llm, `rank`, why_similar, resolution, job_id, created_at)
                              VALUES (?,?,?,?,?,?,?,?,?)");
        foreach ($rows as $sid => $s) {
            if (!isset($exists[$sid])) continue;
            $rank = min(5, max(0, (int)($s['rank'] ?? 0)));
            if ($rank > 0) $top++;
            $ins->execute([$rid, $sid, isset($s['score_tfidf']) ? round(min(1, max(0, (float)$s['score_tfidf'])), 3) : null,
                           isset($s['score_llm']) ? round(min(1, max(0, (float)$s['score_llm'])), 3) : null, $rank,
                           slackai_cut($s['why_similar'] ?? '', 300) ?: null, slackai_cut($s['resolution'] ?? '', 2000) ?: null,
                           (int)$job['id'], $at]);
        }
    }
    return ['problem_type' => $type, 'urgency' => $urg, 'difficulty' => $diff, 'needs_dev' => $needsDev, 'can_answer' => $canAnswer, 'playbook_id' => $pbId, 'similar_top' => $top]
        + ($mRoute !== null ? ['match_route' => $mRoute, 'match_run_id' => $mRun] : []);
}

/**
 * 워커에게 줄 접수 분석 입력: 티켓 + 유사 후보(보관 포함) + (토큰이 있으면) 댓글.
 * @param callable|null $comments fn(array $requestRow): string — 그 티켓의 댓글 평문. 실패하면 빈 문자열
 */
function slackai_triage_input(PDO $pdo, string $rid, ?callable $comments = null, int $commentFetchMax = 6) {
    $st = $pdo->prepare("SELECT id, list_id, board, archived, title, body, lms, req, asg, status, priority, team, cmt_count,
                                `date`, `done`, created, attachments FROM requests WHERE id = ?");
    $st->execute([$rid]);
    $req = $st->fetch();
    if (!$req) return null;

    $names = [];
    foreach ((json_decode((string)($req['attachments'] ?? ''), true) ?: []) as $a) {
        if (is_array($a) && !empty($a['name'])) $names[] = (string)$a['name'];
    }
    $req['attachment_names'] = array_slice($names, 0, 10);
    unset($req['attachments']);
    $req['content_hash'] = md5((string)$req['title'] . (string)$req['body']);
    $req['comments'] = ($comments && (int)$req['cmt_count'] > 0) ? (string)$comments($req) : '';

    $cands = slackai_sim_query(slackai_sim_load_index($pdo), $rid, 0.15, 20);
    $fetched = 0;
    foreach ($cands as &$c) {
        $c['comments'] = '';
        if ($comments && $c['cmt_count'] > 0 && $fetched < $commentFetchMax) {
            $c['comments'] = (string)$comments($c);
            $fetched++;
        }
    }
    unset($c);
    return ['request' => $req, 'candidates' => $cands, 'playbooks' => slackai_playbooks_for_worker($pdo)];
}

/** 개발자가 이 분석을 쓰지 않겠다고 표시한다. 다시 분석하면 풀린다. */
function slackai_reject(PDO $pdo, int $now, string $rid, string $by, string $reason) {
    $st = $pdo->prepare("UPDATE slackai_analysis SET rejected_at = ?, rejected_by = ?, reject_reason = ? WHERE request_id = ?");
    $st->execute([slackai_dt($now), slackai_cut($by, 190), slackai_cut($reason, 300) ?: null, $rid]);
    $st = $pdo->prepare("SELECT 1 FROM slackai_analysis WHERE request_id = ?");
    $st->execute([$rid]);
    if (!$st->fetchColumn()) throw new SlackAiError('반려할 분석이 없습니다');
    slackai_event($pdo, $now, $by, 'analysis.rejected', $rid, null, $reason !== '' ? ['reason' => slackai_cut($reason, 300)] : []);
}

/** 화면 패널용 상태: 분석, 유사 문의(상위), 최근 일감, 마지막으로 올린 답변 */
function slackai_state(PDO $pdo, string $rid) {
    $st = $pdo->prepare("SELECT * FROM slackai_analysis WHERE request_id = ?");
    $st->execute([$rid]);
    $analysis = $st->fetch() ?: null;
    if ($analysis) {
        $analysis['questions'] = json_decode((string)$analysis['questions'], true) ?: [];
        $analysis['needs_dev'] = $analysis['needs_dev'] === null ? null : (int)$analysis['needs_dev'];
        $analysis['can_answer'] = (int)$analysis['can_answer'];
    }

    $st = $pdo->prepare("SELECT s.similar_id AS id, s.`rank`, s.score_tfidf, s.score_llm, s.why_similar, s.resolution,
                                r.title, r.board, r.list_id, r.status, r.archived, r.`done`, r.asg, r.created
                         FROM slackai_similar s JOIN requests r ON r.id = s.similar_id
                         WHERE s.request_id = ? ORDER BY (s.`rank` = 0), s.`rank`, s.score_tfidf DESC LIMIT 10");
    $st->execute([$rid]);
    $similar = $st->fetchAll();

    $st = $pdo->prepare("SELECT id, kind, status, progress, error, attempts, cost_usd, requested_by, created_at, started_at, finished_at
                         FROM slackai_jobs WHERE request_id = ? AND kind = 'triage' ORDER BY id DESC LIMIT 1");
    $st->execute([$rid]);
    $job = $st->fetch() ?: null;

    $st = $pdo->prepare("SELECT actor, detail, created_at FROM slackai_events WHERE request_id = ? AND type = 'reply.posted' ORDER BY id DESC LIMIT 1");
    $st->execute([$rid]);
    $posted = $st->fetch() ?: null;
    if ($posted) {
        $d = json_decode((string)$posted['detail'], true) ?: [];
        $posted = ['at' => $posted['created_at'], 'by' => $posted['actor'], 'auto' => (int)($d['auto'] ?? 0), 'edited' => (int)($d['edited'] ?? 0)];
    }

    // 등록한 뒤에 완료 답변 초안이 새로 만들어졌으면(코드 적용이 끝남) 아직 올리지 않은 답변이 있는 것이다
    $redraft = false;
    if ($posted) {
        $st = $pdo->prepare("SELECT MAX(created_at) FROM slackai_events WHERE request_id = ? AND type = 'reply.drafted'");
        $st->execute([$rid]);
        $redraft = (string)$st->fetchColumn() > (string)$posted['at'];
    }

    return ['analysis' => $analysis, 'similar' => $similar, 'job' => $job, 'reply_posted' => $posted, 'reply_redraft' => $redraft];
}

require_once __DIR__ . '/playbooks.php';
require_once __DIR__ . '/actions.php';
require_once __DIR__ . '/proposals.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/port.php';
require_once __DIR__ . '/ship.php';
require_once __DIR__ . '/docrun.php';

const SLACKAI_USER_KEY_KINDS = ['triage', 'reply'];

/**
 * 이 일감을 누구의 계정으로 돌릴지 정한다. 사람이 버튼으로 요청한 분석(다시 분석·완료 답변)은 그 사람의 개인 Anthropic 키로 돌린다.
 * 키는 일감에 저장하지 않고, 워커가 일감을 가져갈 때마다 여기서 읽어 그 응답에만 싣는다.
 * @param callable $lookup fn(string $email): string 개인 키(없으면 '')
 * @return array{key: string, owner: string, error: string}
 */
function slackai_job_key(array $cfg, array $job, callable $lookup) {
    $none = ['key' => '', 'owner' => '', 'error' => ''];
    $mode = $cfg['user_key'] ?? 'off';
    if ($mode === 'off' || !in_array($job['kind'] ?? '', SLACKAI_USER_KEY_KINDS, true)) return $none;
    $params = is_array($job['params'] ?? null) ? $job['params'] : (json_decode((string)($job['params'] ?? ''), true) ?: []);
    $email = (string)($job['requested_by'] ?? '');
    if (($params['source'] ?? '') !== 'user' || strpos($email, '@') === false) return $none;
    $key = trim((string)$lookup($email));
    if ($key !== '') return ['key' => $key, 'owner' => $email, 'error' => ''];
    if ($mode === 'require') return ['key' => '', 'owner' => $email, 'error' => '요청한 계정에 개인 Anthropic API 키가 없습니다(EnvLog 의 AI 상자 → API 키에서 등록)'];
    return $none;
}
