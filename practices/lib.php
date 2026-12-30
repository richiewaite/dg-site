<?php
// Practice scheduler: database, sign-in and booking rules shared by api.php.
// Data lives in one SQLite file, outside the web root when the host allows it (see dgp_db_path).
require_once dirname(__DIR__) . '/admin-auth.php';

date_default_timezone_set('America/New_York');

const DGP_SPORTS  = ['basketball' => 'Basketball', 'volleyball' => 'Girls Volleyball'];
const DGP_DIVISIONS = [   // the starting lists, as on the site's sport pages
    'basketball' => ['Instructional', 'Mites', 'Boys Bantam', 'Boys Minors', 'Boys Majors', 'Boys High School', 'Girls Minors', 'Girls Majors'],
    'volleyball' => ['Minors', 'Majors', 'High School'],
];
const DGP_COOKIE  = 'dgp';
const DGP_IDLE     = ['admin' => 1200, 'coach' => 3600];   // seconds without activity before sign-out: admins 20 minutes, coaches 60
const DGP_IDLE_GRACE = 120;         // the page reports activity about once a minute, so the server waits a little longer
const DGP_MAX_FAILS = 10;           // wrong passwords allowed per account in 15 minutes
const DGP_DEFAULTS = [
    'practice_minutes' => 60,       // length of every practice
    'window_days'      => 14,       // how far ahead coaches can book
    'open_time'        => 420,      // minutes after midnight when a new day opens for booking (7:00 AM)
    'per_week'         => 1,        // practices per team, Monday to Sunday
    'public_page'      => 1,        // show practices/index.html to everyone
    'mail_coaches'     => 1,        // email a team's coaches when its practice is booked, moved or cancelled
    'mail_admins'      => 0,        // and the other admins
];

class DgpError extends Exception {
    public $extra;
    function __construct($msg, $extra = []) { parent::__construct($msg); $this->extra = $extra; }
}
function bad($msg, $extra = []) { throw new DgpError($msg, $extra); }

/* ---------- database ---------- */

// An existing database always wins, so a permissions change can never start an empty one by surprise.
function dgp_db_path() {
    $dirs = [];
    $root = @realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($root && strpos(realpath(__DIR__) . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR) === 0) $dirs[] = dirname($root) . '/dg-practices-data';
    $dirs[] = __DIR__ . '/data';
    foreach ($dirs as $d) {
        $found = @glob($d . '/practices-*.sqlite');
        if ($found) return $found[0];
    }
    foreach ($dirs as $d) {
        if (!@is_dir($d)) @mkdir($d, 0700, true);
        if (!@is_dir($d) || !@is_writable($d)) continue;
        if ($d === __DIR__ . '/data') {
            @file_put_contents("$d/.htaccess", "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
            @file_put_contents("$d/web.config", "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><requestFiltering><fileExtensions allowUnlisted=\"false\" /></requestFiltering></security></system.webServer></configuration>\n");
            @file_put_contents("$d/index.php", "<?php\nhttp_response_code(403);\n");
        }
        return $d . '/practices-' . bin2hex(random_bytes(12)) . '.sqlite';
    }
    bad('The server cannot save practice data: no writable folder.');
}

function db() {
    static $db = null;
    if ($db) return $db;
    if (!extension_loaded('pdo_sqlite')) bad('The server is missing the SQLite extension for PHP (pdo_sqlite).');
    // One request at a time may create the file, so two first visitors cannot make two databases.
    $lock = @fopen(sys_get_temp_dir() . '/dgp-' . md5(__DIR__) . '.lock', 'c');
    if ($lock) flock($lock, LOCK_EX);
    $db = new PDO('sqlite:' . dgp_db_path(), null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 10,
    ]);
    $db->exec('PRAGMA foreign_keys = ON');
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 1) dgp_create($db);
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 2) {   // added after the first version: "Forgot password?" links
        $db->exec('CREATE TABLE IF NOT EXISTS resets(token_hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, expires INTEGER NOT NULL)');
        $db->exec('PRAGMA user_version = 2');
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 3) {   // the division lists, which admins can edit
        $db->beginTransaction();
        $db->exec('CREATE TABLE IF NOT EXISTS divisions(id INTEGER PRIMARY KEY, sport TEXT NOT NULL, name TEXT NOT NULL, pos INTEGER NOT NULL)');
        $add = $db->prepare('INSERT INTO divisions(sport, name, pos) VALUES(?,?,?)');
        foreach (DGP_DIVISIONS as $sport => $names) foreach ($names as $i => $n) $add->execute([$sport, $n, $i]);
        $db->exec('PRAGMA user_version = 3');
        $db->commit();
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 4) {   // the gyms' addresses, for the emails; admins can edit them
        $db->beginTransaction();
        $db->exec("ALTER TABLE venues ADD COLUMN address TEXT NOT NULL DEFAULT ''");
        $db->exec("UPDATE venues SET address = '149-50 15th Road, Whitestone, NY 11357' WHERE id = 1");
        $db->exec("UPDATE venues SET address = '16-10 Utopia Parkway, Whitestone, NY 11357' WHERE id = 2");
        $db->exec('PRAGMA user_version = 4');
        $db->commit();
    }
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    return $db;
}

