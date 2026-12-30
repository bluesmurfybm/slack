<?php
/**
 * 멤버 점수. 저장하지 않고 기존 기록에서 파생한다 — 배점을 바꾸면 지난 점수도 같이 바뀐다.
 */

const DTI_SCORE_DONE = 10;
const DTI_SCORE_REQUIRED_BONUS = 5;
const DTI_SCORE_MATERIAL = 3;
const DTI_SCORE_REACTION = 1;
const DTI_SCORE_REACTION_DAILY_CAP = 3;
const DTI_SCORE_KINDS = ['done', 'required', 'material', 'reaction'];

/**
 * 점수 사건 목록을 만든다.
 * $roundId를 주면 그 회차의 발표 점수만 남기고 반응 점수는 뺀다.
 *
 * @param PDO $pdo
 * @param int|null $roundId
 * @return array[]
 */
function dti_score_events(PDO $pdo, $roundId = null): array {
    $materials = dti_material_grouped($pdo);
    $topics = [];
    foreach (dti_topic_all($pdo) as $topic) {
        $topics[(int)$topic['id']] = $topic;
    }

    $out = [];
    foreach (dti_presentation_all_with_topics($pdo) as $pres) {
        // 점수는 끝난 발표에서만 나온다. 자료도 마찬가지다 — 예약 중에 준 점수는 예약을 취소하면
        // 사라져서 지난 기간 점수가 흔들린다(포상 근거로 쓸 수 없다)
        if ($pres['presenter_email'] === '' || $pres['done_date'] === '') continue;
        $topic = $topics[$pres['topic_id']] ?? null;
        if ($topic === null) continue;
        if ($roundId !== null && $topic['round_id'] !== $roundId) continue;

        // 자료 등록 시각은 저장하지 않아 자료 점수도 발표일로 귀속한다
        $date = $pres['done_date'];
        $source = ['topic_id' => (int)$topic['id'], 'title' => $topic['title']];

        $out[] = dti_score_event($pres['presenter_email'], $date, 'done', DTI_SCORE_DONE, $source);
        if ($topic['requirement'] === 'required') {
            $out[] = dti_score_event($pres['presenter_email'], $date, 'required', DTI_SCORE_REQUIRED_BONUS, $source);
        }
        // 발표용 자료 칸만 본다(스캔 원본 제외). 같은 내용을 두 번 올리거나 pptx·pdf 로 나눠 올려도
        // 발표 하나에 한 번이다 — 파일을 비교하지 않고 발표 단위로 세므로 중복 판정이 필요 없다
        $files = $materials[$pres['topic_id']]['material'] ?? [];
        if ($files) {
            $out[] = dti_score_event($pres['presenter_email'], $date, 'material', DTI_SCORE_MATERIAL, $source + [
                'files' => array_map(static fn (array $m) => $m['name'] ?: ($m['kind'] === 'link' ? '링크' : '파일'), $files),
            ]);
        }
    }

    // 하루 상한은 사람 기준이다. 같은 사람의 두 계정이 같은 날 남긴 반응은 더한 뒤에 자른다
    $main = dti_member_main_map($pdo);
    $daily = [];
    foreach ($roundId === null ? dti_emotion_daily_counts($pdo) : [] as $row) {
        $row['email'] = dti_member_main_email($main, $row['email']);
        $key = strtolower($row['email']) . '|' . $row['date'];
        $row['count'] += $daily[$key]['count'] ?? 0;
        $daily[$key] = $row;
    }
    foreach ($daily as $row) {
        $points = min($row['count'], DTI_SCORE_REACTION_DAILY_CAP) * DTI_SCORE_REACTION;
        $out[] = dti_score_event($row['email'], $row['date'], 'reaction', $points, ['count' => $row['count']]);
    }

    return $out;
}

/**
 * 구성원별 점수 합계를 만든다.
 * $members 는 구성원 명단이다 — 명단에서 빠진 사람도 기록이 있으면 보여 준다.
 *
 * @param PDO $pdo
 * @param array[] $members
 * @param string $start
 * @param string $end
 * @param int|null $roundId
 * @return array[]
 */
