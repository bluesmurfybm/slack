<?php

namespace Csmspwcycle\Tests\Support;

use PHPUnit\Framework\TestCase as BaseTestCase;

require_once __DIR__ . '/../../bootstrap.php';

abstract class TestCase extends BaseTestCase
{
    protected const NOW = '2026-11-27 10:00:00';

    /** @var array */
    protected $config;
    /** @var \PDO */
    protected $pdo;

    protected function setUp(): void
    {
        $portal = require __DIR__ . '/../../../config.php';
        $db = $portal['db'];
        $db['name'] = getenv('CSMSPWCYCLE_TEST_DB') ?: 'slackapi_test';

        $this->config = pwc_config(['db' => $db, 'now' => self::NOW]);
        $this->pdo = pwc_connect($this->config);
        pwc_migrate($this->pdo);
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS `schools` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(200) NOT NULL,
            `ver` VARCHAR(20) NOT NULL DEFAULT '',
            `dev` VARCHAR(500) NOT NULL DEFAULT '',
            `ops` VARCHAR(500) NOT NULL DEFAULT '',
            `active` TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // 실제 테이블 중 쓰는 열만 만든다
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS `school_access` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `school_id` INT UNSIGNED NOT NULL,
            `vpn` VARCHAR(80) NOT NULL DEFAULT '',
            `repo` TEXT NULL,
            `test_srv` TEXT NULL,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // 다른 모듈의 시험이 먼저 만든 표에는 이 모듈이 쓰는 열이 없다
        $added = [
            "`schools` ADD COLUMN `ops` VARCHAR(500) NOT NULL DEFAULT ''",
            "`school_access` ADD COLUMN `login_dev_id` VARCHAR(100) NOT NULL DEFAULT ''",
            "`school_access` ADD COLUMN `login_dev` TEXT NULL",
            "`school_access` ADD COLUMN `login_ops_id` VARCHAR(100) NOT NULL DEFAULT ''",
            "`school_access` ADD COLUMN `login_ops` TEXT NULL",
            "`school_access` ADD COLUMN `sort_no` INT NOT NULL DEFAULT 0",
            "`school_access` ADD COLUMN `updated_at` DATETIME NULL",
        ];
        foreach ($added as $add) {
            try {
                $this->pdo->exec("ALTER TABLE {$add}");
            } catch (\PDOException $e) {
                if ($e->getCode() !== '42S21') throw $e;
            }
        }

        $this->pdo->beginTransaction();
        foreach (['csmspwcycle_items', 'csmspwcycle_runs', 'csmspwcycle_exclude', 'csmspwcycle_settings', 'schools', 'school_access'] as $t) {
            $this->pdo->exec("DELETE FROM {$t}");
        }
        $this->pdo->commit();
    }

    protected function ctx(?string $now = null): array
    {
        $config = $this->config;
        if ($now !== null) $config['now'] = $now;

        return ['config' => $config, 'pdo' => $this->pdo, 'identity' => ['email' => 'user1@bluesoft.co.kr', 'name' => '사용자', 'color' => '']];
    }

    /** 대학 하나 + 접속 정보 한 줄. 비밀번호는 실제처럼 암호화해 넣는다 */
    protected function school(int $id, string $name, array $o = []): void
    {
        $o += ['ver' => '4.5', 'dev' => "https://dev{$id}.example.ac.kr", 'ops' => "https://lms{$id}.example.ac.kr", 'active' => 1,
               'dev_id' => 'csmsdev', 'dev_pw' => "devpw{$id}", 'ops_id' => 'admin', 'ops_pw' => "opspw{$id}",
               'repo' => "svn://svn.example.co.kr/univ{$id}_cm3/trunk", 'access' => true];
        $this->pdo->prepare("INSERT INTO schools (id, name, ver, dev, ops, active) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$id, $name, $o['ver'], $o['dev'], $o['ops'], $o['active']]);
        if (!$o['access']) return;
        $this->pdo->prepare("INSERT INTO school_access (id, school_id, repo, login_dev_id, login_dev, login_ops_id, login_ops) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id * 10, $id, $o['repo'], $o['dev_id'], access_enc($o['dev_pw']), $o['ops_id'], access_enc($o['ops_pw'])]);
    }

    protected function call(string $method, string $path, array $body = [], ?array $ctx = null): array
    {
        return pwc_handle($ctx ?? $this->ctx(), [
            'method' => $method, 'seg' => explode('/', trim($path, '/')), 'body' => $body, 'query' => [],
        ]);
    }

    /** 표에 적힌 계정(복호화) */
    protected function account(int $accessId, string $env): array
    {
        [$idCol, $pwCol] = pwc_access_cols($env);
        $st = $this->pdo->prepare("SELECT `{$idCol}` AS id, `{$pwCol}` AS pw FROM school_access WHERE id = ?");
        $st->execute([$accessId]);
        $r = $st->fetch();

        return ['id' => $r['id'], 'pw' => access_dec($r['pw']), 'raw' => $r['pw']];
    }

    protected function item(int $id): array
    {
        $st = $this->pdo->prepare("SELECT * FROM csmspwcycle_items WHERE id = ?");
        $st->execute([$id]);

        return $st->fetch();
    }
}
