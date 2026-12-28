<?php
/**
 * 대학 사이트에서 바뀐 관리자 아이디·비밀번호를 iWorks(EnvHub)의 school_access 에 쓴다.
 * EnvHub 화면과 csmspwdlog 봇이 이 표를 읽으므로, 사이트를 바꾼 직후 여기까지 써야 변경이 끝난 것이다.
 *
 * access/db.php 는 암·복호화 함수(access_enc/access_dec) 때문에만 불러온다 — access_db() 는
 * 부를 때마다 EnvHub 마이그레이션이 돌아서 쓰지 않는다(csmspwdlog/lib.php 와 같은 이유).
 */
require_once __DIR__ . '/../../access/db.php';

/**
 * @param string $env dev|ops
 * @return string[] [아이디 칸, 비밀번호 칸]
 */
function pwc_access_cols($env) {
    return $env === 'ops' ? ['login_ops_id', 'login_ops'] : ['login_dev_id', 'login_dev'];
}

/**
 * 그 대학의 접속 정보 줄들 — 복호화한 계정.
 * @param PDO $pdo
 * @param int $schoolId
 * @return array [['access_id', 'repo', 'dev' => ['id','pw'], 'ops' => ['id','pw']], …]
 */
function pwc_access_rows($pdo, $schoolId) {
    $st = $pdo->prepare("SELECT id, repo, login_dev_id, login_dev, login_ops_id, login_ops
                         FROM school_access WHERE school_id = ? ORDER BY sort_no, id");
    $st->execute([$schoolId]);
    $out = [];
    foreach ($st as $r) {
        $out[] = [
            'access_id' => (int)$r['id'],
            'repo' => (string)$r['repo'],
            'dev' => ['id' => trim((string)$r['login_dev_id']), 'pw' => pwc_secret_plain($r['login_dev'])],
            'ops' => ['id' => trim((string)$r['login_ops_id']), 'pw' => pwc_secret_plain($r['login_ops'])],
        ];
    }
    return $out;
}

/**
 * 암호문을 풀고, EnvHub 에디터가 붙인 태그를 뗀 값.
 * @param string|null $v
 * @return string
 */
function pwc_secret_plain($v) {
    $v = access_dec((string)$v);
    // 비밀번호에 '<' 가 들어갈 수 있다 — 에디터 태그가 실제로 보일 때만 뗀다
    if (preg_match('~</?(?:p|div|br|span|b|i|strong|em)\b[^>]*>~i', $v)) {
        $v = html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</p>|</div>~i', "\n", $v)), ENT_QUOTES, 'UTF-8');
    }

    return trim($v);
}

/**
 * 한 줄의 한 칸을 쓴다. 같은 대학의 다른 줄이 같은 계정을 적어 두었으면(같은 사이트를 두 줄에 적은 경우) 같이 고친다.
 * @param PDO $pdo
 * @param int $schoolId
 * @param int $accessId
 * @param string $env
 * @param array $old ['id' => 바꾸기 전 아이디 칸, 'pw' => 바꾸기 전 비밀번호]
 * @param array $new 바꿀 값만: ['id' => …] 와 ['pw' => …] 중 하나 또는 둘
 * @return bool 다시 읽은 값이 쓴 값과 같으면 true
 */
function pwc_access_write($pdo, $schoolId, $accessId, $env, $old, $new) {
    [$idCol, $pwCol] = pwc_access_cols($env);
    $set = [];
    $args = [];
    if (array_key_exists('id', $new)) { $set[] = "`{$idCol}` = ?"; $args[] = (string)$new['id']; }
    if (array_key_exists('pw', $new)) { $set[] = "`{$pwCol}` = ?"; $args[] = access_enc((string)$new['pw']); }
    if (!$set || $accessId <= 0) return false;

    $targets = [$accessId];
    foreach (pwc_access_rows($pdo, $schoolId) as $row) {
        if ($row['access_id'] === $accessId) continue;
        if ($row[$env]['pw'] !== '' && $row[$env]['pw'] === $old['pw'] && $row[$env]['id'] === $old['id']) $targets[] = $row['access_id'];
    }
    $st = $pdo->prepare("UPDATE school_access SET " . implode(', ', $set) . ", updated_at = NOW() WHERE id = ? AND school_id = ?");
    foreach ($targets as $id) $st->execute(array_merge($args, [$id, $schoolId]));

    foreach (pwc_access_rows($pdo, $schoolId) as $row) {
        if ($row['access_id'] !== $accessId) continue;
        if (array_key_exists('id', $new) && $row[$env]['id'] !== (string)$new['id']) return false;
        if (array_key_exists('pw', $new) && $row[$env]['pw'] !== (string)$new['pw']) return false;
        return true;
    }
    return false;
}
