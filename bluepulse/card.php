<?php
/**
 * 홈과 상단 메뉴의 카드. 대표 계정으로 로그인한 요청에만 준다(core/worksystems.php 가 부른다).
 * 공용 목록(core/worksystems.json)과 공용 아이콘 폴더(styles/icons)는 모두의 화면으로 나가므로 거기에 적지 않는다.
 */
return static function (int $uid): ?array {
    require_once __DIR__ . '/../core/board.php';
    $st = portal_db()->prepare('SELECT email FROM portal_users WHERE id = ?');
    $st->execute([$uid]);
    if (!board_is_owner(trim((string)$st->fetchColumn()))) return null;
    return [
        'key' => 'bluepulse',
        'label' => 'BluePulse',
        'desc' => '구성원 활동 평가 · 대표 전용',
        'emoji' => '🔒',
        'color' => '#1F5FBF',
        'path' => 'bluepulse/index.php',
        'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12h4l3-8 4 16 3-8h4"/></svg>',
    ];
};