function dgp_create($db) {
    $db->beginTransaction();
    foreach ([
        'CREATE TABLE venues(id INTEGER PRIMARY KEY, name TEXT NOT NULL, sports TEXT NOT NULL)',
        'CREATE TABLE courts(id INTEGER PRIMARY KEY, venue_id INTEGER NOT NULL REFERENCES venues(id) ON DELETE CASCADE, name TEXT NOT NULL)',
        'CREATE TABLE users(id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE, phone TEXT NOT NULL DEFAULT \'\', role TEXT NOT NULL, pass_hash TEXT, active INTEGER NOT NULL DEFAULT 1, invite_hash TEXT, invite_expires INTEGER)',
        'CREATE TABLE sessions(token_hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, expires INTEGER NOT NULL)',
        'CREATE TABLE fails(who TEXT NOT NULL, at INTEGER NOT NULL)',
        'CREATE TABLE seasons(id INTEGER PRIMARY KEY, name TEXT NOT NULL, start TEXT NOT NULL, end TEXT NOT NULL)',
        'CREATE TABLE teams(id INTEGER PRIMARY KEY, season_id INTEGER NOT NULL REFERENCES seasons(id) ON DELETE CASCADE, name TEXT NOT NULL, sport TEXT NOT NULL, division TEXT NOT NULL DEFAULT \'\')',
        'CREATE TABLE team_coaches(team_id INTEGER NOT NULL REFERENCES teams(id) ON DELETE CASCADE, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, PRIMARY KEY(team_id, user_id))',
        // week = "" is the normal weekly pattern; a Monday date is that one week only.
        'CREATE TABLE hours(id INTEGER PRIMARY KEY, season_id INTEGER NOT NULL REFERENCES seasons(id) ON DELETE CASCADE, week TEXT NOT NULL DEFAULT \'\', court_id INTEGER NOT NULL REFERENCES courts(id) ON DELETE CASCADE, dow INTEGER NOT NULL, start INTEGER NOT NULL, end INTEGER NOT NULL)',
        'CREATE TABLE custom_weeks(season_id INTEGER NOT NULL REFERENCES seasons(id) ON DELETE CASCADE, week TEXT NOT NULL, PRIMARY KEY(season_id, week))',
        // court_id NULL = every court in the gym.
        'CREATE TABLE blocks(id INTEGER PRIMARY KEY, venue_id INTEGER NOT NULL REFERENCES venues(id) ON DELETE CASCADE, court_id INTEGER REFERENCES courts(id) ON DELETE CASCADE, kind TEXT NOT NULL, reason TEXT NOT NULL DEFAULT \'\', date TEXT NOT NULL, start INTEGER NOT NULL, end INTEGER NOT NULL, series TEXT NOT NULL)',   // kind is always "closed" for now
        'CREATE TABLE bookings(id INTEGER PRIMARY KEY, team_id INTEGER NOT NULL REFERENCES teams(id) ON DELETE CASCADE, court_id INTEGER NOT NULL REFERENCES courts(id), date TEXT NOT NULL, week TEXT NOT NULL, start INTEGER NOT NULL, end INTEGER NOT NULL, note TEXT NOT NULL DEFAULT \'\', booked_by INTEGER REFERENCES users(id) ON DELETE SET NULL, created INTEGER NOT NULL)',
        'CREATE INDEX b_date ON bookings(date)',
        'CREATE INDEX bl_date ON blocks(date)',
        'CREATE TABLE settings(k TEXT PRIMARY KEY, v INTEGER NOT NULL)',
        'CREATE TABLE log(id INTEGER PRIMARY KEY, at INTEGER NOT NULL, who TEXT NOT NULL, what TEXT NOT NULL)',
        "INSERT INTO venues VALUES(1, 'DG Building', 'basketball,volleyball'), (2, 'P.S. 209', 'basketball')",
        "INSERT INTO courts VALUES(1, 1, 'Court 1'), (2, 1, 'Court 2'), (3, 2, 'Court 1'), (4, 2, 'Court 2')",
        'PRAGMA user_version = 1',
    ] as $sql) $db->exec($sql);
    $db->commit();
}

