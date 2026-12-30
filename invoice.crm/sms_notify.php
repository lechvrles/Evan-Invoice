<?php
// =====================================================================
//  اعلان پیامکی (فایل مشترک سایت اصلی و پنل مدیریت)
//  این فایل را کنار index.php (ریشهٔ سایت) آپلود کنید.
//  - هنگام ثبت پیش‌فاکتور یا رزرو جدید، برای شماره‌های تعریف‌شده در پنل پیامک می‌فرستد
//  - تنظیمات (سرویس‌دهنده، کلید، گیرنده‌ها، متن پیام) از «اعلان‌ها» در پنل مدیریت می‌آید
// =====================================================================
if (isset($_SERVER['SCRIPT_FILENAME']) && @realpath($_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) { http_response_code(403); exit; }

const BMS_SMS_DEFAULT_TPL_INVOICE     = "پیش‌فاکتور جدید #{id}\n{name} - {phone}\nمبلغ: {total} تومان";
const BMS_SMS_DEFAULT_TPL_APPOINTMENT = "رزرو مشاوره جدید\n{name} - {phone}\n{date} ساعت {time}";
const BMS_SMS_PROVIDERS = ['kavenegar' => 'کاوه‌نگار', 'smsir' => 'SMS.ir', 'melipayamak' => 'ملی‌پیامک'];

function bms_sms_tables(mysqli $c): void {
    $c->query("CREATE TABLE IF NOT EXISTS sms_recipients (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(80) NOT NULL, mobile VARCHAR(11) NOT NULL UNIQUE,
        is_active TINYINT(1) NOT NULL DEFAULT 1, on_invoice TINYINT(1) NOT NULL DEFAULT 1, on_appointment TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS sms_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        event VARCHAR(20) NOT NULL, mobile VARCHAR(11) NOT NULL, message TEXT NULL, status VARCHAR(10) NOT NULL, response VARCHAR(500) NULL,
        INDEX idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS admin_settings (
        skey VARCHAR(60) NOT NULL PRIMARY KEY, svalue TEXT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function bms_sms_get(mysqli $c, string $key, string $default = ''): string {
    $st = $c->prepare("SELECT svalue FROM admin_settings WHERE skey = ?");
    if (!$st) return $default;
    $k = 'sms.' . $key; $st->bind_param('s', $k); $st->execute(); $st->bind_result($v);
    $found = $st->fetch(); $st->close();
    return ($found && $v !== null && $v !== '') ? (string)$v : $default;
}
function bms_sms_set(mysqli $c, string $key, string $value): void {
    $st = $c->prepare("INSERT INTO admin_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)");
    if ($st) { $k = 'sms.' . $key; $st->bind_param('ss', $k, $value); $st->execute(); $st->close(); }
}
function bms_sms_norm_mobile(string $m): string {
    $m = strtr($m, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    $d = preg_replace('/\D/', '', $m);
    if (strpos($d, '0098') === 0) $d = '0' . substr($d, 4);
    elseif (strpos($d, '98') === 0 && strlen($d) === 12) $d = '0' . substr($d, 2);
    elseif (strlen($d) === 10 && $d[0] === '9') $d = '0' . $d;
    return preg_match('/^09\d{9}$/', $d) ? $d : '';
}
function bms_sms_fa(string $s): string { return strtr($s, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']); }
function bms_sms_jdate(string $ymd): string {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $ymd, $m)) return $ymd;
    [$gy, $gm, $gd] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = 355666 + (365 * $gy) + floor(($gy2 + 3) / 4) - floor(($gy2 + 99) / 100) + floor(($gy2 + 399) / 400) + $gd + $g_d_m[$gm - 1];
    $jy = -1595 + (33 * floor($days / 12053)); $days %= 12053;
    $jy += 4 * floor($days / 1461); $days %= 1461;
    if ($days > 365) { $jy += floor(($days - 1) / 365); $days = ($days - 1) % 365; }
    $jm = ($days < 186) ? 1 + floor($days / 31) : 7 + floor(($days - 186) / 30);
    $jd = 1 + (($days < 186) ? ($days % 31) : (($days - 186) % 30));
    $months = ['', 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
    return bms_sms_fa($jd . ' ' . $months[(int)$jm] . ' ' . (int)$jy);
}
function bms_sms_clean(string $s, int $max): string {
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s);
    $s = str_replace(["\r\n", "\r", "\n"], ' ', $s);
    return function_exists('mb_substr') ? mb_substr(trim($s), 0, $max, 'UTF-8') : substr(trim($s), 0, $max);
}
function bms_sms_render(string $tpl, array $vars): string {
    $rep = [];
    foreach ($vars as $k => $v) $rep['{' . $k . '}'] = (string)$v;
    return trim(strtr($tpl, $rep));
}

/* ---------------- درخواست HTTP (cURL یا stream) ---------------- */
function bms_sms_http(string $url, array $headers, string $body, string &$err): ?string {
    $err = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
        $out = curl_exec($ch);
        if ($out === false) { $err = 'اتصال برقرار نشد: ' . curl_error($ch); curl_close($ch); return null; }
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($code >= 500) { $err = 'خطای سرور سرویس‌دهنده (HTTP ' . $code . ')'; }
        return (string)$out;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => 8, 'ignore_errors' => true]]);
    $out = @file_get_contents($url, false, $ctx);
    if ($out === false) { $err = 'اتصال برقرار نشد (cURL فعال نیست و allow_url_fopen هم کار نکرد).'; return null; }
    return (string)$out;
}
// خروجی: [موفق؟, توضیح]
function bms_sms_send_raw(array $cfg, array $mobiles, string $text): array {
    $base = defined('BMS_SMS_TEST_BASE') ? rtrim(BMS_SMS_TEST_BASE, '/') : null;   // فقط برای تست خودکار
    $p = $cfg['provider'] ?? 'kavenegar'; $err = '';
    if ($p === 'kavenegar') {
        if ($cfg['api_key'] === '') return [false, 'کلید API وارد نشده است.'];
        $url = ($base ?: 'https://api.kavenegar.com') . '/v1/' . rawurlencode($cfg['api_key']) . '/sms/send.json';
        $f = ['receptor' => implode(',', $mobiles), 'message' => $text]; if ($cfg['sender'] !== '') $f['sender'] = $cfg['sender'];
        $res = bms_sms_http($url, ['Content-Type: application/x-www-form-urlencoded'], http_build_query($f), $err);
        if ($res === null) return [false, $err];
        $j = json_decode($res, true);
        $st = $j['return']['status'] ?? null;
        return [$st === 200, $st === 200 ? 'ارسال شد' : (($j['return']['message'] ?? '') ?: ('پاسخ نامعتبر: ' . substr($res, 0, 160)))];
    }
    if ($p === 'smsir') {
        if ($cfg['api_key'] === '') return [false, 'کلید API وارد نشده است.'];
        $mob = array_map(function ($m) { return ltrim($m, '0'); }, $mobiles);
        $payload = ['lineNumber' => (int)$cfg['sender'], 'messageText' => $text, 'mobiles' => array_values($mob), 'sendDateTime' => null];
        $res = bms_sms_http(($base ?: 'https://api.sms.ir') . '/v1/send/bulk', ['Content-Type: application/json', 'Accept: application/json', 'X-API-KEY: ' . $cfg['api_key']], json_encode($payload, JSON_UNESCAPED_UNICODE), $err);
        if ($res === null) return [false, $err];
        $j = json_decode($res, true);
        $ok = isset($j['status']) && (int)$j['status'] === 1;
        return [$ok, $ok ? 'ارسال شد' : (($j['message'] ?? '') ?: ('پاسخ نامعتبر: ' . substr($res, 0, 160)))];
    }
    if ($p === 'melipayamak') {
        if ($cfg['username'] === '' || $cfg['password'] === '') return [false, 'نام کاربری یا رمز وب‌سرویس وارد نشده است.'];
        $payload = ['username' => $cfg['username'], 'password' => $cfg['password'], 'to' => implode(',', $mobiles), 'from' => $cfg['sender'], 'text' => $text, 'isFlash' => false];
        $res = bms_sms_http(($base ?: 'https://rest.payamak-panel.com') . '/api/SendSMS/SendSMS', ['Content-Type: application/json'], json_encode($payload, JSON_UNESCAPED_UNICODE), $err);
        if ($res === null) return [false, $err];
        $j = json_decode($res, true);
        $ok = isset($j['RetStatus']) && (int)$j['RetStatus'] === 1;
        return [$ok, $ok ? 'ارسال شد' : (($j['StrRetStatus'] ?? '') ?: ('پاسخ نامعتبر: ' . substr($res, 0, 160)))];
    }
    return [false, 'سرویس‌دهندهٔ نامعتبر.'];
}
function bms_sms_config(mysqli $c): array {
    return ['provider' => bms_sms_get($c, 'provider', 'kavenegar'), 'api_key' => bms_sms_get($c, 'api_key'), 'username' => bms_sms_get($c, 'username'),
            'password' => bms_sms_get($c, 'password'), 'sender' => bms_sms_get($c, 'sender')];
}
function bms_sms_log(mysqli $c, string $event, string $mobile, string $msg, string $status, string $resp): void {
    $st = $c->prepare("INSERT INTO sms_log (event, mobile, message, status, response) VALUES (?, ?, ?, ?, ?)");
    if ($st) { $resp = substr($resp, 0, 480); $st->bind_param('sssss', $event, $mobile, $msg, $status, $resp); $st->execute(); $st->close(); }
}

/* ---------------- ارسال اعلان رویداد ---------------- */
// $event: invoice | appointment
function bms_notify(mysqli $c, string $event, array $vars): void {
    if (!in_array($event, ['invoice', 'appointment'], true)) return;
    $t = $c->query("SHOW TABLES LIKE 'sms_recipients'");
    if (!$t || $t->num_rows === 0) return;                                  // هنوز از پنل راه‌اندازی نشده
    if (bms_sms_get($c, 'enabled', '0') !== '1') return;
    if (bms_sms_get($c, 'on_' . $event, '1') !== '1') return;
    $col = $event === 'invoice' ? 'on_invoice' : 'on_appointment';
    $mobiles = [];
    if ($r = $c->query("SELECT mobile FROM sms_recipients WHERE is_active = 1 AND $col = 1")) { while ($row = $r->fetch_assoc()) $mobiles[] = $row['mobile']; }
    if (!$mobiles) return;

    // محافظت از اعتبار پیامک در برابر ثبت‌های انبوه
    $max = max(1, (int)bms_sms_get($c, 'max_per_hour', '40'));
    $cnt = 0;
    if ($r = $c->query("SELECT COUNT(*) AS n FROM sms_log WHERE status = 'sent' AND created_at > (NOW() - INTERVAL 1 HOUR)")) { $cnt = (int)($r->fetch_assoc()['n'] ?? 0); }
    if ($cnt + count($mobiles) > $max) {
        $r = $c->query("SELECT COUNT(*) AS n FROM sms_log WHERE status = 'skipped' AND created_at > (NOW() - INTERVAL 10 MINUTE)");
        if ($r && (int)($r->fetch_assoc()['n'] ?? 0) === 0) bms_sms_log($c, $event, $mobiles[0], '', 'skipped', 'سقف ارسال در ساعت (' . $max . ') پر شده است.');
        return;
    }

    if ($event === 'invoice') {
        $v = ['id' => bms_sms_fa((string)(int)($vars['id'] ?? 0)), 'name' => bms_sms_clean((string)($vars['name'] ?? ''), 40), 'phone' => bms_sms_clean((string)($vars['phone'] ?? ''), 20),
              'total' => bms_sms_fa(number_format((float)($vars['total'] ?? 0)))];
        $tpl = bms_sms_get($c, 'tpl_invoice', BMS_SMS_DEFAULT_TPL_INVOICE);
    } else {
        $v = ['name' => bms_sms_clean((string)($vars['name'] ?? ''), 40), 'phone' => bms_sms_clean((string)($vars['phone'] ?? ''), 20),
              'date' => bms_sms_jdate((string)($vars['date'] ?? '')), 'time' => bms_sms_fa((string)($vars['time'] ?? ''))];
        $tpl = bms_sms_get($c, 'tpl_appointment', BMS_SMS_DEFAULT_TPL_APPOINTMENT);
    }
    $text = bms_sms_render($tpl, $v);
    if ($text === '') return;
    [$ok, $resp] = bms_sms_send_raw(bms_sms_config($c), $mobiles, $text);
    foreach ($mobiles as $m) bms_sms_log($c, $event, $m, $text, $ok ? 'sent' : 'failed', $resp);
}
// پاسخ مرورگر را سریع می‌بندد (پس از تنظیم هدر ریدایرکت) و سپس پیامک را می‌فرستد تا کاربر منتظر نماند
function bms_notify_deferred(mysqli $c, string $event, array $vars): void {
    try {
        ignore_user_abort(true); @set_time_limit(30);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (!headers_sent()) { header('Connection: close'); header('Content-Length: 0'); }
        while (ob_get_level() > 0) { @ob_end_flush(); }
        flush();
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        bms_notify($c, $event, $vars);
    } catch (Throwable $e) { error_log('SMS notify error: ' . $e->getMessage()); }
}
// ارسال پیام آزمایشی به یک شماره (برای دکمهٔ «ارسال تست» در پنل)
function bms_sms_test(mysqli $c, string $mobile): array {
    $mobile = bms_sms_norm_mobile($mobile);
    if ($mobile === '') return [false, 'شمارهٔ موبایل نامعتبر است.'];
    $text = 'پیام آزمایشی از پنل مدیریت EVAN. اعلان‌های پیامکی فعال است.';
    [$ok, $resp] = bms_sms_send_raw(bms_sms_config($c), [$mobile], $text);
    bms_sms_log($c, 'test', $mobile, $text, $ok ? 'sent' : 'failed', $resp);
    return [$ok, $resp];
}