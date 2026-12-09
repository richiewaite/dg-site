<?php
// Checks the admin password on the server so it never has to be in the page source.
header('Content-Type: application/json');
header('Cache-Control: no-store');
require __DIR__ . '/admin-auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok' => false]); exit; }
usleep(300000); // slow down password guessing a little
dg_require_admin($_POST['pw'] ?? '');
echo json_encode(['ok' => true]);
