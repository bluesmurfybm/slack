<?php
/**
 * 패스키 잠금. 대표 계정으로 로그인돼 있어도 등록한 기기로 본인 확인을 해야 열린다.
 *
 * 세션에 두는 값
 *   bpulse_open       열린 상태 {uid, cred, seen}. 등록을 지운 기기로 열었으면 곧바로 닫힌다
 *   bpulse_challenge  기기에 보낸 문제 {kind, value, exp}. 한 번 쓰면 버린다
 *   bpulse_enroll     기기 등록 허락 {by, exp}. by: password(첫 기기) | approve(등록된 기기로 확인) | code(등록 코드)
 */

const BPULSE_LOCK_IDLE = 1800;       // 쓰지 않으면 다시 잠기는 시간(초)
const BPULSE_CHALLENGE_TTL = 300;
const BPULSE_PASSWORD_TRIES = 5;     // 이만큼 틀리면 아래 시간 동안 받지 않는다
const BPULSE_PASSWORD_WAIT = 900;
const BPULSE_CODE_TTL = 300;
const BPULSE_CODE_TRIES = 5;         // 이만큼 입력해 보면 코드를 버린다

function bpulse_b64u(string $raw): string {
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function bpulse_unb64u(mixed $s): string {
    $raw = is_string($s) && $s !== '' ? base64_decode(strtr($s, '-_', '+/'), true) : false;
    if ($raw === false || $raw === '') throw new BpulseError('기기가 보낸 값을 읽을 수 없습니다', 422);
    return $raw;
}

/** 등록한 기기. 오래된 순 */
function bpulse_passkeys(PDO $pdo, int $uid): array {
    $st = $pdo->prepare('SELECT * FROM bpulse_passkey WHERE user_id = ? ORDER BY id');
    $st->execute([$uid]);
    return $st->fetchAll();
}

function bpulse_lock_log(array $ctx, string $kind, string $detail = ''): void {
    $ctx['pdo']->prepare('INSERT INTO bpulse_lock_log (user_id, kind, detail, ip, ua, created_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$ctx['identity']['id'], $kind, mb_substr($detail, 0, 200), (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            mb_substr(mb_scrub((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 250), date('Y-m-d H:i:s')]);
}

/** 열려 있는가. 열려 있으면 쓴 시각을 새로 적는다. */
function bpulse_unlocked(array $ctx): bool {
    $open = $ctx['session']['bpulse_open'] ?? null;
    if (!$open || $open['uid'] !== $ctx['identity']['id'] || time() - $open['seen'] >= BPULSE_LOCK_IDLE) return false;
    foreach (bpulse_passkeys($ctx['pdo'], $open['uid']) as $k) {
        if (hash_equals($open['cred'], hash('sha256', $k['cred_id']))) {
            $ctx['session']['bpulse_open']['seen'] = time();
            return true;
        }
    }
    return false;
}

function bpulse_open(array $ctx, string $credId): void {
    // 이미 새어 나간 로그인 쿠키가 있더라도 열린 상태까지 따라가지 않도록 세션 번호를 바꾼다
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
        set_session_persistence(!empty($_SESSION['remember']));
    }
    $ctx['session']['bpulse_open'] = ['uid' => $ctx['identity']['id'], 'cred' => hash('sha256', $credId), 'seen' => time()];
}

/** 기기 등록을 허락받았는가. 비밀번호는 등록된 기기가 하나도 없을 때만, 코드는 하나라도 있을 때만 통한다. */
function bpulse_may_enroll(array $ctx): bool {
    $e = $ctx['session']['bpulse_enroll'] ?? null;
    if (!$e || $e['exp'] < time()) return false;
    return match ($e['by'] ?? '') {
        'password' => !bpulse_passkeys($ctx['pdo'], $ctx['identity']['id']),
        'code' => bpulse_passkeys($ctx['pdo'], $ctx['identity']['id']) !== [],
        'approve' => bpulse_unlocked($ctx),
        default => false,
    };
}

/** 기기에 보낼 문제. $kind: unlock(열기) | approve(기기 추가 허락) | register(등록) */
function bpulse_passkey_options(array $ctx, mixed $kind): array {
    $me = $ctx['identity'];
    $keys = bpulse_passkeys($ctx['pdo'], $me['id']);
    $allowed = match ($kind) {
        'unlock' => $keys !== [],
        'approve' => bpulse_unlocked($ctx),
        'register' => bpulse_may_enroll($ctx),
        default => throw new BpulseError('잘못된 요청입니다', 422),
    };
    if (!$allowed) throw new BpulseError($kind === 'register' ? '먼저 본인 확인이 필요합니다' : '등록된 기기로 먼저 열어 주세요', 409);

    $value = random_bytes(32);
    $ctx['session']['bpulse_challenge'] = ['kind' => $kind, 'value' => bpulse_b64u($value), 'exp' => time() + BPULSE_CHALLENGE_TTL];
    $known = array_map(fn($k) => ['type' => 'public-key', 'id' => $k['cred_id']], $keys);
    $common = ['challenge' => bpulse_b64u($value), 'timeout' => BPULSE_CHALLENGE_TTL * 1000];
    $rpId = bpulse_rp_id($ctx['host']);
    if ($kind !== 'register') {
        return $common + ['rpId' => $rpId, 'allowCredentials' => $known, 'userVerification' => 'required'];
    }
    // 코드로 등록할 때는 코드를 넣은 그 기기에만 열쇠를 만든다. 다른 기기를 찾는 QR 창이 뜨지 않는다
    $here = $ctx['session']['bpulse_enroll']['by'] === 'code' ? ['authenticatorAttachment' => 'platform'] : [];
    return $common + [
        'rp' => ['id' => $rpId, 'name' => 'iWorks'],
        'user' => ['id' => bpulse_b64u(hash('sha256', 'bluepulse:' . $me['id'], true)), 'name' => 'BluePulse', 'displayName' => 'BluePulse'],
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
        'authenticatorSelection' => $here + ['residentKey' => 'preferred', 'userVerification' => 'required'],
        'attestation' => 'none',
        'excludeCredentials' => $known,
    ];
}

function bpulse_rp_id(string $host): string {
    return strtolower(preg_replace('/:\d+$/', '', $host));
}

/** 보낸 문제를 꺼내고 버린다. 맞든 틀리든 다시 쓸 수 없다. */
function bpulse_take_challenge(array $ctx, array $kinds): array {
    $c = $ctx['session']['bpulse_challenge'] ?? null;
    unset($ctx['session']['bpulse_challenge']);
    if (!$c || $c['exp'] < time() || !in_array($c['kind'], $kinds, true)) {
        throw new BpulseError('확인 시간이 지났습니다. 다시 눌러 주세요', 409);
    }
    return $c;
}

/** 이 사이트에서, 이 문제에 대해, 지문·얼굴·PIN 확인까지 거친 답인가. 통과하면 authenticatorData 의 플래그와 횟수를 준다. */
function bpulse_check_client(array $ctx, string $clientJson, string $authData, string $type, string $challenge): array {
    $c = json_decode($clientJson, true);
    $host = strtolower($ctx['host']);
    $origins = ["https://$host"];
    if (bpulse_rp_id($host) === 'localhost') $origins[] = "http://$host";
    $why = match (true) {
        !is_array($c) || ($c['type'] ?? '') !== $type => '종류가 다름',
        !hash_equals($challenge, (string)($c['challenge'] ?? '')) => '보낸 문제와 다름',
        !in_array($c['origin'] ?? '', $origins, true) || !empty($c['crossOrigin']) => '다른 사이트에서 옴',
        strlen($authData) < 37 || !hash_equals(hash('sha256', bpulse_rp_id($host), true), substr($authData, 0, 32)) => '다른 사이트의 열쇠',
        (ord($authData[32]) & 0x05) !== 0x05 => '지문·얼굴·PIN 확인이 없음',
        default => '',
    };
    if ($why !== '') throw new BpulseError("본인 확인에 실패했습니다($why)", 403);
    return ['flags' => ord($authData[32]), 'count' => unpack('N', substr($authData, 33, 4))[1]];
}

/** 등록된 기기의 답을 확인하고 연다. */
function bpulse_passkey_verify(array $ctx, array $body): void {
    $label = '';
    try {
        $c = bpulse_take_challenge($ctx, ['unlock', 'approve']);
        $key = null;
        foreach (bpulse_passkeys($ctx['pdo'], $ctx['identity']['id']) as $k) {
            if ($k['cred_id'] === ($body['id'] ?? null)) $key = $k;
        }
        if (!$key) throw new BpulseError('등록되지 않은 기기입니다', 403);
        $label = $key['label'];

        $client = bpulse_unb64u($body['clientDataJSON'] ?? null);
        $auth = bpulse_unb64u($body['authenticatorData'] ?? null);
        $info = bpulse_check_client($ctx, $client, $auth, 'webauthn.get', $c['value']);
        if (openssl_verify($auth . hash('sha256', $client, true), bpulse_unb64u($body['signature'] ?? null), $key['public_key'], OPENSSL_ALGO_SHA256) !== 1) {
            throw new BpulseError('본인 확인에 실패했습니다(서명이 맞지 않음)', 403);
        }
        // 횟수를 세는 기기인데 줄었다면 열쇠가 복제됐을 수 있다. 0 은 세지 않는 기기다
        if (($info['count'] || $key['sign_count']) && $info['count'] <= (int)$key['sign_count']) {
            throw new BpulseError('본인 확인에 실패했습니다(사용 횟수가 맞지 않음)', 403);
        }
    } catch (BpulseError $e) {
        bpulse_lock_log($ctx, 'unlock_fail', trim("$label " . $e->getMessage()));
        throw $e;
    }
    $ctx['pdo']->prepare('UPDATE bpulse_passkey SET sign_count = ?, last_used_at = ? WHERE id = ?')
        ->execute([$info['count'], date('Y-m-d H:i:s'), $key['id']]);
    bpulse_open($ctx, $key['cred_id']);
    if ($c['kind'] === 'approve') {
        $ctx['session']['bpulse_enroll'] = ['by' => 'approve', 'exp' => time() + BPULSE_CHALLENGE_TTL];
    }
    bpulse_lock_log($ctx, $c['kind'], $key['label']);
}

/** 첫 기기 등록 전에 포털 비밀번호를 다시 묻는다. */
function bpulse_enroll_password(array $ctx, mixed $password): void {
    $pdo = $ctx['pdo'];
    $uid = $ctx['identity']['id'];
    if (bpulse_passkeys($pdo, $uid)) throw new BpulseError('이미 등록된 기기가 있습니다. 그 기기로 열어 주세요', 409);

    $st = $pdo->prepare("SELECT COUNT(*) FROM bpulse_lock_log WHERE user_id = ? AND kind = 'password_fail' AND created_at > ?");
    $st->execute([$uid, date('Y-m-d H:i:s', time() - BPULSE_PASSWORD_WAIT)]);
    if ((int)$st->fetchColumn() >= BPULSE_PASSWORD_TRIES) throw new BpulseError('여러 번 틀려 잠시 막았습니다. 15분 뒤에 다시 해 주세요', 429);

    $st = $pdo->prepare('SELECT pw_hash FROM portal_users WHERE id = ?');
    $st->execute([$uid]);
    if (!is_string($password) || !password_verify($password, (string)$st->fetchColumn())) {
        bpulse_lock_log($ctx, 'password_fail');
        throw new BpulseError('비밀번호가 맞지 않습니다', 403);
    }
    $ctx['session']['bpulse_enroll'] = ['by' => 'password', 'exp' => time() + BPULSE_CHALLENGE_TTL];
}

/** 다른 기기에 넣을 등록 코드를 만든다. 방금 등록된 기기로 확인한 허락 한 번을 쓴다. 코드는 이때만 알 수 있다. */
function bpulse_code_issue(array $ctx): array {
    if (($ctx['session']['bpulse_enroll']['by'] ?? '') !== 'approve' || !bpulse_may_enroll($ctx)) {
        throw new BpulseError('먼저 본인 확인이 필요합니다', 409);
    }
    unset($ctx['session']['bpulse_enroll']);
    $code = str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    $uid = $ctx['identity']['id'];
    $ctx['pdo']->prepare('DELETE FROM bpulse_enroll_code WHERE user_id = ?')->execute([$uid]);
    $ctx['pdo']->prepare('INSERT INTO bpulse_enroll_code (user_id, code_hash, tries, expires_at) VALUES (?, ?, 0, ?)')
        ->execute([$uid, password_hash($code, PASSWORD_DEFAULT), date('Y-m-d H:i:s', time() + BPULSE_CODE_TTL)]);
    bpulse_lock_log($ctx, 'code');
    return ['code' => $code, 'seconds' => BPULSE_CODE_TTL];
}

/** 아직 쓸 수 있는 코드가 있는가 */
function bpulse_code_alive(array $ctx): bool {
    $st = $ctx['pdo']->prepare('SELECT COUNT(*) FROM bpulse_enroll_code WHERE user_id = ? AND tries < ? AND expires_at > ?');
    $st->execute([$ctx['identity']['id'], BPULSE_CODE_TRIES, date('Y-m-d H:i:s')]);
    return (int)$st->fetchColumn() > 0;
}

function bpulse_code_cancel(array $ctx): void {
    $st = $ctx['pdo']->prepare('DELETE FROM bpulse_enroll_code WHERE user_id = ?');
    $st->execute([$ctx['identity']['id']]);
    if ($st->rowCount()) bpulse_lock_log($ctx, 'code_cancel');
}

/** 새 기기에서 코드를 넣는다. 맞으면 코드를 버리고 이 브라우저에 등록을 허락한다. 화면이 열리는 것은 아니다. */
function bpulse_code_redeem(array $ctx, mixed $code): void {
    $pdo = $ctx['pdo'];
    $uid = $ctx['identity']['id'];
    try {
        // 맞춰 보기 전에 횟수부터 올린다. 한꺼번에 여러 번 보내도 정한 횟수를 넘지 못한다
        $st = $pdo->prepare('UPDATE bpulse_enroll_code SET tries = tries + 1 WHERE user_id = ? AND tries < ? AND expires_at > ?');
        $st->execute([$uid, BPULSE_CODE_TRIES, date('Y-m-d H:i:s')]);
        if (!$st->rowCount()) throw new BpulseError('쓸 수 있는 코드가 없습니다. 등록된 기기에서 코드를 새로 받아 주세요', 409);
        $st = $pdo->prepare('SELECT code_hash, tries FROM bpulse_enroll_code WHERE user_id = ?');
        $st->execute([$uid]);
        $row = $st->fetch();
        if (!$row || !is_string($code) || !password_verify(preg_replace('/\D/', '', $code), $row['code_hash'])) {
            $left = $row ? BPULSE_CODE_TRIES - (int)$row['tries'] : 0;
            throw new BpulseError($left > 0 ? "코드가 맞지 않습니다({$left}번 더 할 수 있음)" : '여러 번 틀려 코드를 버렸습니다. 등록된 기기에서 새로 받아 주세요', 403);
        }
        // 동시에 두 곳에서 맞혀도 지운 쪽 하나만 통한다
        $st = $pdo->prepare('DELETE FROM bpulse_enroll_code WHERE user_id = ? AND code_hash = ?');
        $st->execute([$uid, $row['code_hash']]);
        if (!$st->rowCount()) throw new BpulseError('이미 쓴 코드입니다', 409);
    } catch (BpulseError $e) {
        bpulse_lock_log($ctx, 'code_fail', $e->getMessage());
        throw $e;
    }
    $ctx['session']['bpulse_enroll'] = ['by' => 'code', 'exp' => time() + BPULSE_CHALLENGE_TTL];
    bpulse_lock_log($ctx, 'code_ok');
}

function bpulse_passkey_register(array $ctx, array $body): void {
    $c = bpulse_take_challenge($ctx, ['register']);
    if (!bpulse_may_enroll($ctx)) throw new BpulseError('먼저 본인 확인이 필요합니다', 409);
    unset($ctx['session']['bpulse_enroll']);

    $label = is_string($body['label'] ?? null) ? trim($body['label']) : '';
    if ($label === '' || mb_strlen($label) > 40) throw new BpulseError('기기 이름을 1~40자로 적어 주세요', 422);

    $auth = bpulse_unb64u($body['authenticatorData'] ?? null);
    $info = bpulse_check_client($ctx, bpulse_unb64u($body['clientDataJSON'] ?? null), $auth, 'webauthn.create', $c['value']);
    $credId = bpulse_unb64u($body['id'] ?? null);
    // 37 바이트 뒤: 기기 종류 16, 열쇠 번호 길이 2, 열쇠 번호
    if (!($info['flags'] & 0x40) || strlen($credId) > 500 || substr($auth, 53, 2 + strlen($credId)) !== pack('n', strlen($credId)) . $credId) {
        throw new BpulseError('기기가 보낸 값을 읽을 수 없습니다', 422);
    }
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(bpulse_unb64u($body['publicKey'] ?? null)), 64, "\n") . '-----END PUBLIC KEY-----';
    $key = openssl_pkey_get_public($pem);
    $d = $key ? openssl_pkey_get_details($key) : [];
    if (($d['ec']['curve_name'] ?? '') !== 'prime256v1' && !(isset($d['rsa']) && $d['bits'] >= 2048)) {
        throw new BpulseError('이 기기의 열쇠 형식은 쓸 수 없습니다', 422);
    }

    $now = date('Y-m-d H:i:s');
    $ctx['pdo']->prepare('INSERT INTO bpulse_passkey (user_id, cred_id, public_key, sign_count, label, created_at, last_used_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$ctx['identity']['id'], bpulse_b64u($credId), $pem, $info['count'], $label, $now, $now]);
    bpulse_lock_log($ctx, 'register', $label);
    bpulse_open($ctx, bpulse_b64u($credId));
}

function bpulse_passkey_remove(array $ctx, int $id): void {
    $keys = array_column(bpulse_passkeys($ctx['pdo'], $ctx['identity']['id']), 'label', 'id');
    if (!isset($keys[$id])) throw new BpulseError('없는 기기입니다', 404);
    if (count($keys) === 1) throw new BpulseError('마지막 기기는 지울 수 없습니다. 다른 기기를 먼저 추가해 주세요', 409);
    $ctx['pdo']->prepare('DELETE FROM bpulse_passkey WHERE id = ?')->execute([$id]);
    bpulse_lock_log($ctx, 'remove', $keys[$id]);
}
