"""Builds newpage.html (from jay.html) and the per-sport SEO pages.

    python3 tools/build_seo_pages.py

- newpage.html      = jay.html + SEO head tags + links to the sport pages, with the
                      big inline images swapped for files in img/ (page weight ~2.7 MB -> ~0.5 MB).
- basketball.html, baseball.html, girls-volleyball.html
                    = standalone sport pages. Their header, footer and every nav link
                      point back to newpage.html.
jay.html is read, never written.

RETIRED December 2026: jay.html was removed, and the pages have been edited by hand since they
were last built, so running this would undo those edits. Edit the .html pages directly.
"""
raise SystemExit("Retired: edit the .html pages directly (see the note at the top of this file).")
import re
import base64, hashlib, html, json, os, re

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
HOME = "newpage.html"
SITE = "https://dwarfgiraffe.com"
PHONE, EMAIL = "718-746-1539", "dgsportsinfo@gmail.com"
ADDR = {"@type": "PostalAddress", "streetAddress": "149-50 15th Road", "addressLocality": "Whitestone",
        "addressRegion": "NY", "postalCode": "11357", "addressCountry": "US"}
BB_REG = "https://dwarfgiraffeathleticleague.sportngin.com/register/form/079996407"
VB_REG = "https://dwarfgiraffeathleticleague.sportngin.com/register/form/043108694"
AREAS = ["Whitestone", "Beechhurst", "Malba", "College Point", "Bayside", "Flushing", "Queens, NY"]
SPORT_EMAIL = {"basketball": "basketball@dwarfgiraffe.com", "baseball": "baseball@dwarfgiraffe.com", "girls-volleyball": "volleyball@dwarfgiraffe.com"}
EXTRA_PAGES = []  # standalone pages (sponsors, board, events, about) get added here
SPORTS = [("basketball", "Basketball", "🏀"), ("baseball", "Baseball", "⚾"), ("girls-volleyball", "Girls Volleyball", "🏐")]


def esc(s):
    return html.escape(s, quote=True)


def fee(key, val):
    """A fee that the admin can change: the page script swaps in the saved value for this key."""
    return f'<span data-fee="{esc(key)}">{val}</span>'


def md5(b64):
    return hashlib.md5(b64.encode()).hexdigest()[:8]


# ----------------------------------------------------------------------------- newpage.html
# Inline images in jay.html (by md5 of their base64) -> files in img/.
IMAGE_FILES = {
    "347a42d7": "img/dg-logo.png",
    "828ef595": "img/sports/youth-baseball-whitestone-queens.webp",
    "9ea7986a": "img/sports/youth-basketball-whitestone-queens.webp",
    "bab2ff27": "img/sports/girls-volleyball-whitestone-queens.webp",
    "5693b001": "img/rialto-theater-dg-gym-whitestone.webp",
}

HOME_TITLE = "Youth Sports in Whitestone, Queens | Dwarf Giraffe League"
HOME_DESC = ("Youth baseball, basketball and girls volleyball in Whitestone, Queens since 1955. "
             "Ages 4–18 from Whitestone, Bayside, Flushing and College Point. Register now!")

GEO = {"@type": "GeoCoordinates", "latitude": 40.786321, "longitude": -73.814400}

REG_POPUP_JS = r"""
// --- REGISTRATION POP-UP (driven by Admin > Sport Pages) ---
const REG_POPUP_SPORTS = [
  {slug:'girls-volleyball', name:'Girls Volleyball', icon:'🏐', reg:'open', url:'https://dwarfgiraffeathleticleague.sportngin.com/register/form/043108694', msg:''},
  {slug:'basketball', name:'Basketball', icon:'🏀', reg:'closed', url:'https://dwarfgiraffeathleticleague.sportngin.com/register/form/079996407', msg:'winter is closed. Spring dates coming soon.'},
  {slug:'baseball', name:'Baseball', icon:'⚾', reg:'closed', url:'', msg:'registration opens in January/February.'}
];
function renderRegPopup(n) {
  const box = document.getElementById('reg-sports'); if (!box) return;
  const pillCss = 'display:flex;align-items:center;gap:.6rem;text-align:left;border:1px solid var(--border);background:var(--card);border-radius:9999px;padding:.55rem 1rem;font-size:.82rem;color:var(--fg);margin-bottom:.5rem';
  const btnCss = 'display:block;background:var(--brand);color:var(--ink);font-weight:700;padding:.9rem 1.5rem;border-radius:9999px;text-align:center;margin-bottom:.5rem;font-size:.9rem;text-decoration:none';
  let buttons = '', pills = '';
  REG_POPUP_SPORTS.forEach(d => {
    const x = (n && n[d.slug]) || {};
    const reg = x.reg || d.reg, url = x.regUrl || d.url;
    if (reg === 'open' && /^https?:\/\//i.test(url)) buttons += `<a href="${escHtml(url)}" target="_blank" rel="noopener noreferrer" style="${btnCss}">Register for ${d.name} →</a>`;
    else pills += `<div style="${pillCss}"><span style="font-size:1.1rem">${d.icon}</span><span><b>${d.name}:</b> ${escHtml(x.popupText || d.msg || 'registration is not open right now.')}</span></div>`;
  });
  box.innerHTML = buttons + (pills ? `<div style="margin:0 0 1rem">${pills}</div>` : '');
}
async function loadRegPopup() {
  try { const r = await fetch('sport-notices.php?_=' + Date.now()); if (r.ok) renderRegPopup(await r.json()); } catch (e) {}
}
loadRegPopup();
"""

BACKUP_BOX = '        <h3 style="font-weight:700;margin-bottom:1rem">Export Data</h3>\n        <div class="export-box" style="border:2px solid var(--brand)">\n          <h3>Download everything (backup)</h3><p>One click: all events, board, sponsors, fees, announcements, flyers, status boxes and uploaded pictures in a single zip file. Do this once a month and before big changes.</p>\n          <button class="btn-export" onclick="downloadBackup()">Download backup (.zip)</button>\n        </div>'
BACKUP_JS = "\nasync function downloadBackup() {\n  const form = new FormData(); form.append('pw', document.getElementById('admin-pw').value);\n  try {\n    const r = await fetch('backup.php', {method:'POST', body: form});\n    if (!r.ok) { const j = await r.json().catch(() => ({})); throw new Error(j.error || ('HTTP ' + r.status)); }\n    const blob = await r.blob(), a = document.createElement('a');\n    a.href = URL.createObjectURL(blob);\n    a.download = 'dg-backup-' + new Date().toISOString().slice(0, 10) + '.zip';\n    a.click();\n    showSaved('Backup downloaded ✓', true);\n  } catch (e) { showSaved('Backup failed: ' + e.message, false); }\n}\n"

HOME_SCHEMA = {
    "@context": "https://schema.org",
    "@type": ["SportsOrganization", "SportsActivityLocation"],
    "@id": SITE + "/#organization",
    "name": "Dwarf Giraffe Athletic League",
    "alternateName": ["DG Athletic League", "DG Sports"],
    "url": SITE + "/", "logo": SITE + "/img/dg-logo.png", "image": SITE + "/img/dg-logo.png",
    "description": "Youth baseball, basketball and girls volleyball in Whitestone, Queens since 1955.",
    "foundingDate": "1955", "address": ADDR, "geo": GEO, "hasMap": "https://www.google.com/maps/search/?api=1&query=149-50+15th+Road,+Whitestone,+NY+11357", "telephone": PHONE, "email": EMAIL,
    "sport": ["Basketball", "Baseball", "Volleyball"], "areaServed": AREAS,
    "sameAs": ["https://www.facebook.com/dwarfgiraffe", "https://www.youtube.com/@dgsports2698"],
}


