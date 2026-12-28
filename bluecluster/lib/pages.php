<?php
/**
 * 화면이 쓰는 조회·등록·내려받기 로직.
 */

require_once __DIR__ . '/graph.php';

/** 태스크 그래프 상태의 한글 이름 */
const BCL_GRAPH_LABELS = [
    'succeeded' => '성공',
    'failed' => '실패',
    'running' => '실행 중',
    'waiting' => '대기',
    'blocked' => '앞 태스크 대기',
    'skipped' => '실행 안 함',
];

/** 결과 앞부분의 최대 바이트 수 */
const BCL_GRAPH_RESULT_BYTES = 4000;

/** 내려받기 종류와 시도 열·파일 확장자 */
const BCL_DOWNLOAD_KINDS = [
    'result' => ['column' => 'result_path', 'ext' => 'result.txt', 'label' => '결과'],
    'patch' => ['column' => 'patch_path', 'ext' => 'patch', 'label' => '패치'],
    'log' => ['column' => 'log_path', 'ext' => 'log.json', 'label' => '대화 기록'],
];

/** 파일 내용을 보여 줄 최대 바이트 수 */
const BCL_VIEW_MAX_BYTES = 1048576;

/** 시도 보기 화면 탭 */
const BCL_ATTEMPT_TABS = ['live' => '실시간 출력', 'result' => '결과', 'chat' => '리더와 문답', 'remote' => '서버 명령', 'patch' => '변경 내용'];

/**
 * 목록 탭 값.
 * @param string|null $raw
 * @return string 목록 탭
 */
function bcl_page_tab($raw)
{
    // done 은 closed 탭 이전의 주소다
    return in_array($raw, ['closed', 'done'], true) ? 'closed' : 'open';
}

/**
 * 시도 보기 화면 탭 값.
 * @param mixed $raw 주소의 tab 값
 * @param bool $running 시도가 실행 중인지
 * @return string 시도 보기 화면 탭
 */
function bcl_page_attempt_tab($raw, $running = false)
{
    if (is_string($raw) && isset(BCL_ATTEMPT_TABS[$raw])) return $raw;

    return $running ? 'live' : 'result';
}

/**
 * 작업 상태의 한글 이름.
 * @param string $state
 * @return string
 */
function bcl_page_job_state_label($state)
{
    $labels = ['open' => '진행 중', 'done' => '완료', 'failed' => '실패'];

    return $labels[$state] ?? $state;
}

/**
 * 시도 상태의 한글 이름.
 * @param string $status
 * @return string
 */
function bcl_page_status_label($status)
{
    $labels = ['pending' => '대기', 'running' => '실행 중', 'done' => '완료', 'removed' => '뺀 태스크', 'stopped_by_owner' => '주인 중지', 'lost' => '유실'];

    return $labels[$status] ?? $status;
}

/**
 * 봇 API 기록 결과의 한글 이름.
 * @param string $result
 * @return string
 */
function bcl_page_api_result_label($result)
{
    $labels = ['ok' => '허용', 'scope' => '묶음 없음', 'expired' => '만료'];

    return $labels[$result] ?? $result;
}

/**
 * 이 사용자가 작업의 봇 API 기록을 볼 수 있는지.
 * @param array $job 작업
 * @param string $email 포털 이메일
 * @param bool $is_admin 포털 관리자인지
 * @return bool
 */
function bcl_page_api_log_visible($job, $email, $is_admin)
{
    return $is_admin || strtolower($job['submitter']) === strtolower($email);
}

/**
 * 작업 봇 임시 토큰으로 온 요청의 최근 기록. 최신 줄이 먼저.
 * @param PDO $pdo
 * @param string $job_key
 * @return array[] ['created_at' => 서울 시각 문자열, 'method', 'path', 'scope', 'result']
 */
function bcl_page_api_log($pdo, $job_key)
{
    return array_map(fn($row) => [
        'created_at' => $row['created_at'],
        'method' => $row['method'],
        // 요청 주소에 토큰을 실어 보낸 요청도 화면에 토큰이 드러나지 않게 한다
        'path' => preg_replace('/iwk_[0-9a-f]+/i', 'iwk_***', $row['path']),
        'scope' => $row['scope'],
        'result' => $row['result'],
    ], portal_api_temp_token_log_list($pdo, bcl_bot_token_ref($job_key), BCL_API_LOG_LIMIT));
}

