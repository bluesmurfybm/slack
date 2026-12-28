<?php
/**
 * 새 비밀번호 규칙 — 손으로 돌리던 도구(admin_rename/rename.py make_password)와 같다.
 *   "Csms" + 대학 이름 부분 3자 + 무작위 12자  (모두 19자)
 *   무작위 부분: 대문자·소문자·숫자 각 1자 이상, 특수문자(!@#%^*) 2자 이상, 헷갈리는 글자(I l O 0 1) 제외
 */

const PWC_PW_SPECIALS = '!@#%^*';
const PWC_PW_RANDOM_LEN = 12;
const PWC_PW_NAME_LEN = 3;
const PWC_PW_MIN_SPECIALS = 2;

/**
 * 주소에서 호스트만. www. 는 뗀다.
 * @param string|null $url
 * @return string
 */
function pwc_host($url) {
    $u = trim((string)$url);
    if ($u === '') return '';
    $u = preg_split('/\s+/', $u)[0];
    if (!str_contains($u, '://')) $u = 'http://' . $u;
    $h = strtolower((string)parse_url($u, PHP_URL_HOST));

    return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
}

/**
 * 저장소 주소(school_access.repo)에서 프로젝트 이름.
 *   svn://host/gcucyber_cm3/trunk → gcucyber_cm3,  https://git/…/knu_lxp.git → knu_lxp
 * @param string|null $repo
 * @return string
 */
function pwc_project_of($repo) {
    $repo = strip_tags((string)$repo);
    if (preg_match('~svn://[^\s/]+(?::\d+)?/([^/\s]+)~', $repo, $m)) return $m[1];
    if (!preg_match('~(?:ssh|https?)://[^\s]+~', $repo, $m)) return '';
    $seg = array_values(array_filter(array_slice(explode('/', explode('://', $m[0], 2)[1]), 1), 'strlen'));
    if (!$seg) return '';
    $name = end($seg);

    return str_ends_with($name, '.git') ? substr($name, 0, -4) : $name;
}

/**
 * 비밀번호에 넣을 대학 이름 부분 — 저장소 프로젝트명의 맨 앞 영문 3자. 저장소가 없으면 사이트 주소에서.
 * @param string|null $repo
 * @param string|null $url
 * @return string
 */
function pwc_name_part($repo, $url) {
    foreach ([pwc_project_of($repo), pwc_host($url)] as $src) {
        if (preg_match('/^[A-Za-z]+/', $src, $m)) return substr(strtolower($m[0]), 0, PWC_PW_NAME_LEN);
    }
    return 'lms';
}

/**
 * @param string $namePart
 * @return string
 */
function pwc_make_password($namePart) {
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnopqrstuvwxyz';
    $digit = '23456789';
    $pool = $upper . $lower . $digit . PWC_PW_SPECIALS;
    $pick = fn($set) => $set[random_int(0, strlen($set) - 1)];

    $chars = [$pick($upper), $pick($lower), $pick($digit)];
    for ($i = 0; $i < PWC_PW_MIN_SPECIALS; $i++) $chars[] = $pick(PWC_PW_SPECIALS);
    while (count($chars) < PWC_PW_RANDOM_LEN) $chars[] = $pick($pool);
    // 섞기 — shuffle() 은 암호용 난수가 아니다
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }

    return 'Csms' . $namePart . implode('', $chars);
}
