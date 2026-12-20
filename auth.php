<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/oauth_lib.php';

if (($_GET['action'] ?? '') === 'favicon_ico') {
    serve_favicon_ico();
    exit;
}

if (current_user()) {
    header('Location: index.php');
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? null;

if (isset($_GET['ref']) && preg_match('/^[A-Za-z0-9]{6,8}$/', (string) $_GET['ref'])) { $_SESSION['ref_code'] = strtolower((string) $_GET['ref']); }

if ($action) {
    switch ($action) {

        case 'login': {
            check_csrf();
            $username = normalize_username($_POST['username'] ?? '');
            $password = (string) ($_POST['password'] ?? '');
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
            if (!$username || $password === '') {
                json_response(['ok' => false, 'error' => 'invalid', 'message' => 'آیدی یا رمز عبور اشتباه است.']);
            }

            // فیکس امنیتی: قبلاً هیچ محدودیتی روی تعداد تلاش ورود نبود (قابل حدس‌زنی رمز با brute-force)
            $limitMsg = check_login_rate_limit($username, $ip);
            if ($limitMsg !== null) {
                json_response(['ok' => false, 'error' => 'too_many_attempts', 'message' => $limitMsg]);
            }

            $pdo = db();
            $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? LIMIT 1");
            $stmt->execute([$username]);
            $user = $stmt->fetch();

            $pwOk = password_verify($password, ($user && $user['password_hash'] !== '') ? $user['password_hash'] : '$2y$10$1BLHT.PkayCem6CpJm8PGOC8w6fFiBs6jTJo.0D/MkEZkjgYIGNT6');
            if (!$user || $user['password_hash'] === '' || !$pwOk) {
                record_failed_login($username, $ip);
                json_response(['ok' => false, 'error' => 'invalid', 'message' => 'آیدی یا رمز عبور اشتباه است.']);
            }
            if ((int) $user['is_banned'] === 1) {
                json_response(['ok' => false, 'error' => 'banned', 'message' => 'دسترسی شما به این سرویس مسدود شده است.']);
            }

            clear_login_attempts($username);

            if ((int) $user['two_factor_enabled'] === 1 && otp_is_enabled()) {
                $r = issue_otp($user['phone'], '2fa_login');
                if (!$r['ok']) json_response($r);
                $_SESSION['pending_2fa'] = ['user_id' => (int) $user['id'], 'phone' => $user['phone'], 'at' => time()];
                $r['requires_2fa'] = true;
                $r['phone_masked'] = substr($user['phone'], 0, 4) . '***' . substr($user['phone'], -3);
                json_response($r);
            }

            session_regenerate_id(true);
            $_SESSION['user_id'] = $user['id'];
            create_user_session((int) $user['id']);
            json_response(['ok' => true, 'redirect' => 'index.php']);
        }

        case 'login_verify_2fa': {
            check_csrf();
            $pending = $_SESSION['pending_2fa'] ?? null;
            $code = trim($_POST['code'] ?? '');
            if (!$pending || (time() - $pending['at']) > 600) {
                json_response(['ok' => false, 'error' => 'session_expired', 'message' => 'زمان جلسه به پایان رسیده، دوباره وارد شوید.']);
            }
            if ($code === '') {
                json_response(['ok' => false, 'error' => 'invalid', 'message' => 'کد را وارد کنید.']);
            }
            $r = verify_otp_code($pending['phone'], $code);
            if (!$r['ok']) json_response($r);

            $pdo = db();
            $stmt = $pdo->prepare("SELECT is_banned FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$pending['user_id']]);
            $u = $stmt->fetch();
            if (!$u || (int) $u['is_banned'] === 1) {
                unset($_SESSION['pending_2fa']);
                json_response(['ok' => false, 'error' => 'banned', 'message' => 'دسترسی شما به این سرویس مسدود شده است.']);
            }

            unset($_SESSION['pending_2fa']);
            session_regenerate_id(true);
            $_SESSION['user_id'] = $pending['user_id'];
            create_user_session((int) $pending['user_id']);
            json_response(['ok' => true, 'redirect' => 'index.php']);
        }

        case 'register_start':
        case 'register_verify_otp': {
            check_csrf();
            json_response(['ok' => false, 'error' => 'oauth_only', 'message' => 'ثبت‌نام فقط با اتصال حساب Google یا Discord انجام می‌شود.'], 410);
        }

        case 'oauth_check_username': {
            check_csrf();
            $pend = $_SESSION['pending_oauth'] ?? null;
            if (!$pend || (time() - $pend['at']) > OAUTH_PENDING_TTL) json_response(['ok' => false, 'error' => 'session_expired', 'message' => 'زمان تکمیل ثبت‌نام تمام شد؛ حساب را دوباره متصل کنید.']);
            $_SESSION['ou_checks'] = ($_SESSION['ou_checks'] ?? 0) + 1;
            if ($_SESSION['ou_checks'] > 120) json_response(['ok' => false, 'error' => 'too_many', 'message' => 'تعداد بررسی‌ها زیاد شد؛ کمی بعد دوباره تلاش کنید.'], 429);
            $why = oauth_username_problem(db(), (string) ($_POST['username'] ?? ''));
            json_response(['ok' => true, 'available' => $why === null, 'message' => $why ?? 'این آیدی آزاد است.']);
        }

        case 'oauth_complete': {
            check_csrf();
            $pend = $_SESSION['pending_oauth'] ?? null;
            if (!$pend || (time() - $pend['at']) > OAUTH_PENDING_TTL) {
                unset($_SESSION['pending_oauth']);
                json_response(['ok' => false, 'error' => 'session_expired', 'message' => 'زمان تکمیل ثبت‌نام تمام شد؛ حساب را دوباره متصل کنید.']);
            }
            $fullName = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($_POST['full_name'] ?? ''))), 0, 60);
            $username = normalize_username((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $password2 = (string) ($_POST['password2'] ?? '');
            $pdo = db();
            if (mb_strlen($fullName) < 2) json_response(['ok' => false, 'field' => 'full_name', 'error' => 'invalid_name', 'message' => 'لطفاً نام معتبر وارد کنید (حداقل ۲ حرف).']);
            if ($why = oauth_username_problem($pdo, (string) ($_POST['username'] ?? ''))) json_response(['ok' => false, 'field' => 'username', 'error' => 'invalid_username', 'message' => $why]);
            if ($why = oauth_password_problem($password, $username)) json_response(['ok' => false, 'field' => 'password', 'error' => 'weak_password', 'message' => $why]);
            if ($password !== $password2) json_response(['ok' => false, 'field' => 'password2', 'error' => 'password_mismatch', 'message' => 'رمز عبور و تکرار آن یکسان نیستند.']);
            if (oauth_find_user($pdo, $pend['provider'], $pend['uid'])) {
                unset($_SESSION['pending_oauth']);
                json_response(['ok' => false, 'error' => 'exists', 'message' => 'این حساب قبلاً ثبت‌نام کرده است؛ از صفحهٔ ورود وارد شوید.']);
            }
            try {
                $userId = oauth_create_account($pdo, ['uid' => $pend['uid'], 'email' => $pend['email'], 'name' => $pend['name']], $pend['provider'], $fullName, $username, password_hash($password, PASSWORD_DEFAULT));
            } catch (Throwable $e) {
                json_response(['ok' => false, 'field' => 'username', 'error' => 'db_error', 'message' => 'ساخت حساب انجام نشد؛ آیدی دیگری امتحان کنید یا دوباره تلاش کنید.']);
            }
            try { if (!empty($_SESSION['ref_code'])) referral_apply($pdo, $userId, (string) $_SESSION['ref_code']); } catch (Throwable $e) {}
            unset($_SESSION['ref_code'], $_SESSION['pending_oauth'], $_SESSION['ou_checks']);
            session_regenerate_id(true);
            $_SESSION['user_id'] = $userId;
            create_user_session($userId);
            json_response(['ok' => true, 'redirect' => 'index.php']);
        }

        case 'oauth_cancel': {
            check_csrf();
            unset($_SESSION['pending_oauth']);
            json_response(['ok' => true]);
        }

        case 'forgot_start': {
            check_csrf();
            $username = normalize_username($_POST['username'] ?? '');
            if (!$username) {
                json_response(['ok' => false, 'error' => 'invalid', 'message' => 'آیدی معتبر نیست.']);
            }

            if (!otp_is_enabled()) {
                json_response(['ok' => true, 'sms_enabled' => false, 'message' => setting('forgot_disabled_text'), 'support' => setting('support_contact')]);
            }

            $pdo = db();
            $stmt = $pdo->prepare("SELECT id, phone, mailx_email, is_banned FROM users WHERE username = ? LIMIT 1");
            $stmt->execute([$username]);
            $user = $stmt->fetch();
            if (!$user) {
                json_response(['ok' => false, 'error' => 'not_found', 'message' => 'کاربری با این آیدی یافت نشد.']);
            }
            if ((int) $user['is_banned'] === 1) {
                json_response(['ok' => false, 'error' => 'banned', 'message' => 'دسترسی شما به این سرویس مسدود شده است.']);
            }

            if (!is_real_phone($user['phone'])) {
                json_response(['ok' => false, 'error' => 'oauth_only', 'message' => 'این حساب با Google/Discord ساخته شده؛ با همان حساب وارد شوید و از تنظیمات، رمز جدید بگذارید.']);
            }
            $r = issue_otp($user['phone'], 'reset_password', $user['mailx_email']);
            if (!$r['ok']) json_response($r);

            $_SESSION['pending_reset'] = ['user_id' => (int) $user['id'], 'phone' => $user['phone'], 'at' => time()];
            $r['sms_enabled'] = true;
            $maskedPhone = substr($user['phone'], 0, 4) . '***' . substr($user['phone'], -3);
            $r['phone_masked'] = $maskedPhone;
            json_response($r);
        }

        case 'forgot_verify_otp': {
            check_csrf();
            $pending = $_SESSION['pending_reset'] ?? null;
            $code = trim($_POST['code'] ?? '');
            if (!$pending || (time() - $pending['at']) > 600) {
                json_response(['ok' => false, 'error' => 'session_expired', 'message' => 'زمان جلسه به پایان رسیده، دوباره تلاش کنید.']);
            }
            $r = verify_otp_code($pending['phone'], $code);
            if (!$r['ok']) json_response($r);

            $_SESSION['pending_reset']['verified'] = true;
            json_response(['ok' => true]);
        }

        case 'reset_password': {
            check_csrf();
            $pending = $_SESSION['pending_reset'] ?? null;
            if (!$pending || empty($pending['verified']) || (time() - $pending['at']) > 900) {
                json_response(['ok' => false, 'error' => 'session_expired', 'message' => 'زمان جلسه به پایان رسیده، دوباره تلاش کنید.']);
            }
            $password = (string) ($_POST['password'] ?? '');
            $password2 = (string) ($_POST['password2'] ?? '');
            if (mb_strlen($password) < 6) {
                json_response(['ok' => false, 'error' => 'weak_password', 'message' => 'رمز عبور باید حداقل ۶ کاراکتر باشد.']);
            }
            if ($password !== $password2) {
                json_response(['ok' => false, 'error' => 'password_mismatch', 'message' => 'رمز عبور و تکرار آن یکسان نیستند.']);
            }

            $pdo = db();
            $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([password_hash($password, PASSWORD_DEFAULT), $pending['user_id']]);
            $pdo->prepare("DELETE FROM user_sessions WHERE user_id = ?")->execute([$pending['user_id']]);

            unset($_SESSION['pending_reset']);
            session_regenerate_id(true);
            $_SESSION['user_id'] = $pending['user_id'];
            create_user_session((int) $pending['user_id']);
            json_response(['ok' => true, 'redirect' => 'index.php']);
        }

        default:
            json_response(['ok' => false, 'error' => 'unknown_action'], 400);
    }
    exit;
}

$csrf = csrf_token();
$siteName = h(setting('site_name', 'یونیک چت'));
$accent = h(setting('default_theme_accent', 'gold'));
$mode = h(setting('default_theme_mode', 'dark'));
$smsEnabled = otp_is_enabled();
$mailxAvailable = mailx_channel_enabled();
$providers = oauth_enabled_providers();
$pendingOauth = $_SESSION['pending_oauth'] ?? null;
if ($pendingOauth && (time() - $pendingOauth['at']) > OAUTH_PENDING_TTL) { unset($_SESSION['pending_oauth']); $pendingOauth = null; }
$oauthErr = isset($_GET['oauth_error']) ? oauth_error_text((string) $_GET['oauth_error']) : '';
function oauth_mask_email(string $e): string { if (!str_contains($e, '@')) return ''; [$l, $d] = explode('@', $e, 2); return mb_substr($l, 0, 1) . '•••@' . $d; }
$pendingInfo = $pendingOauth ? ['provider' => $pendingOauth['provider'], 'label' => oauth_provider_meta($pendingOauth['provider'])['label'], 'email' => oauth_mask_email($pendingOauth['email']), 'name' => $pendingOauth['name']] : null;
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<link rel="icon" type="image/x-icon" href="index.php?action=favicon_ico">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="csrf" content="<?php echo $csrf; ?>">
<meta name="sms-enabled" content="<?php echo $smsEnabled ? '1' : '0'; ?>">
<meta name="mailx-available" content="<?php echo $mailxAvailable ? '1' : '0'; ?>">
<title><?php echo $siteName; ?> — ورود</title>
<style>
@font-face{font-family:'Vazirmatn';font-style:normal;font-weight:100 900;font-display:swap;src:url('assets/Vazirmatn-Variable.woff2') format('woff2');}
<?php echo app_css(); ?>
.auth-card{ max-width:400px; }
.auth-tabs{ display:flex; background: var(--input-bg); border-radius:12px; padding:4px; margin-bottom:22px; gap:4px; }
.auth-tab-btn{ flex:1; padding:9px 6px; border-radius:9px; font-size:13.5px; font-weight:700; color: var(--text-2); transition: background .18s var(--ease), color .18s var(--ease); }
.auth-tab-btn.active{ background: var(--bg-panel); color: var(--accent); box-shadow: var(--shadow-1); }
.auth-links{ display:flex; justify-content:space-between; margin-top:16px; font-size:12.5px; }
.auth-links button{ color: var(--accent); font-weight:600; }
.auth-links button:hover{ text-decoration:underline; }
.pw-field{ position:relative; }
.pw-field input{ padding-inline-end:42px !important; }
.pw-eye{ position:absolute; top:50%; inset-inline-end:12px; transform:translateY(-50%); color: var(--text-3); width:20px; height:20px; cursor:pointer; }
.support-box{ background: var(--input-bg); border-radius:12px; padding:16px; text-align:center; margin-bottom:18px; }
.support-box .s-icon{ width:40px; height:40px; border-radius:50%; background: var(--accent-soft); color: var(--accent); display:flex; align-items:center; justify-content:center; margin:0 auto 10px; }
.support-box .s-icon svg{ width:20px; height:20px; }
.support-box p{ font-size:13.5px; color: var(--text-1); line-height:1.9; margin-bottom:8px; }
.support-box .s-contact{ font-size:14.5px; font-weight:700; color: var(--accent); direction:ltr; display:inline-block; }

.auth-tab-btn.active{color:var(--auth-link,#0f6fa3) !important}
.auth-links button, #goLoginFromRegister, .support-box .s-contact{ color: color-mix(in srgb, var(--accent) 62%, #000) !important; }
.auth-foot{color:#667380}
</style>
<style id="skin-css"><?= skin_css() ?></style>
<style>html body button.auth-tab-btn.active[data-tab]{color:var(--auth-link,#0f6fa3) !important}html body .auth-card .auth-foot{color:#667380 !important}html body #goForgot,html body #goRegisterFromLogin,html body .auth-card button.auth-link{color:var(--auth-link,#0f6fa3) !important}</style>
<style>body[data-accent="gold"][data-mode="dark"]{--auth-link:#F2BD3A}body[data-accent="gold"][data-mode="light"]{--auth-link:#8a5d00}body[data-accent="gold"] .auth-btn,body[data-accent="gold"] .auth-card button.primary{color:#1b1304}.auth-card .auth-logo img{width:100%;height:100%;display:block}body[data-accent="gold"] .auth-wrap{background:radial-gradient(60vmax 40vmax at 85% -5%,rgba(242,189,58,.16),transparent 60%),radial-gradient(50vmax 36vmax at 0% 105%,rgba(201,138,18,.14),transparent 60%),var(--bg-panel) !important}.auth-ver{margin-top:6px;font-size:11.5px;opacity:.75;text-align:center;direction:ltr}.auth-ver a{color:inherit}</style>
<style id="auth-v55">
.auth-wrap{ min-height:100vh; min-height:100dvh; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:0; padding:28px 24px calc(28px + env(safe-area-inset-bottom,0px)); background:var(--bg-panel) !important; }
.auth-wrap::before, .auth-wrap::after{ display:none !important; }
.auth-hero{ display:none !important; }
.auth-card{ background:transparent !important; -webkit-backdrop-filter:none !important; backdrop-filter:none !important; border:0 !important; box-shadow:none !important; border-radius:0 !important; padding:0 !important; width:100%; max-width:360px !important; flex:none !important; }
.auth-card::after{ display:none !important; }
.auth-card .auth-logo{ display:flex !important; width:120px; height:120px; margin:0 auto 18px; border-radius:50%; align-items:center; justify-content:center; background:none; border-radius:30px; overflow:hidden; box-shadow:0 12px 40px -8px color-mix(in srgb,var(--accent) 45%,transparent); }
.auth-card .auth-logo svg{ width:58px; height:58px; }
.auth-tabs{ background:none !important; padding:0 !important; justify-content:center; gap:26px !important; margin:0 0 6px !important; border-radius:0 !important; }
.auth-tab-btn{ flex:none !important; background:none !important; box-shadow:none !important; padding:6px 2px 8px !important; border-radius:0 !important; font-size:14px; font-weight:700; color:var(--text-2) !important; border-bottom:2px solid transparent; }
.auth-tab-btn.active{ color:var(--accent) !important; border-bottom-color:var(--accent); }
.auth-title{ text-align:center; font-size:28px !important; font-weight:800 !important; color:var(--text-1) !important; margin:14px 0 8px !important; }
.auth-sub{ text-align:center; font-size:14.5px !important; line-height:1.8; color:var(--text-2) !important; margin:0 0 26px !important; }
.auth-field{ margin-bottom:14px !important; }
.auth-field input{ height:54px; border-radius:12px !important; background:transparent !important; border:1px solid color-mix(in srgb,var(--text-2) 40%,transparent) !important; font-size:16px; padding:0 16px; box-shadow:none !important; }
.auth-field input:focus{ border-color:var(--accent) !important; box-shadow:0 0 0 1px var(--accent) !important; }
.auth-btn{ height:52px; border-radius:12px !important; font-size:16px; font-weight:700; background:color-mix(in srgb, var(--accent) 66%, #000) !important; box-shadow:none !important; margin-top:8px; }
.auth-btn:hover{ transform:none; filter:brightness(1.06); }
.auth-links{ justify-content:center !important; gap:22px; }
.auth-err{ text-align:center; }
@media (min-width:900px){ .auth-card{ max-width:380px !important; } }
</style>
<style>body[data-accent="gold"] .auth-btn{background:linear-gradient(135deg,#F7CB55,#D4A017 55%,#B8860B) !important;color:#1b1304 !important;box-shadow:0 10px 28px -10px rgba(242,189,58,.6) !important}body[data-accent="gold"] .auth-btn:disabled{opacity:.6}</style>
<style id="auth-style">
.oauth-list{ display:flex; flex-direction:column; gap:10px; margin:0 0 4px; }
.oauth-btn{ position:relative; display:flex; align-items:center; justify-content:center; gap:12px; width:100%; min-height:52px; padding:0 18px; border-radius:12px; font:inherit; font-size:15.5px; font-weight:700; text-decoration:none; cursor:pointer; border:1px solid transparent; transition:filter .16s var(--ease), box-shadow .16s var(--ease), transform .16s var(--ease); -webkit-tap-highlight-color:transparent; }
.oauth-btn svg{ width:22px; height:22px; flex:none; }
.oauth-btn bdi{ unicode-bidi:isolate; }
.oauth-google{ background:#fff; color:#1f1f1f; border-color:#dadce0; }
.oauth-google:hover{ box-shadow:0 1px 3px rgba(60,64,67,.30); }
.oauth-discord{ background:#4752c4; color:#fff; }
.oauth-discord:hover{ filter:brightness(1.08); }
.oauth-btn:active{ transform:scale(.985); }
.oauth-btn:focus-visible, .auth-btn:focus-visible, .pw-eye-btn:focus-visible, .auth-links button:focus-visible, .auth-back:focus-visible{ outline:3px solid var(--accent); outline-offset:3px; }
.oauth-btn[aria-busy="true"]{ pointer-events:none; opacity:.82; }
.oauth-btn[aria-busy="true"]::after{ content:""; width:16px; height:16px; margin-inline-start:4px; border-radius:50%; border:2px solid currentColor; border-top-color:transparent; animation:oauthSpin .7s linear infinite; }
@keyframes oauthSpin{ to{ transform:rotate(360deg); } }
.oauth-none{ background:var(--input-bg); border-radius:12px; padding:14px 16px; font-size:13.5px; line-height:1.9; color:var(--text-1); text-align:center; }
.auth-or{ display:flex; align-items:center; gap:12px; margin:18px 0 16px; color:var(--text-2); font-size:13px; }
.auth-or::before, .auth-or::after{ content:""; flex:1; height:1px; background:color-mix(in srgb, var(--text-2) 28%, transparent); }
.auth-note{ font-size:12.5px; line-height:1.9; color:var(--text-2); text-align:center; margin:14px 0 0; }
.auth-note b{ color:var(--text-1); font-weight:700; }
.steps{ list-style:none; display:flex; align-items:center; justify-content:center; gap:10px; margin:0 0 22px; padding:0; }
.steps li{ display:flex; align-items:center; gap:8px; font-size:13px; font-weight:600; color:var(--text-2); }
.steps .dot{ width:26px; height:26px; border-radius:50%; display:inline-flex; align-items:center; justify-content:center; font-size:13px; font-weight:800; border:2px solid color-mix(in srgb, var(--text-2) 45%, transparent); color:var(--text-2); }
.steps .dot svg{ width:14px; height:14px; }
.steps li.active{ color:var(--text-1); }
.steps li.active .dot{ background:color-mix(in srgb, var(--accent) 66%, #000); border-color:transparent; color:#fff; }
.steps li.done .dot{ background:color-mix(in srgb, #1a7f4b 100%, transparent); border-color:transparent; color:#fff; }
.steps li.done{ color:var(--text-1); }
.steps .bar{ width:34px; height:2px; background:color-mix(in srgb, var(--text-2) 35%, transparent); border-radius:2px; }
.steps .bar.done{ background:#1a7f4b; }
.linked-card{ display:flex; align-items:center; gap:12px; padding:12px 14px; border-radius:14px; background:color-mix(in srgb, #1a7f4b 9%, var(--bg-panel)); border:1px solid color-mix(in srgb, #1a7f4b 40%, transparent); margin:0 0 18px; }
.linked-card .lc-ic{ width:40px; height:40px; border-radius:50%; background:#fff; display:flex; align-items:center; justify-content:center; flex:none; border:1px solid #dadce0; }
.linked-card .lc-ic.dc{ background:#4752c4; border-color:transparent; color:#fff; }
.linked-card .lc-ic svg{ width:22px; height:22px; }
.linked-card .lc-tx{ flex:1; min-width:0; }
.linked-card .lc-tx b{ display:flex; align-items:center; gap:6px; font-size:14px; color:var(--text-1); }
.linked-card .lc-tx b svg{ width:16px; height:16px; color:#1a7f4b; flex:none; }
.linked-card .lc-tx span{ display:block; font-size:12.5px; color:var(--text-2); direction:ltr; text-align:right; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.auth-field > label{ display:block; font-size:13px; font-weight:700; color:var(--text-1); margin:0 2px 6px; }
.auth-field .hint, .field-msg{ font-size:12.5px; line-height:1.7; margin:6px 2px 0; color:var(--text-2); min-height:1.2em; }
.field-msg.ok{ color:#14683d; } .field-msg.err{ color:#b3261e; }
html body[data-mode="dark"] .field-msg.ok{ color:#5fd28f; } html body[data-mode="dark"] .field-msg.err{ color:#ff8a80; }
.auth-field input[aria-invalid="true"]{ border-color:#b3261e !important; box-shadow:0 0 0 1px #b3261e !important; }
.id-wrap{ position:relative; }
.id-wrap input{ padding-inline-start:38px !important; }
.id-wrap .at{ position:absolute; top:50%; inset-inline-start:15px; transform:translateY(-50%); color:var(--text-2); font-weight:700; pointer-events:none; direction:ltr; }
.pw-eye-btn{ position:absolute; top:50%; inset-inline-end:8px; transform:translateY(-50%); width:40px; height:40px; border-radius:50%; display:flex; align-items:center; justify-content:center; color:var(--text-2); background:none; border:0; cursor:pointer; }
.pw-eye-btn svg{ width:20px; height:20px; }
.pw-field input{ padding-inline-end:48px !important; }
.meter{ display:flex; gap:5px; margin:8px 2px 0; }
.meter i{ flex:1; height:4px; border-radius:4px; background:color-mix(in srgb, var(--text-2) 28%, transparent); transition:background .2s var(--ease); }
.meter[data-lv="1"] i:nth-child(1){ background:#b3261e; }
.meter[data-lv="2"] i:nth-child(-n+2){ background:#b86e00; }
.meter[data-lv="3"] i{ background:#1a7f4b; }
.auth-field details{ margin-top:6px; }
.legacy{ margin-top:18px; border-top:1px solid color-mix(in srgb, var(--text-2) 22%, transparent); padding-top:14px; }
.legacy summary{ cursor:pointer; font-size:13px; color:var(--text-2); text-align:center; list-style:none; padding:6px; border-radius:8px; }
.legacy summary:focus-visible{ outline:3px solid var(--accent); outline-offset:2px; }
.is-setup .auth-tabs{ display:none !important; }
.auth-back{ display:block; text-align:center; margin-top:16px; font-size:13.5px; font-weight:600; color:var(--auth-link,#0f6fa3); cursor:pointer; background:none; border:0; width:100%; padding:8px; }
@media (prefers-reduced-motion: reduce){ .oauth-btn, .meter i{ transition:none; } .oauth-btn[aria-busy="true"]::after{ animation-duration:2s; } }
</style>
</head>
<body data-accent="<?php echo $accent; ?>" data-mode="<?php echo $mode; ?>" dir="rtl">
<?php
$ICON_G = '<svg viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>';
$ICON_D = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M20.317 4.3698a19.7913 19.7913 0 00-4.8851-1.5152.0741.0741 0 00-.0785.0371c-.211.3753-.4447.8648-.6083 1.2495-1.8447-.2762-3.68-.2762-5.4868 0-.1636-.3933-.4058-.8742-.6177-1.2495a.077.077 0 00-.0785-.037 19.7363 19.7363 0 00-4.8852 1.515.0699.0699 0 00-.0321.0277C.5334 9.0458-.319 13.5799.0992 18.0578a.0824.0824 0 00.0312.0561c2.0528 1.5076 4.0413 2.4228 5.9929 3.0294a.0777.0777 0 00.0842-.0276c.4616-.6304.8731-1.2952 1.226-1.9942a.076.076 0 00-.0416-.1057c-.6528-.2476-1.2743-.5495-1.8722-.8923a.077.077 0 01-.0076-.1277c.1258-.0943.2517-.1923.3718-.2914a.0743.0743 0 01.0776-.0105c3.9278 1.7933 8.18 1.7933 12.0614 0a.0739.0739 0 01.0785.0095c.1202.099.246.1981.3728.2924a.077.077 0 01-.0066.1276 12.2986 12.2986 0 01-1.873.8914.0766.0766 0 00-.0407.1067c.3604.698.7719 1.3628 1.225 1.9932a.076.076 0 00.0842.0286c1.961-.6067 3.9495-1.5219 6.0023-3.0294a.077.077 0 00.0313-.0552c.5004-5.177-.8382-9.6739-3.5485-13.6604a.061.061 0 00-.0312-.0286zM8.02 15.3312c-1.1825 0-2.1569-1.0857-2.1569-2.419 0-1.3332.9555-2.4189 2.157-2.4189 1.2108 0 2.1757 1.0952 2.1568 2.419 0 1.3332-.9555 2.4189-2.1569 2.4189zm7.9748 0c-1.1825 0-2.1569-1.0857-2.1569-2.419 0-1.3332.9554-2.4189 2.1569-2.4189 1.2108 0 2.1757 1.0952 2.1568 2.419 0 1.3332-.946 2.4189-2.1568 2.4189Z"/></svg>';
$ICONS = ['google' => $ICON_G, 'discord' => $ICON_D];
$ICON_CHECK = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>';
$ICON_EYE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
function oauth_buttons_html(string $intent, array $providers, array $icons): string {
    if (!$providers) return '<div class="oauth-none" role="note">ورود و ثبت‌نام هنوز فعال نشده است: مدیر سایت باید اتصال Google یا Discord را در پنل مدیریت تنظیم کند.</div>';
    $o = '<div class="oauth-list">';
    foreach ($providers as $p) {
        $label = oauth_provider_meta($p)['label'];
        $o .= '<a class="oauth-btn oauth-' . $p . '" data-provider="' . $p . '" href="oauth.php?action=start&amp;provider=' . $p . '&amp;intent=' . $intent . '">' . $icons[$p] . '<span>ادامه با <bdi>' . $label . '</bdi></span></a>';
    }
    return $o . '</div>';
}
?>

<div class="auth-wrap">
  <section class="auth-hero" aria-hidden="true"></section>
  <div class="auth-card <?php echo $pendingInfo ? 'is-setup' : ''; ?>" role="main" id="authCard">
    <div class="auth-logo"><img src="assets/logo/logo-256.png" width="120" height="120" alt="Unique Chat" decoding="async">
    </div>

    <div class="auth-tabs" id="authTabs" role="tablist">
      <button class="auth-tab-btn active" data-tab="login" role="tab" aria-selected="true">ورود</button>
      <button class="auth-tab-btn" data-tab="register" role="tab" aria-selected="false">ثبت‌نام</button>
    </div>

    <div class="auth-err" id="authErr" role="alert" aria-live="assertive"></div>

    <div class="auth-step active" id="stepLogin">
      <h1 class="auth-title"><?php echo h(setting('login_title', 'ورود به حساب')); ?></h1>
      <p class="auth-sub">با حساب متصل‌شده وارد شوید، یا آیدی و رمز عبور خود را بزنید</p>
      <?php echo oauth_buttons_html('login', $providers, $ICONS); ?>
      <div class="auth-or" role="separator"><span>یا با آیدی و رمز عبور</span></div>
      <div class="auth-field">
        <label for="loginUsername">آیدی</label>
        <input type="text" id="loginUsername" placeholder="مثال: unique_user" dir="ltr" maxlength="21" autocomplete="username" autocapitalize="off" spellcheck="false">
      </div>
      <div class="auth-field pw-field">
        <label for="loginPassword">رمز عبور</label>
        <div style="position:relative">
          <input type="password" id="loginPassword" placeholder="رمز عبور" dir="ltr" autocomplete="current-password">
          <button type="button" class="pw-eye-btn" data-target="loginPassword" aria-label="نمایش رمز عبور" aria-pressed="false"><?php echo $ICON_EYE; ?></button>
        </div>
      </div>
      <button class="auth-btn" id="loginBtn">ورود</button>
      <div class="auth-links">
        <button type="button" id="goForgot">رمز عبور را فراموش کرده‌اید؟</button>
        <button type="button" id="goRegisterFromLogin">ساخت حساب جدید</button>
      </div>
    </div>

    <div class="auth-step" id="stepRegister">
      <h1 class="auth-title"><?php echo h(setting('register_title', 'ساخت حساب کاربری')); ?></h1>
      <p class="auth-sub">برای ساخت حساب فقط کافی است حساب Google یا Discord خود را متصل کنید. شماره موبایل لازم نیست.</p>
      <ol class="steps" aria-label="مراحل ثبت‌نام">
        <li class="active" aria-current="step"><span class="dot">۱</span><span>اتصال حساب</span></li>
        <li class="bar" aria-hidden="true"></li>
        <li><span class="dot">۲</span><span>آیدی و رمز</span></li>
      </ol>
      <?php echo oauth_buttons_html('register', $providers, $ICONS); ?>
      <p class="auth-note">فقط <b>نام، ایمیل و شناسهٔ حساب</b> شما خوانده می‌شود. چیزی از طرف شما منتشر نمی‌شود و رمز Google/Discord شما هرگز به ما نمی‌رسد.</p>
      <div class="auth-links" style="justify-content:center">
        <button type="button" id="goLoginFromRegister">قبلاً حساب دارید؟ وارد شوید</button>
      </div>
    </div>

    <div class="auth-step" id="stepSetup">
      <h1 class="auth-title">آیدی و رمز عبور را تعیین کنید</h1>
      <p class="auth-sub">حساب شما متصل شد. حالا برای خودتان یک آیدی و رمز بگذارید.</p>
      <ol class="steps" aria-label="مراحل ثبت‌نام">
        <li class="done"><span class="dot"><?php echo $ICON_CHECK; ?></span><span>اتصال حساب</span></li>
        <li class="bar done" aria-hidden="true"></li>
        <li class="active" aria-current="step"><span class="dot">۲</span><span>آیدی و رمز</span></li>
      </ol>
      <div class="linked-card" id="linkedCard" role="status">
        <div class="lc-ic" id="lcIcon"></div>
        <div class="lc-tx"><b><?php echo $ICON_CHECK; ?><span id="lcTitle" style="display:inline;direction:rtl"></span></b><span id="lcEmail"></span></div>
      </div>
      <form id="setupForm" novalidate autocomplete="on">
        <div class="auth-field">
          <label for="setName">نام نمایشی</label>
          <input type="text" id="setName" maxlength="60" autocomplete="name" aria-describedby="nameMsg">
          <div class="field-msg" id="nameMsg"></div>
        </div>
        <div class="auth-field">
          <label for="setUsername">آیدی</label>
          <div class="id-wrap"><span class="at" aria-hidden="true">@</span>
            <input type="text" id="setUsername" dir="ltr" maxlength="20" placeholder="unique_user" autocomplete="username" autocapitalize="off" autocorrect="off" spellcheck="false" aria-describedby="usernameMsg" style="text-align:left">
          </div>
          <div class="field-msg" id="usernameMsg" aria-live="polite">۳ تا ۲۰ حرف/عدد انگلیسی یا زیرخط؛ با حرف شروع شود. بعداً هم می‌توانید عوضش کنید.</div>
        </div>
        <div class="auth-field pw-field">
          <label for="setPassword">رمز عبور</label>
          <div style="position:relative">
            <input type="password" id="setPassword" dir="ltr" autocomplete="new-password" aria-describedby="pwMsg">
            <button type="button" class="pw-eye-btn" data-target="setPassword" aria-label="نمایش رمز عبور" aria-pressed="false"><?php echo $ICON_EYE; ?></button>
          </div>
          <div class="meter" id="pwMeter" data-lv="0" aria-hidden="true"><i></i><i></i><i></i></div>
          <div class="field-msg" id="pwMsg" aria-live="polite">حداقل ۸ کاراکتر؛ ترکیب حروف و عدد امن‌تر است.</div>
        </div>
        <div class="auth-field pw-field">
          <label for="setPassword2">تکرار رمز عبور</label>
          <div style="position:relative">
            <input type="password" id="setPassword2" dir="ltr" autocomplete="new-password" aria-describedby="pw2Msg">
            <button type="button" class="pw-eye-btn" data-target="setPassword2" aria-label="نمایش تکرار رمز عبور" aria-pressed="false"><?php echo $ICON_EYE; ?></button>
          </div>
          <div class="field-msg" id="pw2Msg" aria-live="polite"></div>
        </div>
        <button class="auth-btn" id="setupBtn" type="submit">ساخت حساب و ورود</button>
      </form>
      <p class="auth-note">از این به بعد هم با <b>آیدی و رمز</b> و هم با دکمهٔ <b id="lcProv"></b> می‌توانید وارد شوید.</p>
      <button type="button" class="auth-back" id="setupCancel">لغو و اتصال حساب دیگر</button>
    </div>

    <div class="auth-step" id="stepLogin2fa">
      <h1 class="auth-title">تایید دو مرحله‌ای</h1>
      <p class="auth-sub" id="login2faSubtitle"></p>
      <div class="auth-field">
        <input type="text" id="login2faInput" placeholder="• • • • • •" dir="ltr" maxlength="6" inputmode="numeric" aria-label="کد تایید" autocomplete="one-time-code">
      </div>
      <button class="auth-btn" id="login2faVerifyBtn">تایید و ورود</button>
      <div class="auth-resend" id="login2faResendWrap">ارسال مجدد کد تا <span id="login2faResendTimer">۰۰:۶۰</span></div>
      <a class="auth-back" id="login2faBack" href="#">بازگشت به صفحه ورود</a>
    </div>

    <div class="auth-step" id="stepForgot">
      <h1 class="auth-title">بازیابی دسترسی</h1>
      <p class="auth-sub">رمز را فراموش کرده‌اید؟ با همان حساب Google یا Discord که متصل کرده‌اید وارد شوید، سپس از «تنظیمات ← رمز عبور» رمز جدید بگذارید.</p>
      <?php echo oauth_buttons_html('login', $providers, $ICONS); ?>
      <?php if ($smsEnabled): ?>
      <details class="legacy">
        <summary>حساب قدیمی با شماره موبایل دارید؟</summary>
        <div class="auth-field" style="margin-top:12px">
          <label for="forgotUsername">آیدی</label>
          <input type="text" id="forgotUsername" dir="ltr" maxlength="20" autocomplete="username">
        </div>
        <button class="auth-btn" id="forgotStartBtn" type="button">ارسال کد پیامکی</button>
      </details>
      <?php endif; ?>
      <div class="auth-links" style="justify-content:center">
        <button type="button" id="backToLoginFromForgot">بازگشت به ورود</button>
      </div>
    </div>

    <div class="auth-step" id="stepForgotOtp">
      <h1 class="auth-title"><?php echo h(setting('otp_title', 'کد تایید را وارد کنید')); ?></h1>
      <p class="auth-sub" id="forgotOtpSubtitle"></p>
      <div class="auth-field">
        <input type="text" id="forgotOtpInput" placeholder="• • • • • •" dir="ltr" maxlength="6" inputmode="numeric" aria-label="کد تایید" autocomplete="one-time-code">
      </div>
      <button class="auth-btn" id="forgotVerifyBtn">تایید کد</button>
      <div class="auth-resend" id="forgotResendWrap">ارسال مجدد کد تا <span id="forgotResendTimer">۰۰:۶۰</span></div>
    </div>

    <div class="auth-step" id="stepResetPassword">
      <h1 class="auth-title">تعیین رمز عبور جدید</h1>
      <p class="auth-sub">یک رمز عبور جدید برای حساب خود انتخاب کنید</p>
      <div class="auth-field pw-field"><div style="position:relative">
        <input type="password" id="newPassword" placeholder="رمز عبور جدید (حداقل ۶ کاراکتر)" dir="ltr" autocomplete="new-password" aria-label="رمز عبور جدید">
        <button type="button" class="pw-eye-btn" data-target="newPassword" aria-label="نمایش رمز عبور" aria-pressed="false"><?php echo $ICON_EYE; ?></button>
      </div></div>
      <div class="auth-field pw-field"><div style="position:relative">
        <input type="password" id="newPassword2" placeholder="تکرار رمز عبور جدید" dir="ltr" autocomplete="new-password" aria-label="تکرار رمز عبور جدید">
        <button type="button" class="pw-eye-btn" data-target="newPassword2" aria-label="نمایش تکرار رمز عبور" aria-pressed="false"><?php echo $ICON_EYE; ?></button>
      </div></div>
      <button class="auth-btn" id="resetPasswordBtn">تغییر رمز عبور</button>
    </div>

    <div class="auth-foot"><?php echo h(setting('footer_note', 'ساخته‌شده با ❤️')); ?></div>
    <div class="auth-ver"><?php echo h(APP_NAME . ' v' . APP_VERSION); ?> · <a href="<?php echo h(APP_REPO); ?>" target="_blank" rel="noopener noreferrer">GitHub</a></div>
  </div>
</div>

<script>
(function(){
"use strict";
const csrf = document.querySelector('meta[name="csrf"]').content;
const PENDING = <?php echo json_encode($pendingInfo, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const OAUTH_ERR = <?php echo json_encode($oauthErr, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const PROV_ICON = <?php echo json_encode($ICONS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const $ = (s) => document.querySelector(s);
let resendInterval = null;

function showErr(msg){ const el=$('#authErr'); el.textContent=msg; el.style.display='block'; }
function clearErr(){ $('#authErr').style.display='none'; }
function goStep(id){
  document.querySelectorAll('.auth-step').forEach(s => s.classList.remove('active'));
  $('#'+id).classList.add('active');
  $('#authCard').classList.toggle('is-setup', id === 'stepSetup');
  clearErr();
}
async function post(action, data){
  const fd = new FormData(); fd.append('csrf', csrf);
  for(const k in data) fd.append(k, data[k]);
  const res = await fetch('auth.php?action=' + action, { method:'POST', body: fd });
  return res.json();
}
function setBtnLoading(btn, loading, textDefault){ btn.disabled = loading; btn.textContent = loading ? 'لطفاً صبر کنید…' : textDefault; }
function startResendCountdown(seconds, timerElId, wrapElId, onResend){
  clearInterval(resendInterval);
  const wrap = $('#' + wrapElId); let remain = seconds;
  const render = () => {
    if(remain <= 0){ wrap.innerHTML = '<button type="button">ارسال مجدد کد</button>'; wrap.querySelector('button').addEventListener('click', onResend); clearInterval(resendInterval); return; }
    const m = String(Math.floor(remain/60)).padStart(2,'0'), s = String(remain%60).padStart(2,'0');
    wrap.innerHTML = 'ارسال مجدد کد تا <span>' + m + ':' + s + '</span>'; remain--;
  };
  render(); resendInterval = setInterval(render, 1000);
}

function switchTab(tab){
  document.querySelectorAll('.auth-tab-btn').forEach(b=>{ const on=b.dataset.tab===tab; b.classList.toggle('active', on); b.setAttribute('aria-selected', on?'true':'false'); });
  goStep(tab === 'login' ? 'stepLogin' : 'stepRegister');
}
document.querySelectorAll('.auth-tab-btn').forEach(btn=> btn.addEventListener('click', ()=> switchTab(btn.dataset.tab)));
$('#goRegisterFromLogin').addEventListener('click', ()=> switchTab('register'));
$('#goLoginFromRegister').addEventListener('click', ()=> switchTab('login'));

document.querySelectorAll('.pw-eye-btn').forEach(b=>{
  b.addEventListener('click', ()=>{
    const input = document.getElementById(b.dataset.target);
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    b.setAttribute('aria-pressed', show ? 'true' : 'false');
    b.setAttribute('aria-label', (show ? 'پنهان کردن ' : 'نمایش ') + (b.dataset.target === 'setPassword2' ? 'تکرار ' : '') + 'رمز عبور');
  });
});

document.querySelectorAll('.oauth-btn[href]').forEach(a=> a.addEventListener('click', ()=>{
  document.querySelectorAll('.oauth-btn[href]').forEach(x=> x.setAttribute('aria-busy','true'));
}));
window.addEventListener('pageshow', (e)=>{ if(e.persisted) document.querySelectorAll('.oauth-btn').forEach(x=> x.removeAttribute('aria-busy')); });

async function login(){
  const username = $('#loginUsername').value.trim();
  const password = $('#loginPassword').value;
  if(!username || !password){ showErr('آیدی و رمز عبور را وارد کنید'); return; }
  const btn = $('#loginBtn'); setBtnLoading(btn, true, 'ورود'); clearErr();
  try{
    const r = await post('login', { username, password });
    setBtnLoading(btn, false, 'ورود');
    if(!r.ok){ showErr(r.message || 'خطایی رخ داد'); return; }
    if(r.requires_2fa){
      $('#login2faSubtitle').textContent = 'کد ارسال‌شده به شماره ' + (r.phone_masked || '') + ' را وارد کنید';
      $('#login2faInput').value = '';
      if(r.test_mode && r.debug_code){ showErr('حالت آزمایشی فعال است — کد شما: ' + r.debug_code); }
      goStep('stepLogin2fa');
      if(!r.test_mode || !r.debug_code) clearErr();
      startResendCountdown(r.ttl || 120, 'login2faResendTimer', 'login2faResendWrap', ()=>login2faResend(username, password));
      $('#login2faInput').focus(); return;
    }
    window.location.href = r.redirect || 'index.php';
  } catch(e){ setBtnLoading(btn, false, 'ورود'); showErr('ارتباط با سرور برقرار نشد'); }
}
$('#loginBtn').addEventListener('click', login);
$('#loginPassword').addEventListener('keydown', (e)=>{ if(e.key==='Enter') login(); });

async function login2faResend(username, password){
  clearErr(); const r = await post('login', { username, password });
  if(!r.ok){ showErr(r.message || 'خطایی رخ داد'); return; }
  if(r.test_mode && r.debug_code){ showErr('حالت آزمایشی فعال است — کد شما: ' + r.debug_code); }
}
async function login2faVerify(){
  const code = $('#login2faInput').value.trim();
  if(!code){ showErr('کد را وارد کنید'); return; }
  const btn = $('#login2faVerifyBtn'); setBtnLoading(btn, true, 'تایید و ورود'); clearErr();
  try{
    const r = await post('login_verify_2fa', { code });
    setBtnLoading(btn, false, 'تایید و ورود');
    if(!r.ok){ showErr(r.message || 'کد اشتباه است'); return; }
    window.location.href = r.redirect || 'index.php';
  } catch(e){ setBtnLoading(btn, false, 'تایید و ورود'); showErr('ارتباط با سرور برقرار نشد'); }
}
$('#login2faVerifyBtn').addEventListener('click', login2faVerify);
$('#login2faInput').addEventListener('keydown', (e)=>{ if(e.key==='Enter') login2faVerify(); });
$('#login2faBack').addEventListener('click', (e)=>{ e.preventDefault(); goStep('stepLogin'); });

const F = {
  name: $('#setName'), user: $('#setUsername'), pw: $('#setPassword'), pw2: $('#setPassword2'),
  nameMsg: $('#nameMsg'), userMsg: $('#usernameMsg'), pwMsg: $('#pwMsg'), pw2Msg: $('#pw2Msg'), meter: $('#pwMeter')
};
const ID_HINT = F.userMsg.textContent, PW_HINT = F.pwMsg.textContent;
function fieldState(input, msgEl, kind, text){
  msgEl.className = 'field-msg' + (kind ? ' ' + kind : '');
  msgEl.textContent = text;
  if(kind === 'err') input.setAttribute('aria-invalid','true'); else input.removeAttribute('aria-invalid');
}
function fillSetup(p){
  $('#lcTitle').textContent = 'حساب ' + p.label + ' متصل شد';
  $('#lcEmail').textContent = p.email || p.name || '';
  const ic = $('#lcIcon'); ic.className = 'lc-ic' + (p.provider === 'discord' ? ' dc' : ''); ic.innerHTML = PROV_ICON[p.provider] || '';
  $('#lcProv').textContent = p.label;
  F.name.value = p.name || '';
}
const idRe = /^[a-z][a-z0-9_]{2,19}$/;
let idTimer = null, idCtl = null, idOk = false, idChecked = '';
function checkUsername(){
  clearTimeout(idTimer); idOk = false;
  const v = F.user.value.trim().toLowerCase();
  if(F.user.value !== v) F.user.value = v;
  if(!v){ fieldState(F.user, F.userMsg, '', ID_HINT); return; }
  if(!/^[a-z]/.test(v)){ fieldState(F.user, F.userMsg, 'err', 'آیدی باید با حرف انگلیسی شروع شود.'); return; }
  if(/[^a-z0-9_]/.test(v)){ fieldState(F.user, F.userMsg, 'err', 'فقط حرف انگلیسی، عدد و زیرخط مجاز است.'); return; }
  if(v.length < 3){ fieldState(F.user, F.userMsg, '', 'حداقل ۳ کاراکتر.'); return; }
  if(!idRe.test(v)){ fieldState(F.user, F.userMsg, 'err', 'آیدی حداکثر ۲۰ کاراکتر است.'); return; }
  fieldState(F.user, F.userMsg, '', 'در حال بررسی…');
  idTimer = setTimeout(async ()=>{
    if(idCtl) idCtl.abort(); idCtl = new AbortController();
    try{
      const fd = new FormData(); fd.append('csrf', csrf); fd.append('username', v);
      const res = await fetch('auth.php?action=oauth_check_username', { method:'POST', body: fd, signal: idCtl.signal });
      const r = await res.json();
      if(F.user.value !== v) return;
      if(r.error === 'session_expired'){ sessionExpired(r.message); return; }
      if(!r.ok){ fieldState(F.user, F.userMsg, 'err', r.message || 'بررسی انجام نشد'); return; }
      idOk = !!r.available; idChecked = v;
      fieldState(F.user, F.userMsg, r.available ? 'ok' : 'err', (r.available ? '✓ ' : '') + r.message);
    }catch(e){ if(e.name !== 'AbortError') fieldState(F.user, F.userMsg, '', 'بررسی آنلاین انجام نشد؛ هنگام ساخت حساب دوباره بررسی می‌شود.'); }
  }, 420);
}
F.user.addEventListener('input', checkUsername);

function pwLevel(p){
  let sc = 0;
  if(p.length >= 8) sc++;
  if(p.length >= 12 || (/[a-z]/.test(p) && /[A-Z]/.test(p))) sc++;
  if(/\d/.test(p) && /[^\d]/.test(p) && (/[^A-Za-z0-9]/.test(p) || p.length >= 10)) sc++;
  return p.length < 8 ? Math.min(sc,1) : Math.max(1, sc);
}
function checkPw(){
  const p = F.pw.value;
  if(!p){ F.meter.dataset.lv = '0'; fieldState(F.pw, F.pwMsg, '', PW_HINT); }
  else {
    const lv = pwLevel(p); F.meter.dataset.lv = String(lv);
    if(p.length < 8) fieldState(F.pw, F.pwMsg, 'err', 'رمز عبور خیلی کوتاه است (حداقل ۸ کاراکتر).');
    else fieldState(F.pw, F.pwMsg, '', ['', 'قدرت رمز: ضعیف', 'قدرت رمز: متوسط', 'قدرت رمز: قوی'][lv]);
  }
  checkPw2();
}
function checkPw2(){
  if(!F.pw2.value){ fieldState(F.pw2, F.pw2Msg, '', ''); return; }
  if(F.pw.value === F.pw2.value) fieldState(F.pw2, F.pw2Msg, 'ok', '✓ رمزها یکسان است.');
  else fieldState(F.pw2, F.pw2Msg, 'err', 'رمز عبور و تکرار آن یکسان نیستند.');
}
F.pw.addEventListener('input', checkPw); F.pw2.addEventListener('input', checkPw2);

function sessionExpired(msg){
  PENDING_ACTIVE = false;
  switchTab('register');
  showErr(msg || 'زمان تکمیل ثبت‌نام تمام شد؛ حساب را دوباره متصل کنید.');
}
let PENDING_ACTIVE = !!PENDING;
async function setupSubmit(e){
  if(e) e.preventDefault();
  const full_name = F.name.value.trim(), username = F.user.value.trim().toLowerCase(), password = F.pw.value, password2 = F.pw2.value;
  clearErr();
  let bad = null;
  fieldState(F.name, F.nameMsg, '', '');
  if(full_name.length < 2){ fieldState(F.name, F.nameMsg, 'err', 'نام را وارد کنید (حداقل ۲ حرف).'); bad = bad || F.name; }
  if(!idRe.test(username)){ fieldState(F.user, F.userMsg, 'err', 'آیدی معتبر نیست: با حرف شروع شود و ۳ تا ۲۰ حرف/عدد/زیرخط باشد.'); bad = bad || F.user; }
  else if(idChecked === username && !idOk){ bad = bad || F.user; }
  if(password.length < 8){ fieldState(F.pw, F.pwMsg, 'err', 'رمز عبور باید حداقل ۸ کاراکتر باشد.'); bad = bad || F.pw; }
  else if(/^\d+$/.test(password)){ fieldState(F.pw, F.pwMsg, 'err', 'رمز عبور نباید فقط عدد باشد.'); bad = bad || F.pw; }
  if(password !== password2){ fieldState(F.pw2, F.pw2Msg, 'err', 'رمز عبور و تکرار آن یکسان نیستند.'); bad = bad || F.pw2; }
  if(bad){ bad.focus(); return; }
  const btn = $('#setupBtn'); setBtnLoading(btn, true, 'ساخت حساب و ورود');
  try{
    const r = await post('oauth_complete', { full_name, username, password, password2 });
    setBtnLoading(btn, false, 'ساخت حساب و ورود');
    if(r.ok){ window.location.href = r.redirect || 'index.php'; return; }
    if(r.error === 'session_expired' || r.error === 'exists'){ sessionExpired(r.message); return; }
    const map = { full_name:[F.name,F.nameMsg], username:[F.user,F.userMsg], password:[F.pw,F.pwMsg], password2:[F.pw2,F.pw2Msg] };
    const t = map[r.field];
    if(t){ fieldState(t[0], t[1], 'err', r.message || 'خطا'); t[0].focus(); } else showErr(r.message || 'خطایی رخ داد');
  }catch(err){ setBtnLoading(btn, false, 'ساخت حساب و ورود'); showErr('ارتباط با سرور برقرار نشد'); }
}
$('#setupForm').addEventListener('submit', setupSubmit);
$('#setupCancel').addEventListener('click', async ()=>{
  try{ await post('oauth_cancel', {}); }catch(e){}
  PENDING_ACTIVE = false; history.replaceState(null, '', 'auth.php'); switchTab('register');
});

$('#goForgot').addEventListener('click', ()=> goStep('stepForgot'));
$('#backToLoginFromForgot').addEventListener('click', ()=> switchTab('login'));
async function forgotStart(){
  const el = $('#forgotUsername'); if(!el) return;
  const username = el.value.trim();
  if(!username){ showErr('آیدی را وارد کنید'); return; }
  const btn = $('#forgotStartBtn'); setBtnLoading(btn, true, 'ارسال کد پیامکی'); clearErr();
  try{
    const r = await post('forgot_start', { username });
    setBtnLoading(btn, false, 'ارسال کد پیامکی');
    if(!r.ok){ showErr(r.message || 'خطایی رخ داد'); return; }
    if(!r.sms_enabled){ showErr(r.message || 'ارسال پیامک فعال نیست.'); return; }
    $('#forgotOtpSubtitle').textContent = 'کد ارسال‌شده به شماره ' + (r.phone_masked || '') + ' را وارد کنید';
    $('#forgotOtpInput').value = '';
    if(r.test_mode && r.debug_code){ showErr('حالت آزمایشی فعال است — کد شما: ' + r.debug_code); }
    goStep('stepForgotOtp');
    if(!r.test_mode || !r.debug_code) clearErr();
    startResendCountdown(r.ttl || 120, 'forgotResendTimer', 'forgotResendWrap', forgotStart);
    $('#forgotOtpInput').focus();
  } catch(e){ setBtnLoading(btn, false, 'ارسال کد پیامکی'); showErr('ارتباط با سرور برقرار نشد'); }
}
async function forgotVerify(){
  const code = $('#forgotOtpInput').value.trim();
  if(code.length < 4){ showErr('کد را کامل وارد کنید'); return; }
  const btn = $('#forgotVerifyBtn'); setBtnLoading(btn, true, 'تایید کد'); clearErr();
  try{
    const r = await post('forgot_verify_otp', { code });
    setBtnLoading(btn, false, 'تایید کد');
    if(!r.ok){ showErr(r.message || 'کد صحیح نیست'); return; }
    goStep('stepResetPassword'); $('#newPassword').focus();
  } catch(e){ setBtnLoading(btn, false, 'تایید کد'); showErr('ارتباط با سرور برقرار نشد'); }
}
async function doResetPassword(){
  const password = $('#newPassword').value, password2 = $('#newPassword2').value;
  if(!password || !password2){ showErr('رمز عبور جدید را وارد کنید'); return; }
  const btn = $('#resetPasswordBtn'); setBtnLoading(btn, true, 'تغییر رمز عبور'); clearErr();
  try{
    const r = await post('reset_password', { password, password2 });
    setBtnLoading(btn, false, 'تغییر رمز عبور');
    if(!r.ok){ showErr(r.message || 'خطایی رخ داد'); return; }
    window.location.href = r.redirect || 'index.php';
  } catch(e){ setBtnLoading(btn, false, 'تغییر رمز عبور'); showErr('ارتباط با سرور برقرار نشد'); }
}
if($('#forgotStartBtn')){ $('#forgotStartBtn').addEventListener('click', forgotStart); $('#forgotUsername').addEventListener('keydown', (e)=>{ if(e.key==='Enter'){ e.preventDefault(); forgotStart(); } }); }
$('#forgotVerifyBtn').addEventListener('click', forgotVerify);
$('#forgotOtpInput').addEventListener('keydown', (e)=>{ if(e.key==='Enter') forgotVerify(); });
$('#resetPasswordBtn').addEventListener('click', doResetPassword);
$('#newPassword2').addEventListener('keydown', (e)=>{ if(e.key==='Enter') doResetPassword(); });

if(PENDING){ fillSetup(PENDING); goStep('stepSetup'); setTimeout(()=> F.user.focus(), 60); }
else if(new URLSearchParams(location.search).get('tab') === 'register'){ switchTab('register'); }
if(OAUTH_ERR){ showErr(OAUTH_ERR); history.replaceState(null, '', 'auth.php'); }
})();
</script>
<script><?= skin_js() ?></script>
<script>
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
</script>
</body>
</html>
