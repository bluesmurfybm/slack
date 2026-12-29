<?php

/**
 * 잠겨 있어도 닿는 경로는 options·password·redeem·unlock·register 다섯이다. 각자 필요한 확인은 lib/passkey.php 가 한다.
 *
 *   GET    /lock                등록한 기기와 최근 기록(열린 뒤에만)
 *   POST   /lock/options        기기에 보낼 문제 {kind: unlock|approve|register}
 *   POST   /lock/password       첫 기기 등록 전의 비밀번호 확인 {password}
 *   POST   /lock/redeem         새 기기에서 등록 코드 넣기 {code}
 *   POST   /lock/unlock         기기의 답 {id, clientDataJSON, authenticatorData, signature}
 *   POST   /lock/register       새 기기 {id, clientDataJSON, authenticatorData, publicKey, label}
 *   POST   /lock/code           등록 코드 받기(approve 직후에만)
 *   DELETE /lock/code           등록 코드 버리기
 *   POST   /lock/now            지금 잠그기
 *   DELETE /lock/devices/{id}   기기 지우기
 */
function bpulse_route_lock(array $ctx, array $req): array {
    $body = $req['body'];
    $path = $req['method'] . ' ' . implode('/', array_slice($req['seg'], 1));
    switch ($path) {
        case 'POST options':
            return bpulse_json(bpulse_passkey_options($ctx, $body['kind'] ?? null));
        case 'POST password':
            bpulse_enroll_password($ctx, $body['password'] ?? null);
            return bpulse_json(['ok' => true]);
        case 'POST redeem':
            bpulse_code_redeem($ctx, $body['code'] ?? null);
            return bpulse_json(['ok' => true]);
        case 'POST unlock':
            bpulse_passkey_verify($ctx, $body);
            return bpulse_json(['ok' => true]);
        case 'POST register':
            bpulse_passkey_register($ctx, $body);
            return bpulse_json(['ok' => true], 201);
    }

    bpulse_require_unlocked($ctx);
    if ($path === 'POST now') {
        unset($ctx['session']['bpulse_open'], $ctx['session']['bpulse_enroll']);
        return bpulse_json(['ok' => true]);
    }
    if ($path === 'POST code') return bpulse_json(bpulse_code_issue($ctx), 201);
    if ($path === 'DELETE code') {
        bpulse_code_cancel($ctx);
    } elseif (preg_match('#^DELETE devices/(\d+)$#', $path, $m)) {
        bpulse_passkey_remove($ctx, (int)$m[1]);
    } elseif ($path !== 'GET ') {
        throw new BpulseError('없는 API 입니다', 404);
    }

    $uid = $ctx['identity']['id'];
    $log = $ctx['pdo']->prepare('SELECT kind, detail, ip, ua, created_at FROM bpulse_lock_log WHERE user_id = ? ORDER BY id DESC LIMIT 50');
    $log->execute([$uid]);
    return bpulse_json([
        'devices' => array_map(fn($k) => ['id' => (int)$k['id'], 'label' => $k['label'], 'created_at' => $k['created_at'],
            'last_used_at' => $k['last_used_at']], bpulse_passkeys($ctx['pdo'], $uid)),
        'log' => $log->fetchAll(),
        'code' => bpulse_code_alive($ctx),
    ]);
}

function bpulse_require_unlocked(array $ctx): void {
    if (!bpulse_unlocked($ctx)) throw new BpulseError('잠겨 있습니다. 본인 확인을 해 주세요', 423);
}