def build_newpage():
    s = open(os.path.join(ROOT, "jay.html"), encoding="utf-8").read()

    def swap(m):
        f = IMAGE_FILES.get(md5(m.group(2)))
        return f if f else m.group(0)
    s = re.sub(r"data:(image/[a-z+]+);base64,([A-Za-z0-9+/=]{1000,})", swap, s)

    # Head: real title/description, canonical, schema. Drop the keywords tag (ignored by Google).
    s = re.sub(r"<title>.*?</title>", f"<title>{esc(HOME_TITLE)}</title>", s, count=1, flags=re.S)
    s = re.sub(r'<meta name="description"[^>]*>', f'<meta name="description" content="{esc(HOME_DESC)}">', s, count=1)
    s = re.sub(r'<meta name="keywords"[^>]*>\n?', "", s, count=1)
    head_extra = ('<link rel="canonical" href="' + SITE + '/">\n'
                  '<meta property="og:image" content="' + SITE + '/img/dg-logo.png">\n'
                  '<script type="application/ld+json">' + json.dumps(HOME_SCHEMA, ensure_ascii=False) + "</script>\n")
    s = s.replace('<meta name="viewport"', head_extra + '<meta name="viewport"', 1)
    if not s.lstrip().lower().startswith("<!doctype"):
        s = '<!DOCTYPE html>\n<html lang="en">\n' + s

    # Sport cards (rendered by JS): keep photo, name, blurb and Register. Divisions, prices, schedules,
    # standings link and email now live on each sport page, so the card gets a big details button instead.
    i = s.index("function renderSports() {")
    j = s.index("\n}\n", i) + 3
    card_fn = r"""const SPORT_PAGES = {'Basketball':'basketball.html','Baseball':'baseball.html','Girls Volleyball':'girls-volleyball.html'};
function renderSports() {
  const grid = document.getElementById('sports-grid');
  grid.innerHTML = sports.map(s => {
    const page = SPORT_PAGES[s.name] || '#sports';
    return `
    <article class="sport-card">
      <div class="sport-photo"><img src="${s.img}" alt="${s.name}" loading="lazy"><span class="sport-season">${s.season}</span></div>
      <div class="sport-body">
        <div class="sport-name">${s.name}</div>
        <div class="sport-blurb">${s.blurb}</div>
        <a href="${page}" style="display:block;margin-top:1rem;background:var(--brand);color:var(--ink);text-align:center;text-decoration:none;font-weight:800;font-size:1.05rem;padding:.9rem 1.25rem;border-radius:9999px;box-shadow:0 4px 0 var(--primary)">Full ${s.name.toLowerCase()} details &rarr;</a>
        <button onclick="openRegModal()" style="margin-top:.9rem;background:var(--primary);color:#fff;border:none;font-weight:700;font-size:.9rem;padding:.7rem 1.25rem;border-radius:9999px;cursor:pointer;width:100%;transition:opacity .15s" onmouseover="this.style.opacity='.85'" onmouseout="this.style.opacity='1'">Register &rarr;</button>
      </div>
    </article>`;
  }).join('');
}
"""
    s = s[:i] + card_fn + s[j:]

    # Registration pop-up: jay.html only has a hardcoded "Register for Girls Volleyball" button.
    # Volleyball is the only open registration; say when the others open.
    vb = re.search(r'<a href="' + re.escape(VB_REG) + r'"[^>]*>Register for Girls Volleyball →</a>', s)
    assert vb
    pill = ('display:flex;align-items:center;gap:.6rem;text-align:left;border:1px solid var(--border);background:var(--card);'
            'border-radius:9999px;padding:.55rem 1rem;font-size:.82rem;color:var(--fg);margin-bottom:.5rem')
    soon = ('<div style="margin:0 0 1rem">'
            f'<div style="{pill}"><span style="font-size:1.1rem">🏀</span><span><b>Basketball:</b> winter is closed. Spring dates coming soon.</span></div>'
            f'<div style="{pill}"><span style="font-size:1.1rem">⚾</span><span><b>Baseball:</b> registration opens in January/February.</span></div>'
            '</div>')
    s = s.replace(vb.group(0), '<div id="reg-sports">' + vb.group(0).replace("margin-bottom:.75rem", "margin-bottom:.5rem") + "\n    " + soon + '</div>', 1)
    # Make the pop-up follow the admin (Sport Pages tab): open -> yellow button, otherwise a status pill.
    s = s.replace("// --- REGISTRATION MODAL ---", REG_POPUP_JS + "\n// --- REGISTRATION MODAL ---", 1)
    assert "loadRegPopup" in s

    # Red "Watch Us Live" YouTube bar: duplicated by the YouTube button in the hero.
    a = s.index("<!-- YOUTUBE SECTION -->")
    b = s.index("</section>", a) + len("</section>")
    s = s[:a] + s[b:]

    # Volleyball data used by the admin Prices tab: jay.html still lists the old 9-17 divisions.
    vb_new = ('{name:"Girls Volleyball",season:"Fall, Winter & Spring",img:"IMG",blurb:"BLURB",groups:[{divisions:['
              '{name:"Minors",ages:"Ages 11–12",born:"Born 1/1/14 – 12/31/15",fee:"$200"},'
              '{name:"Majors",ages:"Ages 13–14",born:"Born 1/1/12 – 12/31/13",fee:"$200"},'
              '{name:"High School",ages:"Ages 15–18",born:"Born 1/1/08 – 12/31/11",fee:"$200"}]}]}')
    m = re.search(r'\{name:"Girls Volleyball",season:"[^"]*",img:"([^"]*)",blurb:"([^"]*)",groups:\[\{divisions:\[.*?\]\}\]\}', s, re.S)
    assert m
    s = s[:m.start()] + vb_new.replace("IMG", m.group(1)).replace("BLURB", m.group(2)) + s[m.end():]

    # Admin: "Sport Pages" tab for the yellow status box on each sport page.
    s = s.replace('<button class="admin-tab" onclick="showAdminTab(\'prices-adm\',this)">Prices</button>',
                  '<button class="admin-tab" onclick="showAdminTab(\'prices-adm\',this)">Prices</button>\n        <button class="admin-tab" onclick="showAdminTab(\'sportpages-adm\',this)">Sport Pages</button>', 1)
    panel = """      <div id="admin-sportpages-adm" class="admin-panel">
        <h3 style="font-weight:700;margin-bottom:.5rem">Sport Pages: status box and registration button</h3>
        <p style="font-size:.82rem;color:var(--muted);margin-bottom:.4rem">The yellow box at the top of each sport page (for example "Registration is closed"). Leave a page blank to show its standard message. Tick Hide to remove the box. The registration button switches between &quot;Register now&quot; and &quot;Registration coming soon&quot; below.</p>
        <p style="font-size:.82rem;color:var(--muted);margin-bottom:1.25rem">Also editable for the sport pages: the banner photo (<b>Sport Tiles</b> tab), fees (<b>Prices</b> tab) and the schedule &amp; standings link (<b>Standings</b> tab).</p>
        <div id="sportpages-editor"></div>
        <button class="btn-add" onclick="saveSportNotices()" style="margin-top:1rem">Save Status Boxes</button>
      </div>

"""
    s = s.replace("      <!-- Standings embed codes -->", panel + "      <!-- Standings embed codes -->", 1)
    s = s.replace("  if (id === 'tiles-adm') renderAdminTiles();", "  if (id === 'tiles-adm') renderAdminTiles();\n  if (id === 'sportpages-adm') loadSportPagesAdmin();", 1)
    admin_js = r"""
// --- SPORT PAGE STATUS BOXES (admin) ---
const SPORT_PAGE_LIST = [
  ['basketball', 'Basketball', 'Winter basketball registration is closed. The season is underway. Spring registration dates are coming soon...'],
  ['baseball', 'Baseball', 'Spring 2027 registration opens in January/February...'],
  ['girls-volleyball', 'Girls Volleyball', 'Registration is open. The 2027 season starts Sunday, January 10...']
];
async function loadSportPagesAdmin() {
  let n = {};
  try { const r = await fetch('sport-notices.php?_=' + Date.now()); if (r.ok) n = await r.json(); } catch (e) {}
  const box = 'width:100%;padding:.5rem;border:1px solid var(--border);border-radius:.4rem;background:var(--bg);color:var(--fg);box-sizing:border-box;font:inherit';
  document.getElementById('sportpages-editor').innerHTML = SPORT_PAGE_LIST.map(([slug, name, std]) => {
    const x = n[slug] || {};
    return `<div style="border:1px solid var(--border);border-radius:.75rem;padding:1rem;margin-bottom:1rem">
      <h4 style="font-weight:700;margin-bottom:.6rem">${name} page <a href="${slug}.html" target="_blank" style="font-size:.78rem;font-weight:600;margin-left:.5rem">view page ↗</a></h4>
      <div class="form-group"><label>Bold lead-in (optional)</label><input id="sn-${slug}-title" value="${escHtml(x.title || '')}" placeholder="Registration is closed." style="${box}"></div>
      <div class="form-group"><label>Message</label><textarea id="sn-${slug}-text" rows="2" placeholder="Standard message: ${escHtml(std)}" style="${box}">${escHtml(x.text || '')}</textarea></div>
      <div class="form-group" style="display:grid;grid-template-columns:1fr 2fr;gap:.6rem">
        <div><label>Link text (optional)</label><input id="sn-${slug}-linklabel" value="${escHtml(x.linkLabel || '')}" placeholder="Register now" style="${box}"></div>
        <div><label>Link address</label><input id="sn-${slug}-link" value="${escHtml(x.link || '')}" placeholder="https://" style="${box}"></div>
      </div>
      <label style="font-size:.85rem"><input type="checkbox" id="sn-${slug}-hidden" ${x.hidden ? 'checked' : ''}> Hide the box on this page</label>
      <div style="border-top:1px solid var(--border);margin-top:.9rem;padding-top:.8rem">
        <div class="form-group"><label>Registration button</label>
          <select id="sn-${slug}-reg" onchange="regSelectChanged('${slug}')" style="${box}">
            <option value="" ${!x.reg ? 'selected' : ''}>Standard (as the page was built)</option>
            <option value="open" ${x.reg === 'open' ? 'selected' : ''}>Open: button says "Register now" and opens the sign-up form</option>
            <option value="closed" ${x.reg === 'closed' ? 'selected' : ''}>Not open: button says "Registration coming soon" and goes to How to register</option>
          </select></div>
        <div class="form-group"><label>Registration link (the SportsEngine form), used when Open</label><input id="sn-${slug}-regurl" value="${escHtml(x.regUrl || '')}" placeholder="https://dwarfgiraffeathleticleague.sportngin.com/register/form/..." style="${box}"></div>
        <div class="form-group"><label>Home page pop-up line when NOT open (optional)</label><input id="sn-${slug}-popuptext" value="${escHtml(x.popupText || '')}" maxlength="120" placeholder="e.g. registration opens in January/February." style="${box}"></div>
      </div>
    </div>`;
  }).join('');
}
const SPORT_REG_DEFAULT = {
  'basketball': 'https://dwarfgiraffeathleticleague.sportngin.com/register/form/079996407',
  'girls-volleyball': 'https://dwarfgiraffeathleticleague.sportngin.com/register/form/043108694'
};
function regSelectChanged(slug) {
  const sel = document.getElementById('sn-' + slug + '-reg'), url = document.getElementById('sn-' + slug + '-regurl');
  if (sel.value === 'open' && !url.value.trim() && SPORT_REG_DEFAULT[slug]) url.value = SPORT_REG_DEFAULT[slug];
}
async function saveSportNotices() {
  const data = {};
  SPORT_PAGE_LIST.forEach(([slug]) => {
    const v = id => document.getElementById('sn-' + slug + '-' + id);
    data[slug] = {title: v('title').value, text: v('text').value, linkLabel: v('linklabel').value, link: v('link').value, hidden: v('hidden').checked, reg: v('reg').value, regUrl: v('regurl').value, popupText: v('popuptext').value};
  });
  const form = new FormData();
  form.append('data', JSON.stringify(data));
  try { await adminPost('sport-notices.php', form); showSaved('Saved ✓', true); }
  catch (e) { showSaved('Not saved: ' + e.message, false); }
}

"""
    s = s.replace("function toggleMobileNav(btn){", admin_js + "function toggleMobileNav(btn){", 1)

    # Admin: "Uploads" tab to review photos parents send from upload/ (parent-uploads.php).
    s = s.replace('<button class="admin-tab" onclick="showAdminTab(\'photos\',this)">Photos</button>',
                  '<button class="admin-tab" onclick="showAdminTab(\'photos\',this)">Photos</button>\n        '
                  '<button class="admin-tab" onclick="showAdminTab(\'uploads-adm\',this)">Uploads <span id="pu-badge"></span></button>', 1)
    s = s.replace("      <!-- Sport tile photos -->", UPLOADS_PANEL + "      <!-- Sport tile photos -->", 1)
    s = s.replace("  if (id === 'tiles-adm') renderAdminTiles();", "  if (id === 'tiles-adm') renderAdminTiles();\n  if (id === 'uploads-adm') loadParentUploads();", 1)
    s = s.replace("function toggleMobileNav(btn){", UPLOADS_JS + "function toggleMobileNav(btn){", 1)

    # Sponsor ticker replaces the yellow "3 sports / all ages" bar. Names come from the same
    # sponsor list as the Sponsors page (admin > Sponsors), and link to each sponsor's website.
    a = s.index('<div class="gold-bar">')
    b = s.index("</div>\n  </div>", a) + len("</div>\n  </div>")
    s = s[:a] + ('<div class="gold-bar sponsor-ticker" aria-label="Thank you to our sponsors">'
                 '<span class="ticker-label">Thank you sponsors</span>'
                 '<div class="ticker-viewport"><div class="ticker-track" id="sponsor-ticker"></div></div></div>') + s[b:]
    s = s.replace(".gold-bar{background:var(--brand);padding:1rem 0;color:var(--ink)}", ".gold-bar{background:var(--brand);padding:1rem 0;color:var(--ink)}" + TICKER_CSS, 1)
    old = "  if(hg) hg.innerHTML = chips;"
    assert old in s
    s = s.replace(old, old + TICKER_JS, 1)

    # Deep links: newpage.html#standings-baseball | #standings-basketball | #standings-volleyball
    old = "window.addEventListener('hashchange', () => {\n  const h = location.hash.replace('#','');"
    assert old in s
    s = s.replace(old, """function routeStandingsHash(h) {
  const m = /^standings-(baseball|basketball|volleyball)$/.exec(h);
  if (!m) return false;
  if (currentPage === 'standings') switchStandingsSport(m[1]);
  else { _pendingStandingsSport = m[1]; navigate('standings'); }
  return true;
}
window.addEventListener('hashchange', () => {
  const h = location.hash.replace('#','');
  if (routeStandingsHash(h)) return;""", 1)
    old = "const h = location.hash.replace('#','');\nif(PAGES.includes(h)) navigate(h);"
    assert old in s
    s = s.replace(old, "const h = location.hash.replace('#','');\nif(!routeStandingsHash(h) && PAGES.includes(h)) navigate(h);", 1)

    # Hero sport badges: go to each sport's own page (they used to open the standings tabs).
    for key, page, label in [("baseball", "baseball.html", "Baseball"), ("basketball", "basketball.html", "Basketball"),
                             ("volleyball", "girls-volleyball.html", "Girls Volleyball")]:
        old_re = re.compile(r'<a class="(sport-badge s[a-z]+)" href="javascript:void\(0\)" onclick="navigateStandings\(\'' + key + r'\'\)" title="[^"]*"')
        assert old_re.search(s), key
        s = old_re.sub(lambda m: f'<a class="{m.group(1)}" href="{page}" title="{label} details and registration"', s, count=1)
    assert s.count("Schedule &amp; Standings</span></a>") >= 3
    s = s.replace('<span style="font-size:.7em;opacity:.75">Schedule &amp; Standings</span></a>',
                  '<span style="font-size:.7em;opacity:.75">Learn More</span></a>')

    # Plain HTML links under the sports grid, so search engines see them without running JS.
    links = " · ".join(f'<a href="{slug}.html" style="color:var(--primary);font-weight:700">{icon} Youth {name.lower()} in Whitestone</a>'
                       if name != "Girls Volleyball" else
                       f'<a href="{slug}.html" style="color:var(--primary);font-weight:700">{icon} Girls volleyball in Queens</a>'
                       for slug, name, icon in SPORTS)
    old = '<div class="sports-grid" id="sports-grid"></div>'
    assert old in s
    s = s.replace(old, old + f'\n      <p style="margin-top:1.25rem;text-align:center;font-size:.95rem">{links}</p>', 1)

    # Footer on every SPA view: links to the sport pages.
    foot_links = ('<span class="footer-sports">' + " · ".join(
        f'<a href="{slug}.html" style="color:inherit">{name}</a>' for slug, name, _ in SPORTS) + "</span>")
    foot_links += '<span class="footer-sports"><a href="upload/" style="color:inherit">Share photos</a></span>'
    s = s.replace('<span>149-50 15th Road, Whitestone, NY 11357 · 718-746-1539 · dgsportsinfo@gmail.com</span>',
                  '<span>149-50 15th Road, Whitestone, NY 11357 · 718-746-1539 · dgsportsinfo@gmail.com</span>\n      ' + foot_links)
    # One footer everywhere: jay.html gives the other SPA views (Photos, Standings, Promotions...)
    # a cut-down footer. Copy the home footer onto each of them. Contact keeps its own on purpose.
    foots = list(re.finditer(r'  <footer class="site-footer">.*?</footer>', s, re.S))
    canon = foots[0].group(0)
    assert "navigate('admin')" in canon and "Share photos" in canon
    # The Admin link stays on the home view only (Richie, Dec 14).
    canon = re.sub(r"\n\s*<a [^>]*navigate\('admin'\)[^>]*>Admin</a>", "", canon)
    assert "Admin</a>" not in canon
    for m in reversed(foots[1:]):
        view = re.findall(r'<div id="page-([a-z]+)" class="page', s[:m.start()])[-1]
        if view != "contact":
            s = s[:m.start()] + canon + s[m.end():]
    # Remove ties to the old WordPress site; add favicon + twitter card
    s = s.replace("https://dwarfgiraffe.com/wp-content/uploads/2016/05/slide-01.jpg", "img/hero-building-wide.webp")
    s = s.replace('const IMG = "https://dwarfgiraffe.com/wp-content/uploads/2016";\n', "")
    s = s.replace('<link rel="canonical" href="https://dwarfgiraffe.com/">',
        '<link rel="canonical" href="https://dwarfgiraffe.com/">\n<link rel="icon" type="image/png" href="favicon.png">\n<link rel="apple-touch-icon" href="apple-touch-icon.png">\n'
        '<meta name="twitter:card" content="summary">\n<meta name="twitter:title" content="Dwarf Giraffe Athletic League | Whitestone, Queens">\n'
        '<meta name="twitter:description" content="Youth baseball, basketball and girls volleyball in Whitestone, Queens since 1955.">\n'
        '<meta name="twitter:image" content="https://dwarfgiraffe.com/img/dg-logo.png">')
    s = s.replace('        <h3 style="font-weight:700;margin-bottom:1rem">Export Data</h3>', BACKUP_BOX, 1)
    s = s.replace("// --- REGISTRATION POP-UP", BACKUP_JS + "// --- REGISTRATION POP-UP", 1)
    # Only the home hero keeps an <h1>; other SPA views use <h2> (same look)
    head, sep, tail = s.partition("</h1>")
    tail = re.sub(r"<h1( class=\"font-display\"[^>]*)>(.*?)</h1>", r"<h2\1>\2</h2>", tail, flags=re.S)
    s = head + sep + tail
    s = s.replace(".inner-hero h1{", ".inner-hero h1,.inner-hero h2.font-display{", 1)
    s = lean_home(s)
    # House style: no hyphen in the league name; stat card uses DG navy
    s = s.replace("Dwarf-Giraffe", "Dwarf Giraffe")
    s = s.replace(".stat-card{background:var(--ink);", ".stat-card{background:#001958;")
    open(os.path.join(ROOT, HOME), "w", encoding="utf-8").write(s)
    return s


