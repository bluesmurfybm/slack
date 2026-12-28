<?php
/**
 * JSON API 공통 — 응답·입력 파싱·오류. blueledger/lib/http.php 와 같은 모양이다.
 * 오류 본문은 {"error": "..."} — 화면(static/play.js)이 그 문장을 그대로 띄운다.
 * 함수 이름은 bv_ 를 붙였다. 한 요청에 두 모듈의 lib 이 함께 실릴 일이 생겨도 겹치지 않게.
 */

class BvError extends Exception {
    public function __construct($message, $code = 400) {
        parent::__construct($message, $code);
    }
}

function bv_send($data, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function bv_fail($message, $status = 400) {
    bv_send(['error' => $message], $status);
}

/** 요청 본문(JSON). 보내지 않았으면 빈 배열. */
function bv_body() {
    static $body = null;
    if ($body !== null) return $body;
    $raw  = file_get_contents('php://input');
    $body = $raw === '' ? [] : json_decode($raw, true);
    if (!is_array($body)) throw new BvError('요청 형식이 올바르지 않습니다', 400);
    return $body;
}

function bv_now() {
    return date('Y-m-d H:i:s');
}

/** '12,000' 처럼 쉼표가 섞여 와도 숫자로. 음수는 0. 1억을 넘기지 않는다(INT 범위·오타 방지). */
function bv_won($v) {
    $n = (float)preg_replace('/[^\d.\-]/', '', (string)$v);
    return $n > 0 ? (int)min(round($n), 100000000) : 0;
}

function bv_clip($v, $len) {
    return mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$v)), 0, $len);
}
