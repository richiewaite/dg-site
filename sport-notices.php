<?php
// Status box ("Registration is closed...") at the top of each sport page.
// GET:  public JSON object, e.g. {"basketball": {"title": "...", "text": "...", "link": "", "linkLabel": "", "hidden": false, "reg": "open|closed|", "regUrl": ""}}
//       A sport that is missing here shows the standard message written in its HTML page.
// POST: admin — pw, data (JSON object keyed by basketball | baseball | girls-volleyball). Replaces everything.
// Saved to sport-notices.json (not in git).
header('Content-Type: application/json');
header('Cache-Control: no-store');
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/image-utils.php';

const NOTICES_FILE = __DIR__ . '/sport-notices.json';
const NOTICE_SPORTS = ['basketball', 'baseball', 'girls-volleyball'];

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

$notices = dg_read_json(NOTICES_FILE, []);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode((object)$notices);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method not allowed', 405);
dg_require_admin($_POST['pw'] ?? '');

$data = json_decode($_POST['data'] ?? '', true);
if (!is_array($data)) fail('Bad data');

$clean = [];
foreach (NOTICE_SPORTS as $slug) {
    $n = $data[$slug] ?? null;
    if (!is_array($n)) continue;
    $link = trim((string)($n['link'] ?? ''));
    if ($link !== '') {
        if (!preg_match('#^https?://#i', $link)) $link = 'https://' . $link;
        if (!filter_var($link, FILTER_VALIDATE_URL)) fail('Not a valid website address: ' . mb_substr($link, 0, 80));
        $link = substr($link, 0, 500);
    }
    $item = [
        'title'     => dg_clean_text($n['title'] ?? '', 120),
        'text'      => dg_clean_text($n['text'] ?? '', 400),
        'link'      => $link,
        'linkLabel' => dg_clean_text($n['linkLabel'] ?? '', 40),
        'hidden'    => !empty($n['hidden']),
        'reg'       => in_array($n['reg'] ?? '', ['open', 'closed'], true) ? $n['reg'] : '',
        'regUrl'    => '',
        'popupText' => dg_clean_text($n['popupText'] ?? '', 120),
    ];
    $reg = trim((string)($n['regUrl'] ?? ''));
    if ($reg !== '') {
        if (!preg_match('#^https?://#i', $reg)) $reg = 'https://' . $reg;
        if (!filter_var($reg, FILTER_VALIDATE_URL)) fail('Not a valid registration link: ' . mb_substr($reg, 0, 80));
        $item['regUrl'] = substr($reg, 0, 500);
    }
    if ($item['reg'] === 'open' && $item['regUrl'] === '') fail('Add the registration link for ' . $slug . ' (needed when registration is Open)');
    if ($item['title'] === '' && $item['text'] === '' && !$item['hidden'] && $item['reg'] === '' && $item['popupText'] === '') continue;
    $clean[$slug] = $item;
}

dg_write_json(NOTICES_FILE, $clean);
echo json_encode(['ok' => true, 'data' => (object)$clean]);