HOME_EVENTS_JS = r"""
// --- HOME: next 1-2 events (same list as Admin > Events; dates are free text like "October 31" or "May") ---
const MONTHS = ['jan','feb','mar','apr','may','jun','jul','aug','sep','oct','nov','dec'];
function renderHomeEvents() {
  const box = document.getElementById('home-events'), list = document.getElementById('home-events-list');
  if (!box || !list) return;
  const now = new Date(), cm = now.getMonth(), cd = now.getDate();
  const ranked = (DGData.events || []).map(e => {
    const m = /\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?(?:\s+(\d{1,2}))?/i.exec(e.date || '');
    if (!m) return null;
    const mi = MONTHS.indexOf(m[1].toLowerCase()), day = m[2] ? +m[2] : 0;
    let ahead = (mi - cm + 12) % 12;
    if (ahead === 0 && day && day < cd) ahead = 12;   // earlier this month: next year
    return {e, key: ahead * 40 + day};
  }).filter(Boolean).sort((a, b) => a.key - b.key).slice(0, 2);
  if (!ranked.length) { box.style.display = 'none'; return; }
  box.style.display = '';
  list.innerHTML = ranked.map(({e}) => `
    <div class="event-item">
      <div class="event-dot"></div>
      <div class="event-info">
        <div class="event-name">${escHtml(e.name)}</div>
        <div class="event-date">${escHtml(e.date)}${e.description ? ' — ' + escHtml(e.description) : ''}</div>
      </div>
    </div>`).join('');
}
"""


