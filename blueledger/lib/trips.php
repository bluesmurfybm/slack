<?php
/**
 * 출장여비 청구서 — 조회·저장·삭제와 권한 판정.
 *
 * 화면은 파이썬 버전과 같은 camelCase 객체를 주고받는다(traveler, date, etcNote …).
 * DB 컬럼과의 대응은 bl_trip_out() 한 곳에만 둔다.
 */

/** DB 행 → 화면 객체 */
function bl_trip_out(array $r) {
    $rc = json_decode((string)$r['receipts'], true);
    $receipts = [];
    foreach (RC_KINDS as $k) $receipts[$k] = is_array($rc[$k] ?? null) ? $rc[$k] : [];
    return [
        'id' => $r['id'], 'traveler' => $r['traveler'], 'companions' => $r['companions'],
        'companionCount' => (int)$r['companion_count'], 'date' => $r['trip_date'], 'period' => $r['period'],
        'place' => $r['place'], 'purpose' => $r['purpose'], 'mode' => $r['mode'], 'km' => (float)$r['km'],
        'transport' => (int)$r['transport'], 'toll' => (int)$r['toll'], 'meal' => (int)$r['meal'],
        'lodging' => (int)($r['lodging'] ?? 0), 'lodgingNights' => (int)($r['lodging_nights'] ?? 0), 'lodgingPeople' => (int)($r['lodging_people'] ?? 0),
        'etc' => (int)$r['etc'], 'etcNote' => $r['etc_note'], 'total' => (int)$r['total'],
        'receipts' => $receipts,
        'approval' => $r['approval'], 'approver' => $r['approver'], 'approvedAt' => $r['approved_at'],
        'status' => $r['status'], 'handler' => $r['handler'], 'processedAt' => $r['processed_at'],
        'payMethod' => $r['pay_method'], 'note' => $r['note'], 'source' => $r['source'],
        'createdBy' => $r['created_by_name'], 'createdAt' => $r['created_at'], 'updatedAt' => $r['updated_at'],
        'staffUpdatedAt' => $r['staff_updated_at'], 'reviewedAt' => $r['reviewed_at'],
        'rejectReason' => (string)($r['reject_reason'] ?? ''),
    ];
}

/** 직원은 본인이 올렸거나 본인이 출장자인 건만 본다 */
function bl_is_mine(array $row, array $me) {
    return ($row['created_by'] !== '' && $row['created_by'] === $me['email'])
        || $row['traveler'] === $me['name'];
}

function bl_visible_trips(PDO $pdo, array $me) {
    if (bl_can_see_all($me)) {
        $rows = $pdo->query("SELECT * FROM bl_travel_trips ORDER BY trip_date, id")->fetchAll();
    } else {
        $st = $pdo->prepare("SELECT * FROM bl_travel_trips WHERE created_by=? OR traveler=? ORDER BY trip_date, id");
        $st->execute([$me['email'], $me['name']]);
        $rows = $st->fetchAll();
    }
    return array_map('bl_trip_out', $rows);
}

function bl_fetch_trip(PDO $pdo, $id, $lock = false) {
    $st = $pdo->prepare("SELECT * FROM bl_travel_trips WHERE id=?" . ($lock ? bl_for_update($pdo) : ''));
    $st->execute([(string)$id]);
    return $st->fetch() ?: null;
}

/**
 * 저장(새로 쓰기·고치기·승인·정산이 모두 여기로 온다). 누가 무엇을 바꿀 수 있는지:
 *  - 관리자(정산): 내용 + 정산. 승인 칸은 대표가 고른 결과를 보기만 한다(보내도 무시)
 *  - 관리자(승인): 승인 칸(승인/반려·승인자·승인일). 그리고 구성원처럼 본인 청구를 쓰고,
 *                 승인대기일 때 고친다. 남의 청구 내용 칸은 보내도 무시한다
 *  - 구성원     : 본인 청구의 내용만, 승인대기일 때만. 승인·정산 칸은 보내도 무시한다
 */
