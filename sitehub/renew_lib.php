<?php
/**
 * 유지보수 재계약 보드 (임시) — renew.php · renew_api.php 가 쓴다.
 *  - 사이트마다 '지금 재계약할 계약' 하나를 골라 네 단계(견적서 생성 · 견적서 발송 · 계약서 발송 · 계약 체결)를 한 줄로 보여 준다.
 *  - 만료일은 계약 탭(lab_site_contracts)에서. 단계는 SiteQuote(bq_quotes)에 값이 있으면 그 값을 쓰고, 없을 때만 여기서 직접 적는다.
 *    · 견적서 생성 ← 그 사이트 유지보수 견적의 발행 파일   · 견적서 발송 ← SiteQuote 에 기록이 없어 항상 직접 입력
 *    · 계약서 발송 ← 계약 진행 '계약서 발송' 이상          · 계약 체결  ← '계약 체결' · 수주, 또는 계약 탭에 다음 계약이 들어옴
 *  - 볼 수 있는 사람: SITEHUB_RENEW_EMAILS + 포털 고정 관리자(core/board.php OWNER_ADMINS). 화면·API 둘 다 막는다.
 *  - 표는 이 파일이 만든다(lab_renewals · lab_renewal_files) — db.php 의 스키마는 건드리지 않는다. 올린 파일은 var/sitehub/renew/.
 */
require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/db.php';

const SITEHUB_RENEW_EMAILS   = ['jian@bluesoft.co.kr', 'pink@bluesoft.co.kr'];
const SITEHUB_RENEW_KINDS    = ['annual', 'monthly'];   // 유지보수 계약만 — 건별·호스팅만·개발중·무상·미계약은 재계약 대상이 아니다
const SITEHUB_RENEW_KEEP_DAYS = 90;                      // 끝난 지 이만큼 안 지난 계약은 계속 '이번 재계약'으로 본다(체결한 뒤에도 한동안 보이게)
const SITEHUB_RENEW_SOON_DAYS = 60;
const SITEHUB_RENEW_MAX_MB   = 20;
const SITEHUB_RENEW_EXT      = ['pdf', 'xlsx', 'xls', 'hwp', 'hwpx', 'doc', 'docx', 'png', 'jpg', 'jpeg', 'zip'];
const SITEHUB_RENEW_STAGES   = ['quote_made' => '견적서 생성', 'quote_sent' => '견적서 발송', 'contract_sent' => '계약서 발송', 'signed' => '계약 체결'];

function sitehub_can_renew(?array $u): bool {
    if ($u === null || empty($u['email'])) return false;
    $email = strtolower((string)$u['email']);
    if (in_array($email, SITEHUB_RENEW_EMAILS, true)) return true;
    require_once __DIR__ . '/../core/board.php';
    return board_is_owner($email);
}

function sitehub_renew_init(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS `lab_renewals` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '재계약 진행 id',
        `site_id` INT UNSIGNED NOT NULL COMMENT 'lab_sites.id',
        `contract_id` INT UNSIGNED NOT NULL COMMENT '재계약할(끝나는) lab_site_contracts.id',
        `quote_made_on` DATE NULL COMMENT '견적서 생성일 — 직접 적은 값 (SiteQuote 값이 있으면 그쪽이 먼저)',
        `quote_sent_on` DATE NULL COMMENT '견적서 발송일',
        `contract_sent_on` DATE NULL COMMENT '계약서 발송일',
        `signed_on` DATE NULL COMMENT '계약 체결일',
        `note` TEXT NULL COMMENT '메모',
        `updated_at` DATETIME NULL COMMENT '마지막 수정 시각',
        `updated_by` VARCHAR(200) NULL COMMENT '마지막 수정자 portal_users.email',
        PRIMARY KEY (`id`), UNIQUE KEY `uq_contract` (`site_id`, `contract_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='유지보수 재계약 보드(임시) — 계약 1건의 재계약 진행'");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `lab_renewal_files` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '파일 id',
        `renewal_id` INT UNSIGNED NOT NULL COMMENT 'lab_renewals.id',
        `kind` VARCHAR(10) NOT NULL COMMENT 'quote=견적서 · contract=계약서',
        `name` VARCHAR(255) NOT NULL COMMENT '올린 파일 이름',
        `stored` VARCHAR(80) NOT NULL COMMENT 'var/sitehub/renew/ 안의 저장 이름(난수)',
        `size` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '바이트',
        `uploaded_at` DATETIME NOT NULL COMMENT '올린 시각',
        `uploaded_by` VARCHAR(200) NOT NULL DEFAULT '' COMMENT '올린 사람 portal_users.email',
        PRIMARY KEY (`id`), KEY `ix_renewal` (`renewal_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='유지보수 재계약 보드(임시) — 올린 견적서·계약서 파일'");
}

function sitehub_renew_dir(): string {
    $d = dirname(__DIR__) . '/var/sitehub/renew';
    if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) throw new Exception('저장 폴더를 만들 수 없습니다: var/sitehub/renew (웹 서버 쓰기 권한 확인)');
    // var/ 는 이미 웹에서 막혀 있지만 이 폴더에도 한 번 더 — 내려받기는 renew_api.php 로만
    if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\n");
    return $d;
}

