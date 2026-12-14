<?php
// config/config.php
// กำหนดค่า Base URL สำหรับโปรเจกต์ (รองรับ subdirectory) - ฉบับปรับปรุง

/**
 * ฟังก์ชันตรวจจับ Base Path จากไฟล์ปัจจุบัน
 * โดยใช้ realpath และ DOCUMENT_ROOT เพื่อความแม่นยำ
 */
function detectBasePath() {
    // หา path ของไฟล์ปัจจุบัน (config.php)
    $current_file = __FILE__;
    
    // หา Document Root
    $doc_root = rtrim($_SERVER['DOCUMENT_ROOT'], '/\\');
    
    // หา path สัมพัทธ์ของโฟลเดอร์โปรเจกต์จาก Document Root
    $project_path = dirname(dirname($current_file));
    $project_path = str_replace('\\', '/', $project_path);
    
    // ตัด Document Root ออกเพื่อให้ได้ path สัมพัทธ์
    $relative_path = str_replace($doc_root, '', $project_path);
    
    // ถ้าได้ค่าว่าง (โปรเจกต์อยู่ที่ root) ให้เป็นค่าว่าง
    if ($relative_path === '' || $relative_path === '/') {
        return '';
    }
    
    // ลบ slash ตัวแรกออก (ถ้ามี)
    $relative_path = ltrim($relative_path, '/');
    
    // =============================================
    // ✅ ตรวจสอบและตัด /page/admin ออก (ถ้ามี)
    // =============================================
    if (strpos($relative_path, 'page/admin') !== false) {
        $relative_path = str_replace('/page/admin', '', $relative_path);
        $relative_path = str_replace('page/admin', '', $relative_path);
        $relative_path = rtrim($relative_path, '/');
    }
    
    // ถ้ายังมี /page/admin/ หลงเหลืออยู่
    if (strpos($relative_path, 'page/admin') !== false) {
        $relative_path = substr($relative_path, 0, strpos($relative_path, 'page/admin'));
        $relative_path = rtrim($relative_path, '/');
    }
    
    // ✅ ถ้า $relative_path ไม่เป็นค่าว่าง ให้เติม slash ข้างหน้า
    if (!empty($relative_path)) {
        $relative_path = '/' . $relative_path;
    }
    
    return $relative_path;
}

// ตรวจจับ base path
$base_path = detectBasePath();

// ✅ ตรวจสอบว่า $base_path ไม่ใช่ '/' เพียงอย่างเดียว
if ($base_path === '/') {
    $base_path = '';
}

define('BASE_PATH', $base_path);

// สร้าง URL แบบเต็ม
$protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'];
define('BASE_URL', $protocol . '://' . $host . BASE_PATH);

// ✅ สำหรับใช้ใน HTML (ลิงก์รูป, CSS, JS)
// ✅ ปรับปรุงให้ BASE_HREF ลงท้ายด้วย / เสมอ
if (empty(BASE_PATH)) {
    define('BASE_HREF', '/');
} else {
    define('BASE_HREF', BASE_PATH . '/');
}

// ฟังก์ชันสร้าง URL (ใช้ได้ทุกที่)
function getImageUrl($path) {
    if (empty($path)) return null;
    if (preg_match('/^https?:\/\//', $path)) return $path;
    if (strpos($path, BASE_PATH) === 0) return $path;
    if (strpos($path, '/') === 0) return BASE_PATH . $path;
    return BASE_PATH . '/' . $path;
}

function fileExistsUrl($path) {
    if (empty($path)) return false;
    $full_path = $_SERVER['DOCUMENT_ROOT'] . $path;
    return file_exists($full_path);
}

// =============================================
// ✅ สำหรับ Debug (เปิดเพื่อทดสอบ)
// =============================================
// error_log('📂 BASE_PATH: ' . BASE_PATH);
// error_log('📂 BASE_HREF: ' . BASE_HREF);
// error_log('📂 BASE_URL: ' . BASE_URL);
?>