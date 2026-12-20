<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/oauth_lib.php';

if (($_GET['action'] ?? '') === 'favicon_ico') {
    serve_favicon_ico();
    exit;
}

$me = require_login();
$myId = (int) $me['id'];
ensure_upload_dir();

$action = $_GET['action'] ?? $_POST['action'] ?? null;

if ($action) {
    $pdo = db();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'send_message' && setting('bots_webhook_any', '0') === '1') {
        register_shutdown_function('bot_webhook_after_send', (int) $me['id']);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && rt_enabled() && in_array($action, [
        'send_message', 'delete_message', 'edit_message', 'toggle_reaction', 'pin_chat_message', 'unpin_chat_message',
        'forward_message', 'vote_poll', 'close_poll', 'set_typing', 'update_live_location', 'stop_live_location',
        'call_start', 'call_answer', 'call_decline', 'call_decline_push', 'call_cancel', 'call_end', 'call_ice',
        'add_group_members', 'remove_group_member', 'update_group_info', 'cancel_scheduled_message',
    ], true)) {
        register_shutdown_function('rt_after_action', $action, (int) $me['id']);
    }

    if (in_array($action, ['get_chats', 'get_messages', 'check_incoming_call', 'call_status',
        'get_ice_candidates', 'unread_notifications_count', 'get_notifications', 'get_pinned_message',
        'get_live_locations', 'get_message_seen_by'], true)) {
        session_write_close();
    }

    switch ($action) {

        case 'manifest': {
            header('Content-Type: application/manifest+json; charset=utf-8');
            $accentMap = ['sky'=>'#2AABEE','leaf'=>'#25D366','rose'=>'#e0578a','violet'=>'#8b5cf6','amber'=>'#e8912b','slate'=>'#5b7285','gold'=>'#F2BD3A'];
            $accent = $accentMap[$me['theme_accent']] ?? '#F2BD3A';
            echo json_encode([
                'name' => setting('site_name', 'یونیک چت'),
                'short_name' => setting('site_name', 'یونیک چت'),
                'start_url' => 'index.php',
                'scope' => './',
                'display' => 'standalone',
                'background_color' => (($me['theme_mode'] ?? 'auto') === 'dark') ? '#000000' : '#ffffff',
                'theme_color' => $accent,
                'dir' => 'rtl',
                'lang' => 'fa',
                'icons' => [
                    ['src' => 'index.php?action=app_icon&size=192', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                    ['src' => 'index.php?action=app_icon&size=512', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                    ['src' => 'index.php?action=app_icon&size=192', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable'],
                    ['src' => 'index.php?action=app_icon&size=512', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
                ],
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        case 'app_icon': {
            $size = (int) ($_GET['size'] ?? 192);
            if (!in_array($size, [16, 32, 48, 96, 128, 144, 152, 180, 192, 384, 512], true)) $size = 192;

            $cacheDir = UPLOAD_DIR . '/icons';
            if (!is_dir($cacheDir)) @mkdir($cacheDir, 0755, true);
            $cacheFile = $cacheDir . '/icon-' . $size . '-' . $me['theme_accent'] . '.png';

            if (!is_file($cacheFile) && function_exists('imagecreatetruecolor')) {
                $png = generate_app_icon_png($size, $me['theme_accent']);
                file_put_contents($cacheFile, $png);
            }

            header('Content-Type: image/png');
            header('Cache-Control: public, max-age=604800');
            if (ob_get_level() > 0) ob_clean();
            if (is_file($cacheFile)) {
                readfile($cacheFile);
            } else {
                http_response_code(404);
            }
            exit;
        }

        case 'service_worker': {
            header('Content-Type: application/javascript; charset=utf-8');
            header('Service-Worker-Allowed: /');
            header('Cache-Control: no-cache');
            $siteName = json_encode(setting('site_name', 'یونیک چت'), JSON_UNESCAPED_UNICODE);
            echo <<<JS
const SITE_NAME = {$siteName};
const ICON = 'index.php?action=app_icon&size=192';
const BADGE = 'index.php?action=app_icon&size=96';

self.addEventListener('install', function(e){ self.skipWaiting(); });
self.addEventListener('activate', function(e){
  e.waitUntil(caches.keys().then(function(ks){
    return Promise.all(ks.filter(function(k){ return k.indexOf('uc-assets-') === 0 && k !== ASSET_CACHE; }).map(function(k){ return caches.delete(k); }));
  }).then(function(){ return self.clients.claim(); }));
});

/* کش فایل‌های ثابت (فونت، QR) — روی شبکه‌های کند/ناپایدار، بار بعدی فوری و بدون دانلود مجدد بالا می‌آید */
const ASSET_CACHE = 'uc-assets-v2';
self.addEventListener('fetch', function(event){
  const req = event.request;
  if(req.method !== 'GET') return;
  const u = new URL(req.url);
  if(u.origin !== self.location.origin || u.pathname.indexOf('/assets/') === -1) return;
  event.respondWith(caches.open(ASSET_CACHE).then(function(cache){
    return cache.match(req).then(function(hit){
      const net = fetch(req).then(function(res){ if(res && res.ok) cache.put(req, res.clone()); return res; }).catch(function(){ return hit; });
      return hit || net;
    });
  }));
});

function appIsVisible(){
  return self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function(list){
    return list.some(function(c){ return c.visibilityState === 'visible' && c.focused !== false; });
  });
}
function updateBadge(){
  return self.registration.getNotifications().then(function(ns){
    var nav = self.navigator;
    if(nav && 'setAppBadge' in nav){ return ns.length ? nav.setAppBadge(ns.length) : nav.clearAppBadge(); }
  }).catch(function(){});
}
function sleep(ms){ return new Promise(function(r){ setTimeout(r, ms); }); }
function faNum(n){ return String(n).replace(/[0-9]/g, function(d){ return '۰۱۲۳۴۵۶۷۸۹'[d]; }); }

self.addEventListener('push', function(event){
  event.waitUntil((async function(){
    var d = {};
    try { d = event.data ? event.data.json() : {}; } catch (e) { d = { title: SITE_NAME, body: event.data ? event.data.text() : '' }; }
    var type = d.type || 'message';
    var visible = await appIsVisible();
    var ts = (d.ts ? d.ts * 1000 : Date.now());
    var base = { icon: d.icon || ICON, badge: BADGE, dir: 'rtl', lang: 'fa', timestamp: ts };

    /* ── تماس ورودی: زنگ + دکمه‌های پاسخ/رد؛ برنامه بسته باشد هم گوشی زنگ می‌خورد ── */
    if(type === 'call'){
      if(visible) return;   // برنامه باز است؛ خودش زنگ می‌زند
      var vid = !!d.video;
      return self.registration.showNotification(d.title || 'تماس ورودی', Object.assign({}, base, {
        body: (vid ? '📹 ' : '📞 ') + (d.body || 'تماس ورودی'),
        tag: d.tag || 'call', renotify: true, requireInteraction: true, silent: false,
        vibrate: [600, 250, 600, 250, 600, 250, 600, 250, 600],
        actions: [{ action: 'answer', title: 'پاسخ' }, { action: 'decline', title: 'رد' }],
        data: { type: 'call', url: d.url || 'index.php', convId: d.convId || null, callId: d.callId || null, token: d.token || '' }
      }));
    }

    /* ── پایان تماس: اعلان زنگ را با یک پیام کوتاه جایگزین و بعد جمع می‌کنیم ── */
    if(type === 'call-cancel'){
      if(visible) return;
      await self.registration.showNotification(d.title || 'تماس پایان یافت', Object.assign({}, base, {
        body: d.body || '', tag: d.tag || 'call', renotify: false, silent: true, requireInteraction: false
      }));
      await sleep(1500);
      var ex = await self.registration.getNotifications({ tag: d.tag || 'call' });
      ex.forEach(function(n){ n.close(); });
      return updateBadge();
    }

    /* ── تماس بی‌پاسخ ── */
    if(type === 'missed'){
      if(visible) return;
      await self.registration.showNotification(d.title || 'تماس بی‌پاسخ', Object.assign({}, base, {
        body: '📵 ' + (d.body || ''), tag: d.tag || 'missed', renotify: true, vibrate: [200, 100, 200],
        data: { type: 'missed', url: d.url || 'index.php', convId: d.convId || null }
      }));
      return updateBadge();
    }

    /* ── پیام و منشن: اگر برنامه جلوی چشم کاربر است اعلان نشان نده (مثل تلگرام) ── */
    if(visible) return;
    var tag = d.tag || 'msg';
    var existing = await self.registration.getNotifications({ tag: tag });
    var count = existing.length && existing[0].data && existing[0].data.count ? existing[0].data.count + 1 : (existing.length ? 2 : 1);
    var body = d.body || '';
    if(count > 1) body = faNum(count) + ' پیام جدید · ' + body;
    await self.registration.showNotification(d.title || SITE_NAME, Object.assign({}, base, {
      body: body, tag: tag, renotify: true, vibrate: [120, 60, 120],
      actions: [{ action: 'reply', title: 'پاسخ' }],
      data: { type: type, url: d.url || 'index.php', convId: d.convId || null, count: count }
    }));
    return updateBadge();
  })());
});

self.addEventListener('notificationclick', function(event){
  event.notification.close();
  var data = event.notification.data || {};

  /* رد تماس مستقیم از روی اعلان، بدون باز کردن برنامه */
  if(event.action === 'decline' && data.callId){
    event.waitUntil(
      fetch('index.php?action=call_decline_push', { method: 'POST', credentials: 'include',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'call_id=' + encodeURIComponent(data.callId) + '&t=' + encodeURIComponent(data.token || '') })
      .catch(function(){}).then(updateBadge)
    );
    return;
  }

  var act = (event.action === 'answer' || (data.type === 'call' && !event.action)) ? 'answer' : (event.action === 'reply' ? 'reply' : '');
  var url = data.url || 'index.php';
  if(act && url.indexOf('act=') === -1) url += (url.indexOf('?') === -1 ? '?' : '&') + 'act=' + act;

  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function(list){
      for(var i = 0; i < list.length; i++){
        var c = list[i];
        if('focus' in c){
          c.postMessage({ type: 'notification-click', convId: data.convId, callId: data.callId || null, act: act });
          return c.focus();
        }
      }
      if(self.clients.openWindow) return self.clients.openWindow(url);
    }).then(updateBadge)
  );
});
JS;
            exit;
        }

        case 'get_my_cards':
        case 'save_card':
        case 'delete_card': {
            ensure_card_tables($pdo);
            if ($action === 'get_my_cards') {
                $st = $pdo->prepare("SELECT id, pan, holder, bank FROM user_cards WHERE user_id = ? ORDER BY id");
                $st->execute([$myId]);
                $cards = $st->fetchAll();
                foreach ($cards as &$c) $c['id'] = (int) $c['id'];
                unset($c);
                json_response(['ok' => true, 'cards' => $cards]);
            }
            check_csrf();
            if ($action === 'delete_card') {
                $pdo->prepare("DELETE FROM user_cards WHERE id = ? AND user_id = ?")->execute([(int) ($_POST['id'] ?? 0), $myId]);
                json_response(['ok' => true]);
            }
            $pan = digits_only((string) ($_POST['pan'] ?? ''));
            $holder = trim((string) ($_POST['holder'] ?? ''));
            if (strlen($pan) !== 16 || !luhn_valid($pan)) json_response(['ok' => false, 'message' => 'شمارهٔ کارت معتبر نیست (۱۶ رقم)']);
            if ($holder === '' || mb_strlen($holder) > 60) json_response(['ok' => false, 'message' => 'نام صاحب کارت را وارد کنید']);
            $n = $pdo->prepare("SELECT COUNT(*) FROM user_cards WHERE user_id = ? AND pan <> ?");
            $n->execute([$myId, $pan]);
            if ((int) $n->fetchColumn() >= 5) json_response(['ok' => false, 'message' => 'حداکثر ۵ کارت می‌توانید ذخیره کنید']);
            $pdo->prepare("INSERT INTO user_cards (user_id, pan, holder, bank) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE holder = VALUES(holder), bank = VALUES(bank)")
                ->execute([$myId, $pan, $holder, iran_bank_from_pan($pan)]);
            $idq = $pdo->prepare("SELECT id FROM user_cards WHERE user_id = ? AND pan = ?");
            $idq->execute([$myId, $pan]);
            json_response(['ok' => true, 'id' => (int) $idq->fetchColumn()]);
        }

        case 'webapp_open': {
            check_csrf();
            ensure_bot_tables($pdo);
            ensure_bot_button_col($pdo);
            $mid = (int) ($_POST['message_id'] ?? 0);
            $bi = (int) ($_POST['index'] ?? -1);
            $q = $pdo->prepare("SELECT m.buttons, m.sender_id, b.token_hash FROM messages m
                JOIN bots b ON b.user_id = m.sender_id
                JOIN conversation_members cm ON cm.conversation_id = m.conversation_id AND cm.user_id = ?
                WHERE m.id = ? AND m.is_deleted = 0 LIMIT 1");
            $q->execute([$myId, $mid]);
            $row = $q->fetch();
            $list = $row ? json_decode((string) $row['buttons'], true) : null;
            if (!is_array($list) || !isset($list[$bi]) || !is_array($list[$bi]) || empty($list[$bi]['u'])) json_response(['ok' => false, 'message' => 'مینی‌اپ پیدا نشد']);
            $fields = ['auth_date' => (string) time(), 'bot_id' => (string) (int) $row['sender_id'], 'name' => (string) $me['full_name'], 'user_id' => (string) $myId];
            ksort($fields);
            $dcs = implode("\n", array_map(fn($k, $v) => "$k=$v", array_keys($fields), $fields));
            $fields['hash'] = hash_hmac('sha256', $dcs, $row['token_hash']);
            $u = $list[$bi]['u'];
            $url = $u . (strpos($u, '?') === false ? '?' : '&') . 'initData=' . rawurlencode(http_build_query($fields));
            json_response(['ok' => true, 'url' => $url, 'title' => $list[$bi]['t'] ?? '']);
        }

        case 'e2e_status': {
            ensure_e2ee_devices($pdo); ensure_e2ee_col($pdo);
            $cid = (int) ($_GET['conversation_id'] ?? 0);
            $q = $pdo->prepare("SELECT c.type, c.e2e, c.is_saved FROM conversations c JOIN conversation_members cm ON cm.conversation_id = c.id AND cm.user_id = ? WHERE c.id = ?");
            $q->execute([$myId, $cid]);
            $c = $q->fetch();
            if (!$c || $c['type'] !== 'private' || (int) $c['is_saved'] === 1) json_response(['ok' => true, 'supported' => false]);
            $pq = $pdo->prepare("SELECT user_id FROM conversation_members WHERE conversation_id = ? AND user_id != ? LIMIT 1");
            $pq->execute([$cid, $myId]);
            $peer = (int) $pq->fetchColumn();
            $dq = $pdo->prepare("SELECT user_id, fingerprint, public_key FROM user_devices WHERE user_id IN (?, ?) ORDER BY created_at, fingerprint");
            $dq->execute([$myId, $peer]);
            $mine = []; $theirs = [];
            foreach ($dq->fetchAll() as $d) {
                $row = ['fp' => $d['fingerprint'], 'jwk' => json_decode($d['public_key'], true)];
                if ((int) $d['user_id'] === $myId) $mine[] = $row; else $theirs[] = $row;
            }
            $isBot = false;
            if (setting('bots_tbl', '0') === '1') { $bq = $pdo->prepare("SELECT 1 FROM bots WHERE user_id = ?"); $bq->execute([$peer]); $isBot = (bool) $bq->fetchColumn(); }
            json_response(['ok' => true, 'supported' => !$isBot, 'e2e' => (int) $c['e2e'] === 1, 'peer_id' => $peer, 'my_devices' => $mine, 'peer_devices' => $theirs]);
        }

        case 'e2e_enable': {
            check_csrf();
            ensure_e2ee_devices($pdo); ensure_e2ee_col($pdo);
            $cid = (int) ($_POST['conversation_id'] ?? 0);
            $q = $pdo->prepare("SELECT c.type, c.is_saved FROM conversations c JOIN conversation_members cm ON cm.conversation_id = c.id AND cm.user_id = ? WHERE c.id = ?");
            $q->execute([$myId, $cid]);
            $c = $q->fetch();
            if (!$c || $c['type'] !== 'private' || (int) $c['is_saved'] === 1) json_response(['ok' => false, 'message' => 'فقط چت خصوصی دو نفره پشتیبانی می‌شود']);
            $pq = $pdo->prepare("SELECT user_id FROM conversation_members WHERE conversation_id = ? AND user_id != ? LIMIT 1");
            $pq->execute([$cid, $myId]);
            $peer = (int) $pq->fetchColumn();
            $kq = $pdo->prepare("SELECT COUNT(DISTINCT user_id) FROM user_devices WHERE user_id IN (?, ?)");
            $kq->execute([$myId, $peer]);
            if ((int) $kq->fetchColumn() < 2) json_response(['ok' => false, 'message' => 'طرف مقابل هنوز کلید رمزنگاری ندارد؛ باید یک‌بار برنامه را باز کند']);
            $pdo->prepare("UPDATE conversations SET e2e = 1 WHERE id = ?")->execute([$cid]);
            json_response(['ok' => true]);
        }

        case 'e2e_publish_key': {
            check_csrf();
            ensure_e2ee_devices($pdo);
            $jwk = json_decode((string) ($_POST['jwk'] ?? ''), true);
            if (!is_array($jwk) || ($jwk['kty'] ?? '') !== 'EC' || ($jwk['crv'] ?? '') !== 'P-256'
                || !preg_match('/^[A-Za-z0-9_-]{43}$/', (string) ($jwk['x'] ?? '')) || !preg_match('/^[A-Za-z0-9_-]{43}$/', (string) ($jwk['y'] ?? ''))) {
                json_response(['ok' => false, 'message' => 'کلید نامعتبر است']);
            }
            $clean = json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => $jwk['x'], 'y' => $jwk['y']], JSON_UNESCAPED_SLASHES);
            $fp = substr(hash('sha256', $jwk['x'] . '.' . $jwk['y']), 0, 16);
            $cq = $pdo->prepare("SELECT COUNT(*) FROM user_devices WHERE user_id = ? AND fingerprint <> ?");
            $cq->execute([$myId, $fp]);
            if ((int) $cq->fetchColumn() >= 5) json_response(['ok' => false, 'error' => 'too_many_devices', 'message' => 'حداکثر ۵ دستگاه مجاز است؛ از «چت محرمانه» یکی را حذف کنید']);
            $pdo->prepare("INSERT IGNORE INTO user_devices (user_id, fingerprint, public_key) VALUES (?,?,?)")->execute([$myId, $fp, $clean]);
            json_response(['ok' => true, 'fingerprint' => $fp]);
        }

        case 'e2e_revoke_device': {
            check_csrf();
            ensure_e2ee_devices($pdo);
            $fp = (string) ($_POST['fingerprint'] ?? '');
            if (!preg_match('/^[a-f0-9]{16}$/', $fp)) json_response(['ok' => false, 'message' => 'شناسه نامعتبر']);
            $pdo->prepare("DELETE FROM user_devices WHERE user_id = ? AND fingerprint = ?")->execute([$myId, $fp]);
            json_response(['ok' => true]);
        }

        case 'get_sticker_packs': {
            ensure_sticker_tables($pdo);
            $packs = $pdo->query("SELECT id, title FROM sticker_packs WHERE is_active = 1 ORDER BY position, id")->fetchAll();
            $st = $pdo->query("SELECT s.id, s.pack_id, s.file_path, s.emoji FROM stickers s JOIN sticker_packs p ON p.id = s.pack_id AND p.is_active = 1 ORDER BY s.position, s.id");
            $by = [];
            foreach ($st->fetchAll() as $r) { $by[(int) $r['pack_id']][] = ['id' => (int) $r['id'], 'path' => $r['file_path'], 'emoji' => $r['emoji']]; }
            foreach ($packs as &$p) { $p['id'] = (int) $p['id']; $p['stickers'] = $by[$p['id']] ?? []; }
            unset($p);
            json_response(['ok' => true, 'packs' => $packs]);
        }

        case 'get_folders':
        case 'folder_save':
        case 'folder_delete':
        case 'folder_toggle_chat': {
            ensure_folder_tables($pdo);
            if ($action === 'get_folders') {
                $st = $pdo->prepare("SELECT id, name FROM chat_folders WHERE user_id = ? ORDER BY position, id");
                $st->execute([$myId]);
                $folders = $st->fetchAll();
                $items = $pdo->prepare("SELECT i.folder_id, i.conversation_id FROM chat_folder_items i JOIN chat_folders f ON f.id = i.folder_id WHERE f.user_id = ?");
                $items->execute([$myId]);
                $byFolder = [];
                foreach ($items->fetchAll() as $it) $byFolder[(int) $it['folder_id']][] = (int) $it['conversation_id'];
                foreach ($folders as &$f) { $f['id'] = (int) $f['id']; $f['chat_ids'] = $byFolder[$f['id']] ?? []; }
                json_response(['ok' => true, 'folders' => $folders]);
            }
            check_csrf();
            if ($action === 'folder_save') {
                $name = trim(mb_substr((string) ($_POST['name'] ?? ''), 0, 20));
                $fid = (int) ($_POST['folder_id'] ?? 0);
                if ($name === '') json_response(['ok' => false, 'message' => 'نام پوشه خالی است'], 422);
                if ($fid) {
                    $pdo->prepare("UPDATE chat_folders SET name = ? WHERE id = ? AND user_id = ?")->execute([$name, $fid, $myId]);
                } else {
                    $cnt = $pdo->prepare("SELECT COUNT(*) FROM chat_folders WHERE user_id = ?");
                    $cnt->execute([$myId]);
                    if ((int) $cnt->fetchColumn() >= 10) json_response(['ok' => false, 'message' => 'حداکثر ۱۰ پوشه می‌توانید بسازید'], 422);
                    $pdo->prepare("INSERT INTO chat_folders (user_id, name, position) VALUES (?, ?, ?)")->execute([$myId, $name, (int) $cnt->fetchColumn()]);
                    $fid = (int) $pdo->lastInsertId();
                }
                json_response(['ok' => true, 'folder_id' => $fid]);
            }
            $fid = (int) ($_POST['folder_id'] ?? 0);
            $own = $pdo->prepare("SELECT id FROM chat_folders WHERE id = ? AND user_id = ?");
            $own->execute([$fid, $myId]);
            if (!$own->fetchColumn()) json_response(['ok' => false, 'error' => 'not_found'], 404);
            if ($action === 'folder_delete') {
                $pdo->prepare("DELETE FROM chat_folder_items WHERE folder_id = ?")->execute([$fid]);
                $pdo->prepare("DELETE FROM chat_folders WHERE id = ?")->execute([$fid]);
                json_response(['ok' => true]);
            }
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $mem = $pdo->prepare("SELECT 1 FROM conversation_members WHERE conversation_id = ? AND user_id = ?");
            $mem->execute([$convId, $myId]);
            if (!$mem->fetchColumn()) json_response(['ok' => false, 'error' => 'not_a_member'], 403);
            $ex = $pdo->prepare("SELECT 1 FROM chat_folder_items WHERE folder_id = ? AND conversation_id = ?");
            $ex->execute([$fid, $convId]);
            if ($ex->fetchColumn()) {
                $pdo->prepare("DELETE FROM chat_folder_items WHERE folder_id = ? AND conversation_id = ?")->execute([$fid, $convId]);
                json_response(['ok' => true, 'in_folder' => false]);
            }
            $pdo->prepare("INSERT INTO chat_folder_items (folder_id, conversation_id) VALUES (?, ?)")->execute([$fid, $convId]);
            json_response(['ok' => true, 'in_folder' => true]);
        }

        case 'link_preview': {
            $url = trim((string) ($_GET['url'] ?? ''));
            if ($url === '' || mb_strlen($url) > 500) json_response(['ok' => true, 'preview' => null]);
            ensure_link_preview_table($pdo);
            $hash = sha1($url);
            $st = $pdo->prepare("SELECT data FROM link_previews WHERE url_hash = ? AND fetched_at > (NOW() - INTERVAL 7 DAY) LIMIT 1");
            $st->execute([$hash]);
            $cached = $st->fetchColumn();
            if ($cached !== false) json_response(['ok' => true, 'preview' => json_decode($cached, true)]);
            if (!throttle_run('lp_' . $myId, 1)) json_response(['ok' => true, 'preview' => null, 'retry' => true]);
            $pv = fetch_link_preview($url);
            $pdo->prepare("REPLACE INTO link_previews (url_hash, data, fetched_at) VALUES (?, ?, NOW())")
                ->execute([$hash, json_encode($pv, JSON_UNESCAPED_UNICODE)]);
            json_response(['ok' => true, 'preview' => $pv]);
        }

        case 'get_chats': {
            release_due_messages($pdo);
            cleanup_stale_data($pdo);
            $stmt = $pdo->prepare("
                SELECT cm.*, c.type, c.is_saved, c.title, c.avatar_color AS conv_avatar_color, c.created_at AS conv_created_at, c.perm_members_send, c.perm_members_media, c.protected_content, c.reactions_enabled, c.sign_messages, c.created_by AS conv_owner
                FROM conversation_members cm
                JOIN conversations c ON c.id = cm.conversation_id
                WHERE cm.user_id = ? AND cm.is_hidden = 0
            ");
            $stmt->execute([$myId]);
            $rows = $stmt->fetchAll();

            if (!$rows) json_response(['ok' => true, 'chats' => []]);

            $convIds = array_map(fn($r) => (int) $r['conversation_id'], $rows);
            $convPh = implode(',', array_fill(0, count($convIds), '?'));

            $privateConvIds = [];
            $groupConvIds = [];
            foreach ($rows as $r) {
                if ((int) $r['is_saved'] === 1) continue;
                if ($r['type'] === 'private') $privateConvIds[] = (int) $r['conversation_id'];
                else $groupConvIds[] = (int) $r['conversation_id'];
            }

            $othersByConv = [];
            if ($privateConvIds) {
                $ph = implode(',', array_fill(0, count($privateConvIds), '?'));
                $s = $pdo->prepare("SELECT cm2.conversation_id, u.id, u.full_name, u.avatar_color, u.avatar_photo, u.last_seen, u.is_verified, u.last_seen_privacy, u.avatar_privacy
                    FROM conversation_members cm2 JOIN users u ON u.id = cm2.user_id
                    WHERE cm2.conversation_id IN ($ph) AND cm2.user_id != ?");
                $s->execute([...$privateConvIds, $myId]);
                foreach ($s->fetchAll() as $o) $othersByConv[(int) $o['conversation_id']] = $o;
            }

            $memberCountByConv = [];
            if ($groupConvIds) {
                $ph = implode(',', array_fill(0, count($groupConvIds), '?'));
                $s = $pdo->prepare("SELECT conversation_id, COUNT(*) AS cnt FROM conversation_members WHERE conversation_id IN ($ph) GROUP BY conversation_id");
                $s->execute($groupConvIds);
                foreach ($s->fetchAll() as $r2) $memberCountByConv[(int) $r2['conversation_id']] = (int) $r2['cnt'];
            }

            $lastMsgByConv = [];
            $s = $pdo->prepare("
                SELECT m.*, COALESCE(u.full_name,'کاربر حذف‌شده') AS sender_name
                FROM messages m
                INNER JOIN (
                    SELECT conversation_id, MAX(id) AS max_id FROM messages
                    WHERE conversation_id IN ($convPh) AND (is_scheduled = 0 OR sender_id = ?)
                    GROUP BY conversation_id
                ) lm ON lm.conversation_id = m.conversation_id AND lm.max_id = m.id
                LEFT JOIN users u ON u.id = m.sender_id
            ");
            $s->execute([...$convIds, $myId]);
            foreach ($s->fetchAll() as $m) $lastMsgByConv[(int) $m['conversation_id']] = $m;

            $otherReadByConv = [];
            if ($privateConvIds) {
                $ph = implode(',', array_fill(0, count($privateConvIds), '?'));
                $s = $pdo->prepare("SELECT cm.conversation_id, IF(u.hide_read_receipts = 1, 0, cm.last_read_message_id) AS last_read_message_id FROM conversation_members cm JOIN users u ON u.id = cm.user_id WHERE cm.conversation_id IN ($ph) AND cm.user_id != ?");
                $s->execute([...$privateConvIds, $myId]);
                foreach ($s->fetchAll() as $r2) $otherReadByConv[(int) $r2['conversation_id']] = (int) $r2['last_read_message_id'];
            }

            $unreadByConv = [];
            $s = $pdo->prepare("
                SELECT m.conversation_id, COUNT(*) AS cnt
                FROM messages m
                JOIN conversation_members cm3 ON cm3.conversation_id = m.conversation_id AND cm3.user_id = ?
                WHERE m.conversation_id IN ($convPh) AND m.sender_id != ? AND m.id > cm3.last_read_message_id
                GROUP BY m.conversation_id
            ");
            $s->execute([$myId, ...$convIds, $myId]);
            foreach ($s->fetchAll() as $r2) $unreadByConv[(int) $r2['conversation_id']] = (int) $r2['cnt'];

            $chats = [];
            foreach ($rows as $row) {
                $convId = (int) $row['conversation_id'];
                $chat = [
                    'id'     => $convId,
                    'type'   => $row['type'],
                    'is_saved' => (bool) $row['is_saved'],
                    'pinned' => (bool) $row['is_pinned'],
                    'muted'  => (bool) $row['is_muted'],
                    'archived' => !empty($row['is_archived']),
                    'my_role' => $row['role'],
                ];

                if ((int) $row['is_saved'] === 1) {
                    $chat['name'] = 'پیام‌های ذخیره‌شده';
                    $chat['avatar_color'] = null;
                    $chat['avatar_initials'] = null;
                    $chat['is_group'] = false;
                    $chat['is_channel'] = false;
                    $chat['online'] = false;
                    $chat['is_verified'] = false;
                    $chat['other_id'] = null;
                    $chat['status_text'] = '';
                } elseif ($row['type'] === 'private') {
                    $other = $othersByConv[$convId] ?? null;
                    $hideAvatar = $other && ($other['avatar_privacy'] ?? 'everyone') === 'nobody';
                    $hideLastSeen = $other && ($other['last_seen_privacy'] ?? 'everyone') === 'nobody';
                    $chat['name'] = $other ? $other['full_name'] : 'کاربر حذف‌شده';
                    $chat['avatar_color'] = $other ? ($hideAvatar ? '#999999' : $other['avatar_color']) : '#999999';
                    $chat['avatar_initials'] = $other ? ($hideAvatar ? '؟' : initials_for($other['full_name'])) : '؟';
                    $chat['avatar_photo'] = $other && !$hideAvatar ? $other['avatar_photo'] : null;
                    $chat['is_group'] = false;
                    $chat['is_channel'] = false;
                    $chat['is_verified'] = $other ? (bool) $other['is_verified'] : false;
                    $chat['other_id'] = $other ? (int) $other['id'] : null;
                    $online = $other && !$hideLastSeen && is_online($other['last_seen']);
                    $chat['online'] = $online;
                    $chat['status_text'] = $hideLastSeen ? '' : ($online ? 'آنلاین' : ($other && $other['last_seen'] ? 'بازدید ' . time_ago_fa($other['last_seen']) : ''));
                } else {
                    $isChannel = ($row['type'] === 'channel');
                    $chat['name'] = $row['title'] ?: ($isChannel ? 'کانال بدون‌نام' : 'گروه بدون‌نام');
                    $chat['avatar_color'] = $row['conv_avatar_color'];
                    $chat['avatar_initials'] = null;
                    $chat['is_group'] = true;
                    $chat['is_channel'] = $isChannel;
                    $chat['online'] = false;
                    $chat['is_verified'] = false;
                    $chat['other_id'] = null;
                    $chat['status_text'] = fa_digits((string) ($memberCountByConv[$convId] ?? 0)) . ($isChannel ? ' دنبال‌کننده' : ' عضو');
                    $chat['protected_content'] = (bool) $row['protected_content'];
                    $chat['reactions_enabled'] = (bool) $row['reactions_enabled'];
                    $chat['members_can_send'] = (bool) $row['perm_members_send'];
                    $chat['members_can_media'] = (bool) $row['perm_members_media'];
                    $chat['sign_messages'] = (bool) $row['sign_messages'];
                    $chat['is_owner'] = ((int) $row['conv_owner'] === $myId);
                    $chat['restricted_until'] = (!empty($row['restrict_until']) && strtotime($row['restrict_until']) > time()) ? $row['restrict_until'] : null;
                }

                $last = $lastMsgByConv[$convId] ?? null;
                if ($last) {
                    $chat['last_message'] = [
                        'type'       => $last['type'],
                        'body'       => (int) $last['is_deleted'] === 1 ? null : $last['body'],
                        'is_deleted' => (bool) $last['is_deleted'],
                        'is_own'     => (int) $last['sender_id'] === $myId,
                        'sender_name'=> $last['sender_name'],
                        'time'       => fmt_list_time($last['created_at']),
                        'poll_question' => $last['poll_question'] ?? null,
                    ];
                    if ((int) $last['sender_id'] === $myId && $row['type'] === 'private' && (int) $row['is_saved'] === 0) {
                        $otherRead = $otherReadByConv[$convId] ?? 0;
                        $chat['last_message']['status'] = ($otherRead >= (int) $last['id']) ? 'read' : 'sent';
                    }
                    $chat['sort_key'] = strtotime($last['created_at']);
                } else {
                    $chat['last_message'] = null;
                    $chat['sort_key'] = strtotime($row['conv_created_at']);
                }

                $chat['unread'] = $unreadByConv[$convId] ?? 0;

                $chats[] = $chat;
            }

            usort($chats, function ($a, $b) {
                if ($a['pinned'] !== $b['pinned']) return $a['pinned'] ? -1 : 1;
                return $b['sort_key'] <=> $a['sort_key'];
            });
            foreach ($chats as &$c) unset($c['sort_key']);
            unset($c);

            json_response(['ok' => true, 'chats' => $chats]);
        }

        case 'get_messages': {
            release_due_messages($pdo);
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            if (!$convId) json_response(['ok' => false, 'error' => 'missing_conversation_id'], 400);

            $mstmt = $pdo->prepare("SELECT * FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $mstmt->execute([$convId, $myId]);
            $member = $mstmt->fetch();
            if (!$member) json_response(['ok' => false, 'error' => 'not_a_member'], 403);

            if ((int) $member['is_hidden'] === 1) {
                $pdo->prepare("UPDATE conversation_members SET is_hidden = 0 WHERE id = ?")->execute([$member['id']]);
            }

            $afterId = (int) ($_GET['after_id'] ?? 0);
            $beforeId = (int) ($_GET['before_id'] ?? 0);
            $hiddenSub = "AND m.id NOT IN (SELECT message_id FROM message_hidden_for_me WHERE user_id = ?)";
            if ($afterId > 0) {
                $stmt = $pdo->prepare("SELECT m.*, COALESCE(u.full_name,'کاربر حذف‌شده') AS sender_name, COALESCE(u.is_verified,0) AS sender_verified, u.avatar_color AS sender_avatar_color, u.avatar_photo AS sender_avatar_photo FROM messages m LEFT JOIN users u ON u.id = m.sender_id WHERE m.conversation_id = ? AND m.id > ? AND (m.is_scheduled = 0 OR m.sender_id = ?) $hiddenSub ORDER BY m.id ASC");
                $stmt->execute([$convId, $afterId, $myId, $myId]);
                $rows = $stmt->fetchAll();
            } elseif ($beforeId > 0) {
                $stmt = $pdo->prepare("SELECT m.*, COALESCE(u.full_name,'کاربر حذف‌شده') AS sender_name, COALESCE(u.is_verified,0) AS sender_verified, u.avatar_color AS sender_avatar_color, u.avatar_photo AS sender_avatar_photo FROM messages m LEFT JOIN users u ON u.id = m.sender_id WHERE m.conversation_id = ? AND m.id < ? AND (m.is_scheduled = 0 OR m.sender_id = ?) $hiddenSub ORDER BY m.id DESC LIMIT 50");
                $stmt->execute([$convId, $beforeId, $myId, $myId]);
                $rows = array_reverse($stmt->fetchAll());
            } else {
                $stmt = $pdo->prepare("SELECT m.*, COALESCE(u.full_name,'کاربر حذف‌شده') AS sender_name, COALESCE(u.is_verified,0) AS sender_verified, u.avatar_color AS sender_avatar_color, u.avatar_photo AS sender_avatar_photo FROM messages m LEFT JOIN users u ON u.id = m.sender_id WHERE m.conversation_id = ? AND (m.is_scheduled = 0 OR m.sender_id = ?) $hiddenSub ORDER BY m.id DESC LIMIT 200");
                $stmt->execute([$convId, $myId, $myId]);
                $rows = array_reverse($stmt->fetchAll());
            }
            $hasMoreOlder = false;
            if (!empty($rows) && $afterId === 0) {
                $oldestIdInPage = (int) $rows[0]['id'];
                $chk = $pdo->prepare("SELECT id FROM messages WHERE conversation_id = ? AND id < ? LIMIT 1");
                $chk->execute([$convId, $oldestIdInPage]);
                $hasMoreOlder = (bool) $chk->fetchColumn();
            }

            $cstmt = $pdo->prepare("SELECT type, is_saved FROM conversations WHERE id = ? LIMIT 1");
            $cstmt->execute([$convId]);
            $convRow = $cstmt->fetch();

            $otherRead = 0;
            $isPrivateReal = $convRow && $convRow['type'] === 'private' && (int) $convRow['is_saved'] === 0;
            if ($isPrivateReal) {
                $r2 = $pdo->prepare("SELECT IF(u.hide_read_receipts = 1, 0, cm.last_read_message_id) FROM conversation_members cm JOIN users u ON u.id = cm.user_id WHERE cm.conversation_id = ? AND cm.user_id != ? LIMIT 1");
                $r2->execute([$convId, $myId]);
                $otherRead = (int) $r2->fetchColumn();
            }
            $groupMaxRead = 0;
            if ($convRow && $convRow['type'] === 'group') {
                $r3 = $pdo->prepare("SELECT MAX(last_read_message_id) FROM conversation_members WHERE conversation_id = ? AND user_id != ?");
                $r3->execute([$convId, $myId]);
                $groupMaxRead = (int) $r3->fetchColumn();
            }

            $replyIds = array_values(array_unique(array_filter(array_map(fn($r) => $r['reply_to_id'] ? (int) $r['reply_to_id'] : null, $rows))));
            $replyMap = [];
            if (!empty($replyIds)) {
                $in = implode(',', array_fill(0, count($replyIds), '?'));
                $rstmt = $pdo->prepare("SELECT m.id, m.type, m.body, m.is_deleted, COALESCE(u.full_name,'کاربر حذف‌شده') AS sender_name FROM messages m LEFT JOIN users u ON u.id = m.sender_id WHERE m.id IN ($in)");
                $rstmt->execute($replyIds);
                foreach ($rstmt->fetchAll() as $rr) {
                    $snippet = (int) $rr['is_deleted'] === 1 ? 'پیام حذف‌شده' : msg_type_snippet($rr['type'], $rr['body']);
                    $replyMap[(int) $rr['id']] = ['id' => (int) $rr['id'], 'sender_name' => $rr['sender_name'], 'snippet' => $snippet];
                }
            }

            $messages = [];
            $maxId = (int) $member['last_read_message_id'];
            foreach ($rows as $r) {
                $isOwn = (int) $r['sender_id'] === $myId;
                $msg = [
                    'id'          => (int) $r['id'],
                    'is_own'      => $isOwn,
                    'sender_id'   => (int) $r['sender_id'],
                    'sender_name' => $r['sender_name'],
                    'sender_verified' => (bool) $r['sender_verified'],
                    'sender_avatar_color' => $r['sender_avatar_color'] ?? null,
                    'sender_avatar_photo' => $r['sender_avatar_photo'] ?? null,
                    'sender_initials' => initials_for((string) $r['sender_name']),
                    'sender_role' => group_sender_role($pdo, (int) $r['conversation_id'], (int) $r['sender_id'])['role'],
                    'sender_title' => group_sender_role($pdo, (int) $r['conversation_id'], (int) $r['sender_id'])['title'],
                    'type'        => $r['type'],
                    'body'        => (int) $r['is_deleted'] === 1 ? null : $r['body'],
                    'is_deleted'  => (bool) $r['is_deleted'],
                    'is_edited'   => (bool) $r['is_edited'],
                    'forwarded_from' => $r['forwarded_from'],
                    'group_id'    => $r['group_id'] ?? null,
                    'file_path'   => $r['file_path'],
                    'file_missing' => ((int) $r['is_deleted'] !== 1 && !empty($r['file_path']) && !upload_file_exists($r['file_path'])),
                    'file_name'   => $r['file_name'],
                    'file_size'   => $r['file_size'] !== null ? (int) $r['file_size'] : null,
                    'thumb_path'  => upload_file_exists($r['thumb_path'] ?? null) ? $r['thumb_path'] : null,
                    'duration_seconds' => $r['duration_seconds'] !== null ? (int) $r['duration_seconds'] : null,
                    'is_round'    => (bool) $r['is_round'],
                    'lat'         => $r['lat'] !== null ? (float) $r['lat'] : null,
                    'lng'         => $r['lng'] !== null ? (float) $r['lng'] : null,
                    'call_type'    => $r['call_type'],
                    'call_outcome' => $r['call_outcome'],
                    'call_duration'=> $r['call_duration'] !== null ? (int) $r['call_duration'] : null,
                    'reply_to'    => ($r['reply_to_id'] && isset($replyMap[(int) $r['reply_to_id']])) ? $replyMap[(int) $r['reply_to_id']] : null,
                    'time'        => fmt_bubble_time($r['created_at']),
                    'created_at'  => $r['created_at'],
                    'buttons' => $r['buttons'] ?? null,
                    'poll_question' => $r['poll_question'] ?? null,
                    'poll_closed' => (bool) ($r['poll_closed'] ?? false),
                    'is_scheduled' => (bool) ($r['is_scheduled'] ?? false),
                    'scheduled_at' => $r['scheduled_at'] ?? null,
                    'self_destruct_seconds' => (int) ($r['self_destruct_seconds'] ?? 0),
                    'live_until' => $r['live_until'] ?? null,
                ];
                if ($isOwn && $isPrivateReal) {
                    $msg['status'] = $otherRead >= (int) $r['id'] ? 'read' : 'sent';
                } elseif ($isOwn && $convRow && $convRow['type'] === 'group') {
                    $msg['status'] = $groupMaxRead >= (int) $r['id'] ? 'read' : 'sent';
                }
                $messages[] = $msg;
                if ((int) $r['id'] > $maxId) $maxId = (int) $r['id'];
            }

            $messages = attach_reactions($pdo, $messages, $myId);

            if (!empty($messages)) {
                $ids = array_map(fn($m) => $m['id'], $messages);
                $in = implode(',', array_fill(0, count($ids), '?'));
                $sstmt = $pdo->prepare("SELECT message_id FROM starred_messages WHERE user_id = ? AND message_id IN ($in)");
                $sstmt->execute(array_merge([$myId], $ids));
                $starredIds = array_flip($sstmt->fetchAll(PDO::FETCH_COLUMN));
                foreach ($messages as &$m) { $m['is_starred'] = isset($starredIds[$m['id']]); }
                unset($m);

                $pollIdsFiltered = [];
                foreach ($messages as $m) { if ($m['type'] === 'poll') $pollIdsFiltered[] = $m['id']; }
                if (!empty($pollIdsFiltered)) {
                    $pin = implode(',', array_fill(0, count($pollIdsFiltered), '?'));
                    $ostmt = $pdo->prepare("
                        SELECT po.id, po.message_id, po.option_text, po.sort_order,
                               (SELECT COUNT(*) FROM poll_votes pv WHERE pv.poll_option_id = po.id) AS votes,
                               (SELECT COUNT(*) FROM poll_votes pv2 WHERE pv2.poll_option_id = po.id AND pv2.user_id = ?) AS my
                        FROM poll_options po WHERE po.message_id IN ($pin) ORDER BY po.message_id, po.sort_order
                    ");
                    $ostmt->execute(array_merge([$myId], $pollIdsFiltered));
                    $pollOptionsByMsg = [];
                    foreach ($ostmt->fetchAll() as $orow) {
                        $mid = (int) $orow['message_id'];
                        if (!isset($pollOptionsByMsg[$mid])) $pollOptionsByMsg[$mid] = [];
                        $pollOptionsByMsg[$mid][] = ['id' => (int) $orow['id'], 'text' => $orow['option_text'], 'votes' => (int) $orow['votes']];
                        if ((int) $orow['my'] > 0) $pollOptionsByMsg[$mid . '_myvote'] = (int) $orow['id'];
                    }
                    foreach ($messages as &$m) {
                        if ($m['type'] === 'poll') {
                            $m['poll_options'] = $pollOptionsByMsg[$m['id']] ?? [];
                            $m['my_vote'] = $pollOptionsByMsg[$m['id'] . '_myvote'] ?? null;
                        }
                    }
                    unset($m);
                }

                $rin = implode(',', array_fill(0, count($ids), '?'));
                $rcstmt = $pdo->prepare("SELECT reply_to_id, COUNT(*) AS cnt FROM messages WHERE reply_to_id IN ($rin) AND is_deleted = 0 GROUP BY reply_to_id");
                $rcstmt->execute($ids);
                $replyCounts = $rcstmt->fetchAll(PDO::FETCH_KEY_PAIR);
                foreach ($messages as &$m) { $m['reply_count'] = (int) ($replyCounts[$m['id']] ?? 0); }
                unset($m);

                if ($convRow && $convRow['type'] === 'channel') {
                    $vin = implode(',', array_fill(0, count($ids), '?'));
                    $vstmt = $pdo->prepare("SELECT message_id, COUNT(*) AS cnt FROM message_views WHERE message_id IN ($vin) GROUP BY message_id");
                    $vstmt->execute($ids);
                    $viewCounts = $vstmt->fetchAll(PDO::FETCH_KEY_PAIR);
                    foreach ($messages as &$m) { $m['views'] = (int) ($viewCounts[$m['id']] ?? 0); }
                    unset($m);
                }
            }

            $firstUnreadId = null;
            if ($afterId === 0 && $beforeId === 0) {
                $fu = $pdo->prepare("SELECT MIN(id) FROM messages WHERE conversation_id = ? AND id > ? AND sender_id <> ? AND is_deleted = 0 AND COALESCE(is_scheduled,0) = 0 AND id NOT IN (SELECT message_id FROM message_hidden_for_me WHERE user_id = ?)");
                $fu->execute([$convId, (int) $member['last_read_message_id'], $myId, $myId]);
                $fuv = $fu->fetchColumn();
                $firstUnreadId = $fuv ? (int) $fuv : null;
            }
            if ($maxId > (int) $member['last_read_message_id']) {
                $pdo->prepare("UPDATE conversation_members SET last_read_message_id = ? WHERE id = ?")->execute([$maxId, $member['id']]);
                register_shutdown_function('rt_notify_conversation', $convId, (int) $me['id']);
            }

            $typing = false;
            if ($convRow) {
                $tstmt = $pdo->prepare("SELECT COUNT(*) FROM conversation_members WHERE conversation_id = ? AND user_id != ? AND typing_until > NOW()");
                $tstmt->execute([$convId, $myId]);
                $typing = (bool) $tstmt->fetchColumn();
            }

            json_response(['ok' => true, 'messages' => $messages, 'typing' => $typing, 'has_more_older' => $hasMoreOlder, 'first_unread_id' => $firstUnreadId]);
        }

        case 'vote_poll': {
            check_csrf();
            $msgId = (int) ($_POST['message_id'] ?? 0);
            $optionId = (int) ($_POST['option_id'] ?? 0);

            $stmt = $pdo->prepare("SELECT m.conversation_id, m.poll_closed FROM messages m WHERE m.id = ? AND m.type = 'poll' LIMIT 1");
            $stmt->execute([$msgId]);
            $msg = $stmt->fetch();
            if (!$msg) json_response(['ok' => false, 'error' => 'not_found'], 404);
            if ((int) $msg['poll_closed'] === 1) json_response(['ok' => false, 'message' => 'این نظرسنجی بسته شده است']);

            $mstmt = $pdo->prepare("SELECT id FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $mstmt->execute([$msg['conversation_id'], $myId]);
            if (!$mstmt->fetch()) json_response(['ok' => false, 'error' => 'not_a_member'], 403);

            $ostmt = $pdo->prepare("SELECT id FROM poll_options WHERE id = ? AND message_id = ? LIMIT 1");
            $ostmt->execute([$optionId, $msgId]);
            if (!$ostmt->fetch()) json_response(['ok' => false, 'error' => 'invalid_option']);

            $pdo->prepare("DELETE FROM poll_votes WHERE message_id = ? AND user_id = ?")->execute([$msgId, $myId]);
            $pdo->prepare("INSERT INTO poll_votes (poll_option_id, message_id, user_id) VALUES (?, ?, ?)")->execute([$optionId, $msgId, $myId]);

            $rstmt = $pdo->prepare("SELECT id, (SELECT COUNT(*) FROM poll_votes pv WHERE pv.poll_option_id = po.id) AS votes FROM poll_options po WHERE message_id = ? ORDER BY sort_order");
            $rstmt->execute([$msgId]);
            $options = array_map(fn($r) => ['id' => (int) $r['id'], 'votes' => (int) $r['votes']], $rstmt->fetchAll());
            json_response(['ok' => true, 'options' => $options, 'my_vote' => $optionId]);
        }

        case 'close_poll': {
            check_csrf();
            $msgId = (int) ($_POST['message_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT sender_id FROM messages WHERE id = ? AND type = 'poll' LIMIT 1");
            $stmt->execute([$msgId]);
            $senderId = $stmt->fetchColumn();
            if ((int) $senderId !== $myId) json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $pdo->prepare("UPDATE messages SET poll_closed = 1 WHERE id = ?")->execute([$msgId]);
            json_response(['ok' => true]);
        }

        case 'send_message': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $type = $_POST['type'] ?? 'text';
            if (!$convId) json_response(['ok' => false, 'error' => 'missing_conversation_id'], 400);

            $spamMsg = check_spam_rate_limit($pdo, $myId);
            if ($spamMsg !== null) {
                json_response(['ok' => false, 'error' => 'rate_limited', 'message' => $spamMsg]);
            }

            $selfDestructSeconds = max(0, min(604800, (int) ($_POST['self_destruct_seconds'] ?? 0)));
            $destructAt = null;

            $scheduledAtRaw = trim($_POST['scheduled_at'] ?? '');
            $isScheduled = 0;
            $scheduledAt = null;
            if ($scheduledAtRaw !== '') {
                $ts = strtotime($scheduledAtRaw);
                if ($ts && $ts > time() + 30) {
                    $scheduledAt = date('Y-m-d H:i:s', $ts);
                    $isScheduled = 1;
                }
            }

            $mstmt = $pdo->prepare("SELECT * FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $mstmt->execute([$convId, $myId]);
            $member = $mstmt->fetch();
            if (!$member) json_response(['ok' => false, 'error' => 'not_a_member'], 403);

            $cinfo = $pdo->prepare("SELECT type, is_saved, slow_mode_seconds, perm_members_send, perm_members_media FROM conversations WHERE id = ? LIMIT 1");
            $cinfo->execute([$convId]);
            $convInfo = $cinfo->fetch();
            if (conv_is_e2e($pdo, $convId)) {
                $eb = (string) ($_POST['body'] ?? '');
                if ($type !== 'text' || !is_e2e_body($eb) || strlen($eb) > 24000) {
                    json_response(['ok' => false, 'error' => 'e2e_text_only', 'message' => 'در چت محرمانه فقط پیام متنی رمزشده ارسال می‌شود']);
                }
            }
            if ($convInfo && $convInfo['type'] === 'channel' && $member['role'] !== 'admin') {
                json_response(['ok' => false, 'error' => 'channel_readonly', 'message' => 'فقط ادمین‌های کانال می‌توانند پیام ارسال کنند.']);
            }
            if ($convInfo && in_array($convInfo['type'], ['group', 'channel'], true)) {
                if (!empty($member['restrict_until']) && strtotime($member['restrict_until']) > time()) {
                    $untilTxt = strtotime($member['restrict_until']) > time() + 86400 * 3650 ? 'برای همیشه' : 'تا ' . fmt_bubble_time($member['restrict_until']);
                    json_response(['ok' => false, 'error' => 'restricted', 'message' => 'ارسال پیام برای شما محدود شده است (' . $untilTxt . ').']);
                }
                $privileged = in_array($member['role'], ['admin', 'moderator'], true);
                if (!$privileged && $convInfo['type'] === 'group') {
                    if ((int) $convInfo['perm_members_send'] === 0) json_response(['ok' => false, 'error' => 'group_readonly', 'message' => 'ارسال پیام برای اعضا غیرفعال شده است؛ فقط مدیران می‌نویسند.']);
                    if ((int) $convInfo['perm_members_media'] === 0 && $type !== 'text') json_response(['ok' => false, 'error' => 'media_blocked', 'message' => 'ارسال رسانه و فایل برای اعضا غیرفعال شده است.']);
                }
            }
            if ($convInfo && in_array($convInfo['type'], ['group', 'channel'], true) && $member['role'] !== 'admin' && (int) $convInfo['slow_mode_seconds'] > 0) {
                $slowSeconds = (int) $convInfo['slow_mode_seconds'];
                $lstmt = $pdo->prepare("SELECT created_at FROM messages WHERE conversation_id = ? AND sender_id = ? ORDER BY id DESC LIMIT 1");
                $lstmt->execute([$convId, $myId]);
                $lastAt = $lstmt->fetchColumn();
                if ($lastAt) {
                    $remaining = $slowSeconds - (time() - strtotime($lastAt));
                    if ($remaining > 0) {
                        json_response(['ok' => false, 'error' => 'slow_mode', 'message' => 'حالت آهسته فعال است؛ ' . fa_digits((string) $remaining) . ' ثانیه دیگر صبر کنید.', 'wait' => $remaining]);
                    }
                }
            }
            if ($convInfo && $convInfo['type'] === 'private' && (int) $convInfo['is_saved'] === 0) {
                $ostmt = $pdo->prepare("SELECT user_id FROM conversation_members WHERE conversation_id = ? AND user_id != ? LIMIT 1");
                $ostmt->execute([$convId, $myId]);
                $otherId = (int) $ostmt->fetchColumn();
                if ($otherId && is_blocked_between($pdo, $myId, $otherId)) {
                    json_response(['ok' => false, 'error' => 'blocked', 'message' => 'ارسال پیام ممکن نیست؛ یکی از طرفین دیگری را مسدود کرده است.']);
                }
            }

            $replyToId = (int) ($_POST['reply_to_id'] ?? 0);
            if ($replyToId > 0) {
                $rchk = $pdo->prepare("SELECT id FROM messages WHERE id = ? AND conversation_id = ? AND is_deleted = 0 LIMIT 1");
                $rchk->execute([$replyToId, $convId]);
                if (!$rchk->fetch()) $replyToId = 0;
            }

            if ($type !== 'text' && !empty($_POST['chunk_upload_id'])) {
                $asm = assemble_chunked_upload($myId, (string) $_POST['chunk_upload_id'], (int) ($_POST['chunk_total'] ?? 0), (string) ($_POST['chunk_name'] ?? 'file'));
                if (!$asm) json_response(['ok' => false, 'message' => 'آپلود ناقص بود؛ دوباره تلاش کنید']);
                $_FILES['file'] = $asm;
            }

            $body = null; $filePath = null; $fileName = null; $fileSize = null; $lat = null; $lng = null; $liveUntil = null;
            $thumbPath = null; $durationSeconds = null; $isRound = 0;

            if ($type === 'text') {
                $body = trim($_POST['body'] ?? '');
                if ($body === '') json_response(['ok' => false, 'error' => 'empty_message']);
                $maxLen = (is_e2e_body($body) && conv_is_e2e($pdo, $convId)) ? 24000 : 4000;   // متن رمزشده نباید بریده شود
                if (mb_strlen($body) > $maxLen) $body = mb_substr($body, 0, $maxLen);
            } elseif ($type === 'image') {
                $up = handle_upload('file', ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
                if (!$up) json_response(['ok' => false, 'error' => 'upload_failed', 'message' => 'آپلود عکس ناموفق بود']);
                $filePath = $up['path']; $fileName = $up['name']; $fileSize = $up['size'];
                $capt = trim($_POST['body'] ?? '');
                $body = $capt !== '' ? mb_substr($capt, 0, 500) : null;
            } elseif ($type === 'video') {
                $up = handle_upload('file', ['mp4', 'mov', 'webm', 'mkv', '3gp', 'avi', 'm4v']);
                if (!$up) json_response(['ok' => false, 'error' => 'upload_failed', 'message' => 'آپلود ویدیو ناموفق بود']);
                $filePath = $up['path']; $fileName = $up['name']; $fileSize = $up['size'];

                $thumbUp = handle_upload('thumb', ['jpg', 'jpeg', 'png', 'webp'], true);
                if ($thumbUp) $thumbPath = $thumbUp['path'];

                $durRaw = (float) ($_POST['duration'] ?? 0);
                $durationSeconds = $durRaw > 0 ? (int) round($durRaw) : null;

                $isRound = ($_POST['is_round'] ?? '0') === '1' ? 1 : 0;
                if ($isRound && $durationSeconds !== null && $durationSeconds > 60) $durationSeconds = 60;

                $capt = trim($_POST['body'] ?? '');
                $body = (!$isRound && $capt !== '') ? mb_substr($capt, 0, 500) : null;
            } elseif ($type === 'document') {
                $up = handle_upload('file', ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'rar', '7z', 'txt', 'csv', 'rtf', 'odt', 'ods', 'odp', 'epub', 'mp3', 'm4a', 'wav', 'flac', 'ogg', 'aac', 'opus']);
                if (!$up) json_response(['ok' => false, 'error' => 'upload_failed', 'message' => 'آپلود سند ناموفق بود']);
                $filePath = $up['path']; $fileName = $up['name']; $fileSize = $up['size'];
            } elseif ($type === 'voice') {
                $up = handle_upload('file', ['webm', 'mp3', 'ogg', 'm4a', 'wav', 'mp4']);
                if (!$up) json_response(['ok' => false, 'error' => 'upload_failed', 'message' => 'آپلود پیام صوتی ناموفق بود']);
                $filePath = $up['path']; $fileName = $up['name']; $fileSize = $up['size'];
                $vDur = (float) ($_POST['duration'] ?? 0);
                $durationSeconds = ($vDur > 0 && is_finite($vDur)) ? min(3600, (int) round($vDur)) : null;
            } elseif ($type === 'location') {
                $lat = isset($_POST['lat']) ? (float) $_POST['lat'] : null;
                $lng = isset($_POST['lng']) ? (float) $_POST['lng'] : null;
                if ($lat === null || $lng === null) json_response(['ok' => false, 'error' => 'missing_location']);
                $liveMinutes = max(0, min(480, (int) ($_POST['live_minutes'] ?? 0)));
                $liveUntil = $liveMinutes > 0 ? date('Y-m-d H:i:s', time() + $liveMinutes * 60) : null;
            } elseif ($type === 'poll') {
                $pollQuestion = trim($_POST['poll_question'] ?? '');
                $pollOptions = $_POST['poll_options'] ?? [];
                if (!is_array($pollOptions)) $pollOptions = [];
                $pollOptions = array_values(array_filter(array_map('trim', $pollOptions), fn($o) => $o !== ''));
                if ($pollQuestion === '') json_response(['ok' => false, 'error' => 'missing_question', 'message' => 'سوال نظرسنجی را وارد کنید']);
                if (count($pollOptions) < 2) json_response(['ok' => false, 'error' => 'need_options', 'message' => 'حداقل ۲ گزینه لازم است']);
                if (count($pollOptions) > 10) $pollOptions = array_slice($pollOptions, 0, 10);
            } elseif ($type === 'card') {
                ensure_card_tables($pdo);
                $cq = $pdo->prepare("SELECT pan, holder, bank FROM user_cards WHERE id = ? AND user_id = ?");
                $cq->execute([(int) ($_POST['card_id'] ?? 0), $myId]);
                $crow = $cq->fetch();
                if (!$crow) json_response(['ok' => false, 'error' => 'card_not_found', 'message' => 'کارت پیدا نشد']);
                $body = json_encode(['pan' => $crow['pan'], 'holder' => $crow['holder'], 'bank' => $crow['bank']], JSON_UNESCAPED_UNICODE);
            } elseif ($type === 'sticker') {
                $stickerId = (int) ($_POST['sticker_id'] ?? 0);
                if ($stickerId > 0) {
                    ensure_sticker_tables($pdo);
                    $sq = $pdo->prepare("SELECT s.file_path, s.emoji FROM stickers s JOIN sticker_packs p ON p.id = s.pack_id AND p.is_active = 1 WHERE s.id = ? LIMIT 1");
                    $sq->execute([$stickerId]);
                    $srow = $sq->fetch();
                    if (!$srow) json_response(['ok' => false, 'error' => 'sticker_not_found']);
                    $filePath = $srow['file_path'];
                    $body = $srow['emoji'] !== '' ? $srow['emoji'] : '🙂';
                } else {
                                    $emoji = trim($_POST['body'] ?? '');
                                    if ($emoji === '' || mb_strlen($emoji) > 8) json_response(['ok' => false, 'error' => 'invalid_sticker']);
                                    $body = $emoji;
                }
            } elseif ($type === 'gif') {
                $reusePath = trim($_POST['reuse_path'] ?? '');
                if ($reusePath !== '') {
                    $rchk = $pdo->prepare("SELECT m.file_path, m.file_name, m.file_size, m.thumb_path FROM messages m
                        JOIN conversation_members cm ON cm.conversation_id = m.conversation_id AND cm.user_id = ?
                        WHERE m.type = 'gif' AND m.file_path = ? AND m.is_deleted = 0 LIMIT 1");
                    $rchk->execute([$myId, $reusePath]);
                    $rrow2 = $rchk->fetch();
                    if (!$rrow2) json_response(['ok' => false, 'error' => 'gif_not_found']);
                    $filePath = $rrow2['file_path']; $fileName = $rrow2['file_name']; $fileSize = $rrow2['file_size']; $thumbPath = $rrow2['thumb_path'];
                } else {
                    $up = handle_upload('file', ['gif', 'webp', 'mp4']);
                    if (!$up) json_response(['ok' => false, 'error' => 'upload_failed', 'message' => 'آپلود GIF ناموفق بود']);
                    $filePath = $up['path']; $fileName = $up['name']; $fileSize = $up['size'];
                }
            } else {
                json_response(['ok' => false, 'error' => 'invalid_type'], 400);
            }

            if ($selfDestructSeconds > 0) {
                $baseTime = $scheduledAt ? strtotime($scheduledAt) : time();
                $destructAt = date('Y-m-d H:i:s', $baseTime + $selfDestructSeconds);
            }

            $albumGroupId = null;
            if ($type === 'image') { $g = substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($_POST['group_id'] ?? '')), 0, 24); if (strlen($g) >= 6) $albumGroupId = $g; }
            $stmt = $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, type, body, file_path, file_name, file_size, thumb_path, duration_seconds, is_round, lat, lng, reply_to_id, poll_question, self_destruct_seconds, destruct_at, scheduled_at, is_scheduled, live_until, group_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $stmt->execute([$convId, $myId, $type, $body, $filePath, $fileName, $fileSize, $thumbPath, $durationSeconds, $isRound, $lat, $lng, $replyToId ?: null, $type === 'poll' ? $pollQuestion : null, $selfDestructSeconds, $destructAt, $scheduledAt, $isScheduled, $liveUntil, $albumGroupId]);
            $msgId = (int) $pdo->lastInsertId();

            $pollOptionsOut = [];
            if ($type === 'poll') {
                $ins = $pdo->prepare("INSERT INTO poll_options (message_id, option_text, sort_order) VALUES (?, ?, ?)");
                foreach ($pollOptions as $i => $optText) {
                    $ins->execute([$msgId, mb_substr($optText, 0, 120), $i]);
                    $pollOptionsOut[] = ['id' => (int) $pdo->lastInsertId(), 'text' => $optText, 'votes' => 0];
                }
            }

            if (!$isScheduled) {
                $pdo->prepare("UPDATE conversation_members SET is_hidden = 0, is_archived = IF(is_muted = 1, is_archived, 0) WHERE conversation_id = ?")->execute([$convId]);
            }
            $pdo->prepare("UPDATE conversation_members SET last_read_message_id = ?, typing_until = NULL WHERE conversation_id = ? AND user_id = ?")->execute([$msgId, $convId, $myId]);

            $stmt = $pdo->prepare("SELECT created_at FROM messages WHERE id = ?");
            $stmt->execute([$msgId]);
            $createdAt = $stmt->fetchColumn();

            $replyInfo = null;
            if ($replyToId) {
                $rr = $pdo->prepare("SELECT m.type, m.body, m.is_deleted, COALESCE(u.full_name,'کاربر حذف‌شده') AS sender_name FROM messages m LEFT JOIN users u ON u.id = m.sender_id WHERE m.id = ?");
                $rr->execute([$replyToId]);
                if ($rrow = $rr->fetch()) {
                    $snippet = (int) $rrow['is_deleted'] === 1 ? 'پیام حذف‌شده' : msg_type_snippet($rrow['type'], $rrow['body']);
                    $replyInfo = ['id' => $replyToId, 'sender_name' => $rrow['sender_name'], 'snippet' => $snippet];
                }
            }

            $responseMessage = [
                'id' => $msgId, 'is_own' => true, 'sender_id' => $myId, 'sender_name' => $me['full_name'],
                'sender_verified' => (bool) $me['is_verified'],
                'type' => $type, 'group_id' => $albumGroupId, 'body' => $body, 'is_deleted' => false, 'is_edited' => false, 'forwarded_from' => null,
                'file_path' => $filePath, 'file_name' => $fileName, 'file_size' => $fileSize,
                'thumb_path' => $thumbPath, 'duration_seconds' => $durationSeconds, 'is_round' => (bool) $isRound,
                'lat' => $lat, 'lng' => $lng, 'call_type' => null, 'call_outcome' => null, 'call_duration' => null,
                'reply_to' => $replyInfo, 'reactions' => [], 'is_starred' => false,
                'time' => fmt_bubble_time($createdAt), 'created_at' => $createdAt,
                'status' => 'sent',
                'poll_question' => $type === 'poll' ? $pollQuestion : null,
                'poll_options' => $pollOptionsOut,
                'poll_closed' => false,
                'my_vote' => null,
                'is_scheduled' => (bool) $isScheduled,
                'scheduled_at' => $scheduledAt,
                'self_destruct_seconds' => $selfDestructSeconds,
                'live_until' => $liveUntil,
            ];

            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'message' => $responseMessage], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } else {
                if (ob_get_level() > 0) ob_end_flush();
                flush();
            }

            if (!$isScheduled && empty($_POST['silent'])) {
                notify_new_message_push($convId, $myId, $me['full_name'], $type, $body);
                if ($type === 'text' && $convInfo && in_array($convInfo['type'], ['group', 'channel'], true)) {
                    notify_mentions($pdo, $convId, $msgId, $myId, $me['full_name'], $body);
                }
            }
            exit;
        }

        case 'list_scheduled_messages': {
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            $params = [$myId];
            $where = "sender_id = ? AND is_scheduled = 1";
            if ($convId) { $where .= " AND conversation_id = ?"; $params[] = $convId; }
            $stmt = $pdo->prepare("SELECT id, conversation_id, type, body, scheduled_at FROM messages WHERE $where ORDER BY scheduled_at ASC");
            $stmt->execute($params);
            $rows = array_map(fn($r) => [
                'id' => (int) $r['id'], 'conversation_id' => (int) $r['conversation_id'],
                'type' => $r['type'], 'snippet' => msg_type_snippet($r['type'], $r['body']), 'scheduled_at' => $r['scheduled_at'],
            ], $stmt->fetchAll());
            json_response(['ok' => true, 'items' => $rows]);
        }

        case 'cancel_scheduled_message': {
            check_csrf();
            $msgId = (int) ($_POST['message_id'] ?? 0);
            $stmt = $pdo->prepare("DELETE FROM messages WHERE id = ? AND sender_id = ? AND is_scheduled = 1");
            $stmt->execute([$msgId, $myId]);
            json_response(['ok' => true]);
        }

        case 'delete_message': {
            check_csrf();
            $msgId = (int) ($_POST['message_id'] ?? 0);
            $mode = ($_POST['mode'] ?? 'everyone') === 'me' ? 'me' : 'everyone';
            $stmt = $pdo->prepare("SELECT * FROM messages WHERE id = ? LIMIT 1");
            $stmt->execute([$msgId]);
            $msg = $stmt->fetch();
            if (!$msg) json_response(['ok' => false, 'error' => 'not_allowed'], 403);

            if ($mode === 'me') {
                $mstmt = $pdo->prepare("SELECT id FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
                $mstmt->execute([$msg['conversation_id'], $myId]);
                if (!$mstmt->fetch()) json_response(['ok' => false, 'error' => 'not_allowed'], 403);
                $pdo->prepare("INSERT IGNORE INTO message_hidden_for_me (message_id, user_id) VALUES (?, ?)")->execute([$msgId, $myId]);
                json_response(['ok' => true, 'mode' => 'me']);
            }

            $canDelete = (int) $msg['sender_id'] === $myId;
            if (!$canDelete) {
                $mstmt = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
                $mstmt->execute([$msg['conversation_id'], $myId]);
                $myRole = $mstmt->fetchColumn();
                if ($myRole === 'admin' || has_group_permission($pdo, (int) $msg['conversation_id'], $myId, 'delete_others')) $canDelete = true;
            }
            if (!$canDelete) json_response(['ok' => false, 'error' => 'not_allowed'], 403);

            $pdo->prepare("UPDATE messages SET is_deleted = 1, body = NULL, file_path = NULL WHERE id = ?")->execute([$msgId]);
            json_response(['ok' => true, 'mode' => 'everyone']);
        }

        case 'edit_message': {
            check_csrf();
            $msgId = (int) ($_POST['message_id'] ?? 0);
            $newBody = trim($_POST['body'] ?? '');
            if ($newBody === '') json_response(['ok' => false, 'error' => 'empty_message']);
            $stmt = $pdo->prepare("SELECT * FROM messages WHERE id = ? LIMIT 1");
            $stmt->execute([$msgId]);
            $msg = $stmt->fetch();
            if (!$msg || (int) $msg['sender_id'] !== $myId) json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            if ($msg['type'] !== 'text' || (int) $msg['is_deleted'] === 1) json_response(['ok' => false, 'error' => 'not_editable']);
            if (conv_is_e2e($pdo, (int) $msg['conversation_id']) && !is_e2e_body($newBody)) json_response(['ok' => false, 'error' => 'e2e_text_only', 'message' => 'ویرایش در چت محرمانه فقط با متن رمزشده ممکن است']);
            $newBody = mb_substr($newBody, 0, (is_e2e_body($newBody) && conv_is_e2e($pdo, (int) $msg['conversation_id'])) ? 24000 : 4000);
            $pdo->prepare("UPDATE messages SET body = ?, is_edited = 1 WHERE id = ?")->execute([$newBody, $msgId]);
            json_response(['ok' => true, 'body' => $newBody]);
        }

        case 'toggle_reaction': {
            check_csrf();
            $msgId = (int) ($_POST['message_id'] ?? 0);
            $emoji = mb_substr(trim($_POST['emoji'] ?? ''), 0, 8);
            if (!$msgId || $emoji === '') json_response(['ok' => false, 'error' => 'invalid'], 400);

            $stmt = $pdo->prepare("SELECT m.conversation_id FROM messages m JOIN conversation_members cm ON cm.conversation_id = m.conversation_id WHERE m.id = ? AND cm.user_id = ? LIMIT 1");
            $stmt->execute([$msgId, $myId]);
            if (!$stmt->fetch()) json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $rc = $pdo->prepare("SELECT c.reactions_enabled FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE m.id = ? LIMIT 1");
            $rc->execute([$msgId]);
            $rcv = $rc->fetchColumn();
            if ($rcv !== false && (int) $rcv === 0) json_response(['ok' => false, 'error' => 'reactions_off', 'message' => 'واکنش در این گفتگو غیرفعال است.'], 403);

            $ex = $pdo->prepare("SELECT emoji FROM message_reactions WHERE message_id = ? AND user_id = ? LIMIT 1");
            $ex->execute([$msgId, $myId]);
            $existing = $ex->fetchColumn();
            if ($existing === $emoji) {
                $pdo->prepare("DELETE FROM message_reactions WHERE message_id = ? AND user_id = ?")->execute([$msgId, $myId]);
            } elseif ($existing !== false) {
                $pdo->prepare("UPDATE message_reactions SET emoji = ? WHERE message_id = ? AND user_id = ?")->execute([$emoji, $msgId, $myId]);
            } else {
                $pdo->prepare("INSERT INTO message_reactions (message_id, user_id, emoji) VALUES (?,?,?)")->execute([$msgId, $myId, $emoji]);
            }

            $rows = $pdo->prepare("SELECT emoji, user_id FROM message_reactions WHERE message_id = ?");
            $rows->execute([$msgId]);
            $agg = [];
            foreach ($rows->fetchAll() as $r) {
                $e = $r['emoji'];
                if (!isset($agg[$e])) $agg[$e] = ['emoji' => $e, 'count' => 0, 'mine' => false];
                $agg[$e]['count']++;
                if ((int) $r['user_id'] === $myId) $agg[$e]['mine'] = true;
            }
            json_response(['ok' => true, 'reactions' => array_values($agg)]);
        }

        case 'mark_channel_messages_seen': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $msgIds = $_POST['message_ids'] ?? [];
            if (!is_array($msgIds)) $msgIds = [];
            $msgIds = array_values(array_unique(array_filter(array_map('intval', $msgIds), fn($v) => $v > 0)));
            if (empty($msgIds)) json_response(['ok' => true, 'marked' => 0]);

            $mstmt = $pdo->prepare("SELECT cm.id, c.type FROM conversation_members cm JOIN conversations c ON c.id = cm.conversation_id WHERE cm.conversation_id = ? AND cm.user_id = ? LIMIT 1");
            $mstmt->execute([$convId, $myId]);
            $row = $mstmt->fetch();
            if (!$row || $row['type'] !== 'channel') json_response(['ok' => true, 'marked' => 0]);

            $in = implode(',', array_fill(0, count($msgIds), '?'));
            $chk = $pdo->prepare("SELECT id FROM messages WHERE id IN ($in) AND conversation_id = ?");
            $chk->execute(array_merge($msgIds, [$convId]));
            $validIds = array_map(fn($r) => (int) $r['id'], $chk->fetchAll());

            $ins = $pdo->prepare("INSERT IGNORE INTO message_views (message_id, user_id) VALUES (?, ?)");
            $newlySeen = [];
            foreach ($validIds as $mid) {
                $ins->execute([$mid, $myId]);
                if ($ins->rowCount() > 0) $newlySeen[] = $mid;
            }
            json_response(['ok' => true, 'marked' => count($newlySeen), 'newly_seen' => $newlySeen]);
        }

        case 'pin_chat_message':
        case 'unpin_chat_message': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $msgId = (int) ($_POST['message_id'] ?? 0);

            $cstmt = $pdo->prepare("SELECT type FROM conversations WHERE id = ? LIMIT 1");
            $cstmt->execute([$convId]);
            $convType = $cstmt->fetchColumn();
            if (!in_array($convType, ['group', 'channel'], true)) json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            if (!has_group_permission($pdo, $convId, $myId, 'pin')) json_response(['ok' => false, 'error' => 'not_allowed', 'message' => 'شما اجازه‌ی سنجاق‌کردن پیام را ندارید'], 403);

            if ($action === 'pin_chat_message') {
                $chk = $pdo->prepare("SELECT id FROM messages WHERE id = ? AND conversation_id = ? AND is_deleted = 0 LIMIT 1");
                $chk->execute([$msgId, $convId]);
                if (!$chk->fetch()) json_response(['ok' => false, 'error' => 'not_found'], 404);
                $pdo->prepare("UPDATE conversations SET pinned_message_id = ? WHERE id = ?")->execute([$msgId, $convId]);
                log_admin_action($pdo, $convId, $myId, 'pin_message', null, 'message #' . $msgId);
            } else {
                $pdo->prepare("UPDATE conversations SET pinned_message_id = NULL WHERE id = ?")->execute([$convId]);
                log_admin_action($pdo, $convId, $myId, 'unpin_message');
            }
            json_response(['ok' => true]);
        }

        case 'get_message_seen_by': {
            $msgId = (int) ($_GET['message_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT m.conversation_id, m.sender_id, c.type FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE m.id = ? LIMIT 1");
            $stmt->execute([$msgId]);
            $msg = $stmt->fetch();
            if (!$msg) json_response(['ok' => false, 'error' => 'not_found'], 404);
            if ($msg['type'] !== 'group') json_response(['ok' => false, 'error' => 'not_applicable']);

            $mstmt = $pdo->prepare("SELECT id FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $mstmt->execute([$msg['conversation_id'], $myId]);
            if (!$mstmt->fetch()) json_response(['ok' => false, 'error' => 'not_a_member'], 403);

            $stmt = $pdo->prepare("
                SELECT u.id, u.full_name, u.avatar_color, u.avatar_photo
                FROM conversation_members cm JOIN users u ON u.id = cm.user_id
                WHERE cm.conversation_id = ? AND cm.user_id != ? AND cm.last_read_message_id >= ?
                ORDER BY u.full_name ASC LIMIT 200
            ");
            $stmt->execute([$msg['conversation_id'], $msg['sender_id'], $msgId]);
            $rows = array_map(fn($u) => [
                'id' => (int) $u['id'], 'full_name' => $u['full_name'], 'avatar_color' => $u['avatar_color'],
                'avatar_initials' => initials_for($u['full_name']), 'avatar_photo' => $u['avatar_photo'],
            ], $stmt->fetchAll());
            json_response(['ok' => true, 'seen_by' => $rows]);
        }

        case 'get_pinned_message': {
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            $mstmt = $pdo->prepare("SELECT id FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $mstmt->execute([$convId, $myId]);
            if (!$mstmt->fetch()) json_response(['ok' => false, 'error' => 'not_a_member'], 403);

            $stmt = $pdo->prepare("SELECT c.pinned_message_id, m.type, m.body, m.is_deleted, COALESCE(u.full_name,'کاربر حذف‌شده') AS sender_name
                FROM conversations c LEFT JOIN messages m ON m.id = c.pinned_message_id LEFT JOIN users u ON u.id = m.sender_id
                WHERE c.id = ? LIMIT 1");
            $stmt->execute([$convId]);
            $row = $stmt->fetch();
            if (!$row || !$row['pinned_message_id'] || (int) $row['is_deleted'] === 1) json_response(['ok' => true, 'pinned' => null]);

            json_response(['ok' => true, 'pinned' => [
                'id' => (int) $row['pinned_message_id'],
                'sender_name' => $row['sender_name'],
                'snippet' => msg_type_snippet($row['type'], $row['body']),
            ]]);
        }

        case 'set_channel_username': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $username = strtolower(trim($_POST['username'] ?? ''));

            $stmt = $pdo->prepare("SELECT cm.role, c.type FROM conversation_members cm JOIN conversations c ON c.id = cm.conversation_id WHERE cm.conversation_id = ? AND cm.user_id = ? LIMIT 1");
            $stmt->execute([$convId, $myId]);
            $row = $stmt->fetch();
            if (!$row || $row['type'] !== 'channel' || $row['role'] !== 'admin') json_response(['ok' => false, 'error' => 'not_allowed'], 403);

            if ($username === '') {
                $pdo->prepare("UPDATE conversations SET username = NULL WHERE id = ?")->execute([$convId]);
                log_admin_action($pdo, $convId, $myId, 'unset_username');
                json_response(['ok' => true, 'username' => null]);
            }

            if (!preg_match('/^[a-z][a-z0-9_]{4,31}$/', $username)) {
                json_response(['ok' => false, 'error' => 'invalid_username', 'message' => 'یوزرنیم باید با حرف شروع شود و بین ۵ تا ۳۲ کاراکتر انگلیسی/عدد/زیرخط باشد']);
            }
            $chk = $pdo->prepare("SELECT id FROM conversations WHERE username = ? AND id != ? LIMIT 1");
            $chk->execute([$username, $convId]);
            if ($chk->fetch()) json_response(['ok' => false, 'error' => 'taken', 'message' => 'این یوزرنیم قبلاً استفاده شده است']);

            $pdo->prepare("UPDATE conversations SET username = ? WHERE id = ?")->execute([$username, $convId]);
            log_admin_action($pdo, $convId, $myId, 'set_username', null, $username);
            json_response(['ok' => true, 'username' => $username]);
        }

        case 'get_channel_by_username': {
            $username = strtolower(trim($_GET['username'] ?? ''));
            $stmt = $pdo->prepare("SELECT c.id, c.type, c.title, c.description, c.avatar_color,
                    (SELECT COUNT(*) FROM conversation_members cm2 WHERE cm2.conversation_id = c.id) AS member_count,
                    (SELECT COUNT(*) FROM conversation_members cm3 WHERE cm3.conversation_id = c.id AND cm3.user_id = ?) AS is_member
                FROM conversations c WHERE c.username = ? AND c.type IN ('group','channel') LIMIT 1");
            $stmt->execute([$myId, $username]);
            $row = $stmt->fetch();
            if (!$row) json_response(['ok' => false, 'error' => 'not_found'], 404);
            json_response(['ok' => true, 'channel' => [
                'id' => (int) $row['id'], 'type' => $row['type'], 'title' => $row['title'], 'description' => $row['description'],
                'avatar_color' => $row['avatar_color'], 'member_count' => (int) $row['member_count'], 'is_member' => (bool) $row['is_member'],
                'username' => $username,
            ]]);
        }

        case 'join_by_username': {
            check_csrf();
            $username = strtolower(trim($_POST['username'] ?? ''));
            $stmt = $pdo->prepare("SELECT * FROM conversations WHERE username = ? AND type IN ('group','channel') LIMIT 1");
            $stmt->execute([$username]);
            $unConv = $stmt->fetch();
            if (!$unConv) json_response(['ok' => false, 'error' => 'not_found'], 404);
            $convId = (int) $unConv['id'];
            $res = join_group_member($pdo, $unConv, $myId, null);
            if ($res['status'] === 'banned') json_response(['ok' => false, 'error' => 'banned', 'message' => 'شما از این گروه مسدود شده‌اید.']);
            if ($res['status'] === 'pending') json_response(['ok' => true, 'pending' => true, 'message' => 'درخواست عضویت شما برای مدیران ارسال شد.']);
            json_response(['ok' => true, 'conversation_id' => $convId]);
        }

        case 'get_admin_log': {
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$convId, $myId]);
            $row = $stmt->fetch();
            if (!$row || !in_array($row['role'], ['admin', 'moderator'], true)) json_response(['ok' => false, 'error' => 'not_allowed'], 403);

            $stmt = $pdo->prepare("SELECT l.action, l.meta, l.created_at, COALESCE(a.full_name,'کاربر حذف‌شده') AS actor_name,
                    COALESCE(t.full_name, NULL) AS target_name
                FROM group_admin_log l LEFT JOIN users a ON a.id = l.actor_id LEFT JOIN users t ON t.id = l.target_id
                WHERE l.conversation_id = ? ORDER BY l.id DESC LIMIT 100");
            $stmt->execute([$convId]);
            $labels = [
                'add_member' => 'اضافه‌کردن عضو', 'remove_member' => 'حذف عضو', 'role_change' => 'تغییر نقش',
                'update_info' => 'ویرایش اطلاعات گروه/کانال', 'pin_message' => 'سنجاق‌کردن پیام', 'unpin_message' => 'برداشتن سنجاق پیام',
                'set_username' => 'تنظیم یوزرنیم', 'unset_username' => 'حذف یوزرنیم', 'regen_invite' => 'ساخت مجدد لینک دعوت',
                'toggle_invite' => 'تغییر وضعیت لینک دعوت', 'toggle_public' => 'تغییر نمایش در دایرکتوری عمومی', 'set_slow_mode' => 'تنظیم حالت آهسته', 'update_settings' => 'تغییر تنظیمات و مجوزها', 'create_link' => 'ساخت لینک دعوت', 'revoke_link' => 'ابطال لینک دعوت', 'restrict' => 'محدودسازی عضو', 'ban_member' => 'مسدودسازی عضو', 'unban_member' => 'رفع مسدودیت', 'transfer_owner' => 'انتقال مالکیت', 'set_title' => 'تعیین عنوان مدیر', 'approve_join' => 'تأیید عضویت', 'decline_join' => 'رد درخواست عضویت',
            ];
            $rows = array_map(function ($r) use ($labels) {
                return [
                    'action' => $r['action'], 'label' => $labels[$r['action']] ?? $r['action'],
                    'actor_name' => $r['actor_name'], 'target_name' => $r['target_name'], 'meta' => $r['meta'],
                    'created_at' => $r['created_at'], 'time' => fmt_bubble_time($r['created_at']),
                ];
            }, $stmt->fetchAll());
            json_response(['ok' => true, 'items' => $rows]);
        }

        case 'forward_message': {
            check_csrf();
            $msgId = (int) ($_POST['message_id'] ?? 0);
            $pc = $pdo->prepare("SELECT c.protected_content, cm.role FROM messages m JOIN conversations c ON c.id = m.conversation_id LEFT JOIN conversation_members cm ON cm.conversation_id = c.id AND cm.user_id = ? WHERE m.id = ? LIMIT 1");
            $pc->execute([$myId, $msgId]);
            $pcr = $pc->fetch();
            if ($pcr && (int) $pcr['protected_content'] === 1 && $pcr['role'] !== 'admin') json_response(['ok' => false, 'error' => 'protected', 'message' => 'ادمین این گروه/کانال فوروارد کردن پیام‌ها را غیرفعال کرده است.'], 403);
            $targetId = (int) ($_POST['target_conversation_id'] ?? 0);

            $stmt = $pdo->prepare("SELECT m.*, COALESCE(u.full_name,'کاربر حذف‌شده') AS sender_name FROM messages m LEFT JOIN users u ON u.id = m.sender_id JOIN conversation_members cm ON cm.conversation_id = m.conversation_id WHERE m.id = ? AND cm.user_id = ? LIMIT 1");
            $stmt->execute([$msgId, $myId]);
            $src = $stmt->fetch();
            if (!$src || (int) $src['is_deleted'] === 1) json_response(['ok' => false, 'error' => 'not_found', 'message' => 'پیام پیدا نشد یا حذف شده است.'], 404);
            if (conv_is_e2e($pdo, (int) $src['conversation_id']) || conv_is_e2e($pdo, $targetId)) json_response(['ok' => false, 'error' => 'e2e_no_forward', 'message' => 'ارسال مجدد از/به چت محرمانه ممکن نیست']);

            $mstmt = $pdo->prepare("SELECT * FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $mstmt->execute([$targetId, $myId]);
            $targetMember = $mstmt->fetch();
            if (!$targetMember) json_response(['ok' => false, 'error' => 'not_a_member', 'message' => 'شما عضو این گفتگو نیستید.'], 403);

            $cinfo = $pdo->prepare("SELECT type, is_saved FROM conversations WHERE id = ? LIMIT 1");
            $cinfo->execute([$targetId]);
            $tconv = $cinfo->fetch();
            if ($tconv && $tconv['type'] === 'channel' && $targetMember['role'] !== 'admin') {
                json_response(['ok' => false, 'error' => 'channel_readonly', 'message' => 'فقط ادمین‌های کانال می‌توانند پیام ارسال کنند.']);
            }
            if ($tconv && $tconv['type'] === 'private' && (int) $tconv['is_saved'] === 0) {
                $ostmt = $pdo->prepare("SELECT user_id FROM conversation_members WHERE conversation_id = ? AND user_id != ? LIMIT 1");
                $ostmt->execute([$targetId, $myId]);
                $otherId = (int) $ostmt->fetchColumn();
                if ($otherId && is_blocked_between($pdo, $myId, $otherId)) {
                    json_response(['ok' => false, 'error' => 'blocked', 'message' => 'ارسال ممکن نیست؛ یکی از طرفین دیگری را مسدود کرده است.']);
                }
            }

            $forwardedFrom = !empty($_POST['hide_sender']) ? null : mb_substr($src['sender_name'], 0, 100);
            $stmt = $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, type, body, file_path, file_name, file_size, thumb_path, duration_seconds, is_round, lat, lng, poll_question, forwarded_from) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $stmt->execute([$targetId, $myId, $src['type'], $src['body'], $src['file_path'], $src['file_name'], $src['file_size'], $src['thumb_path'], $src['duration_seconds'], $src['is_round'], $src['lat'], $src['lng'], $src['poll_question'], $forwardedFrom]);
            $newId = (int) $pdo->lastInsertId();

            if ($src['type'] === 'poll') {
                $optStmt = $pdo->prepare("SELECT option_text, sort_order FROM poll_options WHERE message_id = ? ORDER BY sort_order ASC");
                $optStmt->execute([$msgId]);
                $insOpt = $pdo->prepare("INSERT INTO poll_options (message_id, option_text, sort_order) VALUES (?, ?, ?)");
                foreach ($optStmt->fetchAll() as $opt) {
                    $insOpt->execute([$newId, $opt['option_text'], $opt['sort_order']]);
                }
            }

            $pdo->prepare("UPDATE conversation_members SET is_hidden = 0 WHERE conversation_id = ?")->execute([$targetId]);
            $pdo->prepare("UPDATE conversation_members SET last_read_message_id = ? WHERE conversation_id = ? AND user_id = ?")->execute([$newId, $targetId, $myId]);

            if (empty($_POST['silent'])) {
                try { notify_new_message_push($targetId, $myId, (string) $me['full_name'], (string) $src['type'], $src['body']); } catch (Throwable $e) { /* شکست پوش نباید فوروارد را خراب کند */ }
            }

            json_response(['ok' => true, 'conversation_id' => $targetId]);
        }

        case 'toggle_star': {
            check_csrf();
            $msgId = (int) ($_POST['message_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT m.id FROM messages m JOIN conversation_members cm ON cm.conversation_id = m.conversation_id WHERE m.id = ? AND cm.user_id = ? LIMIT 1");
            $stmt->execute([$msgId, $myId]);
            if (!$stmt->fetch()) json_response(['ok' => false, 'error' => 'not_allowed'], 403);

            $ex = $pdo->prepare("SELECT id FROM starred_messages WHERE user_id = ? AND message_id = ? LIMIT 1");
            $ex->execute([$myId, $msgId]);
            if ($ex->fetch()) {
                $pdo->prepare("DELETE FROM starred_messages WHERE user_id = ? AND message_id = ?")->execute([$myId, $msgId]);
                json_response(['ok' => true, 'starred' => false]);
            }
            $pdo->prepare("INSERT INTO starred_messages (user_id, message_id) VALUES (?,?)")->execute([$myId, $msgId]);
            json_response(['ok' => true, 'starred' => true]);
        }

        case 'get_starred_messages': {
            $stmt = $pdo->prepare("
                SELECT sm.message_id, m.conversation_id, m.type, m.body, m.created_at,
                       COALESCE(u.full_name,'کاربر حذف‌شده') AS sender_name,
                       COALESCE(c.title, '') AS conv_title, c.type AS conv_type, c.is_saved AS conv_is_saved
                FROM starred_messages sm
                JOIN messages m ON m.id = sm.message_id
                LEFT JOIN users u ON u.id = m.sender_id
                JOIN conversations c ON c.id = m.conversation_id
                WHERE sm.user_id = ? AND m.is_deleted = 0
                ORDER BY sm.id DESC LIMIT 200
            ");
            $stmt->execute([$myId]);
            $out = [];
            foreach ($stmt->fetchAll() as $r) {
                $chatName = (int) $r['conv_is_saved'] === 1 ? 'پیام‌های ذخیره‌شده' : ($r['conv_type'] === 'group' ? $r['conv_title'] : null);
                if ($chatName === null) {
                    $ostmt = $pdo->prepare("SELECT u.full_name FROM conversation_members cm JOIN users u ON u.id = cm.user_id WHERE cm.conversation_id = ? AND cm.user_id != ? LIMIT 1");
                    $ostmt->execute([$r['conversation_id'], $myId]);
                    $chatName = $ostmt->fetchColumn() ?: 'گفتگو';
                }
                $out[] = [
                    'message_id' => (int) $r['message_id'],
                    'conversation_id' => (int) $r['conversation_id'],
                    'chat_name' => $chatName,
                    'sender_name' => $r['sender_name'],
                    'snippet' => msg_type_snippet($r['type'], $r['body']),
                    'time' => fmt_list_time($r['created_at']),
                ];
            }
            json_response(['ok' => true, 'starred' => $out]);
        }

        case 'get_my_contacts': {
            $stmt = $pdo->prepare("SELECT u.id, u.username, u.full_name, u.avatar_color, u.avatar_photo, u.avatar_privacy, u.last_seen, u.last_seen_privacy, u.is_verified,
                    ct.custom_name, (ct.id IS NOT NULL) AS saved
                FROM users u
                LEFT JOIN contacts ct ON ct.owner_id = ? AND ct.contact_user_id = u.id
                WHERE u.is_banned = 0 AND u.id <> ? AND (
                    ct.id IS NOT NULL
                    OR u.id IN (
                        SELECT cm2.user_id FROM conversation_members cm1
                        JOIN conversations c ON c.id = cm1.conversation_id AND c.type = 'private' AND c.is_saved = 0
                        JOIN conversation_members cm2 ON cm2.conversation_id = cm1.conversation_id AND cm2.user_id <> cm1.user_id
                        WHERE cm1.user_id = ?
                    )
                )
                ORDER BY COALESCE(NULLIF(ct.custom_name, ''), u.full_name) ASC LIMIT 500");
            $stmt->execute([$myId, $myId, $myId]);
            $users = array_map(function ($u) {
                $hideAvatar = ($u['avatar_privacy'] ?? 'everyone') === 'nobody';
                $hideSeen = ($u['last_seen_privacy'] ?? 'everyone') === 'nobody';
                $online = !$hideSeen && is_online($u['last_seen']);
                $shown = ($u['custom_name'] ?? '') !== '' ? $u['custom_name'] : $u['full_name'];
                return [
                    'id' => (int) $u['id'], 'username' => $u['username'], 'full_name' => $shown, 'real_name' => $u['full_name'],
                    'saved' => (bool) $u['saved'],
                    'avatar_color' => $hideAvatar ? '#999999' : $u['avatar_color'],
                    'avatar_initials' => $hideAvatar ? '؟' : initials_for($shown),
                    'avatar_photo' => $hideAvatar ? null : $u['avatar_photo'],
                    'online' => $online, 'is_verified' => (bool) $u['is_verified'],
                    'status_text' => $hideSeen ? 'آخرین بازدید به‌تازگی' : ($online ? 'آنلاین' : ($u['last_seen'] ? 'بازدید ' . time_ago_fa($u['last_seen']) : '')),
                ];
            }, $stmt->fetchAll());
            json_response(['ok' => true, 'users' => $users]);
        }

        case 'add_contact': {
            check_csrf();
            $now = time();
            $hits = array_values(array_filter((array) ($_SESSION['ac_hits'] ?? []), function ($t) use ($now) { return $t > $now - 600; }));
            if (count($hits) >= 15) json_response(['ok' => false, 'message' => 'تعداد تلاش‌ها زیاد است؛ چند دقیقه بعد دوباره امتحان کنید'], 429);
            $hits[] = $now;
            $_SESSION['ac_hits'] = $hits;

            $rawPhone = strtr((string) ($_POST['phone'] ?? ''), ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
            $phone = normalize_phone($rawPhone);
            if ($phone === false) json_response(['ok' => false, 'message' => 'شمارهٔ موبایل معتبر نیست (مثال: ۰۹۱۲۳۴۵۶۷۸۹)'], 422);
            $name = trim(mb_substr(strip_tags((string) ($_POST['name'] ?? '')), 0, 80));

            $stmt = $pdo->prepare("SELECT id, full_name FROM users WHERE phone = ? AND is_banned = 0 LIMIT 1");
            $stmt->execute([$phone]);
            $target = $stmt->fetch();
            if (!$target) json_response(['ok' => false, 'message' => 'این شماره در یونیک چت ثبت‌نام نکرده است'], 404);
            $targetId = (int) $target['id'];
            if ($targetId === $myId) json_response(['ok' => false, 'message' => 'این شمارهٔ خودتان است'], 422);
            if (is_blocked_between($pdo, $myId, $targetId)) json_response(['ok' => false, 'message' => 'امکان افزودن این کاربر وجود ندارد'], 403);

            $pdo->prepare("INSERT INTO contacts (owner_id, contact_user_id, custom_name) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE custom_name = IF(VALUES(custom_name) IS NULL OR VALUES(custom_name) = '', custom_name, VALUES(custom_name))")
                ->execute([$myId, $targetId, $name !== '' ? $name : null]);
            json_response(['ok' => true, 'user_id' => $targetId, 'name' => $name !== '' ? $name : $target['full_name']]);
        }

        case 'get_referral': {
            $code = referral_code_for($pdo, $myId);
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE referred_by = ? AND is_banned = 0");
            $cnt->execute([$myId]);
            $ls = $pdo->prepare("SELECT id, full_name, username, avatar_color, created_at FROM users WHERE referred_by = ? AND is_banned = 0 ORDER BY id DESC LIMIT 20");
            $ls->execute([$myId]);
            $q = referral_qualified_count($pdo, $myId); $th = referral_threshold();
            json_response(['ok' => true, 'code' => $code, 'count' => (int) $cnt->fetchColumn(), 'qualified' => $q, 'threshold' => $th, 'ambassador' => $q >= $th,
                'invited' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['full_name'], 'username' => $r['username'], 'avatar_color' => $r['avatar_color'], 'joined' => $r['created_at']], $ls->fetchAll())]);
        }

        case 'remove_contact': {
            check_csrf();
            $uid = (int) ($_POST['user_id'] ?? 0);
            $pdo->prepare("DELETE FROM contacts WHERE owner_id = ? AND contact_user_id = ?")->execute([$myId, $uid]);
            json_response(['ok' => true]);
        }

        case 'set_now_playing': {
            check_csrf();
            $title = trim(mb_substr((string) ($_POST['title'] ?? ''), 0, 160));
            $artist = trim(mb_substr((string) ($_POST['artist'] ?? ''), 0, 160));
            $hide = $pdo->prepare("SELECT np_hide FROM users WHERE id = ?"); $hide->execute([$myId]);
            if ($title === '' || (int) $hide->fetchColumn() === 1) {
                $pdo->prepare("DELETE FROM now_playing WHERE user_id = ?")->execute([$myId]);
                json_response(['ok' => true, 'playing' => false]);
            }
            $pdo->prepare("INSERT INTO now_playing (user_id, title, artist, updated_at) VALUES (?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE title = VALUES(title), artist = VALUES(artist), updated_at = NOW()")->execute([$myId, $title, $artist]);
            json_response(['ok' => true, 'playing' => true]);
        }

        case 'get_now_playing': {
            $uid = (int) ($_GET['user_id'] ?? 0);
            if (!$uid) json_response(['ok' => false, 'error' => 'invalid_user'], 400);
            json_response(['ok' => true, 'now_playing' => now_playing_for($pdo, $uid, $myId)]);
        }

        case 'set_np_privacy': {
            check_csrf();
            $hide = !empty($_POST['hide']) ? 1 : 0;
            $pdo->prepare("UPDATE users SET np_hide = ? WHERE id = ?")->execute([$hide, $myId]);
            if ($hide) $pdo->prepare("DELETE FROM now_playing WHERE user_id = ?")->execute([$myId]);
            json_response(['ok' => true, 'np_hide' => (bool) $hide]);
        }

        case 'get_profile_music': {
            $uid = (int) ($_GET['user_id'] ?? 0); if (!$uid) $uid = $myId;
            $blocked = $uid !== $myId && is_blocked_between($pdo, $myId, $uid);
            $res = ['ok' => true, 'music' => $blocked ? [] : profile_music_list($pdo, $uid)];
            if ($uid === $myId) {
                $h = $pdo->prepare("SELECT np_hide FROM users WHERE id = ?"); $h->execute([$myId]);
                $res['np_hide'] = (bool) $h->fetchColumn();
            }
            json_response($res);
        }

        case 'add_profile_music': {
            check_csrf();
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM profile_music WHERE user_id = ?"); $cnt->execute([$myId]);
            if ((int) $cnt->fetchColumn() >= 15) json_response(['ok' => false, 'error' => 'limit', 'message' => 'حداکثر ۱۵ آهنگ'], 400);
            $audioExt = ['mp3', 'm4a', 'wav', 'flac', 'ogg', 'aac', 'opus'];
            $title = trim(mb_substr((string) ($_POST['title'] ?? ''), 0, 160));
            $artist = trim(mb_substr((string) ($_POST['artist'] ?? ''), 0, 160));
            $duration = isset($_POST['duration']) && is_numeric($_POST['duration']) ? max(0, min(86400, (int) $_POST['duration'])) : null;
            $mid = (int) ($_POST['message_id'] ?? 0);
            if ($mid) {
                $q = $pdo->prepare("SELECT m.file_path, m.file_name, m.file_size FROM messages m
                    JOIN conversation_members cm ON cm.conversation_id = m.conversation_id AND cm.user_id = ?
                    WHERE m.id = ? AND m.is_deleted = 0 AND m.type = 'document' LIMIT 1");
                $q->execute([$myId, $mid]);
                $m = $q->fetch();
                if (!$m || !$m['file_path']) json_response(['ok' => false, 'error' => 'not_found'], 404);
                $ext = strtolower(pathinfo((string) $m['file_path'], PATHINFO_EXTENSION));
                if (!in_array($ext, $audioExt, true)) json_response(['ok' => false, 'error' => 'not_audio'], 400);
                $src = UPLOAD_DIR . '/' . basename((string) $m['file_path']);
                if (!is_file($src)) json_response(['ok' => false, 'error' => 'file_missing', 'message' => 'فایل این آهنگ دیگر روی سرور نیست'], 410);
                ensure_upload_dir();
                $safe = bin2hex(random_bytes(12)) . '.' . $ext;
                if (!@copy($src, UPLOAD_DIR . '/' . $safe)) json_response(['ok' => false, 'error' => 'copy_failed'], 500);
                $path = UPLOAD_URL . '/' . $safe; $fname = (string) $m['file_name']; $size = (int) $m['file_size'];
            } else {
                $up = handle_upload('file', $audioExt);
                if (!$up) json_response(['ok' => false, 'error' => 'upload_failed', 'message' => 'فایل صوتی معتبر نیست یا حجمش زیاد است'], 400);
                $path = $up['path']; $fname = (string) $up['name']; $size = (int) $up['size'];
            }
            if ($title === '') $title = trim(mb_substr(preg_replace('/\.[^.]+$/u', '', $fname), 0, 160));
            $next = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM profile_music WHERE user_id = ?"); $next->execute([$myId]);
            $pdo->prepare("INSERT INTO profile_music (user_id, file_path, file_name, title, artist, duration_seconds, file_size, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$myId, $path, mb_substr($fname, 0, 255), $title, $artist, $duration, $size, (int) $next->fetchColumn()]);
            json_response(['ok' => true, 'music' => profile_music_list($pdo, $myId)]);
        }

        case 'remove_profile_music': {
            check_csrf();
            $id = (int) ($_POST['id'] ?? 0);
            $q = $pdo->prepare("SELECT file_path FROM profile_music WHERE id = ? AND user_id = ?"); $q->execute([$id, $myId]);
            $fp = $q->fetchColumn();
            if ($fp === false) json_response(['ok' => false, 'error' => 'not_found'], 404);
            $pdo->prepare("DELETE FROM profile_music WHERE id = ? AND user_id = ?")->execute([$id, $myId]);
            $used = $pdo->prepare("SELECT (SELECT COUNT(*) FROM profile_music WHERE file_path = ?) + (SELECT COUNT(*) FROM messages WHERE file_path = ?)");
            $used->execute([$fp, $fp]);
            if ((int) $used->fetchColumn() === 0) { $f = UPLOAD_DIR . '/' . basename((string) $fp); if (is_file($f)) @unlink($f); }
            json_response(['ok' => true, 'music' => profile_music_list($pdo, $myId)]);
        }

        case 'reorder_profile_music': {
            check_csrf();
            $order = $_POST['order'] ?? [];
            if (!is_array($order)) json_response(['ok' => false, 'error' => 'invalid'], 400);
            $i = 1; $upd = $pdo->prepare("UPDATE profile_music SET sort_order = ? WHERE id = ? AND user_id = ?");
            foreach ($order as $id) { $upd->execute([$i++, (int) $id, $myId]); }
            json_response(['ok' => true, 'music' => profile_music_list($pdo, $myId)]);
        }

        case 'get_call_history': {
            $stmt = $pdo->prepare("SELECT c.id, c.caller_id, c.callee_id, c.type, c.status, c.started_at, c.ended_at, c.created_at,
                    u.id AS uid, u.full_name, u.avatar_color, u.avatar_photo, u.avatar_privacy, u.is_verified
                FROM calls c
                JOIN users u ON u.id = IF(c.caller_id = ?, c.callee_id, c.caller_id)
                WHERE (c.caller_id = ? OR c.callee_id = ?) AND c.status <> 'ringing' AND c.status <> 'active'
                ORDER BY c.id DESC LIMIT 80");
            $stmt->execute([$myId, $myId, $myId]);
            $calls = [];
            foreach ($stmt->fetchAll() as $r) {
                $out = (int) $r['caller_id'] === $myId;
                $hideAvatar = ($r['avatar_privacy'] ?? 'everyone') === 'nobody';
                $dur = ($r['started_at'] && $r['ended_at']) ? max(0, strtotime($r['ended_at']) - strtotime($r['started_at'])) : 0;
                $calls[] = [
                    'id' => (int) $r['id'], 'user_id' => (int) $r['uid'], 'full_name' => $r['full_name'],
                    'avatar_color' => $hideAvatar ? '#999999' : $r['avatar_color'],
                    'avatar_initials' => $hideAvatar ? '؟' : initials_for($r['full_name']),
                    'avatar_photo' => $hideAvatar ? null : $r['avatar_photo'],
                    'is_verified' => (bool) $r['is_verified'],
                    'direction' => $out ? 'out' : 'in', 'type' => $r['type'], 'status' => $r['status'],
                    'missed' => !$out && in_array($r['status'], ['missed', 'cancelled'], true),
                    'duration' => $dur, 'time' => fmt_list_time($r['created_at']),
                ];
            }
            json_response(['ok' => true, 'calls' => $calls]);
        }

        case 'get_shared_media': {
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            $otherUid = (int) ($_GET['user_id'] ?? 0);
            if (!$convId && $otherUid) {
                $stmt = $pdo->prepare("SELECT cm1.conversation_id FROM conversation_members cm1
                    JOIN conversation_members cm2 ON cm1.conversation_id = cm2.conversation_id
                    JOIN conversations c ON c.id = cm1.conversation_id
                    WHERE cm1.user_id = ? AND cm2.user_id = ? AND c.type = 'private' AND c.is_saved = 0 LIMIT 1");
                $stmt->execute([$myId, $otherUid]);
                $convId = (int) $stmt->fetchColumn();
                if (!$convId) json_response(['ok' => true, 'counts' => ['media' => 0, 'files' => 0, 'voice' => 0, 'links' => 0], 'items' => []]);
            }
            if (!$convId) json_response(['ok' => false, 'error' => 'missing_conversation_id'], 400);
            $stmt = $pdo->prepare("SELECT 1 FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$convId, $myId]);
            if (!$stmt->fetch()) json_response(['ok' => false, 'error' => 'not_a_member'], 403);

            $kinds = [
                'media' => "type IN ('image','video','gif') AND file_path IS NOT NULL AND (is_round = 0 OR is_round IS NULL)",
                'files' => "type = 'document' AND file_path IS NOT NULL AND LOWER(file_name) NOT REGEXP '\\\\.(mp3|m4a|wav|flac|ogg|aac|opus)$'",
                'music' => "type = 'document' AND file_path IS NOT NULL AND LOWER(file_name) REGEXP '\\\\.(mp3|m4a|wav|flac|ogg|aac|opus)$'",
                'voice' => "type = 'voice' AND file_path IS NOT NULL",
                'links' => "type = 'text' AND body LIKE '%://%' AND body NOT LIKE 'e2e%'",
            ];
            $base = "conversation_id = ? AND is_deleted = 0 AND is_scheduled = 0";
            $counts = [];
            foreach ($kinds as $k => $cond) {
                $c = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE $base AND $cond");
                $c->execute([$convId]);
                $counts[$k] = (int) $c->fetchColumn();
            }
            $kind = (string) ($_GET['kind'] ?? 'media');
            if (!isset($kinds[$kind])) json_response(['ok' => true, 'counts' => $counts, 'items' => []]);
            $beforeId = (int) ($_GET['before_id'] ?? 0);
            $limit = 60;
            $sql = "SELECT id, type, body, file_path, file_name, file_size, thumb_path, duration_seconds, created_at FROM messages WHERE $base AND {$kinds[$kind]}";
            $args = [$convId];
            if ($beforeId > 0) { $sql .= " AND id < ?"; $args[] = $beforeId; }
            $sql .= " ORDER BY id DESC LIMIT " . ($limit + 1);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($args);
            $rows = $stmt->fetchAll();
            $more = count($rows) > $limit;
            if ($more) array_pop($rows);
            $items = [];
            foreach ($rows as $r) {
                $it = ['id' => (int) $r['id'], 'type' => $r['type'], 'created_at' => $r['created_at'], 'date' => fmt_list_time($r['created_at'])];
                if ($kind === 'links') {
                    if (!preg_match_all('~https?://[^\s<>"\']+~iu', (string) $r['body'], $mm)) continue;
                    $it['urls'] = array_slice(array_values(array_unique($mm[0])), 0, 3);
                    $it['snippet'] = mb_substr((string) $r['body'], 0, 140);
                } else {
                    $it['file_path'] = $r['file_path']; $it['file_name'] = $r['file_name'];
                    $it['file_size'] = $r['file_size'] !== null ? (int) $r['file_size'] : null;
                    $it['thumb_path'] = $r['thumb_path'];
                    $it['duration_seconds'] = $r['duration_seconds'] !== null ? (int) $r['duration_seconds'] : null;
                }
                $items[] = $it;
            }
            json_response(['ok' => true, 'counts' => $counts, 'items' => $items, 'more' => $more, 'conversation_id' => $convId]);
        }

        case 'search_messages': {
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            $q = trim($_GET['q'] ?? '');
            if (!$convId || mb_strlen($q) < 1) json_response(['ok' => true, 'results' => []]);
            $stmt = $pdo->prepare("SELECT * FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$convId, $myId]);
            if (!$stmt->fetch()) json_response(['ok' => false, 'error' => 'not_a_member'], 403);

            $like = '%' . like_escape($q) . '%';
            $stmt = $pdo->prepare("SELECT id, body, created_at FROM messages WHERE conversation_id = ? AND type = 'text' AND is_deleted = 0 AND body LIKE ? ESCAPE '\\\\' ORDER BY id DESC LIMIT 50");
            $stmt->execute([$convId, $like]);
            $results = array_map(function ($r) {
                return ['id' => (int) $r['id'], 'snippet' => mb_substr($r['body'], 0, 120), 'time' => fmt_list_time($r['created_at'])];
            }, $stmt->fetchAll());
            json_response(['ok' => true, 'results' => $results]);
        }

        case 'rt_config': {
            if (!rt_enabled()) json_response(['ok' => true, 'enabled' => false]);
            json_response(['ok' => true, 'enabled' => true, 'url' => setting('rt_ws_url', ''), 'token' => rt_make_token((int) $me['id'])]);
        }

        case 'upload_chunk': {
            check_csrf();
            $uid = (string) ($_POST['upload_id'] ?? '');
            $idx = (int) ($_POST['index'] ?? -1);
            $total = (int) ($_POST['total'] ?? 0);
            $dir = chunk_dir($myId, $uid);
            if (!$dir || $idx < 0 || $total < 1 || $idx >= $total || $total > 70) json_response(['ok' => false, 'message' => 'درخواست نامعتبر'], 422);
            if (empty($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK || $_FILES['chunk']['size'] > 2 * 1024 * 1024) json_response(['ok' => false, 'message' => 'تکه‌ی فایل نامعتبر است'], 422);
            if (!is_dir($dir)) {
                if (count(glob(chunk_base_dir() . '/' . $myId . '_*', GLOB_ONLYDIR) ?: []) >= 5) json_response(['ok' => false, 'message' => 'آپلودهای هم‌زمان زیاد است'], 429);
                @mkdir($dir, 0700, true);
            }
            if (!move_uploaded_file($_FILES['chunk']['tmp_name'], $dir . '/' . $idx)) json_response(['ok' => false, 'message' => 'ذخیره‌ی تکه ناموفق بود'], 500);
            json_response(['ok' => true]);
        }

        case 'search_messages_global': {
            $q = trim($_GET['q'] ?? '');
            if (mb_strlen($q) < 2 || mb_strlen($q) > 100) json_response(['ok' => true, 'results' => []]);
            if (!throttle_run('gsearch_' . $myId, 1)) json_response(['ok' => true, 'results' => [], 'retry' => true]);
            $ft = search_fts_ready($pdo) ? search_boolean_query($pdo, $q) : null;
            if ($ft !== null) {
                $stmt = $pdo->prepare("SELECT m.id, m.conversation_id, m.body, m.created_at
                    FROM messages m
                    WHERE MATCH(m.body) AGAINST (? IN BOOLEAN MODE)
                      AND m.type = 'text' AND m.is_deleted = 0 AND m.is_scheduled = 0
                      AND EXISTS (SELECT 1 FROM conversation_members cm WHERE cm.conversation_id = m.conversation_id AND cm.user_id = ?)
                      AND m.id NOT IN (SELECT message_id FROM message_hidden_for_me WHERE user_id = ?)
                    ORDER BY m.id DESC LIMIT 25");
                $stmt->execute([$ft, $myId, $myId]);
            } else {
                $like = '%' . like_escape($q) . '%';
                $stmt = $pdo->prepare("SELECT m.id, m.conversation_id, m.body, m.created_at
                    FROM conversation_members cm
                    JOIN messages m ON m.conversation_id = cm.conversation_id
                    WHERE cm.user_id = ? AND m.type = 'text' AND m.is_deleted = 0 AND m.is_scheduled = 0
                      AND m.body LIKE ? ESCAPE '\\\\'
                      AND m.id NOT IN (SELECT message_id FROM message_hidden_for_me WHERE user_id = ?)
                    ORDER BY m.id DESC LIMIT 25");
                $stmt->execute([$myId, $like, $myId]);
            }
            $rows = $stmt->fetchAll();
            if (mb_substr($q, 0, 1) === '#') {
                $rows = array_values(array_filter($rows, function ($r) use ($q) { return mb_stripos((string) $r['body'], $q) !== false; }));
            }
            $results = array_map(function ($r) use ($q) {
                $body = (string) $r['body'];
                $pos = mb_stripos($body, $q);
                $start = max(0, ($pos === false ? 0 : $pos) - 30);
                return ['id' => (int) $r['id'], 'conversation_id' => (int) $r['conversation_id'],
                        'snippet' => ($start > 0 ? '…' : '') . mb_substr($body, $start, 110), 'time' => fmt_list_time($r['created_at'])];
            }, $rows);
            json_response(['ok' => true, 'results' => $results]);
        }

        case 'set_typing': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $pdo->prepare("UPDATE conversation_members SET typing_until = DATE_ADD(NOW(), INTERVAL 4 SECOND) WHERE conversation_id = ? AND user_id = ?")->execute([$convId, $myId]);
            json_response(['ok' => true]);
        }

        case 'search_users': {
            $q = trim($_GET['q'] ?? '');
            if (mb_strlen($q) < 1) json_response(['ok' => true, 'users' => []]);
            $qUsername = ltrim($q, '@');
            $qPhoneNormalized = normalize_phone($q);
            $like = '%' . like_escape($q) . '%';
            $likeUsernameEsc = like_escape($qUsername);
            $likeUsername = '%' . $likeUsernameEsc . '%';
            $likePhone = $qPhoneNormalized !== false ? '%' . like_escape($qPhoneNormalized) . '%' : $like;
            $stmt = $pdo->prepare("
                SELECT id, username, full_name, avatar_color, avatar_photo, avatar_privacy, last_seen, last_seen_privacy, is_verified
                FROM users
                WHERE id != ? AND is_banned = 0
                  AND (full_name LIKE ? ESCAPE '\\\\' OR phone LIKE ? ESCAPE '\\\\' OR username LIKE ? ESCAPE '\\\\' OR username = ?)
                ORDER BY (username = ?) DESC, (username LIKE ? ESCAPE '\\\\') DESC, full_name ASC
                LIMIT 25
            ");
            $stmt->execute([$myId, $like, $likePhone, $likeUsername, $qUsername, $qUsername, $likeUsernameEsc . '%']);
            $users = array_map(function ($u) {
                $hideAvatar = ($u['avatar_privacy'] ?? 'everyone') === 'nobody';
                return [
                    'id' => (int) $u['id'], 'username' => $u['username'], 'full_name' => $u['full_name'], 'avatar_color' => $hideAvatar ? '#999999' : $u['avatar_color'],
                    'avatar_initials' => $hideAvatar ? '؟' : initials_for($u['full_name']), 'avatar_photo' => $hideAvatar ? null : $u['avatar_photo'],
                    'online' => (($u['last_seen_privacy'] ?? 'everyone') !== 'nobody') && is_online($u['last_seen']),
                    'is_verified' => (bool) $u['is_verified'],
                ];
            }, $stmt->fetchAll());
            json_response(['ok' => true, 'users' => $users]);
        }

        case 'get_user_by_username': {
            $uname = ltrim(trim($_GET['username'] ?? ''), '@');
            if ($uname === '') json_response(['ok' => false, 'error' => 'missing_username']);
            $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? AND is_banned = 0 LIMIT 1");
            $stmt->execute([$uname]);
            $row = $stmt->fetch();
            if (!$row) json_response(['ok' => false, 'error' => 'not_found', 'message' => 'کاربری با این نام کاربری یافت نشد']);
            json_response(['ok' => true, 'user_id' => (int) $row['id']]);
        }

        case 'get_public_profile': {
            $targetId = (int) ($_GET['user_id'] ?? 0);
            if (!$targetId) json_response(['ok' => false, 'error' => 'invalid_user'], 400);
            $stmt = $pdo->prepare("SELECT id, full_name, username, bio, avatar_color, avatar_photo, is_verified, last_seen, last_seen_privacy, avatar_privacy FROM users WHERE id = ? AND is_banned = 0 LIMIT 1");
            $stmt->execute([$targetId]);
            $u = $stmt->fetch();
            if (!$u) json_response(['ok' => false, 'error' => 'user_not_found'], 404);

            $hideAvatar = ($u['avatar_privacy'] ?? 'everyone') === 'nobody' && $targetId !== $myId;
            $hideLastSeen = ($u['last_seen_privacy'] ?? 'everyone') === 'nobody' && $targetId !== $myId;
            $isBlocked = $targetId !== $myId && is_blocked_between($pdo, $myId, $targetId);
            $online = !$hideLastSeen && is_online($u['last_seen']);

            $stmt = $pdo->prepare("
                SELECT cm1.conversation_id FROM conversation_members cm1
                JOIN conversation_members cm2 ON cm1.conversation_id = cm2.conversation_id
                JOIN conversations c ON c.id = cm1.conversation_id
                WHERE cm1.user_id = ? AND cm2.user_id = ? AND c.type = 'private' AND c.is_saved = 0
                LIMIT 1
            ");
            $stmt->execute([$myId, $targetId]);
            $existingConv = $stmt->fetchColumn();

            json_response([
                'ok' => true,
                'id' => (int) $u['id'],
                'full_name' => $u['full_name'],
                'username' => $u['username'],
                'bio' => $u['bio'],
                'avatar_color' => $hideAvatar ? '#999999' : $u['avatar_color'],
                'avatar_initials' => $hideAvatar ? '؟' : initials_for($u['full_name']),
                'avatar_photo' => $hideAvatar ? null : $u['avatar_photo'],
                'is_verified' => (bool) $u['is_verified'],
                'ambassador' => referral_qualified_count($pdo, $targetId) >= referral_threshold(),
                'online' => $online,
                'status_text' => $hideLastSeen ? '' : ($online ? 'آنلاین' : ($u['last_seen'] ? 'بازدید ' . time_ago_fa($u['last_seen']) : '')),
                'is_blocked' => $isBlocked,
                'is_me' => $targetId === $myId,
                'is_bot' => (function() use ($pdo, $targetId) { if (setting('bots_tbl', '0') !== '1') return false; $bq = $pdo->prepare('SELECT 1 FROM bots WHERE user_id = ?'); $bq->execute([$targetId]); return (bool) $bq->fetchColumn(); })(),
                'conversation_id' => $existingConv ? (int) $existingConv : null,
                'music' => $isBlocked ? [] : profile_music_list($pdo, $targetId),
                'now_playing' => now_playing_for($pdo, $targetId, $myId),
            ]);
        }

        case 'start_private': {
            check_csrf();
            $targetId = (int) ($_POST['user_id'] ?? 0);
            if (!$targetId || $targetId === $myId) json_response(['ok' => false, 'error' => 'invalid_user'], 400);
            $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND is_banned = 0 LIMIT 1");
            $stmt->execute([$targetId]);
            if (!$stmt->fetch()) json_response(['ok' => false, 'error' => 'user_not_found'], 404);
            if (is_blocked_between($pdo, $myId, $targetId)) {
                json_response(['ok' => false, 'error' => 'blocked', 'message' => 'شروع گفتگو ممکن نیست؛ یکی از طرفین دیگری را مسدود کرده است.']);
            }

            $stmt = $pdo->prepare("
                SELECT cm1.conversation_id FROM conversation_members cm1
                JOIN conversation_members cm2 ON cm1.conversation_id = cm2.conversation_id
                JOIN conversations c ON c.id = cm1.conversation_id
                WHERE cm1.user_id = ? AND cm2.user_id = ? AND c.type = 'private' AND c.is_saved = 0
                LIMIT 1
            ");
            $stmt->execute([$myId, $targetId]);
            $existing = $stmt->fetchColumn();

            if ($existing) {
                $pdo->prepare("UPDATE conversation_members SET is_hidden = 0 WHERE conversation_id = ? AND user_id = ?")->execute([$existing, $myId]);
                json_response(['ok' => true, 'conversation_id' => (int) $existing]);
            }

            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO conversations (type, is_saved, created_by) VALUES ('private', 0, ?)");
            $stmt->execute([$myId]);
            $convId = (int) $pdo->lastInsertId();
            $stmt = $pdo->prepare("INSERT INTO conversation_members (conversation_id, user_id) VALUES (?,?), (?,?)");
            $stmt->execute([$convId, $myId, $convId, $targetId]);
            $pdo->commit();

            json_response(['ok' => true, 'conversation_id' => $convId]);
        }

        case 'create_group': {
            check_csrf();
            $title = trim($_POST['title'] ?? '');
            $isChannel = ($_POST['is_channel'] ?? '0') === '1';
            $memberIds = $_POST['member_ids'] ?? [];
            if (!is_array($memberIds)) $memberIds = [];
            $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
            $memberIds = array_values(array_filter($memberIds, fn($id) => $id > 0 && $id !== $myId));
            if ($memberIds) {
                $phm = implode(',', array_fill(0, count($memberIds), '?'));
                $okq = $pdo->prepare("SELECT id FROM users WHERE id IN ($phm) AND allow_group_add = 'everyone'");
                $okq->execute($memberIds);
                $okIds = array_map('intval', $okq->fetchAll(PDO::FETCH_COLUMN));
                $memberIds = array_values(array_intersect($memberIds, $okIds));
            }

            if ($title === '') json_response(['ok' => false, 'error' => 'missing_title', 'message' => $isChannel ? 'نام کانال را وارد کنید' : 'نام گروه را وارد کنید']);
            if (!$isChannel && count($memberIds) < 1) json_response(['ok' => false, 'error' => 'need_members', 'message' => 'حداقل یک عضو دیگر انتخاب کنید']);
            if (count($memberIds) > 100) $memberIds = array_slice($memberIds, 0, 100);

            $colors = ['#e05c5c', '#4aa3f0', '#43b581', '#f0a13f', '#9b6ee6', '#e6668f', '#3fb6b6', '#c98a4b', '#6f8ce0'];
            $color = $colors[array_rand($colors)];
            $convType = $isChannel ? 'channel' : 'group';

            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO conversations (type, is_saved, title, avatar_color, created_by) VALUES (?, 0, ?, ?, ?)");
            $stmt->execute([$convType, mb_substr($title, 0, 80), $color, $myId]);
            $convId = (int) $pdo->lastInsertId();

            $ins = $pdo->prepare("INSERT IGNORE INTO conversation_members (conversation_id, user_id, role) VALUES (?,?,?)");
            $ins->execute([$convId, $myId, 'admin']);
            $chk = $pdo->prepare("SELECT id FROM users WHERE id = ? AND is_banned = 0 LIMIT 1");
            $addedMemberIds = [];
            foreach ($memberIds as $mid) {
                $chk->execute([$mid]);
                if ($chk->fetch()) { $ins->execute([$convId, $mid, 'member']); $addedMemberIds[] = $mid; }
            }
            $pdo->commit();

            foreach ($addedMemberIds as $mid) {
                $noun = $isChannel ? 'کانال' : 'گروه';
                create_notification($mid, 'group_added', 'به ' . $noun . ' اضافه شدید', $me['full_name'] . ' شما را به ' . $noun . ' «' . mb_substr($title, 0, 60) . '» اضافه کرد', $convId, $myId);
                try {
                    notify_user_push($mid, [
                        'title' => 'به ' . $noun . ' «' . mb_substr($title, 0, 40) . '» اضافه شدید',
                        'body' => $me['full_name'] . ' شما را اضافه کرد',
                        'url' => 'index.php?conv=' . $convId,
                        'tag' => 'group-added-' . $convId,
                        'convId' => $convId,
                    ]);
                } catch (\Throwable $e) { /* خطای پوش نباید مانع ساخت گروه/کانال شود */ }
            }

            json_response(['ok' => true, 'conversation_id' => $convId]);
        }

        case 'clear_history': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $mstmt = $pdo->prepare("SELECT id FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $mstmt->execute([$convId, $myId]);
            if (!$mstmt->fetch()) json_response(['ok' => false, 'error' => 'not_a_member'], 403);
            $cs = $pdo->prepare("SELECT type FROM conversations WHERE id = ? LIMIT 1");
            $cs->execute([$convId]);
            if ($cs->fetchColumn() !== 'private') json_response(['ok' => false, 'error' => 'private_only'], 400);
            $pdo->prepare("INSERT IGNORE INTO message_hidden_for_me (message_id, user_id) SELECT id, ? FROM messages WHERE conversation_id = ?")->execute([$myId, $convId]);
            json_response(['ok' => true]);
        }

        case 'toggle_block': {
            check_csrf();
            $targetId = (int) ($_POST['user_id'] ?? 0);
            if (!$targetId || $targetId === $myId) json_response(['ok' => false, 'error' => 'invalid_user'], 400);
            $ex = $pdo->prepare("SELECT id FROM blocks WHERE blocker_id = ? AND blocked_id = ? LIMIT 1");
            $ex->execute([$myId, $targetId]);
            if ($ex->fetch()) {
                $pdo->prepare("DELETE FROM blocks WHERE blocker_id = ? AND blocked_id = ?")->execute([$myId, $targetId]);
                json_response(['ok' => true, 'blocked' => false]);
            }
            $pdo->prepare("INSERT IGNORE INTO blocks (blocker_id, blocked_id) VALUES (?,?)")->execute([$myId, $targetId]);
            json_response(['ok' => true, 'blocked' => true]);
        }

        case 'get_blocked_users': {
            $stmt = $pdo->prepare("
                SELECT u.id, u.full_name, u.avatar_color, u.avatar_photo, u.is_verified
                FROM blocks b JOIN users u ON u.id = b.blocked_id
                WHERE b.blocker_id = ? ORDER BY b.created_at DESC
            ");
            $stmt->execute([$myId]);
            $users = array_map(function ($u) {
                return ['id' => (int) $u['id'], 'full_name' => $u['full_name'], 'avatar_color' => $u['avatar_color'],
                    'avatar_initials' => initials_for($u['full_name']), 'avatar_photo' => $u['avatar_photo'], 'is_verified' => (bool) $u['is_verified']];
            }, $stmt->fetchAll());
            json_response(['ok' => true, 'users' => $users]);
        }

        case 'push_vapid_key': {
            try {
                $keys = ensure_vapid_keys();
                json_response(['ok' => true, 'public_key' => $keys['public']]);
            } catch (\Throwable $e) {
                json_response(['ok' => false, 'error' => 'vapid_unavailable', 'message' => $e->getMessage()]);
            }
        }

        case 'push_subscribe': {
            check_csrf();
            $endpoint = trim($_POST['endpoint'] ?? '');
            $p256dh = trim($_POST['p256dh'] ?? '');
            $auth = trim($_POST['auth'] ?? '');
            if ($endpoint === '' || $p256dh === '' || $auth === '') {
                json_response(['ok' => false, 'error' => 'invalid', 'message' => 'اطلاعات سابسکریپشن ناقص است.']);
            }
            if (!push_endpoint_syntax_ok($endpoint) || strlen($p256dh) > 200 || strlen($auth) > 100) {
                json_response(['ok' => false, 'error' => 'invalid_endpoint', 'message' => 'آدرس اعلان نامعتبر است.'], 422);
            }
            $ex = $pdo->prepare("SELECT user_id, p256dh, auth FROM push_subscriptions WHERE endpoint = ? LIMIT 1");
            $ex->execute([$endpoint]);
            $old = $ex->fetch();
            if ($old && (int) $old['user_id'] !== $myId
                && !(hash_equals((string) $old['p256dh'], $p256dh) && hash_equals((string) $old['auth'], $auth))) {
                json_response(['ok' => false, 'error' => 'endpoint_in_use', 'message' => 'این دستگاه برای حساب دیگری ثبت شده است.'], 409);
            }
            $stmt = $pdo->prepare("INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth)");
            $stmt->execute([$myId, $endpoint, $p256dh, $auth]);
            json_response(['ok' => true]);
        }

        case 'push_unsubscribe': {
            check_csrf();
            $endpoint = trim($_POST['endpoint'] ?? '');
            if ($endpoint !== '') {
                $pdo->prepare("DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint = ?")->execute([$myId, $endpoint]);
            }
            json_response(['ok' => true]);
        }

        case 'push_test': {
            check_csrf();
            try {
                notify_user_push($myId, [
                    'title' => setting('site_name', 'یونیک چت'),
                    'body' => 'اعلان‌های این دستگاه با موفقیت فعال شد ✅',
                    'url' => 'index.php',
                    'tag' => 'test',
                ]);
                json_response(['ok' => true]);
            } catch (\Throwable $e) {
                json_response(['ok' => false, 'error' => 'send_failed', 'message' => $e->getMessage()]);
            }
        }

        case 'get_notifications': {
            $stmt = $pdo->prepare("
                SELECT n.id, n.type, n.title, n.body, n.conversation_id, n.is_read, n.created_at,
                    u.full_name AS actor_name, u.avatar_color AS actor_avatar_color, u.avatar_photo AS actor_avatar_photo
                FROM notifications n
                LEFT JOIN users u ON u.id = n.actor_id
                WHERE n.user_id = ?
                ORDER BY n.id DESC LIMIT 60
            ");
            $stmt->execute([$myId]);
            $items = array_map(function ($n) {
                return [
                    'id' => (int) $n['id'], 'type' => $n['type'], 'title' => $n['title'], 'body' => $n['body'],
                    'conversation_id' => $n['conversation_id'] ? (int) $n['conversation_id'] : null,
                    'is_read' => (bool) $n['is_read'], 'time_ago' => time_ago_fa($n['created_at']),
                    'actor_name' => $n['actor_name'], 'actor_avatar_color' => $n['actor_avatar_color'], 'actor_avatar_photo' => $n['actor_avatar_photo'],
                ];
            }, $stmt->fetchAll());

            $unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
            $unreadStmt->execute([$myId]);

            json_response(['ok' => true, 'notifications' => $items, 'unread_count' => (int) $unreadStmt->fetchColumn()]);
        }

        case 'unread_notifications_count': {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
            $stmt->execute([$myId]);
            json_response(['ok' => true, 'unread_count' => (int) $stmt->fetchColumn()]);
        }

        case 'mark_notifications_read': {
            check_csrf();
            $notifId = (int) ($_POST['notification_id'] ?? 0);
            if ($notifId > 0) {
                $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?")->execute([$notifId, $myId]);
            } else {
                $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0")->execute([$myId]);
            }
            json_response(['ok' => true]);
        }

        case 'add_group_members': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $memberIds = $_POST['member_ids'] ?? [];
            if (!is_array($memberIds)) $memberIds = [];
            $memberIds = array_values(array_unique(array_map('intval', $memberIds)));

            $stmt = $pdo->prepare("SELECT type FROM conversations WHERE id = ? LIMIT 1");
            $stmt->execute([$convId]);
            $convType = $stmt->fetchColumn();
            if (!in_array($convType, ['group', 'channel'], true) || !has_group_permission($pdo, $convId, $myId, 'add_members')) {
                json_response(['ok' => false, 'error' => 'not_allowed', 'message' => 'شما اجازه افزودن عضو را ندارید'], 403);
            }

            $ins = $pdo->prepare("INSERT IGNORE INTO conversation_members (conversation_id, user_id, role) VALUES (?,?,'member')");
            $chk = $pdo->prepare("SELECT id FROM users WHERE id = ? AND is_banned = 0 AND allow_group_add = 'everyone' LIMIT 1");
            $titleStmt = $pdo->prepare("SELECT title FROM conversations WHERE id = ? LIMIT 1");
            $titleStmt->execute([$convId]);
            $groupTitle = (string) $titleStmt->fetchColumn();
            $added = 0;
            foreach ($memberIds as $mid) {
                if ($mid <= 0) continue;
                $chk->execute([$mid]);
                if ($chk->fetch()) {
                    $ins->execute([$convId, $mid]);
                    $added++;
                    log_admin_action($pdo, $convId, $myId, 'add_member', $mid);
                    create_notification($mid, 'group_added', 'به گروه اضافه شدید', $me['full_name'] . ' شما را به گروه «' . mb_substr($groupTitle, 0, 60) . '» اضافه کرد', $convId, $myId);
                    try {
                        notify_user_push($mid, [
                            'title' => 'به گروه «' . mb_substr($groupTitle, 0, 40) . '» اضافه شدید',
                            'body' => $me['full_name'] . ' شما را اضافه کرد',
                            'url' => 'index.php?conv=' . $convId,
                            'tag' => 'group-added-' . $convId,
                            'convId' => $convId,
                        ]);
                    } catch (\Throwable $e) { /* خطای پوش نباید مانع افزودن عضو شود */ }
                }
            }
            json_response(['ok' => true, 'added' => $added]);
        }

        case 'remove_group_member': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$convId, $myId]);
            $mine = $stmt->fetch();
            if (!$mine || $mine['role'] !== 'admin') json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            if ($targetId === $myId) json_response(['ok' => false, 'error' => 'cannot_remove_self']);
            $own = $pdo->prepare("SELECT created_by FROM conversations WHERE id = ? LIMIT 1"); $own->execute([$convId]);
            if ((int) $own->fetchColumn() === $targetId) json_response(['ok' => false, 'error' => 'owner', 'message' => 'مالک را نمی‌توان حذف کرد'], 403);
            $pdo->prepare("DELETE FROM conversation_members WHERE conversation_id = ? AND user_id = ?")->execute([$convId, $targetId]);
            log_admin_action($pdo, $convId, $myId, 'remove_member', $targetId);
            json_response(['ok' => true]);
        }

        case 'update_member_role': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $requestedRole = $_POST['role'] ?? '';
            $newRole = in_array($requestedRole, ['admin', 'moderator'], true) ? $requestedRole : 'member';
            $own = $pdo->prepare("SELECT created_by FROM conversations WHERE id = ? LIMIT 1"); $own->execute([$convId]);
            $ownerId = (int) $own->fetchColumn();
            if ($ownerId === $targetId && $ownerId !== $myId) json_response(['ok' => false, 'error' => 'owner', 'message' => 'نقش مالک قابل تغییر نیست'], 403);
            if ($ownerId === $targetId && $newRole !== 'admin') json_response(['ok' => false, 'error' => 'owner', 'message' => 'مالک باید ادمین بماند؛ ابتدا مالکیت را منتقل کنید'], 403);
            $stmt = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$convId, $myId]);
            $mine = $stmt->fetch();
            if (!$mine || $mine['role'] !== 'admin') json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            if ($newRole !== 'admin') {
                $tstmt = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
                $tstmt->execute([$convId, $targetId]);
                $targetCurrentRole = $tstmt->fetchColumn();
                if ($targetCurrentRole === 'admin') {
                    $cstmt = $pdo->prepare("SELECT COUNT(*) FROM conversation_members WHERE conversation_id = ? AND role = 'admin'");
                    $cstmt->execute([$convId]);
                    $adminCount = (int) $cstmt->fetchColumn();
                    if ($adminCount <= 1) {
                        json_response(['ok' => false, 'error' => 'last_admin', 'message' => 'باید حداقل یک ادمین در گروه/کانال باقی بماند.']);
                    }
                }
            }
            if ($newRole === 'moderator') {
                $permAdd = ($_POST['perm_add_members'] ?? '0') === '1' ? 1 : 0;
                $permPin = ($_POST['perm_pin'] ?? '0') === '1' ? 1 : 0;
                $permDelete = ($_POST['perm_delete_others'] ?? '0') === '1' ? 1 : 0;
                $permEdit = ($_POST['perm_edit_info'] ?? '0') === '1' ? 1 : 0;
                $pdo->prepare("UPDATE conversation_members SET role = ?, perm_add_members = ?, perm_pin = ?, perm_delete_others = ?, perm_edit_info = ? WHERE conversation_id = ? AND user_id = ?")
                    ->execute([$newRole, $permAdd, $permPin, $permDelete, $permEdit, $convId, $targetId]);
            } else {
                $pdo->prepare("UPDATE conversation_members SET role = ?, perm_add_members = 0, perm_pin = 0, perm_delete_others = 0, perm_edit_info = 0 WHERE conversation_id = ? AND user_id = ?")
                    ->execute([$newRole, $convId, $targetId]);
            }
            log_admin_action($pdo, $convId, $myId, 'role_change', $targetId, $newRole);
            json_response(['ok' => true, 'role' => $newRole]);
        }

        case 'update_group_info': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $title = trim($_POST['title'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $stmt = $pdo->prepare("SELECT type FROM conversations WHERE id = ? LIMIT 1");
            $stmt->execute([$convId]);
            $convType = $stmt->fetchColumn();
            if (!in_array($convType, ['group', 'channel'], true) || !has_group_permission($pdo, $convId, $myId, 'edit_info')) json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            if ($title === '') json_response(['ok' => false, 'error' => 'missing_title']);
            $pdo->prepare("UPDATE conversations SET title = ?, description = ? WHERE id = ?")
                ->execute([mb_substr($title, 0, 80), mb_substr($description, 0, 300), $convId]);
            log_admin_action($pdo, $convId, $myId, 'update_info');
            json_response(['ok' => true]);
        }

        case 'toggle_pin':
        case 'toggle_archive':
        case 'toggle_mute':
        case 'hide_conversation':
        case 'mark_unread': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $mstmt = $pdo->prepare("SELECT * FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $mstmt->execute([$convId, $myId]);
            $member = $mstmt->fetch();
            if (!$member) json_response(['ok' => false, 'error' => 'not_a_member'], 403);

            if ($action === 'toggle_pin') {
                $pdo->prepare("UPDATE conversation_members SET is_pinned = ? WHERE id = ?")->execute([$member['is_pinned'] ? 0 : 1, $member['id']]);
            } elseif ($action === 'toggle_archive') {
                $pdo->prepare("UPDATE conversation_members SET is_archived = ? WHERE id = ?")->execute([!empty($member['is_archived']) ? 0 : 1, $member['id']]);
            } elseif ($action === 'toggle_mute') {
                $pdo->prepare("UPDATE conversation_members SET is_muted = ? WHERE id = ?")->execute([$member['is_muted'] ? 0 : 1, $member['id']]);
            } elseif ($action === 'hide_conversation') {
                $pdo->prepare("UPDATE conversation_members SET is_hidden = 1 WHERE id = ?")->execute([$member['id']]);
            } else {
                $stmt = $pdo->prepare("SELECT id FROM messages WHERE conversation_id = ? ORDER BY id DESC LIMIT 1 OFFSET 1");
                $stmt->execute([$convId]);
                $prevId = (int) ($stmt->fetchColumn() ?: 0);
                $pdo->prepare("UPDATE conversation_members SET last_read_message_id = ? WHERE id = ?")->execute([$prevId, $member['id']]);
            }
            json_response(['ok' => true]);
        }

        case 'get_conversation_info': {
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            $mstmt = $pdo->prepare("SELECT * FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $mstmt->execute([$convId, $myId]);
            $myMember = $mstmt->fetch();
            if (!$myMember) json_response(['ok' => false, 'error' => 'not_a_member'], 403);

            $cstmt = $pdo->prepare("SELECT * FROM conversations WHERE id = ? LIMIT 1");
            $cstmt->execute([$convId]);
            $conv = $cstmt->fetch();

            $mem = $pdo->prepare("SELECT u.id, u.full_name, u.avatar_color, u.avatar_photo, u.last_seen, u.last_seen_privacy, u.is_verified, cm.role, cm.restrict_until, cm.admin_title, cm.perm_add_members, cm.perm_pin, cm.perm_delete_others, cm.perm_edit_info FROM conversation_members cm JOIN users u ON u.id = cm.user_id WHERE cm.conversation_id = ? ORDER BY (cm.role = 'admin') DESC, u.full_name ASC");
            $mem->execute([$convId]);
            $members = array_map(function ($m) use ($myId) {
                $hideSeen = ((int) $m['id'] !== (int) $myId) && (($m['last_seen_privacy'] ?? 'everyone') === 'nobody');
                $online = !$hideSeen && is_online($m['last_seen']);
                $statusText = ((int) $m['id'] === (int) $myId) ? '' : ($hideSeen ? 'آخرین بازدید به‌تازگی' : ($online ? 'آنلاین' : ($m['last_seen'] ? 'بازدید ' . time_ago_fa($m['last_seen']) : '')));
                return [
                    'id' => (int) $m['id'], 'full_name' => $m['full_name'], 'avatar_color' => $m['avatar_color'],
                    'avatar_initials' => initials_for($m['full_name']), 'avatar_photo' => $m['avatar_photo'], 'online' => $online, 'status_text' => $statusText, 'role' => $m['role'],
                    'is_verified' => (bool) $m['is_verified'],
                    'admin_title' => $m['admin_title'] ?? null,
                    'restricted_until' => (!empty($m['restrict_until']) && strtotime($m['restrict_until']) > time()) ? $m['restrict_until'] : null,
                    'permissions' => [
                        'add_members' => (bool) $m['perm_add_members'], 'pin' => (bool) $m['perm_pin'],
                        'delete_others' => (bool) $m['perm_delete_others'], 'edit_info' => (bool) $m['perm_edit_info'],
                    ],
                ];
            }, $mem->fetchAll());

            $isBlocked = false;
            $otherIdOut = null;
            if ($conv['type'] === 'private' && (int) $conv['is_saved'] === 0) {
                foreach ($members as $m) { if ($m['id'] !== $myId) { $otherIdOut = $m['id']; break; } }
                if ($otherIdOut) $isBlocked = is_blocked_between($pdo, $myId, $otherIdOut);
            }

            json_response(['ok' => true, 'type' => $conv['type'], 'title' => $conv['title'], 'description' => $conv['description'],
                'members' => $members, 'can_manage' => $myMember['role'] === 'admin', 'other_id' => $otherIdOut, 'is_blocked' => $isBlocked,
                'invite_code' => $conv['invite_code'], 'invite_enabled' => (bool) $conv['invite_enabled'],
                'is_public' => (bool) $conv['is_public'], 'slow_mode_seconds' => (int) $conv['slow_mode_seconds'],
                'owner_id' => $conv['created_by'] !== null ? (int) $conv['created_by'] : null, 'is_owner' => ((int) $conv['created_by'] === $myId),
                'can_moderate' => ($myMember['role'] === 'admin' || ($myMember['role'] === 'moderator' && (int) $myMember['perm_delete_others'] === 1)),
                'is_staff' => in_array($myMember['role'], ['admin', 'moderator'], true), 'my_role' => $myMember['role'],
                'settings' => [
                    'perm_members_send' => (bool) $conv['perm_members_send'], 'perm_members_media' => (bool) $conv['perm_members_media'],
                    'perm_members_add' => (bool) $conv['perm_members_add'], 'join_approval' => (bool) $conv['join_approval'],
                    'protected_content' => (bool) $conv['protected_content'], 'reactions_enabled' => (bool) $conv['reactions_enabled'],
                    'sign_messages' => (bool) $conv['sign_messages'],
                ],
                'pending_requests' => in_array($myMember['role'], ['admin', 'moderator'], true) ? (int) $pdo->query("SELECT COUNT(*) FROM join_requests WHERE conversation_id = $convId AND status = 'pending'")->fetchColumn() : 0,
                'created_at' => $conv['created_at'],
                'username' => $conv['username'], 'pinned_message_id' => $conv['pinned_message_id'] !== null ? (int) $conv['pinned_message_id'] : null,
                'my_permissions' => [
                    'add_members' => has_group_permission($pdo, $convId, $myId, 'add_members'),
                    'pin' => has_group_permission($pdo, $convId, $myId, 'pin'),
                    'delete_others' => has_group_permission($pdo, $convId, $myId, 'delete_others'),
                    'edit_info' => has_group_permission($pdo, $convId, $myId, 'edit_info'),
                ]]);
        }

        case 'get_conversation_stats': {
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$convId, $myId]);
            $row = $stmt->fetch();
            if (!$row || !in_array($row['role'], ['admin', 'moderator'], true)) json_response(['ok' => false, 'error' => 'not_allowed'], 403);

            $totalMembers = (int) $pdo->query("SELECT COUNT(*) FROM conversation_members WHERE conversation_id = $convId")->fetchColumn();
            $totalMessages = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = $convId AND is_deleted = 0")->fetchColumn();

            $mstmt = $pdo->prepare("SELECT DATE(joined_at) AS d, COUNT(*) AS c FROM conversation_members WHERE conversation_id = ? AND joined_at > (NOW() - INTERVAL 14 DAY) GROUP BY DATE(joined_at)");
            $mstmt->execute([$convId]);
            $memberGrowthRaw = $mstmt->fetchAll(PDO::FETCH_KEY_PAIR);

            $msstmt = $pdo->prepare("SELECT DATE(created_at) AS d, COUNT(*) AS c FROM messages WHERE conversation_id = ? AND created_at > (NOW() - INTERVAL 14 DAY) AND is_deleted = 0 GROUP BY DATE(created_at)");
            $msstmt->execute([$convId]);
            $messagesByDayRaw = $msstmt->fetchAll(PDO::FETCH_KEY_PAIR);

            $days = [];
            for ($i = 13; $i >= 0; $i--) {
                $d = date('Y-m-d', strtotime("-$i day"));
                $days[] = ['date' => $d, 'members_joined' => (int) ($memberGrowthRaw[$d] ?? 0), 'messages' => (int) ($messagesByDayRaw[$d] ?? 0)];
            }

            $topStmt = $pdo->prepare("
                SELECT u.full_name, COUNT(*) AS cnt FROM messages m JOIN users u ON u.id = m.sender_id
                WHERE m.conversation_id = ? AND m.is_deleted = 0 GROUP BY m.sender_id ORDER BY cnt DESC LIMIT 5
            ");
            $topStmt->execute([$convId]);
            $topSenders = $topStmt->fetchAll();

            json_response(['ok' => true, 'total_members' => $totalMembers, 'total_messages' => $totalMessages, 'days' => $days, 'top_senders' => $topSenders]);
        }

        case 'update_live_location': {
            check_csrf();
            $msgId = (int) ($_POST['message_id'] ?? 0);
            $lat = (float) ($_POST['lat'] ?? 0);
            $lng = (float) ($_POST['lng'] ?? 0);
            $stmt = $pdo->prepare("UPDATE messages SET lat = ?, lng = ? WHERE id = ? AND sender_id = ? AND type = 'location' AND live_until IS NOT NULL AND live_until > NOW()");
            $stmt->execute([$lat, $lng, $msgId, $myId]);
            json_response(['ok' => $stmt->rowCount() > 0]);
        }

        case 'stop_live_location': {
            check_csrf();
            $msgId = (int) ($_POST['message_id'] ?? 0);
            $pdo->prepare("UPDATE messages SET live_until = NOW() WHERE id = ? AND sender_id = ?")->execute([$msgId, $myId]);
            json_response(['ok' => true]);
        }

        case 'get_live_locations': {
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            $mstmt = $pdo->prepare("SELECT id FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $mstmt->execute([$convId, $myId]);
            if (!$mstmt->fetch()) json_response(['ok' => false, 'error' => 'not_a_member'], 403);

            $stmt = $pdo->prepare("SELECT id, lat, lng, live_until FROM messages WHERE conversation_id = ? AND type = 'location' AND live_until IS NOT NULL AND live_until > NOW()");
            $stmt->execute([$convId]);
            $rows = array_map(fn($r) => ['id' => (int) $r['id'], 'lat' => (float) $r['lat'], 'lng' => (float) $r['lng'], 'live_until' => $r['live_until']], $stmt->fetchAll());
            json_response(['ok' => true, 'items' => $rows]);
        }

        case 'get_thread': {
            $rootId = (int) ($_GET['message_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT m.*, COALESCE(u.full_name,'کاربر حذف‌شده') AS sender_name FROM messages m LEFT JOIN users u ON u.id = m.sender_id WHERE m.id = ? LIMIT 1");
            $stmt->execute([$rootId]);
            $root = $stmt->fetch();
            if (!$root) json_response(['ok' => false, 'error' => 'not_found'], 404);

            $mstmt = $pdo->prepare("SELECT id FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $mstmt->execute([$root['conversation_id'], $myId]);
            if (!$mstmt->fetch()) json_response(['ok' => false, 'error' => 'not_a_member'], 403);

            $stmt = $pdo->prepare("SELECT m.*, COALESCE(u.full_name,'کاربر حذف‌شده') AS sender_name FROM messages m LEFT JOIN users u ON u.id = m.sender_id WHERE m.reply_to_id = ? AND m.is_deleted = 0 ORDER BY m.id ASC");
            $stmt->execute([$rootId]);
            $replies = $stmt->fetchAll();

            $fmt = function ($r) use ($myId) {
                return [
                    'id' => (int) $r['id'], 'sender_id' => (int) $r['sender_id'], 'sender_name' => $r['sender_name'],
                    'is_own' => (int) $r['sender_id'] === $myId, 'type' => $r['type'],
                    'body' => (int) $r['is_deleted'] === 1 ? null : $r['body'], 'is_deleted' => (bool) $r['is_deleted'],
                    'time' => fmt_bubble_time($r['created_at']), 'created_at' => $r['created_at'],
                ];
            };
            json_response(['ok' => true, 'root' => $fmt($root), 'replies' => array_map($fmt, $replies)]);
        }

        case 'get_invite_link': {
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT cm.role, c.invite_code, c.invite_enabled FROM conversation_members cm JOIN conversations c ON c.id = cm.conversation_id WHERE cm.conversation_id = ? AND cm.user_id = ? LIMIT 1");
            $stmt->execute([$convId, $myId]);
            $row = $stmt->fetch();
            if (!$row || $row['role'] !== 'admin') json_response(['ok' => false, 'error' => 'not_allowed'], 403);

            $code = $row['invite_code'];
            if (!$code) {
                $code = generate_invite_code($pdo);
                $pdo->prepare("UPDATE conversations SET invite_code = ? WHERE id = ?")->execute([$code, $convId]);
            }
            json_response(['ok' => true, 'invite_code' => $code, 'invite_enabled' => (bool) $row['invite_enabled']]);
        }

        case 'regenerate_invite_link': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$convId, $myId]);
            $row = $stmt->fetch();
            if (!$row || $row['role'] !== 'admin') json_response(['ok' => false, 'error' => 'not_allowed'], 403);

            $code = generate_invite_code($pdo);
            $pdo->prepare("UPDATE conversations SET invite_code = ?, invite_enabled = 1 WHERE id = ?")->execute([$code, $convId]);
            log_admin_action($pdo, $convId, $myId, 'regen_invite');
            json_response(['ok' => true, 'invite_code' => $code]);
        }

        case 'toggle_invite_enabled': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT role, invite_enabled FROM conversation_members cm JOIN conversations c ON c.id = cm.conversation_id WHERE cm.conversation_id = ? AND cm.user_id = ? LIMIT 1");
            $stmt->execute([$convId, $myId]);
            $row = $stmt->fetch();
            if (!$row || $row['role'] !== 'admin') json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $newVal = $row['invite_enabled'] ? 0 : 1;
            $pdo->prepare("UPDATE conversations SET invite_enabled = ? WHERE id = ?")->execute([$newVal, $convId]);
            log_admin_action($pdo, $convId, $myId, 'toggle_invite', null, $newVal ? 'enabled' : 'disabled');
            json_response(['ok' => true, 'invite_enabled' => (bool) $newVal]);
        }

        case 'join_via_invite': {
            check_csrf();
            $code = trim($_POST['invite_code'] ?? '');
            if ($code === '') json_response(['ok' => false, 'error' => 'missing_code']);
            $link = null;
            $stmt = $pdo->prepare("SELECT * FROM conversations WHERE invite_code = ? AND type IN ('group','channel') LIMIT 1");
            $stmt->execute([$code]);
            $conv = $stmt->fetch();
            if ($conv) {
                if (!$conv['invite_enabled']) json_response(['ok' => false, 'error' => 'disabled', 'message' => 'این لینک دعوت غیرفعال شده است.']);
            } else {
                $ls = $pdo->prepare("SELECT * FROM invite_links WHERE code = ? LIMIT 1");
                $ls->execute([$code]);
                $link = $ls->fetch();
                if (!$link) json_response(['ok' => false, 'error' => 'not_found', 'message' => 'لینک دعوت نامعتبر است.']);
                if ((int) $link['revoked'] === 1) json_response(['ok' => false, 'error' => 'revoked', 'message' => 'این لینک ابطال شده است.']);
                if ($link['expires_at'] && strtotime($link['expires_at']) < time()) json_response(['ok' => false, 'error' => 'expired', 'message' => 'مهلت این لینک تمام شده است.']);
                if ($link['usage_limit'] !== null && (int) $link['used_count'] >= (int) $link['usage_limit']) json_response(['ok' => false, 'error' => 'full', 'message' => 'ظرفیت این لینک تکمیل شده است.']);
                $cs = $pdo->prepare("SELECT * FROM conversations WHERE id = ? AND type IN ('group','channel') LIMIT 1");
                $cs->execute([(int) $link['conversation_id']]);
                $conv = $cs->fetch();
                if (!$conv) json_response(['ok' => false, 'error' => 'not_found', 'message' => 'گروه پیدا نشد.']);
            }
            $res = join_group_member($pdo, $conv, $myId, $link);
            if ($res['status'] === 'banned') json_response(['ok' => false, 'error' => 'banned', 'message' => 'شما از این گروه مسدود شده‌اید.']);
            if ($res['status'] === 'pending') json_response(['ok' => true, 'pending' => true, 'message' => 'درخواست عضویت شما برای مدیران ارسال شد؛ بعد از تأیید عضو می‌شوید.']);
            json_response(['ok' => true, 'conversation_id' => (int) $conv['id']]);
        }

        case 'update_group_settings': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT type FROM conversations WHERE id = ? LIMIT 1"); $stmt->execute([$convId]);
            $convType = $stmt->fetchColumn();
            if (!in_array($convType, ['group', 'channel'], true) || !has_group_permission($pdo, $convId, $myId, 'edit_info')) json_response(['ok' => false, 'error' => 'not_allowed', 'message' => 'اجازه‌ی تغییر تنظیمات را ندارید'], 403);
            $cols = ['perm_members_send', 'perm_members_media', 'perm_members_add', 'join_approval', 'protected_content', 'reactions_enabled', 'sign_messages'];
            $sets = []; $vals = [];
            foreach ($cols as $col) if (isset($_POST[$col])) { $sets[] = "$col = ?"; $vals[] = ($_POST[$col] === '1') ? 1 : 0; }
            if (!$sets) json_response(['ok' => false, 'error' => 'nothing']);
            $vals[] = $convId;
            $pdo->prepare("UPDATE conversations SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
            log_admin_action($pdo, $convId, $myId, 'update_settings');
            json_response(['ok' => true]);
        }

        case 'list_invite_links': {
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            $r = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1"); $r->execute([$convId, $myId]);
            $role = $r->fetchColumn();
            if (!in_array($role, ['admin', 'moderator'], true) || !has_group_permission($pdo, $convId, $myId, 'add_members')) json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $items = [];
            $c = $pdo->prepare("SELECT invite_code, invite_enabled FROM conversations WHERE id = ? LIMIT 1"); $c->execute([$convId]);
            $conv = $c->fetch();
            if ($conv && $conv['invite_code']) $items[] = ['id' => 0, 'kind' => 'primary', 'code' => $conv['invite_code'], 'title' => 'لینک اصلی', 'status' => $conv['invite_enabled'] ? 'active' : 'revoked', 'used_count' => null, 'usage_limit' => null, 'expires_at' => null, 'requires_approval' => false];
            $q = $pdo->prepare("SELECT l.*, u.full_name AS creator FROM invite_links l LEFT JOIN users u ON u.id = l.created_by WHERE l.conversation_id = ? ORDER BY l.id DESC LIMIT 50");
            $q->execute([$convId]);
            foreach ($q->fetchAll() as $l) {
                $st = 'active';
                if ((int) $l['revoked'] === 1) $st = 'revoked';
                elseif ($l['expires_at'] && strtotime($l['expires_at']) < time()) $st = 'expired';
                elseif ($l['usage_limit'] !== null && (int) $l['used_count'] >= (int) $l['usage_limit']) $st = 'full';
                $items[] = ['id' => (int) $l['id'], 'kind' => 'extra', 'code' => $l['code'], 'title' => $l['title'], 'status' => $st, 'used_count' => (int) $l['used_count'],
                    'usage_limit' => $l['usage_limit'] !== null ? (int) $l['usage_limit'] : null, 'expires_at' => $l['expires_at'], 'requires_approval' => (bool) $l['requires_approval'], 'creator' => $l['creator']];
            }
            json_response(['ok' => true, 'items' => $items]);
        }

        case 'create_invite_link': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $r = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1"); $r->execute([$convId, $myId]);
            if (!in_array($r->fetchColumn(), ['admin', 'moderator'], true) || !has_group_permission($pdo, $convId, $myId, 'add_members')) json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM invite_links WHERE conversation_id = ? AND revoked = 0"); $cnt->execute([$convId]);
            if ((int) $cnt->fetchColumn() >= 30) json_response(['ok' => false, 'error' => 'too_many', 'message' => 'حداکثر ۳۰ لینک فعال مجاز است؛ چند لینک را باطل کنید.']);
            $title = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 60);
            $hours = max(0, min(24 * 365, (int) ($_POST['expire_hours'] ?? 0)));
            $limit = max(0, min(100000, (int) ($_POST['usage_limit'] ?? 0)));
            $appr = (($_POST['requires_approval'] ?? '0') === '1') ? 1 : 0;
            $code = generate_link_code($pdo);
            $pdo->prepare("INSERT INTO invite_links (conversation_id, code, title, expires_at, usage_limit, requires_approval, created_by) VALUES (?,?,?,?,?,?,?)")
                ->execute([$convId, $code, $title !== '' ? $title : null, $hours > 0 ? date('Y-m-d H:i:s', time() + $hours * 3600) : null, $limit > 0 ? $limit : null, $appr, $myId]);
            $newLinkId = (int) $pdo->lastInsertId();
            log_admin_action($pdo, $convId, $myId, 'create_link', null, $title);
            json_response(['ok' => true, 'code' => $code, 'id' => $newLinkId]);
        }

        case 'revoke_invite_link': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $linkId = (int) ($_POST['link_id'] ?? 0);
            $r = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1"); $r->execute([$convId, $myId]);
            if (!in_array($r->fetchColumn(), ['admin', 'moderator'], true) || !has_group_permission($pdo, $convId, $myId, 'add_members')) json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $pdo->prepare("UPDATE invite_links SET revoked = 1 WHERE id = ? AND conversation_id = ?")->execute([$linkId, $convId]);
            log_admin_action($pdo, $convId, $myId, 'revoke_link');
            json_response(['ok' => true]);
        }

        case 'list_join_requests': {
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            $r = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1"); $r->execute([$convId, $myId]);
            if (!in_array($r->fetchColumn(), ['admin', 'moderator'], true) || !has_group_permission($pdo, $convId, $myId, 'add_members')) json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $q = $pdo->prepare("SELECT jr.id, jr.created_at, u.id AS uid, u.full_name, u.avatar_color, u.avatar_photo, il.title AS link_title FROM join_requests jr JOIN users u ON u.id = jr.user_id LEFT JOIN invite_links il ON il.id = jr.link_id WHERE jr.conversation_id = ? AND jr.status = 'pending' ORDER BY jr.id ASC LIMIT 100");
            $q->execute([$convId]);
            $items = array_map(fn($x) => ['id' => (int) $x['id'], 'user_id' => (int) $x['uid'], 'full_name' => $x['full_name'], 'avatar_color' => $x['avatar_color'], 'avatar_initials' => initials_for($x['full_name']), 'avatar_photo' => $x['avatar_photo'], 'time' => fmt_bubble_time($x['created_at']), 'link_title' => $x['link_title']], $q->fetchAll());
            json_response(['ok' => true, 'items' => $items]);
        }

        case 'handle_join_request': {
            check_csrf();
            $reqId = (int) ($_POST['request_id'] ?? 0);
            $decision = ($_POST['decision'] ?? '') === 'approve' ? 'approve' : 'decline';
            $q = $pdo->prepare("SELECT * FROM join_requests WHERE id = ? AND status = 'pending' LIMIT 1"); $q->execute([$reqId]);
            $jr = $q->fetch();
            if (!$jr) json_response(['ok' => false, 'error' => 'not_found']);
            $convId = (int) $jr['conversation_id'];
            $r = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1"); $r->execute([$convId, $myId]);
            if (!in_array($r->fetchColumn(), ['admin', 'moderator'], true) || !has_group_permission($pdo, $convId, $myId, 'add_members')) json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $tt = $pdo->prepare("SELECT title FROM conversations WHERE id = ? LIMIT 1"); $tt->execute([$convId]); $gTitle = (string) $tt->fetchColumn();
            if ($decision === 'approve') {
                if (!is_group_banned($pdo, $convId, (int) $jr['user_id'])) {
                    $pdo->prepare("INSERT IGNORE INTO conversation_members (conversation_id, user_id, role) VALUES (?, ?, 'member')")->execute([$convId, (int) $jr['user_id']]);
                    if ($jr['link_id']) $pdo->prepare("UPDATE invite_links SET used_count = used_count + 1 WHERE id = ?")->execute([(int) $jr['link_id']]);
                    create_notification((int) $jr['user_id'], 'group_added', 'درخواست عضویت تأیید شد', 'اکنون عضو «' . mb_substr($gTitle, 0, 60) . '» هستید', $convId, $myId);
                    try { notify_user_push((int) $jr['user_id'], ['type' => 'message', 'title' => 'عضویت شما تأیید شد', 'body' => 'به «' . mb_substr($gTitle, 0, 40) . '» خوش آمدید', 'url' => 'index.php?conv=' . $convId, 'tag' => 'jr-ok-' . $convId, 'convId' => $convId, 'ts' => time()]); } catch (\Throwable $e) {}
                }
                $pdo->prepare("UPDATE join_requests SET status = 'approved' WHERE id = ?")->execute([$reqId]);
                log_admin_action($pdo, $convId, $myId, 'approve_join', (int) $jr['user_id']);
            } else {
                $pdo->prepare("UPDATE join_requests SET status = 'declined' WHERE id = ?")->execute([$reqId]);
                log_admin_action($pdo, $convId, $myId, 'decline_join', (int) $jr['user_id']);
            }
            json_response(['ok' => true]);
        }

        case 'restrict_member': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $minutes = (int) ($_POST['minutes'] ?? 0);
            $r = $pdo->prepare("SELECT role, perm_delete_others FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1"); $r->execute([$convId, $myId]);
            $mine = $r->fetch();
            if (!$mine || !($mine['role'] === 'admin' || ($mine['role'] === 'moderator' && (int) $mine['perm_delete_others'] === 1))) json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $t = $pdo->prepare("SELECT cm.role, c.created_by FROM conversation_members cm JOIN conversations c ON c.id = cm.conversation_id WHERE cm.conversation_id = ? AND cm.user_id = ? LIMIT 1"); $t->execute([$convId, $targetId]);
            $tr = $t->fetch();
            if (!$tr || $targetId === $myId || (int) $tr['created_by'] === $targetId) json_response(['ok' => false, 'error' => 'invalid_target']);
            if ($tr['role'] !== 'member' && $mine['role'] !== 'admin') json_response(['ok' => false, 'error' => 'not_allowed', 'message' => 'فقط ادمین می‌تواند مدیران را محدود کند'], 403);
            if ($tr['role'] === 'admin') json_response(['ok' => false, 'error' => 'invalid_target', 'message' => 'ادمین را نمی‌توان محدود کرد']);
            $until = $minutes === 0 ? null : ($minutes < 0 ? '2099-12-31 23:59:59' : date('Y-m-d H:i:s', time() + min($minutes, 60 * 24 * 365) * 60));
            $pdo->prepare("UPDATE conversation_members SET restrict_until = ? WHERE conversation_id = ? AND user_id = ?")->execute([$until, $convId, $targetId]);
            log_admin_action($pdo, $convId, $myId, 'restrict', $targetId, $until === null ? 'برداشته شد' : ($minutes < 0 ? 'دائمی' : $minutes . ' دقیقه'));
            json_response(['ok' => true, 'restricted_until' => $until]);
        }

        case 'ban_member': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $r = $pdo->prepare("SELECT cm.role, c.created_by FROM conversation_members cm JOIN conversations c ON c.id = cm.conversation_id WHERE cm.conversation_id = ? AND cm.user_id = ? LIMIT 1"); $r->execute([$convId, $myId]);
            $mine = $r->fetch();
            if (!$mine || $mine['role'] !== 'admin') json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            if ($targetId === $myId || (int) $mine['created_by'] === $targetId) json_response(['ok' => false, 'error' => 'invalid_target', 'message' => 'مالک یا خودتان را نمی‌توانید مسدود کنید']);
            $pdo->prepare("DELETE FROM conversation_members WHERE conversation_id = ? AND user_id = ?")->execute([$convId, $targetId]);
            $pdo->prepare("INSERT IGNORE INTO group_bans (conversation_id, user_id, banned_by) VALUES (?,?,?)")->execute([$convId, $targetId, $myId]);
            log_admin_action($pdo, $convId, $myId, 'ban_member', $targetId);
            json_response(['ok' => true]);
        }

        case 'list_bans': {
            $convId = (int) ($_GET['conversation_id'] ?? 0);
            $r = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1"); $r->execute([$convId, $myId]);
            if ($r->fetchColumn() !== 'admin') json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $q = $pdo->prepare("SELECT u.id, u.full_name, u.avatar_color, u.avatar_photo, b.created_at FROM group_bans b JOIN users u ON u.id = b.user_id WHERE b.conversation_id = ? ORDER BY b.created_at DESC LIMIT 200");
            $q->execute([$convId]);
            json_response(['ok' => true, 'items' => array_map(fn($x) => ['id' => (int) $x['id'], 'full_name' => $x['full_name'], 'avatar_color' => $x['avatar_color'], 'avatar_initials' => initials_for($x['full_name']), 'avatar_photo' => $x['avatar_photo'], 'time' => fmt_bubble_time($x['created_at'])], $q->fetchAll())]);
        }

        case 'unban_member': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $r = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1"); $r->execute([$convId, $myId]);
            if ($r->fetchColumn() !== 'admin') json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $pdo->prepare("DELETE FROM group_bans WHERE conversation_id = ? AND user_id = ?")->execute([$convId, $targetId]);
            log_admin_action($pdo, $convId, $myId, 'unban_member', $targetId);
            json_response(['ok' => true]);
        }

        case 'transfer_ownership': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $c = $pdo->prepare("SELECT created_by, type FROM conversations WHERE id = ? LIMIT 1"); $c->execute([$convId]);
            $conv = $c->fetch();
            if (!$conv || !in_array($conv['type'], ['group', 'channel'], true) || (int) $conv['created_by'] !== $myId) json_response(['ok' => false, 'error' => 'not_allowed', 'message' => 'فقط مالک می‌تواند مالکیت را منتقل کند'], 403);
            $m = $pdo->prepare("SELECT 1 FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1"); $m->execute([$convId, $targetId]);
            if (!$m->fetch() || $targetId === $myId) json_response(['ok' => false, 'error' => 'invalid_target', 'message' => 'کاربر انتخاب‌شده عضو نیست']);
            $pdo->prepare("UPDATE conversations SET created_by = ? WHERE id = ?")->execute([$targetId, $convId]);
            $pdo->prepare("UPDATE conversation_members SET role = 'admin', perm_add_members = 0, perm_pin = 0, perm_delete_others = 0, perm_edit_info = 0, restrict_until = NULL WHERE conversation_id = ? AND user_id = ?")->execute([$convId, $targetId]);
            log_admin_action($pdo, $convId, $myId, 'transfer_owner', $targetId);
            create_notification($targetId, 'group_added', 'شما مالک شدید', $me['full_name'] . ' مالکیت را به شما منتقل کرد', $convId, $myId);
            json_response(['ok' => true]);
        }

        case 'set_admin_title': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $c = $pdo->prepare("SELECT created_by FROM conversations WHERE id = ? LIMIT 1"); $c->execute([$convId]);
            if ((int) $c->fetchColumn() !== $myId) json_response(['ok' => false, 'error' => 'not_allowed', 'message' => 'فقط مالک می‌تواند عنوان تعیین کند'], 403);
            $title = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 32);
            $pdo->prepare("UPDATE conversation_members SET admin_title = ? WHERE conversation_id = ? AND user_id = ? AND role IN ('admin','moderator')")->execute([$title !== '' ? $title : null, $convId, $targetId]);
            log_admin_action($pdo, $convId, $myId, 'set_title', $targetId, $title);
            json_response(['ok' => true]);
        }

        case 'toggle_public': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT role, is_public FROM conversation_members cm JOIN conversations c ON c.id = cm.conversation_id WHERE cm.conversation_id = ? AND cm.user_id = ? LIMIT 1");
            $stmt->execute([$convId, $myId]);
            $row = $stmt->fetch();
            if (!$row || $row['role'] !== 'admin') json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $newVal = $row['is_public'] ? 0 : 1;
            $pdo->prepare("UPDATE conversations SET is_public = ? WHERE id = ?")->execute([$newVal, $convId]);
            log_admin_action($pdo, $convId, $myId, 'toggle_public', null, $newVal ? 'public' : 'private');
            json_response(['ok' => true, 'is_public' => (bool) $newVal]);
        }

        case 'get_recent_gifs': {
            $stmt = $pdo->prepare("
                SELECT MAX(m.id) AS id, m.file_path, m.thumb_path
                FROM messages m
                JOIN conversation_members cm ON cm.conversation_id = m.conversation_id AND cm.user_id = ?
                WHERE m.type = 'gif' AND m.is_deleted = 0
                GROUP BY m.file_path, m.thumb_path
                ORDER BY id DESC LIMIT 24
            ");
            $stmt->execute([$myId]);
            $rows = array_map(fn($r) => ['file_path' => $r['file_path']], $stmt->fetchAll());
            json_response(['ok' => true, 'items' => $rows]);
        }

        case 'get_directory': {
            $q = trim($_GET['q'] ?? '');
            $params = [];
            $where = "c.is_public = 1 AND c.type IN ('group','channel')";
            if ($q !== '') { $where .= " AND (c.title LIKE ? ESCAPE '\\\\' OR c.description LIKE ? ESCAPE '\\\\')"; $likeQ = '%' . like_escape($q) . '%'; $params[] = $likeQ; $params[] = $likeQ; }
            $stmt = $pdo->prepare("
                SELECT c.id, c.type, c.title, c.description, c.avatar_color, c.username,
                       (SELECT COUNT(*) FROM conversation_members cm2 WHERE cm2.conversation_id = c.id) AS member_count,
                       (SELECT COUNT(*) FROM conversation_members cm3 WHERE cm3.conversation_id = c.id AND cm3.user_id = ?) AS is_member
                FROM conversations c WHERE $where ORDER BY member_count DESC LIMIT 50
            ");
            $stmt->execute(array_merge([$myId], $params));
            $rows = array_map(function ($r) {
                return [
                    'id' => (int) $r['id'], 'type' => $r['type'], 'title' => $r['title'], 'description' => $r['description'],
                    'avatar_color' => $r['avatar_color'], 'member_count' => (int) $r['member_count'], 'is_member' => (bool) $r['is_member'],
                    'username' => $r['username'],
                ];
            }, $stmt->fetchAll());
            json_response(['ok' => true, 'items' => $rows]);
        }

        case 'join_public': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM conversations WHERE id = ? AND is_public = 1 AND type IN ('group','channel') LIMIT 1");
            $stmt->execute([$convId]);
            $pubConv = $stmt->fetch();
            if (!$pubConv) json_response(['ok' => false, 'error' => 'not_found'], 404);
            $res = join_group_member($pdo, $pubConv, $myId, null);
            if ($res['status'] === 'banned') json_response(['ok' => false, 'error' => 'banned', 'message' => 'شما از این گروه مسدود شده‌اید.']);
            if ($res['status'] === 'pending') json_response(['ok' => true, 'pending' => true, 'message' => 'درخواست عضویت شما برای مدیران ارسال شد.']);
            json_response(['ok' => true, 'conversation_id' => $convId]);
        }

        case 'set_slow_mode': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $seconds = max(0, min(3600, (int) ($_POST['seconds'] ?? 0)));
            $stmt = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$convId, $myId]);
            $row = $stmt->fetch();
            if (!$row || $row['role'] !== 'admin') json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            $pdo->prepare("UPDATE conversations SET slow_mode_seconds = ? WHERE id = ?")->execute([$seconds, $convId]);
            log_admin_action($pdo, $convId, $myId, 'set_slow_mode', null, (string) $seconds);
            json_response(['ok' => true, 'slow_mode_seconds' => $seconds]);
        }

        case 'report_content': {
            check_csrf();
            $targetType = $_POST['target_type'] ?? '';
            $reason = trim($_POST['reason'] ?? '');
            $details = trim($_POST['details'] ?? '');
            if (!in_array($targetType, ['message', 'user'], true)) json_response(['ok' => false, 'error' => 'invalid_target']);
            if ($reason === '') json_response(['ok' => false, 'error' => 'missing_reason', 'message' => 'دلیل گزارش را انتخاب کنید']);

            $targetUserId = null; $convId = null; $msgId = null;
            if ($targetType === 'user') {
                $targetUserId = (int) ($_POST['target_user_id'] ?? 0);
                if (!$targetUserId) json_response(['ok' => false, 'error' => 'invalid_user']);
            } else {
                $msgId = (int) ($_POST['message_id'] ?? 0);
                $stmt = $pdo->prepare("SELECT m.conversation_id, m.sender_id FROM messages m JOIN conversation_members cm ON cm.conversation_id = m.conversation_id WHERE m.id = ? AND cm.user_id = ? LIMIT 1");
                $stmt->execute([$msgId, $myId]);
                $msg = $stmt->fetch();
                if (!$msg) json_response(['ok' => false, 'error' => 'invalid_message']);
                $convId = (int) $msg['conversation_id'];
                $targetUserId = (int) $msg['sender_id'];
            }

            $stmt = $pdo->prepare("INSERT INTO reports (reporter_id, target_type, target_user_id, conversation_id, message_id, reason, details) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$myId, $targetType, $targetUserId, $convId, $msgId, mb_substr($reason, 0, 40), mb_substr($details, 0, 500)]);
            json_response(['ok' => true, 'message' => 'گزارش شما ثبت شد و بررسی خواهد شد.']);
        }

        case 'leave_group': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT type FROM conversations WHERE id = ? LIMIT 1");
            $stmt->execute([$convId]);
            $conv = $stmt->fetch();
            if (!$conv || !in_array($conv['type'], ['group', 'channel'], true)) json_response(['ok' => false, 'error' => 'invalid'], 400);

            $myRoleStmt = $pdo->prepare("SELECT role FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $myRoleStmt->execute([$convId, $myId]);
            $myRole = $myRoleStmt->fetchColumn();
            if ($myRole === 'admin') {
                $cstmt = $pdo->prepare("SELECT COUNT(*) FROM conversation_members WHERE conversation_id = ? AND role = 'admin'");
                $cstmt->execute([$convId]);
                if ((int) $cstmt->fetchColumn() <= 1) {
                    $nstmt = $pdo->prepare("SELECT id, user_id FROM conversation_members WHERE conversation_id = ? AND user_id != ? ORDER BY id ASC LIMIT 1");
                    $nstmt->execute([$convId, $myId]);
                    $next = $nstmt->fetch();
                    if ($next) {
                        $pdo->prepare("UPDATE conversation_members SET role = 'admin' WHERE id = ?")->execute([$next['id']]);
                        log_admin_action($pdo, $convId, (int) $next['user_id'], 'role_change', (int) $next['user_id'], 'admin (خودکار پس از خروج آخرین ادمین)');
                    }
                }
            }

            $pdo->prepare("DELETE FROM conversation_members WHERE conversation_id = ? AND user_id = ?")->execute([$convId, $myId]);
            json_response(['ok' => true]);
        }

        case 'change_password': {
            check_csrf();
            $cur = (string) ($_POST['current'] ?? '');
            $new = (string) ($_POST['password'] ?? '');
            $new2 = (string) ($_POST['password2'] ?? '');
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
            $lim = check_login_rate_limit('pw:' . $myId, $ip);
            if ($lim !== null) json_response(['ok' => false, 'field' => 'current', 'message' => $lim]);
            $q = $pdo->prepare("SELECT password_hash FROM users WHERE id = ? LIMIT 1"); $q->execute([$myId]);
            $hash = (string) $q->fetchColumn();
            if ($hash === '' || !password_verify($cur, $hash)) { record_failed_login('pw:' . $myId, $ip); json_response(['ok' => false, 'field' => 'current', 'message' => 'رمز عبور فعلی اشتباه است.']); }
            if ($why = oauth_password_problem($new, (string) $me['username'])) json_response(['ok' => false, 'field' => 'password', 'message' => $why]);
            if ($new !== $new2) json_response(['ok' => false, 'field' => 'password2', 'message' => 'رمز عبور و تکرار آن یکسان نیستند.']);
            clear_login_attempts('pw:' . $myId);
            $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([password_hash($new, PASSWORD_DEFAULT), $myId]);
            $keep = (string) ($_SESSION['session_token'] ?? '');
            $pdo->prepare("DELETE FROM user_sessions WHERE user_id = ? AND session_token <> ?")->execute([$myId, $keep]);
            json_response(['ok' => true, 'message' => 'رمز عبور تغییر کرد و دستگاه‌های دیگر از حساب خارج شدند.']);
        }

        case 'oauth_unlink': {
            check_csrf();
            $prov = (string) ($_POST['provider'] ?? '');
            if (!in_array($prov, OAUTH_PROVIDERS, true)) json_response(['ok' => false, 'message' => 'ارائه‌دهنده نامعتبر است.']);
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
            $lim = check_login_rate_limit('pw:' . $myId, $ip);
            if ($lim !== null) json_response(['ok' => false, 'message' => $lim]);
            $q = $pdo->prepare("SELECT password_hash FROM users WHERE id = ? LIMIT 1"); $q->execute([$myId]);
            $hash = (string) $q->fetchColumn();
            if ($hash === '') json_response(['ok' => false, 'message' => 'ابتدا برای حساب رمز عبور تعیین کنید.']);
            if (!password_verify((string) ($_POST['current'] ?? ''), $hash)) { record_failed_login('pw:' . $myId, $ip); json_response(['ok' => false, 'message' => 'رمز عبور فعلی اشتباه است.']); }
            $pdo->prepare("DELETE FROM oauth_identities WHERE user_id = ? AND provider = ?")->execute([$myId, $prov]);
            json_response(['ok' => true]);
        }

        case 'set_username': {
            check_csrf();
            $newUsername = normalize_username($_POST['username'] ?? '');
            if (!$newUsername) json_response(['ok' => false, 'error' => 'invalid_username', 'message' => 'آیدی باید با حرف انگلیسی شروع شود و بین ۳ تا ۲۰ حرف/عدد یا زیرخط باشد.']);
            if ($newUsername === $me['username']) json_response(['ok' => true, 'username' => $newUsername]);

            $chk = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ? LIMIT 1");
            $chk->execute([$newUsername, $myId]);
            if ($chk->fetch()) json_response(['ok' => false, 'error' => 'taken', 'message' => 'این آیدی قبلاً استفاده شده است.']);

            $pdo->prepare("UPDATE users SET username = ? WHERE id = ?")->execute([$newUsername, $myId]);
            json_response(['ok' => true, 'username' => $newUsername]);
        }

        case 'update_profile': {
            check_csrf();
            $name = trim($_POST['full_name'] ?? $me['full_name']);
            if (mb_strlen($name) < 2) json_response(['ok' => false, 'error' => 'invalid_name']);
            $name = mb_substr($name, 0, 60);
            $bio = mb_substr(trim($_POST['bio'] ?? $me['bio']), 0, 150);

            $accent = $_POST['theme_accent'] ?? $me['theme_accent'];
            $mode = $_POST['theme_mode'] ?? $me['theme_mode'];
            $mode = in_array($mode, ['light', 'dark', 'auto'], true) ? $mode : 'light';

            $color = $_POST['avatar_color'] ?? $me['avatar_color'];
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', (string) $color)) $color = $me['avatar_color'];

            $themeAuto = isset($_POST['theme_auto']) ? ((string) $_POST['theme_auto'] === '1' ? 1 : 0) : (int) $me['theme_auto'];

            $accent = in_array($accent, ['sky', 'leaf', 'rose', 'violet', 'amber', 'slate', 'gold'], true) ? $accent : 'sky';

            $lastSeenPrivacy = $_POST['last_seen_privacy'] ?? $me['last_seen_privacy'];
            $lastSeenPrivacy = in_array($lastSeenPrivacy, ['everyone', 'nobody'], true) ? $lastSeenPrivacy : 'everyone';
            $avatarPrivacy = $_POST['avatar_privacy'] ?? $me['avatar_privacy'];
            $avatarPrivacy = in_array($avatarPrivacy, ['everyone', 'nobody'], true) ? $avatarPrivacy : 'everyone';

            $boolField = function ($key) use ($me) {
                return isset($_POST[$key]) ? ((string) $_POST[$key] === '1' ? 1 : 0) : (int) $me[$key];
            };
            $notifSound = $boolField('notif_sound');
            $notifPreview = $boolField('notif_preview');
            $muteAll = $boolField('mute_all');
            $autoDownload = $boolField('auto_download_media');

            $fontSize = $_POST['font_size'] ?? $me['font_size'];
            $fontSize = in_array($fontSize, ['small', 'medium', 'large'], true) ? $fontSize : 'medium';
            $wallpaper = $_POST['wallpaper'] ?? $me['wallpaper'];
            $wallpaper = in_array($wallpaper, ['telegram', 'default', 'dots', 'soft', 'paper'], true) ? $wallpaper : 'default';

            $stmt = $pdo->prepare("UPDATE users SET full_name = ?, bio = ?, theme_accent = ?, theme_mode = ?, avatar_color = ?, theme_auto = ?,
                last_seen_privacy = ?, avatar_privacy = ?, notif_sound = ?, notif_preview = ?, mute_all = ?, font_size = ?, wallpaper = ?, auto_download_media = ?
                WHERE id = ?");
            $stmt->execute([$name, $bio, $accent, $mode, $color, $themeAuto,
                $lastSeenPrivacy, $avatarPrivacy, $notifSound, $notifPreview, $muteAll, $fontSize, $wallpaper, $autoDownload,
                $myId]);

            json_response(['ok' => true, 'full_name' => $name, 'bio' => $bio, 'theme_accent' => $accent, 'theme_mode' => $mode, 'avatar_color' => $color, 'theme_auto' => (bool) $themeAuto,
                'last_seen_privacy' => $lastSeenPrivacy, 'avatar_privacy' => $avatarPrivacy, 'notif_sound' => (bool) $notifSound, 'notif_preview' => (bool) $notifPreview,
                'mute_all' => (bool) $muteAll, 'font_size' => $fontSize, 'wallpaper' => $wallpaper, 'auto_download_media' => (bool) $autoDownload]);
        }

        case 'get_profile_photos': {
            $stmt = $pdo->prepare("SELECT id, file_path, is_main FROM profile_photos WHERE user_id = ? ORDER BY is_main DESC, created_at DESC");
            $stmt->execute([$myId]);
            $photos = array_map(fn($p) => ['id' => (int) $p['id'], 'path' => $p['file_path'], 'is_main' => (bool) $p['is_main']], $stmt->fetchAll());
            json_response(['ok' => true, 'photos' => $photos]);
        }

        case 'upload_profile_photo': {
            check_csrf();
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM profile_photos WHERE user_id = ?");
            $stmt->execute([$myId]);
            if ((int) $stmt->fetchColumn() >= 12) {
                json_response(['ok' => false, 'error' => 'too_many', 'message' => 'حداکثر ۱۲ عکس پروفایل می‌توانید داشته باشید.']);
            }

            $up = handle_upload('photo', ['jpg', 'jpeg', 'png', 'webp'], true);
            if (!$up) json_response(['ok' => false, 'error' => 'upload_failed', 'message' => 'آپلود عکس ناموفق بود.']);

            $stmt = $pdo->prepare("SELECT COUNT(*) FROM profile_photos WHERE user_id = ?");
            $stmt->execute([$myId]);
            $isFirst = (int) $stmt->fetchColumn() === 0;

            $stmt = $pdo->prepare("INSERT INTO profile_photos (user_id, file_path, is_main) VALUES (?, ?, ?)");
            $stmt->execute([$myId, $up['path'], $isFirst ? 1 : 0]);
            $photoId = (int) $pdo->lastInsertId();

            if ($isFirst) {
                $pdo->prepare("UPDATE users SET avatar_photo = ? WHERE id = ?")->execute([$up['path'], $myId]);
            }

            json_response(['ok' => true, 'photo' => ['id' => $photoId, 'path' => $up['path'], 'is_main' => $isFirst]]);
        }

        case 'set_main_profile_photo': {
            check_csrf();
            $photoId = (int) ($_POST['photo_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM profile_photos WHERE id = ? AND user_id = ?");
            $stmt->execute([$photoId, $myId]);
            $photo = $stmt->fetch();
            if (!$photo) json_response(['ok' => false, 'error' => 'not_found'], 404);

            $pdo->prepare("UPDATE profile_photos SET is_main = 0 WHERE user_id = ?")->execute([$myId]);
            $pdo->prepare("UPDATE profile_photos SET is_main = 1 WHERE id = ?")->execute([$photoId]);
            $pdo->prepare("UPDATE users SET avatar_photo = ? WHERE id = ?")->execute([$photo['file_path'], $myId]);

            json_response(['ok' => true]);
        }

        case 'delete_profile_photo': {
            check_csrf();
            $photoId = (int) ($_POST['photo_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM profile_photos WHERE id = ? AND user_id = ?");
            $stmt->execute([$photoId, $myId]);
            $photo = $stmt->fetch();
            if (!$photo) json_response(['ok' => false, 'error' => 'not_found'], 404);

            $pdo->prepare("DELETE FROM profile_photos WHERE id = ?")->execute([$photoId]);
            $filePath = UPLOAD_DIR . '/' . basename($photo['file_path']);
            if (is_file($filePath)) @unlink($filePath);

            $newMain = null;
            if ((bool) $photo['is_main']) {
                $stmt = $pdo->prepare("SELECT id, file_path FROM profile_photos WHERE user_id = ? ORDER BY created_at DESC LIMIT 1");
                $stmt->execute([$myId]);
                $next = $stmt->fetch();
                if ($next) {
                    $pdo->prepare("UPDATE profile_photos SET is_main = 1 WHERE id = ?")->execute([$next['id']]);
                    $newMain = $next['file_path'];
                }
                $pdo->prepare("UPDATE users SET avatar_photo = ? WHERE id = ?")->execute([$newMain, $myId]);
            }

            json_response(['ok' => true, 'new_main' => $newMain]);
        }

        case 'call_start': {
            check_csrf();
            $convId = (int) ($_POST['conversation_id'] ?? 0);
            $type = ($_POST['type'] ?? 'voice') === 'video' ? 'video' : 'voice';
            $offerSdp = (string) ($_POST['offer_sdp'] ?? '');
            if (!$convId || $offerSdp === '') json_response(['ok' => false, 'error' => 'invalid'], 400);

            $stmt = $pdo->prepare("SELECT type, is_saved FROM conversations WHERE id = ? LIMIT 1");
            $stmt->execute([$convId]);
            $conv = $stmt->fetch();
            if (!$conv || $conv['type'] !== 'private' || (int) $conv['is_saved'] === 1) {
                json_response(['ok' => false, 'error' => 'not_callable', 'message' => 'تماس فقط در گفتگوهای خصوصی امکان‌پذیر است']);
            }
            // امنیت: تماس‌گیرنده باید خودش عضو این گفتگو باشد (قبلاً هر کاربری با حدس شناسهٔ گفتگو می‌توانست به عضو دیگر زنگ بزند)
            $memq = $pdo->prepare("SELECT 1 FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
            $memq->execute([$convId, $myId]);
            if (!$memq->fetchColumn()) json_response(['ok' => false, 'error' => 'not_a_member'], 403);
            $ostmt = $pdo->prepare("SELECT user_id FROM conversation_members WHERE conversation_id = ? AND user_id != ? LIMIT 1");
            $ostmt->execute([$convId, $myId]);
            $calleeId = (int) $ostmt->fetchColumn();
            if (!$calleeId) json_response(['ok' => false, 'error' => 'no_recipient'], 400);
            if (is_blocked_between($pdo, $myId, $calleeId)) {
                json_response(['ok' => false, 'error' => 'blocked', 'message' => 'امکان تماس وجود ندارد']);
            }

            $pdo->exec("UPDATE calls SET status = 'missed', ended_at = NOW() WHERE status = 'ringing' AND created_at < (NOW() - INTERVAL 40 SECOND)");

            $ex = $pdo->prepare("SELECT id FROM calls WHERE status IN ('ringing','active') AND ((caller_id = ? AND callee_id = ?) OR (caller_id = ? AND callee_id = ?)) LIMIT 1");
            $ex->execute([$myId, $calleeId, $calleeId, $myId]);
            if ($ex->fetch()) {
                json_response(['ok' => false, 'error' => 'busy', 'message' => 'یک تماس دیگر با این کاربر در جریان است']);
            }

            $stmt = $pdo->prepare("INSERT INTO calls (conversation_id, caller_id, callee_id, type, status, offer_sdp) VALUES (?,?,?,?, 'ringing', ?)");
            $stmt->execute([$convId, $myId, $calleeId, $type, $offerSdp]);
            $callId = (int) $pdo->lastInsertId();
            try { push_incoming_call($pdo, $callId, $myId, $calleeId, $convId, $type); } catch (\Throwable $e) { /* پوش نباید مانع تماس شود */ }

            json_response(['ok' => true, 'call_id' => $callId]);
        }

        case 'call_answer': {
            check_csrf();
            $callId = (int) ($_POST['call_id'] ?? 0);
            $answerSdp = (string) ($_POST['answer_sdp'] ?? '');
            $stmt = $pdo->prepare("SELECT * FROM calls WHERE id = ? LIMIT 1");
            $stmt->execute([$callId]);
            $call = $stmt->fetch();
            if (!$call || (int) $call['callee_id'] !== $myId || $call['status'] !== 'ringing') {
                json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            }
            $pdo->prepare("UPDATE calls SET status = 'active', answer_sdp = ?, started_at = NOW() WHERE id = ?")->execute([$answerSdp, $callId]);
            try { push_call_cancel($callId, $myId); } catch (\Throwable $e) {}
            json_response(['ok' => true]);
        }

        case 'call_decline': {
            check_csrf();
            $callId = (int) ($_POST['call_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM calls WHERE id = ? LIMIT 1");
            $stmt->execute([$callId]);
            $call = $stmt->fetch();
            if (!$call || (int) $call['callee_id'] !== $myId || $call['status'] !== 'ringing') {
                json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            }
            $pdo->prepare("UPDATE calls SET status = 'declined', ended_at = NOW() WHERE id = ?")->execute([$callId]);
            log_call_message($pdo, (int) $call['conversation_id'], (int) $call['caller_id'], $call['type'], 'declined', null, (int) $call['callee_id']);
            try { push_call_cancel($callId, $myId); } catch (\Throwable $e) {}
            json_response(['ok' => true]);
        }

        case 'call_decline_push': {
            $callId = (int) ($_POST['call_id'] ?? 0);
            $tok = (string) ($_POST['t'] ?? '');
            if (!$callId || !hash_equals(push_call_token($callId, $myId), $tok)) json_response(['ok' => false, 'error' => 'bad_token'], 403);
            $stmt = $pdo->prepare("SELECT * FROM calls WHERE id = ? LIMIT 1");
            $stmt->execute([$callId]);
            $call = $stmt->fetch();
            if (!$call || (int) $call['callee_id'] !== $myId || $call['status'] !== 'ringing') json_response(['ok' => true, 'noop' => true]);
            $pdo->prepare("UPDATE calls SET status = 'declined', ended_at = NOW() WHERE id = ?")->execute([$callId]);
            log_call_message($pdo, (int) $call['conversation_id'], (int) $call['caller_id'], $call['type'], 'declined', null, (int) $call['callee_id']);
            json_response(['ok' => true]);
        }

        case 'call_cancel': {
            check_csrf();
            $callId = (int) ($_POST['call_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM calls WHERE id = ? LIMIT 1");
            $stmt->execute([$callId]);
            $call = $stmt->fetch();
            if (!$call || (int) $call['caller_id'] !== $myId || $call['status'] !== 'ringing') {
                json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            }
            $pdo->prepare("UPDATE calls SET status = 'cancelled', ended_at = NOW() WHERE id = ?")->execute([$callId]);
            log_call_message($pdo, (int) $call['conversation_id'], (int) $call['caller_id'], $call['type'], 'missed', null, (int) $call['callee_id'], $callId);
            json_response(['ok' => true]);
        }

        case 'call_end': {
            check_csrf();
            $callId = (int) ($_POST['call_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM calls WHERE id = ? LIMIT 1");
            $stmt->execute([$callId]);
            $call = $stmt->fetch();
            if (!$call || ((int) $call['caller_id'] !== $myId && (int) $call['callee_id'] !== $myId)) {
                json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            }
            if ($call['status'] === 'active') {
                $duration = $call['started_at'] ? (time() - strtotime($call['started_at'])) : 0;
                $pdo->prepare("UPDATE calls SET status = 'ended', ended_at = NOW() WHERE id = ?")->execute([$callId]);
                log_call_message($pdo, (int) $call['conversation_id'], (int) $call['caller_id'], $call['type'], 'completed', max(0, $duration));
            } elseif ($call['status'] === 'ringing') {
                $pdo->prepare("UPDATE calls SET status = 'cancelled', ended_at = NOW() WHERE id = ?")->execute([$callId]);
                log_call_message($pdo, (int) $call['conversation_id'], (int) $call['caller_id'], $call['type'], 'missed', null, (int) $call['callee_id'], $callId);
            }
            json_response(['ok' => true]);
        }

        case 'call_status': {
            $callId = (int) ($_GET['call_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM calls WHERE id = ? LIMIT 1");
            $stmt->execute([$callId]);
            $call = $stmt->fetch();
            if (!$call || ((int) $call['caller_id'] !== $myId && (int) $call['callee_id'] !== $myId)) {
                json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            }
            json_response(['ok' => true, 'status' => $call['status'], 'offer_sdp' => $call['offer_sdp'], 'answer_sdp' => $call['answer_sdp'], 'type' => $call['type']]);
        }

        case 'call_ice': {
            check_csrf();
            $callId = (int) ($_POST['call_id'] ?? 0);
            $candidate = (string) ($_POST['candidate'] ?? '');
            if (!$callId || $candidate === '') json_response(['ok' => false, 'error' => 'invalid'], 400);
            $stmt = $pdo->prepare("SELECT * FROM calls WHERE id = ? LIMIT 1");
            $stmt->execute([$callId]);
            $call = $stmt->fetch();
            if (!$call || ((int) $call['caller_id'] !== $myId && (int) $call['callee_id'] !== $myId) || !in_array($call['status'], ['ringing', 'active'], true)) {
                json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            }
            $pdo->prepare("INSERT INTO call_ice_candidates (call_id, from_user_id, candidate) VALUES (?,?,?)")->execute([$callId, $myId, $candidate]);
            json_response(['ok' => true]);
        }

        case 'get_ice_servers': {
            json_response(['ok' => true, 'ice_servers' => webrtc_ice_servers((int) $me['id'])]);
        }

        case 'get_ice_candidates': {
            $callId = (int) ($_GET['call_id'] ?? 0);
            $sinceId = (int) ($_GET['since_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM calls WHERE id = ? LIMIT 1");
            $stmt->execute([$callId]);
            $call = $stmt->fetch();
            if (!$call || ((int) $call['caller_id'] !== $myId && (int) $call['callee_id'] !== $myId)) {
                json_response(['ok' => false, 'error' => 'not_allowed'], 403);
            }
            $stmt = $pdo->prepare("SELECT id, candidate FROM call_ice_candidates WHERE call_id = ? AND from_user_id != ? AND id > ? ORDER BY id ASC");
            $stmt->execute([$callId, $myId, $sinceId]);
            $rows = $stmt->fetchAll();
            $maxId = $sinceId;
            $candidates = [];
            foreach ($rows as $r) { $candidates[] = $r['candidate']; if ((int) $r['id'] > $maxId) $maxId = (int) $r['id']; }
            json_response(['ok' => true, 'candidates' => $candidates, 'last_id' => $maxId]);
        }

        case 'check_incoming_call': {
            if (throttle_run('missed_calls', 10)) {
                $pdo->exec("UPDATE calls SET status = 'missed', ended_at = NOW() WHERE status = 'ringing' AND created_at < (NOW() - INTERVAL 40 SECOND)");
            }
            $stmt = $pdo->prepare("
                SELECT c.id, c.conversation_id, c.type, u.full_name, u.avatar_color, u.avatar_photo, u.is_verified
                FROM calls c JOIN users u ON u.id = c.caller_id
                WHERE c.callee_id = ? AND c.status = 'ringing' AND c.created_at >= (NOW() - INTERVAL 40 SECOND)
                ORDER BY c.id DESC LIMIT 1
            ");
            $stmt->execute([$myId]);
            $row = $stmt->fetch();
            if (!$row) json_response(['ok' => true, 'call' => null]);
            json_response(['ok' => true, 'call' => [
                'call_id' => (int) $row['id'], 'conversation_id' => (int) $row['conversation_id'], 'type' => $row['type'],
                'caller_name' => $row['full_name'], 'caller_avatar_color' => $row['avatar_color'], 'caller_avatar_photo' => $row['avatar_photo'], 'caller_verified' => (bool) $row['is_verified'],
            ]]);
        }

        case 'set_app_lock_pin': {
            check_csrf();
            $pin = trim($_POST['pin'] ?? '');
            if (!preg_match('/^\d{4}$/', $pin)) json_response(['ok' => false, 'message' => 'پین باید دقیقاً ۴ رقم باشد']);
            $hash = password_hash($pin, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE users SET app_lock_pin_hash = ? WHERE id = ?")->execute([$hash, $myId]);
            json_response(['ok' => true]);
        }

        case 'remove_app_lock_pin': {
            check_csrf();
            $pdo->prepare("UPDATE users SET app_lock_pin_hash = NULL WHERE id = ?")->execute([$myId]);
            json_response(['ok' => true]);
        }

        case 'verify_app_lock_pin': {
            check_csrf();
            $pin = trim($_POST['pin'] ?? '');
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
            $limitKey = 'applock:' . $myId;
            // فیکس امنیتی مهم: پین ۴ رقمی فقط ۱۰٬۰۰۰ حالت داره و قبلاً هیچ محدودیت تلاشی نداشت،
            $limitMsg = check_login_rate_limit($limitKey, $ip);
            if ($limitMsg !== null) json_response(['ok' => false, 'message' => $limitMsg]);

            $stmt = $pdo->prepare("SELECT app_lock_pin_hash FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$myId]);
            $hash = $stmt->fetchColumn();
            if (!$hash || !password_verify($pin, $hash)) {
                record_failed_login($limitKey, $ip);
                json_response(['ok' => false, 'message' => 'پین اشتباه است']);
            }
            clear_login_attempts($limitKey);
            json_response(['ok' => true]);
        }

        case 'request_2fa_enable': {
            check_csrf();
            if (!otp_is_enabled()) json_response(['ok' => false, 'message' => 'ارسال پیامک روی این سایت فعال نیست، امکان فعال‌سازی تایید دو مرحله‌ای وجود ندارد.']);
            if (!is_real_phone((string) $me['phone'])) json_response(['ok' => false, 'message' => 'این حساب شماره موبایل ندارد؛ تایید دو مرحله‌ای پیامکی برایش در دسترس نیست.']);
            $stmt = $pdo->prepare("SELECT phone, two_factor_enabled FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$myId]);
            $u = $stmt->fetch();
            if ((int) $u['two_factor_enabled'] === 1) json_response(['ok' => false, 'message' => 'تایید دو مرحله‌ای از قبل فعال است.']);
            $r = issue_otp($u['phone'], '2fa_enable');
            if (!$r['ok']) json_response($r);
            $r['phone_masked'] = substr($u['phone'], 0, 4) . '***' . substr($u['phone'], -3);
            json_response($r);
        }

        case 'confirm_2fa_enable': {
            check_csrf();
            $code = trim($_POST['code'] ?? '');
            $stmt = $pdo->prepare("SELECT phone FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$myId]);
            $phone = $stmt->fetchColumn();
            $r = verify_otp_code($phone, $code);
            if (!$r['ok']) json_response($r);
            $pdo->prepare("UPDATE users SET two_factor_enabled = 1 WHERE id = ?")->execute([$myId]);
            json_response(['ok' => true]);
        }

        case 'disable_2fa': {
            check_csrf();
            $password = (string) ($_POST['password'] ?? '');
            $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$myId]);
            $hash = $stmt->fetchColumn();
            if (!$hash || !password_verify($password, $hash)) {
                json_response(['ok' => false, 'message' => 'رمز عبور اشتباه است']);
            }
            $pdo->prepare("UPDATE users SET two_factor_enabled = 0 WHERE id = ?")->execute([$myId]);
            json_response(['ok' => true]);
        }

        case 'get_privacy_extra':
        case 'set_privacy_extra': {
            if ($action === 'set_privacy_extra') {
                check_csrf();
                $hide = !empty($_POST['hide_read_receipts']) ? 1 : 0;
                $allow = ($_POST['allow_group_add'] ?? 'everyone') === 'nobody' ? 'nobody' : 'everyone';
                $pdo->prepare("UPDATE users SET hide_read_receipts = ?, allow_group_add = ? WHERE id = ?")->execute([$hide, $allow, $myId]);
            }
            $q = $pdo->prepare("SELECT hide_read_receipts, allow_group_add FROM users WHERE id = ? LIMIT 1");
            $q->execute([$myId]);
            $r = $q->fetch();
            json_response(['ok' => true, 'hide_read_receipts' => (int) $r['hide_read_receipts'], 'allow_group_add' => $r['allow_group_add']]);
        }

        case 'logout': {
            check_csrf();
            if (!empty($_SESSION['session_token'])) {
                $pdo->prepare("DELETE FROM user_sessions WHERE session_token = ?")->execute([$_SESSION['session_token']]);
            }
            $_SESSION = [];
            session_destroy();
            json_response(['ok' => true, 'redirect' => 'auth.php']);
        }

        case 'list_sessions': {
            $stmt = $pdo->prepare("SELECT id, device_label, ip_address, created_at, last_active_at, session_token FROM user_sessions WHERE user_id = ? ORDER BY last_active_at DESC");
            $stmt->execute([$myId]);
            $rows = $stmt->fetchAll();
            $currentToken = $_SESSION['session_token'] ?? null;
            $sessions = array_map(function ($r) use ($currentToken) {
                return [
                    'id' => (int) $r['id'],
                    'device_label' => $r['device_label'] ?: 'دستگاه نامشخص',
                    'ip_address' => $r['ip_address'],
                    'created_at' => $r['created_at'],
                    'last_active_at' => $r['last_active_at'],
                    'is_current' => $currentToken !== null && hash_equals($r['session_token'], $currentToken),
                ];
            }, $rows);
            json_response(['ok' => true, 'sessions' => $sessions]);
        }

        case 'revoke_session': {
            check_csrf();
            $sessionId = (int) ($_POST['session_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT session_token FROM user_sessions WHERE id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$sessionId, $myId]);
            $row = $stmt->fetch();
            if (!$row) json_response(['ok' => false, 'error' => 'not_found'], 404);
            $pdo->prepare("DELETE FROM user_sessions WHERE id = ?")->execute([$sessionId]);
            $wasCurrent = !empty($_SESSION['session_token']) && hash_equals($row['session_token'], $_SESSION['session_token']);
            json_response(['ok' => true, 'was_current' => $wasCurrent]);
        }

        case 'revoke_all_other_sessions': {
            check_csrf();
            $currentToken = $_SESSION['session_token'] ?? '';
            $stmt = $pdo->prepare("DELETE FROM user_sessions WHERE user_id = ? AND session_token != ?");
            $stmt->execute([$myId, $currentToken]);
            json_response(['ok' => true]);
        }

        default:
            json_response(['ok' => false, 'error' => 'unknown_action'], 400);
    }
    exit;
}

$csrf = csrf_token();
$siteName = setting('site_name', 'یونیک چت');
$emptyTitle = setting('empty_state_title', 'یونیک چت');
$emptyText = setting('empty_state_text', 'یک گفتگو را از فهرست انتخاب کنید یا با دکمهٔ بالا گفتگوی جدیدی شروع کنید.');

$iceServers = webrtc_ice_servers((int) $me['id']);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="csrf" content="<?php echo $csrf; ?>">
<?php $tgMode = (string) ($me['theme_mode'] ?? 'auto'); ?>
<style id="tg-early">html{background:<?= $tgMode === 'dark' ? '#000' : '#dce8f3' ?>}<?php if ($tgMode === 'auto'): ?>@media (prefers-color-scheme:dark){html{background:#000}}<?php endif; ?>
#tgSplash{position:fixed;inset:0;z-index:99999;display:flex;flex-direction:column;overflow:hidden;direction:rtl;padding:env(safe-area-inset-top,0) 0 env(safe-area-inset-bottom,0);<?php if ($tgMode === 'dark'): ?>--tx:#fff;--gl:rgba(255,255,255,.05);--glb:rgba(255,255,255,.10);--sk:rgba(255,255,255,.11);--skh:rgba(255,255,255,.15);background:radial-gradient(60% 42% at 12% 0%,rgba(242,189,58,.20),transparent 72%),radial-gradient(55% 45% at 100% 100%,rgba(201,138,18,.18),transparent 72%),#000<?php else: ?>--tx:#10212f;--gl:rgba(255,255,255,.62);--glb:rgba(255,255,255,.85);--sk:rgba(30,60,90,.09);--skh:rgba(255,255,255,.9);background:radial-gradient(circle at 18% 8%,rgba(242,189,58,.30),transparent 46%),radial-gradient(circle at 88% 62%,rgba(150,120,230,.22),transparent 52%),linear-gradient(165deg,#e3eef9,#dce8f3 60%,#e6eef6)<?php endif; ?>}
<?php if ($tgMode === 'auto'): ?>@media (prefers-color-scheme:dark){#tgSplash{--tx:#fff;--gl:rgba(255,255,255,.05);--glb:rgba(255,255,255,.10);--sk:rgba(255,255,255,.11);--skh:rgba(255,255,255,.15);background:radial-gradient(60% 42% at 12% 0%,rgba(242,189,58,.20),transparent 72%),radial-gradient(55% 45% at 100% 100%,rgba(201,138,18,.18),transparent 72%),#000}}<?php endif; ?>
#tgSplash .yt-bar{position:absolute;top:env(safe-area-inset-top,0px);left:0;right:0;height:3px;z-index:3;overflow:hidden}
#tgSplash .yt-bar i{display:block;height:100%;width:0;border-radius:0 3px 3px 0;background:linear-gradient(90deg,#F2BD3A,#C98A12);box-shadow:0 0 10px rgba(242,189,58,.75);animation:ytLoad 3s cubic-bezier(.08,.75,.2,1) forwards}
#tgSplash.done .yt-bar i{animation:none;width:100%;transition:width .18s ease-out}
@keyframes ytLoad{0%{width:0}40%{width:62%}100%{width:93%}}
#tgSplash .sk{position:relative;overflow:hidden;display:block;background:var(--sk)}
#tgSplash .sk::after{content:'';position:absolute;inset:0;background:linear-gradient(100deg,transparent 30%,var(--skh) 50%,transparent 70%);background-size:220% 100%;animation:tgSkSh 1.5s ease-in-out infinite}
@keyframes tgSkSh{from{background-position:120% 0}to{background-position:-120% 0}}
#tgSplash .sk-side{display:flex;flex-direction:column;flex:1;min-width:0;min-height:0}
#tgSplash .sk-hero{display:none}
@media (min-width:861px){
  #tgSplash{flex-direction:row}
  #tgSplash .sk-side{flex:0 0 400px;width:400px;border-inline-end:1px solid var(--glb);background:rgba(255,255,255,.015)}
  #tgSplash .sk-tabs{display:none !important}
  #tgSplash .sk-hero{display:flex;flex:1;flex-direction:column;align-items:center;justify-content:center;gap:10px;color:var(--tx,#fff)}
  #tgSplash .sk-hero h2{margin:14px 0 0;font-size:30px;font-weight:900;letter-spacing:-.3px;background:linear-gradient(90deg,#F2BD3A,#C98A12);-webkit-background-clip:text;background-clip:text;color:transparent}
  #tgSplash .sk-hero p{margin:0;font-size:14px;opacity:.55}
  #tgSplash .sk-logo{position:relative;width:104px;height:104px;border-radius:30px;display:flex;align-items:center;justify-content:center;color:#fff;background:none;box-shadow:0 0 60px rgba(242,189,58,.4),0 0 120px rgba(201,138,18,.22)}
  #tgSplash .sk-logo svg{width:52px;height:52px;position:relative;z-index:2;animation:skPulse 2s ease-in-out infinite}
  #tgSplash .sk-logo b{position:absolute;inset:0;border-radius:30px;border:2px solid rgba(242,189,58,.55);animation:skRing 2.4s ease-out infinite}
  #tgSplash .sk-logo b:nth-child(2){animation-delay:1.2s}
}
@keyframes skPulse{0%,100%{transform:scale(1)}50%{transform:scale(1.08)}}
@keyframes skRing{from{transform:scale(1);opacity:.8}to{transform:scale(1.9);opacity:0}}
#tgSplash .sk-top{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 16px 10px}
#tgSplash .sk-pill{width:42px;height:42px;border-radius:50%}
#tgSplash .sk-title{width:110px;height:18px;border-radius:9px}
#tgSplash .sk-search{height:40px;border-radius:20px;margin:4px 16px 12px}
#tgSplash .sk-list{flex:1;overflow:hidden;padding:2px 12px 0}
#tgSplash .sk-row{display:flex;align-items:center;gap:12px;padding:10px 12px;margin-bottom:8px;border-radius:20px;background:var(--gl);border:1px solid var(--glb);-webkit-backdrop-filter:blur(18px) saturate(1.4);backdrop-filter:blur(18px) saturate(1.4)}
#tgSplash .sk-av{width:52px;height:52px;border-radius:50%;flex-shrink:0}
#tgSplash .sk-ln{flex:1;display:flex;flex-direction:column;gap:9px}
#tgSplash .sk-l1{height:12px;border-radius:6px}
#tgSplash .sk-l2{height:10px;border-radius:5px}
#tgSplash .sk-tabs{display:flex;justify-content:space-around;align-items:center;margin:6px 14px 12px;padding:10px 20px;border-radius:30px;background:var(--gl);border:1px solid var(--glb);-webkit-backdrop-filter:blur(18px);backdrop-filter:blur(18px)}
#tgSplash .sk-tab{width:46px;height:32px;border-radius:12px}
@media (prefers-reduced-motion:reduce){#tgSplash .sk::after{animation:none}}
#tgSplash .sk-aurora{position:absolute;inset:-25%;z-index:0;pointer-events:none;filter:blur(64px) saturate(1.35)}
#tgSplash .sk-aurora i{position:absolute;display:block;border-radius:50%;will-change:transform}
#tgSplash .sk-aurora i:nth-child(1){width:62vmax;height:62vmax;left:-6%;top:-4%;background:#F2BD3A;opacity:.34;animation:skDr1 15s ease-in-out infinite alternate}
#tgSplash .sk-aurora i:nth-child(2){width:56vmax;height:56vmax;right:-8%;bottom:-6%;background:#C98A12;opacity:.30;animation:skDr2 19s ease-in-out infinite alternate}
#tgSplash .sk-aurora i:nth-child(3){width:38vmax;height:38vmax;left:34%;top:40%;background:#8a5d00;opacity:.16;animation:skDr3 23s ease-in-out infinite alternate}
@keyframes skDr1{to{transform:translate(18vmax,12vmax) scale(1.2)}}
@keyframes skDr2{to{transform:translate(-16vmax,-14vmax) scale(1.15)}}
@keyframes skDr3{to{transform:translate(-14vmax,8vmax) scale(.8)}}
#tgSplash .sk-side{position:relative;z-index:1}
#tgSplash .sk-hero{display:flex;position:absolute;inset:0;z-index:3;flex-direction:column;align-items:center;justify-content:center;gap:0;pointer-events:none;color:var(--tx,#fff);padding-bottom:5vh;transition:transform .38s cubic-bezier(.5,0,.9,.4),opacity .3s ease-in}
#tgSplash.done .sk-hero{transform:scale(1.18);opacity:0}
#tgSplash .sk-logo{position:relative;width:96px;height:96px;border-radius:28px;display:flex;align-items:center;justify-content:center;color:#fff;
  background:linear-gradient(145deg,#38b6f5 0%,#5a6cff 58%,#9a63ff 100%);
  box-shadow:0 18px 50px -10px rgba(242,189,58,.65),0 0 90px rgba(201,138,18,.35),inset 0 1px 0 rgba(255,255,255,.45),inset 0 -10px 22px rgba(30,20,120,.25);
  animation:skPop .8s cubic-bezier(.34,1.56,.64,1) both,skFloat2 4.5s ease-in-out .8s infinite}
#tgSplash .sk-logo::before{content:'';position:absolute;inset:0;border-radius:28px;overflow:hidden;
  background:linear-gradient(115deg,transparent 35%,rgba(255,255,255,.55) 50%,transparent 65%);background-size:260% 100%;background-position:130% 0;animation:skGloss 2.8s ease-in-out 1s infinite}
#tgSplash .sk-logo svg{width:50px;height:50px;position:relative;z-index:2;filter:drop-shadow(0 3px 6px rgba(20,10,90,.35));animation:skPulse 2.2s ease-in-out infinite}
#tgSplash .sk-logo b{position:absolute;inset:0;border-radius:28px;border:2px solid rgba(90,140,255,.55);animation:skRing 2.6s ease-out infinite}
#tgSplash .sk-logo b:nth-child(2){animation-delay:1.3s}
#tgSplash .sk-orbit{position:absolute;inset:-22px;border-radius:50%;text-decoration:none;
  background:conic-gradient(from 0deg,transparent 0 62%,rgba(242,189,58,.0) 62%,#F2BD3A 88%,#ffe08a 100%);
  -webkit-mask:radial-gradient(farthest-side,transparent calc(100% - 3px),#000 calc(100% - 2.5px));mask:radial-gradient(farthest-side,transparent calc(100% - 3px),#000 calc(100% - 2.5px));
  animation:skSpin 1.5s linear infinite;opacity:.95}
#tgSplash .sk-hero h2{margin:34px 0 0;font-size:31px;font-weight:900;letter-spacing:-.2px;line-height:1.3;
  background:linear-gradient(90deg,#F2BD3A,#C98A12,#F2BD3A,#C98A12);background-size:300% 100%;-webkit-background-clip:text;background-clip:text;color:transparent;
  animation:skRise2 .7s .25s cubic-bezier(.2,.8,.2,1) both,skTitle 4s linear 1s infinite}
#tgSplash .sk-hero p{margin:10px 0 0;font-size:14px;opacity:.62;min-height:20px;transition:opacity .18s ease;animation:skRise2 .7s .4s cubic-bezier(.2,.8,.2,1) both}
#tgSplash .sk-bar{width:150px;height:4px;border-radius:4px;margin-top:20px;background:var(--sk);position:relative;overflow:hidden;animation:skRise2 .7s .5s cubic-bezier(.2,.8,.2,1) both}
#tgSplash .sk-bar i{position:absolute;top:0;left:0;height:100%;width:42%;border-radius:4px;background:linear-gradient(90deg,#F2BD3A,#C98A12);box-shadow:0 0 10px rgba(242,189,58,.7);animation:skBar 1.4s cubic-bezier(.5,0,.5,1) infinite}
@keyframes skPop{from{transform:scale(.4) rotate(-14deg);opacity:0}to{transform:none;opacity:1}}
@keyframes skFloat2{0%,100%{transform:translateY(0)}50%{transform:translateY(-7px)}}
@keyframes skGloss{0%{background-position:130% 0}55%,100%{background-position:-60% 0}}
@keyframes skSpin{to{transform:rotate(360deg)}}
@keyframes skTitle{to{background-position:-300% 0}}
@keyframes skRise2{from{transform:translateY(14px);opacity:0}to{transform:none;opacity:1}}
@keyframes skBar{0%{transform:translateX(-110%)}100%{transform:translateX(260%)}}
@media (max-width:860px){
  #tgSplash .sk-side{opacity:.5;filter:blur(1.6px);-webkit-mask-image:linear-gradient(180deg,#000 0%,rgba(0,0,0,.55) 55%,rgba(0,0,0,.2) 100%);mask-image:linear-gradient(180deg,#000 0%,rgba(0,0,0,.55) 55%,rgba(0,0,0,.2) 100%)}
}
<?php if ($tgMode === 'light'): ?>#tgSplash .sk-aurora i{opacity:.42 !important}#tgSplash .sk-aurora i:nth-child(3){opacity:.22 !important}<?php endif; ?>
@media (prefers-reduced-motion:reduce){#tgSplash .sk-aurora i,#tgSplash .sk-logo,#tgSplash .sk-logo::before,#tgSplash .sk-logo b,#tgSplash .sk-logo svg,#tgSplash .sk-orbit,#tgSplash .sk-hero h2,#tgSplash .sk-bar i{animation:none !important}}
</style>
<?php
foreach ([[440,956,3],[402,874,3],[430,932,3],[393,852,3],[428,926,3],[390,844,3],[375,812,3],[414,896,3],[414,896,2],[414,736,3],[375,667,2],[320,568,2]] as [$sw, $sh, $sr]) {
    foreach (['light' => 'light', 'dark' => 'dark'] as $sm) {
        $sf = "assets/splash/ios-{$sw}x{$sh}x{$sr}-{$sm}.png";
        if (!is_file(__DIR__ . '/' . $sf)) continue;
        echo '<link rel="apple-touch-startup-image" href="' . $sf . '" media="(device-width: ' . $sw . 'px) and (device-height: ' . $sh . 'px) and (-webkit-device-pixel-ratio: ' . $sr . ') and (orientation: portrait) and (prefers-color-scheme: ' . $sm . ')">' . "\n";
    }
}
?>
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="<?= $tgMode === 'dark' ? 'black' : ($tgMode === 'light' ? 'default' : 'black-translucent') ?>">
<meta name="theme-color" id="themeColorMeta" content="<?php
    $accentMap = ['sky'=>'#2AABEE','leaf'=>'#25D366','rose'=>'#e0578a','violet'=>'#8b5cf6','amber'=>'#e8912b','slate'=>'#5b7285','gold'=>'#F2BD3A'];
    echo $accentMap[$me['theme_accent']] ?? '#F2BD3A';
?>">
<link rel="icon" type="image/x-icon" href="index.php?action=favicon_ico">
<link rel="icon" type="image/png" sizes="32x32" href="index.php?action=app_icon&size=96">
<link rel="apple-touch-icon" href="index.php?action=app_icon&size=192">
<link rel="manifest" href="index.php?action=manifest" crossorigin="use-credentials">
<title><?php echo h($siteName); ?></title>
<style>
@font-face{font-family:'Vazirmatn';font-style:normal;font-weight:100 900;font-display:swap;src:url('assets/Vazirmatn-Variable.woff2') format('woff2');}
<?php echo app_css(); ?>
html{ height:100%; overscroll-behavior:none; -webkit-text-size-adjust:100%; text-size-adjust:100%; }
body{ overflow:hidden; height:100%; overscroll-behavior:none; -webkit-text-size-adjust:100%; text-size-adjust:100%; max-width:100vw; }
button, .icon-btn, .chat-item, .contact-row, .settings-row, .theme-swatch, .wp-swatch, .photo-thumb{ touch-action: manipulation; }
img, video, canvas, svg{ max-width:100%; }
.dropdown, .attach-menu, .context-menu{ max-width: calc(100vw - 16px); }
.emoji-picker{ max-width: calc(100vw - 16px); }
</style>
<style>
.app{
  display:flex; height:100vh; height:100dvh; height: var(--app-height, 100dvh); width:100vw; background: var(--bg-app);
  position: relative; overflow: hidden;
}

.sidebar{
  width: var(--sidebar-w); min-width: var(--sidebar-w); height:100%;
  background: var(--bg-sidebar); border-inline-start: 1px solid var(--border);
  display:flex; flex-direction:column; transition: transform var(--speed);
}
.sidebar-header{
  height: var(--header-h); display:flex; align-items:center; gap:8px; padding: 0 10px;
  flex-shrink:0;
}
.brand{ display:flex; align-items:center; gap:8px; padding-inline-start:2px; }
.brand-mark{
  width:34px; height:34px; border-radius:10px; flex-shrink:0;
  background: linear-gradient(135deg, var(--accent), var(--accent-2));
  display:flex; align-items:center; justify-content:center; color:#fff;
}
.brand-mark svg{ width:19px; height:19px; }
.brand-name{ font-weight:700; font-size:16.5px; white-space:nowrap; }

.search-box{
  flex:1; display:flex; align-items:center; gap:6px; background: var(--input-bg);
  border-radius: 20px; padding: 0 12px; height:38px; min-width:0;
}
.search-box svg{ width:17px; height:17px; color: var(--text-2); flex-shrink:0; }
.search-box input{ flex:1; height:100%; font-size:14px; min-width:0; }
.search-box input::placeholder{ color: var(--text-3); }
.theme-quick-toggle{ position:relative; }
.theme-quick-toggle svg{ position:absolute; top:9px; inset-inline-start:9px; transition: transform .4s var(--ease), opacity .3s var(--ease); width:20px; height:20px; }
.theme-quick-toggle .sun-ico{ opacity:1; transform: rotate(0deg) scale(1); }
.theme-quick-toggle .moon-ico{ opacity:0; transform: rotate(-90deg) scale(.4); }
body[data-mode="dark"] .theme-quick-toggle .sun-ico{ opacity:0; transform: rotate(90deg) scale(.4); }
body[data-mode="dark"] .theme-quick-toggle .moon-ico{ opacity:1; transform: rotate(0deg) scale(1); }

.folder-bar{ display:flex; gap:6px; padding:6px 10px; overflow-x:auto; flex-shrink:0; scrollbar-width:none; border-bottom:1px solid var(--border,rgba(128,128,128,.15)); }
.folder-bar::-webkit-scrollbar{ display:none; }
.folder-chip{ flex-shrink:0; border:0; background:var(--input-bg); color:var(--text-2); padding:5px 13px; border-radius:16px; font:inherit; font-size:13px; font-weight:600; cursor:pointer; white-space:nowrap; }
.folder-chip.active{ background:var(--accent); color:#fff; }
.folder-chip.add{ padding:5px 10px; }
.chat-list{ flex:1; overflow-y:auto; padding: 4px 0; -webkit-overflow-scrolling:touch; overscroll-behavior:contain; }
.section-label{
  font-size:12.5px; color: var(--text-2); padding: 10px 16px 6px; font-weight:600;
}

.chat-item{
  display:flex; align-items:center; gap:12px; padding: 9px 14px; cursor:pointer;
  position:relative; transition: background var(--speed) var(--ease), transform .15s var(--ease);
  border-radius: 10px; margin: 1px 6px; width: calc(100% - 12px);
}
.chat-item:hover{ background: var(--hover); }
.chat-item.active{ background: var(--active); }
.chat-item .more-btn{ position:absolute; inset-inline-end:8px; top:50%; transform:translateY(-50%);
  width:30px; height:30px; opacity:0; transition:opacity var(--speed); background: var(--hover); border-radius:50%; }
.chat-item:hover .more-btn{ opacity:1; }
.chat-item .more-btn svg{ width:16px;height:16px; }

.avatar{
  width:52px; height:52px; border-radius:50%; flex-shrink:0; position:relative; overflow:hidden;
  display:flex; align-items:center; justify-content:center; color:#fff; font-weight:600; font-size:18px;
  user-select:none; box-shadow: inset 0 0 0 2px rgba(255,255,255,.14), 0 2px 6px rgba(0,0,0,.12);
}
.avatar.sm{ width:38px; height:38px; font-size:14px; }
.avatar.xl{ width:84px; height:84px; font-size:30px; }
.avatar .online-dot{
  position:absolute; inset-inline-end:1px; bottom:1px; width:13px; height:13px; border-radius:50%;
  background:#4CD964; border:2.5px solid var(--bg-sidebar); box-shadow: 0 0 0 2px rgba(76,217,100,.25);
}
.avatar.saved-icon{ background: linear-gradient(135deg, var(--accent), var(--accent-2)); }
.avatar img{ width:100%; height:100%; border-radius:50%; object-fit:cover; position:absolute; inset:0; }
.avatar.saved-icon svg{ width:24px; height:24px; }

.chat-item-body{ flex:1; min-width:0; }
.chat-item-top{ display:flex; align-items:baseline; justify-content:space-between; gap:6px; }
.chat-item-name{ font-size:15px; font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; display:flex; align-items:center; gap:4px; }
.chat-item-name svg.pin{ width:13px; height:13px; color: var(--text-3); flex-shrink:0; }
.chat-item-time{ font-size:12px; color: var(--text-3); flex-shrink:0; }
.chat-item-time.unread-time{ color: var(--accent); font-weight:600; }
.chat-item-bottom{ display:flex; align-items:center; justify-content:space-between; gap:8px; margin-top:2px; }
.chat-item-msg{ font-size:13.5px; color: var(--text-2); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; display:flex; align-items:center; gap:4px; min-width:0; }
.chat-item-msg .tick{ flex-shrink:0; width:16px; height:16px; }
.chat-item-msg .tick.read{ color: var(--tick-read); }
.chat-item-msg.typing{ color: var(--accent); font-weight:500; }
.chat-item-badges{ display:flex; align-items:center; gap:5px; flex-shrink:0; }
.mute-ico{ width:15px; height:15px; color: var(--text-3); }

.chat-item-skeleton{ display:flex; align-items:center; gap:12px; padding:9px 14px; margin:1px 6px; }
.sk-avatar, .sk-line{ position:relative; overflow:hidden; background: var(--input-bg); border-radius:8px; }
.sk-avatar{ width:52px; height:52px; border-radius:50%; flex-shrink:0; }
.sk-lines{ flex:1; display:flex; flex-direction:column; gap:8px; }
.sk-line{ height:11px; border-radius:6px; }
.sk-line.w60{ width:60%; }
.sk-line.w40{ width:40%; }
.sk-line.w85{ width:85%; }
.sk-avatar::after, .sk-line::after{
  content:''; position:absolute; inset:0;
  background: linear-gradient(100deg, transparent 30%, color-mix(in srgb, var(--text-1) 8%, transparent) 50%, transparent 70%);
  background-size: 220% 100%; animation: ecShimmer 1.5s ease-in-out infinite;
}
.unread-badge{
  min-width:20px; height:20px; padding:0 6px; border-radius:10px; background: var(--accent); color:#fff;
  font-size:11.5px; font-weight:700; display:flex; align-items:center; justify-content:center;
  box-shadow: 0 3px 8px -2px color-mix(in srgb, var(--accent) 60%, transparent);
}
.unread-badge.muted{ background: var(--text-3); box-shadow:none; }

.chat-area{ flex:1; height:100%; display:flex; flex-direction:column; min-width:0; position:relative; }

.empty-state{
  flex:1; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:18px;
  background: var(--bg-chat); text-align:center; padding: 20px;
}
.empty-state .glyph{
  width:120px; height:120px; border-radius:50%; background: linear-gradient(135deg, var(--accent-soft), transparent);
  display:flex; align-items:center; justify-content:center; color: var(--accent);
  box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--accent) 18%, transparent);
}
.empty-state .glyph svg{ width:56px; height:56px; }
.empty-state h2{ font-size:21px; font-weight:700; letter-spacing:-.2px; }
.empty-state p{ color: var(--text-2); font-size:14px; max-width:320px; line-height:1.9; }

.chat-window{ flex:1; display:flex; flex-direction:column; min-height:0; position:relative; }

.chat-header{
  height: var(--header-h); border-bottom:1px solid var(--border); display:flex; align-items:center;
  gap:10px; padding: 0 14px; flex-shrink:0; background: var(--bg-sidebar); position:relative; z-index:2;
}
.back-btn{ display:none; }
.chat-header .who{ flex:1; display:flex; align-items:center; gap:10px; cursor:pointer; min-width:0; }
.chat-header .who-text{ min-width:0; }
.chat-header .who-name{ font-size:15.5px; font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.chat-header .who-status{ font-size:12.5px; color: var(--text-2); }
.chat-header .who-status.online{ color: var(--accent); }
.chat-header-actions{ display:flex; align-items:center; gap:2px; }

.messages{
  flex:1; overflow-y:auto; background: var(--bg-chat); padding: 16px 4% 14px;
  display:flex; flex-direction:column; gap:2px;
  background-image: radial-gradient(var(--border) .6px, transparent .6px);
  background-size: 16px 16px;
  -webkit-overflow-scrolling:touch; overscroll-behavior:contain;
}
.date-sep{ align-self:center; margin: 10px 0; padding:5px 13px; border-radius:12px; background: var(--bg-panel);
  color: var(--text-2); font-size:12.5px; box-shadow: var(--shadow-1); }

.older-loading-indicator{ align-self:center; margin:10px 0; padding:6px 14px; border-radius:12px; background: var(--bg-panel); color: var(--text-2); font-size:12px; }

.jump-to-bottom-btn{
  position:absolute; bottom:76px; left:16px; width:42px; height:42px; border-radius:50%;
  background: var(--bg-panel); box-shadow: var(--shadow-2); border:1px solid var(--border);
  display:none; align-items:center; justify-content:center; cursor:pointer; z-index:5;
  transition: transform .15s;
}
.jump-to-bottom-btn.show{ display:flex; }
.jump-to-bottom-btn:active{ transform: scale(.92); }
.jump-to-bottom-btn svg{ width:20px; height:20px; color: var(--text-2); }
.jump-to-bottom-btn .jtb-badge{
  position:absolute; top:-4px; left:-4px; min-width:18px; height:18px; padding:0 4px; border-radius:9px;
  background: var(--accent); color:#fff; font-size:10.5px; font-weight:700; display:none;
  align-items:center; justify-content:center; line-height:1;
}
.jump-to-bottom-btn .jtb-badge.show{ display:flex; }

.msg-row{ display:flex; margin: 3px 0; max-width:100%; }
.msg-row.out{ justify-content:flex-end; }
.msg-row.in{ justify-content:flex-start; }

.bubble{
  max-width:min(72%, 520px); padding: 7px 10px; border-radius: var(--radius-lg);
  position:relative; box-shadow: var(--shadow-1); font-size:14.5px; line-height:1.65;
  animation: pop .22s var(--ease);
}
@keyframes pop{ from{ transform: scale(.92) translateY(4px); opacity:0;} to{ transform:scale(1) translateY(0); opacity:1;} }
.destruct-badge{
  position:absolute; top:-7px; inset-inline-start:-7px; width:20px; height:20px; border-radius:50%;
  background: var(--accent); color:#fff; display:flex; align-items:center; justify-content:center;
  box-shadow: 0 2px 6px rgba(0,0,0,.25);
}
.destruct-badge svg{ width:12px; height:12px; }
.is-scheduled-msg .bubble{ opacity:.75; }
.scheduled-tag{ display:flex; align-items:center; gap:5px; font-size:11px; font-weight:600; color: var(--accent); margin-bottom:4px; }
.scheduled-tag svg{ width:13px; height:13px; flex-shrink:0; }
.msg-row.out .bubble{ background: var(--bubble-out); color: var(--bubble-out-text); border-start-end-radius:4px; }
.msg-row.in .bubble{ background: var(--bubble-in); color: var(--bubble-in-text); border-start-start-radius:4px; }
.bubble .sender-name{ font-size:12.5px; font-weight:700; color: var(--accent); margin-bottom:2px; cursor:pointer; width:fit-content; }
.bubble .sender-name:hover{ text-decoration: underline; }
.bubble .b-text{ white-space:pre-wrap; word-break:break-word; }
.bubble .meta{ display:flex; align-items:center; justify-content:flex-end; gap:3px; margin-top:3px; float:inline-end;
  margin-inline-start:8px; }
.bubble .b-time{ font-size:11px; color: var(--text-2); opacity:.8; white-space:nowrap; }
.bubble .tick{ width:16px; height:16px; color: var(--text-2); }
.bubble .tick.read{ color: var(--tick-read); }

.bubble.media{ padding:5px; }
.bubble .img-ph{
  width: 240px; height:170px; border-radius:10px; display:flex; align-items:center; justify-content:center;
  background: linear-gradient(135deg, var(--accent-soft), var(--border)); color: var(--accent);
}
.bubble .img-ph svg{ width:40px;height:40px; }
.bubble .img-cap{ padding: 6px 4px 2px; font-size:14px; }

.bubble.voice-bubble{ min-width:230px; }
.voice-player{ display:flex; align-items:center; gap:8px; padding:4px 2px; }
.voice-play-btn{ width:34px; height:34px; border-radius:50%; background: var(--accent); color:#fff; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
.voice-play-btn svg{ width:16px; height:16px; }
.voice-progress{ flex:1; height:4px; border-radius:2px; background: color-mix(in srgb, currentColor 20%, transparent); position:relative; cursor:pointer; min-width:60px; }
.voice-progress-fill{ position:absolute; inset-inline-start:0; top:0; bottom:0; width:0%; border-radius:2px; background: var(--accent); }
.voice-time{ font-size:11.5px; color: var(--text-2); flex-shrink:0; min-width:34px; text-align:center; }
.voice-speed-btn{ font-size:11px; font-weight:700; color: var(--accent); background: var(--accent-soft); border-radius:8px; padding:3px 7px; flex-shrink:0; }
.voice-play{ width:36px; height:36px; border-radius:50%; background: var(--accent); color:#fff; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
.voice-play svg{ width:16px; height:16px; }
.voice-wave{ flex:1; display:flex; align-items:center; gap:2px; height:26px; }
.voice-wave span{ width:3px; border-radius:2px; background: var(--text-3); }
.voice-dur{ font-size:11.5px; color: var(--text-2); flex-shrink:0; }

.bubble.doc{ display:flex; align-items:center; gap:10px; min-width:210px; }
.doc-ico{ width:40px; height:40px; border-radius:8px; background: var(--accent); color:#fff; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
.doc-ico svg{ width:19px;height:19px; }
.doc-name{ font-size:14px; font-weight:600; }
.doc-size{ font-size:12px; color: var(--text-2); }

.bubble.loc{ display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
.live-dot{ position:absolute; top:-2px; inset-inline-end:-2px; width:10px; height:10px; border-radius:50%; background:#ff4d4d; box-shadow:0 0 0 2px var(--bg-panel); animation: liveDotPulse 1.4s ease-in-out infinite; }
@keyframes liveDotPulse{ 0%,100%{ opacity:1; transform:scale(1);} 50%{ opacity:.5; transform:scale(1.3);} }
.stop-live-btn{ width:100%; margin-top:6px; padding:8px; border-radius:8px; background: var(--input-bg); color: var(--danger); font-size:12px; font-weight:600; }
.outbox-banner{ display:flex; align-items:center; justify-content:center; gap:8px; padding:8px; background: color-mix(in srgb, var(--accent) 12%, transparent); color: var(--accent); font-size:12.5px; font-weight:600; }
.outbox-banner svg{ width:15px; height:15px; }
.loc-ico{ width:44px; height:44px; border-radius:10px; background: linear-gradient(135deg,#8ec5fc,#e0c3fc); display:flex; align-items:center; justify-content:center; color:#2b3a55; flex-shrink:0; }

.bubble.poll-bubble{ min-width:230px; max-width:320px; }
.poll-question{ font-size:14.5px; font-weight:700; display:flex; align-items:center; gap:8px; margin-bottom:10px; }
.poll-question svg{ width:18px; height:18px; color: var(--accent); flex-shrink:0; }
.poll-options{ display:flex; flex-direction:column; gap:8px; }
.poll-option{
  position:relative; overflow:hidden; text-align:start; border-radius:10px; background: var(--input-bg);
  padding:10px 12px; font-size:13px; transition: transform .1s var(--ease);
}
.poll-option:active{ transform: scale(.98); }
.poll-option:disabled{ cursor:default; }
.poll-option-fill{ position:absolute; inset-inline-start:0; top:0; bottom:0; background: var(--accent-soft); transition: width .3s var(--ease); z-index:0; }
.poll-option-row{ position:relative; z-index:1; display:flex; align-items:center; justify-content:space-between; gap:8px; }
.poll-option.voted{ box-shadow: inset 0 0 0 1.5px var(--accent); }
.poll-footer{ display:flex; align-items:center; justify-content:space-between; gap:8px; margin-top:10px; font-size:11.5px; color: var(--text-2); }
.poll-close-btn{ color: var(--danger); font-weight:600; }
.loc-ico svg{ width:20px;height:20px; }

.typing-row{ display:flex; margin: 3px 0; }
.typing-bubble{
  background: var(--bubble-in); border-radius: var(--radius-lg); border-start-start-radius:4px;
  padding: 12px 14px; display:flex; gap:4px; box-shadow: var(--shadow-1);
}
.typing-bubble span{ width:6px; height:6px; border-radius:50%; background: var(--text-3); animation: bounce 1.1s infinite; }
.typing-bubble span:nth-child(2){ animation-delay:.15s; }
.typing-bubble span:nth-child(3){ animation-delay:.3s; }
@keyframes bounce{ 0%,60%,100%{ transform:translateY(0); opacity:.5;} 30%{ transform:translateY(-5px); opacity:1;} }

.unread-divider{ align-self:center; margin:10px 0; padding:4px 13px; border-radius:10px; background: var(--danger);
  color:#fff; font-size:12px; font-weight:600; }

.channel-readonly-notice{
  flex-shrink:0; display:flex; align-items:center; justify-content:center; gap:8px; padding:14px; background: var(--bg-sidebar);
  border-top:1px solid var(--border); color: var(--text-2); font-size:13px; text-align:center;
  padding-bottom: calc(14px + env(safe-area-inset-bottom));
}
.channel-readonly-notice svg{ width:17px; height:17px; flex-shrink:0; }

.pinned-msg-banner{
  display:flex; align-items:center; gap:10px; padding:9px 16px; background: var(--bg-panel);
  border-bottom:1px solid var(--border); cursor:pointer; flex-shrink:0;
}
.pinned-msg-banner svg{ width:18px; height:18px; color: var(--accent); flex-shrink:0; }
.pinned-msg-text{ flex:1; min-width:0; }
.pinned-msg-title{ font-size:11.5px; color: var(--accent); font-weight:600; }
.pinned-msg-snippet{ font-size:13px; color: var(--text-1); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }

.admin-log-row{ padding:8px 4px; border-bottom:1px solid var(--border); font-size:12.5px; }
.admin-log-row:last-child{ border-bottom:none; }
.admin-log-row .alog-main{ color: var(--text-1); }
.admin-log-row .alog-time{ color: var(--text-2); font-size:11px; margin-top:2px; }

.msg-view-count{ display:inline-flex; align-items:center; gap:3px; font-size:11px; color: var(--text-2); margin-inline-start:6px; }
.msg-view-count svg{ width:12px; height:12px; }

@keyframes reactionPop{ 0%{ transform:scale(1); } 40%{ transform:scale(1.35); } 100%{ transform:scale(1); } }
.reaction-pill.pop{ animation: reactionPop .28s ease; }

.chat-input-bar{
  flex-shrink:0; display:flex; align-items:flex-end; gap:6px; padding:8px 14px; background: var(--bg-sidebar);
  border-top:1px solid var(--border); position:relative;
}
.upload-progress-bar{ display:flex; align-items:center; gap:10px; padding:8px 14px; background: var(--bg-panel); border-top:1px solid var(--border); animation: pop .2s var(--ease); }
.upload-progress-thumb{ width:36px; height:36px; border-radius:8px; background: var(--input-bg) center/cover no-repeat; flex-shrink:0; }
.upload-progress-info{ flex:1; min-width:0; }
.upload-progress-name{ font-size:12px; color: var(--text-2); margin-bottom:4px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.upload-progress-track{ height:4px; border-radius:3px; background: var(--input-bg); overflow:hidden; }
.upload-progress-fill{ height:100%; width:0%; background: linear-gradient(90deg, var(--accent), var(--accent-2)); border-radius:3px; transition: width .15s linear; }
.upload-progress-pct{ font-size:12px; font-weight:700; color: var(--accent); flex-shrink:0; min-width:32px; text-align:center; }

.input-pill{
  flex:1; min-width:0; display:flex; align-items:flex-end; background: var(--input-bg); border-radius:22px; padding:4px 4px 4px 4px;
  min-height:44px; border:1.5px solid transparent; transition: border-color .18s var(--ease);
}
.input-pill:focus-within{ border-color: color-mix(in srgb, var(--accent) 45%, transparent); }
.input-pill textarea{
  flex:1; min-width:0; resize:none; max-height:120px; padding:10px 8px; font-size:14.5px; line-height:1.5; background:transparent;
}
.input-pill textarea::placeholder{ color: var(--text-3); }
.send-fab{
  width:44px; height:44px; border-radius:50%; background: linear-gradient(135deg, var(--accent), var(--accent-2)); color:#fff; display:flex; align-items:center;
  justify-content:center; flex-shrink:0; transition: transform .15s var(--ease), box-shadow .2s var(--ease);
  box-shadow: 0 6px 16px -4px color-mix(in srgb, var(--accent) 55%, transparent);
}
.send-fab:hover{ transform: scale(1.05); }
.send-fab:active{ transform: scale(.9); }
.send-fab svg{ width:20px; height:20px; }

.attach-menu{
  position:absolute; bottom:64px; inset-inline-start:12px; background: var(--bg-panel); border-radius:14px;
  box-shadow: var(--shadow-3); padding:8px; display:none; flex-direction:column; min-width:210px; z-index:40;
  border:1px solid var(--border); animation: pop .18s var(--ease);
}
.attach-menu.open{ display:flex; }
.attach-item{ display:flex; align-items:center; gap:12px; padding:9px 10px; border-radius:10px; font-size:14px; text-align:start; transition: background .15s var(--ease); }
.attach-item:hover{ background: var(--hover); }
.attach-item:active{ transform: scale(.97); }
.attach-item:hover .a-ico{ transform: scale(1.08); }
.attach-item .a-ico{ width:34px; height:34px; border-radius:9px; display:flex; align-items:center; justify-content:center; color:#fff; flex-shrink:0; transition: transform .15s var(--ease); }
.attach-item .a-ico svg{ width:18px; height:18px; }

.emoji-picker{
  position:absolute; bottom:64px; inset-inline-end:12px; background: var(--bg-panel); border-radius:14px;
  box-shadow: var(--shadow-3); padding:10px; display:none; width:280px; max-height:260px; overflow-y:auto; -webkit-overflow-scrolling:touch;
  grid-template-columns: repeat(7, 1fr); gap:2px; z-index:40; border:1px solid var(--border); animation: pop .18s var(--ease);
}
.emoji-picker.open{ display:grid; }
img.emoji{ height:1.2em; width:1.2em; margin:0 .05em 0 .1em; vertical-align:-0.2em; display:inline-block; }
.emoji-picker button img.emoji{ height:24px; width:24px; margin:0; vertical-align:middle; }
.emoji-react-bar img.emoji, .emoji-react-full img.emoji{ height:20px; width:20px; margin:0; vertical-align:middle; }
.reaction-pill img.emoji{ height:14px; width:14px; margin:0 2px; }

.emoji-picker button{ font-size:21px; padding:5px; border-radius:8px; transition: background .12s var(--ease), transform .12s var(--ease); }
.emoji-picker button:hover{ background: var(--hover); transform: scale(1.15); }
.emoji-picker button:active{ transform: scale(.9); }

@media (max-width: 860px){
  .emoji-picker{
    position:fixed; inset-inline:0; inset-inline-end:0; bottom:0; top:auto; width:100%; max-width:100%;
    border-radius:20px 20px 0 0; max-height:min(46vh, 360px); padding:8px 10px calc(10px + env(safe-area-inset-bottom));
    grid-template-columns: repeat(7, 1fr); gap:6px; box-shadow:0 -8px 30px rgba(0,0,0,.25);
  }
  .emoji-picker::before{
    content:''; grid-column:1 / -1; display:block; width:36px; height:4px; border-radius:3px; background: var(--border); margin:2px auto 8px;
  }
  .emoji-picker button{ font-size:24px; padding:9px 4px; }
}

.emoji-sheet-backdrop{ position:fixed; inset:0; background:rgba(0,0,0,.4); z-index:39; display:none; }
@media (max-width: 860px){ .emoji-sheet-backdrop.open{ display:block; } }

.overlay{ position:fixed; inset:0; background:rgba(0,0,0,.35); opacity:0; pointer-events:none; transition:opacity var(--speed); z-index:50; }
.overlay.show{ opacity:1; pointer-events:auto; }

.panel{
  position:fixed; top:0; bottom:0; inset-inline-start:0; width:min(400px, 92vw); background: var(--bg-panel);
  box-shadow: var(--shadow-3); transform: translateX(-105%); transition: transform .3s var(--ease); z-index:60;
  display:flex; flex-direction:column;
}
body[dir="rtl"] .panel{ transform: translateX(105%); }
.panel.open{ transform: translateX(0); }
body[dir="rtl"] .panel.open{ transform: translateX(0); }
.panel-header{ height: var(--header-h); display:flex; align-items:center; gap:12px; padding:0 14px; border-bottom:1px solid var(--border); flex-shrink:0; }
.panel-header h3{ font-size:16.5px; font-weight:700; }
.panel-body{ flex:1; overflow-y:auto; -webkit-overflow-scrolling:touch; overscroll-behavior:contain; }

.profile-block{ position:relative; display:flex; flex-direction:column; align-items:center; gap:4px; padding:0 20px 24px; overflow:hidden; }
.profile-banner{ position:absolute; top:0; inset-inline:0; height:104px; z-index:0; background: linear-gradient(135deg, var(--accent), var(--accent-2)); }
.profile-banner::after{ content:''; position:absolute; inset:0; background: radial-gradient(circle at 25% 15%, rgba(255,255,255,.3), transparent 60%); }
.profile-block .avatar.xl{ position:relative; z-index:1; margin-top:58px; width:96px; height:96px; font-size:32px; box-shadow: 0 0 0 5px var(--bg-panel), 0 14px 32px -10px rgba(0,0,0,.4); }
.profile-hero-name{ position:relative; z-index:1; font-size:18px; font-weight:800; letter-spacing:-.2px; margin-top:10px; }
.profile-hero-bio{ position:relative; z-index:1; font-size:13px; color: var(--text-2); max-width:270px; text-align:center; line-height:1.75; margin-top:2px; }
.photo-gallery{ display:flex; gap:10px; padding:4px 20px 18px; overflow-x:auto; }
.photo-thumb{ position:relative; width:72px; height:72px; border-radius:14px; flex-shrink:0; overflow:hidden; border:2px solid transparent; cursor:pointer; transition: border-color .18s var(--ease), transform .15s var(--ease); }
.photo-thumb:active{ transform: scale(.95); }
.photo-thumb.main{ border-color: var(--accent); }
.photo-thumb img{ width:100%; height:100%; object-fit:cover; display:block; }
.photo-thumb .main-badge{ position:absolute; bottom:3px; inset-inline-start:3px; background: var(--accent); color:#fff; font-size:9.5px; font-weight:700; padding:1px 6px; border-radius:8px; }
.photo-thumb .del-btn{ position:absolute; top:3px; inset-inline-end:3px; width:20px; height:20px; border-radius:50%; background:rgba(0,0,0,.55); color:#fff; display:flex; align-items:center; justify-content:center; }
.photo-thumb .del-btn svg{ width:12px; height:12px; }
.photo-thumb.add-tile{ border:2px dashed var(--border); display:flex; align-items:center; justify-content:center; color: var(--text-2); background: var(--input-bg); }
.photo-thumb.add-tile svg{ width:26px; height:26px; }
.photo-thumb .upload-overlay{ position:absolute; inset:0; background:rgba(0,0,0,.45); display:flex; align-items:center; justify-content:center; color:#fff; font-size:12px; font-weight:700; }
.profile-edit-row{ width:100%; display:flex; flex-direction:column; gap:14px; padding: 6px 20px 20px; }
.field{ display:flex; flex-direction:column; gap:5px; }
.field label{ font-size:12px; color: var(--text-2); font-weight:600; }
.field input, .field textarea{ background: var(--input-bg); border-radius:10px; padding:10px 12px; font-size:14px; }
.field textarea{ resize:none; min-height:60px; }

.settings-row{ display:flex; align-items:center; gap:14px; padding:13px 18px; border-bottom:1px solid var(--border); transition: background .12s var(--ease); }
.settings-row:hover{ background: var(--hover); }
.settings-row:active{ background: var(--hover); }
.settings-row .s-ico{
  width:38px; height:38px; border-radius:12px; display:flex; align-items:center; justify-content:center; color:#fff; flex-shrink:0;
  box-shadow: 0 6px 14px -4px rgba(0,0,0,.35), inset 0 0 0 1px rgba(255,255,255,.12);
  transition: transform .15s var(--ease);
}
.settings-row:hover .s-ico{ transform: scale(1.08) rotate(-3deg); }
.settings-row .s-ico svg{ width:18px;height:18px; }
.settings-row .s-text{ flex:1; }
.settings-row .s-title{ font-size:14.5px; font-weight:500; }
.settings-row .s-sub{ font-size:12px; color: var(--text-2); }
.settings-row > svg.chev{ width:16px; height:16px; color: var(--text-3); }

.switch{ width:44px; height:26px; border-radius:14px; background: var(--border); position:relative; flex-shrink:0; transition: background var(--speed) var(--ease); }
.switch.on{ background: var(--accent); }
.switch .knob{ position:absolute; top:2px; inset-inline-start:2px; width:22px; height:22px; border-radius:50%; background:#fff; box-shadow: var(--shadow-1); transition: inset-inline-start .25s var(--ease); }
.switch.on .knob{ inset-inline-start:20px; }

.theme-row{ display:flex; gap:14px; padding: 14px 18px; flex-wrap:wrap; }
.theme-swatch{ width:52px; height:52px; border-radius:50%; border:3px solid transparent; display:flex; align-items:center; justify-content:center; cursor:pointer; }
.theme-swatch.selected{ border-color: var(--text-1); }
.theme-swatch .dot{ width:38px; height:38px; border-radius:50%; }

.logout-btn{ margin:20px 18px; padding:12px; border-radius:10px; background: var(--input-bg); color: var(--danger); font-weight:600; text-align:center; font-size:14px; }
.logout-btn:hover{ background: var(--hover); }

.settings-tabs{ display:flex; gap:8px; padding:14px 12px; border-bottom:1px solid var(--border); overflow-x:auto; flex-shrink:0; -webkit-overflow-scrolling:touch; }
.settings-tab-btn{
  display:flex; flex-direction:column; align-items:center; gap:6px; padding:6px 4px; border-radius:14px;
  font-size:11px; font-weight:600; color: var(--text-2); white-space:nowrap; flex-shrink:0; min-width:64px;
  transition: color .15s var(--ease), transform .12s var(--ease);
}
.settings-tab-btn .stb-ico{
  width:42px; height:42px; border-radius:14px; display:flex; align-items:center; justify-content:center;
  background: var(--input-bg); color: var(--text-2);
  transition: background .18s var(--ease), color .18s var(--ease), transform .18s var(--ease), box-shadow .18s var(--ease);
}
.settings-tab-btn .stb-ico svg{ width:19px; height:19px; }
.settings-tab-btn.active{ color: var(--accent); }
.settings-tab-btn.active .stb-ico{
  background: linear-gradient(135deg, var(--accent), var(--accent-2)); color:#fff;
  box-shadow: 0 6px 16px -6px color-mix(in srgb, var(--accent) 65%, transparent); transform: scale(1.06);
}
.settings-tab-btn:hover .stb-ico{ background: var(--hover); }
.settings-tab-btn.active:hover .stb-ico{ background: linear-gradient(135deg, var(--accent), var(--accent-2)); }
.settings-tab-btn:active{ transform: scale(.93); }

.seg-control{ display:flex; margin:6px 18px 16px; background: var(--input-bg); border-radius:10px; padding:3px; gap:3px; }
.seg-btn{ flex:1; padding:8px 6px; border-radius:8px; font-size:13px; font-weight:600; color: var(--text-2); text-align:center; }
.seg-btn.active{ background: var(--bg-panel); color: var(--accent); box-shadow: var(--shadow-1); }

.wallpaper-row{ display:flex; gap:14px; padding:6px 18px 18px; flex-wrap:wrap; }
.wp-swatch{ display:flex; flex-direction:column; align-items:center; gap:6px; cursor:pointer; }
.wp-swatch span{ font-size:11.5px; color: var(--text-2); }
.wp-preview{ width:60px; height:60px; border-radius:12px; border:2px solid transparent; background: var(--bg-chat); }
.wp-swatch.selected .wp-preview{ border-color: var(--accent); }
.wp-preview.wp-default{ background: var(--bg-chat); }
.wp-preview.wp-soft{ background: linear-gradient(180deg, var(--accent-soft), var(--bg-chat)); }
.wp-preview.wp-dots{ background-color: var(--bg-chat); background-image: radial-gradient(var(--border) 1.5px, transparent 1.5px); background-size: 10px 10px; }
.wp-preview.wp-paper{ background-color: var(--bg-chat); background-image: repeating-linear-gradient(135deg, var(--border) 0, var(--border) 1px, transparent 1px, transparent 8px); }

.contact-row{ display:flex; align-items:center; gap:12px; padding:10px 16px; cursor:pointer; transition: background .12s var(--ease); }
.contact-row:hover{ background: var(--hover); }
.contact-row:active{ background: var(--hover); }
.contact-row .c-name{ font-size:14.5px; font-weight:600; }
.contact-row .c-sub{ font-size:12.5px; color: var(--text-2); }

.context-menu{
  position:fixed; background: var(--bg-panel); border-radius:12px; box-shadow: var(--shadow-3); padding:6px;
  min-width:190px; display:none; flex-direction:column; z-index:70; border:1px solid var(--border);
  animation: pop .18s var(--ease);
}
.context-menu.open{ display:flex; }
.context-menu button{ padding:9px 12px; border-radius:8px; font-size:14px; text-align:start; display:flex; align-items:center; gap:10px; transition: background .12s var(--ease); }
.context-menu button:hover{ background: var(--hover); }
.context-menu button:active{ background: var(--hover); transform: scale(.98); }
.context-menu button.danger{ color: var(--danger); }
.context-menu button svg{ width:16px; height:16px; }

.dropdown{
  position:absolute; top:52px; inset-inline-start:8px; background: var(--bg-panel); border-radius:12px;
  box-shadow: var(--shadow-3); padding:6px; min-width:210px; display:none; flex-direction:column; z-index:70;
  border:1px solid var(--border); animation: pop .18s var(--ease);
}
.dropdown.open{ display:flex; }
.dropdown button{ padding:10px 13px; border-radius:8px; font-size:14px; text-align:start; display:flex; align-items:center; gap:12px; transition: background .15s var(--ease); }
.dropdown button:hover{ background: var(--hover); }
.dropdown button:active{ background: var(--hover); transform: scale(.98); }
.dropdown button svg{ width:17px; height:17px; color: var(--text-2); }
.dropdown hr{ border:none; border-top:1px solid var(--border); margin:5px 2px; }

.badge-dot{
  position:absolute; top:6px; inset-inline-end:6px; width:9px; height:9px; border-radius:50%;
  background: var(--danger); border:2px solid var(--bg-sidebar); box-shadow: 0 0 0 2px color-mix(in srgb, var(--danger) 30%, transparent);
}
.notif-dropdown{ inset-inline-start:auto; inset-inline-end:8px; width: min(360px, 92vw); min-width: auto; padding:0; max-height: 70vh; }
.notif-dropdown-header{
  display:flex; align-items:center; justify-content:space-between; padding:12px 14px; border-bottom:1px solid var(--border);
  font-size:14.5px; font-weight:700; flex-shrink:0;
}
.notif-dropdown-header button{ font-size:12px; font-weight:600; color: var(--accent); padding:4px 8px; border-radius:6px; }
.notif-dropdown-header button:hover{ background: var(--hover); }
.notif-list{ overflow-y:auto; max-height: calc(70vh - 48px); -webkit-overflow-scrolling:touch; overscroll-behavior:contain; }
.notif-item{ display:flex; gap:12px; padding:12px 14px; border-bottom:1px solid var(--border); cursor:pointer; transition: background .15s var(--ease); position:relative; }
.notif-item:last-child{ border-bottom:none; }
.notif-item:hover{ background: var(--hover); }
.notif-item.unread{ background: color-mix(in srgb, var(--accent-soft) 55%, transparent); }
.notif-item.unread::before{ content:''; position:absolute; inset-inline-start:5px; top:50%; transform:translateY(-50%); width:6px; height:6px; border-radius:50%; background: var(--accent); }
.notif-ico{ width:38px; height:38px; border-radius:50%; flex-shrink:0; display:flex; align-items:center; justify-content:center; color:#fff; }
.notif-ico svg{ width:18px; height:18px; }
.notif-ico.type-message{ background: var(--accent); }
.notif-ico.type-call_missed{ background: var(--danger); }
.notif-ico.type-group_added{ background: #43b581; }
.notif-ico.type-mention{ background: #f0a13f; }
.notif-body{ flex:1; min-width:0; }
.notif-title{ font-size:13.5px; font-weight:600; margin-bottom:2px; }
.notif-text{ font-size:12.5px; color: var(--text-2); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.notif-time{ font-size:11px; color: var(--text-3); margin-top:3px; }
.notif-empty{ padding:40px 20px; text-align:center; color: var(--text-2); font-size:13.5px; }

.toast{
  position:fixed; bottom:26px; left:50%; transform:translateX(-50%) translateY(20px); background:#222;
  color:#fff; padding:11px 20px; border-radius:24px; font-size:13.5px; opacity:0; pointer-events:none;
  transition: all .3s var(--ease); z-index:100; box-shadow: var(--shadow-3); white-space:nowrap;
}
.toast.show{ opacity:1; transform:translateX(-50%) translateY(0); }

.bottom-nav{
  display:none; position:fixed; inset-inline:0; bottom:0; z-index:55;
  background: color-mix(in srgb, var(--bg-sidebar) 97%, transparent);
  backdrop-filter: blur(16px); -webkit-backdrop-filter: blur(16px);
  border-top:1px solid var(--border);
  padding: 7px 6px calc(7px + env(safe-area-inset-bottom));
  align-items:center; justify-content:space-around; gap:2px;
}
.bn-item{
  position:relative; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:3px;
  flex:1; padding:7px 4px; border-radius:14px; color: var(--text-2);
  transition: color .18s var(--ease), background-color .18s var(--ease);
  -webkit-tap-highlight-color: transparent;
}
.bn-item::before{
  content:''; position:absolute; inset:2px 6px; border-radius:14px; background: var(--accent-soft);
  opacity:0; transform:scale(.85); transition: opacity .2s var(--ease), transform .2s var(--ease); z-index:-1;
}
.bn-item.active::before{ opacity:1; transform:scale(1); }
.bn-item svg{ width:22px; height:22px; transition: transform .18s cubic-bezier(.34,1.56,.64,1); }
.bn-item b{ font-size:10px; font-weight:600; letter-spacing:-.1px; }
.bn-item.active{ color: var(--accent); }
.bn-item.active svg{ transform: scale(1.1); filter: drop-shadow(0 2px 6px color-mix(in srgb, var(--accent) 35%, transparent)); }
.bn-item:active svg{ transform: scale(.85); }
.bn-avatar{ width:22px; height:22px; border-radius:50%; background: var(--accent-soft) center/cover; border:1.5px solid transparent; display:block; transition: border-color .18s var(--ease), transform .18s var(--ease); }
.bn-item.active .bn-avatar{ border-color: var(--accent); transform: scale(1.1); }
.bn-item .badge-dot{ top:2px; inset-inline-end:calc(50% - 14px); box-shadow:0 0 0 2px var(--bg-sidebar); }

@media (max-width: 860px){
  .bottom-nav{ display:flex; }
  .app.chat-open #bottomNav{ display:none; }
  .app:has(.panel.open) #bottomNav{ display:none; }
  body:has(.call-overlay.open) #bottomNav{ display:none; }
  .chat-list{ padding-bottom: calc(58px + env(safe-area-inset-bottom)); }

  :root{ --sidebar-w: 100%; }
  .sidebar{ position:absolute; inset:0; z-index:5; border:none; }
  .chat-area{ position:absolute; inset:0; z-index:4; transform: translateX(105%); transition: transform var(--speed); }
  body[dir="rtl"] .chat-area{ transform: translateX(-105%); }
  .app.chat-open .chat-area{ transform: translateX(0); }
  .app.chat-open .sidebar{ transform: translateX(-105%); }
  body[dir="rtl"] .app.chat-open .sidebar{ transform: translateX(105%); }
  .back-btn{ display:flex; }
  .bubble{ max-width: 84%; }
  .sidebar-header{ padding-top: env(safe-area-inset-top); }
  .chat-header{ padding-top: calc(env(safe-area-inset-top) / 2); }
  .chat-input-bar{ padding-bottom: calc(8px + env(safe-area-inset-bottom)); }
  #msgInput, .search-box input, .auth-field input, .contact-search input, .field input, .field textarea{ font-size:16px !important; }
  .icon-btn{ width:42px; height:42px; }
  .avatar{ width:48px; height:48px; }
  .dropdown, .attach-menu, .context-menu{ min-width: 200px; }
  .dropdown button, .attach-menu button, .context-menu button{ padding:13px 14px; font-size:14.5px; }
  .panel{ width: 100%; }
  .send-fab, .icon-btn.mic-record-btn{ width:46px; height:46px; }
}
@media (max-width: 600px){
  .panel-header h3{ font-size:16px; }
  .settings-row{ padding:12px 16px; }
  .settings-row .s-title{ font-size:14px; }
  .settings-row .s-sub{ font-size:11.5px; }
  .contact-row{ padding:9px 14px; }
  .contact-row .c-name{ font-size:14px; }
  .contact-row .c-sub{ font-size:12px; }
  .field label{ font-size:11.5px; }
  .field input, .field textarea{ font-size:16px; }
  .profile-block{ padding:22px 16px; }
  .theme-swatch{ width:46px; height:46px; }
  .theme-swatch .dot{ width:34px; height:34px; }
  .wp-swatch span{ font-size:11px; }
  .attach-menu{ min-width: 190px; }
  .attach-item{ font-size:13.5px; }
  .notif-title{ font-size:13px; }
  .notif-text{ font-size:12px; }
  .brand-name{ font-size:15.5px; }
  .chat-input-bar textarea, .chat-input-bar #msgInput{ font-size:16px; }
}

@media (max-width: 380px){
  .sidebar-header{ gap:4px; padding: 0 6px; }
  .search-box{ padding: 0 10px; }
  .icon-btn{ width:38px; height:38px; }
  .icon-btn svg{ width:18px; height:18px; }
  .theme-quick-toggle svg{ width:18px; height:18px; top:10px; }
  .chat-header-actions .icon-btn{ width:36px; height:36px; }
  .call-incoming-actions{ gap:38px; }
  .call-controls{ gap:12px; }
  .call-btn{ width:52px; height:52px; }
  .sticker-emoji{ font-size:64px; }
  .sgp-sticker-grid{ grid-template-columns:repeat(5,1fr) !important; }
  .sgp-sticker-grid button{ font-size:28px !important; }
  .msg-gif{ max-width:200px; }
}

@media (max-height: 420px) and (orientation: landscape){
  .call-top{ margin-top:6px; gap:6px; }
  .call-avatar{ width:64px; height:64px; font-size:24px; }
  .call-overlay{ padding-top: calc(14px + env(safe-area-inset-top)); }
  .panel-header{ height:48px; }
}
.record-bar{ flex:1; display:flex; align-items:center; gap:10px; background: var(--input-bg); border-radius:22px; padding:0 16px; min-height:44px; display:none; }
.record-bar.active{ display:flex; }
.record-dot{ width:11px; height:11px; border-radius:50%; background:#e53e3e; animation: recBlink 1.1s infinite; flex-shrink:0; }
@keyframes recBlink{ 0%,100%{ opacity:1; } 50%{ opacity:.25; } }
.record-time{ font-size:14px; color: var(--text-1); font-variant-numeric: tabular-nums; }
.record-hint{ flex:1; font-size:13px; color: var(--text-2); }
.record-cancel{ color: var(--danger); font-size:13px; font-weight:600; }

.video-note-overlay{
  position:absolute; inset-inline:0; bottom:100%; display:none; flex-direction:column; align-items:center; gap:10px;
  padding:18px 14px; background: var(--bg-panel); border-top:1px solid var(--border); border-radius: var(--radius-lg) var(--radius-lg) 0 0;
  box-shadow: var(--shadow-3); z-index:12; animation: pop .2s var(--ease);
}
.video-note-overlay.active{ display:flex; }
.video-note-circle-wrap{ position:relative; width:180px; height:180px; }
.video-note-circle-wrap video{
  width:100%; height:100%; border-radius:50%; object-fit:cover; background:#000;
  box-shadow: 0 8px 26px -6px rgba(0,0,0,.4), 0 0 0 4px color-mix(in srgb, var(--accent) 30%, transparent);
  transform: scaleX(-1);
}
.video-note-rec-dot{
  position:absolute; top:10px; inset-inline-end:10px; width:12px; height:12px; border-radius:50%;
  background:#e53e3e; animation: recBlink 1.1s infinite; box-shadow:0 0 0 3px rgba(0,0,0,.35);
}
.video-note-time{ font-size:14.5px; font-weight:600; color: var(--text-1); font-variant-numeric: tabular-nums; }
.video-note-actions{ display:flex; align-items:center; gap:22px; }
.video-note-cancel{ color: var(--danger); font-size:13.5px; font-weight:600; padding:8px 14px; }
.video-note-send{
  width:52px; height:52px; border-radius:50%; background: linear-gradient(135deg, var(--accent), var(--accent-2)); color:#fff;
  display:flex; align-items:center; justify-content:center; box-shadow: 0 6px 16px -4px color-mix(in srgb, var(--accent) 55%, transparent);
  transition: transform .15s var(--ease);
}
.video-note-send:active{ transform: scale(.9); }
.video-note-send svg{ width:22px; height:22px; }

.contact-row.selectable{ justify-content:space-between; }
.contact-row .pick-box{ width:22px; height:22px; border-radius:50%; border:2px solid var(--text-3); flex-shrink:0; }
.contact-row.picked .pick-box{ background: var(--accent); border-color: var(--accent); position:relative; }
.contact-row.picked .pick-box::after{ content:''; position:absolute; inset:6px; border-radius:50%; }
.contact-search{ padding:10px 16px; }
.contact-search input{ width:100%; background: var(--input-bg); border-radius:20px; padding:10px 14px; font-size:14px; }
.group-mode-bar{ display:flex; align-items:center; justify-content:space-between; padding:10px 16px; border-bottom:1px solid var(--border); }
.group-mode-bar button.link{ color: var(--accent); font-size:13.5px; font-weight:600; }
.group-name-field{ padding:14px 18px; border-bottom:1px solid var(--border); display:none; }
.group-name-field.show{ display:block; }
.group-name-field input{ width:100%; background: var(--input-bg); border-radius:10px; padding:11px 14px; font-size:14.5px; }
.group-create-fab{ position:absolute; bottom:20px; inset-inline-start:20px; width:52px; height:52px; border-radius:50%; background: var(--accent); color:#fff; display:none; align-items:center; justify-content:center; box-shadow: var(--shadow-2); z-index:5; }
.group-create-fab.show{ display:flex; }
.group-create-fab svg{ width:22px; height:22px; }

.info-header{ display:flex; flex-direction:column; align-items:center; gap:8px; padding:28px 20px; background: linear-gradient(180deg, var(--accent-soft), transparent); }
.info-header .name{ font-size:17px; font-weight:700; }
.info-header .sub{ font-size:12.5px; color: var(--text-2); }
.member-row{ display:flex; align-items:center; gap:12px; padding:10px 16px; }
.member-row .role-badge{ font-size:11px; color: var(--accent); font-weight:600; }
.leave-group-btn{ margin:16px 18px; padding:12px; border-radius:10px; background: var(--input-bg); color: var(--danger); font-weight:600; text-align:center; font-size:14px; }
.leave-group-btn:hover{ background: var(--hover); }

.bubble.image-wrap{ padding:5px; cursor:pointer; }
.bubble img.msg-img{ max-width:260px; max-height:320px; border-radius:10px; display:block; }
.bubble .b-caption{ padding:6px 4px 2px; font-size:14px; }

.bubble.sticker-bubble{ background:transparent !important; box-shadow:none !important; padding:2px 4px; display:flex; flex-direction:column; align-items:center; }
.bank-card{ min-width:230px; padding:14px 16px; border-radius:14px; color:#fff; background:linear-gradient(135deg,#2fa88f,#1b6f8a); box-shadow:0 2px 8px rgba(0,0,0,.18); }
.bank-card .bc-bank{ font-size:13px; opacity:.9; }
.bank-card .bc-pan{ font-size:19px; letter-spacing:2px; margin:14px 0 10px; font-variant-numeric:tabular-nums; text-align:left; }
.bank-card .bc-holder{ font-size:13px; }
.bc-copy{ margin-top:6px; padding:6px 12px; border-radius:10px; background:var(--bg-panel); font-size:13px; }
.card-modal-ov{ position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:9999; display:flex; align-items:center; justify-content:center; padding:16px; }
.card-modal{ background:var(--bg-panel); color:inherit; border-radius:16px; padding:18px; width:100%; max-width:380px; max-height:90vh; overflow:auto; }
.card-modal input{ width:100%; margin:6px 0; padding:10px; border-radius:10px; border:1px solid rgba(128,128,128,.4); background:transparent; color:inherit; }
.card-modal .cm-row{ display:flex; gap:8px; align-items:center; padding:8px 0; border-bottom:1px solid rgba(128,128,128,.25); }
.card-modal .cm-btn{ padding:8px 12px; border-radius:10px; background:var(--accent); color:#fff; }
.bot-btns{ display:flex; flex-wrap:wrap; gap:6px; margin-top:8px; }
.bot-btns button{ flex:1 1 auto; padding:7px 12px; border-radius:10px; background:var(--accent); color:#fff; font-size:13.5px; }
.ui-sheet-ov{ position:fixed; inset:0; z-index:10000; display:flex; align-items:flex-end; justify-content:center; background:rgba(0,0,0,0); transition:background .2s ease; padding:0 8px calc(8px + env(safe-area-inset-bottom,0px)); }
.ui-sheet-ov.show{ background:rgba(0,0,0,.45); }
.ui-sheet{ width:100%; max-width:400px; background:var(--bg-panel); color:var(--text-1); border-radius:16px; padding:18px 16px 0; overflow:hidden; transform:translateY(28px); opacity:0; transition:transform .24s cubic-bezier(.2,.9,.3,1), opacity .2s ease; box-shadow:0 12px 44px rgba(0,0,0,.4); }
.ui-sheet-ov.show .ui-sheet{ transform:none; opacity:1; }
@media (min-width:700px){ .ui-sheet-ov{ align-items:center; padding-bottom:8px; } }
.ui-sheet-title{ font-size:17px; font-weight:600; text-align:center; margin-bottom:6px; }
.ui-sheet-msg{ font-size:15px; color:var(--text-2); text-align:center; line-height:1.75; white-space:pre-line; margin-bottom:12px; }
.ui-sheet-input{ display:block; width:100%; font-size:16px; padding:11px 12px; border-radius:10px; border:0; outline:0; background:var(--input-bg); color:var(--text-1); margin:4px 0 14px; text-align:right; box-shadow:inset 0 0 0 1.5px transparent; transition:box-shadow .15s; }
.ui-sheet-input:focus{ box-shadow:inset 0 0 0 1.5px var(--accent); }
.ui-sheet-actions{ display:flex; flex-direction:column; margin:0 -16px; }
.ui-btn{ padding:14px 12px; font-size:17px; background:transparent; color:var(--accent); width:100%; border:0; border-top:.5px solid var(--border); cursor:pointer; }
.ui-btn.primary{ font-weight:600; }
.ui-btn.danger{ color:#ff453a; font-weight:600; }
.ui-btn.cancel{ color:var(--text-2); }
.ui-btn:active{ background:var(--active, var(--hover)); }
@media (prefers-reduced-motion:reduce){ .ui-sheet, .ui-sheet-ov{ transition:none; } }
.sticker-img{ width:150px; height:150px; object-fit:contain; display:block; }
.sgp-pack-bar{ display:flex; gap:6px; overflow-x:auto; padding:4px 2px 8px; }
.sgp-pack-bar button{ flex:0 0 auto; padding:4px 10px; border-radius:14px; font-size:13px; background:var(--bg-panel); }
.sgp-pack-bar button.active{ background:var(--accent); color:#fff; }
.sgp-img-grid{ display:grid; grid-template-columns:repeat(4,1fr); gap:6px; }
.sgp-img-grid button{ padding:4px; border-radius:8px; }
.sgp-img-grid button:hover{ background:var(--hover); }
.sgp-img-grid img{ width:100%; aspect-ratio:1; object-fit:contain; display:block; }
.sticker-emoji{ font-size:88px; line-height:1.1; filter:drop-shadow(0 2px 6px rgba(0,0,0,.18)); }
.sticker-emoji img.emoji{ height:88px; width:88px; }
.meta.sticker-meta{ background:var(--bg-panel); border-radius:8px; padding:1px 6px; margin-top:-6px; }

.bubble.gif-bubble{ padding:5px; cursor:default; position:relative; }
.msg-gif{ max-width:240px; max-height:280px; border-radius:10px; display:block; }
.gif-tag{ font-size:9.5px; font-weight:700; letter-spacing:.5px; background:rgba(0,0,0,.55); color:#fff; border-radius:4px; padding:1px 5px; margin-inline-end:6px; }

.sticker-gif-panel{
  display:none; position:absolute; bottom:56px; inset-inline-end:8px; width:320px; max-width:calc(100vw - 16px); height:360px;
  background: var(--bg-panel); border:1px solid var(--border); border-radius:14px; box-shadow:0 10px 30px -8px rgba(0,0,0,.3);
  flex-direction:column; overflow:hidden; z-index:60;
}
.sticker-gif-panel.open{ display:flex; }
@media (max-width: 860px){
  .sticker-gif-panel{
    position:fixed; inset-inline:0; bottom:0; top:auto; width:100%; max-width:100%; height:min(52vh, 420px);
    border-radius:20px 20px 0 0; box-shadow:0 -8px 30px rgba(0,0,0,.25);
  }
  .sticker-gif-panel .sgp-body{ padding-bottom:10px; }
  .sticker-gif-panel .sgp-upload-row{ padding-bottom: calc(8px + env(safe-area-inset-bottom)); }
  .sticker-gif-panel .sgp-sticker-grid{ padding-bottom: env(safe-area-inset-bottom); }
  .sgp-sticker-grid{ grid-template-columns:repeat(6,1fr); }
  .sgp-sticker-grid button{ font-size:34px; }
  .sgp-gif-grid{ grid-template-columns:repeat(3,1fr); }
}
.sgp-tabs{ display:flex; border-bottom:1px solid var(--border); flex-shrink:0; }
.sgp-tabs button{ flex:1; padding:10px; font-size:13px; font-weight:600; color:var(--text-2); border-bottom:2px solid transparent; }
.sgp-tabs button.active{ color:var(--accent); border-bottom-color:var(--accent); }
.sgp-body{ flex:1; overflow-y:auto; padding:10px; }
.sgp-sticker-grid{ display:grid; grid-template-columns:repeat(5,1fr); gap:4px; }
.sgp-sticker-grid button{ font-size:30px; padding:6px; border-radius:8px; }
.sgp-sticker-grid button:hover{ background: var(--hover); }
.sgp-gif-grid{ display:grid; grid-template-columns:repeat(2,1fr); gap:6px; }
.sgp-gif-grid img, .sgp-gif-grid video{ width:100%; height:100px; object-fit:cover; border-radius:8px; cursor:pointer; }
.sgp-upload-row{ padding:8px 10px; border-top:1px solid var(--border); flex-shrink:0; }
.sgp-upload-row button{ width:100%; padding:9px; border-radius:10px; background: var(--input-bg); font-size:13px; font-weight:600; }
.sgp-empty{ text-align:center; color:var(--text-2); font-size:12.5px; padding:30px 10px; }

.tick.seen-by-trigger{ cursor:pointer; }
.seen-by-backdrop{ display:none; position:fixed; inset:0; background:rgba(0,0,0,.25); z-index:90; }
.seen-by-backdrop.open{ display:block; }
.seen-by-popup{
  display:none; position:fixed; z-index:91; bottom:20vh; inset-inline:50%; transform:translateX(50%);
  width:280px; max-width:calc(100vw - 32px); max-height:340px; background: var(--bg-panel); border-radius:14px;
  box-shadow:0 12px 34px -8px rgba(0,0,0,.35); overflow:hidden; flex-direction:column;
}
.seen-by-popup.open{ display:flex; }
.seen-by-popup .sbp-header{ padding:12px 16px; font-weight:700; font-size:13.5px; border-bottom:1px solid var(--border); }
.seen-by-popup .sbp-list{ overflow-y:auto; padding:6px; }
.seen-by-popup .sbp-row{ display:flex; align-items:center; gap:10px; padding:8px; border-radius:10px; }
.seen-by-popup .sbp-row:hover{ background: var(--hover); }
.seen-by-popup .sbp-empty{ text-align:center; color:var(--text-2); font-size:12.5px; padding:24px 10px; }

.video-thumb-wrap{
  position:relative; width:260px; height:200px; border-radius:10px; overflow:hidden;
  background: var(--input-bg) center/cover no-repeat; display:flex; align-items:center; justify-content:center;
  cursor:pointer;
}
.video-thumb-wrap::before{
  content:''; position:absolute; inset:0; background: linear-gradient(180deg, rgba(0,0,0,.05), rgba(0,0,0,.35));
}
.video-play-btn{
  position:relative; z-index:1; width:54px; height:54px; border-radius:50%;
  background: rgba(255,255,255,.92); color: var(--accent); display:flex; align-items:center; justify-content:center;
  box-shadow: 0 6px 18px -4px rgba(0,0,0,.4); transition: transform .18s var(--ease);
}
.video-play-btn svg{ width:24px; height:24px; margin-inline-start:3px; }
.video-thumb-wrap:hover .video-play-btn{ transform: scale(1.08); }
.video-duration-badge{
  position:absolute; z-index:1; bottom:8px; inset-inline-end:8px; background: rgba(0,0,0,.62); color:#fff;
  font-size:11.5px; font-weight:600; padding:2px 8px; border-radius:10px; direction:ltr;
}
.video-upload-progress{
  position:absolute; inset:0; z-index:2; background:rgba(0,0,0,.55); display:flex; align-items:center; justify-content:center;
  color:#fff; font-size:12.5px; font-weight:600;
}

.bubble.round-wrap{ background:transparent !important; box-shadow:none !important; padding:0 !important; }
.video-thumb-wrap.round{
  width:200px; height:200px; border-radius:50%;
  box-shadow: 0 8px 22px -6px rgba(0,0,0,.35), inset 0 0 0 3px rgba(255,255,255,.18);
}
.video-thumb-wrap.round::before{ border-radius:50%; }
.video-thumb-wrap.round video{ width:100%; height:100%; object-fit:cover; border-radius:50%; }
.video-thumb-wrap.round .video-duration-badge{ bottom:14px; }
.msg-row.out .video-thumb-wrap.round{ margin-inline-start:auto; }
.bubble a.doc-link{ text-decoration:none; color:inherit; }
.bubble audio{ width:220px; height:38px; accent-color: var(--accent); }
.bubble.deleted{ font-style:italic; opacity:.7; display:flex; align-items:center; gap:6px; }
.bubble.deleted::before{ content:''; width:14px; height:14px; flex-shrink:0; background: currentColor; opacity:.55; -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='3 6 5 6 21 6'/%3E%3Cpath d='M19 6l-1 14a2 2 0 01-2 2H8a2 2 0 01-2-2L5 6'/%3E%3C/svg%3E") center/contain no-repeat; mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='3 6 5 6 21 6'/%3E%3Cpath d='M19 6l-1 14a2 2 0 01-2 2H8a2 2 0 01-2-2L5 6'/%3E%3C/svg%3E") center/contain no-repeat; }
.bubble .loc-link{ text-decoration:none; color:inherit; }

.msg-row .bubble{ cursor:default; }
.msg-row.out .bubble.selectable{ cursor:context-menu; }

.upload-progress{ font-size:12px; color: var(--text-2); padding:2px 4px; }

.v-badge{ display:inline-flex; vertical-align:middle; width:15px; height:15px; margin-inline-start:3px; flex-shrink:0; color:#2AABEE; }
.channel-badge{ display:inline-flex; vertical-align:middle; width:14px; height:14px; margin-inline-start:3px; flex-shrink:0; color: var(--text-2); }
.v-badge svg{ width:100%; height:100%; }

.reaction-bar{ display:flex; flex-wrap:wrap; gap:4px; margin-top:4px; }
.reaction-pill{ display:flex; align-items:center; gap:3px; background: var(--bg-panel); border:1px solid var(--border); border-radius:12px; padding:2px 8px; font-size:12px; }
.reaction-pill.mine{ border-color: var(--accent); background: var(--accent-soft); }
.emoji-react-bar{ display:flex; gap:4px; background: var(--bg-panel); border:1px solid var(--border); border-radius:24px; padding:5px 8px; box-shadow: var(--shadow-2); position:fixed; z-index:80; }
.emoji-react-bar button{ font-size:20px; padding:3px; border-radius:50%; }
.emoji-react-bar button:hover{ background: var(--hover); transform:scale(1.15); }
.emoji-react-bar .react-more-btn{ font-size:16px; font-weight:700; color: var(--text-2); width:26px; height:26px; display:flex; align-items:center; justify-content:center; }
.emoji-react-full{
  display:grid; grid-template-columns: repeat(7, 1fr); gap:2px; background: var(--bg-panel); border:1px solid var(--border);
  border-radius:14px; padding:10px; box-shadow: var(--shadow-2); position:fixed; z-index:80; width:250px; max-height:180px; overflow-y:auto;
}
.emoji-react-full button{ font-size:19px; padding:5px; border-radius:8px; }
.emoji-react-full button:hover{ background: var(--hover); transform:scale(1.1); }

.reply-quote{ display:flex; gap:6px; align-items:flex-start; border-inline-start:3px solid var(--accent); padding:4px 8px; margin-bottom:5px; border-radius:6px; background: rgba(0,0,0,.04); cursor:pointer; }
body[data-mode="dark"] .reply-quote{ background: rgba(255,255,255,.06); }
.reply-quote .rq-sender{ font-size:12px; font-weight:700; color: var(--accent); }
.reply-quote .rq-snippet{ font-size:12.5px; color: var(--text-2); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; max-width:220px; }
.reply-preview-bar{ display:none; align-items:center; gap:10px; padding:8px 14px; border-top:1px solid var(--border); background: var(--bg-sidebar); }
.reply-preview-bar.show{ display:flex; }
.reply-preview-bar .rp-body{ flex:1; border-inline-start:3px solid var(--accent); padding-inline-start:8px; min-width:0; }
.reply-preview-bar .rp-title{ font-size:12.5px; font-weight:700; color: var(--accent); }
.reply-preview-bar .rp-snippet{ font-size:12.5px; color: var(--text-2); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.edited-tag{ font-size:10.5px; color: var(--text-2); opacity:.8; margin-inline-end:3px; }
.fwd-tag{ font-size:11.5px; color: var(--text-2); font-style:italic; margin-bottom:2px; }

.msg-row.call{ justify-content:center; }
.call-log-bubble{ display:flex; align-items:center; gap:8px; background: var(--bg-panel); border-radius:14px; padding:8px 16px; font-size:13px; color: var(--text-2); box-shadow: var(--shadow-1); }
.call-log-bubble svg{ width:16px; height:16px; }
.call-log-bubble.missed{ color: var(--danger); }

.chat-search-bar{ display:none; align-items:center; gap:8px; padding:8px 14px; border-bottom:1px solid var(--border); background: var(--bg-sidebar); }
.chat-search-bar.show{ display:flex; }
.chat-search-bar input{ flex:1; min-width:0; background: var(--input-bg); border-radius:18px; padding:9px 14px; font-size:14px; }
.chat-search-results{ position:absolute; top: calc(var(--header-h) + 50px); inset-inline:0; background: var(--bg-panel); border-bottom:1px solid var(--border); max-height:50vh; overflow-y:auto; z-index:15; box-shadow: var(--shadow-2); -webkit-overflow-scrolling:touch; }
.chat-search-results .sr-item{ padding:10px 16px; border-bottom:1px solid var(--border); font-size:13.5px; cursor:pointer; }
.chat-search-results .sr-item:hover{ background: var(--hover); }
.chat-search-results .sr-time{ font-size:11.5px; color: var(--text-2); margin-bottom:2px; }

.lightbox{ position:fixed; inset:0; background:rgba(0,0,0,.92); z-index:150; display:none; align-items:center; justify-content:center; flex-direction:column; }
.lightbox.open{ display:flex; }
.lightbox img{ max-width:92vw; max-height:82vh; object-fit:contain; border-radius:6px; }
.lightbox-close{ position:absolute; top:18px; inset-inline-end:18px; width:44px; height:44px; border-radius:50%; background:rgba(255,255,255,.12); color:#fff; display:flex; align-items:center; justify-content:center; }
.lightbox-close svg{ width:22px; height:22px; }

.mention-link{ color: var(--accent); font-weight:600; cursor:pointer; }
.msg-code{ direction:ltr; text-align:left; background:rgba(128,128,128,.14); border-radius:8px; padding:8px 10px; margin:4px 0; font-family:ui-monospace,Menlo,Consolas,monospace; font-size:12.5px; white-space:pre-wrap; word-break:break-all; unicode-bidi:plaintext; }
.msg-code-inline{ direction:ltr; unicode-bidi:isolate; background:rgba(128,128,128,.18); border-radius:5px; padding:1px 5px; font-family:ui-monospace,Menlo,Consolas,monospace; font-size:.92em; }
.spoiler{ background:var(--text-2); color:transparent; border-radius:4px; cursor:pointer; user-select:none; transition:all .15s; }
.spoiler.revealed{ background:transparent; color:inherit; user-select:auto; }
.msg-link{ color: var(--accent); text-decoration:none; word-break:break-all; direction:ltr; unicode-bidi:plaintext; }
.msg-link:hover{ text-decoration:underline; }
.link-card{ display:block; margin:6px 0 2px; padding:6px 10px; border-inline-start:3px solid var(--accent); background:var(--accent-soft,rgba(42,171,238,.1)); border-radius:6px; text-decoration:none; color:inherit; max-width:300px; }
.link-card .lc-site{ font-size:11.5px; color:var(--accent); font-weight:600; }
.link-card .lc-title{ font-size:13.5px; font-weight:700; margin-top:1px; }
.link-card .lc-desc{ font-size:12.5px; color:var(--text-2); margin-top:2px; display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; }
.mention-link:hover{ text-decoration: underline; }

.profile-preview-modal{ position:fixed; inset:0; z-index:220; display:none; align-items:center; justify-content:center; background:rgba(0,0,0,.55); padding:20px; }
.profile-preview-modal.open{ display:flex; }
.profile-preview-card{
  position:relative; width:100%; max-width:340px; background: var(--bg-panel); border-radius:20px; overflow:hidden;
  box-shadow: var(--shadow-3); animation: pop .2s var(--ease);
}
.pp-hero{ display:flex; flex-direction:column; align-items:center; padding:30px 20px 6px; text-align:center; }
.pp-hero .avatar, .pp-hero .avatar.preview{ width:96px; height:96px; font-size:34px; box-shadow:none !important; border:0 !important; outline:0; }
.pp-hero .profile-preview-name{ font-size:22px; font-weight:700; margin-top:12px; }
.pp-actions{ display:flex; gap:8px; padding:16px 14px 4px; }
.pp-actions button{ flex:1; display:flex; flex-direction:column; align-items:center; gap:5px; padding:10px 4px 9px; border-radius:12px; background:var(--input-bg); color:var(--accent); font-size:11.5px; border:0; cursor:pointer; transition:transform .14s ease, opacity .14s; }
.pp-actions button:active{ transform:scale(.94); }
.pp-actions button svg{ width:24px; height:24px; }
.pp-actions button.pp-danger{ color:#ff453a; }
.pp-group{ margin:14px 14px 20px; border-radius:12px; background:var(--input-bg); overflow:hidden; }
.pp-row{ padding:11px 14px; display:flex; flex-direction:column; gap:2px; }
.pp-row + .pp-row{ border-top:.5px solid var(--border); }
.pp-row small{ color:var(--text-2); font-size:12px; }
.pp-row span{ font-size:16px; word-break:break-word; line-height:1.7; }
@media (max-width:860px){
  .profile-preview-modal{ padding:0; }
  .profile-preview-card{ width:100%; max-width:none; height:100%; border-radius:0; overflow:auto; padding-top:var(--safe-top,env(safe-area-inset-top,0px)); padding-bottom:var(--safe-bot,env(safe-area-inset-bottom,0px)); animation:none; }
  .profile-preview-close{ top:calc(var(--safe-top,env(safe-area-inset-top,0px)) + 8px); inset-inline-end:auto; inset-inline-start:12px; }
  .profile-preview-card{ background:var(--bg-app); }
  .pp-actions button, .pp-group{ background:var(--bg-panel); }
}
.profile-preview-close{ position:absolute; top:10px; inset-inline-end:10px; z-index:2; background:rgba(0,0,0,.35); color:#fff; }
.profile-preview-close:hover{ background:rgba(0,0,0,.5); }
.profile-preview-banner{ height:88px; background: linear-gradient(135deg, var(--accent), var(--accent-2)); position:relative; }
.profile-preview-banner::after{ content:''; position:absolute; inset:0; background: radial-gradient(circle at 25% 15%, rgba(255,255,255,.3), transparent 60%); }
.avatar.preview{ margin:-46px auto 0; position:relative; z-index:1; width:92px; height:92px; font-size:32px; box-shadow: 0 0 0 5px var(--bg-panel), 0 14px 30px -10px rgba(0,0,0,.4); }
.profile-preview-info{ text-align:center; padding:12px 22px 22px; }
.profile-preview-name{ font-size:17px; font-weight:800; display:flex; align-items:center; justify-content:center; gap:5px; }
.profile-preview-username{ font-size:13px; color: var(--accent); margin-top:2px; direction:ltr; }
.profile-preview-status{ font-size:12.5px; color: var(--text-2); margin-top:4px; }
.profile-preview-status.online{ color:#3fb66e; }
.profile-preview-bio{ font-size:13.5px; color: var(--text-1); line-height:1.8; margin-top:12px; padding-top:12px; border-top:1px solid var(--border); }
.profile-preview-actions{ display:flex; gap:10px; margin-top:18px; }
.profile-preview-actions button{ flex:1; padding:11px; border-radius:12px; font-size:13.5px; font-weight:700; }
.profile-preview-actions .pp-primary{ background: linear-gradient(135deg, var(--accent), var(--accent-2)); color:#fff; }
.profile-preview-actions .pp-secondary{ background: var(--input-bg); color: var(--text-1); }
.profile-preview-blocked-note{ margin-top:12px; font-size:12.5px; color: var(--danger); background: color-mix(in srgb, var(--danger) 12%, transparent); padding:8px 12px; border-radius:10px; }
.profile-preview-skeleton{ padding:40px 22px; }

.app-lock-screen{
  position:fixed; inset:0; z-index:300; display:none; flex-direction:column; align-items:center; justify-content:center; gap:14px;
  background: var(--bg-app); padding:20px;
}
.app-lock-screen.show{ display:flex; }
.app-lock-icon{ width:64px; height:64px; border-radius:50%; display:flex; align-items:center; justify-content:center; background: var(--accent-soft); color: var(--accent); }
.app-lock-icon svg{ width:28px; height:28px; }
.app-lock-title{ font-size:16px; font-weight:700; }
.app-lock-input{
  width:160px; text-align:center; font-size:26px; letter-spacing:14px; background: var(--input-bg); border-radius:14px;
  padding:14px 10px 14px 24px; border:1.5px solid transparent;
}
.app-lock-input:focus{ border-color: var(--accent); }
.app-lock-error{ color: var(--danger); font-size:13px; }

.session-row{ display:flex; align-items:center; gap:12px; padding:12px 18px; border-bottom:1px solid var(--border); }
.session-row .s-ico{ width:38px; height:38px; border-radius:12px; display:flex; align-items:center; justify-content:center; background: var(--input-bg); color: var(--text-2); flex-shrink:0; }
.session-row .s-ico svg{ width:18px; height:18px; }
.session-row .session-info{ flex:1; min-width:0; }
.session-row .session-device{ font-size:13.5px; font-weight:600; display:flex; align-items:center; gap:6px; }
.session-row .session-meta{ font-size:11.5px; color: var(--text-2); margin-top:2px; }
.session-row .current-badge{ font-size:10.5px; background: var(--accent-soft); color: var(--accent); padding:2px 8px; border-radius:10px; font-weight:700; }
.session-row .revoke-btn{ color: var(--danger); font-size:12.5px; font-weight:600; padding:6px 10px; flex-shrink:0; }
.session-row .revoke-btn:hover{ background: var(--hover); border-radius:8px; }

.stat-summary-row{ display:flex; gap:10px; margin-bottom:18px; }
.stat-summary-card{ flex:1; background: var(--input-bg); border-radius:12px; padding:12px; text-align:center; }
.stat-summary-card .num{ font-size:20px; font-weight:800; }
.stat-summary-card .lbl{ font-size:11.5px; color: var(--text-2); margin-top:2px; }
.mini-chart{ display:flex; align-items:flex-end; gap:3px; height:90px; margin-bottom:6px; }
.mini-chart-col{ flex:1; display:flex; flex-direction:column; align-items:center; justify-content:flex-end; height:100%; gap:3px; }
.mini-chart-bar{ width:100%; max-width:16px; border-radius:4px 4px 0 0; background: var(--accent); min-height:2px; transition: height .3s var(--ease); }
.mini-chart-labels{ display:flex; gap:3px; margin-bottom:16px; }
.mini-chart-labels span{ flex:1; text-align:center; font-size:9px; color: var(--text-3); }
.top-sender-row{ display:flex; align-items:center; justify-content:space-between; padding:8px 0; border-bottom:1px solid var(--border); font-size:13px; }

.thread-indicator{ display:flex; align-items:center; gap:5px; font-size:11.5px; color: var(--accent); font-weight:600; margin-top:3px; cursor:pointer; padding:2px 4px; width:fit-content; }
.thread-indicator svg{ width:13px; height:13px; }
.thread-indicator:hover{ text-decoration: underline; }
.thread-reply-item{ padding:10px 0; border-bottom:1px solid var(--border); }
.thread-reply-item .tr-sender{ font-size:12.5px; font-weight:700; color: var(--accent); margin-bottom:3px; }
.thread-reply-item .tr-body{ font-size:13.5px; }
.thread-reply-item .tr-time{ font-size:11px; color: var(--text-3); margin-top:3px; }
.thread-root-box{ background: var(--input-bg); border-radius:12px; padding:12px; margin-bottom:14px; }

.drop-overlay{ position:absolute; inset:0; background: var(--accent-soft); border:3px dashed var(--accent); z-index:20; display:none; align-items:center; justify-content:center; flex-direction:column; gap:10px; color: var(--accent); font-weight:700; font-size:16px; }
.drop-overlay.show{ display:flex; }
.drop-overlay svg{ width:44px; height:44px; }

.add-member-btn{ display:flex; align-items:center; gap:10px; padding:12px 16px; color: var(--accent); font-weight:600; font-size:14px; cursor:pointer; }
.add-member-btn svg{ width:20px; height:20px; flex-shrink:0; }
.add-member-btn:hover{ background: var(--hover); }
.member-row{ position:relative; }
.member-row .member-actions{ margin-inline-start:auto; }
.group-desc{ padding:0 20px 16px; text-align:center; font-size:13px; color: var(--text-2); line-height:1.8; }
.group-desc-edit{ padding:0 18px 16px; }
.group-desc-edit textarea{ width:100%; background: var(--input-bg); border-radius:10px; padding:10px 12px; font-size:13.5px; min-height:56px; resize:vertical; }

.group-admin-tools{ padding:0 18px 8px; border-bottom:1px solid var(--border); margin-bottom:8px; }
.invite-link-row{ display:flex; gap:8px; align-items:center; margin-bottom:10px; }
.invite-link-row input{ flex:1; min-width:0; background: var(--input-bg); border-radius:10px; padding:9px 12px; font-size:12.5px; color: var(--text-2); }
.invite-actions{ display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; margin-bottom:6px; }
.mini-btn{ padding:7px 14px; border-radius:20px; background: var(--accent-soft); color: var(--accent); font-size:12.5px; font-weight:600; }
.mini-btn:hover{ background: var(--hover); }
.mini-toggle{ display:flex; align-items:center; gap:6px; font-size:12.5px; color: var(--text-2); cursor:pointer; }
.mini-toggle input{ width:16px; height:16px; }

.block-banner{ display:none; padding:10px 16px; text-align:center; background:#fdecec; color:#c0392b; font-size:13px; }
body[data-mode="dark"] .block-banner{ background:#3a1f1f; color:#ff8a8a; }
.block-banner.show{ display:block; }

.call-overlay{ position:fixed; inset:0; background: linear-gradient(160deg, #131c26, #0b1015); z-index:200; display:none; flex-direction:column; align-items:center; justify-content:space-between; color:#fff; padding: calc(40px + env(safe-area-inset-top)) 20px calc(30px + env(safe-area-inset-bottom)); }
.call-overlay.open{ display:flex; }
.call-top{ display:flex; flex-direction:column; align-items:center; gap:10px; margin-top:20px; }
.call-avatar{ width:110px; height:110px; border-radius:50%; display:flex; align-items:center; justify-content:center; font-size:38px; font-weight:700; color:#fff; box-shadow:0 0 0 8px rgba(255,255,255,.06); }
.call-name{ font-size:21px; font-weight:700; display:flex; align-items:center; }
.call-status-text{ font-size:14px; color:rgba(255,255,255,.65); }
.call-timer{ font-size:14px; color:rgba(255,255,255,.65); font-variant-numeric: tabular-nums; }

.call-video-wrap{ position:absolute; inset:0; display:none; background:#000; }
.call-video-wrap.show{ display:block; }
.call-video-wrap video#remoteVideo{ width:100%; height:100%; object-fit:cover; }
.call-video-wrap video#localVideo{ position:absolute; bottom: calc(140px + env(safe-area-inset-bottom)); inset-inline-end:16px; width:110px; height:150px; border-radius:14px; object-fit:cover; box-shadow: var(--shadow-2); background:#111; transform: scaleX(-1); z-index:2; }

.call-controls{ display:flex; align-items:center; gap:18px; z-index:3; flex-wrap:wrap; justify-content:center; }
.call-btn{ width:58px; height:58px; border-radius:50%; display:flex; align-items:center; justify-content:center; background:rgba(255,255,255,.14); color:#fff; }
.call-btn svg{ width:24px; height:24px; }
.call-btn.active{ background:#fff; color:#111; }
#toggleRecordBtn.active{ background:#e03e3e; color:#fff; animation: recPulse 1.4s ease-in-out infinite; }
@keyframes recPulse{ 0%,100%{ box-shadow:0 0 0 0 rgba(224,62,62,.5);} 50%{ box-shadow:0 0 0 8px rgba(224,62,62,0);} }
.call-btn.end{ background:#e53e3e; }
.call-btn.accept{ background:#25D366; }
.call-btn.decline{ background:#e53e3e; }
.call-incoming-actions{ display:flex; gap:50px; }
.call-incoming-actions .call-btn{ width:64px; height:64px; }
.call-incoming-actions .lbl{ font-size:12px; margin-top:8px; text-align:center; color:rgba(255,255,255,.7); }
.call-incoming-actions .col{ display:flex; flex-direction:column; align-items:center; }
.pulse-ring{ animation: pulseRing 1.6s infinite; }
@keyframes pulseRing{ 0%{ box-shadow:0 0 0 0 rgba(255,255,255,.25);} 70%{ box-shadow:0 0 0 22px rgba(255,255,255,0);} 100%{ box-shadow:0 0 0 0 rgba(255,255,255,0);} }

@media (max-width: 860px){
  .group-create-fab{ bottom:76px; }
  .call-video-wrap video#localVideo{ width:90px; height:130px; bottom: calc(120px + env(safe-area-inset-bottom)); }
  .call-avatar{ width:96px; height:96px; font-size:32px; }
}

</style>
<script src="assets/qrcode.min.js" defer></script>
<style id="skin-css"><?= skin_css() ?></style>
<?php if (setting('ui_theme', 'telegram') !== 'classic'): ?><style id="tg-skin"><?= tg_skin_css() ?></style><?php endif; ?>
<script>try{if(!getComputedStyle(document.documentElement).getPropertyValue('--sk-spring').trim())document.documentElement.classList.add('no-skin')}catch(e){}</script>
<style id="sk-base-chat">
.pv-i{width:15px;height:15px;vertical-align:-3px;margin-inline-end:4px;color:var(--accent)}
.pv-sender{color:var(--text-1);opacity:.85}
.msg-av{flex:none;align-self:flex-end;width:34px;height:34px;border-radius:50%;display:grid;place-items:center;color:#fff;font-size:12px;font-weight:800;cursor:pointer;margin-inline-end:8px}
.msg-av.ph{visibility:hidden}
.msg-row.in.seq-cont .sender-name{display:none}
.sender-name.sc-0{color:#ff6b6b}.sender-name.sc-1{color:#ffa94d}.sender-name.sc-2{color:#e6b422}.sender-name.sc-3{color:#51cf66}
.sender-name.sc-4{color:#20c997}.sender-name.sc-5{color:#4dabf7}.sender-name.sc-6{color:#9775fa}.sender-name.sc-7{color:#f06595}
.sn-role{font-size:10px;font-weight:700;margin-inline-start:6px;padding:1px 7px;border-radius:99px;background:rgba(128,128,128,.18);color:var(--text-2)}
.sn-role.owner{background:rgba(255,197,61,.2);color:#d9980b}
.post-head{display:flex;align-items:center;gap:10px;margin-bottom:8px}
.post-head .pav{width:32px;height:32px;border-radius:50%;display:grid;place-items:center;color:#fff;font-weight:800;font-size:13px}
.post-head .pn{font-weight:800;font-size:13.5px;color:var(--accent)}
body.chat-channel .sender-name{display:none}body.chat-channel.sign-posts .sender-name{display:block}
body.chat-channel .msg-row{flex-direction:column;align-items:stretch}
body.chat-channel .msg-row .bubble{max-width:100%}
.ch-bar{display:none;gap:10px;width:100%}
.ch-btn{flex:1;display:flex;align-items:center;justify-content:center;gap:8px;min-height:46px;border-radius:16px;font-weight:700;background:var(--input-bg);color:var(--text-1);border:1px solid var(--border)}
.ch-btn.main{background:var(--accent);color:#fff;border-color:transparent}
#channelReadonlyNotice.has-bar>svg,#channelReadonlyNotice.has-bar>#roNoticeText{display:none}
#channelReadonlyNotice.has-bar{padding:8px 12px}
</style>
<style id="sk-fallback">
html.no-skin .kic{width:1.25em;height:1.25em;overflow:visible;vertical-align:-.22em}
html.no-skin .ks{fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
html.no-skin .kf{fill:currentColor;fill-opacity:.17;stroke:none}
html.no-skin .kf.ks{stroke:currentColor}
html.no-skin .ka{fill:none;stroke:var(--accent-2,currentColor);stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
html.no-skin .kaf{fill:var(--accent-2,currentColor)}
html.no-skin .gi-i{width:22px;height:22px;color:var(--accent)}
html.no-skin #giPro{padding:0 10px}
html.no-skin .gi-card{border:1px solid var(--border);border-radius:18px;padding:12px;margin:10px 0;background:var(--bg-panel)}
html.no-skin .gi-card h4{display:flex;align-items:center;gap:8px;margin:0 0 6px;font-size:14px}
html.no-skin .gi-ico{display:inline-flex}
html.no-skin .gi-sw{display:flex;align-items:center;gap:10px;padding:8px 0;border-top:1px solid var(--border)}
html.no-skin .gi-sw-t{flex:1}html.no-skin .gi-sw-t small{display:block;color:var(--text-3);font-size:11.5px}
html.no-skin .gi-sw input{width:20px;height:20px}
html.no-skin .gi-tog{display:none}
html.no-skin .gi-badges,html.no-skin .gi-stats,html.no-skin .gi-actions{display:flex;flex-wrap:wrap;gap:8px;justify-content:center;margin:8px 0}
html.no-skin .gi-stats>div{text-align:center;min-width:70px}html.no-skin .gi-stats b{display:block}
html.no-skin .gi-actions button,html.no-skin .gi-add,html.no-skin .gi-row,html.no-skin .gi-link-act button{display:flex;align-items:center;justify-content:center;gap:6px;padding:8px 12px;border:1px solid var(--border);border-radius:12px;background:var(--input-bg);color:var(--text-1)}
html.no-skin .gi-link,html.no-skin .gi-req{border:1px solid var(--border);border-radius:14px;padding:10px;margin:8px 0;display:block}
html.no-skin .gi-req{display:flex;align-items:center;gap:8px}
html.no-skin .gi-req-t{flex:1}html.no-skin .gi-link-url{direction:ltr;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:12px;margin:6px 0}
html.no-skin .gi-chips{display:flex;gap:6px;margin:6px 0}html.no-skin .gi-chips button{padding:5px 12px;border:1px solid var(--border);border-radius:99px}
html.no-skin .gi-sheet{position:fixed;inset:0;z-index:500;display:none;align-items:flex-end;justify-content:center;background:rgba(0,0,0,.5)}
html.no-skin .gi-sheet.open{display:flex}
html.no-skin .gi-sheet-pn{background:var(--bg-panel);width:100%;max-width:520px;max-height:84vh;overflow:auto;border-radius:20px 20px 0 0;padding:12px}
html.no-skin .gi-sheet-bd{display:none}
html.no-skin .gi-f{display:block;margin-bottom:10px}html.no-skin .gi-f input,html.no-skin .gi-f select{width:100%;padding:10px;border-radius:12px;border:1px solid var(--border)}
</style>
</head>
<body<?php if (setting('ui_theme', 'telegram') !== 'classic') echo ' class="tg"'; ?> data-accent="<?php echo h($me['theme_accent']); ?>" data-mode="<?php echo h($me['theme_mode']); ?>" data-fontsize="<?php echo h($me['font_size']); ?>" data-wallpaper="<?php echo h($me['wallpaper']); ?>" dir="rtl">
<?php if (setting('ui_theme', 'telegram') !== 'classic'): ?>
<div id="tgSplash" aria-hidden="true"><div class="sk-aurora"><i></i><i></i><i></i></div><div class="yt-bar"><i></i></div><div class="sk-side"><div class="sk-top"><i class="sk sk-pill"></i><i class="sk sk-title"></i><i class="sk sk-pill"></i></div><i class="sk sk-search"></i><div class="sk-list"><?php foreach ([[60,38],[48,64],[70,42],[55,58],[66,36],[44,70],[62,48],[52,60],[68,40],[50,56]] as $skr): ?><div class="sk-row"><i class="sk sk-av"></i><div class="sk-ln"><i class="sk sk-l1" style="width:<?= $skr[0] ?>%"></i><i class="sk sk-l2" style="width:<?= $skr[1] ?>%"></i></div></div><?php endforeach; ?></div><div class="sk-tabs"><i class="sk sk-tab"></i><i class="sk sk-tab"></i><i class="sk sk-tab"></i><i class="sk sk-tab"></i></div></div><div class="sk-hero"><div class="sk-logo"><u class="sk-orbit"></u><b></b><b></b><img src="assets/logo/logo-256.png" width="96" height="96" alt="" style="position:relative;z-index:2;width:100%;height:100%;border-radius:28px"></div><h2>یونیک چت</h2><p id="tgSplashMsg">در حال اتصال…</p><div class="sk-bar"><i></i></div></div></div>
<script>window.__hideSplash=function(){var s=document.getElementById('tgSplash');if(!s)return;s.classList.add('done');setTimeout(function(){s.classList.add('hide')},170);setTimeout(function(){if(s.parentNode)s.remove()},720)};setTimeout(window.__hideSplash,10000);(function(){var m=['در حال اتصال…','دریافت گفتگوها…','آماده‌سازی پیام‌ها…','کمی صبر کنید…'],i=0,p=document.getElementById('tgSplashMsg');if(!p)return;var t=setInterval(function(){var s=document.getElementById('tgSplash');if(!s||!s.parentNode){clearInterval(t);return}i=(i+1)%m.length;p.style.opacity='0';setTimeout(function(){p.textContent=m[i];p.style.opacity=''},190)},1500)})();</script>
<?php endif; ?>


<div class="app" id="app">

  <aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
      <button class="icon-btn" id="hamburgerBtn" aria-label="منو" style="position:relative;">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="4" y1="7" x2="20" y2="7"/><line x1="4" y1="12" x2="20" y2="12"/><line x1="4" y1="17" x2="20" y2="17"/></svg>
      </button>
      <div class="search-box">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.2" y2="16.2"/></svg>
        <input type="text" id="searchInput" name="chat_filter_q" inputmode="search" enterkeyhint="search" placeholder="جستجو" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" data-form-type="other" readonly onfocus="this.removeAttribute('readonly')">
      </div>
      <button class="icon-btn theme-quick-toggle" id="themeQuickToggle" aria-label="تغییر پوسته">
        <svg class="sun-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.2" y1="4.2" x2="5.6" y2="5.6"/><line x1="18.4" y1="18.4" x2="19.8" y2="19.8"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.2" y1="19.8" x2="5.6" y2="18.4"/><line x1="18.4" y1="5.6" x2="19.8" y2="4.2"/></svg>
        <svg class="moon-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.8A9 9 0 1111.2 3 7 7 0 0021 12.8z"/></svg>
      </button>
      <button class="icon-btn" id="notifBellBtn" aria-label="اعلان‌ها" style="position:relative;">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 10-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 01-3.4 0"/></svg>
        <span class="badge-dot" id="notifBellDot" style="display:none"></span>
      </button>
      <div class="dropdown notif-dropdown" id="notifDropdown">
        <div class="notif-dropdown-header">
          <span>اعلان‌ها</span>
          <button type="button" id="markAllNotifsRead">همه را خوانده‌شده کن</button>
        </div>
        <div class="notif-list" id="notifList"></div>
      </div>
      <button class="icon-btn" id="newChatBtn" aria-label="گفتگوی جدید">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20l7-16.5L3 15l6 1 1 6z"/></svg>
      </button>

      <div class="dropdown" id="hamburgerMenu">
        <button data-act="newchat"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20l7-16.5L3 15l6 1 1 6z"/></svg>گفتگوی جدید</button>
        <button data-act="newgroup"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="9" r="3"/><circle cx="17" cy="10" r="2.5"/><path d="M2 20c0-3.5 2.7-6 6-6s6 2.5 6 6"/><path d="M14.5 14.2c2.6.4 4.5 2.5 4.5 5.3"/></svg>گروه جدید</button>
        <button data-act="newchannel"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"/><path d="M11.6 16.8L13 21l1.8-.5"/></svg>کانال جدید</button>
        <button data-act="directory"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><path d="M11 8v3l2 2"/></svg>کشف گروه و کانال عمومی</button>
        <hr>
        <button data-act="saved"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 3h12v18l-6-4-6 4V3z"/></svg>پیام‌های ذخیره‌شده</button>
        <button data-act="starred"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15 9 22 9.5 17 14.5 18.5 22 12 18 5.5 22 7 14.5 2 9.5 9 9 12 2"/></svg>پیام‌های نشان‌شده</button>
        <button data-act="settings"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 00.34 1.87l.06.06a2 2 0 11-2.83 2.83l-.06-.06a1.7 1.7 0 00-1.87-.34 1.7 1.7 0 00-1 1.55V21a2 2 0 11-4 0v-.09a1.7 1.7 0 00-1-1.55 1.7 1.7 0 00-1.87.34l-.06.06a2 2 0 11-2.83-2.83l.06-.06a1.7 1.7 0 00.34-1.87 1.7 1.7 0 00-1.55-1H3a2 2 0 110-4h.09a1.7 1.7 0 001.55-1 1.7 1.7 0 00-.34-1.87l-.06-.06a2 2 0 112.83-2.83l.06.06a1.7 1.7 0 001.87.34H9a1.7 1.7 0 001-1.55V3a2 2 0 114 0v.09a1.7 1.7 0 001 1.55 1.7 1.7 0 001.87-.34l.06-.06a2 2 0 112.83 2.83l-.06.06a1.7 1.7 0 00-.34 1.87V9a1.7 1.7 0 001.55 1H21a2 2 0 110 4h-.09a1.7 1.7 0 00-1.55 1z"/></svg>تنظیمات</button>
        <hr>
        <button data-act="logout"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>خروج از حساب</button>
      </div>
    </div>

    <div class="folder-bar" id="folderBar" style="display:none"></div>
    <div class="chat-list" id="chatList">
      <?php
        $skeletonRow = '<div class="chat-item-skeleton"><div class="sk-avatar"></div><div class="sk-lines"><div class="sk-line w40"></div><div class="sk-line w85"></div></div></div>';
        echo str_repeat($skeletonRow, 7);
      ?>
    </div>
  </aside>

  <main class="chat-area" id="chatArea">
    <div class="empty-state" id="emptyState">
      <div class="glyph">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.38 8.38 0 01-.9 3.8 8.5 8.5 0 01-7.6 4.7 8.38 8.38 0 01-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 01-.9-3.8 8.5 8.5 0 014.7-7.6 8.38 8.38 0 013.8-.9h.5a8.48 8.48 0 018 8v.5z"/></svg>
      </div>
      <h2><?php echo h($emptyTitle); ?></h2>
      <p><?php echo h($emptyText); ?></p>
    </div>

    <div class="chat-window" id="chatWindow" style="display:none">
      <div class="chat-header">
        <button class="icon-btn back-btn" id="backBtn" aria-label="بازگشت">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6" transform="rotate(180 12 12)"/></svg>
        </button>
        <div class="who" id="chatHeaderWho">
          <div class="avatar sm" id="headerAvatar"></div>
          <div class="who-text">
            <div class="who-name" id="headerName"></div>
            <div class="who-status" id="headerStatus"></div>
          </div>
        </div>
        <div class="chat-header-actions">
          <button class="icon-btn" id="callBtn" aria-label="تماس صوتی"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 01-2.2 2 19.8 19.8 0 01-8.6-3.1 19.5 19.5 0 01-6-6 19.8 19.8 0 01-3.1-8.7A2 2 0 014.1 2h3a2 2 0 012 1.7c.1.9.3 1.9.6 2.8a2 2 0 01-.5 2.1L7.9 9.9a16 16 0 006 6l1.3-1.3a2 2 0 012.1-.5c.9.3 1.8.5 2.8.6a2 2 0 011.9 2.2z"/></svg></button>
          <button class="icon-btn" id="videoBtn" aria-label="تماس تصویری"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2"/></svg></button>
<button class="icon-btn" id="groupCallBtn" aria-label="تماس گروهی" style="display:none"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></button>
          <button class="icon-btn" id="searchInChatBtn" aria-label="جستجو در گفتگو"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.2" y2="16.2"/></svg></button>
          <button class="icon-btn" id="chatMenuBtn" aria-label="گزینه‌های بیشتر"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="5" r="1.4"/><circle cx="12" cy="12" r="1.4"/><circle cx="12" cy="19" r="1.4"/></svg></button>
        </div>
      </div>

      <div class="chat-search-bar" id="chatSearchBar">
        <input type="text" id="chatSearchInput" name="msg_filter_q" inputmode="search" enterkeyhint="search" placeholder="جستجو در این گفتگو" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" data-form-type="other" readonly onfocus="this.removeAttribute('readonly')">
        <button class="icon-btn" id="closeChatSearch" type="button"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
      </div>
      <div class="chat-search-results" id="chatSearchResults" style="display:none"></div>

      <div class="pinned-msg-banner" id="pinnedMsgBanner" style="display:none">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 17v5"/><path d="M9 3h6l1 6 3 3v2H5v-2l3-3z"/></svg>
        <div class="pinned-msg-text">
          <div class="pinned-msg-title">پیام سنجاق‌شده</div>
          <div class="pinned-msg-snippet" id="pinnedMsgSnippet"></div>
        </div>
        <button class="icon-btn" id="unpinMsgBtn" type="button" style="display:none" aria-label="برداشتن سنجاق"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
      </div>

      <div class="block-banner" id="blockBanner">شما این کاربر را مسدود کرده‌اید — پیامی رد و بدل نمی‌شود</div>

      <div class="outbox-banner" id="outboxBadge" style="display:none">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
        <span id="outboxBadgeText"></span>
      </div>
      <div class="messages" id="messagesEl"></div>
      <div class="jump-to-bottom-btn" id="jumpToBottomBtn">
        <span class="jtb-badge" id="jumpToBottomBadge">0</span>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><polyline points="19 12 12 19 5 12"/></svg>
      </div>

      <div class="reply-preview-bar" id="replyPreviewBar">
        <div class="rp-body">
          <div class="rp-title" id="rpTitle"></div>
          <div class="rp-snippet" id="rpSnippet"></div>
        </div>
        <button class="icon-btn" id="cancelReplyBtn" type="button"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
      </div>

      <div class="upload-progress-bar" id="uploadProgressBar" style="display:none">
        <div class="upload-progress-thumb" id="uploadProgressThumb"></div>
        <div class="upload-progress-info">
          <div class="upload-progress-name" id="uploadProgressName">در حال ارسال...</div>
          <div class="upload-progress-track"><div class="upload-progress-fill" id="uploadProgressFill"></div></div>
        </div>
        <div class="upload-progress-pct" id="uploadProgressPct">۰٪</div>
      </div>
      <div class="channel-readonly-notice" id="channelReadonlyNotice" style="display:none">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"/><path d="M11.6 16.8L13 21l1.8-.5"/></svg>
        <span id="roNoticeText">فقط ادمین‌های این کانال می‌توانند پیام ارسال کنند</span>
        <div class="ch-bar" id="chBar" style="display:none"><button type="button" id="chMuteBtn" class="ch-btn main"></button><button type="button" id="chShareBtn" class="ch-btn"></button></div>
      </div>
      <div class="chat-input-bar" id="chatInputBar">
        <button class="icon-btn" id="emojiBtn" aria-label="شکلک">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>
        </button>
        <button class="icon-btn" id="attachBtn" aria-label="پیوست">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.4 11.1L12.6 20a5 5 0 01-7-7l8.4-8.4a3.5 3.5 0 015 5L10.6 18a2 2 0 01-3-3l7.4-7.3"/></svg>
        </button>
        <div class="input-pill" id="inputPill">
          <textarea id="msgInput" placeholder="یک پیام بنویسید" rows="1"></textarea>
        </div>
        <div class="record-bar" id="recordBar">
          <div class="record-dot"></div>
          <div class="record-time" id="recordTime">۰۰:۰۰</div>
          <div class="record-hint">در حال ضبط پیام صوتی...</div>
          <button class="record-cancel" id="recordCancel" type="button">لغو</button>
        </div>
        <button class="icon-btn" id="videoNoteBtn" aria-label="پیام ویدیویی" title="ضبط پیام ویدیویی">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><polygon points="10 9 15 12 10 15 10 9" fill="currentColor" stroke="none"/></svg>
        </button>
        <button class="send-fab" id="sendBtn" aria-label="ارسال">
          <svg id="sendIcon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></svg>
        </button>

        <div class="attach-menu" id="attachMenu">
          <button class="attach-item" data-kind="image"><span class="a-ico" style="background:#a06bd6"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg></span>عکس</button>
          <button class="attach-item" data-kind="video"><span class="a-ico" style="background:#e0578a"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2"/></svg></span>ویدیو</button>
          <button class="attach-item" data-kind="document"><span class="a-ico" style="background:#5a8dee"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg></span>سند</button>
          <button class="attach-item" data-kind="audio" style="display:none">موسیقی</button>
          <button class="attach-item" data-kind="camera" style="display:none">دوربین</button>
          <button class="attach-item" data-kind="location"><span class="a-ico" style="background:#43c07f"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 6-9 12-9 12s-9-6-9-12a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/></svg></span>لوکیشن</button>
          <button class="attach-item" data-kind="card"><span class="a-ico" style="background:#2fa88f"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg></span>کارت بانکی</button>
          <button class="attach-item" data-kind="secret"><span class="a-ico" style="background:#34495e"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 018 0v4"/></svg></span>چت محرمانه</button>
          <button class="attach-item" data-kind="poll"><span class="a-ico" style="background:#e8912b"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg></span>نظرسنجی</button>
          <button class="attach-item" data-kind="schedule"><span class="a-ico" style="background:#4a8bda"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span>پیام زمان‌بندی‌شده</button>
          <button class="attach-item" data-kind="selfdestruct"><span class="a-ico" style="background:#7c6ee6"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a10 10 0 100 20 10 10 0 000-20z"/><path d="M12 6v6l4 2"/><path d="M4.9 4.9l1.4 1.4M19.1 4.9l-1.4 1.4"/></svg></span>پیام خودتخریب‌شونده</button>
        </div>

        <button class="icon-btn" id="stickerGifBtn" aria-label="استیکر و GIF">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="4"/><path d="M8.5 9.5c.3-1 1-1.5 1.5-1.5s1.2.5 1.5 1.5"/><path d="M13 9.5c.3-1 1-1.5 1.5-1.5s1.2.5 1.5 1.5"/><path d="M8 14.5c1 1.3 2.4 2 4 2s3-.7 4-2"/></svg>
        </button>
        <div class="sticker-gif-panel" id="stickerGifPanel">
          <div class="sgp-tabs">
            <button type="button" class="active" data-tab="emoji">ایموجی</button>
            <button type="button" data-tab="sticker">استیکر</button>
            <button type="button" data-tab="gif">GIF</button>
          </div>
          <div class="sgp-cats" id="sgpCats"></div>
          <div class="sgp-body" id="sgpBody"></div>
          <div class="sgp-upload-row" id="sgpUploadRow" style="display:none">
            <button type="button" id="sgpUploadGifBtn"><svg viewBox="0 0 24 24" class="kic" style="width:18px;height:18px;vertical-align:-4px;margin-inline-end:6px" aria-hidden="true"><path class="ks" d="M5 19.5h14"/><path class="ka" d="M12 16V5M7.8 9 12 4.8 16.2 9"/></svg>آپلود GIF جدید</button>
          </div>
        </div>
        <input type="file" id="gifFileInput" accept="image/gif,video/mp4,image/webp" style="display:none">

        <div class="emoji-picker" id="emojiPicker"></div>
        <div class="emoji-sheet-backdrop" id="emojiSheetBackdrop"></div>
        <input type="file" id="imageFileInput" accept="image/*,video/*" multiple style="display:none">
        <input type="file" id="videoFileInput" accept="video/*" multiple style="display:none">
        <input type="file" id="docFileInput" multiple style="display:none">
        <input type="file" id="cameraFileInput" accept="image/*,video/*" capture="environment" style="display:none">
        <input type="file" id="audioFileInput" accept="audio/*,.mp3,.m4a,.wav,.flac,.ogg,.aac,.opus" multiple style="display:none">
        <div class="ap-backdrop" id="albumPicker" hidden>
          <div class="ap-sheet" role="dialog" aria-label="ارسال عکس">
            <div class="ap-head">
              <button type="button" class="ap-x" id="apClose" aria-label="بستن"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
              <div class="ap-title" id="apTitle">ارسال عکس</div>
              <button type="button" class="ap-addbtn" id="apAdd">افزودن</button>
            </div>
            <div class="ap-grid" id="apGrid"></div>
            <div class="ap-foot">
              <input type="text" id="apCaption" placeholder="افزودن توضیح…" maxlength="500" enterkeyhint="send" autocomplete="off">
              <button type="button" class="ap-send" id="apSend" aria-label="ارسال"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5M5.5 11.5 12 5l6.5 6.5"/></svg></button>
            </div>
          </div>
        </div>
        <div class="video-note-overlay" id="videoNoteOverlay">
          <div class="video-note-circle-wrap">
            <video id="videoNotePreview" autoplay muted playsinline></video>
            <div class="video-note-rec-dot"></div>
          </div>
          <div class="video-note-time" id="videoNoteTime">۰۰:۰۰</div>
          <div class="video-note-actions">
            <button class="video-note-cancel" id="videoNoteCancel" type="button">لغو</button>
            <button class="video-note-send" id="videoNoteSend" type="button" aria-label="ارسال">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
            </button>
          </div>
        </div>
      </div>
      <div class="drop-overlay" id="dropOverlay">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
        فایل را اینجا رها کنید
      </div>
    </div>
  </main>

  <div class="overlay" id="overlay"></div>

  <aside class="panel" id="settingsPanel">
    <div class="panel-header">
      <button class="icon-btn" id="closeSettings"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg></button>
      <h3>تنظیمات</h3>
    </div>
    <div class="settings-tabs" id="settingsTabs">
      <button class="settings-tab-btn active" data-tab="profile">
        <span class="stb-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 20c0-4.4 3.6-8 8-8s8 3.6 8 8"/></svg></span>
        <b>پروفایل</b>
      </button>
      <button class="settings-tab-btn" data-tab="privacy">
        <span class="stb-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l8 4v6c0 5-3.4 8.7-8 10-4.6-1.3-8-5-8-10V6l8-4z"/></svg></span>
        <b>حریم خصوصی</b>
      </button>
      <button class="settings-tab-btn" data-tab="notif">
        <span class="stb-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 00-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 01-3.46 0"/></svg></span>
        <b>اعلان‌ها</b>
      </button>
      <button class="settings-tab-btn" data-tab="appearance">
        <span class="stb-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 2a7 7 0 000 14 3.5 3.5 0 010 7"/><circle cx="7.5" cy="10.5" r="1"/><circle cx="12" cy="6.5" r="1"/><circle cx="16.5" cy="10.5" r="1"/></svg></span>
        <b>ظاهر</b>
      </button>
      <button class="settings-tab-btn" data-tab="data">
        <span class="stb-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/></svg></span>
        <b>داده</b>
      </button>
    </div>
    <div class="panel-body">

      <div class="settings-tab-page" data-page="profile">
        <div class="profile-block">
          <div class="profile-banner"></div>
          <div class="avatar xl" id="profileAvatar"></div>
          <div class="profile-hero-name" id="profileHeroName"></div>
          <div class="profile-hero-bio" id="profileHeroBio"></div>
          <?php if ((int) $me['is_verified'] === 1): ?>
          <div style="display:flex;align-items:center;gap:5px;color:#2AABEE;font-size:12.5px;font-weight:600;position:relative;z-index:1;margin-top:2px">
            <span class="v-badge"><svg viewBox="0 0 22 22" fill="currentColor"><path d="M11 1l2.4 1.3 2.7-.5 1.3 2.4 2.4 1.3-.5 2.7 1.3 2.4-1.3 2.4.5 2.7-2.4 1.3-1.3 2.4-2.7-.5L11 21l-2.4-1.3-2.7.5-1.3-2.4-2.4-1.3.5-2.7L1.4 11l1.3-2.4-.5-2.7 2.4-1.3L5.9.8l2.7.5z"/><path d="M7.5 11.2l2.2 2.2 4.8-4.8" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
            حساب تایید‌شده
          </div>
          <?php endif; ?>
          <button class="mini-btn" id="showProfileQrBtn" type="button" style="position:relative;z-index:1;margin-top:10px">نمایش QR پروفایل</button>
        </div>
        <div class="section-label">عکس‌های پروفایل</div>
        <div class="photo-gallery" id="photoGallery"></div>
        <input type="file" id="photoUploadInput" accept="image/*" style="display:none">
        <div class="profile-edit-row">
          <div class="field"><label>نام</label><input id="profileName" type="text" maxlength="60"></div>
          <div class="field">
            <label>آیدی کاربری (یوزرنیم)</label>
            <div class="invite-link-row" style="margin-bottom:0">
              <input id="profileUsername" name="profile_handle" type="text" maxlength="20" dir="ltr" placeholder="username" style="text-align:left" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" data-form-type="other">
              <button class="icon-btn" id="saveUsernameBtn" aria-label="ذخیره یوزرنیم"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></button>
            </div>
          </div>
          <div class="field"><label>درباره من</label><textarea id="profileBio" maxlength="150"></textarea></div>
          <?php if (is_real_phone((string) $me['phone'])): ?><div class="field"><label>شماره موبایل</label><input type="text" value="<?php echo h($me['phone']); ?>" disabled style="opacity:.6" dir="ltr"></div><?php endif; ?>
          <?php
            $__ids = []; foreach (oauth_user_identities($pdo = db(), $myId) as $__i) $__ids[$__i['provider']] = $__i;
            $__icon = ['google' => '<svg viewBox="0 0 48 48" aria-hidden="true" style="width:22px;height:22px"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>',
                       'discord' => '<svg viewBox="0 0 24 24" fill="#fff" aria-hidden="true" style="width:20px;height:20px"><path d="M20.317 4.37a19.79 19.79 0 00-4.885-1.515.074.074 0 00-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 00-5.487 0 12.64 12.64 0 00-.617-1.25.077.077 0 00-.079-.037A19.74 19.74 0 003.677 4.37a.07.07 0 00-.032.027C.533 9.046-.32 13.58.099 18.057a.082.082 0 00.031.057 19.9 19.9 0 005.993 3.03.078.078 0 00.084-.028c.462-.63.874-1.295 1.226-1.994a.076.076 0 00-.041-.106 13.1 13.1 0 01-1.872-.892.077.077 0 01-.008-.128c.126-.094.252-.192.372-.291a.074.074 0 01.078-.01c3.928 1.793 8.18 1.793 12.061 0a.074.074 0 01.079.009c.12.099.246.198.373.292a.077.077 0 01-.006.127 12.3 12.3 0 01-1.873.892.077.077 0 00-.041.107c.36.698.772 1.362 1.225 1.993a.076.076 0 00.084.028 19.84 19.84 0 006.002-3.03.077.077 0 00.032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 00-.031-.03zM8.02 15.33c-1.183 0-2.157-1.086-2.157-2.419 0-1.333.956-2.419 2.157-2.419 1.21 0 2.176 1.095 2.157 2.42 0 1.332-.956 2.418-2.157 2.418zm7.975 0c-1.183 0-2.157-1.086-2.157-2.419 0-1.333.955-2.419 2.157-2.419 1.21 0 2.176 1.095 2.157 2.42 0 1.332-.947 2.418-2.157 2.418z"/></svg>'];
          ?>
          <div class="section-label" style="margin-top:18px">حساب‌های متصل</div>
          <p class="s-sub" style="margin:0 0 8px;line-height:1.9">با هرکدام از حساب‌های متصل‌شده می‌توانید بدون رمز وارد شوید.</p>
          <?php foreach (OAUTH_PROVIDERS as $__p): $__on = isset($__ids[$__p]); $__lab = oauth_provider_meta($__p)['label']; ?>
          <div class="settings-row" style="cursor:default" data-oauth-row="<?php echo $__p; ?>">
            <div class="s-ico" style="background:<?php echo $__p === 'discord' ? '#4752c4' : '#fff;border:1px solid #dadce0'; ?>"><?php echo $__icon[$__p]; ?></div>
            <div class="s-text"><div class="s-title"><bdi><?php echo $__lab; ?></bdi></div><div class="s-sub" dir="auto"><?php echo $__on ? h($__ids[$__p]['email'] ?: ($__ids[$__p]['display_name'] ?: 'متصل')) : 'متصل نیست'; ?></div></div>
            <?php if ($__on): ?>
              <button type="button" class="seg-btn oauth-unlink" data-provider="<?php echo $__p; ?>" style="flex:none;padding:8px 14px;border-radius:10px;font-weight:700;color:var(--danger)">قطع اتصال</button>
            <?php elseif (oauth_provider_enabled($__p)): ?>
              <a class="seg-btn" style="flex:none;padding:8px 14px;border-radius:10px;font-weight:700;text-decoration:none;color:var(--link-ink, var(--accent))" href="oauth.php?action=start&amp;provider=<?php echo $__p; ?>&amp;intent=link&amp;t=<?php echo h(csrf_token()); ?>">اتصال</a>
            <?php else: ?>
              <span class="s-sub" style="flex:none">غیرفعال</span>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
          <div id="oauthUnlinkBox" style="display:none;margin:8px 0 4px">
            <div class="field"><label for="oauthUnlinkPw" id="oauthUnlinkLbl">رمز عبور فعلی</label><input type="password" id="oauthUnlinkPw" dir="ltr" autocomplete="current-password"></div>
            <button class="auth-btn" id="oauthUnlinkGo" type="button" style="background:var(--danger)">قطع اتصال</button>
          </div>

          <div class="section-label" style="margin-top:18px">تغییر رمز عبور</div>
          <div class="field"><label for="pwCur">رمز عبور فعلی</label><input type="password" id="pwCur" dir="ltr" autocomplete="current-password"></div>
          <div class="field"><label for="pwNew">رمز عبور جدید (حداقل ۸ کاراکتر)</label><input type="password" id="pwNew" dir="ltr" autocomplete="new-password"></div>
          <div class="field"><label for="pwNew2">تکرار رمز عبور جدید</label><input type="password" id="pwNew2" dir="ltr" autocomplete="new-password"></div>
          <button class="auth-btn" id="pwChangeBtn" type="button">تغییر رمز عبور</button>
          <button class="auth-btn" id="saveProfileBtn" type="button">ذخیره تغییرات</button>
        </div>
        <div class="logout-btn" id="logoutBtn2">خروج از حساب کاربری</div>
      </div>

      <div class="settings-tab-page" data-page="privacy" style="display:none">
        <div class="section-label">آخرین بازدید و وضعیت آنلاین</div>
        <div class="settings-row" style="cursor:default">
          <div class="s-text">
            <div class="s-title">چه کسی آخرین بازدید و وضعیت آنلاینم را ببیند</div>
          </div>
        </div>
        <div class="seg-control" id="lastSeenPrivacySeg">
          <button data-val="everyone" class="seg-btn">همه</button>
          <button data-val="nobody" class="seg-btn">هیچ‌کس</button>
        </div>

        <div class="section-label">عکس پروفایل</div>
        <div class="settings-row" style="cursor:default">
          <div class="s-text"><div class="s-title">چه کسی عکس/رنگ پروفایلم را ببیند</div></div>
        </div>
        <div class="seg-control" id="avatarPrivacySeg">
          <button data-val="everyone" class="seg-btn">همه</button>
          <button data-val="nobody" class="seg-btn">هیچ‌کس</button>
        </div>

        <div class="section-label">فروشگاه</div>
        <a class="settings-row" href="shop.php?manage=1" target="_blank" rel="noopener" style="text-decoration:none;color:inherit">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #f0a13f 78%, white 20%), #f0a13f)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg></div>
          <div class="s-text"><div class="s-title">فروشگاه من</div><div class="s-sub">محصولات، سفارش‌ها و کارت پرداخت</div></div>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:18px;height:18px;color:var(--text-3)"><polyline points="9 18 15 12 9 6"/></svg>
        </a>
        <a class="settings-row" href="shop.php?orders=1" target="_blank" rel="noopener" style="text-decoration:none;color:inherit">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, var(--accent) 78%, white 20%), var(--accent))"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.7 13.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 6H6"/></svg></div>
          <div class="s-text"><div class="s-title">سفارش‌های من</div><div class="s-sub">پیگیری خریدها از فروشگاه‌ها</div></div>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:18px;height:18px;color:var(--text-3)"><polyline points="9 18 15 12 9 6"/></svg>
        </a>

        <div class="section-label">کاربران مسدودشده</div>
        <div class="settings-row" id="openBlockedBtn">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #e53e3e 78%, white 20%), #e53e3e)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="4.9" y1="4.9" x2="19.1" y2="19.1"/></svg></div>
          <div class="s-text"><div class="s-title">مدیریت کاربران مسدودشده</div><div class="s-sub" id="blockedCountSub">مشاهده لیست</div></div>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:18px;height:18px;color:var(--text-3)"><polyline points="9 18 15 12 9 6"/></svg>
        </div>

        <div class="section-label">امنیت</div>
        <div class="settings-row" id="openSessionsBtn">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #43b581 78%, white 20%), #43b581)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg></div>
          <div class="s-text"><div class="s-title">دستگاه‌های متصل</div><div class="s-sub">مشاهده و خروج از راه دور</div></div>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:18px;height:18px;color:var(--text-3)"><polyline points="9 18 15 12 9 6"/></svg>
        </div>
        <div class="settings-row" id="openAppLockBtn">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #8b5cf6 78%, white 20%), #8b5cf6)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg></div>
          <div class="s-text"><div class="s-title">قفل اپ با پین</div><div class="s-sub" id="appLockStatusSub">غیرفعال</div></div>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:18px;height:18px;color:var(--text-3)"><polyline points="9 18 15 12 9 6"/></svg>
        </div>
        <?php if (is_real_phone((string) $me['phone'])): ?>
        <div class="settings-row" id="open2faBtn">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, var(--accent) 78%, white 20%), var(--accent))"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l8 4v6c0 5-3.5 8.5-8 10-4.5-1.5-8-5-8-10V6l8-4z"/><path d="M9.5 12l1.8 1.8L15 10"/></svg></div>
          <div class="s-text"><div class="s-title">تایید دو مرحله‌ای با پیامک</div><div class="s-sub" id="tfaStatusSub">غیرفعال</div></div>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:18px;height:18px;color:var(--text-3)"><polyline points="9 18 15 12 9 6"/></svg>
        </div>
        <?php endif; ?>
      </div>

      <div class="settings-tab-page" data-page="notif" style="display:none">
        <div class="settings-row" style="cursor:default">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #e8912b 78%, white 20%), #e8912b)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 10-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 01-3.4 0"/></svg></div>
          <div class="s-text"><div class="s-title">بی‌صدا کردن همه اعلان‌ها</div><div class="s-sub">هیچ صدا و اعلانی از هیچ گفتگویی دریافت نمی‌کنید</div></div>
          <div class="switch" id="muteAllSwitch"><div class="knob"></div></div>
        </div>
        <div class="settings-row" style="cursor:default">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #4a8bda 78%, white 20%), #4a8bda)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg></div>
          <div class="s-text"><div class="s-title">صدای اعلان پیام جدید</div></div>
          <div class="switch" id="notifSoundSwitch"><div class="knob"></div></div>
        </div>
        <div class="settings-row" style="cursor:default">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #7c6ee6 78%, white 20%), #7c6ee6)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg></div>
          <div class="s-text"><div class="s-title">پیش‌نمایش متن پیام در لیست گفتگوها</div><div class="s-sub">اگر خاموش باشد، بجای متن پیام «پیام جدید» نشان داده می‌شود</div></div>
          <div class="switch" id="notifPreviewSwitch"><div class="knob"></div></div>
        </div>

        <div class="section-label">اعلان‌های بیرون از برنامه</div>
        <div class="settings-row" style="cursor:default">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #25D366 78%, white 20%), #25D366)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 10-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 01-3.4 0"/></svg></div>
          <div class="s-text"><div class="s-title">دریافت اعلان حتی وقتی سایت بسته است</div><div class="s-sub" id="pushStatusSub">وضعیت را بررسی کنید</div></div>
          <div class="switch" id="pushEnableSwitch"><div class="knob"></div></div>
        </div>
        <div class="settings-row" id="pushTestRow" style="cursor:pointer">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #4a8bda 78%, white 20%), #4a8bda)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg></div>
          <div class="s-text"><div class="s-title">ارسال یک اعلان آزمایشی</div><div class="s-sub">برای اطمینان از فعال‌بودن اعلان‌ها</div></div>
        </div>

        <div class="section-label">نصب برنامه روی گوشی/کامپیوتر</div>
        <div class="settings-row" id="pwaInstallRow" style="cursor:pointer; display:none">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #8b5cf6 78%, white 20%), #8b5cf6)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg></div>
          <div class="s-text"><div class="s-title">افزودن به صفحه اصلی</div><div class="s-sub">نصب سریع بدون نیاز به استور</div></div>
        </div>
        <div class="settings-row" id="pwaInstalledRow" style="cursor:default; display:none">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #43b581 78%, white 20%), #43b581)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></div>
          <div class="s-text"><div class="s-title">برنامه نصب شده است</div></div>
        </div>
      </div>

      <div class="settings-tab-page" data-page="appearance" style="display:none">
        <div class="section-label">پیروی از تنظیمات سیستم</div>
        <div class="settings-row" style="cursor:default">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #4a8bda 78%, white 20%), #4a8bda)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg></div>
          <div class="s-text"><div class="s-title">پیروی از تنظیمات سیستم</div><div class="s-sub">حالت شب/روز خودکار بر اساس گوشی یا سیستم شما</div></div>
          <div class="switch" id="autoThemeSwitch"><div class="knob"></div></div>
        </div>
        <div class="settings-row" style="cursor:default" id="manualDarkRow">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #7c6ee6 78%, white 20%), #7c6ee6)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.8A9 9 0 1111.2 3 7 7 0 0021 12.8z"/></svg></div>
          <div class="s-text"><div class="s-title">حالت شب</div></div>
          <div class="switch" id="darkSwitch"><div class="knob"></div></div>
        </div>

        <div class="section-label">رنگ اصلی برنامه</div>
        <div class="theme-row">
          <div class="theme-swatch" data-theme="gold"><div class="dot" style="background:linear-gradient(135deg,#F2BD3A,#C98A12)"></div></div>
          <div class="theme-swatch" data-theme="sky"><div class="dot" style="background:linear-gradient(135deg,#2AABEE,#229ED9)"></div></div>
          <div class="theme-swatch" data-theme="leaf"><div class="dot" style="background:linear-gradient(135deg,#25D366,#128C7E)"></div></div>
          <div class="theme-swatch" data-theme="rose"><div class="dot" style="background:linear-gradient(135deg,#e0578a,#c93c70)"></div></div>
          <div class="theme-swatch" data-theme="violet"><div class="dot" style="background:linear-gradient(135deg,#8b5cf6,#6d3ce0)"></div></div>
          <div class="theme-swatch" data-theme="amber"><div class="dot" style="background:linear-gradient(135deg,#e8912b,#cc7710)"></div></div>
          <div class="theme-swatch" data-theme="slate"><div class="dot" style="background:linear-gradient(135deg,#5b7285,#42596b)"></div></div>
        </div>

        <div class="section-label">اندازه فونت</div>
        <div class="seg-control" id="fontSizeSeg">
          <button data-val="small" class="seg-btn" style="font-size:12px">کوچک</button>
          <button data-val="medium" class="seg-btn" style="font-size:14px">متوسط</button>
          <button data-val="large" class="seg-btn" style="font-size:16px">بزرگ</button>
        </div>

        <div class="section-label">پس‌زمینه گفتگو</div>
        <div class="wallpaper-row" id="wallpaperRow">
          <div class="wp-swatch" data-wp="telegram"><div class="wp-preview wp-telegram"></div><span>تلگرام</span></div>
          <div class="wp-swatch" data-wp="default"><div class="wp-preview wp-default"></div><span>ساده</span></div>
          <div class="wp-swatch" data-wp="soft"><div class="wp-preview wp-soft"></div><span>ملایم</span></div>
          <div class="wp-swatch" data-wp="dots"><div class="wp-preview wp-dots"></div><span>نقطه‌ای</span></div>
          <div class="wp-swatch" data-wp="paper"><div class="wp-preview wp-paper"></div><span>راه‌راه</span></div>
        </div>
      </div>

      <div class="settings-tab-page" data-page="data" style="display:none">
        <div class="settings-row" style="cursor:default">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #25D366 78%, white 20%), #25D366)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg></div>
          <div class="s-text"><div class="s-title">دانلود خودکار عکس‌ها</div><div class="s-sub">اگر خاموش باشد، برای دیدن عکس باید رویش لمس کنید</div></div>
          <div class="switch" id="autoDownloadSwitch"><div class="knob"></div></div>
        </div>
        <div class="settings-row" style="cursor:pointer" id="clearCacheBtn">
          <div class="s-ico" style="background: linear-gradient(150deg, color-mix(in srgb, #e53e3e 78%, white 20%), #e53e3e)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/></svg></div>
          <div class="s-text"><div class="s-title">پاک‌کردن کش محلی برنامه</div><div class="s-sub">حافظه موقت مرورگر برای این برنامه پاک می‌شود و صفحه دوباره بارگذاری می‌شود</div></div>
        </div>
      </div>

    </div>
  </aside>

  <aside class="panel" id="blockedPanel">
    <div class="panel-header">
      <button class="icon-btn" id="closeBlocked"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg></button>
      <h3>کاربران مسدودشده</h3>
    </div>
    <div class="panel-body" id="blockedListEl"></div>
  </aside>

  <aside class="panel" id="contactsPanel">
    <div class="panel-header">
      <button class="icon-btn" id="closeContacts"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg></button>
      <h3 id="contactsTitle">مخاطبین</h3>
    </div>
    <div class="group-mode-bar" id="groupModeBar" style="display:none">
      <span id="groupPickCount" style="font-size:13px;color:var(--text-2)">۰ نفر انتخاب شد</span>
      <button class="link" id="groupNextBtn" type="button">بعدی</button>
    </div>
    <div class="group-name-field" id="groupNameField">
      <input type="text" id="groupNameInput" name="grp_new_title" placeholder="نام گروه را وارد کنید" maxlength="80" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" data-form-type="other" readonly onfocus="this.removeAttribute('readonly')">
    </div>
    <div class="contact-search">
      <input type="text" id="contactSearchInput" name="contact_filter_q" inputmode="search" enterkeyhint="search" placeholder="جستجوی نام یا شماره موبایل" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" data-form-type="other" readonly onfocus="this.removeAttribute('readonly')">
    </div>
    <label id="fwdHideRow" style="display:none;align-items:center;gap:8px;padding:8px 16px;font-size:13.5px;color:var(--text-1);cursor:pointer"><input type="checkbox" id="fwdHide" style="width:18px;height:18px"> ارسال بدون نام فرستندهٔ اصلی</label>
    <div class="panel-body" id="contactsList"></div>
    <button class="group-create-fab" id="groupCreateFab" type="button">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
    </button>
    <button class="group-create-fab fwd-send-fab" id="fwdSendFab" type="button" aria-label="ارسال فوروارد">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 2 11 13"/><path d="M22 2 15 22l-4-9-9-4z"/></svg>
      <span id="fwdSendCount"></span>
    </button>
  </aside>

  <aside class="panel" id="groupInfoPanel">
    <div class="panel-header">
      <button class="icon-btn" id="closeGroupInfo"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg></button>
      <h3>اطلاعات گروه</h3>
    </div>
    <div class="panel-body">
      <div class="info-header">
        <div class="avatar xl" id="groupInfoAvatar"></div>
        <div class="name" id="groupInfoName"></div>
        <div class="sub" id="groupInfoSub"></div>
        <div id="giHeroExtra"></div>
      </div>
      <div class="group-desc" id="groupDescView" style="display:none"></div>
      <div class="group-desc-edit" id="groupDescEdit" style="display:none">
        <input type="text" id="groupTitleInput" placeholder="نام گروه" style="width:100%;background:var(--input-bg);border-radius:10px;padding:10px 12px;font-size:14px;margin-bottom:8px">
        <textarea id="groupDescInput" placeholder="توضیحات گروه (اختیاری)"></textarea>
        <button class="auth-btn" id="saveGroupInfoBtn" type="button" style="margin-top:8px">ذخیره</button>
      </div>
      <div id="giPro"></div>
      <div class="group-admin-tools" id="groupAdminTools" style="display:none">
        <div id="legacyInvite" style="display:none">
        <div class="section-label">لینک دعوت</div>
        <div class="invite-link-row">
          <input type="text" id="inviteLinkInput" readonly dir="ltr">
          <button class="icon-btn" id="copyInviteBtn" aria-label="کپی"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg></button>
        </div>
        <div class="invite-actions">
          <button class="mini-btn" id="regenInviteBtn" type="button">ساخت لینک جدید</button>
          <label class="mini-toggle"><input type="checkbox" id="inviteEnabledToggle"> لینک فعال باشد</label>
        </div>
        </div>

        <div class="section-label">دایرکتوری عمومی</div>
        <label class="settings-row" style="padding:10px 0;border:none">
          <div class="s-text"><div class="s-title">نمایش در دایرکتوری عمومی</div><div class="s-sub">هر کسی بدون دعوت می‌تواند پیدا و عضو شود</div></div>
          <input type="checkbox" id="isPublicToggle" style="width:20px;height:20px;flex-shrink:0">
        </label>

        <div class="section-label" id="channelUsernameLabel" style="display:none">لینک عمومی کانال</div>
        <div class="invite-link-row" id="channelUsernameRow" style="display:none">
          <input type="text" id="channelUsernameInput" name="chan_handle" placeholder="یوزرنیم انگلیسی (مثال: mychannel)" dir="ltr" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" data-form-type="other">
          <button class="icon-btn" id="saveChannelUsernameBtn" aria-label="ذخیره"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></button>
        </div>

        <div class="section-label">حالت آهسته (Slow mode)</div>
        <select id="slowModeSelect" style="background:var(--input-bg);border-radius:10px;padding:10px 12px;font-size:13.5px;width:100%">
          <option value="0">خاموش</option>
          <option value="10">۱۰ ثانیه</option>
          <option value="30">۳۰ ثانیه</option>
          <option value="60">۱ دقیقه</option>
          <option value="300">۵ دقیقه</option>
          <option value="900">۱۵ دقیقه</option>
          <option value="3600">۱ ساعت</option>
        </select>

        <button class="mini-btn" id="openGroupStatsBtn" type="button" style="width:100%;text-align:center;margin-top:14px"><svg viewBox="0 0 24 24" class="kic gi-i" style="width:18px;height:18px;vertical-align:-4px;margin-inline-end:6px" aria-hidden="true"><path class="ks" d="M3.4 20.6h17.2"/><rect class="bar" x="4.8" y="13.6" width="3.6" height="7" rx="1.1" fill="currentColor" fill-opacity=".25" stroke="currentColor"/><rect x="10.2" y="9.6" width="3.6" height="11" rx="1.1" fill="currentColor" fill-opacity=".25" stroke="currentColor"/><rect x="15.6" y="12" width="3.6" height="8.6" rx="1.1" fill="currentColor" fill-opacity=".25" stroke="currentColor"/></svg>آمار گروه/کانال</button>
        <button class="mini-btn" id="openAdminLogBtn" type="button" style="width:100%;text-align:center;margin-top:8px"><svg viewBox="0 0 24 24" class="kic gi-i" style="width:18px;height:18px;vertical-align:-4px;margin-inline-end:6px" aria-hidden="true"><rect class="kf ks" x="4" y="3.5" width="16" height="17" rx="2.4"/><path class="ka" d="M8 9h8M8 13h8M8 17h5"/></svg>تاریخچه مدیریت</button>
        <div id="adminLogList" style="display:none;margin-top:10px;max-height:220px;overflow-y:auto"></div>
      </div>
      <div class="section-label" id="groupMembersLabel">اعضا</div>
      <div class="add-member-btn" id="addMemberBtn" style="display:none">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
        <span id="addMemberBtnLabel">افزودن عضو</span>
      </div>
      <div id="groupMembersList"></div>
      <div class="leave-group-btn" id="leaveGroupBtn">ترک گروه</div>
    </div>
  </aside>

  <aside class="panel" id="starredPanel">
    <div class="panel-header">
      <button class="icon-btn" id="closeStarred"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg></button>
      <h3>پیام‌های نشان‌شده</h3>
    </div>
    <div class="panel-body" id="starredList"></div>
  </aside>

  <aside class="panel" id="sessionsPanel">
    <div class="panel-header">
      <button class="icon-btn" id="closeSessions"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg></button>
      <h3>دستگاه‌های متصل</h3>
    </div>
    <div class="panel-body" id="sessionsList"></div>
    <div style="padding:14px 18px">
      <button class="mini-btn" id="revokeAllSessionsBtn" type="button" style="width:100%;text-align:center;color:var(--danger)">خروج از تمام دستگاه‌های دیگر</button>
    </div>
  </aside>

  <aside class="panel" id="appLockPanel">
    <div class="panel-header">
      <button class="icon-btn" id="closeAppLock"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg></button>
      <h3>قفل اپ با پین</h3>
    </div>
    <div class="panel-body" style="padding:20px">
      <div id="appLockOffState">
        <p style="font-size:13px;color:var(--text-2);line-height:1.9;margin-bottom:16px">با فعال‌کردن این گزینه، هر بار که به این صفحه برمی‌گردید (بعد از خروج از تب یا قفل گوشی)، باید یک پین ۴ رقمی وارد کنید.</p>
        <div class="field"><label>پین جدید (۴ رقم)</label><input type="password" id="newPinInput" name="app_pin_new" maxlength="4" inputmode="numeric" dir="ltr" placeholder="••••" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true"></div>
        <div class="field"><label>تکرار پین</label><input type="password" id="newPinInput2" name="app_pin_new2" maxlength="4" inputmode="numeric" dir="ltr" placeholder="••••" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true"></div>
        <button class="auth-btn" id="setPinBtn" type="button">فعال‌سازی قفل</button>
      </div>
      <div id="appLockOnState" style="display:none">
        <p style="font-size:13px;color:var(--text-2);line-height:1.9;margin-bottom:16px">قفل اپ فعال است.</p>
        <button class="auth-btn" id="removePinBtn" type="button" style="background:var(--danger)">غیرفعال‌کردن قفل</button>
      </div>
    </div>
  </aside>

  <aside class="panel" id="tfaPanel">
    <div class="panel-header">
      <button class="icon-btn" id="closeTfa"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg></button>
      <h3>تایید دو مرحله‌ای با پیامک</h3>
    </div>
    <div class="panel-body" style="padding:20px">
      <div id="tfaOffState">
        <p style="font-size:13px;color:var(--text-2);line-height:1.9;margin-bottom:16px">با فعال‌کردن این گزینه، بعد از هر بار وارد کردن رمز عبور برای ورود، یک کد پیامکی هم به شماره‌ی خودتان ارسال می‌شود و باید تایید شود.</p>
        <button class="auth-btn" id="tfaRequestBtn" type="button">ارسال کد تایید</button>
        <div id="tfaCodeStep" style="display:none;margin-top:16px">
          <div class="field"><label id="tfaCodeLabel">کد ارسال‌شده را وارد کنید</label><input type="text" id="tfaCodeInput" name="tfa_code" autocomplete="one-time-code" maxlength="6" inputmode="numeric" dir="ltr" placeholder="• • • • • •"></div>
          <button class="auth-btn" id="tfaConfirmBtn" type="button">تایید و فعال‌سازی</button>
        </div>
      </div>
      <div id="tfaOnState" style="display:none">
        <p style="font-size:13px;color:var(--text-2);line-height:1.9;margin-bottom:16px">تایید دو مرحله‌ای فعال است.</p>
        <div class="field"><label>رمز عبور فعلی</label><input type="password" id="tfaDisablePassword" name="tfa_off_pw" autocomplete="off" data-lpignore="true" data-1p-ignore="true" dir="ltr" placeholder="برای غیرفعال‌سازی، رمز عبور را وارد کنید"></div>
        <button class="auth-btn" id="tfaDisableBtn" type="button" style="background:var(--danger)">غیرفعال‌کردن</button>
      </div>
    </div>
  </aside>

  <aside class="panel" id="directoryPanel">
    <div class="panel-header">
      <button class="icon-btn" id="closeDirectory"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg></button>
      <h3>کشف گروه و کانال عمومی</h3>
    </div>
    <div class="search-box" style="margin:10px 14px;width:auto;flex:none">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
      <input type="text" id="directorySearchInput" name="dir_filter_q" inputmode="search" enterkeyhint="search" placeholder="جستجو در دایرکتوری عمومی" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" data-form-type="other" readonly onfocus="this.removeAttribute('readonly')">
    </div>
    <div class="panel-body" id="directoryList"></div>
  </aside>

  <div class="context-menu" id="contextMenu"></div>
  <div class="seen-by-popup" id="seenByPopup"></div>
  <div class="seen-by-backdrop" id="seenByBackdrop"></div>

  <nav class="bottom-nav" id="bottomNav">
    <button class="bn-item" id="bnContacts" data-tab="contacts" aria-label="مخاطبین">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" data-lu="1"><circle cx="12" cy="8" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/></svg>
      <b>مخاطبین</b>
    </button>
    <button class="bn-item" id="bnCalls" data-tab="calls" aria-label="تماس‌ها">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" data-lu="1"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.2a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg>
      <span class="badge-dot" id="bnCallsDot" style="display:none"></span>
      <b>تماس‌ها</b>
    </button>
    <button class="bn-item active" id="bnChat" data-tab="chat" aria-label="گفتگوها">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" data-lu="1"><path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/></svg>
      <span class="badge-dot" id="bnChatDot" style="display:none"></span>
      <b>گفتگوها</b>
    </button>
    <button class="bn-item" id="bnProfile" data-tab="profile" aria-label="تنظیمات">
      <span class="bn-avatar" id="bnAvatar"></span>
      <b>تنظیمات</b>
    </button>
  </nav>

  <section class="tab-view" id="tabContacts" hidden>
    <div class="tv-head"><h3>مخاطبین</h3><button type="button" class="icon-btn" id="tvAddContact" aria-label="گفتگوی جدید"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></button></div>
    <div class="tv-search"><input type="text" id="tvContactsSearch" placeholder="جستجو" autocomplete="off" enterkeyhint="search"></div>
    <div class="tv-list" id="tvContactsList"></div>
  </section>
  <section class="tab-view" id="tabCalls" hidden>
    <div class="tv-head"><h3>تماس‌ها</h3></div>
    <div class="tv-list" id="tvCallsList"></div>
  </section>
        <div class="ap-backdrop" id="addContactSheet" hidden>
          <div class="ap-sheet" role="dialog" aria-label="مخاطب جدید">
            <div class="ap-head">
              <button type="button" class="ap-x" id="acClose" aria-label="بستن"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
              <div class="ap-title">مخاطب جدید</div>
              <span style="min-width:48px"></span>
            </div>
            <div class="ac-form">
              <input type="text" id="acName" placeholder="نام (اختیاری)" maxlength="80" autocomplete="off">
              <input type="tel" id="acPhone" placeholder="شمارهٔ موبایل، مثلاً ۰۹۱۲۳۴۵۶۷۸۹" dir="ltr" inputmode="tel" autocomplete="off" maxlength="20">
              <div class="ac-err" id="acErr"></div>
              <div class="ac-hint">فقط کسانی که در یونیک چت ثبت‌نام کرده‌اند اضافه می‌شوند.</div>
              <button type="button" class="ac-submit" id="acSubmit">افزودن مخاطب</button>
            </div>
          </div>
        </div>


</div>

<div class="lightbox" id="lightbox">
  <button class="lightbox-close" id="lightboxClose"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
  <img id="lightboxImg" src="" alt="">
  <video id="lightboxVideo" controls playsinline style="display:none;max-width:92vw;max-height:82vh;border-radius:6px;"></video>
</div>

<div class="profile-preview-modal" id="scheduleModal">
  <div class="profile-preview-card" style="max-width:340px;padding:22px 20px;text-align:start">
    <button class="icon-btn profile-preview-close" id="scheduleModalClose"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    <h3 style="font-size:16px;font-weight:800;margin-bottom:14px">پیام زمان‌بندی‌شده</h3>
    <div class="field"><label>متن پیام</label><textarea id="scheduleBodyInput" maxlength="4000" placeholder="پیام خود را بنویسید..."></textarea></div>
    <div class="field"><label>تاریخ و ساعت ارسال</label><input type="datetime-local" id="scheduleAtInput"></div>
    <button class="auth-btn" id="scheduleSubmitBtn" type="button">زمان‌بندی ارسال</button>
    <button class="mini-btn" id="viewScheduledBtn" type="button" style="width:100%;text-align:center;margin-top:10px">مشاهده پیام‌های زمان‌بندی‌شده</button>
  </div>
</div>

<div class="profile-preview-modal" id="selfDestructModal">
  <div class="profile-preview-card" style="max-width:340px;padding:22px 20px;text-align:start">
    <button class="icon-btn profile-preview-close" id="selfDestructModalClose"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    <h3 style="font-size:16px;font-weight:800;margin-bottom:14px">پیام خودتخریب‌شونده</h3>
    <div class="field"><label>متن پیام</label><textarea id="destructBodyInput" maxlength="4000" placeholder="پیام خود را بنویسید..."></textarea></div>
    <div class="field">
      <label>پس از چه مدت پاک شود؟</label>
      <select id="destructSecondsSelect" style="background:var(--input-bg);border-radius:10px;padding:11px 13px;font-size:14px;width:100%">
        <option value="10">۱۰ ثانیه</option>
        <option value="60" selected>۱ دقیقه</option>
        <option value="3600">۱ ساعت</option>
        <option value="86400">۱ روز</option>
        <option value="604800">۱ هفته</option>
      </select>
    </div>
    <button class="auth-btn" id="destructSubmitBtn" type="button">ارسال</button>
  </div>
</div>

<div class="profile-preview-modal" id="threadModal">
  <div class="profile-preview-card" style="max-width:420px;padding:0;text-align:start;max-height:85vh;display:flex;flex-direction:column">
    <div class="panel-header" style="flex-shrink:0">
      <button class="icon-btn" id="threadModalClose"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
      <h3>پاسخ‌ها</h3>
    </div>
    <div id="threadModalBody" style="overflow-y:auto;padding:14px 18px;flex:1"></div>
  </div>
</div>

<div class="profile-preview-modal" id="groupStatsModal">
  <div class="profile-preview-card" style="max-width:400px;padding:20px;text-align:start;max-height:85vh;overflow-y:auto">
    <button class="icon-btn profile-preview-close" id="groupStatsClose"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    <h3 style="font-size:16px;font-weight:800;margin-bottom:14px"><svg viewBox="0 0 24 24" class="kic gi-i" style="width:18px;height:18px;vertical-align:-4px;margin-inline-end:6px" aria-hidden="true"><path class="ks" d="M3.4 20.6h17.2"/><rect class="bar" x="4.8" y="13.6" width="3.6" height="7" rx="1.1" fill="currentColor" fill-opacity=".25" stroke="currentColor"/><rect x="10.2" y="9.6" width="3.6" height="11" rx="1.1" fill="currentColor" fill-opacity=".25" stroke="currentColor"/><rect x="15.6" y="12" width="3.6" height="8.6" rx="1.1" fill="currentColor" fill-opacity=".25" stroke="currentColor"/></svg>آمار گروه/کانال</h3>
    <div id="groupStatsBody"></div>
  </div>
</div>

<div class="profile-preview-modal" id="scheduledListModal">
  <div class="profile-preview-card" style="max-width:380px;padding:20px;text-align:start;max-height:80vh;overflow-y:auto">
    <button class="icon-btn profile-preview-close" id="scheduledListClose"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    <h3 style="font-size:16px;font-weight:800;margin-bottom:12px">پیام‌های زمان‌بندی‌شده</h3>
    <div id="scheduledListBody"></div>
  </div>
</div>

<div class="profile-preview-modal" id="pollCreateModal">
  <div class="profile-preview-card" style="max-width:360px;padding:22px 20px;text-align:start;max-height:85vh;overflow-y:auto">
    <button class="icon-btn profile-preview-close" id="pollCreateClose"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    <h3 style="font-size:16px;font-weight:800;margin-bottom:14px">نظرسنجی جدید</h3>
    <div class="field"><label>سوال</label><input type="text" id="pollQuestionInput" maxlength="300" placeholder="سوال نظرسنجی چیست؟"></div>
    <div id="pollOptionsWrap"></div>
    <button class="mini-btn" id="pollAddOptionBtn" type="button" style="margin:8px 0 16px">+ افزودن گزینه</button>
    <button class="auth-btn" id="pollSubmitBtn" type="button">ارسال نظرسنجی</button>
  </div>
</div>

<div class="profile-preview-modal" id="reportModal">
  <div class="profile-preview-card" style="max-width:340px;padding:22px 20px;text-align:start">
    <button class="icon-btn profile-preview-close" id="reportModalClose"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    <h3 style="font-size:16px;font-weight:800;margin-bottom:14px" id="reportModalTitle">گزارش</h3>
    <div class="field">
      <label>دلیل گزارش</label>
      <select id="reportReasonSelect" style="background:var(--input-bg);border-radius:10px;padding:11px 13px;font-size:14px;width:100%">
        <option value="spam">اسپم یا تبلیغات</option>
        <option value="harassment">آزار یا مزاحمت</option>
        <option value="violence">خشونت یا تهدید</option>
        <option value="inappropriate">محتوای نامناسب</option>
        <option value="fake">حساب جعلی</option>
        <option value="other">سایر موارد</option>
      </select>
    </div>
    <div class="field"><label>توضیحات (اختیاری)</label><textarea id="reportDetailsInput" maxlength="500" placeholder="جزئیات بیشتر..."></textarea></div>
    <button class="auth-btn" id="submitReportBtn" type="button" style="margin-top:6px">ارسال گزارش</button>
  </div>
</div>

<div class="profile-preview-modal" id="profileQrModal">
  <div class="profile-preview-card" style="max-width:300px;text-align:center;padding:26px 20px">
    <button class="icon-btn profile-preview-close" id="profileQrClose" style="position:static;margin-inline-start:auto;margin-bottom:8px"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    <div id="profileQrCanvas" style="display:flex;justify-content:center;margin-bottom:14px"></div>
    <div style="font-size:13px;color:var(--text-2)">اسکن این کد = شروع گفتگوی خصوصی با شما</div>
  </div>
</div>

<div class="profile-preview-modal" id="profilePreviewModal">
  <div class="profile-preview-card" id="profilePreviewCard">
    <button class="icon-btn profile-preview-close" id="profilePreviewClose"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    <div id="profilePreviewBody" class="profile-preview-body">
      <div class="profile-preview-skeleton">
        <div class="sk-avatar" style="width:80px;height:80px;margin:0 auto"></div>
        <div class="sk-line w60" style="height:16px;margin:14px auto 0;width:50%"></div>
        <div class="sk-line w40" style="height:12px;margin:8px auto 0;width:35%"></div>
      </div>
    </div>
  </div>
</div>

<div class="app-lock-screen" id="appLockScreen">
  <div class="app-lock-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg></div>
  <div class="app-lock-title">اپ قفل است</div>
  <input type="password" id="appLockPinInput" class="app-lock-input" name="app_lock_pin" maxlength="4" inputmode="numeric" dir="ltr" placeholder="••••" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true">
  <div class="app-lock-error" id="appLockError" style="display:none">پین اشتباه است</div>
</div>

<div class="call-overlay" id="callOverlay">
  <div class="call-video-wrap" id="callVideoWrap">
    <video id="remoteVideo" autoplay playsinline></video>
    <video id="localVideo" autoplay playsinline muted></video>
  </div>

  <div class="call-top">
    <div class="call-avatar pulse-ring" id="callAvatar"></div>
    <div class="call-name" id="callName"></div>
    <div class="call-status-text" id="callStatusText"></div>
    <div class="call-timer" id="callTimer" style="display:none">۰۰:۰۰</div>
  </div>

  <div class="call-incoming-actions" id="callIncomingActions" style="display:none">
    <div class="col">
      <button class="call-btn decline" id="declineCallBtn"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
      <div class="lbl">رد تماس</div>
    </div>
    <div class="col">
      <button class="call-btn accept" id="acceptCallBtn"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 01-2.2 2 19.8 19.8 0 01-8.6-3.1 19.5 19.5 0 01-6-6 19.8 19.8 0 01-3.1-8.7A2 2 0 014.1 2h3a2 2 0 012 1.7c.1.9.3 1.9.6 2.8a2 2 0 01-.5 2.1L7.9 9.9a16 16 0 006 6l1.3-1.3a2 2 0 012.1-.5c.9.3 1.8.5 2.8.6a2 2 0 011.9 2.2z"/></svg></button>
      <div class="lbl">پاسخ</div>
    </div>
  </div>

  <div class="call-controls" id="callOutgoingActions" style="display:none">
    <button class="call-btn end" id="cancelCallBtn"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
  </div>

  <div class="call-controls" id="callActiveActions" style="display:none">
    <button class="call-btn" id="toggleMicBtn"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10a7 7 0 0014 0"/><line x1="12" y1="19" x2="12" y2="22"/></svg></button>
    <button class="call-btn" id="toggleCamBtn" style="display:none"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2"/></svg></button>
    <button class="call-btn" id="flipCamBtn" style="display:none"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 4v6h-6"/><path d="M1 20v-6h6"/><path d="M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15"/></svg></button>
    <button class="call-btn" id="toggleScreenBtn" style="display:none"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg></button>
    <button class="call-btn" id="toggleRecordBtn"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="8"/></svg></button>
    <button class="call-btn end" id="hangupBtn"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 01-2.2 2 19.8 19.8 0 01-8.6-3.1 19.5 19.5 0 01-6-6 19.8 19.8 0 01-3.1-8.7A2 2 0 014.1 2h3a2 2 0 012 1.7c.1.9.3 1.9.6 2.8a2 2 0 01-.5 2.1L7.9 9.9a16 16 0 006 6l1.3-1.3a2 2 0 012.1-.5c.9.3 1.8.5 2.8.6a2 2 0 011.9 2.2z" transform="rotate(135 12 12)"/></svg></button>
  </div>
</div>

<div class="toast" id="toast" role="status" aria-live="polite"></div>

<script src="assets/e2e.js?v=<?= (int) @filemtime(__DIR__ . '/assets/e2e.js') ?>"></script>
<script>
(function(){
"use strict";

function setAppHeightVar(){
  const h = (window.visualViewport ? window.visualViewport.height : window.innerHeight);
  if(h > window.innerHeight * 0.8) document.documentElement.style.removeProperty('--app-height');
  else document.documentElement.style.setProperty('--app-height', h + 'px');
}
setAppHeightVar();
if(window.visualViewport){
  window.visualViewport.addEventListener('resize', setAppHeightVar);
  window.visualViewport.addEventListener('scroll', setAppHeightVar);
} else {
  window.addEventListener('resize', setAppHeightVar);
}
window.addEventListener('orientationchange', ()=> setTimeout(setAppHeightVar, 120));

let lastTouchEnd = 0;
document.addEventListener('touchend', (e)=>{
  const now = Date.now();
  if(now - lastTouchEnd <= 300 && e.target.closest('button, .icon-btn, .chat-item, .avatar')){
    e.preventDefault();
  }
  lastTouchEnd = now;
}, { passive: false });

const csrf = document.querySelector('meta[name="csrf"]').content;
const ME = {
  id: <?php echo (int) $myId; ?>,
  username: <?php echo json_encode($me['username']); ?>,
  app_lock_enabled: <?php echo !empty($me['app_lock_pin_hash']) ? 'true' : 'false'; ?>,
  two_factor_enabled: <?php echo !empty($me['two_factor_enabled']) ? 'true' : 'false'; ?>,
  full_name: <?php echo json_encode($me['full_name'], JSON_UNESCAPED_UNICODE); ?>,
  bio: <?php echo json_encode($me['bio'], JSON_UNESCAPED_UNICODE); ?>,
  avatar_color: <?php echo json_encode($me['avatar_color']); ?>,
  avatar_photo: <?php echo json_encode($me['avatar_photo']); ?>,
  theme_accent: <?php echo json_encode($me['theme_accent']); ?>,
  theme_mode: <?php echo json_encode($me['theme_mode']); ?>,
  theme_auto: <?php echo ((int) $me['theme_auto'] === 1) ? 'true' : 'false'; ?>,
  last_seen_privacy: <?php echo json_encode($me['last_seen_privacy']); ?>,
  avatar_privacy: <?php echo json_encode($me['avatar_privacy']); ?>,
  notif_sound: <?php echo ((int) $me['notif_sound'] === 1) ? 'true' : 'false'; ?>,
  notif_preview: <?php echo ((int) $me['notif_preview'] === 1) ? 'true' : 'false'; ?>,
  mute_all: <?php echo ((int) $me['mute_all'] === 1) ? 'true' : 'false'; ?>,
  font_size: <?php echo json_encode($me['font_size']); ?>,
  wallpaper: <?php echo json_encode($me['wallpaper']); ?>,
  auto_download_media: <?php echo ((int) $me['auto_download_media'] === 1) ? 'true' : 'false'; ?>
};
const GROUPCALL_ON = <?php echo groupcall_enabled() ? 'true' : 'false'; ?>;
let ICE_SERVERS = <?php echo json_encode($iceServers); ?>;
async function refreshIceServers(){ try{ const r = await (await fetch('index.php?action=get_ice_servers')).json(); if(r && r.ok && Array.isArray(r.ice_servers) && r.ice_servers.length) ICE_SERVERS = r.ice_servers; }catch(_){} }
setInterval(refreshIceServers, 20 * 60 * 1000);
document.addEventListener('visibilitychange', ()=>{ if(!document.hidden) refreshIceServers(); });
const SITE_NAME = <?php echo json_encode(setting('site_name', 'یونیک چت'), JSON_UNESCAPED_UNICODE); ?>;

const $ = (s) => document.querySelector(s);
const appEl = $('#app');
const chatListEl = $('#chatList');
const messagesEl = $('#messagesEl');
const emptyState = $('#emptyState');
const chatWindow = $('#chatWindow');
const overlay = $('#overlay');

let chatsCache = [];
let activeChatId = null;
Object.defineProperty(window,'__activeChatId',{get:()=>activeChatId,configurable:true});
let msgAfterId = 0;
let messagesRendered = [];
let typingRowEl = null;
let groupMode = false;
let pickedMembers = new Map();
let isRecording = false;
let mediaRecorder = null, recordedChunks = [], recordStream = null, recordStartTime = 0, recordTimerInterval = null;
let videoNoteRecorder = null, videoNoteChunks = [], videoNoteStream = null, videoNoteStartTime = 0, videoNoteTimerInterval = null;
const VIDEO_NOTE_MAX_SECONDS = 60;
let videoNoteMime = '';
let lastTypingPing = 0;
let contactSearchTimer = null;
let replyingTo = null;
let editingMessageId = null;
let panelMode = 'newchat';
let forwardMessageId = null;
let forwardMessageIds = null;
let fwdPicked = new Map();
let unreadTotal = 0;
let audioCtx = null;

let pc = null;
let localStream = null;
let screenStream = null;
let camTrackBackup = null;
let activeCallId = null;
let callRole = null;
let callType = 'voice';
let callPartnerConversationId = null;
let callTimerInterval = null;
let callStartTime = 0;
let iceLastId = 0;
let iceSendQueue = [];
let incomingCallPollTimer = null;
let callSignalPollTimer = null;
let callTimeoutTimer = null;
let micOn = true, camOn = true, screenOn = false;
let currentFacingMode = 'user';
let autoAnswerCallId = 0;

const ICONS = {
  bookmark:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 3h12v18l-6-4-6 4V3z"/></svg>',
  users:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="9" r="3"/><circle cx="17" cy="10" r="2.5"/><path d="M2 20c0-3.5 2.7-6 6-6s6 2.5 6 6"/><path d="M14.5 14.2c2.6.4 4.5 2.5 4.5 5.3"/></svg>',
  channel:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"/><path d="M11.6 16.8L13 21l1.8-.5"/></svg>',
  flag:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/></svg>',
  poll:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>',
  shield:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>',
  pin:'<svg class="pin" viewBox="0 0 24 24" fill="currentColor" stroke="none"><path d="M12 2l1.5 5.5L19 9l-4.5 3L16 18l-4-3-4 3 1.5-6L5 9l5.5-1.5z"/></svg>',
  pinMenu:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l1.5 5.5L19 9l-4.5 3L16 18l-4-3-4 3 1.5-6L5 9l5.5-1.5z"/></svg>',
  mute:'<svg class="mute-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 00-9.3-5"/><path d="M4 4l16 16"/><path d="M18 8c0 7 3 9 3 9H8"/><path d="M6.3 10.1C6.1 10.7 6 11.3 6 12c0 5-3 5-3 5h9.5"/><path d="M13.7 21a2 2 0 01-3.4 0"/></svg>',
  bell:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 00-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 01-3.4 0"/></svg>',
  bellOff:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 00-9.3-5"/><path d="M4 4l16 16"/><path d="M18 8c0 7 3 9 3 9H8"/><path d="M6.3 10.1C6.1 10.7 6 11.3 6 12c0 5-3 5-3 5h9.5"/><path d="M13.7 21a2 2 0 01-3.4 0"/></svg>',
  eyeOff:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.9 17.9A9.9 9.9 0 0112 20c-7 0-10-8-10-8a18.4 18.4 0 015.1-5.7M9.9 4.2A9.4 9.4 0 0112 4c7 0 10 8 10 8a18.4 18.4 0 01-2.2 3.3"/><line x1="2" y1="2" x2="22" y2="22"/><path d="M9.5 9.5a3 3 0 004.2 4.2"/></svg>',
  trash:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 01-2 2H8a2 2 0 01-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 011-1h4a1 1 0 011 1v2"/></svg>',
  checkS:'<svg class="tick" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>',
  checkD:'<svg class="tick" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="18 6 7 17 2 12"/><polyline points="23 6 12 17 10.5 15.5"/></svg>',
  file:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>',
  map:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 6-9 12-9 12s-9-6-9-12a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/></svg>',
  send:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 7-7 7 7" /><path d="M12 19V5" /></svg>',
  mic:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z" /><path d="M19 10v2a7 7 0 0 1-14 0v-2" /><line x1="12" x2="12" y1="19" y2="22" /></svg>',
  verified:'<svg viewBox="0 0 22 22" fill="currentColor"><path d="M11 1l2.4 1.3 2.7-.5 1.3 2.4 2.4 1.3-.5 2.7 1.3 2.4-1.3 2.4.5 2.7-2.4 1.3-1.3 2.4-2.7-.5L11 21l-2.4-1.3-2.7.5-1.3-2.4-2.4-1.3.5-2.7L1.4 11l1.3-2.4-.5-2.7 2.4-1.3L5.9.8l2.7.5z"/><path d="M7.5 11.2l2.2 2.2 4.8-4.8" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>',
  reply:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 17 4 12 9 7"/><path d="M20 18v-2a4 4 0 00-4-4H4"/></svg>',
  forward:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 17 20 12 15 7"/><path d="M4 18v-2a4 4 0 014-4h12"/></svg>',
  edit:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.1 2.1 0 013 3L12 15l-4 1 1-4z"/></svg>',
  star:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15 9 22 9.5 17 14.5 18.5 22 12 18 5.5 22 7 14.5 2 9.5 9 9 12 2"/></svg>',
  starFilled:'<svg viewBox="0 0 24 24" fill="currentColor" stroke="none"><polygon points="12 2 15 9 22 9.5 17 14.5 18.5 22 12 18 5.5 22 7 14.5 2 9.5 9 9 12 2"/></svg>',
  block:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="4.9" y1="4.9" x2="19.1" y2="19.1"/></svg>',
  phone:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 01-2.2 2 19.8 19.8 0 01-8.6-3.1 19.5 19.5 0 01-6-6 19.8 19.8 0 01-3.1-8.7A2 2 0 014.1 2h3a2 2 0 012 1.7c.1.9.3 1.9.6 2.8a2 2 0 01-.5 2.1L7.9 9.9a16 16 0 006 6l1.3-1.3a2 2 0 012.1-.5c.9.3 1.8.5 2.8.6a2 2 0 011.9 2.2z"/></svg>',
  phoneMissed:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 1 17 7"/><polyline points="17 1 23 7"/><path d="M22 16.9v3a2 2 0 01-2.2 2 19.8 19.8 0 01-8.6-3.1 19.5 19.5 0 01-6-6 19.8 19.8 0 01-3.1-8.7A2 2 0 014.1 2h3a2 2 0 012 1.7c.1.9.3 1.9.6 2.8a2 2 0 01-.5 2.1L7.9 9.9a16 16 0 006 6l1.3-1.3a2 2 0 012.1-.5c.9.3 1.8.5 2.8.6a2 2 0 011.9 2.2z"/></svg>',
  video:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2"/></svg>',
  close:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>',
  plus:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>',
  play:'<svg viewBox="0 0 24 24" fill="currentColor"><polygon points="6 4 20 12 6 20"/></svg>',
  moreH:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="5" cy="12" r="1.4"/><circle cx="12" cy="12" r="1.4"/><circle cx="19" cy="12" r="1.4"/></svg>',
  crown:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 8l4 3 6-7 6 7 4-3-2 11H4z"/></svg>'
};
window.ICONS = ICONS;

function verifiedBadgeHtml(isVerified){
  return isVerified ? `<span class="v-badge">${ICONS.verified}</span>` : '';
}

function toast(msg){
  const el = $('#toast');
  el.textContent = msg;
  el.classList.add('show');
  clearTimeout(toast._t);
  toast._t = setTimeout(()=> el.classList.remove('show'), 2400);
}
function twemojify(el){
  if(typeof twemoji === 'undefined' || !el) return;
  try{ twemoji.parse(el, { folder:'svg', ext:'.svg', base:'https://cdnjs.cloudflare.com/ajax/libs/twemoji/14.0.2/' }); el.querySelectorAll('img.emoji').forEach(function(im){ if(im.dataset.fb) return; im.dataset.fb='1'; im.addEventListener('error', function(){ im.replaceWith(document.createTextNode(im.alt||'')); }); }); } catch(e){}
}

function escapeHtml(s){
  return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
const escapeAttr = escapeHtml;
function stripRichMarks(t){
  return String(t||'').replace(/^> ?/gm,'').replace(/```([\s\S]+?)```/g,'$1').replace(/`([^`\n]+)`/g,'$1')
    .replace(/\*\*(?=\S)([^\n]+?)(?<=\S)\*\*/g,'$1').replace(/__(?=\S)([^\n]+?)(?<=\S)__/g,'$1')
    .replace(/~~(?=\S)([^\n]+?)(?<=\S)~~/g,'$1').replace(/\|\|(?=\S)([^\n]+?)(?<=\S)\|\|/g,'•••');
}
function richFormat(t){
  const store = [];
  const keep = (html)=>{ store.push(html); return '\u0000' + (store.length-1) + '\u0000'; };
  t = t.replace(/```([\s\S]+?)```/g, (m, c)=> keep('<pre class="msg-code">' + c.replace(/^\n/, '') + '</pre>'));
  t = t.replace(/`([^`\n]+)`/g, (m, c)=> keep('<code class="msg-code-inline">' + c + '</code>'));
  t = t.replace(/\*\*(?=\S)([^\n]+?)(?<=\S)\*\*/g, '<b>$1</b>')
       .replace(/__(?=\S)([^\n]+?)(?<=\S)__/g, '<i>$1</i>')
       .replace(/~~(?=\S)([^\n]+?)(?<=\S)~~/g, '<s>$1</s>')
       .replace(/\|\|(?=\S)([^\n]+?)(?<=\S)\|\|/g, '<span class="spoiler">$1</span>');
  const trimTail = (u)=>{ const m = u.match(/[.,;:!?)\]،؛؟]+$/); return m ? [u.slice(0, -m[0].length), m[0]] : [u, '']; };
  t = t.replace(/(^|[\s(>])([A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+)(?![\w@-])/g, (m, pre, mail)=> { const [u, tail] = trimTail(mail); return `${pre}<a class="msg-link" href="mailto:${u}">${u}</a>${tail}`; });
  t = t.replace(/(^|[\s(>])((?:www\.[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+|[A-Za-z0-9-]+\.(?:com|net|org|ir|io|me|app|dev|co|info|ai|tv|xyz))(?:\/[^\s<]*)?)(?![\w@-])/g, (m, pre, dom)=> { const [u, tail] = trimTail(dom); return `${pre}<a class="msg-link" href="https://${u}" target="_blank" rel="noopener noreferrer nofollow">${u}</a>${tail}`; });
  t = t.replace(/(^|[^\d\w+۰-۹])((?:\+98|0098|0|\+۹۸|۰۰۹۸|۰)[9۹][\d۰-۹]{9})(?![\d۰-۹])/g, (m, pre, num)=> { const d = num.replace(/[۰-۹]/g, c=> String.fromCharCode(c.charCodeAt(0) - 1776 + 48)).replace(/^(\+98|0098|0)/, ''); return `${pre}<a class="msg-link" href="tel:+98${d}">${num}</a>`; });
  t = t.replace(/(^|[\s(>،؛:.!؟])#((?=[\p{N}_\u200c]*\p{L})[\p{L}\p{N}_\u200c]{2,50})(?![\p{L}\p{N}_\u200c])/gu, (m, pre, tag)=> `${pre}<span class="hashtag" data-tag="#${tag}">#${tag}</span>`);
  return t.replace(/\u0000(\d+)\u0000/g, (m, i)=> store[+i]);
}
document.addEventListener('click', (e)=>{ const sp = e.target.closest && e.target.closest('.spoiler'); if(sp) sp.classList.toggle('revealed'); });

function quoteBlocks(t){
  return t.replace(/(^|\n)((?:&gt; ?[^\n]*(?:\n|$))+)/g, (m, pre, block)=>
    pre + '<blockquote class="msg-quote">' + block.replace(/\n$/, '').split('\n').map(l=> l.replace(/^&gt; ?/, '')).join('\n') + '</blockquote>');
}
function linkifyMentions(escapedText){
  const withLinks = escapedText.replace(/(https?:\/\/[^\s<]+)/g, (m)=>{
    let url = m, tail = '';
    const t = url.match(/[.,;:!?)\]،؛؟]+$/);
    if(t){ tail = t[0]; url = url.slice(0, -tail.length); }
    if(url.length < 10) return m;
    return `<a class="msg-link" href="${url}" target="_blank" rel="noopener noreferrer nofollow">${url}</a>${tail}`;
  });
  return quoteBlocks(withLinks).split(/(<a [^>]*>.*?<\/a>)/).map((part, i)=> i % 2 === 1 ? part : richFormat(part).replace(/(^|[^\wآ-ی@])@([a-zA-Z0-9_]{3,32})/g, (match, pre, uname) => `${pre}<span class="mention-link" data-username="${uname}">@${uname}</span>`)
  ).join('');
}
const _lpCache = {};
function firstUrlOf(text){
  const m = (text||'').match(/https?:\/\/[^\s<]+/);
  if(!m) return '';
  return m[0].replace(/[.,;:!?)\]،؛؟]+$/, '');
}
async function attachLinkPreview(row, text){
  const url = firstUrlOf(text);
  if(!url || url.length > 500) return;
  try{
    if(!(url in _lpCache)){
      _lpCache[url] = fetch('index.php?action=link_preview&url=' + encodeURIComponent(url)).then(r=>r.json()).then(r=> r.preview || null).catch(()=>null);
    }
    const pv = await _lpCache[url];
    if(!pv) return;
    const bubble = row.querySelector('.bubble .b-text');
    if(!bubble || row.querySelector('.link-card')) return;
    const a = document.createElement('a');
    a.className = 'link-card';
    a.href = url; a.target = '_blank'; a.rel = 'noopener noreferrer nofollow';
    a.innerHTML = `<div class="lc-site">${escapeHtml(pv.site||'')}</div>${pv.title?`<div class="lc-title">${escapeHtml(pv.title)}</div>`:''}${pv.description?`<div class="lc-desc">${escapeHtml(pv.description)}</div>`:''}`;
    bubble.insertAdjacentElement('afterend', a);
  } catch(e){}
}
function toFa(s){
  const en=['0','1','2','3','4','5','6','7','8','9'], fa=['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
  let out = String(s);
  for(let i=0;i<10;i++) out = out.split(en[i]).join(fa[i]);
  return out;
}
function formatDuration(totalSeconds){
  totalSeconds = Math.max(0, Math.round(totalSeconds));
  const m = Math.floor(totalSeconds/60), s = totalSeconds%60;
  return toFa(String(m) + ':' + String(s).padStart(2,'0'));
}
function initialsOf(name){
  name = (name||'').trim();
  if(!name) return '؟';
  const parts = name.split(/\s+/);
  return parts.length>1 ? (parts[0][0]+parts[1][0]) : name.slice(0,2);
}
function autoGrow(el){ el.style.height='auto'; el.style.height = Math.min(el.scrollHeight,120)+'px'; }
function dateKey(dt){ return String(dt).slice(0,10); }

function openPanel(sel){ $(sel).classList.add('open'); overlay.classList.add('show'); }
function closeAllFloating(){
  document.querySelectorAll('.panel').forEach(p=>p.classList.remove('open'));
  overlay.classList.remove('show');
  $('#hamburgerMenu').classList.remove('open');
  $('#notifDropdown').classList.remove('open');
  $('#attachMenu').classList.remove('open');
  $('#emojiPicker').classList.remove('open');
  $('#emojiSheetBackdrop').classList.remove('open');
  $('#contextMenu').classList.remove('open');
}
overlay.addEventListener('click', closeAllFloating);

let currentMainTab = 'chat';

function setBottomNavActive(tab){
  document.querySelectorAll('.bn-item').forEach(b=> b.classList.toggle('active', b.dataset.tab===tab));
}

function switchMainTab(tab){
  try{
    currentMainTab = tab;
    setBottomNavActive(tab);
    appEl.classList.remove('chat-open');
    const tc = $('#tabContacts'), tk = $('#tabCalls');
    if(tc) tc.hidden = tab !== 'contacts';
    if(tk) tk.hidden = tab !== 'calls';
    appEl.classList.toggle('tab-overlay', tab === 'contacts' || tab === 'calls');
    if(tab === 'profile'){
      appEl.classList.remove('tab-overlay');
      openSettingsPanel();
    } else {
      closeAllFloating();
      if(tab === 'chat'){ chatListFilter = 'all'; renderChatList(); }
      else if(tab === 'contacts') loadContactsTab();
      else if(tab === 'calls') loadCallsTab();
    }
  } catch(err){
    console.error('switchMainTab failed:', err);
  }
}
$('#bnChat').addEventListener('click', ()=> switchMainTab('chat'));
$('#bnContacts').addEventListener('click', ()=> switchMainTab('contacts'));
$('#bnCalls').addEventListener('click', ()=> switchMainTab('calls'));
$('#bnProfile').addEventListener('click', ()=> switchMainTab('profile'));

let tvContacts = [];
async function loadContactsTab(){
  const list = $('#tvContactsList');
  if(!tvContacts.length) list.innerHTML = '<div class="tv-empty">در حال بارگذاری…</div>';
  try{
    const r = await (await fetch('index.php?action=get_my_contacts')).json();
    if(!r.ok) throw 0;
    tvContacts = r.users || [];
    renderContactsTab();
  } catch(e){ list.innerHTML = '<div class="tv-empty">خطا در ارتباط با سرور</div>'; }
}
function renderContactsTab(){
  const list = $('#tvContactsList'), q = ($('#tvContactsSearch').value || '').trim().toLowerCase();
  let users = tvContacts.filter(u => !q || (u.full_name||'').toLowerCase().includes(q) || (u.username||'').toLowerCase().includes(q));
  list.innerHTML = '';
  list.insertAdjacentHTML('beforeend', '<button type="button" class="tv-action" data-act="newgroup"><span class="tv-aico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20v-1a5.5 5.5 0 0 1 5.5-5.5h2a5.5 5.5 0 0 1 5.5 5.5v1"/><path d="M17 4.5a3.5 3.5 0 0 1 0 7M21.5 20v-1a5.5 5.5 0 0 0-3.5-5.1"/></svg></span>گروه جدید</button><button type="button" class="tv-action" data-act="newchannel"><span class="tv-aico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14z"/><path d="M11.6 16.8 13 21l1.8-.5"/></svg></span>کانال جدید</button>');
  list.insertAdjacentHTML('afterbegin', '<button type="button" class="tv-action" data-act="addcontact"><span class="tv-aico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="8" r="4"/><path d="M3 21v-1a6 6 0 0 1 6-6h2"/><path d="M19 14v6M16 17h6"/></svg></span>افزودن مخاطب با شماره</button>');
  list.querySelector('[data-act=addcontact]').onclick = acOpen;
  list.querySelector('[data-act=newgroup]').onclick = ()=> openContactsPanel('newgroup');
  list.querySelector('[data-act=newchannel]').onclick = ()=> openContactsPanel('newchannel');
  if(!users.length){ list.insertAdjacentHTML('beforeend', `<div class="tv-empty">${q ? 'مخاطبی یافت نشد' : 'هنوز با کسی گفتگو نکرده‌اید'}</div>`); return; }
  let lastLetter = '';
  users.forEach(u=>{
    const letter = ((u.full_name||'#').trim()[0] || '#').toUpperCase();
    if(letter !== lastLetter){ lastLetter = letter; list.insertAdjacentHTML('beforeend', `<div class="tv-letter">${escapeHtml(letter)}</div>`); }
    const row = document.createElement('div'); row.className = 'tv-row';
    row.innerHTML = `${avatarHTML(u,'sm')}<div class="tv-txt"><div class="tv-name">${escapeHtml(u.full_name)}${verifiedBadgeHtml(u.is_verified)}</div><div class="tv-sub${u.online?' on':''}">${escapeHtml(u.status_text||'')}</div></div>`;
    row.onclick = ()=>{ if(row._lp){ row._lp = false; return; } switchMainTab('chat'); startPrivateChat(u.id); };
    if(u.saved){
      const askRemove = async ()=>{
        if(await uiConfirm('«' + u.full_name + '» از مخاطبین حذف شود؟ (گفتگوها حذف نمی‌شوند)', {title:'حذف مخاطب', okText:'حذف', danger:true})){
          const fd = new FormData(); fd.append('csrf', csrf); fd.append('user_id', u.id);
          try{ await fetch('index.php?action=remove_contact', {method:'POST', body:fd}); loadContactsTab(); }catch(e){ toast('خطا در ارتباط با سرور'); }
        }
      };
      row.addEventListener('contextmenu', (e)=>{ e.preventDefault(); askRemove(); });
      let lpT = null;
      row.addEventListener('touchstart', ()=>{ lpT = setTimeout(()=>{ row._lp = true; askRemove(); }, 600); }, {passive:true});
      ['touchend','touchmove','touchcancel'].forEach(ev => row.addEventListener(ev, ()=> clearTimeout(lpT), {passive:true}));
    }
    list.appendChild(row);
  });
}
$('#tvContactsSearch').addEventListener('input', renderContactsTab);
function acOpen(){
  $('#acName').value = ''; $('#acPhone').value = ''; $('#acErr').textContent = '';
  $('#addContactSheet').hidden = false;
  setTimeout(()=>{ try{ $('#acPhone').focus({preventScroll:true}); }catch(_){} }, 80);
}
function acClose(){ $('#addContactSheet').hidden = true; }
async function acSubmit(){
  const err = $('#acErr'), btn = $('#acSubmit');
  const phone = ($('#acPhone').value || '').trim();
  if(!phone){ err.textContent = 'شمارهٔ موبایل را وارد کنید'; return; }
  btn.disabled = true; err.textContent = '';
  try{
    const fd = new FormData(); fd.append('csrf', csrf); fd.append('phone', phone); fd.append('name', ($('#acName').value || '').trim());
    const r = await (await fetch('index.php?action=add_contact', {method:'POST', body:fd})).json();
    if(!r.ok){ err.textContent = r.message || 'افزودن مخاطب ناموفق بود'; return; }
    acClose(); toast('«' + r.name + '» به مخاطبین اضافه شد');
    loadContactsTab();
  } catch(e){ err.textContent = 'خطا در ارتباط با سرور'; }
  finally{ btn.disabled = false; }
}
$('#tvAddContact').addEventListener('click', acOpen);
$('#acClose').addEventListener('click', acClose);
$('#acSubmit').addEventListener('click', acSubmit);
$('#acPhone').addEventListener('keydown', (e)=>{ if(e.key === 'Enter'){ e.preventDefault(); acSubmit(); } });
$('#addContactSheet').addEventListener('click', (e)=>{ if(e.target === $('#addContactSheet')) acClose(); });


async function loadCallsTab(){
  const list = $('#tvCallsList');
  if(!list.children.length) list.innerHTML = '<div class="tv-empty">در حال بارگذاری…</div>';
  try{
    const r = await (await fetch('index.php?action=get_call_history')).json();
    if(!r.ok) throw 0;
    list.innerHTML = '';
    if(!r.calls.length){ list.innerHTML = '<div class="tv-empty">هنوز تماسی نداشته‌اید</div>'; return; }
    r.calls.forEach(c=>{
      const row = document.createElement('div'); row.className = 'tv-row' + (c.missed ? ' missed' : '');
      const arrow = c.direction === 'out' ? '↗' : '↙';
      let sub = c.direction === 'out' ? 'خروجی' : (c.missed ? 'بی‌پاسخ' : 'ورودی');
      if(c.status === 'declined') sub = c.direction === 'out' ? 'رد شده' : 'رد کردید';
      if(c.duration > 0) sub += ' · ' + formatDuration(c.duration);
      const ico = c.type === 'video' ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="6" width="14" height="12" rx="2"/><path d="m22 8-6 4 6 4z"/></svg>' : '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.2a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg>';
      row.innerHTML = `${avatarHTML(c,'sm')}<div class="tv-txt"><div class="tv-name">${escapeHtml(c.full_name)}${verifiedBadgeHtml(c.is_verified)}</div><div class="tv-sub"><span class="tv-arrow">${arrow}</span> ${escapeHtml(sub)}</div></div><div class="tv-time">${escapeHtml(c.time)}</div><button type="button" class="tv-call" aria-label="تماس">${ico}</button>`;
      row.querySelector('.tv-call').onclick = async (e)=>{ e.stopPropagation(); switchMainTab('chat'); await startPrivateChat(c.user_id); startCall(c.type === 'video' ? 'video' : 'voice'); };
      row.onclick = ()=>{ switchMainTab('chat'); startPrivateChat(c.user_id); };
      list.appendChild(row);
    });
  } catch(e){ list.innerHTML = '<div class="tv-empty">خطا در ارتباط با سرور</div>'; }
}

function updateBottomNavAvatar(){
  const av = $('#bnAvatar');
  if(!av) return;
  if(ME.avatar_photo){ av.style.backgroundImage = `url('${ME.avatar_photo}')`; av.style.backgroundColor = ''; av.textContent = ''; }
  else { av.style.backgroundImage = ''; av.style.backgroundColor = ME.avatar_color || 'var(--accent)'; av.textContent = (String(ME.full_name || ME.username || '').trim()[0] || '').toUpperCase(); }
}

const ACCENT_COLOR_MAP = { sky:'#2AABEE', leaf:'#25D366', rose:'#e0578a', violet:'#8b5cf6', amber:'#e8912b', slate:'#5b7285', gold:'#F2BD3A' };
function applyTheme(){
  document.body.setAttribute('data-accent', ME.theme_accent);
  document.body.setAttribute('data-mode', ME.theme_mode);
  document.body.setAttribute('data-fontsize', ME.font_size);
  document.body.setAttribute('data-wallpaper', ME.wallpaper);
  const meta = document.getElementById('themeColorMeta');
  if(meta) meta.setAttribute('content', ACCENT_COLOR_MAP[ME.theme_accent] || '#F2BD3A');
  updateBottomNavAvatar();
}

function avatarHTML(chat, size){
  const cls = 'avatar' + (size?' '+size:'');
  if(chat.is_saved) return `<div class="${cls} saved-icon">${ICONS.bookmark}</div>`;
  if(chat.is_group) return `<div class="${cls}" style="background:${chat.avatar_color}">${ICONS.users}</div>`;
  const dot = chat.online ? '<div class="online-dot"></div>' : '';
  if(chat.avatar_photo){
    return `<div class="${cls}" style="background:${chat.avatar_color}"><img src="${escapeAttr(chat.avatar_photo)}" alt="" loading="lazy"> ${dot}</div>`;
  }
  return `<div class="${cls}" style="background:${chat.avatar_color}">${escapeHtml(chat.avatar_initials||'')}${dot}</div>`;
}

const PV_I = {
  image:'<rect class="kf ks" x="3.5" y="5" width="17" height="14" rx="3"/><circle class="kaf" cx="9" cy="10" r="1.6"/><path class="ka" d="M4.5 17l4.5-4.5 3 3 3-3 4.5 4.5"/>',
  video:'<rect class="kf ks" x="2.5" y="6" width="12" height="12" rx="3"/><path class="kf ks" d="M14.5 10.5 21 7v10l-6.5-3.5Z"/>',
  voice:'<rect class="kf ks" x="9" y="3" width="6" height="11" rx="3"/><path class="ka" d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21"/>',
  document:'<path class="kf ks" d="M7 3.5h7l4.5 4.5V19a1.5 1.5 0 0 1-1.5 1.5H7A1.5 1.5 0 0 1 5.5 19V5A1.5 1.5 0 0 1 7 3.5Z"/><path class="ka" d="M14 3.5V8h4.5M8.5 13h7M8.5 16.5h5"/>',
  location:'<path class="kf ks" d="M12 21s6.5-5.6 6.5-11A6.5 6.5 0 0 0 5.5 10c0 5.4 6.5 11 6.5 11Z"/><circle class="ka" cx="12" cy="10" r="2.3"/>',
  call:'<path class="kf ks" d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.1 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.5c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2Z"/>',
  poll:'<path class="ks" d="M3.5 20.5h17"/><rect class="kf ks" x="5" y="11" width="3.6" height="9" rx="1.1"/><rect class="kf ks" x="10.2" y="5" width="3.6" height="15" rx="1.1"/><rect class="kf ks" x="15.4" y="8.5" width="3.6" height="11.5" rx="1.1"/>',
  gif:'<rect class="kf ks" x="3" y="6" width="18" height="12" rx="3"/><path class="ka" d="M9.6 10.4a2 2 0 1 0 0 3.2V12.2H8.6M12.6 10v4M15.2 14v-4h2.2M15.2 12h1.6"/>',
  draft:'<path class="kf ks" d="M4 20l1-4L16.4 4.6a1.6 1.6 0 0 1 2.2 0l.8.8a1.6 1.6 0 0 1 0 2.2L8 19Z"/><path class="ka" d="M14.4 6.6l3 3"/>'
};
const pvIcon = n => PV_I[n] ? `<svg viewBox="0 0 24 24" class="kic pv-i" aria-hidden="true">${PV_I[n]}</svg>` : '';
function lastMsgPreview(chat){
  if(messageDrafts && messageDrafts[chat.id]){
    return {prefix: 'پیش‌نویس: ', icon: pvIcon('draft'), text: messageDrafts[chat.id], tick: '', isDraft: true};
  }
  const lm = chat.last_message;
  if(!lm) return {text:'گفتگو را شروع کنید', tick:'', icon:'', prefix:''};
  if(!ME.notif_preview && chat.unread > 0 && !lm.is_own){
    return {text:'پیام جدید', tick:'', icon:'', prefix:''};
  }
  let text = '', icon = '';
  if(lm.is_deleted) text = 'این پیام حذف شد';
  else if(lm.type==='text') text = (window.E2E && E2E.isEncryptedAny(lm.body)) ? '🔒 پیام رمزنگاری‌شده' : (lm.body || '');
  else if(lm.type==='image'){ icon = pvIcon('image'); text = 'عکس' + (lm.body ? ' · '+lm.body : ''); }
  else if(lm.type==='video'){ icon = pvIcon('video'); text = 'ویدیو' + (lm.body ? ' · '+lm.body : ''); }
  else if(lm.type==='voice'){ icon = pvIcon('voice'); text = 'پیام صوتی'; }
  else if(lm.type==='document'){ icon = pvIcon('document'); text = 'سند'; }
  else if(lm.type==='location'){ icon = pvIcon('location'); text = 'لوکیشن'; }
  else if(lm.type==='call'){ icon = pvIcon('call'); text = 'تماس'; }
  else if(lm.type==='poll'){ icon = pvIcon('poll'); text = lm.poll_question || 'نظرسنجی'; }
  else if(lm.type==='sticker') text = (lm.body || '🙂') + ' استیکر';
  else if(lm.type==='card') text = '💳 کارت بانکی';
  else if(lm.type==='gif'){ icon = pvIcon('gif'); text = 'GIF'; }
  let prefix = '';
  if(chat.is_group && !lm.is_own && lm.sender_name) prefix = lm.sender_name + ': ';
  let tick = '';
  if(lm.is_own && lm.status){
    tick = `<span class="tick ${lm.status==='read'?'read':''}">${lm.status==='read'?ICONS.checkD:ICONS.checkS}</span>`;
  }
  return {text, tick, icon, prefix};
}

let chatListFilter = 'all';
let showArchive = false;
let foldersCache = [];
let activeFolderId = 0;
async function loadFolders(){
  try{
    const r = await (await fetch('index.php?action=get_folders')).json();
    if(r.ok){ foldersCache = r.folders || []; if(activeFolderId && !foldersCache.some(f=>f.id===activeFolderId)) activeFolderId = 0; renderFolderBar(); renderChatList(); }
  }catch(e){}
}
function renderFolderBar(){
  const bar = $('#folderBar');
  if(!bar) return;
  bar.style.display = '';
  bar.innerHTML = '';
  const live = chatsCache.filter(c => !c.archived);
  const sumUnread = (arr)=> arr.reduce((a,c)=> a + (c.unread||0), 0);
  const hasGroups = live.some(c => c.is_group && !c.is_channel), hasChannels = live.some(c => c.is_group && c.is_channel);
  const mk = (key, label, count, onClick, active)=>{
    const b = document.createElement('button');
    b.type = 'button'; b.className = 'folder-chip' + (active ? ' active' : ''); b.dataset.folder = key;
    b.innerHTML = '<span class="fc-l"></span>' + (count > 0 ? '<span class="fc-n">' + (count > 99 ? '۹۹+' : String(count).replace(/\d/g, d=>'۰۱۲۳۴۵۶۷۸۹'[d])) + '</span>' : '');
    b.querySelector('.fc-l').textContent = label;
    b.addEventListener('click', onClick);
    return b;
  };
  const setBuiltin = (f)=>{ chatListFilter = f; activeFolderId = 0; showArchive = false; renderChatList(); };
  const isAll = !activeFolderId && chatListFilter === 'all';
  bar.appendChild(mk('all', 'همه', sumUnread(live), ()=> setBuiltin('all'), isAll));
  bar.appendChild(mk('private', 'شخصی', sumUnread(live.filter(c => !c.is_group)), ()=> setBuiltin('private'), !activeFolderId && chatListFilter === 'private'));
  if(hasGroups) bar.appendChild(mk('groups', 'گروه‌ها', sumUnread(live.filter(c => c.is_group && !c.is_channel)), ()=> setBuiltin('groups'), !activeFolderId && chatListFilter === 'groups'));
  if(hasChannels) bar.appendChild(mk('channels', 'کانال‌ها', sumUnread(live.filter(c => c.is_group && c.is_channel)), ()=> setBuiltin('channels'), !activeFolderId && chatListFilter === 'channels'));
  foldersCache.forEach(f=>{
    const inF = live.filter(c => f.chat_ids.includes(c.id));
    bar.appendChild(mk('f' + f.id, f.name, sumUnread(inF), ()=>{
      if(activeFolderId === f.id){ folderMenu(f.id); return; }
      activeFolderId = f.id; chatListFilter = 'all'; showArchive = false; renderChatList();
    }, activeFolderId === f.id));
  });
  const add = document.createElement('button');
  add.type = 'button'; add.className = 'folder-chip add'; add.textContent = '＋'; add.title = 'پوشه جدید'; add.setAttribute('aria-label', 'پوشه جدید');
  add.addEventListener('click', ()=> createFolder());
  bar.appendChild(add);
}
async function postForm(action, fields){
  const fd = new FormData(); fd.append('csrf', csrf);
  Object.keys(fields).forEach(k=> fd.append(k, fields[k]));
  try{ return await (await fetch('index.php?action='+action, {method:'POST', body:fd})).json(); }
  catch(e){ toast('خطا در ارتباط با سرور'); return {ok:false}; }
}
function uiSheet(opts){
  return new Promise((resolve)=>{
    const ov = document.createElement('div'); ov.className = 'ui-sheet-ov'; ov.setAttribute('role','dialog'); ov.setAttribute('aria-modal','true');
    const box = document.createElement('div'); box.className = 'ui-sheet';
    if(opts.title){ const h = document.createElement('div'); h.className = 'ui-sheet-title'; h.textContent = opts.title; box.appendChild(h); }
    if(opts.message){ const p = document.createElement('div'); p.className = 'ui-sheet-msg'; p.textContent = opts.message; box.appendChild(p); }
    let inp = null;
    if(opts.input){
      inp = document.createElement('input'); inp.type = 'text'; inp.className = 'ui-sheet-input';
      inp.value = opts.input.value || ''; inp.placeholder = opts.input.placeholder || ''; inp.maxLength = opts.input.maxLength || 100;
      inp.setAttribute('enterkeyhint','done'); inp.setAttribute('autocomplete','off'); box.appendChild(inp);
    }
    const row = document.createElement('div'); row.className = 'ui-sheet-actions';
    let done = false;
    const onKey = (e)=>{
      if(e.key === 'Escape'){ e.stopPropagation(); finish(opts.cancelValue); }
      else if(e.key === 'Enter' && inp && document.activeElement === inp){ e.preventDefault(); finish(opts.enterValue); }
    };
    const finish = (action)=>{
      if(done) return; done = true;
      document.removeEventListener('keydown', onKey, true);
      ov.classList.remove('show'); setTimeout(()=> ov.remove(), 200);
      resolve({action: action, input: inp ? inp.value : null});
    };
    (opts.actions || []).forEach(a=>{
      const b = document.createElement('button'); b.type = 'button'; b.className = 'ui-btn ' + (a.style || '');
      b.textContent = a.label; b.onclick = ()=> finish(a.value); row.appendChild(b);
    });
    box.appendChild(row); ov.appendChild(box);
    document.addEventListener('keydown', onKey, true);
    ov.addEventListener('mousedown', (e)=>{ if(e.target === ov) finish(opts.cancelValue); });
    document.body.appendChild(ov);
    requestAnimationFrame(()=>{ ov.classList.add('show'); if(inp){ inp.focus(); inp.select(); } });
  });
}
async function uiConfirm(message, o){
  o = o || {};
  const r = await uiSheet({title:o.title, message, cancelValue:false, actions:[
    {label:o.okText || 'تأیید', value:true, style:o.danger ? 'danger' : 'primary'},
    {label:o.cancelText || 'انصراف', value:false, style:'cancel'}]});
  return r.action === true;
}
async function uiPrompt(message, o){
  o = o || {};
  const r = await uiSheet({title:o.title, message, input:{value:o.value || '', placeholder:o.placeholder || '', maxLength:o.maxLength || 100}, cancelValue:null, enterValue:'ok', actions:[
    {label:o.okText || 'تأیید', value:'ok', style:'primary'},
    {label:o.cancelText || 'انصراف', value:null, style:'cancel'}]});
  return r.action === 'ok' ? r.input : null;
}

async function createFolder(chatToAdd){
  const name = ((await uiPrompt('برای دسته‌بندی گفتگوها یک نام بنویسید (مثلاً کار، خانواده، دوستان)', {title:'پوشهٔ جدید', placeholder:'نام پوشه', okText:'ساخت', maxLength:40})) || '').trim();
  if(!name) return null;
  const r = await postForm('folder_save', {name});
  if(!r.ok){ toast(r.message || 'ساخت پوشه ناموفق بود'); return null; }
  if(chatToAdd) await postForm('folder_toggle_chat', {folder_id: r.folder_id, conversation_id: chatToAdd});
  await loadFolders();
  return r.folder_id;
}
async function folderMenu(id){
  const f = foldersCache.find(x=>x.id===id); if(!f) return;
  const r = await uiSheet({title:'ویرایش پوشه', input:{value:f.name, placeholder:'نام پوشه', maxLength:40}, cancelValue:'cancel', enterValue:'save', actions:[
    {label:'ذخیره', value:'save', style:'primary'},
    {label:'حذف پوشه', value:'delete', style:'danger'},
    {label:'انصراف', value:'cancel', style:'cancel'}]});
  if(r.action === 'delete'){
    if(await uiConfirm('«' + f.name + '» حذف شود؟ (گفتگوها حذف نمی‌شوند)', {title:'حذف پوشه', okText:'حذف', danger:true})){
      await postForm('folder_delete', {folder_id:id}); activeFolderId = 0; await loadFolders();
    }
    return;
  }
  if(r.action !== 'save') return;
  const t = (r.input || '').trim();
  if(t && t !== f.name){ await postForm('folder_save', {folder_id:id, name:t}); await loadFolders(); }
}
function folderPicker(chat){
  const menu = $('#contextMenu');
  const rect = {top: 120, right: window.innerWidth - 20};
  menu.innerHTML = foldersCache.map(f=>{
    const inF = f.chat_ids.includes(chat.id);
    return `<button data-f="${f.id}">${inF?'✓ ':'　'}${escapeHtml(f.name)}</button>`;
  }).join('') + `<button data-f="new">＋ پوشه جدید…</button>`;
  positionContextMenu(menu, rect.top, 40);
  menu.classList.add('open');
  menu.querySelectorAll('button').forEach(btn=>{
    btn.onclick = async (e)=>{
      e.stopPropagation(); menu.classList.remove('open');
      if(btn.dataset.f === 'new'){ await createFolder(chat.id); return; }
      await postForm('folder_toggle_chat', {folder_id: btn.dataset.f, conversation_id: chat.id});
      await loadFolders();
    };
  });
}
function archiveRowHtml(inArchive, count, unread){
  return `<div class="chat-item archive-row" id="archiveRow" style="cursor:pointer">
    <div class="avatar" style="background:var(--text-2);display:flex;align-items:center;justify-content:center;color:#fff">
      <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/></svg>
    </div>
    <div class="chat-item-body"><div class="chat-item-top"><div class="chat-item-name"><span>${inArchive ? '→ بازگشت به گفتگوها' : 'آرشیو'}</span></div></div>
    <div class="chat-item-bottom"><div class="chat-item-msg">${inArchive ? 'گفتگوهای آرشیوشده' : toFa(String(count)) + ' گفتگو'}</div>${(!inArchive && unread>0) ? `<div class="chat-item-badges"><span class="unread-badge muted">${toFa(String(unread))}</span></div>` : ''}</div></div>
  </div>`;
}
function renderChatList(){
  renderFolderBar();
  _renderChatListCore();
  const qq = $('#searchInput').value.trim();
  if(qq) appendMsgSearchResults(qq); else if(msgSearchState.q) msgSearchState = {q:'', results:[]};
}
function _renderChatListCore(){
  const q = $('#searchInput').value.trim();
  let list = chatsCache.slice();
  const archivedAll = list.filter(c => c.archived);
  if(!q) list = list.filter(c => showArchive ? c.archived : !c.archived);
  const activeFolder = activeFolderId ? foldersCache.find(f=>f.id===activeFolderId) : null;
  list = list.filter(c => {
    if(activeFolder) return activeFolder.chat_ids.includes(c.id);
    if(showArchive && !q) return true;
    if(chatListFilter === 'groups') return c.is_group && !c.is_channel;
    if(chatListFilter === 'channels') return c.is_group && c.is_channel;
    if(chatListFilter === 'private') return !c.is_group;
    return true;
  });
  if(q) list = list.filter(c => c.name.toLowerCase().includes(q.toLowerCase()));
  chatListEl.innerHTML = '';
  const addArchiveRow = ()=>{
    if(q || activeFolderId) return;
    if(!showArchive && !archivedAll.length) return;
    const wrap = document.createElement('div');
    wrap.innerHTML = archiveRowHtml(showArchive, archivedAll.length, archivedAll.reduce((a,c)=> a + (c.unread||0), 0));
    const row = wrap.firstElementChild;
    row.addEventListener('click', ()=>{ showArchive = !showArchive; renderChatList(); });
    chatListEl.appendChild(row);
  };
  addArchiveRow();
  if(list.length === 0){
    let emptyMsg = showArchive ? 'آرشیو خالی است' : 'هنوز گفتگویی ندارید';
    if(chatListFilter === 'groups') emptyMsg = 'هنوز عضو هیچ گروهی نیستید';
    else if(chatListFilter === 'channels') emptyMsg = 'هنوز عضو هیچ کانالی نیستید';
    if(q) emptyMsg = 'نتیجه‌ای یافت نشد';
    chatListEl.insertAdjacentHTML('beforeend', `<div class="chat-empty-state" style="padding:40px 20px;text-align:center;color:var(--text-2);font-size:13.5px;">${emptyMsg}</div>`);
    if(q && q.length >= 2) renderGlobalUserSearch(q);
    return;
  }
  for(const chat of list){
    const {text, tick, icon, prefix, isDraft} = lastMsgPreview(chat);
    const div = document.createElement('div');
    div.className = 'chat-item' + (chat.id===activeChatId ? ' active':'') + (chat.pinned ? ' is-pinned':'');
    div.dataset.cid = chat.id;
    div.innerHTML = `
      ${avatarHTML(chat)}
      <div class="chat-item-body">
        <div class="chat-item-top">
          <div class="chat-item-name">${chat.pinned?ICONS.pin:''}<span>${escapeHtml(chat.name)}</span>${chat.is_channel?'<svg class="channel-badge" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"/><path d="M11.6 16.8L13 21l1.8-.5"/></svg>':verifiedBadgeHtml(chat.is_verified)}</div>
          <div class="chat-item-time ${chat.unread>0 && !chat.muted?'unread-time':''}">${chat.last_message?toFa(chat.last_message.time):''}</div>
        </div>
        <div class="chat-item-bottom">
          <div class="chat-item-msg">${tick}${prefix?`<span class="pv-sender${isDraft?' pv-draft':''}">${escapeHtml(prefix)}</span>`:''}${icon||''}${escapeHtml(stripRichMarks(text))}</div>
          <div class="chat-item-badges">
            ${chat.muted?`<span>${ICONS.mute}</span>`:''}
            ${chat.unread>0?`<span class="unread-badge ${chat.muted?'muted':''}">${toFa(String(chat.unread))}</span>`:''}
          </div>
        </div>
      </div>
      <button class="more-btn icon-btn" type="button" aria-label="گزینه‌های گفتگو"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="5" r="1.4"/><circle cx="12" cy="12" r="1.4"/><circle cx="12" cy="19" r="1.4"/></svg></button>
    `;
    div.addEventListener('click', (e)=>{
      if(e.target.closest('.more-btn')) return;
      openChat(chat.id);
    });
    div.querySelector('.more-btn').addEventListener('click', (e)=>{
      e.stopPropagation();
      openChatContextMenu(chat, e.currentTarget);
    });
    chatListEl.appendChild(div);
  }
  twemojify(chatListEl);
  if(q && q.length >= 2) renderGlobalUserSearch(q);
}

async function fetchChats(){
  try{
    const res = await fetch('index.php?action=get_chats');
    const r = await res.json();
    if(!r.ok) return;
    const newTotal = r.chats.reduce((sum,c)=> sum + (c.muted ? 0 : c.unread), 0);
    if(newTotal > unreadTotal && document.hidden && !ME.mute_all && ME.notif_sound){ playNotifySound(); }
    unreadTotal = newTotal;
    updateTabTitle();
    chatsCache = r.chats;
    renderChatList();
    if(window.__hideSplash) window.__hideSplash();
    if(activeChatId){
      const c = chatsCache.find(x=>x.id===activeChatId);
      if(c) renderHeader(c);
    }
  } catch(e){  }
}

function positionContextMenu(menu, top, rightFromEdge){
  const estWidth = 210;
  const maxTop = window.innerHeight - 260;
  const maxRight = Math.max(10, window.innerWidth - estWidth);
  menu.style.top = Math.max(10, Math.min(top, maxTop)) + 'px';
  menu.style.right = Math.max(10, Math.min(rightFromEdge, maxRight)) + 'px';
}
function openChatContextMenu(chat, anchorEl){
  const rect = anchorEl.getBoundingClientRect();
  const menu = $('#contextMenu');
  const canBlock = chat.type === 'private' && !chat.is_saved && chat.other_id;
  menu.innerHTML = `
    ${!chat.is_saved?`<button data-a="pin">${ICONS.pinMenu}${chat.pinned?'برداشتن پین':'پین کردن'}</button>`:''}
    ${!chat.is_saved?`<button data-a="mute">${chat.muted?ICONS.bell:ICONS.bellOff}${chat.muted?'فعال کردن اعلان':'بی‌صدا کردن'}</button>`:''}
    ${!chat.is_saved?`<button data-a="archive"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="margin-inline-end:8px"><polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/></svg>${chat.archived?'خروج از آرشیو':'آرشیو کردن'}</button>`:''}
    ${!chat.is_saved?`<button data-a="folder">📁 افزودن به پوشه…</button>`:''}
    <button data-a="unread">${ICONS.eyeOff}علامت به‌عنوان خوانده‌نشده</button>
    ${canBlock?`<button data-a="block">${ICONS.block}مسدود / رفع مسدودیت</button>`:''}
    ${!chat.is_saved?`<button data-a="hide" class="danger">${ICONS.trash}حذف گفتگو</button>`:''}
  `;
  positionContextMenu(menu, rect.top, window.innerWidth - rect.right + 40);
  menu.classList.add('open');
  menu.querySelectorAll('button').forEach(btn=>{
    btn.onclick = async (e)=>{
      e.stopPropagation();
      menu.classList.remove('open');
      if(btn.dataset.a === 'folder'){ setTimeout(()=> folderPicker(chat), 0); return; }
      if(btn.dataset.a === 'block'){
        const fd = new FormData(); fd.append('csrf', csrf); fd.append('user_id', chat.other_id);
        try{
          const res = await fetch('index.php?action=toggle_block', {method:'POST', body:fd});
          const r = await res.json();
          toast(r.blocked ? 'کاربر مسدود شد' : 'مسدودیت کاربر برداشته شد');
          if(activeChatId === chat.id) refreshBlockBanner();
        } catch(err){ toast('خطا در ارتباط با سرور'); }
        return;
      }
      const map = {pin:'toggle_pin', archive:'toggle_archive', mute:'toggle_mute', unread:'mark_unread', hide:'hide_conversation'};
      const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', chat.id);
      await fetch('index.php?action='+map[btn.dataset.a], {method:'POST', body:fd});
      if(btn.dataset.a==='archive') toast(chat.archived ? 'از آرشیو خارج شد' : 'گفتگو آرشیو شد');
      if(btn.dataset.a==='hide' && activeChatId===chat.id){
        activeChatId = null;
        chatWindow.style.display='none';
        emptyState.style.display='flex';
        appEl.classList.remove('chat-open');
      }
      fetchChats();
    };
  });
}
document.addEventListener('click', ()=> $('#contextMenu').classList.remove('open'));

function renderHeader(chat){
  const av = document.createElement('div');
  av.innerHTML = avatarHTML(chat, 'sm');
  const newAvatar = av.firstElementChild;
  newAvatar.id = 'headerAvatar';
  $('#headerAvatar').replaceWith(newAvatar);
  const channelBadge = chat.is_channel ? '<svg class="channel-badge" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"/><path d="M11.6 16.8L13 21l1.8-.5"/></svg>' : verifiedBadgeHtml(chat.is_verified);
  $('#headerName').innerHTML = escapeHtml(chat.name) + channelBadge;
  const statusEl = $('#headerStatus');
  if(chat.is_saved){ statusEl.textContent = 'یادداشت‌های شخصی شما'; statusEl.className = 'who-status'; }
  else { statusEl.textContent = chat.status_text || ''; statusEl.className = 'who-status' + (chat.online?' online':''); }
  const canCall = chat.type === 'private' && !chat.is_saved;
  $('#callBtn').style.display = canCall ? '' : 'none';
  $('#videoBtn').style.display = canCall ? '' : 'none';
const gcBtn = $('#groupCallBtn'); if(gcBtn) gcBtn.style.display = (GROUPCALL_ON && chat.is_group && !chat.is_channel) ? '' : 'none';

  const myStaff = ['admin','moderator'].includes(chat.my_role);
  const groupLocked = chat.is_group && !chat.is_channel && chat.members_can_send === false && !myStaff;
  const isRestricted = chat.is_group && !!chat.restricted_until;
  const isReadonlyChannel = (chat.is_channel && chat.my_role !== 'admin') || groupLocked || isRestricted;
  $('#roNoticeText').textContent = isRestricted ? 'مدیران ارسال پیام را برای شما محدود کرده‌اند' : (groupLocked ? 'فقط مدیران این گروه می‌توانند پیام بفرستند' : 'فقط ادمین‌های این کانال می‌توانند پیام ارسال کنند');
  const showChBar = !!(chat.is_channel && chat.my_role !== 'admin' && !groupLocked && !isRestricted);
  $('#chBar').style.display = showChBar ? 'flex' : 'none';
  $('#channelReadonlyNotice').classList.toggle('has-bar', showChBar);
  if(showChBar){ updateChannelBar(); document.getElementById('chShareBtn').innerHTML = giIco('share') + '<span>اشتراک‌گذاری</span>'; }
  $('#chatInputBar').style.display = isReadonlyChannel ? 'none' : '';
  $('#channelReadonlyNotice').style.display = isReadonlyChannel ? 'flex' : 'none';
  document.body.classList.toggle('chat-channel', !!chat.is_channel);
  document.body.classList.toggle('chat-group', !!(chat.is_group && !chat.is_channel));
  document.body.classList.toggle('sign-posts', !!chat.sign_messages);
  document.body.classList.toggle('protected-chat', !!chat.protected_content && !myStaff);
  requestAnimationFrame(decorateRows);
  document.body.classList.toggle('no-reactions', chat.reactions_enabled === false);

  const whoEl = $('#chatHeaderWho');
  if(chat.is_saved){
    whoEl.style.cursor = 'default';
    whoEl.onclick = null;
  } else if(chat.is_group){
    whoEl.style.cursor = 'pointer';
    whoEl.onclick = () => openGroupInfo();
  } else {
    whoEl.style.cursor = 'pointer';
    whoEl.onclick = () => openProfilePreview(chat.other_id);
  }
}
function currentChat(){
  return chatsCache.find(x=>x.id===activeChatId) || null;
}
function currentChatIsGroup(){
  const c = currentChat();
  return !!(c && c.is_group);
}

let messageDrafts = {};
try{ messageDrafts = JSON.parse(localStorage.getItem('drafts_v1') || '{}'); } catch(e){ messageDrafts = {}; }
function saveDraftsToStorage(){ try{ localStorage.setItem('drafts_v1', JSON.stringify(messageDrafts)); } catch(e){} }
function saveCurrentDraft(convId){
  if(!convId) return;
  const val = $('#msgInput').value;
  if(val && val.trim()){ messageDrafts[convId] = val; } else { delete messageDrafts[convId]; }
  saveDraftsToStorage();
}

let openAnchor = null;
function revealMessages(){ clearTimeout(window.__openRevealT); window.__settling = false; messagesEl.classList.remove('opening'); }
function settleAndReveal(goFn){
  window.__settling = true; let last = -1, same = 0, n = 0;
  (function step(){
    try{ goFn(); }catch(_){}
    const st = messagesEl.scrollTop;
    if(st === last) same++; else { same = 0; last = st; }
    if(same >= 3 || ++n > 45){ revealMessages(); return; }
    requestAnimationFrame(step);
  })();
}
async function openChat(id){
  if(window.PM_selectExit) window.PM_selectExit();
  savePosition();
  saveCurrentDraft(activeChatId);
  activeChatId = id;
  msgAfterId = 0;
  messagesRendered = [];
  typingRowEl = null;
  replyingTo = null;
  $('#replyPreviewBar').classList.remove('show');
  $('#chatSearchBar').classList.remove('show');
  $('#chatSearchResults').style.display = 'none';
  const chat = chatsCache.find(c=>c.id===id);
  if(!chat) return;
  emptyState.style.display = 'none';
  chatWindow.style.display = 'flex';
  appEl.classList.add('chat-open');
  currentMainTab = 'chat';
  setBottomNavActive('chat');
  renderHeader(chat);
  messagesEl.innerHTML = '';
  messagesEl.classList.add('opening'); clearTimeout(window.__openRevealT); window.__openRevealT = setTimeout(revealMessages, 2500);
  openAnchor = { unread: chat.unread || 0, savedId: (function(){ try{ return localStorage.getItem(posKey(id)); }catch(_){ return null; } })() };
  chat.unread = 0;
  renderChatList();
  await fetchMessages(true);
  myOutbox().filter(p => p.convId === id).forEach(renderPendingBubble);
  await refreshBlockBanner();
  await refreshPinnedBanner();
  closeAllFloating();
  const draft = messageDrafts[id] || '';
  $('#msgInput').value = draft;
  autoGrow($('#msgInput'));
  updateSendIcon();
}

async function openSeenByPopup(msgId){
  const popup = $('#seenByPopup');
  const backdrop = $('#seenByBackdrop');
  popup.innerHTML = `<div class="sbp-header">دیده‌شده توسط</div><div class="sbp-list"><div class="sbp-empty">در حال بارگذاری...</div></div>`;
  popup.classList.add('open');
  backdrop.classList.add('open');
  try{
    const res = await fetch('index.php?action=get_message_seen_by&message_id=' + msgId);
    const r = await res.json();
    const list = popup.querySelector('.sbp-list');
    if(!r.ok){ list.innerHTML = `<div class="sbp-empty">امکان نمایش وجود ندارد</div>`; return; }
    if(!r.seen_by.length){ list.innerHTML = `<div class="sbp-empty">هنوز کسی این پیام را ندیده</div>`; return; }
    list.innerHTML = r.seen_by.map(u => `
      <div class="sbp-row">
        <div class="avatar sm" style="background:${u.avatar_color}">${u.avatar_photo ? `<img src="${escapeAttr(u.avatar_photo)}">` : escapeHtml(u.avatar_initials)}</div>
        <span>${escapeHtml(u.full_name)}</span>
      </div>`).join('');
  } catch(e){
    popup.querySelector('.sbp-list').innerHTML = `<div class="sbp-empty">خطا در ارتباط با سرور</div>`;
  }
}
function closeSeenByPopup(){ $('#seenByPopup').classList.remove('open'); $('#seenByBackdrop').classList.remove('open'); }
$('#seenByBackdrop').addEventListener('click', closeSeenByPopup);

async function refreshPinnedBanner(){
  const chat = currentChat();
  const banner = $('#pinnedMsgBanner');
  if(!chat || !chat.is_group){ banner.style.display = 'none'; return; }
  try{
    const res = await fetch('index.php?action=get_pinned_message&conversation_id=' + activeChatId);
    const r = await res.json();
    if(!r.ok || !r.pinned){ banner.style.display = 'none'; return; }
    $('#pinnedMsgSnippet').textContent = (r.pinned.sender_name ? r.pinned.sender_name + ': ' : '') + r.pinned.snippet;
    banner.style.display = 'flex';
    banner.onclick = (e) => { if(e.target.closest('#unpinMsgBtn')) return; jumpToMessage(r.pinned.id); };
    const canUnpin = groupInfoCache && groupInfoCache.my_permissions && (groupInfoCache.my_permissions.pin || chat.my_role === 'admin');
    $('#unpinMsgBtn').style.display = canUnpin ? '' : 'none';
    $('#unpinMsgBtn').onclick = async () => {
      const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId);
      try{
        const ures = await fetch('index.php?action=unpin_chat_message', {method:'POST', body:fd});
        const ur = await ures.json();
        if(ur.ok) banner.style.display = 'none'; else toast(ur.message || 'خطا رخ داد');
      } catch(e){ toast('خطا در ارتباط با سرور'); }
    };
  } catch(e){ banner.style.display = 'none'; }
}

async function refreshBlockBanner(){
  const chat = currentChat();
  const banner = $('#blockBanner');
  const inputBar = document.querySelector('.chat-input-bar');
  if(!chat || chat.type !== 'private' || chat.is_saved || !chat.other_id){
    banner.classList.remove('show');
    if(!chat || chat.type === 'private') inputBar.style.display = '';
    return;
  }
  try{
    const res = await fetch('index.php?action=get_conversation_info&conversation_id=' + activeChatId);
    const r = await res.json();
    if(r.ok && r.is_blocked){
      banner.classList.add('show');
      inputBar.style.display = 'none';
    } else {
      banner.classList.remove('show');
      inputBar.style.display = '';
    }
  } catch(e){}
}

function jalaliLabel(dk){
  try{
    const [Y,M,D] = dk.split('-').map(Number);
    const d = new Date(Y, M-1, D, 12);
    const f = new Intl.DateTimeFormat('fa-IR-u-ca-persian', {day:'numeric', month:'long', year:'numeric'}).format(d);
    if(/[\u0600-\u06FF]/.test(f)) return f;
  } catch(e){}
  const [Y,M,D] = dk.split('-'); return toFa(D+'/'+M+'/'+Y);
}

function renderDateSep(createdAt){
  const now = new Date();
  const todayKey = now.getFullYear()+'-'+String(now.getMonth()+1).padStart(2,'0')+'-'+String(now.getDate()).padStart(2,'0');
  const y = new Date(Date.now()-86400000);
  const yKey = y.getFullYear()+'-'+String(y.getMonth()+1).padStart(2,'0')+'-'+String(y.getDate()).padStart(2,'0');
  const dk = dateKey(createdAt);
  let label;
  if(dk===todayKey) label='امروز';
  else if(dk===yKey) label='دیروز';
  else { label = jalaliLabel(dk); }
  const row = document.createElement('div');
  row.className = 'date-sep';
  row.textContent = label;
  return row;
}

function formatDuration(sec){
  sec = sec || 0;
  const m = Math.floor(sec/60), s = sec%60;
  return toFa(String(m) + ':' + String(s).padStart(2,'0'));
}

async function jumpToMessage(id){
  let el = messagesEl.querySelector('[data-id="'+id+'"]');
  let guard = 0;
  while(!el && hasMoreOlderMessages && guard < 12){
    await loadOlderMessages();
    el = messagesEl.querySelector('[data-id="'+id+'"]');
    guard++;
  }
  if(!el) return;
  el.scrollIntoView({behavior:'smooth', block:'center'});
  el.style.transition = 'background .4s';
  el.style.background = 'var(--active)';
  setTimeout(()=>{ el.style.background = ''; }, 900);
}

const SENDER_INFO = {};
function senderRoleHtml(m){
  if(!m.sender_role || m.sender_role === 'member') return '';
  const label = m.sender_role === 'owner' ? (m.sender_title || 'مالک') : (m.sender_title || (m.sender_role === 'admin' ? 'مدیر' : 'ناظر'));
  return `<span class="sn-role ${m.sender_role}">${escapeHtml(label)}</span>`;
}
function senderAvatarEl(uid){
  const i = SENDER_INFO[uid] || {};
  const el = document.createElement('div');
  el.className = 'msg-av'; el.dataset.userPreview = uid;
  el.style.background = i.c || 'var(--accent)';
  if(i.p){ el.style.backgroundImage = 'url("' + String(i.p).replace(/"/g,'') + '")'; el.style.backgroundSize = 'cover'; el.style.backgroundPosition = 'center'; }
  else el.textContent = i.i || (i.n ? i.n.trim().charAt(0) : '؟');
  return el;
}
let decoPending = false;
function decorateRows(){
  decoPending = false;
  const box = document.getElementById('messagesEl'); if(!box) return;
  const chat = currentChat();
  const isCh = !!(chat && chat.is_channel), isGr = !!(chat && chat.is_group && !chat.is_channel);
  const rows = Array.from(box.querySelectorAll(':scope > .msg-row'));
  rows.forEach((row, idx)=>{
    if(isGr && row.classList.contains('in') && row.dataset.sender){
      const prev = rows[idx-1], next = rows[idx+1];
      const same = r => r && r.classList.contains('in') && r.dataset.sender === row.dataset.sender;
      row.classList.toggle('seq-cont', same(prev));
      row.classList.toggle('seq-more', same(next));
      const wantAv = !same(next);
      let av = row.querySelector(':scope > .msg-av');
      if(!av){ av = senderAvatarEl(row.dataset.sender); row.insertBefore(av, row.firstChild); }
      av.classList.toggle('ph', !wantAv);
    }
    if(isCh && !row.classList.contains('call') && row.querySelector(':scope > .bubble')){
      row.classList.add('post');
      const bubble = row.querySelector(':scope > .bubble');
      if(bubble && !bubble.querySelector('.post-head')){
        const head = document.createElement('div'); head.className = 'post-head';
        const pav = document.createElement('div'); pav.className = 'pav'; pav.style.background = chat.avatar_color || 'var(--accent)';
        if(chat.avatar_photo){ pav.style.backgroundImage = 'url("' + String(chat.avatar_photo).replace(/"/g,'') + '")'; pav.style.backgroundSize = 'cover'; pav.style.backgroundPosition = 'center'; }
        else pav.textContent = (chat.name || chat.title || '').trim().charAt(0);
        const nm = document.createElement('div'); nm.className = 'pn'; nm.textContent = chat.name || chat.title || '';
        head.appendChild(pav); head.appendChild(nm); bubble.insertBefore(head, bubble.firstChild);
      }
    }
  });
}
(function(){
  const box = document.getElementById('messagesEl'); if(!box) return;
  new MutationObserver(()=>{ if(decoPending) return; decoPending = true; requestAnimationFrame(decorateRows); }).observe(box, {childList: true});
})();

async function chShareChat(){
  try{
    const r = await (await fetch('index.php?action=get_conversation_info&conversation_id=' + activeChatId)).json();
    const url = r.username ? (location.origin + location.pathname + '?c=' + r.username) : (r.invite_code ? giLinkUrl(r.invite_code) : '');
    if(!url){ toast('برای این کانال لینک عمومی ساخته نشده است'); return; }
    giShare(url, r.title || '');
  }catch(e){ toast('خطا در ارتباط با سرور'); }
}
async function chToggleMute(){
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId);
  await fetch('index.php?action=toggle_mute', {method:'POST', body:fd});
  await fetchChats(); updateChannelBar();
}
function updateChannelBar(){
  const chat = currentChat(); const b = document.getElementById('chMuteBtn'); if(!b || !chat) return;
  b.innerHTML = (chat.muted ? giIco('bell') + '<span>فعال‌سازی اعلان</span>' : giIco('mute') + '<span>بی‌صدا کردن</span>');
  b.classList.toggle('on', !!chat.muted);
}
document.getElementById('chMuteBtn') && (document.getElementById('chMuteBtn').onclick = chToggleMute);
document.getElementById('chShareBtn') && (document.getElementById('chShareBtn').onclick = chShareChat);

function renderBubble(m){
  const row = document.createElement('div');
  row.dataset.id = m.id;
  if(m.sender_id){ row.dataset.sender = m.sender_id; SENDER_INFO[m.sender_id] = {n: m.sender_name, c: m.sender_avatar_color, i: m.sender_initials, p: m.sender_avatar_photo}; }

  if(m.type === 'call'){
    row.className = 'msg-row call';
    const completed = m.call_outcome === 'completed';
    const icon = completed ? (m.call_type==='video'?ICONS.video:ICONS.phone) : ICONS.phoneMissed;
    let label;
    if(completed) label = (m.call_type==='video'?'تماس ویدیویی':'تماس صوتی') + ' · ' + formatDuration(m.call_duration);
    else if(m.call_outcome === 'declined') label = 'تماس رد شد';
    else label = 'تماس بی‌پاسخ';
    row.innerHTML = `<div class="call-log-bubble ${completed?'':'missed'}">${icon}<span>${label}</span><span class="b-time" style="margin-inline-start:6px">${toFa(m.time)}</span></div>`;
    return row;
  }

  row.className = 'msg-row ' + (m.is_own?'out':'in');
  if(m.type==='image' && m.group_id && !m.is_deleted) row.dataset.group = m.group_id;
  const isGroupOpen = currentChatIsGroup();
  const senderTag = (isGroupOpen && !m.is_own) ? `<div class="sender-name sc-${(m.sender_id||0)%8}" data-user-preview="${m.sender_id}">${escapeHtml(m.sender_name)}${verifiedBadgeHtml(m.sender_verified)}${senderRoleHtml(m)}</div>` : '';
  const isGroupSeenTarget = m.is_own && currentChatIsGroup() && !currentChat()?.is_channel;
  const tickHtml = (m.is_own && m.status) ? `<span class="tick ${m.status==='read'?'read':''}${isGroupSeenTarget?' seen-by-trigger':''}" ${isGroupSeenTarget?`data-seen-msg="${m.id}"`:''}>${m.status==='read'?ICONS.checkD:ICONS.checkS}</span>` : '';
  const timeFa = toFa(m.time);

  if(m.is_deleted){
    row.innerHTML = `<div class="bubble deleted"><span class="b-text">این پیام حذف شد</span><span class="meta"><span class="b-time">${timeFa}</span></span></div>`;
    return row;
  }

  if(m.file_missing && ['image','video','voice','document','gif','sticker'].includes(m.type)){
    const lbl = {image:'تصویر', video:'ویدیو', voice:'پیام صوتی', document:'فایل', gif:'گیف', sticker:'استیکر'}[m.type];
    m = Object.assign({}, m, {type:'text', body:'⚠️ ' + lbl + ' دیگر در دسترس نیست' + (m.body ? '\n' + m.body : '')});
  }
  const editedTag = m.is_edited ? `<span class="edited-tag">ویرایش‌شده</span>` : '';
  const fwdTag = m.forwarded_from ? `<div class="fwd-tag">↪ فوروارد شده از ${escapeHtml(m.forwarded_from)}</div>` : '';
  const replyBlock = m.reply_to ? `<div class="reply-quote" data-jump="${m.reply_to.id}"><div style="min-width:0"><div class="rq-sender">${escapeHtml(m.reply_to.sender_name)}</div><div class="rq-snippet">${escapeHtml(m.reply_to.snippet)}</div></div></div>` : '';

  let inner = '';
  if(m.type==='text'){
    inner = `<div class="bubble">${fwdTag}${senderTag}${replyBlock}<span class="b-text">${linkifyMentions(escapeHtml(m.body||''))}</span><span class="meta">${editedTag}<span class="b-time">${timeFa}</span>${tickHtml}</span></div>`;
  } else if(m.type==='image'){
    const needsTap = !ME.auto_download_media && !m.is_own;
    const imgEl = needsTap
      ? `<div class="msg-img img-placeholder" data-src="${escapeAttr(m.file_path)}" style="display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;min-height:140px;background:var(--input-bg);cursor:pointer;">${ICONS.file}<span style="font-size:12.5px;color:var(--text-2)">دریافت عکس</span></div>`
      : `<img class="msg-img" src="${escapeAttr(m.file_path)}" loading="lazy">`;
    inner = `<div class="bubble image-wrap">${fwdTag}${senderTag}${replyBlock}${imgEl}${m.body?`<div class="b-caption">${escapeHtml(m.body)}</div>`:''}<span class="meta" style="padding:2px 6px 0">${editedTag}<span class="b-time">${timeFa}</span>${tickHtml}</span></div>`;
  } else if(m.type==='video'){
    const durTxt = m.duration_seconds ? formatDuration(m.duration_seconds) : '';
    const posterAttr = m.thumb_path ? ` style="background-image:url('${escapeAttr(m.thumb_path)}')"` : '';
    if(m.is_round){
      inner = `<div class="bubble round-wrap">
        <div class="video-thumb-wrap round" data-file="${escapeAttr(m.file_path)}"${posterAttr}>
          <div class="video-play-btn">${ICONS.play || '<svg viewBox="0 0 24 24" fill="currentColor"><polygon points="6 4 20 12 6 20"/></svg>'}</div>
          ${durTxt ? `<span class="video-duration-badge">${escapeHtml(durTxt)}</span>` : ''}
        </div>
      </div>`;
    } else {
      inner = `<div class="bubble image-wrap">${fwdTag}${senderTag}${replyBlock}
        <div class="video-thumb-wrap"${posterAttr}>
          <div class="video-play-btn">${ICONS.play || '<svg viewBox="0 0 24 24" fill="currentColor"><polygon points="6 4 20 12 6 20"/></svg>'}</div>
          ${durTxt ? `<span class="video-duration-badge">${escapeHtml(durTxt)}</span>` : ''}
        </div>
        ${m.body?`<div class="b-caption">${escapeHtml(m.body)}</div>`:''}<span class="meta" style="padding:2px 6px 0">${editedTag}<span class="b-time">${timeFa}</span>${tickHtml}</span></div>`;
    }
  } else if(m.type==='document'){
    const sizeKb = m.file_size ? Math.round(m.file_size/1024) : 0;
    inner = `<a class="bubble doc doc-link" href="${escapeAttr(m.file_path)}" download="${escapeAttr(m.file_name||'')}" target="_blank" rel="noopener">${fwdTag}${senderTag}${replyBlock}<div class="doc-ico">${ICONS.file}</div><div><div class="doc-name">${escapeHtml(m.file_name||'سند')}</div><div class="doc-size">${toFa(String(sizeKb))} کیلوبایت</div><span class="meta" style="padding:2px 0 0">${editedTag}<span class="b-time">${timeFa}</span>${tickHtml}</span></div></a>`;
  } else if(m.type==='voice'){
    inner = `<div class="bubble voice-bubble">${fwdTag}${senderTag}${replyBlock}
      <div class="voice-player" data-msg-id="${m.id}">
        <button type="button" class="voice-play-btn">${ICONS.play || '<svg viewBox="0 0 24 24" fill="currentColor"><polygon points="6 4 20 12 6 20"/></svg>'}</button>
        <div class="voice-progress"><div class="voice-progress-fill"></div></div>
        <span class="voice-time">${formatDuration(m.duration_seconds || 0)}</span>
        <button type="button" class="voice-speed-btn">۱x</button>
      </div>
      <audio class="voice-audio-el" src="${escapeAttr(m.file_path)}" preload="metadata" style="display:none"></audio>
      <span class="meta" style="padding:2px 6px 0">${editedTag}<span class="b-time">${timeFa}</span>${tickHtml}</span>
    </div>`;
  } else if(m.type==='location'){
    const url = 'https://www.openstreetmap.org/?mlat='+encodeURIComponent(m.lat)+'&mlon='+encodeURIComponent(m.lng)+'#map=16/'+encodeURIComponent(m.lat)+'/'+encodeURIComponent(m.lng);
    const isLive = m.live_until && new Date(m.live_until.replace(' ','T')).getTime() > Date.now();
    if(isLive){
      const untilTime = toFa(new Date(m.live_until.replace(' ','T')).toLocaleTimeString('fa-IR',{hour:'2-digit',minute:'2-digit'}));
      inner = `<div class="bubble loc" data-live-msg-id="${m.id}">${fwdTag}${senderTag}${replyBlock}
        <a href="${url}" target="_blank" rel="noopener" style="display:flex;align-items:center;gap:10px;color:inherit;text-decoration:none">
          <div class="loc-ico" style="position:relative">${ICONS.map}<span class="live-dot"></span></div>
          <div><div style="font-weight:600;font-size:14px">لوکیشن زنده</div><div style="font-size:12px;color:var(--text-2)">تا ${untilTime}</div></div>
        </a>
        ${m.is_own ? `<button type="button" class="stop-live-btn" data-message-id="${m.id}">توقف اشتراک‌گذاری</button>` : ''}
      </div>`;
    } else {
      inner = `<a class="bubble loc loc-link" href="${url}" target="_blank" rel="noopener">${fwdTag}${senderTag}${replyBlock}<div class="loc-ico">${ICONS.map}</div><div><div style="font-weight:600;font-size:14px">لوکیشن اشتراک‌گذاری‌شده</div><div style="font-size:12px;color:var(--text-2)">${timeFa} · مشاهده در نقشه</div></div></a>`;
    }
  } else if(m.type==='poll'){
    const totalVotes = (m.poll_options||[]).reduce((s,o)=>s+o.votes,0);
    const optionsHtml = (m.poll_options||[]).map(o=>{
      const pct = totalVotes ? Math.round(o.votes/totalVotes*100) : 0;
      const mine = m.my_vote === o.id;
      return `<button type="button" class="poll-option ${mine?'voted':''}" data-option-id="${o.id}" ${m.poll_closed?'disabled':''}>
        <div class="poll-option-fill" style="width:${m.my_vote?pct:0}%"></div>
        <div class="poll-option-row"><span>${escapeHtml(o.text)}${mine?' ✓':''}</span>${m.my_vote?`<b>${toFa(String(pct))}٪</b>`:''}</div>
      </button>`;
    }).join('');
    inner = `<div class="bubble poll-bubble">${fwdTag}${senderTag}${replyBlock}
      <div class="poll-question">${ICONS.poll || ''}${escapeHtml(m.poll_question||'')}</div>
      <div class="poll-options" data-message-id="${m.id}">${optionsHtml}</div>
      <div class="poll-footer"><span>${toFa(String(totalVotes))} رأی${m.poll_closed?' · بسته‌شده':''}</span>${(m.is_own && !m.poll_closed)?`<button type="button" class="poll-close-btn" data-message-id="${m.id}">بستن نظرسنجی</button>`:''}</div>
      <span class="meta" style="padding:2px 6px 0">${timeFa}${tickHtml}</span>
    </div>`;
  } else if(m.type==='sticker'){
    inner = `<div class="bubble sticker-bubble">${fwdTag}${senderTag}${replyBlock}
      ${m.file_path ? `<img class="sticker-img" src="${escapeAttr(m.file_path)}" alt="${escapeAttr(m.body||'استیکر')}" loading="lazy">` : `<div class="sticker-emoji">${escapeHtml(m.body||'🙂')}</div>`}
      <span class="meta sticker-meta"><span class="b-time">${timeFa}</span>${tickHtml}</span>
    </div>`;
  } else if(m.type==='card'){
    let cd = {}; try{ cd = JSON.parse(m.body||'{}'); }catch(_){}
    const pan = /^\d{16}$/.test(cd.pan||'') ? cd.pan : '';
    const fmt = pan ? pan.replace(/(\d{4})(?=\d)/g,'$1 ') : '—';
    inner = `<div class="bubble">${fwdTag}${senderTag}${replyBlock}
      <div class="bank-card"><div class="bc-bank">${escapeHtml(cd.bank ? 'بانک '+cd.bank : 'کارت بانکی')}</div>
      <div class="bc-pan" dir="ltr">${fmt}</div><div class="bc-holder">${escapeHtml(cd.holder||'')}</div></div>
      ${pan ? `<button type="button" class="bc-copy" onclick="copyCardPan('${pan}', this)">کپی شمارهٔ کارت</button>` : ''}
      <span class="meta"><span class="b-time">${timeFa}</span>${tickHtml}</span>
    </div>`;
  } else if(m.type==='gif'){
    const isVideoGif = /\.mp4$/i.test(m.file_path||'');
    const gifMedia = isVideoGif
      ? `<video class="msg-gif" src="${escapeAttr(m.file_path)}" autoplay loop muted playsinline></video>`
      : `<img class="msg-gif" src="${escapeAttr(m.file_path)}" loading="lazy">`;
    inner = `<div class="bubble gif-bubble">${fwdTag}${senderTag}${replyBlock}
      ${gifMedia}
      <span class="meta" style="padding:2px 6px 0"><span class="gif-tag">GIF</span><span class="b-time">${timeFa}</span>${tickHtml}</span>
    </div>`;
  }
  row.innerHTML = inner;
  twemojify(row);
  if(m.buttons && !m.is_own){
    let labels = []; try{ labels = JSON.parse(m.buttons); }catch(_){}
    if(Array.isArray(labels) && labels.length){
      const bar = document.createElement('div');
      bar.className = 'bot-btns';
      labels.slice(0,8).forEach((lb, bi)=>{
        const bt = document.createElement('button');
        bt.type = 'button';
        if(lb && typeof lb === 'object'){
          bt.textContent = '🧩 ' + String(lb.t||'');
          bt.onclick = ()=> openMiniApp(m.id, bi);
        } else {
          bt.textContent = String(lb);
          bt.onclick = ()=>{ const inp = $('#msgInput'); const keep = inp.value; inp.value = String(lb); sendText().finally(()=>{ if(inp.value === '') inp.value = keep; updateSendIcon(); }); };
        }
        bar.appendChild(bt);
      });
      const bub = row.querySelector('.bubble');
      if(bub) bub.appendChild(bar); else row.appendChild(bar);
    }
  }

  if(m.is_scheduled){
    row.classList.add('is-scheduled-msg');
    const bubbleEl = row.querySelector('.bubble');
    if(bubbleEl){
      const tag = document.createElement('div');
      tag.className = 'scheduled-tag';
      tag.innerHTML = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg> زمان‌بندی برای ${escapeHtml(m.scheduled_at||'')}`;
      bubbleEl.insertBefore(tag, bubbleEl.firstChild);
    }
  }

  if(m.self_destruct_seconds > 0){
    const badge = document.createElement('div');
    badge.className = 'destruct-badge';
    badge.title = 'این پیام پس از مدتی خودکار پاک می‌شود';
    badge.innerHTML = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>`;
    const bubbleEl = row.querySelector('.bubble');
    if(bubbleEl) bubbleEl.appendChild(badge);
  }

  if(m.reply_count > 0){
    const ind = document.createElement('div');
    ind.className = 'thread-indicator';
    ind.style.marginInlineStart = m.is_own ? 'auto' : '4px';
    ind.style.marginInlineEnd = m.is_own ? '4px' : 'auto';
    ind.innerHTML = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg> ${toFa(String(m.reply_count))} پاسخ`;
    ind.addEventListener('click', ()=> openThreadView(m.id));
    row.appendChild(ind);
  }

  if(m.reactions && m.reactions.length){
    const rBar = document.createElement('div');
    rBar.className = 'reaction-bar';
    rBar.style.justifyContent = m.is_own ? 'flex-end' : 'flex-start';
    rBar.innerHTML = m.reactions.map(r => `<button type="button" class="reaction-pill ${r.mine?'mine':''}" data-emoji="${escapeAttr(r.emoji)}">${r.emoji} ${toFa(String(r.count))}</button>`).join('');
    rBar.querySelectorAll('button').forEach(btn=>{
      btn.addEventListener('click', ()=> toggleReaction(m.id, btn.dataset.emoji));
    });
    twemojify(rBar);
    row.appendChild(rBar);
  }

  const bubbleEl = row.querySelector('.bubble');
  if(bubbleEl){
    bubbleEl.classList.add('selectable');
    bubbleEl.addEventListener('contextmenu', (e)=>{ e.preventDefault(); openMessageMenu(m, e.clientX, e.clientY, bubbleEl); });
    let pressTimer = null, pressX = 0, pressY = 0;
    bubbleEl.addEventListener('touchstart', (e)=>{ const t = e.touches[0]; pressX = t.clientX; pressY = t.clientY; clearTimeout(pressTimer); pressTimer = setTimeout(()=>{ openMessageMenu(m, pressX, pressY, bubbleEl); }, 550); }, {passive:true});
    bubbleEl.addEventListener('touchmove', (e)=>{ const t = e.touches[0]; if(Math.abs(t.clientX - pressX) > 10 || Math.abs(t.clientY - pressY) > 10) clearTimeout(pressTimer); }, {passive:true});
    bubbleEl.addEventListener('touchend', ()=> clearTimeout(pressTimer));
    bubbleEl.addEventListener('touchcancel', ()=> clearTimeout(pressTimer));
    const rq = bubbleEl.querySelector('.reply-quote');
    if(rq) rq.addEventListener('click', (e)=>{ e.stopPropagation(); jumpToMessage(parseInt(rq.dataset.jump, 10)); });
    if(m.type==='image'){
      const placeholder = bubbleEl.querySelector('.img-placeholder');
      if(placeholder){
        placeholder.addEventListener('click', ()=>{
          const realImg = document.createElement('img');
          realImg.className = 'msg-img';
          realImg.src = placeholder.dataset.src;
          realImg.loading = 'lazy';
          realImg.addEventListener('click', ()=> openLightbox(m.file_path));
          placeholder.replaceWith(realImg);
        });
      }
      const img = bubbleEl.querySelector('img.msg-img');
      if(img) img.addEventListener('click', ()=> openLightbox(m.file_path));
    }
    if(m.type==='video'){
      const wrap = bubbleEl.querySelector('.video-thumb-wrap');
      if(wrap){
        if(m.is_round) wrap.addEventListener('click', ()=> toggleInlineRoundPlayback(wrap, m.file_path));
        else wrap.addEventListener('click', ()=> openVideoLightbox(m.file_path));
      }
    }
    if(m.type==='voice'){
      const audio = bubbleEl.querySelector('.voice-audio-el');
      const playBtn = bubbleEl.querySelector('.voice-play-btn');
      const fill = bubbleEl.querySelector('.voice-progress-fill');
      const timeEl = bubbleEl.querySelector('.voice-time');
      const playIcon = ICONS.play || '<svg viewBox="0 0 24 24" fill="currentColor"><polygon points="6 4 20 12 6 20"/></svg>';
      const pauseIcon = ICONS.pause || '<svg viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="4" width="4" height="16"/><rect x="14" y="4" width="4" height="16"/></svg>';
      if(audio && playBtn){
        audio.addEventListener('error', ()=> mediaBlobFallback(audio));
        audio.addEventListener('loadedmetadata', ()=>{ if(!m.duration_seconds && isFinite(audio.duration) && audio.duration > 0) timeEl.textContent = formatDuration(Math.round(audio.duration)); });
        audio.addEventListener('play', ()=> playBtn.innerHTML = pauseIcon);
        audio.addEventListener('pause', ()=> playBtn.innerHTML = playIcon);
        audio.addEventListener('ended', ()=>{ playBtn.innerHTML = playIcon; fill.style.width = '0%'; timeEl.textContent = formatDuration(m.duration_seconds||0); });
        audio.addEventListener('timeupdate', ()=>{
          if(audio.duration){ fill.style.width = (audio.currentTime/audio.duration*100) + '%'; timeEl.textContent = formatDuration(Math.ceil(audio.duration - audio.currentTime)); }
        });
      }
    }
    if(typeof m.views === 'number'){
      const metaEl = bubbleEl.querySelector('.meta');
      if(metaEl){
        const v = document.createElement('span');
        v.className = 'msg-view-count';
        v.dataset.msgId = m.id;
        v.dataset.views = m.views;
        v.innerHTML = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"/><circle cx="12" cy="12" r="3"/></svg><span class="mvc-num">${toFa(String(m.views))}</span>`;
        metaEl.prepend(v);
      }
    }
  }
  // حریم خصوصی E2E: متن رمزگشایی‌شده هرگز نباید به سرور (link_preview) برود، وگرنه سرور آدرس‌های چت محرمانه را می‌بیند
  if(m.type === 'text' && m.body && !m.is_deleted && !m.e2e && !m.e2e_fail && /https?:\/\//.test(m.body)) attachLinkPreview(row, m.body);
  return row;
}

window.PM_forward = function(ids){
  ids = (ids || []).map(String); if(!ids.length) return;
  forwardMessageIds = ids; forwardMessageId = ids[0]; openContactsPanel('forward');
};
async function copyMsgText(t){
  try{ await navigator.clipboard.writeText(t); toast('کپی شد'); return; }catch(e){}
  try{
    const ta = document.createElement('textarea'); ta.value = t; ta.setAttribute('readonly','');
    ta.style.cssText = 'position:fixed;opacity:0;top:0;left:0'; document.body.appendChild(ta); ta.select();
    const ok = document.execCommand('copy'); ta.remove(); toast(ok ? 'کپی شد' : 'کپی ناموفق بود');
  }catch(e){ toast('کپی ناموفق بود'); }
}
function placeMenuAtMessage(menu, anchor, isOwn){
  const vw = window.innerWidth, vh = window.innerHeight;
  delete menu.dataset.stack; menu.style.maxHeight = ''; menu.style.overflowY = '';
  const w = menu.offsetWidth || 210, h = menu.offsetHeight || 260, gap = 8, edge = 10, topSafe = 84, bottomSafe = 90;
  const list = document.getElementById('messagesEl');
  let r = anchor.getBoundingClientRect();
  const fitsBelow = ()=> r.bottom + gap + h <= vh - edge;
  const fitsAbove = ()=> r.top - gap - h >= edge;
  if(!fitsBelow() && !fitsAbove() && list){
    const needUp = Math.ceil(r.bottom + gap + h + edge - vh) + 2;
    const needDown = Math.ceil(h + gap + edge - r.top) + 2;
    const availDown = list.scrollHeight - list.clientHeight - list.scrollTop;
    const canUp = needUp <= availDown && r.top - needUp >= topSafe;
    const canDown = needDown <= list.scrollTop && r.bottom + needDown <= vh - bottomSafe;
    let delta = 0;
    if(canUp && (!canDown || needUp <= needDown)) delta = needUp;
    else if(canDown) delta = -needDown;
    if(delta){ list.scrollTo({top: list.scrollTop + delta, behavior: 'instant'}); r = anchor.getBoundingClientRect(); }
  }
  let top = r.bottom + gap, mh = h;
  if(!fitsBelow()){
    const above = r.top - gap - h;
    if(above >= edge) top = above;
    else {
      const barH = 56; menu.dataset.stack = '1';
      top = edge + barH + gap; mh = Math.min(h, vh - top - edge);
      menu.style.maxHeight = mh + 'px'; menu.style.overflowY = 'auto';
    }
  }
  let right = isOwn ? vw - (r.left + w) : vw - r.right;
  right = Math.max(edge, Math.min(right, vw - w - edge));
  top = Math.max(edge, Math.min(top, vh - edge - mh));
  menu.style.top = top + 'px'; menu.style.right = right + 'px';
}
function showQuickReactions(m, anchor, menu){
  const barH = 56, gap = 8, edge = 10, vh = window.innerHeight;
  const br = anchor.getBoundingClientRect(), mr = menu.getBoundingClientRect();
  const menuBelow = mr.top >= br.bottom - 1;
  let top;
  if(menu.dataset.stack === '1'){ top = edge; }
  else if(menuBelow){ top = Math.max(edge, br.top - barH - gap); }
  else { top = br.bottom + gap; if(top + barH > vh - edge) top = Math.max(edge, mr.top - barH - gap); }
  const cx = Math.max(br.left, Math.min(br.right, br.left + br.width / 2));
  openReactionBar(m.id, cx, top + 64);
  const bar = document.querySelector('.emoji-react-bar');
  if(bar) bar.addEventListener('click', ()=> menu.classList.remove('open'));
}
function markCtxTarget(menu, anchor){
  document.querySelectorAll('.msg-row.ctx-target').forEach(r=>r.classList.remove('ctx-target'));
  const row = anchor && anchor.closest ? anchor.closest('.msg-row') : null;
  if(!row) return;
  row.classList.add('ctx-target'); document.body.classList.add('ctx-open');
  const mo = new MutationObserver(()=>{ if(!menu.classList.contains('open')){ row.classList.remove('ctx-target'); document.body.classList.remove('ctx-open'); document.querySelectorAll('.emoji-react-bar').forEach(b=>b.remove()); mo.disconnect(); } });
  mo.observe(menu, {attributes:true, attributeFilter:['class']});
}
function openMessageMenu(m, x, y, anchor){
  if(document.body.classList.contains('sel-mode')) return;
  const menu = $('#contextMenu');
  const curChat = chatsCache.find(c=>c.id===activeChatId);
  const canModerate = curChat && curChat.is_group && (curChat.my_role === 'admin' || curChat.my_role === 'moderator');
  const canPin = curChat && curChat.is_group && (curChat.my_role === 'admin' || (groupInfoCache && groupInfoCache.my_permissions && groupInfoCache.my_permissions.pin));
  const isPinned = curChat && curChat.is_group && groupInfoCache && groupInfoCache.pinned_message_id === m.id;
  let html = '';
  html += `<button data-a="reply">${ICONS.reply}پاسخ</button>`;
  if(m.body && !m.is_deleted && !m.e2e_fail && (m.type === 'text' || m.type === 'image' || m.type === 'video' || m.type === 'file')) html += `<button data-a="copy"><svg viewBox="0 0 24 24" class="kic" style="width:18px;height:18px" aria-hidden="true"><rect class="kf ks" x="9" y="9" width="11" height="11" rx="2.4"/><path class="ka" d="M5 15V6.5A1.5 1.5 0 0 1 6.5 5H15"/></svg>کپی</button>`;
  if(m.is_own && m.type==='text') html += `<button data-a="edit">${ICONS.edit}ویرایش</button>`;
  html += `<button data-a="forward">${ICONS.forward}فوروارد</button>`;
  if(!(anchor && anchor.getBoundingClientRect)) html += `<button data-a="react"><svg viewBox="0 0 24 24" class="kic" style="width:18px;height:18px" aria-hidden="true"><circle class="kf ks" cx="12" cy="12" r="9"/><path class="ka" d="M8.2 14s1.4 2 3.8 2 3.8-2 3.8-2"/><circle class="kaf" cx="9" cy="9.6" r="1.1"/><circle class="kaf" cx="15" cy="9.6" r="1.1"/></svg>واکنش</button>`;
  html += `<button data-a="select"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:18px;height:18px"><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></svg>انتخاب</button>`;
  html += `<button data-a="star">${m.is_starred?ICONS.starFilled:ICONS.star}${m.is_starred?'برداشتن نشان':'نشان‌کردن پیام'}</button>`;
  if(canPin) html += `<button data-a="pin"><svg viewBox="0 0 24 24" class="kic" style="width:18px;height:18px" aria-hidden="true"><path class="kf ks" d="M9 3.5h6l-1 6 3 3.5H7l3-3.5Z"/><path class="ka" d="M12 13v7.5"/></svg>${isPinned?'برداشتن سنجاق':'سنجاق‌کردن پیام'}</button>`;
  if(!m.is_own) html += `<button data-a="report" class="danger">${ICONS.flag || ''}گزارش پیام</button>`;
  html += `<button data-a="delete-me" class="danger">${ICONS.trash}حذف برای من</button>`;
  if(m.is_own){
    html += `<button data-a="delete-all" class="danger">${ICONS.trash}حذف برای همه</button>`;
  } else if(canModerate){
    html += `<button data-a="delete-all" class="danger">${ICONS.trash}حذف برای همه (مدیریتی)</button>`;
  }
  menu.innerHTML = html;
  twemojify(menu);
  menu.classList.add('open');
  if(anchor && anchor.getBoundingClientRect) placeMenuAtMessage(menu, anchor, !!m.is_own);
  else positionContextMenu(menu, y, window.innerWidth - x);
  markCtxTarget(menu, anchor);
  if(anchor && anchor.getBoundingClientRect && !m.is_deleted) showQuickReactions(m, anchor, menu);
  menu.querySelectorAll('button').forEach(btn=>{
    btn.onclick = async (e)=>{
      e.stopPropagation();
      menu.classList.remove('open');
      const a = btn.dataset.a;
      if(a==='reply') startReply(m);
      else if(a==='copy') copyMsgText(m.body);
      else if(a==='forward'){ forwardMessageIds = null; forwardMessageId = m.id; openContactsPanel('forward'); }
      else if(a==='select'){ if(window.PM_select) window.PM_select(m.id); }
      else if(a==='react') openReactionBar(m.id, x, y);
      else if(a==='star') toggleStar(m.id);
      else if(a==='edit') startEdit(m);
      else if(a==='report') openReportModal('message', {message_id: m.id});
      else if(a==='pin'){
        const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('message_id', m.id);
        try{
          const res = await fetch('index.php?action=' + (isPinned ? 'unpin_chat_message' : 'pin_chat_message'), {method:'POST', body:fd});
          const r = await res.json();
          if(r.ok){ toast(isPinned ? 'سنجاق برداشته شد' : 'پیام سنجاق شد'); await refreshPinnedBanner(); }
          else toast(r.message || 'خطا رخ داد');
        } catch(e){ toast('خطا در ارتباط با سرور'); }
      }
      else if(a==='delete-me'){
        if(!(await uiConfirm('این پیام فقط از دید خودت حذف بشه؟ (طرف مقابل همچنان می‌بینتش)', {danger:true, okText:'ادامه'}))) return;
        const fd = new FormData(); fd.append('csrf', csrf); fd.append('message_id', m.id); fd.append('mode', 'me');
        const res = await fetch('index.php?action=delete_message', {method:'POST', body:fd});
        const r = await res.json();
        if(r.ok){ document.querySelector(`[data-id="${m.id}"]`)?.remove(); messagesRendered = messagesRendered.filter(x=>x.id!==m.id); }
        else toast(r.message || 'حذف ناموفق بود');
      }
      else if(a==='delete-all'){
        if(!(await uiConfirm('این پیام برای همه‌ی اعضا حذف شود؟', {danger:true, okText:'ادامه'}))) return;
        const fd = new FormData(); fd.append('csrf', csrf); fd.append('message_id', m.id); fd.append('mode', 'everyone');
        const res = await fetch('index.php?action=delete_message', {method:'POST', body:fd});
        const r = await res.json();
        if(r.ok){ await fetchMessages(true); fetchChats(); } else toast(r.message || 'حذف ناموفق بود');
      }
    };
  });
}

function startReply(m){
  replyingTo = m;
  editingMessageId = null;
  const typeLabels = {image:'عکس', voice:'پیام صوتی', document:'سند', location:'لوکیشن', video:'ویدیو', poll:'نظرسنجی', sticker:(m.body||'🙂')+' استیکر', gif:'GIF'};
  $('#rpTitle').textContent = 'پاسخ به ' + (m.is_own ? 'شما' : m.sender_name);
  $('#rpSnippet').textContent = m.is_deleted ? 'پیام حذف‌شده' : (m.type==='text' ? (m.body||'') : (typeLabels[m.type]||''));
  $('#replyPreviewBar').classList.add('show');
  $('#msgInput').focus();
}
$('#cancelReplyBtn').addEventListener('click', ()=>{ replyingTo = null; $('#replyPreviewBar').classList.remove('show'); });

function startEdit(m){
  editingMessageId = m.id;
  replyingTo = null;
  $('#replyPreviewBar').classList.remove('show');
  const input = $('#msgInput');
  input.value = m.body || '';
  autoGrow(input);
  updateSendIcon();
  input.focus();
  toast('در حال ویرایش پیام — اینتر برای ذخیره');
}

async function toggleReaction(msgId, emoji){
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('message_id', msgId); fd.append('emoji', emoji);
  try{
    await fetch('index.php?action=toggle_reaction', {method:'POST', body:fd});
    await fetchMessages(true);
    const pill = messagesEl.querySelector(`.reaction-pill.mine[data-emoji="${CSS.escape(emoji)}"]`);
    if(pill){ pill.classList.add('pop'); setTimeout(()=> pill.classList.remove('pop'), 300); }
  } catch(e){ toast('خطا در ارتباط با سرور'); }
}

const QUICK_REACTIONS = ['👍','❤️','🔥','🥰','👏','😁','🤔','🤯','😢','🎉','😱','🙏'];
function openReactionBar(msgId, x, y){
  document.querySelectorAll('.emoji-react-bar,.emoji-react-full').forEach(b=>b.remove());
  const bar = document.createElement('div');
  bar.className = 'emoji-react-bar tg-react';
  const emojis = QUICK_REACTIONS;
  bar.innerHTML = '<div class="tgr-row">' + emojis.map((e,i)=>`<button type="button" style="--i:${i}">${e}</button>`).join('') + '</div><button type="button" class="react-more-btn" aria-label="بیشتر"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg></button>';
  document.body.appendChild(bar);
  const bw = Math.min(bar.offsetWidth || 300, window.innerWidth - 16);
  let left = Math.round(x - bw/2); left = Math.max(8, Math.min(window.innerWidth - bw - 8, left));
  bar.style.left = left + 'px'; bar.style.right = 'auto';
  bar.style.top = Math.max(10, y - 64) + 'px';
  bar.querySelectorAll('.tgr-row button').forEach((btn,i)=>{
    btn.addEventListener('click', ()=>{ toggleReaction(msgId, emojis[i]); bar.remove(); });
  });
  bar.querySelector('.react-more-btn').addEventListener('click', ()=>{ bar.remove(); openFullReactionPicker(msgId, x, y); });
  twemojify(bar);
  setTimeout(()=>{
    document.addEventListener('click', function closeIt(e){
      if(!bar.contains(e.target)){ bar.remove(); document.removeEventListener('click', closeIt); }
    });
  }, 60);
}

function openFullReactionPicker(msgId, x, y){
  document.querySelectorAll('.emoji-react-full').forEach(b=>b.remove());
  const grid = document.createElement('div');
  grid.className = 'emoji-react-full';
  grid.innerHTML = EMOJIS.map(e=>`<button type="button" data-emoji="${e}">${e}</button>`).join('');
  grid.style.top = Math.max(10, y - 190) + 'px';
  grid.style.right = 'auto'; grid.style.left = Math.max(8, Math.min(window.innerWidth - 308, x - 150)) + 'px';
  document.body.appendChild(grid);
  grid.querySelectorAll('button').forEach(btn=>{
    btn.addEventListener('click', ()=>{ toggleReaction(msgId, btn.dataset.emoji); grid.remove(); });
  });
  twemojify(grid);
  setTimeout(()=>{
    document.addEventListener('click', function closeIt(e){
      if(!grid.contains(e.target)){ grid.remove(); document.removeEventListener('click', closeIt); }
    });
  }, 60);
}

async function toggleStar(msgId){
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('message_id', msgId);
  try{
    const res = await fetch('index.php?action=toggle_star', {method:'POST', body:fd});
    const r = await res.json();
    toast(r.starred ? 'پیام نشان شد' : 'نشان پیام برداشته شد');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
}

function openLightbox(src){
  $('#lightboxVideo').pause();
  $('#lightboxVideo').removeAttribute('src');
  $('#lightboxVideo').style.display = 'none';
  $('#lightboxImg').style.display = '';
  $('#lightboxImg').src = src;
  $('#lightbox').classList.add('open');
}
function openVideoLightbox(src){
  $('#lightboxImg').style.display = 'none';
  $('#lightboxImg').src = '';
  $('#lightboxVideo').style.display = '';
  $('#lightboxVideo').src = src;
  $('#lightbox').classList.add('open');
  $('#lightboxVideo').play().catch(()=>{});
}
function closeLightbox(){
  $('#lightbox').classList.remove('open');
  $('#lightboxImg').src = '';
  $('#lightboxVideo').pause();
  $('#lightboxVideo').removeAttribute('src');
}
$('#lightboxClose').addEventListener('click', closeLightbox);
$('#lightbox').addEventListener('click', (e)=>{ if(e.target.id==='lightbox') closeLightbox(); });

let activeRoundPlayer = null;
function toggleInlineRoundPlayback(wrapEl, fileSrc){
  const existingVideo = wrapEl.querySelector('video');
  if(existingVideo){
    if(existingVideo.paused){ existingVideo.play().catch(()=>{}); wrapEl.classList.add('playing'); }
    else { existingVideo.pause(); wrapEl.classList.remove('playing'); }
    return;
  }
  if(activeRoundPlayer && activeRoundPlayer !== wrapEl){
    const prevVideo = activeRoundPlayer.querySelector('video');
    if(prevVideo) prevVideo.pause();
    activeRoundPlayer.classList.remove('playing');
  }
  activeRoundPlayer = wrapEl;

  const videoEl = document.createElement('video');
  videoEl.src = fileSrc;
  videoEl.playsInline = true;
  videoEl.autoplay = true;
  videoEl.addEventListener('click', (e)=>{ e.stopPropagation(); toggleInlineRoundPlayback(wrapEl, fileSrc); });
  videoEl.addEventListener('ended', ()=>{ wrapEl.classList.remove('playing'); });
  wrapEl.querySelector('.video-play-btn')?.remove();
  wrapEl.appendChild(videoEl);
  wrapEl.classList.add('playing');
  videoEl.play().catch(()=>{});
}

function toggleTyping(isTyping){
  if(isTyping && !typingRowEl){
    typingRowEl = document.createElement('div');
    typingRowEl.className = 'typing-row';
    typingRowEl.innerHTML = `<div class="typing-bubble"><span></span><span></span><span></span></div>`;
    messagesEl.appendChild(typingRowEl);
    messagesEl.scrollTop = messagesEl.scrollHeight;
  } else if(!isTyping && typingRowEl){
    typingRowEl.remove();
    typingRowEl = null;
  }
}

let hasMoreOlderMessages = false;
let loadingOlderMessages = false;
let unseenNewCount = 0;

function isNearBottom(){
  return (messagesEl.scrollHeight - messagesEl.scrollTop - messagesEl.clientHeight) < 150;
}
function showJumpToBottom(count){
  unseenNewCount = count;
  const badge = $('#jumpToBottomBadge');
  if(count > 0){ badge.textContent = toFa(String(count)); badge.classList.add('show'); }
  else badge.classList.remove('show');
  $('#jumpToBottomBtn').classList.add('show');
}
function hideJumpToBottom(){
  unseenNewCount = 0;
  $('#jumpToBottomBtn').classList.remove('show');
  $('#jumpToBottomBadge').classList.remove('show');
}
let jumpingToBottom = false;
$('#jumpToBottomBtn').addEventListener('click', ()=>{
  jumpingToBottom = true;
  const far = messagesEl.scrollHeight - messagesEl.scrollTop - messagesEl.clientHeight > messagesEl.clientHeight * 3;
  if(far) messagesEl.scrollTop = messagesEl.scrollHeight;
  else messagesEl.scrollTo({top: messagesEl.scrollHeight, behavior:'smooth'});
  hideJumpToBottom();
  setTimeout(()=>{ messagesEl.scrollTop = messagesEl.scrollHeight; }, far ? 60 : 420);
  setTimeout(()=>{ messagesEl.scrollTop = messagesEl.scrollHeight; jumpingToBottom = false; }, far ? 250 : 700);
});

async function fetchMessages(fullLoad){
  if(!activeChatId) return;
  const params = new URLSearchParams({conversation_id: activeChatId, after_id: fullLoad?0:msgAfterId});
  try{
    const res = await fetch('index.php?action=get_messages&' + params.toString());
    const r = await res.json();
    if(!r.ok){ if(fullLoad) revealMessages(); return; }
    const e2eCid = activeChatId;
    await e2eLoadConv(e2eCid); await e2eDecryptList(r.messages, e2eCid);
    if(activeChatId !== e2eCid) return;
    if(fullLoad){ messagesEl.innerHTML=''; messagesRendered=[]; typingRowEl=null; hasMoreOlderMessages = !!r.has_more_older; hideJumpToBottom(); }
    if(fullLoad && e2eState[e2eCid] && e2eState[e2eCid].enabled) messagesEl.appendChild(e2eNote());
    const wasNearBottom = fullLoad || isNearBottom();
    let lastDate = messagesRendered.length ? dateKey(messagesRendered[messagesRendered.length-1].created_at) : null;
    let appended = false;
    let newOwnOrOthersCount = 0;
    for(const m of r.messages){
      const dk = dateKey(m.created_at);
      if(dk !== lastDate){ messagesEl.appendChild(renderDateSep(m.created_at)); lastDate = dk; }
      messagesEl.appendChild(renderBubble(m));
      messagesRendered.push(m);
      if(m.id > msgAfterId) msgAfterId = m.id;
      appended = true;
      if(!m.is_own) newOwnOrOthersCount++;
    }
    toggleTyping(r.typing);
    if(fullLoad && openAnchor){
      const oa = openAnchor; openAnchor = null;
      let target = null, label = null;
      if(oa.unread > 0){
        if(r.first_unread_id){
          target = r.first_unread_id;
          let g = 0;
          while(!messagesEl.querySelector('[data-id="' + target + '"]') && hasMoreOlderMessages && g < 15 && activeChatId === e2eCid){ await loadOlderMessages(); g++; }
          if(activeChatId !== e2eCid) return;
          if(!messagesEl.querySelector('[data-id="' + target + '"]')) target = null;
        }
        if(!target){
          let cnt = 0;
          for(let k = r.messages.length - 1; k >= 0; k--){ if(!r.messages[k].is_own){ cnt++; if(cnt === oa.unread){ target = r.messages[k].id; break; } } }
          if(!target){ const first = r.messages.find(m => !m.is_own); if(first) target = first.id; }
        }
        label = 'unread';
      }
      const tEl = target ? messagesEl.querySelector('[data-id="' + target + '"]') : null;
      if(tEl){
        openingPosition = true;
        let anchorEl = tEl;
        if(label === 'unread' && !messagesEl.querySelector('.unread-sep')){
          const sep = document.createElement('div'); sep.className = 'unread-sep'; sep.textContent = 'پیام‌های خوانده‌نشده';
          tEl.parentNode.insertBefore(sep, tEl);
          anchorEl = sep;
        }
        const go = ()=>{ try{ anchorEl.scrollIntoView({block:'start'}); messagesEl.scrollTop = Math.max(0, messagesEl.scrollTop - 12); }catch(_){} };
        let userMoved2 = false; const mv2 = ()=>{ userMoved2 = true; };
        messagesEl.addEventListener('wheel', mv2, {once:true, passive:true}); messagesEl.addEventListener('touchstart', mv2, {once:true, passive:true});
        const goSafe = ()=>{ if(!userMoved2 && activeChatId === e2eCid) go(); };
        settleAndReveal(go); setTimeout(goSafe, 420); setTimeout(goSafe, 900); setTimeout(goSafe, 1500);
        const unreadN = label === 'unread' ? oa.unread : 0;
        showJumpToBottom(unreadN);
        setTimeout(()=>{ if(!isNearBottom()) showJumpToBottom(unreadN); openingPosition = false; }, 1700);
      } else {
        openingPosition = true; hideJumpToBottom();
        let userMoved = false; const mv = ()=>{ userMoved = true; };
        messagesEl.addEventListener('wheel', mv, {once:true, passive:true}); messagesEl.addEventListener('touchstart', mv, {once:true, passive:true});
        const goBottom = ()=>{ if(userMoved || activeChatId !== e2eCid) return; try{ const rows = messagesEl.querySelectorAll('.msg-row'); if(rows.length) rows[rows.length-1].scrollIntoView({block:'end'}); messagesEl.scrollTop = messagesEl.scrollHeight; }catch(_){} };
        settleAndReveal(goBottom); setTimeout(goBottom, 420); setTimeout(()=>{ goBottom(); openingPosition = false; hideJumpToBottom(); }, 900);
      }
    } else if(appended || fullLoad){
      if(wasNearBottom){ messagesEl.scrollTop = messagesEl.scrollHeight; hideJumpToBottom(); }
      else if(newOwnOrOthersCount > 0){ showJumpToBottom(unseenNewCount + newOwnOrOthersCount); }
    }
    markChannelMessagesSeen(r.messages);
    if(fullLoad && !window.__settling) requestAnimationFrame(()=>requestAnimationFrame(()=>{ if(!window.__settling) revealMessages(); }));
  } catch(e){ revealMessages();  }
}

async function loadOlderMessages(){
  if(!activeChatId || loadingOlderMessages || jumpingToBottom || !hasMoreOlderMessages || !messagesRendered.length) return;
  loadingOlderMessages = true;
  const oldestId = messagesRendered[0].id;
  const prevScrollHeight = messagesEl.scrollHeight;
  const prevScrollTop = messagesEl.scrollTop;
  let indicator = messagesEl.querySelector('.older-loading-indicator');
  if(!indicator){
    indicator = document.createElement('div');
    indicator.className = 'older-loading-indicator';
    indicator.textContent = 'در حال بارگذاری پیام‌های قدیمی‌تر...';
    messagesEl.prepend(indicator);
  }
  try{
    const params = new URLSearchParams({conversation_id: activeChatId, before_id: oldestId});
    const res = await fetch('index.php?action=get_messages&' + params.toString());
    const r = await res.json();
    indicator.remove();
    if(!r.ok) return;
    hasMoreOlderMessages = !!r.has_more_older;
    if(!r.messages.length) return;
    await e2eLoadConv(activeChatId); await e2eDecryptList(r.messages, activeChatId);

    const frag = document.createDocumentFragment();
    let lastDate = null;
    r.messages.forEach((m, i)=>{
      const dk = dateKey(m.created_at);
      if(dk !== lastDate){ frag.appendChild(renderDateSep(m.created_at)); lastDate = dk; }
      frag.appendChild(renderBubble(m));
    });
    const firstExistingDateKey = messagesRendered.length ? dateKey(messagesRendered[0].created_at) : null;
    if(lastDate === firstExistingDateKey){
      const firstSep = messagesEl.querySelector('.date-sep');
      if(firstSep) firstSep.remove();
    }
    messagesRendered = [...r.messages, ...messagesRendered];
    messagesEl.prepend(frag);
    messagesEl.scrollTop = messagesEl.scrollHeight - prevScrollHeight + prevScrollTop;
  } catch(e){ indicator.remove(); }
  finally{ loadingOlderMessages = false; }
}
const posKey = (cid)=> 'pmpos_' + (typeof ME !== 'undefined' && ME.id || '') + '_' + cid;
let posTimer = null;
function savePosition(){
  if(!activeChatId || openingPosition) return;
  try{
    if(isNearBottom()){ localStorage.removeItem(posKey(activeChatId)); return; }
    const box = messagesEl.getBoundingClientRect();
    const rows = messagesEl.querySelectorAll('.msg-row[data-id]');
    for(const r of rows){ if(r.getBoundingClientRect().bottom > box.top + 8){ localStorage.setItem(posKey(activeChatId), String(r.dataset.id)); break; } }
  }catch(_){}
}
let openingPosition = false;
messagesEl.addEventListener('scroll', ()=>{
  clearTimeout(posTimer); posTimer = setTimeout(savePosition, 350);
  if(messagesEl.scrollTop < 120 && !openingPosition) loadOlderMessages();
  const fromBottom = messagesEl.scrollHeight - messagesEl.scrollTop - messagesEl.clientHeight;
  if(fromBottom < 150) hideJumpToBottom();
  else if(fromBottom > 200 && !$('#jumpToBottomBtn').classList.contains('show')) showJumpToBottom(unseenNewCount);
});

async function markChannelMessagesSeen(messages){
  const chat = currentChat();
  if(!chat || !chat.is_channel || !messages || !messages.length) return;
  const ids = messages.filter(m => !m.is_own).map(m => m.id);
  if(!ids.length) return;
  const fd = new FormData();
  fd.append('csrf', csrf);
  fd.append('conversation_id', activeChatId);
  ids.forEach(id => fd.append('message_ids[]', id));
  try{
    const res = await fetch('index.php?action=mark_channel_messages_seen', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok && r.marked > 0 && Array.isArray(r.newly_seen)){
      r.newly_seen.forEach(id=>{
        const wrap = messagesEl.querySelector(`.msg-view-count[data-msg-id="${id}"]`);
        if(!wrap) return;
        const next = parseInt(wrap.dataset.views || '0', 10) + 1;
        wrap.dataset.views = next;
        wrap.querySelector('.mvc-num').textContent = toFa(String(next));
      });
    }
  } catch(e){  }
}

function appendMessage(m){
  const dk = dateKey(m.created_at);
  const lastDate = messagesRendered.length ? dateKey(messagesRendered[messagesRendered.length-1].created_at) : null;
  if(dk !== lastDate) messagesEl.appendChild(renderDateSep(m.created_at));
  messagesEl.appendChild(renderBubble(m));
  messagesRendered.push(m);
  if(m.id > msgAfterId) msgAfterId = m.id;
  messagesEl.scrollTop = messagesEl.scrollHeight;
}

function albumize(){
  let host = null, gid = null, hostGrid = null;
  for(const el of Array.from(messagesEl.children)){
    const isRow = el.classList && el.classList.contains('msg-row') && el.dataset.group;
    if(!isRow){ host = null; gid = null; hostGrid = null; continue; }
    if(el.classList.contains('album-child')) continue;
    if(host && el.dataset.group === gid && el.dataset.sender === host.dataset.sender){
      const hb = host.querySelector('.bubble.image-wrap');
      const cimg = el.querySelector('img.msg-img, .img-placeholder');
      if(!hb || !cimg){ host = el; gid = el.dataset.group; hostGrid = null; continue; }
      if(!hostGrid){
        const first = hb.querySelector('img.msg-img, .img-placeholder');
        if(!first){ host = el; gid = el.dataset.group; continue; }
        hostGrid = document.createElement('div'); hostGrid.className = 'album-grid';
        first.parentNode.insertBefore(hostGrid, first); hostGrid.appendChild(first);
        host.classList.add('album-host');
      }
      hostGrid.appendChild(cimg);
      const ccap = el.querySelector('.b-caption');
      if(ccap && !hb.querySelector('.b-caption')){ hostGrid.insertAdjacentElement('afterend', ccap); }
      el.classList.add('album-child');
      hostGrid.dataset.n = String(Math.min(hostGrid.children.length, 10));
    } else {
      host = el; gid = el.dataset.group; hostGrid = el.querySelector('.album-grid');
    }
  }
}
new MutationObserver(albumize).observe(messagesEl, {childList:true});

const e2eState = {};
let e2eKeyPairP = null;
function e2eIdb(){ return new Promise((res,rej)=>{ const rq = indexedDB.open('payam_e2e_'+ME.id, 1); rq.onupgradeneeded = ()=> rq.result.createObjectStore('k'); rq.onsuccess = ()=> res(rq.result); rq.onerror = ()=> rej(rq.error); }); }
function e2eGetKeyPair(){
  if(e2eKeyPairP) return e2eKeyPairP;
  e2eKeyPairP = (async()=>{
    if(!window.E2E || !window.crypto || !crypto.subtle || !window.indexedDB) return null;
    const db = await e2eIdb();
    let kp = await new Promise(r=>{ const q = db.transaction('k').objectStore('k').get('kp'); q.onsuccess = ()=> r(q.result || null); q.onerror = ()=> r(null); });
    if(!kp){
      kp = await E2E.generateKeyPair();
      await new Promise((res,rej)=>{ const t = db.transaction('k','readwrite'); t.objectStore('k').put(kp,'kp'); t.oncomplete = res; t.onerror = ()=> rej(t.error); });
    }
    return kp;
  })().catch(()=>null);
  return e2eKeyPairP;
}
const e2eShort = (fp)=> fp.slice(0,4)+'-'+fp.slice(4,8);
function e2eTrustKey(convId){ return 'e2e_trust_' + ME.id + '_' + convId; }
async function e2eLoadConv(convId, force){
  if(!force && e2eState[convId]) return e2eState[convId];
  const st = {supported:false, enabled:false};
  try{
    const r = await (await fetch('index.php?action=e2e_status&conversation_id=' + convId)).json();
    if(r.ok && r.supported){
      st.supported = true;
      const kp = await e2eGetKeyPair();
      if(kp){
        const myJwk = await E2E.exportPublic(kp.publicKey);
        st.myFp = await E2E.fingerprint(myJwk);
        let mine = r.my_devices || [];
        if(!mine.some(d => d.fp === st.myFp)){
          const fd = new FormData(); fd.append('csrf', csrf); fd.append('jwk', JSON.stringify(myJwk));
          try{
            const pr = await (await fetch('index.php?action=e2e_publish_key', {method:'POST', body:fd})).json();
            if(pr.ok) mine = mine.concat([{fp: st.myFp, jwk: myJwk}]); else if(pr.message) toast(pr.message);
          }catch(_){}
        }
        st.myPriv = kp.privateKey; st.myDevices = mine; st.peerDevices = r.peer_devices || [];
        st.known = {}; [...st.myDevices, ...st.peerDevices].forEach(d => { st.known[d.fp] = d.jwk; });
        st.recipients = [...st.myDevices, ...st.peerDevices].map(d => ({fp: d.fp, jwk: d.jwk}));
        if(st.myDevices.length && st.peerDevices.length) st.safety = await E2E.safetyNumberSet(st.myDevices.map(d=>d.jwk), st.peerDevices.map(d=>d.jwk));
        if(r.e2e){
          st.enabled = true;
          const allFps = Object.keys(st.known); let trusted = null;
          try{ trusted = JSON.parse(localStorage.getItem(e2eTrustKey(convId)) || 'null'); }catch(_){}
          if(!Array.isArray(trusted)){ try{ localStorage.setItem(e2eTrustKey(convId), JSON.stringify(allFps)); }catch(_){} trusted = allFps; }
          st.newFps = allFps.filter(f => !trusted.includes(f));
          st.keyChanged = st.newFps.length > 0;
        }
      }
    }
  }catch(_){}
  e2eState[convId] = st;
  return st;
}
async function e2eDecryptList(list, convId){
  if(!window.E2E) return;
  const st = e2eState[convId];
  for(const m of list){
    if(m.type !== 'text' || !E2E.isEncryptedAny(m.body)) continue;
    let failMsg = '🔒 پیام رمزشده (روی این دستگاه قابل خواندن نیست)';
    if(st && st.myPriv){
      try{
        if(m.body.startsWith('e2e2:')){ m.body = await E2E.decryptMulti(st.myPriv, st.myFp, convId, m.body, st.known); m.e2e = 1; continue; }
        let done = false;
        for(const d of st.peerDevices){ try{ const k = await E2E.deriveConvKey(st.myPriv, d.jwk, convId); m.body = await E2E.decryptText(k, convId, m.body); m.e2e = 1; done = true; break; }catch(_){} }
        if(done) continue;
      }catch(e){
        if(e && e.message === 'no_wrap') failMsg = '🔒 این پیام قبل از افزودن این دستگاه فرستاده شده و قابل خواندن نیست';
      }
    }
    m.body = failMsg; m.e2e_fail = 1;
  }
}
function e2eNote(){
  const d = document.createElement('div');
  d.className = 'date-sep';
  d.textContent = '🔒 چت محرمانه: پیام‌ها فقط روی دستگاه‌های شما و طرف مقابل خوانده می‌شوند. فقط متن پشتیبانی می‌شود.';
  return d;
}
async function openSecretModal(){
  if(!activeChatId) return;
  const cid = activeChatId;
  const st = await e2eLoadConv(cid, true);
  if(!st.supported){ toast('چت محرمانه فقط برای گفتگوی خصوصی دو نفره (نه ربات) است'); return; }
  const ov = document.createElement('div'); ov.className = 'card-modal-ov';
  const close = ()=> ov.remove();
  ov.addEventListener('click', (e)=>{ if(e.target === ov) close(); });
  const box = document.createElement('div'); box.className = 'card-modal';
  const h = document.createElement('h3'); h.style.margin = '0 0 8px'; h.textContent = '🔒 چت محرمانه';
  const p = document.createElement('p'); p.style.cssText = 'font-size:13.5px;line-height:1.8;margin:6px 0';
  box.append(h, p);
  const btns = document.createElement('div'); btns.style.cssText = 'display:flex;gap:8px;margin-top:12px;flex-wrap:wrap';
  const mk = (t, cls, fn)=>{ const b = document.createElement('button'); b.type = 'button'; b.textContent = t; if(cls) b.className = cls; b.onclick = fn; btns.appendChild(b); return b; };
  const warn = (t)=>{ const w = document.createElement('p'); w.style.cssText = 'color:#e74c3c;font-size:13px'; w.textContent = t; box.appendChild(w); };
  if(!st.enabled){
    p.textContent = 'با فعال‌سازی، پیام‌های متنی این گفتگو روی دستگاه شما رمز می‌شوند و فقط روی دستگاه‌های شما و طرف مقابل باز می‌شوند. این کار برگشت‌پذیر نیست و فقط متن ارسال می‌شود (بدون عکس، فایل و استیکر). دستگاه‌ای که بعداً اضافه شود پیام‌های قبلی را نمی‌خواند، و اگر داده‌های مرورگر پاک شود پیام‌های رمزشدهٔ قدیمی برای همیشه خوانده نمی‌شوند.';
    if(!st.peerDevices || !st.peerDevices.length){ const w = document.createElement('p'); w.style.color = '#e67e22'; w.textContent = 'طرف مقابل هنوز کلید رمزنگاری ندارد؛ باید یک‌بار برنامه را باز کند.'; box.appendChild(w); }
    else mk('فعال‌سازی چت محرمانه', 'cm-btn', async ()=>{
      const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', cid);
      try{
        const r = await (await fetch('index.php?action=e2e_enable', {method:'POST', body:fd})).json();
        if(!r.ok){ toast(r.message || 'فعال نشد'); return; }
      }catch(_){ toast('خطا در ارتباط با سرور'); return; }
      close(); await e2eLoadConv(cid, true); if(activeChatId === cid) await fetchMessages(true); toast('چت محرمانه فعال شد');
    });
  } else {
    p.textContent = 'برای اطمینان از اینکه کسی بین شما قرار نگرفته، این شمارهٔ امنیتی را از راه دیگری (تماس تلفنی یا حضوری) با طرف مقابل مقایسه کنید. باید دقیقاً یکسان باشد.';
    const num = document.createElement('div'); num.dir = 'ltr'; num.style.cssText = 'font-size:20px;letter-spacing:1px;text-align:center;padding:12px;border:1px dashed currentColor;border-radius:10px;margin:8px 0;user-select:all';
    num.textContent = st.safety || '—'; box.appendChild(num);
    if(st.keyChanged){
      const names = (st.newFps||[]).map(f => (st.myDevices.some(d=>d.fp===f) ? 'دستگاه شما ' : 'دستگاه طرف مقابل ') + e2eShort(f)).join('، ');
      warn('⚠️ دستگاه جدیدی اضافه شده است: ' + names + '. اگر خودتان یا طرف مقابل این دستگاه را اضافه نکرده‌اید، کسی ممکن است در میان باشد. تا تأیید نکنید پیام ارسال نمی‌شود.');
      mk('شمارهٔ جدید را تأیید کردم', 'cm-btn', ()=>{ try{ localStorage.setItem(e2eTrustKey(cid), JSON.stringify(Object.keys(st.known))); }catch(_){} st.keyChanged = false; st.newFps = []; close(); toast('دستگاه‌ها تأیید شد'); });
    }
    const dl = document.createElement('div'); dl.style.cssText = 'margin-top:10px;font-size:13px';
    const dt = document.createElement('b'); dt.textContent = 'دستگاه‌های شما'; dl.appendChild(dt);
    (st.myDevices||[]).forEach(d=>{
      const row = document.createElement('div'); row.className = 'cm-row';
      const nm = document.createElement('span'); nm.style.flex = '1'; nm.dir = 'ltr'; nm.style.textAlign = 'right'; nm.textContent = e2eShort(d.fp) + (d.fp === st.myFp ? '  (این دستگاه)' : '');
      row.appendChild(nm);
      if(d.fp !== st.myFp){
        const rb = document.createElement('button'); rb.type = 'button'; rb.textContent = 'حذف';
        rb.onclick = async ()=>{ if(!(await uiConfirm('این دستگاه از دریافت پیام‌های جدید محروم شود؟'))) return; const fd = new FormData(); fd.append('csrf', csrf); fd.append('fingerprint', d.fp); await fetch('index.php?action=e2e_revoke_device', {method:'POST', body:fd}); close(); await e2eLoadConv(cid, true); toast('دستگاه حذف شد'); };
        row.appendChild(rb);
      }
      dl.appendChild(row);
    });
    const pc = document.createElement('div'); pc.style.cssText = 'opacity:.7;margin-top:6px'; pc.textContent = 'دستگاه‌های طرف مقابل: ' + (st.peerDevices||[]).length; dl.appendChild(pc);
    box.appendChild(dl);
  }
  mk('بستن', '', close);
  box.appendChild(btns); ov.appendChild(box); document.body.appendChild(ov);
}

async function sendText(){
  const input = $('#msgInput');
  const text = input.value.trim();
  if(!text || !activeChatId) return;
  let sendBody = text;
  const es = e2eState[activeChatId];
  if(es && es.enabled){
    if(!es.myPriv || !es.recipients || !es.recipients.length){ toast('کلید رمزنگاری آماده نیست؛ دوباره تلاش کنید'); return; }
    if(es.keyChanged){ toast('دستگاه جدیدی اضافه شده؛ شمارهٔ امنیتی را در «چت محرمانه» تأیید کنید'); return; }
    if(!navigator.onLine){ toast('برای چت محرمانه اتصال به اینترنت لازم است'); return; }
    try{ sendBody = await E2E.encryptMulti(es.myPriv, es.myFp, activeChatId, text, es.recipients); }catch(_){ toast('رمزنگاری ناموفق بود'); return; }
  }
  delete messageDrafts[activeChatId]; saveDraftsToStorage();

  if(editingMessageId){
    const msgId = editingMessageId;
    editingMessageId = null;
    input.value = ''; autoGrow(input); updateSendIcon();
    const fd = new FormData(); fd.append('csrf', csrf); fd.append('message_id', msgId); fd.append('body', sendBody);
    try{
      const res = await fetch('index.php?action=edit_message', {method:'POST', body:fd});
      const r = await res.json();
      if(!r.ok){ toast(r.message || 'ویرایش ناموفق بود'); return; }
      await fetchMessages(true);
      fetchChats();
    } catch(e){ toast('خطا در ارتباط با سرور'); }
    return;
  }

  input.value = ''; autoGrow(input); updateSendIcon();
  const replyId = replyingTo ? replyingTo.id : null;
  if(replyingTo){ replyingTo = null; $('#replyPreviewBar').classList.remove('show'); }

  if(!navigator.onLine){
    queueOutboxMessage(activeChatId, text, replyId);
    return;
  }

  const fd = new FormData();
  fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('type','text'); fd.append('body', sendBody);
  if(replyId) fd.append('reply_to_id', replyId);
  try{
    const res = await fetch('index.php?action=send_message', {method:'POST', body:fd});
    const r = await res.json();
    if(!r.ok){
      if(!input.value.trim()){ input.value = text; autoGrow(input); updateSendIcon(); }
      toast(r.message || (res.status === 401 ? 'نشست شما منقضی شده است؛ متن شما در کادر مانده' : 'ارسال ناموفق بود'));
      return;
    }
    if(es && es.enabled){ r.message.body = text; r.message.e2e = 1; }
    appendMessage(r.message);
    fetchChats();
  } catch(e){
    queueOutboxMessage(activeChatId, text, replyId);
  }
}

let pendingOutbox = [];
try{ pendingOutbox = JSON.parse(localStorage.getItem('outbox_v1') || '[]'); } catch(e){ pendingOutbox = []; }
pendingOutbox.forEach(p=>{ if(p.uid === undefined) p.uid = ME.id; });
const myOutbox = ()=> pendingOutbox.filter(p => p.uid === ME.id);
function saveOutbox(){ try{ localStorage.setItem('outbox_v1', JSON.stringify(pendingOutbox)); } catch(e){} }
function queueOutboxMessage(convId, text, replyToId){
  const item = { tempId: 'pending_' + Date.now() + '_' + Math.random().toString(36).slice(2), uid: ME.id, convId, text, replyToId, createdAt: Date.now() };
  pendingOutbox.push(item);
  saveOutbox();
  if(convId === activeChatId) renderPendingBubble(item);
  toast('اتصال اینترنت برقرار نیست؛ پیام پس از وصل‌شدن ارسال می‌شود');
  updateOutboxBadge();
}
function renderPendingBubble(item){
  const row = document.createElement('div');
  row.className = 'msg-row own';
  row.dataset.tempId = item.tempId;
  row.innerHTML = `<div class="bubble" style="opacity:.65"><span class="b-text">${escapeHtml(item.text)}</span><span class="meta"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:13px;height:13px"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg></span></div>`;
  messagesEl.appendChild(row);
  messagesEl.scrollTop = messagesEl.scrollHeight;
}
function updateOutboxBadge(){
  const el = $('#outboxBadge');
  if(!el) return;
  if(myOutbox().length){
    el.style.display = 'flex';
    $('#outboxBadgeText').textContent = toFa(String(myOutbox().length)) + ' پیام در انتظار اتصال اینترنت';
  } else {
    el.style.display = 'none';
  }
}
async function flushOutbox(){
  if(!myOutbox().length || !navigator.onLine) return;
  const queue = myOutbox();
  for(const item of queue){
    const fd = new FormData();
    fd.append('csrf', csrf); fd.append('conversation_id', item.convId); fd.append('type','text'); fd.append('body', item.text);
    if(item.replyToId) fd.append('reply_to_id', item.replyToId);
    try{
      const res = await fetch('index.php?action=send_message', {method:'POST', body:fd});
      if(res.status === 401) break;
      const r = await res.json();
      pendingOutbox = pendingOutbox.filter(p => p.tempId !== item.tempId);
      saveOutbox();
      const row = messagesEl.querySelector(`[data-temp-id="${item.tempId}"]`);
      if(row) row.remove();
      if(r.ok && item.convId === activeChatId) appendMessage(r.message);
      fetchChats();
    } catch(e){
      break;
    }
  }
  updateOutboxBadge();
}
window.addEventListener('online', flushOutbox);
document.addEventListener('visibilitychange', ()=>{ if(!document.hidden) flushOutbox(); });
setInterval(flushOutbox, 20000);
updateOutboxBadge();
if(myOutbox().length) setTimeout(flushOutbox, 1500);

function compressImage(file, maxDim, quality){
  maxDim = maxDim || 1600; quality = quality || 0.82;
  return new Promise((resolve)=>{
    if(!file.type.startsWith('image/') || file.type === 'image/gif'){ resolve(file); return; }
    const img = new Image();
    const url = URL.createObjectURL(file);
    img.onload = () => {
      let { width, height } = img;
      if(width > maxDim || height > maxDim){
        const ratio = Math.min(maxDim/width, maxDim/height);
        width = Math.round(width*ratio); height = Math.round(height*ratio);
      }
      const canvas = document.createElement('canvas');
      canvas.width = width; canvas.height = height;
      const ctx = canvas.getContext('2d');
      ctx.drawImage(img, 0, 0, width, height);
      canvas.toBlob((blob)=>{
        URL.revokeObjectURL(url);
        if(!blob || blob.size >= file.size){ resolve(file); return; }
        resolve(new File([blob], file.name.replace(/\.\w+$/, '.jpg'), {type:'image/jpeg'}));
      }, 'image/jpeg', quality);
    };
    img.onerror = () => { URL.revokeObjectURL(url); resolve(file); };
    img.src = url;
  });
}

const CHUNK_SIZE = 1024 * 1024;
async function attachFileMaybeChunked(fd, file, onProgress){
  if(file.size <= 1.5 * CHUNK_SIZE){ fd.append('file', file, file.name); return; }
  const uid = Array.from(crypto.getRandomValues(new Uint8Array(12))).map(b=> b.toString(16).padStart(2,'0')).join('');
  const total = Math.ceil(file.size / CHUNK_SIZE);
  for(let i = 0; i < total; i++){
    const part = file.slice(i * CHUNK_SIZE, (i + 1) * CHUNK_SIZE);
    let ok = false;
    for(let attempt = 0; attempt < 5 && !ok; attempt++){
      try{
        const f = new FormData();
        f.append('csrf', csrf); f.append('upload_id', uid); f.append('index', String(i)); f.append('total', String(total)); f.append('chunk', part, 'p.bin');
        const r = await uploadWithProgress('index.php?action=upload_chunk', f, null);
        if(r.ok){ ok = true; break; }
        if(r.message && attempt >= 1) throw new Error(r.message);
      } catch(err){
        if(attempt === 4) throw err;
      }
      await new Promise(res=> setTimeout(res, 1000 * (attempt + 1)));
    }
    if(onProgress) onProgress((i + 1) / total);
  }
  fd.append('chunk_upload_id', uid); fd.append('chunk_total', String(total)); fd.append('chunk_name', file.name || 'file');
}

let currentUploadXhr = null;
function uploadWithProgress(url, formData, onProgress){
  return new Promise((resolve, reject)=>{
    const xhr = new XMLHttpRequest();
    currentUploadXhr = xhr;
    xhr.open('POST', url);
    xhr.onabort = () => reject(new Error('cancelled'));
    xhr.upload.onprogress = (e)=>{ if(e.lengthComputable && onProgress) onProgress(e.loaded/e.total); };
    xhr.onload = () => {
      try{ resolve(JSON.parse(xhr.responseText)); }
      catch(e){ const er = new Error('bad_response'); er.status = xhr.status; reject(er); }
    };
    xhr.onerror = () => reject(new Error('network'));
    xhr.ontimeout = () => reject(new Error('network'));
    xhr.send(formData);
  });
}

function uploadErrorMessage(e){
  const st = e && e.status;
  if(st === 413) return 'حجم فایل از حد مجاز سرور بیشتر است';
  if(st === 401 || st === 403) return 'نشست شما منقضی شده؛ صفحه را دوباره باز کنید';
  if(st) return 'سرور خطا داد (کد ' + st + ')؛ دوباره تلاش کنید';
  if(e && e.message === 'cancelled') return 'ارسال لغو شد';
  if(e && e.message === 'network') return 'ارتباط با سرور برقرار نشد؛ اینترنت را بررسی کنید';
  return 'ارسال ناموفق بود: ' + ((e && e.message) || 'خطای ناشناخته');
}
let pendingUpload = null;
const PEND_C = 2 * Math.PI * 21;
function fmtMB(n){ return toFa((n / 1048576).toFixed(1)); }
function showUploadProgress(file, name){
  hideUploadProgress();
  const kind = file && file.type && file.type.startsWith('image/') ? 'image' : (file && file.type && file.type.startsWith('video/') ? 'video' : 'doc');
  const row = document.createElement('div');
  row.className = 'msg-row out pending-upload';
  let media = '';
  let url = null;
  if(kind === 'image'){ url = URL.createObjectURL(file); media = `<img class="pend-img" src="${url}" alt="">`; }
  else if(kind === 'video'){ url = URL.createObjectURL(file); media = `<video class="pend-img" src="${url}#t=0.1" muted playsinline preload="metadata"></video>`; }
  else media = '';
  const sizeTxt = file && file.size ? fmtMB(file.size) + ' مگابایت' : '';
  const ringHtml = `<button type="button" class="pend-ring" aria-label="لغو ارسال"><svg viewBox="0 0 48 48"><circle class="pr-bg" cx="24" cy="24" r="21"/><circle class="pr-fg" cx="24" cy="24" r="21" stroke-dasharray="${PEND_C.toFixed(1)}" stroke-dashoffset="${(PEND_C * 0.92).toFixed(1)}"/><path class="pr-x" d="M17 17l14 14M31 17L17 31"/></svg></button>`;
  if(kind === 'doc'){
    row.innerHTML = `<div class="bubble pend pend-docbubble">
      <div class="pend-docrow">${ringHtml}<div class="pend-docinfo"><b dir="auto">${escapeHtml(name || (file && file.name) || 'فایل')}</b><div class="pend-sub"><span class="pend-pct">۰٪</span> · <span class="pend-size">${sizeTxt}</span></div></div></div>
    </div>`;
  } else {
    row.innerHTML = `<div class="bubble image-wrap pend ${kind}">
      <div class="pend-media">${media}${ringHtml}</div>
      <div class="pend-sub"><span class="pend-pct">۰٪</span> · <span class="pend-size">${sizeTxt}</span></div>
    </div>`;
  }
  row.querySelector('.pend-ring').onclick = ()=>{ try{ if(currentUploadXhr) currentUploadXhr.abort(); }catch(_){} };
  messagesEl.appendChild(row);
  const goBottom = ()=>{ messagesEl.scrollTop = messagesEl.scrollHeight; };
  goBottom();
  const pm = row.querySelector('.pend-img');
  if(pm){ pm.addEventListener('load', goBottom); pm.addEventListener('loadeddata', goBottom); pm.addEventListener('loadedmetadata', goBottom); }
  pendingUpload = { row, url, size: (file && file.size) || 0 };
}
function updateUploadProgress(ratio){
  if(!pendingUpload) return;
  const pct = Math.max(0, Math.min(100, Math.round(ratio * 100)));
  const fg = pendingUpload.row.querySelector('.pr-fg');
  if(fg) fg.style.strokeDashoffset = (PEND_C * (1 - Math.max(0.08, ratio))).toFixed(1);
  const p = pendingUpload.row.querySelector('.pend-pct'); if(p) p.textContent = toFa(String(pct)) + '٪';
  if(pendingUpload.size){
    const z = pendingUpload.row.querySelector('.pend-size');
    if(z) z.textContent = fmtMB(pendingUpload.size * Math.min(1, ratio)) + ' از ' + fmtMB(pendingUpload.size) + ' مگابایت';
  }
}
function hideUploadProgress(){
  if(pendingUpload){
    const u = pendingUpload; pendingUpload = null;
    u.row.remove();
    if(u.url) setTimeout(()=>{ try{ URL.revokeObjectURL(u.url); }catch(_){} }, 1500);
  }
  const bar = $('#uploadProgressBar'); if(bar) bar.style.display = 'none';
}

async function sendFileMessage(type, file, opts){
  opts = opts || {};
  if(!activeChatId) return false;
  showUploadProgress(file, file.name);
  try{
    if(type==='image'){ file = await compressImage(file); }

    const fd = new FormData();
    fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('type', type);
    await attachFileMaybeChunked(fd, file, updateUploadProgress);
    if(type==='voice' && opts.duration) fd.append('duration', String(opts.duration));
    if(type==='image'){
      if(opts.caption !== undefined){
        if(opts.caption) fd.append('body', opts.caption);
      } else {
        const cap = $('#msgInput').value.trim();
        if(cap){ fd.append('body', cap); $('#msgInput').value=''; autoGrow($('#msgInput')); updateSendIcon(); }
      }
      if(opts.groupId) fd.append('group_id', opts.groupId);
    }
    if(replyingTo){ fd.append('reply_to_id', replyingTo.id); replyingTo = null; $('#replyPreviewBar').classList.remove('show'); }

    let r = null, lastFrac = 0;
    for(let attempt = 0; attempt < 3; attempt++){
      try{
        r = await uploadWithProgress('index.php?action=send_message', fd, (f)=>{ lastFrac = f; updateUploadProgress(f); });
        break;
      } catch(err){
        if(err.message !== 'network' || lastFrac >= 0.999 || attempt === 2) throw err;
        toast('اتصال قطع شد؛ تلاش مجدد…');
        await new Promise(res=> setTimeout(res, 1500 * (attempt + 1)));
        lastFrac = 0;
      }
    }
    hideUploadProgress();
    if(!r.ok){ toast(r.message || 'ارسال ناموفق بود'); return false; }
    appendMessage(r.message);
    fetchChats();
    return true;
  } catch(e){
    hideUploadProgress();
    toast(e && e.message === 'cancelled' ? 'ارسال لغو شد' : 'خطا در ارتباط با سرور');
    return false;
  }
}

async function sendMultipleImages(files, caption){
  const groupId = files.length > 1 ? ('a' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8)) : null;
  let i = 0;
  for(const f of files){
    i++;
    if(files.length > 1) toast('ارسال تصویر ' + toFa(String(i)) + ' از ' + toFa(String(files.length)) + '…');
    const ok = await sendFileMessage('image', f, { groupId, caption: (i === 1 ? (caption || '') : '') });
    if(ok === false) break;
  }
}

const AP_MAX = 10;
const albumPicker = { items: [], addInput: 'imageFileInput' };
function apEl(id){ return document.getElementById(id); }
function apKind(f){
  const t = (f.type || '').toLowerCase(), n = (f.name || '').toLowerCase();
  if(t.startsWith('image/')) return 'image';
  if(t.startsWith('video/') || /\.(mp4|mov|webm|mkv|3gp|avi|m4v)$/.test(n)) return 'video';
  return 'doc';
}
function apRender(){
  const grid = apEl('apGrid'), items = albumPicker.items, n = items.length;
  const kinds = new Set(items.map(x => x.kind));
  let noun = 'فایل';
  if(kinds.size === 1 && kinds.has('image')) noun = 'عکس';
  else if(kinds.size === 1 && kinds.has('video')) noun = 'ویدیو';
  else if(!kinds.has('doc')) noun = 'رسانه';
  apEl('apTitle').textContent = 'ارسال ' + (n > 1 ? toFa(String(n)) + ' ' : '') + noun;
  apEl('apAdd').style.display = n >= AP_MAX ? 'none' : '';
  apEl('apCaption').style.display = kinds.has('image') || kinds.has('video') ? '' : 'none';
  grid.dataset.n = String(Math.min(n, 4));
  grid.innerHTML = '';
  items.forEach((it, idx)=>{
    const t = document.createElement('div'); t.className = 'ap-tile';
    if(it.kind === 'image'){
      const im = document.createElement('img'); im.src = it.url; im.alt = ''; t.appendChild(im);
    } else if(it.kind === 'video'){
      const vd = document.createElement('video'); vd.src = it.url + '#t=0.1'; vd.muted = true; vd.preload = 'metadata'; vd.playsInline = true; t.appendChild(vd);
      const pl = document.createElement('div'); pl.className = 'ap-vbadge';
      pl.innerHTML = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5.5v13l11-6.5z"/></svg>'; t.appendChild(pl);
    } else {
      t.classList.add('ap-doc');
      const ic = document.createElement('div'); ic.className = 'ap-docic';
      ic.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg>';
      const nm = document.createElement('div'); nm.className = 'ap-docnm'; nm.textContent = it.file.name || 'فایل';
      t.appendChild(ic); t.appendChild(nm);
    }
    const rm = document.createElement('button'); rm.type = 'button'; rm.className = 'ap-rm'; rm.setAttribute('aria-label', 'حذف');
    rm.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
    rm.onclick = ()=>{ try{ URL.revokeObjectURL(it.url); }catch(_){} items.splice(idx, 1); if(!items.length) apClose(); else apRender(); };
    t.appendChild(rm); grid.appendChild(t);
  });
  if(n < AP_MAX){
    const add = document.createElement('button'); add.type = 'button'; add.className = 'ap-tile ap-plus'; add.setAttribute('aria-label', 'افزودن');
    add.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>';
    add.onclick = apPickMore;
    grid.appendChild(add);
  }
}
function apPickMore(){ const el = apEl(albumPicker.addInput) || apEl('imageFileInput'); el.click(); }
function apAddFiles(files, srcInputId){
  if(srcInputId) albumPicker.addInput = srcInputId;
  files = files.filter(Boolean);
  if(!files.length) return;
  const room = AP_MAX - albumPicker.items.length;
  if(files.length > room) toast('حداکثر ' + toFa(String(AP_MAX)) + ' مورد در هر ارسال');
  files.slice(0, Math.max(0, room)).forEach(f=>{ albumPicker.items.push({ file: f, kind: apKind(f), url: URL.createObjectURL(f) }); });
  const wrap = apEl('albumPicker');
  if(wrap.hidden){
    wrap.hidden = false;
    const cap = apEl('apCaption');
    cap.value = $('#msgInput').value || '';
    setTimeout(()=>{ try{ if(cap.offsetParent) cap.focus({preventScroll:true}); }catch(_){} }, 60);
  }
  apRender();
}
function apClose(){
  albumPicker.items.forEach(it => { try{ URL.revokeObjectURL(it.url); }catch(_){} });
  albumPicker.items = [];
  apEl('albumPicker').hidden = true;
  apEl('apGrid').innerHTML = '';
}
async function sendPickedItems(items, caption){
  const images = items.filter(x => x.kind === 'image').map(x => x.file);
  const videos = items.filter(x => x.kind === 'video').map(x => x.file);
  const docs = items.filter(x => x.kind === 'doc').map(x => x.file);
  let cap = caption || '';
  if(images.length){
    await sendMultipleImages(images, cap); cap = '';
  }
  for(const v of videos){
    const ok = await sendVideoMessage(v, { caption: cap }); cap = '';
    if(ok === false) return;
  }
  for(const d of docs){
    const ok = await sendFileMessage('document', d);
    if(ok === false) return;
  }
}
function apSend(){
  if(!albumPicker.items.length) return;
  const items = albumPicker.items.slice();
  const caption = apEl('apCaption').value.trim();
  if(caption && caption === ($('#msgInput').value || '').trim()){ $('#msgInput').value = ''; autoGrow($('#msgInput')); updateSendIcon(); }
  apClose();
  sendPickedItems(items, caption);
}
apEl('apClose').onclick = apClose;
apEl('apAdd').onclick = apPickMore;
apEl('apSend').onclick = apSend;
apEl('apCaption').addEventListener('keydown', (e)=>{ if(e.key === 'Enter' && !e.isComposing){ e.preventDefault(); apSend(); } });
apEl('albumPicker').addEventListener('click', (e)=>{ if(e.target === apEl('albumPicker')) apClose(); });
document.addEventListener('keydown', (e)=>{ if(e.key === 'Escape' && !apEl('albumPicker').hidden) apClose(); });

function generateVideoThumbnail(file){
  return new Promise((resolve)=>{
    const videoEl = document.createElement('video');
    videoEl.preload = 'metadata';
    videoEl.muted = true;
    videoEl.playsInline = true;
    const url = URL.createObjectURL(file);
    videoEl.src = url;

    let settled = false;
    const finish = (thumbBlob, duration) => {
      if(settled) return;
      settled = true;
      URL.revokeObjectURL(url);
      resolve({ thumbBlob, duration });
    };

    videoEl.addEventListener('loadedmetadata', ()=>{
      const duration = isFinite(videoEl.duration) ? videoEl.duration : 0;
      const seekTo = Math.min(1, duration * 0.1) || 0.1;
      try{ videoEl.currentTime = seekTo; }
      catch(e){ finish(null, duration); }
    });
    videoEl.addEventListener('seeked', ()=>{
      try{
        const canvas = document.createElement('canvas');
        canvas.width = videoEl.videoWidth || 320;
        canvas.height = videoEl.videoHeight || 240;
        const ctx = canvas.getContext('2d');
        ctx.drawImage(videoEl, 0, 0, canvas.width, canvas.height);
        canvas.toBlob((blob)=> finish(blob, videoEl.duration), 'image/jpeg', 0.8);
      } catch(e){ finish(null, videoEl.duration); }
    });
    videoEl.addEventListener('error', ()=> finish(null, 0));
    setTimeout(()=> finish(null, isFinite(videoEl.duration) ? videoEl.duration : 0), 6000);
  });
}

async function sendVideoMessage(file, opts){
  if(!activeChatId) return false;
  opts = opts || {};
  showUploadProgress(file, opts.isRound ? 'در حال آماده‌سازی پیام ویدیویی...' : 'در حال آماده‌سازی ویدیو...');
  try{
    const { thumbBlob, duration } = await generateVideoThumbnail(file);
    showUploadProgress(thumbBlob || file, file.name);

    const finalDuration = opts.durationOverride || (isFinite(duration) ? duration : 0);

    const fd = new FormData();
    fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('type', 'video');
    await attachFileMaybeChunked(fd, file, updateUploadProgress);
    if(thumbBlob) fd.append('thumb', thumbBlob, 'thumb.jpg');
    if(finalDuration) fd.append('duration', String(finalDuration));
    if(opts.isRound) fd.append('is_round', '1');
    if(!opts.isRound && opts.caption !== undefined){
      if(opts.caption) fd.append('body', opts.caption);
    } else if(!opts.isRound){
      const cap = $('#msgInput').value.trim();
      if(cap){ fd.append('body', cap); $('#msgInput').value=''; autoGrow($('#msgInput')); updateSendIcon(); }
    }
    if(replyingTo){ fd.append('reply_to_id', replyingTo.id); replyingTo = null; $('#replyPreviewBar').classList.remove('show'); }

    const r = await uploadWithProgress('index.php?action=send_message', fd, updateUploadProgress);
    hideUploadProgress();
    if(!r.ok){ toast(r.message || 'ارسال ویدیو ناموفق بود'); return false; }
    appendMessage(r.message);
    fetchChats();
    return true;
  } catch(e){
    hideUploadProgress();
    toast(uploadErrorMessage(e));
    return false;
  }
}

function sendLocation(liveMinutes){
  if(!activeChatId) return;
  if(!navigator.geolocation){ toast('مرورگر شما از موقعیت مکانی پشتیبانی نمی‌کند'); return; }
  toast('در حال دریافت موقعیت مکانی...');
  navigator.geolocation.getCurrentPosition(async (pos)=>{
    const fd = new FormData();
    fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('type','location');
    fd.append('lat', pos.coords.latitude); fd.append('lng', pos.coords.longitude);
    if(liveMinutes) fd.append('live_minutes', liveMinutes);
    if(replyingTo){ fd.append('reply_to_id', replyingTo.id); replyingTo = null; $('#replyPreviewBar').classList.remove('show'); }
    try{
      const res = await fetch('index.php?action=send_message', {method:'POST', body:fd});
      const r = await res.json();
      if(!r.ok){ toast(r.message || 'ارسال ناموفق بود'); return; }
      appendMessage(r.message);
      fetchChats();
      if(liveMinutes && r.message.id) startLiveLocationSharing(r.message.id, liveMinutes);
    } catch(e){ toast('خطا در ارتباط با سرور'); }
  }, ()=>{ toast('دسترسی به موقعیت مکانی داده نشد'); }, {timeout:8000});
}
async function openLocationChoiceModal(){
  $('#attachMenu').classList.remove('open');
  const r = await uiSheet({title:'ارسال موقعیت مکانی', message:'موقعیت لحظه‌ای تا ۱۵ دقیقه برای طرف مقابل به‌روز می‌شود.', cancelValue:'cancel', actions:[
    {label:'موقعیت لحظه‌ای (۱۵ دقیقه)', value:'live', style:'primary'},
    {label:'ارسال موقعیت فعلی', value:'once', style:'primary'},
    {label:'انصراف', value:'cancel', style:'cancel'}]});
  if(r.action === 'live') sendLocation(15);
  else if(r.action === 'once') sendLocation(0);
}
let liveLocationWatchers = {};
function startLiveLocationSharing(messageId, minutes){
  if(!navigator.geolocation) return;
  toast('اشتراک‌گذاری لوکیشن زنده شروع شد');
  const intervalId = setInterval(()=>{
    navigator.geolocation.getCurrentPosition((pos)=>{
      const fd = new FormData();
      fd.append('csrf', csrf); fd.append('message_id', messageId);
      fd.append('lat', pos.coords.latitude); fd.append('lng', pos.coords.longitude);
      fetch('index.php?action=update_live_location', {method:'POST', body:fd}).catch(()=>{});
    }, ()=>{}, {timeout:8000});
  }, 10000);
  liveLocationWatchers[messageId] = intervalId;
  setTimeout(()=>{ clearInterval(liveLocationWatchers[messageId]); delete liveLocationWatchers[messageId]; }, minutes*60000);
}
async function stopLiveLocationSharing(messageId){
  if(liveLocationWatchers[messageId]){ clearInterval(liveLocationWatchers[messageId]); delete liveLocationWatchers[messageId]; }
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('message_id', messageId);
  try{ await fetch('index.php?action=stop_live_location', {method:'POST', body:fd}); fetchMessages(true); } catch(e){}
}

function pollOptionRowHtml(idx){
  return `<div class="field poll-option-field" style="display:flex;gap:8px;align-items:flex-end;margin-bottom:10px">
    <div style="flex:1"><label>گزینه ${toFa(String(idx))}</label><input type="text" class="poll-option-input" maxlength="120" placeholder="گزینه ${toFa(String(idx))}"></div>
    ${idx > 2 ? `<button type="button" class="icon-btn poll-remove-opt" style="flex-shrink:0"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>` : ''}
  </div>`;
}
function renumberPollOptions(){
  $('#pollOptionsWrap').querySelectorAll('.poll-option-field').forEach((row, i)=>{
    row.querySelector('label').textContent = 'گزینه ' + toFa(String(i+1));
    row.querySelector('input').placeholder = 'گزینه ' + toFa(String(i+1));
  });
}
function openPollCreateModal(){
  if(!activeChatId) return;
  $('#attachMenu').classList.remove('open');
  $('#pollQuestionInput').value = '';
  $('#pollOptionsWrap').innerHTML = pollOptionRowHtml(1) + pollOptionRowHtml(2);
  $('#pollCreateModal').classList.add('open');
}
$('#pollCreateClose').addEventListener('click', ()=> $('#pollCreateModal').classList.remove('open'));
$('#pollCreateModal').addEventListener('click', (e)=>{ if(e.target === $('#pollCreateModal')) $('#pollCreateModal').classList.remove('open'); });
$('#pollAddOptionBtn').addEventListener('click', ()=>{
  const count = $('#pollOptionsWrap').querySelectorAll('.poll-option-field').length;
  if(count >= 10){ toast('حداکثر ۱۰ گزینه'); return; }
  $('#pollOptionsWrap').insertAdjacentHTML('beforeend', pollOptionRowHtml(count+1));
});
$('#pollOptionsWrap').addEventListener('click', (e)=>{
  const rm = e.target.closest('.poll-remove-opt');
  if(rm){ rm.closest('.poll-option-field').remove(); renumberPollOptions(); }
});
$('#pollSubmitBtn').addEventListener('click', async ()=>{
  const question = $('#pollQuestionInput').value.trim();
  const options = Array.from($('#pollOptionsWrap').querySelectorAll('.poll-option-input')).map(i=>i.value.trim()).filter(v=>v);
  if(!question){ toast('سوال نظرسنجی را وارد کنید'); return; }
  if(options.length < 2){ toast('حداقل ۲ گزینه لازم است'); return; }
  const fd = new FormData();
  fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('type', 'poll');
  fd.append('poll_question', question);
  options.forEach(o => fd.append('poll_options[]', o));
  try{
    const res = await fetch('index.php?action=send_message', {method:'POST', body:fd});
    const r = await res.json();
    if(!r.ok){ toast(r.message || 'ارسال ناموفق بود'); return; }
    $('#pollCreateModal').classList.remove('open');
    appendMessage(r.message);
    fetchChats();
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});

function openScheduleModal(){
  if(!activeChatId) return;
  $('#attachMenu').classList.remove('open');
  $('#scheduleBodyInput').value = '';
  const d = new Date(Date.now() + 10*60000);
  d.setSeconds(0,0);
  $('#scheduleAtInput').value = d.toISOString().slice(0,16);
  $('#scheduleModal').classList.add('open');
}
$('#scheduleModalClose').addEventListener('click', ()=> $('#scheduleModal').classList.remove('open'));
$('#scheduleModal').addEventListener('click', (e)=>{ if(e.target === $('#scheduleModal')) $('#scheduleModal').classList.remove('open'); });
$('#scheduleSubmitBtn').addEventListener('click', async ()=>{
  const body = $('#scheduleBodyInput').value.trim();
  const at = $('#scheduleAtInput').value;
  if(!body){ toast('متن پیام را وارد کنید'); return; }
  if(!at){ toast('زمان ارسال را مشخص کنید'); return; }
  const fd = new FormData();
  fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('type', 'text');
  fd.append('body', body); fd.append('scheduled_at', at.replace('T',' ') + ':00');
  try{
    const res = await fetch('index.php?action=send_message', {method:'POST', body:fd});
    const r = await res.json();
    if(!r.ok){ toast(r.message || 'زمان‌بندی ناموفق بود'); return; }
    $('#scheduleModal').classList.remove('open');
    toast('پیام زمان‌بندی شد');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});
$('#viewScheduledBtn').addEventListener('click', ()=>{ $('#scheduleModal').classList.remove('open'); openScheduledListModal(); });
async function openScheduledListModal(){
  const body = $('#scheduledListBody');
  body.innerHTML = `<div style="padding:30px 10px;text-align:center;color:var(--text-2);font-size:13px">در حال بارگذاری...</div>`;
  $('#scheduledListModal').classList.add('open');
  try{
    const res = await fetch('index.php?action=list_scheduled_messages' + (activeChatId ? ('&conversation_id='+activeChatId) : ''));
    const r = await res.json();
    if(!r.ok || !r.items.length){ body.innerHTML = `<div style="padding:30px 10px;text-align:center;color:var(--text-2);font-size:13px">پیام زمان‌بندی‌شده‌ای وجود ندارد</div>`; return; }
    body.innerHTML = r.items.map(it => `
      <div class="session-row" style="padding:12px 0">
        <div class="session-info">
          <div class="session-device" style="font-weight:600">${escapeHtml(it.snippet)}</div>
          <div class="session-meta">${escapeHtml(it.scheduled_at)}</div>
        </div>
        <button class="revoke-btn" type="button" data-id="${it.id}">لغو</button>
      </div>`).join('');
    body.querySelectorAll('.revoke-btn').forEach(btn=>{
      btn.addEventListener('click', async ()=>{
        const fd = new FormData(); fd.append('csrf', csrf); fd.append('message_id', btn.dataset.id);
        const res2 = await fetch('index.php?action=cancel_scheduled_message', {method:'POST', body:fd});
        const r2 = await res2.json();
        if(r2.ok){ toast('لغو شد'); openScheduledListModal(); } else toast('خطا رخ داد');
      });
    });
  } catch(e){ body.innerHTML = `<div style="padding:30px 10px;text-align:center;color:var(--text-2);font-size:13px">خطا در ارتباط با سرور</div>`; }
}
$('#scheduledListClose').addEventListener('click', ()=> $('#scheduledListModal').classList.remove('open'));
$('#scheduledListModal').addEventListener('click', (e)=>{ if(e.target === $('#scheduledListModal')) $('#scheduledListModal').classList.remove('open'); });

function openSelfDestructModal(){
  if(!activeChatId) return;
  $('#attachMenu').classList.remove('open');
  $('#destructBodyInput').value = '';
  $('#destructSecondsSelect').value = '60';
  $('#selfDestructModal').classList.add('open');
}
$('#selfDestructModalClose').addEventListener('click', ()=> $('#selfDestructModal').classList.remove('open'));
$('#selfDestructModal').addEventListener('click', (e)=>{ if(e.target === $('#selfDestructModal')) $('#selfDestructModal').classList.remove('open'); });
$('#destructSubmitBtn').addEventListener('click', async ()=>{
  const body = $('#destructBodyInput').value.trim();
  if(!body){ toast('متن پیام را وارد کنید'); return; }
  const fd = new FormData();
  fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('type', 'text');
  fd.append('body', body); fd.append('self_destruct_seconds', $('#destructSecondsSelect').value);
  try{
    const res = await fetch('index.php?action=send_message', {method:'POST', body:fd});
    const r = await res.json();
    if(!r.ok){ toast(r.message || 'ارسال ناموفق بود'); return; }
    $('#selfDestructModal').classList.remove('open');
    appendMessage(r.message);
    fetchChats();
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});

function stopMediaTracks(){
  if(recordStream){ recordStream.getTracks().forEach(t=>t.stop()); recordStream=null; }
}
async function startRecording(){
  if(!activeChatId) return;
  if(!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia){ toast('مرورگر شما از ضبط صدا پشتیبانی نمی‌کند'); return; }
  try{ recordStream = await navigator.mediaDevices.getUserMedia({audio:true}); }
  catch(e){ toast('اجازه دسترسی به میکروفون داده نشد'); return; }

  recordedChunks = [];
  let mime = 'audio/webm';
  if(window.MediaRecorder && MediaRecorder.isTypeSupported && !MediaRecorder.isTypeSupported(mime)) mime = 'audio/mp4';
  try{ mediaRecorder = new MediaRecorder(recordStream, {mimeType: mime}); }
  catch(e){ mediaRecorder = new MediaRecorder(recordStream); }

  mediaRecorder.ondataavailable = (e) => { if(e.data && e.data.size>0) recordedChunks.push(e.data); };
  mediaRecorder.start(1000);
  isRecording = true;
  recordStartTime = Date.now();
  $('#inputPill').style.display = 'none';
  $('#recordBar').classList.add('active');
  updateSendIcon();
  recordTimerInterval = setInterval(()=>{
    const s = Math.floor((Date.now()-recordStartTime)/1000);
    const mm = String(Math.floor(s/60)).padStart(2,'0');
    const ss = String(s%60).padStart(2,'0');
    $('#recordTime').textContent = toFa(mm+':'+ss);
  }, 250);
}
function stopRecording(send){
  if(!mediaRecorder){ return; }
  clearInterval(recordTimerInterval);
  const mr = mediaRecorder;
  const recSeconds = Math.max(1, Math.round((Date.now() - recordStartTime) / 1000));
  mr.onstop = async () => {
    await new Promise(r => setTimeout(r, 400));
    stopMediaTracks();
    $('#inputPill').style.display = '';
    $('#recordBar').classList.remove('active');
    isRecording = false;
    updateSendIcon();
    if(send){
      if(!recordedChunks.length){ toast('صدا ضبط نشد؛ دوباره تلاش کنید'); return; }
      const baseType = ((mr.mimeType || (recordedChunks[0] && recordedChunks[0].type) || 'audio/webm').split(';')[0]) || 'audio/webm';
      const blob = new Blob(recordedChunks, {type: baseType});
      if(blob.size < 400){ toast('پیام صوتی خیلی کوتاه است'); return; }
      const ext = baseType.indexOf('mp4') !== -1 ? 'm4a' : (baseType.indexOf('ogg') !== -1 ? 'ogg' : 'webm');
      const file = new File([blob], 'voice.'+ext, {type: baseType});
      sendFileMessage('voice', file, {duration: recSeconds});
    }
  };
  try{ mr.stop(); } catch(e){}
  mediaRecorder = null;
}

async function startVideoNoteRecording(){
  if(!activeChatId) return;
  if(!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia){ toast('مرورگر شما از ضبط ویدیو پشتیبانی نمی‌کند'); return; }
  if(isRecording) stopRecording(false);

  try{
    videoNoteStream = await navigator.mediaDevices.getUserMedia({
      audio: true,
      video: { facingMode: 'user', width: {ideal: 480}, height: {ideal: 480}, aspectRatio: {ideal: 1} },
    });
  } catch(e){
    toast(mediaErrorMessage(e, true));
    return;
  }

  $('#videoNotePreview').srcObject = videoNoteStream;
  videoNoteChunks = [];
  const mimeCandidates = ['video/mp4;codecs=avc1.42E01E,mp4a.40.2', 'video/mp4;codecs=avc1,mp4a.40.2', 'video/mp4', 'video/webm;codecs=vp8,opus', 'video/webm'];
  let mime = '';
  if(window.MediaRecorder && MediaRecorder.isTypeSupported) mime = mimeCandidates.find(m => MediaRecorder.isTypeSupported(m)) || '';
  videoNoteMime = mime;
  try{ videoNoteRecorder = new MediaRecorder(videoNoteStream, mime ? {mimeType: mime, videoBitsPerSecond: 900000, audioBitsPerSecond: 64000} : {}); }
  catch(e1){
    try{ videoNoteRecorder = new MediaRecorder(videoNoteStream); }
    catch(e2){ videoNoteStream.getTracks().forEach(t=>t.stop()); videoNoteStream = null; toast('مرورگر شما ضبط ویدیو را پشتیبانی نمی‌کند'); return; }
  }

  videoNoteRecorder.ondataavailable = (e)=>{ if(e.data && e.data.size>0) videoNoteChunks.push(e.data); };
  videoNoteRecorder.start(1000);
  videoNoteStartTime = Date.now();
  $('#videoNoteOverlay').classList.add('active');
  videoNoteTimerInterval = setInterval(()=>{
    const s = Math.floor((Date.now()-videoNoteStartTime)/1000);
    const mm = String(Math.floor(s/60)).padStart(2,'0');
    const ss = String(s%60).padStart(2,'0');
    $('#videoNoteTime').textContent = toFa(mm+':'+ss);
    if(s >= VIDEO_NOTE_MAX_SECONDS) stopVideoNoteRecording(true);
  }, 250);
}

function stopVideoNoteRecording(send){
  if(!videoNoteRecorder){ return; }
  clearInterval(videoNoteTimerInterval);
  const durationSeconds = (Date.now() - videoNoteStartTime) / 1000;
  const mr = videoNoteRecorder;
  mr.onstop = async () => {
    await new Promise(r => setTimeout(r, 400));
    if(videoNoteStream){ videoNoteStream.getTracks().forEach(t=>t.stop()); videoNoteStream=null; }
    $('#videoNotePreview').srcObject = null;
    $('#videoNoteOverlay').classList.remove('active');
    if(!send) return;
    if(!videoNoteChunks.length){ toast('ویدیو ضبط نشد؛ دوباره تلاش کنید'); return; }
    const fullType = (mr.mimeType || videoNoteMime || (videoNoteChunks[0] && videoNoteChunks[0].type) || 'video/mp4');
    const baseType = fullType.split(';')[0] || 'video/mp4';
    const blob = new Blob(videoNoteChunks, {type: baseType});
    if(blob.size < 800){ toast('ویدیوی ضبط‌شده خیلی کوتاه است'); return; }
    const ext = baseType.indexOf('mp4') !== -1 ? 'mp4' : 'webm';
    const file = new File([blob], 'video_note.'+ext, {type: baseType});
    sendVideoMessage(file, { isRound: true, durationOverride: durationSeconds });
  };
  try{ mr.stop(); } catch(e){}
  videoNoteRecorder = null;
}

$('#videoNoteBtn').addEventListener('click', startVideoNoteRecording);
$('#videoNoteSend').addEventListener('click', ()=> stopVideoNoteRecording(true));
$('#videoNoteCancel').addEventListener('click', ()=> stopVideoNoteRecording(false));

function updateSendIcon(){
  const hasText = $('#msgInput').value.trim().length > 0;
  const showSend = hasText || isRecording;
  const svgInner = (showSend ? ICONS.send : ICONS.mic).match(/<svg[^>]*>([\s\S]*)<\/svg>/)[1];
  $('#sendIcon').innerHTML = svgInner;
  $('#videoNoteBtn').style.display = hasText ? 'none' : '';
}
let draftSaveTimer = null;
$('#msgInput').addEventListener('input', (e)=>{
  updateSendIcon(); autoGrow(e.target);
  if(activeChatId){
    const now = Date.now();
    if(now - lastTypingPing > 2000){
      lastTypingPing = now;
      const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId);
      fetch('index.php?action=set_typing', {method:'POST', body:fd});
    }
    clearTimeout(draftSaveTimer);
    draftSaveTimer = setTimeout(()=> saveCurrentDraft(activeChatId), 500);
  }
});
window.addEventListener('beforeunload', ()=> saveCurrentDraft(activeChatId));
$('#msgInput').addEventListener('keydown', (e)=>{
  if(e.key==='Enter' && !e.shiftKey){ e.preventDefault(); if($('#msgInput').value.trim()) sendText(); }
});
$('#sendBtn').addEventListener('click', ()=>{
  if(isRecording){ stopRecording(true); return; }
  const hasText = $('#msgInput').value.trim().length>0;
  if(hasText) sendText(); else startRecording();
});
$('#recordCancel').addEventListener('click', ()=> stopRecording(false));

$('#emojiBtn').addEventListener('click', (e)=>{
  e.stopPropagation();
  $('#attachMenu').classList.remove('open');
  $('#stickerGifPanel').classList.contains('open') ? closeStickerGifPanel() : openStickerGifPanel();
});
$('#attachBtn').addEventListener('click', (e)=>{ e.stopPropagation(); $('#emojiPicker').classList.remove('open'); $('#emojiSheetBackdrop').classList.remove('open'); $('#attachMenu').classList.toggle('open'); });
$('#emojiSheetBackdrop').addEventListener('click', ()=>{ $('#emojiPicker').classList.remove('open'); $('#emojiSheetBackdrop').classList.remove('open'); });
document.addEventListener('click', (e)=>{
  if(!e.target.closest('#emojiBtn') && !e.target.closest('#emojiPicker')){ $('#emojiPicker').classList.remove('open'); $('#emojiSheetBackdrop').classList.remove('open'); }
  if(!e.target.closest('#attachBtn') && !e.target.closest('#attachMenu')) $('#attachMenu').classList.remove('open');
  if(!e.target.closest('#hamburgerBtn') && !e.target.closest('#hamburgerMenu')) $('#hamburgerMenu').classList.remove('open');
});
$('#attachMenu').addEventListener('click', (e)=>{
  const btn = e.target.closest('.attach-item'); if(!btn) return;
  $('#attachMenu').classList.remove('open');
  const kind = btn.dataset.kind;
  if(kind==='secret'){ openSecretModal(); return; }
  { const es = activeChatId && e2eState[activeChatId]; if(es && es.enabled){ toast('در چت محرمانه فقط پیام متنی ارسال می‌شود'); return; } }
  if(kind==='image') $('#imageFileInput').click();
  else if(kind==='video') $('#videoFileInput').click();
  else if(kind==='document') $('#docFileInput').click();
  else if(kind==='audio') $('#audioFileInput').click();
  else if(kind==='camera') $('#cameraFileInput').click();
  else if(kind==='location') openLocationChoiceModal();
  else if(kind==='poll') openPollCreateModal();
  else if(kind==='card') openCardModal();
  else if(kind==='schedule') openScheduleModal();
  else if(kind==='selfdestruct') openSelfDestructModal();
});
$('#imageFileInput').addEventListener('change', (e)=>{
  const files = Array.from(e.target.files || []);
  e.target.value='';
  if(files.length) apAddFiles(files, 'imageFileInput');
});
$('#videoFileInput').addEventListener('change', (e)=>{
  const files = Array.from(e.target.files || []); e.target.value = '';
  if(files.length) apAddFiles(files, 'videoFileInput');
});
$('#cameraFileInput').addEventListener('change', (e)=>{
  const files = Array.from(e.target.files || []); e.target.value = '';
  if(files.length) apAddFiles(files, 'cameraFileInput');
});
$('#audioFileInput').addEventListener('change', (e)=>{
  const files = Array.from(e.target.files || []); e.target.value = '';
  if(files.length) apAddFiles(files, 'audioFileInput');
});
$('#docFileInput').addEventListener('change', (e)=>{
  const files = Array.from(e.target.files || []); e.target.value = '';
  if(files.length) apAddFiles(files, 'docFileInput');
});

(function(){
  const zone = $('#chatWindow');
  const dropOv = $('#dropOverlay');
  let dragCounter = 0;
  zone.addEventListener('dragenter', (e)=>{ e.preventDefault(); if(!activeChatId) return; dragCounter++; dropOv.classList.add('show'); });
  zone.addEventListener('dragover', (e)=> e.preventDefault());
  zone.addEventListener('dragleave', (e)=>{ e.preventDefault(); dragCounter = Math.max(0, dragCounter-1); if(dragCounter===0) dropOv.classList.remove('show'); });
  zone.addEventListener('drop', (e)=>{
    e.preventDefault();
    dragCounter = 0;
    dropOv.classList.remove('show');
    if(!activeChatId) return;
    const files = Array.from(e.dataTransfer.files || []);
    if(!files.length) return;
    apAddFiles(files, 'imageFileInput');
  });
})();

const EMOJIS = ['😀','😁','😂','🤣','😊','😍','😘','😜','🤔','😎','😢','😭','😡','👍','👎','🙏','👏','🙌','💪','❤️','🔥','🎉','✨','🌿','☀️','🌙','⭐','🍕','☕','🎂','⚽','🎮','📷','🎵','🚗','✈️','🏠','📌','✅','❌'];
(function renderEmojis(){
  const el = $('#emojiPicker');
  el.innerHTML = EMOJIS.map(e=>`<button type="button" data-emoji="${e}">${e}</button>`).join('');
  el.querySelectorAll('button').forEach(b=>{
    b.onclick = ()=>{ const inp=$('#msgInput'); inp.value += b.dataset.emoji; inp.focus(); updateSendIcon(); autoGrow(inp); };
  });
  twemojify(el);
})();

const STICKER_EMOJIS = ['😂','😍','🥰','😘','😎','🤩','🥳','😢','😭','😡','🤯','🥶','🤔','🙄','😴','🤗','🥺','😏','👍','👎','👏','🙌','🙏','💪','🤝','✌️','👋','🔥','💯','✨','🎉','🎂','❤️','💔','💩','👻','🤡','🐱','🐶','🎮'];
let sgpActiveTab = 'emoji';
let recentGifsCache = null;

const EMO_CATS = [
  {k:'recent',  i:'🕘', n:'اخیر',      e:''},
  {k:'smileys', i:'😀', n:'چهره‌ها',   e:'😀 😃 😄 😁 😆 😅 😂 🤣 🥲 ☺️ 😊 😇 🙂 🙃 😉 😌 😍 🥰 😘 😗 😙 😚 😋 😛 😝 😜 🤪 🤨 🧐 🤓 😎 🥸 🤩 🥳 😏 😒 😞 😔 😟 😕 🙁 ☹️ 😣 😖 😫 😩 🥺 😢 😭 😤 😠 😡 🤬 🤯 😳 🥵 🥶 😱 😨 😰 😥 😓 🤗 🤔 🫣 🤭 🫢 🤫 🫠 🤥 😶 😐 😑 😬 🙄 😯 😦 😧 😮 😲 🥱 😴 🤤 😪 😵 🤐 🥴 🤢 🤮 🤧 😷 🤒 🤕'},
  {k:'gest',    i:'👍', n:'دست‌ها',    e:'👍 👎 👌 🤌 🤏 ✌️ 🤞 🫰 🤟 🤘 🤙 👈 👉 👆 👇 ☝️ 👋 🤚 🖐️ ✋ 🖖 👏 🙌 🫶 👐 🤲 🤝 🙏 ✍️ 💅 🤳 💪 🦾 🦵 🦶 👂 👃 🧠 👀 👅 👄'},
  {k:'hearts',  i:'❤️', n:'قلب‌ها',    e:'❤️ 🧡 💛 💚 💙 💜 🖤 🤍 🤎 💔 ❣️ 💕 💞 💓 💗 💖 💘 💝 💟 💋 💯 💢 💥 💫 💦 💨 💣 💬 💭 💤'},
  {k:'animals', i:'🐱', n:'طبیعت',     e:'🐶 🐱 🐭 🐹 🐰 🦊 🐻 🐼 🐨 🐯 🦁 🐮 🐷 🐸 🐵 🙈 🙉 🙊 🐔 🐧 🐦 🐤 🦆 🦅 🦉 🦇 🐺 🐗 🐴 🦄 🐝 🐛 🦋 🐌 🐞 🐜 🐢 🐍 🦎 🐙 🦑 🦀 🐠 🐟 🐬 🐳 🦈 🐊 🐘 🐪 🌵 🌲 🌴 🌱 🌿 ☘️ 🍀 🌸 🌹 🌻 🌼 🌷'},
  {k:'food',    i:'🍕', n:'خوراکی',    e:'🍏 🍎 🍐 🍊 🍋 🍌 🍉 🍇 🍓 🍒 🍑 🥭 🍍 🥥 🥝 🍅 🥑 🥔 🥕 🌽 🥒 🥦 🧄 🧅 🍄 🥜 🍞 🥐 🥖 🧀 🍳 🥞 🧇 🥓 🥩 🍗 🍖 🌭 🍔 🍟 🍕 🥪 🌮 🌯 🥗 🍝 🍜 🍲 🍛 🍣 🍱 🥟 🍤 🍙 🍚 🍦 🍩 🍪 🎂 🍰 🧁 🍫 🍬 🍭 🍮 🍯 🥛 ☕ 🍵 🧃 🥤 🧋'},
  {k:'act',     i:'⚽', n:'ورزش',      e:'⚽ 🏀 🏈 ⚾ 🎾 🏐 🏉 🎱 🏓 🏸 🥅 🏒 ⛳ 🏹 🎣 🥊 🥋 🛹 ⛸️ 🎿 🏂 🏋️ 🤸 🧘 🏄 🏊 🚴 🏆 🥇 🥈 🥉 🏅 🎪 🎭 🎨 🎬 🎤 🎧 🎼 🎹 🥁 🎷 🎺 🎸 🎻 🎲 🎯 🎳 🎮 🧩'},
  {k:'travel',  i:'🚗', n:'سفر',       e:'🚗 🚕 🚙 🚌 🏎️ 🚓 🚑 🚒 🚚 🚜 🏍️ 🛵 🚲 🛴 🚨 🚄 🚅 🚂 🚇 ✈️ 🛫 🛬 🚁 🚀 🛸 🚢 ⛵ 🚤 ⚓ ⛽ 🚦 🗺️ 🗼 🏰 🎡 🎢 ⛲ 🏖️ 🏝️ 🌋 ⛰️ 🏔️ 🗻 🏕️ ⛺ 🏠 🏡 🏢 🏥 🏦 🏨 🏫'},
  {k:'obj',     i:'💡', n:'اشیا',      e:'⌚ 📱 💻 ⌨️ 🖥️ 📷 📸 📹 🎥 📞 📺 📻 ⏰ ⌛ 🔋 🔌 💡 🔦 💸 💵 💰 💳 💎 🔧 🔨 ⚙️ 🧲 🛡️ 🔮 💊 💉 🧬 🔑 🚪 🛋️ 🛏️ 🧸 🎁 🎈 🎉 🎊 📦 📌 📍 ✂️ 📎 📏 📁 📅 ✅ ❌ ❓ ❗ ⭐ ✨ 🔥 🌙 ☀️ ⚡ 🎵'}
];
let sgpEmoCat = null;
const emoRecent = ()=>{ try{ return JSON.parse(localStorage.getItem('emoRecent')||'[]'); }catch(e){ return []; } };
function insertEmoji(em){
  const inp = $('#msgInput');
  const s0 = (inp.selectionStart==null) ? inp.value.length : inp.selectionStart;
  const e0 = (inp.selectionEnd==null) ? s0 : inp.selectionEnd;
  inp.value = inp.value.slice(0,s0) + em + inp.value.slice(e0);
  const pos = s0 + em.length;
  try{ inp.setSelectionRange(pos,pos); }catch(_){}
  if(!matchMedia('(pointer:coarse)').matches) inp.focus();
  updateSendIcon(); autoGrow(inp); updEmoDraft();
  try{ const r = emoRecent().filter(x=>x!==em); r.unshift(em); localStorage.setItem('emoRecent', JSON.stringify(r.slice(0,32))); }catch(_){}
}
function renderEmoCats(cat){
  const cats = $('#sgpCats'), rec = emoRecent();
  cats.style.display = 'flex';
  cats.innerHTML = EMO_CATS.filter(c=>c.k!=='recent' || rec.length).map(c=>`<button type="button" class="${c.k===cat?'active':''}" data-cat="${c.k}" aria-label="${c.n}">${c.i}</button>`).join('');
  cats.querySelectorAll('button').forEach(b=>{ b.onclick = ()=>{ renderEmojiTab(b.dataset.cat); }; });
  twemojify(cats);
}
function renderEmojiTab(cat){
  const cats = $('#sgpCats'), body = $('#sgpBody');
  $('#sgpUploadRow').style.display = 'none';
  const rec = emoRecent();
  if(!cat) cat = sgpEmoCat || (rec.length ? 'recent' : 'smileys');
  sgpEmoCat = cat;
  renderEmoCats(cat);
  const c = EMO_CATS.find(x=>x.k===cat) || EMO_CATS[1];
  const list = cat==='recent' ? rec : c.e.split(' ');
  body.innerHTML = `<div class="emo-draft"><span id="emoDraftText"></span><button type="button" id="emoBack" aria-label="پاک کردن">⌫</button><button type="button" id="emoSend" aria-label="ارسال">${ICONS.send}</button></div><div class="emo-title">${c.n}</div><div class="emo-grid">${list.map(e=>`<button type="button" data-emoji="${e}">${e}</button>`).join('')}</div>`;
  body.scrollTop = 0;
  body.querySelectorAll('button[data-emoji]').forEach(b=>{ b.onclick = ()=>{ insertEmoji(b.dataset.emoji); if(!cats.querySelector('[data-cat="recent"]')) renderEmoCats(sgpEmoCat); }; });
  twemojify(body);
  updEmoDraft();
  $('#emoBack').onclick = ()=>{ const inp=$('#msgInput'); const seg = (window.Intl && Intl.Segmenter) ? Array.from(new Intl.Segmenter(undefined,{granularity:'grapheme'}).segment(inp.value),x=>x.segment) : Array.from(inp.value); seg.pop(); inp.value = seg.join(''); updateSendIcon(); autoGrow(inp); updEmoDraft(); };
  $('#emoSend').onclick = ()=>{ if($('#msgInput').value.trim()){ $('#sendBtn').click(); closeStickerGifPanel(); } };
}
function updEmoDraft(){ const d=$('#emoDraftText'); if(!d) return; const v=$('#msgInput').value; d.textContent = v || 'پیامت اینجا نشان داده می‌شود…'; d.classList.toggle('empty', !v); }
function renderSgpTab(){
  if(sgpActiveTab === 'emoji') renderEmojiTab();
  else if(sgpActiveTab === 'sticker') renderStickerGrid();
  else renderGifGrid();
}

let stickerPacksCache = null, sgpPackSel = 'emoji';
async function loadStickerPacks(){
  if(stickerPacksCache) return stickerPacksCache;
  try{ const r = await (await fetch('index.php?action=get_sticker_packs')).json(); stickerPacksCache = r.ok ? r.packs : []; }
  catch(_){ return []; }
  return stickerPacksCache;
}
async function renderStickerGrid(){
  const body = $('#sgpBody');
  $('#sgpCats').style.display = 'none';
  $('#sgpUploadRow').style.display = 'none';
  const packs = await loadStickerPacks();
  if(sgpActiveTab !== 'sticker') return;
  if(sgpPackSel !== 'emoji' && !packs.some(p=>String(p.id)===String(sgpPackSel))) sgpPackSel = 'emoji';
  let html = '';
  if(packs.length){
    html += '<div class="sgp-pack-bar"><button type="button" data-pack="emoji" class="'+(sgpPackSel==='emoji'?'active':'')+'">😀 ایموجی</button>'
      + packs.map(p=>'<button type="button" data-pack="'+p.id+'" class="'+(String(p.id)===String(sgpPackSel)?'active':'')+'">'+escapeHtml(p.title)+'</button>').join('') + '</div>';
  }
  if(sgpPackSel === 'emoji'){
    html += `<div class="sgp-sticker-grid">${STICKER_EMOJIS.map(e=>`<button type="button" data-sticker="${e}">${e}</button>`).join('')}</div>`;
  } else {
    const pk = packs.find(p=>String(p.id)===String(sgpPackSel));
    html += '<div class="sgp-img-grid">' + (pk.stickers.length ? pk.stickers.map(s=>'<button type="button" data-sid="'+s.id+'"><img src="'+escapeAttr(s.path)+'" alt="" loading="lazy"></button>').join('') : '<p style="grid-column:1/-1;text-align:center;opacity:.6">این بسته هنوز استیکری ندارد</p>') + '</div>';
  }
  body.innerHTML = html;
  body.querySelectorAll('button[data-pack]').forEach(b=>{ b.onclick = ()=>{ sgpPackSel = b.dataset.pack; renderStickerGrid(); }; });
  body.querySelectorAll('button[data-sticker]').forEach(b=>{
    b.onclick = ()=>{ sendStickerOrGif('sticker', {body: b.dataset.sticker}); closeStickerGifPanel(); };
  });
  body.querySelectorAll('button[data-sid]').forEach(b=>{
    b.onclick = ()=>{ sendStickerOrGif('sticker', {sticker_id: b.dataset.sid}); closeStickerGifPanel(); };
  });
  twemojify(body);
}

async function renderGifGrid(){
  const body = $('#sgpBody');
  $('#sgpCats').style.display = 'none';
  $('#sgpUploadRow').style.display = 'block';
  body.innerHTML = `<div class="sgp-empty">در حال بارگذاری...</div>`;
  try{
    if(!recentGifsCache){
      const res = await fetch('index.php?action=get_recent_gifs');
      const r = await res.json();
      recentGifsCache = (r.ok && r.items) ? r.items : [];
    }
    if(!recentGifsCache.length){
      body.innerHTML = `<div class="sgp-empty">هنوز GIFای نفرستادی — از دکمه‌ی پایین یکی آپلود کن</div>`;
      return;
    }
    body.innerHTML = `<div class="sgp-gif-grid">${recentGifsCache.map(g=>{
      const isVid = /\.mp4$/i.test(g.file_path);
      return isVid
        ? `<video src="${escapeAttr(g.file_path)}" data-path="${escapeAttr(g.file_path)}" muted loop autoplay playsinline></video>`
        : `<img src="${escapeAttr(g.file_path)}" data-path="${escapeAttr(g.file_path)}" loading="lazy">`;
    }).join('')}</div>`;
    body.querySelectorAll('[data-path]').forEach(el=>{
      el.onclick = ()=>{ sendStickerOrGif('gif', {reuse_path: el.dataset.path}); closeStickerGifPanel(); };
    });
  } catch(e){ body.innerHTML = `<div class="sgp-empty">خطا در بارگذاری</div>`; }
}

function openStickerGifPanel(){
  $('#emojiPicker').classList.remove('open');
  $('#attachMenu').classList.remove('open');
  $('#stickerGifPanel').classList.add('open');
  $('#emojiSheetBackdrop').classList.add('open');
  renderSgpTab();
}
function closeStickerGifPanel(){
  $('#stickerGifPanel').classList.remove('open');
  if(!$('#emojiPicker').classList.contains('open')) $('#emojiSheetBackdrop').classList.remove('open');
}

$('#stickerGifBtn').addEventListener('click', (e)=>{
  e.stopPropagation();
  $('#stickerGifPanel').classList.contains('open') ? closeStickerGifPanel() : openStickerGifPanel();
});
$('#stickerGifPanel').querySelectorAll('.sgp-tabs button').forEach(btn=>{
  btn.addEventListener('click', ()=>{
    $('#stickerGifPanel').querySelectorAll('.sgp-tabs button').forEach(b=>b.classList.remove('active'));
    btn.classList.add('active');
    sgpActiveTab = btn.dataset.tab;
    renderSgpTab();
  });
});
document.addEventListener('click', (e)=>{
  if(!e.target.closest('#stickerGifBtn') && !e.target.closest('#emojiBtn') && !e.composedPath().includes($('#stickerGifPanel'))) closeStickerGifPanel();
});
$('#emojiSheetBackdrop').addEventListener('click', closeStickerGifPanel);
$('#attachBtn').addEventListener('click', ()=> closeStickerGifPanel());
$('#sgpUploadGifBtn').addEventListener('click', ()=> $('#gifFileInput').click());
$('#gifFileInput').addEventListener('change', async (e)=>{
  const file = e.target.files[0];
  e.target.value = '';
  if(!file) return;
  closeStickerGifPanel();
  await sendFileMessage('gif', file);
  recentGifsCache = null;
});

async function openMiniApp(messageId, index){
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('message_id', messageId); fd.append('index', index);
  let r;
  try{ r = await (await fetch('index.php?action=webapp_open', {method:'POST', body:fd})).json(); }catch(_){ toast('خطا در ارتباط با سرور'); return; }
  if(!r.ok){ toast(r.message || 'باز نشد'); return; }
  const ov = document.createElement('div'); ov.className = 'card-modal-ov';
  const box = document.createElement('div'); box.className = 'card-modal'; box.style.cssText = 'max-width:480px;height:85vh;padding:0;display:flex;flex-direction:column;overflow:hidden';
  const bar = document.createElement('div'); bar.style.cssText = 'display:flex;align-items:center;gap:8px;padding:10px 14px;border-bottom:1px solid rgba(128,128,128,.25)';
  const ttl = document.createElement('b'); ttl.style.flex = '1'; ttl.textContent = r.title || 'مینی‌اپ';
  const x = document.createElement('button'); x.type = 'button'; x.textContent = '✕'; x.onclick = ()=> ov.remove();
  bar.append(ttl, x);
  const fr = document.createElement('iframe');
  fr.style.cssText = 'flex:1;border:0;width:100%;background:#fff';
  fr.setAttribute('sandbox', 'allow-scripts allow-forms allow-same-origin allow-popups');
  fr.setAttribute('referrerpolicy', 'no-referrer');
  fr.src = r.url;
  box.append(bar, fr); ov.appendChild(box);
  ov.addEventListener('click', (e)=>{ if(e.target === ov) ov.remove(); });
  document.body.appendChild(ov);
}
function copyCardPan(pan, btn){
  const done = ()=>{ if(btn){ const t = btn.textContent; btn.textContent = 'کپی شد ✓'; setTimeout(()=>btn.textContent = t, 1500); } };
  if(navigator.clipboard && navigator.clipboard.writeText){ navigator.clipboard.writeText(pan).then(done, ()=>toast('کپی نشد')); }
  else { const ta = document.createElement('textarea'); ta.value = pan; document.body.appendChild(ta); ta.select(); try{ document.execCommand('copy'); done(); }catch(_){ toast('کپی نشد'); } ta.remove(); }
}
async function openCardModal(){
  if(!activeChatId) return;
  const ov = document.createElement('div'); ov.className = 'card-modal-ov';
  const close = ()=> ov.remove();
  ov.addEventListener('click', (e)=>{ if(e.target === ov) close(); });
  document.body.appendChild(ov);
  async function draw(){
    let cards = [];
    try{ const r = await (await fetch('index.php?action=get_my_cards')).json(); if(r.ok) cards = r.cards; }catch(_){}
    ov.innerHTML = `<div class="card-modal"><h3 style="margin:0 0 8px">ارسال کارت بانکی</h3>
      ${cards.map(c=>`<div class="cm-row" data-id="${c.id}"><div style="flex:1"><div dir="ltr" style="text-align:right">${escapeHtml(c.pan.replace(/(\d{4})(?=\d)/g,'$1 '))}</div><small style="opacity:.7">${escapeHtml(c.holder)}${c.bank?' · '+escapeHtml(c.bank):''}</small></div><button type="button" class="cm-btn cm-send">ارسال</button><button type="button" class="cm-del" aria-label="حذف">✕</button></div>`).join('')}
      <div style="margin-top:10px"><b style="font-size:13px">کارت جدید</b>
        <input id="cmPan" inputmode="numeric" dir="ltr" placeholder="شمارهٔ کارت (۱۶ رقم)" maxlength="25">
        <input id="cmHolder" placeholder="نام صاحب کارت" maxlength="60">
        <small style="opacity:.7">فقط شمارهٔ کارت و نام ذخیره می‌شود؛ هرگز CVV2، رمز یا تاریخ انقضا را وارد نکنید.</small>
        <div style="display:flex;gap:8px;margin-top:8px"><button type="button" class="cm-btn" id="cmSave">ذخیره و ارسال</button><button type="button" id="cmClose">بستن</button></div></div></div>`;
    ov.querySelector('#cmClose').onclick = close;
    ov.querySelectorAll('.cm-row').forEach(row=>{
      const id = row.dataset.id;
      row.querySelector('.cm-send').onclick = ()=>{ close(); sendCardMessage(id); };
      row.querySelector('.cm-del').onclick = async ()=>{ if(!(await uiConfirm('این کارت از لیست حذف شود؟', {danger:true, okText:'ادامه'}))) return; const fd = new FormData(); fd.append('csrf', csrf); fd.append('id', id); await fetch('index.php?action=delete_card',{method:'POST',body:fd}); draw(); };
    });
    ov.querySelector('#cmSave').onclick = async ()=>{
      const fd = new FormData(); fd.append('csrf', csrf); fd.append('pan', ov.querySelector('#cmPan').value); fd.append('holder', ov.querySelector('#cmHolder').value);
      try{ const r = await (await fetch('index.php?action=save_card',{method:'POST',body:fd})).json(); if(r.ok){ close(); sendCardMessage(r.id); } else toast(r.message || 'ذخیره نشد'); }
      catch(_){ toast('خطا در ارتباط با سرور'); }
    };
  }
  draw();
}
async function sendCardMessage(cardId){
  if(!activeChatId) return;
  const fd = new FormData();
  fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('type', 'card'); fd.append('card_id', cardId);
  if(replyingTo) fd.append('reply_to_id', replyingTo.id);
  try{
    const r = await (await fetch('index.php?action=send_message', {method:'POST', body:fd})).json();
    if(r.ok){ replyingTo = null; $('#replyPreviewBar').classList.remove('show'); appendMessage(r.message); fetchChats(); }
    else toast(r.message || 'ارسال ناموفق بود');
  }catch(_){ toast('خطا در ارتباط با سرور'); }
}

async function sendStickerOrGif(type, opts){
  if(!activeChatId) return;
  const fd = new FormData();
  fd.append('csrf', csrf);
  fd.append('conversation_id', activeChatId);
  fd.append('type', type);
  if(replyingTo) fd.append('reply_to_id', replyingTo.id);
  if(opts.body) fd.append('body', opts.body);
  if(opts.reuse_path) fd.append('reuse_path', opts.reuse_path);
  if(opts.sticker_id) fd.append('sticker_id', opts.sticker_id);
  try{
    const res = await fetch('index.php?action=send_message', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok){
      replyingTo = null; $('#replyPreviewBar').classList.remove('show');
      appendMessage(r.message);
      fetchChats();
    } else toast(r.message || 'ارسال ناموفق بود');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
}


function updateGroupPickCount(){ $('#groupPickCount').textContent = toFa(String(pickedMembers.size)) + ' نفر انتخاب شد'; }

function openContactsPanel(mode){
  panelMode = mode;
  groupMode = (mode === 'newgroup' || mode === 'newchannel' || mode === 'addmembers');
  pickedMembers = new Map();
  const titles = {newchat:'مخاطبین', newgroup:'انتخاب اعضای گروه', newchannel:'انتخاب اعضای کانال (اختیاری)', forward:'فوروارد به...', addmembers:'افزودن عضو'};
  $('#contactsTitle').textContent = titles[mode] || 'مخاطبین';
  $('#groupModeBar').style.display = groupMode ? 'flex' : 'none';
  $('#groupNameField').classList.remove('show');
  $('#groupCreateFab').classList.remove('show');
  $('#groupNameInput').placeholder = mode === 'newchannel' ? 'نام کانال را وارد کنید' : 'نام گروه را وارد کنید';
  $('#groupNextBtn').textContent = mode === 'addmembers' ? 'افزودن' : (mode === 'newchannel' ? 'بعدی (یا رد شدن)' : 'بعدی');
  updateGroupPickCount();
  $('#contactSearchInput').value = '';
  $('#fwdHideRow').style.display = mode === 'forward' ? 'flex' : 'none';
  fwdPicked = new Map(); updateFwdFab();
  if(mode === 'forward') renderForwardChatList('');
  else loadContacts('');
  openPanel('#contactsPanel');
}

async function loadContacts(q){
  const listEl = $('#contactsList');
  listEl.innerHTML = `<div style="padding:24px;text-align:center;color:var(--text-2);font-size:13px;">در حال جستجو...</div>`;
  try{
    const res = await fetch('index.php?action=search_users&q=' + encodeURIComponent(q||''));
    const r = await res.json();
    listEl.innerHTML = '';
    if(!r.ok || r.users.length===0){
      listEl.innerHTML = `<div style="padding:30px;text-align:center;color:var(--text-2);font-size:13px;">${q?'کاربری یافت نشد':'نام، شماره موبایل یا آیدی (@) را جستجو کنید'}</div>`;
      return;
    }
    r.users.forEach(u=>{
      const row = document.createElement('div');
      row.className = 'contact-row' + (groupMode?' selectable':'') + (groupMode && pickedMembers.has(u.id)?' picked':'');
      const dot = u.online ? '<div class="online-dot"></div>' : '';
      row.innerHTML = `${avatarHTML(u, 'sm')}
        <div style="flex:1"><div class="c-name">${escapeHtml(u.full_name)}${verifiedBadgeHtml(u.is_verified)}</div><div class="c-sub">${u.online?'آنلاین':''}</div></div>
        ${groupMode?'<div class="pick-box"></div>':''}`;
      row.addEventListener('click', ()=>{
        if(groupMode){
          if(pickedMembers.has(u.id)){ pickedMembers.delete(u.id); row.classList.remove('picked'); }
          else { pickedMembers.set(u.id, u); row.classList.add('picked'); }
          updateGroupPickCount();
          if($('#groupNameField').classList.contains('show')) $('#groupCreateFab').classList.toggle('show', pickedMembers.size>0);
        } else {
          startPrivateChat(u.id);
        }
      });
      listEl.appendChild(row);
    });
  } catch(e){ listEl.innerHTML = `<div style="padding:24px;text-align:center;color:var(--text-2);font-size:13px;">خطا در ارتباط با سرور</div>`; }
}
function updateFwdFab(){
  const fab = $('#fwdSendFab'); if(!fab) return;
  const n = fwdPicked.size;
  fab.classList.toggle('show', panelMode === 'forward' && n > 0);
  $('#fwdSendCount').textContent = n ? toFa(String(n)) : '';
}
function renderForwardChatList(q){
  const listEl = $('#contactsList');
  let list = chatsCache.slice();
  if(q) list = list.filter(c=>c.name.toLowerCase().includes(q.toLowerCase()));
  listEl.innerHTML = '';
  if(list.length===0){ listEl.innerHTML = `<div style="padding:30px;text-align:center;color:var(--text-2);font-size:13px;">گفتگویی یافت نشد</div>`; return; }
  list.forEach(chat=>{
    const row = document.createElement('div');
    row.className = 'contact-row' + (fwdPicked.has(chat.id) ? ' picked' : '');
    row.innerHTML = `${avatarHTML(chat,'sm')}<div style="flex:1"><div class="c-name">${escapeHtml(chat.name)}${verifiedBadgeHtml(chat.is_verified)}</div></div><div class="pick-box"></div>`;
    row.addEventListener('click', ()=>{
      if(fwdPicked.has(chat.id)){ fwdPicked.delete(chat.id); row.classList.remove('picked'); }
      else { fwdPicked.set(chat.id, chat); row.classList.add('picked'); }
      updateFwdFab();
    });
    listEl.appendChild(row);
  });
}
const FWD_ERR_TEXT = {not_found:'پیام پیدا نشد یا حذف شده است', not_a_member:'عضو این گفتگو نیستید', csrf_invalid:'نشست منقضی شده؛ صفحه را دوباره باز کنید', rate_limited:'ارسال بیش از حد سریع است؛ کمی صبر کنید', protected:'فوروارد در این گفتگو غیرفعال است', e2e_no_forward:'ارسال مجدد از/به چت محرمانه ممکن نیست', channel_readonly:'فقط ادمین‌های کانال می‌توانند پیام ارسال کنند', blocked:'یکی از طرفین دیگری را مسدود کرده است'};
function fwdErrText(r){ return (r && (r.message || FWD_ERR_TEXT[r.error])) || 'خطای ناشناخته' + (r && r.error ? ' (' + r.error + ')' : ''); }
async function sendForwardToPicked(){
  const targets = [...fwdPicked.values()];
  const ids = (forwardMessageIds && forwardMessageIds.length) ? forwardMessageIds : [forwardMessageId];
  if(!targets.length || !ids[0]) return;
  const fab = $('#fwdSendFab'); fab.disabled = true;
  const okIds = []; let firstErr = '';
  for(const chat of targets){
    let chatOk = true;
    for(const mid of ids){
      const fd = new FormData(); fd.append('csrf', csrf); fd.append('message_id', mid); fd.append('target_conversation_id', chat.id);
      if($('#fwdHide').checked) fd.append('hide_sender', '1');
      try{
        const r = await (await fetch('index.php?action=forward_message', {method:'POST', body:fd})).json();
        if(!r.ok){ chatOk = false; if(!firstErr) firstErr = chat.name + ': ' + fwdErrText(r); break; }
      } catch(e){ chatOk = false; if(!firstErr) firstErr = 'خطا در ارتباط با سرور'; break; }
    }
    if(chatOk) okIds.push(chat.id);
  }
  fab.disabled = false;
  if(okIds.length){ fetchChats(); if(okIds.includes(activeChatId)) fetchMessages(true); }
  const what = ids.length > 1 ? `${toFa(String(ids.length))} پیام` : 'پیام';
  if(okIds.length === targets.length){
    closeAllFloating(); fwdPicked = new Map(); updateFwdFab(); if(window.PM_selectExit) window.PM_selectExit();
    toast(okIds.length === 1 && ids.length === 1 ? 'پیام فوروارد شد' : `${what} به ${toFa(String(okIds.length))} گفتگو فوروارد شد`);
  } else {
    okIds.forEach(id=>fwdPicked.delete(id));
    renderForwardChatList($('#contactSearchInput').value); updateFwdFab();
    toast(okIds.length ? `به ${toFa(String(okIds.length))} از ${toFa(String(targets.length))} گفتگو فوروارد شد — ${firstErr}` : (firstErr || 'فوروارد ناموفق بود'));
  }
}
$('#fwdSendFab').addEventListener('click', sendForwardToPicked);
$('#contactSearchInput').addEventListener('input', (e)=>{
  clearTimeout(contactSearchTimer);
  const q = e.target.value;
  contactSearchTimer = setTimeout(()=>{
    if(panelMode === 'forward') renderForwardChatList(q);
    else loadContacts(q);
  }, 300);
});

async function startPrivateChat(userId){
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('user_id', userId);
  try{
    const res = await fetch('index.php?action=start_private', {method:'POST', body:fd});
    const r = await res.json();
    if(!r.ok){ toast(r.message || 'خطا رخ داد'); return; }
    closeAllFloating();
    await fetchChats();
    await openChat(r.conversation_id);
  } catch(e){ toast('خطا در ارتباط با سرور'); }
}

async function openProfilePreview(userId){
  if(!userId || Number(userId) === ME.id) return;
  const modal = $('#profilePreviewModal');
  const body = $('#profilePreviewBody');
  body.innerHTML = `<div class="profile-preview-skeleton">
      <div class="sk-avatar" style="width:80px;height:80px;margin:0 auto"></div>
      <div class="sk-line w60" style="height:16px;margin:14px auto 0;width:50%"></div>
      <div class="sk-line w40" style="height:12px;margin:8px auto 0;width:35%"></div>
    </div>`;
  modal.classList.add('open');
  try{
    const res = await fetch('index.php?action=get_public_profile&user_id=' + userId);
    const r = await res.json();
    if(!r.ok){ body.innerHTML = `<div style="padding:40px 22px;text-align:center;color:var(--text-2);font-size:13.5px;">${r.message || 'کاربر یافت نشد'}</div>`; return; }

    const statusCls = r.online ? 'online' : '';
    const PPI = {
      chat:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a8 8 0 01-11.6 7.1L4 20l1-4.6A8 8 0 1121 12z"/></svg>',
      call:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 01-2.2 2 19.8 19.8 0 01-8.6-3.1 19.5 19.5 0 01-6-6A19.8 19.8 0 012.1 4.2 2 2 0 014.1 2h3a2 2 0 012 1.7c.1 1 .4 1.9.7 2.8a2 2 0 01-.5 2.1L8.1 9.9a16 16 0 006 6l1.3-1.2a2 2 0 012.1-.4c.9.3 1.8.6 2.8.7a2 2 0 011.7 2z"/></svg>',
      video:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="6" width="14" height="12" rx="2"/><path d="M22 8l-6 4 6 4z"/></svg>',
      report:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M4 22V4M4 4h13l-2 4 2 4H4"/></svg>',
      mute:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M10.268 21a2 2 0 0 0 3.464 0"/><path d="M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326"/></svg>',
      search:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>'
    };
    const ppChat = chatsCache.find(c => !c.is_group && Number(c.other_id) === Number(r.id));
    const tile = (act, ico, label, cls)=> `<button type="button" class="${cls||''}" data-act="${act}">${ico}<span>${label}</span></button>`;
    body.innerHTML = `
      <div class="pp-hero">
        ${avatarHTML(r, 'preview')}
        <div class="profile-preview-name">${escapeHtml(r.full_name)}${verifiedBadgeHtml(r.is_verified)}</div>
${r.ambassador ? '<div style="text-align:center;margin-top:4px"><span class="role-badge gi-owner">سفیر یونیک چت</span></div>' : ''}
        ${r.status_text ? `<div class="profile-preview-status ${statusCls}">${escapeHtml(r.status_text)}</div>` : ''}
      </div>
      ${r.is_blocked ? `<div class="profile-preview-blocked-note">شما این کاربر را مسدود کرده‌اید</div>` : `
      <div class="pp-actions">
        ${tile('pp-chat', PPI.chat, 'پیام')}
        ${r.is_bot ? '' : tile('pp-call', PPI.call, 'تماس') + tile('pp-video', PPI.video, 'ویدیو')}
        ${ppChat ? tile('pp-mute', PPI.mute, ppChat.muted ? 'صدادار' : 'بی‌صدا') + tile('pp-search', PPI.search, 'جستجو') : ''}
      </div>`}
      ${(r.username || r.bio) ? `<div class="pp-group">
        ${r.username ? `<div class="pp-row"><small>نام کاربری</small><span dir="ltr" style="text-align:start">@${escapeHtml(r.username)}</span></div>` : ''}
        ${r.bio ? `<div class="pp-row"><small>درباره</small><span>${escapeHtml(r.bio)}</span></div>` : ''}
      </div>` : ''}
      ${r.is_blocked || !window.__mu ? '' : window.__mu.ppNow(r) + window.__mu.ppMusic(r)}
      <div class="pp-shared" id="ppShared"></div>
      <button type="button" class="pp-report-row" data-act="pp-report">گزارش کاربر</button>`;
    if(window.__mu && !r.is_blocked) window.__mu.bindProfile(body, r);
    ppSharedInit(r.id, body.querySelector('#ppShared'));
    const callBtn = body.querySelector('[data-act="pp-call"]');
    if(callBtn) callBtn.addEventListener('click', async ()=>{ modal.classList.remove('open'); await startPrivateChat(r.id); startCall('voice'); });
    const videoBtn = body.querySelector('[data-act="pp-video"]');
    if(videoBtn) videoBtn.addEventListener('click', async ()=>{ modal.classList.remove('open'); await startPrivateChat(r.id); startCall('video'); });
    const chatBtn = body.querySelector('[data-act="pp-chat"]');
    if(chatBtn) chatBtn.addEventListener('click', ()=>{ modal.classList.remove('open'); startPrivateChat(r.id); });
    const muteBtn = body.querySelector('[data-act="pp-mute"]');
    if(muteBtn && ppChat) muteBtn.addEventListener('click', async ()=>{
      const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', ppChat.id);
      try{ await fetch('index.php?action=toggle_mute', {method:'POST', body:fd}); ppChat.muted = !ppChat.muted; muteBtn.querySelector('span').textContent = ppChat.muted ? 'صدادار' : 'بی‌صدا'; toast(ppChat.muted ? 'گفتگو بی‌صدا شد' : 'صدای گفتگو فعال شد'); fetchChats(); }catch(e){ toast('خطا در ارتباط با سرور'); }
    });
    const searchBtn = body.querySelector('[data-act="pp-search"]');
    if(searchBtn) searchBtn.addEventListener('click', async ()=>{ modal.classList.remove('open'); await startPrivateChat(r.id); setTimeout(()=>{ const b = $('#searchInChatBtn'); if(b) b.click(); }, 250); });
    const reportBtn = body.querySelector('[data-act="pp-report"]');
    if(reportBtn) reportBtn.addEventListener('click', ()=>{ modal.classList.remove('open'); openReportModal('user', {target_user_id: r.id}); });
  } catch(e){
    body.innerHTML = `<div style="padding:40px 22px;text-align:center;color:var(--text-2);font-size:13.5px;">خطا در ارتباط با سرور</div>`;
  }
}
function ppSharedInit(userId, host){
  if(!host) return;
  const TABS = [['media','رسانه'],['files','فایل‌ها'],['music','موسیقی'],['voice','صدا'],['links','لینک‌ها']];
  host.innerHTML = '<div class="pps-tabs" role="tablist"></div><div class="pps-body"></div>';
  const tabsEl = host.querySelector('.pps-tabs'), bodyEl = host.querySelector('.pps-body');
  let cur = 'media', counts = null, lastId = 0, busy = false, audio = null, token = 0;
  const fsize = (n)=>{ if(n==null) return ''; if(n < 1024) return toFa(String(n)) + ' B'; if(n < 1048576) return toFa((n/1024).toFixed(0)) + ' KB'; return toFa((n/1048576).toFixed(1)) + ' MB'; };
  const EMPTY = {media:'رسانه‌ای وجود ندارد', files:'فایلی وجود ندارد', music:'آهنگی وجود ندارد', voice:'پیام صوتی وجود ندارد', links:'لینکی وجود ندارد'};
  function renderTabs(){
    tabsEl.innerHTML = TABS.map(([k,l])=> `<button type="button" role="tab" data-k="${k}" class="${k===cur?'on':''}">${l}${counts && counts[k] ? `<small>${toFa(String(counts[k]))}</small>` : ''}</button>`).join('');
  }
  function itemEl(it){
    if(cur === 'media'){
      const d = document.createElement('button'); d.type = 'button'; d.className = 'pps-cell';
      const isVid = it.type === 'video';
      if(it.type === 'image' || it.type === 'gif'){ d.innerHTML = `<img src="${escapeAttr(it.file_path)}" alt="" loading="lazy">`; }
      else if(it.thumb_path){ d.innerHTML = `<img src="${escapeAttr(it.thumb_path)}" alt="" loading="lazy">`; }
      else { d.innerHTML = `<video src="${escapeAttr(it.file_path)}#t=0.1" preload="metadata" muted playsinline></video>`; }
      if(isVid) d.insertAdjacentHTML('beforeend', `<span class="pps-dur">${it.duration_seconds ? formatDuration(it.duration_seconds) : '▶'}</span>`);
      d.onclick = ()=>{ if(isVid) openVideoLightbox(it.file_path); else openLightbox(it.file_path); };
      return d;
    }
    const a = document.createElement((cur === 'voice' || cur === 'music') ? 'button' : 'a'); a.className = 'pps-row';
    if(cur === 'files'){
      a.href = it.file_path; a.target = '_blank'; a.rel = 'noopener'; a.download = it.file_name || '';
      const ext = ((it.file_name||'').split('.').pop() || 'FILE').slice(0,4).toUpperCase();
      a.innerHTML = `<span class="pps-ico">${escapeHtml(ext)}</span><span class="pps-txt"><b dir="auto">${escapeHtml(it.file_name || 'فایل')}</b><small>${fsize(it.file_size)} · ${escapeHtml(it.date)}</small></span>`;
    } else if(cur === 'voice' || cur === 'music'){
      a.type = 'button';
      a.innerHTML = `<span class="pps-ico pps-play"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M8 5.5v13l11-6.5z"/></svg></span><span class="pps-txt"><b dir="auto">${cur === 'music' ? escapeHtml(it.file_name || 'آهنگ') : 'پیام صوتی'}</b><small>${it.duration_seconds ? formatDuration(it.duration_seconds) + ' · ' : ''}${escapeHtml(it.date)}</small></span>`;
      a.onclick = ()=>{
        if(audio && audio._row === a && !audio.paused){ audio.pause(); a.classList.remove('playing'); return; }
        if(audio){ audio.pause(); if(audio._row) audio._row.classList.remove('playing'); }
        audio = new Audio(it.file_path); audio._row = a; audio._music = (cur === 'music'); audio._title = cur === 'music' ? (it.file_name || 'آهنگ') : 'پیام صوتی'; a.classList.add('playing');
        audio.onended = ()=> a.classList.remove('playing');
        audio.play().catch(()=>{ a.classList.remove('playing'); toast('پخش این فایل ممکن نیست'); });
      };
    } else {
      const u = (it.urls && it.urls[0]) || '#';
      a.href = u; a.target = '_blank'; a.rel = 'noopener noreferrer';
      a.innerHTML = `<span class="pps-ico pps-link"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 007 0l3-3a5 5 0 00-7-7l-1 1"/><path d="M14 11a5 5 0 00-7 0l-3 3a5 5 0 007 7l1-1"/></svg></span><span class="pps-txt"><b dir="ltr" style="text-align:start">${escapeHtml(u)}</b><small dir="auto">${escapeHtml(it.snippet || '')}</small></span>`;
    }
    return a;
  }
  async function load(reset){
    if(busy) return; busy = true;
    const my = ++token;
    if(reset){ lastId = 0; bodyEl.innerHTML = '<div class="pps-empty">در حال بارگذاری…</div>'; }
    try{
      const r = await (await fetch('index.php?action=get_shared_media&user_id=' + userId + '&kind=' + cur + (lastId ? '&before_id=' + lastId : ''))).json();
      if(my !== token) return;
      if(!r.ok){ bodyEl.innerHTML = '<div class="pps-empty">خطا در بارگذاری</div>'; return; }
      counts = r.counts; renderTabs();
      if(reset){
        bodyEl.innerHTML = '';
        if(!r.items.length){ bodyEl.innerHTML = `<div class="pps-empty">${EMPTY[cur]}</div>`; return; }
        const box = document.createElement('div'); box.className = cur === 'media' ? 'pps-grid' : 'pps-list'; bodyEl.appendChild(box);
      }
      const box = bodyEl.querySelector('.pps-grid, .pps-list');
      if(!box) return;
      r.items.forEach(it => { box.appendChild(itemEl(it)); lastId = it.id; });
      bodyEl.querySelectorAll('.pps-more').forEach(x => x.remove());
      if(r.more){
        const m = document.createElement('button'); m.type = 'button'; m.className = 'pps-more'; m.textContent = 'نمایش بیشتر';
        m.onclick = ()=> load(false); bodyEl.appendChild(m);
      }
    } catch(e){ if(my === token) bodyEl.innerHTML = '<div class="pps-empty">خطا در ارتباط با سرور</div>'; }
    finally{ busy = false; }
  }
  tabsEl.addEventListener('click', (e)=>{
    const b = e.target.closest('button[data-k]'); if(!b || b.dataset.k === cur) return;
    cur = b.dataset.k; if(audio){ audio.pause(); audio = null; } renderTabs(); busy = false; load(true);
  });
  renderTabs(); load(true);
}
$('#profilePreviewClose').addEventListener('click', ()=> $('#profilePreviewModal').classList.remove('open'));

$('#showProfileQrBtn').addEventListener('click', ()=>{
  const wrap = $('#profileQrCanvas');
  wrap.innerHTML = '';
  const url = location.origin + location.pathname + '?start=' + encodeURIComponent(ME.username);
  if(typeof QRCode !== 'undefined'){
    new QRCode(wrap, { text: url, width: 200, height: 200, colorDark: '#000000', colorLight: '#ffffff' });
  } else {
    wrap.innerHTML = `<div style="padding:30px;color:var(--text-2);font-size:13px">کتابخانه QR بارگذاری نشد. اتصال اینترنت را بررسی کنید.</div>`;
  }
  $('#profileQrModal').classList.add('open');
});
$('#profileQrClose').addEventListener('click', ()=> $('#profileQrModal').classList.remove('open'));
$('#profileQrModal').addEventListener('click', (e)=>{ if(e.target === $('#profileQrModal')) $('#profileQrModal').classList.remove('open'); });

let reportPayload = null;
function openReportModal(targetType, payload){
  reportPayload = { target_type: targetType, ...payload };
  $('#reportModalTitle').textContent = targetType === 'user' ? 'گزارش کاربر' : 'گزارش پیام';
  $('#reportReasonSelect').value = 'spam';
  $('#reportDetailsInput').value = '';
  $('#reportModal').classList.add('open');
}
$('#reportModalClose').addEventListener('click', ()=> $('#reportModal').classList.remove('open'));
$('#reportModal').addEventListener('click', (e)=>{ if(e.target === $('#reportModal')) $('#reportModal').classList.remove('open'); });
$('#submitReportBtn').addEventListener('click', async ()=>{
  if(!reportPayload) return;
  const fd = new FormData();
  fd.append('csrf', csrf);
  fd.append('target_type', reportPayload.target_type);
  if(reportPayload.message_id) fd.append('message_id', reportPayload.message_id);
  if(reportPayload.target_user_id) fd.append('target_user_id', reportPayload.target_user_id);
  fd.append('reason', $('#reportReasonSelect').value);
  fd.append('details', $('#reportDetailsInput').value.trim());
  try{
    const res = await fetch('index.php?action=report_content', {method:'POST', body:fd});
    const r = await res.json();
    $('#reportModal').classList.remove('open');
    toast(r.message || (r.ok ? 'گزارش ثبت شد' : 'ارسال ناموفق بود'));
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});
$('#profilePreviewModal').addEventListener('click', (e)=>{ if(e.target === $('#profilePreviewModal')) $('#profilePreviewModal').classList.remove('open'); });

async function openMentionUsername(username){
  try{
    const res = await fetch('index.php?action=get_user_by_username&username=' + encodeURIComponent(username));
    const r = await res.json();
    if(!r.ok){ toast(r.message || 'کاربری با این نام کاربری یافت نشد'); return; }
    openProfilePreview(r.user_id);
  } catch(e){ toast('خطا در ارتباط با سرور'); }
}
messagesEl.addEventListener('click', async (e)=>{
  const mention = e.target.closest('.mention-link');
  if(mention){ openMentionUsername(mention.dataset.username); return; }
  const senderEl = e.target.closest('[data-user-preview]');
  if(senderEl){ openProfilePreview(Number(senderEl.dataset.userPreview)); return; }

  const seenTrigger = e.target.closest('.seen-by-trigger');
  if(seenTrigger){ openSeenByPopup(seenTrigger.dataset.seenMsg); return; }

  const voicePlayer = e.target.closest('.voice-player');
  if(voicePlayer){
    const audio = voicePlayer.parentElement.querySelector('.voice-audio-el');
    if(e.target.closest('.voice-play-btn')){
      if(audio.paused){
        document.querySelectorAll('.voice-audio-el').forEach(a=>{ if(a!==audio && !a.paused) a.pause(); });
        audio.dataset.wantPlay = '1';
        audio.play().catch(()=> mediaBlobFallback(audio));
      } else {
        audio.dataset.wantPlay = '';
        audio.pause();
      }
      return;
    }
    if(e.target.closest('.voice-speed-btn')){
      const speeds = [1, 1.5, 2];
      const cur = audio.playbackRate || 1;
      const next = speeds[(speeds.indexOf(cur) + 1) % speeds.length];
      audio.playbackRate = next;
      e.target.closest('.voice-speed-btn').textContent = (next===1?'۱':next===1.5?'۱.۵':'۲') + 'x';
      return;
    }
    const progressBar = e.target.closest('.voice-progress');
    if(progressBar && audio.duration){
      const rect = progressBar.getBoundingClientRect();
      const ratio = document.dir === 'rtl' ? (rect.right - e.clientX) / rect.width : (e.clientX - rect.left) / rect.width;
      audio.currentTime = Math.max(0, Math.min(1, ratio)) * audio.duration;
      return;
    }
  }

  const pollOptBtn = e.target.closest('.poll-option');
  if(pollOptBtn && !pollOptBtn.disabled){
    const wrap = pollOptBtn.closest('.poll-options');
    const msgId = wrap.dataset.messageId;
    const optionId = pollOptBtn.dataset.optionId;
    const fd = new FormData(); fd.append('csrf', csrf); fd.append('message_id', msgId); fd.append('option_id', optionId);
    try{
      const res = await fetch('index.php?action=vote_poll', {method:'POST', body:fd});
      const r = await res.json();
      if(r.ok) fetchMessages(true);
      else toast(r.message || 'رأی ثبت نشد');
    } catch(err){ toast('خطا در ارتباط با سرور'); }
    return;
  }
  const pollCloseBtn = e.target.closest('.poll-close-btn');
  if(pollCloseBtn){
    if(!(await uiConfirm('این نظرسنجی بسته شود؟ دیگر کسی نمی‌تواند رأی بدهد.'))) return;
    const fd = new FormData(); fd.append('csrf', csrf); fd.append('message_id', pollCloseBtn.dataset.messageId);
    try{
      const res = await fetch('index.php?action=close_poll', {method:'POST', body:fd});
      const r = await res.json();
      if(r.ok) fetchMessages(true); else toast(r.message || 'خطا رخ داد');
    } catch(err){ toast('خطا در ارتباط با سرور'); }
    return;
  }
  const stopLiveBtn = e.target.closest('.stop-live-btn');
  if(stopLiveBtn){
    e.preventDefault();
    if((await uiConfirm('اشتراک‌گذاری لوکیشن زنده متوقف شود؟'))) stopLiveLocationSharing(stopLiveBtn.dataset.messageId);
  }
});

$('#groupNextBtn').addEventListener('click', async ()=>{
  if(pickedMembers.size===0 && panelMode !== 'newchannel'){ toast('حداقل یک نفر را انتخاب کنید'); return; }
  if(panelMode === 'addmembers'){
    const fd = new FormData();
    fd.append('csrf', csrf); fd.append('conversation_id', activeChatId);
    pickedMembers.forEach((u,id)=> fd.append('member_ids[]', id));
    try{
      const res = await fetch('index.php?action=add_group_members', {method:'POST', body:fd});
      const r = await res.json();
      if(!r.ok){ toast(r.message || 'خطا رخ داد'); return; }
      closeAllFloating();
      toast('اعضا اضافه شدند');
      openGroupInfo();
    } catch(e){ toast('خطا در ارتباط با سرور'); }
    return;
  }
  $('#groupNameField').classList.add('show');
  $('#groupCreateFab').classList.add('show');
  $('#groupNameInput').focus();
});
$('#groupCreateFab').addEventListener('click', async ()=>{
  const title = $('#groupNameInput').value.trim();
  if(!title){ toast(panelMode === 'newchannel' ? 'نام کانال را وارد کنید' : 'نام گروه را وارد کنید'); return; }
  const fd = new FormData();
  fd.append('csrf', csrf); fd.append('title', title);
  if(panelMode === 'newchannel') fd.append('is_channel', '1');
  pickedMembers.forEach((u,id)=> fd.append('member_ids[]', id));
  try{
    const res = await fetch('index.php?action=create_group', {method:'POST', body:fd});
    const r = await res.json();
    if(!r.ok){ toast(r.message || 'خطا رخ داد'); return; }
    closeAllFloating();
    await fetchChats();
    openChat(r.conversation_id);
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});

$('#newChatBtn').addEventListener('click', ()=> openContactsPanel('newchat'));
$('#closeContacts').addEventListener('click', closeAllFloating);

let groupInfoCache = null;

const GI_I = {
  link:'<path class="ks" d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path class="ka" d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
  lock:'<rect class="kf ks" x="5" y="10.5" width="14" height="10" rx="2.4"/><path class="ks" d="M8 10.5V8a4 4 0 0 1 8 0v2.5"/><path class="ka" d="M12 14.6v2.8"/>',
  shield:'<path class="kf ks" d="M12 3 4.5 6v5.5c0 4.5 3.1 8 7.5 9.5 4.4-1.5 7.5-5 7.5-9.5V6Z"/><path class="ka" d="M8.8 12l2.3 2.3 4.2-4.6"/>',
  request:'<circle class="kf ks" cx="10" cy="8" r="3.4"/><path class="ks" d="M3.5 20c0-3.4 2.9-5.6 6.5-5.6"/><circle class="ka" cx="17.5" cy="16.5" r="4"/><path class="ka" d="M17.5 14.5v2.2l1.4.9"/>',
  ban:'<circle class="kf ks" cx="12" cy="12" r="8.5"/><path class="ka" d="M6 6l12 12"/>',
  crown:'<path class="kf ks" d="M4 18 3 8l5 4 4-7 4 7 5-4-1 10Z"/><path class="ka" d="M5 21h14"/>',
  share:'<circle class="kf ks" cx="6" cy="12" r="2.6"/><circle class="kf ks" cx="18" cy="6" r="2.6"/><circle class="kf ks" cx="18" cy="18" r="2.6"/><path class="ka" d="M8.3 10.8 15.7 7.2M8.3 13.2l7.4 3.6"/>',
  search:'<circle class="kf ks" cx="11" cy="11" r="6.5"/><path class="ks" d="M21 21l-4.9-4.9"/>',
  edit:'<path class="kf ks" d="M4 20l1-4L16.4 4.6a1.6 1.6 0 0 1 2.2 0l.8.8a1.6 1.6 0 0 1 0 2.2L8 19Z"/><path class="ka" d="M14.4 6.6l3 3"/>',
  adduser:'<circle class="kf ks" cx="10" cy="8" r="3.4"/><path class="ks" d="M3.5 20c0-3.4 2.9-5.6 6.5-5.6"/><path class="ka" d="M18 9v6M15 12h6"/>',
  copy:'<rect class="kf ks" x="9" y="9" width="11" height="11" rx="2.4"/><path class="ka" d="M5 15V6.5A1.5 1.5 0 0 1 6.5 5H15"/>',
  close:'<path class="ks" d="M6 6l12 12M18 6 6 18"/>',
  plus:'<path class="ks" d="M12 5v14M5 12h14"/>',
  bell:'<path class="kf" d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 1.5h-15Z"/><path class="ks" d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 1.5h-15Z"/><path class="ka" d="M10 20.8a2.2 2.2 0 0 0 4 0M12 3.2V5"/>',
  mute:'<path class="kf" d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 1.5h-15Z"/><path class="ks" d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 1.5h-15Z"/><path class="ka" d="M10 20.8a2.2 2.2 0 0 0 4 0M3.5 3.5l17 17"/>'
};
const giIco = n => `<svg viewBox="0 0 24 24" class="kic gi-i" aria-hidden="true">${GI_I[n]||''}</svg>`;
async function giPost(action, data){
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId);
  Object.keys(data||{}).forEach(k=>fd.append(k, data[k]));
  const res = await fetch('index.php?action=' + action, {method:'POST', body:fd});
  return res.json();
}
const giLinkUrl = code => location.origin + location.pathname + '?invite=' + code;
async function giShare(url, title){
  try{
    if(navigator.share){ await navigator.share({title, text: title, url}); return; }
    await navigator.clipboard.writeText(url); toast('لینک کپی شد');
  }catch(e){ if(e && e.name !== 'AbortError'){ try{ await navigator.clipboard.writeText(url); toast('لینک کپی شد'); }catch(_){ toast('کپی ناموفق بود'); } } }
}
function giSheet(title, bodyHtml){
  const o = document.createElement('div'); o.className = 'gi-sheet';
  o.innerHTML = `<div class="gi-sheet-bd"></div><div class="gi-sheet-pn" role="dialog" aria-label="${escapeHtml(title)}"><div class="gi-sheet-h"><b>${escapeHtml(title)}</b><button type="button" class="icon-btn gi-x" aria-label="بستن">${giIco('close')}</button></div><div class="gi-sheet-b">${bodyHtml}</div></div>`;
  document.body.appendChild(o);
  requestAnimationFrame(()=>o.classList.add('open'));
  const close = ()=>{ o.classList.remove('open'); setTimeout(()=>o.remove(), 380); };
  o.querySelector('.gi-sheet-bd').onclick = close; o.querySelector('.gi-x').onclick = close;
  return {el:o, close};
}
const giSwitch = (key,title,sub,on)=>`<label class="gi-sw"><div class="gi-sw-t"><b>${title}</b><small>${sub}</small></div><input type="checkbox" data-set="${key}" ${on?'checked':''}><i class="gi-tog"></i></label>`;
const giCard = (icon,title,body,cls='')=>`<section class="gi-card ${cls}"><h4><span class="gi-ico">${giIco(icon)}</span>${title}</h4>${body}</section>`;
const GI_STATUS = {active:'فعال', expired:'منقضی', full:'تکمیل', revoked:'باطل'};

async function giLoadLinks(r){
  const box = $('#giLinks'); if(!box) return;
  try{
    const res = await (await fetch('index.php?action=list_invite_links&conversation_id=' + activeChatId)).json();
    if(!res.ok){ box.innerHTML = ''; return; }
    box.innerHTML = res.items.map(it=>{
      const url = giLinkUrl(it.code);
      const used = it.kind === 'primary' ? '' : `${toFa(String(it.used_count))} از ${it.usage_limit ? toFa(String(it.usage_limit)) : '∞'} نفر`;
      const exp = it.expires_at ? 'تا ' + jalaliLabel(String(it.expires_at).slice(0,10)) + '، ساعت ' + toFa(String(it.expires_at).slice(11,16)) : (it.kind==='primary' ? '' : 'بدون انقضا');
      const meta = [used, exp, it.requires_approval ? 'نیازمند تأیید' : ''].filter(Boolean).join(' · ');
      return `<div class="gi-link ${it.status}" data-id="${it.id}" data-url="${escapeHtml(url)}">
        <div class="gi-link-top"><b>${escapeHtml(it.title || 'بدون عنوان')}</b><span class="gi-chip ${it.status}">${GI_STATUS[it.status] || it.status}</span></div>
        ${meta ? `<div class="gi-link-meta">${meta}</div>` : ''}
        <div class="gi-link-url" dir="ltr">${escapeHtml(url)}</div>
        <div class="gi-link-act"><button type="button" data-a="copy">${giIco('copy')}کپی</button><button type="button" data-a="share">${giIco('share')}ارسال</button>${it.kind==='primary' && r.can_manage ? `<button type="button" data-a="toggle">${giIco('ban')}${it.status==='active' ? 'غیرفعال‌کردن' : 'فعال‌کردن'}</button><button type="button" data-a="regen">${giIco('plus')}لینک تازه</button>` : ''}${it.kind!=='primary' && it.status==='active' ? `<button type="button" data-a="revoke" class="danger">${giIco('ban')}ابطال</button>` : ''}</div>
      </div>`;
    }).join('') || '<div class="gi-empty">هنوز لینکی ساخته نشده</div>';
    box.querySelectorAll('.gi-link').forEach(el=>{
      const url = el.dataset.url, id = +el.dataset.id;
      el.querySelector('[data-a=copy]').onclick = async ()=>{ try{ await navigator.clipboard.writeText(url); toast('لینک کپی شد'); }catch(e){ toast('کپی ناموفق بود'); } };
      el.querySelector('[data-a=share]').onclick = ()=> giShare(url, r.title || 'دعوت به گروه');
      const tg = el.querySelector('[data-a=toggle]');
      if(tg) tg.onclick = async ()=>{
        const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId);
        try{
          const x = await (await fetch('index.php?action=toggle_invite_enabled', {method:'POST', body:fd})).json();
          if(x.ok){ $('#inviteEnabledToggle').checked = x.invite_enabled; toast(x.invite_enabled ? 'لینک فعال شد' : 'لینک غیرفعال شد'); giLoadLinks(r); }
          else toast(x.message || 'خطا رخ داد');
        }catch(e){ toast('خطا در ارتباط با سرور'); }
      };
      const rg = el.querySelector('[data-a=regen]');
      if(rg) rg.onclick = async ()=>{
        if(!(await uiConfirm('لینک قبلی از کار می‌افتد و یک لینک جدید ساخته می‌شود. ادامه می‌دهید؟'))) return;
        const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId);
        try{
          const x = await (await fetch('index.php?action=regenerate_invite_link', {method:'POST', body:fd})).json();
          if(x.ok){ $('#inviteLinkInput').value = location.origin + location.pathname + '?invite=' + x.invite_code; $('#inviteEnabledToggle').checked = true; toast('لینک جدید ساخته شد'); giLoadLinks(r); }
          else toast(x.message || 'خطا رخ داد');
        }catch(e){ toast('خطا در ارتباط با سرور'); }
      };
      const rv = el.querySelector('[data-a=revoke]');
      if(rv) rv.onclick = async ()=>{ if(!(await uiConfirm('این لینک باطل شود؟'))) return; const x = await giPost('revoke_invite_link', {link_id:id}); if(x.ok){ toast('لینک باطل شد'); giLoadLinks(r); } else toast(x.message || 'خطا رخ داد'); };
    });
  }catch(e){ box.innerHTML = ''; }
}
function giNewLinkSheet(r){
  const s = giSheet('لینک دعوت جدید', `
    <label class="gi-f"><span>عنوان (اختیاری)</span><input type="text" id="gnlTitle" maxlength="60" placeholder="مثلاً: تبلیغات اینستاگرام" autocomplete="off"></label>
    <label class="gi-f"><span>مدت اعتبار</span><select id="gnlExp"><option value="0">بدون انقضا</option><option value="1">۱ ساعت</option><option value="24">۱ روز</option><option value="168">۷ روز</option><option value="720">۳۰ روز</option></select></label>
    <label class="gi-f"><span>سقف تعداد عضو</span><select id="gnlLim"><option value="0">نامحدود</option><option value="1">۱ نفر</option><option value="10">۱۰ نفر</option><option value="50">۵۰ نفر</option><option value="100">۱۰۰ نفر</option><option value="1000">۱۰۰۰ نفر</option></select></label>
    ${giSwitch('gnlAppr','ورود با تأیید مدیر','هر کس با این لینک بیاید، اول درخواست می‌دهد',false)}
    <button type="button" class="auth-btn" id="gnlGo">ساخت لینک</button>`);
  s.el.querySelector('#gnlGo').onclick = async ()=>{
    const b = s.el.querySelector('#gnlGo'); b.disabled = true;
    const x = await giPost('create_invite_link', {title:s.el.querySelector('#gnlTitle').value, expire_hours:s.el.querySelector('#gnlExp').value, usage_limit:s.el.querySelector('#gnlLim').value, requires_approval:s.el.querySelector('[data-set=gnlAppr]').checked?'1':'0'});
    if(x.ok){ try{ await navigator.clipboard.writeText(giLinkUrl(x.code)); toast('لینک ساخته و کپی شد'); }catch(e){ toast('لینک ساخته شد'); } s.close(); giLoadLinks(r); }
    else { toast(x.message || 'خطا رخ داد'); b.disabled = false; }
  };
}
async function giLoadRequests(){
  const box = $('#giReqs'); if(!box) return;
  try{
    const res = await (await fetch('index.php?action=list_join_requests&conversation_id=' + activeChatId)).json();
    if(!res.ok){ box.innerHTML = ''; return; }
    box.innerHTML = res.items.map(it=>`<div class="gi-req" data-id="${it.id}">${avatarHTML({id:it.user_id, full_name:it.full_name, avatar_color:it.avatar_color, avatar_initials:it.avatar_initials, avatar_photo:it.avatar_photo}, 'sm')}
      <div class="gi-req-t"><b>${escapeHtml(it.full_name)}</b><small>${escapeHtml(it.link_title || 'درخواست مستقیم')} · ${toFa(String(it.time))}</small></div>
      <button type="button" class="gi-ok" data-d="approve">تأیید</button><button type="button" class="gi-no" data-d="decline">رد</button></div>`).join('') || '<div class="gi-empty">درخواستی در انتظار نیست</div>';
    box.querySelectorAll('.gi-req').forEach(el=>el.querySelectorAll('button').forEach(b=>b.onclick = async ()=>{
      el.classList.add('busy');
      const x = await giPost('handle_join_request', {request_id: el.dataset.id, decision: b.dataset.d});
      if(x.ok){ toast(b.dataset.d==='approve' ? 'عضو شد' : 'رد شد'); el.remove(); if(!box.querySelector('.gi-req')) giLoadRequests(); } else { toast(x.message || 'خطا رخ داد'); el.classList.remove('busy'); }
    }));
  }catch(e){ box.innerHTML = ''; }
}
async function giBansSheet(){
  const s = giSheet('مسدودشده‌ها', '<div class="gi-empty">در حال بارگذاری…</div>');
  const res = await (await fetch('index.php?action=list_bans&conversation_id=' + activeChatId)).json();
  const body = s.el.querySelector('.gi-sheet-b');
  if(!res.ok || !res.items.length){ body.innerHTML = '<div class="gi-empty">کسی مسدود نشده است</div>'; return; }
  body.innerHTML = res.items.map(it=>`<div class="gi-req" data-id="${it.id}">${avatarHTML(it,'sm')}<div class="gi-req-t"><b>${escapeHtml(it.full_name)}</b><small>${toFa(String(it.time))}</small></div><button type="button" class="gi-ok">رفع مسدودیت</button></div>`).join('');
  body.querySelectorAll('.gi-req').forEach(el=>el.querySelector('button').onclick = async ()=>{ const x = await giPost('unban_member', {user_id: el.dataset.id}); if(x.ok){ el.remove(); toast('مسدودیت برداشته شد'); } else toast(x.message || 'خطا رخ داد'); });
}
function giTransferSheet(r){
  const s = giSheet('انتقال مالکیت', `<p class="gi-note">مالک جدید کنترل کامل گروه را می‌گیرد و شما ادمین می‌مانید. این کار قابل بازگشت نیست.</p>` + r.members.filter(m=>m.id!==ME.id).map(m=>`<div class="gi-req" data-id="${m.id}">${avatarHTML(m,'sm')}<div class="gi-req-t"><b>${escapeHtml(m.full_name)}</b></div><button type="button" class="gi-ok">انتخاب</button></div>`).join(''));
  s.el.querySelectorAll('.gi-req').forEach(el=>el.querySelector('button').onclick = async ()=>{
    if(!(await uiConfirm('مالکیت به این کاربر منتقل شود؟'))) return;
    const x = await giPost('transfer_ownership', {user_id: el.dataset.id});
    if(x.ok){ s.close(); toast('مالکیت منتقل شد'); fetchChats(); openGroupInfo(); } else toast(x.message || 'خطا رخ داد');
  });
}
async function proEnhance(r){
  const isCh = r.type === 'channel', S = r.settings || {}, perms = r.my_permissions || {};
  const staff = !!r.is_staff, canSet = !!(r.can_manage || perms.edit_info), canLinks = staff && !!(r.can_manage || perms.add_members);
  const online = r.members.filter(m=>m.online).length, admins = r.members.filter(m=>m.role==='admin'||m.role==='moderator').length;
  const roleTxt = r.is_owner ? 'مالک' : (r.my_role==='admin' ? 'مدیر' : (r.my_role==='moderator' ? 'ناظر' : ''));
  const shareUrl = (isCh && r.username) ? (location.origin + location.pathname + '?c=' + r.username) : (r.invite_code && (staff || r.is_public) ? giLinkUrl(r.invite_code) : '');
  const hero = $('#giHeroExtra');
  hero.innerHTML = `
    <div class="gi-badges"><span class="gi-b">${isCh?'کانال':'گروه'}</span><span class="gi-b ${r.is_public?'pub':''}">${r.is_public?'عمومی':'خصوصی'}</span>${roleTxt?`<span class="gi-b me">${roleTxt}</span>`:''}${S.protected_content?'<span class="gi-b">محتوای محافظت‌شده</span>':''}</div>
    <div class="gi-stats"><div><b>${toFa(String(r.members.length))}</b><small>${isCh?'مشترک':'عضو'}</small></div><div><b>${toFa(String(online))}</b><small>آنلاین</small></div><div><b>${toFa(String(admins))}</b><small>مدیر</small></div></div>
    <div class="gi-actions">
      ${shareUrl?`<button type="button" data-a="share">${giIco('share')}<span>اشتراک‌گذاری</span></button>`:''}
      <button type="button" data-a="search">${giIco('search')}<span>جستجو</span></button>
      ${(r.can_manage)?`<button type="button" data-a="edit">${giIco('edit')}<span>ویرایش</span></button>`:''}
      ${(r.can_manage||perms.add_members||(!isCh&&S.perm_members_add))?`<button type="button" data-a="add">${giIco('adduser')}<span>${isCh?'مشترک':'عضو'}</span></button>`:''}
    </div>`;
  hero.querySelectorAll('button').forEach(b=>b.onclick = ()=>{
    const a = b.dataset.a;
    if(a==='share') giShare(shareUrl, r.title || '');
    else if(a==='search'){ closeAllFloating(); const sb = $('#searchInChatBtn'); if(sb) sb.click(); }
    else if(a==='edit') openGroupEdit(r);
    else if(a==='add') openContactsPanel('addmembers');
  });

  const cards = [];
  if(canSet && !isCh) cards.push(giCard('lock','مجوزهای اعضا',
    giSwitch('perm_members_send','ارسال پیام','اعضای عادی می‌توانند پیام بنویسند',S.perm_members_send) +
    giSwitch('perm_members_media','ارسال رسانه و فایل','عکس، ویدیو، فایل، استیکر و نظرسنجی',S.perm_members_media) +
    giSwitch('perm_members_add','افزودن عضو','اعضا می‌توانند دیگران را اضافه کنند',S.perm_members_add), 'perm'));
  if(canSet) cards.push(giCard('shield','امنیت و محتوا',
    giSwitch('join_approval','تأیید ورود','هر عضو تازه باید مورد تأیید مدیر باشد',S.join_approval) +
    giSwitch('protected_content','محتوای محافظت‌شده','جلوگیری از فوروارد پیام‌ها و کپی متن',S.protected_content) +
    giSwitch('reactions_enabled','واکنش‌ها','اعضا می‌توانند به پیام‌ها واکنش بدهند',S.reactions_enabled) +
    (isCh ? giSwitch('sign_messages','امضای پست‌ها','نام ارسال‌کننده زیر پست‌ها نمایش داده شود',S.sign_messages) : ''), 'sec'));
  if(canLinks) cards.push(giCard('link','لینک‌های دعوت',
    `<div id="giLinks" class="gi-links"><div class="gi-empty">در حال بارگذاری…</div></div><button type="button" class="gi-add" id="giNewLink">${giIco('plus')}ساخت لینک جدید با تنظیمات</button>`, 'links'));
  if(canLinks && (S.join_approval || r.pending_requests > 0)) cards.push(giCard('request','درخواست‌های عضویت' + (r.pending_requests ? ` <em class="gi-cnt">${toFa(String(r.pending_requests))}</em>` : ''), '<div id="giReqs" class="gi-links"><div class="gi-empty">در حال بارگذاری…</div></div>', 'reqs'));
  if(r.can_manage || r.is_owner) cards.push(giCard('crown','مدیریت پیشرفته',
    `${r.can_manage?`<button type="button" class="gi-row" id="giBans">${giIco('ban')}<span>مسدودشده‌ها</span></button>`:''}${r.is_owner?`<button type="button" class="gi-row" id="giTransfer">${giIco('crown')}<span>انتقال مالکیت</span></button>`:''}`, 'adv'));
  $('#giPro').innerHTML = cards.join('');

  $('#giPro').querySelectorAll('input[data-set]').forEach(inp=>{
    if(inp.dataset.set.startsWith('gnl')) return;
    inp.addEventListener('change', async ()=>{
      const key = inp.dataset.set, val = inp.checked;
      const x = await giPost('update_group_settings', {[key]: val ? '1' : '0'});
      if(x.ok){ if(groupInfoCache && groupInfoCache.settings) groupInfoCache.settings[key] = val; toast('ذخیره شد'); fetchChats(); }
      else { inp.checked = !val; toast(x.message || 'خطا رخ داد'); }
    });
  });
  if(canLinks){ giLoadLinks(r); $('#giNewLink').onclick = ()=> giNewLinkSheet(r); }
  if($('#giReqs')) giLoadRequests();
  if($('#giBans')) $('#giBans').onclick = giBansSheet;
  if($('#giTransfer')) $('#giTransfer').onclick = ()=> giTransferSheet(r);

  const listEl = $('#groupMembersList');
  let tools = $('#giMemberTools');
  if(!tools){ tools = document.createElement('div'); tools.id = 'giMemberTools'; listEl.parentNode.insertBefore(tools, listEl); }
  tools.innerHTML = `<div class="gi-search">${giIco('search')}<input type="text" id="giMemSearch" placeholder="جستجوی ${isCh?'مشترکین':'اعضا'}…" autocomplete="off" autocapitalize="off" spellcheck="false" name="mem_filter_q" data-lpignore="true" data-1p-ignore="true"></div>
    <div class="gi-chips"><button type="button" class="on" data-f="all">همه</button><button type="button" data-f="staff">مدیران</button><button type="button" data-f="online">آنلاین</button>${r.members.some(m=>m.restricted_until)?'<button type="button" data-f="restricted">محدود</button>':''}</div>`;
  let flt = 'all', q = '';
  const apply = ()=>{ listEl.querySelectorAll('.member-row').forEach(row=>{
    const okQ = !q || (row.dataset.name||'').includes(q);
    const okF = flt==='all' || (flt==='staff' && row.dataset.role!=='member') || (flt==='online' && row.dataset.online==='1') || (flt==='restricted' && row.dataset.restricted==='1');
    row.style.display = (okQ && okF) ? '' : 'none'; }); };
  tools.querySelector('#giMemSearch').oninput = e=>{ q = e.target.value.trim().toLowerCase(); apply(); };
  tools.querySelectorAll('.gi-chips button').forEach(b=>b.onclick = ()=>{ flt = b.dataset.f; tools.querySelectorAll('.gi-chips button').forEach(x=>x.classList.toggle('on', x===b)); apply(); });
}

async function openGroupInfo(){
  const chat = currentChat();
  if(!chat || !chat.is_group) return;
  try{
    const res = await fetch('index.php?action=get_conversation_info&conversation_id=' + activeChatId);
    const r = await res.json();
    if(!r.ok) return;
    groupInfoCache = r;
    const avWrap = document.createElement('div');
    avWrap.innerHTML = `<div class="avatar xl" style="background:${chat.avatar_color}">${ICONS.users}</div>`;
    const newAv = avWrap.firstElementChild; newAv.id = 'groupInfoAvatar';
    $('#groupInfoAvatar').replaceWith(newAv);
    $('#groupInfoName').textContent = r.title || 'گروه';
    const isChannelType = r.type === 'channel';
    $('#groupInfoSub').textContent = toFa(String(r.members.length)) + (isChannelType ? ' مشترک' : ' عضو');
    $('#groupMembersLabel').textContent = isChannelType ? 'مشترکین' : 'اعضا';
    $('#addMemberBtnLabel').textContent = isChannelType ? 'افزودن مشترک' : 'افزودن عضو';

    $('#groupDescEdit').style.display = 'none';
    if(r.description){
      $('#groupDescView').style.display = 'block';
      $('#groupDescView').textContent = r.description;
    } else {
      $('#groupDescView').style.display = 'none';
    }
    $('#groupDescView').onclick = () => { if(r.can_manage) openGroupEdit(r); };

    $('#addMemberBtn').style.display = (r.can_manage || (r.my_permissions && r.my_permissions.add_members)) ? 'flex' : 'none';
    $('#groupAdminTools').style.display = r.can_manage ? 'block' : 'none';
    if(r.can_manage){
      $('#inviteLinkInput').value = r.invite_code ? (location.origin + location.pathname + '?invite=' + r.invite_code) : 'در حال آماده‌سازی...';
      $('#inviteEnabledToggle').checked = r.invite_enabled;
      $('#isPublicToggle').checked = r.is_public;
      $('#slowModeSelect').value = String(r.slow_mode_seconds || 0);
      if(!r.invite_code){
        fetch('index.php?action=get_invite_link&conversation_id=' + activeChatId).then(res=>res.json()).then(ir=>{
          if(ir.ok) $('#inviteLinkInput').value = location.origin + location.pathname + '?invite=' + ir.invite_code;
        });
      }
      const isChannel = r.type === 'channel';
      $('#channelUsernameLabel').style.display = isChannel ? 'block' : 'none';
      $('#channelUsernameRow').style.display = isChannel ? 'flex' : 'none';
      if(isChannel) $('#channelUsernameInput').value = r.username || '';
      $('#adminLogList').style.display = 'none';
    }
    await refreshPinnedBanner();

    const listEl = $('#groupMembersList');
    listEl.innerHTML = '';
    r.members.forEach(m=>{
      const row = document.createElement('div');
      row.className = 'member-row';
      row.dataset.name = (m.full_name || '').toLowerCase(); row.dataset.role = m.role; row.dataset.online = m.online ? '1' : '0'; row.dataset.restricted = m.restricted_until ? '1' : '0';
      const dot = m.online ? '<div class="online-dot"></div>' : '';
      const canAct = (r.can_moderate || r.can_manage) && m.id !== ME.id && m.id !== r.owner_id;
      row.innerHTML = `${avatarHTML(m, 'sm')}
        <div style="flex:1;min-width:0"><div class="c-name">${escapeHtml(m.full_name)}${verifiedBadgeHtml(m.is_verified)}${m.id===ME.id?' (شما)':''}</div>${m.status_text?`<div class="c-sub${m.online?' on':''}">${escapeHtml(m.status_text)}</div>`:''}${m.id===r.owner_id?'<div class="role-badge gi-owner">مالک'+(m.admin_title?' · '+escapeHtml(m.admin_title):'')+'</div>':m.role==='admin'?'<div class="role-badge">'+(m.admin_title?escapeHtml(m.admin_title):'مدیر گروه')+'</div>':(m.role==='moderator'?'<div class="role-badge" style="color:var(--text-2)">ناظر</div>':'')}</div>
        ${canAct?`<button class="icon-btn member-actions" type="button">${ICONS.moreH}</button>`:''}`;
      if(m.restricted_until){ const cn = row.querySelector('.c-name'); if(cn) cn.insertAdjacentHTML('beforeend', ' <span class="gi-restricted">محدود</span>'); }
      if(m.id !== ME.id){
        row.style.cursor = 'pointer';
        row.addEventListener('click', ()=> openProfilePreview(m.id));
      }
      if(canAct){
        row.querySelector('.member-actions').addEventListener('click', (e)=>{
          e.stopPropagation();
          openMemberActionMenu(m, e.currentTarget);
        });
      }
      listEl.appendChild(row);
    });
    try{ await proEnhance(r); } catch(e){ console.error(e); }
    openPanel('#groupInfoPanel');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
}

$('#saveChannelUsernameBtn').addEventListener('click', async ()=>{
  const val = $('#channelUsernameInput').value.trim();
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('username', val);
  try{
    const res = await fetch('index.php?action=set_channel_username', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok) toast(val ? 'یوزرنیم ذخیره شد — لینک: ' + location.origin + location.pathname + '?c=' + r.username : 'یوزرنیم حذف شد');
    else toast(r.message || 'خطا رخ داد');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});

$('#openAdminLogBtn').addEventListener('click', async ()=>{
  const box = $('#adminLogList');
  if(box.style.display !== 'none'){ box.style.display = 'none'; return; }
  box.style.display = 'block';
  box.innerHTML = '<div style="padding:10px;text-align:center;color:var(--text-2);font-size:12.5px">در حال بارگذاری...</div>';
  try{
    const res = await fetch('index.php?action=get_admin_log&conversation_id=' + activeChatId);
    const r = await res.json();
    if(!r.ok || !r.items.length){ box.innerHTML = '<div style="padding:10px;text-align:center;color:var(--text-2);font-size:12.5px">تاریخچه‌ای ثبت نشده</div>'; return; }
    box.innerHTML = r.items.map(it=>{
      const target = it.target_name ? ' — ' + escapeHtml(it.target_name) : '';
      return `<div class="admin-log-row"><div class="alog-main">${escapeHtml(it.actor_name)} • ${escapeHtml(it.label)}${target}</div><div class="alog-time">${toFa(it.time)}</div></div>`;
    }).join('');
  } catch(e){ box.innerHTML = '<div style="padding:10px;text-align:center;color:var(--text-2);font-size:12.5px">خطا در بارگذاری</div>'; }
});

$('#copyInviteBtn').addEventListener('click', async ()=>{
  const val = $('#inviteLinkInput').value;
  try{ await navigator.clipboard.writeText(val); toast('لینک کپی شد'); } catch(e){ toast('کپی ناموفق بود'); }
});
$('#regenInviteBtn').addEventListener('click', async ()=>{
  if(!(await uiConfirm('لینک قبلی از کار می‌افتد و یک لینک جدید ساخته می‌شود. ادامه می‌دهید؟'))) return;
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId);
  try{
    const res = await fetch('index.php?action=regenerate_invite_link', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok){ $('#inviteLinkInput').value = location.origin + location.pathname + '?invite=' + r.invite_code; $('#inviteEnabledToggle').checked = true; toast('لینک جدید ساخته شد'); }
    else toast(r.message || 'خطا رخ داد');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});
$('#inviteEnabledToggle').addEventListener('change', async (e)=>{
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId);
  try{
    const res = await fetch('index.php?action=toggle_invite_enabled', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok) e.target.checked = r.invite_enabled;
    else { e.target.checked = !e.target.checked; toast(r.message || 'خطا رخ داد'); }
  } catch(err){ e.target.checked = !e.target.checked; }
});
$('#isPublicToggle').addEventListener('change', async (e)=>{
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId);
  try{
    const res = await fetch('index.php?action=toggle_public', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok){ e.target.checked = r.is_public; toast(r.is_public ? 'در دایرکتوری عمومی نمایش داده می‌شود' : 'از دایرکتوری عمومی حذف شد'); }
    else { e.target.checked = !e.target.checked; toast(r.message || 'خطا رخ داد'); }
  } catch(err){ e.target.checked = !e.target.checked; }
});
$('#slowModeSelect').addEventListener('change', async (e)=>{
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('seconds', e.target.value);
  try{
    const res = await fetch('index.php?action=set_slow_mode', {method:'POST', body:fd});
    const r = await res.json();
    toast(r.ok ? 'حالت آهسته به‌روزرسانی شد' : (r.message || 'خطا رخ داد'));
  } catch(err){ toast('خطا در ارتباط با سرور'); }
});

$('#openGroupStatsBtn').addEventListener('click', async ()=>{
  const body = $('#groupStatsBody');
  body.innerHTML = `<div style="padding:30px 10px;text-align:center;color:var(--text-2);font-size:13px">در حال بارگذاری...</div>`;
  $('#groupStatsModal').classList.add('open');
  try{
    const res = await fetch('index.php?action=get_conversation_stats&conversation_id=' + activeChatId);
    const r = await res.json();
    if(!r.ok){ body.innerHTML = `<div style="padding:30px 10px;text-align:center;color:var(--text-2);font-size:13px">${r.message||'خطا در دریافت آمار'}</div>`; return; }
    const maxMsg = Math.max(1, ...r.days.map(d=>d.messages));
    const barsHtml = r.days.map(d => `<div class="mini-chart-col"><div class="mini-chart-bar" style="height:${Math.round(d.messages/maxMsg*100)}%" title="${d.messages} پیام در ${d.date}"></div></div>`).join('');
    const labelsHtml = r.days.map((d,i) => `<span>${i%3===0 ? toFa(String(new Date(d.date).getDate())) : ''}</span>`).join('');
    const topHtml = r.top_senders.length ? r.top_senders.map(s => `<div class="top-sender-row"><span>${escapeHtml(s.full_name)}</span><b>${toFa(String(s.cnt))} پیام</b></div>`).join('') : `<div style="color:var(--text-2);font-size:12.5px;padding:8px 0">هنوز پیامی ثبت نشده</div>`;
    body.innerHTML = `
      <div class="stat-summary-row">
        <div class="stat-summary-card"><div class="num">${toFa(String(r.total_members))}</div><div class="lbl">عضو</div></div>
        <div class="stat-summary-card"><div class="num">${toFa(String(r.total_messages))}</div><div class="lbl">پیام کل</div></div>
      </div>
      <div style="font-size:12.5px;color:var(--text-2);margin-bottom:8px">پیام‌های ۱۴ روز اخیر</div>
      <div class="mini-chart">${barsHtml}</div>
      <div class="mini-chart-labels">${labelsHtml}</div>
      <div style="font-size:12.5px;color:var(--text-2);margin-bottom:4px">پرفعالیت‌ترین اعضا</div>
      ${topHtml}
    `;
  } catch(e){ body.innerHTML = `<div style="padding:30px 10px;text-align:center;color:var(--text-2);font-size:13px">خطا در ارتباط با سرور</div>`; }
});
$('#groupStatsClose').addEventListener('click', ()=> $('#groupStatsModal').classList.remove('open'));
$('#groupStatsModal').addEventListener('click', (e)=>{ if(e.target === $('#groupStatsModal')) $('#groupStatsModal').classList.remove('open'); });

async function openThreadView(messageId){
  const body = $('#threadModalBody');
  body.innerHTML = `<div style="padding:30px 10px;text-align:center;color:var(--text-2);font-size:13px">در حال بارگذاری...</div>`;
  $('#threadModal').classList.add('open');
  try{
    const res = await fetch('index.php?action=get_thread&message_id=' + messageId);
    const r = await res.json();
    if(!r.ok){ body.innerHTML = `<div style="padding:30px 10px;text-align:center;color:var(--text-2);font-size:13px">پاسخ‌ها یافت نشد</div>`; return; }
    const rootText = r.root.is_deleted ? 'این پیام حذف شد' : (r.root.body || (r.root.type==='text' ? '' : 'پیوست'));
    let html = `<div class="thread-root-box">
      <div class="tr-sender">${escapeHtml(r.root.sender_name)}</div>
      <div class="tr-body">${escapeHtml(rootText)}</div>
      <div class="tr-time">${escapeHtml(r.root.time)}</div>
    </div>`;
    html += r.replies.map(rp => `
      <div class="thread-reply-item">
        <div class="tr-sender">${escapeHtml(rp.sender_name)}</div>
        <div class="tr-body">${escapeHtml(rp.is_deleted ? 'این پیام حذف شد' : (rp.body || 'پیوست'))}</div>
        <div class="tr-time">${escapeHtml(rp.time)}</div>
      </div>`).join('');
    body.innerHTML = html;
  } catch(e){ body.innerHTML = `<div style="padding:30px 10px;text-align:center;color:var(--text-2);font-size:13px">خطا در ارتباط با سرور</div>`; }
}
$('#threadModalClose').addEventListener('click', ()=> $('#threadModal').classList.remove('open'));
$('#threadModal').addEventListener('click', (e)=>{ if(e.target === $('#threadModal')) $('#threadModal').classList.remove('open'); });

let directoryDebounce = null;
function openDirectoryPanel(){
  closeAllFloating();
  $('#directorySearchInput').value = '';
  openPanel('#directoryPanel');
  loadDirectory('');
}
async function loadDirectory(q){
  const listEl = $('#directoryList');
  listEl.innerHTML = `<div style="padding:40px 20px;text-align:center;color:var(--text-2);font-size:13px">در حال بارگذاری...</div>`;
  try{
    const res = await fetch('index.php?action=get_directory' + (q ? ('&q=' + encodeURIComponent(q)) : ''));
    const r = await res.json();
    if(!r.ok || !r.items.length){
      listEl.innerHTML = `<div style="padding:40px 20px;text-align:center;color:var(--text-2);font-size:13px">${q ? 'نتیجه‌ای یافت نشد' : 'هنوز هیچ گروه/کانال عمومی‌ای ثبت نشده'}</div>`;
      return;
    }
    listEl.innerHTML = '';
    r.items.forEach(item=>{
      const row = document.createElement('div');
      row.className = 'contact-row';
      const typeLabel = item.type === 'channel' ? 'کانال' : 'گروه';
      const usernameTag = item.username ? ` · <span dir="ltr" style="color:var(--accent)">@${escapeHtml(item.username)}</span>` : '';
      row.innerHTML = `
        <div class="avatar sm" style="background:${item.avatar_color}">${item.type==='channel' ? ICONS.channel || '' : ICONS.users}</div>
        <div style="flex:1;min-width:0">
          <div class="c-name">${escapeHtml(item.title || typeLabel)}</div>
          <div class="c-sub">${typeLabel} · ${toFa(String(item.member_count))} عضو${usernameTag}${item.description ? ' · ' + escapeHtml(item.description) : ''}</div>
        </div>
        <button class="mini-btn" type="button" ${item.is_member ? 'disabled style="opacity:.5"' : ''}>${item.is_member ? 'عضو هستید' : 'عضویت'}</button>`;
      if(!item.is_member){
        row.querySelector('.mini-btn').addEventListener('click', async (e)=>{
          e.stopPropagation();
          const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', item.id);
          try{
            const res2 = await fetch('index.php?action=join_public', {method:'POST', body:fd});
            const r2 = await res2.json();
            if(r2.ok){ closeAllFloating(); toast('عضو شدید'); await fetchChats(); openChat(r2.conversation_id); }
            else toast(r2.message || 'خطا رخ داد');
          } catch(err){ toast('خطا در ارتباط با سرور'); }
        });
      }
      listEl.appendChild(row);
    });
  } catch(e){
    listEl.innerHTML = `<div style="padding:40px 20px;text-align:center;color:var(--text-2);font-size:13px">خطا در ارتباط با سرور</div>`;
  }
}
$('#directorySearchInput').addEventListener('input', (e)=>{
  clearTimeout(directoryDebounce);
  directoryDebounce = setTimeout(()=> loadDirectory(e.target.value.trim()), 300);
});
$('#closeDirectory').addEventListener('click', closeAllFloating);

function openGroupEdit(r){
  $('#groupDescView').style.display = 'none';
  $('#groupDescEdit').style.display = 'block';
  $('#groupTitleInput').value = r.title || '';
  $('#groupDescInput').value = r.description || '';
}
$('#saveGroupInfoBtn').addEventListener('click', async ()=>{
  const title = $('#groupTitleInput').value.trim();
  if(!title){ toast('نام گروه را وارد کنید'); return; }
  const fd = new FormData();
  fd.append('csrf', csrf); fd.append('conversation_id', activeChatId);
  fd.append('title', title); fd.append('description', $('#groupDescInput').value.trim());
  try{
    const res = await fetch('index.php?action=update_group_info', {method:'POST', body:fd});
    const r = await res.json();
    if(!r.ok){ toast(r.message || 'خطا رخ داد'); return; }
    toast('اطلاعات گروه ذخیره شد');
    await fetchChats();
    openGroupInfo();
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});

const GI_ICON_MUTE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 5 6 9H3v6h3l5 4z"/><line x1="22" y1="9" x2="16" y2="15"/><line x1="16" y1="9" x2="22" y2="15"/></svg>';
function openMemberActionMenu(m, anchorEl){
  const rect = anchorEl.getBoundingClientRect();
  const menu = $('#contextMenu');
  const perms = m.permissions || {add_members:false, pin:false, delete_others:false, edit_info:false};
  const isAdminMe = !!(groupInfoCache && groupInfoCache.can_manage), isOwnerMe = !!(groupInfoCache && groupInfoCache.is_owner), canModMe = !!(groupInfoCache && groupInfoCache.can_moderate);
  const roleButtons = !isAdminMe ? '' : [
    m.role !== 'admin' ? `<button data-a="role" data-role="admin">${ICONS.crown}ارتقا به مدیر ارشد</button>` : '',
    `<button data-a="moderator-toggle">${ICONS.shield || ICONS.users}${m.role==='moderator' ? 'ویرایش دسترسی‌های ناظر' : 'تنظیم به‌عنوان ناظر'}</button>`,
    m.role !== 'member' ? `<button data-a="role" data-role="member">${ICONS.users}حذف مدیریت (عضو عادی)</button>` : '',
  ].filter(Boolean).join('');
  const modButtons = canModMe && m.role !== 'admin' ? `
    <div class="menu-sep">محدودسازی ارسال پیام</div>
    <button data-a="restrict" data-min="60">${GI_ICON_MUTE}بی‌صدا ۱ ساعت</button>
    <button data-a="restrict" data-min="1440">${GI_ICON_MUTE}بی‌صدا ۱ روز</button>
    <button data-a="restrict" data-min="10080">${GI_ICON_MUTE}بی‌صدا ۱ هفته</button>
    <button data-a="restrict" data-min="-1">${GI_ICON_MUTE}بی‌صدا برای همیشه</button>
    ${m.restricted_until ? `<button data-a="restrict" data-min="0">${ICONS.users}رفع محدودیت</button>` : ''}` : '';
  const ownerButtons = isOwnerMe && m.role !== 'member' ? `<button data-a="title">${ICONS.crown}تعیین عنوان مدیر</button>` : '';
  menu.innerHTML = `
    ${roleButtons}
    ${ownerButtons}
    ${modButtons}
    <div id="modPermsBox" style="display:none;padding:10px 14px 4px;border-top:1px solid var(--border)">
      <label class="mini-toggle" style="display:flex;gap:6px;padding:5px 0"><input type="checkbox" id="permAddMembers" ${perms.add_members?'checked':''}> افزودن عضو</label>
      <label class="mini-toggle" style="display:flex;gap:6px;padding:5px 0"><input type="checkbox" id="permPin" ${perms.pin?'checked':''}> سنجاق‌کردن پیام</label>
      <label class="mini-toggle" style="display:flex;gap:6px;padding:5px 0"><input type="checkbox" id="permDeleteOthers" ${perms.delete_others?'checked':''}> حذف پیام دیگران</label>
      <label class="mini-toggle" style="display:flex;gap:6px;padding:5px 0"><input type="checkbox" id="permEditInfo" ${perms.edit_info?'checked':''}> ویرایش اطلاعات گروه</label>
      <button class="mini-btn" id="applyModPerms" type="button" style="width:100%;margin-top:6px">اعمال</button>
    </div>
    ${isAdminMe ? `<button data-a="remove" class="danger">${ICONS.trash}حذف از گروه</button><button data-a="ban" class="danger">${ICONS.trash}اخراج و مسدود کردن</button>` : ''}
  `;
  positionContextMenu(menu, rect.top, window.innerWidth - rect.right + 40);
  menu.classList.add('open');
  const applyModeratorRole = async () => {
    const fd = new FormData();
    fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('user_id', m.id); fd.append('role', 'moderator');
    fd.append('perm_add_members', $('#permAddMembers').checked ? '1' : '0');
    fd.append('perm_pin', $('#permPin').checked ? '1' : '0');
    fd.append('perm_delete_others', $('#permDeleteOthers').checked ? '1' : '0');
    fd.append('perm_edit_info', $('#permEditInfo').checked ? '1' : '0');
    const res = await fetch('index.php?action=update_member_role', {method:'POST', body:fd});
    const r = await res.json();
    menu.classList.remove('open');
    if(r.ok) openGroupInfo(); else toast(r.message || 'خطا رخ داد');
  };
  menu.querySelectorAll('button').forEach(btn=>{
    btn.onclick = async (e)=>{
      e.stopPropagation();
      if(btn.dataset.a === 'moderator-toggle'){
        const box = $('#modPermsBox');
        box.style.display = box.style.display === 'none' ? 'block' : 'none';
        return;
      }
      if(btn.id === 'applyModPerms'){ await applyModeratorRole(); return; }
      menu.classList.remove('open');
      if(btn.dataset.a === 'restrict'){
        const x = await giPost('restrict_member', {user_id: m.id, minutes: btn.dataset.min});
        if(x.ok){ toast(btn.dataset.min === '0' ? 'محدودیت برداشته شد' : 'عضو محدود شد'); fetchChats(); openGroupInfo(); } else toast(x.message || 'خطا رخ داد');
      } else if(btn.dataset.a === 'ban'){
        if(!(await uiConfirm(m.full_name + ' از گروه اخراج و مسدود شود؟ دیگر نمی‌تواند با لینک یا جستجو برگردد.', {danger:true, okText:'ادامه'}))) return;
        const x = await giPost('ban_member', {user_id: m.id});
        if(x.ok){ toast('مسدود شد'); openGroupInfo(); } else toast(x.message || 'خطا رخ داد');
      } else if(btn.dataset.a === 'title'){
        const title = await uiPrompt('عنوان مدیر (مثلاً «سرپرست»، حداکثر ۳۲ حرف؛ خالی = حذف):', {title:'عنوان مدیر', value:m.admin_title || '', okText:'ذخیره', maxLength:30});
        if(title === null) return;
        const x = await giPost('set_admin_title', {user_id: m.id, title});
        if(x.ok){ toast('ذخیره شد'); openGroupInfo(); } else toast(x.message || 'خطا رخ داد');
      } else if(btn.dataset.a === 'role'){
        const fd = new FormData();
        fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('user_id', m.id);
        fd.append('role', btn.dataset.role);
        const res = await fetch('index.php?action=update_member_role', {method:'POST', body:fd});
        const r = await res.json();
        if(!r.ok) toast(r.message || 'خطا رخ داد');
        openGroupInfo();
      } else if(btn.dataset.a === 'remove'){
        if(!(await uiConfirm(m.full_name + ' از گروه حذف شود؟', {danger:true, okText:'ادامه'}))) return;
        const fd = new FormData();
        fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('user_id', m.id);
        await fetch('index.php?action=remove_group_member', {method:'POST', body:fd});
        openGroupInfo();
      }
    };
  });
}

$('#addMemberBtn').addEventListener('click', ()=> openContactsPanel('addmembers'));
$('#closeGroupInfo').addEventListener('click', closeAllFloating);
$('#leaveGroupBtn').addEventListener('click', async ()=>{
  if(!activeChatId || !(await uiConfirm('از این گروه خارج شوید؟'))) return;
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('conversation_id', activeChatId);
  try{
    const res = await fetch('index.php?action=leave_group', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok){
      closeAllFloating();
      activeChatId = null;
      chatWindow.style.display='none';
      emptyState.style.display='flex';
      appEl.classList.remove('chat-open');
      fetchChats();
    } else toast(r.message || 'خطا رخ داد');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});

function openSettingsPanel(){
  const avWrap = document.createElement('div');
  avWrap.innerHTML = avatarHTML({avatar_color: ME.avatar_color, avatar_initials: initialsOf(ME.full_name), avatar_photo: ME.avatar_photo}, 'xl');
  const newAv = avWrap.firstElementChild; newAv.id = 'profileAvatar';
  $('#profileAvatar').replaceWith(newAv);
  $('#profileName').value = ME.full_name;
  $('#profileUsername').value = ME.username || '';
  $('#profileBio').value = ME.bio;
  $('#profileHeroName').textContent = ME.full_name || '';
  $('#profileHeroBio').textContent = ME.bio || '';
  $('#profileHeroBio').style.display = ME.bio ? '' : 'none';
  loadProfilePhotos();
  $('#darkSwitch').classList.toggle('on', ME.theme_mode==='dark');
  $('#autoThemeSwitch').classList.toggle('on', ME.theme_auto);
  $('#manualDarkRow').style.opacity = ME.theme_auto ? '.5' : '1';
  $('#manualDarkRow').style.pointerEvents = ME.theme_auto ? 'none' : '';
  document.querySelectorAll('.theme-swatch').forEach(sw=> sw.classList.toggle('selected', sw.dataset.theme===ME.theme_accent));

  document.querySelectorAll('#lastSeenPrivacySeg .seg-btn').forEach(b=> b.classList.toggle('active', b.dataset.val===ME.last_seen_privacy));
  document.querySelectorAll('#avatarPrivacySeg .seg-btn').forEach(b=> b.classList.toggle('active', b.dataset.val===ME.avatar_privacy));
  document.querySelectorAll('#fontSizeSeg .seg-btn').forEach(b=> b.classList.toggle('active', b.dataset.val===ME.font_size));
  document.querySelectorAll('#wallpaperRow .wp-swatch').forEach(w=> w.classList.toggle('selected', w.dataset.wp===ME.wallpaper));
  $('#muteAllSwitch').classList.toggle('on', ME.mute_all);
  $('#notifSoundSwitch').classList.toggle('on', ME.notif_sound);
  $('#notifPreviewSwitch').classList.toggle('on', ME.notif_preview);
  $('#autoDownloadSwitch').classList.toggle('on', ME.auto_download_media);
  refreshBlockedCount();
  getPushSubscriptionState().then(updatePushUI);
  if(window.matchMedia('(display-mode: standalone)').matches){
    $('#pwaInstalledRow').style.display = 'flex';
  } else if(deferredInstallPrompt){
    $('#pwaInstallRow').style.display = 'flex';
  }

  document.querySelectorAll('.settings-tab-btn').forEach(b=>b.classList.toggle('active', b.dataset.tab==='profile'));
  document.querySelectorAll('.settings-tab-page').forEach(p=>{ p.style.display = p.dataset.page==='profile' ? '' : 'none'; });

  openPanel('#settingsPanel');
}
$('#closeSettings').addEventListener('click', closeAllFloating);

document.querySelectorAll('.settings-tab-btn').forEach(btn=>{
  btn.addEventListener('click', ()=>{
    document.querySelectorAll('.settings-tab-btn').forEach(b=>b.classList.toggle('active', b===btn));
    document.querySelectorAll('.settings-tab-page').forEach(p=> p.style.display = (p.dataset.page===btn.dataset.tab) ? '' : 'none');
  });
});

async function persistSettings(){
  const fd = new FormData();
  fd.append('csrf', csrf);
  fd.append('full_name', ME.full_name); fd.append('bio', ME.bio);
  fd.append('theme_accent', ME.theme_accent); fd.append('theme_mode', ME.theme_mode); fd.append('theme_auto', ME.theme_auto ? '1' : '0');
  fd.append('last_seen_privacy', ME.last_seen_privacy); fd.append('avatar_privacy', ME.avatar_privacy);
  fd.append('notif_sound', ME.notif_sound ? '1' : '0'); fd.append('notif_preview', ME.notif_preview ? '1' : '0');
  fd.append('mute_all', ME.mute_all ? '1' : '0');
  fd.append('font_size', ME.font_size); fd.append('wallpaper', ME.wallpaper);
  fd.append('auto_download_media', ME.auto_download_media ? '1' : '0');
  try{ await fetch('index.php?action=update_profile', {method:'POST', body:fd}); } catch(e){}
}
const persistTheme = persistSettings;

function toggleThemeMode(){
  ME.theme_mode = ME.theme_mode==='light' ? 'dark' : 'light';
  ME.theme_auto = false;
  applyTheme();
  const darkSw = $('#darkSwitch'); if(darkSw) darkSw.classList.toggle('on', ME.theme_mode==='dark');
  const autoSw = $('#autoThemeSwitch'); if(autoSw) autoSw.classList.remove('on');
  persistSettings();
}
$('#themeQuickToggle').addEventListener('click', toggleThemeMode);

$('#darkSwitch').addEventListener('click', async ()=>{
  ME.theme_mode = ME.theme_mode==='light' ? 'dark' : 'light';
  $('#darkSwitch').classList.toggle('on', ME.theme_mode==='dark');
  applyTheme();
  await persistSettings();
});
document.querySelectorAll('.theme-swatch').forEach(sw=>{
  sw.addEventListener('click', async ()=>{
    document.querySelectorAll('.theme-swatch').forEach(s=>s.classList.remove('selected'));
    sw.classList.add('selected');
    ME.theme_accent = sw.dataset.theme;
    applyTheme();
    await persistSettings();
  });
});
$('#saveUsernameBtn').addEventListener('click', async ()=>{
  const val = $('#profileUsername').value.trim().replace(/^@/, '');
  if(!val){ toast('آیدی کاربری را وارد کنید'); return; }
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('username', val);
  try{
    const res = await fetch('index.php?action=set_username', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok){ ME.username = r.username; $('#profileUsername').value = r.username; toast('آیدی کاربری ذخیره شد'); }
    else toast(r.message || 'خطا رخ داد');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});
(function(){
  let unlinkProv = null;
  const box = $('#oauthUnlinkBox');
  document.querySelectorAll('.oauth-unlink').forEach(b=> b.addEventListener('click', ()=>{
    unlinkProv = b.dataset.provider;
    $('#oauthUnlinkLbl').textContent = 'رمز عبور فعلی (برای قطع اتصال ' + (unlinkProv === 'google' ? 'Google' : 'Discord') + ')';
    box.style.display = 'block'; $('#oauthUnlinkPw').value = ''; $('#oauthUnlinkPw').focus();
  }));
  const go = $('#oauthUnlinkGo');
  if(go) go.addEventListener('click', async ()=>{
    const fd = new FormData(); fd.append('csrf', csrf); fd.append('provider', unlinkProv); fd.append('current', $('#oauthUnlinkPw').value);
    try{
      const r = await (await fetch('index.php?action=oauth_unlink', {method:'POST', body:fd})).json();
      if(r.ok){ toast('اتصال قطع شد'); const row = document.querySelector('[data-oauth-row="'+unlinkProv+'"]'); if(row){ location.reload(); } }
      else toast(r.message || 'خطا رخ داد');
    }catch(e){ toast('خطا در ارتباط با سرور'); }
  });
  const pb = $('#pwChangeBtn');
  if(pb) pb.addEventListener('click', async ()=>{
    const fd = new FormData(); fd.append('csrf', csrf);
    fd.append('current', $('#pwCur').value); fd.append('password', $('#pwNew').value); fd.append('password2', $('#pwNew2').value);
    pb.disabled = true;
    try{
      const r = await (await fetch('index.php?action=change_password', {method:'POST', body:fd})).json();
      toast(r.message || (r.ok ? 'رمز عبور تغییر کرد' : 'خطا رخ داد'));
      if(r.ok){ $('#pwCur').value = $('#pwNew').value = $('#pwNew2').value = ''; }
      else if(r.field){ const m = {current:'#pwCur', password:'#pwNew', password2:'#pwNew2'}[r.field]; if(m) $(m).focus(); }
    }catch(e){ toast('خطا در ارتباط با سرور'); }
    pb.disabled = false;
  });
  const q = new URLSearchParams(location.search);
  if(q.get('linked')){ setTimeout(()=> toast('حساب متصل شد'), 400); history.replaceState(null, '', 'index.php'); }
  else if(q.get('oauth_error')){ setTimeout(()=> toast('اتصال حساب انجام نشد؛ دوباره تلاش کنید'), 400); history.replaceState(null, '', 'index.php'); }
})();
$('#saveProfileBtn').addEventListener('click', async ()=>{
  const name = $('#profileName').value.trim();
  if(name.length < 2){ toast('نام را کامل وارد کنید'); return; }
  ME.full_name = name; ME.bio = $('#profileBio').value.trim();
  try{
    const fd = new FormData();
    fd.append('csrf', csrf); fd.append('full_name', name); fd.append('bio', ME.bio);
    fd.append('theme_accent', ME.theme_accent); fd.append('theme_mode', ME.theme_mode);
    const res = await fetch('index.php?action=update_profile', {method:'POST', body:fd});
    const r = await res.json();
    if(!r.ok){ toast('ذخیره ناموفق بود'); return; }
    ME.full_name = r.full_name; ME.bio = r.bio;
    $('#profileHeroName').textContent = ME.full_name || '';
    $('#profileHeroBio').textContent = ME.bio || '';
    $('#profileHeroBio').style.display = ME.bio ? '' : 'none';
    toast('تغییرات ذخیره شد');
    fetchChats();
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});

function wireSeg(containerId, meKey, onAfter){
  document.querySelectorAll('#'+containerId+' .seg-btn').forEach(btn=>{
    btn.addEventListener('click', async ()=>{
      document.querySelectorAll('#'+containerId+' .seg-btn').forEach(b=>b.classList.remove('active'));
      btn.classList.add('active');
      ME[meKey] = btn.dataset.val;
      if(onAfter) onAfter();
      await persistSettings();
    });
  });
}
wireSeg('lastSeenPrivacySeg', 'last_seen_privacy');
wireSeg('avatarPrivacySeg', 'avatar_privacy');
wireSeg('fontSizeSeg', 'font_size', applyTheme);

async function loadProfilePhotos(){
  const gal = $('#photoGallery');
  gal.innerHTML = `<div style="color:var(--text-2);font-size:12.5px;padding:8px 0">در حال بارگذاری...</div>`;
  try{
    const res = await fetch('index.php?action=get_profile_photos');
    const r = await res.json();
    renderProfilePhotos(r.ok ? r.photos : []);
  } catch(e){ renderProfilePhotos([]); }
}
function renderProfilePhotos(photos){
  const gal = $('#photoGallery');
  gal.innerHTML = '';
  photos.forEach(p=>{
    const tile = document.createElement('div');
    tile.className = 'photo-thumb' + (p.is_main ? ' main' : '');
    tile.innerHTML = `<img src="${escapeAttr(p.path)}" alt="">
      ${p.is_main ? '<span class="main-badge">اصلی</span>' : ''}
      <button class="del-btn" type="button" data-id="${p.id}">${ICONS.close}</button>`;
    tile.addEventListener('click', async (e)=>{
      if(e.target.closest('.del-btn')) return;
      if(p.is_main) return;
      try{
        const fd = new FormData(); fd.append('csrf', csrf); fd.append('photo_id', p.id);
        const res = await fetch('index.php?action=set_main_profile_photo', {method:'POST', body:fd});
        const r = await res.json();
        if(r.ok){ ME.avatar_photo = p.path; applyTheme(); fetchChats(); loadProfilePhotos();
          const avWrap = document.createElement('div');
          avWrap.innerHTML = avatarHTML({avatar_color: ME.avatar_color, avatar_initials: initialsOf(ME.full_name), avatar_photo: ME.avatar_photo}, 'xl');
          const newAv = avWrap.firstElementChild; newAv.id = 'profileAvatar';
          $('#profileAvatar').replaceWith(newAv);
        }
      } catch(err){ toast('خطا در ارتباط با سرور'); }
    });
    tile.querySelector('.del-btn').addEventListener('click', async (e)=>{
      e.stopPropagation();
      if(!(await uiConfirm('این عکس حذف شود؟', {danger:true, okText:'ادامه'}))) return;
      try{
        const fd = new FormData(); fd.append('csrf', csrf); fd.append('photo_id', p.id);
        const res = await fetch('index.php?action=delete_profile_photo', {method:'POST', body:fd});
        const r = await res.json();
        if(r.ok){
          if(p.is_main){ ME.avatar_photo = r.new_main || null; applyTheme(); fetchChats(); }
          loadProfilePhotos();
        }
      } catch(err){ toast('خطا در ارتباط با سرور'); }
    });
    gal.appendChild(tile);
  });
  if(photos.length < 12){
    const addTile = document.createElement('div');
    addTile.className = 'photo-thumb add-tile';
    addTile.innerHTML = ICONS.plus || '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>';
    addTile.addEventListener('click', ()=> $('#photoUploadInput').click());
    gal.appendChild(addTile);
  }
}
$('#photoUploadInput').addEventListener('change', async (e)=>{
  const file = e.target.files[0];
  e.target.value = '';
  if(!file) return;
  showUploadProgress(file, 'در حال آپلود عکس پروفایل...');
  try{
    const compressed = await compressImage(file, 1000, 0.85);
    const fd = new FormData();
    fd.append('csrf', csrf); fd.append('photo', compressed);
    const r = await uploadWithProgress('index.php?action=upload_profile_photo', fd, updateUploadProgress);
    hideUploadProgress();
    if(!r.ok){ toast(r.message || 'آپلود ناموفق بود'); return; }
    if(r.photo.is_main){ ME.avatar_photo = r.photo.path; applyTheme(); fetchChats(); }
    loadProfilePhotos();
  } catch(err){ hideUploadProgress(); toast('خطا در ارتباط با سرور'); }
});

async function refreshBlockedCount(){
  try{
    const res = await fetch('index.php?action=get_blocked_users');
    const r = await res.json();
    if(r.ok) $('#blockedCountSub').textContent = r.users.length ? (toFa(String(r.users.length)) + ' کاربر مسدود') : 'مشاهده لیست';
  } catch(e){}
}
async function openBlockedPanel(){
  const list = $('#blockedListEl');
  list.innerHTML = `<div style="padding:30px;text-align:center;color:var(--text-2)">در حال بارگذاری...</div>`;
  openPanel('#blockedPanel');
  try{
    const res = await fetch('index.php?action=get_blocked_users');
    const r = await res.json();
    if(!r.ok || !r.users.length){ list.innerHTML = `<div style="padding:30px;text-align:center;color:var(--text-2)">هیچ کاربری مسدود نشده</div>`; return; }
    list.innerHTML = '';
    r.users.forEach(u=>{
      const row = document.createElement('div');
      row.className = 'contact-row';
      row.innerHTML = `${avatarHTML(u)}
        <div style="flex:1;min-width:0"><div class="c-name">${escapeHtml(u.full_name)}</div></div>
        <button class="auth-btn" style="width:auto;padding:8px 14px;font-size:12.5px;margin:0" data-id="${u.id}">رفع مسدودیت</button>`;
      row.querySelector('button').addEventListener('click', async (e)=>{
        e.stopPropagation();
        const fd = new FormData(); fd.append('csrf', csrf); fd.append('user_id', u.id);
        await fetch('index.php?action=toggle_block', {method:'POST', body:fd});
        toast('مسدودیت کاربر برداشته شد');
        row.remove();
        refreshBlockedCount();
        if(!list.children.length) list.innerHTML = `<div style="padding:30px;text-align:center;color:var(--text-2)">هیچ کاربری مسدود نشده</div>`;
      });
      list.appendChild(row);
    });
  } catch(e){ list.innerHTML = `<div style="padding:30px;text-align:center;color:var(--text-2)">خطا در بارگذاری</div>`; }
}
$('#openBlockedBtn').addEventListener('click', openBlockedPanel);

function timeAgoShort(dateStr){
  const diff = (Date.now() - new Date(dateStr.replace(' ', 'T')).getTime()) / 1000;
  if(diff < 60) return 'همین الان';
  if(diff < 3600) return toFa(Math.floor(diff/60)) + ' دقیقه پیش';
  if(diff < 86400) return toFa(Math.floor(diff/3600)) + ' ساعت پیش';
  return toFa(Math.floor(diff/86400)) + ' روز پیش';
}
async function openSessionsPanel(){
  closeAllFloating();
  openPanel('#sessionsPanel');
  const listEl = $('#sessionsList');
  listEl.innerHTML = `<div style="padding:40px 20px;text-align:center;color:var(--text-2);font-size:13px">در حال بارگذاری...</div>`;
  try{
    const res = await fetch('index.php?action=list_sessions');
    const r = await res.json();
    if(!r.ok || !r.sessions.length){ listEl.innerHTML = `<div style="padding:40px 20px;text-align:center;color:var(--text-2);font-size:13px">نشستی یافت نشد</div>`; return; }
    listEl.innerHTML = '';
    r.sessions.forEach(s=>{
      const row = document.createElement('div');
      row.className = 'session-row';
      row.innerHTML = `
        <div class="s-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg></div>
        <div class="session-info">
          <div class="session-device">${escapeHtml(s.device_label)}${s.is_current ? '<span class="current-badge">همین دستگاه</span>' : ''}</div>
          <div class="session-meta">${escapeHtml(s.ip_address || '')} · آخرین فعالیت ${timeAgoShort(s.last_active_at)}</div>
        </div>
        ${s.is_current ? '' : `<button class="revoke-btn" type="button">خروج</button>`}`;
      if(!s.is_current){
        row.querySelector('.revoke-btn').addEventListener('click', async ()=>{
          if(!(await uiConfirm('این دستگاه از حساب شما خارج شود؟'))) return;
          const fd = new FormData(); fd.append('csrf', csrf); fd.append('session_id', s.id);
          const res2 = await fetch('index.php?action=revoke_session', {method:'POST', body:fd});
          const r2 = await res2.json();
          if(r2.ok){ row.remove(); toast('نشست پایان یافت'); } else toast(r2.message || 'خطا رخ داد');
        });
      }
      listEl.appendChild(row);
    });
  } catch(e){ listEl.innerHTML = `<div style="padding:40px 20px;text-align:center;color:var(--text-2);font-size:13px">خطا در ارتباط با سرور</div>`; }
}
$('#openSessionsBtn').addEventListener('click', openSessionsPanel);
$('#closeSessions').addEventListener('click', closeAllFloating);
$('#revokeAllSessionsBtn').addEventListener('click', async ()=>{
  if(!(await uiConfirm('از تمام دستگاه‌های دیگر (به‌جز همین دستگاه) خارج می‌شوید. ادامه می‌دهید؟'))) return;
  const fd = new FormData(); fd.append('csrf', csrf);
  try{
    const res = await fetch('index.php?action=revoke_all_other_sessions', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok){ toast('از سایر دستگاه‌ها خارج شدید'); openSessionsPanel(); }
    else toast(r.message || 'خطا رخ داد');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});

function openAppLockPanel(){
  closeAllFloating();
  $('#appLockOffState').style.display = ME.app_lock_enabled ? 'none' : 'block';
  $('#appLockOnState').style.display = ME.app_lock_enabled ? 'block' : 'none';
  $('#newPinInput').value = ''; $('#newPinInput2').value = '';
  openPanel('#appLockPanel');
}
$('#openAppLockBtn').addEventListener('click', openAppLockPanel);
$('#closeAppLock').addEventListener('click', closeAllFloating);
$('#setPinBtn').addEventListener('click', async ()=>{
  const pin = $('#newPinInput').value.trim();
  const pin2 = $('#newPinInput2').value.trim();
  if(!/^\d{4}$/.test(pin)){ toast('پین باید دقیقاً ۴ رقم باشد'); return; }
  if(pin !== pin2){ toast('تکرار پین با پین اول یکسان نیست'); return; }
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('pin', pin);
  try{
    const res = await fetch('index.php?action=set_app_lock_pin', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok){ ME.app_lock_enabled = true; $('#appLockStatusSub').textContent = 'فعال'; toast('قفل اپ فعال شد'); closeAllFloating(); }
    else toast(r.message || 'خطا رخ داد');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});
$('#removePinBtn').addEventListener('click', async ()=>{
  if(!(await uiConfirm('قفل اپ غیرفعال شود؟'))) return;
  const fd = new FormData(); fd.append('csrf', csrf);
  try{
    const res = await fetch('index.php?action=remove_app_lock_pin', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok){ ME.app_lock_enabled = false; $('#appLockStatusSub').textContent = 'غیرفعال'; toast('قفل اپ غیرفعال شد'); closeAllFloating(); }
    else toast(r.message || 'خطا رخ داد');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});
if(ME.app_lock_enabled) $('#appLockStatusSub').textContent = 'فعال';

function openTfaPanel(){
  closeAllFloating();
  $('#tfaOffState').style.display = ME.two_factor_enabled ? 'none' : 'block';
  $('#tfaOnState').style.display = ME.two_factor_enabled ? 'block' : 'none';
  $('#tfaCodeStep').style.display = 'none';
  $('#tfaCodeInput').value = '';
  $('#tfaDisablePassword').value = '';
  openPanel('#tfaPanel');
}
if($('#open2faBtn')) $('#open2faBtn').addEventListener('click', openTfaPanel);
$('#closeTfa').addEventListener('click', closeAllFloating);
$('#tfaRequestBtn').addEventListener('click', async ()=>{
  const fd = new FormData(); fd.append('csrf', csrf);
  try{
    const res = await fetch('index.php?action=request_2fa_enable', {method:'POST', body:fd});
    const r = await res.json();
    if(!r.ok){ toast(r.message || 'خطا رخ داد'); return; }
    $('#tfaCodeLabel').textContent = 'کد ارسال‌شده به ' + (r.phone_masked || 'شماره‌ی شما') + ' را وارد کنید';
    $('#tfaCodeStep').style.display = 'block';
    if(r.test_mode && r.debug_code) toast('حالت آزمایشی — کد: ' + r.debug_code);
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});
$('#tfaConfirmBtn').addEventListener('click', async ()=>{
  const code = $('#tfaCodeInput').value.trim();
  if(!code){ toast('کد را وارد کنید'); return; }
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('code', code);
  try{
    const res = await fetch('index.php?action=confirm_2fa_enable', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok){ ME.two_factor_enabled = true; $('#tfaStatusSub').textContent = 'فعال'; toast('تایید دو مرحله‌ای فعال شد'); closeAllFloating(); }
    else toast(r.message || 'کد اشتباه است');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});
$('#tfaDisableBtn').addEventListener('click', async ()=>{
  const password = $('#tfaDisablePassword').value;
  if(!password){ toast('رمز عبور را وارد کنید'); return; }
  if(!(await uiConfirm('تایید دو مرحله‌ای غیرفعال شود؟'))) return;
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('password', password);
  try{
    const res = await fetch('index.php?action=disable_2fa', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok){ ME.two_factor_enabled = false; $('#tfaStatusSub').textContent = 'غیرفعال'; toast('تایید دو مرحله‌ای غیرفعال شد'); closeAllFloating(); }
    else toast(r.message || 'خطا رخ داد');
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});
if(ME.two_factor_enabled) $('#tfaStatusSub').textContent = 'فعال';

let appLockUnlocked = !ME.app_lock_enabled;
let appLockHiddenAt = null;
function showAppLockScreen(){
  if(!ME.app_lock_enabled) return;
  appLockUnlocked = false;
  $('#appLockScreen').classList.add('show');
  $('#appLockPinInput').value = '';
  $('#appLockError').style.display = 'none';
  setTimeout(()=> $('#appLockPinInput').focus(), 150);
}
function hideAppLockScreen(){
  appLockUnlocked = true;
  $('#appLockScreen').classList.remove('show');
}
if(ME.app_lock_enabled) showAppLockScreen();
document.addEventListener('visibilitychange', ()=>{
  if(!ME.app_lock_enabled) return;
  if(document.hidden){
    appLockHiddenAt = Date.now();
  } else if(!appLockUnlocked){
    showAppLockScreen();
  } else if(appLockHiddenAt && (Date.now() - appLockHiddenAt) > 15000){
    showAppLockScreen();
  }
});
$('#appLockPinInput').addEventListener('input', async (e)=>{
  if(e.target.value.length !== 4) return;
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('pin', e.target.value);
  try{
    const res = await fetch('index.php?action=verify_app_lock_pin', {method:'POST', body:fd});
    const r = await res.json();
    if(r.ok) hideAppLockScreen();
    else { $('#appLockError').style.display = 'block'; e.target.value = ''; }
  } catch(err){ e.target.value = ''; }
});
$('#closeBlocked').addEventListener('click', ()=>{ $('#blockedPanel').classList.remove('open'); });

$('#muteAllSwitch').addEventListener('click', async ()=>{
  ME.mute_all = !ME.mute_all;
  $('#muteAllSwitch').classList.toggle('on', ME.mute_all);
  await persistSettings();
});
$('#notifSoundSwitch').addEventListener('click', async ()=>{
  ME.notif_sound = !ME.notif_sound;
  $('#notifSoundSwitch').classList.toggle('on', ME.notif_sound);
  await persistSettings();
});
$('#notifPreviewSwitch').addEventListener('click', async ()=>{
  ME.notif_preview = !ME.notif_preview;
  $('#notifPreviewSwitch').classList.toggle('on', ME.notif_preview);
  renderChatList();
  await persistSettings();
});

document.querySelectorAll('#wallpaperRow .wp-swatch').forEach(w=>{
  w.addEventListener('click', async ()=>{
    document.querySelectorAll('#wallpaperRow .wp-swatch').forEach(s=>s.classList.remove('selected'));
    w.classList.add('selected');
    ME.wallpaper = w.dataset.wp;
    applyTheme();
    await persistSettings();
  });
});

$('#autoDownloadSwitch').addEventListener('click', async ()=>{
  ME.auto_download_media = !ME.auto_download_media;
  $('#autoDownloadSwitch').classList.toggle('on', ME.auto_download_media);
  await persistSettings();
});
$('#clearCacheBtn').addEventListener('click', async ()=>{
  if(!(await uiConfirm('حافظه موقت پاک شود و صفحه دوباره بارگذاری شود؟', {danger:true, okText:'ادامه'}))) return;
  try{
    if(window.caches && caches.keys){
      const keys = await caches.keys();
      await Promise.all(keys.map(k=>caches.delete(k)));
    }
  } catch(e){}
  location.reload();
});

let swRegistration = null;
let deferredInstallPrompt = null;

function urlBase64ToUint8Array(base64String){
  const padding = '='.repeat((4 - base64String.length % 4) % 4);
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
  const rawData = atob(base64);
  const outputArray = new Uint8Array(rawData.length);
  for(let i=0; i<rawData.length; i++) outputArray[i] = rawData.charCodeAt(i);
  return outputArray;
}

async function registerServiceWorker(){
  if(!('serviceWorker' in navigator)) return null;
  try{
    swRegistration = await navigator.serviceWorker.register('index.php?action=service_worker', { scope: './' });
    navigator.serviceWorker.addEventListener('message', (event)=>{
      if(event.data && event.data.type === 'notification-click'){
        if(event.data.convId) openChat(event.data.convId);
        if(event.data.callId && event.data.act === 'answer'){ autoAnswerCallId = +event.data.callId; checkIncomingNow(); }
        if(event.data.act === 'reply'){ setTimeout(()=>{ const m = $('#msgInput'); if(m) m.focus(); }, 500); }
      }
    });
    return swRegistration;
  } catch(e){ return null; }
}

async function getPushSubscriptionState(){
  if(!('serviceWorker' in navigator) || !('PushManager' in window)) return 'unsupported';
  if(Notification.permission === 'denied') return 'denied';
  if(!swRegistration) await registerServiceWorker();
  if(!swRegistration) return 'unsupported';
  const sub = await swRegistration.pushManager.getSubscription();
  return sub ? 'subscribed' : 'not_subscribed';
}

function updatePushUI(state){
  const sub$ = $('#pushEnableSwitch');
  const sub2 = $('#pushStatusSub');
  const testRow = $('#pushTestRow');
  if(!sub$) return;
  if(state === 'unsupported'){
    sub2.textContent = 'مرورگر شما از این قابلیت پشتیبانی نمی‌کند';
    sub$.classList.remove('on'); sub$.style.opacity = '.5'; sub$.style.pointerEvents = 'none';
    testRow.style.display = 'none';
  } else if(state === 'denied'){
    sub2.textContent = 'دسترسی اعلان مسدود شده — از تنظیمات مرورگر فعال کنید';
    sub$.classList.remove('on'); sub$.style.opacity = '.5'; sub$.style.pointerEvents = 'none';
    testRow.style.display = 'none';
  } else if(state === 'subscribed'){
    sub2.textContent = 'فعال است';
    sub$.classList.add('on'); sub$.style.opacity = ''; sub$.style.pointerEvents = '';
    testRow.style.display = 'flex';
  } else {
    sub2.textContent = 'غیرفعال';
    sub$.classList.remove('on'); sub$.style.opacity = ''; sub$.style.pointerEvents = '';
    testRow.style.display = 'none';
  }
}

async function enablePush(){
  try{
    const perm = await Notification.requestPermission();
    if(perm !== 'granted'){ updatePushUI(perm === 'denied' ? 'denied' : 'not_subscribed'); return; }
    if(!swRegistration) await registerServiceWorker();
    if(!swRegistration) { updatePushUI('unsupported'); return; }

    const keyRes = await fetch('index.php?action=push_vapid_key');
    const keyData = await keyRes.json();
    if(!keyData.ok){ toast(keyData.message || 'خطا در دریافت کلید اعلان'); return; }

    const sub = await swRegistration.pushManager.subscribe({
      userVisibleOnly: true,
      applicationServerKey: urlBase64ToUint8Array(keyData.public_key),
    });
    const j = sub.toJSON();
    const fd = new FormData();
    fd.append('csrf', csrf);
    fd.append('endpoint', j.endpoint);
    fd.append('p256dh', j.keys.p256dh);
    fd.append('auth', j.keys.auth);
    await fetch('index.php?action=push_subscribe', {method:'POST', body:fd});
    updatePushUI('subscribed');
    toast('اعلان‌های این دستگاه فعال شد');
  } catch(e){
    toast('فعال‌سازی اعلان ناموفق بود');
    updatePushUI(await getPushSubscriptionState());
  }
}

async function disablePush(){
  try{
    if(!swRegistration) await registerServiceWorker();
    if(!swRegistration){ updatePushUI('unsupported'); return; }
    const sub = await swRegistration.pushManager.getSubscription();
    if(sub){
      const endpoint = sub.endpoint;
      await sub.unsubscribe();
      const fd = new FormData(); fd.append('csrf', csrf); fd.append('endpoint', endpoint);
      await fetch('index.php?action=push_unsubscribe', {method:'POST', body:fd});
    }
    updatePushUI('not_subscribed');
    toast('اعلان‌های این دستگاه غیرفعال شد');
  } catch(e){ toast('خطا در غیرفعال‌سازی'); }
}

window.__push = { state: getPushSubscriptionState, enable: enablePush };
$('#pushEnableSwitch').addEventListener('click', async ()=>{
  const isOn = $('#pushEnableSwitch').classList.contains('on');
  if(isOn) await disablePush(); else await enablePush();
});
$('#pushTestRow').addEventListener('click', async ()=>{
  try{
    const fd = new FormData(); fd.append('csrf', csrf);
    const res = await fetch('index.php?action=push_test', {method:'POST', body:fd});
    const r = await res.json();
    toast(r.ok ? 'اعلان آزمایشی ارسال شد' : (r.message || 'ارسال ناموفق بود'));
  } catch(e){ toast('خطا در ارتباط با سرور'); }
});

window.addEventListener('beforeinstallprompt', (e)=>{
  // preventDefault نمی‌زنیم تا مرورگر هشدار «Banner not shown» ندهد؛ رویداد را برای دکمهٔ «نصب» نگه می‌داریم
  deferredInstallPrompt = e;
  const row = $('#pwaInstallRow');
  if(row && !window.matchMedia('(display-mode: standalone)').matches) row.style.display = 'flex';
});
$('#pwaInstallRow').addEventListener('click', async ()=>{
  if(!deferredInstallPrompt){ toast('در این مرورگر امکان نصب مستقیم نیست؛ از منوی مرورگر «افزودن به صفحه اصلی» را بزنید'); return; }
  let choice;
  try{ deferredInstallPrompt.prompt(); choice = await deferredInstallPrompt.userChoice; }
  catch(_){ toast('نصب مستقیم الان ممکن نیست؛ از منوی مرورگر «نصب برنامه / افزودن به صفحه اصلی» را بزنید'); deferredInstallPrompt = null; return; }
  deferredInstallPrompt = null;
  $('#pwaInstallRow').style.display = 'none';
  if(choice.outcome === 'accepted') toast('برنامه نصب شد');
});
window.addEventListener('appinstalled', ()=>{
  $('#pwaInstallRow').style.display = 'none';
  $('#pwaInstalledRow').style.display = 'flex';
});
if(window.matchMedia('(display-mode: standalone)').matches){
  document.addEventListener('DOMContentLoaded', ()=>{ const r=$('#pwaInstalledRow'); if(r) r.style.display='flex'; });
}

registerServiceWorker();

async function doLogout(){
  const fd = new FormData(); fd.append('csrf', csrf);
  try{
    const res = await fetch('index.php?action=logout', {method:'POST', body:fd});
    const r = await res.json();
    window.location.href = r.redirect || 'auth.php';
  } catch(e){ window.location.href = 'auth.php'; }
}
$('#logoutBtn2').addEventListener('click', doLogout);

$('#hamburgerBtn').addEventListener('click', (e)=>{ e.stopPropagation(); $('#hamburgerMenu').classList.toggle('open'); });
$('#hamburgerMenu').addEventListener('click', (e)=>{
  const btn = e.target.closest('button'); if(!btn) return;
  $('#hamburgerMenu').classList.remove('open');
  const act = btn.dataset.act;
  if(act==='newchat') openContactsPanel('newchat');
  if(act==='newgroup') openContactsPanel('newgroup');
  if(act==='newchannel') openContactsPanel('newchannel');
  if(act==='directory') openDirectoryPanel();
  if(act==='saved'){ const saved = chatsCache.find(c=>c.is_saved); if(saved) openChat(saved.id); }
  if(act==='starred') openStarredPanel();
  if(act==='settings') openSettingsPanel();
  if(act==='logout') doLogout();
});

const NOTIF_ICONS = {
  message: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.38 8.38 0 01-.9 3.8 8.5 8.5 0 01-7.6 4.7 8.38 8.38 0 01-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 01-.9-3.8 8.5 8.5 0 014.7-7.6 8.38 8.38 0 013.8-.9h.5a8.48 8.48 0 018 8v.5z"/></svg>',
  call_missed: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07 19.5 19.5 0 01-6-6 19.79 19.79 0 01-3.07-8.67A2 2 0 014.11 2h3a2 2 0 012 1.72c.127.96.362 1.903.7 2.81a2 2 0 01-.45 2.11L8.09 9.91a16 16 0 006 6l1.27-1.27a2 2 0 012.11-.45c.907.338 1.85.573 2.81.7A2 2 0 0122 16.92z"/><line x1="23" y1="1" x2="17" y2="7"/><line x1="17" y1="1" x2="23" y2="7"/></svg>',
  group_added: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="9" r="3"/><circle cx="17" cy="10" r="2.5"/><path d="M2 20c0-3.5 2.7-6 6-6s6 2.5 6 6"/><path d="M14.5 14.2c2.6.4 4.5 2.5 4.5 5.3"/></svg>',
  mention: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M16 12v1.5a2.5 2.5 0 005 0V12a9 9 0 10-5.5 8.28"/></svg>',
};
let unreadNotifCount = 0;

function renderNotifBadge(count){
  unreadNotifCount = count;
  $('#notifBellDot').style.display = count > 0 ? 'block' : 'none';
}

function renderNotifList(items){
  const list = $('#notifList');
  if(!items.length){
    list.innerHTML = `<div class="notif-empty">اعلانی وجود ندارد</div>`;
    return;
  }
  list.innerHTML = '';
  items.forEach(n=>{
    const row = document.createElement('div');
    row.className = 'notif-item' + (n.is_read ? '' : ' unread');
    const icon = NOTIF_ICONS[n.type] || NOTIF_ICONS.message;
    row.innerHTML = `<div class="notif-ico type-${n.type}">${icon}</div>
      <div class="notif-body">
        <div class="notif-title">${escapeHtml(n.title)}</div>
        <div class="notif-text">${escapeHtml(n.body)}</div>
        <div class="notif-time">${escapeHtml(n.time_ago)}</div>
      </div>`;
    row.addEventListener('click', async ()=>{
      closeAllFloating();
      if(!n.is_read){
        try{
          const fd = new FormData(); fd.append('csrf', csrf); fd.append('notification_id', n.id);
          await fetch('index.php?action=mark_notifications_read', {method:'POST', body:fd});
        } catch(e){}
      }
      if(n.conversation_id) openChat(n.conversation_id);
      refreshNotifBadgeOnly();
    });
    list.appendChild(row);
  });
}

async function fetchNotifications(){
  try{
    const res = await fetch('index.php?action=get_notifications');
    const r = await res.json();
    if(!r.ok) return;
    renderNotifBadge(r.unread_count);
    renderNotifList(r.notifications);
  } catch(e){}
}

async function refreshNotifBadgeOnly(){
  try{
    const res = await fetch('index.php?action=unread_notifications_count');
    const r = await res.json();
    if(r.ok){
      if(r.unread_count > unreadNotifCount && !ME.mute_all && ME.notif_sound){ playNotifySound(); }
      renderNotifBadge(r.unread_count);
    }
  } catch(e){}
}

function openNotifDropdown(){
  const willOpen = !$('#notifDropdown').classList.contains('open');
  closeAllFloating();
  if(willOpen){ $('#notifDropdown').classList.add('open'); fetchNotifications(); }
}
$('#notifBellBtn').addEventListener('click', (e)=>{
  e.stopPropagation();
  openNotifDropdown();
});
$('#markAllNotifsRead').addEventListener('click', async (e)=>{
  e.stopPropagation();
  try{
    const fd = new FormData(); fd.append('csrf', csrf);
    await fetch('index.php?action=mark_notifications_read', {method:'POST', body:fd});
    fetchNotifications();
  } catch(err){}
});
setInterval(refreshNotifBadgeOnly, 15000);
refreshNotifBadgeOnly();

async function openStarredPanel(){
  const listEl = $('#starredList');
  listEl.innerHTML = `<div style="padding:24px;text-align:center;color:var(--text-2);font-size:13px;">در حال بارگذاری...</div>`;
  openPanel('#starredPanel');
  try{
    const res = await fetch('index.php?action=get_starred_messages');
    const r = await res.json();
    if(!r.ok || r.starred.length===0){
      listEl.innerHTML = `<div style="padding:30px;text-align:center;color:var(--text-2);font-size:13px;">هنوز پیامی نشان نکرده‌اید</div>`;
      return;
    }
    listEl.innerHTML = '';
    r.starred.forEach(s=>{
      const row = document.createElement('div');
      row.className = 'contact-row';
      row.innerHTML = `<div style="flex:1;min-width:0">
        <div class="c-name">${escapeHtml(s.chat_name)}</div>
        <div class="c-sub">${escapeHtml(s.sender_name)}: ${escapeHtml(s.snippet)}</div>
      </div><div class="c-sub">${toFa(s.time)}</div>`;
      row.addEventListener('click', ()=>{ closeAllFloating(); openChat(s.conversation_id); });
      listEl.appendChild(row);
    });
  } catch(e){ listEl.innerHTML = `<div style="padding:24px;text-align:center;color:var(--text-2);font-size:13px;">خطا در ارتباط با سرور</div>`; }
}
$('#closeStarred').addEventListener('click', closeAllFloating);

let chatSearchTimer = null;
$('#searchInChatBtn').addEventListener('click', ()=>{
  const bar = $('#chatSearchBar');
  bar.classList.toggle('show');
  if(bar.classList.contains('show')){ $('#chatSearchInput').focus(); }
  else { $('#chatSearchResults').style.display = 'none'; $('#chatSearchInput').value=''; }
});
function openHashtagSearch(tag){
  const si = $('#searchInput');
  if(window.matchMedia('(max-width:860px)').matches) appEl.classList.remove('chat-open');
  si.dispatchEvent(new Event('beforeinput', {bubbles:true}));
  si.value = tag; si.dispatchEvent(new Event('input', {bubbles:true}));
}
function openChatSearchWith(q){
  const bar = $('#chatSearchBar'); if(!bar.classList.contains('show')) bar.classList.add('show');
  const inp = $('#chatSearchInput');
  inp.dispatchEvent(new Event('beforeinput', {bubbles:true}));
  inp.value = q; inp.focus(); inp.dispatchEvent(new Event('input', {bubbles:true}));
}
messagesEl.addEventListener('click', (e)=>{
  const h = e.target.closest && e.target.closest('.hashtag'); if(!h) return;
  if(document.body.classList.contains('sel-mode')) return;
  e.preventDefault(); openHashtagSearch(h.dataset.tag);
});
$('#closeChatSearch').addEventListener('click', ()=>{
  $('#chatSearchBar').classList.remove('show');
  $('#chatSearchResults').style.display = 'none';
  $('#chatSearchInput').value = '';
});
$('#chatSearchInput').addEventListener('input', (e)=>{
  clearTimeout(chatSearchTimer);
  const q = e.target.value.trim();
  const resultsEl = $('#chatSearchResults');
  if(!q){ resultsEl.style.display = 'none'; return; }
  chatSearchTimer = setTimeout(async ()=>{
    try{
      const res = await fetch('index.php?action=search_messages&conversation_id='+activeChatId+'&q='+encodeURIComponent(q));
      const r = await res.json();
      resultsEl.style.display = 'block';
      if(!r.ok || r.results.length===0){
        resultsEl.innerHTML = `<div style="padding:20px;text-align:center;color:var(--text-2);font-size:13px;">نتیجه‌ای یافت نشد</div>`;
        return;
      }
      resultsEl.innerHTML = r.results.map(res2 => `<div class="sr-item" data-id="${res2.id}"><div class="sr-time">${toFa(res2.time)}</div>${escapeHtml(res2.snippet)}</div>`).join('');
      resultsEl.querySelectorAll('.sr-item').forEach(el=>{
        el.addEventListener('click', ()=>{
          resultsEl.style.display = 'none';
          jumpToMessage(parseInt(el.dataset.id, 10));
        });
      });
    } catch(e){}
  }, 300);
});

$('#backBtn').addEventListener('click', ()=> appEl.classList.remove('chat-open'));

(function(){
  const areaEl = document.querySelector('.chat-area'), sideEl = document.querySelector('.sidebar');
  const rtl = (document.body.getAttribute('dir') || document.documentElement.getAttribute('dir')) === 'rtl';
  const EDGE = 26;
  let g = null;
  const mobileChatOpen = ()=> appEl.classList.contains('chat-open') && window.matchMedia('(max-width:860px)').matches;
  document.addEventListener('touchstart', (e)=>{
    if(!mobileChatOpen() || e.touches.length !== 1) return;
    const t = e.touches[0], w = window.innerWidth;
    const fromEdge = rtl ? (t.clientX >= w - EDGE) : (t.clientX <= EDGE);
    if(!fromEdge || document.querySelector('.ui-sheet-ov, .card-modal-ov, .lightbox.open, .call-overlay.open')) return;
    g = {x:t.clientX, y:t.clientY, t:Date.now(), drag:false, dx:0};
  }, {passive:true});
  document.addEventListener('touchmove', (e)=>{
    if(!g) return;
    const t = e.touches[0];
    const dx = Math.max(0, rtl ? (g.x - t.clientX) : (t.clientX - g.x));
    const dy = t.clientY - g.y;
    if(!g.drag){
      if(Math.abs(dy) > Math.abs(dx) && Math.abs(dy) > 12){ g = null; return; }
      if(dx < 10) return;
      g.drag = true; areaEl.style.transition = 'none'; sideEl.style.transition = 'none';
    }
    g.dx = dx;
    const w = window.innerWidth, p = Math.min(1, dx / w), sign = rtl ? -1 : 1;
    areaEl.style.transform = 'translateX(' + (sign * dx) + 'px)';
    sideEl.style.transform = 'translateX(' + ((rtl ? 1 : -1) * 28 * (1 - p)) + '%)';
    sideEl.style.filter = 'brightness(' + (0.72 + 0.28 * p) + ')';
    if(e.cancelable) e.preventDefault();
  }, {passive:false});
  function endDrag(){
    if(!g) return;
    const st = g; g = null;
    if(!st.drag) return;
    const w = window.innerWidth, v = st.dx / Math.max(1, Date.now() - st.t);
    const complete = st.dx > w * 0.35 || (v > 0.5 && st.dx > 40);
    areaEl.style.transition = ''; sideEl.style.transition = '';
    void areaEl.offsetWidth;
    areaEl.style.transform = ''; sideEl.style.transform = ''; sideEl.style.filter = '';
    if(complete) appEl.classList.remove('chat-open');
  }
  document.addEventListener('touchend', endDrag, {passive:true});
  document.addEventListener('touchcancel', endDrag, {passive:true});
  const clearInline = ()=>{ areaEl.style.transition = ''; sideEl.style.transition = ''; areaEl.style.transform = ''; sideEl.style.transform = ''; sideEl.style.filter = ''; };
  ['mouseup','pointerup','pointercancel','blur'].forEach(ev => window.addEventListener(ev, endDrag, {passive:true}));
  document.addEventListener('visibilitychange', ()=>{ if(document.hidden) endDrag(); });
  document.documentElement.addEventListener('mouseleave', endDrag, {passive:true});
  let _wd = null;
  document.addEventListener('touchmove', ()=>{ if(!g || !g.drag) return; clearTimeout(_wd); _wd = setTimeout(()=>{ if(g && g.drag) endDrag(); }, 2500); }, {passive:true});
  const heal = ()=>{ if(!g && (areaEl.style.transform || sideEl.style.transform || sideEl.style.filter)) clearInline(); };
  new MutationObserver(()=>{ g = null; clearInline(); }).observe(appEl, {attributes:true, attributeFilter:['class']});
  document.addEventListener('pointerdown', (e)=>{ if(e.pointerType === 'mouse' && g && g.drag) endDrag(); }, {capture:true, passive:true});
  document.addEventListener('touchstart', (e)=>{ if(e.touches.length === 1 && g && g.drag) endDrag(); }, {capture:true, passive:true});
  ['pointerdown','touchstart','click'].forEach(ev => document.addEventListener(ev, ()=>{ if(!g) heal(); }, {capture:true, passive:true}));

  new MutationObserver((muts)=>{
    const added = [];
    muts.forEach(m => m.addedNodes.forEach(n => { if(n.nodeType === 1 && n.classList.contains('msg-row')) added.push(n); }));
    if(added.length && added.length <= 3) added.forEach(n => { n.classList.add('msg-new'); setTimeout(()=> n.classList.remove('msg-new'), 450); });
  }).observe(messagesEl, {childList:true});
})();
$('#callBtn').addEventListener('click', ()=> startCall('voice'));
$('#videoBtn').addEventListener('click', ()=> startCall('video'));
$('#groupCallBtn').addEventListener('click', ()=>{ if(activeChatId) window.open('groupcall.php?c=' + encodeURIComponent(activeChatId), '_blank'); });
$('#chatMenuBtn').addEventListener('click', (e)=>{
  e.stopPropagation();
  const chat = chatsCache.find(c=>c.id===activeChatId);
  if(chat) openChatContextMenu(chat, e.currentTarget);
});
let msgSearchState = {q:'', results:[]};
function appendMsgSearchResults(q){
  chatListEl.querySelectorAll('.global-msg-search-item').forEach(el=>el.remove());
  if(!q || msgSearchState.q !== q || !msgSearchState.results.length) return;
  const label = document.createElement('div');
  label.className = 'section-label global-msg-search-item';
  label.style.margin = '10px 14px 2px';
  label.textContent = 'پیام‌ها';
  chatListEl.appendChild(label);
  msgSearchState.results.forEach(r=>{
    const chat = chatsCache.find(c=>c.id===r.conversation_id);
    if(!chat) return;
    const row = document.createElement('div');
    row.className = 'chat-item global-msg-search-item';
    row.style.cursor = 'pointer';
    const hl = escapeHtml(r.snippet).replace(new RegExp(escapeHtml(q).replace(/[.*+?^${}()|[\]\\]/g,'\\$&'), 'gi'), m=>`<mark style="background:rgba(255,200,0,.35);color:inherit;border-radius:3px">${m}</mark>`);
    row.innerHTML = `<div class="chat-item-body" style="padding:8px 14px"><div class="chat-item-top"><div class="chat-item-name"><span>${escapeHtml(chat.name||'')}</span></div><div class="chat-item-time">${toFa(r.time)}</div></div><div class="chat-item-bottom"><div class="chat-item-msg" style="white-space:normal;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical">${hl}</div></div></div>`;
    row.addEventListener('click', async ()=>{
      await openChat(r.conversation_id);
      setTimeout(()=> jumpToMessage(r.id), 400);
    });
    chatListEl.appendChild(row);
  });
}
let msgSearchToken = 0;
async function runGlobalMessageSearch(q){
  if(!q || q.length < 2){ msgSearchState = {q:'', results:[]}; return; }
  const tk = ++msgSearchToken;
  try{
    const r = await (await fetch('index.php?action=search_messages_global&q=' + encodeURIComponent(q))).json();
    if(tk !== msgSearchToken || $('#searchInput').value.trim() !== q) return;
    msgSearchState = {q, results: (r.ok && r.results) ? r.results : []};
    appendMsgSearchResults(q);
  } catch(e){}
}
let searchDebounceTimer = null;
function handleSearchInput(){
  clearTimeout(searchDebounceTimer);
  const q = $('#searchInput').value.trim();
  if(q){
    const skeletonRow = '<div class="chat-item-skeleton"><div class="sk-avatar"></div><div class="sk-lines"><div class="sk-line w40"></div><div class="sk-line w85"></div></div></div>';
    chatListEl.innerHTML = skeletonRow.repeat(5);
    searchDebounceTimer = setTimeout(()=>{ renderChatList(); renderGlobalUserSearch(q); runGlobalMessageSearch(q); }, 220);
  } else {
    renderChatList();
  }
}
$('#searchInput').addEventListener('input', handleSearchInput);

let globalUserSearchToken = 0;
async function renderGlobalUserSearch(q){
  if(!q || q.length < 2) return;
  const myToken = ++globalUserSearchToken;
  try{
    const res = await fetch('index.php?action=search_users&q=' + encodeURIComponent(q));
    const r = await res.json();
    if(myToken !== globalUserSearchToken) return;
    if($('#searchInput').value.trim() !== q) return;
    chatListEl.querySelectorAll('.global-user-search-item').forEach(el => el.remove());
    if(!r.ok || !r.users || !r.users.length) return;

    const existingPrivateIds = new Set(chatsCache.filter(c=>!c.is_group && c.other_id).map(c=>c.other_id));
    const newUsers = r.users.filter(u => !existingPrivateIds.has(u.id));
    if(!newUsers.length) return;

    const label = document.createElement('div');
    label.className = 'section-label global-user-search-item';
    label.style.margin = '6px 14px 2px';
    label.textContent = 'کاربران';
    chatListEl.appendChild(label);

    newUsers.forEach(u=>{
      const row = document.createElement('div');
      row.className = 'contact-row global-user-search-item';
      row.innerHTML = `${avatarHTML(u, 'sm')}
        <div style="flex:1;min-width:0">
          <div class="c-name">${escapeHtml(u.full_name)}${verifiedBadgeHtml(u.is_verified)}</div>
          <div class="c-sub">${u.username ? '@' + escapeHtml(u.username) : (u.online ? 'آنلاین' : '')}</div>
        </div>`;
      row.addEventListener('click', ()=> startPrivateChat(u.id));
      chatListEl.appendChild(row);
    });
    twemojify(chatListEl);
  } catch(e){}
}

/* مرورگرها تا قبل از اولین تعامل کاربر اجازه ساخت AudioContext نمی‌دهند (و هشدار در کنسول می‌نویسند)؛
   پس تا آن موقع صدا پخش نمی‌کنیم و بعد از اولین کلیک/لمس/کلید ساخته می‌شود. */
let _userGestured = false;
['pointerdown','keydown','touchstart'].forEach(ev => window.addEventListener(ev, ()=>{ _userGestured = true; }, {once:true, passive:true, capture:true}));
function ensureAudioCtx(){
  if(!_userGestured) return null;
  if(!audioCtx){
    const AC = window.AudioContext || window.webkitAudioContext;
    if(AC) audioCtx = new AC();
  }
  return audioCtx;
}
function beepTone(freq, dur, peak){
  const ctx = ensureAudioCtx();
  if(!ctx) return;
  if(ctx.state === 'suspended') ctx.resume().catch(()=>{});
  const o = ctx.createOscillator();
  const g = ctx.createGain();
  o.type = 'sine'; o.frequency.value = freq;
  g.gain.value = 0.0001;
  o.connect(g); g.connect(ctx.destination);
  const t0 = ctx.currentTime;
  g.gain.exponentialRampToValueAtTime(peak, t0 + 0.02);
  g.gain.exponentialRampToValueAtTime(0.0001, t0 + dur);
  o.start(t0); o.stop(t0 + dur + 0.02);
}
function playNotifySound(){ beepTone(880, 0.22, 0.12); }
let ringInterval = null;
function playRingtone(){
  stopRingtone();
  beepTone(740, 0.35, 0.15);
  ringInterval = setInterval(()=> beepTone(740, 0.35, 0.15), 1500);
}
function stopRingtone(){ clearInterval(ringInterval); ringInterval = null; }

function updateTabTitle(){
  document.title = unreadTotal > 0 ? ('(' + toFa(String(unreadTotal)) + ') ' + SITE_NAME) : SITE_NAME;
  const allUnread = chatsCache.reduce((sum,c)=> sum + (!c.muted && !c.archived ? c.unread : 0), 0);
  const bnDot = $('#bnChatDot');
  if(bnDot){
    const txt = allUnread > 999 ? toFa('999') + '+' : toFa(String(allUnread));
    if(bnDot.textContent !== (allUnread > 0 ? txt : '')) bnDot.textContent = allUnread > 0 ? txt : '';
    bnDot.style.display = allUnread > 0 ? 'flex' : 'none';
    bnDot.classList.toggle('bn-count', allUnread > 0);
  }
}

function applyAutoThemeIfNeeded(){
  if(!ME.theme_auto) return;
  const prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
  ME.theme_mode = prefersDark ? 'dark' : 'light';
  applyTheme();
}
updateBottomNavAvatar();
if(window.matchMedia){
  try{ window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', applyAutoThemeIfNeeded); } catch(e){}
}
$('#autoThemeSwitch').addEventListener('click', async ()=>{
  ME.theme_auto = !ME.theme_auto;
  $('#autoThemeSwitch').classList.toggle('on', ME.theme_auto);
  $('#manualDarkRow').style.opacity = ME.theme_auto ? '.5' : '1';
  $('#manualDarkRow').style.pointerEvents = ME.theme_auto ? 'none' : '';
  if(ME.theme_auto) applyAutoThemeIfNeeded();
  await persistTheme();
});

let incomingCallData = null;

let icePendingLocal = [];
let icePendingRemote = [];
let icePollTimer = null;
let iceDisconnectTimer = null;

function sendIceCandidate(candidate){
  if(!activeCallId){ icePendingLocal.push(candidate); return; }
  const fd = new FormData();
  fd.append('csrf', csrf); fd.append('call_id', activeCallId); fd.append('candidate', JSON.stringify(candidate));
  fetch('index.php?action=call_ice', {method:'POST', body:fd}).catch(()=>{});
}
function flushPendingLocalCandidates(){
  if(!activeCallId || !icePendingLocal.length) return;
  const queued = icePendingLocal; icePendingLocal = [];
  queued.forEach(sendIceCandidate);
}
function tryAddRemoteCandidate(candidateInit){
  if(pc && pc.remoteDescription && pc.remoteDescription.type){
    pc.addIceCandidate(candidateInit).catch(()=>{});
  } else {
    icePendingRemote.push(candidateInit);
  }
}
function flushPendingRemoteCandidates(){
  if(!pc || !icePendingRemote.length) return;
  const queued = icePendingRemote; icePendingRemote = [];
  queued.forEach(c => pc.addIceCandidate(c).catch(()=>{}));
}
function startIceCandidatePolling(){
  clearInterval(icePollTimer);
  iceLastId = 0;
  icePollTimer = setInterval(async ()=>{
    if(!activeCallId || !pc){ clearInterval(icePollTimer); return; }
    try{
      const res = await fetch('index.php?action=get_ice_candidates&call_id=' + activeCallId + '&since_id=' + iceLastId);
      const r = await res.json();
      if(!r.ok) return;
      iceLastId = r.last_id;
      r.candidates.forEach(c => { try{ tryAddRemoteCandidate(JSON.parse(c)); } catch(e){} });
    } catch(e){}
  }, 600);
}

function waitForIceGatheringComplete(peerConn){
  return new Promise((resolve)=>{
    if(peerConn.iceGatheringState === 'complete'){ resolve(); return; }
    const t = setTimeout(()=>{ peerConn.removeEventListener('icegatheringstatechange', check); resolve(); }, 300);
    function check(){
      if(peerConn.iceGatheringState === 'complete'){
        clearTimeout(t);
        peerConn.removeEventListener('icegatheringstatechange', check);
        resolve();
      }
    }
    peerConn.addEventListener('icegatheringstatechange', check);
  });
}

function createPeerConnection(){
  pc = new RTCPeerConnection({ iceServers: ICE_SERVERS, iceCandidatePoolSize: 4 });
  pc.ontrack = (e)=>{
    if(e.track && e.track.kind === 'video'){
      const vt = e.track, upd = ()=> $('#callOverlay').classList.toggle('remote-cam-off', !!vt.muted);
      vt.onmute = upd; vt.onunmute = upd; upd();
    }
    const remoteVideo = $('#remoteVideo');
    if(remoteVideo.srcObject !== e.streams[0]) remoteVideo.srcObject = e.streams[0];
    remoteVideo.play().catch(()=>{
      const retryPlay = ()=>{ remoteVideo.play().catch(()=>{}); document.removeEventListener('touchend', retryPlay); document.removeEventListener('click', retryPlay); };
      document.addEventListener('touchend', retryPlay, { once:true });
      document.addEventListener('click', retryPlay, { once:true });
    });
  };
  pc.onicecandidate = (e)=>{
    if(e.candidate) sendIceCandidate(e.candidate.toJSON());
  };
  pc.oniceconnectionstatechange = ()=>{
    if(!pc || !activeCallId) return;
    const state = pc.iceConnectionState;
    if(state === 'connected' || state === 'completed'){
      clearTimeout(iceDisconnectTimer); iceDisconnectTimer = null;
      if($('#callActiveActions').style.display === 'flex') $('#callStatusText').textContent = 'در تماس';
    } else if(state === 'disconnected'){
      $('#callStatusText').textContent = 'در حال اتصال مجدد...';
      clearTimeout(iceDisconnectTimer);
      iceDisconnectTimer = setTimeout(()=>{
        if(pc && pc.iceConnectionState === 'disconnected'){
          toast('اتصال تماس قطع شد');
          hangupCall(true);
        }
      }, 15000);
    } else if(state === 'failed'){
      toast('اتصال تماس برقرار نشد');
      hangupCall(true);
    }
  };
  pc.onconnectionstatechange = ()=>{
    if(pc && pc.connectionState === 'failed' && activeCallId){
      toast('ارتباط تماس قطع شد');
      hangupCall(true);
    }
  };
}

window.__callPc = ()=> pc;
function showCallOverlay(state, person){
  $('#callOverlay').classList.add('open');
  $('#callOverlay').dataset.state = state; $('#callOverlay').dataset.type = callType || 'voice';
  $('#callIncomingActions').style.display = state==='incoming' ? 'flex' : 'none';
  $('#callOutgoingActions').style.display = state==='outgoing' ? 'flex' : 'none';
  $('#callActiveActions').style.display = state==='active' ? 'flex' : 'none';
  $('#callTimer').style.display = state==='active' ? 'block' : 'none';
  $('#callVideoWrap').classList.toggle('show', state==='active' && callType==='video');

  if(person){
    const name = person.name || person.full_name || '';
    $('#callAvatar').style.background = person.avatar_color || '#4aa3f0';
    $('#callAvatar').innerHTML = person.avatar_photo ? `<img src="${escapeAttr(person.avatar_photo)}" alt="" style="width:100%;height:100%;border-radius:50%;object-fit:cover">` : escapeHtml(initialsOf(name));
    $('#callName').innerHTML = escapeHtml(name) + verifiedBadgeHtml(person.is_verified);
  }
  $('#callStatusText').textContent = state==='incoming' ? (callType==='video'?'تماس تصویری ورودی':'تماس صوتی ورودی')
    : state==='outgoing' ? 'در حال تماس...' : 'در تماس';
  $('#toggleCamBtn').style.display = callType==='video' ? '' : 'none';
  $('#flipCamBtn').style.display = callType==='video' ? '' : 'none';
  $('#toggleScreenBtn').style.display = callType==='video' ? '' : 'none';
}
function hideCallOverlay(){
  $('#callOverlay').classList.remove('open');
  $('#callVideoWrap').classList.remove('show');
  $('#remoteVideo').srcObject = null;
  $('#localVideo').srcObject = null;
}

function startCallTimer(){
  clearInterval(callTimerInterval);
  callStartTime = Date.now();
  $('#callTimer').style.display = 'block';
  callTimerInterval = setInterval(()=>{
    const s = Math.floor((Date.now() - callStartTime) / 1000);
    const mm = String(Math.floor(s/60)).padStart(2,'0');
    const ss = String(s%60).padStart(2,'0');
    $('#callTimer').textContent = toFa(mm + ':' + ss);
  }, 1000);
}

function startCallStatusPolling(){
  clearInterval(callSignalPollTimer);
  callSignalPollTimer = setInterval(async ()=>{
    if(!activeCallId){ clearInterval(callSignalPollTimer); return; }
    try{
      const res = await fetch('index.php?action=call_status&call_id=' + activeCallId);
      const r = await res.json();
      if(!r.ok){ endCallCleanup(); return; }

      if(callRole === 'caller' && r.status === 'active' && r.answer_sdp && pc && !pc.currentRemoteDescription){
        await pc.setRemoteDescription({type:'answer', sdp: r.answer_sdp});
        flushPendingRemoteCandidates();
        clearTimeout(callTimeoutTimer);
        showCallOverlay('active', null);
        startCallTimer();
      }

      if(['declined','cancelled','ended','missed'].includes(r.status)){
        const msgMap = {declined:'تماس رد شد', cancelled:'تماس لغو شد', ended:'تماس پایان یافت', missed:'تماس بی‌پاسخ ماند'};
        toast(msgMap[r.status] || 'تماس پایان یافت');
        const wasConvId = callPartnerConversationId;
        endCallCleanup();
        fetchChats();
        if(activeChatId === wasConvId) fetchMessages(true);
      }
      callPollFails = 0;
    } catch(e){
      if(++callPollFails >= 15 && !(pc && pc.currentRemoteDescription) && callRole !== 'callee'){ callPollFails = 0; cancelCall(); }
      else if(callPollFails >= 15 && callRole === 'callee' && !pc){ callPollFails = 0; endCallCleanup(); }
    }
  }, 1000);
}
let callPollFails = 0;

function mediaErrorMessage(e, wantsVideo){
  const name = e && e.name;
  if(name === 'NotAllowedError' || name === 'PermissionDeniedError'){
    return wantsVideo ? 'دسترسی به دوربین و میکروفون رد شد. از تنظیمات مرورگر اجازه دهید.' : 'دسترسی به میکروفون رد شد. از تنظیمات مرورگر اجازه دهید.';
  }
  if(name === 'NotFoundError' || name === 'DevicesNotFoundError'){
    return wantsVideo ? 'دوربین یا میکروفون پیدا نشد.' : 'میکروفون پیدا نشد.';
  }
  if(name === 'NotReadableError' || name === 'TrackStartError'){
    return 'دوربین/میکروفون توسط برنامه دیگری در حال استفاده است.';
  }
  return 'دسترسی به میکروفون/دوربین داده نشد';
}

async function startCall(type){
  const chat = currentChat();
  if(!chat || chat.type !== 'private' || chat.is_saved){ toast('تماس فقط در گفتگوهای خصوصی امکان‌پذیر است'); return; }
  if(activeCallId){ toast('یک تماس دیگر در حال انجام است'); return; }
  if(!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.RTCPeerConnection){
    toast('مرورگر شما از تماس پشتیبانی نمی‌کند'); return;
  }

  callType = type;
  callRole = 'caller';
  callPartnerConversationId = activeChatId;
  currentFacingMode = 'user';

  try{
    localStream = await navigator.mediaDevices.getUserMedia({ audio: true, video: type==='video' ? {facingMode:'user'} : false });
  } catch(e){
    toast(mediaErrorMessage(e, type==='video'));
    callRole = null;
    return;
  }

  showCallOverlay('outgoing', chat);
  createPeerConnection();
  localStream.getTracks().forEach(t => pc.addTrack(t, localStream));
  if(type==='video') $('#localVideo').srcObject = localStream;

  try{
    const offer = await pc.createOffer();
    await pc.setLocalDescription(offer);
    await waitForIceGatheringComplete(pc);

    const fd = new FormData();
    fd.append('csrf', csrf); fd.append('conversation_id', activeChatId); fd.append('type', type);
    fd.append('offer_sdp', pc.localDescription.sdp);
    const res = await fetch('index.php?action=call_start', {method:'POST', body:fd});
    const r = await res.json();
    if(!r.ok){ toast(r.message || 'تماس ناموفق بود'); endCallCleanup(); return; }

    activeCallId = r.call_id;
    flushPendingLocalCandidates();
    startIceCandidatePolling();
    startCallStatusPolling();
    callTimeoutTimer = setTimeout(()=>{ if(activeCallId && callRole==='caller'){ toast('پاسخی دریافت نشد'); cancelCall(); } }, 35000);
  } catch(e){
    toast('خطا در برقراری تماس');
    endCallCleanup();
  }
}

async function checkIncomingNow(){
  if(activeCallId) return;
  try{ const r = await (await fetch('index.php?action=check_incoming_call')).json(); if(r.ok && r.call) handleIncomingCall(r.call); } catch(e){}
}
function handleIncomingCall(call){
  if(activeCallId) return;
  incomingCallData = call;
  activeCallId = call.call_id;
  callRole = 'callee';
  callType = call.type;
  callPartnerConversationId = call.conversation_id;
  showCallOverlay('incoming', {name: call.caller_name, avatar_color: call.caller_avatar_color, avatar_photo: call.caller_avatar_photo, is_verified: call.caller_verified});
  playRingtone();
  startCallStatusPolling();
  clearTimeout(callTimeoutTimer);
  callTimeoutTimer = setTimeout(()=>{ if(activeCallId && callRole==='callee' && !pc){ toast('تماس بی‌پاسخ ماند'); endCallCleanup(); fetchChats(); } }, 42000);
  if(autoAnswerCallId && +call.call_id === autoAnswerCallId){ autoAnswerCallId = 0; setTimeout(()=>acceptCall(), 200); }
}

async function acceptCall(){
  stopRingtone(); clearTimeout(callTimeoutTimer);
  currentFacingMode = 'user';
  try{
    localStream = await navigator.mediaDevices.getUserMedia({ audio: true, video: callType==='video' ? {facingMode:'user'} : false });
  } catch(e){
    toast(mediaErrorMessage(e, callType==='video'));
    declineCall();
    return;
  }
  createPeerConnection();
  startIceCandidatePolling();
  localStream.getTracks().forEach(t => pc.addTrack(t, localStream));
  if(callType==='video') $('#localVideo').srcObject = localStream;

  try{
    const statusRes = await fetch('index.php?action=call_status&call_id=' + activeCallId);
    const statusR = await statusRes.json();
    if(!statusR.ok || !statusR.offer_sdp){ toast('تماس دیگر در دسترس نیست'); endCallCleanup(); return; }

    await pc.setRemoteDescription({type:'offer', sdp: statusR.offer_sdp});
    flushPendingRemoteCandidates();
    const answer = await pc.createAnswer();
    await pc.setLocalDescription(answer);
    await waitForIceGatheringComplete(pc);

    const fd = new FormData();
    fd.append('csrf', csrf); fd.append('call_id', activeCallId); fd.append('answer_sdp', pc.localDescription.sdp);
    const res = await fetch('index.php?action=call_answer', {method:'POST', body:fd});
    const r = await res.json();
    if(!r.ok){ toast('پاسخ به تماس ناموفق بود'); endCallCleanup(); return; }

    showCallOverlay('active', incomingCallData ? {name: incomingCallData.caller_name, avatar_color: incomingCallData.caller_avatar_color, avatar_photo: incomingCallData.caller_avatar_photo, is_verified: incomingCallData.caller_verified} : null);
    startCallTimer();
  } catch(e){
    toast('خطا در برقراری تماس');
    endCallCleanup();
  }
}
$('#acceptCallBtn').addEventListener('click', acceptCall);

async function declineCall(){
  stopRingtone();
  const id = activeCallId;
  const wasConvId = callPartnerConversationId;
  endCallCleanup();
  if(id){
    const fd = new FormData(); fd.append('csrf', csrf); fd.append('call_id', id);
    try{ await fetch('index.php?action=call_decline', {method:'POST', body:fd}); } catch(e){}
  }
  fetchChats();
  if(activeChatId === wasConvId) fetchMessages(true);
}
$('#declineCallBtn').addEventListener('click', declineCall);

async function cancelCall(){
  const id = activeCallId;
  const wasConvId = callPartnerConversationId;
  endCallCleanup();
  if(id){
    const fd = new FormData(); fd.append('csrf', csrf); fd.append('call_id', id);
    try{ await fetch('index.php?action=call_cancel', {method:'POST', body:fd}); } catch(e){}
  }
  fetchChats();
  if(activeChatId === wasConvId) fetchMessages(true);
}
$('#cancelCallBtn').addEventListener('click', cancelCall);

async function hangupCall(notifyServer){
  const id = activeCallId;
  const wasConvId = callPartnerConversationId;
  endCallCleanup();
  if(notifyServer && id){
    const fd = new FormData(); fd.append('csrf', csrf); fd.append('call_id', id);
    try{ await fetch('index.php?action=call_end', {method:'POST', body:fd}); } catch(e){}
  }
  fetchChats();
  if(activeChatId === wasConvId) fetchMessages(true);
}
$('#hangupBtn').addEventListener('click', ()=> hangupCall(true));

function endCallCleanup(){
  clearInterval(callTimerInterval); callTimerInterval = null;
  clearTimeout(callTimeoutTimer); callTimeoutTimer = null;
  clearInterval(callSignalPollTimer); callSignalPollTimer = null;
  clearInterval(icePollTimer); icePollTimer = null;
  clearTimeout(iceDisconnectTimer); iceDisconnectTimer = null;
  icePendingLocal = []; icePendingRemote = []; iceLastId = 0;
  stopRingtone();
  if(callRecorder && callRecorder.state !== 'inactive') stopCallRecording();
  if(pc){ try{ pc.getSenders().forEach(s=>{ try{ s.track && s.track.stop(); }catch(e){} }); pc.close(); } catch(e){} pc = null; }
  if(localStream){ localStream.getTracks().forEach(t=>t.stop()); localStream = null; }
  if(screenStream){ screenStream.getTracks().forEach(t=>t.stop()); screenStream = null; }
  activeCallId = null;
  callRole = null;
  incomingCallData = null;
  micOn = true; camOn = true; screenOn = false; currentFacingMode = 'user';
  $('#toggleMicBtn').classList.remove('active');
  $('#toggleCamBtn').classList.remove('active');
  $('#toggleScreenBtn').classList.remove('active');
  hideCallOverlay();
}

$('#toggleMicBtn').addEventListener('click', ()=>{
  if(!localStream) return;
  micOn = !micOn;
  localStream.getAudioTracks().forEach(t => { t.enabled = micOn; });
  $('#toggleMicBtn').classList.toggle('active', !micOn);
});
$('#toggleCamBtn').addEventListener('click', ()=>{
  if(!localStream || callType!=='video') return;
  camOn = !camOn;
  localStream.getVideoTracks().forEach(t => { t.enabled = camOn; });
  $('#toggleCamBtn').classList.toggle('active', !camOn);
});
$('#flipCamBtn').addEventListener('click', async ()=>{
  if(!pc || !localStream || callType!=='video' || screenOn) return;
  const newFacing = currentFacingMode === 'user' ? 'environment' : 'user';
  try{
    const newStream = await navigator.mediaDevices.getUserMedia({ audio:false, video:{facingMode:newFacing} });
    const newTrack = newStream.getVideoTracks()[0];
    const sender = pc.getSenders().find(s => s.track && s.track.kind === 'video');
    if(sender) await sender.replaceTrack(newTrack);

    const oldTrack = localStream.getVideoTracks()[0];
    if(oldTrack){ localStream.removeTrack(oldTrack); oldTrack.stop(); }
    localStream.addTrack(newTrack);
    newTrack.enabled = camOn;
    $('#localVideo').srcObject = localStream;
    currentFacingMode = newFacing;
  } catch(e){
    toast('امکان تعویض دوربین وجود ندارد');
  }
});
$('#toggleScreenBtn').addEventListener('click', async ()=>{
  if(!pc || callType!=='video') return;
  if(!screenOn){
    if(!navigator.mediaDevices.getDisplayMedia){ toast('این مرورگر از اشتراک‌گذاری صفحه پشتیبانی نمی‌کند'); return; }
    try{ screenStream = await navigator.mediaDevices.getDisplayMedia({video:true}); }
    catch(e){ return; }
    const screenTrack = screenStream.getVideoTracks()[0];
    const sender = pc.getSenders().find(s => s.track && s.track.kind === 'video');
    if(sender) await sender.replaceTrack(screenTrack);
    $('#localVideo').srcObject = screenStream;
    screenOn = true;
    $('#toggleScreenBtn').classList.add('active');
    screenTrack.addEventListener('ended', stopScreenShare);
  } else {
    stopScreenShare();
  }
});
async function stopScreenShare(){
  if(screenStream){ screenStream.getTracks().forEach(t=>t.stop()); screenStream = null; }
  if(pc && localStream){
    const camTrack = localStream.getVideoTracks()[0];
    const sender = pc.getSenders().find(s => s.track && s.track.kind === 'video');
    if(sender && camTrack) await sender.replaceTrack(camTrack);
    $('#localVideo').srcObject = localStream;
  }
  screenOn = false;
  $('#toggleScreenBtn').classList.remove('active');
}

let callRecorder = null;
let callRecordChunks = [];
let callRecordAudioCtx = null;
function startCallRecording(){
  const remoteEl = $('#remoteVideo');
  const remoteStream = remoteEl.srcObject;
  if(!remoteStream){ toast('هنوز تماسی برقرار نشده'); return; }
  try{
    callRecordAudioCtx = new (window.AudioContext || window.webkitAudioContext)();
    const dest = callRecordAudioCtx.createMediaStreamDestination();
    if(localStream && localStream.getAudioTracks().length){
      callRecordAudioCtx.createMediaStreamSource(new MediaStream(localStream.getAudioTracks())).connect(dest);
    }
    if(remoteStream.getAudioTracks().length){
      callRecordAudioCtx.createMediaStreamSource(new MediaStream(remoteStream.getAudioTracks())).connect(dest);
    }
    const mixedTracks = [...dest.stream.getAudioTracks()];
    if(callType === 'video' && remoteStream.getVideoTracks().length){
      mixedTracks.push(...remoteStream.getVideoTracks());
    }
    const combined = new MediaStream(mixedTracks);
    callRecordChunks = [];
    const recorderMimeType = MediaRecorder.isTypeSupported('video/webm;codecs=vp9,opus') ? 'video/webm;codecs=vp9,opus' : 'audio/webm';
    callRecorder = new MediaRecorder(combined, { mimeType: recorderMimeType });
    callRecorder.ondataavailable = (e)=>{ if(e.data.size > 0) callRecordChunks.push(e.data); };
    callRecorder.onstop = ()=>{
      const blob = new Blob(callRecordChunks, { type: recorderMimeType });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url; a.download = 'call-recording-' + Date.now() + (callType==='video' ? '.webm' : '.webm');
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(()=> URL.revokeObjectURL(url), 5000);
      if(callRecordAudioCtx){ callRecordAudioCtx.close(); callRecordAudioCtx = null; }
    };
    callRecorder.start();
    $('#toggleRecordBtn').classList.add('active');
    toast('ضبط تماس شروع شد — لطفاً به طرف مقابل اطلاع دهید');
  } catch(e){ toast('ضبط تماس با خطا مواجه شد'); }
}
function stopCallRecording(){
  if(callRecorder && callRecorder.state !== 'inactive'){ callRecorder.stop(); }
  callRecorder = null;
  $('#toggleRecordBtn').classList.remove('active');
}
$('#toggleRecordBtn').addEventListener('click', ()=>{
  if(callRecorder && callRecorder.state !== 'inactive') stopCallRecording();
  else startCallRecording();
});

async function checkIncomingCallNow(){
  if(activeCallId) return;
  try{
    const res = await fetch('index.php?action=check_incoming_call');
    const r = await res.json();
    if(r.ok && r.call) handleIncomingCall(r.call);
  } catch(e){}
}
function startIncomingCallPolling(){
  function loop(){
    incomingCallPollTimer = setTimeout(async ()=>{
      if(!document.hidden) await checkIncomingCallNow();
      loop();
    }, (typeof _rtConnected !== 'undefined' && _rtConnected) ? 15000 : (Date.now() - _lastActivity > 120000 ? 10000 : 4000));
  }
  loop();
}

let _pollTimer = null;
let _lastActivity = Date.now();
['pointerdown','keydown','touchstart','wheel'].forEach(ev => window.addEventListener(ev, ()=>{
  const wasIdle = (Date.now() - _lastActivity) > 30000;
  _lastActivity = Date.now();
  if(wasIdle && !document.hidden && typeof _pollNow === 'function') _pollNow();
}, {passive:true}));
let _rtConnected = false;
function _pollDelay(){
  if(_rtConnected) return 45000;
  const idle = Date.now() - _lastActivity;
  if(idle > 120000) return 12000;
  if(idle > 30000) return 6000;
  return 3000;
}
let _pollNow = null;
function startPolling(){
  function tick(){
    fetchChats();
    if(activeChatId) fetchMessages(false);
  }
  function schedule(){
    _pollTimer = setTimeout(()=>{ _pollTimer = null; tick(); schedule(); }, _pollDelay());
  }
  function resume(){
    if(_pollTimer) return;
    tick();
    schedule();
  }
  function pause(){
    if(_pollTimer){ clearTimeout(_pollTimer); _pollTimer = null; }
  }
  _pollNow = function(){ if(_pollTimer){ clearTimeout(_pollTimer); _pollTimer = null; } tick(); schedule(); };
  document.addEventListener('visibilitychange', ()=>{ document.hidden ? pause() : resume(); });
  if(!document.hidden) resume();
}

async function handleDeepLink(){
  const params = new URLSearchParams(location.search);
  const inviteCode = params.get('invite');
  const startUser = params.get('start');
  if(inviteCode){
    history.replaceState(null, '', location.pathname);
    const fd = new FormData(); fd.append('csrf', csrf); fd.append('invite_code', inviteCode);
    try{
      const res = await fetch('index.php?action=join_via_invite', {method:'POST', body:fd});
      const r = await res.json();
      if(r.ok){ toast('عضو شدید'); await fetchChats(); openChat(r.conversation_id); }
      else toast(r.message || 'لینک دعوت نامعتبر است');
    } catch(e){ toast('خطا در ارتباط با سرور'); }
  } else if(startUser){
    history.replaceState(null, '', location.pathname);
    try{
      const res = await fetch('index.php?action=get_user_by_username&username=' + encodeURIComponent(startUser));
      const r = await res.json();
      if(r.ok) openProfilePreview(r.user_id);
      else toast(r.message || 'کاربر یافت نشد');
    } catch(e){ toast('خطا در ارتباط با سرور'); }
  } else if(params.get('conv')){
    const cid = +params.get('conv'), callParam = +(params.get('call') || 0), act = params.get('act') || '';
    history.replaceState(null, '', location.pathname);
    try{ await fetchChats(); } catch(e){}
    if(cid) openChat(cid);
    if(callParam && act === 'answer'){ autoAnswerCallId = callParam; }
    if(callParam) checkIncomingNow();
    if(act === 'reply') setTimeout(()=>{ const m = $('#msgInput'); if(m) m.focus(); }, 600);
  } else if(params.get('c')){
    const channelUsername = params.get('c');
    history.replaceState(null, '', location.pathname);
    try{
      const res = await fetch('index.php?action=get_channel_by_username&username=' + encodeURIComponent(channelUsername));
      const r = await res.json();
      if(!r.ok){ toast('کانال یافت نشد'); return; }
      if(r.channel.is_member){ await fetchChats(); openChat(r.channel.id); return; }
      if(!(await uiConfirm('عضو «' + r.channel.title + '» شوید؟'))) return;
      const fd = new FormData(); fd.append('csrf', csrf); fd.append('username', channelUsername);
      const jres = await fetch('index.php?action=join_by_username', {method:'POST', body:fd});
      const jr = await jres.json();
      if(jr.ok){ toast('عضو شدید'); await fetchChats(); openChat(jr.conversation_id); }
      else toast(jr.message || 'عضویت ناموفق بود');
    } catch(e){ toast('خطا در ارتباط با سرور'); }
  }
}

(function(){
  const input = $('#msgInput');
  if(!input) return;
  const FORMATS = [
    {k:'b', label:'<b>B</b>', mark:'**', title:'بولد (Ctrl+B)'},
    {k:'i', label:'<i>I</i>', mark:'__', title:'کج (Ctrl+I)'},
    {k:'s', label:'<s>S</s>', mark:'~~', title:'خط‌خورده'},
    {k:'c', label:'&lt;/&gt;', mark:'`', title:'کد'},
    {k:'x', label:'•••', mark:'||', title:'اسپویلر'}
  ];
  function wrap(mark){
    const a = input.selectionStart, b = input.selectionEnd;
    if(a === b) return;
    const v = input.value, sel = v.slice(a, b);
    const already = v.slice(a - mark.length, a) === mark && v.slice(b, b + mark.length) === mark;
    if(already){
      input.value = v.slice(0, a - mark.length) + sel + v.slice(b + mark.length);
      input.setSelectionRange(a - mark.length, b - mark.length);
    } else {
      input.value = v.slice(0, a) + mark + sel + mark + v.slice(b);
      input.setSelectionRange(a + mark.length, b + mark.length);
    }
    input.dispatchEvent(new Event('input', {bubbles:true}));
    input.focus();
  }
  const bar = document.createElement('div');
  bar.id = 'fmtBar';
  bar.style.cssText = 'position:fixed;z-index:9999;display:none;gap:2px;padding:4px;background:var(--bg-panel,#fff);border:1px solid rgba(128,128,128,.25);border-radius:10px;box-shadow:0 6px 20px rgba(0,0,0,.18)';
  FORMATS.forEach(f=>{
    const btn = document.createElement('button');
    btn.type = 'button'; btn.title = f.title; btn.innerHTML = f.label;
    btn.style.cssText = 'border:0;background:transparent;color:inherit;min-width:32px;height:30px;border-radius:7px;font:inherit;font-size:14px;cursor:pointer';
    btn.addEventListener('mousedown', e=> e.preventDefault());
    btn.addEventListener('click', ()=>{ wrap(f.mark); refresh(); });
    bar.appendChild(btn);
  });
  document.body.appendChild(bar);
  function refresh(){
    if(document.activeElement !== input || input.selectionStart === input.selectionEnd){ bar.style.display = 'none'; return; }
    const r = input.getBoundingClientRect();
    bar.style.display = 'flex';
    bar.style.top = Math.max(8, r.top - 46) + 'px';
    bar.style.left = Math.min(window.innerWidth - bar.offsetWidth - 8, Math.max(8, r.left + 12)) + 'px';
  }
  ['mouseup','keyup','select','touchend','blur'].forEach(ev => input.addEventListener(ev, ()=> setTimeout(refresh, 0)));
  input.addEventListener('keydown', (e)=>{
    if(!(e.ctrlKey || e.metaKey) || e.altKey) return;
    const k = e.key.toLowerCase();
    const f = k === 'b' ? '**' : (k === 'i' ? '__' : (e.shiftKey && k === 'x' ? '~~' : null));
    if(f && input.selectionStart !== input.selectionEnd){ e.preventDefault(); wrap(f); }
  });
})();

async function mediaBlobFallback(el){
  if(!el || el.dataset.blobFallback) return;
  const src = el.currentSrc || el.src;
  if(!src || src.startsWith('blob:') || src.startsWith('data:')) return;
  el.dataset.blobFallback = '1';
  try{
    const r = await fetch(src, {cache:'no-store', credentials:'same-origin'});
    if(!r.ok) return;
    const blob = await r.blob();
    const wantPlay = el.dataset.wantPlay === '1' || el.autoplay;
    el.src = URL.createObjectURL(blob);
    el.load();
    if(wantPlay) el.play().catch(()=>{});
  } catch(_){}
}
document.addEventListener('error', (e)=>{
  const el = e.target;
  if(el && (el.tagName === 'AUDIO' || el.tagName === 'VIDEO') && (el.dataset.wantPlay === '1' || el.autoplay)) mediaBlobFallback(el);
}, true);

(function(){
  let ws = null, retry = 0, pokeTimer = null, stopped = false;
  function poke(kind){
    if(kind === 'call' && typeof checkIncomingCallNow === 'function') checkIncomingCallNow();
    if(pokeTimer) return;
    pokeTimer = setTimeout(()=>{ pokeTimer = null; if(typeof _pollNow === 'function' && !document.hidden) _pollNow(); }, 120);
  }
  async function connect(){
    if(stopped || (ws && ws.readyState <= 1)) return;
    let cfg;
    try{ cfg = await (await fetch('index.php?action=rt_config')).json(); } catch(e){ return schedule(); }
    if(!cfg.ok || !cfg.enabled){ stopped = true; return; }
    try{ ws = new WebSocket(cfg.url + (cfg.url.includes('?') ? '&' : '?') + 'token=' + encodeURIComponent(cfg.token)); }
    catch(e){ return schedule(); }
    ws.onopen = ()=>{ retry = 0; };
    ws.onmessage = (ev)=>{
      let m; try{ m = JSON.parse(ev.data); } catch(_){ return; }
      if(m.t === 'hello'){ _rtConnected = true; poke(); return; }
      if(m.t === 'poke' || m.t === 'typing' || m.t === 'call') poke(m.t);
    };
    ws.onclose = ()=>{ _rtConnected = false; ws = null; if(typeof _pollNow === 'function' && !document.hidden) _pollNow(); schedule(); };
    ws.onerror = ()=>{ try{ ws.close(); }catch(_){} };
  }
  function schedule(){
    if(stopped) return;
    retry = Math.min(retry + 1, 6);
    setTimeout(connect, Math.min(30000, 1000 * Math.pow(2, retry)) + Math.random() * 500);
  }
  setInterval(()=>{ if(ws && ws.readyState === 1) try{ ws.send('ping'); }catch(_){} }, 25000);
  document.addEventListener('visibilitychange', ()=>{ if(!document.hidden && !ws) connect(); });
  window.addEventListener('online', ()=>{ if(!ws) connect(); });
  setTimeout(connect, 600);
})();

document.addEventListener('keydown', (e)=>{
  const mod = e.ctrlKey || e.metaKey;
  if(mod && (e.key === 'k' || e.key === 'K')){
    e.preventDefault();
    const si = $('#searchInput'); if(si){ si.focus(); si.select(); }
    return;
  }
  if(e.key === 'Escape'){
    const si = $('#searchInput');
    if(document.activeElement === si && si.value){ si.value = ''; si.dispatchEvent(new Event('input')); return; }
    if(document.activeElement && /^(INPUT|TEXTAREA)$/.test(document.activeElement.tagName) && document.activeElement.id === 'msgInput' && document.activeElement.value) return;
    { const csb = $('#chatSearchBar'); if(csb && csb.classList.contains('show')){ const cc = $('#closeChatSearch'); if(cc) cc.click(); return; } }
    { const ep = $('#emojiPicker'), am = $('#attachMenu'), bd = $('#emojiSheetBackdrop');
      if(bd && bd.classList.contains('open')){ bd.click(); if(bd.classList.contains('open')) bd.classList.remove('open'); return; }
      if((ep && ep.classList.contains('open')) || (am && am.classList.contains('open'))){
        if(ep) ep.classList.remove('open'); if(am) am.classList.remove('open');
        return;
      } }
    if(document.querySelector('.modal.open, .overlay.open, .context-menu.open, .dropdown.open, #atSheet:not([hidden])')) return;
    if(activeChatId && typeof $('#backBtn').click === 'function' && getComputedStyle($('#backBtn')).display !== 'none') $('#backBtn').click();
  }
  if(e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')){
    const items = Array.from(document.querySelectorAll('#chatList .chat-item:not(.archive-row)'));
    if(!items.length) return;
    let i = items.findIndex(x=> x.classList.contains('active'));
    i = e.key === 'ArrowDown' ? Math.min(items.length-1, i+1) : Math.max(0, i < 0 ? 0 : i-1);
    e.preventDefault(); items[i].click();
  }
});

(function(){
  const bar = document.createElement('div');
  bar.id = 'connBar';
  bar.setAttribute('role','status');
  bar.style.cssText = 'position:fixed;top:0;left:0;right:0;z-index:99999;background:#e8912b;color:#fff;text-align:center;font-size:13px;font-weight:600;padding:6px 10px;transform:translateY(-110%);transition:transform .25s;pointer-events:none';
  bar.textContent = 'اتصال برقرار نیست؛ در حال تلاش مجدد…';
  document.body.appendChild(bar);
  let fails = 0, shown = false;
  function setShown(v){ if(v === shown) return; shown = v; bar.style.transform = v ? 'translateY(0)' : 'translateY(-110%)'; }
  const origFetch = window.fetch.bind(window);
  window.fetch = function(input, init){
    const url = typeof input === 'string' ? input : (input && input.url) || '';
    const mine = url.indexOf('index.php') === 0 || url.indexOf(location.origin) === 0;
    return origFetch(input, init).then(function(res){ if(mine){ fails = 0; setShown(false); } return res; },
      function(err){ if(mine){ fails++; if(fails >= 2 || !navigator.onLine) setShown(true); } throw err; });
  };
  window.addEventListener('offline', ()=> setShown(true));
  window.addEventListener('online', ()=>{ fails = 0; setShown(false); if(typeof _pollNow === 'function') _pollNow(); });
})();

(function(){
  async function sendPicked(files){
    if(!activeChatId){ toast('اول یک گفتگو را باز کنید'); return; }
    const list = Array.from(files || []);
    if(!list.length) return;
    const names = list.length === 1 ? ('«' + list[0].name + '»') : (toFa(String(list.length)) + ' فایل');
    if(!(await uiConfirm('ارسال ' + names + ' در این گفتگو؟'))) return;
    for(const f of list){
      if(f.size > 60*1024*1024){ toast('«' + f.name + '» بیشتر از ۶۰ مگابایت است'); continue; }
      await sendFileMessage(/^image\/(jpeg|png|gif|webp)$/.test(f.type) ? 'image' : 'document', f);
    }
  }
  const input = $('#msgInput');
  if(input) input.addEventListener('paste', (e)=>{
    const files = e.clipboardData && e.clipboardData.files;
    if(files && files.length){ e.preventDefault(); sendPicked(files); }
  });
  let dragDepth = 0;
  const hasFiles = (e)=> e.dataTransfer && Array.from(e.dataTransfer.types || []).indexOf('Files') !== -1;
  window.addEventListener('dragenter', (e)=>{ if(hasFiles(e)){ dragDepth++; document.body.classList.add('drop-hint'); } });
  window.addEventListener('dragleave', (e)=>{ if(hasFiles(e)){ dragDepth = Math.max(0, dragDepth-1); if(!dragDepth) document.body.classList.remove('drop-hint'); } });
  window.addEventListener('dragover', (e)=>{ if(hasFiles(e)) e.preventDefault(); });
  window.addEventListener('drop', (e)=>{
    if(!hasFiles(e)) return;
    e.preventDefault(); dragDepth = 0; document.body.classList.remove('drop-hint');
    sendPicked(e.dataTransfer.files);
  });
  const st = document.createElement('style');
  st.textContent = 'body.drop-hint::after{content:"فایل را اینجا رها کنید";position:fixed;inset:0;z-index:99998;display:flex;align-items:center;justify-content:center;font-size:22px;font-weight:700;color:var(--accent,#2AABEE);background:rgba(255,255,255,.82);border:3px dashed var(--accent,#2AABEE);margin:10px;border-radius:18px;pointer-events:none}';
  document.head.appendChild(st);
})();

applyAutoThemeIfNeeded();
updateSendIcon();
fetchChats();
loadFolders();
startPolling();
startIncomingCallPolling();
handleDeepLink();

})();
</script>
<link rel="stylesheet" href="assets/extra.css?v=<?= (int) @filemtime(__DIR__ . '/assets/extra.css') ?>">
<script><?= skin_js() ?></script>
<script src="assets/extra.js?v=<?= (int) @filemtime(__DIR__ . '/assets/extra.js') ?>"></script>
<link rel="stylesheet" href="assets/music.css?v=<?= (int) @filemtime(__DIR__ . '/assets/music.css') ?>">
<script src="assets/music.js?v=<?= (int) @filemtime(__DIR__ . '/assets/music.js') ?>"></script>
</body>
</html>