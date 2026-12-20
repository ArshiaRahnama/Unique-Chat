<?php
/**
 * oauth_lib.php 
 * ---------------------------------------------------------
 * ثبت‌نام و ورود فقط با اتصال حساب Google یا Discord (OAuth 2.0 / Authorization Code + PKCE).
 * شماره موبایل دیگر لازم نیست.
 *
 * قواعد امنیتی:
 *  - هویت فقط با (provider, provider_uid) تطبیق داده می‌شود؛ هرگز با «ایمیل» به حساب موجود وصل نمی‌شود
 *    (جلوگیری از تصاحب حساب با ایمیل تأییدنشده).
 *  - state تصادفی + PKCE (S256)، یک‌بارمصرف و با انقضا (۱۰ دقیقه) در نشست.
 *  - تبادل code و گرفتن پروفایل فقط سمت سرور (curl با تأیید TLS).
 *  - کلید محرمانه (client secret) هرگز به مرورگر نمی‌رسد.
 * ---------------------------------------------------------
 */

const OAUTH_PROVIDERS = ['google', 'discord'];
const OAUTH_PENDING_TTL = 900;
const OAUTH_STATE_TTL   = 600;

function oauth_provider_meta(string $p): array {
    $meta = [
        'google' => [
            'label'     => 'Google',
            'label_fa'  => 'گوگل',
            'auth_url'  => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url' => 'https://oauth2.googleapis.com/token',
            'user_url'  => 'https://openidconnect.googleapis.com/v1/userinfo',
            'scope'     => 'openid email profile',
            'extra'     => ['prompt' => 'select_account'],
        ],
        'discord' => [
            'label'     => 'Discord',
            'label_fa'  => 'دیسکورد',
            'auth_url'  => 'https://discord.com/oauth2/authorize',
            'token_url' => 'https://discord.com/api/oauth2/token',
            'user_url'  => 'https://discord.com/api/users/@me',
            'scope'     => 'identify email',
            'extra'     => ['prompt' => 'consent'],
        ],
    ];
    $m = $meta[$p] ?? [];
    foreach (['auth_url' => 'AUTH_URL', 'token_url' => 'TOKEN_URL', 'user_url' => 'USER_URL'] as $k => $suffix) {
        $const = 'OAUTH_' . strtoupper($p) . '_' . $suffix;
        if ($m && defined($const)) $m[$k] = constant($const);
    }
    return $m;
}

function oauth_conf(string $p, string $key): string {
    $const = 'OAUTH_' . strtoupper($p) . '_' . strtoupper($key);
    if (defined($const) && constant($const) !== '') return (string) constant($const);
    return trim(setting('oauth_' . $p . '_' . $key, ''));
}

function oauth_provider_enabled(string $p): bool {
    if (!in_array($p, OAUTH_PROVIDERS, true)) return false;
    if (setting('oauth_' . $p . '_enabled', '1') === '0') return false;
    return oauth_conf($p, 'client_id') !== '' && oauth_conf($p, 'client_secret') !== '';
}

function oauth_enabled_providers(): array {
    $out = [];
    foreach (OAUTH_PROVIDERS as $p) if (oauth_provider_enabled($p)) $out[] = $p;
    return $out;
}

function oauth_base_url(): string {
    $fixed = rtrim(trim(setting('oauth_base_url', '')), '/');
    if ($fixed !== '') return $fixed;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $host)) $host = 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}
function oauth_redirect_uri(string $p): string {
    return oauth_base_url() . '/oauth.php?action=callback&provider=' . $p;
}

function oauth_b64url(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }

function oauth_begin(string $p, string $intent): string {
    $m = oauth_provider_meta($p);
    $state = bin2hex(random_bytes(24));
    $verifier = oauth_b64url(random_bytes(48));
    $_SESSION['oauth_flow'] = ['state' => $state, 'verifier' => $verifier, 'provider' => $p, 'intent' => $intent, 'at' => time()];
    $q = [
        'client_id'             => oauth_conf($p, 'client_id'),
        'redirect_uri'          => oauth_redirect_uri($p),
        'response_type'         => 'code',
        'scope'                 => $m['scope'],
        'state'                 => $state,
        'code_challenge'        => oauth_b64url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
    ] + $m['extra'];
    return $m['auth_url'] . (str_contains($m['auth_url'], '?') ? '&' : '?') . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
}