function bl_save_trip(PDO $pdo, array $me, array $body) {
    $id   = trim((string)($body['id'] ?? ''));
    $data = is_array($body['data'] ?? null) ? $body['data'] : [];
    $role = $me['role'];
    $now  = now_stamp();

    $pdo->beginTransaction();
    try {
        $prev = $id !== '' ? bl_fetch_trip($pdo, $id, true) : null;
        if ($id !== '' && !$prev) throw new BlError('청구서를 찾을 수 없습니다. 이미 삭제되었을 수 있습니다', 404);

        if (!$prev) {
            $row = [
                'id' => 't' . bin2hex(random_bytes(6)), 'approval' => '승인대기', 'status' => '미처리',
                'created_by' => $me['email'], 'created_by_name' => $me['name'], 'created_at' => $now,
                'receipts' => null, 'source' => '', 'staff_updated_at' => '', 'reviewed_at' => '',
                'approver' => '', 'approved_at' => '', 'handler' => '', 'processed_at' => '',
                'pay_method' => '', 'note' => '', 'companion_count' => 0, 'reject_reason' => '', 'lodging_nights' => 0, 'lodging_people' => 0,
            ];
        } else {
            $row = $prev;
            if ($role === ROLE_STAFF) {
                if (!bl_is_mine($prev, $me)) throw new BlError('본인 청구만 고칠 수 있습니다', 403);
                if ($prev['approval'] !== '승인대기') throw new BlError('승인된 청구는 고칠 수 없습니다. 관리자에게 알려 주세요', 403);
            }
        }

        // 승인 관리자는 구성원 화면에서 본인 청구를 쓴다. 관리자 화면에서 남의 청구를 승인할 때 같이 오는
        // 내용 칸은 무시한다(던지지 않는다 — 승인 저장이 막히면 안 된다).
        $ownEditable = !$prev || (bl_is_mine($prev, $me) && $prev['approval'] === '승인대기');
        if ($role === ROLE_ADMIN || $role === ROLE_STAFF || ($role === ROLE_APPROVER && $ownEditable)) {
            bl_apply_content($pdo, $row, $data, $me, $prev);
            if ($role !== ROLE_ADMIN) $row['staff_updated_at'] = $now;
        }
        // 승인·반려는 승인 관리자와 정산 관리자 둘 다 한다(2026-10-26 지안 님 요청 — 화면 아래 [반려][승인]).
        // 정산 관리자의 '청구서 저장'에도 승인 칸이 같이 오지만 상태가 그대로면 아무것도 바꾸지 않는다
        if ($role === ROLE_APPROVER || $role === ROLE_ADMIN) {
            $before = [$row['approval'], $row['approver'], $row['approved_at']];
            if (array_key_exists('approval', $data) && (string)$data['approval'] !== ($prev['approval'] ?? '승인대기')) {
                $a = (string)$data['approval'];
                if (!in_array($a, APPROVALS, true)) throw new BlError('승인 상태가 올바르지 않습니다', 400);
                $row['approval'] = $a;
                if (array_key_exists('approvedAt', $data)) $row['approved_at'] = to_date_str($data['approvedAt']);
            }
            // 승인자는 고를 수 없다 — 승인 관리자가 누르면 본인 이름, 정산 관리자가 누르면 설정의 승인자(김호영).
            // 승인대기로 되돌리면 비운다
            $who = $role === ROLE_APPROVER ? $me['name'] : (bl_settings($pdo)['approverName'] ?? '김호영');
            if ($row['approval'] === '승인대기') $row['approver'] = '';
            elseif ($before[0] !== $row['approval'] || $row['approver'] === '') $row['approver'] = $who;
            // 반려 사유 — 청구자에게 보인다. 새로 반려할 때는 꼭 적어야 하고, 반려가 아니게 되면 비운다(2026-11-13)
            if ($row['approval'] === '반려') {
                if (array_key_exists('rejectReason', $data)) $row['reject_reason'] = clip(trim((string)$data['rejectReason']), 500);
                if ($before[0] !== '반려' && trim((string)($row['reject_reason'] ?? '')) === '') throw new BlError('반려 사유를 입력해 주세요', 400);
            } else {
                $row['reject_reason'] = '';
            }
            if ($before !== [$row['approval'], $row['approver'], $row['approved_at']]) $row['reviewed_at'] = $now;
        }
        if ($role === ROLE_ADMIN) {
            if (array_key_exists('status', $data)) {
                $s = (string)$data['status'];
                if (!in_array($s, STATUSES, true)) throw new BlError('처리 상태가 올바르지 않습니다', 400);
                $row['status'] = $s;
            }
            // 처리자는 고를 수 없다 — 설정의 정산 처리자(김지안)로 고정. 미처리로 되돌리면 비운다.
            // 이미 처리완료였던 옛 기록은 그때 처리자(김태주·이승민 등)를 그대로 둔다
            if ($row['status'] !== '처리완료') $row['handler'] = '';
            elseif (($prev['status'] ?? '') !== '처리완료' || $row['handler'] === '') $row['handler'] = bl_settings($pdo)['handlerName'] ?? '김지안';
            if (array_key_exists('processedAt', $data)) $row['processed_at'] = to_date_str($data['processedAt']);
            if (array_key_exists('payMethod', $data))   $row['pay_method']   = clip($data['payMethod'], 30);
            if (array_key_exists('note', $data))        $row['note']         = clip($data['note'], 500);
        }

        if (trim((string)($row['traveler'] ?? '')) === '' || ($row['trip_date'] ?? '') === '' || trim((string)($row['place'] ?? '')) === '') {
            throw new BlError('출장자, 출장일, 출장지는 꼭 입력해야 합니다', 400);
        }
        $row['total'] = (int)$row['transport'] + (int)$row['toll'] + (int)($row['lodging'] ?? 0) + (int)$row['meal'] + (int)$row['etc'];
        $row['updated_at'] = $now;

        bl_write_trip($pdo, $row, (bool)$prev);
        bl_link_files($pdo, $row);
        $pdo->commit();
        bl_notify_trip($me, $prev, $row);
        // 새 청구서 → 승인 관리자에게 슬랙 DM. 응답을 돌려준 뒤 보내고, 실패해도 청구는 그대로 남는다(2026-12-08)
        if (!$prev) bl_slack_new_trip($pdo, $row, $me);
        return $row['id'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** 청구 내용 칸(출장 정보·명세·영수증) */
function bl_apply_content(PDO $pdo, array &$row, array $d, array $me, $prev) {
    $map = ['traveler' => 60, 'companions' => 500, 'place' => 200, 'purpose' => 500, 'mode' => 50, 'etcNote' => 300];
    $col = ['traveler' => 'traveler', 'companions' => 'companions', 'place' => 'place', 'purpose' => 'purpose', 'mode' => 'mode', 'etcNote' => 'etc_note'];
    foreach ($map as $k => $len) {
        if (array_key_exists($k, $d)) $row[$col[$k]] = clip($d[$k], $len);
        elseif (!$prev) $row[$col[$k]] = '';
    }
    if (array_key_exists('date', $d) || !$prev) $row['trip_date'] = to_date_str($d['date'] ?? '');
    if (array_key_exists('period', $d) || !$prev) {
        $p = clip($d['period'] ?? '당일', 20);
        $row['period'] = $p === '' ? '당일' : $p;
    }
    if (array_key_exists('companionCount', $d)) $row['companion_count'] = max(0, (int)$d['companionCount']);
    if (array_key_exists('km', $d) || !$prev)   $row['km'] = max(0, min(99999, round((float)($d['km'] ?? 0), 1)));
    if (array_key_exists('lodgingNights', $d) || !$prev) $row['lodging_nights'] = max(0, min(99, (int)($d['lodgingNights'] ?? 0)));
    if (array_key_exists('lodgingPeople', $d) || !$prev) $row['lodging_people'] = max(0, min(99, (int)($d['lodgingPeople'] ?? 0)));
    foreach (RC_KINDS as $k) {
        if (array_key_exists($k, $d) || !$prev) $row[$k] = to_won($d[$k] ?? 0);
    }
    if (array_key_exists('receipts', $d) || !$prev) {
        $row['receipts'] = json_encode(bl_clean_receipts($pdo, $d['receipts'] ?? [], $me, $prev), JSON_UNESCAPED_UNICODE);
    }
}

/**
 * 화면이 보낸 영수증 목록을 믿지 않고 서버 기록과 맞춰 본다.
 * 남는 것: 이 청구서에 이미 붙어 있던 파일 + 내가 올렸고 아직 어디에도 안 붙은 파일.
 */
function bl_clean_receipts(PDO $pdo, $in, array $me, $prev) {
    $out = [];
    $st = $pdo->prepare("SELECT * FROM bl_travel_files WHERE id=?");
    foreach (RC_KINDS as $k) {
        $out[$k] = [];
        foreach ((is_array($in[$k] ?? null) ? $in[$k] : []) as $r) {
            $fid = basename((string)($r['id'] ?? ''));
            if ($fid === '') continue;
            $st->execute([$fid]);
            $f = $st->fetch();
            if (!$f) continue;
            $ownTrip = $prev && $f['trip_id'] === $prev['id'];
            $fresh   = $f['trip_id'] === null && ($f['uploaded_by'] === $me['email'] || $me['role'] === ROLE_ADMIN);
            if (!$ownTrip && !$fresh) continue;
            $out[$k][] = ['id' => $fid, 'type' => $f['mime'], 'name' => clip($r['name'] ?? $f['orig_name'], 120)];
        }
    }
    return $out;
}

function bl_write_trip(PDO $pdo, array $row, $exists) {
    $cols = ['traveler', 'companions', 'companion_count', 'trip_date', 'period', 'place', 'purpose', 'mode', 'km',
        'transport', 'toll', 'lodging', 'lodging_nights', 'lodging_people', 'meal', 'etc', 'etc_note', 'total', 'receipts', 'approval', 'approver', 'approved_at',
        'status', 'handler', 'processed_at', 'pay_method', 'note', 'source', 'created_by', 'created_by_name',
        'created_at', 'updated_at', 'staff_updated_at', 'reviewed_at', 'reject_reason'];
    // 나중에 더한 칸을 아직 못 더했으면(ALTER 권한 없음 등) 그 칸은 빼고 저장한다
    $cols = array_values(array_filter($cols, fn($c) => !bl_col_missing('bl_travel_trips', $c)));
    $vals = array_map(fn($c) => $row[$c] ?? '', $cols);
    if ($exists) {
        $set = implode(',', array_map(fn($c) => "`$c`=?", $cols));
        $pdo->prepare("UPDATE bl_travel_trips SET $set WHERE id=?")->execute([...$vals, $row['id']]);
    } else {
        $names = implode(',', array_map(fn($c) => "`$c`", ['id', ...$cols]));
        $qs = implode(',', array_fill(0, count($cols) + 1, '?'));
        $pdo->prepare("INSERT INTO bl_travel_trips ($names) VALUES ($qs)")->execute([$row['id'], ...$vals]);
    }
}

/** 청구서에서 빠진 영수증은 다시 '안 붙음'으로, 들어간 것은 이 청구서로 묶는다 */
function bl_link_files(PDO $pdo, array $row) {
    $rc  = json_decode((string)$row['receipts'], true) ?: [];
    $ids = [];
    foreach (RC_KINDS as $k) {
        foreach ($rc[$k] ?? [] as $r) $ids[$r['id']] = $k;
    }
    $pdo->prepare("UPDATE bl_travel_files SET trip_id=NULL, kind='' WHERE trip_id=?")->execute([$row['id']]);
    $up = $pdo->prepare("UPDATE bl_travel_files SET trip_id=?, kind=? WHERE id=?");
    foreach ($ids as $fid => $k) $up->execute([$row['id'], $k, $fid]);
}

function bl_delete_trip(PDO $pdo, $id) {
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM bl_travel_trips WHERE id=?")->execute([(string)$id]);
    // 파일 본체는 바로 지우지 않는다 — 실수로 지운 청구를 되살릴 때 영수증이 남아 있어야 한다.
    // 어디에도 안 붙은 파일로 돌려놓을 뿐이다.
    $pdo->prepare("UPDATE bl_travel_files SET trip_id=NULL WHERE trip_id=?")->execute([(string)$id]);
    $pdo->commit();
}

/* ---------- CSV ---------- */

function bl_send_csv(array $trips, $year) {
    $fname = '출장여비_' . ($year === 'all' ? '전체' : $year) . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($fname));
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // 엑셀이 한글을 깨지 않게
    fputcsv($out, ['No.', '출장자', '동행자', '동행자수', '출장일', '기간', '출장지', '출장목적', '교통수단', '교통비', '통행료', '숙박비', '숙박(박)', '숙박인원', '식대', '기타', '기타내역', '합계',
        '영수증', '승인', '승인자', '승인일', '처리여부', '처리자', '처리일시', '지급방법', '비고']);
    foreach (array_values($trips) as $i => $t) {
        $rc = 0;
        foreach ($t['receipts'] as $list) $rc += count($list);
        fputcsv($out, [$i + 1, $t['traveler'], $t['companions'], $t['companionCount'], $t['date'], $t['period'], $t['place'], $t['purpose'],
            $t['mode'], $t['transport'], $t['toll'], $t['lodging'], $t['lodgingNights'] ?: '', $t['lodgingPeople'] ?: '', $t['meal'], $t['etc'], $t['etcNote'], $t['total'],
            $rc, $t['approval'], $t['approver'], $t['approvedAt'], $t['status'], $t['handler'], $t['processedAt'], $t['payMethod'], $t['note']]);
    }
    fclose($out);
    exit;
}
