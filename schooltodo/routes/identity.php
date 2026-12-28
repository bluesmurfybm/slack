<?php

/**
 * @param array $ctx
 * @return array
 */
function schooltodo_route_whoami($ctx) {
    $identity = $ctx['identity'];

    return schooltodo_json([
        'email' => $identity['email'] ?? null,
        'name' => $identity['name'] ?? null,
        'statuses' => SCHOOLTODO_STATUSES,
        'portal_url' => $ctx['config']['portal_url'],
    ]);
}

/**
 * @param array $ctx
 * @param array $req
 * @return array
 */
function schooltodo_route_members($ctx, $req) {
    if ($req['method'] !== 'GET' || isset($req['seg'][1])) throw new SchooltodoError('없는 API 입니다', 404);
    return schooltodo_json(schooltodo_members($ctx['pdo']));
}
