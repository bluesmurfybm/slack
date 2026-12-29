<?php
/** 공유 — 대표가 아닌 사람이 무엇을 볼 수 있는지는 이 파일만 정한다. */

const BPULSE_AUDIENCES = ['self', 'users', 'all'];
const BPULSE_DEPTHS = ['total', 'indicators', 'evidence'];   // 얕은 것부터

/**
 * 이 사람에게 공유된 결과. 거둔 것은 빠진다.
 * 같은 결과가 여러 길로 왔으면(본인 공유 + 전체 공개) 가장 자세한 것 하나만, 깊이가 같으면 나중 것을 준다.
 */
function bpulse_shares_for(PDO $pdo, int $userId): array {
    $userId = bpulse_main_id($pdo, $userId);
    $st = $pdo->prepare("SELECT s.*, p.title, p.start_date, p.end_date, u.name AS subject_name
                           FROM bpulse_share s
                           JOIN bpulse_period p ON p.id = s.period_id
                           JOIN portal_users u ON u.id = s.subject_id
                          WHERE s.revoked_at IS NULL
                            AND (s.audience = 'all'
                              OR (s.audience = 'self' AND s.subject_id = ?)
                              OR (s.audience = 'users' AND EXISTS (
                                    SELECT 1 FROM bpulse_share_viewer v WHERE v.share_id = s.id AND v.user_id = ?)))
                          ORDER BY p.start_date DESC, s.period_id DESC, u.name, s.subject_id, s.id");
    $st->execute([$userId, $userId]);
    $best = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $key = $s['period_id'] . ' ' . $s['subject_id'];
        $rank = (int)array_search($s['depth'], BPULSE_DEPTHS, true);
        if (!isset($best[$key]) || $rank >= $best[$key][0]) $best[$key] = [$rank, $s];
    }
    return array_column($best, 1);
}

/**
 * 결과에서 남에게 보일 칸만 고른다. 고정본을 만들 때와 보여 줄 때 모두 거친다 — 결과에 새 칸이
 * 생겨도 여기에 적기 전에는 저장되지도 나가지도 않는다.
 */
function bpulse_share_pick(array $result, string $depth, bool $showReason): array {
    $out = ['score' => $result['score'] ?? null];
    if (!in_array($depth, ['indicators', 'evidence'], true)) return $out;

    $out['indicators'] = [];
    foreach ($result['indicators'] ?? [] as $ind) {
        $row = ['code' => $ind['code'], 'name' => $ind['name'], 'score' => $ind['score'], 'weight' => $ind['weight'],
            'amount' => $ind['amount'] ?? null, 'target' => $ind['target'] ?? null, 'unit' => $ind['unit'] ?? ''];
        if ($depth === 'evidence') {
            $row['evidence'] = array_map(static function (array $e) use ($showReason) {
                $item = ['date' => $e['date'] ?? '', 'title' => $e['title'] ?? '', 'url' => $e['url'] ?? ''];
                if (!empty($e['over'])) $item['over'] = true;
                if ($showReason && isset($e['reason'])) $item['reason'] = $e['reason'];
                return $item;
            }, $ind['evidence'] ?? []);
        }
        $out['indicators'][] = $row;
    }
    return $out;
}

/** 공유 한 줄을 받는 사람에게 보일 모양으로. */
function bpulse_share_view(array $share): array {
    return [
        'period' => $share['title'],
        'start_date' => $share['start_date'],
        'end_date' => $share['end_date'],
        'name' => $share['subject_name'],
        'shared_on' => substr($share['created_at'], 0, 10),
    ] + bpulse_share_pick(json_decode(dec_token($share['snapshot_enc']), true) ?: [], $share['depth'], (int)$share['show_reason'] === 1);
}

