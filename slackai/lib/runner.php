<?php
/**
 * 서버 실행기: 워커 PC 없이 서버가 접수 분석(triage)을 직접 돌린다. 회사 Claude API 키(config.php 의 slackai_api_key)가 있을 때만 돈다.
 *
 * 한 번 부르면(패스): 멈춘 일감 정리 → 새 티켓 찾기 → 대기 중인 접수 분석을 몇 건 실행 → 저장·시험 채널 알림.
 * 부르는 곳은 둘이다.
 *   - slackai/run.php  (서버 cron. 화면이 닫혀 있어도 돈다)
 *   - slackai/api.php  (목록 화면이 열려 있는 동안, 응답을 보낸 뒤 같은 요청에서)
 * 동시에 하나만 돈다(잠금 파일). 서버가 하는 일은 모델에게 묻는 것뿐이다 — 대학 소스·서버·DB 는 건드리지 않는다.
 * 커밋·적용·서버 조치(commit · deploy · action)와 반영 뒤 완료 답변(reply)은 여기서 돌리지 않는다. 그 일감은 워커가 있어야 한다.
 */
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/triage.php';
require_once __DIR__ . '/match.php';
require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/stats.php';
require_once __DIR__ . '/draft.php';

const SLACKAI_RUNNER_KINDS = ['triage'];
const SLACKAI_RUNNER_NAME  = 'server';

/** 일감이 끝난(done) 뒤 잇는 일: 시험 채널 알림 → 조치 지침 → 패치 옮기기 → 완료 답변 초안. 어느 것이 실패해도 일감은 끝난 것이다 */
function slackai_job_done_after(PDO $pdo, int $now, array $cfg, int $jobId, string $listUrl, $post = 'slackPost', $find = 'slackFindRecordThread', $log = 'error_log'): void {
    // 바로 답변할 수 있는 문의면 봇이 답변을 단다(기본은 시험 채널)
    try {
        $posted = slackai_notify_job($pdo, $now, $cfg, $jobId, $listUrl, $post, $find);
        if (!$posted['posted'] && !in_array($posted['reason'], ['draft', 'off', 'not_done'], true)) $log('slackai notify: ' . $posted['reason']);
    } catch (Throwable $e) {
        $log('slackai notify: ' . $e->getMessage());
    }
    // 조치 지침: 미리 보기 → (자동 조건이면) 실행 → 확인 → 완료 답변
    try {
        slackai_action_after($pdo, $now, $cfg, $jobId, $listUrl, $post, $find);
    } catch (Throwable $e) {
        $log('slackai action: ' . $e->getMessage());
    }
    // 수정 지침을 이어 둔 주제로 잡힌 티켓이면 패치 옮기기(수정안 만들기)를 건다
    try {
        slackai_port_after($pdo, $now, $cfg, $jobId);
    } catch (Throwable $e) {
        $log('slackai port: ' . $e->getMessage());
    }
    // 패치가 만들어졌고 수정 지침이 "곧바로 운영 서버에 적용" 이면 커밋·배포를 건다
    try {
        slackai_ship_after($pdo, $now, $cfg, $jobId);
    } catch (Throwable $e) {
        $log('slackai ship: ' . $e->getMessage());
    }
    // 커밋·배포(또는 그 시험 실행)가 끝났으면 결과를 시험 채널에 알린다
    try {
        slackai_ship_notify($pdo, $now, $cfg, $jobId, $listUrl, $post);
    } catch (Throwable $e) {
        $log('slackai ship notify: ' . $e->getMessage());
    }
    // 코드 적용이 끝났으면 완료 답변 초안을 만든다
    try {
        $st = $pdo->prepare("SELECT kind, request_id FROM slackai_jobs WHERE id = ?");
        $st->execute([$jobId]);
        if ($j = $st->fetch()) slackai_reply_after($pdo, $now, $cfg, $j);
    } catch (Throwable $e) {
        $log('slackai reply: ' . $e->getMessage());
    }
}

/** 한 번에 하나만 돌게 하는 잠금. 이미 돌고 있으면 null */
function slackai_runner_lock() {
    $fh = @fopen(sys_get_temp_dir() . '/slackai-runner-' . substr(md5(__DIR__), 0, 10) . '.lock', 'c');
    if (!$fh) return null;
    if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return null; }
    return $fh;
}

/**
 * 패스 한 번.
 * @param array $cfg slackai_cfg() + (설정 화면 값) + board_channels + list_url. api_key 가 비어 있으면 아무것도 하지 않는다
 * @param array $opt
 *   max        한 번에 돌릴 일감 수(기본 3)
 *   seconds    이 시간을 넘기면 다음 일감을 잡지 않는다(기본 240)
 *   comments   fn(array $row): string  티켓 댓글 읽기(없으면 댓글 없이 분석)
 *   key_lookup fn(string $email): string  개인 키 찾기(slackai_user_key 가 켜져 있을 때만 쓴다)
 *   generate   fn(string $key, array $llmOpt): array  기본 slackai_llm_generate (테스트에서 바꿔 끼운다)
 *   clock      fn(): int  기본 time
 *   post · find · get  슬랙 호출(기본 slackPost · slackFindRecordThread · slackGet)
 *   lock       false 면 잠금 없이 돈다(테스트)
 *   draft      false 면 처리 지침 초안 자동 등록(lib/draft.php)을 하지 않는다(테스트)
 * @return array{ran:int, done:int, failed:int, queued:int, skipped:string}
 */
