<?php
// Practice scheduler API. GET ?a=public is open to everyone; everything else is a JSON POST.
// Answers are always HTTP 200 with {ok:true,...} or {ok:false,error}, because IIS replaces error pages.
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
ini_set('display_errors', '0');
require __DIR__ . '/lib.php';

function out($data) { echo json_encode(['ok' => true, 'v' => @filemtime(__DIR__ . '/coach.js')] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

// A coach's teams stop counting the day after their season ends, which also ends all booking and moving for them.
// Admins get every team, so they can still fix practices in a season that is over.
function my_teams($user) {
    $sql = 'SELECT t.*, s.name season, s.start season_start, s.end season_end FROM teams t JOIN seasons s ON s.id = t.season_id';
    return $user['role'] === 'admin'
        ? rows("$sql ORDER BY s.start, t.sport, t.name")
        : rows("$sql JOIN team_coaches tc ON tc.team_id = t.id WHERE tc.user_id = ? AND s.end >= ? ORDER BY s.start, t.name", [$user['id'], date('Y-m-d')]);
}
function find_team($user, $id) {
    foreach (my_teams($user) as $t) if ((int)$t['id'] === (int)$id) return $t;
    bad($user['role'] === 'admin' ? 'That team is no longer here.' : 'You are not a coach of that team in a current season.');
}
function find_booking($user, $id) {
    $b = row('SELECT b.*, t.name team, t.division, c.name court, v.name venue FROM bookings b JOIN teams t ON t.id = b.team_id JOIN courts c ON c.id = b.court_id JOIN venues v ON v.id = c.venue_id WHERE b.id = ?', [(int)$id]);
    if (!$b) bad('That practice is no longer on the schedule.');
    if ($user['role'] !== 'admin') {
        find_team($user, $b['team_id']);
        if (is_past($b['date'], (int)$b['start'])) bad('That practice has already started.');
    }
    return $b;
}
// One spreadsheet row: adds the coach if the email is new, the team if it is new, and puts the coach on the team.
// Nothing already in the scheduler is changed. A row with a problem is left out whole.
function import_row($x, $season) {
    try {
        $name = text_in($x['name'] ?? '', 80); $r = ['name' => $name, 'email' => text_in($x['email'] ?? '', 200), 'team' => text_in($x['team'] ?? '', 80), 'say' => ''];
        if ($r['email'] === '') bad('The email is missing.');
        $email = $r['email'] = email_in($r['email']);
        $u = row('SELECT * FROM users WHERE email = ?', [$email]);
        if (!$u && $name === '') bad('The name is missing.');
        $team = null; $sport = $x['sport'] ?? ''; $div = text_in($x['division'] ?? '', 60);
        if ($r['team'] !== '') {
            if ($sport !== '' && (!is_string($sport) || !isset(DGP_SPORTS[$sport]))) bad('The sport must be Basketball or Volleyball.');
            $same = array_values(array_filter(rows('SELECT * FROM teams WHERE season_id = ?', [$season]), function ($t) use ($r, $sport, $div) {
                return mb_strtolower($t['name']) === mb_strtolower($r['team']) && ($sport === '' || $t['sport'] === $sport) && ($div === '' || mb_strtolower($t['division']) === mb_strtolower($div));
            }));
            if (count($same) > 1) bad('More than one team has that name. Add the sport and division.');
            $team = $same[0] ?? null;
            if (!$team && $sport === '') bad('This is a new team, so it needs a sport.');
            if (!$team && $div === '') bad('This is a new team, so it needs a division.');
        }
        if (!$u) {
            q("INSERT INTO users(name, email, phone, role) VALUES(?,?,?,'coach')", [$name, $email, text_in($x['phone'] ?? '', 40)]);
            $r['coach_new'] = true; $uid = (int)db()->lastInsertId();
        } else { $uid = (int)$u['id']; $r['name'] = $u['name']; if (!$u['active']) $r['say'] = 'Login is turned off'; }
        if ($r['team'] !== '') {
            if (!$team) { q('INSERT INTO teams(season_id, name, sport, division) VALUES(?,?,?,?)', [$season, $r['team'], $sport, $div]); $r['team_new'] = true; $team = ['id' => db()->lastInsertId(), 'name' => $r['team'], 'sport' => $sport, 'division' => $div]; }
            $r['linked'] = q('INSERT OR IGNORE INTO team_coaches VALUES(?,?)', [$team['id'], $uid])->rowCount() > 0;
            $r['team'] = $team['name']; $r['sport'] = $team['sport']; $r['division'] = $team['division'];
        }
        return $r;
    } catch (DgpError $e) { return ['name' => $r['name'] ?? '', 'email' => $r['email'] ?? '', 'team' => $r['team'] ?? '', 'bad' => $e->getMessage()]; }
}
function send_invite($u, $link) {
    return send_mail($u['email'], 'Your Dwarf Giraffe practice schedule login',
        "Hi {$u['name']},\r\n\r\nUse this link to choose a password and book your team's practices:\r\n$link\r\n\r\nThe link works once and expires in 14 days.");
}
function clean_ranges($list) {   // [{court, dow, start, end}] with no overlaps on one court and day
    if (!is_array($list) || count($list) > 500) bad('Bad hours.');
    $ok = array_map('intval', array_column(courts(), 'id'));
    $out = [];
    foreach ($list as $r) {
        $c = (int)($r['court'] ?? 0); $d = (int)($r['dow'] ?? 0);
        $s = minutes_in($r['start'] ?? null); $e = minutes_in($r['end'] ?? null);
        if (!in_array($c, $ok, true) || $d < 1 || $d > 7) bad('Bad hours.');
        if ($e <= $s) bad('Each closing time must be after its opening time.');
        foreach ($out as $o) if ($o[0] === $c && $o[1] === $d && $o[2] < $e && $o[3] > $s) bad('Two of the free times overlap on the same court and day.');
        $out[] = [$c, $d, $s, $e];
    }
    return $out;
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'GET') {
        $a = $_GET['a'] ?? '';
        if ($a === 'health') { db(); out(['php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'private_folder' => dirname(dgp_db_path()) !== __DIR__ . '/data']); }
        if ($a !== 'public') bad('Not found.');
        if (!setting('public_page')) out(['on' => false]);
        $today = date('Y-m-d'); $from = date('Y-m-01'); $to = date('Y-m-t', strtotime("$from +1 month"));   // this month and next
        out(['on' => true, 'today' => $today, 'from' => $from, 'to' => $to,
            'divisions' => array_map(function ($d) { return ['sport' => $d['sport'], 'name' => $d['name']]; }, divisions()),
            'teams' => rows('SELECT t.id, t.name, t.sport, t.division FROM teams t JOIN seasons s ON s.id = t.season_id WHERE s.end >= ? AND s.start <= ? ORDER BY t.sport, t.name', [$from, $to]),
            'practices' => bookings_on(add_days($from, -6), add_days($to, 6))]);   // and the rest of the weeks at both ends
    }
    if ($method !== 'POST') bad('Not found.');
    // Another website cannot send this header, so it cannot act with a signed-in coach's cookie.
    if (($_SERVER['HTTP_X_DG'] ?? '') !== '1') bad('Bad request.');
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) bad('Bad request.');
    $a = $in['a'] ?? '';

    /* ----- no sign-in needed ----- */
    if ($a === 'login') {
        $email = email_in($in['email'] ?? '');
        check_fails($email);
        $u = row('SELECT * FROM users WHERE email = ?', [$email]);
        $hash = $u['pass_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        $good = password_verify(is_string($in['password'] ?? null) ? $in['password'] : '', $hash);
        if (!$good || !$u || !$u['pass_hash'] || !$u['active']) { add_fail($email); bad('Wrong email or password.'); }
        q('DELETE FROM fails WHERE who = ?', [$email]);
        start_session($u['id']);
        out([]);
    }
    if ($a === 'forgot') {   // the answer is the same whether or not the email has a login
        if (!mail_on()) bad('Ask the league to send you a new link.');
        $began = microtime(true); $email = email_in($in['email'] ?? ''); $wait = 'Too many requests. Please wait 15 minutes, or ask the league for a link.';
        check_fails('reset', 40, $wait); check_fails("reset:$email", 3, $wait);
        $link = site_url();   // refuses an unknown host name before anything is sent
        add_fail('reset'); add_fail("reset:$email");
        $u = row('SELECT id, name, email FROM users WHERE email = ? AND active = 1', [$email]);
        if ($u) {
            $link = make_reset($u['id']);
            $sent = send_mail($u['email'], 'Choose a new password for Dwarf Giraffe practices',
                "Hi {$u['name']},\r\n\r\nUse this link to choose a new password:\r\n$link\r\n\r\nThe link works once and expires in 1 hour. If you did not ask for it, you can ignore this email.");
            note($u, $sent ? 'Asked for a new password link by email' : 'Asked for a new password link, but the server could not send the email. Send them a link from the Coaches tab');
        }
        usleep((int)max(0, 2e6 - (microtime(true) - $began) * 1e6));   // so the time taken does not give it away either
        out([]);
    }
    if ($a === 'invite_info' || $a === 'invite_accept') {
        $t = is_string($in['token'] ?? null) ? $in['token'] : '';
        $th = hash('sha256', $t);
        $reset = row('SELECT u.* FROM resets r JOIN users u ON u.id = r.user_id WHERE r.token_hash = ? AND r.expires > ? AND u.active = 1', [$th, time()]);
        $u = $reset ?: row('SELECT * FROM users WHERE invite_hash = ? AND invite_expires > ? AND active = 1', [$th, time()]);
        if (!$u) bad('This link has expired or was already used. Choose "Forgot password?" for a new one, or ask the league.');
        if ($a === 'invite_info') out(['name' => $u['name'], 'email' => $u['email'], 'reset' => (bool)$reset]);
        $h = password_in($in['password'] ?? null);
        $used = $reset ? q('DELETE FROM resets WHERE token_hash = ?', [$th]) : q('UPDATE users SET invite_hash = NULL WHERE id = ? AND invite_hash = ?', [$u['id'], $th]);
        if (!$used->rowCount()) bad('This link was already used.');
        q('UPDATE users SET pass_hash = ?, invite_hash = NULL, invite_expires = NULL WHERE id = ?', [$h, $u['id']]);
        q('DELETE FROM resets WHERE user_id = ?', [$u['id']]); q('DELETE FROM fails WHERE who = ?', [$u['email']]);
        q('DELETE FROM sessions WHERE user_id = ?', [$u['id']]);
        start_session($u['id']);
        note($u, $reset ? 'Chose a new password from an emailed link' : 'Set a password from an invite link');
        out([]);
    }
    if ($a === 'setup') {   // first admin: proves it with the website's admin password
        if (!setup_open()) bad('Setup is already done. Please sign in.');
        check_fails('setup');
        $expected = dg_admin_password();
        if ($expected === null) bad('The website admin password is not set up on this server.');
        if (!is_string($in['site_password'] ?? null) || !hash_equals($expected, $in['site_password'])) { add_fail('setup'); bad('That is not the website admin password.'); }
        $email = email_in($in['email'] ?? ''); $name = text_in($in['name'] ?? '', 80, 'Name'); $h = password_in($in['password'] ?? null);
        $id = val('SELECT id FROM users WHERE email = ?', [$email]);
        if ($id) { q("UPDATE users SET name = ?, role = 'admin', pass_hash = ?, active = 1 WHERE id = ?", [$name, $h, $id]); q('DELETE FROM sessions WHERE user_id = ?', [$id]); }
        else { q("INSERT INTO users(name, email, role, pass_hash) VALUES(?,?,'admin',?)", [$name, $email, $h]); $id = db()->lastInsertId(); }
        @unlink(DGP_SETUP_FILE);
        start_session($id);
        note(['name' => $name], 'Became an admin using the website admin password');
        out([]);
    }

    /* ----- signed in ----- */
    $me = current_user();
    if ($a === 'me') {
        if (!$me) out(['user' => null, 'setup' => setup_open(), 'mail' => mail_on()]);
        $teams = my_teams($me);
        $ended = $teams || $me['role'] === 'admin' ? null : (val('SELECT s.name FROM team_coaches tc JOIN teams t ON t.id = tc.team_id JOIN seasons s ON s.id = t.season_id WHERE tc.user_id = ? AND s.end < ? ORDER BY s.end DESC LIMIT 1', [$me['id'], date('Y-m-d')]) ?: null);
        out(['user' => $me, 'ended' => $ended, 'mail' => mail_on(), 'idle' => idle_limit($me['role']), 'teams' => $teams, 'courts' => courts(), 'sports' => DGP_SPORTS, 'divisions' => divisions(), 'today' => date('Y-m-d'), 'last_open' => last_open_date(),
            'rules' => array_combine(array_keys(DGP_DEFAULTS), array_map('setting', array_keys(DGP_DEFAULTS)))]);
    }
    if (!$me) bad('Please sign in again.', ['signin' => true]);
    $admin = $me['role'] === 'admin';

    if ($a === 'ping') out([]);   // someone is using the page: current_user() has just extended the sign-in
    if ($a === 'logout') { q('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $_COOKIE[DGP_COOKIE])]); set_cookie('', 1); out([]); }

    if ($a === 'day') {
        $date = date_in($in['date'] ?? null);
        $team = empty($in['team']) ? null : find_team($me, $in['team']);
        $season = $team ? (int)$team['season_id'] : ($admin ? (int)($in['season'] ?? 0) : 0);
        $inSeason = $season && row('SELECT 1 FROM seasons WHERE id = ? AND start <= ? AND end >= ?', [$season, $date, $date]);
        $free = [];
        foreach (courts() as $c) {
            $f = $inSeason ? free_hours($season, $c['id'], $date) : [];
            $free[$c['id']] = ['free' => $f, 'slots' => slot_starts($f)];
        }
        $w = week_of($date);
        out(['date' => $date, 'gyms' => courts(), 'courts' => $free, 'bookings' => bookings_on($date, $date, true), 'last_open' => last_open_date(),
            'blocks' => blocks_on($date, $date),
            'now' => date('Y-m-d') === $date ? (int)date('G') * 60 + (int)date('i') : (date('Y-m-d') > $date ? 1440 : -1),
            'in_season' => (bool)$inSeason,
            'week_used' => $team ? (int)val('SELECT COUNT(*) FROM bookings WHERE team_id = ? AND week = ?', [$team['id'], $w]) : 0,
            'swap' => $team ? week_swaps($team, $date) : null]);
    }
    if ($a === 'mine') {
        $ids = array_map('intval', array_column(my_teams($me), 'id'));
        out(['bookings' => array_values(array_filter(bookings_on(date('Y-m-d'), '9999-12-31', true), function ($b) use ($ids) { return in_array((int)$b['team_id'], $ids, true); }))]);
    }
    if ($a === 'openings') {   // every time this team can book right now, day by day
        $old = empty($in['move']) ? null : find_booking($me, $in['move']);
        $team = find_team($me, $old ? $old['team_id'] : ($in['team'] ?? 0)); $skip = $old ? (int)$old['id'] : 0;
        $len = setting('practice_minutes'); $days = [];
        for ($d = date('Y-m-d'); $d <= last_open_date(); $d = add_days($d, 1)) {
            $used = (int)val('SELECT COUNT(*) FROM bookings WHERE team_id = ? AND week = ? AND id <> ?', [$team['id'], week_of($d), $skip]) >= setting('per_week');
            $swap = $used && !$old ? week_swaps($team, $d) : null; $open = [];   // week is full: list the times its practice could move to
            $from = $swap ? $swap[0] : $old;   // the practice that would move: its own time is not a time to move to
            foreach ($used && !$swap ? [] : courts() as $c) foreach (slot_starts(free_hours($team['season_id'], $c['id'], $d)) as $s) {
                if ($from && $from['date'] === $d && (int)$from['court_id'] === (int)$c['id'] && (int)$from['start'] === $s) continue;
                try { check_booking($team, $c['id'], $d, $s, false, $swap ? (int)$swap[0]['id'] : $skip); $open[] = ['court' => (int)$c['id'], 'start' => $s, 'end' => $s + $len]; } catch (DgpError $e) {}
            }
            $days[] = ['date' => $d, 'used' => $used, 'swap' => $swap, 'open' => $open];
        }
        $can = array_map('intval', array_column(array_filter(courts(), function ($c) use ($team) { return in_array($team['sport'], explode(',', $c['sports']), true); }), 'id'));
        out(['days' => $days, 'gyms' => courts(), 'booked' => array_values(array_filter(bookings_on(date('Y-m-d'), last_open_date(), true), function ($b) use ($can) { return in_array((int)$b['court_id'], $can, true); }))]);
    }
    if ($a === 'find') {   // Quick Book: open courts on one day, nearest the wanted time first; if none, the next openings
        $team = find_team($me, $in['team'] ?? 0); $date = date_in($in['date'] ?? null); $near = minutes_in($in['near'] ?? null); $venue = (int)($in['venue'] ?? 0);
        $why = '';
        $look = function ($d) use ($team, $venue, &$why) {
            $found = []; $swap = week_swaps($team, $d);
            foreach (courts() as $c) {
                if (($venue && (int)$c['venue_id'] !== $venue) || !in_array($team['sport'], explode(',', $c['sports']), true)) continue;
                foreach (slot_starts(free_hours($team['season_id'], $c['id'], $d)) as $s) {
                    if ($swap && $swap[0]['date'] === $d && (int)$swap[0]['court_id'] === (int)$c['id'] && (int)$swap[0]['start'] === $s) continue;
                    try { check_booking($team, $c['id'], $d, $s, false, $swap ? (int)$swap[0]['id'] : 0); $found[] = ['swap' => $swap, 'court' => (int)$c['id'], 'date' => $d, 'start' => $s, 'end' => $s + setting('practice_minutes'), 'place' => $c['venue'] . ' ' . $c['name']]; }
                    catch (DgpError $e) { $why = $e->getMessage(); }
                }
            }
            return $found;
        };
        $same = $look($date);
        usort($same, function ($x, $y) use ($near) { return [abs($x['start'] - $near), $x['court']] <=> [abs($y['start'] - $near), $y['court']]; });
        $why = $same ? '' : ($why ?: 'There are no free practice times that day.');
        $next = []; $first = $why;
        for ($d = max(date('Y-m-d'), $date); !$same && $d <= last_open_date() && count($next) < 6; $d = add_days($d, 1)) $next = array_merge($next, $look($d));
        out(['gyms' => courts(), 'same' => $same, 'why' => $first, 'next' => array_slice($next, 0, 6)]);
    }
    if ($a === 'book') {   // move = id of the practice this one replaces
        $date = date_in($in['date'] ?? null); $start = minutes_in($in['start'] ?? null); $court = (int)($in['court'] ?? 0); $memo = text_in($in['note'] ?? '', 200);
        $done = locked(function () use ($me, $admin, $in, $date, $start, $court, $memo) {
            $old = empty($in['move']) ? null : find_booking($me, $in['move']);
            $team = find_team($me, $old ? $old['team_id'] : ($in['team'] ?? 0));
            $end = check_booking($team, $court, $date, $start, $admin, $old ? (int)$old['id'] : 0, $admin && !empty($in['over']), $broken);
            if ($old) {
                q('UPDATE bookings SET court_id = ?, date = ?, week = ?, start = ?, end = ?, note = ?, booked_by = ? WHERE id = ?', [$court, $date, week_of($date), $start, $end, $memo, $me['id'], $old['id']]);
                $id = $old['id'];
            } else {
                q('INSERT INTO bookings(team_id, court_id, date, week, start, end, note, booked_by, created) VALUES(?,?,?,?,?,?,?,?,?)', [$team['id'], $court, $date, week_of($date), $start, $end, $memo, $me['id'], time()]);
                $id = db()->lastInsertId();
            }
            $new = find_booking(['role' => 'admin'], $id);
            note($me, ($old ? 'Moved ' . describe($old) . ' to ' : 'Booked ') . describe($new) . ($broken ? ' | Admin override: ' . implode(' ', $broken) : ''));
            return [$old, $new];
        });
        tell_practice($done[0] ? 'moved' : 'booked', $done[1], $me, $done[0]);
        out(['text' => describe($done[1])]);
    }
    if ($a === 'cancel') {
        $b = locked(function () use ($me, $in) {
            $b = find_booking($me, $in['id'] ?? 0);
            q('DELETE FROM bookings WHERE id = ?', [$b['id']]);
            note($me, 'Cancelled ' . describe($b));
            return $b;
        });
        tell_practice('cancelled', $b, $me);
        out([]);
    }

    /* ----- admin only ----- */
    if (!$admin) bad('Only an admin can do that.');

    switch ($a) {
    case 'admin':   // everything the admin screens list
        out(['seasons' => rows('SELECT * FROM seasons ORDER BY start DESC'),
            'teams' => array_map(function ($t) { $t['coaches'] = array_map('intval', array_column(rows('SELECT user_id FROM team_coaches WHERE team_id = ?', [$t['id']]), 'user_id')); return $t; }, rows('SELECT t.*, (SELECT COUNT(*) FROM bookings b WHERE b.team_id = t.id AND b.date >= ?) upcoming FROM teams t ORDER BY t.sport, t.name', [date('Y-m-d')])),
            'users' => rows('SELECT id, name, email, phone, role, active, pass_hash IS NOT NULL joined, invite_expires FROM users ORDER BY name'),
            'venues' => rows('SELECT v.*, (SELECT COUNT(*) FROM bookings b JOIN courts c ON c.id = b.court_id WHERE c.venue_id = v.id) practices FROM venues v ORDER BY v.id'),
            'log' => rows('SELECT at, who, what FROM log ORDER BY id DESC LIMIT 60')]);

    case 'backup':   // the whole database as one file, without sign-ins and reset links
        $tmp = tempnam(@is_writable(sys_get_temp_dir()) ? sys_get_temp_dir() : dirname(dgp_db_path()), 'dgp');
        try {
            note($me, 'Downloaded a backup');
            locked(function () use ($tmp) { if (!copy(dgp_db_path(), $tmp)) bad('The backup could not be made. Please try again.'); });   // nobody can save while it copies
            $c = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $c->exec('DELETE FROM sessions; DELETE FROM resets; DELETE FROM fails'); $c->exec('VACUUM');
            if ($c->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') bad('The backup could not be checked. Please try again.');
            $c = null; $data = file_get_contents($tmp);
        } finally { @unlink($tmp); }
        header('Content-Type: application/octet-stream'); header('Content-Length: ' . strlen($data));
        echo $data; exit;

    case 'season_save':
        $n = text_in($in['name'] ?? '', 80, 'Season name'); $s = date_in($in['start'] ?? null, 'The start date'); $e = date_in($in['end'] ?? null, 'The end date');
        if ($e < $s) bad('The season must end after it starts.');
        $id = (int)($in['id'] ?? 0);
        locked(function () use ($me, $in, $n, $s, $e, &$id) {
            if ($id) {
                $lost = (int)val('SELECT COUNT(*) FROM bookings b JOIN teams t ON t.id = b.team_id WHERE t.season_id = ? AND (b.date < ? OR b.date > ?)', [$id, $s, $e]);
                if ($lost) bad("$lost booked practices would fall outside those dates. Cancel or move them first.");
                q('UPDATE seasons SET name = ?, start = ?, end = ? WHERE id = ?', [$n, $s, $e, $id]);
                return;
            }
            q('INSERT INTO seasons(name, start, end) VALUES(?,?,?)', [$n, $s, $e]);
            $id = db()->lastInsertId();
            $from = (int)($in['copy_from'] ?? 0);
            if ($from) {
                q("INSERT INTO hours(season_id, week, court_id, dow, start, end) SELECT ?, '', court_id, dow, start, end FROM hours WHERE season_id = ? AND week = ''", [$id, $from]);
                if (!empty($in['copy_teams'])) foreach (rows('SELECT * FROM teams WHERE season_id = ?', [$from]) as $t) {
                    q('INSERT INTO teams(season_id, name, sport, division) VALUES(?,?,?,?)', [$id, $t['name'], $t['sport'], $t['division']]);
                    q('INSERT INTO team_coaches SELECT ?, user_id FROM team_coaches WHERE team_id = ?', [db()->lastInsertId(), $t['id']]);
                }
            }
            note($me, "Created season $n");
        });
        out(['id' => (int)$id]);
    case 'season_delete':
        $s = row('SELECT * FROM seasons WHERE id = ?', [(int)($in['id'] ?? 0)]);
        if (!$s) bad('That season is already gone.');
        q('DELETE FROM seasons WHERE id = ?', [$s['id']]);
        note($me, "Deleted season {$s['name']} with its teams and practices");
        out([]);

    case 'team_save':
        $n = text_in($in['name'] ?? '', 80, 'Team name'); $sp = $in['sport'] ?? ''; $div = text_in($in['division'] ?? '', 60);
        if (!is_string($sp) || !isset(DGP_SPORTS[$sp])) bad('Pick a sport.');
        $sid = (int)($in['season'] ?? 0);
        if (!row('SELECT 1 FROM seasons WHERE id = ?', [$sid])) bad('Pick a season.');
        locked(function () use ($me, $in, $n, $sp, $div, $sid) {
            $id = (int)($in['id'] ?? 0);
            if ($id) q('UPDATE teams SET name = ?, sport = ?, division = ? WHERE id = ?', [$n, $sp, $div, $id]);
            else { q('INSERT INTO teams(season_id, name, sport, division) VALUES(?,?,?,?)', [$sid, $n, $sp, $div]); $id = db()->lastInsertId(); note($me, "Added team $n"); }
            q('DELETE FROM team_coaches WHERE team_id = ?', [$id]);
            foreach (array_unique(array_map('intval', (array)($in['coaches'] ?? []))) as $u) if (row('SELECT 1 FROM users WHERE id = ?', [$u])) q('INSERT INTO team_coaches VALUES(?,?)', [$id, $u]);
        });
        out([]);
    case 'divisions_save':   // the whole list, in order; a renamed division is renamed on its teams too
        $list = $in['list'] ?? null; $new = []; $seen = [];
        if (!is_array($list) || count($list) > 100) bad('Bad division list.');
        foreach ($list as $x) {
            $sp = $x['sport'] ?? ''; if (!is_string($sp) || !isset(DGP_SPORTS[$sp])) bad('Pick a sport.');
            $n = text_in($x['name'] ?? '', 60, 'Division name'); $key = $sp . '|' . mb_strtolower($n);
            if (isset($seen[$key])) bad(DGP_SPORTS[$sp] . " has $n twice.");
            $seen[$key] = 1; $new[] = ['id' => (int)($x['id'] ?? 0), 'sport' => $sp, 'name' => $n];
        }
        foreach (DGP_SPORTS as $sp => $label) if (!in_array($sp, array_column($new, 'sport'), true)) bad("$label needs at least one division.");
        locked(function () use ($me, $new) {
            $to = [];   // old name => new name, or null when removed
            foreach (divisions() as $d) {
                $hit = array_values(array_filter($new, function ($x) use ($d) { return $x['id'] === (int)$d['id'] && $x['sport'] === $d['sport']; }));
                $same = array_filter($new, function ($x) use ($d) { return $x['sport'] === $d['sport'] && $x['name'] === $d['name']; });   // removed, then typed in again
                $to[$d['sport'] . '|' . $d['name']] = $hit ? $hit[0]['name'] : ($same ? $d['name'] : null);
            }
            foreach (rows('SELECT t.id, t.name, t.sport, t.division, s.end FROM teams t JOIN seasons s ON s.id = t.season_id') as $t) {
                $k = $t['sport'] . '|' . $t['division'];
                if (!array_key_exists($k, $to) || $to[$k] === $t['division']) continue;
                if ($to[$k] !== null) q('UPDATE teams SET division = ? WHERE id = ?', [$to[$k], $t['id']]);
                elseif ($t['end'] >= date('Y-m-d')) bad("{$t['name']} is in {$t['division']}. Move that team to another division before you remove it.");
            }
            q('DELETE FROM divisions');
            foreach ($new as $i => $x) q('INSERT INTO divisions(id, sport, name, pos) VALUES(?,?,?,?)', [$x['id'] && !val('SELECT 1 FROM divisions WHERE id = ?', [$x['id']]) ? $x['id'] : null, $x['sport'], $x['name'], $i]);
            note($me, 'Changed the division lists');
        });
        out([]);
    case 'team_delete':
        $t = row('SELECT * FROM teams WHERE id = ?', [(int)($in['id'] ?? 0)]);
        if (!$t) bad('That team is already gone.');
        delete_team($me, $t);
        out([]);

    case 'user_save':
        $n = text_in($in['name'] ?? '', 80, 'Name'); $e = email_in($in['email'] ?? ''); $ph = text_in($in['phone'] ?? '', 40);
        $role = ($in['role'] ?? '') === 'admin' ? 'admin' : 'coach'; $id = (int)($in['id'] ?? 0); $active = empty($in['active']) && $id ? 0 : 1;
        $other = val('SELECT id FROM users WHERE email = ?', [$e]);
        if ($other && (int)$other !== $id) bad('Someone with that email is already on the list.');
        if ($id === (int)$me['id'] && ($role !== 'admin' || !$active)) bad('You cannot remove your own admin access.');
        if ($id) {
            q('UPDATE users SET name = ?, email = ?, phone = ?, role = ?, active = ? WHERE id = ?', [$n, $e, $ph, $role, $active, $id]);
            if (!$active) { q('DELETE FROM sessions WHERE user_id = ?', [$id]); q('UPDATE users SET invite_hash = NULL WHERE id = ?', [$id]); }
            out(['id' => $id]);
        }
        q('INSERT INTO users(name, email, phone, role) VALUES(?,?,?,?)', [$n, $e, $ph, $role]);
        $id = (int)db()->lastInsertId();
        note($me, "Added $role $n");
        out(['id' => $id]);
    case 'users_delete':   // teams = the teams to delete with them; any other team stays, without that coach
        $ids = array_values(array_unique(array_map('intval', (array)($in['ids'] ?? [])))); $tids = array_unique(array_map('intval', (array)($in['teams'] ?? [])));
        if (!$ids || count($ids) > 500) bad('Pick who to delete.');
        if (in_array((int)$me['id'], $ids, true)) bad('You cannot delete yourself. Another admin can do it.');
        $n = locked(function () use ($me, $ids, $tids) {
            // Checked again now that nobody else can write, so two admins cannot delete each other.
            if (!val("SELECT 1 FROM users WHERE id = ? AND role = 'admin' AND active = 1", [$me['id']])) bad('Only an admin can do that.');
            $n = 0; $theirs = [];
            foreach ($ids as $id) {
                $u = row('SELECT id, name, role FROM users WHERE id = ?', [$id]);
                if (!$u) continue;   // already gone
                foreach (rows('SELECT team_id FROM team_coaches WHERE user_id = ?', [$id]) as $x) $theirs[(int)$x['team_id']] = 1;
                q('DELETE FROM users WHERE id = ?', [$id]);
                note($me, "Deleted {$u['role']} {$u['name']}"); $n++;
            }
            foreach ($tids as $id) {
                $t = isset($theirs[$id]) ? row('SELECT * FROM teams WHERE id = ?', [$id]) : null;
                if ($t && !row('SELECT 1 FROM team_coaches WHERE team_id = ?', [$id])) delete_team($me, $t);
            }
            return $n;
        });
        out(['deleted' => $n]);
    case 'invite_many':   // links for up to 10 coaches at a time; the page repeats this for the whole list
        $done = [];
        foreach (array_slice(array_unique(array_map('intval', (array)($in['ids'] ?? []))), 0, 10) as $id) {
            $u = row('SELECT * FROM users WHERE id = ? AND active = 1 AND pass_hash IS NULL', [$id]);
            if (!$u) continue;
            $link = make_invite($id);
            $done[] = ['id' => $id, 'link' => $link, 'sent' => !empty($in['send']) && send_invite($u, $link)];
        }
        if ($done) note($me, (!empty($in['send']) ? 'Emailed' : 'Made') . ' invite links for ' . count($done) . (count($done) === 1 ? ' coach' : ' coaches'));
        out(['done' => $done]);
    case 'import':   // coaches and teams from a spreadsheet; with check = true it only reports what would happen
        $list = $in['rows'] ?? null; $sid = (int)($in['season'] ?? 0); $check = !empty($in['check']);
        if (!is_array($list) || !$list) bad('There are no rows to import.');
        if (count($list) > 500) bad('Please import at most 500 rows at a time.');
        if (!row('SELECT 1 FROM seasons WHERE id = ?', [$sid])) bad('Pick a season.');
        $res = [];
        db()->exec('BEGIN IMMEDIATE');
        try {
            foreach ($list as $x) $res[] = import_row(is_array($x) ? $x : [], $sid);
            $n = function ($k) use ($res) { return count(array_filter($res, function ($r) use ($k) { return !empty($r[$k]); })); };
            $sum = ['coaches' => $n('coach_new'), 'teams' => $n('team_new'), 'joined' => $n('linked'), 'bad' => $n('bad')];
            if (!$check) note($me, "Imported {$sum['coaches']} new coaches and {$sum['teams']} new teams");
            db()->exec($check ? 'ROLLBACK' : 'COMMIT');
        } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
        out(['rows' => $res, 'sum' => $sum]);

    case 'user_invite':   // also the way to reset a forgotten password
        $u = row('SELECT * FROM users WHERE id = ? AND active = 1', [(int)($in['id'] ?? 0)]);
        if (!$u) bad('Turn this login on first.');
        $link = make_invite($u['id']);
        $sent = !empty($in['send']) && send_invite($u, $link);
        note($me, "Made a login link for {$u['name']}");
        out(['link' => $link, 'sent' => $sent]);

    case 'hours':
        $sid = (int)($in['season'] ?? 0); $w = empty($in['week']) ? '' : week_of(date_in($in['week']));
        $custom = $w !== '' && val('SELECT 1 FROM custom_weeks WHERE season_id = ? AND week = ?', [$sid, $w]);
        out(['gyms' => courts(), 'week' => $w, 'custom' => (bool)$custom, 'custom_weeks' => array_column(rows('SELECT week FROM custom_weeks WHERE season_id = ? ORDER BY week', [$sid]), 'week'),
            'hours' => rows('SELECT court_id court, dow, start, end FROM hours WHERE season_id = ? AND week = ? ORDER BY dow, start, court_id', [$sid, $custom ? $w : ''])]);
    case 'hours_save':   // reset = drop the one-week change and go back to the normal week
        $sid = (int)($in['season'] ?? 0); $w = empty($in['week']) ? '' : week_of(date_in($in['week']));
        if (!row('SELECT 1 FROM seasons WHERE id = ?', [$sid])) bad('Pick a season.');
        $reset = !empty($in['reset']); if ($reset && $w === '') bad('Pick a week.');
        $list = $reset ? [] : clean_ranges($in['hours'] ?? null);
        locked(function () use ($me, $sid, $w, $list, $reset) {
            q('DELETE FROM hours WHERE season_id = ? AND week = ?', [$sid, $w]);
            q('DELETE FROM custom_weeks WHERE season_id = ? AND week = ?', [$sid, $w]);
            if ($w !== '' && !$reset) q('INSERT INTO custom_weeks VALUES(?,?)', [$sid, $w]);
            foreach ($list as $r) q('INSERT INTO hours(season_id, week, court_id, dow, start, end) VALUES(?,?,?,?,?,?)', array_merge([$sid, $w], $r));
            note($me, $w === '' ? 'Changed the normal free hours' : ($reset ? 'Put back the normal hours for the week of ' : 'Changed the free hours for the week of ') . nice_date($w));
        });
        // Practices already booked stay booked; list the ones now outside the free hours.
        $out = [];
        foreach (bookings_on(date('Y-m-d'), '9999-12-31') as $b) {
            if ((int)val('SELECT season_id FROM teams WHERE id = ?', [$b['team_id']]) !== $sid || ($w !== '' && week_of($b['date']) !== $w)) continue;
            $in1 = false;
            foreach (free_hours($sid, $b['court_id'], $b['date']) as $f) if ($f['start'] <= $b['start'] && $f['end'] >= $b['end']) $in1 = true;
            if (!$in1) $out[] = describe($b);
        }
        out(['outside' => $out]);

    case 'blocks':
        out(['blocks' => blocks_on(date('Y-m-d'), '9999-12-31')]);
    case 'block_add':
        $v = (int)($in['venue'] ?? 0); $c = (int)($in['court'] ?? 0);
        if (!row('SELECT 1 FROM venues WHERE id = ?', [$v])) bad('Pick a gym.');
        if ($c && !row('SELECT 1 FROM courts WHERE id = ? AND venue_id = ?', [$c, $v])) bad('That court is not in that gym.');
        $d = date_in($in['date'] ?? null); $until = empty($in['until']) ? $d : date_in($in['until'], 'The last date');
        $s = minutes_in($in['start'] ?? null); $e = minutes_in($in['end'] ?? null); $why = text_in($in['reason'] ?? '', 80);
        if ($e <= $s) bad('The end time must be after the start time.');
        if ($until < $d) bad('The last date must be after the first date.');
        if ($until > add_days($d, 366)) bad('Repeat for at most one year.');
        $step = ($in['repeat'] ?? '') === 'daily' ? 1 : 7;
        $hit = locked(function () use ($me, $in, $v, $c, $d, $until, $s, $e, $why, $step) {
            $dates = []; for ($x = $d; $x <= $until; $x = add_days($x, $step)) $dates[] = $x;
            $hit = [];
            foreach (bookings_on($d, $until) as $b) {
                $cv = (int)val('SELECT venue_id FROM courts WHERE id = ?', [$b['court_id']]);
                if (in_array($b['date'], $dates, true) && $cv === $v && (!$c || $c === (int)$b['court_id']) && $b['start'] < $e && $b['end'] > $s) $hit[] = $b;
            }
            if ($hit && empty($in['confirm'])) bad('Practices are already booked then.', ['conflicts' => array_map('describe', $hit)]);
            foreach ($hit as $b) { q('DELETE FROM bookings WHERE id = ?', [$b['id']]); note($me, 'Cancelled ' . describe($b) . ' for a closed court'); }
            $series = bin2hex(random_bytes(6));
            foreach ($dates as $x) q('INSERT INTO blocks(venue_id, court_id, kind, reason, date, start, end, series) VALUES(?,?,?,?,?,?,?,?)', [$v, $c ?: null, 'closed', $why, $x, $s, $e, $series]);
            return $hit;
        });
        foreach ($hit as $b) tell_practice('cancelled', $b, $me, null, 'Reason: ' . ($why ?: 'Court closed'));
        out(['cancelled' => count($hit)]);
    case 'block_delete':
        $b = row('SELECT * FROM blocks WHERE id = ?', [(int)($in['id'] ?? 0)]);
        if ($b) {
            !empty($in['series']) ? q('DELETE FROM blocks WHERE series = ? AND date >= ?', [$b['series'], $b['date']]) : q('DELETE FROM blocks WHERE id = ?', [$b['id']]);
            note($me, 'Removed the closure on ' . date('D M j', strtotime($b['date'])) . ' at ' . val('SELECT name FROM venues WHERE id = ?', [$b['venue_id']]) . (!empty($in['series']) ? ' and all later ones' : ''));
        }
        out([]);

    case 'rules_save':
        $r = [];
        foreach (['practice_minutes' => [15, 240], 'window_days' => [1, 120], 'open_time' => [0, 1439], 'per_week' => [1, 7], 'public_page' => [0, 1], 'mail_coaches' => [0, 1], 'mail_admins' => [0, 1]] as $k => $lim) {
            $x = $in[$k] ?? (strpos($k, 'mail_') === 0 ? setting($k) : null);
            if (!is_int($x) || $x < $lim[0] || $x > $lim[1]) bad("Check the rules: one of the numbers must be between {$lim[0]} and {$lim[1]}.");
            $r[$k] = $x;
        }
        foreach ($r as $k => $x) q('INSERT OR REPLACE INTO settings VALUES(?,?)', [$k, $x]);
        note($me, 'Changed the booking rules');
        out([]);
    case 'mail_test':
        if (!mail_on()) bad('Email is not set up on this site yet.');
        check_fails('mailtest', 10, 'Too many test emails. Please wait 15 minutes.'); add_fail('mailtest');
        if (!send_mail($me['email'], 'Test email from Dwarf Giraffe practices', "This is a test. Practice emails are working.")) bad('The email service did not accept the test. Check resend_key and mail_from in dg-config.php, and that the domain is verified in Resend.');
        out(['to' => $me['email']]);
    case 'venue_save':
        $n = text_in($in['name'] ?? '', 60, 'Gym name'); $sp = array_values(array_intersect(array_keys(DGP_SPORTS), (array)($in['sports'] ?? [])));
        if (!$sp) bad('Pick at least one sport for this gym.');
        $list = $in['courts'] ?? null; $new = []; $seen = [];   // [{id, name}], the gym's whole list; id 0 = a new court
        if (!is_array($list) || !$list) bad('A gym needs at least one court.');
        if (count($list) > 12) bad('A gym can have at most 12 courts.');
        foreach ($list as $x) {
            $c = text_in($x['name'] ?? '', 30, 'Court name'); $key = mb_strtolower($c);
            if (isset($seen[$key])) bad("Two courts are called $c. Give each court its own name.");
            $seen[$key] = 1; $new[] = [(int)($x['id'] ?? 0), $c];
        }
        $id = (int)($in['id'] ?? 0);
        locked(function () use ($me, $in, $n, $sp, $new, &$id) {
            foreach (rows('SELECT id, name FROM venues') as $v) if ((int)$v['id'] !== $id && mb_strtolower($v['name']) === mb_strtolower($n)) bad("There is already a gym called $n.");
            $old = $id ? row('SELECT * FROM venues WHERE id = ?', [$id]) : null;
            if ($id && !$old) bad('That gym is no longer here.');
            $address = isset($in['address']) ? text_in($in['address'], 120) : ($old['address'] ?? '');
            if ($old) q('UPDATE venues SET name = ?, sports = ?, address = ? WHERE id = ?', [$n, implode(',', $sp), $address, $id]);
            else { q('INSERT INTO venues(name, sports, address) VALUES(?,?,?)', [$n, implode(',', $sp), $address]); $id = (int)db()->lastInsertId(); }
            $keep = array_column($new, 0);
            foreach (rows('SELECT id, name FROM courts WHERE venue_id = ?', [$id]) as $c) {
                if (in_array((int)$c['id'], $keep, true)) continue;
                if (row('SELECT 1 FROM bookings WHERE court_id = ?', [$c['id']])) bad("{$c['name']} has practices on the schedule, so it cannot be removed. To stop new ones, take away its free hours.");
                q('DELETE FROM courts WHERE id = ?', [$c['id']]);   // its free hours and closures go with it
            }
            foreach ($new as list($cid, $name)) {
                if (!$cid) q('INSERT INTO courts(venue_id, name) VALUES(?,?)', [$id, $name]);
                elseif (!row('SELECT 1 FROM courts WHERE id = ? AND venue_id = ?', [$cid, $id])) bad('That court is no longer here. Please reload the page.');
                else q('UPDATE courts SET name = ? WHERE id = ?', [$name, $cid]);
            }
            note($me, $old ? "Changed gym $n" : "Added gym $n with " . count($new) . (count($new) === 1 ? ' court' : ' courts'));
        });
        out(['id' => $id]);
    case 'venue_delete':   // only a gym that never had a practice, so no practice history is lost
        locked(function () use ($me, $in) {
            $v = row('SELECT * FROM venues WHERE id = ?', [(int)($in['id'] ?? 0)]);
            if (!$v) bad('That gym is already gone.');
            if (row('SELECT 1 FROM bookings b JOIN courts c ON c.id = b.court_id WHERE c.venue_id = ?', [$v['id']])) bad("{$v['name']} has practices on the schedule, so it cannot be deleted. To stop new ones, take away its free hours.");
            if ((int)val('SELECT COUNT(*) FROM venues') < 2) bad('This is the only gym. Add another one before you delete it.');
            q('DELETE FROM venues WHERE id = ?', [$v['id']]);
            note($me, "Deleted gym {$v['name']}");
        });
        out([]);
    }
    bad('Not found.');
} catch (DgpError $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()] + $e->extra, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('practices: ' . $e->getMessage());
    echo json_encode(['ok' => false, 'error' => 'Something went wrong on the server. Please try again.']);
}
