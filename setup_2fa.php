<?php
/**
 * setup_2fa.php — ตั้งค่า / ปิดใช้งาน Two-Factor Authentication (TOTP)
 *
 * จุดเปลี่ยนสำคัญจากเวอร์ชันเดิม
 *  1. QR Code สร้างในเบราว์เซอร์ (canvas) — ไม่ส่งรหัสลับ 2FA ไปยัง api.qrserver.com อีกต่อไป
 *  2. CSP แบบ nonce (ไม่มี 'unsafe-inline'), ย้าย inline style / onclick / onsubmit ออกทั้งหมด
 *  3. rate-limit แบบ fixed window ที่รีเซ็ตได้จริง + ใช้กับทุก action
 *  4. Post/Redirect/Get หลังปิด 2FA, กัน verify_setup ซ้ำเมื่อเปิด 2FA อยู่แล้ว
 *  5. no-store cache, cookie flags, ตรวจรูปแบบรหัส OTP ฝั่งเซิร์ฟเวอร์
 *  6. ใช้ getQRCodeUrl() / verifyTOTPCode() จาก otp_auth.php (ไม่มีโค้ดซ้ำ)
 *  7. รองรับ flow บังคับตั้งค่า 2FA ครั้งแรกจาก login.php (ยังไม่ logged_in จนกว่ายืนยันรหัสสำเร็จ)
 */

/* ============================================================
   0) Session + Security headers
   ============================================================ */
if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    // ค่าเหล่านี้ต้องเหมือน login.php ทุกประการ (อายุ 7200 วินาที, HttpOnly, SameSite=Lax)
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', '7200');
    session_set_cookie_params([
        'lifetime' => 7200,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

$csp_nonce = base64_encode(random_bytes(16));

if (!headers_sent()) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header(
        "Content-Security-Policy: "
        . "default-src 'self'; "
        . "script-src 'self' 'nonce-{$csp_nonce}' https://cdnjs.cloudflare.com https://cdn.jsdelivr.net; "
        . "style-src 'self' 'nonce-{$csp_nonce}' https://cdnjs.cloudflare.com https://cdn.jsdelivr.net https://fonts.googleapis.com; "
        . "font-src 'self' https://cdnjs.cloudflare.com https://fonts.gstatic.com; "
        . "img-src 'self' data:; "
        . "connect-src 'self'; "
        . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'"
    );
}

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/otp_auth.php';

/* ไลบรารีสร้าง QR เก็บไว้ในเซิร์ฟเวอร์เอง (assets/js/qrcode.min.js)
   ใช้พาธสัมพัทธ์จากโฟลเดอร์ของไฟล์นี้ (เว็บรูท) เพื่อให้ใช้ได้ทั้ง localhost
   (/thephadho/assets/...) และโฮสต์จริง (/assets/...) และไม่พึ่ง CDN ภายนอก */
$QR_LIB_URL = 'assets/js/qrcode.min.js';

$pdo = getDBConnection();

/* ============================================================
   1) Helpers
   ============================================================ */
function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** ป้องกัน Open Redirect */
function isSafeReturnUrl(string $url): bool
{
    if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url)) return false;
    if (preg_match('#^https?://#i', $url))                  return false;
    if (strpos($url, '//') !== false)                       return false;
    if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url))        return false;
    if (strpos($url, '\\') !== false)                       return false;
    return true;
}

function rotateCsrf(): void
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* ============================================================
   2) CSRF init + ตรวจสอบการล็อกอิน
   ============================================================ */
if (empty($_SESSION['csrf_token'])) {
    rotateCsrf();
}

/* บัญชีจากฐานกลาง: ห้ามใช้หน้าตั้งค่า 2FA ของเว็บนี้ (secret เป็นของฐานกลาง) — ส่งไปตั้งค่าที่ระบบกลาง */
if (!empty($_SESSION['central_auth'])) {
    $_SESSION['flash_error'] = 'บัญชีนี้ใช้การยืนยันตัวตนจากระบบกลาง — กรุณาตั้งค่า/รีเซ็ต 2FA ที่ eds.thephadho.com แล้วกลับมากรอกเลขชุดใหม่ในหน้าเข้าสู่ระบบ';
    header('Location: login.php');
    exit;
}

/* ล็อกอินสมบูรณ์แล้ว  หรือ  กำลังตั้งค่า 2FA ครั้งแรกหลังผ่านรหัสผ่าน (login.php ตั้ง logged_in = false + force_2fa_setup) */
$is_forced_setup = (($_SESSION['logged_in'] ?? false) !== true) && !empty($_SESSION['force_2fa_setup']);
if (($_SESSION['logged_in'] ?? false) !== true && !$is_forced_setup) {
    header('Location: login.php');
    exit;
}

