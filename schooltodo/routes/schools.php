<?php

/**
 * @param array $ctx
 * @param array{method: string, seg: string[], body: array<string, mixed>, query: array<string, mixed>} $req
 * @return array{status: int, data: mixed}
 */
function schooltodo_route_schools($ctx, $req) {
    $seg = $req['seg'];
    if ($req['method'] !== 'GET' || isset($seg[2])) throw new SchooltodoError('없는 API 입니다', 404);
    $withArchived = !empty($req['query']['all']);

    if (!isset($seg[1])) return schooltodo_json(schooltodo_schools_list($ctx, $withArchived));
    $id = (int)$seg[1];
    if ($id <= 0) throw new SchooltodoError('없는 API 입니다', 404);
    return schooltodo_json(schooltodo_school_sheets($ctx, $id, $withArchived));
}
