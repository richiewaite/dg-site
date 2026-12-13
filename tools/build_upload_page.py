"""Builds upload/index.html: the public "Share your photos" page for parents.
Imported and called by build_seo_pages.py. The page lives in its own folder so the address is /upload/
(on staging, /dg/upload/). Every link and asset is relative ("../"), so it works under any sub-folder.
Photos are sent one at a time to ../parent-uploads.php, after the browser shrinks them to 2400px."""
import os, re

SPORT_OPTIONS = [("baseball", "Baseball"), ("basketball", "Basketball"), ("volleyball", "Girls Volleyball")]
CONSENT = ("I confirm I have permission to share these photos and consent to Dwarf Giraffe Athletic League "
           "using them on its website and social media.")

UPLOAD_CSS = """<style>
.up-form{background:var(--card,#fff);border:1px solid var(--border);border-radius:14px;padding:1.25rem;margin-top:1.25rem;box-shadow:0 2px 10px rgba(0,0,0,.05)}
.up-form label.lbl{display:block;font-weight:700;margin:1rem 0 .35rem;color:var(--primary)}
.up-form label.lbl:first-child{margin-top:0}
.up-form select,.up-form input[type=text]{width:100%;padding:.75rem;border:1px solid var(--border);border-radius:.5rem;font:inherit;font-size:16px;background:var(--bg,#fff);color:var(--fg);box-sizing:border-box}
.up-pick{display:flex;align-items:center;justify-content:center;gap:.5rem;border:2px dashed var(--primary);border-radius:12px;padding:1.4rem 1rem;text-align:center;cursor:pointer;font-weight:700;color:var(--primary);background:rgba(19,35,91,.04)}
.up-pick input{position:absolute;width:1px;height:1px;opacity:0}
.up-thumbs{display:grid;grid-template-columns:repeat(auto-fill,minmax(84px,1fr));gap:.5rem;margin-top:.75rem}
.up-thumbs figure{margin:0;position:relative;aspect-ratio:1;border-radius:.5rem;overflow:hidden;background:var(--border)}
.up-thumbs img{width:100%;height:100%;object-fit:cover;display:block}
.up-thumbs figcaption{position:absolute;inset:auto 0 0 0;font-size:.7rem;font-weight:700;text-align:center;padding:.15rem;background:rgba(0,0,0,.6);color:#fff}
.up-thumbs figure.done figcaption{background:#15803d}
.up-thumbs figure.err figcaption{background:#b91c1c}
.up-consent{display:flex;gap:.6rem;align-items:flex-start;margin:1.1rem 0;font-size:.95rem;line-height:1.45}
.up-consent input{width:22px;height:22px;flex:0 0 22px;margin-top:.1rem;accent-color:var(--primary)}
.up-btn{display:block;width:100%;border:none;background:var(--brand);color:var(--ink);font-weight:700;font-size:1.05rem;padding:.95rem;border-radius:9999px;cursor:pointer;font-family:inherit}
.up-btn:disabled{opacity:.55;cursor:default}
.up-msg{margin-top:1rem;padding:.8rem 1rem;border-radius:.5rem;font-weight:600;display:none}
.up-msg.ok{display:block;background:#dcfce7;color:#14532d;border-left:5px solid #16a34a}
.up-msg.bad{display:block;background:#fee2e2;color:#7f1d1d;border-left:5px solid #dc2626}
.up-msg.info{display:block;background:#fff7c2;color:#111827;border-left:5px solid var(--brand)}
.up-hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.up-small{font-size:.85rem;color:var(--muted)}
</style>"""

