// Coach booking and admin portal. api.php checks every rule again; this page only shows them.
let S = null, A = null;                  // S: signed-in user, teams, courts, rules. A: admin lists.
let tab = 'schedule', date, teamId = '', seasonId = '', moving = null, hoursWeek = '';
let view = 'grid';   // coaches start here every visit: 'simple' (open times by day) or 'grid' (all courts)
const app = $('app'), dlg = $('dlg');
const isAdmin = () => S.user.role === 'admin';
const say = (text, kind) => { $('note').replaceChildren(text ? h('div.msg' + (kind ? '.' + kind : ''), {}, text) : ''); if (text) scrollTo({ top: 0, behavior: 'smooth' }); };
const field = (label, el) => h('label', {}, label, el);
const input = (value, props) => h('input', { value: value ?? '', ...props });
const select = (opts, value, props) => h('select', props, opts.map(([v, t]) => h('option', { value: v, selected: String(v) === String(value ?? '') }, t)));
const tag = sport => h('span.tag.' + sport, {}, S.sports[sport]);
const times = (value, props) => { const t = new Set([value]); for (let m = 360; m <= 1410; m += 30) t.add(m); return select([...t].filter(x => x !== undefined).sort((a, b) => a - b).map(m => [m, clock(m)]), value, props); };

// Runs a save, showing any problem beside the button and blocking double clicks.
function go(label, fn, cls = '') {
  const b = h('button.btn' + cls, { type: 'button', onclick: async () => {
    b.disabled = true;
    try { await fn(); } catch (e) {
      if (e.signin) { dlg.close(); await start(); return; }
      const where = b.closest('dialog,.box') || app; where.querySelector('.msg.err.here')?.remove();
      const m = h('div.msg.err.here', { role: 'alert' }, e.message || String(e));
      const sheet = b.closest('.sheet');
      if (sheet) sheet.firstChild.after(m); else (b.closest('.row') || b).before(m);
      m.scrollIntoView({ block: 'center' });
    } finally { b.disabled = false; }
  } }, label);
  return b;
}
function open(title, ...body) { dlg.replaceChildren(h('div', {}, h('h2', {}, title), body)); if (!dlg.open) dlg.showModal(); }
const closeBtn = (t = 'Close') => h('button.btn', { type: 'button', onclick: () => dlg.close() }, t);
// Every form opens as a page of its own through here: Save at the top, and again in a bar that stays at the bottom of the screen.
function form(title, label, save, ...fields) {
  const bar = () => h('div.row', {}, go(label, save, '.main'), h('button.btn', { type: 'button', onclick: () => { say(''); draw(); } }, 'Cancel'));
  const foot = bar(); foot.classList.add('foot');
  say(''); app.replaceChildren(h('div.box.sheet', {}, h('div.row.bar', {}, h('h1', { style: 'margin:0' }, title), bar()), fields, foot));
  scrollTo(0, 0); app.querySelector('.sheet input,.sheet select')?.focus();
}
// "Boys Minors" beside a team name, unless the name already says it.
// Who has a court: the coach, unless the team is named after them, and the division.
const whoList = b => [...(b.coaches || '').split('\n').filter(n => n && !b.team.toLowerCase().includes(n.toLowerCase())), divOf(b)].filter(Boolean);
const whoOf = b => whoList(b).join(', ');
const divOf = x => x.division && !x.team?.toLowerCase().includes(x.division.toLowerCase()) ? x.division : '';
// On an edit page: a Delete button in both bars.
function addDelete(fn) { app.querySelectorAll('.sheet>.bar>.row,.sheet>.foot').forEach(b => b.append(h('button.btn.danger', { type: 'button', onclick: fn }, 'Delete'))); }
// The page that says what a delete will do, before anything happens.
function askDelete(title, label, run, ...what) {
  form(title, label, run, what, h('p', { style: 'margin:.8rem 0' }, h('b', {}, 'This cannot be undone.')));
  app.querySelector('.sheet').classList.add('del'); if (!app.querySelector('.sheet input')) app.querySelector('.sheet .btn:not(.main)').focus();
}
const upcoming = list => { const n = list.reduce((a, t) => a + +t.upcoming, 0); return n ? plural(n, 'upcoming practice') : ''; };
function confirmBox(title, text, label, fn) { open(title, h('p', { style: 'margin-bottom:1rem' }, text), h('div.row', {}, go(label, async () => { await fn(); dlg.close(); }, '.main'), closeBtn('Go back'))); }

/* ---------- sign-in ---------- */
async function start() {
  const inv = /^#invite=([0-9a-f]+)$/.exec(location.hash);
  if (inv) return invite(inv[1]);
  S = await api('me');
  $('out').hidden = !S.user;
  if (!S.user) return signIn();
  active(true);
  date = date || S.today;
  if (!S.teams.some(t => t.id == teamId)) teamId = isAdmin() ? '' : (S.teams[0]?.id ?? '');
  if (isAdmin()) await loadAdmin();
  draw();
}
async function loadAdmin() {
  A = await api('admin');
  if (!A.seasons.some(s => s.id == seasonId)) seasonId = (A.seasons.find(s => s.start <= S.today && s.end >= S.today) || A.seasons.filter(s => s.end >= S.today).pop() || A.seasons[0])?.id ?? '';
}
function signIn() {
  const em = input('', { type: 'email', autocomplete: 'username' }), pw = input('', { type: 'password', autocomplete: 'current-password' });
  const b = go('Sign in', async () => { await api('login', { email: em.value, password: pw.value }); say(''); await start(); }, '.main');
  pw.onkeydown = e => { if (e.key === 'Enter') b.click(); };
  app.replaceChildren(h('div.box.narrow', {}, h('h1', {}, 'Coach and admin sign-in'), h('p.sub', { style: 'margin-bottom:1rem' }, 'Coaches are invited by the league.'),
    field('Email', em), field('Password', pw), h('div.row', {}, b, h('button.plain', { type: 'button', onclick: () => forgot(em.value) }, 'Forgot password?'))),
    S?.setup ? h('p.narrow', { style: 'text-align:center' }, h('button.plain', { onclick: setup }, 'League admin: first-time setup')) : '');
}
function forgot(typed) {
  if (!S?.mail) { say(''); return app.replaceChildren(h('div.box.narrow', {}, h('h1', {}, 'Forgot password?'), h('p', { style: 'margin-bottom:1rem' }, 'Ask the league to send you a new link. An admin can make one in the Coaches tab with Get password link.'), h('div.row', {}, h('button.btn', { type: 'button', onclick: signIn }, 'Back to sign-in')))); }
  const em = input(typed, { type: 'email', autocomplete: 'username' }), back = h('button.btn', { type: 'button', onclick: () => { say(''); signIn(); } }, 'Back to sign-in');
  const b = go('Email me a link', async () => {
    await api('forgot', { email: em.value });
    app.replaceChildren(h('div.box.narrow', {}, h('h1', {}, 'Check your email'), h('p', { style: 'margin-bottom:.8rem' }, 'If ', h('b', {}, em.value.trim()), ' has a login, a link to choose a new password is on its way. It works once and expires in 1 hour.'),
      h('p', { style: 'margin-bottom:1rem' }, h('b', {}, 'Nothing after 10 minutes? '), 'Look in your spam folder. If it is not there, ask the league to send you a link. An admin can do that from the Coaches tab.'), h('div.row', {}, back)));
  }, '.main');
  em.onkeydown = e => { if (e.key === 'Enter') b.click(); };
  say(''); app.replaceChildren(h('div.box.narrow', {}, h('h1', {}, 'Forgot password?'), h('p.sub', { style: 'margin-bottom:1rem' }, 'Enter the email you sign in with. We will send you a link to choose a new password.'), field('Email', em), h('div.row', {}, b, back)));
  em.focus();
}
function setup() {
  const sp = input('', { type: 'password', autocomplete: 'off' }), n = input('', { autocomplete: 'name' }), em = input('', { type: 'email', autocomplete: 'username' }), pw = input('', { type: 'password', autocomplete: 'new-password' });
  app.replaceChildren(h('div.box.narrow', {}, h('h1', {}, 'Admin setup'), h('p.sub', { style: 'margin-bottom:1rem' }, 'This makes your own admin login. You only need the website admin password this once.'),
    field('Website admin password', sp), field('Your name', n), field('Your email', em), field('Choose a new password (10 characters or more)', pw),
    h('div.row', {}, go('Create my login', async () => { await api('setup', { site_password: sp.value, name: n.value, email: em.value, password: pw.value }); await start(); }, '.main'), h('button.btn', { onclick: signIn }, 'Back'))));
}
async function invite(token) {
  const leave = () => history.replaceState(null, '', location.pathname);
  try {
    const u = await api('invite_info', { token });
    const pw = input('', { type: 'password', autocomplete: 'new-password' });
    app.replaceChildren(h('div.box.narrow', {}, h('h1', {}, u.reset ? 'Choose a new password' : 'Welcome, ' + u.name), h('p.sub', { style: 'margin-bottom:1rem' }, (u.reset ? '' : 'Choose a password. ') + 'You will sign in with ' + u.email + '.'),
      input(u.email, { type: 'email', autocomplete: 'username', hidden: true }), field('Password (10 characters or more)', pw),
      h('div.row', {}, go('Save and continue', async () => { await api('invite_accept', { token, password: pw.value }); leave(); await start(); }, '.main'))));
  } catch (e) { leave(); await start(); say(e.message, 'err'); }
}
async function signOut(why) {
  await api('logout').catch(() => {});
  S = null; dlg.close(); idle.close(); teamId = ''; tab = 'schedule'; moving = null; say(''); $('out').hidden = true;
  await start().catch(signIn);
  if (why) say(why);
}
$('out').onclick = () => signOut();

