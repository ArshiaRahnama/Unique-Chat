<?php
define('IS_ADMIN_PANEL', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/oauth_lib.php';

$action = $_GET['action'] ?? $_POST['action'] ?? null;

if ($action && $action !== 'login') {
    require_admin();
}

if ($action) {
    $pdo = db();

    // رمز پیش‌فرض (admin123) نباید اجازهٔ کار با پنل بدهد: تا عوض نشود، همهٔ عملیات جز ورود/خروج/تغییر رمز بسته است
    if (!empty($_SESSION['admin_id']) && !in_array($action, ['login', 'logout', 'change_password'], true)) {
        if (!isset($_SESSION['admin_must_change'])) {
            $hq = $pdo->prepare("SELECT password_hash FROM admins WHERE id = ?");
            $hq->execute([$_SESSION['admin_id']]);
            $hh = $hq->fetchColumn();
            $_SESSION['admin_must_change'] = $hh && password_verify('admin123', (string) $hh);
        }
        if ($_SESSION['admin_must_change']) {
            json_response(['ok' => false, 'error' => 'must_change_password', 'message' => 'برای امنیت، ابتدا رمز پیش‌فرض ادمین را تغییر دهید'], 403);
        }
    }

    switch ($action) {

        case 'login': {
            check_csrf();
            $username = trim($_POST['username'] ?? '');
            $password = (string) ($_POST['password'] ?? '');
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
            $limitKey = 'admin:' . $username;
            // فیکس امنیتی: مثل ورود کاربران عادی، پنل ادمین هم قبلاً هیچ سقفی روی تلاش‌های اشتباه نداشت
            $limitMsg = check_login_rate_limit($limitKey, $ip);
            if ($limitMsg !== null) json_response(['ok' => false, 'message' => $limitMsg]);

            $stmt = $pdo->prepare("SELECT * FROM admins WHERE username = ? LIMIT 1");
            $stmt->execute([$username]);
            $admin = $stmt->fetch();
            $apwOk = password_verify($password, $admin ? $admin['password_hash'] : '$2y$10$1BLHT.PkayCem6CpJm8PGOC8w6fFiBs6jTJo.0D/MkEZkjgYIGNT6');
            if (!$admin || !$apwOk) {
                record_failed_login($limitKey, $ip);
                json_response(['ok' => false, 'message' => 'نام کاربری یا رمز عبور اشتباه است']);
            }
            clear_login_attempts($limitKey);
            session_regenerate_id(true);
            $_SESSION['admin_id'] = $admin['id'];
            $_SESSION['admin_must_change'] = password_verify('admin123', $admin['password_hash']);
            json_response(['ok' => true, 'must_change_password' => (bool) $_SESSION['admin_must_change']]);
        }

        case 'logout': {
            check_csrf();
            unset($_SESSION['admin_id'], $_SESSION['admin_must_change']);
            json_response(['ok' => true]);
        }

        case 'stats': {
            $totalUsers = (int) $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
            $bannedUsers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE is_banned = 1")->fetchColumn();
            $totalMessages = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE is_deleted = 0")->fetchColumn();
            $totalConversations = (int) $pdo->query("SELECT COUNT(*) FROM conversations WHERE is_saved = 0")->fetchColumn();
            $todayUsers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE DATE(created_at) = CURDATE()")->fetchColumn();
            $onlineNow = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE last_seen > (NOW() - INTERVAL 45 SECOND)")->fetchColumn();
            $totalCalls = (int) $pdo->query("SELECT COUNT(*) FROM calls WHERE status = 'ended'")->fetchColumn();
            // هشدارهای امنیتی که ادمین باید ببیند
            $warnings = [];
            $adm = require_admin();
            if (password_verify('admin123', $adm['password_hash'])) {
                $warnings[] = ['key' => 'default_admin_password', 'text' => 'رمز عبور ادمین هنوز همان رمز پیش‌فرض (admin123) است! هر کسی می‌تواند وارد پنل شود. همین الان از تب «رمز عبور» آن را عوض کنید.'];
            }
            if (!otp_is_enabled()) {
                $warnings[] = ['key' => 'otp_test_mode', 'text' => 'پیامک (sms.ir) فعال نیست: ثبت‌نام بدون تایید شماره موبایل انجام می‌شود (هر کس می‌تواند با شماره دیگران ثبت‌نام کند و شماره را اشغال کند)، بازیابی رمز عبور و ورود دومرحله‌ای غیرفعال است و کاربرانی که رمزشان را فراموش کنند حسابشان را از دست می‌دهند. قبل از عرضه عمومی sms.ir را فعال کنید.'];
            }
            $toBytes = function (string $v): int {
                $v = trim($v); $n = (int) $v; $u = strtolower(substr($v, -1));
                return $u === 'g' ? $n * 1073741824 : ($u === 'm' ? $n * 1048576 : ($u === 'k' ? $n * 1024 : $n));
            };
            $cronLast = (int) setting('cron_last_run', '0');
            if (time() - $cronLast > 600) {
                $warnings[] = ['key' => 'cron', 'text' => 'کرون‌جاب اجرا نمی‌شود' . ($cronLast ? ' (آخرین اجرا: ' . (int) ((time() - $cronLast) / 60) . ' دقیقه پیش)' : ' (تا به حال اجرا نشده)') . '. در cPanel → Cron Jobs یک کرون هر یک دقیقه برای فایل cron.php بسازید تا پیام‌های زمان‌بندی‌شده و پاکسازی‌ها دقیق انجام شوند.'];
            }
            $maxUp = min($toBytes((string) ini_get('upload_max_filesize')), $toBytes((string) ini_get('post_max_size')));
            if ($maxUp > 0 && $maxUp < 60 * 1048576) {
                $warnings[] = ['key' => 'upload_limit', 'text' => 'سقف آپلود هاست ' . (int) ($maxUp / 1048576) . ' مگابایت است (upload_max_filesize و post_max_size)؛ ارسال فایل‌های بزرگ‌تر از آن شکست می‌خورد. در cPanel → MultiPHP INI Editor آن را افزایش دهید.'];
            }
            $missing = [];
            foreach (['curl' => 'پیش‌نمایش لینک و پیامک', 'mbstring' => 'متن فارسی', 'fileinfo' => 'بررسی امنیت فایل‌های آپلودی', 'gd' => 'پردازش تصویر'] as $ext => $why) {
                if (!extension_loaded($ext)) $missing[] = $ext . ' (' . $why . ')';
            }
            if ($missing) $warnings[] = ['key' => 'php_ext', 'text' => 'افزونه‌های PHP زیر روی هاست فعال نیستند: ' . implode('، ', $missing) . ' — از cPanel → Select PHP Version فعالشان کنید.'];
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
            if (!$isHttps) $warnings[] = ['key' => 'https', 'text' => 'سایت با HTTPS باز نشده است. تماس صوتی/تصویری، میکروفون، موقعیت مکانی و اعلان‌ها بدون HTTPS کار نمی‌کنند.'];
            $upDir = __DIR__ . '/uploads';
            if (is_dir($upDir) && !is_writable($upDir)) $warnings[] = ['key' => 'uploads', 'text' => 'پوشه uploads قابل نوشتن نیست؛ آپلود فایل کار نمی‌کند (دسترسی پوشه را 755 کنید).'];
            json_response(['ok' => true, 'warnings' => $warnings, 'stats' => [
                'total_users' => $totalUsers,
                'banned_users' => $bannedUsers,
                'total_messages' => $totalMessages,
                'total_conversations' => $totalConversations,
                'today_users' => $todayUsers,
                'online_now' => $onlineNow,
                'total_calls' => $totalCalls,
                'sms_method' => setting('sms_method', 'test'),
            ]]);
        }

        case 'list_users': {
            $q = trim($_GET['q'] ?? '');
            if ($q !== '') {
                $like = '%' . like_escape($q) . '%';
                $stmt = $pdo->prepare("SELECT id, phone, username, full_name, bio, is_banned, is_verified, created_at, last_seen FROM users WHERE full_name LIKE ? ESCAPE '\\\\' OR phone LIKE ? ESCAPE '\\\\' OR username LIKE ? ESCAPE '\\\\' ORDER BY id DESC LIMIT 200");
                $stmt->execute([$like, $like, $like]);
            } else {
                $stmt = $pdo->query("SELECT id, phone, username, full_name, bio, is_banned, is_verified, created_at, last_seen FROM users ORDER BY id DESC LIMIT 200");
            }
            $rows = $stmt->fetchAll();
            $users = array_map(function ($u) use ($pdo) {
                return [
                    'id' => (int) $u['id'],
                    'phone' => is_real_phone((string) $u['phone']) ? $u['phone'] : '',
                    'via' => implode(',', array_column(oauth_user_identities($pdo, (int) $u['id']), 'provider')),
                    'username' => $u['username'] ? ('@' . $u['username']) : '—',
                    'full_name' => $u['full_name'],
                    'bio' => $u['bio'],
                    'is_banned' => (bool) $u['is_banned'],
                    'is_verified' => (bool) $u['is_verified'],
                    'created_at' => $u['created_at'],
                    'online' => is_online($u['last_seen']),
                    'last_seen_text' => $u['last_seen'] ? time_ago_fa($u['last_seen']) : 'هرگز',
                ];
            }, $rows);
            json_response(['ok' => true, 'users' => $users]);
        }

        case 'toggle_ban': {
            check_csrf();
            $userId = (int) ($_POST['user_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT is_banned FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$userId]);
            $row = $stmt->fetch();
            if (!$row) json_response(['ok' => false, 'error' => 'not_found'], 404);
            $pdo->prepare("UPDATE users SET is_banned = ? WHERE id = ?")->execute([$row['is_banned'] ? 0 : 1, $userId]);
            json_response(['ok' => true, 'is_banned' => !$row['is_banned']]);
        }

        case 'toggle_verified': {
            check_csrf();
            $userId = (int) ($_POST['user_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT is_verified FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$userId]);
            $row = $stmt->fetch();
            if (!$row) json_response(['ok' => false, 'error' => 'not_found'], 404);
            $pdo->prepare("UPDATE users SET is_verified = ? WHERE id = ?")->execute([$row['is_verified'] ? 0 : 1, $userId]);
            json_response(['ok' => true, 'is_verified' => !$row['is_verified']]);
        }

        case 'oauth_info': {
            $o = ['base' => oauth_base_url()];
            foreach (OAUTH_PROVIDERS as $p) $o[$p] = ['redirect_uri' => oauth_redirect_uri($p), 'enabled' => oauth_provider_enabled($p), 'from_file' => defined('OAUTH_' . strtoupper($p) . '_CLIENT_ID') && constant('OAUTH_' . strtoupper($p) . '_CLIENT_ID') !== ''];
            json_response(['ok' => true, 'oauth' => $o]);
        }

        case 'get_settings': {
            $group = $_GET['group'] ?? 'general';
            $defaults = default_settings();
            $out = [];
            foreach ($defaults as $key => $row) {
                if ($row[1] !== $group) continue;
                $out[$key] = setting($key, $row[0]);
                if (str_ends_with($key, '_client_secret') && $out[$key] !== '') $out[$key] = '********';
            }
            json_response(['ok' => true, 'settings' => $out]);
        }

        case 'save_settings': {
            check_csrf();
            $group = $_POST['group'] ?? 'general';
            $defaults = default_settings();
            $saved = [];
            foreach ($defaults as $key => $row) {
                if ($row[1] !== $group) continue;
                if (array_key_exists($key, $_POST)) {
                    $val = (string) $_POST[$key];
                    if (str_ends_with($key, '_client_secret') && $val === '********') continue;
                    if ($key !== 'sms_bulk_text' && $key !== 'sms_api_key') {
                        $val = mb_substr(trim($val), 0, 2000);
                    }
                    set_setting($key, $val, $group);
                    $saved[$key] = $val;
                }
            }
            json_response(['ok' => true, 'saved' => $saved]);
        }

        case 'rt_test': {
            check_csrf();
            $url = rtrim(setting('rt_internal_url', ''), '/');
            if ($url === '' || strlen(setting('rt_secret', '')) < 16) json_response(['ok' => false, 'message' => 'ابتدا آدرس‌ها و کلید را ذخیره کنید']);
            $ch = curl_init($url . '/health');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_HTTPHEADER => ['x-rt-secret: ' . setting('rt_secret', '')]]);
            $out = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
            $d = json_decode((string) $out, true);
            if ($code === 200 && !empty($d['ok'])) json_response(['ok' => true, 'message' => 'گیت‌وی فعال است — کاربران آنلاین: ' . (int) $d['users'] . '، اتصال‌ها: ' . (int) $d['connections']]);
            json_response(['ok' => false, 'message' => 'اتصال به گیت‌وی ناموفق بود' . ($code ? " (کد $code — کلید اشتباه است؟)" : ($err ? ': ' . $err : ''))]);
        }

        case 'send_test_sms': {
            check_csrf();
            $phone = normalize_phone($_POST['phone'] ?? '');
            if (!$phone) json_response(['ok' => false, 'message' => 'شماره موبایل معتبر نیست']);
            $result = send_otp_sms($phone, '00000');
            json_response(['ok' => $result['ok'], 'message' => $result['info']]);
        }

        case 'download_backup': {
            $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
            $filename = 'backup_' . date('Y-m-d_H-i-s') . '.sql';

            header('Content-Type: application/sql; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Cache-Control: no-cache, no-store, must-revalidate');

            echo "-- بکاپ دیتابیس " . setting('site_name', 'یونیک چت') . " — " . date('Y-m-d H:i:s') . "\n";
            echo "SET FOREIGN_KEY_CHECKS=0;\nSET NAMES utf8mb4;\n\n";

            foreach ($tables as $table) {
                $createRow = $pdo->query("SHOW CREATE TABLE `$table`")->fetch();
                echo "DROP TABLE IF EXISTS `$table`;\n";
                echo $createRow['Create Table'] . ";\n\n";

                $count = (int) $pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
                if ($count === 0) continue;

                $chunkSize = 500;
                for ($offset = 0; $offset < $count; $offset += $chunkSize) {
                    $rows = $pdo->query("SELECT * FROM `$table` LIMIT $chunkSize OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
                    if (!$rows) break;
                    $cols = array_keys($rows[0]);
                    $colList = '`' . implode('`,`', $cols) . '`';
                    $valueLines = [];
                    foreach ($rows as $row) {
                        $vals = array_map(function ($v) use ($pdo) {
                            return $v === null ? 'NULL' : $pdo->quote((string) $v);
                        }, array_values($row));
                        $valueLines[] = '(' . implode(',', $vals) . ')';
                    }
                    echo "INSERT INTO `$table` ($colList) VALUES\n" . implode(",\n", $valueLines) . ";\n\n";
                }
            }
            echo "SET FOREIGN_KEY_CHECKS=1;\n";
            exit;
        }

        case 'send_test_mailx': {
            check_csrf();
            $email = trim($_POST['email'] ?? '');
            if ($email === '') json_response(['ok' => false, 'message' => 'ایمیل/یوزرنیم Mail X را وارد کنید']);
            $result = send_otp_mailx($email, 'verification');
            json_response(['ok' => $result['ok'], 'message' => $result['info']]);
        }

        case 'otp_logs': {
            $stmt = $pdo->query("SELECT * FROM otp_codes ORDER BY id DESC LIMIT 100");
            $rows = $stmt->fetchAll();
            $logs = array_map(function ($r) {
                return [
                    'phone' => $r['phone'],
                    'code' => ($r['send_status'] === 'test_mode' && strlen((string) $r['code']) <= 10) ? $r['code'] : '•••••',
                    'purpose' => $r['purpose'],
                    'send_status' => $r['send_status'],
                    'send_info' => $r['send_info'],
                    'is_used' => (bool) $r['is_used'],
                    'created_at' => $r['created_at'],
                ];
            }, $rows);
            json_response(['ok' => true, 'logs' => $logs]);
        }

        case 'bot_list': {
            ensure_bot_tables($pdo);
            $rows = $pdo->query("SELECT u.id, u.full_name, u.username, b.is_active, b.created_at FROM bots b JOIN users u ON u.id = b.user_id ORDER BY u.id DESC")->fetchAll();
            foreach ($rows as &$r) { $r['id'] = (int) $r['id']; $r['is_active'] = (int) $r['is_active']; }
            unset($r);
            json_response(['ok' => true, 'bots' => $rows]);
        }

        case 'bot_create': {
            check_csrf();
            ensure_bot_tables($pdo);
            $name = trim((string) ($_POST['name'] ?? ''));
            $username = strtolower(trim((string) ($_POST['username'] ?? '')));
            if ($name === '' || mb_strlen($name) > 100) json_response(['ok' => false, 'message' => 'نام ربات را وارد کنید']);
            if (!preg_match('/^[a-z][a-z0-9_]{2,29}$/', $username)) json_response(['ok' => false, 'message' => 'آیدی فقط حروف انگلیسی کوچک، عدد و _ (۳ تا ۳۰ کاراکتر، شروع با حرف)']);
            $ex = $pdo->prepare("SELECT 1 FROM users WHERE username = ? LIMIT 1");
            $ex->execute([$username]);
            if ($ex->fetch()) json_response(['ok' => false, 'message' => 'این آیدی قبلاً استفاده شده است']);
            $phone = 'bot' . random_int(1000000000, 9999999999);
            $pdo->prepare("INSERT INTO users (phone, username, password_hash, full_name, avatar_color, is_verified, last_seen) VALUES (?, ?, '', ?, '#6c5ce7', 1, NOW())")->execute([$phone, $username, $name]);
            $uid = (int) $pdo->lastInsertId();
            $token = bot_new_token($uid);
            $pdo->prepare("INSERT INTO bots (user_id, token_hash) VALUES (?, ?)")->execute([$uid, hash('sha256', $token)]);
            json_response(['ok' => true, 'id' => $uid, 'token' => $token]);
        }

        case 'bot_regen': {
            check_csrf();
            ensure_bot_tables($pdo);
            $uid = (int) ($_POST['id'] ?? 0);
            $chk = $pdo->prepare("SELECT 1 FROM bots WHERE user_id = ?"); $chk->execute([$uid]);
            if (!$chk->fetch()) json_response(['ok' => false, 'message' => 'ربات پیدا نشد']);
            $token = bot_new_token($uid);
            $pdo->prepare("UPDATE bots SET token_hash = ? WHERE user_id = ?")->execute([hash('sha256', $token), $uid]);
            json_response(['ok' => true, 'token' => $token]);
        }

        case 'bot_toggle': {
            check_csrf();
            ensure_bot_tables($pdo);
            $uid = (int) ($_POST['id'] ?? 0);
            $pdo->prepare("UPDATE bots SET is_active = ? WHERE user_id = ?")->execute([(int) ($_POST['is_active'] ?? 0) ? 1 : 0, $uid]);
            json_response(['ok' => true]);
        }

        case 'bot_delete': {
            check_csrf();
            ensure_bot_tables($pdo);
            $uid = (int) ($_POST['id'] ?? 0);
            $chk = $pdo->prepare("SELECT 1 FROM bots WHERE user_id = ?"); $chk->execute([$uid]);
            if (!$chk->fetch()) json_response(['ok' => false, 'message' => 'ربات پیدا نشد']);
            $pdo->prepare("DELETE FROM bots WHERE user_id = ?")->execute([$uid]);
            $pdo->prepare("UPDATE users SET is_banned = 1 WHERE id = ?")->execute([$uid]);
            json_response(['ok' => true]);
        }

        case 'sticker_list': {
            ensure_sticker_tables($pdo);
            $packs = $pdo->query("SELECT id, title, position, is_active FROM sticker_packs ORDER BY position, id")->fetchAll();
            $st = $pdo->query("SELECT id, pack_id, file_path, emoji FROM stickers ORDER BY position, id")->fetchAll();
            $by = [];
            foreach ($st as $r) { $by[(int) $r['pack_id']][] = ['id' => (int) $r['id'], 'path' => $r['file_path'], 'emoji' => $r['emoji']]; }
            foreach ($packs as &$p) { $p['id'] = (int) $p['id']; $p['is_active'] = (int) $p['is_active']; $p['stickers'] = $by[$p['id']] ?? []; }
            unset($p);
            json_response(['ok' => true, 'packs' => $packs]);
        }

        case 'sticker_pack_save': {
            check_csrf();
            ensure_sticker_tables($pdo);
            $id = (int) ($_POST['id'] ?? 0);
            $title = trim((string) ($_POST['title'] ?? ''));
            if ($title === '' || mb_strlen($title) > 80) json_response(['ok' => false, 'message' => 'نام بسته را وارد کنید (حداکثر ۸۰ کاراکتر)']);
            if ($id > 0) {
                $active = isset($_POST['is_active']) ? ((int) $_POST['is_active'] ? 1 : 0) : 1;
                $pdo->prepare("UPDATE sticker_packs SET title = ?, is_active = ? WHERE id = ?")->execute([$title, $active, $id]);
            } else {
                $pos = (int) $pdo->query("SELECT COALESCE(MAX(position),0)+1 FROM sticker_packs")->fetchColumn();
                $pdo->prepare("INSERT INTO sticker_packs (title, position) VALUES (?, ?)")->execute([$title, $pos]);
                $id = (int) $pdo->lastInsertId();
            }
            json_response(['ok' => true, 'id' => $id]);
        }

        case 'sticker_upload': {
            check_csrf();
            ensure_sticker_tables($pdo);
            $packId = (int) ($_POST['pack_id'] ?? 0);
            $chk = $pdo->prepare("SELECT id FROM sticker_packs WHERE id = ?");
            $chk->execute([$packId]);
            if (!$chk->fetch()) json_response(['ok' => false, 'message' => 'بسته پیدا نشد']);
            if (empty($_FILES['file']) || ($_FILES['file']['size'] ?? 0) > 600 * 1024) json_response(['ok' => false, 'message' => 'حجم هر استیکر حداکثر ۶۰۰ کیلوبایت']);
            $up = handle_upload('file', ['png', 'webp', 'gif'], true);
            if (!$up) json_response(['ok' => false, 'message' => 'فایل نامعتبر است (فقط PNG/WebP/GIF)']);
            $emoji = mb_substr(trim((string) ($_POST['emoji'] ?? '')), 0, 8);
            $pos = (int) $pdo->query("SELECT COALESCE(MAX(position),0)+1 FROM stickers")->fetchColumn();
            $pdo->prepare("INSERT INTO stickers (pack_id, file_path, emoji, position) VALUES (?,?,?,?)")->execute([$packId, $up['path'], $emoji, $pos]);
            json_response(['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'path' => $up['path']]);
        }

        case 'sticker_delete': {
            check_csrf();
            ensure_sticker_tables($pdo);
            $kind = (string) ($_POST['kind'] ?? '');
            $id = (int) ($_POST['id'] ?? 0);
            $paths = [];
            if ($kind === 'pack') {
                $q = $pdo->prepare("SELECT file_path FROM stickers WHERE pack_id = ?"); $q->execute([$id]);
                $paths = $q->fetchAll(PDO::FETCH_COLUMN);
                $pdo->prepare("DELETE FROM stickers WHERE pack_id = ?")->execute([$id]);
                $pdo->prepare("DELETE FROM sticker_packs WHERE id = ?")->execute([$id]);
            } else {
                $q = $pdo->prepare("SELECT file_path FROM stickers WHERE id = ?"); $q->execute([$id]);
                $paths = $q->fetchAll(PDO::FETCH_COLUMN);
                $pdo->prepare("DELETE FROM stickers WHERE id = ?")->execute([$id]);
            }
            foreach ($paths as $fp) {
                $used = $pdo->prepare("SELECT 1 FROM messages WHERE file_path = ? LIMIT 1"); $used->execute([$fp]);
                if (!$used->fetch()) { $f = UPLOAD_DIR . '/' . basename((string) $fp); if (is_file($f)) @unlink($f); }
            }
            json_response(['ok' => true]);
        }

        case 'list_reports': {
            $stmt = $pdo->query("
                SELECT r.*, u.full_name AS reporter_name,
                       tu.full_name AS target_user_name,
                       m.body AS message_body, m.type AS message_type
                FROM reports r
                JOIN users u ON u.id = r.reporter_id
                LEFT JOIN users tu ON tu.id = r.target_user_id
                LEFT JOIN messages m ON m.id = r.message_id
                ORDER BY (r.status = 'pending') DESC, r.id DESC LIMIT 200
            ");
            $rows = $stmt->fetchAll();
            $reports = array_map(function ($r) {
                $targetName = $r['target_user_name'] ?: '—';
                if ($r['target_type'] === 'message' && $r['message_body']) {
                    $targetName .= ' — «' . mb_substr($r['message_body'], 0, 40) . '»';
                }
                return [
                    'id' => (int) $r['id'],
                    'reporter_name' => $r['reporter_name'],
                    'target_type' => $r['target_type'],
                    'target_name' => $targetName,
                    'reason' => $r['reason'],
                    'details' => $r['details'],
                    'status' => $r['status'],
                    'created_at' => $r['created_at'],
                ];
            }, $rows);
            json_response(['ok' => true, 'reports' => $reports]);
        }

        case 'resolve_report': {
            check_csrf();
            $reportId = (int) ($_POST['report_id'] ?? 0);
            $status = $_POST['status'] ?? '';
            if (!in_array($status, ['reviewed', 'dismissed'], true)) json_response(['ok' => false, 'message' => 'وضعیت نامعتبر است']);
            $stmt = $pdo->prepare("UPDATE reports SET status = ? WHERE id = ?");
            $stmt->execute([$status, $reportId]);
            json_response(['ok' => true]);
        }

        case 'change_password': {
            check_csrf();
            $admin = require_admin();
            $current = (string) ($_POST['current_password'] ?? '');
            $new = (string) ($_POST['new_password'] ?? '');
            if (!password_verify($current, $admin['password_hash'])) {
                json_response(['ok' => false, 'message' => 'رمز عبور فعلی اشتباه است']);
            }
            if (mb_strlen($new) < 8) {
                json_response(['ok' => false, 'message' => 'رمز جدید باید حداقل ۸ کاراکتر باشد']);
            }
            if (strtolower($new) === 'admin123' || $new === $current) {
                json_response(['ok' => false, 'message' => 'رمز جدید باید با رمز فعلی/پیش‌فرض متفاوت باشد']);
            }
            $pdo->prepare("UPDATE admins SET password_hash = ? WHERE id = ?")->execute([password_hash($new, PASSWORD_DEFAULT), $admin['id']]);
            $_SESSION['admin_must_change'] = false;
            json_response(['ok' => true]);
        }

        default:
            json_response(['ok' => false, 'error' => 'unknown_action'], 400);
    }
    exit;
}

$isLoggedIn = !empty($_SESSION['admin_id']);
$csrf = csrf_token();
$siteName = setting('site_name', 'یونیک چت');
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<link rel="icon" type="image/x-icon" href="index.php?action=favicon_ico">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf" content="<?php echo $csrf; ?>">
<title><?php echo h($siteName); ?> — پنل مدیریت</title>
<style>
@font-face{font-family:'Vazirmatn';font-style:normal;font-weight:100 900;font-display:swap;src:url('assets/Vazirmatn-Variable.woff2') format('woff2');}
<?php echo app_css(); ?>

body{ background: var(--bg-chat); }
.admin-shell{ display:flex; min-height:100vh; }
.admin-nav{ width:230px; min-width:230px; background: var(--bg-sidebar); border-inline-start:1px solid var(--border); padding:18px 0; display:flex; flex-direction:column; }
.admin-nav .nav-brand{ display:flex; align-items:center; gap:10px; padding:0 18px 18px; }
.admin-nav .nav-brand .mark{ width:34px; height:34px; border-radius:10px; background: linear-gradient(135deg, var(--accent), var(--accent-2)); display:flex; align-items:center; justify-content:center; color:#fff; flex-shrink:0; box-shadow: 0 6px 14px -4px color-mix(in srgb, var(--accent) 55%, transparent); }
.admin-nav .nav-brand .mark svg{ width:18px; height:18px; }
.admin-nav .nav-brand b{ font-size:15px; }
.admin-nav button.tab{ display:flex; align-items:center; gap:12px; width:100%; padding:12px 20px; font-size:14px; color: var(--text-2); text-align:start; border-inline-end:3px solid transparent; transition: background .18s var(--ease), color .18s var(--ease), border-color .18s var(--ease); }
.admin-nav button.tab:hover{ background: var(--hover); }
.admin-nav button.tab.active{ background: var(--active); color: var(--accent); font-weight:600; border-inline-end-color: var(--accent); }
.admin-nav button.tab svg{ width:18px; height:18px; flex-shrink:0; }
.badge-count{ margin-inline-start:auto; background:#e05c5c; color:#fff; font-size:11px; font-weight:700; padding:2px 7px; border-radius:10px; }
.admin-nav .nav-bottom{ margin-top:auto; padding:10px 14px; }

.admin-main{ flex:1; padding:26px 30px; overflow-y:auto; max-height:100vh; }
.admin-header{ display:flex; justify-content:space-between; align-items:center; margin-bottom:22px; flex-wrap:wrap; gap:10px; }
.admin-header h2{ font-size:20px; font-weight:800; letter-spacing:-.2px; }
html body[data-accent][data-mode="light"]{ --text-2:#4d5560; --text-3:#5b6671; }
.auth-btn{ background:color-mix(in srgb, var(--accent) 66%, #000) !important; }
.admin-header p{ font-size:13px; color: var(--text-2); margin-top:2px; }

.stat-grid{ display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:14px; margin-bottom:22px; }
.stat-card{ background: var(--bg-panel); border:1px solid var(--border); border-radius:14px; padding:18px; transition: transform .2s var(--ease), box-shadow .2s var(--ease); }
.stat-card:hover{ transform: translateY(-3px); box-shadow: var(--shadow-2); }
.stat-card .num{ font-size:26px; font-weight:800; letter-spacing:-.3px; }
.stat-card .lbl{ font-size:12.5px; color: var(--text-2); margin-top:4px; }

.card{ background: var(--bg-panel); border:1px solid var(--border); border-radius:14px; padding:20px; margin-bottom:20px; box-shadow: var(--shadow-1); }
.card h3{ font-size:15px; font-weight:700; margin-bottom:14px; }

.table-wrap{ overflow-x:auto; border-radius:12px; border:1px solid var(--border); box-shadow: var(--shadow-1); }
table.admin-table{ width:100%; border-collapse:collapse; background: var(--bg-panel); min-width:640px; }
table.admin-table th, table.admin-table td{ padding:11px 14px; text-align:start; font-size:13.5px; border-bottom:1px solid var(--border); white-space:nowrap; }
table.admin-table th{ color: var(--text-2); font-weight:600; background: var(--hover); font-size:12.5px; }
table.admin-table tr{ transition: background .15s var(--ease); }
table.admin-table tr:hover td{ background: var(--hover); }
table.admin-table tr:last-child td{ border-bottom:none; }
.badge-ok{ background:#e3fbe8; color:#1a7a3a; padding:3px 10px; border-radius:10px; font-size:11.5px; }
.badge-banned{ background:#fdecec; color:#c0392b; padding:3px 10px; border-radius:10px; font-size:11.5px; }
body[data-mode="dark"] .badge-ok{ background:#123822; color:#6fdb9a; }
body[data-mode="dark"] .badge-banned{ background:#3a1f1f; color:#ff8a8a; }

.form-grid{ display:grid; gap:16px; max-width:560px; }
.form-grid .field input, .form-grid .field textarea{ background: var(--input-bg); border-radius:10px; padding:11px 13px; font-size:14px; width:100%; }
.form-grid .field textarea{ resize:vertical; min-height:60px; }
.form-grid .field label{ font-size:12.5px; color: var(--text-2); font-weight:600; display:block; margin-bottom:5px; }
.form-grid .hint{ font-size:11.5px; color: var(--text-3); margin-top:4px; }

.btn{ background: var(--accent); color:#fff; padding:10px 20px; border-radius:10px; font-size:14px; font-weight:600; display:inline-flex; align-items:center; gap:6px; }
.btn:hover{ opacity:.9; }
.btn.secondary{ background: var(--input-bg); color: var(--text-1); }
.btn.danger{ background: var(--danger); color:#fff; }
.btn.small{ padding:6px 14px; font-size:12.5px; }

.search-mini{ display:flex; gap:8px; margin-bottom:14px; }
.search-mini input{ flex:1; background: var(--input-bg); border-radius:10px; padding:10px 14px; font-size:14px; max-width:320px; }

.tab-content{ display:none; }
.tab-content.active{ display:block; }

.top-topbar{ display:none; }
@media (max-width: 900px){
  .admin-shell{ flex-direction:column; }
  .admin-nav{ display:none; }
  .top-topbar{ display:flex; align-items:center; justify-content:space-between; padding:12px 16px; background:var(--bg-sidebar); border-bottom:1px solid var(--border); position:sticky; top:0; z-index:10; gap:10px; }
  .top-topbar b{ font-size:13.5px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .top-topbar select{ background:var(--input-bg); border-radius:10px; padding:9px 12px; font-size:16px; max-width:52vw; }
  .admin-main{ padding:16px; max-height:none; }
  .admin-header h2{ font-size:18px; }
  .admin-header p{ font-size:12.5px; }
  .stat-grid{ grid-template-columns:repeat(2, 1fr); gap:10px; }
  .stat-card{ padding:14px; }
  .stat-card .num{ font-size:22px; }
  .card{ padding:16px; }
  .form-grid{ max-width:100%; }
  .form-grid .field input, .form-grid .field textarea, #s_sms_method{ font-size:16px !important; }
  .search-mini{ flex-wrap:wrap; }
  .search-mini input{ font-size:16px; max-width:100%; }
  table.admin-table th, table.admin-table td{ padding:10px 12px; font-size:13px; }
}

@media (max-width: 420px){
  .stat-grid{ grid-template-columns:1fr; }
  .admin-header{ flex-direction:column; align-items:flex-start; }
}
</style>
<style id="skin-css"><?= skin_css() ?></style>
<style id="admin-skin-css"><?= admin_skin_css() ?></style>
</head>
<body data-accent="sky" data-mode="light" dir="rtl">

<?php if (!$isLoggedIn): ?>
<div class="auth-wrap">
  <div class="auth-card" role="main">
    <div class="auth-logo">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7"/></svg>
    </div>
    <div class="auth-err" id="loginErr"></div>
    <div class="auth-title" role="heading" aria-level="1">ورود به پنل مدیریت</div>
    <div class="auth-sub">نام کاربری و رمز عبور ادمین را وارد کنید</div>
    <div class="auth-field"><input type="text" id="adminUser" placeholder="نام کاربری" autocomplete="username"></div>
    <div class="auth-field"><input type="password" id="adminPass" placeholder="رمز عبور" autocomplete="current-password"></div>
    <button class="auth-btn" id="loginBtn">ورود</button>
    <div class="auth-foot">ادمین نیستی تلاش نکن لاگ داره گلم xD</div>
  </div>
</div>

<script>
(function(){
  const csrf = document.querySelector('meta[name="csrf"]').content;
  const $ = (s) => document.querySelector(s);
  async function doLogin(){
    const username = $('#adminUser').value.trim();
    const password = $('#adminPass').value;
    const errEl = $('#loginErr');
    errEl.style.display = 'none';
    if(!username || !password) return;
    const fd = new FormData();
    fd.append('csrf', csrf); fd.append('username', username); fd.append('password', password);
    try{
      const res = await fetch('admin.php?action=login', {method:'POST', body:fd});
      const r = await res.json();
      if(r.ok){ window.location.reload(); }
      else { errEl.textContent = r.message || 'خطا رخ داد'; errEl.style.display = 'block'; }
    } catch(e){ errEl.textContent = 'ارتباط با سرور برقرار نشد'; errEl.style.display = 'block'; }
  }
  $('#loginBtn').addEventListener('click', doLogin);
  $('#adminPass').addEventListener('keydown', (e)=>{ if(e.key==='Enter') doLogin(); });
  $('#adminUser').addEventListener('keydown', (e)=>{ if(e.key==='Enter') doLogin(); });
})();
</script>

<?php else: ?>

<div class="top-topbar">
  <b><?php echo h($siteName); ?> — مدیریت</b>
  <select id="mobileTabSelect">
    <option value="dashboard">داشبورد</option>
    <option value="users">کاربران</option>
    <option value="sms">تنظیمات پیامک</option>
    <option value="stickers">استیکرها</option>
    <option value="bots">ربات‌ها</option>
    <option value="webrtc">تماس صوتی/تصویری</option>
    <option value="texts">متن‌های سایت</option>
    <option value="logs">گزارش کدها</option>
    <option value="password">رمز عبور</option>
  </select>
</div>

<div class="admin-shell">
  <nav class="admin-nav">
    <div class="nav-brand">
      <div class="mark"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.38 8.38 0 01-.9 3.8 8.5 8.5 0 01-7.6 4.7 8.38 8.38 0 01-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 01-.9-3.8 8.5 8.5 0 014.7-7.6 8.38 8.38 0 013.8-.9h.5a8.48 8.48 0 018 8v.5z"/></svg></div>
      <b><?php echo h($siteName); ?></b>
    </div>
    <button class="tab active" data-tab="dashboard"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/></svg>داشبورد</button>
    <button class="tab" data-tab="users"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="9" r="3"/><circle cx="17" cy="10" r="2.5"/><path d="M2 20c0-3.5 2.7-6 6-6s6 2.5 6 6"/><path d="M14.5 14.2c2.6.4 4.5 2.5 4.5 5.3"/></svg>کاربران</button>
    <button class="tab" data-tab="oauth"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg>ورود با Google/Discord</button>
    <button class="tab" data-tab="sms"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg>تنظیمات پیامک</button>
    <button class="tab" data-tab="webrtc"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 01-2.2 2 19.8 19.8 0 01-8.6-3.1 19.5 19.5 0 01-6-6 19.8 19.8 0 01-3.1-8.7A2 2 0 014.1 2h3a2 2 0 012 1.7c.1.9.3 1.9.6 2.8a2 2 0 01-.5 2.1L7.9 9.9a16 16 0 006 6l1.3-1.3a2 2 0 012.1-.5c.9.3 1.8.5 2.8.6a2 2 0 011.9 2.2z"/></svg>تماس صوتی/تصویری</button>
    <button class="tab" data-tab="texts"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7V4h16v3"/><line x1="9" y1="20" x2="15" y2="20"/><line x1="12" y1="4" x2="12" y2="20"/></svg>متن‌های سایت</button>
    <button class="tab" data-tab="stickers"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 11-9-9h3l6 6z"/><path d="M15 3v6h6"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/></svg>استیکرها</button>
    <button class="tab" data-tab="bots"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="8" width="16" height="12" rx="2"/><path d="M12 8V4"/><circle cx="9" cy="14" r="1"/><circle cx="15" cy="14" r="1"/></svg>ربات‌ها</button>
    <button class="tab" data-tab="logs"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="16" y2="17"/></svg>گزارش کدها</button>
    <button class="tab" data-tab="reports"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/></svg>گزارش‌های کاربران<span class="badge-count" id="reportsNavBadge" style="display:none"></span></button>
    <button class="tab" data-tab="password"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>رمز عبور</button>
    <div class="nav-bottom">
      <button class="btn secondary" id="adminLogoutBtn" style="width:100%;justify-content:center">خروج</button>
    </div>
  </nav>

  <main class="admin-main">
    <section class="tab-content active" id="tab-dashboard">
      <div class="admin-header"><div><h2>داشبورد</h2><p>نمای کلی وضعیت سایت</p></div></div>
      <div id="secWarnings"></div>
      <div class="stat-grid" id="statGrid"></div>
      <div class="card">
        <h3>راهنمای شروع سریع</h3>
        <p style="font-size:13.5px;line-height:2;color:var(--text-2)">
          برای فعال‌سازی ارسال واقعی پیامک، به تب «تنظیمات پیامک» بروید و اطلاعات حساب sms.ir خود را وارد کنید.
          تا زمانی که این کار را نکرده‌اید، سیستم در «حالت آزمایشی» است و کدهای تایید فقط در تب «گزارش کدها» قابل مشاهده‌اند
          (پیامک واقعی ارسال نمی‌شود).
        </p>
      </div>
    </section>

    <section class="tab-content" id="tab-users">
      <div class="admin-header"><div><h2>کاربران</h2><p>مدیریت حساب‌های کاربری</p></div></div>
      <div class="search-mini"><input type="text" id="userSearchInput" placeholder="جستجو بر اساس نام، آیدی یا شماره موبایل"></div>
      <div class="table-wrap"><table class="admin-table" id="usersTable">
        <thead><tr><th>نام</th><th>آیدی</th><th>موبایل / اتصال</th><th>وضعیت</th><th>تاریخ عضویت</th><th>آخرین بازدید</th><th>تایید هویت</th><th></th></tr></thead>
        <tbody id="usersTbody"></tbody>
      </table></div>
    </section>

    <section class="tab-content" id="tab-oauth">
      <div class="admin-header"><div><h2>ورود و ثبت‌نام با Google / Discord</h2><p>ثبت‌نام فقط با اتصال یکی از این دو حساب انجام می‌شود (بدون شماره موبایل). راهنمای کامل: docs/OAUTH-fa.md</p></div></div>
      <div class="card" id="oauthBase">
        <div class="field"><label>آدرس پایهٔ سایت (اختیاری؛ پشت پروکسی/CDN پر کنید)</label><input type="text" id="s_oauth_base_url" dir="ltr" placeholder="https://example.com/payam"><div class="hint">خالی = خودکار از روی درخواست. باید دقیقاً همان آدرسی باشد که کاربران می‌بینند.</div></div>
      </div>
      <div class="card">
        <h3 style="margin-bottom:12px">Google</h3>
        <label style="display:flex;align-items:center;gap:8px;font-size:14px;font-weight:600;margin-bottom:12px"><input type="checkbox" id="s_oauth_google_enabled" style="width:18px;height:18px"> فعال</label>
        <div class="form-grid">
          <div class="field"><label>Client ID</label><input type="text" id="s_oauth_google_client_id" dir="ltr" autocomplete="off"></div>
          <div class="field"><label>Client Secret</label><input type="password" id="s_oauth_google_client_secret" dir="ltr" autocomplete="new-password"></div>
        </div>
        <div class="field"><label>Authorized redirect URI (در Google Cloud Console ثبت کنید)</label><input type="text" id="o_google_uri" dir="ltr" readonly></div>
        <div class="hint" id="o_google_state"></div>
      </div>
      <div class="card">
        <h3 style="margin-bottom:12px">Discord</h3>
        <label style="display:flex;align-items:center;gap:8px;font-size:14px;font-weight:600;margin-bottom:12px"><input type="checkbox" id="s_oauth_discord_enabled" style="width:18px;height:18px"> فعال</label>
        <div class="form-grid">
          <div class="field"><label>Client ID</label><input type="text" id="s_oauth_discord_client_id" dir="ltr" autocomplete="off"></div>
          <div class="field"><label>Client Secret</label><input type="password" id="s_oauth_discord_client_secret" dir="ltr" autocomplete="new-password"></div>
        </div>
        <div class="field"><label>Redirect (در Discord Developer Portal ← OAuth2 ثبت کنید)</label><input type="text" id="o_discord_uri" dir="ltr" readonly></div>
        <div class="hint" id="o_discord_state"></div>
      </div>
      <button class="btn" id="saveOauthBtn">ذخیره تنظیمات</button>
      <p class="hint" style="margin-top:10px">امن‌تر: Client ID/Secret را در <code>config.local.php</code> (ثابت‌های OAUTH_…) بگذارید؛ آن مقدارها بر این فرم اولویت دارند. مقدار Secret در این فرم هرگز نمایش داده نمی‌شود (********).</p>
    </section>

    <section class="tab-content" id="tab-sms">
      <div class="admin-header"><div><h2>تنظیمات ارسال کد تایید</h2><p>هرکدام از دو روش زیر (پیامک، ایمیل Mail X) را جدا می‌توانید فعال/غیرفعال کنید — می‌توانید هر دو را همزمان روشن نگه دارید</p></div></div>

      <div class="card">
        <h3 style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
          <label style="display:flex;align-items:center;gap:8px;font-size:14px;font-weight:600;cursor:pointer">
            <input type="checkbox" id="s_otp_channel_sms" style="width:18px;height:18px"> فعال بودن پیامک (sms.ir)
          </label>
        </h3>
        <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin-bottom:12px;color:#b45309;cursor:pointer">
          <input type="checkbox" id="s_otp_allow_test_mode" style="width:18px;height:18px"> حالت تست: نمایش کد در پاسخ سرور وقتی پیامک وصل نیست (فقط توسعه؛ در انتشار عمومی خاموش بماند)
        </label>
        <div class="form-grid" id="smsForm">
          <div class="field">
            <label>روش ارسال</label>
            <select id="s_sms_method" style="background:var(--input-bg);border-radius:10px;padding:11px 13px;font-size:14px;width:100%">
              <option value="test">آزمایشی (بدون ارسال واقعی)</option>
              <option value="verify">Verify — با قالب اختصاصی sms.ir</option>
              <option value="bulk">ساده — پیامک متنی با خط اختصاصی</option>
            </select>
            <div class="hint">در حالت آزمایشی، کد تایید ارسال نمی‌شود و فقط در گزارش کدها و پاسخ سرور قابل مشاهده است.</div>
          </div>
          <div class="field"><label>کلید API از پنل sms.ir</label><input type="text" id="s_sms_api_key" dir="ltr"></div>
          <div class="field"><label>شناسه قالب (فقط برای روش Verify)</label><input type="text" id="s_sms_template_id" dir="ltr"></div>
          <div class="field"><label>نام پارامتر قالب (پیش‌فرض: Code)</label><input type="text" id="s_sms_template_param" dir="ltr"></div>
          <div class="field"><label>شماره خط اختصاصی (فقط برای روش ساده)</label><input type="text" id="s_sms_line_number" dir="ltr"></div>
          <div class="field"><label>متن پیامک (روش ساده) — از {code} و {site} استفاده کنید</label><textarea id="s_sms_bulk_text"></textarea></div>
        </div>
      </div>

      <div class="card">
        <h3 style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
          <label style="display:flex;align-items:center;gap:8px;font-size:14px;font-weight:600;cursor:pointer">
            <input type="checkbox" id="s_otp_channel_mailx" style="width:18px;height:18px"> فعال بودن ایمیل (Mail X)
          </label>
        </h3>
        <div class="form-grid">
          <div class="field"><label>کلید API از پنل Mail X</label><input type="text" id="s_mailx_api_key" dir="ltr"></div>
          <div class="field"><label>آدرس API — آدرس سرویس ایمیل خودتان</label><input type="text" id="s_mailx_api_url" dir="ltr"></div>
          <div class="hint">کاربر باید از قبل توی همان Mail X با همین ایمیل ثبت‌نام کرده باشد؛ کد تایید مستقیماً توی صندوق ورودی‌اش قرار می‌گیرد. Mail X کد را خودش می‌سازد و مستقل از کد پیامکی است.</div>
        </div>
      </div>

      <div class="card">
        <div class="form-grid">
          <div class="field"><label>مدت اعتبار کد (ثانیه)</label><input type="number" id="s_otp_ttl_seconds" dir="ltr"></div>
          <button class="btn" id="saveSmsBtn" type="button">ذخیره تنظیمات</button>
        </div>
      </div>

      <div class="card">
        <h3>ارسال پیامک آزمایشی</h3>
        <div class="form-grid">
          <div class="field"><label>شماره موبایل</label><input type="text" id="testSmsPhone" dir="ltr" placeholder="09121234567"></div>
          <button class="btn secondary" id="sendTestSmsBtn" type="button" style="width:fit-content">ارسال آزمایشی</button>
        </div>
      </div>
      <div class="card">
        <h3>ارسال کد تست به Mail X</h3>
        <div class="form-grid">
          <div class="field"><label>ایمیل/یوزرنیم Mail X</label><input type="text" id="testMailxEmail" dir="ltr" placeholder="aram"></div>
          <button class="btn secondary" id="sendTestMailxBtn" type="button" style="width:fit-content">ارسال آزمایشی</button>
        </div>
      </div>
    </section>

    <section class="tab-content" id="tab-webrtc">
      <div class="admin-header"><div><h2>تماس صوتی/تصویری</h2><p>تنظیمات سرورهای STUN/TURN برای برقراری تماس</p></div></div>
      <div class="card">
        <div class="form-grid" id="webrtcForm">
          <div class="field">
            <label>سرورهای STUN (با ویرگول جدا کنید)</label>
            <input type="text" id="w_webrtc_stun_urls" dir="ltr">
            <div class="hint">پیش‌فرض از سرورهای عمومی گوگل استفاده می‌کند و برای بیشتر کاربردها کافی است.</div>
          </div>
          <div class="field"><label>آدرس سرور TURN (اختیاری)</label><input type="text" id="w_webrtc_turn_url" dir="ltr" placeholder="turn:example.com:3478"></div>
          <div class="field"><label>نام کاربری TURN</label><input type="text" id="w_webrtc_turn_username" dir="ltr"></div>
          <div class="field"><label>رمز TURN</label><input type="text" id="w_webrtc_turn_credential" dir="ltr"></div>
<div class="field"><label>رمز مشترک TURN (توصیه‌شده؛ رمز موقت برای هر کاربر)</label><input type="text" id="w_webrtc_turn_secret" dir="ltr" placeholder="همان static-auth-secret در coturn"><div class="hint" style="font-size:12px;opacity:.7;margin-top:4px">اگر پر شود، نام‌کاربری و رمز ثابت بالا نادیده گرفته می‌شود و هر کاربر رمز ۱۲ساعتهٔ جدا می‌گیرد.</div></div>
<div class="field"><label>تماس گروهی (LiveKit): آدرس سرور</label><input type="text" id="w_livekit_url" dir="ltr" placeholder="wss://example.ir/lk"></div>
<div class="field"><label>آدرس داخلی API لایوکیت (اختیاری، برای شمارش حاضران)</label><input type="text" id="w_livekit_api_url" dir="ltr" placeholder="http://127.0.0.1:7880"></div>
<div class="field"><label>کلید API لایوکیت</label><input type="text" id="w_livekit_key" dir="ltr" placeholder="مثلاً uniquechat"></div>
<div class="field"><label>رمز API لایوکیت (دست‌کم ۳۲ کاراکتر)</label><input type="password" id="w_livekit_secret" dir="ltr" autocomplete="new-password"><div class="hint" style="font-size:12px;opacity:.7;margin-top:4px">هر سه فیلد پر شوند، دکمهٔ «تماس گروهی» در گروه‌ها ظاهر می‌شود. راهنما: docs/GROUPCALL-fa.md</div></div>
          <div class="hint">TURN وقتی لازم می‌شود که اتصال مستقیم بین دو کاربر به‌خاطر NAT/فایروال محدودکننده (خیلی رایج روی اینترنت موبایل و بعضی اپراتورها) برقرار نشود — در این حالت بدون TURN، تماس اصلاً وصل نمی‌شود. اگه این فیلد رو خالی بذارید، سیستم به‌صورت خودکار از چند سرور TURN رایگان عمومی (openrelay.metered.ca) به‌عنوان پشتیبان استفاده می‌کند؛ ولی برای پایداری و سرعت بهتر (مخصوصاً با تعداد کاربر بالا)، توصیه می‌شه یه TURN اختصاصی خودتون تنظیم کنید (مثلاً با نصب coturn روی سرور خودتون، یا سرویس‌های رایگان/ارزان مثل metered.ca).</div>
          <button class="btn" id="saveWebrtcBtn" type="button">ذخیره تنظیمات</button>
        </div>

        <div class="card" style="margin-top:16px">
          <h3 style="margin:0 0 6px">⚡ پیام لحظه‌ای (WebSocket) — نیازمند VPS</h3>
          <div class="hint" style="margin-bottom:10px">اگر روی VPS گیت‌وی پوشه‌ی <b>realtime</b> را نصب کرده‌اید، این سه فیلد را پر کنید تا پیام‌ها، تیک خوانده‌شدن، تایپ و تماس‌ها بدون تاخیر برسند. خالی بگذارید تا سایت مثل قبل با پولینگ کار کند (بدون هیچ مشکلی). راهنما: realtime/README-fa.md</div>
          <div class="field"><label>آدرس عمومی WebSocket (برای مرورگر)</label><input type="text" id="rt_ws_url" dir="ltr" placeholder="wss://example.com/ws"></div>
          <div class="field"><label>آدرس داخلی گیت‌وی (برای PHP)</label><input type="text" id="rt_internal_url" dir="ltr" placeholder="http://127.0.0.1:8787"></div>
          <div class="field"><label>کلید مشترک (حداقل ۱۶ کاراکتر؛ همان RT_SECRET سرویس)</label><div style="display:flex;gap:8px"><input type="text" id="rt_secret" dir="ltr" style="flex:1"><button class="btn" id="rtGenBtn" type="button" style="white-space:nowrap">تولید کلید</button></div></div>
          <div style="display:flex;gap:8px;flex-wrap:wrap"><button class="btn" id="saveRtBtn" type="button">ذخیره</button><button class="btn" id="testRtBtn" type="button">تست اتصال</button></div>
          <div class="hint" id="rtStatus" style="margin-top:8px"></div>
        </div>
      </div>
    </section>

    <section class="tab-content" id="tab-texts">
      <div class="admin-header"><div><h2>متن‌های سایت</h2><p>تمام متن‌های نمایش داده‌شده در سایت را از اینجا ویرایش کنید</p></div></div>
      <div class="card"><div class="form-grid" id="textsForm"></div><br><button class="btn" id="saveTextsBtn" type="button">ذخیره متن‌ها</button></div>
    </section>

    <section class="tab-content" id="tab-stickers">
      <div class="admin-header"><div><h2>بسته‌های استیکر</h2><p>بسته بسازید و تصویرهای PNG / WebP / GIF (حداکثر ۶۰۰ کیلوبایت، ترجیحاً ۵۱۲×۵۱۲ شفاف) آپلود کنید</p></div></div>
      <div class="card">
        <div style="display:flex;gap:8px;flex-wrap:wrap"><input type="text" id="newPackTitle" placeholder="نام بستهٔ جدید" maxlength="80"><button class="btn" id="addPackBtn" type="button">ساخت بسته</button></div>
      </div>
      <div id="stickerPacks"></div>
    </section>

    <section class="tab-content" id="tab-bots">
      <div class="admin-header"><div><h2>ربات‌ها</h2><p>هر ربات یک حساب تأییدشده است که با توکن و آدرس <code>bot.php</code> کنترل می‌شود (راهنما: docs/BOT-API-fa.md). توکن فقط یک‌بار نمایش داده می‌شود.</p></div></div>
      <div class="card">
        <div style="display:flex;gap:8px;flex-wrap:wrap"><input type="text" id="newBotName" placeholder="نام نمایشی ربات" maxlength="100"><input type="text" id="newBotUser" placeholder="آیدی (مثلاً news_bot)" maxlength="30" dir="ltr"><button class="btn" id="addBotBtn" type="button">ساخت ربات</button></div>
        <div id="botTokenBox" style="display:none;margin-top:12px"><b>توکن (همین حالا کپی کنید):</b><div id="botTokenVal" dir="ltr" style="user-select:all;word-break:break-all;padding:8px;border:1px dashed currentColor;border-radius:8px;margin-top:6px"></div></div>
      </div>
      <div class="card"><div id="botsList"></div></div>
    </section>

    <section class="tab-content" id="tab-logs">
      <div class="admin-header"><div><h2>گزارش کدهای ارسالی</h2><p>۱۰۰ رکورد اخیر</p></div></div>
      <div class="table-wrap"><table class="admin-table">
        <thead><tr><th>موبایل</th><th>کد</th><th>وضعیت ارسال</th><th>توضیح</th><th>تاریخ</th></tr></thead>
        <tbody id="logsTbody"></tbody>
      </table></div>
    </section>

    <section class="tab-content" id="tab-reports">
      <div class="admin-header"><div><h2>گزارش‌های کاربران</h2><p>گزارش‌های ثبت‌شده روی پیام‌ها و کاربران</p></div></div>
      <div class="table-wrap"><table class="admin-table">
        <thead><tr><th>گزارش‌دهنده</th><th>نوع</th><th>هدف گزارش</th><th>دلیل</th><th>توضیحات</th><th>تاریخ</th><th>وضعیت</th><th>اقدام</th></tr></thead>
        <tbody id="reportsTbody"></tbody>
      </table></div>
    </section>

    <section class="tab-content" id="tab-password">
      <div class="admin-header"><div><h2>تغییر رمز عبور</h2><p>رمز عبور ورود به پنل مدیریت</p></div></div>
      <div class="card">
        <div class="form-grid">
          <div class="field"><label>رمز عبور فعلی</label><input type="password" id="curPass"></div>
          <div class="field"><label>رمز عبور جدید (حداقل ۶ کاراکتر)</label><input type="password" id="newPass"></div>
          <button class="btn" id="changePassBtn" type="button" style="width:fit-content">تغییر رمز عبور</button>
        </div>
      </div>

      <div class="card">
        <h3 style="margin-bottom:10px">بکاپ دیتابیس</h3>
        <p class="hint" style="margin-bottom:14px">یک فایل SQL کامل از کل دیتابیس (تمام جدول‌ها و رکوردها) دانلود می‌شود. توصیه می‌شود این کار را به‌صورت دوره‌ای انجام دهید و فایل را جای امنی نگه دارید.</p>
        <a class="btn secondary" href="admin.php?action=download_backup" style="width:fit-content;display:inline-block;text-decoration:none">دانلود بکاپ دیتابیس</a>
      </div>
    </section>
  </main>
</div>

<?php endif; ?>

<div class="toast" id="toast"></div>

<?php if ($isLoggedIn): ?>
<script>
(function(){
"use strict";
const csrf = document.querySelector('meta[name="csrf"]').content;
const $ = (s) => document.querySelector(s);

function toast(msg){
  const el = $('#toast');
  el.textContent = msg;
  el.classList.add('show');
  clearTimeout(toast._t);
  toast._t = setTimeout(()=> el.classList.remove('show'), 2400);
}
function escapeHtml(s){
  return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
function toFa(s){
  const en=['0','1','2','3','4','5','6','7','8','9'], fa=['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
  let out = String(s);
  for(let i=0;i<10;i++) out = out.split(en[i]).join(fa[i]);
  return out;
}
function handleForcedPw(r){
  if(r && r.error === 'must_change_password'){
    showTab('password');
    let b = document.getElementById('forcePwBanner');
    if(!b){ b = document.createElement('div'); b.id = 'forcePwBanner'; b.style.cssText = 'background:#e74c3c;color:#fff;padding:12px 16px;border-radius:10px;margin:0 0 14px;font-weight:600'; const t = document.getElementById('tab-password'); if(t) t.insertBefore(b, t.firstChild); }
    b.textContent = '⚠️ ' + (r.message || 'ابتدا رمز پیش‌فرض را تغییر دهید');
  }
  return r;
}
async function apiGet(action, params){
  const qs = new URLSearchParams(params || {});
  const res = await fetch('admin.php?action=' + action + '&' + qs.toString());
  return handleForcedPw(await res.json());
}
async function apiPost(action, data){
  const fd = new FormData();
  fd.append('csrf', csrf);
  for(const k in data) fd.append(k, data[k]);
  const res = await fetch('admin.php?action=' + action, {method:'POST', body:fd});
  return handleForcedPw(await res.json());
}

function showTab(name){
  document.querySelectorAll('.tab-content').forEach(t=>t.classList.remove('active'));
  document.querySelectorAll('.admin-nav .tab').forEach(t=>t.classList.remove('active'));
  const content = $('#tab-' + name);
  if(content) content.classList.add('active');
  const navBtn = document.querySelector('.admin-nav .tab[data-tab="' + name + '"]');
  if(navBtn) navBtn.classList.add('active');
  const sel = $('#mobileTabSelect');
  if(sel) sel.value = name;
  if(name==='dashboard') loadStats();
  if(name==='users') loadUsers('');
  if(name==='sms') loadSmsSettings();
  if(name==='oauth') loadOauthSettings();
  if(name==='webrtc'){ loadWebrtcSettings(); loadRtSettings(); }
  if(name==='texts') loadTextsSettings();
  if(name==='stickers') loadStickers();
  if(name==='bots') loadBots();
  if(name==='logs') loadLogs();
  if(name==='reports') loadReports();
}
document.querySelectorAll('.admin-nav .tab').forEach(btn=>{
  btn.addEventListener('click', ()=> showTab(btn.dataset.tab));
});
const mobileSel = $('#mobileTabSelect');
if(mobileSel) mobileSel.addEventListener('change', (e)=> showTab(e.target.value));

function verifiedBadgeHtml(v){
  return v ? '<span style="display:inline-flex;vertical-align:middle;width:14px;height:14px;margin-inline-start:3px;color:#2AABEE"><svg viewBox="0 0 22 22" fill="currentColor" style="width:100%;height:100%"><path d="M11 1l2.4 1.3 2.7-.5 1.3 2.4 2.4 1.3-.5 2.7 1.3 2.4-1.3 2.4.5 2.7-2.4 1.3-1.3 2.4-2.7-.5L11 21l-2.4-1.3-2.7.5-1.3-2.4-2.4-1.3.5-2.7L1.4 11l1.3-2.4-.5-2.7 2.4-1.3L5.9.8l2.7.5z"/><path d="M7.5 11.2l2.2 2.2 4.8-4.8" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg></span>' : '';
}

async function loadStats(){
  const r = await apiGet('stats', {});
  if(!r.ok) return;
  const s = r.stats;
  $('#secWarnings').innerHTML = (r.warnings || []).map(w => `<div style="background:#fdecea;border:1.5px solid #e74c3c;color:#a93226;border-radius:12px;padding:12px 16px;margin-bottom:12px;font-size:13.5px;line-height:2">⚠️ ${escapeHtml(w.text)}</div>`).join('');
  const methodLabel = {test:'آزمایشی', verify:'Verify', bulk:'ساده'}[s.sms_method] || s.sms_method;
  const cards = [
    ['کل کاربران', s.total_users],
    ['آنلاین الان', s.online_now],
    ['عضو شده امروز', s.today_users],
    ['کل گفتگوها', s.total_conversations],
    ['کل پیام‌ها', s.total_messages],
    ['تماس‌های برقرارشده', s.total_calls],
    ['کاربران مسدود', s.banned_users],
  ];
  $('#statGrid').innerHTML = cards.map(c => `<div class="stat-card"><div class="num">${toFa(String(c[1]))}</div><div class="lbl">${c[0]}</div></div>`).join('')
    + `<div class="stat-card"><div class="num" style="font-size:16px">${escapeHtml(methodLabel)}</div><div class="lbl">روش ارسال پیامک فعال</div></div>`;
}

let userSearchTimer = null;
$('#userSearchInput').addEventListener('input', (e)=>{
  clearTimeout(userSearchTimer);
  const v = e.target.value;
  userSearchTimer = setTimeout(()=> loadUsers(v), 300);
});
async function loadUsers(q){
  const tbody = $('#usersTbody');
  tbody.innerHTML = `<tr><td colspan="8" style="text-align:center;color:var(--text-2)">در حال بارگذاری...</td></tr>`;
  const r = await apiGet('list_users', {q: q || ''});
  if(!r.ok || r.users.length===0){
    tbody.innerHTML = `<tr><td colspan="8" style="text-align:center;color:var(--text-2)">کاربری یافت نشد</td></tr>`;
    return;
  }
  tbody.innerHTML = r.users.map(u => `
    <tr>
      <td>${escapeHtml(u.full_name)}${verifiedBadgeHtml(u.is_verified)}${u.online?' <span style="color:#2ecc71">●</span>':''}</td>
      <td dir="ltr" style="text-align:right;color:var(--text-2)">${escapeHtml(u.username)}</td>
      <td dir="ltr" style="text-align:right">${escapeHtml(u.phone || '')}${u.via ? ' <span style="color:var(--text-2);font-size:12px">' + escapeHtml(u.via.replace('google','Google').replace('discord','Discord').replace(',',' + ')) + '</span>' : ''}${(!u.phone && !u.via) ? '—' : ''}</td>
      <td>${u.is_banned?'<span class="badge-banned">مسدود</span>':'<span class="badge-ok">فعال</span>'}</td>
      <td>${escapeHtml(String(u.created_at).slice(0,10))}</td>
      <td>${u.online?'آنلاین':escapeHtml(u.last_seen_text)}</td>
      <td><button class="btn small ${u.is_verified?'secondary':''}" data-verify-id="${u.id}">${u.is_verified?'برداشتن تیک آبی':'دادن تیک آبی'}</button></td>
      <td><button class="btn small ${u.is_banned?'secondary':'danger'}" data-id="${u.id}">${u.is_banned?'رفع مسدودیت':'مسدود کردن'}</button></td>
    </tr>
  `).join('');
  tbody.querySelectorAll('button[data-id]').forEach(btn=>{
    btn.addEventListener('click', async ()=>{
      const r2 = await apiPost('toggle_ban', {user_id: btn.dataset.id});
      if(r2.ok){ toast(r2.is_banned?'کاربر مسدود شد':'مسدودیت کاربر برداشته شد'); loadUsers($('#userSearchInput').value); }
      else toast('خطا رخ داد');
    });
  });
  tbody.querySelectorAll('button[data-verify-id]').forEach(btn=>{
    btn.addEventListener('click', async ()=>{
      const r2 = await apiPost('toggle_verified', {user_id: btn.dataset.verifyId});
      if(r2.ok){ toast(r2.is_verified?'تیک آبی داده شد':'تیک آبی برداشته شد'); loadUsers($('#userSearchInput').value); }
      else toast('خطا رخ داد');
    });
  });
}

async function loadWebrtcSettings(){
  const r = await apiGet('get_settings', {group:'webrtc'});
  if(!r.ok) return;
  const s = r.settings;
  $('#w_webrtc_stun_urls').value = s.webrtc_stun_urls || '';
  $('#w_webrtc_turn_url').value = s.webrtc_turn_url || '';
  $('#w_webrtc_turn_username').value = s.webrtc_turn_username || '';
  $('#w_webrtc_turn_credential').value = s.webrtc_turn_credential || '';
$('#w_webrtc_turn_secret').value = s.webrtc_turn_secret || '';
$('#w_livekit_url').value = s.livekit_url || '';
$('#w_livekit_api_url').value = s.livekit_api_url || '';
$('#w_livekit_key').value = s.livekit_key || '';
$('#w_livekit_secret').value = s.livekit_secret || '';
}
$('#saveWebrtcBtn').addEventListener('click', async ()=>{
  const r = await apiPost('save_settings', {
    group: 'webrtc',
    webrtc_stun_urls: $('#w_webrtc_stun_urls').value,
    webrtc_turn_url: $('#w_webrtc_turn_url').value,
    webrtc_turn_username: $('#w_webrtc_turn_username').value,
    webrtc_turn_credential: $('#w_webrtc_turn_credential').value,
webrtc_turn_secret: $('#w_webrtc_turn_secret').value,
livekit_url: $('#w_livekit_url').value,
livekit_api_url: $('#w_livekit_api_url').value,
livekit_key: $('#w_livekit_key').value,
livekit_secret: $('#w_livekit_secret').value,
  });
  toast(r.ok ? 'تنظیمات ذخیره شد' : 'خطا در ذخیره تنظیمات');
});

async function loadRtSettings(){
  const r = await apiGet('get_settings', {group:'realtime'});
  if(!r.ok) return;
  $('#rt_ws_url').value = r.settings.rt_ws_url || '';
  $('#rt_internal_url').value = r.settings.rt_internal_url || '';
  $('#rt_secret').value = r.settings.rt_secret || '';
}
$('#rtGenBtn').addEventListener('click', ()=>{
  const a = new Uint8Array(24); crypto.getRandomValues(a);
  $('#rt_secret').value = Array.from(a).map(b=>b.toString(16).padStart(2,'0')).join('');
});
$('#saveRtBtn').addEventListener('click', async ()=>{
  const r = await apiPost('save_settings', {group:'realtime', rt_ws_url:$('#rt_ws_url').value, rt_internal_url:$('#rt_internal_url').value, rt_secret:$('#rt_secret').value});
  toast(r.ok ? 'ذخیره شد' : 'خطا در ذخیره');
});
$('#testRtBtn').addEventListener('click', async ()=>{
  $('#rtStatus').textContent = 'در حال تست…';
  const r = await apiPost('rt_test', {});
  $('#rtStatus').textContent = (r.ok ? '✅ ' : '❌ ') + (r.message || '');
});

async function loadOauthSettings(){
  const [r, i] = await Promise.all([apiGet('get_settings', {group:'oauth'}), apiGet('oauth_info', {})]);
  if(!r.ok) return;
  const s = r.settings;
  $('#s_oauth_base_url').value = s.oauth_base_url || '';
  ['google','discord'].forEach(p=>{
    $('#s_oauth_'+p+'_enabled').checked = (s['oauth_'+p+'_enabled'] || '1') === '1';
    $('#s_oauth_'+p+'_client_id').value = s['oauth_'+p+'_client_id'] || '';
    $('#s_oauth_'+p+'_client_secret').value = s['oauth_'+p+'_client_secret'] || '';
    if(i.ok){
      $('#o_'+p+'_uri').value = i.oauth[p].redirect_uri;
      $('#o_'+p+'_state').textContent = i.oauth[p].enabled ? '✓ فعال و آمادهٔ استفاده' + (i.oauth[p].from_file ? ' (کلیدها از config.local.php)' : '') : 'هنوز کامل نیست: Client ID و Secret را وارد و ذخیره کنید.';
    }
  });
}
$('#saveOauthBtn').addEventListener('click', async ()=>{
  const d = {group:'oauth', oauth_base_url: $('#s_oauth_base_url').value.trim()};
  ['google','discord'].forEach(p=>{
    d['oauth_'+p+'_enabled'] = $('#s_oauth_'+p+'_enabled').checked ? '1' : '0';
    d['oauth_'+p+'_client_id'] = $('#s_oauth_'+p+'_client_id').value.trim();
    d['oauth_'+p+'_client_secret'] = $('#s_oauth_'+p+'_client_secret').value.trim();
  });
  const r = await apiPost('save_settings', d);
  toast(r.ok ? 'تنظیمات ذخیره شد' : 'خطا در ذخیره تنظیمات');
  if(r.ok) loadOauthSettings();
});

async function loadSmsSettings(){
  const r = await apiGet('get_settings', {group:'sms'});
  if(!r.ok) return;
  const s = r.settings;
  $('#s_sms_method').value = s.sms_method || 'test';
  $('#s_sms_api_key').value = s.sms_api_key || '';
  $('#s_sms_template_id').value = s.sms_template_id || '';
  $('#s_sms_template_param').value = s.sms_template_param || 'Code';
  $('#s_sms_line_number').value = s.sms_line_number || '';
  $('#s_sms_bulk_text').value = s.sms_bulk_text || '';
  $('#s_otp_ttl_seconds').value = s.otp_ttl_seconds || '120';
  $('#s_otp_channel_sms').checked = (s.otp_channel_sms || '1') === '1';
  $('#s_otp_allow_test_mode').checked = (s.otp_allow_test_mode || '0') === '1';
  $('#s_otp_channel_mailx').checked = (s.otp_channel_mailx || '0') === '1';
  $('#s_mailx_api_key').value = s.mailx_api_key || '';
  $('#s_mailx_api_url').value = s.mailx_api_url || '';
}
$('#saveSmsBtn').addEventListener('click', async ()=>{
  const r = await apiPost('save_settings', {
    group: 'sms',
    sms_method: $('#s_sms_method').value,
    sms_api_key: $('#s_sms_api_key').value,
    sms_template_id: $('#s_sms_template_id').value,
    sms_template_param: $('#s_sms_template_param').value,
    sms_line_number: $('#s_sms_line_number').value,
    sms_bulk_text: $('#s_sms_bulk_text').value,
    otp_ttl_seconds: $('#s_otp_ttl_seconds').value,
    otp_channel_sms: $('#s_otp_channel_sms').checked ? '1' : '0',
    otp_allow_test_mode: $('#s_otp_allow_test_mode').checked ? '1' : '0',
    otp_channel_mailx: $('#s_otp_channel_mailx').checked ? '1' : '0',
    mailx_api_key: $('#s_mailx_api_key').value,
    mailx_api_url: $('#s_mailx_api_url').value,
  });
  toast(r.ok ? 'تنظیمات ذخیره شد' : 'خطا در ذخیره تنظیمات');
});
$('#sendTestSmsBtn').addEventListener('click', async ()=>{
  const phone = $('#testSmsPhone').value.trim();
  if(!phone){ toast('شماره موبایل را وارد کنید'); return; }
  toast('در حال ارسال...');
  const r = await apiPost('send_test_sms', {phone});
  toast(r.message || (r.ok ? 'ارسال موفق' : 'ارسال ناموفق'));
});
$('#sendTestMailxBtn').addEventListener('click', async ()=>{
  const email = $('#testMailxEmail').value.trim();
  if(!email){ toast('ایمیل/یوزرنیم Mail X را وارد کنید'); return; }
  toast('در حال ارسال...');
  const r = await apiPost('send_test_mailx', {email});
  toast(r.message || (r.ok ? 'ارسال موفق' : 'ارسال ناموفق'));
});

const TEXT_LABELS = {
  site_name: 'نام سایت',
  site_tagline: 'شعار سایت',
  empty_state_title: 'عنوان صفحه خالی (وقتی گفتگویی انتخاب نشده)',
  empty_state_text: 'متن صفحه خالی',
  login_title: 'عنوان صفحه ورود',
  login_subtitle: 'زیرعنوان صفحه ورود',
  otp_title: 'عنوان صفحه کد تایید',
  otp_subtitle: 'زیرعنوان صفحه کد تایید (از {phone} استفاده کنید)',
  name_step_title: 'عنوان مرحله دریافت نام',
  name_step_subtitle: 'زیرعنوان مرحله دریافت نام',
  footer_note: 'متن پایین صفحه ورود',
};
async function loadTextsSettings(){
  const r = await apiGet('get_settings', {group:'texts'});
  if(!r.ok) return;
  const s = r.settings;
  const form = $('#textsForm');
  form.innerHTML = '';
  Object.keys(TEXT_LABELS).forEach(key=>{
    const val = s[key] !== undefined ? s[key] : '';
    const isLong = val.length > 60;
    const field = document.createElement('div');
    field.className = 'field';
    field.innerHTML = `<label>${TEXT_LABELS[key]}</label>${isLong ? `<textarea data-key="${key}">${escapeHtml(val)}</textarea>` : `<input type="text" data-key="${key}" value="${escapeHtml(val)}">`}`;
    form.appendChild(field);
  });
}
$('#saveTextsBtn').addEventListener('click', async ()=>{
  const data = {group:'texts'};
  document.querySelectorAll('#textsForm [data-key]').forEach(el=>{ data[el.dataset.key] = el.value; });
  const r = await apiPost('save_settings', data);
  toast(r.ok ? 'متن‌ها ذخیره شد' : 'خطا در ذخیره');
});

async function loadLogs(){
  const tbody = $('#logsTbody');
  tbody.innerHTML = `<tr><td colspan="5" style="text-align:center;color:var(--text-2)">در حال بارگذاری...</td></tr>`;
  const r = await apiGet('otp_logs', {});
  if(!r.ok || r.logs.length===0){
    tbody.innerHTML = `<tr><td colspan="5" style="text-align:center;color:var(--text-2)">رکوردی یافت نشد</td></tr>`;
    return;
  }
  const statusLabel = {test_mode:'حالت آزمایشی', sent:'ارسال موفق', error:'خطا در ارسال', '':'—'};
  tbody.innerHTML = r.logs.map(l => `
    <tr>
      <td dir="ltr" style="text-align:right">${escapeHtml(l.phone)}</td>
      <td dir="ltr" style="text-align:right">${escapeHtml(l.code)}</td>
      <td>${escapeHtml(statusLabel[l.send_status] || l.send_status)}</td>
      <td style="white-space:normal;max-width:260px">${escapeHtml(l.send_info || '')}</td>
      <td>${escapeHtml(l.created_at)}</td>
    </tr>
  `).join('');
}

async function loadReports(){
  const tbody = $('#reportsTbody');
  tbody.innerHTML = `<tr><td colspan="8" style="text-align:center;color:var(--text-2)">در حال بارگذاری...</td></tr>`;
  const r = await apiGet('list_reports', {});
  if(!r.ok || r.reports.length===0){
    tbody.innerHTML = `<tr><td colspan="8" style="text-align:center;color:var(--text-2)">گزارشی وجود ندارد</td></tr>`;
    return;
  }
  const reasonLabel = {spam:'اسپم/تبلیغات', harassment:'آزار و مزاحمت', violence:'خشونت/تهدید', inappropriate:'محتوای نامناسب', fake:'حساب جعلی', other:'سایر'};
  const statusLabel = {pending:'در انتظار بررسی', reviewed:'بررسی‌شده', dismissed:'رد شده'};
  tbody.innerHTML = r.reports.map(rp => `
    <tr>
      <td>${escapeHtml(rp.reporter_name)}</td>
      <td>${rp.target_type === 'user' ? 'کاربر' : 'پیام'}</td>
      <td>${escapeHtml(rp.target_name || '—')}</td>
      <td>${escapeHtml(reasonLabel[rp.reason] || rp.reason)}</td>
      <td style="white-space:normal;max-width:220px">${escapeHtml(rp.details || '—')}</td>
      <td>${escapeHtml(rp.created_at)}</td>
      <td>${escapeHtml(statusLabel[rp.status] || rp.status)}</td>
      <td>
        ${rp.status==='pending' ? `
          <button class="btn secondary" style="padding:6px 12px;font-size:12px" data-act="dismiss" data-id="${rp.id}">رد کردن</button>
          <button class="btn" style="padding:6px 12px;font-size:12px" data-act="reviewed" data-id="${rp.id}">بررسی شد</button>
        ` : '—'}
      </td>
    </tr>
  `).join('');
  tbody.querySelectorAll('button[data-act]').forEach(btn=>{
    btn.addEventListener('click', async ()=>{
      const rr = await apiPost('resolve_report', {report_id: btn.dataset.id, status: btn.dataset.act});
      if(rr.ok) loadReports(); else toast(rr.message || 'خطا رخ داد');
    });
  });
  const pending = r.reports.filter(rp => rp.status === 'pending').length;
  const badge = $('#reportsNavBadge');
  if(badge){ badge.style.display = pending > 0 ? 'inline-block' : 'none'; badge.textContent = pending; }
}

$('#changePassBtn').addEventListener('click', async ()=>{
  const cur = $('#curPass').value, nw = $('#newPass').value;
  if(!cur || !nw){ toast('همه فیلدها را پر کنید'); return; }
  const r = await apiPost('change_password', {current_password:cur, new_password:nw});
  if(r.ok){ toast('رمز عبور تغییر کرد'); $('#curPass').value=''; $('#newPass').value=''; }
  else toast(r.message || 'خطا رخ داد');
});


const esc = (v)=> String(v==null?'':v).replace(/[&<>"']/g, c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
async function loadStickers(){
  const r = await apiGet('sticker_list');
  const box = $('#stickerPacks');
  if(!r.ok){ box.innerHTML=''; return; }
  box.innerHTML = r.packs.length ? r.packs.map(p=>`
    <div class="card" data-pack="${p.id}">
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:10px">
        <b>${esc(p.title)}</b><span style="opacity:.6">(${p.stickers.length} استیکر)</span>
        <label style="margin-inline-start:auto"><input type="checkbox" class="pk-active" ${p.is_active?'checked':''}> فعال</label>
        <button class="btn pk-rename" type="button">تغییر نام</button>
        <button class="btn pk-del" type="button">حذف بسته</button>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px">
        <input type="file" class="pk-files" accept="image/png,image/webp,image/gif" multiple>
        <input type="text" class="pk-emoji" placeholder="ایموجی مرتبط (اختیاری)" maxlength="8" style="max-width:170px">
        <button class="btn pk-up" type="button">آپلود</button>
      </div>
      <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(88px,1fr));gap:8px">
        ${p.stickers.map(s=>`<div style="position:relative;text-align:center"><img src="${esc(s.path)}" alt="" style="width:80px;height:80px;object-fit:contain"><button class="st-del" data-id="${s.id}" type="button" style="position:absolute;top:0;inset-inline-end:0">✕</button></div>`).join('')}
      </div>
    </div>`).join('') : '<div class="card">هنوز بسته‌ای ساخته نشده است.</div>';
  box.querySelectorAll('.card[data-pack]').forEach(card=>{
    const id = card.dataset.pack, pack = r.packs.find(x=>String(x.id)===id);
    card.querySelector('.pk-active').addEventListener('change', async (e)=>{ const rr = await apiPost('sticker_pack_save',{id, title:pack.title, is_active:e.target.checked?1:0}); toast(rr.ok?'ذخیره شد':(rr.message||'خطا')); });
    card.querySelector('.pk-rename').addEventListener('click', async ()=>{ const t = prompt('نام جدید بسته', pack.title); if(!t) return; const rr = await apiPost('sticker_pack_save',{id, title:t, is_active:pack.is_active}); if(rr.ok) loadStickers(); else toast(rr.message||'خطا'); });
    card.querySelector('.pk-del').addEventListener('click', async ()=>{ if(!confirm('این بسته و همهٔ استیکرهایش حذف شود؟')) return; const rr = await apiPost('sticker_delete',{kind:'pack', id}); if(rr.ok) loadStickers(); else toast('خطا'); });
    card.querySelector('.pk-up').addEventListener('click', async ()=>{
      const files = card.querySelector('.pk-files').files, emoji = card.querySelector('.pk-emoji').value;
      if(!files.length){ toast('فایلی انتخاب نشده'); return; }
      let ok = 0;
      for(const f of files){
        const fd = new FormData(); fd.append('csrf', csrf); fd.append('pack_id', id); fd.append('emoji', emoji); fd.append('file', f);
        try{ const rr = await (await fetch('admin.php?action=sticker_upload',{method:'POST',body:fd})).json(); if(rr.ok) ok++; else toast((f.name||'')+': '+(rr.message||'خطا')); }catch(e){ toast('خطا در آپلود'); }
      }
      if(ok) toast(ok+' استیکر آپلود شد');
      loadStickers();
    });
    card.querySelectorAll('.st-del').forEach(b=>b.addEventListener('click', async ()=>{ if(!confirm('این استیکر حذف شود؟')) return; const rr = await apiPost('sticker_delete',{kind:'sticker', id:b.dataset.id}); if(rr.ok) loadStickers(); }));
  });
}
$('#addPackBtn').addEventListener('click', async ()=>{
  const t = $('#newPackTitle').value.trim();
  if(!t){ toast('نام بسته را وارد کنید'); return; }
  const r = await apiPost('sticker_pack_save',{id:0, title:t});
  if(r.ok){ $('#newPackTitle').value=''; loadStickers(); } else toast(r.message||'خطا');
});


function showBotToken(tok){ $('#botTokenVal').textContent = tok; $('#botTokenBox').style.display = 'block'; }
async function loadBots(){
  const r = await apiGet('bot_list');
  const box = $('#botsList');
  if(!r.ok){ box.innerHTML = ''; return; }
  box.innerHTML = r.bots.length ? r.bots.map(b=>`
    <div class="bot-row" data-id="${b.id}" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:8px 0;border-bottom:1px solid rgba(128,128,128,.25)">
      <b>${esc(b.full_name)}</b><span dir="ltr" style="opacity:.7">@${esc(b.username)}</span>
      <label style="margin-inline-start:auto"><input type="checkbox" class="bot-active" ${b.is_active?'checked':''}> فعال</label>
      <button class="btn bot-regen" type="button">توکن جدید</button>
      <button class="btn bot-del" type="button">حذف</button>
    </div>`).join('') : 'هنوز رباتی ساخته نشده است.';
  box.querySelectorAll('.bot-row').forEach(row=>{
    const id = row.dataset.id;
    row.querySelector('.bot-active').addEventListener('change', async (e)=>{ const rr = await apiPost('bot_toggle',{id, is_active:e.target.checked?1:0}); toast(rr.ok?'ذخیره شد':'خطا'); });
    row.querySelector('.bot-regen').addEventListener('click', async ()=>{ if(!confirm('توکن قبلی از کار می‌افتد. ادامه؟')) return; const rr = await apiPost('bot_regen',{id}); if(rr.ok) showBotToken(rr.token); else toast(rr.message||'خطا'); });
    row.querySelector('.bot-del').addEventListener('click', async ()=>{ if(!confirm('ربات حذف و حسابش مسدود شود؟')) return; const rr = await apiPost('bot_delete',{id}); if(rr.ok) loadBots(); else toast(rr.message||'خطا'); });
  });
}
$('#addBotBtn').addEventListener('click', async ()=>{
  const name = $('#newBotName').value.trim(), username = $('#newBotUser').value.trim();
  const r = await apiPost('bot_create',{name, username});
  if(r.ok){ $('#newBotName').value=''; $('#newBotUser').value=''; showBotToken(r.token); loadBots(); } else toast(r.message||'خطا');
});

$('#adminLogoutBtn').addEventListener('click', async ()=>{
  await apiPost('logout', {});
  window.location.reload();
});

loadStats();
loadReports();

})();
</script>
<?php endif; ?>
<script><?= skin_js() ?></script>
</body>
</html>
