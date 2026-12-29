<?php
/**
 * AI 개발 실적 후보. tools/collect_builds.php 가 저장소 기록에서 모은 파일을 불러와, 대표가 고른 것만 실적(bpulse_build)으로 등록한다.
 * 불러오기만으로는 점수가 바뀌지 않는다. 얼마나 쓰였는지는 기록에 없어 대표가 정한다.
 */

/** @param array $in 수집 파일의 내용 {type, items: [...]}. 같은 후보는 새 내용으로 바꾸고, 파일에 없는 후보는 남긴다. */
function bpulse_cands_import(PDO $pdo, array $in): void {
    $bad = new BpulseError('수집 도구로 만든 후보 파일이 아닙니다', 422);
    $items = $in['items'] ?? null;
    if (($in['type'] ?? null) !== 'bluepulse-builds' || !is_array($items) || !$items) throw $bad;
    if (count($items) > 3000) throw new BpulseError('후보가 너무 많습니다(3000건까지)', 422);
    $rows = [];
    foreach ($items as $i) {
        if (!is_array($i)) throw $bad;
        foreach (['key' => 190, 'repo' => 40, 'title' => 150, 'author' => 190] as $k => $max) {
            if (!is_string($i[$k] ?? null) || trim($i[$k]) === '' || mb_strlen($i[$k]) > $max) throw $bad;
        }
        if (!isset(BPULSE_BUILD_KINDS[is_string($i['kind'] ?? null) ? $i['kind'] : ''])) throw $bad;
        $people = array_map(static fn ($p) => ['name' => mb_substr((string)($p['name'] ?? ''), 0, 60), 'commits' => (int)($p['commits'] ?? 0)],
            array_slice(array_filter(is_array($i['people'] ?? null) ? $i['people'] : [], 'is_array'), 0, 5));
        $rows[$i['key']] = [$i['key'], $i['repo'], $i['kind'], trim($i['title']), mb_substr((string)(is_string($i['detail'] ?? null) ? $i['detail'] : ''), 0, 200),
            strtolower($i['author']), mb_substr((string)(is_string($i['author_name'] ?? null) ? $i['author_name'] : ''), 0, 60), bpulse_want_date($i['made_on'] ?? null, '만든 날짜'),
            json_encode(['people' => $people, 'commits' => (int)($i['commits'] ?? 0), 'ai_commits' => (int)($i['ai_commits'] ?? 0), 'unsure' => ($i['unsure'] ?? false) === true], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
    }
    $pdo->beginTransaction();
    try {
        $hidden = array_column(bpulse_rows($pdo, 'SELECT ckey FROM bpulse_cand WHERE hidden = 1'), 'ckey', 'ckey');
        $del = $pdo->prepare('DELETE FROM bpulse_cand WHERE ckey = ?');
        $ins = $pdo->prepare('INSERT INTO bpulse_cand (ckey, repo, kind, title, detail, author, author_name, made_on, info, hidden) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($rows as $key => $r) {
            $del->execute([(string)$key]);
            $ins->execute([...$r, isset($hidden[$key]) ? 1 : 0]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * 이 평가의 기간에 드는 후보와, 저장소 계정 ↔ 구성원 연결.
 *
 * @return array{items: array, authors: array, outside: int}
 */
function bpulse_cands(PDO $pdo, int $periodId): array {
    $period = bpulse_period($pdo, $periodId);
    $used = [];
    foreach (bpulse_rows($pdo, 'SELECT s.ckey, b.id, b.title, b.level, u.name FROM bpulse_build_source s JOIN bpulse_build b ON b.id = s.build_id
                                  LEFT JOIN portal_users u ON u.id = b.user_id WHERE b.period_id = ?', [$periodId]) as $r) {
        $used[$r['ckey']] = ['id' => (int)$r['id'], 'title' => $r['title'], 'level' => (int)$r['level'], 'name' => (string)$r['name']];
    }
    $items = $authors = [];
    $outside = 0;
    foreach (bpulse_rows($pdo, 'SELECT * FROM bpulse_cand ORDER BY author, repo, made_on, ckey') as $r) {
        $authors[$r['author']] ??= ['author' => $r['author'], 'name' => $r['author_name'], 'count' => 0];
        if ($r['made_on'] < $period['start_date'] || $r['made_on'] > $period['end_date']) { $outside++; continue; }
        $authors[$r['author']]['count']++;
        $items[] = ['key' => $r['ckey'], 'repo' => $r['repo'], 'kind' => $r['kind'], 'title' => $r['title'], 'detail' => $r['detail'], 'author' => $r['author'],
            'made_on' => $r['made_on'], 'hidden' => (bool)$r['hidden'], 'used' => $used[$r['ckey']] ?? null] + json_decode($r['info'], true, 512, JSON_THROW_ON_ERROR);
    }

    $saved = array_column(bpulse_rows($pdo, 'SELECT author, user_id FROM bpulse_git_map'), 'user_id', 'author');
    $main = bpulse_alias_map($pdo);
    $byName = $byMail = [];
    foreach (bpulse_candidates($pdo) as $u) {
        $byName[$u['name']][] = (int)$u['id'];
        $byMail[strtolower($u['email'])] = (int)$u['id'];
    }
    foreach (bpulse_aliases($pdo) as $a) $byMail[strtolower($a['alias_email'])] = $a['user_id'];
    foreach ($authors as $key => &$a) {
        $same = $byName[$a['name']] ?? [];
        $a['saved'] = array_key_exists($key, $saved);
        $a['user_id'] = isset($saved[$key]) ? $main[$saved[$key]] ?? (int)$saved[$key] : null;
        $a['suggest'] = $byMail[$key] ?? (count($same) === 1 ? $same[0] : null);   // 동명이인이면 추천하지 않는다
    }
    unset($a);
    // 연결이 저장된 사람 가운데 이 평가의 대상이 아니면 고를 수 없다. 추천만 된 사람은 아직 모르는 것이다
    $members = array_map('intval', array_column($period['members'], 'id'));
    foreach ($items as &$i) $i['out'] = $authors[$i['author']]['saved'] && !in_array($authors[$i['author']]['user_id'], $members, true);
    unset($i);
    return ['items' => $items, 'authors' => array_values($authors), 'outside' => $outside];
}

/** @param mixed $map 저장소 계정 → portal_users.id. null 은 구성원이 아니다 */
function bpulse_git_map_save(PDO $pdo, mixed $map): void {
    if (!is_array($map) || !$map) throw new BpulseError('저장할 연결이 없습니다', 422);
    $known = array_map('intval', array_column(bpulse_candidates($pdo), 'id'));
    $authors = array_column(bpulse_rows($pdo, 'SELECT DISTINCT author FROM bpulse_cand'), 'author');
    foreach ($map as $author => $uid) {
        if (!in_array((string)$author, $authors, true)) throw new BpulseError('후보에 없는 저장소 계정입니다. 화면을 새로 고쳐 주세요', 422);
        if ($uid !== null && !in_array($uid, $known, true)) throw new BpulseError('포털 계정에 없는 사람이 있습니다', 422);
    }
    $pdo->beginTransaction();
    try {
        foreach ($map as $author => $uid) {
            $pdo->prepare('DELETE FROM bpulse_git_map WHERE author = ?')->execute([(string)$author]);
            $pdo->prepare('INSERT INTO bpulse_git_map (author, user_id) VALUES (?, ?)')->execute([(string)$author, $uid]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** 고른 후보를 가져온다. 하나라도 이 평가에 없으면 거절한다. @return array<string, array> */
function bpulse_cands_pick(array $all, mixed $keys): array {
    if (!is_array($keys) || !$keys) throw new BpulseError('후보를 먼저 골라 주세요', 422);
    $by = array_column($all['items'], null, 'key');
    $picked = [];
    foreach ($keys as $k) {
        if (!is_string($k) || !isset($by[$k])) throw new BpulseError('이 평가에 없는 후보가 있습니다. 화면을 새로 고쳐 주세요', 422);
        $picked[$k] = $by[$k];
    }
    return $picked;
}

function bpulse_cands_hide(PDO $pdo, int $periodId, array $in): void {
    if (!is_bool($in['hidden'] ?? null)) throw new BpulseError('요청이 올바르지 않습니다', 422);
    $st = $pdo->prepare('UPDATE bpulse_cand SET hidden = ? WHERE ckey = ?');
    foreach (bpulse_cands_pick(bpulse_cands($pdo, $periodId), $in['keys'] ?? null) as $key => $_) $st->execute([(int)$in['hidden'], $key]);
}

/**
 * 고른 후보를 실적으로 등록한다.
 *
 * @param array $in {keys, level, bundle: bool, title, user_id} — bundle 이면 모두를 title 이름의 실적 한 건으로 user_id 에게 등록한다.
 *                  아니면 하나씩, 저장해 둔 연결의 구성원에게 등록한다.
 */
function bpulse_cands_register(PDO $pdo, int $periodId, array $in): void {
    if (!is_bool($in['bundle'] ?? null)) throw new BpulseError('묶는 방법을 골라 주세요', 422);
    $pdo->beginTransaction();
    try {
        $all = bpulse_cands($pdo, $periodId);
        $picked = bpulse_cands_pick($all, $in['keys'] ?? null);
        foreach ($picked as $c) {
            if ($c['used']) throw new BpulseError("이미 등록한 후보입니다: {$c['title']}", 409);
            if ($c['out']) throw new BpulseError("{$c['title']}: 만든 사람이 이 평가의 대상이 아닙니다", 422);
        }

        $source = $pdo->prepare('INSERT INTO bpulse_build_source (build_id, ckey) VALUES (?, ?)');
        $add = static function (int $userId, string $kind, mixed $title, string $madeOn, array $keys) use ($pdo, $periodId, $in, $source): void {
            $id = bpulse_build_add($pdo, $periodId, $userId, ['kind' => $kind, 'title' => $title, 'url' => '', 'made_on' => $madeOn, 'level' => $in['level'] ?? null]);
            foreach ($keys as $k) $source->execute([$id, $k]);
        };
        if ($in['bundle']) {
            if (!is_int($in['user_id'] ?? null)) throw new BpulseError('누구의 실적인지 골라 주세요', 422);
            $kinds = array_count_values(array_column($picked, 'kind'));
            arsort($kinds);
            $add($in['user_id'], array_key_first($kinds), $in['title'] ?? null, max(array_column($picked, 'made_on')), array_keys($picked));
        } else {
            $who = array_column($all['authors'], null, 'author');
            foreach ($picked as $key => $c) {
                $uid = $who[$c['author']]['user_id'];
                if ($uid === null) throw new BpulseError("{$c['title']}: 만든 사람의 저장소 계정을 구성원과 먼저 연결해 주세요", 422);
                $add($uid, $c['kind'], $c['title'], $c['made_on'], [$key]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
