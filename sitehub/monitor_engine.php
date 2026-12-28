<?php
/**
 * BLUMO 점검 엔진 — 예전 D:\00_CIboard_package\004_blumo\blumo.php(폴더는 지웠다)를 SiteHub 안으로 옮긴 것.
 *
 *  - 감시 대상: monitor=1 이면서 보관 안 된 사이트의 감시 주소(lab_site_monitors, enabled=1).
 *  - 점검 한 번 = 외부에서 주소를 열어 증상을 가르고(DNS/TLS/상태코드/트래픽 차단/백지…),
 *    에이전트(blumo-agent.php)가 붙어 있으면 DB·디스크·세션·에러로그로 원인까지 한 줄로 만든다.
 *  - 기록: lab_monitor_checks(점검마다) · lab_monitor_state(주소별 현재 상태) · lab_monitor_incidents(확정된 장애).
 *  - 알림: 상태가 바뀔 때만 웹훅(Slack #blumo). confirm_failures 회 연속 실패해야 장애로 확정해 한 번 알리고,
 *    장애가 이어져도 다시 보내지 않는다. 복구되면 지속시간과 함께 알림. 무음(mute_until) 중이면 기록만.
 *    포털 알림(sitehub_notice_down)은 장애가 확정될 때 한 번만. repeat_alert_min 은 느림 경고(alert_on_warn) 재알림 간격 — SSL 만료 임박은 하루 한 번(전날부터 네 번).
 *  - 설정은 lab_sync_meta 의 blumo_* (웹훅 주소는 enc:v1 암호문). 화면은 monitor.php › 설정(지정 계정).
 *  - 자동 점검은 작업 스케줄러가 monitor_run.php 를 5분마다 부른다(tools/monitor-task.bat).
 *
 * 함수 이름 blumo_* — 판정 규칙(blumo_classify · blumo_cause)은 예전 BLUMO 와 같다. 바꾸면 장애 이력의 뜻이 달라진다.
 * 요청은 브라우저처럼 보낸다(BLUMO_UA + Accept 머리글). 403·406 이면 브라우저 UA 그대로 한 번 더 열어
 * 봇 차단(UA 규칙)인지 IP·서버 설정 차단인지 가르고, 원인 줄에 그 결과와 응답한 서버 IP 를 붙인다(blumo_probe_note).
 *
 * 주소 이동은 끝까지 따라가 마지막 화면으로 판정한다 — HTTP 3xx 는 curl 이(5번까지), 첫 화면이 글 없이 다른 주소로 넘기기만 하는
 * 화면(meta refresh · location.href)이면 그 주소를 한 번 더 연다(BLUMO_CLIENT_HOPS 번까지, 쿠키는 이어 간다). 정상 판정 문구는 마지막 화면에서 찾는다.
 * 사람 확인(봇 차단) 화면이 200 으로 오면 BOT_CHECK — 서버는 응답하고 있으니 장애로 치지 않되(BLUMO_UP_CLASSES) 내용은 검사하지 못한 상태다.
 * 백지·변조(CONTENT_MISMATCH · EMPTY_BODY) 경보와 섞이지 않게 따로 둔다. 확인 화면을 풀려고 하지는 않는다(브라우저 UA 로 한 번 다시 열어 볼 뿐).
 */

const BLUMO_DEFAULTS = [
    'timeout' => 15, 'health_timeout' => 20, 'slow_ms' => 5000, 'cert_warn_days' => 14,
    'confirm_failures' => 2, 'repeat_alert_min' => 60, 'alert_on_warn' => 0, 'webhook_format' => 'slack',
    'retention_days' => 180, 'disk_warn_pct' => 85,
];
const BLUMO_RANGES = [   // 설정 화면에서 받는 값의 범위
    'timeout' => [3, 60], 'health_timeout' => [3, 60], 'slow_ms' => [500, 60000], 'cert_warn_days' => [1, 90],
    'confirm_failures' => [1, 10], 'repeat_alert_min' => [5, 1440], 'retention_days' => [30, 730], 'disk_warn_pct' => [50, 99],
];
const BLUMO_UP_CLASSES = ['OK', 'SLOW', 'TLS_EXPIRING', 'BOT_CHECK'];   // '살아 있음' — 장애가 아니다
const BLUMO_WARN_CLASSES = ['SLOW', 'TLS_EXPIRING'];   // 경고 알림(alert_on_warn)을 보내는 것 — BOT_CHECK 는 계속 그 상태라 알리지 않고 화면에만 보인다
// 'Blumo/1.0' 만 보내면 Mozilla 로 시작하지 않는 UA·Accept 없는 요청을 막는 사이트(.htaccess 봇 차단)가 멀쩡해도 403 을 준다
const BLUMO_BROWSER_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
const BLUMO_UA = BLUMO_BROWSER_UA . ' Blumo/1.0 (+bluesoft.co.kr)';
const BLUMO_ACCEPT = ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'Accept-Language: ko-KR,ko;q=0.9,en-US;q=0.8,en;q=0.7'];
const BLUMO_RETRY_CODES = [403, 406];   // 봇 차단이 주로 쓰는 코드 — 이때만 브라우저 UA 로 재확인
const BLUMO_CERT_URGENT_DAYS = 1;      // SSL 만료까지 남은 날이 이 이하면 경고를 하루 네 번(6시간마다), 그 전에는 하루 한 번
const BLUMO_CLIENT_HOPS = 3;            // 화면 안의 이동(meta refresh · location.href)을 따라가는 횟수
/**
 * 사람 확인(봇 차단) 화면의 글. 200 으로 오고 본문에 이 글이 있으면 BOT_CHECK.
 *  - strong: 확인 화면에만 나오는 글 — 정상 판정 문구를 안 적은 주소에서도 본다.
 *  - weak:   정상 화면의 글쓰기·문의 폼(캡차)에도 나오는 글 — 정상 판정 문구를 못 찾았거나 본문이 너무 작을 때만 본다.
 * 정상 판정 문구가 본문에 있으면 어느 쪽 글이 있어도 정상 화면이다. 사이트를 더 보면 여기에 글을 더한다(대소문자 무시).
 */
const BLUMO_BOT_MARKERS = [
    'strong' => ['Please prove that you are human'],
    'weak'   => ['자동등록방지'],
];

/** config.php — 화면은 guard.php 의 sitehub_config(), CLI(monitor_run.php)는 세션 없이 직접 읽는다 */
function blumo_site_config(): array {
    static $c = null;
    if ($c === null) $c = function_exists('sitehub_config') ? sitehub_config() : (require __DIR__ . '/../config.php');
    return is_array($c) ? $c : [];
}

/* ── 설정 ─────────────────────────────────────────────────────────────────────── */

function blumo_meta_get(PDO $pdo, string $k, $def = null) {
    $st = $pdo->prepare("SELECT v FROM lab_sync_meta WHERE k = ?");
    $st->execute(['blumo_' . $k]);
    $v = $st->fetchColumn();
    return $v === false ? $def : $v;
}

