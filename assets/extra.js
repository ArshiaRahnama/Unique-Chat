(function(){
'use strict';
const csrfMeta = document.querySelector('meta[name="csrf"]');
const CSRF = csrfMeta ? csrfMeta.content : '';
const box = document.getElementById('messagesEl');

let gPending = false;
function groupKey(r){
  if(!r.classList.contains('msg-row') || r.classList.contains('call') || !r.querySelector(':scope > .bubble')) return null;
  const side = r.classList.contains('out') ? 'out' : 'in';
  return side + ':' + (r.dataset.sender || '');
}
function groupRows(){
  gPending = false;
  if(!box) return;
  const rows = Array.from(box.children);
  rows.forEach((r, i)=>{
    const k = groupKey(r); if(k === null) return;
    const pk = rows[i-1] ? groupKey(rows[i-1]) : null, nk = rows[i+1] ? groupKey(rows[i+1]) : null;
    r.classList.toggle('g-cont', pk === k);
    r.classList.toggle('g-new', pk !== k);
    r.classList.toggle('g-last', nk !== k);
  });
}
if(box){
  new MutationObserver(()=>{ if(gPending) return; gPending = true; requestAnimationFrame(groupRows); }).observe(box, {childList:true});
  groupRows();
}

if(box && box.parentElement){
  const host = box.parentElement;
  if(getComputedStyle(host).position === 'static') host.style.position = 'relative';
  const chip = document.createElement('div'); chip.id = 'floatDate'; chip.setAttribute('aria-hidden','true');
  host.appendChild(chip);
  let hideT = 0, ticking = false;
  const update = ()=>{
    ticking = false;
    const top = box.getBoundingClientRect().top + 40;
    let label = '';
    for(const el of box.children){
      if(el.getBoundingClientRect().bottom > top){
        let p = el;
        while(p && !(p.classList && p.classList.contains('date-sep'))) p = p.previousElementSibling;
        label = p ? p.textContent.trim() : '';
        break;
      }
    }
    if(!label) return;
    chip.textContent = label; chip.classList.add('show');
    clearTimeout(hideT); hideT = setTimeout(()=> chip.classList.remove('show'), 1300);
  };
  box.addEventListener('scroll', ()=>{ if(!ticking){ ticking = true; requestAnimationFrame(update); } }, {passive:true});
}

const list = document.getElementById('chatList');
function markPinned(){
  if(!list) return;
  const items = Array.from(list.querySelectorAll(':scope > .chat-item'));
  items.forEach((it, i)=>{
    const n = items[i+1];
    it.classList.toggle('pin-last', it.classList.contains('is-pinned') && !!n && !n.classList.contains('is-pinned'));
  });
}
async function act(name, cid){
  const fd = new FormData(); fd.append('csrf', CSRF); fd.append('conversation_id', cid);
  try{ await fetch('index.php?action=' + name, {method:'POST', body:fd}); }catch(_){}
}
function ensureActions(row){
  if(row.querySelector(':scope > .sw-actions')) return;
  const a = document.createElement('div'); a.className = 'sw-actions';
  a.innerHTML = '<button type="button" class="sw-ar">آرشیو</button><button type="button" class="sw-mu">بی‌صدا</button><button type="button" class="sw-de">حذف</button>';
  a.addEventListener('click', async (e)=>{
    const b = e.target.closest('button'); if(!b) return; e.stopPropagation();
    const cid = row.dataset.cid; if(!cid) return;
    if(b.classList.contains('sw-de') && !confirm('این گفتگو از لیست شما حذف شود؟')) return closeRow(row);
    await act(b.classList.contains('sw-ar') ? 'toggle_archive' : b.classList.contains('sw-mu') ? 'toggle_mute' : 'hide_conversation', cid);
    if(!b.classList.contains('sw-mu')) row.remove(); else closeRow(row);
  });
  row.appendChild(a);
}
let openRow = null;
function closeRow(row){ if(!row) return; row.classList.add('sw-anim'); row.style.transform = ''; if(openRow === row) openRow = null; setTimeout(()=> row.classList.remove('sw-anim'), 260); }
if(list){
  new MutationObserver(markPinned).observe(list, {childList:true});
  markPinned();
  let sx=0, sy=0, row=null, dx=0, lock=null, W=216;
  list.addEventListener('touchstart', (e)=>{
    const r = e.target.closest('.chat-item'); if(!r || e.touches.length !== 1) return;
    if(openRow && openRow !== r) closeRow(openRow);
    row = r; sx = e.touches[0].clientX; sy = e.touches[0].clientY; dx = 0; lock = null;
  }, {passive:true});
  list.addEventListener('touchmove', (e)=>{
    if(!row) return;
    const x = e.touches[0].clientX - sx, y = e.touches[0].clientY - sy;
    if(lock === null && (Math.abs(x) > 10 || Math.abs(y) > 10)) lock = Math.abs(x) > Math.abs(y) * 1.4 ? 'x' : 'y';
    if(lock !== 'x') return;
    const rtl = getComputedStyle(row).direction === 'rtl', dir = rtl ? 1 : -1;
    const base = row === openRow ? dir * W : 0;
    const v = base + x;
    dx = dir > 0 ? Math.min(W, Math.max(0, v)) : Math.max(-W, Math.min(0, v));
    ensureActions(row); row.classList.add('sw-moving'); row.style.transform = 'translateX(' + dx + 'px)';
  }, {passive:true});
  const end = ()=>{
    if(!row) return;
    const r = row; row = null; r.classList.remove('sw-moving');
    if(lock !== 'x') return;
    r.dataset.swiped = '1'; setTimeout(()=> delete r.dataset.swiped, 350);
    r.classList.add('sw-anim');
    if(Math.abs(dx) > W / 2){ r.style.transform = 'translateX(' + (dx > 0 ? W : -W) + 'px)'; openRow = r; setTimeout(()=> r.classList.remove('sw-anim'), 260); }
    else closeRow(r);
  };
  list.addEventListener('touchend', end); list.addEventListener('touchcancel', end);
  ['mouseup','pointerup','pointercancel','blur'].forEach(ev => window.addEventListener(ev, end, {passive:true}));
  document.addEventListener('visibilitychange', ()=>{ if(document.hidden) end(); });
  // کلیک بعد از swipe نباید چت را باز کند
  list.addEventListener('click', (e)=>{
    const r = e.target.closest('.chat-item');
    if(r && (r.dataset.swiped === '1' || r === openRow) && !e.target.closest('.sw-actions')){ e.stopPropagation(); e.preventDefault(); if(r === openRow) closeRow(r); }
  }, true);
}
})();

