<?php
// Shared helpers for admin image uploads: validate by content, decode with GD,
// fix phone (EXIF) rotation, and save a clean re-encoded JPEG.
// Callers must define fail($msg, $code) before using these.

require_once __DIR__ . '/storage.php';

const DG_IMG_MAX_BYTES  = 15 * 1024 * 1024;
const DG_IMG_MAX_PIXELS = 40000000; // ~40 MP

// Returns a GD image from $_FILES[$field], or calls fail().
function dg_load_uploaded_image($field = 'photo', $minW = 200, $minH = 150) {
    if (!function_exists('imagecreatetruecolor')) fail('The PHP GD extension is not enabled on the server', 500);
    if ($field === 'photo') dg_text_upload(DG_IMG_MAX_BYTES);
    $f = $_FILES[$field] ?? null;
    if (!$f || !is_array($f) || !isset($f['error']) || is_array($f['error'])) fail('No image uploaded');
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) fail('File too large');
    if ($f['error'] !== UPLOAD_ERR_OK) fail('Upload error ' . (int)$f['error']);
    if (empty($f['dg_text']) && !is_uploaded_file($f['tmp_name'])) fail('Invalid upload');
    if ($f['size'] <= 0 || $f['size'] > DG_IMG_MAX_BYTES) fail('File too large (max 15 MB)');

    // Trust the file's real content, not its name or the browser's MIME type.
    $info = @getimagesize($f['tmp_name']);
    if (!$info) fail('That file is not a valid image');
    [$w, $h, $type] = $info;
    if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) fail('Use a JPG, PNG, GIF or WebP image');
    if ($w < $minW || $h < $minH) fail("Image is too small (min {$minW}×{$minH})");
    if ($w * $h > DG_IMG_MAX_PIXELS) fail('Image resolution is too large (max ~40 megapixels)');

    @ini_set('memory_limit', '384M');
    switch ($type) {
        case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg($f['tmp_name']); break;
        case IMAGETYPE_PNG:  $src = @imagecreatefrompng($f['tmp_name']); break;
        case IMAGETYPE_GIF:  $src = @imagecreatefromgif($f['tmp_name']); break;
        case IMAGETYPE_WEBP: $src = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($f['tmp_name']) : false; break;
        default: $src = false;
    }
    if (!$src) fail('Could not read that image');

    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($f['tmp_name']);
        $rot = [3 => 180, 6 => -90, 8 => 90][(int)($exif['Orientation'] ?? 1)] ?? 0;
        if ($rot) { $r = imagerotate($src, $rot, 0); if ($r) { imagedestroy($src); $src = $r; } }
    }
    return $src;
}

// Copies a region of $src into a new $ow x $oh canvas on white (flattens transparency).
function dg_resample($src, $sx, $sy, $sw, $sh, $ow, $oh) {
    $dst = imagecreatetruecolor($ow, $oh);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $ow, $oh, $sw, $sh);
    imageinterlace($dst, true);
    return $dst;
}

// Saves $img as a JPEG named "<prefix>-<random>.jpg" in $dir. Returns the file name.
function dg_save_jpeg($img, $dir, $prefix) {
    if (!dg_ensure_dir($dir)) fail('Could not create ' . basename($dir) . ' folder', 500);
    $name = $prefix . '-' . bin2hex(random_bytes(6)) . '.jpg';
    if (!imagejpeg($img, $dir . '/' . $name, 85)) fail('Could not save image', 500);
    return $name;
}

// Reads a JSON list/object file, returning $default if missing or broken.
function dg_read_json($file, $default = []) {
    if (!is_file($file)) return $default;
    $d = json_decode((string)file_get_contents($file), true);
    return is_array($d) ? $d : $default;
}

// Writes JSON atomically (temp file + rename).
function dg_write_json($file, $data) {
    if (!dg_ensure_dir(dirname($file))) fail('Could not create the folder for ' . basename($file), 500);
    $tmp = $file . '.tmp';
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (@file_put_contents($tmp, $json, LOCK_EX) === false || !@rename($tmp, $file)) {
        fail('Could not write ' . basename($file) . ' — check folder permissions', 500);
    }
}

// Validates an optional YYYY-MM-DD date; returns '' when empty.
function dg_clean_date($s) {
    $s = trim((string)$s);
    if ($s === '') return '';
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) fail('Dates must look like 2027-03-31');
    return $s;
}

// Today in the league's time zone, as YYYY-MM-DD.
function dg_today() {
    return (new DateTime('now', new DateTimeZone('America/New_York')))->format('Y-m-d');
}

// An item is shown through the end of its expiry day.
function dg_is_active($item) {
    $exp = $item['expires'] ?? '';
    return $exp === '' || $exp >= dg_today();
}

function dg_clean_text($s, $max) {
    $s = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$s));
    return mb_substr($s, 0, $max);
}
