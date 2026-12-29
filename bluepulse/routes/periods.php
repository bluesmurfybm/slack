<?php

/**
 *   GET    /periods                                     기간 목록
 *   POST   /periods                                     기간 만들기 {title, start_date, end_date, ids?: [portal_users.id]}
 *   GET    /periods/{id}                                기간 + 지표 설정 + 대상자
 *   GET    /periods/{id}/contents                       지우면 함께 사라지는 것의 수
 *   DELETE /periods/{id}                                기간 지우기 {contents: 위에서 받은 그대로}
 *   PUT    /periods/{id}                                기본 정보 고치기 {title?, start_date?, end_date?, ids?}
 *   PUT    /periods/{id}/indicators                     지표 설정 저장 {indicators: [{code, enabled, weight, target}]}
 *   POST   /periods/{id}/preview                        같은 본문으로 계산만 한다. 저장하지 않는다
 *   GET    /periods/{id}/results                        대상자 모두의 점수(근거 없이)
 *   GET    /periods/{id}/results/{uid}                  한 사람의 점수와 근거
 *   PUT    /periods/{id}/results/{uid}/skips            해당 없음 지표 {codes: []}
 *   POST   /periods/{id}/results/{uid}/recognitions     대표 인정 {grade: 1|2|3, reason}
 *   DELETE /periods/{id}/results/{uid}/recognitions/{n} 대표 인정 지우기
 *   POST   /periods/{id}/results/{uid}/builds           AI 개발 실적 {kind, title, url, made_on, level: 1|2|3}
 *   DELETE /periods/{id}/results/{uid}/builds/{n}       AI 개발 실적 지우기
 *   GET    /periods/{id}/review                         리더 평가 설정·제출 현황·위원별 결과
 *   PUT    /periods/{id}/review                         설정 저장 {scale, due_on, judges, targets, items: [{area, question}]}
 *   PUT    /periods/{id}/review/open                    평가위원에게 열기·닫기 {open}
 *   DELETE /periods/{id}/review/sheets                  받은 답변 모두 지우기
 *   GET    /periods/{id}/shares                         지금 공유 중인 것
 *   POST   /periods/{id}/shares/preview                 받는 사람이 볼 모양 {subjects, audience, viewers, depth, show_reason}
 *   POST   /periods/{id}/shares                         공유 {같은 본문 + preview 가 준 digest}
 *   PUT    /periods/{id}/shares/private                 비공개로 되돌리기 {subjects}
 *   DELETE /periods/{id}/shares/{n}                     공유 거두기
 *   GET    /periods/{id}/candidates                     AI 개발 실적 후보와 저장소 계정 연결
 *   POST   /periods/{id}/candidates                     후보 파일 불러오기(본문이 파일 내용)
 *   PUT    /periods/{id}/candidates/authors             저장소 계정 연결 {map: {계정: portal_users.id | null}}
 *   PUT    /periods/{id}/candidates/hidden              후보에서 빼기·되돌리기 {keys, hidden}
 *   POST   /periods/{id}/candidates/register            실적으로 등록 {keys, level, bundle, title?, user_id?}
 *   PUT    /periods/{id}/builds                         등록한 실적의 수준 바꾸기·취소 {builds: [], level: 1|2|3|null}
 *   GET    /periods/{id}/bonus                          성과급 설정과 산정안(확정했으면 확정한 금액)
 *   POST   /periods/{id}/bonus/preview                  계산만 한다. 저장하지 않는다(본문은 bpulse_bonus_want)
 *   PUT    /periods/{id}/bonus                          같은 본문을 저장
 *   POST   /periods/{id}/bonus/confirm                  확정 {digest: 화면이 받은 result.digest}
 *   DELETE /periods/{id}/bonus/confirm                  확정 취소
 *   POST   /periods/{id}/bonus/export                   엑셀용 파일 내용. 받은 기록이 남는다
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
        case 'GET /{n}/contents':
            return bpulse_json(bpulse_period_contents($pdo, $id));
        case 'DELETE /{n}':
            bpulse_period_delete($ctx, $id, $body['contents'] ?? null);
            return bpulse_json(bpulse_periods($pdo));
        case 'PUT /{n}':
            bpulse_period_save($pdo, $id, $body);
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
        case 'POST /{n}/results/{n}/builds':
            bpulse_build_add($pdo, $id, $uid, $body);
            break;
        case 'DELETE /{n}/results/{n}/builds/{n}':
            bpulse_build_delete($pdo, $id, $uid, $rid);
            break;
        case 'PUT /{n}/review':
            bpulse_review_save($pdo, $id, $body);
            return bpulse_json(bpulse_review_admin($pdo, $id));
        case 'PUT /{n}/review/open':
            bpulse_review_open($pdo, $id, $body['open'] ?? null);
            return bpulse_json(bpulse_review_admin($pdo, $id));
        case 'DELETE /{n}/review/sheets':
            bpulse_review_clear($pdo, $id);
            return bpulse_json(bpulse_review_admin($pdo, $id));
        case 'GET /{n}/review':
            return bpulse_json(bpulse_review_admin($pdo, $id));
        case 'POST /{n}/shares/preview':
            return bpulse_json(bpulse_share_preview($pdo, $id, $body));
        case 'GET /{n}/shares':
            return bpulse_json(bpulse_shares_of($pdo, $id));
        case 'POST /{n}/shares':
            bpulse_share_create($pdo, $id, $body);
            return bpulse_json(bpulse_shares_of($pdo, $id), 201);
        case 'PUT /{n}/shares/private':
            bpulse_share_private($pdo, $id, $body['subjects'] ?? null);
            return bpulse_json(bpulse_shares_of($pdo, $id));
        case 'DELETE /{n}/shares/{n}':
            bpulse_share_revoke($pdo, $id, $uid);   // 두 번째 숫자가 공유 번호다
            return bpulse_json(bpulse_shares_of($pdo, $id));
        case 'GET /{n}/candidates':
            return bpulse_json(bpulse_cands($pdo, $id));
        case 'POST /{n}/candidates':
            bpulse_period($pdo, $id);
            bpulse_cands_import($pdo, $body);
            return bpulse_json(bpulse_cands($pdo, $id));
        case 'PUT /{n}/candidates/authors':
            bpulse_git_map_save($pdo, $body['map'] ?? null);
            return bpulse_json(bpulse_cands($pdo, $id));
        case 'PUT /{n}/candidates/hidden':
            bpulse_cands_hide($pdo, $id, $body);
            return bpulse_json(bpulse_cands($pdo, $id));
        case 'POST /{n}/candidates/register':
            bpulse_cands_register($pdo, $id, $body);
            return bpulse_json(bpulse_cands($pdo, $id));
        case 'PUT /{n}/builds':
            bpulse_builds_change($pdo, $id, $body);
            return bpulse_json(bpulse_cands($pdo, $id));
        case 'POST /{n}/bonus/preview':
            return bpulse_json(bpulse_bonus_preview($pdo, $id, $body));
        case 'POST /{n}/bonus/export':
            return bpulse_json(bpulse_bonus_export($ctx, $id));
        case 'GET /{n}/bonus':
            return bpulse_json(bpulse_bonus($pdo, $id));
        case 'PUT /{n}/bonus':
            bpulse_bonus_save($pdo, $id, $body);
            return bpulse_json(bpulse_bonus($pdo, $id));
        case 'POST /{n}/bonus/confirm':
            bpulse_bonus_confirm($ctx, $id, $body['digest'] ?? null);
            return bpulse_json(bpulse_bonus($pdo, $id));
        case 'DELETE /{n}/bonus/confirm':
            bpulse_bonus_reopen($ctx, $id);
            return bpulse_json(bpulse_bonus($pdo, $id));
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

/**
 *   GET /candidates   대상자로 고를 수 있는 구성원과 입사일·부서
 *   PUT /candidates   입사일이나 부서 저장 {joined: {portal_users.id: 'YYYY-MM-DD' | null}} | {depts: {portal_users.id: 이름 | null}}
 */
