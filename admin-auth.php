<?php
// Shared admin password check for server endpoints.
// The password is NOT stored in git. It is read, in order, from:
//   1. the DG_ADMIN_PW environment variable
//   2. dg-config.php one folder ABOVE the web root (recommended)
//   3. dg-config.php next to this file (gitignored)
// Copy dg-config.sample.php to one of those places and set the password.

function dg_admin_password() {
    $env = getenv('DG_ADMIN_PW');
    if ($env !== false && $env !== '') return $env;
    foreach ([dirname(__DIR__) . '/dg-config.php', __DIR__ . '/dg-config.php'] as $f) {
        if (is_file($f)) {
            $cfg = include $f;
            if (is_array($cfg) && !empty($cfg['admin_password'])) return (string)$cfg['admin_password'];
        }
    }
    return null;
}

// Sends a JSON error and exits unless $pw matches the configured password.
function dg_require_admin($pw) {
    $expected = dg_admin_password();
    if ($expected === null) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Admin password is not configured on the server (see dg-config.sample.php)']);
        exit;
    }
    if (!is_string($pw) || !hash_equals($expected, $pw)) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
        exit;
    }
}
