<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
$host = 'sql205.infinityfree.com';
$username = 'if0_43136691';
$password = 'Ky2p65cI4K';
$dbname = 'if0_43136691_bms_project';
$conn = new mysqli($host, $username, $password, $dbname);
if ($conn->connect_error) {
die("خطا در اتصال به دیتابیس: " . $conn->connect_error);
}
$conn->set_charset("utf8mb4");
// ====== تنظیمات سایت (قابل مدیریت از «تنظیمات سایت» در پنل ادمین) ======
$bms_cfg = [];
$__t = $conn->query("SHOW TABLES LIKE 'admin_settings'");
if ($__t && $__t->num_rows > 0) {
    if ($__cr = $conn->query("SELECT skey, svalue FROM admin_settings WHERE skey LIKE 'site.%'")) {
        while ($__row = $__cr->fetch_assoc()) { $bms_cfg[substr($__row['skey'], 5)] = (string)$__row['svalue']; }
    }
}
function bms_cfg(string $key, string $default = ''): string {
    global $bms_cfg;
    return (isset($bms_cfg[$key]) && $bms_cfg[$key] !== '') ? $bms_cfg[$key] : $default;
}
function bms_txt(string $key, string $default): string { return htmlspecialchars(bms_cfg($key, $default), ENT_QUOTES, 'UTF-8'); }
function bms_int(string $key, int $default, int $min, int $max): int { return max($min, min($max, (int)bms_cfg($key, (string)$default))); }
function bms_fa($v): string { return strtr((string)$v, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']); }
function bms_tel(string $p): string {
    $p = strtr($p, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
    $d = preg_replace('/\D/', '', $p);
    if ($d === '') return '';
    if ($d[0] === '0') $d = '98' . substr($d, 1);
    return '+' . $d;
}
function e_attr_tel(): string { return htmlspecialchars(bms_tel(bms_cfg('contact_phone', '۰۲۱-۰۰۰۰۰۰۰۰')), ENT_QUOTES, 'UTF-8'); }
function bms_closed_days(): array {   // شمارهٔ ISO روز هفته (۱=دوشنبه ... ۷=یکشنبه)
    $raw = bms_cfg('apt_closed_days', '5');
    $out = [];
    foreach (explode(',', $raw) as $d) { $d = (int)trim($d); if ($d >= 1 && $d <= 7) $out[] = $d; }
    return $out;
}
function bms_slots(): array {
    $start = bms_int('apt_start', 9, 0, 22); $end = bms_int('apt_end', 17, 1, 23);
    $step = bms_int('apt_step', 60, 30, 60) === 30 ? 30 : 60;
    if ($end <= $start) { $start = 9; $end = 17; }
    $out = [];
    for ($m = $start * 60; $m <= $end * 60 && count($out) < 60; $m += $step) { $out[] = sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }
    return $out;
}
function bms_day_names(): array { return [1 => 'دوشنبه', 2 => 'سه‌شنبه', 3 => 'چهارشنبه', 4 => 'پنجشنبه', 5 => 'جمعه', 6 => 'شنبه', 7 => 'یکشنبه']; }
function bms_apt_hint(): string {   // متن کوتاه «ساعت و روزهای مشاوره» (بدون HTML)
    $names = bms_day_names(); $closed = bms_closed_days(); $slots = bms_slots();
    $closedTxt = $closed ? implode('، ', array_map(function ($d) use ($names) { return $names[$d]; }, $closed)) . ' تعطیل است' : 'همهٔ روزها باز است';
    return 'ساعت ' . bms_fa((int)$slots[0]) . ' تا ' . bms_fa((int)end($slots)) . ' (' . $closedTxt . ')';
}
function bms_terms(): array {
    $default = "قیمت‌ها بر اساس تجهیزات انتخاب‌شده محاسبه شده‌اند.\nهزینه نصب و راه‌اندازی به‌صورت الزامی معادل {install}٪ مبلغ تجهیزات می‌باشد.\nمبلغ نهایی پس از بررسی شرایط محل پروژه قابل تأیید خواهد بود.\nاین پیش‌فاکتور به منزله قرارداد فروش نمی‌باشد.\nشرایط پرداخت پس از تأیید نهایی پروژه اعلام خواهد شد.\nتاریخ اعتبار این پیش فاکتور تنها پنج روز می باشد.";
    $lines = array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", '', bms_cfg('invoice_terms', $default)))), 'strlen'));
    $pct = bms_fa($GLOBALS['install_percent']);
    return array_map(function ($l) use ($pct) { return htmlspecialchars(str_replace('{install}', $pct, $l), ENT_QUOTES, 'UTF-8'); }, $lines);
}
$install_percent  = bms_int('install_percent', 10, 0, 50);
$install_fraction = $install_percent / 100;
$apt_capacity     = bms_int('apt_capacity', 3, 1, 50);
$apt_days_ahead   = bms_int('apt_days_ahead', 14, 1, 60);
// اعلان پیامکی به مدیر هنگام ثبت پیش‌فاکتور/رزرو (فایل sms_notify.php کنار همین فایل باشد؛ اگر نباشد، سایت عادی کار می‌کند)
if (is_file(__DIR__ . '/sms_notify.php')) { require_once __DIR__ . '/sms_notify.php'; }
$success_msg = "";
// پیام موفقیت یک‌بارمصرف (بعد از ریدایرکت) - فقط یک بار نمایش داده می‌شود
if (!empty($_SESSION['flash_success'])) {
    $success_msg = $_SESSION['flash_success'];
    unset($_SESSION['flash_success']);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_invoice'])) {
$customer_name = trim($_POST['customer_name'] ?? '');
$customer_phone = trim($_POST['customer_phone'] ?? '');
$total_price = floatval($_POST['total_price'] ?? 0);
$selected_items = [];
if (isset($_POST['selected_items']) && is_array($_POST['selected_items'])) {
foreach ($_POST['selected_items'] as $zone => $items) {
if (!is_array($items)) continue;
$zone = trim((string)$zone);
if ($zone === '') continue;
foreach ($items as $product_id => $quantity) {
$product_id = intval($product_id);
$quantity = intval($quantity);
if ($product_id > 0 && $quantity > 0) {
$selected_items[$zone][$product_id] = $quantity;
}
}
}
}
$items_json = json_encode($selected_items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($customer_name !== '' && $customer_phone !== '' && $total_price > 0 && !empty($selected_items)) {
$stmt = $conn->prepare("INSERT INTO invoices (customer_name, customer_phone, total_price, items_json) VALUES (?, ?, ?, ?)");
if ($stmt) {
$stmt->bind_param("ssds", $customer_name, $customer_phone, $total_price, $items_json);
if ($stmt->execute()) {
    $new_invoice_id = $stmt->insert_id; // ← شناسه پیش‌فاکتور جدید
    $success_msg = " پیش‌فاکتور  شما با موفقیت  ثبت شد و به واحد فروش ارسال گردید  !";
    
    // ===== تولید خودکار PDF =====
    try {
        // ساخت URL برای فراخوانی فایل تولید PDF
        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'];
        $path = dirname($_SERVER['PHP_SELF']);
        $pdf_url = $protocol . '://' . $host . $path . '/generate_invoice_pdf.php?id=' . $new_invoice_id . '&save=1';
        
        // فراخوانی فایل با cURL
        if (function_exists('curl_init')) {
            $ch = curl_init($pdf_url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_exec($ch);
            curl_close($ch);
        } else {
            // روش جایگزین اگر cURL فعال نبود
            $context = stream_context_create(['http' => ['timeout' => 30]]);
            @file_get_contents($pdf_url, false, $context);
        }
    } catch (Exception $e) {
        // اگر خطا داد، فقط لاگ می‌گیریم و به کاربر نشون نمی‌دیم
        error_log('خطا در تولید PDF: ' . $e->getMessage());
    }
    // ==============================
    // الگوی Post/Redirect/Get: جلوگیری از ارسال مجدد فرم با رفرش یا ورود دوباره
    $_SESSION['flash_success'] = $success_msg;
    // سابقهٔ پیش‌فاکتورهای ارسال‌شدهٔ همین نشست (برای بخش «مدیریت پیش‌فاکتور»)
    $_SESSION['my_invoices'] = array_slice(array_merge($_SESSION['my_invoices'] ?? [], [[
        'id'    => (int)$new_invoice_id,
        'name'  => $customer_name,
        'total' => $total_price,
        'items' => $selected_items,
        'time'  => date('Y-m-d H:i'),
    ]]), -10);
    $_SESSION['flash_invoice_saved'] = 1;
    $stmt->close();
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    if (function_exists('bms_notify_deferred')) {
        bms_notify_deferred($conn, 'invoice', ['id' => (int)$new_invoice_id, 'name' => $customer_name, 'phone' => $customer_phone, 'total' => $total_price]);
    }
    $conn->close();
    exit;
} else {
    $success_msg = " خطا در ثبت پ ی ش‌فاکتور : " . $stmt->error;
}
$stmt->close();
} else {
$success_msg = "خطا در آماده‌سازی ثبت پیش‌فاکتور: " . $conn->error;
}
} else {
$success_msg = "لطفاً حداقل یک تجهیز انتخاب کرده و اطلاعات مشتری را کامل کنید.";
}
}
$sql = "SELECT * FROM products";
$result = $conn->query($sql);
$products = [];
if ($result && $result->num_rows > 0) {
while ($row = $result->fetch_assoc()) {
$products[] = $row;
}
}
// فقط محصولات فعال، به ترتیبی که در پنل مدیریت تعیین شده (اگر ستون‌های جدید ساخته شده باشند)
if ($products) {
    $products = array_values(array_filter($products, function ($p) { return !isset($p['is_active']) || (int)$p['is_active'] === 1; }));
    usort($products, function ($a, $b) {
        $sa = (int)($a['sort_order'] ?? 0); $sb = (int)($b['sort_order'] ?? 0);
        return $sa === $sb ? ((int)$a['id'] <=> (int)$b['id']) : ($sa <=> $sb);
    });
}
$zones = [
'پذیرایی و هال' => ['icon' => 'bi-house-door-fill', 'title' => 'پذیرایی و هال مدرن'],
'اتاق خواب' => [
    'icon'  => 'bi-lamp-fill',
    'title' => 'اتاق خواب',
    'group' => true,
    'sub'   => [
        'اتاق خواب مستر' => ['icon' => 'bi-lamp-fill', 'title' => 'اتاق خواب مستر', 'desc' => 'نورپردازی، پرده و صحنه‌های آرامش‌بخش'],
        'اتاق خواب کودک' => ['icon' => 'bi-balloon-heart-fill', 'title' => 'اتاق خواب کودک', 'desc' => 'روشنایی ایمن و سرگرم‌کننده برای فضای کودک'],
        'اتاق کار'       => ['icon' => 'bi-briefcase-fill', 'title' => 'اتاق کار', 'desc' => 'تجهیزات هوشمند برای تمرکز و بهره‌وری'],
    ],
],
'آشپزخانه هوشمند' => ['icon' => 'bi-cup-hot-fill', 'title' => 'آشپزخانه و لایتینگ'],
'سیستم حفاظتی و پارکینگ' => ['icon' => 'bi-shield-lock-fill', 'title' => 'سیستم امنیتی و پارکینگ']
];
$appointment_success = "";
$appointment_error = "";
$apt_flash = null;
if (!empty($_SESSION['flash_apt'])) {
    $apt_flash = $_SESSION['flash_apt'];
    unset($_SESSION['flash_apt']);
}
$invoice_saved_flag = !empty($_SESSION['flash_invoice_saved']);
unset($_SESSION['flash_invoice_saved']);
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['apt_name'], $_POST['apt_phone'], $_POST['apt_date'], $_POST['apt_time'])
) {
$apt_name = trim($_POST['apt_name'] ?? '');
$apt_phone = trim($_POST['apt_phone'] ?? '');
$apt_date = trim($_POST['apt_date'] ?? '');
$apt_time = trim($_POST['apt_time'] ?? '');
$apt_notes = trim($_POST['apt_notes'] ?? '');
$errors = [];
if ($apt_name === '' || mb_strlen($apt_name) < 3) $errors[] = 'نام معتبر وارد کنید.';
if (!preg_match('/^09\d{9}$/', $apt_phone)) $errors[] = 'شماره تماس معتبر نیست.';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $apt_date)) $errors[] = 'تاریخ معتبر نیست.';
if (!preg_match('/^\d{2}:\d{2}$/', $apt_time)) $errors[] = 'ساعت معتبر نیست.';
if (empty($errors) && !in_array($apt_time, bms_slots(), true)) $errors[] = 'ساعت انتخاب‌شده خارج از بازهٔ مشاوره است.';
if (empty($errors) && strtotime($apt_date . ' ' . $apt_time) < time()) {
$errors[] = 'نمی‌توانید زمان گذشته را رزرو کنید.';
}
if (empty($errors) && in_array((int)date('N', strtotime($apt_date)), bms_closed_days(), true)) {
$__dn = bms_day_names();
$errors[] = $__dn[(int)date('N', strtotime($apt_date))] . '‌ها روز تعطیل است.';
}
if (empty($errors) && strtotime($apt_date) > strtotime('+' . $apt_days_ahead . ' days 23:59:59')) {
$errors[] = 'این تاریخ خارج از بازهٔ قابل رزرو است.';
}
if (empty($errors)) {
$chk = $conn->prepare("SELECT COUNT(*) as count FROM appointments WHERE appointment_date = ? AND appointment_time = ? AND status != 'cancelled'");
$chk->bind_param("ss", $apt_date, $apt_time);
$chk->execute();
$res = $chk->get_result()->fetch_assoc();
$chk->close();
if ($res['count'] >= $apt_capacity) $errors[] = 'ظرفیت این ساعت تکمیل شده است.';
}
if (empty($errors)) {
$stmt = $conn->prepare("INSERT INTO appointments (customer_name, customer_phone, appointment_date, appointment_time, notes) VALUES (?, ?, ?, ?, ?)");
$stmt->bind_param("sssss", $apt_name, $apt_phone, $apt_date, $apt_time, $apt_notes);
if ($stmt->execute()) {
$appointment_success = bms_cfg('apt_success_msg', 'رزرو شما با موفقیت ثبت شد! همکاران ما به‌زودی با شما تماس خواهند گرفت.');
// الگوی Post/Redirect/Get: جلوگیری از ثبت مجدد با رفرش + نمایش پیام موفقیت پس از بارگذاری
$_SESSION['flash_apt'] = ['msg' => $appointment_success, 'date' => $apt_date, 'time' => $apt_time];
$_SESSION['my_apts'] = array_slice(array_merge($_SESSION['my_apts'] ?? [], [[
    'date' => $apt_date, 'time' => $apt_time, 'created' => date('Y-m-d H:i'),
]]), -10);
$stmt->close();
header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
if (function_exists('bms_notify_deferred')) {
bms_notify_deferred($conn, 'appointment', ['name' => $apt_name, 'phone' => $apt_phone, 'date' => $apt_date, 'time' => $apt_time]);
}
$conn->close();
exit;
} else {
$errors[] = "خطا در ثبت: " . $stmt->error;
}
$stmt->close();
}
if (!empty($errors)) $appointment_error = implode('<br>', $errors);
}
$available_dates = [];
$day_names = bms_day_names();   // کلید = شمارهٔ ISO روز هفته (نام روزها قبلاً دو روز جابه‌جا نمایش داده می‌شد)
$bms_closed = bms_closed_days();
for ($i = 1; $i <= $apt_days_ahead; $i++) {
$ts = strtotime("+{$i} days");
$dow = (int)date('N', $ts);
$available_dates[] = [
'date' => date('Y-m-d', $ts),
'day_name' => $day_names[$dow],
'day_num' => date('d', $ts),
'is_holiday' => in_array($dow, $bms_closed, true)
];
}
$time_slots = bms_slots();

// تعریف آدرس تصاویر برای هر محصول
// (این بخش باید قبل از ساخت productMetaArr باشد تا عکس هر محصول
// در اختیار جاوااسکریپت و در نتیجه در پیش‌فاکتور چاپی هم قرار بگیرد)
$product_images = [
1 => 'images/12pol.webp', // محصول با ID=1
2 => 'images/12pol-plus.webp', // محصول با ID=2
3 => 'images/6Pol.webp', // محصول با ID=3
4 => 'images/photo_30217864822_x.jfif', // محصول با ID=4
5 => 'images/SPIKER.webp', // محصول با ID=5
6 => 'images/20Pol.webp', // محصول با ID=6
7 => 'images/2pol.webp', // محصول با ID=7
8 => 'images/4pol.webp', // محصول با ID=8
9 => 'images/Music-Player.webp', // محصول با ID=9
10 => 'images/panel-wifi.png', // محصول با ID=10
11 => 'images/inspinia-Edited.png', // محصول با ID=11
12 => 'images/1pol.webp', // محصول با ID=12
13 => 'images/8pol-lona-1-scaled.webp', // محصول با ID=13
14 => 'images/panel-sim.webp', // محصول با ID=14
15 => 'images/panel-darb.webp', // محصول با ID=15
16 => 'images/تاچ پنل.jpg', // محصول با ID=16
17 => 'images/TC-5000MH-18B.jpg', // محصول با ID=17
18 => 'images/تاچ-پنل-هشت-اینچ-هوشمند-تویا.jpg', // محصول با ID=18
19 => 'images/تاچ پنل 10.jpg', // محصول با ID=19
20 => 'images/پنل هوشمند تویا.jpg', // محصول با ID=20
21 => 'images/push1.jpg', // محصول با ID=21
22 => 'images/rotaripanel.jpg', // محصول با ID=22
23 => 'images/cr231panel.jpg', // محصول با ID=23





// به همین ترتیب برای بقیه محصولات...
];
// تصویرِ ثبت‌شده در پنل مدیریت (ستون image جدول products) بر آرایهٔ بالا اولویت دارد
foreach ($products as $__p) {
    if (!empty($__p['image'])) { $product_images[(int)$__p['id']] = $__p['image']; }
}

// ========================================================================
// سایر خانواده‌های محصول شرکت (برای بخش «سایر محصولات و راهکارهای هوشمند»)
// نکته برای ادمین سایت: مقادیر زیر نمونه (Placeholder) هستند. نام، قیمت و
// مسیر عکس واقعی محصولات شرکت خودتان را جایگزین کنید. عکس هر محصول را در
// پوشه‌ی images/showcase/<نام‌دسته>/ قرار دهید، مثلاً images/showcase/security/1.jpg
// اگر عکسی برای محصولی موجود نباشد، به‌جای آن یک آیکون شیک نمایش داده می‌شود
// و سایت با خطا مواجه نخواهد شد.
// ========================================================================
$showcase_categories = [
'security' => [
'title'         => 'سیستم‌های امنیتی',
'subtitle'      => 'دوربین، دزدگیر و حفاظت هوشمند از خانه',
'icon'          => 'bi-shield-lock-fill',
'fallback_icon' => 'bi-camera-video-fill',
'color'         => '#ef4444',
'products'      => [
['id' => 3001, 'name' => 'آیفون هوشمند کدینگ مدل TC5000D', 'price' => 60400000, 'image' => 'images/tcda1 (1).svg'],
['id' => 3002, 'name' => 'آیفون تصویری Akuvox R20K', 'price' => 100900000, 'image' => 'images/photo_30220840358_x.jfif'],
['id' => 3003, 'name' => 'آیفون هوشمند Akuvox R29',  'price' => 100000000, 'image' => 'images/photo_30220839294_x.jfif'],
['id' => 3004, 'name' => 'آیفون تصویری هوشمند Akuvox S535',  'price' => 192690000,  'image' => 'images/photo_30220711092_x.jfif'],
['id' => 3005, 'name' => 'آیفون تصویری هوشمند Akuvox S539',  'price' => 150000000, 'images/photo_30220548583_x.jfif'],
['id' => 3006, 'name' => ' Akuvox مدل S532 ',  'price' => 141900000, 'image' => 'images/photo_30220548583_x.jfif'],
['id' => 3007, 'name' => 'سنسور بازشدن در و پنجره',             'price' => 650000,  'image' => 'images/showcase/security/7.jpg'],
['id' => 3008, 'name' => 'دکمه اضطراری هوشمند SOS',             'price' => 780000,  'image' => 'images/showcase/security/8.jpg'],
],
],
'handles' => [
'title'         => 'دستگیره‌های هوشمند',
'subtitle'      => 'ورود امن و بدون کلید به سبک مدرن',
'icon'          => 'bi-door-closed-fill',
'fallback_icon' => 'bi-fingerprint',
'color'         => '#3b82f6',
'products'      => [
['id' => 3101, 'name' => 'دستگیره هوشمند اثر انگشت مدل کلاسیک',   'price' => 4200000, 'image' => 'images/g10.webp'],
['id' => 3102, 'name' => 'دستگیره هوشمند کارتی و رمز عبور',       'price' => 3600000, 'image' => 'images/Retina20.jpg'],
['id' => 3103, 'name' => 'دستگیره هوشمند تشخیص چهره',             'price' => 7500000, 'image' => 'images/P20.jpg'],
['id' => 3104, 'name' => 'دستگیره هوشمند اپلیکیشنی (WiFi)',       'price' => 5100000, 'image' => 'images/rook-H210.jpg'],
['id' => 3105, 'name' => 'دستگیره هوشمند ضدآب ویژه حیاط',         'price' => 4800000, 'image' => 'images/P30.jpg'],
['id' => 3106, 'name' => 'دستگیره هوشمند اداری چندکاربره',        'price' => 6300000, 'image' => 'images/showcase/handles/6.jpg'],
['id' => 3107, 'name' => 'دستگیره هوشمند مینیمال طلایی',          'price' => 4950000, 'image' => 'images/showcase/handles/7.jpg'],
['id' => 3108, 'name' => 'دستگیره هوشمند با باز کردن از راه دور', 'price' => 5700000, 'image' => 'images/showcase/handles/8.jpg'],
],
],
'outlets' => [
'title'         => 'پریزهای توکار هوشمند',
'subtitle'      => 'مدیریت مصرف برق با ظاهری مینیمال',
'icon'          => 'bi-plug-fill',
'fallback_icon' => 'bi-plug-fill',
'color'         => '#10b981',
'products'      => [
['id' => 3201, 'name' => 'پریز توکار هوشمند تک‌خانه',                   'price' => 950000,  'image' => 'images/10058.jpg'],
['id' => 3202, 'name' => 'پریز توکار هوشمند دوخانه',                    'price' => 1350000, 'image' => 'images/10068.jpg'],
['id' => 3203, 'name' => 'پریز توکار هوشمند با پورت شارژ USB-C',        'price' => 1650000, 'image' => 'images/10118.jpg'],
['id' => 3204, 'name' => 'پریز توکار هوشمند با نمایشگر میزان مصرف برق', 'price' => 2100000, 'image' => 'images/10120.jpg'],
['id' => 3205, 'name' => 'پریز توکار هوشمند ضدجرقه',                    'price' => 1150000, 'image' => 'images/factor FBI+.jpg'],
['id' => 3206, 'name' => 'پریز توکار هوشمند صنعتی سه‌فاز',              'price' => 2800000, 'image' => 'images/لومباردی.jpg'],
['id' => 3207, 'name' => 'پریز توکار هوشمند با کنترل اپلیکیشنی',        'price' => 1450000, 'image' => 'images/لومباردی.jpg'],
['id' => 3208, 'name' => 'پریز توکار هوشمند مدل مخفی (پاپ‌آپ)',         'price' => 1950000, 'image' => 'images/showcase/outlets/8.jpg'],
],
],
];

// ====== کاتالوگ «سایر محصولات» از دیتابیس (مدیریت‌شده در پنل ادمین) ======
// اگر در پنل «وارد کردن کاتالوگ» زده شده باشد، دسته‌ها و محصولات از دیتابیس خوانده می‌شوند؛
// در غیر این صورت همان آرایهٔ بالا استفاده می‌شود و سایت مثل قبل کار می‌کند.
$__tbl = $conn->query("SHOW TABLES LIKE 'showcase_categories'");
if ($__tbl && $__tbl->num_rows > 0) {
    $__cats = $conn->query("SELECT * FROM showcase_categories WHERE is_active = 1 ORDER BY sort_order, id");
    if ($__cats && $__cats->num_rows > 0) {
        $__db = [];
        while ($__c = $__cats->fetch_assoc()) {
            $__db[$__c['cat_key']] = [
                'title' => $__c['title'], 'subtitle' => (string)$__c['subtitle'], 'icon' => $__c['icon'],
                'fallback_icon' => $__c['fallback_icon'], 'color' => $__c['color'], 'products' => [],
            ];
        }
        $__pr = $conn->query("SELECT * FROM showcase_products WHERE is_active = 1 ORDER BY sort_order, id");
        if ($__pr) {
            while ($__r = $__pr->fetch_assoc()) {
                if (isset($__db[$__r['cat_key']])) {
                    $__db[$__r['cat_key']]['products'][] = ['id' => (int)$__r['id'], 'name' => $__r['name'], 'price' => (float)$__r['price'], 'image' => (string)$__r['image']];
                }
            }
        }
        $showcase_categories = $__db;
    }
}

// دسته‌ی «تاچ‌پنل‌های هوشمند» به‌صورت خودکار از همان محصولات واقعی جدول
// products ساخته می‌شود؛ نیازی به وارد کردن دستی این دسته نیست.
$panel_products = [];
foreach ($products as $p) {
$pid = (int)$p['id'];
$panel_products[] = [
'id'    => $pid,
'name'  => $p['product_name'],
'price' => (float)$p['price'],
'image' => isset($product_images[$pid]) ? $product_images[$pid] : '',
];
}
$showcase_categories['panels'] = [
'title'         => 'تاچ‌پنل‌های هوشمند',
'subtitle'      => 'کنترل هوشمند روشنایی و تجهیزات با یک لمس',
'icon'          => 'bi-grid-3x3-gap-fill',
'fallback_icon' => 'bi-cpu-fill',
'color'         => '#f59e0b',
'products'      => $panel_products,
];

// ساخت داده‌ی متا (نام/قیمت/عکس) همه‌ی محصولات دسته‌های بالا تا در
// جاوااسکریپت سایت هم برای محاسبه‌ی قیمت و هم نمایش در خلاصه سفارش استفاده شود.
$showcaseMetaArr = [];
foreach ($showcase_categories as $sc_cat) {
foreach ($sc_cat['products'] as $sp) {
$sp_image = (!empty($sp['image']) && file_exists($sp['image'])) ? $sp['image'] : '';
$showcaseMetaArr[(string)$sp['id']] = [
'name'  => $sp['name'],
'price' => (float)$sp['price'],
'image' => $sp_image,
];
}
}
$showcaseMetaJson = json_encode($showcaseMetaArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

// --- ساخت داده‌های JSON برای جاوااسکریپت (اصلاح‌شده) ---
// این مقادیر قبلاً به‌صورت ناقص وسط تگ <script> ساخته می‌شدند که باعث می‌شد
// در صورت هر گونه مشکل در اجرای PHP، کد PHP خام به مرورگر ارسال شود و
// کل اسکریپت صفحه (همه توابع) از کار بیفتد. حالا اینجا، بالای فایل، ساخته می‌شوند.
$productMetaArr = [];
foreach ($products as $product) {
$product_id = (int)$product['id'];
$product_image = isset($product_images[$product_id]) ? $product_images[$product_id] : '';
$productMetaArr[(string)$product['id']] = [
'name' => $product['product_name'],
'price' => (float)$product['price'],
'image' => $product_image
];
}
$productMetaJson = json_encode($productMetaArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$zoneTitlesArr = [];
foreach ($zones as $zoneName => $zone) {
    if (!empty($zone['group']) && !empty($zone['sub'])) {
        foreach ($zone['sub'] as $subName => $subZone) { $zoneTitlesArr[$subName] = $subZone['title']; }
    } else {
        $zoneTitlesArr[$zoneName] = $zone['title'];
    }
}
$zoneTitlesJson = json_encode($zoneTitlesArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo bms_txt('site_title', 'سامانه هوشمند BMS | برآورد آنلاین قیمت'); ?></title>
<link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
<link href="https://cdn.jsdelivr.net/npm/vazirmatn@33.003/Vazirmatn-font-face.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<style>
:root {
--primary-yellow: #f59e0b;
--primary-hover: #d97706;
--bg-color: #121212;
--card-bg: #1e1e1e;
--card-soft: #191919;
--text-color: #f3f4f6;
--text-muted: #9ca3af;
--border-color: #2e2e2e;
--accent-green: #10b981;
--danger: #ef4444;
--danger-soft: rgba(239, 68, 68, .15);
--danger-glow: rgba(239, 68, 68, .4);
}
* { box-sizing: border-box; }
body {
font-family: 'Vazirmatn', sans-serif;
background: var(--bg-color);
color: var(--text-color);
margin: 0;
padding: 40px 20px;
}
.container {
max-width: 1250px;
margin: 0 auto;
background: var(--card-bg);
padding: 35px;
border-radius: 16px;
box-shadow: 0 20px 25px -5px rgba(0, 0, 0, .5);
border: 1px solid var(--border-color);
}
header { text-align: center; margin-bottom: 35px; }
h1 { color: #fff; font-size: 28px; margin: 0 0 10px; }
header p { color: var(--text-muted); font-size: 15px; margin: 0; }
.alert {
background: rgba(16, 185, 129, .1);
color: var(--accent-green);
border: 1px solid var(--accent-green);
padding: 15px;
border-radius: 8px;
margin-bottom: 25px;
text-align: center;
font-weight: 500;
}
.main-grid { display: grid; grid-template-columns: 1fr 1.3fr; gap: 30px; align-items: start; }
@media (max-width: 900px) { .main-grid { grid-template-columns: 1fr; } }
.card-box {
background: rgba(25, 25, 25, .8);
border: 1px solid var(--border-color);
border-radius: 12px;
padding: 25px;
}
.card-box h3 {
margin-top: 0; font-size: 18px; color: var(--primary-yellow);
border-bottom: 1px solid var(--border-color); padding-bottom: 12px; margin-bottom: 20px;
}
.floorplan-wrapper {
position: relative;
background: linear-gradient(145deg, #1a1a1a 0%, #0f0f0f 100%);
border: 1px solid var(--border-color);
border-radius: 14px;
padding: 20px;
margin-bottom: 20px;
overflow: hidden;
}
.floorplan-wrapper::before {
content: '';
position: absolute;
top: -50%;
right: -20%;
width: 400px;
height: 400px;
background: radial-gradient(circle, rgba(245, 158, 11, .08) 0%, transparent 70%);
pointer-events: none;
}
.floorplan-header {
display: flex;
align-items: center;
justify-content: space-between;
margin-bottom: 15px;
position: relative;
z-index: 2;
}
.floorplan-title {
display: flex;
align-items: center;
gap: 10px;
color: var(--primary-yellow);
font-size: 15px;
font-weight: 600;
}
.floorplan-title i { font-size: 18px; }
.floorplan-legend {
display: flex;
gap: 15px;
font-size: 11px;
color: var(--text-muted);
}
.legend-item {
display: flex;
align-items: center;
gap: 6px;
}
.legend-dot {
width: 10px;
height: 10px;
border-radius: 50%;
}
.legend-dot.empty { background: #2a2a2a; border: 1px solid #3a3a3a; }
.legend-dot.selected { background: var(--primary-yellow); box-shadow: 0 0 8px var(--primary-yellow); }
.legend-dot.saved { background: var(--accent-green); box-shadow: 0 0 8px var(--accent-green); }
.floorplan-svg-container {
position: relative;
width: 100%;
aspect-ratio: 4 / 3;
}
.floorplan-svg {
width: 100%;
height: 100%;
display: block;
filter: drop-shadow(0 4px 20px rgba(0, 0, 0, .4));
}
.fp-room {
cursor: pointer;
transition: all .35s cubic-bezier(.4, 0, .2, 1);
transform-origin: center;
}
.fp-room-bg {
fill: #1f1f1f;
stroke: #3a3a3a;
stroke-width: 1.5;
transition: all .35s ease;
}
.fp-room:hover .fp-room-bg {
fill: rgba(245, 158, 11, .12);
stroke: var(--primary-yellow);
stroke-width: 2.5;
filter: drop-shadow(0 0 12px rgba(245, 158, 11, .5));
}
.fp-room.active .fp-room-bg {
fill: rgba(245, 158, 11, .2);
stroke: var(--primary-yellow);
stroke-width: 3;
filter: drop-shadow(0 0 18px rgba(245, 158, 11, .7));
animation: roomPulse 2s ease-in-out infinite;
}
.fp-room.has-items .fp-room-bg {
fill: rgba(16, 185, 129, .08);
stroke: var(--accent-green);
stroke-width: 2;
}
.fp-room.has-items.active .fp-room-bg {
fill: rgba(245, 158, 11, .2);
stroke: var(--primary-yellow);
}
@keyframes roomPulse {
0%, 100% { filter: drop-shadow(0 0 18px rgba(245, 158, 11, .7)); }
50% { filter: drop-shadow(0 0 25px rgba(245, 158, 11, .9)); }
}
.fp-icon {
fill: #4a4a4a;
transition: fill .35s ease, transform .35s ease;
transform-origin: center;
}
.fp-room:hover .fp-icon,
.fp-room.active .fp-icon {
fill: var(--primary-yellow);
}
.fp-room.has-items .fp-icon {
fill: var(--accent-green);
}
.fp-label {
fill: #6b6b6b;
font-family: 'Vazirmatn', sans-serif;
font-size: 16px;
font-weight: 600;
text-anchor: middle;
pointer-events: none;
transition: fill .35s ease;
}
.fp-room:hover .fp-label,
.fp-room.active .fp-label {
fill: #fff;
}
.fp-room.has-items .fp-label {
fill: var(--accent-green);
}
.fp-badge {
opacity: 0;
transition: opacity .4s ease, transform .4s cubic-bezier(.34, 1.56, .64, 1);
transform-origin: center;
transform: scale(0);
pointer-events: none;
}
.fp-room.has-items .fp-badge {
opacity: 1;
transform: scale(1);
animation: badgeBounce .6s cubic-bezier(.34, 1.56, .64, 1);
}
@keyframes badgeBounce {
0% { transform: scale(0); }
60% { transform: scale(1.3); }
100% { transform: scale(1); }
}
.fp-badge-bg {
fill: var(--accent-green);
filter: drop-shadow(0 2px 6px rgba(16, 185, 129, .5));
}
.fp-badge-text {
fill: #fff;
font-family: 'Vazirmatn', sans-serif;
font-size: 13px;
font-weight: 700;
text-anchor: middle;
dominant-baseline: central;
}
.fp-wall-outer {
fill: none;
stroke: #5a5a5a;
stroke-width: 4;
stroke-linejoin: miter;
}
.fp-wall-inner {
fill: none;
stroke: #3a3a3a;
stroke-width: 2;
}
.fp-door {
fill: none;
stroke: var(--primary-yellow);
stroke-width: 1.5;
opacity: .5;
}
.fp-window {
fill: none;
stroke: #4a9eff;
stroke-width: 2;
opacity: .4;
}
.fp-tooltip {
position: absolute;
background: rgba(0, 0, 0, .9);
backdrop-filter: blur(10px);
-webkit-backdrop-filter: blur(10px);
border: 1px solid var(--primary-yellow);
border-radius: 8px;
padding: 8px 14px;
color: #fff;
font-size: 12px;
font-weight: 500;
pointer-events: none;
opacity: 0;
transform: translateY(5px);
transition: opacity .2s ease, transform .2s ease;
z-index: 100;
white-space: nowrap;
box-shadow: 0 8px 20px rgba(0, 0, 0, .5);
}
.fp-tooltip.visible {
opacity: 1;
transform: translateY(0);
}
.fp-tooltip::after {
content: '';
position: absolute;
bottom: -5px;
left: 50%;
transform: translateX(-50%) rotate(45deg);
width: 8px;
height: 8px;
background: rgba(0, 0, 0, .9);
border-right: 1px solid var(--primary-yellow);
border-bottom: 1px solid var(--primary-yellow);
}
.zone-list-compact {
display: grid;
grid-template-columns: repeat(2, 1fr);
gap: 8px;
margin-top: 15px;
}
.zone-btn-compact {
display: flex;
align-items: center;
gap: 8px;
padding: 10px 12px;
background: #2b2b2b;
color: var(--text-color);
border: 1px solid var(--border-color);
border-radius: 8px;
font-size: 12px;
font-family: 'Vazirmatn', sans-serif;
cursor: pointer;
transition: all .25s ease;
text-align: right;
}
.zone-btn-compact i {
font-size: 14px;
color: var(--primary-yellow);
}
.zone-btn-compact:hover,
.zone-btn-compact.active {
background: var(--primary-yellow);
color: #000;
border-color: var(--primary-yellow);
}
.zone-btn-compact:hover i,
.zone-btn-compact.active i {
color: #000;
}
.zone-btn-compact .zone-count {
margin-right: auto;
font-size: 10px;
background: rgba(0,0,0,.2);
padding: 2px 6px;
border-radius: 10px;
font-weight: 600;
}
.zone-btn-compact.active .zone-count {
background: rgba(0,0,0,.3);
}
@media (max-width: 600px) {
.zone-list-compact { grid-template-columns: 1fr; }
}
/* ========================================
طراحی جدید و لوکس برای محصولات
======================================== */
.products-container {
display: flex;
flex-direction: column;
gap: 12px;
max-height: 500px;
overflow-y: auto;
padding: 5px;
}
.products-container::-webkit-scrollbar {
width: 6px;
}
.products-container::-webkit-scrollbar-track {
background: rgba(255, 255, 255, 0.05);
border-radius: 10px;
}
.products-container::-webkit-scrollbar-thumb {
background: var(--primary-yellow);
border-radius: 10px;
}
.product-card {
display: flex;
align-items: center;
gap: 15px;
padding: 16px;
background: linear-gradient(145deg, #1f1f1f 0%, #1a1a1a 100%);
border: 1px solid var(--border-color);
border-radius: 12px;
transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
position: relative;
overflow: hidden;
}
.product-card::before {
content: '';
position: absolute;
top: 0;
right: 0;
width: 4px;
height: 100%;
background: linear-gradient(180deg, var(--primary-yellow) 0%, var(--primary-hover) 100%);
opacity: 0;
transition: opacity 0.3s ease;
}
.product-card:hover {
border-color: var(--primary-yellow);
transform: translateY(-2px);
box-shadow: 0 8px 25px rgba(245, 158, 11, 0.15);
}
.product-card:hover::before {
opacity: 1;
}
.product-card.has-quantity {
background: linear-gradient(145deg, rgba(245, 158, 11, 0.08) 0%, rgba(245, 158, 11, 0.03) 100%);
border-color: rgba(245, 158, 11, 0.3);
}
.product-card.has-quantity::before {
opacity: 1;
}
.product-icon-wrapper {
width: 60px;
height: 60px;
flex-shrink: 0;
background: linear-gradient(145deg, #2a2a2a 0%, #1f1f1f 100%);
border: 2px solid var(--border-color);
border-radius: 12px;
display: flex;
align-items: center;
justify-content: center;
position: relative;
overflow: hidden;
transition: all 0.3s ease;
}
.product-card:hover .product-icon-wrapper {
border-color: var(--primary-yellow);
box-shadow: 0 0 20px rgba(245, 158, 11, 0.2);
}
.product-icon-wrapper::after {
content: '';
position: absolute;
inset: 0;
background: radial-gradient(circle at center, rgba(245, 158, 11, 0.1) 0%, transparent 70%);
opacity: 0;
transition: opacity 0.3s ease;
}
.product-card:hover .product-icon-wrapper::after {
opacity: 1;
}
.product-icon {
font-size: 28px;
color: var(--primary-yellow);
z-index: 1;
transition: transform 0.3s ease;
}
.product-card:hover .product-icon {
transform: scale(1.1);
}
.product-info {
flex: 1;
min-width: 0;
}
.product-name {
display: block;
font-size: 14px;
font-weight: 600;
color: var(--text-color);
margin-bottom: 6px;
transition: color 0.3s ease;
}
.product-card:hover .product-name {
color: var(--primary-yellow);
}
.product-price {
display: flex;
align-items: center;
gap: 6px;
font-size: 12px;
color: var(--text-muted);
font-weight: 500;
}
.product-price i {
font-size: 10px;
color: var(--accent-green);
}
.product-price-amount {
color: var(--accent-green);
font-weight: 700;
font-size: 13px;
}
.quantity-control {
display: flex;
align-items: center;
gap: 8px;
background: rgba(0, 0, 0, 0.3);
padding: 6px;
border-radius: 10px;
border: 1px solid var(--border-color);
transition: all 0.3s ease;
}
.product-card:hover .quantity-control {
border-color: rgba(245, 158, 11, 0.3);
}
.qty-btn {
width: 32px;
height: 32px;
border: none;
background: linear-gradient(145deg, #2a2a2a 0%, #1f1f1f 100%);
color: var(--primary-yellow);
border-radius: 8px;
cursor: pointer;
display: flex;
align-items: center;
justify-content: center;
font-size: 16px;
font-weight: bold;
transition: all 0.2s ease;
border: 1px solid var(--border-color);
}
.qty-btn:hover {
background: var(--primary-yellow);
color: #000;
transform: scale(1.05);
box-shadow: 0 4px 12px rgba(245, 158, 11, 0.3);
}
.qty-btn:active {
transform: scale(0.95);
}
.qty-input {
width: 50px;
padding: 8px 4px;
text-align: center;
background: transparent;
border: none;
color: var(--primary-yellow);
font-weight: bold;
font-size: 16px;
font-family: 'Vazirmatn', sans-serif;
outline: none;
}
.qty-input::-webkit-outer-spin-button,
.qty-input::-webkit-inner-spin-button {
-webkit-appearance: none;
margin: 0;
}
.qty-input[type=number] {
-moz-appearance: textfield;
}
.product-badge {
position: absolute;
top: 10px;
left: 10px;
background: var(--accent-green);
color: #fff;
font-size: 10px;
font-weight: 700;
padding: 3px 8px;
border-radius: 20px;
opacity: 0;
transform: scale(0);
transition: all 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
}
.product-card.has-quantity .product-badge {
opacity: 1;
transform: scale(1);
}
/* ========================================
پایان طراحی محصولات
======================================== */
.qty-input {
width: 70px;
padding: 8px;
text-align: center;
background: #121212;
border: 1px solid var(--border-color);
color: var(--primary-yellow);
font-weight: bold;
border-radius: 6px;
font-family: 'Vazirmatn', sans-serif;
outline: none;
}
.qty-input:focus { border-color: var(--primary-yellow); }
.zone-actions { display: flex; gap: 10px; margin-top: 20px; }
.save-zone-btn, .clear-zone-btn {
flex: 1;
padding: 12px;
border-radius: 8px;
font-family: 'Vazirmatn', sans-serif;
font-weight: bold;
cursor: pointer;
transition: .25s;
}
.save-zone-btn { background: var(--primary-yellow); color: #000; border: 1px solid var(--primary-yellow); }
.save-zone-btn:hover { background: var(--primary-hover); border-color: var(--primary-hover); }
.clear-zone-btn { background: #2b2b2b; color: #fff; border: 1px solid var(--border-color); }
.clear-zone-btn:hover { background: #3a3a3a; }
.selection-summary {
margin-top: 25px;
background: #151515;
border: 1px solid var(--border-color);
border-radius: 12px;
padding: 20px;
}
.selection-summary h3 { margin-bottom: 15px; }
.empty-summary { color: var(--text-muted); text-align: center; padding: 15px 5px; font-size: 13px; }
.saved-zone { border: 1px solid var(--border-color); border-radius: 10px; margin-bottom: 12px; overflow: hidden; }
.saved-zone:last-child { margin-bottom: 0; }
.saved-zone-header {
display: flex;
align-items: center;
justify-content: space-between;
gap: 10px;
padding: 12px 14px;
background: #202020;
}
.saved-zone-header strong { color: var(--primary-yellow); font-size: 14px; }
.edit-zone {
border: 0;
background: transparent;
color: var(--text-muted);
cursor: pointer;
font-family: inherit;
font-size: 12px;
}
.edit-zone:hover { color: var(--primary-yellow); }
.saved-item {
display: flex;
align-items: center;
justify-content: space-between;
gap: 10px;
padding: 9px 14px;
border-top: 1px solid #292929;
font-size: 13px;
}
.saved-item-price { color: var(--text-muted); font-size: 12px; }
.saved-zone-total {
padding: 10px 14px;
border-top: 1px solid #292929;
text-align: left;
color: var(--accent-green);
font-weight: bold;
font-size: 13px;
}
.total-box {
margin-top: 25px;
padding: 18px;
background: rgba(245, 158, 11, .08);
border: 1px solid var(--primary-yellow);
border-radius: 8px;
font-size: 18px;
font-weight: bold;
color: var(--primary-yellow);
text-align: center;
}
.total-box small { display: block; margin-top: 7px; color: var(--text-muted); font-size: 11px; font-weight: normal; }
.form-group { margin-top: 15px; position: relative; }
.form-group label { font-size: 13px; color: var(--text-muted); display: block; transition: color .3s; }
.form-group input {
width: 100%;
padding: 12px;
margin-top: 6px;
background: #121212;
border: 1px solid var(--border-color);
color: #fff;
border-radius: 8px;
font-family: 'Vazirmatn', sans-serif;
outline: none;
transition: border-color .3s, box-shadow .3s, background .3s;
}
.form-group input:focus { border-color: var(--primary-yellow); }
.form-group.has-error label { color: var(--danger); font-weight: 500; }
.form-group.has-error input {
border-color: var(--danger);
background: var(--danger-soft);
box-shadow: 0 0 0 3px var(--danger-glow);
animation: fieldShake .5s cubic-bezier(.36,.07,.19,.97) both;
}
.form-group.has-error::after {
content: attr(data-error-msg);
display: block;
color: var(--danger);
font-size: 11px;
margin-top: 6px;
padding-right: 4px;
animation: fadeSlideDown .4s ease both;
}
.form-group .error-indicator {
position: absolute;
left: 12px;
top: 38px;
color: var(--danger);
font-size: 16px;
opacity: 0;
transition: opacity .3s;
}
.form-group.has-error .error-indicator {
opacity: 1;
animation: pulseIcon 1.5s ease-in-out infinite;
}
@keyframes fieldShake {
10%, 90% { transform: translateX(-1px); }
20%, 80% { transform: translateX(2px); }
30%, 50%, 70% { transform: translateX(-4px); }
40%, 60% { transform: translateX(4px); }
}
@keyframes fadeSlideDown {
from { opacity: 0; transform: translateY(-5px); }
to { opacity: 1; transform: translateY(0); }
}
@keyframes pulseIcon {
0%, 100% { transform: scale(1); opacity: 1; }
50% { transform: scale(1.25); opacity: .7; }
}
.btn-group { display: flex; gap: 10px; margin-top: 20px; }
.submit-btn, .print-btn {
flex: 1;
padding: 14px;
border: none;
border-radius: 8px;
font-size: 15px;
font-family: 'Vazirmatn', sans-serif;
font-weight: bold;
cursor: pointer;
transition: .3s;
}
.submit-btn { background: var(--primary-yellow); color: #000; }
.submit-btn:hover { background: var(--primary-hover); }
.print-btn { background: #333; color: #fff; border: 1px solid var(--border-color); }
.print-btn:hover { background: #444; }
.admin-link {
display: block;
text-align: center;
margin-top: 25px;
color: var(--text-muted);
text-decoration: none;
font-size: 14px;
}
.admin-link:hover { color: var(--primary-yellow); }
.helper-text { color: var(--text-muted); font-size: 12px; line-height: 1.8; margin-top: -8px; margin-bottom: 15px; }
.no-products { color: var(--danger); text-align: center; padding: 20px 0; }
@media (max-width: 600px) {
body { padding: 15px 10px; }
.container { padding: 18px; }
.btn-group, .zone-actions { flex-direction: column; }
.product-card { flex-direction: column; align-items: stretch; }
.product-icon-wrapper { width: 100%; height: 80px; }
}
.modal-overlay {
position: fixed;
inset: 0;
background: rgba(0, 0, 0, .55);
backdrop-filter: blur(10px);
-webkit-backdrop-filter: blur(10px);
display: flex;
align-items: center;
justify-content: center;
z-index: 9999;
opacity: 0;
visibility: hidden;
transition: opacity .35s ease, visibility .35s ease;
padding: 20px;
}
.modal-overlay.active { opacity: 1; visibility: visible; }
.modal-box {
background: linear-gradient(145deg, #1f1f1f 0%, #171717 100%);
border: 1px solid rgba(239, 68, 68, .3);
border-radius: 20px;
padding: 0;
max-width: 460px;
width: 100%;
box-shadow: 0 25px 60px rgba(0, 0, 0, .7), 0 0 0 1px rgba(239, 68, 68, .15), 0 0 40px rgba(239, 68, 68, .1);
transform: scale(.85) translateY(30px);
opacity: 0;
transition: transform .45s cubic-bezier(.34, 1.56, .64, 1), opacity .35s ease;
overflow: hidden;
position: relative;
}
.modal-overlay.active .modal-box { transform: scale(1) translateY(0); opacity: 1; }
.modal-header {
background: linear-gradient(135deg, rgba(239, 68, 68, .15) 0%, rgba(239, 68, 68, .05) 100%);
padding: 28px 28px 20px;
text-align: center;
border-bottom: 1px solid rgba(239, 68, 68, .15);
position: relative;
}
.modal-header::before {
content: '';
position: absolute;
top: -50%;
left: 50%;
transform: translateX(-50%);
width: 200px;
height: 200px;
background: radial-gradient(circle, rgba(239, 68, 68, .25) 0%, transparent 70%);
filter: blur(30px);
pointer-events: none;
}
.modal-icon-wrap {
width: 72px;
height: 72px;
margin: 0 auto 16px;
background: linear-gradient(135deg, #ef4444 0%, #b91c1c 100%);
border-radius: 50%;
display: flex;
align-items: center;
justify-content: center;
box-shadow: 0 10px 25px rgba(239, 68, 68, .4), inset 0 2px 4px rgba(255, 255, 255, .2);
position: relative;
animation: iconBounceIn .7s cubic-bezier(.34, 1.56, .64, 1) .1s both;
}
.modal-icon-wrap i { font-size: 34px; color: #fff; animation: iconWiggle 2s ease-in-out infinite .8s; }
.modal-icon-wrap::after {
content: '';
position: absolute;
inset: -4px;
border-radius: 50%;
border: 2px solid rgba(239, 68, 68, .4);
animation: ringPulse 2s ease-out infinite;
}
@keyframes iconBounceIn {
0% { transform: scale(0) rotate(-180deg); opacity: 0; }
60% { transform: scale(1.15) rotate(10deg); }
100% { transform: scale(1) rotate(0); opacity: 1; }
}
@keyframes iconWiggle {
0%, 100% { transform: rotate(0); }
15% { transform: rotate(-12deg); }
30% { transform: rotate(10deg); }
45% { transform: rotate(-8deg); }
60% { transform: rotate(0); }
}
@keyframes ringPulse {
0% { transform: scale(1); opacity: .8; }
100% { transform: scale(1.5); opacity: 0; }
}
.modal-title { color: #fff; font-size: 20px; font-weight: 700; margin: 0 0 6px; position: relative; }
.modal-subtitle { color: var(--text-muted); font-size: 13px; margin: 0; position: relative; }
.modal-body { padding: 22px 28px; }
.modal-message { color: var(--text-color); font-size: 14px; line-height: 1.9; margin: 0 0 18px; text-align: center; }
.error-list { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 10px; }
.error-list li {
display: flex;
align-items: center;
gap: 12px;
padding: 12px 14px;
background: rgba(239, 68, 68, .08);
border: 1px solid rgba(239, 68, 68, .2);
border-right: 3px solid var(--danger);
border-radius: 10px;
color: #fca5a5;
font-size: 13px;
font-weight: 500;
opacity: 0;
transform: translateX(20px);
animation: listItemIn .4s ease forwards;
}
.error-list li:nth-child(1) { animation-delay: .15s; }
.error-list li:nth-child(2) { animation-delay: .25s; }
.error-list li:nth-child(3) { animation-delay: .35s; }
.error-list li:nth-child(4) { animation-delay: .45s; }
@keyframes listItemIn { to { opacity: 1; transform: translateX(0); } }
.error-list li i { font-size: 18px; color: var(--danger); flex-shrink: 0; }
.error-list li .field-name { color: #fff; font-weight: 600; }
.modal-footer { padding: 0 28px 24px; display: flex; gap: 10px; }
.modal-btn {
flex: 1;
padding: 13px;
border: none;
border-radius: 10px;
font-family: 'Vazirmatn', sans-serif;
font-size: 14px;
font-weight: 700;
cursor: pointer;
transition: all .25s ease;
display: flex;
align-items: center;
justify-content: center;
gap: 8px;
}
.modal-btn-primary {
background: linear-gradient(135deg, #ef4444 0%, #b91c1c 100%);
color: #fff;
box-shadow: 0 6px 18px rgba(239, 68, 68, .35);
}
.modal-btn-primary:hover { transform: translateY(-2px); box-shadow: 0 10px 25px rgba(239, 68, 68, .5); }
.modal-btn-primary:active { transform: translateY(0); }
.modal-close-x {
position: absolute;
top: 14px;
left: 14px;
width: 32px;
height: 32px;
border-radius: 50%;
background: rgba(255, 255, 255, .08);
border: 1px solid rgba(255, 255, 255, .1);
color: #fff;
cursor: pointer;
display: flex;
align-items: center;
justify-content: center;
font-size: 16px;
transition: all .25s;
z-index: 2;
}
.modal-close-x:hover { background: var(--danger); transform: rotate(90deg); }
@media print {
.modal-overlay, .floorplan-wrapper, .zone-list-compact { display: none !important; }
body { background: #fff !important; color: #000 !important; padding: 0; }
.container { background: #fff !important; border: none; box-shadow: none; width: 100%; padding: 0; }
.zones-map, .zone-actions, .submit-btn, .print-btn, .admin-link, .qty-input, .form-group, .helper-text, .edit-zone { display: none !important; }
.main-grid { display: block; }
.calculator-panel, .selection-summary { border: none !important; background: #fff !important; }
.selection-summary { display: block !important; }
.total-box { background: #f1f5f9 !important; color: #000 !important; border: 1px solid #ccc; }
.saved-zone { border: 1px solid #ddd; break-inside: avoid; }
.saved-zone-header { background: #f1f5f9; }
.saved-zone-header strong, .saved-zone-total { color: #000 !important; }
.saved-item { border-color: #ddd; }
h1, .card-box h3 { color: #000 !important; }
header p { color: #555 !important; }
.form-group.has-error input { background: #fff !important; box-shadow: none !important; animation: none !important; }
}
.appointment-modal {
position: fixed; inset: 0; background: rgba(0, 0, 0, .7);
backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px);
display: flex; align-items: center; justify-content: center;
z-index: 9999; opacity: 0; visibility: hidden;
transition: opacity .4s ease, visibility .4s ease; padding: 20px;
}
.appointment-modal.active { opacity: 1; visibility: visible; }
.appointment-box {
background: linear-gradient(145deg, #1f1f1f 0%, #171717 100%);
border: 1px solid rgba(59, 130, 246, .3); border-radius: 20px;
max-width: 650px; width: 100%; max-height: 90vh; overflow-y: auto;
box-shadow: 0 25px 60px rgba(0, 0, 0, .7), 0 0 40px rgba(59, 130, 246, .1);
transform: scale(.85) translateY(30px); opacity: 0;
transition: transform .45s cubic-bezier(.34, 1.56, .64, 1), opacity .35s ease;
position: relative;
}
.appointment-modal.active .appointment-box { transform: scale(1) translateY(0); opacity: 1; }
.appointment-header {
background: linear-gradient(135deg, rgba(59, 130, 246, .15) 0%, rgba(59, 130, 246, .05) 100%);
padding: 28px; text-align: center; border-bottom: 1px solid rgba(59, 130, 246, .15); position: relative;
}
.appointment-icon-wrap {
width: 72px; height: 72px; margin: 0 auto 16px;
background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
border-radius: 50%; display: flex; align-items: center; justify-content: center;
box-shadow: 0 10px 25px rgba(59, 130, 246, .4);
animation: iconBounceIn .7s cubic-bezier(.34, 1.56, .64, 1) .1s both;
}
.appointment-icon-wrap i { font-size: 34px; color: #fff; }
.appointment-title { color: #fff; font-size: 22px; font-weight: 700; margin: 0 0 6px; }
.appointment-subtitle { color: var(--text-muted); font-size: 13px; margin: 0; }
.progress-bar { display: flex; justify-content: space-between; padding: 20px 28px; background: rgba(0,0,0,.2); border-bottom: 1px solid var(--border-color); }
.progress-step { display: flex; flex-direction: column; align-items: center; gap: 6px; flex: 1; position: relative; }
.progress-step:not(:last-child)::after { content: ''; position: absolute; top: 15px; left: 50%; width: 100%; height: 2px; background: var(--border-color); z-index: 0; }
.progress-step.active:not(:last-child)::after { background: #3b82f6; }
.progress-step.completed:not(:last-child)::after { background: #10b981; }
.progress-dot { width: 32px; height: 32px; border-radius: 50%; background: var(--border-color); display: flex; align-items: center; justify-content: center; font-size: 14px; font-weight: 700; color: var(--text-muted); position: relative; z-index: 1; transition: all .3s ease; }
.progress-step.active .progress-dot { background: #3b82f6; color: #fff; box-shadow: 0 0 0 4px rgba(59, 130, 246, .2); }
.progress-step.completed .progress-dot { background: #10b981; color: #fff; }
.progress-label { font-size: 11px; color: var(--text-muted); font-weight: 500; }
.progress-step.active .progress-label { color: #3b82f6; }
.progress-step.completed .progress-label { color: #10b981; }
.step-content { padding: 28px; display: none; }
.step-content.active { display: block; animation: fadeIn .4s ease; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
.calendar-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 8px; margin-bottom: 20px; }
.calendar-day { aspect-ratio: 1; background: #2b2b2b; border: 1px solid var(--border-color); border-radius: 10px; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 4px; cursor: pointer; transition: all .25s ease; }
.calendar-day:hover:not(.disabled):not(.selected) { background: rgba(59, 130, 246, .1); border-color: #3b82f6; transform: translateY(-2px); }
.calendar-day.selected { background: #3b82f6; color: #fff; border-color: #3b82f6; box-shadow: 0 4px 15px rgba(59, 130, 246, .4); }
.calendar-day.disabled { opacity: .3; cursor: not-allowed; }
.calendar-day .day-name { font-size: 10px; color: var(--text-muted); }
.calendar-day.selected .day-name { color: rgba(255, 255, 255, .8); }
.calendar-day .day-num { font-size: 18px; font-weight: 700; }
.calendar-day.holiday .day-name { color: var(--danger); }
.time-slots { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
.time-slot { padding: 14px; background: #2b2b2b; border: 1px solid var(--border-color); border-radius: 10px; text-align: center; cursor: pointer; transition: all .25s ease; font-size: 14px; font-weight: 600; }
.time-slot:hover:not(.disabled):not(.selected) { background: rgba(59, 130, 246, .1); border-color: #3b82f6; }
.time-slot.selected { background: #3b82f6; color: #fff; border-color: #3b82f6; box-shadow: 0 4px 15px rgba(59, 130, 246, .4); }
.time-slot.disabled { opacity: .3; cursor: not-allowed; text-decoration: line-through; }
.time-slot .slot-capacity { font-size: 10px; color: var(--text-muted); margin-top: 4px; font-weight: normal; }
.time-slot.selected .slot-capacity { color: rgba(255, 255, 255, .7); }
.apt-form-group { margin-bottom: 18px; }
.apt-form-group label { display: block; font-size: 13px; color: var(--text-muted); margin-bottom: 6px; font-weight: 500; }
.apt-form-group input, .apt-form-group textarea { width: 100%; padding: 12px; background: #121212; border: 1px solid var(--border-color); color: #fff; border-radius: 8px; font-family: 'Vazirmatn', sans-serif; outline: none; transition: border-color .3s; }
.apt-form-group input:focus, .apt-form-group textarea:focus { border-color: #3b82f6; }
.apt-form-group textarea { resize: vertical; min-height: 80px; }
.modal-actions { display: flex; gap: 10px; margin-top: 24px; }
.modal-btn { flex: 1; padding: 13px; border: none; border-radius: 10px; font-family: 'Vazirmatn', sans-serif; font-size: 14px; font-weight: 700; cursor: pointer; transition: all .25s ease; display: flex; align-items: center; justify-content: center; gap: 8px; }
.modal-btn-secondary { background: #2b2b2b; color: #fff; border: 1px solid var(--border-color); }
.modal-btn-secondary:hover { background: #3a3a3a; }
.modal-btn-primary { background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%); color: #fff; box-shadow: 0 6px 18px rgba(59, 130, 246, .35); }
.modal-btn-primary:hover { transform: translateY(-2px); box-shadow: 0 10px 25px rgba(59, 130, 246, .5); }
.modal-btn-primary:disabled { opacity: .5; cursor: not-allowed; transform: none; }
.success-state { text-align: center; padding: 40px 28px; }
.success-icon { width: 100px; height: 100px; margin: 0 auto 20px; background: linear-gradient(135deg, #10b981 0%, #059669 100%); border-radius: 50%; display: flex; align-items: center; justify-content: center; box-shadow: 0 15px 35px rgba(16, 185, 129, .4); animation: successBounce .8s cubic-bezier(.34, 1.56, .64, 1); }
.success-icon i { font-size: 50px; color: #fff; }
@keyframes successBounce { 0% { transform: scale(0); } 60% { transform: scale(1.2); } 100% { transform: scale(1); } }
.success-title { color: #fff; font-size: 24px; font-weight: 700; margin: 0 0 10px; }
.success-message { color: var(--text-muted); font-size: 14px; line-height: 1.8; margin: 0 0 20px; }
.success-details { background: rgba(16, 185, 129, .08); border: 1px solid rgba(16, 185, 129, .2); border-radius: 12px; padding: 20px; text-align: right; }
.success-details-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid rgba(16, 185, 129, .1); }
.success-details-row:last-child { border-bottom: none; }
.success-details-label { color: var(--text-muted); font-size: 13px; }
.success-details-value { color: #10b981; font-weight: 600; font-size: 13px; }
.confetti { position: fixed; top: -10px; width: 10px; height: 10px; opacity: 0; pointer-events: none; z-index: 10000; }
@keyframes confettiFall { 0% { transform: translateY(0) rotate(0deg); opacity: 1; } 100% { transform: translateY(100vh) rotate(720deg); opacity: 0; } }
.appointment-btn {
background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
color: #fff; box-shadow: 0 4px 15px rgba(59, 130, 246, .3);
}
.appointment-btn:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(59, 130, 246, .5); }
/* ========================================
طراحی بخش هزینه نصب و راه‌اندازی
======================================== */
.total-box {
margin-top: 25px;
padding: 22px;
background: linear-gradient(145deg, rgba(245, 158, 11, .1) 0%, rgba(245, 158, 11, .05) 100%);
border: 1px solid var(--primary-yellow);
border-radius: 14px;
position: relative;
overflow: hidden;
}
.total-box::before {
content: '';
position: absolute;
top: -50%;
right: -20%;
width: 200px;
height: 200px;
background: radial-gradient(circle, rgba(245, 158, 11, .15) 0%, transparent 70%);
pointer-events: none;
}
.total-base {
display: flex;
align-items: center;
justify-content: space-between;
gap: 15px;
flex-wrap: wrap;
position: relative;
z-index: 1;
}
.total-label {
display: flex;
align-items: center;
gap: 8px;
font-size: 15px;
font-weight: 600;
color: var(--primary-yellow);
}
.total-label i { font-size: 18px; }
.total-amount {
font-size: 26px;
font-weight: 800;
color: #fff;
letter-spacing: 1px;
}
.total-unit {
font-size: 13px;
color: var(--text-muted);
font-weight: 500;
}
/* بخش هزینه نصب */
.installation-fee {
margin-top: 18px;
padding: 14px 16px;
background: rgba(0, 0, 0, .3);
border: 1px solid rgba(255, 255, 255, .08);
border-radius: 10px;
display: flex;
align-items: center;
justify-content: space-between;
gap: 12px;
position: relative;
z-index: 1;
transition: all .3s ease;
}
.installation-fee:hover {
border-color: rgba(245, 158, 11, .3);
background: rgba(0, 0, 0, .4);
}
.install-info {
display: flex;
align-items: center;
gap: 10px;
color: var(--text-color);
font-size: 14px;
font-weight: 500;
}
.install-info i {
font-size: 18px;
color: var(--primary-yellow);
}
.install-percent {
background: rgba(245, 158, 11, .2);
color: var(--primary-yellow);
padding: 3px 8px;
border-radius: 6px;
font-size: 11px;
font-weight: 700;
margin-right: 5px;
}
/* Toggle Switch */
.install-toggle {
position: relative;
display: inline-block;
width: 52px;
height: 28px;
flex-shrink: 0;
}
.install-toggle input {
opacity: 0;
width: 0;
height: 0;
}
.toggle-slider {
position: absolute;
cursor: pointer;
inset: 0;
background: #2b2b2b;
border: 1px solid var(--border-color);
border-radius: 28px;
transition: all .35s cubic-bezier(.4, 0, .2, 1);
}
.toggle-slider::before {
content: '';
position: absolute;
height: 22px;
width: 22px;
right: 2px;
bottom: 2px;
background: #fff;
border-radius: 50%;
transition: all .35s cubic-bezier(.4, 0, .2, 1);
box-shadow: 0 2px 6px rgba(0,0,0,.3);
}
.install-toggle input:checked + .toggle-slider {
background: linear-gradient(135deg, var(--primary-yellow) 0%, var(--primary-hover) 100%);
border-color: var(--primary-yellow);
box-shadow: 0 0 15px rgba(245, 158, 11, .4);
}
.install-toggle input:checked + .toggle-slider::before {
transform: translateX(-24px);
}
/* بخش قیمت نهایی */
.total-final {
margin-top: 15px;
padding: 15px;
background: rgba(0, 0, 0, .25);
border-radius: 10px;
border: 1px solid rgba(16, 185, 129, .2);
position: relative;
z-index: 1;
animation: slideDown .4s cubic-bezier(.34, 1.56, .64, 1);
}
@keyframes slideDown {
from { opacity: 0; transform: translateY(-10px); }
to { opacity: 1; transform: translateY(0); }
}
.final-row {
display: flex;
justify-content: space-between;
align-items: center;
padding: 6px 0;
font-size: 13px;
}
.final-label {
color: var(--text-muted);
display: flex;
align-items: center;
gap: 6px;
}
.final-label i { color: var(--primary-yellow); font-size: 14px; }
.final-value {
color: var(--text-color);
font-weight: 600;
font-size: 14px;
}
.install-row .final-label i { color: var(--accent-green); }
.install-value { color: var(--accent-green); }
.final-divider {
height: 1px;
background: linear-gradient(90deg, transparent, rgba(245, 158, 11, .3), transparent);
margin: 8px 0;
}
.total-row { padding-top: 10px; }
.total-row .final-label {
color: var(--primary-yellow);
font-weight: 700;
font-size: 14px;
}
.total-row .final-label i { color: var(--primary-yellow); }
.total-value {
color: var(--primary-yellow);
font-weight: 800;
font-size: 18px;
text-shadow: 0 0 20px rgba(245, 158, 11, .3);
}
@media (max-width: 600px) {
.total-base { flex-direction: column; align-items: flex-start; }
.total-amount { font-size: 22px; }
.installation-fee { flex-direction: column; align-items: stretch; }
.install-info { justify-content: center; }
.install-toggle { align-self: center; }
}
/* =========================================================
BMS — Mobile Luxury Responsive Layer
فقط استایل‌های ریسپانسیو؛ منطق PHP/JS و ساختار اصلی دست‌نخورده
========================================================= */
@media (max-width: 768px) {
html {
-webkit-text-size-adjust: 100%;
text-size-adjust: 100%;
scroll-behavior: smooth;
}
body {
padding: 12px 8px 28px;
overflow-x: hidden;
background:
radial-gradient(circle at 50% -10%, rgba(245,158,11,.08), transparent 38%),
var(--bg-color);
}
.container {
width: 100%;
max-width: 100%;
padding: 18px 12px 24px;
border-radius: 18px;
box-shadow: 0 18px 45px rgba(0,0,0,.55);
}
header {
margin-bottom: 22px;
padding: 4px 6px 0;
}
h1 {
font-size: clamp(21px, 6vw, 27px);
line-height: 1.55;
margin-bottom: 7px;
}
header p {
font-size: 12px;
line-height: 1.9;
}
.alert {
margin: 0 0 18px;
padding: 12px 10px;
border-radius: 12px;
font-size: 12px;
line-height: 1.8;
}
.main-grid {
display: flex;
flex-direction: column;
gap: 14px;
}
.card-box {
width: 100%;
padding: 14px;
border-radius: 16px;
background: rgba(25,25,25,.88);
}
.card-box h3 {
font-size: 15px;
line-height: 1.7;
padding-bottom: 10px;
margin-bottom: 14px;
}
/* نقشه ساختمان */
.floorplan-wrapper {
padding: 11px;
margin-bottom: 13px;
border-radius: 15px;
}
.floorplan-header {
flex-direction: column;
align-items: stretch;
gap: 10px;
margin-bottom: 10px;
}
.floorplan-title {
justify-content: center;
text-align: center;
font-size: 12px;
line-height: 1.8;
}
.floorplan-title i {
font-size: 17px;
}
.floorplan-legend {
justify-content: center;
gap: 12px;
font-size: 10px;
flex-wrap: wrap;
}
.floorplan-svg-container {
width: 100%;
aspect-ratio: 1 / .82;
min-height: 255px;
overflow: hidden;
border-radius: 12px;
background: rgba(0,0,0,.14);
}
.floorplan-svg {
width: 100%;
height: 100%;
}
.fp-label {
font-size: 18px;
}
.fp-tooltip {
display: none;
}
.helper-text {
margin: 0 2px 10px;
font-size: 11px;
text-align: center;
}
/* انتخاب فضاها — دو ستونه برای لمس راحت */
.zone-list-compact {
grid-template-columns: repeat(2, minmax(0, 1fr));
gap: 8px;
margin-top: 8px;
}
.zone-btn-compact {
min-height: 48px;
padding: 9px 9px;
gap: 7px;
border-radius: 11px;
font-size: 11px;
line-height: 1.55;
justify-content: flex-start;
-webkit-tap-highlight-color: transparent;
}
.zone-btn-compact i {
flex: 0 0 auto;
font-size: 15px;
}
.zone-btn-compact span:not(.zone-count) {
min-width: 0;
overflow: hidden;
text-overflow: ellipsis;
white-space: nowrap;
}
.zone-btn-compact .zone-count {
flex: 0 0 auto;
margin-right: auto;
padding: 2px 6px;
font-size: 9px;
}
/* پنل محصولات */
.calculator-panel {
order: 2;
}
.products-container {
display: grid;
grid-template-columns: repeat(2, 1fr);
max-height: 520px;
height: auto;
overflow-y: auto;
padding: 6px 8px 6px 2px;
gap: 10px;
}
.product-card {
flex-direction: column;
align-items: center;
text-align: center;
gap: 8px;
min-height: auto;
padding: 14px 8px 12px;
border-radius: 14px;
}
.product-card::before {
top: 0;
right: 0;
left: 0;
width: 100%;
height: 3px;
}
.product-card:hover {
transform: none;
box-shadow: none;
}
.product-image-wrapper {
width: 52px;
height: 52px;
margin: 0 auto;
}
.product-info {
min-width: 0;
width: 100%;
}
.product-name {
font-size: 11.5px;
line-height: 1.55;
margin-bottom: 2px;
display: -webkit-box;
-webkit-line-clamp: 2;
-webkit-box-orient: vertical;
overflow: hidden;
min-height: 34px;
}
.product-price {
justify-content: center;
gap: 4px;
font-size: 9px;
white-space: nowrap;
}
.product-price-amount {
font-size: 11px;
}
.quantity-control {
width: 100%;
justify-content: space-between;
gap: 4px;
padding: 4px;
border-radius: 10px;
margin-top: 2px;
}
.qty-btn {
width: 32px;
height: 32px;
min-width: 32px;
border-radius: 8px;
font-size: 14px;
}
.qty-input,
.product-card .qty-input {
flex: 1;
width: auto;
padding: 6px 1px;
font-size: 13px;
border-radius: 7px;
}
.product-badge {
top: 6px;
left: 50%;
right: auto;
transform: translateX(-50%) scale(0);
font-size: 8px;
padding: 2px 6px;
}
.product-card.has-quantity .product-badge {
transform: translateX(-50%) scale(1);
}
/* دکمه‌های ذخیره */
.zone-actions {
display: grid;
grid-template-columns: 1fr 1fr;
gap: 8px;
margin-top: 14px;
}
.save-zone-btn,
.clear-zone-btn {
min-height: 46px;
padding: 10px 8px;
border-radius: 11px;
font-size: 12px;
}
/* خلاصه انتخاب‌ها */
.selection-summary {
margin-top: 14px;
padding: 13px;
border-radius: 15px;
}
.selection-summary h3 {
margin-bottom: 12px;
}
.saved-zone {
margin-bottom: 9px;
border-radius: 12px;
}
.saved-zone-header {
padding: 10px 11px;
}
.saved-zone-header strong {
font-size: 12px;
}
.edit-zone {
font-size: 10px;
padding: 5px;
}
.saved-item {
padding: 8px 11px;
gap: 7px;
font-size: 11px;
}
.saved-item-price {
font-size: 10px;
white-space: nowrap;
}
.saved-zone-total {
padding: 9px 11px;
font-size: 11px;
}
.empty-summary {
padding: 12px 5px;
font-size: 11px;
}
/* جمع کل */
.total-box {
margin-top: 14px;
padding: 14px 11px;
border-radius: 12px;
font-size: 15px;
}
.total-box small {
font-size: 9px;
line-height: 1.7;
}
.total-base {
gap: 8px;
}
.total-amount {
font-size: 21px;
}
.installation-fee {
gap: 10px;
}
.install-info {
font-size: 11px;
}
.install-toggle {
transform: scale(.95);
}
.final-row {
font-size: 11px;
gap: 10px;
}
.final-value,
.total-row .final-label {
font-size: 12px;
}
.total-value {
font-size: 16px;
}
/* فرم اطلاعات مشتری */
.form-group {
margin-top: 12px;
}
.form-group label {
font-size: 11px;
}
.form-group input {
min-height: 46px;
padding: 11px;
margin-top: 5px;
border-radius: 10px;
font-size: 13px;
}
.form-group .error-indicator {
top: 35px;
left: 10px;
}
.btn-group {
display: grid;
grid-template-columns: 1fr 1fr;
gap: 8px;
margin-top: 14px;
}
.submit-btn,
.print-btn {
min-height: 48px;
padding: 11px 7px;
border-radius: 11px;
font-size: 12px;
}
.admin-link {
margin-top: 17px;
font-size: 11px;
}
/* مودال خطا */
.modal-overlay {
align-items: flex-end;
padding: 8px;
}
.modal-box {
width: 100%;
max-width: 100%;
max-height: 92vh;
border-radius: 20px 20px 14px 14px;
}
.modal-header {
padding: 22px 16px 15px;
}
.modal-icon-wrap {
width: 58px;
height: 58px;
margin-bottom: 11px;
}
.modal-icon-wrap i {
font-size: 27px;
}
.modal-title {
font-size: 17px;
}
.modal-subtitle {
font-size: 11px;
}
.modal-body {
padding: 16px;
}
.modal-message {
font-size: 12px;
line-height: 1.9;
}
.error-list {
gap: 7px;
}
.error-list li {
padding: 10px;
gap: 8px;
font-size: 11px;
}
.error-list li i {
font-size: 15px;
}
.modal-footer {
padding: 0 16px 17px;
}
.modal-btn {
min-height: 46px;
padding: 10px;
font-size: 12px;
border-radius: 10px;
}
.modal-close-x {
top: 10px;
left: 10px;
width: 30px;
height: 30px;
}
/* مودال رزرو مشاوره */
.appointment-modal {
align-items: flex-end;
padding: 0;
}
.appointment-box {
width: 100%;
max-width: 100%;
max-height: 96vh;
border-radius: 22px 22px 0 0;
overflow-y: auto;
-webkit-overflow-scrolling: touch;
}
.appointment-header {
padding: 20px 16px 15px;
}
.appointment-icon-wrap {
width: 58px;
height: 58px;
margin-bottom: 10px;
}
.appointment-icon-wrap i {
font-size: 27px;
}
.appointment-title {
font-size: 18px;
}
.appointment-subtitle {
font-size: 11px;
line-height: 1.8;
}
.progress-bar {
padding: 13px 12px;
}
.progress-dot {
width: 29px;
height: 29px;
font-size: 12px;
}
.progress-label {
font-size: 9px;
}
.step-content {
padding: 17px 14px;
}
.calendar-grid {
gap: 5px;
margin-bottom: 14px;
}
.calendar-day {
min-width: 0;
border-radius: 8px;
gap: 2px;
}
.calendar-day .day-name {
font-size: 8px;
}
.calendar-day .day-num {
font-size: 14px;
}
.time-slots {
grid-template-columns: repeat(3, 1fr);
gap: 7px;
}
.time-slot {
min-height: 47px;
padding: 9px 4px;
border-radius: 9px;
font-size: 12px;
}
.time-slot .slot-capacity {
font-size: 8px;
}
.apt-form-group {
margin-bottom: 13px;
}
.apt-form-group label {
font-size: 11px;
}
.apt-form-group input,
.apt-form-group textarea {
min-height: 45px;
padding: 10px;
border-radius: 9px;
font-size: 13px;
}
.apt-form-group textarea {
min-height: 75px;
}
.modal-actions {
gap: 7px;
margin-top: 16px;
}
.success-state {
padding: 28px 16px;
}
.success-icon {
width: 78px;
height: 78px;
}
.success-icon i {
font-size: 39px;
}
.success-title {
font-size: 19px;
}
.success-message {
font-size: 12px;
}
.success-details {
padding: 13px;
border-radius: 11px;
}
.success-details-row {
padding: 7px 0;
}
.success-details-label,
.success-details-value {
font-size: 11px;
}
}
/* موبایل‌های خیلی کوچک */
@media (max-width: 390px) {
body {
padding: 8px 5px 22px;
}
.container {
padding: 15px 9px 20px;
border-radius: 16px;
}
.card-box {
padding: 11px;
}
.zone-list-compact {
gap: 6px;
}
.zone-btn-compact {
min-height: 45px;
padding: 8px 7px;
font-size: 10px;
}
.product-card {
grid-template-columns: 52px minmax(0,1fr) auto;
gap: 7px;
padding: 8px;
}
.product-icon-wrapper {
width: 52px;
height: 52px;
}
.quantity-control {
gap: 2px;
padding: 3px;
}
.qty-btn {
width: 30px;
height: 30px;
min-width: 30px;
}
.product-card .qty-input {
width: 30px;
font-size: 13px;
}
.product-price {
display: block;
line-height: 1.6;
white-space: normal;
}
.product-price i {
display: none;
}
.product-price-amount {
font-size: 10px;
}
.btn-group,
.zone-actions {
grid-template-columns: 1fr;
}
.floorplan-svg-container {
min-height: 220px;
}
.fp-label {
font-size: 20px;
}
}
/* لمس موبایل: حذف رفتار hover و بهبود tap */
@media (hover: none) and (pointer: coarse) {
.product-card:hover,
.qty-btn:hover,
.zone-btn-compact:hover,
.save-zone-btn:hover,
.clear-zone-btn:hover,
.submit-btn:hover,
.print-btn:hover {
transform: none;
box-shadow: none;
}
.zone-btn-compact,
.qty-btn,
.save-zone-btn,
.clear-zone-btn,
.submit-btn,
.print-btn,
.modal-btn,
.calendar-day,
.time-slot {
touch-action: manipulation;
}
}
/* =========================================================
BMS PROFESSIONAL INVOICE - A4 PRINT
========================================================= */
#professionalInvoice {
display: none;
}
.invoice-page {
direction: rtl;
width: 210mm;
min-height: 297mm;
background: #fff;
color: #202020;
font-family: 'Vazirmatn', Tahoma, sans-serif;
box-sizing: border-box;
position: relative;
overflow: hidden;
padding-bottom: 30mm;
}
/* نوار طلایی سمت راست */
.invoice-page::after {
content: "";
position: absolute;
top: 0;
right: 0;
width: 8mm;
height: 100%;
background: #f5b900;
}
/* ================= HEADER ================= */
.invoice-header {
height: 43mm;
background: #fff;
border-bottom: 1px solid #ddd;
display: flex;
align-items: center;
padding: 5mm 15mm 5mm 13mm;
box-sizing: border-box;
position: relative;
}
/* نوار مشکی تمام‌عرض حذف شد؛ نوار کوتاه بالای لوگو داخل خود تصویر لوگو قرار دارد */
.invoice-header::before {
content: none;
}
/* لوگو */
.invoice-logo-box {
background: transparent;
align-self: flex-start;
margin-top: -5mm;
margin-right: 12mm;
flex-shrink: 0;
line-height: 0;
}
.invoice-logo-box img {
display: block;
height: 39mm;
width: auto;
}
.invoice-logo-text {
color: #fff;
font-family: 'Vazirmatn', Tahoma, sans-serif;
font-size: 20px;
letter-spacing: 2px;
text-align: center;
}
.invoice-logo-sub {
display: block;
font-family: 'Vazirmatn', Tahoma, sans-serif;
font-size: 7px;
letter-spacing: 0;
margin-top: 2px;
}
/* متن سربرگ */
.invoice-header-center {
flex: 1;
text-align: center;
}
.invoice-bismillah {
font-size: 15px;
font-weight: 700;
margin-bottom: 6mm;
}
.invoice-main-title {
display: inline-block;
font-size: 21px;
font-weight: 900;
border-bottom: 2px solid #222;
padding-bottom: 2mm;
}
.invoice-header-right {
width: 40mm;
text-align: center;
}
.invoice-document-label {
font-size: 10px;
color: #777;
margin-bottom: 2mm;
}
.invoice-document-number {
font-size: 12px;
font-weight: 900;
}
/* ================= INFO ================= */
.invoice-information {
display: grid;
grid-template-columns: 1fr 1fr;
gap: 5mm;
margin: 7mm 13mm 5mm 13mm;
}
.invoice-info-card {
border: 1px solid #d9d9d9;
border-radius: 2mm;
padding: 4mm 5mm;
}
.invoice-info-heading {
font-weight: 900;
font-size: 11px;
border-bottom: 1px solid #e3b000;
padding-bottom: 2.5mm;
margin-bottom: 3mm;
}
.invoice-info-line {
display: flex;
justify-content: space-between;
gap: 5mm;
font-size: 9.5px;
margin-bottom: 2mm;
}
.invoice-info-line span:first-child {
color: #777;
}
.invoice-info-line span:last-child {
font-weight: 700;
}
/* ================= INTRO ================= */
.invoice-introduction {
margin: 4mm 13mm;
padding: 4mm 5mm;
border-right: 3px solid #e5b300;
background: #faf8f1;
font-size: 9.5px;
line-height: 2;
}
/* ================= TABLE ================= */
.invoice-section-heading {
margin: 6mm 13mm 0;
padding: 3mm 4mm;
background: #171717;
color: #fff;
font-size: 11px;
font-weight: 900;
border-right: 3px solid #f5b900;
}
.invoice-table-container {
margin: 0 13mm;
}
.invoice-table {
width: 100%;
border-collapse: collapse;
font-size: 8.5px;
}
.invoice-table th {
background: #fff;
vertical-align: middle;
border: 1px solid #d5d5d5;
padding: 3mm 2mm;
font-weight: 900;
text-align: center;
}
.invoice-table td {
border: 1px solid #d5d5d5;
padding: 2.7mm 2mm;
text-align: center;
vertical-align: middle;
}
/* جلوگیری از تداخل با استایل کارت محصولات سایت (.product-name) */
.invoice-table td.product-name {
display: table-cell;
font-size: inherit;
line-height: inherit;
margin: 0;
min-height: 0;
overflow: visible;
-webkit-line-clamp: unset;
-webkit-box-orient: unset;
text-align: right;
font-weight: 700;
}
.invoice-table .product-image-cell {
padding: 1.5mm;
width: 14mm;
}
.invoice-table .product-image-cell img {
width: 11mm;
height: 11mm;
object-fit: cover;
border: none;
border-radius: 0;
display: block;
margin: 0 auto;
-webkit-print-color-adjust: exact;
print-color-adjust: exact;
}
.invoice-table .product-image-cell .no-image {
width: 11mm;
height: 11mm;
margin: 0 auto;
display: flex;
align-items: center;
justify-content: center;
background: #f2f2f2;
border: none;
border-radius: 0;
color: #999;
font-size: 12px;
}
.invoice-table .zone-row td {
border-color: #171717;
background: #171717;
color: #fff;
text-align: right;
font-weight: 900;
padding: 2.5mm 3mm;
}
/* ================= TOTAL ================= */
.invoice-financial {
display: grid;
grid-template-columns: 1fr 1fr;
gap: 5mm;
margin: 6mm 13mm;
}
.invoice-totals {
border: 1px solid #d7d7d7;
border-radius: 2mm;
padding: 4mm;
}
.invoice-total-line {
display: flex;
justify-content: space-between;
padding: 2.5mm 0;
font-size: 10px;
border-bottom: 1px dashed #ddd;
}
.invoice-total-line:last-child {
border-bottom: none;
}
.invoice-final-total {
margin-top: 3mm;
background: #171717;
color: #fff;
padding: 4mm;
border-radius: 2mm;
display: flex;
justify-content: space-between;
align-items: center;
}
.invoice-final-total strong {
color: #fff;
font-size: 14px;
}
/* ================= CONDITIONS ================= */
.invoice-conditions {
border: 1px solid #d7d7d7;
border-radius: 2mm;
padding: 4mm 5mm;
}
.invoice-conditions-title {
font-size: 10.5px;
font-weight: 900;
margin-bottom: 2mm;
}
.invoice-conditions ul {
margin: 0;
padding-right: 5mm;
}
.invoice-conditions li {
font-size: 8.5px;
line-height: 2;
margin-bottom: 1mm;
}
/* ================= SIGNATURE ================= */
.invoice-signatures {
display: grid;
grid-template-columns: 1fr 1fr;
gap: 30mm;
margin: 8mm 25mm;
text-align: center;
font-size: 10px;
font-weight: 700;
}
.invoice-signature-line {
width: 45mm;
border-bottom: 1px solid #777;
margin: 12mm auto 2mm;
}
/* ================= FOOTER ================= */
.invoice-footer {
position: absolute;
bottom: 0;
right: 0;
left: 0;
height: 24mm;
background: #171717;
color: #fff;
border-top: 2px solid #f5b900;
padding: 0 13mm;
display: flex;
align-items: center;
justify-content: space-between;
box-sizing: border-box;
}
.invoice-footer-item {
font-size: 8px;
color: #ddd;
}
.invoice-footer-brand {
color: #f5c000;
font-size: 16px;
font-weight: 900;
}
/* =========================================================
PRINT
========================================================= */
@media print {
@page {
size: A4 portrait;
margin: 0;
}
html,
body {
margin: 0 !important;
padding: 0 !important;
background: #fff !important;
}
body > * {
display: none !important;
}
#professionalInvoice {
display: block !important;
}
#professionalInvoice,
#professionalInvoice * {
visibility: visible !important;
}
.invoice-page {
display: block !important;
width: 210mm;
min-height: 297mm;
}
}
/* =========================================================
MOBILE PREVIEW
========================================================= */
@media screen and (max-width: 768px) {
#professionalInvoice {
width: 100%;
}
.invoice-page {
width: 100%;
min-height: auto;
padding-bottom: 0;
}
.invoice-header {
height: auto;
min-height: 180px;
padding: 25px 20px;
}
.invoice-logo-box {
margin-top: -25px;
margin-right: 12px;
}
.invoice-logo-box img {
height: 150px;
}
.invoice-main-title {
font-size: 17px;
}
.invoice-information,
.invoice-financial {
grid-template-columns: 1fr;
margin-left: 15px;
margin-right: 15px;
}
.invoice-introduction,
.invoice-section-heading,
.invoice-table-container {
margin-left: 15px;
margin-right: 15px;
}
.invoice-table-container {
overflow-x: auto;
}
.invoice-table {
min-width: 700px;
}
.invoice-footer {
position: relative;
height: auto;
min-height: 80px;
flex-wrap: wrap;
gap: 12px;
padding: 15px;
}
}
/* ========================================
استایل جدید و لوکس کارت محصولات (تصویر محصول)
======================================== */
.products-container {
display: flex;
flex-direction: column;
gap: 12px;
max-height: 500px;
overflow-y: auto;
padding: 5px;
}
.products-container::-webkit-scrollbar { width: 6px; }
.products-container::-webkit-scrollbar-track { background: rgba(255, 255, 255, 0.05); border-radius: 10px; }
.products-container::-webkit-scrollbar-thumb { background: var(--primary-yellow); border-radius: 10px; }
.product-card {
display: flex;
align-items: center;
gap: 15px;
padding: 16px;
background: linear-gradient(145deg, #1f1f1f 0%, #1a1a1a 100%);
border: 1px solid var(--border-color);
border-radius: 12px;
transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
position: relative;
overflow: hidden;
}
.product-card::before {
content: '';
position: absolute;
top: 0;
right: 0;
width: 4px;
height: 100%;
background: linear-gradient(180deg, var(--primary-yellow) 0%, var(--primary-hover) 100%);
opacity: 0;
transition: opacity 0.3s ease;
}
.product-card:hover {
border-color: var(--primary-yellow);
transform: translateY(-2px);
box-shadow: 0 8px 25px rgba(245, 158, 11, 0.15);
}
.product-card:hover::before { opacity: 1; }
/* قاب تصویر محصول به جای آیکون */
.product-image-wrapper {
width: 70px;
height: 70px;
flex-shrink: 0;
background: #121212;
border: 2px solid var(--border-color);
border-radius: 12px;
display: flex;
align-items: center;
justify-content: center;
position: relative;
overflow: hidden;
transition: all 0.3s ease;
}
.product-card:hover .product-image-wrapper {
border-color: var(--primary-yellow);
box-shadow: 0 0 15px rgba(245, 158, 11, 0.25);
}
.product-image-wrapper img {
width: 100%;
height: 100%;
object-fit: cover;
transition: transform 0.4s ease;
}
.product-card:hover .product-image-wrapper img {
transform: scale(1.1);
}
.product-info { flex: 1; min-width: 0; }
.product-name {
display: block;
font-size: 14px;
font-weight: 600;
color: #030303ee;
margin-bottom: 6px;
transition: color 0.3s ease;
}
.product-card:hover .product-name { color: var(--primary-yellow); }
.product-price {
display: flex;
align-items: center;
gap: 6px;
font-size: 12px;
color: var(--text-muted);
}
.product-price-amount {
color: var(--accent-green);
font-weight: 700;
font-size: 13px;
}
.product-image-wrapper {
width: 70px;
height: 70px;
flex-shrink: 0;
background: #121212;
border: 2px solid var(--border-color);
border-radius: 12px;
display: flex;
align-items: center;
justify-content: center;
position: relative;
overflow: hidden;
transition: all 0.3s ease;
}
.product-card:hover .product-image-wrapper {
border-color: var(--primary-yellow);
box-shadow: 0 0 15px rgba(245, 158, 11, 0.25);
}
.product-image-wrapper img {
width: 100%;
height: 100%;
object-fit: cover;
transition: transform 0.4s ease;
}
.product-card:hover .product-image-wrapper img {
transform: scale(1.1);
}
.product-image-placeholder {
position: absolute;
inset: 0;
display: flex;
flex-direction: column;
align-items: center;
justify-content: center;
gap: 6px;
background: linear-gradient(145deg, #2a2a2a 0%, #1a1a1a 100%);
z-index: 1;
}
.product-image-placeholder i {
font-size: 32px;
color: var(--primary-yellow);
opacity: 0.7;
transition: all 0.3s ease;
}
.product-image-placeholder span {
font-size: 9px;
color: var(--text-muted);
font-weight: 500;
}
.product-card:hover .product-image-placeholder i {
opacity: 1;
transform: scale(1.1);
}
.product-image-badge,
.product-qty-badge {
position: absolute;
background: var(--accent-green);
color: #fff;
font-size: 9px;
font-weight: 700;
padding: 3px 7px;
border-radius: 20px;
opacity: 0;
transform: scale(0);
transition: all 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
z-index: 3;
}
.product-image-badge {
top: 6px;
right: 6px;
background: linear-gradient(135deg, var(--accent-green) 0%, #059669 100%);
}
.product-qty-badge {
bottom: 6px;
left: 6px;
background: rgba(0, 0, 0, 0.85);
backdrop-filter: blur(8px);
color: var(--primary-yellow);
border: 1px solid rgba(245, 158, 11, 0.4);
}
.product-card.has-quantity .product-image-badge,
.product-card.has-quantity .product-qty-badge {
opacity: 1;
transform: scale(1);
}
/* ========================================================
بازطراحی پنل تجهیزات — گرید لوکس و مقیاس‌پذیر برای ۳۰-۴۰ آیتم
کارت‌ها از حالت ردیف افقی تمام‌عرض به کارت عمودی جمع‌وجور تغییر
می‌کنند تا در چند ستون کنار هم بنشینند، به‌جای افتادن پشت هم.
======================================================== */
#products-list.products-container {
display: grid;
grid-template-columns: repeat(auto-fill, minmax(210px, 1fr));
align-content: start;
gap: 22px 14px;
max-height: 640px;
overflow-y: auto;
padding: 14px 10px 8px 4px;
}
#products-list .product-card {
flex-direction: column;
align-items: center;
text-align: center;
gap: 10px;
padding: 18px 14px 16px;
overflow: visible;
}
#products-list .product-card::before {
top: 0;
right: 0;
left: 0;
width: 100%;
height: 4px;
border-radius: 12px 12px 0 0;
background: linear-gradient(90deg, var(--primary-yellow) 0%, var(--primary-hover) 100%);
}
#products-list .product-image-wrapper {
width: 60px;
height: 60px;
margin: 0 auto;
}
/* این دو بج مخصوص تصویر بزرگ قبلی بودن؛ روی تصویر کوچیک جدید
با بج اصلی بالای کارت تداخل پیدا می‌کردن، پس حذف شدن */
#products-list .product-image-badge,
#products-list .product-qty-badge {
display: none;
}
#products-list .product-info {
width: 100%;
}
#products-list .product-name {
min-height: 40px;
display: -webkit-box;
-webkit-line-clamp: 2;
-webkit-box-orient: vertical;
overflow: hidden;
}
#products-list .product-price {
justify-content: center;
}
#products-list .quantity-control {
width: 100%;
justify-content: space-between;
margin-top: 2px;
}
#products-list .qty-btn {
flex-shrink: 0;
}
#products-list .qty-input {
flex: 1;
min-width: 0;
width: auto;
}
/* بج «انتخاب شده» به‌صورت یک برچسب شناور بالای کارت، بیرون از باکس اصلی،
تا با هیچ‌کدام از اجزای داخل کارت تداخل نداشته باشد */
#products-list .product-badge {
top: -11px;
left: 50%;
right: auto;
transform: translateX(-50%) scale(0);
box-shadow: 0 4px 10px rgba(0, 0, 0, 0.35);
white-space: nowrap;
z-index: 2;
}
#products-list .product-card.has-quantity .product-badge {
transform: translateX(-50%) scale(1);
}
#products-list .no-products {
grid-column: 1 / -1;
}

/* پنهان کردن قیمت تک‌تک محصولات در لیست کارت‌ها */
.product-price,
.saved-item-price {
    display: none !important;
}

/* ==========================================
   انیمیشن فیلد خطادار رزرو
   ========================================== */

@keyframes appointmentFieldShake {

    10%, 90% {
        transform: translateX(-1px);
    }

    20%, 80% {
        transform: translateX(2px);
    }

    30%, 50%, 70% {
        transform: translateX(-4px);
    }

    40%, 60% {
        transform: translateX(4px);
    }

}


/* ========================================================
   بازطراعی نمایش تجهیزات: دکمه های شیک به جایاسکرل قدیم +
   مودال لوکس برای نمایش جزئیات هر محصول
   ======================================================== */
#products-list.products-container {
display: block;
max-height: none;
overflow: visible;
padding: 4px 2px 2px;
}
.product-buttons-grid {
display: grid;
grid-template-columns: repeat(auto-fill, minmax(148px, 1fr));
gap: 12px;
}
.product-select-btn {
position: relative;
display: flex;
flex-direction: column;
align-items: center;
gap: 9px;
padding: 18px 10px 15px;
background: linear-gradient(160deg, #201a0e 0%, #1b1b1b 55%, #171717 100%);
border: 1px solid var(--border-color);
border-radius: 14px;
cursor: pointer;
font-family: 'Vazirmatn', sans-serif;
color: var(--text-color);
text-align: center;
transition: all .3s cubic-bezier(.4,0,.2,1);
overflow: hidden;
}
.product-select-btn::before {
content: '';
position: absolute;
inset: 0;
background: radial-gradient(circle at 50% -10%, rgba(245,158,11,.2), transparent 65%);
opacity: 0;
transition: opacity .3s ease;
pointer-events: none;
}
.product-select-btn:hover {
border-color: var(--primary-yellow);
transform: translateY(-3px);
box-shadow: 0 10px 24px rgba(245, 158, 11, .18);
}
.product-select-btn:hover::before { opacity: 1; }
.product-select-btn:active { transform: translateY(-1px); }
.product-select-btn.has-quantity {
border-color: var(--primary-yellow);
background: linear-gradient(160deg, #2a2007 0%, #1c1c1c 60%, #171717 100%);
box-shadow: 0 0 0 1px rgba(245,158,11,.35), 0 10px 24px rgba(245,158,11,.15);
}
.product-select-icon {
position: relative;
z-index: 1;
width: 48px;
height: 48px;
border-radius: 13px;
background: #121212;
border: 2px solid var(--border-color);
display: flex;
align-items: center;
justify-content: center;
overflow: hidden;
transition: all .3s ease;
}
.product-select-btn:hover .product-select-icon,
.product-select-btn.has-quantity .product-select-icon {
border-color: var(--primary-yellow);
box-shadow: 0 0 14px rgba(245, 158, 11, .25);
}
.product-select-icon img { width: 100%; height: 100%; object-fit: cover; }
.product-select-icon i { font-size: 21px; color: var(--primary-yellow); }
.product-select-name {
position: relative;
z-index: 1;
font-size: 12.5px;
font-weight: 600;
line-height: 1.5;
display: -webkit-box;
-webkit-line-clamp: 2;
-webkit-box-orient: vertical;
overflow: hidden;
min-height: 36px;
}
.product-select-qty-badge {
position: absolute;
top: 8px;
left: 8px;
min-width: 21px;
height: 21px;
padding: 0 5px;
border-radius: 11px;
background: linear-gradient(135deg, var(--primary-yellow), var(--primary-hover));
color: #000;
font-size: 11px;
font-weight: 800;
display: none;
align-items: center;
justify-content: center;
box-shadow: 0 3px 8px rgba(0,0,0,.4);
z-index: 2;
}
.product-select-btn.has-quantity .product-select-qty-badge { display: flex; }

/* مودال لوکس و حرفه‌ای محصول */
.pd-modal-overlay {
position: fixed;
inset: 0;
background: rgba(0, 0, 0, .6);
backdrop-filter: blur(8px);
-webkit-backdrop-filter: blur(8px);
display: flex;
align-items: center;
justify-content: center;
z-index: 9999;
opacity: 0;
visibility: hidden;
transition: opacity .3s ease, visibility .3s ease;
padding: 20px;
}
.pd-modal-overlay.active { opacity: 1; visibility: visible; }
.pd-modal-box {
position: relative;
background: linear-gradient(150deg, #201a10 0%, #1a1a1a 55%, #171717 100%);
border: 1px solid rgba(245, 158, 11, .35);
border-radius: 20px;
max-width: 360px;
width: 100%;
padding: 30px 20px 24px;
box-shadow: 0 25px 60px rgba(0,0,0,.7), 0 0 45px rgba(245,158,11,.12);
transform: scale(.88) translateY(24px);
opacity: 0;
transition: transform .4s cubic-bezier(.34,1.56,.64,1), opacity .3s ease;
}
.pd-modal-overlay.active .pd-modal-box { transform: scale(1) translateY(0); opacity: 1; }
.pd-modal-close {
position: absolute;
top: 12px;
left: 12px;
width: 32px;
height: 32px;
border-radius: 50%;
background: rgba(255,255,255,.08);
border: 1px solid rgba(255,255,255,.12);
color: #fff;
cursor: pointer;
display: flex;
align-items: center;
justify-content: center;
font-size: 15px;
transition: all .25s;
z-index: 3;
}
.pd-modal-close:hover { background: var(--primary-yellow); color: #000; transform: rotate(90deg); }
.pd-modal-box .product-card {
background: transparent;
border: none;
padding: 4px 2px 0;
box-shadow: none;
}
.pd-modal-box .product-card::before { display: none; }
.pd-modal-box .product-card:hover { transform: none; box-shadow: none; }
.pd-modal-box .product-image-wrapper { width: 88px; height: 88px; }
.pd-modal-box .product-name { font-size: 15.5px; min-height: 0; -webkit-line-clamp: unset; }
.pd-modal-box .product-price { display: flex !important; justify-content: center; margin-top: 2px; }
.pd-modal-box .quantity-control { margin-top: 16px; }
@media (max-width: 480px) {
.product-buttons-grid { grid-template-columns: repeat(auto-fill, minmax(118px, 1fr)); }
.pd-modal-box { padding: 26px 16px 20px; }
}

/* ===================== سایر محصولات و راهکارهای هوشمند ===================== */
.showcase-section { margin-top: 26px; padding-top: 22px; border-top: 1px dashed var(--border-color); }
.showcase-section-header { margin-bottom: 16px; }
.showcase-section-header h3 { display: flex; align-items: center; gap: 8px; color: var(--primary-yellow); font-size: 16px; margin: 0 0 6px; }
.showcase-section-header p { color: var(--text-muted); font-size: 12.5px; margin: 0; }
.showcase-grid { display: grid; grid-template-columns: 1fr; gap: 12px; }
.showcase-cat-btn {
position: relative;
display: flex;
align-items: center;
gap: 14px;
width: 100%;
padding: 15px 16px;
background: linear-gradient(160deg, #201a0e 0%, #1b1b1b 55%, #171717 100%);
border: 1px solid var(--border-color);
border-radius: 16px;
cursor: pointer;
font-family: 'Vazirmatn', sans-serif;
color: var(--text-color);
text-align: right;
overflow: hidden;
transition: all .3s cubic-bezier(.4,0,.2,1);
}
.showcase-cat-btn::before {
content: '';
position: absolute;
inset: 0;
background: radial-gradient(circle at 85% 0%, color-mix(in srgb, var(--cat-color, var(--primary-yellow)) 18%, transparent), transparent 65%);
opacity: 0;
transition: opacity .3s ease;
pointer-events: none;
}
.showcase-cat-btn:hover {
border-color: var(--cat-color, var(--primary-yellow));
transform: translateY(-3px);
box-shadow: 0 12px 26px rgba(0,0,0,.35);
}
.showcase-cat-btn:hover::before { opacity: 1; }
.showcase-cat-icon {
position: relative; z-index: 1;
width: 52px; height: 52px; flex-shrink: 0;
border-radius: 14px;
background: #121212;
border: 2px solid var(--cat-color, var(--primary-yellow));
display: flex; align-items: center; justify-content: center;
box-shadow: 0 0 0 1px rgba(255,255,255,.03) inset;
transition: all .3s ease;
}
.showcase-cat-btn:hover .showcase-cat-icon { box-shadow: 0 0 16px color-mix(in srgb, var(--cat-color, var(--primary-yellow)) 45%, transparent); }
.showcase-cat-icon i { font-size: 23px; color: var(--cat-color, var(--primary-yellow)); }
.showcase-cat-info { position: relative; z-index: 1; flex: 1; min-width: 0; }
.showcase-cat-info strong { display: block; font-size: 14.5px; color: #fff; margin-bottom: 4px; }
.showcase-cat-info span { display: block; font-size: 11.5px; color: var(--text-muted); line-height: 1.6; }
.showcase-cat-badge {
position: relative; z-index: 1;
min-width: 22px; height: 22px; padding: 0 6px;
border-radius: 11px;
background: var(--cat-color, var(--primary-yellow));
color: #000;
font-size: 11px; font-weight: 800;
display: none; align-items: center; justify-content: center;
flex-shrink: 0;
}
.showcase-cat-badge.has-value { display: flex; }
.showcase-cat-arrow {
position: relative; z-index: 1;
width: 30px; height: 30px; flex-shrink: 0;
border-radius: 50%;
background: rgba(255,255,255,.06);
display: flex; align-items: center; justify-content: center;
color: var(--text-muted);
transition: all .3s ease;
}
.showcase-cat-btn:hover .showcase-cat-arrow { background: var(--cat-color, var(--primary-yellow)); color: #000; transform: translateX(-4px); }
.showcase-modal-box { max-width: 940px; text-align: right; }
.showcase-modal-header { display: flex; align-items: center; gap: 14px; margin-bottom: 18px; padding-bottom: 16px; border-bottom: 1px solid var(--border-color); }
.sc-modal-icon {
width: 50px; height: 50px; flex-shrink: 0;
border-radius: 13px;
background: #121212;
border: 2px solid var(--cat-color, var(--primary-yellow));
display: flex; align-items: center; justify-content: center;
}
.sc-modal-icon i { font-size: 22px; color: var(--cat-color, var(--primary-yellow)); }
.showcase-modal-header h4 { margin: 0 0 4px; font-size: 16.5px; color: #fff; }
.showcase-modal-header p { margin: 0; font-size: 12px; color: var(--text-muted); }
.sc-products-grid {
display: grid;
grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
gap: 14px;
max-height: 54vh;
overflow-y: auto;
padding: 4px 4px 4px 2px;
}
.sc-products-grid::-webkit-scrollbar { width: 6px; }
.sc-products-grid::-webkit-scrollbar-track { background: rgba(255,255,255,.05); border-radius: 10px; }
.sc-products-grid::-webkit-scrollbar-thumb { background: var(--cat-color, var(--primary-yellow)); border-radius: 10px; }
.sc-product-card {
background: rgba(255,255,255,.02);
border: 1px solid var(--border-color);
border-radius: 14px;
padding: 14px 10px;
display: flex;
flex-direction: column;
align-items: center;
text-align: center;
transition: all .25s ease;
}
.sc-product-card.has-qty {
border-color: var(--cat-color, var(--primary-yellow));
box-shadow: 0 0 0 1px var(--cat-color, var(--primary-yellow)) inset;
background: color-mix(in srgb, var(--cat-color, var(--primary-yellow)) 6%, transparent);
}
.sc-image-wrap {
width: 84px; height: 84px;
border-radius: 12px;
background: #121212;
border: 1px solid var(--border-color);
display: flex; align-items: center; justify-content: center;
overflow: hidden;
margin-bottom: 10px;
}
.sc-image-wrap img { width: 100%; height: 100%; object-fit: cover; }
.sc-image-wrap i { font-size: 26px; color: var(--text-muted); }
.sc-product-name {
font-size: 12.5px; font-weight: 600; color: #fff; line-height: 1.5;
min-height: 38px;
display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
margin-bottom: 6px;
}
.sc-product-price { display: flex; align-items: center; justify-content: center; gap: 5px; font-size: 12px; color: var(--primary-yellow); font-weight: 700; margin-bottom: 10px; }
.sc-product-price i { font-size: 11px; }
.sc-qty-control { display: flex; align-items: center; gap: 9px; }
.sc-qty-btn {
width: 28px; height: 28px;
border-radius: 8px;
border: 1px solid var(--border-color);
background: #121212;
color: #fff;
display: flex; align-items: center; justify-content: center;
cursor: pointer;
transition: all .2s ease;
}
.sc-qty-btn:hover { border-color: var(--cat-color, var(--primary-yellow)); color: var(--cat-color, var(--primary-yellow)); }
.sc-qty-val { min-width: 22px; text-align: center; font-weight: 700; font-size: 14px; }
.showcase-modal-footer {
display: flex; align-items: center; justify-content: space-between; gap: 14px;
margin-top: 18px; padding-top: 16px;
border-top: 1px solid var(--border-color);
flex-wrap: wrap;
}
.sc-footer-total { font-size: 12.5px; color: var(--text-muted); }
.sc-footer-total b { color: #fff; font-size: 14.5px; }
.sc-confirm-btn {
background: linear-gradient(135deg, var(--cat-color, var(--primary-yellow)), var(--primary-hover));
color: #000; border: none;
padding: 12px 22px;
border-radius: 10px;
font-family: 'Vazirmatn', sans-serif;
font-weight: 800; font-size: 13px;
cursor: pointer;
display: flex; align-items: center; gap: 8px;
transition: all .25s ease;
}
.sc-confirm-btn:hover { transform: translateY(-2px); box-shadow: 0 10px 24px rgba(0,0,0,.35); }
@media (min-width: 640px) {
.showcase-grid { grid-template-columns: repeat(2, 1fr); }
}
@media (max-width: 480px) {
.sc-products-grid { grid-template-columns: repeat(auto-fill, minmax(128px, 1fr)); }
.showcase-modal-box { padding: 26px 14px 20px; }
}

/* =========================================================
   تغییرات ابعاد و تمام‌فیل کردن تصاویر محصولات و مودال‌ها
   ========================================================= */

/* ۱. بزرگ‌تر و تمام‌فیل کردن قاب عکس محصولات در صفحه اصلی */
.product-image-wrapper {
    width: 270px !important;       /* افزایش عرض قاب عکس */
    height: 270px !important;      /* افزایش ارتفاع قاب عکس */
    border-radius: 12px !important;
    padding: 0 !important;          /* حذف پدینگ داخلی برای پر شدن کامل */
    overflow: hidden !important;
}

.product-image-wrapper img {
    width: 100% !important;
    height: 100% !important;
    object-fit: cover !important;  /* پر کردن کامل قاب عکس بدون دفرمه‌شدن */
    object-position: center !important;
}

/* ۲. بزرگ‌تر و تمام‌عرض (Full Width) کردن مودال‌ها */
.modal-box, 
.appointment-box {
    max-width: 800px !important;    /* افزایش عرض کل مودال */
    width: 95% !important;          /* استفاده حداکثری از عرض صفحه */
    border-radius: 20px !important;
}

/* ۳. تمام‌فیل کردن تصاویر یا بنرهای داخل header مودال‌ها */
.modal-header, 
.appointment-header {
    width: 100% !important;
    padding: 30px 20px !important;
}

.modal-icon-wrap, 
.appointment-icon-wrap {
    width: 90px !important;        /* بزرگ‌تر کردن آیکون/تصویر بالای مودال */
    height: 90px !important;
}

.modal-icon-wrap img,
.appointment-icon-wrap img {
    width: 100% !important;
    height: 100% !important;
    object-fit: cover !important;
    border-radius: 50% !important;
}

/* ۴. تنظیمات ریسپانسیو اختصاصی برای موبایل */
@media (max-width: 768px) {
    .product-image-wrapper {
        width: 100% !important;     /* در موبایل عکس تمام‌عرض کارت شود */
        height: 140px !important;   /* افزایش ارتفاع عکس در نمای موبایل */
    }
    
    .modal-box, 
    .appointment-box {
        max-width: 100% !important;
        width: 100% !important;
        border-radius: 16px 16px 0 0 !important; /* حالت Sheet پایین صفحه */
    }
}


/* ============================================================
   نویگیشن حرفه‌ای ریسپانسیو — هدر شناور / سایدبار / نوار پایین موبایل / فوتر
   ============================================================ */
:root{
  --topbar-h: 64px;
  --bottomnav-h: 70px;
  --sidebar-w: 300px;
  --glass-bg: rgba(24,24,24,.78);
  --gold-gradient: linear-gradient(135deg,#f59e0b 0%,#d97706 100%);
}
body{ padding-top: calc(var(--topbar-h) + 22px); }

/* ---------- هدر بالای صفحه (Top App Bar) ---------- */
.app-topbar{
  position:fixed; top:0; right:0; left:0; height:var(--topbar-h); z-index:1000;
  display:flex; align-items:center; justify-content:space-between; gap:10px;
  padding:0 16px;
  background:var(--glass-bg);
  backdrop-filter:blur(16px); -webkit-backdrop-filter:blur(16px);
  border-bottom:1px solid var(--border-color);
  box-shadow:0 4px 24px rgba(0,0,0,.35);
}
.app-topbar-brand{display:flex; align-items:center; gap:10px; text-decoration:none; color:#fff; cursor:pointer; background:none; border:none; padding:0;}
.app-topbar-logo{
  width:38px;height:38px;border-radius:11px; flex:none;
  background:var(--gold-gradient);
  display:flex;align-items:center;justify-content:center;
  font-size:18px;color:#1a1200; box-shadow:0 4px 14px rgba(245,158,11,.45);
}
.app-topbar-brand-text{display:flex;flex-direction:column;line-height:1.25; text-align:right;}
.app-topbar-brand-text b{font-size:14.5px;color:#fff; font-weight:700;}
.app-topbar-brand-text span{font-size:10.5px;color:var(--text-muted);}
.hamburger-btn{
  width:42px;height:42px;border-radius:12px;border:1px solid var(--border-color); flex:none;
  background:rgba(255,255,255,.03); color:#fff; display:flex;align-items:center;justify-content:center;
  cursor:pointer; font-size:20px; transition:.25s;
}
.hamburger-btn:hover{ background:var(--primary-yellow); color:#1a1200; border-color:var(--primary-yellow); transform:translateY(-1px);}
.app-topbar-cta{
  display:flex; align-items:center; gap:7px; flex:none;
  background:var(--gold-gradient); color:#1a1200; font-weight:700; font-size:13px; font-family:inherit;
  padding:10px 18px; border-radius:999px; border:none; cursor:pointer; white-space:nowrap;
  box-shadow:0 4px 16px rgba(245,158,11,.4); transition:.25s;
}
.app-topbar-cta:hover{ transform:translateY(-1px); box-shadow:0 6px 20px rgba(245,158,11,.55);}
@media (max-width:560px){ .app-topbar-cta{padding:10px 13px;} .app-topbar-cta span.cta-text{display:none;} }
@media (max-width:400px){ .app-topbar .app-topbar-brand-text{display:none;} }

/* ---------- سایدبار (Off-canvas Drawer) ---------- */
.app-sidebar-overlay{
  position:fixed; inset:0; background:rgba(0,0,0,.6); backdrop-filter:blur(2px);
  z-index:1100; opacity:0; pointer-events:none; transition:opacity .3s ease;
}
.app-sidebar-overlay.active{opacity:1; pointer-events:auto;}
.app-sidebar{
  position:fixed; top:0; right:0; height:100%; height:100dvh; width:min(var(--sidebar-w),85vw);
  background:linear-gradient(180deg,#1c1c1c,#131313);
  border-left:1px solid var(--border-color);
  z-index:1200; transform:translateX(100%); transition:transform .38s cubic-bezier(.4,0,.2,1);
  display:flex; flex-direction:column; box-shadow:-14px 0 45px rgba(0,0,0,.55);
}
.app-sidebar.active{transform:translateX(0);}
.app-sidebar-head{ padding:20px 18px; display:flex; align-items:center; justify-content:space-between; border-bottom:1px solid var(--border-color); flex:none;}
.app-sidebar-close{ width:36px;height:36px;border-radius:50%; border:1px solid var(--border-color); background:transparent;color:var(--text-muted); cursor:pointer; display:flex;align-items:center;justify-content:center; transition:.2s; flex:none; font-size:15px;}
.app-sidebar-close:hover{background:var(--danger); color:#fff; border-color:var(--danger);}
.app-sidebar-nav{ padding:14px; display:flex; flex-direction:column; gap:5px; overflow-y:auto; flex:1;}
.app-sidebar-link{
  display:flex; align-items:center; gap:12px; padding:13px 14px; border-radius:11px;
  color:var(--text-color); text-decoration:none; font-size:14.5px; font-weight:500; font-family:inherit;
  background:transparent; border:1px solid transparent; cursor:pointer; text-align:right; width:100%;
  transition:.2s;
}
.app-sidebar-link i{font-size:17px; width:22px; text-align:center; color:var(--primary-yellow); flex:none;}
.app-sidebar-link:hover{ background:rgba(245,158,11,.1); border-color:rgba(245,158,11,.25);}
.app-sidebar-link.cta-link{ background:var(--gold-gradient); color:#1a1200; margin-top:10px; font-weight:700;}
.app-sidebar-link.cta-link i{color:#1a1200;}
.app-sidebar-divider{ height:1px; background:var(--border-color); margin:10px 6px;}
.app-sidebar-foot{ padding:18px 20px; border-top:1px solid var(--border-color); font-size:11.5px; color:var(--text-muted); text-align:center; flex:none;}
.app-sidebar-social{ display:flex; justify-content:center; gap:10px; margin-top:12px;}
.app-sidebar-social a{ width:34px;height:34px;border-radius:50%; background:rgba(255,255,255,.05); display:flex;align-items:center;justify-content:center; color:var(--text-muted); text-decoration:none; transition:.2s;}
.app-sidebar-social a:hover{ background:var(--primary-yellow); color:#1a1200;}
body.sidebar-open{ overflow:hidden; }

/* ---------- نوار پایین موبایل (App-like Bottom Nav) ---------- */
.app-bottom-nav{ display:none; }
@media (max-width:768px){
  body{ padding-bottom: calc(var(--bottomnav-h) + 16px); }
  .app-bottom-nav{
    display:flex; position:fixed; bottom:0; right:0; left:0; height:var(--bottomnav-h); z-index:1000;
    background:var(--glass-bg); backdrop-filter:blur(16px); -webkit-backdrop-filter:blur(16px);
    border-top:1px solid var(--border-color); padding-bottom:env(safe-area-inset-bottom);
    box-shadow:0 -4px 24px rgba(0,0,0,.4);
  }
  .app-bottom-nav-item{
    flex:1; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:3px;
    background:none; border:none; color:var(--text-muted); font-family:inherit; font-size:10.5px; cursor:pointer; position:relative; padding:6px 2px;
  }
  .app-bottom-nav-item i{font-size:19px;}
  .app-bottom-nav-item.active{color:var(--primary-yellow);}
  .app-bottom-nav-item .bn-badge{
    position:absolute; top:0; left:calc(50% - 2px); background:var(--danger); color:#fff; font-size:9px; font-weight:700;
    min-width:16px; height:16px; border-radius:50%; display:flex;align-items:center;justify-content:center; padding:0 3px; border:2px solid #181818;
  }
  .app-bottom-nav-item.main-cta{ margin-top:-24px; }
  .app-bottom-nav-item.main-cta .bn-circle{
    width:52px;height:52px;border-radius:50%; background:var(--gold-gradient); display:flex;align-items:center;justify-content:center;
    box-shadow:0 6px 20px rgba(245,158,11,.55); color:#1a1200; font-size:22px; border:4px solid var(--bg-color); margin-bottom:2px;
  }
  .app-bottom-nav-item.main-cta span{color:var(--primary-yellow); font-weight:700;}
}

/* ---------- فوتر سایت ---------- */
.app-footer{ max-width:1250px; margin:44px auto 18px; padding:0 10px;}
.app-footer-inner{
  background:var(--card-bg); border:1px solid var(--border-color); border-radius:18px; padding:36px 32px 20px;
}
.app-footer-grid{ display:grid; grid-template-columns:1.3fr 1fr 1fr 1fr; gap:30px;}
.app-footer-col h4{ color:#fff; font-size:15px; margin:0 0 15px; display:flex; align-items:center; gap:8px; font-weight:700;}
.app-footer-col h4 i{color:var(--primary-yellow);}
.app-footer-col p{ color:var(--text-muted); font-size:13px; line-height:1.9; margin:0;}
.app-footer-col ul{ list-style:none; padding:0; margin:0;}
.app-footer-col ul li{ margin-bottom:10px; display:flex; align-items:center; gap:8px; color:var(--text-muted); font-size:13px;}
.app-footer-col ul li i{ color:var(--primary-yellow); font-size:13px; flex:none;}
.app-footer-col ul li a{ color:var(--text-muted); text-decoration:none; cursor:pointer; transition:.2s; background:none; border:none; font-family:inherit; font-size:13px; padding:0; display:flex; align-items:center; gap:8px;}
.app-footer-col ul li a:hover{ color:var(--primary-yellow); }
.app-footer-logo-row{ display:flex; align-items:center; gap:10px; margin-bottom:15px;}
.app-footer-social{ display:flex; gap:10px; margin-top:18px;}
.app-footer-social a{ width:36px;height:36px;border-radius:10px; background:rgba(255,255,255,.04); border:1px solid var(--border-color); display:flex;align-items:center;justify-content:center; color:var(--text-muted); text-decoration:none; transition:.2s;}
.app-footer-social a:hover{ background:var(--primary-yellow); color:#1a1200; border-color:var(--primary-yellow); transform:translateY(-2px);}
.app-footer-bottom{ margin-top:28px; padding-top:18px; border-top:1px solid var(--border-color); display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; font-size:12px; color:var(--text-muted);}
.app-footer-bottom b{color:var(--primary-yellow);}
@media (max-width:900px){ .app-footer-grid{ grid-template-columns:1fr 1fr;} }
@media (max-width:560px){ .app-footer{margin:30px auto 14px;} .app-footer-grid{ grid-template-columns:1fr; gap:24px;} .app-footer-inner{padding:28px 20px 18px;} .app-footer-bottom{flex-direction:column; text-align:center;} }

/* ========================================
کشوی حرفه‌ای انتخاب نوع اتاق خواب
======================================== */
.zone-btn-group .zone-btn-group-arrow { font-size: 11px; }
.room-drawer-overlay {
position: fixed; inset: 0; background: rgba(0,0,0,.62); backdrop-filter: blur(2px);
z-index: 10050; opacity: 0; visibility: hidden; display: flex; justify-content: flex-end;
transition: opacity .3s ease, visibility .3s ease;
}
.room-drawer-overlay.active { opacity: 1; visibility: visible; }
.room-drawer {
width: 400px; max-width: 92vw; height: 100%;
background: var(--card-bg); border-left: 1px solid var(--border-color);
box-shadow: -16px 0 48px rgba(0,0,0,.55);
padding: 24px 22px; overflow-y: auto;
transform: translateX(100%);
transition: transform .4s cubic-bezier(.4,0,.2,1);
}
.room-drawer-overlay.active .room-drawer { transform: translateX(0); }
.room-drawer-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 4px; }
.room-drawer-title { font-size: 17px; font-weight: 700; color: var(--primary-yellow); display: flex; align-items: center; gap: 8px; }
.room-drawer-close {
width: 34px; height: 34px; border-radius: 50%; border: 1px solid var(--border-color);
background: var(--card-soft); color: var(--text-color); cursor: pointer;
display: flex; align-items: center; justify-content: center; transition: all .25s ease; flex-shrink: 0;
}
.room-drawer-close:hover { background: var(--danger-soft); color: var(--danger); border-color: var(--danger); }
.room-drawer-subtitle { color: var(--text-muted); font-size: 13px; margin: 6px 0 22px; line-height: 1.9; }
.room-drawer-options { display: flex; flex-direction: column; gap: 12px; }
.room-drawer-option {
display: flex; align-items: center; gap: 12px; width: 100%;
background: var(--card-soft); border: 1px solid var(--border-color); border-radius: 14px;
padding: 14px; cursor: pointer; text-align: right; font-family: 'Vazirmatn', sans-serif; transition: all .25s ease;
}
.room-drawer-option:hover, .room-drawer-option.active {
border-color: var(--primary-yellow); background: rgba(245,158,11,.08); transform: translateX(-3px);
}
.room-drawer-option-icon {
width: 46px; height: 46px; border-radius: 12px; background: rgba(245,158,11,.12);
color: var(--primary-yellow); display: flex; align-items: center; justify-content: center;
font-size: 20px; flex-shrink: 0;
}
.room-drawer-option-info { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 3px; }
.room-drawer-option-info strong { font-size: 14.5px; color: var(--text-color); }
.room-drawer-option-info span { font-size: 12px; color: var(--text-muted); line-height: 1.7; }
.room-drawer-option-count {
font-size: 11px; color: var(--primary-yellow); background: rgba(245,158,11,.12);
padding: 3px 9px; border-radius: 20px; white-space: nowrap; flex-shrink: 0; font-weight: 600;
}
.room-drawer-option.active .room-drawer-option-count { background: var(--primary-yellow); color: #000; }
.room-drawer-option > i.bi-chevron-left { color: var(--text-muted); font-size: 14px; flex-shrink: 0; }
.fp-room-group { cursor: pointer; }
@media (max-width: 600px) {
.room-drawer { width: 100%; max-width: 100%; }
}

</style>
<style id="vazirmatn-global">
/* فونت وزیرمتن برای تمام متن‌های سایت (آیکون‌ها دست‌نخورده می‌مانند) */
html, body,
body :where(div, span, p, a, li, ul, ol, label, small, strong, b, em, i:not([class*="bi"]), h1, h2, h3, h4, h5, h6,
            button, input, select, option, optgroup, textarea, table, th, td, caption, legend, summary, details, blockquote):not(.bi):not([class*="bi-"]) {
  font-family: 'Vazirmatn', Tahoma, sans-serif !important;
}
input::placeholder, textarea::placeholder { font-family: 'Vazirmatn', Tahoma, sans-serif !important; }
body { -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale; text-rendering: optimizeLegibility; font-feature-settings: "kern" 1; }
</style>
</head>
<body>
<div class="app-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>
<aside class="app-sidebar" id="appSidebar">
<div class="app-sidebar-head">
<div class="app-topbar-brand">
<div class="app-topbar-logo" role="img" aria-label="لوگوی ایوان"></div>
<div class="app-topbar-brand-text"><b><?php echo bms_txt('brand_name', 'BMS هوشمند'); ?></b><span><?php echo bms_txt('brand_tag_side', 'هوشمندسازی ساختمان'); ?></span></div>
</div>
<button type="button" class="app-sidebar-close" onclick="closeSidebar()" aria-label="بستن منو"><i class="bi bi-x-lg"></i></button>
</div>
<nav class="app-sidebar-nav">
<a class="app-sidebar-link" onclick="scrollToSection('top'); closeSidebar();"><i class="bi bi-house-door-fill"></i> صفحه اصلی</a>
<a class="app-sidebar-link" onclick="scrollToSection('section-map'); closeSidebar();"><i class="bi bi-map-fill"></i> نقشه تعاملی ساختمان</a>
<a class="app-sidebar-link" onclick="scrollToSection('section-showcase'); closeSidebar();"><i class="bi bi-bag-heart-fill"></i> سایر محصولات هوشمند</a>
<a class="app-sidebar-link" onclick="scrollToSection('section-calculator'); closeSidebar();"><i class="bi bi-calculator-fill"></i> ماشین‌حساب و پیش‌فاکتور</a>
<a class="app-sidebar-link" onclick="closeSidebar(); openInvoiceManager();"><i class="bi bi-receipt-cutoff"></i> مدیریت پیش‌فاکتور <span class="sb-badge" id="sidebarInvBadge" hidden></span></a>
<div class="app-sidebar-divider"></div>
<a class="app-sidebar-link cta-link" onclick="closeSidebar(); openAppointmentModal();"><i class="bi bi-calendar2-check-fill"></i> رزرو مشاوره رایگان</a>
</nav>
<div class="app-sidebar-foot">
<div>© <?php echo date('Y'); ?> <?php echo bms_txt('footer_copy', 'سامانه هوشمندسازی ساختمان'); ?> — تمامی حقوق محفوظ است</div>
<div class="app-sidebar-social">
<a href="tel:+982100000000" aria-label="تماس تلفنی"><i class="bi bi-telephone-fill"></i></a>
<a href="#" aria-label="اینستاگرام"><i class="bi bi-instagram"></i></a>
<a href="#" aria-label="واتس‌اپ"><i class="bi bi-whatsapp"></i></a>
</div>
</div>
</aside>
<div class="app-topbar" id="appTopbar">
<button type="button" class="hamburger-btn" onclick="openSidebar()" aria-label="باز کردن منو"><i class="bi bi-list"></i></button>
<button type="button" class="app-topbar-brand" onclick="scrollToSection('top')">
<div class="app-topbar-logo" role="img" aria-label="لوگوی ایوان"></div>
<div class="app-topbar-brand-text"><b><?php echo bms_txt('brand_name', 'BMS هوشمند'); ?></b><span><?php echo bms_txt('brand_tag_top', 'برآورد آنلاین قیمت'); ?></span></div>
</button>
<div class="topbar-actions">
<button type="button" class="help-btn" id="helpBtn" onclick="openHelpGuide()" aria-label="راهنمای استفاده از سایت" title="راهنمای استفاده از سایت"><i class="bi bi-question-lg"></i></button>
<button type="button" class="app-topbar-cta" onclick="openAppointmentModal()">
<i class="bi bi-calendar2-check-fill"></i><span class="cta-text">رزرو مشاوره</span>
</button>
</div>
</div>

<div class="container">
<header>
<h1><?php echo bms_txt('hero_title', 'سامانه جامع هوشمندسازی ساختمان (BMS)'); ?></h1>
<p><?php echo bms_txt('hero_sub', 'ماشین‌حساب آنلاین برآورد هزینه و انتخاب تجهیزات هوشمند'); ?></p>
</header>
<?php if (!empty($success_msg)): ?>
<div id="successAlert" class="alert" style="transition: opacity 0.5s ease; opacity: 1;">
<?php echo $success_msg; ?>
</div>
<?php endif; ?>
<form method="POST" action="" id="invoice-form">
<div class="main-grid">
<div class="card-box zones-map" id="section-map">
<h3><i class="bi bi-map"></i> نقشه تعاملی ساختمان</h3>
<div class="floorplan-wrapper">
<div class="floorplan-header">
<div class="floorplan-title">
<i class="bi bi-house-add"></i>
<span>پلان آپارتمان - برای انتخاب فضا کلیک کنید</span>
</div>
<div class="floorplan-legend">
<div class="legend-item"><span class="legend-dot empty"></span> خالی</div>
<div class="legend-item"><span class="legend-dot selected"></span> انتخاب‌شده</div>
<div class="legend-item"><span class="legend-dot saved"></span> ذخیره‌شده</div>
</div>
</div>
<div class="floorplan-svg-container">
<svg class="floorplan-svg iso" viewBox="0 0 800 600" xmlns="http://www.w3.org/2000/svg"><g class="gr"><path data-w="-120,-60,0 -120,660,0" d="M-6,6L-130,626"/><path data-w="-60,-60,0 -60,660,0" d="M41,6L-69,626"/><path data-w="0,-60,0 0,660,0" d="M88,6L-8,626"/><path data-w="60,-60,0 60,660,0" d="M135,6L53,626"/><path data-w="120,-60,0 120,660,0" d="M182,6L114,626"/><path data-w="180,-60,0 180,660,0" d="M228,6L176,626"/><path data-w="240,-60,0 240,660,0" d="M275,6L237,626"/><path data-w="300,-60,0 300,660,0" d="M322,6L298,626"/><path data-w="360,-60,0 360,660,0" d="M369,6L359,626"/><path data-w="420,-60,0 420,660,0" d="M416,6L420,626"/><path data-w="480,-60,0 480,660,0" d="M462,6L482,626"/><path data-w="540,-60,0 540,660,0" d="M509,6L543,626"/><path data-w="600,-60,0 600,660,0" d="M556,6L604,626"/><path data-w="660,-60,0 660,660,0" d="M603,6L665,626"/><path data-w="720,-60,0 720,660,0" d="M650,6L726,626"/><path data-w="780,-60,0 780,660,0" d="M696,6L788,626"/><path data-w="840,-60,0 840,660,0" d="M743,6L849,626"/><path data-w="900,-60,0 900,660,0" d="M790,6L910,626"/><path data-w="960,-60,0 960,660,0" d="M837,6L971,626"/><path data-w="-120,-60,0 960,-60,0" d="M-6,6L837,6"/><path data-w="-120,0,0 960,0,0" d="M-16,58L848,58"/><path data-w="-120,60,0 960,60,0" d="M-26,110L859,110"/><path data-w="-120,120,0 960,120,0" d="M-37,161L870,161"/><path data-w="-120,180,0 960,180,0" d="M-47,213L882,213"/><path data-w="-120,240,0 960,240,0" d="M-58,264L893,264"/><path data-w="-120,300,0 960,300,0" d="M-68,316L904,316"/><path data-w="-120,360,0 960,360,0" d="M-78,368L915,368"/><path data-w="-120,420,0 960,420,0" d="M-89,419L926,419"/><path data-w="-120,480,0 960,480,0" d="M-99,471L938,471"/><path data-w="-120,540,0 960,540,0" d="M-110,522L949,522"/><path data-w="-120,600,0 960,600,0" d="M-120,574L960,574"/><path data-w="-120,660,0 960,660,0" d="M-130,626L971,626"/></g><g class="fp-room" data-zone="آشپزخانه هوشمند" onclick="setActiveZone('آشپزخانه هوشمند')"><polygon class="fp-room-bg" data-w="20,20,0 350,20,0 350,280,0 20,280,0" points="93,75 360,75 355,299 61,299"/><polygon class="w" data-w="20,20,0 350,20,0 350,20,64 20,20,64" points="93,75 360,75 360,24 93,24"/><polygon class="w" data-w="20,20,0 20,280,0 20,280,64 20,20,64" points="93,75 61,299 61,242 93,24"/><polygon class="w" data-w="350,20,0 350,280,0 350,280,64 350,20,64" points="360,75 355,299 355,242 360,24"/><polygon class="fs" data-w="45,85,0 275,85,0 275,85,38 45,85,38" points="106,131 296,131 296,100 106,100"/><polygon class="fs" data-w="275,40,0 275,85,0 275,85,38 275,40,38" points="298,92 296,131 296,100 298,61"/><polygon class="ft" data-w="45,40,38 275,40,38 275,85,38 45,85,38" points="111,61 298,61 296,100 106,100"/><polygon class="fs" data-w="120,205,0 230,205,0 230,205,26 120,205,26" points="157,234 252,234 252,212 157,212"/><polygon class="fs" data-w="230,150,0 230,205,0 230,205,26 230,150,26" points="255,187 252,234 252,212 255,165"/><polygon class="ft" data-w="120,150,26 230,150,26 230,205,26 120,205,26" points="162,165 255,165 252,212 157,212"/><polygon class="fs" data-w="290,110,0 330,110,0 330,110,56 290,110,56" points="308,153 341,153 341,106 308,106"/><polygon class="fs" data-w="330,40,0 330,110,0 330,110,56 330,40,56" points="343,92 341,153 341,106 343,47"/><polygon class="ft" data-w="290,40,56 330,40,56 330,110,56 290,110,56" points="311,47 343,47 341,106 308,106"/><polygon class="w front" data-w="20,280,0 350,280,0 350,280,24 20,280,24" points="61,299 355,299 355,277 61,277"/><text data-w="185.0,246,0" class="fp-label" x="210" y="270" text-anchor="middle">آشپزخانه هوشمند</text><circle data-w="20,20,64" class="nd" cx="93" cy="24" r="4"/><circle data-w="350,280,24" class="nd" cx="355" cy="277" r="4"/><g class="fp-badge" data-w="310,60,30" data-badge-for="آشپزخانه هوشمند"><circle class="fp-badge-bg" cx="326" cy="85" r="14"/><text class="fp-badge-text" x="326" y="85" data-badge-text-for="آشپزخانه هوشمند">0</text></g></g><g class="fp-room fp-room-group" data-zone-group="اتاق خواب" data-subzones="اتاق خواب مستر,اتاق خواب کودک,اتاق کار" onclick="openBedroomDrawer()"><polygon class="fp-room-bg" data-w="350,20,0 780,20,0 780,280,0 350,280,0" points="360,75 707,75 739,299 355,299"/><polygon class="w" data-w="350,20,0 780,20,0 780,20,64 350,20,64" points="360,75 707,75 707,24 360,24"/><polygon class="w" data-w="350,20,0 350,280,0 350,280,64 350,20,64" points="360,75 355,299 355,242 360,24"/><polygon class="w" data-w="780,20,0 780,280,0 780,280,64 780,20,64" points="707,75 739,299 739,242 707,24"/><polygon class="fs" data-w="480,63,0 620,63,0 620,63,42 480,63,42" points="466,112 581,112 581,78 466,78"/><polygon class="fs" data-w="480,45,0 480,63,0 480,63,42 480,45,42" points="465,97 466,112 466,78 465,62"/><polygon class="ft" data-w="480,45,42 620,45,42 620,63,42 480,63,42" points="465,62 579,62 581,78 466,78"/><polygon class="fs" data-w="480,178,0 620,178,0 620,178,22 480,178,22" points="469,211 589,211 589,192 469,192"/><polygon class="fs" data-w="480,63,0 480,178,0 480,178,22 480,63,22" points="466,112 469,211 469,192 466,94"/><polygon class="ft" data-w="480,63,22 620,63,22 620,178,22 480,178,22" points="466,94 581,94 589,192 469,192"/><polygon class="fs" data-w="495,98,0 543,98,0 543,98,30 495,98,30" points="479,142 519,142 519,117 479,117"/><polygon class="fs" data-w="495,72,0 495,98,0 495,98,30 495,72,30" points="478,120 479,142 479,117 478,95"/><polygon class="ft" data-w="495,72,30 543,72,30 543,98,30 495,98,30" points="478,95 518,95 519,117 479,117"/><polygon class="fs" data-w="558,98,0 606,98,0 606,98,30 558,98,30" points="532,142 572,142 572,117 532,117"/><polygon class="fs" data-w="558,72,0 558,98,0 558,98,30 558,72,30" points="530,120 532,142 532,117 530,95"/><polygon class="ft" data-w="558,72,30 606,72,30 606,98,30 558,98,30" points="530,95 570,95 572,117 532,117"/><polygon class="fs" data-w="435,92,0 467,92,0 467,92,26 435,92,26" points="429,137 456,137 456,116 429,116"/><polygon class="fs" data-w="435,60,0 435,92,0 435,92,26 435,60,26" points="429,110 429,137 429,116 429,88"/><polygon class="ft" data-w="435,60,26 467,60,26 467,92,26 435,92,26" points="429,88 455,88 456,116 429,116"/><polygon class="fs" data-w="635,92,0 667,92,0 667,92,26 635,92,26" points="595,137 622,137 622,116 595,116"/><polygon class="fs" data-w="635,60,0 635,92,0 635,92,26 635,60,26" points="593,110 595,137 595,116 593,88"/><polygon class="ft" data-w="635,60,26 667,60,26 667,92,26 635,92,26" points="593,88 619,88 622,116 595,116"/><polygon class="fs" data-w="720,240,0 762,240,0 762,240,46 720,240,46" points="682,264 719,264 719,224 682,224"/><polygon class="fs" data-w="720,130,0 720,240,0 720,240,46 720,130,46" points="670,170 682,264 682,224 670,131"/><polygon class="ft" data-w="720,130,46 762,130,46 762,240,46 720,240,46" points="670,131 705,131 719,224 682,224"/><polygon class="w front" data-w="350,280,0 780,280,0 780,280,24 350,280,24" points="355,299 739,299 739,277 355,277"/><text data-w="565.0,246,0" class="fp-label" x="546" y="270" text-anchor="middle">اتاق خواب</text><circle data-w="350,20,64" class="nd" cx="360" cy="24" r="4"/><circle data-w="780,280,24" class="nd" cx="739" cy="277" r="4"/><g class="fp-badge" data-w="740,60,30" data-badge-for="اتاق خواب"><circle class="fp-badge-bg" cx="679" cy="85" r="14"/><text class="fp-badge-text" x="679" y="85" data-badge-text-for="اتاق خواب">0</text></g></g><g class="fp-room" data-zone="پذیرایی و هال" onclick="setActiveZone('پذیرایی و هال')"><polygon class="fp-room-bg" data-w="20,280,0 550,280,0 550,580,0 20,580,0" points="61,299 534,299 549,557 23,557"/><polygon class="w" data-w="20,280,0 550,280,0 550,280,64 20,280,64" points="61,299 534,299 534,242 61,242"/><polygon class="w" data-w="20,280,0 20,580,0 20,580,64 20,280,64" points="61,299 23,557 23,493 61,242"/><polygon class="w" data-w="550,280,0 550,580,0 550,580,64 550,280,64" points="534,299 549,557 549,493 534,242"/><polygon class="fs" data-w="45,490,0 77,490,0 77,490,30 45,490,30" points="58,479 89,479 89,450 58,450"/><polygon class="fs" data-w="77,320,0 77,490,0 77,490,30 77,320,30" points="107,333 89,479 89,450 107,306"/><polygon class="ft" data-w="45,320,30 77,320,30 77,490,30 45,490,30" points="78,306 107,306 89,450 58,450"/><polygon class="fs" data-w="230,450,0 340,450,0 340,450,18 230,450,18" points="238,445 343,445 343,428 238,428"/><polygon class="fs" data-w="340,370,0 340,450,0 340,450,18 340,370,18" points="345,376 343,445 343,428 345,360"/><polygon class="ft" data-w="230,370,18 340,370,18 340,450,18 230,450,18" points="243,360 345,360 343,428 238,428"/><polygon class="fs" data-w="420,520,0 490,520,0 490,520,24 420,520,24" points="419,505 488,505 488,482 419,482"/><polygon class="fs" data-w="420,330,0 420,520,0 420,520,24 420,330,24" points="418,342 419,505 419,482 418,320"/><polygon class="ft" data-w="420,330,24 490,330,24 490,520,24 420,520,24" points="418,320 482,320 488,482 419,482"/><polygon class="fs" data-w="465,520,0 490,520,0 490,520,44 465,520,44" points="463,505 488,505 488,462 463,462"/><polygon class="fs" data-w="465,330,0 465,520,0 465,520,44 465,330,44" points="459,342 463,505 463,462 459,302"/><polygon class="ft" data-w="465,330,44 490,330,44 490,520,44 465,520,44" points="459,302 482,302 488,462 463,462"/><polygon class="fs" data-w="340,350,0 415,350,0 415,350,24 340,350,24" points="345,359 414,359 414,337 345,337"/><polygon class="fs" data-w="415,305,0 415,350,0 415,350,24 415,305,24" points="414,320 414,359 414,337 414,299"/><polygon class="ft" data-w="340,305,24 415,305,24 415,350,24 340,350,24" points="346,299 414,299 414,337 345,337"/><polygon class="fs" data-w="130,336,0 156,336,0 156,336,56 130,336,56" points="154,347 177,347 177,296 154,296"/><polygon class="fs" data-w="156,310,0 156,336,0 156,336,56 156,310,56" points="180,325 177,347 177,296 180,274"/><polygon class="ft" data-w="130,310,56 156,310,56 156,336,56 130,336,56" points="156,274 180,274 177,296 154,296"/><polygon class="w front" data-w="20,580,0 550,580,0 550,580,24 20,580,24" points="23,557 549,557 549,533 23,533"/><text data-w="285.0,546,0" class="fp-label" x="287" y="528" text-anchor="middle">پذیرایی و هال</text><circle data-w="20,280,64" class="nd" cx="61" cy="242" r="4"/><circle data-w="550,580,24" class="nd" cx="549" cy="533" r="4"/><g class="fp-badge" data-w="510,320,30" data-badge-for="پذیرایی و هال"><circle class="fp-badge-bg" cx="500" cy="306" r="14"/><text class="fp-badge-text" x="500" y="306" data-badge-text-for="پذیرایی و هال">0</text></g></g><g class="fp-room" data-zone="سیستم حفاظتی و پارکینگ" onclick="setActiveZone('سیستم حفاظتی و پارکینگ')"><polygon class="fp-room-bg" data-w="550,280,0 780,280,0 780,580,0 550,580,0" points="534,299 739,299 777,557 549,557"/><polygon class="w" data-w="550,280,0 780,280,0 780,280,64 550,280,64" points="534,299 739,299 739,242 534,242"/><polygon class="w" data-w="550,280,0 550,580,0 550,580,64 550,280,64" points="534,299 549,557 549,493 534,242"/><polygon class="w" data-w="780,280,0 780,580,0 780,580,64 780,280,64" points="739,299 777,557 777,493 739,242"/><polygon class="fs" data-w="610,495,0 720,495,0 720,495,24 610,495,24" points="603,484 709,484 709,461 603,461"/><polygon class="fs" data-w="610,335,0 610,495,0 610,495,24 610,335,24" points="591,346 603,484 603,461 591,324"/><polygon class="ft" data-w="610,335,24 720,335,24 720,495,24 610,495,24" points="591,324 692,324 709,461 603,461"/><polygon class="fs" data-w="625,450,0 705,450,0 705,450,44 625,450,44" points="614,445 690,445 690,403 614,403"/><polygon class="fs" data-w="625,375,0 625,450,0 625,450,44 625,375,44" points="608,380 614,445 614,403 608,340"/><polygon class="ft" data-w="625,375,44 705,375,44 705,450,44 625,450,44" points="608,340 682,340 690,403 614,403"/><polygon class="w front" data-w="550,580,0 780,580,0 780,580,24 550,580,24" points="549,557 777,557 777,533 549,533"/><text data-w="665.0,546,0" class="fp-label" x="660" y="528" text-anchor="middle">پارکینگ و حفاظتی</text><circle data-w="550,280,64" class="nd" cx="534" cy="242" r="4"/><circle data-w="780,580,24" class="nd" cx="777" cy="533" r="4"/><g class="fp-badge" data-w="740,320,30" data-badge-for="سیستم حفاظتی و پارکینگ"><circle class="fp-badge-bg" cx="708" cy="306" r="14"/><text class="fp-badge-text" x="708" y="306" data-badge-text-for="سیستم حفاظتی و پارکینگ">0</text></g></g></svg><div class="iso-bar"><button type="button" class="on">نمای سه‌بعدی</button><button type="button">نمای بالا</button></div>
<div class="iso-panel"><h4 id="isoName">یک فضا را انتخاب کنید</h4><small id="isoSub">روی پلان بزنید</small><svg viewBox="0 0 156 116"><rect data-m="آشپزخانه هوشمند" x="2" y="2" width="66" height="52"/><rect data-m="اتاق خواب" x="68" y="2" width="86" height="52"/><rect data-m="پذیرایی و هال" x="2" y="54" width="106" height="60"/><rect data-m="سیستم حفاظتی و پارکینگ" x="108" y="54" width="46" height="60"/></svg>
<div><span>فضاهای تنظیم‌شده</span><b id="isoCount">۰ از ۴</b></div><i><em id="isoFill"></em></i></div>
<div class="fp-tooltip" id="fpTooltip"></div>
</div>
</div>
<div class="helper-text">
یا از لیست زیر انتخاب کنید:
</div>
<div class="zone-list-compact">
<?php foreach ($zones as $zoneName => $zone): ?>
<?php if (!empty($zone['group']) && !empty($zone['sub'])): ?>
<button type="button" class="zone-btn-compact zone-btn-group" data-zone-group="<?php echo htmlspecialchars($zoneName, ENT_QUOTES, 'UTF-8'); ?>" data-subzones="<?php echo htmlspecialchars(implode(',', array_keys($zone['sub'])), ENT_QUOTES, 'UTF-8'); ?>" onclick="openBedroomDrawer()">
<i class="bi <?php echo $zone['icon']; ?>"></i>
<span><?php echo htmlspecialchars($zone['title'], ENT_QUOTES, 'UTF-8'); ?></span>
<span class="zone-count" data-count-for="<?php echo htmlspecialchars($zoneName, ENT_QUOTES, 'UTF-8'); ?>">0</span>
<i class="bi bi-chevron-left zone-btn-group-arrow"></i>
</button>
<?php else: ?>
<button type="button" class="zone-btn-compact" data-zone="<?php echo htmlspecialchars($zoneName, ENT_QUOTES, 'UTF-8'); ?>" onclick="setActiveZone(this.dataset.zone)">
<i class="bi <?php echo $zone['icon']; ?>"></i>
<span><?php echo htmlspecialchars($zone['title'], ENT_QUOTES, 'UTF-8'); ?></span>
<span class="zone-count" data-count-for="<?php echo htmlspecialchars($zoneName, ENT_QUOTES, 'UTF-8'); ?>">0</span>
</button>
<?php endif; ?>
<?php endforeach; ?>
</div>

<div class="room-drawer-overlay" id="bedroomDrawerOverlay" onclick="if(event.target===this) closeBedroomDrawer()">
<div class="room-drawer" id="bedroomDrawer" role="dialog" aria-modal="true">
<div class="room-drawer-header">
<div class="room-drawer-title"><i class="bi bi-lamp-fill"></i> انتخاب نوع اتاق خواب</div>
<button type="button" class="room-drawer-close" onclick="closeBedroomDrawer()"><i class="bi bi-x-lg"></i></button>
</div>
<p class="room-drawer-subtitle">فضای مدنظرتان را انتخاب کنید تا تجهیزات هوشمند مخصوص همان فضا را برایش تنظیم کنید.</p>
<div class="room-drawer-options">
<?php foreach ($zones['اتاق خواب']['sub'] as $subName => $subZone): ?>
<button type="button" class="room-drawer-option" data-zone="<?php echo htmlspecialchars($subName, ENT_QUOTES, 'UTF-8'); ?>" onclick="selectBedroomOption(this.dataset.zone)">
<span class="room-drawer-option-icon"><i class="bi <?php echo $subZone['icon']; ?>"></i></span>
<span class="room-drawer-option-info">
<strong><?php echo htmlspecialchars($subZone['title'], ENT_QUOTES, 'UTF-8'); ?></strong>
<span><?php echo htmlspecialchars($subZone['desc'], ENT_QUOTES, 'UTF-8'); ?></span>
</span>
<span class="room-drawer-option-count" data-count-for="<?php echo htmlspecialchars($subName, ENT_QUOTES, 'UTF-8'); ?>">خالی</span>
<i class="bi bi-chevron-left"></i>
</button>
<?php endforeach; ?>
</div>
</div>
</div>

<div class="showcase-section" id="section-showcase">
<div class="showcase-section-header">
<h3><i class="bi bi-bag-heart-fill"></i> سایر محصولات و راهکارهای هوشمند</h3>
<p>بقیه‌ی محصولات شرکت را مشاهده کنید و به لیست تجهیزات خود اضافه کنید</p>
</div>
<div class="showcase-grid">
<?php foreach ($showcase_categories as $catKey => $cat): $catCount = count($cat['products']); ?>
<button type="button" class="showcase-cat-btn" style="--cat-color:<?php echo htmlspecialchars($cat['color'], ENT_QUOTES, 'UTF-8'); ?>;" data-zone="<?php echo htmlspecialchars($cat['title'], ENT_QUOTES, 'UTF-8'); ?>" onclick="scOpenAndLoad('<?php echo $catKey; ?>', <?php echo htmlspecialchars(json_encode($cat['title'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>)">
<span class="showcase-cat-icon"><i class="bi <?php echo $cat['icon']; ?>"></i></span>
<span class="showcase-cat-info">
<strong><?php echo htmlspecialchars($cat['title'], ENT_QUOTES, 'UTF-8'); ?></strong>
<span><?php echo htmlspecialchars($cat['subtitle'], ENT_QUOTES, 'UTF-8'); ?> · <?php echo $catCount; ?> محصول</span>
</span>
<span class="showcase-cat-badge" data-count-for="<?php echo htmlspecialchars($cat['title'], ENT_QUOTES, 'UTF-8'); ?>"></span>
<span class="showcase-cat-arrow"><i class="bi bi-chevron-left"></i></span>
</button>
<?php endforeach; ?>
</div>
</div>

<?php foreach ($showcase_categories as $catKey => $cat): ?>
<div class="pd-modal-overlay" id="sc-overlay-<?php echo $catKey; ?>" onclick="if(event.target===this) closeShowcaseModal('<?php echo $catKey; ?>')">
<div class="pd-modal-box showcase-modal-box" onclick="event.stopPropagation()" style="--cat-color:<?php echo htmlspecialchars($cat['color'], ENT_QUOTES, 'UTF-8'); ?>;">
<button type="button" class="pd-modal-close" onclick="closeShowcaseModal('<?php echo $catKey; ?>')" aria-label="بستن"><i class="bi bi-x-lg"></i></button>
<div class="showcase-modal-header">
<span class="sc-modal-icon"><i class="bi <?php echo $cat['icon']; ?>"></i></span>
<div>
<h4><?php echo htmlspecialchars($cat['title'], ENT_QUOTES, 'UTF-8'); ?></h4>
<p><?php echo htmlspecialchars($cat['subtitle'], ENT_QUOTES, 'UTF-8'); ?></p>
</div>
</div>
<div class="sc-products-grid" id="sc-modal-<?php echo $catKey; ?>">
<?php foreach ($cat['products'] as $sp):
$sp_image = (!empty($sp['image']) && file_exists($sp['image'])) ? $sp['image'] : '';
$sp_has_image = $sp_image !== '';
?>
<div class="sc-product-card">
<div class="sc-image-wrap">
<?php if ($sp_has_image): ?>
<img src="<?php echo htmlspecialchars($sp_image); ?>" alt="<?php echo htmlspecialchars($sp['name'], ENT_QUOTES, 'UTF-8'); ?>" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
<?php endif; ?>
<i class="bi <?php echo $cat['fallback_icon']; ?>" style="<?php echo $sp_has_image ? 'display:none;' : 'display:flex;'; ?>"></i>
</div>
<div class="sc-product-name"><?php echo htmlspecialchars($sp['name'], ENT_QUOTES, 'UTF-8'); ?></div>
<div class="sc-product-price"><i class="bi bi-tag-fill"></i> <span><?php echo number_format((float)$sp['price']); ?> تومان</span></div>
<div class="sc-qty-control">
<button type="button" class="sc-qty-btn" onclick="scChangeQty('<?php echo $catKey; ?>', <?php echo $sp['id']; ?>, -1)"><i class="bi bi-dash"></i></button>
<span class="sc-qty-val" data-pid="<?php echo $sp['id']; ?>" data-qty="0">۰</span>
<button type="button" class="sc-qty-btn" onclick="scChangeQty('<?php echo $catKey; ?>', <?php echo $sp['id']; ?>, 1)"><i class="bi bi-plus"></i></button>
</div>
</div>
<?php endforeach; ?>
</div>
<div class="showcase-modal-footer">
<div class="sc-footer-total">جمع این دسته: <b id="sc-total-<?php echo $catKey; ?>">۰ تومان</b></div>
<button type="button" class="sc-confirm-btn" onclick="scConfirmCategory('<?php echo $catKey; ?>', <?php echo htmlspecialchars(json_encode($cat['title'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>)"><i class="bi bi-bookmark-check"></i> افزودن به لیست نهایی</button>
</div>
</div>
</div>
<?php endforeach; ?>

</div>
<div class="card-box calculator-panel" id="section-calculator">
<h3 id="selected-zone-title"><i class="bi bi-calculator"></i> یک فضا را از نقشه انتخاب کنید</h3>
<div id="products-list" class="products-container">
<?php if (count($products) > 0): ?>
<div class="product-buttons-grid">
<?php foreach ($products as $product):
$product_id = (int)$product['id'];
$product_image = isset($product_images[$product_id]) ? $product_images[$product_id] : '';
$has_image = !empty($product_image) && file_exists($product_image);
?>
<button type="button" class="product-select-btn" data-product-id="<?php echo $product_id; ?>" onclick="openProductModal(<?php echo $product_id; ?>)" title="<?php echo htmlspecialchars($product['product_name'], ENT_QUOTES, 'UTF-8'); ?>">
<span class="product-select-qty-badge" data-select-qty-for="<?php echo $product_id; ?>">۰</span>
<span class="product-select-icon">
<?php if ($has_image): ?>
<img src="<?php echo htmlspecialchars($product_image); ?>" alt="" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
<i class="bi bi-cpu-fill" style="display:none;"></i>
<?php else: ?>
<i class="bi bi-cpu-fill"></i>
<?php endif; ?>
</span>
<span class="product-select-name"><?php echo htmlspecialchars($product['product_name'], ENT_QUOTES, 'UTF-8'); ?></span>
</button>
<?php endforeach; ?>
</div>
<?php foreach ($products as $product):
$product_id = (int)$product['id'];
$product_image = isset($product_images[$product_id]) ? $product_images[$product_id] : '';
$has_image = !empty($product_image) && file_exists($product_image);
?>
<div class="pd-modal-overlay" id="product-modal-<?php echo $product_id; ?>" onclick="if(event.target===this) closeProductModal(<?php echo $product_id; ?>)">
<div class="pd-modal-box" onclick="event.stopPropagation()">
<button type="button" class="pd-modal-close" onclick="closeProductModal(<?php echo $product_id; ?>)" aria-label="بستن"><i class="bi bi-x-lg"></i></button>
<div class="product-card" data-product-id="<?php echo $product_id; ?>">
<div class="product-badge"> انتخاب شده </div>
<div class="product-image-wrapper">
<?php if ($has_image): ?>
<!-- نمایش تصویر -->
<img src="<?php echo htmlspecialchars($product_image); ?>"
alt="<?php echo htmlspecialchars($product['product_name']); ?>"
onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
<?php endif; ?>
<!-- Placeholder (آیکون CPU) - اگر تصویر نباشد نمایش داده می‌شود -->
<div class="product-image-placeholder" style="<?php echo $has_image ? 'display:none;' : 'display:flex;'; ?>">
<i class="bi bi-cpu-fill"></i>
<span>BMS</span>
</div>
<!-- بج "انتخاب شده" -->
<div class="product-image-badge">
<i class="bi bi-check-lg"></i> انتخاب شده
</div>
<!-- بج تعداد -->
<div class="product-qty-badge" data-qty-for="<?php echo $product_id; ?>">۰</div>
</div>
<div class="product-info">
<strong class="product-name"><?php echo htmlspecialchars($product['product_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
<div class="product-price">
<i class="bi bi-tag-fill"></i>
<span>قیمت:</span>
<span class="product-price-amount"><?php echo number_format((float)$product['price']); ?> تومان</span>
</div>
</div>
<div class="quantity-control">
<button type="button" class="qty-btn" onclick="changeQty(this, -1)">
<i class="bi bi-dash"></i>
</button>
<input type="number" class="qty-input"
data-product-id="<?php echo $product_id; ?>"
data-price="<?php echo (float)$product['price']; ?>"
value="0" min="0" step="1"
oninput="updateCurrentZonePreview(); updateProductCard(this);">
<button type="button" class="qty-btn" onclick="changeQty(this, 1)">
<i class="bi bi-plus"></i>
</button>
</div>
</div>
</div>
</div>
<?php endforeach; ?>
<?php else: ?>
<p class="no-products">هیچ محصولی در دیتابیس یافت نشد!</p>
<?php endif; ?>
</div>
<div class="zone-actions">
<button type="button" class="save-zone-btn" onclick="saveCurrentZone()"><i class="bi bi-bookmark-check"></i> ذخیره تجهیزات این فضا</button>
<button type="button" class="clear-zone-btn" onclick="clearCurrentZone()"><i class="bi bi-arrow-counterclockwise"></i> پاک کردن این فضا</button>
</div>
<div class="selection-summary">
<h3><i class="bi bi-list-check"></i> تجهیزات انتخاب‌شده</h3>
<div id="saved-selections">
<div class="empty-summary">هنوز تجهیزی برای هیچ فضایی ذخیره نشده است.</div>
</div>
</div>
<div class="total-box">
<div class="total-base">
<div class="total-label">
<i class="bi bi-calculator-fill"></i>
قیمت کل برآورد شده:
</div>
<div class="total-amount" id="final-total"></div>
<div class="total-unit">تومان</div>
</div>
<div class="installation-fee install-mandatory">
<div class="install-info">
<span class="install-icon"><i class="bi bi-tools"></i></span>
<div class="install-text">
<span class="install-title">هزینه نصب و راه‌اندازی <small class="install-percent">+<?php echo bms_fa($install_percent); ?>٪</small></span>
<span class="install-sub">نصب توسط تیم فنی انجام می‌شود و به‌صورت خودکار به مبلغ اضافه می‌شود</span>
</div>
</div>
<div class="install-side">
<span class="install-lock"><i class="bi bi-lock-fill"></i> الزامی</span>
<span class="install-amount" id="installCardAmount"></span>
</div>
<input type="checkbox" id="installToggle" checked disabled hidden>
</div>
<div class="total-final" id="totalFinalSection" style="display:none;">
<div class="final-row">
<span class="final-label">قیمت پایه:</span>
<span class="final-value" id="basePriceDisplay">۰</span>
</div>
<div class="final-row install-row">
<span class="final-label">
<i class="bi bi-plus-circle-fill"></i>
هزینه نصب (<?php echo bms_fa($install_percent); ?>٪):
</span>
<span class="final-value install-value" id="installPriceDisplay">۰</span>
</div>
<div class="final-divider"></div>
<div class="final-row total-row">
<span class="final-label">
<i class="bi bi-check-circle-fill"></i>
قیمت نهایی:
</span>
<span class="final-value total-value" id="finalPriceDisplay">۰</span>
</div>
</div>
<small id="total-count">مجموع تجهیزات انتخاب‌شده: ۰ عدد</small>
<input type="hidden" name="total_price" id="hidden_total_price" value="0">
</div>
<div id="hidden-items-container"></div>
<div class="form-group" id="fg-name" data-error-msg="">
<label><i class="bi bi-person"></i> نام و نام خانوادگی:</label>
<input type="text" name="customer_name" id="customer_name" placeholder="مثلاً عمران جلیلیان حامد" oninput="clearFieldError('fg-name')">
<i class="bi bi-exclamation-circle-fill error-indicator"></i>
</div>
<div class="form-group" id="fg-phone" data-error-msg="">
<label><i class="bi bi-telephone"></i> شماره تماس:</label>
<input type="text" name="customer_phone" id="customer_phone" placeholder="مثلاً 09123456789" oninput="clearFieldError('fg-phone')">
<i class="bi bi-exclamation-circle-fill error-indicator"></i>
</div>
<div class="btn-group">
<button type="submit" name="submit_invoice" class="submit-btn" onclick="return prepareSubmission()">
<i class="bi bi-check-circle"></i> ثبت و ارسال پیش‌فاکتور
</button>
<button type="button" class="submit-btn appointment-btn" onclick="openAppointmentModal()">
<i class="bi bi-calendar-check"></i> رزرو مشاوره رایگان
</button>
<button type="button" class="print-btn" onclick="generateProfessionalInvoice()">
<i class="bi bi-printer"></i>
چاپ پیش‌ فاکتور (PDF)
</button>
</div>
</div>
</div>
</form>
</div>
<footer class="app-footer">
<div class="app-footer-inner">
<div class="app-footer-grid">
<div class="app-footer-col">
<div class="app-footer-logo-row">
<div class="app-topbar-logo" role="img" aria-label="لوگوی ایوان"></div>
<b style="color:#fff;font-size:16px;"><?php echo bms_txt('footer_brand', 'سامانه هوشمند BMS'); ?></b>
</div>
<p><?php echo bms_txt('footer_about', 'ارائه‌دهنده راهکارهای هوشمندسازی ساختمان، امنیت و مدیریت انرژی با کیفیت اجرای حرفه‌ای و پشتیبانی تخصصی.'); ?></p>
<div class="app-footer-social">
<?php if (bms_cfg('social_instagram') !== ''): ?><a href="<?php echo bms_txt('social_instagram', ''); ?>" target="_blank" rel="noopener" aria-label="اینستاگرام"><i class="bi bi-instagram"></i></a><?php endif; ?>
<?php if (bms_cfg('social_telegram') !== ''): ?><a href="<?php echo bms_txt('social_telegram', ''); ?>" target="_blank" rel="noopener" aria-label="تلگرام"><i class="bi bi-telegram"></i></a><?php endif; ?>
<?php if (bms_cfg('social_whatsapp') !== ''): ?><a href="<?php echo bms_txt('social_whatsapp', ''); ?>" target="_blank" rel="noopener" aria-label="واتس‌اپ"><i class="bi bi-whatsapp"></i></a><?php endif; ?>
<a href="tel:<?php echo e_attr_tel(); ?>" aria-label="تماس تلفنی"><i class="bi bi-telephone-fill"></i></a>
</div>
</div>
<div class="app-footer-col">
<h4><i class="bi bi-link-45deg"></i> دسترسی سریع</h4>
<ul>
<li><a onclick="scrollToSection('section-map')"><i class="bi bi-chevron-left"></i> نقشه تعاملی</a></li>
<li><a onclick="scrollToSection('section-showcase')"><i class="bi bi-chevron-left"></i> سایر محصولات</a></li>
<li><a onclick="scrollToSection('section-calculator')"><i class="bi bi-chevron-left"></i> ماشین‌حساب قیمت</a></li>
<li><a onclick="openAppointmentModal()"><i class="bi bi-chevron-left"></i> رزرو مشاوره</a></li>
</ul>
</div>
<div class="app-footer-col">
<h4><i class="bi bi-house-gear-fill"></i> خدمات ما</h4>
<ul>
<li><i class="bi bi-shield-lock-fill"></i> سیستم‌های امنیتی</li>
<li><i class="bi bi-lightbulb-fill"></i> لایتینگ هوشمند</li>
<li><i class="bi bi-door-closed-fill"></i> دستگیره‌های هوشمند</li>
<li><i class="bi bi-plug-fill"></i> پریزهای هوشمند</li>
</ul>
</div>
<div class="app-footer-col">
<h4><i class="bi bi-geo-alt-fill"></i> ارتباط با ما</h4>
<ul>
<li><i class="bi bi-telephone-fill"></i> <?php echo bms_txt('contact_phone', '۰۲۱-۰۰۰۰۰۰۰۰'); ?></li>
<li><i class="bi bi-envelope-fill"></i> <?php echo bms_txt('contact_email', 'info@example.com'); ?></li>
<li><i class="bi bi-geo-alt-fill"></i> <?php echo bms_txt('contact_address', 'مشهد، ایران'); ?></li>
<li><i class="bi bi-clock-fill"></i> <?php echo bms_txt('contact_hours', 'شنبه تا پنجشنبه، ۹ تا ۱۸'); ?></li>
</ul>
</div>
</div>
<div class="app-footer-bottom">
<div>© <?php echo date('Y'); ?> <b><?php echo bms_txt('footer_copy', 'سامانه هوشمندسازی ساختمان'); ?></b> — تمامی حقوق محفوظ است.</div>
<div><?php echo bms_txt('footer_credit', 'طراحی و توسعه اختصاصی'); ?></div>
</div>
</div>
</footer>
<nav class="app-bottom-nav" id="appBottomNav">
<button type="button" class="app-bottom-nav-item active" data-nav="top" onclick="scrollToSection('top', this)"><i class="bi bi-house-door-fill"></i><span>خانه</span></button>
<button type="button" class="app-bottom-nav-item" data-nav="section-map" onclick="scrollToSection('section-map', this)"><i class="bi bi-map-fill"></i><span>نقشه</span></button>
<button type="button" class="app-bottom-nav-item main-cta" onclick="openAppointmentModal()">
<span class="bn-circle"><i class="bi bi-calendar2-check-fill"></i></span>
<span>رزرو</span>
</button>
<button type="button" class="app-bottom-nav-item" id="bnInvoiceMgr" onclick="openInvoiceManager()" aria-label="مدیریت پیش‌فاکتور">
<i class="bi bi-receipt-cutoff"></i><span>پیش‌فاکتور</span>
<span class="bn-badge" id="bottomNavBadge" style="display:none;">0</span>
</button>
<button type="button" class="app-bottom-nav-item" onclick="openSidebar()"><i class="bi bi-list"></i><span>منو</span></button>
</nav>

<div class="modal-overlay" id="errorModal" onclick="handleOverlayClick(event)">
<div class="modal-box" onclick="event.stopPropagation()">
<button type="button" class="modal-close-x" onclick="closeErrorModal()" aria-label="بستن">
<i class="bi bi-x-lg"></i>
</button>
<div class="modal-header">
<div class="modal-icon-wrap">
<i class="bi bi-exclamation-triangle-fill"></i>
</div>
<h2 class="modal-title">اطلاعات ناقص است</h2>
<p class="modal-subtitle">لطفاً پیش از ارسال، فیلدهای زیر را تکمیل نمایید</p>
</div>
<div class="modal-body">
<p class="modal-message">
برای ثبت نهایی پیش‌فاکتور، لازم است اطلاعات هویتی شما به‌درستی وارد شود.
لطفاً فیلدهای مشخص‌شده را تکمیل کنید.
</p>
<ul class="error-list" id="errorList"></ul>
</div>
<div class="modal-footer">
<button type="button" class="modal-btn modal-btn-primary" onclick="goToFirstError()">
<i class="bi bi-arrow-down-circle-fill"></i>
مشاهده و تکمیل فیلدها
</button>
</div>
</div>
</div>
<div class="appointment-modal" id="appointmentModal" onclick="if(event.target===this)closeAppointmentModal()">
<div class="appointment-box" onclick="event.stopPropagation()">
<button type="button" class="modal-close-x" onclick="closeAppointmentModal()" style="position:absolute;top:14px;left:14px;width:32px;height:32px;border-radius:50%;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.1);color:#fff;cursor:pointer;display:flex;align-items:center;justify-content:center;font-size:16px;transition:all .25s;z-index:2;"><i class="bi bi-x-lg"></i></button>
<div class="appointment-header">
<div class="appointment-icon-wrap"><i class="bi bi-calendar2-check"></i></div>
<h2 class="appointment-title">رزرو مشاوره رایگان</h2>
<p class="appointment-subtitle">با کارشناسان ما برای مشاوره تخصصی وقت رزرو کنید</p>
</div>
<!-- ==========================================
     مودال خطای فرم رزرو مشاوره
     ========================================== -->
<div class="modal-overlay" id="appointmentErrorModal"
     onclick="handleAppointmentErrorOverlay(event)">

    <div class="modal-box" onclick="event.stopPropagation()">

        <button
            type="button"
            class="modal-close-x"
            onclick="closeAppointmentErrorModal()"
            aria-label="بستن">
            <i class="bi bi-x-lg"></i>
        </button>

        <div class="modal-header">

            <div class="modal-icon-wrap">
                <i class="bi bi-exclamation-triangle-fill"></i>
            </div>

            <h2 class="modal-title">
                اطلاعات ناقص است
            </h2>

            <p class="modal-subtitle">
                لطفاً پیش از ثبت نهایی رزرو، اطلاعات زیر را تکمیل نمایید
            </p>

        </div>

        <div class="modal-body">

            <p class="modal-message">
                برای ثبت نهایی رزرو مشاوره، لازم است اطلاعات تماس شما
                به‌درستی وارد شود.
                لطفاً موارد مشخص‌شده را بررسی و تکمیل کنید.
            </p>

            <ul class="error-list" id="appointmentErrorList"></ul>

        </div>

        <div class="modal-footer">

            <button
                type="button"
                class="modal-btn modal-btn-primary"
                onclick="goToFirstAppointmentError()">

                <i class="bi bi-arrow-down-circle-fill"></i>

                مشاهده و تکمیل فیلدها

            </button>

        </div>

    </div>

</div>
<div class="progress-bar">
<div class="progress-step active" id="step1-indicator"><div class="progress-dot">۱</div><div class="progress-label">انتخاب تاریخ</div></div>
<div class="progress-step" id="step2-indicator"><div class="progress-dot">۲</div><div class="progress-label">انتخاب ساعت</div></div>
<div class="progress-step" id="step3-indicator"><div class="progress-dot">۳</div><div class="progress-label">اطلاعات تماس</div></div>
</div>
<div class="step-content active" id="step1">
<h3 style="color: #3b82f6; margin: 0 0 15px; font-size: 16px;"><i class="bi bi-calendar3"></i> تاریخ موردنظر را انتخاب کنید</h3>
<div class="calendar-grid">
<?php foreach ($available_dates as $date_info): ?>
<div class="calendar-day <?php echo $date_info['is_holiday'] ? 'disabled holiday' : ''; ?>" data-date="<?php echo $date_info['date']; ?>" onclick="<?php echo !$date_info['is_holiday'] ? 'selectDate(this)' : ''; ?>">
<div class="day-name"><?php echo $date_info['day_name']; ?></div>
<div class="day-num"><?php echo $date_info['day_num']; ?></div>
</div>
<?php endforeach; ?>
</div>
<div class="modal-actions">
<button type="button" class="modal-btn modal-btn-secondary" onclick="closeAppointmentModal()"><i class="bi bi-x-circle"></i> انصراف</button>
<button type="button" class="modal-btn modal-btn-primary" id="nextBtn1" onclick="goToStep(2)" disabled>مرحله بعد <i class="bi bi-arrow-left"></i></button>
</div>
</div>
<div class="step-content" id="step2">
<h3 style="color: #3b82f6; margin: 0 0 15px; font-size: 16px;"><i class="bi bi-clock"></i> ساعت موردنظر را انتخاب کنید</h3>
<div class="time-slots" id="timeSlotsContainer"></div>
<div class="modal-actions">
<button type="button" class="modal-btn modal-btn-secondary" onclick="goToStep(1)"><i class="bi bi-arrow-right"></i> مرحله قبل</button>
<button type="button" class="modal-btn modal-btn-primary" id="nextBtn2" onclick="goToStep(3)" disabled>مرحله بعد <i class="bi bi-arrow-left"></i></button>
</div>
</div>
<div class="step-content" id="step3">
<h3 style="color: #3b82f6; margin: 0 0 15px; font-size: 16px;"><i class="bi bi-person-check"></i> اطلاعات تماس خود را وارد کنید</h3>
<form method="POST" action="" id="appointmentForm">
<input type="hidden" name="apt_date" id="apt_date" value="">
<input type="hidden" name="apt_time" id="apt_time" value="">
<input type="hidden" name="book_appointment" value="1">
<div class="apt-form-group">
<label><i class="bi bi-person"></i> نام و نام خانوادگی:</label>
<input type="text" name="apt_name" id="apt_name" placeholder="مثلاً علی احمدی">
</div>
<div class="apt-form-group">
<label><i class="bi bi-telephone"></i> شماره تماس:</label>
<input type="text" name="apt_phone" id="apt_phone" placeholder="مثلاً 09123456789">
</div>
<div class="apt-form-group">
<label><i class="bi bi-chat-text"></i> توضیحات (اختیاری):</label>
<textarea name="apt_notes" placeholder="اگر سوال یا نکته خاصی دارید، اینجا بنویسید..."></textarea>
</div>
<div class="modal-actions">
<button type="button" class="modal-btn modal-btn-secondary" onclick="goToStep(2)"><i class="bi bi-arrow-right"></i> مرحله قبل</button>
<button type="submit" name="book_appointment" class="modal-btn modal-btn-primary"><i class="bi bi-check-circle"></i> ثبت نهایی رزرو</button>
</div>
</form>
</div>
<div class="step-content" id="successStep">
<div class="success-state">
<div class="success-icon"><i class="bi bi-check-lg"></i></div>
<h2 class="success-title">رزرو شما با موفقیت ثبت شد!</h2>
<p class="success-message">همکاران ما به‌زودی با شما تماس خواهند گرفت.</p>
<div class="success-details">
<div class="success-details-row"><span class="success-details-label">تاریخ مشاوره:</span><span class="success-details-value" id="successDate"></span></div>
<div class="success-details-row"><span class="success-details-label">ساعت مشاوره:</span><span class="success-details-value" id="successTime"></span></div>
</div>
<div class="modal-actions" style="margin-top: 24px;">
<button type="button" class="modal-btn modal-btn-primary" onclick="closeAppointmentModal()"><i class="bi bi-check-circle"></i> بستن</button>
</div>
</div>
</div>
</div>
</div>
<!-- =====================================================
PROFESSIONAL BMS INVOICE
===================================================== -->
<div id="professionalInvoice">
<div class="invoice-page">
<!-- HEADER -->
<div class="invoice-header">
<div class="invoice-header-right">
<div class="invoice-document-label">
شماره پیش‌فاکتور
</div>
<div
class="invoice-document-number"
id="invoiceNumber">
</div>
</div>
<div class="invoice-header-center">
<div class="invoice-bismillah">
بسمه تعالی
</div>
<div class="invoice-main-title">
پیش‌فاکتور سیستم هوشمندسازی ساختمان
</div>
</div>
<div class="invoice-logo-box">
<img src="data:image/png;base64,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" alt="EVAN">
</div>
</div>
<!-- CUSTOMER / DOCUMENT INFO -->
<div class="invoice-information">
<div class="invoice-info-card">
<div class="invoice-info-heading">
مشخصات مشتری
</div>
<div class="invoice-info-line">
<span>
نام و نام خانوادگی
</span>
<span id="invoiceCustomerName">
</span>
</div>
<div class="invoice-info-line">
<span>
شماره تماس
</span>
<span id="invoiceCustomerPhone">
</span>
</div>
</div>
<div class="invoice-info-card">
<div class="invoice-info-heading">
مشخصات پیش‌فاکتور
</div>
<div class="invoice-info-line">
<span>
تاریخ صدور
</span>
<span id="invoiceDate">
</span>
</div>
<div class="invoice-info-line">
<span>
وضعیت
</span>
<span>
پیش‌فاکتور
</span>
</div>
<div class="invoice-info-line">
<span>
کارشناس فروش
</span>
</div>
</div>
</div>
<!-- INTRO -->
<div class="invoice-introduction">
<strong>
موضوع پیش‌فاکتور:
</strong>
تهیه و برآورد هزینه تجهیزات سیستم
هوشمندسازی ساختمان بر اساس فضاها و تجهیزات
انتخاب‌شده توسط مشتری.
</div>
<!-- PRODUCTS -->
<div class="invoice-section-heading">
جزئیات تجهیزات انتخاب‌شده
</div>
<div class="invoice-table-container">
<table class="invoice-table">
<thead>
<tr>
<th>ردیف</th>
<th>تصویر</th>
<th>شرح تجهیزات</th>
<th>تعداد</th>
<th>قیمت واحد</th>
<th>مبلغ کل</th>
</tr>
</thead>
<tbody id="invoiceItemsBody">
</tbody>
</table>
</div>
<!-- FINANCIAL -->
<div class="invoice-financial">
<div class="invoice-totals">
<div class="invoice-total-line">
<span>
مبلغ کل تجهیزات
</span>
<strong id="invoiceBasePrice">
۰ تومان
</strong>
</div>
<div class="invoice-total-line">
<span>
هزینه نصب و راه‌اندازی
</span>
<strong id="invoiceInstallPrice">
۰ تومان
</strong>
</div>
<div class="invoice-final-total">
<span>
مبلغ نهایی
</span>
<strong id="invoiceFinalPrice">
۰ تومان
</strong>
</div>
</div>
<div class="invoice-conditions">
<div class="invoice-conditions-title">
شرایط و توضیحات
</div>
<ul>
<?php foreach (bms_terms() as $__term): ?>
<li>
<?php echo $__term; ?>
</li>
<?php endforeach; ?>
</ul>
</div>
</div>
<!-- SIGNATURE -->
<div class="invoice-signatures">
<div>
فروشنده
<div class="invoice-signature-line"></div>
واحد فروش EVAN
</div>
<div>
خریدار
<div class="invoice-signature-line"></div>
تأیید مشتری
</div>
</div>
<!-- FOOTER -->
<div class="invoice-footer">
<div class="invoice-footer-item">
سیستم هوشمندسازی ساختمان
</div>
<div class="invoice-footer-item">
تماس با واحد فروش
</div>
<div class="invoice-footer-item">
پیش‌فاکتور الکترونیکی
</div>
<div class="invoice-footer-brand">
EVAN
</div>
</div>
</div>
</div>
<script>
const selectedByZone = {};
let activeZone = null;
const productMeta = <?php echo $productMetaJson; ?>;
Object.assign(productMeta, <?php echo $showcaseMetaJson; ?>);
const zoneTitles = <?php echo $zoneTitlesJson; ?>;
const myInvoices = <?php echo json_encode(array_values($_SESSION['my_invoices'] ?? []), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
const myAppointments = <?php echo json_encode(array_values($_SESSION['my_apts'] ?? []), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
const invoiceJustSaved = <?php echo !empty($invoice_saved_flag) ? 'true' : 'false'; ?>;
function formatNumber(number) { return Number(number || 0).toLocaleString('fa-IR'); }
function escapeHtml(value) {
return String(value).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#039;');
}
// تابع جدید برای تغییر تعداد با دکمه
function changeQty(btn, change) {
const card = btn.closest('.product-card');
const input = card.querySelector('.qty-input');
let val = parseInt(input.value) || 0;
val = Math.max(0, val + change);
input.value = val;
updateCurrentZonePreview();
updateProductCard(input);
}
// تابع جدید برای آپدیت استایل کارت محصول
function updateProductCard(input) {
const card = input.closest('.product-card');
const qty = parseInt(input.value) || 0;
if (qty > 0) {
card.classList.add('has-quantity');
} else {
card.classList.remove('has-quantity');
}
const pid = input.dataset.productId;
const selectBtn = document.querySelector('.product-select-btn[data-product-id="' + pid + '"]');
if (selectBtn) {
selectBtn.classList.toggle('has-quantity', qty > 0);
const badge = selectBtn.querySelector('.product-select-qty-badge');
if (badge) badge.textContent = formatNumber(qty);
}
}
// باز و بستن مودال جزئیات هر محصول
function openProductModal(id) {
const modal = document.getElementById('product-modal-' + id);
if (!modal) return;
modal.classList.add('active');
document.body.style.overflow = 'hidden';
}
function closeProductModal(id) {
const modal = document.getElementById('product-modal-' + id);
if (!modal) return;
modal.classList.remove('active');
document.body.style.overflow = '';
}
document.addEventListener('keydown', function(e) {
if (e.key === 'Escape') {
document.querySelectorAll('.pd-modal-overlay.active').forEach(function(m) {
m.classList.remove('active');
});
closeBedroomDrawer();
document.body.style.overflow = '';
}
});
/* ===================== گروه اتاق خواب (مستر / کودک / کار) ===================== */
const bedroomSubzones = ['اتاق خواب مستر', 'اتاق خواب کودک', 'اتاق کار'];
function openBedroomDrawer() {
updateBedroomDrawerState();
document.getElementById('bedroomDrawerOverlay').classList.add('active');
document.body.style.overflow = 'hidden';
}
function closeBedroomDrawer() {
const overlay = document.getElementById('bedroomDrawerOverlay');
if (overlay) overlay.classList.remove('active');
if (!document.querySelector('.pd-modal-overlay.active')) document.body.style.overflow = '';
}
function selectBedroomOption(zoneName) {
closeBedroomDrawer();
setActiveZone(zoneName);
const target = document.getElementById('selected-zone-title');
if (target && target.scrollIntoView) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
function updateBedroomDrawerState() {
document.querySelectorAll('.room-drawer-option').forEach(opt => {
const zoneName = opt.dataset.zone;
const items = selectedByZone[zoneName] || {};
let count = 0;
Object.keys(items).forEach(pid => { count += Number(items[pid] || 0); });
const countEl = opt.querySelector('.room-drawer-option-count');
if (countEl) countEl.textContent = count > 0 ? formatNumber(count) + ' عدد' : 'خالی';
opt.classList.toggle('active', zoneName === activeZone);
});
}
function setActiveZone(zoneName) {
activeZone = zoneName;
document.querySelectorAll('.zone-btn-compact').forEach(btn => {
if (btn.classList.contains('zone-btn-group')) {
const subs = (btn.dataset.subzones || '').split(',');
btn.classList.toggle('active', subs.includes(zoneName));
} else {
btn.classList.toggle('active', btn.dataset.zone === zoneName);
}
});
document.querySelectorAll('.fp-room').forEach(room => {
if (room.classList.contains('fp-room-group')) {
const subs = (room.dataset.subzones || '').split(',');
room.classList.toggle('active', subs.includes(zoneName));
} else {
room.classList.toggle('active', room.dataset.zone === zoneName);
}
});
updateBedroomDrawerState();
document.getElementById('selected-zone-title').innerHTML =
'<i class="bi bi-ui-checks"></i> تجهیزات انتخابی برای: ' + escapeHtml(zoneTitles[zoneName] || zoneName);
loadZoneIntoInputs(zoneName);
updateCurrentZonePreview();
}
function loadZoneIntoInputs(zoneName) {
const saved = selectedByZone[zoneName] || {};
document.querySelectorAll('.qty-input').forEach(input => {
input.value = saved[input.dataset.productId] || 0;
updateProductCard(input);
});
}
function updateCurrentZonePreview() {
if (!activeZone) return;
const current = {};
document.querySelectorAll('.qty-input').forEach(input => {
const qty = parseInt(input.value, 10) || 0;
if (qty > 0) current[input.dataset.productId] = qty;
});
let previewTotal = 0;
Object.keys(current).forEach(pid => {
const price = Number(productMeta[pid]?.price || 0);
previewTotal += price * current[pid];
});
const title = zoneTitles[activeZone] || activeZone;
document.getElementById('selected-zone-title').innerHTML =
'<i class="bi bi-ui-checks"></i> تجهیزات انتخابی برای: ' + escapeHtml(title) +
' <small style="color:var(--text-muted);font-size:11px;">پیش‌نمایش: ' + formatNumber(previewTotal) + ' تومان</small>';
}
function saveCurrentZone() {
if (!activeZone) { alert('ابتدا یکی از فضاهای ساختمان را انتخاب کنید.'); return; }
const zoneItems = {};
let totalQuantity = 0;
// همهٔ ورودی‌های تعداد را بخوان (ورودی تعداد هر محصول داخل مودال همان محصول است)
document.querySelectorAll('.qty-input').forEach(input => {
const qty = parseInt(input.value, 10) || 0;
if (qty > 0) { zoneItems[input.dataset.productId] = qty; totalQuantity += qty; }
});
if (Object.keys(zoneItems).length === 0) delete selectedByZone[activeZone];
else selectedByZone[activeZone] = zoneItems;
renderSavedSelections();
updateGrandTotal();
updateZoneStatuses();
const btn = document.querySelector('.save-zone-btn');
const oldText = btn.innerHTML;
btn.innerHTML = '<i class="bi bi-check2"></i> ذخیره شد (' + formatNumber(totalQuantity) + ' عدد)';
setTimeout(() => { btn.innerHTML = oldText; }, 1400);
}
function clearCurrentZone() {
if (!activeZone) { alert('ابتدا یکی از فضاهای ساختمان را انتخاب کنید.'); return; }
delete selectedByZone[activeZone];
document.querySelectorAll('.qty-input').forEach(input => {
input.value = 0;
updateProductCard(input);
});
renderSavedSelections();
updateGrandTotal();
updateZoneStatuses();
}
function editZone(zoneName) { setActiveZone(zoneName); }
function renderSavedSelections() {
const container = document.getElementById('saved-selections');
const zones = Object.keys(selectedByZone);
if (zones.length === 0) {
container.innerHTML = '<div class="empty-summary">هنوز تجهیزی برای هیچ فضایی ذخیره نشده است.</div>';
return;
}
let html = '';
zones.forEach(zoneName => {
const items = selectedByZone[zoneName] || {};
const itemIds = Object.keys(items);
if (itemIds.length === 0) return;
let zoneTotal = 0;
html += '<div class="saved-zone"><div class="saved-zone-header">';
html += '<strong><i class="bi bi-geo-alt-fill"></i> ' + escapeHtml(zoneTitles[zoneName] || zoneName) + '</strong>';
html += '<button type="button" class="edit-zone" onclick="editZone(' + JSON.stringify(zoneName) + ')"><i class="bi bi-pencil"></i> ویرایش</button>';
html += '</div>';
itemIds.forEach(pid => {
const qty = Number(items[pid] || 0);
const product = productMeta[pid];
if (!product || qty <= 0) return;
const lineTotal = qty * Number(product.price || 0);
zoneTotal += lineTotal;
html += '<div class="saved-item"><span>' + escapeHtml(product.name) + ' × ' + formatNumber(qty) + '</span>';
html += '<span class="saved-item-price">' + formatNumber(lineTotal) + ' تومان</span></div>';
});
html += '<div class="saved-zone-total">جمع این فضا: ' + formatNumber(zoneTotal) + ' تومان</div></div>';
});
container.innerHTML = html;
}
function updateGrandTotal() {
let total = 0, totalQuantity = 0;
Object.keys(selectedByZone).forEach(zoneName => {
const items = selectedByZone[zoneName] || {};
Object.keys(items).forEach(pid => {
const qty = Number(items[pid] || 0);
const price = Number(productMeta[pid]?.price || 0);
if (qty > 0) { total += qty * price; totalQuantity += qty; }
});
});
document.getElementById('final-total').innerText = formatNumber(total);
document.getElementById('hidden_total_price').value = total;
document.getElementById('total-count').innerText = 'مجموع تجهیزات انتخاب‌شده: ' + formatNumber(totalQuantity) + ' عدد';
}
function updateZoneStatuses() {
document.querySelectorAll('.fp-room').forEach(room => {
const zoneName = room.dataset.zone;
const items = selectedByZone[zoneName] || {};
let count = 0;
Object.keys(items).forEach(pid => { count += Number(items[pid] || 0); });
room.classList.toggle('has-items', count > 0);
const badge = room.querySelector('.fp-badge');
if (badge) {
const textEl = badge.querySelector('[data-badge-text-for]');
if (textEl) {
textEl.textContent = count > 0 ? formatNumber(count) : '0';
}
}
});
document.querySelectorAll('.zone-btn-compact').forEach(btn => {
const zoneName = btn.dataset.zone;
const items = selectedByZone[zoneName] || {};
let count = 0;
Object.keys(items).forEach(pid => { count += Number(items[pid] || 0); });
const countEl = btn.querySelector('.zone-count');
if (countEl) {
countEl.textContent = count > 0 ? formatNumber(count) + ' عدد' : '0';
}
});
document.querySelectorAll('.showcase-cat-btn').forEach(btn => {
const zoneName = btn.dataset.zone;
const items = selectedByZone[zoneName] || {};
let count = 0;
Object.keys(items).forEach(pid => { count += Number(items[pid] || 0); });
const badgeEl = btn.querySelector('.showcase-cat-badge');
if (badgeEl) {
badgeEl.classList.toggle('has-value', count > 0);
badgeEl.textContent = formatNumber(count);
}
});
// مجموع تجهیزات گروه «اتاق خواب» (مستر + کودک + کار) روی نقشه و لیست فضاها
const bedroomTotal = bedroomSubzones.reduce((sum, zoneName) => {
const items = selectedByZone[zoneName] || {};
return sum + Object.keys(items).reduce((s, pid) => s + Number(items[pid] || 0), 0);
}, 0);
const bedroomRoom = document.querySelector('.fp-room-group[data-zone-group="اتاق خواب"]');
if (bedroomRoom) {
bedroomRoom.classList.toggle('has-items', bedroomTotal > 0);
const textEl = bedroomRoom.querySelector('[data-badge-text-for]');
if (textEl) textEl.textContent = bedroomTotal > 0 ? formatNumber(bedroomTotal) : '0';
}
document.querySelectorAll('.zone-btn-group[data-zone-group="اتاق خواب"] .zone-count').forEach(el => {
el.textContent = bedroomTotal > 0 ? formatNumber(bedroomTotal) + ' عدد' : '0';
});
updateBedroomDrawerState();
}
/* ===================== سایر محصولات و راهکارهای هوشمند ===================== */
function openShowcaseModal(catKey) {
const modal = document.getElementById('sc-overlay-' + catKey);
if (!modal) return;
modal.classList.add('active');
document.body.style.overflow = 'hidden';
}
function closeShowcaseModal(catKey) {
const modal = document.getElementById('sc-overlay-' + catKey);
if (!modal) return;
modal.classList.remove('active');
document.body.style.overflow = '';
}
function scChangeQty(catKey, pid, delta) {
const wrap = document.getElementById('sc-modal-' + catKey);
if (!wrap) return;
const valEl = wrap.querySelector('.sc-qty-val[data-pid="' + pid + '"]');
if (!valEl) return;
let val = parseInt(valEl.dataset.qty || '0', 10);
val = Math.max(0, val + delta);
valEl.dataset.qty = val;
valEl.textContent = formatNumber(val);
valEl.closest('.sc-product-card').classList.toggle('has-qty', val > 0);
scUpdateModalFooter(catKey);
}
function scUpdateModalFooter(catKey) {
const wrap = document.getElementById('sc-modal-' + catKey);
if (!wrap) return;
let total = 0, count = 0;
wrap.querySelectorAll('.sc-qty-val').forEach(el => {
const qty = parseInt(el.dataset.qty || '0', 10);
if (qty > 0) {
count += qty;
total += qty * Number((productMeta[el.dataset.pid] || {}).price || 0);
}
});
const totalEl = document.getElementById('sc-total-' + catKey);
if (totalEl) totalEl.textContent = formatNumber(total) + ' تومان' + (count > 0 ? ' (' + formatNumber(count) + ' عدد)' : '');
}
function scOpenAndLoad(catKey, zoneName) {
openShowcaseModal(catKey);
const wrap = document.getElementById('sc-modal-' + catKey);
if (!wrap) return;
const saved = selectedByZone[zoneName] || {};
wrap.querySelectorAll('.sc-qty-val').forEach(el => {
const qty = Number(saved[el.dataset.pid] || 0);
el.dataset.qty = qty;
el.textContent = formatNumber(qty);
el.closest('.sc-product-card').classList.toggle('has-qty', qty > 0);
});
scUpdateModalFooter(catKey);
}
function scConfirmCategory(catKey, zoneName) {
const wrap = document.getElementById('sc-modal-' + catKey);
if (!wrap) return;
const items = {};
let count = 0;
wrap.querySelectorAll('.sc-qty-val').forEach(el => {
const qty = parseInt(el.dataset.qty || '0', 10);
if (qty > 0) { items[el.dataset.pid] = qty; count += qty; }
});
if (Object.keys(items).length === 0) delete selectedByZone[zoneName];
else selectedByZone[zoneName] = items;
renderSavedSelections();
updateGrandTotal();
updateZoneStatuses();
const btn = wrap.parentElement.querySelector('.sc-confirm-btn');
if (btn) {
const oldHtml = btn.innerHTML;
btn.innerHTML = '<i class="bi bi-check2"></i> افزوده شد (' + formatNumber(count) + ' عدد)';
setTimeout(() => { btn.innerHTML = oldHtml; closeShowcaseModal(catKey); }, 1000);
} else {
closeShowcaseModal(catKey);
}
}
const tooltip = document.getElementById('fpTooltip');
const svgContainer = document.querySelector('.floorplan-svg-container');
document.querySelectorAll('.fp-room').forEach(room => {
room.addEventListener('mouseenter', (e) => {
const zoneName = room.dataset.zone;
const title = zoneTitles[zoneName] || zoneName;
const items = selectedByZone[zoneName] || {};
let count = 0;
Object.keys(items).forEach(pid => { count += Number(items[pid] || 0); });
let tooltipText = title;
if (count > 0) {
tooltipText += ' • ' + formatNumber(count) + ' تجهیز ذخیره شده';
} else {
tooltipText += ' • برای انتخاب کلیک کنید';
}
tooltip.textContent = tooltipText;
tooltip.classList.add('visible');
});
room.addEventListener('mousemove', (e) => {
const rect = svgContainer.getBoundingClientRect();
const x = e.clientX - rect.left;
const y = e.clientY - rect.top;
tooltip.style.left = (x - tooltip.offsetWidth / 2) + 'px';
tooltip.style.top = (y - tooltip.offsetHeight - 15) + 'px';
});
room.addEventListener('mouseleave', () => {
tooltip.classList.remove('visible');
});
});
let pendingErrors = [];
function setFieldError(fieldGroupId, message) {
const fg = document.getElementById(fieldGroupId);
if (!fg) return;
fg.classList.add('has-error');
fg.setAttribute('data-error-msg', message);
const input = fg.querySelector('input');
if (input) {
input.style.animation = 'none';
input.offsetHeight;
input.style.animation = '';
}
}
function clearFieldError(fieldGroupId) {
const fg = document.getElementById(fieldGroupId);
if (!fg) return;
fg.classList.remove('has-error');
fg.setAttribute('data-error-msg', '');
}
function clearAllFieldErrors() {
document.querySelectorAll('.form-group.has-error').forEach(fg => {
fg.classList.remove('has-error');
fg.setAttribute('data-error-msg', '');
});
}
function showErrorModal(errors) {
const list = document.getElementById('errorList');
list.innerHTML = '';
errors.forEach(err => {
const li = document.createElement('li');
li.innerHTML = '<i class="bi ' + err.icon + '"></i>' +
'<span><span class="field-name">' + escapeHtml(err.label) + ':</span> ' + escapeHtml(err.message) + '</span>';
list.appendChild(li);
});
pendingErrors = errors.map(e => e.fieldId);
const modal = document.getElementById('errorModal');
modal.classList.add('active');
document.body.style.overflow = 'hidden';
}
function closeErrorModal() {
const modal = document.getElementById('errorModal');
modal.classList.remove('active');
document.body.style.overflow = '';
}
function handleOverlayClick(event) {
if (event.target.id === 'errorModal') closeErrorModal();
}
function goToFirstError() {
closeErrorModal();
if (pendingErrors.length > 0) {
const firstField = document.getElementById(pendingErrors[0]);
if (firstField) {
setTimeout(() => {
firstField.scrollIntoView({ behavior: 'smooth', block: 'center' });
const input = firstField.querySelector('input');
if (input) {
input.focus();
input.style.animation = 'none';
input.offsetHeight;
input.style.animation = '';
}
}, 350);
}
}
}
document.addEventListener('keydown', function(e) {
if (e.key === 'Escape') {
const modal = document.getElementById('errorModal');
if (modal.classList.contains('active')) closeErrorModal();
}
});
function prepareSubmission() {
if (activeZone) {
const current = {};
document.querySelectorAll('.qty-input').forEach(input => {
const qty = parseInt(input.value, 10) || 0;
if (qty > 0) current[input.dataset.productId] = qty;
});
if (Object.keys(current).length > 0) selectedByZone[activeZone] = current;
}
clearAllFieldErrors();
const nameEl = document.getElementById('customer_name');
const phoneEl = document.getElementById('customer_phone');
const nameVal = (nameEl.value || '').trim();
const phoneVal = (phoneEl.value || '').trim();
const errors = [];
let total = 0, hasItem = false;
Object.keys(selectedByZone).forEach(zoneName => {
Object.keys(selectedByZone[zoneName] || {}).forEach(pid => {
const qty = Number(selectedByZone[zoneName][pid] || 0);
const price = Number(productMeta[pid]?.price || 0);
if (qty > 0) { hasItem = true; total += qty * price; }
});
});
if (!hasItem) {
errors.push({ fieldId: null, icon: 'bi-box-seam-fill', label: 'تجهیزات', message: 'حداقل یک تجهیز برای یکی از فضاها انتخاب کنید.' });
}
if (nameVal === '') {
errors.push({ fieldId: 'fg-name', icon: 'bi-person-fill', label: 'نام و نام خانوادگی', message: 'لطفاً نام کامل خود را وارد کنید.' });
setFieldError('fg-name', 'این فیلد الزامی است');
} else if (nameVal.length < 3) {
errors.push({ fieldId: 'fg-name', icon: 'bi-person-fill', label: 'نام و نام خانوادگی', message: 'نام وارد شده بسیار کوتاه است (حداقل ۳ حرف).' });
setFieldError('fg-name', 'نام باید حداقل حرف باشد');
}
if (phoneVal === '') {
errors.push({ fieldId: 'fg-phone', icon: 'bi-telephone-fill', label: 'شماره تماس', message: 'لطفاً شماره تماس معتبر وارد کنید.' });
setFieldError('fg-phone', 'این فیلد الزامی است');
} else if (!/^09\d{9}$/.test(phoneVal)) {
errors.push({ fieldId: 'fg-phone', icon: 'bi-telephone-fill', label: 'شماره تماس', message: 'شماره باید ۱۱ رقم و با ۰۹ شروع شود.' });
setFieldError('fg-phone', 'فرمت شماره معتبر نیست (مثال: 09123456789)');
}
if (errors.length > 0) {
showErrorModal(errors);
return false;
}
if (total <= 0) {
alert('قیمت کل معتبر نیست. لطفاً تجهیزات انتخاب‌شده را بررسی کنید.');
return false;
}
document.getElementById('hidden_total_price').value = total;
const container = document.getElementById('hidden-items-container');
container.innerHTML = '';
Object.keys(selectedByZone).forEach(zoneName => {
const items = selectedByZone[zoneName] || {};
Object.keys(items).forEach(pid => {
const qty = Number(items[pid] || 0);
if (qty <= 0) return;
const input = document.createElement('input');
input.type = 'hidden';
input.name = 'selected_items[' + zoneName + '][' + pid + ']';
input.value = qty;
container.appendChild(input);
});
});
return true;
}
updateGrandTotal();
renderSavedSelections();
updateZoneStatuses();
let selectedDate = null;
let selectedTime = null;
let currentStep = 1;
const timeSlots = <?php echo json_encode($time_slots); ?>;
function openAppointmentModal() {
document.getElementById('appointmentModal').classList.add('active');
document.body.style.overflow = 'hidden';
resetAppointmentForm();
}
function closeAppointmentModal() {
document.getElementById('appointmentModal').classList.remove('active');
document.body.style.overflow = '';
}
function resetAppointmentForm() {
selectedDate = null; selectedTime = null; currentStep = 1;
document.querySelectorAll('.calendar-day').forEach(d => d.classList.remove('selected'));
document.getElementById('nextBtn1').disabled = true;
document.getElementById('nextBtn2').disabled = true;
goToStep(1);
}
function selectDate(element) {
if (element.classList.contains('disabled')) return;
document.querySelectorAll('.calendar-day').forEach(d => d.classList.remove('selected'));
element.classList.add('selected');
selectedDate = element.dataset.date;
document.getElementById('nextBtn1').disabled = false;
}
function goToStep(step) {
currentStep = step;
document.querySelectorAll('.step-content').forEach(s => s.classList.remove('active'));
document.getElementById('step' + step).classList.add('active');
for (let i = 1; i <= 3; i++) {
const indicator = document.getElementById('step' + i + '-indicator');
indicator.classList.remove('active', 'completed');
if (i < step) indicator.classList.add('completed');
else if (i === step) indicator.classList.add('active');
}
if (step === 2) generateTimeSlots();
}
function generateTimeSlots() {
const container = document.getElementById('timeSlotsContainer');
container.innerHTML = '';
timeSlots.forEach(time => {
const slot = document.createElement('div');
slot.className = 'time-slot';
slot.dataset.time = time;
slot.innerHTML = `<div>${time}</div><div class="slot-capacity">ظرفیت موجود</div>`;
slot.onclick = () => selectTime(slot);
container.appendChild(slot);
});
}
function selectTime(element) {
if (element.classList.contains('disabled')) return;
document.querySelectorAll('.time-slot').forEach(s => s.classList.remove('selected'));
element.classList.add('selected');
selectedTime = element.dataset.time;
document.getElementById('nextBtn2').disabled = false;
}
/* ==========================================
   اعتبارسنجی حرفه‌ای فرم رزرو مشاوره
   ========================================== */

let pendingAppointmentErrors = [];


/* نمایش مودال خطای رزرو */
function showAppointmentErrorModal(errors) {

    const list = document.getElementById('appointmentErrorList');

    if (!list) return;

    list.innerHTML = '';

    errors.forEach(function(err) {

        const li = document.createElement('li');

        li.innerHTML =
            '<i class="bi ' + err.icon + '"></i>' +
            '<span>' +
                '<span class="field-name">' +
                    escapeHtml(err.label) +
                ':</span> ' +
                escapeHtml(err.message) +
            '</span>';

        list.appendChild(li);

    });

    pendingAppointmentErrors = errors.map(function(err) {
        return err.fieldId;
    });

    const modal = document.getElementById('appointmentErrorModal');

    if (!modal) return;

    modal.classList.add('active');

    document.body.style.overflow = 'hidden';
}


/* بستن مودال */
function closeAppointmentErrorModal() {

    const modal = document.getElementById('appointmentErrorModal');

    if (!modal) return;

    modal.classList.remove('active');

    /*
     * اگر مودال اصلی رزرو باز است،
     * اسکرول صفحه قفل باقی بماند.
     */
    const appointmentModal =
        document.getElementById('appointmentModal');

    if (
        appointmentModal &&
        appointmentModal.classList.contains('active')
    ) {
        document.body.style.overflow = 'hidden';
    } else {
        document.body.style.overflow = '';
    }
}


/* کلیک روی فضای بیرون مودال */
function handleAppointmentErrorOverlay(event) {

    if (event.target.id === 'appointmentErrorModal') {
        closeAppointmentErrorModal();
    }

}


/* رفتن به اولین فیلد دارای خطا */
function goToFirstAppointmentError() {

    closeAppointmentErrorModal();

    if (pendingAppointmentErrors.length === 0) {
        return;
    }

    const firstField =
        document.getElementById(
            pendingAppointmentErrors[0]
        );

    if (!firstField) {
        return;
    }

    setTimeout(function() {

        /*
         * اگر خطا مربوط به نام یا شماره تماس باشد
         * مستقیماً روی فیلد فوکوس می‌کنیم.
         */
        firstField.scrollIntoView({
            behavior: 'smooth',
            block: 'center'
        });

        firstField.focus();

        /*
         * افکت لرزش حرفه‌ای
         */
        firstField.style.animation = 'none';

        void firstField.offsetHeight;

        firstField.style.animation =
            'appointmentFieldShake .5s cubic-bezier(.36,.07,.19,.97) both';

    }, 350);

}


/* بستن مودال با کلید ESC */
document.addEventListener('keydown', function(e) {

    if (e.key === 'Escape') {

        const modal =
            document.getElementById('appointmentErrorModal');

        if (
            modal &&
            modal.classList.contains('active')
        ) {
            closeAppointmentErrorModal();
        }

    }

});


/* ==========================================
   اعتبارسنجی فرم رزرو
   ========================================== */

document.getElementById('appointmentForm')
.addEventListener('submit', function(e) {

    e.preventDefault();


    /* ثبت تاریخ و ساعت انتخاب‌شده */
    document.getElementById('apt_date').value =
        selectedDate || '';

    document.getElementById('apt_time').value =
        selectedTime || '';


    const name =
        document.getElementById('apt_name')
        .value
        .trim();

    const phone =
        document.getElementById('apt_phone')
        .value
        .trim();


    const errors = [];


    /* بررسی تاریخ */
    if (!selectedDate) {

        errors.push({
            fieldId: 'nextBtn1',
            icon: 'bi-calendar-x-fill',
            label: 'تاریخ مشاوره',
            message: 'لطفاً تاریخ موردنظر خود را انتخاب کنید.'
        });

    }


    /* بررسی ساعت */
    if (!selectedTime) {
        errors.push({
            fieldId: 'nextBtn2',
            icon: 'bi-clock-fill',
            label: 'ساعت مشاوره',
            message: 'لطفاً ساعت موردنظر خود را انتخاب کنید.'
        });

    }


    /* بررسی نام */
    if (name === '') {

        errors.push({
            fieldId: 'apt_name',
            icon: 'bi-person-fill',
            label: 'نام و نام خانوادگی',
            message: 'لطفاً نام و نام خانوادگی خود را وارد کنید.'
        });

    }
    else if (name.length < 3) {

        errors.push({
            fieldId: 'apt_name',
            icon: 'bi-person-fill',
            label: 'نام و نام خانوادگی',
            message: 'نام وارد شده بسیار کوتاه است؛ حداقل ۳ حرف وارد کنید.'
        });

    }


    /* بررسی شماره موبایل */
    if (phone === '') {

        errors.push({
            fieldId: 'apt_phone',
            icon: 'bi-telephone-fill',
            label: 'شماره تماس',
            message: 'لطفاً شماره تماس خود را وارد کنید.'
        });

    }
    else if (!/^09\d{9}$/.test(phone)) {

        errors.push({
            fieldId: 'apt_phone',
            icon: 'bi-telephone-fill',
            label: 'شماره تماس',
            message: 'شماره باید ۱۱ رقم و با ۰۹ شروع شود.'
        });

    }


    /* اگر خطایی وجود دارد */
    if (errors.length > 0) {

        showAppointmentErrorModal(errors);

        return false;
    }


    /*
 * اگر همه چیز صحیح بود،
 * اطلاعات فرم را به سرور ارسال می‌کنیم.
 *
 * چون book_appointment به صورت hidden
 * داخل فرم قرار گرفته، PHP درخواست رزرو
 * را به درستی تشخیص خواهد داد.
 */

HTMLFormElement.prototype.submit.call(this);

});
<?php if (!empty($apt_flash)): ?>
document.addEventListener('DOMContentLoaded', function() {
if (typeof showAppointmentSuccess === 'function') {
showAppointmentSuccess(<?php echo json_encode(['msg' => $apt_flash['msg'] ?? '', 'date' => $apt_flash['date'] ?? '', 'time' => $apt_flash['time'] ?? ''], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>);
}
});
<?php endif; ?>
<?php if (!empty($appointment_error)): ?>

document.addEventListener('DOMContentLoaded', function() {

    /*
     * مودال اصلی رزرو را باز می‌کنیم
     */
    const appointmentModal =
        document.getElementById('appointmentModal');

    if (appointmentModal) {
        appointmentModal.classList.add('active');
    }

    document.body.style.overflow = 'hidden';


    /*
     * خطای PHP را به صورت امن وارد JavaScript می‌کنیم
     */
    const serverErrors = <?php
        echo json_encode(
            strip_tags($appointment_error),
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES
        );
    ?>;


    /*
     * تبدیل خطاهای PHP به آیتم‌های مودال
     */
    const errors = serverErrors
        .split(/\r?\n|<br\s*\/?>/)
        .map(function(error) {
            return error.trim();
        })
        .filter(function(error) {
            return error !== '';
        })
        .map(function(error) {

            return {
                fieldId: 'apt_name',
                icon: 'bi-exclamation-circle-fill',
                label: 'رزرو مشاوره',
                message: error
            };

        });


    if (errors.length > 0) {
        showAppointmentErrorModal(errors);
    }

});

<?php endif; ?>
function createConfetti() {
const colors = ['#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#060606'];
for (let i = 0; i < 50; i++) {
const confetti = document.createElement('div');
confetti.className = 'confetti';
confetti.style.left = Math.random() * 100 + '%';
confetti.style.backgroundColor = colors[Math.floor(Math.random() * colors.length)];
confetti.style.animation = `confettiFall ${2 + Math.random() * 2}s ease-out ${Math.random()}s forwards`;
document.body.appendChild(confetti);
setTimeout(() => confetti.remove(), 4000);
}
}
document.addEventListener('keydown', function(e) {
if (e.key === 'Escape') {
const modal = document.getElementById('appointmentModal');
if (modal.classList.contains('active')) closeAppointmentModal();
}
});
// ========================================
// محاسبه هزینه نصب و راه‌اندازی (۱۰٪)
// ========================================
let installationEnabled = true; // الزامی؛ همیشه فعال
const INSTALLATION_PERCENT = <?php echo json_encode($install_fraction); ?>;
function toggleInstallationFee() {
installationEnabled = true;
updateGrandTotal();
}
// بازنویسی تابع updateGrandTotal برای پشتیبانی از هزینه نصب
const originalUpdateGrandTotal = updateGrandTotal;
updateGrandTotal = function() {
let total = 0, totalQuantity = 0;
Object.keys(selectedByZone).forEach(zoneName => {
const items = selectedByZone[zoneName] || {};
Object.keys(items).forEach(pid => {
const qty = Number(items[pid] || 0);
const price = Number(productMeta[pid]?.price || 0);
if (qty > 0) { total += qty * price; totalQuantity += qty; }
});
});
const finalTotalEl = document.getElementById('final-total');
const totalCountEl = document.getElementById('total-count');
const hiddenTotalEl = document.getElementById('hidden_total_price');
const finalSection = document.getElementById('totalFinalSection');
// نمایش قیمت پایه
finalTotalEl.innerText = formatNumber(total);
totalCountEl.innerText = 'مجموع تجهیزات انتخاب‌شده: ' + formatNumber(totalQuantity) + ' عدد';
const installCardAmount = document.getElementById('installCardAmount');
if (installCardAmount) installCardAmount.textContent = total > 0 ? '+ ' + formatNumber(Math.round(total * INSTALLATION_PERCENT)) + ' تومان' : '';
if (installationEnabled && total > 0) {
// فعال شدن هزینه نصب
finalSection.style.display = 'block';
const installAmount = Math.round(total * INSTALLATION_PERCENT);
const finalPrice = total + installAmount;
document.getElementById('basePriceDisplay').innerText = formatNumber(total) + ' تومان';
document.getElementById('installPriceDisplay').innerText = formatNumber(installAmount) + ' تومان';
document.getElementById('finalPriceDisplay').innerText = formatNumber(finalPrice) + ' تومان';
// ارسال قیمت نهایی (با احتساب نصب) به سرور
hiddenTotalEl.value = finalPrice;
// تغییر رنگ باکس برای نشان دادن فعال بودن
document.querySelector('.total-box').style.borderColor = 'var(--accent-green)';
document.querySelector('.total-box').style.background =
'linear-gradient(145deg, rgba(16, 185, 129, .1) 0%, rgba(245, 158, 11, .05) 100%)';
} else {
// غیرفعال بودن هزینه نصب
finalSection.style.display = 'none';
hiddenTotalEl.value = total;
document.querySelector('.total-box').style.borderColor = 'var(--primary-yellow)';
document.querySelector('.total-box').style.background =
'linear-gradient(145deg, rgba(245, 158, 11, .1) 0%, rgba(245, 158, 11, .05) 100%)';
}
};
</script>
<script>
/* =====================================================
BMS PROFESSIONAL INVOICE GENERATOR
===================================================== */
function generateProfessionalInvoice() {
/* ---------------------------------------------
1. دریافت اطلاعات مشتری
--------------------------------------------- */
const nameElement =
document.getElementById('customer_name');
const phoneElement =
document.getElementById('customer_phone');
const customerName =
nameElement
? nameElement.value.trim()
: '';
const customerPhone =
phoneElement
? phoneElement.value.trim()
: '';
/* ---------------------------------------------
2. بررسی اطلاعات مشتری و تجهیزات (با مودال یکپارچه)
--------------------------------------------- */
clearAllFieldErrors();
const invoiceErrors = [];
let hasProducts = false;
Object.keys(selectedByZone).forEach(function(zoneName) {
const items =
selectedByZone[zoneName] || {};
Object.keys(items).forEach(function(pid) {
if (Number(items[pid]) > 0) {
hasProducts = true;
}
});
});
if (!customerName) {
invoiceErrors.push({ fieldId: 'fg-name', icon: 'bi-person-fill', label: 'نام و نام خانوادگی', message: 'لطفاً نام و نام خانوادگی مشتری را وارد کنید.' });
setFieldError('fg-name', 'این فیلد الزامی است');
}
if (!customerPhone) {
invoiceErrors.push({ fieldId: 'fg-phone', icon: 'bi-telephone-fill', label: 'شماره تماس', message: 'لطفاً شماره تماس مشتری را وارد کنید.' });
setFieldError('fg-phone', 'این فیلد الزامی است');
}
if (!hasProducts) {
invoiceErrors.push({ fieldId: null, icon: 'bi-box-seam-fill', label: 'تجهیزات', message: 'ابتدا حداقل یک تجهیز را برای یکی از فضاهای ساختمان انتخاب کنید.' });
}
if (invoiceErrors.length > 0) {
showErrorModal(invoiceErrors);
return;
}
/* ---------------------------------------------
4. شماره پیش‌فاکتور
--------------------------------------------- */
const invoiceNumber =
'BMS-' +
new Date().getFullYear() +
'-' +
String(Date.now()).slice(-6);
document.getElementById(
'invoiceNumber'
).textContent = invoiceNumber;
/* ---------------------------------------------
5. تاریخ
--------------------------------------------- */
document.getElementById(
'invoiceDate'
).textContent =
new Date().toLocaleDateString('fa-IR');
/* ---------------------------------------------
6. مشخصات مشتری
--------------------------------------------- */
document.getElementById(
'invoiceCustomerName'
).textContent = customerName;
document.getElementById(
'invoiceCustomerPhone'
).textContent = customerPhone;
/* ---------------------------------------------
7. ساخت جدول
--------------------------------------------- */
const tbody =
document.getElementById(
'invoiceItemsBody'
);
tbody.innerHTML = '';
let rowNumber = 1;
let baseTotal = 0;
/* ---------------------------------------------
8. پیمایش فضاها
--------------------------------------------- */
Object.keys(selectedByZone).forEach(function(zoneName) {
const items =
selectedByZone[zoneName] || {};
const productIds =
Object.keys(items);
if (!productIds.length) {
return;
}
/* عنوان فضا */
const zoneRow =
document.createElement('tr');
zoneRow.className =
'zone-row';
const zoneCell =
document.createElement('td');
zoneCell.colSpan = 6;
zoneCell.textContent =
'فضا: ' +
(
zoneTitles[zoneName]
|| zoneName
);
zoneRow.appendChild(zoneCell);
tbody.appendChild(zoneRow);
/* -----------------------------------------
محصولات این فضا
----------------------------------------- */
productIds.forEach(function(pid) {
const qty =
Number(items[pid] || 0);
const product =
productMeta[pid];
if (!product || qty <= 0) {
return;
}
const price =
Number(product.price || 0);
const lineTotal =
qty * price;
baseTotal += lineTotal;
const row =
document.createElement('tr');
const numberCell =
document.createElement('td');
numberCell.textContent =
formatNumber(rowNumber);
const imageCell =
document.createElement('td');
imageCell.className =
'product-image-cell';
if (product.image) {
const img =
document.createElement('img');
img.src = product.image;
img.alt = product.name;
img.onerror = function() {
this.replaceWith(
Object.assign(
document.createElement('div'),
{
className: 'no-image',
innerHTML: '<i class="bi bi-image"></i>'
}
)
);
};
imageCell.appendChild(img);
} else {
const placeholder =
document.createElement('div');
placeholder.className = 'no-image';
placeholder.innerHTML =
'<i class="bi bi-image"></i>';
imageCell.appendChild(placeholder);
}
const nameCell =
document.createElement('td');
nameCell.className =
'product-name';
nameCell.textContent =
product.name;
const quantityCell =
document.createElement('td');
quantityCell.textContent =
formatNumber(qty);
const priceCell =
document.createElement('td');
priceCell.textContent =
formatNumber(price)
+ ' تومان';
const totalCell =
document.createElement('td');
totalCell.textContent =
formatNumber(lineTotal)
+ ' تومان';
row.appendChild(numberCell);
row.appendChild(imageCell);
row.appendChild(nameCell);
row.appendChild(quantityCell);
row.appendChild(priceCell);
row.appendChild(totalCell);
tbody.appendChild(row);
rowNumber++;
});
});
/* ---------------------------------------------
9. محاسبه نصب
--------------------------------------------- */
let installationPrice = 0;
if (
typeof installationEnabled !== 'undefined'
&&
installationEnabled
&&
baseTotal > 0
) {
installationPrice =
Math.round(
baseTotal * 0.10
);
}
/* ---------------------------------------------
10. مبلغ نهایی
--------------------------------------------- */
const finalTotal =
baseTotal +
installationPrice;
/* ---------------------------------------------
11. نمایش مبالغ
--------------------------------------------- */
document.getElementById(
'invoiceBasePrice'
).textContent =
formatNumber(baseTotal)
+ ' تومان';
document.getElementById(
'invoiceInstallPrice'
).textContent =
formatNumber(installationPrice)
+ ' تومان';
document.getElementById(
'invoiceFinalPrice'
).textContent =
formatNumber(finalTotal)
+ ' تومان';
/* ---------------------------------------------
12. نمایش فاکتور
--------------------------------------------- */
const invoice =
document.getElementById(
'professionalInvoice'
);
invoice.style.display =
'block';
/* ---------------------------------------------
13. چاپ
--------------------------------------------- */
setTimeout(function() {
window.print();
}, 300);
}
/* =====================================================
بعد از پایان چاپ
===================================================== */
window.addEventListener(
'afterprint',
function() {
const invoice =
document.getElementById(
'professionalInvoice'
);
if (invoice) {
invoice.style.display = 'none';
}
}
);
</script>
<script>
document.addEventListener('DOMContentLoaded', function() {
const successAlert = document.getElementById('successAlert');
if (successAlert) {
// بعد از ۴ ثانیه پیام شروع به محو شدن می‌کند
setTimeout(function() {
successAlert.style.opacity = '0';
// بعد از اتمام انیمیشن، عنصر از صفحه برداشته می‌شود
setTimeout(function() {
successAlert.style.display = 'none';
}, 500);
}, 4000);
}
});
</script>
<script>
/* ============================================================
   منطق نویگیشن: سایدبار، اسکرول نرم، نوار پایین موبایل
   ============================================================ */
function openSidebar(){
document.getElementById('appSidebar').classList.add('active');
document.getElementById('sidebarOverlay').classList.add('active');
document.body.classList.add('sidebar-open');
}
function closeSidebar(){
document.getElementById('appSidebar').classList.remove('active');
document.getElementById('sidebarOverlay').classList.remove('active');
document.body.classList.remove('sidebar-open');
}
document.addEventListener('keydown', function(e){
if (e.key === 'Escape') closeSidebar();
});

function scrollToSection(id, btn){
if (id === 'top') {
window.scrollTo({ top: 0, behavior: 'smooth' });
} else {
const el = document.getElementById(id);
if (el) {
const topbar = document.getElementById('appTopbar');
const offset = (topbar ? topbar.offsetHeight : 70) + 16;
const top = el.getBoundingClientRect().top + window.pageYOffset - offset;
window.scrollTo({ top: top, behavior: 'smooth' });
}
}
if (btn) {
document.querySelectorAll('.app-bottom-nav-item[data-nav]').forEach(function(b){ b.classList.remove('active'); });
btn.classList.add('active');
}
}

/* اتصال بی‌خطر به تابع موجود updateGrandTotal برای به‌روزرسانی نشان (Badge) نوار پایین،
   بدون دست‌زدن به کد اصلی محاسبه قیمت */
window.addEventListener('load', function(){
if (typeof updateGrandTotal === 'function') {
const _origUpdateGrandTotal = updateGrandTotal;
updateGrandTotal = function(){
_origUpdateGrandTotal();
try{
let qty = 0;
Object.keys(selectedByZone || {}).forEach(function(z){
Object.values(selectedByZone[z] || {}).forEach(function(q){ qty += Number(q || 0); });
});
const badge = document.getElementById('bottomNavBadge');
if (badge) {
badge.style.display = qty > 0 ? 'flex' : 'none';
badge.textContent = qty > 99 ? '۹۹+' : qty;
}
}catch(e){}
};
}
});

/* هایلایت خودکار آیتم فعال در نوار پایین هنگام اسکرول */
(function(){
const sectionIds = ['section-map','section-showcase','section-calculator'];
const navItems = document.querySelectorAll('.app-bottom-nav-item[data-nav]');
if (!navItems.length) return;
window.addEventListener('scroll', function(){
let current = 'top';
sectionIds.forEach(function(id){
const el = document.getElementById(id);
if (el && window.pageYOffset >= el.offsetTop - 160) { current = id; }
});
navItems.forEach(function(it){
it.classList.toggle('active', it.dataset.nav === current);
});
}, { passive: true });
})();
</script>

<style>
/* ===== هزینه نصب و راه‌اندازی (الزامی و ثابت) ===== */
.installation-fee.install-mandatory {
  flex-direction: row;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 14px;
  border: 1px solid rgba(245, 158, 11, .42);
  border-radius: 14px;
  background:
    linear-gradient(135deg, rgba(245, 158, 11, .15) 0%, rgba(16, 185, 129, .07) 100%),
    rgba(0, 0, 0, .35);
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, .05), 0 0 24px rgba(245, 158, 11, .08);
}
.installation-fee.install-mandatory:hover {
  border-color: rgba(245, 158, 11, .42);
  background:
    linear-gradient(135deg, rgba(245, 158, 11, .15) 0%, rgba(16, 185, 129, .07) 100%),
    rgba(0, 0, 0, .35);
}
.install-mandatory .install-info { align-items: center; gap: 12px; min-width: 0; }
.install-mandatory .install-icon {
  flex: 0 0 auto;
  display: flex; align-items: center; justify-content: center;
  width: 42px; height: 42px;
  border-radius: 12px;
  background: linear-gradient(135deg, #f59e0b, #d97706);
  box-shadow: 0 6px 16px rgba(245, 158, 11, .35);
}
.install-mandatory .install-info .install-icon i { font-size: 19px; color: #000; }
.install-mandatory .install-text { display: flex; flex-direction: column; gap: 3px; min-width: 0; }
.install-mandatory .install-title {
  display: flex; align-items: center; flex-wrap: wrap; gap: 6px;
  font-size: 13.5px; font-weight: 700; color: #fff; line-height: 1.5;
}
.install-mandatory .install-percent { margin: 0; font-size: 12px; padding: 2px 8px; }
.install-mandatory .install-sub {
  font-size: 11px; font-weight: 400; line-height: 1.8; color: var(--text-muted);
}
.install-mandatory .install-side {
  flex: 0 0 auto;
  display: flex; flex-direction: column; align-items: flex-end; gap: 6px;
}
.install-mandatory .install-lock {
  display: inline-flex; align-items: center; gap: 5px;
  padding: 4px 10px;
  font-size: 11px; font-weight: 700;
  color: var(--primary-yellow);
  background: rgba(245, 158, 11, .14);
  border: 1px solid rgba(245, 158, 11, .4);
  border-radius: 999px;
  white-space: nowrap;
}
.install-mandatory .install-lock i { font-size: 11px; }
.install-mandatory .install-amount {
  font-size: 12px; font-weight: 700; color: var(--accent-green); white-space: nowrap;
}
.install-mandatory .install-amount:empty { display: none; }
@media (max-width: 600px) {
  .installation-fee.install-mandatory { flex-direction: row; align-items: center; padding: 12px; }
  .install-mandatory .install-info { justify-content: flex-start; font-size: inherit; }
  .install-mandatory .install-icon { width: 38px; height: 38px; }
  .install-mandatory .install-title { font-size: 12.5px; }
  .install-mandatory .install-sub { font-size: 10.5px; }
}
</style>
<!-- ============================================================
     نمایش مدرن محصولات در موبایل: ۳ ردیف افقی که کاربر با انگشت به چپ/راست می‌کشد
     محو شدن لبه‌ها + فقط یک چشمک ملایم روی کارت‌ها هنگام کشیدن (بدون چشمک دائمی)
     (فقط روی موبایل فعال می‌شود؛ دسکتاپ بدون تغییر) — قبل از </body> قرار بده
     ============================================================ -->
<style>
@media (max-width: 768px) {
  .product-buttons-grid.pm-active { display: block; }
  .pm-marquee { display: flex; flex-direction: column; gap: 8px; margin: 0 -8px; }

  .pm-row {
    direction: rtl;
    display: flex;
    overflow-x: auto;
    overflow-y: hidden;
    padding: 8px 14px 8px;
    -webkit-overflow-scrolling: touch;
    overscroll-behavior-x: contain;
    scrollbar-width: none;
    -webkit-mask-image: linear-gradient(to right, transparent 0, #000 16%, #000 84%, transparent 100%);
            mask-image: linear-gradient(to right, transparent 0, #000 16%, #000 84%, transparent 100%);
  }
  .pm-row::-webkit-scrollbar { display: none; }

  .pm-row .product-select-btn {
    flex: 0 0 auto;
    width: 104px;
    margin-inline-end: 10px;
    padding: 12px 6px 11px;
    gap: 7px;
    border-radius: 14px;
  }
  .pm-row .product-select-icon { width: 46px; height: 46px; border-radius: 12px; }
  .pm-row .product-select-name { font-size: 11.5px; min-height: 34px; }
  .pm-row .product-select-qty-badge { top: 6px; left: 6px; }

  /* هالهٔ نور لامپ */
  .pm-row .product-select-btn::after {
    content: '';
    position: absolute;
    inset: 0;
    border-radius: inherit;
    pointer-events: none;
    background: radial-gradient(circle at 50% 32%, rgba(245,158,11,.5), transparent 70%);
    box-shadow: inset 0 0 0 1px rgba(245,158,11,.7);
    opacity: 0;
  }

  /* فقط وقتی کاربر ردیف را می‌کشد: هر کارت همان ردیف یک‌بار چشمک ملایم می‌زند */
  .pm-row.is-scrolling .product-select-btn { animation: pmOnce .6s ease-in-out var(--pd, 0s) 1 both; }
  .pm-row.is-scrolling .product-select-btn::after { animation: pmOnceGlow .6s ease-in-out var(--pd, 0s) 1 both; }

  /* کارت‌های انتخاب‌شده ثابت و روشن */
  .pm-row .product-select-btn.has-quantity { animation: none !important; opacity: 1; }
  .pm-row .product-select-btn.has-quantity::after { animation: none !important; opacity: 0; }
}

@keyframes pmOnce {
  0%, 100% { opacity: 1; }
  40% { opacity: .4; }
}
@keyframes pmOnceGlow {
  0%, 100% { opacity: 0; }
  45% { opacity: .85; }
}

@media (max-width: 768px) and (prefers-reduced-motion: reduce) {
  .pm-row.is-scrolling .product-select-btn, .pm-row.is-scrolling .product-select-btn::after { animation: none !important; }
}
</style>

<script>
(function () {
  var grid = document.querySelector('#products-list .product-buttons-grid');
  if (!grid) return;
  var originals = Array.prototype.slice.call(grid.querySelectorAll('.product-select-btn'));
  if (!originals.length) return;

  var mq = window.matchMedia('(max-width: 768px)');
  var wrap = null;

  function rand(a, b) { return a + Math.random() * (b - a); }

  function build() {
    if (wrap) return;
    var n = originals.length;
    var rows = n > 12 ? 4 : 3;      // ۳ ردیف؛ اگر محصولات زیاد شد ۴ ردیف
    if (n < rows) rows = n;

    wrap = document.createElement('div');
    wrap.className = 'pm-marquee';
    var rowEls = [];
    for (var r = 0; r < rows; r++) {
      var row = document.createElement('div');
      row.className = 'pm-row';
      row.addEventListener('scroll', (function (row) {
        var t = null;
        return function () {
          row.classList.add('is-scrolling');
          clearTimeout(t);
          t = setTimeout(function () { row.classList.remove('is-scrolling'); }, 700);
        };
      })(row), { passive: true });
      wrap.appendChild(row);
      rowEls.push(row);
    }
    originals.forEach(function (b, i) {
      b.style.setProperty('--pd', rand(0, 0.25).toFixed(2) + 's');
      rowEls[i % rows].appendChild(b);
    });
    grid.classList.add('pm-active');
    grid.appendChild(wrap);
  }

  function destroy() {
    if (!wrap) return;
    originals.forEach(function (b) { grid.insertBefore(b, wrap); });
    wrap.remove(); wrap = null;
    grid.classList.remove('pm-active');
  }

  function sync() { if (mq.matches) build(); else destroy(); }

  if (mq.addEventListener) mq.addEventListener('change', sync); else mq.addListener(sync);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', sync); else sync();
})();
</script>

<!-- ============================================================
     پیام زیبا به‌جای alert مرورگر: «لطفاً ابتدا فضای مورد نظر خود را انتخاب کنید»
     - اگر کاربر قبل از انتخاب فضا روی محصول بزند، مودال باز نمی‌شود، پیام نشان داده می‌شود
       و صفحه به نقشه می‌رود و نقشه یک‌بار هایلایت می‌شود
     - alertهای دکمه‌های «ذخیره/پاک کردن این فضا» هم با همین پیام جایگزین شده‌اند
     قبل از </body> قرار بده
     ============================================================ -->
<style>
.zone-toast {
  position: fixed;
  left: 50%;
  bottom: calc(var(--bottomnav-h, 70px) + 28px);
  transform: translate(-50%, 24px);
  z-index: 10001;
  display: flex;
  align-items: center;
  gap: 10px;
  max-width: min(92vw, 420px);
  padding: 13px 18px;
  direction: rtl;
  font-family: 'Vazirmatn', sans-serif;
  font-size: 13.5px;
  font-weight: 600;
  line-height: 1.7;
  color: #fff;
  background: rgba(24, 24, 24, .92);
  -webkit-backdrop-filter: blur(14px);
          backdrop-filter: blur(14px);
  border: 1px solid rgba(245, 158, 11, .55);
  border-radius: 16px;
  box-shadow: 0 14px 36px rgba(0, 0, 0, .55), 0 0 26px rgba(245, 158, 11, .18);
  opacity: 0;
  pointer-events: none;
  transition: opacity .3s ease, transform .4s cubic-bezier(.34, 1.56, .64, 1);
}
.zone-toast.show { opacity: 1; transform: translate(-50%, 0); }
.zone-toast i {
  flex: 0 0 auto;
  display: flex; align-items: center; justify-content: center;
  width: 32px; height: 32px;
  border-radius: 10px;
  font-size: 16px;
  color: #000;
  background: linear-gradient(135deg, #f59e0b, #d97706);
}
@keyframes zoneHintPulse {
  0%, 100% { box-shadow: 0 0 0 0 rgba(245, 158, 11, 0); }
  35%      { box-shadow: 0 0 0 3px rgba(245, 158, 11, .75), 0 0 28px rgba(245, 158, 11, .35); }
}
#section-map.zone-hint { animation: zoneHintPulse 1.6s ease-in-out 1; border-radius: 16px; }
</style>

<script>
(function () {
  var MSG = 'لطفاً ابتدا فضای مورد نظر خود را از نقشه انتخاب کنید';
  var toast = null, timer = null;

  function showZoneToast(msg) {
    if (!toast) {
      toast = document.createElement('div');
      toast.className = 'zone-toast';
      toast.setAttribute('role', 'status');
      toast.setAttribute('aria-live', 'polite');
      toast.innerHTML = '<i class="bi bi-geo-alt-fill"></i><span></span>';
      document.body.appendChild(toast);
    }
    toast.querySelector('span').textContent = msg || MSG;
    void toast.offsetWidth;
    toast.classList.add('show');
    clearTimeout(timer);
    timer = setTimeout(function () { toast.classList.remove('show'); }, 3200);
  }

  function pointToMap() {
    var map = document.getElementById('section-map');
    if (typeof scrollToSection === 'function') { try { scrollToSection('section-map'); } catch (e) {} }
    else if (map) { map.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    if (map) {
      map.classList.remove('zone-hint');
      void map.offsetWidth;
      map.classList.add('zone-hint');
      setTimeout(function () { map.classList.remove('zone-hint'); }, 1800);
    }
  }

  function guard(name, goToMap) {
    var orig = window[name];
    if (typeof orig !== 'function') return;
    window[name] = function () {
      if (!activeZone) {
        showZoneToast();
        if (goToMap) pointToMap();
        return;
      }
      return orig.apply(this, arguments);
    };
  }

  guard('openProductModal', true);   // انتخاب محصول بدون انتخاب فضا
  guard('saveCurrentZone', false);   // جایگزین alert
  guard('clearCurrentZone', false);  // جایگزین alert
})();
</script>

<!-- ============================================================
     دکمهٔ راهنما (علامت سؤال) + پنجرهٔ راهنمای مرحله‌به‌مرحله
     دکمه در نوار بالای صفحه است؛ قبل از </body> قرار بده
     ============================================================ -->
<style>
/* ---------- دکمهٔ علامت سؤال در نوار بالا ---------- */
.topbar-actions { display: flex; align-items: center; gap: 8px; flex: none; }
.help-btn {
  position: relative;
  flex: none;
  width: 40px; height: 40px;
  display: flex; align-items: center; justify-content: center;
  font-size: 20px; line-height: 1;
  color: var(--primary-yellow);
  background: rgba(245, 158, 11, .12);
  border: 1.5px solid rgba(245, 158, 11, .55);
  border-radius: 50%;
  cursor: pointer;
  transition: background .25s, color .25s, transform .25s, box-shadow .25s;
}
.help-btn:hover, .help-btn:focus-visible {
  background: var(--primary-yellow); color: #1a1200;
  transform: translateY(-1px);
  box-shadow: 0 6px 18px rgba(245, 158, 11, .45);
  outline: none;
}
/* حلقهٔ نورانی فقط برای بازدیدکنندهٔ جدید و فقط چند بار */
.help-btn.is-new::after {
  content: '';
  position: absolute; inset: -4px;
  border-radius: 50%;
  border: 2px solid rgba(245, 158, 11, .8);
  opacity: 0;
  animation: helpRing 1.8s ease-out 3;
  pointer-events: none;
}
@keyframes helpRing {
  0%   { transform: scale(.85); opacity: .9; }
  100% { transform: scale(1.5); opacity: 0; }
}

/* ---------- پنجرهٔ راهنما ---------- */
.hg-overlay {
  position: fixed; inset: 0; z-index: 10000;
  display: flex; align-items: flex-end; justify-content: center;
  background: rgba(0, 0, 0, .66);
  -webkit-backdrop-filter: blur(4px); backdrop-filter: blur(4px);
  opacity: 0; visibility: hidden;
  transition: opacity .3s ease, visibility .3s;
  direction: rtl;
  font-family: 'Vazirmatn', sans-serif;
}
.hg-overlay.show { opacity: 1; visibility: visible; }
.hg-sheet {
  position: relative;
  display: flex; flex-direction: column;
  width: 100%; max-width: 560px;
  max-height: 90vh; max-height: 90dvh;
  background: linear-gradient(180deg, #1d1d1d 0%, #141414 100%);
  border: 1px solid rgba(245, 158, 11, .28);
  border-bottom: none;
  border-radius: 24px 24px 0 0;
  box-shadow: 0 -18px 60px rgba(0, 0, 0, .6);
  transform: translateY(40px);
  transition: transform .4s cubic-bezier(.22, 1, .36, 1);
  overflow: hidden;
}
.hg-overlay.show .hg-sheet { transform: translateY(0); }
@media (min-width: 700px) {
  .hg-overlay { align-items: center; }
  .hg-sheet { border-bottom: 1px solid rgba(245, 158, 11, .28); border-radius: 24px; max-height: 86vh; }
}

.hg-head {
  display: flex; align-items: center; gap: 12px;
  padding: 18px 18px 14px;
  border-bottom: 1px solid rgba(255, 255, 255, .07);
  background: linear-gradient(135deg, rgba(245, 158, 11, .14), rgba(245, 158, 11, 0) 70%);
}
.hg-head-icon {
  flex: none;
  width: 44px; height: 44px;
  display: flex; align-items: center; justify-content: center;
  font-size: 22px; color: #1a1200;
  background: linear-gradient(135deg, #f59e0b, #d97706);
  border-radius: 14px;
  box-shadow: 0 6px 18px rgba(245, 158, 11, .4);
}
.hg-head-text { flex: 1; min-width: 0; }
.hg-head-text b { display: block; color: #fff; font-size: 16px; font-weight: 800; line-height: 1.5; }
.hg-head-text span { display: block; color: var(--text-muted); font-size: 12px; line-height: 1.7; }
.hg-close {
  flex: none;
  width: 34px; height: 34px;
  display: flex; align-items: center; justify-content: center;
  font-size: 15px; color: #fff;
  background: rgba(255, 255, 255, .08);
  border: 1px solid rgba(255, 255, 255, .1);
  border-radius: 50%;
  cursor: pointer;
  transition: background .25s;
}
.hg-close:hover { background: rgba(239, 68, 68, .35); }

.hg-body {
  flex: 1;
  overflow-y: auto;
  overscroll-behavior: contain;
  -webkit-overflow-scrolling: touch;
  padding: 18px 16px 8px;
}
.hg-step { display: flex; gap: 12px; padding-bottom: 14px; }
.hg-rail { position: relative; flex: none; width: 34px; display: flex; justify-content: center; }
.hg-num {
  position: relative; z-index: 1;
  width: 34px; height: 34px;
  display: flex; align-items: center; justify-content: center;
  font-size: 14px; font-weight: 800; color: #1a1200;
  background: linear-gradient(135deg, #f59e0b, #d97706);
  border-radius: 50%;
  box-shadow: 0 4px 12px rgba(245, 158, 11, .35);
}
.hg-step:not(:last-child) .hg-rail::after {
  content: '';
  position: absolute; top: 34px; bottom: -14px; width: 2px;
  background: linear-gradient(180deg, rgba(245, 158, 11, .55), rgba(245, 158, 11, .12));
}
.hg-card {
  flex: 1; min-width: 0;
  padding: 12px 14px;
  background: rgba(255, 255, 255, .03);
  border: 1px solid var(--border-color);
  border-radius: 14px;
}
.hg-title {
  display: flex; align-items: center; flex-wrap: wrap; gap: 8px;
  color: #fff; font-size: 13.5px; font-weight: 700; line-height: 1.6;
}
.hg-title i { color: var(--primary-yellow); font-size: 16px; }
.hg-tag {
  font-size: 10px; font-weight: 700;
  padding: 2px 8px; border-radius: 999px;
  color: var(--text-muted);
  background: rgba(255, 255, 255, .07);
}
.hg-tag.must { color: var(--accent-green); background: rgba(16, 185, 129, .14); }
.hg-text { margin: 6px 0 0; color: #c9ced6; font-size: 12.5px; line-height: 2; }
.hg-go {
  display: inline-flex; align-items: center; gap: 4px;
  margin-top: 8px; padding: 5px 12px;
  font-family: inherit; font-size: 11.5px; font-weight: 700;
  color: var(--primary-yellow);
  background: rgba(245, 158, 11, .12);
  border: 1px solid rgba(245, 158, 11, .35);
  border-radius: 999px;
  cursor: pointer;
  transition: background .25s, color .25s;
}
.hg-go:hover { background: var(--primary-yellow); color: #1a1200; }
.hg-go i { font-size: 10px; }

.hg-foot {
  padding: 12px 16px calc(14px + env(safe-area-inset-bottom, 0px));
  border-top: 1px solid rgba(255, 255, 255, .07);
  background: rgba(0, 0, 0, .25);
}
.hg-start {
  width: 100%;
  display: flex; align-items: center; justify-content: center; gap: 8px;
  padding: 13px;
  font-family: inherit; font-size: 14px; font-weight: 800;
  color: #1a1200;
  background: linear-gradient(135deg, #f59e0b, #d97706);
  border: none; border-radius: 14px;
  box-shadow: 0 8px 22px rgba(245, 158, 11, .35);
  cursor: pointer;
  transition: transform .2s, box-shadow .2s;
}
.hg-start:hover { transform: translateY(-1px); box-shadow: 0 10px 26px rgba(245, 158, 11, .5); }

/* ورود نرم مراحل (فقط یک‌بار هنگام باز شدن) */
.hg-overlay.show .hg-step { animation: hgIn .45s ease both; animation-delay: calc(var(--i, 0) * 50ms + 120ms); }
@keyframes hgIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }

/* فاصلهٔ اسکرول به‌خاطر نوار بالا */
#fg-name, .selection-summary, #invoice-form .btn-group { scroll-margin-top: calc(var(--topbar-h, 64px) + 14px); }

@media (prefers-reduced-motion: reduce) {
  .help-btn.is-new::after, .hg-overlay.show .hg-step { animation: none; }
  .hg-sheet, .hg-overlay { transition: none; }
}
</style>

<script>
(function () {
  var KEY = 'bmsGuideSeen';
  var STEPS = [
    { icon: 'bi-map-fill', title: 'انتخاب فضا',
      text: 'در بخش «نقشه تعاملی ساختمان» روی فضای مورد نظر خود (مثلاً پذیرایی یا اتاق خواب) بزنید. وضعیت هر فضا (خالی، انتخاب‌شده، ذخیره‌شده) در راهنمای بالای نقشه مشخص است.',
      go: '#section-map', goText: 'رفتن به نقشه' },
    { icon: 'bi-grid-fill', title: 'انتخاب محصول و تعداد',
      text: 'بعد از انتخاب فضا، از میان محصولات اصلی روی محصول مورد نظر بزنید و تعداد لازم برای همان فضا را با دکمه‌های + و − تعیین کنید. در موبایل، ردیف محصولات را با انگشت به چپ و راست بکشید.',
      go: '#section-calculator', goText: 'رفتن به محصولات' },
    { icon: 'bi-bookmark-check-fill', title: 'ذخیره تجهیزات فضا',
      text: 'دکمهٔ «ذخیره تجهیزات این فضا» را بزنید تا انتخاب شما برای آن فضا ثبت شود. اگر خواستید از اول شروع کنید، «پاک کردن این فضا» را بزنید.' },
    { icon: 'bi-arrow-repeat', title: 'تکرار برای فضاهای دیگر',
      text: 'برای هر فضای دیگری که تجهیزات می‌خواهد، دوباره از نقشه فضا را انتخاب کنید و مراحل ۲ و ۳ را تکرار کنید. هر فضا جداگانه ذخیره می‌شود.',
      go: '#section-map', goText: 'بازگشت به نقشه' },
    { icon: 'bi-bag-heart-fill', title: 'سایر محصولات هوشمند', tag: 'اختیاری',
      text: 'اگر محصول دیگری از مجموعه را هم می‌خواهید، در بخش «سایر محصولات و راهکارهای هوشمند» دسته‌ٔ مورد نظر را باز کنید و به لیست تجهیزات خود اضافه کنید.',
      go: '#section-showcase', goText: 'مشاهده سایر محصولات' },
    { icon: 'bi-list-check', title: 'بررسی لیست و قیمت',
      text: 'در بخش «تجهیزات انتخاب‌شده» لیست هر فضا و قیمت کل برآورد شده را ببینید. هزینهٔ نصب و راه‌اندازی (<?php echo bms_fa($install_percent); ?>٪) الزامی است و به‌صورت خودکار به مبلغ اضافه می‌شود.',
      go: '.selection-summary', goText: 'مشاهده لیست و قیمت', tag: 'نصب الزامی', must: true },
    { icon: 'bi-person-lines-fill', title: 'وارد کردن اطلاعات تماس',
      text: 'نام و نام خانوادگی و شمارهٔ تماس خود را وارد کنید تا پیش‌فاکتور به نام شما صادر شود.',
      go: '#fg-name', goText: 'رفتن به فرم' },
    { icon: 'bi-printer-fill', title: 'ثبت یا چاپ پیش‌فاکتور',
      text: '«ثبت و ارسال پیش‌فاکتور» اطلاعات شما را برای ما می‌فرستد و «چاپ پیش‌فاکتور (PDF)» یک نسخهٔ آمادهٔ چاپ و ذخیره برایتان می‌سازد.',
      go: '#invoice-form .btn-group', goText: 'رفتن به دکمه‌ها' },
    { icon: 'bi-calendar2-check-fill', title: 'رزرو مشاوره رایگان',
      text: 'برای هماهنگی و دریافت مشاورهٔ رایگان، از دکمهٔ «رزرو مشاوره» در بالا یا پایین صفحه روز و ساعت دلخواه را انتخاب کنید.',
      action: 'appointment', goText: 'رزرو مشاوره' }
  ];

  var overlay = null, lastFocus = null;

  function seen() { try { return localStorage.getItem(KEY) === '1'; } catch (e) { return true; } }
  function markSeen() {
    try { localStorage.setItem(KEY, '1'); } catch (e) {}
    var b = document.getElementById('helpBtn');
    if (b) b.classList.remove('is-new');
  }
  function fa(n) { return Number(n).toLocaleString('fa-IR'); }

  function build() {
    overlay = document.createElement('div');
    overlay.className = 'hg-overlay';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-labelledby', 'hgTitle');

    var html = '<div class="hg-sheet">' +
      '<div class="hg-head">' +
        '<div class="hg-head-icon"><i class="bi bi-compass-fill"></i></div>' +
        '<div class="hg-head-text"><b id="hgTitle">راهنمای استفاده از سامانه</b>' +
        '<span>در ' + fa(STEPS.length) + ' قدم ساده، پیش‌فاکتور خود را دریافت کنید</span></div>' +
        '<button type="button" class="hg-close" aria-label="بستن راهنما"><i class="bi bi-x-lg"></i></button>' +
      '</div><div class="hg-body">';
    STEPS.forEach(function (s, i) {
      html += '<div class="hg-step" style="--i:' + i + '">' +
        '<div class="hg-rail"><span class="hg-num">' + fa(i + 1) + '</span></div>' +
        '<div class="hg-card"><div class="hg-title"><i class="bi ' + s.icon + '"></i><span>' + s.title + '</span>' +
        (s.tag ? '<span class="hg-tag' + (s.must ? ' must' : '') + '">' + s.tag + '</span>' : '') + '</div>' +
        '<p class="hg-text">' + s.text + '</p>' +
        ((s.go || s.action) ? '<button type="button" class="hg-go" data-i="' + i + '">' + s.goText + ' <i class="bi bi-chevron-left"></i></button>' : '') +
        '</div></div>';
    });
    html += '</div><div class="hg-foot"><button type="button" class="hg-start">' +
      '<i class="bi bi-rocket-takeoff-fill"></i> متوجه شدم، شروع می‌کنم</button></div></div>';
    overlay.innerHTML = html;
    document.body.appendChild(overlay);

    overlay.addEventListener('click', function (e) {
      if (e.target === overlay) return closeGuide();
      var go = e.target.closest ? e.target.closest('.hg-go') : null;
      if (go) return run(STEPS[+go.getAttribute('data-i')]);
      if (e.target.closest('.hg-close')) return closeGuide();
      if (e.target.closest('.hg-start')) return run({ go: '#section-map' });
    });
  }

  function scrollTo(sel) {
    var m = sel.match(/^#(section-[\w-]+)$/);
    if (m && typeof scrollToSection === 'function') { try { scrollToSection(m[1]); return; } catch (e) {} }
    var el = document.querySelector(sel);
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  function run(step) {
    closeGuide(true);
    setTimeout(function () {
      if (step.action === 'appointment' && typeof openAppointmentModal === 'function') openAppointmentModal();
      else if (step.go) scrollTo(step.go);
    }, 280);
  }

  function openGuide() {
    if (!overlay) build();
    lastFocus = document.activeElement;
    if (typeof closeSidebar === 'function') { try { closeSidebar(); } catch (e) {} }
    overlay.querySelector('.hg-body').scrollTop = 0;
    document.body.style.overflow = 'hidden';
    void overlay.offsetWidth;
    overlay.classList.add('show');
    markSeen();
    var c = overlay.querySelector('.hg-close');
    if (c) setTimeout(function () { c.focus({ preventScroll: true }); }, 350);
  }
  function closeGuide(keepScroll) {
    if (!overlay || !overlay.classList.contains('show')) return;
    overlay.classList.remove('show');
    document.body.style.overflow = '';
    if (lastFocus && lastFocus.focus && keepScroll !== true) { try { lastFocus.focus({ preventScroll: true }); } catch (e) {} }
  }

  window.openHelpGuide = openGuide;
  window.closeHelpGuide = closeGuide;

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeGuide();
  });

  function initBtn() {
    var b = document.getElementById('helpBtn');
    if (!seen()) {
      if (b) b.classList.add('is-new');

      // نمایش خودکار راهنما برای بازدیدکنندهٔ بار اول؛
      // با باز شدن راهنما، وضعیت در localStorage ذخیره می‌شود.
      window.setTimeout(function () {
        // اگر یک مودال مهم دیگر از قبل باز است، مزاحم کاربر نشو.
        var appointmentModal = document.getElementById('appointmentModal');
        var appointmentErrorModal = document.getElementById('appointmentErrorModal');
        var anotherModalOpen =
          (appointmentModal && appointmentModal.classList.contains('active')) ||
          (appointmentErrorModal && appointmentErrorModal.classList.contains('active'));

        if (!anotherModalOpen && typeof openGuide === 'function') {
          openGuide();
        }
      }, 650);
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initBtn); else initBtn();
})();
</script>

<!-- ============================================================
     پیام موفقیت پس از ثبت رزرو مشاوره (مودال رزرو بسته می‌شود)
     قبل از </body> قرار بده
     ============================================================ -->
<style>
@media (max-width: 400px) { .app-topbar > .app-topbar-brand { display: none; } }

.as-overlay {
  position: fixed; inset: 0; z-index: 10002;
  display: flex; align-items: center; justify-content: center;
  padding: 20px;
  background: rgba(0, 0, 0, .68);
  -webkit-backdrop-filter: blur(5px); backdrop-filter: blur(5px);
  opacity: 0; visibility: hidden;
  transition: opacity .3s ease, visibility .3s;
  direction: rtl;
  font-family: 'Vazirmatn', sans-serif;
}
.as-overlay.show { opacity: 1; visibility: visible; }
.as-card {
  position: relative; overflow: hidden;
  width: 100%; max-width: 360px;
  padding: 30px 22px 22px;
  text-align: center;
  background: linear-gradient(180deg, #1f1f1f, #151515);
  border: 1px solid rgba(16, 185, 129, .4);
  border-radius: 22px;
  box-shadow: 0 24px 60px rgba(0, 0, 0, .6), 0 0 40px rgba(16, 185, 129, .12);
  transform: scale(.92) translateY(14px);
  transition: transform .45s cubic-bezier(.34, 1.56, .64, 1);
}
.as-overlay.show .as-card { transform: scale(1) translateY(0); }
.as-check {
  width: 74px; height: 74px; margin: 0 auto 16px;
  display: flex; align-items: center; justify-content: center;
  border-radius: 50%;
  background: linear-gradient(135deg, #10b981, #059669);
  box-shadow: 0 10px 28px rgba(16, 185, 129, .45);
}
.as-check svg { width: 38px; height: 38px; }
.as-check path {
  fill: none; stroke: #fff; stroke-width: 3.2; stroke-linecap: round; stroke-linejoin: round;
  stroke-dasharray: 40; stroke-dashoffset: 40;
}
.as-overlay.show .as-check path { animation: asDraw .55s ease .25s forwards; }
@keyframes asDraw { to { stroke-dashoffset: 0; } }
.as-title { margin: 0 0 8px; color: #fff; font-size: 18px; font-weight: 800; }
.as-text { margin: 0; color: #c9ced6; font-size: 13px; line-height: 2; }
.as-chips { display: flex; justify-content: center; flex-wrap: wrap; gap: 8px; margin: 16px 0 4px; }
.as-chip {
  display: inline-flex; align-items: center; gap: 6px;
  padding: 7px 12px;
  font-size: 12px; font-weight: 700; color: #fff;
  background: rgba(255, 255, 255, .05);
  border: 1px solid var(--border-color);
  border-radius: 999px;
}
.as-chip i { color: var(--accent-green); }
.as-btn {
  margin-top: 16px; width: 100%;
  padding: 12px;
  font-family: inherit; font-size: 14px; font-weight: 800; color: #fff;
  background: linear-gradient(135deg, #10b981, #059669);
  border: none; border-radius: 13px; cursor: pointer;
  box-shadow: 0 8px 22px rgba(16, 185, 129, .35);
}
.as-bar {
  position: absolute; bottom: 0; right: 0; height: 3px; width: 100%;
  background: rgba(16, 185, 129, .8);
  transform-origin: right; transform: scaleX(1);
}
.as-overlay.show .as-bar { animation: asBar 8s linear forwards; }
@keyframes asBar { to { transform: scaleX(0); } }
@media (prefers-reduced-motion: reduce) {
  .as-card, .as-overlay { transition: none; }
  .as-overlay.show .as-check path { animation: none; stroke-dashoffset: 0; }
  .as-overlay.show .as-bar { animation: none; display: none; }
}
</style>

<script>
(function () {
  var overlay = null, timer = null;

  function fa(s) { return String(s).replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; }); }
  function niceDate(d) {
    try {
      var dt = new Date(d + 'T00:00:00');
      if (isNaN(dt)) return fa(d);
      return dt.toLocaleDateString('fa-IR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
    } catch (e) { return fa(d); }
  }
  function esc(t) { var x = document.createElement('div'); x.textContent = t == null ? '' : t; return x.innerHTML; }

  function close() {
    clearTimeout(timer);
    if (!overlay) return;
    overlay.classList.remove('show');
    document.body.style.overflow = '';
  }

  window.showAppointmentSuccess = function (info) {
    info = info || {};
    // مطمئن می‌شویم مودال رزرو بسته است
    if (typeof closeAppointmentModal === 'function') { try { closeAppointmentModal(); } catch (e) {} }
    var am = document.getElementById('appointmentModal');
    if (am) am.classList.remove('active');

    if (overlay) overlay.remove();
    overlay = document.createElement('div');
    overlay.className = 'as-overlay';
    overlay.setAttribute('role', 'alertdialog');
    overlay.setAttribute('aria-modal', 'true');
    var chips = '';
    if (info.date) chips += '<span class="as-chip"><i class="bi bi-calendar-event-fill"></i>' + esc(niceDate(info.date)) + '</span>';
    if (info.time) chips += '<span class="as-chip"><i class="bi bi-clock-fill"></i>ساعت ' + esc(fa(info.time)) + '</span>';
    overlay.innerHTML =
      '<div class="as-card">' +
        '<div class="as-check"><svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div>' +
        '<h3 class="as-title">رزرو شما با موفقیت ثبت شد</h3>' +
        '<p class="as-text">' + esc(info.msg || 'همکاران ما به‌زودی با شما تماس خواهند گرفت.') + '</p>' +
        (chips ? '<div class="as-chips">' + chips + '</div>' : '') +
        '<button type="button" class="as-btn">متشکرم</button>' +
        '<span class="as-bar"></span>' +
      '</div>';
    document.body.appendChild(overlay);
    overlay.addEventListener('click', function (e) {
      if (e.target === overlay || (e.target.closest && e.target.closest('.as-btn'))) close();
    });
    document.body.style.overflow = 'hidden';
    void overlay.offsetWidth;
    overlay.classList.add('show');
    timer = setTimeout(close, 8000);
    if (typeof createConfetti === 'function') { try { createConfetti(); } catch (e) {} }
  };

  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
</script>

<style>
/* ===== لوگوی شرکت (EVAN) ===== */
.app-topbar-logo {
  width: 42px; height: 42px;
  flex: none;
  border-radius: 50%;
  background: #121212 url("data:image/webp;base64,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") center / cover no-repeat;
  box-shadow: 0 0 0 3px #1a1a1a, 0 0 0 4px rgba(255, 255, 255, .12), 0 6px 16px rgba(0, 0, 0, .55);
}
.app-sidebar-head .app-topbar-logo { width: 52px; height: 52px; }
.app-topbar-logo i { display: none; }
/* موبایل: لوگو از وسط هدر حذف می‌شود و فقط در فهرست (منوی کشویی) می‌ماند */
@media (max-width: 768px) {
  .app-topbar .app-topbar-logo { display: none; }
}
</style>

<style>
/* ===== مودال محصول: نمایش کامل تصویر (بدون برش) و اسم خوانا ===== */
.pd-modal-overlay .pd-modal-box { max-width: 400px; max-height: 92vh; max-height: 92dvh; overflow-y: auto; }
.pd-modal-overlay .pd-modal-box .product-card { flex-direction: column; align-items: stretch; gap: 0; }

.pd-modal-overlay .pd-modal-box .product-image-wrapper {
  width: 100% !important;
  height: auto !important;
  aspect-ratio: 1 / 1;
  max-height: 40vh;
  max-height: 40dvh;
  margin: 0 0 14px !important;
  padding: 12px !important;
  background: radial-gradient(circle at 50% 38%, #2b2b2b 0%, #161616 78%) !important;
  border: 1px solid rgba(245, 158, 11, .28) !important;
  border-radius: 16px !important;
  box-shadow: inset 0 0 30px rgba(0, 0, 0, .45);
}
.pd-modal-overlay .pd-modal-box .product-image-wrapper img {
  width: 100% !important;
  height: 100% !important;
  object-fit: contain !important;       /* کل محصول دیده می‌شود، هیچ بخشی بریده نمی‌شود */
  object-position: center !important;
  transform: none !important;
  filter: drop-shadow(0 8px 14px rgba(0, 0, 0, .55));
}
.pd-modal-overlay .pd-modal-box .product-card:hover .product-image-wrapper img { transform: none !important; }

.pd-modal-overlay .pd-modal-box .product-info { flex: none; text-align: center; }
.pd-modal-overlay .pd-modal-box .product-name {
  color: #fff !important;               /* قبلاً تقریباً مشکی بود و روی زمینهٔ تیره دیده نمی‌شد */
  font-size: 15.5px;
  font-weight: 700;
  line-height: 1.9;
  text-align: center;
  margin-bottom: 6px;
}
</style>

<!-- ============================================================
     دکمهٔ «ثبت در لیست» داخل مودال محصول + بازخورد موفقیت
     قبل از </body> قرار بده
     ============================================================ -->
<style>
/* ---------- بلوک تأیید داخل مودال ---------- */
.pd-confirm { position: sticky; bottom: 0; margin-top: 14px; padding-top: 4px; }
.pd-total {
  display: flex; align-items: center; justify-content: space-between; gap: 10px;
  margin-bottom: 10px; padding: 0 4px;
  font-size: 12.5px; color: var(--text-muted);
  max-height: 0; opacity: 0; overflow: hidden;
  transition: max-height .3s ease, opacity .3s ease, margin .3s ease;
}
.pd-total.show { max-height: 40px; opacity: 1; }
.pd-total b { color: var(--accent-green); font-size: 14px; font-weight: 800; }

.pd-confirm-btn {
  position: relative; overflow: hidden;
  width: 100%; min-height: 54px;
  display: flex; align-items: center; justify-content: center; gap: 10px;
  padding: 10px 16px;
  font-family: inherit; font-size: 15px; font-weight: 800;
  border: none; border-radius: 16px; cursor: pointer;
  transition: transform .15s ease, box-shadow .3s ease, background .3s ease, color .3s ease;
  -webkit-tap-highlight-color: transparent;
}
.pd-confirm-btn:active { transform: scale(.97); }
.pd-confirm-btn .pd-ic {
  flex: none; width: 30px; height: 30px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center; font-size: 17px;
}
/* حالت خالی: هنوز تعدادی انتخاب نشده */
.pd-confirm-btn[data-state="empty"] {
  color: var(--text-muted);
  background: rgba(255, 255, 255, .04);
  border: 1.5px dashed rgba(255, 255, 255, .22);
  font-weight: 600; font-size: 13.5px;
}
.pd-confirm-btn[data-state="empty"] .pd-ic { background: rgba(255, 255, 255, .08); color: var(--text-muted); }
/* حالت آماده: قابل ثبت */
.pd-confirm-btn[data-state="ready"] {
  color: #1a1200;
  background: linear-gradient(135deg, #fbbf24 0%, #f59e0b 55%, #d97706 100%);
  box-shadow: 0 10px 26px rgba(245, 158, 11, .38), inset 0 1px 0 rgba(255, 255, 255, .35);
}
.pd-confirm-btn[data-state="ready"] .pd-ic { background: rgba(26, 18, 0, .14); }
.pd-confirm-btn[data-state="ready"]:hover { box-shadow: 0 12px 30px rgba(245, 158, 11, .52), inset 0 1px 0 rgba(255, 255, 255, .35); }
/* حالت ثبت‌شده */
.pd-confirm-btn[data-state="done"] {
  color: #fff;
  background: linear-gradient(135deg, #34d399, #10b981 55%, #059669);
  box-shadow: 0 10px 26px rgba(16, 185, 129, .42);
  pointer-events: none;
}
.pd-confirm-btn[data-state="done"] .pd-ic { background: rgba(255, 255, 255, .22); animation: pdPop .4s cubic-bezier(.34, 1.56, .64, 1); }
@keyframes pdPop { from { transform: scale(.3); opacity: 0; } to { transform: scale(1); opacity: 1; } }

.pd-nudge { animation: pdNudge .45s ease; }
@keyframes pdNudge { 0%, 100% { transform: translateX(0); } 25% { transform: translateX(-6px); } 75% { transform: translateX(6px); } }

/* ---------- پیام بازخورد پس از ثبت ---------- */
.pd-toast {
  position: fixed; left: 50%;
  bottom: calc(var(--bottomnav-h, 70px) + 26px);
  transform: translate(-50%, 24px);
  z-index: 10001;
  width: calc(100% - 28px); max-width: 420px;
  display: flex; align-items: center; gap: 12px;
  padding: 12px 14px; direction: rtl;
  font-family: 'Vazirmatn', sans-serif;
  background: rgba(22, 22, 22, .95);
  -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px);
  border: 1px solid rgba(16, 185, 129, .5);
  border-radius: 16px;
  box-shadow: 0 14px 36px rgba(0, 0, 0, .55), 0 0 26px rgba(16, 185, 129, .15);
  opacity: 0; pointer-events: none;
  transition: opacity .3s ease, transform .4s cubic-bezier(.34, 1.56, .64, 1);
}
.pd-toast.show { opacity: 1; transform: translate(-50%, 0); pointer-events: auto; }
.pd-toast .pd-toast-ic {
  flex: none; width: 34px; height: 34px; border-radius: 11px;
  display: flex; align-items: center; justify-content: center;
  font-size: 18px; color: #fff;
  background: linear-gradient(135deg, #10b981, #059669);
}
.pd-toast .pd-toast-body { flex: 1; min-width: 0; }
.pd-toast .pd-toast-body b { display: block; color: #fff; font-size: 12.5px; font-weight: 700; line-height: 1.7; }
.pd-toast .pd-toast-body span { display: block; color: var(--text-muted); font-size: 11px; line-height: 1.7; }
.pd-toast .pd-toast-act {
  flex: none; padding: 7px 12px;
  font-family: inherit; font-size: 11.5px; font-weight: 800;
  color: #1a1200; background: linear-gradient(135deg, #f59e0b, #d97706);
  border: none; border-radius: 10px; cursor: pointer;
}

/* هایلایت یک‌باره دکمهٔ ذخیره فضا */
.save-zone-btn.pd-pulse { animation: pdSavePulse 1.2s ease-in-out 2; }
@keyframes pdSavePulse {
  0%, 100% { box-shadow: 0 0 0 0 rgba(245, 158, 11, 0); }
  50% { box-shadow: 0 0 0 4px rgba(245, 158, 11, .7), 0 0 26px rgba(245, 158, 11, .4); }
}
@media (prefers-reduced-motion: reduce) {
  .pd-nudge, .pd-confirm-btn[data-state="done"] .pd-ic, .save-zone-btn.pd-pulse { animation: none; }
  .pd-toast, .pd-total { transition: none; }
}
</style>

<script>
(function () {
  var toast = null, toastTimer = null;

  function fa(n) { return (typeof formatNumber === 'function') ? formatNumber(n) : Number(n).toLocaleString('fa-IR'); }
  function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : t; return d.innerHTML; }

  function zoneLabel() {
    try {
      if (typeof zoneTitles !== 'undefined' && zoneTitles && zoneTitles[activeZone]) return zoneTitles[activeZone];
    } catch (e) {}
    try { return activeZone || ''; } catch (e) { return ''; }
  }

  function showToast(name, qty) {
    if (!toast) {
      toast = document.createElement('div');
      toast.className = 'pd-toast';
      toast.setAttribute('role', 'status');
      toast.setAttribute('aria-live', 'polite');
      document.body.appendChild(toast);
      toast.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('.pd-toast-act')) {
          hideToast();
          if (typeof saveCurrentZone === 'function') saveCurrentZone();
        }
      });
    }
    var z = zoneLabel();
    toast.innerHTML =
      '<div class="pd-toast-ic"><i class="bi bi-check2-circle"></i></div>' +
      '<div class="pd-toast-body"><b>' + fa(qty) + ' عدد «' + esc(name) + '»' + (z ? ' برای «' + esc(z) + '»' : '') + ' ثبت شد</b>' +
      '<span>محصول به‌صورت خودکار برای این فضا ذخیره شد</span></div>' +
      '<button type="button" class="pd-toast-act">ذخیره فضا</button>';
    void toast.offsetWidth;
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(hideToast, 6000);
  }
  function hideToast() { if (toast) toast.classList.remove('show'); }

  function pulseSave() {
    var b = document.querySelector('.save-zone-btn');
    if (!b) return;
    b.classList.remove('pd-pulse'); void b.offsetWidth; b.classList.add('pd-pulse');
    setTimeout(function () { b.classList.remove('pd-pulse'); }, 2600);
  }

  function setup(modal) {
    var card = modal.querySelector('.product-card');
    var input = modal.querySelector('.qty-input');
    var control = modal.querySelector('.quantity-control');
    if (!card || !input || !control || modal.querySelector('.pd-confirm')) return;
    var id = (modal.id || '').replace('product-modal-', '');
    var price = parseFloat(input.getAttribute('data-price')) || 0;
    var nameEl = card.querySelector('.product-name');
    var name = nameEl ? nameEl.textContent.trim() : '';

    var box = document.createElement('div');
    box.className = 'pd-confirm';
    box.innerHTML =
      '<div class="pd-total" aria-live="polite"><span>جمع این محصول</span><b></b></div>' +
      '<button type="button" class="pd-confirm-btn" data-state="empty"><span class="pd-ic"><i class="bi"></i></span><span class="pd-label"></span></button>';
    control.parentNode.insertBefore(box, control.nextSibling);

    var total = box.querySelector('.pd-total');
    var totalVal = total.querySelector('b');
    var btn = box.querySelector('.pd-confirm-btn');
    var ic = btn.querySelector('i');
    var label = btn.querySelector('.pd-label');
    var busy = false;

    function refresh() {
      if (busy) return;
      var q = parseInt(input.value) || 0;
      if (q > 0) {
        btn.setAttribute('data-state', 'ready');
        ic.className = 'bi bi-bag-check-fill';
        label.textContent = 'ثبت در لیست  ·  ' + fa(q) + ' عدد';
        totalVal.textContent = fa(Math.round(q * price)) + ' تومان';
        total.classList.add('show');
      } else {
        btn.setAttribute('data-state', 'empty');
        ic.className = 'bi bi-plus-lg';
        label.textContent = 'تعداد مورد نیاز را مشخص کنید';
        total.classList.remove('show');
      }
    }
    modal._pdRefresh = refresh;

    input.addEventListener('input', refresh);
    input.addEventListener('change', refresh);

    btn.addEventListener('click', function () {
      var q = parseInt(input.value) || 0;
      if (q <= 0) {
        control.classList.remove('pd-nudge'); void control.offsetWidth; control.classList.add('pd-nudge');
        return;
      }
      // تعداد انتخاب‌شده در مودال را به ورودی اصلی همان محصول منتقل کن.
      var mainInput = Array.prototype.find.call(
        document.querySelectorAll('.qty-input'),
        function (el) {
          return !el.closest('.pd-modal-overlay') &&
                 String(el.getAttribute('data-product-id')) === String(id);
        }
      );
      if (mainInput) {
        mainInput.value = q;
        if (typeof updateProductCard === 'function') updateProductCard(mainInput);
        if (typeof updateCurrentZonePreview === 'function') updateCurrentZonePreview();
      }

      // ثبت خودکار تجهیزات فضای جاری؛ دکمهٔ «ذخیره تجهیزات این فضا» همچنان باقی می‌ماند.
      if (typeof saveCurrentZone === 'function') saveCurrentZone();

      busy = true;
      btn.setAttribute('data-state', 'done');
      ic.className = 'bi bi-check-lg';
      label.textContent = 'ثبت و ذخیره شد';
      setTimeout(function () {
        if (typeof closeProductModal === 'function') closeProductModal(id);
        busy = false;
        refresh();
        showToast(name, q);
        pulseSave();
      }, 650);
    });

    refresh();
  }

  function init() {
    document.querySelectorAll('.pd-modal-overlay').forEach(setup);

    // به‌روزرسانی هنگام تغییر تعداد با دکمه‌های + و −
    var origChange = window.changeQty;
    if (typeof origChange === 'function') {
      window.changeQty = function (btn) {
        var r = origChange.apply(this, arguments);
        var m = btn && btn.closest ? btn.closest('.pd-modal-overlay') : null;
        if (m && m._pdRefresh) m._pdRefresh();
        return r;
      };
    }
    // همگام‌سازی هنگام باز شدن مودال (مثلاً پس از تغییر فضا یا پاک‌کردن)
    var origOpen = window.openProductModal;
    if (typeof origOpen === 'function') {
      window.openProductModal = function (id) {
        var res = origOpen.apply(this, arguments);
        var m = document.getElementById('product-modal-' + id);
        if (m && m._pdRefresh) m._pdRefresh();
        return res;
      };
    }
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
</script>

<!-- ============================================================
     مدیریت پیش‌فاکتور: مودال تمام‌صفحه (موبایل) / پنجرهٔ بزرگ (دسکتاپ)
     نمایش و ویرایش پیش‌نویس، قیمت‌ها، اطلاعات مشتری، ارسال/چاپ، پیش‌فاکتورهای ارسال‌شده و رزروها
     قبل از </body> قرار بده
     ============================================================ -->
<style>
/* ---------- دکمه‌ها در نوار بالا و منو ---------- */
.inv-btn {
  position: relative; flex: none;
  display: flex; align-items: center; gap: 8px;
  height: 40px; padding: 0 14px;
  font-family: inherit; font-size: 12.5px; font-weight: 700; color: #fff;
  background: rgba(255, 255, 255, .06);
  border: 1px solid var(--border-color); border-radius: 999px;
  cursor: pointer;
  transition: border-color .25s, background .25s, transform .2s;
}
.inv-btn i { color: var(--primary-yellow); font-size: 16px; }
.inv-btn:hover { border-color: rgba(245, 158, 11, .6); background: rgba(245, 158, 11, .1); transform: translateY(-1px); }
.inv-count, .sb-badge {
  min-width: 20px; height: 20px; padding: 0 6px;
  display: inline-flex; align-items: center; justify-content: center;
  font-size: 11px; font-weight: 800; line-height: 1; color: #1a1200;
  background: linear-gradient(135deg, #fbbf24, #d97706); border-radius: 999px;
}
.inv-count[hidden], .sb-badge[hidden] { display: none; }
.sb-badge { margin-inline-start: auto; }
@media (max-width: 768px) { .inv-btn { display: none; } }

/* ---------- پنجره ---------- */
.im-overlay {
  position: fixed; inset: 0; z-index: 10000;
  display: flex; align-items: center; justify-content: center;
  background: rgba(0, 0, 0, .7);
  -webkit-backdrop-filter: blur(5px); backdrop-filter: blur(5px);
  opacity: 0; visibility: hidden;
  transition: opacity .25s ease, visibility .25s;
  direction: rtl; font-family: 'Vazirmatn', sans-serif;
}
.im-overlay.show { opacity: 1; visibility: visible; }
.im-sheet {
  position: relative; display: flex; flex-direction: column;
  width: min(1020px, 96vw); height: min(90vh, 880px);
  background: linear-gradient(180deg, #1c1c1c 0%, #131313 100%);
  border: 1px solid rgba(245, 158, 11, .28); border-radius: 24px;
  box-shadow: 0 30px 80px rgba(0, 0, 0, .65);
  overflow: hidden;
  transform: translateY(24px) scale(.98);
  transition: transform .4s cubic-bezier(.22, 1, .36, 1);
}
.im-overlay.show .im-sheet { transform: none; }
@media (max-width: 768px) {
  .im-sheet { width: 100%; height: 100%; height: 100dvh; border-radius: 0; border: none; transform: translateY(40px); }
}

.im-head {
  display: flex; align-items: center; gap: 12px;
  padding: calc(14px + env(safe-area-inset-top, 0px)) 16px 12px;
  background: linear-gradient(135deg, rgba(245, 158, 11, .14), rgba(245, 158, 11, 0) 70%);
}
.im-head-ic {
  flex: none; width: 44px; height: 44px; border-radius: 14px;
  display: flex; align-items: center; justify-content: center;
  font-size: 22px; color: #1a1200;
  background: linear-gradient(135deg, #f59e0b, #d97706);
  box-shadow: 0 6px 18px rgba(245, 158, 11, .4);
}
.im-head-tx { flex: 1; min-width: 0; }
.im-head-tx b { display: block; color: #fff; font-size: 16.5px; font-weight: 800; line-height: 1.5; }
.im-head-tx span { display: block; color: var(--text-muted); font-size: 12px; line-height: 1.6; }
.im-close {
  flex: none; width: 38px; height: 38px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  font-size: 15px; color: #fff; cursor: pointer;
  background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .1);
  transition: background .2s;
}
.im-close:hover { background: rgba(239, 68, 68, .35); }

.im-tabs { display: flex; gap: 6px; padding: 0 12px 10px; border-bottom: 1px solid rgba(255, 255, 255, .07); }
.im-tab {
  flex: 1; min-width: 0;
  display: flex; align-items: center; justify-content: center; gap: 6px;
  padding: 10px 6px;
  font-family: inherit; font-size: 12px; font-weight: 700; color: var(--text-muted);
  background: rgba(255, 255, 255, .03); border: 1px solid transparent; border-radius: 12px;
  cursor: pointer; white-space: nowrap;
  transition: background .2s, color .2s, border-color .2s;
}
.im-tab i { font-size: 15px; }
.im-tab em {
  font-style: normal; min-width: 18px; height: 18px; padding: 0 5px;
  display: inline-flex; align-items: center; justify-content: center;
  font-size: 10.5px; font-weight: 800; color: #1a1200; background: var(--primary-yellow); border-radius: 999px;
}
.im-tab em:empty { display: none; }
.im-tab.active { color: #fff; background: rgba(245, 158, 11, .14); border-color: rgba(245, 158, 11, .5); }
.im-tab.active i { color: var(--primary-yellow); }
@media (max-width: 400px) { .im-tab span { font-size: 11px; } .im-tab i { display: none; } }

.im-body { flex: 1; overflow-y: auto; overscroll-behavior: contain; -webkit-overflow-scrolling: touch; padding: 14px 14px 18px; }
.im-panel[hidden] { display: none; }

/* ---------- کارت فضا و اقلام ---------- */
.im-zone {
  margin-bottom: 12px;
  background: rgba(255, 255, 255, .03);
  border: 1px solid var(--border-color); border-radius: 18px; overflow: hidden;
}
.im-zone-head {
  display: flex; align-items: center; gap: 10px; padding: 11px 12px;
  background: linear-gradient(135deg, rgba(245, 158, 11, .1), rgba(245, 158, 11, 0));
  border-bottom: 1px solid rgba(255, 255, 255, .06);
}
.im-zone-ic {
  flex: none; width: 34px; height: 34px; border-radius: 11px;
  display: flex; align-items: center; justify-content: center;
  color: var(--primary-yellow); font-size: 16px; background: rgba(245, 158, 11, .14);
}
.im-zone-tt { flex: 1; min-width: 0; }
.im-zone-tt b { display: block; color: #fff; font-size: 13.5px; font-weight: 700; line-height: 1.6; }
.im-zone-tt span { display: block; color: var(--text-muted); font-size: 11px; line-height: 1.6; }
.im-zone-act { display: flex; align-items: center; gap: 6px; flex: none; }
.im-chip {
  display: inline-flex; align-items: center; gap: 5px; padding: 6px 11px;
  font-family: inherit; font-size: 11.5px; font-weight: 700; color: var(--primary-yellow);
  background: rgba(245, 158, 11, .12); border: 1px solid rgba(245, 158, 11, .35); border-radius: 999px; cursor: pointer;
  transition: background .2s, color .2s;
}
.im-chip:hover { background: var(--primary-yellow); color: #1a1200; }
.im-icon-btn {
  width: 32px; height: 32px; border-radius: 10px; flex: none;
  display: inline-flex; align-items: center; justify-content: center;
  font-size: 14px; color: var(--text-muted); cursor: pointer;
  background: rgba(255, 255, 255, .05); border: 1px solid rgba(255, 255, 255, .08);
  transition: background .2s, color .2s;
}
.im-icon-btn.danger:hover { color: #fff; background: rgba(239, 68, 68, .55); }

.im-item { display: flex; align-items: center; gap: 10px; padding: 10px 12px; flex-wrap: wrap; }
.im-item + .im-item { border-top: 1px solid rgba(255, 255, 255, .05); }
.im-thumb {
  flex: none; width: 54px; height: 54px; padding: 4px; border-radius: 12px;
  display: flex; align-items: center; justify-content: center;
  background: radial-gradient(circle at 50% 40%, #2b2b2b, #161616);
  border: 1px solid rgba(255, 255, 255, .08); color: var(--text-muted); font-size: 22px;
}
.im-thumb img { width: 100%; height: 100%; object-fit: contain; }
.im-item-info { flex: 1; min-width: 120px; }
.im-item-info b { display: block; color: #fff; font-size: 12.5px; font-weight: 600; line-height: 1.7; }
.im-item-info span { display: block; color: var(--text-muted); font-size: 11px; }
.im-item-end { display: flex; align-items: center; gap: 10px; margin-inline-start: auto; }
.im-step {
  display: inline-flex; align-items: center;
  background: rgba(0, 0, 0, .35); border: 1px solid var(--border-color); border-radius: 12px; overflow: hidden;
}
.im-step button {
  width: 34px; height: 34px; display: flex; align-items: center; justify-content: center;
  font-size: 15px; color: var(--primary-yellow); background: transparent; border: none; cursor: pointer;
  transition: background .2s;
}
.im-step button:hover { background: rgba(245, 158, 11, .16); }
.im-step button.rm { color: #f87171; }
.im-step button.rm:hover { background: rgba(239, 68, 68, .18); }
.im-step output { min-width: 30px; text-align: center; color: #fff; font-size: 13.5px; font-weight: 800; }
.im-line { min-width: 92px; text-align: left; color: var(--accent-green); font-size: 12.5px; font-weight: 800; white-space: nowrap; }

/* ---------- خلاصهٔ مبلغ ---------- */
.im-card { padding: 14px; margin-bottom: 12px; background: rgba(255, 255, 255, .03); border: 1px solid var(--border-color); border-radius: 18px; }
.im-card h4 { margin: 0 0 12px; display: flex; align-items: center; gap: 8px; color: #fff; font-size: 13.5px; font-weight: 800; }
.im-card h4 i { color: var(--primary-yellow); }
.im-sum-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 6px 0; color: #c9ced6; font-size: 12.5px; }
.im-sum-row b { color: #fff; font-weight: 700; white-space: nowrap; }
.im-sum-row.inst i { color: var(--primary-yellow); margin-inline-end: 4px; }
.im-sum-row.inst em {
  font-style: normal; margin-inline-start: 6px; padding: 2px 8px; border-radius: 999px;
  font-size: 10px; font-weight: 700; color: var(--accent-green); background: rgba(16, 185, 129, .14);
}
.im-sum-sep { height: 1px; margin: 6px 0; background: linear-gradient(90deg, transparent, rgba(255, 255, 255, .18), transparent); }
.im-sum-row.final { font-size: 14px; color: #fff; font-weight: 800; }
.im-sum-row.final b { color: var(--accent-green); font-size: 16px; font-weight: 800; }

/* ---------- فرم مشتری ---------- */
.im-field { margin-bottom: 12px; }
.im-field label { display: block; margin-bottom: 6px; color: #c9ced6; font-size: 12px; font-weight: 600; }
.im-field input {
  width: 100%; padding: 12px 14px;
  font-family: inherit; font-size: 14px; color: #fff;
  background: rgba(0, 0, 0, .35); border: 1.5px solid var(--border-color); border-radius: 12px; outline: none;
  transition: border-color .2s, box-shadow .2s;
}
.im-field input:focus { border-color: var(--primary-yellow); box-shadow: 0 0 0 3px rgba(245, 158, 11, .18); }
.im-field.err input { border-color: #ef4444; box-shadow: 0 0 0 3px rgba(239, 68, 68, .15); }
.im-field small { display: none; margin-top: 5px; color: #f87171; font-size: 11.5px; }
.im-field.err small { display: block; }
.im-note { display: flex; align-items: center; gap: 6px; margin: 2px 0 0; color: var(--text-muted); font-size: 11px; line-height: 1.8; }
.im-note i { color: var(--accent-green); }

.im-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.im-btn {
  flex: 1 1 140px; display: flex; align-items: center; justify-content: center; gap: 7px;
  padding: 12px 10px; font-family: inherit; font-size: 12.5px; font-weight: 700; color: #fff;
  background: rgba(255, 255, 255, .06); border: 1px solid var(--border-color); border-radius: 13px; cursor: pointer;
  transition: border-color .2s, background .2s;
}
.im-btn:hover { border-color: rgba(245, 158, 11, .55); background: rgba(245, 158, 11, .1); }
.im-btn.danger { color: #f87171; }
.im-btn.danger:hover { border-color: rgba(239, 68, 68, .6); background: rgba(239, 68, 68, .12); }

.im-submit {
  width: 100%; min-height: 54px; display: flex; align-items: center; justify-content: center; gap: 10px;
  padding: 10px 16px; font-family: inherit; font-size: 14.5px; font-weight: 800; color: #1a1200;
  background: linear-gradient(135deg, #fbbf24 0%, #f59e0b 55%, #d97706 100%);
  border: none; border-radius: 16px; cursor: pointer;
  box-shadow: 0 10px 26px rgba(245, 158, 11, .38), inset 0 1px 0 rgba(255, 255, 255, .35);
  transition: transform .15s, box-shadow .25s;
}
.im-submit:hover { box-shadow: 0 12px 30px rgba(245, 158, 11, .52), inset 0 1px 0 rgba(255, 255, 255, .35); }
.im-submit:active { transform: scale(.98); }
.im-submit small { font-size: 12px; font-weight: 700; opacity: .85; }
.im-submit.loading { pointer-events: none; opacity: .85; }
.im-submit.loading i { animation: imSpin .8s linear infinite; }
@keyframes imSpin { to { transform: rotate(360deg); } }

.im-foot { padding: 10px 14px calc(12px + env(safe-area-inset-bottom, 0px)); border-top: 1px solid rgba(255, 255, 255, .07); background: rgba(0, 0, 0, .3); }
.im-sheet[data-tab="sent"] .im-foot, .im-sheet[data-tab="apt"] .im-foot, .im-sheet.is-empty .im-foot { display: none; }
.im-side-submit { display: none; margin-bottom: 12px; }

/* ---------- خالی ---------- */
.im-empty { text-align: center; padding: 40px 16px 24px; }
.im-empty .im-empty-ic {
  width: 84px; height: 84px; margin: 0 auto 16px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center; font-size: 36px; color: var(--primary-yellow);
  background: rgba(245, 158, 11, .1); border: 1.5px dashed rgba(245, 158, 11, .45);
}
.im-empty h4 { margin: 0 0 6px; color: #fff; font-size: 15px; font-weight: 800; }
.im-empty p { margin: 0 auto 18px; max-width: 320px; color: var(--text-muted); font-size: 12.5px; line-height: 2; }
.im-empty .im-submit { width: auto; display: inline-flex; min-height: 48px; padding: 10px 22px; }

/* ---------- لیست ارسال‌شده‌ها و رزروها ---------- */
.im-rec-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 10px; }
.im-rec-head b { color: #fff; font-size: 13.5px; font-weight: 800; }
.im-status {
  display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 999px;
  font-size: 10.5px; font-weight: 700; color: var(--accent-green); background: rgba(16, 185, 129, .14);
}
.im-meta { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px; }
.im-meta span {
  display: inline-flex; align-items: center; gap: 6px; padding: 6px 11px;
  font-size: 11.5px; font-weight: 600; color: #fff;
  background: rgba(255, 255, 255, .05); border: 1px solid var(--border-color); border-radius: 999px;
}
.im-meta i { color: var(--primary-yellow); }
.im-rec-price { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; color: #c9ced6; font-size: 12.5px; }
.im-rec-price b { color: var(--accent-green); font-size: 15px; font-weight: 800; }
a.im-btn { text-decoration: none; }
.im-hint { margin: 4px 0 12px; padding: 12px 14px; color: #c9ced6; font-size: 12px; line-height: 2; background: rgba(245, 158, 11, .07); border: 1px solid rgba(245, 158, 11, .25); border-radius: 14px; }
.im-hint i { color: var(--primary-yellow); margin-inline-end: 6px; }

/* ---------- پیام داخل پنجره (قابل بازگردانی) ---------- */
.im-toast {
  position: absolute; left: 50%; bottom: calc(86px + env(safe-area-inset-bottom, 0px));
  transform: translate(-50%, 20px); z-index: 5;
  width: calc(100% - 28px); max-width: 420px;
  display: flex; align-items: center; gap: 10px; padding: 11px 14px;
  color: #fff; font-size: 12.5px; font-weight: 600;
  background: rgba(32, 32, 32, .96); border: 1px solid rgba(245, 158, 11, .5); border-radius: 14px;
  box-shadow: 0 12px 30px rgba(0, 0, 0, .55);
  opacity: 0; pointer-events: none;
  transition: opacity .25s, transform .35s cubic-bezier(.34, 1.56, .64, 1);
}
.im-toast.show { opacity: 1; pointer-events: auto; transform: translate(-50%, 0); }
.im-toast span { flex: 1; line-height: 1.7; }
.im-toast button {
  flex: none; padding: 6px 12px; font-family: inherit; font-size: 11.5px; font-weight: 800; color: #1a1200;
  background: linear-gradient(135deg, #f59e0b, #d97706); border: none; border-radius: 9px; cursor: pointer;
}
.im-sheet.is-empty .im-toast, .im-sheet[data-tab="sent"] .im-toast, .im-sheet[data-tab="apt"] .im-toast { bottom: 24px; }

/* ---------- دسکتاپ: دو ستونه ---------- */
@media (min-width: 992px) {
  .im-panel[data-panel="draft"] .im-draft-grid { display: grid; grid-template-columns: 1.55fr 1fr; gap: 16px; align-items: start; }
  .im-side { position: sticky; top: 0; }
  .im-side-submit { display: flex; }
  .im-foot { display: none !important; }
  .im-toast { bottom: 24px !important; }
}

/* ---------- اعلان صفحه (بازیابی پیش‌نویس) ---------- */
.im-pagetoast {
  position: fixed; left: 50%; bottom: calc(var(--bottomnav-h, 70px) + 26px);
  transform: translate(-50%, 24px); z-index: 9990;
  width: calc(100% - 28px); max-width: 420px;
  display: flex; align-items: center; gap: 10px; padding: 11px 14px; direction: rtl;
  font-family: 'Vazirmatn', sans-serif; font-size: 12.5px; font-weight: 600; color: #fff;
  background: rgba(24, 24, 24, .95); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px);
  border: 1px solid rgba(245, 158, 11, .5); border-radius: 16px;
  box-shadow: 0 14px 36px rgba(0, 0, 0, .55);
  opacity: 0; pointer-events: none;
  transition: opacity .3s, transform .4s cubic-bezier(.34, 1.56, .64, 1);
}
.im-pagetoast.show { opacity: 1; pointer-events: auto; transform: translate(-50%, 0); }
.im-pagetoast i.ic { color: var(--primary-yellow); font-size: 18px; }
.im-pagetoast span { flex: 1; line-height: 1.7; }
.im-pagetoast button {
  flex: none; padding: 6px 12px; font-family: inherit; font-size: 11.5px; font-weight: 800; color: #1a1200;
  background: linear-gradient(135deg, #f59e0b, #d97706); border: none; border-radius: 9px; cursor: pointer;
}
@media (prefers-reduced-motion: reduce) {
  .im-overlay, .im-sheet, .im-toast, .im-pagetoast { transition: none; }
  .im-submit.loading i { animation: none; }
}
</style>

<script>
(function () {
  'use strict';
  var KEY = 'bmsDraftV1';
  var INST = (typeof INSTALLATION_PERCENT !== 'undefined') ? INSTALLATION_PERCENT : 0.1;
  var overlay = null, sheet = null, body = null, tab = 'draft', zoneList = [];
  var toastTimer = null, lastSnap = null, persistTimer = null;

  /* ---------- ابزارها ---------- */
  function fmt(n) { return (typeof formatNumber === 'function') ? formatNumber(n) : Number(n || 0).toLocaleString('fa-IR'); }
  function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : t; return d.innerHTML; }
  function norm(v) {
    return String(v || '').replace(/[۰-۹]/g, function (d) { return d.charCodeAt(0) - 1776; })
                          .replace(/[٠-٩]/g, function (d) { return d.charCodeAt(0) - 1632; });
  }
  function $(id) { return document.getElementById(id); }
  function zoneTitle(z) { return (typeof zoneTitles !== 'undefined' && zoneTitles[z]) || z; }
  function zonesWithItems() {
    return Object.keys(selectedByZone).filter(function (z) {
      var it = selectedByZone[z] || {};
      return Object.keys(it).some(function (p) { return Number(it[p]) > 0 && productMeta[p]; });
    });
  }
  function totals() {
    var base = 0, count = 0, zs = zonesWithItems();
    zs.forEach(function (z) {
      var it = selectedByZone[z];
      Object.keys(it).forEach(function (p) {
        var q = Number(it[p] || 0), m = productMeta[p];
        if (q > 0 && m) { base += q * Number(m.price || 0); count += q; }
      });
    });
    var inst = Math.round(base * INST);
    return { base: base, inst: inst, final: base + inst, count: count, zones: zs.length };
  }
  function faDate(d, opts) { try { return d.toLocaleDateString('fa-IR', opts); } catch (e) { return ''; } }
  function parseDT(str) {
    var m = String(str || '').match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
    return m ? new Date(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0)) : null;
  }
  function faDigits(s) { return String(s).replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; }); }

  /* ---------- نشان‌ها (تعداد) ---------- */
  function badges() {
    var c = totals().count;
    ['sidebarInvBadge', 'invTopCount'].forEach(function (id) {
      var el = $(id); if (!el) return;
      el.textContent = c > 99 ? '۹۹+' : fmt(c);
      el.hidden = !(c > 0);
    });
  }

  /* ---------- ذخیرهٔ خودکار پیش‌نویس ---------- */
  function persist() {
    clearTimeout(persistTimer);
    persistTimer = setTimeout(function () {
      try {
        var n = $('customer_name'), p = $('customer_phone');
        var d = { z: selectedByZone, n: n ? n.value : '', p: p ? p.value : '', t: Date.now() };
        if (!zonesWithItems().length && !d.n && !d.p) { localStorage.removeItem(KEY); return; }
        localStorage.setItem(KEY, JSON.stringify(d));
      } catch (e) {}
    }, 250);
  }
  var restored = false;
  function restore() {
    try {
      if (typeof invoiceJustSaved !== 'undefined' && invoiceJustSaved) { localStorage.removeItem(KEY); return; }
      var raw = localStorage.getItem(KEY); if (!raw) return;
      var d = JSON.parse(raw); if (!d || !d.z || zonesWithItems().length) return;
      var n = 0;
      Object.keys(d.z).forEach(function (z) {
        var items = {};
        Object.keys(d.z[z] || {}).forEach(function (p) {
          var q = parseInt(d.z[z][p], 10);
          if (q > 0 && productMeta[p]) { items[p] = q; n += q; }
        });
        if (Object.keys(items).length) selectedByZone[z] = items;
      });
      if (!n) return;
      if ($('customer_name') && d.n && !$('customer_name').value) $('customer_name').value = d.n;
      if ($('customer_phone') && d.p && !$('customer_phone').value) $('customer_phone').value = d.p;
      restored = true;
      renderSavedSelections(); updateGrandTotal(); updateZoneStatuses();
      pageToast('پیش‌نویس قبلی شما بازیابی شد (' + fmt(n) + ' تجهیز)');
    } catch (e) {}
  }

  /* ---------- اعلان کوتاه صفحه ---------- */
  function pageToast(msg) {
    var t = document.createElement('div');
    t.className = 'im-pagetoast';
    t.innerHTML = '<i class="bi bi-arrow-counterclockwise ic"></i><span>' + esc(msg) + '</span><button type="button">مشاهده</button>';
    document.body.appendChild(t);
    t.querySelector('button').onclick = function () { t.classList.remove('show'); openInvoiceManager('draft'); };
    setTimeout(function () { t.classList.add('show'); }, 700);
    setTimeout(function () { t.classList.remove('show'); setTimeout(function () { t.remove(); }, 500); }, 7500);
  }

  /* ---------- ساخت پنجره ---------- */
  function build() {
    overlay = document.createElement('div');
    overlay.className = 'im-overlay';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-labelledby', 'imTitle');
    overlay.innerHTML =
      '<div class="im-sheet" data-tab="draft">' +
        '<div class="im-head">' +
          '<div class="im-head-ic"><i class="bi bi-receipt-cutoff"></i></div>' +
          '<div class="im-head-tx"><b id="imTitle">مدیریت پیش‌فاکتور</b><span id="imSub"></span></div>' +
          '<button type="button" class="im-close" data-act="close" aria-label="بستن"><i class="bi bi-x-lg"></i></button>' +
        '</div>' +
        '<div class="im-tabs" role="tablist">' +
          '<button type="button" class="im-tab active" data-tab="draft"><i class="bi bi-pencil-square"></i><span>پیش‌نویس من</span><em id="imTabDraft"></em></button>' +
          '<button type="button" class="im-tab" data-tab="sent"><i class="bi bi-send-check-fill"></i><span>ارسال‌شده‌ها</span><em id="imTabSent"></em></button>' +
          '<button type="button" class="im-tab" data-tab="apt"><i class="bi bi-calendar2-check-fill"></i><span>رزرو مشاوره</span><em id="imTabApt"></em></button>' +
        '</div>' +
        '<div class="im-body" id="imBody">' +
          '<div class="im-panel" data-panel="draft">' +
            '<div class="im-empty" id="imEmpty">' +
              '<div class="im-empty-ic"><i class="bi bi-receipt"></i></div>' +
              '<h4>پیش‌فاکتور شما هنوز خالی است</h4>' +
              '<p>ابتدا از نقشه یک فضا را انتخاب کنید، تجهیزات آن را مشخص کنید و ذخیره کنید؛ اینجا همه‌چیز را می‌بینید و می‌توانید ویرایش کنید.</p>' +
              '<button type="button" class="im-submit" data-act="start"><i class="bi bi-map-fill"></i> شروع انتخاب فضا</button>' +
            '</div>' +
            '<div class="im-draft-grid" id="imDraftFull">' +
              '<div id="imZones"></div>' +
              '<div class="im-side">' +
                '<button type="button" class="im-submit im-side-submit" data-act="submit"><i class="bi bi-send-check-fill"></i> ثبت و ارسال پیش‌فاکتور</button>' +
                '<div class="im-card" id="imSum"></div>' +
                '<div class="im-card">' +
                  '<h4><i class="bi bi-person-lines-fill"></i> اطلاعات مشتری</h4>' +
                  '<div class="im-field" id="imFName"><label for="imName">نام و نام خانوادگی</label><input type="text" id="imName" autocomplete="name" placeholder="مثلاً علی رضایی"><small>نام را کامل وارد کنید (حداقل ۳ حرف).</small></div>' +
                  '<div class="im-field" id="imFPhone"><label for="imPhone">شماره تماس</label><input type="tel" id="imPhone" inputmode="numeric" maxlength="11" autocomplete="tel" placeholder="09123456789" dir="ltr" style="text-align:right"><small>شماره باید ۱۱ رقم و با ۰۹ شروع شود.</small></div>' +
                  '<p class="im-note"><i class="bi bi-cloud-check-fill"></i> پیش‌نویس شما به‌صورت خودکار در همین مرورگر ذخیره می‌شود.</p>' +
                '</div>' +
                '<div class="im-actions">' +
                  '<button type="button" class="im-btn" data-act="print"><i class="bi bi-printer-fill"></i> چاپ / PDF</button>' +
                  '<button type="button" class="im-btn" data-act="addmore"><i class="bi bi-plus-circle-fill"></i> افزودن فضای دیگر</button>' +
                  '<button type="button" class="im-btn danger" data-act="clearall"><i class="bi bi-trash3-fill"></i> پاک کردن همه</button>' +
                '</div>' +
              '</div>' +
            '</div>' +
          '</div>' +
          '<div class="im-panel" data-panel="sent" hidden></div>' +
          '<div class="im-panel" data-panel="apt" hidden></div>' +
        '</div>' +
        '<div class="im-foot"><button type="button" class="im-submit" data-act="submit"><i class="bi bi-send-check-fill"></i> <span>ثبت و ارسال پیش‌فاکتور</span> <small id="imFootPrice"></small></button></div>' +
        '<div class="im-toast" id="imToast" role="status"></div>' +
      '</div>';
    document.body.appendChild(overlay);
    sheet = overlay.querySelector('.im-sheet');
    body = $('imBody');

    overlay.addEventListener('click', onClick);
    $('imName').addEventListener('input', function () {
      var m = $('customer_name'); if (m) m.value = this.value;
      $('imFName').classList.remove('err'); persist();
    });
    $('imPhone').addEventListener('input', function () {
      var v = norm(this.value).replace(/\D/g, '').slice(0, 11);
      if (this.value !== v) this.value = v;
      var m = $('customer_phone'); if (m) m.value = v;
      $('imFPhone').classList.remove('err'); persist();
    });
  }

  /* ---------- نمایش ---------- */
  function renderDraft() {
    var t = totals();
    zoneList = zonesWithItems();
    var empty = !zoneList.length;
    sheet.classList.toggle('is-empty', empty);
    $('imEmpty').style.display = empty ? '' : 'none';
    $('imDraftFull').style.display = empty ? 'none' : '';

    var html = '';
    zoneList.forEach(function (z, zi) {
      var it = selectedByZone[z], zc = 0, zt = 0, rows = '';
      Object.keys(it).forEach(function (p) {
        var q = Number(it[p] || 0), m = productMeta[p]; if (q <= 0 || !m) return;
        var price = Number(m.price || 0); zc += q; zt += q * price;
        rows +=
          '<div class="im-item" data-z="' + zi + '" data-p="' + esc(p) + '">' +
            '<div class="im-thumb">' + (m.image ? '<img src="' + esc(m.image) + '" alt="" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement(\'i\'),{className:\'bi bi-cpu-fill\'}))">' : '<i class="bi bi-cpu-fill"></i>') + '</div>' +
            '<div class="im-item-info"><b>' + esc(m.name) + '</b><span>هر عدد: ' + fmt(price) + ' تومان</span></div>' +
            '<div class="im-item-end">' +
              '<div class="im-step">' +
                '<button type="button" data-act="inc" aria-label="افزودن یک عدد"><i class="bi bi-plus-lg"></i></button>' +
                '<output>' + fmt(q) + '</output>' +
                '<button type="button" data-act="dec" class="' + (q <= 1 ? 'rm' : '') + '" aria-label="' + (q <= 1 ? 'حذف' : 'کم کردن') + '"><i class="bi ' + (q <= 1 ? 'bi-trash3-fill' : 'bi-dash-lg') + '"></i></button>' +
              '</div>' +
              '<div class="im-line">' + fmt(q * price) + ' تومان</div>' +
            '</div>' +
          '</div>';
      });
      html +=
        '<section class="im-zone" data-z="' + zi + '">' +
          '<header class="im-zone-head">' +
            '<div class="im-zone-ic"><i class="bi bi-geo-alt-fill"></i></div>' +
            '<div class="im-zone-tt"><b>' + esc(zoneTitle(z)) + '</b><span>' + fmt(zc) + ' تجهیز · جمع ' + fmt(zt) + ' تومان</span></div>' +
            '<div class="im-zone-act">' +
              '<button type="button" class="im-chip" data-act="editzone"><i class="bi bi-pencil-fill"></i> ویرایش</button>' +
              '<button type="button" class="im-icon-btn danger" data-act="delzone" aria-label="حذف این فضا"><i class="bi bi-trash3-fill"></i></button>' +
            '</div>' +
          '</header>' + rows +
        '</section>';
    });
    $('imZones').innerHTML = html;

    $('imSum').innerHTML =
      '<h4><i class="bi bi-calculator-fill"></i> خلاصهٔ مبلغ</h4>' +
      '<div class="im-sum-row"><span>قیمت تجهیزات (' + fmt(t.count) + ' عدد در ' + fmt(t.zones) + ' فضا)</span><b>' + fmt(t.base) + ' تومان</b></div>' +
      '<div class="im-sum-row inst"><span><i class="bi bi-tools"></i>هزینه نصب و راه‌اندازی (' + fmt(INST * 100) + '٪)<em>الزامی</em></span><b>+ ' + fmt(t.inst) + ' تومان</b></div>' +
      '<div class="im-sum-sep"></div>' +
      '<div class="im-sum-row final"><span>قیمت نهایی</span><b>' + fmt(t.final) + ' تومان</b></div>';
    $('imFootPrice').textContent = empty ? '' : '· ' + fmt(t.final) + ' تومان';

    // مقدار فیلدهای مشتری از فرم اصلی همگام می‌شود (بدون پاک‌شدن وسط تایپ)
    var mn = $('customer_name'), mp = $('customer_phone');
    if (document.activeElement !== $('imName') && mn) $('imName').value = mn.value;
    if (document.activeElement !== $('imPhone') && mp) $('imPhone').value = mp.value;
  }

  function renderSent() {
    var panel = body.querySelector('[data-panel="sent"]');
    var list = (typeof myInvoices !== 'undefined' && myInvoices) ? myInvoices : [];
    if (!list.length) {
      panel.innerHTML = '<div class="im-empty"><div class="im-empty-ic"><i class="bi bi-send"></i></div><h4>هنوز پیش‌فاکتوری ارسال نکرده‌اید</h4><p>پیش‌فاکتورهایی که در این نشست برای واحد فروش ارسال می‌کنید، اینجا نمایش داده می‌شوند.</p></div>';
      return;
    }
    var html = '<div class="im-hint"><i class="bi bi-info-circle-fill"></i>با «ویرایش و ارسال نسخهٔ جدید»، اقلام آن پیش‌فاکتور به پیش‌نویس شما منتقل می‌شود تا تغییر دهید و نسخهٔ تازه‌ای ارسال کنید. نسخهٔ قبلی دست‌نخورده می‌ماند.</div>';
    list.map(function (inv, i) { return { inv: inv, i: i }; }).reverse().forEach(function (r) {
      var inv = r.inv, n = 0, zc = 0;
      Object.keys(inv.items || {}).forEach(function (z) {
        zc++; Object.keys(inv.items[z]).forEach(function (p) { n += Number(inv.items[z][p] || 0); });
      });
      var d = parseDT(inv.time), total = Number(inv.total || 0), fin = Math.round(total * (1 + INST));
      html +=
        '<div class="im-card">' +
          '<div class="im-rec-head"><b>پیش‌فاکتور شمارهٔ ' + faDigits(inv.id) + '</b><span class="im-status"><i class="bi bi-check-circle-fill"></i> ارسال‌شده به واحد فروش</span></div>' +
          '<div class="im-meta">' +
            (d ? '<span><i class="bi bi-calendar-event-fill"></i>' + esc(faDate(d, { year: 'numeric', month: 'long', day: 'numeric' })) + ' · ' + esc(faDigits(('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2))) + '</span>' : '') +
            '<span><i class="bi bi-person-fill"></i>' + esc(inv.name || '') + '</span>' +
            '<span><i class="bi bi-boxes"></i>' + fmt(n) + ' تجهیز در ' + fmt(zc) + ' فضا</span>' +
          '</div>' +
          '<div class="im-rec-price"><span>مبلغ (با هزینه نصب)</span><b>' + fmt(fin) + ' تومان</b></div>' +
          '<div class="im-actions">' +
            '<a class="im-btn" href="generate_invoice_pdf.php?id=' + encodeURIComponent(inv.id) + '" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf-fill"></i> مشاهدهٔ PDF</a>' +
            '<button type="button" class="im-btn" data-act="reuse" data-i="' + r.i + '"><i class="bi bi-pencil-square"></i> ویرایش و ارسال نسخهٔ جدید</button>' +
          '</div>' +
        '</div>';
    });
    panel.innerHTML = html;
  }

  function renderApt() {
    var panel = body.querySelector('[data-panel="apt"]');
    var list = (typeof myAppointments !== 'undefined' && myAppointments) ? myAppointments : [];
    var html = '<div class="im-hint"><i class="bi bi-clock-history"></i>مشاورهٔ رایگان: <?php echo addslashes(bms_apt_hint()); ?>. همکاران ما بعد از ثبت رزرو با شما تماس می‌گیرند. برای تغییر زمان، یک رزرو جدید ثبت کنید یا با تیم فروش تماس بگیرید.</div>';
    if (!list.length) {
      html += '<div class="im-empty"><div class="im-empty-ic"><i class="bi bi-calendar2-plus"></i></div><h4>هنوز رزروی ثبت نکرده‌اید</h4><p>یک وقت مشاورهٔ رایگان بگیرید تا کارشناسان ما پیش‌فاکتور و طرح شما را بررسی کنند.</p></div>';
    } else {
      list.slice().reverse().forEach(function (a) {
        var d = parseDT(a.date);
        html +=
          '<div class="im-card"><div class="im-rec-head"><b><i class="bi bi-calendar2-check-fill" style="color:var(--primary-yellow)"></i> مشاورهٔ رایگان</b><span class="im-status"><i class="bi bi-hourglass-split"></i> ثبت‌شده · در انتظار تماس</span></div>' +
          '<div class="im-meta">' +
            (d ? '<span><i class="bi bi-calendar-event-fill"></i>' + esc(faDate(d, { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' })) + '</span>' : '') +
            '<span><i class="bi bi-clock-fill"></i>ساعت ' + esc(faDigits(a.time || '')) + '</span>' +
          '</div></div>';
      });
    }
    html += '<button type="button" class="im-submit" data-act="newapt" style="margin-top:6px"><i class="bi bi-calendar2-plus-fill"></i> ' + (list.length ? 'رزرو مشاورهٔ جدید' : 'رزرو مشاورهٔ رایگان') + '</button>';
    panel.innerHTML = html;
  }

  function render() {
    if (!overlay) return;
    var st = body.scrollTop, t = totals();
    renderDraft(); renderSent(); renderApt();
    $('imSub').textContent = t.count ? fmt(t.zones) + ' فضا · ' + fmt(t.count) + ' تجهیز · ' + fmt(t.final) + ' تومان' : 'پیش‌نویس شما خالی است';
    $('imTabDraft').textContent = t.count ? fmt(t.count) : '';
    var s = (typeof myInvoices !== 'undefined' && myInvoices) ? myInvoices.length : 0;
    var a = (typeof myAppointments !== 'undefined' && myAppointments) ? myAppointments.length : 0;
    $('imTabSent').textContent = s ? fmt(s) : '';
    $('imTabApt').textContent = a ? fmt(a) : '';
    body.scrollTop = st;
  }

  function setTab(name) {
    tab = name; sheet.setAttribute('data-tab', name);
    overlay.querySelectorAll('.im-tab').forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-tab') === name); });
    body.querySelectorAll('.im-panel').forEach(function (p) { p.hidden = p.getAttribute('data-panel') !== name; });
    body.scrollTop = 0; hideToast();
  }

  /* ---------- پیام داخل پنجره + بازگردانی ---------- */
  function hideToast() { var t = $('imToast'); if (t) t.classList.remove('show'); }
  function toast(msg, snap) {
    var t = $('imToast'); lastSnap = snap || null;
    t.innerHTML = '<span>' + esc(msg) + '</span>' + (snap ? '<button type="button" data-act="undo">بازگردانی</button>' : '');
    void t.offsetWidth; t.classList.add('show');
    clearTimeout(toastTimer); toastTimer = setTimeout(hideToast, 6000);
  }
  function snap() { return JSON.stringify(selectedByZone); }
  function applySnap(js) {
    var o = JSON.parse(js);
    Object.keys(selectedByZone).forEach(function (k) { delete selectedByZone[k]; });
    Object.keys(o).forEach(function (k) { selectedByZone[k] = o[k]; });
    commit('*');
  }

  /* ---------- اعمال تغییر روی داده‌های اصلی سایت ---------- */
  function commit(zone) {
    renderSavedSelections(); updateGrandTotal(); updateZoneStatuses();
    if (activeZone && (zone === '*' || zone === activeZone)) {
      loadZoneIntoInputs(activeZone); updateCurrentZonePreview();
    }
  }
  function setQty(z, p, q) {
    var it = selectedByZone[z]; if (!it) return;
    if (q <= 0) delete it[p]; else it[p] = Math.min(q, 999);
    if (!Object.keys(it).length) delete selectedByZone[z];
  }

  /* ---------- رویدادها ---------- */
  function onClick(e) {
    if (e.target === overlay) return closeIM();
    var tb = e.target.closest('.im-tab');
    if (tb) return setTab(tb.getAttribute('data-tab'));
    var el = e.target.closest('[data-act]'); if (!el) return;
    var act = el.getAttribute('data-act');
    var row = el.closest('[data-z]');
    var z = row ? zoneList[+row.getAttribute('data-z')] : null;
    var itemRow = el.closest('.im-item');
    var p = itemRow ? itemRow.getAttribute('data-p') : null;

    switch (act) {
      case 'close': return closeIM();
      case 'inc': setQty(z, p, Number(selectedByZone[z][p] || 0) + 1); return commit(z);
      case 'dec':
        var cur = Number(selectedByZone[z][p] || 0);
        if (cur <= 1) { var s1 = snap(); setQty(z, p, 0); commit(z); toast('«' + (productMeta[p] ? productMeta[p].name : '') + '» از پیش‌فاکتور حذف شد', s1); }
        else { setQty(z, p, cur - 1); commit(z); }
        return;
      case 'delzone':
        var s2 = snap(); delete selectedByZone[z]; commit(z);
        return toast('فضای «' + zoneTitle(z) + '» از پیش‌فاکتور حذف شد', s2);
      case 'editzone':
        closeIM();
        setTimeout(function () { setActiveZone(z); scrollToSection('section-calculator'); }, 260);
        return;
      case 'clearall':
        var s3 = snap(); Object.keys(selectedByZone).forEach(function (k) { delete selectedByZone[k]; });
        commit('*'); return toast('همهٔ اقلام پیش‌نویس پاک شد', s3);
      case 'undo': if (lastSnap) { applySnap(lastSnap); lastSnap = null; hideToast(); } return;
      case 'start': case 'addmore':
        closeIM(); setTimeout(function () { scrollToSection('section-map'); }, 260); return;
      case 'print': return doPrint();
      case 'submit': return doSubmit(el);
      case 'newapt':
        closeIM(); setTimeout(function () { if (typeof openAppointmentModal === 'function') openAppointmentModal(); }, 260); return;
      case 'reuse': return reuse(+el.getAttribute('data-i'));
    }
  }

  function reuse(i) {
    var inv = (typeof myInvoices !== 'undefined') ? myInvoices[i] : null; if (!inv) return;
    var s = snap(), n = 0, items = {};
    Object.keys(inv.items || {}).forEach(function (z) {
      var o = {};
      Object.keys(inv.items[z]).forEach(function (pid) {
        var q = parseInt(inv.items[z][pid], 10);
        if (q > 0 && productMeta[pid]) { o[pid] = q; n += q; }
      });
      if (Object.keys(o).length) items[z] = o;
    });
    if (!n) { setTab('draft'); return toast('اقلام این پیش‌فاکتور دیگر در دسترس نیست.'); }
    Object.keys(selectedByZone).forEach(function (k) { delete selectedByZone[k]; });
    Object.keys(items).forEach(function (k) { selectedByZone[k] = items[k]; });
    var mn = $('customer_name'); if (mn && inv.name) { mn.value = inv.name; }
    commit('*'); setTab('draft');
    toast('اقلام پیش‌فاکتور شمارهٔ ' + faDigits(inv.id) + ' به پیش‌نویس منتقل شد', s);
  }

  function validate() {
    var name = ($('imName').value || '').trim(), phone = norm($('imPhone').value).trim(), ok = true, first = null;
    $('imFName').classList.remove('err'); $('imFPhone').classList.remove('err');
    if (name.length < 3) { $('imFName').classList.add('err'); ok = false; first = first || $('imName'); }
    if (!/^09\d{9}$/.test(phone)) { $('imFPhone').classList.add('err'); ok = false; first = first || $('imPhone'); }
    if (first) { first.scrollIntoView({ block: 'center', behavior: 'smooth' }); setTimeout(function () { first.focus({ preventScroll: true }); }, 350); }
    return ok;
  }
  function syncMain() {
    var mn = $('customer_name'), mp = $('customer_phone');
    if (mn) mn.value = $('imName').value.trim();
    if (mp) mp.value = norm($('imPhone').value).trim();
  }
  function doSubmit(btn) {
    if (!totals().count) return toast('ابتدا حداقل یک تجهیز به پیش‌فاکتور اضافه کنید.');
    if (!validate()) return;
    syncMain();
    var real = document.querySelector('#invoice-form button[name="submit_invoice"]');
    if (!real) return;
    btn.classList.add('loading');
    btn.innerHTML = '<i class="bi bi-arrow-repeat"></i> <span>در حال ارسال…</span>';
    setTimeout(function () { closeIM(); real.click(); }, 250);
  }
  function doPrint() {
    syncMain();
    closeIM();
    setTimeout(function () { if (typeof generateProfessionalInvoice === 'function') generateProfessionalInvoice(); }, 260);
  }

  /* ---------- باز و بسته ---------- */
  function openIM(which) {
    if (!overlay) build();
    if (typeof closeSidebar === 'function') { try { closeSidebar(); } catch (e) {} }
    render(); setTab(which || 'draft');
    document.body.style.overflow = 'hidden';
    void overlay.offsetWidth; overlay.classList.add('show');
  }
  function closeIM() {
    if (!overlay) return;
    overlay.classList.remove('show'); document.body.style.overflow = ''; hideToast();
  }
  window.openInvoiceManager = openIM;
  window.closeInvoiceManager = closeIM;
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeIM(); });

  /* ---------- اتصال به محاسبهٔ اصلی ---------- */
  var origUpdate = window.updateGrandTotal;
  if (typeof origUpdate === 'function') {
    window.updateGrandTotal = function () {
      var r = origUpdate.apply(this, arguments);
      try { badges(); persist(); if (overlay && overlay.classList.contains('show')) render(); } catch (e) {}
      return r;
    };
  }
  ['customer_name', 'customer_phone'].forEach(function (id) {
    var el = $(id); if (el) el.addEventListener('input', persist);
  });

  restore();
  badges();
  window.addEventListener('load', function () { if (restored && typeof updateGrandTotal === 'function') updateGrandTotal(); badges(); });
})();
</script>

<style>
/* ===== چاپ رنگی پیش‌فاکتور: همیشه، بدون نیاز به گزینهٔ Background graphics (مخصوص موبایل) ===== */
#professionalInvoice,
#professionalInvoice *,
#professionalInvoice *::before,
#professionalInvoice *::after {
  -webkit-print-color-adjust: exact !important;
  print-color-adjust: exact !important;
  color-adjust: exact !important;
}
@media print {
  html, body { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }

  /* نوار زرد کناری: با border کشیده می‌شود تا حتی اگر مرورگر پس‌زمینه‌ها را حذف کند، چاپ شود */
  .invoice-page::after {
    background: none !important;
    width: 0 !important;
    border-right: 8mm solid #f5b900 !important;
  }
  /* بلوک‌های تیره و روشن (عنوان بخش‌ها، ردیف فضا، مبلغ نهایی، فوتر) با سایه‌ٔ داخلی هم پوشش داده می‌شوند */
  .invoice-section-heading,
  .invoice-table .zone-row td,
  .invoice-final-total,
  .invoice-footer {
    box-shadow: inset 0 0 0 100vmax #171717 !important;
  }
  .invoice-introduction { box-shadow: inset 0 0 0 100vmax #faf8f1 !important; }
  .invoice-table .product-image-cell .no-image { box-shadow: inset 0 0 0 100vmax #f2f2f2 !important; }
}
</style>

<!-- ============================================================
     ظاهر شدن تدریجی آیتم‌ها هنگام اسکرول (فقط موبایل ≤ 768px؛ دسکتاپ بدون تغییر)
     هر بخش هنگام رسیدن به صفحهٔ نمایش از پایین / چپ / راست می‌آید و سر جای خودش ثابت می‌شود
     - فقط یک‌بار برای هر آیتم اجرا می‌شود (بدون تکرار و بدون چشمک)
     - بعد از پایان انیمیشن، کلاس‌ها پاک می‌شوند تا استایل‌های قبلی (hover و ...) دست‌نخورده بمانند
     - اگر کاربر «کاهش حرکت» را در گوشی فعال کرده باشد، انیمیشن اجرا نمی‌شود
     - اگر جاوااسکریپت اجرا نشود، همه‌چیز عادی و قابل مشاهده می‌ماند
     قبل از </body> قرار بده
     ============================================================ -->
<style>
@media (max-width: 768px) {
  /* جلوگیری از اسکرول افقیِ موقت هنگام ورود از چپ/راست */
  html.rv-on .container,
  html.rv-on .app-footer { overflow-x: clip; }

  html.rv-on .rv {
    opacity: 0;
    transition:
      opacity .7s ease,
      transform .8s cubic-bezier(.22, 1, .36, 1) !important;
    transition-delay: var(--rvd, 0s) !important;
    will-change: opacity, transform;
  }
  html.rv-on .rv[data-rv="up"]    { transform: translate3d(0, 36px, 0); }
  html.rv-on .rv[data-rv="left"]  { transform: translate3d(-44px, 0, 0); }
  html.rv-on .rv[data-rv="right"] { transform: translate3d(44px, 0, 0); }
  html.rv-on .rv[data-rv="zoom"]  { transform: translate3d(0, 28px, 0) scale(.94); }
  html.rv-on .rv[data-rv="fade"]  { transform: none; }

  html.rv-on .rv.rv-in { opacity: 1; transform: none; }

  /* آیتم‌هایی که بالاتر از دید کاربر هستند (مثلاً بعد از رفرش وسط صفحه) بدون انیمیشن نمایش داده می‌شوند */
  html.rv-on .rv.rv-instant { transition: none !important; }
}

@media (prefers-reduced-motion: reduce) {
  html.rv-on .rv { opacity: 1 !important; transform: none !important; transition: none !important; }
}
</style>

<script>
(function () {
  if (!('IntersectionObserver' in window)) return;
  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

  var mq = window.matchMedia('(max-width: 768px)');
  var io = null;
  var pending = [];      // آیتم‌هایی که هنوز نمایش داده نشده‌اند
  var DONE = 'rvDone';

  // [انتخاب‌گر، نوع حرکت]  —  'alt' یعنی یکی در میان از راست و چپ
  var TARGETS = [
    ['.container > header h1',            'up'],
    ['.container > header p',             'up'],

    ['#section-map',                      'fade'],
    ['#section-map > h3',                 'up'],
    ['#section-map .floorplan-wrapper',   'zoom'],
    ['#section-map .helper-text',         'up'],
    ['#section-map .zone-btn-compact',    'alt'],
    ['#section-map .showcase-section-header', 'up'],
    ['#section-map .showcase-cat-btn',    'alt'],

    ['#section-calculator',               'fade'],
    ['#section-calculator > h3',          'up'],
    ['#section-calculator .pm-row',       'alt'],
    ['#section-calculator .zone-actions', 'up'],
    ['#section-calculator .selection-summary', 'up'],
    ['#section-calculator .total-box',    'zoom'],
    ['#section-calculator .form-group',   'alt'],
    ['#section-calculator .btn-group',    'up'],

    ['.app-footer .app-footer-col',       'up'],
    ['.app-footer .app-footer-bottom',    'fade']
  ];

  function clean(el) {
    el.classList.remove('rv', 'rv-in', 'rv-instant');
    el.removeAttribute('data-rv');
    el.style.removeProperty('--rvd');
  }

  function reveal(el, delay, instant) {
    if (instant) el.classList.add('rv-instant');
    el.style.setProperty('--rvd', (delay / 1000).toFixed(2) + 's');
    // یک فریم صبر می‌کنیم تا حالت اولیه (مخفی) حتماً رندر شده باشد
    requestAnimationFrame(function () {
      requestAnimationFrame(function () {
        el.classList.add('rv-in');
        setTimeout(function () { clean(el); }, instant ? 60 : delay + 1000);
      });
    });
  }

  function onIntersect(entries) {
    var batch = [];
    entries.forEach(function (en) {
      var el = en.target;
      if (en.isIntersecting) { batch.push(el); }
      else if (en.boundingClientRect.top < 0) {      // بالاتر از صفحه است → بدون انیمیشن
        io.unobserve(el); reveal(el, 0, true);
      }
    });
    // ورود پله‌ای: آیتم‌هایی که هم‌زمان وارد دید می‌شوند، با فاصلهٔ کم پشت سر هم می‌آیند
    batch.sort(function (a, b) {
      return (a.compareDocumentPosition(b) & 4) ? -1 : 1;
    });
    batch.forEach(function (el, i) {
      io.unobserve(el);
      reveal(el, Math.min(i * 90, 360), false);
    });
  }

  function init() {
    if (!mq.matches) return;
    document.documentElement.classList.add('rv-on');
    if (!io) {
      io = new IntersectionObserver(onIntersect, { threshold: 0, rootMargin: '0px 0px -10% 0px' });
    }
    TARGETS.forEach(function (t) {
      var list = document.querySelectorAll(t[0]);
      Array.prototype.forEach.call(list, function (el, i) {
        if (el.dataset[DONE]) return;
        el.dataset[DONE] = '1';
        var kind = t[1] === 'alt' ? (i % 2 === 0 ? 'right' : 'left') : t[1];
        el.setAttribute('data-rv', kind);
        el.classList.add('rv');
        io.observe(el);
      });
    });
  }

  function revealAllNow() {
    if (!io) return;
    io.disconnect();
    Array.prototype.forEach.call(document.querySelectorAll('.rv'), clean);
    document.documentElement.classList.remove('rv-on');
  }

  function sync() { if (mq.matches) init(); else revealAllNow(); }

  if (mq.addEventListener) mq.addEventListener('change', function () { setTimeout(sync, 60); });
  else mq.addListener(function () { setTimeout(sync, 60); });

  // بعد از اسکریپت ردیف‌های محصول (که روی DOMContentLoaded ساخته می‌شوند) اجرا شود
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
  window.addEventListener('load', init);   // اگر ردیف‌ها دیرتر ساخته شدند، اضافه می‌شوند

  // شبکهٔ اطمینان: اگر به هر دلیل مرورگر رویدادی نفرستاد، بعد از ۶ ثانیه آیتم‌های مخفیِ داخل دید را نشان بده
  setTimeout(function () {
    Array.prototype.forEach.call(document.querySelectorAll('.rv:not(.rv-in)'), function (el) {
      var r = el.getBoundingClientRect();
      if (r.top < window.innerHeight && r.bottom > 0) { if (io) io.unobserve(el); reveal(el, 0, false); }
    });
  }, 6000);
})();
</script>


<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@400;600;700;800&display=swap">
<style>
#section-map{--mc:#3fe0b0}
#section-map .floorplan-svg-container{position:relative;background:#0b0c0c;border-radius:20px;padding:54px 0 0;overflow:hidden}
#section-map svg.iso{width:100%;height:auto;display:block;transition:transform .7s cubic-bezier(.2,.8,.2,1)}
#section-map .gr{stroke:#ffffff14;fill:none}
#section-map .fp-room{cursor:pointer}
#section-map .fp-room .fp-room-bg{fill:#1b1d1e;stroke:#ffffff26;stroke-width:1.5;transition:fill .35s}
#section-map .w{fill:#ffffff12;stroke:#ffffff40;stroke-width:1;transition:.35s}
#section-map .ft{fill:#4a4e50;stroke:#ffffff33}#section-map .fs{fill:#2a2d2f;stroke:#ffffff1a}
#section-map .fp-label{fill:#d8d8d8;font-size:14px;font-weight:700}
#section-map .nd{fill:#fff;filter:drop-shadow(0 0 4px #fff)}
#section-map .fp-room:hover .fp-room-bg{fill:#26292a}
#section-map .fp-room.has-items .w{stroke:#fbbf24}
#section-map .fp-room.active{filter:drop-shadow(0 0 14px var(--mc))}
#section-map .fp-room.active .fp-room-bg{fill:#12483a;stroke:var(--mc);stroke-width:3}
#section-map .fp-room.active .w{fill:rgba(63,224,176,.17);stroke:var(--mc);stroke-width:2}
#section-map .fp-room.active .ft{fill:#9fe8d0}#section-map .fp-room.active .fs{fill:#3d8a73}
#section-map .iso-bar{position:absolute;top:12px;right:12px;display:flex;gap:6px}
#section-map .iso-bar button{font:700 .75rem Vazirmatn,sans-serif;color:#ddd;background:#ffffff14;border:1px solid #ffffff26;border-radius:99px;padding:8px 14px;cursor:pointer}
#section-map .iso-bar button.on{background:#fff;color:#111}
#section-map .iso-panel{position:absolute;top:12px;left:12px;width:190px;padding:14px;border-radius:18px;background:#2a2d2ecc;border:1px solid #ffffff22;backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);color:#fff;text-align:right;box-shadow:0 16px 36px #000a}
#section-map .iso-panel h4{margin:0 0 2px;font-size:.9rem}#section-map .iso-panel small{color:#aaa;font-size:.7rem}
#section-map .iso-panel svg{width:100%;margin:8px 0;fill:none;stroke:#bbb}#section-map .iso-panel rect.on{fill:#3fe0b044;stroke:var(--mc);stroke-width:2}
#section-map .iso-panel div{display:flex;justify-content:space-between;font-size:.72rem}
#section-map .iso-panel i{display:block;height:5px;margin-top:6px;border-radius:9px;background:#ffffff1f}#section-map .iso-panel em{display:block;height:100%;width:0;border-radius:9px;background:var(--mc);transition:width .4s}
@media(max-width:760px){#section-map .iso-panel{position:static;width:auto;margin:8px}#section-map .iso-panel svg{display:none}#section-map svg.iso .fp-label{font-size:21px}}
</style>
<script>
(function(){
var box=document.querySelector('#section-map .floorplan-svg-container');if(!box)return;
var svg=box.querySelector('svg.iso'),rooms=[].slice.call(svg.querySelectorAll('.fp-room')),bt=box.querySelectorAll('.iso-bar button');
function fa(n){return String(n).replace(/\d/g,function(d){return '۰۱۲۳۴۵۶۷۸۹'[d];});}
function up(){
var a=svg.querySelector('.fp-room.active'),done=svg.querySelectorAll('.fp-room.has-items').length;
var name=a?(a.dataset.zone||a.dataset.zoneGroup):'';
document.getElementById('isoName').textContent=name||'یک فضا را انتخاب کنید';
var t=a?a.querySelector('.fp-badge-text').textContent.trim():'';
document.getElementById('isoSub').textContent=a?(a.classList.contains('has-items')?'انتخاب‌شده: '+fa(t):'هنوز تجهیزی انتخاب نشده'):'روی پلان بزنید';
box.querySelectorAll('.iso-panel rect').forEach(function(r){r.classList.toggle('on',r.dataset.m===name);});
document.getElementById('isoCount').textContent=fa(done)+' از ۴';
document.getElementById('isoFill').style.width=done*25+'%';
}
new MutationObserver(up).observe(svg,{subtree:true,childList:true,characterData:true,attributes:true,attributeFilter:['class']});up();
})();
</script>
<style>
#section-map .floorplan-svg-container{height:auto!important;min-height:0!important;max-height:none!important;aspect-ratio:auto!important;padding-bottom:6px!important;display:block!important}
#section-map svg.iso{position:static!important;height:auto!important;max-height:none!important;aspect-ratio:4/3}
#section-map .iso-back{position:absolute;top:58px;right:12px;font:700 .72rem Vazirmatn,sans-serif;color:#111;background:var(--mc);border:0;border-radius:99px;padding:7px 12px;cursor:pointer}
#section-map .iso-back[hidden]{display:none}
#section-map .fp-room.zoomed .ft{animation:isoLamp 1.6s ease-in-out infinite}
@keyframes isoLamp{50%{filter:drop-shadow(0 0 12px var(--mc)) brightness(1.3)}}
</style>
<script>
(function(){
var box=document.querySelector('#section-map .floorplan-svg-container');if(!box)return;
var svg=box.querySelector('svg.iso'),bt=box.querySelectorAll('.iso-bar button'),t=0,raf,vraf,vb=[0,0,800,600];
var els=[].map.call(svg.querySelectorAll('[data-w]'),function(e){return {e:e,w:e.getAttribute('data-w').split(' ').map(function(q){return q.split(',').map(Number);})};});
function P(q){var x=q[0],y=q[1],z=q[2],k=.8+.2*y/600,ax=400+(x-400)*k,ay=58+y*.86-z*k,bx=400+(x-400)*.97,by=300+(y-300)*.97;return [ax+(bx-ax)*t,ay+(by-ay)*t];}
function draw(){els.forEach(function(o){var e=o.e,p=o.w.map(P),n=e.tagName;
if(n==='polygon')e.setAttribute('points',p.join(' '));
else if(n==='path')e.setAttribute('d','M'+p[0]+'L'+p[1]);
else if(n==='circle'){e.setAttribute('cx',p[0][0]);e.setAttribute('cy',p[0][1]);}
else if(n==='text'){e.setAttribute('x',p[0][0]);e.setAttribute('y',p[0][1]);}
else{var s=t;t=0;var a=P(o.w[0]);t=s;e.setAttribute('transform','translate('+(p[0][0]-a[0])+' '+(p[0][1]-a[1])+')');}});}
function tween(ms,fn){var st=null,id={};function f(ts){if(!st)st=ts;var k=Math.min(1,(ts-st)/ms);fn(k<.5?4*k*k*k:1-Math.pow(-2*k+2,3)/2);if(k<1)id.r=requestAnimationFrame(f);}id.r=requestAnimationFrame(f);return id;}
var back=document.createElement('button');back.type='button';back.className='iso-back';back.hidden=true;back.textContent='نمایش کل خانه';box.appendChild(back);
function view(to){if(vraf)cancelAnimationFrame(vraf.r);var from=vb.slice();vraf=tween(800,function(k){vb=from.map(function(v,i){return v+(to[i]-v)*k;});svg.setAttribute('viewBox',vb.join(' '));});}
function out(){back.hidden=true;svg.querySelectorAll('.zoomed').forEach(function(r){r.classList.remove('zoomed');});view([0,0,800,600]);}
back.addEventListener('click',out);
bt.forEach(function(b,i){b.addEventListener('click',function(){bt.forEach(function(x){x.classList.toggle('on',x===b);});out();
if(raf)cancelAnimationFrame(raf.r);var from=t;raf=tween(1100,function(k){t=from+(i-from)*k;draw();});});});
svg.querySelectorAll('.fp-room').forEach(function(r){r.addEventListener('click',function(){
out();r.classList.add('zoomed');back.hidden=false;var b=r.getBBox(),w=Math.max(b.width+60,(b.height+60)*4/3),h=w*.75;
view([b.x+b.width/2-w/2,b.y+b.height/2-h/2,w,h]);});});
})();
</script>
</body>
</html>