function sitehub_renew_has_quotes(PDO $pdo): bool {
    static $has = null;
    if ($has === null) $has = (bool)$pdo->query("SHOW TABLES LIKE 'bq_quotes'")->fetchColumn();
    return $has;
}

/** 사이트마다 이번에 재계약할 계약 하나 — 끝난 지 90일 안 지난 것 중 가장 먼저 끝나는 것, 없으면 가장 늦게 끝난 것 */
function sitehub_renew_targets(PDO $pdo): array {
    $in = "'" . implode("','", SITEHUB_RENEW_KINDS) . "'";
    $rows = $pdo->query("SELECT c.id, c.site_id, c.kind, c.start_date, c.end_date, c.amount, c.vat_included, c.created_at, s.name
                         FROM lab_site_contracts c JOIN lab_sites s ON s.id = c.site_id
                         WHERE s.archived = 0 AND c.kind IN ({$in}) AND c.end_date IS NOT NULL
                         ORDER BY c.site_id, c.end_date, c.id")->fetchAll();
    $bySite = [];
    foreach ($rows as $r) $bySite[(int)$r['site_id']][] = $r;
    $cut = date('Y-m-d', strtotime('-' . SITEHUB_RENEW_KEEP_DAYS . ' days'));
    $out = [];
    foreach ($bySite as $sid => $list) {
        $target = null;
        foreach ($list as $c) if ($c['end_date'] >= $cut) { $target = $c; break; }
        if (!$target) $target = end($list);
        $next = null;   // 계약 탭에 이미 들어온 다음 계약 — 체결된 것으로 본다
        foreach ($list as $c) if ($c['end_date'] > $target['end_date'] && (int)$c['id'] !== (int)$target['id']) { $next = $c; break; }
        $out[$sid] = ['target' => $target, 'next' => $next];
    }
    return $out;
}

/** SiteQuote 에서 그 계약을 잇는 유지보수 견적(가장 최근 것)과 단계 날짜 */
function sitehub_renew_quotes(PDO $pdo, array $targets): array {
    if (!$targets || !sitehub_renew_has_quotes($pdo)) return [];
    $ids = implode(',', array_map('intval', array_keys($targets)));
    $rows = $pdo->query("SELECT id, site_id, status, quote_no, quote_date, period_from, period_to, total, file_name, file_path,
                                contract_state, contract_file, contract_name, contract_url, contract_id, issued_at, updated_at, created_at
                         FROM bq_quotes WHERE type = 'renew' AND status <> 'lost' AND site_id IN ({$ids}) ORDER BY id DESC")->fetchAll();
    // 이 계약 바로 뒤 기간의 견적 하나 — 기간이 가장 이른 것, 같으면 최근에 만든 것. 기간이 비었으면 이 계약이 시작된 뒤에 만든 것
    $out = [];
    foreach ($rows as $q) {
        $sid = (int)$q['site_id'];
        $t = $targets[$sid]['target'];
        $after = $q['period_to'] ? $q['period_to'] > $t['end_date'] : ($t['start_date'] === null || substr((string)$q['created_at'], 0, 10) > $t['start_date']);
        if (!$after) continue;
        $from = $q['period_from'] ?: '9999-12-31';
        if (!isset($out[$sid]) || $from < ($out[$sid]['period_from'] ?: '9999-12-31')) $out[$sid] = $q;
    }
    if (!$out) return [];
    // 계약서 발송 · 체결 날짜는 진행 기록에서 (없으면 마지막 수정일)
    $qids = implode(',', array_map(fn($q) => (int)$q['id'], $out));
    $ev = [];
    foreach ($pdo->query("SELECT quote_id, at, text FROM bq_events WHERE quote_id IN ({$qids}) AND (text LIKE '계약: %' OR text LIKE '상태: %') ORDER BY id") as $e) {
        $qid = (int)$e['quote_id'];
        if ($e['text'] === '계약: 계약서 발송') $ev[$qid]['sent'] = substr($e['at'], 0, 10);
        if ($e['text'] === '계약: 계약 체결' || str_ends_with($e['text'], '→ 수주')) $ev[$qid]['signed'] = substr($e['at'], 0, 10);
    }
    foreach ($out as $sid => $q) {
        $fallback = substr((string)($q['updated_at'] ?: $q['created_at']), 0, 10);
        $out[$sid]['_sent_on']   = $ev[(int)$q['id']]['sent'] ?? $fallback;
        $out[$sid]['_signed_on'] = $ev[(int)$q['id']]['signed'] ?? $fallback;
    }
    return $out;
}

function sitehub_renew_board(PDO $pdo): array {
    sitehub_renew_init($pdo);
    $targets = sitehub_renew_targets($pdo);
    $quotes  = sitehub_renew_quotes($pdo, $targets);
    $recs = [];
    foreach ($pdo->query("SELECT * FROM lab_renewals") as $r) $recs[$r['site_id'] . ':' . $r['contract_id']] = $r;
    $files = [];
    foreach ($pdo->query("SELECT f.id, f.renewal_id, f.kind, f.name, f.size, f.uploaded_at, COALESCE(u.name, f.uploaded_by) AS by_name
                          FROM lab_renewal_files f LEFT JOIN portal_users u ON u.email = f.uploaded_by AND f.uploaded_by <> '' ORDER BY f.id") as $f) {
        $files[(int)$f['renewal_id']][] = $f;
    }
    $today = strtotime(date('Y-m-d'));
    $rows = [];
    foreach ($targets as $sid => $tn) {
        $t = $tn['target']; $n = $tn['next'];
        $rec = $recs[$sid . ':' . $t['id']] ?? null;
        $q = $quotes[$sid] ?? null;
        // 단계마다 {on: 날짜|null, src: quote(SiteQuote)|contract(계약 탭)|manual|''}
        $auto = ['quote_made' => null, 'quote_sent' => null, 'contract_sent' => null, 'signed' => null];
        if ($q) {
            if ($q['file_path'] !== '') $auto['quote_made'] = ['on' => substr((string)($q['issued_at'] ?: $q['quote_date'] ?: $q['created_at']), 0, 10), 'src' => 'quote'];
            if (in_array($q['contract_state'], ['sent', 'signed'], true)) $auto['contract_sent'] = ['on' => $q['_sent_on'], 'src' => 'quote'];
            if ($q['contract_state'] === 'signed' || $q['status'] === 'won') $auto['signed'] = ['on' => $q['_signed_on'], 'src' => 'quote'];
        }
        if (!$auto['signed'] && $n) $auto['signed'] = ['on' => substr((string)$n['created_at'], 0, 10), 'src' => 'contract'];
        $stages = [];
        foreach (SITEHUB_RENEW_STAGES as $k => $label) {
            $manual = $rec[$k . '_on'] ?? null;
            $stages[$k] = $auto[$k] ?: ['on' => $manual, 'src' => $manual ? 'manual' : ''];
        }
        // 앞 단계가 비어도 뒤 단계가 끝났으면 거기까지 온 것 — '지금 할 차례'는 끝난 마지막 단계의 다음
        $keys = array_keys(SITEHUB_RENEW_STAGES);
        $last = -1;
        foreach ($keys as $i => $k) if ($stages[$k]['on']) $last = $i;
        $fl = ['quote' => [], 'contract' => []];
        if ($q && $q['file_path'] !== '') $fl['quote'][] = ['src' => 'quote', 'qid' => (int)$q['id'], 'name' => $q['file_name'], 'at' => substr((string)($q['issued_at'] ?: $q['created_at']), 0, 10), 'by' => 'SiteQuote'];
        if ($q && $q['contract_file'] !== '') $fl['contract'][] = ['src' => 'quote', 'qid' => (int)$q['id'], 'name' => $q['contract_name'], 'at' => substr((string)$q['updated_at'], 0, 10), 'by' => 'SiteQuote'];
        foreach ($rec ? ($files[(int)$rec['id']] ?? []) : [] as $f) {
            if (isset($fl[$f['kind']])) $fl[$f['kind']][] = ['src' => 'upload', 'id' => (int)$f['id'], 'name' => $f['name'], 'at' => substr($f['uploaded_at'], 0, 10), 'by' => (string)$f['by_name'], 'size' => (int)$f['size']];
        }
        $rows[] = [
            'site_id' => $sid, 'contract_id' => (int)$t['id'], 'name' => $t['name'],
            'kind' => sitehub_contract_kinds()[$t['kind']] ?? $t['kind'],
            'start' => $t['start_date'], 'end' => $t['end_date'],
            'dday' => (int)floor((strtotime($t['end_date']) - $today) / 86400),
            'amount' => $t['amount'] === null ? null : (int)$t['amount'], 'vat_included' => (int)$t['vat_included'],
            'next_end' => $n ? $n['end_date'] : null,
            'stages' => $stages, 'step' => $last + 1,   // 0=견적서 아직 … 4=체결
            'files' => $fl, 'note' => (string)($rec['note'] ?? ''),
            'quote' => $q ? ['id' => (int)$q['id'], 'no' => $q['quote_no'], 'total' => (int)$q['total'], 'contract_url' => $q['contract_url']] : null,
            'updated_at' => $rec['updated_at'] ?? null,
        ];
    }
    usort($rows, fn($a, $b) => [$a['end'], $a['name']] <=> [$b['end'], $b['name']]);
    return ['rows' => $rows, 'soon_days' => SITEHUB_RENEW_SOON_DAYS, 'today' => date('Y-m-d'), 'has_quotes' => sitehub_renew_has_quotes($pdo),
            'max_mb' => SITEHUB_RENEW_MAX_MB, 'ext' => SITEHUB_RENEW_EXT];
}

/** 그 사이트의 지금 재계약 대상이 맞는지 확인하고 진행 행을 돌려준다(없으면 만든다) */
function sitehub_renew_record(PDO $pdo, array $me, int $siteId, int $contractId): array {
    sitehub_renew_init($pdo);
    $t = sitehub_renew_targets($pdo)[$siteId]['target'] ?? null;
    if (!$t || (int)$t['id'] !== $contractId) throw new Exception('재계약 대상 계약이 바뀌었습니다. 화면을 새로 고친 뒤 다시 해 주세요.');
    $pdo->prepare("INSERT IGNORE INTO lab_renewals (site_id, contract_id, updated_at, updated_by) VALUES (?, ?, NOW(), ?)")
        ->execute([$siteId, $contractId, (string)$me['email']]);
    $st = $pdo->prepare("SELECT * FROM lab_renewals WHERE site_id = ? AND contract_id = ?");
    $st->execute([$siteId, $contractId]);
    return $st->fetch();
}

function sitehub_renew_save(PDO $pdo, array $me, array $in): void {
    $rec = sitehub_renew_record($pdo, $me, (int)($in['site_id'] ?? 0), (int)($in['contract_id'] ?? 0));
    $set = []; $args = [];
    foreach (array_keys(SITEHUB_RENEW_STAGES) as $k) {
        if (!array_key_exists($k, $in)) continue;
        $v = trim((string)($in[$k] ?? ''));
        if ($v !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4)))) throw new Exception('날짜 형식이 올바르지 않습니다.');
        $set[] = "`{$k}_on` = ?"; $args[] = $v === '' ? null : $v;
    }
    if (array_key_exists('note', $in)) { $set[] = '`note` = ?'; $args[] = mb_substr(trim((string)$in['note']), 0, 5000); }
    if (!$set) return;
    $args[] = (string)$me['email']; $args[] = (int)$rec['id'];
    $pdo->prepare("UPDATE lab_renewals SET " . implode(', ', $set) . ", updated_at = NOW(), updated_by = ? WHERE id = ?")->execute($args);
}