def lean_home(s):
    """Home page links out to the standalone pages instead of repeating them."""
    # Sponsors: keep the ticker, drop the full sponsor grid, link to sponsors.html under the ticker.
    a = s.index('<section class="section sponsors-section" id="sponsors-home">')
    b = s.index("</section>", a) + len("</section>")
    s = s[:a] + s[b:]
    tk = '<div class="ticker-track" id="sponsor-ticker"></div></div></div>'
    assert tk in s
    s = s.replace(tk, tk + '\n  <div class="wrap" style="text-align:right;padding-top:.5rem">'
                  '<a href="sponsors.html" style="font-size:.85rem;font-weight:700;color:var(--primary)">See all sponsors →</a></div>', 1)

    # About: one sentence + links to about.html and board.html. Keep the 50+ years stat card.
    a = s.index('<div class="about-text">')
    b = s.index("Our history &amp; building →</a>", a) + len("Our history &amp; building →</a>")
    s = s[:a] + ('<div class="about-text">\n          <p>Run by Whitestone neighbors, the Dwarf Giraffe Athletic League teaches good sportsmanship through organized sports, for every age and skill level.</p>\n        </div>\n'
                 '        <div style="display:flex;gap:1.5rem;flex-wrap:wrap">'
                 '<a href="about.html" class="link-arrow">Our full story →</a>'
                 '<a href="board.html" class="link-arrow">Meet our board →</a></div>') + s[b:]

    # Events: next 1-2 upcoming (from the admin Events list), then a link to events.html.
    old = '  <section class="section">\n    <div class="wrap">\n      <div class="contact-cta">'
    assert old in s
    s = s.replace(old, '  <section class="section" id="home-events" style="display:none">\n    <div class="wrap">\n'
                  '      <h2 class="section-title font-display">Coming <span class="accent">up</span></h2>\n'
                  '      <div class="event-list" id="home-events-list" style="margin-top:1.25rem"></div>\n'
                  '      <a href="events.html" class="link-arrow">See all events →</a>\n'
                  '    </div>\n  </section>\n\n' + old, 1)
    old = "function renderEvents() {\n"
    assert old in s
    s = s.replace(old, HOME_EVENTS_JS + old + "  renderHomeEvents();\n", 1)
    # Top nav (every SPA view's header): Events, Sponsors and About go to the standalone pages.
    for view, page in [("events", "events.html"), ("sponsors", "sponsors.html"), ("about", "about.html")]:
        old = f'<a href="javascript:void(0)" onclick="navigate(\'{view}\')">'
        assert s.count(old) >= 8, view
        s = s.replace(old, f'<a href="{page}">')
    # Board joins the top nav, right after About.
    s = s.replace('<a href="about.html">About</a>', '<a href="about.html">About</a>\n        <a href="board.html">Board</a>')
    # Founding year: 1955, to match the schema and the rest of the site.
    assert "since 1956</span></h2>" in s
    s = s.replace("since 1956</span></h2>", "since 1955</span></h2>", 1)
    # 50th anniversary was 2005 (stat card + About history; about.html is built from this page).
    for old, new in [("In 2006 the Dwarf", "In 2005 the Dwarf"), ("In <strong>2006</strong>, DG celebrated", "In <strong>2005</strong>, DG celebrated")]:
        assert old in s, old
        s = s.replace(old, new)
    # Home top nav = the same sticky navy bar (logo, Home link, links, Register) as every other page.
    # jay.html's home header was a separate title bar with the links floating over the hero photo.
    a = s.index('<header class="site-header" id="main-header">')
    b = s.index("</header>", a) + len("</header>")
    c = s.index('<header class="site-header sticky">', b)
    d = s.index("</header>", c) + len("</header>")
    s = s[:a] + s[c:d] + s[b:]
    # Hero logo + league name: centered and bigger (Richie, Dec 14).
    old = ".hero-logo-wrap{margin-bottom:1.75rem;display:flex;align-items:center;gap:1.5rem;flex-wrap:wrap}"
    assert old in s
    s = s.replace(old, old + "\n.hero-logo-wrap{justify-content:center;gap:2rem}"
                  "\n.hero-logo-wrap .hero-logo{width:150px;height:150px;padding:10px}"
                  "\n.hero-logo-wrap .hero-org-name{font-size:1.9rem;max-width:none}"
                  "\n.hero-logo-wrap .hero-org-name small{font-size:.85rem!important}"
                  "\n@media(max-width:680px){.hero-logo-wrap{gap:1.1rem}.hero-logo-wrap .hero-logo{width:110px;height:110px;padding:7px}"
                  ".hero-logo-wrap .hero-org-name{font-size:1.35rem}.hero-logo-wrap .hero-org-name small{font-size:.65rem!important}}", 1)
    # The nav bar is no longer drawn over the hero, so the hero needs far less top padding.
    old = ".hero-body{position:relative;z-index:2;padding-block:8rem 7rem}"
    assert old in s
    s = s.replace(old, ".hero-body{position:relative;z-index:2;padding-block:2.5rem 7rem}", 1)
    return s


# ----------------------------------------------------------------------------- sport pages
def extract_css(jay):
    """Reuse jay.html's own stylesheet so the sport pages look like the rest of the site."""
    a = jay.index("<style")
    b = jay.index("</style>", a) + len("</style>")
    return jay[a:b]


TICKER_CSS = """
.sponsor-ticker{display:flex;align-items:stretch;padding:0;overflow:hidden;border-top:3px solid var(--primary);border-bottom:3px solid var(--primary)}
.ticker-label{flex:none;background:var(--primary);color:var(--brand);font-family:inherit;font-weight:700;font-size:.8rem;text-transform:uppercase;letter-spacing:.06em;padding:.85rem 1.1rem;display:flex;align-items:center;white-space:nowrap}
.ticker-viewport{flex:1;overflow:hidden;display:flex;align-items:center}
.ticker-track{display:flex;width:max-content;animation:dg-ticker var(--ticker-time,120s) linear infinite}
.sponsor-ticker:hover .ticker-track,.sponsor-ticker:focus-within .ticker-track{animation-play-state:paused}
.ticker-item{display:inline-flex;align-items:center;padding:.85rem 0;font-family:inherit;font-weight:600;font-size:.92rem;color:var(--ink);text-decoration:none;white-space:nowrap}
.ticker-item::after{content:"\\2605";margin:0 1.1rem;color:var(--primary);font-size:.8rem}
a.ticker-item:hover{text-decoration:underline}
@keyframes dg-ticker{to{transform:translateX(-50%)}}
@media (prefers-reduced-motion:reduce){.ticker-viewport{overflow-x:auto}.ticker-track{animation:none}}
@media (max-width:560px){.ticker-label{font-size:.7rem;padding:.7rem .7rem}}
"""

TICKER_JS = """
  const tk = document.getElementById('sponsor-ticker');
  if (tk) {
    const items = DGData.sponsors.map(s => /^https?:\\/\\//i.test(s.url || '')
      ? `<a href="${escHtml(s.url)}" target="_blank" rel="noopener noreferrer" class="ticker-item">${escHtml(s.name)}</a>`
      : `<span class="ticker-item">${escHtml(s.name)}</span>`).join('');
    tk.innerHTML = items + items;               // list twice so the loop has no gap
    tk.style.setProperty('--ticker-time', Math.max(40, DGData.sponsors.length * 3.5) + 's');
  }"""

PHOTO_KEY = {"basketball": "basketball", "baseball": "baseball", "girls-volleyball": "volleyball"}

