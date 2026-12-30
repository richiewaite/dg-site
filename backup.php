<?php
// Backup and import for everything edited in the admin panel (admin password required).
// The browser does the zipping and unzipping (dg-backup.js) and moves one file per request, so the
// size of the photo albums never runs into this server's upload, memory or time limits.
//
// POST pw + action:
//   list                      -> every file a backup holds: [{path, size}], plus the album folders
//   file,  path               -> the contents of one of those files
//   check, items              -> for [[path, size, crc32], ...]: true where the picture is already here
//   put,   path, crc, photo   -> saves one picture. Never replaces one: a different picture with the same name gets a new name.
//   album, path               -> creates an album folder (keeps empty albums)
//   data,  name, data         -> replaces one data file; the old one is kept in uploads/ (blocked from the web)
//
// Parent photos waiting for review (uploads/) are private: they are never listed, sent or accepted here.
header('Content-Type: application/json');
header('Cache-Control: no-store');
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/image-utils.php';

const BK_DATA = ['content.json', 'sport-notices.json', 'announcements.json', 'flyers.json', 'sport-photos.json', 'standings.json', 'album-order.json', 'album-groups.json', 'album-names.json'];
const BK_MAX_BYTES = 20 * 1024 * 1024;
const BK_IMG = '(?:jpe?g|png|gif|webp)';

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

function bk_is_album($path) {
    return strpos($path, 'photos/') === 0 && dg_is_album_path(substr($path, 7));
}
// Pictures a backup may hold: photos/<1 to 3 folders>/<file>, flyers/<file>, sport-photos/<file>.
function bk_is_picture($path) {
    if (!is_string($path) || !preg_match('/\.' . BK_IMG . '$/i', $path)) return false;
    $dir = dirname($path);
    return dg_safe_name(basename($path)) && ($dir === 'flyers' || $dir === 'sport-photos' || bk_is_album($dir));
}

function bk_scan($rel, $depth, &$files, &$albums) {
    $dir = __DIR__ . '/' . $rel;
    if (!is_dir($dir)) return;
    foreach (scandir($dir) as $n) {
        if ($n[0] === '.') continue;
        $p = "$rel/$n";
        if (is_link("$dir/$n")) continue;
        if (is_dir("$dir/$n")) {
            if ($depth > 0) { $albums[] = $p; bk_scan($p, $depth - 1, $files, $albums); }
        } elseif (preg_match('/\.' . BK_IMG . '$/i', $n) && $rel !== 'photos') {
            $files[] = ['path' => $p, 'size' => filesize("$dir/$n")];
        }
    }
}
function bk_list() {
    $files = $albums = $none = [];
    foreach (BK_DATA as $f) if (is_file(__DIR__ . "/$f")) $files[] = ['path' => $f, 'size' => filesize(__DIR__ . "/$f")];
    bk_scan('flyers', 0, $files, $none);
    bk_scan('sport-photos', 0, $files, $none);
    bk_scan('photos', 3, $files, $albums);
    return [$files, $albums];
}

