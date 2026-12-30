<?php
// Photo albums.
// GET:  public JSON list of every album [{path, dir, files}], in the order the site shows them.
// POST: admin: pw, order (JSON list of album paths, first = shown first). Saves that order.
// The order is in album-order.json (not in git). Albums that are not in it come last, by name.
header('Content-Type: application/json');
header('Cache-Control: no-store');
const ORDER_FILE = __DIR__ . '/album-order.json';

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require __DIR__ . '/admin-auth.php';
    require __DIR__ . '/image-utils.php';
    dg_require_admin($_POST['pw'] ?? '');
    $order = json_decode((string)($_POST['order'] ?? ''), true);
    if (!is_array($order) || count($order) > 2000) fail('Bad data');
    $clean = [];
    foreach ($order as $p) {
        if (!is_string($p) || !dg_is_album_path($p)) fail('Not an album');
        $clean[] = $p;
    }
    dg_write_json(ORDER_FILE, array_values(array_unique($clean)));
    echo json_encode(['ok' => true]);
    exit;
}

$base = __DIR__ . '/photos/';
$out = [];

function getImages($dir, $path) {
    $files = [];
    foreach (['jpg','jpeg','png','gif','webp','JPG','JPEG','PNG','GIF','WEBP'] as $ext) {
        foreach (glob($dir . '/*.' . $ext) ?: [] as $f) {
            $files[] = 'photos/' . $path . '/' . basename($f);
        }
    }
    sort($files);
    return $files;
}

function scanLeaves($dir, $relPath, &$out, $depth = 0) {
    if ($depth > 2) return; // max 3 levels: sport/season/game
    $subdirs = glob($dir . '/*', GLOB_ONLYDIR) ?: [];
    // A folder with photos of its own stays an album even when newer albums sit inside it
    // (photos/basketball/ next to photos/basketball/spring-2027/game-1/).
    $files = getImages($dir, $relPath);
    if ($files || empty($subdirs)) {
        $out[] = ['path' => $relPath, 'dir' => $relPath, 'files' => $files];
    }
    foreach ($subdirs as $sub) {
        $name = basename($sub);
        scanLeaves($sub, "$relPath/$name", $out, $depth + 1);
    }
}

if (is_dir($base)) {
    foreach (glob($base . '*', GLOB_ONLYDIR) ?: [] as $d) {
        scanLeaves($d, basename($d), $out);
    }
}

$order = is_file(ORDER_FILE) ? json_decode((string)file_get_contents(ORDER_FILE), true) : null;
if (is_array($order)) {
    $rank = [];
    foreach (array_values($order) as $i => $p) if (is_string($p)) $rank[$p] = $i;
    $byName = array_flip(array_column($out, 'path'));
    usort($out, fn($a, $b) => [$rank[$a['path']] ?? PHP_INT_MAX, $byName[$a['path']]] <=> [$rank[$b['path']] ?? PHP_INT_MAX, $byName[$b['path']]]);
}

echo json_encode($out);
