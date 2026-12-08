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
$keys = ['baseball', 'basketball', 'volleyball'];
$clean = [];
foreach ($keys as $k) {
    $val = trim($data[$k] ?? '');
    // Accept empty or valid https URLs only
    if ($val !== '' && (!filter_var($val, FILTER_VALIDATE_URL) || stripos($val, 'https://') !== 0)) {
        $val = '';
    }
    $clean[$k] = substr($val, 0, 500);
}

$allowed_order = ['baseball', 'basketball', 'volleyball'];
$order = array_values(array_filter($data['order'] ?? [], fn($v) => in_array($v, $allowed_order)));
if (count($order) !== 3) $order = $allowed_order;
$clean['order'] = $order;

$result = file_put_contents($FILE, json_encode($clean, JSON_PRETTY_PRINT));
if ($result === false) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not write standings.json — check file permissions on ' . $FILE]);
    exit;
}
echo json_encode(['ok' => true, 'bytes' => $result]);
