<?php
// =====================================================================
//  پنل مدیریت BMS — ورود امن
//  - رمز عبور به‌صورت هش (bcrypt) نگه‌داری می‌شود، نه متن ساده
//  - محافظت در برابر حدس رمز (قفل موقت بعد از چند تلاش ناموفق)
//  - توکن CSRF، کوکی نشست امن (HttpOnly / SameSite)، خروج خودکار بعد از بی‌فعالی
// =====================================================================

mysqli_report(MYSQLI_REPORT_OFF);

/* ---------------- تنظیمات امنیتی (مهم) ---------------- */
const ADMIN_USERNAME      = 'admin';      // نام کاربری مدیر (حتماً تغییر بدهید)
// هش رمز عبور: ابتدا خالی بگذارید، همین صفحه را باز کنید، در بخش «راه‌اندازی اولیه»
// رمز دلخواه را وارد کنید و هش ساخته‌شده را اینجا جایگزین کنید.
const ADMIN_PASSWORD_HASH = '$2y$12$DRpPaD04mdm/g7OPNfifTeIreqcNBh2/UeDnME/v/AiSI.P23q61K';const MAX_FAILED_ATTEMPTS = 5;            // تعداد تلاش ناموفق مجاز
const LOCKOUT_MINUTES     = 15;           // مدت قفل (دقیقه)
const IDLE_TIMEOUT        = 1800;         // خروج خودکار بعد از ۳۰ دقیقه بی‌فعالی
const ABSOLUTE_TIMEOUT    = 28800;        // حداکثر طول یک نشست: ۸ ساعت

/* ---------------- هدرهای امنیتی ---------------- */
header('Content-Type: text/html; charset=UTF-8');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/* ---------------- نشست امن ---------------- */
$is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
         || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$cookie_path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('BMSADMINSESS');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => $cookie_path,
    'secure'   => $is_https,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/* ---------------- اتصال به دیتابیس ---------------- */
$host     = 'sql205.infinityfree.com';
$username = 'if0_43136691';
$password = 'Ky2p65cI4K';
$dbname   = 'if0_43136691_bms_project';
$conn = new mysqli($host, $username, $password, $dbname);
if ($conn->connect_error) {
    error_log('Admin DB connection error: ' . $conn->connect_error);
    http_response_code(500);
    die('خطا در اتصال به پایگاه داده. لطفاً بعداً دوباره تلاش کنید.');
}
$conn->set_charset('utf8mb4');

// جدول ثبت تلاش‌های ناموفق ورود (خودکار ساخته می‌شود)
$conn->query("CREATE TABLE IF NOT EXISTS admin_login_attempts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip VARCHAR(45) NOT NULL,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ip_time (ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// رمز عبور: اگر از داخل پنل تغییر داده شده باشد، نسخهٔ ذخیره‌شده در دیتابیس اولویت دارد
$conn->query("CREATE TABLE IF NOT EXISTS admin_settings (
    skey VARCHAR(60) NOT NULL PRIMARY KEY, svalue TEXT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db_hash = '';
if ($r_ = $conn->query("SELECT svalue FROM admin_settings WHERE skey = 'password_hash' LIMIT 1")) {
    if ($row_ = $r_->fetch_assoc()) $db_hash = (string)$row_['svalue'];
}
$active_hash = ($db_hash !== '') ? $db_hash : ADMIN_PASSWORD_HASH;

// کتابخانهٔ پیامک (اگر در ریشهٔ سایت باشد) باید قبل از ساخت جدول‌ها در دسترس باشد
if (is_file(dirname(__DIR__) . '/sms_notify.php')) { require_once dirname(__DIR__) . '/sms_notify.php'; }

/* ---------------- توابع امنیتی ---------------- */
// توابع رشته‌ای مستقل از افزونهٔ mbstring (برای هاست‌هایی که آن را ندارند)
function s_len(string $s): int   { return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s); }
function s_cut(string $s, int $n): string { return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n); }
function s_lower(string $s): string { return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s); }
function client_ip(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}
function csrf_ok(): bool {
    return isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}
// ثانیه‌های باقی‌ماندهٔ قفل؛ اگر قفل نباشد ۰
function lock_remaining(mysqli $conn, string $ip): int {
    $win = (int)LOCKOUT_MINUTES;
    $st = $conn->prepare("SELECT COUNT(*), TIMESTAMPDIFF(SECOND, NOW(), MAX(attempted_at) + INTERVAL $win MINUTE)
                          FROM admin_login_attempts WHERE ip = ? AND attempted_at > (NOW() - INTERVAL $win MINUTE)");
    if (!$st) return 0;
    $st->bind_param('s', $ip);
    $st->execute();
    $st->bind_result($cnt, $wait);
    $st->fetch();
    $st->close();
    return ((int)$cnt >= MAX_FAILED_ATTEMPTS) ? max(1, (int)$wait) : 0;
}
function record_failure(mysqli $conn, string $ip): void {
    $st = $conn->prepare("INSERT INTO admin_login_attempts (ip) VALUES (?)");
    if ($st) { $st->bind_param('s', $ip); $st->execute(); $st->close(); }
    $conn->query("DELETE FROM admin_login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)");
}
function clear_failures(mysqli $conn, string $ip): void {
    $st = $conn->prepare("DELETE FROM admin_login_attempts WHERE ip = ?");
    if ($st) { $st->bind_param('s', $ip); $st->execute(); $st->close(); }
}
function end_session(string $notice = ''): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    session_start();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    if ($notice !== '') $_SESSION['notice'] = $notice;
}
function session_is_valid(): bool {
    if (empty($_SESSION['admin_auth'])) return false;
    $now = time();
    if ($now - (int)($_SESSION['admin_last'] ?? 0) > IDLE_TIMEOUT) return false;
    if ($now - (int)($_SESSION['admin_since'] ?? 0) > ABSOLUTE_TIMEOUT) return false;
    $ua = hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    if (!hash_equals((string)($_SESSION['admin_ua'] ?? ''), $ua)) return false;
    $_SESSION['admin_last'] = $now;
    return true;
}
function self_url(): string {
    return strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
}

$LOGO_URI = 'data:image/webp;base64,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';

/* ---------------- منطق ورود / خروج ---------------- */
$ip          = client_ip();
$auth_error  = '';
$new_hash    = '';
$setup_error = '';
$setup_mode  = ($active_hash === '');
$action      = (string)($_POST['action'] ?? '');

// خروج امن
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'logout' && csrf_ok()) {
    end_session('با موفقیت از پنل خارج شدید.');
    header('Location: ' . self_url());
    exit;
}

// بررسی نشست
$authed = !$setup_mode && session_is_valid();
if (!$authed && !empty($_SESSION['admin_auth'])) {
    end_session('نشست شما به‌دلیل بی‌فعالی منقضی شد. دوباره وارد شوید.');
}

