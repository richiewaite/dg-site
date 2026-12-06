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
$clean = [
    'baseball'   => substr(strip_tags($data['baseball']   ?? '', '<iframe>'), 0, 2000),
    'basketball' => substr(strip_tags($data['basketball'] ?? '', '<iframe>'), 0, 2000),
    'volleyball' => substr(strip_tags($data['volleyball'] ?? '', '<iframe>'), 0, 2000),
];

file_put_contents($FILE, json_encode($clean, JSON_PRETTY_PRINT));
echo json_encode(['ok' => true]);
