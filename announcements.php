<?php
// GET:  public list of current (not expired) announcements, newest first.
// POST: admin actions — pw + action=list|add|delete
//   add:    title, body, link (optional https URL), expires (optional YYYY-MM-DD)
//   delete: id
header('Content-Type: application/json');
header('Cache-Control: no-store');
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/image-utils.php';

const ANN_FILE = __DIR__ . '/announcements.json';

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

$items = array_values(array_filter(dg_read_json(ANN_FILE), 'is_array'));

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(array_values(array_filter($items, 'dg_is_active')));
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method not allowed', 405);
dg_require_admin($_POST['pw'] ?? '');

$action = $_POST['action'] ?? 'list';
if ($action === 'add') {
    $title = dg_clean_text($_POST['title'] ?? '', 120);
    if ($title === '') fail('Title is required');
    $link = trim($_POST['link'] ?? '');
    if ($link !== '' && (!filter_var($link, FILTER_VALIDATE_URL) || stripos($link, 'https://') !== 0)) fail('Link must start with https://');
    array_unshift($items, [
        'id'        => bin2hex(random_bytes(6)),
        'title'     => $title,
        'body'      => dg_clean_text($_POST['body'] ?? '', 600),
        'link'      => substr($link, 0, 500),
        'linkLabel' => dg_clean_text($_POST['linkLabel'] ?? '', 60),
        'expires'   => dg_clean_date($_POST['expires'] ?? ''),
        'posted'    => dg_today(),
    ]);
    dg_write_json(ANN_FILE, $items);
} elseif ($action === 'update') {
    $id = (string)($_POST['id'] ?? '');
    if ($id === '') fail('id is required');
    $title = dg_clean_text($_POST['title'] ?? '', 120);
    if ($title === '') fail('Title is required');
    $link = trim($_POST['link'] ?? '');
    if ($link !== '' && (!filter_var($link, FILTER_VALIDATE_URL) || stripos($link, 'https://') !== 0)) fail('Link must start with https://');
    $upd = [
        'title'     => $title,
        'body'      => dg_clean_text($_POST['body'] ?? '', 600),
        'link'      => substr($link, 0, 500),
        'linkLabel' => dg_clean_text($_POST['linkLabel'] ?? '', 60),
        'expires'   => dg_clean_date($_POST['expires'] ?? ''),
    ];
    $found = false;
    $items = array_map(function($a) use ($id, $upd, &$found) {
        if (($a['id'] ?? '') !== $id) return $a;
        $found = true;
        return array_merge($a, $upd);
    }, $items);
    if (!$found) fail('Announcement not found');
    dg_write_json(ANN_FILE, $items);
} elseif ($action === 'delete') {
    $id = (string)($_POST['id'] ?? '');
    $items = array_values(array_filter($items, fn($a) => ($a['id'] ?? '') !== $id));
    dg_write_json(ANN_FILE, $items);
} elseif ($action !== 'list') {
    fail('Unknown action');
}

// Admin view: everything, with an "active" flag so expired ones can be shown greyed out.
echo json_encode(['ok' => true, 'items' => array_map(fn($a) => $a + ['active' => dg_is_active($a)], $items)]);
