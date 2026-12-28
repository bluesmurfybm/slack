<?php
/**
 * 봇 계정, API 묶음 권한, 작업 임시 토큰과 그 호출 기록.
 */

require_once __DIR__ . '/api_token.php';
require_once __DIR__ . '/crypto.php';

const PORTAL_BOT_SCOPES = [
    'me' => '내 계정 조회',
    'tasksheet.read' => 'TaskSheet 조회',
    'envhub.read' => 'EnvHub 서버 접속 정보 조회',
];
const PORTAL_BOT_DEFAULT_SCOPES = ['me', 'tasksheet.read'];
const PORTAL_BOT_NAME = 'ClusterAgent 봇';
const PORTAL_BOT_EMAIL = 'bluecluster-bot@bot.invalid';
// 봇 계정 이메일이 끝나는 도메인
const PORTAL_BOT_EMAIL_DOMAIN = '@bot.invalid';
// 켤 때 관리자의 확인을 한 번 더 받는 묶음
const PORTAL_BOT_CONFIRM_SCOPES = ['envhub.read'];

/**
 * 봇 계정의 이메일인가.
 * @param string|null $email
 * @return bool
 */
function portal_bot_is_email($email) {
    return str_ends_with(strtolower(trim((string)$email)), PORTAL_BOT_EMAIL_DOMAIN);
}

/**
 * 봇 계정을 빼는 SQL 조건.
 * @param string $column 이메일 열. 예: 'email', 'u.email'
 * @return string
 */
function portal_bot_hide_sql($column) {
    return $column . " NOT LIKE '%" . PORTAL_BOT_EMAIL_DOMAIN . "'";
}

/**
 * DB 에 쓰고 견주는 서울 시각.
 * @param int $now unix 초
 * @return string
 */