function blumo_meta_set(PDO $pdo, string $k, $v): void {
    $pdo->prepare("INSERT INTO lab_sync_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute(['blumo_' . $k, (string)$v]);
}

/** 점검에 쓰는 설정 한 벌 — 화면에서 저장한 값 > 기본값 */
function blumo_cfg(PDO $pdo): array {
    $c = BLUMO_DEFAULTS;
    foreach ($pdo->query("SELECT k, v FROM lab_sync_meta WHERE k LIKE 'blumo\\_%'") as $r) {
        $k = substr($r['k'], 6);
        if (array_key_exists($k, BLUMO_DEFAULTS) && $r['v'] !== '') $c[$k] = is_int(BLUMO_DEFAULTS[$k]) ? (int)$r['v'] : $r['v'];
        if ($k === 'webhook_url') $c['webhook_url'] = sitehub_dec($r['v']);
        if ($k === 'paused') $c['paused'] = $r['v'] === '1';
    }
    $c['webhook_url'] = $c['webhook_url'] ?? '';
    $c['paused'] = $c['paused'] ?? false;
    $cfg = blumo_site_config();
    $c['ca_bundle'] = !empty($cfg['sitehub_blumo_ca']) ? $cfg['sitehub_blumo_ca'] : __DIR__ . '/monitor/cacert.pem';
    return $c;
}

/**
 * HTTPS 인증서 검증용 CA — 윈도우 PHP 는 CA 묶음이 없어 모든 https 가 SSL 오류(60)로 실패하는 게 기본이라
 * monitor/cacert.pem(Mozilla 묶음)을 쓴다. 인증서 검증을 끄면 TLS_FAIL(만료·도메인 불일치)을 못 잡는다.
 */
function blumo_ca($ch, array $cfg): void {
    if (!empty($cfg['ca_bundle']) && is_file($cfg['ca_bundle'])) curl_setopt($ch, CURLOPT_CAINFO, $cfg['ca_bundle']);
    elseif (DIRECTORY_SEPARATOR === '\\' && defined('CURLSSLOPT_NATIVE_CA')) curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
}

/* ── 대상 ─────────────────────────────────────────────────────────────────────── */

/** 감시 대상. $id 를 주면 그 주소 하나(멈춤·감시 끔이어도 — 사람이 누른 점검), 아니면 자동 점검할 것만 */
function blumo_targets(PDO $pdo, ?int $id = null): array {
    $sql = "SELECT m.*, s.name AS site_name, s.monitor AS site_monitor, s.archived AS site_archived
            FROM lab_site_monitors m JOIN lab_sites s ON s.id = m.site_id";
    if ($id !== null) {
        $st = $pdo->prepare($sql . " WHERE m.id = ?");
        $st->execute([$id]);
    } else {
        $st = $pdo->query($sql . " WHERE s.monitor = 1 AND s.archived = 0 AND m.enabled = 1 ORDER BY s.sort_no, s.name, s.id, m.sort_no, m.id");
    }
    $out = [];
    foreach ($st->fetchAll() as $m) $out[] = blumo_target_row($m);
    return $out;
}

function blumo_target_row(array $m): array {
    $m['id'] = (int)$m['id'];
    $m['site_id'] = (int)$m['site_id'];
    $m['name'] = trim($m['site_name'] . ($m['label'] !== '' ? ' (' . $m['label'] . ')' : ''));
    $m['url'] = sitehub_monitor_url($m['url']);
    $m['health_key'] = sitehub_dec((string)$m['health_key']);
    foreach (['slow_ms', 'timeout', 'min_size', 'disk_quota_mb'] as $c) $m[$c] = $m[$c] === null ? null : (int)$m[$c];
    return $m;
}

/* ── 점검 ─────────────────────────────────────────────────────────────────────── */

function blumo_probe(array $m, array $cfg): array {
    $r = blumo_fetch($m, $cfg, BLUMO_UA);
    $r['class'] = blumo_classify($m, $cfg, $r);
    if (!$r['errno'] && in_array($r['code'], BLUMO_RETRY_CODES, true)) {
        $b = blumo_fetch($m, $cfg, BLUMO_BROWSER_UA, true);
        if (!$b['errno'] && $b['code'] >= 200 && $b['code'] < 400) {
            $b['ua_retry'] = 'ok';
            $b['ts'] = $r['ts'];
            $r = $b;
        } else {
            $r['ua_retry'] = $b['errno'] ? 'err' : (string)$b['code'];
        }
        $r['class'] = blumo_classify($m, $cfg, $r);
    } elseif ($r['class'] === 'BOT_CHECK') {
        // 사람 확인 화면 — 'Blumo' 가 든 UA 만 막는 규칙인지 브라우저 UA 로 한 번 더 열어 본다. 그래도 확인 화면이면 그대로 BOT_CHECK
        $b = blumo_fetch($m, $cfg, BLUMO_BROWSER_UA, true);
        $bc = $b['errno'] ? '' : blumo_classify($m, $cfg, $b);
        if ($bc !== '' && $bc !== 'BOT_CHECK' && $b['code'] >= 200 && $b['code'] < 400) {
            $b['ua_retry'] = 'ok';
            $b['ts'] = $r['ts'];
            $b['class'] = $bc;
            $r = $b;
        } else {
            $r['ua_retry'] = 'bot';
        }
    }
    return $r;
}

/**
 * 주소를 연다. $browser 면 브라우저가 첫 화면을 열 때 붙이는 머리글까지 보낸다.
 * HTTP 리다이렉트는 curl 이 따라가고, 받은 화면이 '다른 주소로 넘기기만 하는 화면'이면(blumo_client_redirect) 같은 핸들로 그 주소를 이어 연다 —
 * 쿠키 엔진을 켜 두어 중간에 받은 쿠키가 다음 요청에 실린다(쿠키를 심고 되돌리는 사이트가 무한 이동이 되지 않게).
 * 응답시간(total_ms)은 이동을 다 합친 값이고 나머지 구간 시간·크기·IP 는 마지막 요청의 것이다.
 */
function blumo_fetch(array $m, array $cfg, string $ua, bool $browser = false): array {
    $timeout = $m['timeout'] ?? $cfg['timeout'];
    $body = '';
    $headers = BLUMO_ACCEPT;
    if ($browser) array_push($headers, 'Upgrade-Insecure-Requests: 1', 'Sec-Fetch-Dest: document', 'Sec-Fetch-Mode: navigate', 'Sec-Fetch-Site: none', 'Sec-Fetch-User: ?1');
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_COOKIEFILE => '',
        CURLOPT_CONNECTTIMEOUT => min(10, $timeout), CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CERTINFO => true, CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => $ua, CURLOPT_HTTPHEADER => $headers, CURLOPT_HEADER => false,
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body) {
            if (strlen($body) < 131072) $body .= $chunk;   // 앞 128KB만
            return strlen($chunk);
        },
    ]);
    blumo_ca($ch, $cfg);
    $url = $m['url'];
    $ts = time();
    $total = 0.0; $cert = null; $hops = [];
    $deadline = microtime(true) + $timeout;   // 이동을 다 합쳐도 주소 하나의 제한 시간을 넘기지 않는다
    while (true) {
        $body = '';
        curl_setopt($ch, CURLOPT_URL, $url);
        if ($hops) {
            curl_setopt($ch, CURLOPT_REFERER, end($hops));
            curl_setopt($ch, CURLOPT_TIMEOUT, max(1, (int)ceil($deadline - microtime(true))));
        }
        curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $i = curl_getinfo($ch);
        $total += isset($i['total_time']) ? (float)$i['total_time'] : 0.0;
        $cert = blumo_cert_days($i) ?? $cert;
        $here = (string)($i['url'] ?? $url);
        if ($errno || count($hops) >= BLUMO_CLIENT_HOPS || microtime(true) >= $deadline) break;
        $next = blumo_client_redirect($body, $here, (int)($i['http_code'] ?? 0));
        if ($next === null || $next === $here || in_array($next, $hops, true)) break;
        $hops[] = $here;
        $url = $next;
    }
    curl_close($ch);

    $g = fn($k) => isset($i[$k]) ? (float)$i[$k] : 0.0;
    $appc = $g('appconnect_time') > 0 ? $g('appconnect_time') : $g('connect_time');
    $r = [
        'ts' => $ts, 'errno' => $errno, 'err' => $err, 'url' => $m['url'],
        'code' => (int)($i['http_code'] ?? 0), 'final_url' => $i['url'] ?? $url,
        'dns_ms' => (int)round($g('namelookup_time') * 1000),
        'connect_ms' => (int)round(($g('connect_time') - $g('namelookup_time')) * 1000),
        'tls_ms' => (int)round(($appc - $g('connect_time')) * 1000),
        'ttfb_ms' => (int)round($g('starttransfer_time') * 1000),
        'total_ms' => (int)round($total * 1000),
        'size' => isset($i['size_download']) ? (int)$i['size_download'] : strlen($body),
        'cert_days' => $cert, 'body' => $body, 'health' => null,
        'ip' => (string)($i['primary_ip'] ?? ''),
        'hops' => count($hops),
    ];
    return $r;
}