(function(){
'use strict';
const $ = (s)=> document.querySelector(s);
const CSRF = (document.querySelector('meta[name="csrf"]')||{}).content || '';
const input = $('#msgInput'), sendBtn = $('#sendBtn'), box = $('#messagesEl');

let silentNext = false;
const _fetch = window.fetch;
window.fetch = function(u, o){
  try{
    if(silentNext && typeof u === 'string' && u.indexOf('action=send_message') > -1 && o && o.body instanceof FormData){
      o.body.append('silent', '1'); silentNext = false;
    }
  }catch(_){}
  return _fetch.apply(this, arguments);
};
if(sendBtn && input){
  let t = 0, fired = false;
  const menu = document.createElement('div'); menu.id = 'silentMenu';
  menu.innerHTML = '<button type="button">🔕 ارسال بی‌صدا</button>';
  sendBtn.parentElement.appendChild(menu);
  const hide = ()=> menu.classList.remove('open');
  sendBtn.addEventListener('pointerdown', ()=>{
    fired = false; clearTimeout(t);
    t = setTimeout(()=>{ if(input.value.trim()){ fired = true; menu.classList.add('open'); if(navigator.vibrate) navigator.vibrate(8); } }, 450);
  });
  ['pointerup','pointerleave','pointercancel'].forEach(e=> sendBtn.addEventListener(e, ()=> clearTimeout(t)));
  sendBtn.addEventListener('click', (e)=>{ if(fired){ e.stopImmediatePropagation(); e.preventDefault(); fired = false; } }, true);
  sendBtn.addEventListener('contextmenu', (e)=>{ if(input.value.trim()) e.preventDefault(); });
  menu.firstChild.addEventListener('click', ()=>{ hide(); silentNext = true; sendBtn.click(); setTimeout(()=>{ silentNext = false; }, 4000); });
  document.addEventListener('pointerdown', (e)=>{ if(!menu.contains(e.target) && e.target !== sendBtn) hide(); });
}

if(input){
  const bar = document.createElement('div'); bar.id = 'fmtBar';
  const defs = [['B','**','درشت'],['I','__','کج'],['S','~~','خط‌خورده'],['‹/›','`','کد'],['👁','||','اسپویلر']];
  defs.forEach(([l, m, tip])=>{
    const b = document.createElement('button'); b.type = 'button'; b.textContent = l; b.title = tip; b.setAttribute('aria-label', tip);
    if(l === 'B') b.style.fontWeight = '900'; if(l === 'I') b.style.fontStyle = 'italic'; if(l === 'S') b.style.textDecoration = 'line-through';
    b.addEventListener('mousedown', (e)=> e.preventDefault());
    b.addEventListener('click', ()=>{
      const a = input.selectionStart, z = input.selectionEnd; if(a === z) return;
      const sel = input.value.slice(a, z);
      const wrapped = sel.startsWith(m) && sel.endsWith(m) && sel.length >= 2*m.length ? sel.slice(m.length, -m.length) : m + sel + m;
      input.setRangeText(wrapped, a, z, 'select'); input.dispatchEvent(new Event('input', {bubbles:true})); input.focus();
    });
    bar.appendChild(b);
  });
  (input.closest('.input-pill') || input.parentElement).appendChild(bar);
  const upd = ()=> bar.classList.toggle('open', document.activeElement === input && input.selectionStart !== input.selectionEnd);
  ['select','keyup','mouseup','touchend','blur','input'].forEach(e=> input.addEventListener(e, ()=> setTimeout(upd, 0)));
  document.addEventListener('selectionchange', upd);
}

const actions = $('.chat-header-actions');
if(box && actions){
  const tb = document.createElement('button'); tb.className = 'icon-btn'; tb.type = 'button'; tb.id = 'selModeBtn'; tb.setAttribute('aria-label', 'انتخاب پیام‌ها');
  tb.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.7 2.7L16 9.5"/></svg>';
  actions.insertBefore(tb, actions.firstChild);
  const host = box.parentElement;
  const bar = document.createElement('div'); bar.id = 'selBar';
  bar.innerHTML = '<button type="button" data-a="copy">کپی</button><button type="button" data-a="fwd">فوروارد</button><button type="button" data-a="star">ستاره</button><span id="selCount"></span><button type="button" data-a="del" class="danger">حذف</button><button type="button" data-a="x" aria-label="لغو">✕</button>';
  host.appendChild(bar);
  let on = false;
  const picked = ()=> Array.from(box.querySelectorAll('.msg-row.sel'));
  const refresh = ()=>{ const n = picked().length; bar.querySelector('#selCount').textContent = n ? n.toLocaleString('fa-IR') + ' انتخاب‌شده' : 'پیامی انتخاب نشده'; };
  const setMode = (v)=>{ on = v; document.body.classList.toggle('sel-mode', v); picked().forEach(r=> r.classList.remove('sel')); refresh(); };
  tb.addEventListener('click', ()=> setMode(!on));
  window.PM_select = (id)=>{ setMode(true); const r = box.querySelector('.msg-row[data-id="' + String(id).replace(/"/g,'') + '"]'); if(r){ r.classList.add('sel'); refresh(); } };
  window.PM_selectExit = ()=>{ if(on) setMode(false); };
  const backBtn = document.getElementById('backBtn'); if(backBtn) backBtn.addEventListener('click', ()=>{ if(on) setMode(false); });
  const appRoot = document.getElementById('app');
  if(appRoot) new MutationObserver(()=>{ if(on && window.matchMedia('(max-width:860px)').matches && !appRoot.classList.contains('chat-open')) setMode(false); }).observe(appRoot, {attributes:true, attributeFilter:['class']});
  box.addEventListener('click', (e)=>{
    if(!on) return;
    const row = e.target.closest('.msg-row'); if(!row || !row.dataset.id) return;
    e.stopPropagation(); e.preventDefault(); row.classList.toggle('sel'); refresh();
  }, true);
  const post = (name, data)=>{ const fd = new FormData(); fd.append('csrf', CSRF); for(const k in data) fd.append(k, data[k]); return fetch('index.php?action=' + name, {method:'POST', body:fd}).then(r=> r.json()).catch(()=> ({ok:false})); };
  bar.addEventListener('click', async (e)=>{
    const b = e.target.closest('button'); if(!b) return;
    const rows = picked(), a = b.dataset.a;
    if(a === 'x') return setMode(false);
    if(!rows.length) return;
    if(a === 'fwd'){ if(window.PM_forward) window.PM_forward(rows.map(r=> r.dataset.id)); return; }
    if(a === 'copy'){
      const txt = rows.map(r=> (r.querySelector('.b-text')||{}).textContent || '').filter(Boolean).join('\n');
      try{ await navigator.clipboard.writeText(txt); }catch(_){ const t = document.createElement('textarea'); t.value = txt; document.body.appendChild(t); t.select(); try{ document.execCommand('copy'); }catch(_){} t.remove(); }
      return setMode(false);
    }
    if(a === 'star'){ for(const r of rows) await post('toggle_star', {message_id: r.dataset.id}); return setMode(false); }
    if(a === 'del'){
      if(!confirm(rows.length.toLocaleString('fa-IR') + ' پیام حذف شود؟ (پیام‌های خودتان برای همه حذف می‌شود)')) return;
      for(const r of rows){ const rr = await post('delete_message', {message_id: r.dataset.id, mode: r.classList.contains('out') ? 'everyone' : 'me'}); if(rr.ok) r.remove(); }
      setMode(false);
    }
  });
  document.addEventListener('keydown', (e)=>{ if(e.key === 'Escape' && on) setMode(false); });
}
})();

(function(){
'use strict';
const MAX_SIDE = 1920, QUALITY = 0.82, MIN_BYTES = 800 * 1024;
async function shrink(file){
  if(!/^image\/(jpeg|webp)$/.test(file.type) || file.size < MIN_BYTES || !window.createImageBitmap) return file;
  try{
    const bmp = await createImageBitmap(file, {imageOrientation:'from-image'});
    const k = Math.min(1, MAX_SIDE / Math.max(bmp.width, bmp.height));
    const w = Math.round(bmp.width * k), h = Math.round(bmp.height * k);
    const c = document.createElement('canvas'); c.width = w; c.height = h;
    c.getContext('2d').drawImage(bmp, 0, 0, w, h); if(bmp.close) bmp.close();
    const blob = await new Promise(r=> c.toBlob(r, 'image/jpeg', QUALITY));
    if(!blob || blob.size >= file.size) return file;
    return new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', {type:'image/jpeg', lastModified: file.lastModified});
  }catch(_){ return file; }
}
document.addEventListener('change', async (e)=>{
  const inp = e.target;
  if(!(inp instanceof HTMLInputElement) || inp.type !== 'file' || inp._shrunk || !inp.files || !inp.files.length) return;
  if(!/image/.test(inp.accept || '') || /gif|video|application/.test(inp.accept || '')) return;
  const files = Array.from(inp.files);
  if(!files.some(f=> /^image\/(jpeg|webp)$/.test(f.type) && f.size >= MIN_BYTES)) return;
  e.stopImmediatePropagation();
  const out = await Promise.all(files.map(shrink));
  try{
    const dt = new DataTransfer(); out.forEach(f=> dt.items.add(f)); inp.files = dt.files;
  }catch(_){}
  inp._shrunk = true; inp.dispatchEvent(new Event('change', {bubbles:true})); inp._shrunk = false;
}, true);
})();

(function(){
'use strict';
const seg = document.getElementById('lastSeenPrivacySeg'); if(!seg) return;
const CSRF = (document.querySelector('meta[name="csrf"]')||{}).content || '';
const wrap = document.createElement('div');
wrap.innerHTML =
  '<div class="section-label">چه کسی مرا به گروه اضافه کند</div>' +
  '<div class="seg-control" id="allowGroupAddSeg"><button data-val="everyone" class="seg-btn">همه</button><button data-val="nobody" class="seg-btn">هیچ‌کس</button></div>' +
  '<div class="section-label">رسید خواندن</div>' +
  '<div class="seg-control" id="readReceiptSeg"><button data-val="0" class="seg-btn">نمایش «دیده‌شد»</button><button data-val="1" class="seg-btn">پنهان</button></div>';
seg.after(...Array.from(wrap.childNodes));
const g = document.getElementById('allowGroupAddSeg'), r = document.getElementById('readReceiptSeg');
const state = {allow:'everyone', hide:'0'};
const paint = ()=>{
  g.querySelectorAll('.seg-btn').forEach(b=> b.classList.toggle('active', b.dataset.val === state.allow));
  r.querySelectorAll('.seg-btn').forEach(b=> b.classList.toggle('active', b.dataset.val === state.hide));
};
async function call(save){
  const fd = new FormData(); fd.append('csrf', CSRF);
  if(save){ fd.append('allow_group_add', state.allow); if(state.hide === '1') fd.append('hide_read_receipts', '1'); }
  try{
    const j = await (await fetch('index.php?action=' + (save ? 'set_privacy_extra' : 'get_privacy_extra'), {method:'POST', body:fd})).json();
    if(j.ok){ state.allow = j.allow_group_add; state.hide = String(j.hide_read_receipts); paint(); }
  }catch(_){}
}
g.addEventListener('click', (e)=>{ const b = e.target.closest('.seg-btn'); if(b){ state.allow = b.dataset.val; paint(); call(true); } });
r.addEventListener('click', (e)=>{ const b = e.target.closest('.seg-btn'); if(b){ state.hide = b.dataset.val; paint(); call(true); } });
call(false);
})();

(function(){
'use strict';
const map = {'۰':'0','۱':'1','۲':'2','۳':'3','۴':'4','۵':'5','۶':'6','۷':'7','۸':'8','۹':'9','٠':'0','١':'1','٢':'2','٣':'3','٤':'4','٥':'5','٦':'6','٧':'7','٨':'8','٩':'9'};
document.addEventListener('input', (e)=>{
  const el = e.target;
  if(!(el instanceof HTMLInputElement)) return;
  if(!(el.type === 'tel' || el.inputMode === 'numeric' || el.inputMode === 'tel')) return;
  const v = el.value; if(!/[۰-۹٠-٩]/.test(v)) return;
  const pos = el.selectionStart;
  el.value = v.replace(/[۰-۹٠-٩]/g, c=> map[c]);
  try{ el.setSelectionRange(pos, pos); }catch(_){}
}, true);
})();

(function(){
'use strict';
const POLL = /action=(get_chats|get_messages|check_incoming_call|unread_notifications_count|get_notifications|call_status|get_ice_candidates)\b/;
let fails = 0, blockedUntil = 0;
const base = window.fetch;
window.fetch = function(u, o){
  const url = typeof u === 'string' ? u : (u && u.url) || '';
  if(!POLL.test(url)) return base.apply(this, arguments);
  if(/call_status|get_ice_candidates/.test(url)) return base.apply(this, arguments);
  if(Date.now() < blockedUntil) return Promise.reject(new TypeError('network backoff'));
  const ctl = typeof AbortController !== 'undefined' ? new AbortController() : null;
  const timer = ctl ? setTimeout(()=> ctl.abort(), 15000) : 0;
  const args = Array.prototype.slice.call(arguments);
  if(ctl && !(args[1] && args[1].signal)) args[1] = Object.assign({}, args[1] || {}, {signal: ctl.signal});
  return base.apply(this, args).then((r)=>{ clearTimeout(timer); fails = 0; blockedUntil = 0; return r; }, (e)=>{
    clearTimeout(timer);
    fails++; blockedUntil = Date.now() + Math.min(60000, 2000 * Math.pow(2, Math.min(fails, 5)));
    throw e;
  });
};
window.addEventListener('online', ()=>{ fails = 0; blockedUntil = 0; });
})();

(function(){
'use strict';
const menu = document.getElementById('contextMenu'); if(!menu) return;
new MutationObserver(()=>{
  if(menu.querySelector('[data-sel]') || !menu.querySelector('[data-a="unread"]')) return;
  if(!document.getElementById('selModeBtn') || !document.querySelector('.app.chat-open')) return;
  const b = document.createElement('button'); b.dataset.sel = '1'; b.textContent = '☑︎ انتخاب پیام‌ها';
  b.addEventListener('click', ()=>{ document.getElementById('selModeBtn').click(); });
  menu.insertBefore(b, menu.firstChild);
}).observe(menu, {childList:true});
})();

(function(){
'use strict';
const emoji = document.getElementById('emojiBtn'), pill = document.getElementById('inputPill'), input = document.getElementById('msgInput'), send = document.getElementById('sendBtn');
if(emoji && pill && input && emoji.parentElement !== pill) pill.appendChild(emoji);
function sync(){ if(send && input) send.classList.toggle('has-text', input.value.trim().length > 0); }
if(input){ input.addEventListener('input', sync); }
const icon = document.getElementById('sendIcon');
if(icon) new MutationObserver(sync).observe(icon, {childList:true});
sync();
function dark(){
  const c = getComputedStyle(document.body).getPropertyValue('--bg-chat').trim() || getComputedStyle(document.body).backgroundColor;
  const m = c.match(/#([0-9a-f]{6})/i); let l = 1;
  if(m){ const n = parseInt(m[1], 16); l = (0.299*(n>>16) + 0.587*((n>>8)&255) + 0.114*(n&255)) / 255; }
  else { const r = c.match(/\d+/g); if(r) l = (0.299*r[0] + 0.587*r[1] + 0.114*r[2]) / 255; }
  document.body.classList.toggle('tg-dark', l < 0.45);
}
dark();
new MutationObserver(dark).observe(document.body, {attributes:true, attributeFilter:['data-mode','data-accent','data-theme','class','style']});
new MutationObserver(dark).observe(document.documentElement, {attributes:true});
if(window.matchMedia) matchMedia('(prefers-color-scheme: dark)').addEventListener('change', dark);
})();

(function(){
'use strict';
function cardify(page){
  if(page.dataset.cards) return; page.dataset.cards = '1';
  let run = [];
  const flush = (before)=>{
    if(!run.length) return;
    const card = document.createElement('div'); card.className = 'tg-card';
    run[0].before(card); run.forEach(n=> card.appendChild(n)); run = [];
  };
  Array.from(page.children).forEach((el)=>{
    const skip = el.classList.contains('section-label') || el.classList.contains('profile-block') || el.tagName === 'SCRIPT' || el.tagName === 'STYLE' || el.classList.contains('tg-card') || el.hidden;
    const rowish = el.classList.contains('settings-row') || el.classList.contains('seg-control') || el.classList.contains('wallpaper-row');
    if(skip || !rowish){ flush(); return; }
    run.push(el);
  });
  flush();
}
function run(){ document.querySelectorAll('#settingsPanel .settings-tab-page').forEach(cardify); }
run();
new MutationObserver(run).observe(document.getElementById('settingsPanel') || document.body, {childList:true, subtree:true});
})();

(function(){
'use strict';
const h = document.querySelector('.sidebar-header'); if(!h || document.getElementById('tgTitle')) return;
const t = document.createElement('div'); t.id = 'tgTitle'; t.textContent = 'گفتگوها';
const sb = h.querySelector('.search-box'); if(sb) sb.after(t); else h.appendChild(t);
const folderTabs = document.getElementById('folderBar');
})();

(function(){
'use strict';
const P = {"#hamburgerBtn": "<line x1=\"4\" x2=\"20\" y1=\"12\" y2=\"12\" /><line x1=\"4\" x2=\"20\" y1=\"6\" y2=\"6\" /><line x1=\"4\" x2=\"20\" y1=\"18\" y2=\"18\" />", "#newChatBtn": "<path d=\"M12 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7\" /><path d=\"M18.375 2.625a1 1 0 0 1 3 3l-9.013 9.014a2 2 0 0 1-.853.505l-2.873.84a.5.5 0 0 1-.62-.62l.84-2.873a2 2 0 0 1 .506-.852z\" />", "#notifBellBtn": "<path d=\"M10.268 21a2 2 0 0 0 3.464 0\" /><path d=\"M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326\" />", "#bnChat": "<path d=\"M7.9 20A9 9 0 1 0 4 16.1L2 22Z\" />", "#bnGroups": "<path d=\"M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2\" /><circle cx=\"9\" cy=\"7\" r=\"4\" /><path d=\"M22 21v-2a4 4 0 0 0-3-3.87\" /><path d=\"M16 3.13a4 4 0 0 1 0 7.75\" />", "#bnChannels": "<path d=\"m3 11 18-5v12L3 14v-3z\" /><path d=\"M11.6 16.8a3 3 0 1 1-5.8-1.6\" />", "#callBtn": "<path d=\"M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z\" />", "#videoBtn": "<path d=\"m16 13 5.223 3.482a.5.5 0 0 0 .777-.416V7.87a.5.5 0 0 0-.752-.432L16 10.5\" /><rect x=\"2\" y=\"6\" width=\"14\" height=\"12\" rx=\"2\" />", "#searchInChatBtn": "<circle cx=\"11\" cy=\"11\" r=\"8\" /><path d=\"m21 21-4.3-4.3\" />", "#chatMenuBtn": "<circle cx=\"12\" cy=\"12\" r=\"1\" /><circle cx=\"12\" cy=\"5\" r=\"1\" /><circle cx=\"12\" cy=\"19\" r=\"1\" />", "#backBtn": "<path d=\"m9 18 6-6-6-6\" />", "#attachBtn": "<path d=\"M13.234 20.252 21 12.3\" /><path d=\"m16 6-8.414 8.586a2 2 0 0 0 0 2.828 2 2 0 0 0 2.828 0l8.414-8.586a4 4 0 0 0 0-5.656 4 4 0 0 0-5.656 0l-8.415 8.585a6 6 0 1 0 8.486 8.486\" />", "#emojiBtn": "<circle cx=\"12\" cy=\"12\" r=\"10\" /><path d=\"M8 14s1.5 2 4 2 4-2 4-2\" /><line x1=\"9\" x2=\"9.01\" y1=\"9\" y2=\"9\" /><line x1=\"15\" x2=\"15.01\" y1=\"9\" y2=\"9\" />", "#videoNoteBtn": "<circle cx=\"12\" cy=\"12\" r=\"10\" /><polygon points=\"10 8 16 12 10 16 10 8\" />", "#selModeBtn": "<circle cx=\"12\" cy=\"12\" r=\"10\" /><path d=\"m9 12 2 2 4-4\" />"};
const keep = {'#bnChat':1,'#bnGroups':1,'#bnChannels':1};
function swap(){
  Object.keys(P).forEach((q)=>{
    const b = document.querySelector(q); if(!b) return;
    const old = b.querySelector(':scope > svg'); if(!old || old.dataset.lu) return;
    const n = document.createElementNS('http://www.w3.org/2000/svg','svg');
    n.setAttribute('viewBox','0 0 24 24'); n.setAttribute('fill','none'); n.setAttribute('stroke','currentColor');
    n.setAttribute('stroke-width','1.9'); n.setAttribute('stroke-linecap','round'); n.setAttribute('stroke-linejoin','round'); n.dataset.lu = '1';
    n.innerHTML = P[q]; old.replaceWith(n);
  });
}
swap();
const sb = document.getElementById('selModeBtn');
setTimeout(swap, 600);
})();

(function(){
'use strict';
const P = {"#toggleMicBtn": "<path d=\"M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z\" /><path d=\"M19 10v2a7 7 0 0 1-14 0v-2\" /><line x1=\"12\" x2=\"12\" y1=\"19\" y2=\"22\" />", "#toggleCamBtn": "<path d=\"m16 13 5.223 3.482a.5.5 0 0 0 .777-.416V7.87a.5.5 0 0 0-.752-.432L16 10.5\" /><rect x=\"2\" y=\"6\" width=\"14\" height=\"12\" rx=\"2\" />", "#flipCamBtn": "<path d=\"M11 19H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h5\" /><path d=\"M13 5h7a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-5\" /><circle cx=\"12\" cy=\"12\" r=\"3\" /><path d=\"m18 22-3-3 3-3\" /><path d=\"m6 2 3 3-3 3\" />", "#toggleScreenBtn": "<path d=\"m9 10 3-3 3 3\" /><path d=\"M12 13V7\" /><rect width=\"20\" height=\"14\" x=\"2\" y=\"3\" rx=\"2\" /><path d=\"M12 17v4\" /><path d=\"M8 21h8\" />", "#toggleRecordBtn": "<circle cx=\"12\" cy=\"12\" r=\"10\" /><circle cx=\"12\" cy=\"12\" r=\"1\" />", "#hangupBtn": "<path d=\"M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z\" />", "#cancelCallBtn": "<path d=\"M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z\" />", "#declineCallBtn": "<path d=\"M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z\" />", "#acceptCallBtn": "<path d=\"M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z\" />"};
function swap(){
  Object.keys(P).forEach((q)=>{
    const b = document.querySelector(q); if(!b) return;
    const old = b.querySelector(':scope > svg'); if(!old || old.dataset.lu) return;
    const n = document.createElementNS('http://www.w3.org/2000/svg','svg');
    n.setAttribute('viewBox','0 0 24 24'); n.setAttribute('fill','none'); n.setAttribute('stroke','currentColor');
    n.setAttribute('stroke-width','1.8'); n.setAttribute('stroke-linecap','round'); n.setAttribute('stroke-linejoin','round'); n.dataset.lu = '1';
    n.innerHTML = P[q]; old.replaceWith(n);
  });
}
swap(); setTimeout(swap, 800);
})();

(function(){
  'use strict';
  const csrf = ()=> (document.querySelector('meta[name="csrf"]')||{}).content || '';
  const el = document.getElementById('messagesEl'); if(!el) return;
  let last = 0, lx = 0, ly = 0, lt = null;
  function react(row, x, y){
    if(document.body.classList.contains('no-reactions')) return;
    const id = row.dataset.id; if(!id) return;
    const b = document.createElement('div'); b.className='heart-burst'; b.textContent='❤️'; b.style.left=x+'px'; b.style.top=y+'px';
    document.body.appendChild(b); setTimeout(()=>b.remove(), 900);
    if(row.querySelector('.reaction-pill.mine[data-emoji="❤️"]')) return;
    const fd = new FormData(); fd.append('csrf', csrf()); fd.append('message_id', id); fd.append('emoji','❤️');
    fetch('index.php?action=toggle_reaction',{method:'POST',body:fd}).then(r=>r.json()).then(r=>{
      if(!r.ok) return;
      let bar = row.querySelector('.reaction-bar');
      if(!bar){ bar = document.createElement('div'); bar.className='reaction-bar'; bar.style.justifyContent = row.classList.contains('out')?'flex-end':'flex-start'; row.appendChild(bar); }
      bar.innerHTML = (r.reactions||[]).map(x=>`<button type="button" class="reaction-pill ${x.mine?'mine':''} just" data-emoji="${x.emoji}">${x.emoji} ${String(x.count).replace(/\d/g,d=>'۰۱۲۳۴۵۶۷۸۹'[d])}</button>`).join('');
    }).catch(()=>{});
  }
  el.addEventListener('pointerup', e=>{
    if(e.pointerType==='mouse' && e.button!==0) return;
    const bub = e.target.closest && e.target.closest('.bubble'); if(!bub || e.target.closest('a,button,video,audio,input,.reaction-pill')) return;
    const row = bub.closest('.msg-row'); if(!row || row.classList.contains('call')) return;
    const now = Date.now(), d = Math.hypot(e.clientX-lx, e.clientY-ly);
    if(now-last < 320 && d < 40){ last = 0; react(row, e.clientX, e.clientY); }
    else { last = now; lx = e.clientX; ly = e.clientY; }
  });
})();

(function(){
'use strict';
const targets = [document.getElementById('tgTitle'), document.querySelector('#tabContacts .tv-head h3'), document.querySelector('#tabCalls .tv-head h3')].filter(Boolean);
if(!targets.length) return;
targets.forEach(t => { t.dataset.base = t.textContent; });
let state = 'ok', fails = 0;
const LABEL = { wait: 'در انتظار شبکه…', connect: 'در حال اتصال…' };
function render(){
  targets.forEach(t=>{
    if(state === 'ok'){ t.textContent = t.dataset.base; t.classList.remove('tg-connecting'); }
    else { t.innerHTML = '<span class="tg-spin" aria-hidden="true"></span>' + LABEL[state]; t.classList.add('tg-connecting'); }
  });
}
function set(s){ if(s === state) return; state = s; render(); }
window.addEventListener('offline', ()=> set('wait'));
window.addEventListener('online', ()=>{
  set('connect');
  try{ window.fetch('index.php?action=unread_notifications_count').catch(()=>{}); }catch(_){}
});
if(navigator.onLine === false) set('wait');
const POLL = /action=(get_chats|get_messages|unread_notifications_count|get_notifications|check_incoming_call)\b/;
const prev = window.fetch;
window.fetch = function(u){
  const url = typeof u === 'string' ? u : (u && u.url) || '';
  if(!POLL.test(url)) return prev.apply(this, arguments);
  return prev.apply(this, arguments).then((r)=>{
    if(r && r.status >= 500){ fails++; if(fails >= 2 && navigator.onLine !== false) set('connect'); }
    else { fails = 0; if(navigator.onLine !== false) set('ok'); }
    return r;
  }, (e)=>{
    fails++;
    if(navigator.onLine === false) set('wait'); else if(fails >= 2) set('connect');
    throw e;
  });
};
})();

(function(){
'use strict';
const app = document.querySelector('.app');
if(!app || !window.HTMLMediaElement) return;
const fa = (s)=> String(s).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);
const fmt = (t)=>{ if(!isFinite(t) || t < 0) t = 0; t = Math.floor(t); return fa(Math.floor(t/60) + ':' + String(t%60).padStart(2,'0')); };
const bar = document.createElement('div');
bar.id = 'miniPlayer'; bar.hidden = true; bar.setAttribute('role','region'); bar.setAttribute('aria-label','پخش‌کننده');
bar.innerHTML = '<button type="button" class="mp-play" aria-label="پخش/توقف"></button><div class="mp-txt"><b class="mp-title"></b><small class="mp-time"></small></div><button type="button" class="mp-speed" aria-label="سرعت پخش">۱x</button><button type="button" class="mp-x" aria-label="بستن"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button><i class="mp-bar"><u></u></i>';
document.body.appendChild(bar);
const ICON_PLAY = '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M8 5.5v13l11-6.5z"/></svg>';
const ICON_PAUSE = '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M7 5h3.5v14H7zM13.5 5H17v14h-3.5z"/></svg>';
const btn = bar.querySelector('.mp-play'), titleEl = bar.querySelector('.mp-title'), timeEl = bar.querySelector('.mp-time'), fill = bar.querySelector('.mp-bar u');
let cur = null;
const speedBtn = bar.querySelector('.mp-speed');
const SPEEDS = [1, 1.5, 2];

function titleFor(el){
  if(el._title) return el._title;
  if(el.dataset && el.dataset.title) return el.dataset.title;
  const pr = el.closest && el.closest('.pps-row'); if(pr){ const b = pr.querySelector('b'); if(b) return b.textContent.trim(); }
  const row = el.closest && el.closest('.msg-row');
  if(row){
    const who = document.getElementById('chatHeaderWho');
    const name = row.classList.contains('out') ? 'شما' : ((who && who.innerText.split('\n')[0].trim()) || '');
    return 'پیام صوتی' + (name ? ' · ' + name : '');
  }
  return 'در حال پخش';
}
function place(){
  if(bar.hidden) return;
  const mobile = window.matchMedia('(max-width:860px)').matches;
  let h = null;
  if(mobile && app.classList.contains('chat-open')) h = document.querySelector('.chat-header');
  else if(mobile) h = document.querySelector('.tab-view:not([hidden]) .tv-head') || document.querySelector('.sidebar-header');
  else h = document.querySelector('.sidebar-header');
  const r = h ? h.getBoundingClientRect() : { bottom: 56, left: 0, width: window.innerWidth };
  bar.style.top = Math.max(0, Math.round(r.bottom)) + 'px';
  if(mobile){ bar.style.left = '0'; bar.style.right = '0'; bar.style.width = 'auto'; }
  else { bar.style.left = Math.round(r.left) + 'px'; bar.style.right = 'auto'; bar.style.width = Math.round(r.width) + 'px'; }
  document.documentElement.style.setProperty('--mp-h', '50px');
}
function show(el){
  cur = el; bar.hidden = false; titleEl.textContent = titleFor(el);
  speedBtn.textContent = fa(String(el.playbackRate || 1).replace('.5','٫۵')) + 'x';
  document.documentElement.classList.add('mp-on'); place(); sync();
}
function hide(){
  bar.hidden = true; document.documentElement.classList.remove('mp-on'); document.documentElement.style.removeProperty('--mp-h');
}
function sync(){
  if(!cur) return;
  btn.innerHTML = cur.paused ? ICON_PLAY : ICON_PAUSE;
  const d = cur.duration, t = cur.currentTime || 0;
  timeEl.textContent = isFinite(d) && d > 0 ? fmt(t) + ' / ' + fmt(d) : fmt(t);
  fill.style.width = (isFinite(d) && d > 0 ? Math.min(100, t / d * 100) : 0) + '%';
}
const origPlay = HTMLMediaElement.prototype.play;
HTMLMediaElement.prototype.play = function(){
  const r = origPlay.apply(this, arguments);
  if(this.tagName === 'AUDIO'){
    if(cur && cur !== this && !cur.paused){ try{ cur.pause(); }catch(_){} }
    if(!this._mpBound){
      this._mpBound = true;
      ['timeupdate','play','pause','durationchange'].forEach(ev => this.addEventListener(ev, ()=>{ if(cur === this) sync(); }));
      this.addEventListener('ended', ()=>{ if(cur === this){ cur = null; hide(); } });
    }
    show(this);
  }
  return r;
};
speedBtn.addEventListener('click', ()=>{ if(!cur) return; const i = SPEEDS.indexOf(cur.playbackRate); const n = SPEEDS[(i + 1) % SPEEDS.length]; cur.playbackRate = n; speedBtn.textContent = fa(String(n).replace('.5','٫۵')) + 'x'; });
btn.addEventListener('click', ()=>{ if(!cur) return; if(cur.paused) cur.play().catch(()=>{}); else cur.pause(); });
bar.querySelector('.mp-x').addEventListener('click', (e)=>{ e.stopPropagation(); if(cur){ try{ cur.pause(); }catch(_){} cur = null; } hide(); });
bar.querySelector('.mp-txt').addEventListener('click', ()=>{
  if(cur && cur._music && window.__mu && window.__mu.openSheet){ window.__mu.openSheet(cur); return; }
  const row = cur && cur.closest && cur.closest('.msg-row');
  if(row && document.body.contains(row)) row.scrollIntoView({ behavior: 'smooth', block: 'center' });
});
window.addEventListener('resize', place);
new MutationObserver(()=> setTimeout(place, 60)).observe(app, { attributes: true, attributeFilter: ['class'] });
document.addEventListener('click', (e)=>{ if(e.target.closest('.bn-item')) setTimeout(place, 80); }, true);
})();

(function(){
'use strict';
const AUDIO_RE = /\.(mp3|m4a|wav|flac|ogg|aac|opus)(\?|$)/i;
const players = new Map();
document.addEventListener('click', (e)=>{
  const ico = e.target.closest && e.target.closest('.doc-link .doc-ico');
  if(!ico) return;
  const a = ico.closest('a.doc-link'); if(!a) return;
  const href = a.getAttribute('href') || '';
  if(!AUDIO_RE.test(href) && !AUDIO_RE.test(a.getAttribute('download') || '')) return;
  e.preventDefault(); e.stopPropagation();
  let au = players.get(href);
  if(!au){ au = new Audio(href); au._title = a.getAttribute('download') || 'آهنگ'; players.set(href, au); au.addEventListener('ended', ()=>{ a.classList.remove('playing'); }); }
  if(!au.paused){ au.pause(); a.classList.remove('playing'); }
  else { a.classList.add('playing'); au.play().catch(()=>{ a.classList.remove('playing'); }); }
}, true);
})();


(function(){
'use strict';
const top = document.createElement('div');
top.id = 'ytTop'; top.innerHTML = '<i></i>';
document.body.appendChild(top);
const fill = top.firstChild;
let inflight = 0, showT = null, active = false, doneT = null;
const USER_ACTIONS = /action=(send_message|get_messages|search_messages|search_users|get_public_profile|get_shared_media|get_my_contacts|get_call_history|add_contact|get_group_info|forward_messages|delete_messages|upload_chunk)\b/;
function start(){
  active = true; clearTimeout(doneT);
  top.classList.add('on'); fill.style.transition = 'none'; fill.style.width = '0%';
  void fill.offsetWidth;
  fill.style.transition = 'width 6s cubic-bezier(.08,.75,.2,1)'; fill.style.width = '88%';
}
function finish(){
  if(!active) return; active = false;
  fill.style.transition = 'width .2s ease-out'; fill.style.width = '100%';
  doneT = setTimeout(()=>{ top.classList.remove('on'); fill.style.transition = 'none'; fill.style.width = '0%'; }, 320);
}
const prev = window.fetch;
window.fetch = function(u){
  const url = typeof u === 'string' ? u : (u && u.url) || '';
  if(!USER_ACTIONS.test(url)) return prev.apply(this, arguments);
  inflight++;
  if(inflight === 1){ clearTimeout(showT); showT = setTimeout(start, 350); }
  const done = ()=>{ inflight = Math.max(0, inflight - 1); if(inflight === 0){ clearTimeout(showT); finish(); } };
  const p = prev.apply(this, arguments);
  p.then(done, done);
  return p;
};
try{
  const standalone = window.navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches;
  const ios = /iPhone|iPad|iPod/.test(navigator.userAgent);
  const meta = document.querySelector('meta[name="apple-mobile-web-app-status-bar-style"]');
  if(standalone && ios && meta && meta.content === 'black-translucent'){
    const probe = document.createElement('div');
    probe.style.cssText = 'position:fixed;top:0;visibility:hidden;padding-top:env(safe-area-inset-top,0px);padding-bottom:env(safe-area-inset-bottom,0px)';
    document.body.appendChild(probe);
    const cs = getComputedStyle(probe);
    const t = parseFloat(cs.paddingTop) || 0, b = parseFloat(cs.paddingBottom) || 0;
    probe.remove();
    if(t === 0 && Math.max(screen.width, screen.height) >= 800){
      document.documentElement.style.setProperty('--safe-top', '50px');
      if(b === 0) document.documentElement.style.setProperty('--safe-bot', '34px');
    }
  }
}catch(_){}
})();

(function(){
'use strict';
const attachBtn = document.getElementById('attachBtn');
if(!attachBtn) return;
const csrf = () => (document.querySelector('meta[name="csrf"]') || {}).content || '';
const fa = (s)=> String(s).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);
const esc = (s)=> String(s).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
const I = {
  gallery:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.7"/><path d="M21 15l-5-5L5 21"/></svg>',
  file:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg>',
  loc:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 0 1 16 0z"/><circle cx="12" cy="10" r="3"/></svg>',
  poll:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 20V10M12 20V4M6 20v-6"/></svg>',
  more:'<svg viewBox="0 0 24 24" fill="currentColor"><circle cx="5" cy="12" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="19" cy="12" r="1.8"/></svg>',
  cam:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>',
  music:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg>',
  cloud:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17.5 19a4.5 4.5 0 1 0-1.4-8.8A6 6 0 1 0 6 18.2"/><path d="M6 19h11.5"/></svg>',
  card:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg>',
  lock:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>',
  clock:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>',
  timer:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="13" r="8"/><path d="M12 9v4l2 2M9 2h6"/></svg>',
  x:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>'
};
const TABS = [['gallery','گالری',I.gallery],['file','فایل',I.file],['loc','موقعیت',I.loc],['poll','نظرسنجی',I.poll],['more','بیشتر',I.more]];
const TITLES = { gallery:'گالری', file:'فایل', more:'بیشتر' };
const wrap = document.createElement('div');
wrap.className = 'at-backdrop'; wrap.id = 'atSheet'; wrap.hidden = true;
wrap.innerHTML = '<div class="at-sheet" role="dialog" aria-label="پیوست"><div class="at-grab"></div><div class="at-head"><button type="button" class="at-x" aria-label="بستن">' + I.x + '</button><div class="at-title"></div><span class="at-sp"></span></div><div class="at-body"></div><nav class="at-tabs"></nav></div>';
document.body.appendChild(wrap);
const sheet = wrap.querySelector('.at-sheet'), titleEl = wrap.querySelector('.at-title'), body = wrap.querySelector('.at-body'), tabsEl = wrap.querySelector('.at-tabs');
let tab = 'gallery', recentToken = 0;

function item(kind){ return document.querySelector('#attachMenu .attach-item[data-kind="' + kind + '"]'); }
function trigger(kind){ const b = item(kind); close(); if(b) setTimeout(()=> b.click(), 60); }
function close(){ wrap.hidden = true; }
function open(){ wrap.hidden = false; setTab('gallery'); }

function row(icon, text, kind, sub){
  return '<button type="button" class="at-row" data-k="' + kind + '"><span class="at-ric">' + icon + '</span><span class="at-rtx">' + esc(text) + (sub ? '<small>' + esc(sub) + '</small>' : '') + '</span></button>';
}
function bindRows(root){ root.querySelectorAll('.at-row[data-k]').forEach(b => b.addEventListener('click', ()=> trigger(b.dataset.k))); }

async function loadRecent(box){
  const cid = window.__activeChatId; if(!cid) return;
  const my = ++recentToken;
  const get = async (k)=>{ try{ const r = await (await fetch('index.php?action=get_shared_media&conversation_id=' + cid + '&kind=' + k)).json(); return r.ok ? r.items : []; }catch(_){ return []; } };
  const [a, b] = await Promise.all([get('files'), get('music')]);
  if(my !== recentToken) return;
  const items = a.concat(b).sort((x, y) => y.id - x.id).slice(0, 8);
  if(!items.length){ box.innerHTML = ''; return; }
  const fsize = (n)=>{ if(n == null) return ''; if(n < 1048576) return fa((n/1024).toFixed(0)) + ' KB'; return fa((n/1048576).toFixed(1)) + ' MB'; };
  box.innerHTML = '<div class="at-sec">فایل‌های اخیراً ارسال‌شده</div><div class="at-card">' + items.map(it =>
    '<button type="button" class="at-row" data-id="' + it.id + '"><span class="at-ric at-thumb">' + (/\.(mp3|m4a|wav|flac|ogg|aac|opus)$/i.test(it.file_name || '') ? I.music : I.file) + '</span><span class="at-rtx"><b dir="auto">' + esc(it.file_name || 'فایل') + '</b><small>' + fsize(it.file_size) + ' · ' + esc(it.date || '') + '</small></span></button>').join('') + '</div>';
  box.querySelectorAll('.at-row[data-id]').forEach(btn => btn.addEventListener('click', async ()=>{
    const cidNow = window.__activeChatId; if(!cidNow) return;
    const fd = new FormData(); fd.append('csrf', csrf()); fd.append('message_id', btn.dataset.id); fd.append('target_conversation_id', cidNow); fd.append('hide_sender', '1');
    btn.disabled = true;
    try{ const r = await (await fetch('index.php?action=forward_message', { method: 'POST', body: fd })).json(); close(); if(!r.ok && r.message){ const t = document.getElementById('toast'); if(t){ t.textContent = r.message; t.classList.add('show'); } } }catch(_){ btn.disabled = false; }
  }));
}

function render(){
  titleEl.textContent = TITLES[tab] || '';
  tabsEl.innerHTML = TABS.map(([k, l, ic]) => '<button type="button" data-t="' + k + '" class="' + (k === tab ? 'on' : '') + '">' + ic + '<span>' + l + '</span></button>').join('');
  if(tab === 'gallery'){
    body.innerHTML = '<div class="at-tiles"><button type="button" class="at-tile" data-k="image"><span>' + I.gallery + '</span><b>عکس و ویدیو</b><small>انتخاب چندتایی از گالری</small></button><button type="button" class="at-tile" data-k="camera"><span>' + I.cam + '</span><b>دوربین</b><small>گرفتن عکس یا ویدیو</small></button></div><p class="at-hint">مرورگر اجازهٔ نمایش عکس‌های گوشی را نمی‌دهد؛ با دکمهٔ بالا گالری خود گوشی باز می‌شود و می‌توانید چند عکس را با هم انتخاب کنید.</p>';
    bindRows(body.querySelector('.at-tiles').parentNode); body.querySelectorAll('.at-tile').forEach(b => b.addEventListener('click', ()=> trigger(b.dataset.k)));
  } else if(tab === 'file'){
    body.innerHTML = '<div class="at-card">' + row(I.gallery, 'انتخاب از گالری', 'image') + row(I.cloud, 'انتخاب از فایل‌ها', 'document') + row(I.music, 'موسیقی', 'audio') + '</div><div id="atRecent"></div>';
    bindRows(body); loadRecent(body.querySelector('#atRecent'));
  } else if(tab === 'more'){
    body.innerHTML = '<div class="at-card">' + row(I.card, 'کارت بانکی', 'card') + row(I.lock, 'چت محرمانه', 'secret') + row(I.clock, 'پیام زمان‌بندی‌شده', 'schedule') + row(I.timer, 'پیام خودتخریب‌شونده', 'selfdestruct') + '</div>';
    bindRows(body);
  }
}
function setTab(t){
  if(t === 'loc'){ trigger('location'); return; }
  if(t === 'poll'){ trigger('poll'); return; }
  tab = t; render(); body.scrollTop = 0;
}
tabsEl.addEventListener('click', (e)=>{ const b = e.target.closest('button[data-t]'); if(b) setTab(b.dataset.t); });
wrap.querySelector('.at-x').addEventListener('click', close);
wrap.addEventListener('click', (e)=>{ if(e.target === wrap) close(); });
document.addEventListener('keydown', (e)=>{ if(e.key === 'Escape' && !wrap.hidden) close(); });
document.addEventListener('click', (e)=>{
  if(e.target.closest && e.target.closest('#attachBtn')){ e.stopImmediatePropagation(); e.preventDefault(); wrap.hidden ? open() : close(); }
}, true);
})();

(function(){
'use strict';
const back = document.getElementById('backBtn'); if(!back) return;
const badge = document.createElement('span'); badge.className = 'back-count'; badge.hidden = true; back.appendChild(badge);
const unfa = (s)=> String(s).replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d));
function upd(){
  let n = 0;
  document.querySelectorAll('.chat-item:not(.active) .unread-badge:not(.muted)').forEach(b => { n += parseInt(unfa(b.textContent), 10) || 0; });
  if(n > 0){ badge.textContent = n > 99 ? '۹۹+' : String(n).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]); badge.hidden = false; } else badge.hidden = true;
}
setInterval(upd, 2500); setTimeout(upd, 800);
})();

