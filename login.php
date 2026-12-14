<?php
/**
 * login.php — เข้าสู่ระบบ (เจ้าหน้าที่ / ประชาชน) + ยืนยัน 2FA (TOTP)
 *
 * ทำงานร่วมกับ  setup_2fa.php  และ  otp_auth.php
 *
 * จุดเปลี่ยนสำคัญจากเวอร์ชันเดิม
 *  1. บัญชีที่ยังไม่มี 2FA จะ "ยังไม่ถือว่าล็อกอิน" (logged_in = false) จนกว่าจะตั้งค่า 2FA เสร็จ
 *     (เดิมตั้ง logged_in = true ทันที ผู้ใช้เปิด main.php ข้ามการตั้งค่า 2FA ได้)
 *  2. ไม่รีเซ็ต failed_login ตอนรหัสผ่านถูก (เดิมทำให้เดารหัส 2FA ได้ไม่จำกัด) แต่รีเซ็ตเมื่อล็อกอินครบทุกขั้นตอน
 *  3. 2FA ผิดนับเข้าการล็อกบัญชีทั้งเจ้าหน้าที่และประชาชน (DB-based), pending 2FA หมดอายุใน 5 นาที
 *  4. กันใช้รหัส TOTP ซ้ำ (replay) ด้วย totp_last_counter + verifyTOTPCounter()
 *  5. ไม่เปิดเผยสถานะบัญชีก่อนตรวจรหัสผ่าน, ป้องกัน timing ตอนไม่พบอีเมล, rehash รหัสผ่านอัตโนมัติ
 *  6. CSP แบบ nonce, no-store, cookie/session ตรงกับ setup_2fa.php, ล้างข้อมูล session เดิมก่อนล็อกอินใหม่
 *  7. กัน Open Redirect ตรวจซ้ำทุกจุดก่อนใช้งาน (ฟังก์ชันเดียวกับ setup_2fa.php)
 */

/* ============================================================
   0) Session + Security headers
   ============================================================ */
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.gc_maxlifetime', '7200');   // ให้ตรงกับอายุคุกกี้ ไม่เช่นนั้นเซสชันถูกลบก่อนเวลา

session_set_cookie_params([
    'lifetime' => 7200,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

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
        . "script-src 'self' 'nonce-{$csp_nonce}'; "
        . "style-src 'self' 'nonce-{$csp_nonce}' https://cdnjs.cloudflare.com https://fonts.googleapis.com; "
        . "font-src 'self' https://cdnjs.cloudflare.com https://fonts.gstatic.com; "
        . "img-src 'self' data:; "
        . "connect-src 'self'; "
        . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'"
    );
}

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/otp_auth.php';   // TOTP: verifyTOTPCounter()
$pdo = getDBConnection();

const LOGIN_MAX_ATTEMPTS = 5;
const LOGIN_LOCK_SEC     = 900;   // 15 นาที
const PENDING_2FA_TTL    = 300;   // 5 นาที

/* ============================================================
   1) Helpers
   ============================================================ */
function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** ป้องกัน Open Redirect — ต้องเหมือนใน setup_2fa.php */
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

function normalizeRole($value): string
{
    return $value === 'citizen' ? 'citizen' : 'staff';
}

function dashboardFor(string $role): string
{
    return $role === 'admin' ? 'page/admin/main_admin.php' : 'main.php';
}

/* ใช้หน้า Login ของ EDS เป็นทางเข้าเจ้าหน้าที่เพียงทางเดียวหรือไม่
   (ต้องเปิดทั้ง USE_SSO_REDIRECT และ USE_CENTRAL_AUTH ใน .env) */
function ssoOnlyEnabled(): bool
{
    return defined('USE_SSO_REDIRECT') && USE_SSO_REDIRECT
        && defined('USE_CENTRAL_AUTH') && USE_CENTRAL_AUTH;
}

/** สร้าง sso_state + (ถ้ามี) เก็บ return_to แล้วส่งไปหน้า Login ของ EDS
 *  คืนค่า true เมื่อส่ง redirect สำเร็จ (ผู้เรียกต้อง exit ทันที) */
function ssoRedirectToEds(string $return_to): bool
{
    $ssoReturn = defined('SSO_RETURN_URL') ? (string)SSO_RETURN_URL : '';
    $p = $ssoReturn !== '' ? parse_url($ssoReturn) : false;
    $hostOk = $p && !empty($p['host'])
        && in_array(strtolower((string)$p['host']), ['www.thephadho.com', 'thephadho.com', 'localhost', '127.0.0.1'], true)
        && preg_match('#auth_callback\.php$#', (string)($p['path'] ?? '')) === 1
        && (strtolower((string)($p['scheme'] ?? '')) === 'https'
            || (in_array(strtolower((string)$p['host']), ['localhost', '127.0.0.1'], true)
                && strtolower((string)($p['scheme'] ?? '')) === 'http'));
    if (!$hostOk || !defined('CENTRAL_AUTH_URL') || (string)CENTRAL_AUTH_URL === '') {
        return false;
    }
    if ($return_to !== '') {
        $_SESSION['return_to'] = $return_to;
    }
    // ใช้ state เดิมในช่วงสั้น ๆ (5 นาที) แทนการสร้างใหม่ทุกครั้งที่เปิด login.php
    // กันเคสผู้ใช้เปิด/รีเฟรชหน้า login ระหว่างอยู่ EDS แล้ว state เดิมถูกทับจน callback ไม่ตรง
    $state = (string)($_SESSION['sso_state'] ?? '');
    $stateAt = (int)($_SESSION['sso_state_at'] ?? 0);
    if (!preg_match('/^[a-f0-9]{64}$/', $state) || $stateAt === 0 || (time() - $stateAt) > 300) {
        $state = bin2hex(random_bytes(32));
        $_SESSION['sso_state'] = $state;
        $_SESSION['sso_state_at'] = time();
    }
    $sep = (strpos((string)CENTRAL_AUTH_URL, '?') === false) ? '?' : '&';
    header('Location: ' . (string)CENTRAL_AUTH_URL . $sep
        . 'sso_return=' . urlencode($ssoReturn) . '&sso_state=' . urlencode($state));
    return true;
}

/** ล้างข้อมูลตัวตน/สิทธิ์ของเซสชันเดิม กันข้อมูลบัญชีก่อนหน้าค้างข้ามผู้ใช้ */
function clearAuthSession(): void
{
    $keys = [
        'user_id','user_name','user_email','user_role','user_type','user_hospcode','hospcode',
    'm_web','m_doc','m_eoc','m_eve','m_rep','m_set','m_par','m_tcis','central_auth','central_user_id','auth_source',
        'person_id','person_idcard','person_mobile','person_name',
        'logged_in','last_activity','login_time','login_success','visitor','visitor_message',
        'force_2fa_setup','show_2fa_prompt','pending_2fa_secret',
        'pending_2fa','pending_2fa_at','awaiting_2fa','return_to','flash_success','flash_error','flash_error_at','login_error','sso_state','sso_state_at',
    ];
    foreach ($keys as $k) unset($_SESSION[$k]);
}

/** ตั้งข้อความผิดพลาดสำหรับแสดงครั้งเดียวบนหน้าเว็บหลัก (หมดอายุใน 60 วินาที)
 *  ใช้ flash_error เพียงตัวเดียว กันข้อความเก่าค้าง/ซ้ำหลังล็อกอินสำเร็จ */
function setAuthFlashError(string $message): void
{
    $_SESSION['flash_error'] = $message;
    $_SESSION['flash_error_at'] = time();
    unset($_SESSION['login_error']);
}

/* ---------- Rate-limit (ระดับเซสชัน) ---------- */
function lockRemaining(): int
{
    if ((int)($_SESSION['login_attempts'] ?? 0) >= LOGIN_MAX_ATTEMPTS) {
        $elapsed = time() - (int)($_SESSION['last_attempt_time'] ?? 0);
        if ($elapsed < LOGIN_LOCK_SEC) {
            return LOGIN_LOCK_SEC - $elapsed;
        }
        $_SESSION['login_attempts'] = 0;
    }
    return 0;
}

function registerFailure(): void
{
    $_SESSION['login_attempts']    = (int)($_SESSION['login_attempts'] ?? 0) + 1;
    $_SESSION['last_attempt_time'] = time();
}

function lockMessage(int $seconds, string $what = 'ล็อกอิน'): string
{
    return "พยายาม{$what}มากเกินไป กรุณารอ " . (int)ceil($seconds / 60) . ' นาที';
}

/* ---------- ฐานข้อมูล ---------- */
function columnExists(PDO $pdo, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) return $cache[$key];
    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c"
        );
        $stmt->execute(['t' => $table, 'c' => $column]);
        return $cache[$key] = ((int)$stmt->fetchColumn() > 0);
    } catch (Exception $ex) {
        return $cache[$key] = false;
    }
}

function tableExists(PDO $pdo, string $table): bool
{
    static $cache = [];
    if (array_key_exists($table, $cache)) return $cache[$table];
    try {
        $pdo->query("SELECT 1 FROM `{$table}` LIMIT 1");
        return $cache[$table] = true;
    } catch (PDOException $ex) {
        return $cache[$table] = false;
    }
}

function addColumnIfMissing(PDO $pdo, string $table, string $column, string $ddl): void
{
    if (columnExists($pdo, $table, $column)) return;
    try {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN {$column} {$ddl}");
    } catch (Exception $ex) {
        error_log("Add {$column} to {$table} failed: " . $ex->getMessage());
    }
}