UPLOAD_JS = r"""<script>
(function(){
var MAX_MB=10, EDGE=2400, ENDPOINT='../parent-uploads.php';
var form=document.getElementById('up-form'), input=document.getElementById('up-files'),
    thumbs=document.getElementById('up-thumbs'), msg=document.getElementById('up-msg'),
    btn=document.getElementById('up-btn'), count=document.getElementById('up-count'), files=[];
function say(text,kind){msg.textContent=text;msg.className='up-msg '+kind;}
input.addEventListener('change',function(){
  files=Array.prototype.slice.call(input.files||[]);
  thumbs.innerHTML='';msg.className='up-msg';
  files.forEach(function(f,i){
    var fig=document.createElement('figure'),img=document.createElement('img'),cap=document.createElement('figcaption');
    img.alt='';try{img.src=URL.createObjectURL(f);}catch(e){}
    cap.textContent=f.size>MAX_MB*1048576?'Too big':'Ready';if(f.size>MAX_MB*1048576)fig.className='err';
    fig.appendChild(img);fig.appendChild(cap);thumbs.appendChild(fig);
  });
  count.textContent=files.length?(files.length+' photo'+(files.length>1?'s':'')+' selected'):'';
});
// Shrinks big phone photos in the browser so uploads are quick on mobile data. Falls back to the original.
function shrink(file){
  return new Promise(function(res){
    if(!window.createImageBitmap||!/^image\/(jpeg|png|webp)$/.test(file.type))return res(file);
    createImageBitmap(file).then(function(bmp){
      var s=Math.min(1,EDGE/Math.max(bmp.width,bmp.height));
      if(s===1&&file.size<4*1048576)return res(file);
      var c=document.createElement('canvas');c.width=Math.round(bmp.width*s);c.height=Math.round(bmp.height*s);
      c.getContext('2d').drawImage(bmp,0,0,c.width,c.height);
      c.toBlob(function(b){res(b&&b.size<file.size?b:file);},'image/jpeg',0.88);
    }).catch(function(){res(file);});
  });
}
function send(blob,name){
  var fd=new FormData(form);fd.delete('photos');fd.append('action','submit');
  fd.set('consent',document.getElementById('up-consent').checked?'1':'');
  fd.append('photo',blob,name.replace(/\.[^.]+$/,'')+'.jpg');
  return fetch(ENDPOINT,{method:'POST',body:fd}).then(function(r){
    return r.json().catch(function(){return {ok:false,error:r.status===413?'That photo is too large for the server.':'Server error ('+r.status+')'};});
  });
}
form.addEventListener('submit',function(ev){
  ev.preventDefault();
  if(!form.sport.value){say('Please choose a sport.','bad');form.sport.focus();return;}
  if(!files.length){say('Please choose at least one photo.','bad');return;}
  if(!document.getElementById('up-consent').checked){say('Please tick the consent box.','bad');return;}
  btn.disabled=true;input.disabled=true;
  var figs=thumbs.querySelectorAll('figure'),good=0,errors=[],i=0;
  (function next(){
    if(i>=files.length){
      btn.disabled=false;input.disabled=false;
      if(!errors.length)say('Thank you! '+good+' photo'+(good!==1?'s were':' was')+' sent to the league. We review every photo before it goes on the website or social media.','ok');
      else say(good+' of '+files.length+' sent. '+errors[0]+(errors.length>1?' ('+errors.length+' photos had problems.)':''),good?'info':'bad');
      if(!errors.length){files=[];input.value='';count.textContent='';}
      return;
    }
    var f=files[i],fig=figs[i],cap=fig&&fig.querySelector('figcaption');
    say('Sending photo '+(i+1)+' of '+files.length+'…','info');
    if(cap)cap.textContent='Sending…';
    (f.size>MAX_MB*1048576?Promise.resolve({ok:false,error:'A photo is over '+MAX_MB+' MB.'}):shrink(f).then(function(b){return send(b,f.name||'photo.jpg');}))
      .catch(function(){return {ok:false,error:'Could not reach the server. Check your connection and try again.'};})
      .then(function(r){
        if(r&&r.ok){good++;if(fig){fig.className='done';cap.textContent='Sent ✓';}}
        else{errors.push((r&&r.error)||'Upload failed.');if(fig){fig.className='err';cap.textContent='Failed';}}
        i++;next();
      });
  })();
});
})();
</script>"""


def relink(html):
    """Prefix relative links/assets with ../ because the page sits one folder down."""
    return re.sub(r'(\s(?:href|src)=")(?!https?:|//|#|mailto:|tel:|data:|/|\.\./)', r"\1../", html)


def build_upload(root, css, page_css, header, footer, esc_fn, home):
    title = "Share Your Photos | Dwarf Giraffe Athletic League"
    desc = "Parents: send your Dwarf Giraffe game and event photos to the league for the website and social media."
    opts = "".join(f'<option value="{v}">{n}</option>' for v, n in SPORT_OPTIONS)
    body = f"""<p class="lead">Got great shots from a game, practice or league event? Send them to us and they may appear on our website and social media.</p>
<form id="up-form" class="up-form" novalidate>
  <label class="lbl" for="up-sport">Sport</label>
  <select id="up-sport" name="sport" required><option value="">Choose a sport…</option>{opts}</select>

  <label class="lbl">Photos</label>
  <label class="up-pick" for="up-files">📷 Choose photos from your phone or computer
    <input type="file" id="up-files" name="photos" accept="image/jpeg,image/png,image/gif,image/webp,image/*" multiple></label>
  <p class="up-small" id="up-count" style="margin:.4rem 0 0"></p>
  <div class="up-thumbs" id="up-thumbs"></div>
  <p class="up-small" style="margin:.5rem 0 0">JPG, PNG, GIF or WebP, up to 10 MB each. You can pick several at once.</p>

  <label class="lbl" for="up-name">Your name <span class="up-small" style="font-weight:400">(optional, so we can credit you)</span></label>
  <input type="text" id="up-name" name="name" maxlength="80" autocomplete="name">
  <div class="up-hp" aria-hidden="true"><label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

  <label class="up-consent"><input type="checkbox" id="up-consent" name="consent" value="1" required><span>{CONSENT}</span></label>
  <button type="submit" class="up-btn" id="up-btn">Send photos</button>
  <div class="up-msg" id="up-msg" role="status" aria-live="polite"></div>
  <noscript><p class="up-msg bad" style="display:block">Please turn on JavaScript to upload photos, or email them to dgsportsinfo@gmail.com.</p></noscript>
</form>
<p class="up-small" style="margin-top:1.25rem">Please only send photos you took yourself. A league volunteer reviews every photo before it is used, and we never post children's full names with photos. Want a photo removed? Email <a href="mailto:dgsportsinfo@gmail.com">dgsportsinfo@gmail.com</a>.</p>"""
    page = f"""<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{esc_fn(title)}</title>
<meta name="description" content="{esc_fn(desc)}">
<meta name="robots" content="noindex">
<link rel="icon" type="image/png" href="favicon.png">
<link rel="apple-touch-icon" href="apple-touch-icon.png">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@600;700&display=swap">
{css}
{page_css}
{UPLOAD_CSS}
</head>
<body data-info="upload">
  {header(home + '#register')}
<main class="sp" style="max-width:640px">
<p class="crumbs"><a href="{home}">Home</a> › Share photos</p>
<span class="kick">Parents</span>
<h1>Share Your Photos</h1>
{body}
</main>
  {footer()}
{UPLOAD_JS}
</body>
</html>
"""
    os.makedirs(os.path.join(root, "upload"), exist_ok=True)
    out = relink(page).replace("Dwarf-Giraffe", "Dwarf Giraffe")
    open(os.path.join(root, "upload", "index.html"), "w", encoding="utf-8").write(out)
