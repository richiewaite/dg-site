// Sends a form with a picture in it. Some servers can't receive files the normal way (PHP has no usable
// temporary folder, or a low file size limit). When that happens the picture is sent again as text, which
// storage.php (dg_text_upload) turns back into the same file. Used by newpage.html and upload/index.html.
var dgSendAsText = false;   // remembered, so only the first picture is ever sent twice
async function dgPostForm(url, form) {
  const file = form.get('photo');
  const isFile = file instanceof Blob;
  if (!isFile || !dgSendAsText) {
    const r = await fetch(url, {method: 'POST', body: form});
    if (!isFile) return r;
    const j = await r.clone().json().catch(() => ({}));
    if (!/Upload error|too large/i.test(j.error || '')) return r;
  }
  const text = new FormData();
  form.forEach((v, k) => { if (k !== 'photo') text.append(k, v); });
  text.append('photo_name', file.name || 'photo.jpg');
  text.append('photo_b64', await new Promise((ok, no) => {
    const fr = new FileReader();
    fr.onload = () => ok(String(fr.result).split(',')[1] || '');
    fr.onerror = () => no(new Error('That file could not be read'));
    fr.readAsDataURL(file);
  }));
  const r2 = await fetch(url, {method: 'POST', body: text});
  if (r2.ok) dgSendAsText = true;
  return r2;
}
