<?php
/**
 * =============================================
 * ระบบป้องกันภัยคุกคามภายนอก
 * สำนักงานสาธารณสุขอำเภอเทพา
 * =============================================
 * ไฟล์นี้ทำหน้าที่ป้องกันการโจมตีจากภายนอกทุกประเภท
 * รวมถึง SQL Injection, XSS, CSRF, Session Hijacking,
 * Brute Force, DDoS, และอื่นๆ
 * =============================================
 */

// =============================================
// เริ่มต้น Session
// =============================================
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// =============================================
// ตั้งค่า Timezone
// =============================================
date_default_timezone_set('Asia/Bangkok');

// =============================================
// 1. ป้องกัน SQL Injection
// =============================================
/**
 * กรองข้อมูล Input เพื่อป้องกัน SQL Injection และ XSS
 * @param mixed $data ข้อมูลที่ต้องการกรอง
 * @return mixed ข้อมูลที่ถูกกรองแล้ว
 */
function sanitize_input($data) {
    if (is_array($data)) {
        return array_map('sanitize_input', $data);
    }
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data, ENT_QUOTES, 'UTF-8');
    return $data;
}

// =============================================
// 2. ป้องกัน XSS (Cross-Site Scripting)
// =============================================
/**
 * กรองข้อมูล Output เพื่อป้องกัน XSS
 * @param mixed $data ข้อมูลที่ต้องการกรอง
 * @return mixed ข้อมูลที่ถูกกรองแล้ว
 */
function sanitize_output($data) {
    if (is_array($data)) {
        return array_map('sanitize_output', $data);
    }
    return htmlspecialchars($data, ENT_QUOTES, 'UTF-8');
}

// =============================================
// 3. ตรวจสอบ CSRF Token
// =============================================
/**
 * สร้าง CSRF Token
 * @return string CSRF Token
 */
function generate_csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        // ใช้ SALT จาก config (constant)
        $_SESSION['csrf_token'] = hash_hmac('sha256', bin2hex(random_bytes(32)), SALT);
    }
    return $_SESSION['csrf_token'];
}

/**
 * ตรวจสอบ CSRF Token
 * @param string $token Token ที่ต้องการตรวจสอบ
 * @return bool true = ถูกต้อง, false = ไม่ถูกต้อง
 */
function verify_csrf_token($token) {
    if (!isset($_SESSION['csrf_token']) || $token !== $_SESSION['csrf_token']) {
        return false;
    }
    return true;
}

// =============================================
// 4. ป้องกัน Session Hijacking
// =============================================
/**
 * สร้าง Session ใหม่เพื่อป้องกัน Session Hijacking
 */
function regenerate_session() {
    session_regenerate_id(true);
    $_SESSION['ip_address'] = $_SERVER['REMOTE_ADDR'];
    $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'];
    $_SESSION['last_activity'] = time();
}

/**
 * ตรวจสอบความถูกต้องของ Session
 * @return bool true = ถูกต้อง, false = ไม่ถูกต้อง
 */
function validate_session() {
    if (isset($_SESSION['ip_address']) && $_SESSION['ip_address'] !== $_SERVER['REMOTE_ADDR']) {
        session_destroy();
        return false;
    }
    if (isset($_SESSION['user_agent']) && $_SESSION['user_agent'] !== $_SERVER['HTTP_USER_AGENT']) {
        session_destroy();
        return false;
    }
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > 3600)) {
        session_destroy();
        return false;
    }
    $_SESSION['last_activity'] = time();
    return true;
}

// =============================================
// 5. ป้องกัน Brute Force Attack
// =============================================
/**
 * ตรวจสอบการพยายามเข้าสู่ระบบเกินจำนวนที่กำหนด
 * @param string $key คีย์สำหรับระบุการกระทำ
 * @param int $max_attempts จำนวนครั้งสูงสุดที่อนุญาต
 * @param int $timeout เวลาที่ต้องรอ (วินาที)
 * @return bool true = ยังไม่เกิน, false = เกินแล้ว
 */
