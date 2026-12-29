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

const BOARD_CATS = ['Officers', 'Commissioners', 'Coordinators & Directors'];

// Boards saved before Dec 29, 2026 lost their groups and open positions. Such a board has no "cat"
// on any row: put the groups back by role and re-add the positions that were open. Once the board
// is saved again every row has a "cat", so this no longer applies.
function repair_board($rows) {
    foreach ($rows as $r) if (isset($r['cat'])) return $rows;
    $roles = [
        'President' => 0, 'Vice President' => 0, 'Second Vice President' => 0, 'Treasurer' => 0,
        'Corresponding Secretary' => 0, 'Recording Secretary' => 0,
        'Baseball Commissioner' => 1, 'Basketball Commissioner' => 1, 'Girls Basketball Commissioner' => 1, 'Volleyball Commissioner' => 1,
        'Website Coordinator' => 2, 'Sponsor Coordinator' => 2, 'Grant Coordinator' => 2, 'Purchasing Coordinator' => 2,
        'Store Room Coordinator' => 2, 'Board of Directors' => 2,
    ];
    $wasOpen = ['Vice President', 'Treasurer', 'Store Room Coordinator'];
    foreach ($wasOpen as $role) {
        if (!in_array($role, array_column($rows, 'role'), true)) $rows[] = ['name' => '', 'role' => $role];
    }
    $order = array_flip(array_keys($roles));
    usort($rows, fn($a, $b) => ($order[$a['role'] ?? ''] ?? 99) <=> ($order[$b['role'] ?? ''] ?? 99));
    foreach ($rows as $i => $r) {
        $rows[$i]['id'] = $i + 1;
        $rows[$i]['cat'] = BOARD_CATS[$roles[$r['role'] ?? ''] ?? 0];
    }
    return $rows;
}

$content = dg_read_json(CONTENT_FILE, []);
if (!empty($content['board']) && is_array($content['board'])) $content['board'] = repair_board($content['board']);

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
            $role = dg_clean_text($r['role'] ?? '', 80);
            if ($name === '' && $role === '') return null;   // no name = open position
            $cat = in_array($r['cat'] ?? '', BOARD_CATS, true) ? $r['cat'] : BOARD_CATS[0];
            return ['name' => $name, 'role' => $role, 'cat' => $cat];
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
