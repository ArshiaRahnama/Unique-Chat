<?php
// ===== TEST SHIM: sqlite instead of MariaDB (test harness only) =====
define('DB_HOST','x'); define('DB_NAME','x'); define('DB_USER','x'); define('DB_PASS','x');
define('OAUTH_GOOGLE_CLIENT_ID','gid'); define('OAUTH_GOOGLE_CLIENT_SECRET','gsecret');
define('OAUTH_DISCORD_CLIENT_ID','did'); define('OAUTH_DISCORD_CLIENT_SECRET','dsecret');
define('OAUTH_GOOGLE_AUTH_URL','http://127.0.0.1:9101/google/authorize');
define('OAUTH_GOOGLE_TOKEN_URL','http://127.0.0.1:9101/google/token');
define('OAUTH_GOOGLE_USER_URL','http://127.0.0.1:9101/google/userinfo');
define('OAUTH_DISCORD_AUTH_URL','http://127.0.0.1:9101/discord/authorize');
define('OAUTH_DISCORD_TOKEN_URL','http://127.0.0.1:9101/discord/token');
define('OAUTH_DISCORD_USER_URL','http://127.0.0.1:9101/discord/userinfo');
class ShimPDO extends PDO {
    private static function fx(string $q): string {
        $q = preg_replace('/NOW\(\)\s*-\s*INTERVAL\s+(\d+)\s+(MINUTE|HOUR|DAY)/i', "datetime('now','-$1 $2')", $q);
        $q = preg_replace('/NOW\(\)/i', "datetime('now')", $q);
        return $q;
    }
    public function prepare(string $q, array $o = []): PDOStatement|false { return parent::prepare(self::fx($q), $o); }
    public function query(string $q, ?int $m = null, ...$a): PDOStatement|false { return parent::query(self::fx($q)); }
    public function exec(string $q): int|false { return parent::exec(self::fx($q)); }
}
function db(): PDO {
    static $pdo = null; if ($pdo) return $pdo;
    $path = '/tmp/claude-0/-home-claude/df465dd7-36e6-5751-8229-223289b75ad1/scratchpad/t/test.sqlite';
    $pdo = new ShimPDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec("PRAGMA foreign_keys = ON");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (name TEXT PRIMARY KEY, value TEXT, grp TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT NOT NULL UNIQUE, username TEXT UNIQUE, password_hash TEXT NOT NULL DEFAULT '', full_name TEXT NOT NULL DEFAULT '', bio TEXT DEFAULT '', avatar_color TEXT DEFAULT '#4aa3f0', avatar_photo TEXT, theme_accent TEXT DEFAULT 'sky', theme_mode TEXT DEFAULT 'light', is_banned INTEGER NOT NULL DEFAULT 0, is_verified INTEGER DEFAULT 0, two_factor_enabled INTEGER NOT NULL DEFAULT 0, mailx_email TEXT, last_seen TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS conversations (id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT, is_saved INTEGER DEFAULT 0, created_by INTEGER)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS conversation_members (id INTEGER PRIMARY KEY AUTOINCREMENT, conversation_id INTEGER, user_id INTEGER)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, session_token TEXT UNIQUE, device_label TEXT, ip_address TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, last_active_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, ip TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, type TEXT, title TEXT, body TEXT, conversation_id INTEGER, actor_id INTEGER)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS oauth_identities (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, provider TEXT NOT NULL, provider_uid TEXT NOT NULL, email TEXT, display_name TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, last_login_at TEXT, UNIQUE(provider, provider_uid))");
    return $pdo;
}
