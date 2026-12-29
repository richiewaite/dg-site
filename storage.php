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
