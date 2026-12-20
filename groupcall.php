<?php
require_once __DIR__ . '/config.php';

$pdo = db();
$me = current_user();
$api = (string) ($_GET['api'] ?? '');

function gc_conv(PDO $pdo, int $convId, int $uid): ?array {
    $st = $pdo->prepare("SELECT c.id, c.title, c.type, c.perm_members_send, cm.role, cm.restrict_until FROM conversations c
        JOIN conversation_members cm ON cm.conversation_id = c.id AND cm.user_id = ? WHERE c.id = ? AND c.type = 'group'");
    $st->execute([$uid, $convId]);
    return $st->fetch() ?: null;
}

if ($api !== '') {
    if (!$me) json_response(['ok' => false, 'error' => 'login_required'], 401);
    $uid = (int) $me['id'];
    $convId = (int) ($_GET['c'] ?? $_POST['c'] ?? 0);
    if (!groupcall_enabled()) json_response(['ok' => false, 'message' => 'تماس گروهی هنوز توسط مدیر فعال نشده است.'], 503);
    $conv = gc_conv($pdo, $convId, $uid);
    if (!$conv) json_response(['ok' => false, 'message' => 'این گروه پیدا نشد یا عضو آن نیستید.'], 403);
    $room = 'g' . $convId;

    if ($api === 'token') {
        json_response(['ok' => true, 'url' => setting('livekit_url'), 'token' => groupcall_token($uid, (string) $me['full_name'], $room),
            'title' => $conv['title'], 'active' => groupcall_participant_count($room)]);
    }

    if ($api === 'announce') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_response(['ok' => false, 'error' => 'post_required'], 405);
        check_csrf();
        $staff = in_array($conv['role'], ['admin', 'moderator'], true);
        if (!empty($conv['restrict_until']) && strtotime($conv['restrict_until']) > time()) json_response(['ok' => true, 'announced' => false, 'reason' => 'restricted']);
        if (!(int) $conv['perm_members_send'] && !$staff) json_response(['ok' => true, 'announced' => false, 'reason' => 'members_cannot_send']);
        if (!throttle_run('gc_announce_' . $convId, 60)) json_response(['ok' => true, 'announced' => false, 'reason' => 'recently_announced']);
        $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) json_response(['ok' => false, 'message' => 'آدرس سایت نامعتبر است.'], 400);
        $dir = rtrim(str_replace('\\', '/', dirname((string) $_SERVER['SCRIPT_NAME'])), '/');
        $text = "📞 تماس گروهی شروع شد\nبرای پیوستن بزنید: $scheme://$host$dir/groupcall.php?c=$convId";
        $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, type, body) VALUES (?, ?, 'text', ?)")->execute([$convId, $uid, $text]);
        rt_notify_conversation($convId, $uid);
        notify_new_message_push($convId, $uid, (string) $me['full_name'], 'text', $text);
        json_response(['ok' => true, 'announced' => true]);
    }
    json_response(['ok' => false, 'error' => 'unknown_api'], 404);
}