(function(){
  const post = (action, data)=>{ const fd = new FormData(); fd.append('csrf', CSRF); Object.keys(data||{}).forEach(k=> fd.append(k, data[k])); return fetch('index.php?action=' + action, {method:'POST', body:fd}).then(r=>r.json()); };
  const tt = (m)=>{ try{ if(window.toast) return window.toast(m); }catch(_){} let t = document.getElementById('v59toast'); if(!t){ t = document.createElement('div'); t.id = 'v59toast'; document.body.appendChild(t); } t.textContent = m; t.className = 'show'; clearTimeout(t._t); t._t = setTimeout(()=> t.className = '', 2400); };
  const ic = (d)=> '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' + d + '</svg>';
  const I = {
    more: ic('<circle cx="5" cy="12" r="1.4" fill="currentColor"/><circle cx="12" cy="12" r="1.4" fill="currentColor"/><circle cx="19" cy="12" r="1.4" fill="currentColor"/>'),
    wall: ic('<path d="m19 11-8-8-8.6 8.6a2 2 0 0 0 0 2.8l5.2 5.2c.8.8 2 .8 2.8 0z"/><path d="m5 2 5 5"/><path d="M2 13h15"/><path d="M22 20a2 2 0 1 1-4 0c0-1.6 1.7-2.4 2-4 .3 1.6 2 2.4 2 4Z"/>'),
    lock: ic('<rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>'),
    share: ic('<path d="m15 14 5-5-5-5"/><path d="M4 20v-7a4 4 0 0 1 4-4h12"/>'),
    gift: ic('<rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13"/><path d="M19 12v7a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-7"/><path d="M7.5 8a2.5 2.5 0 0 1 0-5C11 3 12 8 12 8s1-5 4.5-5a2.5 2.5 0 0 1 0 5"/>'),
    timer: ic('<line x1="10" x2="14" y1="2" y2="2"/><line x1="12" x2="15" y1="14" y2="11"/><circle cx="12" cy="14" r="8"/>'),
    noshare: ic('<path d="M13 4h3a2 2 0 0 1 2 2v3"/><path d="M4 11v6a2 2 0 0 0 2 2h8"/><path d="m2 2 20 20"/>'),
    report: ic('<circle cx="12" cy="12" r="10"/><line x1="12" x2="12" y1="8" y2="12"/><line x1="12" x2="12.01" y1="16" y2="16"/>'),
    clear: ic('<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/>'),
    block: ic('<path d="M18 11V6a2 2 0 0 0-4 0M14 10V4a2 2 0 0 0-4 0v2M10 10.5V6a2 2 0 0 0-4 0v8"/><path d="M18 8a2 2 0 1 1 4 0v6a8 8 0 0 1-8 8h-2c-2.8 0-4.5-.9-5.9-2.4L3.4 16a2 2 0 0 1 3.2-2.4L8 15"/>'),
    invite: ic('<circle cx="10" cy="8" r="4"/><path d="M3 21v-1a6 6 0 0 1 6-6h2"/><path d="M19 14v6M16 17h6"/>')
  };

  const _f = window.fetch;
  window.fetch = function(input){
    const p = _f.apply(this, arguments);
    try{
      const u = typeof input === 'string' ? input : (input && input.url) || '';
      if(u.indexOf('action=get_public_profile') > -1) p.then(res=> res.clone().json()).then(j=>{ if(j && j.ok) window.__ppLast = j; }).catch(()=>{});
    }catch(_){}
    return p;
  };

  let pop = null;
  function closePop(){ if(pop){ pop.remove(); pop = null; } }
  function openChatThen(fn){
    const b = document.querySelector('#profilePreviewBody [data-act="pp-chat"]'); if(!b) return;
    b.click();
    let n = 0; const t = setInterval(()=>{ if(window.__activeChatId || ++n > 25){ clearInterval(t); if(window.__activeChatId) fn(window.__activeChatId); } }, 120);
  }
  function showMenu(anchor){
    closePop();
    const r = window.__ppLast || {};
    const items = [
      {i:I.wall, t:'تغییر والپیپر', f:()=>{ document.getElementById('profilePreviewModal').classList.remove('open'); const b = document.getElementById('bnProfile'); if(b) b.click(); setTimeout(()=>{ const a = document.querySelector('.settings-tab-btn[data-tab="appearance"]'); if(a) a.click(); }, 250); }},
      {i:I.lock, t:'شروع چت محرمانه', f:()=>{ openChatThen(()=>{ document.getElementById('profilePreviewModal').classList.remove('open'); const s = document.querySelector('#attachMenu .attach-item[data-kind="secret"]'); if(s) s.click(); else tt('چت محرمانه در این گفتگو در دسترس نیست'); }); }},
      {i:I.share, t:'اشتراک مخاطب', f:async()=>{ const txt = (r.full_name||'') + (r.username ? ' @' + r.username : ''); try{ if(navigator.share){ await navigator.share({title:r.full_name||'مخاطب', text:txt}); return; } await navigator.clipboard.writeText(txt); tt('مشخصات مخاطب کپی شد'); }catch(_){} }},
      {i:I.gift, t:'ارسال هدیه', soon:true},
      {sep:true},
      {i:I.timer, t:'فعال‌کردن حذف خودکار', soon:true},
      {i:I.noshare, t:'غیرفعال‌کردن اشتراک‌گذاری', soon:true},
      {i:I.report, t:'گزارش', f:()=>{ const b = document.querySelector('#profilePreviewBody [data-act="pp-report"]'); if(b) b.click(); }},
      {i:I.clear, t:'پاک‌کردن پیام‌ها', f:()=>{ if(!confirm('همهٔ پیام‌های این گفتگو فقط از دید شما پاک شود؟ (برای طرف مقابل باقی می‌ماند)')) return; openChatThen(async (cid)=>{ try{ const j = await post('clear_history', {conversation_id:cid}); if(!j.ok){ tt('پاک‌کردن انجام نشد'); return; } tt('پیام‌ها پاک شد'); setTimeout(()=> location.reload(), 500); }catch(_){ tt('خطا در ارتباط با سرور'); } }); }},
      {i:I.block, t: r.is_blocked ? 'خروج از مسدودی' : 'مسدود کردن کاربر', danger:true, f:async()=>{ try{ const j = await post('toggle_block', {user_id:r.id}); if(j.ok){ tt(j.blocked ? 'کاربر مسدود شد' : 'مسدودیت برداشته شد'); document.getElementById('profilePreviewModal').classList.remove('open'); } }catch(_){ tt('خطا در ارتباط با سرور'); } }}
    ];
    pop = document.createElement('div'); pop.className = 'pp-pop'; pop.setAttribute('role','menu');
    items.forEach(it=>{
      if(it.sep){ pop.insertAdjacentHTML('beforeend','<div class="pp-pop-sep"></div>'); return; }
      const b = document.createElement('button'); b.type = 'button'; b.className = 'pp-pop-item' + (it.danger ? ' danger' : '') + (it.soon ? ' soon' : '');
      b.innerHTML = '<span>' + it.t + '</span>' + it.i;
      b.onclick = (e)=>{ e.stopPropagation(); if(it.soon){ tt('«' + it.t + '» هنوز پشتیبانی نمی‌شود'); return; } closePop(); it.f(); };
      pop.appendChild(b);
    });
    document.body.appendChild(pop);
    const a = anchor.getBoundingClientRect(), pw = pop.offsetWidth, ph = pop.offsetHeight;
    pop.style.top = Math.max(8, Math.min(window.innerHeight - ph - 8, a.bottom + 8)) + 'px';
    pop.style.left = Math.max(8, Math.min(window.innerWidth - pw - 8, a.left + a.width/2 - pw/2)) + 'px';
    requestAnimationFrame(()=> pop.classList.add('on'));
  }
  document.addEventListener('click', (e)=>{ if(pop && !e.target.closest('.pp-pop') && !e.target.closest('.pp-more')) closePop(); });

  const body = document.getElementById('profilePreviewBody');
  if(body){
    const ensure = ()=>{
      const row = body.querySelector('.pp-actions');
      if(!row || row.querySelector('.pp-more')) return;
      const b = document.createElement('button'); b.type = 'button'; b.className = 'pp-more'; b.dataset.act = 'pp-more';
      b.innerHTML = I.more + '<span>بیشتر</span>';
      b.onclick = (e)=>{ e.stopPropagation(); pop ? closePop() : showMenu(b); };
      row.appendChild(b);
    };
    new MutationObserver(ensure).observe(body, {childList:true, subtree:true});
    const m = document.getElementById('profilePreviewModal');
    if(m) new MutationObserver(()=>{ if(!m.classList.contains('open')) closePop(); }).observe(m, {attributes:true, attributeFilter:['class']});
  }

  const list = document.getElementById('tvContactsList');
  if(list){
    let idx = null, busy = false;
    const sync = ()=>{
      if(busy) return; busy = true;
      try{
        if(!list.querySelector('[data-act="invite"]')){
          const b = document.createElement('button'); b.type = 'button'; b.className = 'tv-action'; b.dataset.act = 'invite';
          b.innerHTML = '<span class="tv-aico">' + I.invite + '</span>دعوت دوستان';
          b.onclick = async ()=>{ let code = ''; try{ const j = await (await fetch('index.php?action=get_referral')).json(); if(j && j.ok) code = j.code || ''; }catch(_){} const base = location.origin + location.pathname.replace(/[^\/]*$/, ''); const url = code ? base + 'auth.php?ref=' + code : base; const text = 'به یونیک چت بپیوند: ' + url; try{ if(navigator.share){ await navigator.share({title:'یونیک چت', text, url}); return; } await navigator.clipboard.writeText(text); tt('لینک دعوت کپی شد'); }catch(_){} };
          list.insertBefore(b, list.firstChild);
fetch('index.php?action=get_referral').then(r=>r.json()).then(j=>{ if(j && j.ok && (j.count > 0 || j.threshold)){ b.lastChild.textContent = j.ambassador ? 'دعوت دوستان (سفیر یونیک چت ✓)' : 'دعوت دوستان (' + (j.qualified||0).toLocaleString('fa-IR') + ' از ' + j.threshold.toLocaleString('fa-IR') + ' دعوت فعال)'; } }).catch(()=>{});
        }
        const letters = Array.from(list.querySelectorAll('.tv-letter'));
        if(!idx){ idx = document.createElement('div'); idx.className = 'tv-index'; list.parentNode.appendChild(idx);
          const go = (y)=>{ const els = Array.from(idx.children); let best = null; els.forEach(el=>{ const r = el.getBoundingClientRect(); if(y >= r.top && y <= r.bottom) best = el; }); if(best && best._t) best._t.scrollIntoView({block:'start'}); };
          idx.addEventListener('touchstart', (e)=> go(e.touches[0].clientY), {passive:true});
          idx.addEventListener('touchmove', (e)=> go(e.touches[0].clientY), {passive:true});
        }
        idx.innerHTML = '';
        idx.style.display = letters.length > 3 ? '' : 'none';
        letters.forEach(l=>{ const s = document.createElement('span'); s.textContent = l.textContent; s._t = l; s.onclick = ()=> l.scrollIntoView({block:'start'}); idx.appendChild(s); });
      } finally { setTimeout(()=>{ busy = false; }, 0); }
    };
    new MutationObserver(()=>{ clearTimeout(list._s); list._s = setTimeout(sync, 60); }).observe(list, {childList:true});
  }
})();

