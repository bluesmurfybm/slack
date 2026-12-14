<?php
/**
 * 설정 화면(slackai/settings.php)에서 바꾸는 값: 모델과 비용 상한. slackai_settings 표에 둔다.
 * 저장한 값이 있으면 config.php(하루 상한)와 워커 .env(모델·일감당 상한)보다 우선한다. 비워 두면 원래 값(config.php · 워커 .env)을 쓴다.
 * 켜고 끄는 스위치(수정안·커밋·적용·연습 모드 등)와 토큰은 여기서 바꾸지 않는다 — config.php 에서만 바꾼다.
 */

/** key → [종류(model|usd|int), 이름, 설명, 최소, 최대, 묶음] */
const SLACKAI_SETTINGS = [
    'daily_usd'         => ['usd', '하루 비용 상한', '오늘 쓴 비용이 이 값을 넘으면 워커에 일감을 주지 않는다. 0 이면 상한 없음', 0, 1000, 'limit'],
    'budget_triage_usd' => ['usd', '접수 분석 · 완료 답변 — 한 번에', '모델 호출 한 번의 상한. 넘으면 그 일감은 실패로 끝난다', 0.05, 20, 'limit'],
    'budget_rerank_usd' => ['usd', '유사 문의 비교 — 한 번에', '', 0.05, 20, 'limit'],
    'model_triage'      => ['model', '접수 분석 · 완료 답변', '문의 글만 보고 요약·분류·원인 추정·답변 초안을 쓴다', 0, 0, 'model'],
    'model_rerank'      => ['model', '유사 문의 비교', '과거 문의 후보 중 실제로 비슷한 것을 고른다(가벼운 모델로 충분)', 0, 0, 'model'],
    'model_port'        => ['model', '패치 옮기기(수정안 만들기)', '처리 기록의 패치를 다른 대학 소스에 맞춰 옮긴다. 소스를 읽고 고치므로 좋은 모델을 쓴다(비워 두면 opus)', 0, 0, 'model'],
];
// 모델 칸의 선택지: claude CLI 가 받는 별칭과 모델 ID. 목록에 없는 ID 도 직접 적을 수 있다
const SLACKAI_MODEL_CHOICES = ['haiku', 'sonnet', 'opus', 'claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5', 'claude-fable-5-2'];

/** @return array<string, string|float|int> 저장된 값만(없는 키는 빠진다) */
function slackai_settings_get(PDO $pdo) {
    $out = [];
    foreach ($pdo->query("SELECT k, v FROM slackai_settings") as $r) {
        $spec = SLACKAI_SETTINGS[$r['k']] ?? null;
        if (!$spec) continue;
        $out[$r['k']] = $spec[0] === 'model' ? (string)$r['v'] : ($spec[0] === 'int' ? (int)$r['v'] : (float)$r['v']);
    }
    return $out;
}

/** 값 하나를 다듬는다. 비었으면 null(= 저장된 값을 지우고 원래 값으로) */
function slackai_settings_clean(string $key, $value) {
    $spec = SLACKAI_SETTINGS[$key] ?? null;
    if (!$spec) throw new SlackAiError("모르는 설정입니다: {$key}");
    $text = trim((string)$value);
    if ($text === '') return null;
    if ($spec[0] === 'model') {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-\[\]]{1,59}$/', $text)) throw new SlackAiError("{$spec[1]}: 모델 이름이 올바르지 않습니다");
        return $text;
    }
    if (!is_numeric($text)) throw new SlackAiError("{$spec[1]}: 숫자를 넣으세요");
    $n = $spec[0] === 'int' ? (int)$text : round((float)$text, 2);
    if ($n < $spec[3] || $n > $spec[4]) throw new SlackAiError("{$spec[1]}: {$spec[3]} ~ {$spec[4]} 사이여야 합니다");
    return $n;
}

/** @param array $in key → 값. 준 키만 바꾼다. 하나라도 틀리면 아무것도 저장하지 않는다 */
function slackai_settings_save(PDO $pdo, int $now, array $in, string $by) {
    $clean = [];
    foreach ($in as $k => $v) $clean[(string)$k] = slackai_settings_clean((string)$k, $v);
    $before = slackai_settings_get($pdo);
    $changed = [];
    foreach ($clean as $k => $v) {
        if (($before[$k] ?? null) === $v) continue;
        if ($v === null) {
            if (!array_key_exists($k, $before)) continue;
            $pdo->prepare("DELETE FROM slackai_settings WHERE k = ?")->execute([$k]);
        } else {
            $pdo->prepare("INSERT INTO slackai_settings (k, v, updated_by, updated_at) VALUES (?,?,?,?)
                           ON DUPLICATE KEY UPDATE v = VALUES(v), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)")
                ->execute([$k, (string)$v, slackai_cut($by, 190), slackai_dt($now)]);
        }
        $changed[$k] = ['from' => $before[$k] ?? null, 'to' => $v];
    }
    if ($changed) slackai_event($pdo, $now, $by, 'settings.saved', null, null, $changed);
    return array_keys($changed);
}

/** 서버가 쓰는 값(하루 상한)에 저장된 값을 덮는다 */
function slackai_settings_apply(PDO $pdo, array $cfg) {
    $s = slackai_settings_get($pdo);
    if (isset($s['daily_usd'])) $cfg['daily_usd'] = (float)$s['daily_usd'];
    return $cfg;
}

