<?php
/**
 * 출장여비 슬랙 알림 — 새 청구서가 들어오면 승인 관리자에게 슬랙 DM(2026-12-08).
 * 포털 알림함·웹 푸시(lib/notify.php, bl_notify_trip)와 따로 간다 — 그쪽은 그대로 두고 슬랙만 더한다.
 *
 * 봇은 따로 만들지 않고 BlueCart 와 같은 blue_inbox 봇을 쓴다. 토큰은 아래 순서로 찾는다.
 *   1. 환경변수 BLUEEXPENSE_SLACK_BOT_TOKEN — 출장여비만 다른 봇을 쓰고 싶을 때
 *   2. bc_setting.slack_bot_token          — BlueCart 관리자 화면 > 알림 설정에서 넣은 값.
 *                                            포털 config.php 의 key 로 암호화돼 있어 dec_token 으로 푼다
 *   3. 환경변수 BLUECART_SLACK_BOT_TOKEN    — BlueCart 설정 파일 쪽 값
 * 필요 스코프는 BlueCart 와 같다: chat:write, users:read, users:read.email
 *
 * 토큰이 없으면(로컬 시험) 보내지 않고 PHP 오류 로그에 '[BlueExpense] slack(미발송)' 으로 내용을 남긴다.
 * 보내기는 응답을 돌려준 뒤(shutdown)에 해서 저장이 늦어지지 않는다. 실패는 오류 로그에만 남긴다.
 */

require_once __DIR__ . '/../../core/auth.php';   // dec_token — 포털 개인 토큰과 같은 AES-256-GCM

const BL_SLACK_API    = 'https://slack.com/api/';
const BL_SLACK_SENDER = 'BlueExpense';
const BL_SLACK_ICON   = ':airplane:';

function bl_slack_token(PDO $pdo) {
    static $tok = null;
    if ($tok !== null) return $tok;
    $v = trim((string)getenv('BLUEEXPENSE_SLACK_BOT_TOKEN'));
    if ($v === '') {
        try {
            $st = $pdo->prepare('SELECT v FROM bc_setting WHERE k = ?');
            $st->execute(['slack_bot_token']);
            $enc = (string)($st->fetchColumn() ?: '');
            if ($enc !== '') $v = trim((string)dec_token($enc));
        } catch (Throwable $e) {
            // BlueCart 테이블이 없는 곳 — 다음 후보로
        }
    }
    if ($v === '') $v = trim((string)getenv('BLUECART_SLACK_BOT_TOKEN'));
    return $tok = $v;
}

function bl_slack_api($token, $method, array $params) {
    $ch = curl_init(BL_SLACK_API . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => 5,   // 청구 저장 응답이 이것만큼 늦어진다 — 길게 잡지 않는다
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: application/x-www-form-urlencoded; charset=utf-8'],
    ]);
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($body === false) throw new RuntimeException('슬랙 호출 실패: ' . $err);
    $json = json_decode((string)$body, true);
    if (!is_array($json) || empty($json['ok'])) throw new RuntimeException('슬랙 오류: ' . ($json['error'] ?? 'unknown'));
    return $json;
}

/** 승인 관리자들 — 이메일, 이름, 슬랙 이메일(포털 마이페이지에 따로 적어 둔 값이 있으면 그것) */
function bl_approvers(PDO $pdo) {
    $out = [];
    foreach ($pdo->query("SELECT email FROM bl_travel_roles WHERE role = '" . ROLE_APPROVER . "'")->fetchAll(PDO::FETCH_COLUMN) as $email) {
        $name = ''; $slack = '';
        try {
            $st = $pdo->prepare('SELECT name, slack_email FROM portal_users WHERE email = ?');
            $st->execute([$email]);
            if ($u = $st->fetch(PDO::FETCH_ASSOC)) { $name = (string)$u['name']; $slack = trim((string)$u['slack_email']); }
        } catch (Throwable $e) {}
        $out[] = ['email' => $email, 'name' => $name, 'slack' => $slack !== '' ? $slack : $email];
    }
    return $out;
}