(function(){
  const page = document.querySelector('#settingsPanel .settings-tab-page[data-page="profile"]');
  if(!page || page.querySelector('.tg-root')) return;
  const ic = (d)=> '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + d + '</svg>';
  const toFa = (s)=> String(s).replace(/\d/g, d=> '۰۱۲۳۴۵۶۷۸۹'[d]);
  const phoneEl = page.querySelector('input[disabled]');
  const fmtPhone = ()=>{ const d = (phoneEl ? phoneEl.value : '').replace(/\D/g,''); if(d.length === 12 && d.startsWith('98')) return '+98 ' + d.slice(2,5) + ' ' + d.slice(5,8) + ' ' + d.slice(8); return d ? '+' + d : ''; };
  const goTab = (t)=>{ const b = document.querySelector('#settingsTabs .settings-tab-btn[data-tab="' + t + '"]'); if(b) b.click(); const pb = document.querySelector('#settingsPanel .panel-body'); if(pb) pb.scrollTop = 0; };
  const editSec = ()=>{ if(window.__goEditProfile) window.__goEditProfile(); };
  const row = (color, icon, label, fn, accent)=> { const b = document.createElement('button'); b.type = 'button'; b.className = 'tg-rrow' + (accent ? ' accent' : ''); b.innerHTML = (color ? '<span class="tg-ric" style="background:' + color + '">' + icon + '</span>' : '<span class="tg-ric plain">' + icon + '</span>') + '<span class="tg-rl">' + label + '</span>' + (accent ? '' : '<svg class="tg-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>'); b.onclick = fn; return b; };
  const card = (...rows)=>{ const c = document.createElement('div'); c.className = 'tg-rcard'; rows.forEach(r=> c.appendChild(r)); return c; };

  const root = document.createElement('div'); root.className = 'tg-root';
  root.innerHTML = '<div class="tg-hero"><div class="tg-hero-av"></div><div class="tg-hero-name"></div><div class="tg-hero-phone" dir="ltr"></div><button type="button" class="tg-hero-edit">ویرایش</button></div>';
  root.appendChild(card(
    row('', ic('<path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3z"/><circle cx="12" cy="13" r="3"/>'), 'تغییر عکس پروفایل', ()=>{ const i = document.getElementById('photoUploadInput'); if(i) i.click(); }, true),
    row('', ic('<circle cx="12" cy="12" r="4"/><path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/>'), 'تنظیم نام‌کاربری', ()=>{ editSec(); setTimeout(()=>{ const u = document.getElementById('profileUsername'); if(u) u.focus(); }, 400); }, true)
  ));
  root.appendChild(card(
    row('#ff3b30', ic('<circle cx="12" cy="8" r="4"/><path d="M4 20c0-4.4 3.6-8 8-8s8 3.6 8 8"/>'), 'پروفایل من', editSec),
    row('#34c759', ic('<path d="M12 2l8 4v6c0 5-3.4 8.7-8 10-4.6-1.3-8-5-8-10V6l8-4z"/>'), 'حریم خصوصی و امنیت', ()=> goTab('privacy')),
    row('#ff9500', ic('<path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/>'), 'اعلان‌ها', ()=> goTab('notif')),
    row('#007aff', ic('<circle cx="12" cy="12" r="10"/><path d="M12 2a7 7 0 0 0 0 14 3.5 3.5 0 0 1 0 7"/>'), 'ظاهر و تم', ()=> goTab('appearance')),
    row('#5856d6', ic('<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>'), 'داده و حافظه', ()=> goTab('data'))
  ));
  const h = root.querySelector('.tg-hero');
  h.querySelector('.tg-hero-edit').onclick = editSec;
  page.insertBefore(root, page.firstChild);

  const sync = ()=>{
    const av = document.getElementById('profileAvatar'), nm = document.getElementById('profileHeroName');
    const host = h.querySelector('.tg-hero-av');
    if(av && host.dataset.src !== av.outerHTML){ host.dataset.src = av.outerHTML; const c = av.cloneNode(true); c.removeAttribute('id'); host.innerHTML = ''; host.appendChild(c); }
    const n = h.querySelector('.tg-hero-name'), ph = h.querySelector('.tg-hero-phone');
    const nt = nm ? nm.textContent : '', pt = fmtPhone();
    if(n.textContent !== nt) n.textContent = nt;
    if(ph.textContent !== pt) ph.textContent = pt;
  };
  sync();
  ['profileAvatar','profileHeroName'].forEach(id=>{ const el = document.getElementById(id); if(el) new MutationObserver(sync).observe(el, {childList:true, subtree:true, characterData:true, attributes:true}); });
  const tabs = document.getElementById('settingsTabs'), pnl = document.getElementById('settingsPanel');
  const mark = ()=>{ const on = document.querySelector('#settingsTabs .settings-tab-btn.active'); pnl.classList.toggle('tg-rootmode', !!on && on.dataset.tab === 'profile'); };
  if(tabs){ mark(); new MutationObserver(mark).observe(tabs, {attributes:true, subtree:true, attributeFilter:['class']}); }
})();

