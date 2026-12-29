<?php
const PORTAL_API_SCOPES = ['GET' => 'me'];

require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/board.php';   // board_bg_pref()
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // 토큰으로는 누구 것인지 조회만 한다
    $u = require_portal_login();
    echo json_encode([
        'name'        => $u['name'],
        'email'       => $u['email'],
        'has_token'   => !empty($u['slack_token_enc']),
        'slack_email' => $u['slack_email'] ?? null,
        'gmail_user'  => $u['gmail_user'] ?? null,
        'has_gmail_pass' => !empty($u['gmail_pass_enc']),
        'needs_setup' => needs_setup($u),
        'color'       => user_color($u),
        'bg_pref'     => board_bg_pref($u),
        'has_api_token' => portal_api_token_get(portal_db(), $u['id'])['has'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
    // 토큰이 새도 비밀번호 등 계정을 바꿀 수 없어야 한다
    $u = require_session_login();
    $body   = json_decode(file_get_contents('php://input'), true) ?: [];
    $fields = [];
    $vals   = [];

    if (!empty($body['name']))  { $fields[] = 'name=?';  $vals[] = trim($body['name']); }
    if (!empty($body['email'])) { $fields[] = 'email=?'; $vals[] = trim($body['email']); }
    if (!empty($body['password'])) {
        $fields[] = 'pw_hash=?';
        $vals[]   = password_hash($body['password'], PASSWORD_DEFAULT);
        // 비밀번호가 샜을 때 그사이 만들어 둔 토큰으로 계속 들어오지 못하게 한다
        portal_api_token_delete(portal_db(), $u['id']);
    }
    if (isset($body['slack_token']) && trim((string)$body['slack_token']) !== '') {
        $fields[] = 'slack_token_enc=?';
        $vals[]   = enc_token(trim($body['slack_token']));
    }
    // 슬랙 계정 이메일. 포털 로그인 이메일과 다른 사람만 적는다.
    //
    // 바로 위 슬랙 토큰과 규칙이 반대다. 토큰은 민감정보라 저장 후 다시 보여
    // 주지 않으므로 빈칸을 '그대로 두기' 로 읽지만, 이 칸은 화면에 원문이 그대로
    // 보이므로 빈칸은 '지우기' 로 읽는다.
    if (isset($body['slack_email'])) {
        $se = trim((string)$body['slack_email']);
        if ($se !== '' && !filter_var($se, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            echo json_encode(['error' => '슬랙 계정 이메일 형식이 올바르지 않습니다'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        // 같은 요청에서 로그인 이메일을 함께 바꿀 수 있으니 새 값과 견준다.
        $base = !empty($body['email']) ? trim((string)$body['email']) : (string)$u['email'];
        // 회사 메일과 같으면 적어 둘 이유가 없다. 같은 사실이 두 군데 있으면
        // 한쪽만 바뀌었을 때 어느 쪽이 맞는지 알 수 없다.
        $fields[] = 'slack_email=?';
        $vals[]   = ($se === '' || strcasecmp($se, $base) === 0) ? null : $se;
    }
    // Gmail 연동. 주소는 화면에 보이는 칸이라 슬랙 계정 이메일처럼 빈칸 = '연동 해제'(비밀번호도 함께 지움),
    // 앱 비밀번호는 슬랙 토큰처럼 다시 보여 주지 않으므로 빈칸 = '그대로 두기' 다.
    $gmailPass = false;   // false = 손대지 않음, null = 지움, 문자열 = 새 암호문
    $gmailAddr = (string)($u['gmail_user'] ?? '');
    if (isset($body['gmail_user'])) {
        $gu = strtolower(trim((string)$body['gmail_user']));
        if ($gu !== '' && !filter_var($gu, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            echo json_encode(['error' => 'Gmail 주소 형식이 올바르지 않습니다'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $fields[] = 'gmail_user=?';
        $vals[]   = $gu === '' ? null : $gu;
        // 주소가 바뀌면 옛 계정의 비밀번호는 쓸모가 없다 — 새 비밀번호가 같이 오지 않으면 비운다.
        if (strcasecmp($gu, $gmailAddr) !== 0) $gmailPass = null;
        $gmailAddr = $gu;
    }
    $gp = preg_replace('/\s+/', '', (string)($body['gmail_pass'] ?? ''));   // Google 은 'abcd efgh …' 처럼 띄어 보여 준다
    if ($gp !== '' && $gmailAddr !== '') $gmailPass = enc_token($gp);
    if ($gmailPass !== false) {
        $fields[] = 'gmail_pass_enc=?';
        $vals[]   = $gmailPass;
    }
    // 대시보드 배경 설정. 화면 우상단 아이콘이 이것만 따로 보낸다.
    if (isset($body['bg_pref'])) {
        require_once __DIR__ . '/../core/board.php';
        $pref = (string)$body['bg_pref'];
        if (!in_array($pref, BG_PREFS, true)) {
            http_response_code(400);
            echo json_encode(['error' => '알 수 없는 배경 설정입니다'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $fields[] = 'bg_pref=?';
        $vals[]   = $pref;
    }
    // 업무 시스템 카드 순서. 카드를 끌어 놓을 때마다 key 배열만 따로 보낸다.
    // 빈 배열이면 '기본 순서로' 를 누른 것 — 비워서 제목순으로 되돌린다.
    if (isset($body['tile_order']) && is_array($body['tile_order'])) {
        require_once __DIR__ . '/../core/board.php';
        require_once __DIR__ . '/../core/worksystems.php';
        $order = board_clean_tile_order($body['tile_order'], work_systems());
        $fields[] = 'tile_order=?';
        $vals[]   = $order ? implode(',', $order) : null;
    }
    // 접어 둔 카드 묶음. 묶음이 늘면 아래쪽 카드가 멀어지므로 접을 수 있게 했다.
    // **사람마다 다른 값이다** — 묶음 자체(전사 공통)는 api/tile_groups.php 가 맡는다.
    if (isset($body['tile_collapsed']) && is_array($body['tile_collapsed'])) {
        require_once __DIR__ . '/../core/board.php';
        $ids = board_clean_collapsed($body['tile_collapsed']);
        $fields[] = 'tile_collapsed=?';
        $vals[]   = $ids ? implode(',', $ids) : null;
    }
    // 업무 시스템 보기 방식. 보기 단추를 누를 때 이것만 따로 보낸다.
    if (isset($body['tile_view'])) {
        $view = is_string($body['tile_view']) ? $body['tile_view'] : '';
        if (!in_array($view, TILE_VIEWS, true)) {
            http_response_code(400);
            echo json_encode(['error' => '알 수 없는 보기 방식입니다'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $fields[] = 'tile_view=?';
        $vals[]   = $view;
    }
    // 즐겨찾는 시스템. 별을 누르거나 즐겨찾기 안에서 끌어 옮길 때 목록을 통째로 보낸다.
    if (isset($body['tile_favs']) && is_array($body['tile_favs'])) {
        require_once __DIR__ . '/../core/worksystems.php';
        $favs = board_clean_tile_order($body['tile_favs'], work_systems());
        $fields[] = 'tile_favs=?';
        $vals[]   = $favs ? implode(',', $favs) : null;
    }
    if (!empty($body['color'])) {
        $color = trim((string)$body['color']);
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            http_response_code(400);
            echo json_encode(['error' => '색상 형식이 올바르지 않습니다 (#rrggbb)'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $fields[] = 'color=?';
        $vals[]   = $color;
    }

    if ($fields) {
        $fields[] = 'updated_at=NOW()';
        $vals[]   = $u['id'];
        try {
            portal_db()->prepare("UPDATE portal_users SET " . implode(', ', $fields) . " WHERE id = ?")
                       ->execute($vals);
        } catch (PDOException $e) {
            http_response_code(409);
            echo json_encode(['error' => '이미 사용 중인 이메일입니다'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $stmt = portal_db()->prepare("SELECT * FROM portal_users WHERE id = ?");
        $stmt->execute([$u['id']]);
        $u = $stmt->fetch();
    }

    echo json_encode([
        'name'        => $u['name'],
        'email'       => $u['email'],
        'has_token'   => !empty($u['slack_token_enc']),
        'slack_email' => $u['slack_email'] ?? null,
        'gmail_user'  => $u['gmail_user'] ?? null,
        'has_gmail_pass' => !empty($u['gmail_pass_enc']),
        'needs_setup' => needs_setup($u),
        'color'       => user_color($u),
        'bg_pref'     => board_bg_pref($u),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'method not allowed'], JSON_UNESCAPED_UNICODE);
