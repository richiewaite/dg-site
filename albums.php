<?php
header('Content-Type: application/json');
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

echo json_encode($out);
