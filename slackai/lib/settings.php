<?php
/**
 * 설정 화면(slackai/settings.php)에서 바꾸는 값: 하루 비용 상한과 모델. slackai_settings 표에 둔다.
 * 저장한 값이 있으면 그것을, 비워 두면 기본값(하루 상한은 config.php, 모델은 아래 기본값)을 쓴다.
 * 켜고 끄는 스위치(코드 수정·커밋·운영 배포 등)와 토큰은 여기서 바꾸지 않는다 — config.php 에서만 바꾼다.
 */

/** key → [종류(model|usd|int), 이름, 설명, 최소, 최대, 묶음, 기본값(null = config.php 값)] */
const SLACKAI_SETTINGS = [
    'daily_usd'    => ['usd', '하루 비용 상한', '오늘 쓴 비용이 이 값을 넘으면 새 분석을 돌리지 않는다. 0 이면 상한 없음', 0, 1000, 'limit', null],
    'model_triage' => ['model', '접수 분석 · 완료 답변', '문의 글만 보고 요약·분류·원인 추정·답변 초안을 쓴다', 0, 0, 'model', 'sonnet'],
    'model_rerank' => ['model', '유사 문의 비교', '과거 문의 후보 중 실제로 비슷한 것을 고른다(가벼운 모델로 충분)', 0, 0, 'model', 'haiku'],
    'model_docrun' => ['model', '지침 문서대로 실행', '처리 지침의 자동화 문서를 읽고 그 순서대로 대학 서버에서 처리한다. 운영 서버를 다루므로 좋은 모델을 쓴다', 0, 0, 'model', 'opus'],
    'model_port'   => ['model', '패치 옮기기(코드 수정 지침)', '처리 기록의 패치를 다른 대학 소스에 맞춰 옮긴다. 소스를 읽고 고치므로 좋은 모델을 쓴다', 0, 0, 'model', 'opus'],
];
// 모델 칸의 선택지: 별칭과 모델 ID. 목록에 없는 ID 도 직접 적을 수 있다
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

/** config.php 에 적힌 값(보기 전용). key → [config.php 키, 이름, 적지 않았을 때의 값(기본값)]. 토큰은 값 대신 있는지만 보여 준다 */
const SLACKAI_CONFIG_LABELS = [
    'enabled' => ['slackai_enabled', '티켓 AI 사용', false],
    'boards' => ['slackai_boards', '새 티켓을 자동 분석할 리스트', []],
    'new_days' => ['slackai_new_days', '자동 분석할 티켓의 기간(일)', 7],
    'daily_usd' => ['slackai_daily_usd', '하루 비용 상한(USD)', 10.0],
    'api_key' => ['slackai_api_key', '회사 Claude API 키(서버가 직접 분석)', ''],
    'fix_enabled' => ['slackai_fix_enabled', '코드 수정 지침(패치 옮기기) 사용', false],
    'commit_enabled' => ['slackai_commit_enabled', '처리 지침 실행의 커밋', false],
    'deploy_enabled' => ['slackai_deploy_enabled', '처리 지침 실행의 운영 배포', false],
    'user_key' => ['slackai_user_key', '사람이 요청한 분석에 개인 API 키 사용', 'off'],
    'slack_token' => ['slackai_slack_token', '댓글을 읽을 슬랙 토큰', ''],
    'post_channel' => ['slackai_post_channel', '답변을 올릴 시험 채널', ''],
    'post_token' => ['slackai_post_token', '글을 올릴 봇 토큰', ''],
    'post_boards' => ['slackai_post_boards', '실제 티켓 스레드에 답변을 다는 리스트', []],
    'ticket_mark' => ['slackai_ticket_mark', '자동화로 처리한 티켓의 진행상태 · 담당자 변경', true],
    'portal_url' => ['slackai_portal_url', '처리 결과 화면 주소(비우면 화면이 열릴 때 알아 둔 주소)', ''],
    'action_mode' => ['slackai_action_mode', '서버 조치(조치 지침 · 지침 문서대로 실행)', 'off'],
    'repeats_weekly' => ['slackai_repeats_weekly', '자주 오는 유형 주간 알림', false],
    'reactions' => ['slackai_reactions', '봇 답변 반응(👍/👎) 집계', false],
];

function slackai_settings_config(array $cfg) {
    $show = function (string $k, $v) {
        if (in_array($k, ['slack_token', 'post_token', 'api_key'], true)) return $v !== '' && $v !== null ? '설정됨 (값은 보이지 않음)' : '없음';
        if (is_bool($v)) return $v ? '켜짐' : '꺼짐';
        if (is_array($v)) return $v ? implode(', ', $v) : '없음';
        return (string)$v === '' ? '없음' : (string)$v;
    };
    $rows = [];
    foreach (SLACKAI_CONFIG_LABELS as $k => [$name, $label, $default]) {
        $v = $cfg[$k] ?? null;
        $text = $show($k, $v);
        $base = $show($k, $default);
        $rows[] = ['key' => $name, 'label' => $label, 'value' => $text, 'on' => is_bool($v) ? $v : null,
                   'default' => $base, 'changed' => $text !== $base];   // changed: 기본값과 다르게 설정돼 있다
    }
    return $rows;
}

/** 설정 화면용 */
function slackai_settings_view(PDO $pdo, array $baseCfg, int $now) {
    $spec = [];
    foreach (SLACKAI_SETTINGS as $k => $d) {
        $spec[] = ['key' => $k, 'type' => $d[0], 'label' => $d[1], 'help' => $d[2], 'min' => $d[3], 'max' => $d[4], 'group' => $d[5],
                   // 칸을 비우면 쓰이는 값: 하루 상한은 config.php 에 적힌 값, 모델은 정해진 기본값
                   'default' => $k === 'daily_usd' ? (float)($baseCfg['daily_usd'] ?? 0) : $d[6],
                   'default_from' => $k === 'daily_usd' ? 'config.php' : ''];
    }
    $st = $pdo->query("SELECT k, updated_by, updated_at FROM slackai_settings");
    $who = [];
    foreach ($st as $r) $who[$r['k']] = ['by' => $r['updated_by'], 'at' => $r['updated_at']];
    $values = slackai_settings_get($pdo);
    return ['spec' => $spec, 'values' => $values, 'who' => $who, 'models' => SLACKAI_MODEL_CHOICES,
            'today_cost' => slackai_daily_cost($pdo, $now), 'daily_usd' => (float)($values['daily_usd'] ?? $baseCfg['daily_usd'] ?? 0),
            'config' => slackai_settings_config($baseCfg),
            'switches' => ['코드 수정 지침' => !empty($baseCfg['fix_enabled']), '커밋' => !empty($baseCfg['commit_enabled']), '운영 배포' => !empty($baseCfg['deploy_enabled'])]];
}