/**
 * unix 시각을 화면 표기로 바꾼다.
 * @param int|null $ts
 * @return string
 */
function bcl_page_time($ts)
{
    if ($ts === null) return '-';

    return (new DateTime('@' . $ts))->setTimezone(new DateTimeZone('Asia/Seoul'))->format('Y-m-d H:i:s');
}

/**
 * unix 시각을 '얼마 전' 표기로 바꾼다.
 * @param int|null $ts
 * @param int $now
 * @return string
 */
function bcl_page_ago($ts, $now)
{
    if ($ts === null) return '-';

    $seconds = $now - $ts;
    if ($seconds < 60) return '방금';
    if ($seconds < 3600) return intdiv($seconds, 60) . '분 전';
    if ($seconds < 86400) return intdiv($seconds, 3600) . '시간 전';

    return intdiv($seconds, 86400) . '일 전';
}

/**
 * 두 unix 시각 사이를 '몇 분 몇 초' 표기로 바꾼다.
 * @param int|null $from
 * @param int $to
 * @return string
 */
function bcl_page_duration($from, $to)
{
    if ($from === null) return '-';

    $seconds = max(0, $to - $from);
    if ($seconds < 60) return $seconds . '초';
    if ($seconds < 3600) return intdiv($seconds, 60) . '분 ' . ($seconds % 60) . '초';

    return intdiv($seconds, 3600) . '시간 ' . intdiv($seconds % 3600, 60) . '분';
}

/**
 * 태스크를 상태별로 센다.
 * @param array{state: string, ok: bool|null}[] $pieces
 * @return array{total: int, succeeded: int, failed: int, running: int}
 */
function bcl_page_piece_progress($pieces)
{
    $pieces = bcl_pieces_in_plan($pieces);
    $progress = ['total' => count($pieces), 'succeeded' => 0, 'failed' => 0, 'running' => 0];
    foreach ($pieces as $piece) {
        if ($piece['state'] === 'running') $progress['running']++;
        elseif ($piece['state'] === 'done') $progress[$piece['ok'] === false ? 'failed' : 'succeeded']++;
    }

    return $progress;
}

/**
 * 시도 키를 작업 번호와 태스크 이름으로 나눈다.
 * @param string $key
 * @return array{job_id: string, piece_id: string}|null
 */
function bcl_page_attempt_key($key)
{
    if (!is_string($key) || !preg_match('#^([^/]+)/([^/]+)/\d+$#D', $key, $m)) return null;

    return ['job_id' => $m[1], 'piece_id' => $m[2]];
}

/**
 * 클러스터 요약 숫자와 PC별 카드 데이터.
 * @param PDO $pdo
 * @param int $now
 * @return array{tiles: array{live_nodes: int, running_pieces: int, pending_pieces: int, open_jobs: int}, cards: array{node_id: string, account: string, addr: string, live: bool, leading: string[], pieces: array{job_id: string, piece_id: string}[], used_cpu: int, used_mem: int, last_seen: string, idle: bool}[]}
 */
function bcl_page_cluster($pdo, $now)
{
    $nodes = bcl_nodes_recent($pdo, $now);
    $count = bcl_pieces_count_open($pdo);

    $led = bcl_jobs_led_by_node($pdo, $now);
    $cards = [];
    foreach ($nodes as $node) {
        $pieces = $node['live'] ? array_values(array_filter(array_map('bcl_page_attempt_key', (array)$node['attempts']))) : [];
        $leading = $led[$node['node_id']] ?? [];
        $cards[] = [
            'node_id' => $node['node_id'],
            'account' => $node['account'],
            'addr' => $node['addr'],
            'live' => $node['live'],
            'leading' => $leading,
            'pieces' => $pieces,
            'used_cpu' => (int)round(100 - $node['free_cpu']),
            'used_mem' => (int)round(100 - $node['free_mem']),
            'last_seen' => bcl_page_time($node['last_seen']),
            'idle' => $node['live'] && !$pieces && !$leading,
        ];
    }

    return [
        'tiles' => [
            'live_nodes' => count(array_filter(array_column($nodes, 'live'))),
            'running_pieces' => $count['running'],
            'pending_pieces' => $count['pending'],
            'open_jobs' => $count['open_jobs'],
        ],
        'cards' => $cards,
    ];
}

