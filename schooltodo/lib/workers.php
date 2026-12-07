<?php

const SCHOOLTODO_WORKER_ATTEMPTS_MAX = 5;
const SCHOOLTODO_WORKER_BATCH = 50;
const SCHOOLTODO_WORKER_KEEP_DAYS = 30;
const SCHOOLTODO_WORKER_TIMEOUT_S = 120;
const SCHOOLTODO_WORKER_TOKEN_GRACE_S = 30;

/**
 * @param string $file
 * @return array{name: string, script: string, on?: array{sheets: string[], status?: string}, every_minutes?: int}[]
 */
function schooltodo_workers_load($file) {
    $workers = json_decode(file_get_contents($file), true);
    if (!is_array($workers)) throw new RuntimeException("워커 목록을 읽을 수 없습니다 ({$file})");
    return $workers;
}

/**
 * @param string $name
 * @return string 워커가 바꾼 칸의 updated_by
 */
function schooltodo_worker_by($name) {
    return "worker:{$name}";
}

/**
 * @param array{name: string, on?: array{sheets: string[], status?: string}} $worker
 * @param array{id: int, title: string} $sheet
 * @param array{old_status: string, old_note: string, status: string, note: string} $change
 * @param string $by
 * @return bool
 */
function schooltodo_worker_wants($worker, $sheet, $change, $by) {
    $on = $worker['on'] ?? null;
    if (!$on || !in_array($sheet['title'], $on['sheets'], true)) return false;
    // 자기가 바꾼 칸에 다시 불리면 끝없이 돈다
    if ($by === schooltodo_worker_by($worker['name'])) return false;
    if (!isset($on['status'])) return true;
    return $change['status'] === $on['status'] && $change['old_status'] !== $on['status'];
}

/**
 * @param PDO $pdo
 * @param array{name: string, on?: array{sheets: string[], status?: string}}[] $workers
 * @param array{id: int, title: string} $sheet
 * @param int $schoolId
 * @param array{old_status: string, old_note: string, status: string, note: string} $change
 * @param string $by
 * @param string $now
 */
function schooltodo_worker_enqueue($pdo, $workers, $sheet, $schoolId, $change, $by, $now) {
    $insert = $pdo->prepare("INSERT INTO schooltodo_worker_jobs (`worker`, `sheet_id`, `school_id`, `old_status`, `old_note`, `status`, `note`, `changed_by`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    foreach ($workers as $worker) {
        if (!schooltodo_worker_wants($worker, $sheet, $change, $by)) continue;
        $insert->execute([$worker['name'], $sheet['id'], $schoolId, $change['old_status'], $change['old_note'], $change['status'], $change['note'], $by, $now]);
    }
}

/**
 * @param PDO $pdo
 * @param array{name: string, every_minutes?: int}[] $workers
 * @param string $now
 */
function schooltodo_workers_schedule($pdo, $workers, $now) {
    $last = $pdo->prepare("SELECT MAX(created_at) FROM schooltodo_worker_jobs WHERE worker = ? AND sheet_id = 0");
    $insert = $pdo->prepare("INSERT INTO schooltodo_worker_jobs (`worker`, `created_at`) VALUES (?, ?)");
    foreach ($workers as $worker) {
        if (!isset($worker['every_minutes'])) continue;
        $last->execute([$worker['name']]);
        $at = $last->fetchColumn();
        if ($at && strtotime($now) - strtotime($at) < $worker['every_minutes'] * 60) continue;
        $insert->execute([$worker['name'], $now]);
    }
}

/**
 * @param string $key
 * @param string $name
 * @param int $expires
 * @return string
 */
function schooltodo_worker_token($key, $name, $expires) {
    $body = $expires . '_' . bin2hex($name);
    return "stw_{$body}_" . hash_hmac('sha256', $body, $key);
}

/**
 * @param string $key
 * @param string $token
 * @param int $now
 * @return array{id: int, email: string, name: string, color: string, admin: bool}|null
 */
function schooltodo_worker_identity($key, $token, $now) {
    if ($key === '' || !preg_match('/^stw_(\d+)_([0-9a-f]+)_([0-9a-f]{64})$/', $token, $m)
        || !hash_equals(hash_hmac('sha256', "{$m[1]}_{$m[2]}", $key), $m[3]) || (int)$m[1] < $now) return null;
    return ['id' => 0, 'email' => '', 'name' => schooltodo_worker_by(hex2bin($m[2])), 'color' => '', 'admin' => true];
}