/**
 * ตรวจ/สร้างโครงสร้างตารางที่ 2FA ต้องใช้ — รันครั้งเดียวต่อเซสชัน
 * (แนะนำให้ย้ายไปเป็น migration ครั้งเดียว แล้วเอา DDL ออกจากเส้นทางของคำขอ)
 */
function ensureSchemaOnce(PDO $pdo): void
{
    if (!empty($_SESSION['schema_checked'])) return;

    $pdo->exec("CREATE TABLE IF NOT EXISTS person (
        id INT AUTO_INCREMENT PRIMARY KEY,
        fullname VARCHAR(255) NOT NULL,
        idcard VARCHAR(20) NOT NULL UNIQUE,
        mobile VARCHAR(20) NOT NULL,
        hospcode VARCHAR(50) DEFAULT NULL,
        google_auth_secret VARCHAR(255) DEFAULT NULL,
        totp_last_counter BIGINT DEFAULT NULL,
        failed_login INT NOT NULL DEFAULT 0,
        locked_until DATETIME DEFAULT NULL,
        status VARCHAR(50) DEFAULT 'active',
        create_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        d_update TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS eoc_pop_person (
        id INT AUTO_INCREMENT PRIMARY KEY,
        idcard VARCHAR(20) NOT NULL UNIQUE,
        login_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    addColumnIfMissing($pdo, 'person', 'google_auth_secret', 'VARCHAR(255) DEFAULT NULL');
    addColumnIfMissing($pdo, 'person', 'totp_last_counter',  'BIGINT DEFAULT NULL');
    addColumnIfMissing($pdo, 'person', 'failed_login',       'INT NOT NULL DEFAULT 0');
    addColumnIfMissing($pdo, 'person', 'locked_until',       'DATETIME DEFAULT NULL');

    if (tableExists($pdo, 'users')) {
        addColumnIfMissing($pdo, 'users', 'google_auth_secret', 'VARCHAR(255) DEFAULT NULL');
        addColumnIfMissing($pdo, 'users', 'totp_last_counter',  'BIGINT DEFAULT NULL');
    }
    $_SESSION['schema_checked'] = true;
}

function logLoginAttempt($user_id, string $status, string $ip): void
{
    global $pdo;
    if (!tableExists($pdo, 'login_attempts')) return;
    try {
        $pdo->prepare("INSERT INTO login_attempts (user_id, attempt_status, ip_address, user_agent) VALUES (?, ?, ?, ?)")
            ->execute([$user_id, $status, $ip, substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255)]);
    } catch (PDOException $ex) {
        error_log('Login attempt logging failed: ' . $ex->getMessage());
    }
}

/**
 * โหมดฐานกลาง (แบบที่ 1): อ่านผู้ใช้จาก thephad_eds.users โดยตรง
 * - แปลง status_active ('yes'/'no') และสิทธิ์ m_* (ข้อความ) ให้ตรงรูปแบบ Session เดิม
 * - ใช้ secret จากคอลัมน์กลาง twofa_secret (เปิดเมื่อ twofa_enabled=1 และมี secret)
 * - เปิดสิทธิ์เว็บเฉพาะเมื่อ m_web = 1 เท่านั้น (ตรวจหลังรหัสผ่านถูกแล้ว)
 * คืนค่า null เมื่อปิดโหมดนี้/เชื่อมต่อไม่ได้/ไม่พบผู้ใช้ (ผู้เรียกต้อง fallback ไปตารางเดิมอย่างปลอดภัย)
 */
function fetchCentralStaffUser(PDO $pdo, string $email): ?array
{
    if (!function_exists('useCentralAuth') || !useCentralAuth()) {
        return null;
    }
    $authPdo = getCentralAuthConnection();
    if ($authPdo === null) {
        return null;
    }
    $table = defined('AUTH_DB_TABLE') ? (string)AUTH_DB_TABLE : 'users';
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return null;
    }
    try {
        $stmt = $authPdo->prepare(
            "SELECT id, name, email, password, hospcode,
                    twofa_secret, twofa_enabled,
                    status_user, status_active, is_active,
                    m_doc, m_eoc, m_eve, m_rep, m_set, m_par, m_tcis, m_web, m_smi,
                    failed_logins, locked_until
             FROM `{$table}`
             WHERE email = :email AND status_user IN ('admin','user','staff')
             LIMIT 1"
        );
        $stmt->execute(['email' => $email]);
        $u = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            return null;
        }
        // แปลงให้ตรงรูปแบบที่ handleStaffLogin/startSecondFactor คาดหวัง
        $intPerm = static function ($v): int { return (int)trim((string)($v ?? '0')); };
        $perms = [];
        foreach (['m_web','m_doc','m_eoc','m_eve','m_rep','m_set','m_par','m_tcis'] as $p) {
            $perms[$p] = $intPerm($u[$p] ?? 0);
        }
        // 2FA กลาง: ถือว่ามี secret เมื่อเปิดใช้งานและมีค่า secret จริง
        $centralSecret = trim((string)($u['twofa_secret'] ?? ''));
        $hasCentral2fa = ((int)($u['twofa_enabled'] ?? 0) === 1) && $centralSecret !== '';

        return [
            'id' => $u['id'],
            'name' => (string)($u['name'] ?? ''),
            'email' => (string)($u['email'] ?? $email),
            'password' => (string)($u['password'] ?? ''),
            'hospcode' => (string)($u['hospcode'] ?? ''),
            'google_auth_secret' => $hasCentral2fa ? $centralSecret : '',
            'status_user' => (string)($u['status_user'] ?? 'staff'),
            // status_active ฝั่งกลางเป็น enum 'yes'/'no' -> แปลงเป็น 1/0 ให้โค้ดเดิมใช้ต่อได้
            'status_active' => (strtolower(trim((string)($u['status_active'] ?? 'no'))) === 'yes') ? 1 : 0,
            'is_active' => (int)($u['is_active'] ?? 0),
            'failed_login' => (int)($u['failed_logins'] ?? 0),
            'locked_until' => $u['locked_until'] ?? null,
            'central_auth' => true,
            'central_m_web' => $perms['m_web'],
            'perms' => $perms,
        ];
    } catch (PDOException $ex) {
        error_log('Central staff lookup failed: ' . $ex->getCode());
        return null;
    }
}

/** นับความล้มเหลว (รหัสผ่านหรือ 2FA ผิด) และล็อกบัญชีเมื่อครบ 5 ครั้ง — ใช้ทั้ง users และ person
 *  หมายเหตุ: โหมดฐานกลางจะไม่เรียกฟังก์ชันนี้กับตารางกลาง (อ่านอย่างเดียวในช่วงแรก)
 *  การล็อกบัญชีกลางให้เป็นหน้าที่ของระบบกลางเอง การนับฝั่งเว็บนี้ใช้เฉพาะ session เท่านั้น */
function registerAccountFailure(PDO $pdo, string $table, $id): void
{
    if (!in_array($table, ['users', 'person'], true)) return;
    try {
        $pdo->prepare("UPDATE `{$table}` SET failed_login = COALESCE(failed_login,0) + 1 WHERE id = :id")
            ->execute(['id' => $id]);
        $pdo->prepare("UPDATE `{$table}` SET locked_until = :lu WHERE id = :id AND failed_login >= :max")
            ->execute(['lu' => date('Y-m-d H:i:s', time() + LOGIN_LOCK_SEC), 'id' => $id, 'max' => LOGIN_MAX_ATTEMPTS]);
    } catch (PDOException $ex) {
        error_log('Update failed_login error: ' . $ex->getMessage());
    }
}

function resetAccountFailures(PDO $pdo, string $table, $id): void
{
    if (!in_array($table, ['users', 'person'], true)) return;
    try {
        $pdo->prepare("UPDATE `{$table}` SET failed_login = 0, locked_until = NULL WHERE id = :id")
            ->execute(['id' => $id]);
    } catch (PDOException $ex) {
        error_log('Reset failed_login error: ' . $ex->getMessage());
    }
}

/* ============================================================
   2) ขั้นตอนล็อกอิน (ตรวจรหัสผ่าน / ข้อมูลประชาชน)
   ============================================================ */

/** เริ่มขั้นตอนถัดไปหลังรหัสผ่านถูก: ไปตั้งค่า 2FA ครั้งแรก หรือรอยืนยันรหัส 2FA */
function startSecondFactor(array $identity, bool $hasSecret, string $return_to, string $ip, $logId): void
{
    session_regenerate_id(true);
    clearAuthSession();
    rotateCsrf();
    $_SESSION['login_attempts'] = 0;

    if (!$hasSecret) {
        /* ครั้งแรก: ยังไม่ถือว่าล็อกอิน (logged_in = false) จนกว่า setup_2fa.php จะยืนยันรหัสสำเร็จ */
        foreach ($identity['session'] as $k => $v) $_SESSION[$k] = $v;
        $_SESSION['logged_in']       = false;
        $_SESSION['force_2fa_setup'] = true;
        $_SESSION['show_2fa_prompt'] = true;
        $_SESSION['login_success']   = false;
        $_SESSION['return_to']       = $return_to;
        logLoginAttempt($logId, 'success', $ip);
        header('Location: setup_2fa.php');
        exit;
    }

    $_SESSION['pending_2fa']    = $identity['pending'];
    $_SESSION['pending_2fa_at'] = time();
    $_SESSION['awaiting_2fa']   = true;
    $_SESSION['logged_in']      = false;
    $_SESSION['login_success']  = false;
    $_SESSION['return_to']      = $return_to;
    // ประชาชนต้องรอกรอก 2FA ที่ฟอร์มประชาชน (?citizen=1) เสมอ
    $isCitizenPending = (($identity['pending']['entity_type'] ?? '') === 'citizen');
    header('Location: login.php' . ($isCitizenPending ? '?citizen=1' : ''));
    exit;
}

