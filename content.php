<?php
// Site content edited from the admin area: events, board, sponsors, fees.
// GET:  public JSON object with whichever sections have been saved.
// POST: admin — pw, key (events|board|sponsors|fees), data (JSON). Replaces that section.
// Saved to content.json (not in git). Sections never saved fall back to the defaults in newpage.html.
header('Content-Type: application/json');
header('Cache-Control: no-store');
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/image-utils.php';

const CONTENT_FILE = __DIR__ . '/content.json';

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

$content = dg_read_json(CONTENT_FILE, []);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode((object)$content);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method not allowed', 405);
dg_require_admin($_POST['pw'] ?? '');

$key  = $_POST['key'] ?? '';
$data = json_decode($_POST['data'] ?? '', true);
if (!is_array($data)) fail('Bad data');

function clean_list($data, $max, $fn) {
    if ($data && array_keys($data) !== range(0, count($data) - 1)) fail('Bad data');
    if (count($data) > $max) fail("Too many items (max $max)");
    $out = [];
    foreach ($data as $row) {
        if (!is_array($row)) continue;
        $item = $fn($row);
        if ($item) $out[] = ['id' => count($out) + 1] + $item;
    }
    return $out;
}

function clean_url($u) {
    $u = trim((string)$u);
    if ($u === '') return '';
    if (!preg_match('#^https?://#i', $u)) $u = 'https://' . $u;
    if (!filter_var($u, FILTER_VALIDATE_URL)) fail('Not a valid website address: ' . mb_substr($u, 0, 80));
    return substr($u, 0, 500);
}

switch ($key) {
    case 'events':
        $clean = clean_list($data, 200, function ($r) {
            $name = dg_clean_text($r['name'] ?? '', 120);
            if ($name === '') return null;
            return ['name' => $name, 'date' => dg_clean_text($r['date'] ?? '', 60), 'description' => dg_clean_text($r['description'] ?? '', 300)];
        });
        break;
    case 'board':
        $clean = clean_list($data, 100, function ($r) {
            $name = dg_clean_text($r['name'] ?? '', 80);
            if ($name === '') return null;
            return ['name' => $name, 'role' => dg_clean_text($r['role'] ?? '', 80)];
        });
        break;
    case 'sponsors':
        $clean = clean_list($data, 300, function ($r) {
            $name = dg_clean_text($r['name'] ?? '', 120);
            if ($name === '') return null;
            return ['name' => $name, 'url' => clean_url($r['url'] ?? '')];
        });
        break;
    case 'fees':
        // { "Sport|Group label|Division": "$180", ... } — "" means no fee shown.
        if (count($data) > 500) fail('Too many fees');
        $clean = [];
        foreach ($data as $k => $v) {
            $k = dg_clean_text($k, 200);
            if ($k === '' || !is_scalar($v)) continue;
            $clean[$k] = dg_clean_text($v, 30);
        }
        break;
    default:
        fail('Unknown section');
}

$content[$key] = $clean;
dg_write_json(CONTENT_FILE, $content);
echo json_encode(['ok' => true, 'key' => $key, 'data' => $clean]);