if (!$me) { header('Location: auth.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$csrf = csrf_token();
$convId = (int) ($_GET['c'] ?? 0);
$conv = $convId ? gc_conv($pdo, $convId, (int) $me['id']) : null;
$enabled = groupcall_enabled();
$t = app_theme_vars($me);
$err = !$enabled ? 'تماس گروهی هنوز توسط مدیر سایت فعال نشده است.' : (!$conv ? 'این گروه پیدا نشد یا شما عضو آن نیستید.' : '');
$myName = (string) $me['full_name'];
?><!DOCTYPE html>
<html lang="fa" dir="rtl" data-mode="<?= $t['mode'] ?>" style="--acc-l:<?= $t['accL'] ?>;--acc-d:<?= $t['accD'] ?>;--on-l:<?= $t['onL'] ?>;--on-d:<?= $t['onD'] ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#000000">
<meta name="csrf" content="<?= htmlspecialchars($csrf, ENT_QUOTES) ?>">
<title>تماس گروهی<?= $conv ? ' · ' . htmlspecialchars($conv['title'], ENT_QUOTES) : '' ?></title>
<style>
@font-face{font-family:"VazirLocal";src:url("assets/Vazirmatn-Variable.woff2") format("woff2");font-weight:100 900;font-display:swap}
:root{--bg:#f2f2f7;--card:#fff;--ink:#000;--mut:#8a8a8e;--line:rgba(60,60,67,.14);--sky:var(--acc-l);--on:var(--on-l);--red:#e53e3e;color-scheme:light}
:root[data-mode=dark]{--bg:#000;--card:#1c1c1e;--ink:#fff;--mut:#8e8e93;--line:rgba(255,255,255,.12);--sky:var(--acc-d);--on:var(--on-d);--red:#f26161;color-scheme:dark}
@media (prefers-color-scheme:dark){:root[data-mode=auto]{--bg:#000;--card:#1c1c1e;--ink:#fff;--mut:#8e8e93;--line:rgba(255,255,255,.12);--sky:var(--acc-d);--on:var(--on-d);--red:#f26161;color-scheme:dark}}
*{box-sizing:border-box;margin:0}
html,body{height:100%}
body{font-family:"VazirLocal",Vazirmatn,Tahoma,sans-serif;background:var(--bg);background:radial-gradient(120% 55% at 50% 0,color-mix(in srgb,var(--sky) 22%,var(--bg)),var(--bg) 72%);color:var(--ink);line-height:1.7;font-size:16px;display:flex;flex-direction:column;padding:env(safe-area-inset-top) 0 env(safe-area-inset-bottom)}
body[data-state=live]{background:#0d1322}
.center{margin:auto;max-width:440px;width:100%;padding:18px}
.card{background:var(--card);border:1px solid var(--line);border-radius:30px;padding:28px 22px 22px;text-align:center;box-shadow:0 34px 60px -34px rgba(0,0,0,.4)}
h1{font-size:24px;font-weight:900;line-height:1.4}.mut{color:var(--mut);font-size:14px}
.btn{display:inline-flex;align-items:center;justify-content:center;min-height:54px;padding:0 24px;border-radius:18px;border:0;background:var(--sky);color:var(--on);font:inherit;font-weight:800;cursor:pointer;text-decoration:none}
.btn.ghost{background:transparent;border:1.5px solid var(--line);color:var(--ink)}
.tgs{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:20px 0 12px}
.tg{position:relative;display:flex;flex-direction:column;align-items:center;gap:8px;padding:16px 8px 12px;border-radius:22px;border:1.5px solid var(--line);cursor:pointer;font-size:14px;font-weight:700}
.tg input{position:absolute;inset:0;opacity:0;cursor:pointer}
.tg .ico{width:50px;height:50px;border-radius:50%;display:grid;place-items:center;background:var(--bg);color:var(--mut);transition:background .15s,color .15s}
.tg .ico svg{width:24px;height:24px}
.tg input:checked+.ico{background:var(--sky);color:var(--on)}
.tg input:focus-visible+.ico{outline:3px solid var(--sky);outline-offset:3px}
.ann{display:flex;align-items:center;gap:10px;justify-content:center;font-size:14px;color:var(--mut);margin:6px 0 18px;cursor:pointer}
.ann input{width:18px;height:18px;accent-color:var(--sky)}
.okic{width:64px;height:64px;border-radius:50%;margin:0 auto 14px;display:grid;place-items:center;background:var(--sky);color:var(--on)}
.okic svg{width:30px;height:30px}
.hidden{display:none!important}
#room{flex:1;display:flex;flex-direction:column;min-height:0;color:#fff}
.top{display:flex;justify-content:space-between;align-items:center;padding:12px 16px 4px;gap:10px}
.top b{font-size:17px;font-weight:800}
.live{display:inline-block;width:8px;height:8px;border-radius:50%;background:#3ddc84;margin-inline-end:8px}
.chip{background:rgba(255,255,255,.10);border-radius:12px;padding:3px 12px;font-size:13px;font-variant-numeric:tabular-nums}
#banner{margin:6px 16px;background:#b7791f;color:#fff;border-radius:12px;text-align:center;padding:4px;font-size:13px}
#audioBtn{margin:6px auto;display:block}
#grid{flex:1;min-height:0;overflow:auto;padding:16px;display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(min(100%,170px),1fr));align-content:center}
#grid[data-n="1"]{grid-template-columns:minmax(0,420px);justify-content:center}
#grid[data-n="2"]{display:block;position:relative;padding:0 10px}
.tile{--h:210;position:relative;background:#171f35;border-radius:26px;overflow:hidden;aspect-ratio:4/3;display:grid;place-items:center;transition:box-shadow .25s}
#grid[data-n="2"] .tile{position:absolute;inset-block:4px 10px;inset-inline:10px;aspect-ratio:auto;border-radius:30px}
#grid[data-n="2"] .tile.mirror .label span:not(.mx){display:none}
#grid[data-n="2"] .tile.mirror{inset-block:auto 16px;inset-inline:auto 24px;width:min(30%,112px);aspect-ratio:3/4;z-index:2;border-radius:20px;box-shadow:0 10px 30px -8px rgba(0,0,0,.7)}
.tile.speaking{box-shadow:0 0 0 3px hsl(var(--h) 85% 65%),0 0 34px 6px hsl(var(--h) 85% 58%/.5);animation:breathe 1.5s ease-in-out infinite}
@keyframes breathe{50%{box-shadow:0 0 0 3px hsl(var(--h) 85% 72%),0 0 54px 14px hsl(var(--h) 85% 58%/.7)}}
@media (prefers-reduced-motion:reduce){.tile.speaking{animation:none}}
.tile video{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;background:#000}
.tile.screen video{object-fit:contain}
.tile.mirror video{transform:scaleX(-1)}
.av{width:34%;max-width:96px;min-width:52px;aspect-ratio:1;border-radius:50%;display:grid;place-items:center;font-size:30px;font-weight:800;color:#fff;background:radial-gradient(circle at 30% 22%,hsl(var(--h) 70% 64%),hsl(var(--h) 55% 36%));box-shadow:0 10px 26px -10px hsl(var(--h) 70% 30%)}
.label{position:absolute;inset:auto 10px 10px;display:flex;align-items:center;gap:6px;font-size:13px}
.label span{background:rgba(10,14,26,.55);-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px);border-radius:10px;padding:1px 10px;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.label .mx{display:grid;place-items:center;width:24px;height:24px;padding:0;border-radius:50%;background:var(--red)}
.mx svg{width:13px;height:13px}
.ctrls{display:flex;justify-content:center;align-items:center;gap:10px;width:fit-content;max-width:calc(100% - 24px);margin:6px auto calc(14px + env(safe-area-inset-bottom));padding:9px 12px;border-radius:999px;background:rgba(28,35,56,.72);border:1px solid rgba(255,255,255,.08);-webkit-backdrop-filter:blur(18px);backdrop-filter:blur(18px)}
.cb{width:54px;height:54px;border-radius:50%;border:0;background:rgba(255,255,255,.12);color:#fff;cursor:pointer;display:grid;place-items:center;transition:background .15s,color .15s}
.cb svg{width:24px;height:24px}
.cb.off{background:#fff;color:#111}
.cb.leave{background:var(--red);color:#fff;width:76px;border-radius:28px}
.cb:focus-visible,.btn:focus-visible{outline:3px solid var(--sky);outline-offset:3px}
</style>
</head>
<body data-state="<?= $err ? 'error' : 'lobby' ?>">

<?php if ($err): ?>
<div class="center"><div class="card"><h1>تماس گروهی</h1><p class="mut" style="margin:10px 0 18px"><?= htmlspecialchars($err, ENT_QUOTES) ?></p><a class="btn" href="index.php">بازگشت به یونیک چت</a></div></div>
<?php else: ?>

<div class="center" id="lobby"><div class="card">
  <h1 id="gname"><?= htmlspecialchars($conv['title'], ENT_QUOTES) ?></h1>
  <p class="mut" id="active" style="margin-top:4px">در حال بررسی…</p>
  <div class="tgs">
    <label class="tg"><input type="checkbox" id="optMic" checked><span class="ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v4"/></svg></span>میکروفون</label>
    <label class="tg"><input type="checkbox" id="optCam"><span class="ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 7l-7 5 7 5V7z"/><rect x="1" y="5" width="15" height="14" rx="2"/></svg></span>دوربین</label>
  </div>
  <label class="ann"><input type="checkbox" id="optAnn" checked> به اعضای گروه اطلاع بده</label>
  <p class="mut hidden" id="lobbyErr" style="color:var(--red);margin-bottom:10px"></p>
  <div style="display:flex;gap:10px;justify-content:center"><button class="btn" id="joinBtn" style="flex:1">پیوستن به تماس</button><a class="btn ghost" href="index.php">انصراف</a></div>
</div></div>

<div id="room" class="hidden">
  <div class="top"><div><i class="live"></i><b id="rtitle"></b> <span class="chip" id="count">۱ نفر</span></div><span class="chip" id="timer">۰۰:۰۰:۰۰</span></div>
  <div id="banner" class="hidden">اتصال قطع شد؛ در حال اتصال دوباره…</div>
  <button class="btn hidden" id="audioBtn">برای شنیدن صدا بزنید</button>
  <div id="grid" role="list"></div>
  <div class="ctrls">
    <button class="cb" id="micB" aria-label="میکروفون"></button>
    <button class="cb" id="camB" aria-label="دوربین"></button>
    <button class="cb hidden" id="scrB" aria-label="اشتراک صفحه"></button>
    <button class="cb leave" id="leaveB" aria-label="ترک تماس"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 9c-1.6 0-3.15.25-4.6.72v3.1c0 .39-.23.74-.56.9-.98.49-1.87 1.12-2.66 1.85-.18.18-.43.28-.7.28-.28 0-.53-.11-.71-.29L.29 13.08a.956.956 0 0 1-.29-.7c0-.28.11-.53.29-.71C3.34 8.78 7.46 7 12 7s8.66 1.78 11.71 4.67c.18.18.29.43.29.71 0 .28-.11.53-.29.71l-2.48 2.48c-.18.18-.43.29-.71.29-.27 0-.52-.11-.7-.28a11.27 11.27 0 0 0-2.67-1.85.996.996 0 0 1-.56-.9v-3.1C15.15 9.25 13.6 9 12 9z"/></svg></button>
  </div>
</div>

<div class="center hidden" id="ended"><div class="card"><div class="okic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l5 5L20 7"/></svg></div><h1>تماس تمام شد</h1><p class="mut" style="margin:8px 0 18px" id="endMsg">از تماس خارج شدید.</p><div style="display:flex;gap:10px;justify-content:center"><button class="btn" id="rejoin">پیوستن دوباره</button><a class="btn ghost" href="index.php">یونیک چت</a></div></div></div>

<script src="assets/vendor/livekit-client.umd.js"></script>
<script>
(function(){
'use strict';
const CONV = <?= (int) $convId ?>, CSRF = document.querySelector('meta[name="csrf"]').content;
const LK = window.LivekitClient, Track = LK.Track, RoomEvent = LK.RoomEvent;
const $ = id => document.getElementById(id);
const fa = n => Number(n).toLocaleString('fa-IR');
const ICON = {
  mic:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v4"/></svg>',
  micOff:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 1l22 22M9 9v2a3 3 0 0 0 5.1 2.1M15 9.3V5a3 3 0 0 0-5.9-.8M17 16.9A7 7 0 0 1 5 11M19 11a7 7 0 0 1-.1 1.2M12 18v4"/></svg>',
  cam:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 7l-7 5 7 5V7z"/><rect x="1" y="5" width="15" height="14" rx="2"/></svg>',
  camOff:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 1l22 22M21 21H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h3m5 0h3a2 2 0 0 1 2 2v3l7-5v10"/></svg>',
  scr:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>'
};
let room = null, startedAt = 0, timerId = 0, tiles = new Map();

async function api(name, post){
  const o = {credentials:'same-origin'};
  if(post){ const fd = new FormData(); fd.append('csrf', CSRF); fd.append('c', CONV); o.method = 'POST'; o.body = fd; }
  try{ return await (await fetch('groupcall.php?api=' + name + '&c=' + CONV, o)).json(); }catch(_){ return {ok:false, message:'اتصال برقرار نشد.'}; }
}
const hue = s => { let h = 0; for(const c of String(s)) h = (h * 31 + c.charCodeAt(0)) % 360; return h; };
function setState(s){ document.body.dataset.state = s; }
function show(id, on){ $(id).classList.toggle('hidden', !on); }

(async function lobby(){
  const r = await api('token');
  if(!r.ok){ $('active').textContent = r.message || 'خطا'; $('joinBtn').disabled = true; return; }
  if(r.active === null || r.active === undefined) $('active').textContent = 'وضعیت تماس نامشخص است';
  else if(r.active === 0){ $('active').textContent = 'هنوز کسی در تماس نیست'; }
  else { $('active').textContent = fa(r.active) + ' نفر در تماس هستند'; $('optAnn').checked = false; }
})();
$('joinBtn').onclick = ()=> join();
$('rejoin').onclick = ()=>{ location.reload(); };

async function join(){
  const btn = $('joinBtn'); btn.disabled = true; $('lobbyErr').classList.add('hidden'); setState('connecting');
  const r = await api('token');
  if(!r.ok){ fail(r.message || 'ورود به تماس ممکن نشد.'); return; }
  const wantMic = $('optMic').checked, wantCam = $('optCam').checked, announce = $('optAnn').checked;
  room = new LK.Room({adaptiveStream:true, dynacast:true, audioCaptureDefaults:{echoCancellation:true, noiseSuppression:true, autoGainControl:true}});
  wire(room);
  try{ await room.connect(r.url, r.token); }
  catch(e){ fail('اتصال به سرور تماس برقرار نشد. ' + (e && e.message ? '' : '')); room = null; return; }
  show('lobby', false); show('room', true); $('rtitle').textContent = r.title; setState('live');
  startedAt = Date.now(); timerId = setInterval(tick, 1000);
  const lp = room.localParticipant;
  upsertTile(lp, true);
  let mediaErr = '';
  if(wantMic) { try{ await lp.setMicrophoneEnabled(true); }catch(e){ mediaErr = 'میکروفون در دسترس نیست یا اجازه داده نشده است.'; } }
  if(wantCam) { try{ await lp.setCameraEnabled(true); }catch(e){ mediaErr = 'دوربین در دسترس نیست یا اجازه داده نشده است.'; } }
  if(announce) api('announce', true);
  if(mediaErr) toastBanner(mediaErr);
  if(navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia && !/Android|iPhone|iPad/i.test(navigator.userAgent)) show('scrB', true);
  refreshAll();
}
function fail(msg){ setState('lobby'); $('joinBtn').disabled = false; const e = $('lobbyErr'); e.textContent = msg; e.classList.remove('hidden'); }
function toastBanner(t){ const b = $('banner'); b.textContent = t; b.classList.remove('hidden'); setTimeout(()=>{ if(b.textContent === t) b.classList.add('hidden'); }, 5000); }

function wire(rm){
  const R = ()=> refreshAll();
  [RoomEvent.ParticipantConnected, RoomEvent.ParticipantDisconnected, RoomEvent.TrackSubscribed, RoomEvent.TrackUnsubscribed, RoomEvent.TrackMuted, RoomEvent.TrackUnmuted,
   RoomEvent.LocalTrackPublished, RoomEvent.LocalTrackUnpublished, RoomEvent.TrackPublished, RoomEvent.TrackUnpublished].forEach(ev => rm.on(ev, R));
  rm.on(RoomEvent.TrackSubscribed, (track)=>{ if(track.kind === Track.Kind.Audio){ const el = track.attach(); el.dataset.gc = 'audio'; document.body.appendChild(el); } });
  rm.on(RoomEvent.TrackUnsubscribed, (track)=>{ track.detach().forEach(el => el.remove()); });
  rm.on(RoomEvent.ActiveSpeakersChanged, (sp)=>{ const ids = new Set(sp.map(p => p.identity)); document.body.dataset.speakers = [...ids].join(','); tiles.forEach((t, k)=> t.el.classList.toggle('speaking', ids.has(k.replace(/:screen$/, '')))); });
  rm.on(RoomEvent.AudioPlaybackStatusChanged, ()=> show('audioBtn', !rm.canPlaybackAudio));
  rm.on(RoomEvent.Reconnecting, ()=>{ $('banner').textContent = 'اتصال قطع شد؛ در حال اتصال دوباره…'; show('banner', true); });
  rm.on(RoomEvent.Reconnected, ()=> show('banner', false));
  rm.on(RoomEvent.Disconnected, ()=> endCall('ارتباط با تماس قطع شد.'));
}
$('audioBtn').onclick = async ()=>{ if(room) await room.startAudio(); show('audioBtn', false); };

function upsertTile(p, local, screen){
  const key = p.identity + (screen ? ':screen' : '');
  let t = tiles.get(key);
  if(!t){
    const el = document.createElement('div'); el.className = 'tile' + (screen ? ' screen' : '') + (local && !screen ? ' mirror' : ''); el.dataset.id = key; el.setAttribute('role', 'listitem');
    const av = document.createElement('div'); av.className = 'av'; el.style.setProperty('--h', hue(p.identity));
    const label = document.createElement('div'); label.className = 'label'; const name = document.createElement('span'); const mx = document.createElement('span'); mx.className = 'mx'; mx.innerHTML = ICON.micOff; mx.style.display = 'none';
    label.append(name, mx); el.append(av, label); $('grid').appendChild(el);
    t = {el, av, name, mx, video: null}; tiles.set(key, t);
  }
  const nm = (p.name || p.identity) + (local && !screen ? ' (شما)' : '') + (screen ? ' — اشتراک صفحه' : '');
  t.name.textContent = nm; t.av.textContent = (p.name || '?').trim().charAt(0);
  return t;
}
function refreshAll(){
  if(!room) return;
  const all = [room.localParticipant, ...room.remoteParticipants.values()];
  const live = new Set();
  for(const p of all){
    const local = p === room.localParticipant;
    const t = upsertTile(p, local, false); live.add(p.identity);
    const camPub = p.getTrackPublication(Track.Source.Camera), micPub = p.getTrackPublication(Track.Source.Microphone);
    const camTrack = camPub && camPub.track && !camPub.isMuted ? camPub.track : null;
    setVideo(t, camTrack, !!camTrack);
    t.mx.style.display = (!micPub || micPub.isMuted) ? '' : 'none';
    t.av.style.display = camTrack ? 'none' : '';
    const scrPub = p.getTrackPublication(Track.Source.ScreenShare);
    const scrKey = p.identity + ':screen';
    if(scrPub && scrPub.track && !scrPub.isMuted){ const st = upsertTile(p, local, true); setVideo(st, scrPub.track, true); st.av.style.display = 'none'; st.mx.style.display = 'none'; live.add(scrKey); }
  }
  for(const [k, t] of [...tiles]){ if(!live.has(k)){ if(t.cur && t.video) t.cur.detach(t.video); t.el.remove(); tiles.delete(k); } }
  $('count').textContent = fa(all.length) + ' نفر'; $('grid').dataset.n = tiles.size;
  const lp = room.localParticipant;
  $('micB').innerHTML = lp.isMicrophoneEnabled ? ICON.mic : ICON.micOff; $('micB').classList.toggle('off', !lp.isMicrophoneEnabled);
  $('camB').innerHTML = lp.isCameraEnabled ? ICON.cam : ICON.camOff; $('camB').classList.toggle('off', !lp.isCameraEnabled);
  $('scrB').innerHTML = ICON.scr; $('scrB').classList.toggle('off', lp.isScreenShareEnabled);
  show('audioBtn', !room.canPlaybackAudio);
}
function setVideo(t, track, on){
  if(on && track){
    if(!t.video){ t.video = document.createElement('video'); t.video.autoplay = true; t.video.playsInline = true; t.video.muted = true; t.el.insertBefore(t.video, t.el.firstChild); }
    if(t.cur !== track){ if(t.cur) t.cur.detach(t.video); track.attach(t.video); t.cur = track; }
    t.video.style.display = '';
  } else if(t.video){ if(t.cur){ t.cur.detach(t.video); t.cur = null; } t.video.style.display = 'none'; }
}

$('micB').onclick = async ()=>{ if(!room) return; try{ await room.localParticipant.setMicrophoneEnabled(!room.localParticipant.isMicrophoneEnabled); }catch(e){ toastBanner('میکروفون در دسترس نیست.'); } refreshAll(); };
$('camB').onclick = async ()=>{ if(!room) return; try{ await room.localParticipant.setCameraEnabled(!room.localParticipant.isCameraEnabled); }catch(e){ toastBanner('دوربین در دسترس نیست.'); } refreshAll(); };
$('scrB').onclick = async ()=>{ if(!room) return; try{ await room.localParticipant.setScreenShareEnabled(!room.localParticipant.isScreenShareEnabled); }catch(e){} refreshAll(); };
$('leaveB').onclick = ()=>{ if(room) room.disconnect(); else endCall('از تماس خارج شدید.'); };
function endCall(msg){
  if(document.body.dataset.state === 'ended') return;
  clearInterval(timerId); setState('ended'); $('endMsg').textContent = msg; show('room', false); show('lobby', false); show('ended', true);
  document.querySelectorAll('audio[data-gc]').forEach(a => a.remove()); tiles.clear(); room = null;
}
const faDigits = str => String(str).replace(/[0-9]/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);
function tick(){ const s = Math.floor((Date.now() - startedAt) / 1000), m = Math.floor(s / 60), p2 = n => String(n).padStart(2, '0'); $('timer').textContent = faDigits(p2(Math.floor(m / 60)) + ':' + p2(m % 60) + ':' + p2(s % 60)); }
addEventListener('pagehide', ()=>{ if(room) room.disconnect(); });
})();
</script>
<?php endif; ?>
</body>
</html>
