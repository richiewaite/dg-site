<?php
// Parent photo uploads: the public page upload/ sends photos here; the admin "Uploads" tab reviews them.
//
// Public (no password):
//   POST action=submit, sport (baseball|basketball|volleyball), consent=1, name (optional), photo (one file)
//   Each photo is checked by content, re-encoded as a JPEG (max 2400px, phone rotation fixed, EXIF/GPS
//   location removed) and saved as uploads/photos/<sport>/<random>.jpg with a small thumbnail.
// Admin (pw required):
//   POST action=list                    -> pending photos per sport, with inline thumbnails
//   POST action=image, id               -> the full-size JPEG (for "View full size" / download)
//   POST action=delete, id              -> deletes the photo
//   POST action=move, id, album         -> moves it into photos/<album>/ (an existing album), so it shows on the site
//
// uploads/ is blocked from the web (.htaccess + index.php). The upload log, uploads/parent-uploads.json,
// records sport, time, the optional name and that consent was ticked. It is not in git.
header('Cache-Control: no-store');
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/image-utils.php';

const PU_SPORTS      = ['baseball' => 'Baseball', 'basketball' => 'Basketball', 'volleyball' => 'Girls Volleyball'];
const PU_DIR         = __DIR__ . '/uploads/photos';
const PU_LOG         = __DIR__ . '/uploads/parent-uploads.json';
const PU_RATE        = __DIR__ . '/uploads/rate-limit.json';
const PU_MAX_BYTES   = 10 * 1024 * 1024;   // 10 MB per photo
const PU_MAX_EDGE    = 2400;               // longest side of the saved photo
const PU_THUMB_EDGE  = 360;
const PU_PER_HOUR    = 60;                 // photos per visitor (IP) per hour
const PU_MAX_PENDING = 2000;               // stop accepting when this many are waiting for review
const PU_ALBUM_ROOT  = __DIR__ . '/photos';

function fail($msg, $code = 400) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}
function ok($data = []) {
    header('Content-Type: application/json');
    echo json_encode(['ok' => true] + $data);
    exit;
}

// Runs $fn with an exclusive lock so two uploads can't overwrite each other's log entries.
function pu_locked($fn) {
    if (!dg_ensure_private_uploads()) fail('Could not create uploads folder', 500);
    $h = fopen(PU_LOG . '.lock', 'c');
    if (!$h || !flock($h, LOCK_EX)) fail('Server busy, please try again', 503);
    try { return $fn(); } finally { flock($h, LOCK_UN); fclose($h); }
}

function pu_valid_id($id) {
    return is_string($id) && preg_match('/^[a-f0-9]{32}$/', $id);
}
function pu_paths($sport, $id) {
    return [PU_DIR . "/$sport/$id.jpg", PU_DIR . "/$sport/thumbs/$id.jpg"];
}
function pu_find($log, $id) {
    foreach ($log as $i => $e) if (($e['id'] ?? '') === $id) return $i;
    return -1;
}