$user_type = $_SESSION['user_type'] ?? 'citizen';
if (!in_array($user_type, ['staff', 'citizen'], true)) {
    header('Location: login.php');
    exit;
}

if ($user_type === 'staff') {
    $user_id          = $_SESSION['user_id'] ?? null;
    $display_name     = $_SESSION['user_name'] ?? 'เจ้าหน้าที่';
    $table_name       = 'users';
    $redirect_default = (($_SESSION['user_role'] ?? '') === 'admin')
        ? 'page/admin/main_admin.php'
        : 'main.php';
} else {
    $user_id          = $_SESSION['person_id'] ?? null;
    $display_name     = $_SESSION['person_name'] ?? 'ผู้ใช้';
    $table_name       = 'person';
    $redirect_default = 'main.php';
}

if (empty($user_id)) {
    header('Location: login.php');
    exit;
}

/* $table_name มาจาก whitelist ด้านบนเท่านั้น จึงปลอดภัยที่จะใส่ในคำสั่ง SQL */
$stmt = $pdo->prepare("SELECT google_auth_secret FROM `{$table_name}` WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $user_id]);
$user_row = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$user_row) {
    header('Location: login.php');
    exit;
}

$has_2fa = !empty($user_row['google_auth_secret']);
$error   = '';

/* flag ค้าง: บัญชีมี 2FA แล้วแต่ยังไม่ได้ล็อกอินครบ → ห้ามใช้หน้านี้ ให้กลับไปเข้าสู่ระบบ */
if ($is_forced_setup && $has_2fa) {
    unset($_SESSION['force_2fa_setup'], $_SESSION['show_2fa_prompt']);
    header('Location: login.php');
    exit;
}

/* flash message (Post/Redirect/Get) */
$success = (string)($_SESSION['flash_success'] ?? '');
unset($_SESSION['flash_success']);
$notice  = (string)($_SESSION['flash_notice'] ?? '');
unset($_SESSION['flash_notice']);

/* ============================================================
   3) Rate-limit: 10 ครั้ง / 15 นาที (fixed window)
   ============================================================ */
const OTP_MAX_ATTEMPTS = 10;
const OTP_WINDOW_SEC   = 900;

$now = time();
if (!isset($_SESSION['setup_2fa_window_start'])
    || ($now - (int)$_SESSION['setup_2fa_window_start']) >= OTP_WINDOW_SEC) {
    $_SESSION['setup_2fa_window_start'] = $now;
    $_SESSION['setup_2fa_attempts']     = 0;
}
$is_locked = (int)$_SESSION['setup_2fa_attempts'] >= OTP_MAX_ATTEMPTS;

function registerFailedAttempt(): void
{
    $_SESSION['setup_2fa_attempts'] = (int)($_SESSION['setup_2fa_attempts'] ?? 0) + 1;
}

