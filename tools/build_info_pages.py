"""Builds standalone Sponsors / Board / Events / About pages.
Imported and called by build_seo_pages.py (needs the built newpage.html for default data)."""
import json, os, re, subprocess, html as _html

INFO_RUNTIME_JS = """<script>
(function(){
function h(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]})}
fetch('content.php?_='+Date.now()).then(function(r){return r.ok?r.json():null}).then(function(c){
  if(!c||typeof c!=='object')return;
  var kind=document.body.getAttribute('data-info');
  if(kind==='sponsors'&&Array.isArray(c.sponsors)&&c.sponsors.length){
    document.getElementById('sponsors-page-grid').innerHTML=c.sponsors.map(function(s){
      return /^https?:\\/\\//i.test(s.url||'')?'<a href="'+h(s.url)+'" target="_blank" rel="noopener noreferrer" class="sponsor-chip">'+h(s.name)+' ↗</a>':'<div class="sponsor-chip">'+h(s.name)+'</div>'}).join('');
  }
  if(kind==='events'&&Array.isArray(c.events)&&c.events.length){
    document.getElementById('events-list').innerHTML=c.events.map(function(e){
      return '<div class="event-item"><div class="event-dot"></div><div class="event-info"><div class="event-name">'+h(e.name)+'</div><div class="event-date">'+h(e.date)+(e.description?' — '+h(e.description):'')+'</div></div></div>'}).join('');
  }
  if(kind==='board'&&Array.isArray(c.board)&&c.board.length){
    var cats=['Officers','Commissioners','Coordinators & Directors'];
    document.getElementById('board-grid').innerHTML=cats.map(function(cat){
      var m=c.board.filter(function(x){return (x.cat||'Officers')===cat});if(!m.length)return '';
      return '<div class="board-section"><h2 class="board-section-title">'+h(cat)+'</h2><div class="board-grid">'+m.map(function(x){
        return '<div class="board-card"><div class="board-card-role">'+h(x.role)+'</div><div class="board-card-name '+(x.name?'':'board-card-open')+'">'+(x.name?h(x.name):'Open position')+'</div></div>'}).join('')+'</div></div>'}).join('');
  }
}).catch(function(){});
})();
</script>"""


def load_defaults(root):
    s = open(os.path.join(root, "newpage.html"), encoding="utf-8").read()
    a = s.index("const DGData = ") + len("const DGData = ")
    depth, i = 0, a
    while True:
        ch = s[i]
        if ch == "{": depth += 1
        elif ch == "}":
            depth -= 1
            if depth == 0: break
        i += 1
    js = s[a:i + 1]
    out = subprocess.run(["node", "-e", "console.log(JSON.stringify(eval('(' + process.argv[1] + ')')))", js],
                         capture_output=True, text=True, check=True).stdout
    return json.loads(out), s


def e(x):
    return _html.escape(str(x or ""), quote=True)


def about_body(newpage):
    def panel(pid):
        m = re.search(r'<div id="about-%s" class="tab-panel[^"]*about-body">(.*?)\n      </div>\n      <div id="about-' % pid
                      if pid != "building" else r'<div id="about-building" class="tab-panel about-body">(.*?)\n      </div>\n      <div id="about-board"',
                      newpage, re.S)
        body = m.group(1)
        return re.sub(r'<h2 class="section-title[^>]*>.*?</h2>', "", body, count=1, flags=re.S)
    return panel("mission"), panel("history"), panel("building")


