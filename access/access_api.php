<?php
/**
 * Coursemos EnvHub API (포털 로그인 필요)
 *   GET                                → schools JOIN school_access 목록 (?all=1 이면 미사용 학교 포함)
 *   POST {action:save_field}           → 한 칸만 저장(상세 화면의 인라인 편집)
 *   POST {action:create}               → 새 대학 등록: schools 에 넣고 그 id 로 접속 정보까지 생성
 *   POST {action:save}                 → 한 학교의 접속 정보 저장(없으면 생성) + 마스터(schools) 동기화
 *   POST {action:delete}              → 접속 정보만 삭제(학교 자체는 slack/schools 에서 관리하므로 남긴다)
 *   POST {action:notice_seen}          → 그 학교의 변경 알림을 읽음으로
 *   GET  ?recent=1                     → 내가 최근 본 학교 목록
 *   POST {action:view_clear}           → 내 최근 본 학교 기록 삭제(school_id 를 주면 그 학교만)
 *
 * 마스터는 schools 다. 대학명/버전/개발·운영 URL 은 schools 를 고쳐야 하고, 그 외 접속·배포
 * 정보만 school_access 에 들어간다.
 */
const PORTAL_API_SCOPES = ['GET' => 'envhub.read'];

require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/notice_lib.php';

$me = current_portal_user();
if (!$me) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => '로그인이 필요합니다'], JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$COLS = access_cols();

