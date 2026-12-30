<?php
/**
 * 구성원 명단. 포털 계정이 곧 명단이다 — 파이썬은 core/config.py 에 하드코딩했지만
 * 그건 magazine 이 포털 MySQL 을 보지 못해서였다. 입·퇴사 때 고칠 곳이 한 군데로 준다.
 */

function dti_members_all(PDO $pdo, array $config): array {
    $main = dti_member_main_map($pdo);
    $out = [];
    foreach ($pdo->query("SELECT name, email FROM portal_users WHERE " . portal_bot_hide_sql('email') . " ORDER BY id")->fetchAll() as $row) {
        $out[] = [
            'name' => $row['name'],
            'email' => $row['email'],
            'teams' => dti_teams_of($config, $row['email']),
        ];
        // 발표자 지정 목록에는 합친 계정도 있어야 한다. 통계에서만 이 값으로 묶는다
        if (isset($main[strtolower($row['email'])])) {
            $out[count($out) - 1]['main_email'] = $main[strtolower($row['email'])];
        }
    }
    return $out;
}

/**
 * 같은 사람의 계정 연결. BluePulse 설정에서 대표가 이은 것을 읽기만 한다.
 *
 * @return array<string, string> 합친 계정 메일(소문자) → 대표 계정 메일
 */
function dti_member_main_map(PDO $pdo): array {
    try {
        $rows = $pdo->query("SELECT o.email AS alias_email, u.email AS main_email FROM bpulse_alias a
                             JOIN portal_users o ON o.id = a.alias_id JOIN portal_users u ON u.id = a.user_id")->fetchAll();
    } catch (PDOException $e) {
        return [];   // BluePulse 를 한 번도 열지 않은 설치본에는 테이블이 없다. 매거진은 그대로 돌아야 한다
    }
    $out = [];
    foreach ($rows as $row) $out[strtolower($row['alias_email'])] = $row['main_email'];
    return $out;
}

/** 합친 계정이면 대표 계정의 메일, 아니면 그대로 */
function dti_member_main_email(array $main, string $email): string {
    return $main[strtolower($email)] ?? $email;
}

function dti_members_name_of(array $members, string $email): string {
    foreach ($members as $member) {
        if (strcasecmp($member['email'], $email) === 0) return $member['name'];
    }
    return '';
}

function dti_members_has(array $members, string $email): bool {
    foreach ($members as $member) {
        if (strcasecmp($member['email'], $email) === 0) return true;
    }
    return false;
}
