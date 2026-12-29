<?php
// Admin endpoint: upload / replace / reset the photo on a sport tile.
// POST pw, sport (baseball|basketball|volleyball), action (upload|reset), photo (file, for upload)
// Uploaded images are validated, decoded and re-encoded with GD as a 1200x900 (4:3) JPEG,
// center-cropped to match the tile frame. Overrides are listed in sport-photos.json.
header('Content-Type: application/json');
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/image-utils.php';

const SPORTS      = ['baseball', 'basketball', 'volleyball'];
const OUT_W       = 1200;
const OUT_H       = 900;                // 4:3, same as .sport-photo frame
const PHOTO_DIR   = __DIR__ . '/sport-photos';
const INDEX_FILE  = __DIR__ . '/sport-photos.json';

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
dg_require_admin($_POST['pw'] ?? '');

$sport = $_POST['sport'] ?? '';
if (!in_array($sport, SPORTS, true)) fail('Unknown sport');
$action = $_POST['action'] ?? 'upload';

$index = [];
if (is_file(INDEX_FILE)) {
    $index = json_decode((string)file_get_contents(INDEX_FILE), true);
    if (!is_array($index)) $index = [];
}
$index = array_intersect_key($index, array_flip(SPORTS));

function save_index($index) {
    $tmp = INDEX_FILE . '.tmp';
    if (@file_put_contents($tmp, json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false || !@rename($tmp, INDEX_FILE)) {
        fail('Could not write sport-photos.json — check folder permissions', 500);
    }
}

function remove_old($index, $sport) {
    $old = $index[$sport] ?? '';
    if (preg_match('#^sport-photos/([a-z]+-[0-9a-f]+\.jpg)$#', $old, $m)) {
        $p = PHOTO_DIR . '/' . $m[1];
        if (is_file($p)) @unlink($p);
    }
}

if ($action === 'reset') {
    remove_old($index, $sport);
    unset($index[$sport]);
    save_index($index);
    echo json_encode(['ok' => true, 'sport' => $sport, 'path' => null]);
    exit;
}
if ($action !== 'upload') fail('Unknown action');

$src = dg_load_uploaded_image('photo', 200, 150);
$w = imagesx($src);
$h = imagesy($src);

// Center-crop to 4:3, then scale down to fit 1200x900 (never upscale).
$target = OUT_W / OUT_H;
if ($w / $h > $target) { $cw = (int)round($h * $target); $ch = $h; $cx = (int)(($w - $cw) / 2); $cy = 0; }
else                   { $cw = $w; $ch = (int)round($w / $target); $cx = 0; $cy = (int)(($h - $ch) / 2); }
$ow = min(OUT_W, $cw);
$oh = (int)round($ow / $target);

$dst = dg_resample($src, $cx, $cy, $cw, $ch, $ow, $oh);
imagedestroy($src);
$name = dg_save_jpeg($dst, PHOTO_DIR, $sport);
imagedestroy($dst);

remove_old($index, $sport);
$index[$sport] = 'sport-photos/' . $name;
save_index($index);

echo json_encode(['ok' => true, 'sport' => $sport, 'path' => $index[$sport], 'width' => $ow, 'height' => $oh]);
