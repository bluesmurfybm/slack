<?php
/**
 * 포털(blue-iWorks) 세션/인증 헬퍼.
 *  - slack 모듈도 PHP 세션을 쓰므로 쿠키명/저장경로를 분리해 서로 겹치지 않게 함.
 */

/* 모든 진입점이 이 파일을 거친다. 시간대를 여기서 못 박아 둔다.
   php.ini 에 date.timezone 이 없으면 PHP 는 UTC 로 돌고, MySQL 은 서버 시간대로
   돈다. 그러면 자정부터 아홉 시간 동안 두 쪽의 '오늘' 이 하루 어긋나
   D-day 가 하루씩 틀리고 공지 노출 기간도 맞지 않는다.
   learn/dti/moodle 은 이미 각자 이렇게 하고 있었다. */
date_default_timezone_set('Asia/Seoul');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/crypto.php';   // enc_token(), dec_token()

// 로그인 유지(자동로그인): 로그아웃 전까지 30일 슬라이딩 만료 — 방문할 때마다 갱신.
$SESS_LIFETIME = 60 * 60 * 24 * 30;

// 개인 API 토큰으로 온 요청은 세션 파일·쿠키를 만들지 않는다
if (!portal_auth_via_token() && session_status() === PHP_SESSION_NONE) {
    // 세션 저장 경로는 포털 루트다. core/ 로 옮기면 열려 있던 세션을 못 찾아
        // 전원이 로그아웃된다.
        $sessDir = dirname(__DIR__) . '/.sessions';
    if (!is_dir($sessDir)) @mkdir($sessDir, 0777, true);
    if (is_dir($sessDir) && is_writable($sessDir)) {
        session_save_path($sessDir);
    }
    ini_set('session.gc_maxlifetime', $SESS_LIFETIME);
    session_name('BLUEIWORK_SESSID');
    session_set_cookie_params(['lifetime' => $SESS_LIFETIME, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    // 방문 시마다 쿠키 만료 갱신 → "자동 로그인" 체크한 세션만 로그아웃 전까지 유지.
    // 체크 안 했으면(remember=false) 세션쿠키(브라우저 종료 시 만료)로 그대로 둔다.
    if (isset($_COOKIE[session_name()]) && !empty($_SESSION['portal_uid']) && !empty($_SESSION['remember'])) {
        setcookie(session_name(), session_id(), [
            'expires'  => time() + $SESS_LIFETIME,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

/**
 * 로그인 직후 호출: "자동 로그인" 체크 여부에 따라 세션 쿠키 수명을 정한다.
 *  - true  → 30일 슬라이딩 유지(로그아웃 전까지)
 *  - false → 세션 쿠키(브라우저 닫으면 로그아웃)
 */
function set_session_persistence($remember) {
    global $SESS_LIFETIME;
    $_SESSION['remember'] = (bool)$remember;
    setcookie(session_name(), session_id(), [
        'expires'  => $remember ? time() + $SESS_LIFETIME : 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * Authorization 헤더의 Bearer 값. 없으면 ''.
 * @return string
 */
function portal_bearer_token() {
    // Apache CGI·FPM 은 헤더를 REDIRECT_ 로 옮긴다
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        $h = array_change_key_case(getallheaders())['authorization'] ?? '';
    }
    return preg_match('~^\s*Bearer\s+(\S+)\s*$~i', $h, $m) ? $m[1] : '';
}

/**
 * 토큰이 평문으로 오가지 않을 요청인가.
 * @return bool
 */
function portal_request_is_https() {
    // X-Forwarded-Proto 는 리버스 프록시 뒤에서 온다
    if ((!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') return true;
    // localhost 는 개발용으로 인정한다
    $host = trim(strtolower((string)parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)), '[]');
    return in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.localhost');
}

/**
 * 이번 요청이 개인 API 토큰으로 들어왔는가.
 * @return bool
 */
function portal_auth_via_token() {
    return portal_bearer_token() !== '';
}

/**
 * API 토큰의 주인.
 * @return array|null
 */
function portal_token_user() {
    static $user = false;
    if ($user === false) {
        $user = null;
        $token = portal_bearer_token();
        if ($token !== '' && portal_request_is_https()) {
            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
            $now = time();
            $found = portal_token_lookup(portal_db(), $token, $method, defined('PORTAL_API_SCOPES') ? PORTAL_API_SCOPES : [], $ip, $now);
            if ($found['temp']) {
                portal_api_temp_token_log(portal_db(), $found['temp'], $method, $_SERVER['REQUEST_URI'] ?? '', $ip, $now);
                if ($found['temp']['result'] !== 'ok') portal_api_deny($found['temp']['result']);
            }
            $user = $found['user'];
        }
    }
    return $user;
}

/**
 * 임시 토큰으로 쓸 수 없는 요청을 403 으로 끝낸다.
 * @param string $result
 */
function portal_api_deny($result) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    $error = $result === 'expired' ? '만료된 토큰입니다' : '이 토큰으로 쓸 수 없는 API 입니다';
    echo json_encode(['error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
}

function current_portal_user() {
    if (portal_auth_via_token()) return portal_token_user();

    $uid = $_SESSION['portal_uid'] ?? null;
    if (!$uid) return null;
    $stmt = portal_db()->prepare("SELECT * FROM portal_users WHERE id = ?");
    $stmt->execute([$uid]);
    $row = $stmt->fetch();
    if ($row) refresh_sso_cookie($row['email'], $row['name'], user_color($row));
    return $row ?: null;
}

/** 저장된 고유색이 없으면(신규 계정 등) 이름 해시로 색을 만들어 폴백 */
function user_color($u) {
    if (!empty($u['color'])) return $u['color'];
    $h = 0;
    foreach (preg_split('//u', $u['name'] ?? '?', -1, PREG_SPLIT_NO_EMPTY) as $ch) {
        $h = ($h * 31 + mb_ord($ch)) % 360;
    }
    return "hsl($h,58%,52%)";
}

/**
 * 아직 초기 비번(blue$123) 그대로면 true — 대시보드/book/slack 등 어디로도 못 가게 정보수정
 * 페이지에 강제로 묶어둬야 함. 슬랙 토큰 미등록은 별도 조건(need_token) — book은 토큰 없이도
 * 써야 하므로 여기 포함하지 않는다.
 */
function needs_setup($u) {
    return password_verify('blue$123', $u['pw_hash']);
}

/** 다른 언어/프로세스 앱이 검증할 수 있는 공유 시크릿 (git 제외, 최초 실행 시 1회 생성).
 *  book 이 파이썬이던 때 '../sso_secret.key' 로 읽던 것이다. 지금은 읽는 모듈이 없지만,
 *  다른 프로세스 모듈이 다시 생기면 같은 자리를 읽게 하면 된다. */
function sso_secret() {
    static $secret = null;
    if ($secret !== null) return $secret;
    $path = dirname(__DIR__) . '/sso_secret.key';
    if (!is_file($path)) {
        file_put_contents($path, bin2hex(random_bytes(32)));
    }
    $secret = trim((string)file_get_contents($path));
    return $secret;
}

/** base64url — setcookie()가 값을 urlencode 하므로 +,/,= 가 없는 안전한 문자만 쓴다 */
function b64url_encode($s) {
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/**
 * 별도 프로세스/언어로 떠 있는 모듈이 "로그인 사용자 = 이 이메일" 을 신뢰할 수 있도록
 * HMAC 서명 쿠키를 심는다. 같은 호스트(포트만 다름)면 브라우저가 자동으로 같이 보내준다.
 * (book 이 파이썬이던 때 쓰던 것. 지금 검증하는 모듈은 없다.)
 */
function issue_sso_cookie($email, $name, $color = '') {
    global $SESS_LIFETIME;
    // 서명 내부 만료는 항상 넉넉하게(상한선일 뿐) — 실제 유지 여부는 쿠키 자체의 수명이 결정한다.
    $exp     = time() + $SESS_LIFETIME;
    $inner   = $email . "\t" . $name . "\t" . $color . "\t" . $exp;
    $payload = b64url_encode($inner);
    $sig     = hash_hmac('sha256', $payload, sso_secret());
    $cookieExp = !empty($_SESSION['remember']) ? $exp : 0;   // 자동 로그인 아니면 세션쿠키
    setcookie('blueiwork_id', $payload . '.' . $sig, [
        'expires'  => $cookieExp,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clear_sso_cookie() {
    setcookie('blueiwork_id', '', ['expires' => time() - 3600, 'path' => '/']);
}

/** current_portal_user() 호출 때마다 SSO 쿠키도 같이 슬라이딩 갱신.
 *  상단바(slack/header.php 등)는 HTML 을 내보내는 중간에 current_portal_user() 를 다시 부른다.
 *  그때는 이미 헤더가 나가 setcookie() 가 경고만 내므로 건너뛴다 — 같은 요청 앞쪽의
 *  require_login()/require_portal_login() 에서 이미 한 번 갱신했다. */
function refresh_sso_cookie($email, $name, $color = '') {
    if (isset($_COOKIE['blueiwork_id']) && !headers_sent()) {
        issue_sso_cookie($email, $name, $color);
    }
}

/** 로그인 안 돼 있으면 401 JSON 응답 후 종료, 돼 있으면 사용자 행 반환 */
function require_portal_login() {
    $u = current_portal_user();
    if (!$u) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => '로그인이 필요합니다'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    return $u;
}

/**
 * 브라우저 세션으로 로그인한 사용자 행.
 * @return array
 */
function require_session_login() {
    if (portal_auth_via_token()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => '이 작업은 브라우저 로그인으로만 할 수 있습니다'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    return require_portal_login();
}
