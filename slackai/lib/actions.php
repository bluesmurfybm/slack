<?php
/**
 * 운영 조치(일감 종류 action): action 지침을 워커가 대학 서버에서 실제로 실행한다.
 *
 * 실행할 수 있는 것은 아래뿐이다.
 *   builtin:cronfix   운영 1번 서버의 root crontab 에서 주석 처리된 무들 크론 줄을 되살린다(slackai/worker/wk/cronfix.py)
 *   builtin:coursesetting  학기세팅. 워커가 blue-app course-setting 스킬로 미리보기 → 같은 확인값으로 적용한다.
 *                     인자는 example(예시 강좌 ID) · host(LMS 주소) · numsections(주차 수, 0 이면 그대로)
 *   등록된 스크립트    처리 지침에 적어 둔 경로 + 정규식을 통과한 인자. 그 밖의 명령은 만들지 않는다
 *
 * 단계는 미리 보기(preview) → 실행(apply) → (cronfix 만) 확인(verify) 이다.
 *   - 미리 보기는 서버를 읽기만 한다. 무엇을 바꿀지 화면에 보여 준다.
 *   - 실행은 미리 보기가 끝난 뒤에만 된다. 사람이 [실행] 을 누르거나, 자동 조건을 모두 채웠을 때 이어서 한다.
 *   - 확인이 끝나면 완료 답변을 답변 초안에 넣는다. 자동 조건을 채웠으면 봇이 답변을 단다.
 *
 * 설정(config.php)
 *   slackai_action_mode    'off'(기본) | 'preview'(미리 보기만) | 'apply'(실행까지)
 *   slackai_action_target  'test'(기본, 테스트 서버) | 'ops'(운영 1번 서버). 스크립트가 도는 서버다.
 *                          cronfix 는 운영 crontab 이 대상이라 'ops' 일 때만 실행되고, 'test' 면 미리 보기까지만 된다
 *   slackai_action_auto    true 면 자동 조건(처리 지침 자동 켜짐 · 대학 확정 · 인자 통과 · 신뢰도)을 채운 조치를 사람 없이 실행한다(기본 false)
 * 워커 쪽 .env 의 SLACKAI_ACTION_ALLOW 도 같은 단계를 허용해야 한다(양쪽이 모두 허용한 것만 실행된다).
 */
require_once __DIR__ . '/jobs.php';

const SLACKAI_ACTION_BUILTINS    = ['cronfix', 'coursesetting'];
const SLACKAI_ACTION_VERIFY_WAIT = 960;   // 실행 뒤 확인까지 기다리는 시간(초). 크론은 15분마다 돈다
const SLACKAI_ACTION_VERIFY_MAX  = 3;     // 확인을 다시 해 보는 횟수(학사 연동은 30분마다 돈다)
const SLACKAI_ACTION_DONE_REPLY  = "안녕하세요. 문의 주신 건 조치 완료했습니다.\n\n{result}\n\n확인 부탁드립니다.";

/** 처리 지침의 스크립트 칸이 내장 조치이면 그 이름, 아니면 '' */
function slackai_action_builtin($script) {
    return preg_match('/^builtin:([a-z]+)$/', (string)$script, $m) && in_array($m[1], SLACKAI_ACTION_BUILTINS, true) ? $m[1] : '';
}

function slackai_action_get(PDO $pdo, string $rid) {
    $st = $pdo->prepare("SELECT * FROM slackai_actions WHERE request_id = ?");
    $st->execute([$rid]);
    $a = $st->fetch();
    if (!$a) return null;
    foreach (['args', 'preview', 'result'] as $k) $a[$k] = json_decode((string)$a[$k], true) ?: null;
    $a['playbook_id'] = (int)$a['playbook_id'];
    $a['verify_tries'] = (int)$a['verify_tries'];
    return $a;
}

/**
 * 이 티켓에서 실행할 조치. 조건이 안 맞으면 SlackAiError(이유).
 * @return array{playbook:array, applied:array, school:array, builtin:string, target:string}
 */
