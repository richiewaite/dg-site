<?php
header('Content-Type: application/json');

require __DIR__ . '/admin-auth.php';
require __DIR__ . '/storage.php';
define('MAX_SIZE', 10 * 1024 * 1024);
define('ALLOWED_MIME', ['image/jpeg','image/png','image/gif','image/webp']);
define('ALLOWED_EXT', ['jpg','jpeg','png','gif','webp']);

dg_require_admin($_POST['pw'] ?? '');

// action=delete_album, album=<sport>/<season>/<game>: deletes the album folder and every photo in it,
// then any parent folders left empty (photos/ itself is kept).
if (($_POST['action'] ?? '') === 'delete_album') {
    $album = trim((string)($_POST['album'] ?? ''), '/');
    if (!preg_match('#^[a-z0-9-]+(/[a-z0-9-]+){0,2}$#', $album)) {
        echo json_encode(['ok' => false, 'error' => 'Not an album']);
        exit;
    }
    $root = realpath(__DIR__ . '/photos');
    $dir = realpath(__DIR__ . '/photos/' . $album);
    if ($dir === false || !is_dir($dir)) {
        echo json_encode(['ok' => true, 'album' => $album, 'missing' => true]);   // already gone
        exit;
    }
    if ($root === false || strpos($dir, $root . DIRECTORY_SEPARATOR) !== 0) {
        echo json_encode(['ok' => false, 'error' => 'Not an album']);
        exit;
    }
    if (glob($dir . '/*', GLOB_ONLYDIR)) {
        echo json_encode(['ok' => false, 'error' => 'This folder has albums inside it; delete those first']);
        exit;
    }
    foreach (scandir($dir) as $f) {
        if ($f === '.' || $f === '..') continue;
        if (!is_file("$dir/$f") || !unlink("$dir/$f")) {
            echo json_encode(['ok' => false, 'error' => 'Could not delete every file (check folder permissions)']);
            exit;
        }
    }
    if (!rmdir($dir)) {
        echo json_encode(['ok' => false, 'error' => 'Could not remove the album folder']);
        exit;
    }
    for ($d = dirname($dir); $d !== $root && strpos($d, $root . DIRECTORY_SEPARATOR) === 0; $d = dirname($d)) {
        if (count(scandir($d)) > 2 || !@rmdir($d)) break;
    }
    // A new album with the same folder name later starts fresh.
    foreach (['album-names.json', 'album-groups.json'] as $f) {
        $saved = json_decode((string)@file_get_contents(__DIR__ . '/' . $f), true);
        if (!is_array($saved) || !isset($saved[$album])) continue;
        unset($saved[$album]);
        @file_put_contents(__DIR__ . '/' . $f, json_encode((object)$saved, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
    echo json_encode(['ok' => true, 'album' => $album]);
    exit;
}

// action=delete, path=photos/<album>/<file>: removes one photo from an album folder for good.
if (($_POST['action'] ?? '') === 'delete') {
    $rel = (string)($_POST['path'] ?? '');
    if (!preg_match('#^photos/[a-z0-9-]+(/[a-z0-9-]+){0,2}/[A-Za-z0-9_-][A-Za-z0-9_.-]*\.(jpe?g|png|gif|webp)$#i', $rel) || strpos($rel, '..') !== false) {
        echo json_encode(['ok' => false, 'error' => 'Not a photo in an album']);
        exit;
    }
    $root = realpath(__DIR__ . '/photos');
    $file = realpath(__DIR__ . '/' . $rel);
    if ($file === false || !is_file($file)) {
        echo json_encode(['ok' => true, 'path' => $rel, 'missing' => true]);   // already gone
        exit;
    }
    if ($root === false || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0) {
        echo json_encode(['ok' => false, 'error' => 'Not a photo in an album']);
        exit;
    }
    if (!unlink($file)) {
        echo json_encode(['ok' => false, 'error' => 'Could not delete the file (check folder permissions)']);
        exit;
    }
    echo json_encode(['ok' => true, 'path' => $rel]);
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
if (!dg_ensure_dir($albumPath)) {
    echo json_encode(['error' => 'Could not create album directory']);
    exit;
}

dg_text_upload(MAX_SIZE);

// Directory-only creation (no file)
if (empty($_FILES['photo']['name'])) {
    $groups = json_decode((string)@file_get_contents(__DIR__ . '/album-groups.json'), true);
    echo json_encode(['ok' => true, 'dir' => $dirName, 'path' => null, 'group' => dg_album_group($dirName, is_array($groups) ? $groups : [])]);
    exit;
}

$file = $_FILES['photo'];
if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
    echo json_encode(['error' => 'File too large (max 10 MB)']);
    exit;
}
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

if (!dg_store_upload($file, $dest)) {
    echo json_encode(['error' => 'Could not save file']);
    exit;
}

echo json_encode(['ok' => true, 'dir' => $dirName, 'path' => 'photos/' . $dirName . '/' . $filename]);