function portal_bot_datetime($now) {
    // 프로세스 시간대(CLI 는 UTC)와 상관없이 발급과 검사가 같은 시각 문자열을 쓰게 한다
    return (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Asia/Seoul'))->format('Y-m-d H:i:s');
}

/**
 * @param PDO $pdo
 */
function portal_bot_migrate($pdo) {
    // 시험 DB 에는 portal_users 가 없을 수 있어 외래 키를 두지 않는다
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_bot` (
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `scopes` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '켠 묶음. 쉼표로 이음',
            `updated_by` VARCHAR(190) NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='봇 계정과 그 묶음 권한'
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_api_temp_token` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT UNSIGNED NOT NULL COMMENT 'portal_users.id',
            `ref` VARCHAR(80) NOT NULL COMMENT '발급한 곳. 예: bluecluster:<job_id>',
            `token_hash` CHAR(64) NOT NULL COMMENT 'sha256(토큰) hex',
            `token_enc` TEXT NOT NULL,
            `created_at` DATETIME NOT NULL,
            `expires_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_temptoken_ref` (`ref`),
            UNIQUE KEY `uq_temptoken_hash` (`token_hash`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='작업마다 발급하는 봇 임시 토큰'
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `portal_api_temp_token_log` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ref` VARCHAR(80) NOT NULL,
            `user_id` INT UNSIGNED NOT NULL,
            `method` VARCHAR(10) NOT NULL,
            `path` VARCHAR(255) NOT NULL,
            `scope` VARCHAR(40) NOT NULL COMMENT '진입점이 선언한 묶음. 없으면 빈 값',
            `result` VARCHAR(10) NOT NULL,
            `ip` VARCHAR(45) NOT NULL,
            `created_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            KEY `ix_temptoken_log_ref` (`ref`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='임시 토큰으로 온 요청. 토큰을 지워도 남는다'
    ");
}

/**
 * 진입점이 이 메서드에 요구하는 묶음.
 * @param array $scopes 메서드 → 묶음 이름
 * @param string $method
 * @return string 선언이 없으면 ''
 */
function portal_api_scope_for($scopes, $method) {
    return (string)($scopes[$method] ?? '');
}

/**
 * @param PDO $pdo
 * @return int|null
 */
function portal_bot_user_id($pdo) {
    $id = $pdo->query("SELECT user_id FROM portal_bot ORDER BY user_id LIMIT 1")->fetchColumn();
    return $id === false ? null : (int)$id;
}

/**
 * 봇 계정을 만든다.
 * @param PDO $pdo
 * @param string $by 만든 사람 이메일
 * @param int $now
 * @return int portal_users.id
 */
function portal_bot_create($pdo, $by, $now) {
    if (portal_bot_user_id($pdo) !== null) throw new InvalidArgumentException('봇 계정이 이미 있습니다');

    $at = portal_bot_datetime($now);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT id FROM portal_users WHERE email = ?");
        $st->execute([PORTAL_BOT_EMAIL]);
        $id = $st->fetchColumn();
        // pw_hash '!' 는 어떤 비밀번호로도 password_verify 를 통과하지 않는다
        if ($id === false) {
            $pdo->prepare("INSERT INTO portal_users (name, email, pw_hash, created_at) VALUES (?, ?, '!', ?)")
                ->execute([PORTAL_BOT_NAME, PORTAL_BOT_EMAIL, $at]);
            $id = $pdo->lastInsertId();
        } else {
            // 누가 넣었든 봇 이메일 계정은 비밀번호로 들어올 수 없어야 한다
            $pdo->prepare("UPDATE portal_users SET pw_hash = '!' WHERE id = ?")->execute([$id]);
        }
        $id = (int)$id;
        $pdo->prepare("INSERT INTO portal_bot (user_id, scopes, updated_by, updated_at) VALUES (?, ?, ?, ?)")
            ->execute([$id, implode(',', PORTAL_BOT_DEFAULT_SCOPES), $by, $at]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        // 동시에 만든 다른 요청이 먼저 넣은 경우(중복 키)
        if ($e instanceof PDOException && $e->getCode() === '23000') throw new InvalidArgumentException('봇 계정이 이미 있습니다');
        throw $e;
    }
    return $id;
}

/**
 * 봇에 켠 묶음.
 * @param PDO $pdo
 * @param int $userId
 * @return string[]
 */
function portal_bot_scopes($pdo, $userId) {
    $st = $pdo->prepare("SELECT scopes FROM portal_bot WHERE user_id = ?");
    $st->execute([$userId]);
    return array_values(array_filter(explode(',', (string)$st->fetchColumn()), 'strlen'));
}

/**
 * 봇에 켤 묶음을 바꾼다.
 * @param PDO $pdo
 * @param int $userId
 * @param string[] $scopes
 * @param string $by 바꾼 사람 이메일
 * @param int $now
 */
function portal_bot_set_scopes($pdo, $userId, $scopes, $by, $now) {
    foreach ($scopes as $scope) {
        if (!isset(PORTAL_BOT_SCOPES[$scope])) throw new InvalidArgumentException('없는 묶음: ' . $scope);
    }
    $scopes = array_unique($scopes);
    sort($scopes);
    $before = portal_bot_scopes($pdo, $userId);
    $at = portal_bot_datetime($now);
    $pdo->prepare("UPDATE portal_bot SET scopes = ?, updated_by = ?, updated_at = ? WHERE user_id = ?")
        ->execute([implode(',', $scopes), $by, $at, $userId]);

    foreach (PORTAL_BOT_CONFIRM_SCOPES as $scope) {
        $on = in_array($scope, $scopes, true);
        if ($on === in_array($scope, $before, true)) continue;
        [$level, $message] = $on ? ['WARNING', '봇 묶음을 켬'] : ['INFO', '봇 묶음을 끔'];
        portal_bot_log($level, $message, ['scope' => $scope, 'user_id' => (int)$userId, 'by' => $by, 'at' => $at]);
    }
}

/**
 * PHP 오류 로그에 PSR-3 형식으로 기록한다.
 * @param string $level PSR-3 레벨(ERROR, WARNING, INFO)
 * @param string $message 메시지
 * @param array $context 부가 정보
 */
function portal_bot_log($level, $message, $context) {
    // 부가 정보에 줄바꿈·따옴표가 섞여도 기록이 한 줄로 남도록 JSON 으로 적는다
    error_log('BOT.' . $level . ': ' . $message . ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
}

/**
 * 봇 권한 관리 화면의 봇 계정과 묶음 목록.
 * @param PDO $pdo
 * @return array ['bot' => null|['name', 'email', 'scopes'], 'scopes' => [['name', 'label', 'default']]]
 */
function portal_bot_admin_view($pdo) {
    $bot = null;
    $id = portal_bot_user_id($pdo);
    if ($id !== null) {
        $st = $pdo->prepare("SELECT name, email FROM portal_users WHERE id = ?");
        $st->execute([$id]);
        // portal_bot 은 외래 키가 없어 portal_users 행이 지워졌을 수 있다
        $user = $st->fetch(PDO::FETCH_ASSOC) ?: ['name' => '', 'email' => ''];
        $bot = ['name' => $user['name'], 'email' => $user['email'], 'scopes' => portal_bot_scopes($pdo, $id)];
    }

    $scopes = [];
    foreach (PORTAL_BOT_SCOPES as $name => $label) {
        $scopes[] = ['name' => $name, 'label' => $label, 'default' => in_array($name, PORTAL_BOT_DEFAULT_SCOPES, true)];
    }
    return ['bot' => $bot, 'scopes' => $scopes];
}

/**
 * 봇 권한 관리 화면의 고치기 요청을 처리한다.
 * @param PDO $pdo
 * @param array $body ['action' => create|scopes, 'scopes' => string[], 'confirm' => bool]
 * @param string $by 고친 사람 이메일
 * @param int $now
 * @return array 바뀐 뒤의 봇 권한 화면 데이터
 */
function portal_bot_admin_post($pdo, $body, $by, $now) {
    $action = $body['action'] ?? '';
    if ($action === 'create') {
        portal_bot_create($pdo, $by, $now);
    } elseif ($action === 'scopes') {
        portal_bot_admin_set_scopes($pdo, $body, $by, $now);
    } else {
        throw new InvalidArgumentException('알 수 없는 action');
    }
    return portal_bot_admin_view($pdo);
}

/**
 * 봇 권한 관리 화면에서 고른 묶음으로 바꾼다.
 * @param PDO $pdo
 * @param array $body ['scopes' => string[], 'confirm' => bool]
 * @param string $by 고친 사람 이메일
 * @param int $now
 */
function portal_bot_admin_set_scopes($pdo, $body, $by, $now) {
    if (!array_key_exists('scopes', $body)) throw new InvalidArgumentException('필수 값 없음: scopes');
    $scopes = $body['scopes'];
    if (!is_array($scopes) || array_filter($scopes, fn($s) => !is_string($s))) {
        throw new InvalidArgumentException('scopes 는 묶음 이름 목록이어야 합니다');
    }
    $id = portal_bot_user_id($pdo);
    if ($id === null) throw new InvalidArgumentException('봇 계정이 없습니다');

    // 서버 비밀번호를 여는 묶음이 실수로 켜지지 않게, 화면에서 한 번 더 확인받은 요청만 켠다
    $turningOn = array_diff(array_intersect($scopes, PORTAL_BOT_CONFIRM_SCOPES), portal_bot_scopes($pdo, $id));
    if ($turningOn && ($body['confirm'] ?? null) !== true) {
        throw new InvalidArgumentException(reset($turningOn) . ' 를 켜려면 confirm 이 필요합니다');
    }
    portal_bot_set_scopes($pdo, $id, $scopes, $by, $now);
}

/**
 * 본문이 JSON 인 요청인가.
 * @param array $server $_SERVER 모양
 * @return bool
 */
function portal_request_is_json($server) {
    return strtolower(trim(explode(';', (string)($server['CONTENT_TYPE'] ?? ''))[0])) === 'application/json';
}

/**
 * 그 ref 의 임시 토큰을 새 값으로 발급한다.
 * @param PDO $pdo
 * @param int $userId
 * @param string $ref
 * @param int $ttl 초
 * @param int $now
 * @return string
 */
function portal_api_temp_token_issue($pdo, $userId, $ref, $ttl, $now) {
    if ($ref === '') throw new InvalidArgumentException('ref 가 비었습니다');

    $token = portal_api_token_new();
    $pdo->prepare("
        INSERT INTO portal_api_temp_token (user_id, ref, token_hash, token_enc, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), token_hash = VALUES(token_hash), token_enc = VALUES(token_enc),
            created_at = VALUES(created_at), expires_at = VALUES(expires_at)
    ")->execute([$userId, $ref, hash('sha256', $token), enc_token($token), portal_bot_datetime($now), portal_bot_datetime($now + $ttl)]);
    return $token;
}

/**
 * 그 ref 의 유효한 임시 토큰.
 * @param PDO $pdo
 * @param string $ref
 * @param int $now
 * @return string 만료됐거나 없으면 ''
 */
function portal_api_temp_token_get($pdo, $ref, $now) {
    $st = $pdo->prepare("SELECT token_enc FROM portal_api_temp_token WHERE ref = ? AND expires_at > ?");
    $st->execute([$ref, portal_bot_datetime($now)]);
    return dec_token($st->fetchColumn() ?: null);
}

/**
 * @param PDO $pdo
 * @param string $ref
 */
function portal_api_temp_token_delete($pdo, $ref) {
    $pdo->prepare("DELETE FROM portal_api_temp_token WHERE ref = ?")->execute([$ref]);
}

/**
 * 그 ref 의 임시 토큰 행이 있는가.
 * @param PDO $pdo
 * @param string $ref
 * @return bool
 */
function portal_api_temp_token_exists($pdo, $ref) {
    $st = $pdo->prepare("SELECT 1 FROM portal_api_temp_token WHERE ref = ?");
    $st->execute([$ref]);
    return $st->fetchColumn() !== false;
}

/**
 * 임시 토큰을 이 요청에 쓸 수 있는지 판정한다.
 * @param PDO $pdo
 * @param string $token
 * @param string $method
 * @param array $scopes 진입점이 선언한 메서드 → 묶음
 * @param int $now
 * @return array|null ['user' => portal_users 행|null, 'user_id' => int, 'ref' => string, 'scope' => string, 'result' => string]. 임시 토큰이 아니면 null
 */
function portal_bot_resolve($pdo, $token, $method, $scopes, $now) {
    if (!preg_match('/^iwk_[0-9a-f]{64}$/', (string)$token)) return null;

    $st = $pdo->prepare("SELECT user_id, ref, expires_at > ? AS alive FROM portal_api_temp_token WHERE token_hash = ?");
    $st->execute([portal_bot_datetime($now), hash('sha256', $token)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;

    $userId = (int)$row['user_id'];
    $scope = portal_api_scope_for($scopes, $method);
    if (!$row['alive']) {
        $result = 'expired';
    } elseif (!in_array($scope, portal_bot_scopes($pdo, $userId), true)) {
        $result = 'scope';
    } else {
        $result = 'ok';
    }

    $st = $pdo->prepare("SELECT * FROM portal_users WHERE id = ?");
    $st->execute([$userId]);
    return [
        'user' => $st->fetch(PDO::FETCH_ASSOC) ?: null,
        'user_id' => $userId,
        'ref' => $row['ref'],
        'scope' => $scope,
        'result' => $result,
    ];
}

/**
 * Bearer 토큰의 주인을 찾는다.
 * @param PDO $pdo
 * @param string $token
 * @param string $method
 * @param array $scopes 진입점이 선언한 메서드 → 묶음
 * @param string $ip
 * @param int $now
 * @return array ['user' => portal_users 행|null, 'temp' => 임시 토큰 판정|null]
 */
function portal_token_lookup($pdo, $token, $method, $scopes, $ip, $now) {
    $user = portal_api_token_user($pdo, $token, $ip);
    if ($user) return ['user' => $user, 'temp' => null];

    $temp = portal_bot_resolve($pdo, $token, $method, $scopes, $now);
    return ['user' => ($temp && $temp['result'] === 'ok') ? $temp['user'] : null, 'temp' => $temp];
}

/**
 * 토큰이 평문으로 오가지 않을 요청인가.
 * @param array $server $_SERVER 모양
 * @return bool
 */
function portal_server_is_https($server) {
    // X-Forwarded-Proto 는 리버스 프록시 뒤에서 온다
    if ((!empty($server['HTTPS']) && strtolower($server['HTTPS']) !== 'off')
        || strtolower($server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') return true;
    // 개발용 주소는 평문도 받는다
    $host = trim(strtolower((string)parse_url('http://' . ($server['HTTP_HOST'] ?? ''), PHP_URL_HOST)), '[]');
    return in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.localhost');
}

/**
 * 이번 요청에서 Bearer 토큰의 주인과 거절 이유를 정한다.
 * @param callable $db PDO 를 돌려주는 함수
 * @param string $token
 * @param array $server $_SERVER 모양
 * @param array $scopes 진입점이 선언한 메서드 → 묶음
 * @param int $now
 * @return array ['user' => portal_users 행|null, 'deny' => 거절 이유, 거절이 아니면 '']
 */
function portal_token_decide($db, $token, $server, $scopes, $now) {
    if ($token === '' || !portal_server_is_https($server)) return ['user' => null, 'deny' => ''];

    $method = $server['REQUEST_METHOD'] ?? 'GET';
    $ip = $server['REMOTE_ADDR'] ?? '';
    $pdo = $db();
    $found = portal_token_lookup($pdo, $token, $method, $scopes, $ip, $now);
    if (!$found['temp']) return ['user' => $found['user'], 'deny' => ''];

    portal_api_temp_token_log($pdo, $found['temp'], $method, $server['REQUEST_URI'] ?? '', $ip, $now);
    return ['user' => $found['user'], 'deny' => $found['temp']['result'] === 'ok' ? '' : $found['temp']['result']];
}

/**
 * 임시 토큰을 거절할 때의 응답 본문.
 * @param string $deny
 * @return string JSON
 */
function portal_api_deny_body($deny) {
    $error = $deny === 'expired' ? '만료된 토큰입니다' : '이 토큰으로 쓸 수 없는 API 입니다';
    return json_encode(['error' => $error], JSON_UNESCAPED_UNICODE);
}

/**
 * 임시 토큰으로 온 요청을 기록한다.
 * @param PDO $pdo
 * @param array $temp 임시 토큰 판정
 * @param string $method
 * @param string $path
 * @param string $ip
 * @param int $now
 */
function portal_api_temp_token_log($pdo, $temp, $method, $path, $ip, $now) {
    $pdo->prepare("INSERT INTO portal_api_temp_token_log (ref, user_id, method, path, scope, result, ip, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([
            $temp['ref'],
            $temp['user_id'],
            substr((string)$method, 0, 10),
            mb_substr(mb_scrub((string)$path, 'UTF-8'), 0, 255, 'UTF-8'),
            $temp['scope'],
            $temp['result'],
            substr((string)$ip, 0, 45),
            portal_bot_datetime($now),
        ]);
}

/**
 * 그 ref 의 호출 기록. 최신 줄이 먼저.
 * @param PDO $pdo
 * @param string $ref
 * @param int $limit
 * @return array[]
 */
function portal_api_temp_token_log_list($pdo, $ref, $limit) {
    $st = $pdo->prepare("SELECT * FROM portal_api_temp_token_log WHERE ref = ? ORDER BY id DESC LIMIT ?");
    $st->bindValue(1, $ref);
    $st->bindValue(2, (int)$limit, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