/** 출장여비 화면 주소 — 지금 요청이 들어온 주소를 그대로 따른다(운영·로컬 모두) */
function bl_travel_url() {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host === '') return '';
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/blueledger/api.php')), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir . '/travel.php';
}

function bl_slack_esc($s) {
    return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string)$s);
}

/** 승인 요청 메시지 — BlueCart·DTI 알림과 같은 모양(굵은 제목 한 줄 + 가운뎃점 목록) */
function bl_approval_text(array $t) {
    $e = 'bl_slack_esc';
    $lines = [BL_SLACK_ICON . ' *[출장여비] 승인 요청*'];
    $who = $e($t['traveler']);
    if (trim((string)($t['companions'] ?? '')) !== '') $who .= ' (동행 ' . $e($t['companions']) . ')';
    $lines[] = '• 출장자: ' . $who;
    $lines[] = '• 출장일: ' . $e($t['trip_date']) . ' · ' . $e($t['period'] ?: '당일');
    $lines[] = '• 출장지: ' . $e($t['place']);
    if (trim((string)($t['purpose'] ?? '')) !== '') $lines[] = '• 목적: ' . $e(mb_substr((string)$t['purpose'], 0, 120));
    $lines[] = '• 금액: ' . number_format((int)$t['total']) . '원';
    if (($t['created_by_name'] ?? '') !== '' && $t['created_by_name'] !== $t['traveler']) $lines[] = '• 작성: ' . $e($t['created_by_name']);
    $url = bl_travel_url();
    if ($url !== '') $lines[] = '<' . $url . '|출장여비 화면에서 승인하기>';
    return implode("\n", $lines);
}

/** 새 청구서 → 응답을 돌려준 뒤 승인 관리자에게 슬랙 DM */
function bl_slack_new_trip(PDO $pdo, array $trip, array $me) {
    register_shutdown_function(function () use ($pdo, $trip, $me) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        bl_slack_approval($pdo, $trip, $me);
    });
}

/**
 * 승인 관리자에게 DM. 본인이 낸 청구는 본인에게 보내지 않는다.
 * 반환: 보낸(또는 로컬에서 보냈을) 사람 수. 예외를 밖으로 내지 않는다.
 */
function bl_slack_approval(PDO $pdo, array $trip, array $me) {
    try {
        $text = bl_approval_text($trip);
        $plain = preg_replace('/[*<>]/', '', strtok($text, "\n"));   // 알림 배너·미리보기에 보이는 한 줄
        $token = bl_slack_token($pdo);
        $sent = 0;
        foreach (bl_approvers($pdo) as $a) {
            if (strcasecmp($a['email'], (string)$me['email']) === 0) continue;
            if ($token === '') {
                error_log('[BlueExpense] slack(미발송 — 봇 토큰 없음) to=' . $a['slack'] . "\n" . $text);
                $sent++;
                continue;
            }
            try {
                $uid = bl_slack_api($token, 'users.lookupByEmail', ['email' => $a['slack']])['user']['id'] ?? '';
                if ($uid === '') throw new RuntimeException('슬랙 사용자를 찾지 못함');
                $params = ['channel' => $uid, 'text' => $plain,
                           'blocks' => json_encode([['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $text]]], JSON_UNESCAPED_UNICODE)];
                try {
                    bl_slack_api($token, 'chat.postMessage', $params + ['username' => BL_SLACK_SENDER, 'icon_emoji' => BL_SLACK_ICON]);
                } catch (RuntimeException $e) {
                    // 보낸 사람 이름은 chat:write.customize 가 있어야 한다. 없으면 이름 없이 다시 보낸다
                    if (strpos($e->getMessage(), 'missing_scope') === false) throw $e;
                    bl_slack_api($token, 'chat.postMessage', $params);
                }
                $sent++;
            } catch (Throwable $e) {
                error_log('[BlueExpense] slack 승인 알림 실패 (' . $a['slack'] . '): ' . $e->getMessage());
            }
        }
        return $sent;
    } catch (Throwable $e) {
        error_log('[BlueExpense] slack 승인 알림 실패: ' . $e->getMessage());
        return 0;
    }
}