function check_brute_force($key, $max_attempts = 5, $timeout = 300) {
    if (!isset($_SESSION['attempts'])) {
        $_SESSION['attempts'] = [];
    }
    
    $current_time = time();
    $ip = $_SERVER['REMOTE_ADDR'];
    $key = md5($ip . $key);
    
    // ล้างข้อมูลเก่า
    foreach ($_SESSION['attempts'] as $k => $data) {
        if ($current_time - $data['time'] > $timeout) {
            unset($_SESSION['attempts'][$k]);
        }
    }
    
    // ตรวจสอบจำนวนครั้ง
    $attempts = 0;
    foreach ($_SESSION['attempts'] as $data) {
        if ($data['key'] === $key) {
            $attempts++;
        }
    }
    
    if ($attempts >= $max_attempts) {
        return false;
    }
    
    return true;
}

/**
 * บันทึกการพยายามเข้าสู่ระบบ
 * @param string $key คีย์สำหรับระบุการกระทำ
 */
function log_attempt($key) {
    $ip = $_SERVER['REMOTE_ADDR'];
    $_SESSION['attempts'][] = [
        'key' => md5($ip . $key),
        'time' => time()
    ];
}

// =============================================
// 6. ตรวจสอบ IP ที่ถูกบล็อก
// =============================================
/**
 * ตรวจสอบว่า IP ถูกบล็อกหรือไม่
 * @param string $ip IP ที่ต้องการตรวจสอบ
 * @return bool true = ถูกบล็อก, false = ไม่ถูกบล็อก
 */
function is_ip_blocked($ip) {
    $blocked_ips = [
        // '192.168.1.100',          // บล็อก IP เดี่ยว
        // '10.0.0.0/8',             // บล็อก Range
        // '203.0.113.0/24',         // บล็อก Subnet
    ];
    
    foreach ($blocked_ips as $blocked_ip) {
        if (strpos($blocked_ip, '/') !== false) {
            // CIDR format
            list($subnet, $mask) = explode('/', $blocked_ip);
            $ip_long = ip2long($ip);
            $subnet_long = ip2long($subnet);
            $mask_long = -1 << (32 - $mask);
            if (($ip_long & $mask_long) === ($subnet_long & $mask_long)) {
                return true;
            }
        } else {
            if ($ip === $blocked_ip) {
                return true;
            }
        }
    }
    return false;
}

// =============================================
// 7. ตรวจสอบ User Agent ที่เป็นอันตราย
// =============================================
/**
 * ตรวจสอบว่า User Agent เป็นอันตรายหรือไม่
 * @param string $user_agent User Agent ที่ต้องการตรวจสอบ
 * @return bool true = เป็นอันตราย, false = ปลอดภัย
 */
function is_malicious_agent($user_agent) {
    $malicious_agents = [
        'bot', 'spider', 'crawler', 'scanner', 'curl', 'wget',
        'python', 'java', 'perl', 'ruby', 'php', 'james',
        'zgrab', 'masscan', 'nmap', 'nikto', 'sqlmap',
        'nessus', 'openvas', 'burp', 'zap', 'acunetix',
        'netsparker', 'wpscan', 'joomscan', 'droopescan'
    ];
    
    foreach ($malicious_agents as $agent) {
        if (stripos($user_agent, $agent) !== false) {
            return true;
        }
    }
    return false;
}

// =============================================
// 8. ตรวจสอบและป้องกัน File Upload
// =============================================
/**
 * ตรวจสอบความปลอดภัยของไฟล์ที่อัปโหลด
 * @param array $file ข้อมูลไฟล์จาก $_FILES
 * @param array $allowed_types ประเภทไฟล์ที่อนุญาต
 * @return array รายการข้อผิดพลาด (ถ้ามี)
 */
