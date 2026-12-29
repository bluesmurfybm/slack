<?php

/**
 * 평가위원의 경로. 위원이 아니거나 열린 평가가 없으면 null 을 돌려주어, 부른 쪽이 없는 경로와 똑같이 답하게 한다.
 *
 *   GET /review   내가 평가할 사람과 내 답변
 *   PUT /review   한 사람에 대한 답변 저장 {period, target, scores: {문항 id: 점수 | null}, comment}
 */
function bpulse_route_judge(array $ctx, array $req): ?array {
    $me = $ctx['identity']['id'];
    if (!in_array($req['method'], ['GET', 'PUT'], true) || !bpulse_review_mine($ctx['pdo'], $me)) return null;
    if ($req['method'] === 'PUT') {
        if (!$req['xhr']) throw new BpulseError('잘못된 요청입니다', 403);
        bpulse_review_submit($ctx['pdo'], $me, $req['body']);
    }
    return bpulse_json(bpulse_review_mine($ctx['pdo'], $me));
}