# Runs in the visitor's browser. Pulls whatever the admin saved on the server:
#   sport-photos.json   banner photo (set in admin > Sport Tiles)
#   content.php         division fees (admin > Prices)
#   sport-notices.php   the yellow status box (admin > Sport Pages)
# If a file is missing (for example when previewing locally) the page keeps the text written in its HTML.
PAGE_JS = """<script>
(function () {
  var slug = document.body.getAttribute('data-sport'), photoKey = document.body.getAttribute('data-photo');
  function get(u) {
    return fetch(u + (u.indexOf('?') < 0 ? '?' : '&') + '_=' + Date.now())
      .then(function (r) { return r.ok ? r.json() : null; }).catch(function () { return null; });
  }
  get('sport-photos.json').then(function (m) {
    var img = document.getElementById('sport-banner');
    if (img && m && m[photoKey]) img.src = m[photoKey];
  });
  get('content.php').then(function (c) {
    if (!c || !c.fees) return;
    document.querySelectorAll('[data-fee]').forEach(function (e) {
      var k = e.getAttribute('data-fee');
      if (Object.prototype.hasOwnProperty.call(c.fees, k)) e.textContent = c.fees[k] || '\u2014';
    });
  });
  // Registration status set in admin > Sport Pages: 'open' (with a link) or 'closed'. Blank = page as built.
  function applyReg(x) {
    if (!x || (x.reg !== 'open' && x.reg !== 'closed')) return;
    var open = x.reg === 'open' && x.regUrl;
    document.querySelectorAll('.reg-btn').forEach(function (b) {
      b.textContent = open ? 'Register now' : 'Registration coming soon';
      b.setAttribute('href', open ? x.regUrl : '#register');
      if (open) { b.setAttribute('target', '_blank'); b.setAttribute('rel', 'noopener'); } else { b.removeAttribute('target'); }
    });
    var h = document.getElementById('hdr-register');
    if (h) { h.setAttribute('href', open ? x.regUrl : '#register'); if (open) h.setAttribute('target', '_blank'); else h.removeAttribute('target'); }
    document.querySelectorAll('[data-reg-open-text]').forEach(function (p) {
      if (!open) return;
      p.textContent = 'Registration is open. Sign up online through ';
      var a = document.createElement('a'); a.href = x.regUrl; a.textContent = 'SportsEngine'; p.appendChild(a); p.appendChild(document.createTextNode('.'));
    });
    document.querySelectorAll('[data-reg-closed-text]').forEach(function (p) {
      if (!open) p.textContent = 'Registration is closed right now. Check back soon for the next dates.';
    });
  }
  get('sport-notices.php').then(function (n) {
    var el = document.getElementById('sport-notice'), x = n && n[slug];
    applyReg(x);
    if (!el || !x) return;
    if (x.hidden) { el.style.display = 'none'; return; }
    el.textContent = '';
    if (x.title) { var b = document.createElement('b'); b.textContent = x.title; el.appendChild(b); el.appendChild(document.createTextNode(' ')); }
    el.appendChild(document.createTextNode(x.text || ''));
    if (x.link) { el.appendChild(document.createTextNode(' ')); var a = document.createElement('a'); a.href = x.link; a.textContent = x.linkLabel || 'Learn more'; el.appendChild(a); }
  });
})();
</script>"""

PAGE_CSS = """
<style>
.sp{max-width:960px;margin:0 auto;padding:2rem 1.25rem 3rem;color:var(--fg);line-height:1.65}
.sp .kick{display:inline-block;background:var(--brand);color:var(--ink);font-weight:700;font-size:.75rem;letter-spacing:.1em;text-transform:uppercase;padding:.25rem .7rem;border-radius:.3rem}
.sp h1{font-family:'Space Grotesk',sans-serif;font-size:clamp(2rem,5vw,3rem);line-height:1.1;margin:.6rem 0 .5rem;color:var(--primary)}
.sp h2{font-family:'Space Grotesk',sans-serif;font-size:1.6rem;margin:2.25rem 0 .6rem;color:var(--primary)}
.sp h2::after{content:"";display:block;width:56px;height:4px;background:var(--brand);margin-top:.35rem;border-radius:2px}
.sp h3{font-size:1.05rem;margin:1rem 0 .2rem}
.sp .lead{font-size:1.15rem;color:var(--muted)}
.sp .hero-img{width:100%;max-height:420px;object-fit:cover;border-radius:var(--radius,14px);margin:1.25rem 0}
.sp .cta{display:inline-block;background:var(--primary);color:#fff;font-weight:700;padding:.75rem 1.4rem;border-radius:9999px;text-decoration:none;margin:.3rem .5rem .3rem 0}
.sp .cta.alt{background:var(--brand);color:var(--ink)}
.sp table{width:100%;border-collapse:collapse;font-size:.95rem;margin:.5rem 0 1rem}
.sp th{background:var(--primary);color:#fff;text-align:left;padding:.55rem .7rem}
.sp td{border-bottom:1px solid var(--border);padding:.55rem .7rem;vertical-align:top}
.sp tr:nth-child(even) td{background:var(--card)}
.sp .note{background:#fff7c2;color:#111827;border-left:5px solid var(--brand);padding:.7rem 1rem;border-radius:.4rem}
.sp details{border-bottom:1px solid var(--border);padding:.7rem 0}
.sp summary{font-weight:700;cursor:pointer}
.sp a{color:var(--primary)}
.sp .crumbs{font-size:.85rem;color:var(--muted)}
.sp .crumbs a{color:var(--muted)}
.sp .others{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:1rem}
.sp .others a{display:block;border:1px solid var(--border);border-radius:var(--radius,14px);padding:1rem;font-weight:700;text-decoration:none;background:var(--card)}
.sp-table-wrap{overflow-x:auto}
.sp .contact{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,400px),1fr));gap:1rem;margin:.75rem 0 1rem}
.sp .ccard{display:flex;align-items:center;gap:.9rem;border:1px solid var(--border);border-left:5px solid var(--brand);border-radius:var(--radius,14px);padding:.9rem 1rem;background:var(--card);text-decoration:none;color:var(--fg)}
.sp .ccard:hover{border-left-color:var(--primary)}
.sp .ccard .cico{font-size:1.6rem;line-height:1}
.sp .ccard small{display:block;color:var(--muted);font-size:.78rem;text-transform:uppercase;letter-spacing:.05em}
.sp .ccard b{display:block;color:var(--primary);font-size:1rem;overflow-wrap:anywhere}
</style>
"""

UPLOADS_PANEL = """      <!-- Parent photo uploads -->
      <div id="admin-uploads-adm" class="admin-panel">
        <h3 style="font-weight:700;margin-bottom:.5rem">Parent Uploads</h3>
        <p style="font-size:.82rem;color:var(--muted);margin-bottom:.4rem">Photos parents send from the <a href="upload/" target="_blank">Share photos page ↗</a>. They are private until you act on them. Every parent ticked the consent box.</p>
        <p style="font-size:.82rem;color:var(--muted);margin-bottom:1rem"><b>Add to album</b> moves the photo into an album so it shows in the site's photo gallery (create the album in the <b>Photos</b> tab first). <b>Delete</b> removes it for good. <b>Full size</b> opens it so you can save it for social media.</p>
        <button class="btn-add" style="margin:0 0 1rem" onclick="loadParentUploads()">↻ Refresh</button>
        <div id="pu-list"><p style="color:var(--muted);font-size:.85rem">Loading…</p></div>
      </div>

"""

