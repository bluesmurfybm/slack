<?php

namespace Bluepulse\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../tools/collect_builds.php';
require_once __DIR__ . '/unlocked.php';

/** AI 개발 실적 후보: 저장소 기록 읽기와, 불러와 골라 등록하기 */
final class cands_test extends TestCase
{
    private \PDO $pdo;
    private int $period;
    private string $repo = '';

    protected function tearDown(): void
    {
        if ($this->repo === '') return;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->repo, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            @chmod($f->getPathname(), 0700);
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->repo);
    }

    /* ── 저장소 읽기 ── */

    private function commit(string $who, string $date, array $files, string $message = 'x', ?string $remove = null): void
    {
        foreach ($files as $path => $text) {
            @mkdir(dirname("{$this->repo}/$path"), 0777, true);
            file_put_contents("{$this->repo}/$path", $text);
        }
        if ($remove) unlink("{$this->repo}/$remove");
        collect_git($this->repo, 'add', '-A');
        putenv("GIT_AUTHOR_DATE={$date}T12:00:00+09:00");
        putenv("GIT_COMMITTER_DATE={$date}T12:00:00+09:00");
        collect_git($this->repo, '-c', "user.name=$who", '-c', "user.email=$who@Dev.local", '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', $message);
        putenv('GIT_AUTHOR_DATE');
        putenv('GIT_COMMITTER_DATE');
    }

    public function test_history_tells_who_made_it_first(): void
    {
        $this->repo = sys_get_temp_dir() . '/bpulse-test-' . bin2hex(random_bytes(6));
        mkdir($this->repo);
        collect_git($this->repo, 'init', '-q');
        $skill = "---\nname: x\ndescription: 티켓을 분석한다\n---\n" . str_repeat("본문 줄\n", 20);
        $this->commit('kim', '2026-10-01', ['plugins/a/commands/first.md' => "---\ndescription: >\n  여러 줄 설명\n---\n명령 본문", 'book/index.php' => '1']);
        $this->commit('lee', '2026-10-05', ['plugins/a/skills/old-name/SKILL.md' => $skill, 'studio/index.php' => '1', 'core/worksystems.json' => '[{"label":"BlueStudio","path":"studio/index.php","desc":"배정"}]'], "feat\n\nCo-Authored-By: Claude <x@y>");
        $this->commit('park', '2026-11-01', ['plugins/a/skills/티켓 분석/SKILL.md' => $skill], 'rename', 'plugins/a/skills/old-name/SKILL.md');
        $this->commit('park', '2026-11-02', ['plugins/a/agents/bot.md' => 'no head', 'studio/a.php' => '2', 'plugins/a/skills/gone/SKILL.md' => 'x']);
        $this->commit('park', '2026-11-03', [], 'drop', 'plugins/a/skills/gone/SKILL.md');

        $got = array_column(collect_plugins($this->repo, 'aidd'), null, 'title');
        $this->assertSame(['bot', 'first', '티켓 분석'], array_keys($got));
        $s = $got['티켓 분석'];
        $this->assertSame(['skill', 'lee@dev.local', 'lee', '2026-10-05', '티켓을 분석한다', 2, 1, false], [$s['kind'], $s['author'], $s['author_name'], $s['made_on'], $s['detail'], $s['commits'], $s['ai_commits'], $s['unsure']]);
        $this->assertSame([['name' => 'lee', 'commits' => 1], ['name' => 'park', 'commits' => 1]], $s['people']);
        $this->assertSame(['agent', '', 'park@dev.local'], [$got['bot']['kind'], $got['bot']['detail'], $got['bot']['author']]);
        $this->assertSame(['여러 줄 설명', true], [$got['first']['detail'], $got['first']['unsure']]);

        $mods = array_column(collect_modules($this->repo, 'iWorks'), null, 'path');
        $this->assertSame(['book', 'plugins', 'studio'], array_keys($mods));
        $this->assertSame(['BlueStudio (studio)', '배정', 'lee@dev.local', 2, 'app', 'iWorks:studio'], [$mods['studio']['title'], $mods['studio']['detail'], $mods['studio']['author'], $mods['studio']['commits'], $mods['studio']['kind'], $mods['studio']['key']]);
        $this->assertTrue($mods['book']['unsure']);
    }

    /* ── 불러와 등록하기 ── */

    private function open(): void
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
        $this->pdo->exec('CREATE TABLE portal_users (id INT, name VARCHAR(60), email VARCHAR(190), slack_email VARCHAR(190), gmail_user VARCHAR(190))');
        foreach ([1 => '대표', 2 => '김', 3 => '이', 4 => '박'] as $id => $name) {
            $this->pdo->prepare('INSERT INTO portal_users (id, name, email) VALUES (?, ?, ?)')->execute([$id, $name, "u$id@x.kr"]);
        }
        bpulse_migrate($this->pdo);
        $made = $this->ok('POST', 'periods', ['title' => '4분기', 'start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'ids' => [2, 3]], 201);
        $this->period = (int)$made['id'];
        $this->ok('PUT', "periods/{$this->period}/indicators", ['indicators' => array_map(static fn ($i) => ['code' => $i['code'], 'enabled' => $i['code'] === 'AX6',
            'weight' => $i['weight'], 'target' => $i['target']], $made['indicators'])]);
        $this->ok('POST', $this->at(), $this->file());
    }

    private function item(string $key, string $author, string $date, array $over = []): array
    {
        return $over + ['key' => $key, 'repo' => 'aidd', 'path' => $key, 'kind' => 'skill', 'title' => "스킬 $key", 'detail' => '설명', 'author' => $author, 'author_name' => '김',
            'made_on' => $date, 'people' => [['name' => '김', 'commits' => 3]], 'commits' => 3, 'ai_commits' => 1, 'unsure' => false];
    }

    private function file(): array
    {
        return ['type' => 'bluepulse-builds', 'made_at' => 'x', 'items' => [$this->item('a', 'kim@dev', '2026-10-01'), $this->item('b', 'KIM@dev', '2026-12-31'),
            $this->item('c', 'u3@x.kr', '2026-11-01', ['kind' => 'app', 'author_name' => '누구']), $this->item('old', 'kim@dev', '2026-09-30')]];
    }

    private function call(string $method, string $path, array $body = [], int $uid = 1): array
    {
        $session = $uid === 1 ? unlocked_session($this->pdo, $uid) : [];
        return bpulse_handle(['pdo' => $this->pdo, 'session' => &$session, 'host' => '', 'identity' => ['id' => $uid, 'email' => '', 'name' => '', 'owner' => $uid === 1]],
            ['method' => $method, 'seg' => explode('/', $path), 'body' => $body, 'xhr' => true]);
    }

    private function ok(string $method, string $path, array $body = [], int $status = 200): array
    {
        $res = $this->call($method, $path, $body);
        $this->assertSame($status, $res['status'], json_encode($res['data'], JSON_UNESCAPED_UNICODE));
        return $res['data'];
    }

    private function at(string $tail = ''): string
    {
        return "periods/{$this->period}/candidates$tail";
    }

    private function amount(int $uid): float
    {
        return (float)$this->ok('GET', "periods/{$this->period}/results/$uid")['indicators'][0]['amount'];
    }

    public function test_import_lists_the_period_and_changes_no_score(): void
    {
        $this->open();
        $got = $this->ok('GET', $this->at());
        $this->assertSame(['a', 'b', 'c'], array_column($got['items'], 'key'));
        $this->assertSame(1, $got['outside']);
        $by = array_column($got['authors'], null, 'author');
        $this->assertSame([2, false, 2, null], [$by['kim@dev']['count'], $by['kim@dev']['saved'], $by['kim@dev']['suggest'], $by['kim@dev']['user_id']]);
        $this->assertSame(3, $by['u3@x.kr']['suggest']);   // 이름은 달라도 메일이 같다
        $this->assertSame(0.0, $this->amount(2));
        // 다시 불러오면 새 내용으로 바뀌고, 뺀 표시와 파일에 없는 후보는 남는다
        $this->ok('PUT', $this->at('/hidden'), ['keys' => ['a'], 'hidden' => true]);
        $got = $this->ok('POST', $this->at(), ['items' => [$this->item('a', 'kim@dev', '2026-10-02', ['title' => '새 이름'])]] + $this->file());
        $this->assertSame([['a', '새 이름', true], ['b', '스킬 b', false], ['c', '스킬 c', false]], array_map(static fn ($c) => [$c['key'], $c['title'], $c['hidden']], $got['items']));
    }

    public function test_bundle_counts_once_and_deleting_gives_the_candidates_back(): void
    {
        $this->open();
        $body = ['keys' => ['a', 'b'], 'level' => 2, 'bundle' => true, 'title' => '스킬 묶음', 'user_id' => 2];
        $got = $this->ok('POST', $this->at('/register'), $body);
        $used = array_column($got['items'], 'used');
        $this->assertSame([$used[0], $used[0], null], $used);
        $this->assertSame(['스킬 묶음', 2, '김'], [$used[0]['title'], $used[0]['level'], $used[0]['name']]);
        $this->assertSame(2.0, $this->amount(2));
        $ev = $this->ok('GET', "periods/{$this->period}/results/2")['indicators'][0]['evidence'];
        $this->assertSame([1, '2026-12-31'], [count($ev), $ev[0]['date']]);
        $this->assertSame(409, $this->call('POST', $this->at('/register'), ['keys' => ['c', 'a']] + $body)['status']);
        $this->assertSame(2.0, $this->amount(2));

        $this->ok('DELETE', "periods/{$this->period}/results/2/builds/{$ev[0]['build_id']}");
        $this->assertSame([null, null, null], array_column($this->ok('GET', $this->at())['items'], 'used'));
        $this->ok('POST', $this->at('/register'), $body);
        $this->ok('DELETE', "periods/{$this->period}", ['contents' => $this->ok('GET', "periods/{$this->period}/contents")]);
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM bpulse_build_source')->fetchColumn());
        $this->assertSame(4, (int)$this->pdo->query('SELECT COUNT(*) FROM bpulse_cand')->fetchColumn());
    }

    public function test_one_by_one_goes_to_the_linked_person_or_nobody(): void
    {
        $this->open();
        $body = ['keys' => ['a', 'b', 'c'], 'level' => 1, 'bundle' => false];
        $this->assertSame(422, $this->call('POST', $this->at('/register'), $body)['status']);   // 추천만으로는 등록하지 않는다
        $this->ok('PUT', $this->at('/authors'), ['map' => ['kim@dev' => 2]]);
        $this->assertSame(422, $this->call('POST', $this->at('/register'), $body)['status']);
        $this->assertSame(0.0, $this->amount(2));   // 하나라도 안 되면 모두 등록하지 않는다
        $this->ok('PUT', $this->at('/authors'), ['map' => ['u3@x.kr' => 4]]);
        $this->assertStringContainsString('대상이 아닙니다', $this->call('POST', $this->at('/register'), $body)['data']['detail']);
        $this->ok('PUT', $this->at('/authors'), ['map' => ['u3@x.kr' => 3]]);
        $this->ok('POST', $this->at('/register'), $body);
        $this->assertSame([2.0, 1.0], [$this->amount(2), $this->amount(3)]);
        $got = $this->ok('PUT', $this->at('/authors'), ['map' => ['u3@x.kr' => null]]);
        $this->assertSame([true, null], [array_column($got['authors'], null, 'author')['u3@x.kr']['saved'], array_column($got['authors'], null, 'author')['u3@x.kr']['user_id']]);
    }

    public function test_people_outside_the_evaluation_cannot_be_registered(): void
    {
        $this->open();
        $this->assertSame([false, false, false], array_column($this->ok('GET', $this->at())['items'], 'out'));   // 연결 전에는 모른다
        $got = $this->ok('PUT', $this->at('/authors'), ['map' => ['kim@dev' => 4, 'u3@x.kr' => null]]);
        $this->assertSame([true, true, true], array_column($got['items'], 'out'));
        foreach (['a', 'c'] as $key) $this->assertSame(422, $this->call('POST', $this->at('/register'), ['keys' => [$key], 'level' => 1, 'bundle' => true, 'title' => 't', 'user_id' => 2])['status']);
        $this->ok('PUT', "periods/{$this->period}", ['ids' => [2, 3, 4]]);
        $this->assertSame([false, false, true], array_column($this->ok('GET', $this->at())['items'], 'out'));
    }

    public function test_registered_ones_can_be_changed_or_cancelled_together(): void
    {
        $this->open();
        $this->ok('PUT', $this->at('/authors'), ['map' => ['kim@dev' => 2, 'u3@x.kr' => 3]]);
        $got = $this->ok('POST', $this->at('/register'), ['keys' => ['a', 'b', 'c'], 'level' => 3, 'bundle' => false]);
        $ids = array_column(array_column($got['items'], 'used'), 'id');
        $builds = "periods/{$this->period}/builds";
        $this->assertSame([6.0, 3.0], [$this->amount(2), $this->amount(3)]);
        $this->assertSame([1, 3, 1], array_column(array_column($this->ok('PUT', $builds, ['builds' => [$ids[0], $ids[2]], 'level' => 1])['items'], 'used'), 'level'));
        $this->assertSame([4.0, 1.0], [$this->amount(2), $this->amount(3)]);
        foreach ([[], ['builds' => $ids], ['builds' => [], 'level' => 1], ['builds' => $ids, 'level' => 4], ['builds' => $ids, 'level' => '1'], ['builds' => ['1'], 'level' => 1]] as $b) $this->assertSame(422, $this->call('PUT', $builds, $b)['status']);
        $this->assertSame(404, $this->call('PUT', $builds, ['builds' => [$ids[0], 999], 'level' => null])['status']);   // 하나라도 없으면 모두 그대로다
        $this->assertSame([4.0, 1.0], [$this->amount(2), $this->amount(3)]);
        $this->assertSame([null, null, null], array_column($this->ok('PUT', $builds, ['builds' => $ids, 'level' => null])['items'], 'used'));
        $this->assertSame([0.0, 0.0], [$this->amount(2), $this->amount(3)]);
        $this->assertSame($this->call('GET', 'nothing', [], 2), $this->call('PUT', $builds, ['builds' => $ids, 'level' => 1], 2));
    }

    public function test_only_the_best_few_count_and_the_rest_stay_visible(): void
    {
        $this->open();
        $ax6 = fn () => $this->ok('GET', "periods/{$this->period}/results/2")['indicators'][0];
        $put = fn (array $o) => $this->call('PUT', "periods/{$this->period}/indicators", ['indicators' => array_map(static fn ($i) => array_diff_key(($i['code'] === 'AX6' ? $o : []) + $i, ['area' => 1]),
            $this->ok('GET', "periods/{$this->period}")['indicators'])]);
        foreach ([1, 3, 1, 2, 1, 1, 3, 1] as $k => $level) $this->ok('POST', "periods/{$this->period}/results/2/builds", ['kind' => 'skill', 'title' => "실적$k", 'made_on' => '2026-10-1' . $k, 'level' => $level, 'url' => '']);
        $this->assertSame([11.0, 6], [(float)$ax6()['amount'], $ax6()['cap']]);   // 3+3+2+1+1+1
        $this->assertSame(['실적5', '실적7'], array_map(static fn ($e) => mb_substr($e['title'], -15, 3), array_values(array_filter($ax6()['evidence'], static fn ($e) => $e['over'] ?? false))));
        $this->assertCount(8, $ax6()['evidence']);

        $this->assertSame(200, $put(['cap' => 2])['status']);
        $this->assertSame(6.0, (float)$ax6()['amount']);
        $this->assertSame(200, $put([])['status']);   // 다른 것만 고쳐도 남는다
        $this->assertSame(2, $ax6()['cap']);
        $share = $this->ok('POST', "periods/{$this->period}/shares/preview", ['subjects' => [2], 'audience' => 'self', 'depth' => 'evidence', 'viewers' => [], 'show_reason' => false])['rows'][0]['indicators'][0];
        $this->assertCount(6, array_filter($share['evidence'], static fn ($e) => $e['over'] ?? false));
        $this->assertSame(200, $put(['cap' => null])['status']);
        $this->assertSame([13.0, null], [(float)$ax6()['amount'], $ax6()['cap']]);
        foreach ([0, -1, 1000, 1.5, '6', []] as $bad) $this->assertSame(422, $put(['cap' => $bad])['status']);
        $this->assertArrayNotHasKey('cap', $this->ok('GET', "periods/{$this->period}")['indicators'][0]);   // 다른 지표에는 없다
    }

    public function test_old_evaluations_get_the_limit_once(): void
    {
        $this->open();
        $cap = fn () => array_column($this->ok('GET', "periods/{$this->period}")['indicators'], 'cap', 'code')['AX6'];
        $this->pdo->exec('ALTER TABLE bpulse_indicator DROP COLUMN cap');
        bpulse_migrate($this->pdo);
        $this->assertSame(6, $cap());
        $this->pdo->exec("UPDATE bpulse_indicator SET cap = NULL WHERE code = 'AX6'");
        bpulse_migrate($this->pdo);
        $this->assertNull($cap());   // 대표가 비워 둔 것은 되살리지 않는다
    }

    public function test_bad_requests_are_refused(): void
    {
        $this->open();
        $file = $this->file();
        $files = [[], ['items' => $file['items']], ['type' => 'x'] + $file, ['items' => []] + $file, ['items' => ['x']] + $file];
        foreach ([['key' => ''], ['key' => str_repeat('a', 191)], ['kind' => 'x'], ['kind' => []], ['title' => null], ['author' => ' '], ['made_on' => '어제'], ['made_on' => null]] as $o) $files[] = ['items' => [$this->item('z', 'k', '2026-10-01', $o)]] + $file;
        foreach ($files as $f) $this->assertSame(422, $this->call('POST', $this->at(), $f)['status'], json_encode($f, JSON_UNESCAPED_UNICODE));
        $good = ['keys' => ['a'], 'level' => 1, 'bundle' => true, 'title' => 't', 'user_id' => 2];
        foreach ([['keys' => []], ['keys' => ['old']], ['keys' => ['nope']], ['keys' => [['a']]], ['level' => 4], ['level' => null], ['bundle' => null], ['title' => ' '], ['title' => null], ['user_id' => null]] as $o) {
            $this->assertSame(422, $this->call('POST', $this->at('/register'), $o + $good)['status'], json_encode($o));
        }
        $this->assertSame(404, $this->call('POST', $this->at('/register'), ['user_id' => 4] + $good)['status']);
        foreach ([['map' => []], ['map' => ['nobody' => 2]], ['map' => ['kim@dev' => 99]]] as $b) $this->assertSame(422, $this->call('PUT', $this->at('/authors'), $b)['status']);
        $this->assertSame(422, $this->call('PUT', $this->at('/hidden'), ['keys' => ['a']])['status']);
        $this->assertSame(3, count(array_filter($this->ok('GET', $this->at())['items'], static fn ($c) => !$c['used'] && !$c['hidden'])));
        $missing = $this->call('GET', 'nothing', [], 2);
        foreach ([['GET', ''], ['POST', ''], ['PUT', '/authors'], ['PUT', '/hidden'], ['POST', '/register']] as [$m, $p]) $this->assertSame($missing, $this->call($m, $this->at($p), $good, 2));
    }
}