/* ---------- sign out when idle ---------- */
// The server ends the sign-in too (current_user in lib.php). Tabs share the last activity, so one busy tab keeps the others in.
const idle = $('idle'), WARN = 60;
let pinged = 0;
function active(sure) {
  if (!S?.user || (idle.open && !sure)) return;
  const now = Date.now(); localStorage.setItem('dgp-seen', now);
  if (sure === true) { pinged = now; return; }
  if (now - pinged > 60000) { pinged = now; api('ping').catch(e => { if (e.signin) signOut('You were signed out. Please sign in again.'); }); }
}
for (const e of ['pointerdown', 'keydown', 'wheel', 'touchmove']) addEventListener(e, () => active(), { passive: true, capture: true });
function stay() { pinged = 0; idle.close(); active(); }
idle.addEventListener('cancel', e => { e.preventDefault(); stay(); });
function checkIdle() {
  if (!S?.user) return;
  const left = Math.ceil(S.idle - (Date.now() - Number(localStorage.getItem('dgp-seen'))) / 1000);
  if (left <= 0) return signOut(`You were signed out because nothing happened for ${S.idle / 60} minutes.`);
  if (left > WARN) { if (idle.open) idle.close(); return; }
  if (!idle.open) {
    idle.replaceChildren(h('div', {}, h('h2', { id: 'idle-t' }, 'Are you still there?'), h('p', { style: 'margin-bottom:1rem' }, 'You will be signed out in ', h('b', { id: 'idle-n' }), '. Anything you have not saved will be lost.'),
      h('div.row', {}, h('button.btn.main', { type: 'button', onclick: stay }, 'Stay signed in'), h('button.btn', { type: 'button', onclick: () => signOut() }, 'Sign out'))));
    idle.showModal();
  }
  $('idle-n').textContent = left + (left === 1 ? ' second' : ' seconds');
}
setInterval(checkIdle, 1000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) checkIdle(); });
addEventListener('hashchange', () => { if (location.hash.startsWith('#invite=')) start(); });

/* ---------- layout ---------- */
const TABS = { schedule: ['Schedule', schedule], quick: ['Quick Book', quick], mine: ['My practices', mine] };
const ADMIN = { seasons: ['Seasons', seasons], teams: ['Teams', teams], people: ['Coaches', people], hours: ['Free hours', hours], blocks: ['Closures', blocks], rules: ['Rules', rules], log: ['Activity', activity] };
async function draw() {
  if (!isAdmin() && !S.teams.length) { moving = null; return app.replaceChildren(h('div.narrow', {}, noTeam())); }   // no booking screens at all
  const all = isAdmin() ? { ...TABS, mine: ['All practices', mine], ...ADMIN } : TABS, now = tab, box = h('div');
  app.replaceChildren(h('nav.tabs', { 'aria-label': 'Sections' }, Object.entries(all).map(([k, [t]]) => h('button', { 'aria-current': k === tab ? 'page' : null, onclick: () => { tab = k; say(''); draw(); } }, t))), box);
  app.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  try {
    const body = await all[tab][1]();
    if (tab === now) box.replaceChildren(...[body].flat(9).filter(Boolean));
    const on = box.querySelector('.strip .on'); if (on) on.parentNode.scrollLeft = on.offsetLeft - on.parentNode.offsetLeft - 80;
  }
  catch (e) { if (e.signin) return start(); box.replaceChildren(h('div.msg.err', {}, e.message)); }
}
const teamLabel = t => t.name + (t.division && !t.name.toLowerCase().includes(t.division.toLowerCase()) ? ' (' + t.division + ')' : '');
const noTeam = () => isAdmin() ? h('div.msg', {}, 'There is no team in a current season. Add a season and a team first, using the tabs above.')
  : h('div.box', { style: 'text-align:center;padding:1.6rem 1.2rem' }, h('h1', { style: 'margin-top:0' }, 'You’re not coaching a team right now'),
    h('p', { style: 'margin-bottom:.8rem' }, S.ended ? 'The ' + S.ended.replace(/ season$/i, '') + ' season has ended. Thank you for coaching!' : 'You haven’t been added to a team yet.'),
    h('p.muted', {}, 'Once the league adds you to a team, you can book practices here. If you should be on one now, please contact the league.'));

/* ---------- schedule ---------- */
const viewPick = () => h('div.row', { role: 'group', 'aria-label': 'View' }, [['grid', 'All courts'], ['simple', 'Open times']].map(([k, t]) => h('button.btn' + (view === k ? '.main' : ''), { 'aria-pressed': String(view === k), onclick: () => { view = k; draw(); } }, t)));
const moveBar = () => moving && h('div.msg.move', {}, h('div.row.bar', { style: 'margin:0' }, h('span', {}, 'Moving ', h('b', {}, moving.team), ' from ' + niceDate(moving.date) + ', ' + clock(moving.start) + '. Pick the new time.'), h('button.btn.small', { onclick: () => { moving = null; draw(); } }, 'Stop moving')));
// Phone-first view: tap a day, then tap a court.
// The weekly rule, from the Rules tab, so coaches are reminded before they pick a time.
const ruleLine = () => { const n = S.rules.per_week, w = S.rules.window_days, ahead = w % 7 ? w + (w === 1 ? ' day' : ' days') : w / 7 + (w === 7 ? ' week' : ' weeks');
  return h('div.msg', {}, h('b', {}, 'Reminder: '), `Each team gets ${n} practice${n > 1 ? 's' : ''} a week, Monday to Sunday. You can book up to ${ahead} ahead.`); };
