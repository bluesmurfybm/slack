<?php

/**
 * @param array $ctx
 * @param array $req
 * @return array
 */
function pwc_route_runs($ctx, $req) {
    $pdo = $ctx['pdo'];
    $method = $req['method'];
    $seg = $req['seg'];
    $body = $req['body'];
    $id = isset($seg[1]) ? (int)$seg[1] : null;

    if ($id === null) {
        if ($method === 'GET') {
            pwc_stale_sweep($ctx);
            return pwc_json(['runs' => pwc_runs_all($pdo), 'settings' => pwc_settings_view($ctx)]);
        }
        if ($method === 'POST') {
            if (!empty($body['from_check'])) return pwc_json(pwc_run_from_check($ctx, (int)$body['from_check']), 201);
            $kind = ($body['kind'] ?? '') === PWC_KIND_CHECK ? PWC_KIND_CHECK : PWC_KIND_MANUAL;
            $schools = array_key_exists('school_ids', $body) && $body['school_ids'] !== null ? pwc_want_ids($body['school_ids']) : null;
            return pwc_json(pwc_run_create($ctx, $kind, (string)($body['env'] ?? ''), $schools), 201);
        }
        throw new PwcError('없는 API 입니다', 404);
    }
    if ($id <= 0) throw new PwcError('없는 API 입니다', 404);

    $sub = $seg[2] ?? '';
    if ($sub === '' && $method === 'GET') return pwc_json(pwc_run_detail($ctx, $id));
    if ($sub === '' && $method === 'DELETE') {
        pwc_run_delete($ctx, $id);
        return pwc_json(['ok' => true]);
    }
    if ($sub === 'retry' && $method === 'POST') {
        $items = array_key_exists('item_ids', $body) && $body['item_ids'] !== null ? pwc_want_ids($body['item_ids']) : null;
        return pwc_json(pwc_run_retry($ctx, $id, $items));
    }
    if ($sub === 'cancel' && $method === 'POST') return pwc_json(pwc_run_cancel($ctx, $id));
    if ($sub === 'archive' && $method === 'POST') return pwc_json(pwc_run_archive($ctx, $id, !isset($body['on']) || $body['on']));

    throw new PwcError('없는 API 입니다', 404);
}

/**
 * @param array $ctx
 * @param array $req
 * @return array
 */
function pwc_route_settings($ctx, $req) {
    $method = $req['method'];
    $top = $req['seg'][0];

    if ($top === 'settings' && $method === 'GET') return pwc_json(pwc_settings_view($ctx));
    if ($top === 'settings' && $method === 'PUT') return pwc_json(pwc_settings_update($ctx, $req['body']));
    if ($top === 'schools' && $method === 'GET') return pwc_json(['schools' => pwc_schools_list($ctx['pdo'])]);
    if ($top === 'exclude' && $method === 'PUT') return pwc_json(pwc_exclude_replace($ctx, $req['body']));

    throw new PwcError('없는 API 입니다', 404);
}

/**
 * @param array $ctx
 * @param array $req
 * @return array
 */
function pwc_route_worker($ctx, $req) {
    if ($req['method'] !== 'POST') throw new PwcError('없는 API 입니다', 404);

    return match ($req['seg'][1] ?? '') {
        'poll' => pwc_json(pwc_worker_poll($ctx, $req['body'])),
        'claim' => pwc_json(pwc_worker_claim($ctx, $req['body'])),
        'report' => pwc_json(pwc_worker_report($ctx, $req['body'])),
        default => throw new PwcError('없는 API 입니다', 404),
    };
}