/** 본문에 사람 확인(봇 차단) 화면의 글이 있으면 그 글, 없으면 null. $weak 면 약한 글(정상 화면의 폼에도 나오는 것)까지 본다 */
function blumo_bot_marker(string $body, bool $weak): ?string {
    foreach (array_merge(BLUMO_BOT_MARKERS['strong'], $weak ? BLUMO_BOT_MARKERS['weak'] : []) as $s) {
        if ($s !== '' && stripos($body, $s) !== false) return $s;
    }
    if (!preg_match('//u', $body)) {   // EUC-KR 화면 — 한글 글은 바꿔서 한 번 더
        $u = (string)@mb_convert_encoding($body, 'UTF-8', 'EUC-KR');
        if ($u !== '' && preg_match('//u', $u)) return blumo_bot_marker($u, $weak);
    }
    return null;
}

/** 화면에 보이는 글만 — script · style · 주석 · 태그를 걷어 낸다 */
function blumo_visible_text(string $body): string {
    $t = preg_replace('#<(script|style|noscript|head)\b.*?</\1>#is', ' ', $body) ?? $body;
    $t = preg_replace('#<!--.*?-->#s', ' ', $t) ?? $t;
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($t), ENT_QUOTES)) ?? '');
}

/**
 * 받은 화면이 '다른 주소로 넘기기만 하는 화면'이면 넘어갈 주소(절대 주소), 아니면 null.
 *  - meta refresh: 5초 안에 다른 주소로 넘기는 것만(몇 분마다 새로 고치는 화면은 아님).
 *  - 스크립트 이동(location.href = · location.replace()): 보이는 글이 거의 없는 화면(100자 미만)에서만 — 글이 있는 화면의 스크립트는 조건부 이동일 수 있다.
 * 사람 확인 화면은 따라가지 않는다(그 화면 그대로 BOT_CHECK 로 판정).
 */
function blumo_client_redirect(string $body, string $base, int $code): ?string {
    if ($code < 200 || $code >= 300 || $body === '' || strlen($body) > 65536) return null;
    if (blumo_bot_marker($body, true) !== null) return null;
    $to = null;
    if (preg_match('#<meta\b[^>]*http-equiv\s*=\s*["\']?refresh["\']?[^>]*>#i', $body, $tag)
        && preg_match('#content\s*=\s*(["\'])\s*(\d+(?:\.\d+)?)\s*[;,]\s*(?:url\s*=\s*)?[\'"]?([^"\'>]+?)[\'"]?\s*\1#i', $tag[0], $mm)
        && (float)$mm[2] <= 5) {
        $to = $mm[3];
    } elseif (mb_strlen(blumo_visible_text($body)) < 100) {
        $obj = '(?:(?:window|document|top|self|parent)\s*\.\s*)?location';
        if (preg_match('#' . $obj . '(?:\s*\.\s*href)?\s*=\s*(["\'])([^"\'\s]+)\1#i', $body, $mm)
            || preg_match('#' . $obj . '\s*\.\s*(?:replace|assign)\s*\(\s*(["\'])([^"\'\s]+)\1\s*\)#i', $body, $mm)) $to = $mm[2];
    }
    if ($to === null) return null;
    return blumo_abs_url($base, html_entity_decode(trim($to), ENT_QUOTES));
}

/** 상대 주소 → 절대 주소(http·https 만). 못 만들면 null */
function blumo_abs_url(string $base, string $rel): ?string {
    if ($rel === '' || $rel[0] === '#') return null;
    if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $rel)) return preg_match('#^https?://[^/\s]+#i', $rel) ? $rel : null;
    $b = parse_url($base);
    if (empty($b['scheme']) || empty($b['host'])) return null;
    $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
    if (strncmp($rel, '//', 2) === 0) return $b['scheme'] . ':' . $rel;
    $path = $b['path'] ?? '/';
    if ($rel[0] === '?') return $origin . $path . $rel;
    if ($rel[0] !== '/') $rel = substr($path, 0, (int)strrpos($path, '/') + 1) . $rel;
    // ./ 와 ../ 정리 (쿼리 앞까지만)
    $q = '';
    if (($p = strcspn($rel, '?#')) < strlen($rel)) { $q = substr($rel, $p); $rel = substr($rel, 0, $p); }
    $out = [];
    foreach (explode('/', $rel) as $seg) {
        if ($seg === '..') { if (count($out) > 1) array_pop($out); }
        elseif ($seg !== '.') $out[] = $seg;
    }
    if (strpos($q, '#') !== false) $q = substr($q, 0, (int)strpos($q, '#'));
    return $origin . implode('/', $out) . $q;
}

/** 원인 줄 뒤에 붙이는 확인 결과 — UA 재확인 결과와, 오류로 답한 서버의 IP(DNS 가 엉뚱한 서버를 가리키는지 볼 수 있게) */
function blumo_probe_note(array $r): string {
    $retry = $r['ua_retry'] ?? null;
    $n = [];
    if ($retry === 'bot') $n[] = '브라우저 UA 로도 같은 확인 화면';
    elseif ($retry !== null && $retry !== 'ok') $n[] = '브라우저 UA 로도 ' . ($retry === 'err' ? '실패' : $retry) . ' — UA 가 아닌 IP·서버 설정 차단';
    if ($r['code'] >= 400 && ($r['ip'] ?? '') !== '') $n[] = '응답 서버 ' . $r['ip'];
    // 내용으로 판정한 결과는 어느 화면을 보고 한 말인지 — 적어 둔 주소와 다른 곳에서 끝났으면 마지막 주소를 적는다
    if (in_array($r['class'] ?? '', ['CONTENT_MISMATCH', 'EMPTY_BODY', 'BOT_CHECK'], true) && ($r['final_url'] ?? '') !== '' && ($r['url'] ?? '') !== ''
        && sitehub_monitor_key($r['final_url']) !== sitehub_monitor_key($r['url'])) $n[] = '마지막 주소 ' . preg_replace('#^https?://#i', '', $r['final_url']);
    return ($retry === 'ok' ? ' (Blumo 점검 요청만 차단 — 브라우저 UA 로는 정상)' : '') . ($n ? ' | ' . implode(' · ', $n) : '');
}

function blumo_cert_days(array $i): ?int {
    if (empty($i['certinfo'])) return null;
    foreach ($i['certinfo'] as $c) {
        foreach (['Expire date', 'Expire Date', 'expire date'] as $k) {
            if (!empty($c[$k]) && ($t = strtotime($c[$k]))) return (int)floor(($t - time()) / 86400);
        }
    }
    return null;
}