(function(){
  const pnl = document.getElementById('settingsPanel'); if(!pnl) return;
  const root = pnl.querySelector('.tg-root'); if(!root || root.dataset.v61) return; root.dataset.v61 = '1';
  const ic = (d)=> '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + d + '</svg>';
  const tt = (m)=>{ let t = document.getElementById('v59toast'); if(!t){ t = document.createElement('div'); t.id = 'v59toast'; document.body.appendChild(t); } t.textContent = m; t.className = 'show'; clearTimeout(t._t); t._t = setTimeout(()=> t.className = '', 2600); };
  const chev = '<svg class="tg-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>';
  const row = (color, icon, label, fn, val)=>{ const b = document.createElement('button'); b.type = 'button'; b.className = 'tg-rrow'; b.dataset.label = label; b.innerHTML = '<span class="tg-ric" style="background:' + color + '">' + icon + '</span><span class="tg-rl">' + label + '</span>' + (val ? '<span class="tg-rv">' + val + '</span>' : '') + chev; b.onclick = fn; return b; };
  const card = (...r)=>{ const c = document.createElement('div'); c.className = 'tg-rcard'; r.forEach(x=> c.appendChild(x)); return c; };
  const click = (sel)=>{ const e = document.querySelector(sel); if(e) e.click(); return !!e; };
  const closeSettings = ()=> click('#closeSettings');
  const hero = root.querySelector('.tg-hero');
  const cards = root.querySelectorAll('.tg-rcard');

  const qr = document.createElement('button'); qr.type = 'button'; qr.className = 'tg-hero-btn tg-hero-qr'; qr.setAttribute('aria-label','QR');
  qr.innerHTML = ic('<rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3M21 21v.01M12 7v3a2 2 0 0 1-2 2H7M3 12h.01M12 3h.01M12 16v.01M16 12h1M21 12v.01M12 21v-1"/>');
  qr.onclick = ()=> click('#showProfileQrBtn');
  const sb = document.createElement('button'); sb.type = 'button'; sb.className = 'tg-hero-btn tg-hero-search'; sb.setAttribute('aria-label','جستجو');
  sb.innerHTML = ic('<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>');
  hero.append(qr, sb);
  const sf = document.createElement('div'); sf.className = 'tg-sfield'; sf.hidden = true; sf.innerHTML = '<input type="search" placeholder="جستجو در تنظیمات" aria-label="جستجو در تنظیمات"><div class="tg-sempty" hidden>موردی پیدا نشد</div>';
  hero.after(sf);
  const inp = sf.querySelector('input');
  sb.onclick = ()=>{ sf.hidden = !sf.hidden; if(!sf.hidden) inp.focus(); else { inp.value = ''; inp.dispatchEvent(new Event('input')); } };
  inp.addEventListener('input', ()=>{
    const q = inp.value.trim().toLowerCase(); let shown = 0;
    root.querySelectorAll('.tg-rrow').forEach(r=>{ const ok = !q || (r.textContent || '').toLowerCase().includes(q); r.hidden = !ok; if(ok) shown++; });
    root.querySelectorAll('.tg-rcard').forEach(c=>{ c.hidden = !Array.from(c.children).some(r=> !r.hidden); });
    sf.querySelector('.tg-sempty').hidden = !q || shown > 0;
  });

  const me = document.createElement('div'); me.className = 'tg-rrow tg-acc';
  me.innerHTML = '<span class="tg-acc-av"></span><span class="tg-rl"></span>';
  const addAcc = document.createElement('button'); addAcc.type = 'button'; addAcc.className = 'tg-rrow accent'; addAcc.dataset.label = 'افزودن حساب';
  addAcc.innerHTML = '<span class="tg-ric plain">' + ic('<path d="M5 12h14M12 5v14"/>') + '</span><span class="tg-rl">افزودن حساب</span>';
  addAcc.onclick = ()=>{ if(confirm('یونیک چت فعلاً یک حساب هم‌زمان دارد. برای ورود با حساب دیگر از حساب فعلی خارج می‌شوید. ادامه؟')) click('#logoutBtn2'); };
  const accCard = card(me, addAcc);
  cards[0].after(accCard);
  const syncAcc = ()=>{ const av = document.getElementById('profileAvatar'), nm = document.getElementById('profileHeroName');
    const host = me.querySelector('.tg-acc-av'), name = me.querySelector('.tg-rl');
    if(av && host.dataset.s !== av.outerHTML){ host.dataset.s = av.outerHTML; const c = av.cloneNode(true); c.removeAttribute('id'); host.innerHTML = ''; host.appendChild(c); }
    const t = nm ? nm.textContent : ''; if(name.textContent !== t) name.textContent = t; };
  syncAcc(); ['profileAvatar','profileHeroName'].forEach(id=>{ const el = document.getElementById(id); if(el) new MutationObserver(syncAcc).observe(el, {childList:true, subtree:true, characterData:true, attributes:true}); });

  const main = cards[1];
  const proxy = row('#34c759', ic('<path d="M12 2l8 4v6c0 5-3.4 8.7-8 10-4.6-1.3-8-5-8-10V6l8-4z"/><path d="m9 12 2 2 4-4"/>'), 'پروکسی', ()=> tt('پروکسی در نسخهٔ وب پشتیبانی نمی‌شود'), 'غیرفعال');
  const saved = row('#007aff', ic('<path d="M6 3h12v18l-6-4-6 4z"/>'), 'پیام‌های ذخیره‌شده', ()=>{ closeSettings(); setTimeout(()=> click('#hamburgerMenu [data-act="saved"]'), 120); });
  const star = row('#ff9500', ic('<path d="m12 2 3.1 6.3 6.9 1-5 4.9 1.2 6.8-6.2-3.3-6.2 3.3L8 14.2 3 9.3l6.9-1z"/>'), 'پیام‌های ستاره‌دار', ()=>{ closeSettings(); setTimeout(()=> click('#hamburgerMenu [data-act="starred"]'), 120); });
  const dev = row('#ff9500', ic('<rect width="14" height="20" x="5" y="2" rx="2"/><path d="M12 18h.01"/>'), 'دستگاه‌ها', ()=>{ const b = document.querySelector('#settingsTabs .settings-tab-btn[data-tab="privacy"]'); if(b) b.click(); setTimeout(()=> click('#openSessionsBtn'), 150); });
  const rows = Array.from(main.children);
  const privacy = rows.find(r=> r.dataset.label === undefined && r.textContent.includes('حریم')) || rows[1];
  main.insertBefore(proxy, rows[1]);
  main.insertBefore(saved, rows[1]); main.insertBefore(star, rows[1]);
  privacy.after(dev);

  const TITLES = {profile:'تنظیمات', edit:'ویرایش پروفایل', privacy:'حریم خصوصی و امنیت', notif:'اعلان‌ها', appearance:'ظاهر و تم', data:'داده و حافظه'};
  const h3 = pnl.querySelector('.panel-header h3');
  const active = ()=>{ const a = document.querySelector('#settingsTabs .settings-tab-btn.active'); return a ? a.dataset.tab : 'profile'; };
  const upd = ()=>{ if(h3) h3.textContent = TITLES[active()] || 'تنظیمات'; pnl.classList.toggle('tg-subpage', active() !== 'profile'); };
  upd(); new MutationObserver(upd).observe(document.getElementById('settingsTabs'), {attributes:true, subtree:true, attributeFilter:['class']});
  const back = document.getElementById('closeSettings');
  if(back) back.addEventListener('click', (e)=>{ if(active() !== 'profile'){ e.stopImmediatePropagation(); e.preventDefault(); const p = document.querySelector('#settingsTabs .settings-tab-btn[data-tab="profile"]'); if(p) p.click(); } }, true);
})();

