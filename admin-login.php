<?php
// Checks the admin password on the server so it never has to be in the page source.
header('Content-Type: application/json');
header('Cache-Control: no-store');
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/storage.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok' => false]); exit; }
usleep(300000); // slow down password guessing a little
dg_require_admin($_POST['pw'] ?? '');
dg_ensure_storage();   // first login on a new host creates the folders the site writes to
echo json_encode(['ok' => true]);