function blumo_classify(array $m, array $cfg, array $r): string {
    // 1. 네트워크 계층
    if ($r['errno']) {
        switch ($r['errno']) {
            case 6:  return 'DNS_FAIL';
            case 7:  return 'CONNECT_FAIL';
            case 28: return 'TIMEOUT';
            case 35: case 51: case 58: case 59: case 60: case 83: return 'TLS_FAIL';
            case 52: return 'EMPTY_REPLY';
            case 56: return 'RECV_ERROR';
            default: return 'NET_ERR_' . $r['errno'];
        }
    }
    $body = $r['body'];
    $fin = $r['final_url'];
    // 2. 카페24 트래픽 초과 차단 (전용 안내 페이지로 리다이렉트된다)
    if (stripos($fin, 'hostinfo.cafe24.com') !== false || stripos($fin, 'overTraffic') !== false
        || (strpos($body, '트래픽') !== false && strpos($body, '초과') !== false)) return 'CAFE24_TRAFFIC';
    // 3. 호스팅 계정 정지 / 만료
    if (stripos($fin, 'expire') !== false || (strpos($body, '서비스') !== false && strpos($body, '만료') !== false)) return 'HOSTING_SUSPENDED';
    // 4. 애플리케이션 DB 오류 (CI3 / XE 특유 문구)
    foreach (['A Database Error Occurred', 'Unable to connect to your database', 'DB 연결에 실패', 'database connect fail',
              'Too many connections', 'Access denied for user', "Can't connect to MySQL"] as $s) {
        if (stripos($body, $s) !== false) return 'APP_DB_ERROR';
    }
    // 5. PHP 치명적 오류가 화면에 노출
    if (stripos($body, 'Fatal error') !== false || stripos($body, 'Parse error') !== false || stripos($body, 'Allowed memory size') !== false) return 'PHP_FATAL';
    // 6. HTTP 상태
    if ($r['code'] >= 500) return 'HTTP_' . $r['code'];
    if ($r['code'] === 403) return 'HTTP_403';
    if ($r['code'] === 404) return 'HTTP_404';
    if ($r['code'] === 0) return 'NO_RESPONSE';
    if ($r['code'] >= 400) return 'HTTP_' . $r['code'];
    // 7. 200 인데 내용이 비정상 (백지 / 변조 / 템플릿 깨짐) — 그중 사람 확인(봇 차단) 화면은 따로 가른다.
    //    정상 판정 문구가 본문에 있으면 캡차가 달린 폼이 있어도 정상 화면이고, 문구를 안 적은 주소는 확인 화면에만 나오는 글로만 본다
    $expect = (string)($m['expect'] ?? '');
    $small = $r['size'] < ($m['min_size'] ?? 500);
    $miss = $expect !== '' && strpos($body, $expect) === false;
    if ($small || $miss) {
        if (($expect === '' || $miss) && blumo_bot_marker($body, true) !== null) return 'BOT_CHECK';
        return $small ? 'EMPTY_BODY' : 'CONTENT_MISMATCH';
    }
    if ($expect === '' && blumo_bot_marker($body, false) !== null) return 'BOT_CHECK';
    // 8. 인증서 만료 임박
    if ($r['cert_days'] !== null && $r['cert_days'] <= $cfg['cert_warn_days']) return 'TLS_EXPIRING';
    // 9. 느림
    if ($r['total_ms'] > ($m['slow_ms'] ?? $cfg['slow_ms'])) return 'SLOW';
    return 'OK';
}

/** 에이전트 — 여기서 "증상"이 "원인"으로 바뀐다 */
/** PHP 에러를 "직전 점검 이후"만 세게 할 기준 — 에이전트가 응답하지 않은 점검은 그 사이 에러를 못 봤으니 건너뛴다 */
function blumo_last_agent_ts(PDO $pdo, int $monitorId): ?int {
    $st = $pdo->prepare("SELECT at, health FROM lab_monitor_checks WHERE monitor_id = ? ORDER BY at DESC LIMIT 30");
    $st->execute([$monitorId]);
    foreach ($st as $row) {
        $h = $row['health'] ? json_decode($row['health'], true) : null;
        if (is_array($h) && isset($h['checks'])) return strtotime($row['at']) ?: null;
    }
    return null;
}

function blumo_health(array $m, array $cfg, array $r, ?int $since = null): array {
    $url = $m['health'] . (strpos($m['health'], '?') === false ? '?' : '&') . 'key=' . rawurlencode($m['health_key'])
         . ($since ? '&since=' . $since : '');
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => $cfg['health_timeout'],
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_USERAGENT => BLUMO_UA, CURLOPT_HTTPHEADER => BLUMO_ACCEPT,
    ]);
    blumo_ca($ch, $cfg);
    $out = curl_exec($ch);
    $hc = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($out === false || $hc !== 200) { $r['health'] = ['status' => 'unreachable', 'http' => $hc]; return $r; }
    $j = json_decode($out, true);
    $r['health'] = is_array($j) ? $j : ['status' => 'unparsable'];
    return $r;
}

/** 증상 + 내부 지표 → 사람이 읽는 원인 한 줄 */
function blumo_cause(array $r): string {
    $h = $r['health'];
    $hint = '';
    if (is_array($h) && isset($h['checks'])) {
        $c = $h['checks'];
        if (($c['database']['status'] ?? '') === 'fail') $hint = 'DB: ' . ($c['database']['error'] ?? 'fail');
        elseif (($c['filesystem']['status'] ?? '') === 'fail') $hint = '디스크/쓰기권한: ' . ($c['filesystem']['error'] ?? 'fail');
        elseif (($c['session']['status'] ?? '') === 'fail') $hint = '세션 저장 실패';
        elseif (($c['errorlog']['recent'] ?? 0) > 0) $hint = 'PHP 에러 ' . $c['errorlog']['recent'] . '건 (' . substr((string)($c['errorlog']['last'] ?? ''), 0, 120) . ')';
        elseif (($c['database']['status'] ?? '') === 'warn') $hint = 'DB 경고: ' . ($c['database']['error'] ?? '') . (isset($c['database']['connections']) ? ' [' . $c['database']['connections'] . ']' : '');
    } elseif (is_array($h) && ($h['status'] ?? '') === 'unreachable') {
        $hc = (int)($h['http'] ?? 0);
        $hint = match (true) {
            $hc === 0   => '에이전트 연결 안 됨(시간 초과·차단)',
            $hc === 403 => '에이전트도 403 — 방화벽/WAF/IP 차단',
            $hc === 404 => '에이전트 404 — 파일이 없거나 키가 다름(에이전트를 다시 받아 올리기)',
            $hc >= 500  => "에이전트 {$hc} — 에이전트 PHP 오류(PHP 버전·권한)",
            default     => "에이전트 HTTP {$hc}",
        };
    }
    $map = [
        'OK' => '정상', 'SLOW' => '응답 지연',
        'DNS_FAIL' => 'DNS 조회 실패 — 도메인 만료 또는 네임서버 문제',
        'CONNECT_FAIL' => '서버 연결 거부 — 웹서버 중단 또는 IP 차단',
        'TIMEOUT' => '응답 시간 초과 — 서버 과부하 또는 무한대기',
        'TLS_FAIL' => 'SSL 인증서 오류 — 만료/도메인 불일치/체인 누락',
        'TLS_EXPIRING' => 'SSL 인증서 만료 임박',
        'EMPTY_REPLY' => '서버가 응답 없이 연결 종료', 'RECV_ERROR' => '수신 중 연결 끊김',
        'CAFE24_TRAFFIC' => '카페24 일일 전송량(트래픽) 초과 차단',
        'HOSTING_SUSPENDED' => '호스팅 서비스 만료/정지 추정',
        'APP_DB_ERROR' => 'DB 연결 실패 메시지가 화면에 노출됨',
        'PHP_FATAL' => 'PHP 치명적 오류 노출',
        'CONTENT_MISMATCH' => '200이지만 기대 문구 없음 — 백지/변조/템플릿 깨짐',
        'BOT_CHECK' => '사람 확인(봇 차단) 화면 — 서버는 응답 중, 정상 추정 · 내용 검사는 못 함',
        'EMPTY_BODY' => '응답 본문이 비정상적으로 작음', 'NO_RESPONSE' => '응답 없음',
        'HTTP_403' => '403 — 접근 차단(권한/방화벽/WAF)', 'HTTP_404' => '404 — 경로 또는 리라이트 설정 문제',
        'HTTP_500' => '500 — 애플리케이션 오류', 'HTTP_502' => '502 — 백엔드(PHP-FPM) 응답 불가',
        'HTTP_503' => '503 — 서버 과부하 또는 동시접속 한도', 'HTTP_504' => '504 — 백엔드 타임아웃',
    ];
    $base = $map[$r['class']] ?? $r['class'];
    if (!$hint) return $base;
    // 페이지는 정상인데 에이전트만 이상 → 선행 경보로 표시
    if (in_array($r['class'], BLUMO_UP_CLASSES, true)) return $base . ' (에이전트 경고: ' . $hint . ')';
    return $base . ' | ' . $hint;
}

