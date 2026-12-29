<?php

namespace Bluepulse\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

/** 패스키 잠금. 기기 대신 소프트웨어로 만든 열쇠가 답한다. */
final class lock_test extends TestCase
{
    private const HOST = 'iworks.example.com';

    private \PDO $pdo;
    private array $session = [];

    protected function setUp(): void
    {
        $dsn = getenv('BPULSE_TEST_DSN');
        $opt = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC];
        $this->pdo = $dsn
            ? new \PDO($dsn, 'root', '', $opt + [\PDO::ATTR_EMULATE_PREPARES => false])
            : new \SqliteCompatPdo('sqlite::memory:', null, null, $opt);
        if ($dsn) {
            $this->assertStringContainsString('test', $this->pdo->query('SELECT DATABASE()')->fetchColumn());
            foreach ($this->pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $t) $this->pdo->exec("DROP TABLE `$t`");
        }
        $this->pdo->exec('CREATE TABLE portal_users (id INT, name VARCHAR(60), email VARCHAR(190), pw_hash VARCHAR(255))');
        $this->pdo->prepare('INSERT INTO portal_users VALUES (1, ?, ?, ?), (2, ?, ?, ?)')
            ->execute(['대표', 'boss@x.kr', password_hash('right', PASSWORD_BCRYPT, ['cost' => 4]), '김', 'kim@x.kr', '']);
        bpulse_migrate($this->pdo);
    }

    private function call(string $method, string $path, array $body = [], int $uid = 1, bool $xhr = true): array
    {
        $ctx = ['pdo' => $this->pdo, 'session' => &$this->session, 'host' => self::HOST,
            'identity' => ['id' => $uid, 'email' => '', 'name' => '', 'owner' => $uid === 1]];
        return bpulse_handle($ctx, ['method' => $method, 'seg' => explode('/', $path), 'body' => $body, 'xhr' => $xhr]);
    }

    private function options(string $kind): array
    {
        $res = $this->call('POST', 'lock/options', ['kind' => $kind]);
        $this->assertSame(200, $res['status'], json_encode($res['data'], JSON_UNESCAPED_UNICODE));
        return $res['data'];
    }

    private function device(int $type = OPENSSL_KEYTYPE_EC, int $bits = 2048, string $curve = 'prime256v1'): array
    {
        $conf = getenv('OPENSSL_CONF') ?: dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
        $arg = ['private_key_type' => $type, 'private_key_bits' => $bits] + ($type === OPENSSL_KEYTYPE_EC ? ['curve_name' => $curve] : []);
        $key = openssl_pkey_new($arg + (is_file($conf) ? ['config' => $conf] : []));
        $this->assertNotFalse($key, 'OpenSSL 설정 파일이 필요하다(OPENSSL_CONF)');
        $pem = openssl_pkey_get_details($key)['key'];
        return ['id' => random_bytes(32), 'key' => $key, 'spki' => base64_decode(preg_replace('/-----.*?-----|\s/', '', $pem))];
    }

    /** 기기의 답. $o 로 한 곳씩 바꿔 위조한다. */
    private function answer(array $dev, array $opt, array $o = []): array
    {
        $create = isset($opt['rp']);
        $client = json_encode(($o['client'] ?? []) + ['type' => $create ? 'webauthn.create' : 'webauthn.get',
            'challenge' => $opt['challenge'], 'origin' => 'https://' . self::HOST, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
        $auth = hash('sha256', $o['rp'] ?? self::HOST, true) . chr($o['flags'] ?? ($create ? 0x45 : 0x05)) . pack('N', $o['count'] ?? 0);
        if ($create) $auth .= str_repeat("\0", 16) . pack('n', strlen($dev['id'])) . $dev['id'] . 'cose';
        openssl_sign($auth . hash('sha256', $client, true), $sig, $o['key'] ?? $dev['key'], OPENSSL_ALGO_SHA256);
        return ['id' => bpulse_b64u($dev['id']), 'clientDataJSON' => bpulse_b64u($client), 'authenticatorData' => bpulse_b64u($auth),
            'signature' => bpulse_b64u($sig), 'publicKey' => bpulse_b64u($dev['spki']), 'label' => $o['label'] ?? '사무실 PC'];
    }

    private function enrollFirst(?array $dev = null): array
    {
        $dev ??= $this->device();
        $this->assertSame(200, $this->call('POST', 'lock/password', ['password' => 'right'])['status']);
        $res = $this->call('POST', 'lock/register', $this->answer($dev, $this->options('register')));
        $this->assertSame(201, $res['status'], json_encode($res['data'], JSON_UNESCAPED_UNICODE));
        return $dev;
    }

    private function unlock(array $dev, array $o = [], string $kind = 'unlock'): int
    {
        return $this->call('POST', 'lock/unlock', $this->answer($dev, $this->options($kind), $o))['status'];
    }

    private function open(): bool
    {
        return $this->call('GET', 'periods')['status'] === 200;
    }

    private function logged(string $kind): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM bpulse_lock_log WHERE kind = ?');
        $st->execute([$kind]);
        return (int)$st->fetchColumn();
    }

    public function test_every_owner_path_is_locked_until_unlocked(): void
    {
        $paths = [['GET', 'periods'], ['POST', 'periods'], ['GET', 'periods/1'], ['PUT', 'periods/1'], ['PUT', 'periods/1/indicators'],
            ['POST', 'periods/1/preview'], ['GET', 'periods/1/results'], ['GET', 'periods/1/results/2'], ['GET', 'slack-map'], ['PUT', 'slack-map'],
            ['GET', 'candidates'], ['GET', 'leaves'], ['POST', 'leaves'], ['GET', 'periods/1/bonus'], ['PUT', 'periods/1/bonus'], ['POST', 'periods/1/bonus/export'], ['GET', 'lock'], ['POST', 'lock/now'], ['POST', 'lock/code'], ['DELETE', 'lock/code'], ['DELETE', 'lock/devices/1'], ['GET', 'nothing']];
        foreach ($paths as [$m, $p]) $this->assertSame(423, $this->call($m, $p)['status'], "$m $p");
        $this->enrollFirst();
        $this->assertTrue($this->open());
    }

    public function test_others_cannot_tell_the_lock_exists(): void
    {
        $missing = $this->call('GET', 'nothing', [], 2);
        foreach ([['GET', 'lock'], ['POST', 'lock/options'], ['POST', 'lock/password'], ['POST', 'lock/unlock'], ['POST', 'lock/redeem'], ['POST', 'lock/code'], ['POST', 'lock/register']] as [$m, $p]) {
            $this->assertSame($missing, $this->call($m, $p, ['kind' => 'unlock', 'password' => 'right'], 2));
        }
        $this->assertSame(200, $this->call('GET', 'shared', [], 2)['status']);
        $this->assertSame(403, $this->call('POST', 'lock/password', ['password' => 'right'], 1, false)['status']);
    }

    public function test_first_device_needs_the_password(): void
    {
        $this->assertSame(409, $this->call('POST', 'lock/options', ['kind' => 'register'])['status']);
        $this->assertSame(409, $this->call('POST', 'lock/options', ['kind' => 'unlock'])['status']);
        foreach (['wrong', '', null, ['right']] as $pw) $this->assertSame(403, $this->call('POST', 'lock/password', ['password' => $pw])['status']);
        $this->enrollFirst();
        // 기기가 있으면 비밀번호로는 더 늘릴 수 없다
        $this->assertSame(409, $this->call('POST', 'lock/password', ['password' => 'right'])['status']);
        $this->session = ['bpulse_enroll' => ['by' => 'password', 'exp' => time() + 100]];
        $this->assertSame(409, $this->call('POST', 'lock/options', ['kind' => 'register'])['status']);
    }

    public function test_password_guessing_is_stopped_even_with_a_new_login(): void
    {
        for ($i = 0; $i < BPULSE_PASSWORD_TRIES; $i++) $this->call('POST', 'lock/password', ['password' => 'wrong']);
        $this->session = [];
        $this->assertSame(429, $this->call('POST', 'lock/password', ['password' => 'right'])['status']);
        $this->pdo->prepare('UPDATE bpulse_lock_log SET created_at = ?')->execute([date('Y-m-d H:i:s', time() - BPULSE_PASSWORD_WAIT - 1)]);
        $this->assertSame(200, $this->call('POST', 'lock/password', ['password' => 'right'])['status']);
    }

    public function test_unlocks_with_either_key_type(): void
    {
        foreach ([$this->device(), $this->device(OPENSSL_KEYTYPE_RSA)] as $dev) {
            $this->pdo->exec('DELETE FROM bpulse_passkey');
            $this->enrollFirst($dev);
            $this->session = [];
            $this->assertFalse($this->open());
            $this->assertSame(200, $this->unlock($dev));
            $this->assertTrue($this->open());
        }
    }

    public static function forgeries(): array
    {
        return [
            '다른 사이트' => [['client' => ['origin' => 'https://evil.example.com']]],
            '암호화 안 된 주소' => [['client' => ['origin' => 'http://iworks.example.com']]],
            '남의 틀 안' => [['client' => ['crossOrigin' => true]]],
            '다른 문제' => [['client' => ['challenge' => 'AAAA']]],
            '등록용 답' => [['client' => ['type' => 'webauthn.create']]],
            '다른 사이트 열쇠' => [['rp' => 'evil.example.com']],
            '본인 확인 없음' => [['flags' => 0x01]],
            '사람 없음' => [['flags' => 0x04]],
            '다른 열쇠의 서명' => [['key' => 'other']],
        ];
    }

    #[DataProvider('forgeries')]
    public function test_forged_answers_are_refused_and_logged(array $o): void
    {
        $dev = $this->enrollFirst();
        $this->session = [];
        if (isset($o['key'])) $o['key'] = $this->device()['key'];
        $this->assertSame(403, $this->unlock($dev, $o));
        $this->assertFalse($this->open());
        $this->assertSame(1, $this->logged('unlock_fail'));
    }

    public function test_an_answer_works_once_and_not_late(): void
    {
        $dev = $this->enrollFirst();
        $this->session = [];
        $a = $this->answer($dev, $this->options('unlock'));
        $this->assertSame(200, $this->call('POST', 'lock/unlock', $a)['status']);
        $this->session = [];
        $this->assertSame(409, $this->call('POST', 'lock/unlock', $a)['status']);
        // 틀린 답을 낸 문제도 다시 쓸 수 없다
        $opt = $this->options('unlock');
        $this->assertSame(403, $this->call('POST', 'lock/unlock', $this->answer($dev, $opt, ['flags' => 0]))['status']);
        $this->assertSame(409, $this->call('POST', 'lock/unlock', $this->answer($dev, $opt))['status']);
        $opt = $this->options('unlock');
        $this->session['bpulse_challenge']['exp'] = time() - 1;
        $this->assertSame(409, $this->call('POST', 'lock/unlock', $this->answer($dev, $opt))['status']);
        $this->assertFalse($this->open());
    }

    public function test_unknown_device_and_broken_input(): void
    {
        $dev = $this->enrollFirst();
        $this->session = [];
        $this->assertSame(403, $this->unlock($this->device()));
        foreach ([[], ['id' => bpulse_b64u($dev['id'])], ['id' => ['x']], ['id' => bpulse_b64u($dev['id']), 'clientDataJSON' => 'e30', 'authenticatorData' => 'AA', 'signature' => 'AA']] as $body) {
            $this->options('unlock');
            $this->assertContains($this->call('POST', 'lock/unlock', $body)['status'], [403, 422]);
        }
        $this->assertSame(422, $this->call('POST', 'lock/options', ['kind' => ['x']])['status']);
        $this->assertFalse($this->open());
    }

    public function test_counting_device_must_count_up(): void
    {
        $dev = $this->enrollFirst();
        $this->assertSame(200, $this->unlock($dev, ['count' => 5]));
        $this->assertSame(200, $this->unlock($dev, ['count' => 6]));
        foreach ([6, 3, 0] as $n) $this->assertSame(403, $this->unlock($dev, ['count' => $n]));
    }

    public function test_locks_after_idle_and_use_keeps_it_open(): void
    {
        $this->enrollFirst();
        $this->session['bpulse_open']['seen'] = time() - BPULSE_LOCK_IDLE + 5;
        $this->assertTrue($this->open());
        $this->assertGreaterThan(time() - 5, $this->session['bpulse_open']['seen']);
        $this->session['bpulse_open']['seen'] = time() - BPULSE_LOCK_IDLE;
        $this->assertFalse($this->open());
    }

    public function test_lock_now_and_open_state_belongs_to_one_account(): void
    {
        $this->enrollFirst();
        $this->session['bpulse_open']['uid'] = 2;
        $this->assertFalse($this->open());
        $this->session['bpulse_open']['uid'] = 1;
        $this->assertSame(200, $this->call('POST', 'lock/now')['status']);
        $this->assertFalse($this->open());
    }

    public function test_second_device_needs_a_registered_one(): void
    {
        $first = $this->enrollFirst();
        // 열려 있는 것만으로는 늘릴 수 없다
        $this->assertSame(409, $this->call('POST', 'lock/options', ['kind' => 'register'])['status']);
        $this->assertSame(200, $this->unlock($first, [], 'approve'));
        $phone = $this->device();
        $this->assertSame(201, $this->call('POST', 'lock/register', $this->answer($phone, $this->options('register'), ['label' => '휴대폰']))['status']);
        // 허락 한 번에 한 대
        $this->assertSame(409, $this->call('POST', 'lock/options', ['kind' => 'register'])['status']);

        $data = $this->call('GET', 'lock')['data'];
        $this->assertSame(['사무실 PC', '휴대폰'], array_column($data['devices'], 'label'));
        $this->assertSame(['register', 'approve', 'register'], array_column($data['log'], 'kind'));
        $this->assertStringNotContainsString('PUBLIC KEY', json_encode($data));

        // 지운 기기로 열어 둔 화면은 곧바로 닫힌다
        $this->assertSame(200, $this->unlock($first));
        $other = $this->session;
        $this->assertSame(200, $this->unlock($phone));
        $this->assertCount(1, $this->call('DELETE', 'lock/devices/' . $data['devices'][0]['id'])['data']['devices']);
        $this->assertSame(409, $this->call('DELETE', 'lock/devices/' . $data['devices'][1]['id'])['status']);
        $this->session = $other;
        $this->assertFalse($this->open());
    }

    /** 등록된 기기에서 코드를 받는다. 받은 쪽 세션은 그대로 둔다. */
    private function code(array $dev): string
    {
        $this->assertSame(200, $this->unlock($dev, [], 'approve'));
        $res = $this->call('POST', 'lock/code');
        $this->assertSame(201, $res['status'], json_encode($res['data'], JSON_UNESCAPED_UNICODE));
        $this->assertMatchesRegularExpression('/^\d{8}$/', $res['data']['code']);
        return $res['data']['code'];
    }

    private function redeem(mixed $code): int
    {
        return $this->call('POST', 'lock/redeem', ['code' => $code])['status'];
    }

    public function test_code_registers_another_device_once(): void
    {
        $pc = $this->enrollFirst();
        // 열려 있는 것만으로는 코드를 받을 수 없다
        $this->assertSame(409, $this->call('POST', 'lock/code')['status']);
        $code = $this->code($pc);
        // 허락 한 번에 코드 하나. 코드를 받았으면 이 자리에서 따로 등록할 수도 없다
        $this->assertSame(409, $this->call('POST', 'lock/code')['status']);
        $this->assertSame(409, $this->call('POST', 'lock/options', ['kind' => 'register'])['status']);
        $data = $this->call('GET', 'lock')['data'];
        $this->assertTrue($data['code']);
        $this->assertStringNotContainsString($code, json_encode([$data, $this->pdo->query('SELECT * FROM bpulse_enroll_code')->fetchAll()]));
        $pcSession = $this->session;

        $this->session = [];
        $this->assertSame(200, $this->redeem(substr($code, 0, 4) . ' ' . substr($code, 4)));
        // 코드는 등록만 허락한다. 열거나 새 코드를 만들지는 못한다
        $this->assertFalse($this->open());
        $this->assertSame(423, $this->call('POST', 'lock/code')['status']);
        $opt = $this->options('register');
        $this->assertSame('platform', $opt['authenticatorSelection']['authenticatorAttachment']);
        $phone = $this->device();
        $this->assertSame(201, $this->call('POST', 'lock/register', $this->answer($phone, $opt, ['label' => '휴대폰']))['status']);
        $this->assertTrue($this->open());
        $this->assertSame(409, $this->call('POST', 'lock/options', ['kind' => 'register'])['status']);

        $this->session = [];
        $this->assertSame(409, $this->redeem($code));
        $this->assertSame(200, $this->unlock($phone));
        $this->session = $pcSession;
        $data = $this->call('GET', 'lock')['data'];
        $this->assertFalse($data['code']);
        $this->assertCount(2, $data['devices']);
        $this->assertSame([1, 1, 1], [$this->logged('code'), $this->logged('code_ok'), $this->logged('code_fail')]);
    }

    public function test_code_guessing_is_stopped_even_with_a_new_login(): void
    {
        $code = $this->code($this->enrollFirst());
        $wrong = $code === '00000000' ? '00000001' : '00000000';
        foreach ([$wrong, '', null, [$code], $wrong] as $c) {
            $this->session = [];
            $this->assertSame(403, $this->redeem($c));
        }
        $this->assertSame(409, $this->redeem($code));
        $this->assertSame(409, $this->call('POST', 'lock/options', ['kind' => 'register'])['status']);
        $this->assertSame(6, $this->logged('code_fail'));
    }

    public function test_code_expires_and_can_be_cancelled_or_replaced(): void
    {
        $pc = $this->enrollFirst();
        $code = $this->code($pc);
        $this->pdo->prepare('UPDATE bpulse_enroll_code SET expires_at = ?')->execute([date('Y-m-d H:i:s', time() - 1)]);
        $this->assertFalse($this->call('GET', 'lock')['data']['code']);
        $this->assertSame(409, $this->redeem($code));

        $code = $this->code($pc);
        $this->assertFalse($this->call('DELETE', 'lock/code')['data']['code']);
        $this->assertSame(409, $this->redeem($code));

        $old = $this->code($pc);
        $new = $this->code($pc);
        if ($old !== $new) $this->assertSame(403, $this->redeem($old));
        $this->assertSame(200, $this->redeem($new));
        // 허락도 5분이면 끝난다. 그 사이 기기가 모두 초기화되면 통하지 않는다
        $this->session['bpulse_enroll']['exp'] = time() - 1;
        $this->assertSame(409, $this->call('POST', 'lock/options', ['kind' => 'register'])['status']);
        $this->session['bpulse_enroll']['exp'] = time() + 100;
        $this->pdo->exec('DELETE FROM bpulse_passkey');
        $this->assertSame(409, $this->call('POST', 'lock/options', ['kind' => 'register'])['status']);
    }

    public function test_bad_registrations(): void
    {
        $dev = $this->device();
        foreach ([
            [$dev, ['label' => ' ']], [$dev, ['label' => str_repeat('가', 41)]], [$dev, ['flags' => 0x05]], [$dev, ['flags' => 0x41]],
            [$dev, ['client' => ['origin' => 'https://evil.example.com']]],
            [['spki' => 'not a key'] + $dev, []], [$this->device(OPENSSL_KEYTYPE_RSA, 1024), []], [$this->device(OPENSSL_KEYTYPE_EC, 2048, 'secp384r1'), []],
        ] as [$d, $o]) {
            $this->call('POST', 'lock/password', ['password' => 'right']);
            $this->assertContains($this->call('POST', 'lock/register', $this->answer($d, $this->options('register'), $o))['status'], [403, 422]);
        }
        $this->assertSame([], bpulse_passkeys($this->pdo, 1));
        $this->assertFalse($this->open());
    }
}