function q($sql, $args = []) { $s = db()->prepare($sql); $s->execute($args); return $s; }
function rows($sql, $args = []) { return q($sql, $args)->fetchAll(); }
function row($sql, $args = []) { return q($sql, $args)->fetch() ?: null; }
function val($sql, $args = []) { return q($sql, $args)->fetchColumn(); }

// Runs $fn holding the database's write lock, so checks and the save that follows act as one step.
function locked($fn) {
    db()->exec('BEGIN IMMEDIATE');
    try { $r = $fn(); db()->exec('COMMIT'); return $r; }
    catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
}

function delete_team($me, $t) {
    $n = (int)val('SELECT COUNT(*) FROM bookings WHERE team_id = ?', [$t['id']]);
    q('DELETE FROM teams WHERE id = ?', [$t['id']]);   // its practices go with it
    note($me, 'Deleted team ' . $t['name'] . ($t['division'] === '' ? '' : " ({$t['division']})") . ($n ? " and its $n " . ($n === 1 ? 'practice' : 'practices') : ''));
}
function divisions() { return rows('SELECT id, sport, name FROM divisions ORDER BY sport, pos, id'); }
function setting($k) {
    static $all = null;
    if ($all === null) $all = array_map('intval', array_column(rows('SELECT k, v FROM settings'), 'v', 'k')) + DGP_DEFAULTS;
    return $all[$k];
}
function note($user, $what) { q('INSERT INTO log(at, who, what) VALUES(?,?,?)', [time(), $user['name'] ?? 'System', $what]); }

/* ---------- input ---------- */

function text_in($v, $max, $label = null) {
    $s = is_scalar($v) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string)$v) ?? '') : '';
    if ($s === '' && $label) bad("$label is missing.");
    return mb_substr($s, 0, $max);
}
function date_in($v, $label = 'The date') {
    $d = is_string($v) ? DateTime::createFromFormat('!Y-m-d', $v) : false;
    if (!$d || $d->format('Y-m-d') !== $v) bad("$label is not a valid date.");
    return $v;
}
function minutes_in($v, $label = 'The time') {
    if (!is_int($v) || $v < 0 || $v > 1440) bad("$label is not valid.");
    return $v;
}
function email_in($v) {
    $e = strtolower(text_in($v, 200, 'Email'));
    if (!filter_var($e, FILTER_VALIDATE_EMAIL)) bad('That email address does not look right.');
    return $e;
}
function add_days($date, $n) { return (new DateTime($date))->modify(($n >= 0 ? '+' : '') . $n . ' days')->format('Y-m-d'); }
function week_of($date) { return add_days($date, 1 - (int)(new DateTime($date))->format('N')); }
function dow($date) { return (int)(new DateTime($date))->format('N'); }   // 1 = Monday
function clock($m) { $h = intdiv($m, 60) % 24; return (($h + 11) % 12 + 1) . ':' . str_pad((string)($m % 60), 2, '0', STR_PAD_LEFT) . ($h < 12 ? ' AM' : ' PM'); }
function nice_date($d) { return (new DateTime($d))->format('D, M j'); }

