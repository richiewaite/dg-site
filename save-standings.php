<?php
header('Content-Type: application/json');

require __DIR__ . '/admin-auth.php';
$FILE = __DIR__ . '/standings.json';

$body = json_decode(file_get_contents('php://input'), true);
dg_require_admin(is_array($body) ? ($body['password'] ?? '') : '');

$data = $body['data'] ?? [];
$keys = ['baseball', 'basketball', 'volleyball'];
$clean = [];
foreach ($keys as $k) {
    $val = trim($data[$k] ?? '');
    // Accept empty or valid https URLs only; anything else saves nothing
    if ($val !== '' && (!filter_var($val, FILTER_VALIDATE_URL) || stripos($val, 'https://') !== 0)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'The ' . $k . ' link is not a full web address starting with https://']);
        exit;
    }
    $clean[$k] = substr($val, 0, 500);
}

$allowed_order = ['baseball', 'basketball', 'volleyball'];
$order = array_values(array_filter($data['order'] ?? [], fn($v) => in_array($v, $allowed_order)));
if (count($order) !== 3) $order = $allowed_order;
$clean['order'] = $order;

$result = @file_put_contents($FILE, json_encode($clean, JSON_PRETTY_PRINT));
if ($result === false) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not write standings.json — check folder permissions']);
    exit;
}
echo json_encode(['ok' => true, 'bytes' => $result]);