// Name under which exactly this picture is already in its folder, or null. In albums that can also be
// the "_1", "_2"... name that "put" gives when the name was taken by a different picture.
function bk_same_picture($path, $size, $crc) {
    static $names = [];
    $dir = dirname($path);
    $full = __DIR__ . '/' . $dir;
    if (!isset($names[$dir])) $names[$dir] = is_dir($full) ? scandir($full) : [];
    $name = basename($path);
    $try = [$name];
    if (strpos($dir, 'photos/') === 0) {
        $like = '/^' . preg_quote(pathinfo($name, PATHINFO_FILENAME), '/') . '_\d+\.' . preg_quote(pathinfo($name, PATHINFO_EXTENSION), '/') . '$/';
        $try = array_merge($try, preg_grep($like, $names[$dir]));
    }
    foreach ($try as $n) {
        if (is_file("$full/$n") && filesize("$full/$n") === $size && hash_file('crc32b', "$full/$n") === $crc) return $n;
    }
    return null;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only', 405);
dg_require_admin($_POST['pw'] ?? '');
@set_time_limit(120);
$action = $_POST['action'] ?? '';
$path = is_string($_POST['path'] ?? null) ? $_POST['path'] : '';
$crc = strtolower(is_string($_POST['crc'] ?? null) ? $_POST['crc'] : '');

if ($action === 'list') {
    [$files, $albums] = bk_list();
    echo json_encode(['ok' => true, 'files' => $files, 'albums' => $albums], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($action === 'file') {
    // Only files that the list itself gives out.
    if (!in_array($path, array_column(bk_list()[0], 'path'), true)) fail('Not in the backup', 404);
    $file = __DIR__ . '/' . $path;
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($file));
    while (ob_get_level()) ob_end_clean();
    readfile($file);
    exit;
}

if ($action === 'check') {
    $items = json_decode((string)($_POST['items'] ?? ''), true);
    if (!is_array($items) || count($items) > 200) fail('Bad data');
    $have = [];
    foreach ($items as $i) {
        $have[] = is_array($i) && count($i) === 3 && bk_is_picture($i[0] ?? null)
               && bk_same_picture($i[0], (int)$i[1], strtolower((string)$i[2])) !== null;
    }
    echo json_encode(['ok' => true, 'have' => $have]);
    exit;
}

if ($action === 'album') {
    if (!bk_is_album($path)) fail('Not an album name');
    if (!dg_ensure_dir(__DIR__ . '/' . $path)) fail('Could not create the album folder', 500);
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'put') {
    if (!bk_is_picture($path)) fail('Not a picture from a backup');
    if (!preg_match('/^[0-9a-f]{8}$/', $crc)) fail('Bad data');
    dg_text_upload(BK_MAX_BYTES);
    $f = $_FILES['photo'] ?? null;
    if (!$f || is_array($f['error'])) fail('Upload error 4');
    if ($f['error'] !== UPLOAD_ERR_OK) fail('Upload error ' . (int)$f['error']);   // dg-upload.js then sends it as text
    if ($f['size'] > BK_MAX_BYTES) fail('This picture is over 20 MB');
    if (hash_file('crc32b', $f['tmp_name']) !== $crc) fail('The picture was damaged on the way');
    $info = @getimagesize($f['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) fail('Not a valid picture');

    $dir = dirname($path);
    if (!dg_ensure_dir(__DIR__ . '/' . $dir)) fail('Could not create the folder ' . $dir, 500);
    $same = bk_same_picture($path, $f['size'], $crc);
    if ($same !== null) { echo json_encode(['ok' => true, 'path' => "$dir/$same", 'had' => true]); exit; }
    $name = basename($path);
    if (strpos($dir, 'photos/') === 0) {
        $base = pathinfo($name, PATHINFO_FILENAME); $ext = pathinfo($name, PATHINFO_EXTENSION);
        for ($n = 1; file_exists(__DIR__ . "/$dir/$name"); $n++) $name = "{$base}_$n.$ext";
    }
    $dest = __DIR__ . "/$dir/$name";
    if (!dg_store_upload($f, $dest) || filesize($dest) !== $f['size']) {
        @unlink($dest);   // e.g. the disk is full: don't leave half a picture
        fail('Could not save the picture (disk full, or folder permissions)', 500);
    }
    @chmod($dest, 0644);
    echo json_encode(['ok' => true, 'path' => "$dir/$name", 'had' => false]);
    exit;
}

if ($action === 'data') {
    $name = $_POST['name'] ?? '';
    if (!in_array($name, BK_DATA, true)) fail('Not a data file from a backup');
    $data = json_decode((string)($_POST['data'] ?? ''), true);
    if (!is_array($data)) fail("$name could not be read");
    $isList = $data === [] || array_keys($data) === range(0, count($data) - 1);
    $wantList = in_array($name, ['announcements.json', 'flyers.json', 'album-order.json'], true);
    if ($data !== [] && $isList !== $wantList) fail("$name does not look right");
    array_walk_recursive($data, function ($v) use ($name) {
        if (is_string($v) && preg_match('/^\s*(javascript|data|vbscript)\s*:/i', $v)) fail("$name holds a link that is not allowed");
    });
    if ($name === 'flyers.json') foreach ($data as $f) {
        if (!is_array($f) || !preg_match('#^(flyers|img/flyers)/[A-Za-z0-9_.-]+$#', $f['src'] ?? '')) fail('flyers.json does not look right');
    }
    if ($name === 'sport-photos.json') foreach ($data as $p) {
        if (!is_string($p) || !preg_match('#^sport-photos/[A-Za-z0-9_.-]+$#', $p)) fail('sport-photos.json does not look right');
    }
    $file = __DIR__ . '/' . $name;
    if ($name === 'album-order.json') {
        foreach ($data as $p) if (!is_string($p) || !dg_is_album_path($p)) fail('album-order.json does not look right');
        // Albums that are only on this site keep their order, after the ones from the backup.
        $data = array_values(array_unique(array_merge($data, array_filter(dg_read_json($file), 'is_string'))));
    }
    if ($name === 'album-groups.json') {
        foreach ($data as $p => $g) if (!dg_is_album_path((string)$p) || dg_clean_group($g) !== $g) fail('album-groups.json does not look right');
        $data = (object)($data + dg_read_json($file));   // albums that are only on this site keep their tile
    }
    if ($name === 'album-names.json') {
        foreach ($data as $k => $n) {
            $tile = strpos((string)$k, 'tile:') === 0 ? substr($k, 5) : null;
            $okKey = $tile === null ? dg_is_album_path((string)$k) : $tile !== '' && dg_clean_group($tile) === $tile;
            if (!$okKey || dg_clean_group($n) !== $n) fail('album-names.json does not look right');
        }
        $data = (object)($data + dg_read_json($file));   // names of albums that are only on this site stay
    }
    if (is_file($file)) {
        $keep = DG_PRIVATE_DIR . '/before-import-' . date('Ymd-His') . '-' . $name;
        if (!dg_ensure_private_uploads() || !@copy($file, $keep)) fail('Could not keep a copy of the current ' . $name . ', so nothing was changed', 500);
    }
    dg_write_json($file, $data === [] && !$wantList ? new stdClass() : $data);
    echo json_encode(['ok' => true]);
    exit;
}

fail('Please reload the page and try again');
