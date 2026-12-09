<?php
// Admin endpoint: upload / replace / reset the photo on a sport tile.
// POST pw, sport (baseball|basketball|volleyball), action (upload|reset), photo (file, for upload)
// Uploaded images are validated, decoded and re-encoded with GD as a 1200x900 (4:3) JPEG,
// center-cropped to match the tile frame. Overrides are listed in sport-photos.json.
header('Content-Type: application/json');
require __DIR__ . '/admin-auth.php';

const SPORTS      = ['baseball', 'basketball', 'volleyball'];
const MAX_BYTES   = 15 * 1024 * 1024;   // upload size limit
const MAX_PIXELS  = 40000000;           // ~40 MP decode limit (memory)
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
    if (file_put_contents($tmp, json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false || !rename($tmp, INDEX_FILE)) {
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

if (!function_exists('imagecreatetruecolor')) fail('The PHP GD extension is not enabled on the server', 500);

$f = $_FILES['photo'] ?? null;
if (!$f || !is_array($f) || !isset($f['error']) || is_array($f['error'])) fail('No photo uploaded');
if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) fail('File too large');
if ($f['error'] !== UPLOAD_ERR_OK) fail('Upload error ' . (int)$f['error']);
if (!is_uploaded_file($f['tmp_name'])) fail('Invalid upload');
if ($f['size'] <= 0 || $f['size'] > MAX_BYTES) fail('File too large (max 15 MB)');

// Trust the file's real content, not its name or the browser's MIME type.
$info = @getimagesize($f['tmp_name']);
if (!$info) fail('That file is not a valid image');
[$w, $h, $type] = $info;
$allowed = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP];
if (!in_array($type, $allowed, true)) fail('Use a JPG, PNG, GIF or WebP image');
if ($w < 200 || $h < 150) fail('Image is too small (min 200×150)');
if ($w * $h > MAX_PIXELS) fail('Image resolution is too large (max ~40 megapixels)');

@ini_set('memory_limit', '384M');
switch ($type) {
    case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg($f['tmp_name']); break;
    case IMAGETYPE_PNG:  $src = @imagecreatefrompng($f['tmp_name']); break;
    case IMAGETYPE_GIF:  $src = @imagecreatefromgif($f['tmp_name']); break;
    case IMAGETYPE_WEBP: $src = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($f['tmp_name']) : false; break;
    default: $src = false;
}
if (!$src) fail('Could not read that image');

// Phone photos: apply EXIF rotation so the picture isn't sideways.
if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
    $exif = @exif_read_data($f['tmp_name']);
    $o = (int)($exif['Orientation'] ?? 1);
    $rot = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
    if ($rot) { $r = imagerotate($src, $rot, 0); if ($r) { imagedestroy($src); $src = $r; } }
}
$w = imagesx($src);
$h = imagesy($src);

// Center-crop to 4:3, then scale down to fit 1200x900 (never upscale).
$target = OUT_W / OUT_H;
if ($w / $h > $target) { $cw = (int)round($h * $target); $ch = $h; $cx = (int)(($w - $cw) / 2); $cy = 0; }
else                   { $cw = $w; $ch = (int)round($w / $target); $cx = 0; $cy = (int)(($h - $ch) / 2); }
$ow = min(OUT_W, $cw);
$oh = (int)round($ow / $target);

$dst = imagecreatetruecolor($ow, $oh);
imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // flatten transparency onto white
imagecopyresampled($dst, $src, 0, 0, $cx, $cy, $ow, $oh, $cw, $ch);
imagedestroy($src);
imageinterlace($dst, true);

if (!is_dir(PHOTO_DIR) && !mkdir(PHOTO_DIR, 0755, true)) fail('Could not create sport-photos folder', 500);
$name = $sport . '-' . bin2hex(random_bytes(6)) . '.jpg';
if (!imagejpeg($dst, PHOTO_DIR . '/' . $name, 85)) fail('Could not save image', 500);
imagedestroy($dst);

remove_old($index, $sport);
$index[$sport] = 'sport-photos/' . $name;
save_index($index);

echo json_encode(['ok' => true, 'sport' => $sport, 'path' => $index[$sport], 'width' => $ow, 'height' => $oh]);