// Scales $src so its longest side is at most $edge (never upscales).
function pu_fit($src, $edge) {
    $w = imagesx($src); $h = imagesy($src);
    $s = min(1, $edge / max($w, $h));
    return dg_resample($src, 0, 0, $w, $h, max(1, (int)round($w * $s)), max(1, (int)round($h * $s)));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
$action = $_POST['action'] ?? '';

// ------------------------------------------------------------------ public: parent submits one photo
if ($action === 'submit') {
    if (($_POST['website'] ?? '') !== '') ok(['id' => null]);        // hidden honeypot field: bots fill it in
    $sport = $_POST['sport'] ?? '';
    if (!isset(PU_SPORTS[$sport])) fail('Please choose a sport.');
    if (($_POST['consent'] ?? '') !== '1') fail('Please tick the consent box.');
    $name = dg_clean_text($_POST['name'] ?? '', 80);

    dg_text_upload(PU_MAX_BYTES);
    $f = $_FILES['photo'] ?? null;
    if ($f && isset($f['size']) && !is_array($f['size']) && $f['size'] > PU_MAX_BYTES) fail('That photo is over 10 MB.');
    if ($f && in_array($f['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) fail('That photo is too large for the server.');

    $ipKey = substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|dg-uploads'), 0, 16);
    pu_locked(function () use ($ipKey) {
        $now = time();
        $rate = array_filter(dg_read_json(PU_RATE, []), function ($t) use ($now) {
            return is_array($t) && $t && max($t) > $now - 3600;
        });
        $mine = array_values(array_filter($rate[$ipKey] ?? [], function ($t) use ($now) { return $t > $now - 3600; }));
        if (count($mine) >= PU_PER_HOUR) fail('You have uploaded a lot of photos in the last hour. Please try again later.', 429);
        if (count(dg_read_json(PU_LOG, [])) >= PU_MAX_PENDING) fail('The photo inbox is full right now. Please try again in a few days.', 503);
        $mine[] = $now;
        $rate[$ipKey] = $mine;
        dg_write_json(PU_RATE, $rate);
    });

    // Validates real image content (JPG/PNG/GIF/WebP only), decodes it and fixes phone rotation.
    $src = dg_load_uploaded_image('photo', 100, 100);
    $big = pu_fit($src, PU_MAX_EDGE);
    imagedestroy($src);
    $thumb = pu_fit($big, PU_THUMB_EDGE);

    $id = bin2hex(random_bytes(16));
    [$full, $th] = pu_paths($sport, $id);
    if (!dg_ensure_dir(dirname($th))) fail('Could not create uploads folder', 500);
    // Re-encoding writes a brand-new file: no EXIF, no GPS location, nothing hidden inside.
    if (!imagejpeg($big, $full, 86) || !imagejpeg($thumb, $th, 78)) fail('Could not save the photo', 500);
    $w = imagesx($big); $h = imagesy($big);
    imagedestroy($big); imagedestroy($thumb);

    pu_locked(function () use ($id, $sport, $name, $w, $h) {
        $log = dg_read_json(PU_LOG, []);
        $log[] = ['id' => $id, 'sport' => $sport, 'name' => $name, 'consent' => true,
                  'at' => (new DateTime('now', new DateTimeZone('America/New_York')))->format('Y-m-d H:i'),
                  'w' => $w, 'h' => $h];
        dg_write_json(PU_LOG, $log);
    });
    ok(['id' => $id]);
}

// ------------------------------------------------------------------ admin actions
dg_require_admin($_POST['pw'] ?? '');

if ($action === 'list') {
    $out = array_fill_keys(array_keys(PU_SPORTS), []);
    foreach (array_reverse(dg_read_json(PU_LOG, [])) as $e) {           // newest first
        if (!isset($out[$e['sport'] ?? '']) || !pu_valid_id($e['id'] ?? '')) continue;
        [$full, $th] = pu_paths($e['sport'], $e['id']);
        if (!is_file($full)) continue;
        $e['thumb'] = is_file($th) ? 'data:image/jpeg;base64,' . base64_encode((string)file_get_contents($th)) : '';
        $out[$e['sport']][] = $e;
    }
    ok(['sports' => PU_SPORTS, 'uploads' => $out]);
}

$id = $_POST['id'] ?? '';
if (!pu_valid_id($id)) fail('Unknown photo');

if ($action === 'image') {
    $log = dg_read_json(PU_LOG, []);
    $i = pu_find($log, $id);
    if ($i < 0) fail('Photo not found', 404);
    [$full] = pu_paths($log[$i]['sport'], $id);
    if (!is_file($full)) fail('Photo not found', 404);
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($full));
    readfile($full);
    exit;
}

if ($action === 'delete' || $action === 'move') {
    $album = '';
    if ($action === 'move') {
        $album = trim((string)($_POST['album'] ?? ''), '/');
        if (!preg_match('#^[a-z0-9-]+(/[a-z0-9-]+){0,2}$#', $album) || !is_dir(PU_ALBUM_ROOT . '/' . $album)) {
            fail('Choose an existing album (create it in the Photos tab first)');
        }
    }
    $result = pu_locked(function () use ($id, $action, $album) {
        $log = dg_read_json(PU_LOG, []);
        $i = pu_find($log, $id);
        if ($i < 0) fail('Photo not found (it may already have been moved or deleted)', 404);
        [$full, $th] = pu_paths($log[$i]['sport'], $id);
        $path = null;
        if ($action === 'move') {
            $name = 'parent-' . bin2hex(random_bytes(8)) . '.jpg';
            if (!is_file($full) || !rename($full, PU_ALBUM_ROOT . "/$album/$name")) fail('Could not move the photo', 500);
            $path = "photos/$album/$name";
        } elseif (is_file($full)) {
            @unlink($full);
        }
        if (is_file($th)) @unlink($th);
        array_splice($log, $i, 1);
        dg_write_json(PU_LOG, $log);
        return $path;
    });
    ok(['id' => $id, 'path' => $result]);
}

fail('Unknown action');
