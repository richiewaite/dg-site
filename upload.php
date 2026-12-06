<?php
header('Content-Type: application/json');

define('ADMIN_PW', 'DG-admin-2024');
define('MAX_SIZE', 10 * 1024 * 1024);
define('ALLOWED_MIME', ['image/jpeg','image/png','image/gif','image/webp']);
define('ALLOWED_EXT', ['jpg','jpeg','png','gif','webp']);

$pw = $_POST['pw'] ?? '';
if ($pw !== ADMIN_PW) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$albumInput = trim($_POST['album'] ?? '');
$rawSegments = explode('/', $albumInput);
$cleanSegments = array_values(array_filter(array_map(function($s) {
    return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($s))), '-');
}, $rawSegments)));
if (count($cleanSegments) < 1 || count($cleanSegments) > 3) {
    echo json_encode(['error' => 'Album path must have 1–3 segments (sport/season/game)']);
    exit;
}
$dirName = implode('/', $cleanSegments);
if (!$dirName) {
    echo json_encode(['error' => 'Album name required']);
    exit;
}

$albumPath = __DIR__ . '/photos/' . $dirName . '/';
if (!is_dir($albumPath) && !mkdir($albumPath, 0755, true)) {
    echo json_encode(['error' => 'Could not create album directory']);
    exit;
}

// Directory-only creation (no file)
if (empty($_FILES['photo']['name'])) {
    echo json_encode(['ok' => true, 'dir' => $dirName, 'path' => null]);
    exit;
}

$file = $_FILES['photo'];
if ($file['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['error' => 'Upload error ' . $file['error']]);
    exit;
}
if ($file['size'] > MAX_SIZE) {
    echo json_encode(['error' => 'File too large (max 10 MB)']);
    exit;
}
$mime = mime_content_type($file['tmp_name']);
if (!in_array($mime, ALLOWED_MIME)) {
    echo json_encode(['error' => 'Invalid file type']);
    exit;
}
$ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
if (!in_array($ext, ALLOWED_EXT)) $ext = 'jpg';
$base = preg_replace('/[^a-z0-9_-]/', '', strtolower(pathinfo($file['name'], PATHINFO_FILENAME)));
if (!$base) $base = 'photo';
$filename = $base . '.' . $ext;
$dest = $albumPath . $filename;
$n = 1;
while (file_exists($dest)) { $filename = $base . '_' . $n . '.' . $ext; $dest = $albumPath . $filename; $n++; }

if (!move_uploaded_file($file['tmp_name'], $dest)) {
    echo json_encode(['error' => 'Could not save file']);
    exit;
}

echo json_encode(['ok' => true, 'dir' => $dirName, 'path' => 'photos/' . $dirName . '/' . $filename]);