/**
 * @param PDO $pdo
 * @param array{key: string, api_url: string} $config
 * @param array{name: string} $worker
 * @param array{sheet_id: int, school_id: int, old_status: string, old_note: string, status: string, note: string, changed_by: string, created_at: string} $job
 * @param string $now
 * @return array{trigger: string, change?: array<string, mixed>, api: array{url: string, token: string}}
 */
function schooltodo_worker_input($pdo, $config, $worker, $job, $now) {
    $input = ['trigger' => 'schedule'];
    if ((int)$job['sheet_id'] > 0) {
        $st = $pdo->prepare("SELECT title FROM schooltodo_sheets WHERE id = ?");
        $st->execute([$job['sheet_id']]);
        $title = $st->fetchColumn();
        if ($title === false) throw new RuntimeException("없는 시트입니다 (id {$job['sheet_id']})");

        $st = $pdo->prepare("SELECT id AS school_id, name, ver, dev, ops FROM schools WHERE id = ?");
        $st->execute([$job['school_id']]);
        $school = $st->fetch();
        if (!$school) throw new RuntimeException("없는 대학입니다 (school_id {$job['school_id']})");

        $input = ['trigger' => 'change', 'change' => [
            'sheet_id' => (int)$job['sheet_id'],
            'sheet' => $title,
            'school' => ['school_id' => (int)$school['school_id']] + $school,
            'old_status' => $job['old_status'],
            'old_note' => $job['old_note'],
            'status' => $job['status'],
            'note' => $job['note'],
            'by' => $job['changed_by'],
            'at' => $job['created_at'],
        ]];
    }

    $expires = strtotime($now) + SCHOOLTODO_WORKER_TIMEOUT_S + SCHOOLTODO_WORKER_TOKEN_GRACE_S;
    return $input + ['api' => ['url' => $config['api_url'], 'token' => schooltodo_worker_token($config['key'], $worker['name'], $expires)]];
}

/**
 * @param array $ctx
 * @param callable $exec 워커와 입력을 받아 워커를 실행한다
 * @param string $now
 * @return array{done: int, pending: int, failed: int} 이번에 돌린 일감의 결과별 수
 */
function schooltodo_workers_tick($ctx, $exec, $now) {
    $pdo = $ctx['pdo'];
    $workers = array_column($ctx['config']['workers'], null, 'name');

    $pdo->prepare("DELETE FROM schooltodo_worker_jobs WHERE state = 'done' AND created_at < ?")
        ->execute([date('Y-m-d H:i:s', strtotime($now) - SCHOOLTODO_WORKER_KEEP_DAYS * 86400)]);
    schooltodo_workers_schedule($pdo, $workers, $now);

    $jobs = $pdo->query("SELECT * FROM schooltodo_worker_jobs WHERE state = 'pending' ORDER BY id LIMIT " . SCHOOLTODO_WORKER_BATCH)->fetchAll();
    $update = $pdo->prepare("UPDATE schooltodo_worker_jobs SET `state` = ?, `attempts` = `attempts` + 1, `error` = ?, `ran_at` = ? WHERE id = ?");
    $counts = ['done' => 0, 'pending' => 0, 'failed' => 0];
    foreach ($jobs as $job) {
        $state = 'done';
        $error = '';
        try {
            $worker = $workers[$job['worker']] ?? null;
            if (!$worker) throw new RuntimeException("없는 워커입니다 ({$job['worker']})");
            $exec($worker, schooltodo_worker_input($pdo, $ctx['config'], $worker, $job, $now));
        } catch (Throwable $e) {
            $state = (int)$job['attempts'] + 1 >= SCHOOLTODO_WORKER_ATTEMPTS_MAX ? 'failed' : 'pending';
            $error = mb_substr($e->getMessage(), 0, 2000);
        }
        $update->execute([$state, $error, $now, $job['id']]);
        $counts[$state]++;
    }
    return $counts;
}

/**
 * @param string $python
 * @param string $dir 워커 스크립트 폴더
 * @param array{script: string} $worker
 * @param array<string, mixed> $input
 */
function schooltodo_worker_exec($python, $dir, $worker, $input) {
    $stderr = tmpfile();
    $proc = proc_open(
        ['timeout', (string)SCHOOLTODO_WORKER_TIMEOUT_S, $python, $dir . '/' . $worker['script']],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => $stderr],
        $pipes,
        $dir
    );
    if (!$proc) throw new RuntimeException("워커를 실행하지 못했습니다 ({$worker['script']})");

    fwrite($pipes[0], json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fclose($pipes[0]);
    $code = proc_close($proc);
    if ($code === 0) return;

    rewind($stderr);
    throw new RuntimeException("종료코드 {$code}: " . trim(stream_get_contents($stderr)));
}
