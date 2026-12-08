<?php

/**
 * @return array|null
 */
function schooltodo_session_identity() {
    require_once __DIR__ . '/../core/auth.php';
    require_once __DIR__ . '/../core/board.php';

    $user = current_portal_user();
    if (!$user) return null;

    return [
        'id' => (int)$user['id'],
        'email' => strtolower(trim($user['email'])),
        'name' => $user['name'] ?? '',
        'color' => user_color($user),
        'admin' => (bool)board_is_admin($user['email']),
    ];
}

/**
 * @param array{key: string} $config
 * @return array|null
 */
function schooltodo_api_identity($config) {
    require_once __DIR__ . '/../core/auth.php';

    $worker = portal_request_is_https() ? schooltodo_worker_identity($config['key'], portal_bearer_token(), time()) : null;
    return $worker ?? schooltodo_session_identity();
}

/**
 * @return array
 */
function schooltodo_page_begin() {
    $identity = schooltodo_session_identity();
    if (!$identity) {
        header('Location: ../index.php?need_login=schooltodo');
        exit;
    }
    $config = schooltodo_config_from_portal();

    return [
        'identity' => $identity,
        'portal' => rtrim($config['portal_url'], '/'),
    ];
}

/**
 * @param string $rel
 * @return string
 */
function schooltodo_asset($rel) {
    $mtime = @filemtime(__DIR__ . '/' . $rel);
    return $rel . '?v=' . ($mtime ?: 0);
}

/**
 * @param string|null $s
 * @return string
 */
function schooltodo_h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}