function sitehub_renew_upload(PDO $pdo, array $me, array $in, array $file): void {
    $kind = (string)($in['kind'] ?? '');
    if (!in_array($kind, ['quote', 'contract'], true)) throw new Exception('파일 종류를 알 수 없습니다.');
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
        throw new Exception(in_array($file['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? '파일이 너무 큽니다 (서버 올리기 한도 초과).' : '파일을 받지 못했습니다.');
    }
    if ($file['size'] > SITEHUB_RENEW_MAX_MB * 1048576) throw new Exception('파일은 ' . SITEHUB_RENEW_MAX_MB . 'MB 까지 올릴 수 있습니다.');
    $name = trim(preg_replace('/[\x00-\x1f\/\\\\:*?"<>|]+/u', '_', basename((string)$file['name'])));
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($name === '' || !in_array($ext, SITEHUB_RENEW_EXT, true)) throw new Exception('올릴 수 있는 파일: ' . implode(' · ', SITEHUB_RENEW_EXT));
    $rec = sitehub_renew_record($pdo, $me, (int)($in['site_id'] ?? 0), (int)($in['contract_id'] ?? 0));
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], sitehub_renew_dir() . '/' . $stored)) throw new Exception('파일을 저장하지 못했습니다.');
    $pdo->prepare("INSERT INTO lab_renewal_files (renewal_id, kind, name, stored, size, uploaded_at, uploaded_by) VALUES (?, ?, ?, ?, ?, NOW(), ?)")
        ->execute([(int)$rec['id'], $kind, mb_substr($name, 0, 255), $stored, (int)$file['size'], (string)$me['email']]);
}

