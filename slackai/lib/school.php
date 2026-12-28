<?php
/**
 * 티켓이 어느 대학 것인지 EnvHub(schools, school_access)에서 찾는다. 읽기만 한다.
 * 규칙은 blue-app ai-coach 의 resolve 와 같다: 제목의 [고객사] → 이름, 안 되면 LMS 주소(LMS 칸, 없으면 본문에 적힌 주소)의 호스트.
 */

/** 대학 이름 비교용: 공백·괄호를 빼고 "대학교" 는 "대" 로 */
function slackai_school_norm($s) {
    $s = preg_replace('/[\s·\-_()（）\[\]]/u', '', mb_strtolower((string)$s, 'UTF-8'));
    return preg_replace('/대학교$/u', '대', (string)$s);
}

/** 제목 맨 앞의 [고객사] */
function slackai_title_customer($title) {
    return preg_match('/^\s*\[([^\]]{1,40})\]/u', (string)$title, $m) ? trim($m[1]) : '';
}

function slackai_url_host($url) {
    $url = trim((string)$url);
    if ($url === '') return '';
    if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $url)) $url = 'http://' . $url;
    return strtolower((string)parse_url($url, PHP_URL_HOST));
}

/**
 * EnvHub 의 저장소 칸에서 주소만 꺼낸다. 칸에는 "git clone 주소 [폴더]" 나 안내 문구가 섞여 있다.
 * 주소에 들어 있는 계정(user:pass@)은 뺀다.
 * @return array{url:string, vcs:string} 못 찾으면 둘 다 ''
 */
function slackai_repo_parse($raw) {
    $raw = (string)$raw;
    if (preg_match('~svn(?:\+ssh)?://[^\s\'"<>]+~i', $raw, $m)) {
        return ['url' => preg_replace('~://[^/@\s]+@~', '://', rtrim($m[0], '.,)')), 'vcs' => 'svn'];
    }
    if (preg_match('~https?://[^\s\'"<>]+~i', $raw, $m)) {
        $url = preg_replace('~://[^/@\s]+@~', '://', rtrim($m[0], '.,)'));
        return ['url' => $url, 'vcs' => preg_match('~/svn/~i', $url) ? 'svn' : 'git'];
    }
    return ['url' => '', 'vcs' => ''];
}

/**
 * @return array{status:string, id?:int, name?:string, ver?:string, repo?:string, vcs?:string, vpn?:string, by?:string, candidates?:string[],
 *               schools?: array<int, array{id:int, name:string}>}
 *         status: confirmed(하나로 정해짐) | ambiguous(여럿) | none(못 찾음)
 *         schools: 찾은 대학들의 schools.id 와 이름(여럿이면 모두). 화면의 [접속정보] 가 쓴다
 */
function slackai_school_resolve(PDO $pdo, $title, $lms = '', $body = '') {
    try {
        $rows = $pdo->query("SELECT a.id, s.id AS school_id, s.name, s.ver, s.dev, s.ops, a.repo, a.vpn
                             FROM school_access a JOIN schools s ON s.id = a.school_id WHERE s.active = 1")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return ['status' => 'none'];   // EnvHub 표가 없는 DB
    }

    $hit = []; $by = '';
    $cust = slackai_school_norm(slackai_title_customer($title));
    if ($cust !== '') {
        foreach ($rows as $r) if (slackai_school_norm($r['name']) === $cust) $hit[] = $r;
        if ($hit) $by = 'title';
    }
    if (!$hit) {
        // LMS 칸이 비어 있으면 본문에 적힌 주소(앞의 몇 개)로 찾는다
        $hosts = array_filter([slackai_url_host($lms)]);
        if (!$hosts && preg_match_all('~https?://[^\s<>|"\')]+~i', (string)$body, $m)) {
            $hosts = array_filter(array_map('slackai_url_host', array_slice($m[0], 0, 5)));
        }
        if ($hosts) {
            foreach ($rows as $r) {
                foreach ([$r['ops'], $r['dev']] as $u) {
                    foreach (preg_split('/[\s,]+/', (string)$u) as $one) {
                        if ($one !== '' && in_array(slackai_url_host($one), $hosts, true)) { $hit[$r['id']] = $r; }
                    }
                }
            }
            $hit = array_values($hit);
            if ($hit) $by = 'lms';
        }
    }
    if (!$hit) return ['status' => 'none'];
    $schools = [];
    foreach ($hit as $r) $schools[(int)$r['school_id']] = ['id' => (int)$r['school_id'], 'name' => trim($r['name'] . ' ' . $r['ver'])];
    $schools = array_values($schools);
    if (count($hit) > 1) {
        return ['status' => 'ambiguous', 'by' => $by, 'candidates' => array_map(fn($r) => $r['name'] . ' ' . $r['ver'], $hit), 'schools' => $schools];
    }

    $r = $hit[0];
    $repo = slackai_repo_parse($r['repo']);
    return ['status' => 'confirmed', 'by' => $by, 'id' => (int)$r['id'], 'name' => (string)$r['name'], 'ver' => (string)$r['ver'],
            'repo' => $repo['url'], 'vcs' => $repo['vcs'], 'vpn' => trim((string)$r['vpn']), 'schools' => $schools];
}

/**
 * 이 티켓에서 접속정보(EnvHub)를 열어 볼 대학들. 화면의 [접속정보] 버튼이 쓴다.
 * 위에서 찾은 대학(여럿이면 모두)을 쓴다. 못 찾았으면 업무 화면의 [접속정보] 와 같은 규칙으로 한 번 더 찾는다:
 * LMS 칸 주소의 호스트가 대학 운영 주소의 호스트와 같다(www. 는 무시, 접속 정보가 아직 등록되지 않은 대학도 포함).
 * 번호와 이름만 준다. 접속 정보(계정·비밀번호)는 화면이 버튼을 누를 때 access/access_api.php 에서 그 대학 것만 받는다.
 * @param array $school slackai_school_resolve() 의 결과
 * @return array<int, array{id:int, name:string}>
 */
function slackai_access_schools(PDO $pdo, array $school, $lms = '') {
    if (!empty($school['schools'])) return $school['schools'];
    $bare = fn($u) => (string)preg_replace('/^www\./', '', slackai_url_host($u));
    $host = $bare($lms);
    if ($host === '') return [];
    try {
        $rows = $pdo->query("SELECT id, name, ver, ops FROM schools WHERE active = 1 AND ops <> ''")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];   // EnvHub 표가 없는 DB
    }
    $out = [];
    foreach ($rows as $r) {
        foreach (preg_split('/[\s,]+/', (string)$r['ops']) as $one) {
            if ($one !== '' && $bare($one) === $host) { $out[] = ['id' => (int)$r['id'], 'name' => trim($r['name'] . ' ' . $r['ver'])]; break; }
        }
    }
    return $out;
}
