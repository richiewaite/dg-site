<?php
// One-click backup of everything edited in the admin panel (admin password required).
// POST pw=<password>  ->  downloads dg-backup-YYYY-MM-DD.zip containing:
//   the data files (*.json written by the admin tools) and the uploaded pictures
//   (flyers/, sport-photos/, photos/). The admin password file is never included.
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/storage.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Content-Type: application/json'); http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST only']); exit;
}
header('Content-Type: application/json');
dg_require_admin($_POST['pw'] ?? '');
if (!class_exists('ZipArchive')) {
    http_response_code(500); echo json_encode(['ok' => false, 'error' => 'Zip support is not enabled on the server']); exit;
}

$base = __DIR__;
$files = ['content.json', 'sport-notices.json', 'announcements.json', 'flyers.json', 'sport-photos.json', 'standings.json'];
$dirs  = ['flyers', 'sport-photos', 'photos'];

$tmp = tempnam(dg_temp_dir(), 'dgbk');
$zip = new ZipArchive();
if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
    http_response_code(500); echo json_encode(['ok' => false, 'error' => 'Could not create the backup file']); exit;
}
foreach ($files as $f) if (is_file("$base/$f")) $zip->addFile("$base/$f", $f);
foreach ($dirs as $d) {
    if (!is_dir("$base/$d")) continue;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$base/$d", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $p) {
        if ($p->isFile() && !preg_match('/\.(php|phtml|htaccess)$/i', $p->getFilename())) {
            $zip->addFile($p->getPathname(), $d . '/' . substr($p->getPathname(), strlen("$base/$d") + 1));
        }
    }
}
$zip->addFromString('README.txt', "Dwarf Giraffe site backup, " . date('Y-m-d H:i') . "\nData files (.json) and uploaded pictures edited in the admin panel.\nThe website pages themselves are backed up in GitHub.\n");
$zip->close();

header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="dg-backup-' . date('Y-m-d') . '.zip"');
header('Content-Length: ' . filesize($tmp));
readfile($tmp);
unlink($tmp);