/* ============================================================
   4) จัดการ POST
   ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action     = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $csrf_post  = $_POST['csrf_token'] ?? '';
    $otp_input  = is_string($_POST['otp_code'] ?? null) ? preg_replace('/\s+/', '', $_POST['otp_code']) : '';
    $otp_valid_format = (bool)preg_match('/^[0-9]{6}$/', $otp_input);

    if (!is_string($csrf_post) || !hash_equals($_SESSION['csrf_token'], $csrf_post)) {
        $error = 'คำขอไม่ถูกต้องหรือหมดอายุ กรุณารีเฟรชหน้าแล้วลองใหม่';

    } elseif ($is_locked) {
        $remain = max(1, OTP_WINDOW_SEC - ($now - (int)$_SESSION['setup_2fa_window_start']));
        $error  = 'พยายามยืนยันรหัสมากเกินไป กรุณารออีก ' . (int)ceil($remain / 60) . ' นาที';
        if (!headers_sent()) http_response_code(429);

    /* ---------- ยืนยันและเปิดใช้งาน 2FA ---------- */
    } elseif ($action === 'verify_setup') {
        $secret = (string)($_SESSION['pending_2fa_secret'] ?? '');

        if ($has_2fa) {
            $error = 'บัญชีนี้เปิดใช้งาน 2FA อยู่แล้ว';
        } elseif ($secret === '') {
            $error = 'ไม่พบข้อมูลการตั้งค่า กรุณาโหลดหน้านี้ใหม่อีกครั้ง';
        } elseif (!$otp_valid_format) {
            $error = 'กรุณากรอกรหัสตัวเลข 6 หลัก';
        } elseif (verifyTOTPCode($secret, $otp_input)) {

            // บันทึก secret พร้อม counter ของรหัสที่เพิ่งยืนยัน เพื่อกันนำรหัสชุดเดียวกันมาใช้ซ้ำตอนล็อกอินครั้งถัดไป
            $matched_counter = verifyTOTPCounter($secret, $otp_input, 2, 30, null);
            if ($matched_counter !== null) {
                $stmt = $pdo->prepare("UPDATE `{$table_name}` SET google_auth_secret = :secret, totp_last_counter = :counter WHERE id = :id");
                $stmt->execute(['secret' => $secret, 'counter' => $matched_counter, 'id' => $user_id]);
            } else {
                $stmt = $pdo->prepare("UPDATE `{$table_name}` SET google_auth_secret = :secret WHERE id = :id");
                $stmt->execute(['secret' => $secret, 'id' => $user_id]);
            }

            error_log(sprintf('[2FA] enabled table=%s id=%s ip=%s', $table_name, $user_id, $_SERVER['REMOTE_ADDR'] ?? '-'));

            /* finalize login */
            unset($_SESSION['pending_2fa_secret'], $_SESSION['force_2fa_setup'], $_SESSION['show_2fa_prompt']);

            $_SESSION['logged_in']          = true;   // ถึงจุดนี้จึงถือว่าล็อกอินสมบูรณ์
            $_SESSION['login_success']      = true;
            $_SESSION['last_activity']      = time();
            $_SESSION['login_time']         = time();
            $_SESSION['login_attempts']     = 0;
            $_SESSION['setup_2fa_attempts'] = 0;

            if ($user_type === 'citizen' && ($_SESSION['m_web'] ?? 0) != 1) {
                $_SESSION['visitor']         = true;
                $_SESSION['visitor_message'] = true;
            }

            session_regenerate_id(true);
            rotateCsrf();

            $redirect = (!empty($_SESSION['return_to']) && isSafeReturnUrl((string)$_SESSION['return_to']))
                ? $_SESSION['return_to']
                : $redirect_default;
            unset($_SESSION['return_to']);

            header('Location: ' . $redirect);
            exit;

        } else {
            registerFailedAttempt();
            $error = 'รหัสยืนยันไม่ถูกต้อง กรุณาตรวจสอบเวลาในมือถือและลองใหม่อีกครั้ง';
        }

    /* ---------- ปิดใช้งาน 2FA ---------- */
    } elseif ($action === 'disable_2fa') {
        if (!$has_2fa) {
            $error = '2FA ยังไม่ได้เปิดใช้งาน';
        } elseif (!$otp_valid_format) {
            $error = 'กรุณากรอกรหัส 6 หลักจากแอป Authenticator เพื่อยืนยันการปิดใช้งาน';
        } elseif (!verifyTOTPCode($user_row['google_auth_secret'], $otp_input)) {
            registerFailedAttempt();
            $error = 'รหัสยืนยันไม่ถูกต้อง ไม่สามารถปิดใช้งาน 2FA ได้';
        } else {
            $stmt = $pdo->prepare("UPDATE `{$table_name}` SET google_auth_secret = NULL, totp_last_counter = NULL WHERE id = :id");
            $stmt->execute(['id' => $user_id]);

            error_log(sprintf('[2FA] disabled table=%s id=%s ip=%s', $table_name, $user_id, $_SERVER['REMOTE_ADDR'] ?? '-'));

            unset($_SESSION['pending_2fa_secret']);
            $_SESSION['setup_2fa_attempts'] = 0;
            $_SESSION['flash_success']      = 'ปิดใช้งาน 2FA เรียบร้อยแล้ว';
            rotateCsrf();

            header('Location: setup_2fa.php');   // PRG: กันส่งฟอร์มซ้ำเมื่อรีเฟรช
            exit;
        }

    /* ---------- ขอ QR / รหัสลับใหม่ (Reset) ---------- */
    } elseif ($action === 'regenerate_secret') {
        if (!$has_2fa) {
            // ทิ้ง secret เดิมใน session ทันที รอบแสดงผลถัดไป (section 5) จะสร้าง secret + QR ชุดใหม่ให้
            unset($_SESSION['pending_2fa_secret']);
            $_SESSION['flash_notice'] = 'สร้าง QR Code และรหัสลับชุดใหม่ให้แล้ว — QR เดิมและบัญชีที่เพิ่มในแอปไปแล้วจะใช้ไม่ได้ กรุณาสแกน QR ใหม่';
            rotateCsrf();
            header('Location: setup_2fa.php');   // PRG เหมือน disable_2fa
            exit;
        }
    }
}

/* ============================================================
   5) เตรียมข้อมูล QR — เฉพาะตอนต้องติดตั้งใหม่
   ============================================================ */
$setup_secret  = '';
$otpauth_uri   = '';
$secret_spaced = '';