UPLOADS_JS = r"""
// --- PARENT PHOTO UPLOADS (admin > Uploads) ---
let PU_DATA = null;
async function puPost(action, extra) {
  const form = new FormData();
  form.append('action', action);
  Object.entries(extra || {}).forEach(([k, v]) => form.append(k, v));
  return adminPost('parent-uploads.php', form);
}
function puAlbumOptions(sport) {
  const pref = sport === 'volleyball' ? 'girls-volleyball' : sport;
  const dirs = [...new Set((DGData.photos || []).map(p => p.dir).filter(Boolean))].sort((a, b) =>
    (b.startsWith(pref + '/') - a.startsWith(pref + '/')) || a.localeCompare(b));
  if (!dirs.length) return '<option value="">No albums yet: create one in the Photos tab</option>';
  return '<option value="">Add to album…</option>' + dirs.map(d => `<option value="${escHtml(d)}">${escHtml(d.replace(/\//g, ' › '))}</option>`).join('');
}
function renderParentUploads() {
  const box = document.getElementById('pu-list'), badge = document.getElementById('pu-badge');
  if (!PU_DATA) return;
  const total = Object.values(PU_DATA.uploads).reduce((n, l) => n + l.length, 0);
  if (badge) badge.textContent = total ? '(' + total + ')' : '';
  box.innerHTML = Object.entries(PU_DATA.sports).map(([sport, label]) => {
    const list = PU_DATA.uploads[sport] || [];
    const opts = puAlbumOptions(sport);
    return `<div style="border:1px solid var(--border);border-radius:.75rem;padding:1rem;margin-bottom:1rem">
      <h4 style="font-weight:700;margin-bottom:.6rem">${escHtml(label)} <span style="color:var(--muted);font-weight:500">(${list.length} waiting)</span></h4>
      ${list.length ? `<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:.75rem">${list.map(u => `
        <div id="pu-${u.id}" style="border:1px solid var(--border);border-radius:.6rem;overflow:hidden;background:var(--bg)">
          <img src="${u.thumb}" alt="" style="width:100%;aspect-ratio:4/3;object-fit:cover;display:block;cursor:zoom-in" onclick="puFull('${u.id}')">
          <div style="padding:.5rem;font-size:.75rem;color:var(--muted)">${escHtml(u.at || '')}${u.name ? ' · ' + escHtml(u.name) : ''}</div>
          <div style="padding:0 .5rem .5rem;display:flex;flex-direction:column;gap:.35rem">
            <select onchange="puMove('${u.id}', this)" style="width:100%;padding:.35rem;border:1px solid var(--border);border-radius:.4rem;font-size:.78rem;background:var(--bg);color:var(--fg)">${opts}</select>
            <div style="display:flex;gap:.35rem">
              <button class="btn-del" style="flex:1;border-color:var(--primary);color:var(--primary)" onclick="puFull('${u.id}')">Full size</button>
              <button class="btn-del" style="flex:1" onclick="puDelete('${u.id}')">Delete</button>
            </div>
          </div>
        </div>`).join('')}</div>` : '<p style="color:var(--muted);font-size:.85rem">No new photos.</p>'}
    </div>`;
  }).join('');
}
async function loadParentUploads() {
  const box = document.getElementById('pu-list');
  try { PU_DATA = await puPost('list'); renderParentUploads(); }
  catch (e) { if (box) box.innerHTML = `<p style="color:#b91c1c;font-size:.85rem">Could not load uploads: ${escHtml(e.message)}</p>`; }
}
async function puFull(id) {
  const win = window.open('', '_blank');
  const form = new FormData();
  form.append('action', 'image'); form.append('id', id); form.append('pw', document.getElementById('admin-pw').value);
  try {
    const r = await fetch('parent-uploads.php', {method: 'POST', body: form});
    if (!r.ok) throw new Error('HTTP ' + r.status);
    const url = URL.createObjectURL(await r.blob());
    if (win) win.location = url; else window.open(url, '_blank');
  } catch (e) { if (win) win.close(); alert('Could not open the photo: ' + e.message); }
}
function puDrop(id) {
  Object.keys(PU_DATA.uploads).forEach(s => { PU_DATA.uploads[s] = PU_DATA.uploads[s].filter(u => u.id !== id); });
  renderParentUploads();
}
async function puDelete(id) {
  if (!confirm('Delete this photo for good?')) return;
  try { await puPost('delete', {id}); puDrop(id); showSaved('Photo deleted', true); }
  catch (e) { showSaved('Not deleted: ' + e.message, false); }
}
async function puMove(id, sel) {
  const album = sel.value;
  if (!album) return;
  if (!confirm('Add this photo to the album "' + album.replace(/\//g, ' › ') + '"? It will show on the website.')) { sel.value = ''; return; }
  sel.disabled = true;
  try {
    await puPost('move', {id, album});
    puDrop(id);
    showSaved('Added to album ✓', true);
    if (typeof loadServerPhotos === 'function') loadServerPhotos();
  } catch (e) { sel.disabled = false; sel.value = ''; showSaved('Not moved: ' + e.message, false); }
}
"""

NAV = [("Home", HOME), ("Sports", HOME + "#sports"), ("Standings", HOME + "#standings"), ("Events", "events.html"),
       ("Photos", HOME + "#photos"), ("Promotions", HOME + "#promos"), ("Sponsors", "sponsors.html"),
       ("About", "about.html"), ("Board", "board.html"), ("Contact", HOME + "#contact")]


def header(reg_url):
    nav = "\n        ".join(f'<a href="{u}">{n}</a>' for n, u in NAV)
    return f"""<header class="site-header sticky">
    <div class="wrap">
      <a href="{HOME}" class="logo-link"><img src="img/dg-logo.png" alt="Dwarf Giraffe Athletic League logo" width="44" height="44"><span class="logo-name">Dwarf Giraffe</span></a>
      <nav class="main-nav">
        {nav}
        <button class="nav-close-btn" onclick="this.parentNode.classList.remove('open');document.body.style.overflow=''" aria-label="Close menu">✕</button>
      </nav>
      <button class="nav-toggle" onclick="var n=this.closest('header').querySelector('.main-nav');n.classList.toggle('open');document.body.style.overflow=n.classList.contains('open')?'hidden':''" aria-label="Open menu">☰</button>
      <a href="{reg_url}" class="btn-register" id="hdr-register">Register</a>
    </div>
  </header>"""


def footer():
    sports = " · ".join(f'<a href="{s}.html" style="color:inherit">{n}</a>' for s, n, _ in SPORTS)
    return f"""<footer class="site-footer">
    <div class="wrap">
      <div class="footer-brand"><a href="{HOME}" style="display:flex;align-items:center;gap:.6rem;color:inherit;text-decoration:none"><img class="footer-logo-img" src="img/dg-logo.png" alt="Dwarf Giraffe Athletic League logo"><span class="footer-name">Dwarf Giraffe Athletic League</span></a></div>
      <span>149-50 15th Road, Whitestone, NY 11357 · {PHONE} · {EMAIL}</span>
      <span class="footer-sports">{sports}</span>
      <span class="footer-sports"><a href="upload/" style="color:inherit">Share photos</a></span>
    </div>
  </footer>"""


REG_FAQ = {"How do I register?", "When does spring registration open?"}


def faq(items):
    return "\n".join(f"<details><summary>{esc(q)}</summary><p{' data-reg-open-text' if q in REG_FAQ else ''}>{a}</p></details>"
                      for q, a in items)


def table(cols, rows):
    head = "".join(f"<th>{c}</th>" for c in cols)
    body = "\n".join("<tr>" + "".join(f"<td>{c}</td>" for c in r) + "</tr>" for r in rows)
    return f'<div class="sp-table-wrap"><table><thead><tr>{head}</tr></thead><tbody>\n{body}\n</tbody></table></div>'


def contact_and_others(slug):
    se = SPORT_EMAIL[slug]
    sport_word = slug.replace('girls-', '').replace('-', ' ')
    others = "\n".join(f'<a href="{s}.html">{i} {n} →</a>' for s, n, i in SPORTS if s != slug)
    return f"""
<h2>Questions?</h2>
<div class="contact">
<a class="ccard" href="mailto:{se}"><span class="cico">✉️</span><span><small>Email our {sport_word} team</small><b>{se}</b></span></a>
<a class="ccard" href="tel:7187461539"><span class="cico">📞</span><span><small>Call us</small><b>{PHONE}</b></span></a>
<a class="ccard" href="mailto:{EMAIL}"><span class="cico">📧</span><span><small>Anything else</small><b>{EMAIL}</b></span></a>
<a class="ccard" href="https://www.google.com/maps/search/?api=1&amp;query=149-50+15th+Road,+Whitestone,+NY+11357" target="_blank" rel="noopener"><span class="cico">📍</span><span><small>Dwarf Giraffe Athletic League</small><b>149-50 15th Road<br>Whitestone, NY 11357</b></span></a>
</div>
<p><a class="cta alt" href="{HOME}#contact">Send us a message</a></p>
<h2>Other DG sports</h2>
<div class="others">
{others}
</div>"""


def program_schema(slug, name, sport, desc, amin, amax, extra=None):
    d = {"@type": "SportsOrganization", "@id": f"{SITE}/{slug}.html#program", "name": f"Dwarf Giraffe {name}",
         "sport": sport, "description": desc, "url": f"{SITE}/{slug}.html",
         "parentOrganization": {"@id": SITE + "/#organization", "name": "Dwarf Giraffe Athletic League"},
         "address": ADDR, "telephone": PHONE, "email": SPORT_EMAIL[slug], "areaServed": AREAS,
         "audience": {"@type": "PeopleAudience", "suggestedMinAge": amin, "suggestedMaxAge": amax}}
    if extra:
        d.update(extra)
    return d


def crumbs_schema(slug, name):
    return {"@type": "BreadcrumbList", "itemListElement": [
        {"@type": "ListItem", "position": 1, "name": "Home", "item": SITE + "/"},
        {"@type": "ListItem", "position": 2, "name": name, "item": f"{SITE}/{slug}.html"}]}


GYM = {"@type": "SportsActivityLocation", "name": "Dwarf Giraffe gym (former Rialto Theater)", "address": ADDR, "geo": GEO}

PAGES = []

# ---- Basketball (divisions/fees from jay.html; days from the current site)
def bbfee(group, key, val):
    return fee(f"Basketball|{group}|{key}", val)


bb_rows = [("Instructional (co-ed)", "4–6", "", "Saturday mornings", bbfee("Fall & Winter", "Instructional", "$175")),
           ("Mites (co-ed)", "7–8", "", "Saturday afternoons", bbfee("Fall & Winter", "Mites", "$220")),
           ("Boys Bantam", "9–10", "", "Sunday afternoons or Monday evenings", bbfee("Fall & Winter", "Boys Bantam", "$220")),
           ("Boys Minors", "11–12", "1/1/14 – 12/31/15", "Sunday mornings or Thursday evenings", bbfee("Fall & Winter", "Boys Minors", "$220")),
           ("Boys Majors", "13–14", "1/1/12 – 12/31/13", "Thursday evenings", bbfee("Fall & Winter", "Boys Majors", "$220")),
           ("Boys High School", "15–17", "1/1/09 – 12/31/11", "Wednesday evenings", bbfee("Fall & Winter", "Boys High School", "$220")),
           ("Girls Minors", "9–10", "1/1/16 – 12/31/17", "Friday evenings", bbfee("Fall & Winter", "Girls Minors", "$220")),
           ("Girls Majors", "11–13", "1/1/13 – 12/31/15", "Friday evenings", bbfee("Fall & Winter", "Girls Majors", "$220"))]