/** 워커에 일감과 함께 주는 값(모델·일감당 상한). 저장된 것만 — 없는 것은 워커 .env 값을 쓴다 */
function slackai_settings_worker(PDO $pdo) {
    $s = slackai_settings_get($pdo);
    unset($s['daily_usd']);
    return $s;
}

/** config.php 에 적힌 값(보기 전용). 토큰은 값 대신 있는지만 보여 준다 */
const SLACKAI_CONFIG_LABELS = [
    'enabled' => ['slackai_enabled', '티켓 AI 사용'],
    'boards' => ['slackai_boards', '새 티켓을 자동 분석할 리스트'],
    'new_days' => ['slackai_new_days', '자동 분석할 티켓의 기간(일)'],
    'daily_usd' => ['slackai_daily_usd', '하루 비용 상한(USD)'],
    'api_key' => ['slackai_api_key', '회사 Claude API 키(서버가 직접 분석)'],
    'fix_enabled' => ['slackai_fix_enabled', '수정안(처리 기록의 패치) 사용'],
    'practice' => ['slackai_practice', '연습 모드(가짜 커밋·적용)'],
    'commit_enabled' => ['slackai_commit_enabled', '코드 반영(봇 커밋·push)'],
    'deploy_enabled' => ['slackai_deploy_enabled', '적용 · 긴급 패치'],
    'user_key' => ['slackai_user_key', '사람이 요청한 분석에 개인 API 키 사용'],
    'slack_token' => ['slackai_slack_token', '댓글을 읽을 슬랙 토큰'],
    'post_channel' => ['slackai_post_channel', '답변을 올릴 시험 채널'],
    'post_token' => ['slackai_post_token', '글을 올릴 봇 토큰'],
    'post_boards' => ['slackai_post_boards', '실제 티켓 스레드에 답변을 다는 리스트'],
    'promote_after' => ['slackai_promote_after', '처리 지침 자동 전환 기준(연속 채택 수)'],
    'action_mode' => ['slackai_action_mode', '조치 지침 실행'],
    'action_target' => ['slackai_action_target', '조치가 도는 서버'],
    'action_auto' => ['slackai_action_auto', '조치 자동 실행'],
    'repeats_weekly' => ['slackai_repeats_weekly', '자주 오는 유형 주간 알림'],
    'reactions' => ['slackai_reactions', '봇 답변 반응(👍/👎) 집계'],
];

/** @param array|null $raw config.php 원본(연습 모드가 켜면 덮는 값의 원래 값을 보여 주려고) */
function slackai_settings_config(array $cfg, ?array $raw = null) {
    $rows = [];
    foreach (SLACKAI_CONFIG_LABELS as $k => [$name, $label]) {
        $v = $cfg[$k] ?? null;
        if (in_array($k, ['commit_enabled', 'deploy_enabled'], true) && $raw !== null) $v = !empty($raw[$name]);   // 연습 모드가 덮기 전의 값
        if (in_array($k, ['slack_token', 'post_token', 'api_key'], true)) $text = $v !== '' && $v !== null ? '설정됨 (값은 보이지 않음)' : '없음';
        elseif (is_bool($v)) $text = $v ? '켜짐' : '꺼짐';
        elseif (is_array($v)) $text = $v ? implode(', ', $v) : '없음';
        else $text = (string)$v === '' ? '없음' : (string)$v;
        $rows[] = ['key' => $name, 'label' => $label, 'value' => $text, 'on' => is_bool($v) ? $v : null];
    }
    return $rows;
}

/** 설정 화면용 */
function slackai_settings_view(PDO $pdo, array $baseCfg, int $now, ?array $raw = null) {
    $spec = [];
    foreach (SLACKAI_SETTINGS as $k => $d) $spec[] = ['key' => $k, 'type' => $d[0], 'label' => $d[1], 'help' => $d[2], 'min' => $d[3], 'max' => $d[4], 'group' => $d[5]];
    $st = $pdo->query("SELECT k, updated_by, updated_at FROM slackai_settings");
    $who = [];
    foreach ($st as $r) $who[$r['k']] = ['by' => $r['updated_by'], 'at' => $r['updated_at']];
    $values = slackai_settings_get($pdo);
    return ['spec' => $spec, 'values' => $values, 'who' => $who, 'models' => SLACKAI_MODEL_CHOICES,
            // 비워 두었을 때 쓰이는 값: 하루 상한은 config.php, 나머지는 워커 .env(서버는 알 수 없다)
            'fallback' => ['daily_usd' => (float)($baseCfg['daily_usd'] ?? 0)],
            'today_cost' => slackai_daily_cost($pdo, $now), 'daily_usd' => (float)($values['daily_usd'] ?? $baseCfg['daily_usd'] ?? 0),
            'config' => slackai_settings_config($baseCfg, $raw),
            'switches' => ['수정안' => !empty($baseCfg['fix_enabled']), '코드 반영(봇 커밋)' => !empty($baseCfg['commit_enabled']) && empty($baseCfg['practice']),
                           '적용 · 긴급 패치' => !empty($baseCfg['deploy_enabled']) && empty($baseCfg['practice']), '연습 모드' => !empty($baseCfg['practice'])]];
}