/**
 * 사용률의 부하 단계.
 * @param int $used 사용 퍼센트
 * @return string lo·mid·hi
 */
function bcl_page_load_level($used)
{
    if ($used >= 85) return 'hi';
    if ($used >= 60) return 'mid';

    return 'lo';
}

/**
 * 마스킹한 횟수를 화면 문구로 바꾼다.
 * @param array|stdClass|null $redactions 종류별 횟수
 * @return string
 */
function bcl_page_redactions($redactions)
{
    $counts = (array)$redactions;
    if (!$counts) return '마스킹 없음';

    return implode(', ', array_map(fn($kind, $n) => "{$kind} {$n}", array_keys($counts), $counts));
}

/**
 * 작업을 등록한다.
 * @param PDO $pdo
 * @param string $submitter 로그인 사용자 이메일
 * @param array $input title, repos(줄마다 하나, 생략 가능), instructions, model·effort(생략 가능)
 * @return array ['job_key' => string|null, 'errors' => string[]]
 */
function bcl_page_submit($pdo, $submitter, $input)
{
    $title = trim((string)($input['title'] ?? ''));
    $instructions = trim((string)($input['instructions'] ?? ''));
    $repos = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)($input['repos'] ?? '')))));
    $model = $input['model'] ?? BCL_MODEL_DEFAULT;
    $effort = $input['effort'] ?? BCL_EFFORT_DEFAULT;

    $errors = [];
    if ($title === '') $errors[] = '제목을 입력하세요.';
    if ($instructions === '') $errors[] = '지시를 입력하세요.';
    if (!in_array($model, [BCL_AUTO, ...BCL_MODELS], true)) $errors[] = '모델을 목록에서 고르세요.';
    if (!in_array($effort, [BCL_AUTO, ...BCL_EFFORTS], true)) $errors[] = '추론 깊이를 목록에서 고르세요.';
    if ($errors) return ['job_key' => null, 'errors' => $errors];

    return ['job_key' => bcl_job_create($pdo, $title, $submitter, $repos, $instructions, $model, $effort), 'errors' => []];
}

/**
 * 목표값의 화면 이름.
 * @param string $value
 * @return string
 */
function bcl_page_target_label($value)
{
    return $value === BCL_AUTO ? '자동' : $value;
}

/**
 * 태스크의 목표 모델·추론 깊이.
 * @param array{model: string, effort: string} $job
 * @param array{model: string|null, effort: string|null} $piece
 * @return array{model: string, effort: string}
 */
function bcl_page_piece_target($job, $piece)
{
    return [
        'model' => $job['model'] === BCL_AUTO ? $piece['model'] ?? BCL_AUTO : $job['model'],
        'effort' => $job['effort'] === BCL_AUTO ? $piece['effort'] ?? BCL_AUTO : $job['effort'],
    ];
}

/**
 * 시도가 실제로 쓴 모델·추론 깊이가 목표보다 낮은지.
 * @param array{model: string, effort: string} $target
 * @param array $attempt model_used, effort_used
 * @return bool
 */
function bcl_page_lowered($target, $attempt)
{
    if ($attempt['model_used'] === null || $attempt['effort_used'] === null) return false;

    return array_search($attempt['model_used'], BCL_MODELS, true) < array_search($target['model'], BCL_MODELS, true)
        || array_search($attempt['effort_used'], BCL_EFFORTS, true) < array_search($target['effort'], BCL_EFFORTS, true);
}

/**
 * 탭에 맞는 작업 목록. 등록·완료 시각을 더한다.
 * @param PDO $pdo
 * @param string $state 목록 탭
 * @return array[]
 */
