<?php
/**
 * config.php
 * ---------------------------------------------------------
 * فایل مرکزی برنامه: اتصال دیتابیس، نصب خودکار جدول‌ها،
 * تنظیمات قابل‌ویرایش از پنل ادمین، اتصال به sms.ir، و توابع کمکی مشترک.
 * این فایل در auth.php ، index.php و admin.php با require_once لود می‌شود.
 * ---------------------------------------------------------
 *
 * ⚠️ قبل از استفاده حتماً بخش «تنظیمات پایگاه داده» را با اطلاعات هاست خودتان پر کنید.
 */

if (is_file(__DIR__ . '/config.local.php')) { require_once __DIR__ . '/config.local.php'; }
if (!defined('DB_HOST')) define('DB_HOST', 'localhost');
if (!defined('DB_NAME')) define('DB_NAME', 'unique_chat');
if (!defined('DB_USER')) define('DB_USER', 'unique_chat');
if (!defined('DB_PASS')) define('DB_PASS', '');

define('APP_NAME', 'Unique Chat');
define('APP_VERSION', '1.0.0');
define('APP_REPO', 'https://github.com/ArshiaRahnama/Unique-Chat');
define('APP_DEBUG', false);

define('UPLOAD_DIR', __DIR__ . '/uploads');
define('UPLOAD_URL', 'uploads');
define('MAX_UPLOAD_BYTES', 60 * 1024 * 1024);

if (APP_DEBUG) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(E_ALL);
    ini_set('display_errors', '0');
}
date_default_timezone_set('Asia/Tehran');

set_exception_handler(function (Throwable $e) {
    error_log('[unique-chat] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) http_response_code(500);
    if (isset($_GET['action']) || isset($_POST['action']) || isset($_GET['api'])) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'server_error', 'message' => 'خطای داخلی سرور؛ دوباره تلاش کنید.'], JSON_UNESCAPED_UNICODE);
    } else {
        echo 'خطای داخلی سرور. لطفاً چند لحظه بعد دوباره تلاش کنید.';
    }
});
mb_internal_encoding('UTF-8');

//  هدرهای امنیتی HTTP (روی همه‌ی پاسخ‌های index.php / auth.php / admin.php)
$csp = "default-src 'self'; "
     . "script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; "
     . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
     . "font-src 'self' https://fonts.gstatic.com; "
     . "img-src 'self' data: blob: https://cdnjs.cloudflare.com; "
     . "media-src 'self' blob:; "
     . "connect-src *; "
     . "frame-src https:; "
     . "frame-ancestors 'self'; "
     . "object-src 'none'; "
     . "base-uri 'self'; "
     . "form-action 'self'";