function handleStaffLogin(PDO $pdo, string $return_to): string
{
    $email    = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $ip       = $_SERVER['REMOTE_ADDR'] ?? '';
    $generic  = 'อีเมลหรือรหัสผ่านไม่ถูกต้อง';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        registerFailure();
        return 'รูปแบบอีเมลไม่ถูกต้อง';
    }
    if ($password === '') {
        registerFailure();
        return 'กรุณากรอกรหัสผ่าน';
    }

    // โหมดฐานกลาง (แบบที่ 1): อ่านผู้ใช้จาก thephad_eds.users โดยตรงเมื่อเปิดสวิตช์
    // ถ้าเปิดโหมดนี้แล้ว "ต้อง" ใช้ฐานกลางเท่านั้น ไม่ fallback ไปตาราง users เดิม (กันบัญชีซ้ำสองแหล่ง)
    $centralMode = function_exists('useCentralAuth') && useCentralAuth();
    $centralUser = null;
    if ($centralMode) {
        $centralUser = fetchCentralStaffUser($pdo, $email);
        if (!$centralUser) {
            password_hash($password, PASSWORD_DEFAULT); // timing ให้ใกล้เคียงกรณีพบบัญชี (เหมือนเคสปกติ)
            registerFailure();
            logLoginAttempt(0, 'failed', $ip);
            return $generic;
        }
        $user = $centralUser;
    } else {
        $stmt = $pdo->prepare("
            SELECT id, name, email, password, hospcode, google_auth_secret,
                   status_user, status_active, is_active,
                   m_web, m_doc, m_eoc, m_eve, m_rep, m_set, m_par, m_tcis,
                   failed_login, locked_until
            FROM users
            WHERE email = :email AND status_user IN ('admin','user','staff')
            LIMIT 1
        ");
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$user) {
        password_hash($password, PASSWORD_DEFAULT);   // ใช้เวลาใกล้เคียงกรณีพบอีเมล ลดการเดาว่ามีอีเมลนี้หรือไม่
        registerFailure();
        logLoginAttempt(0, 'failed', $ip);
        return $generic;
    }

    /* ล็อกอยู่? (ล็อกหมดอายุแล้วให้เริ่มนับใหม่) — โหมดฐานกลางอ่านอย่างเดียว ไม่เขียนทับฐานกลาง */
    if (!empty($user['locked_until'])) {
        $until = strtotime($user['locked_until']);
        if ($until !== false && $until > time()) {
            return 'บัญชีนี้ถูกล็อกชั่วคราว กรุณารออีก ' . (int)ceil(($until - time()) / 60) . ' นาที';
        }
        if (!$centralMode) {
            resetAccountFailures($pdo, 'users', $user['id']);
        }
    }

    if (!password_verify($password, (string)$user['password'])) {
        registerFailure();
        if (!$centralMode) {
            registerAccountFailure($pdo, 'users', $user['id']);
        }
        logLoginAttempt($user['id'], 'failed', $ip);
        return $generic;
    }

    /* รหัสผ่านถูกแล้ว จึงค่อยบอกสถานะบัญชี (ไม่เปิดเผยให้คนที่ไม่รู้รหัสผ่าน) */
    if ((int)$user['is_active'] === 0) {
        return 'บัญชีนี้ยังไม่ได้รับการอนุมัติการใช้งาน กรุณาติดต่อผู้ดูแลระบบ';
    }
    if ((int)$user['status_active'] !== 1) {
        return 'บัญชีนี้ถูกระงับการใช้งาน กรุณาติดต่อผู้ดูแลระบบ';
    }

    // โหมดฐานกลาง: ตรวจสิทธิ์เข้าเว็บ (m_web จากตารางกลาง) หลังรหัสผ่านถูกเท่านั้น ไม่เปิดเผยสถานะก่อนยืนยันรหัสผ่าน
    if ($centralMode) {
        $centralPerms = $centralUser['perms'] ?? [];
        if ((int)($centralPerms['m_web'] ?? 0) !== 1) {
            return 'บัญชีนี้ไม่มีสิทธิ์เข้าใช้งานเว็บไซต์นี้';
        }
    }

    if (!$centralMode && password_needs_rehash((string)$user['password'], PASSWORD_DEFAULT)) {
        try {
            $pdo->prepare("UPDATE users SET password = :p WHERE id = :id")
                ->execute(['p' => password_hash($password, PASSWORD_DEFAULT), 'id' => $user['id']]);
        } catch (PDOException $ex) {
            error_log('Password rehash failed: ' . $ex->getMessage());
        }
    }

    $perms = [];
    foreach (['m_web','m_doc','m_eoc','m_eve','m_rep','m_set','m_par','m_tcis'] as $p) {
        $perms[$p] = $centralMode ? (int)($centralUser['perms'][$p] ?? 0) : ($user[$p] ?? 0);
    }
    $hasSecret = !empty($user['google_auth_secret']);

    if (!$hasSecret && !$centralMode) {
        resetAccountFailures($pdo, 'users', $user['id']);   // ยังไม่มีรหัส 2FA ให้เดา จึงรีเซ็ตได้
    }

    startSecondFactor([
        'session' => array_merge([
            'user_id'         => $user['id'],
            'user_name'       => $user['name'],
            'user_email'      => $user['email'],
            'user_role'       => $user['status_user'],
            'user_type'       => 'staff',
            'auth_source'     => $centralMode ? 'central' : 'local',
            'central_auth'    => $centralMode ? true : false,
            'central_user_id' => $centralMode ? $user['id'] : null,
            'user_hospcode'   => $user['hospcode'] ?? '',
            'hospcode'        => $user['hospcode'] ?? '',
        ], $perms),
        'pending' => array_merge([
            'entity_type'     => 'staff',
            'user_id'         => $user['id'],
            'user_name'       => $user['name'],
            'user_email'      => $user['email'],
            'user_role'       => $user['status_user'],
            'auth_source'     => $centralMode ? 'central' : 'local',
            'central_auth'    => $centralMode ? true : false,
            'central_user_id' => $centralMode ? $user['id'] : null,
            'user_hospcode'   => $user['hospcode'] ?? '',
        ], $perms),
    ], $hasSecret, $return_to, $ip, $user['id']);

    return '';   // ไม่ถึงตรงนี้ (startSecondFactor จบด้วย exit)
}

