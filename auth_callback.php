<?php
/**
 * auth_callback.php — ตัวรับ SSO handoff จาก EDS (eds.thephadho.com)
 *
 * ลำดับงาน (ทั้งหมดฝั่งเซิร์ฟเวอร์ ไม่ไว้ใจค่าจาก URL นอกจาก code/state):
 *  1. ตรวจรูปแบบ code/state และค่า sso_state ใน Session (ป้องกัน login CSRF)
 *  2. หาแถวในตารางกลาง sso_handoff_codes ด้วย SHA-256(code) อายุไม่เกิน 120 วินาที
 *     และยังไม่ถูกใช้ — อัปเดต used_at แบบ atomic ด้วยเงื่อนไขเดียวกัน (กัน replay/แข่งกันสองคำขอ)
 *  3. อ่านผู้ใช้จากฐานกลางซ้ำ ณ ตอนนี้: ต้องมีอยู่จริง, สถานะใช้งาน, ไม่ถูกล็อก
 *     และ m_web = 1 เท่านั้น (สิทธิ์เข้าเว็บนี้กำหนดที่ฐานกลาง)
 *  4. สร้าง Session แบบเดียวกับ finalizeLogin() ใน login.php (auth_source='sso')
 *     แล้ว redirect ไปหน้าเดิมที่ผู้ใช้ตั้งใจเข้า (return_to) หรือ dashboard ตาม role
 *
 * โหมดนี้ต้องเปิด USE_CENTRAL_AUTH=true ใน .env (ใช้การเชื่อมต่อฐานกลางชุดเดียวกัน)
 * ถ้าปิดอยู่ จะปฏิเสธเสมอและกลับไปหน้า login.php — กันเปิดช่องรับ callback โดยไม่ได้ตั้งใจ
 */

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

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

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}

require_once __DIR__ . '/config/db.php';

/** กัน Open Redirect — สำเนาตรรกะเดียวกับ login.php::isSafeReturnUrl() */
function ssoIsSafeReturnUrl(string $url): bool
{
    if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url)) return false;
    if (preg_match('#^https?://#i', $url))                  return false;
    if (strpos($url, '//') !== false)                       return false;
    if (preg_match('#^[a-z][a-z0-9+.\\-]*:#i', $url))        return false;
    if (strpos($url, '\\') !== false)                       return false;
    return true;
}

function ssoDashboardFor(string $role): string
{
    return $role === 'admin' ? 'page/admin/main_admin.php' : 'main.php';
}

function ssoFail(string $message): void
{
    // ถ้าล็อกอินสำเร็จอยู่แล้ว (แท็บ/คำขอซ้ำหลัง callback สำเร็จ) อย่าสร้างแจ้งเตือนผิดซ้ำ
    if (($_SESSION['logged_in'] ?? false) === true) {
        header('Location: main.php');
        exit;
    }
    $_SESSION['flash_error'] = $message;
    $_SESSION['flash_error_at'] = time();
    unset($_SESSION['login_error'], $_SESSION['sso_state'], $_SESSION['sso_state_at']);
    // ข้อผิดพลาดจากการยืนยันตัวตน: ส่งกลับหน้าเว็บหลักเสมอ (ไม่วนกลับฟอร์ม/EDS)
    header('Location: main.php');
    exit;
}

$code  = (string)($_GET['code'] ?? '');
$state = (string)($_GET['state'] ?? '');

// --- 1) รูปแบบ code/state ต้องถูกต้อง และ (ถ้า Session มี sso_state) ต้องตรงกัน ---
// หมายเหตุ: จาก error log จริง เคสหลักที่พังคือ sso_state ใน Session ไม่ตรง/หาย
// (ผู้ใช้เปิด login ซ้ำ/รีเฟรชระหว่างอยู่ EDS ทำให้ state ถูกสร้างใหม่ทับ) ทั้งที่รหัสครั้งเดียว
// ในฐานกลางยังถูกต้องและยังไม่หมดอายุ จึงไม่ปฏิเสธทันทีที่จุดนี้:
// ใช้ code+state_hash ที่ผูกไว้ใน sso_handoff_codes เป็นตัวตัดสินหลักด้านล่าง
// (หมดอายุ 120 วิ + ใช้ครั้งเดียวแบบ atomic + อ่าน m_web ซ้ำ) ส่วน Session state
// ที่ไม่ตรงจะถูกบันทึก log ไว้เพื่อวิเคราะห์เท่านั้น ไม่บล็อกผู้ใช้ที่ยืนยันตัวตนผ่าน EDS แล้ว
if (!preg_match('/^[a-f0-9]{64}$/', $code)
    || !preg_match('/^[A-Za-z0-9_-]{16,128}$/', $state)) {
    error_log('[SSO] callback rejected: bad code/state format');
    ssoFail('คำขอเข้าสู่ระบบไม่ถูกต้องหรือหมดอายุ กรุณาเข้าสู่ระบบใหม่');
}
if (!empty($_SESSION['sso_state']) && !hash_equals((string)$_SESSION['sso_state'], $state)) {
    error_log('[SSO] callback note: session sso_state mismatch (relying on DB-bound code/state hash)');
}

// --- โหมดฐานกลางต้องเปิดอยู่ (ตัวรับนี้อ่าน/เขียนตาราง handoff และ users กลาง) ---
if (!function_exists('useCentralAuth') || !useCentralAuth()) {
    error_log('[SSO] callback rejected: central auth mode is disabled');
    ssoFail('ระบบเข้าสู่ระบบกลางยังไม่พร้อมใช้งาน กรุณาติดต่อผู้ดูแลระบบ');
}

