<?php
/**
 * BlueVegas 인증 가드 + 상수.
 *
 *  사내에서 재미로 하는 사다리·돌림판·카드 뽑기다. 포털 세션을 그대로 쓰고(blueledger 와 같은 방식)
 *  참가자 명단도 portal_users 에서 고른다.
 *
 *  권한은 둘뿐이다.
 *   - 누구나: 판을 만들고, 모든 판과 결과를 본다
 *   - 만든 사람 · 포털 관리자: 그 판을 고치고, 추첨하고, 지급 표시를 한다
 *  추첨이 끝난 판은 누구도 고칠 수 없고, 지우는 것도 포털 관리자만 한다 — 결과가 마음에 안 든다고
 *  다시 돌리거나 지우면 재미가 없어진다.
 */

date_default_timezone_set('Asia/Seoul');
require_once __DIR__ . '/../core/auth.php';    // 세션 시작 + current_portal_user()
require_once __DIR__ . '/../core/board.php';   // board_is_admin() — 포털 관리자 명단
require_once __DIR__ . '/lib/http.php';
require_once __DIR__ . '/db.php';

const BV_MODULE_KEY = 'bluevegas';   // core/worksystems.json 의 key 와 같아야 한다
// 놀이 종류·인원 제한 같은 상수는 lib/games.php 에 있다(시험이 가드 없이 그 파일만 싣는다)

/** 화면(HTML)용 — 미로그인이면 포털 로그인 화면으로 보낸다 */
function bv_require_page_login() {
    $u = current_portal_user();
    if (!$u) {
        header('Location: ../index.php?need_login=' . BV_MODULE_KEY);
        exit;
    }
    return $u;
}

/** API 용 — 로그인했으면 ['id','email','name','color','admin'], 아니면 null */
function bv_identity() {
    static $ident = null;
    static $done  = false;
    if ($done) return $ident;
    $done = true;
    $u = current_portal_user();
    if ($u) {
        $email = strtolower($u['email']);
        $ident = [
            'id'    => (int)$u['id'],
            'email' => $email,
            'name'  => $u['name'],
            'color' => user_color($u),
            'admin' => (bool)board_is_admin($email),
        ];
    }
    return $ident;
}

/** 참가자로 고를 수 있는 포털 구성원 */
function bv_members(PDO $pdo) {
    static $rows = null;
    if ($rows !== null) return $rows;
    $rows = $pdo->query("SELECT name, LOWER(email) AS email FROM portal_users WHERE " . portal_bot_hide_sql('email') . " ORDER BY name, id")->fetchAll(PDO::FETCH_ASSOC);
    return $rows;
}

/* ---------- CSRF ---------- 쓰기 요청은 모두 X-CSRF-Token 머리를 싣는다(화면이 meta 로 받는다) */
function bv_csrf_token() {
    if (empty($_SESSION['bv_csrf'])) $_SESSION['bv_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['bv_csrf'];
}

function bv_verify_csrf() {
    $sent = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($sent === '' || !hash_equals((string)($_SESSION['bv_csrf'] ?? ''), $sent)) {
        throw new BvError('화면이 오래되었습니다. 새로고침한 뒤 다시 해 주세요', 419);
    }
}