function slackai_action_resolve(PDO $pdo, array $cfg, string $rid) {
    $st = $pdo->prepare("SELECT a.playbook_id, a.playbook_args, a.playbook_conf, r.title, r.lms, r.body
                         FROM requests r LEFT JOIN slackai_analysis a ON a.request_id = r.id WHERE r.id = ?");
    $st->execute([$rid]);
    $row = $st->fetch();
    if (!$row) throw new SlackAiError('티켓이 없습니다', 404);
    $pb = slackai_playbook($pdo, (int)$row['playbook_id']);
    if (!$pb || !$pb['enabled'] || $pb['kind'] !== 'action') throw new SlackAiError('이 티켓에 맞는 조치 지침이 없습니다');
    $applied = slackai_playbook_apply($pb, json_decode((string)$row['playbook_args'], true) ?: []);
    if (!$applied['ok']) throw new SlackAiError('인자를 확인하지 못했습니다: ' . implode(' / ', $applied['errors']));
    $school = slackai_school_resolve($pdo, $row['title'], $row['lms'], $row['body']);
    if ($school['status'] === 'ambiguous') throw new SlackAiError('대학이 하나로 정해지지 않습니다: ' . implode(', ', $school['candidates']));
    if ($school['status'] !== 'confirmed') throw new SlackAiError('티켓의 대학을 EnvHub 에서 찾지 못했습니다');
    $builtin = slackai_action_builtin($pb['script']);
    // cronfix 는 운영 crontab 을 본다. 스크립트는 설정한 서버에서 돈다
    $target = $builtin === 'cronfix' ? 'ops' : (($cfg['action_target'] ?? 'test') === 'ops' ? 'ops' : 'test');
    // 처리 기록의 주제에 이어 둔 지침이면 그 주제의 판정도 본다(사람 없이 실행해도 되는지)
    $topic = null;
    if ((string)($pb['topic_key'] ?? '') !== '') {
        $st = $pdo->prepare("SELECT decision, auto_off FROM slackai_coach_topics WHERE topic_key = ?");
        $st->execute([$pb['topic_key']]);
        $t = $st->fetch();
        $topic = ['key' => (string)$pb['topic_key'], 'decision' => $t ? (string)$t['decision'] : '', 'auto_off' => $t ? (int)$t['auto_off'] : 0];
    }
    return ['playbook' => $pb, 'applied' => $applied, 'school' => $school, 'builtin' => $builtin, 'target' => $target,
            'conf' => (float)$row['playbook_conf'], 'topic' => $topic];
}

/** 테스트로 둔 조치 지침의 미리 보기 결과를 시험 채널에 알리는 글(md) */
function slackai_action_test_note(array $res, array $cur): string {
    $pv = (array)($cur['preview'] ?? []);
    $lines = ['**[테스트] 서버 조치 미리 보기 — 실제로는 실행하지 않았습니다**',
              '- 처리 지침: ' . $res['playbook']['name'] . ' (테스트)',
              '- 대학: ' . (string)($res['school']['name'] ?? '-') . ((string)($pv['server'] ?? '') !== '' ? ' · 서버: ' . $pv['server'] : ''),
              '- 미리 보기: ' . (!empty($pv['changed']) ? '자동화였다면 아래 내용을 실행했을 것입니다' : '바꿀 것이 없습니다')];
    if ((string)($pv['summary'] ?? '') !== '') $lines[] = '- ' . str_replace("\n", ' / ', (string)$pv['summary']);
    foreach (array_slice((array)($pv['notes'] ?? []), 0, 5) as $n) $lines[] = '- 확인 필요: ' . $n;
    return implode("\n", $lines);
}

/** 사람 없이 실행해도 되는가(플랜의 자동 실행 조건). @return string[] 안 되는 이유. 비어 있으면 된다 */
function slackai_action_auto_blockers(array $cfg, array $res) {
    $why = [];
    if (empty($cfg['action_auto'])) $why[] = '자동 실행이 꺼져 있음(slackai_action_auto)';
    if (($cfg['action_mode'] ?? 'off') !== 'apply') $why[] = '실행이 허용되지 않음(slackai_action_mode)';
    if (!$res['playbook']['auto']) $why[] = '처리 지침이 테스트로 설정돼 있음';
    if ($res['conf'] < SLACKAI_PLAYBOOK_MIN_CONF) $why[] = '매칭 신뢰도 낮음';
    if ($res['builtin'] === 'cronfix' && ($cfg['action_target'] ?? 'test') !== 'ops') $why[] = '운영 서버 실행이 허용되지 않음(slackai_action_target)';
    // 주제에 이어 둔 지침은 사람이 그 주제를 "자동화하기로 함"(또는 완료)으로 판정했고, 자동 처리가 꺼지지 않았을 때만
    if (!empty($res['topic'])) {
        if (!in_array($res['topic']['decision'], ['adopted', 'done'], true)) $why[] = '주제가 자동화하기로 판정되지 않음(처리 기록 화면)';
        if ($res['topic']['auto_off']) $why[] = '주제의 자동 처리가 꺼져 있음';
    }
    return $why;
}

/**
 * 조치 단계를 일감으로 등록한다.
 * @param string $step preview | apply
 * @return array{id:int, created:bool}
 */
function slackai_action_request(PDO $pdo, int $now, array $cfg, string $rid, string $step, string $by) {
    $mode = (string)($cfg['action_mode'] ?? 'off');
    if ($mode === 'off') throw new SlackAiError('조치 실행이 꺼져 있습니다(slackai_action_mode)');
    if (!in_array($step, ['preview', 'apply'], true)) throw new SlackAiError('모르는 단계입니다');
    $res = slackai_action_resolve($pdo, $cfg, $rid);
    $cur = slackai_action_get($pdo, $rid);

    if ($step === 'apply') {
        if ($mode !== 'apply') throw new SlackAiError('지금은 미리 보기만 허용돼 있습니다(slackai_action_mode)');
        if ($res['builtin'] === 'cronfix' && ($cfg['action_target'] ?? 'test') !== 'ops') {
            throw new SlackAiError('운영 서버 실행이 허용되지 않았습니다(slackai_action_target 이 ops 여야 합니다)');
        }
        if (!$cur || $cur['state'] !== 'previewed' || $cur['playbook_id'] !== $res['playbook']['id']) {
            throw new SlackAiError('미리 보기를 먼저 해야 합니다');
        }
        if (json_encode($cur['args'] ?? []) !== json_encode($res['applied']['args'])) throw new SlackAiError('미리 보기 뒤에 인자가 바뀌었습니다. 미리 보기를 다시 하세요');
        if (empty($cur['preview']['changed'])) throw new SlackAiError('미리 보기에서 바꿀 것이 없다고 나왔습니다');
        if ($now - strtotime((string)$cur['updated_at']) > 3600) throw new SlackAiError('미리 보기가 1시간을 넘었습니다. 다시 미리 보기를 하세요');
    } elseif ($cur && in_array($cur['state'], ['apply_wait', 'verify_wait'], true)) {
        throw new SlackAiError('실행 중인 조치가 있습니다');
    }

    $job = slackai_enqueue($pdo, $now, 'action', $rid, ['step' => $step, 'source' => $by === 'scan' ? 'auto' : 'user'], $by, 6);
    if ($job['created']) {
        $at = slackai_dt($now);
        if ($step === 'preview') {
            $pdo->prepare("INSERT INTO slackai_actions (request_id, playbook_id, builtin, args, target, state, preview, result, reply_md, verify_tries, requested_by, job_id, created_at, updated_at)
                           VALUES (?,?,?,?,?, 'preview_wait', NULL, NULL, NULL, 0, ?,?,?,?)
                           ON DUPLICATE KEY UPDATE playbook_id=VALUES(playbook_id), builtin=VALUES(builtin), args=VALUES(args), target=VALUES(target),
                            state='preview_wait', preview=NULL, result=NULL, reply_md=NULL, verify_tries=0, requested_by=VALUES(requested_by),
                            job_id=VALUES(job_id), updated_at=VALUES(updated_at)")
                ->execute([$rid, $res['playbook']['id'], $res['builtin'] ?: null, json_encode($res['applied']['args'], JSON_UNESCAPED_UNICODE),
                           $res['target'], slackai_cut($by, 190), $job['id'], $at, $at]);
        } else {
            $pdo->prepare("UPDATE slackai_actions SET state='apply_wait', requested_by=?, job_id=?, updated_at=? WHERE request_id=?")
                ->execute([slackai_cut($by, 190), $job['id'], $at, $rid]);
        }
        slackai_event($pdo, $now, $by, 'action.' . $step . '.requested', $rid, $job['id'], ['playbook_id' => $res['playbook']['id']]);
    }
    return $job;
}

/** 워커에게 줄 입력. 스크립트 경로와 인자는 여기서 정한 것만 간다 */
function slackai_action_input(PDO $pdo, array $cfg, string $rid, array $params) {
    $res = slackai_action_resolve($pdo, $cfg, $rid);
    $cur = slackai_action_get($pdo, $rid);
    if (!$cur) throw new SlackAiError('조치 요청이 없습니다');
    $step = (string)($params['step'] ?? 'preview');
    $args = [];
    foreach ($res['playbook']['args'] as $rule) $args[] = ['name' => $rule['name'], 'value' => $res['applied']['args'][$rule['name']]];
    $st = $pdo->prepare("SELECT id, title FROM requests WHERE id = ?");
    $st->execute([$rid]);
    return ['request' => $st->fetch(), 'step' => $step, 'target' => $cur['target'],
            'school' => ['id' => $res['school']['id'], 'name' => $res['school']['name'], 'vpn' => $res['school']['vpn']],
            'spec' => $res['builtin'] !== '' ? ['builtin' => $res['builtin'], 'args' => $args] : ['script' => (string)$res['playbook']['script'], 'args' => $args],
            'previous' => ['hash' => (string)($cur['preview']['hash'] ?? ''), 'baseline' => $cur['result']['baseline'] ?? null,
                           'applied_at' => $cur['result']['applied_at'] ?? null, 'restored' => $cur['result']['restored'] ?? null]];
}

/** 워커가 보낸 조치 결과에서 저장할 것만 고른다(길이 제한) */
function slackai_action_clean(array $a) {
    $lines = [];
    foreach (array_slice((array)($a['lines'] ?? []), 0, 20) as $l) {
        if (!is_array($l)) continue;
        $lines[] = ['no' => (int)($l['no'] ?? 0), 'target' => slackai_cut($l['target'] ?? '', 20), 'active' => !empty($l['active']),
                    'restore' => !empty($l['restore']), 'text' => slackai_cut($l['text'] ?? '', 400)];
    }
    $notes = [];
    foreach (array_slice((array)($a['notes'] ?? []), 0, 10) as $n) if (is_string($n)) $notes[] = slackai_cut($n, 300);
    $base = is_array($a['baseline'] ?? null) ? array_map('intval', array_slice($a['baseline'], 0, 5, true)) : null;
    $restored = is_array($a['restored'] ?? null) ? array_values(array_filter(array_map('strval', array_slice($a['restored'], 0, 5)))) : null;
    return ['ok' => !empty($a['ok']), 'changed' => !empty($a['changed']), 'server' => slackai_cut($a['server'] ?? '', 120),
            'summary' => slackai_cut($a['summary'] ?? '', 1500), 'lines' => $lines, 'notes' => $notes,
            'hash' => preg_match('/^[0-9a-f]{64}$/', (string)($a['hash'] ?? '')) ? $a['hash'] : '',
            'command' => slackai_cut($a['command'] ?? '', 600), 'output' => slackai_cut($a['output'] ?? '', 3000),
            'value' => slackai_cut($a['value'] ?? '', 500), 'backup' => slackai_cut($a['backup'] ?? '', 200),
            'baseline' => $base, 'restored' => $restored, 'pending' => !empty($a['pending']), 'weak' => !empty($a['weak'])];
}

/** 완료 답변: 처리 지침의 답변 틀(없으면 기본 글)에 인자와 실행 결과({result})를 넣는다 */
function slackai_action_reply(array $pb, array $args, string $result) {
    $tpl = trim((string)($pb['reply_tpl'] ?? '')) ?: SLACKAI_ACTION_DONE_REPLY;
    return preg_replace_callback('/\{([a-z][a-z0-9_]*)\}/', fn($m) => $m[1] === 'result' ? $result : ($args[$m[1]] ?? $m[0]), $tpl);
}

/** 워커 보고(done) 저장. 다음 단계는 slackai_action_after 가 잇는다 */
function slackai_save_action(PDO $pdo, int $now, array $job, array $result, array $usage) {
    $rid = (string)$job['request_id'];
    $a = is_array($result['action'] ?? null) ? $result['action'] : null;
    if (!$a) throw new SlackAiError('조치 결과가 없습니다');
    $step = (string)(json_decode((string)$job['params'], true)['step'] ?? 'preview');
    $c = slackai_action_clean($a);
    $cur = slackai_action_get($pdo, $rid);
    if (!$cur) throw new SlackAiError('조치 요청이 없습니다');
    $at = slackai_dt($now);
    $reply = null;

    if ($step === 'preview') {
        $state = 'previewed';
        $pdo->prepare("UPDATE slackai_actions SET state=?, preview=?, result=NULL, reply_md=NULL, job_id=?, updated_at=? WHERE request_id=?")
            ->execute([$state, json_encode($c, JSON_UNESCAPED_UNICODE), (int)$job['id'], $at, $rid]);
    } else {
        $prev = $cur['result'] ?: [];
        $ok = $c['ok'];
        if ($step === 'verify') {
            // 실행 때 적어 둔 것(백업 위치, 되살린 줄, 기준 횟수)은 그대로 두고 확인 결과만 더한다
            $c = array_merge($prev, ['verify_ok' => $c['ok'], 'verify_summary' => $c['summary'], 'pending' => $c['pending'], 'weak' => $c['weak']]);
            $tries = $cur['verify_tries'] + 1;
            if ($c['verify_ok']) $state = 'done';
            else $state = ($c['pending'] && $tries < SLACKAI_ACTION_VERIFY_MAX) ? 'verify_wait' : 'failed';
        } else {
            $c['applied_at'] = $now;
            $tries = 0;
            if (!$c['ok']) $state = 'failed';
            elseif (!$c['changed']) $state = 'nochange';
            else $state = $cur['builtin'] === 'cronfix' ? 'verify_wait' : 'done';
        }
        if ($state === 'done') {
            $pb = slackai_playbook($pdo, $cur['playbook_id']) ?: [];
            $text = $cur['builtin'] === 'cronfix'
                ? "크론 설정이 비활성화되어 있어 다시 활성화했고, 이후 크론이 정상적으로 실행되는 것을 확인했습니다."
                : (string)($c['value'] ?? '');
            $reply = slackai_cut(slackai_action_reply($pb, $cur['args'] ?: [], $text), 3000);
            // 답변 초안 자리에 넣어 화면에서 고쳐 [등록] 할 수 있게 한다
            $pdo->prepare("UPDATE slackai_analysis SET reply_md = ? WHERE request_id = ?")->execute([$reply, $rid]);
        }
        $pdo->prepare("UPDATE slackai_actions SET state=?, result=?, reply_md=?, verify_tries=?, job_id=?, updated_at=? WHERE request_id=?")
            ->execute([$state, json_encode($c, JSON_UNESCAPED_UNICODE), $reply, $tries, (int)$job['id'], $at, $rid]);
        // 사람 없이 실행한 조치가 실패했으면 그 주제의 자동 처리를 끈다. 사람이 처리 기록 화면에서 다시 켠다
        if ($state === 'failed' && $cur['requested_by'] === 'scan') {
            $pdo->prepare("UPDATE slackai_coach_topics t JOIN slackai_playbooks p ON p.topic_key = t.topic_key SET t.auto_off = 1, t.auto_off_reason = ? WHERE p.id = ?")
                ->execute([slackai_cut('자동 조치 실패(' . $rid . '): ' . (string)($c['verify_summary'] ?? $c['summary'] ?? ''), 300), $cur['playbook_id']]);
        }
    }
    return ['kind' => 'action', 'step' => $step, 'state' => $state, 'ok' => $ok ?? $c['ok'], 'changed' => !empty($c['changed'])];
}

/** 조치 일감이 실패로 끝났을 때(워커 오류) 상태를 맞춘다 */
function slackai_action_job_failed(PDO $pdo, int $now, string $rid, string $error) {
    $pdo->prepare("UPDATE slackai_actions SET state='failed', result=?, updated_at=? WHERE request_id=? AND state IN ('preview_wait','apply_wait','verify_wait')")
        ->execute([json_encode(['ok' => false, 'summary' => slackai_cut($error, 1500)], JSON_UNESCAPED_UNICODE), slackai_dt($now), $rid]);
}

/**
 * 일감이 끝난 뒤 잇는 일.
 *  - 접수 분석이 끝났고 조치 지침이 맞았으면 미리 보기를 건다(읽기만 한다).
 *  - 미리 보기가 끝났고 자동 조건을 모두 채웠으면 실행을 건다.
 *  - cronfix 를 실행했으면 15분 뒤 확인을 건다(아직 안 돌았으면 몇 번 더).
 *  - 끝났고 자동 조건을 채웠으면 봇이 완료 답변을 단다. 아니면 답변 초안으로 남는다.
 * @return string 무엇을 했는지(테스트·기록용)
 */
function slackai_action_after(PDO $pdo, int $now, array $cfg, int $jobId, string $listUrl, callable $post, ?callable $find = null) {
    if (($cfg['action_mode'] ?? 'off') === 'off') return 'off';
    $st = $pdo->prepare("SELECT kind, status, request_id, params FROM slackai_jobs WHERE id = ?");
    $st->execute([$jobId]);
    $job = $st->fetch();
    if (!$job || $job['status'] !== 'done') return 'not_done';
    $rid = (string)$job['request_id'];

    try {
        if ($job['kind'] === 'triage') {
            $cur = slackai_action_get($pdo, $rid);
            if ($cur && !in_array($cur['state'], ['failed', 'nochange', 'previewed'], true)) return 'kept';   // 이미 진행했거나 끝난 조치
            slackai_action_resolve($pdo, $cfg, $rid);
            slackai_action_request($pdo, $now, $cfg, $rid, 'preview', 'scan');
            return 'preview';
        }
        if ($job['kind'] !== 'action') return 'skip';
        $cur = slackai_action_get($pdo, $rid);
        if (!$cur) return 'skip';
        $res = slackai_action_resolve($pdo, $cfg, $rid);
        $auto = !slackai_action_auto_blockers($cfg, $res);

        if ($cur['state'] === 'previewed') {
            if (!$auto || empty($cur['preview']['changed']) || !empty($cur['preview']['notes'])) {
                // 테스트로 둔 조치 지침: 실행하지 않고 미리 보기 결과를 시험 채널에 알린다
                if (!$res['playbook']['auto'] && ($job['kind'] === 'action')) {
                    try {
                        require_once __DIR__ . '/results.php';
                        $pv = (array)($cur['preview'] ?? []);
                        $title = '[테스트] 서버 조치 미리 보기 — 실제로는 실행하지 않았습니다';
                        $sum = !empty($pv['changed']) ? '자동화였다면 미리 보기의 내용을 실행했을 것입니다' : '바꿀 것이 없습니다';
                        $id = slackai_result_add($pdo, $now, $rid, $res['playbook'], 'action', 'test', !empty($pv['ok']), $title, $sum,
                                                 slackai_action_test_note($res, $cur) . ($pv['lines'] ?? [] ? "\n\n" . implode("\n", array_map('strval', (array)$pv['lines'])) : ''), $jobId);
                        slackai_notify_note($pdo, $now, $cfg, $rid, slackai_result_note($pdo, $cfg, $id, $title,
                                            ['처리 지침: ' . $res['playbook']['name'] . ' (테스트)', '대학: ' . (string)($res['school']['name'] ?? '-'), '미리 보기: ' . $sum]), $listUrl, $jobId, $post);
                    } catch (Throwable $e) {
                    }
                }
                return 'wait_human';
            }
            slackai_action_request($pdo, $now, $cfg, $rid, 'apply', 'scan');
            slackai_ticket_mark_quiet($pdo, $now, $cfg, $rid, 'start');   // 사람 없이 실제로 실행한다: 티켓을 진행중으로
            return 'apply';
        }
        if ($cur['state'] === 'verify_wait') {
            slackai_enqueue($pdo, $now, 'action', $rid, ['step' => 'verify'], 'scan', 2, $now + SLACKAI_ACTION_VERIFY_WAIT);
            return 'verify';
        }
        if ($cur['state'] === 'done' && $auto && trim((string)$cur['reply_md']) !== '') {
            $st = $pdo->prepare("SELECT 1 FROM slackai_events WHERE request_id = ? AND type = 'reply.posted' AND job_id = ?");
            $st->execute([$rid, $jobId]);
            if ($st->fetchColumn()) return 'posted_before';
            slackai_ticket_mark_quiet($pdo, $now, $cfg, $rid, 'done');   // 조치를 끝냈다: 확인요청(운영서버반영)
            $r = slackai_notify_reply($pdo, $now, $cfg, $rid, (string)$cur['reply_md'], $listUrl, 'bot',
                                      ['auto' => true, 'job_id' => $jobId, 'playbook_id' => $cur['playbook_id']], $post, $find);
            require_once __DIR__ . '/results.php';
            $resId = slackai_result_add($pdo, $now, $rid, $res['playbook'], 'action', 'auto', (bool)$r['posted'], '서버 조치 — 실행하고 ' . ($r['posted'] ? '답변을 달았습니다' : '답변을 달지 못했습니다'),
                               (string)(($cur['result'] ?? [])['summary'] ?? ''), (string)$cur['reply_md'], $jobId);
            slackai_result_auto_note($pdo, $now, $cfg, $rid, $resId, '서버 조치', $res['playbook'], $r, (string)$cur['reply_md'], $listUrl, $jobId, $post);
            return $r['posted'] ? 'replied' : 'reply_failed';
        }
    } catch (SlackAiError $e) {
        return 'skip: ' . $e->getMessage();
    }
    return 'none';
}