function handleCitizenLogin(PDO $pdo, string $return_to): string
{
    $idcard = preg_replace('/[^0-9]/', '', (string)($_POST['idcard'] ?? ''));
    $mobile = preg_replace('/[^0-9]/', '', (string)($_POST['mobile'] ?? ''));
    $ip     = $_SERVER['REMOTE_ADDR'] ?? '';

    if (strlen($idcard) !== 13) {
        registerFailure();
        return 'เลขบัตรประชาชนต้องมี 13 หลัก';
    }
    if (strlen($mobile) < 9 || strlen($mobile) > 10) {
        registerFailure();
        return 'เบอร์โทรศัพท์ไม่ถูกต้อง (ต้องมี 9-10 หลัก)';
    }

    $stmt = $pdo->prepare("
        SELECT * FROM person
        WHERE REPLACE(REPLACE(idcard,' ',''),'-','') = :idcard
          AND REPLACE(REPLACE(mobile,' ',''),'-','') = :mobile
        LIMIT 1
    ");
    $stmt->execute(['idcard' => $idcard, 'mobile' => $mobile]);
    $person = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$person) {
        registerFailure();
        logLoginAttempt(0, 'failed', $ip);
        return 'เลขบัตรประชาชนหรือเบอร์โทรศัพท์ไม่ถูกต้อง';
    }
    if (!empty($person['status']) && strtolower($person['status']) === 'inactive') {
        registerFailure();
        return 'บัญชีประชาชนนี้ถูกระงับการใช้งานอยู่';
    }
    if (!empty($person['locked_until'])) {   // ล็อกจากการกรอกรหัส 2FA ผิดหลายครั้ง
        $until = strtotime($person['locked_until']);
        if ($until !== false && $until > time()) {
            return 'บัญชีนี้ถูกล็อกชั่วคราว กรุณารออีก ' . (int)ceil(($until - time()) / 60) . ' นาที';
        }
        resetAccountFailures($pdo, 'person', $person['id']);
    }

    try {   // upsert แบบ atomic (idcard เป็น UNIQUE)
        $pdo->prepare("INSERT INTO eoc_pop_person (idcard, login_date) VALUES (:idcard, NOW())
                       ON DUPLICATE KEY UPDATE login_date = NOW()")
            ->execute(['idcard' => $person['idcard']]);
    } catch (PDOException $ex) {
        error_log('eoc_pop_person upsert failed: ' . $ex->getMessage());
    }

    $name      = $person['fullname'] ?? $person['name'] ?? 'ประชาชน';
    $hasSecret = !empty($person['google_auth_secret']);

    startSecondFactor([
        'session' => [
            'person_id'     => $person['id'],
            'person_idcard' => $person['idcard'],
            'person_mobile' => $person['mobile'],
            'person_name'   => $name,
            'user_role'     => 'citizen',
            'user_type'     => 'citizen',
            'user_hospcode' => $person['hospcode'] ?? '',
            'm_web'         => $person['m_web'] ?? 0,
        ],
        'pending' => [
            'entity_type'   => 'citizen',
            'person_id'     => $person['id'],
            'person_idcard' => $person['idcard'],
            'person_mobile' => $person['mobile'],
            'person_name'   => $name,
            'user_hospcode' => $person['hospcode'] ?? '',
            'm_web'         => $person['m_web'] ?? 0,
        ],
    ], $hasSecret, $return_to, $ip, $person['id']);

    return '';
}

/* ============================================================
   3) ขั้นตอนยืนยันรหัส 2FA
   ============================================================ */
function failPending(string $message): void
{
    unset($_SESSION['awaiting_2fa'], $_SESSION['pending_2fa'], $_SESSION['pending_2fa_at'], $_SESSION['return_to'], $_SESSION['sso_state'], $_SESSION['sso_state_at']);
    setAuthFlashError($message);
    // ข้อผิดพลาดระหว่างยืนยันตัวตน: ส่งกลับหน้าเว็บหลัก (ผู้ใช้ไม่ต้องวนที่ฟอร์ม)
    header('Location: main.php');
    exit;
}

/** ตั้งค่าเซสชันที่ล็อกอินสมบูรณ์ แล้วคืน URL ที่จะไปต่อ */
function finalizeLogin(PDO $pdo, array $pending): string
{
    $entity   = $pending['entity_type'] ?? 'citizen';
    $return   = (string)($_SESSION['return_to'] ?? '');
    $return   = isSafeReturnUrl($return) ? $return : '';

    session_regenerate_id(true);
    clearAuthSession();
    rotateCsrf();

    // โหมดฐานกลาง: ไม่รีเซ็ต failed/locked ในฐานเว็บนี้ (บัญชีอยู่ฐานกลาง) — การล็อกใช้ของระบบกลางเป็นหลัก
    if (empty($pending['central_auth'])) {
        resetAccountFailures($pdo, $entity === 'staff' ? 'users' : 'person', $pending[$entity === 'staff' ? 'user_id' : 'person_id']);
    }

    $_SESSION['logged_in']      = true;
    $_SESSION['last_activity']  = time();
    $_SESSION['login_time']     = time();
    $_SESSION['login_attempts'] = 0;

    if ($entity === 'staff') {
        $_SESSION['user_id']       = $pending['user_id'];
        $_SESSION['user_name']     = $pending['user_name'];
        $_SESSION['user_email']    = $pending['user_email'];
        $_SESSION['user_role']     = $pending['user_role'];
        $_SESSION['user_type']     = 'staff';
        $_SESSION['auth_source']     = $pending['auth_source'] ?? 'local';
        $_SESSION['central_auth']    = !empty($pending['central_auth']);
        $_SESSION['central_user_id'] = $pending['central_user_id'] ?? null;
        $_SESSION['user_hospcode'] = $pending['user_hospcode'] ?? '';
        $_SESSION['hospcode']      = $pending['user_hospcode'] ?? '';
        foreach (['m_web','m_doc','m_eoc','m_eve','m_rep','m_set','m_par','m_tcis'] as $p) {
            $_SESSION[$p] = $pending[$p] ?? 0;
        }
        $_SESSION['login_success'] = true;
        return $return !== '' ? $return : dashboardFor((string)$pending['user_role']);
    }

    $_SESSION['person_id']     = $pending['person_id'];
    $_SESSION['person_idcard'] = $pending['person_idcard'];
    $_SESSION['person_mobile'] = $pending['person_mobile'];
    $_SESSION['person_name']   = $pending['person_name'];
    $_SESSION['user_role']     = 'citizen';
    $_SESSION['user_type']     = 'citizen';
    $_SESSION['user_hospcode'] = $pending['user_hospcode'] ?? '';
    $_SESSION['m_web']         = $pending['m_web'] ?? 0;

    if ((int)$_SESSION['m_web'] === 1) {
        $_SESSION['login_success'] = true;
        $_SESSION['visitor']       = false;
    } else {
        $_SESSION['login_success']   = false;
        $_SESSION['visitor']         = true;
        $_SESSION['visitor_message'] = true;
    }
    return $return !== '' ? $return : 'main.php';
}

function handleVerify2FA(PDO $pdo): string
{
    $pending = $_SESSION['pending_2fa'] ?? null;
    if (empty($_SESSION['awaiting_2fa']) || !is_array($pending)) {
        failPending('เซสชันหมดอายุ กรุณาเข้าสู่ระบบใหม่');
    }
    if (time() - (int)($_SESSION['pending_2fa_at'] ?? 0) > PENDING_2FA_TTL) {
        failPending('หมดเวลายืนยัน 2FA กรุณาเข้าสู่ระบบใหม่');
    }

    $code = preg_replace('/\s+/', '', (string)($_POST['otp_code'] ?? ''));
    if ($code === '') {
        return 'กรุณากรอกรหัสยืนยัน 2FA';
    }
    if (!preg_match('/^[0-9]{6}$/', $code)) {
        return 'รหัสยืนยันต้องเป็นตัวเลข 6 หลัก';
    }

    $entity  = $pending['entity_type'] ?? 'citizen';
    $table   = ($entity === 'staff') ? 'users' : 'person';     // whitelist เท่านั้น
    $idValue = ($entity === 'staff') ? ($pending['user_id'] ?? null) : ($pending['person_id'] ?? null);
    $ip      = $_SERVER['REMOTE_ADDR'] ?? '';
    $isCentral = !empty($pending['central_auth']) && $entity === 'staff';

    if (empty($idValue)) {
        failPending('ไม่พบข้อมูลบัญชีสำหรับยืนยัน 2FA');
    }

    if ($isCentral) {
        // โหมดฐานกลาง: อ่าน secret จาก thephad_eds.users (twofa_secret) แบบอ่านอย่างเดียว
        $authPdo = function_exists('getCentralAuthConnection') ? getCentralAuthConnection() : null;
        if ($authPdo === null) {
            failPending('เชื่อมต่อระบบยืนยันตัวตนกลางไม่ได้ กรุณาลองใหม่ภายหลัง');
        }
        $ctable = defined('AUTH_DB_TABLE') ? (string)AUTH_DB_TABLE : 'users';
        if (!preg_match('/^[A-Za-z0-9_]+$/', $ctable)) {
            failPending('ตั้งค่าระบบยืนยันตัวตนกลางไม่ถูกต้อง');
        }
        try {
            $stmt = $authPdo->prepare("SELECT twofa_secret, twofa_enabled, locked_until FROM `{$ctable}` WHERE id = :id LIMIT 1");
            $stmt->execute(['id' => $idValue]);
            $crow = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $ex) {
            error_log('Central 2FA lookup failed: ' . $ex->getCode());
            failPending('เชื่อมต่อระบบยืนยันตัวตนกลางไม่ได้ กรุณาลองใหม่ภายหลัง');
        }
        $centralSecret = trim((string)($crow['twofa_secret'] ?? ''));
        if (!$crow || $centralSecret === '' || (int)($crow['twofa_enabled'] ?? 0) !== 1) {
            failPending('ไม่พบการตั้งค่า 2FA ของบัญชีนี้ในระบบกลาง กรุณาตั้งค่า 2FA ที่ระบบกลางก่อน');
        }
        if (!empty($crow['locked_until']) && strtotime((string)$crow['locked_until']) > time()) {
            failPending('บัญชีนี้ถูกล็อกชั่วคราว กรุณาลองใหม่ภายหลัง');
        }
        // ฐานกลางไม่มี totp_last_counter: ตรวจด้วยหน้าต่างเวลา ±1 และไม่เขียน counter กลับ
        $matched = verifyTOTPCounter($centralSecret, $code, 1, 30, null);
        if ($matched === null) {
            registerFailure();
            logLoginAttempt($idValue, 'failed_2fa', $ip);
            if ((int)$_SESSION['login_attempts'] >= LOGIN_MAX_ATTEMPTS) {
                failPending('พยายามยืนยัน 2FA ผิดหลายครั้ง กรุณาเข้าสู่ระบบใหม่ภายหลัง');
            }
            return 'รหัส 2FA ไม่ถูกต้อง กรุณารอรหัสใหม่แล้วลองอีกครั้ง';
        }
        logLoginAttempt($idValue, 'success', $ip);
        return '__OK__' . finalizeLogin($pdo, $pending);
    }

    $hasCounter = columnExists($pdo, $table, 'totp_last_counter');
    $hasLock    = columnExists($pdo, $table, 'locked_until');
    $stmt = $pdo->prepare(
        "SELECT google_auth_secret" . ($hasCounter ? ', totp_last_counter' : '') . ($hasLock ? ', locked_until' : '') .
        " FROM `{$table}` WHERE id = :id LIMIT 1"
    );
    $stmt->execute(['id' => $idValue]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || empty($row['google_auth_secret'])) {
        failPending('ไม่พบการตั้งค่า 2FA ของบัญชีนี้');
    }

    if ($hasLock && !empty($row['locked_until']) && strtotime($row['locked_until']) > time()) {
        failPending('บัญชีนี้ถูกล็อกชั่วคราว กรุณาลองใหม่ภายหลัง');
    }

    $last    = ($hasCounter && $row['totp_last_counter'] !== null) ? (int)$row['totp_last_counter'] : null;
    $matched = verifyTOTPCounter($row['google_auth_secret'], $code, 1, 30, $last);

    /* กันใช้รหัสซ้ำ: อัปเดต counter แบบมีเงื่อนไข — ถ้าถูกใช้ไปก่อนแล้ว (rowCount != 1) ถือว่าไม่ผ่าน */
    if ($matched !== null && $hasCounter) {
        $upd = $pdo->prepare(
            "UPDATE `{$table}` SET totp_last_counter = :c
             WHERE id = :id AND (totp_last_counter IS NULL OR totp_last_counter < :c2)"
        );
        $upd->execute(['c' => $matched, 'id' => $idValue, 'c2' => $matched]);
        if ($upd->rowCount() !== 1) {
            $matched = null;
        }
    }

    if ($matched === null) {
        registerFailure();
        registerAccountFailure($pdo, $table, $idValue);
        logLoginAttempt($idValue, 'failed_2fa', $ip);

        if ((int)$_SESSION['login_attempts'] >= LOGIN_MAX_ATTEMPTS) {
            failPending('พยายามยืนยัน 2FA ผิดหลายครั้ง กรุณาเข้าสู่ระบบใหม่ภายหลัง');
        }
        return 'รหัส 2FA ไม่ถูกต้องหรือถูกใช้ไปแล้ว กรุณารอรหัสใหม่แล้วลองอีกครั้ง';
    }

    logLoginAttempt($idValue, 'success', $ip);
    return '__OK__' . finalizeLogin($pdo, $pending);
}

/* ============================================================
   4) Main
   ============================================================ */
ensureSchemaOnce($pdo);

if (empty($_SESSION['csrf_token'])) {
    rotateCsrf();
}

/* return URL (ตรวจก่อนเก็บ) */
$return_raw = $_POST['return'] ?? $_GET['return'] ?? '';
$return_to  = (is_string($return_raw) && isSafeReturnUrl($return_raw)) ? $return_raw : '';

/* pending 2FA หมดอายุ */
if (!empty($_SESSION['awaiting_2fa'])
    && (time() - (int)($_SESSION['pending_2fa_at'] ?? 0)) > PENDING_2FA_TTL
    && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    unset($_SESSION['awaiting_2fa'], $_SESSION['pending_2fa'], $_SESSION['pending_2fa_at'], $_SESSION['return_to'], $_SESSION['sso_state'], $_SESSION['sso_state_at']);
    setAuthFlashError('หมดเวลายืนยัน 2FA กรุณาเข้าสู่ระบบใหม่');
    header('Location: main.php');
    exit;
}

/* ล็อกอินสมบูรณ์อยู่แล้ว → ไปหน้าหลัก */
if ($_SERVER['REQUEST_METHOD'] !== 'POST'
    && ($_SESSION['logged_in'] ?? false) === true
    && empty($_SESSION['awaiting_2fa'])) {
    header('Location: ' . dashboardFor((string)($_SESSION['user_role'] ?? '')));
    exit;
}

/* โหมดเฉพาะประชาชน: ?citizen=1 — ใช้ฟอร์มประชาชนของเว็บนี้เท่านั้น (ประชาชนไม่มีบัญชีใน EDS)
   คง return_to ไว้ใน Session เพื่อส่งต่อหลังยืนยัน 2FA สำเร็จ */
$citizenOnly = (($_GET['citizen'] ?? '') === '1') || (($_GET['sso'] ?? '') === '0');
if ($citizenOnly && $return_to !== '') {
    $_SESSION['return_to'] = $return_to;
}

/* SSO เป็นทางเข้าเจ้าหน้าที่เพียงทางเดียว (ไม่แสดงฟอร์มเจ้าหน้าที่ของเว็บนี้ซ้ำซ้อน):
   เปิดหน้า login.php ปกติ (GET, ไม่ใช่โหมดประชาชน, ไม่ได้อยู่ในขั้นรอ 2FA ประชาชน)
   -> ส่งต่อไปหน้า Login ของ EDS ทันทีพร้อม sso_return/sso_state
   เปิดเฉพาะเมื่อ USE_SSO_REDIRECT=true และ USE_CENTRAL_AUTH=true ใน .env เท่านั้น
   (ปิดสวิตช์ = กลับไปฟอร์มเดิมทั้งหมดทันที) */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && !$citizenOnly
    && ssoOnlyEnabled()
    && empty($_SESSION['awaiting_2fa'])
    && ($_SESSION['logged_in'] ?? false) !== true
    && ssoRedirectToEds($return_to)) {
    exit;
}

