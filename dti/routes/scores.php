<?php

function dti_route_scores(array $ctx, array $req): array {
    $sub = $req['seg'][1] ?? null;
    if ($req['method'] !== 'GET' || !in_array($sub, [null, 'member'], true)) {
        throw new DtiError('없는 API 입니다', 404);
    }

    $start = dti_score_date_param($req['query']['start'] ?? '');
    $end = dti_score_date_param($req['query']['end'] ?? '');
    $members = dti_members_all($ctx['pdo'], $ctx['config']);

    // 메일 주소는 경로 조각으로 싣기 어려워 쿼리로 받는다
    if ($sub === 'member') {
        $email = trim((string)($req['query']['email'] ?? ''));
        if ($email === '') throw new DtiError('구성원을 골라 주세요', 422);
        $viewer = $ctx['identity']['email'];
        if (dti_is_admin($ctx['config'], $viewer)) $viewer = null;
        return dti_json(dti_score_member($ctx['pdo'], $members, $email, $start, $end, $viewer));
    }

    $roundId = null;
    if (array_key_exists('round_id', $req['query'])) {
        $roundId = filter_var($req['query']['round_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($roundId === false) throw new DtiError('회차는 1 이상의 정수여야 합니다', 422);
    }

    return dti_json(dti_score_summary($ctx['pdo'], $members, $start, $end, $roundId));
}

function dti_score_date_param(mixed $value): string {
    $date = trim((string)$value);
    if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new DtiError('기간은 YYYY-MM-DD 형식이어야 합니다', 422);
    }
    return $date;
}
