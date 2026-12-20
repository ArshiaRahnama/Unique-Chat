<?php
/**
 * oauth.php — شروع و بازگشت اتصال با Google / Discord
 *   oauth.php?action=start&provider=google|discord&intent=login|register   (از صفحهٔ ورود)
 *   oauth.php?action=start&provider=…&intent=link&t=CSRF                   (اتصال حساب دیگر از تنظیمات)
 *   oauth.php?action=callback&provider=…                                   (آدرسی که باید در کنسول Google/Discord ثبت شود)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/oauth_lib.php';

function oauth_fail(string $code, string $to = 'auth.php'): void {
    unset($_SESSION['oauth_flow']);
    header('Location: ' . $to . '?oauth_error=' . rawurlencode($code));
    exit;
}

$action   = $_GET['action'] ?? '';
$provider = (string) ($_GET['provider'] ?? '');
if (!in_array($provider, OAUTH_PROVIDERS, true)) oauth_fail('state');

if ($action === 'start') {
    $intent = (string) ($_GET['intent'] ?? 'login');
    if (!in_array($intent, ['login', 'register', 'link'], true)) $intent = 'login';
    if (!oauth_provider_enabled($provider)) oauth_fail('disabled', $intent === 'link' ? 'index.php' : 'auth.php');

    if ($intent === 'link') {
        // اتصال حساب دیگر فقط برای کاربر واردشده و با توکن CSRF (جلوگیری از اتصال اجباری)
        if (!current_user()) oauth_fail('login_first');
        if (!hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) ($_GET['t'] ?? ''))) oauth_fail('state', 'index.php');
    } elseif (current_user()) {
        header('Location: index.php'); exit;
    }
    header('Cache-Control: no-store');
    header('Location: ' . oauth_begin($provider, $intent));
    exit;
}

if ($action === 'callback') {
    header('Cache-Control: no-store');
    $flow = $_SESSION['oauth_flow'] ?? null;
    unset($_SESSION['oauth_flow']);
    $back = ($flow['intent'] ?? '') === 'link' ? 'index.php' : 'auth.php';

    if (!$flow || $flow['provider'] !== $provider) oauth_fail('state');
    if ((time() - (int) $flow['at']) > OAUTH_STATE_TTL) oauth_fail('expired', $back);
    if (!hash_equals($flow['state'], (string) ($_GET['state'] ?? ''))) oauth_fail('state', $back);
    if (isset($_GET['error']) || empty($_GET['code'])) oauth_fail('denied', $back);
    if (!oauth_provider_enabled($provider)) oauth_fail('disabled', $back);

    $prof = oauth_exchange_profile($provider, (string) $_GET['code'], $flow['verifier']);
    if (isset($prof['error'])) oauth_fail($prof['error'], $back);

    $pdo = db();
    $owner = oauth_find_user($pdo, $provider, $prof['uid']);

    if ($flow['intent'] === 'link') {
        $me = current_user();
        if (!$me) oauth_fail('login_first');
        if ($owner && (int) $owner['id'] !== (int) $me['id']) oauth_fail('taken', 'index.php');
        if (!$owner) {
            $has = $pdo->prepare("SELECT 1 FROM oauth_identities WHERE user_id = ? AND provider = ? LIMIT 1");
            $has->execute([$me['id'], $provider]);
            if (!$has->fetchColumn()) oauth_link($pdo, (int) $me['id'], $provider, $prof);
        }
        header('Location: index.php?linked=' . $provider);
        exit;
    }

    if ($owner) {
        if ((int) $owner['is_banned'] === 1) oauth_fail('banned');
        oauth_touch($pdo, $provider, $prof['uid'], $prof['email']);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $owner['id'];
        create_user_session((int) $owner['id']);
        header('Location: index.php');
        exit;
    }

    session_regenerate_id(true);
    $_SESSION['pending_oauth'] = ['provider' => $provider, 'uid' => $prof['uid'], 'email' => $prof['email'],
        'name' => $prof['name'], 'avatar' => $prof['avatar'], 'at' => time()];
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
    header('Location: auth.php?step=setup');
    exit;
}

oauth_fail('state');