if (PHP_SAPI !== 'cli' && !defined('IS_BOT_API') && extension_loaded('zlib') && !ini_get('zlib.output_compression')
    && stripos($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') !== false && !headers_sent()
    && (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET')) {
    $__act = (string) ($_GET['action'] ?? '');
    if ($__act === '' || in_array($__act, ['get_chats', 'get_messages', 'get_sticker_packs'], true)) {
        if (!in_array('ob_gzhandler', ob_list_handlers(), true)) ob_start('ob_gzhandler');
    }
}
header("Content-Security-Policy: $csp");
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(self), camera=(self), microphone=(self)');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

if (session_status() === PHP_SESSION_NONE) {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_name(defined('IS_ADMIN_PANEL') ? 'unique_chat_admin_sess' : 'unique_chat_sess');
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 30,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    if (DB_NAME === 'CHANGE_ME_DB_NAME' || DB_USER === 'CHANGE_ME_DB_USER') {
        friendly_fatal(
            'راه‌اندازی اولیه لازم است',
            'برای شروع، فایل <code>config.php</code> را باز کنید و مقادیر DB_HOST، DB_NAME، DB_USER و DB_PASS را با اطلاعات پایگاه‌داده MySQL هاست خودتان جایگزین کنید. یک دیتابیس خالی با کاراکتر ست utf8mb4 در پنل هاست خود بسازید و مشخصاتش را همان‌جا وارد کنید. بعد از این کار همه جدول‌ها به‌صورت خودکار ساخته می‌شوند.'
        );
    }

    try {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
        try { $pdo->exec("SET time_zone = '" . date('P') . "'"); } catch (Throwable $e) {  }
    } catch (PDOException $e) {
        friendly_fatal(
            'اتصال به پایگاه داده ناموفق بود',
            (APP_DEBUG ? 'پیام خطا: ' . h($e->getMessage()) . '<br>' : '') . 'لطفاً مقادیر DB_HOST، DB_NAME، DB_USER و DB_PASS را در فایل config.php بررسی کنید.'
        );
    }
    try {
        migrate($pdo);
        upgrade_schema($pdo);
        upgrade_schema_v3($pdo);
        upgrade_schema_v4($pdo);
        upgrade_schema_v5($pdo);
        upgrade_schema_v6($pdo);
        upgrade_schema_v7($pdo);
        upgrade_schema_v8($pdo);
        upgrade_schema_v9($pdo);
        upgrade_schema_v11($pdo);
        upgrade_schema_v12($pdo);
        upgrade_schema_v13($pdo);
        upgrade_schema_v14($pdo);
        upgrade_schema_v15($pdo);
        upgrade_schema_v16($pdo);
        upgrade_schema_v17($pdo);
        upgrade_schema_v18($pdo);
        upgrade_schema_v19($pdo);
        upgrade_schema_v20($pdo);
        upgrade_schema_v21($pdo);
        upgrade_schema_v22($pdo);
        upgrade_schema_v23($pdo);
    upgrade_schema_v24($pdo);
    upgrade_schema_v25($pdo);
    upgrade_schema_v26($pdo);
    upgrade_schema_v27($pdo);
    upgrade_schema_v28($pdo);
    upgrade_schema_v29($pdo);
    upgrade_schema_pro_groups($pdo);
        upgrade_schema_hardening($pdo);
        upgrade_schema_oauth($pdo);
    } catch (PDOException $e) {
        friendly_fatal(
            'ساخت جدول‌های پایگاه داده ناموفق بود',
            'پیام خطا: ' . h($e->getMessage()) . '<br>احتمالاً کاربر دیتابیسی که در config.php وارد کرده‌اید دسترسی CREATE TABLE / ALTER TABLE ندارد. از پنل هاست خود مطمئن شوید این کاربر روی این دیتابیس دسترسی کامل دارد.'
        );
    }
    return $pdo;
}

function friendly_fatal(string $title, string $body): void {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>' . h($title) . '</title>
    <style>
      body{font-family:Tahoma,Arial,sans-serif;background:#f0f2f5;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:20px}
      .box{background:#fff;border-radius:14px;padding:32px;max-width:520px;box-shadow:0 8px 30px rgba(0,0,0,.12);text-align:right}
      h1{font-size:19px;margin:0 0 14px;color:#c0392b}
      p{font-size:14.5px;line-height:2;color:#444}
      code{background:#f0f2f5;padding:2px 6px;border-radius:5px;direction:ltr;display:inline-block}
    </style></head><body><div class="box"><h1>⚠️ ' . h($title) . '</h1><p>' . $body . '</p></div></body></html>';
    exit;
}

function migrate(PDO $pdo): void {
    $exists = $pdo->query("SHOW TABLES LIKE 'settings'")->rowCount() > 0;
    if ($exists) return;

    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        phone VARCHAR(15) NOT NULL UNIQUE,
        username VARCHAR(30) NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL DEFAULT '',
        full_name VARCHAR(100) NOT NULL DEFAULT '',
        bio VARCHAR(200) NOT NULL DEFAULT '',
        avatar_color VARCHAR(7) NOT NULL DEFAULT '#4aa3f0',
        avatar_photo VARCHAR(255) NULL,
        theme_accent VARCHAR(10) NOT NULL DEFAULT 'gold',
        theme_mode VARCHAR(10) NOT NULL DEFAULT 'light',
        theme_auto TINYINT(1) NOT NULL DEFAULT 0,
        is_banned TINYINT(1) NOT NULL DEFAULT 0,
        is_verified TINYINT(1) NOT NULL DEFAULT 0,
        last_seen_privacy VARCHAR(10) NOT NULL DEFAULT 'everyone',
        avatar_privacy VARCHAR(10) NOT NULL DEFAULT 'everyone',
        notif_sound TINYINT(1) NOT NULL DEFAULT 1,
        notif_preview TINYINT(1) NOT NULL DEFAULT 1,
        mute_all TINYINT(1) NOT NULL DEFAULT 0,
        font_size VARCHAR(10) NOT NULL DEFAULT 'medium',
        wallpaper VARCHAR(20) NOT NULL DEFAULT 'default',
        auto_download_media TINYINT(1) NOT NULL DEFAULT 1,
        last_seen DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS otp_codes (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        phone VARCHAR(15) NOT NULL,
        code VARCHAR(10) NOT NULL,
        purpose VARCHAR(20) NOT NULL DEFAULT 'login',
        attempts INT UNSIGNED NOT NULL DEFAULT 0,
        is_used TINYINT(1) NOT NULL DEFAULT 0,
        send_status VARCHAR(20) NOT NULL DEFAULT '',
        send_info TEXT NULL,
        expires_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX(phone)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS conversations (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        type VARCHAR(10) NOT NULL DEFAULT 'private',
        is_saved TINYINT(1) NOT NULL DEFAULT 0,
        title VARCHAR(100) NULL,
        description VARCHAR(300) NULL,
        avatar_color VARCHAR(7) NOT NULL DEFAULT '#9b6ee6',
        created_by INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS conversation_members (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        conversation_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        role VARCHAR(10) NOT NULL DEFAULT 'member',
        is_pinned TINYINT(1) NOT NULL DEFAULT 0,
        is_muted TINYINT(1) NOT NULL DEFAULT 0,
        is_hidden TINYINT(1) NOT NULL DEFAULT 0,
        last_read_message_id INT UNSIGNED NOT NULL DEFAULT 0,
        typing_until DATETIME NULL DEFAULT NULL,
        joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_member (conversation_id, user_id),
        INDEX(user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS messages (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        conversation_id INT UNSIGNED NOT NULL,
        sender_id INT UNSIGNED NOT NULL,
        type VARCHAR(12) NOT NULL DEFAULT 'text',
        body TEXT NULL,
        file_path VARCHAR(255) NULL,
        file_name VARCHAR(255) NULL,
        file_size INT UNSIGNED NULL,
        thumb_path VARCHAR(255) NULL,
        duration_seconds INT UNSIGNED NULL,
        is_round TINYINT(1) NOT NULL DEFAULT 0,
        lat DECIMAL(10,7) NULL,
        lng DECIMAL(10,7) NULL,
        reply_to_id INT UNSIGNED NULL,
        is_edited TINYINT(1) NOT NULL DEFAULT 0,
        forwarded_from VARCHAR(100) NULL,
        call_type VARCHAR(10) NULL,
        call_outcome VARCHAR(12) NULL,
        call_duration INT UNSIGNED NULL,
        is_deleted TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX(conversation_id),
        INDEX(created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS message_reactions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        message_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        emoji VARCHAR(8) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_reaction (message_id, user_id),
        INDEX(message_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS starred_messages (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        message_id INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_star (user_id, message_id),
        INDEX(user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS blocks (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        blocker_id INT UNSIGNED NOT NULL,
        blocked_id INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_block (blocker_id, blocked_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS calls (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        conversation_id INT UNSIGNED NOT NULL,
        caller_id INT UNSIGNED NOT NULL,
        callee_id INT UNSIGNED NOT NULL,
        type VARCHAR(10) NOT NULL DEFAULT 'voice',
        status VARCHAR(12) NOT NULL DEFAULT 'ringing',
        offer_sdp MEDIUMTEXT NULL,
        answer_sdp MEDIUMTEXT NULL,
        started_at DATETIME NULL,
        ended_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX(callee_id), INDEX(caller_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS call_ice_candidates (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        call_id INT UNSIGNED NOT NULL,
        from_user_id INT UNSIGNED NOT NULL,
        candidate TEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX(call_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        name VARCHAR(80) PRIMARY KEY,
        value TEXT NULL,
        grp VARCHAR(30) NOT NULL DEFAULT 'general'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS admins (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(50) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // ادمین پیش‌فرض — حتماً بلافاصله بعد از اولین ورود رمز عبور را عوض کنید
    $stmt = $pdo->prepare("INSERT INTO admins (username, password_hash) VALUES (?, ?)");
    $stmt->execute(['admin', password_hash('admin123', PASSWORD_DEFAULT)]);

    seed_default_settings($pdo);
    $stmt = $pdo->prepare("INSERT IGNORE INTO settings (name, value, grp) VALUES ('schema_version', '2', 'internal')");
    $stmt->execute();
}

function seed_default_settings(PDO $pdo): void {
    $defaults = default_settings();
    $stmt = $pdo->prepare("INSERT IGNORE INTO settings (name, value, grp) VALUES (?, ?, ?)");
    foreach ($defaults as $key => $row) {
        $stmt->execute([$key, $row[0], $row[1]]);
    }
}

function upgrade_schema(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 2) return;

    add_column_if_missing($pdo, 'users', 'is_verified', 'is_verified TINYINT(1) NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'users', 'theme_auto', 'theme_auto TINYINT(1) NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'conversations', 'description', 'description VARCHAR(300) NULL');
    add_column_if_missing($pdo, 'messages', 'reply_to_id', 'reply_to_id INT UNSIGNED NULL');
    add_column_if_missing($pdo, 'messages', 'is_edited', 'is_edited TINYINT(1) NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'messages', 'forwarded_from', 'forwarded_from VARCHAR(100) NULL');
    add_column_if_missing($pdo, 'messages', 'call_type', 'call_type VARCHAR(10) NULL');
    add_column_if_missing($pdo, 'messages', 'call_outcome', 'call_outcome VARCHAR(12) NULL');
    add_column_if_missing($pdo, 'messages', 'call_duration', 'call_duration INT UNSIGNED NULL');

    $pdo->exec("CREATE TABLE IF NOT EXISTS message_reactions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        message_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        emoji VARCHAR(8) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_reaction (message_id, user_id),
        INDEX(message_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS starred_messages (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        message_id INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_star (user_id, message_id),
        INDEX(user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS blocks (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        blocker_id INT UNSIGNED NOT NULL,
        blocked_id INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_block (blocker_id, blocked_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS calls (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        conversation_id INT UNSIGNED NOT NULL,
        caller_id INT UNSIGNED NOT NULL,
        callee_id INT UNSIGNED NOT NULL,
        type VARCHAR(10) NOT NULL DEFAULT 'voice',
        status VARCHAR(12) NOT NULL DEFAULT 'ringing',
        offer_sdp MEDIUMTEXT NULL,
        answer_sdp MEDIUMTEXT NULL,
        started_at DATETIME NULL,
        ended_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX(callee_id), INDEX(caller_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS call_ice_candidates (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        call_id INT UNSIGNED NOT NULL,
        from_user_id INT UNSIGNED NOT NULL,
        candidate TEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX(call_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    seed_default_settings($pdo);
    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '2', 'internal')
        ON DUPLICATE KEY UPDATE value = '2'");
    $stmt->execute();
}

function add_column_if_missing(PDO $pdo, string $table, string $column, string $definition): void {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->execute([$table, $column]);
    if ((int) $stmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN $definition");
    }
}

function add_index_if_missing(PDO $pdo, string $table, string $indexName, string $definition): void {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");
    $stmt->execute([$table, $indexName]);
    if ((int) $stmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `$table` ADD $definition");
    }
}

function upgrade_schema_v3(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 3) return;

    add_column_if_missing($pdo, 'users', 'last_seen_privacy', "last_seen_privacy VARCHAR(10) NOT NULL DEFAULT 'everyone'");
    add_column_if_missing($pdo, 'users', 'avatar_privacy', "avatar_privacy VARCHAR(10) NOT NULL DEFAULT 'everyone'");
    add_column_if_missing($pdo, 'users', 'notif_sound', 'notif_sound TINYINT(1) NOT NULL DEFAULT 1');
    add_column_if_missing($pdo, 'users', 'notif_preview', 'notif_preview TINYINT(1) NOT NULL DEFAULT 1');
    add_column_if_missing($pdo, 'users', 'mute_all', 'mute_all TINYINT(1) NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'users', 'font_size', "font_size VARCHAR(10) NOT NULL DEFAULT 'medium'");
    add_column_if_missing($pdo, 'users', 'wallpaper', "wallpaper VARCHAR(20) NOT NULL DEFAULT 'default'");
    add_column_if_missing($pdo, 'users', 'auto_download_media', 'auto_download_media TINYINT(1) NOT NULL DEFAULT 1');

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '3', 'internal')
        ON DUPLICATE KEY UPDATE value = '3'");
    $stmt->execute();
}

function upgrade_schema_v4(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 4) return;

    add_column_if_missing($pdo, 'users', 'username', 'username VARCHAR(30) NULL');
    add_column_if_missing($pdo, 'users', 'password_hash', "password_hash VARCHAR(255) NOT NULL DEFAULT ''");

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'username'");
    $stmt->execute();
    if ((int) $stmt->fetchColumn() === 0) {
        try { $pdo->exec("ALTER TABLE users ADD UNIQUE KEY username (username)"); } catch (\Throwable $e) {  }
    }

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '4', 'internal')
        ON DUPLICATE KEY UPDATE value = '4'");
    $stmt->execute();
}

function upgrade_schema_v5(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 5) return;

    $pdo->exec("CREATE TABLE IF NOT EXISTS profile_photos (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        file_path VARCHAR(255) NOT NULL,
        is_main TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    add_column_if_missing($pdo, 'users', 'avatar_photo', 'avatar_photo VARCHAR(255) NULL');

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '5', 'internal')
        ON DUPLICATE KEY UPDATE value = '5'");
    $stmt->execute();
}

function upgrade_schema_v6(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 6) return;

    $pdo->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        endpoint VARCHAR(500) NOT NULL,
        p256dh VARCHAR(255) NOT NULL,
        auth VARCHAR(255) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_endpoint (endpoint(191)),
        INDEX idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '6', 'internal')
        ON DUPLICATE KEY UPDATE value = '6'");
    $stmt->execute();
}

function ensure_vapid_keys(): array {
    $pdo = db();
    $stmt = $pdo->prepare("SELECT name, value FROM settings WHERE name IN ('vapid_public_key', 'vapid_private_key_pem')");
    $stmt->execute();
    $rows = [];
    foreach ($stmt->fetchAll() as $r) $rows[$r['name']] = $r['value'];

    if (!empty($rows['vapid_public_key']) && !empty($rows['vapid_private_key_pem'])) {
        return ['public' => $rows['vapid_public_key'], 'private_pem' => $rows['vapid_private_key_pem']];
    }

    $res = openssl_pkey_new([
        'curve_name' => 'prime256v1',
        'private_key_type' => OPENSSL_KEYTYPE_EC,
    ]);
    if (!$res) {
        throw new RuntimeException('امکان ساخت کلید VAPID وجود ندارد (پسوند openssl فعال نیست).');
    }
    openssl_pkey_export($res, $privPem);
    $details = openssl_pkey_get_details($res);
    $x = $details['ec']['x'];
    $y = $details['ec']['y'];

    $pubRaw = "\x04" . str_pad($x, 32, "\x00", STR_PAD_LEFT) . str_pad($y, 32, "\x00", STR_PAD_LEFT);
    $pub = base64url_encode($pubRaw);

    $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('vapid_public_key', ?, 'push') ON DUPLICATE KEY UPDATE value = value")->execute([$pub]);
    $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('vapid_private_key_pem', ?, 'push') ON DUPLICATE KEY UPDATE value = value")->execute([$privPem]);

    $stmt = $pdo->prepare("SELECT name, value FROM settings WHERE name IN ('vapid_public_key', 'vapid_private_key_pem')");
    $stmt->execute();
    $rows = [];
    foreach ($stmt->fetchAll() as $r) $rows[$r['name']] = $r['value'];

    return ['public' => $rows['vapid_public_key'], 'private_pem' => $rows['vapid_private_key_pem']];
}

function base64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}
function base64url_decode(string $data): string {
    $data = strtr($data, '-_', '+/');
    $pad = strlen($data) % 4;
    if ($pad) $data .= str_repeat('=', 4 - $pad);
    return base64_decode($data);
}

const EC_P256_SPKI_PREFIX_HEX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

function ec_pem_from_raw_public(string $rawPub): string {
    $prefix = hex2bin(EC_P256_SPKI_PREFIX_HEX);
    $der = $prefix . $rawPub;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64) . "-----END PUBLIC KEY-----\n";
}

function hkdf_expand_sha256(string $prk, string $info, int $length): string {
    $t = '';
    $okm = '';
    $i = 1;
    while (strlen($okm) < $length) {
        $t = hash_hmac('sha256', $t . $info . chr($i), $prk, true);
        $okm .= $t;
        $i++;
    }
    return substr($okm, 0, $length);
}

function der_ecdsa_signature_to_raw(string $der, int $keySize): string {
    $offset = 1;
    $len = ord($der[$offset]);
    $offset++;
    if ($len & 0x80) {
        throw new RuntimeException('طول DER به فرم بلند بود (غیرمنتظره برای امضای P-256)');
    }
    if (ord($der[$offset]) !== 0x02) throw new RuntimeException('INTEGER r یافت نشد');
    $offset++;
    $rLen = ord($der[$offset]);
    $offset++;
    $r = substr($der, $offset, $rLen);
    $offset += $rLen;
    if (ord($der[$offset]) !== 0x02) throw new RuntimeException('INTEGER s یافت نشد');
    $offset++;
    $sLen = ord($der[$offset]);
    $offset++;
    $s = substr($der, $offset, $sLen);

    $r = ltrim($r, "\x00");
    $s = ltrim($s, "\x00");
    $r = str_pad($r, $keySize, "\x00", STR_PAD_LEFT);
    $s = str_pad($s, $keySize, "\x00", STR_PAD_LEFT);
    return $r . $s;
}

function vapid_jwt(string $audience): string {
    $keys = ensure_vapid_keys();
    $header = base64url_encode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $payload = base64url_encode(json_encode([
        'aud' => $audience,
        'exp' => time() + 12 * 3600,
        'sub' => setting('vapid_subject', 'mailto:admin@example.com'),
    ]));
    $unsigned = $header . '.' . $payload;

    $pkey = openssl_pkey_get_private($keys['private_pem']);
    if (!$pkey) throw new RuntimeException('کلید خصوصی VAPID نامعتبر است.');
    openssl_sign($unsigned, $der, $pkey, OPENSSL_ALGO_SHA256);
    $raw = der_ecdsa_signature_to_raw($der, 32);

    return $unsigned . '.' . base64url_encode($raw);
}

function web_push_encrypt_payload(string $plaintext, string $p256dhB64, string $authB64): string {
    if (!function_exists('openssl_pkey_derive')) {
        throw new RuntimeException('این قابلیت به PHP نسخه ۸.۱ یا بالاتر نیاز دارد (تابع openssl_pkey_derive).');
    }
    $clientPubRaw = base64url_decode($p256dhB64);
    $authSecret = base64url_decode($authB64);
    if (strlen($clientPubRaw) !== 65 || strlen($authSecret) !== 16) {
        throw new RuntimeException('کلیدهای سابسکریپشن نامعتبرند.');
    }

    $asRes = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $asDet = openssl_pkey_get_details($asRes);
    $asPubRaw = "\x04" . str_pad($asDet['ec']['x'], 32, "\x00", STR_PAD_LEFT) . str_pad($asDet['ec']['y'], 32, "\x00", STR_PAD_LEFT);

    $clientPubKey = openssl_pkey_get_public(ec_pem_from_raw_public($clientPubRaw));
    $sharedSecret = openssl_pkey_derive($clientPubKey, $asRes, 32);

    $prk = hash_hmac('sha256', $sharedSecret, $authSecret, true);
    $keyInfo = "WebPush: info\x00" . $clientPubRaw . $asPubRaw;
    $ikm = hkdf_expand_sha256($prk, $keyInfo, 32);

    $salt = random_bytes(16);
    $prk2 = hash_hmac('sha256', $ikm, $salt, true);
    $cek = hkdf_expand_sha256($prk2, "Content-Encoding: aes128gcm\x00", 16);
    $nonce = hkdf_expand_sha256($prk2, "Content-Encoding: nonce\x00", 12);

    $padded = $plaintext . "\x02";
    $tag = '';
    $ciphertext = openssl_encrypt($padded, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);

    $rs = 4096;
    $header = $salt . pack('N', $rs) . chr(strlen($asPubRaw)) . $asPubRaw;
    return $header . $ciphertext . $tag;
}

/** دامنه را resolve می‌کند؛ فقط اگر همهٔ IPها عمومی باشند مقدار «host:port:ip» برای CURLOPT_RESOLVE برمی‌گرداند (ضد SSRF و DNS-rebinding). */
function host_pin_public(string $host, int $port = 443): ?string {
    $host = strtolower(trim($host));
    if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) return null;
    $ips = @gethostbynamel($host) ?: [];
    if (!$ips) return null;
    foreach ($ips as $ip) if (!is_public_ip($ip)) return null;
    return $host . ':' . $port . ':' . $ips[0];
}
function push_endpoint_syntax_ok(string $u): bool {
    if (strlen($u) > 600 || !preg_match('#^https://#i', $u)) return false;
    $p = parse_url($u);
    if (!$p || empty($p['host']) || isset($p['user']) || isset($p['pass'])) return false;
    if (isset($p['port']) && (int) $p['port'] !== 443) return false;
    $h = strtolower((string) $p['host']);
    if (filter_var(trim($h, '[]'), FILTER_VALIDATE_IP) || $h === 'localhost' || !str_contains($h, '.')) return false;
    if (preg_match('/\.(local|internal|localhost|lan|home|corp)$/', $h)) return false;
    return true;
}
/** هنگام ارسال: دامنه باید فقط به IP عمومی ختم شود؛ IP اول برای curl پین می‌شود (ضد SSRF و DNS-rebinding). */
function push_endpoint_pin(string $u): ?string {
    if (!push_endpoint_syntax_ok($u)) return null;
    return host_pin_public((string) parse_url($u, PHP_URL_HOST), 443);
}
function web_push_prepare(array $subscription, array $payload, int $ttl = 2419200, array $opts = []) {
    try {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $encrypted = web_push_encrypt_payload($body, $subscription['p256dh'], $subscription['auth']);

        $urlParts = parse_url($subscription['endpoint']);
        $audience = ($urlParts['scheme'] ?? 'https') . '://' . ($urlParts['host'] ?? '') . (isset($urlParts['port']) ? ':' . $urlParts['port'] : '');
        $jwt = vapid_jwt($audience);
        $vapidKeys = ensure_vapid_keys();

        $headers = [
            'Content-Encoding: aes128gcm',
            'Content-Type: application/octet-stream',
            'Content-Length: ' . strlen($encrypted),
            'TTL: ' . $ttl,
            'Urgency: ' . (in_array(($opts['urgency'] ?? 'high'), ['very-low','low','normal','high'], true) ? $opts['urgency'] ?? 'high' : 'high'),
            'Authorization: vapid t=' . $jwt . ', k=' . $vapidKeys['public'],
        ];
        if (!empty($opts['topic'])) {
            $headers[] = 'Topic: ' . rtrim(strtr(base64_encode(substr(hash('sha256', (string) $opts['topic'], true), 0, 16)), '+/', '-_'), '=');
        }

        $pin = push_endpoint_pin((string) $subscription['endpoint']);
        if ($pin === null) return null;   // آدرس غیرمجاز (SSRF) ← ارسال نمی‌شود
        $ch = curl_init($subscription['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $encrypted,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$pin],
        ]);
        return $ch;
    } catch (\Throwable $e) {
        return null;
    }
}

function send_web_push(array $subscription, array $payload, int $ttl = 2419200, array $opts = []): array {
    $ch = web_push_prepare($subscription, $payload, $ttl, $opts);
    if (!$ch) return ['ok' => false, 'status' => 0, 'error' => 'prepare_failed', 'gone' => false];
    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'error' => $err, 'gone' => in_array($status, [404, 410], true)];
}

function notify_user_push(int $userId, array $payload, array $opts = []): void {
    if (!isset($GLOBALS['__push_queue'])) $GLOBALS['__push_queue'] = [];
    $GLOBALS['__push_queue'][] = [$userId, $payload, $opts];
    static $registered = false;
    if (!$registered) { $registered = true; register_shutdown_function('flush_push_queue'); }
}

function flush_push_queue(): void {
    $queue = $GLOBALS['__push_queue'] ?? [];
    $GLOBALS['__push_queue'] = [];
    if (!$queue) return;
    if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
    elseif (function_exists('litespeed_finish_request')) { @litespeed_finish_request(); }
    ignore_user_abort(true);
    @set_time_limit(40);
    try {
        $pdo = db();
        $mh = curl_multi_init();
        $handles = [];
        $sel = $pdo->prepare("SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = ?");
        foreach ($queue as [$uid, $payload, $opts]) {
            $sel->execute([$uid]);
            foreach ($sel->fetchAll() as $sub) {
                $ttl = (int) ($opts['ttl'] ?? 2419200);
                $ch = web_push_prepare(['endpoint' => $sub['endpoint'], 'p256dh' => $sub['p256dh'], 'auth' => $sub['auth']], $payload, $ttl, $opts);
                if (!$ch) continue;
                curl_multi_add_handle($mh, $ch);
                $handles[] = [$ch, (int) $sub['id']];
            }
        }
        $running = 0;
        do {
            curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 0.5);
        } while ($running > 0);
        $del = $pdo->prepare("DELETE FROM push_subscriptions WHERE id = ?");
        foreach ($handles as [$ch, $subId]) {
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (in_array($status, [404, 410], true)) $del->execute([$subId]);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
    } catch (\Throwable $e) { /* پوش نباید هرگز مانع کار اصلی شود */ }
}

function push_secret(): string {
    $pdo = db();
    $q = $pdo->prepare("SELECT value FROM settings WHERE name = 'push_secret' LIMIT 1");
    $q->execute();
    $v = (string) $q->fetchColumn();
    if ($v !== '') return $v;
    $v = bin2hex(random_bytes(24));
    $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('push_secret', ?, 'push') ON DUPLICATE KEY UPDATE value = value")->execute([$v]);
    $q->execute();
    return (string) ($q->fetchColumn() ?: $v);
}
function push_call_token(int $callId, int $userId): string {
    return hash_hmac('sha256', $callId . '|' . $userId, push_secret());
}

function push_incoming_call(PDO $pdo, int $callId, int $callerId, int $calleeId, int $convId, string $type): void {
    $st = $pdo->prepare("SELECT full_name FROM users WHERE id = ? LIMIT 1"); $st->execute([$callerId]);
    $callerName = (string) ($st->fetchColumn() ?: 'ناشناس');
    $mu = $pdo->prepare("SELECT mute_all FROM users WHERE id = ? LIMIT 1"); $mu->execute([$calleeId]);
    if ((int) $mu->fetchColumn() === 1) return;
    $label = $type === 'video' ? 'تماس تصویری ورودی' : 'تماس صوتی ورودی';
    notify_user_push($calleeId, [
        'type' => 'call', 'title' => $callerName, 'body' => $label,
        'url' => 'index.php?conv=' . $convId . '&call=' . $callId,
        'tag' => 'call-' . $callId, 'convId' => $convId, 'callId' => $callId,
        'video' => $type === 'video', 'token' => push_call_token($callId, $calleeId), 'ts' => time(),
    ], ['ttl' => 45, 'urgency' => 'high', 'topic' => 'call-' . $callId]);
}
function push_call_cancel(int $callId, int $calleeId, string $callerName = ''): void {
    notify_user_push($calleeId, [
        'type' => 'call-cancel', 'title' => 'تماس پایان یافت', 'body' => $callerName,
        'tag' => 'call-' . $callId, 'callId' => $callId, 'ts' => time(),
    ], ['ttl' => 60, 'urgency' => 'high', 'topic' => 'call-' . $callId . '-end']);
}
function upgrade_schema_v7(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 7) return;

    $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        type VARCHAR(20) NOT NULL,
        title VARCHAR(150) NOT NULL,
        body VARCHAR(300) NOT NULL DEFAULT '',
        conversation_id INT UNSIGNED NULL,
        actor_id INT UNSIGNED NULL,
        is_read TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_read (user_id, is_read),
        INDEX idx_user_created (user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '7', 'internal')
        ON DUPLICATE KEY UPDATE value = '7'");
    $stmt->execute();
}

function upgrade_schema_v8(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 8) return;

    add_column_if_missing($pdo, 'messages', 'thumb_path', 'thumb_path VARCHAR(255) NULL');
    add_column_if_missing($pdo, 'messages', 'duration_seconds', 'duration_seconds INT UNSIGNED NULL');

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '8', 'internal')
        ON DUPLICATE KEY UPDATE value = '8'");
    $stmt->execute();
}

function upgrade_schema_v9(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 9) return;

    add_column_if_missing($pdo, 'messages', 'is_round', 'is_round TINYINT(1) NOT NULL DEFAULT 0');

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '9', 'internal')
        ON DUPLICATE KEY UPDATE value = '9'");
    $stmt->execute();
}

function upgrade_schema_v11(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 11) return;

    $pdo->exec("DROP TABLE IF EXISTS explore_likes");
    $pdo->exec("DROP TABLE IF EXISTS explore_posts");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '11', 'internal')
        ON DUPLICATE KEY UPDATE value = '11'");
    $stmt->execute();
}

function upgrade_schema_v12(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 12) return;

    add_column_if_missing($pdo, 'otp_codes', 'mailx_email', "mailx_email VARCHAR(120) NULL");
    add_column_if_missing($pdo, 'users', 'mailx_email', "mailx_email VARCHAR(120) NULL");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '12', 'internal')
        ON DUPLICATE KEY UPDATE value = '12'");
    $stmt->execute();
}

function upgrade_schema_v13(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 13) return;

    add_column_if_missing($pdo, 'conversations', 'invite_code', "invite_code VARCHAR(20) NULL UNIQUE");
    add_column_if_missing($pdo, 'conversations', 'invite_enabled', "invite_enabled TINYINT(1) NOT NULL DEFAULT 1");
    add_column_if_missing($pdo, 'conversations', 'is_public', "is_public TINYINT(1) NOT NULL DEFAULT 0");
    add_column_if_missing($pdo, 'conversations', 'slow_mode_seconds', "slow_mode_seconds INT UNSIGNED NOT NULL DEFAULT 0");

    $pdo->exec("CREATE TABLE IF NOT EXISTS reports (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        reporter_id INT UNSIGNED NOT NULL,
        target_type VARCHAR(20) NOT NULL,
        target_user_id INT UNSIGNED NULL,
        conversation_id INT UNSIGNED NULL,
        message_id INT UNSIGNED NULL,
        reason VARCHAR(40) NOT NULL,
        details VARCHAR(500) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '13', 'internal')
        ON DUPLICATE KEY UPDATE value = '13'");
    $stmt->execute();
}

function upgrade_schema_v14(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 14) return;

    add_column_if_missing($pdo, 'messages', 'self_destruct_seconds', "self_destruct_seconds INT UNSIGNED NOT NULL DEFAULT 0");
    add_column_if_missing($pdo, 'messages', 'destruct_at', "destruct_at DATETIME NULL");

    add_column_if_missing($pdo, 'messages', 'scheduled_at', "scheduled_at DATETIME NULL");
    add_column_if_missing($pdo, 'messages', 'is_scheduled', "is_scheduled TINYINT(1) NOT NULL DEFAULT 0");

    $pdo->exec("CREATE TABLE IF NOT EXISTS poll_options (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        message_id INT UNSIGNED NOT NULL,
        option_text VARCHAR(120) NOT NULL,
        sort_order INT UNSIGNED NOT NULL DEFAULT 0,
        INDEX idx_message (message_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS poll_votes (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        poll_option_id INT UNSIGNED NOT NULL,
        message_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_vote (message_id, user_id),
        INDEX idx_option (poll_option_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    add_column_if_missing($pdo, 'messages', 'poll_question', "poll_question VARCHAR(300) NULL");
    add_column_if_missing($pdo, 'messages', 'poll_closed', "poll_closed TINYINT(1) NOT NULL DEFAULT 0");

    add_column_if_missing($pdo, 'users', 'app_lock_pin_hash', "app_lock_pin_hash VARCHAR(255) NULL");

    $pdo->exec("CREATE TABLE IF NOT EXISTS user_sessions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        session_token VARCHAR(64) NOT NULL UNIQUE,
        device_label VARCHAR(150) NULL,
        ip_address VARCHAR(45) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_active_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '14', 'internal')
        ON DUPLICATE KEY UPDATE value = '14'");
    $stmt->execute();
}

function upgrade_schema_v15(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 15) return;

    add_column_if_missing($pdo, 'messages', 'live_until', "live_until DATETIME NULL");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '15', 'internal')
        ON DUPLICATE KEY UPDATE value = '15'");
    $stmt->execute();
}

function upgrade_schema_v16(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 16) return;

    add_column_if_missing($pdo, 'conversations', 'username', "username VARCHAR(32) NULL");
    add_column_if_missing($pdo, 'conversations', 'pinned_message_id', "pinned_message_id INT UNSIGNED NULL");

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'conversations' AND INDEX_NAME = 'username'");
    $stmt->execute();
    if ((int) $stmt->fetchColumn() === 0) {
        try { $pdo->exec("ALTER TABLE conversations ADD UNIQUE KEY username (username)"); } catch (\Throwable $e) {  }
    }

    add_column_if_missing($pdo, 'conversation_members', 'perm_add_members', 'perm_add_members TINYINT(1) NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'conversation_members', 'perm_pin', 'perm_pin TINYINT(1) NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'conversation_members', 'perm_delete_others', 'perm_delete_others TINYINT(1) NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'conversation_members', 'perm_edit_info', 'perm_edit_info TINYINT(1) NOT NULL DEFAULT 0');

    $pdo->exec("UPDATE conversation_members SET perm_add_members = 1, perm_pin = 1, perm_delete_others = 1, perm_edit_info = 1 WHERE role = 'moderator'");

    $pdo->exec("CREATE TABLE IF NOT EXISTS message_views (
        message_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (message_id, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS group_admin_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        conversation_id INT UNSIGNED NOT NULL,
        actor_id INT UNSIGNED NOT NULL,
        action VARCHAR(30) NOT NULL,
        target_id INT UNSIGNED NULL,
        meta VARCHAR(300) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_conv (conversation_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '16', 'internal')
        ON DUPLICATE KEY UPDATE value = '16'");
    $stmt->execute();
}

function upgrade_schema_v17(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 17) return;

    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(40) NOT NULL,
        ip VARCHAR(45) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_username (username, created_at),
        INDEX idx_ip (ip, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '17', 'internal')
        ON DUPLICATE KEY UPDATE value = '17'");
    $stmt->execute();
}

function upgrade_schema_v18(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 18) return;

    $pdo->exec("CREATE TABLE IF NOT EXISTS message_hidden_for_me (
        message_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (message_id, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '18', 'internal')
        ON DUPLICATE KEY UPDATE value = '18'");
    $stmt->execute();
}

/**
 * ارتقای امنیت/کارایی (مستقل از schema_version): ستون IP برای کدهای OTP تا بشود محدودیت نرخ
 * بر اساس IP هم اعمال کرد، و ایندکس‌هایی که کوئری‌های پرتکرار (آنتی‌اسپم، آنلاین‌ها) لازم دارند.
 */
function upgrade_schema_hardening(PDO $pdo): void {
    if (setting('hardening_v1', '0') === '1') return;
    add_column_if_missing($pdo, 'otp_codes', 'ip', "ip VARCHAR(45) NOT NULL DEFAULT ''");
    add_index_if_missing($pdo, 'otp_codes', 'idx_ip_created', 'INDEX idx_ip_created (ip, created_at)');
    add_index_if_missing($pdo, 'messages', 'idx_sender_created', 'INDEX idx_sender_created (sender_id, created_at)');
    add_index_if_missing($pdo, 'users', 'idx_last_seen', 'INDEX idx_last_seen (last_seen)');
    add_column_if_missing($pdo, 'conversation_members', 'is_archived', 'is_archived TINYINT(1) NOT NULL DEFAULT 0');
    set_setting('hardening_v1', '1', 'internal');
}

function upgrade_schema_oauth(PDO $pdo): void {
    if (setting('oauth_v1', '0') === '1') return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS oauth_identities (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        provider VARCHAR(16) NOT NULL,
        provider_uid VARCHAR(64) NOT NULL,
        email VARCHAR(190) NULL,
        display_name VARCHAR(80) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_login_at DATETIME NULL,
        UNIQUE KEY uq_provider_uid (provider, provider_uid),
        KEY idx_user (user_id),
        CONSTRAINT fk_oauth_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    set_setting('oauth_v1', '1', 'internal');
}

function ensure_link_preview_table(PDO $pdo): void {
    if (setting('link_preview_tbl', '0') === '1') return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS link_previews (
        url_hash CHAR(40) NOT NULL PRIMARY KEY,
        data TEXT NOT NULL,
        fetched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    set_setting('link_preview_tbl', '1', 'internal');
}

function rt_enabled(): bool {
    return setting('rt_ws_url', '') !== '' && setting('rt_internal_url', '') !== '' && strlen(setting('rt_secret', '')) >= 16;
}
function rt_make_token(int $userId, int $ttl = 3600): string {
    $b64 = fn(string $x) => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
    $payload = $b64(json_encode(['u' => $userId, 'e' => time() + $ttl]));
    return $payload . '.' . $b64(hash_hmac('sha256', $payload, setting('rt_secret', ''), true));
}
function rt_notify(array $userIds, string $type = 'poke'): void {
    if (!rt_enabled() || !function_exists('curl_init')) return;
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    if (!$userIds) return;
    $ch = curl_init(rtrim(setting('rt_internal_url', ''), '/') . '/emit');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['users' => array_slice($userIds, 0, 5000), 't' => $type]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-rt-secret: ' . setting('rt_secret', '')],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 150,
        CURLOPT_TIMEOUT_MS => 400,
        CURLOPT_NOSIGNAL => 1,
    ]);
    @curl_exec($ch);
    curl_close($ch);
}
function rt_notify_conversation(int $convId, int $exceptUserId = 0, string $type = 'poke'): void {
    if (!rt_enabled() || $convId <= 0) return;
    $st = db()->prepare("SELECT user_id FROM conversation_members WHERE conversation_id = ? AND user_id != ? LIMIT 5000");
    $st->execute([$convId, $exceptUserId]);
    rt_notify($st->fetchAll(PDO::FETCH_COLUMN), $type);
}
function rt_after_action(string $action, int $myId): void {
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
    try {
        if (str_starts_with($action, 'call_')) {
            $callId = (int) ($_POST['call_id'] ?? 0);
            if ($callId) {
                $st = db()->prepare("SELECT caller_id, callee_id FROM calls WHERE id = ?");
                $st->execute([$callId]);
                if ($c = $st->fetch()) { rt_notify([(int) $c['caller_id'], (int) $c['callee_id']], 'call'); return; }
            }
            rt_notify_conversation((int) ($_POST['conversation_id'] ?? 0), $myId, 'call');
            return;
        }
        $convId = (int) ($_POST['conversation_id'] ?? 0);
        if (!$convId && !empty($_POST['message_id'])) {
            $st = db()->prepare("SELECT conversation_id FROM messages WHERE id = ?");
            $st->execute([(int) $_POST['message_id']]);
            $convId = (int) $st->fetchColumn();
        }
        rt_notify_conversation($convId, $myId, $action === 'set_typing' ? 'typing' : 'poke');
    } catch (Throwable $e) { /* بی‌صدا: پیام لحظه‌ای نباید روی عملکرد اصلی اثر بگذارد */ }
}

function ensure_card_tables(PDO $pdo): void {
    if (setting('cards_tbl', '0') === '1') return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_cards (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        pan CHAR(16) NOT NULL,
        holder VARCHAR(60) NOT NULL DEFAULT '',
        bank VARCHAR(40) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_card (user_id, pan)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    set_setting('cards_tbl', '1');
}
function digits_only(string $s): string {
    $s = strtr($s, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    return preg_replace('/\D+/', '', $s);
}
function luhn_valid(string $n): bool {
    $sum = 0; $alt = false;
    for ($i = strlen($n) - 1; $i >= 0; $i--) {
        $d = (int) $n[$i];
        if ($alt) { $d *= 2; if ($d > 9) $d -= 9; }
        $sum += $d; $alt = !$alt;
    }
    return $sum % 10 === 0;
}
function iran_bank_from_pan(string $pan): string {
    static $m = ['603799'=>'ملی','589210'=>'سپه','627648'=>'توسعه صادرات','627961'=>'صنعت و معدن','603770'=>'کشاورزی','639217'=>'کشاورزی','628023'=>'مسکن','627760'=>'پست بانک','502908'=>'توسعه تعاون','627412'=>'اقتصاد نوین','622106'=>'پارسیان','627884'=>'پارسیان','502229'=>'پاسارگاد','639347'=>'پاسارگاد','627488'=>'کارآفرین','621986'=>'سامان','639346'=>'سینا','639607'=>'سرمایه','636214'=>'آینده','502806'=>'شهر','504706'=>'شهر','502938'=>'دی','603769'=>'صادرات','610433'=>'ملت','991975'=>'ملت','585983'=>'تجارت','627353'=>'تجارت','589463'=>'رفاه','627381'=>'انصار','639370'=>'مهر اقتصاد','639599'=>'قوامین','606373'=>'قرض‌الحسنه مهر','505416'=>'گردشگری','636795'=>'مرکزی','505785'=>'ایران زمین','504172'=>'رسالت','507677'=>'نور','628157'=>'اعتباری توسعه','585947'=>'خاورمیانه','622501'=>'ایران‌ونزوئلا'];
    return $m[substr($pan, 0, 6)] ?? '';
}

function ensure_e2ee_tables(PDO $pdo): void {
    if (setting('e2ee_tbl', '0') === '1') return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_keys (
        user_id INT UNSIGNED PRIMARY KEY,
        public_key VARCHAR(400) NOT NULL,
        fingerprint CHAR(16) NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    set_setting('e2ee_tbl', '1');
}
function ensure_e2ee_devices(PDO $pdo): void {
    ensure_e2ee_tables($pdo);
    if (setting('e2ee_dev', '0') === '1') return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_devices (
        user_id INT UNSIGNED NOT NULL,
        fingerprint CHAR(16) NOT NULL,
        public_key VARCHAR(400) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, fingerprint)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT IGNORE INTO user_devices (user_id, fingerprint, public_key) SELECT user_id, fingerprint, public_key FROM user_keys");
    set_setting('e2ee_dev', '1');
}
function is_e2e_body(?string $b): bool {
    return $b !== null && (strncmp($b, 'e2e1:', 5) === 0 || strncmp($b, 'e2e2:', 5) === 0);
}
function ensure_e2ee_col(PDO $pdo): void {
    if (setting('e2ee_col', '0') === '1') return;
    add_column_if_missing($pdo, 'conversations', 'e2e', "e2e TINYINT(1) NOT NULL DEFAULT 0");
    set_setting('e2ee_col', '1');
}
function conv_is_e2e(PDO $pdo, int $convId): bool {
    ensure_e2ee_col($pdo);
    $st = $pdo->prepare("SELECT e2e FROM conversations WHERE id = ? LIMIT 1");
    $st->execute([$convId]);
    return (int) $st->fetchColumn() === 1;
}
function ensure_bot_tables(PDO $pdo): void {
    if (setting('bots_tbl', '0') === '1') return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS bots (
        user_id INT UNSIGNED PRIMARY KEY,
        token_hash CHAR(64) NOT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    set_setting('bots_tbl', '1');
}
function ensure_bot_button_col(PDO $pdo): void {
    if (setting('bots_btn_col', '0') === '1') return;
    add_column_if_missing($pdo, 'messages', 'buttons', "buttons VARCHAR(1000) NULL");
    set_setting('bots_btn_col', '1');
}
function bot_new_token(int $botUserId): string {
    return $botUserId . ':' . bin2hex(random_bytes(20));
}
function bot_from_token(PDO $pdo, string $token): ?array {
    if (!preg_match('/^(\d{1,10}):([a-f0-9]{40})$/', $token, $m)) return null;
    ensure_bot_tables($pdo);
    $st = $pdo->prepare("SELECT b.token_hash, b.is_active, u.id, u.full_name, u.username, u.is_banned FROM bots b JOIN users u ON u.id = b.user_id WHERE b.user_id = ? LIMIT 1");
    $st->execute([(int) $m[1]]);
    $r = $st->fetch();
    if (!$r || !(int) $r['is_active'] || (int) $r['is_banned']) return null;
    if (!hash_equals($r['token_hash'], hash('sha256', $token))) return null;
    return $r;
}

function ensure_sticker_tables(PDO $pdo): void {
    if (setting('stickers_tbl', '0') === '1') return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS sticker_packs (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(80) NOT NULL,
        position INT NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS stickers (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        pack_id INT UNSIGNED NOT NULL,
        file_path VARCHAR(255) NOT NULL,
        emoji VARCHAR(16) NOT NULL DEFAULT '',
        position INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX(pack_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    set_setting('stickers_tbl', '1');
}

function ensure_folder_tables(PDO $pdo): void {
    if (setting('folders_tbl', '0') === '1') return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_folders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        name VARCHAR(40) NOT NULL,
        position INT NOT NULL DEFAULT 0,
        INDEX idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_folder_items (
        folder_id INT NOT NULL,
        conversation_id INT NOT NULL,
        PRIMARY KEY (folder_id, conversation_id),
        INDEX idx_conv (conversation_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    set_setting('folders_tbl', '1', 'internal');
}

/** آیا IP عمومی (غیرخصوصی/رزرو) است؟ برای جلوگیری از SSRF */
function is_public_ip(string $ip): bool {
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

function upload_file_exists(?string $p): bool {
    if ($p === null || $p === '') return true;
    if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $p)) return true;
    if (strpos($p, '..') !== false) return false;
    static $cache = [];
    if (!isset($cache[$p])) $cache[$p] = is_file(__DIR__ . '/' . ltrim($p, '/'));
    return $cache[$p];
}

function fetch_link_preview(string $url): ?array {
    if (!function_exists('curl_init')) return null;
    for ($hop = 0; $hop < 4; $hop++) {
        $parts = parse_url($url);
        if (!$parts || empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) return null;
        $scheme = strtolower($parts['scheme']);
        $host = $parts['host'];
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (!in_array((int) $port, [80, 443], true) || isset($parts['user']) || isset($parts['pass'])) return null;
        if (filter_var($host, FILTER_VALIDATE_IP)) { $ips = [$host]; }
        else { $ips = @gethostbynamel($host) ?: []; }
        if (!$ips) return null;
        foreach ($ips as $ip) if (!is_public_ip($ip) || str_contains($ip, ':')) return null;

        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ips[0]],
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; UniqueChatLinkPreview/1.0)',
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml', 'Accept-Language: fa,en;q=0.8'],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$body) {
                $body .= $chunk;
                return strlen($body) > 300000 ? 0 : strlen($chunk);
            },
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $loc = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);

        if ($code >= 300 && $code < 400 && $loc !== '') { $url = $loc; continue; }
        if ($code < 200 || $code >= 300 || stripos($ctype, 'html') === false || $body === '') return null;

        if (!preg_match('//u', $body)) {
            if (preg_match('/charset=([\w-]+)/i', $ctype . ' ' . substr($body, 0, 2000), $cm)) {
                $conv = @mb_convert_encoding($body, 'UTF-8', $cm[1]);
                if ($conv !== false) $body = $conv;
            }
        }
        $meta = function (string $key) use ($body): string {
            $k = preg_quote($key, '/');
            if (preg_match('/<meta[^>]+(?:property|name)=["\']' . $k . '["\'][^>]*content=["\']([^"\']*)["\']/i', $body, $m)) return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match('/<meta[^>]+content=["\']([^"\']*)["\'][^>]*(?:property|name)=["\']' . $k . '["\']/i', $body, $m)) return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return '';
        };
        $title = $meta('og:title');
        if ($title === '' && preg_match('/<title[^>]*>(.*?)<\/title>/is', $body, $m)) $title = html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $desc = $meta('og:description') ?: $meta('description');
        $site = $meta('og:site_name') ?: preg_replace('/^www\./i', '', $host);
        $title = trim(preg_replace('/\s+/u', ' ', $title));
        $desc = trim(preg_replace('/\s+/u', ' ', $desc));
        if ($title === '' && $desc === '') return null;
        return ['title' => mb_substr($title, 0, 120), 'description' => mb_substr($desc, 0, 220), 'site' => mb_substr($site, 0, 60), 'url' => $url];
    }
    return null;
}

function upgrade_schema_v19(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 19) return;

    add_index_if_missing($pdo, 'messages', 'idx_conv_id', 'INDEX idx_conv_id (conversation_id, id)');
    add_column_if_missing($pdo, 'users', 'two_factor_enabled', 'two_factor_enabled TINYINT(1) NOT NULL DEFAULT 0');

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '19', 'internal')
        ON DUPLICATE KEY UPDATE value = '19'");
    $stmt->execute();
}


function upgrade_schema_v20(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 20) return;

    add_column_if_missing($pdo, 'users', 'hide_read_receipts', 'hide_read_receipts TINYINT(1) NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'users', 'allow_group_add', "allow_group_add VARCHAR(10) NOT NULL DEFAULT 'everyone'");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '20', 'internal')
        ON DUPLICATE KEY UPDATE value = '20'");
    $stmt->execute();
}

function upgrade_schema_v21(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 21) return;

    $pdo->exec("ALTER TABLE users MODIFY wallpaper VARCHAR(20) NOT NULL DEFAULT 'telegram'");
    $pdo->exec("UPDATE users SET wallpaper = 'telegram'");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '21', 'internal')
        ON DUPLICATE KEY UPDATE value = '21'");
    $stmt->execute();
}

function upgrade_schema_v22(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 22) return;

    add_column_if_missing($pdo, 'messages', 'group_id', 'group_id VARCHAR(24) NULL DEFAULT NULL');

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '22', 'internal')
        ON DUPLICATE KEY UPDATE value = '22'");
    $stmt->execute();
}

function upgrade_schema_v23(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 23) return;

    $pdo->exec("CREATE TABLE IF NOT EXISTS contacts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        owner_id INT UNSIGNED NOT NULL,
        contact_user_id INT UNSIGNED NOT NULL,
        custom_name VARCHAR(80) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_contact (owner_id, contact_user_id),
        INDEX (contact_user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '23', 'internal')
        ON DUPLICATE KEY UPDATE value = '23'");
    $stmt->execute();
}

function upgrade_schema_v24(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 24) return;

    $pdo->exec("CREATE TABLE IF NOT EXISTS profile_music (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        file_path VARCHAR(255) NOT NULL,
        file_name VARCHAR(255) NOT NULL DEFAULT '',
        title VARCHAR(160) NOT NULL DEFAULT '',
        artist VARCHAR(160) NOT NULL DEFAULT '',
        duration_seconds INT UNSIGNED NULL,
        file_size INT UNSIGNED NOT NULL DEFAULT 0,
        sort_order INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_pm_user (user_id, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS now_playing (
        user_id INT UNSIGNED PRIMARY KEY,
        title VARCHAR(160) NOT NULL DEFAULT '',
        artist VARCHAR(160) NOT NULL DEFAULT '',
        updated_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    add_column_if_missing($pdo, 'users', 'np_hide', 'np_hide TINYINT(1) NOT NULL DEFAULT 0');

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '24', 'internal')
        ON DUPLICATE KEY UPDATE value = '24'");
    $stmt->execute();
}

function upgrade_schema_v25(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 25) return;

    try { $pdo->exec("ALTER TABLE messages ADD INDEX idx_conv_id (conversation_id, id)"); } catch (Throwable $e) {  }

    ensure_bot_tables($pdo);
    add_column_if_missing($pdo, 'bots', 'webhook_url', 'webhook_url VARCHAR(300) NULL');
    add_column_if_missing($pdo, 'bots', 'webhook_secret', 'webhook_secret VARCHAR(64) NULL');
    $pdo->exec("CREATE TABLE IF NOT EXISTS bot_webhook_queue (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        bot_id INT UNSIGNED NOT NULL,
        update_id INT UNSIGNED NOT NULL,
        payload TEXT NOT NULL,
        attempts INT UNSIGNED NOT NULL DEFAULT 0,
        next_try_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_bot_update (bot_id, update_id),
        INDEX idx_next (next_try_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '25', 'internal')
        ON DUPLICATE KEY UPDATE value = '25'");
    $stmt->execute();
}

function upgrade_schema_v26(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 26) return;
    add_column_if_missing($pdo, 'users', 'ref_code', 'ref_code VARCHAR(8) NULL');
    add_column_if_missing($pdo, 'users', 'referred_by', 'referred_by INT UNSIGNED NULL');
    try { $pdo->exec("ALTER TABLE users ADD UNIQUE KEY uq_ref_code (ref_code)"); } catch (Throwable $e) {  }
    try { $pdo->exec("ALTER TABLE users ADD INDEX idx_referred_by (referred_by)"); } catch (Throwable $e) {  }
    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '26', 'internal')
        ON DUPLICATE KEY UPDATE value = '26'");
    $stmt->execute();
}

function referral_code_for(PDO $pdo, int $userId): string {
    $st = $pdo->prepare("SELECT ref_code FROM users WHERE id = ?");
    $st->execute([$userId]);
    $code = (string) $st->fetchColumn();
    if ($code !== '') return $code;
    $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
    for ($try = 0; $try < 8; $try++) {
        $code = '';
        for ($i = 0; $i < 8; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        try {
            $up = $pdo->prepare("UPDATE users SET ref_code = ? WHERE id = ? AND ref_code IS NULL");
            $up->execute([$code, $userId]);
            if ($up->rowCount() === 1) return $code;
            $st->execute([$userId]);
            $existing = (string) $st->fetchColumn();
            if ($existing !== '') return $existing;
        } catch (Throwable $e) {  }
    }
    return '';
}

function referral_apply(PDO $pdo, int $newUserId, string $code): bool {
    if (!preg_match('/^[A-Za-z0-9]{6,8}$/', $code)) return false;
    $st = $pdo->prepare("SELECT id FROM users WHERE ref_code = ? AND is_banned = 0 LIMIT 1");
    $st->execute([strtolower($code)]);
    $inviter = (int) $st->fetchColumn();
    if ($inviter <= 0 || $inviter === $newUserId) return false;
    $up = $pdo->prepare("UPDATE users SET referred_by = ? WHERE id = ? AND referred_by IS NULL");
    $up->execute([$inviter, $newUserId]);
    if ($up->rowCount() !== 1) return false;
    $ins = $pdo->prepare("INSERT IGNORE INTO contacts (owner_id, contact_user_id) VALUES (?, ?)");
    $ins->execute([$inviter, $newUserId]);
    $ins->execute([$newUserId, $inviter]);
    $nm = $pdo->prepare("SELECT full_name FROM users WHERE id = ?");
    $nm->execute([$newUserId]);
    create_notification($inviter, 'referral', 'دوستت عضو شد', trim((string) $nm->fetchColumn()) . ' با دعوت تو به یونیک چت پیوست', null, $newUserId);
    return true;
}

function upgrade_schema_v27(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 27) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS shops (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        owner_id INT UNSIGNED NOT NULL,
        slug VARCHAR(30) NOT NULL,
        name VARCHAR(80) NOT NULL,
        about VARCHAR(300) NOT NULL DEFAULT '',
        card_id INT UNSIGNED NULL,
        is_open TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_shop_owner (owner_id),
        UNIQUE KEY uq_shop_slug (slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS shop_products (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        shop_id INT UNSIGNED NOT NULL,
        title VARCHAR(100) NOT NULL,
        description VARCHAR(500) NOT NULL DEFAULT '',
        price BIGINT UNSIGNED NOT NULL,
        image VARCHAR(255) NULL,
        stock INT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_shop_active (shop_id, is_active, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS shop_orders (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        shop_id INT UNSIGNED NOT NULL,
        buyer_id INT UNSIGNED NOT NULL,
        items TEXT NOT NULL,
        total BIGINT UNSIGNED NOT NULL,
        status VARCHAR(14) NOT NULL DEFAULT 'new',
        address VARCHAR(300) NOT NULL DEFAULT '',
        note VARCHAR(300) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_shop_status (shop_id, status, id),
        INDEX idx_buyer (buyer_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '27', 'internal')
        ON DUPLICATE KEY UPDATE value = '27'");
    $stmt->execute();
}

function upgrade_schema_v28(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 28) return;
    add_column_if_missing($pdo, 'shops', 'zp_merchant', 'zp_merchant VARCHAR(36) NULL');
    add_column_if_missing($pdo, 'shop_orders', 'pay_authority', 'pay_authority VARCHAR(50) NULL');
    add_column_if_missing($pdo, 'shop_orders', 'pay_ref', 'pay_ref VARCHAR(40) NULL');
    add_column_if_missing($pdo, 'shop_orders', 'paid_at', 'paid_at DATETIME NULL');
    try { $pdo->exec("ALTER TABLE shop_orders ADD INDEX idx_pay_authority (pay_authority)"); } catch (Throwable $e) {  }
    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '28', 'internal')
        ON DUPLICATE KEY UPDATE value = '28'");
    $stmt->execute();
}

function referral_qualified_count(PDO $pdo, int $userId): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE u.referred_by = ? AND u.is_banned = 0
        AND (SELECT COUNT(*) FROM messages m WHERE m.sender_id = u.id AND m.type <> 'system') >= 3");
    $st->execute([$userId]);
    return (int) $st->fetchColumn();
}
function referral_threshold(): int { return max(1, (int) setting('referral_ambassador_at', '10')); }

function shop_zp_call(string $path, array $payload): ?array {
    if (!function_exists('curl_init')) return null;
    $base = rtrim(setting('shop_zp_base', 'https://payment.zarinpal.com'), '/');
    $ch = curl_init($base . '/pg/v4/payment/' . $path . '.json');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE), CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'Unique Chat Shop',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json']]);
    $raw = curl_exec($ch);
    curl_close($ch);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($j) ? $j : null;
}

function webrtc_ice_servers(int $userId = 0): array {
    $out = [];
    foreach (array_filter(array_map('trim', explode(',', setting('webrtc_stun_urls', 'stun:stun.l.google.com:19302')))) as $s) { $out[] = ['urls' => $s]; }
    $turn = array_values(array_filter(array_map('trim', explode(',', setting('webrtc_turn_url', '')))));
    if ($turn) {
        $urls = count($turn) === 1 ? $turn[0] : $turn;
        $secret = setting('webrtc_turn_secret', '');
        if ($secret !== '') {
            $user = (time() + 43200) . ':' . max(0, $userId);
            $out[] = ['urls' => $urls, 'username' => $user, 'credential' => base64_encode(hash_hmac('sha1', $user, $secret, true))];
        } else {
            $out[] = ['urls' => $urls, 'username' => setting('webrtc_turn_username', ''), 'credential' => setting('webrtc_turn_credential', '')];
        }
    } else {
        foreach (['turn:openrelay.metered.ca:80', 'turn:openrelay.metered.ca:443', 'turn:openrelay.metered.ca:443?transport=tcp'] as $u) {
            $out[] = ['urls' => $u, 'username' => 'openrelayproject', 'credential' => 'openrelayproject'];
        }
    }
    return $out;
}

function upgrade_schema_v29(PDO $pdo): void {
    $current = (int) setting('schema_version', '1');
    if ($current >= 29) return;
    $rows = (int) $pdo->query("SELECT COALESCE(TABLE_ROWS, 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages'")->fetchColumn();
    if ($rows < 200000) { search_build_fulltext($pdo); }
    $stmt = $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_version', '29', 'internal')
        ON DUPLICATE KEY UPDATE value = '29'");
    $stmt->execute();
}

function search_build_fulltext(PDO $pdo): bool {
    if (search_fts_ready($pdo, false)) return true;
    try { $pdo->exec("ALTER TABLE messages ADD FULLTEXT INDEX ft_body (body)"); } catch (Throwable $e) { return false; }
    return search_fts_ready($pdo, false);
}

function search_fts_ready(PDO $pdo, bool $useCache = true): bool {
    static $cached = null;
    if ($useCache && $cached !== null) return $cached;
    $st = $pdo->query("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages' AND INDEX_NAME = 'ft_body' LIMIT 1");
    return $cached = (bool) $st->fetchColumn();
}

function search_boolean_query(PDO $pdo, string $q): ?string {
    static $minTok = null;
    if ($minTok === null) {
        $v = $pdo->query("SHOW VARIABLES LIKE 'innodb_ft_min_token_size'")->fetch(PDO::FETCH_NUM);
        $minTok = max(1, (int) ($v[1] ?? 3));
    }
    static $stop = ['a','about','an','are','as','at','be','by','com','de','en','for','from','how','i','in','is','it','la','of','on','or','that','the','this','to','was','what','when','where','who','will','with','und','www'];
    $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($q), -1, PREG_SPLIT_NO_EMPTY);
    if (!$tokens || count($tokens) > 8) return null;
    $parts = [];
    foreach ($tokens as $t) {
        if (mb_strlen($t) < $minTok || in_array($t, $stop, true)) return null;
        $parts[] = '+' . $t . '*';
    }
    return implode(' ', $parts);
}

function groupcall_enabled(): bool {
    return setting('livekit_url', '') !== '' && setting('livekit_key', '') !== '' && setting('livekit_secret', '') !== '';
}

function groupcall_token(int $userId, string $name, string $room, int $ttl = 7200, bool $admin = false): string {
    $b = fn($d) => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
    $now = time();
    $grant = $admin ? ['room' => $room, 'roomAdmin' => true, 'roomList' => true]
                    : ['room' => $room, 'roomJoin' => true, 'canPublish' => true, 'canSubscribe' => true, 'canPublishData' => true];
    $h = $b(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $p = $b(json_encode(['iss' => setting('livekit_key'), 'sub' => (string) $userId, 'name' => $name, 'nbf' => $now - 10, 'exp' => $now + $ttl, 'video' => $grant], JSON_UNESCAPED_UNICODE));
    return $h . '.' . $p . '.' . $b(hash_hmac('sha256', "$h.$p", setting('livekit_secret'), true));
}

function groupcall_participant_count(string $room): ?int {
    if (!function_exists('curl_init')) return null;
    $http = setting('livekit_api_url', '') !== '' ? rtrim(setting('livekit_api_url'), '/') : preg_replace('#^ws(s?)://#i', 'http$1://', rtrim(setting('livekit_url'), '/'));
    $ch = curl_init($http . '/twirp/livekit.RoomService/ListParticipants');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['room' => $room]), CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . groupcall_token(0, 'server', $room, 60, true)]]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || !is_string($raw)) return null;
    $j = json_decode($raw, true);
    return is_array($j) ? count($j['participants'] ?? []) : null;
}

function app_theme_vars(array $me): array {
    $acc = ['gold' => ['#D4A017', '#F2BD3A'], 'sky' => ['#3390ec', '#3e88f7'], 'leaf' => ['#25D366', '#25D366'], 'rose' => ['#e0578a', '#f07eab'],
            'violet' => ['#8b5cf6', '#a684fa'], 'amber' => ['#e8912b', '#f0a83f'], 'slate' => ['#5b7285', '#7c93a5']];
    [$l, $d] = $acc[(string) ($me['theme_accent'] ?? 'gold')] ?? $acc['gold'];
    $on = function (string $hex): string {
        $c = array_map(fn($x) => hexdec($x) / 255, str_split(ltrim($hex, '#'), 2));
        $q = array_map(fn($v) => $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4), $c);
        return (1.05 / (0.2126 * $q[0] + 0.7152 * $q[1] + 0.0722 * $q[2] + 0.05)) >= 3.0 ? '#ffffff' : '#10202e';
    };
    $mode = in_array(($me['theme_mode'] ?? 'auto'), ['light', 'dark', 'auto'], true) ? (string) $me['theme_mode'] : 'auto';
    return ['mode' => $mode, 'accL' => $l, 'accD' => $d, 'onL' => $on($l), 'onD' => $on($d)];
}

/** آدرس وب‌هوک: فقط https با نام دامنه (نه IP/localhost) و دامنه‌ای که به آدرس خصوصی/داخلی نرسد (جلوگیری از SSRF) */
function bot_webhook_url_ok(string $u): bool {
    if (strlen($u) > 300 || !preg_match('#^https://#i', $u)) return false;
    $host = strtolower((string) parse_url($u, PHP_URL_HOST));
    if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) return false;
    $ips = @gethostbynamel($host);
    if (!$ips) return false;
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
    }
    return true;
}

function bot_webhook_enqueue(PDO $pdo, int $convId, int $senderId): void {
    if (setting('bots_webhook_any', '0') !== '1' || $convId <= 0) return;
    $bots = $pdo->prepare("SELECT b.user_id FROM bots b JOIN conversation_members cm ON cm.user_id = b.user_id AND cm.conversation_id = ?
        WHERE b.is_active = 1 AND b.webhook_url IS NOT NULL AND b.webhook_url != '' AND b.user_id != ?");
    $bots->execute([$convId, $senderId]);
    $botIds = $bots->fetchAll(PDO::FETCH_COLUMN);
    if (!$botIds) return;
    $st = $pdo->prepare("SELECT m.id, m.conversation_id, m.type, m.body, m.file_path, m.created_at, u.id AS uid, u.full_name, u.username, c.type AS chat_type
        FROM messages m JOIN users u ON u.id = m.sender_id JOIN conversations c ON c.id = m.conversation_id
        WHERE m.conversation_id = ? AND m.sender_id = ? AND m.is_deleted = 0 AND m.is_scheduled = 0
          AND m.type IN ('text','image','video','document','voice','sticker')
        ORDER BY m.id DESC LIMIT 1");
    $st->execute([$convId, $senderId]);
    $r = $st->fetch();
    if (!$r) return;
    $payload = json_encode(['update_id' => (int) $r['id'], 'chat_id' => (int) $r['conversation_id'], 'chat_type' => $r['chat_type'],
        'from' => ['id' => (int) $r['uid'], 'name' => $r['full_name'], 'username' => $r['username']],
        'type' => $r['type'], 'text' => $r['type'] === 'text' ? $r['body'] : null, 'file_path' => $r['file_path'], 'date' => $r['created_at']], JSON_UNESCAPED_UNICODE);
    $ins = $pdo->prepare("INSERT IGNORE INTO bot_webhook_queue (bot_id, update_id, payload) VALUES (?, ?, ?)");
    foreach ($botIds as $bid) $ins->execute([(int) $bid, (int) $r['id'], $payload]);
}

function bot_webhook_flush(PDO $pdo, int $limit = 10): void {
    if (setting('bots_webhook_any', '0') !== '1' || !function_exists('curl_init')) return;
    $ids = $pdo->query("SELECT id FROM bot_webhook_queue WHERE next_try_at <= NOW() ORDER BY id LIMIT " . max(1, min(100, $limit)))->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        $claim = $pdo->prepare("UPDATE bot_webhook_queue SET next_try_at = NOW() + INTERVAL 60 SECOND WHERE id = ? AND next_try_at <= NOW()");
        $claim->execute([(int) $id]);
        if ($claim->rowCount() !== 1) continue;
        $q = $pdo->prepare("SELECT q.*, b.webhook_url, b.webhook_secret FROM bot_webhook_queue q LEFT JOIN bots b ON b.user_id = q.bot_id WHERE q.id = ?");
        $q->execute([(int) $id]);
        $row = $q->fetch();
        if (!$row) continue;
        if (empty($row['webhook_url']) || !bot_webhook_url_ok($row['webhook_url'])) { $pdo->prepare("DELETE FROM bot_webhook_queue WHERE id = ?")->execute([(int) $id]); continue; }
        $sig = hash_hmac('sha256', $row['payload'], (string) $row['webhook_secret']);
        $wp = parse_url((string) $row['webhook_url']);
        $pin = host_pin_public((string) ($wp['host'] ?? ''), (int) ($wp['port'] ?? 443));
        if ($pin === null) { $pdo->prepare("DELETE FROM bot_webhook_queue WHERE id = ?")->execute([(int) $id]); continue; }
        $ch = curl_init($row['webhook_url']);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $row['payload'], CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_RESOLVE => [$pin],
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8', 'X-UniqueChat-Signature: ' . $sig, 'X-UniqueChat-Bot-Id: ' . (int) $row['bot_id']]]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code >= 200 && $code < 300) { $pdo->prepare("DELETE FROM bot_webhook_queue WHERE id = ?")->execute([(int) $id]); continue; }
        $att = (int) $row['attempts'] + 1;
        if ($att >= 8) { $pdo->prepare("DELETE FROM bot_webhook_queue WHERE id = ?")->execute([(int) $id]); continue; }
        $delay = min(3600, 30 * (2 ** ($att - 1)));
        $pdo->prepare("UPDATE bot_webhook_queue SET attempts = ?, next_try_at = NOW() + INTERVAL $delay SECOND WHERE id = ?")->execute([$att, (int) $id]);
    }
}

function bot_webhook_after_send(int $myId): void {
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
    try {
        $pdo = db();
        bot_webhook_enqueue($pdo, (int) ($_POST['conversation_id'] ?? 0), $myId);
        bot_webhook_flush($pdo, 5);
    } catch (Throwable $e) { /* وب‌هوک هرگز نباید روی ارسال پیام اثر بگذارد */ }
}

function profile_music_list(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare("SELECT id, file_path, file_name, title, artist, duration_seconds FROM profile_music WHERE user_id = ? ORDER BY sort_order, id");
    $stmt->execute([$userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        if (!upload_file_exists($r['file_path'])) continue;
        $out[] = [
            'id' => (int) $r['id'], 'file_path' => $r['file_path'], 'file_name' => $r['file_name'],
            'title' => $r['title'], 'artist' => $r['artist'],
            'duration' => $r['duration_seconds'] !== null ? (int) $r['duration_seconds'] : null,
        ];
    }
    return $out;
}

function now_playing_for(PDO $pdo, int $targetId, int $viewerId): ?array {
    if ($targetId !== $viewerId && is_blocked_between($pdo, $viewerId, $targetId)) return null;
    $stmt = $pdo->prepare("SELECT np.title, np.artist FROM now_playing np JOIN users u ON u.id = np.user_id
        WHERE np.user_id = ? AND u.np_hide = 0 AND np.updated_at >= (NOW() - INTERVAL 100 SECOND)");
    $stmt->execute([$targetId]);
    $r = $stmt->fetch();
    if (!$r || $r['title'] === '') return null;
    return ['title' => $r['title'], 'artist' => $r['artist']];
}

function upgrade_schema_pro_groups(PDO $pdo): void {
    if (setting('schema_pro_groups', '0') === '1') return;
    add_column_if_missing($pdo, 'conversations', 'perm_members_send', 'perm_members_send TINYINT(1) NOT NULL DEFAULT 1');
    add_column_if_missing($pdo, 'conversations', 'perm_members_media', 'perm_members_media TINYINT(1) NOT NULL DEFAULT 1');
    add_column_if_missing($pdo, 'conversations', 'perm_members_add', 'perm_members_add TINYINT(1) NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'conversations', 'join_approval', 'join_approval TINYINT(1) NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'conversations', 'protected_content', 'protected_content TINYINT(1) NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'conversations', 'reactions_enabled', 'reactions_enabled TINYINT(1) NOT NULL DEFAULT 1');
    add_column_if_missing($pdo, 'conversations', 'sign_messages', 'sign_messages TINYINT(1) NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'conversation_members', 'restrict_until', 'restrict_until DATETIME NULL');
    add_column_if_missing($pdo, 'conversation_members', 'admin_title', 'admin_title VARCHAR(32) NULL');
    $pdo->exec("CREATE TABLE IF NOT EXISTS invite_links (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        conversation_id INT UNSIGNED NOT NULL,
        code VARCHAR(20) NOT NULL UNIQUE,
        title VARCHAR(60) NULL,
        expires_at DATETIME NULL,
        usage_limit INT UNSIGNED NULL,
        used_count INT UNSIGNED NOT NULL DEFAULT 0,
        requires_approval TINYINT(1) NOT NULL DEFAULT 0,
        revoked TINYINT(1) NOT NULL DEFAULT 0,
        created_by INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_il_conv (conversation_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS join_requests (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        conversation_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        link_id INT UNSIGNED NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'pending',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_jr (conversation_id, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS group_bans (
        conversation_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        banned_by INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (conversation_id, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->prepare("INSERT INTO settings (name, value, grp) VALUES ('schema_pro_groups', '1', 'internal') ON DUPLICATE KEY UPDATE value = '1'")->execute();
}

function generate_link_code(PDO $pdo): string {
    $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    do {
        $code = '';
        for ($i = 0; $i < 10; $i++) $code .= $chars[random_int(0, strlen($chars) - 1)];
        $a = $pdo->prepare("SELECT 1 FROM conversations WHERE invite_code = ? LIMIT 1"); $a->execute([$code]);
        $b = $pdo->prepare("SELECT 1 FROM invite_links WHERE code = ? LIMIT 1"); $b->execute([$code]);
    } while ($a->fetch() || $b->fetch());
    return $code;
}


function group_sender_role(PDO $pdo, int $convId, int $userId): array {
    static $cache = [];
    if (!isset($cache[$convId])) {
        $cache[$convId] = [];
        $ct = $pdo->prepare("SELECT type, created_by FROM conversations WHERE id = ? LIMIT 1");
        $ct->execute([$convId]);
        $cv = $ct->fetch();
        if ($cv && in_array($cv['type'], ['group', 'channel'], true)) {
            $q = $pdo->prepare("SELECT user_id, role, admin_title FROM conversation_members WHERE conversation_id = ? AND role IN ('admin','moderator')");
            $q->execute([$convId]);
            foreach ($q->fetchAll() as $r) $cache[$convId][(int) $r['user_id']] = ['role' => $r['role'], 'title' => $r['admin_title']];
            if ($cv['created_by'] !== null) $cache[$convId][(int) $cv['created_by']] = ['role' => 'owner', 'title' => $cache[$convId][(int) $cv['created_by']]['title'] ?? null];
        }
    }
    return $cache[$convId][$userId] ?? ['role' => 'member', 'title' => null];
}

function is_group_banned(PDO $pdo, int $convId, int $userId): bool {
    $st = $pdo->prepare("SELECT 1 FROM group_bans WHERE conversation_id = ? AND user_id = ? LIMIT 1");
    $st->execute([$convId, $userId]);
    return (bool) $st->fetch();
}

function notify_group_staff(PDO $pdo, int $convId, string $title, string $body, int $exceptUserId = 0): void {
    $st = $pdo->prepare("SELECT user_id FROM conversation_members WHERE conversation_id = ? AND (role = 'admin' OR (role = 'moderator' AND perm_add_members = 1)) AND user_id != ?");
    $st->execute([$convId, $exceptUserId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) {
        create_notification((int) $uid, 'join_request', $title, $body, $convId, $exceptUserId ?: null);
        notify_user_push((int) $uid, ['type' => 'message', 'title' => $title, 'body' => $body, 'url' => 'index.php?conv=' . $convId, 'tag' => 'jr-' . $convId, 'convId' => $convId, 'ts' => time()], ['urgency' => 'normal']);
    }
}

function join_group_member(PDO $pdo, array $conv, int $userId, ?array $link = null): array {
    $convId = (int) $conv['id'];
    $st = $pdo->prepare("SELECT 1 FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
    $st->execute([$convId, $userId]);
    if ($st->fetch()) return ['status' => 'already'];
    if (is_group_banned($pdo, $convId, $userId)) return ['status' => 'banned'];

    $needsApproval = !empty($conv['join_approval']) || ($link && !empty($link['requires_approval']));
    if ($needsApproval) {
        $pdo->prepare("INSERT INTO join_requests (conversation_id, user_id, link_id, status) VALUES (?,?,?, 'pending')
            ON DUPLICATE KEY UPDATE status = 'pending', link_id = VALUES(link_id), created_at = NOW()")
            ->execute([$convId, $userId, $link ? (int) $link['id'] : null]);
        $nm = $pdo->prepare("SELECT full_name FROM users WHERE id = ? LIMIT 1"); $nm->execute([$userId]);
        notify_group_staff($pdo, $convId, 'درخواست عضویت جدید', ((string) $nm->fetchColumn()) . ' می‌خواهد به «' . mb_substr((string) $conv['title'], 0, 40) . '» بپیوندد', $userId);
        return ['status' => 'pending'];
    }
    $pdo->prepare("INSERT IGNORE INTO conversation_members (conversation_id, user_id, role) VALUES (?, ?, 'member')")->execute([$convId, $userId]);
    if ($link) $pdo->prepare("UPDATE invite_links SET used_count = used_count + 1 WHERE id = ?")->execute([(int) $link['id']]);
    return ['status' => 'joined'];
}

function default_settings(): array {
    return [
        'site_name'            => ['یونیک چت', 'texts'],
        'site_tagline'         => ['ساده، سریع و امن', 'texts'],
        'empty_state_title'    => ['یونیک چت', 'texts'],
        'empty_state_text'     => ['یک گفتگو را از فهرست انتخاب کنید یا با دکمهٔ بالا گفتگوی جدیدی شروع کنید.', 'texts'],
        'login_title'          => ['ورود به حساب', 'texts'],
        'login_subtitle'       => ['آیدی و رمز عبور خود را وارد کنید', 'texts'],
        'register_title'       => ['ساخت حساب کاربری', 'texts'],
        'register_subtitle'    => ['برای ساخت حساب، اطلاعات زیر را کامل کنید', 'texts'],
        'otp_title'            => ['کد تایید را وارد کنید', 'texts'],
        'otp_subtitle'         => ['کد ارسال‌شده به شماره {phone} را وارد کنید', 'texts'],
        'name_step_title'      => ['خوش آمدید 👋', 'texts'],
        'name_step_subtitle'   => ['برای تکمیل ثبت‌نام، نام خود را وارد کنید', 'texts'],
        'forgot_title'         => ['بازیابی رمز عبور', 'texts'],
        'forgot_subtitle'      => ['آیدی حساب کاربری خود را وارد کنید', 'texts'],
        'forgot_disabled_text' => ['امکان بازیابی خودکار رمز عبور در حال حاضر فعال نیست. برای تغییر رمز عبور با پشتیبانی تماس بگیرید.', 'texts'],
        'support_contact'      => ['@support', 'texts'],
        'footer_note'          => ['ساخته‌شده با ❤️', 'texts'],
        'vapid_subject'        => ['mailto:admin@example.com', 'push'],

        'oauth_base_url'            => ['', 'oauth'],
        'oauth_google_enabled'      => ['1', 'oauth'],
        'oauth_google_client_id'    => ['', 'oauth'],
        'oauth_google_client_secret'=> ['', 'oauth'],
        'oauth_discord_enabled'     => ['1', 'oauth'],
        'oauth_discord_client_id'   => ['', 'oauth'],
        'oauth_discord_client_secret'=> ['', 'oauth'],
        'sms_method'           => ['test', 'sms'],
        'sms_api_key'          => ['', 'sms'],
        'sms_template_id'      => ['', 'sms'],
        'sms_template_param'   => ['Code', 'sms'],
        'sms_line_number'      => ['', 'sms'],
        'sms_bulk_text'        => ['کد ورود شما به {site}: {code}', 'sms'],
        'otp_ttl_seconds'      => ['120', 'sms'],
        'otp_allow_test_mode'  => ['0', 'sms'],
        'otp_channel_sms'      => ['1', 'sms'],
        'otp_channel_mailx'    => ['0', 'sms'],
        'mailx_api_key'        => ['f66144ffbaef8c1e8079c787b5cd24e50ebd5e048cee44fc', 'sms'],
        'mailx_api_url'        => ['', 'sms'],

        'default_theme_accent' => ['gold', 'general'],
        'default_theme_mode'   => ['dark', 'general'],

        'webrtc_stun_urls'        => ['stun:stun.l.google.com:19302,stun:stun1.l.google.com:19302', 'webrtc'],
        'webrtc_turn_url'         => ['', 'webrtc'],
        'rt_ws_url'               => ['', 'realtime'],
        'rt_internal_url'         => ['', 'realtime'],
        'rt_secret'               => ['', 'realtime'],
        'webrtc_turn_username'    => ['', 'webrtc'],
        'webrtc_turn_credential'  => ['', 'webrtc'],
    'webrtc_turn_secret'      => ['', 'webrtc'],
    'livekit_url'             => ['', 'webrtc'],
    'livekit_key'             => ['', 'webrtc'],
    'livekit_secret'          => ['', 'webrtc'],
    'livekit_api_url'         => ['', 'webrtc'],
    ];
}

function sms_is_enabled(): bool {
    return setting('sms_method', 'test') !== 'test' && setting('sms_api_key', '') !== '';
}

function sms_channel_enabled(): bool {
    return setting('otp_channel_sms', '1') === '1' && sms_is_enabled();
}

function mailx_channel_enabled(): bool {
    return setting('otp_channel_mailx', '0') === '1' && setting('mailx_api_key', '') !== '';
}

function otp_is_enabled(): bool {
    return sms_channel_enabled() || mailx_channel_enabled();
}

function &settings_cache(): array {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        $rows = db()->query("SELECT name, value FROM settings")->fetchAll();
        foreach ($rows as $r) $cache[$r['name']] = $r['value'];
    }
    return $cache;
}
function setting(string $key, string $default = ''): string {
    $c = &settings_cache();
    return $c[$key] ?? $default;
}

function set_setting(string $key, string $value, string $group = 'general'): void {
    $stmt = db()->prepare("INSERT INTO settings (name, value, grp) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE value = VALUES(value)");
    $stmt->execute([$key, $value, $group]);
    $c = &settings_cache();
    $c[$key] = $value;
}

function h($s): string {
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function json_response($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function check_csrf(): void {
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], (string) $sent)) {
        json_response(['ok' => false, 'error' => 'csrf_invalid'], 403);
    }
}

function normalize_phone(string $input): string|false {
    $p = trim($input);
    $p = preg_replace('/[^0-9+]/', '', $p);
    if (str_starts_with($p, '+98')) $p = '0' . substr($p, 3);
    elseif (str_starts_with($p, '0098')) $p = '0' . substr($p, 4);
    elseif (str_starts_with($p, '98') && strlen($p) === 12) $p = '0' . substr($p, 2);
    if (preg_match('/^09[0-9]{9}$/', $p)) return $p;
    return false;
}

function otp_store_value(string $phone, string $code): string {
    return hash_hmac('sha256', $phone . '|' . $code, push_secret());
}
function otp_ensure_hash_column(PDO $pdo): void {
    if (setting('otp_hash_v1', '0') === '1') return;
    try { $pdo->exec("ALTER TABLE otp_codes MODIFY code VARCHAR(64) NOT NULL"); } catch (Throwable $e) { return; }
    set_setting('otp_hash_v1', '1', 'security');
}
function otp_code_matches(array $row, string $phone, string $code): bool {
    $stored = (string) $row['code'];
    if (strlen($stored) === 64) return hash_equals($stored, otp_store_value($phone, $code));
    return hash_equals($stored, $code);
}

function generate_otp_code(): string {
    $d = max(5, min(6, (int) setting('otp_digits', '6')));
    return (string) random_int(10 ** ($d - 1), 10 ** $d - 1);
}

function like_escape(string $s): string {
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
}

function throttle_run(string $key, int $seconds): bool {
    $f = sys_get_temp_dir() . '/unique_chat_' . md5(__DIR__ . $key) . '.t';
    $m = @filemtime($f);
    if ($m !== false && (time() - $m) < $seconds) return false;
    @touch($f);
    return true;
}

function release_due_messages(PDO $pdo): void {
    if (!throttle_run('release_due', 5)) return;
    $pdo->exec("UPDATE messages SET is_scheduled = 0 WHERE is_scheduled = 1 AND scheduled_at IS NOT NULL AND scheduled_at <= NOW()");
    $pdo->exec("DELETE FROM messages WHERE destruct_at IS NOT NULL AND destruct_at <= NOW()");
}

function cleanup_stale_data(PDO $pdo, bool $force = false): void {
    if (!$force && random_int(1, 50) !== 1) return;
    $pdo->exec("DELETE ic FROM call_ice_candidates ic INNER JOIN calls c ON c.id = ic.call_id
                WHERE c.status IN ('ended','declined','cancelled','missed') AND c.ended_at IS NOT NULL AND c.ended_at <= (NOW() - INTERVAL 1 DAY)");
    $pdo->exec("DELETE FROM login_attempts WHERE created_at <= (NOW() - INTERVAL 1 DAY)");
    $pdo->exec("DELETE FROM otp_codes WHERE created_at <= (NOW() - INTERVAL 7 DAY)");
    cleanup_old_chunks();
}

function check_spam_rate_limit(PDO $pdo, int $userId): ?string {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE sender_id = ? AND created_at > (NOW() - INTERVAL 10 SECOND)");
    $stmt->execute([$userId]);
    if ((int) $stmt->fetchColumn() >= 12) {
        return 'شما در حال ارسال خیلی سریع پیام هستید. کمی صبر کنید.';
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE sender_id = ? AND created_at > (NOW() - INTERVAL 1 MINUTE)");
    $stmt->execute([$userId]);
    if ((int) $stmt->fetchColumn() >= 60) {
        return 'تعداد پیام‌های شما در این دقیقه بیش از حد مجاز است. کمی صبر کنید.';
    }
    return null;
}

function generate_invite_code(PDO $pdo): string {
    $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    do {
        $code = '';
        for ($i = 0; $i < 10; $i++) $code .= $chars[random_int(0, strlen($chars) - 1)];
        $stmt = $pdo->prepare("SELECT 1 FROM conversations WHERE invite_code = ? LIMIT 1");
        $stmt->execute([$code]);
    } while ($stmt->fetch());
    return $code;
}

function issue_otp(string $phone, string $purpose, ?string $mailxEmail = null): array {
    if (!preg_match('/^09[0-9]{9}$/', $phone)) return ['ok' => false, 'error' => 'no_phone', 'message' => 'این حساب شماره موبایل ندارد.'];
    $pdo = db();
    $stmt = $pdo->prepare("SELECT COUNT(*) c, MAX(created_at) last FROM otp_codes WHERE phone = ? AND created_at > (NOW() - INTERVAL 10 MINUTE)");
    $stmt->execute([$phone]);
    $row = $stmt->fetch();

    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $ipStmt = $pdo->prepare("SELECT COUNT(*) FROM otp_codes WHERE ip = ? AND created_at > (NOW() - INTERVAL 10 MINUTE)");
    $ipStmt->execute([$ip]);
    if ($ip !== '' && (int) $ipStmt->fetchColumn() >= 12) {
        return ['ok' => false, 'error' => 'too_many', 'message' => 'درخواست‌های زیادی از شبکه شما ثبت شده است. چند دقیقه بعد دوباره تلاش کنید.'];
    }

    if ((int) $row['c'] >= 5) {
        return ['ok' => false, 'error' => 'too_many', 'message' => 'تعداد درخواست‌های شما بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.'];
    }
    if ($row['last'] && (time() - strtotime($row['last'])) < 60) {
        $wait = 60 - (time() - strtotime($row['last']));
        return ['ok' => false, 'error' => 'please_wait', 'message' => 'لطفاً چند لحظه صبر کنید و دوباره تلاش کنید.', 'wait' => $wait];
    }

    if (!otp_is_enabled() && setting('otp_allow_test_mode', '0') !== '1') {
        return ['ok' => false, 'error' => 'sms_not_configured', 'message' => 'ارسال کد تایید روی این سرویس هنوز فعال نشده است. لطفاً بعداً تلاش کنید.'];
    }
    $code = generate_otp_code();
    $ttl  = (int) setting('otp_ttl_seconds', '120');
    $expiresAt = date('Y-m-d H:i:s', time() + $ttl);
    $mailxEmail = ($mailxEmail !== null && trim($mailxEmail) !== '') ? trim($mailxEmail) : null;

    otp_ensure_hash_column($pdo);
    $stmt = $pdo->prepare("INSERT INTO otp_codes (phone, code, purpose, expires_at, mailx_email, ip) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->execute([$phone, otp_store_value($phone, $code), $purpose, $expiresAt, $mailxEmail, $ip]);
    $otpId = $pdo->lastInsertId();

    $infos = [];
    $sentOk = false;

    if (sms_channel_enabled()) {
        $result = send_otp_sms($phone, $code);
        $infos[] = 'پیامک: ' . $result['info'];
        if ($result['ok']) $sentOk = true;
    }
    if ($mailxEmail && mailx_channel_enabled()) {
        $mres = send_otp_mailx($mailxEmail, $purpose === 'reset_password' ? 'reset' : ($purpose === 'register' ? 'verification' : 'login'));
        $infos[] = 'ایمیل: ' . $mres['info'];
        if ($mres['ok']) $sentOk = true;
    }

    $status = $sentOk ? 'sent' : (otp_is_enabled() ? 'error' : 'test_mode');
    $info = $infos ? implode(' | ', $infos) : 'حالت آزمایشی فعال است - کدی ارسال نشد';
    $stmt = $pdo->prepare("UPDATE otp_codes SET send_status = ?, send_info = ? WHERE id = ?");
    $stmt->execute([$status, $info, $otpId]);
    if ($status === 'test_mode' && setting('otp_allow_test_mode', '0') === '1') {
        $pdo->prepare("UPDATE otp_codes SET code = ? WHERE id = ?")->execute([$code, $otpId]);
    }

    $resp = ['ok' => true, 'ttl' => $ttl, 'test_mode' => $status === 'test_mode'];
    if ($status === 'test_mode' && setting('otp_allow_test_mode', '0') === '1') {
        $resp['debug_code'] = $code;
    }
    return $resp;
}

function verify_otp_code(string $phone, string $code): array {
    $pdo = db();
    $tot = $pdo->prepare("SELECT COALESCE(SUM(attempts), 0) FROM otp_codes WHERE phone = ? AND created_at > (NOW() - INTERVAL 60 MINUTE)");
    $tot->execute([$phone]);
    if ((int) $tot->fetchColumn() >= 10) return ['ok' => false, 'error' => 'too_many_attempts', 'message' => 'تلاش‌های ناموفق زیاد بوده است؛ یک ساعت بعد دوباره امتحان کنید.'];

    $stmt = $pdo->prepare("SELECT * FROM otp_codes WHERE phone = ? AND is_used = 0 AND expires_at > NOW() ORDER BY id DESC LIMIT 1");
    $stmt->execute([$phone]);
    $row = $stmt->fetch();

    if (!$row) return ['ok' => false, 'error' => 'expired', 'message' => 'کد منقضی شده است. دوباره درخواست دهید.'];
    $claim = $pdo->prepare("UPDATE otp_codes SET attempts = attempts + 1 WHERE id = ? AND attempts < 5");
    $claim->execute([$row['id']]);
    if ($claim->rowCount() !== 1) return ['ok' => false, 'error' => 'too_many_attempts', 'message' => 'تعداد تلاش‌های شما بیش از حد مجاز است.'];

    $matched = otp_code_matches($row, $phone, $code);
    if (!$matched && !empty($row['mailx_email']) && mailx_channel_enabled()) {
        $mres = verify_otp_mailx($row['mailx_email'], $code);
        $matched = $mres['ok'];
    }
    if (!$matched) {
        return ['ok' => false, 'error' => 'wrong_code', 'message' => 'کد وارد شده صحیح نیست.'];
    }
    $use = $pdo->prepare("UPDATE otp_codes SET is_used = 1, attempts = attempts - 1 WHERE id = ? AND is_used = 0");
    $use->execute([$row['id']]);
    if ($use->rowCount() !== 1) return ['ok' => false, 'error' => 'expired', 'message' => 'کد منقضی شده است. دوباره درخواست دهید.'];
    return ['ok' => true];
}

function normalize_username(string $input): string|false {
    $u = strtolower(trim($input));
    $u = ltrim($u, '@');
    if (preg_match('/^[a-z][a-z0-9_]{2,19}$/', $u)) return $u;
    return false;
}

function device_label_from_ua(string $ua): string {
    $browser = 'مرورگر نامشخص';
    if (stripos($ua, 'Edg/') !== false) $browser = 'Edge';
    elseif (stripos($ua, 'OPR/') !== false || stripos($ua, 'Opera') !== false) $browser = 'Opera';
    elseif (stripos($ua, 'Chrome') !== false) $browser = 'Chrome';
    elseif (stripos($ua, 'Firefox') !== false) $browser = 'Firefox';
    elseif (stripos($ua, 'Safari') !== false) $browser = 'Safari';

    $os = 'دستگاه نامشخص';
    if (stripos($ua, 'iPhone') !== false) $os = 'iPhone';
    elseif (stripos($ua, 'iPad') !== false) $os = 'iPad';
    elseif (stripos($ua, 'Android') !== false) $os = 'Android';
    elseif (stripos($ua, 'Windows') !== false) $os = 'ویندوز';
    elseif (stripos($ua, 'Macintosh') !== false) $os = 'Mac';
    elseif (stripos($ua, 'Linux') !== false) $os = 'لینوکس';

    return $browser . ' روی ' . $os;
}

function create_user_session(int $userId): string {
    $token = bin2hex(random_bytes(32));
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $label = device_label_from_ua($ua);
    $hadSessions = false;
    try { $c = db()->prepare("SELECT COUNT(*) FROM user_sessions WHERE user_id = ?"); $c->execute([$userId]); $hadSessions = (int) $c->fetchColumn() > 0; } catch (Throwable $e) {}
    $stmt = db()->prepare("INSERT INTO user_sessions (user_id, session_token, device_label, ip_address) VALUES (?, ?, ?, ?)");
    $stmt->execute([$userId, $token, $label, $ip]);
    // هشدار ورود جدید: اگر حساب قبلاً نشست دیگری داشته، اعلان امنیتی بساز
    if ($hadSessions) {
        try { create_notification($userId, 'security', 'ورود جدید به حساب شما', 'از دستگاه «' . $label . '» وارد شدید. اگر شما نبودید، از تنظیمات نشست‌ها آن را ببندید.'); } catch (Throwable $e) {}
    }
    $_SESSION['session_token'] = $token;
    return $token;
}

function current_user(): ?array {
    if (empty($_SESSION['user_id'])) return null;
    static $u = null;
    if ($u !== null) return $u;
    $stmt = db()->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$_SESSION['user_id']]);
    $row = $stmt->fetch();
    if (!$row || (int) $row['is_banned'] === 1) return null;
    $u = $row;
    return $u;
}

function require_login(): array {
    $u = current_user();
    if (!$u) {
        if (!empty($_SESSION['user_id'])) {
            $bstmt = db()->prepare("SELECT is_banned FROM users WHERE id = ? LIMIT 1");
            $bstmt->execute([$_SESSION['user_id']]);
            if ((int) $bstmt->fetchColumn() === 1) {
                $_SESSION = [];
                session_destroy();
                if (is_ajax_request()) json_response(['ok' => false, 'error' => 'banned', 'message' => 'دسترسی شما به این سرویس مسدود شده است.'], 403);
                header('Location: auth.php');
                exit;
            }
        }
        if (is_ajax_request()) json_response(['ok' => false, 'error' => 'auth_required'], 401);
        header('Location: auth.php');
        exit;
    }

    if (!empty($_SESSION['session_token'])) {
        $stmt = db()->prepare("SELECT id FROM user_sessions WHERE session_token = ? AND user_id = ? LIMIT 1");
        $stmt->execute([$_SESSION['session_token'], $u['id']]);
        $sessionRow = $stmt->fetch();
        if (!$sessionRow) {
            $_SESSION = [];
            session_destroy();
            if (is_ajax_request()) json_response(['ok' => false, 'error' => 'session_revoked'], 401);
            header('Location: auth.php');
            exit;
        }
        if (empty($_SESSION['session_active_touch']) || (time() - $_SESSION['session_active_touch']) > 120) {
            db()->prepare("UPDATE user_sessions SET last_active_at = NOW() WHERE id = ?")->execute([$sessionRow['id']]);
            $_SESSION['session_active_touch'] = time();
        }
    } elseif (session_status() === PHP_SESSION_ACTIVE) {
        create_user_session((int) $u['id']);
    }

    if (empty($_SESSION['last_seen_touch']) || (time() - $_SESSION['last_seen_touch']) >= 15) {
        $stmt = db()->prepare("UPDATE users SET last_seen = NOW() WHERE id = ?");
        $stmt->execute([$u['id']]);
        $_SESSION['last_seen_touch'] = time();
    }
    return $u;
}

function is_ajax_request(): bool {
    return isset($_GET['action']) || isset($_POST['action']);
}

function require_admin(): array {
    if (empty($_SESSION['admin_id'])) {
        if (is_ajax_request()) json_response(['ok' => false, 'error' => 'admin_auth_required'], 401);
        header('Location: admin.php');
        exit;
    }
    $stmt = db()->prepare("SELECT * FROM admins WHERE id = ? LIMIT 1");
    $stmt->execute([$_SESSION['admin_id']]);
    $row = $stmt->fetch();
    if (!$row) {
        session_destroy();
        header('Location: admin.php');
        exit;
    }
    return $row;
}

function is_online(?string $lastSeen): bool {
    if (!$lastSeen) return false;
    return (time() - strtotime($lastSeen)) <= 45;
}

function time_ago_fa(?string $datetime): string {
    if (!$datetime) return 'مدتی پیش';
    $diff = time() - strtotime($datetime);
    if ($diff < 60) return 'همین الان';
    if ($diff < 3600) return fa_digits((string) floor($diff / 60)) . ' دقیقه پیش';
    if ($diff < 86400) return fa_digits((string) floor($diff / 3600)) . ' ساعت پیش';
    return fa_digits((string) floor($diff / 86400)) . ' روز پیش';
}

function fa_digits(string $s): string {
    $en = ['0','1','2','3','4','5','6','7','8','9'];
    $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
    return str_replace($en, $fa, $s);
}

function fmt_bubble_time(string $dt): string {
    return fa_digits(date('H:i', strtotime($dt)));
}

function msg_type_snippet(string $type, ?string $body): string {
    if ($type === 'text' && is_e2e_body($body)) return '🔒 پیام رمزنگاری‌شده';
    if ($type === 'text') return mb_substr((string) $body, 0, 80);
    if ($type === 'image') return '📷 عکس';
    if ($type === 'video') return '🎥 ویدیو';
    if ($type === 'document') return '📄 سند';
    if ($type === 'voice') return '🎤 پیام صوتی';
    if ($type === 'location') return '📍 لوکیشن';
    if ($type === 'call') return '📞 تماس';
    if ($type === 'poll') return '📊 نظرسنجی';
    if ($type === 'sticker') return mb_substr((string) $body, 0, 8) ?: '🙂 استیکر';
    if ($type === 'gif') return '🎞 GIF';
    if ($type === 'card') return '💳 کارت بانکی';
    return '';
}

function notify_mentions(PDO $pdo, int $convId, int $msgId, int $senderId, string $senderName, ?string $body): void {
    if (!$body) return;
    if (!preg_match_all('/@([a-zA-Z0-9_]{3,32})/u', $body, $matches)) return;
    $usernames = array_values(array_unique(array_map('strtolower', $matches[1])));
    if (empty($usernames)) return;

    $in = implode(',', array_fill(0, count($usernames), '?'));
    $stmt = $pdo->prepare("
        SELECT u.id, u.full_name FROM users u
        JOIN conversation_members cm ON cm.user_id = u.id AND cm.conversation_id = ?
        WHERE LOWER(u.username) IN ($in) AND u.id != ?
    ");
    $stmt->execute(array_merge([$convId, $senderId], $usernames));

    $convStmt = $pdo->prepare("SELECT title FROM conversations WHERE id = ? LIMIT 1");
    $convStmt->execute([$convId]);
    $convTitle = (string) $convStmt->fetchColumn();

    foreach ($stmt->fetchAll() as $u) {
        $uid = (int) $u['id'];
        $preview = mb_substr($body, 0, 120);
        create_notification($uid, 'mention', $senderName . ' شما را در «' . mb_substr($convTitle, 0, 40) . '» منشن کرد', $preview, $convId, $senderId);
        try {
            notify_user_push($uid, [
                'type' => 'mention', 'ts' => time(),
                'title' => $senderName . ' شما را منشن کرد',
                'body' => $preview,
                'url' => 'index.php?conv=' . $convId . '&msg=' . $msgId,
                'tag' => 'mention-' . $msgId,
                'convId' => $convId,
            ]);
        } catch (\Throwable $e) { /* خطای پوش نباید مانع تحویل پیام شود */ }
    }
}

function create_notification(int $userId, string $type, string $title, string $body, ?int $convId = null, ?int $actorId = null): void {
    $pdo = db();
    $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, conversation_id, actor_id) VALUES (?,?,?,?,?,?)")
        ->execute([$userId, $type, mb_substr($title, 0, 150), mb_substr($body, 0, 300), $convId, $actorId]);
}

function log_admin_action(PDO $pdo, int $convId, int $actorId, string $action, ?int $targetId = null, ?string $meta = null): void {
    $pdo->prepare("INSERT INTO group_admin_log (conversation_id, actor_id, action, target_id, meta) VALUES (?,?,?,?,?)")
        ->execute([$convId, $actorId, $action, $targetId, $meta !== null ? mb_substr($meta, 0, 300) : null]);
}

function has_group_permission(PDO $pdo, int $convId, int $userId, string $perm): bool {
    $col = 'perm_' . $perm;
    $allowed = ['perm_add_members', 'perm_pin', 'perm_delete_others', 'perm_edit_info'];
    if (!in_array($col, $allowed, true)) return false;
    $stmt = $pdo->prepare("SELECT role, $col AS perm_val FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
    $stmt->execute([$convId, $userId]);
    $row = $stmt->fetch();
    if (!$row) return false;
    if ($row['role'] === 'admin') return true;
    if ($row['role'] === 'moderator') return (int) $row['perm_val'] === 1;
    if ($perm === 'add_members' && $row['role'] === 'member') {
        $c = $pdo->prepare("SELECT type, perm_members_add FROM conversations WHERE id = ? LIMIT 1");
        $c->execute([$convId]);
        $cc = $c->fetch();
        return $cc && $cc['type'] === 'group' && (int) $cc['perm_members_add'] === 1;
    }
    return false;
}

function check_login_rate_limit(string $username, string $ip): ?string {
    $pdo = db();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE username = ? AND created_at > (NOW() - INTERVAL 15 MINUTE)");
    $stmt->execute([$username]);
    if ((int) $stmt->fetchColumn() >= 8) {
        return 'تعداد تلاش‌های ناموفق برای این آیدی زیاد بوده؛ لطفاً ۱۵ دقیقه دیگر دوباره امتحان کنید.';
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at > (NOW() - INTERVAL 15 MINUTE)");
    $stmt->execute([$ip]);
    if ((int) $stmt->fetchColumn() >= 20) {
        return 'تعداد تلاش‌های ورود از این دستگاه زیاد بوده؛ لطفاً کمی بعد دوباره امتحان کنید.';
    }
    return null;
}

function record_failed_login(string $username, string $ip): void {
    db()->prepare("INSERT INTO login_attempts (username, ip) VALUES (?, ?)")->execute([$username, $ip]);
}

function clear_login_attempts(string $username): void {
    db()->prepare("DELETE FROM login_attempts WHERE username = ?")->execute([$username]);
}

function notify_new_message_push(int $convId, int $senderId, string $senderName, string $type, ?string $body): void {
    $pdo = db();

    $stmt = $pdo->prepare("SELECT type, title FROM conversations WHERE id = ? LIMIT 1");
    $stmt->execute([$convId]);
    $conv = $stmt->fetch();
    if (!$conv) return;

    $isGroup = $conv['type'] === 'group';
    $isChannel = $conv['type'] === 'channel';
    $title = ($isGroup || $isChannel) ? ($conv['title'] ?: ($isChannel ? 'کانال' : 'گروه')) : $senderName;
    $preview = msg_type_snippet($type, $body);
    $notifBody = $isGroup ? ($senderName . ': ' . $preview) : $preview;

    $stmt = $pdo->prepare("SELECT cm.user_id, cm.is_muted, u.mute_all, u.notif_preview
        FROM conversation_members cm JOIN users u ON u.id = cm.user_id
        WHERE cm.conversation_id = ? AND cm.user_id != ?");
    $stmt->execute([$convId, $senderId]);

    foreach ($stmt->fetchAll() as $member) {
        $isMuted = (int) $member['is_muted'] === 1 || (int) $member['mute_all'] === 1;
        $showPreview = (int) $member['notif_preview'] === 1;

        if (!$isMuted) {
            create_notification((int) $member['user_id'], 'message', $title, $showPreview ? $notifBody : 'پیام جدید', $convId, $senderId);
        }

        if ($isMuted) continue;
        try {
            notify_user_push((int) $member['user_id'], [
                'type' => 'message',
                'title' => $title,
                'body' => $showPreview ? $notifBody : 'پیام جدید',
                'url' => 'index.php?conv=' . $convId,
                'tag' => 'conv-' . $convId,
                'convId' => $convId,
                'ts' => time(),
            ], ['urgency' => 'high']);
        } catch (\Throwable $e) {
            // خطای ارسال پوش نباید مانع تحویل پیام در برنامه شود
        }
    }
}

function gregorian_to_jalali(int $gy, int $gm, int $gd): array {
    $gdm = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400) + $gd + $gdm[$gm - 1];
    $jy = -1595 + (33 * intdiv($days, 12053));
    $days %= 12053;
    $jy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) { $jy += intdiv($days - 1, 365); $days = ($days - 1) % 365; }
    if ($days < 186) { $jm = 1 + intdiv($days, 31); $jd = 1 + ($days % 31); }
    else { $jm = 7 + intdiv($days - 186, 30); $jd = 1 + (($days - 186) % 30); }
    return [$jy, $jm, $jd];
}

function fmt_jalali(string $dt, bool $longMonth = false): string {
    $ts = strtotime($dt);
    [$jy, $jm, $jd] = gregorian_to_jalali((int) date('Y', $ts), (int) date('n', $ts), (int) date('j', $ts));
    if ($longMonth) {
        $names = ['', 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
        return fa_digits($jd . ' ' . $names[$jm] . ' ' . $jy);
    }
    return fa_digits(sprintf('%04d/%02d/%02d', $jy, $jm, $jd));
}

function fmt_list_time(string $dt): string {
    $ts = strtotime($dt);
    if (date('Y-m-d', $ts) === date('Y-m-d')) return fa_digits(date('H:i', $ts));
    if (date('Y-m-d', $ts) === date('Y-m-d', strtotime('-1 day'))) return 'دیروز';
    return fmt_jalali($dt);
}

function generate_app_icon_png(int $size, string $accentKey): string {
    $accentMap = ['sky'=>[42,171,238],'leaf'=>[37,211,102],'rose'=>[224,87,138],'violet'=>[139,92,246],'amber'=>[232,145,43],'slate'=>[91,114,133],'gold'=>[242,189,58]];
    $rgb = $accentMap[$accentKey] ?? $accentMap['gold'];
    $logo = __DIR__ . '/assets/logo/logo-1024.png';
    if (is_file($logo) && function_exists('imagecreatefrompng')) {
        $src = @imagecreatefrompng($logo);
        if ($src) {
            $out = imagecreatetruecolor($size, $size);
            imagealphablending($out, false);
            imagesavealpha($out, true);
            imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
            imagecopyresampled($out, $src, 0, 0, 0, 0, $size, $size, imagesx($src), imagesy($src));
            ob_start();
            imagepng($out);
            $png = ob_get_clean();
            imagedestroy($src);
            imagedestroy($out);
            return $png;
        }
    }

    $img = imagecreatetruecolor($size, $size);
    imagesavealpha($img, true);
    imagealphablending($img, true);
    $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
    imagefill($img, 0, 0, $transparent);

    $bg = imagecolorallocate($img, $rgb[0], $rgb[1], $rgb[2]);
    imagefilledellipse($img, (int) ($size / 2), (int) ($size / 2), $size, $size, $bg);

    $white = imagecolorallocate($img, 255, 255, 255);
    $r = $size * 0.28;
    $cx = $size / 2; $cy = $size * 0.46;
    imagefilledellipse($img, (int) $cx, (int) $cy, (int) ($r * 2), (int) ($r * 1.7), $white);
    $tailPts = [
        (int) ($cx - $r * 0.5), (int) ($cy + $r * 0.6),
        (int) ($cx - $r * 0.1), (int) ($cy + $r * 0.6),
        (int) ($cx - $r * 0.35), (int) ($cy + $r * 1.15),
    ];
    imagefilledpolygon($img, $tailPts, $white);
    $dot = imagecolorallocate($img, $rgb[0], $rgb[1], $rgb[2]);
    $dr = $r * 0.13;
    foreach ([-0.42, 0, 0.42] as $dx) {
        imagefilledellipse($img, (int) ($cx + $dx * $r), (int) $cy, (int) ($dr * 2), (int) ($dr * 2), $dot);
    }

    ob_start();
    imagepng($img);
    $png = ob_get_clean();
    imagedestroy($img);
    return $png;
}

function build_ico_from_pngs(array $pngsBySize): string {
    $count = count($pngsBySize);
    $header = pack('vvv', 0, 1, $count);
    $entries = '';
    $imagesData = '';
    $offset = 6 + ($count * 16);

    foreach ($pngsBySize as $size => $png) {
        $wByte = $size >= 256 ? 0 : $size;
        $hByte = $size >= 256 ? 0 : $size;
        $len = strlen($png);
        $entries .= pack('CCCCvvVV', $wByte, $hByte, 0, 0, 1, 32, $len, $offset);
        $imagesData .= $png;
        $offset += $len;
    }

    return $header . $entries . $imagesData;
}

function serve_favicon_ico(): void {
    $accent = setting('default_theme_accent', 'gold');
    $cacheDir = UPLOAD_DIR . '/icons';
    if (!is_dir($cacheDir)) @mkdir($cacheDir, 0755, true);
    $cacheFile = $cacheDir . '/favicon-' . $accent . '.ico';

    if (!is_file($cacheFile) && function_exists('imagecreatetruecolor')) {
        $pngs = [];
        foreach ([16, 32, 48] as $sz) {
            $pngs[$sz] = generate_app_icon_png($sz, $accent);
        }
        $ico = build_ico_from_pngs($pngs);
        file_put_contents($cacheFile, $ico);
    }

    header('Content-Type: image/x-icon');
    header('Cache-Control: public, max-age=604800');
    if (ob_get_level() > 0) ob_clean();
    if (is_file($cacheFile)) {
        readfile($cacheFile);
    } else {
        http_response_code(404);
    }
}

function initials_for(string $name): string {
    $name = trim($name);
    if ($name === '') return '؟';
    $parts = preg_split('/\s+/', $name);
    if (count($parts) > 1) {
        return mb_substr($parts[0], 0, 1) . mb_substr($parts[1], 0, 1);
    }
    return mb_substr($name, 0, 2);
}

function send_otp_sms(string $phone, string $code): array {
    $method = setting('sms_method', 'test');
    $apiKey = setting('sms_api_key', '');

    if ($method === 'test' || $apiKey === '') {
        return ['ok' => true, 'status' => 'test_mode', 'info' => 'حالت آزمایشی فعال است - پیامکی ارسال نشد'];
    }

    if ($method === 'verify') {
        $templateId = (int) setting('sms_template_id', '0');
        $paramName  = setting('sms_template_param', 'Code');
        $url = 'https://api.sms.ir/v1/send/verify';
        $payload = json_encode([
            'mobile'     => $phone,
            'templateId' => $templateId,
            'parameters' => [['name' => $paramName, 'value' => $code]],
        ]);
    } else {
        $line = setting('sms_line_number', '');
        $template = setting('sms_bulk_text', 'کد ورود شما: {code}');
        $text = str_replace(['{code}', '{site}'], [$code, setting('site_name', 'یونیک چت')], $template);
        $url = 'https://api.sms.ir/v1/send/bulk';
        $payload = json_encode([
            'lineNumber'    => $line,
            'messageText'   => $text,
            'mobiles'       => [$phone],
            'sendDateTime'  => null,
        ]);
    }

    if (!function_exists('curl_init')) {
        return ['ok' => false, 'status' => 'error', 'info' => 'افزونهٔ cURL روی سرور فعال نیست'];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: text/plain',
            'x-api-key: ' . $apiKey,
        ],
        CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $resp = curl_exec($ch);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($resp === false) {
        return ['ok' => false, 'status' => 'error', 'info' => 'خطای اتصال: ' . $curlErr];
    }
    $data = json_decode($resp, true);
    $success = is_array($data) && isset($data['status']) && (int) $data['status'] === 1;
    return [
        'ok'     => $success,
        'status' => $success ? 'sent' : 'error',
        'info'   => $success ? 'پیامک با موفقیت ارسال شد' : ('پاسخ سرویس: ' . $resp),
    ];
}

function mailx_request(string $action, array $fields): array {
    $apiKey = setting('mailx_api_key', '');
    $apiUrl = setting('mailx_api_url', '');
    if ($apiKey === '' || $apiUrl === '') {
        return ['ok' => false, 'info' => 'کلید یا آدرس API میل ایکس تنظیم نشده است'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'info' => 'افزونهٔ cURL روی سرور فعال نیست'];
    }

    $payload = array_merge(['action' => $action, 'api_key' => $apiKey], $fields);
    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $resp = curl_exec($ch);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($resp === false) {
        return ['ok' => false, 'info' => 'خطای اتصال به Mail X: ' . $curlErr];
    }
    $data = json_decode($resp, true);
    $success = is_array($data) && !empty($data['success']);
    return [
        'ok'   => $success,
        'info' => is_array($data) && isset($data['message']) ? $data['message'] : ('پاسخ سرویس: ' . $resp),
    ];
}

function send_otp_mailx(string $email, string $purpose = 'verification'): array {
    $mxPurpose = in_array($purpose, ['verification', 'login', 'reset'], true) ? $purpose : 'verification';
    return mailx_request('send_code', ['email' => $email, 'purpose' => $mxPurpose]);
}

function verify_otp_mailx(string $email, string $code): array {
    return mailx_request('verify_code', ['email' => $email, 'code' => $code]);
}

function ensure_upload_dir(): void {
    if (!is_dir(UPLOAD_DIR)) {
        @mkdir(UPLOAD_DIR, 0755, true);
    }
    $htaccess = UPLOAD_DIR . '/.htaccess';
    $desired = "php_flag engine off\n"
        . "AddType text/plain .php .php3 .phtml .pht\n"
        . "# --- رفع خطای 412 Precondition Failed هنگام پخش/سیک ویدیو ---\n"
        . "# این خطا معمولاً وقتی رخ می‌دهد که مرورگر یک درخواست Range (برای پرش در ویدیو) با\n"
        . "# هدر If-Range همراه با ETag قدیمی می‌فرستد ولی ETag فایل روی سرور عوض شده (یا هاست/CDN آن را\n"
        . "# بازسازی کرده) و سرور درخواست را رد می‌کند. غیرفعال کردن ETag این تناقض را از بین می‌برد.\n"
        . "FileETag None\n"
        . "<IfModule mod_headers.c>\n"
        . "  Header unset ETag\n"
        . "  Header set Accept-Ranges bytes\n"
        . "</IfModule>\n";
    if (!file_exists($htaccess) || file_get_contents($htaccess) !== $desired) {
        @file_put_contents($htaccess, $desired);
    }
}

function chunk_base_dir(): string {
    $d = sys_get_temp_dir() . '/unique_chat_chunks';
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $d;
}
function chunk_dir(int $userId, string $uploadId): ?string {
    if (!preg_match('/^[a-f0-9]{24}$/', $uploadId)) return null;
    return chunk_base_dir() . '/' . $userId . '_' . $uploadId;
}
function chunk_rmdir(string $dir): void {
    if (!is_dir($dir)) return;
    foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
    @rmdir($dir);
}
function assemble_chunked_upload(int $userId, string $uploadId, int $total, string $name): ?array {
    $dir = chunk_dir($userId, $uploadId);
    if (!$dir || !is_dir($dir) || $total < 1 || $total > 70) return null;
    $out = $dir . '/assembled.bin';
    $fh = @fopen($out, 'wb');
    if (!$fh) return null;
    $size = 0;
    for ($i = 0; $i < $total; $i++) {
        $part = $dir . '/' . $i;
        if (!is_file($part)) { fclose($fh); chunk_rmdir($dir); return null; }
        $in = fopen($part, 'rb');
        $size += stream_copy_to_stream($in, $fh);
        fclose($in);
        if ($size > MAX_UPLOAD_BYTES) { fclose($fh); chunk_rmdir($dir); return null; }
    }
    fclose($fh);
    $GLOBALS['__assembled_tmp'] = $out;
    register_shutdown_function('chunk_rmdir', $dir);
    return ['name' => basename($name) ?: 'file', 'tmp_name' => $out, 'size' => $size, 'error' => UPLOAD_ERR_OK, 'type' => ''];
}
function cleanup_old_chunks(): void {
    foreach (glob(chunk_base_dir() . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        if (filemtime($d) < time() - 7200) chunk_rmdir($d);
    }
}

function handle_upload(string $fieldName, array $allowedExt, bool $verifyImage = false): array|false {
    if (empty($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) return false;
    $file = $_FILES[$fieldName];
    if ($file['size'] > MAX_UPLOAD_BYTES) return false;

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) return false;

    if ($verifyImage && @getimagesize($file['tmp_name']) === false) return false;

    // امنیت: فایلی که پسوند بی‌خطر دارد ولی محتوایش HTML/اسکریپت/PHP است (برای XSS یا اجرا روی هاست)
    // پذیرفته نمی‌شود. فایل‌های متنی ساده (txt/csv) مجازند ولی نباید شبیه اسکریپت باشند.
    $head = (string) @file_get_contents($file['tmp_name'], false, null, 0, 2048);
    if (preg_match('/<\?php|<\?=|<script|<html|<!doctype\s+html|<svg|<iframe|<body/i', $head)) return false;
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $fi ? (string) finfo_file($fi, $file['tmp_name']) : '';
        if ($fi) finfo_close($fi);
        if (in_array($mime, ['text/html', 'text/x-php', 'application/x-httpd-php', 'image/svg+xml', 'application/xhtml+xml', 'application/javascript', 'text/javascript'], true)) return false;
    }

    ensure_upload_dir();
    $safeName = bin2hex(random_bytes(12)) . '.' . $ext;
    $dest = UPLOAD_DIR . '/' . $safeName;
    $assembled = !empty($GLOBALS['__assembled_tmp']) && $file['tmp_name'] === $GLOBALS['__assembled_tmp'];
    if (!($assembled ? @rename($file['tmp_name'], $dest) : move_uploaded_file($file['tmp_name'], $dest))) return false;

    return [
        'path' => UPLOAD_URL . '/' . $safeName,
        'name' => $file['name'],
        'size' => $file['size'],
    ];
}

function attach_reactions(PDO $pdo, array $messages, int $myId): array {
    if (empty($messages)) return $messages;
    $ids = array_map(fn($m) => $m['id'], $messages);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT message_id, emoji, user_id FROM message_reactions WHERE message_id IN ($in)");
    $stmt->execute($ids);
    $rows = $stmt->fetchAll();

    $byMessage = [];
    foreach ($rows as $r) {
        $mid = (int) $r['message_id'];
        if (!isset($byMessage[$mid])) $byMessage[$mid] = [];
        $emoji = $r['emoji'];
        if (!isset($byMessage[$mid][$emoji])) $byMessage[$mid][$emoji] = ['emoji' => $emoji, 'count' => 0, 'mine' => false];
        $byMessage[$mid][$emoji]['count']++;
        if ((int) $r['user_id'] === $myId) $byMessage[$mid][$emoji]['mine'] = true;
    }

    foreach ($messages as &$m) {
        $m['reactions'] = isset($byMessage[$m['id']]) ? array_values($byMessage[$m['id']]) : [];
    }
    unset($m);
    return $messages;
}

function log_call_message(PDO $pdo, int $convId, int $callerId, string $callType, string $outcome, ?int $duration = null, ?int $calleeId = null, ?int $callId = null): void {
    $stmt = $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, type, call_type, call_outcome, call_duration) VALUES (?,?,?,?,?,?)");
    $stmt->execute([$convId, $callerId, 'call', $callType, $outcome, $duration]);
    $msgId = (int) $pdo->lastInsertId();
    $pdo->prepare("UPDATE conversation_members SET is_hidden = 0 WHERE conversation_id = ?")->execute([$convId]);
    $pdo->prepare("UPDATE conversation_members SET last_read_message_id = ? WHERE conversation_id = ? AND user_id = ? AND last_read_message_id < ?")
        ->execute([$msgId, $convId, $callerId, $msgId]);

    if ($outcome === 'missed' && $calleeId) {
        $stmt = $pdo->prepare("SELECT full_name, mute_all FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$callerId]);
        $caller = $stmt->fetch();
        $callerName = $caller['full_name'] ?? 'ناشناس';
        $typeLabel = $callType === 'video' ? 'تماس تصویری' : 'تماس صوتی';
        create_notification($calleeId, 'call_missed', $typeLabel . ' بی‌پاسخ', $callerName, $convId, $callerId);

        $memStmt = $pdo->prepare("SELECT is_muted FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
        $memStmt->execute([$convId, $calleeId]);
        $mem = $memStmt->fetch();
        $userMuted = $pdo->prepare("SELECT mute_all FROM users WHERE id = ? LIMIT 1");
        $userMuted->execute([$calleeId]);
        $muteAll = (int) ($userMuted->fetchColumn() ?: 0);
        if (!($mem && (int) $mem['is_muted'] === 1) && !$muteAll) {
            try {
                notify_user_push($calleeId, [
                    'type' => 'missed', 'ts' => time(),
                    'title' => $typeLabel . ' بی‌پاسخ',
                    'body' => $callerName,
                    'url' => 'index.php?conv=' . $convId,
                    'tag' => $callId ? ('call-' . $callId) : ('missed-' . $convId),
                    'convId' => $convId,
                ], ['urgency' => 'high', 'topic' => $callId ? ('call-' . $callId . '-end') : null]);
            } catch (\Throwable $e) { /* خطای پوش نباید مانع ثبت تماس شود */ }
        }
    }
}

function is_blocked_between(PDO $pdo, int $a, int $b): bool {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM blocks WHERE (blocker_id = ? AND blocked_id = ?) OR (blocker_id = ? AND blocked_id = ?)");
    $stmt->execute([$a, $b, $b, $a]);
    return (int) $stmt->fetchColumn() > 0;
}

function app_css(): string {
    return <<<'CSS'
* { box-sizing: border-box; margin: 0; padding: 0; }
html, body { height: 100%; }
body {
  font-family: 'Vazirmatn', 'IRANSansWeb', Tahoma, 'Segoe UI', Arial, sans-serif;
  -webkit-tap-highlight-color: transparent;
}
:root{
  --radius-lg: 14px; --radius-md: 10px; --radius-sm: 7px;
  --sidebar-w: 360px; --header-h: 60px; --speed: .22s;
  --ease: cubic-bezier(.16,1,.3,1);
  --shadow-1: 0 1px 2px rgba(0,0,0,.05), 0 4px 12px rgba(0,0,0,.06);
  --shadow-2: 0 10px 15px rgba(0,0,0,.08), 0 4px 6px rgba(0,0,0,.1);
  --shadow-3: 0 24px 60px -12px rgba(0,0,0,.28), 0 8px 20px rgba(0,0,0,.12);
}
body[data-accent="gold"][data-mode="light"]{
  --accent:#D4A017; --accent-2:#B07A0B; --accent-soft:#fbf1d3;
  --bg-app:#fffdf8; --bg-sidebar:#ffffff; --bg-chat:#f3efe6; --bg-panel:#ffffff;
  --bubble-out:#fbecc2; --bubble-out-text:#1d1a12;
  --bubble-in:#ffffff; --bubble-in-text:#1d1a12;
  --text-1:#1d1a12; --text-2:#6f6a5c; --text-3:#a8a291;
  --border:#ece6d6; --hover:#f7f3e8; --active:#fbf1d3; --tick-read:#34c759;
  --danger:#e53e3e; --input-bg:#f4f0e4;
}
body[data-accent="gold"][data-mode="dark"]{
  --accent:#F2BD3A; --accent-2:#C98A12; --accent-soft:#2a2110;
  --bg-app:#0a0a0e; --bg-sidebar:#111117; --bg-chat:#0a0a0e; --bg-panel:#111117;
  --bubble-out:#5b4510; --bubble-out-text:#fff7e0;
  --bubble-in:#1a1a22; --bubble-in-text:#f1f1f5;
  --text-1:#f1f1f5; --text-2:#9a9aa8; --text-3:#5f5f6d;
  --border:#1e1e27; --hover:#181820; --active:#221c0e; --tick-read:#34c759;
  --danger:#f26161; --input-bg:#181820;
}
body[data-accent="sky"][data-mode="light"]{
  --accent:#2AABEE; --accent-2:#229ED9; --accent-soft:#e5f5fd;
  --bg-app:#ffffff; --bg-sidebar:#ffffff; --bg-chat:#e7ecef; --bg-panel:#ffffff;
  --bubble-out:#e3f3ff; --bubble-out-text:#17212b;
  --bubble-in:#ffffff; --bubble-in-text:#17212b;
  --text-1:#17212b; --text-2:#6d7883; --text-3:#a7b0b8;
  --border:#e7eaee; --hover:#f2f5f7; --active:#e5f3fd; --tick-read:#34c759;
  --danger:#e53e3e; --input-bg:#f0f2f5;
}
body[data-accent="sky"][data-mode="dark"]{
  --accent:#2AABEE; --accent-2:#229ED9; --accent-soft:#1b2b38;
  --bg-app:#0e1621; --bg-sidebar:#17212b; --bg-chat:#0e1621; --bg-panel:#17212b;
  --bubble-out:#2b5278; --bubble-out-text:#f0f4f8;
  --bubble-in:#182533; --bubble-in-text:#e9edf1;
  --text-1:#e9edf1; --text-2:#8b98a5; --text-3:#5d6a77;
  --border:#101921; --hover:#1c2733; --active:#213243; --tick-read:#34c759;
  --danger:#f26161; --input-bg:#1c2733;
}
body[data-accent="leaf"][data-mode="light"]{
  --accent:#25D366; --accent-2:#128C7E; --accent-soft:#e3fbe8;
  --bg-app:#f0f2f5; --bg-sidebar:#ffffff; --bg-chat:#e5ddd1; --bg-panel:#ffffff;
  --bubble-out:#d9fdd3; --bubble-out-text:#111b21;
  --bubble-in:#ffffff; --bubble-in-text:#111b21;
  --text-1:#111b21; --text-2:#667781; --text-3:#9aa5ab;
  --border:#e9edef; --hover:#f5f6f6; --active:#eef4f1; --tick-read:#34c759;
  --danger:#e53e3e; --input-bg:#f0f2f5;
}
body[data-accent="leaf"][data-mode="dark"]{
  --accent:#25D366; --accent-2:#00a884; --accent-soft:#0e2a24;
  --bg-app:#111b21; --bg-sidebar:#111b21; --bg-chat:#0b141a; --bg-panel:#202c33;
  --bubble-out:#005c4b; --bubble-out-text:#e9edef;
  --bubble-in:#202c33; --bubble-in-text:#e9edef;
  --text-1:#e9edef; --text-2:#8696a0; --text-3:#5b6a72;
  --border:#222d34; --hover:#202c33; --active:#2a3942; --tick-read:#34c759;
  --danger:#f26161; --input-bg:#2a3942;
}
body[data-accent="rose"][data-mode="light"]{
  --accent:#e0578a; --accent-2:#c93c70; --accent-soft:#fce8f0;
  --bg-app:#ffffff; --bg-sidebar:#ffffff; --bg-chat:#f6eef1; --bg-panel:#ffffff;
  --bubble-out:#fbe0ea; --bubble-out-text:#2b1520;
  --bubble-in:#ffffff; --bubble-in-text:#2b1520;
  --text-1:#2b1520; --text-2:#7d6870; --text-3:#b3a1a9;
  --border:#f1e5ea; --hover:#faf1f4; --active:#fbe0ea; --tick-read:#34c759;
  --danger:#e53e3e; --input-bg:#f6eef1;
}
body[data-accent="rose"][data-mode="dark"]{
  --accent:#f07eab; --accent-2:#e0578a; --accent-soft:#3a1e29;
  --bg-app:#1c1418; --bg-sidebar:#231a1f; --bg-chat:#1c1418; --bg-panel:#231a1f;
  --bubble-out:#4a2434; --bubble-out-text:#f5e9ee;
  --bubble-in:#2b2126; --bubble-in-text:#f5e9ee;
  --text-1:#f5e9ee; --text-2:#a58e96; --text-3:#6e5c62;
  --border:#2f2429; --hover:#2b2126; --active:#3a2b32; --tick-read:#34c759;
  --danger:#f26161; --input-bg:#3a2b32;
}
body[data-accent="violet"][data-mode="light"]{
  --accent:#8b5cf6; --accent-2:#6d3ce0; --accent-soft:#efe7fd;
  --bg-app:#ffffff; --bg-sidebar:#ffffff; --bg-chat:#f0edf7; --bg-panel:#ffffff;
  --bubble-out:#e9e0fc; --bubble-out-text:#211a2e;
  --bubble-in:#ffffff; --bubble-in-text:#211a2e;
  --text-1:#211a2e; --text-2:#726a80; --text-3:#a89fb5;
  --border:#e9e4f2; --hover:#f4f1fa; --active:#e9e0fc; --tick-read:#34c759;
  --danger:#e53e3e; --input-bg:#f0edf7;
}
body[data-accent="violet"][data-mode="dark"]{
  --accent:#a684fa; --accent-2:#8b5cf6; --accent-soft:#2a2140;
  --bg-app:#171320; --bg-sidebar:#1e1929; --bg-chat:#171320; --bg-panel:#1e1929;
  --bubble-out:#3a2e57; --bubble-out-text:#efeaf8;
  --bubble-in:#241f30; --bubble-in-text:#efeaf8;
  --text-1:#efeaf8; --text-2:#9c93ab; --text-3:#645a73;
  --border:#282234; --hover:#241f30; --active:#332943; --tick-read:#34c759;
  --danger:#f26161; --input-bg:#332943;
}
body[data-accent="amber"][data-mode="light"]{
  --accent:#e8912b; --accent-2:#cc7710; --accent-soft:#fdf0dc;
  --bg-app:#ffffff; --bg-sidebar:#ffffff; --bg-chat:#f7f1e6; --bg-panel:#ffffff;
  --bubble-out:#fbe7c4; --bubble-out-text:#2c2110;
  --bubble-in:#ffffff; --bubble-in-text:#2c2110;
  --text-1:#2c2110; --text-2:#82735a; --text-3:#bcab8c;
  --border:#f1e8d6; --hover:#faf4e6; --active:#fbe7c4; --tick-read:#34c759;
  --danger:#e53e3e; --input-bg:#f7f1e6;
}
body[data-accent="amber"][data-mode="dark"]{
  --accent:#f0a83f; --accent-2:#e8912b; --accent-soft:#3a2c14;
  --bg-app:#1c1710; --bg-sidebar:#241d13; --bg-chat:#1c1710; --bg-panel:#241d13;
  --bubble-out:#4a3a1c; --bubble-out-text:#f7eee0;
  --bubble-in:#2b2318; --bubble-in-text:#f7eee0;
  --text-1:#f7eee0; --text-2:#ab9b7f; --text-3:#6e6350;
  --border:#2f2718; --hover:#2b2318; --active:#3a2f1c; --tick-read:#34c759;
  --danger:#f26161; --input-bg:#3a2f1c;
}
body[data-accent="slate"][data-mode="light"]{
  --accent:#5b7285; --accent-2:#42596b; --accent-soft:#e9eef2;
  --bg-app:#ffffff; --bg-sidebar:#ffffff; --bg-chat:#eef1f3; --bg-panel:#ffffff;
  --bubble-out:#e2e9ed; --bubble-out-text:#1c2429;
  --bubble-in:#ffffff; --bubble-in-text:#1c2429;
  --text-1:#1c2429; --text-2:#68767f; --text-3:#a1adb3;
  --border:#e6ebee; --hover:#f2f5f6; --active:#e2e9ed; --tick-read:#34c759;
  --danger:#e53e3e; --input-bg:#eef1f3;
}
body[data-accent="slate"][data-mode="dark"]{
  --accent:#7c93a5; --accent-2:#5b7285; --accent-soft:#232c33;
  --bg-app:#14181b; --bg-sidebar:#1a2024; --bg-chat:#14181b; --bg-panel:#1a2024;
  --bubble-out:#334049; --bubble-out-text:#eaeef0;
  --bubble-in:#20272b; --bubble-in-text:#eaeef0;
  --text-1:#eaeef0; --text-2:#8c99a1; --text-3:#5b666c;
  --border:#242c31; --hover:#20272b; --active:#2a333a; --tick-read:#34c759;
  --danger:#f26161; --input-bg:#2a333a;
}
body[data-fontsize="small"]{ --font-scale: .92; }
body[data-fontsize="medium"]{ --font-scale: 1; }
body[data-fontsize="large"]{ --font-scale: 1.1; }
.bubble, .chat-item-msg, #messagesEl, .contact-row, .member-row{ font-size: calc(1em * var(--font-scale, 1)); }
body[data-wallpaper="dots"] #messagesEl{ background-image: radial-gradient(var(--border) 1px, transparent 1px); background-size: 18px 18px; }
body[data-wallpaper="soft"] #messagesEl{ background: linear-gradient(180deg, var(--accent-soft), var(--bg-chat)); }
body[data-wallpaper="paper"] #messagesEl{ background-image: repeating-linear-gradient(135deg, var(--border) 0, var(--border) 1px, transparent 1px, transparent 14px); }
body { background: var(--bg-app); color: var(--text-1); transition: background var(--speed), color var(--speed); }
@media (prefers-reduced-motion: reduce){ *{ animation-duration:.001ms !important; transition-duration:.001ms !important; } }
button { font-family: inherit; cursor: pointer; border: none; background: none; color: inherit; }
button:active{ transform: scale(.96); }
input, textarea { font-family: inherit; color: inherit; border: none; outline: none; background: none; }
:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; border-radius: 4px; }
::-webkit-scrollbar{ width:7px; height:7px; }
::-webkit-scrollbar-thumb{ background: var(--text-3); border-radius: 10px; opacity:.6; }
::-webkit-scrollbar-thumb:hover{ background: var(--text-2); }
::-webkit-scrollbar-track{ background: transparent; }
a { color: var(--accent); }

.icon-btn{ width:38px; height:38px; border-radius:50%; display:flex; align-items:center; justify-content:center; color: var(--text-2); transition: background var(--speed) var(--ease), color var(--speed) var(--ease), transform .15s var(--ease); flex-shrink:0; }
.icon-btn:hover{ background: var(--hover); color: var(--text-1); transform: scale(1.08); }
.icon-btn:active{ transform: scale(.9); }
.icon-btn svg{ width:20px; height:20px; }
.icon-btn.is-active{ color: var(--accent); background: var(--accent-soft); }

.auth-wrap{
  min-height:100vh; display:flex; align-items:center; justify-content:center; padding:20px; position:relative; overflow:hidden;
  background:
    radial-gradient(circle at 15% 20%, color-mix(in srgb, var(--accent) 22%, transparent), transparent 45%),
    radial-gradient(circle at 85% 80%, color-mix(in srgb, var(--accent-2) 20%, transparent), transparent 45%),
    var(--bg-chat);
}
.auth-wrap::before, .auth-wrap::after{
  content:''; position:absolute; border-radius:50%; filter: blur(60px); opacity:.35; z-index:0; pointer-events:none;
  animation: authFloat 14s var(--ease) infinite alternate;
}
.auth-wrap::before{ width:340px; height:340px; top:-120px; inset-inline-start:-100px; background: var(--accent); }
.auth-wrap::after{ width:280px; height:280px; bottom:-100px; inset-inline-end:-80px; background: var(--accent-2); animation-delay: -7s; }
@keyframes authFloat{ from{ transform: translate(0,0) scale(1); } to{ transform: translate(20px,30px) scale(1.12); } }
.auth-card{
  width:100%; max-width:380px; background: color-mix(in srgb, var(--bg-panel) 88%, transparent);
  backdrop-filter: blur(18px); -webkit-backdrop-filter: blur(18px);
  border:1px solid color-mix(in srgb, var(--text-1) 6%, transparent);
  border-radius:22px; box-shadow: var(--shadow-3); padding:36px 28px; position:relative; z-index:1;
  animation: authCardIn .5s var(--ease) both;
}
@keyframes authCardIn{ from{ opacity:0; transform: translateY(16px) scale(.98); } to{ opacity:1; transform:none; } }
.auth-logo{
  width:64px; height:64px; border-radius:18px; margin:0 auto 18px; background: linear-gradient(135deg, var(--accent), var(--accent-2));
  display:flex; align-items:center; justify-content:center; color:#fff;
  box-shadow: 0 10px 24px -6px color-mix(in srgb, var(--accent) 60%, transparent), inset 0 1px 0 rgba(255,255,255,.25);
}
.auth-logo svg{ width:32px; height:32px; }
.auth-title{ font-size:20px; font-weight:800; text-align:center; margin-bottom:6px; letter-spacing:-.2px; }
.auth-sub{ font-size:13.5px; color: var(--text-2); text-align:center; margin-bottom:26px; line-height:1.8; }
.auth-field{ margin-bottom:14px; }
.auth-field input{
  width:100%; background: var(--input-bg); border-radius:12px; padding:14px; font-size:16px; text-align:center; letter-spacing:.5px;
  border:1.5px solid transparent; transition: border-color .18s var(--ease), box-shadow .18s var(--ease);
}
.auth-field input:focus{ border-color: var(--accent); box-shadow: 0 0 0 4px color-mix(in srgb, var(--accent) 16%, transparent); }
.auth-btn{
  width:100%; background: linear-gradient(135deg, var(--accent), var(--accent-2)); background-size:160% 160%; background-position:0% 0%;
  color:#fff; padding:14px; border-radius:12px; font-size:15px; font-weight:700; margin-top:6px;
  transition: background-position .35s var(--ease), transform .15s var(--ease), box-shadow .2s var(--ease);
  box-shadow: 0 8px 18px -6px color-mix(in srgb, var(--accent) 55%, transparent);
}
.auth-btn:hover{ background-position:100% 100%; transform: translateY(-1px); }
.auth-btn:active{ transform: translateY(0) scale(.98); }
.auth-btn:disabled{ opacity:.55; cursor:default; transform:none; box-shadow:none; }
.auth-back{ display:block; text-align:center; margin-top:16px; font-size:13px; color: var(--text-2); }
.auth-err{ background:#fdecec; color:#c0392b; border-radius:10px; padding:10px 12px; font-size:13px; margin-bottom:14px; display:none; }
body[data-mode="dark"] .auth-err{ background:#3a1f1f; color:#ff8a8a; }
.auth-resend{ text-align:center; font-size:12.5px; color: var(--text-2); margin-top:14px; }
.auth-resend button{ color: var(--accent); font-weight:600; }
.auth-step{ display:none; }
.auth-step.active{ display:block; animation: authCardIn .35s var(--ease) both; }
.auth-foot{ text-align:center; font-size:11.5px; color: var(--text-3); margin-top:22px; }

.toast{ position:fixed; bottom:26px; left:50%; transform:translateX(-50%) translateY(20px); background:#222; color:#fff; padding:11px 20px; border-radius:24px; font-size:13.5px; opacity:0; pointer-events:none; transition: all .3s var(--ease); z-index:200; box-shadow: var(--shadow-3); white-space:nowrap; max-width:90vw; overflow:hidden; text-overflow:ellipsis; }
.toast.show{ opacity:1; transform:translateX(-50%) translateY(0); }
CSS;
}

function skin_css(): string { return <<<'SKINCSS'
:root{
  --sk-spring:cubic-bezier(.34,1.56,.64,1);
  --sk-out:cubic-bezier(.2,.8,.2,1);
  --sk-glass:color-mix(in srgb,var(--bg-sidebar) 70%,transparent);
  --sk-glow:color-mix(in srgb,var(--accent) 55%,transparent);
}
@property --skang{syntax:'<angle>';initial-value:0deg;inherits:false}
@keyframes skDrift{to{transform:translate3d(-3%,2.5%,0) scale(1.08)}}
@keyframes skSpin{to{transform:rotate(360deg)}}
@keyframes skAng{to{--skang:360deg}}
@keyframes skFloat{0%,100%{transform:translateY(0)}50%{transform:translateY(-10px)}}
@keyframes skPulse{0%,100%{transform:scale(1)}50%{transform:scale(1.12)}}
@keyframes skTw{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.25;transform:scale(.55)}}
@keyframes skRise{from{opacity:0;transform:translateY(18px) scale(.98)}to{opacity:1;transform:none}}
@keyframes skBub{0%{opacity:0;transform:translateY(14px) scale(.86)}60%{opacity:1;transform:translateY(-2px) scale(1.03)}100%{transform:none}}
@keyframes skBeat{0%,100%{box-shadow:0 0 0 0 var(--sk-glow)}60%{box-shadow:0 0 0 7px transparent}}
@keyframes skSheen{to{transform:translateX(-130%)}}
@keyframes skRip{to{transform:scale(1);opacity:0}}
@keyframes skBounceDot{0%,60%,100%{transform:translateY(0)}30%{transform:translateY(-3.2px)}}
@keyframes skWave{0%{opacity:.15}40%{opacity:1}100%{opacity:.15}}
@keyframes skRing{0%,100%{transform:rotate(0)}12%{transform:rotate(16deg)}26%{transform:rotate(-14deg)}40%{transform:rotate(9deg)}55%{transform:rotate(-5deg)}70%{transform:rotate(0)}}
@keyframes skBlinkI{0%,88%,100%{transform:scaleY(1)}93%{transform:scaleY(.1)}}
@keyframes skFly{0%,100%{transform:translate(0,0)}50%{transform:translate(2px,-2px)}}
@keyframes skWig{0%,100%{transform:rotate(0)}30%{transform:rotate(-10deg)}70%{transform:rotate(8deg)}}
@keyframes skGlint{0%,70%,100%{opacity:0;transform:translate(-2px,2px)}85%{opacity:1;transform:none}}
@keyframes skRec{0%,70%,100%{opacity:1}85%{opacity:.15}}
@keyframes skEq{0%,100%{transform:scaleY(.4)}50%{transform:scaleY(1)}}

.app{isolation:isolate}
.app::before{content:'';position:fixed;inset:-20%;z-index:-1;pointer-events:none;
  background:
    radial-gradient(760px 560px at 100% -5%,color-mix(in srgb,var(--accent) 36%,transparent),transparent 62%),
    radial-gradient(680px 560px at -5% 105%,color-mix(in srgb,var(--accent-2) 28%,transparent),transparent 62%),
    radial-gradient(420px 360px at 55% 50%,color-mix(in srgb,var(--accent) 7%,transparent),transparent 70%)}
@media (min-width:861px) and (hover:hover){.app::before{will-change:transform;animation:skDrift 30s ease-in-out infinite alternate}}
.sidebar{background:color-mix(in srgb,var(--bg-sidebar) 84%,transparent)}
.empty-state{background:transparent}
body[data-wallpaper="default"] .messages{background-color:transparent;
  background-image:radial-gradient(color-mix(in srgb,var(--text-1) 9%,transparent) .7px,transparent .7px);background-size:18px 18px}
.chat-header{background:var(--sk-glass);backdrop-filter:blur(20px) saturate(1.5);-webkit-backdrop-filter:blur(20px) saturate(1.5);
  border-bottom:1px solid color-mix(in srgb,var(--accent) 14%,var(--border));box-shadow:0 14px 30px -24px #000}
.sidebar-header{position:relative}
.sidebar-header::after{content:'';position:absolute;inset-inline:12px;bottom:0;height:1px;background:linear-gradient(90deg,transparent,color-mix(in srgb,var(--accent) 55%,transparent),transparent);opacity:.7}

.brand-mark{box-shadow:0 8px 20px -8px var(--sk-glow);position:relative;overflow:hidden}
.brand-mark::after,.auth-logo::after{content:'';position:absolute;inset:0;background:linear-gradient(110deg,transparent 35%,rgba(255,255,255,.55) 50%,transparent 65%);transform:translateX(130%);animation:skSheen 4.5s ease-in-out 3}
.search-box{background:color-mix(in srgb,var(--input-bg) 75%,transparent);border:1px solid transparent;transition:border-color .25s,box-shadow .25s,transform .3s var(--sk-spring)}
.search-box:focus-within{border-color:color-mix(in srgb,var(--accent) 50%,transparent);box-shadow:0 0 0 4px color-mix(in srgb,var(--accent) 14%,transparent);transform:translateY(-1px)}

.chat-item{border-radius:18px;margin:2px 8px;width:calc(100% - 16px);transition:background .25s,transform .3s var(--sk-spring),box-shadow .3s}
.chat-item:hover{background:color-mix(in srgb,var(--accent) 7%,transparent);transform:translateY(-1px)}
.chat-item:active{transform:scale(.975)}
.chat-item.active{background:linear-gradient(100deg,color-mix(in srgb,var(--accent) 20%,transparent),color-mix(in srgb,var(--accent) 5%,transparent));
  box-shadow:inset 0 0 0 1px color-mix(in srgb,var(--accent) 28%,transparent),0 14px 26px -18px var(--sk-glow)}
.chat-item.active::before{content:'';position:absolute;inset-inline-end:-3px;top:24%;bottom:24%;width:4px;border-radius:4px;background:linear-gradient(var(--accent),var(--accent-2));box-shadow:0 0 12px var(--sk-glow)}
.chat-list.sk-first .chat-item{animation:skRise .5s var(--sk-out) both}
.chat-list.sk-first .chat-item:nth-child(2){animation-delay:.04s}.chat-list.sk-first .chat-item:nth-child(3){animation-delay:.08s}.chat-list.sk-first .chat-item:nth-child(4){animation-delay:.12s}
.chat-list.sk-first .chat-item:nth-child(5){animation-delay:.16s}.chat-list.sk-first .chat-item:nth-child(n+6){animation-delay:.2s}
.chat-item .avatar{box-shadow:0 0 0 2px var(--bg-sidebar),0 0 0 3.5px color-mix(in srgb,var(--accent) 35%,transparent),0 8px 18px -8px rgba(0,0,0,.5);transition:transform .35s var(--sk-spring)}
.chat-item:hover .avatar{transform:scale(1.06) rotate(-3deg)}
.chat-item:has(.unread-badge:not(.muted)) .avatar{box-shadow:0 0 0 2px var(--bg-sidebar),0 0 0 3.5px var(--accent),0 0 18px -2px var(--sk-glow)}
.avatar{background-image:linear-gradient(160deg,rgba(255,255,255,.18),transparent 55%)}
.avatar .online-dot{box-shadow:0 0 8px #3ecf6e}
.unread-badge{background:linear-gradient(135deg,var(--accent),var(--accent-2));animation:skBeat 2.4s ease-out 2;min-width:22px;height:22px;border-radius:11px}
.unread-badge.muted{background:var(--text-3);animation:none}
.chat-item-time.unread-time{text-shadow:0 0 14px var(--sk-glow)}
.section-label{letter-spacing:.2px;text-transform:none;background:linear-gradient(90deg,var(--accent),var(--accent-2));-webkit-background-clip:text;background-clip:text;color:transparent;font-weight:700}

.empty-state .glyph{position:relative;animation:skFloat 5.5s ease-in-out infinite;box-shadow:0 0 70px -12px var(--sk-glow),inset 0 0 0 1px color-mix(in srgb,var(--accent) 22%,transparent)}
.empty-state .glyph::before{content:'';position:absolute;inset:-14px;border-radius:50%;border:1.5px dashed color-mix(in srgb,var(--accent) 40%,transparent);animation:skSpin 24s linear infinite}
.empty-state .glyph::after{content:'';position:absolute;inset:-30px;border-radius:50%;border:1px solid color-mix(in srgb,var(--accent) 16%,transparent);animation:skPulse 4s ease-in-out infinite}
.empty-state h2{background:linear-gradient(100deg,var(--text-1),var(--accent));-webkit-background-clip:text;background-clip:text;color:transparent}

.bubble{border-radius:20px;animation:none}
.msg-row.skin-in .bubble{animation:skBub .5s var(--sk-spring) both}
.msg-row.out .bubble{border-start-end-radius:6px;
  background:linear-gradient(135deg,var(--bubble-out),color-mix(in srgb,var(--bubble-out) 80%,var(--accent-2)));
  box-shadow:0 10px 24px -14px var(--sk-glow),0 1px 0 rgba(255,255,255,.12) inset}
.msg-row.in .bubble{border-start-start-radius:6px;background:color-mix(in srgb,var(--bubble-in) 92%,transparent);
  border:1px solid color-mix(in srgb,var(--text-1) 7%,transparent)}
.date-sep{background:color-mix(in srgb,var(--bg-sidebar) 88%,transparent);border:1px solid var(--border);font-weight:600}
.bubble .tick.read{filter:drop-shadow(0 0 4px color-mix(in srgb,var(--tick-read) 70%,transparent))}

.chat-input-bar{background:transparent;border-top:0;padding:8px 12px calc(10px + env(safe-area-inset-bottom));gap:7px}
.input-pill{background:var(--sk-glass);backdrop-filter:blur(18px) saturate(1.4);-webkit-backdrop-filter:blur(18px) saturate(1.4);border:1px solid color-mix(in srgb,var(--accent) 22%,var(--border));border-radius:26px;
  box-shadow:0 14px 32px -22px #000;transition:border-color .25s,box-shadow .3s,transform .3s var(--sk-spring)}
.input-pill:focus-within{border-color:color-mix(in srgb,var(--accent) 55%,transparent);box-shadow:0 0 0 4px color-mix(in srgb,var(--accent) 13%,transparent),0 14px 32px -20px var(--sk-glow);transform:translateY(-1px)}
.send-fab{width:48px;height:48px;position:relative;overflow:hidden;box-shadow:0 12px 26px -8px var(--sk-glow);transition:transform .3s var(--sk-spring),box-shadow .25s}
.send-fab:hover{transform:scale(1.08) rotate(-6deg);box-shadow:0 16px 32px -8px var(--sk-glow)}
.send-fab svg{width:22px;height:22px}
.send-fab::after{content:'';position:absolute;inset:0;background:linear-gradient(120deg,transparent 35%,rgba(255,255,255,.45) 50%,transparent 65%);transform:translateX(130%)}
.send-fab:hover::after{animation:skSheen 1.1s ease-out 1}

.icon-btn{position:relative;overflow:hidden;border-radius:50%;transition:background .2s,transform .25s var(--sk-spring),color .2s}
.icon-btn:hover{background:color-mix(in srgb,var(--accent) 12%,transparent);color:var(--accent)}
.icon-btn:active{transform:scale(.86)}
.auth-btn,.mini-btn{position:relative;overflow:hidden}
.sk-rip{position:absolute;border-radius:50%;background:rgba(255,255,255,.38);transform:scale(0);animation:skRip .65s ease-out forwards;pointer-events:none}
.icon-btn .sk-rip,.chat-item .sk-rip{background:color-mix(in srgb,var(--accent) 30%,transparent)}
.chat-item,.settings-row{overflow:hidden}

.panel{background:color-mix(in srgb,var(--bg-panel) 90%,transparent);backdrop-filter:blur(26px) saturate(1.4);-webkit-backdrop-filter:blur(26px) saturate(1.4);
  transition:transform .5s var(--sk-spring),visibility 0s .5s;visibility:hidden}
.panel:not(.open){box-shadow:none}
.panel.open{visibility:visible;transition:transform .5s var(--sk-spring),visibility 0s}
.overlay{backdrop-filter:blur(5px);-webkit-backdrop-filter:blur(5px)}
.dropdown,.context-menu,.attach-menu,.emoji-picker{background:color-mix(in srgb,var(--bg-panel) 88%,transparent);backdrop-filter:blur(22px) saturate(1.5);-webkit-backdrop-filter:blur(22px) saturate(1.5);
  border:1px solid color-mix(in srgb,var(--accent) 12%,var(--border));border-radius:20px;box-shadow:0 24px 50px -14px rgba(0,0,0,.55)}
.dropdown.open,.context-menu.open,.attach-menu.open{animation:skBub .4s var(--sk-spring)}
.dropdown button:hover,.context-menu button:hover{background:color-mix(in srgb,var(--accent) 11%,transparent)}
.attach-item .a-ico{transition:transform .35s var(--sk-spring);box-shadow:0 10px 20px -10px currentColor}
.attach-item:hover .a-ico{transform:translateY(-4px) scale(1.1) rotate(-5deg)}
.settings-row{transition:background .2s,transform .25s var(--sk-spring)}
.settings-row:active{transform:scale(.98)}
.auth-btn{box-shadow:0 14px 28px -12px var(--sk-glow)}

.ks{fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.kf{fill:currentColor;fill-opacity:.17;stroke:none}
.kf.ks{fill-opacity:.2;stroke:currentColor}
.ka{fill:none;stroke:var(--sk-a,var(--accent-2));stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.kaf{fill:var(--sk-a,var(--accent-2));stroke:none}
.kic{overflow:visible}
.kic *{transform-box:fill-box;transform-origin:center;animation-play-state:paused}
:is(button:hover,button:focus-visible,.bn-item.active,.live,.attach-item:hover) .kic *,.kic.live *{animation-play-state:running}
.k-chat .d1,.k-chat .d2,.k-chat .d3{animation:skBounceDot 1.2s ease-in-out infinite}
.k-chat .d2{animation-delay:.15s}.k-chat .d3{animation-delay:.3s}
.k-ch .w1,.k-ch .w2{animation:skWave 1.6s ease-in-out infinite}.k-ch .w2{animation-delay:.3s}
.k-ph .w1,.k-ph .w2{animation:skWave 1.5s ease-in-out infinite}.k-ph .w2{animation-delay:.25s}
.k-ph .hs{transform-origin:50% 60%;animation:skRing 2.2s ease-in-out infinite}
.k-vd .rec{animation:skRec 1.6s ease-in-out infinite}
.k-sr .gl{animation:skGlint 2.6s ease-in-out infinite}
.k-mr .m1,.k-mr .m2,.k-mr .m3{transform-origin:50% 100%;animation:skEq 1s ease-in-out infinite}.k-mr .m2{animation-delay:.2s}.k-mr .m3{animation-delay:.4s}
.k-em .ey{animation:skBlinkI 3.2s infinite}
.k-at .cl{animation:skWig 1.6s ease-in-out infinite}
.k-sd .pl{animation:skFly 1.4s ease-in-out infinite}
.k-bl .bg{transform-origin:50% 12%;animation:skRing 2.4s ease-in-out infinite}
.k-gr .p2{animation:skPulse 2.4s ease-in-out infinite}
.k-mn .o1,.k-mn .o2,.k-mn .o3{animation:skBounceDot 1.2s ease-in-out infinite}.k-mn .o2{animation-delay:.15s}.k-mn .o3{animation-delay:.3s}
.k-hb .h2{transition:transform .3s var(--sk-spring)}
button:hover .k-hb .h2{transform:scaleX(.6)}

@media (max-width:860px){
  .bottom-nav{inset-inline:12px;bottom:calc(10px + env(safe-area-inset-bottom));max-width:520px;margin-inline:auto;
    border:1px solid color-mix(in srgb,var(--accent) 14%,var(--border));border-radius:30px;padding:6px;
    background:color-mix(in srgb,var(--bg-sidebar) 72%,transparent);backdrop-filter:blur(24px) saturate(1.6);-webkit-backdrop-filter:blur(24px) saturate(1.6);
    box-shadow:0 24px 50px -14px rgba(0,0,0,.6),0 0 0 1px rgba(255,255,255,.03) inset,0 10px 40px -20px var(--sk-glow)}
  .bn-item::before{display:none}
  .bn-ind{position:absolute;top:6px;bottom:6px;border-radius:24px;pointer-events:none;left:0;width:0;
    background:linear-gradient(135deg,color-mix(in srgb,var(--accent) 34%,transparent),color-mix(in srgb,var(--accent-2) 20%,transparent));
    border:1px solid color-mix(in srgb,var(--accent) 45%,transparent);
    box-shadow:0 0 26px -4px var(--sk-glow),inset 0 1px 0 rgba(255,255,255,.14);
    transition:left .5s var(--sk-spring),width .5s var(--sk-spring)}
  .bn-item{z-index:1;padding:8px 4px 6px;border-radius:24px;--sk-a:currentColor;transition:color .25s}
  .bn-item svg{width:25px;height:25px;transition:transform .45s var(--sk-spring)}
  .bn-item.active{color:#fff;--sk-a:var(--accent-2)}
  body[data-mode="light"] .bn-item.active{color:var(--accent)}
  .bn-item.active svg{transform:translateY(-3px) scale(1.15);filter:drop-shadow(0 4px 10px var(--sk-glow))}
  .bn-item b{font-size:10.5px;transition:opacity .3s,transform .3s var(--sk-spring)}
  .bn-item.active b{font-weight:800;transform:translateY(-1px)}
  .bn-item:active svg{transform:scale(.82)}
  .bn-item .badge-dot{box-shadow:0 0 0 2.5px var(--bg-sidebar)}
  .chat-list{padding-bottom:104px}
  .app.tab-groups .chat-list,.chat-list{scroll-padding-bottom:104px}
}

.auth-card{position:relative;border:0;box-shadow:0 40px 80px -30px rgba(0,0,0,.65),0 0 80px -20px var(--sk-glow)}
.auth-card::after{content:'';position:absolute;inset:0;border-radius:inherit;padding:1.5px;pointer-events:none;
  background:conic-gradient(from var(--skang),transparent 0 50%,var(--accent) 72%,var(--accent-2) 88%,transparent);
  -webkit-mask:linear-gradient(#000 0 0) content-box,linear-gradient(#000 0 0);-webkit-mask-composite:xor;mask-composite:exclude;animation:skAng 7s linear infinite}
.auth-card>*{animation:skRise .7s var(--sk-out) both}
.auth-card>*:nth-child(2){animation-delay:.07s}.auth-card>*:nth-child(3){animation-delay:.14s}.auth-card>*:nth-child(4){animation-delay:.2s}.auth-card>*:nth-child(n+5){animation-delay:.26s}
.auth-logo{position:relative;overflow:hidden;animation:skFloat 5s ease-in-out infinite,skRise .7s var(--sk-out) both;width:72px;height:72px;border-radius:22px}
.auth-logo svg{width:36px;height:36px}
.auth-tabs{position:relative}
.auth-tab-btn{transition:all .35s var(--sk-spring)}
.auth-tab-btn.active{box-shadow:0 8px 18px -8px var(--sk-glow)}
.auth-field input{border-radius:16px;transition:border-color .25s,box-shadow .3s,transform .3s var(--sk-spring)}
.auth-field input:focus{transform:translateY(-2px)}
.auth-btn{position:relative;overflow:hidden;border-radius:16px;padding:15px}
.auth-btn::after{content:'';position:absolute;inset:0;background:linear-gradient(120deg,transparent 35%,rgba(255,255,255,.4) 50%,transparent 65%);transform:translateX(130%);animation:skSheen 4s ease-in-out 3}
.auth-title{background:linear-gradient(100deg,var(--text-1),var(--accent));-webkit-background-clip:text;background-clip:text;color:transparent}

*{scrollbar-width:thin;scrollbar-color:color-mix(in srgb,var(--accent) 35%,transparent) transparent}
::-webkit-scrollbar{width:7px;height:7px}
::-webkit-scrollbar-thumb{background:color-mix(in srgb,var(--accent) 32%,transparent);border-radius:8px}
::selection{background:color-mix(in srgb,var(--accent) 35%,transparent)}
:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
@media (prefers-reduced-motion:reduce){
  *,*::before,*::after{animation-duration:.001s!important;animation-iteration-count:1!important;transition-duration:.001s!important}
}

body[data-mode="dark"] .msg-row.out .bubble{
  background:linear-gradient(135deg,color-mix(in srgb,var(--accent) 74%,#050b16),color-mix(in srgb,var(--accent-2) 66%,#050b16));color:#fff;
  box-shadow:0 12px 28px -12px var(--sk-glow),0 1px 0 rgba(255,255,255,.18) inset}
body[data-mode="dark"] .msg-row.out .bubble .b-time,body[data-mode="dark"] .msg-row.out .bubble .tick{color:rgba(255,255,255,.78)}
body[data-mode="dark"] .msg-row.out .bubble .tick.read{color:#fff}
.chat-header .who-status.online{text-shadow:0 0 14px var(--sk-glow)}
.chat-header .avatar{box-shadow:0 0 0 2px var(--bg-sidebar),0 0 0 3.5px color-mix(in srgb,var(--accent) 60%,transparent)}

.chat-item{content-visibility:auto;contain-intrinsic-size:auto 68px}
.msg-row{content-visibility:auto;contain-intrinsic-size:auto 46px}
html.sk-paused *,html.sk-paused *::before,html.sk-paused *::after{animation-play-state:paused!important}
@media (max-width:860px){
  .icon-btn:hover{background:transparent;color:inherit}
  .chat-item:hover{transform:none;background:transparent}
  .chat-item.active:hover{background:linear-gradient(100deg,color-mix(in srgb,var(--accent) 20%,transparent),color-mix(in srgb,var(--accent) 5%,transparent))}
}

.avatar svg.kic{width:52%;height:52%}

.panel-header{position:relative;background:color-mix(in srgb,var(--bg-panel) 70%,transparent);backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);border-bottom-color:transparent}
.panel-header::after{content:'';position:absolute;inset-inline:14px;bottom:0;height:1px;background:linear-gradient(90deg,transparent,color-mix(in srgb,var(--accent) 55%,transparent),transparent)}
.panel-header h3,.panel-header .title,.panel-header b{background:linear-gradient(100deg,var(--text-1),var(--accent));-webkit-background-clip:text;background-clip:text;color:transparent}
.settings-tabs{gap:8px;padding:14px 12px;scrollbar-width:none;border-bottom-color:transparent}
.settings-tabs::-webkit-scrollbar{display:none}
.settings-tab-btn{transition:transform .4s var(--sk-spring),color .25s}
.settings-tab-btn .stb-ico{transition:transform .4s var(--sk-spring),background .3s,box-shadow .3s,color .25s}
.settings-tab-btn:hover .stb-ico{transform:translateY(-2px)}
.settings-tab-btn.active .stb-ico{background:linear-gradient(135deg,var(--accent),var(--accent-2));color:#fff;transform:translateY(-3px) scale(1.08);box-shadow:0 12px 24px -8px var(--sk-glow)}
.settings-tab-btn.active{font-weight:700}
.settings-tab-page{animation:skRise .45s var(--sk-out) both}
.profile-banner{height:128px;overflow:hidden}
.profile-banner::before{content:'';position:absolute;inset:-30%;
  background:radial-gradient(circle at 20% 30%,rgba(255,255,255,.38),transparent 38%),radial-gradient(circle at 82% 78%,color-mix(in srgb,var(--accent-2) 60%,#fff),transparent 40%),radial-gradient(circle at 55% 10%,rgba(255,255,255,.18),transparent 30%)}
.profile-banner::after{content:'';position:absolute;inset:0;
  background-image:radial-gradient(rgba(255,255,255,.28) 1px,transparent 1.2px);background-size:16px 16px;
  -webkit-mask-image:linear-gradient(#000,transparent 85%);mask-image:linear-gradient(#000,transparent 85%)}
@media (hover:hover){.profile-banner::before{animation:skDrift 14s ease-in-out infinite alternate}}
.profile-block .avatar.xl{position:relative;box-shadow:0 0 0 4px var(--bg-panel),0 0 0 6px color-mix(in srgb,var(--accent) 65%,transparent),0 22px 44px -14px var(--sk-glow);transition:transform .5s var(--sk-spring)}
.profile-block .avatar.xl:hover{transform:scale(1.05) rotate(-3deg)}
.profile-hero-name{background:linear-gradient(100deg,var(--text-1),var(--accent));-webkit-background-clip:text;background-clip:text;color:transparent}
.settings-row{border-radius:16px;margin:2px 8px;width:calc(100% - 16px)}
.settings-row:hover{background:color-mix(in srgb,var(--accent) 7%,transparent)}
.s-ico{background:linear-gradient(135deg,color-mix(in srgb,var(--accent) 22%,transparent),color-mix(in srgb,var(--accent-2) 12%,transparent));
  box-shadow:inset 0 0 0 1px color-mix(in srgb,var(--accent) 22%,transparent);transition:transform .35s var(--sk-spring)}
.settings-row:hover .s-ico{transform:scale(1.1) rotate(-5deg)}
.seg-btn{transition:all .3s var(--sk-spring)}
.seg-btn.active{background:linear-gradient(135deg,var(--accent),var(--accent-2))!important;color:#fff!important;box-shadow:0 10px 20px -10px var(--sk-glow)}
.field input,.field textarea,.contact-search input{border:1.5px solid transparent;transition:border-color .25s,box-shadow .3s,background .25s}
.field input:focus,.field textarea:focus,.contact-search input:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 4px color-mix(in srgb,var(--accent) 14%,transparent)}
.contact-row{border-radius:16px;margin:2px 8px;transition:background .2s,transform .3s var(--sk-spring)}
.contact-row:hover{background:color-mix(in srgb,var(--accent) 8%,transparent);transform:translateX(-2px)}
.logout-btn{border-radius:16px;transition:transform .3s var(--sk-spring),box-shadow .3s}
.logout-btn:hover{transform:translateY(-2px);box-shadow:0 14px 26px -14px #e0343c}
.group-create-fab{background:linear-gradient(135deg,var(--accent),var(--accent-2));box-shadow:0 14px 28px -8px var(--sk-glow);transition:transform .3s var(--sk-spring)}
.group-create-fab:hover{transform:scale(1.1) rotate(8deg)}
.photo-gallery>*{transition:transform .3s var(--sk-spring)}
.photo-gallery>*:hover{transform:scale(1.06)}
.avatar.xl{position:relative;box-shadow:0 0 0 4px var(--bg-panel),0 0 0 6px color-mix(in srgb,var(--accent) 65%,transparent),0 22px 44px -14px var(--sk-glow)!important;transition:transform .5s var(--sk-spring)}
.avatar.xl:hover{transform:scale(1.05) rotate(-3deg)}

@keyframes skSheet{from{transform:translateY(100%)}to{transform:none}}
#stickerGifBtn{display:none!important}
.sticker-gif-panel{background:color-mix(in srgb,var(--bg-panel) 93%,transparent);backdrop-filter:blur(22px) saturate(1.4);-webkit-backdrop-filter:blur(22px) saturate(1.4);
  border:1px solid color-mix(in srgb,var(--accent) 18%,var(--border));border-radius:24px;
  box-shadow:0 30px 60px -20px rgba(0,0,0,.65),0 0 60px -30px var(--sk-glow)}
.sticker-gif-panel.open{animation:skBub .4s var(--sk-spring)}
@media (min-width:861px){.sticker-gif-panel{width:352px;height:420px}.emo-draft{display:none!important}}
@media (max-width:860px){
  .sticker-gif-panel{height:min(62dvh,500px);border-radius:28px 28px 0 0;border-bottom:0;padding-bottom:env(safe-area-inset-bottom)}
  .sticker-gif-panel.open{animation:skSheet .5s var(--sk-spring)}
  .sticker-gif-panel::before{content:'';position:absolute;top:7px;left:50%;width:42px;height:4px;margin-left:-21px;border-radius:4px;background:color-mix(in srgb,var(--text-3) 60%,transparent);z-index:2}
  .emoji-sheet-backdrop.open{backdrop-filter:blur(4px);-webkit-backdrop-filter:blur(4px)}
}
.sgp-tabs{margin:16px 12px 6px;padding:4px;background:var(--input-bg);border:0;border-radius:16px;gap:4px}
.sgp-tabs button{border-radius:12px;border-bottom:0!important;padding:9px 6px;transition:background .3s,color .25s,box-shadow .3s,transform .3s var(--sk-spring)}
.sgp-tabs button:active{transform:scale(.94)}
.sgp-tabs button.active{background:linear-gradient(135deg,var(--accent),var(--accent-2));color:#fff!important;box-shadow:0 8px 18px -8px var(--sk-glow)}
.sgp-cats{display:none;gap:4px;overflow-x:auto;padding:4px 12px 6px;scrollbar-width:none;flex-shrink:0}
.sgp-cats::-webkit-scrollbar{display:none}
.sgp-cats button{flex:none;width:42px;height:42px;border-radius:14px;font-size:20px;display:grid;place-items:center;opacity:.65;transition:background .2s,opacity .2s,transform .35s var(--sk-spring)}
.sgp-cats button.active{background:color-mix(in srgb,var(--accent) 18%,transparent);opacity:1;transform:translateY(-2px);box-shadow:inset 0 0 0 1px color-mix(in srgb,var(--accent) 38%,transparent)}
.sgp-cats img.emoji{width:22px;height:22px}
.sgp-body{padding:6px 10px 12px;overscroll-behavior:contain;scrollbar-width:thin}
.emo-title{font-size:12px;font-weight:800;padding:6px 6px 4px;background:linear-gradient(90deg,var(--accent),var(--accent-2));-webkit-background-clip:text;background-clip:text;color:transparent}
.emo-grid{display:grid;grid-template-columns:repeat(8,1fr);gap:2px}
.emo-grid button{aspect-ratio:1;font-size:25px;line-height:1;border-radius:12px;display:grid;place-items:center;transition:background .15s,transform .25s var(--sk-spring)}
.emo-grid button:hover{background:color-mix(in srgb,var(--accent) 12%,transparent);transform:scale(1.2)}
.emo-grid button:active{transform:scale(.78)}
.emo-grid img.emoji{width:27px;height:27px;margin:0}
@media (min-width:861px){.emo-grid{grid-template-columns:repeat(7,1fr)}}
@media (max-width:360px){.emo-grid{grid-template-columns:repeat(7,1fr)}}
.emo-draft{position:sticky;top:-6px;z-index:2;display:flex;align-items:center;gap:6px;margin:0 0 6px;padding:6px 6px 6px 8px;border-radius:16px;
  background:color-mix(in srgb,var(--input-bg) 92%,transparent);backdrop-filter:blur(10px);border:1px solid color-mix(in srgb,var(--accent) 16%,var(--border))}
.emo-draft span{flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-size:14px}
.emo-draft span.empty{color:var(--text-3)}
.emo-draft img.emoji{width:18px;height:18px;vertical-align:-3px}
.emo-draft button{width:38px;height:38px;border-radius:12px;display:grid;place-items:center;font-size:18px;color:var(--text-2);background:var(--hover);transition:transform .25s var(--sk-spring)}
.emo-draft button:active{transform:scale(.85)}
.emo-draft #emoSend{background:linear-gradient(135deg,var(--accent),var(--accent-2));color:#fff;box-shadow:0 8px 18px -8px var(--sk-glow)}
.emo-draft #emoSend svg{width:18px;height:18px}
.sgp-sticker-grid{grid-template-columns:repeat(4,1fr)!important;gap:6px!important}
.sgp-sticker-grid button{font-size:40px!important;aspect-ratio:1;border-radius:20px!important;display:grid;place-items:center;
  background:color-mix(in srgb,var(--accent) 5%,transparent);transition:transform .3s var(--sk-spring),background .2s}
.sgp-sticker-grid button:hover{transform:translateY(-4px) scale(1.1) rotate(-4deg);background:color-mix(in srgb,var(--accent) 13%,transparent)}
.sgp-sticker-grid button:active{transform:scale(.86)}
.sgp-sticker-grid img.emoji{width:44px;height:44px}
.sgp-gif-grid img,.sgp-gif-grid video{border-radius:14px;transition:transform .3s var(--sk-spring)}
.sgp-gif-grid img:hover,.sgp-gif-grid video:hover{transform:scale(1.03)}
.sgp-upload-row button{background:linear-gradient(135deg,var(--accent),var(--accent-2));color:#fff;border-radius:14px;box-shadow:0 10px 20px -10px var(--sk-glow)}
.sgp-empty{padding:40px 10px;font-size:13px}

@keyframes skRingOut{0%{transform:scale(1);opacity:.55}100%{transform:scale(1.7);opacity:0}}
@keyframes skShim{to{transform:translateX(-100%)}}
@keyframes skBlinkDot{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.35;transform:scale(.7)}}
.toast{background:color-mix(in srgb,var(--bg-panel) 92%,transparent);backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);
  border:1px solid color-mix(in srgb,var(--accent) 30%,var(--border));border-radius:99px;padding:11px 22px;
  box-shadow:0 22px 44px -14px rgba(0,0,0,.6),0 0 34px -10px var(--sk-glow);transition:opacity .3s,transform .5s var(--sk-spring)}
.jump-to-bottom-btn{background:var(--sk-glass);backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);border:1px solid color-mix(in srgb,var(--accent) 26%,var(--border));
  box-shadow:0 16px 30px -12px var(--sk-glow);transition:transform .3s var(--sk-spring)}
.jump-to-bottom-btn.show{animation:skBub .45s var(--sk-spring)}
.jump-to-bottom-btn svg{color:var(--accent)}
.jump-to-bottom-btn .jtb-badge{background:linear-gradient(135deg,var(--accent),var(--accent-2))}
.typing-bubble{border-radius:20px;background:color-mix(in srgb,var(--bubble-in) 92%,transparent);border:1px solid color-mix(in srgb,var(--text-1) 7%,transparent)}
.typing-bubble span{background:var(--accent);animation:skBounceDot 1.1s infinite ease-in-out}
.voice-play-btn{background:linear-gradient(135deg,var(--accent),var(--accent-2));box-shadow:0 8px 18px -8px var(--sk-glow);transition:transform .3s var(--sk-spring)}
.voice-play-btn:active{transform:scale(.86)}
.voice-progress-fill{background:linear-gradient(90deg,var(--accent),var(--accent-2))}
.poll-option{border-radius:14px;overflow:hidden;transition:transform .25s var(--sk-spring)}
.poll-option:active{transform:scale(.98)}
.poll-option-fill{background:linear-gradient(90deg,color-mix(in srgb,var(--accent) 34%,transparent),color-mix(in srgb,var(--accent-2) 16%,transparent))}
.record-bar{background:color-mix(in srgb,#e53e3e 14%,var(--input-bg));border:1px solid rgba(229,62,62,.35)}
.record-dot{animation:skBlinkDot 1.1s infinite;box-shadow:0 0 12px rgba(229,62,62,.8)}
.reply-preview-bar,.chat-search-bar{background:var(--sk-glass);backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);border-top-color:transparent}
.reply-preview-bar.show{animation:skRise .3s var(--sk-out)}
.reply-preview-bar .rp-body{border-inline-start:3px solid;border-image:linear-gradient(var(--accent),var(--accent-2)) 1}
.chat-search-bar input{border:1.5px solid transparent;transition:border-color .25s,box-shadow .3s}
.chat-search-bar input:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 4px color-mix(in srgb,var(--accent) 14%,transparent)}
.pinned-msg-banner{background:var(--sk-glass);backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);border-bottom:1px solid color-mix(in srgb,var(--accent) 14%,var(--border))}
.reaction-pill{border-radius:99px;transition:transform .3s var(--sk-spring),background .2s}
.reaction-pill:hover{transform:translateY(-2px) scale(1.08)}
.reaction-pill.mine{background:linear-gradient(135deg,color-mix(in srgb,var(--accent) 28%,transparent),color-mix(in srgb,var(--accent-2) 16%,transparent));box-shadow:0 6px 14px -8px var(--sk-glow)}
.emoji-react-bar{background:color-mix(in srgb,var(--bg-panel) 90%,transparent);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);border-radius:99px;
  padding:6px 10px;box-shadow:0 22px 44px -14px rgba(0,0,0,.6);animation:skBub .4s var(--sk-spring)}
.emoji-react-bar button{transition:transform .3s var(--sk-spring),background .2s}
.emoji-react-bar button:hover{background:transparent;transform:translateY(-6px) scale(1.4)}
.upload-progress-bar{background:var(--sk-glass);backdrop-filter:blur(14px)}
.upload-progress-fill{background:linear-gradient(90deg,var(--accent),var(--accent-2));position:relative;overflow:hidden}
.upload-progress-fill::after{content:'';position:absolute;inset:0;background:linear-gradient(100deg,transparent 30%,rgba(255,255,255,.5) 50%,transparent 70%);transform:translateX(100%);animation:skShim 1.4s linear infinite}
.chat-item-skeleton *{position:relative;overflow:hidden}
.chat-item-skeleton *::after{content:'';position:absolute;inset:0;background:linear-gradient(100deg,transparent 30%,color-mix(in srgb,var(--text-1) 12%,transparent) 50%,transparent 70%);transform:translateX(100%);animation:skShim 1.5s linear infinite}
.lightbox{background:rgba(4,8,14,.82);backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px)}
.lightbox.open img{border-radius:18px;box-shadow:0 40px 90px -20px #000;animation:skBub .45s var(--sk-spring)}
.lightbox-close{background:rgba(255,255,255,.12);backdrop-filter:blur(10px);border-radius:50%;transition:transform .3s var(--sk-spring)}
.lightbox-close:hover{transform:rotate(90deg) scale(1.1)}
.profile-preview-modal{backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px)}
.profile-preview-modal.open>*{animation:skBub .45s var(--sk-spring)}
.app-lock-screen{background:radial-gradient(600px 500px at 80% 0,color-mix(in srgb,var(--accent) 30%,transparent),transparent 60%),radial-gradient(600px 500px at 0 100%,color-mix(in srgb,var(--accent-2) 24%,transparent),transparent 60%),var(--bg-app)}
.app-lock-icon{position:relative;background:linear-gradient(135deg,var(--accent),var(--accent-2));color:#fff;box-shadow:0 18px 40px -12px var(--sk-glow)}
.app-lock-icon::after{content:'';position:absolute;inset:-6px;border-radius:50%;border:2px solid var(--accent);animation:skRingOut 2.4s ease-out infinite}
.app-lock-input{border-radius:18px;border:1.5px solid var(--border);transition:border-color .25s,box-shadow .3s}
.app-lock-input:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 5px color-mix(in srgb,var(--accent) 16%,transparent)}
.call-overlay{background:radial-gradient(700px 520px at 85% 0,color-mix(in srgb,var(--accent) 38%,transparent),transparent 62%),radial-gradient(620px 520px at 0 100%,color-mix(in srgb,var(--accent-2) 30%,transparent),transparent 62%),linear-gradient(160deg,#0e1826,#060a10)}
.call-avatar{position:relative;box-shadow:0 20px 50px -14px var(--sk-glow)!important}
.call-avatar::before,.call-avatar::after{content:'';position:absolute;inset:0;border-radius:50%;border:2px solid color-mix(in srgb,var(--accent) 70%,#fff);animation:skRingOut 2.6s ease-out infinite;pointer-events:none}
.call-avatar::after{animation-delay:1.3s}
.call-name{background:linear-gradient(100deg,#fff,color-mix(in srgb,var(--accent) 50%,#fff));-webkit-background-clip:text;background-clip:text;color:transparent}
.call-btn{background:rgba(255,255,255,.12);backdrop-filter:blur(12px);-webkit-backdrop-filter:blur(12px);border:1px solid rgba(255,255,255,.14);transition:transform .3s var(--sk-spring),background .2s,box-shadow .3s}
.call-btn:hover{transform:translateY(-3px) scale(1.06)}
.call-btn:active{transform:scale(.86)}
.call-btn.end,.call-btn.decline{background:linear-gradient(135deg,#ff5d62,#d4202a);border-color:transparent;box-shadow:0 14px 30px -10px rgba(229,62,62,.8)}
.call-btn.accept{background:linear-gradient(135deg,#34e08a,#1fae63);border-color:transparent;box-shadow:0 14px 30px -10px rgba(37,211,102,.8)}
.call-btn.accept::after{content:'';position:absolute;inset:0;border-radius:50%;border:2px solid #34e08a;animation:skRingOut 1.8s ease-out infinite;pointer-events:none}
.call-btn.accept{position:relative}
.call-timer{font-variant-numeric:tabular-nums;letter-spacing:1px}
.search-box{border-radius:18px}
.search-box input{caret-color:var(--accent)}

@keyframes skDots{0%{content:''}25%{content:'.'}50%{content:'..'}75%{content:'...'}}
@keyframes skPhone{0%,100%{transform:rotate(0)}10%,30%,50%{transform:rotate(-14deg)}20%,40%,60%{transform:rotate(14deg)}70%{transform:rotate(0)}}
@keyframes skSlideDown{from{opacity:0;transform:translateY(-120%)}to{opacity:1;transform:none}}
.call-overlay{overflow:hidden;--pip-w:112px;--pip-h:152px}
.call-overlay::before,.call-overlay::after{content:'';position:absolute;left:0;right:0;pointer-events:none;z-index:1;opacity:0;transition:opacity .4s}
.call-overlay::before{top:0;height:170px;background:linear-gradient(rgba(0,0,0,.6),transparent)}
.call-overlay::after{bottom:0;height:230px;background:linear-gradient(transparent,rgba(0,0,0,.65))}
.call-overlay[data-state="active"][data-type="video"]::before,.call-overlay[data-state="active"][data-type="video"]::after{opacity:1}
.call-top,.call-controls,.call-incoming-actions{position:relative;z-index:3}
.call-status-text::after{content:'';display:inline-block;width:1.4em;text-align:right;animation:skDots 1.4s steps(1) infinite}
.call-overlay[data-state="active"] .call-status-text::after{display:none}
.call-overlay[data-state="incoming"] .call-btn.accept{animation:skPhone 1.6s ease-in-out infinite}
.call-incoming-actions .call-btn{width:70px;height:70px}
.call-incoming-actions .lbl{font-size:13px;font-weight:600}
.call-overlay[data-state="active"][data-type="video"] .call-top{position:absolute;top:calc(14px + env(safe-area-inset-top));inset-inline:14px;margin:0;flex-direction:row;justify-content:space-between;gap:10px;
  padding:8px 14px;border-radius:22px;background:rgba(14,18,26,.42);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);border:1px solid rgba(255,255,255,.1)}
.call-overlay[data-state="active"][data-type="video"] .call-avatar{display:none}
.call-overlay[data-state="active"][data-type="video"] .call-name{font-size:16px;flex:1}
.call-overlay[data-state="active"][data-type="video"] .call-status-text{display:none}
.call-overlay[data-state="active"][data-type="video"] .call-timer{font-size:14px;color:#fff;font-weight:700}
.call-quality{display:inline-flex;align-items:flex-end;gap:2px;height:16px;flex:none}
.call-quality i{width:4px;border-radius:2px;background:rgba(255,255,255,.28);transition:background .3s}
.call-quality i:nth-child(1){height:6px}.call-quality i:nth-child(2){height:11px}.call-quality i:nth-child(3){height:16px}
.call-quality[data-q="good"] i{background:#34e08a}
.call-quality[data-q="fair"] i:nth-child(-n+2){background:#ffc53d}
.call-quality[data-q="poor"] i:nth-child(1){background:#ff5d62}
.call-reconnect{position:absolute;top:calc(74px + env(safe-area-inset-top));left:50%;transform:translateX(-50%);z-index:4;padding:7px 16px;border-radius:99px;font-size:13px;font-weight:700;
  background:rgba(229,62,62,.85);backdrop-filter:blur(8px);display:none}
.call-overlay.reconnecting .call-reconnect{display:block;animation:skSlideDown .4s var(--sk-spring)}
.call-video-wrap{background:#05080d}
.call-video-wrap video{transition:border-radius .3s,box-shadow .3s}
.call-video-wrap video#localVideo,.call-video-wrap.swap video#remoteVideo{position:absolute;width:var(--pip-w);height:var(--pip-h);border-radius:20px;object-fit:cover;z-index:2;cursor:grab;touch-action:none;
  border:2px solid rgba(255,255,255,.3);box-shadow:0 18px 40px -10px rgba(0,0,0,.7),0 0 30px -8px var(--sk-glow);transition:left .35s var(--sk-spring),top .35s var(--sk-spring),right .35s var(--sk-spring),bottom .35s var(--sk-spring)}
.call-video-wrap.swap video#localVideo{inset:0;width:100%;height:100%;border-radius:0;border:0;box-shadow:none;cursor:default;z-index:1}
.call-video-wrap video#localVideo:not([data-rear]){transform:scaleX(-1)}
.call-video-wrap.swap video#remoteVideo{transform:none}
.call-video-wrap[data-corner="br"] video.pip:not(.dragging){right:14px!important;bottom:calc(150px + env(safe-area-inset-bottom))!important;left:auto!important;top:auto!important}
.call-video-wrap[data-corner="bl"] video.pip:not(.dragging){left:14px!important;bottom:calc(150px + env(safe-area-inset-bottom))!important;right:auto!important;top:auto!important}
.call-video-wrap[data-corner="tr"] video.pip:not(.dragging){right:14px!important;top:calc(86px + env(safe-area-inset-top))!important;left:auto!important;bottom:auto!important}
.call-video-wrap[data-corner="tl"] video.pip:not(.dragging){left:14px!important;top:calc(86px + env(safe-area-inset-top))!important;right:auto!important;bottom:auto!important}
.call-video-wrap video.pip.dragging{transition:none!important;cursor:grabbing;box-shadow:0 26px 50px -8px rgba(0,0,0,.8),0 0 40px -4px var(--sk-glow)}
.cam-off-card{position:absolute;inset:0;display:none;flex-direction:column;align-items:center;justify-content:center;gap:14px;z-index:1;
  background:radial-gradient(500px 400px at 50% 40%,color-mix(in srgb,var(--accent) 22%,transparent),transparent 70%),#080c12;color:rgba(255,255,255,.8);font-size:14px}
.cam-off-card .av{width:112px;height:112px;border-radius:50%;display:grid;place-items:center;font-size:40px;font-weight:800;color:#fff;box-shadow:0 20px 50px -14px var(--sk-glow)}
.call-overlay.remote-cam-off .call-video-wrap:not(.swap) .cam-off-card{display:flex}
.call-controls{padding:10px 14px;border-radius:38px;background:rgba(18,22,30,.5);backdrop-filter:blur(22px) saturate(1.5);-webkit-backdrop-filter:blur(22px) saturate(1.5);
  border:1px solid rgba(255,255,255,.12);box-shadow:0 24px 50px -14px rgba(0,0,0,.7);gap:12px;margin-bottom:calc(10px + env(safe-area-inset-bottom));transition:opacity .35s,transform .45s var(--sk-spring)}
.call-controls#callOutgoingActions{background:transparent;border:0;box-shadow:none;backdrop-filter:none}
.call-btn{position:relative;width:56px;height:56px;overflow:hidden}
.call-btn svg{width:26px;height:26px}
.call-btn.active{background:#fff;color:#10151c;border-color:transparent}
.call-btn.end{width:64px;height:64px}
.call-btn .off-ico{display:none}.call-btn.active .off-ico{display:block}.call-btn.active .on-ico{display:none}
.call-btn.has-ico>svg:not(.kic){display:none}
.call-btn .kic{--sk-a:currentColor}
.call-btn#toggleRecordBtn.active{background:#ff5d62;color:#fff}
.call-btn#toggleRecordBtn.active .off-ico{animation:skPulse 1.2s infinite}
.call-overlay.ui-hidden .call-controls,.call-overlay.ui-hidden .call-top{opacity:0;pointer-events:none}
.call-overlay.ui-hidden .call-controls{transform:translateY(30px)}
.call-overlay.ui-hidden .call-top{transform:translateY(-20px)}
.call-overlay[data-state="active"] .call-top{transition:opacity .35s,transform .45s var(--sk-spring)}
@media (min-width:861px){.call-overlay{--pip-w:190px;--pip-h:250px}.call-controls{gap:16px;padding:12px 20px}}
.notif-ask{position:fixed;z-index:400;top:calc(10px + env(safe-area-inset-top));inset-inline:12px;max-width:460px;margin-inline:auto;display:flex;align-items:center;gap:12px;padding:12px 14px;border-radius:22px;
  background:color-mix(in srgb,var(--bg-panel) 90%,transparent);backdrop-filter:blur(20px) saturate(1.5);-webkit-backdrop-filter:blur(20px) saturate(1.5);
  border:1px solid color-mix(in srgb,var(--accent) 30%,var(--border));box-shadow:0 26px 54px -16px rgba(0,0,0,.65),0 0 40px -14px var(--sk-glow);animation:skSlideDown .55s var(--sk-spring)}
.notif-ask .ni{width:46px;height:46px;border-radius:16px;display:grid;place-items:center;flex:none;color:#fff;background:linear-gradient(135deg,var(--accent),var(--accent-2));box-shadow:0 10px 22px -8px var(--sk-glow)}
.notif-ask .ni svg{width:26px;height:26px}
.notif-ask .nt{flex:1;min-width:0;font-size:13px;line-height:1.6;color:var(--text-2)}
.notif-ask .nt b{display:block;color:var(--text-1);font-size:14px}
.notif-ask button{flex:none;border-radius:14px;min-height:40px;padding:0 14px;font-weight:700;font-size:13px}
.notif-ask .go{background:linear-gradient(135deg,var(--accent),var(--accent-2));color:#fff;box-shadow:0 10px 20px -10px var(--sk-glow)}
.notif-ask .no{color:var(--text-3)}
.call-overlay[data-state="active"] .call-controls{margin-top:auto}
.call-overlay[data-state="active"]{justify-content:flex-end}
@media (max-width:420px){.call-controls{gap:7px;padding:8px 10px}.call-btn{width:50px;height:50px}.call-btn.end{width:58px;height:58px}.call-btn svg{width:24px;height:24px}}

@keyframes skTog{from{transform:scale(.8)}to{transform:none}}
.protected-chat .bubble,.protected-chat .msg-row{-webkit-user-select:none;user-select:none;-webkit-touch-callout:none}
.no-reactions .emoji-react-bar,.no-reactions .reaction-add{display:none!important}
#groupInfoPanel .info-header{position:relative;padding:0 14px 6px;margin-bottom:6px}
#groupInfoPanel .info-header::before{content:'';position:absolute;inset:0 0 auto 0;height:132px;
  background:radial-gradient(circle at 20% 20%,rgba(255,255,255,.35),transparent 38%),radial-gradient(circle at 85% 80%,color-mix(in srgb,var(--accent-2) 60%,#fff),transparent 45%),linear-gradient(135deg,var(--accent),var(--accent-2))}
#groupInfoPanel .info-header::after{content:'';position:absolute;inset:0 0 auto 0;height:132px;background-image:radial-gradient(rgba(255,255,255,.28) 1px,transparent 1.2px);background-size:16px 16px;-webkit-mask-image:linear-gradient(#000,transparent 85%);mask-image:linear-gradient(#000,transparent 85%)}
#groupInfoPanel .info-header>*{position:relative;z-index:1}
#groupInfoPanel .info-header .avatar.xl{margin-top:62px}
#groupInfoPanel .info-header .name{margin-top:10px;font-size:20px;font-weight:800}
.gi-badges{display:flex;flex-wrap:wrap;gap:6px;justify-content:center;margin:10px 0 2px}
.gi-b{font-size:11.5px;font-weight:700;padding:3px 11px;border-radius:99px;background:var(--input-bg);color:var(--text-2);border:1px solid var(--border)}
.gi-b.pub{color:#17b26a;background:color-mix(in srgb,#17b26a 12%,transparent);border-color:color-mix(in srgb,#17b26a 32%,transparent)}
.gi-b.me{color:#fff;background:linear-gradient(135deg,var(--accent),var(--accent-2));border-color:transparent;box-shadow:0 6px 14px -6px var(--sk-glow)}
.gi-stats{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin:12px 0 4px}
.gi-stats>div{background:var(--input-bg);border:1px solid var(--border);border-radius:16px;padding:9px 4px;text-align:center}
.gi-stats b{display:block;font-size:19px;font-weight:800;color:var(--text-1);line-height:1.2}
.gi-stats small{font-size:11.5px;color:var(--text-3)}
.gi-actions{display:flex;gap:8px;margin:12px 0 4px;overflow-x:auto;scrollbar-width:none;padding-bottom:2px}
.gi-actions::-webkit-scrollbar{display:none}
.gi-actions button{flex:1 0 auto;min-width:76px;display:flex;flex-direction:column;align-items:center;gap:4px;padding:10px 8px;border-radius:16px;background:var(--input-bg);border:1px solid var(--border);font-size:12px;font-weight:600;color:var(--text-1);transition:transform .3s var(--sk-spring),border-color .2s,background .2s}
.gi-actions button:hover{border-color:var(--accent);background:color-mix(in srgb,var(--accent) 9%,var(--input-bg));transform:translateY(-2px)}
.gi-actions button:active{transform:scale(.94)}
.gi-i{width:24px;height:24px;color:var(--accent);--sk-a:var(--accent-2)}
#giPro{padding:0 12px}
.gi-card{background:var(--sk-glass);border:1px solid var(--border);border-radius:22px;padding:14px;margin:12px 0;box-shadow:0 14px 30px -22px #000;animation:skRise .5s var(--sk-out) both}
.gi-card h4{display:flex;align-items:center;gap:10px;font-size:14.5px;font-weight:800;margin:0 0 6px}
.gi-ico{width:34px;height:34px;border-radius:12px;display:grid;place-items:center;background:linear-gradient(135deg,color-mix(in srgb,var(--accent) 24%,transparent),color-mix(in srgb,var(--accent-2) 12%,transparent));box-shadow:inset 0 0 0 1px color-mix(in srgb,var(--accent) 26%,transparent)}
.gi-ico .gi-i{width:20px;height:20px}
.gi-cnt{font-style:normal;font-size:11.5px;background:var(--danger,#e5484d);color:#fff;border-radius:99px;padding:1px 8px;margin-inline-start:6px}
.gi-sw{display:flex;align-items:center;gap:12px;padding:10px 2px;border-top:1px solid color-mix(in srgb,var(--border) 70%,transparent);cursor:pointer}
.gi-card h4+.gi-sw{border-top:0}
.gi-sw-t{flex:1;min-width:0}.gi-sw-t b{display:block;font-size:13.5px;font-weight:700}.gi-sw-t small{display:block;font-size:11.5px;color:var(--text-3);line-height:1.5}
.gi-sw input{position:absolute;opacity:0;pointer-events:none}
.gi-tog{flex:none;width:46px;height:28px;border-radius:99px;background:var(--hover);border:1px solid var(--border);position:relative;transition:background .3s,border-color .3s}
.gi-tog::after{content:'';position:absolute;top:2px;inset-inline-start:2px;width:22px;height:22px;border-radius:50%;background:#fff;box-shadow:0 3px 8px rgba(0,0,0,.35);transition:transform .35s var(--sk-spring)}
.gi-sw input:checked+.gi-tog{background:linear-gradient(135deg,var(--accent),var(--accent-2));border-color:transparent;box-shadow:0 6px 16px -8px var(--sk-glow)}
.gi-sw input:checked+.gi-tog::after{transform:translateX(-18px)}
[dir=ltr] .gi-sw input:checked+.gi-tog::after{transform:translateX(18px)}
.gi-sw input:focus-visible+.gi-tog{outline:2px solid var(--accent);outline-offset:2px}
.gi-links{display:grid;gap:10px;margin:8px 0}
.gi-link{border:1px solid var(--border);border-radius:16px;padding:11px 12px;background:var(--input-bg)}
.gi-link.revoked,.gi-link.expired,.gi-link.full{opacity:.66}
.gi-link-top{display:flex;align-items:center;justify-content:space-between;gap:8px}
.gi-link-top b{font-size:13.5px}
.gi-chip{font-size:11px;font-weight:700;padding:2px 9px;border-radius:99px}
.gi-chip.active{color:#17b26a;background:color-mix(in srgb,#17b26a 14%,transparent)}
.gi-chip.expired,.gi-chip.full{color:#d9980b;background:color-mix(in srgb,#d9980b 14%,transparent)}
.gi-chip.revoked{color:#e5484d;background:color-mix(in srgb,#e5484d 14%,transparent)}
.gi-link-meta{font-size:11.5px;color:var(--text-3);margin-top:3px}
.gi-link-url{font-size:11.5px;color:var(--text-2);margin:7px 0;padding:7px 9px;background:var(--bg-panel);border-radius:10px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;user-select:all}
.gi-link-act{display:flex;gap:6px}
.gi-link-act button{flex:1;display:flex;align-items:center;justify-content:center;gap:5px;min-height:38px;border-radius:12px;font-size:12px;font-weight:700;background:var(--bg-panel);border:1px solid var(--border);transition:transform .25s var(--sk-spring),border-color .2s}
.gi-link-act button:hover{border-color:var(--accent)}
.gi-link-act button:active{transform:scale(.94)}
.gi-link-act button.danger{color:#e5484d}
.gi-link-act .gi-i{width:16px;height:16px}
.gi-add,.gi-row{width:100%;display:flex;align-items:center;justify-content:center;gap:8px;min-height:46px;border-radius:16px;font-weight:700;font-size:13.5px;margin-top:8px;
  background:color-mix(in srgb,var(--accent) 10%,transparent);color:var(--accent);border:1px dashed color-mix(in srgb,var(--accent) 45%,transparent);transition:transform .3s var(--sk-spring),background .2s}
.gi-row{justify-content:flex-start;padding:0 14px;background:var(--input-bg);color:var(--text-1);border:1px solid var(--border)}
.gi-add:hover,.gi-row:hover{background:color-mix(in srgb,var(--accent) 16%,transparent)}
.gi-add:active,.gi-row:active{transform:scale(.97)}
.gi-add .gi-i,.gi-row .gi-i{width:20px;height:20px}
.gi-empty{text-align:center;color:var(--text-3);font-size:12.5px;padding:12px 0}
.gi-note{font-size:12.5px;color:var(--text-2);line-height:1.8;margin:0 0 10px}
.gi-req{display:flex;align-items:center;gap:10px;padding:8px 6px;border-radius:14px;transition:opacity .2s,transform .3s var(--sk-spring)}
.gi-req.busy{opacity:.4;pointer-events:none}
.gi-req-t{flex:1;min-width:0}.gi-req-t b{display:block;font-size:13.5px}.gi-req-t small{font-size:11.5px;color:var(--text-3)}
.gi-ok,.gi-no{flex:none;min-height:36px;padding:0 14px;border-radius:12px;font-size:12.5px;font-weight:700;transition:transform .25s var(--sk-spring)}
.gi-ok{background:linear-gradient(135deg,var(--accent),var(--accent-2));color:#fff}
.gi-no{background:var(--hover);color:var(--text-2)}
.gi-ok:active,.gi-no:active{transform:scale(.92)}
#giMemberTools{padding:6px 12px 4px}
.gi-search{display:flex;align-items:center;gap:8px;background:var(--input-bg);border:1.5px solid transparent;border-radius:14px;padding:0 12px;transition:border-color .25s,box-shadow .3s}
.gi-search:focus-within{border-color:var(--accent);box-shadow:0 0 0 4px color-mix(in srgb,var(--accent) 14%,transparent)}
.gi-search .gi-i{width:18px;height:18px;color:var(--text-3)}
.gi-search input{flex:1;background:transparent;border:0;min-height:42px;font-size:13.5px}
.gi-search input:focus{outline:none}
.gi-chips{display:flex;gap:6px;margin:8px 0 2px;overflow-x:auto;scrollbar-width:none}
.gi-chips::-webkit-scrollbar{display:none}
.gi-chips button{flex:none;padding:6px 14px;border-radius:99px;font-size:12px;font-weight:700;background:var(--input-bg);border:1px solid var(--border);color:var(--text-2);transition:all .25s var(--sk-spring)}
.gi-chips button.on{background:linear-gradient(135deg,var(--accent),var(--accent-2));color:#fff;border-color:transparent;box-shadow:0 8px 16px -8px var(--sk-glow)}
.gi-restricted{font-size:10.5px;font-weight:700;color:#d9980b;background:color-mix(in srgb,#d9980b 14%,transparent);padding:1px 7px;border-radius:99px;margin-inline-start:4px}
.role-badge.gi-owner{color:#b8860b;background:color-mix(in srgb,#ffc53d 22%,transparent)}
.menu-sep{padding:8px 14px 2px;font-size:11px;font-weight:800;color:var(--text-3);border-top:1px solid var(--border)}
.gi-sheet{position:fixed;inset:0;z-index:500;display:flex;align-items:flex-end;justify-content:center;visibility:hidden}
.gi-sheet.open{visibility:visible}
.gi-sheet-bd{position:absolute;inset:0;background:rgba(3,5,14,.62);backdrop-filter:blur(5px);opacity:0;transition:opacity .35s}
.gi-sheet.open .gi-sheet-bd{opacity:1}
.gi-sheet-pn{position:relative;width:100%;max-width:520px;max-height:84dvh;display:flex;flex-direction:column;background:color-mix(in srgb,var(--bg-panel) 96%,transparent);
  border:1px solid color-mix(in srgb,var(--accent) 20%,var(--border));border-bottom:0;border-radius:26px 26px 0 0;transform:translateY(100%);transition:transform .5s var(--sk-spring);
  box-shadow:0 -24px 60px rgba(0,0,0,.5);padding-bottom:env(safe-area-inset-bottom)}
.gi-sheet.open .gi-sheet-pn{transform:none}
.gi-sheet-h{display:flex;align-items:center;justify-content:space-between;padding:16px 18px 8px}
.gi-sheet-h b{font-size:16px;font-weight:800}
.gi-sheet-b{padding:4px 16px 18px;overflow-y:auto}
.gi-f{display:block;margin-bottom:12px}
.gi-f span{display:block;font-size:12px;color:var(--text-3);margin-bottom:5px;font-weight:600}
.gi-f input,.gi-f select{width:100%;background:var(--input-bg);border:1.5px solid transparent;border-radius:14px;padding:12px 14px;font-size:14px;min-height:46px;transition:border-color .25s,box-shadow .3s}
.gi-f input:focus,.gi-f select:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 4px color-mix(in srgb,var(--accent) 14%,transparent)}
.gi-sheet .auth-btn{margin-top:12px}
@media (min-width:861px){.gi-sheet{align-items:center}.gi-sheet-pn{border-radius:24px;border-bottom:1px solid var(--border);transform:translateY(30px) scale(.97);opacity:0;transition:transform .4s var(--sk-spring),opacity .3s}.gi-sheet.open .gi-sheet-pn{transform:none;opacity:1}}
.role-badge{display:inline-block;width:auto;font-size:11px;font-weight:700;padding:1px 9px;border-radius:99px}

body[data-mode="light"] .sender-name[class*="sc-"]{filter:brightness(.72) saturate(1.2)}
.sender-name{font-weight:800;font-size:12.5px;display:flex;align-items:center;flex-wrap:wrap;gap:2px}
.sn-role{font-size:9.5px;letter-spacing:.2px;border:1px solid color-mix(in srgb,currentColor 25%,transparent);background:color-mix(in srgb,var(--text-3) 14%,transparent)}
.sn-role.owner{background:linear-gradient(135deg,color-mix(in srgb,#ffc53d 30%,transparent),color-mix(in srgb,#ff8a3d 18%,transparent));color:#c98a00;border-color:color-mix(in srgb,#ffc53d 45%,transparent)}
.sn-role.admin{color:var(--accent);background:color-mix(in srgb,var(--accent) 14%,transparent)}
.chat-group .msg-row.in{align-items:flex-end;margin-top:7px}
.chat-group .msg-row.in.seq-cont{margin-top:1px}
.chat-group .msg-row.in .msg-av{box-shadow:0 6px 14px -6px rgba(0,0,0,.6),inset 0 0 0 2px rgba(255,255,255,.22);transition:transform .3s var(--sk-spring)}
.chat-group .msg-row.in .msg-av:hover{transform:scale(1.1)}
.chat-group .msg-row.in.seq-cont .bubble{border-start-start-radius:20px}
.chat-group .msg-row.in.seq-more .bubble{border-end-start-radius:8px}
.chat-group .msg-row.in:not(.seq-more) .bubble{border-end-start-radius:6px}
.chat-channel .messages{padding-inline:6px}
.chat-channel .msg-row.post{margin:10px 0;padding:0 6px}
.chat-channel .msg-row.post .bubble{width:100%;border-radius:22px;padding:13px 15px 10px;background:linear-gradient(165deg,color-mix(in srgb,var(--bubble-in) 96%,transparent),color-mix(in srgb,var(--bg-panel) 92%,transparent));
  border:1px solid color-mix(in srgb,var(--accent) 14%,var(--border));box-shadow:0 18px 36px -24px #000}
.post-head{padding-bottom:9px;margin-bottom:9px;border-bottom:1px solid color-mix(in srgb,var(--border) 70%,transparent)}
.post-head .pav{box-shadow:0 8px 16px -8px var(--sk-glow),inset 0 0 0 2px rgba(255,255,255,.25)}
.post-head .pn{background:linear-gradient(100deg,var(--accent),var(--accent-2));-webkit-background-clip:text;background-clip:text;color:transparent}
.chat-channel .msg-row.post .reaction-bar{display:flex;flex-wrap:wrap;gap:6px;margin:8px 4px 0}
.chat-channel .msg-row.post .bubble img,.chat-channel .msg-row.post .bubble video{border-radius:16px}
#channelReadonlyNotice.has-bar{background:var(--sk-glass);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);border-top:0}
.ch-bar{padding:2px 2px calc(2px + env(safe-area-inset-bottom))}
.ch-btn{transition:transform .3s var(--sk-spring),box-shadow .25s,background .25s}
.ch-btn .gi-i{width:21px;height:21px;color:currentColor}
.ch-btn.main{background:linear-gradient(135deg,var(--accent),var(--accent-2));box-shadow:0 12px 24px -10px var(--sk-glow)}
.ch-btn.main.on{background:var(--input-bg);color:var(--text-1);box-shadow:none;border:1px solid var(--border)}
.ch-btn:active{transform:scale(.95)}
.ch-btn:hover{transform:translateY(-2px)}
.chat-channel .msg-row.post.out{justify-content:stretch}
.chat-channel .msg-row.post.out .bubble{background:linear-gradient(165deg,color-mix(in srgb,var(--accent) 22%,var(--bg-panel)),color-mix(in srgb,var(--accent-2) 10%,var(--bg-panel)));border-color:color-mix(in srgb,var(--accent) 34%,var(--border));color:var(--text-1)}
.chat-channel .msg-row.post.out .bubble .b-time,.chat-channel .msg-row.post.out .bubble .tick{color:var(--text-3)}
.post-head .pn{white-space:nowrap}

SKINCSS;
}
function skin_js(): string { return <<<'SKINJS'
(function(){
'use strict';
var reduce=window.matchMedia&&matchMedia('(prefers-reduced-motion: reduce)').matches;

var P={
 chat:['k-chat','<path class="kf ks" d="M20 5.5v8a2.5 2.5 0 0 1-2.5 2.5H10l-4.4 3.6c-.4.3-1.1 0-1.1-.5V16A2.5 2.5 0 0 1 4 13.5v-8A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5Z"/><circle class="kaf d1" cx="8.5" cy="9.3" r="1.1"/><circle class="kaf d2" cx="12" cy="9.3" r="1.1"/><circle class="kaf d3" cx="15.5" cy="9.3" r="1.1"/>'],
 gr:['k-gr','<circle class="kf ks" cx="9" cy="8" r="3.2"/><path class="ks" d="M3 20c0-3.3 2.7-5.5 6-5.5s6 2.2 6 5.5"/><g class="p2"><circle class="ka" cx="17" cy="9" r="2.4"/><path class="ka" d="M16 14.6c2.9-.3 5 1.6 5 4.4"/></g>'],
 ch:['k-ch','<path class="kf ks" d="M3 10.5 15.5 5v14L3 13.5Z"/><path class="ks" d="M6.2 13.9 7.4 19h2.7L9.3 15.6"/><path class="ka w1" d="M18.4 9.3a4 4 0 0 1 0 5.4"/><path class="ka w2" d="M21 7a7.4 7.4 0 0 1 0 10"/>'],
 ph:['k-ph','<g class="hs"><path class="kf ks" d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></g><path class="ka w1" d="M14.5 2.8a6.8 6.8 0 0 1 6.7 6.7"/><path class="ka w2" d="M14.5 6.2a3.4 3.4 0 0 1 3.3 3.3"/>'],
 vd:['k-vd','<rect class="kf ks" x="2" y="6" width="13" height="12" rx="3"/><path class="kf ks" d="M15 10.5 21.5 7v10L15 13.5Z"/><circle class="kaf rec" cx="5.8" cy="9.6" r="1.1"/>'],
 sr:['k-sr','<circle class="kf ks" cx="11" cy="11" r="6.5"/><path class="ks" d="M21 21l-4.9-4.9"/><path class="ka gl" d="M8 9.2a3.5 3.5 0 0 1 2.2-1.6"/>'],
 mn:['k-mn','<circle class="o1" fill="currentColor" stroke="none" cx="12" cy="5" r="1.7"/><circle class="o2" fill="currentColor" stroke="none" cx="12" cy="12" r="1.7"/><circle class="o3" fill="currentColor" stroke="none" cx="12" cy="19" r="1.7"/>'],
 em:['k-em','<circle class="kf ks" cx="12" cy="12" r="9.2"/><path class="ka" d="M8 14.2s1.5 2.2 4 2.2 4-2.2 4-2.2"/><circle class="kaf ey" cx="9" cy="9.6" r="1.1"/><circle class="kaf ey" cx="15" cy="9.6" r="1.1"/>'],
 at:['k-at','<g class="cl"><path class="ks" d="M21.4 11.1 12.6 20a5 5 0 0 1-7-7l8.4-8.4a3.3 3.3 0 0 1 4.7 4.7l-8.5 8.4a1.7 1.7 0 0 1-2.3-2.3l7.8-7.8"/></g>'],
 sd:['k-sd','<g class="pl"><path class="kf ks" d="M21.5 2.5 2.5 9.3l7.4 3.2 3.2 7.4Z"/><path class="ks" d="M21.5 2.5 9.9 12.5"/></g>'],
 mr:['k-mr','<rect class="kf ks" x="9" y="2.8" width="6" height="11.2" rx="3"/><path class="ka" d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21"/>'],
 bl:['k-bl','<path class="kf" d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 1.5h-15Z"/><g class="bg"><path class="ks" d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 1.5h-15Z"/><path class="ka" d="M10 20.8a2.2 2.2 0 0 0 4 0M12 3.2V5"/></g>'],
 hb:['k-hb','<path class="ks h1" d="M4 7h16"/><path class="ks h2" d="M4 12h16"/><path class="ks h3" d="M4 17h16"/>']
};
function svg(n,extra){var p=P[n];return '<svg viewBox="0 0 24 24" class="kic '+p[0]+(extra?' '+extra:'')+'" aria-hidden="true" focusable="false">'+p[1]+'</svg>'}

try{
  if(typeof ICONS==='object'){
    ICONS.send=svg('sd'); ICONS.mic=svg('mr'); ICONS.phone=svg('ph'); ICONS.video=svg('vd');
    ICONS.bell=svg('bl'); ICONS.users=svg('gr'); ICONS.channel=svg('ch');
  }
}catch(e){}

var MAP={'#hamburgerBtn':'hb','#notifBellBtn':'bl','#callBtn':'ph','#videoBtn':'vd','#searchInChatBtn':'sr','#chatMenuBtn':'mn',
         '#emojiBtn':'em','#attachBtn':'at','#bnChat':'chat','#bnGroups':'gr','#bnChannels':'ch','.search-box > svg':'sr'};
function swap(){
  Object.keys(MAP).forEach(function(sel){
    var el=document.querySelector(sel); if(!el) return;
    var old=el.tagName.toLowerCase()==='svg'?el:el.querySelector(':scope > svg'); if(!old||old.classList.contains('kic')) return;
    old.outerHTML=svg(MAP[sel]);
  });
}
swap();
(function(){
  var s=document.getElementById('sendIcon'); if(!s) return;
  function sync(){
    var send=s.innerHTML.indexOf('class="pl"')>-1;
    s.classList.add('kic'); s.classList.toggle('k-sd',send); s.classList.toggle('k-mr',!send);
  }
  new MutationObserver(sync).observe(s,{childList:true});
  sync();
})();

(function(){
  var nav=document.getElementById('bottomNav'); if(!nav) return;
  var ind=document.createElement('span'); ind.className='bn-ind'; nav.insertBefore(ind,nav.firstChild);
  function place(){
    var a=nav.querySelector('.bn-item.active'); if(!a||!a.offsetWidth) return;
    ind.style.left=a.offsetLeft+'px'; ind.style.width=a.offsetWidth+'px';
  }
  new MutationObserver(place).observe(nav,{attributes:true,attributeFilter:['class'],subtree:true});
  addEventListener('resize',place); addEventListener('orientationchange',place);
  [0,120,400,1000].forEach(function(t){setTimeout(place,t)});
  nav.addEventListener('click',function(e){var b=e.target.closest('.bn-item'); if(b&&navigator.vibrate&&!reduce) navigator.vibrate(8)});
})();

document.addEventListener('pointerdown',function(e){
  if(reduce) return;
  var t=e.target.closest&&e.target.closest('.icon-btn,.auth-btn,.mini-btn,.chat-item,.settings-row,.bn-item,.send-fab,.attach-item,.auth-tab-btn');
  if(!t) return;
  var r=t.getBoundingClientRect(),s=Math.max(r.width,r.height)*2,x=document.createElement('span');
  x.className='sk-rip'; x.style.cssText='width:'+s+'px;height:'+s+'px;left:'+(e.clientX-r.left-s/2)+'px;top:'+(e.clientY-r.top-s/2)+'px';
  if(getComputedStyle(t).position==='static') t.style.position='relative';
  t.appendChild(x); setTimeout(function(){x.remove()},650);
},{passive:true});

(function(){
  var box=document.getElementById('messagesEl'); if(!box) return;
  var bulk=0;
  new MutationObserver(function(list){
    var added=[]; list.forEach(function(m){m.addedNodes.forEach(function(n){ if(n.nodeType===1&&n.classList.contains('msg-row')) added.push(n); })});
    if(!added.length) return;
    var now=Date.now();
    if(added.length>2){ bulk=now; return; }
    if(now-bulk<1500) return;
    added.forEach(function(n){ n.classList.add('skin-in'); setTimeout(function(){n.classList.remove('skin-in')},800); });
  }).observe(box,{childList:true});
})();

(function(){
  var list=document.getElementById('chatList')||document.querySelector('.chat-list'); if(!list) return;
  var done=false;
  new MutationObserver(function(){
    if(done||!list.querySelector('.chat-item')) return;
    done=true; list.classList.add('sk-first'); setTimeout(function(){list.classList.remove('sk-first')},900);
  }).observe(list,{childList:true});
})();
document.addEventListener('visibilitychange',function(){document.documentElement.classList.toggle('sk-paused',document.hidden)});

(function(){
  ['searchInput','chatSearchInput','contactSearchInput','directorySearchInput'].forEach(function(id){
    var el=document.getElementById(id); if(!el) return;
    var typed=false;
    ['beforeinput','keydown','paste','drop','compositionstart'].forEach(function(ev){el.addEventListener(ev,function(){typed=true})});
    el.addEventListener('blur',function(){ if(!el.value) typed=false });
    var busy=false;
    function wipe(){ busy=true; el.value=''; el.dispatchEvent(new Event('input',{bubbles:true})); busy=false; }
    el.addEventListener('input',function(){
      if(busy||typed) return;
      wipe();
    });
    [400,1200,2500].forEach(function(ms){setTimeout(function(){
      if(el.value&&document.activeElement!==el&&!typed) wipe();
    },ms)});
  });
})();

(function(){
  var ov=document.getElementById('callOverlay'); if(!ov) return;
  var $=function(id){return document.getElementById(id)};
  function ico(inner){return '<svg viewBox="0 0 24 24" class="kic" aria-hidden="true">'+inner+'</svg>'}
  var I={
    mic:'<rect class="kf ks" x="9" y="2.8" width="6" height="11.2" rx="3"/><path class="ka" d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21"/>',
    micOff:'<rect class="kf ks" x="9" y="2.8" width="6" height="11.2" rx="3"/><path class="ka" d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21"/><path class="ks" d="M3.5 3.5l17 17"/>',
    cam:'<rect class="kf ks" x="2" y="6" width="13" height="12" rx="3"/><path class="kf ks" d="M15 10.5 21.5 7v10L15 13.5Z"/>',
    camOff:'<rect class="kf ks" x="2" y="6" width="13" height="12" rx="3"/><path class="kf ks" d="M15 10.5 21.5 7v10L15 13.5Z"/><path class="ks" d="M3.5 3.5l17 17"/>',
    flip:'<path class="ks" d="M4 10a8 8 0 0 1 13.5-4.5L20 8"/><path class="ka" d="M20 3v5h-5"/><path class="ks" d="M20 14a8 8 0 0 1-13.5 4.5L4 16"/><path class="ka" d="M4 21v-5h5"/>',
    scr:'<rect class="kf ks" x="3" y="4" width="18" height="12" rx="2.5"/><path class="ks" d="M8 20h8M12 16v4"/><path class="ka" d="M12 12V7.5M9.6 9.6 12 7l2.4 2.6"/>',
    rec:'<circle class="ks" cx="12" cy="12" r="8.2"/><circle class="kaf" cx="12" cy="12" r="3.6"/>',
    stop:'<circle class="ks" cx="12" cy="12" r="8.2"/><rect fill="currentColor" stroke="none" x="8.6" y="8.6" width="6.8" height="6.8" rx="1.6"/>',
    hang:'<g transform="rotate(135 12 12)"><path class="kf ks" d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></g>',
    ans:'<path class="kf ks" d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>'
  };
  var MAPB={toggleMicBtn:['mic','micOff'],toggleCamBtn:['cam','camOff'],flipCamBtn:['flip'],toggleScreenBtn:['scr'],toggleRecordBtn:['rec','stop'],
            hangupBtn:['hang'],cancelCallBtn:['hang'],declineCallBtn:['hang'],acceptCallBtn:['ans']};
  Object.keys(MAPB).forEach(function(id){
    var b=$(id); if(!b) return; var m=MAPB[id];
    var h=ico(I[m[0]]).replace('class="kic"','class="kic on-ico"'); if(m[1]) h+=ico(I[m[1]]).replace('class="kic"','class="kic off-ico"');
    b.insertAdjacentHTML('beforeend',h); b.classList.add('has-ico');
  });

  var top=ov.querySelector('.call-top');
  var q=document.createElement('div'); q.className='call-quality'; q.dataset.q=''; q.innerHTML='<i></i><i></i><i></i>'; top.appendChild(q);
  var rc=document.createElement('div'); rc.className='call-reconnect'; rc.textContent='اتصال ضعیف است؛ در حال برقراری مجدد…'; ov.appendChild(rc);
  var wrap=$('callVideoWrap'), rv=$('remoteVideo'), lv=$('localVideo');
  var cam=document.createElement('div'); cam.className='cam-off-card'; cam.innerHTML='<div class="av"></div><div>دوربین طرف مقابل خاموش است</div>'; wrap.insertBefore(cam,wrap.firstChild);
  function syncAv(){var a=$('callAvatar'),v=cam.querySelector('.av'); v.textContent=a.textContent; v.style.background=a.style.background||a.style.backgroundColor||'var(--accent)'; if(a.style.backgroundImage){v.style.backgroundImage=a.style.backgroundImage;v.style.backgroundSize='cover'}}

  wrap.dataset.corner='br'; lv.classList.add('pip');
  function pipEl(){return wrap.classList.contains('swap')?rv:lv}
  function bindPip(el){
    var sx,sy,ox,oy,moved=false,drag=false;
    el.addEventListener('pointerdown',function(e){
      if(!el.classList.contains('pip')) return;
      var r=el.getBoundingClientRect(); sx=e.clientX; sy=e.clientY; ox=r.left; oy=r.top; moved=false; drag=true; el.classList.add('dragging'); try{ el.setPointerCapture(e.pointerId); }catch(err){}
    });
    el.addEventListener('pointermove',function(e){
      if(!drag) return; var dx=e.clientX-sx,dy=e.clientY-sy; if(Math.abs(dx)+Math.abs(dy)>6) moved=true;
      if(moved){ el.style.left=(ox+dx)+'px'; el.style.top=(oy+dy)+'px'; el.style.right='auto'; el.style.bottom='auto'; }
    });
    function end(e){
      if(!drag) return; drag=false; el.classList.remove('dragging');
      if(moved){
        var cx=e.clientX,cy=e.clientY;
        wrap.dataset.corner=(cy<innerHeight/2?'t':'b')+(cx<innerWidth/2?'l':'r');
        el.style.left=el.style.top=el.style.right=el.style.bottom='';
      } else { swap(); }
    }
    el.addEventListener('pointerup',end); el.addEventListener('pointercancel',end);
  }
  function swap(){
    wrap.classList.toggle('swap'); lv.classList.toggle('pip',!wrap.classList.contains('swap')); rv.classList.toggle('pip',wrap.classList.contains('swap'));
    lv.style.cssText=rv.style.cssText='';
  }
  bindPip(lv); bindPip(rv);
  $('flipCamBtn')&&$('flipCamBtn').addEventListener('click',function(){ if(lv.hasAttribute('data-rear')) lv.removeAttribute('data-rear'); else lv.setAttribute('data-rear','1'); });

  var hideT=null;
  function showUI(){ if(ov.classList.contains('ui-hidden')) ov.classList.remove('ui-hidden'); clearTimeout(hideT); if(ov.dataset.state==='active'&&ov.dataset.type==='video') hideT=setTimeout(function(){ov.classList.add('ui-hidden')},4500); }
  ov.addEventListener('pointerdown',function(e){
    if(e.target.closest('.call-btn,video.pip')) { showUI(); return; }
    if(ov.dataset.state==='active'&&ov.dataset.type==='video'){ ov.classList.contains('ui-hidden')?showUI():(clearTimeout(hideT),ov.classList.add('ui-hidden')); }
  });

  var lastLost=0,lastRecv=0;
  setInterval(async function(){
    if(!ov.classList.contains('open')||ov.dataset.state!=='active'||typeof window.__callPc!=='function') return;
    var pc=window.__callPc(); if(!pc) return;
    var rcn=(pc.connectionState==='disconnected'||pc.iceConnectionState==='disconnected'); if(ov.classList.contains('reconnecting')!==rcn) ov.classList.toggle('reconnecting',rcn);
    try{
      var st=await pc.getStats(),rtt=null,lost=0,recv=0;
      st.forEach(function(r){
        if(r.type==='candidate-pair'&&(r.nominated||r.state==='succeeded')&&r.currentRoundTripTime!=null) rtt=r.currentRoundTripTime;
        if(r.type==='inbound-rtp'){lost+=r.packetsLost||0;recv+=r.packetsReceived||0}
      });
      var dl=lost-lastLost,dr=recv-lastRecv; lastLost=lost; lastRecv=recv;
      var loss=(dl+dr)>0?dl/(dl+dr):0, quality='good';
      if((rtt!=null&&rtt>0.4)||loss>0.08) quality='poor'; else if((rtt!=null&&rtt>0.15)||loss>0.02) quality='fair';
      if(q.dataset.q!==quality) q.dataset.q=quality;
    }catch(e){}
  },2000);

  var wl=null,vibT=null,titleT=null,origTitle=document.title;
  function stopRing(){ clearInterval(vibT); vibT=null; clearInterval(titleT); titleT=null; document.title=origTitle; if(navigator.vibrate) navigator.vibrate(0); }
  var prevKey='';
  function onChange(){
    var open=ov.classList.contains('open'), st=ov.dataset.state;
    var key=open+'|'+st; if(key===prevKey) return; prevKey=key;
    if(open) syncAv(); if(open&&st==='incoming'&&ov.classList.contains('ui-hidden')){ ov.classList.remove('ui-hidden'); }
    if(open&&st==='incoming'&&!vibT){
      var pat=[600,300,600,300,600,1700]; if(navigator.vibrate) navigator.vibrate(pat);
      vibT=setInterval(function(){ if(navigator.vibrate) navigator.vibrate(pat) },4100);
      if(document.hidden){ var on=false; titleT=setInterval(function(){ on=!on; document.title=on?'📞 تماس ورودی…':origTitle },900); }
    } else if(!(open&&st==='incoming')) stopRing();
    if(open&&st==='active'){
      showUI();
      if('wakeLock' in navigator&&!wl){ navigator.wakeLock.request('screen').then(function(l){wl=l;l.addEventListener('release',function(){wl=null})}).catch(function(){}); }
    } else {
      clearTimeout(hideT);
      ['ui-hidden','swap','reconnecting','remote-cam-off'].forEach(function(c){ if(ov.classList.contains(c)) ov.classList.remove(c); });
      if(wrap.classList.contains('swap')) wrap.classList.remove('swap');
      if(!lv.classList.contains('pip')) lv.classList.add('pip'); if(rv.classList.contains('pip')) rv.classList.remove('pip');
      if(lv.style.cssText) lv.style.cssText=''; if(rv.style.cssText) rv.style.cssText='';
      if(wrap.dataset.corner!=='br') wrap.dataset.corner='br'; lastLost=lastRecv=0; if(q.dataset.q) q.dataset.q='';
      if(wl){ wl.release().catch(function(){}); wl=null; }
    }
  }
  new MutationObserver(onChange).observe(ov,{attributes:true,attributeFilter:['class','data-state']});
  document.addEventListener('visibilitychange',function(){ if(!document.hidden&&titleT){clearInterval(titleT);titleT=null;document.title=origTitle} });
})();

(function(){
  function clearAll(){
    try{ if(navigator.clearAppBadge) navigator.clearAppBadge(); }catch(e){}
    if(!('serviceWorker' in navigator)) return;
    navigator.serviceWorker.getRegistration().then(function(r){ if(!r) return; r.getNotifications().then(function(ns){ ns.forEach(function(n){n.close()}) }) }).catch(function(){});
  }
  clearAll();
  document.addEventListener('visibilitychange',function(){ if(!document.hidden) clearAll(); });
  addEventListener('focus',clearAll);

  if(!('Notification' in window)||!('serviceWorker' in navigator)||!('PushManager' in window)||!window.isSecureContext) return;
  if(Notification.permission!=='default') return;
  var KEY='skNotifAsk', last=+(localStorage.getItem(KEY)||0);
  if(last&&Date.now()-last<3*86400000) return;
  var tries=0;
  function showAsk(){
    if(Notification.permission!=='default'||!document.getElementById('app')) return;
    var ch=document.querySelector('.chat-header');
    if(((ch && ch.offsetParent!==null && ch.getBoundingClientRect().height>0) || document.querySelector('.panel.open')) && tries++<12){ setTimeout(showAsk,10000); return; }
    var b=document.createElement('div'); b.className='notif-ask'; b.setAttribute('role','dialog');
    b.innerHTML='<div class="ni"><svg viewBox="0 0 24 24" class="kic k-bl" aria-hidden="true"><path class="kf" d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 1.5h-15Z"/><g class="bg"><path class="ks" d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 1.5h-15Z"/><path class="ka" d="M10 20.8a2.2 2.2 0 0 0 4 0M12 3.2V5"/></g></svg></div>'+
      '<div class="nt"><b>اعلان‌ها را فعال کن</b>پیام و تماس‌ها را حتی وقتی سایت بسته است دریافت کن.</div>'+
      '<button type="button" class="go">فعال کن</button><button type="button" class="no">بعداً</button>';
    document.body.appendChild(b);
    function close(){ localStorage.setItem(KEY,String(Date.now())); b.style.transition='transform .4s,opacity .4s'; b.style.transform='translateY(-120%)'; b.style.opacity='0'; setTimeout(function(){b.remove()},420); }
    b.querySelector('.no').onclick=close;
    b.querySelector('.go').onclick=function(){ close(); if(window.__push&&window.__push.enable) window.__push.enable(); };
    setTimeout(function(){ if(b.parentNode) close(); },12000);
  }
  setTimeout(showAsk,6000);
})();
})();

SKINJS;
}
function tg_skin_css(): string { return <<<'TGSKIN'
:root{--safe-top:env(safe-area-inset-top,0px);--safe-bot:env(safe-area-inset-bottom,0px)}
body.tg[data-mode="dark"]{--bg-app:#000;--bg-sidebar:#000;--bg-panel:#1c1c1e;--hover:#1c1c1e;--active:#2c2c2e;--border:#2c2c2e;--input-bg:#1c1c1e;
  --text-1:#fff;--text-2:#9d9da3;--text-3:#8a8a90;--accent-soft:#16253a}
body.tg[data-mode="light"]{--bg-app:#fff;--bg-sidebar:#fff;--bg-panel:#f7f7f7;--hover:#f2f2f7;--active:#e5e5ea;--border:#d8d8dc;--input-bg:#eeeef0;
  --text-1:#000;--text-2:#66666b;--text-3:#75757a;--accent-soft:#e8f2fd;--bubble-out:#effdde;--bubble-out-text:#000;--bubble-in-text:#000}
body.tg[data-mode="dark"][data-accent="sky"]{--accent:#3e88f7;--accent-2:#2f78e5}
body.tg[data-mode="light"][data-accent="sky"]{--accent:#3390ec;--accent-2:#2b7fd6}
body.tg{-webkit-tap-highlight-color:transparent;-webkit-font-smoothing:antialiased}

body.tg .sidebar-header{height:auto;min-height:52px;padding:calc(var(--safe-top) + 6px) 10px 6px;gap:6px;
  background:color-mix(in srgb,var(--bg-panel) 82%,transparent);backdrop-filter:blur(22px) saturate(1.8);-webkit-backdrop-filter:blur(22px) saturate(1.8);
  border:0;border-bottom:.5px solid var(--border);box-shadow:none}
body.tg .sidebar-header .search-box{background:var(--input-bg);border:0;border-radius:10px;height:36px;box-shadow:none;backdrop-filter:none;-webkit-backdrop-filter:none}
body.tg .sidebar-header .search-box input{font-size:15.5px}
body.tg .icon-btn{box-shadow:none}
body.tg .folder-bar{padding:6px 10px;border-bottom:.5px solid var(--border)}

body.tg .sidebar-header::after,body.tg .chat-header::after{display:none}
body.tg .sidebar-header,body.tg .chat-header,body.tg .chat-input-bar{z-index:30}
body.tg[data-mode="dark"]{--sep:rgba(255,255,255,.13)}body.tg[data-mode="light"]{--sep:rgba(0,0,0,.14)}
body.tg .chat-list{padding:0 0 calc(62px + var(--safe-bot))}
body.tg .chat-item{margin:0;border-radius:0;padding:9px 12px;min-height:72px;height:auto;background:transparent;box-shadow:none;border:0;gap:12px;transform:none}
body.tg .chat-item::after{content:'';position:absolute;bottom:0;inset-inline-start:78px;inset-inline-end:0;height:1px;transform:scaleY(.5);transform-origin:bottom;background:var(--sep,var(--border));pointer-events:none}
body.tg .chat-item:last-child::after{display:none}
body.tg .chat-item:active{background:var(--active)}
@media (min-width:861px){
  body.tg .chat-item.active{background:var(--accent);color:#fff}
  body.tg .chat-item.active .chat-item-name,body.tg .chat-item.active .chat-item-msg,body.tg .chat-item.active .chat-item-time{color:#fff}
  body.tg .chat-item.active::after{display:none}
}
@media (hover:hover){body.tg .chat-item:hover:not(.active){background:var(--hover)}}
body.tg .chat-item .avatar{width:54px;height:54px;flex:none;font-size:20px;font-weight:600;border:0;box-shadow:none;
  background-image:linear-gradient(180deg,rgba(255,255,255,.26),rgba(0,0,0,.07))}
body.tg .chat-item-name{font-size:16.5px;font-weight:600;color:var(--text-1)}
body.tg .chat-item-msg{font-size:15px;color:var(--text-2);line-height:1.45}
body.tg .chat-item-time{font-size:13px;color:var(--text-2)}
body.tg .unread-badge{background:var(--accent);color:#fff;box-shadow:none;min-width:22px;height:22px;border-radius:11px;font-size:13px;font-weight:600}
body.tg .unread-badge.muted{background:var(--text-3)}
body.tg .chat-item .more-btn{opacity:0}
@media (hover:hover){body.tg .chat-item:hover .more-btn{opacity:1}}

body.tg .chat-item-skeleton{display:flex;align-items:center;gap:12px;padding:9px 12px;min-height:72px;border:0;background:transparent;box-shadow:none;border-radius:0}
body.tg .chat-item-skeleton .sk-avatar{width:54px;height:54px;border-radius:50%;flex:none}

@media (max-width:860px){
  body.tg .bottom-nav{inset-inline:0;bottom:0;max-width:none;margin:0;border:0;border-top:.5px solid var(--border);border-radius:0;height:auto;
    padding:6px 4px calc(6px + var(--safe-bot));background:color-mix(in srgb,var(--bg-panel) 86%,transparent);
    backdrop-filter:blur(24px) saturate(1.8);-webkit-backdrop-filter:blur(24px) saturate(1.8);box-shadow:none;animation:none}
  body.tg .bn-item{height:auto;border-radius:0;padding:4px 0 2px;gap:2px;color:var(--text-2)!important;background:transparent!important;box-shadow:none!important}
  body.tg .bn-item svg{width:26px;height:26px}
  body.tg .bn-item b{font-size:10.5px;font-weight:500}
  body.tg .bn-item.active{color:var(--accent)!important}
  body.tg .bn-item.active::before,body.tg .bn-item.active::after{display:none}
  body.tg .bn-ind{display:none!important}
}

body.tg .panel-header{height:auto;min-height:54px;padding-top:var(--safe-top);background:color-mix(in srgb,var(--bg-panel) 90%,transparent);
  border:0;border-bottom:.5px solid var(--border);box-shadow:none;z-index:30}
body.tg .panel-header::after,body.tg .panel-header::before{display:none}
body.tg .settings-tabs{gap:0;padding:0;border-bottom:.5px solid var(--border);background:color-mix(in srgb,var(--bg-panel) 90%,transparent)}
body.tg .settings-tab-btn{flex:1 0 auto;min-width:76px;padding:8px 6px 7px;border-radius:0;background:transparent;box-shadow:none;color:var(--text-2);position:relative;gap:3px}
body.tg .settings-tab-btn .stb-ico{width:auto;height:auto;background:transparent!important;box-shadow:none!important;color:inherit}
body.tg .settings-tab-btn .stb-ico svg{width:22px;height:22px}
body.tg .settings-tab-btn b{font-size:11px;font-weight:500}
body.tg .settings-tab-btn.active{color:var(--accent)}
body.tg .settings-tab-btn.active .stb-ico{color:var(--accent)}
body.tg .settings-tab-btn.active::after{content:'';position:absolute;inset-inline:18%;bottom:0;height:2.5px;border-radius:2px 2px 0 0;background:var(--accent)}
body.tg .settings-tab-btn:hover .stb-ico,body.tg .settings-tab-btn.active:hover .stb-ico{background:transparent}
body.tg .profile-banner{display:none}
body.tg .profile-block{padding-top:22px}
body.tg .profile-block .avatar.xl{margin-top:0;box-shadow:none;border:0}
body.tg .profile-hero-name{font-size:21px;font-weight:600;letter-spacing:0}
body.tg .settings-row{border-bottom:0;position:relative;padding:11px 16px}
body.tg .settings-row::after{content:'';position:absolute;bottom:0;inset-inline-start:58px;inset-inline-end:0;height:1px;transform:scaleY(.5);transform-origin:bottom;background:var(--sep,var(--border))}
body.tg .settings-row:hover .s-ico{transform:none}
body.tg .settings-row .s-title{font-size:16px;font-weight:400}
body.tg .field input,body.tg .field textarea{border-radius:10px;border:0;font-size:16px}

body.tg #groupInfoPanel .info-header{background:transparent;padding-top:22px}
body.tg #groupInfoPanel .info-header::before,body.tg #groupInfoPanel .info-header::after{display:none}
body.tg #groupInfoPanel .info-header .avatar.xl{width:96px;height:96px;box-shadow:none;border:0;outline:0}
body.tg #groupInfoPanel .name{font-size:22px;font-weight:700;margin-top:10px}
body.tg #groupInfoPanel .sub{color:var(--text-2);font-size:14px}
body.tg #groupInfoPanel .gi-badges{justify-content:center}
body.tg #groupInfoPanel .gi-stats{display:flex;gap:0;background:var(--bg-panel);border-radius:12px;overflow:hidden;margin:12px 0 0}
body.tg #groupInfoPanel .gi-stats>div{flex:1;background:transparent;border:0;box-shadow:none;border-radius:0;padding:10px 4px;height:auto}
body.tg #groupInfoPanel .gi-stats>div+div{border-inline-start:.5px solid var(--border)}
body.tg #groupInfoPanel .gi-actions{margin-top:10px}
body.tg #groupInfoPanel .gi-actions button{background:var(--bg-panel);border:0;box-shadow:none;border-radius:12px;color:var(--accent);height:auto;padding:12px 8px}
body.tg #groupInfoPanel .gi-card{background:var(--bg-panel);border:0;box-shadow:none;border-radius:12px;backdrop-filter:none;-webkit-backdrop-filter:none}
body.tg #groupInfoPanel .gi-card h4{font-size:13px;color:var(--text-2);font-weight:500}
body.tg #groupInfoPanel .gi-row{background:transparent;border:0;box-shadow:none;border-radius:0}
body.tg #groupInfoPanel .gi-row+.gi-row{border-top:.5px solid var(--border)}
body.tg #groupInfoPanel .panel-body{background:var(--bg-app)}

body.tg .chat-header{height:auto;min-height:54px;padding:calc(var(--safe-top) + 4px) 10px 4px;
  background:color-mix(in srgb,var(--bg-panel) 82%,transparent);backdrop-filter:blur(22px) saturate(1.8);-webkit-backdrop-filter:blur(22px) saturate(1.8);
  border:0;border-bottom:.5px solid var(--border);box-shadow:none}
body.tg .chat-input-bar{background:color-mix(in srgb,var(--bg-panel) 86%,transparent);backdrop-filter:blur(22px) saturate(1.8);-webkit-backdrop-filter:blur(22px) saturate(1.8);
  border-top:.5px solid var(--border);padding:8px 10px calc(8px + var(--safe-bot));box-shadow:none}
body.tg #msgInput{background:var(--input-bg);border:.5px solid var(--border);border-radius:20px;box-shadow:none}
body.tg .bubble{box-shadow:none;border-radius:18px}

body.tg .msg-row .bubble{box-shadow:none;border-radius:18px}
body.tg .msg-row.out .bubble{background:var(--bubble-out);color:var(--bubble-out-text,inherit);border-start-end-radius:5px}
body.tg .msg-row.in .bubble{background:var(--bubble-in);border:0;border-start-start-radius:5px}
body.tg[data-mode="dark"] .msg-row.out .bubble{background:var(--bubble-out);color:#fff}
body.tg[data-mode="dark"]{--bubble-out:#2b5278;--bubble-in:#182533}
body.tg[data-mode="light"]{--bubble-in:#fff}
body.tg[data-mode="light"] .msg-row.in .bubble{box-shadow:0 1px 1px rgba(0,0,0,.07)}
body.tg .bubble .tick.read{filter:none}
body.tg .chat-header .avatar,body.tg .chat-header .avatar-btn{box-shadow:none;border:0}
body.tg .input-pill{box-shadow:none;border:.5px solid var(--border);background:var(--input-bg);border-radius:20px}
body.tg .input-pill:focus-within{box-shadow:none;border-color:var(--accent)}
body.tg .input-pill #msgInput{background:transparent;border:0;box-shadow:none}
body.tg .jump-to-bottom-btn{box-shadow:0 1px 6px rgba(0,0,0,.25)}

body.tg .dropdown,body.tg .context-menu,body.tg .attach-menu,body.tg .emoji-picker,body.tg .sticker-gif-panel,body.tg .panel,body.tg .emoji-react-bar{
  background:var(--bg-panel);backdrop-filter:none;-webkit-backdrop-filter:none;border:.5px solid var(--border);box-shadow:0 8px 28px rgba(0,0,0,.32)}
body.tg[data-mode="light"] .dropdown,body.tg[data-mode="light"] .context-menu,body.tg[data-mode="light"] .attach-menu,body.tg[data-mode="light"] .emoji-picker,body.tg[data-mode="light"] .panel{background:#fff;box-shadow:0 8px 28px rgba(0,0,0,.16)}
body.tg .dropdown button,body.tg .dropdown .dd-item,body.tg .context-menu button{border-radius:8px}
body.tg .toast{backdrop-filter:none;-webkit-backdrop-filter:none;background:rgba(40,40,42,.96);color:#fff}

body.tg .notif-ask{top:auto;bottom:calc(76px + var(--safe-bot));animation:none}

@media (max-width:860px){
  body.tg .sidebar{z-index:5;transition:transform .38s cubic-bezier(.32,.72,0,1),filter .38s ease}
  body.tg .chat-area{z-index:6;transition:transform .38s cubic-bezier(.32,.72,0,1);box-shadow:-10px 0 30px rgba(0,0,0,.18)}
  body.tg .app.chat-open .sidebar{transform:translateX(-28%);filter:brightness(.72)}
  body.tg[dir="rtl"] .app.chat-open .sidebar{transform:translateX(28%)}
}
body.tg .icon-btn,body.tg .bn-item,body.tg .folder-chip,body.tg .attach-item,body.tg .send-fab{transition:transform .14s ease,background-color .14s ease,opacity .14s ease}
body.tg .icon-btn:active,body.tg .bn-item:active,body.tg .folder-chip:active,body.tg .attach-item:active{transform:scale(.92)}
body.tg .send-fab:active{transform:scale(.9)}
body.tg .msg-row.msg-new .bubble{animation:tgMsgIn .28s cubic-bezier(.2,.9,.3,1) both;transform-origin:bottom}
@keyframes tgMsgIn{from{opacity:0;transform:translateY(12px) scale(.96)}to{opacity:1;transform:none}}
@media (prefers-reduced-motion:reduce){
  body.tg .sidebar,body.tg .chat-area{transition:none}
  body.tg .msg-row.msg-new .bubble{animation:none}
}

#tgSplash{transition:opacity .45s ease,visibility .45s,filter .45s ease,transform .45s ease}
#tgSplash.hide{opacity:0;visibility:hidden;filter:blur(10px);transform:scale(1.03)}

TGSKIN;
}
function admin_skin_css(): string { return <<<'SKINADMIN'
body::before{content:'';position:fixed;inset:-20%;z-index:-1;pointer-events:none;will-change:transform;
  background:radial-gradient(760px 560px at 100% -5%,color-mix(in srgb,var(--accent) 24%,transparent),transparent 62%),
             radial-gradient(680px 560px at -5% 105%,color-mix(in srgb,var(--accent-2) 18%,transparent),transparent 62%);
  animation:skDrift 26s ease-in-out infinite alternate}
.admin-shell{isolation:isolate}
.admin-nav{background:var(--sk-glass);backdrop-filter:blur(22px) saturate(1.4);-webkit-backdrop-filter:blur(22px) saturate(1.4)}
.admin-nav .nav-brand .mark{box-shadow:0 8px 20px -8px var(--sk-glow);position:relative;overflow:hidden}
.admin-nav .nav-brand .mark::after{content:'';position:absolute;inset:0;background:linear-gradient(110deg,transparent 35%,rgba(255,255,255,.55) 50%,transparent 65%);transform:translateX(130%);animation:skSheen 4.5s ease-in-out infinite}
.admin-nav button.tab{position:relative;overflow:hidden;width:calc(100% - 20px);margin:2px 10px;border-radius:14px;border-inline-end:0!important;transition:background .25s,transform .3s var(--sk-spring),color .2s}
.admin-nav button.tab:hover{transform:translateX(-3px);background:color-mix(in srgb,var(--accent) 9%,transparent)}
.admin-nav button.tab.active{background:linear-gradient(100deg,color-mix(in srgb,var(--accent) 22%,transparent),color-mix(in srgb,var(--accent) 6%,transparent));
  box-shadow:inset 0 0 0 1px color-mix(in srgb,var(--accent) 28%,transparent),0 12px 24px -16px var(--sk-glow)}
.admin-nav button.tab svg{transition:transform .4s var(--sk-spring)}
.admin-nav button.tab:hover svg,.admin-nav button.tab.active svg{transform:scale(1.15) rotate(-6deg)}
.badge-count{background:linear-gradient(135deg,#ff5d62,#e0343c);box-shadow:0 0 14px rgba(255,80,90,.5)}
.tab-content.active{animation:skRise .55s var(--sk-out) both}
.admin-header h2{background:linear-gradient(100deg,var(--text-1),var(--accent));-webkit-background-clip:text;background-clip:text;color:transparent}
.stat-card{position:relative;overflow:hidden;background:linear-gradient(160deg,color-mix(in srgb,var(--bg-panel) 88%,transparent),color-mix(in srgb,var(--bg-panel) 70%,transparent));
  backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);border-radius:20px;transition:transform .35s var(--sk-spring),box-shadow .3s,border-color .3s}
.stat-card::before{content:'';position:absolute;top:0;inset-inline:0;height:3px;background:linear-gradient(90deg,var(--accent),var(--accent-2))}
.stat-card:hover{transform:translateY(-5px);border-color:color-mix(in srgb,var(--accent) 45%,var(--border));box-shadow:0 20px 38px -20px var(--sk-glow)}
.stat-card .num{background:linear-gradient(120deg,var(--text-1),var(--accent));-webkit-background-clip:text;background-clip:text;color:transparent}
.stat-grid .stat-card{animation:skRise .6s var(--sk-out) both}
.stat-grid .stat-card:nth-child(2){animation-delay:.05s}.stat-grid .stat-card:nth-child(3){animation-delay:.1s}.stat-grid .stat-card:nth-child(4){animation-delay:.15s}.stat-grid .stat-card:nth-child(n+5){animation-delay:.2s}
.card{background:color-mix(in srgb,var(--bg-panel) 82%,transparent);backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);border-radius:22px}
.table-wrap{border-radius:18px;background:color-mix(in srgb,var(--bg-panel) 82%,transparent);backdrop-filter:blur(12px)}
table.admin-table{background:transparent}
table.admin-table tr:hover td{background:color-mix(in srgb,var(--accent) 7%,transparent)}
.btn{position:relative;overflow:hidden;background:linear-gradient(135deg,var(--accent),var(--accent-2));border-radius:14px;box-shadow:0 12px 24px -12px var(--sk-glow);
  transition:transform .3s var(--sk-spring),box-shadow .25s,opacity .2s}
.btn:hover{opacity:1;transform:translateY(-2px);box-shadow:0 16px 30px -12px var(--sk-glow)}
.btn:active{transform:scale(.94)}
.btn.secondary{background:var(--input-bg);box-shadow:none}.btn.danger{background:var(--danger)}
.form-grid .field input,.form-grid .field textarea,.search-mini input{border:1.5px solid transparent;transition:border-color .25s,box-shadow .3s}
.form-grid .field input:focus,.form-grid .field textarea:focus,.search-mini input:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 4px color-mix(in srgb,var(--accent) 14%,transparent)}

SKINADMIN;
}