async function openTimes() {
  const r = await api('openings', { team: teamId, move: moving?.id }), team = S.teams.find(t => t.id == teamId);
  let day = r.days.find(d => d.date === date) || r.days[0];
  if ((!day.open.length || day.used) && !openTimes.touched) day = r.days.find(d => d.open.length && !d.used) || day;
  date = day.date;
  const mine = r.booked.filter(b => b.team_id == teamId), taken = r.booked.filter(b => b.date === date);
  const wk = mine.find(b => mondayOf(b.date) === mondayOf(date)), startsAt = [...new Set([...day.open, ...taken].map(o => +o.start))].sort((a, b) => a - b);
  return [ruleLine(), moveBar(),
    h('div.row.end.bar', {}, S.teams.length > 1 ? field('Team', select(S.teams.map(t => [t.id, teamLabel(t)]), teamId, { disabled: !!moving, onchange: e => { teamId = e.target.value; draw(); } })) : h('b', {}, teamLabel(team), ' ', tag(team.sport)), viewPick()),
    h('div.strip', {}, r.days.map(d => h('button' + (d === day ? '.on' : ''), { 'aria-pressed': String(d === day), onclick: () => { date = d.date; openTimes.touched = true; draw(); } },
      h('span', {}, d.date === S.today ? 'Today' : toDate(d.date).toLocaleDateString('en-US', { weekday: 'short' })), h('b', {}, String(toDate(d.date).getDate())), h('small', {}, mine.some(b => b.date === d.date) ? 'Yours' : d.open.length ? d.open.length + ' open' : d.used && !d.swap?.length ? 'Booked' : 'None')))),
    h('h2', {}, niceDate(date, true)),
    wk && !moving && h('div.msg.good', {}, h('b', {}, 'Your practice this week: '), `${niceDate(wk.date)}, ${span(wk.start, wk.end)}, ${wk.venue}, ${wk.court}.` + (day.swap?.length && day.open.length ? ' To move it, pick a new time below.' : ''), h('div.row', { style: 'margin-top:.5rem' }, h('button.btn.small', { onclick: () => startMove(wk) }, 'Move'), h('button.btn.small.danger', { onclick: () => askCancel(wk) }, 'Cancel practice'))),
    !day.open.length && !wk && h('div.msg', {}, 'No open times this day. Try a day with a number under it.'),
    startsAt.length > 0 && gymKey(courtsFor(team)),
    startsAt.map(s => h('div.box', {}, h('b', { style: 'font-size:1.05rem' }, span(s, s + S.rules.practice_minutes)), h('div.picks', {}, S.courts.flatMap(c => [   // always in court order, open or booked
      ...day.open.filter(o => o.start === s && o.court == c.id).map(() => h('button.pick.' + gymClass(c.venue_id), { onclick: () => reserve({ date, court: c, start: s, swap: day.swap }) }, h('b', {}, c.venue), h('span', {}, c.name))),
      ...taken.filter(b => b.start == s && b.court_id == c.id).map(b => h('button.pick.taken.' + gymClass(c.venue_id), { 'aria-label': `Booked, ${c.venue} ${c.name}, ${b.team}, ${whoOf(b)}${+b.extra ? ', extra practice' : ''}`, onclick: () => details(b) },
        h('b', {}, c.venue), h('span', {}, c.name + (b.team_id == teamId ? ' (yours)' : '')), h('span.who', {}, b.team), whoList(b).map(x => h('span', {}, x)), extraTag(b)))])))),
    date === S.today && h('p.muted', { style: 'margin-top:.6rem' }, STARTED)];
}
async function schedule() {
  if (isAdmin() ? !A.seasons.length : !S.teams.length) return noTeam();
  if (!isAdmin() && view === 'simple') return openTimes();
  const team = S.teams.find(t => t.id == teamId);
  const d = await api('day', { date, team: isAdmin() ? undefined : teamId, season: seasonId });
  const who = isAdmin()
    ? field('Season', select(A.seasons.map(s => [s.id, s.name]), seasonId, { onchange: e => { seasonId = e.target.value; draw(); } }))
    : field('Team', select(S.teams.map(t => [t.id, teamLabel(t)]), teamId, { disabled: !!moving, onchange: e => { teamId = e.target.value; draw(); } }));
  const used = team && !moving && d.week_used >= S.rules.per_week, late = date > d.last_open;
  const info = !d.in_season ? 'This date is outside the season.'
    : isAdmin() ? 'Pick an open time to book a team. To use any other time, choose Add a practice.'
    : late ? 'This day is not open yet. You can book ' + S.rules.window_days + ' days ahead, starting at ' + clock(S.rules.open_time) + '.'
    : used ? d.swap.length ? team.name + ' already has a practice this week: ' + d.swap.map(b => niceDate(b.date) + ', ' + clock(b.start)).join(' and ') + '. To move it, pick an open time.'
    : team.name + ' already had its practice this week.'
    : 'Pick an open time to reserve it.';
  const shown = d.bookings.filter(b => courtsFor(team).some(c => c.id == b.court_id)).length;
  const canBook = d.in_season && (isAdmin() || (!late && (!used || d.swap.length > 0)));
  return [
    !isAdmin() && ruleLine(), moveBar(),
    h('div.row.end.bar', {}, who,
      h('div.row.end', {},
        h('button.btn', { 'aria-label': 'Previous day', onclick: () => { date = addDays(date, -1); draw(); } }, '‹'),
        field('Date', input(date, { type: 'date', onchange: e => { if (e.target.value) { date = e.target.value; draw(); } } })),
        h('button.btn', { 'aria-label': 'Next day', onclick: () => { date = addDays(date, 1); draw(); } }, '›')),
      isAdmin() ? h('button.btn', { onclick: () => reserve({ date }) }, 'Add a practice') : viewPick()),
    h('h2', { style: 'margin-top:0' }, niceDate(date, true)), h('p.sub', { style: 'margin-bottom:.8rem' }, info),
    gymKey(courtsFor(team), shown > 0 && [h('span.muted', {}, 'Booked:'), [...new Set(courtsFor(team).flatMap(c => c.sports.split(',')))].map(tag)]),
    grid(d, team, canBook),
    !isAdmin() && date === S.today && h('p.muted', { style: 'margin-top:.6rem' }, STARTED),
    h('p.muted', { style: 'margin-top:.6rem' }, shown + (shown === 1 ? ' practice' : ' practices') + ' this day')];
}
const STARTED = 'Times that have already started can’t be booked.';
// Only the courts this team's sport can use, as ticked for each gym.
function courtsFor(team) {
  const sport = (team || S.teams.find(t => t.id == moving?.team_id))?.sport;
  return S.courts.filter(c => !sport || c.sports.split(',').includes(sport));
}
function grid(d, team, canBook) {
  const courts = courtsFor(team);
  const seen = x => courts.some(c => x.court_id ? c.id == x.court_id : c.venue_id == x.venue_id);
  const all = [...d.bookings.filter(seen), ...d.blocks.filter(seen), ...courts.flatMap(c => d.courts[c.id].free)];
  if (!all.length) return h('div.msg', {}, 'All courts are closed this day.');
  const top = Math.floor(Math.max(0, Math.min(...all.map(x => x.start)) - 30) / 30) * 30, end = Math.min(1440, Math.ceil((Math.max(...all.map(x => x.end)) + 30) / 30) * 30);
  const px = 38 / 30, height = (end - top) * px, at = (a, b) => `top:${(a - top) * px}px;height:${(b - a) * px}px`;
  const hit = (list, a, b) => list.some(x => x.start < b && x.end > a);
  const len = S.rules.practice_minutes;
  const rowsT = []; for (let m = top; m < end; m += 30) rowsT.push(h('span', { style: `top:${(m - top) * px}px` }, clock(m)));
  return h('div.day', { style: `grid-template-columns:52px repeat(${courts.length},minmax(66px,1fr))` }, h('div.head', { style: 'border-left:0' }), courts.map(c => h('div.head.' + gymClass(c.venue_id), {}, c.venue, h('br'), c.name)),
    h('div.times', { style: `height:${height}px` }, rowsT), courts.map(c => {
    const free = d.courts[c.id].free, bk = d.bookings.filter(b => b.court_id == c.id), bl = d.blocks.filter(b => b.venue_id == c.venue_id && (!b.court_id || b.court_id == c.id));
    const col = h('div.col', { style: `height:${height}px` });
    for (let m = top; m < end; m += 30) if (!hit(free, m, m + 30) && !hit(bk, m, m + 30) && !hit(bl, m, m + 30)) col.append(h('div.shut', { style: at(m, m + 30) }, 'Closed'));
    free.forEach(f => col.append(h('div.free', { style: at(f.start, f.end) })));
    d.courts[c.id].slots.forEach(s => {
      if (hit(bk, s, s + len) || hit(bl, s, s + len)) return;
      const ok = canBook && (isAdmin() || s > d.now);
      col.append(ok ? h('button.slot.' + gymClass(c.venue_id), { style: at(s, s + len), 'aria-label': `Open, ${c.venue} ${c.name}, ${span(s, s + len)}`, onclick: () => reserve({ date, court: c, start: s, swap: moving ? null : d.swap }) }, 'Open')
        : h('div.slot.off' + (s <= d.now ? '.gone' : ''), { style: at(s, s + len) }, s > d.now ? 'Open' : s + len > d.now ? 'Started' : 'Past'));
    });
    bl.forEach(b => col.append(h('div.block', { style: at(Math.max(b.start, top), Math.min(b.end, end)) }, h('b', {}, 'Closed'), b.reason)));
    bk.forEach(b => { const kids = [h('span', {}, span(b.start, b.end)), h('b', {}, b.team), whoList(b).map(x => h('div' + (+b.extra && x !== divOf(b) ? '.wide' : ''), {}, x, x === divOf(b) ? [' ', extraTag(b, 'Extra')] : null)), !divOf(b) && extraTag(b, 'Extra')];
      col.append(h('button.bk.' + b.sport, { style: at(b.start, b.end), onclick: () => details(b) }, kids)); });
    return col;
  }));
}
// The reserve form. With no court and time (admin only) it asks for them.
// Asked instead of the reserve form when the team has no practices left that week.
function askMove(list, d, court, start) {
  const max = S.rules.per_week, at = b => `${niceDate(b.date)}, ${clock(b.start)}`;
  open('You already have a practice this week',
    h('p', { style: 'margin-bottom:.6rem' }, `${list[0].team} has a practice on ${list.map(b => `${at(b)} at ${b.venue}, ${b.court}`).join(' and ')}. Only ${max} practice${max > 1 ? 's' : ''} a week ${max > 1 ? 'are' : 'is'} allowed.`),
    h('p', { style: 'margin-bottom:1rem' }, h('b', {}, `Do you want to move ${list.length > 1 ? 'one' : 'it'} to ${niceDate(d)}, ${clock(start)} at ${court.venue}, ${court.name}?`)),
    h('div.row', {}, list.map(b => go(list.length > 1 ? 'Move ' + at(b) : 'Move it', () => moveTo(b, d, court, start), '.main')), closeBtn('Keep it')));
}
// The server names the rules an admin is about to go past; it books only after a yes, and Activity shows the override.
async function book(data) {
  try { return await api('book', data); } catch (e) {
    if (!e.over) throw e;
    const yes = await new Promise(done => {
      open('Go past the rules?', h('p', { style: 'margin-bottom:.6rem' }, e.over.join(' ')), h('p', { style: 'margin-bottom:1rem' }, 'Coaches can’t do this, but you can as an admin. It will be marked as an admin override in Activity' + (/already has/.test(e.over.join()) ? ', and the schedule will say “Extra practice”.' : '.')),
        h('div.row', {}, h('button.btn.main', { type: 'button', onclick: () => { done(true); dlg.close(); } }, data.move ? 'Move it anyway' : 'Book it anyway'), closeBtn('Go back')));
      dlg.addEventListener('close', () => done(false), { once: true });
    });
    if (!yes) throw new Error('Nothing was changed.');
    return api('book', { ...data, over: true });
  }
}
async function moveTo(b, d, court, start) {
  const r = await book({ move: b.id, court: +court.id, date: d, start, note: b.note });
  dlg.close(); moving = null; say('Moved: ' + r.text, 'good'); if (tab === 'quick') tab = 'mine'; await draw();
}
function reserve({ date: d, court, start, swap, team }) {
  if (moving) {
    const m = moving;
    if (!isAdmin() && S.rules.per_week === 1 && mondayOf(m.date) === mondayOf(d)) return askMove([m], d, court, start);
    return confirmBox('Move this practice?', `${m.team}: from ${niceDate(m.date)}, ${clock(m.start)} to ${niceDate(d)}, ${clock(start)} at ${court.venue}, ${court.name}.`, 'Move it', () => moveTo(m, d, court, start));
  }
  if (swap?.length) return askMove(swap, d, court, start);
  const list = isAdmin() ? S.teams.filter(t => t.season_id == seasonId) : S.teams.filter(t => t.id == teamId);
  const usable = court ? list.filter(t => court.sports.split(',').includes(t.sport)) : list;
  if (!usable.length) return open('No team to book', h('p', { style: 'margin-bottom:1rem' }, 'There is no team in this season that can use this court.'), closeBtn());
  const t = select([...(usable.length > 1 ? [['', 'Choose a team']] : []), ...usable.map(x => [x.id, teamLabel(x)])], team || (usable.length > 1 ? '' : usable[0].id)), note = input('', { maxlength: 200, placeholder: 'Optional. Other coaches can see it.' });
  const c = court ? null : select([]), fit = () => { const sp = usable.find(x => x.id == t.value)?.sport; c.replaceChildren(...S.courts.filter(x => !sp || x.sports.split(',').includes(sp)).map(x => h('option', { value: x.id }, x.venue + ', ' + x.name))); }; if (c) { t.onchange = fit; fit(); }
  const dt = court ? null : input(d, { type: 'date' }), st = court ? null : times(1080);
  form(court ? 'Book ' + court.venue + ', ' + court.name : 'Add a practice', isAdmin() ? 'Save practice' : 'Reserve', async () => {
    if (!t.value) throw new Error('Choose a team.');
    const r = await book({ team: +t.value, court: +(court ? court.id : c.value), date: court ? d : dt.value, start: court ? start : +st.value, note: note.value });
    if (tab === 'quick') tab = 'mine'; await draw(); say('Booked: ' + r.text, 'good');
  }, court && h('p', { style: 'margin-bottom:1rem' }, h('b', {}, niceDate(d, true)), h('br'), span(start, start + S.rules.practice_minutes)),
    !court && [field('Team', t), field('Court', c), field('Date', dt), field('Start time', st), h('p.muted', { style: 'margin-bottom:.8rem' }, 'As an admin you can book outside the free hours and go past the weekly limit. You are asked first, and it is marked in Activity. You cannot double-book a court.')],
    court && field('Team', t), field('Note', note),
    h('p.muted', { style: 'margin-bottom:.9rem' }, 'Practice is ' + S.rules.practice_minutes + ' minutes.' + (S.mail && S.rules.mail_coaches ? ' The team’s coaches get an email.' : '')));
}
function details(b) {
  const own = isAdmin() || S.teams.some(t => t.id == b.team_id);
  open(b.team, h('p', { style: 'margin-bottom:1rem' }, tag(b.sport), ' ', whoOf(b), ' ', extraTag(b), h('br'), niceDate(b.date, true), h('br'), span(b.start, b.end), h('br'), gymTag(b.venue_id, b.venue + ', ' + b.court), b.note && [h('br'), 'Note: ' + b.note]),
    h('div.row', {}, own && h('button.btn', { onclick: () => startMove(b) }, 'Move'), own && h('button.btn.danger', { onclick: () => askCancel(b) }, 'Cancel practice'), closeBtn()));
}
function startMove(b) { dlg.close(); moving = b; if (isAdmin()) seasonId = S.teams.find(t => t.id == b.team_id)?.season_id ?? seasonId; else teamId = b.team_id; date = b.date; tab = 'schedule'; say(''); draw(); }
const askCancel = b => confirmBox('Cancel this practice?', `${b.team}, ${niceDate(b.date)}, ${span(b.start, b.end)}. Someone else can then book the time. Remember to tell your team.`, 'Cancel practice', async () => { await api('cancel', { id: +b.id }); say('Practice cancelled.', 'good'); await draw(); });

