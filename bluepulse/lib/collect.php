<?php
/**
 * 실적 집계 — 다른 모듈의 기록을 읽기만 한다. 켜진 지표의 원천만 읽는다.
 *
 * 사건 한 줄 = 근거 한 줄: {date, title, url, amount[, reason]}. 지표의 실적은 amount 의 합이라
 * 화면의 근거를 더하면 언제나 실적과 같다.
 */

const BPULSE_MAIL_DOMAIN = 'naddle.net';
/** 대분류가 이것이면 통째로 AI 강의다. 그 밖에는 중분류 이름으로 가린다('AI/업무생산성 > 마케팅' 은 AI 가 아니다). */
const BPULSE_AI_LEARN_LARGE = ['AI 기술', 'AI 활용(AX)', 'AI TECH', 'AI CREATIVE'];
const BPULSE_AI_PATTERN = '/(?<![A-Za-z])(AI|AX|LLM|GPT|RAG|MCP)(?![A-Za-z])|ChatGPT|Claude|클로드|Gemini|제미나이|인공지능|생성형|머신러닝|딥러닝|에이전트|프롬프트/iu';
/** 완료일 없는 완료 티켓이 하루에 이만큼 이상이면 밀린 티켓을 묶어서 정리한 날로 보고 그날은 세지 않는다. */
const BPULSE_BULK_EDIT = 30;
const BPULSE_GRADES = [1 => '소', 2 => '중', 3 => '대'];

/**
 * @param array{id:int, start_date:string, end_date:string} $period
 * @param array<array{id:int, email:string, slack_email:?string, gmail_user:?string}> $users
 * @param string[] $codes 켜진 지표
 * @return array{events: array<int, array<string, array>>, na: array<int, array<string, string>>}
 *         na 는 '해당 없음'과 그 까닭. 0점과 다르다 — 계산에서 뺀다.
 */
function bpulse_collect(PDO $pdo, array $period, array $users, array $codes): array {
    $out = ['events' => [], 'na' => []];
    foreach ($users as $u) {
        $out['events'][(int)$u['id']] = array_fill_keys($codes, []);
        $out['na'][(int)$u['id']] = [];
    }
    if (!$users) return $out;
    $users = bpulse_with_accounts($pdo, $users);

    $sources = [
        'bpulse_from_workhub' => ['W1'],
        'bpulse_from_tasks' => ['W2'],
        'bpulse_from_mail' => ['W3'],
        'bpulse_from_builds' => ['AX6'],
        'bpulse_from_playbooks' => ['AX1'],
        'bpulse_from_coach' => ['AX2'],
        'bpulse_from_learn' => ['AX3', 'G1'],
        'bpulse_from_review' => ['R1'],
        'bpulse_from_magazine' => ['AX4', 'K1'],
        'bpulse_from_recognition' => ['AX5'],
        'bpulse_from_ideas' => ['I1'],
        'bpulse_from_rnd' => ['I2'],
    ];
    foreach ($sources as $fn => $makes) {
        $want = array_values(array_intersect($makes, $codes));
        if (!$want) continue;
        try {
            $got = $fn($pdo, $period, $users, $want);
        } catch (PDOException $e) {
            // 아직 쓰지 않는 모듈이면 테이블이 없다. 0점으로 만들지 않고 계산에서 뺀다. 다른 오류는 숨기지 않는다
            if ($e->getCode() !== '42S02' && !str_contains($e->getMessage(), 'no such table')) throw $e;
            foreach ($users as $u) foreach ($want as $code) $out['na'][(int)$u['id']][$code] = '원천 기록이 없는 모듈입니다';
            continue;
        }
        foreach ($got['events'] as [$uid, $code, $event]) {
            if (isset($out['events'][$uid][$code])) $out['events'][$uid][$code][] = $event;
        }
        foreach ($got['na'] ?? [] as $uid => $why) {
            foreach ($want as $code) $out['na'][$uid][$code] = $why;
        }
    }
    return $out;
}

function bpulse_event(string $date, string $title, float $amount = 1, string $url = ''): array {
    return ['date' => substr($date, 0, 10), 'title' => $title, 'url' => $url, 'amount' => $amount];
}