function slackai_runner_pass(PDO $pdo, array $cfg, array $opt = []): array {
    $out = ['ran' => 0, 'done' => 0, 'failed' => 0, 'queued' => 0, 'skipped' => ''];
    $apiKey = (string)($cfg['api_key'] ?? '');
    if ($apiKey === '') return ['skipped' => 'no_key'] + $out;

    $clock = $opt['clock'] ?? 'time';
    $generate = $opt['generate'] ?? 'slackai_llm_generate';
    $post = $opt['post'] ?? 'slackPost';
    $find = $opt['find'] ?? 'slackFindRecordThread';
    $get = $opt['get'] ?? 'slackGet';
    $log = $opt['log'] ?? 'error_log';
    $listUrl = (string)($cfg['list_url'] ?? '');
    $max = max(1, (int)($opt['max'] ?? 3));
    $until = $clock() + max(1, (int)($opt['seconds'] ?? 240));

    $lock = null;
    if (($opt['lock'] ?? true) !== false) {
        $lock = slackai_runner_lock();
        if (!$lock) return ['skipped' => 'busy'] + $out;
    }
    try {
        $now = $clock();
        slackai_stale_sweep($pdo, $now);
        $out['queued'] = slackai_scan_new($pdo, $cfg, $now);
        try {
            slackai_repeats_notify($pdo, $now, $cfg, $post);
            slackai_reactions_check($pdo, $now, $cfg, $get);
        } catch (Throwable $e) {
            $log('slackai weekly: ' . $e->getMessage());
        }

        $s = slackai_settings_get($pdo);
        $models = ['triage' => (string)($s['model_triage'] ?? 'sonnet'), 'rerank' => (string)($s['model_rerank'] ?? 'haiku')];

        // 자동화 후보로 분류된 주제에 처리 지침이 없으면 초안을 꺼진 상태로 등록한다(패스마다 한 주제)
        try {
            if (($opt['draft'] ?? true) !== false) slackai_draft_scan($pdo, $now, $cfg, $generate, $post, $listUrl, $models['triage']);
        } catch (Throwable $e) {
            $log('slackai draft: ' . $e->getMessage());
        }

        while ($out['ran'] < $max && $clock() < $until) {
            $job = slackai_claim($pdo, $cfg, $clock(), SLACKAI_RUNNER_NAME, SLACKAI_RUNNER_KINDS);
            if (!$job) {
                if (!$out['ran'] && slackai_over_budget($pdo, $cfg, $clock())) $out['skipped'] = 'over_budget';
                break;
            }
            $out['ran']++;
            $jobId = (int)$job['id'];
            $rid = (string)$job['request_id'];
            $report = fn(array $b) => slackai_report($pdo, $clock(), ['job_id' => $jobId, 'worker' => SLACKAI_RUNNER_NAME] + $b);
            $usage = [];
            try {
                $params = json_decode((string)$job['params'], true) ?: [];
                // 새 티켓(자동)은 처리 기록과 대조만 한다. 사람이 [분석 요청] 한 것은 전체 분석이다
                $match = ($params['mode'] ?? '') === 'match';
                $input = $match ? slackai_match_input($pdo, $rid, $opt['comments'] ?? null) : slackai_triage_input($pdo, $rid, $opt['comments'] ?? null);
                if (!$input) throw new SlackAiError('티켓이 없습니다');
                // 사람이 요청한 분석을 그 사람의 개인 키로 돌리는 설정(기본 꺼짐)
                $key = $apiKey;
                if (isset($opt['key_lookup'])) {
                    $jk = slackai_job_key($cfg, $job, $opt['key_lookup']);
                    if ($jk['error'] !== '') throw new SlackAiError($jk['error']);
                    if ($jk['key'] !== '') {
                        $key = $jk['key'];
                        slackai_event($pdo, $clock(), $jk['owner'], 'job.user_key', $rid, $jobId, []);
                    }
                }
                $llm = fn(string $system, string $user, array $schema, string $model, string $effort) =>
                    $generate($key, ['system' => $system, 'user' => $user, 'schema' => $schema, 'model' => $model, 'effort' => $effort, 'timeout' => 240]);
                $step = fn(string $t) => $report(['event' => 'progress', 'progress' => $t]);
                $r = $match
                    ? slackai_match_run($input, $params, $llm, $models, fn(array $keys) => slackai_match_records($pdo, $keys, $rid, (string)$input['request']['title']), $step)
                    : slackai_triage_run($input, $params, $llm, $models, $step);
                $usage = $r['usage'];
                foreach ($r['warnings'] as $w) slackai_event($pdo, $clock(), SLACKAI_RUNNER_NAME, 'job.warning', $rid, $jobId, ['warning' => slackai_cut($w, 300)]);
                $report(['event' => 'done', 'result' => $r['result'], 'usage' => $usage]);
                $out['done']++;
                if (!empty($r['result']['skip'])) continue;   // 맞는 주제가 없었다: 알릴 것이 없다
            } catch (Throwable $e) {
                // 저장 단계에서 실패했어도 모델 비용은 이미 나갔으므로 함께 적는다
                if ($e instanceof SlackAiLlmUsageError) $usage = $e->usage;
                $known = $e instanceof SlackAiLlmError || $e instanceof SlackAiError;
                if (!$known) $log('slackai runner: ' . $e->getMessage());
                try {
                    $report(['event' => 'failed', 'error' => $known ? $e->getMessage() : '서버 오류로 분석하지 못했습니다',
                             'retryable' => $e instanceof SlackAiLlmError ? $e->retryable : !$known, 'usage' => $usage]);
                } catch (Throwable $e2) {
                    $log('slackai runner report: ' . $e2->getMessage());   // 시간이 지나 다른 실행으로 넘어간 일감
                }
                $out['failed']++;
                continue;
            }
            slackai_job_done_after($pdo, $clock(), $cfg, $jobId, $listUrl, $post, $find, $log);
        }
    } finally {
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }
    return $out;
}
