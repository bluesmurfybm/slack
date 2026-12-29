<?php
/**
 * 등록한 기기를 모두 잃어버렸을 때 서버에서 잠금을 초기화한다.
 *   php bluepulse/tools/reset_passkeys.php          등록된 기기 수만 보여 준다
 *   php bluepulse/tools/reset_passkeys.php --yes    모두 지운다. 다음 접속 때 비밀번호로 첫 기기를 다시 등록한다
 * 평가 자료는 건드리지 않는다. 초기화한 사실은 화면의 잠금 기록에 남는다.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not Found');
}
require_once __DIR__ . '/../bootstrap.php';

$pdo = portal_db();
bpulse_migrate($pdo);
$owners = $pdo->query('SELECT user_id, COUNT(*) AS n FROM bpulse_passkey GROUP BY user_id')->fetchAll();
echo '등록된 기기: ' . array_sum(array_column($owners, 'n')) . "대\n";
if (!in_array('--yes', $argv, true)) {
    echo "지우려면 끝에 --yes 를 붙여 다시 실행하세요.\n";
    exit;
}
foreach ($owners as $o) {
    bpulse_lock_log(['pdo' => $pdo, 'identity' => ['id' => (int)$o['user_id']]], 'reset', "서버에서 {$o['n']}대 지움");
}
$pdo->exec('DELETE FROM bpulse_passkey');
$pdo->exec('DELETE FROM bpulse_enroll_code');
echo "모두 지웠습니다.\n";