function validate_file_upload($file, $allowed_types = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx']) {
    $errors = [];
    
    // ตรวจสอบว่ามีการอัปโหลดไฟล์จริง
    if (!isset($file['tmp_name']) || empty($file['tmp_name'])) {
        $errors[] = 'ไม่พบไฟล์ที่อัปโหลด';
        return $errors;
    }
    
    // ตรวจสอบขนาดไฟล์ (5MB)
    if ($file['size'] > 5 * 1024 * 1024) {
        $errors[] = 'ไฟล์มีขนาดใหญ่เกินไป (สูงสุด 5MB)';
    }
    
    // ตรวจสอบประเภทไฟล์
    $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($file_ext, $allowed_types)) {
        $errors[] = 'ประเภทไฟล์ไม่ถูกต้อง (อนุญาต: ' . implode(', ', $allowed_types) . ')';
    }
    
    // ตรวจสอบ MIME Type
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime_type = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        
        $allowed_mimes = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        ];
        
        if (isset($allowed_mimes[$file_ext]) && $mime_type !== $allowed_mimes[$file_ext]) {
            $errors[] = 'ไฟล์ไม่ถูกต้อง (MIME type ไม่ตรง)';
        }
    }
    
    // ตรวจสอบไฟล์ที่เป็นอันตราย
    if ($file['size'] > 0) {
        $content = file_get_contents($file['tmp_name']);
        $dangerous_patterns = [
            '/<\?php/', '/<?php/', '/<script/', '/eval\(/', '/base64_decode/',
            '/system\(/', '/exec\(/', '/shell_exec\(/', '/passthru\(/',
            '/popen\(/', '/proc_open\(/', '/pcntl_exec\(/'
        ];
        foreach ($dangerous_patterns as $pattern) {
            if (preg_match($pattern, $content)) {
                $errors[] = 'ไฟล์มีโค้ดที่เป็นอันตราย';
                break;
            }
        }
    }
    
    return $errors;
}

// =============================================
// 9. สร้าง Captcha
// =============================================
/**
 * สร้างรหัส Captcha
 * @return string รหัส Captcha
 */
function generate_captcha() {
    $code = substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ23456789'), 0, 6);
    $_SESSION['captcha_code'] = $code;
    return $code;
}

/**
 * ตรวจสอบรหัส Captcha
 * @param string $code รหัสที่ผู้ใช้ป้อน
 * @return bool true = ถูกต้อง, false = ไม่ถูกต้อง
 */
function verify_captcha($code) {
    if (!isset($_SESSION['captcha_code']) || $code !== $_SESSION['captcha_code']) {
        return false;
    }
    unset($_SESSION['captcha_code']);
    return true;
}

/**
 * สร้างรูปภาพ Captcha (ต้องมี GD Library)
 * @param int $width ความกว้างของรูป
 * @param int $height ความสูงของรูป
 * @return string รหัส Captcha
 */
function generate_captcha_image($width = 150, $height = 50) {
    $code = generate_captcha();
    
    // สร้างภาพ
    $image = imagecreatetruecolor($width, $height);
    $bg_color = imagecolorallocate($image, 255, 255, 255);
    $text_color = imagecolorallocate($image, 0, 0, 0);
    $line_color = imagecolorallocate($image, 200, 200, 200);
    
    imagefilledrectangle($image, 0, 0, $width, $height, $bg_color);
    
    // เพิ่มเส้นรบกวน
    for ($i = 0; $i < 5; $i++) {
        imageline($image, rand(0, $width), rand(0, $height), rand(0, $width), rand(0, $height), $line_color);
    }
    
    // เพิ่มจุดรบกวน
    for ($i = 0; $i < 50; $i++) {
        imagesetpixel($image, rand(0, $width), rand(0, $height), $line_color);
    }
    
    // วาดข้อความ
    $font_size = 24;
    $x = ($width - (strlen($code) * 18)) / 2;
    $y = ($height - $font_size) / 2 + $font_size;
    
    for ($i = 0; $i < strlen($code); $i++) {
        $char_color = imagecolorallocate($image, rand(0, 100), rand(0, 100), rand(0, 100));
        imagestring($image, 5, $x + ($i * 18), $y - 5, $code[$i], $char_color);
    }
    
    // ส่งออกเป็นภาพ
    header('Content-Type: image/png');
    imagepng($image);
    imagedestroy($image);
    
    return $code;
}

// =============================================
// 10. สร้าง Hash Password ที่ปลอดภัย
// =============================================
/**
 * แฮชรหัสผ่านด้วย Bcrypt
 * @param string $password รหัสผ่านที่ต้องการแฮช
 * @return string รหัสผ่านที่ถูกแฮชแล้ว
 */
function hash_password($password) {
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
}

/**
 * ตรวจสอบรหัสผ่านกับแฮช
 * @param string $password รหัสผ่านที่ป้อน
 * @param string $hash แฮชที่เก็บไว้
 * @return bool true = ถูกต้อง, false = ไม่ถูกต้อง
 */
