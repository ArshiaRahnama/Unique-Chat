<?php
require_once __DIR__ . '/config.php';

$pdo = db();
$me = current_user();
$api = (string) ($_GET['api'] ?? '');

const SHOP_STATUSES = ['new', 'paid_claimed', 'confirmed', 'shipped', 'done', 'cancelled'];
const SHOP_STATUS_FA = ['new' => 'در انتظار پرداخت', 'paid_claimed' => 'پرداخت اعلام شد', 'confirmed' => 'تأیید شد', 'shipped' => 'ارسال شد', 'done' => 'تحویل شد', 'cancelled' => 'لغو شد'];

function shop_chat(PDO $pdo, int $from, int $to, string $text): void {
    try {
        if ($from === $to || is_blocked_between($pdo, $from, $to)) return;
        $st = $pdo->prepare("SELECT cm1.conversation_id FROM conversation_members cm1
            JOIN conversation_members cm2 ON cm1.conversation_id = cm2.conversation_id
            JOIN conversations c ON c.id = cm1.conversation_id
            WHERE cm1.user_id = ? AND cm2.user_id = ? AND c.type = 'private' AND c.is_saved = 0 LIMIT 1");
        $st->execute([$from, $to]);
        $conv = (int) $st->fetchColumn();
        if (!$conv) {
            $pdo->prepare("INSERT INTO conversations (type, is_saved, created_by) VALUES ('private', 0, ?)")->execute([$from]);
            $conv = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO conversation_members (conversation_id, user_id) VALUES (?,?), (?,?)")->execute([$conv, $from, $conv, $to]);
        }
        $pdo->prepare("UPDATE conversation_members SET is_hidden = 0 WHERE conversation_id = ?")->execute([$conv]);
        $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, type, body) VALUES (?, ?, 'text', ?)")->execute([$conv, $from, mb_substr($text, 0, 3900)]);
        rt_notify_conversation($conv, $from);
        $nm = $pdo->prepare("SELECT full_name FROM users WHERE id = ?");
        $nm->execute([$from]);
        notify_new_message_push($conv, $from, (string) $nm->fetchColumn(), 'text', $text);
    } catch (Throwable $e) { /* پیام چت نباید سفارش را خراب کند */ }
}

function shop_money($n): string { return number_format((int) $n); }

function shop_order_view(PDO $pdo, array $o, bool $withCard): array {
    $out = ['id' => (int) $o['id'], 'shop_id' => (int) $o['shop_id'], 'status' => $o['status'], 'total' => (int) $o['total'],
        'items' => json_decode((string) $o['items'], true) ?: [], 'address' => $o['address'], 'note' => $o['note'], 'created_at' => $o['created_at'],
        'pay_ref' => $o['pay_ref'] ?? null];
    $m = $pdo->prepare("SELECT zp_merchant FROM shops WHERE id = ?");
    $m->execute([(int) $o['shop_id']]);
    $out['online'] = (string) $m->fetchColumn() !== '';
    if ($withCard) {
        $c = $pdo->prepare("SELECT uc.pan, uc.holder, uc.bank FROM shops s JOIN user_cards uc ON uc.id = s.card_id AND uc.user_id = s.owner_id WHERE s.id = ?");
        $c->execute([(int) $o['shop_id']]);
        $out['card'] = $c->fetch() ?: null;
    }
    return $out;
}

function shop_mine(PDO $pdo, int $uid): ?array {
    $st = $pdo->prepare("SELECT * FROM shops WHERE owner_id = ?");
    $st->execute([$uid]);
    return $st->fetch() ?: null;
}

