/* ===== v72: موسیقی خفن — کارت آهنگ در حباب (جلد از ID3)، پخش‌کنندهٔ کامل، «الان دارد گوش می‌دهد»، آهنگ‌های پروفایل =====
   لایهٔ افزونه (فقط DOM + endpointها + meta[name=csrf]) */
(function(){
'use strict';
if(window.__mu || !window.HTMLMediaElement) return;
const doc = document;
const $ = (s, r)=> (r || doc).querySelector(s);
const $$ = (s, r)=> [...(r || doc).querySelectorAll(s)];
const fa = (s)=> String(s).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);
const esc = (s)=> String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const fmt = (t)=>{ if(!isFinite(t) || t < 0) t = 0; t = Math.floor(t); return fa(Math.floor(t/60) + ':' + String(t%60).padStart(2,'0')); };
const AUDIO_RE = /\.(mp3|m4a|wav|flac|ogg|aac|opus)(\?|$)/i;
const csrf = ()=>{ const m = $('meta[name="csrf"]'); return m ? m.content : ''; };
const S = (d)=> '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + d + '</svg>';
const ICON = {
  play:'<svg viewBox="0 0 24 24" fill="currentColor"><path d="M8 5.5v13l11-6.5z"/></svg>',
  pause:'<svg viewBox="0 0 24 24" fill="currentColor"><path d="M7 5h3.5v14H7zM13.5 5H17v14h-3.5z"/></svg>',
  prev:'<svg viewBox="0 0 24 24" fill="currentColor"><path d="M6 5h2v14H6zM20 5.5v13L9.5 12z"/></svg>',
  next:'<svg viewBox="0 0 24 24" fill="currentColor"><path d="M16 5h2v14h-2zM4 5.5v13L14.5 12z"/></svg>',
  note:S('<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>'),
  dl:S('<path d="M12 4v11m0 0-4-4m4 4 4-4M5 20h14"/>'),
  close:S('<path d="M18 6 6 18M6 6l12 12"/>'),
  plus:S('<path d="M12 5v14M5 12h14"/>'),
  up:S('<path d="m6 15 6-6 6 6"/>'),
  down:S('<path d="m6 9 6 6 6-6"/>'),
  trash:S('<path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14"/>'),
  heart:S('<path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1-1.1a5.5 5.5 0 0 0-7.8 7.8l1 1.1L12 21l7.8-7.5 1-1.1a5.5 5.5 0 0 0 0-7.8z"/>')
};

function toast(msg){
  let t = $('#muToast'); if(!t){ t = doc.createElement('div'); t.id = 'muToast'; doc.body.appendChild(t); }
  t.textContent = msg; t.classList.add('on'); clearTimeout(t._h); t._h = setTimeout(()=> t.classList.remove('on'), 2600);
}
async function api(action, data){
  const fd = new FormData(); fd.append('csrf', csrf());
  for(const k in (data || {})){ const v = data[k]; if(v == null) continue; if(Array.isArray(v)) v.forEach(x => fd.append(k + '[]', x)); else fd.append(k, v); }
  try{ const r = await fetch('index.php?action=' + action, {method:'POST', body:fd, credentials:'same-origin'}); return await r.json(); }
  catch(_){ return {ok:false}; }
}
async function apiGet(action, q){
  try{ const r = await fetch('index.php?action=' + action + '&' + new URLSearchParams(q || {}), {credentials:'same-origin'}); return await r.json(); }
  catch(_){ return {ok:false}; }
}
function parseName(name){
  const n = String(name || '').replace(/\.[^.]+$/, '').replace(/_+/g, ' ').trim();
  const m = n.match(/^(.+?)\s+[-–—]\s+(.+)$/);
  return m ? {artist:m[1].trim(), title:m[2].trim()} : {artist:'', title:n || 'آهنگ'};
}
function hue(s){ let h = 0; s = String(s || ''); for(let i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) % 360; return h; }
function phStyle(seed){ const h = hue(seed); return 'background:linear-gradient(145deg,hsl(' + h + ',72%,58%),hsl(' + ((h + 48) % 360) + ',70%,42%))'; }

function synch(d, p){ return ((d.getUint8(p) & 127) << 21) | ((d.getUint8(p+1) & 127) << 14) | ((d.getUint8(p+2) & 127) << 7) | (d.getUint8(p+3) & 127); }
function id3Size(buf){
  if(!buf || buf.byteLength < 10) return 0; const d = new DataView(buf);
  if(d.getUint8(0) !== 0x49 || d.getUint8(1) !== 0x44 || d.getUint8(2) !== 0x33) return 0;
  return synch(d, 6) + 10;
}
function decodeText(enc, b){
  if(!b.length) return ''; let s = '';
  try{
    if(enc === 1){
      if(b[0] === 0xFF && b[1] === 0xFE) s = new TextDecoder('utf-16le').decode(b.subarray(2));
      else if(b[0] === 0xFE && b[1] === 0xFF) s = new TextDecoder('utf-16be').decode(b.subarray(2));
      else s = new TextDecoder('utf-16le').decode(b);
    } else if(enc === 2) s = new TextDecoder('utf-16be').decode(b);
    else if(enc === 3) s = new TextDecoder('utf-8').decode(b);
    else { try{ s = new TextDecoder('utf-8', {fatal:true}).decode(b); }catch(_){ s = new TextDecoder('windows-1256').decode(b); } }
  }catch(_){ s = ''; }
  return s.split('\u0000')[0].replace(/^\uFEFF/, '').trim();
}
function parseAPIC(body, v2){
  const enc = body[0]; let p = 1, mime;
  if(v2){ mime = 'image/' + String.fromCharCode(body[1], body[2], body[3]).toLowerCase(); p = 4; }
  else { let e = p; while(e < body.length && body[e] !== 0) e++; mime = String.fromCharCode.apply(null, body.subarray(p, e)) || 'image/jpeg'; p = e + 1; }
  p++;
  if(enc === 1 || enc === 2){ while(p + 1 < body.length && !(body[p] === 0 && body[p+1] === 0)) p += 2; p += 2; }
  else { while(p < body.length && body[p] !== 0) p++; p++; }
  const data = body.subarray(p); if(data.length < 100) return null;
  if(mime === 'image/jpg') mime = 'image/jpeg';
  return {mime:mime, data:data};
}
function parseID3(buf){
  const out = {}; if(!id3Size(buf)) return out;
  const d = new DataView(buf), ver = d.getUint8(3), flags = d.getUint8(5);
  const end = Math.min(id3Size(buf), buf.byteLength); let p = 10;
  if(flags & 0x40){ p += ver === 4 ? synch(d, p) : 4 + d.getUint32(p); }
  const hdr = ver === 2 ? 6 : 10;
  while(p + hdr < end){
    let id, sz;
    if(ver === 2){ id = String.fromCharCode(d.getUint8(p), d.getUint8(p+1), d.getUint8(p+2)); sz = (d.getUint8(p+3) << 16) | (d.getUint8(p+4) << 8) | d.getUint8(p+5); }
    else { id = String.fromCharCode(d.getUint8(p), d.getUint8(p+1), d.getUint8(p+2), d.getUint8(p+3)); sz = ver === 4 ? synch(d, p+4) : d.getUint32(p+4); }
    if(!/^[A-Z0-9]{3,4}$/.test(id) || sz <= 0 || p + hdr + sz > end) break;
    const body = new Uint8Array(buf, p + hdr, sz);
    if(id === 'TIT2' || id === 'TT2') out.title = decodeText(body[0], body.subarray(1));
    else if(id === 'TPE1' || id === 'TP1') out.artist = decodeText(body[0], body.subarray(1));
    else if((id === 'APIC' || id === 'PIC') && !out.cover) out.cover = parseAPIC(body, ver === 2);
    p += hdr + sz;
  }
  return out;
}
async function fetchRange(src, a, b){
  const r = await fetch(src, {headers:{Range:'bytes=' + a + '-' + b}, credentials:'same-origin'});
  if(r.status === 206 || !r.body) return r.arrayBuffer();
  const reader = r.body.getReader(), chunks = [], lim = b - a + 1; let n = 0;
  while(n < lim){ const x = await reader.read(); if(x.done) break; chunks.push(x.value); n += x.value.length; }
  try{ reader.cancel(); }catch(_){}
  const out = new Uint8Array(Math.min(n, lim)); let o = 0;
  for(const c of chunks){ const take = Math.min(c.length, out.length - o); out.set(c.subarray(0, take), o); o += take; if(o >= out.length) break; }
  return out.buffer;
}
const metaCache = new Map();
function finishMeta(base, id){
  const out = {title:(id && id.title) || base.title, artist:(id && id.artist) || base.artist, cover:null};
  if(id && id.cover){ try{ out.cover = URL.createObjectURL(new Blob([id.cover.data], {type:id.cover.mime})); }catch(_){} }
  return out;
}
function getMeta(src, fname){
  if(metaCache.has(src)) return metaCache.get(src);
  const base = parseName(fname || decodeURIComponent((src.split('/').pop() || '')));
  const p = (async()=>{
    if(!/\.mp3(\?|$)/i.test(src)) return finishMeta(base, null);
    try{
      let buf = await fetchRange(src, 0, 393215);
      const need = id3Size(buf);
      if(need > buf.byteLength && need < 6000000) buf = await fetchRange(src, 0, need);
      return finishMeta(base, parseID3(buf));
    }catch(_){ return finishMeta(base, null); }
  })();
  metaCache.set(src, p); return p;
}
async function metaFromFile(file){
  const base = parseName(file.name);
  if(!/\.mp3$/i.test(file.name)) return finishMeta(base, null);
  try{
    let buf = await file.slice(0, 393216).arrayBuffer(); const need = id3Size(buf);
    if(need > buf.byteLength && need < 6000000) buf = await file.slice(0, need).arrayBuffer();
    return finishMeta(base, parseID3(buf));
  }catch(_){ return finishMeta(base, null); }
}

const auMap = new Map(); let cur = null, queue = [];
function labelOf(t){ return t.artist ? t.title + ' — ' + t.artist : t.title; }
function audioFor(t){
  let au = auMap.get(t.src);
  if(!au){
    au = new Audio(t.src); au.preload = 'metadata'; au._music = true;
    au.addEventListener('ended', ()=>{ const i = queue.findIndex(x => x.src === t.src); const n = queue[i + 1]; if(n) play(n); });
    ['play','pause','timeupdate','durationchange','loadedmetadata','ended'].forEach(ev => au.addEventListener(ev, ()=> syncUI(au)));
    auMap.set(t.src, au);
  }
  au._track = t; au._title = labelOf(t); return au;
}
function play(t, list){
  if(list && list.length) queue = list;
  cur = t; const au = audioFor(t);
  auMap.forEach(o => { if(o !== au && !o.paused) try{ o.pause(); }catch(_){} });
  const pr = au.play(); if(pr && pr.catch) pr.catch(()=> toast('پخش این آهنگ ممکن نشد'));
  syncUI(au); return au;
}
function toggle(t, list){ const au = auMap.get(t.src); if(au && !au.paused) au.pause(); else play(t, list); }
function step(dir){
  if(!cur) return; const au = auMap.get(cur.src);
  if(dir < 0 && au && au.currentTime > 3){ au.currentTime = 0; return; }
  const i = queue.findIndex(x => x.src === cur.src), n = queue[i + dir];
  if(n) play(n); else if(au && dir < 0) au.currentTime = 0;
}
function seekFrac(t, frac){
  const au = auMap.get(t.src) || play(t);
  const go = ()=>{ if(isFinite(au.duration) && au.duration > 0) au.currentTime = Math.max(0, Math.min(1, frac)) * au.duration; };
  if(isFinite(au.duration) && au.duration > 0) go(); else au.addEventListener('loadedmetadata', go, {once:true});
}

const np = {
  t:null, hb:null, offT:null,
  on(t){ clearTimeout(this.offT); this.t = t; this.send(); clearInterval(this.hb); this.hb = setInterval(()=> this.send(), 45000); },
  off(){ clearTimeout(this.offT); this.offT = setTimeout(()=>{ clearInterval(this.hb); this.hb = null; this.t = null; api('set_now_playing', {title:''}); }, 1200); },
  send(){ if(this.t) api('set_now_playing', {title:this.t.title, artist:this.t.artist || ''}); }
};
const origPlay = HTMLMediaElement.prototype.play;
HTMLMediaElement.prototype.play = function(){
  const r = origPlay.apply(this, arguments);
  if(this.tagName === 'AUDIO' && this._music && !this._npBound){
    this._npBound = true;
    const tr = ()=> this._track || parseName(this._title || '');
    this.addEventListener('play', ()=> np.on(tr()));
    this.addEventListener('pause', ()=> np.off());
    this.addEventListener('ended', ()=> np.off());
    if(!this.paused) np.on(tr());
  }
  return r;
};

function syncUI(au){
  const t = au._track; if(!t) return;
  const playing = !au.paused, d = au.duration, c = au.currentTime || 0, pct = isFinite(d) && d > 0 ? Math.min(100, c / d * 100) : 0;
  $$('.mu-card[data-src="' + CSS.escape(t.src) + '"]').forEach(card => {
    card.classList.toggle('mu-playing', playing); card.classList.toggle('mu-started', c > 0 || playing);
    card.querySelector('.mu-pp').innerHTML = playing ? ICON.pause : ICON.play;
    const u = card.querySelector('.mu-seek u'); if(u) u.style.width = pct + '%';
    const tm = card.querySelector('.mu-time'); if(tm) tm.textContent = (c > 0 || playing) ? fmt(c) + (isFinite(d) && d > 0 ? ' / ' + fmt(d) : '') : (t.dur ? fmt(t.dur) : (card._size || ''));
  });
  $$('.pm-row[data-src="' + CSS.escape(t.src) + '"]').forEach(row => {
    row.classList.toggle('on', playing); const pp = row.querySelector('.pm-pp'); if(pp) pp.innerHTML = playing ? ICON.pause : ICON.play;
  });
  if(sheet && sheet.classList.contains('open') && sheetTrack && sheetTrack.src === t.src) paintSheet(au);
}

function trackOfCard(card){ return card._track; }
function chatQueue(){ return $$('#messagesEl .mu-card').map(trackOfCard); }
function paintCard(card){
  const t = card._track;
  card.querySelector('.mu-title').textContent = t.title;
  card.querySelector('.mu-artist').textContent = t.artist || 'خواننده نامشخص';
  const cov = card.querySelector('.mu-cover');
  if(t.cover){ cov.style.background = 'none'; let im = cov.querySelector('img'); if(!im){ im = doc.createElement('img'); im.alt = ''; cov.insertBefore(im, cov.firstChild); } im.src = t.cover; cov.classList.add('has-img'); }
  const au = auMap.get(t.src); if(au) syncUI(au);
  else { const tm = card.querySelector('.mu-time'); if(tm && t.dur) tm.textContent = fmt(t.dur); }
}
const durQ = []; let durBusy = 0;
function pumpDur(){
  while(durBusy < 2 && durQ.length){
    const c = durQ.shift(); durBusy++; const a = new Audio(); a.preload = 'metadata'; let fin = false;
    const done = ()=>{ if(fin) return; fin = true; durBusy--; try{ a.removeAttribute('src'); }catch(_){} pumpDur(); };
    a.addEventListener('loadedmetadata', ()=>{ if(isFinite(a.duration)){ c._track.dur = a.duration; paintCard(c); } done(); }, {once:true});
    a.addEventListener('error', done, {once:true}); setTimeout(done, 6000); a.src = c._track.src;
  }
}
const io = window.IntersectionObserver ? new IntersectionObserver((es)=>{
  es.forEach(e => { if(e.isIntersecting){ io.unobserve(e.target); const c = e.target; if(!c._track.dur){ durQ.push(c); pumpDur(); } } });
}, {rootMargin:'200px'}) : null;
function enhance(a){
  if(a._mu) return;
  const href = a.getAttribute('href') || '', fname = a.getAttribute('download') || '';
  if(!AUDIO_RE.test(href) && !AUDIO_RE.test(fname)) return;
  a._mu = true; a.classList.add('mu-on');
  const row = a.closest('.msg-row'), mid = row ? Number(row.dataset.id || 0) : 0;
  const base = parseName(fname || href.split('/').pop());
  const card = doc.createElement('div'); card.className = 'mu-card'; card.dataset.src = href;
  card._size = ((a.querySelector('.doc-size') || {}).textContent || '').trim();
  card._track = {src:href, title:base.title, artist:base.artist, mid:mid, fname:fname};
  card.innerHTML = '<button type="button" class="mu-cover" aria-label="پخش" style="' + phStyle(base.title) + '"><span class="mu-note">' + ICON.note + '</span><span class="mu-pp">' + ICON.play + '</span><i class="mu-ring"></i></button>'
    + '<div class="mu-meta"><b class="mu-title"></b><small class="mu-artist"></small>'
    + '<div class="mu-seek" dir="ltr"><u></u></div>'
    + '<div class="mu-bot"><small class="mu-time">' + esc(card._size) + '</small><span class="mu-eq"><i></i><i></i><i></i></span><button type="button" class="mu-dl" aria-label="دانلود">' + ICON.dl + '</button></div></div>';
  const ico = a.querySelector('.doc-ico'); a.insertBefore(card, ico || a.firstChild);
  if(ico){ ico.classList.add('mu-hide'); if(ico.nextElementSibling) ico.nextElementSibling.classList.add('mu-hide'); }
  paintCard(card);
  getMeta(href, fname).then(m => { const t = card._track; t.title = m.title || t.title; t.artist = m.artist || t.artist; if(m.cover) t.cover = m.cover; paintCard(card); });
  if(io) io.observe(card);
}
function scan(root){ $$('a.doc-link:not(.mu-on)', root).forEach(enhance); }
const msgs = $('#messagesEl');
if(msgs){ scan(msgs); new MutationObserver((muts)=>{ for(const m of muts){ if(m.addedNodes.length){ scan(msgs); break; } } }).observe(msgs, {childList:true, subtree:true}); }
doc.addEventListener('click', (e)=>{
  const card = e.target.closest && e.target.closest('.mu-card'); if(!card || !card._track) return;
  e.preventDefault(); e.stopPropagation();
  const t = card._track;
  if(e.target.closest('.mu-dl')){ const l = doc.createElement('a'); l.href = t.src; l.download = t.fname || ''; doc.body.appendChild(l); l.click(); l.remove(); return; }
  if(e.target.closest('.mu-cover')){ toggle(t, chatQueue()); return; }
  const seek = e.target.closest('.mu-seek');
  if(seek){ const r = seek.getBoundingClientRect(); seekFrac(t, (e.clientX - r.left) / Math.max(1, r.width)); return; }
  if(!auMap.has(t.src)) play(t, chatQueue());
  openSheet(t);
}, true);
doc.addEventListener('click', (e)=>{ const a = e.target.closest && e.target.closest('a.doc-link.mu-on'); if(a){ e.preventDefault(); } }, true);

let sheet = null, sheetTrack = null;
function buildSheet(){
  sheet = doc.createElement('div'); sheet.id = 'muSheet'; sheet.setAttribute('role', 'dialog'); sheet.setAttribute('aria-label', 'پخش‌کننده');
  sheet.innerHTML = '<div class="ms-bd"></div><div class="ms-card"><div class="ms-bg"></div>'
    + '<div class="ms-grab"></div><button type="button" class="ms-x" aria-label="بستن">' + ICON.close + '</button>'
    + '<div class="ms-cover"><span class="ms-ph">' + ICON.note + '</span><img alt="" hidden></div>'
    + '<div class="ms-title"></div><div class="ms-artist"></div>'
    + '<div class="ms-seek" dir="ltr"><u></u><i></i></div><div class="ms-times" dir="ltr"><span class="ms-c">۰:۰۰</span><span class="ms-r">۰:۰۰</span></div>'
    + '<div class="ms-ctl" dir="ltr"><button type="button" class="ms-speed">۱x</button><button type="button" class="ms-prev" aria-label="قبلی">' + ICON.prev + '</button><button type="button" class="ms-play" aria-label="پخش/توقف">' + ICON.play + '</button><button type="button" class="ms-next" aria-label="بعدی">' + ICON.next + '</button><a class="ms-dl" download aria-label="دانلود">' + ICON.dl + '</a></div>'
    + '<button type="button" class="ms-add">' + ICON.heart + '<span>افزودن به آهنگ‌های پروفایل</span></button></div>';
  doc.body.appendChild(sheet);
  $('.ms-bd', sheet).addEventListener('click', closeSheet); $('.ms-x', sheet).addEventListener('click', closeSheet);
  $('.ms-play', sheet).addEventListener('click', ()=>{ if(sheetTrack) toggle(sheetTrack, queue); });
  $('.ms-prev', sheet).addEventListener('click', ()=> step(-1)); $('.ms-next', sheet).addEventListener('click', ()=> step(1));
  $('.ms-speed', sheet).addEventListener('click', ()=>{ const au = sheetTrack && auMap.get(sheetTrack.src); if(!au) return; const L = [1, 1.5, 2], n = L[(L.indexOf(au.playbackRate) + 1) % L.length] || 1; au.playbackRate = n; paintSheet(au); });
  const sk = $('.ms-seek', sheet); let drag = false;
  const mv = (e)=>{ if(!sheetTrack) return; const r = sk.getBoundingClientRect(); seekFrac(sheetTrack, (e.clientX - r.left) / Math.max(1, r.width)); };
  sk.addEventListener('pointerdown', (e)=>{ drag = true; try{ sk.setPointerCapture(e.pointerId); }catch(_){} mv(e); });
  sk.addEventListener('pointermove', (e)=>{ if(drag) mv(e); });
  ['pointerup','pointercancel','lostpointercapture'].forEach(ev => sk.addEventListener(ev, ()=>{ drag = false; }));
  $('.ms-add', sheet).addEventListener('click', async ()=>{
    const t = sheetTrack; if(!t || !t.mid) return toast('این آهنگ را فقط از داخل چت می‌شود به پروفایل اضافه کرد');
    const b = $('.ms-add', sheet); b.disabled = true;
    const r = await api('add_profile_music', {message_id:t.mid, title:t.title, artist:t.artist || '', duration:t.dur ? Math.round(t.dur) : ''});
    b.disabled = false;
    toast(r.ok ? 'به آهنگ‌های پروفایل اضافه شد' : (r.message || 'افزودن نشد'));
  });
  const card = $('.ms-card', sheet); let y0 = null, dy = 0;
  const reset = ()=>{ y0 = null; card.style.transition = ''; card.style.transform = ''; };
  card.addEventListener('touchstart', (e)=>{ if(e.target.closest('.ms-seek,.ms-ctl,.ms-add')) return; y0 = e.touches[0].clientY; dy = 0; }, {passive:true});
  card.addEventListener('touchmove', (e)=>{ if(y0 == null) return; dy = Math.max(0, e.touches[0].clientY - y0); card.style.transition = 'none'; card.style.transform = 'translate(-50%,' + dy + 'px)'; }, {passive:true});
  const end = ()=>{ if(y0 == null) return; const d = dy; reset(); if(d > 110) closeSheet(); };
  card.addEventListener('touchend', end, {passive:true}); card.addEventListener('touchcancel', end, {passive:true});
  ['mouseup','pointerup','blur'].forEach(ev => window.addEventListener(ev, end, {passive:true}));
  doc.addEventListener('keydown', (e)=>{ if(e.key === 'Escape' && sheet.classList.contains('open')){ closeSheet(); e.stopPropagation(); } }, true);
}
function paintSheet(au){
  const t = sheetTrack; if(!t) return;
  $('.ms-title', sheet).textContent = t.title; $('.ms-artist', sheet).textContent = t.artist || 'خواننده نامشخص';
  const img = $('.ms-cover img', sheet), bg = $('.ms-bg', sheet), cov = $('.ms-cover', sheet);
  if(t.cover){ if(img.getAttribute('src') !== t.cover) img.src = t.cover; img.hidden = false; $('.ms-ph', sheet).style.display = 'none'; cov.style.cssText = ''; bg.style.cssText = 'background-image:url("' + t.cover + '")'; }
  else { img.hidden = true; $('.ms-ph', sheet).style.display = ''; cov.style.cssText = phStyle(t.title); bg.style.cssText = phStyle(t.title) + ';opacity:.45'; }
  const d = au ? au.duration : 0, c = au ? au.currentTime || 0 : 0, playing = !!au && !au.paused;
  $('.ms-seek u', sheet).style.width = (isFinite(d) && d > 0 ? Math.min(100, c / d * 100) : 0) + '%';
  $('.ms-c', sheet).textContent = fmt(c); $('.ms-r', sheet).textContent = isFinite(d) && d > 0 ? '-' + fmt(d - c) : '';
  $('.ms-play', sheet).innerHTML = playing ? ICON.pause : ICON.play; sheet.classList.toggle('playing', playing);
  $('.ms-speed', sheet).textContent = fa(String((au && au.playbackRate) || 1).replace('.5', '٫۵')) + 'x';
  $('.ms-dl', sheet).href = t.src; $('.ms-dl', sheet).setAttribute('download', t.fname || '');
  $('.ms-add', sheet).style.display = t.mid ? '' : 'none';
}
function openSheet(x){
  if(!sheet) buildSheet();
  let t = x;
  if(x instanceof HTMLMediaElement){ t = x._track || Object.assign({src:x.currentSrc || x.src}, parseName(x._title || '')); if(!auMap.has(t.src)){ x._track = t; auMap.set(t.src, x); } }
  sheetTrack = t; if(!auMap.has(t.src)) cur = t;
  paintSheet(auMap.get(t.src)); getMeta(t.src, t.fname).then(m => { if(sheetTrack === t && m.cover && !t.cover){ t.cover = m.cover; paintSheet(auMap.get(t.src)); } });
  sheet.classList.add('open'); doc.documentElement.classList.add('mu-sheet-open');
}
function closeSheet(){ if(sheet){ sheet.classList.remove('open'); } doc.documentElement.classList.remove('mu-sheet-open'); }

function nowHtml(n){
  return '<div class="pp-np"><span class="mu-eq on"><i></i><i></i><i></i></span><div class="pp-np-t"><small>الان دارد گوش می‌دهد</small><b>' + esc(n.title) + '</b>' + (n.artist ? '<em>' + esc(n.artist) + '</em>' : '') + '</div></div>';
}
function rowHtml(m, i){
  return '<button type="button" class="pm-row" data-i="' + i + '" data-src="' + esc(m.file_path) + '"><span class="pm-cover" style="' + phStyle(m.title) + '"><span class="pm-ph">' + ICON.note + '</span></span>'
    + '<span class="pm-t"><b>' + esc(m.title) + '</b><small>' + esc(m.artist || 'خواننده نامشخص') + '</small></span><span class="pm-d">' + (m.duration ? fmt(m.duration) : '') + '</span><span class="pm-pp">' + ICON.play + '</span></button>';
}
function toTrack(m){ return {src:m.file_path, title:m.title || parseName(m.file_name).title, artist:m.artist || '', dur:m.duration || 0, fname:m.file_name || ''}; }
function fillCovers(host, list){
  list.forEach((t, i) => getMeta(t.src, t.fname).then(m => {
    if(!m.cover) return; t.cover = m.cover;
    const row = host.querySelector('.pm-row[data-i="' + i + '"] .pm-cover'); if(!row) return;
    row.style.background = 'none'; let im = row.querySelector('img'); if(!im){ im = doc.createElement('img'); im.alt = ''; row.insertBefore(im, row.firstChild); } im.src = m.cover;
  }));
}
const MU = window.__mu = {
  ppNow:(r)=> (r && r.now_playing) ? nowHtml(r.now_playing) : '<div class="pp-np" hidden></div>',
  ppMusic:(r)=> (r && r.music && r.music.length) ? '<div class="pp-music"><div class="pp-music-h">موسیقی<small>' + fa(r.music.length) + '</small></div>' + r.music.map(rowHtml).join('') + '</div>' : '',
  bindProfile:(body, r)=>{
    if(!body || !r) return;
    const list = (r.music || []).map(toTrack), wrap = $('.pp-music', body);
    if(wrap){
      $$('.pm-row', wrap).forEach(row => row.addEventListener('click', ()=>{ const t = list[Number(row.dataset.i)]; if(t) toggle(t, list); }));
      fillCovers(wrap, list); list.forEach(t => { const au = auMap.get(t.src); if(au) syncUI(au); });
    }
    const modal = $('#profilePreviewModal');
    const tick = async ()=>{
      if(!doc.body.contains(body) || (modal && !modal.classList.contains('open')) || !$('.pp-np', body)) return clearInterval(h);
      if(doc.hidden) return;
      const j = await apiGet('get_now_playing', {user_id:r.id}); if(!j.ok) return;
      const old = $('.pp-np', body); if(!old) return;
      const sig = j.now_playing ? j.now_playing.title + '|' + (j.now_playing.artist || '') : '';
      if(old.dataset.sig === sig) return;
      const tmp = doc.createElement('div'); tmp.innerHTML = MU.ppNow({now_playing:j.now_playing}); const nw = tmp.firstChild; nw.dataset.sig = sig; old.replaceWith(nw);
    };
    const first = $('.pp-np', body); if(first) first.dataset.sig = r.now_playing ? r.now_playing.title + '|' + (r.now_playing.artist || '') : '';
    const h = setInterval(tick, 15000);
  },
  openSheet:openSheet, play:play, toast:toast
};

(function(){
  const page = $('#settingsPanel .settings-tab-page[data-page="edit"]'), tabs = $('#settingsTabs'); if(!page || !tabs) return;
  const sec = doc.createElement('div'); sec.className = 'pm-own-wrap';
  sec.innerHTML = '<div class="section-label">آهنگ‌های پروفایل</div><div class="pm-own"><div class="pm-list"></div><button type="button" class="pm-add">' + ICON.plus + '<span>افزودن آهنگ</span></button><input type="file" accept="audio/*,.mp3,.m4a,.wav,.flac,.ogg,.aac,.opus" multiple hidden></div>'
    + '<div class="pm-sw"><span>نمایش «الان دارد گوش می‌دهد» به دیگران</span><button type="button" class="mu-sw on" role="switch" aria-checked="true" aria-label="نمایش در حال گوش دادن"><i></i></button></div>'
    + '<div class="ep-hint">آهنگ‌های بالا روی پروفایل شما دیده می‌شود. هر وقت آهنگی پخش کنید، دیگران هنگام باز کردن پروفایلتان می‌بینند چه چیزی گوش می‌دهید؛ با خاموش کردن کلید بالا پنهان می‌ماند. حداکثر ۱۵ آهنگ.</div>';
  const out = $('.ep-out', page); page.insertBefore(sec, out || null);
  const listEl = $('.pm-list', sec), addBtn = $('.pm-add', sec), file = $('input[type=file]', sec), sw = $('.mu-sw', sec);
  let items = [];
  function render(){
    listEl.innerHTML = items.length ? items.map((m, i) => '<div class="pm-item" data-i="' + i + '"><button type="button" class="pm-row" data-i="' + i + '" data-src="' + esc(m.file_path) + '"><span class="pm-cover" style="' + phStyle(m.title) + '"><span class="pm-ph">' + ICON.note + '</span></span><span class="pm-t"><b>' + esc(m.title) + '</b><small>' + esc(m.artist || 'خواننده نامشخص') + '</small></span><span class="pm-d">' + (m.duration ? fmt(m.duration) : '') + '</span><span class="pm-pp">' + ICON.play + '</span></button>'
      + '<span class="pm-ctl"><button type="button" data-a="up" aria-label="بالا"' + (i === 0 ? ' disabled' : '') + '>' + ICON.up + '</button><button type="button" data-a="down" aria-label="پایین"' + (i === items.length - 1 ? ' disabled' : '') + '>' + ICON.down + '</button><button type="button" data-a="del" class="del" aria-label="حذف">' + ICON.trash + '</button></span></div>').join('')
      : '<div class="pm-empty">هنوز آهنگی روی پروفایلتان نیست</div>';
    addBtn.style.display = items.length >= 15 ? 'none' : '';
    const tr = items.map(toTrack); fillCovers(listEl, tr);
    $$('.pm-item', listEl).forEach(it => {
      const i = Number(it.dataset.i);
      $('.pm-row', it).addEventListener('click', ()=> toggle(tr[i], tr));
      $$('.pm-ctl button', it).forEach(b => b.addEventListener('click', async ()=>{
        const a = b.dataset.a;
        if(a === 'del'){ if(!confirm('این آهنگ از پروفایل حذف شود؟')) return; const r = await api('remove_profile_music', {id:items[i].id}); if(r.ok){ items = r.music; render(); } else toast('حذف نشد'); return; }
        const j = a === 'up' ? i - 1 : i + 1; if(j < 0 || j >= items.length) return;
        const cp = items.slice(); const x = cp[i]; cp[i] = cp[j]; cp[j] = x; items = cp; render();
        const r = await api('reorder_profile_music', {order:items.map(m => m.id)}); if(r.ok){ items = r.music; render(); }
      }));
    });
    tr.forEach(t => { const au = auMap.get(t.src); if(au) syncUI(au); });
  }
  async function load(){
    const j = await apiGet('get_profile_music', {}); if(!j.ok) return;
    items = j.music || []; render();
    sw.setAttribute('aria-checked', j.np_hide ? 'false' : 'true'); sw.classList.toggle('on', !j.np_hide);
  }
  sw.addEventListener('click', async ()=>{
    const on = sw.getAttribute('aria-checked') !== 'true';
    sw.setAttribute('aria-checked', on ? 'true' : 'false'); sw.classList.toggle('on', on);
    const r = await api('set_np_privacy', {hide:on ? 0 : 1});
    if(!r.ok){ sw.setAttribute('aria-checked', on ? 'false' : 'true'); sw.classList.toggle('on', !on); toast('ذخیره نشد'); }
    else toast(on ? 'دیگران می‌بینند چه گوش می‌دهید' : 'آهنگ در حال پخش شما پنهان شد');
  });
  addBtn.addEventListener('click', ()=> file.click());
  function duration(f){
    return new Promise(res => { const a = new Audio(), u = URL.createObjectURL(f); let d = false;
      const fin = (v)=>{ if(d) return; d = true; try{ URL.revokeObjectURL(u); }catch(_){} res(v); };
      a.preload = 'metadata'; a.addEventListener('loadedmetadata', ()=> fin(isFinite(a.duration) ? Math.round(a.duration) : 0), {once:true}); a.addEventListener('error', ()=> fin(0), {once:true}); setTimeout(()=> fin(0), 4000); a.src = u; });
  }
  file.addEventListener('change', async ()=>{
    const fl = [...file.files]; file.value = ''; if(!fl.length) return;
    addBtn.disabled = true; addBtn.classList.add('busy');
    for(const f of fl){
      if(items.length >= 15){ toast('حداکثر ۱۵ آهنگ'); break; }
      addBtn.querySelector('span').textContent = 'در حال آپلود ' + f.name.slice(0, 24) + '…';
      const m = await metaFromFile(f), d = await duration(f);
      const r = await api('add_profile_music', {file:f, title:m.title, artist:m.artist, duration:d || ''});
      if(r.ok){ items = r.music; render(); } else toast(r.message || 'آپلود ' + f.name + ' ناموفق بود');
    }
    addBtn.disabled = false; addBtn.classList.remove('busy'); addBtn.querySelector('span').textContent = 'افزودن آهنگ';
  });
  const eb = $('.settings-tab-btn[data-tab="edit"]', tabs); if(eb) eb.addEventListener('click', ()=> setTimeout(load, 60));
})();
})();
