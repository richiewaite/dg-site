<?php
header('Content-Type: application/json');

$ADMIN_PASSWORD = 'DG-admin-2024';
$FILE = __DIR__ . '/standings.json';

$body = json_decode(file_get_contents('php://input'), true);
if (!$body || ($body['password'] ?? '') !== $ADMIN_PASSWORD) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
    exit;
}

$data = $body['data'] ?? [];
$keys = ['baseball', 'basketball_minors', 'basketball_majors', 'basketball_highschool', 'volleyball'];
$clean = [];
foreach ($keys as $k) {
    $clean[$k] = substr(strip_tags($data[$k] ?? '', '<iframe>'), 0, 2000);
}

file_put_contents($FILE, json_encode($clean, JSON_PRETTY_PRINT));
echo json_encode(['ok' => true]);