if (!$has_2fa && $success === '') {
    $setup_secret = (string)($_SESSION['pending_2fa_secret'] ?? '');
    if ($setup_secret === '') {
        $setup_secret = generateTOTPSecret(20);
        $_SESSION['pending_2fa_secret'] = $setup_secret;
    }
    $otpauth_uri   = getQRCodeUrl($setup_secret, (string)$display_name, 'SOH-Tea-Na-Admin');
    $secret_spaced = trim(chunk_split($setup_secret, 4, ' '));
}

$state = $has_2fa ? 'enabled' : ($success !== '' ? 'disabled' : 'setup');
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>ตั้งค่า 2FA - สำนักงานสาธารณสุขอำเภอเทพา</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <style nonce="<?= e($csp_nonce) ?>">
        :root {
            --green-900:#0a4c3a; --green-700:#1a7a5a; --green-500:#2a9a7a;
            --ink:#1a3a3a; --muted:#5a7a6a; --line:#dbe5e0; --surface:#f8fbfa;
            --danger:#c53030; --danger-bg:#fff5f5; --danger-line:#fed7d7;
            --ok:#276749; --ok-bg:#f0fff4; --ok-line:#9ae6b4;
        }
        *,*::before,*::after { margin:0; padding:0; box-sizing:border-box; }
        html { -webkit-text-size-adjust:100%; }
        body {
            font-family:'Kanit', system-ui, -apple-system, 'Segoe UI', Tahoma, sans-serif;
            min-height:100vh; min-height:100dvh; color:var(--ink);
            background:linear-gradient(135deg,var(--green-900),var(--green-700) 55%,var(--green-500));
            display:flex; align-items:center; justify-content:center; padding:1rem;
        }
        .container {
            width:100%; max-width:560px; background:#fff; border-radius:1.5rem;
            padding:2.25rem 2rem; box-shadow:0 8px 24px rgba(10,76,58,.18);
        }
        .header { text-align:center; margin-bottom:1.75rem; }
        .icon-wrap {
            display:inline-flex; align-items:center; justify-content:center; width:68px; height:68px;
            border-radius:18px; margin-bottom:.9rem; color:#fff; font-size:2rem;
            background:linear-gradient(135deg,var(--green-900),var(--green-700));
        }
        .header h1 { font-size:1.55rem; font-weight:600; line-height:1.3; color:var(--green-900); }
        .header p  { color:var(--muted); font-size:.95rem; margin-top:.25rem; }

        .alert { padding:.8rem 1rem; border-radius:12px; margin-bottom:1.25rem; font-size:.92rem; display:flex; gap:.6rem; align-items:flex-start; }
        .alert i { margin-top:.2rem; }
        .alert-error   { background:var(--danger-bg); border:1px solid var(--danger-line); color:var(--danger); }
        .alert-success { background:var(--ok-bg);     border:1px solid var(--ok-line);     color:var(--ok); }

        .steps { list-style:none; counter-reset:step; margin-bottom:1.25rem; }
        .steps li { counter-increment:step; display:flex; gap:.75rem; align-items:flex-start; font-size:.92rem; color:var(--muted); line-height:1.55; margin-bottom:.55rem; }
        .steps li::before {
            content:counter(step); flex:0 0 1.6rem; height:1.6rem; border-radius:50%;
            background:#e6f4ee; color:var(--green-900); font-weight:600; font-size:.82rem;
            display:flex; align-items:center; justify-content:center;
        }
        .steps strong { color:var(--ink); font-weight:500; }

        .panel { background:var(--surface); border:1px solid var(--line); border-radius:16px; padding:1.25rem; text-align:center; margin-bottom:1.25rem; }
        .qr-frame {
            display:inline-flex; align-items:center; justify-content:center; width:300px; max-width:100%;
            aspect-ratio:1/1; background:#fff; border:2px solid var(--line); border-radius:16px; padding:14px;
        }
        .qr-frame canvas,
        .qr-frame img.qr-image { width:100%; height:100%; image-rendering:pixelated; display:block; }
        .qr-fallback { color:var(--danger); font-size:.85rem; padding:.5rem; }
        .hidden { display:none !important; }

        .secret-label { color:var(--muted); font-size:.85rem; margin-top:1rem; }
        .secret-key {
            font-family:ui-monospace,'Courier New',monospace; font-size:1.15rem; font-weight:600; letter-spacing:.12em;
            color:var(--ink); background:#edf2f7; padding:.6rem .9rem; border-radius:10px;
            word-break:break-all; margin:.5rem 0; user-select:all;
        }
        .panel-actions { display:flex; flex-wrap:wrap; gap:.6rem; justify-content:center; margin-top:.5rem; }
        .panel-actions form { margin:0; }

        .field { margin-bottom:1rem; }
        .field label { display:block; font-size:.9rem; font-weight:500; margin-bottom:.4rem; }
        .otp-input {
            width:100%; padding:.8rem 1rem; border:2px solid var(--line); border-radius:14px;
            font-family:inherit; font-size:1.5rem; text-align:center; letter-spacing:.5rem;
            background:var(--surface); color:var(--ink);
        }
        .otp-input::placeholder { letter-spacing:normal; font-size:1rem; color:#94aaa0; }
        .otp-input:focus { outline:none; border-color:var(--green-700); background:#fff; box-shadow:0 0 0 4px rgba(26,122,90,.14); }

        .btn {
            display:inline-flex; align-items:center; justify-content:center; gap:.5rem; width:100%;
            padding:.85rem 1.1rem; border:0; border-radius:14px; cursor:pointer; text-decoration:none;
            font-family:inherit; font-size:1rem; font-weight:600; color:#fff;
            transition:filter .15s;
        }
        .btn:hover { transform:translateY(-2px); }
        .btn:focus-visible, .back-link:focus-visible { outline:3px solid #8fd3b8; outline-offset:2px; }
        .btn-primary { background:linear-gradient(135deg,var(--green-900),var(--green-700)); }
        .btn-primary:hover { filter:brightness(1.04); }
        .btn-reset {
            background:linear-gradient(135deg,#c53030,#e25555); color:#fff; border:0;
            font-weight:600; margin-top:1rem;
        }
        .btn-reset:hover { filter:brightness(1.05); }
        .reset-hint { color:var(--muted); font-size:.85rem; text-align:center; margin-top:.5rem; line-height:1.6; }
        .btn-danger  { background:linear-gradient(135deg,#c53030,#e25555); }
        .btn-danger:hover { filter:brightness(1.05); }
        .btn-ghost   { background:#fff; color:var(--green-900); border:1.5px solid var(--line); font-weight:500; }
        .btn-ghost:hover { border-color:var(--green-700); }
        .btn-sm { width:auto; padding:.5rem .95rem; font-size:.88rem; border-radius:10px; }

        .status-badge { display:inline-flex; align-items:center; gap:.5rem; padding:.4rem 1rem; border-radius:999px; font-size:.92rem; font-weight:600; }
        .status-active   { background:#c6f6d5; color:#22543d; }
        .status-inactive { background:#fed7d7; color:#742a2a; }
        .panel p.note { margin-top:.9rem; color:var(--muted); font-size:.9rem; line-height:1.6; }

        .section-title { font-size:1rem; font-weight:600; margin:1.5rem 0 .25rem; color:var(--danger); }
        .section-hint  { font-size:.85rem; color:var(--muted); margin-bottom:.9rem; }
        .stack { display:grid; gap:.75rem; }

        .back-link { display:inline-flex; align-items:center; gap:.4rem; margin-top:1.25rem; color:var(--muted); text-decoration:none; font-size:.9rem; }
        .back-link:hover { color:var(--green-900); }
        .back-btn { background:none; border:0; cursor:pointer; font-family:inherit; padding:0; }
        .back-form { margin:0; }

        @media (max-width:480px) {
            .container { padding:1.75rem 1.25rem; border-radius:1.25rem; }
            .header h1 { font-size:1.35rem; }
            .secret-key { font-size:1rem; }
        }
        @media (prefers-reduced-motion:reduce) { .btn, .otp-input { transition:none; } .btn:hover { transform:none; } }
    </style>
</head>
<body>
<main class="container">
    <header class="header">
        <div class="icon-wrap" aria-hidden="true"><i class="fas fa-shield-alt"></i></div>
        <h1>การยืนยันตัวตนสองขั้นตอน (2FA)</h1>
        <p>Google Authenticator / Microsoft Authenticator</p>
    </header>

    <?php if ($error !== ''): ?>
        <div class="alert alert-error" role="alert" id="formError">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i><span><?= e($error) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($success !== ''): ?>
        <div class="alert alert-success" role="status">
            <i class="fas fa-check-circle" aria-hidden="true"></i><span><?= e($success) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($notice !== ''): ?>
        <div class="alert alert-error" role="status">
            <i class="fas fa-redo-alt" aria-hidden="true"></i><span><?= e($notice) ?></span>
        </div>
    <?php endif; ?>

<?php if ($state === 'enabled'): ?>
    <!-- ===== 2FA เปิดใช้งานอยู่ ===== -->
    <section class="panel">
        <span class="status-badge status-active"><i class="fas fa-check-circle" aria-hidden="true"></i> เปิดใช้งาน 2FA อยู่</span>
        <p class="note">การเข้าสู่ระบบต้องกรอกรหัส 6 หลักจากแอป Authenticator ทุกครั้ง</p>
    </section>

    <a href="<?= e($redirect_default) ?>" class="btn btn-primary"><i class="fas fa-home" aria-hidden="true"></i> กลับหน้าหลัก</a>

    <h2 class="section-title">ปิดใช้งาน 2FA</h2>
    <p class="section-hint">การปิดจะทำให้บัญชีเหลือการป้องกันชั้นเดียว กรอกรหัสปัจจุบันจากแอปเพื่อยืนยัน</p>
    <form method="post" id="disableForm" class="stack" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="disable_2fa">
        <div class="field">
            <label for="otp_code">รหัส 6 หลักจากแอป Authenticator</label>
            <input type="text" name="otp_code" id="otp_code" class="otp-input" maxlength="6"
                   placeholder="000000" inputmode="numeric" pattern="[0-9]{6}"
                   autocomplete="one-time-code" required>
        </div>
        <button type="submit" class="btn btn-danger"><i class="fas fa-toggle-off" aria-hidden="true"></i> ปิดใช้งาน 2FA</button>
    </form>

<?php elseif ($state === 'disabled'): ?>
    <!-- ===== เพิ่งปิด 2FA สำเร็จ ===== -->
    <section class="panel">
        <span class="status-badge status-inactive"><i class="fas fa-toggle-off" aria-hidden="true"></i> ปิดใช้งาน 2FA แล้ว</span>
        <p class="note">บัญชีของคุณไม่มีการป้องกันสองชั้นแล้ว หากต้องการเปิดใช้งานใหม่ ให้โหลดหน้านี้อีกครั้ง</p>
    </section>
    <a href="setup_2fa.php" class="btn btn-ghost"><i class="fas fa-shield-alt" aria-hidden="true"></i> เปิดใช้งาน 2FA อีกครั้ง</a>

<?php else: ?>
    <!-- ===== ติดตั้ง 2FA ===== -->
    <ol class="steps">
        <li><span>ติดตั้งแอป <strong>Google Authenticator</strong> บนมือถือ (ใช้โปรแกรมเดียวกันนี้ได้กับทุกบัญชี)</span></li>
        <li><span>เปิดแอป กดปุ่ม <strong>+ เพิ่มบัญชี</strong> เลือก <strong>“สแกน QR Code”</strong> แล้วส่องไปที่ QR ด้านล่าง (ถือมือถือนิ่ง ๆ ให้ QR อยู่กลางจอ ห่างประมาณ 15–30 ซม.)</span></li>
        <li><span>แอปจะเพิ่มบัญชี <strong>SOH-Tea-Na-Admin</strong> ให้อัตโนมัติ จากนั้นกรอกรหัส 6 หลักที่แอปแสดงในช่องด้านล่าง แล้วกด <strong>ยืนยันและบันทึก</strong></span></li>
    </ol>

    <section class="panel" aria-label="QR Code สำหรับตั้งค่า 2FA">
        <div class="qr-frame" id="qrFrame" data-uri="<?= e($otpauth_uri) ?>">
            <img class="qr-image hidden" id="qrImage" alt="QR Code สำหรับตั้งค่า 2FA ให้สแกนด้วย Google Authenticator">
            <canvas id="qrCanvas" role="img" aria-label="QR Code สำหรับตั้งค่า 2FA"></canvas>
            <p class="qr-fallback hidden" id="qrError">สร้าง QR Code ไม่สำเร็จ กรุณากรอกรหัสลับด้านล่างด้วยตนเอง</p>
        </div>
        <noscript><p class="qr-fallback">ต้องเปิด JavaScript เพื่อแสดง QR Code หรือกรอกรหัสลับด้านล่างแทน</p></noscript>

        <p class="secret-label">สแกนไม่ได้? ใน Google Authenticator เลือก “กรอกรหัสตั้งค่าด้วยตนเอง” แล้วใส่ชื่อบัญชีว่า <strong>SOH-Tea-Na-Admin</strong> และกรอกรหัสลับนี้ (ประเภท: ตามเวลา / Time-based)</p>
        <div class="secret-key" id="secretKey" data-secret="<?= e($setup_secret) ?>"><?= e($secret_spaced) ?></div>

        <div class="panel-actions">
            <button type="button" class="btn btn-ghost btn-sm" id="copySecret"><i class="far fa-copy" aria-hidden="true"></i> คัดลอกรหัสลับ</button>
            <a class="btn btn-ghost btn-sm" href="<?= e($otpauth_uri) ?>"><i class="fas fa-mobile-alt" aria-hidden="true"></i> เปิดในแอป (มือถือเครื่องนี้)</a>
        </div>

        <form method="post" id="regenForm">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="regenerate_secret">
            <button type="submit" class="btn btn-reset" id="btnResetQr"><i class="fas fa-redo-alt" aria-hidden="true"></i> สแกน QR ไม่ติด? ขอ QR Code ใหม่ (Reset)</button>
        </form>
        <p class="reset-hint">กดปุ่มนี้เมื่อสแกน QR ไม่ผ่าน หรือต้องการเริ่มผูกแอปใหม่ — ระบบจะสร้าง QR ชุดใหม่ให้ทันที (QR เดิมใช้ไม่ได้แล้ว ต้องลบบัญชีเก่าในแอป Authenticator ด้วย)</p>
    </section>

    <form method="post" id="verifyForm" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="verify_setup">
        <div class="field">
            <label for="otp_code">รหัส 6 หลักจากแอป Authenticator</label>
            <input type="text" name="otp_code" id="otp_code" class="otp-input" maxlength="6"
                   placeholder="000000" inputmode="numeric" pattern="[0-9]{6}"
                   autocomplete="one-time-code" required>
        </div>
        <button type="submit" class="btn btn-primary"><i class="fas fa-check-circle" aria-hidden="true"></i> ยืนยันและบันทึก</button>
    </form>
<?php endif; ?>

    <?php if ($is_forced_setup): ?>
        <form method="post" action="login.php" class="back-form">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="cancel_setup">
            <button type="submit" class="back-link back-btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> ยกเลิกและกลับไปหน้าเข้าสู่ระบบ</button>
        </form>
    <?php else: ?>
        <a href="<?= e($redirect_default) ?>" class="back-link"><i class="fas fa-arrow-left" aria-hidden="true"></i> กลับหน้าหลัก</a>
    <?php endif; ?>
</main>

<?php if ($state === 'setup'): ?>
<!-- โหลดไลบรารี QR แบบปกติ (ห้าม defer) และวางไว้ก่อนสคริปต์วาด QR เพื่อให้ตัวแปร qrcode พร้อมใช้แน่นอน -->
<script src="<?= e($QR_LIB_URL) ?>"></script>
<?php endif; ?>

<script nonce="<?= e($csp_nonce) ?>">
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    /* ---------- สถานะกำลังดำเนินการ: ปิดปุ่มทันทีเมื่อส่งฟอร์ม (ลดอาการเหมือนค้าง/กดซ้ำ) ---------- */
    ['verifyForm','disableForm','regenForm'].forEach(function (fid) {
        var f = document.getElementById(fid);
        if (!f) return;
        f.addEventListener('submit', function () {
            var btn = f.querySelector('button[type="submit"]');
            if (btn && !btn.disabled) {
                btn.disabled = true;
                btn.dataset.orig = btn.innerHTML;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> กำลังดำเนินการ…';
            }
        });
    });

    /* ---------- ช่อง OTP: รับเฉพาะตัวเลข 6 หลัก ---------- */
    var otp = document.getElementById('otp_code');
    if (otp) {
        otp.addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '').slice(0, 6);
        });
        otp.focus();
    }

    /* ---------- ยืนยันก่อนทำรายการสำคัญ ---------- */
    function confirmAction(opts, onConfirm) {
        if (window.Swal) {
            Swal.fire({
                icon: 'warning', title: opts.title, text: opts.text,
                showCancelButton: true, focusCancel: true,
                confirmButtonText: opts.ok, cancelButtonText: 'ยกเลิก',
                confirmButtonColor: opts.color || '#1a7a5a'
            }).then(function (r) { if (r.isConfirmed) onConfirm(); });
        } else if (window.confirm(opts.title + '\n' + opts.text)) {
            onConfirm();
        }
    }

    var disableForm = document.getElementById('disableForm');
    if (disableForm) {
        disableForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            if (!disableForm.reportValidity()) return;
            confirmAction({
                title: 'ปิดใช้งาน 2FA?',
                text: 'การปิดจะทำให้บัญชีของคุณไม่ปลอดภัย',
                ok: 'ปิดใช้งาน', color: '#c53030'
            }, function () { disableForm.submit(); });
        });
    }

    var regenForm = document.getElementById('regenForm');
    if (regenForm) {
        regenForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            confirmAction({
                title: 'ขอ QR Code ใหม่?',
                text: 'ระบบจะสร้างรหัสลับและ QR ชุดใหม่ให้ — QR เดิมและบัญชีที่เพิ่มในแอปไว้แล้วจะใช้ไม่ได้ ต้องสแกน QR ใหม่และลบบัญชีเก่าในแอปทิ้ง',
                ok: 'ขอ QR ใหม่'
            }, function () { regenForm.submit(); });
        });
    }

    /* ---------- QR Code (สร้างในเบราว์เซอร์ ไม่ส่งข้อมูลออกนอกระบบ) ----------
       ไลบรารีถูกโหลดแบบปกติ (ไม่มี defer) ไว้ก่อนสคริปต์นี้ จึงควรพร้อมทันที
       ถ้ายังไม่พร้อม (แคช/เครือข่าย) โค้ดจะรอสูงสุด ~5 วินาที
       แล้วลองโหลดซ้ำจากพาธสัมบูรณ์ของเว็บรูทให้อัตโนมัติ */
    var frame  = document.getElementById('qrFrame');
    var canvas = document.getElementById('qrCanvas');
    var qrImg  = document.getElementById('qrImage');
    if (frame && canvas) {
        var showError = function () {
            canvas.classList.add('hidden');
            if (qrImg) qrImg.classList.add('hidden');
            var errEl = document.getElementById('qrError');
            if (errEl) errEl.classList.remove('hidden');
        };
        var showQrImage = function () {
            // หลังวาด canvas เสร็จ สำเนาภาพเป็น <img> (data-URI PNG) ให้ผู้ใช้เห็นเป็น "รูป QR" ชัดเจน
            // (ใช้ canvas.toDataURL มาตรฐานแทน createDataURL ของไลบรารี ซึ่งต้องพึ่ง canvas ภายในไลบรารีเอง)
            if (typeof canvas.toDataURL !== 'function') throw new Error('toDataURL unavailable');
            qrImg.src = canvas.toDataURL('image/png');
            qrImg.classList.remove('hidden');
            canvas.classList.add('hidden');        // ใช้รูปเป็นหลัก, canvas สำรองไว้เท่านั้น
        };
        var drawQr = function () {
            var qr = qrcode(0, 'M');
            qr.addData(frame.getAttribute('data-uri'));
            qr.make();

            var count = qr.getModuleCount(), quiet = 4;
            var total = count + quiet * 2;
            var scale = Math.max(6, Math.floor(720 / total));   // วาดใหญ่พอให้มือถือสแกนง่าย
            canvas.width = canvas.height = total * scale;

            var ctx = canvas.getContext('2d');
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.fillStyle = '#000000';
            for (var r = 0; r < count; r++) {
                for (var c = 0; c < count; c++) {
                    if (qr.isDark(r, c)) ctx.fillRect((c + quiet) * scale, (r + quiet) * scale, scale, scale);
                }
            }

            // แปลงภาพเป็นรูป <img> ให้เห็นชัด (ถ้าไม่ได้ให้คง canvas ไว้ตามเดิม ไม่ต้องถือว่าผิดพลาด)
            if (qrImg) {
                try { showQrImage(); } catch (e) { /* คงแสดง canvas สำรองไว้ */ }
            }
        };
        var waitForQrLib = function (attemptsLeft, retried) {
            if (typeof qrcode === 'function') {
                try { drawQr(); } catch (e) { showError(); }
                return;
            }
            if (attemptsLeft <= 0) {
                if (!retried) {
                    // ลองโหลดซ้ำจากพาธสัมบูรณ์ของเว็บรูท (ครอบคลุมทั้งโฮสต์ที่ root และใต้โฟลเดอร์ย่อย)
                    var s = document.createElement('script');
                    s.src = '/assets/js/qrcode.min.js';
                    s.onload = function () { waitForQrLib(20, true); };
                    s.onerror = function () {
                        var s2 = document.createElement('script');
                        s2.src = 'assets/js/qrcode.min.js';
                        s2.onload = function () { waitForQrLib(20, true); };
                        s2.onerror = showError;
                        document.head.appendChild(s2);
                    };
                    document.head.appendChild(s);
                    return;
                }
                showError();
                return;
            }
            setTimeout(function () { waitForQrLib(attemptsLeft - 1, retried); }, 100);
        };
        waitForQrLib(50, false);
    }

    /* ---------- คัดลอกรหัสลับ ---------- */
    var copyBtn = document.getElementById('copySecret');
    var secretEl = document.getElementById('secretKey');
    if (copyBtn && secretEl) {
        copyBtn.addEventListener('click', function () {
            var text = secretEl.getAttribute('data-secret') || '';
            var done = function (ok) {
                copyBtn.innerHTML = ok
                    ? '<i class="fas fa-check" aria-hidden="true"></i> คัดลอกแล้ว'
                    : '<i class="fas fa-times" aria-hidden="true"></i> คัดลอกไม่สำเร็จ';
                setTimeout(function () {
                    copyBtn.innerHTML = '<i class="far fa-copy" aria-hidden="true"></i> คัดลอกรหัสลับ';
                }, 2000);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); });
            } else {
                var range = document.createRange(); range.selectNodeContents(secretEl);
                var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(range);
                try { done(document.execCommand('copy')); } catch (e) { done(false); }
            }
        });
    }

    /* ---------- เลื่อน/โฟกัสไปที่ข้อความผิดพลาดเพื่อผู้ใช้โปรแกรมอ่านหน้าจอ ---------- */
    var errBox = document.getElementById('formError');
    if (errBox) { errBox.setAttribute('tabindex', '-1'); }
});
</script>
</body>
</html>