function oauth_http(string $url, ?array $post = null, array $headers = []): array {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'User-Agent: UniqueChat/1.0'], $headers),
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
    ];
    if ($post !== null) { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = http_build_query($post); }
    if (defined('OAUTH_CA_BUNDLE') && OAUTH_CA_BUNDLE) $opts[CURLOPT_CAINFO] = OAUTH_CA_BUNDLE;
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($body === false) return [0, null];
    $j = json_decode((string) $body, true);
    return [$code, is_array($j) ? $j : null];
}

function oauth_exchange_profile(string $p, string $code, string $verifier): array {
    $m = oauth_provider_meta($p);
    [$c, $tok] = oauth_http($m['token_url'], [
        'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => oauth_redirect_uri($p),
        'client_id' => oauth_conf($p, 'client_id'), 'client_secret' => oauth_conf($p, 'client_secret'), 'code_verifier' => $verifier,
    ]);
    if ($c === 0) return ['error' => 'network'];
    if ($c !== 200 || empty($tok['access_token'])) return ['error' => 'token'];
    [$c2, $u] = oauth_http($m['user_url'], null, ['Authorization: Bearer ' . $tok['access_token']]);
    if ($c2 === 0) return ['error' => 'network'];
    if ($c2 !== 200 || !$u) return ['error' => 'profile'];
    return oauth_normalize_profile($p, $u);
}

function oauth_normalize_profile(string $p, array $u): array {
    if ($p === 'google') {
        $uid = (string) ($u['sub'] ?? '');
        $name = (string) ($u['name'] ?? ($u['given_name'] ?? ''));
        $email = (!empty($u['email']) && !empty($u['email_verified'])) ? (string) $u['email'] : '';
        $avatar = (string) ($u['picture'] ?? '');
    } else {
        $uid = (string) ($u['id'] ?? '');
        $name = (string) (($u['global_name'] ?? '') !== '' ? $u['global_name'] : ($u['username'] ?? ''));
        $email = (!empty($u['email']) && !empty($u['verified'])) ? (string) $u['email'] : '';
        $avatar = (!empty($u['avatar']) && $uid !== '') ? 'https://cdn.discordapp.com/avatars/' . $uid . '/' . $u['avatar'] . '.png?size=128' : '';
    }
    if ($uid === '' || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $uid)) return ['error' => 'profile'];
    $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));
    return ['uid' => $uid, 'email' => mb_substr($email, 0, 190), 'name' => mb_substr($name, 0, 60), 'avatar' => $avatar];
}

function oauth_find_user(PDO $pdo, string $p, string $uid): ?array {
    $s = $pdo->prepare("SELECT u.* FROM oauth_identities oi JOIN users u ON u.id = oi.user_id WHERE oi.provider = ? AND oi.provider_uid = ? LIMIT 1");
    $s->execute([$p, $uid]);
    $r = $s->fetch();
    return $r ?: null;
}

function oauth_touch(PDO $pdo, string $p, string $uid, string $email): void {
    $pdo->prepare("UPDATE oauth_identities SET last_login_at = ?, email = CASE WHEN ? <> '' THEN ? ELSE email END WHERE provider = ? AND provider_uid = ?")
        ->execute([date('Y-m-d H:i:s'), $email, $email, $p, $uid]);
}

