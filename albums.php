<?php
// Photo albums.
// GET:  public JSON list of every album [{path, dir, group, groupName, name, files}], in the order the site shows them.
//       group is the tile the album sits inside (e.g. Baseball); '' = a tile of its own.
// POST: admin: pw, order (JSON list of album paths, first = shown first). Saves that order.
//       or: pw, rename, and album or tile (its group). Gives it another name to show; '' = its normal name.
//       or: pw, album, group. Puts that album inside a tile ('' = on its own). Photos don't move.
// Names set by an admin are in album-names.json: {"<album path>": name, "tile:<group, lowercase>": name}. The group
// and the folder keep their own names, so new baseball albums still find a renamed Baseball tile.
// Tiles set by an admin are in album-groups.json (not in git).
// The order is in album-order.json (not in git). Albums that are not in it come last, by name.
header('Content-Type: application/json');
header('Cache-Control: no-store');
require __DIR__ . '/storage.php';
const ORDER_FILE = __DIR__ . '/album-order.json';
const GROUPS_FILE = __DIR__ . '/album-groups.json';
const NAMES_FILE = __DIR__ . '/album-names.json';

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require __DIR__ . '/admin-auth.php';
    require_once __DIR__ . '/image-utils.php';
    dg_require_admin($_POST['pw'] ?? '');
    if (isset($_POST['rename'])) {
        $name = dg_clean_group($_POST['rename']);
        if ($name === null) fail('Please use a shorter, plain name (up to 40 letters)');
        if (isset($_POST['tile'])) {
            $tile = dg_clean_group($_POST['tile']);
            if ($tile === null || $tile === '') fail('Not a tile');
            $key = dg_tile_key($tile);
        } else {
            $key = $_POST['album'] ?? '';
            if (!is_string($key) || !dg_is_album_path($key) || !is_dir(__DIR__ . '/photos/' . $key)) fail('Not an album');
        }
        $names = dg_read_json(NAMES_FILE);
        if ($name === '') unset($names[$key]); else $names[$key] = $name;
        dg_write_json(NAMES_FILE, (object)$names);
        echo json_encode(['ok' => true, 'name' => $name]);
        exit;
    }
    if (isset($_POST['group'])) {
        $album = $_POST['album'] ?? '';
        $group = dg_clean_group($_POST['group']);
        if (!is_string($album) || !dg_is_album_path($album) || !is_dir(__DIR__ . '/photos/' . $album)) fail('Not an album');
        if ($group === null) fail('Please use a shorter, plain tile name (up to 40 letters)');
        $groups = dg_read_json(GROUPS_FILE);
        $groups[$album] = $group;
        dg_write_json(GROUPS_FILE, (object)$groups);
        echo json_encode(['ok' => true, 'group' => $group]);
        exit;
    }
    $order = json_decode((string)($_POST['order'] ?? ''), true);
    if (!is_array($order) || count($order) > 2000) fail('Bad data');
    $clean = [];
    foreach ($order as $p) {
        if (!is_string($p) || !dg_is_album_path($p)) fail('Not an album');
        $clean[] = $p;
    }
    dg_write_json(ORDER_FILE, array_values(array_unique($clean)));
    echo json_encode(['ok' => true]);
    exit;
}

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

$groups = is_file(GROUPS_FILE) ? json_decode((string)file_get_contents(GROUPS_FILE), true) : null;
$names = is_file(NAMES_FILE) ? json_decode((string)file_get_contents(NAMES_FILE), true) : null;
foreach ($out as &$a) {
    $a['group'] = dg_album_group($a['path'], is_array($groups) ? $groups : []);
    $a['groupName'] = $names[dg_tile_key($a['group'])] ?? '';   // '' = not renamed
    $a['name'] = $names[$a['path']] ?? '';
}
unset($a);

$order = is_file(ORDER_FILE) ? json_decode((string)file_get_contents(ORDER_FILE), true) : null;
if (is_array($order)) {
    $rank = [];
    foreach (array_values($order) as $i => $p) if (is_string($p)) $rank[$p] = $i;
    $byName = array_flip(array_column($out, 'path'));
    usort($out, fn($a, $b) => [$rank[$a['path']] ?? PHP_INT_MAX, $byName[$a['path']]] <=> [$rank[$b['path']] ?? PHP_INT_MAX, $byName[$b['path']]]);
}

echo json_encode($out);