function verify_password($password, $hash) {
    return password_verify($password, $hash);
}

// =============================================
// 11. ตรวจสอบ Rate Limiting
// =============================================
/**
 * ตรวจสอบและจำกัดจำนวนคำขอ
 * @param string $key คีย์สำหรับระบุการกระทำ
 * @param int $limit จำนวนที่อนุญาต
 * @param int $time_window ช่วงเวลา (วินาที)
 * @return bool true = ยังไม่เกิน, false = เกินแล้ว
 */
function rate_limiting($key, $limit = 60, $time_window = 60) {
    $ip = $_SERVER['REMOTE_ADDR'];
    $cache_key = 'rate_limit_' . md5($ip . $key);
    
    // ใช้ session เก็บข้อมูล
    if (!isset($_SESSION['rate_limit'])) {
        $_SESSION['rate_limit'] = [];
    }
    
    $current_time = time();
    $window_start = $current_time - $time_window;
    
    // ล้างข้อมูลเก่า
    foreach ($_SESSION['rate_limit'] as $k => $data) {
        if ($data['time'] < $window_start) {
            unset($_SESSION['rate_limit'][$k]);
        }
    }
    
    // นับจำนวนคำขอ
    $count = 0;
    foreach ($_SESSION['rate_limit'] as $data) {
        if ($data['key'] === $cache_key) {
            $count++;
        }
    }
    
    if ($count >= $limit) {
        return false;
    }
    
    // บันทึกคำขอ
    $_SESSION['rate_limit'][] = [
        'key' => $cache_key,
        'time' => $current_time
    ];
    
    return true;
}

// =============================================
// 12. สร้าง Security Headers
// =============================================
/**
 * ตั้งค่า Security Headers
 */
function set_security_headers() {
    // ป้องกัน Clickjacking
    header('X-Frame-Options: SAMEORIGIN');
    
    // ป้องกัน XSS
    header('X-XSS-Protection: 1; mode=block');
    
    // ป้องกัน MIME Type Sniffing
    header('X-Content-Type-Options: nosniff');
    
    // ควบคุม Referrer
    header('Referrer-Policy: strict-origin-when-cross-origin');
    
    // Content Security Policy (CSP)
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com https://maps.googleapis.com https://connect.facebook.net https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdnjs.cloudflare.com https://cdn.jsdelivr.net; font-src 'self' https://fonts.gstatic.com https://cdnjs.cloudflare.com; img-src 'self' data: https://images.unsplash.com https://*.facebook.com https://*.fbcdn.net https://i.ytimg.com; connect-src 'self' https://*.facebook.com https://connect.facebook.net; frame-src https://www.facebook.com https://*.facebook.com https://www.youtube.com https://www.youtube-nocookie.com;");
    
    // HSTS (เฉพาะ Production)
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host !== 'localhost' && $host !== '127.0.0.1' && strpos($host, '.test') === false) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');
    }
}

// =============================================
// 13. ตรวจสอบและป้องกันการเข้าถึงโดยตรง
// =============================================
/**
 * ป้องกันการเข้าถึงไฟล์โดยตรง
 * @param array $allowed_files รายชื่อไฟล์ที่อนุญาตให้เข้าถึงโดยตรง
 * @param array $allowed_extensions รายชื่อนามสกุลไฟล์ที่อนุญาตให้เข้าถึงโดยตรง
 */
