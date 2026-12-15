<?php
/**
 * 화면 여섯 개(티켓 · 처리 지침 · 처리 기록 · 처리 결과 · 지표 · 설정)가 같이 쓰는 머리: 스타일 링크와 모듈 메뉴 줄.
 * 메뉴 줄은 공통 상단바(slack/header.php) 바로 아래에 놓는다. 어느 화면에서나 같은 자리에 같은 메뉴가 있다.
 */

/** 메뉴: 키 => [파일, 이름, 설명, 선 그림(24×24 안에 그린 svg 내용)] */
const SLACKAI_NAV = [
    'tickets'   => ['index.php',     '티켓',      '티켓 목록과 한 건씩 처리',
                    '<path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>'],
    'playbooks' => ['playbooks.php', '처리 지침', '자주 오는 문의의 정해진 안내·조치·수정 지침',
                    '<path d="M2 4h6a4 4 0 0 1 4 4v13a3 3 0 0 0-3-3H2z"/><path d="M22 4h-6a4 4 0 0 0-4 4v13a3 3 0 0 1 3-3h7z"/>'],
    'coach'     => ['coach.php',     '처리 기록', 'ai-coach 로 처리한 기록과 자동화 후보',
                    '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V3h6v1M9 13l2 2 4-4"/>'],
    'results'   => ['results.php',   '처리 결과', '처리 지침이 한 일과 테스트 결과',
                    '<path d="M4 6h10M4 12h10M4 18h6"/><path d="m15 17 2 2 4-5"/>'],
    'stats'     => ['stats.php',     '지표',      '분석 건수·비용·답변 채택률',
                    '<path d="M3 20h18M7 20v-7M12 20V5M17 20v-10"/>'],
    'settings'  => ['settings.php',  '설정',      '모델 · 비용 상한',
                    '<path d="M4 7h9M17 7h3M4 17h3M11 17h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/>'],
];

/**
 * <head> 에 넣을 글꼴·스타일 링크. 공통 변수와 메뉴 줄(static/base.css)은 늘 싣고, 화면별 스타일을 뒤에 붙인다.
 * 파일이 바뀌면 브라우저가 새로 받게 수정 시각을 붙인다.
 * @param string ...$css slackai/ 기준 경로 (예: 'static/app.css')
 */
function slackai_head_css(string ...$css): string {
    $out = '<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/static/pretendard.css">' . "\n"
         . '<link rel="stylesheet" href="../slack/styles/header.css">' . "\n";
    foreach (array_merge(['static/base.css'], $css) as $f) {
        $out .= '<link rel="stylesheet" href="' . htmlspecialchars($f, ENT_QUOTES, 'UTF-8') . '?v=' . (int)@filemtime(__DIR__ . '/../' . $f) . '">' . "\n";
    }
    return $out;
}

/** 모듈 메뉴 줄. $current 는 SLACKAI_NAV 의 키 */
function slackai_nav(string $current): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $links = '';
    foreach (SLACKAI_NAV as $key => [$file, $label, $tip, $icon]) {
        $on = $key === $current;
        $links .= '<a href="' . $h($file) . '" title="' . $h($tip) . '"' . ($on ? ' class="on" aria-current="page"' : '') . '>'
                . '<svg class="sa-ic" viewBox="0 0 24 24" aria-hidden="true">' . $icon . '</svg>' . $h($label) . '</a>';
    }
    // 메뉴 줄 바로 뒤에서 한 번 도는 짧은 스크립트:
    //  ① 공통 상단바 높이를 --sa-top 에, 메뉴 줄 높이를 --sa-bar 에 적어 둔다. 상단바는 화면 위에 붙어 있어(sticky), 그 아래에 자리를 잡는 것들이 이 값을 쓴다
    //  ② 좁은 화면에서 메뉴가 옆으로 밀릴 때 지금 화면의 단추가 보이게 맞춘다
    $js = '(function(){var d=document,r=d.documentElement,t=d.querySelector(".topbar"),n=d.querySelector(".sa-appbar"),'
        . 'm=function(){if(t)r.style.setProperty("--sa-top",t.offsetHeight+"px");r.style.setProperty("--sa-bar",n.offsetHeight+"px")};m();addEventListener("resize",m);'
        . 'var b=n.querySelector(".sa-appnav"),a=b&&b.querySelector("a.on");'
        . 'if(a)b.scrollLeft+=a.getBoundingClientRect().left-b.getBoundingClientRect().left-(b.clientWidth-a.offsetWidth)/2;})();';
    return '<nav class="sa-appbar" aria-label="AI-WorkHub 메뉴">'
         . '<a class="sa-brand" href="index.php" title="티켓 목록으로">'
         . '<img src="../styles/favicons/slackai.svg" width="22" height="22" alt="">'
         . '<span>Coursemos AI-WorkHub</span><em>Beta</em></a>'
         . '<div class="sa-appnav">' . $links . '</div>'
         . '</nav><script>' . $js . '</script>';
}