function oauth_link(PDO $pdo, int $userId, string $p, array $prof): void {
    $pdo->prepare("INSERT INTO oauth_identities (user_id, provider, provider_uid, email, display_name, created_at, last_login_at) VALUES (?, ?, ?, ?, ?, ?, ?)")
        ->execute([$userId, $p, $prof['uid'], $prof['email'] ?: null, $prof['name'] ?: null, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
}

function oauth_user_identities(PDO $pdo, int $userId): array {
    $s = $pdo->prepare("SELECT provider, email, display_name, created_at FROM oauth_identities WHERE user_id = ? ORDER BY id");
    $s->execute([$userId]);
    return $s->fetchAll();
}

function oauth_placeholder_phone(): string { return 'oa' . bin2hex(random_bytes(6)); }

function is_real_phone($phone): bool { return is_string($phone) && preg_match('/^09[0-9]{9}$/', $phone) === 1; }

function oauth_reserved_username(string $u): bool {
    static $r = ['admin', 'administrator', 'root', 'system', 'support', 'help', 'moderator', 'mod', 'staff', 'official',
        'uniquechat', 'unique', 'bot', 'botfather', 'telegram', 'discord', 'google', 'null', 'undefined', 'api', 'www', 'security'];
    return in_array($u, $r, true);
}

function oauth_username_problem(PDO $pdo, string $raw): ?string {
    $u = normalize_username($raw);
    if (!$u) return 'آیدی باید با حرف انگلیسی شروع شود و بین ۳ تا ۲۰ حرف/عدد انگلیسی یا زیرخط باشد.';
    if (oauth_reserved_username($u)) return 'این آیدی رزرو شده است؛ آیدی دیگری انتخاب کنید.';
    $s = $pdo->prepare("SELECT 1 FROM users WHERE username = ? LIMIT 1");
    $s->execute([$u]);
    if ($s->fetchColumn()) return 'این آیدی قبلاً استفاده شده است.';
    return null;
}

function oauth_password_problem(string $pw, string $username): ?string {
    if (mb_strlen($pw) < 8) return 'رمز عبور باید حداقل ۸ کاراکتر باشد.';
    if (mb_strlen($pw) > 128) return 'رمز عبور خیلی طولانی است (حداکثر ۱۲۸ کاراکتر).';
    if (strtolower($pw) === strtolower($username)) return 'رمز عبور نباید با آیدی یکسان باشد.';
    if (!preg_match('/[^\d]/u', $pw)) return 'رمز عبور نباید فقط عدد باشد.';
    return null;
}

function oauth_create_account(PDO $pdo, array $prof, string $p, string $fullName, string $username, string $passwordHash): int {
    $colors = ['#e05c5c', '#4aa3f0', '#43b581', '#f0a13f', '#9b6ee6', '#e6668f', '#3fb6b6', '#c98a4b', '#6f8ce0'];
    $now = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO users (phone, username, password_hash, full_name, avatar_color, theme_accent, theme_mode, last_seen) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([oauth_placeholder_phone(), $username, $passwordHash, $fullName, $colors[array_rand($colors)],
                setting('default_theme_accent', 'gold'), setting('default_theme_mode', 'dark'), $now]);
        $userId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO conversations (type, is_saved, created_by) VALUES ('private', 1, ?)")->execute([$userId]);
        $convId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO conversation_members (conversation_id, user_id) VALUES (?, ?)")->execute([$convId, $userId]);
        oauth_link($pdo, $userId, $p, $prof);
        $pdo->commit();
        return $userId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function oauth_error_text(string $code): string {
    $t = [
        'denied'      => 'اتصال لغو شد. برای ادامه، حساب خود را متصل کنید.',
        'expired'     => 'زمان اتصال تمام شد. دوباره تلاش کنید.',
        'state'       => 'درخواست معتبر نبود؛ دوباره از دکمهٔ اتصال شروع کنید.',
        'network'     => 'ارتباط با سرویس برقرار نشد. چند لحظه بعد دوباره تلاش کنید.',
        'token'       => 'سرویس اتصال را نپذیرفت. دوباره تلاش کنید.',
        'profile'     => 'اطلاعات حساب دریافت نشد. دوباره تلاش کنید.',
        'disabled'    => 'این روش اتصال فعال نیست.',
        'banned'      => 'دسترسی شما به این سرویس مسدود شده است.',
        'taken'       => 'این حساب قبلاً به کاربر دیگری متصل شده است.',
        'login_first' => 'ابتدا وارد حساب خود شوید.',
    ];
    return $t[$code] ?? 'خطایی رخ داد. دوباره تلاش کنید.';
}