function prevent_direct_access($allowed_files = ['index.php', 'main.php'], $allowed_extensions = []) {
    $current_file = basename($_SERVER['SCRIPT_FILENAME']);
    $current_path = $_SERVER['SCRIPT_FILENAME'];
    $file_extension = strtolower(pathinfo($current_file, PATHINFO_EXTENSION));
    
    // ตรวจสอบว่าเป็นไฟล์ที่อนุญาตโดยตรง
    if (in_array($current_file, $allowed_files)) {
        return true;
    }
    
    // ตรวจสอบนามสกุลไฟล์ที่อนุญาต
    if (!empty($allowed_extensions) && in_array($file_extension, $allowed_extensions)) {
        return true;
    }
    
    // ตรวจสอบว่าไฟล์อยู่ในโฟลเดอร์ที่อนุญาต
    $allowed_dirs = [
        '/css/', '/js/', '/img/', '/images/', '/fonts/', '/assets/',
        '/uploads/', '/files/', '/downloads/', '/error/', '/logs/'
    ];
    foreach ($allowed_dirs as $dir) {
        if (strpos($current_path, $dir) !== false) {
            return true;
        }
    }
    
    // ถ้าไม่ผ่านเงื่อนไขใดเลย => ป้องกันการเข้าถึง
    if (!defined('ALLOW_ACCESS')) {
        security_log('Direct access attempt to: ' . $current_file, 'warning');
        header('HTTP/1.1 403 Forbidden');
        die('<!DOCTYPE html>
        <html lang="th">
        <head><meta charset="UTF-8"><title>403 - ไม่อนุญาต</title>
        <style>body{font-family:Sarabun,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;background:#0a2e3a;color:white;text-align:center;padding:20px;}
        .error-code{font-size:6rem;font-weight:800;color:#f6c445;}
        .btn{display:inline-block;padding:0.9rem 2.5rem;background:#f6c445;color:#0a2e3a;text-decoration:none;border-radius:50px;font-weight:600;transition:0.3s;}
        .btn:hover{background:#f8d76a;transform:translateY(-3px);}
        </style>
        </head>
        <body>
        <div><div class="error-code">403</div>
        <h1>ไม่อนุญาตให้เข้าถึงไฟล์นี้</h1>
        <p style="opacity:0.8;margin:1rem 0 2rem;">กรุณากลับไปยังหน้าแรก</p>
        <a href="main.php" class="btn">กลับไปหน้าแรก</a>
        </div>
        </body>
        </html>');
    }
}

// =============================================
// 14. ระบบ Log การโจมตี
// =============================================
/**
 * บันทึกเหตุการณ์ด้านความปลอดภัย
 * @param string $message ข้อความที่ต้องการบันทึก
 * @param string $type ประเภทของเหตุการณ์ (info, warning, error, critical)
 */
function security_log($message, $type = 'warning') {
    $log_file = __DIR__ . '/logs/security.log';
    $log_dir = dirname($log_file);
    
    if (!is_dir($log_dir)) {
        mkdir($log_dir, 0755, true);
    }
    
    $timestamp = date('Y-m-d H:i:s');
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';
    $request_uri = $_SERVER['REQUEST_URI'] ?? 'Unknown';
    $log_entry = "[$timestamp] [$type] [$ip] [$request_uri] $message - User-Agent: $user_agent\n";
    
    file_put_contents($log_file, $log_entry, FILE_APPEND | LOCK_EX);
    
    // ถ้าเป็น Critical ให้ส่งอีเมลแจ้งเตือน (ถ้ามีการตั้งค่า)
    if ($type === 'critical' && defined('ADMIN_EMAIL')) {
        // mail(ADMIN_EMAIL, 'Security Alert', $log_entry);
    }
}

// =============================================
// 15. ระบบป้องกัน DDoS (ขั้นพื้นฐาน)
// =============================================
/**
 * ตรวจจับและป้องกัน DDoS Attack
 */
function ddos_protection() {
    $ip = $_SERVER['REMOTE_ADDR'];
    $cache_key = 'ddos_' . md5($ip);
    
    if (!isset($_SESSION['ddos'])) {
        $_SESSION['ddos'] = [];
    }
    
    $current_time = time();
    $window_start = $current_time - 10; // 10 วินาที
    
    // ล้างข้อมูลเก่า
    foreach ($_SESSION['ddos'] as $k => $data) {
        if ($data['time'] < $window_start) {
            unset($_SESSION['ddos'][$k]);
        }
    }
    
    // นับจำนวนคำขอ
    $count = 0;
    foreach ($_SESSION['ddos'] as $data) {
        if ($data['key'] === $cache_key) {
            $count++;
        }
    }
    
    // ถ้ามากกว่า 30 ครั้งใน 10 วินาที
    if ($count > 30) {
        security_log('Possible DDoS attack detected from IP: ' . $ip, 'critical');
        header('HTTP/1.1 429 Too Many Requests');
        header('Retry-After: 60');
        die('<!DOCTYPE html>
        <html lang="th">
        <head><meta charset="UTF-8"><title>429 - Too Many Requests</title>
        <style>body{font-family:Sarabun,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;background:#0a2e3a;color:white;text-align:center;padding:20px;}
        .error-code{font-size:6rem;font-weight:800;color:#f6c445;}
        </style>
        </head>
        <body>
        <div><div class="error-code">429</div>
        <h1>มีคำขอมากเกินไป</h1>
        <p style="opacity:0.8;margin:1rem 0;">กรุณารอสักครู่แล้วลองใหม่</p>
        </div>
        </body>
        </html>');
    }
    
    $_SESSION['ddos'][] = [
        'key' => $cache_key,
        'time' => $current_time
    ];
}

// =============================================
// 16. ฟังก์ชันหลักในการตรวจสอบความปลอดภัย
// =============================================
/**
 * เรียกใช้ระบบป้องกันทั้งหมด
 */
function run_security_checks() {
    // ตั้งค่า Security Headers
    set_security_headers();
    
    // ตรวจสอบ DDoS
    ddos_protection();
    
    // ตรวจสอบ IP ถูกบล็อก
    if (is_ip_blocked($_SERVER['REMOTE_ADDR'])) {
        security_log('Blocked IP attempted to access: ' . $_SERVER['REMOTE_ADDR'], 'warning');
        header('HTTP/1.1 403 Forbidden');
        die('<!DOCTYPE html>
        <html lang="th">
        <head><meta charset="UTF-8"><title>403 - ไม่อนุญาต</title>
        <style>body{font-family:Sarabun,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;background:#0a2e3a;color:white;text-align:center;padding:20px;}
        .error-code{font-size:6rem;font-weight:800;color:#f6c445;}
        </style>
        </head>
        <body>
        <div><div class="error-code">403</div>
        <h1>ไม่อนุญาตให้เข้าถึง</h1>
        <p style="opacity:0.8;margin:1rem 0;">IP ของคุณถูกบล็อก</p>
        </div>
        </body>
        </html>');
    }
    
    // ตรวจสอบ User Agent ที่เป็นอันตราย
    if (isset($_SERVER['HTTP_USER_AGENT']) && is_malicious_agent($_SERVER['HTTP_USER_AGENT'])) {
        security_log('Malicious user agent detected: ' . $_SERVER['HTTP_USER_AGENT'], 'warning');
        header('HTTP/1.1 403 Forbidden');
        die('Access denied.');
    }
    
    // ตรวจสอบ Rate Limiting
    if (!rate_limiting('page_access', 100, 60)) {
        security_log('Rate limit exceeded from IP: ' . $_SERVER['REMOTE_ADDR'], 'warning');
        header('HTTP/1.1 429 Too Many Requests');
        header('Retry-After: 60');
        die('Too many requests. Please try again later.');
    }
    
    // ตรวจสอบ Session
    if (!validate_session()) {
        session_destroy();
        session_start();
        regenerate_session();
    }
}

// =============================================
// 17. ฟังก์ชันป้องกันการโจมตีจาก Query String
// =============================================
/**
 * ตรวจสอบและป้องกัน Query String ที่เป็นอันตราย
 */
function sanitize_query_string() {
    if (!empty($_SERVER['QUERY_STRING'])) {
        $query = $_SERVER['QUERY_STRING'];
        $dangerous_patterns = [
            '/(;|<|>|\'|"|\)|%0A|%0D|%22|%27|%3C|%3E|%00).*(union|select|insert|cast|set|declare|drop|update|md5|benchmark|exec|execute|alter|delete|create|truncate)/i',
            '/\.\.\/\.\./',
            '/(localhost|loopback|127\.0\.0\.1)/i',
            '/(boot\.ini|etc\/passwd|self\/environ)/i',
            '/(sp_executesql)/i',
            '/\b(OR|AND)\s+[\d\w]+\s*=\s*[\d\w]+/i'
        ];
        
        foreach ($dangerous_patterns as $pattern) {
            if (preg_match($pattern, $query)) {
                security_log('SQL Injection attempt detected in query string: ' . $query, 'critical');
                header('HTTP/1.1 403 Forbidden');
                die('<!DOCTYPE html>
                <html lang="th">
                <head><meta charset="UTF-8"><title>403 - ไม่อนุญาต</title>
                <style>body{font-family:Sarabun,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;background:#0a2e3a;color:white;text-align:center;padding:20px;}
                .error-code{font-size:6rem;font-weight:800;color:#f6c445;}
                </style>
                </head>
                <body>
                <div><div class="error-code">403</div>
                <h1>ตรวจพบการพยายามโจมตี</h1>
                <p style="opacity:0.8;margin:1rem 0;">คำขอของคุณถูกปฏิเสธ</p>
                </div>
                </body>
                </html>');
            }
        }
    }
}

// =============================================
// 18. ตรวจสอบและป้องกันการโจมตีจาก POST Data
// =============================================
/**
 * ตรวจสอบและป้องกัน POST Data ที่เป็นอันตราย
 */
function sanitize_post_data() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST)) {
        foreach ($_POST as $key => $value) {
            if (is_string($value)) {
                $dangerous_patterns = [
                    '/<\?php/', '/<?php/', '/<script/', '/eval\(/', '/base64_decode/',
                    '/system\(/', '/exec\(/', '/shell_exec\(/', '/passthru\(/',
                    '/(union|select|insert|cast|set|declare|drop|update|md5|benchmark)/i'
                ];
                foreach ($dangerous_patterns as $pattern) {
                    if (preg_match($pattern, $value)) {
                        security_log('Potential attack detected in POST data: ' . $key, 'critical');
                        header('HTTP/1.1 403 Forbidden');
                        die('Access denied.');
                    }
                }
            }
        }
    }
}

// =============================================
// 19. ระบบแจ้งเตือนความปลอดภัย (Email Alert)
// =============================================
/**
 * ส่งอีเมลแจ้งเตือนเหตุการณ์สำคัญ
 * @param string $subject หัวข้ออีเมล
 * @param string $message เนื้อหาอีเมล
 * @param string $to ผู้รับ (ถ้าไม่ระบุจะใช้ ADMIN_EMAIL)
 */
function send_security_alert($subject, $message, $to = null) {
    if (!defined('ADMIN_EMAIL')) {
        return false;
    }
    
    $to = $to ?? ADMIN_EMAIL;
    $headers = "From: Security System <noreply@" . $_SERVER['HTTP_HOST'] . ">\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
    
    $full_message = "เวลา: " . date('Y-m-d H:i:s') . "\n";
    $full_message .= "IP: " . ($_SERVER['REMOTE_ADDR'] ?? 'Unknown') . "\n";
    $full_message .= "URL: " . ($_SERVER['REQUEST_URI'] ?? 'Unknown') . "\n";
    $full_message .= "---\n" . $message . "\n";
    
    return mail($to, $subject, $full_message, $headers);
}

// =============================================
// 20. ฟังก์ชันตรวจสอบ SSL Certificate
// =============================================
/**
 * ตรวจสอบว่าเว็บไซต์ใช้ SSL หรือไม่
 * @return bool true = ใช้ SSL, false = ไม่ใช้ SSL
 */
function is_ssl() {
    if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
        return true;
    }
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') {
        return true;
    }
    if (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on') {
        return true;
    }
    return false;
}

// =============================================
// 21. เริ่มต้นระบบป้องกัน
// =============================================

// ตรวจสอบและป้องกัน Query String
sanitize_query_string();

// ตรวจสอบและป้องกัน POST Data
sanitize_post_data();

// =============================================
// ตรวจสอบและป้องกันการเข้าถึงไฟล์โดยตรง
// =============================================

// กำหนดไฟล์ที่อนุญาตให้เข้าถึงโดยตรง
$allowed_files = [
    'index.php', 
    'main.php', 
    'security.php',
    'config.php',
    'functions.php',
    'db.php',
    'login.php'
];

// กำหนดนามสกุลไฟล์ที่อนุญาตให้เข้าถึงโดยตรง (สำหรับ asset)
$allowed_extensions = [
    'css', 'js', 'jpg', 'jpeg', 'png', 'gif', 'svg', 'webp',
    'woff', 'woff2', 'ttf', 'otf', 'eot',
    'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt'
];

// เรียกใช้ฟังก์ชันป้องกันการเข้าถึงโดยตรง
prevent_direct_access($allowed_files, $allowed_extensions);

// เรียกใช้ระบบป้องกันหลัก
run_security_checks();

// สร้าง CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = generate_csrf_token();
}

// สร้าง Session ใหม่ถ้ายังไม่มี
if (empty($_SESSION['created'])) {
    $_SESSION['created'] = time();
    regenerate_session();
}

// =============================================
// 22. ฟังก์ชันสำหรับ Error Logging
// =============================================
/**
 * บันทึกข้อผิดพลาดทั่วไป
 * @param string $message ข้อความที่ต้องการบันทึก
 * @param string $level ระดับความรุนแรง
 */
function log_error($message, $level = 'error') {
    $log_file = __DIR__ . '/logs/error.log';
    $log_dir = dirname($log_file);
    
    if (!is_dir($log_dir)) {
        mkdir($log_dir, 0755, true);
    }
    
    $timestamp = date('Y-m-d H:i:s');
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
    $log_entry = "[$timestamp] [$level] [$ip] $message\n";
    
    file_put_contents($log_file, $log_entry, FILE_APPEND | LOCK_EX);
}

// =============================================
// 23. ฟังก์ชันป้องกันการโจมตีแบบ Response Splitting
// =============================================
/**
 * กรอง Header เพื่อป้องกัน Response Splitting
 * @param string $header Header ที่ต้องการกรอง
 * @return string Header ที่ถูกกรองแล้ว
 */
function sanitize_header($header) {
    return str_replace(["\r", "\n"], '', $header);
}

// =============================================
// 24. ฟังก์ชันตรวจสอบความปลอดภัยของ Cookie
// =============================================
/**
 * ตั้งค่า Cookie ที่ปลอดภัย
 * @param string $name ชื่อ Cookie
 * @param string $value ค่า Cookie
 * @param int $expire หมดอายุ (วินาที)
 * @param string $path Path
 * @param string $domain Domain
 * @param bool $secure ใช้ HTTPS เท่านั้น
 * @param bool $httponly ใช้ HTTP เท่านั้น
 * @return bool
 */
function set_secure_cookie($name, $value, $expire = 3600, $path = '/', $domain = '', $secure = true, $httponly = true) {
    $secure = $secure && is_ssl();
    return setcookie($name, $value, [
        'expires' => time() + $expire,
        'path' => $path,
        'domain' => $domain,
        'secure' => $secure,
        'httponly' => $httponly,
        'samesite' => 'Strict'
    ]);
}

// =============================================
// 25. ฟังก์ชันตรวจสอบและป้องกัน Path Traversal
// =============================================
/**
 * ตรวจสอบ Path Traversal ใน URL
 * @param string $path Path ที่ต้องการตรวจสอบ
 * @return bool true = ปลอดภัย, false = อันตราย
 */
function is_safe_path($path) {
    $dangerous_patterns = [
        '/\.\./', '/\.\.%2e/', '/%2e%2e/',
        '/%252e%252e/', '/\.\.%5c/', '/%2e%2e%5c/'
    ];
    foreach ($dangerous_patterns as $pattern) {
        if (preg_match($pattern, $path)) {
            return false;
        }
    }
    return true;
}

// =============================================
// 26. ฟังก์ชันตรวจสอบ Whitelist IP
// =============================================
/**
 * ตรวจสอบว่า IP อยู่ใน Whitelist หรือไม่
 * @param string $ip IP ที่ต้องการตรวจสอบ
 * @return bool true = อยู่ใน Whitelist, false = ไม่อยู่
 */
function is_ip_whitelisted($ip) {
    $whitelist = [
        // '192.168.1.0/24',
        // '10.0.0.1',
    ];
    
    foreach ($whitelist as $whitelisted) {
        if (strpos($whitelisted, '/') !== false) {
            list($subnet, $mask) = explode('/', $whitelisted);
            $ip_long = ip2long($ip);
            $subnet_long = ip2long($subnet);
            $mask_long = -1 << (32 - $mask);
            if (($ip_long & $mask_long) === ($subnet_long & $mask_long)) {
                return true;
            }
        } else {
            if ($ip === $whitelisted) {
                return true;
            }
        }
    }
    return false;
}

// =============================================
// จุดสิ้นสุดไฟล์
// =============================================
?>