// Shared helpers for the practice pages. Text always goes in as text, never as HTML.
function h(tag, props, ...kids) {
  const [name, ...cls] = tag.split('.'), el = document.createElement(name);
  if (cls.length) el.className = cls.join(' ');
  for (const [k, v] of Object.entries(props || {})) {
    if (v === null || v === undefined || v === false) continue;
    if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else if (k === 'value' || k === 'checked' || k === 'disabled' || k === 'selected') el[k] = v;
    else el.setAttribute(k, v === true ? '' : v);
  }
  el.append(...kids.flat(9).filter(x => x !== null && x !== undefined && x !== false));
  return el;
}
const $ = id => document.getElementById(id);
const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
const toDate = s => new Date(s + 'T12:00:00');
const iso = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
const addDays = (s, n) => { const d = toDate(s); d.setDate(d.getDate() + n); return iso(d); };
const mondayOf = s => addDays(s, -((toDate(s).getDay() + 6) % 7));
const sundayOf = s => addDays(s, -toDate(s).getDay());
const niceDate = (s, long) => toDate(s).toLocaleDateString('en-US', long ? { weekday: 'long', month: 'long', day: 'numeric' } : { weekday: 'short', month: 'short', day: 'numeric' });
const clock = m => ((Math.floor(m / 60) + 11) % 12 + 1) + ':' + String(m % 60).padStart(2, '0') + (m % 1440 < 720 ? ' AM' : ' PM');
const span = (a, b) => clock(a).replace(/ [AP]M$/, x => (a % 1440 < 720) === (b % 1440 < 720) ? '' : x) + '–' + clock(b);

// A practice past the weekly limit, which only an admin can add.
const extraTag = (b, text = 'Extra practice') => +b.extra ? h('span.extra', { title: 'Extra practice added by the league' }, text) : null;
// Each gym has its own color (.gym1 to .gym6 in style.css; a seventh gym starts over), the same on every screen.
const gymClass = venueId => 'gym' + ((venueId - 1) % 6 + 1);
const gymTag = (venueId, text) => h('span.gym.' + gymClass(venueId), {}, text);
const gymKey = (courts, ...more) => { const m = new Map(courts.map(c => [+c.venue_id, c.venue])); return m.size > 1 || more.length ? h('div.key', {}, m.size > 1 && [...m].sort((a, b) => a[0] - b[0]).map(([v, n]) => gymTag(v, n)), more) : null; };

async function api(a, data) {
  let r;
  try {
    r = await fetch('api.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-DG': '1' }, credentials: 'same-origin', body: JSON.stringify({ a, ...data }) });
    r = await r.json();
  } catch (e) { r = { ok: false, error: 'Could not reach the server. Check your connection and try again.' }; }
  // The page is older than the server's copy: offer the new one.
  if (r.v && r.v !== (api.v ??= r.v) && !$('newer')) document.querySelector('main')?.prepend(h('div.msg.move', { id: 'newer' }, 'This page has been updated. ', h('button.btn.small.main', { onclick: () => location.reload() }, 'Reload')));
  if (!r.ok) throw Object.assign(new Error(r.error), r);
  if (r.gyms && S?.user) S.courts = r.gyms;   // coach.js: an admin may have changed the gyms since this page opened
  return r;
}
// Every division, grouped by sport. Names a team has that are not on the list (an old or imported one) come last.
const divKey = t => t.sport + '|' + t.division;
function divSelect(list, teams, sport, names, value, first, props) {
  const groups = {};
  for (const d of [...list, ...teams.map(t => ({ sport: t.sport, name: t.division }))]) if (d.name && (!sport || d.sport === sport) && !(groups[d.sport] ??= []).includes(d.name)) groups[d.sport].push(d.name);
  const el = h('select', props, h('option', { value: '' }, first), Object.entries(groups).map(([s, l]) => h('optgroup', { label: names[s] }, l.map(n => h('option', { value: s + '|' + n }, n)))));
  el.value = value || ''; if (el.selectedIndex < 0) el.value = '';
  return el;
}