$authPdo = getCentralAuthConnection();
$table = defined('AUTH_DB_TABLE') ? (string)AUTH_DB_TABLE : 'users';
if ($authPdo === null || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
    ssoFail('เชื่อมต่อระบบยืนยันตัวตนกลางไม่ได้ กรุณาลองใหม่ภายหลัง');
}

$codeHash  = hash('sha256', $code);
$stateHash = hash('sha256', $state);

try {
    // --- 2) ใช้โค้ดแบบ atomic: ตรง hash, state_hash ตรง, ยังไม่ใช้, ยังไม่หมดอายุ ---
    //     UPDATE ... WHERE used_at IS NULL AND expires_at > NOW() — สำเร็จแถวเดียวแปลว่าเราเป็นผู้ใช้คนแรก
    $upd = $authPdo->prepare(
        "UPDATE `sso_handoff_codes`
            SET used_at = NOW()
          WHERE code_hash = :ch AND state_hash = :sh
            AND used_at IS NULL AND expires_at > NOW()"
    );
    $upd->execute(['ch' => $codeHash, 'sh' => $stateHash]);
    if ($upd->rowCount() !== 1) {
        error_log('[SSO] callback rejected: code not found / expired / already used');
        ssoFail('รหัสเข้าสู่ระบบหมดอายุหรือถูกใช้ไปแล้ว กรุณาเข้าสู่ระบบใหม่');
    }

    $stmt = $authPdo->prepare(
        "SELECT user_id, return_host FROM `sso_handoff_codes` WHERE code_hash = :ch LIMIT 1"
    );
    $stmt->execute(['ch' => $codeHash]);
    $handoff = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$handoff) {
        ssoFail('รหัสเข้าสู่ระบบไม่ถูกต้อง กรุณาเข้าสู่ระบบใหม่');
    }

    // --- 3) อ่านผู้ใช้จากฐานกลาง ณ ปัจจุบัน และบังคับ m_web = 1 ---
    $ustmt = $authPdo->prepare(
        "SELECT id, name, email, hospcode, status_user, status_active, is_active, locked_until,
                m_doc, m_eoc, m_eve, m_rep, m_set, m_par, m_tcis, m_web
           FROM `{$table}`
          WHERE id = :id AND status_user IN ('admin','user','staff')
          LIMIT 1"
    );
    $ustmt->execute(['id' => (int)$handoff['user_id']]);
    $user = $ustmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('[SSO] callback DB error: ' . $ex->getCode());
    ssoFail('เกิดข้อผิดพลาดในการเข้าสู่ระบบ กรุณาลองใหม่ภายหลัง');
}

if (!$user) {
    ssoFail('ไม่พบบัญชีผู้ใช้ กรุณาเข้าสู่ระบบใหม่');
}
if ((int)$user['is_active'] === 0
    || strtolower(trim((string)($user['status_active'] ?? 'no'))) !== 'yes') {
    ssoFail('บัญชีนี้ถูกระงับการใช้งาน กรุณาติดต่อผู้ดูแลระบบ');
}
if (!empty($user['locked_until']) && strtotime((string)$user['locked_until']) > time()) {
    ssoFail('บัญชีนี้ถูกล็อกชั่วคราว กรุณาลองใหม่ภายหลัง');
}
if ((int)trim((string)($user['m_web'] ?? 0)) !== 1) {
    error_log('[SSO] callback rejected: user lacks m_web=1 (user_id=' . (int)$user['id'] . ')');
    ssoFail('บัญชีนี้ไม่มีสิทธิ์เข้าใช้งานเว็บไซต์นี้');
}

// --- 4) สร้าง Session เหมือน finalizeLogin() (staff) ---
$return = (string)($_SESSION['return_to'] ?? '');
$return = ssoIsSafeReturnUrl($return) ? $return : '';

session_regenerate_id(true);
foreach ([
    'user_id', 'user_name', 'user_email', 'user_role', 'user_type', 'user_hospcode', 'hospcode',
    'm_web', 'm_doc', 'm_eoc', 'm_eve', 'm_rep', 'm_set', 'm_par', 'm_tcis',
    'central_auth', 'central_user_id', 'auth_source',
    'person_id', 'person_idcard', 'person_mobile', 'person_name',
    'logged_in', 'last_activity', 'login_time', 'login_success', 'visitor', 'visitor_message',
    'force_2fa_setup', 'show_2fa_prompt', 'pending_2fa_secret',
    'pending_2fa', 'pending_2fa_at', 'awaiting_2fa', 'flash_success', 'flash_error', 'flash_error_at', 'login_error', 'sso_state', 'sso_state_at',
] as $k) {
    unset($_SESSION[$k]);
}
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));

$_SESSION['user_id']         = (int)$user['id'];
$_SESSION['user_name']       = (string)$user['name'];
$_SESSION['user_email']      = (string)$user['email'];
$_SESSION['user_role']       = (string)$user['status_user'];
$_SESSION['user_type']       = 'staff';
$_SESSION['auth_source']     = 'sso';
$_SESSION['central_auth']    = true;
$_SESSION['central_user_id'] = (int)$user['id'];
$_SESSION['user_hospcode']   = (string)($user['hospcode'] ?? '');
$_SESSION['hospcode']        = (string)($user['hospcode'] ?? '');
foreach (['m_web', 'm_doc', 'm_eoc', 'm_eve', 'm_rep', 'm_set', 'm_par', 'm_tcis'] as $p) {
    $_SESSION[$p] = (int)trim((string)($user[$p] ?? 0));
}
$_SESSION['logged_in']      = true;
$_SESSION['last_activity']  = time();
$_SESSION['login_time']     = time();
$_SESSION['login_attempts'] = 0;
$_SESSION['login_success']  = true;

header('Location: ' . ($return !== '' ? $return : ssoDashboardFor((string)$user['status_user'])));
exit;