// ورود
$lock_wait = $authed ? 0 : lock_remaining($conn, $ip);
if (!$authed && !$setup_mode && $_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'login') {
    if (!csrf_ok()) {
        $auth_error = 'درخواست نامعتبر بود. صفحه را تازه‌سازی کنید و دوباره تلاش کنید.';
    } elseif ($lock_wait > 0) {
        // در زمان قفل، حتی رمز درست هم بررسی نمی‌شود
    } else {
        $u = s_cut(trim((string)($_POST['username'] ?? '')), 100);
        $p = (string)($_POST['password'] ?? '');
        $bot = trim((string)($_POST['website'] ?? '')) !== '';   // فیلد تله برای ربات‌ها
        $user_ok = hash_equals(s_lower(ADMIN_USERNAME), s_lower($u));
        $pass_ok = strlen($p) <= 200 && password_verify($p, $active_hash);
        if (!$bot && $user_ok && $pass_ok) {
            session_regenerate_id(true);
            $_SESSION['admin_auth']  = true;
            $_SESSION['admin_since'] = time();
            $_SESSION['admin_last']  = time();
            $_SESSION['admin_ua']    = hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
            $_SESSION['csrf']        = bin2hex(random_bytes(32));
            clear_failures($conn, $ip);
            ensure_schema($conn);
            $_SESSION['schema_v'] = 4;
            db_exec($conn, "INSERT INTO admin_login_log (ip, user_agent) VALUES (?, ?)", 'ss', [$ip, s_cut((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 250)]);
            header('Location: ' . self_url());
            exit;
        }
        record_failure($conn, $ip);
        usleep(random_int(300000, 700000));
        $lock_wait = lock_remaining($conn, $ip);
        $auth_error = 'نام کاربری یا رمز عبور نادرست است.';
    }
}

// راه‌اندازی اولیه: ساخت هش رمز (فقط وقتی هنوز هش تنظیم نشده)
if ($setup_mode && $_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'make_hash') {
    $p1 = (string)($_POST['pw1'] ?? '');
    $p2 = (string)($_POST['pw2'] ?? '');
    if (!csrf_ok()) {
        $setup_error = 'درخواست نامعتبر بود. صفحه را تازه‌سازی کنید.';
    } elseif (s_len($p1) < 10) {
        $setup_error = 'رمز عبور باید حداقل ۱۰ کاراکتر باشد.';
    } elseif (!preg_match('/[A-Za-z]/', $p1) || !preg_match('/\d/', $p1)) {
        $setup_error = 'رمز عبور باید ترکیبی از حروف انگلیسی و عدد باشد.';
    } elseif ($p1 !== $p2) {
        $setup_error = 'تکرار رمز عبور با رمز اصلی یکسان نیست.';
    } elseif (strlen($p1) > 200) {
        $setup_error = 'رمز عبور بیش از حد طولانی است.';
    } else {
        $new_hash = password_hash($p1, PASSWORD_DEFAULT);
    }
}

$notice = '';
if (isset($_SESSION['notice'])) { $notice = (string)$_SESSION['notice']; unset($_SESSION['notice']); }
$csrf = (string)$_SESSION['csrf'];

// ---- اگر وارد نشده: صفحهٔ ورود را نشان بده و اجرا را متوقف کن ----
if (!$authed) {
    http_response_code($auth_error !== '' ? 401 : 200);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow, noarchive">
<meta name="theme-color" content="#0b0b0b">
<title><?php echo $setup_mode ? 'راه‌اندازی امنیت پنل' : 'ورود به پنل مدیریت'; ?> | EVAN</title>
<link href="https://cdn.jsdelivr.net/gh/rastinfar/vazirmatn-font@v33.003/Vazirmatn-font-face.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<style>
:root {
  --primary-yellow: #f59e0b;
  --amber-dark: #d97706;
  --bg: #0b0b0b;
  --card: rgba(22, 22, 22, .82);
  --border: #2a2a2a;
  --text-muted: #9ca3af;
  --green: #10b981;
  --red: #f87171;
}
* { box-sizing: border-box; }
html, body { height: 100%; }
body {
  margin: 0;
  min-height: 100vh; min-height: 100dvh;
  display: flex; align-items: center; justify-content: center;
  padding: 24px 16px calc(24px + env(safe-area-inset-bottom, 0px));
  font-family: 'Vazirmatn', sans-serif;
  color: #fff;
  background:
    radial-gradient(900px 520px at 85% -10%, rgba(245, 158, 11, .17), transparent 62%),
    radial-gradient(700px 460px at -5% 110%, rgba(245, 158, 11, .09), transparent 60%),
    var(--bg);
  overflow-x: hidden;
}
/* شبکهٔ محو پس‌زمینه */
body::before {
  content: ''; position: fixed; inset: 0; pointer-events: none;
  background-image:
    linear-gradient(rgba(255,255,255,.035) 1px, transparent 1px),
    linear-gradient(90deg, rgba(255,255,255,.035) 1px, transparent 1px);
  background-size: 44px 44px;
  -webkit-mask-image: radial-gradient(ellipse at 50% 40%, #000 0%, transparent 72%);
          mask-image: radial-gradient(ellipse at 50% 40%, #000 0%, transparent 72%);
}
.wrap { position: relative; width: 100%; max-width: 430px; }
.card {
  position: relative; overflow: hidden;
  padding: 36px 28px 26px;
  background: var(--card);
  -webkit-backdrop-filter: blur(18px); backdrop-filter: blur(18px);
  border: 1px solid rgba(245, 158, 11, .28);
  border-radius: 28px;
  box-shadow: 0 30px 80px rgba(0, 0, 0, .6), 0 0 60px rgba(245, 158, 11, .08);
  animation: rise .6s cubic-bezier(.22, 1, .36, 1) both;
}
.card::before {
  content: ''; position: absolute; top: 0; left: 12%; right: 12%; height: 2px;
  background: linear-gradient(90deg, transparent, var(--primary-yellow), transparent);
}
@keyframes rise { from { opacity: 0; transform: translateY(18px); } to { opacity: 1; transform: none; } }
.card.shake { animation: shake .45s ease; }
@keyframes shake { 20%, 60% { transform: translateX(-7px); } 40%, 80% { transform: translateX(7px); } }

.brand { text-align: center; margin-bottom: 24px; }
.logo {
  width: 88px; height: 88px; margin: 0 auto 16px; border-radius: 50%;
  background: #121212 url("<?php echo $LOGO_URI; ?>") center / cover no-repeat;
  box-shadow: 0 0 0 4px #1a1a1a, 0 0 0 5px rgba(255, 255, 255, .12), 0 12px 30px rgba(0, 0, 0, .6);
}
.brand h1 { margin: 0 0 6px; font-size: 22px; font-weight: 800; line-height: 1.5; }
.brand p { margin: 0; color: var(--text-muted); font-size: 13px; line-height: 1.9; }
.badge-secure {
  display: inline-flex; align-items: center; gap: 6px; margin-top: 12px; padding: 4px 12px;
  font-size: 11px; font-weight: 700; color: var(--green);
  background: rgba(16, 185, 129, .12); border: 1px solid rgba(16, 185, 129, .3); border-radius: 999px;
}
.badge-secure.warn { color: #fbbf24; background: rgba(245, 158, 11, .12); border-color: rgba(245, 158, 11, .4); }

.alert {
  display: flex; align-items: flex-start; gap: 10px; margin-bottom: 18px; padding: 12px 14px;
  font-size: 12.5px; line-height: 1.9; border-radius: 14px;
}
.alert i { margin-top: 3px; font-size: 15px; }
.alert.err { color: #fecaca; background: rgba(239, 68, 68, .12); border: 1px solid rgba(239, 68, 68, .4); }
.alert.ok { color: #a7f3d0; background: rgba(16, 185, 129, .12); border: 1px solid rgba(16, 185, 129, .35); }
.alert.info { color: #fde68a; background: rgba(245, 158, 11, .1); border: 1px solid rgba(245, 158, 11, .35); }

.field { margin-bottom: 16px; }
.field label { display: block; margin-bottom: 7px; color: #d1d5db; font-size: 12.5px; font-weight: 600; }
.input {
  position: relative; display: flex; align-items: center;
  background: rgba(0, 0, 0, .42); border: 1.5px solid var(--border); border-radius: 15px;
  transition: border-color .2s, box-shadow .2s;
}
.input:focus-within { border-color: var(--primary-yellow); box-shadow: 0 0 0 4px rgba(245, 158, 11, .16); }
.input > i.lead { flex: none; width: 46px; text-align: center; color: var(--text-muted); font-size: 17px; transition: color .2s; }
.input:focus-within > i.lead { color: var(--primary-yellow); }
.input input {
  flex: 1; min-width: 0; height: 52px; padding: 0 2px; direction: ltr; text-align: right;
  font-family: inherit; font-size: 15px; color: #fff; background: transparent; border: none; outline: none;
}
.input input::placeholder { color: #6b7280; font-size: 13px; direction: rtl; }
.input .eye {
  flex: none; width: 46px; height: 52px; display: flex; align-items: center; justify-content: center;
  font-size: 17px; color: var(--text-muted); background: transparent; border: none; cursor: pointer; transition: color .2s;
}
.input .eye:hover { color: var(--primary-yellow); }
.caps { display: none; margin-top: 7px; color: #fbbf24; font-size: 11.5px; }
.caps.show { display: flex; align-items: center; gap: 6px; }

.btn {
  position: relative; width: 100%; min-height: 56px; margin-top: 6px;
  display: flex; align-items: center; justify-content: center; gap: 10px;
  font-family: inherit; font-size: 15px; font-weight: 800; color: #1a1200;
  background: linear-gradient(135deg, #fbbf24 0%, #f59e0b 55%, #d97706 100%);
  border: none; border-radius: 16px; cursor: pointer;
  box-shadow: 0 12px 30px rgba(245, 158, 11, .35), inset 0 1px 0 rgba(255, 255, 255, .35);
  transition: transform .15s, box-shadow .25s, opacity .2s;
}
.btn:hover { box-shadow: 0 14px 34px rgba(245, 158, 11, .5), inset 0 1px 0 rgba(255, 255, 255, .35); }
.btn:active { transform: scale(.985); }
.btn[disabled] { opacity: .55; cursor: not-allowed; box-shadow: none; }
.btn .spin { display: none; animation: spin .8s linear infinite; }
.btn.loading .spin { display: inline-block; }
.btn.loading .ico { display: none; }
@keyframes spin { to { transform: rotate(360deg); } }

.lock { text-align: center; padding: 6px 0 4px; }
.lock .ring {
  width: 74px; height: 74px; margin: 0 auto 14px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center; font-size: 32px; color: var(--red);
  background: rgba(239, 68, 68, .1); border: 1.5px solid rgba(239, 68, 68, .45);
}
.lock h2 { margin: 0 0 6px; font-size: 16px; font-weight: 800; }
.lock p { margin: 0 0 12px; color: var(--text-muted); font-size: 12.5px; line-height: 2; }
.lock .timer { font-size: 30px; font-weight: 800; color: #fff; letter-spacing: 1px; direction: ltr; }

.trust {
  display: flex; flex-wrap: wrap; justify-content: center; gap: 8px 16px; margin: 22px 0 0; padding-top: 18px;
  border-top: 1px solid rgba(255, 255, 255, .07);
  color: var(--text-muted); font-size: 11px;
}
.trust span { display: inline-flex; align-items: center; gap: 6px; }
.trust i { color: var(--primary-yellow); }
.back { display: block; text-align: center; margin-top: 18px; color: var(--text-muted); font-size: 12px; text-decoration: none; transition: color .2s; }
.back:hover { color: var(--primary-yellow); }
.copy { text-align: center; margin-top: 14px; color: #6b7280; font-size: 11px; }

textarea.hash {
  width: 100%; min-height: 110px; padding: 12px; direction: ltr; text-align: left;
  font: 12px/1.7 ui-monospace, Menlo, Consolas, monospace; color: #fde68a;
  background: rgba(0, 0, 0, .5); border: 1.5px dashed rgba(245, 158, 11, .5); border-radius: 14px; resize: none;
}
.steps { margin: 0 0 16px; padding: 0; list-style: none; counter-reset: s; }
.steps li { position: relative; padding: 4px 38px 4px 0; color: #d1d5db; font-size: 12.5px; line-height: 2; counter-increment: s; }
.steps li::before {
  content: counter(s); position: absolute; right: 0; top: 6px; width: 26px; height: 26px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 800; color: #1a1200;
  background: linear-gradient(135deg, #fbbf24, #d97706);
}
.hp { position: absolute; left: -9999px; width: 1px; height: 1px; opacity: 0; }
@media (prefers-reduced-motion: reduce) { .card, .card.shake, .btn .spin { animation: none; } }
@media (max-width: 420px) { .card { padding: 30px 20px 22px; border-radius: 24px; } }
</style>
</head>
<body>
<div class="wrap">
<div class="card<?php echo ($auth_error !== '' && $lock_wait === 0) ? ' shake' : ''; ?>" id="card">

<?php if ($setup_mode): ?>
  <!-- ================= راه‌اندازی اولیه ================= -->
  <div class="brand">
    <div class="logo" role="img" aria-label="لوگوی ایوان"></div>
    <h1>راه‌اندازی امنیت پنل</h1>
    <p>هنوز رمز عبوری برای پنل تنظیم نشده است، بنابراین پنل فعلاً <b>قفل</b> است.</p>
  </div>

  <?php if ($setup_error !== ''): ?>
    <div class="alert err"><i class="bi bi-exclamation-octagon-fill"></i><span><?php echo htmlspecialchars($setup_error, ENT_QUOTES, 'UTF-8'); ?></span></div>
  <?php endif; ?>

  <?php if ($new_hash !== ''): ?>
    <div class="alert ok"><i class="bi bi-check-circle-fill"></i><span>هش رمز شما ساخته شد. رمز خودتان هیچ‌جا ذخیره نشده است.</span></div>
    <ol class="steps">
      <li>خط زیر را کپی کنید.</li>
      <li>فایل <b>admin.php</b> را باز کنید و مقدار <b>ADMIN_PASSWORD_HASH</b> را با آن جایگزین کنید.</li>
      <li>فایل را ذخیره و روی هاست آپلود کنید؛ سپس همین صفحه را تازه‌سازی کنید.</li>
    </ol>
    <textarea class="hash" id="hashBox" readonly onclick="this.select()">const ADMIN_PASSWORD_HASH = '<?php echo htmlspecialchars($new_hash, ENT_QUOTES, 'UTF-8'); ?>';</textarea>
    <button type="button" class="btn" id="copyBtn"><i class="bi bi-clipboard-check-fill ico"></i><span>کپی کردن خط</span></button>
  <?php else: ?>
    <div class="alert info"><i class="bi bi-info-circle-fill"></i><span>یک رمز قوی انتخاب کنید (حداقل ۱۰ کاراکتر، ترکیب حروف انگلیسی و عدد). این صفحه فقط رمز را به هش تبدیل می‌کند و چیزی ذخیره نمی‌کند.</span></div>
    <form method="post" autocomplete="off" id="setupForm">
      <input type="hidden" name="action" value="make_hash">
      <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
      <div class="field">
        <label for="pw1">رمز عبور جدید</label>
        <div class="input"><i class="bi bi-key-fill lead"></i>
          <input type="password" id="pw1" name="pw1" required minlength="10" maxlength="200" autocomplete="new-password" placeholder="حداقل ۱۰ کاراکتر">
          <button type="button" class="eye" data-eye="pw1" aria-label="نمایش رمز"><i class="bi bi-eye-fill"></i></button>
        </div>
      </div>
      <div class="field">
        <label for="pw2">تکرار رمز عبور</label>
        <div class="input"><i class="bi bi-key lead"></i>
          <input type="password" id="pw2" name="pw2" required minlength="10" maxlength="200" autocomplete="new-password" placeholder="رمز را دوباره وارد کنید">
          <button type="button" class="eye" data-eye="pw2" aria-label="نمایش رمز"><i class="bi bi-eye-fill"></i></button>
        </div>
      </div>
      <button type="submit" class="btn" id="submitBtn"><i class="bi bi-shield-lock-fill ico"></i><i class="bi bi-arrow-repeat spin"></i><span>ساخت هش امن</span></button>
    </form>
  <?php endif; ?>

<?php elseif ($lock_wait > 0): ?>
  <!-- ================= قفل موقت ================= -->
  <div class="lock">
    <div class="ring"><i class="bi bi-shield-fill-exclamation"></i></div>
    <h2>دسترسی موقتاً مسدود شد</h2>
    <p>به‌دلیل چند تلاش ناموفق پشت‌سرهم، ورود برای حفاظت از پنل موقتاً قفل شده است. بعد از پایان زمان زیر دوباره تلاش کنید.</p>
    <div class="timer" id="timer" data-wait="<?php echo (int)$lock_wait; ?>">--:--</div>
  </div>

<?php else: ?>
  <!-- ================= فرم ورود ================= -->
  <div class="brand">
    <div class="logo" role="img" aria-label="لوگوی ایوان"></div>
    <h1>ورود به پنل مدیریت</h1>
    <p>سامانه هوشمندسازی ساختمان EVAN</p>
    <?php if ($is_https): ?>
      <span class="badge-secure"><i class="bi bi-lock-fill"></i> اتصال امن (HTTPS)</span>
    <?php else: ?>
      <span class="badge-secure warn"><i class="bi bi-exclamation-triangle-fill"></i> اتصال امن نیست؛ از https استفاده کنید</span>
    <?php endif; ?>
  </div>

  <?php if ($notice !== ''): ?>
    <div class="alert ok"><i class="bi bi-check-circle-fill"></i><span><?php echo htmlspecialchars($notice, ENT_QUOTES, 'UTF-8'); ?></span></div>
  <?php endif; ?>
  <?php if ($auth_error !== ''): ?>
    <div class="alert err" role="alert"><i class="bi bi-exclamation-octagon-fill"></i><span><?php echo htmlspecialchars($auth_error, ENT_QUOTES, 'UTF-8'); ?></span></div>
  <?php endif; ?>

  <form method="post" id="loginForm" autocomplete="on">
    <input type="hidden" name="action" value="login">
    <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
    <input type="text" name="website" class="hp" tabindex="-1" autocomplete="off" aria-hidden="true">

    <div class="field">
      <label for="username">نام کاربری</label>
      <div class="input"><i class="bi bi-person-fill lead"></i>
        <input type="text" id="username" name="username" required maxlength="100" autocomplete="username" autocapitalize="none" spellcheck="false" placeholder="نام کاربری را وارد کنید">
      </div>
    </div>

    <div class="field">
      <label for="password">رمز عبور</label>
      <div class="input"><i class="bi bi-lock-fill lead"></i>
        <input type="password" id="password" name="password" required maxlength="200" autocomplete="current-password" placeholder="رمز عبور را وارد کنید">
        <button type="button" class="eye" data-eye="password" aria-label="نمایش رمز"><i class="bi bi-eye-fill"></i></button>
      </div>
      <div class="caps" id="caps"><i class="bi bi-capslock-fill"></i> کلید Caps Lock روشن است</div>
    </div>

    <button type="submit" class="btn" id="submitBtn"><i class="bi bi-box-arrow-in-left ico"></i><i class="bi bi-arrow-repeat spin"></i><span>ورود امن به پنل</span></button>
  </form>
<?php endif; ?>

  <div class="trust">
    <span><i class="bi bi-shield-lock-fill"></i> رمز به‌صورت هش‌شده</span>
    <span><i class="bi bi-clock-history"></i> خروج خودکار بعد از بی‌فعالی</span>
    <span><i class="bi bi-hourglass-split"></i> محافظت در برابر حدس رمز</span>
  </div>
</div>
<a class="back" href="../index.php"><i class="bi bi-arrow-right"></i> بازگشت به سایت اصلی</a>
<div class="copy">© EVAN · فقط برای مدیران مجاز</div>
</div>

<script>
(function () {
  // نمایش/پنهان کردن رمز
  document.querySelectorAll('[data-eye]').forEach(function (b) {
    b.addEventListener('click', function () {
      var i = document.getElementById(b.getAttribute('data-eye')); if (!i) return;
      var show = i.type === 'password'; i.type = show ? 'text' : 'password';
      b.querySelector('i').className = show ? 'bi bi-eye-slash-fill' : 'bi bi-eye-fill';
      b.setAttribute('aria-label', show ? 'پنهان کردن رمز' : 'نمایش رمز');
    });
  });
  // هشدار Caps Lock
  var pw = document.getElementById('password'), caps = document.getElementById('caps');
  if (pw && caps) {
    var chk = function (e) { caps.classList.toggle('show', !!(e.getModifierState && e.getModifierState('CapsLock'))); };
    pw.addEventListener('keydown', chk); pw.addEventListener('keyup', chk);
    pw.addEventListener('blur', function () { caps.classList.remove('show'); });
  }
  // حالت در حال ارسال (جلوگیری از دوبار ارسال)
  ['loginForm', 'setupForm'].forEach(function (id) {
    var f = document.getElementById(id); if (!f) return;
    f.addEventListener('submit', function () {
      var b = document.getElementById('submitBtn');
      if (b) { b.classList.add('loading'); setTimeout(function () { b.disabled = true; }, 0); }
    });
  });
  // کانون خودکار
  var u = document.getElementById('username') || document.getElementById('pw1');
  if (u) setTimeout(function () { u.focus({ preventScroll: true }); }, 350);
  // شمارش معکوس قفل
  var t = document.getElementById('timer');
  if (t) {
    var left = parseInt(t.getAttribute('data-wait'), 10) || 0;
    var fa = function (s) { return s.replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; }); };
    var tick = function () {
      var m = Math.floor(left / 60), s = left % 60;
      t.textContent = fa(('0' + m).slice(-2) + ':' + ('0' + s).slice(-2));
      if (left <= 0) { location.reload(); return; }
      left--; setTimeout(tick, 1000);
    };
    tick();
  }
  // کپی هش
  var cb = document.getElementById('copyBtn'), hb = document.getElementById('hashBox');
  if (cb && hb) cb.addEventListener('click', function () {
    hb.select();
    (navigator.clipboard ? navigator.clipboard.writeText(hb.value) : Promise.reject()).catch(function () { document.execCommand('copy'); });
    cb.querySelector('span').textContent = 'کپی شد ✓';
  });
})();
</script>
</body>
</html>

<?php
    exit;
}
?>
<?php
// =====================================================================
//  کتابخانهٔ پنل: توابع کمکی، دیتابیس، تاریخ شمسی، ساخت جدول‌ها
// =====================================================================
const SITE_URL_PREFIX = '../';                       // آدرس ریشهٔ سایت اصلی نسبت به این پوشه
define('SITE_ROOT_DIR', dirname(__DIR__));            // مسیر فیزیکی ریشهٔ سایت اصلی
const PER_PAGE = 15;
const DEFAULT_TERMS = "قیمت‌ها بر اساس تجهیزات انتخاب‌شده محاسبه شده‌اند.\nهزینه نصب و راه‌اندازی به‌صورت الزامی معادل {install}٪ مبلغ تجهیزات می‌باشد.\nمبلغ نهایی پس از بررسی شرایط محل پروژه قابل تأیید خواهد بود.\nاین پیش‌فاکتور به منزله قرارداد فروش نمی‌باشد.\nشرایط پرداخت پس از تأیید نهایی پروژه اعلام خواهد شد.\nتاریخ اعتبار این پیش فاکتور تنها پنج روز می باشد.";
const WEEK_ORDER = [6 => 'شنبه', 7 => 'یکشنبه', 1 => 'دوشنبه', 2 => 'سه‌شنبه', 3 => 'چهارشنبه', 4 => 'پنجشنبه', 5 => 'جمعه'];   // کلید = شمارهٔ ISO روز هفته

// کتابخانهٔ پیامک (در ریشهٔ سایت، کنار index.php)
$__smsLib = SITE_ROOT_DIR . '/sms_notify.php';
if (is_file($__smsLib)) { require_once $__smsLib; }

function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function fa($s): string { return strtr((string)$s, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']); }
function nf($n): string { return fa(number_format((float)$n)); }
function img_url(?string $p): string {
    $p = trim((string)$p);
    if ($p === '') return '';
    if (preg_match('#^(https?:)?//#i', $p)) return $p;
    return SITE_URL_PREFIX . implode('/', array_map('rawurlencode', explode('/', ltrim($p, '/'))));
}

/* ---------------- دیتابیس ---------------- */
function db_all(mysqli $c, string $sql, string $types = '', array $params = []): array {
    $st = $c->prepare($sql);
    if (!$st) { error_log('SQL prepare error: ' . $c->error . ' :: ' . $sql); return []; }
    if ($types !== '') $st->bind_param($types, ...$params);
    if (!$st->execute()) { error_log('SQL exec error: ' . $st->error); $st->close(); return []; }
    $res = $st->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $st->close();
    return $rows;
}
function db_one(mysqli $c, string $sql, string $types = '', array $params = []): ?array {
    $r = db_all($c, $sql, $types, $params);
    return $r[0] ?? null;
}
function db_val(mysqli $c, string $sql, string $types = '', array $params = []) {
    $r = db_one($c, $sql, $types, $params);
    return $r ? array_values($r)[0] : null;
}
function db_exec(mysqli $c, string $sql, string $types = '', array $params = []): int {
    $st = $c->prepare($sql);
    if (!$st) { error_log('SQL prepare error: ' . $c->error . ' :: ' . $sql); return -1; }
    if ($types !== '') $st->bind_param($types, ...$params);
    $ok = $st->execute();
    $n = $ok ? $st->affected_rows : -1;
    if (!$ok) error_log('SQL exec error: ' . $st->error);
    $st->close();
    return $n;
}
function col_exists(mysqli $c, string $table, string $col): bool {
    $r = $c->query("SHOW COLUMNS FROM `" . $c->real_escape_string($table) . "` LIKE '" . $c->real_escape_string($col) . "'");
    return $r && $r->num_rows > 0;
}
function table_exists(mysqli $c, string $table): bool {
    $r = $c->query("SHOW TABLES LIKE '" . $c->real_escape_string($table) . "'");
    return $r && $r->num_rows > 0;
}

/* ---------------- ساخت/به‌روزرسانی جدول‌ها (فقط یک‌بار در هر نشست) ---------------- */
function ensure_schema(mysqli $c): void {
    $c->query("CREATE TABLE IF NOT EXISTS admin_settings (
        skey VARCHAR(60) NOT NULL PRIMARY KEY, svalue TEXT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS admin_audit (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, action VARCHAR(60) NOT NULL, entity VARCHAR(40) NULL,
        entity_id INT NULL, detail VARCHAR(255) NULL, ip VARCHAR(45) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS admin_login_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, ip VARCHAR(45) NOT NULL, user_agent VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS showcase_categories (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, cat_key VARCHAR(40) NOT NULL UNIQUE, title VARCHAR(120) NOT NULL,
        subtitle VARCHAR(200) NULL, icon VARCHAR(60) NOT NULL DEFAULT 'bi-box-seam-fill',
        fallback_icon VARCHAR(60) NOT NULL DEFAULT 'bi-box-seam', color VARCHAR(9) NOT NULL DEFAULT '#f59e0b',
        sort_order INT NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS showcase_products (
        id INT UNSIGNED NOT NULL PRIMARY KEY, cat_key VARCHAR(40) NOT NULL, name VARCHAR(200) NOT NULL,
        price DECIMAL(14,0) NOT NULL DEFAULT 0, image VARCHAR(255) NULL,
        sort_order INT NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1, INDEX idx_cat (cat_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $adds = [
        ['products',     'image',      "ALTER TABLE products ADD COLUMN image VARCHAR(255) NULL"],
        ['products',     'is_active',  "ALTER TABLE products ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1"],
        ['products',     'sort_order', "ALTER TABLE products ADD COLUMN sort_order INT NOT NULL DEFAULT 0"],
        ['invoices',     'status',     "ALTER TABLE invoices ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'new'"],
        ['invoices',     'admin_note', "ALTER TABLE invoices ADD COLUMN admin_note TEXT NULL"],
        ['appointments', 'admin_note', "ALTER TABLE appointments ADD COLUMN admin_note TEXT NULL"],
    ];
    foreach ($adds as [$t, $col, $sql]) {
        if (table_exists($c, $t) && !col_exists($c, $t, $col)) $c->query($sql);
    }
    sms_seed_default($c);
}
// جدول‌های اعلان پیامکی + شمارهٔ پیش‌فرض مدیر (فقط یک‌بار؛ اگر بعداً حذف شود دوباره اضافه نمی‌شود)
function sms_seed_default(mysqli $c): void {
    if (!function_exists('bms_sms_tables')) return;
    bms_sms_tables($c);
    if (db_val($c, "SELECT svalue FROM admin_settings WHERE skey = 'sms.seeded'") !== '1') {
        db_exec($c, "INSERT IGNORE INTO sms_recipients (name, mobile) VALUES (?, ?)", 'ss', ['مدیر', '09368353920']);
        setting_set($c, 'sms.seeded', '1');
    }
}
function setting_get(mysqli $c, string $key, string $default = ''): string {
    $v = db_val($c, "SELECT svalue FROM admin_settings WHERE skey = ?", 's', [$key]);
    return $v === null ? $default : (string)$v;
}
function setting_set(mysqli $c, string $key, string $value): void {
    db_exec($c, "INSERT INTO admin_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)", 'ss', [$key, $value]);
}
function audit(mysqli $c, string $action, string $entity = '', int $id = 0, string $detail = ''): void {
    db_exec($c, "INSERT INTO admin_audit (action, entity, entity_id, detail, ip) VALUES (?, ?, ?, ?, ?)", 'ssiss',
        [$action, $entity, $id, s_cut($detail, 250), client_ip()]);
}

/* ---------------- تاریخ شمسی ---------------- */
function gregorian_to_jalali($gy, $gm, $gd) {
    $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = 355666 + (365 * $gy) + floor(($gy2 + 3) / 4) - floor(($gy2 + 99) / 100) + floor(($gy2 + 399) / 400) + $gd + $g_d_m[$gm - 1];
    $jy = -1595 + (33 * floor($days / 12053));
    $days %= 12053;
    $jy += 4 * floor($days / 1461);
    $days %= 1461;
    if ($days > 365) { $jy += floor(($days - 1) / 365); $days = ($days - 1) % 365; }
    $jm = ($days < 186) ? 1 + floor($days / 31) : 7 + floor(($days - 186) / 30);
    $jd = 1 + (($days < 186) ? ($days % 31) : (($days - 186) % 30));
    return [(int)$jy, (int)$jm, (int)$jd];
}
const J_MONTHS = ['', 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
const J_WEEKDAYS = ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'];
function jdate(?string $dt, bool $time = false, bool $weekday = false): string {
    if (!$dt || strpos($dt, '0000-00-00') === 0) return '—';
    $t = strtotime($dt);
    if (!$t) return '—';
    [$jy, $jm, $jd] = gregorian_to_jalali((int)date('Y', $t), (int)date('m', $t), (int)date('d', $t));
    $out = ($weekday ? J_WEEKDAYS[(int)date('w', $t)] . ' ' : '') . fa($jd) . ' ' . J_MONTHS[$jm] . ' ' . fa($jy);
    if ($time) $out .= ' — ' . fa(date('H:i', $t));
    return $out;
}
function jshort(?string $dt): string {
    if (!$dt) return '—';
    $t = strtotime($dt); if (!$t) return '—';
    [$jy, $jm, $jd] = gregorian_to_jalali((int)date('Y', $t), (int)date('m', $t), (int)date('d', $t));
    return fa($jd . ' ' . J_MONTHS[$jm]);
}
function time_ago(?string $dt): string {
    if (!$dt) return '';
    $t = strtotime($dt); if (!$t) return '';
    $d = time() - $t;
    if ($d < 60) return 'همین حالا';
    if ($d < 3600) return fa((int)($d / 60)) . ' دقیقه پیش';
    if ($d < 86400) return fa((int)($d / 3600)) . ' ساعت پیش';
    if ($d < 86400 * 30) return fa((int)($d / 86400)) . ' روز پیش';
    return jdate($dt);
}

/* ---------------- وضعیت‌ها ---------------- */
const INV_STATUS = [
    'new'       => ['جدید',          'bi-stars',              'accent'],
    'contacted' => ['در حال پیگیری', 'bi-telephone-fill',     'warn'],
    'confirmed' => ['قطعی شد',       'bi-check-circle-fill',  'ok'],
    'cancelled' => ['لغو شد',        'bi-x-circle-fill',      'bad'],
];
const APT_STATUS = [
    'pending'   => ['در انتظار',  'bi-hourglass-split',    'warn'],
    'confirmed' => ['تأیید شده',  'bi-check-circle-fill',  'ok'],
    'done'      => ['انجام شد',   'bi-patch-check-fill',   'info'],
    'cancelled' => ['لغو شده',    'bi-x-circle-fill',      'bad'],
];
function badge(array $map, ?string $key, string $fallback): string {
    $key = ($key === null || $key === '' || !isset($map[$key])) ? $fallback : $key;
    [$label, $icon, $tone] = $map[$key];
    return '<span class="badge ' . $tone . '"><i class="bi ' . $icon . '"></i> ' . e($label) . '</span>';
}

/* ---------------- کاتالوگ: نام و قیمت هر محصول از شناسه ---------------- */
function load_catalog(mysqli $c): array {
    $cat = [];
    foreach (db_all($c, "SELECT id, product_name AS name, price, image FROM products") as $r) {
        $cat[(int)$r['id']] = ['name' => $r['name'], 'price' => (float)$r['price'], 'image' => (string)($r['image'] ?? ''), 'src' => 'panel'];
    }
    if (table_exists($c, 'showcase_products')) {
        foreach (db_all($c, "SELECT id, name, price, image FROM showcase_products") as $r) {
            $cat[(int)$r['id']] = ['name' => $r['name'], 'price' => (float)$r['price'], 'image' => (string)($r['image'] ?? ''), 'src' => 'showcase'];
        }
    }
    // محصولاتی که هنوز به دیتابیس منتقل نشده‌اند (کاتالوگ پیش‌فرض سایت)
    foreach (default_catalog() as $catData) {
        foreach ($catData['products'] as [$pid, $name, $price, $img]) {
            if (!isset($cat[$pid])) $cat[$pid] = ['name' => $name, 'price' => (float)$price, 'image' => $img, 'src' => 'default'];
        }
    }
    return $cat;
}
// تجزیهٔ items_json به ساختار قابل نمایش + جمع قیمت (بر پایهٔ قیمت فعلی کاتالوگ)
function parse_items(?string $json, array $catalog): array {
    $zones = json_decode((string)$json, true);
    $out = ['zones' => [], 'count' => 0, 'sum' => 0.0, 'unknown' => 0];
    if (!is_array($zones)) return $out;
    foreach ($zones as $zone => $items) {
        if (!is_array($items) || !$items) continue;
        $lines = [];
        foreach ($items as $pid => $qty) {
            $pid = (int)$pid; $qty = (int)$qty;
            if ($qty <= 0) continue;
            $p = $catalog[$pid] ?? null;
            if (!$p) $out['unknown']++;
            $unit = $p ? $p['price'] : 0.0;
            $lines[] = ['id' => $pid, 'name' => $p ? $p['name'] : "محصول نامشخص (شناسه: $pid)", 'qty' => $qty, 'unit' => $unit, 'total' => $unit * $qty, 'image' => $p['image'] ?? ''];
            $out['count'] += $qty; $out['sum'] += $unit * $qty;
        }
        if ($lines) $out['zones'][(string)$zone] = $lines;
    }
    return $out;
}

/* ---------------- آپلود تصویر ---------------- */
function save_upload(array $f, string &$err): ?string {
    if (empty($f['name']) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK) { $err = 'آپلود تصویر با خطا مواجه شد.'; return null; }
    if ($f['size'] > 3 * 1024 * 1024) { $err = 'حجم تصویر نباید بیشتر از ۳ مگابایت باشد.'; return null; }
    $info = @getimagesize($f['tmp_name']);
    $map = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
    if (!$info || !isset($map[$info[2]])) { $err = 'فقط تصاویر JPG، PNG، WEBP و GIF مجاز است.'; return null; }
    $dir = SITE_ROOT_DIR . '/images/uploads';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { $err = 'پوشهٔ images/uploads ساخته نشد؛ دسترسی پوشه را بررسی کنید.'; return null; }
    if (!file_exists($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "<FilesMatch \"\\.(php|phtml|php[0-9]?|pl|py|cgi)\$\">\n  Require all denied\n</FilesMatch>\nOptions -ExecCGI -Indexes\n");
    }
    $name = date('Ymd') . '_' . bin2hex(random_bytes(6)) . '.' . $map[$info[2]];
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) { $err = 'ذخیرهٔ تصویر روی سرور انجام نشد.'; return null; }
    return 'images/uploads/' . $name;
}
function clean_image_path(string $p): string {
    $p = trim($p);
    if ($p === '' || preg_match('/[\x00-\x1f<>"\\\\]/', $p) || strpos($p, '..') !== false) return '';
    if (preg_match('#^(javascript|data):#i', $p)) return '';
    return mb_substr_safe($p, 255);
}
function mb_substr_safe(string $s, int $n): string { return s_cut($s, $n); }
function wa_link(string $phone): string {
    $d = preg_replace('/\D/', '', $phone);
    if (strpos($d, '09') === 0) $d = '98' . substr($d, 1);
    return 'https://wa.me/' . $d;
}
function default_catalog(): array {
    return [
        'security' => ['title' => 'سیستم‌های امنیتی', 'subtitle' => 'دوربین، دزدگیر و حفاظت هوشمند از خانه', 'icon' => 'bi-shield-lock-fill', 'fallback_icon' => 'bi-camera-video-fill', 'color' => '#ef4444', 'products' => [
            [3001, 'آیفون هوشمند کدینگ مدل TC5000D', 60400000, 'images/tcda1 (1).svg'],
            [3002, 'آیفون تصویری Akuvox R20K', 100900000, 'images/photo_30220840358_x.jfif'],
            [3003, 'آیفون هوشمند Akuvox R29', 100000000, 'images/photo_30220839294_x.jfif'],
            [3004, 'آیفون تصویری هوشمند Akuvox S535', 192690000, 'images/photo_30220711092_x.jfif'],
            [3005, 'آیفون تصویری هوشمند Akuvox S539', 150000000, 'images/photo_30220548583_x.jfif'],
            [3006, 'Akuvox مدل S532', 141900000, 'images/photo_30220548583_x.jfif'],
            [3007, 'سنسور بازشدن در و پنجره', 650000, 'images/showcase/security/7.jpg'],
            [3008, 'دکمه اضطراری هوشمند SOS', 780000, 'images/showcase/security/8.jpg'],
        ]],
        'handles' => ['title' => 'دستگیره‌های هوشمند', 'subtitle' => 'ورود امن و بدون کلید به سبک مدرن', 'icon' => 'bi-door-closed-fill', 'fallback_icon' => 'bi-fingerprint', 'color' => '#3b82f6', 'products' => [
            [3101, 'دستگیره هوشمند اثر انگشت مدل کلاسیک', 4200000, 'images/g10.webp'],
            [3102, 'دستگیره هوشمند کارتی و رمز عبور', 3600000, 'images/Retina20.jpg'],
            [3103, 'دستگیره هوشمند تشخیص چهره', 7500000, 'images/P20.jpg'],
            [3104, 'دستگیره هوشمند اپلیکیشنی (WiFi)', 5100000, 'images/rook-H210.jpg'],
            [3105, 'دستگیره هوشمند ضدآب ویژه حیاط', 4800000, 'images/P30.jpg'],
            [3106, 'دستگیره هوشمند اداری چندکاربره', 6300000, 'images/showcase/handles/6.jpg'],
            [3107, 'دستگیره هوشمند مینیمال طلایی', 4950000, 'images/showcase/handles/7.jpg'],
            [3108, 'دستگیره هوشمند با باز کردن از راه دور', 5700000, 'images/showcase/handles/8.jpg'],
        ]],
        'outlets' => ['title' => 'پریزهای توکار هوشمند', 'subtitle' => 'مدیریت مصرف برق با ظاهری مینیمال', 'icon' => 'bi-plug-fill', 'fallback_icon' => 'bi-plug-fill', 'color' => '#10b981', 'products' => [
            [3201, 'پریز توکار هوشمند تک‌خانه', 950000, 'images/10058.jpg'],
            [3202, 'پریز توکار هوشمند دوخانه', 1350000, 'images/10068.jpg'],
            [3203, 'پریز توکار هوشمند با پورت شارژ USB-C', 1650000, 'images/10118.jpg'],
            [3204, 'پریز توکار هوشمند با نمایشگر میزان مصرف برق', 2100000, 'images/10120.jpg'],
            [3205, 'پریز توکار هوشمند ضدجرقه', 1150000, 'images/factor FBI+.jpg'],
            [3206, 'پریز توکار هوشمند صنعتی سه‌فاز', 2800000, 'images/لومباردی.jpg'],
            [3207, 'پریز توکار هوشمند با کنترل اپلیکیشنی', 1450000, 'images/لومباردی.jpg'],
            [3208, 'پریز توکار هوشمند مدل مخفی (پاپ‌آپ)', 1950000, 'images/showcase/outlets/8.jpg'],
        ]],
    ];
}
function default_panel_images(): array {
    return [1 => 'images/12pol.webp', 2 => 'images/12pol-plus.webp', 3 => 'images/6Pol.webp', 4 => 'images/photo_30217864822_x.jfif', 5 => 'images/SPIKER.webp', 6 => 'images/20Pol.webp', 7 => 'images/2pol.webp', 8 => 'images/4pol.webp', 9 => 'images/Music-Player.webp', 10 => 'images/panel-wifi.png'];
}

// =====================================================================
//  عملیات (POST) و خروجی CSV
// =====================================================================
if ((int)($_SESSION['schema_v'] ?? 0) < 4) {
    ensure_schema($conn);
    $_SESSION['schema_v'] = 4;
}

function flash(string $type, string $msg): void { $_SESSION['flash'] = ['t' => $type, 'm' => $msg]; }
function back_to(string $default = ''): void {
    $b = (string)($_POST['back'] ?? '');
    $to = self_url() . (($b !== '' && preg_match('/^\?[A-Za-z0-9_=&%.\-]*$/', $b)) ? $b : $default);
    header('Location: ' . $to);
    exit;
}
function num_in($v): int {
    $v = strtr((string)$v, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    return (int)preg_replace('/\D/', '', $v);
}
function text_in(string $k, int $max = 200): string { return s_cut(trim((string)($_POST[$k] ?? '')), $max); }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !in_array($action, ['login', 'logout', 'make_hash'], true)) {
    if (!csrf_ok()) { flash('bad', 'درخواست نامعتبر بود. دوباره تلاش کنید.'); back_to(); }
    $id = (int)($_POST['id'] ?? 0);

    switch ($action) {
        /* ---------- پیش‌فاکتور ---------- */
        case 'inv_status':
            $st = (string)($_POST['status'] ?? '');
            if ($id > 0 && isset(INV_STATUS[$st])) {
                db_exec($conn, "UPDATE invoices SET status = ? WHERE id = ?", 'si', [$st, $id]);
                audit($conn, 'invoice_status', 'invoice', $id, $st);
                flash('ok', 'وضعیت پیش‌فاکتور به «' . INV_STATUS[$st][0] . '» تغییر کرد.');
            }
            back_to('?p=invoices');
        case 'inv_note':
            db_exec($conn, "UPDATE invoices SET admin_note = ? WHERE id = ?", 'si', [text_in('note', 2000), $id]);
            audit($conn, 'invoice_note', 'invoice', $id);
            flash('ok', 'یادداشت ذخیره شد.');
            back_to('?p=invoices');
        case 'inv_delete':
            $row = db_one($conn, "SELECT pdf_path FROM invoices WHERE id = ?", 'i', [$id]);
            if ($row) {
                $pp = (string)($row['pdf_path'] ?? '');
                if ($pp !== '' && strpos($pp, '..') === false) { $f = SITE_ROOT_DIR . '/' . ltrim($pp, '/'); if (is_file($f)) @unlink($f); }
                db_exec($conn, "DELETE FROM invoices WHERE id = ?", 'i', [$id]);
                audit($conn, 'invoice_delete', 'invoice', $id);
                flash('ok', 'پیش‌فاکتور حذف شد.');
            }
            header('Location: ' . self_url() . '?p=invoices'); exit;

        /* ---------- رزرو مشاوره ---------- */
        case 'apt_status':
            $st = (string)($_POST['status'] ?? '');
            if ($id > 0 && isset(APT_STATUS[$st])) {
                db_exec($conn, "UPDATE appointments SET status = ? WHERE id = ?", 'si', [$st, $id]);
                audit($conn, 'appointment_status', 'appointment', $id, $st);
                flash('ok', 'وضعیت رزرو به «' . APT_STATUS[$st][0] . '» تغییر کرد.');
            }
            back_to('?p=appointments');
        case 'apt_note':
            db_exec($conn, "UPDATE appointments SET admin_note = ? WHERE id = ?", 'si', [text_in('note', 2000), $id]);
            audit($conn, 'appointment_note', 'appointment', $id);
            flash('ok', 'یادداشت ذخیره شد.');
            back_to('?p=appointments');
        case 'apt_delete':
            db_exec($conn, "DELETE FROM appointments WHERE id = ?", 'i', [$id]);
            audit($conn, 'appointment_delete', 'appointment', $id);
            flash('ok', 'رزرو حذف شد.');
            back_to('?p=appointments');

        /* ---------- محصولات (تاچ‌پنل‌ها) ---------- */
        case 'product_save':
            $name = text_in('name', 200); $price = num_in($_POST['price'] ?? '0');
            $sort = (int)($_POST['sort_order'] ?? 0); $active = isset($_POST['is_active']) ? 1 : 0;
            $img = clean_image_path((string)($_POST['image_path'] ?? ''));
            $err = ''; $up = save_upload($_FILES['image'] ?? [], $err);
            if ($up) $img = $up;
            if ($name === '' || $price <= 0) { flash('bad', 'نام و قیمت محصول (بزرگ‌تر از صفر) الزامی است.'); back_to('?p=product&id=' . $id); }
            if ($err !== '') { flash('bad', $err); back_to('?p=product&id=' . $id); }
            if ($id > 0) {
                db_exec($conn, "UPDATE products SET product_name = ?, price = ?, image = ?, sort_order = ?, is_active = ? WHERE id = ?", 'sisiii', [$name, $price, $img, $sort, $active, $id]);
                audit($conn, 'product_update', 'product', $id, $name);
            } else {
                db_exec($conn, "INSERT INTO products (product_name, price, image, sort_order, is_active) VALUES (?, ?, ?, ?, ?)", 'sisii', [$name, $price, $img, $sort, $active]);
                $id = (int)$conn->insert_id;
                audit($conn, 'product_create', 'product', $id, $name);
            }
            flash('ok', 'محصول ذخیره شد و همین حالا روی سایت اعمال می‌شود.');
            header('Location: ' . self_url() . '?p=catalog&tab=panels'); exit;
        case 'product_toggle':
            db_exec($conn, "UPDATE products SET is_active = 1 - is_active WHERE id = ?", 'i', [$id]);
            audit($conn, 'product_toggle', 'product', $id);
            flash('ok', 'وضعیت نمایش محصول تغییر کرد.');
            back_to('?p=catalog&tab=panels');

        /* ---------- سایر محصولات (کاتالوگ نمایشی) ---------- */
        case 'seed_catalog':
            foreach (default_catalog() as $key => $cat) {
                db_exec($conn, "INSERT IGNORE INTO showcase_categories (cat_key, title, subtitle, icon, fallback_icon, color, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)",
                    'ssssssi', [$key, $cat['title'], $cat['subtitle'], $cat['icon'], $cat['fallback_icon'], $cat['color'], 0]);
                $o = 0;
                foreach ($cat['products'] as [$pid, $name, $price, $img]) {
                    db_exec($conn, "INSERT IGNORE INTO showcase_products (id, cat_key, name, price, image, sort_order) VALUES (?, ?, ?, ?, ?, ?)",
                        'issisi', [$pid, $key, $name, $price, $img, ++$o]);
                }
            }
            foreach (default_panel_images() as $pid => $img) {
                db_exec($conn, "UPDATE products SET image = ? WHERE id = ? AND (image IS NULL OR image = '')", 'si', [$img, $pid]);
            }
            audit($conn, 'catalog_seed', 'catalog');
            flash('ok', 'کاتالوگ فعلی سایت وارد دیتابیس شد؛ از این به بعد از همین پنل مدیریت می‌شود.');
            header('Location: ' . self_url() . '?p=catalog&tab=showcase'); exit;
        case 'sccat_save':
            $title = text_in('title', 120); $sub = text_in('subtitle', 200);
            $icon = preg_match('/^bi-[a-z0-9\-]{2,50}$/', (string)($_POST['icon'] ?? '')) ? $_POST['icon'] : 'bi-box-seam-fill';
            $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($_POST['color'] ?? '')) ? $_POST['color'] : '#f59e0b';
            $sort = (int)($_POST['sort_order'] ?? 0); $active = isset($_POST['is_active']) ? 1 : 0;
            if ($title === '') { flash('bad', 'عنوان دسته الزامی است.'); back_to('?p=sccategory&id=' . $id); }
            if ($id > 0) {
                db_exec($conn, "UPDATE showcase_categories SET title=?, subtitle=?, icon=?, color=?, sort_order=?, is_active=? WHERE id=?", 'ssssiii', [$title, $sub, $icon, $color, $sort, $active, $id]);
                audit($conn, 'category_update', 'category', $id, $title);
            } else {
                $key = 'c' . substr(bin2hex(random_bytes(4)), 0, 7);
                db_exec($conn, "INSERT INTO showcase_categories (cat_key, title, subtitle, icon, fallback_icon, color, sort_order, is_active) VALUES (?,?,?,?,?,?,?,?)", 'ssssssii', [$key, $title, $sub, $icon, $icon, $color, $sort, $active]);
                $id = (int)$conn->insert_id;
                audit($conn, 'category_create', 'category', $id, $title);
            }
            flash('ok', 'دسته ذخیره شد.');
            header('Location: ' . self_url() . '?p=catalog&tab=showcase'); exit;
        case 'scprod_save':
            $key = (string)($_POST['cat_key'] ?? '');
            $cat = db_one($conn, "SELECT cat_key FROM showcase_categories WHERE cat_key = ?", 's', [$key]);
            $name = text_in('name', 200); $price = num_in($_POST['price'] ?? '0');
            $sort = (int)($_POST['sort_order'] ?? 0); $active = isset($_POST['is_active']) ? 1 : 0;
            $img = clean_image_path((string)($_POST['image_path'] ?? ''));
            $err = ''; $up = save_upload($_FILES['image'] ?? [], $err);
            if ($up) $img = $up;
            if (!$cat || $name === '' || $price <= 0) { flash('bad', 'دسته، نام و قیمت (بزرگ‌تر از صفر) الزامی است.'); back_to('?p=scproduct&id=' . $id); }
            if ($err !== '') { flash('bad', $err); back_to('?p=scproduct&id=' . $id); }
            if ($id > 0) {
                db_exec($conn, "UPDATE showcase_products SET cat_key=?, name=?, price=?, image=?, sort_order=?, is_active=? WHERE id=?", 'ssisiii', [$key, $name, $price, $img, $sort, $active, $id]);
                audit($conn, 'showcase_update', 'showcase_product', $id, $name);
            } else {
                $id = max(3000, (int)db_val($conn, "SELECT COALESCE(MAX(id), 3000) FROM showcase_products")) + 1;
                db_exec($conn, "INSERT INTO showcase_products (id, cat_key, name, price, image, sort_order, is_active) VALUES (?,?,?,?,?,?,?)", 'issisii', [$id, $key, $name, $price, $img, $sort, $active]);
                audit($conn, 'showcase_create', 'showcase_product', $id, $name);
            }
            flash('ok', 'محصول ذخیره شد و همین حالا روی سایت اعمال می‌شود.');
            header('Location: ' . self_url() . '?p=catalog&tab=showcase&cat=' . urlencode($key)); exit;
        case 'scprod_toggle':
            db_exec($conn, "UPDATE showcase_products SET is_active = 1 - is_active WHERE id = ?", 'i', [$id]);
            audit($conn, 'showcase_toggle', 'showcase_product', $id);
            flash('ok', 'وضعیت نمایش محصول تغییر کرد.');
            back_to('?p=catalog&tab=showcase');

        /* ---------- تنظیمات سایت ---------- */
        case 'site_save':
            $g = (string)($_POST['group'] ?? '');
            $errs = site_groups() && isset(site_groups()[$g]) ? site_save($conn, [$g]) : ['بخش نامعتبر است.'];
            if ($errs) { flash('bad', implode(' ', $errs)); }
            else { audit($conn, 'site_settings', 'settings', 0, $g); flash('ok', 'تنظیمات ذخیره شد و روی سایت اعمال شد.'); }
            header('Location: ' . self_url() . '?p=site&g=' . urlencode($g)); exit;
        case 'site_reset':
            $g = (string)($_POST['group'] ?? '');
            if (site_reset($conn, $g)) { audit($conn, 'site_settings_reset', 'settings', 0, $g); flash('ok', 'مقدارهای این بخش به حالت پیش‌فرض سایت برگشت.'); }
            header('Location: ' . self_url() . '?p=site&g=' . urlencode($g)); exit;

        /* ---------- اعلان پیامکی ---------- */
        case 'sms_settings': case 'sms_templates': case 'sms_recipient_add': case 'sms_recipient_toggle':
        case 'sms_recipient_delete': case 'sms_test': case 'sms_log_clear':
            if (!sms_lib_ready()) { flash('bad', 'فایل sms_notify.php روی سایت پیدا نشد.'); header('Location: ' . self_url() . '?p=notifications'); exit; }
            bms_sms_tables($conn);
            switch ($action) {
                case 'sms_settings':
                    $errs = sms_save_provider($conn);
                    if ($errs) flash('bad', implode(' ', $errs)); else { audit($conn, 'sms_settings', 'sms'); flash('ok', 'تنظیمات پیامک ذخیره شد.'); }
                    break;
                case 'sms_templates':
                    if (isset($_POST['reset'])) {
                        db_exec($conn, "DELETE FROM admin_settings WHERE skey IN ('sms.tpl_invoice','sms.tpl_appointment')");
                        flash('ok', 'متن پیام‌ها به حالت پیش‌فرض برگشت.');
                    } else {
                        $ti = trim(str_replace("\r\n", "\n", (string)($_POST['tpl_invoice'] ?? ''))); $ta = trim(str_replace("\r\n", "\n", (string)($_POST['tpl_appointment'] ?? '')));
                        if ($ti === '' || $ta === '' || s_len($ti) > 300 || s_len($ta) > 300) { flash('bad', 'هر دو متن باید پر باشند و حداکثر ۳۰۰ کاراکتر داشته باشند.'); break; }
                        foreach ([['sms.tpl_invoice', $ti, BMS_SMS_DEFAULT_TPL_INVOICE], ['sms.tpl_appointment', $ta, BMS_SMS_DEFAULT_TPL_APPOINTMENT]] as [$k, $v, $d]) {
                            if ($v === $d) db_exec($conn, "DELETE FROM admin_settings WHERE skey = ?", 's', [$k]); else setting_set($conn, $k, $v);
                        }
                        audit($conn, 'sms_templates', 'sms'); flash('ok', 'متن پیام‌ها ذخیره شد.');
                    }
                    break;
                case 'sms_recipient_add':
                    $mob = bms_sms_norm_mobile((string)($_POST['mobile'] ?? '')); $nm = text_in('name', 80);
                    if ($mob === '') { flash('bad', 'شمارهٔ موبایل معتبر نیست؛ باید به شکل 09123456789 باشد.'); break; }
                    if ((int)db_val($conn, "SELECT COUNT(*) FROM sms_recipients") >= 10) { flash('bad', 'حداکثر ۱۰ گیرنده می‌توان تعریف کرد.'); break; }
                    if (db_one($conn, "SELECT id FROM sms_recipients WHERE mobile = ?", 's', [$mob])) { flash('bad', 'این شماره قبلاً اضافه شده است.'); break; }
                    db_exec($conn, "INSERT INTO sms_recipients (name, mobile) VALUES (?, ?)", 'ss', [$nm !== '' ? $nm : 'بدون نام', $mob]);
                    audit($conn, 'sms_recipient_add', 'sms', 0, $mob); flash('ok', 'گیرنده اضافه شد.');
                    break;
                case 'sms_recipient_toggle':
                    $field = (string)($_POST['field'] ?? '');
                    if (in_array($field, ['is_active', 'on_invoice', 'on_appointment'], true)) {
                        db_exec($conn, "UPDATE sms_recipients SET $field = 1 - $field WHERE id = ?", 'i', [$id]);
                        audit($conn, 'sms_recipient_toggle', 'sms', $id, $field); flash('ok', 'تنظیم گیرنده تغییر کرد.');
                    }
                    break;
                case 'sms_recipient_delete':
                    db_exec($conn, "DELETE FROM sms_recipients WHERE id = ?", 'i', [$id]);
                    audit($conn, 'sms_recipient_delete', 'sms', $id); flash('ok', 'گیرنده حذف شد.');
                    break;
                case 'sms_test':
                    $r = db_one($conn, "SELECT mobile FROM sms_recipients WHERE id = ?", 'i', [$id]);
                    if (!$r) { flash('bad', 'گیرنده پیدا نشد.'); break; }
                    [$ok, $resp] = bms_sms_test($conn, $r['mobile']);
                    audit($conn, 'sms_test', 'sms', $id, $ok ? 'ok' : 'fail');
                    flash($ok ? 'ok' : 'bad', $ok ? 'پیام آزمایشی ارسال شد: ' . $r['mobile'] : 'ارسال ناموفق بود: ' . $resp);
                    break;
                case 'sms_log_clear':
                    db_exec($conn, "DELETE FROM sms_log"); audit($conn, 'sms_log_clear', 'sms'); flash('ok', 'گزارش پاک شد.');
                    break;
            }
            header('Location: ' . self_url() . '?p=notifications'); exit;

        /* ---------- تنظیمات و امنیت ---------- */
        case 'change_password':
            $cur = (string)($_POST['cur'] ?? ''); $n1 = (string)($_POST['n1'] ?? ''); $n2 = (string)($_POST['n2'] ?? '');
            if (!password_verify($cur, $active_hash)) { flash('bad', 'رمز فعلی اشتباه است.'); }
            elseif (s_len($n1) < 10 || !preg_match('/[A-Za-z]/', $n1) || !preg_match('/\d/', $n1)) { flash('bad', 'رمز جدید باید حداقل ۱۰ کاراکتر و ترکیبی از حروف انگلیسی و عدد باشد.'); }
            elseif ($n1 !== $n2) { flash('bad', 'تکرار رمز جدید یکسان نیست.'); }
            elseif (strlen($n1) > 200) { flash('bad', 'رمز جدید بیش از حد طولانی است.'); }
            else {
                setting_set($conn, 'password_hash', password_hash($n1, PASSWORD_DEFAULT));
                audit($conn, 'password_change', 'admin');
                session_regenerate_id(true);
                flash('ok', 'رمز عبور با موفقیت تغییر کرد.');
            }
            header('Location: ' . self_url() . '?p=settings'); exit;
    }
    back_to();
}

/* ---------------- خروجی CSV (فقط خواندنی) ---------------- */
if (isset($_GET['export'])) {
    $what = (string)$_GET['export'];
    $catalog = load_catalog($conn);
    $fname = 'evan-' . $what . '-' . date('Ymd-His') . '.csv';
    $rows = []; $head = [];
    if ($what === 'invoices') {
        $head = ['شناسه', 'نام مشتری', 'شماره تماس', 'مبلغ نهایی (تومان)', 'وضعیت', 'تاریخ ثبت', 'تجهیزات', 'یادداشت'];
        foreach (db_all($conn, "SELECT * FROM invoices ORDER BY id DESC") as $r) {
            $p = parse_items($r['items_json'] ?? '', $catalog); $parts = [];
            foreach ($p['zones'] as $z => $lines) foreach ($lines as $l) $parts[] = $z . ': ' . $l['name'] . ' × ' . $l['qty'];
            $rows[] = [$r['id'], $r['customer_name'], $r['customer_phone'], (int)$r['total_price'], INV_STATUS[$r['status'] ?? 'new'][0] ?? 'جدید', jdate($r['created_at'], true), implode(' | ', $parts), $r['admin_note'] ?? ''];
        }
    } elseif ($what === 'appointments') {
        $head = ['شناسه', 'نام مشتری', 'شماره تماس', 'تاریخ', 'ساعت', 'وضعیت', 'توضیحات مشتری', 'یادداشت'];
        foreach (db_all($conn, "SELECT * FROM appointments ORDER BY id DESC") as $r) {
            $rows[] = [$r['id'], $r['customer_name'], $r['customer_phone'], jdate($r['appointment_date'], false, true), $r['appointment_time'], APT_STATUS[$r['status'] ?: 'pending'][0] ?? 'در انتظار', $r['notes'] ?? '', $r['admin_note'] ?? ''];
        }
    } elseif ($what === 'customers') {
        $head = ['نام', 'شماره تماس', 'تعداد پیش‌فاکتور', 'جمع مبلغ (تومان)', 'تعداد رزرو', 'آخرین فعالیت'];
        foreach (build_customers($conn) as $cu) $rows[] = [$cu['name'], $cu['phone'], $cu['inv_count'], (int)$cu['inv_total'], $cu['apt_count'], jdate($cu['last'], true)];
    } else { http_response_code(404); exit; }
    audit($conn, 'export', $what);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, $head);
    foreach ($rows as $r) {
        // جلوگیری از اجرای فرمول در Excel
        $r = array_map(function ($v) { $v = (string)$v; return (isset($v[0]) && strpos("=+-@", $v[0]) !== false) ? "'" . $v : $v; }, $r);
        fputcsv($out, $r);
    }
    fclose($out);
    exit;
}

/* ---------------- مشتریان: تجمیع از پیش‌فاکتورها و رزروها ---------------- */
function norm_phone(string $p): string {
    $p = strtr($p, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
    $d = preg_replace('/\D/', '', $p);
    if (strpos($d, '98') === 0 && strlen($d) === 12) $d = '0' . substr($d, 2);
    return $d;
}
function build_customers(mysqli $c, string $q = ''): array {
    $map = [];
    foreach (db_all($c, "SELECT customer_name, customer_phone, total_price, created_at, COALESCE(status,'new') AS status FROM invoices") as $r) {
        $k = norm_phone((string)$r['customer_phone']); if ($k === '') $k = 'x' . md5($r['customer_name']);
        $m = &$map[$k];
        if (!$m) $m = ['name' => $r['customer_name'], 'phone' => $r['customer_phone'], 'inv_count' => 0, 'inv_total' => 0.0, 'apt_count' => 0, 'last' => ''];
        $m['inv_count']++; if (($r['status'] ?? '') !== 'cancelled') $m['inv_total'] += (float)$r['total_price'];
        if ($r['created_at'] > $m['last']) { $m['last'] = $r['created_at']; $m['name'] = $r['customer_name']; }
        unset($m);
    }
    $hasCreated = col_exists($c, 'appointments', 'created_at');
    foreach (db_all($c, "SELECT customer_name, customer_phone, appointment_date" . ($hasCreated ? ", created_at" : "") . " FROM appointments") as $r) {
        $k = norm_phone((string)$r['customer_phone']); if ($k === '') $k = 'x' . md5($r['customer_name']);
        $m = &$map[$k];
        $ts = $hasCreated && !empty($r['created_at']) ? $r['created_at'] : ($r['appointment_date'] . ' 00:00:00');
        if (!$m) $m = ['name' => $r['customer_name'], 'phone' => $r['customer_phone'], 'inv_count' => 0, 'inv_total' => 0.0, 'apt_count' => 0, 'last' => ''];
        $m['apt_count']++;
        if ($ts > $m['last']) { $m['last'] = $ts; if ($m['inv_count'] === 0) $m['name'] = $r['customer_name']; }
        unset($m);
    }
    $list = array_values($map);
    if ($q !== '') {
        $qq = norm_phone($q);
        $list = array_values(array_filter($list, function ($x) use ($q, $qq) {
            return mb_stripos_safe($x['name'], $q) !== false || ($qq !== '' && strpos(norm_phone($x['phone']), $qq) !== false);
        }));
    }
    usort($list, fn($a, $b) => strcmp($b['last'], $a['last']));
    return $list;
}
function mb_stripos_safe(string $h, string $n) { return function_exists('mb_stripos') ? mb_stripos($h, $n, 0, 'UTF-8') : stripos($h, $n); }

// =====================================================================
//  قالب کلی پنل (سایدبار، نوار بالا، استایل و اسکریپت)
// =====================================================================
function csrf_field(): string {
    global $csrf;
    $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
    $back = preg_match('/^[A-Za-z0-9_=&%.\-]*$/', $qs) && $qs !== '' ? '?' . $qs : '';
    return '<input type="hidden" name="csrf" value="' . e($csrf) . '"><input type="hidden" name="back" value="' . e($back) . '">';
}
function url(array $p = []): string {
    $p = array_filter($p, fn($v) => $v !== '' && $v !== null && $v !== 0 && $v !== '0');
    return self_url() . ($p ? '?' . http_build_query($p) : '');
}
function pager(int $total, int $page, array $params): string {
    $pages = (int)ceil($total / PER_PAGE);
    if ($pages <= 1) return '';
    $h = '<nav class="pager" aria-label="صفحه‌بندی">';
    $link = function ($n, $label, $cls = '') use ($params) { return '<a class="' . $cls . '" href="' . e(url($params + ['page' => $n])) . '">' . $label . '</a>'; };
    if ($page > 1) $h .= $link($page - 1, '<i class="bi bi-chevron-right"></i>', 'nav');
    $from = max(1, $page - 2); $to = min($pages, $page + 2);
    if ($from > 1) { $h .= $link(1, fa(1)); if ($from > 2) $h .= '<span class="dots">…</span>'; }
    for ($i = $from; $i <= $to; $i++) $h .= $link($i, fa($i), $i === $page ? 'active' : '');
    if ($to < $pages) { if ($to < $pages - 1) $h .= '<span class="dots">…</span>'; $h .= $link($pages, fa($pages)); }
    if ($page < $pages) $h .= $link($page + 1, '<i class="bi bi-chevron-left"></i>', 'nav');
    return $h . '</nav>';
}

function render_layout(string $title, string $active, string $content, string $sub = ''): void {
    global $conn, $csrf, $LOGO_URI;
    $newInv = (int)db_val($conn, "SELECT COUNT(*) FROM invoices WHERE COALESCE(status,'new') = 'new'");
    $pendApt = (int)db_val($conn, "SELECT COUNT(*) FROM appointments WHERE (status IS NULL OR status = '' OR status = 'pending') AND appointment_date >= CURDATE()");
    $flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
    $nav = [
        ['dashboard',    'bi-speedometer2',      'داشبورد',          0],
        ['invoices',     'bi-receipt-cutoff',    'پیش‌فاکتورها',      $newInv],
        ['appointments', 'bi-calendar2-check',   'رزروهای مشاوره',    $pendApt],
        ['customers',    'bi-people-fill',       'مشتریان',          0],
        ['catalog',      'bi-box-seam-fill',     'کاتالوگ محصولات',  0],
        ['notifications','bi-bell-fill',         'اعلان‌ها (پیامک)',   0],
        ['site',         'bi-sliders',           'تنظیمات سایت',      0],
        ['settings',     'bi-shield-lock-fill',  'رمز و امنیت',      0],
    ];
    [$jy, $jm, $jd] = gregorian_to_jalali((int)date('Y'), (int)date('m'), (int)date('d'));
    $today = J_WEEKDAYS[(int)date('w')] . '، ' . fa($jd) . ' ' . J_MONTHS[$jm] . ' ' . fa($jy);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow, noarchive">
<meta name="theme-color" content="#0b0b0b">
<title><?php echo e($title); ?> | پنل مدیریت EVAN</title>
<link href="https://cdn.jsdelivr.net/gh/rastinfar/vazirmatn-font@v33.003/Vazirmatn-font-face.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<style>
:root{--bg:#0b0b0b;--panel:#141414;--panel2:#1a1a1a;--line:#262626;--line2:#333;--tx:#f3f4f6;--mut:#9ca3af;--amber:#f59e0b;--amber2:#d97706;--green:#10b981;--red:#ef4444;--blue:#3b82f6;--r:16px;--side:268px}
*{box-sizing:border-box}html{-webkit-text-size-adjust:100%}
body{margin:0;font-family:'Vazirmatn',sans-serif;background:radial-gradient(900px 500px at 90% -10%,rgba(245,158,11,.10),transparent 60%),var(--bg);color:var(--tx);font-size:14px;line-height:1.8;min-height:100vh}
a{color:inherit;text-decoration:none}button,input,select,textarea{font-family:inherit;font-size:inherit}
.app{display:flex;min-height:100vh}
/* ---- سایدبار ---- */
.side{position:fixed;inset:0 0 0 auto;width:var(--side);z-index:60;display:flex;flex-direction:column;background:linear-gradient(180deg,#171717,#101010);border-left:1px solid var(--line);padding:18px 14px;transition:transform .3s}
.brand{display:flex;align-items:center;gap:12px;padding:6px 8px 18px;border-bottom:1px solid var(--line);margin-bottom:14px}
.brand .logo{width:46px;height:46px;border-radius:50%;flex:none;background:#121212 url("<?php echo $LOGO_URI; ?>") center/cover no-repeat;box-shadow:0 0 0 3px #1a1a1a,0 0 0 4px rgba(255,255,255,.12)}
.brand b{display:block;font-size:15px;font-weight:800;line-height:1.5}.brand span{display:block;font-size:11px;color:var(--mut)}
.nav{display:flex;flex-direction:column;gap:4px;flex:1;overflow-y:auto}
.nav a{display:flex;align-items:center;gap:12px;padding:11px 14px;border-radius:13px;color:#cbd0d8;font-weight:600;transition:background .2s,color .2s;border:1px solid transparent}
.nav a i{font-size:18px;color:var(--mut);transition:color .2s}
.nav a:hover{background:rgba(255,255,255,.05);color:#fff}
.nav a.on{background:linear-gradient(135deg,rgba(245,158,11,.18),rgba(245,158,11,.06));border-color:rgba(245,158,11,.4);color:#fff}
.nav a.on i{color:var(--amber)}
.nav .cnt{margin-inline-start:auto;min-width:22px;height:22px;padding:0 7px;border-radius:999px;background:linear-gradient(135deg,#fbbf24,#d97706);color:#1a1200;font-size:11px;font-weight:800;display:inline-flex;align-items:center;justify-content:center}
.side-foot{border-top:1px solid var(--line);padding-top:14px;display:flex;flex-direction:column;gap:8px}
.side-foot a,.side-foot button{display:flex;align-items:center;gap:10px;width:100%;padding:10px 14px;border-radius:12px;color:#cbd0d8;background:rgba(255,255,255,.04);border:1px solid var(--line);cursor:pointer;font-weight:600}
.side-foot a:hover{border-color:rgba(245,158,11,.5);color:#fff}.side-foot button:hover{background:rgba(239,68,68,.18);border-color:rgba(239,68,68,.5);color:#fff}
.main{flex:1;margin-inline-start:var(--side);min-width:0;padding:0 28px 40px}
.topbar{position:sticky;top:0;z-index:40;display:flex;align-items:center;gap:14px;padding:14px 0;margin-bottom:6px;background:linear-gradient(180deg,var(--bg) 70%,transparent)}
.burger{display:none;width:42px;height:42px;border-radius:12px;background:var(--panel2);border:1px solid var(--line);color:#fff;font-size:20px;cursor:pointer}
.search{flex:1;max-width:460px;position:relative}
.search input{width:100%;height:44px;padding:0 44px 0 14px;border-radius:14px;background:var(--panel);border:1px solid var(--line);color:#fff;outline:none;transition:border-color .2s,box-shadow .2s}
.search input:focus{border-color:var(--amber);box-shadow:0 0 0 4px rgba(245,158,11,.14)}
.search i{position:absolute;right:15px;top:50%;transform:translateY(-50%);color:var(--mut)}
.today{margin-inline-start:auto;color:var(--mut);font-size:12.5px;white-space:nowrap}
.page-head{display:flex;align-items:flex-end;justify-content:space-between;gap:14px;flex-wrap:wrap;margin:6px 0 20px}
.page-head h1{margin:0;font-size:22px;font-weight:800;line-height:1.5}.page-head p{margin:2px 0 0;color:var(--mut);font-size:13px}
.actions{display:flex;gap:8px;flex-wrap:wrap}
/* ---- کارت و دکمه ---- */
.card{background:linear-gradient(180deg,var(--panel2),var(--panel));border:1px solid var(--line);border-radius:var(--r);padding:18px;margin-bottom:18px}
.card>h2,.card-h{margin:0 0 14px;font-size:15px;font-weight:800;display:flex;align-items:center;gap:9px;line-height:1.6}
.card>h2 i,.card-h i{color:var(--amber)}
.card-h{justify-content:space-between}.card-h .l{display:flex;align-items:center;gap:9px}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:9px 16px;border-radius:12px;border:1px solid var(--line2);background:var(--panel2);color:#fff;cursor:pointer;font-weight:700;font-size:13px;transition:all .2s;white-space:nowrap;min-height:40px}
.btn:hover{border-color:rgba(245,158,11,.55);background:rgba(245,158,11,.1)}
.btn.pri{background:linear-gradient(135deg,#fbbf24,#f59e0b 55%,#d97706);color:#1a1200;border:none;box-shadow:0 8px 20px rgba(245,158,11,.28)}
.btn.pri:hover{box-shadow:0 10px 26px rgba(245,158,11,.45)}
.btn.danger{color:#fca5a5}.btn.danger:hover{background:rgba(239,68,68,.16);border-color:rgba(239,68,68,.55);color:#fff}
.btn.sm{padding:6px 11px;min-height:34px;font-size:12px;border-radius:10px}
.btn.ico{width:36px;height:36px;padding:0;min-height:0;border-radius:10px}
.badge{display:inline-flex;align-items:center;gap:6px;padding:3px 11px;border-radius:999px;font-size:11.5px;font-weight:700;white-space:nowrap;border:1px solid transparent}
.badge.ok{color:#6ee7b7;background:rgba(16,185,129,.13);border-color:rgba(16,185,129,.35)}
.badge.warn{color:#fcd34d;background:rgba(245,158,11,.13);border-color:rgba(245,158,11,.35)}
.badge.bad{color:#fca5a5;background:rgba(239,68,68,.13);border-color:rgba(239,68,68,.35)}
.badge.info{color:#93c5fd;background:rgba(59,130,246,.13);border-color:rgba(59,130,246,.35)}
.badge.accent{color:#1a1200;background:linear-gradient(135deg,#fbbf24,#f59e0b);}
.badge.mut{color:var(--mut);background:rgba(255,255,255,.05);border-color:var(--line2)}
/* ---- گرید و آمار ---- */
.grid{display:grid;gap:16px}.g4{grid-template-columns:repeat(4,1fr)}.g3{grid-template-columns:repeat(3,1fr)}.g2{grid-template-columns:1.6fr 1fr}.g2e{grid-template-columns:1fr 1fr}
.stat{position:relative;overflow:hidden;padding:18px;border-radius:var(--r);background:linear-gradient(180deg,var(--panel2),var(--panel));border:1px solid var(--line);display:flex;gap:14px;align-items:center;color:inherit}
a.stat:hover{border-color:rgba(245,158,11,.5)}
.stat .ic{flex:none;width:50px;height:50px;border-radius:15px;display:flex;align-items:center;justify-content:center;font-size:23px;background:rgba(245,158,11,.14);color:var(--amber)}
.stat.g .ic{background:rgba(16,185,129,.14);color:var(--green)}.stat.b .ic{background:rgba(59,130,246,.14);color:var(--blue)}.stat.r .ic{background:rgba(239,68,68,.14);color:var(--red)}
.stat b{display:block;font-size:22px;font-weight:800;line-height:1.4}.stat span{display:block;color:var(--mut);font-size:12.5px}.stat small{display:block;color:#6b7280;font-size:11px}
/* ---- فیلتر ---- */
.filters{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:16px}
.filters input,.filters select,.fld input,.fld select,.fld textarea{background:var(--panel);border:1px solid var(--line2);color:#fff;border-radius:12px;padding:0 14px;height:42px;outline:none;transition:border-color .2s,box-shadow .2s}
.filters input:focus,.filters select:focus,.fld input:focus,.fld select:focus,.fld textarea:focus{border-color:var(--amber);box-shadow:0 0 0 4px rgba(245,158,11,.14)}
.filters input[type=search]{min-width:230px;flex:1}.filters select option,.fld select option{background:#1a1a1a}
.chips{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px}
.chip{display:inline-flex;align-items:center;gap:8px;padding:7px 14px;border-radius:999px;background:var(--panel);border:1px solid var(--line2);color:#cbd0d8;font-weight:600;font-size:12.5px;transition:all .2s}
.chip:hover{border-color:rgba(245,158,11,.5);color:#fff}.chip.on{background:rgba(245,158,11,.16);border-color:rgba(245,158,11,.6);color:#fff}
.chip em{font-style:normal;font-size:11px;padding:0 7px;border-radius:999px;background:rgba(255,255,255,.08);line-height:1.7}
/* ---- جدول ---- */
.tbl-wrap{overflow-x:auto;border:1px solid var(--line);border-radius:var(--r);background:var(--panel)}
table.tbl{width:100%;border-collapse:collapse;min-width:640px}
.tbl th{padding:13px 14px;text-align:right;font-size:12px;font-weight:700;color:var(--mut);background:#171717;border-bottom:1px solid var(--line);white-space:nowrap}
.tbl td{padding:13px 14px;border-bottom:1px solid var(--line);vertical-align:middle}
.tbl tr:last-child td{border-bottom:none}.tbl tbody tr:hover td{background:rgba(255,255,255,.025)}
.tbl .who b{display:block;font-weight:700}.tbl .who span{color:var(--mut);font-size:12px;direction:ltr;display:inline-block}
.tbl .price{font-weight:800;color:var(--green);white-space:nowrap}
.tbl .acts{display:flex;gap:6px;justify-content:flex-end;flex-wrap:wrap}
.thumb{width:48px;height:48px;border-radius:12px;background:radial-gradient(circle at 50% 40%,#2b2b2b,#161616);border:1px solid var(--line2);padding:3px;display:flex;align-items:center;justify-content:center;color:var(--mut);flex:none}
.thumb img{width:100%;height:100%;object-fit:contain}
.mut{color:var(--mut)}.ltr{direction:ltr;display:inline-block}.nowrap{white-space:nowrap}
.pager{display:flex;justify-content:center;gap:6px;margin-top:16px;flex-wrap:wrap}
.pager a,.pager .dots{min-width:38px;height:38px;padding:0 10px;display:inline-flex;align-items:center;justify-content:center;border-radius:11px;background:var(--panel);border:1px solid var(--line2);color:#cbd0d8;font-weight:700}
.pager a:hover{border-color:var(--amber)}.pager a.active{background:linear-gradient(135deg,#fbbf24,#d97706);color:#1a1200;border:none}.pager .dots{background:none;border:none}
.empty{text-align:center;padding:46px 16px;color:var(--mut)}.empty i{display:block;font-size:42px;color:#3a3a3a;margin-bottom:10px}
/* ---- فرم ---- */
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}.form-grid .full{grid-column:1/-1}
.fld label{display:block;margin-bottom:6px;color:#d1d5db;font-size:12.5px;font-weight:600}.fld input,.fld select{width:100%}
.fld textarea{width:100%;min-height:96px;padding:11px 14px;height:auto;resize:vertical;line-height:1.9}
.fld small{display:block;margin-top:5px;color:var(--mut);font-size:11.5px}
.check{display:flex;align-items:center;gap:10px;padding:10px 14px;border-radius:12px;border:1px solid var(--line2);background:var(--panel);cursor:pointer}
.check input{width:18px;height:18px;accent-color:var(--amber)}
.preview{display:flex;align-items:center;gap:12px;margin-top:8px}.preview .thumb{width:84px;height:84px}
.inline-form{display:inline}
.note-box textarea{min-height:80px}
details.note{margin-top:6px}details.note summary{cursor:pointer;color:var(--mut);font-size:12px;list-style:none}details.note summary::-webkit-details-marker{display:none}details.note[open] summary{color:var(--amber)}
.kv{display:grid;grid-template-columns:auto 1fr;gap:8px 16px;font-size:13.5px}.kv dt{color:var(--mut)}.kv dd{margin:0;font-weight:600}
.zone-card{border:1px solid var(--line2);border-radius:14px;overflow:hidden;margin-bottom:12px;background:var(--panel)}
.zone-card h3{margin:0;padding:11px 14px;font-size:13.5px;background:linear-gradient(135deg,rgba(245,158,11,.14),rgba(245,158,11,.03));display:flex;align-items:center;gap:8px}
.zone-card h3 i{color:var(--amber)}
.item-row{display:flex;align-items:center;gap:12px;padding:10px 14px;border-top:1px solid var(--line)}
.item-row .nm{flex:1;min-width:0;font-weight:600}.item-row .nm small{display:block;color:var(--mut);font-weight:400;font-size:11.5px}
.item-row .qty{color:var(--mut);white-space:nowrap}.item-row .lt{font-weight:800;color:var(--green);white-space:nowrap;min-width:110px;text-align:left}
.sumbox{padding:14px;border-radius:14px;background:rgba(0,0,0,.35);border:1px solid var(--line2)}
.sumbox .r{display:flex;justify-content:space-between;padding:5px 0;color:#cbd0d8}.sumbox .r.t{border-top:1px dashed var(--line2);margin-top:6px;padding-top:10px;font-size:16px;font-weight:800;color:#fff}.sumbox .r.t b{color:var(--green)}
.alert{padding:12px 14px;border-radius:13px;font-size:13px;display:flex;gap:10px;align-items:flex-start;margin-bottom:14px}
.alert.warn{background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.4);color:#fde68a}.alert.bad{background:rgba(239,68,68,.1);border:1px solid rgba(239,68,68,.4);color:#fecaca}.alert.info{background:rgba(59,130,246,.1);border:1px solid rgba(59,130,246,.4);color:#bfdbfe}
.alert i{margin-top:3px}
.list{list-style:none;margin:0;padding:0}.list li{display:flex;align-items:center;gap:12px;padding:11px 0;border-bottom:1px solid var(--line)}.list li:last-child{border:none}
.list .grow{flex:1;min-width:0}.list .grow b{display:block;font-weight:700}.list .grow span{color:var(--mut);font-size:12px}
.bars{width:100%;height:auto;display:block}.bars text{fill:#9ca3af;font-family:inherit}
.legend{display:flex;flex-wrap:wrap;gap:8px 16px;margin-top:10px;color:#cbd0d8;font-size:12.5px}.legend i{display:inline-block;width:10px;height:10px;border-radius:3px;margin-inline-end:6px}
.prog{height:8px;border-radius:99px;background:#222;overflow:hidden;margin-top:6px}.prog span{display:block;height:100%;background:linear-gradient(90deg,#fbbf24,#d97706);border-radius:99px}
/* ---- پیام و مودال ---- */
.toast{position:fixed;top:18px;left:50%;transform:translate(-50%,-24px);z-index:200;max-width:min(92vw,460px);display:flex;align-items:center;gap:10px;padding:13px 18px;border-radius:14px;background:rgba(24,24,24,.96);backdrop-filter:blur(12px);border:1px solid var(--line2);box-shadow:0 14px 40px rgba(0,0,0,.6);opacity:0;transition:all .4s cubic-bezier(.34,1.56,.64,1);font-weight:600}
.toast.show{opacity:1;transform:translate(-50%,0)}.toast.ok{border-color:rgba(16,185,129,.55)}.toast.ok i{color:var(--green)}.toast.bad{border-color:rgba(239,68,68,.6)}.toast.bad i{color:var(--red)}
.modal{position:fixed;inset:0;z-index:300;display:flex;align-items:center;justify-content:center;padding:18px;background:rgba(0,0,0,.7);backdrop-filter:blur(4px);opacity:0;visibility:hidden;transition:opacity .2s}
.modal.show{opacity:1;visibility:visible}
.modal .box{width:100%;max-width:400px;padding:24px;border-radius:20px;background:linear-gradient(180deg,#1f1f1f,#151515);border:1px solid rgba(245,158,11,.35);box-shadow:0 30px 80px rgba(0,0,0,.65);text-align:center;transform:scale(.94);transition:transform .3s cubic-bezier(.34,1.56,.64,1)}
.modal.show .box{transform:scale(1)}.modal .box .ic{width:62px;height:62px;border-radius:50%;margin:0 auto 12px;display:flex;align-items:center;justify-content:center;font-size:28px;background:rgba(239,68,68,.14);color:var(--red);border:1.5px solid rgba(239,68,68,.45)}
.modal .box h3{margin:0 0 6px;font-size:16px}.modal .box p{margin:0 0 18px;color:var(--mut);line-height:2}.modal .row{display:flex;gap:10px}.modal .row .btn{flex:1}
.overlay{display:none}
/* ---- ریسپانسیو ---- */
@media(max-width:1100px){.g4{grid-template-columns:repeat(2,1fr)}.g2{grid-template-columns:1fr}}
@media(max-width:900px){
 .side{transform:translateX(100%);box-shadow:-20px 0 60px rgba(0,0,0,.7)}.side.open{transform:none}
 .overlay{display:block;position:fixed;inset:0;z-index:55;background:rgba(0,0,0,.6);opacity:0;visibility:hidden;transition:opacity .25s}.overlay.show{opacity:1;visibility:visible}
 .main{margin-inline-start:0;padding:0 14px 40px}.burger{display:inline-flex;align-items:center;justify-content:center}.today{display:none}
 .g3,.g2e{grid-template-columns:1fr}.form-grid{grid-template-columns:1fr}
 .search{max-width:none}
 table.tbl{min-width:0}.tbl thead{display:none}.tbl,.tbl tbody,.tbl tr,.tbl td{display:block;width:100%}
 .tbl tr{padding:12px 14px;border-bottom:1px solid var(--line2)}.tbl tr:last-child{border:none}
 .tbl td{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:6px 0;border:none;text-align:left}
 .tbl td::before{content:attr(data-label);color:var(--mut);font-size:12px;font-weight:600;flex:none;text-align:right}
 .tbl td.nolabel::before{display:none}.tbl td.nolabel{display:block}.tbl .acts{justify-content:flex-start}
 .tbl .who{text-align:left}
}
@media(max-width:560px){.g4{grid-template-columns:1fr}.page-head h1{font-size:19px}.stat b{font-size:19px}.card{padding:14px}.item-row{flex-wrap:wrap}.item-row .lt{min-width:0}}
@media print{.side,.topbar,.actions,.no-print,.overlay,.toast{display:none!important}.main{margin:0;padding:0}body{background:#fff;color:#000}.card,.zone-card,.sumbox{background:#fff;border-color:#ccc;color:#000}}
@media(prefers-reduced-motion:reduce){*{transition:none!important;animation:none!important}}
</style>
</head>
<body>
<div class="overlay" id="overlay"></div>
<div class="app">
<aside class="side" id="side">
  <div class="brand"><div class="logo" role="img" aria-label="لوگوی ایوان"></div><div><b>پنل مدیریت EVAN</b><span>سامانه هوشمندسازی ساختمان</span></div></div>
  <nav class="nav">
    <?php foreach ($nav as [$key, $icon, $label, $cnt]): ?>
      <a href="<?php echo e(url(['p' => $key])); ?>" class="<?php echo $active === $key ? 'on' : ''; ?>"><i class="bi <?php echo $icon; ?>"></i> <?php echo e($label); ?><?php if ($cnt > 0): ?><span class="cnt"><?php echo $cnt > 99 ? '۹۹+' : fa($cnt); ?></span><?php endif; ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="side-foot">
    <a href="../index.php" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-left"></i> مشاهدهٔ سایت اصلی</a>
    <form method="post"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf" value="<?php echo e($csrf); ?>"><button type="submit"><i class="bi bi-box-arrow-right"></i> خروج امن</button></form>
  </div>
</aside>
<main class="main">
  <div class="topbar">
    <button class="burger" id="burger" aria-label="منو"><i class="bi bi-list"></i></button>
    <form class="search" method="get" action="<?php echo e(self_url()); ?>"><input type="hidden" name="p" value="invoices"><i class="bi bi-search"></i><input type="search" name="q" placeholder="جستجوی سریع پیش‌فاکتور (نام، شماره تماس یا شناسه)…"></form>
    <div class="today"><i class="bi bi-calendar3"></i> <?php echo e($today); ?></div>
  </div>
  <div class="page-head"><div><h1><?php echo e($title); ?></h1><?php if ($sub !== ''): ?><p><?php echo e($sub); ?></p><?php endif; ?></div><div class="actions" id="headActions"></div></div>
  <?php echo $content; ?>
</main>
</div>

<div class="modal" id="cfm" role="dialog" aria-modal="true"><div class="box"><div class="ic"><i class="bi bi-exclamation-triangle-fill"></i></div><h3 id="cfmT">مطمئن هستید؟</h3><p id="cfmM"></p><div class="row"><button type="button" class="btn" id="cfmNo">انصراف</button><button type="button" class="btn pri" id="cfmYes">بله، انجام شود</button></div></div></div>
<?php if ($flash): ?><div class="toast <?php echo e($flash['t']); ?>" id="toast"><i class="bi <?php echo $flash['t'] === 'ok' ? 'bi-check-circle-fill' : 'bi-exclamation-octagon-fill'; ?>"></i><span><?php echo e($flash['m']); ?></span></div><?php endif; ?>

<script>
(function(){
  var side=document.getElementById('side'),ov=document.getElementById('overlay');
  function tog(o){side.classList.toggle('open',o);ov.classList.toggle('show',o)}
  document.getElementById('burger').addEventListener('click',function(){tog(!side.classList.contains('open'))});
  ov.addEventListener('click',function(){tog(false)});
  var t=document.getElementById('toast');if(t){setTimeout(function(){t.classList.add('show')},80);setTimeout(function(){t.classList.remove('show')},4800)}
  // تأیید عملیات خطرناک با پنجرهٔ زیبا (به‌جای پنجرهٔ مرورگر)
  var cfm=document.getElementById('cfm'),pending=null;
  function ask(msg,title,ok){document.getElementById('cfmM').textContent=msg;document.getElementById('cfmT').textContent=title||'مطمئن هستید؟';document.getElementById('cfmYes').textContent=ok||'بله، انجام شود';pending=true;cfm.classList.add('show')}
  document.addEventListener('submit',function(e){var f=e.target;if(f.hasAttribute('data-confirm')&&!f._ok){e.preventDefault();ask(f.getAttribute('data-confirm'),f.getAttribute('data-title'),f.getAttribute('data-ok'));pending=f}});
  document.getElementById('cfmYes').addEventListener('click',function(){cfm.classList.remove('show');if(pending&&pending.tagName==='FORM'){pending._ok=true;pending.submit()}pending=null});
  document.getElementById('cfmNo').addEventListener('click',function(){cfm.classList.remove('show');pending=null});
  cfm.addEventListener('click',function(e){if(e.target===cfm){cfm.classList.remove('show');pending=null}});
  document.addEventListener('keydown',function(e){if(e.key==='Escape'){cfm.classList.remove('show');tog(false)}});
  // کپی شماره تماس
  document.addEventListener('click',function(e){var b=e.target.closest('[data-copy]');if(!b)return;var v=b.getAttribute('data-copy');(navigator.clipboard?navigator.clipboard.writeText(v):Promise.reject()).catch(function(){var a=document.createElement('textarea');a.value=v;document.body.appendChild(a);a.select();document.execCommand('copy');a.remove()});var i=b.querySelector('i');if(i){var o=i.className;i.className='bi bi-check2';setTimeout(function(){i.className=o},1200)}});
  // فیلترهای خودکار
  document.querySelectorAll('select[data-auto]').forEach(function(s){s.addEventListener('change',function(){s.form.submit()})});
  // پیش‌نمایش تصویر
  document.querySelectorAll('input[type=file][data-preview]').forEach(function(f){f.addEventListener('change',function(){var t=document.getElementById(f.getAttribute('data-preview'));if(!t||!f.files[0])return;t.innerHTML='<img alt="" src="'+URL.createObjectURL(f.files[0])+'">'})});
  // دکمه‌های بالای صفحه (منتقل‌شده از محتوا)
  var ha=document.getElementById('headActions'),src=document.getElementById('pageActions');if(ha&&src){while(src.firstChild)ha.appendChild(src.firstChild);src.remove()}
})();
</script>
</body>
</html>
<?php
}

// =====================================================================
//  تنظیمات سایت: درصد نصب، رزرو مشاوره، متن‌ها و شرایط پیش‌فاکتور
//  (مقادیر در جدول admin_settings با پیشوند site. ذخیره می‌شوند و سایت اصلی آن‌ها را می‌خواند)
// =====================================================================

function site_groups(): array {
    return [
        'pricing' => ['title' => 'قیمت‌گذاری', 'icon' => 'bi-percent', 'desc' => 'روی ماشین‌حساب، پیش‌فاکتور چاپی و همهٔ متن‌هایی که درصد نصب را نشان می‌دهند اعمال می‌شود.', 'fields' => [
            ['key' => 'install_percent', 'type' => 'number', 'label' => 'درصد هزینهٔ نصب و راه‌اندازی', 'default' => '10', 'min' => 0, 'max' => 50, 'hint' => 'عدد بین ۰ تا ۵۰ (۱۰ یعنی ۱۰٪ مبلغ تجهیزات).'],
        ]],
        'booking' => ['title' => 'رزرو مشاوره', 'icon' => 'bi-calendar2-check', 'desc' => 'ظرفیت، ساعت‌ها و روزهای تعطیل؛ هم در تقویم رزرو سایت و هم در اعتبارسنجی سرور اعمال می‌شود.', 'fields' => [
            ['key' => 'apt_capacity', 'type' => 'number', 'label' => 'ظرفیت هر ساعت (نفر)', 'default' => '3', 'min' => 1, 'max' => 50, 'hint' => 'حداکثر تعداد رزرو فعال در هر بازهٔ زمانی.'],
            ['key' => 'apt_days_ahead', 'type' => 'number', 'label' => 'رزرو تا چند روز آینده', 'default' => '14', 'min' => 1, 'max' => 60, 'hint' => 'تعداد روزهایی که در تقویم نمایش داده می‌شود.'],
            ['key' => 'apt_start', 'type' => 'number', 'label' => 'ساعت شروع مشاوره', 'default' => '9', 'min' => 0, 'max' => 22, 'hint' => 'مثلاً ۹ یعنی ساعت ۰۹:۰۰.'],
            ['key' => 'apt_end', 'type' => 'number', 'label' => 'آخرین ساعت مشاوره', 'default' => '17', 'min' => 1, 'max' => 23, 'hint' => 'آخرین بازهٔ قابل رزرو (مثلاً ۱۷ یعنی ۱۷:۰۰).'],
            ['key' => 'apt_step', 'type' => 'select', 'label' => 'فاصلهٔ بازه‌ها', 'default' => '60', 'options' => ['60' => 'هر ۶۰ دقیقه', '30' => 'هر ۳۰ دقیقه'], 'hint' => ''],
            ['key' => 'apt_closed_days', 'type' => 'days', 'label' => 'روزهای تعطیل', 'default' => '5', 'hint' => 'در روزهای تیک‌خورده رزرو انجام نمی‌شود.'],
            ['key' => 'apt_success_msg', 'type' => 'textarea', 'label' => 'پیام موفقیت رزرو', 'default' => 'رزرو شما با موفقیت ثبت شد! همکاران ما به‌زودی با شما تماس خواهند گرفت.', 'max' => 250, 'rows' => 2, 'full' => true, 'hint' => ''],
        ]],
        'identity' => ['title' => 'عنوان‌ها و هویت سایت', 'icon' => 'bi-fonts', 'desc' => 'نام برند، عنوان صفحه و متن بالای سایت.', 'fields' => [
            ['key' => 'site_title', 'type' => 'text', 'label' => 'عنوان تب مرورگر', 'default' => 'سامانه هوشمند BMS | برآورد آنلاین قیمت', 'max' => 120, 'full' => true],
            ['key' => 'brand_name', 'type' => 'text', 'label' => 'نام برند (نوار بالا و منو)', 'default' => 'BMS هوشمند', 'max' => 40],
            ['key' => 'brand_tag_top', 'type' => 'text', 'label' => 'زیرعنوان نوار بالا', 'default' => 'برآورد آنلاین قیمت', 'max' => 50],
            ['key' => 'brand_tag_side', 'type' => 'text', 'label' => 'زیرعنوان منوی کشویی', 'default' => 'هوشمندسازی ساختمان', 'max' => 50],
            ['key' => 'hero_title', 'type' => 'text', 'label' => 'تیتر اصلی صفحه', 'default' => 'سامانه جامع هوشمندسازی ساختمان (BMS)', 'max' => 120, 'full' => true],
            ['key' => 'hero_sub', 'type' => 'text', 'label' => 'متن زیر تیتر', 'default' => 'ماشین‌حساب آنلاین برآورد هزینه و انتخاب تجهیزات هوشمند', 'max' => 200, 'full' => true],
        ]],
        'footer' => ['title' => 'فوتر و اطلاعات تماس', 'icon' => 'bi-telephone-fill', 'desc' => 'متن‌ها و راه‌های ارتباطی پایین صفحه. آیکون شبکه‌های اجتماعی فقط وقتی نمایش داده می‌شود که لینکش را وارد کرده باشید.', 'fields' => [
            ['key' => 'footer_brand', 'type' => 'text', 'label' => 'نام شرکت در فوتر', 'default' => 'سامانه هوشمند BMS', 'max' => 60],
            ['key' => 'footer_copy', 'type' => 'text', 'label' => 'نام در خط کپی‌رایت', 'default' => 'سامانه هوشمندسازی ساختمان', 'max' => 60],
            ['key' => 'footer_about', 'type' => 'textarea', 'label' => 'توضیح کوتاه دربارهٔ شرکت', 'default' => 'ارائه‌دهنده راهکارهای هوشمندسازی ساختمان، امنیت و مدیریت انرژی با کیفیت اجرای حرفه‌ای و پشتیبانی تخصصی.', 'max' => 400, 'rows' => 3, 'full' => true],
            ['key' => 'contact_phone', 'type' => 'text', 'label' => 'شمارهٔ تماس', 'default' => '۰۲۱-۰۰۰۰۰۰۰۰', 'max' => 40, 'hint' => 'همین شماره روی آیکون تلفن هم قرار می‌گیرد.'],
            ['key' => 'contact_email', 'type' => 'email', 'label' => 'ایمیل', 'default' => 'info@example.com', 'max' => 80],
            ['key' => 'contact_address', 'type' => 'text', 'label' => 'آدرس', 'default' => 'مشهد، ایران', 'max' => 160],
            ['key' => 'contact_hours', 'type' => 'text', 'label' => 'ساعات کاری (نمایشی)', 'default' => 'شنبه تا پنجشنبه، ۹ تا ۱۸', 'max' => 80],
            ['key' => 'footer_credit', 'type' => 'text', 'label' => 'خط پایین فوتر', 'default' => 'طراحی و توسعه اختصاصی', 'max' => 80, 'full' => true],
            ['key' => 'social_instagram', 'type' => 'url', 'label' => 'لینک اینستاگرام', 'default' => '', 'max' => 200, 'hint' => 'مثلاً https://instagram.com/evan'],
            ['key' => 'social_telegram', 'type' => 'url', 'label' => 'لینک تلگرام', 'default' => '', 'max' => 200, 'hint' => 'مثلاً https://t.me/evan'],
            ['key' => 'social_whatsapp', 'type' => 'url', 'label' => 'واتس‌اپ (لینک یا شماره)', 'default' => '', 'max' => 200, 'hint' => 'می‌توانید شمارهٔ موبایل مثل 09123456789 را هم بنویسید.'],
        ]],
        'invoice' => ['title' => 'شرایط و توضیحات پیش‌فاکتور', 'icon' => 'bi-file-earmark-text-fill', 'desc' => 'هر خط یک بند در پیش‌فاکتور چاپی است. به‌جای درصد نصب بنویسید {install} تا خودکار از بخش قیمت‌گذاری پر شود.', 'fields' => [
            ['key' => 'invoice_terms', 'type' => 'textarea', 'label' => 'بندهای شرایط (هر خط یک بند)', 'default' => DEFAULT_TERMS, 'max' => 2000, 'rows' => 8, 'full' => true, 'hint' => 'حداکثر ۱۲ بند.'],
        ]],
    ];
}
function site_load(mysqli $c): array {
    $out = [];
    foreach (db_all($c, "SELECT skey, svalue FROM admin_settings WHERE skey LIKE 'site.%'") as $r) $out[substr($r['skey'], 5)] = (string)$r['svalue'];
    return $out;
}
function site_val(array $stored, array $f): string {
    return (isset($stored[$f['key']]) && $stored[$f['key']] !== '') ? $stored[$f['key']] : (string)$f['default'];
}
function site_pct(mysqli $c): int {
    $v = setting_get($c, 'site.install_percent', '10');
    return max(0, min(50, (int)$v));
}
function site_capacity(mysqli $c): int { return max(1, min(50, (int)setting_get($c, 'site.apt_capacity', '3'))); }

// اعتبارسنجی و ذخیرهٔ یک یا چند گروه؛ خروجی: [خطاها]
function site_save(mysqli $c, array $groupKeys): array {
    $groups = site_groups(); $errors = []; $toSave = [];
    foreach ($groupKeys as $g) {
        if (!isset($groups[$g])) continue;
        foreach ($groups[$g]['fields'] as $f) {
            $k = $f['key']; $label = $f['label']; $t = $f['type'];
            $raw = $t === 'days' ? '' : (string)($_POST[$k] ?? '');
            if ($t === 'textarea') $raw = str_replace(["\r\n", "\r"], "\n", $raw);
            $raw = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $raw));
            $val = $raw;
            switch ($t) {
                case 'number':
                    $n = num_in($raw);
                    if ($raw === '' || $n < $f['min'] || $n > $f['max']) { $errors[] = "«{$label}» باید عددی بین " . fa($f['min']) . ' تا ' . fa($f['max']) . ' باشد.'; continue 2; }
                    $val = (string)$n; break;
                case 'select':
                    if (!isset($f['options'][$raw])) { $errors[] = "«{$label}» نامعتبر است."; continue 2; }
                    $val = $raw; break;
                case 'days':
                    $sel = array_values(array_unique(array_filter(array_map('intval', (array)($_POST[$k] ?? [])), fn($d) => $d >= 1 && $d <= 7)));
                    if (count($sel) >= 7) { $errors[] = 'حداقل یک روز هفته باید باز باشد.'; continue 2; }
                    sort($sel); $val = $sel ? implode(',', $sel) : '0'; break;
                case 'email':
                    if ($raw !== '' && !filter_var($raw, FILTER_VALIDATE_EMAIL)) { $errors[] = "«{$label}» معتبر نیست."; continue 2; }
                    break;
                case 'url':
                    if ($raw !== '') {
                        if ($k === 'social_whatsapp' && preg_match('/^[\d۰-۹+\s\-]{8,16}$/u', $raw)) { $val = wa_link(strtr($raw, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9'])); }
                        elseif (!preg_match('#^https?://[^\s<>"\']+$#i', $raw)) { $errors[] = "«{$label}» باید با https:// شروع شود."; continue 2; }
                    }
                    break;
                case 'textarea':
                case 'text':
                    break;
            }
            if (isset($f['max']) && s_len($val) > $f['max'] && $t !== 'days') { $errors[] = "«{$label}» بیش از " . fa($f['max']) . ' کاراکتر است.'; continue; }
            if ($k === 'invoice_terms') {
                $lines = array_values(array_filter(array_map('trim', explode("\n", $val)), fn($l) => $l !== ''));
                if (count($lines) > 12) { $errors[] = 'شرایط پیش‌فاکتور حداکثر ۱۲ بند می‌تواند داشته باشد.'; continue; }
                foreach ($lines as $l) if (s_len($l) > 220) { $errors[] = 'هر بند شرایط حداکثر ۲۲۰ کاراکتر باشد.'; continue 2; }
                $val = implode("\n", $lines);
            }
            $toSave[$k] = [$val, (string)$f['default']];
        }
    }
    // ارتباط بین ساعت شروع و پایان
    $posted = fn($k, $d) => isset($toSave[$k]) ? (int)$toSave[$k][0] : (int)setting_get($c, 'site.' . $k, (string)$d);
    if (isset($toSave['apt_start']) || isset($toSave['apt_end'])) {
        if ($posted('apt_end', 17) <= $posted('apt_start', 9)) $errors[] = 'آخرین ساعت مشاوره باید بعد از ساعت شروع باشد.';
    }
    if ($errors) return $errors;
    foreach ($toSave as $k => [$val, $def]) {
        if ($val === '' || $val === $def) db_exec($c, "DELETE FROM admin_settings WHERE skey = ?", 's', ['site.' . $k]);   // برگشت به پیش‌فرض
        else setting_set($c, 'site.' . $k, $val);
    }
    return [];
}
function site_reset(mysqli $c, string $group): bool {
    $groups = site_groups(); if (!isset($groups[$group])) return false;
    foreach ($groups[$group]['fields'] as $f) db_exec($c, "DELETE FROM admin_settings WHERE skey = ?", 's', ['site.' . $f['key']]);
    return true;
}

function page_site(mysqli $c): array {
    $stored = site_load($c); $groups = site_groups();
    $active = (string)($_GET['g'] ?? 'pricing'); if (!isset($groups[$active])) $active = 'pricing';
    ob_start(); ?>
    <div class="chips"><?php foreach ($groups as $gk => $g): ?><a class="chip <?php echo $gk === $active ? 'on' : ''; ?>" href="<?php echo e(url(['p' => 'site', 'g' => $gk])); ?>"><i class="bi <?php echo $g['icon']; ?>"></i> <?php echo e($g['title']); ?></a><?php endforeach; ?></div>
    <?php $g = $groups[$active]; ?>
    <div class="alert info"><i class="bi bi-info-circle-fill"></i><div><?php echo e($g['desc']); ?> تغییرات بعد از ذخیره، همان لحظه روی سایت اعمال می‌شود. اگر یک فیلد را خالی بگذارید یا «بازگردانی پیش‌فرض» را بزنید، مقدار اصلی سایت برمی‌گردد.</div></div>
    <form method="post" class="card" id="siteForm"><input type="hidden" name="action" value="site_save"><input type="hidden" name="group" value="<?php echo e($active); ?>"><?php echo csrf_field(); ?>
      <h2><i class="bi <?php echo $g['icon']; ?>"></i> <?php echo e($g['title']); ?></h2>
      <div class="form-grid">
      <?php foreach ($g['fields'] as $f): $v = site_val($stored, $f); $full = !empty($f['full']); ?>
        <div class="fld <?php echo $full ? 'full' : ''; ?>">
          <?php if ($f['type'] === 'days'):
              $closed = $v === '0' ? [] : array_map('intval', explode(',', $v)); ?>
            <label><?php echo e($f['label']); ?></label>
            <div style="display:flex;flex-wrap:wrap;gap:8px"><?php foreach (WEEK_ORDER as $n => $nm): ?><label class="check" style="margin:0"><input type="checkbox" name="<?php echo $f['key']; ?>[]" value="<?php echo $n; ?>" <?php echo in_array($n, $closed, true) ? 'checked' : ''; ?>> <?php echo e($nm); ?></label><?php endforeach; ?></div>
          <?php elseif ($f['type'] === 'select'): ?>
            <label><?php echo e($f['label']); ?></label><select name="<?php echo $f['key']; ?>" id="f_<?php echo $f['key']; ?>"><?php foreach ($f['options'] as $ov => $ol): ?><option value="<?php echo e($ov); ?>" <?php echo (string)$v === (string)$ov ? 'selected' : ''; ?>><?php echo e($ol); ?></option><?php endforeach; ?></select>
          <?php elseif ($f['type'] === 'textarea'): ?>
            <label><?php echo e($f['label']); ?></label><textarea name="<?php echo $f['key']; ?>" rows="<?php echo (int)($f['rows'] ?? 3); ?>" maxlength="<?php echo (int)$f['max']; ?>"><?php echo e($v); ?></textarea>
          <?php else: ?>
            <label><?php echo e($f['label']); ?></label><input type="<?php echo $f['type'] === 'number' ? 'text' : ($f['type'] === 'email' ? 'email' : 'text'); ?>" name="<?php echo $f['key']; ?>" id="f_<?php echo $f['key']; ?>" value="<?php echo e($v); ?>" <?php echo isset($f['max']) ? 'maxlength="' . (int)$f['max'] . '"' : ''; ?> <?php echo in_array($f['type'], ['number', 'url', 'email'], true) ? 'inputmode="' . ($f['type'] === 'number' ? 'numeric' : 'url') . '" dir="ltr" style="text-align:right"' : ''; ?> <?php echo $f['default'] === '' ? 'placeholder="خالی = نمایش داده نمی‌شود"' : ''; ?>>
          <?php endif; ?>
          <?php if (!empty($f['hint'])): ?><small><?php echo e($f['hint']); ?></small><?php endif; ?>
        </div>
      <?php endforeach; ?>
      </div>

      <?php if ($active === 'pricing'): ?>
        <div class="sumbox" style="margin-top:16px"><div class="r"><span>مثال: جمع تجهیزات</span><span>۱۰٬۰۰۰٬۰۰۰ تومان</span></div><div class="r"><span>هزینهٔ نصب (<span id="pvPct"></span>٪)</span><span id="pvInst"></span></div><div class="r t"><span>مبلغ نهایی مشتری</span><b id="pvTotal"></b></div></div>
        <script>(function(){var i=document.getElementById('f_install_percent');function fa(s){return String(s).replace(/\d/g,function(d){return '۰۱۲۳۴۵۶۷۸۹'[d]})}function nf(n){return fa(Math.round(n).toLocaleString('en-US').replace(/,/g,'٬'))}function up(){var p=parseInt(String(i.value).replace(/[۰-۹]/g,function(d){return d.charCodeAt(0)-1776}),10);if(isNaN(p)||p<0||p>50)p=0;document.getElementById('pvPct').textContent=fa(p);document.getElementById('pvInst').textContent=nf(10000000*p/100)+' تومان';document.getElementById('pvTotal').textContent=nf(10000000*(1+p/100))+' تومان'}i.addEventListener('input',up);up()})()</script>
      <?php elseif ($active === 'booking'): ?>
        <div class="card" style="margin:16px 0 0;background:rgba(0,0,0,.25)"><div class="card-h"><span class="l"><i class="bi bi-eye-fill"></i> پیش‌نمایش بازه‌های رزرو</span></div><div id="slotPrev" class="chips" style="margin:0"></div><small class="mut" id="slotInfo"></small></div>
        <script>(function(){var s=document.getElementById('f_apt_start'),e=document.getElementById('f_apt_end'),st=document.getElementById('f_apt_step'),cap=document.getElementById('f_apt_capacity');function fa(x){return String(x).replace(/\d/g,function(d){return '۰۱۲۳۴۵۶۷۸۹'[d]})}function n(el){return parseInt(String(el.value).replace(/[۰-۹]/g,function(d){return d.charCodeAt(0)-1776}),10)}function up(){var a=n(s),b=n(e),step=parseInt(st.value,10)||60,box=document.getElementById('slotPrev'),info=document.getElementById('slotInfo');box.innerHTML='';if(isNaN(a)||isNaN(b)||b<=a){info.textContent='آخرین ساعت باید بعد از ساعت شروع باشد.';return}var c=0;for(var m=a*60;m<=b*60;m+=step){var h=Math.floor(m/60),mm=m%60,sp=document.createElement('span');sp.className='chip';sp.textContent=fa(('0'+h).slice(-2)+':'+('0'+mm).slice(-2));box.appendChild(sp);c++}var cp=n(cap);info.textContent=fa(c)+' بازه در هر روز'+(isNaN(cp)?'':' × ظرفیت '+fa(cp)+' نفر = تا '+fa(c*cp)+' رزرو در روز')}[s,e,st,cap].forEach(function(x){x.addEventListener('input',up);x.addEventListener('change',up)});up()})()</script>
      <?php endif; ?>
      <div class="actions" style="margin-top:18px"><button class="btn pri" type="submit"><i class="bi bi-save-fill"></i> ذخیره و اعمال روی سایت</button>
        <button class="btn danger" type="submit" form="resetForm" data-reset="1"><i class="bi bi-arrow-counterclockwise"></i> بازگردانی پیش‌فرض این بخش</button></div>
    </form>
    <form method="post" id="resetForm" data-confirm="همهٔ مقدارهای این بخش به حالت پیش‌فرض سایت برمی‌گردد."><input type="hidden" name="action" value="site_reset"><input type="hidden" name="group" value="<?php echo e($active); ?>"><?php echo csrf_field(); ?></form>
    <?php
    return ['تنظیمات سایت', 'site', ob_get_clean(), 'درصد نصب، رزرو مشاوره، متن‌ها و شرایط پیش‌فاکتور'];
}

// =====================================================================
//  اعلان‌ها (پیامک): سرویس‌دهنده، گیرنده‌ها، متن پیام‌ها و گزارش ارسال
// =====================================================================
function sms_lib_ready(): bool { return function_exists('bms_notify'); }

function sms_save_provider(mysqli $c): array {
    $errors = [];
    $prov = (string)($_POST['provider'] ?? 'kavenegar');
    if (!isset(BMS_SMS_PROVIDERS[$prov])) $errors[] = 'سرویس‌دهندهٔ پیامک نامعتبر است.';
    $key = trim((string)($_POST['api_key'] ?? ''));
    if ($key !== '' && !preg_match('/^[A-Za-z0-9_\-\.=+\/]{8,200}$/', $key)) $errors[] = 'کلید API فقط می‌تواند شامل حروف انگلیسی، عدد و علامت‌های ساده باشد.';
    $user = text_in('username', 80); $pass = (string)($_POST['password'] ?? '');
    if (strlen($pass) > 120) $errors[] = 'رمز وب‌سرویس بیش از حد طولانی است.';
    $sender = trim((string)($_POST['sender'] ?? ''));
    if ($sender !== '' && !preg_match('/^[0-9+\-]{3,20}$/', strtr($sender, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']))) $errors[] = 'شمارهٔ خط ارسال‌کننده نامعتبر است.';
    $max = num_in($_POST['max_per_hour'] ?? '40');
    if ($max < 1 || $max > 500) $errors[] = 'سقف ارسال در ساعت باید بین ۱ تا ۵۰۰ باشد.';
    if ($errors) return $errors;
    setting_set($c, 'sms.provider', $prov);
    if ($key !== '') setting_set($c, 'sms.api_key', $key);
    setting_set($c, 'sms.username', $user);
    if ($pass !== '') setting_set($c, 'sms.password', $pass);
    setting_set($c, 'sms.sender', strtr($sender, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']));
    setting_set($c, 'sms.max_per_hour', (string)$max);
    setting_set($c, 'sms.enabled', isset($_POST['enabled']) ? '1' : '0');
    setting_set($c, 'sms.on_invoice', isset($_POST['on_invoice']) ? '1' : '0');
    setting_set($c, 'sms.on_appointment', isset($_POST['on_appointment']) ? '1' : '0');
    return [];
}

function page_notifications(mysqli $c): array {
    $ready = sms_lib_ready();
    if ($ready) sms_seed_default($c);
    $cfg = $ready ? bms_sms_config($c) : ['provider' => 'kavenegar', 'api_key' => '', 'username' => '', 'password' => '', 'sender' => ''];
    $enabled = setting_get($c, 'sms.enabled', '0') === '1';
    $onInv = setting_get($c, 'sms.on_invoice', '1') === '1'; $onApt = setting_get($c, 'sms.on_appointment', '1') === '1';
    $max = setting_get($c, 'sms.max_per_hour', '40');
    $tplInv = setting_get($c, 'sms.tpl_invoice', $ready ? BMS_SMS_DEFAULT_TPL_INVOICE : ''); $tplApt = setting_get($c, 'sms.tpl_appointment', $ready ? BMS_SMS_DEFAULT_TPL_APPOINTMENT : '');
    $rec = $ready ? db_all($c, "SELECT * FROM sms_recipients ORDER BY id") : [];
    $log = $ready ? db_all($c, "SELECT * FROM sms_log ORDER BY id DESC LIMIT 30") : [];
    $activeRecipients = count(array_filter($rec, fn($r) => (int)$r['is_active'] === 1));
    $configured = $cfg['provider'] === 'melipayamak' ? ($cfg['username'] !== '' && $cfg['password'] !== '') : ($cfg['api_key'] !== '');
    $mask = $cfg['api_key'] !== '' ? '••••••••' . substr($cfg['api_key'], -4) : '';
    $sent24 = $ready ? (int)db_val($c, "SELECT COUNT(*) FROM sms_log WHERE status='sent' AND created_at > (NOW() - INTERVAL 1 DAY)") : 0;
    $fail24 = $ready ? (int)db_val($c, "SELECT COUNT(*) FROM sms_log WHERE status='failed' AND created_at > (NOW() - INTERVAL 1 DAY)") : 0;

    ob_start();
    if (!$ready): ?>
    <div class="alert bad"><i class="bi bi-exclamation-octagon-fill"></i><div><b>فایل <span class="ltr">sms_notify.php</span> پیدا نشد.</b> آن را کنار <span class="ltr">index.php</span> (ریشهٔ سایت، یک پوشه بالاتر از پوشهٔ admin) آپلود کنید و صفحه را تازه‌سازی کنید.</div></div>
    <?php else:
    $state = !$enabled ? ['warn', 'bi-bell-slash-fill', 'اعلان پیامکی خاموش است.'] : (!$configured ? ['warn', 'bi-key-fill', 'اعلان روشن است، اما کلید/اطلاعات سرویس‌دهنده هنوز وارد نشده است.'] : (!$activeRecipients ? ['warn', 'bi-person-x-fill', 'هیچ گیرندهٔ فعالی تعریف نشده است.'] : ['info', 'bi-bell-fill', 'اعلان پیامکی فعال است و برای ' . fa($activeRecipients) . ' گیرنده ارسال می‌شود.'])); ?>
    <div class="alert <?php echo $state[0]; ?>"><i class="bi <?php echo $state[1]; ?>"></i><div><?php echo e($state[2]); ?> در ۲۴ ساعت اخیر: <b><?php echo fa($sent24); ?></b> ارسال موفق، <b><?php echo fa($fail24); ?></b> ناموفق.</div></div>

    <div class="grid g2e">
    <div>
      <form method="post" class="card"><h2><i class="bi bi-broadcast-pin"></i> سرویس پیامک</h2><input type="hidden" name="action" value="sms_settings"><?php echo csrf_field(); ?>
        <div class="form-grid">
          <div class="fld full"><label class="check"><input type="checkbox" name="enabled" value="1" <?php echo $enabled ? 'checked' : ''; ?>> ارسال اعلان پیامکی روشن باشد</label></div>
          <div class="fld full"><label>سرویس‌دهندهٔ پیامک</label><select name="provider" id="smsProv"><?php foreach (BMS_SMS_PROVIDERS as $k => $n): ?><option value="<?php echo $k; ?>" <?php echo $cfg['provider'] === $k ? 'selected' : ''; ?>><?php echo e($n); ?></option><?php endforeach; ?></select><small>باید در سایت آن سرویس‌دهنده حساب و اعتبار پیامک داشته باشید.</small></div>
          <div class="fld full" data-prov="kavenegar smsir"><label>کلید API (API Key)</label><input type="password" name="api_key" autocomplete="off" dir="ltr" style="text-align:left" placeholder="<?php echo $mask !== '' ? e($mask) . ' (برای حفظ، خالی بگذارید)' : 'کلید API را وارد کنید'; ?>"><small>کلید امن ذخیره می‌شود و دوباره نمایش داده نمی‌شود.</small></div>
          <div class="fld" data-prov="melipayamak"><label>نام کاربری وب‌سرویس</label><input type="text" name="username" autocomplete="off" dir="ltr" style="text-align:left" value="<?php echo e($cfg['username']); ?>"></div>
          <div class="fld" data-prov="melipayamak"><label>رمز وب‌سرویس</label><input type="password" name="password" autocomplete="new-password" dir="ltr" style="text-align:left" placeholder="<?php echo $cfg['password'] !== '' ? '•••••••• (برای حفظ، خالی بگذارید)' : ''; ?>"></div>
          <div class="fld"><label>شمارهٔ خط ارسال‌کننده</label><input type="text" name="sender" dir="ltr" style="text-align:left" value="<?php echo e($cfg['sender']); ?>" placeholder="مثلاً 10008663"><small>شمارهٔ خط اختصاصی/اشتراکی پنل شما. در کاوه‌نگار اختیاری است.</small></div>
          <div class="fld"><label>سقف ارسال در هر ساعت</label><input type="text" name="max_per_hour" inputmode="numeric" dir="ltr" style="text-align:left" value="<?php echo e($max); ?>"><small>برای جلوگیری از مصرف اعتبار در ثبت‌های انبوه.</small></div>
          <div class="fld full"><label>پیامک برای کدام رویدادها ارسال شود؟</label><div style="display:flex;gap:10px;flex-wrap:wrap"><label class="check" style="margin:0"><input type="checkbox" name="on_invoice" value="1" <?php echo $onInv ? 'checked' : ''; ?>> ثبت پیش‌فاکتور جدید</label><label class="check" style="margin:0"><input type="checkbox" name="on_appointment" value="1" <?php echo $onApt ? 'checked' : ''; ?>> رزرو مشاورهٔ جدید</label></div></div>
        </div>
        <div class="actions" style="margin-top:16px"><button class="btn pri" type="submit"><i class="bi bi-save-fill"></i> ذخیرهٔ تنظیمات</button></div>
        <script>(function(){var s=document.getElementById('smsProv');function up(){document.querySelectorAll('[data-prov]').forEach(function(el){el.style.display=el.getAttribute('data-prov').split(' ').indexOf(s.value)>-1?'':'none'})}s.addEventListener('change',up);up()})()</script>
      </form>

      <form method="post" class="card"><h2><i class="bi bi-chat-square-text-fill"></i> متن پیام‌ها</h2><input type="hidden" name="action" value="sms_templates"><?php echo csrf_field(); ?>
        <div class="fld" style="margin-bottom:14px"><label>پیامک پیش‌فاکتور جدید</label><textarea name="tpl_invoice" id="tplI" rows="3" maxlength="300"><?php echo e($tplInv); ?></textarea><small>متغیرها: <code>{id}</code> شمارهٔ پیش‌فاکتور، <code>{name}</code> نام مشتری، <code>{phone}</code> شماره تماس، <code>{total}</code> مبلغ نهایی. <span id="cntI"></span></small></div>
        <div class="fld" style="margin-bottom:14px"><label>پیامک رزرو مشاورهٔ جدید</label><textarea name="tpl_appointment" id="tplA" rows="3" maxlength="300"><?php echo e($tplApt); ?></textarea><small>متغیرها: <code>{name}</code>، <code>{phone}</code>، <code>{date}</code> تاریخ شمسی رزرو، <code>{time}</code> ساعت. <span id="cntA"></span></small></div>
        <div class="actions"><button class="btn pri" type="submit"><i class="bi bi-save-fill"></i> ذخیرهٔ متن‌ها</button><button class="btn" type="submit" name="reset" value="1"><i class="bi bi-arrow-counterclockwise"></i> متن پیش‌فرض</button></div>
        <script>(function(){function fa(x){return String(x).replace(/\d/g,function(d){return '۰۱۲۳۴۵۶۷۸۹'[d]})}function cnt(t,o){function up(){var n=t.value.length,p=n<=70?1:Math.ceil(n/67);o.textContent='طول: '+fa(n)+' نویسه ≈ '+fa(p)+' پیامک (فارسی ۷۰ نویسه در پیامک اول)'}t.addEventListener('input',up);up()}cnt(document.getElementById('tplI'),document.getElementById('cntI'));cnt(document.getElementById('tplA'),document.getElementById('cntA'))})()</script>
      </form>
    </div>

    <div>
      <div class="card"><h2><i class="bi bi-people-fill"></i> گیرندگان پیامک <span class="badge mut"><?php echo fa(count($rec)); ?> نفر</span></h2>
        <form method="post" class="filters" style="margin-bottom:14px"><input type="hidden" name="action" value="sms_recipient_add"><?php echo csrf_field(); ?>
          <input type="text" name="name" placeholder="نام (مثلاً حسین)" maxlength="80" style="flex:1;min-width:120px">
          <input type="text" name="mobile" required inputmode="numeric" placeholder="09123456789" maxlength="14" dir="ltr" style="text-align:left;flex:1;min-width:140px">
          <button class="btn pri" type="submit"><i class="bi bi-plus-lg"></i> افزودن</button></form>
        <?php if (!$rec): echo empty_state('bi-person-plus', 'هنوز گیرنده‌ای اضافه نشده است.'); else: ?>
        <div class="tbl-wrap"><table class="tbl"><thead><tr><th>گیرنده</th><th>پیش‌فاکتور</th><th>رزرو</th><th>فعال</th><th></th></tr></thead><tbody>
        <?php foreach ($rec as $r): $rid = (int)$r['id'];
            $tg = function (string $field, int $on) use ($rid) { return mini_form('sms_recipient_toggle', $rid, ['field' => $field], $on ? '<i class="bi bi-toggle-on" style="color:var(--green);font-size:22px"></i>' : '<i class="bi bi-toggle-off" style="color:#6b7280;font-size:22px"></i>', 'btn ico', '', $on ? 'خاموش کردن' : 'روشن کردن'); }; ?>
          <tr><td data-label="گیرنده" class="who"><b><?php echo e($r['name']); ?></b><span><?php echo e($r['mobile']); ?></span></td>
          <td data-label="پیش‌فاکتور"><?php echo $tg('on_invoice', (int)$r['on_invoice']); ?></td><td data-label="رزرو"><?php echo $tg('on_appointment', (int)$r['on_appointment']); ?></td><td data-label="فعال"><?php echo $tg('is_active', (int)$r['is_active']); ?></td>
          <td class="nolabel"><div class="acts"><?php echo mini_form('sms_test', $rid, [], '<i class="bi bi-send-fill"></i> تست', 'btn sm', '', 'ارسال پیام آزمایشی'); echo mini_form('sms_recipient_delete', $rid, [], '<i class="bi bi-trash3-fill"></i>', 'btn ico danger', 'این شماره از فهرست گیرندگان حذف شود؟', 'حذف'); ?></div></td></tr>
        <?php endforeach; ?></tbody></table></div><?php endif; ?>
        <p class="mut" style="margin:12px 0 0;font-size:12px">شمارهٔ موبایل با فرمت 09xxxxxxxxx (یا +989…) وارد شود. حداکثر ۱۰ گیرنده. با دکمهٔ «تست»، یک پیام آزمایشی برای همان شماره می‌رود و نتیجه در گزارش پایین ثبت می‌شود.</p></div>

      <div class="card"><div class="card-h"><span class="l"><i class="bi bi-journal-text"></i> گزارش ارسال‌ها</span>
        <?php if ($log) echo mini_form('sms_log_clear', 0, [], '<i class="bi bi-eraser-fill"></i> پاک‌سازی', 'btn sm danger', 'گزارش ارسال پیامک‌ها پاک شود؟'); ?></div>
        <?php if (!$log): echo empty_state('bi-chat-dots', 'هنوز پیامکی ارسال نشده است.'); else: ?><ul class="list">
        <?php foreach ($log as $l): $ok = $l['status'] === 'sent'; $sk = $l['status'] === 'skipped';
            $ev = ['invoice' => 'پیش‌فاکتور', 'appointment' => 'رزرو', 'test' => 'آزمایشی'][$l['event']] ?? $l['event']; ?>
          <li><i class="bi <?php echo $ok ? 'bi-check-circle-fill' : ($sk ? 'bi-skip-forward-circle-fill' : 'bi-x-circle-fill'); ?>" style="font-size:20px;color:<?php echo $ok ? 'var(--green)' : ($sk ? 'var(--amber)' : 'var(--red)'); ?>"></i>
          <div class="grow"><b><?php echo e($ev); ?> — <span class="ltr"><?php echo e($l['mobile']); ?></span></b><span><?php echo e(jdate($l['created_at'], true)); ?> · <?php echo e($l['response']); ?></span></div></li>
        <?php endforeach; ?></ul><?php endif; ?></div>
    </div>
    </div>
    <?php endif;
    return ['اعلان‌ها (پیامک)', 'notifications', ob_get_clean(), 'اطلاع‌رسانی فوری با پیامک هنگام ثبت پیش‌فاکتور یا رزرو جدید'];
}

// =====================================================================
//  صفحه‌ها
// =====================================================================
function svg_bars(array $labels, array $vals, string $unit = ''): string {
    $w = 640; $h = 230; $pl = 8; $pr = 8; $pt = 30; $pb = 36;
    $n = max(1, count($vals)); $max = max(1, max($vals));
    $bw = ($w - $pl - $pr) / $n; $bar = $bw * 0.56; $ch = $h - $pt - $pb;
    $s = '<svg class="bars" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="نمودار ' . e($unit) . '"><defs><linearGradient id="bg1" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fbbf24"/><stop offset="1" stop-color="#d97706"/></linearGradient></defs>';
    for ($i = 0; $i <= 3; $i++) { $y = $pt + $ch * $i / 3; $s .= '<line x1="' . $pl . '" x2="' . ($w - $pr) . '" y1="' . $y . '" y2="' . $y . '" stroke="#262626" stroke-dasharray="3 6"/>'; }
    foreach ($vals as $i => $v) {
        $x = $pl + $i * $bw + ($bw - $bar) / 2; $bh = $ch * ($v / $max); $y = $h - $pb - $bh;
        if ($v > 0) {
            $s .= '<rect x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="' . round($bar, 1) . '" height="' . round($bh, 1) . '" rx="6" fill="url(#bg1)"/>';
            $s .= '<text x="' . round($x + $bar / 2, 1) . '" y="' . round($y - 7, 1) . '" font-size="12" font-weight="700" text-anchor="middle" style="fill:#fcd34d">' . fa($v) . '</text>';
        } else {
            $s .= '<rect x="' . round($x, 1) . '" y="' . ($h - $pb - 3) . '" width="' . round($bar, 1) . '" height="3" rx="1.5" fill="#2a2a2a"/>';
        }
        $s .= '<text x="' . round($x + $bar / 2, 1) . '" y="' . ($h - 12) . '" font-size="11" text-anchor="middle">' . e($labels[$i]) . '</text>';
    }
    return $s . '</svg>';
}
function svg_donut(array $parts): string {   // [label => [value, color]]
    $total = array_sum(array_column($parts, 0));
    $r = 54; $circ = 2 * M_PI * $r; $off = 0;
    $s = '<svg viewBox="0 0 150 150" width="150" height="150" role="img" aria-label="توزیع وضعیت"><circle cx="75" cy="75" r="' . $r . '" fill="none" stroke="#222" stroke-width="18"/>';
    if ($total > 0) {
        foreach ($parts as [$v, $col]) {
            if ($v <= 0) continue;
            $len = $circ * $v / $total;
            $s .= '<circle cx="75" cy="75" r="' . $r . '" fill="none" stroke="' . $col . '" stroke-width="18" stroke-dasharray="' . round($len, 2) . ' ' . round($circ - $len, 2) . '" stroke-dashoffset="' . round(-$off, 2) . '" transform="rotate(-90 75 75)"/>';
            $off += $len;
        }
    }
    return $s . '<text x="75" y="72" text-anchor="middle" font-size="24" font-weight="800" style="fill:#fff">' . fa($total) . '</text><text x="75" y="92" text-anchor="middle" font-size="11" style="fill:#9ca3af">رزرو</text></svg>';
}
function empty_state(string $icon, string $text): string { return '<div class="empty"><i class="bi ' . $icon . '"></i>' . e($text) . '</div>'; }
function phone_actions(string $phone, bool $sm = true): string {
    $c = $sm ? ' sm' : '';
    return '<a class="btn ico" href="tel:' . e($phone) . '" title="تماس"><i class="bi bi-telephone-fill"></i></a>'
         . '<a class="btn ico" href="' . e(wa_link($phone)) . '" target="_blank" rel="noopener" title="واتس‌اپ"><i class="bi bi-whatsapp"></i></a>'
         . '<button type="button" class="btn ico" data-copy="' . e($phone) . '" title="کپی شماره"><i class="bi bi-clipboard"></i></button>';
}
function mini_form(string $action, int $id, array $extra, string $btnHtml, string $cls = 'btn ico', string $confirm = '', string $title = ''): string {
    $h = '<form method="post" class="inline-form"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '><input type="hidden" name="action" value="' . e($action) . '"><input type="hidden" name="id" value="' . $id . '">' . csrf_field();
    foreach ($extra as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    return $h . '<button type="submit" class="' . $cls . '" title="' . e($title) . '">' . $btnHtml . '</button></form>';
}

/* ======================= داشبورد ======================= */
function page_dashboard(mysqli $c): array {
    $catalog = load_catalog($c);
    $totInv = (int)db_val($c, "SELECT COUNT(*) FROM invoices");
    $newInv = (int)db_val($c, "SELECT COUNT(*) FROM invoices WHERE COALESCE(status,'new')='new'");
    $v30 = (float)db_val($c, "SELECT COALESCE(SUM(total_price),0) FROM invoices WHERE COALESCE(status,'new')<>'cancelled' AND created_at >= (NOW() - INTERVAL 30 DAY)");
    $c30 = (int)db_val($c, "SELECT COUNT(*) FROM invoices WHERE created_at >= (NOW() - INTERVAL 30 DAY)");
    $vConfirmed = (float)db_val($c, "SELECT COALESCE(SUM(total_price),0) FROM invoices WHERE status='confirmed'");
    $pend = (int)db_val($c, "SELECT COUNT(*) FROM appointments WHERE (status IS NULL OR status='' OR status='pending')");
    $today = (int)db_val($c, "SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE() AND COALESCE(NULLIF(status,''),'pending') <> 'cancelled'");
    $custCount = count(build_customers($c));
    $prodActive = (int)db_val($c, "SELECT COUNT(*) FROM products WHERE is_active = 1");

    // نمودار ۱۴ روز اخیر
    $days = []; $map = [];
    foreach (db_all($c, "SELECT DATE(created_at) d, COUNT(*) n FROM invoices WHERE created_at >= (CURDATE() - INTERVAL 13 DAY) GROUP BY DATE(created_at)") as $r) $map[$r['d']] = (int)$r['n'];
    $labels = []; $vals = [];
    for ($i = 13; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-$i day")); [, , $jd] = gregorian_to_jalali((int)date('Y', strtotime($d)), (int)date('m', strtotime($d)), (int)date('d', strtotime($d))); $labels[] = fa($jd); $vals[] = $map[$d] ?? 0; }

    // وضعیت رزروها
    $st = ['pending' => 0, 'confirmed' => 0, 'done' => 0, 'cancelled' => 0];
    foreach (db_all($c, "SELECT COALESCE(NULLIF(status,''),'pending') s, COUNT(*) n FROM appointments GROUP BY s") as $r) if (isset($st[$r['s']])) $st[$r['s']] = (int)$r['n'];
    $donut = svg_donut(['pending' => [$st['pending'], '#f59e0b'], 'confirmed' => [$st['confirmed'], '#10b981'], 'done' => [$st['done'], '#3b82f6'], 'cancelled' => [$st['cancelled'], '#ef4444']]);

    $recent = db_all($c, "SELECT * FROM invoices ORDER BY id DESC LIMIT 6");
    $upcoming = db_all($c, "SELECT * FROM appointments WHERE appointment_date >= CURDATE() AND COALESCE(NULLIF(status,''),'pending') <> 'cancelled' ORDER BY appointment_date, appointment_time LIMIT 6");

    // پرفروش‌ترین محصولات (۲۰۰ پیش‌فاکتور اخیر)
    $agg = [];
    foreach (db_all($c, "SELECT items_json FROM invoices WHERE COALESCE(status,'new')<>'cancelled' ORDER BY id DESC LIMIT 200") as $r) {
        $p = parse_items($r['items_json'], $catalog);
        foreach ($p['zones'] as $lines) foreach ($lines as $l) { $agg[$l['id']]['n'] = ($agg[$l['id']]['n'] ?? 0) + $l['qty']; $agg[$l['id']]['name'] = $l['name']; $agg[$l['id']]['image'] = $l['image']; }
    }
    uasort($agg, fn($a, $b) => $b['n'] <=> $a['n']); $top = array_slice($agg, 0, 5, true); $topMax = $top ? max(array_column($top, 'n')) : 1;

    ob_start(); ?>
    <div class="grid g4" style="margin-bottom:18px">
      <a class="stat" href="<?php echo e(url(['p' => 'invoices', 'status' => 'new'])); ?>"><div class="ic"><i class="bi bi-receipt-cutoff"></i></div><div><b><?php echo nf($newInv); ?></b><span>پیش‌فاکتور جدید</span><small>از مجموع <?php echo nf($totInv); ?> پیش‌فاکتور</small></div></a>
      <div class="stat g"><div class="ic"><i class="bi bi-cash-stack"></i></div><div><b><?php echo nf($v30); ?></b><span>ارزش پیش‌فاکتورهای ۳۰ روز اخیر (تومان)</span><small><?php echo nf($c30); ?> پیش‌فاکتور · قطعی‌شده کل: <?php echo nf($vConfirmed); ?></small></div></div>
      <a class="stat b" href="<?php echo e(url(['p' => 'appointments', 'view' => 'upcoming'])); ?>"><div class="ic"><i class="bi bi-calendar2-check"></i></div><div><b><?php echo nf($pend); ?></b><span>رزرو در انتظار تأیید</span><small>امروز: <?php echo nf($today); ?> رزرو</small></div></a>
      <a class="stat r" href="<?php echo e(url(['p' => 'customers'])); ?>"><div class="ic"><i class="bi bi-people-fill"></i></div><div><b><?php echo nf($custCount); ?></b><span>مشتری ثبت‌شده</span><small><?php echo nf($prodActive); ?> تاچ‌پنل فعال در سایت</small></div></a>
    </div>

    <div class="grid g2" style="margin-bottom:0">
      <div class="card"><h2><i class="bi bi-bar-chart-line-fill"></i> پیش‌فاکتورهای ۱۴ روز اخیر</h2><?php echo svg_bars($labels, $vals, 'پیش‌فاکتور'); ?></div>
      <div class="card"><h2><i class="bi bi-pie-chart-fill"></i> وضعیت رزروهای مشاوره</h2>
        <div style="display:flex;align-items:center;gap:18px;flex-wrap:wrap;justify-content:center"><?php echo $donut; ?>
        <div class="legend" style="flex-direction:column;margin:0">
          <span><i style="background:#f59e0b"></i>در انتظار: <?php echo fa($st['pending']); ?></span><span><i style="background:#10b981"></i>تأیید شده: <?php echo fa($st['confirmed']); ?></span>
          <span><i style="background:#3b82f6"></i>انجام شد: <?php echo fa($st['done']); ?></span><span><i style="background:#ef4444"></i>لغو شده: <?php echo fa($st['cancelled']); ?></span></div></div>
      </div>
    </div>

    <div class="grid g2e">
      <div class="card"><div class="card-h"><span class="l"><i class="bi bi-receipt"></i> آخرین پیش‌فاکتورها</span><a class="btn sm" href="<?php echo e(url(['p' => 'invoices'])); ?>">همه</a></div>
        <?php if (!$recent): echo empty_state('bi-inbox', 'هنوز پیش‌فاکتوری ثبت نشده است.'); else: ?><ul class="list">
        <?php foreach ($recent as $r): ?><li><div class="grow"><b><a href="<?php echo e(url(['p' => 'invoice', 'id' => $r['id']])); ?>"><?php echo e($r['customer_name']); ?></a></b><span><?php echo e(time_ago($r['created_at'])); ?> · <span class="ltr"><?php echo e($r['customer_phone']); ?></span></span></div><div style="text-align:left"><div class="price" style="color:var(--green);font-weight:800"><?php echo nf($r['total_price']); ?></div><?php echo badge(INV_STATUS, $r['status'] ?? 'new', 'new'); ?></div></li><?php endforeach; ?></ul><?php endif; ?></div>
      <div class="card"><div class="card-h"><span class="l"><i class="bi bi-calendar-event"></i> رزروهای پیش‌رو</span><a class="btn sm" href="<?php echo e(url(['p' => 'appointments'])); ?>">همه</a></div>
        <?php if (!$upcoming): echo empty_state('bi-calendar-x', 'رزرو پیش‌رویی وجود ندارد.'); else: ?><ul class="list">
        <?php foreach ($upcoming as $r): ?><li><div class="grow"><b><?php echo e($r['customer_name']); ?></b><span><?php echo e(jdate($r['appointment_date'], false, true)); ?> · ساعت <?php echo e(fa($r['appointment_time'])); ?></span></div><?php echo badge(APT_STATUS, $r['status'] ?? '', 'pending'); ?></li><?php endforeach; ?></ul><?php endif; ?></div>
    </div>

    <div class="card"><h2><i class="bi bi-trophy-fill"></i> پرفروش‌ترین محصولات (۲۰۰ پیش‌فاکتور اخیر)</h2>
      <?php if (!$top): echo empty_state('bi-box', 'هنوز داده‌ای برای نمایش نیست.'); else: ?><ul class="list">
      <?php foreach ($top as $pid => $t): ?><li><div class="thumb"><?php if ($t['image']): ?><img src="<?php echo e(img_url($t['image'])); ?>" alt="" loading="lazy"><?php else: ?><i class="bi bi-cpu-fill"></i><?php endif; ?></div>
      <div class="grow"><b><?php echo e($t['name']); ?></b><div class="prog"><span style="width:<?php echo (int)round($t['n'] / $topMax * 100); ?>%"></span></div></div><b class="nowrap"><?php echo nf($t['n']); ?> عدد</b></li><?php endforeach; ?></ul><?php endif; ?></div>
    <?php
    return ['داشبورد', 'dashboard', ob_get_clean(), 'نمای کلی فعالیت سایت و فروش'];
}

/* ======================= پیش‌فاکتورها ======================= */
function page_invoices(mysqli $c): array {
    $q = trim((string)($_GET['q'] ?? '')); $status = (string)($_GET['status'] ?? '');
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : '';
    $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : '';
    $page = max(1, (int)($_GET['page'] ?? 1));
    $w = []; $t = ''; $p = [];
    if ($q !== '') { $w[] = "(customer_name LIKE ? OR customer_phone LIKE ? OR id = ?)"; $like = '%' . $q . '%'; $t .= 'ssi'; array_push($p, $like, $like, num_in($q)); }
    if (isset(INV_STATUS[$status])) { $w[] = "COALESCE(status,'new') = ?"; $t .= 's'; $p[] = $status; }
    if ($from !== '') { $w[] = "DATE(created_at) >= ?"; $t .= 's'; $p[] = $from; }
    if ($to !== '') { $w[] = "DATE(created_at) <= ?"; $t .= 's'; $p[] = $to; }
    $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $total = (int)db_val($c, "SELECT COUNT(*) FROM invoices $where", $t, $p);
    $rows = db_all($c, "SELECT * FROM invoices $where ORDER BY id DESC LIMIT " . PER_PAGE . " OFFSET " . (($page - 1) * PER_PAGE), $t, $p);
    $counts = []; foreach (db_all($c, "SELECT COALESCE(status,'new') s, COUNT(*) n FROM invoices GROUP BY s") as $r) $counts[$r['s']] = (int)$r['n'];
    $all = array_sum($counts);
    $params = ['p' => 'invoices', 'q' => $q, 'status' => $status, 'from' => $from, 'to' => $to];

    ob_start(); ?>
    <div id="pageActions"><a class="btn" href="<?php echo e(url(['export' => 'invoices'])); ?>"><i class="bi bi-file-earmark-spreadsheet-fill"></i> خروجی Excel</a></div>
    <div class="chips"><a class="chip <?php echo $status === '' ? 'on' : ''; ?>" href="<?php echo e(url(['p' => 'invoices'])); ?>">همه <em><?php echo fa($all); ?></em></a>
      <?php foreach (INV_STATUS as $k => [$lbl, $ic]): ?><a class="chip <?php echo $status === $k ? 'on' : ''; ?>" href="<?php echo e(url(['p' => 'invoices', 'status' => $k])); ?>"><i class="bi <?php echo $ic; ?>"></i> <?php echo e($lbl); ?> <em><?php echo fa($counts[$k] ?? 0); ?></em></a><?php endforeach; ?></div>
    <form class="filters" method="get"><input type="hidden" name="p" value="invoices"><input type="hidden" name="status" value="<?php echo e($status); ?>">
      <input type="search" name="q" value="<?php echo e($q); ?>" placeholder="جستجو: نام، شماره تماس یا شناسه">
      <label class="mut">از <input type="date" name="from" value="<?php echo e($from); ?>"></label><label class="mut">تا <input type="date" name="to" value="<?php echo e($to); ?>"></label>
      <button class="btn pri" type="submit"><i class="bi bi-funnel-fill"></i> اعمال فیلتر</button><?php if ($q . $from . $to . $status !== ''): ?><a class="btn" href="<?php echo e(url(['p' => 'invoices'])); ?>">پاک کردن</a><?php endif; ?></form>
    <?php if (!$rows): echo '<div class="card">' . empty_state('bi-inbox', 'پیش‌فاکتوری با این شرایط پیدا نشد.') . '</div>'; else: ?>
    <div class="tbl-wrap"><table class="tbl"><thead><tr><th>شناسه</th><th>مشتری</th><th>مبلغ نهایی (تومان)</th><th>وضعیت</th><th>تاریخ ثبت</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr>
      <td data-label="شناسه"><b>#<?php echo fa($r['id']); ?></b></td>
      <td data-label="مشتری" class="who"><b><a href="<?php echo e(url(['p' => 'invoice', 'id' => $r['id']])); ?>"><?php echo e($r['customer_name']); ?></a></b><span><?php echo e($r['customer_phone']); ?></span></td>
      <td data-label="مبلغ" class="price"><?php echo nf($r['total_price']); ?></td>
      <td data-label="وضعیت"><?php echo badge(INV_STATUS, $r['status'] ?? 'new', 'new'); ?></td>
      <td data-label="تاریخ" class="nowrap"><?php echo e(jdate($r['created_at'], true)); ?></td>
      <td class="nolabel"><div class="acts"><a class="btn sm pri" href="<?php echo e(url(['p' => 'invoice', 'id' => $r['id']])); ?>"><i class="bi bi-eye-fill"></i> مشاهده</a><?php echo phone_actions((string)$r['customer_phone']); ?></div></td>
    </tr><?php endforeach; ?></tbody></table></div>
    <?php echo pager($total, $page, $params); endif; ?>
    <?php
    return ['پیش‌فاکتورها', 'invoices', ob_get_clean(), fa($total) . ' پیش‌فاکتور' . ($q . $status . $from . $to !== '' ? ' (فیلتر شده)' : '')];
}

function page_invoice(mysqli $c): ?array {
    $id = (int)($_GET['id'] ?? 0);
    $inv = db_one($c, "SELECT * FROM invoices WHERE id = ?", 'i', [$id]);
    if (!$inv) { flash('bad', 'پیش‌فاکتور پیدا نشد.'); header('Location: ' . url(['p' => 'invoices'])); exit; }
    $catalog = load_catalog($c); $it = parse_items($inv['items_json'], $catalog);
    $stored = (float)$inv['total_price']; $sum = $it['sum'];
    $pct = site_pct($c);
    $withInst = $sum * (1 + $pct / 100);
    $legacyInst = $sum * 1.10;
    $okWith = $sum > 0 && (abs($stored - $withInst) / $withInst <= 0.01 || abs($stored - $legacyInst) / $legacyInst <= 0.01);
    $okWithout = $sum > 0 && abs($stored - $sum) / $sum <= 0.01;
    $mismatch = $sum > 0 && !$okWith && !$okWithout;
    $pdfPath = (string)($inv['pdf_path'] ?? '');
    $pdfUrl = ($pdfPath !== '' && strpos($pdfPath, '..') === false && is_file(SITE_ROOT_DIR . '/' . ltrim($pdfPath, '/'))) ? img_url($pdfPath) : SITE_URL_PREFIX . 'generate_invoice_pdf.php?id=' . $id . '&save=1';
    $st = $inv['status'] ?? 'new'; if (!isset(INV_STATUS[$st])) $st = 'new';

    ob_start(); ?>
    <div id="pageActions"><a class="btn" href="<?php echo e(url(['p' => 'invoices'])); ?>"><i class="bi bi-arrow-right"></i> بازگشت</a><a class="btn" href="<?php echo e($pdfUrl); ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf-fill"></i> PDF</a><button class="btn" type="button" onclick="window.print()"><i class="bi bi-printer-fill"></i> چاپ</button>
      <?php echo mini_form('inv_delete', $id, [], '<i class="bi bi-trash3-fill"></i> حذف', 'btn danger', 'این پیش‌فاکتور برای همیشه حذف می‌شود و قابل بازگشت نیست.'); ?></div>
    <?php if ($mismatch): ?><div class="alert warn"><i class="bi bi-exclamation-triangle-fill"></i><div><b>مغایرت قیمت:</b> مبلغ ثبت‌شده (<?php echo nf($stored); ?> تومان) با محاسبهٔ فعلی کاتالوگ (<?php echo nf($sum); ?> تومان، یا <?php echo nf($withInst); ?> با <?php echo fa($pct); ?>٪ نصب) نمی‌خواند. ممکن است قیمت محصول بعد از ثبت تغییر کرده باشد یا مبلغ دستکاری شده باشد؛ قبل از تأیید، قیمت را با مشتری چک کنید.</div></div><?php endif; ?>
    <?php if ($it['unknown'] > 0): ?><div class="alert info"><i class="bi bi-info-circle-fill"></i><div><?php echo fa($it['unknown']); ?> محصول این پیش‌فاکتور دیگر در کاتالوگ نیست (حذف یا جایگزین شده است).</div></div><?php endif; ?>
    <div class="grid g2">
      <div>
        <div class="card"><h2><i class="bi bi-boxes"></i> تجهیزات انتخاب‌شده به تفکیک فضا</h2>
          <?php if (!$it['zones']): echo empty_state('bi-inbox', 'داده‌ای برای اقلام ثبت نشده است.'); else: foreach ($it['zones'] as $zone => $lines): ?>
          <div class="zone-card"><h3><i class="bi bi-geo-alt-fill"></i> <?php echo e($zone); ?></h3>
            <?php foreach ($lines as $l): ?><div class="item-row"><div class="thumb"><?php if ($l['image']): ?><img src="<?php echo e(img_url($l['image'])); ?>" alt="" loading="lazy"><?php else: ?><i class="bi bi-cpu-fill"></i><?php endif; ?></div>
            <div class="nm"><?php echo e($l['name']); ?><small>هر عدد: <?php echo nf($l['unit']); ?> تومان (قیمت فعلی)</small></div><div class="qty"><?php echo nf($l['qty']); ?> عدد</div><div class="lt"><?php echo nf($l['total']); ?></div></div><?php endforeach; ?></div>
          <?php endforeach; endif; ?></div>
      </div>
      <div>
        <div class="card"><h2><i class="bi bi-person-fill"></i> اطلاعات مشتری</h2>
          <dl class="kv"><dt>نام</dt><dd><?php echo e($inv['customer_name']); ?></dd><dt>شماره تماس</dt><dd class="ltr"><?php echo e($inv['customer_phone']); ?></dd><dt>شناسه</dt><dd>#<?php echo fa($id); ?></dd><dt>تاریخ ثبت</dt><dd><?php echo e(jdate($inv['created_at'], true)); ?></dd><dt>وضعیت</dt><dd><?php echo badge(INV_STATUS, $st, 'new'); ?></dd></dl>
          <div class="actions" style="margin-top:14px"><?php echo phone_actions((string)$inv['customer_phone']); ?><a class="btn sm" href="<?php echo e(url(['p' => 'customer', 'phone' => norm_phone((string)$inv['customer_phone'])])); ?>"><i class="bi bi-person-lines-fill"></i> پروندهٔ مشتری</a></div></div>
        <div class="card"><h2><i class="bi bi-calculator-fill"></i> مبلغ</h2>
          <div class="sumbox"><div class="r"><span>جمع تجهیزات (قیمت فعلی)</span><span><?php echo nf($sum); ?></span></div>
          <?php if ($okWith && $stored > $sum): ?><div class="r"><span>هزینهٔ نصب و راه‌اندازی (<?php echo fa(round(($stored - $sum) / $sum * 100, 1)); ?>٪)</span><span><?php echo nf($stored - $sum); ?></span></div><?php endif; ?>
          <div class="r t"><span>مبلغ نهایی ثبت‌شده</span><b><?php echo nf($stored); ?> تومان</b></div></div></div>
        <div class="card"><h2><i class="bi bi-flag-fill"></i> تغییر وضعیت</h2>
          <div class="actions"><?php foreach (INV_STATUS as $k => [$lbl, $ic]): echo mini_form('inv_status', $id, ['status' => $k], '<i class="bi ' . $ic . '"></i> ' . e($lbl), 'btn sm' . ($st === $k ? ' pri' : '')); endforeach; ?></div></div>
        <div class="card note-box"><h2><i class="bi bi-journal-text"></i> یادداشت داخلی</h2>
          <form method="post"><input type="hidden" name="action" value="inv_note"><input type="hidden" name="id" value="<?php echo $id; ?>"><?php echo csrf_field(); ?><div class="fld"><textarea name="note" maxlength="2000" placeholder="مثلاً: با مشتری تماس گرفته شد، منتظر تأیید نهایی…"><?php echo e($inv['admin_note'] ?? ''); ?></textarea></div><div class="actions" style="margin-top:10px"><button class="btn pri sm" type="submit"><i class="bi bi-save-fill"></i> ذخیرهٔ یادداشت</button></div></form></div>
      </div>
    </div>
    <?php
    return ['پیش‌فاکتور #' . fa($id), 'invoices', ob_get_clean(), $inv['customer_name'] . ' — ' . jdate($inv['created_at'], true)];
}

/* ======================= رزروها ======================= */
function page_appointments(mysqli $c): array {
    $view = (string)($_GET['view'] ?? 'upcoming'); if (!in_array($view, ['today', 'upcoming', 'past', 'all'], true)) $view = 'upcoming';
    $status = (string)($_GET['status'] ?? ''); $q = trim((string)($_GET['q'] ?? '')); $page = max(1, (int)($_GET['page'] ?? 1));
    $w = []; $t = ''; $p = [];
    if ($view === 'today') $w[] = "appointment_date = CURDATE()"; elseif ($view === 'upcoming') $w[] = "appointment_date >= CURDATE()"; elseif ($view === 'past') $w[] = "appointment_date < CURDATE()";
    if (isset(APT_STATUS[$status])) { $w[] = "COALESCE(NULLIF(status,''),'pending') = ?"; $t .= 's'; $p[] = $status; }
    if ($q !== '') { $w[] = "(customer_name LIKE ? OR customer_phone LIKE ?)"; $t .= 'ss'; $like = '%' . $q . '%'; array_push($p, $like, $like); }
    $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
    $order = ($view === 'past' || $view === 'all') ? 'appointment_date DESC, appointment_time DESC' : 'appointment_date ASC, appointment_time ASC';
    $total = (int)db_val($c, "SELECT COUNT(*) FROM appointments $where", $t, $p);
    $rows = db_all($c, "SELECT * FROM appointments $where ORDER BY $order LIMIT " . PER_PAGE . " OFFSET " . (($page - 1) * PER_PAGE), $t, $p);
    $cnt = ['today' => (int)db_val($c, "SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE()"), 'upcoming' => (int)db_val($c, "SELECT COUNT(*) FROM appointments WHERE appointment_date >= CURDATE()"), 'past' => (int)db_val($c, "SELECT COUNT(*) FROM appointments WHERE appointment_date < CURDATE()"), 'all' => (int)db_val($c, "SELECT COUNT(*) FROM appointments")];
    $views = ['today' => 'امروز', 'upcoming' => 'پیش‌رو', 'past' => 'گذشته', 'all' => 'همه'];
    $params = ['p' => 'appointments', 'view' => $view, 'status' => $status, 'q' => $q];

    ob_start(); ?>
    <div id="pageActions"><a class="btn" href="<?php echo e(url(['export' => 'appointments'])); ?>"><i class="bi bi-file-earmark-spreadsheet-fill"></i> خروجی Excel</a></div>
    <div class="chips"><?php foreach ($views as $k => $lbl): ?><a class="chip <?php echo $view === $k ? 'on' : ''; ?>" href="<?php echo e(url(['p' => 'appointments', 'view' => $k])); ?>"><?php echo e($lbl); ?> <em><?php echo fa($cnt[$k]); ?></em></a><?php endforeach; ?></div>
    <form class="filters" method="get"><input type="hidden" name="p" value="appointments"><input type="hidden" name="view" value="<?php echo e($view); ?>">
      <input type="search" name="q" value="<?php echo e($q); ?>" placeholder="جستجو: نام یا شماره تماس">
      <select name="status" data-auto><option value="">همهٔ وضعیت‌ها</option><?php foreach (APT_STATUS as $k => [$lbl]): ?><option value="<?php echo $k; ?>" <?php echo $status === $k ? 'selected' : ''; ?>><?php echo e($lbl); ?></option><?php endforeach; ?></select>
      <button class="btn pri" type="submit"><i class="bi bi-search"></i> جستجو</button></form>
    <?php if (!$rows): echo '<div class="card">' . empty_state('bi-calendar-x', 'رزروی با این شرایط پیدا نشد.') . '</div>'; else: ?>
    <div class="tbl-wrap"><table class="tbl"><thead><tr><th>شناسه</th><th>زمان رزرو</th><th>مشتری</th><th>توضیحات</th><th>وضعیت</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $r): $st = $r['status'] ?? ''; if (!isset(APT_STATUS[$st])) $st = 'pending'; ?><tr>
      <td data-label="شناسه"><b>#<?php echo fa($r['id']); ?></b></td>
      <td data-label="زمان" class="nowrap"><b><?php echo e(jdate($r['appointment_date'], false, true)); ?></b><br><span class="mut">ساعت <?php echo e(fa($r['appointment_time'])); ?></span></td>
      <td data-label="مشتری" class="who"><b><?php echo e($r['customer_name']); ?></b><span><?php echo e($r['customer_phone']); ?></span></td>
      <td data-label="توضیحات" style="max-width:260px;font-size:12.5px"><?php echo $r['notes'] ? e($r['notes']) : '<span class="mut">بدون توضیحات</span>'; ?>
        <details class="note"><summary><i class="bi bi-journal-text"></i> یادداشت داخلی<?php echo !empty($r['admin_note']) ? ' ●' : ''; ?></summary>
        <form method="post" style="margin-top:8px"><input type="hidden" name="action" value="apt_note"><input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>"><?php echo csrf_field(); ?><div class="fld"><textarea name="note" maxlength="2000"><?php echo e($r['admin_note'] ?? ''); ?></textarea></div><button class="btn pri sm" style="margin-top:6px" type="submit">ذخیره</button></form></details></td>
      <td data-label="وضعیت"><?php echo badge(APT_STATUS, $st, 'pending'); ?></td>
      <td class="nolabel"><div class="acts">
        <?php if ($st !== 'confirmed'): echo mini_form('apt_status', (int)$r['id'], ['status' => 'confirmed'], '<i class="bi bi-check2-circle"></i>', 'btn ico', '', 'تأیید'); endif;
              if ($st !== 'done'): echo mini_form('apt_status', (int)$r['id'], ['status' => 'done'], '<i class="bi bi-patch-check"></i>', 'btn ico', '', 'انجام شد'); endif;
              if ($st !== 'cancelled'): echo mini_form('apt_status', (int)$r['id'], ['status' => 'cancelled'], '<i class="bi bi-x-circle"></i>', 'btn ico danger', 'این رزرو لغو شود؟ ظرفیت آن ساعت دوباره آزاد می‌شود.', 'لغو'); endif;
              echo phone_actions((string)$r['customer_phone']);
              echo mini_form('apt_delete', (int)$r['id'], [], '<i class="bi bi-trash3-fill"></i>', 'btn ico danger', 'این رزرو برای همیشه حذف می‌شود.', 'حذف'); ?></div></td>
    </tr><?php endforeach; ?></tbody></table></div><?php echo pager($total, $page, $params); endif; ?>
    <?php
    return ['رزروهای مشاوره', 'appointments', ob_get_clean(), 'مدیریت درخواست‌های مشاورهٔ رایگان؛ ظرفیت هر ساعت ' . fa(site_capacity($c)) . ' نفر است'];
}

/* ======================= مشتریان ======================= */
function page_customers(mysqli $c): array {
    $q = trim((string)($_GET['q'] ?? '')); $page = max(1, (int)($_GET['page'] ?? 1));
    $all = build_customers($c, $q); $total = count($all);
    $rows = array_slice($all, ($page - 1) * PER_PAGE, PER_PAGE);
    ob_start(); ?>
    <div id="pageActions"><a class="btn" href="<?php echo e(url(['export' => 'customers'])); ?>"><i class="bi bi-file-earmark-spreadsheet-fill"></i> خروجی Excel</a></div>
    <form class="filters" method="get"><input type="hidden" name="p" value="customers"><input type="search" name="q" value="<?php echo e($q); ?>" placeholder="جستجو: نام یا شماره تماس"><button class="btn pri" type="submit"><i class="bi bi-search"></i> جستجو</button></form>
    <?php if (!$rows): echo '<div class="card">' . empty_state('bi-people', 'مشتری پیدا نشد.') . '</div>'; else: ?>
    <div class="tbl-wrap"><table class="tbl"><thead><tr><th>مشتری</th><th>پیش‌فاکتور</th><th>جمع مبلغ (تومان)</th><th>رزرو</th><th>آخرین فعالیت</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr>
      <td data-label="مشتری" class="who"><b><a href="<?php echo e(url(['p' => 'customer', 'phone' => norm_phone($r['phone'])])); ?>"><?php echo e($r['name']); ?></a></b><span><?php echo e($r['phone']); ?></span></td>
      <td data-label="پیش‌فاکتور"><?php echo fa($r['inv_count']); ?></td><td data-label="جمع مبلغ" class="price"><?php echo nf($r['inv_total']); ?></td><td data-label="رزرو"><?php echo fa($r['apt_count']); ?></td>
      <td data-label="آخرین فعالیت" class="nowrap"><?php echo e(time_ago($r['last'])); ?></td>
      <td class="nolabel"><div class="acts"><a class="btn sm pri" href="<?php echo e(url(['p' => 'customer', 'phone' => norm_phone($r['phone'])])); ?>"><i class="bi bi-person-lines-fill"></i> پرونده</a><?php echo phone_actions((string)$r['phone']); ?></div></td>
    </tr><?php endforeach; ?></tbody></table></div><?php echo pager($total, $page, ['p' => 'customers', 'q' => $q]); endif; ?>
    <?php
    return ['مشتریان', 'customers', ob_get_clean(), fa($total) . ' مشتری (بر اساس شمارهٔ تماس یکتا)'];
}
function page_customer(mysqli $c): array {
    $ph = norm_phone((string)($_GET['phone'] ?? ''));
    $invs = array_values(array_filter(db_all($c, "SELECT * FROM invoices ORDER BY id DESC"), fn($r) => norm_phone((string)$r['customer_phone']) === $ph));
    $apts = array_values(array_filter(db_all($c, "SELECT * FROM appointments ORDER BY appointment_date DESC, appointment_time DESC"), fn($r) => norm_phone((string)$r['customer_phone']) === $ph));
    if ($ph === '' || (!$invs && !$apts)) { flash('bad', 'مشتری پیدا نشد.'); header('Location: ' . url(['p' => 'customers'])); exit; }
    $name = $invs[0]['customer_name'] ?? $apts[0]['customer_name']; $phone = $invs[0]['customer_phone'] ?? $apts[0]['customer_phone'];
    $tot = 0; foreach ($invs as $r) if (($r['status'] ?? '') !== 'cancelled') $tot += (float)$r['total_price'];
    ob_start(); ?>
    <div id="pageActions"><a class="btn" href="<?php echo e(url(['p' => 'customers'])); ?>"><i class="bi bi-arrow-right"></i> بازگشت</a><?php echo phone_actions((string)$phone); ?></div>
    <div class="grid g3" style="margin-bottom:18px"><div class="stat"><div class="ic"><i class="bi bi-receipt"></i></div><div><b><?php echo fa(count($invs)); ?></b><span>پیش‌فاکتور</span></div></div>
      <div class="stat g"><div class="ic"><i class="bi bi-cash-stack"></i></div><div><b><?php echo nf($tot); ?></b><span>جمع مبلغ (بدون لغوشده‌ها)</span></div></div>
      <div class="stat b"><div class="ic"><i class="bi bi-calendar2-check"></i></div><div><b><?php echo fa(count($apts)); ?></b><span>رزرو مشاوره</span></div></div></div>
    <div class="grid g2e"><div class="card"><h2><i class="bi bi-receipt"></i> پیش‌فاکتورها</h2><?php if (!$invs): echo empty_state('bi-inbox', 'پیش‌فاکتوری ندارد.'); else: ?><ul class="list">
      <?php foreach ($invs as $r): ?><li><div class="grow"><b><a href="<?php echo e(url(['p' => 'invoice', 'id' => $r['id']])); ?>">پیش‌فاکتور #<?php echo fa($r['id']); ?></a></b><span><?php echo e(jdate($r['created_at'], true)); ?></span></div><div style="text-align:left"><b style="color:var(--green)"><?php echo nf($r['total_price']); ?></b><br><?php echo badge(INV_STATUS, $r['status'] ?? 'new', 'new'); ?></div></li><?php endforeach; ?></ul><?php endif; ?></div>
    <div class="card"><h2><i class="bi bi-calendar-event"></i> رزروها</h2><?php if (!$apts): echo empty_state('bi-calendar-x', 'رزروی ندارد.'); else: ?><ul class="list">
      <?php foreach ($apts as $r): ?><li><div class="grow"><b><?php echo e(jdate($r['appointment_date'], false, true)); ?></b><span>ساعت <?php echo e(fa($r['appointment_time'])); ?><?php echo $r['notes'] ? ' · ' . e($r['notes']) : ''; ?></span></div><?php echo badge(APT_STATUS, $r['status'] ?? '', 'pending'); ?></li><?php endforeach; ?></ul><?php endif; ?></div></div>
    <?php
    return ['پروندهٔ مشتری: ' . $name, 'customers', ob_get_clean(), $phone];
}

/* ======================= کاتالوگ ======================= */
function page_catalog(mysqli $c): array {
    $tab = (($_GET['tab'] ?? 'panels') === 'showcase') ? 'showcase' : 'panels';
    ob_start(); ?>
    <div class="chips"><a class="chip <?php echo $tab === 'panels' ? 'on' : ''; ?>" href="<?php echo e(url(['p' => 'catalog', 'tab' => 'panels'])); ?>"><i class="bi bi-grid-3x3-gap-fill"></i> تاچ‌پنل‌ها (محصولات اصلی)</a>
      <a class="chip <?php echo $tab === 'showcase' ? 'on' : ''; ?>" href="<?php echo e(url(['p' => 'catalog', 'tab' => 'showcase'])); ?>"><i class="bi bi-stars"></i> سایر محصولات و راهکارها</a></div>
    <?php if ($tab === 'panels'):
        $rows = db_all($c, "SELECT * FROM products ORDER BY is_active DESC, sort_order, id"); ?>
        <div id="pageActions"><a class="btn pri" href="<?php echo e(url(['p' => 'product'])); ?>"><i class="bi bi-plus-lg"></i> افزودن تاچ‌پنل</a></div>
        <?php if (!$rows): echo '<div class="card">' . empty_state('bi-box', 'محصولی ثبت نشده است.') . '</div>'; else: ?>
        <div class="tbl-wrap"><table class="tbl"><thead><tr><th>تصویر</th><th>نام محصول</th><th>قیمت (تومان)</th><th>ترتیب</th><th>وضعیت در سایت</th><th></th></tr></thead><tbody>
        <?php foreach ($rows as $r): $on = (int)($r['is_active'] ?? 1) === 1; ?><tr>
          <td data-label="تصویر"><div class="thumb"><?php if (!empty($r['image'])): ?><img src="<?php echo e(img_url($r['image'])); ?>" alt="" loading="lazy"><?php else: ?><i class="bi bi-image"></i><?php endif; ?></div></td>
          <td data-label="نام"><b><?php echo e($r['product_name']); ?></b><br><span class="mut">شناسه: <?php echo fa($r['id']); ?></span></td>
          <td data-label="قیمت" class="price"><?php echo nf($r['price']); ?></td><td data-label="ترتیب"><?php echo fa((int)($r['sort_order'] ?? 0)); ?></td>
          <td data-label="وضعیت"><?php echo $on ? '<span class="badge ok"><i class="bi bi-eye-fill"></i> نمایش</span>' : '<span class="badge mut"><i class="bi bi-eye-slash-fill"></i> آرشیو</span>'; ?></td>
          <td class="nolabel"><div class="acts"><a class="btn sm pri" href="<?php echo e(url(['p' => 'product', 'id' => $r['id']])); ?>"><i class="bi bi-pencil-fill"></i> ویرایش</a>
            <?php echo mini_form('product_toggle', (int)$r['id'], [], $on ? '<i class="bi bi-eye-slash"></i> آرشیو' : '<i class="bi bi-eye"></i> نمایش', 'btn sm', $on ? 'این محصول از سایت مخفی می‌شود (پیش‌فاکتورهای قبلی حفظ می‌شوند).' : ''); ?></div></td>
        </tr><?php endforeach; ?></tbody></table></div><?php endif;
    else:
        $seeded = table_exists($c, 'showcase_categories') && (int)db_val($c, "SELECT COUNT(*) FROM showcase_categories") > 0;
        if (!$seeded): ?>
        <div class="card"><div class="empty"><i class="bi bi-cloud-download"></i><b style="color:#fff">کاتالوگ «سایر محصولات» هنوز به دیتابیس منتقل نشده است</b><p>این بخش فعلاً از داخل کد سایت خوانده می‌شود. با یک کلیک همهٔ دسته‌ها و محصولات فعلی وارد دیتابیس می‌شوند تا از همین پنل (نام، قیمت، عکس، ترتیب، نمایش/مخفی) مدیریت شوند. تغییری در ظاهر سایت ایجاد نمی‌شود.</p>
        <form method="post"><input type="hidden" name="action" value="seed_catalog"><?php echo csrf_field(); ?><button class="btn pri" type="submit"><i class="bi bi-cloud-arrow-down-fill"></i> وارد کردن کاتالوگ فعلی سایت</button></form></div></div>
        <?php else:
            $cats = db_all($c, "SELECT * FROM showcase_categories ORDER BY sort_order, id");
            $sel = (string)($_GET['cat'] ?? ($cats[0]['cat_key'] ?? ''));
            $curCat = null; foreach ($cats as $ct) if ($ct['cat_key'] === $sel) $curCat = $ct; if (!$curCat && $cats) { $curCat = $cats[0]; $sel = $curCat['cat_key']; }
            $prods = db_all($c, "SELECT * FROM showcase_products WHERE cat_key = ? ORDER BY is_active DESC, sort_order, id", 's', [$sel]);
            $cnts = []; foreach (db_all($c, "SELECT cat_key, COUNT(*) n FROM showcase_products GROUP BY cat_key") as $r) $cnts[$r['cat_key']] = (int)$r['n']; ?>
            <div id="pageActions"><a class="btn" href="<?php echo e(url(['p' => 'sccategory'])); ?>"><i class="bi bi-folder-plus"></i> دستهٔ جدید</a><a class="btn pri" href="<?php echo e(url(['p' => 'scproduct', 'cat' => $sel])); ?>"><i class="bi bi-plus-lg"></i> افزودن محصول</a></div>
            <div class="chips"><?php foreach ($cats as $ct): ?><a class="chip <?php echo $ct['cat_key'] === $sel ? 'on' : ''; ?>" href="<?php echo e(url(['p' => 'catalog', 'tab' => 'showcase', 'cat' => $ct['cat_key']])); ?>"><i class="bi <?php echo e($ct['icon']); ?>" style="color:<?php echo e($ct['color']); ?>"></i> <?php echo e($ct['title']); ?> <em><?php echo fa($cnts[$ct['cat_key']] ?? 0); ?></em><?php echo (int)$ct['is_active'] ? '' : ' <i class="bi bi-eye-slash"></i>'; ?></a><?php endforeach; ?></div>
            <?php if ($curCat): ?><div class="card" style="display:flex;align-items:center;gap:14px;flex-wrap:wrap"><div class="stat" style="border:none;padding:0;background:none"><div class="ic" style="color:<?php echo e($curCat['color']); ?>"><i class="bi <?php echo e($curCat['icon']); ?>"></i></div><div><b style="font-size:16px"><?php echo e($curCat['title']); ?></b><span><?php echo e($curCat['subtitle']); ?></span></div></div>
              <div style="margin-inline-start:auto" class="actions"><?php echo (int)$curCat['is_active'] ? '<span class="badge ok">دسته فعال</span>' : '<span class="badge mut">دسته مخفی</span>'; ?><a class="btn sm" href="<?php echo e(url(['p' => 'sccategory', 'id' => $curCat['id']])); ?>"><i class="bi bi-pencil-fill"></i> ویرایش دسته</a></div></div><?php endif; ?>
            <?php if (!$prods): echo '<div class="card">' . empty_state('bi-box', 'این دسته هنوز محصولی ندارد.') . '</div>'; else: ?>
            <div class="tbl-wrap"><table class="tbl"><thead><tr><th>تصویر</th><th>نام محصول</th><th>قیمت (تومان)</th><th>ترتیب</th><th>وضعیت در سایت</th><th></th></tr></thead><tbody>
            <?php foreach ($prods as $r): $on = (int)$r['is_active'] === 1; ?><tr>
              <td data-label="تصویر"><div class="thumb"><?php if (!empty($r['image'])): ?><img src="<?php echo e(img_url($r['image'])); ?>" alt="" loading="lazy"><?php else: ?><i class="bi bi-image"></i><?php endif; ?></div></td>
              <td data-label="نام"><b><?php echo e($r['name']); ?></b><br><span class="mut">شناسه: <?php echo fa($r['id']); ?></span></td><td data-label="قیمت" class="price"><?php echo nf($r['price']); ?></td><td data-label="ترتیب"><?php echo fa((int)$r['sort_order']); ?></td>
              <td data-label="وضعیت"><?php echo $on ? '<span class="badge ok"><i class="bi bi-eye-fill"></i> نمایش</span>' : '<span class="badge mut"><i class="bi bi-eye-slash-fill"></i> آرشیو</span>'; ?></td>
              <td class="nolabel"><div class="acts"><a class="btn sm pri" href="<?php echo e(url(['p' => 'scproduct', 'id' => $r['id']])); ?>"><i class="bi bi-pencil-fill"></i> ویرایش</a>
                <?php echo mini_form('scprod_toggle', (int)$r['id'], [], $on ? '<i class="bi bi-eye-slash"></i> آرشیو' : '<i class="bi bi-eye"></i> نمایش', 'btn sm', $on ? 'این محصول از سایت مخفی می‌شود.' : ''); ?></div></td>
            </tr><?php endforeach; ?></tbody></table></div><?php endif;
        endif;
    endif;
    return ['کاتالوگ محصولات', 'catalog', ob_get_clean(), 'نام، قیمت، تصویر و نمایش محصولات سایت؛ تغییرات همان لحظه روی سایت اعمال می‌شود'];
}

function img_field(string $current, string $fid = 'pv'): string {
    ob_start(); ?>
    <div class="fld full"><label>تصویر محصول</label>
      <input type="file" name="image" accept="image/jpeg,image/png,image/webp,image/gif" data-preview="<?php echo e($fid); ?>" style="padding-top:9px">
      <small>JPG، PNG، WEBP یا GIF، حداکثر ۳ مگابایت. یا مسیر یک تصویر موجود روی هاست را بنویسید.</small>
      <input type="text" name="image_path" value="<?php echo e($current); ?>" placeholder="images/نام-تصویر.webp" dir="ltr" style="margin-top:8px;text-align:left">
      <div class="preview"><div class="thumb" id="<?php echo e($fid); ?>"><?php if ($current !== ''): ?><img src="<?php echo e(img_url($current)); ?>" alt=""><?php else: ?><i class="bi bi-image"></i><?php endif; ?></div></div></div>
    <?php return ob_get_clean();
}
function page_product(mysqli $c): array {
    $id = (int)($_GET['id'] ?? 0);
    $r = $id ? db_one($c, "SELECT * FROM products WHERE id = ?", 'i', [$id]) : null;
    if ($id && !$r) { flash('bad', 'محصول پیدا نشد.'); header('Location: ' . url(['p' => 'catalog'])); exit; }
    ob_start(); ?>
    <div id="pageActions"><a class="btn" href="<?php echo e(url(['p' => 'catalog', 'tab' => 'panels'])); ?>"><i class="bi bi-arrow-right"></i> بازگشت</a></div>
    <form method="post" enctype="multipart/form-data" class="card"><input type="hidden" name="action" value="product_save"><input type="hidden" name="id" value="<?php echo $id; ?>"><?php echo csrf_field(); ?>
      <div class="form-grid">
        <div class="fld full"><label>نام محصول *</label><input type="text" name="name" required maxlength="200" value="<?php echo e($r['product_name'] ?? ''); ?>"></div>
        <div class="fld"><label>قیمت (تومان) *</label><input type="text" name="price" required inputmode="numeric" value="<?php echo e(isset($r['price']) ? (int)$r['price'] : ''); ?>" dir="ltr" style="text-align:left"><small>فقط عدد؛ مثلاً 7600000</small></div>
        <div class="fld"><label>ترتیب نمایش</label><input type="number" name="sort_order" value="<?php echo (int)($r['sort_order'] ?? 0); ?>"><small>عدد کوچک‌تر، بالاتر نمایش داده می‌شود.</small></div>
        <?php echo img_field((string)($r['image'] ?? '')); ?>
        <div class="fld full"><label class="check"><input type="checkbox" name="is_active" value="1" <?php echo (int)($r['is_active'] ?? 1) ? 'checked' : ''; ?>> نمایش این محصول در سایت</label></div>
      </div><div class="actions" style="margin-top:16px"><button class="btn pri" type="submit"><i class="bi bi-save-fill"></i> ذخیره محصول</button><a class="btn" href="<?php echo e(url(['p' => 'catalog', 'tab' => 'panels'])); ?>">انصراف</a></div></form>
    <?php return [$id ? 'ویرایش تاچ‌پنل' : 'افزودن تاچ‌پنل', 'catalog', ob_get_clean(), $r['product_name'] ?? 'محصول جدید'];
}
function page_scproduct(mysqli $c): array {
    $id = (int)($_GET['id'] ?? 0);
    $r = $id ? db_one($c, "SELECT * FROM showcase_products WHERE id = ?", 'i', [$id]) : null;
    if ($id && !$r) { flash('bad', 'محصول پیدا نشد.'); header('Location: ' . url(['p' => 'catalog', 'tab' => 'showcase'])); exit; }
    $cats = db_all($c, "SELECT cat_key, title FROM showcase_categories ORDER BY sort_order, id");
    if (!$cats) { flash('warn', 'ابتدا کاتالوگ را از بخش «سایر محصولات» وارد دیتابیس کنید.'); header('Location: ' . url(['p' => 'catalog', 'tab' => 'showcase'])); exit; }
    $cur = $r['cat_key'] ?? (string)($_GET['cat'] ?? $cats[0]['cat_key']);
    ob_start(); ?>
    <div id="pageActions"><a class="btn" href="<?php echo e(url(['p' => 'catalog', 'tab' => 'showcase', 'cat' => $cur])); ?>"><i class="bi bi-arrow-right"></i> بازگشت</a></div>
    <form method="post" enctype="multipart/form-data" class="card"><input type="hidden" name="action" value="scprod_save"><input type="hidden" name="id" value="<?php echo $id; ?>"><?php echo csrf_field(); ?>
      <div class="form-grid">
        <div class="fld full"><label>نام محصول *</label><input type="text" name="name" required maxlength="200" value="<?php echo e($r['name'] ?? ''); ?>"></div>
        <div class="fld"><label>دسته *</label><select name="cat_key"><?php foreach ($cats as $ct): ?><option value="<?php echo e($ct['cat_key']); ?>" <?php echo $ct['cat_key'] === $cur ? 'selected' : ''; ?>><?php echo e($ct['title']); ?></option><?php endforeach; ?></select></div>
        <div class="fld"><label>قیمت (تومان) *</label><input type="text" name="price" required inputmode="numeric" value="<?php echo e(isset($r['price']) ? (int)$r['price'] : ''); ?>" dir="ltr" style="text-align:left"></div>
        <div class="fld"><label>ترتیب نمایش</label><input type="number" name="sort_order" value="<?php echo (int)($r['sort_order'] ?? 0); ?>"></div>
        <?php echo img_field((string)($r['image'] ?? '')); ?>
        <div class="fld full"><label class="check"><input type="checkbox" name="is_active" value="1" <?php echo (int)($r['is_active'] ?? 1) ? 'checked' : ''; ?>> نمایش این محصول در سایت</label></div>
      </div><div class="actions" style="margin-top:16px"><button class="btn pri" type="submit"><i class="bi bi-save-fill"></i> ذخیره محصول</button><a class="btn" href="<?php echo e(url(['p' => 'catalog', 'tab' => 'showcase', 'cat' => $cur])); ?>">انصراف</a></div></form>
    <?php return [$id ? 'ویرایش محصول' : 'افزودن محصول', 'catalog', ob_get_clean(), $r['name'] ?? 'محصول جدید'];
}
function page_sccategory(mysqli $c): array {
    $id = (int)($_GET['id'] ?? 0);
    $r = $id ? db_one($c, "SELECT * FROM showcase_categories WHERE id = ?", 'i', [$id]) : null;
    if ($id && !$r) { flash('bad', 'دسته پیدا نشد.'); header('Location: ' . url(['p' => 'catalog', 'tab' => 'showcase'])); exit; }
    ob_start(); ?>
    <div id="pageActions"><a class="btn" href="<?php echo e(url(['p' => 'catalog', 'tab' => 'showcase'])); ?>"><i class="bi bi-arrow-right"></i> بازگشت</a></div>
    <form method="post" class="card"><input type="hidden" name="action" value="sccat_save"><input type="hidden" name="id" value="<?php echo $id; ?>"><?php echo csrf_field(); ?>
      <div class="form-grid">
        <div class="fld"><label>عنوان دسته *</label><input type="text" name="title" required maxlength="120" value="<?php echo e($r['title'] ?? ''); ?>"></div>
        <div class="fld"><label>ترتیب نمایش</label><input type="number" name="sort_order" value="<?php echo (int)($r['sort_order'] ?? 0); ?>"></div>
        <div class="fld full"><label>توضیح کوتاه</label><input type="text" name="subtitle" maxlength="200" value="<?php echo e($r['subtitle'] ?? ''); ?>"></div>
        <div class="fld"><label>آیکون (Bootstrap Icons)</label><input type="text" name="icon" value="<?php echo e($r['icon'] ?? 'bi-box-seam-fill'); ?>" dir="ltr" style="text-align:left"><small>مثلاً bi-shield-lock-fill — فهرست: icons.getbootstrap.com</small></div>
        <div class="fld"><label>رنگ دسته</label><input type="color" name="color" value="<?php echo e($r['color'] ?? '#f59e0b'); ?>" style="padding:4px;height:42px"></div>
        <div class="fld full"><label class="check"><input type="checkbox" name="is_active" value="1" <?php echo (int)($r['is_active'] ?? 1) ? 'checked' : ''; ?>> نمایش این دسته در سایت</label></div>
      </div><div class="actions" style="margin-top:16px"><button class="btn pri" type="submit"><i class="bi bi-save-fill"></i> ذخیره دسته</button></div></form>
    <?php return [$id ? 'ویرایش دسته' : 'دستهٔ جدید', 'catalog', ob_get_clean(), $r['title'] ?? ''];
}

/* ======================= تنظیمات و امنیت ======================= */
function page_settings(mysqli $c): array {
    global $is_https;
    $logins = db_all($c, "SELECT * FROM admin_login_log ORDER BY id DESC LIMIT 8");
    $fails = (int)db_val($c, "SELECT COUNT(*) FROM admin_login_attempts WHERE attempted_at > (NOW() - INTERVAL 1 DAY)");
    $audit = db_all($c, "SELECT * FROM admin_audit ORDER BY id DESC LIMIT 25");
    $upDir = SITE_ROOT_DIR . '/images/uploads'; $upOk = (is_dir($upDir) && is_writable($upDir)) || (!is_dir($upDir) && is_writable(SITE_ROOT_DIR . '/images'));
    $checks = [
        ['اتصال HTTPS', $is_https, 'اتصال امن است.', 'اتصال امن نیست؛ همیشه از https استفاده کنید.'],
        ['آپلود تصویر محصولات', $upOk, 'پوشهٔ images/uploads قابل نوشتن است.', 'پوشهٔ images (یا images/uploads) قابل نوشتن نیست.'],
        ['رمز عبور هش‌شده', true, 'رمز با bcrypt هش می‌شود.', ''],
        ['خروج خودکار', true, 'بعد از ' . fa((int)(IDLE_TIMEOUT / 60)) . ' دقیقه بی‌فعالی.', ''],
    ];
    ob_start(); ?>
    <div class="grid g2e">
      <div>
        <form method="post" class="card"><h2><i class="bi bi-key-fill"></i> تغییر رمز عبور</h2><input type="hidden" name="action" value="change_password"><?php echo csrf_field(); ?>
          <div class="fld" style="margin-bottom:12px"><label>رمز فعلی</label><input type="password" name="cur" required autocomplete="current-password"></div>
          <div class="fld" style="margin-bottom:12px"><label>رمز جدید</label><input type="password" name="n1" required minlength="10" autocomplete="new-password"><small>حداقل ۱۰ کاراکتر، ترکیب حروف انگلیسی و عدد.</small></div>
          <div class="fld" style="margin-bottom:14px"><label>تکرار رمز جدید</label><input type="password" name="n2" required minlength="10" autocomplete="new-password"></div>
          <button class="btn pri" type="submit"><i class="bi bi-shield-check"></i> تغییر رمز</button></form>
        <div class="card"><h2><i class="bi bi-heart-pulse-fill"></i> وضعیت امنیتی و سیستم</h2><ul class="list">
          <?php foreach ($checks as [$lbl, $ok, $okT, $badT]): ?><li><i class="bi <?php echo $ok ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill'; ?>" style="color:<?php echo $ok ? 'var(--green)' : 'var(--amber)'; ?>;font-size:20px"></i><div class="grow"><b><?php echo e($lbl); ?></b><span><?php echo e($ok ? $okT : $badT); ?></span></div></li><?php endforeach; ?>
          <li><i class="bi bi-ban" style="color:var(--red);font-size:20px"></i><div class="grow"><b>تلاش‌های ناموفق ورود (۲۴ ساعت اخیر)</b><span><?php echo fa($fails); ?> مورد</span></div></li></ul></div>
        <div class="card"><h2><i class="bi bi-download"></i> خروجی و پشتیبان‌گیری</h2><div class="actions">
          <a class="btn" href="<?php echo e(url(['export' => 'invoices'])); ?>"><i class="bi bi-receipt"></i> پیش‌فاکتورها</a><a class="btn" href="<?php echo e(url(['export' => 'appointments'])); ?>"><i class="bi bi-calendar2-check"></i> رزروها</a><a class="btn" href="<?php echo e(url(['export' => 'customers'])); ?>"><i class="bi bi-people"></i> مشتریان</a></div>
          <p class="mut" style="margin:12px 0 0;font-size:12.5px">فایل‌ها با فرمت CSV هستند و مستقیم در Excel باز می‌شوند. برای پشتیبان کامل، از phpMyAdmin هم خروجی (Export) بگیرید.</p></div>
      </div>
      <div>
        <div class="card"><h2><i class="bi bi-box-arrow-in-left"></i> ورودهای اخیر به پنل</h2>
          <?php if (!$logins): echo empty_state('bi-clock-history', 'هنوز ورودی ثبت نشده است.'); else: ?><ul class="list"><?php foreach ($logins as $l): ?><li><i class="bi bi-person-check-fill" style="color:var(--green);font-size:19px"></i><div class="grow"><b><?php echo e(jdate($l['created_at'], true)); ?></b><span class="ltr"><?php echo e($l['ip']); ?></span> <span style="font-size:11px"><?php echo e(s_cut((string)$l['user_agent'], 60)); ?></span></div></li><?php endforeach; ?></ul><?php endif; ?></div>
        <div class="card"><h2><i class="bi bi-journal-check"></i> گزارش فعالیت مدیر</h2>
          <?php if (!$audit): echo empty_state('bi-journal', 'هنوز فعالیتی ثبت نشده است.'); else: ?><ul class="list"><?php foreach ($audit as $a): ?><li><div class="grow"><b><?php echo e($a['action']); ?><?php echo $a['entity_id'] ? ' #' . fa($a['entity_id']) : ''; ?></b><span><?php echo e(jdate($a['created_at'], true)); ?><?php echo $a['detail'] ? ' · ' . e($a['detail']) : ''; ?></span></div></li><?php endforeach; ?></ul><?php endif; ?></div>
      </div>
    </div>
    <?php return ['تنظیمات و امنیت', 'settings', ob_get_clean(), 'رمز عبور، گزارش‌ها و وضعیت سیستم'];
}

/* ======================= مسیریاب ======================= */
$page = (string)($_GET['p'] ?? 'dashboard');
$routes = ['dashboard' => 'page_dashboard', 'invoices' => 'page_invoices', 'invoice' => 'page_invoice', 'appointments' => 'page_appointments',
    'customers' => 'page_customers', 'customer' => 'page_customer', 'catalog' => 'page_catalog', 'product' => 'page_product',
    'scproduct' => 'page_scproduct', 'sccategory' => 'page_sccategory', 'settings' => 'page_settings', 'site' => 'page_site', 'notifications' => 'page_notifications'];
if (!isset($routes[$page])) $page = 'dashboard';
[$ptitle, $pactive, $pcontent, $psub] = $routes[$page]($conn);
render_layout($ptitle, $pactive, $pcontent, $psub ?? '');