function bcl_page_jobs($pdo, $state)
{
    $jobs = bcl_jobs_list($pdo, $state);
    $times = bcl_page_job_times($pdo, array_column($jobs, 'job_id'));

    return array_map(fn($job) => $job + ($times[$job['job_id']] ?? ['created_at' => null, 'finished_at' => null]), $jobs);
}

/**
 * 상세 화면용 작업 하나.
 * @param PDO $pdo
 * @param string $job_key
 * @param string|null $files_dir 시도 결과 폴더
 * @return array|null
 */
function bcl_page_job($pdo, $job_key, $files_dir = null)
{
    $job = bcl_job_get($pdo, $job_key);
    if (!$job) return null;

    $st = $pdo->prepare("SELECT a.id, p.piece_key, a.attempt_no, a.token_user, a.result_path, a.patch_path, a.log_path
                         FROM bcl_attempts a JOIN bcl_pieces p ON p.id = a.piece_id JOIN bcl_jobs j ON j.id = p.job_id
                         WHERE j.job_key = ?");
    $st->execute([$job_key]);
    $extra = [];
    foreach ($st->fetchAll() as $row) {
        $extra[$row['piece_key']][(int)$row['attempt_no']] = $row;
    }

    return bcl_page_job_merge($job, $extra, bcl_page_job_times($pdo, [$job_key]), $files_dir);
}

/**
 * 작업에 시도별 추가 정보와 시각을 합친다. 추가 정보가 빠진 시도·작업은 빈 값으로 둔다.
 * @param array $job bcl_job_get 결과
 * @param array[] $extra piece_key => attempt_no => bcl_attempts 행(id, token_user, *_path)
 * @param array[] $times job_key => 시각
 * @param string|null $files_dir 시도 결과 폴더
 * @return array
 */
function bcl_page_job_merge($job, $extra, $times, $files_dir = null)
{
    $base = realpath($files_dir ?? bcl_files_dir());

    foreach ($job['pieces'] as &$piece) {
        foreach ($piece['attempts'] as &$attempt) {
            $row = $extra[$piece['piece_id']][$attempt['attempt_no']] ?? null;
            $attempt['attempt_id'] = $row ? (int)$row['id'] : null;
            $attempt['token_user'] = $row['token_user'] ?? '';
            $attempt['files'] = [];
            foreach (BCL_DOWNLOAD_KINDS as $kind => $spec) {
                if ($row && bcl_files_safe_path($row[$spec['column']], $base) !== null) $attempt['files'][] = $kind;
            }
        }
        unset($attempt);
    }
    unset($piece);

    return $job + ($times[$job['job_id']] ?? ['created_at' => null, 'finished_at' => null]);
}

/**
 * 작업별 등록·완료 시각.
 * @param PDO $pdo
 * @param string[] $job_keys
 * @return array[] job_key => ['created_at' => int, 'finished_at' => int|null]
 */
function bcl_page_job_times($pdo, $job_keys)
{
    if (!$job_keys) return [];

    $in = implode(',', array_fill(0, count($job_keys), '?'));
    $st = $pdo->prepare("SELECT job_key, created_at, finished_at FROM bcl_jobs WHERE job_key IN ({$in})");
    $st->execute(array_values($job_keys));
    $times = [];
    foreach ($st->fetchAll() as $row) {
        $times[$row['job_key']] = [
            'created_at' => (int)$row['created_at'],
            'finished_at' => $row['finished_at'] === null ? null : (int)$row['finished_at'],
        ];
    }

    return $times;
}

/**
 * 내려받아도 되는 파일의 실제 경로.
 * @param PDO $pdo
 * @param int $attempt_id bcl_attempts.id
 * @param string $kind result|patch|log
 * @param string|null $files_dir 시도 결과 폴더
 * @return string|null 실제 경로
 */
function bcl_page_download_path($pdo, $attempt_id, $kind, $files_dir = null)
{
    if (!isset(BCL_DOWNLOAD_KINDS[$kind])) return null;

    $column = BCL_DOWNLOAD_KINDS[$kind]['column'];
    $st = $pdo->prepare("SELECT {$column} FROM bcl_attempts WHERE id = ?");
    $st->execute([$attempt_id]);
    $stored = $st->fetchColumn();
    if (!$stored) return null;

    return bcl_files_safe_path($stored, realpath($files_dir ?? bcl_files_dir()));
}

/**
 * 내려받을 때 쓰는 파일 이름.
 * @param PDO $pdo
 * @param int $attempt_id bcl_attempts.id
 * @param string $kind result|patch|log
 * @return string|null 알 수 없는 시도·종류면 null
 */
function bcl_page_download_name($pdo, $attempt_id, $kind)
{
    if (!isset(BCL_DOWNLOAD_KINDS[$kind])) return null;

    $st = $pdo->prepare("SELECT j.job_key, p.piece_key, a.attempt_no
                         FROM bcl_attempts a JOIN bcl_pieces p ON p.id = a.piece_id JOIN bcl_jobs j ON j.id = p.job_id
                         WHERE a.id = ?");
    $st->execute([$attempt_id]);
    $row = $st->fetch();
    if (!$row) return null;

    $stem = preg_replace('/[^A-Za-z0-9._-]/', '_', "{$row['job_key']}-{$row['piece_key']}-{$row['attempt_no']}");

    return $stem . '.' . BCL_DOWNLOAD_KINDS[$kind]['ext'];
}

/**
 * 파일 내용을 화면에 보일 만큼 읽는다.
 * @param string $path
 * @param int $max 최대 바이트
 * @return array ['text' => string, 'cut' => bool]
 */
function bcl_page_read_text($path, $max = BCL_VIEW_MAX_BYTES)
{
    $bytes = (string)@file_get_contents($path, false, null, 0, $max + 1);
    if (strlen($bytes) <= $max) return ['text' => $bytes, 'cut' => false];

    return ['text' => mb_strcut($bytes, 0, $max, 'UTF-8'), 'cut' => true];
}

/**
 * 대화 기록 JSON 을 문답 목록으로 바꾼다.
 * @param string $json JSON 문자열
 * @return array[]|null ['t' => int|null, 'from' => string, 'to' => string, 'text' => string] 목록, 읽을 수 없으면 null
 */
function bcl_page_conversation($json)
{
    $entries = json_decode($json, true);
    if (!is_array($entries) || !array_is_list($entries)) return null;

    $messages = [];
    foreach ($entries as $entry) {
        if (!is_array($entry) || !is_string($entry['text'] ?? null)) continue;
        $messages[] = [
            't' => is_numeric($entry['t'] ?? null) ? (int)$entry['t'] : null,
            'from' => (string)($entry['from'] ?? ''),
            'to' => (string)($entry['to'] ?? ''),
            'text' => $entry['text'],
        ];
    }

    return $messages;
}

/**
 * 대화 기록을 리더와 문답과 서버 명령으로 나눈다.
 * @param array{t: int|null, from: string, to: string, text: string}[] $messages
 * @return array{chat: array{t: int|null, from: string, to: string, text: string}[], remote: array{t: int|null, target: string, command: string, outcome: string}[]}
 */
function bcl_page_split_conversation($messages)
{
    $split = ['chat' => [], 'remote' => []];
    foreach ($messages as $message) {
        if (!str_starts_with($message['to'], 'remote:')) {
            $split['chat'][] = $message;
            continue;
        }
        $lines = explode("\n", $message['text']);
        $outcome = array_pop($lines);
        $split['remote'][] = [
            't' => $message['t'],
            'target' => substr($message['to'], 7),
            'command' => preg_replace('/^\$ /', '', implode("\n", $lines)),
            'outcome' => $outcome,
        ];
    }

    return $split;
}

/**
 * 패치를 줄마다 종류를 붙여 나눈다.
 * @param string $patch unified diff
 * @return array[] ['kind' => file|hunk|add|del|ctx, 'text' => string] 목록
 */
function bcl_page_patch_lines($patch)
{
    if ($patch === '') return [];

    $lines = [];
    foreach (explode("\n", rtrim(str_replace("\r\n", "\n", $patch), "\n")) as $line) {
        if (preg_match('/^(diff |index |--- |\+\+\+ )/', $line)) $kind = 'file';
        elseif (str_starts_with($line, '@@')) $kind = 'hunk';
        elseif (str_starts_with($line, '+')) $kind = 'add';
        elseif (str_starts_with($line, '-')) $kind = 'del';
        else $kind = 'ctx';
        $lines[] = ['kind' => $kind, 'text' => $line];
    }

    return $lines;
}

/**
 * 시도 하나의 정보와 결과·패치·대화 기록 내용.
 * @param PDO $pdo
 * @param int $attempt_id bcl_attempts.id
 * @param string|null $files_dir 시도 결과 폴더
 * @return array|null 시도가 없으면 null
 */
function bcl_page_attempt($pdo, $attempt_id, $files_dir = null)
{
    $st = $pdo->prepare("SELECT a.id, j.job_key, j.title, p.piece_key, a.attempt_no, a.node_id, a.account, a.status,
                                a.model_used, a.effort_used, a.started, a.ended, a.closed_by, a.redactions, a.result_path, a.patch_path, a.log_path
                         FROM bcl_attempts a JOIN bcl_pieces p ON p.id = a.piece_id JOIN bcl_jobs j ON j.id = p.job_id
                         WHERE a.id = ?");
    $st->execute([$attempt_id]);
    $row = $st->fetch();
    if (!$row) return null;

    $attempt = [
        'attempt_id' => (int)$row['id'],
        'job_id' => $row['job_key'],
        'job_title' => $row['title'],
        'piece_id' => $row['piece_key'],
        'attempt_no' => (int)$row['attempt_no'],
        'node_id' => $row['node_id'],
        'account' => $row['account'],
        'status' => $row['status'],
        'model_used' => $row['model_used'],
        'effort_used' => $row['effort_used'],
        'started' => (int)$row['started'],
        'ended' => $row['ended'] === null ? null : (int)$row['ended'],
        'closed_by' => $row['closed_by'],
        'redactions' => json_decode((string)$row['redactions'], true) ?: [],
        'files' => [],
    ];
    $base = realpath($files_dir ?? bcl_files_dir());
    foreach (BCL_DOWNLOAD_KINDS as $kind => $spec) {
        $path = bcl_files_safe_path($row[$spec['column']], $base);
        if ($path !== null) $attempt['files'][] = $kind;
        $attempt[$kind] = $path === null ? null : bcl_page_read_text($path);
    }

    return $attempt;
}

/**
 * 작업에서 지금 실행 중인 시도.
 * @param array $job bcl_page_job 결과
 * @return array{piece_id: string, node_id: string, attempt_id: int}[]
 */
function bcl_page_running_attempts($job)
{
    $running = [];
    foreach ($job['pieces'] as $piece) {
        foreach ($piece['attempts'] as $attempt) {
            if ($attempt['status'] === 'running' && $attempt['attempt_id'] !== null) {
                $running[] = ['piece_id' => $piece['piece_id'], 'node_id' => $attempt['node_id'], 'attempt_id' => $attempt['attempt_id']];
            }
        }
    }

    return $running;
}

/**
 * 노드가 쓴 글을 마크다운 원문으로 바꾼다.
 * @param string $text
 * @return string
 */
function bcl_page_md_src($text)
{
    return preg_replace('/^\[([^\]\n]+)\](?!\()[ \t]*\n?/m', "#### $1\n", $text);
}

/**
 * 작업의 진행 상태가 바뀌면 달라지는 값.
 * @param array $job bcl_page_job 결과
 * @return string
 */
function bcl_page_job_sig($job)
{
    $pieces = array_map(fn($piece) => [$piece['piece_id'], $piece['state'], $piece['ok'], array_column($piece['attempts'], 'status')], $job['pieces']);

    return md5(json_encode([$job['state'], $job['leader'], $pieces]));
}

/**
 * 시도의 실시간 출력에서 $from 바이트 뒤쪽.
 * @param PDO $pdo
 * @param int $attempt_id bcl_attempts.id
 * @param int $from 이미 받은 바이트 수
 * @param string|null $files_dir 시도 결과 폴더
 * @return array{text: string, next: int, running: bool}|null 시도가 없으면 null
 */
function bcl_page_live($pdo, $attempt_id, $from, $files_dir = null)
{
    $st = $pdo->prepare("SELECT j.job_key, p.piece_key, a.attempt_no, a.status
                         FROM bcl_attempts a JOIN bcl_pieces p ON p.id = a.piece_id JOIN bcl_jobs j ON j.id = p.job_id
                         WHERE a.id = ?");
    $st->execute([$attempt_id]);
    $row = $st->fetch();
    if (!$row) return null;

    $path = bcl_files_live_path($files_dir ?? bcl_files_dir(), $row['job_key'], $row['piece_key'], (int)$row['attempt_no']);
    $from = max(0, min($from, bcl_files_live_size($path)));
    $text = is_file($path) ? (string)@file_get_contents($path, false, null, $from) : '';

    return ['text' => mb_scrub($text, 'UTF-8'), 'next' => $from + strlen($text), 'running' => $row['status'] === 'running'];
}

/**
 * 태스크의 성공·실패 글.
 * @param array{state: string, ok: bool|null} $piece
 * @return string
 */
function bcl_page_piece_ok_label($piece)
{
    if ($piece['state'] !== 'done' || $piece['ok'] === null) return '';

    return $piece['ok'] ? '성공' : '실패';
}

/**
 * 태스크 그래프 데이터를 화면에 싣는 JSON 글로 바꾼다.
 * @param array{layout: array, pieces: array[]} $graph
 * @return string
 */
function bcl_page_graph_json($graph)
{
    return json_encode($graph, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * 작업 상세의 태스크 그래프 데이터.
 * @param array{state: string, pieces: array[]} $job
 * @param string|null $files_dir 시도 결과 폴더
 * @return array{layout: array, pieces: array[]}|null
 */
function bcl_page_job_graph($job, $files_dir = null)
{
    $pieces = bcl_pieces_in_plan($job['pieces']);
    if (count($pieces) <= 1) return null;

    $base = realpath($files_dir ?? bcl_files_dir());
    $states = [];
    foreach ($pieces as $piece) {
        $states[$piece['piece_id']] = bcl_graph_state($piece, $pieces, $job['state']);
    }

    $nodes = [];
    foreach ($pieces as $piece) {
        $id = $piece['piece_id'];
        $state = $states[$id];
        $last = $piece['attempts'] ? end($piece['attempts']) : null;
        $current = in_array($state, ['running', 'succeeded', 'failed'], true) ? $last : null;
        $ended = $current && $current['ended'] !== null;
        $done = array_values(array_filter($piece['attempts'], fn($attempt) => $attempt['status'] === 'done'));
        $shown = $done ? end($done) : $last;
        $result = ['text' => '', 'cut' => false];
        $path = $shown ? bcl_files_safe_path($shown['result_path'], $base) : null;
        if ($path !== null) $result = bcl_page_read_text($path, BCL_GRAPH_RESULT_BYTES);

        $nodes[] = [
            'id' => $id,
            'state' => $state,
            'label' => BCL_GRAPH_LABELS[$state],
            'waits' => $state === 'blocked'
                ? array_values(array_filter($piece['after'], fn($name) => isset($states[$name]) && $states[$name] !== 'succeeded'))
                : [],
            'pc' => $current['node_id'] ?? '',
            'attempts' => count($piece['attempts']),
            'started' => $current ? bcl_page_time($current['started']) : '',
            'ended' => $ended ? bcl_page_time($current['ended']) : '',
            'seconds' => $ended ? $current['ended'] - $current['started'] : null,
            'after' => $piece['after'],
            'result' => bcl_page_md_src($result['text']),
            'result_more' => $result['cut'],
            'attempt_url' => isset($shown['attempt_id']) ? 'attempt.php?id=' . (int)$shown['attempt_id'] : '',
        ];
    }

    return ['layout' => bcl_graph_layout($pieces), 'pieces' => $nodes];
}