def build_info(root, css, page_css, header, footer, esc_fn, site, home, crumbs_schema, write):
    data, newpage = load_defaults(root)
    mission, history, building = about_body(newpage)

    sponsors = "".join(
        (f'<a href="{e(s["url"])}" target="_blank" rel="noopener noreferrer" class="sponsor-chip">{e(s["name"])} ↗</a>'
         if re.match(r"https?://", s.get("url") or "", re.I) else f'<div class="sponsor-chip">{e(s["name"])}</div>')
        for s in data["sponsors"])
    events = "".join(
        f'<div class="event-item"><div class="event-dot"></div><div class="event-info"><div class="event-name">{e(x["name"])}</div>'
        f'<div class="event-date">{e(x["date"])}{(" — " + e(x["description"])) if x.get("description") else ""}</div></div></div>'
        for x in data["events"])
    board = ""
    for cat in ["Officers", "Commissioners", "Coordinators & Directors"]:
        ms = [m for m in data["board"] if (m.get("cat") or "Officers") == cat]
        if not ms: continue
        board += (f'<div class="board-section"><h2 class="board-section-title">{e(cat)}</h2><div class="board-grid">' + "".join(
            f'<div class="board-card"><div class="board-card-role">{e(m["role"])}</div>'
            f'<div class="board-card-name {"" if m.get("name") else "board-card-open"}">{e(m["name"]) if m.get("name") else "Open position"}</div></div>'
            for m in ms) + "</div></div>")

    pages = [
        dict(slug="sponsors", name="Sponsors", kick="Thank you", h1="Our Sponsors",
             title="Sponsors | Dwarf Giraffe Athletic League, Whitestone",
             desc="Local businesses that sponsor Dwarf Giraffe youth sports in Whitestone, Queens. Please support the neighbors who support our kids.",
             body='<div class="patronize" style="background:#001958;color:#fff;border-left:8px solid #FFD60A;border-radius:1rem;'
                   'padding:1.5rem 1.75rem;margin:0 0 2rem;box-shadow:0 6px 0 #FFD60A">'
                   '<p style="margin:0;font-family:\'Space Grotesk\',sans-serif;font-weight:800;font-size:clamp(1.5rem,4vw,2.1rem);'
                   'line-height:1.15;color:#FFD60A;text-transform:uppercase">Please patronize our sponsors!</p>'
                   '<p style="margin:.6rem 0 0;font-size:1.05rem;color:rgba(255,255,255,.9)">Their generosity helps defray costs for all DG families. '
                   'When you shop or hire, choose the local businesses below and tell them DG sent you.</p></div>'
                  f'<div class="sponsors-grid" id="sponsors-page-grid">{sponsors}</div>'
                  '<p style="margin-top:2rem">Interested in sponsoring a team? Email <a href="mailto:dgsportsinfo@gmail.com">dgsportsinfo@gmail.com</a>.</p>'),
        dict(slug="board", name="Board", kick="Our volunteers", h1="Board &amp; Volunteer Leadership",
             title="Board &amp; Leadership | Dwarf Giraffe Athletic League".replace("&amp;", "&"),
             desc="Meet the volunteer officers, commissioners and coordinators who run the Dwarf Giraffe Athletic League in Whitestone, Queens.",
             body='<p class="lead">Every person below is a volunteer. Dwarf Giraffe has no paid staff.</p>'
                  f'<div id="board-grid">{board}</div>'),
        dict(slug="events", name="Events", kick="Year-round", h1="League Events",
             title="Events | Dwarf Giraffe Athletic League, Whitestone",
             desc="Annual Dwarf Giraffe events in Whitestone, Queens: picture days, trophy ceremonies, toy drive, president's dinner, parade and family picnic.",
             body='<p class="lead">Dates are approximate. Watch our <a href="https://www.facebook.com/dwarfgiraffe" rel="noopener">Facebook page</a> for the latest.</p>'
                  f'<div id="events-list">{events}</div>'),
        dict(slug="about", name="About", kick="Since 1955", h1="About the Dwarf Giraffe Athletic League",
             title="About Us | Dwarf Giraffe Athletic League, Whitestone",
             desc="Dwarf Giraffe has run youth baseball, basketball and girls volleyball in Whitestone, Queens since 1955. Our mission, history and Rialto Theatre gym.",
             body=f'<div class="about-body"><h2>Our mission</h2>{mission}<h2>Our history</h2>{history}<h2>Our building</h2>{building}'
                  '<p><a href="board.html">Meet our volunteer board →</a></p></div>'),
    ]
    for p in pages:
        url = f"{site}/{p['slug']}.html"
        schema = {"@context": "https://schema.org", "@graph": [
            {"@type": "WebPage", "@id": url, "url": url, "name": p["title"], "description": p["desc"],
             "isPartOf": {"@id": site + "/#organization"}},
            crumbs_schema(p["slug"], p["name"])]}
        page = f"""<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{esc_fn(p['title'])}</title>
<meta name="description" content="{esc_fn(p['desc'])}">
<link rel="canonical" href="{url}">
<meta property="og:type" content="website">
<meta property="og:title" content="{esc_fn(p['title'])}">
<meta property="og:description" content="{esc_fn(p['desc'])}">
<meta property="og:url" content="{url}">
<meta property="og:image" content="{site}/img/dg-logo.png">
<meta name="twitter:card" content="summary">
<link rel="icon" type="image/png" href="favicon.png">
<link rel="apple-touch-icon" href="apple-touch-icon.png">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@600;700&display=swap">
{css}
{page_css}
<script type="application/ld+json">
{json.dumps(schema, indent=1, ensure_ascii=False)}
</script>
</head>
<body data-info="{p['slug']}">
  {header('register.html' if False else home + '#register')}
<main class="sp">
<p class="crumbs"><a href="{home}">Home</a> › {e(p['name'])}</p>
<span class="kick">{p['kick']}</span>
<h1>{p['h1']}</h1>
{p['body']}
</main>
  {footer()}
{INFO_RUNTIME_JS}
</body>
</html>
"""
        write(p["slug"], page)
    return [p["slug"] for p in pages]