/** 보낸 공유 설정을 확인하고 정리한다. */
function bpulse_share_want(PDO $pdo, array $in): array {
    $ids = static function (mixed $list, string $empty): array {
        if (!is_array($list) || !$list) throw new BpulseError($empty, 422);
        foreach ($list as $id) if (!is_int($id)) throw new BpulseError('잘못된 요청입니다', 422);
        $list = array_values(array_unique($list));
        sort($list);
        return $list;
    };
    $audience = $in['audience'] ?? null;
    $depth = $in['depth'] ?? null;
    if (!in_array($audience, BPULSE_AUDIENCES, true)) throw new BpulseError('누구에게 공유할지 골라 주세요', 422);
    if (!in_array($depth, BPULSE_DEPTHS, true)) throw new BpulseError('어디까지 보여 줄지 골라 주세요', 422);

    $viewers = [];
    if ($audience === 'users') {
        $viewers = $ids($in['viewers'] ?? null, '볼 사람을 골라 주세요');
        if (array_diff($viewers, array_map('intval', array_column(bpulse_candidates($pdo), 'id')))) {
            throw new BpulseError('포털 계정에 없는 사람이 있습니다', 422);
        }
    }
    return ['subjects' => $ids($in['subjects'] ?? null, '누구의 결과를 공유할지 골라 주세요'), 'audience' => $audience,
        'viewers' => $viewers, 'depth' => $depth, 'show_reason' => $depth === 'evidence' && ($in['show_reason'] ?? false) === true];
}

/**
 * 공유하면 저장될 고정본. digest 는 확인한 내용과 저장할 내용이 같은지 견주는 데 쓴다.
 *
 * @return array{want: array, rows: array<int, array>, digest: string}
 */
function bpulse_share_draft(PDO $pdo, int $periodId, array $in): array {
    $want = bpulse_share_want($pdo, $in);
    $rows = [];
    foreach (bpulse_results($pdo, $periodId, null, null, $want['depth'] === 'evidence') as $r) {
        if (in_array($r['id'], $want['subjects'], true)) {
            $rows[$r['id']] = ['name' => $r['name'], 'snapshot' => bpulse_share_pick($r, $want['depth'], $want['show_reason'])];
        }
    }
    if (count($rows) !== count($want['subjects'])) throw new BpulseError('이 기간의 대상자가 아닌 사람이 있습니다', 422);
    return ['want' => $want, 'rows' => $rows, 'digest' => hash('sha256', json_encode([$periodId, $want, $rows], JSON_THROW_ON_ERROR))];
}

/** 받는 사람이 볼 모양 그대로. 저장하지 않는다. */
function bpulse_share_preview(PDO $pdo, int $periodId, array $in): array {
    $draft = bpulse_share_draft($pdo, $periodId, $in);
    $period = bpulse_period($pdo, $periodId);
    $rows = [];
    foreach ($draft['rows'] as $r) {
        $rows[] = ['period' => $period['title'], 'start_date' => $period['start_date'], 'end_date' => $period['end_date'],
            'name' => $r['name'], 'shared_on' => date('Y-m-d')] + $r['snapshot'];
    }
    return ['digest' => $draft['digest'], 'rows' => $rows];
}

/**
 * 공유한다. 확인한 뒤에 결과가 바뀌었으면 하지 않는다.
 * 같은 사람의 결과를 같은 상대에게 다시 공유하면 앞의 것을 갈음한다.
 */