/** 주소 하나 점검 → 기록 · 상태 · 알림. 사람이 누른 점검도 같은 길 */
function blumo_check(PDO $pdo, array $m, array $cfg): array {
    $r = blumo_probe($m, $cfg);
    if (($m['health'] ?? '') !== '' && ($m['health_key'] ?? '') !== '') $r = blumo_health($m, $cfg, $r, blumo_last_agent_ts($pdo, (int)$m['id']));
    $r['cause'] = blumo_cause($r) . blumo_probe_note($r);
    blumo_store($pdo, $m, $r);
    blumo_state($pdo, $cfg, $m, $r);
    blumo_usage($pdo, $cfg, $m, $r);
    return $r;
}

function blumo_store(PDO $pdo, array $m, array $r): void {
    $snippet = trim(preg_replace('/\s+/u', ' ', strip_tags(substr($r['body'], 0, 2000))) ?? '');
    if (!preg_match('//u', $snippet)) $snippet = @mb_convert_encoding($snippet, 'UTF-8', 'EUC-KR') ?: '';
    $pdo->prepare("INSERT INTO lab_monitor_checks (monitor_id, site_id, at, class, cause, code, dns_ms, connect_ms, tls_ms, ttfb_ms, total_ms, size, cert_days, health, snippet)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$m['id'], $m['site_id'], date('Y-m-d H:i:s', $r['ts']), $r['class'], mb_substr($r['cause'], 0, 500), $r['code'],
                   $r['dns_ms'], $r['connect_ms'], $r['tls_ms'], $r['ttfb_ms'], $r['total_ms'], $r['size'], $r['cert_days'],
                   $r['health'] ? json_encode($r['health'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                   in_array($r['class'], ['OK'], true) ? null : mb_substr($snippet, 0, 500)]);
}

/** 상태 전이 + 알림. 무음(mute_until) 중이면 기록·상태만 바꾸고 알림은 보내지 않는다 */
function blumo_state(PDO $pdo, array $cfg, array $m, array $r): void {
    $isDown = !in_array($r['class'], BLUMO_UP_CLASSES, true);
    $isWarn = in_array($r['class'], BLUMO_WARN_CLASSES, true);
    $now = time();
    $st = $pdo->prepare("SELECT * FROM lab_monitor_state WHERE monitor_id = ?");
    $st->execute([$m['id']]);
    $row = $st->fetch() ?: ['status' => 'up', 'since' => date('Y-m-d H:i:s', $now), 'fail_count' => 0, 'last_alert' => null];
    $muted = !empty($m['mute_until']) && strtotime($m['mute_until']) > $now;
    $send = function ($title, $body, $level) use ($cfg, $muted) { return $muted ? false : blumo_webhook($cfg, $title, $body, $level); };

    $fail = $isDown ? (int)$row['fail_count'] + 1 : 0;
    $status = $row['status'] ?: 'up';
    $alert = $row['last_alert'] ? strtotime($row['last_alert']) : 0;
    $since = $row['since'] ? strtotime($row['since']) : $now;
    // SSL 만료 임박은 만료일까지 계속 그 상태라 재알림 간격(repeat_alert_min)을 쓰면 매시간 울린다 — 하루 한 번, 남은 날이 1일 이하면 하루 네 번
    $repeat = $r['class'] === 'TLS_EXPIRING' ? ($r['cert_days'] !== null && $r['cert_days'] <= BLUMO_CERT_URGENT_DAYS ? 6 : 24) * 3600 : $cfg['repeat_alert_min'] * 60;

    if ($isDown && $fail >= $cfg['confirm_failures'] && $status !== 'down') {
        $status = 'down';
        $pdo->prepare("INSERT INTO lab_monitor_incidents (monitor_id, site_id, started, class, cause) VALUES (?,?,?,?,?)")
            ->execute([$m['id'], $m['site_id'], date('Y-m-d H:i:s', $now), $r['class'], mb_substr($r['cause'], 0, 500)]);
        $send('장애 발생 · ' . $m['name'], blumo_msg($m, $r, null), 'down');
        if (!$muted) sitehub_notice_down($m, $r);
        $alert = $now;
    } elseif (!$isDown && $status === 'down') {
        $dur = blumo_dur($now - $since);
        $pdo->prepare("UPDATE lab_monitor_incidents SET ended = ? WHERE monitor_id = ? AND ended IS NULL")->execute([date('Y-m-d H:i:s', $now), $m['id']]);
        $send('복구 · ' . $m['name'], blumo_msg($m, $r, $dur), 'up');
        $status = 'up';
        $alert = $now;
    } elseif ($isWarn && $status === 'up' && $now - $alert >= $repeat && $cfg['alert_on_warn']) {
        $send('경고 · ' . $m['name'], blumo_msg($m, $r, null), 'warn');
        $alert = $now;
    }
    if ($status !== ($row['status'] ?: 'up')) $since = $now;

    $pdo->prepare("INSERT INTO lab_monitor_state (monitor_id, site_id, status, since, fail_count, last_alert, class, cause, code, total_ms, cert_days, checked_at, updated_at)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW())
                   ON DUPLICATE KEY UPDATE site_id=VALUES(site_id), status=VALUES(status), since=VALUES(since), fail_count=VALUES(fail_count),
                     last_alert=VALUES(last_alert), class=VALUES(class), cause=VALUES(cause), code=VALUES(code), total_ms=VALUES(total_ms),
                     cert_days=VALUES(cert_days), checked_at=VALUES(checked_at), updated_at=NOW()")
        ->execute([$m['id'], $m['site_id'], $status, date('Y-m-d H:i:s', $since), $fail, $alert ? date('Y-m-d H:i:s', $alert) : null,
                   $r['class'], mb_substr($r['cause'], 0, 500), $r['code'], $r['total_ms'], $r['cert_days'], date('Y-m-d H:i:s', $r['ts'])]);
}

/* ── 폴더 용량 ─────────────────────────────────────────────────────────────────
   판정(class)·장애와는 따로 간다 — 용량이 차도 사이트는 살아 있으니 장애 이력에 넣지 않는다.
   에이전트 v1.1 의 checks.usage 를 하루 한 행으로 남기고, 한도(disk_quota_mb)의 경고 비율·100% 를
   처음 넘을 때만 웹훅. 단계가 내려가면(정리했으면) 해소 알림. 무음이면 단계만 바꾸고 보내지 않는다. */

/** 에이전트 응답의 용량 — 아직 한 번도 다 못 쟀거나 옛 에이전트면 null */
function blumo_usage_of(array $r): ?array {
    $c = is_array($r['health'] ?? null) ? ($r['health']['checks'] ?? null) : null;
    $u = is_array($c) ? ($c['usage'] ?? null) : null;
    if (!is_array($u) || !isset($u['site_mb'])) return null;
    $fs = is_array($c['filesystem'] ?? null) ? $c['filesystem'] : [];
    $at = isset($u['measured_at']) ? strtotime((string)$u['measured_at']) : false;
    return ['site_mb' => (float)$u['site_mb'], 'upload_mb' => (float)($u['upload_mb'] ?? 0), 'files' => (int)($u['files'] ?? 0),
            'free_mb' => isset($fs['free_mb']) ? (int)$fs['free_mb'] : null, 'used_pct' => isset($fs['used_pct']) ? (float)$fs['used_pct'] : null,
            'measured_at' => $at ? date('Y-m-d H:i:s', $at) : null];
}

/** 한도 대비 단계 — '' · warn · over */
function blumo_disk_level(?int $quota, float $siteMb, int $warnPct): string {
    if (!$quota || $quota <= 0) return '';
    $pct = $siteMb / $quota * 100;
    if ($pct >= 100) return 'over';
    return $pct >= $warnPct ? 'warn' : '';
}

function blumo_mb(float $mb): string {
    return $mb >= 1024 ? rtrim(rtrim(number_format($mb / 1024, 1), '0'), '.') . 'GB' : number_format($mb, $mb < 10 ? 1 : 0) . 'MB';
}

function blumo_usage(PDO $pdo, array $cfg, array $m, array $r): void {
    $u = blumo_usage_of($r);
    if (!$u) return;
    $pdo->prepare("INSERT INTO lab_monitor_usage (monitor_id, day, site_id, site_mb, upload_mb, files, free_mb, used_pct, measured_at, updated_at)
                   VALUES (?,?,?,?,?,?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE site_id=VALUES(site_id), site_mb=VALUES(site_mb), upload_mb=VALUES(upload_mb), files=VALUES(files),
                     free_mb=VALUES(free_mb), used_pct=VALUES(used_pct), measured_at=VALUES(measured_at), updated_at=VALUES(updated_at)")
        ->execute([$m['id'], date('Y-m-d', $r['ts']), $m['site_id'], $u['site_mb'], $u['upload_mb'], $u['files'], $u['free_mb'], $u['used_pct'],
                   $u['measured_at'], date('Y-m-d H:i:s', $r['ts'])]);

    $quota = $m['disk_quota_mb'] ?? null;
    $level = blumo_disk_level($quota, $u['site_mb'], (int)$cfg['disk_warn_pct']);
    $st = $pdo->prepare("SELECT disk_level FROM lab_monitor_state WHERE monitor_id = ?");
    $st->execute([$m['id']]);
    $old = (string)$st->fetchColumn();
    if ($level === $old) return;
    $pdo->prepare("UPDATE lab_monitor_state SET disk_level = ? WHERE monitor_id = ?")->execute([$level, $m['id']]);
    if (!$quota) return;   // 한도를 지운 것 — 해소 알림을 보내면 오해한다

    $muted = !empty($m['mute_until']) && strtotime($m['mute_until']) > time();
    if ($muted) return;
    $rank = ['' => 0, 'warn' => 1, 'over' => 2];
    $pct = round($u['site_mb'] / $quota * 100, 1);
    $body = blumo_usage_msg($m, $u, $quota, $pct);
    if ($rank[$level] > $rank[$old]) {
        blumo_webhook($cfg, ($level === 'over' ? '용량 한도 초과 · ' : '용량 경고 · ') . $m['name'], $body, $level === 'over' ? 'down' : 'warn');
    } else {
        blumo_webhook($cfg, ($level === '' ? '용량 경고 해소 · ' : '용량 한도 아래로 · ') . $m['name'], $body, $level === '' ? 'up' : 'warn');
    }
}

function blumo_usage_msg(array $m, array $u, int $quota, float $pct): string {
    $l = [$m['name'] . ' — 사이트 폴더 ' . blumo_mb($u['site_mb']) . ' / 한도 ' . blumo_mb((float)$quota) . ' (' . $pct . '%)', 'URL: ' . $m['url']];
    if ($u['upload_mb'] > 0) $l[] = '업로드 폴더 ' . blumo_mb($u['upload_mb']) . ' · 파일 ' . number_format($u['files']) . '개';
    if ($u['free_mb'] !== null) $l[] = '서버 디스크 여유 ' . blumo_mb((float)$u['free_mb']) . ($u['used_pct'] !== null ? ' (사용 ' . $u['used_pct'] . '%)' : '');
    if ($u['measured_at']) $l[] = '측정 시각: ' . $u['measured_at'];
    return implode("\n", $l);
}

function blumo_msg(array $m, array $r, ?string $dur): string {
    $l = [$m['name'] . ' — ' . $r['cause'], 'URL: ' . $m['url'],
          'HTTP ' . $r['code'] . ' / 응답 ' . $r['total_ms'] . 'ms (DNS ' . $r['dns_ms'] . ' · 연결 ' . $r['connect_ms'] . ' · TLS ' . $r['tls_ms'] . ' · TTFB ' . $r['ttfb_ms'] . ')'];
    if ($r['cert_days'] !== null) $l[] = 'SSL 만료까지 ' . $r['cert_days'] . '일';
    if ($r['final_url'] && $r['final_url'] !== $m['url']) $l[] = '최종 URL: ' . $r['final_url'];
    if (is_array($r['health']) && isset($r['health']['status'])) {
        $l[] = 'health: ' . $r['health']['status']
             . (empty($r['health']['fails']) ? '' : ' / fail=' . implode(',', (array)$r['health']['fails']))
             . (empty($r['health']['warns']) ? '' : ' / warn=' . implode(',', (array)$r['health']['warns']));
    }
    if ($dur) $l[] = '장애 지속시간: ' . $dur;
    $l[] = '확인 시각: ' . date('Y-m-d H:i:s', $r['ts']);
    return implode("\n", $l);
}

function blumo_dur(int $sec): string {
    $sec = max(0, $sec);
    if ($sec < 60) return $sec . '초';
    if ($sec < 3600) return floor($sec / 60) . '분';
    if ($sec < 86400) return floor($sec / 3600) . '시간 ' . floor(($sec % 3600) / 60) . '분';
    return floor($sec / 86400) . '일 ' . floor(($sec % 86400) / 3600) . '시간';
}

/** 웹훅 — slack(Incoming Webhook) · jandi(커넥트) · raw(JSON). 성공이면 true, 실패면 오류 문장(로그·화면용) */
function blumo_webhook(array $cfg, string $title, string $body, string $level) {
    if (($cfg['webhook_url'] ?? '') === '') return '웹훅 주소가 없습니다';
    $icon = $level === 'down' ? '[장애]' : ($level === 'up' ? '[복구]' : '[경고]');
    $color = $level === 'down' ? '#D14836' : ($level === 'up' ? '#2EB886' : '#FAC11B');
    $headers = ['Content-Type: application/json'];
    $fmt = $cfg['webhook_format'] ?? 'slack';
    if ($fmt === 'jandi') {
        $payload = ['body' => $icon . ' ' . $title . "\n" . $body, 'connectColor' => $color, 'connectInfo' => [['title' => $title, 'description' => $body]]];
        $headers[] = 'Accept: application/vnd.tosslab.jandi-v2+json';
    } elseif ($fmt === 'slack') {
        $payload = ['text' => $icon . ' *' . $title . '*', 'attachments' => [['color' => $color, 'text' => $body]]];
    } else {
        $payload = ['level' => $level, 'title' => $title, 'body' => $body, 'ts' => time()];
    }
    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_URL => $cfg['webhook_url'], CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
                            CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    blumo_ca($ch, $cfg);
    $out = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($code < 200 || $code >= 300) {
        $msg = "웹훅 실패 HTTP $code" . ($err ? " ($err)" : '') . ' ' . mb_substr((string)$out, 0, 200);
        error_log('[BLUMO] ' . $msg);
        return $msg;
    }
    return true;
}

/** 실제 알림과 같은 모양으로 장애 → 복구 2건. 성공이면 true, 실패면 오류 문장 */
function blumo_test_webhook(PDO $pdo) {
    $cfg = blumo_cfg($pdo);
    $now = date('Y-m-d H:i:s');
    $down = "BLUMO 연결테스트 — 503 — 서버 과부하 또는 동시접속 한도 | DB: Too many connections — 동시접속 한도 초과 (1040)\n"
          . "URL: https://example.co.kr/\nHTTP 503 / 응답 8120ms (DNS 12 · 연결 31 · TLS 55 · TTFB 8100)\nhealth: fail / fail=database\n"
          . "확인 시각: $now\n※ SiteHub › BLUMO 감시 설정에서 보낸 연결 확인용 테스트 메시지입니다";
    $up = "BLUMO 연결테스트 — 정상\nURL: https://example.co.kr/\nHTTP 200 / 응답 412ms (DNS 11 · 연결 28 · TLS 51 · TTFB 390)\nhealth: ok\n장애 지속시간: 0분\n확인 시각: $now";
    $a = blumo_webhook($cfg, '장애 발생 · BLUMO 연결테스트', $down, 'down');
    if ($a !== true) return $a;
    sleep(1);
    return blumo_webhook($cfg, '복구 · BLUMO 연결테스트', $up, 'up');
}

/* ── 전체 점검 (작업 스케줄러 · 화면의 '전체 지금 점검') ─────────────────────────────────── */

function blumo_lock_path(): string {
    return dirname(__DIR__) . '/var/sitehub/blumo.lock';
}

/** 진행 중인 전체 점검 — {started, done, total, current, by} 또는 null. 2분 넘게 갱신이 없으면 죽은 실행으로 본다 */
function blumo_lock_info(): ?array {
    $f = blumo_lock_path();
    if (!is_file($f)) return null;
    if (filemtime($f) < time() - 120) { @unlink($f); return null; }
    $j = json_decode((string)@file_get_contents($f), true);
    if (is_array($j) && !empty($j['pending']) && filemtime($f) < time() - 20) { @unlink($f); return null; }   // 화면이 만든 잠금을 CLI 가 안 이어받음
    return is_array($j) ? $j : ['done' => 0, 'total' => 0];
}

/** 전체 점검. $by = schedule|manual. 일시정지면 schedule 은 건너뛴다 */
function blumo_run(PDO $pdo, string $by = 'schedule', ?callable $echo = null): array {
    $cfg = blumo_cfg($pdo);
    $say = $echo ?: function ($s) {};
    if ($by === 'schedule' && $cfg['paused']) {
        blumo_meta_set($pdo, 'last_skip', date('Y-m-d H:i:s'));
        $say("[BLUMO] 전체 일시정지 상태 — 점검을 건너뜁니다.");
        return ['skipped' => 'paused'];
    }
    $lock = blumo_lock_path();
    if (!is_dir(dirname($lock))) { @mkdir(dirname($lock), 0775, true); @file_put_contents(dirname($lock) . '/.htaccess', "Require all denied\n"); }
    $cur = blumo_lock_info();
    if ($cur && empty($cur['pending'])) { $say("[BLUMO] 다른 점검이 진행 중입니다. 건너뜁니다."); return ['skipped' => 'running']; }
    $targets = blumo_targets($pdo);
    $started = time();
    $write = fn($n, $name) => @file_put_contents($lock, json_encode(['started' => $started, 'done' => $n, 'total' => count($targets), 'by' => $by, 'current' => $name], JSON_UNESCAPED_UNICODE));
    $write(0, '');
    register_shutdown_function(function () use ($lock) { @unlink($lock); });
    @set_time_limit(0);
    $down = 0; $n = 0;
    foreach ($targets as $m) {
        $write($n, $m['name']);
        $r = blumo_check($pdo, $m, $cfg);
        if (!in_array($r['class'], BLUMO_UP_CLASSES, true)) $down++;
        $say(sprintf("[%s] %-24s %-18s http=%s %sms %s", date('H:i:s'), $m['name'], $r['class'], $r['code'], $r['total_ms'], $r['cause']));
        $n++;
    }
    @unlink($lock);
    blumo_meta_set($pdo, 'last_run', date('Y-m-d H:i:s'));
    blumo_meta_set($pdo, 'last_run_by', $by);
    if ($by === 'schedule') blumo_meta_set($pdo, 'last_auto_run', date('Y-m-d H:i:s'));   // 작업 스케줄러가 살아 있는지
    blumo_prune($pdo, $cfg);
    return ['checked' => $n, 'down' => $down, 'took' => time() - $started];
}

/** 오래된 점검 기록 정리 — 하루 한 번. 장애 이력(incidents)은 지우지 않는다 */
function blumo_prune(PDO $pdo, array $cfg): void {
    if (blumo_meta_get($pdo, 'pruned_on') === date('Y-m-d')) return;
    blumo_meta_set($pdo, 'pruned_on', date('Y-m-d'));
    $pdo->prepare("DELETE FROM lab_monitor_checks WHERE at < ?")->execute([date('Y-m-d H:i:s', time() - $cfg['retention_days'] * 86400)]);
    $pdo->prepare("DELETE FROM lab_monitor_usage WHERE day < ?")->execute([date('Y-m-d', time() - 730 * 86400)]);
}

/** 화면의 '전체 지금 점검' — 웹 요청이 길어지지 않게 CLI 를 뒤로 띄운다. 띄웠으면 true, 아니면 오류 문장 */
function blumo_spawn_run() {
    $php = blumo_php_cli();
    if ($php === '') return '점검용 PHP(php.exe)를 찾지 못했습니다. config.php 에 \'sitehub_php_cli\' => \'C:\\\\wamp64\\\\bin\\\\php\\\\php8.x\\\\php.exe\' 처럼 적어 주세요.';
    $lock = blumo_lock_path();
    if (!is_dir(dirname($lock))) @mkdir(dirname($lock), 0775, true);
    // 화면이 바로 진행 표시를 띄울 수 있게 잠금을 먼저 만들고 CLI 가 이어받는다
    @file_put_contents($lock, json_encode(['pending' => 1, 'started' => time(), 'done' => 0, 'total' => 0, 'by' => 'manual']));
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . DIRECTORY_SEPARATOR . 'monitor_run.php') . ' --manual';
    if (DIRECTORY_SEPARATOR === '\\') pclose(popen('start "" /B ' . $cmd . ' > NUL 2>&1', 'r'));
    else exec($cmd . ' > /dev/null 2>&1 &');
    return true;
}

/**
 * 점검을 돌릴 PHP CLI 실행 파일. Apache 로 띄우면 PHP_BINARY 가 httpd.exe·php-cgi.exe 이거나 비어 있어서 따로 찾는다.
 * config.php 'sitehub_php_cli' > PHP_BINARY(cli) > 같은 폴더의 php.exe > php.ini 옆 > PHP_BINDIR > PATH.
 */
function blumo_php_cli(): string {
    $cfg = blumo_site_config();
    if (!empty($cfg['sitehub_php_cli'])) return (string)$cfg['sitehub_php_cli'];
    $win = DIRECTORY_SEPARATOR === '\\';
    $exe = $win ? 'php.exe' : 'php';
    if (PHP_SAPI === 'cli' && PHP_BINARY) return PHP_BINARY;
    $c = [];
    if (PHP_BINARY) $c[] = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . $exe;
    if ($ini = php_ini_loaded_file()) $c[] = dirname($ini) . DIRECTORY_SEPARATOR . $exe;
    $c[] = PHP_BINDIR . DIRECTORY_SEPARATOR . $exe;
    foreach ($c as $p) if (is_file($p)) return $p;
    $w = trim((string)@shell_exec($win ? 'where php 2>NUL' : 'command -v php 2>/dev/null'));
    if ($w !== '') { $l = preg_split('/\r?\n/', $w); if (is_file(trim($l[0]))) return trim($l[0]); }
    return '';
}

/* ── 주소 열어 확인 (감시 주소 폼) ─────────────────────────────────────────────────────── */

/** https → http 순으로 열어 살아 있는 쪽과 <title>, 정상 판정 문구 후보를 준다 */
function blumo_probe_url(PDO $pdo, string $url): array {
    $cfg = blumo_cfg($pdo);
    $raw = trim($url);
    if (!preg_match('#^(https?://)?[a-z0-9.\-]+(:\d+)?(/.*)?$#i', $raw)) throw new Exception('주소 형식이 올바르지 않습니다.');
    $hostPath = preg_replace('#^https?://#i', '', $raw);
    $schemes = preg_match('#^http://#i', $raw) ? ['http'] : (preg_match('#^https://#i', $raw) ? ['https'] : ['https', 'http']);
    $best = null;
    foreach ($schemes as $sc) {
        $u = sitehub_monitor_url($sc . '://' . $hostPath);
        $r = blumo_probe(['url' => $u, 'timeout' => 12, 'expect' => '', 'min_size' => 0, 'slow_ms' => null], $cfg);
        $alive = $r['code'] >= 200 && $r['code'] < 400;
        if ($alive || !$best) $best = [$u, $r];
        if ($alive) break;
    }
    [$u, $r] = $best;
    if ($r['code'] === 0) throw new Exception('열지 못했습니다: ' . ($r['err'] ?: $r['class']));
    $body = $r['body'];
    if (!preg_match('//u', $body)) {
        $cs = preg_match('/charset=["\']?([a-z0-9\-_]+)/i', $body, $mm) ? $mm[1] : 'EUC-KR';
        $body = @mb_convert_encoding($body, 'UTF-8', $cs) ?: $body;
    }
    $title = preg_match('#<title[^>]*>(.*?)</title>#is', $body, $mm) ? trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($mm[1]), ENT_QUOTES, 'UTF-8'))) : '';
    // '사이트명 | 페이지명' 처럼 길면 앞머리만 — 페이지마다 바뀌는 뒷부분 때문에 오판하지 않게
    $expect = trim(preg_split('/\s+[|\-–—:·]\s+|\s*\|\s*/u', $title)[0] ?? '');
    // 사람 확인(봇 차단) 화면이 열렸으면 그 화면의 제목을 정상 판정 문구로 권하지 않는다 — 그 문구로 두면 확인 화면만 떠도 늘 '정상'이 된다.
    // strong=확인 화면이 확실 · weak=캡차가 달린 정상 화면일 수도 있어 문구는 주되 화면에서 확인하라고 알린다
    $bot = blumo_bot_marker($body, false) !== null ? 'strong' : (blumo_bot_marker($body, true) !== null ? 'weak' : '');
    if ($bot === 'strong') $expect = '';
    return ['url' => $u, 'final_url' => $r['final_url'], 'code' => $r['code'], 'class' => $r['class'], 'ms' => $r['total_ms'],
            'size' => $r['size'], 'cert_days' => $r['cert_days'], 'title' => mb_substr($title, 0, 200), 'expect' => mb_substr($expect, 0, 200), 'bot' => $bot];
}

