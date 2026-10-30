<?php
/** 신청 1건을 Slack 웹훅으로 알린다. 웹훅이 없거나 실패해도 조용히 넘어간다 — 신청은 이미 저장됐다. */

function book_slack_text(array $rec): string {
    $price = $rec['price'] !== null ? number_format((int)$rec['price']) . '원' : '-';
    $lines = [
        ':books: *새 도서 신청*',
        "• 신청자: {$rec['applicant']}",
        "• 도서: {$rec['title']}" . ($rec['author'] !== '' ? " / {$rec['author']}" : ''),
        "• 구분: {$rec['gubun']}  ·  단가: {$price}",
        "• 신청일: {$rec['date']}",
    ];
    if ($rec['note'] !== '') $lines[] = "• 비고: {$rec['note']}";
    if (!empty($rec['kyobo_url'])) $lines[] = "• 교보문고: {$rec['kyobo_url']}";
    return implode("\n", $lines);
}

function book_notify_slack(?string $webhook, array $rec): void {
    // 조용히 건너뛰되 php 오류 로그에는 이유를 남긴다 — "알림이 안 온다" 를 서버에서 바로 짚을 수 있게
    if (!$webhook) { error_log('[book] 슬랙 알림 건너뜀: book_slack_webhook 이 비어 있다(config.local.php)'); return; }
    if (!function_exists('curl_init')) { error_log('[book] 슬랙 알림 건너뜀: php-curl 확장이 없다'); return; }
    $ch = curl_init($webhook);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
        CURLOPT_POSTFIELDS => json_encode(['text' => book_slack_text($rec)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false || $code !== 200) {
        error_log("[book] 슬랙 알림 실패: HTTP {$code} " . ($err !== '' ? $err : (string)$body));
    }
}