async function mine() {
  const { bookings } = await api('mine');
  return [h('h2', { style: 'margin-top:0' }, isAdmin() ? 'All upcoming practices' : 'My upcoming practices'),
    bookings.length ? h('div.box', {}, bookings.map(b => h('div.item', {}, h('div', {}, h('b', {}, b.team), ' ', tag(b.sport), ' ', divOf(b), ' ', extraTag(b), h('div', {}, niceDate(b.date) + ', ' + span(b.start, b.end)), h('div.muted', {}, gymTag(b.venue_id, b.venue + ', ' + b.court), b.note && ' Note: ' + b.note)),
      h('div.row', {}, h('button.btn.small', { onclick: () => startMove(b) }, 'Move'), h('button.btn.small.danger', { onclick: () => askCancel(b) }, 'Cancel')))))
      : h('div.msg', {}, 'Nothing booked yet.')];
}
function quick() {
  const teams = S.teams.filter(x => x.season_end >= S.today);   // an admin also has the teams of seasons that are over
  if (!teams.length) return noTeam();
  const t = select(teams.map(x => [x.id, teamLabel(x)]), teamId), v = select([['0', 'Any gym']]), d = input(date < S.today ? S.today : date, { type: 'date', min: S.today }), tm = times(1080), res = h('div');
  const gyms = () => { const s = S.teams.find(x => x.id == t.value).sport, seen = new Map(S.courts.filter(c => c.sports.split(',').includes(s)).map(c => [c.venue_id, c.venue])); v.replaceChildren(...[...(seen.size > 1 ? [['0', 'Any gym']] : []), ...seen].map(([a, b]) => h('option', { value: a }, b))); res.replaceChildren(); };
  t.onchange = gyms; gyms();
  const line = o => h('div.item', {}, h('div', {}, h('b', {}, niceDate(o.date) + ', ' + span(o.start, o.end)), h('div', {}, gymTag(S.courts.find(c => c.id == o.court).venue_id, o.place))), h('button.btn.main.small', { onclick: () => {
    const x = S.teams.find(y => y.id == t.value); moving = null; if (isAdmin()) seasonId = x.season_id; teamId = isAdmin() ? '' : x.id;
    reserve({ date: o.date, court: S.courts.find(c => c.id == o.court), start: o.start, swap: o.swap, team: x.id }); } }, 'Book'));
  return [!isAdmin() && h('div.narrow', {}, ruleLine()), h('div.box.narrow', {}, h('h2', { style: 'margin-top:0' }, 'Quick Book'), field('Team', t), field('Which gym?', v), field('When?', d), field('Around what time?', tm),
    h('div.row', {}, go('Find open courts', async () => {
      res.replaceChildren(); const r = await api('find', { team: +t.value, venue: +v.value, date: d.value, near: +tm.value });
      res.replaceChildren(h('div.box', {}, r.same.length ? [h('h3', { style: 'margin-top:0' }, 'Open on ' + niceDate(d.value)), r.same.map(line), d.value === S.today && h('p.muted', { style: 'margin-top:.6rem' }, STARTED)] : [h('p', {}, r.why), r.next.length ? [h('h3', {}, 'Next open times'), r.next.map(line)] : null]));
    }, '.main'))), h('div.narrow', {}, res)];
}

