<?php

/**
 * @param array $ctx
 * @param array $req
 * @return array
 */
function schooltodo_route_sheets($ctx, $req) {
    $method = $req['method'];
    $seg = $req['seg'];
    $id = isset($seg[1]) ? (int)$seg[1] : null;

    if ($id === null) {
        if ($method === 'GET') return schooltodo_json(schooltodo_sheets_all($ctx, !empty($req['query']['all'])));
        if ($method === 'POST') return schooltodo_json(schooltodo_sheet_create($ctx, $req['body']), 201);
        throw new SchooltodoError('없는 API 입니다', 404);
    }
    if ($id <= 0) throw new SchooltodoError('없는 API 입니다', 404);

    if (($seg[2] ?? '') === 'cells' && !isset($seg[3]) && $method === 'PUT') {
        return schooltodo_json(schooltodo_cells_fill($ctx, $id, $req['body']));
    }
    if (($seg[2] ?? '') === 'cells' && isset($seg[3]) && ($seg[4] ?? '') === 'history' && !isset($seg[5]) && $method === 'GET') {
        return schooltodo_json(schooltodo_cell_history($ctx, $id, (int)$seg[3]));
    }
    if (($seg[2] ?? '') === 'status' && !isset($seg[3]) && $method === 'PUT') {
        return schooltodo_json(schooltodo_status_change($ctx, $id, $req['body']));
    }
    if (($seg[2] ?? '') === 'favorite' && !isset($seg[3]) && $method === 'PUT') {
        return schooltodo_json(schooltodo_favorite_set($ctx, $id, $req['body']));
    }
    if (($seg[2] ?? '') === 'versions' && !isset($seg[3]) && $method === 'GET') {
        $status = isset($req['query']['status']) ? schooltodo_want_status_any($req['query']['status']) : null;
        $ver = isset($req['query']['ver']) ? schooltodo_want_text($req['query']['ver'], 'ver', 20) : null;
        return schooltodo_json(schooltodo_sheet_by_version($ctx, $id, $status, $ver === '' ? null : $ver));
    }
    if (isset($seg[2])) throw new SchooltodoError('없는 API 입니다', 404);

    if ($method === 'GET') {
        $status = isset($req['query']['status']) ? schooltodo_want_text($req['query']['status'], 'status', 20) : null;
        return schooltodo_json(schooltodo_sheet_detail($ctx, $id, $status, $req['query']['sort'] ?? null));
    }
    if ($method === 'PUT') return schooltodo_json(schooltodo_sheet_update($ctx, $id, $req['body']));
    if ($method === 'DELETE') {
        schooltodo_sheet_delete($ctx, $id);
        return schooltodo_json(['ok' => true]);
    }
    throw new SchooltodoError('없는 API 입니다', 404);
}
