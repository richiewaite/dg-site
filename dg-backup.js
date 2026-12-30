// Admin > Export / Import (newpage.html). Makes and reads the backup zip in the browser and moves one
// file per request (backup.php), so big photo albums don't hit the server's upload or time limits.
// Uses adminPost(), showSaved() and escHtml() from newpage.html and dgPostForm() from dg-upload.js.

const BK_PART_BYTES = 1024 * 1024 * 1024;   // a new zip is started after about 1 GB
const BK_AT_ONCE = 3;
const BK_ALBUM_DATA = ['album-order.json', 'album-groups.json', 'album-names.json'];   // album order, the tiles they sit in and names; go with the photos
const BK_DATA_NAMES = ['content.json', 'sport-notices.json', 'announcements.json', 'flyers.json', 'sport-photos.json', 'standings.json', ...BK_ALBUM_DATA];
let bkInfo = null, bkEntries = null, bkBusy = false;

// ---------- small helpers
const bkCrcTable = Uint32Array.from({length: 256}, (_, n) => { for (let k = 0; k < 8; k++) n = n & 1 ? 0xEDB88320 ^ (n >>> 1) : n >>> 1; return n >>> 0; });
function bkCrc(bytes) {
  let c = 0xFFFFFFFF;
  for (let i = 0; i < bytes.length; i++) c = bkCrcTable[(c ^ bytes[i]) & 255] ^ (c >>> 8);
  return (c ^ 0xFFFFFFFF) >>> 0;
}
const bkHex = n => n.toString(16).padStart(8, '0');
const bkSize = n => n >= 1e9 ? (n / 1e9).toFixed(1) + ' GB' : n >= 1e6 ? Math.round(n / 1e6) + ' MB' : Math.max(1, Math.round(n / 1e3)) + ' KB';
const bkCount = (n, w) => n + ' ' + w + (n === 1 ? '' : 's');
const bkSum = list => list.reduce((t, f) => t + f.size, 0);
const bkIsPhoto = p => p.startsWith('photos/');
const bkAlbumOf = p => p.slice(0, p.lastIndexOf('/'));
function bkForm(o) { const f = new FormData(); for (const k in o) f.append(k, o[k]); return f; }
function bkStatus(id, html, bad) {
  const el = document.getElementById(id);
  el.innerHTML = html ? `<div style="margin-top:.75rem;padding:.6rem .8rem;border-radius:.4rem;font-size:.85rem;overflow-wrap:anywhere;${bad ? 'color:#991b1b;background:#fee2e2' : 'color:var(--ink);background:var(--bg);border:1px solid var(--border)'}">${html}</div>` : '';
}
function bkProgress(id, text, done, total) {
  bkStatus(id, `<div>${text}</div><progress max="${Math.max(1, total)}" value="${done}" style="width:100%;margin-top:.35rem"></progress><div style="color:var(--muted);font-size:.78rem">Keep this page open until it is done.</div>`);
}
async function bkRetry(fn) {
  for (let i = 0; ; i++) {
    try { return await fn(); }
    catch (e) {
      if (i === 2 || e.final) throw e;
      await new Promise(r => setTimeout(r, 1000 * (i + 1)));
    }
  }
}
async function bkPool(list, fn) {
  let next = 0;
  await Promise.all(Array.from({length: BK_AT_ONCE}, async () => {
    try { while (next < list.length) await fn(list[next++]); }
    catch (e) { next = list.length; throw e; }   // stop the others too
  }));
}
// One job at a time; warns before the page is closed half way.
async function bkRun(statusId, fn) {
  if (bkBusy) { showSaved('Please wait until the current backup or import is done', false); return; }
  bkBusy = true;
  const btns = document.querySelectorAll('#admin-export button, #admin-export input, #admin-export select');
  btns.forEach(b => b.disabled = true);
  const warn = e => { e.preventDefault(); e.returnValue = ''; };
  addEventListener('beforeunload', warn);
  try { await fn(); }
  catch (e) { bkStatus(statusId, 'Stopped: ' + escHtml(e instanceof TypeError ? 'could not reach the server' : e.message) + '. You can try again.', true); }
  finally {
    removeEventListener('beforeunload', warn);
    btns.forEach(b => b.disabled = false);
    bkBusy = false;
  }
}