/* ---------- sign-in ---------- */

function current_user() {
    $t = $_COOKIE[DGP_COOKIE] ?? '';
    if (!is_string($t) || $t === '') return null;
    $u = row('SELECT u.id, u.name, u.email, u.role, s.expires FROM sessions s JOIN users u ON u.id = s.user_id WHERE s.token_hash = ? AND s.expires > ? AND u.active = 1',
        [hash('sha256', $t), time()]);
    if (!$u) return null;
    $exp = time() + idle_limit($u['role']) + DGP_IDLE_GRACE; $was = (int)$u['expires']; unset($u['expires']);
    if ($was > $exp) return null;   // made before idle sign-out existed
    if ($was < $exp - 15) q('UPDATE sessions SET expires = ? WHERE token_hash = ?', [$exp, hash('sha256', $t)]);   // every request keeps it alive
    return $u;
}
function idle_limit($role) { return DGP_IDLE[$role === 'admin' ? 'admin' : 'coach']; }
function set_cookie($value, $expires) {
    $local = in_array(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0], ['localhost', '127.0.0.1'], true);
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
    setcookie(DGP_COOKIE, $value, ['expires' => $expires, 'path' => rtrim($dir, '/') . '/', 'secure' => !$local, 'httponly' => true, 'samesite' => 'Strict']);
}
function start_session($userId) {
    $t = bin2hex(random_bytes(32));
    $exp = time() + idle_limit(val('SELECT role FROM users WHERE id = ?', [$userId])) + DGP_IDLE_GRACE;
    q('DELETE FROM sessions WHERE expires < ?', [time()]);
    q('INSERT INTO sessions VALUES(?,?,?)', [hash('sha256', $t), $userId, $exp]);
    set_cookie($t, 0);   // the server decides when it ends
}
// First-time setup works only until there is an admin who can sign in. If every admin is ever locked out,
// put a file named allow-setup.txt in this folder on the server: setup opens again, once, and removes the file.
const DGP_SETUP_FILE = __DIR__ . '/allow-setup.txt';
function setup_open() { return !row("SELECT 1 FROM users WHERE role = 'admin' AND active = 1 AND pass_hash IS NOT NULL") || is_file(DGP_SETUP_FILE); }
function check_fails($who, $max = DGP_MAX_FAILS, $msg = 'Too many wrong tries. Please wait 15 minutes.') {
    q('DELETE FROM fails WHERE at < ?', [time() - 900]);
    if ((int)val('SELECT COUNT(*) FROM fails WHERE who = ?', [$who]) >= $max) bad($msg);
}
function add_fail($who) { q('INSERT INTO fails VALUES(?,?)', [$who, time()]); usleep(300000); }
function password_in($v) {
    if (!is_string($v) || mb_strlen($v) < 10) bad('Please use a password of at least 10 characters.');
    if (strlen($v) > 72) bad('That password is too long.');
    return password_hash($v, PASSWORD_DEFAULT);
}
function make_invite($userId) {
    $t = bin2hex(random_bytes(24));
    q('UPDATE users SET invite_hash = ?, invite_expires = ? WHERE id = ?', [hash('sha256', $t), time() + 14 * 86400, $userId]);
    return site_url() . 'coach.html#invite=' . $t;
}
// A shorter-lived link the person asks for on the sign-in page. Kept apart from invites, so asking for one never breaks an invite.
function make_reset($userId) {
    $t = bin2hex(random_bytes(24));
    q('DELETE FROM resets WHERE expires < ?', [time()]);
    q('INSERT INTO resets VALUES(?,?,?)', [hash('sha256', $t), $userId, time() + 3600]);
    return site_url() . 'coach.html#invite=' . $t;
}
// Links in emails must point at our own site, so the address the browser sent is checked against this list.
function site_url() {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!preg_match('/^(([a-z0-9-]+\.)?(25-18|dwarfgiraffe)\.com|localhost(:\d+)?|127\.0\.0\.1(:\d+)?)$/i', $host)) bad('Bad host name.');
    $http = preg_match('/^(localhost|127\.0\.0\.1)(:|$)/', $host) ? 'http' : 'https';
    return "$http://$host" . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/';
}
// Email is OFF until dg-config.php holds both 'resend_key' and 'mail_from' (see dg-config.sample.php). Nothing else has to change.
function mail_config() {
    static $c = null;
    if ($c !== null) return $c;
    $c = [];
    foreach ([dirname(__DIR__, 2), dirname(__DIR__, 3), dirname(__DIR__)] as $dir) {   // the same places admin-auth.php looks
        if (!@is_file($dir . '/dg-config.php')) continue;
        $x = include $dir . '/dg-config.php';
        if (is_array($x) && !empty($x['resend_key']) && !empty($x['mail_from'])) { $c = ['key' => (string)$x['resend_key'], 'from' => (string)$x['mail_from']]; break; }
    }
    return $c;
}
function mail_on() { return (bool)mail_config(); }
// Sends one email through Resend. Returns true only if Resend took it.
function send_mail($to, $subject, $body, $html = null) {
    $c = mail_config();
    if (!$c || !function_exists('curl_init')) return false;
    $ch = curl_init(getenv('DG_RESEND_URL') ?: 'https://api.resend.com/emails');   // the variable is only for testing
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $c['key'], 'Content-Type: application/json', 'User-Agent: practice-scheduler'],
        CURLOPT_POSTFIELDS => json_encode(['from' => $c['from'], 'to' => [$to], 'subject' => $subject, 'text' => $body . "\r\n\r\nDwarf Giraffe Athletic League\r\n"] + ($html ? ['html' => $html] : []))]);
    curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($code === 429) { sleep(1); curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); }   // too many at once: wait and try again
    if ($code < 200 || $code > 299) error_log("Practice email not sent: Resend answered $code " . curl_error($ch));
    return $code >= 200 && $code <= 299;
}