if ($api !== '') {
    if (!$me) json_response(['ok' => false, 'error' => 'login_required'], 401);
    $myId = (int) $me['id'];
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    if ($isPost) check_csrf();
    ensure_card_tables($pdo);

    switch ($api) {
        case 'catalog': {
            $slug = strtolower(trim((string) ($_GET['s'] ?? '')));
            $st = $pdo->prepare("SELECT s.id, s.owner_id, s.slug, s.name, s.about, s.is_open, u.full_name AS owner_name FROM shops s JOIN users u ON u.id = s.owner_id WHERE s.slug = ? AND u.is_banned = 0");
            $st->execute([$slug]);
            $shop = $st->fetch();
            if (!$shop) json_response(['ok' => false, 'error' => 'shop_not_found'], 404);
            $p = $pdo->prepare("SELECT id, title, description, price, image, stock FROM shop_products WHERE shop_id = ? AND is_active = 1 ORDER BY id DESC LIMIT 300");
            $p->execute([(int) $shop['id']]);
            $products = array_map(fn($r) => ['id' => (int) $r['id'], 'title' => $r['title'], 'description' => $r['description'], 'price' => (int) $r['price'],
                'image' => $r['image'] && upload_file_exists($r['image']) ? $r['image'] : null, 'stock' => $r['stock'] === null ? null : (int) $r['stock']], $p->fetchAll());
            json_response(['ok' => true, 'shop' => ['name' => $shop['name'], 'about' => $shop['about'], 'slug' => $shop['slug'], 'is_open' => (bool) $shop['is_open'], 'owner_name' => $shop['owner_name']],
                'is_owner' => (int) $shop['owner_id'] === $myId, 'products' => $products]);
        }

        case 'mine': {
            $shop = shop_mine($pdo, $myId);
            $cards = $pdo->prepare("SELECT id, pan, holder, bank FROM user_cards WHERE user_id = ? ORDER BY id");
            $cards->execute([$myId]);
            $res = ['ok' => true, 'shop' => null, 'products' => [], 'orders' => [], 'cards' => $cards->fetchAll()];
            if ($shop) {
                $res['shop'] = ['name' => $shop['name'], 'slug' => $shop['slug'], 'about' => $shop['about'], 'card_id' => $shop['card_id'] ? (int) $shop['card_id'] : null, 'is_open' => (bool) $shop['is_open'], 'zp_set' => (string) $shop['zp_merchant'] !== ''];
                $p = $pdo->prepare("SELECT id, title, description, price, image, stock, is_active FROM shop_products WHERE shop_id = ? ORDER BY id DESC LIMIT 300");
                $p->execute([(int) $shop['id']]);
                $res['products'] = array_map(fn($r) => ['id' => (int) $r['id'], 'title' => $r['title'], 'description' => $r['description'], 'price' => (int) $r['price'],
                    'image' => $r['image'], 'stock' => $r['stock'] === null ? null : (int) $r['stock'], 'is_active' => (bool) $r['is_active']], $p->fetchAll());
                $o = $pdo->prepare("SELECT o.*, u.full_name AS buyer_name, u.username AS buyer_username FROM shop_orders o JOIN users u ON u.id = o.buyer_id WHERE o.shop_id = ? ORDER BY o.id DESC LIMIT 100");
                $o->execute([(int) $shop['id']]);
                foreach ($o->fetchAll() as $row) { $v = shop_order_view($pdo, $row, false); $v['buyer_name'] = $row['buyer_name']; $v['buyer_username'] = $row['buyer_username']; $res['orders'][] = $v; }
            }
            json_response($res);
        }

        case 'my_orders': {
            $o = $pdo->prepare("SELECT o.*, s.name AS shop_name, s.slug AS shop_slug FROM shop_orders o JOIN shops s ON s.id = o.shop_id WHERE o.buyer_id = ? ORDER BY o.id DESC LIMIT 50");
            $o->execute([$myId]);
            $list = [];
            foreach ($o->fetchAll() as $row) { $v = shop_order_view($pdo, $row, $row['status'] === 'new'); $v['shop_name'] = $row['shop_name']; $v['shop_slug'] = $row['shop_slug']; $list[] = $v; }
            json_response(['ok' => true, 'orders' => $list]);
        }

        case 'create_shop':
        case 'update_shop': {
            if (!$isPost) json_response(['ok' => false, 'error' => 'post_required'], 405);
            $name = trim(mb_substr((string) ($_POST['name'] ?? ''), 0, 80));
            $about = trim(mb_substr((string) ($_POST['about'] ?? ''), 0, 300));
            if (mb_strlen($name) < 2) json_response(['ok' => false, 'message' => 'نام فروشگاه را وارد کنید.'], 422);
            $cardId = (int) ($_POST['card_id'] ?? 0);
            if ($cardId) {
                $c = $pdo->prepare("SELECT 1 FROM user_cards WHERE id = ? AND user_id = ?");
                $c->execute([$cardId, $myId]);
                if (!$c->fetchColumn()) json_response(['ok' => false, 'message' => 'کارت انتخاب‌شده متعلق به شما نیست.'], 422);
            }
            $cardId = $cardId ?: null;
            $shop = shop_mine($pdo, $myId);
            if ($api === 'create_shop') {
                if ($shop) json_response(['ok' => false, 'message' => 'شما از قبل فروشگاه دارید.'], 409);
                $slug = strtolower(trim((string) ($_POST['slug'] ?? '')));
                if (!preg_match('/^[a-z0-9_]{3,30}$/', $slug)) json_response(['ok' => false, 'message' => 'آدرس فروشگاه باید ۳ تا ۳۰ حرف کوچک انگلیسی، عدد یا زیرخط باشد.'], 422);
                try {
                    $pdo->prepare("INSERT INTO shops (owner_id, slug, name, about, card_id) VALUES (?,?,?,?,?)")->execute([$myId, $slug, $name, $about, $cardId]);
                } catch (PDOException $e) { json_response(['ok' => false, 'message' => 'این آدرس قبلاً گرفته شده است.'], 409); }
                json_response(['ok' => true, 'slug' => $slug]);
            }
            if (!$shop) json_response(['ok' => false, 'message' => 'فروشگاهی ندارید.'], 404);
            $open = !empty($_POST['is_open']) ? 1 : 0;
            $zp = trim((string) ($_POST['zp_merchant'] ?? ''));
            $zpSql = ''; $zpArgs = [];
            if (!empty($_POST['zp_clear'])) { $zpSql = ', zp_merchant = NULL'; }
            elseif ($zp !== '') {
                if (!preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $zp)) json_response(['ok' => false, 'message' => 'شناسهٔ درگاه زرین‌پال باید ۳۶ کاراکتر (مثل xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx) باشد.'], 422);
                $zpSql = ', zp_merchant = ?'; $zpArgs = [strtolower($zp)];
            }
            $pdo->prepare("UPDATE shops SET name = ?, about = ?, card_id = ?, is_open = ?$zpSql WHERE id = ?")->execute(array_merge([$name, $about, $cardId, $open], $zpArgs, [(int) $shop['id']]));
            json_response(['ok' => true]);
        }

        case 'save_product': {
            if (!$isPost) json_response(['ok' => false, 'error' => 'post_required'], 405);
            $shop = shop_mine($pdo, $myId);
            if (!$shop) json_response(['ok' => false, 'message' => 'ابتدا فروشگاه بسازید.'], 404);
            $id = (int) ($_POST['id'] ?? 0);
            $title = trim(mb_substr((string) ($_POST['title'] ?? ''), 0, 100));
            $desc = trim(mb_substr((string) ($_POST['description'] ?? ''), 0, 500));
            $price = (string) ($_POST['price'] ?? '');
            if (mb_strlen($title) < 2) json_response(['ok' => false, 'message' => 'نام محصول را وارد کنید.'], 422);
            if (!ctype_digit($price) || (int) $price < 1 || (int) $price > 9999999999) json_response(['ok' => false, 'message' => 'قیمت (به تومان) باید یک عدد صحیح مثبت باشد.'], 422);
            $stockRaw = trim((string) ($_POST['stock'] ?? ''));
            if ($stockRaw !== '' && (!ctype_digit($stockRaw) || (int) $stockRaw > 1000000)) json_response(['ok' => false, 'message' => 'موجودی باید عدد صحیح باشد (خالی = نامحدود).'], 422);
            $stock = $stockRaw === '' ? null : (int) $stockRaw;
            $active = isset($_POST['is_active']) && $_POST['is_active'] === '0' ? 0 : 1;
            $img = null;
            if (!empty($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
                $up = handle_upload('image', ['jpg', 'jpeg', 'png', 'webp', 'gif'], true);
                if (!$up) json_response(['ok' => false, 'message' => 'عکس معتبر نیست (jpg/png/webp/gif).'], 422);
                $img = $up['path'];
            }
            if ($id) {
                $own = $pdo->prepare("SELECT image FROM shop_products WHERE id = ? AND shop_id = ?");
                $own->execute([$id, (int) $shop['id']]);
                $row = $own->fetch();
                if (!$row) json_response(['ok' => false, 'message' => 'محصول پیدا نشد.'], 404);
                $pdo->prepare("UPDATE shop_products SET title = ?, description = ?, price = ?, stock = ?, is_active = ?, image = ? WHERE id = ?")
                    ->execute([$title, $desc, (int) $price, $stock, $active, $img ?? $row['image'], $id]);
                json_response(['ok' => true, 'id' => $id]);
            }
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM shop_products WHERE shop_id = ?");
            $cnt->execute([(int) $shop['id']]);
            if ((int) $cnt->fetchColumn() >= 200) json_response(['ok' => false, 'message' => 'حداکثر ۲۰۰ محصول.'], 422);
            $pdo->prepare("INSERT INTO shop_products (shop_id, title, description, price, image, stock, is_active) VALUES (?,?,?,?,?,?,?)")
                ->execute([(int) $shop['id'], $title, $desc, (int) $price, $img, $stock, $active]);
            json_response(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
        }

        case 'delete_product': {
            if (!$isPost) json_response(['ok' => false, 'error' => 'post_required'], 405);
            $shop = shop_mine($pdo, $myId);
            if (!$shop) json_response(['ok' => false], 404);
            $pdo->prepare("DELETE FROM shop_products WHERE id = ? AND shop_id = ?")->execute([(int) ($_POST['id'] ?? 0), (int) $shop['id']]);
            json_response(['ok' => true]);
        }

        case 'order': {
            if (!$isPost) json_response(['ok' => false, 'error' => 'post_required'], 405);
            $slug = strtolower(trim((string) ($_POST['s'] ?? '')));
            $st = $pdo->prepare("SELECT s.* FROM shops s JOIN users u ON u.id = s.owner_id WHERE s.slug = ? AND u.is_banned = 0");
            $st->execute([$slug]);
            $shop = $st->fetch();
            if (!$shop) json_response(['ok' => false, 'message' => 'فروشگاه پیدا نشد.'], 404);
            if (!(int) $shop['is_open']) json_response(['ok' => false, 'message' => 'این فروشگاه فعلاً سفارش نمی‌گیرد.'], 409);
            if ((int) $shop['owner_id'] === $myId) json_response(['ok' => false, 'message' => 'از فروشگاه خودتان نمی‌توانید خرید کنید.'], 422);
            $address = trim(mb_substr((string) ($_POST['address'] ?? ''), 0, 300));
            $note = trim(mb_substr((string) ($_POST['note'] ?? ''), 0, 300));
            if (mb_strlen($address) < 5) json_response(['ok' => false, 'message' => 'آدرس یا توضیح تحویل را وارد کنید.'], 422);
            $raw = json_decode((string) ($_POST['items'] ?? '[]'), true);
            if (!is_array($raw) || !$raw || count($raw) > 30) json_response(['ok' => false, 'message' => 'سبد خرید خالی یا بیش از حد بزرگ است.'], 422);
            $qty = [];
            foreach ($raw as $it) {
                $pid = (int) ($it['id'] ?? 0); $q = (int) ($it['qty'] ?? 0);
                if ($pid <= 0 || $q < 1 || $q > 99) json_response(['ok' => false, 'message' => 'تعداد کالاها معتبر نیست.'], 422);
                $qty[$pid] = ($qty[$pid] ?? 0) + $q;
            }
            $rc = $pdo->prepare("SELECT COUNT(*) FROM shop_orders WHERE buyer_id = ? AND created_at > (NOW() - INTERVAL 1 HOUR)");
            $rc->execute([$myId]);
            if ((int) $rc->fetchColumn() >= 10) json_response(['ok' => false, 'message' => 'تعداد سفارش‌های ساعت اخیر زیاد است؛ کمی بعد دوباره امتحان کنید.'], 429);

            $pdo->beginTransaction();
            try {
                $lines = []; $total = 0;
                $sel = $pdo->prepare("SELECT id, title, price, stock FROM shop_products WHERE id = ? AND shop_id = ? AND is_active = 1 FOR UPDATE");
                foreach ($qty as $pid => $q) {
                    $sel->execute([$pid, (int) $shop['id']]);
                    $p = $sel->fetch();
                    if (!$p) { $pdo->rollBack(); json_response(['ok' => false, 'message' => 'یکی از کالاها دیگر موجود نیست.'], 409); }
                    if ($p['stock'] !== null && (int) $p['stock'] < $q) { $pdo->rollBack(); json_response(['ok' => false, 'message' => 'موجودی «' . $p['title'] . '» کافی نیست.'], 409); }
                    if ($p['stock'] !== null) $pdo->prepare("UPDATE shop_products SET stock = stock - ? WHERE id = ?")->execute([$q, $pid]);
                    $lines[] = ['id' => (int) $p['id'], 'title' => $p['title'], 'price' => (int) $p['price'], 'qty' => $q];
                    $total += (int) $p['price'] * $q;
                }
                $pdo->prepare("INSERT INTO shop_orders (shop_id, buyer_id, items, total, address, note) VALUES (?,?,?,?,?,?)")
                    ->execute([(int) $shop['id'], $myId, json_encode($lines, JSON_UNESCAPED_UNICODE), $total, $address, $note]);
                $orderId = (int) $pdo->lastInsertId();
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                json_response(['ok' => false, 'message' => 'ثبت سفارش انجام نشد؛ دوباره تلاش کنید.'], 500);
            }
            $txt = "🛒 سفارش جدید #$orderId\n";
            foreach ($lines as $l) $txt .= '• ' . $l['title'] . ' × ' . $l['qty'] . ' = ' . shop_money($l['price'] * $l['qty']) . " تومان\n";
            $txt .= 'جمع: ' . shop_money($total) . " تومان\nآدرس: $address" . ($note !== '' ? "\nتوضیح: $note" : '');
            shop_chat($pdo, $myId, (int) $shop['owner_id'], $txt);
            $row = $pdo->prepare("SELECT * FROM shop_orders WHERE id = ?"); $row->execute([$orderId]);
            json_response(['ok' => true, 'order' => shop_order_view($pdo, $row->fetch(), true)]);
        }

        case 'pay_online': {
            if (!$isPost) json_response(['ok' => false, 'error' => 'post_required'], 405);
            $oid = (int) ($_POST['order_id'] ?? 0);
            $st = $pdo->prepare("SELECT o.*, s.zp_merchant, s.name AS shop_name FROM shop_orders o JOIN shops s ON s.id = o.shop_id WHERE o.id = ? AND o.buyer_id = ?");
            $st->execute([$oid, $myId]);
            $o = $st->fetch();
            if (!$o) json_response(['ok' => false, 'message' => 'سفارش پیدا نشد.'], 404);
            if ($o['status'] !== 'new') json_response(['ok' => false, 'message' => 'این سفارش در وضعیت قابل پرداخت نیست.'], 409);
            if ((string) $o['zp_merchant'] === '') json_response(['ok' => false, 'message' => 'این فروشگاه پرداخت آنلاین ندارد.'], 409);
            $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
            $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
            if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) json_response(['ok' => false, 'message' => 'آدرس سایت نامعتبر است.'], 400);
            $dir = rtrim(str_replace('\\', '/', dirname((string) $_SERVER['SCRIPT_NAME'])), '/');
            $cb = "$scheme://$host$dir/shop.php?pay=cb&order=$oid";
            $r = shop_zp_call('request', ['merchant_id' => $o['zp_merchant'], 'amount' => (int) $o['total'] * 10, 'callback_url' => $cb,
                'description' => 'سفارش #' . $oid . ' از ' . $o['shop_name'], 'metadata' => (preg_match('/^09[0-9]{9}$/', (string) $me['phone']) ? ['mobile' => (string) $me['phone']] : new stdClass())]);
            $code = (int) ($r['data']['code'] ?? 0);
            $auth = (string) ($r['data']['authority'] ?? '');
            if ($code !== 100 || $auth === '') json_response(['ok' => false, 'message' => 'اتصال به درگاه برقرار نشد' . ($code ? " (کد $code)" : '') . '؛ کمی بعد دوباره تلاش کنید یا کارت‌به‌کارت بزنید.'], 502);
            $pdo->prepare("UPDATE shop_orders SET pay_authority = ? WHERE id = ?")->execute([$auth, $oid]);
            $payBase = rtrim(setting('shop_zp_base', 'https://payment.zarinpal.com'), '/');
            json_response(['ok' => true, 'url' => $payBase . '/pg/StartPay/' . $auth]);
        }

        case 'pay_claim': {
            if (!$isPost) json_response(['ok' => false, 'error' => 'post_required'], 405);
            $oid = (int) ($_POST['order_id'] ?? 0);
            $st = $pdo->prepare("SELECT o.*, s.owner_id FROM shop_orders o JOIN shops s ON s.id = o.shop_id WHERE o.id = ? AND o.buyer_id = ?");
            $st->execute([$oid, $myId]);
            $o = $st->fetch();
            if (!$o) json_response(['ok' => false, 'message' => 'سفارش پیدا نشد.'], 404);
            if ($o['status'] !== 'new') json_response(['ok' => false, 'message' => 'وضعیت این سفارش دیگر قابل تغییر با این دکمه نیست.'], 409);
            $pdo->prepare("UPDATE shop_orders SET status = 'paid_claimed', updated_at = NOW() WHERE id = ?")->execute([$oid]);
            shop_chat($pdo, $myId, (int) $o['owner_id'], "💳 پرداخت سفارش #$oid انجام شد؛ لطفاً بررسی و تأیید کنید.");
            json_response(['ok' => true]);
        }

        case 'set_status': {
            if (!$isPost) json_response(['ok' => false, 'error' => 'post_required'], 405);
            $oid = (int) ($_POST['order_id'] ?? 0);
            $to = (string) ($_POST['status'] ?? '');
            if (!in_array($to, ['confirmed', 'shipped', 'done', 'cancelled'], true)) json_response(['ok' => false, 'message' => 'وضعیت نامعتبر.'], 422);
            $shop = shop_mine($pdo, $myId);
            if (!$shop) json_response(['ok' => false], 403);
            $pdo->beginTransaction();
            $st = $pdo->prepare("SELECT * FROM shop_orders WHERE id = ? AND shop_id = ? FOR UPDATE");
            $st->execute([$oid, (int) $shop['id']]);
            $o = $st->fetch();
            if (!$o) { $pdo->rollBack(); json_response(['ok' => false, 'message' => 'سفارش پیدا نشد.'], 404); }
            if (in_array($o['status'], ['done', 'cancelled'], true)) { $pdo->rollBack(); json_response(['ok' => false, 'message' => 'این سفارش بسته شده است.'], 409); }
            if ($to === 'cancelled') {
                foreach (json_decode((string) $o['items'], true) ?: [] as $l) {
                    $pdo->prepare("UPDATE shop_products SET stock = stock + ? WHERE id = ? AND shop_id = ? AND stock IS NOT NULL")->execute([(int) $l['qty'], (int) $l['id'], (int) $shop['id']]);
                }
            }
            $pdo->prepare("UPDATE shop_orders SET status = ?, updated_at = NOW() WHERE id = ?")->execute([$to, $oid]);
            $pdo->commit();
            $label = SHOP_STATUS_FA[$to];
            shop_chat($pdo, $myId, (int) $o['buyer_id'], "📦 وضعیت سفارش #$oid از «" . $shop['name'] . "»: $label");
            json_response(['ok' => true]);
        }

        default:
            json_response(['ok' => false, 'error' => 'unknown_api'], 404);
    }
}

