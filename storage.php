<?php
// Creates the folders the server writes to, so a fresh copy of the site works on a new host
// without any manual setup. Safe to call on every request: it does nothing when they exist.

const DG_PUBLIC_DIRS  = ['photos', 'flyers', 'sport-photos'];
const DG_PRIVATE_DIR  = __DIR__ . '/uploads';   // parent photos waiting for review: never served

// Makes $dir (and its parents) if missing. Returns false if the host won't allow it.
function dg_ensure_dir($dir) {
    if (is_dir($dir)) return true;
    @mkdir($dir, 0755, true);
    clearstatcache(true, $dir);
    return is_dir($dir);   // also true if another request created it first
}

// Makes uploads/ and puts back the files that block it from the web. File Manager and FTP
// programs often skip .htaccess because its name starts with a dot.
function dg_ensure_private_uploads() {
    if (!dg_ensure_dir(DG_PRIVATE_DIR)) return false;
    $guards = [
        '.htaccess'  => "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
                      . "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\nOptions -Indexes\n",
        'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <security>\n"
                      . "      <requestFiltering>\n        <fileExtensions allowUnlisted=\"false\" />\n      </requestFiltering>\n"
                      . "    </security>\n  </system.webServer>\n</configuration>\n",
        'index.php'  => "<?php\nhttp_response_code(403);\nexit;\n",
    ];
    foreach ($guards as $name => $text) {
        $f = DG_PRIVATE_DIR . '/' . $name;
        if (!is_file($f) && @file_put_contents($f, $text, LOCK_EX) === false) return false;
    }
    return true;
}

// Everything at once (run when an admin logs in).
function dg_ensure_storage() {
    $ok = dg_ensure_private_uploads();
    foreach (DG_PUBLIC_DIRS as $d) $ok = dg_ensure_dir(__DIR__ . '/' . $d) && $ok;
    return $ok;
}

// A folder PHP can really write temporary files to. Some hosts point PHP at one it isn't allowed to use;
// then uploads/ is used, which is blocked from the web.
function dg_temp_dir() {
    $d = sys_get_temp_dir();
    if (@is_dir($d) && @is_writable($d)) return $d;
    dg_ensure_private_uploads();
    return DG_PRIVATE_DIR;
}

// Pictures sent as text (photo_b64 + photo_name, see dg-upload.js) for servers where normal file uploads
// don't work. Puts the picture in $_FILES['photo'] like a normal upload; the temporary copy is always removed.
// Call it only after the password (or, for parents, the form) has been checked.
function dg_text_upload($maxBytes) {
    $b64 = $_POST['photo_b64'] ?? null;
    if (!is_string($b64) || $b64 === '' || !empty($_FILES['photo'])) return;
    $f = ['name' => (string)(is_string($_POST['photo_name'] ?? null) ? $_POST['photo_name'] : 'photo.jpg'),
          'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_OK, 'size' => 0, 'dg_text' => true];
    unset($_POST['photo_b64']);
    if (strlen($b64) > (int)($maxBytes * 4 / 3) + 1024) {
        $f['error'] = UPLOAD_ERR_FORM_SIZE;
    } elseif (($data = base64_decode($b64, true)) === false) {
        $f['error'] = UPLOAD_ERR_PARTIAL;
    } else {
        $tmp = dg_temp_dir() . '/up-' . bin2hex(random_bytes(12)) . '.tmp';
        register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
        if (@file_put_contents($tmp, $data) !== strlen($data)) $f['error'] = UPLOAD_ERR_CANT_WRITE;
        else { $f['tmp_name'] = $tmp; $f['size'] = strlen($data); }
    }
    $_FILES['photo'] = $f;
}

// Folder or file name that is safe on Windows and Linux and inside the site's HTML.
function dg_safe_name($s) {
    return preg_match('/^[A-Za-z0-9_][A-Za-z0-9_ .()-]*$/D', $s) && !preg_match('/[ .]$/D', $s) && strpos($s, '..') === false;
}
// An album's path inside photos/: 1 to 3 folders, e.g. baseball/fall-2026/game-1.
function dg_is_album_path($path) {
    $parts = explode('/', $path);
    if (count($parts) > 3) return false;
    foreach ($parts as $p) if (!dg_safe_name($p)) return false;
    return true;
}

// The tile an album sits inside on the Photo Albums page ('' = it is a tile of its own). $saved is
// album-groups.json, set in Admin > Photos; an album that isn't in it goes by the sport in its name.
// Renegades is the league's travel baseball team.
function dg_album_group($path, $saved) {
    if (isset($saved[$path]) && is_string($saved[$path])) return $saved[$path];
    foreach (['baseball' => 'Baseball', 'renegades' => 'Baseball', 'basketball' => 'Basketball', 'volleyball' => 'Girls Volleyball'] as $word => $group) {
        if (stripos($path, $word) !== false) return $group;
    }
    return '';
}
// Key of a tile in album-names.json (an album's key is its path, which never has a colon).
function dg_tile_key($group) {
    return 'tile:' . strtolower($group);
}
// A tile name that is fine to save, or null.
function dg_clean_group($s) {
    if (!is_string($s) || !preg_match('//u', $s)) return null;
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    return preg_match('/^[^\x00-\x1f<>]{0,40}$/Du', $s) ? $s : null;
}

// Saves an uploaded file (normal or sent as text) to $dest.
function dg_store_upload($f, $dest) {
    return !empty($f['dg_text']) ? @copy($f['tmp_name'], $dest) : move_uploaded_file($f['tmp_name'], $dest);
}