/* ── 환경 진단 (설정 화면) ─────────────────────────────────────────────────────────── */

function blumo_doctor(PDO $pdo): array {
    $cfg = blumo_cfg($pdo);
    $o = [];
    $o[] = 'PHP ' . PHP_VERSION . ' (' . PHP_OS . ', ' . PHP_SAPI . ') · curl ' . (function_exists('curl_version') ? curl_version()['version'] . ' / ' . curl_version()['ssl_version'] : '없음')
         . ' · openssl ' . (extension_loaded('openssl') ? 'OK' : '없음') . ' · mbstring ' . (extension_loaded('mbstring') ? 'OK' : '없음');
    $o[] = 'CA 묶음 ' . $cfg['ca_bundle'] . (is_file($cfg['ca_bundle']) ? '' : '  ← 파일 없음! https 점검이 전부 TLS_FAIL 이 됩니다');
    $php = blumo_php_cli();
    $o[] = '점검용 PHP ' . ($php !== '' ? $php : '못 찾음 — config.php 에 sitehub_php_cli 경로 지정 필요 (전체 지금 점검이 안 됨)');
    $ch = curl_init('https://api.ipify.org');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
    blumo_ca($ch, $cfg);
    $ip = trim((string)curl_exec($ch));
    curl_close($ch);
    $o[] = '나가는 IP ' . (filter_var($ip, FILTER_VALIDATE_IP) ? $ip . ' — 사이트가 403 이면 호스팅의 해외 IP 차단·방화벽 허용 목록에 이 IP 를 넣는다' : '확인 실패');
    $targets = [];
    if ($cfg['webhook_url'] !== '') { $u = parse_url($cfg['webhook_url']); $targets['웹훅 호스트'] = 'https://' . ($u['host'] ?? '') . '/'; }
    $targets['일반 HTTPS 사이트'] = 'https://www.google.com/';
    $first = blumo_targets($pdo)[0] ?? null;
    if ($first) $targets['감시 1번 (' . $first['name'] . ')'] = $first['url'];
    foreach ($targets as $label => $url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 12, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
        blumo_ca($ch, $cfg);
        curl_exec($ch);
        $no = curl_errno($ch); $er = curl_error($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $line = $label . ' ' . $url . ' — ' . ($no ? "실패 ($no) $er" : "연결 OK (HTTP $code)");
        if ($no === 60 || $no === 77) $line .= ' → CA 인증서 문제 (monitor/cacert.pem 확인)';
        if ($no === 6) $line .= ' → DNS 실패';
        if ($no === 7 || $no === 28) $line .= ' → 연결 차단 (방화벽/프록시)';
        $o[] = $line;
    }
    $auto = blumo_meta_get($pdo, 'last_auto_run');
    $o[] = '마지막 자동 점검 ' . ($auto ?: '없음 — 작업 스케줄러 등록 필요 (sitehub/tools/monitor-task.bat)');
    return $o;
}