function sitehub_renew_file(PDO $pdo, int $id): array {
    sitehub_renew_init($pdo);
    $st = $pdo->prepare("SELECT * FROM lab_renewal_files WHERE id = ?");
    $st->execute([$id]);
    $f = $st->fetch();
    if (!$f) throw new Exception('파일을 찾을 수 없습니다.');
    return $f;
}

function sitehub_renew_file_delete(PDO $pdo, int $id): void {
    $f = sitehub_renew_file($pdo, $id);
    $pdo->prepare("DELETE FROM lab_renewal_files WHERE id = ?")->execute([$id]);
    @unlink(sitehub_renew_dir() . '/' . basename($f['stored']));
}

/** 내려받기 — 이름은 그대로, 어떤 형식이든 첨부로만 (브라우저에서 바로 열리지 않게) */
function sitehub_renew_send(string $path, string $name): void {
    if (!is_file($path)) { http_response_code(404); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok' => false, 'error' => '파일이 없습니다'], JSON_UNESCAPED_UNICODE); exit; }
    $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($path));
    header("Content-Disposition: attachment; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($name));
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}

/** SiteQuote 가 만든 견적서·계약서 파일 — 보드에 나온 그 견적의 것만 */
function sitehub_renew_quote_file(PDO $pdo, int $qid, string $kind): array {
    $targets = sitehub_renew_targets($pdo);
    foreach (sitehub_renew_quotes($pdo, $targets) as $q) {
        if ((int)$q['id'] !== $qid) continue;
        $dir = dirname(__DIR__) . '/var/sitequote/';
        if ($kind === 'quote' && $q['file_path'] !== '') return [$dir . 'quote/' . basename($q['file_path']), $q['file_name']];
        if ($kind === 'contract' && $q['contract_file'] !== '') return [$dir . 'contract/' . basename($q['contract_file']), $q['contract_name']];
    }
    throw new Exception('파일을 찾을 수 없습니다.');
}
