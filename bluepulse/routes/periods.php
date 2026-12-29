<?php

/**
 *   GET    /periods                                     기간 목록
 *   POST   /periods                                     기간 만들기 {title, start_date, end_date}
 *   GET    /periods/{id}                                기간 + 지표 설정 + 대상자
 *   PUT    /periods/{id}/members                        대상자 바꾸기 {ids: [portal_users.id]}
 *   PUT    /periods/{id}/indicators                     지표 설정 저장 {indicators: [{code, enabled, weight, target}]}
 *   POST   /periods/{id}/preview                        같은 본문으로 계산만 한다. 저장하지 않는다
 *   GET    /periods/{id}/results                        대상자 모두의 점수(근거 없이)
 *   GET    /periods/{id}/results/{uid}                  한 사람의 점수와 근거
 *   PUT    /periods/{id}/results/{uid}/skips            해당 없음 지표 {codes: []}
 *   POST   /periods/{id}/results/{uid}/recognitions     대표 인정 {grade: 1|2|3, reason}
 *   DELETE /periods/{id}/results/{uid}/recognitions/{n} 대표 인정 지우기
 *   GET    /periods/{id}/shares                         지금 공유 중인 것
 *   POST   /periods/{id}/shares/preview                 받는 사람이 볼 모양 {subjects, audience, viewers, depth, show_reason}
 *   POST   /periods/{id}/shares                         공유 {같은 본문 + preview 가 준 digest}
 *   DELETE /periods/{id}/shares/{n}                     공유 거두기
 */
function bpulse_route_periods(array $ctx, array $req): array {
    $pdo = $ctx['pdo'];
    $body = $req['body'];
    // 숫자 자리를 {n} 으로 바꿔 경로 모양을 견준다
    $nums = [];
    $shape = [];
    foreach (array_slice($req['seg'], 1) as $s) {
        if (ctype_digit($s)) $nums[] = (int)$s;
        $shape[] = ctype_digit($s) ? '{n}' : $s;
    }
    [$id, $uid, $rid] = $nums + [0, 0, 0];

    switch ($req['method'] . ' /' . implode('/', $shape)) {
        case 'GET /':
            return bpulse_json(bpulse_periods($pdo));
        case 'POST /':
            return bpulse_json(bpulse_period($pdo, bpulse_period_create($pdo, $body)), 201);
        case 'GET /{n}':
            return bpulse_json(bpulse_period($pdo, $id));
        case 'PUT /{n}/members':
            bpulse_members_save($pdo, $id, $body['ids'] ?? null);
            return bpulse_json(bpulse_period($pdo, $id));
        case 'PUT /{n}/indicators':
            bpulse_indicators_save($pdo, $id, $body['indicators'] ?? null);
            return bpulse_json(bpulse_period($pdo, $id));
        case 'POST /{n}/preview':
            $want = bpulse_indicators_want(bpulse_period($pdo, $id)['indicators'], $body['indicators'] ?? null);
            return bpulse_json(['indicators' => $want, 'results' => bpulse_results($pdo, $id, null, $want)]);
        case 'GET /{n}/results':
            return bpulse_json(bpulse_results($pdo, $id));
        case 'GET /{n}/results/{n}':
            break;
        case 'PUT /{n}/results/{n}/skips':
            bpulse_skips_save($pdo, $id, $uid, $body['codes'] ?? null);
            break;
        case 'POST /{n}/results/{n}/recognitions':
            bpulse_recognition_add($pdo, $id, $uid, $body);
            break;
        case 'DELETE /{n}/results/{n}/recognitions/{n}':
            bpulse_recognition_delete($pdo, $id, $uid, $rid);
            break;
        case 'POST /{n}/shares/preview':
            return bpulse_json(bpulse_share_preview($pdo, $id, $body));
        case 'GET /{n}/shares':
            return bpulse_json(bpulse_shares_of($pdo, $id));
        case 'POST /{n}/shares':
            bpulse_share_create($pdo, $id, $body);
            return bpulse_json(bpulse_shares_of($pdo, $id), 201);
        case 'DELETE /{n}/shares/{n}':
            bpulse_share_revoke($pdo, $id, $uid);   // 두 번째 숫자가 공유 번호다
            return bpulse_json(bpulse_shares_of($pdo, $id));
        default:
            throw new BpulseError('없는 API 입니다', 404);
    }
    return bpulse_json(bpulse_results($pdo, $id, $uid)[0]);
}

/**
 *   GET /slack-map   WorkHub 담당자 목록과 연결
 *   PUT /slack-map   연결 저장 {map: {슬랙ID: portal_users.id | null}}
 */
function bpulse_route_slack_map(array $ctx, array $req): array {
    if (count($req['seg']) !== 1 || !in_array($req['method'], ['GET', 'PUT'], true)) throw new BpulseError('없는 API 입니다', 404);
    if ($req['method'] === 'PUT') bpulse_slack_save($ctx['pdo'], $req['body']['map'] ?? null);
    return bpulse_json(bpulse_slack_people($ctx['pdo']));
}