bb_faq = [("What ages can play DG basketball?",
           "Kids ages 4 to 17. Instructional (4–6) and Mites (7–8) are co-ed. From age 9 there are separate boys and girls divisions."),
          ("Where are games played?",
           "In our own gym at 149-50 15th Road in Whitestone, the old Rialto Theater, which the league has owned since 1966."),
          ("How much does basketball cost?",
           "The fee for each division is in the tables above, for both the fall/winter and spring seasons."),
          ("Can I watch games online?",
           'Yes. Many basketball games are streamed live on our <a href="https://www.youtube.com/@dgsports2698">YouTube channel</a>.'),
          ("How do I register?",
           f'Winter registration is closed. Spring registration dates are coming soon and registration will be online through SportsEngine. Call {PHONE} or email <a href="mailto:basketball@dwarfgiraffe.com">basketball@dwarfgiraffe.com</a> with questions.')]
PAGES.append(dict(
    slug="basketball", name="Basketball", reg=HOME + "#sports",
    title="Youth Basketball in Whitestone, Queens | Dwarf Giraffe",
    desc="Boys and girls basketball for ages 4–17 in Whitestone, Queens, played in our own gym. Fall/winter and spring seasons. See divisions, fees and how to register.",
    img=("img/sports/youth-basketball-whitestone-queens.webp", "Kids playing youth basketball in the Dwarf Giraffe gym in Whitestone, Queens"),
    body=f"""
<span class="kick">Youth basketball · Whitestone, Queens</span>
<h1>Youth Basketball in Whitestone, Queens</h1>
<p class="lead">Boys and girls basketball for kids ages 4–17, played in-house at our own gym on 15th Road. Run by the Dwarf Giraffe Athletic League, a Whitestone tradition since 1955.</p>
<p class="note" id="sport-notice"><b>Winter basketball registration is closed.</b> The season is underway. Spring registration dates are coming soon, so follow us on <a href="https://www.facebook.com/dwarfgiraffe/">Facebook</a> to hear first.</p>
<p><a class="cta reg-btn" href="#register">Registration coming soon</a><a class="cta alt" href="#divisions">Divisions &amp; fees</a><a class="cta alt" href="{HOME}#standings">Schedule &amp; standings</a></p>
<img class="hero-img" src="img/sports/youth-basketball-whitestone-queens.webp" alt="Kids playing youth basketball in the Dwarf Giraffe gym in Whitestone, Queens" width="800" height="600">
<h2>Basketball at Dwarf Giraffe</h2>
<p>DG has been the home of youth basketball in Whitestone for decades. In 1966 the league bought the old Rialto Theater on 15th Road and turned it into the gym we still play in today, so every game is on our own court. Families come from Whitestone, Beechhurst, Malba, College Point, Bayside and Flushing.</p>
<p>Our main season runs through <b>fall and winter</b>, with a shorter <b>spring season</b> from April to June. The youngest players start in co-ed Instructional and Mites. From age 9 there are separate boys and girls divisions, all the way up to high school.</p>
<h2 id="divisions">Fall &amp; winter divisions, days and fees</h2>
{table(["Division", "Ages", "Born", "Plays", "Fee"], bb_rows)}
<p style="font-size:.85rem;color:var(--muted)">Ages as of 12/31/2026.</p>
<h2>Spring season</h2>
<p>April – June</p>
{table(["Division", "Ages", "Fee"], [("Mites (co-ed)", "7–8", bbfee("Spring", "Mites", "$150")), ("Bantam", "9–10", bbfee("Spring", "Bantam", "$150")), ("Minors", "11–12", bbfee("Spring", "Minors", "$150")), ("Majors", "13–14", bbfee("Spring", "Majors", "$150")), ("High School", "15–17", bbfee("Spring", "High School", "$150"))])}
<p class="note"><b>Spring registration:</b> dates coming soon. Follow us on <a href="https://www.facebook.com/dwarfgiraffe/">Facebook</a> to hear first.</p>
<h2 id="register">How to register</h2>
<h3>1. Pick a division</h3><p>Use your child's age as of 12/31/2026 and the tables above.</p>
<h3>2. Sign up online</h3><p data-reg-open-text>Winter registration is closed. Spring registration will be online through SportsEngine once it opens.</p>
<h3>3. Get your team</h3><p>Your coach reaches out with the team schedule before the season starts. Check <a href="{HOME}#standings">schedules &amp; standings</a> during the season.</p>
<h2>Basketball FAQ</h2>
{faq(bb_faq)}
""",
    schema=[program_schema("basketball", "Basketball", "Basketball",
                           "Boys and girls youth basketball for ages 4–17 in Whitestone, Queens, played in the league's own gym.", 4, 17,
                           {"location": GYM}),
            crumbs_schema("basketball", "Basketball")]))

# ---- Baseball (all from jay.html)
BSP = "Spring (Mid April – end of June)"
spring = [("T-Ball", "4–5", "Mon–Fri at 6 PM · Sat 9 AM–3 PM", fee(f"Baseball|{BSP}|T-ball", "$130")),
          ("Mini Mites", "6", "Mon–Fri at 6 PM · Sat 12–5 PM", fee(f"Baseball|{BSP}|Mini Mites", "$150")),
          ("Mites", "7–8", "Every other week Mon–Fri at 6 PM · Sat", fee(f"Baseball|{BSP}|Mites", "$180")),
          ("Minors", "9–10", "Every other week Mon–Fri at 6 PM · Sat", fee(f"Baseball|{BSP}|Minors", "$180")),
          ("Majors", "11–12", "Every other week Mon–Fri at 6 PM · Sat", fee(f"Baseball|{BSP}|Majors", "$180"))]
base_faq = [("What ages can play DG baseball?", "Kids ages 4 to 12, from T-Ball (ages 4–5) up through Majors (ages 11–12)."),
            ("When are the baseball seasons?",
             "Spring runs mid-April to the end of June, summer from July to mid-August, and fall from mid-September to early November."),
            ("How much does baseball cost?", "The spring fee for each division is in the table above."),
            ("Can I watch games online?",
             'Not right now. Baseball games aren\'t streamed at the moment, but we may in the future. Check back, or follow us on <a href="https://www.facebook.com/dwarfgiraffe/">Facebook</a> and our <a href="https://www.youtube.com/@dgsports2698">YouTube channel</a> for news.'),
            ("Where are games played?",
             "DG baseball plays at several fields around Whitestone and northeast Queens. Your coach will tell you where each game is. [FIELD LIST COMING]"),
            ("When does spring registration open?",
             f'In January/February. Call {PHONE} or email <a href="mailto:baseball@dwarfgiraffe.com">baseball@dwarfgiraffe.com</a> and we\'ll let you know.')]
PAGES.append(dict(
    slug="baseball", name="Baseball", reg=HOME + "#sports",
    title="Youth Baseball & T-Ball in Whitestone, NY | Dwarf Giraffe",
    desc="Youth baseball and T-Ball for ages 4–12 in Whitestone, Queens. Spring, summer and fall seasons. See divisions, fees, schedules and how to register.",
    img=("img/sports/youth-baseball-whitestone-queens.webp", "Youth baseball players with the Dwarf Giraffe Athletic League in Whitestone, Queens"),
    body=f"""
<span class="kick">Youth baseball · Whitestone, Queens</span>
<h1>Youth Baseball in Whitestone, Queens</h1>
<p class="lead">Baseball and T-Ball for kids ages 4–12, from T-Ball to Majors. Spring, summer and fall seasons. Fundamentals first, fun always.</p>
<p class="note" id="sport-notice"><b>Spring 2027 registration opens in January/February.</b> Check back soon, or follow us on <a href="https://www.facebook.com/dwarfgiraffe/">Facebook</a> to hear the moment it opens.</p>
<p><a class="cta reg-btn" href="#register">Registration coming soon</a><a class="cta alt" href="#divisions">Divisions &amp; fees</a><a class="cta alt" href="{HOME}#standings">Schedule &amp; standings</a></p>
<img class="hero-img" src="img/sports/youth-baseball-whitestone-queens.webp" alt="Youth baseball players with the Dwarf Giraffe Athletic League in Whitestone, Queens" width="800" height="600">
<h2>Baseball at Dwarf Giraffe</h2>
<p>Dwarf Giraffe started in 1955 when a group of young men who played softball together set up a club for Whitestone kids. Baseball has been at the heart of the league ever since. Today we offer baseball in the spring, summer and fall for kids from Whitestone and nearby neighborhoods like Beechhurst, Malba, College Point, Bayside and Flushing.</p>
<p>Our youngest players start in <b>T-Ball</b>, learning to hit, throw and catch. Kids move up through Mini Mites and Mites into <b>Minors</b> and <b>Majors</b>, where the game gets more competitive.</p>
<h2 id="divisions">Spring season (mid-April – end of June)</h2>
{table(["Division", "Ages", "Schedule", "Fee"], spring)}
<h2>Summer season (July – mid-August)</h2>
{table(["Division", "Ages", "Days"], [("T-Ball", "4–5", "Mon–Thu"), ("Mini Mites", "6", "Mon–Thu"), ("Mites", "7–8", "Mon–Thu"), ("Minors", "9–11", "Mon–Thu")])}
<h2>Fall season (mid-September – early November)</h2>
{table(["Division", "Ages", "Days"], [("T-Ball", "4–5", "Fri &amp; Sat"), ("Mini Mites", "6", "Fri &amp; Sat"), ("Mites", "7–8", "Fri, Sat &amp; maybe Sun"), ("Minors", "9–11", "Fri, Sat &amp; maybe Sun")])}
<p style="font-size:.85rem;color:var(--muted)">Ages as of 12/31/2026.</p>
<h2 id="register">How to register</h2>
<h3>1. Pick a division</h3><p>Use your child's age and the tables above.</p>
<h3>2. Sign up online</h3><p data-reg-open-text>Registration will be online through SportsEngine once it opens.</p>
<h3>3. Get ready for opening day</h3><p>Your coach reaches out with practice and game schedules before the season starts.</p>
<h2>Baseball FAQ</h2>
{faq(base_faq)}
""",
    schema=[program_schema("baseball", "Baseball", "Baseball",
                           "Youth baseball and T-Ball for ages 4–12 in Whitestone, Queens. Spring, summer and fall seasons.", 4, 12),
            crumbs_schema("baseball", "Baseball")]))