(function(){
  const pnl = document.getElementById('settingsPanel'); if(!pnl) return;
  const fix = ()=>{
    pnl.querySelectorAll('.settings-tab-page').forEach(pg=>{
      Array.from(pg.querySelectorAll(':scope > .section-label')).forEach(lb=>{
        let n = lb.nextElementSibling, has = false;
        if(!n){ lb.hidden = true; return; }
        const items = n.classList.contains('tg-card') ? Array.from(n.children) : [n];
        has = items.some(e=> getComputedStyle(e).display !== 'none');
        lb.hidden = !has;
      });
    });
  };
  fix();
  const mo = new MutationObserver(()=>{ clearTimeout(fix._t); fix._t = setTimeout(fix, 80); });
  mo.observe(pnl, {attributes:true, subtree:true, attributeFilter:['style','class']});
})();

(function(){
  const pnl = document.getElementById('settingsPanel'), tabs = document.getElementById('settingsTabs'); if(!pnl || !tabs) return;
  const root = pnl.querySelector('.settings-tab-page[data-page="profile"]'); if(!root || pnl.querySelector('.settings-tab-page[data-page="edit"]')) return;
  const form = root.querySelector('.profile-edit-row'), gal = document.getElementById('photoGallery'), up = document.getElementById('photoUploadInput'), lo = document.getElementById('logoutBtn2');
  if(!form || !gal) return;
  const toFa = (s)=> String(s).replace(/\d/g, d=> '۰۱۲۳۴۵۶۷۸۹'[d]);
  const page = document.createElement('div'); page.className = 'settings-tab-page'; page.dataset.page = 'edit'; page.dataset.cards = '1'; page.style.display = 'none';
  page.innerHTML = '<div class="ep-hero"><button type="button" class="ep-av" aria-label="تنظیم عکس جدید"></button><button type="button" class="ep-link">تنظیم عکس جدید</button></div>';
  root.after(page);
  const label = gal.previousElementSibling && gal.previousElementSibling.classList.contains('section-label') ? gal.previousElementSibling : null;
  if(label) page.appendChild(label);
  page.appendChild(gal); if(up) page.appendChild(up); page.appendChild(form);
  const hint = document.createElement('div'); hint.className = 'ep-hint'; hint.textContent = 'نام، نام‌کاربری و «درباره من» برای مخاطبان شما نمایش داده می‌شود. شمارهٔ موبایل از اینجا قابل تغییر نیست.'; page.appendChild(hint);
  if(lo){ const oc = document.createElement('div'); oc.className = 'ep-out'; oc.appendChild(lo); page.appendChild(oc); }

  const btn = document.createElement('button'); btn.type = 'button'; btn.className = 'settings-tab-btn'; btn.dataset.tab = 'edit'; btn.style.display = 'none'; tabs.appendChild(btn);
  const bio = document.getElementById('profileBio');
  let cnt = null;
  if(bio){ const fld = bio.closest('.field'); if(fld){ cnt = document.createElement('span'); cnt.className = 'ep-count'; fld.appendChild(cnt); } }
  const upc = ()=>{ if(!bio || !cnt) return; const s = toFa((bio.maxLength > 0 ? bio.maxLength : 150) - bio.value.length); if(cnt.textContent !== s) cnt.textContent = s; };
  if(bio) bio.addEventListener('input', upc);
  btn.addEventListener('click', ()=>{
    tabs.querySelectorAll('.settings-tab-btn').forEach(b=> b.classList.toggle('active', b === btn));
    pnl.querySelectorAll('.settings-tab-page').forEach(p=> p.style.display = (p.dataset.page === 'edit') ? '' : 'none');
    const pb = pnl.querySelector('.panel-body'); if(pb) pb.scrollTop = 0;
    upc(); setTimeout(upc, 120); syncAv();
  });
  window.__goEditProfile = ()=> btn.click();

  const host = page.querySelector('.ep-av');
  const syncAv = ()=>{ const av = document.getElementById('profileAvatar'); if(av && host.dataset.s !== av.outerHTML){ host.dataset.s = av.outerHTML; const c = av.cloneNode(true); c.removeAttribute('id'); host.innerHTML = ''; host.appendChild(c); } };
  syncAv(); const avBox = root.querySelector('.profile-block'); if(avBox) new MutationObserver(syncAv).observe(avBox, {childList:true, subtree:true, characterData:true, attributes:true});
  const pick = ()=>{ if(up) up.click(); };
  host.addEventListener('click', pick); page.querySelector('.ep-link').addEventListener('click', pick);

  const hd = pnl.querySelector('.panel-header');
  if(hd){
    const done = document.createElement('button'); done.type = 'button'; done.className = 'ep-done'; done.textContent = 'انجام'; hd.appendChild(done);
    done.addEventListener('click', ()=>{
      const s = document.getElementById('saveProfileBtn'); if(s) s.click();
      setTimeout(()=>{
        const nm = document.getElementById('profileName'), hn = document.getElementById('profileHeroName'), hb = document.getElementById('profileHeroBio');
        const okName = nm && hn && hn.textContent.trim() === nm.value.trim();
        const okBio = !bio || !hb || hb.textContent.trim() === bio.value.trim();
        if(okName && okBio){ const p = tabs.querySelector('.settings-tab-btn[data-tab="profile"]'); if(p) p.click(); }
      }, 700);
    });
  }
  const mode = ()=> pnl.classList.toggle('tg-edit', btn.classList.contains('active'));
  new MutationObserver(mode).observe(tabs, {attributes:true, subtree:true, attributeFilter:['class']}); mode();
})();