function shop_pay_callback(PDO $pdo): void {
    $oid = (int) ($_GET['order'] ?? 0);
    $auth = (string) ($_GET['Authority'] ?? '');
    $status = (string) ($_GET['Status'] ?? '');
    $render = function (bool $ok, string $msg) {
        header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
        $c = $ok ? '#2fa36b' : '#e5484d';
        echo '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>نتیجهٔ پرداخت</title></head>'
           . '<body style="font-family:Tahoma,sans-serif;display:grid;place-items:center;min-height:90vh;margin:0;text-align:center;padding:20px">'
           . '<div><div style="font-size:54px;color:' . $c . '">' . ($ok ? '✓' : '✕') . '</div><h2>' . htmlspecialchars($msg, ENT_QUOTES) . '</h2>'
           . '<p><a href="shop.php?orders=1" style="display:inline-block;padding:12px 26px;border-radius:12px;background:#2aabee;color:#04283d;text-decoration:none;font-weight:bold">سفارش‌های من</a></p></div></body></html>';
    };
    if ($oid <= 0 || $auth === '') { $render(false, 'تراکنش نامعتبر است.'); return; }
    $st = $pdo->prepare("SELECT o.*, s.zp_merchant, s.owner_id, s.name AS shop_name FROM shop_orders o JOIN shops s ON s.id = o.shop_id WHERE o.id = ? AND o.pay_authority = ?");
    $st->execute([$oid, $auth]);
    $o = $st->fetch();
    if (!$o) { $render(false, 'تراکنش نامعتبر است.'); return; }
    if ($o['pay_ref']) { $render(true, 'پرداخت قبلاً ثبت شده است. کد پیگیری: ' . $o['pay_ref']); return; }
    if ($status !== 'OK') { $render(false, 'پرداخت انجام نشد یا لغو شد. می‌توانید دوباره تلاش کنید.'); return; }
    $r = shop_zp_call('verify', ['merchant_id' => $o['zp_merchant'], 'amount' => (int) $o['total'] * 10, 'authority' => $auth]);
    $code = (int) ($r['data']['code'] ?? 0);
    $ref = (string) ($r['data']['ref_id'] ?? '');
    if (!in_array($code, [100, 101], true) || $ref === '') { $render(false, 'تأیید پرداخت از درگاه انجام نشد. اگر مبلغ کسر شده، تا چند ساعت به حساب برمی‌گردد.'); return; }
    $late = false;
    $pdo->beginTransaction();
    $lock = $pdo->prepare("SELECT status, pay_ref FROM shop_orders WHERE id = ? FOR UPDATE");
    $lock->execute([$oid]);
    $cur = $lock->fetch();
    if ($cur && !$cur['pay_ref']) {
        if (in_array($cur['status'], ['new', 'paid_claimed'], true)) {
            $pdo->prepare("UPDATE shop_orders SET status = 'confirmed', pay_ref = ?, paid_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$ref, $oid]);
        } else { $late = true; $pdo->prepare("UPDATE shop_orders SET pay_ref = ?, paid_at = NOW() WHERE id = ?")->execute([$ref, $oid]); }
        $fresh = true;
    } else { $fresh = false; }
    $pdo->commit();
    if ($fresh) {
        if ($late) {
            shop_chat($pdo, (int) $o['buyer_id'], (int) $o['owner_id'], "⚠️ پرداخت آنلاین سفارش #$oid بعد از لغو آن انجام شد (کد پیگیری $ref). لطفاً مبلغ را برگردانید یا هماهنگ کنید.");
            $render(true, 'پرداخت انجام شد ولی سفارش از قبل لغو شده بود؛ با فروشنده هماهنگ کنید. کد پیگیری: ' . $ref);
        } else {
            shop_chat($pdo, (int) $o['buyer_id'], (int) $o['owner_id'], "💳 پرداخت آنلاین سفارش #$oid با موفقیت انجام شد. کد پیگیری: $ref");
            shop_chat($pdo, (int) $o['owner_id'], (int) $o['buyer_id'], "✅ پرداخت سفارش #$oid از «" . $o['shop_name'] . "» تأیید شد. کد پیگیری: $ref");
            $render(true, 'پرداخت موفق بود. کد پیگیری: ' . $ref);
        }
    } else { $render(true, 'پرداخت قبلاً ثبت شده است.'); }
}

if (($_GET['pay'] ?? '') === 'cb') { shop_pay_callback($pdo); exit; }

if (!$me) { header('Location: auth.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$csrf = csrf_token();
$shopAccents = ['gold' => ['#D4A017', '#F2BD3A'], 'sky' => ['#3390ec', '#3e88f7'], 'leaf' => ['#25D366', '#25D366'], 'rose' => ['#e0578a', '#f07eab'],
                'violet' => ['#8b5cf6', '#a684fa'], 'amber' => ['#e8912b', '#f0a83f'], 'slate' => ['#5b7285', '#7c93a5']];
[$accL, $accD] = $shopAccents[(string) ($me['theme_accent'] ?? 'gold')] ?? $shopAccents['gold'];
$themeMode = in_array(($me['theme_mode'] ?? 'auto'), ['light', 'dark', 'auto'], true) ? (string) $me['theme_mode'] : 'auto';
$onColor = function (string $hex): string {
    $c = array_map(fn($x) => hexdec($x) / 255, str_split(ltrim($hex, '#'), 2));
    $l = array_map(fn($v) => $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4), $c);
    $lum = 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
    return (1.05 / ($lum + 0.05)) >= 3.0 ? '#ffffff' : '#10202e';
};
$onL = $onColor($accL); $onD = $onColor($accD);
$statusJson = json_encode(SHOP_STATUS_FA, JSON_UNESCAPED_UNICODE);
?><!DOCTYPE html>
<html lang="fa" dir="rtl" data-mode="<?= $themeMode ?>" style="--acc-l:<?= $accL ?>;--acc-d:<?= $accD ?>;--on-l:<?= $onL ?>;--on-d:<?= $onD ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="<?= $accL ?>">
<meta name="csrf" content="<?= htmlspecialchars($csrf, ENT_QUOTES) ?>">
<title>فروشگاه</title>
<style>
@font-face{font-family:"VazirLocal";src:url("assets/Vazirmatn-Variable.woff2") format("woff2");font-weight:100 900;font-display:swap}
:root{--bg:#f2f2f7;--card:#fff;--ink:#000;--mut:#8a8a8e;--line:rgba(60,60,67,.14);--sky:var(--acc-l);--on:var(--on-l);--red:#e53e3e;--grn:#2fa36b;--amb:#f0a13f;color-scheme:light}
:root[data-mode=dark]{--bg:#000;--card:#1c1c1e;--ink:#fff;--mut:#8e8e93;--line:rgba(255,255,255,.12);--sky:var(--acc-d);--on:var(--on-d);--red:#f26161;color-scheme:dark}
@media (prefers-color-scheme:dark){:root[data-mode=auto]{--bg:#000;--card:#1c1c1e;--ink:#fff;--mut:#8e8e93;--line:rgba(255,255,255,.12);--sky:var(--acc-d);--on:var(--on-d);--red:#f26161;color-scheme:dark}}
*{box-sizing:border-box;margin:0}
body{font-family:"VazirLocal",Vazirmatn,Tahoma,sans-serif;background:var(--bg);color:var(--ink);line-height:1.8;font-size:16px;padding:env(safe-area-inset-top) 0 calc(env(safe-area-inset-bottom) + 90px)}
.wrap{max-width:720px;margin:0 auto;padding:14px}
h1{font-size:22px;font-weight:900;line-height:1.5}h2{font-size:18px;margin:18px 0 8px}
.mut{color:var(--mut);font-size:14px}
.card{background:var(--card);border:1px solid var(--line);border-radius:18px;padding:14px;margin-bottom:12px}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:12px}
.prod{padding:0;overflow:hidden;display:flex;flex-direction:column}
.prod .img{aspect-ratio:1;background:linear-gradient(135deg,#ffb547,#ff8a5b);display:grid;place-items:center;font-size:34px}
.prod .img img{width:100%;height:100%;object-fit:cover;display:block}
.prod .b{padding:10px 12px;display:flex;flex-direction:column;gap:4px;flex:1}
.price{font-weight:800}.low{color:var(--amb);font-size:13px}
.btn{text-decoration:none;display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:0 18px;border-radius:12px;border:0;background:var(--sky);color:var(--on);font:inherit;font-weight:800;cursor:pointer}
.btn.ghost{background:transparent;border:1.5px solid var(--line);color:var(--ink)}.btn.red{background:var(--red);color:#fff}.btn.sm{min-height:36px;padding:0 12px;font-size:14px}
.btn:disabled{opacity:.5}
:root[data-mode=light]{--mut:#6a6a6f}
:root[data-mode=light] .btn:not(.ghost):not(.red){background:color-mix(in srgb,var(--sky) 82%,#000)}
:root[data-mode=dark] .btn:not(.ghost):not(.red){background:color-mix(in srgb,var(--sky) 78%,#000)}
:root[data-mode=light] .tabs button.on{background:color-mix(in srgb,var(--sky) 82%,#000)}
:root[data-mode=dark] .tabs button.on{background:color-mix(in srgb,var(--sky) 78%,#000)}
@media (prefers-color-scheme:light){:root[data-mode=auto] .tabs button.on{background:color-mix(in srgb,var(--sky) 82%,#000)}}
@media (prefers-color-scheme:dark){:root[data-mode=auto] .tabs button.on{background:color-mix(in srgb,var(--sky) 78%,#000)}}
@media (prefers-color-scheme:dark){:root[data-mode=auto] .btn:not(.ghost):not(.red){background:color-mix(in srgb,var(--sky) 78%,#000)}}
@media (prefers-color-scheme:light){:root[data-mode=auto]{--mut:#6a6a6f}:root[data-mode=auto] .btn:not(.ghost):not(.red){background:color-mix(in srgb,var(--sky) 82%,#000)}}
.qty{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:auto}
.qty button{width:40px;height:40px;border-radius:12px;border:1.5px solid var(--line);background:var(--card);color:var(--ink);font-size:20px;cursor:pointer}
input,textarea,select{width:100%;font:inherit;font-size:16px;color:var(--ink);background:var(--bg);border:1.5px solid var(--line);border-radius:12px;padding:10px 12px;margin-top:4px}
label{display:block;margin-top:10px;font-size:14px;color:var(--mut)}
.bar{position:fixed;inset:auto 0 0 0;padding:10px 14px calc(env(safe-area-inset-bottom) + 10px);background:var(--card);border-top:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;gap:10px}
.tabs{display:flex;gap:6px;margin:10px 0}.tabs button{flex:1;min-height:40px;border-radius:10px;border:1.5px solid var(--line);background:var(--card);color:var(--ink);font:inherit;cursor:pointer}.tabs .on{background:var(--sky);color:var(--on);border-color:var(--sky);font-weight:800}
.chip{display:inline-block;padding:1px 10px;border-radius:99px;font-size:13px;background:var(--bg);border:1px solid var(--line)}
.chip.new,.chip.paid_claimed{border-color:var(--amb)}.chip.confirmed,.chip.shipped,.chip.done{border-color:var(--grn)}.chip.cancelled{border-color:var(--red)}
.pan{direction:ltr;text-align:center;font-size:22px;font-weight:800;letter-spacing:2px;padding:10px 0}
.row{display:flex;gap:8px;flex-wrap:wrap;margin-top:8px}
.toast{position:fixed;inset:auto 14px 90px;background:#111;color:#fff;border-radius:12px;padding:10px 14px;text-align:center;z-index:9}
.sheet{position:fixed;inset:0;background:rgba(0,0,0,.5);display:flex;align-items:flex-end;z-index:5}.sheet>div{background:var(--card);width:100%;max-width:720px;margin:0 auto;border-radius:22px 22px 0 0;padding:16px;max-height:90vh;overflow:auto}
a{color:var(--sky)}
</style>
</head>
<body>
<main class="wrap" id="app"><p class="mut">در حال بارگذاری…</p></main>
<script>
(function(){
'use strict';
const CSRF = document.querySelector('meta[name="csrf"]').content;
const STATUS = <?= $statusJson ?>;
const Q = new URLSearchParams(location.search);
const app = document.getElementById('app');
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const fa = n => Number(n).toLocaleString('fa-IR');
const pan = p => String(p).replace(/(\d{4})(?=\d)/g, '$1 ');
function toast(t){ const d = document.createElement('div'); d.className = 'toast'; d.textContent = t; document.body.appendChild(d); setTimeout(()=>d.remove(), 2600); }
async function api(name, data, query){
  const url = 'shop.php?api=' + name + (query ? '&' + query : '');
  const opt = {credentials:'same-origin'};
  if(data){ const fd = data instanceof FormData ? data : new FormData(); if(!(data instanceof FormData)) for(const k in data) fd.append(k, data[k]); fd.append('csrf', CSRF); opt.method = 'POST'; opt.body = fd; }
  let j; try{ j = await (await fetch(url, opt)).json(); }catch(_){ j = {ok:false, message:'اتصال برقرار نشد.'}; }
  return j;
}
function copy(t){ try{ navigator.clipboard.writeText(t); toast('کپی شد'); }catch(_){ toast(t); } }
const g = id => document.getElementById(id);
const cart = {};
const sum = ps => ps.reduce((a,p)=>a + (cart[p.id]||0) * p.price, 0);
const cnt = () => Object.values(cart).reduce((a,b)=>a+b, 0);

async function viewShop(slug){
  const j = await api('catalog', null, 's=' + encodeURIComponent(slug));
  if(!j.ok){ app.innerHTML = '<div class="card"><h1>فروشگاه پیدا نشد</h1><p class="mut">آدرس را بررسی کنید.</p></div>'; return; }
  const ps = j.products;
  const draw = ()=>{
    app.innerHTML = '<h1>' + esc(j.shop.name) + '</h1><p class="mut">' + esc(j.shop.about) + '</p>'
      + (j.is_owner ? '<div class="row"><a class="btn sm" href="shop.php?manage=1">مدیریت فروشگاه</a></div>' : '<div class="row"><a class="btn ghost sm" href="shop.php?orders=1">سفارش‌های من</a></div>')
      + (!j.shop.is_open ? '<div class="card" style="margin-top:12px">این فروشگاه فعلاً سفارش نمی‌گیرد.</div>' : '')
      + '<div class="grid" style="margin-top:14px">' + (ps.length ? ps.map(p => {
        const q = cart[p.id] || 0, out = p.stock !== null && p.stock <= 0;
        return '<div class="card prod"><div class="img">' + (p.image ? '<img src="' + esc(p.image) + '" alt="" loading="lazy">' : '🛍️') + '</div><div class="b"><b>' + esc(p.title) + '</b>'
          + (p.description ? '<span class="mut">' + esc(p.description) + '</span>' : '')
          + '<span class="price">' + fa(p.price) + ' تومان</span>'
          + (p.stock !== null && p.stock > 0 && p.stock <= 3 ? '<span class="low">فقط ' + fa(p.stock) + ' عدد مانده</span>' : '')
          + (out ? '<span class="low">ناموجود</span>' : (j.is_owner || !j.shop.is_open ? '' : '<div class="qty"><button data-d="1" data-id="' + p.id + '" aria-label="افزودن">+</button><b>' + fa(q) + '</b><button data-d="-1" data-id="' + p.id + '" aria-label="کم کردن">−</button></div>'))
          + '</div></div>'; }).join('') : '<p class="mut">هنوز محصولی اضافه نشده است.</p>') + '</div>'
      + (cnt() ? '<div class="bar"><div><b>' + fa(cnt()) + ' کالا</b><div class="mut">' + fa(sum(ps)) + ' تومان</div></div><button class="btn" id="go">ثبت سفارش</button></div>' : '');
    app.querySelectorAll('.qty button').forEach(b => b.onclick = ()=>{
      const p = ps.find(x => x.id == b.dataset.id), n = (cart[p.id]||0) + Number(b.dataset.d);
      const max = p.stock === null ? 99 : Math.min(99, p.stock);
      if(n < 0 || n > max){ if(n > max) toast('موجودی بیشتر از این نیست'); return; }
      if(n === 0) delete cart[p.id]; else cart[p.id] = n; draw(); });
    const go = document.getElementById('go'); if(go) go.onclick = checkout;
  };
  const checkout = ()=>{
    const s = document.createElement('div'); s.className = 'sheet';
    s.innerHTML = '<div><h2 style="margin-top:0">تکمیل سفارش</h2><div class="mut">جمع: ' + fa(sum(ps)) + ' تومان</div>'
      + '<label>آدرس یا توضیح تحویل<textarea id="ad" rows="3" maxlength="300"></textarea></label><label>توضیح برای فروشنده (اختیاری)<input id="nt" maxlength="300"></label>'
      + '<div class="row"><button class="btn" id="ok" style="flex:1">ثبت سفارش</button><button class="btn ghost" id="no">انصراف</button></div></div>';
    document.body.appendChild(s);
    s.querySelector('#no').onclick = ()=>s.remove();
    s.querySelector('#ok').onclick = async (e)=>{
      e.target.disabled = true;
      const r = await api('order', {s: slug, items: JSON.stringify(Object.keys(cart).map(id => ({id: Number(id), qty: cart[id]}))), address: s.querySelector('#ad').value, note: s.querySelector('#nt').value});
      if(!r.ok){ toast(r.message || 'ثبت نشد'); e.target.disabled = false; return; }
      s.remove(); for(const k in cart) delete cart[k]; viewOrder(r.order, j.shop.name);
    };
  };
  draw();
}

function orderHtml(o, shopName){
  return '<div class="card"><div class="row" style="justify-content:space-between;margin:0"><b>سفارش ' + fa(o.id) + (shopName ? ' — ' + esc(shopName) : '') + '</b><span class="chip ' + o.status + '">' + esc(STATUS[o.status]) + '</span></div>'
    + o.items.map(l => '<div class="mut">' + esc(l.title) + ' × ' + fa(l.qty) + ' = ' + fa(l.price * l.qty) + ' تومان</div>').join('')
    + '<div class="price" style="margin-top:6px">جمع: ' + fa(o.total) + ' تومان</div>' + (o.pay_ref ? '<div class="mut" style="color:var(--grn)">پرداخت آنلاین موفق · کد پیگیری ' + esc(o.pay_ref) + '</div>' : '') + '</div>';
}
function viewOrder(o, shopName){
  let card = '';
  if(o.status === 'new'){
    const online = o.online ? '<div class="card"><b>پرداخت آنلاین</b><p class="mut">با کارت‌های عضو شتاب از درگاه امن زرین‌پال.</p><button class="btn" id="po" style="width:100%">پرداخت آنلاین ' + fa(o.total) + ' تومان</button></div>' : '';
    card = online + (o.card ? '<div class="card"><b>پرداخت کارت‌به‌کارت</b><div class="pan" id="pn">' + esc(pan(o.card.pan)) + '</div><div style="text-align:center">' + esc(o.card.holder) + (o.card.bank ? ' · ' + esc(o.card.bank) : '') + '</div>'
      + '<div class="row"><button class="btn" id="cp" style="flex:1">کپی شمارهٔ کارت</button><button class="btn ghost" id="pd" style="flex:1">پرداخت کردم</button></div></div>'
      : (o.online ? '' : '<div class="card">فروشنده هنوز روش پرداختی تعیین نکرده؛ در چت با او هماهنگ کنید.</div>'));
  }
  app.innerHTML = '<h1>سفارش ثبت شد</h1><p class="mut">خلاصهٔ سفارش برای فروشنده در چت هم فرستاده شد.</p>' + orderHtml(o, shopName) + card + '<div class="row"><a class="btn ghost" href="shop.php?orders=1">سفارش‌های من</a></div>';
  const po = document.getElementById('po'); if(po) po.onclick = async ()=>{ po.disabled = true; const r = await api('pay_online', {order_id: o.id}); if(r.ok) location.href = r.url; else { toast(r.message || 'انجام نشد'); po.disabled = false; } };
  const cp = document.getElementById('cp'); if(cp) cp.onclick = ()=>copy(o.card.pan);
  const pd = document.getElementById('pd'); if(pd) pd.onclick = async ()=>{ pd.disabled = true; const r = await api('pay_claim', {order_id: o.id}); if(r.ok){ toast('پرداخت اعلام شد'); viewOrders(); } else { toast(r.message || 'انجام نشد'); pd.disabled = false; } };
}

async function viewOrders(){
  const j = await api('my_orders');
  app.innerHTML = '<h1>سفارش‌های من</h1>' + (j.ok && j.orders.length ? j.orders.map(o => '<div data-id="' + o.id + '">' + orderHtml(o, o.shop_name) + (o.status === 'new' ? '<div class="row" style="margin:-4px 0 12px"><button class="btn sm" data-pay="' + o.id + '">پرداخت</button></div>' : '') + '</div>').join('') : '<p class="mut">هنوز سفارشی ندارید.</p>');
  if(j.ok) app.querySelectorAll('[data-pay]').forEach(b => b.onclick = ()=> viewOrder(j.orders.find(o => o.id == b.dataset.pay), j.orders.find(o => o.id == b.dataset.pay).shop_name));
}

async function viewManage(tab){
  const j = await api('mine');
  if(!j.ok){ app.innerHTML = '<div class="card">خطا در بارگذاری</div>'; return; }
  if(!j.shop){
    app.innerHTML = '<h1>ساخت فروشگاه</h1><div class="card"><label>نام فروشگاه<input id="n" maxlength="80"></label><label>آدرس فروشگاه (انگلیسی، مثلاً nili_shop)<input id="s" dir="ltr" maxlength="30"></label><label>دربارهٔ فروشگاه<textarea id="a" rows="2" maxlength="300"></textarea></label>'
      + '<label>کارت دریافت پول<select id="c"><option value="">— بعداً —</option>' + j.cards.map(c => '<option value="' + c.id + '">' + esc(pan(c.pan)) + ' · ' + esc(c.holder) + '</option>').join('') + '</select></label>'
      + (j.cards.length ? '' : '<p class="mut">کارت در «کارت‌های من» (داخل یونیک چت، منوی پیوست) ذخیره کنید و بعد اینجا انتخاب کنید.</p>')
      + '<div class="row"><button class="btn" id="mk" style="flex:1">ساخت فروشگاه</button></div></div>';
    document.getElementById('mk').onclick = async ()=>{ const r = await api('create_shop', {name: g('n').value, slug: g('s').value, about: g('a').value, card_id: g('c').value}); if(r.ok) viewManage('products'); else toast(r.message || 'ساخته نشد'); };
    return;
  }
  tab = tab || 'products';
  const link = location.origin + location.pathname.replace(/[^\/]*$/, '') + 'shop.php?s=' + j.shop.slug;
  const pend = j.orders.filter(o => o.status === 'new' || o.status === 'paid_claimed').length;
  let h = '<h1>' + esc(j.shop.name) + '</h1><div class="row"><button class="btn ghost sm" id="lk">کپی لینک فروشگاه</button><a class="btn ghost sm" href="shop.php?s=' + esc(j.shop.slug) + '">دیدن به‌عنوان مشتری</a></div>'
    + '<div class="tabs"><button data-t="products" class="' + (tab==='products'?'on':'') + '">محصولات</button><button data-t="orders" class="' + (tab==='orders'?'on':'') + '">سفارش‌ها' + (pend ? ' (' + fa(pend) + ')' : '') + '</button><button data-t="settings" class="' + (tab==='settings'?'on':'') + '">تنظیمات</button></div>';
  if(tab === 'products'){
    h += '<button class="btn" id="add" style="width:100%;margin-bottom:12px">افزودن محصول</button>' + (j.products.length ? j.products.map(p => '<div class="card" data-p="' + p.id + '"><div class="row" style="justify-content:space-between;margin:0"><b>' + esc(p.title) + '</b><span class="price">' + fa(p.price) + ' تومان</span></div><div class="mut">موجودی: ' + (p.stock === null ? 'نامحدود' : fa(p.stock)) + (p.is_active ? '' : ' · غیرفعال') + '</div><div class="row"><button class="btn ghost sm" data-e="' + p.id + '">ویرایش</button><button class="btn ghost sm" data-x="' + p.id + '">حذف</button></div></div>').join('') : '<p class="mut">هنوز محصولی ندارید.</p>');
  } else if(tab === 'orders'){
    const btn = (o, s, t, cls) => '<button class="btn sm ' + (cls||'') + '" data-o="' + o.id + '" data-s="' + s + '">' + t + '</button>';
    h += j.orders.length ? j.orders.map(o => orderHtml(o) + '<div class="mut" style="margin:-6px 4px 6px">خریدار: ' + esc(o.buyer_name) + (o.buyer_username ? ' (@' + esc(o.buyer_username) + ')' : '') + '<br>آدرس: ' + esc(o.address) + (o.note ? '<br>توضیح: ' + esc(o.note) : '') + '</div>'
      + (['done','cancelled'].includes(o.status) ? '' : '<div class="row" style="margin:0 0 14px">' + (o.status !== 'confirmed' && o.status !== 'shipped' ? btn(o, 'confirmed', 'تأیید پرداخت') : '') + btn(o, 'shipped', 'ارسال شد') + btn(o, 'done', 'تحویل شد') + btn(o, 'cancelled', 'لغو', 'red') + '</div>')).join('') : '<p class="mut">هنوز سفارشی نرسیده است.</p>';
  } else {
    h += '<div class="card"><label>نام فروشگاه<input id="n" value="' + esc(j.shop.name) + '" maxlength="80"></label><label>دربارهٔ فروشگاه<textarea id="a" rows="2" maxlength="300">' + esc(j.shop.about) + '</textarea></label>'
      + '<label>کارت دریافت پول<select id="c"><option value="">— انتخاب نشده —</option>' + j.cards.map(c => '<option value="' + c.id + '"' + (c.id === j.shop.card_id ? ' selected' : '') + '>' + esc(pan(c.pan)) + ' · ' + esc(c.holder) + '</option>').join('') + '</select></label>'
      + '<label>شناسهٔ درگاه زرین‌پال (اختیاری؛ ۳۶ کاراکتر)<input id="zp" dir="ltr" placeholder="' + (j.shop.zp_set ? 'ثبت شده؛ برای تغییر مقدار جدید را بنویس' : 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx') + '"></label><p class="mut">پول مستقیم به حساب زرین‌پال خودت می‌رود و یونیک چت به آن دسترسی ندارد.</p>' + (j.shop.zp_set ? '<label><input type="checkbox" id="zc" style="width:auto"> حذف درگاه آنلاین</label>' : '')
      + '<label><input type="checkbox" id="o" style="width:auto"' + (j.shop.is_open ? ' checked' : '') + '> فروشگاه سفارش می‌گیرد</label><div class="row"><button class="btn" id="sv">ذخیره</button></div></div>';
  }
  app.innerHTML = h;
  document.getElementById('lk').onclick = ()=>copy(link);
  app.querySelectorAll('.tabs button').forEach(b => b.onclick = ()=>viewManage(b.dataset.t));
  const form = (p)=>{
    p = p || {};
    const s = document.createElement('div'); s.className = 'sheet';
    s.innerHTML = '<div><h2 style="margin-top:0">' + (p.id ? 'ویرایش محصول' : 'محصول جدید') + '</h2><label>نام<input id="t" maxlength="100" value="' + esc(p.title) + '"></label><label>توضیح کوتاه<textarea id="d" rows="2" maxlength="500">' + esc(p.description) + '</textarea></label>'
      + '<label>قیمت (تومان)<input id="pr" inputmode="numeric" value="' + esc(p.price) + '"></label><label>موجودی (خالی = نامحدود)<input id="st" inputmode="numeric" value="' + (p.stock == null ? '' : esc(p.stock)) + '"></label>'
      + '<label>عکس<input id="im" type="file" accept="image/*"></label><label><input type="checkbox" id="ac" style="width:auto"' + (p.is_active === false ? '' : ' checked') + '> فعال</label>'
      + '<div class="row"><button class="btn" id="ok" style="flex:1">ذخیره</button><button class="btn ghost" id="no">انصراف</button></div></div>';
    document.body.appendChild(s);
    s.querySelector('#no').onclick = ()=>s.remove();
    s.querySelector('#ok').onclick = async (e)=>{
      const fd = new FormData(); fd.append('id', p.id || 0); fd.append('title', s.querySelector('#t').value); fd.append('description', s.querySelector('#d').value);
      fd.append('price', s.querySelector('#pr').value.replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d))); fd.append('stock', s.querySelector('#st').value.replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)));
      fd.append('is_active', s.querySelector('#ac').checked ? '1' : '0');
      const f = s.querySelector('#im').files[0]; if(f) fd.append('image', f);
      e.target.disabled = true; const r = await api('save_product', fd);
      if(r.ok){ s.remove(); viewManage('products'); } else { toast(r.message || 'ذخیره نشد'); e.target.disabled = false; }
    };
  };
  const add = document.getElementById('add'); if(add) add.onclick = ()=>form();
  app.querySelectorAll('[data-e]').forEach(b => b.onclick = ()=>form(j.products.find(p => p.id == b.dataset.e)));
  app.querySelectorAll('[data-x]').forEach(b => b.onclick = async ()=>{ if(!confirm('این محصول حذف شود؟')) return; const r = await api('delete_product', {id: b.dataset.x}); if(r.ok) viewManage('products'); });
  app.querySelectorAll('[data-o]').forEach(b => b.onclick = async ()=>{ if(b.dataset.s === 'cancelled' && !confirm('سفارش لغو شود؟ موجودی برمی‌گردد.')) return; b.disabled = true; const r = await api('set_status', {order_id: b.dataset.o, status: b.dataset.s}); if(r.ok) viewManage('orders'); else { toast(r.message || 'انجام نشد'); b.disabled = false; } });
  const sv = document.getElementById('sv'); if(sv) sv.onclick = async ()=>{ const r = await api('update_shop', {name: g('n').value, about: g('a').value, card_id: g('c').value, is_open: g('o').checked ? '1' : '', zp_merchant: g('zp').value, zp_clear: g('zc') && g('zc').checked ? '1' : ''}); toast(r.ok ? 'ذخیره شد' : (r.message || 'ذخیره نشد')); };
}

const slug = Q.get('s');
if(Q.get('manage')) viewManage(); else if(Q.get('orders')) viewOrders(); else if(slug) viewShop(slug);
else app.innerHTML = '<div class="card"><h1>فروشگاه</h1><p class="mut">برای ساخت فروشگاه خودت وارد بخش مدیریت شو.</p><div class="row"><a class="btn" href="shop.php?manage=1">فروشگاه من</a><a class="btn ghost" href="shop.php?orders=1">سفارش‌های من</a></div></div>';
})();
</script>
</body>
</html>