$error         = (string)($_SESSION['login_error'] ?? '');
unset($_SESSION['login_error']);
$selected_role = $citizenOnly ? 'citizen' : normalizeRole($_SESSION['selected_role'] ?? 'staff');
// โหมด SSO-only: ถ้ามีข้อความผิดพลาดจาก callback (เช่น m_web != 1) ให้คงข้อความไว้บนฟอร์มประชาชน
// แทนการเด้งวนกลับไป EDS ทันที โดยไม่ลบ login_error ที่ตั้งไว้ก่อนหน้านี้
if ($citizenOnly && $return_to === '' && !empty($_SESSION['return_to'])) {
    $return_to = (string)$_SESSION['return_to'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

    if (isset($_POST['user_type'])) {
        $selected_role = normalizeRole($_POST['user_type']);
        $_SESSION['selected_role'] = $selected_role;
    }

    $csrf = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf) || !hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) {
        // CSRF ไม่ตรง (มักเกิดจากหน้าค้าง/เปิดหลายแท็บ): ไปหน้าเว็บหลักพร้อมข้อความแทนการค้างที่ฟอร์ม
        // ยกเว้นกรณีที่ล็อกอินสำเร็จอยู่แล้ว (แท็บเก่าส่งซ้ำหลัง finalize): อย่าสร้างแจ้งเตือนผิดซ้ำ
        if (($_SESSION['logged_in'] ?? false) === true) {
            header('Location: ' . dashboardFor((string)($_SESSION['user_role'] ?? '')));
            exit;
        }
        registerFailure();
        setAuthFlashError('คำขอเข้าสู่ระบบไม่ถูกต้องหรือหมดอายุ กรุณาเข้าสู่ระบบใหม่');
        header('Location: main.php');
        exit;

    } elseif ($action === 'cancel_2fa') {
        unset($_SESSION['awaiting_2fa'], $_SESSION['pending_2fa'], $_SESSION['pending_2fa_at'], $_SESSION['return_to']);
        $_SESSION['login_attempts'] = 0;
        $_SESSION['login_error']    = 'ยกเลิกการเข้าสู่ระบบ';
        header('Location: login.php');
        exit;

    } elseif ($action === 'cancel_setup') {          // ส่งมาจาก setup_2fa.php ระหว่างตั้งค่า 2FA ครั้งแรก
        clearAuthSession();
        rotateCsrf();
        $_SESSION['login_error'] = 'ยกเลิกการตั้งค่า 2FA กรุณาเข้าสู่ระบบใหม่เมื่อพร้อม';
        header('Location: login.php');
        exit;

    } elseif ($action === 'reset_2fa') {             // ปุ่ม Reset (พื้นแดง) บนจอยืนยัน 2FA: ขอ QR ชุดใหม่
        // เงื่อนไข: ต้องอยู่ในขั้นรอกรหัส 2FA (awaiting_2fa) เท่านั้น และผ่านการกรอก user/pass มาแล้วใน session นี้
$pending = $_SESSION['pending_2fa'] ?? null;
        if (!empty($_SESSION['awaiting_2fa']) && is_array($pending)) {
            // บัญชีจากฐานกลาง: ห้าม Reset secret ในเว็บนี้/ฐานกลาง — ให้ตั้งค่าที่ระบบกลางแทน (กันเขียนทับผิดฐาน)
            if (!empty($pending['central_auth'])) {
                $_SESSION['login_error'] = 'บัญชีนี้ใช้การยืนยันตัวตนจากระบบกลาง — กรุณารีเซ็ต 2FA ที่ eds.thephadho.com แล้วกลับมากรอกเลขชุดใหม่ที่นี่';
                header('Location: login.php');
                exit;
            }
            $entity = ($pending['entity_type'] ?? 'citizen') === 'staff' ? 'users' : 'person';
            $idVal  = $entity === 'users' ? ($pending['user_id'] ?? null) : ($pending['person_id'] ?? null);
            if ($idVal) {
                // ล้าง secret เดิมทันที (QR/รหัสเดิมใช้ไม่ได้อีก) — รอบ setup ถัดไปจะสร้างชุดใหม่ให้สแกน
                try {
                    $pdo->prepare("UPDATE `{$entity}` SET google_auth_secret = NULL, totp_last_counter = NULL WHERE id = :id")
                        ->execute(['id' => $idVal]);
                    error_log(sprintf('[2FA] reset requested table=%s id=%s ip=%s', $entity, $idVal, $_SERVER['REMOTE_ADDR'] ?? '-'));
                } catch (PDOException $ex) {
                    error_log('Reset 2FA secret failed: ' . $ex->getMessage());
                    $_SESSION['login_error'] = 'ไม่สามารถรีเซ็ต 2FA ได้ กรุณาลองใหม่อีกครั้ง';
                    header('Location: login.php');
                    exit;
                }
            }
            // ย้าย identity จาก pending ไปเป็นสถานะบังคับตั้งค่า (เหมือนบัญชีที่ยังไม่มี 2FA)
            clearAuthSession();
            rotateCsrf();
            if (isset($pending['user_id'])) {
                $_SESSION['user_id']         = $pending['user_id'];
                $_SESSION['user_name']       = $pending['user_name'] ?? '';
                $_SESSION['user_email']      = $pending['user_email'] ?? '';
                $_SESSION['user_role']       = $pending['user_role'] ?? 'staff';
                $_SESSION['user_type']       = 'staff';
                $_SESSION['user_hospcode']   = $pending['user_hospcode'] ?? '';
                $_SESSION['hospcode']        = $pending['user_hospcode'] ?? '';
                foreach (['m_web','m_doc','m_eoc','m_eve','m_rep','m_set','m_par','m_tcis'] as $pk) {
                    $_SESSION[$pk] = $pending[$pk] ?? 0;
                }
            } else {
                $_SESSION['person_id']       = $pending['person_id'] ?? null;
                $_SESSION['person_idcard']   = $pending['person_idcard'] ?? '';
                $_SESSION['person_mobile']   = $pending['person_mobile'] ?? '';
                $_SESSION['person_name']     = $pending['person_name'] ?? '';
                $_SESSION['user_role']       = 'citizen';
                $_SESSION['user_type']       = 'citizen';
                $_SESSION['user_hospcode']   = $pending['user_hospcode'] ?? '';
                $_SESSION['m_web']           = $pending['m_web'] ?? 0;
            }
            $_SESSION['logged_in']       = false;
            $_SESSION['force_2fa_setup'] = true;
            $_SESSION['show_2fa_prompt'] = true;
            $_SESSION['login_success']   = false;
            $_SESSION['flash_notice']    = 'รีเซ็ต 2FA แล้ว — กรุณาสแกน QR Code ใหม่ด้วย Google Authenticator';
            header('Location: setup_2fa.php');
            exit;
        }
        $_SESSION['login_error'] = 'เซสชันหมดอายุ กรุณาเข้าสู่ระบบใหม่';
        header('Location: login.php');
        exit;

    } elseif ($action === 'login') {
        if (($remain = lockRemaining()) > 0) {
            $error = lockMessage($remain);
        } else {
            $error = ($selected_role === 'staff')
                ? handleStaffLogin($pdo, $return_to)
                : handleCitizenLogin($pdo, $return_to);
        }

    } elseif ($action === 'verify_2fa') {
        if (($remain = lockRemaining()) > 0) {
            $error = lockMessage($remain, 'ยืนยัน 2FA');
        } else {
            $result = handleVerify2FA($pdo);
            if (strncmp($result, '__OK__', 6) === 0) {
                header('Location: ' . substr($result, 6));
                exit;
            }
            $error = $result;
        }
    }
}