try {
    $pdo = access_db();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        access_session_release();
        // ?hosts=1: 학교별 운영 주소만(비밀값 없음) — 업무현황판이 LMS 링크 도메인과 맞춰 '접속정보' 버튼을 붙일 때
        if (isset($_GET['hosts'])) {
            $rows = $pdo->query("SELECT id AS school_id, name, ops FROM schools WHERE active=1 AND ops <> ''")->fetchAll();
            foreach ($rows as &$r) $r['school_id'] = (int)$r['school_id'];
            unset($r);
            echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (isset($_GET['recent'])) {
            echo json_encode(['ok' => true, 'rows' => access_view_list($pdo, (int)$me['id'], 30)], JSON_UNESCAPED_UNICODE);
            exit;
        }
        // 접속 정보가 아직 없는 학교도 보여야 한다(= 채워 넣어야 할 대상) → schools 기준 LEFT JOIN
        $where = isset($_GET['all']) ? '' : ' WHERE s.active=1';
        // ?school_id=N: 한 학교만(업무현황판 팝업) — 버튼을 누를 때만 받아 모든 학교 비밀번호를 미리 내려보내지 않는다
        $one = isset($_GET['school_id']);
        if ($one) $where = ' WHERE s.id = ' . (int)$_GET['school_id'];
        $sel   = implode(',', array_map(fn($c) => "a.`$c`", $COLS));
        $rows  = $pdo->query("
            SELECT s.id AS school_id, s.name, s.ver, s.dev, s.ops, s.active,
                   a.id AS access_id, {$sel}
            FROM schools s
            LEFT JOIN school_access a ON a.school_id = s.id
            {$where}
            ORDER BY s.ver+0, s.ver, a.sort_no, s.name
        ")->fetchAll();

        foreach ($rows as &$r) {
            $r['school_id'] = (int)$r['school_id'];
            $r['access_id'] = $r['access_id'] === null ? 0 : (int)$r['access_id'];
            $r['active']    = (int)$r['active'];
            foreach ($COLS as $c) $r[$c] = (string)($r[$c] ?? '');
            // 비밀번호는 DB에 암호화돼 있다 — 복사 버튼이 써야 하므로 여기서 풀어 내려보낸다
            foreach (access_secret_cols() as $c) $r[$c] = access_dec($r[$c]);
        }
        unset($r);
        $out = ['ok' => true, 'rows' => $rows];
        if ($one) $out['groups'] = access_field_groups();   // 칸 이름·종류(비밀번호/서식/복사)를 화면과 같게
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        exit;
    }

    $in      = json_decode(file_get_contents('php://input'), true) ?: [];
    $action   = $in['action'] ?? '';
    $schoolId = (int)($in['school_id'] ?? 0);
    $accessId = (int)($in['access_id'] ?? 0);   // 0 이면 이 학교의 첫 접속정보 = 신규

    // 테스트 서버 정보는 형식을 정해 둔 칸이다. 어느 경로(칸 저장·추가·수정)로 오든
    // DB 를 건드리기 전에 먼저 검사한다 — 추가에서 schools 만 들어가고 실패하는 일이 없게.
    if (array_key_exists('test_srv', $in)) $in['test_srv'] = access_norm_test_srv($in['test_srv']);
    if (($in['key'] ?? '') === 'test_srv') $in['value'] = access_norm_test_srv($in['value'] ?? '');
    foreach (['ops_db_srv' => '운영 DB 서버', 'cache_srv' => '캐시 서버', 'session_srv' => '세션 서버'] as $k => $label) {
        if (array_key_exists($k, $in)) $in[$k] = access_norm_ssh_srv($in[$k], $label);
        if (($in['key'] ?? '') === $k) $in['value'] = access_norm_ssh_srv($in['value'] ?? '', $label);
    }
    // 운영 서버 SSH 접속 정보 — 계정 줄의 띄어쓰기를 맞추고 같은 서버가 두 줄이면 거절한다
    if (array_key_exists('ops_srv', $in)) $in['ops_srv'] = access_norm_ops_srv($in['ops_srv']);
    if (($in['key'] ?? '') === 'ops_srv') $in['value'] = access_norm_ops_srv($in['value'] ?? '');
    // 운영 서버 대수도 같은 방식 — 숫자만 받는다
    if (array_key_exists('ops_cnt', $in)) $in['ops_cnt'] = access_norm_count($in['ops_cnt']);
    if (($in['key'] ?? '') === 'ops_cnt') $in['value'] = access_norm_count($in['value'] ?? '');

    // SSO 제품명은 이미 쓰이는 표기로 맞춘다(대소문자·공백만 다른 입력이 다른 제품처럼 보이지 않게)
    if (array_key_exists('ops_sso', $in)) $in['ops_sso'] = access_norm_sso($pdo, $in['ops_sso'], $accessId);
    if (($in['key'] ?? '') === 'ops_sso') $in['value'] = access_norm_sso($pdo, $in['value'] ?? '', $accessId);

    if ($action === 'notice_seen') {
        access_notice_seen((int)$me['id'], $schoolId);
        try {
            access_view_touch($pdo, (int)$me['id'], $schoolId);
        } catch (Throwable $e) {
            error_log('[access] 최근 본 학교 기록: ' . $e->getMessage());
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'view_clear') {
        access_view_clear($pdo, (int)$me['id'], access_view_clear_school_id($in));
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'delete') {
        if ($accessId <= 0) throw new Exception('잘못된 접속정보 id');
        $st = $pdo->prepare("SELECT school_id FROM school_access WHERE id=?");
        $st->execute([$accessId]);
        $delSchool = (int)$st->fetchColumn();
        $pdo->prepare("DELETE FROM school_access WHERE id=?")->execute([$accessId]);
        access_notice_add($me, $delSchool, '접속 정보 삭제', false);
        echo json_encode(['ok' => true]);
        exit;
    }

    // 상세 화면에서 칸 하나만 고쳐 저장한다.
    // 전체 저장(save)과 달리 나머지 칸은 손대지 않는다 — 같은 행을 다른 사람이 고치고 있어도
    // 내가 건드린 칸만 반영되고, 실수로 빈 값이 덮어써지는 일도 없다.
    if ($action === 'save_field') {
        $key = (string)($in['key'] ?? '');
        $val = trim((string)($in['value'] ?? ''));

        // 대학명·버전·URL 은 마스터(schools) 소관이라 그쪽으로 보낸다
        // active(유지보수 여부)도 schools 소관이다 — slack 쪽 '학교 사용 여부'와 같은 값
        // 로그 관리 URL(schools.log)은 이 화면에서 다루지 않는다 — slack 학교 관리에서만 고친다
        $master = ['name' => 'name', 'ver' => 'ver', 'dev' => 'dev', 'ops' => 'ops',
                   'active' => 'active'];
        if (isset($master[$key])) {
            if ($schoolId <= 0) throw new Exception('학교를 선택하세요.');
            if ($key === 'name' && $val === '') throw new Exception('대학(기관)명을 입력하세요.');
            if ($key === 'name') {
                // 추가 때와 같은 규칙 — 이름·버전이 똑같은 학교가 둘이면 가져오기가 짝을 못 짓는다
                $st = $pdo->prepare("SELECT 1 FROM schools a JOIN schools b ON b.id = ?
                                     WHERE a.name = ? AND a.ver = b.ver AND a.id <> b.id LIMIT 1");
                $st->execute([$schoolId, $val]);
                if ($st->fetchColumn()) throw new Exception('같은 이름·버전의 학교가 이미 있습니다: ' . $val);
            }
            if ($key === 'active') $val = (int)!!$val;   // 체크박스 → 0/1
            $col = $master[$key];   // 화이트리스트를 거친 이름만 들어온다
            $st = $pdo->prepare("SELECT `{$col}` FROM schools WHERE id=?");
            $st->execute([$schoolId]);
            $old = (string)$st->fetchColumn();
            $pdo->prepare("UPDATE schools SET `{$col}`=?, updated_at=NOW() WHERE id=?")
                ->execute([$val, $schoolId]);
            foreach (access_notice_changed([$key => $old], [$key => $val]) as $label) access_notice_add($me, $schoolId, $label . ' 수정');
            echo json_encode(['ok' => true]);
            exit;
        }

        if (!in_array($key, $COLS, true)) throw new Exception('수정할 수 없는 항목입니다: ' . $key);
        if ($schoolId <= 0) throw new Exception('학교를 선택하세요.');
        $plain = $val;   // 정리된 값(예: 테스트 서버 정보)을 화면에도 돌려준다
        $old = '';
        if ($accessId > 0) {
            $st = $pdo->prepare("SELECT `{$key}` FROM school_access WHERE id=? AND school_id=?");
            $st->execute([$accessId, $schoolId]);
            $old = (string)$st->fetchColumn();
        }
        if (($in['notify'] ?? true) !== false) {
            foreach (access_notice_changed([$key => $old], [$key => $plain]) as $label) access_notice_add($me, $schoolId, $label . ' 수정');
        }
        if (in_array($key, access_secret_cols(), true)) $val = access_enc($val);

        if ($accessId > 0) {
            $pdo->prepare("UPDATE school_access SET `{$key}`=?, updated_at=NOW() WHERE id=? AND school_id=?")
                ->execute([$val, $accessId, $schoolId]);
            echo json_encode(['ok' => true, 'access_id' => $accessId, 'value' => $plain], JSON_UNESCAPED_UNICODE);
        } else {
            // 접속 정보가 아직 없던 학교 — 이 칸 하나로 행을 만든다
            $pdo->prepare("INSERT INTO school_access (school_id, `{$key}`, created_at, updated_at)
                           VALUES (?, ?, NOW(), NOW())")->execute([$schoolId, $val]);
            echo json_encode(['ok' => true, 'access_id' => (int)$pdo->lastInsertId(), 'value' => $plain], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    // 새 대학 등록 — 마스터인 schools 에 먼저 넣고, 그 id 로 접속 정보를 붙인다.
    // 이 화면에서만 만들고 schools 에 안 넣으면 목록(schools LEFT JOIN)에 아예 안 나온다.
    if ($action === 'create') {
        $name = trim((string)($in['name'] ?? ''));
        $ver  = trim((string)($in['ver'] ?? ''));
        if ($name === '') throw new Exception('대학(기관)명을 입력하세요.');

        // 같은 대학이라도 버전이 다르면 schools 에 따로 있는 게 정상이라(강원대 3.2 / 4.5)
        // 이름만으로는 막지 않고, 이름·버전이 똑같을 때만 막는다.
        $st = $pdo->prepare("SELECT id FROM schools WHERE name=? AND ver=?");
        $st->execute([$name, $ver]);
        if ($dup = $st->fetchColumn()) {
            throw new Exception("이미 등록된 대학입니다. (" . $name . ($ver !== '' ? " / {$ver}" : '') . ")");
        }

        $pdo->prepare("INSERT INTO schools (name, ver, dev, ops, active, created_at, updated_at)
                       VALUES (?, ?, ?, ?, 1, NOW(), NOW())")
            ->execute([
                $name, $ver,
                trim((string)($in['dev'] ?? '')),
                trim((string)($in['ops'] ?? '')),
            ]);
        $schoolId = (int)$pdo->lastInsertId();

        $vals = [];
        foreach ($COLS as $c) $vals[$c] = trim((string)($in[$c] ?? ''));
        foreach (access_secret_cols() as $c) $vals[$c] = access_enc($vals[$c]);
        $sel = implode(',', array_map(fn($c) => "`$c`", $COLS));
        $ph  = implode(',', array_fill(0, count($COLS), '?'));
        $pdo->prepare("INSERT INTO school_access (school_id, {$sel}, created_at, updated_at)
                       VALUES (?, {$ph}, NOW(), NOW())")
            ->execute(array_merge([$schoolId], array_values($vals)));
        access_notice_add($me, $schoolId, '새 대학 등록', false);

        echo json_encode(['ok' => true, 'school_id' => $schoolId, 'access_id' => (int)$pdo->lastInsertId()]);
        exit;
    }

    if ($schoolId <= 0) throw new Exception('학교를 선택하세요.');
    $st = $pdo->prepare("SELECT id FROM schools WHERE id=?");
    $st->execute([$schoolId]);
    if (!$st->fetchColumn()) throw new Exception('없는 학교입니다. (schools.id=' . $schoolId . ')');

    if ($action !== 'save') throw new Exception('알 수 없는 action');

    // 마스터에 속한 값(대학명/버전/URL)은 같은 화면에서 고칠 수 있게 하되 schools 로 넘긴다
    // `log`(로그 관리 URL)는 폼에 없는 칸이라 SET 에서 뺀다 — 넣으면 slack 쪽 값이 빈 칸으로 덮인다
    $name = trim((string)($in['name'] ?? ''));
    if ($name === '') throw new Exception('대학(기관)명을 입력하세요.');
    $st = $pdo->prepare("SELECT name, ver, dev, ops FROM schools WHERE id=?");
    $st->execute([$schoolId]);
    $old = $st->fetch() ?: [];
    if ($accessId > 0) {
        $st = $pdo->prepare("SELECT * FROM school_access WHERE id=? AND school_id=?");
        $st->execute([$accessId, $schoolId]);
        $old += $st->fetch() ?: [];
    }
    $new = ['name' => $name];
    foreach (['ver', 'dev', 'ops'] as $c) $new[$c] = trim((string)($in[$c] ?? ''));
    foreach ($COLS as $c) $new[$c] = trim((string)($in[$c] ?? ''));
    $labels = access_notice_changed($old, $new);
    if ($accessId <= 0) access_notice_add($me, $schoolId, '접속 정보 추가', false);
    elseif ($labels) access_notice_add($me, $schoolId, '수정(' . implode(', ', $labels) . ')');
    $pdo->prepare("UPDATE schools SET name=?, ver=?, dev=?, ops=?, updated_at=NOW() WHERE id=?")
        ->execute([
            $name,
            trim((string)($in['ver'] ?? '')),
            trim((string)($in['dev'] ?? '')),
            trim((string)($in['ops'] ?? '')),
            $schoolId,
        ]);

    $vals = [];
    foreach ($COLS as $c) $vals[$c] = trim((string)($in[$c] ?? ''));
    foreach (access_secret_cols() as $c) $vals[$c] = access_enc($vals[$c]);

    // 한 학교에 접속정보가 두 벌인 경우가 있어서, 어떤 행을 고치는지는 access_id 로 정한다.
    if ($accessId > 0) {
        $set = implode(',', array_map(fn($c) => "`$c`=?", $COLS));
        $pdo->prepare("UPDATE school_access SET {$set}, updated_at=NOW() WHERE id=? AND school_id=?")
            ->execute(array_merge(array_values($vals), [$accessId, $schoolId]));
    } else {
        $sel = implode(',', array_map(fn($c) => "`$c`", $COLS));
        $ph  = implode(',', array_fill(0, count($COLS), '?'));
        $pdo->prepare("INSERT INTO school_access (school_id, {$sel}, created_at, updated_at)
                       VALUES (?, {$ph}, NOW(), NOW())")
            ->execute(array_merge([$schoolId], array_values($vals)));
    }

    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    access_notice_drop();
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