# ---- Girls volleyball (current site's season details; birth years corrected per Richie, 2026-12-13)
vb_rows = [("Minors", "11–12", "1/1/14 – 12/31/15", "9 AM and 10 AM", fee("Girls Volleyball||Minors", "$200")),
           ("Majors", "13–14", "1/1/12 – 12/31/13", "11 AM and 12 PM", fee("Girls Volleyball||Majors", "$200")),
           ("High School", "15–18", "1/1/08 – 12/31/11", "1 PM and 2 PM", fee("Girls Volleyball||High School", "$200"))]
vb_faq = [("What ages can play DG girls volleyball?",
           "Girls ages 11 to 18, based on age as of December 31, 2026, in Minors, Majors and High School divisions."),
          ("When does the season start?", "Sunday, January 10, 2027. All games are on Sundays."),
          ("How much does it cost?", "The season fee for each division is in the table above."),
          ("Where are games played?", "All girls volleyball games are in the DG gym at 149-50 15th Road, Whitestone, NY 11357."),
          ("Can I watch games online?",
           'Yes. Volleyball games are streamed live on our <a href="https://www.youtube.com/@dgsports2698">YouTube channel</a>.')]
PAGES.append(dict(
    slug="girls-volleyball", name="Girls Volleyball", reg=VB_REG,
    title="Girls Volleyball in Whitestone, Queens | Dwarf Giraffe",
    desc="Girls volleyball for ages 11–18 in Whitestone, Queens. Minors, Majors and High School divisions, Sunday games in the DG gym. 2027 season starts Jan 10.",
    img=("img/sports/girls-volleyball-whitestone-queens.webp", "Dwarf Giraffe girls volleyball team with trophies in the DG gym, Whitestone, Queens"),
    body=f"""
<span class="kick">Girls volleyball · Whitestone, Queens</span>
<h1>Girls Volleyball in Whitestone, Queens</h1>
<p class="lead">Girls volleyball for ages 11–18 with Minors, Majors and High School divisions. Every game is on a Sunday in the DG gym, and the 2027 season starts January 10.</p>
<p class="note" id="sport-notice"><b>Registration is open.</b> The 2027 season starts Sunday, January 10. Sign up through SportsEngine.</p>
<p><a class="cta reg-btn" href="{VB_REG}">Register now</a><a class="cta alt" href="#divisions">Divisions &amp; times</a><a class="cta alt" href="{HOME}#standings">Schedule &amp; standings</a></p>
<img class="hero-img" src="img/sports/girls-volleyball-whitestone-queens.webp" alt="Dwarf Giraffe girls volleyball team with trophies in the DG gym, Whitestone, Queens" width="516" height="387">
<h2>Girls Volleyball at Dwarf Giraffe</h2>
<p>Dwarf Giraffe has run youth sports in Whitestone, Queens for over 70 years. Girls joined the league in the 1990s, and girls volleyball gives middle school and high school girls a place to learn the game, build skills and confidence, and play with friends from the neighborhood.</p>
<p>Girls are grouped by age into <b>Minors</b>, <b>Majors</b> and <b>High School</b>. All games are on Sundays in our own gym on 15th Road.</p>
<h2 id="divisions">2027 season: divisions, times &amp; fee</h2>
<p>Starts <b>Sunday, January 10, 2027</b> · Sunday games</p>
{table(["Division", "Age on 12/31/2026", "Born", "Sunday game times", "Season fee"], vb_rows)}
<p><a class="cta reg-btn" href="{VB_REG}">Register now</a></p>
<h2 id="register">How to register</h2>
<h3>1. Find her division</h3><p>Use her age on December 31, 2026 and the table above.</p>
<h3>2. Sign up online</h3><p data-reg-closed-text>Registration is through <a href="{VB_REG}">SportsEngine</a>.</p>
<h3>3. Show up January 10</h3><p>Your coach reaches out before opening day with team details.</p>
<h2>Girls volleyball FAQ</h2>
{faq(vb_faq)}
""",
    schema=[program_schema("girls-volleyball", "Girls Volleyball", "Volleyball",
                           "Girls volleyball for ages 11–18 in Whitestone, Queens. Minors, Majors and High School divisions.", 11, 18,
                           {"location": GYM}),
            {"@type": "SportsEvent", "name": "Dwarf Giraffe Girls Volleyball 2027 Season",
             "description": "Girls volleyball for ages 11–18 in Whitestone, Queens. Sunday games in the DG gym.",
             "startDate": "2027-01-10", "eventStatus": "https://schema.org/EventScheduled",
             "eventAttendanceMode": "https://schema.org/OfflineEventAttendanceMode", "sport": "Volleyball",
             "location": GYM, "organizer": {"@id": SITE + "/#organization", "name": "Dwarf Giraffe Athletic League", "url": SITE + "/"},
             "image": SITE + "/img/sports/girls-volleyball-whitestone-queens.webp",
             },
            crumbs_schema("girls-volleyball", "Girls Volleyball")]))


def build_sport_page(p, css):
    schema = json.dumps({"@context": "https://schema.org", "@graph": p["schema"]}, indent=1, ensure_ascii=False)
    url = f"{SITE}/{p['slug']}.html"
    page = f"""<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{esc(p['title'])}</title>
<meta name="description" content="{esc(p['desc'])}">
<link rel="canonical" href="{url}">
<meta property="og:type" content="website">
<meta property="og:title" content="{esc(p['title'])}">
<meta property="og:description" content="{esc(p['desc'])}">
<meta property="og:url" content="{url}">
<meta property="og:image" content="{SITE}/{p['img'][0]}">
<meta name="twitter:card" content="summary_large_image">
<link rel="icon" href="img/dg-logo.png">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@600;700&display=swap">
{css}
{PAGE_CSS}
<script type="application/ld+json">
{schema}
</script>
</head>
<body data-sport="{p['slug']}" data-photo="{PHOTO_KEY[p['slug']]}">
  {header(p['reg'])}
<main class="sp">
<p class="crumbs"><a href="{HOME}">Home</a> › <a href="{HOME}#sports">Sports</a> › {esc(p['name'])}</p>
{p['body'].strip().replace('<img class="hero-img"', '<img id="sport-banner" class="hero-img"').replace(HOME + '#standings"', HOME + '#standings-' + PHOTO_KEY[p['slug']] + '"')}
{contact_and_others(p['slug'])}
</main>
  {footer()}
{PAGE_JS}
</body>
</html>
"""
    page = page.replace("Dwarf-Giraffe", "Dwarf Giraffe")
    open(os.path.join(ROOT, p["slug"] + ".html"), "w", encoding="utf-8").write(page)


if __name__ == "__main__":
    jay = open(os.path.join(ROOT, "jay.html"), encoding="utf-8").read()
    build_newpage()
    css = extract_css(jay)
    for p in PAGES:
        build_sport_page(p, css)
        print(p["slug"], len(p["title"]), len(p["desc"]))
    print("home", len(HOME_TITLE), len(HOME_DESC))
    import build_info_pages
    def _w(slug, page):
        open(os.path.join(ROOT, slug + ".html"), "w", encoding="utf-8").write(page.replace("Dwarf-Giraffe", "Dwarf Giraffe"))
    EXTRA_PAGES[:] = build_info_pages.build_info(ROOT, css, PAGE_CSS, header, footer, esc, SITE, HOME, crumbs_schema, _w)
    import build_upload_page
    build_upload_page.build_upload(ROOT, css, PAGE_CSS, header, footer, esc, HOME)
    # robots.txt + sitemap.xml
    urls = [SITE + "/"] + [f"{SITE}/{p['slug']}.html" for p in PAGES] + [f"{SITE}/{x}.html" for x in EXTRA_PAGES]
    open(os.path.join(ROOT, "sitemap.xml"), "w").write(
        '<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n'
        + "".join(f"  <url><loc>{u}</loc></url>\n" for u in urls) + "</urlset>\n")
    open(os.path.join(ROOT, "robots.txt"), "w").write(
        "User-agent: *\nAllow: /\nDisallow: /*.php$\nDisallow: /upload/\nDisallow: /jay.html\nDisallow: /jay-yellow.html\n\n"
        f"Sitemap: {SITE}/sitemap.xml\n")
