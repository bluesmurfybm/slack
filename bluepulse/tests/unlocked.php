<?php

namespace Bluepulse\Tests;

/** 잠금이 열린 대표의 세션. 잠금 자체는 lock_test 가 본다. */
function unlocked_session(\PDO $pdo, int $uid): array
{
    if (!bpulse_passkeys($pdo, $uid)) {
        $pdo->prepare('INSERT INTO bpulse_passkey (user_id, cred_id, public_key, sign_count, label, created_at, last_used_at) VALUES (?, ?, ?, 0, ?, ?, ?)')
            ->execute([$uid, 'test-key', '', '시험', '2026-12-28 00:00:00', '2026-12-28 00:00:00']);
    }
    return ['bpulse_open' => ['uid' => $uid, 'cred' => hash('sha256', 'test-key'), 'seen' => time()]];
}