function bpulse_route_candidates(array $ctx, array $req): array {
    if (count($req['seg']) !== 1 || !in_array($req['method'], ['GET', 'PUT'], true)) throw new BpulseError('없는 API 입니다', 404);
    if ($req['method'] === 'PUT' && isset($req['body']['depts'])) bpulse_depts_save($ctx['pdo'], $req['body']['depts']);
    elseif ($req['method'] === 'PUT') bpulse_joined_save($ctx['pdo'], $req['body']['joined'] ?? null);
    return bpulse_json(bpulse_candidates($ctx['pdo']));
}

/**
 *   GET    /aliases        같은 사람으로 이은 계정
 *   POST   /aliases        잇기 {user_id: 평가에 쓸 계정, alias_id: 합칠 계정}
 *   DELETE /aliases/{id}   끊기(합친 계정의 portal_users.id)
 */
function bpulse_route_aliases(array $ctx, array $req): array {
    $path = $req['method'] . ' ' . implode('/', array_slice($req['seg'], 1));
    if ($path === 'POST ') bpulse_alias_add($ctx['pdo'], $req['body']);
    elseif (preg_match('#^DELETE (\d+)$#', $path, $m)) bpulse_alias_delete($ctx['pdo'], (int)$m[1]);
    elseif ($path !== 'GET ') throw new BpulseError('없는 API 입니다', 404);
    return bpulse_json(bpulse_aliases($ctx['pdo']), $path === 'POST ' ? 201 : 200);
}

/**
 *   GET    /leaves        휴직 기간
 *   POST   /leaves        더하기 {user_id, start_on, end_on}
 *   DELETE /leaves/{id}   지우기
 */
function bpulse_route_leaves(array $ctx, array $req): array {
    $path = $req['method'] . ' ' . implode('/', array_slice($req['seg'], 1));
    if ($path === 'POST ') bpulse_leave_add($ctx['pdo'], $req['body']);
    elseif (preg_match('#^DELETE (\d+)$#', $path, $m)) bpulse_leave_delete($ctx['pdo'], (int)$m[1]);
    elseif ($path !== 'GET ') throw new BpulseError('없는 API 입니다', 404);
    return bpulse_json(bpulse_leaves($ctx['pdo']), $path === 'POST ' ? 201 : 200);
}