function bpulse_rows(PDO $pdo, string $sql, array $args = []): array {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function bpulse_marks(array $list): string {
    return implode(',', array_fill(0, count($list), '?'));
}

/** 같은 사람으로 이은 계정까지 accounts 에 담는다. 첫 번째가 평가에 쓰는 계정이다. */
function bpulse_with_accounts(PDO $pdo, array $users): array {
    $more = [];
    foreach (bpulse_rows($pdo, 'SELECT a.user_id AS main_id, u.id, u.email, u.gmail_user FROM bpulse_alias a JOIN portal_users u ON u.id = a.alias_id ORDER BY u.id') as $r) $more[(int)$r['main_id']][] = $r;
    foreach ($users as &$u) $u['accounts'] = [$u, ...($more[(int)$u['id']] ?? [])];
    unset($u);
    return $users;
}

/** @return array<int, int> 계정의 portal_users.id → 평가에 쓰는 계정의 portal_users.id */
function bpulse_by_account(array $users): array {
    $map = [];
    foreach ($users as $u) foreach ($u['accounts'] as $a) $map[(int)$a['id']] = (int)$u['id'];
    return $map;
}

/** @return array<string, int> 소문자 이메일 → 평가에 쓰는 계정의 portal_users.id */
function bpulse_by_email(array $users): array {
    $map = [];
    foreach ($users as $u) foreach ($u['accounts'] as $a) $map[strtolower(trim($a['email']))] = (int)$u['id'];
    return $map;
}

/** 기간의 양 끝(DATETIME 열과 견줄 때) */
function bpulse_span(array $period): array {
    return [$period['start_date'] . ' 00:00:00', $period['end_date'] . ' 23:59:59'];
}

function bpulse_is_ai(string $text): bool {
    return preg_match(BPULSE_AI_PATTERN, $text) === 1;
}

/** 슬랙 담당자는 ID 로 적혀 있다. 대표가 확인한 연결(bpulse_slack_map)만 쓰고 이름으로 짐작하지 않는다.
 * 사람이 적은 완료일(done)이 없으면 동기화가 남긴 완료 시각(closed)을 쓴다. 기록을 시작하기 전에 완료된 티켓은
 * 그것도 마지막 수정 시각으로 추정한 값이라 근거에 표시한다. */
function bpulse_from_workhub(PDO $pdo, array $period, array $users, array $want): array {
    $map = [];
    $main = bpulse_by_account($users);
    foreach (bpulse_rows($pdo, "SELECT slack_id, user_id FROM bpulse_slack_map WHERE user_id IS NOT NULL") as $r) {
        $map[$r['slack_id']] = $main[$r['user_id']] ?? (int)$r['user_id'];
    }
    $na = [];
    foreach ($users as $u) {
        if (!in_array((int)$u['id'], $map, true)) $na[(int)$u['id']] = 'WorkHub 담당자와 연결되지 않았습니다';
    }

    $rows = bpulse_rows($pdo, "SELECT id, list_id, title, asg_id, `done` FROM requests WHERE `done` BETWEEN ? AND ?",
                        [$period['start_date'], $period['end_date']]);
    $byDay = [];
    foreach (bpulse_rows($pdo, "SELECT id, list_id, title, asg_id, closed_est, closed, COALESCE(closed, updated) AS ended FROM requests
                                 WHERE status = '완료' AND `done` IS NULL AND COALESCE(closed, updated) BETWEEN ? + 0 AND ? + 0",
                         array_map('strtotime', bpulse_span($period))) as $r) {
        $day = date('Y-m-d', (int)$r['ended']);
        $guess = $r['closed'] === null || (int)$r['closed_est'] === 1;
        $byDay[$day][] = ['done' => $day, 'title' => $r['title'] . ($guess ? ' (추정 완료일)' : '')] + $r;
    }
    foreach ($byDay as $list) if (count($list) < BPULSE_BULK_EDIT) array_push($rows, ...$list);
    usort($rows, static fn ($a, $b) => [$a['done'], $a['id']] <=> [$b['done'], $b['id']]);

    $events = [];
    foreach ($rows as $r) {
        $ids = array_unique(array_filter(array_map('trim', explode(',', (string)$r['asg_id']))));
        foreach ($ids as $sid) {
            if (isset($map[$sid])) $events[] = [$map[$sid], 'W1', bpulse_event($r['done'], $r['title'], 1 / count($ids), bpulse_ticket_url((string)$r['list_id'], $r['id']))];
        }
    }
    return ['events' => $events, 'na' => $na];
}

/** 슬랙 리스트에서 그 티켓을 여는 주소(slackai_ticket_url 과 같은 규칙). 설정이 없으면 빈 값. */
function bpulse_ticket_url(string $listId, string $rid): string {
    static $base = null;
    $base ??= (string)((require __DIR__ . '/../../config.php')['list_url'] ?? '');
    if ($base === '') return '';
    $url = $listId !== '' ? preg_replace('~/F[0-9A-Z]+/?$~', '/' . $listId, $base) : $base;
    return rtrim($url, '/') . '?record_id=' . rawurlencode($rid);
}

/** 태스크가 처음 '완료'가 된 진행 기록 하나만 센다. 다시 열었다 닫아도 늘지 않는다. */
function bpulse_from_tasks(PDO $pdo, array $period, array $users, array $want): array {
    $byEmail = bpulse_by_email($users);
    $member = [];
    foreach (bpulse_rows($pdo, "SELECT id, user_id FROM bs_member") as $m) {
        $uid = $byEmail[strtolower(trim($m['user_id']))] ?? null;
        if ($uid) $member[(int)$m['id']] = $uid;
    }

    $active = [];
    foreach (bpulse_rows($pdo, "SELECT DISTINCT i.member_id FROM bs_allocation_item i
                                  JOIN bs_allocation a ON a.id = i.allocation_id WHERE a.status = 'confirmed'
                                UNION SELECT DISTINCT member_id FROM bs_progress") as $r) {
        if (isset($member[(int)$r['member_id']])) $active[$member[(int)$r['member_id']]] = true;
    }
    $na = [];
    foreach ($users as $u) {
        if (!isset($active[(int)$u['id']])) $na[(int)$u['id']] = '배정받은 프로젝트 태스크가 없습니다';
    }

    $events = $seen = [];
    foreach (bpulse_rows($pdo, "SELECT g.task_id, g.member_id, COALESCE(g.worked_on, g.created_at) AS at, t.title, p.name
                                  FROM bs_progress g
                                  JOIN bs_task t ON t.id = g.task_id
                                  JOIN bs_project p ON p.id = t.project_id
                                 WHERE g.status = 'done' AND p.project_type = 'project' ORDER BY g.id") as $r) {
        if (isset($seen[$r['task_id']])) continue;
        $seen[$r['task_id']] = true;
        $day = substr($r['at'], 0, 10);
        $uid = $member[(int)$r['member_id']] ?? null;
        if ($uid && $day >= $period['start_date'] && $day <= $period['end_date']) {
            $events[] = [$uid, 'W2', bpulse_event($day, "{$r['name']} — {$r['title']}")];
        }
    }
    return ['events' => $events, 'na' => $na];
}

/**
 * 밖에서 온 naddle.net 메일에 답장한 대화 수. 제목과 본문은 읽지 않는다.
 * 구성원 가운데 naddle.net 주소를 쓰는 사람이 있어, 포털 계정이 보낸 메일은 요청으로 보지 않는다.
 */
function bpulse_from_mail(PDO $pdo, array $period, array $users, array $want): array {
    $inside = [];
    foreach (bpulse_rows($pdo, "SELECT email, slack_email, gmail_user FROM portal_users") as $r) {
        foreach ($r as $mail) if ($mail) $inside[strtolower(trim($mail))] = true;
    }
    $owner = [];
    foreach ($users as $u) foreach ($u['accounts'] as $a) $owner[strtolower(trim($a['gmail_user'] ?: $a['email']))] = (int)$u['id'];
    $accounts = array_map('strval', array_keys($owner));

    $linked = [];
    foreach (bpulse_rows($pdo, "SELECT DISTINCT account FROM gmail_mails") as $r) $linked[strtolower($r['account'])] = true;
    $has = array_flip(array_intersect_key($owner, $linked));   // 계정이 둘이면 하나만 연결되어 있어도 된다
    $na = [];
    foreach ($owner as $uid) {
        if (!isset($has[$uid])) $na[$uid] = '포털에 Gmail 이 연결되지 않았습니다';
    }

    $from = strtotime($period['start_date'] . ' 00:00:00');
    $to = strtotime($period['end_date'] . ' 23:59:59');
    $marks = bpulse_marks($accounts);
    $asked = [];
    foreach (bpulse_rows($pdo, "SELECT account, thrid, sender, udate FROM gmail_mails
                                 WHERE account IN ($marks) AND thrid IS NOT NULL AND thrid <> 0 AND udate <= ? AND sender LIKE ?",
                         [...$accounts, $to, '%@' . BPULSE_MAIL_DOMAIN . '%']) as $r) {
        $sender = preg_match('/<([^<>]+)>\s*$/', $r['sender'], $m) ? $m[1] : $r['sender'];
        $sender = strtolower(trim($sender));
        if (!str_ends_with($sender, '@' . BPULSE_MAIL_DOMAIN) || isset($inside[$sender])) continue;
        $key = strtolower($r['account']) . ' ' . $r['thrid'];
        $asked[$key] = min($asked[$key] ?? PHP_INT_MAX, (int)$r['udate']);
    }

    $events = $seen = [];
    foreach (bpulse_rows($pdo, "SELECT account, thrid, udate FROM gmail_sent
                                 WHERE account IN ($marks) AND udate BETWEEN ? AND ? ORDER BY udate, uid", [...$accounts, $from, $to]) as $r) {
        $account = strtolower($r['account']);
        $key = $account . ' ' . $r['thrid'];
        if (isset($seen[$key]) || !isset($asked[$key]) || (int)$r['udate'] <= $asked[$key]) continue;
        $seen[$key] = true;
        $events[] = [$owner[$account], 'W3', bpulse_event(date('Y-m-d', (int)$r['udate']), BPULSE_MAIL_DOMAIN . ' 요청에 답장한 대화')];
    }
    return ['events' => $events, 'na' => $na];
}

/** 처음 등록한 사람의 실적이다. AI 초안은 첫 기록의 작성자가 사람이 아니라 저절로 빠진다. */
function bpulse_from_playbooks(PDO $pdo, array $period, array $users, array $want): array {
    $byEmail = bpulse_by_email($users);
    $made = [];
    foreach (bpulse_rows($pdo, "SELECT actor, detail FROM slackai_events WHERE type = 'playbook.saved' ORDER BY id") as $r) {
        $d = json_decode((string)$r['detail'], true);
        $id = (int)($d['id'] ?? 0);
        if ($id && !isset($made[$id])) $made[$id] = strtolower(trim($r['actor']));
    }

    $events = $seen = [];
    foreach (bpulse_rows($pdo, "SELECT playbook_id, playbook_name, created_at FROM slackai_results
                                 WHERE mode IN ('auto', 'manual') AND ok = 1 AND playbook_id IS NOT NULL
                                   AND created_at BETWEEN ? AND ? ORDER BY id", bpulse_span($period)) as $r) {
        $id = (int)$r['playbook_id'];
        if (isset($seen[$id])) continue;
        $seen[$id] = true;
        $uid = $byEmail[$made[$id] ?? ''] ?? null;
        if ($uid) $events[] = [$uid, 'AX1', bpulse_event($r['created_at'], "처리 지침 '{$r['playbook_name']}' 이 실제 처리에 쓰임")];
    }
    return ['events' => $events];
}

function bpulse_from_coach(PDO $pdo, array $period, array $users, array $want): array {
    $main = bpulse_by_account($users);
    $events = [];
    foreach (bpulse_rows($pdo, "SELECT user_id, title, created_at FROM slackai_coach_runs
                                 WHERE handling <> 'unknown' AND wrong = 0 AND created_at BETWEEN ? AND ? ORDER BY id",
                         bpulse_span($period)) as $r) {
        $events[] = [$main[$r['user_id']] ?? (int)$r['user_id'], 'AX2', bpulse_event($r['created_at'], $r['title'])];
    }
    return ['events' => $events];
}

/** 이수증을 처음 올린 날에 이수한 것으로 본다. '완료' 단추는 본인이 누를 수 있어 근거가 되지 않는다. */
function bpulse_from_learn(PDO $pdo, array $period, array $users, array $want): array {
    $byEmail = bpulse_by_email($users);
    [$from, $to] = bpulse_span($period);
    $events = [];
    foreach (bpulse_rows($pdo, "SELECT r.title, r.category_large, r.category_medium, r.applicant_email, r.duration_min, MIN(c.created_at) AS at
                                  FROM learn_requests r JOIN learn_certs c ON c.request_id = r.id
                                 WHERE r.rejected_at = ''
                                 GROUP BY r.id, r.title, r.category_large, r.category_medium, r.applicant_email, r.duration_min
                                 ORDER BY at") as $r) {
        $uid = $byEmail[strtolower(trim($r['applicant_email']))] ?? null;
        if (!$uid || $r['at'] < $from || $r['at'] > $to) continue;
        $ai = in_array($r['category_large'], BPULSE_AI_LEARN_LARGE, true) || bpulse_is_ai($r['category_medium']);
        // AI 지표가 꺼져 있으면 일반 교육으로 센다. 어느 쪽이든 한 번만 센다
        $code = $ai && in_array('AX3', $want, true) ? 'AX3' : 'G1';
        $events[] = [$uid, $code, bpulse_event($r['at'], $r['title'], (int)$r['duration_min'] / 60)];
    }
    return ['events' => $events];
}

/** 배점은 BlueMagazine 점수(dti/lib/score.php)와 같다: 발표 10 · 필수 주제 +5 · 자료 +3. */
function bpulse_from_magazine(PDO $pdo, array $period, array $users, array $want): array {
    $byEmail = bpulse_by_email($users);
    $hasFile = array_flip(array_column(bpulse_rows($pdo, "SELECT DISTINCT topic_id FROM dti_materials WHERE slot = 'material'"), 'topic_id'));
    $events = [];
    foreach (bpulse_rows($pdo, "SELECT p.topic_id, p.presenter_email, p.done_date, t.title, t.field, t.keywords, t.requirement
                                  FROM dti_presentations p JOIN dti_topics t ON t.id = p.topic_id
                                 WHERE p.done_date BETWEEN ? AND ? ORDER BY p.done_date, p.id",
                         [$period['start_date'], $period['end_date']]) as $r) {
        $uid = $byEmail[strtolower(trim($r['presenter_email']))] ?? null;
        if (!$uid) continue;
        $url = '../dti/index.php?topic=' . (int)$r['topic_id'];
        if (in_array('AX4', $want, true) && bpulse_is_ai("{$r['title']} {$r['field']} {$r['keywords']}")) {
            $events[] = [$uid, 'AX4', bpulse_event($r['done_date'], $r['title'], 1, $url)];
        } else {
            $points = 10 + ($r['requirement'] === 'required' ? 5 : 0) + (isset($hasFile[$r['topic_id']]) ? 3 : 0);
            $events[] = [$uid, 'K1', bpulse_event($r['done_date'], $r['title'], $points, $url)];
        }
    }
    return ['events' => $events];
}

function bpulse_from_recognition(PDO $pdo, array $period, array $users, array $want): array {
    $events = [];
    foreach (bpulse_rows($pdo, "SELECT id, user_id, grade, reason_enc, created_at FROM bpulse_recognition WHERE period_id = ? ORDER BY id", [$period['id']]) as $r) {
        $events[] = [(int)$r['user_id'], 'AX5', bpulse_event($r['created_at'], '대표 인정 — ' . BPULSE_GRADES[(int)$r['grade']], (int)$r['grade'])
            + ['reason' => dec_token($r['reason_enc']), 'recognition_id' => (int)$r['id']]];
    }
    return ['events' => $events];
}

/** 익명 아이디어는 세지 않는다. 점수나 근거에서 작성자가 드러난다. */
function bpulse_from_ideas(PDO $pdo, array $period, array $users, array $want): array {
    $byEmail = bpulse_by_email($users);
    $events = [];
    foreach (bpulse_rows($pdo, "SELECT author_id, title, status, created_at FROM bs_idea
                                 WHERE is_anonymous = 0 AND deleted_at IS NULL AND duplicate_of IS NULL
                                   AND created_at BETWEEN ? AND ? ORDER BY id", bpulse_span($period)) as $r) {
        $uid = $byEmail[strtolower(trim($r['author_id']))] ?? null;
        $adopted = in_array($r['status'], ['adopted', 'promoted'], true);
        if ($uid) $events[] = [$uid, 'I1', bpulse_event($r['created_at'], $r['title'] . ($adopted ? ' (채택)' : ''), $adopted ? 4 : 1)];
    }
    return ['events' => $events];
}

function bpulse_from_rnd(PDO $pdo, array $period, array $users, array $want): array {
    $byEmail = bpulse_by_email($users);
    $events = [];
    foreach (bpulse_rows($pdo, "SELECT o.title, o.created_by, o.created_at FROM bs_rnd_output o JOIN bs_project p ON p.id = o.project_id
                                 WHERE p.project_type = 'rnd' AND p.deleted_at IS NULL AND o.created_at BETWEEN ? AND ? ORDER BY o.id",
                         bpulse_span($period)) as $r) {
        $uid = $byEmail[strtolower(trim((string)$r['created_by']))] ?? null;
        if ($uid) $events[] = [$uid, 'I2', bpulse_event($r['created_at'], $r['title'])];
    }
    return ['events' => $events];
}