(function(){
  var MAP={'more-btn':'گزینه‌ها','back-btn':'بازگشت','close-btn':'بستن','send-btn':'ارسال','attach-btn':'پیوست','emoji-btn':'ایموجی','search-btn':'جستجو','mic-btn':'ضبط صدا'};
  function label(b){
    if(b.hasAttribute('aria-label')||b.hasAttribute('aria-labelledby')) return;
    if((b.textContent||'').trim()) return;
    var t=b.getAttribute('title');
    if(!t){ for(var k in MAP){ if(b.classList.contains(k)){ t=MAP[k]; break; } } }
    if(t) b.setAttribute('aria-label',t);
  }
  function scan(){ document.querySelectorAll('button,[role="button"]').forEach(label); }
  var timer=null;
  function start(){ scan(); new MutationObserver(function(){ if(timer) return; timer=setTimeout(function(){ timer=null; scan(); },400); }).observe(document.body,{childList:true,subtree:true}); }
  if(document.body) start(); else document.addEventListener('DOMContentLoaded',start);
})();

(function(){
  var cache={};
  function lin(v){ v/=255; return v<=.03928 ? v/12.92 : Math.pow((v+.055)/1.055,2.4); }
  function lum(r,g,b){ return .2126*lin(r)+.7152*lin(g)+.0722*lin(b); }
  function build(rgb){
    if(cache[rgb]) return cache[rgb];
    var m=/rgba?\((\d+),\s*(\d+),\s*(\d+)/.exec(rgb); if(!m) return null;
    var r=+m[1], g=+m[2], b=+m[3], k=1;
    while(k>.3 && 1.05/(lum(r*k,g*k,b*k)+.05) < 3.1) k-=.02;
    var top=[r,g,b].map(function(v){ return Math.round(v*k); });
    var lift=top.slice(), t=0;
    for(var s=1;s<=6;s++){ var c=top.map(function(v){ return Math.round(v+(255-v)*s*.045); }); if(1.05/(lum(c[0],c[1],c[2])+.05) >= 3.1) lift=c; else break; }
    var bot=top.map(function(v){ return Math.round(v*.84); });
    return cache[rgb]='linear-gradient(180deg,rgb('+lift.join(',')+') 0%,rgb('+bot.join(',')+') 100%)';
  }
  function scan(root){
    (root||document).querySelectorAll('.avatar:not(.saved-icon):not([data-g])').forEach(function(el){
      var c=el.style.backgroundColor; if(!c) return;
      var g=build(c); if(!g) return;
      el.style.background=g; el.setAttribute('data-g','1');
    });
  }
  var timer=null;
  function start(){
    scan();
    new MutationObserver(function(){ if(timer) return; timer=setTimeout(function(){ timer=null; scan(); },30); }).observe(document.body,{childList:true,subtree:true});
  }
  if(document.body) start(); else document.addEventListener('DOMContentLoaded',start);
})();

(function(){
  var ATOM=/(?:\p{Regional_Indicator}{2}|(?:\p{Emoji_Presentation}|\p{Extended_Pictographic}\uFE0F)(?:\uFE0F|\p{Emoji_Modifier}|\u200D(?:\p{Emoji_Presentation}|\p{Extended_Pictographic})\uFE0F?)*)/gu;
  function count(t){
    t=(t||'').replace(/\s+/g,''); if(!t) return 0;
    var m=t.match(ATOM); if(!m||m.join('')!==t) return 0;
    return m.length<=3 ? m.length : 0;
  }
  function scan(){
    document.querySelectorAll('.msg-row').forEach(function(row){
      var bubble=row.querySelector(':scope > .bubble'), n=0;
      if(bubble){
        var kids=[].slice.call(bubble.children), txt=kids.filter(function(c){return c.classList.contains('b-text');});
        var clean=kids.every(function(c){return c.classList.contains('b-text')||c.classList.contains('meta')||c.classList.contains('sender-name');});
        if(clean && txt.length===1) n=count(txt[0].textContent);
      }
      if(n){ if(row.getAttribute('data-ec')!==String(n)){ row.setAttribute('data-ec',String(n)); row.classList.add('emoji-only'); } }
      else if(row.classList.contains('emoji-only')){ row.classList.remove('emoji-only'); row.removeAttribute('data-ec'); }
    });
  }
  var timer=null;
  function start(){
    scan();
    new MutationObserver(function(){ if(timer) return; timer=setTimeout(function(){ timer=null; scan(); },40); })
      .observe(document.body,{childList:true,subtree:true,characterData:true});
  }
  if(document.body) start(); else document.addEventListener('DOMContentLoaded',start);
})();

(function(){
  if(!window.fetch || window.__pmAuthWrap) return; window.__pmAuthWrap = true;
  const orig = window.fetch.bind(window); let shown = false;
  function showExpired(){
    if(shown || document.getElementById('pmExpired')) return; shown = true;
    const bar = document.createElement('div'); bar.id = 'pmExpired'; bar.className = 'pm-expired'; bar.setAttribute('role','alert');
    bar.innerHTML = '<span>نشست شما منقضی شده است؛ برای ادامه دوباره وارد شوید.</span><button type="button">ورود دوباره</button>';
    bar.querySelector('button').onclick = ()=>{ location.href = 'auth.php'; };
    (document.body || document.documentElement).appendChild(bar);
  }
  window.fetch = function(input, init){
    return orig(input, init).then(res=>{
      try{
        const url = typeof input === 'string' ? input : ((input && input.url) || '');
        if(res.status === 401 && /index\.php\?action=/.test(url)) showExpired();
      }catch(_){}
      return res;
    });
  };
})();