// ---------- the tab
async function loadBackupInfo() {
  if (bkBusy) return;
  const sel = document.getElementById('bk-album'), keep = sel.value;
  try { bkInfo = await adminPost('backup.php', bkForm({action: 'list'})); }
  catch (e) { bkStatus('bk-photos-status', 'Could not read the albums: ' + escHtml(e.message), true); return; }
  const photos = bkInfo.files.filter(f => bkIsPhoto(f.path));
  const albums = {};
  photos.forEach(f => (albums[bkAlbumOf(f.path)] = albums[bkAlbumOf(f.path)] || []).push(f));
  sel.innerHTML = `<option value="">All albums: ${bkCount(photos.length, 'photo')}, ${bkSize(bkSum(photos))}</option>`
    + Object.keys(albums).sort().map(a => `<option value="${escHtml(a)}">${escHtml(a.slice(7))}: ${bkCount(albums[a].length, 'photo')}, ${bkSize(bkSum(albums[a]))}</option>`).join('');
  sel.value = keep;
  if (sel.selectedIndex < 0) sel.value = '';
  document.getElementById('bk-all-size').textContent = `Right now: ${bkCount(bkInfo.files.length, 'file')}, ${bkSize(bkSum(bkInfo.files))}.`;
}

// ---------- download
const bkText = new TextEncoder();
function bkZipHeader(e, central) {
  const name = bkText.encode(e.path), v = new DataView(new ArrayBuffer(central ? 46 : 30));
  let o = 0;
  const u16 = n => { v.setUint16(o, n, true); o += 2; }, u32 = n => { v.setUint32(o, n, true); o += 4; };
  u32(central ? 0x02014b50 : 0x04034b50);
  if (central) u16(20);
  u16(20); u16(0x0800); u16(0); u16(e.time); u16(e.date); u32(e.crc); u32(e.size); u32(e.size); u16(name.length); u16(0);
  if (central) { u16(0); u16(0); u16(0); u32(e.path.endsWith('/') ? 16 : 0); u32(e.at); }
  return new Blob([v.buffer, name]);
}
function bkNewZip() {
  const d = new Date();
  const time = d.getHours() << 11 | d.getMinutes() << 5 | d.getSeconds() >> 1, date = d.getFullYear() - 1980 << 9 | d.getMonth() + 1 << 5 | d.getDate();
  const parts = [], entries = [];
  let at = 0;
  return {
    get bytes() { return at; },
    add(path, bytes) {
      const e = {path, size: bytes.length, crc: bkCrc(bytes), at, time, date}, h = bkZipHeader(e, false);
      parts.push(h, new Blob([bytes]));   // as a Blob the browser may keep it on disk instead of in memory
      at += h.size + bytes.length;
      entries.push(e);
    },
    finish() {
      const dir = new Blob(entries.map(e => bkZipHeader(e, true))), v = new DataView(new ArrayBuffer(22));
      v.setUint32(0, 0x06054b50, true);
      v.setUint16(8, entries.length, true); v.setUint16(10, entries.length, true);
      v.setUint32(12, dir.size, true); v.setUint32(16, at, true);
      return new Blob([...parts, dir, v.buffer], {type: 'application/zip'});
    }
  };
}
async function bkFetch(f) {
  return bkRetry(async () => {
    const r = await fetch('backup.php', {method: 'POST', body: bkForm({pw: document.getElementById('admin-pw').value, action: 'file', path: f.path})});
    if (!r.ok) {
      const j = await r.json().catch(() => ({})), e = new Error(j.error || 'HTTP ' + r.status);
      e.final = r.status === 401 || r.status === 404;
      e.stop = r.status === 401;
      throw e;
    }
    const b = new Uint8Array(await r.arrayBuffer());
    // Data files can be saved again while the backup runs; pictures never change.
    if (b.length !== f.size && !BK_DATA_NAMES.includes(f.path)) throw new Error('it did not arrive complete');
    return b;
  });
}
function bkSaveFile(blob, name) {
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = name;
  document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 10 * 60 * 1000);
}
async function bkDownload(statusId, files, albums, name) {
  const total = bkSum(files), failed = [];
  let zip = bkNewZip(), part = 1, done = 0, bytes = 0;
  const d = new Date(), stamp = [d.getFullYear(), d.getMonth() + 1, d.getDate()].map(n => String(n).padStart(2, '0')).join('-');
  const file = n => `${name}-${stamp}${n ? '-part' + n : ''}.zip`;
  albums.forEach(a => zip.add(a + '/', new Uint8Array()));
  bkProgress(statusId, 'Starting…', 0, total);
  await bkPool(files, async f => {
    try {
      const b = await bkFetch(f);
      if (zip.bytes && zip.bytes + b.length > BK_PART_BYTES) { bkSaveFile(zip.finish(), file(part++)); zip = bkNewZip(); }
      zip.add(f.path, b);
    } catch (e) {
      if (e.stop) throw new Error('please log in again');
      failed.push(f.path + ': ' + (e instanceof TypeError ? 'could not reach the server' : e.message));
    }
    done++; bytes += f.size;
    bkProgress(statusId, `Collecting ${done} of ${files.length} (${bkSize(bytes)} of ${bkSize(total)})`, bytes, total);
  });
  const last = file(part > 1 ? part : 0);
  bkSaveFile(zip.finish(), last);
  const what = part > 1 ? `${part} zip files (keep them all; choose them together when you import)` : `<b>${last}</b>`;
  bkStatus(statusId, `Done: ${files.length - failed.length} of ${bkCount(files.length, 'file')}, in ${what}. Look in your Downloads folder.`
    + (failed.length ? `<div style="margin-top:.4rem"><b>Not in the backup, please try again:</b>${failed.slice(0, 20).map(x => `<div>${escHtml(x)}</div>`).join('')}${failed.length > 20 ? `<div>and ${failed.length - 20} more</div>` : ''}</div>` : ''), failed.length > 0);
}
function downloadBackup() {
  return bkRun('bk-all-status', async () => {
    const i = await adminPost('backup.php', bkForm({action: 'list'}));
    if (!i.files.length && !i.albums.length) throw new Error('nothing has been saved in the admin area yet');
    await bkDownload('bk-all-status', i.files, i.albums, 'dg-backup');
  });
}
function downloadPhotos() {
  const album = document.getElementById('bk-album').value;
  return bkRun('bk-photos-status', async () => {
    const i = await adminPost('backup.php', bkForm({action: 'list'}));
    const files = i.files.filter(f => bkIsPhoto(f.path) && (!album || bkAlbumOf(f.path) === album));
    if (!files.length) throw new Error('there are no photos to download');
    if (!album) files.push(...i.files.filter(f => BK_ALBUM_DATA.includes(f.path)));
    await bkDownload('bk-photos-status', files, album ? [] : i.albums, album ? 'dg-photos-' + album.slice(7).replace(/[^a-z0-9]+/gi, '-') : 'dg-photos');
  });
}