$awaiting_2fa = !empty($_SESSION['awaiting_2fa']);
$pendingCentral = $awaiting_2fa && !empty($_SESSION['pending_2fa']['central_auth']);
$centralAuthUrl = defined('CENTRAL_AUTH_URL') ? (string)CENTRAL_AUTH_URL : 'https://eds.thephadho.com/login.php';
$ssoEnabled = ssoOnlyEnabled();
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>เข้าสู่ระบบ - สำนักงานสาธารณสุขอำเภอเทพา</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <style nonce="<?= e($csp_nonce) ?>">
        :root {
            --green-900:#0a4c3a; --green-700:#1a7a5a; --green-500:#2a9a7a; --gold:#f6c445;
            --ink:#1a3a3a; --muted:#5a7a6a; --line:#dbe5e0; --surface:#f8fbfa;
            --danger:#c53030; --danger-bg:#fff5f5; --danger-line:#fed7d7;
        }
        *,*::before,*::after { margin:0; padding:0; box-sizing:border-box; }
        html { -webkit-text-size-adjust:100%; }
        body {
            font-family:'Kanit', system-ui, -apple-system, 'Segoe UI', Tahoma, sans-serif; color:var(--ink);
            min-height:100vh; min-height:100dvh; position:relative; overflow-x:hidden;
            background:linear-gradient(135deg,var(--green-900) 0%,var(--green-700) 40%,var(--green-500) 100%);
            display:flex; align-items:center; justify-content:center; padding:1rem;
        }
        body::before {
            content:''; position:absolute; inset:0; pointer-events:none; opacity:.3;
            background:no-repeat bottom / cover url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 1440 320'%3E%3Cpath fill='rgba(255,255,255,0.05)' d='M0,96L48,112C96,128,192,160,288,160C384,160,480,128,576,122.7C672,117,768,139,864,154.7C960,171,1056,181,1152,165.3C1248,149,1344,107,1392,85.3L1440,64L1440,320L0,320Z'/%3E%3C/svg%3E");
        }
        .hidden { display:none !important; }

        .login-wrapper { position:relative; z-index:1; width:100%; max-width:1200px; display:flex; align-items:center; justify-content:center; gap:2rem; flex-wrap:wrap; }

        /* ---- hero ---- */
        .hero-left { flex:1 1 auto; max-width:500px; padding:2rem; color:#fff; min-width:0; }
        .brand-icon { display:inline-flex; align-items:center; justify-content:center; width:80px; height:80px; margin-bottom:1.5rem;
            background:rgba(255,255,255,.15); border-radius:24px; color:var(--gold); font-size:2.8rem; }
        .hero-left h1 { font-size:2.4rem; font-weight:700; margin-bottom:.5rem; }
        .org-name { font-size:1.3rem; font-weight:600; color:var(--gold); margin-bottom:.5rem; }
        .sub-title { font-size:1.05rem; opacity:.9; margin-bottom:1.5rem; }
        .hero-stats { display:flex; flex-direction:column; gap:1rem; }
        .stat-item { background:rgba(255,255,255,.08); border:1px solid rgba(255,255,255,.06); border-radius:16px; padding:1rem 1.5rem; display:flex; align-items:center; gap:1rem; }
        .stat-icon { width:48px; height:48px; flex:0 0 48px; background:rgba(246,196,69,.2); border-radius:14px; display:flex; align-items:center; justify-content:center; font-size:1.4rem; color:var(--gold); }
        .stat-text .number { font-size:1.6rem; font-weight:700; color:var(--gold); display:block; line-height:1.2; }
        .stat-text .label { font-size:.85rem; opacity:.85; }
        .hero-social { margin-top:2rem; display:flex; gap:1rem; justify-content:center; opacity:.6; font-size:1.5rem; }

        /* ---- card ---- */
        .login-card { flex:1 1 auto; max-width:440px; min-width:0; background:#fff; border-radius:1.75rem; padding:2.25rem 2rem; box-shadow:0 8px 24px rgba(10,76,58,.18); }
        .card-header { text-align:center; margin-bottom:1.75rem; }
        .icon-wrap { display:inline-flex; align-items:center; justify-content:center; width:68px; height:68px; margin-bottom:.9rem; border-radius:18px; color:#fff; font-size:2rem; background:linear-gradient(135deg,var(--green-900),var(--green-700)); }
        .card-header h2 { font-size:1.6rem; font-weight:600; color:var(--green-900); line-height:1.3; }
        .card-header p { color:var(--muted); font-size:.95rem; margin-top:.25rem; }

        .btn-back-home { display:inline-flex; align-items:center; gap:.5rem; color:var(--muted); font-size:.9rem; font-weight:500; text-decoration:none; margin-bottom:.75rem; background:none; border:0; cursor:pointer; font-family:inherit; }
        .btn-back-home:hover { color:var(--green-900); }

        .role-selector { display:grid; grid-template-columns:1fr 1fr; gap:.8rem; margin-bottom:1.5rem; }
        .role-btn { padding:.7rem .5rem; border-radius:14px; border:2px solid var(--line); background:#fff; font-family:inherit; font-weight:600; font-size:.95rem; color:#4a6a5a; cursor:pointer; transition:background .2s,border-color .2s; display:flex; align-items:center; justify-content:center; gap:8px; }
        .role-btn.active { background:linear-gradient(135deg,var(--green-900),var(--green-700)); color:#fff; border-color:transparent; }
        .role-btn:not(.active):hover { background:#f0f7f4; border-color:var(--green-700); }

        .input-group { position:relative; margin-bottom:1rem; }
        .input-icon { position:absolute; left:1rem; top:50%; transform:translateY(-50%); color:#8aae9e; font-size:1rem; pointer-events:none; }
        .input-field { width:100%; padding:.8rem 1rem .8rem 2.8rem; border:2px solid var(--line); border-radius:14px; font-family:inherit; font-size:1rem; background:var(--surface); color:var(--ink); }
        .input-field:focus { outline:none; border-color:var(--green-700); background:#fff; box-shadow:0 0 0 4px rgba(26,122,90,.14); }
        .input-field:focus + .input-icon { color:var(--green-700); }
        .input-field::placeholder { color:#94aaa0; }
        .input-field-with-toggle { padding-right:3rem; }
        .password-toggle { position:absolute; right:.5rem; top:50%; transform:translateY(-50%); background:none; border:0; color:#8aae9e; cursor:pointer; font-size:1.1rem; width:2.4rem; height:2.4rem; border-radius:10px; }
        .password-toggle:hover { color:var(--green-700); }
        .field-hint { font-size:.82rem; color:var(--muted); margin:-.25rem 0 1rem; display:flex; gap:6px; align-items:flex-start; }

        .otp-input { text-align:center; font-size:1.5rem; letter-spacing:.5rem; padding-left:1rem; }
        .otp-input::placeholder { letter-spacing:normal; font-size:1rem; }

        .btn-login { width:100%; padding:.9rem; border:0; border-radius:14px; background:linear-gradient(135deg,var(--green-900),var(--green-700)); color:#fff; font-family:inherit; font-size:1.05rem; font-weight:600; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:10px; }
        .btn-login:hover { filter:brightness(1.04); }
        .btn-login:disabled { opacity:.7; cursor:progress; transform:none; box-shadow:none; }
        .btn-login:focus-visible, .btn-back-home:focus-visible, .role-btn:focus-visible, .password-toggle:focus-visible, .register-link:focus-visible { outline:3px solid #8fd3b8; outline-offset:2px; }
        .btn-cancel { margin:.9rem auto 0; display:flex; }
        a.btn-login { display:flex; align-items:center; justify-content:center; gap:10px; }
        .btn-reset-2fa { width:100%; padding:.9rem; border:0; border-radius:14px; background:linear-gradient(135deg,#c53030,#e25555); color:#fff; font-family:inherit; font-size:1rem; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; gap:10px; margin-top:.9rem; }
        .btn-reset-2fa:hover { filter:brightness(1.05); }
        .btn-reset-2fa:focus-visible { outline:3px solid #fda4af; outline-offset:2px; }

        .alert-error { background:var(--danger-bg); border:1px solid var(--danger-line); border-radius:12px; padding:.8rem 1rem; margin-bottom:1rem; color:var(--danger); font-size:.92rem; display:flex; gap:.6rem; align-items:flex-start; }
        .alert-error i { margin-top:.2rem; }

        .login-footer { margin-top:1.5rem; padding-top:1.25rem; border-top:1px solid var(--line); text-align:center; }
        .footer-links { display:flex; justify-content:center; gap:1.5rem; flex-wrap:wrap; margin-bottom:.8rem; }
        .footer-links a { color:var(--muted); font-size:.85rem; text-decoration:none; display:inline-flex; align-items:center; gap:4px; }
        .footer-links a:hover { color:var(--green-900); }
        .register-link { display:inline-block; color:var(--green-700); font-weight:600; text-decoration:none; }
        .register-link:hover { text-decoration:underline; }
        .footer-note { margin-top:.8rem; font-size:.8rem; color:var(--muted); }
        .footer-note i { color:var(--green-700); }

        @media (max-width:768px) {
            body { display:block; padding:.75rem; }
            body::before { display:none; }
            .login-wrapper { display:block; width:min(100%, 440px) !important; max-width:min(440px, calc(100vw - 24px)) !important; margin:0 auto; }
            /* มือถือ/จอแคบ: การ์ดเดียวกลางจอ ไม่ซ้อนแผงตกแต่ง */
            .hero-left { display:none; }
            .login-card { display:block; flex:none !important; width:100% !important; max-width:100% !important; min-width:0 !important; box-sizing:border-box !important; padding:1.5rem 1.25rem; border-radius:1.4rem; box-shadow:none; }
            .card-header h2 { font-size:1.45rem; overflow-wrap:anywhere; }
            .card-header p { overflow-wrap:anywhere; }
            .role-btn { font-size:.9rem; min-width:0; }
            .login-footer .footer-links { gap:.75rem; flex-wrap:wrap; }
            .footer-note { overflow-wrap:anywhere; }
        }
        @media (prefers-reduced-motion:reduce) { .role-btn { transition:none; } }
    </style>
</head>
<body>
<div class="login-wrapper">
    <aside class="hero-left">
        <div class="brand-icon" aria-hidden="true"><i class="fas fa-heartbeat"></i></div>
        <h1>ระบบจัดการสมาชิก</h1>
        <div class="org-name">สำนักงานสาธารณสุขอำเภอเทพา</div>
        <p class="sub-title">ดูแลสุขภาพชุมชน อำเภอเทพา จังหวัดสงขลา</p>
        <div class="hero-stats">
            <div class="stat-item">
                <div class="stat-icon" aria-hidden="true"><i class="fas fa-user-md"></i></div>
                <div class="stat-text"><span class="number">500+</span><span class="label">บุคลากรทางการแพทย์</span></div>
            </div>
            <div class="stat-item">
                <div class="stat-icon" aria-hidden="true"><i class="fas fa-hospital"></i></div>
                <div class="stat-text"><span class="number">150+</span><span class="label">หน่วยงานที่เข้าร่วม</span></div>
            </div>
            <div class="stat-item">
                <div class="stat-icon" aria-hidden="true"><i class="fas fa-users"></i></div>
                <div class="stat-text"><span class="number">50,000+</span><span class="label">ผู้รับบริการ</span></div>
            </div>
        </div>
        <div class="hero-social" aria-hidden="true">
            <i class="fab fa-line"></i><i class="fab fa-facebook"></i><i class="fab fa-twitter"></i>
        </div>
    </aside>

    <main class="login-card">
        <a href="main.php" class="btn-back-home"><i class="fas fa-arrow-left" aria-hidden="true"></i> กลับหน้าหลัก</a>

        <?php if (!$awaiting_2fa): ?>
        <!-- ===================== ฟอร์มเข้าสู่ระบบ ===================== -->
        <div class="card-header">
            <div class="icon-wrap" aria-hidden="true"><i class="fas fa-shield-alt"></i></div>
            <h2>ยินดีต้อนรับ</h2>
            <p>เข้าสู่ระบบเพื่อใช้งานระบบจัดการสมาชิก</p>
        </div>

        <?php if (!$ssoEnabled): ?>
        <div class="role-selector" role="group" aria-label="เลือกประเภทผู้ใช้">
            <button type="button" id="btn-staff" class="role-btn<?= $selected_role === 'staff' ? ' active' : '' ?>" aria-pressed="<?= $selected_role === 'staff' ? 'true' : 'false' ?>">
                <i class="fas fa-user-md" aria-hidden="true"></i> เจ้าหน้าที่
            </button>
            <button type="button" id="btn-citizen" class="role-btn<?= $selected_role === 'citizen' ? ' active' : '' ?>" aria-pressed="<?= $selected_role === 'citizen' ? 'true' : 'false' ?>">
                <i class="fas fa-user" aria-hidden="true"></i> ประชาชน
            </button>
        </div>
        <?php endif; ?>

        <div id="clientError" class="alert-error<?= $error === '' ? ' hidden' : '' ?>" role="alert" aria-live="assertive">
            <i class="fas fa-exclamation-circle" aria-hidden="true"></i><span id="clientErrorText"><?= e($error) ?></span>
        </div>

        <form method="post" id="loginForm" novalidate>
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="login">
            <input type="hidden" name="user_type" id="user_type" value="<?= e($selected_role) ?>">
            <input type="hidden" name="return" value="<?= e($return_to) ?>">

            <?php if (!$ssoEnabled): ?>
            <div id="staff-fields" class="<?= $selected_role === 'staff' ? '' : 'hidden' ?>">
                <div class="input-group">
                    <input type="email" name="email" id="email" class="input-field" placeholder="name@hospital.or.th"
                           aria-label="อีเมล" autocomplete="username" maxlength="190"
                           <?= $selected_role === 'staff' ? 'required' : 'disabled' ?>>
                    <i class="fas fa-envelope input-icon" aria-hidden="true"></i>
                </div>
                <div class="input-group">
                    <input type="password" name="password" id="password" class="input-field input-field-with-toggle" placeholder="รหัสผ่าน"
                           aria-label="รหัสผ่าน" autocomplete="current-password"
                           <?= $selected_role === 'staff' ? 'required' : 'disabled' ?>>
                    <i class="fas fa-lock input-icon" aria-hidden="true"></i>
                    <button type="button" class="password-toggle" id="togglePassword" aria-label="แสดงรหัสผ่าน" aria-pressed="false">
                        <i class="fas fa-eye" id="passwordIcon" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
            <?php endif; ?>

            <div id="citizen-fields" class="<?= $selected_role === 'citizen' ? '' : 'hidden' ?>">
                <div class="input-group">
                    <input type="text" name="idcard" id="idcard" class="input-field" placeholder="เลขบัตรประชาชน 13 หลัก"
                           aria-label="เลขบัตรประชาชน 13 หลัก" inputmode="numeric" maxlength="13" autocomplete="off"
                           <?= $selected_role === 'citizen' ? 'required' : 'disabled' ?>>
                    <i class="fas fa-id-card input-icon" aria-hidden="true"></i>
                </div>
                <div class="input-group">
                    <input type="tel" name="mobile" id="mobile" class="input-field" placeholder="เบอร์โทรศัพท์"
                           aria-label="เบอร์โทรศัพท์" inputmode="numeric" maxlength="10" autocomplete="tel-national"
                           <?= $selected_role === 'citizen' ? 'required' : 'disabled' ?>>
                    <i class="fas fa-phone-alt input-icon" aria-hidden="true"></i>
                </div>
                <p class="field-hint"><i class="fas fa-info-circle" aria-hidden="true"></i> กรอกเลขบัตรประชาชน 13 หลักและเบอร์โทรศัพท์ที่เคยลงทะเบียนไว้</p>
            </div>

            <button type="submit" class="btn-login" id="btnLogin">
                <i class="fas fa-sign-in-alt" aria-hidden="true"></i> เข้าสู่ระบบ
            </button>
        </form>

        <?php if ($ssoEnabled): ?>
        <div style="text-align:center; margin-top:1rem;">
            <p class="field-hint" style="justify-content:center;"><i class="fas fa-user-md" aria-hidden="true"></i> เจ้าหน้าที่ให้เข้าสู่ระบบที่ EDS โดยตรง</p>
            <a href="login.php?sso=1<?= $return_to !== '' ? '&return=' . urlencode($return_to) : '' ?>" class="btn-back-home" style="margin-top:.4rem;">
                <i class="fas fa-right-to-bracket" aria-hidden="true"></i> ไปหน้าเข้าสู่ระบบ EDS (เจ้าหน้าที่)
            </a>
        </div>
        <?php endif; ?>

        <?php else: ?>
        <!-- ===================== ฟอร์มยืนยัน 2FA ===================== -->
        <div class="card-header">
            <div class="icon-wrap" aria-hidden="true"><i class="fas fa-shield-alt"></i></div>
            <h2>ยืนยันตัวตน 2 ขั้นตอน</h2>
            <p>กรอกรหัส 6 หลักจากแอป Google / Microsoft Authenticator รหัสนี้ต้องยืนยันภายใน 5 นาที</p>
            <?php if ($pendingCentral): ?>
            <p class="field-hint"><i class="fas fa-shield-alt" aria-hidden="true"></i> บัญชีนี้ยืนยันตัวตนผ่าน<strong>ระบบกลาง สสอ.เทพา (EDS)</strong> — ใช้เลข 6 หลักชุดเดิมจากแอป Authenticator ของระบบกลางได้เลยในหน้านี้ หากยังไม่ได้ตั้งค่า 2FA หรือทำแอปหาย ให้ไปตั้งค่าที่ <a href="<?= e($centralAuthUrl) ?>" target="_blank" rel="noopener noreferrer">eds.thephadho.com</a> ก่อน แล้วกลับมากรอกเลขชุดใหม่ที่นี่</p>
            <?php else: ?>
            <p class="field-hint"><i class="fas fa-qrcode" aria-hidden="true"></i> บัญชีนี้เปิดใช้ 2FA อยู่แล้ว จึงไม่มี QR ให้สแกนในหน้านี้เพื่อความปลอดภัย — เปิดแอป Authenticator แล้วกรอกรหัส 6 หลักปัจจุบันจากบัญชี <strong>SOH-Tea-Na-Admin</strong> ของคุณ (หากยังไม่ได้ผูกแอป ให้ล็อกอินด้วยบัญชีที่ยังไม่มี 2FA เพื่อรับ QR ตั้งค่าครั้งแรก)</p>
            <?php endif; ?>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert-error" role="alert"><i class="fas fa-exclamation-circle" aria-hidden="true"></i><span><?= e($error) ?></span></div>
        <?php endif; ?>

        <form method="post" id="form2fa" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="verify_2fa">
            <div class="input-group">
                <input type="text" name="otp_code" id="otp_code" maxlength="6" class="input-field otp-input"
                       placeholder="000000" aria-label="รหัส 6 หลักจากแอป Authenticator"
                       inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" required>
            </div>
            <button type="submit" class="btn-login" id="btnVerify2fa">
                <i class="fas fa-check-circle" aria-hidden="true"></i> ยืนยันเข้าสู่ระบบ
            </button>
        </form>

<?php if (!$pendingCentral): ?>
        <form method="post" id="formReset2fa" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="reset_2fa">
            <button type="submit" class="btn-reset-2fa" id="btnReset2fa">
                <i class="fas fa-redo-alt" aria-hidden="true"></i> Reset — ขอ QR Code ใหม่
            </button>
        </form>
        <?php else: ?>
        <a href="<?= e($centralAuthUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn-reset-2fa" style="text-decoration:none;">
            <i class="fas fa-external-link-alt" aria-hidden="true"></i> ยังไม่มี 2FA? ไปตั้งค่าที่ระบบกลาง EDS
        </a>
        <?php endif; ?>

        <form method="post" id="formCancel2fa">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="cancel_2fa">
            <button type="submit" class="btn-back-home btn-cancel"><i class="fas fa-arrow-left" aria-hidden="true"></i> กลับไปที่หน้าเข้าสู่ระบบ</button>
        </form>
        <?php endif; ?>

        <div class="login-footer">
            <div class="footer-links">
                <a href="#"><i class="fas fa-lock" aria-hidden="true"></i> ความปลอดภัย</a>
                <a href="#"><i class="fas fa-question-circle" aria-hidden="true"></i> ช่วยเหลือ</a>
                <a href="#"><i class="fas fa-phone-alt" aria-hidden="true"></i> ติดต่อเรา</a>
            </div>
            <a href="register.php" class="register-link"><i class="fas fa-user-plus" aria-hidden="true"></i> ยังไม่มีบัญชี? ลงทะเบียนที่นี่</a>
            <p class="footer-note"><i class="fas fa-shield-alt" aria-hidden="true"></i> บัญชีของคุณได้รับการปกป้องด้วยการยืนยันตัวตน 2 ขั้นตอน (2FA)</p>
        </div>
    </main>
</div>

<script nonce="<?= e($csp_nonce) ?>">
(function () {
    'use strict';
    var $ = function (id) { return document.getElementById(id); };

    /* ---------- แสดงข้อความผิดพลาดในหน้า ---------- */
    var errBox = $('clientError'), errText = $('clientErrorText');
    function showError(msg) {
        if (!errBox) return;
        errText.textContent = msg;
        errBox.classList.remove('hidden');
    }
    function clearError() { if (errBox) errBox.classList.add('hidden'); }

    /* ---------- แสดง/ซ่อนรหัสผ่าน (มีเฉพาะเมื่อแสดงฟอร์มเจ้าหน้าที่) ---------- */
    var toggle = $('togglePassword'), pwd = $('password'), icon = $('passwordIcon');
    if (toggle && pwd && icon) {
        toggle.addEventListener('click', function () {
            var show = pwd.type === 'password';
            pwd.type = show ? 'text' : 'password';
            icon.className = show ? 'fas fa-eye-slash' : 'fas fa-eye';
            toggle.setAttribute('aria-pressed', show ? 'true' : 'false');
            toggle.setAttribute('aria-label', show ? 'ซ่อนรหัสผ่าน' : 'แสดงรหัสผ่าน');
        });
    }

    /* ---------- สลับประเภทผู้ใช้ (ช่องที่ซ่อนจะ disabled เพื่อไม่ถูกส่งและไม่ติด required) ---------- */
    var btnStaff = $('btn-staff'), btnCitizen = $('btn-citizen');
    var staffBox = $('staff-fields'), citizenBox = $('citizen-fields'), typeInput = $('user_type');

    function setGroup(box, enabled) {
        if (!box) return;
        box.classList.toggle('hidden', !enabled);
        Array.prototype.forEach.call(box.querySelectorAll('input'), function (el) {
            el.disabled = !enabled;
            el.required = enabled;
        });
    }
    function setRole(role) {
        var isStaff = role === 'staff';
        if (btnStaff) btnStaff.classList.toggle('active', isStaff);
        if (btnCitizen) btnCitizen.classList.toggle('active', !isStaff);
        if (btnStaff) btnStaff.setAttribute('aria-pressed', isStaff ? 'true' : 'false');
        if (btnCitizen) btnCitizen.setAttribute('aria-pressed', isStaff ? 'false' : 'true');
        setGroup(staffBox, isStaff);
        setGroup(citizenBox, !isStaff);
        if (typeInput) typeInput.value = isStaff ? 'staff' : 'citizen';
        clearError();
    }
    if (btnStaff && btnCitizen) {
        btnStaff.addEventListener('click', function () { setRole('staff'); });
        btnCitizen.addEventListener('click', function () { setRole('citizen'); });
    }

    /* ---------- รับเฉพาะตัวเลขในช่องบัตรประชาชน/เบอร์โทร ---------- */
    ['idcard', 'mobile'].forEach(function (id) {
        var el = $(id);
        if (el) el.addEventListener('input', function () { this.value = this.value.replace(/\D/g, ''); });
    });

    /* ---------- ตรวจข้อมูลก่อนส่ง (เซิร์ฟเวอร์ตรวจซ้ำเสมอ) ---------- */
    var loginForm = $('loginForm');
    if (loginForm) {
        loginForm.addEventListener('submit', function (ev) {
            var msg = '';
            if (typeInput && typeInput.value === 'staff' && $('email') && $('password')) {
                if (!$('email').value.trim() || !$('password').value) msg = 'กรุณากรอกอีเมลและรหัสผ่าน';
            } else {
                var id = $('idcard').value.replace(/\D/g, ''), tel = $('mobile').value.replace(/\D/g, '');
                if (!id || !tel)                          msg = 'กรุณากรอกเลขบัตรประชาชนและเบอร์โทรศัพท์';
                else if (id.length !== 13)                msg = 'เลขบัตรประชาชนต้องมี 13 หลัก';
                else if (tel.length < 9 || tel.length > 10) msg = 'เบอร์โทรศัพท์ต้องมี 9-10 หลัก';
            }
            if (msg) { ev.preventDefault(); showError(msg); return; }
            var btn = $('btnLogin'); if (btn) btn.disabled = true;   // กันกดซ้ำ
        });
    }

    /* ---------- ปุ่ม Reset (พื้นแดง): ยืนยันก่อนขอ QR ใหม่ ---------- */
    var resetForm = $('formReset2fa');
    if (resetForm) {
        resetForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            if (window.confirm('Reset 2FA และขอ QR Code ใหม่?\n\nรหัสลับเดิมและบัญชีในแอป Authenticator จะใช้ไม่ได้ทันที ระบบจะสร้าง QR ชุดใหม่ให้สแกน')) {
                var rb = $('btnReset2fa'); if (rb) rb.disabled = true;
                resetForm.submit();
            }
        });
    }

    /* ---------- สถานะกำลังดำเนินการ: ปิดปุ่ม+เปลี่ยนข้อความทันทีเมื่อส่งฟอร์ม (ลดอาการเหมือนค้าง/กดซ้ำ) ---------- */
    ['loginForm','form2fa','formReset2fa'].forEach(function (fid) {
        var f = $(fid);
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

    /* ---------- ช่อง OTP: เฉพาะตัวเลข, ส่งอัตโนมัติเมื่อครบ 6 หลัก (ครั้งเดียว) ---------- */
    var otp = $('otp_code'), form2fa = $('form2fa');
    if (otp && form2fa) {
        var sent = false;
        otp.focus();
        otp.addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '').slice(0, 6);
            if (this.value.length === 6 && !sent) {
                sent = true;
                var b = $('btnVerify2fa'); if (b) b.disabled = true;
                form2fa.submit();
            }
        });
    }
})();
</script>
</body>
</html>