function bpulse_share_create(PDO $pdo, int $periodId, array $in): void {
    $draft = bpulse_share_draft($pdo, $periodId, $in);
    if (!is_string($in['digest'] ?? null) || !hash_equals($draft['digest'], $in['digest'])) {
        throw new BpulseError('확인한 뒤에 결과가 바뀌었습니다. 공유할 내용을 다시 확인해 주세요', 409);
    }
    $want = $draft['want'];
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare('INSERT INTO bpulse_share (period_id, subject_id, audience, depth, show_reason, snapshot_enc, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $see = $pdo->prepare('INSERT INTO bpulse_share_viewer (share_id, user_id) VALUES (?, ?)');
        foreach ($draft['rows'] as $subject => $r) {
            $old = bpulse_rows($pdo, 'SELECT id FROM bpulse_share WHERE period_id = ? AND subject_id = ? AND audience = ? AND revoked_at IS NULL',
                [$periodId, $subject, $want['audience']]);
            foreach (array_column($old, 'id') as $id) {
                // 지정한 사람 공유는 이번에 고른 사람만 옮겨 온다. 나머지가 보던 것은 그대로 둔다
                foreach ($want['viewers'] as $v) $pdo->prepare('DELETE FROM bpulse_share_viewer WHERE share_id = ? AND user_id = ?')->execute([$id, $v]);
                if (!bpulse_rows($pdo, 'SELECT 1 FROM bpulse_share_viewer WHERE share_id = ?', [$id])) bpulse_share_close($pdo, (int)$id);
            }
            $ins->execute([$periodId, $subject, $want['audience'], $want['depth'], (int)$want['show_reason'],
                enc_token(json_encode($r['snapshot'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), date('Y-m-d H:i:s')]);
            $id = (int)$pdo->lastInsertId();
            foreach ($want['viewers'] as $v) $see->execute([$id, $v]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** 거둔다. 공유하지 않은 점수는 DB 에 두지 않으므로 고정본도 지운다. */
function bpulse_share_close(PDO $pdo, int $id): void {
    $pdo->prepare("UPDATE bpulse_share SET revoked_at = ?, snapshot_enc = '' WHERE id = ?")->execute([date('Y-m-d H:i:s'), $id]);
}

/** 고른 사람들을 비공개로 되돌린다. 이 기간의 공유를 상대와 상관없이 모두 거둔다. */
function bpulse_share_private(PDO $pdo, int $periodId, mixed $subjects): void {
    bpulse_period($pdo, $periodId);
    if (!is_array($subjects) || !$subjects) throw new BpulseError('누구의 결과를 비공개로 할지 골라 주세요', 422);
    foreach ($subjects as $id) if (!is_int($id)) throw new BpulseError('잘못된 요청입니다', 422);
    $pdo->beginTransaction();
    try {
        foreach (bpulse_rows($pdo, 'SELECT id, subject_id FROM bpulse_share WHERE period_id = ? AND revoked_at IS NULL', [$periodId]) as $s) {
            if (in_array((int)$s['subject_id'], $subjects, true)) bpulse_share_close($pdo, (int)$s['id']);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function bpulse_share_revoke(PDO $pdo, int $periodId, int $id): void {
    if (!bpulse_rows($pdo, 'SELECT 1 FROM bpulse_share WHERE id = ? AND period_id = ? AND revoked_at IS NULL', [$id, $periodId])) {
        throw new BpulseError('없는 공유입니다', 404);
    }
    bpulse_share_close($pdo, $id);
}

/** 대표 화면의 공유 목록 */
function bpulse_shares_of(PDO $pdo, int $periodId): array {
    bpulse_period($pdo, $periodId);
    $viewers = [];
    foreach (bpulse_rows($pdo, 'SELECT v.share_id, u.name FROM bpulse_share_viewer v JOIN bpulse_share s ON s.id = v.share_id
                                  JOIN portal_users u ON u.id = v.user_id WHERE s.period_id = ? ORDER BY u.name, u.id', [$periodId]) as $v) {
        $viewers[(int)$v['share_id']][] = $v['name'];
    }
    return array_map(static fn ($s) => [
        'id' => (int)$s['id'], 'subject_id' => (int)$s['subject_id'], 'name' => $s['name'], 'audience' => $s['audience'],
        'viewers' => $viewers[(int)$s['id']] ?? [], 'depth' => $s['depth'], 'show_reason' => (int)$s['show_reason'] === 1,
        'score' => json_decode(dec_token($s['snapshot_enc']), true)['score'] ?? null, 'created_at' => $s['created_at'],
    ], bpulse_rows($pdo, 'SELECT s.*, u.name FROM bpulse_share s JOIN portal_users u ON u.id = s.subject_id
                           WHERE s.period_id = ? AND s.revoked_at IS NULL ORDER BY u.name, s.subject_id, s.id', [$periodId]));
}
