<?php
/**
 * AI 개발 실적 후보를 저장소 기록에서 모아 파일로 만든다. 저장소는 읽기만 한다. 만든 파일은 BluePulse 결과 탭에서 불러온다.
 *
 *   php bluepulse/tools/collect_builds.php [저장할 파일]
 *
 * 플러그인 저장소가 사내망에 있어 사무실 PC 에서 돌린다. 파일에는 이름·날짜·만든 사람만 담고 소스는 담지 않는다.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** 실적으로 볼 모듈이 아닌 폴더 */
const COLLECT_SKIP_DIRS = ['core', 'styles', 'vendor', 'var', 'dev', 'api', 'docs', 'sql'];

function collect_git(string $repo, string ...$args): string {
    $p = proc_open(['git', '-c', 'core.quotepath=off', '-C', $repo, ...$args], [1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($p) !== 0) throw new RuntimeException('git ' . $args[0] . ' 가 실패했습니다: ' . basename($repo));
    return trim($out);
}

/** 병합을 뺀 기록. 오래된 것부터. @return array<array{hash: string, email: string, name: string, date: string, ai: bool}> */
function collect_log(string $repo, string ...$args): array {
    $out = [];
    foreach (explode("\x1e", collect_git($repo, 'log', '--no-merges', '--format=%x1e%H%x1f%ae%x1f%an%x1f%as%x1f%b', ...$args)) as $chunk) {
        $f = explode("\x1f", trim($chunk), 5);
        if (count($f) < 5) continue;
        $out[] = ['hash' => $f[0], 'email' => strtolower(trim($f[1])), 'name' => trim($f[2]), 'date' => $f[3],
            'ai' => (bool)preg_match('/co-authored-by:\s*claude|generated with .*claude/i', $f[4])];
    }
    return array_reverse($out);
}

/** 기록 하나를 후보로. 처음 올린 사람을 만든 사람으로 보고, 함께 고친 사람은 따로 적는다. */
function collect_item(string $repoName, string $path, string $kind, string $title, string $detail, array $log, ?string $root): array {
    $by = array_count_values(array_column($log, 'email'));
    arsort($by);
    $names = array_column($log, 'name', 'email');
    $people = [];
    foreach (array_slice($by, 0, 5, true) as $email => $n) $people[] = ['name' => $names[$email], 'commits' => $n];
    return ['key' => "$repoName:$path", 'repo' => $repoName, 'path' => $path, 'kind' => $kind, 'title' => mb_substr($title, 0, 150), 'detail' => mb_substr($detail, 0, 200),
        'author' => $log[0]['email'], 'author_name' => $log[0]['name'], 'made_on' => $log[0]['date'], 'people' => $people,
        'commits' => count($log), 'ai_commits' => count(array_filter($log, static fn ($c) => $c['ai'])),
        'unsure' => $log[0]['hash'] === $root];   // 저장소를 처음 만들 때 한꺼번에 들어온 것은 만든 날도 사람도 다를 수 있다
}

function collect_root(string $repo): ?string {
    return explode("\n", collect_git($repo, 'rev-list', '--max-parents=0', '--reverse', 'HEAD'))[0] ?: null;
}

/** 플러그인 저장소: 지금 남아 있는 스킬·명령·에이전트 */
function collect_plugins(string $repo, string $repoName): array {
    $root = collect_root($repo);
    $items = [];
    foreach (explode("\n", collect_git($repo, 'ls-tree', '-r', '--name-only', 'HEAD')) as $path) {
        if (!preg_match('#(?:^|/)(?:skills/([^/]+)/SKILL|(commands|agents)/([^/]+))\.md$#', $path, $m)) continue;
        $name = $m[1] !== '' ? $m[1] : $m[3];
        $text = str_replace("\r\n", "\n", collect_git($repo, 'show', "HEAD:$path"));
        $head = preg_match('/\A---\n(.*?)\n---/s', $text, $h) ? $h[1] : '';
        $detail = preg_match('/^description:[ \t]*(?:[>|][-+]?[ \t]*\n[ \t]+)?(.+)$/m', $head, $d) ? trim($d[1], " \t\"'") : '';
        // 이름을 바꾼 파일은 옛 이름까지 따라가야 처음 만든 사람이 나온다
        $items[] = collect_item($repoName, $path, ($m[2] ?? '') === 'agents' ? 'agent' : 'skill', $name, $detail, collect_log($repo, '--follow', 'HEAD', '--', $path), $root);
    }
    return $items;
}

/** iWorks: 맨 위 폴더 하나가 모듈 하나다 */
function collect_modules(string $repo, string $repoName): array {
    $root = collect_root($repo);
    $label = [];
    foreach (json_decode((string)@file_get_contents("$repo/core/worksystems.json"), true) ?: [] as $w) {
        if (preg_match('#^([^/:]+)/#', (string)($w['path'] ?? ''), $m)) $label[$m[1]] ??= [(string)($w['label'] ?? ''), (string)($w['desc'] ?? '')];
    }
    $items = [];
    foreach (explode("\n", collect_git($repo, 'ls-tree', '-d', '--name-only', 'HEAD')) as $dir) {
        if ($dir === '' || $dir[0] === '.' || in_array($dir, COLLECT_SKIP_DIRS, true)) continue;
        [$name, $detail] = $label[$dir] ?? ['', ''];
        $items[] = collect_item($repoName, $dir, 'app', $name !== '' && $name !== $dir ? "$name ($dir)" : $dir, $detail, collect_log($repo, 'HEAD', '--', $dir), $root);
    }
    return $items;
}

function collect_main(array $argv): int {
    $items = [];
    $failed = [];
    $temp = sys_get_temp_dir() . '/bluepulse-' . bin2hex(random_bytes(6));
    $local = (getenv('USERPROFILE') ?: getenv('HOME')) . '/.claude/plugins/marketplaces/blue-aidd';
    try {
        // 설치된 사본에는 마지막 기록만 있어 전체 기록을 임시로 받는다
        $url = collect_git($local, 'remote', 'get-url', 'origin');
        collect_git($local, 'clone', '-q', '--bare', $url, $temp);
        $items = collect_plugins($temp, 'blue-aidd');
    } catch (RuntimeException $e) {
        $failed[] = 'blue-aidd: 받지 못했습니다. 사내망에 연결되어 있는지 확인해 주세요. (' . $e->getMessage() . ')';
    } finally {
        if (is_dir($temp)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                @chmod($f->getPathname(), 0700);   // git 은 읽기 전용으로 만든다. 윈도에서는 그대로 지워지지 않는다
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($temp);
        }
    }
    $items = [...$items, ...collect_modules(dirname(__DIR__, 2), 'iWorks')];

    $file = $argv[1] ?? 'bluepulse-후보-' . date('Ymd') . '.json';
    file_put_contents($file, json_encode(['type' => 'bluepulse-builds', 'made_at' => date('Y-m-d H:i:s'), 'items' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    foreach (array_count_values(array_column($items, 'repo')) as $repo => $n) echo "$repo: {$n}건\n";
    foreach ($failed as $f) fwrite(STDERR, "$f\n");
    echo '저장: ' . realpath($file) . "\n";
    return $failed ? 1 : 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) exit(collect_main($argv));
