<?php
// GET:  public list of current (not expired) flyers.
// POST: admin actions — pw + action=list|add|delete
//   add:    photo (image file), title, desc, expires (optional YYYY-MM-DD)
//   delete: id
// Until an admin changes something, the list comes from flyers.default.json (in git).
// After that, the server's own flyers.json (not in git) is the list.
header('Content-Type: application/json');
header('Cache-Control: no-store');
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/image-utils.php';

const FLYER_FILE    = __DIR__ . '/flyers.json';
const FLYER_DEFAULT = __DIR__ . '/flyers.default.json';
const FLYER_DIR     = __DIR__ . '/flyers';
const FLYER_MAX_W   = 1600;

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

$items = is_file(FLYER_FILE) ? dg_read_json(FLYER_FILE) : dg_read_json(FLYER_DEFAULT);
$items = array_values(array_filter($items, 'is_array'));

// Built-in flyers (pictures in img/flyers/) come down everywhere once they leave flyers.default.json,
// even on a server that already has its own flyers.json.
$builtIn = array_column(dg_read_json(FLYER_DEFAULT), 'id');
$items = array_values(array_filter($items, fn($f) => strpos($f['src'] ?? '', 'img/flyers/') !== 0 || in_array($f['id'] ?? '', $builtIn, true)));

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(array_values(array_filter($items, 'dg_is_active')));
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method not allowed', 405);
dg_require_admin($_POST['pw'] ?? '');

$action = $_POST['action'] ?? 'list';
if ($action === 'add') {
    $title = dg_clean_text($_POST['title'] ?? '', 120);
    if ($title === '') fail('Title is required');
    $desc    = dg_clean_text($_POST['desc'] ?? '', 300);
    $expires = dg_clean_date($_POST['expires'] ?? '');

    // Keep the flyer's own shape; only shrink very wide images.
    $src = dg_load_uploaded_image('photo', 200, 200);
    $w = imagesx($src); $h = imagesy($src);
    $ow = min(FLYER_MAX_W, $w);
    $oh = (int)round($h * $ow / $w);
    $dst = dg_resample($src, 0, 0, $w, $h, $ow, $oh);
    imagedestroy($src);
    $name = dg_save_jpeg($dst, FLYER_DIR, 'flyer');
    imagedestroy($dst);

    array_unshift($items, [
        'id' => bin2hex(random_bytes(6)), 'title' => $title, 'desc' => $desc,
        'src' => 'flyers/' . $name, 'expires' => $expires, 'posted' => dg_today(),
    ]);
    dg_write_json(FLYER_FILE, $items);
} elseif ($action === 'delete') {
    $id = (string)($_POST['id'] ?? '');
    $keep = [];
    foreach ($items as $f) {
        if (($f['id'] ?? '') !== $id) { $keep[] = $f; continue; }
        // Delete uploaded files only; built-in flyers in img/flyers/ stay in git.
        if (preg_match('#^flyers/(flyer-[0-9a-f]+\.jpg)$#', $f['src'] ?? '', $m)) @unlink(FLYER_DIR . '/' . $m[1]);
    }
    $items = $keep;
    dg_write_json(FLYER_FILE, $items);
} elseif ($action !== 'list') {
    fail('Unknown action');
}

echo json_encode(['ok' => true, 'items' => array_map(fn($f) => $f + ['active' => dg_is_active($f)], $items)]);