/* ---------- admin ---------- */
const saved = async msg => { dlg.close(); S = await api('me'); await loadAdmin(); say(msg, 'good'); await draw(); };
function seasons() {
  const del = s => {
    const l = A.teams.filter(t => t.season_id == s.id), up = upcoming(l);
    askDelete('Delete ' + s.name + '?', 'Delete season', async () => { await api('season_delete', { id: s.id }); await saved('Season deleted.'); },
      h('p', {}, 'This deletes the season, its free hours, ' + (l.length ? plural(l.length, 'team') + ' and every practice in it' + (up ? ', including ' + up : '') : 'and everything in it') + '. Coaches stay on the Coaches tab.'));
  };
  const edit = s => {
    const n = input(s?.name, { placeholder: 'Spring 2027' }), a = input(s?.start, { type: 'date' }), b = input(s?.end, { type: 'date' });
    const cp = select([['', 'Start empty'], ...A.seasons.map(x => [x.id, x.name])]), ct = h('input', { type: 'checkbox' });
    form(s ? 'Edit season' : 'New season', 'Save season', async () => { await api('season_save', { id: s?.id, name: n.value, start: a.value, end: b.value, copy_from: +cp.value, copy_teams: ct.checked }).then(r => { if (!s) seasonId = r.id; }); await saved('Season saved.'); },
      field('Name', n), field('First day', a), field('Last day', b),
      !s && A.seasons.length > 0 && [field('Copy free hours from', cp), h('label.check', {}, ct, 'Copy its teams and coaches too')]);
    if (s) addDelete(() => del(s));
  };
  return [h('div.row.bar', {}, h('h2', { style: 'margin:0' }, 'Seasons'), h('button.btn.main', { onclick: () => edit() }, 'New season')),
    A.seasons.length ? h('div.box', {}, A.seasons.map(s => h('div.item', {}, h('div', {}, h('b', {}, s.name), h('div.muted', {}, niceDate(s.start) + ' to ' + niceDate(s.end) + ', ' + A.teams.filter(t => t.season_id == s.id).length + ' teams')),
      h('div.row', {}, h('button.btn.small', { onclick: () => edit(s) }, 'Edit'), h('button.btn.small.danger', { onclick: () => del(s) }, 'Delete')))))
      : h('div.msg', {}, 'Start here: make a season, set its free hours, add coaches, then add teams.')];
}
const seasonPick = () => field('Season', select(A.seasons.map(s => [s.id, s.name]), seasonId, { onchange: e => { seasonId = e.target.value; draw(); } }));
function teams() {
  if (!A.seasons.length) return h('div.msg', {}, 'Make a season first.');
  const del = t => {
    const up = upcoming([t]);
    askDelete('Delete ' + t.name + '?', 'Delete team', async () => { await api('team_delete', { id: t.id }); await saved('Team deleted.'); },
      h('p', {}, (up ? 'Its ' + up + (+t.upcoming === 1 ? ' is' : ' are') + ' cancelled, so other teams can book the time. ' : 'It has no upcoming practices. ') + 'Its past practices are deleted too. Its coaches stay on the Coaches tab.'));
  };
  const edit = t => {
    const n = input(t?.name), dv = divSelect(S.divisions, t ? [t] : [], '', S.sports, t && divKey(t), 'Choose a division');
    const boxes = A.users.filter(u => u.active || t?.coaches.includes(+u.id)).map(u => [u, h('input', { type: 'checkbox', checked: !!t?.coaches.includes(+u.id) })]);
    form(t ? 'Edit team' : 'New team', 'Save team', async () => {
      if (!n.value.trim()) throw new Error('Give the team a name.');
      if (!dv.value) throw new Error('Choose a division.');
      const [sport, division] = dv.value.split(/\|(.*)/s);
      await api('team_save', { id: t?.id, season: +seasonId, name: n.value, sport, division, coaches: boxes.filter(x => x[1].checked).map(x => +x[0].id) }); await saved('Team saved.');
    }, field('Team name', n), field('Division', dv), h('p.muted', { style: 'margin:-.4rem 0 .8rem' }, 'Not in the list? Add it with Edit divisions on the Teams tab.'), h('h3', {}, 'Coaches'), boxes.length ? boxes.map(([u, b]) => h('label.check', {}, b, u.name)) : h('p.muted', { style: 'margin-bottom:1rem' }, 'No coaches yet. You can save the team now and add its coach later.'));
    if (t) addDelete(() => del(t));
  };
  // One list for each sport. Rows keep their id, so a new name also reaches the teams that use it.
  const divs = () => {
    const boxes = Object.entries(S.sports).map(([sport, label]) => {
      const rows = h('div'), add = d => {
        const name = input(d?.name, { maxlength: 60, 'aria-label': label + ' division', 'data-id': d?.id || '', 'data-sport': sport });
        const row = h('div.row.divrow', {}, name, h('button.btn.small', { type: 'button', 'aria-label': 'Move up', onclick: () => { row.previousElementSibling?.before(row); } }, '↑'), h('button.btn.small.danger', { type: 'button', onclick: () => row.remove() }, 'Remove'));
        rows.append(row); return name;
      };
      S.divisions.filter(d => d.sport === sport).forEach(add);
      return [h('h3', {}, label), rows, h('button.btn.small', { type: 'button', style: 'margin:.2rem 0 1rem', onclick: () => add().focus() }, 'Add a division')];
    });
    form('Edit divisions', 'Save divisions', async () => {
      const list = [...app.querySelectorAll('.divrow input')].map(i => ({ id: +i.dataset.id, sport: i.dataset.sport, name: i.value.trim() })).filter(d => d.id || d.name);
      if (list.some(d => !d.name)) throw new Error('Give every division a name, or remove it.');
      await api('divisions_save', { list }); await saved('Divisions saved.');
    }, h('p.muted', {}, 'A new name also changes the teams in that division.'), boxes);
  };
  const list = A.teams.filter(t => t.season_id == seasonId);
  return [h('div.row.end.bar', {}, seasonPick(), h('div.row', {}, h('button.btn.main', { onclick: () => edit() }, 'New team'), h('button.btn', { onclick: importer }, 'Import teams and coaches'), h('button.btn', { onclick: divs }, 'Edit divisions'))),
    list.length ? h('div.box', {}, list.map(t => h('div.item', {}, h('div', {}, h('b', {}, t.name), ' ', tag(t.sport), h('div.muted', {}, [t.division, t.coaches.map(id => A.users.find(u => u.id == id)?.name).join(', ') || 'No coach yet'].filter(Boolean).join(' · '))),
      h('div.row', {}, h('button.btn.small', { onclick: () => edit(t) }, 'Edit'), h('button.btn.small.danger', { onclick: () => del(t) }, 'Delete')))))
      : h('div.msg', {}, 'No teams in this season yet.')];
}
/* ---------- import from a spreadsheet ---------- */
const COLS = {   // column names we understand, best match first
  name: ['name', 'coachname', 'fullname', 'coach', 'headcoach', 'membername', 'member'], first: ['firstname', 'first', 'coachfirstname', 'fname'], last: ['lastname', 'last', 'coachlastname', 'lname', 'surname'],
  email: ['email', 'emailaddress', 'coachemail', 'coachemailaddress', 'emails', 'primaryemail'], phone: ['phone', 'phonenumber', 'cell', 'cellphone', 'mobile', 'mobilephone', 'mobilenumber', 'coachphone', 'primaryphone', 'homephone'],
  sport: ['sport', 'sportname', 'program'], team: ['team', 'teamname', 'teams'], division: ['division', 'divisionname', 'agegroup', 'agedivision'],
};
const SAMPLE = [['Name', 'Email', 'Phone', 'Sport', 'Team', 'Division'], ['Pat Example', 'pat@example.com', '718-555-0101', 'Basketball', 'Sample Hawks', 'Boys Bantam'], ['Sam Example', 'sam@example.com', '718-555-0102', 'Volleyball', 'Sample Spikes', 'Minors'], ['Sam Example', 'sam@example.com', '718-555-0102', 'Volleyball', 'Sample Aces', 'Majors']];
// Reads CSV, or cells pasted from Excel, Google Sheets or a web page.
function readCells(text) {
  text = text.replace(/^\uFEFF/, ''); const top = text.split(/\r?\n/).find(l => l.trim()) || '', sep = ['\t', ';', ','].reduce((a, b) => top.split(b).length > top.split(a).length ? b : a, ',');
  const rows = [[]]; let cell = '', quoted = false;
  const end = () => { rows[rows.length - 1].push(cell.trim()); cell = ''; };
  for (let i = 0; i < text.length; i++) {
    const c = text[i];
    if (quoted) { if (c !== '"') cell += c; else if (text[i + 1] === '"') { cell += '"'; i++; } else quoted = false; }
    else if (c === '"' && !cell.trim()) { quoted = true; cell = ''; } else if (c === sep) end(); else if (c === '\n') { end(); rows.push([]); } else if (c !== '\r') cell += c;
  }
  end(); return rows.filter(r => r.some(Boolean));
}
function readCoaches(text) {
  const cells = readCells(text); if (!cells.length) throw new Error('Choose a file or paste your list first.');
  const head = cells[0].map(x => x.toLowerCase().replace(/[^a-z]/g, '')), at = {};
  for (const [k, names] of Object.entries(COLS)) { const n = names.find(x => head.includes(x)); if (n) at[k] = head.indexOf(n); }
  if (at.email === undefined) throw new Error('There is no Email column. The first row must hold the column names, such as Name, Email and Team. It has: ' + cells[0].filter(Boolean).join(', ').slice(0, 200) + '.');
  if (at.name === undefined && at.first === undefined && at.last === undefined) throw new Error('There is no Name column. Add one, or use First name and Last name.');
  if (cells.length < 2) throw new Error('There are column names but no coaches under them.');
  return cells.slice(1).map((r, i) => {
    const get = k => at[k] === undefined ? '' : r[at[k]] || '', s = get('sport').toLowerCase(), sport = s.includes('volley') ? 'volleyball' : s.includes('basket') ? 'basketball' : get('sport');
    const name = (at.first !== undefined || at.last !== undefined) && (get('first') || get('last')) ? (get('first') + ' ' + get('last')).trim() : get('name').replace(/^([^,]+),\s*(?!(?:jr|sr|i+|iv)\b)([^,]+)$/i, '$2 $1');
    const known = S.divisions.filter(d => d.sport === sport || !S.sports[sport]).map(d => d.name), division = known.find(d => d.toLowerCase() === get('division').toLowerCase()) || get('division');
    return { row: i + 2, name, email: get('email').replace(/^mailto:/i, ''), phone: get('phone'), sport, team: get('team'), division, odd: !!get('team') && !!division && !!S.sports[sport] && !known.includes(division) };
  });
}
async function backup() {
  const r = await fetch('api.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-DG': '1' }, credentials: 'same-origin', body: '{"a":"backup"}' }).catch(() => null);
  if (!r) throw new Error('Could not reach the server. Check your connection and try again.');
  if (!/octet-stream/.test(r.headers.get('Content-Type'))) { const e = await r.json().catch(() => ({ error: 'The backup did not work. Please try again.' })); throw Object.assign(new Error(e.error), e); }
  saveFile('practices-backup-' + S.today + '.sqlite', await r.blob());
  say('Backup downloaded. Keep it private, because it has coaches’ emails and phone numbers.', 'good');
}
function saveFile(name, blob) { const a = h('a', { href: URL.createObjectURL(blob), download: name }); document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 5000); }
function download(name, rows) {
  // A cell that starts like a formula gets a ' in front, so a spreadsheet shows it and does not run it.
  const csv = rows.map(r => r.map(c => { c = String(c ?? ''); if (/^[=+\-@\t]/.test(c)) c = "'" + c; return /[",\r\n]/.test(c) ? '"' + c.replace(/"/g, '""') + '"' : c; }).join(',')).join('\r\n');
  saveFile(name, new Blob(['\uFEFF' + csv], { type: 'text/csv' }));
}
const plural = (n, one, many) => n + ' ' + (n === 1 ? one : many || one + 's');
const back = () => h('button.btn', { type: 'button', onclick: () => { say(''); draw(); } }, 'Cancel');
function importer() {
  if (!A.seasons.length) return say('Make a season first. The teams you import go into it.', 'err');
  const file = h('input', { type: 'file', accept: '.csv,.txt,.tsv,text/csv,text/plain' }), text = h('textarea', { rows: 6, spellcheck: 'false', placeholder: 'Name, Email, Phone, Sport, Team, Division' }), season = select(A.seasons.map(s => [s.id, s.name]), seasonId);
  file.onchange = async () => {
    const f = file.files[0]; if (!f) return; say('');
    const buf = await f.arrayBuffer(), b = new Uint8Array(buf);
    if (/\.(xlsx?|numbers|ods|pdf)$/i.test(f.name) || (b[0] === 80 && b[1] === 75)) { file.value = ''; return say('That is a spreadsheet file. Open it, choose Save As or Download, pick CSV, then choose the CSV file here. You can also copy the cells and paste them below.', 'err'); }
    let t; try { t = new TextDecoder('utf-8', { fatal: true }).decode(buf); } catch (e) { t = new TextDecoder('windows-1252').decode(buf); }   // older Excel files
    text.value = t;
  };
  say(''); app.replaceChildren(h('div.box.sheet', {}, h('h1', {}, 'Import coaches'), h('p', { style: 'margin-bottom:.8rem' }, 'Choose a CSV file, or copy the cells from a spreadsheet and paste them. The first row must be the column names. You see everything before it is saved, and nothing is sent to the coaches yet.'),
    h('p.muted', { style: 'margin-bottom:.8rem' }, 'Email and Name are needed. Phone, Sport, Team and Division are optional, but a new team needs its sport and division. For a coach with two teams, use two rows. ', h('button.plain', { type: 'button', onclick: () => download('coaches-sample.csv', SAMPLE) }, 'Download a sample file')),
    field('Which season are these teams playing in?', season), h('p.muted', { style: 'margin:-.4rem 0 .8rem' }, 'Every team in the list is added to this season. Its coaches can book practices only until the season ends.'), field('CSV file', file), field('Or paste your list here', text),
    h('div.row.foot', {}, go('Check the list', async () => { const rows = readCoaches(text.value), r = await api('import', { season: +season.value, rows, check: true }); preview(rows, r, +season.value); }, '.main'), back())));
  scrollTo(0, 0);
}
function preview(rows, r, season) {
  const items = r.rows.map((x, i) => ({ ...x, src: rows[i] })), bad = items.filter(x => x.bad), good = items.filter(x => !x.bad), s = r.sum;
  const line = x => h('div.item', {}, h('div', {}, h('b', {}, x.name || x.email || 'No name'), h('div.muted', {}, [x.email, x.team, x.division].filter(Boolean).join(' · ')),
    x.bad ? h('div', { style: 'color:var(--bad)' }, 'Row ' + x.src.row + ': ' + x.bad) : h('div.muted', {}, [x.coach_new ? 'New coach' : 'Already on the list', x.team && (x.team_new ? 'new team' : x.linked ? 'joins a team that is already here' : 'already on this team'), x.say, x.src.odd && x.team_new && 'check the division: it is not on your list'].filter(Boolean).join(', '))));
  const nothing = !s.coaches && !s.teams && !s.joined;
  app.replaceChildren(h('div.box.sheet', {}, h('h1', {}, 'Check before saving'), h('p', { style: 'margin-bottom:.8rem' }, h('b', {}, plural(s.coaches, 'new coach', 'new coaches') + ' and ' + plural(s.teams, 'new team') + '. '), nothing ? 'There is nothing new to save.' : 'Nothing is saved yet.', bad.length ? ' ' + plural(bad.length, 'row has a problem', 'rows have a problem') + ' and will be left out. You can fix them in your file and import it again; coaches already here are not added twice.' : ''),
    h('div.row', { style: 'margin-bottom:.8rem' }, !nothing && go('Save them', async () => {
      const d = await api('import', { season, rows: good.map(x => x.src) }); seasonId = season; await saved('Imported ' + plural(d.sum.coaches, 'new coach', 'new coaches') + ' and ' + plural(d.sum.teams, 'new team') + '.');
      if (A.users.some(waiting)) inviteAll('Imported ' + plural(d.sum.coaches, 'new coach', 'new coaches') + ' and ' + plural(d.sum.teams, 'new team') + '.');
    }, '.main'), h('button.btn', { type: 'button', onclick: importer }, 'Choose another file'), back()),
    bad.length ? [h('h3', {}, 'Left out'), bad.map(line)] : null, good.length ? [h('h3', {}, 'Will be saved'), good.map(line)] : null));
  scrollTo(0, 0);
}
const waiting = u => u.active && !+u.joined, invited = u => u.invite_expires > Date.now() / 1000;
// Where a coach stands, for the list and its filter.
const standing = u => !u.active ? 'off' : +u.joined ? 'in' : !+u.invite_expires ? 'new' : invited(u) ? 'sent' : 'old';
const STANDING = { new: 'Not invited yet', sent: 'Link made, not signed up yet', old: 'Link expired', in: 'Signed up', off: 'Login turned off' };
let picked = new Set(), only = {};   // coaches ticked on the list, and its filters
// Links for everyone without a login yet, or just the ones in `chosen`: by email, or as a file to send any other way.
function inviteAll(told, chosen) {
  const all = chosen || A.users.filter(waiting), again = h('input', { type: 'checkbox' }), links = new Map(), note = h('div', { role: 'status' }), who = h('p', { style: 'margin-bottom:.8rem' });
  const old = all.filter(invited).length; again.checked = !!chosen && old === all.length;   // picking only coaches who have a link means the admin wants new ones
  const list = () => all.filter(u => again.checked || !invited(u)), count = () => { who.textContent = plural(list().length, 'coach is', 'coaches are') + ' ready to invite. Each gets a personal link to choose a password.'; };
  // Links already made on this page are used again, so downloading the file never breaks a link that was just emailed.
  const make = async (send, want) => {
    let fail = 0; const todo = send ? want : want.filter(u => !links.has(+u.id));
    for (let i = 0; i < todo.length; i += 10) {
      note.replaceChildren(h('div.msg', {}, (send ? 'Emailing ' : 'Making links ') + Math.min(i + 10, todo.length) + ' of ' + todo.length + '. Please keep this page open.'));
      const r = await api('invite_many', { ids: todo.slice(i, i + 10).map(u => +u.id), send }); r.done.forEach(d => { links.set(d.id, d.link); if (send && !d.sent) fail++; });
    }
    again.disabled = true; want.forEach(u => picked.delete(+u.id)); return fail;
  };
  const some = () => { const l = list(); if (!l.length) throw new Error('Everyone here already has a link. Tick the box to make new ones.'); return l; };
  say(told || '', 'good'); count(); again.onchange = count;
  app.replaceChildren(h('div.box.sheet', {}, h('h1', {}, 'Invite coaches'), who, old ? h('label.check', {}, again, 'Include ' + plural(old, 'coach', 'coaches') + ' who already ' + (old === 1 ? 'has' : 'have') + ' a link. The old link stops working.') : null, note,
    h('div.row', { style: 'margin:.8rem 0' }, go('Download the links', async () => {
      const l = some(); await make(false, l);
      download('coach-links.csv', [['Name', 'Email', 'Phone', 'Link', 'Message'], ...l.filter(u => links.has(+u.id)).map(u => [u.name, u.email, u.phone, links.get(+u.id), `Hi ${u.name}, here is your Dwarf Giraffe practice schedule login. Choose a password here: ${links.get(+u.id)} (works once, expires in 14 days)`])]);
      note.replaceChildren(h('div.msg.good', {}, 'The file has one row for each coach, with a message ready to send. Keep it private, because each link opens that coach’s login.'));
    }, '.main'), S.mail && go('Email everyone', async () => {
      const l = some(), fail = await make(true, l), ok = l.length - fail;
      note.replaceChildren(h('div.msg' + (fail ? '.err' : '.good'), {}, fail ? plural(fail, 'email') + ' could not be sent' + (ok ? ', ' + ok + ' went out' : '') + '. Choose Download the links and send them yourself.' : plural(ok, 'email') + ' sent. If some do not arrive, choose Download the links. The file has the same links.'));
    }), h('button.btn', { type: 'button', onclick: async () => { say(''); await loadAdmin(); tab = 'people'; draw(); } }, 'Done')),
    h('p.muted', {}, 'Each link works once and lasts 14 days. Send each coach only their own.')));
  if (!told) say(''); scrollTo(0, 0);
}
function people() {
  const other = u => +u.id !== +S.user.id;   // you cannot tick or delete yourself
  const edit = u => {
    const n = input(u?.name), em = input(u?.email, { type: 'email' }), ph = input(u?.phone, { type: 'tel' }), ro = select([['coach', 'Coach'], ['admin', 'Admin (can change everything)']], u?.role), on = h('input', { type: 'checkbox', checked: !u || !!u.active });
    form(u ? 'Edit ' + u.name : 'New coach', 'Save coach', async () => { const r = await api('user_save', { id: u?.id, name: n.value, email: em.value, phone: ph.value, role: ro.value, active: on.checked }); await saved('Saved.'); if (!u) await inviteBox(A.users.find(x => x.id == r.id), true); },
      field('Name', n), field('Email', em), field('Phone (only admins see it)', ph), field('Access', ro), u && h('label.check', {}, on, 'Can sign in'));
    if (u && other(u)) addDelete(() => del([u]));
  };
  const del = list => {
    const ids = list.map(u => +u.id), alone = A.teams.filter(t => t.coaches.length && t.coaches.every(id => ids.includes(id)) && A.seasons.find(s => s.id == t.season_id)?.end >= S.today);
    const up = upcoming(alone), too = h('input', { type: 'checkbox' }), one = list.length === 1, title = one ? list[0].name : plural(list.length, 'person', 'people');
    askDelete('Delete ' + title + '?', 'Delete ' + (one ? list[0].role : title), async () => {
      const r = await api('users_delete', { ids, teams: too.checked ? alone.map(t => +t.id) : [] }); picked.clear(); await saved((one ? list[0].name : plural(r.deleted, 'person', 'people')) + ' deleted.');
    }, !one && h('ul.wholist', {}, list.map(u => h('li', {}, u.name, u.role === 'admin' && h('b', {}, ' (admin)')))),
      h('p', {}, (one ? 'Their login stops' : 'Their logins stop') + ' working right away and their contact details are removed. The Activity log keeps what they did.'),
      alone.length > 0 && [h('p', { style: 'margin-top:.8rem' }, h('b', {}, 'Left with no coach: '), alone.map(t => t.name + (t.division ? ' (' + t.division + ')' : '')).join(', ') + '. ' + (up ? up[0].toUpperCase() + up.slice(1) : 'No upcoming practices') + '.'),
        h('p.muted', {}, 'If you leave the box empty, ' + (alone.length === 1 ? 'the team stays' : 'the teams stay') + (up ? ' and ' + (up.startsWith('1 ') ? 'the practice stays' : 'the practices stay') + ' booked' : '') + ', and you can add a new coach on the Teams tab.'),
        h('label.check', {}, too, 'Also delete ' + (alone.length === 1 ? 'this team' : 'these teams') + ' and all ' + (alone.length === 1 ? 'its' : 'their') + ' practices')],
      one && !!+list[0].joined && h('p.muted', {}, 'To only stop them signing in, choose Cancel, then Edit, and untick Can sign in.'));
  };
  // A page, not a pop-up, with the link already made and in plain sight.
  const inviteBox = async (u, added) => {
    const told = h('div'), link = input('', { readonly: true, 'aria-label': 'Link', style: 'width:100%', onclick: () => link.select() });
    const make = async send => { const r = await api('user_invite', { id: u.id, send }); link.value = r.link; copy.textContent = 'Copy link'; return r.sent; };
    const copy = h('button.btn.main', { type: 'button', onclick: async () => { link.select(); try { await navigator.clipboard.writeText(link.value); } catch (x) { document.execCommand('copy'); } copy.textContent = 'Copied'; } }, 'Copy link');
    await make(false);
    say(''); app.replaceChildren(h('div.box.sheet', {}, h('h1', {}, (u.joined ? 'New password link for ' : 'Invite link for ') + u.name),
      h('p', { style: 'margin-bottom:.7rem' }, (added ? u.name + ' is saved. ' : '') + 'Send this link by text or email so they can choose a password.'), told, link,
      h('div.row', { style: 'margin:.7rem 0' }, copy, S.mail && go('Email it', async () => {
        const sent = await make(true);
        told.replaceChildren(h('div.msg' + (sent ? '.good' : '.err'), {}, sent ? 'Email sent to ' + u.email + '. If it does not arrive, copy the link and send it yourself.' : 'The server could not send the email. Copy the link and send it yourself.'));
      }), h('button.btn', { type: 'button', onclick: async () => { await loadAdmin(); draw(); } }, 'Done')),
      h('p.muted', {}, 'The link works once and lasts 14 days. Only the newest link works. To try it yourself, open it in a private window, or it will sign you out here.')));
    scrollTo(0, 0);
  };
  picked = new Set(A.users.filter(u => other(u) && picked.has(+u.id)).map(u => +u.id));
  const teamsOf = u => A.teams.filter(t => t.coaches.includes(+u.id)), one = (k, label, list) => {
    const s = select([['', label], ...list], only[k]); s.setAttribute('aria-label', label); if (s.value !== (only[k] || '')) only[k] = s.value = '';
    s.onchange = () => { only[k] = s.value; if (k === 'sport') drawDiv(); show(); }; return s;
  };
  const divBox = h('span.slot2'), drawDiv = () => {   // follows the sport filter
    const s = divSelect(S.divisions, A.teams, only.sport, S.sports, only.division, 'All divisions', { 'aria-label': 'All divisions', onchange: e => { only.division = e.target.value; show(); } });
    only.division = s.value; divBox.replaceChildren(s);
  };
  const filters = [one('season', 'All seasons', A.seasons.map(s => [String(s.id), s.name])), one('sport', 'All sports', Object.entries(S.sports)),
    divBox, one('standing', 'Any status', Object.entries(STANDING))];
  const fits = u => (!only.standing || standing(u) === only.standing) && (!(only.season || only.sport || only.division)
    || teamsOf(u).some(t => (!only.season || t.season_id == only.season) && (!only.sport || t.sport === only.sport) && (!only.division || divKey(t) === only.division)));
  const all = h('input', { type: 'checkbox' }), allText = h('span'), told = h('span.muted', { role: 'status' }), box = h('div.box'), clear = h('button.btn.small', { type: 'button', onclick: () => { picked.clear(); show(); } }, 'Clear');
  const get = h('button.btn.main', { type: 'button', onclick: () => {
    const list = A.users.filter(u => picked.has(+u.id)), can = list.filter(waiting); inviteAll(can.length < list.length ? 'Left out: ' + list.filter(u => !waiting(u)).map(u => u.name).join(', ') + '. Links here are only for coaches who have not signed up.' : '', can);
  } }, 'Get links for selected');
  const gone = h('button.btn.danger', { type: 'button', onclick: () => del(A.users.filter(u => picked.has(+u.id))) }, 'Delete selected');
  let seen = [];
  const count = () => {
    const can = seen.filter(other), on = can.filter(u => picked.has(+u.id)).length, hid = picked.size - on;
    all.disabled = !can.length; all.checked = !!can.length && on === can.length; all.indeterminate = on > 0 && on < can.length;
    allText.textContent = can.length ? 'Select all ' + can.length + ' shown' : 'Nobody to select';
    told.textContent = picked.size ? picked.size + ' selected' + (hid ? ' (' + hid + ' not shown)' : '') : ''; get.disabled = !A.users.some(u => waiting(u) && picked.has(+u.id)); gone.disabled = !picked.size; clear.hidden = !picked.size;
  };
  all.onchange = () => { seen.filter(other).forEach(u => all.checked ? picked.add(+u.id) : picked.delete(+u.id)); show(); };
  const show = () => {
    seen = A.users.filter(fits);
    box.replaceChildren(...(seen.length ? seen.map(u => {
      const tick = other(u) && h('input', { type: 'checkbox', 'aria-label': 'Select ' + u.name, checked: picked.has(+u.id), onchange: () => { tick.checked ? picked.add(+u.id) : picked.delete(+u.id); count(); } });
      const st = standing(u), made = st === 'sent' ? ' (' + new Date((u.invite_expires - 14 * 86400) * 1000).toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) + ')' : '';
      return h('div.item.person', {}, h('label', {}, h('span.tick', {}, tick), h('span', {}, h('b', {}, u.name), u.role === 'admin' && ' (admin)', h('span.muted', {}, u.email + (u.phone ? ' · ' + u.phone : '')),
        teamsOf(u).length ? h('span.muted', {}, teamsOf(u).map(t => t.name + (t.division ? ' (' + t.division + ')' : '')).join(', ')) : null, h('span.st.' + st, {}, STANDING[st] + made))),
        h('div.row', {}, u.active ? go(u.joined ? 'Get password link' : 'Get invite link', () => inviteBox(u), '.small') : null, h('button.btn.small', { onclick: () => edit(u) }, 'Edit'), other(u) && h('button.btn.small.danger', { onclick: () => del([u]) }, 'Delete')));
    }) : [h('p.muted', {}, 'No coaches match these filters.')])); count();
  };
  drawDiv(); show();
  return [h('div.row.bar', {}, h('h2', { style: 'margin:0' }, 'Coaches and admins'), h('div.row', {}, h('button.btn.main', { onclick: () => edit() }, 'Add a coach'), h('button.btn', { onclick: importer }, 'Import coaches'), A.users.some(waiting) && h('button.btn', { onclick: () => inviteAll() }, 'Invite everyone'))),
    h('div.filters.people', {}, filters), A.users.some(other) && h('div.row.picker', {}, h('label.check', {}, all, allText), h('div.row', {}, told, clear, get, gone)), box];
}
async function hours() {
  if (!A.seasons.length) return h('div.msg', {}, 'Make a season first.');
  const season = A.seasons.find(s => s.id == seasonId);
  if (hoursWeek && (addDays(hoursWeek, 6) < season.start || hoursWeek > season.end)) hoursWeek = '';   // that week belongs to another season
  const r = await api('hours', { season: +seasonId, week: hoursWeek });
  const venues = [...new Map(S.courts.map(c => [c.venue_id, c.venue]))], ofVenue = v => S.courts.filter(c => c.venue_id == v).map(c => +c.id);
  const opts = venues.flatMap(([v, name]) => [...(ofVenue(v).length > 1 ? [['v' + v, name + ', ' + allCourts(v)]] : []), ...S.courts.filter(c => c.venue_id == v).map(c => ['c' + c.id, name + ', ' + c.name])]);
  // Same times on every court of a gym are shown as one line.
  const toLines = list => { const lines = [], left = list.map(x => ({ ...x }));
  while (left.length) {
    const x = left.shift(), v = S.courts.find(c => c.id == x.court).venue_id, same = left.filter(y => y.dow == x.dow && y.start == x.start && y.end == x.end && ofVenue(v).includes(+y.court));
    const both = same.length && same.length + 1 === ofVenue(v).length; if (both) same.forEach(y => left.splice(left.indexOf(y), 1));
    lines.push({ dow: +x.dow, where: both ? 'v' + v : 'c' + x.court, start: +x.start, end: +x.end });
  }
  return lines; };
  let lines = toLines(r.hours), copying = 0;   // copying: the day (1-7) whose copy choices are open
  const box = h('div'), told = h('div', { role: 'status', style: 'flex-basis:100%' }), changed = text => told.replaceChildren(h('div.msg.move.copied', { style: 'margin:0' }, text + ' Press Save hours to keep it.'));
  // Fills the chosen days with this day's hours, replacing what they had.
  const copyDay = from => {
    const picks = DAYS.map((n, i) => [i + 1, h('input', { type: 'checkbox', checked: i < 5 && i + 1 !== from })]).filter(([d]) => d !== from);
    return h('div.copyto', { style: 'border-top:1px solid var(--border);padding-top:.7rem;margin-top:.6rem' }, h('p', { style: 'font-weight:600;font-size:.88rem;margin-bottom:.5rem' }, 'Copy ' + DAYS[from - 1] + ' to:'),
      h('div.row', { style: 'margin-bottom:.7rem' }, picks.map(([d, b]) => h('label.check', {}, b, DAYS[d - 1]))),
      h('div.row', {}, h('button.btn.small.main', { onclick: () => {
        const to = picks.filter(([, b]) => b.checked).map(([d]) => d); if (!to.length) return;
        lines = lines.filter(l => !to.includes(l.dow)).concat(to.flatMap(d => lines.filter(l => l.dow === from).map(l => ({ ...l, dow: d }))));
        copying = 0; paint(); changed('Copied ' + DAYS[from - 1] + ' to ' + to.map(d => DAYS[d - 1]).join(', ') + '.');
      } }, 'Copy'), h('button.btn.small', { onclick: () => { copying = 0; paint(); } }, 'Cancel')));
  };
  const sources = [...(hoursWeek ? [['|' , 'Normal week']] : []), ...r.custom_weeks.filter(w => w !== r.week).map(w => ['|' + w, 'Week of ' + niceDate(w)]), ...A.seasons.filter(s => s.id != seasonId).map(s => [s.id + '|', s.name + ', normal week'])];
  const copyFrom = select([['', 'Choose…'], ...sources], '', { onchange: async e => {
    const [s, w] = e.target.value.split('|'), name = e.target.selectedOptions[0].textContent; if (w === undefined) return;
    try { lines = toLines((await api('hours', { season: +(s || seasonId), week: w })).hours); paint(); changed('Copied from ' + name + '.'); } catch (x) { say(x.message, 'err'); }
  } });
  const paint = () => box.replaceChildren(...DAYS.map((name, i) => h('div.box', {}, h('div.row.bar', { style: 'margin:0' }, h('b', {}, name + (hoursWeek ? ', ' + niceDate(addDays(r.week, i)).replace(/^\w+, /, '') : '')), h('div.row', {}, lines.some(l => l.dow === i + 1) && h('button.btn.small', { onclick: () => { copying = copying === i + 1 ? 0 : i + 1; paint(); box.querySelector('.copyto')?.scrollIntoView({ block: 'center' }); } }, 'Copy to other days'), h('button.btn.small', { onclick: () => { const last = lines.filter(l => l.dow === i + 1).pop(); lines.push({ dow: i + 1, where: last?.where || opts[0][0], start: last ? Math.min(last.end, 1380) : 1080, end: last ? Math.min(last.end + 60, 1440) : 1260 }); paint(); } }, 'Add time'))),
    h('div.hrs', {}, lines.filter(l => l.dow === i + 1).map(l => h('div.row', {}, select(opts, l.where, { 'aria-label': 'Court', onchange: e => l.where = e.target.value }), times(l.start, { 'aria-label': 'From', onchange: e => l.start = +e.target.value }), 'to', times(l.end, { 'aria-label': 'To', onchange: e => l.end = +e.target.value }), h('button.btn.small', { onclick: () => { lines.splice(lines.indexOf(l), 1); paint(); } }, 'Remove'))),
      lines.some(l => l.dow === i + 1) ? copying === i + 1 && copyDay(i + 1) : h('span.muted', {}, 'Closed all day')))));
  paint();
  const after = async (res, msg) => { S = await api('me'); await draw(); say(res.outside.length ? h('div', {}, msg + ' These booked practices are now outside the free hours. They stay booked unless you cancel them:', h('ul', { style: 'padding-left:1.2rem' }, res.outside.map(x => h('li', {}, x)))) : msg, res.outside.length ? '' : 'good'); };
  return [h('div.row.end.bar', {}, seasonPick(), h('div.row.end', {}, field('Which week?', input(hoursWeek, { type: 'date', min: season.start, max: season.end, onchange: e => { hoursWeek = e.target.value ? mondayOf(e.target.value) : ''; draw(); } })), hoursWeek && h('button.btn', { onclick: () => { hoursWeek = ''; draw(); } }, 'Normal week'))),
    h('h2', { style: 'margin-top:0' }, hoursWeek ? 'Week of ' + niceDate(r.week) : 'Normal week, ' + season.name),
    h('p.sub', { style: 'margin-bottom:.8rem' }, hoursWeek ? (r.custom ? 'This week has its own hours.' : 'This week uses the normal hours. Change anything here and save to give only this week its own hours.') : 'These hours repeat every week of the season. To change one week only, pick a date in it above.' + (r.custom_weeks.length ? ' Weeks with their own hours: ' + r.custom_weeks.map(w => niceDate(w)).join('; ') + '.' : '')),
    h('p.sub', { style: 'margin-bottom:.8rem' }, 'Practices start at the opening time and run back to back, so 3:30 to 5:30 gives 3:30 and 4:30.'),
    sources.length > 0 && h('div.row', { style: 'margin-bottom:.8rem' }, field('Copy all hours from', copyFrom)), box,
    h('div.row.foot', {}, told, go('Save hours', async () => {
      const list = lines.flatMap(l => (l.where[0] === 'v' ? ofVenue(l.where.slice(1)) : [+l.where.slice(1)]).map(court => ({ court, dow: l.dow, start: l.start, end: l.end })));
      await after(await api('hours_save', { season: +seasonId, week: hoursWeek, hours: list }), 'Hours saved.');
    }, '.main'), r.custom && go('Go back to normal hours', async () => after(await api('hours_save', { season: +seasonId, week: hoursWeek, reset: true }), 'This week uses the normal hours again.')))];
}
async function blocks() {
  const { blocks: list } = await api('blocks');
  const venues = [...new Map(S.courts.map(c => [c.venue_id, c.venue]))];
  const add = () => {
    const v = select(venues), c = select([]), d = input(S.today, { type: 'date' }), a = times(1080), b = times(1260), all = h('input', { type: 'checkbox' }), rp = select([['', 'Just once'], ['weekly', 'Every week'], ['daily', 'Every day']]), un = input('', { type: 'date' }), why = input('', { placeholder: 'School closed' });
    const fill = () => c.replaceChildren(h('option', { value: 0 }, upper(allCourts(v.value))), ...S.courts.filter((x, i, l) => x.venue_id == v.value && l.filter(y => y.venue_id == v.value).length > 1).map(x => h('option', { value: x.id }, x.name))); v.onchange = fill; fill();
    const save = async confirm => {
      if (rp.value && !un.value) throw new Error('Pick the last date it repeats.');
      try {
        const r = await api('block_add', { venue: +v.value, court: +c.value, date: d.value, start: all.checked ? 0 : +a.value, end: all.checked ? 1440 : +b.value, repeat: rp.value, until: rp.value ? un.value : '', reason: why.value, confirm });
        dlg.close(); await draw(); say('Added.' + (r.cancelled ? ' ' + r.cancelled + ' booked practice' + (r.cancelled > 1 ? 's were' : ' was') + ' cancelled' + (S.mail && S.rules.mail_coaches ? ' and the coaches are being emailed.' : '. Please tell the coaches.') : ''), 'good');
      } catch (e) {
        if (!e.conflicts) throw e;
        open('Cancel these practices?', h('p', {}, 'They are already booked at that time. Going ahead cancels them' + (S.mail && S.rules.mail_coaches ? ' and emails the coaches.' : '. Remember to tell the coaches.')), h('ul', { style: 'padding:.6rem 0 1rem 1.2rem' }, e.conflicts.map(x => h('li', {}, x))), h('div.row', {}, go('Go ahead', () => save(true), '.main'), closeBtn('Go back')));
      }
    };
    form('Close a court', 'Save closure', () => save(false), field('Gym', v), field('Court', c), field('Date', d), h('label.check', {}, all, 'All day'),
      h('div.row', { style: 'margin-bottom:.8rem' }, field('From', a), field('To', b)), field('Repeat', rp), field('Last date (if it repeats)', un), field('What to show on the schedule', why));
  };
  const more = b => list.some(x => x.series === b.series && x.date > b.date);
  const del = b => open('Remove this?', h('p', { style: 'margin-bottom:1rem' }, niceDate(b.date) + ', ' + b.venue + '. The free hours open up again.'), h('div.row', {}, go('Remove', async () => { await api('block_delete', { id: b.id }); dlg.close(); await draw(); }, '.main'), more(b) && go('Remove this and all later ones', async () => { await api('block_delete', { id: b.id, series: true }); dlg.close(); await draw(); }), closeBtn('Go back')));
  return [h('div.row.bar', {}, h('h2', { style: 'margin:0' }, 'Closures'), h('button.btn.main', { onclick: add }, 'Close a court')),
    h('p.sub', { style: 'margin-bottom:.8rem' }, 'Times inside your free hours when coaches cannot book, such as a school holiday or repairs. Close one court or the whole gym, for a few hours or all day.'),
    list.length ? h('div.box', {}, list.map(b => h('div.item', {}, h('div', {}, h('b', {}, 'Closed' + (b.reason ? ': ' + b.reason : '')), h('div.muted', {}, niceDate(b.date) + ', ' + (b.start == 0 && b.end == 1440 ? 'all day' : span(b.start, b.end)) + ', ' + b.venue + ', ' + (b.court || allCourts(b.venue_id)))), h('button.btn.small', { onclick: () => del(b) }, 'Remove'))))
      : h('div.msg', {}, 'No closures coming up.')];
}
function rules() {
  const R = S.rules, num = (k, max) => input(R[k], { type: 'number', min: 1, max }), len = num('practice_minutes', 240), win = num('window_days', 120), pw = num('per_week', 7), op = times(R.open_time), pub = h('input', { type: 'checkbox', checked: !!R.public_page }), mc = h('input', { type: 'checkbox', checked: !!R.mail_coaches }), ma = h('input', { type: 'checkbox', checked: !!R.mail_admins });
  return [h('h2', { style: 'margin-top:0' }, 'Booking rules'), h('div.box.narrow', { style: 'margin-left:0' }, field('Practice length, in minutes', len), field('How many days ahead coaches can book', win), field('Time of day a new day opens for booking', op), field('Practices per team per week, Monday to Sunday', pw), h('label.check', {}, pub, 'Show the public schedule page to everyone'),
    h('h3', {}, 'Emails'), h('p.muted', { style: 'margin-bottom:.6rem' }, 'Sent when a practice is booked, moved or cancelled.'),
    S.mail ? null : h('div.msg', {}, 'Email is not set up on this site yet, so nothing is sent. Your choices here start working once it is.'),
    h('label.check', {}, mc, 'Email the team’s coaches'), h('label.check', {}, ma, 'Email the other admins too'),
    S.mail && h('p', { style: 'margin-bottom:.8rem' }, go('Send me a test email', async () => { const r = await api('mail_test'); say('Test sent to ' + r.to + '. If it does not arrive in a few minutes, check the spam folder.', 'good'); }, '.small')),
    h('div.row.foot', {}, go('Save rules', async () => { await api('rules_save', { practice_minutes: +len.value, window_days: +win.value, per_week: +pw.value, open_time: +op.value, public_page: pub.checked ? 1 : 0, mail_coaches: mc.checked ? 1 : 0, mail_admins: ma.checked ? 1 : 0 }); await saved('Rules saved.'); }, '.main'))),
gymList()];
}
// "both courts", "all 3 courts", or the name of a gym's only court.
const allCourts = v => { const l = S.courts.filter(c => c.venue_id == v); return l.length === 1 ? l[0].name : l.length === 2 ? 'both courts' : 'all ' + l.length + ' courts'; };
const upper = t => t[0].toUpperCase() + t.slice(1);
function gymList() {
  const del = v => +v.practices
    ? open(v.name + ' cannot be deleted', h('p', { style: 'margin-bottom:1rem' }, 'It has ' + plural(+v.practices, 'practice') + ' on the schedule, counting past ones. To stop new ones, take away its times on the Free hours tab.'), closeBtn())
    : askDelete('Delete ' + v.name + '?', 'Delete gym', async () => { await api('venue_delete', { id: +v.id }); await saved('Gym deleted.'); }, h('p', {}, 'No practices have been booked here. Its courts, free hours and closures are deleted too.'));
  const edit = v => {
    const n = input(v?.name, { maxlength: 60 }), ad = input(v?.address, { maxlength: 120, placeholder: 'Street, city, state and ZIP' });
    const on = Object.entries(S.sports).map(([k, t]) => [k, t, h('input', { type: 'checkbox', checked: !!v?.sports.split(',').includes(k) })]);
    const rows = h('div'), add = c => {
      let i = rows.children.length + 1; const used = [...rows.querySelectorAll('input')].map(x => x.value.trim().toLowerCase()); while (used.includes('court ' + i)) i++;
      const name = input(c ? c.name : 'Court ' + i, { maxlength: 30, 'aria-label': 'Court name', 'data-id': c?.id || 0 }), row = h('div.row.divrow', {}, name, h('button.btn.small.danger', { type: 'button', onclick: () => row.remove() }, 'Remove'));
      rows.append(row); return name;
    };
    v ? S.courts.filter(c => c.venue_id == v.id).forEach(add) : add();
    form(v ? 'Edit gym' : 'Add a gym', 'Save gym', async () => {
      if (!n.value.trim()) throw new Error('Give the gym a name.');
      await api('venue_save', { id: +(v?.id || 0), name: n.value, address: ad.value, sports: on.filter(x => x[2].checked).map(x => x[0]), courts: [...rows.querySelectorAll('input')].map(x => ({ id: +x.dataset.id, name: x.value })) });
      await saved(v ? 'Gym saved.' : 'Gym added. Coaches can book it once you set its times on the Free hours tab.');
    }, field('Name', n), field('Address, shown in emails', ad), h('h3', {}, 'Sports'), on.map(([, t, b]) => h('label.check', {}, b, t + ' can practice here')),
      h('h3', {}, 'Courts'), rows, h('button.btn.small', { type: 'button', style: 'margin:.2rem 0 1rem', onclick: () => add().select() }, 'Add a court'), v && h('p.muted', { style: 'margin-bottom:1rem' }, 'Removing a court also removes its free hours and closures.'));
    if (v) addDelete(() => del(v));
  };
  return [h('div.row.bar', { style: 'margin-top:1.8rem' }, h('h2', { style: 'margin:0' }, 'Gyms'), h('button.btn.main', { onclick: () => edit() }, 'Add a gym')),
    h('div.box', {}, A.venues.map(v => h('div.item', {}, h('div', {}, gymTag(v.id, v.name), h('div.muted', {}, S.courts.filter(c => c.venue_id == v.id).map(c => c.name).join(', ') + '. ' + v.sports.split(',').map(k => S.sports[k]).join(', ') + '.'), h('div.muted', {}, v.address || 'No address yet')),
      h('div.row', {}, h('button.btn.small', { onclick: () => edit(v) }, 'Edit'), h('button.btn.small.danger', { onclick: () => del(v) }, 'Delete')))))];
}
async function activity() {
  await loadAdmin();
  return [h('div.row.bar', {}, h('h2', { style: 'margin:0' }, 'Recent activity'), go('Download a backup', backup)), h('p.muted', { style: 'margin-bottom:.8rem' }, 'The backup is one file with every season, team, coach, free hour and practice. The website’s own backup does not include them.'), h('div.box', {}, A.log.map(l => [l, ...l.what.split(' | Admin override: ')]).map(([l, what, why]) => h('div.item', {}, h('div', {}, what, why && h('div', {}, h('b.st.old', {}, 'Admin override: '), why), h('div.muted', {}, l.who + ', ' + new Date(l.at * 1000).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }))))))];
}
start().catch(e => app.replaceChildren(h('div.msg.err', {}, e.message)));