// ---------- import
// Path inside the backup, or '' for anything that isn't part of one. Accepts a backup that was unzipped
// (and maybe zipped again) inside another folder. Private parent uploads are never imported.
function bkCleanPath(p) {
  p = p.replace(/\\/g, '/');
  if (/(^|\/)(__MACOSX\/|\._)/.test(p)) return '';
  const m = p.match(/^((?:.*?\/)??)((?:photos|flyers|sport-photos)\/.*|(?:content|sport-notices|announcements|flyers|sport-photos|standings|album-order|album-groups|album-names)\.json)$/);
  return m && !/(^|\/)uploads\/$/i.test(m[1]) ? m[2] : '';
}
async function bkReadZip(file) {
  const bad = why => new Error(file.name + ' ' + why);
  const tail = new DataView(await file.slice(Math.max(0, file.size - 65557)).arrayBuffer());
  let e = tail.byteLength - 22;
  while (e >= 0 && tail.getUint32(e, true) !== 0x06054b50) e--;
  if (e < 0) throw bad('is not a complete zip file');
  const count = tail.getUint16(e + 10, true), size = tail.getUint32(e + 12, true), start = tail.getUint32(e + 16, true);
  if (start === 0xFFFFFFFF || count === 0xFFFF) throw bad('is too big to read. Unzip it and use "Choose an unzipped folder"');
  const v = new DataView(await file.slice(start, start + size).arrayBuffer()), out = [];
  for (let o = 0, i = 0; i < count; i++) {
    if (o + 46 > v.byteLength || v.getUint32(o, true) !== 0x02014b50) throw bad('is damaged');
    const method = v.getUint16(o + 10, true), packed = v.getUint32(o + 20, true), nameLen = v.getUint16(o + 28, true), at = v.getUint32(o + 42, true);
    const entry = {name: new TextDecoder().decode(new Uint8Array(v.buffer, o + 46, nameLen)), size: v.getUint32(o + 24, true), crc: v.getUint32(o + 16, true)};
    entry.read = async () => {
      const h = new DataView(await file.slice(at, at + 30).arrayBuffer());
      const from = at + 30 + h.getUint16(26, true) + h.getUint16(28, true);
      let blob = file.slice(from, from + packed);
      if (method === 8) blob = await new Response(blob.stream().pipeThrough(new DecompressionStream('deflate-raw'))).blob();
      else if (method !== 0) throw bad('uses a kind of zip that can\'t be read here');
      return blob;
    };
    out.push(entry);
    o += 46 + nameLen + v.getUint16(o + 30, true) + v.getUint16(o + 32, true);
  }
  return out;
}
async function chooseImport(input) {
  const files = Array.from(input.files);
  bkEntries = null;
  document.getElementById('bk-import-go').style.display = 'none';
  if (!files.length) return;
  try {
    let all = [];
    for (const f of files) {
      if (input.webkitdirectory) all.push({name: f.webkitRelativePath || f.name, size: f.size, crc: null, read: async () => f});
      else all = all.concat(await bkReadZip(f));
    }
    all.forEach(e => e.path = bkCleanPath(e.name));
    all = all.filter(e => e.path);
    const folder = e => e.path.endsWith('/');
    const pics = all.filter(e => !folder(e) && /\.(jpe?g|png|gif|webp)$/i.test(e.path));
    const x = {
      photos: pics.filter(e => bkIsPhoto(e.path)),
      pictures: pics.filter(e => !bkIsPhoto(e.path)),
      albums: all.filter(e => folder(e) && /^photos\/[^/]/.test(e.path)).map(e => e.path.slice(0, -1)),
      albumData: all.filter(e => BK_ALBUM_DATA.includes(e.path)),
      data: all.filter(e => BK_DATA_NAMES.includes(e.path) && !BK_ALBUM_DATA.includes(e.path))
    };
    if (!x.photos.length && !x.albums.length && !x.data.length) throw new Error('No Dwarf Giraffe backup found in there. Choose a zip file made with the download buttons above.');
    bkEntries = x;
    const hasPhotos = x.photos.length || x.albums.length, hasData = x.data.length;
    const albums = new Set(x.photos.map(e => bkAlbumOf(e.path)).concat(x.albums.filter(a => !x.albums.some(b => b.startsWith(a + '/')) && !x.photos.some(e => e.path.startsWith(a + '/')))));
    document.getElementById('bk-import-photos').checked = !!hasPhotos;
    document.getElementById('bk-import-data').checked = false;
    document.getElementById('bk-import-photos-row').style.display = hasPhotos ? 'flex' : 'none';
    document.getElementById('bk-import-data-row').style.display = hasData ? 'flex' : 'none';
    document.getElementById('bk-import-photos-n').textContent = `${bkCount(x.photos.length, 'photo')} in ${bkCount(albums.size, 'album')}, ${bkSize(bkSum(x.photos))}`;
    document.getElementById('bk-import-go').style.display = 'block';
    bkStatus('bk-import-status', '');
  } catch (e) { bkStatus('bk-import-status', escHtml(e.message), true); }
  input.value = '';
}
function runImport() {
  const x = bkEntries;
  const wantPhotos = x && document.getElementById('bk-import-photos').checked, wantData = x && document.getElementById('bk-import-data').checked;
  if (!wantPhotos && !wantData) { bkStatus('bk-import-status', 'Tick what you want to import.', true); return; }
  if (wantData && !confirm('Replace the events, board, sponsors, prices, announcements, flyers, status boxes, standings and sport tile photos on THIS website with the ones in the backup?')) return;
  return bkRun('bk-import-status', async () => {
    const id = 'bk-import-status', failed = [];
    const why = e => e instanceof TypeError ? 'could not reach the server' : e.message;
    const post = o => bkRetry(() => adminPost('backup.php', bkForm(o)).catch(e => {
      if (e.message === 'Unauthorized') { e = new Error('please log in again'); e.final = e.stop = true; }
      throw e;
    }));
    const pics = [...(wantPhotos ? x.photos : []), ...(wantData ? x.pictures : [])];
    // Look first which pictures are already here, so an import that was interrupted goes on where it stopped.
    const todo = [];
    let had = 0, added = 0;
    for (let i = 0; i < pics.length; i += 50) {
      bkProgress(id, `Checking ${Math.min(i + 50, pics.length)} of ${bkCount(pics.length, 'picture')}`, i, pics.length);
      const group = pics.slice(i, i + 50);
      for (const e of group) if (e.crc === null) e.crc = bkCrc(new Uint8Array(await (await e.read()).arrayBuffer()));
      const r = await post({action: 'check', items: JSON.stringify(group.map(e => [e.path, e.size, bkHex(e.crc)]))});
      group.forEach((e, k) => r.have[k] ? had++ : todo.push(e));
    }
    if (wantPhotos) for (const a of x.albums) {
      try { await post({action: 'album', path: a}); }
      catch (e) { if (e.stop) throw e; failed.push(a + ': ' + why(e)); }
    }
    const total = bkSum(todo);
    let done = 0, bytes = 0;
    await bkPool(todo, async e => {
      try {
        const photo = new File([await e.read()], e.path.split('/').pop());
        const r = await post({action: 'put', path: e.path, crc: bkHex(e.crc), photo});
        if (r.had) had++; else added++;
      } catch (err) {
        if (err.stop) throw err;
        failed.push(e.path + ': ' + why(err));
      }
      done++; bytes += e.size;
      bkProgress(id, `Uploading ${done} of ${bkCount(todo.length, 'picture')} (${bkSize(bytes)} of ${bkSize(total)})`, bytes, total);
    });
    if (wantPhotos) for (const e of x.albumData) {
      try { await post({action: 'data', name: e.path, data: await (await e.read()).text()}); }
      catch (err) { if (err.stop) throw err; failed.push(({'album-order.json': 'The order of the albums: ', 'album-groups.json': 'The tiles the albums sit in: '}[e.path] || 'The names of the tiles: ') + why(err)); }
    }
    // The lists go last: they point at the pictures sent above.
    let lists = 0;
    if (wantData) for (const e of x.data) {
      try { await post({action: 'data', name: e.path, data: await (await e.read()).text()}); lists++; }
      catch (err) { if (err.stop) throw err; failed.push(e.path + ': ' + why(err)); }
    }
    bkStatus(id, (pics.length ? `${bkCount(added, 'picture')} added, ${had} already here. ` : '')
      + (wantData ? `${lists} of ${bkCount(x.data.length, 'data file')} imported. ` : '')
      + (failed.length ? `<div style="margin-top:.4rem"><b>${failed.length} not imported.</b> Run the same import again to retry only these.${failed.slice(0, 20).map(t => `<div>${escHtml(t)}</div>`).join('')}${failed.length > 20 ? `<div>and ${failed.length - 20} more</div>` : ''}</div>`
        : '<b>Import finished.</b> Open the website to check it.'), failed.length > 0);
    await Promise.all([loadServerPhotos(), wantData ? loadContent() : null, wantData ? loadSportPhotos() : null]);
    if (wantData) renderAdminLists();
    bkBusy = false; loadBackupInfo();
  });
}