/* ---------- schedule ---------- */

function courts() {
    return rows('SELECT c.id, c.name, c.venue_id, v.name venue, v.sports FROM courts c JOIN venues v ON v.id = c.venue_id ORDER BY v.id, c.id');
}
function free_hours($seasonId, $courtId, $date) {
    $w = week_of($date);
    $custom = val('SELECT 1 FROM custom_weeks WHERE season_id = ? AND week = ?', [$seasonId, $w]);
    return rows('SELECT start, end FROM hours WHERE season_id = ? AND week = ? AND court_id = ? AND dow = ? ORDER BY start',
        [$seasonId, $custom ? $w : '', $courtId, dow($date)]);
}
// Practices run back to back from the start of each free stretch: 3:30-5:30 gives 3:30 and 4:30.
function slot_starts($free) {
    $len = setting('practice_minutes');
    $out = [];
    foreach ($free as $f) for ($s = (int)$f['start']; $s + $len <= $f['end']; $s += $len) $out[] = $s;
    return $out;
}
// Notes are for signed-in coaches; the public page never asks for them.
// $notes adds what only signed-in people see: the note and the coaches' names.
function bookings_on($from, $to, $notes = false) {
    return rows('SELECT ' . ($notes ? "b.note, (SELECT GROUP_CONCAT(u.name, char(10)) FROM team_coaches tc JOIN users u ON u.id = tc.user_id WHERE tc.team_id = b.team_id) coaches, " : '') . 'b.id, b.team_id, b.court_id, b.date, b.start, b.end, t.name team, t.sport, t.division, c.name court, c.venue_id, v.name venue,
        (SELECT COUNT(*) FROM bookings x WHERE x.team_id = b.team_id AND x.week = b.week AND x.id <= b.id) > ' . setting('per_week') . ' extra 
        FROM bookings b JOIN teams t ON t.id = b.team_id JOIN courts c ON c.id = b.court_id JOIN venues v ON v.id = c.venue_id
        WHERE b.date BETWEEN ? AND ? ORDER BY b.date, b.start, b.court_id', [$from, $to]);
}
function blocks_on($from, $to) {
    return rows('SELECT b.*, v.name venue, c.name court FROM blocks b JOIN venues v ON v.id = b.venue_id LEFT JOIN courts c ON c.id = b.court_id
        WHERE b.date BETWEEN ? AND ? ORDER BY b.date, b.start', [$from, $to]);
}
function last_open_date() {
    $now = (int)date('G') * 60 + (int)date('i');
    return add_days(date('Y-m-d'), setting('window_days') - ($now < setting('open_time') ? 1 : 0));
}
function is_past($date, $start) { return strtotime("$date 00:00") + $start * 60 <= time(); }

// Throws with a plain reason if this practice is not allowed. $admin may go past the weekly limit,
// the booking window and the free hours, but never double-book a court or use the wrong gym.
// When a team has used up its week: the practices that could still be moved to make room. Null if the week has room.
function week_swaps($team, $date) {
    $mon = week_of($date);
    $mine = array_values(array_filter(bookings_on($mon, add_days($mon, 6), true), function ($b) use ($team) { return (int)$b['team_id'] === (int)$team['id']; }));
    if (count($mine) < setting('per_week')) return null;
    return array_values(array_filter($mine, function ($b) { return !is_past($b['date'], (int)$b['start']); }));
}
function check_booking($team, $courtId, $date, $start, $admin, $ignoreId = 0, $over = false, &$broken = []) {
    $court = row('SELECT c.*, v.name venue, v.sports FROM courts c JOIN venues v ON v.id = c.venue_id WHERE c.id = ?', [$courtId]);
    if (!$court) bad('That court does not exist.');
    $end = $start + setting('practice_minutes');
    if ($end > 1440) bad('That practice would run past midnight.');
    if (!in_array($team['sport'], explode(',', $court['sports']), true)) bad(DGP_SPORTS[$team['sport']] . ' cannot be scheduled at ' . $court['venue'] . '.');
    $season = row('SELECT * FROM seasons WHERE id = ?', [$team['season_id']]);
    if ($date < $season['start'] || $date > $season['end']) bad('That date is outside the ' . $season['name'] . ' season.');

    if (row('SELECT 1 FROM bookings WHERE court_id = ? AND date = ? AND start < ? AND end > ? AND id <> ?', [$courtId, $date, $end, $start, $ignoreId])) bad('Sorry, that court was just taken. Please pick another time.');
    $bl = row('SELECT * FROM blocks WHERE venue_id = ? AND (court_id IS NULL OR court_id = ?) AND date = ? AND start < ? AND end > ?', [$court['venue_id'], $courtId, $date, $end, $start]);
    if ($bl) bad('The court is closed at that time' . ($bl['reason'] !== '' ? ": {$bl['reason']}." : '.'));

    // A coach is stopped by any of these. An admin may go past them, but only after being told which ($over), and it is logged.
    $broken = [];
    $n = (int)val('SELECT COUNT(*) FROM bookings WHERE team_id = ? AND week = ? AND id <> ?', [$team['id'], week_of($date), $ignoreId]);
    if (is_past($date, $start)) $broken[] = 'That time has already passed.';
    if ($date > last_open_date()) $broken[] = 'That date is not open yet. Practices can be booked up to ' . setting('window_days') . ' days ahead, starting at ' . clock(setting('open_time')) . '.';
    if (!in_array($start, slot_starts(free_hours($team['season_id'], $courtId, $date)), true)) $broken[] = 'That time is not one of the free practice times.';
    // Moving within its own week never adds a practice, even for a team that was given an extra one.
    $stays = $ignoreId && val('SELECT 1 FROM bookings WHERE id = ? AND team_id = ? AND week = ?', [$ignoreId, $team['id'], week_of($date)]);
    if ($n >= setting('per_week') && !$stays) $broken[] = $team['name'] . ' already has ' . (setting('per_week') === 1 ? 'a practice' : "$n practices") . ' that week.';
    if ($broken && !$admin) bad($broken[0]);
    $clash = row('SELECT t.name FROM bookings b JOIN teams t ON t.id = b.team_id JOIN team_coaches a ON a.team_id = b.team_id JOIN team_coaches m ON m.user_id = a.user_id AND m.team_id = ?
        WHERE b.date = ? AND b.start < ? AND b.end > ? AND b.id <> ?', [$team['id'], $date, $end, $start, $ignoreId]);
    if ($clash) bad("The coach already has a practice at that time with {$clash['name']}.");
    if ($broken && !$over) bad(implode(' ', $broken), ['over' => $broken]);
    return $end;
}

// The email about one practice: [subject, plain text, HTML]. $what is booked, moved or cancelled.
function practice_email($what, $b, $by, $old = null, $extra = '') {
    $day = function ($x) { return (new DateTime($x['date']))->format('l, F j'); };
    $time = function ($x) { return clock((int)$x['start']) . ' to ' . clock((int)$x['end']); };
    $place = function ($x) { return "{$x['venue']}, {$x['court']}"; };
    $team = $b['team'] . ($b['division'] !== '' && stripos($b['team'], $b['division']) === false ? " ({$b['division']})" : '');
    $address = trim($b['address'] ?? ''); $map = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address);
    $gone = $what === 'cancelled'; $url = site_url() . 'coach.html'; $note = $b['note'] ?? '';
    $button = $gone ? 'Book another time' : 'See or change this practice';
    $noreply = "Please don't reply to this email. No one monitors this mailbox.";
    $text = "Practice $what\r\n\r\n$team\r\n" . $day($b) . "\r\n" . $time($b) . "\r\n" . $place($b) . ($address !== '' ? "\r\n$address" : '')
        . ($old ? "\r\n\r\nIt was: " . $day($old) . ', ' . $time($old) . ', ' . $place($old) : '')
        . ($note !== '' && !$gone ? "\r\n\r\nNote: $note" : '') . ($extra !== '' ? "\r\n\r\n$extra" : '')
        . "\r\n\r\n" . ucfirst($what) . " by {$by['name']}.\r\n\r\n$button: $url\r\n\r\n$noreply";
    $e = function ($v) { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); };
    $p = function ($t) use ($e) { return '<p class="soft" style="margin:0 0 14px;font-size:15px;line-height:22px;color:#4a5264">' . $e($t) . '</p>'; };
    $cut = $gone ? ';text-decoration:line-through' : '';
    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark"><title>' . $e("Practice $what") . '</title>'
        . '<style>@media(max-width:480px){.name{font-size:13px!important;letter-spacing:0!important}}@media(prefers-color-scheme:dark){.page{background:#0b0f1a!important}.card{background:#161c2c!important}.when{background:#1f2740!important}.text{color:#f2f4fa!important}.soft{color:#b9c0d2!important}}</style></head>'
        . '<body class="page" style="margin:0;padding:0;background:#eef0f5"><table role="presentation" class="page" width="100%" cellpadding="0" cellspacing="0" style="background:#eef0f5"><tr><td align="center" style="padding:24px 12px">'
        . '<table role="presentation" class="card" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;font-family:Arial,Helvetica,sans-serif">'
        . '<tr><td align="center" style="background:#13235B;border-top:5px solid #FFD600;border-bottom:5px solid #FFD600;padding:16px 12px"><table role="presentation" align="center" cellpadding="0" cellspacing="0" style="margin:0 auto"><tr><td style="padding-right:12px">'
        . '<img src="' . $e(dirname(rtrim(site_url(), '/')) . '/img/dg-logo.png') . '" width="44" height="44" alt="" style="display:block;border:0"></td><td class="name" style="color:#ffffff;font-size:17px;font-weight:bold;line-height:22px;letter-spacing:.5px">DWARF GIRAFFE ATHLETIC&nbsp;LEAGUE</td></tr></table></td></tr>'
        . '<tr><td style="padding:28px 24px 10px"><h1 class="text" style="margin:0 0 4px;font-size:26px;line-height:32px;color:#0a0f1e">' . $e("Practice $what") . '</h1>'
        . '<p class="soft" style="margin:0 0 18px;font-size:17px;line-height:24px;color:#4a5264">' . $e($team) . '</p>'
        . '<table role="presentation" class="when" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f3f9;margin:0 0 18px"><tr><td class="text" style="padding:16px 18px;border-radius:0;color:#0a0f1e;font-size:17px;line-height:26px">'
        . '<b style="font-size:19px' . $cut . '">' . $e($day($b)) . '</b><br><span style="' . ltrim($cut, ';') . '">' . $e($time($b)) . '<br>' . $e($place($b)) . '</span>'
        . ($address !== '' ? '<br><a class="soft" href="' . $e($map) . '" style="font-size:13px;line-height:20px;color:#4a5264">' . $e($address) . '</a>' : '') . '</td></tr></table>'
        . ($old ? $p('It was ' . $day($old) . ', ' . $time($old) . ', at ' . $place($old) . '.') : '') . ($note !== '' && !$gone ? $p("Note: $note") : '') . ($extra !== '' ? $p($extra) : '')
        . $p(ucfirst($what) . " by {$by['name']}.")
        . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:6px 0 20px"><tr><td style="background:#FFD600;border-radius:24px"><a href="' . $e($url) . '" style="display:inline-block;padding:13px 24px;color:#0a0f1e;font-size:16px;font-weight:bold;text-decoration:none">' . $e($button) . '</a></td></tr></table>'
        . '<p class="soft" style="margin:0 0 14px;font-size:13px;line-height:19px;color:#4a5264">' . $e($noreply) . '</p></td></tr>'
        . '<tr><td align="center" style="text-align:center;background:#13235B;padding:15px 12px"><table role="presentation" align="center" cellpadding="0" cellspacing="0" style="margin:0 auto"><tr>'
        . '<td style="padding-right:18px"><a href="https://dwarfgiraffe.com/" style="color:#ffffff;font-size:15px;line-height:26px;text-decoration:underline">dwarfgiraffe.com</a></td>'
        . '<td style="padding-right:12px"><a href="https://www.facebook.com/dwarfgiraffe/"><img src="' . $e(site_url() . 'email-facebook-blue.png') . '" width="26" height="26" alt="Facebook" style="display:block;border:0;color:#ffffff"></a></td>'
        . '<td><a href="https://www.youtube.com/@dgsports2698"><img src="' . $e(site_url() . 'email-youtube-red.png') . '" width="26" height="26" alt="YouTube" style="display:block;border:0;color:#ffffff"></a></td></tr></table></td></tr></table></td></tr></table></body></html>';
    return ["Practice $what: {$b['team']}, " . nice_date($b['date']) . ' at ' . clock((int)$b['start']), $text, $html];
}
// Emails about one practice: to the team's coaches, and to the other admins if the Rules tab says so.
// Called after the change is saved. A problem with email is noted in the Activity log and never stops a booking.
function tell_practice($what, $b, $by, $old = null, $extra = '') {
    static $began = null;
    if (!mail_on()) return;
    try {
        $to = setting('mail_coaches') ? array_column(rows('SELECT u.email FROM team_coaches tc JOIN users u ON u.id = tc.user_id WHERE tc.team_id = ? AND u.active = 1', [$b['team_id']]), 'email') : [];
        $admins = setting('mail_admins') ? array_column(rows("SELECT email FROM users WHERE role = 'admin' AND active = 1 AND pass_hash IS NOT NULL AND id <> ?", [$by['id']]), 'email') : [];
        $b['address'] = (string)val('SELECT v.address FROM courts c JOIN venues v ON v.id = c.venue_id WHERE c.id = ?', [$b['court_id']]);
        list($subject, $body, $html) = practice_email($what, $b, $by, $old, $extra);
        $began = $began ?? microtime(true); $fail = 0;
        foreach (array_unique(array_merge($to, $admins)) as $e) {
            if (microtime(true) - $began > 20 || !send_mail($e, $subject, $body, $html)) $fail++;   // a slow mail service must not hold up the page
        }
        if ($fail) note($by, "$fail " . ($fail === 1 ? 'email was' : 'emails were') . ' not sent about: ' . describe($b));
    } catch (Throwable $e) { error_log('Practice email: ' . $e->getMessage()); }
}
function describe($b) {
    $div = $b['division'] !== '' && stripos($b['team'], $b['division']) === false ? " ({$b['division']})" : '';
    return "{$b['team']}$div, " . nice_date($b['date']) . ' ' . clock((int)$b['start']) . ", {$b['venue']} {$b['court']}";
}