function dti_score_summary(PDO $pdo, array $members, string $start = '', string $end = '', $roundId = null): array {
    $main = dti_member_main_map($pdo);
    $rows = [];
    foreach ($members as $member) {
        if (isset($main[strtolower($member['email'])])) continue;
        $rows[strtolower($member['email'])] = dti_score_empty_row($member['email'], $member['name']);
    }

    foreach (dti_score_events($pdo, $roundId) as $event) {
        if (($start !== '' && $event['date'] < $start) || ($end !== '' && $event['date'] > $end)) {
            continue;
        }
        $email = dti_member_main_email($main, $event['email']);
        $key = strtolower($email);
        $rows[$key] ??= dti_score_empty_row($email, dti_members_name_of($members, $email) ?: $email);
        $rows[$key]['total'] += $event['points'];
        $rows[$key]['breakdown'][$event['kind']] += $event['points'];
    }

    $out = array_values($rows);
    usort($out, static fn (array $a, array $b) => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);

    return $out;
}

/**
 * 한 사람의 점수와 그 근거. 포상 근거로 쓸 수 있도록 점수 한 줄마다 어느 발표·어느 날에서
 * 왔는지 함께 내려 준다. 합계는 dti_score_summary() 와 같은 사건에서 나온다.
 * 합친 계정이 있으면 그 기록도 함께 센다. emails 는 함께 센 계정들이다.
 * $viewer를 주면 비공개 아티클의 제목과 자료 이름을 가린다.
 *
 * @param PDO $pdo
 * @param array[] $members
 * @param string $email
 * @param string $start
 * @param string $end
 * @param string|null $viewer
 * @return array<string, mixed>
 */
function dti_score_member(PDO $pdo, array $members, string $email, string $start = '', string $end = '', $viewer = null): array {
    $main = dti_member_main_map($pdo);
    $email = dti_member_main_email($main, $email);
    $row = dti_score_empty_row($email, dti_members_name_of($members, $email) ?: $email);
    $row['emails'] = [$email, ...array_map('strval', array_keys(array_filter($main, static fn ($to) => strcasecmp($to, $email) === 0)))];
    $row['events'] = [];
    $topics = array_column(dti_topic_all($pdo), null, 'id');

    foreach (dti_score_events($pdo) as $event) {
        if (strcasecmp(dti_member_main_email($main, $event['email']), $email) !== 0) continue;
        if (($start !== '' && $event['date'] < $start) || ($end !== '' && $event['date'] > $end)) {
            continue;
        }
        $row['total'] += $event['points'];
        $row['breakdown'][$event['kind']] += $event['points'];
        // 발표 점수 사건의 email은 발표 행의 발표자다
        if ($viewer !== null && isset($event['topic_id'])
                && dti_topic_is_private($topics[$event['topic_id']], $event['email'], $viewer)) {
            $event['title'] = '비공개 아티클';
            if (isset($event['files'])) $event['files'] = array_fill(0, count($event['files']), '파일');
        }
        unset($event['email']);
        $row['events'][] = $event;
    }

    $order = array_flip(DTI_SCORE_KINDS);
    usort($row['events'], static fn (array $a, array $b) =>
        [$b['date'], $order[$a['kind']]] <=> [$a['date'], $order[$b['kind']]]);

    return $row;
}

/** $source 는 근거다 — topic_id·title(발표), files(자료 이름), count(그날 남긴 반응 수) */
function dti_score_event(string $email, string $date, string $kind, int $points, array $source = []): array {
    return ['email' => $email, 'date' => $date, 'kind' => $kind, 'points' => $points, ...$source];
}

function dti_score_empty_row(string $email, string $name): array {
    return [
        'email' => $email,
        'name' => $name,
        'total' => 0,
        'breakdown' => array_fill_keys(DTI_SCORE_KINDS, 0),
    ];
}
