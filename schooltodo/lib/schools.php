<?php

/**
 * 대학 목록. 대학마다 시트별 상태와 완료·대상 시트 수가 들어 있다.
 * @param array{config: array<string, mixed>, pdo: PDO, identity: array<string, mixed>|null} $ctx
 * @param bool $withArchived
 * @return array{school_id: int, name: string, code: string, ver: string, vpn: string, total: int, done: int, excluded: int, target: int, sheets: array{id: int, status: string, done: bool, note: string}[]}[]
 */
function schooltodo_schools_list($ctx, $withArchived) {
    $pdo = $ctx['pdo'];
    $sheets = schooltodo_sheets_visible($ctx, $withArchived);
    $envs = schooltodo_school_envs($pdo);
    $access = schooltodo_school_access($pdo);
    $cells = [];
    foreach ($pdo->query("SELECT sheet_id, school_id, `status`, note FROM schooltodo_cells") as $r) {
        $cells[(int)$r['school_id']][(int)$r['sheet_id']] = $r;
    }

    $out = [];
    foreach ($pdo->query("SELECT id, name, ver, dev, created_at FROM schools WHERE active = 1 ORDER BY name, ver, id") as $s) {
        $id = (int)$s['id'];
        $rows = [];
        foreach ($sheets as $sheet) {
            $cell = $cells[$id][(int)$sheet['id']] ?? null;
            $row = schooltodo_stage_row(schooltodo_stages($sheet), $envs[$id], $cell['status'] ?? schooltodo_status_unset($sheet, (string)$s['created_at']));
            $rows[] = ['id' => (int)$sheet['id'], 'status' => $row['status'], 'done' => $row['done'], 'note' => (string)($cell['note'] ?? '')];
        }
        $out[] = schooltodo_school_out($s, $access[$id] ?? null) + schooltodo_school_counts($rows) + ['sheets' => $rows];
    }
    return $out;
}

/**
 * 한 대학의 시트별 상태.
 * @param array{config: array<string, mixed>, pdo: PDO, identity: array<string, mixed>|null} $ctx
 * @param int $schoolId
 * @param bool $withArchived
 * @return array{school_id: int, name: string, code: string, ver: string, vpn: string, total: int, done: int, excluded: int, target: int, sheets: array{id: int, title: string, visibility: string, archived_at: string, favorite: bool, status: string, stages: string[], done: bool, note: string, updated_by: string, updated_at: string}[]}
 */
function schooltodo_school_sheets($ctx, $schoolId, $withArchived) {
    $pdo = $ctx['pdo'];
    $schoolId = schooltodo_school_resolve($pdo, ['school_id' => $schoolId]);
    $st = $pdo->prepare("SELECT id, name, ver, dev, ops, created_at FROM schools WHERE id = ?");
    $st->execute([$schoolId]);
    $school = $st->fetch();
    $access = schooltodo_school_access($pdo)[$schoolId] ?? null;
    $env = schooltodo_school_env($school, $access ?? []);

    $st = $pdo->prepare("SELECT sheet_id, `status`, note, updated_by, updated_at FROM schooltodo_cells WHERE school_id = ?");
    $st->execute([$schoolId]);
    $cells = [];
    foreach ($st as $r) $cells[(int)$r['sheet_id']] = $r;

    $favorites = schooltodo_favorite_ids($pdo, schooltodo_my_id($ctx['identity']));
    $rows = [];
    foreach (schooltodo_sheets_visible($ctx, $withArchived) as $sheet) {
        $cell = $cells[(int)$sheet['id']] ?? null;
        $rows[] = [
            'id' => (int)$sheet['id'],
            'title' => (string)$sheet['title'],
            'visibility' => (string)$sheet['visibility'],
            'archived_at' => (string)($sheet['archived_at'] ?? ''),
            'favorite' => in_array((int)$sheet['id'], $favorites, true),
        ] + schooltodo_stage_row(schooltodo_stages($sheet), $env, $cell['status'] ?? schooltodo_status_unset($sheet, (string)$school['created_at'])) + [
            'note' => (string)($cell['note'] ?? ''),
            'updated_by' => (string)($cell['updated_by'] ?? ''),
            'updated_at' => (string)($cell['updated_at'] ?? ''),
        ];
    }
    return schooltodo_school_out($school, $access) + schooltodo_school_counts($rows) + ['sheets' => $rows];
}

/**
 * @param array{id: string, name: string, ver: string, dev: string} $school schools 행
 * @param array{vpn: string[], repo: string}|null $access 그 대학의 EnvHub 접속 정보
 * @return array{school_id: int, name: string, code: string, ver: string, vpn: string}
 */
function schooltodo_school_out($school, $access) {
    $access ??= ['vpn' => [], 'repo' => ''];
    $vpn = $access['vpn'];
    sort($vpn);
    return [
        'school_id' => (int)$school['id'],
        'name' => (string)$school['name'],
        'code' => schooltodo_school_code($access['repo'], (string)$school['dev']),
        'ver' => (string)$school['ver'],
        'vpn' => implode(', ', array_unique($vpn)),
    ];
}

/**
 * @param array{status: string, done: bool}[] $rows
 * @return array{total: int, done: int, excluded: int, target: int}
 */
function schooltodo_school_counts($rows) {
    $excluded = count(array_filter($rows, fn($r) => $r['status'] === SCHOOLTODO_STATUS_EXCLUDED));
    return [
        'total' => count($rows),
        'done' => count(array_filter($rows, fn($r) => $r['done'])),
        'excluded' => $excluded,
        'target' => count($rows) - $excluded,
    ];
}
