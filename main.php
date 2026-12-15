<?php
//error_reporting(E_ALL);
//ini_set('display_errors', 1);

// ──────────────────────────────────────────────
// กำหนด session cookie params สำหรับ PHP 8.3 (ตรงกับ login.php)
// ──────────────────────────────────────────────
session_set_cookie_params([
    'lifetime' => 1440,
    'path' => '/',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'httponly' => true,
    'samesite' => 'Lax'
]);

session_start();

// โหลด Config และ Database
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/db.php';

if (!defined('BASE_PATH')) {
    define('BASE_PATH', '');
}
if (!defined('BASE_URL')) {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    define('BASE_URL', rtrim($protocol . $host . BASE_PATH, '/'));
}

$pdo = getDBConnection();

// ──────────────────────────────────────────────
// ตรวจสอบสถานะ 2FA ค้างจาก login.php
// ──────────────────────────────────────────────
if (!empty($_SESSION['awaiting_2fa']) && empty($_SESSION['logged_in'])) {
    $isCitizenPending = (($_SESSION['pending_2fa']['entity_type'] ?? '') === 'citizen')
        || (($_SESSION['selected_role'] ?? '') === 'citizen');
    header('Location: login.php' . ($isCitizenPending ? '?citizen=1' : ''));
    exit;
}
if (!empty($_SESSION['force_2fa_setup']) && empty($_SESSION['logged_in'])) {
    header('Location: setup_2fa.php');
    exit;
}

// ──────────────────────────────────────────────
// จัดการการออกจากระบบ (กรณีเรียก ?action=logout)
// ──────────────────────────────────────────────
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]);
    }
    session_destroy();
    header('Location: login.php');
    exit;
}

// ──────────────────────────────────────────────
// สร้างและตรวจสอบตารางลิงก์ที่ต้องล็อกอิน
// ──────────────────────────────────────────────
function ensureLinkTables($pdo) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS web_link_main (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(100) NOT NULL UNIQUE,
            name VARCHAR(150) NOT NULL,
            description TEXT NULL,
            require_login TINYINT(1) NOT NULL DEFAULT 0,
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS web_link_detail (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            main_id INT UNSIGNED NOT NULL,
            title VARCHAR(150) NOT NULL,
            url VARCHAR(255) NOT NULL,
            require_login TINYINT(1) NOT NULL DEFAULT 0,
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_main_id (main_id),
            KEY idx_status (status),
            KEY idx_url (url),
            CONSTRAINT fk_web_link_detail_main FOREIGN KEY (main_id) REFERENCES web_link_main(id) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (PDOException $e) {
        error_log('Failed to create link tables: ' . $e->getMessage());
    }
}

function normalizeLinkPath($href) {
    $href = trim((string)$href);
    if ($href === '' || $href === '#') {
        return '';
    }
    $href = preg_replace('/^\.\//', '', $href);
    $href = str_replace('\\', '/', $href);
    $href = preg_replace('#^https?://[^/]+#i', '', $href);

    $parsed = parse_url($href);
    if (isset($parsed['path'])) {
        $href = $parsed['path'];
    }
    $href = ltrim($href, '/');
    $href = rtrim($href, '/');
    return strtolower($href);
}

function getProtectedLinkUrls($pdo) {
    $protected = [];
    try {
        $stmt = $pdo->query("SELECT d.url
            FROM web_link_detail d
            INNER JOIN web_link_main m ON m.id = d.main_id
            WHERE d.status = 'active'
              AND m.status = 'active'
              AND (d.require_login = 1 OR m.require_login = 1)
            ORDER BY d.sort_order ASC, d.id ASC");

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $url = trim((string)($row['url'] ?? ''));
            if ($url !== '') {
                $protected[] = normalizeLinkPath($url);
            }
        }
    } catch (PDOException $e) {
        error_log('Failed to load protected links: ' . $e->getMessage());
    }
    return array_values(array_unique($protected));
}

ensureLinkTables($pdo);
$protected_link_urls = getProtectedLinkUrls($pdo);

// ──────────────────────────────────────────────
// ตัวแปร Session & ตรวจสอบสิทธิ์การเข้าถึง (รองรับทั้ง Staff และ Citizen)
// ──────────────────────────────────────────────
$logged_in  = isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;
$user_type  = $_SESSION['user_type'] ?? 'visitor';
$user_role  = $_SESSION['user_role'] ?? '';
$user_name  = $_SESSION['user_name'] ?? $_SESSION['person_name'] ?? '';
$user_email = $_SESSION['user_email'] ?? $_SESSION['person_mobile'] ?? '';
$user_hosp  = $_SESSION['user_hospcode'] ?? $_SESSION['hospcode'] ?? '';
$m_web      = (int)($_SESSION['m_web'] ?? 0);

$can_access = false;
if ($logged_in) {
    if (in_array($user_role, ['admin', 'user', 'staff', 'public', 'citizen'], true) && $m_web === 1) {
        $can_access = true;
    }
    $_SESSION['last_activity'] = time();
}

// จัดการข้อความแจ้งเตือนจาก login.php
$login_success = !empty($_SESSION['login_success']);
if ($login_success) {
    unset($_SESSION['login_success']);
}
$visitor_alert = !empty($_SESSION['visitor_message']);
if ($visitor_alert) {
    unset($_SESSION['visitor_message']);
}
// ข้อผิดพลาดจากการยืนยันตัวตน (เช่น 2FA หมดอายุ/CSRF/callback) ที่ส่งมาหน้าเว็บหลัก
// แสดงครั้งเดียวและหมดอายุใน 60 วินาที; ถ้าล็อกอินสำเร็จแล้วไม่แสดงข้อความเก่าเด็ดขาด
$auth_flash_error = '';
if (!($logged_in ?? false)) {
    $auth_flash_error = (string)($_SESSION['flash_error'] ?? '');
    $flash_at = (int)($_SESSION['flash_error_at'] ?? 0);
    if ($auth_flash_error !== '' && $flash_at > 0 && (time() - $flash_at) > 60) {
        $auth_flash_error = '';
    }
    if ($auth_flash_error === '' && !empty($_SESSION['login_error'])) {
        // backward-compat: ข้อความเก่าที่ไม่มี timestamp ให้แสดงครั้งเดียวแล้วล้างทันทีเช่นกัน
        $auth_flash_error = (string)$_SESSION['login_error'];
    }
}
unset($_SESSION['flash_error'], $_SESSION['flash_error_at'], $_SESSION['login_error']);

// CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ──────────────────────────────────────────────
// ฟังก์ชันช่วยเหลือสำหรับเมนู (ถูกเรียกใช้โดย header.php)
// ──────────────────────────────────────────────
/**
 * กรอง URL สำหรับ href จากฐานข้อมูล (กัน stored XSS ผ่าน javascript:/data:/vbscript:)
 * อนุญาต: https?://, path ภายใน (/... หรือ relative), #anchor, tel:, mailto:
 * ปฏิเสธ: protocol-relative (//host), scheme อันตรายอื่น ๆ, control chars, backslash
 * คืน fallback เมื่อไม่ผ่าน
 */
function safePublicUrl($url, $fallback = '#') {
    $url = trim((string)($url ?? ''));
    if ($url === '') return $fallback;
    if (preg_match('/[\x00-\x1F\x7F]/', $url)) return $fallback;
    if (strpos($url, '\\') !== false) return $fallback;
    if (preg_match('#^https?://#i', $url)) {
        $p = parse_url($url);
        if ($p === false || empty($p['host'])) return $fallback;
        return $url;
    }
    if (preg_match('#^(tel|mailto):#i', $url)) {
        return preg_match('#^(tel|mailto):[^\s"\'<>]+$#i', $url) ? $url : $fallback;
    }
    if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url)) return $fallback; // scheme อื่น (javascript:, data:, ...)
    if (strpos($url, '//') === 0) return $fallback;                    // protocol-relative
    return $url; // relative path / #anchor / /abs path (ภายในเว็บ)
}

/** กรอง URL สำหรับ src รูปภาพ — ใช้เกณฑ์เดียวกับ safePublicUrl (ไม่รับ tel:/mailto:) */
function safePublicImageUrl($url, $fallback = '') {
    $url = trim((string)($url ?? ''));
    if ($url === '') return $fallback;
    if (preg_match('/[\x00-\x1F\x7F]/', $url)) return $fallback;
    if (strpos($url, '\\') !== false) return $fallback;
    if (preg_match('#^https?://#i', $url)) {
        $p = parse_url($url);
        if ($p === false || empty($p['host'])) return $fallback;
        return $url;
    }
    if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url)) return $fallback; // data:, javascript:, ftp:, ...
    if (strpos($url, '//') === 0) return $fallback;
    return $url; // local path
}

function getMenuItems($pdo, $parent = 0, $menu_type = 'main') {
    try {
        $stmt = $pdo->prepare("SELECT * FROM web_menu WHERE parent_id = ? AND status = 'active' AND menu_type = ? ORDER BY sort_order ASC");
        $stmt->execute([$parent, $menu_type]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

function buildMenuHTML($pdo, $parent = 0, $menu_type = 'main') {
    $items = getMenuItems($pdo, $parent, $menu_type);
    if (empty($items)) return '';
    
    $iconMap = [
        'หน้าแรก' => 'fa-home',
        'เกี่ยวกับ' => 'fa-info-circle',
        'ระบบงาน' => 'fa-cogs',
        'ITA' => 'fa-clipboard-check',
        'ดาวน์โหลด' => 'fa-download',
        'ทีมแพทย์' => 'fa-user-md',
        'ข่าวสาร' => 'fa-newspaper',
        'ติดต่อ' => 'fa-phone-alt',
        'ประวัติ' => 'fa-history',
        'วิสัยทัศน์' => 'fa-eye',
        'โครงสร้างองค์กร' => 'fa-sitemap',
        'ผู้บริหาร' => 'fa-users-cog',
        'ระบบส่งเสริมสุขภาพ' => 'fa-heart',
        'ระบบคุ้มครองผู้บริโภค' => 'fa-shield-alt',
        'ระบบเฝ้าระวังโรค' => 'fa-virus',
        'ระบบบริการปฐมภูมิ' => 'fa-clinic-medical',
        'เกณฑ์การประเมิน' => 'fa-check-double',
        'ผลการดำเนินงาน' => 'fa-chart-line',
        'เอกสารประกอบ' => 'fa-file-pdf',
        'กิจกรรม' => 'fa-calendar-check',
    ];
    
    $html = '';
    foreach ($items as $item) {
        $children = getMenuItems($pdo, $item['id'], $menu_type);
        $hasChildren = count($children) > 0;
        $target = !empty($item['target']) ? ' target="' . htmlspecialchars($item['target'], ENT_QUOTES) . '"' : '';
        $icon = $iconMap[$item['title']] ?? 'fa-link';
        
        $html .= '<li class="' . ($hasChildren ? 'dropdown-trigger' : '') . '">';
        if ($hasChildren) {
            $html .= '<a href="#" class="dropdown-toggle">';
        } else {
            $html .= '<a href="' . htmlspecialchars(safePublicUrl($item['link'] ?? ''), ENT_QUOTES, 'UTF-8') . '"' . $target . '>';
        }
        $html .= '<i class="fas ' . $icon . '"></i> ';
        $html .= htmlspecialchars($item['title'], ENT_QUOTES);
        if ($hasChildren) {
            $html .= ' <i class="fas fa-chevron-down"></i>';
        }
        $html .= '</a>';
        if ($hasChildren) {
            $html .= '<ul class="dropdown-menu">';
            foreach ($children as $child) {
                $targetChild = !empty($child['target']) ? ' target="' . htmlspecialchars($child['target'], ENT_QUOTES) . '"' : '';
                $childIcon = $iconMap[$child['title']] ?? 'fa-circle';
                $html .= '<li><a href="' . htmlspecialchars(safePublicUrl($child['link'] ?? ''), ENT_QUOTES, 'UTF-8') . '"' . $targetChild . '>';
                $html .= '<i class="fas ' . $childIcon . '"></i> ' . htmlspecialchars($child['title'], ENT_QUOTES);
                $html .= '</a></li>';
            }
            $html .= '</ul>';
        }
        $html .= '</li>';
    }
    return $html;
}

// ──────────────────────────────────────────────
// รับค่าการค้นหา
// ──────────────────────────────────────────────
$search_query = isset($_GET['q']) ? trim($_GET['q']) : '';
$search_results = [];
$search_performed = false;

if (!empty($search_query)) {
    $search_performed = true;
    try {
        $stmt = $pdo->prepare("
            SELECT n.*, MAX(c.name) as category_name,
                   GROUP_CONCAT(a.id) as attachment_ids,
                   GROUP_CONCAT(a.filename) as filenames,
                   GROUP_CONCAT(a.file_path) as file_paths,
                   GROUP_CONCAT(a.is_image) as is_images,
                   COUNT(a.id) as attachment_count
            FROM web_news n
            LEFT JOIN web_news_category c ON n.category_id = c.id
            LEFT JOIN web_news_attachments a ON n.id = a.news_id
            WHERE n.status = 'published' 
            AND (n.title LIKE ? OR n.content LIKE ?)
            GROUP BY n.id
            ORDER BY n.created_at DESC
            LIMIT 20
        ");
        $like = '%' . $search_query . '%';
        $stmt->execute([$like, $like]);
        $search_results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $search_results = [];
    }
}

// ──────────────────────────────────────────────
// ดึงข้อมูลจากฐานข้อมูล
// ──────────────────────────────────────────────
$latest_news_about = null;
$news_with_images = [];
$services = [];
$gallery_images = [];
$activities = [];
$quick_menus = [];

try {
    // ข่าวเด่น 1 รายการ
    $stmt = $pdo->query("
        SELECT n.*, c.name as category_name 
        FROM web_news n
        LEFT JOIN web_news_category c ON n.category_id = c.id
        WHERE n.status = 'published'
        ORDER BY n.created_at DESC
        LIMIT 1
    ");
    $latest_news_about = $stmt->fetch(PDO::FETCH_ASSOC);

    // ข่าวสารพร้อมรูปภาพประกอบ 6 รายการ
    $stmt = $pdo->prepare("
        SELECT n.*, MAX(c.name) as category_name,
               GROUP_CONCAT(a.id) as attachment_ids,
               GROUP_CONCAT(a.filename) as filenames,
               GROUP_CONCAT(a.file_path) as file_paths,
               GROUP_CONCAT(a.is_image) as is_images,
               GROUP_CONCAT(a.file_type) as file_types,
               COUNT(a.id) as attachment_count
        FROM web_news n
        LEFT JOIN web_news_category c ON n.category_id = c.id
        LEFT JOIN web_news_attachments a ON n.id = a.news_id
        WHERE n.status = 'published'
        GROUP BY n.id
        ORDER BY n.created_at DESC
        LIMIT 6
    ");
    $stmt->execute();
    $news_with_images = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // บริการทางการแพทย์
    $stmt = $pdo->query("SELECT * FROM web_services WHERE status = 'active' ORDER BY sort_order ASC LIMIT 6");
    $services = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('News/Services fetch error: ' . $e->getMessage());
}

// ภาพแกลเลอรี่
try {
    $stmt = $pdo->prepare("
        SELECT id, title, description, image_path, image_name, file_size, 
               link_url, alt_text, status, sort_order, created_by, created_at, updated_at
        FROM web_images 
        WHERE status = 'active'
        ORDER BY sort_order ASC, created_at DESC
        LIMIT 8
    ");
    $stmt->execute();
    $gallery_images = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Gallery images fetch error: ' . $e->getMessage());
}

// กิจกรรม
try {
    $stmt = $pdo->prepare("
        SELECT e.*,
               GROUP_CONCAT(a.id) as attachment_ids,
               GROUP_CONCAT(a.filename) as filenames,
               GROUP_CONCAT(a.original_name) as original_names,
               GROUP_CONCAT(a.file_path) as file_paths,
               GROUP_CONCAT(a.is_image) as is_images,
               GROUP_CONCAT(a.file_type) as file_types,
               COUNT(a.id) as attachment_count
        FROM web_events e
        LEFT JOIN web_event_attachments a ON e.id = a.event_id
        WHERE e.status = 'published'
        GROUP BY e.id
        ORDER BY e.created_at DESC
        LIMIT 4
    ");
    $stmt->execute();
    $activities = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Activities fetch error: ' . $e->getMessage());
}

// เมนูด่วน Quick Links (ดึงเพิ่มเป็น 12 รายการเพื่อให้เต็มหน้าจอสวยงาม)
try {
    $stmt = $pdo->prepare("
        SELECT id, title, link, target, sort_order 
        FROM web_menu 
        WHERE status = 'active' 
        AND parent_id = 6
        ORDER BY sort_order ASC 
        LIMIT 12
    ");
    $stmt->execute();
    $quick_menus = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Quick menus fetch error: ' . $e->getMessage());
}

// ──────────────────────────────────────────────
// ฟังก์ชันช่วยแสดงผล
// ──────────────────────────────────────────────
function getActivityThumbnail($activity) {
    if (!empty($activity['file_paths']) && !empty($activity['is_images'])) {
        $filePaths = explode(',', $activity['file_paths']);
        $isImages = explode(',', $activity['is_images']);
        foreach ($isImages as $index => $isImage) {
            if ($isImage == 1 && !empty($filePaths[$index])) {
                return safePublicImageUrl($filePaths[$index]);
            }
        }
    }
    return '';
}

function formatActivityDate($date) {
    if (empty($date)) return '-';
    $thaiMonths = ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    try {
        $d = new DateTime($date);
        return $d->format('d') . ' ' . $thaiMonths[(int)$d->format('m') - 1] . ' ' . ($d->format('Y') + 543);
    } catch (Exception $e) {
        return $date;
    }
}

function getActivityStatus($eventDate) {
    if (empty($eventDate)) {
        return '<span class="activity-status upcoming"><i class="fas fa-clock"></i> เร็วๆ นี้</span>';
    }
    try {
        $now = new DateTime();
        $eventDateObj = new DateTime($eventDate);
        if ($eventDateObj < $now) {
            return '<span class="activity-status ended"><i class="fas fa-check-circle"></i> สิ้นสุดแล้ว</span>';
        }
    } catch (Exception $e) {}
    return '<span class="activity-status upcoming"><i class="fas fa-clock"></i> กำลังจะถึง</span>';
}

function getCategoryIcon($category_id) {
    $icons = [
        1 => 'fa-star',
        2 => 'fa-calendar-alt',
        3 => 'fa-users',
        4 => 'fa-hand-holding-heart',
        5 => 'fa-graduation-cap',
        6 => 'fa-microphone',
        7 => 'fa-running',
        8 => 'fa-tree',
        9 => 'fa-book-open',
        10 => 'fa-award',
    ];
    return $icons[$category_id] ?? 'fa-calendar-check';
}

function getNewsThumbnail($news) {
    if (!empty($news['file_paths']) && !empty($news['is_images'])) {
        $filePaths = explode(',', $news['file_paths']);
        $isImages = explode(',', $news['is_images']);
        foreach ($isImages as $index => $isImage) {
            if ($isImage == 1 && !empty($filePaths[$index])) {
                return safePublicImageUrl($filePaths[$index]);
            }
        }
    }
    return '';
}

function truncateText($text, $length = 120) {
    $text = trim(strip_tags((string)$text));
    if (mb_strlen($text, 'UTF-8') > $length) {
        return mb_substr($text, 0, $length, 'UTF-8') . '...';
    }
    return $text;
}

function getGalleryImageUrl($image_path) {
    $safe = safePublicImageUrl($image_path ?? '', '');
    if ($safe === '') return '';
    if (preg_match('#^https?://#i', $safe)) return $safe;
    return rtrim(BASE_PATH, '/') . '/' . ltrim($safe, '/');
}

function formatFileSize($bytes) {
    $bytes = (int)$bytes;
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
}

function getHeroImageUrl($image_path) {
    $safe = safePublicImageUrl($image_path ?? '', '');
    if ($safe === '') return rtrim(BASE_PATH, '/') . '/img/slide1.png';
    if (preg_match('#^https?://#i', $safe)) return $safe;
    return rtrim(BASE_PATH, '/') . '/' . ltrim($safe, '/');
}

function ensureHeroSlidesTable($pdo) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS web_hero_slides (
            id INT AUTO_INCREMENT PRIMARY KEY,
            badge VARCHAR(120) DEFAULT NULL,
            title VARCHAR(255) NOT NULL,
            highlight VARCHAR(255) DEFAULT NULL,
            description TEXT,
            image_path VARCHAR(500) NOT NULL,
            primary_text VARCHAR(120) DEFAULT NULL,
            primary_link VARCHAR(500) DEFAULT '#',
            secondary_text VARCHAR(120) DEFAULT NULL,
            secondary_link VARCHAR(500) DEFAULT '#',
            stats_json TEXT DEFAULT NULL,
            status ENUM('active','inactive') DEFAULT 'active',
            sort_order INT DEFAULT 0,
            created_by VARCHAR(120) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (PDOException $e) {
        error_log('Failed to create hero slides table: ' . $e->getMessage());
    }
}

// ดึงข้อมูล Hero Slideshow
ensureHeroSlidesTable($pdo);
$hero_slides = [];
try {
    $stmt = $pdo->query("SELECT * FROM web_hero_slides WHERE status = 'active' ORDER BY sort_order ASC, id ASC");
    $hero_slides = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $hero_slides = [];
}

if (empty($hero_slides)) {
    $hero_slides = [
        [
            'badge' => 'บริการสุขภาพมาตรฐานสากล',
            'title' => 'ยกระดับคุณภาพชีวิต',
            'highlight' => 'ด้วยการดูแลสุขภาพใกล้บ้าน',
            'description' => 'สำนักงานสาธารณสุขอำเภอเทพา มุ่งมั่นพัฒนาเครือข่ายบริการสุขภาพปฐมภูมิ อำเภอเทพา จังหวัดสงขลา',
            'image_path' => 'img/slide1.png',
            'primary_text' => 'นัดหมายออนไลน์',
            'primary_link' => '#quick-portal',
            'secondary_text' => 'ค้นหาสถานบริการ',
            'secondary_link' => '#services',
            'stats_json' => '[{"value":"11+","label":"รพ.สต. ในสังกัด"},{"value":"67,000+","label":"ประชากรที่ดูแล"},{"value":"98%","label":"ความพึงพอใจ"}]'
        ],
        [
            'badge' => 'งานคุ้มครองผู้บริโภค',
            'title' => 'ขอแสดงความยินดีกับ',
            'highlight' => 'เครือข่ายสุขภาพอำเภอเทพา',
            'description' => 'คว้ารางวัลผลงานวิชาการและนวัตกรรมสุขภาพดีเด่นระดับประเทศ',
            'image_path' => 'img/slide2.png',
            'primary_text' => 'ชมผลงานเด่น',
            'primary_link' => '#news',
            'secondary_text' => 'ภาพกิจกรรม',
            'secondary_link' => '#gallery',
            'stats_json' => '[{"value":"5,200+","label":"ผู้รับบริการทันตกรรม"},{"value":"96%","label":"ความพึงพอใจ"}]'
        ],
        [
            'badge' => 'คลินิกสุขภาพจิตชุมชน',
            'title' => 'สุขภาพจิตดี',
            'highlight' => 'สำคัญไม่แพ้สุขภาพกาย',
            'description' => 'บริการให้คำปรึกษาด้านสุขภาพจิต ดูแลภาวะความเครียด และเสริมสร้างภูมิคุ้มกันทางใจแก่ประชาชน',
            'image_path' => 'img/slide3.png',
            'primary_text' => 'ขอรับคำปรึกษา',
            'primary_link' => '#services',
            'secondary_text' => 'สายด่วน 1323',
            'secondary_link' => 'tel:1323',
            'stats_json' => '[{"value":"1,800+","label":"ผู้รับคำปรึกษา"},{"value":"97%","label":"ความพึงพอใจ"}]'
        ]
    ];
}

// ──────────────────────────────────────────────
// พาเลตต์สีและไอคอนสำหรับ Quick Links (หลากสี สดใส ไม่ซ้ำกัน)
// ──────────────────────────────────────────────
$menuColors = [
    'ระบบส่งเสริมสุขภาพ'   => ['icon' => 'fa-heart-pulse',        'color' => '#e11d48', 'bg' => '#ffe4e6', 'badge' => 'Health'],
    'ระบบคุ้มครองผู้บริโภค' => ['icon' => 'fa-shield-halved',      'color' => '#0284c7', 'bg' => '#e0f2fe', 'badge' => 'FDA / สคบ.'],
    'ระบบเฝ้าระวังโรค'     => ['icon' => 'fa-virus-covid',        'color' => '#7c3aed', 'bg' => '#ede9fe', 'badge' => 'EOC / ระบาด'],
    'ระบบบริการปฐมภูมิ'    => ['icon' => 'fa-hospital-user',      'color' => '#059669', 'bg' => '#d1fae5', 'badge' => 'Primary Care'],
    'เกณฑ์การประเมิน'      => ['icon' => 'fa-clipboard-check',    'color' => '#4f46e5', 'bg' => '#e0e7ff', 'badge' => 'KPI / เกณฑ์'],
    'ผลการดำเนินงาน'       => ['icon' => 'fa-chart-pie',          'color' => '#d97706', 'bg' => '#fef3c7', 'badge' => 'Dashboard'],
    'เอกสารประกอบ'        => ['icon' => 'fa-file-Waveform',      'color' => '#dc2626', 'bg' => '#fee2e2', 'badge' => 'Document'],
    'ITA'                 => ['icon' => 'fa-scale-balanced',     'color' => '#0891b2', 'bg' => '#cffafe', 'badge' => 'คุณธรรมโปร่งใส'],
    'ค้นหาแพทย์'          => ['icon' => 'fa-user-doctor',        'color' => '#0d9488', 'bg' => '#ccfbf1', 'badge' => 'Medical'],
    'นัดหมาย'             => ['icon' => 'fa-calendar-check',     'color' => '#2563eb', 'bg' => '#dbeafe', 'badge' => 'Booking'],
    'ค้นหาอาการ'          => ['icon' => 'fa-stethoscope',        'color' => '#9333ea', 'bg' => '#f3e8ff', 'badge' => 'Symptom'],
    'ติดต่อฉุกเฉิน'        => ['icon' => 'fa-truck-medical',      'color' => '#ea580c', 'bg' => '#ffedd5', 'badge' => '1669 / ฉุกเฉิน'],
    'ทีมแพทย์'            => ['icon' => 'fa-users-medical',      'color' => '#4338ca', 'bg' => '#e0e7ff', 'badge' => 'Directory'],
    'ข่าวสาร'             => ['icon' => 'fa-bullhorn',           'color' => '#0f766e', 'bg' => '#ccfbf1', 'badge' => 'PR News'],
    'ติดต่อ'              => ['icon' => 'fa-headset',            'color' => '#b45309', 'bg' => '#fef3c7', 'badge' => 'Contact'],
    'ดาวน์โหลด'           => ['icon' => 'fa-cloud-arrow-down',   'color' => '#15803d', 'bg' => '#dcfce7', 'badge' => 'Forms'],
];

// Fallback 12 ระบบงานมาตรฐานกรณีฐานข้อมูลยังไม่ได้ตั้งค่า parent_id = 6 ให้ครบ
$default_portal_items = [
    ['title' => 'ระบบสารบรรณอิเล็กทรอนิกส์', 'desc' => 'รับ-ส่งหนังสือราชการและแฟ้มงานออนไลน์', 'link' => '#', 'icon' => 'fa-file-signature', 'color' => '#2563eb', 'bg' => '#dbeafe', 'badge' => 'E-Document'],
    ['title' => 'ศูนย์ปฏิบัติการภาวะฉุกเฉิน (EOC)', 'desc' => 'รายงานสถานการณ์โรคระบาดและภัยสุขภาพ', 'link' => '#', 'icon' => 'fa-biohazard', 'color' => '#e11d48', 'bg' => '#ffe4e6', 'badge' => 'EOC Center'],
    ['title' => 'ระบบส่งเสริมสุขภาพชุมชน', 'desc' => 'ติดตามสุขภาพแม่และเด็ก ผู้สูงอายุ และกลุ่มเสี่ยง', 'link' => '#', 'icon' => 'fa-heart-pulse', 'color' => '#059669', 'bg' => '#d1fae5', 'badge' => 'Health Care'],
    ['title' => 'ระบบคุ้มครองผู้บริโภค', 'desc' => 'ตรวจสอบมาตรฐานอาหาร ยา และสถานประกอบการ', 'link' => '#', 'icon' => 'fa-shield-halved', 'color' => '#0284c7', 'bg' => '#e0f2fe', 'badge' => 'FDA Check'],
    ['title' => 'ระบบคลังข้อมูลสุขภาพ (HDC)', 'desc' => 'รายงานตัวชี้วัดและสถิติสาธารณสุขระดับอำเภอ', 'link' => '#', 'icon' => 'fa-chart-line', 'color' => '#d97706', 'bg' => '#fef3c7', 'badge' => 'Big Data'],
    ['title' => 'ประเมินคุณธรรมและความโปร่งใส', 'desc' => 'ข้อมูลสาธารณะ OIT และการประเมิน ITA ประจำปี', 'link' => '#', 'icon' => 'fa-scale-balanced', 'color' => '#7c3aed', 'bg' => '#ede9fe', 'badge' => 'ITA Online'],
    ['title' => 'ระบบบริการปฐมภูมิ (รพ.สต.)', 'desc' => 'เชื่อมโยงข้อมูลบริการเครือข่าย รพ.สต. ทั้ง 11 แห่ง', 'link' => '#', 'icon' => 'fa-hospital-user', 'color' => '#0d9488', 'bg' => '#ccfbf1', 'badge' => 'PCU Network'],
    ['title' => 'ระบบจองคิวและนัดหมายแพทย์', 'desc' => 'ลงทะเบียนนัดหมายรับบริการล่วงหน้าสำหรับประชาชน', 'link' => '#', 'icon' => 'fa-calendar-plus', 'color' => '#4f46e5', 'bg' => '#e0e7ff', 'badge' => 'Smart Queue'],
    ['title' => 'คลังเอกสารและแบบฟอร์มราชการ', 'desc' => 'ดาวน์โหลดระเบียบ คำสั่ง และแบบฟอร์มมาตรฐาน', 'link' => '#', 'icon' => 'fa-cloud-arrow-down', 'color' => '#16a34a', 'bg' => '#dcfce7', 'badge' => 'Downloads'],
    ['title' => 'ระบบแจ้งเรื่องร้องเรียน/ร้องทุกข์', 'desc' => 'ช่องทางรับฟังความคิดเห็นและแจ้งปัญหาด้านสุขภาพ', 'link' => '#', 'icon' => 'fa-comments', 'color' => '#ea580c', 'bg' => '#ffedd5', 'badge' => 'Helpdesk'],
    ['title' => 'ทะเบียนบุคลากรและโครงสร้าง', 'desc' => 'ข้อมูลทำเนียบบุคลากรและผู้บริหาร สสอ.เทพา', 'link' => '#', 'icon' => 'fa-id-card-clip', 'color' => '#9333ea', 'bg' => '#f3e8ff', 'badge' => 'HR Portal'],
    ['title' => 'สายด่วนกู้ชีพ-ฉุกเฉิน 24 ชม.', 'desc' => 'ประสานงานการแพทย์ฉุกเฉินและส่งต่อผู้ป่วย', 'link' => 'tel:074376296', 'icon' => 'fa-truck-medical', 'color' => '#dc2626', 'bg' => '#fee2e2', 'badge' => 'Hotline'],
];
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สำนักงานสาธารณสุขอำเภอเทพา | บริการสุขภาพครบวงจร จังหวัดสงขลา</title>

    <!-- SEO Meta Tags -->
    <meta name="description" content="สำนักงานสาธารณสุขอำเภอเทพา ให้บริการด้านสุขภาพครบวงจร ด้วยทีมแพทย์ผู้เชี่ยวชาญและเทคโนโลยีทันสมัย ดูแลชุมชนอำเภอเทพา จ.สงขลา">
    <meta name="keywords" content="สสอ.เทพา, สำนักงานสาธารณสุขอำเภอเทพา, บริการสุขภาพ, โรงพยาบาลส่งเสริมสุขภาพ, อำเภอเทพา, สงขลา">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES); ?>/">

    <!-- Open Graph -->
    <meta property="og:title" content="สำนักงานสาธารณสุขอำเภอเทพา - บริการสุขภาพครบวงจร">
    <meta property="og:description" content="สำนักงานสาธารณสุขอำเภอเทพา ให้บริการด้านสุขภาพครบวงจร ดูแลชุมชนอำเภอเทพา จ.สงขลา">
    <meta property="og:url" content="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES); ?>/">
    <meta property="og:type" content="website">
    <meta property="og:image" content="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES); ?>/img/og-image.jpg">

    <!-- Google Fonts & Font Awesome -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    
    <!-- SweetAlert2 -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script>
        (function() {
            var script = document.createElement('script');
            script.src = 'https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js';
            script.async = true;
            script.onload = function() {
                window.SwalLoaded = true;
                if (window.SwalQueue && window.SwalQueue.length) {
                    window.SwalQueue.forEach(function(args) {
                        Swal.fire.apply(Swal, args);
                    });
                    window.SwalQueue = [];
                }
            };
            script.onerror = function() {
                var fallbackScript = document.createElement('script');
                fallbackScript.src = 'https://cdnjs.cloudflare.com/ajax/libs/sweetalert2/11.10.7/sweetalert2.all.min.js';
                fallbackScript.async = true;
                document.head.appendChild(fallbackScript);
            };
            document.head.appendChild(script);
        })();
        
        window.SwalQueue = window.SwalQueue || [];
        window.showSwal = function() {
            if (typeof Swal !== 'undefined') {
                return Swal.fire.apply(Swal, arguments);
            } else {
                window.SwalQueue.push(Array.from(arguments));
                return { then: function(){} };
            }
        };
    </script>

    <style>
        /* ============================================================
           DESIGN SYSTEM (สัดส่วนสีเขียว ~30-35%, พื้นหลังสว่างสดใส + สีสันหลากหลาย)
           ============================================================ */
        :root {
            --gov-green-dark: #0a4c3a;
            --gov-green-main: #126e51;
            --gov-green-light: #10b981;
            --gov-gold: #f59e0b;
            --gov-gold-light: #fef3c7;
            --gov-sky: #0284c7;
            --gov-coral: #f43f5e;
            --gov-indigo: #4f46e5;
            --bg-light: #f8fafc;
            --bg-soft: #f1f5f9;
            --text-main: #0f172a;
            --text-muted: #475569;
            --border-light: #e2e8f0;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Kanit', sans-serif;
            color: var(--text-main);
            line-height: 1.7;
            background: var(--bg-light);
            overflow-x: hidden;
        }
        .container {
            max-width: 1280px;
            margin: 0 auto;
            padding: 0 20px;
        }
        a { text-decoration: none; color: inherit; }

        /* ============================================================
           TOP BAR & NEWS TICKER
           ============================================================ */
        .top-bar {
            background: linear-gradient(90deg, var(--gov-green-dark) 0%, var(--gov-green-main) 60%, #0d5c46 100%);
            color: #ecfdf5;
            padding: 0.45rem 0;
            font-size: 0.88rem;
            border-bottom: 2px solid var(--gov-gold);
        }
        .top-bar .container {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 0.5rem 1rem;
        }
        .top-bar-left {
            display: flex;
            align-items: center;
            gap: 1.2rem;
            flex-wrap: wrap;
        }
        .top-bar-right {
            display: flex;
            align-items: center;
            gap: 0.8rem;
            flex-wrap: wrap;
        }
        .top-bar a { color: #d1fae5; transition: 0.25s; }
        .top-bar a:hover { color: #fde68a; }
        .top-bar .emergency-pill {
            background: linear-gradient(135deg, #ef4444, #dc2626);
            color: #fff !important;
            padding: 0.15rem 0.75rem;
            border-radius: 999px;
            font-weight: 600;
            font-size: 0.82rem;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            box-shadow: 0 2px 10px rgba(239, 68, 68, 0.35);
        }
        .social-mini {
            display: inline-flex;
            gap: 6px;
        }
        .social-mini a {
            width: 26px;
            height: 26px;
            border-radius: 50%;
            background: rgba(255,255,255,0.14);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: #fff;
            font-size: 0.8rem;
        }
        .social-mini a:hover {
            background: var(--gov-gold);
            color: var(--gov-green-dark);
            transform: translateY(-2px);
        }

        /* แถบข่าววิ่ง (Announcement Ticker) */
        .ticker-bar {
            background: #ffffff;
            border-bottom: 1px solid var(--border-light);
            padding: 0.45rem 0;
            font-size: 0.88rem;
        }
        .ticker-wrap {
            display: flex;
            align-items: center;
            gap: 12px;
            overflow: hidden;
        }
        .ticker-badge {
            background: linear-gradient(135deg, #f59e0b, #ea580c);
            color: #fff;
            padding: 0.18rem 0.85rem;
            border-radius: 999px;
            font-weight: 600;
            font-size: 0.78rem;
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            box-shadow: 0 2px 8px rgba(245, 158, 11, 0.3);
        }
        .ticker-content {
            flex: 1;
            overflow: hidden;
            white-space: nowrap;
            color: var(--text-muted);
        }
        .ticker-track {
            display: inline-block;
            animation: tickerMove 32s linear infinite;
        }
        .ticker-track:hover {
            animation-play-state: paused;
        }
        .ticker-item {
            display: inline-block;
            margin-right: 3rem;
        }
        .ticker-item i {
            color: var(--gov-green-main);
            margin-right: 6px;
        }
        @keyframes tickerMove {
            0% { transform: translateX(15%); }
            100% { transform: translateX(-100%); }
        }

        /* ============================================================
           HEADER & NAVIGATION (คงคลาสเดิมไว้ให้เข้ากับ header.php)
           ============================================================ */
        header {
            background: rgba(255, 255, 255, 0.96);
            backdrop-filter: blur(14px);
            box-shadow: 0 4px 25px rgba(15, 23, 42, 0.06);
            position: sticky;
            top: 0;
            z-index: 100;
            padding: 0.55rem 0;
            border-bottom: 1px solid var(--border-light);
        }
        .header-flex {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: nowrap;
            gap: 1rem;
        }
        .logo {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-shrink: 0;
        }
        .logo-image {
            width: 54px;
            height: 54px;
            object-fit: contain;
            border-radius: 14px;
            background: linear-gradient(135deg, #ecfdf5, #d1fae5);
            padding: 4px;
            box-shadow: 0 4px 12px rgba(16, 185, 129, 0.15);
        }
        .logo h1 {
            font-size: 1.2rem;
            font-weight: 800;
            background: linear-gradient(135deg, var(--gov-green-dark), var(--gov-green-main));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            line-height: 1.2;
        }
        .logo span {
            font-weight: 400;
            font-size: 0.72rem;
            display: block;
            color: var(--text-muted);
            margin-top: -2px;
            -webkit-text-fill-color: var(--text-muted);
        }
        nav { flex: 1; overflow: visible; }
        nav > ul {
            display: flex;
            flex-direction: row !important;
            list-style: none;
            gap: 0.2rem;
            font-weight: 500;
            align-items: center;
            flex-wrap: wrap;
            justify-content: flex-end;
            margin: 0;
            padding: 0;
        }
        nav > ul > li { position: relative; list-style: none; }
        nav > ul > li > a {
            color: var(--text-main);
            padding: 0.45rem 0.85rem;
            border-radius: 10px;
            transition: all 0.25s ease;
            font-size: 0.9rem;
            display: flex;
            align-items: center;
            gap: 6px;
            white-space: nowrap;
            font-weight: 500;
        }
        nav > ul > li > a i {
            font-size: 0.88rem;
            color: var(--gov-green-main);
            transition: 0.25s;
        }
        nav > ul > li > a i.fa-chevron-down {
            font-size: 0.6rem;
            color: var(--text-muted);
            margin-left: 2px;
        }
        nav > ul > li > a:hover,
        nav > ul > li > a.active {
            background: #ecfdf5;
            color: var(--gov-green-dark);
        }
        nav > ul > li > a.nav-cta {
            background: linear-gradient(135deg, #f59e0b, #ea580c);
            color: white !important;
            padding: 0.45rem 1.3rem !important;
            border-radius: 999px;
            font-size: 0.86rem;
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.35), 0 2px 6px rgba(234, 88, 12, 0.18);
            font-weight: 600;
            outline: none;
        }
        nav > ul > li > a.nav-cta i { color: white !important; }
        nav > ul > li > a.nav-cta:hover {
            transform: translateY(-2px);
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.35), 0 4px 12px rgba(234, 88, 12, 0.22);
        }
        nav > ul > li > a.nav-cta:focus:not(:focus-visible) { outline: none; }
        nav > ul > li > a.nav-cta:focus-visible {
            outline: 3px solid var(--gov-green-dark);
            outline-offset: 3px;
        }
        nav > ul > li > a.nav-cta.logged-in {
            background: linear-gradient(135deg, var(--gov-green-dark), var(--gov-green-main));
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.35), 0 2px 6px rgba(10, 76, 58, 0.18);
        }
        /* ปุ่มล็อกอินคู่ใน header (ส้ม + ขาว) — กันข้อความขาวบนพื้นขาว และให้อยู่บรรทัดเดียวกัน */
        nav > ul > li { display: flex; align-items: center; gap: 0.5rem; }
        nav > ul > li > a.nav-cta-citizen {
            background: #ffffff !important;
            color: var(--gov-green-main) !important;
            border: 1.5px solid var(--gov-green-main);
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.8), 0 2px 6px rgba(10, 76, 58, 0.12);
        }
        nav > ul > li > a.nav-cta-citizen i { color: var(--gov-green-main) !important; }
        nav > ul > li > a.nav-cta-citizen:hover {
            background: #ecfdf5 !important;
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.8), 0 4px 12px rgba(10, 76, 58, 0.16);
        }
        .session-timer {
            font-size: 0.72rem;
            font-weight: 600;
            margin-left: 4px;
            padding: 1px 8px;
            border-radius: 12px;
            background: rgba(255, 255, 255, 0.22);
        }

        /* DROPDOWN */
        .dropdown-menu {
            position: absolute;
            top: 100%;
            left: 0;
            min-width: 230px;
            background: #ffffff;
            border-radius: 16px;
            box-shadow: 0 20px 50px rgba(15, 23, 42, 0.14);
            padding: 0.5rem 0;
            opacity: 0;
            visibility: hidden;
            transform: translateY(8px);
            transition: all 0.25s ease;
            z-index: 1000;
            border: 1px solid var(--border-light);
            list-style: none;
        }
        .dropdown-menu.show {
            opacity: 1;
            visibility: visible;
            transform: translateY(0);
        }
        .dropdown-menu li a {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 0.6rem 1.2rem;
            color: var(--text-main);
            font-size: 0.86rem;
            transition: all 0.2s;
            border-left: 3px solid transparent;
        }
        .dropdown-menu li a:hover {
            background: #f0fdf4;
            color: var(--gov-green-dark);
            border-left-color: var(--gov-green-main);
        }
        .dropdown-menu li a i {
            width: 20px;
            color: var(--gov-green-main);
            text-align: center;
        }
        .dropdown-menu .divider {
            height: 1px;
            background: var(--border-light);
            margin: 0.35rem 1rem;
        }
        .dropdown-menu-right { left: auto; right: 0; }

        /* USER DROPDOWN */
        .user-cta { padding: 0.2rem 0.6rem; display: flex; align-items: center; gap: 8px; }
        .user-cta .user-cta-inner { display: flex; align-items: center; gap: 8px; }
        .avatar-sm {
            width: 30px; height: 30px;
            display: inline-flex; align-items: center; justify-content: center;
            border-radius: 50%;
            background: #ecfdf5;
            color: var(--gov-green-dark);
            font-weight: 700; font-size: 0.8rem;
        }
        .user-text {
            font-weight: 600; color: var(--gov-green-dark);
            max-width: 110px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
        }
        .user-dropdown { min-width: 280px; padding: 0.5rem; }
        .dropdown-user-card { display: flex; gap: 14px; align-items: center; padding: 0.6rem 0.8rem; }
        .avatar-lg {
            width: 60px; height: 60px; border-radius: 14px;
            background: linear-gradient(135deg, #ecfdf5, #d1fae5);
            display: flex; align-items: center; justify-content: center;
            font-size: 1.5rem; color: var(--gov-green-dark); font-weight: 800;
        }
        .user-card-right .name { font-weight: 700; color: var(--gov-green-dark); font-size: 1rem; }
        .user-card-right .email { color: var(--text-muted); font-size: 0.84rem; }
        .user-card-right .meta { color: var(--gov-green-main); font-size: 0.78rem; }
        .dropdown-menu li a.logout-link { color: #dc2626; font-weight: 600; }
        .dropdown-menu li a.logout-link:hover { background: #fef2f2; color: #991b1b; border-left-color: #dc2626; }

        /* SEARCH */
        .search-form {
            display: flex;
            align-items: center;
            background: var(--bg-soft);
            border-radius: 999px;
            padding: 0.15rem 0.15rem 0.15rem 0.9rem;
            margin-left: 0.4rem;
            border: 1px solid var(--border-light);
            transition: all 0.25s;
        }
        .search-form:focus-within {
            background: #fff;
            border-color: var(--gov-green-main);
            box-shadow: 0 0 0 3px rgba(18, 110, 81, 0.12);
        }
        .search-form input {
            border: none;
            background: transparent;
            padding: 0.3rem 0.4rem;
            font-family: 'Kanit', sans-serif;
            font-size: 0.85rem;
            outline: none;
            width: 120px;
            transition: 0.3s;
            color: var(--text-main);
        }
        .search-form input:focus { width: 170px; }
        .search-form button {
            background: linear-gradient(135deg, var(--gov-green-dark), var(--gov-green-main));
            color: white;
            border: none;
            border-radius: 999px;
            padding: 0.32rem 0.95rem;
            cursor: pointer;
            font-size: 0.8rem;
            font-family: 'Kanit', sans-serif;
        }
        .hamburger {
            display: none;
            font-size: 1.5rem;
            cursor: pointer;
            background: none;
            border: none;
            color: var(--gov-green-dark);
        }

        /* ============================================================
           HERO SLIDESHOW
           ============================================================ */
        .hero-slideshow {
            position: relative;
            width: 100%;
            overflow: hidden;
            background: #0f172a;
            margin: 0 auto;
            aspect-ratio: 16 / 7.5;
            max-height: 620px;
        }
        .slide {
            position: absolute;
            inset: 0;
            opacity: 0;
            visibility: hidden;
            transition: opacity 0.8s ease-in-out, visibility 0.8s ease-in-out;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2rem;
            overflow: hidden;
        }
        .slide.active { opacity: 1; visibility: visible; }
        .slide-media {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            object-fit: cover;
            object-position: center;
            z-index: 0;
        }
        .slide::after {
            content: '';
            position: absolute;
            inset: 0;
            background: linear-gradient(90deg,
                rgba(10, 52, 40, 0.85) 0%,
                rgba(10, 52, 40, 0.55) 48%,
                rgba(15, 23, 42, 0.25) 100%);
            z-index: 1;
            pointer-events: none;
        }
        .slide-content {
            position: relative;
            z-index: 2;
            max-width: 760px;
            width: 100%;
            color: white;
            animation: fadeUp 0.7s ease-out;
        }
        @keyframes fadeUp {
            from { opacity: 0; transform: translateY(24px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .slide-content .badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(245, 158, 11, 0.22);
            color: #fde68a;
            padding: 0.28rem 1.1rem;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 600;
            margin-bottom: 0.75rem;
            border: 1px solid rgba(253, 230, 138, 0.4);
            backdrop-filter: blur(6px);
        }
        .slide-content h2 {
            font-size: 2.7rem;
            font-weight: 800;
            text-shadow: 0 4px 24px rgba(0,0,0,0.35);
            margin-bottom: 0.65rem;
            line-height: 1.22;
        }
        .slide-content h2 .highlight { color: #fbbf24; }
        .slide-content p {
            font-size: 1.1rem;
            opacity: 0.95;
            margin-bottom: 1.4rem;
            max-width: 620px;
        }
        .hero-buttons { display: flex; gap: 0.85rem; flex-wrap: wrap; }
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 0.68rem 1.75rem;
            border-radius: 999px;
            font-weight: 600;
            transition: all 0.3s ease;
            border: none;
            cursor: pointer;
            font-size: 0.92rem;
            font-family: 'Kanit', sans-serif;
        }
        .btn-primary {
            background: linear-gradient(135deg, #f59e0b, #ea580c);
            color: #ffffff;
            box-shadow: 0 6px 20px rgba(245, 158, 11, 0.4);
        }
        .btn-primary:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 28px rgba(245, 158, 11, 0.55);
        }
        .btn-secondary {
            background: rgba(255, 255, 255, 0.16);
            color: white;
            border: 1.5px solid rgba(255, 255, 255, 0.4);
            backdrop-filter: blur(6px);
        }
        .btn-secondary:hover {
            background: white;
            color: var(--gov-green-dark);
            transform: translateY(-3px);
        }
        .hero-stats {
            display: flex;
            gap: 2.2rem;
            margin-top: 1.6rem;
            padding-top: 1.2rem;
            border-top: 1px solid rgba(255, 255, 255, 0.2);
            flex-wrap: wrap;
        }
        .hero-stats-item h3 {
            font-size: 1.75rem;
            font-weight: 800;
            color: #fbbf24;
            line-height: 1.2;
        }
        .hero-stats-item p {
            font-size: 0.82rem;
            opacity: 0.9;
            margin: 0;
        }
        .slider-btn {
            position: absolute;
            top: 50%;
            transform: translateY(-50%);
            background: rgba(255, 255, 255, 0.16);
            backdrop-filter: blur(8px);
            color: white;
            border: 1.5px solid rgba(255, 255, 255, 0.3);
            width: 48px;
            height: 48px;
            border-radius: 50%;
            font-size: 1.1rem;
            cursor: pointer;
            transition: all 0.3s;
            z-index: 10;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .slider-btn:hover {
            background: var(--gov-gold);
            border-color: var(--gov-gold);
            color: #fff;
            transform: translateY(-50%) scale(1.08);
        }
        .slider-btn.prev { left: 20px; }
        .slider-btn.next { right: 20px; }
        .slider-dots {
            position: absolute;
            bottom: 18px;
            left: 50%;
            transform: translateX(-50%);
            display: flex;
            gap: 10px;
            z-index: 10;
        }
        .dot {
            width: 12px;
            height: 12px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.35);
            cursor: pointer;
            transition: all 0.3s;
        }
        .dot.active {
            width: 32px;
            background: #fbbf24;
        }

        /* ============================================================
           HIGHLIGHT STATS RIBBON (แถบสถิติสีสันสดใส 4 สี)
           ============================================================ */
        .stats-ribbon {
            margin-top: -2.2rem;
            position: relative;
            z-index: 15;
            padding-bottom: 1rem;
        }
        .stats-ribbon-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 1.25rem;
        }
        .ribbon-card {
            background: #ffffff;
            border-radius: 20px;
            padding: 1.35rem 1.4rem;
            display: flex;
            align-items: center;
            gap: 1rem;
            box-shadow: 0 12px 32px rgba(15, 23, 42, 0.08);
            border: 1px solid var(--border-light);
            transition: transform 0.3s ease, box-shadow 0.3s ease;
        }
        .ribbon-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 18px 38px rgba(15, 23, 42, 0.12);
        }
        .ribbon-icon {
            width: 58px;
            height: 58px;
            border-radius: 16px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.6rem;
            flex-shrink: 0;
        }
        .ribbon-info h4 {
            font-size: 1.45rem;
            font-weight: 800;
            line-height: 1.2;
        }
        .ribbon-info p {
            font-size: 0.84rem;
            color: var(--text-muted);
        }

        /* ============================================================
           SECTION HEADERS มาตรฐานเดียวกันทั้งเว็บ
           ============================================================ */
        .section-badge-top {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 0.28rem 1rem;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 600;
            margin-bottom: 0.6rem;
        }
        .section-title {
            font-size: 2.2rem;
            font-weight: 800;
            color: var(--text-main);
            text-align: center;
            margin-bottom: 0.5rem;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
        }
        .section-subtitle {
            color: var(--text-muted);
            font-size: 1.05rem;
            text-align: center;
            max-width: 680px;
            margin: 0 auto 2.5rem;
        }

        /* ============================================================
           QUICK LINKS PORTAL (แผงไอคอนขนาดใหญ่ หลากสีสัน เต็มหน้าจอ)
           ============================================================ */
        .quick-links {
            padding: 3.5rem 0 4.5rem;
            background: radial-gradient(circle at top right, #eff6ff 0%, #f8fafc 45%, #f0fdf4 100%);
            position: relative;
        }
        .quick-header {
            text-align: center;
            margin-bottom: 2.5rem;
        }
        .quick-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 1.35rem;
        }
        .quick-card {
            position: relative;
            padding: 1.75rem 1.35rem 1.45rem;
            border-radius: 24px;
            background: #ffffff;
            border: 1.5px solid var(--border-light);
            box-shadow: 0 8px 24px rgba(15, 23, 42, 0.05);
            transition: all 0.35s cubic-bezier(0.175, 0.885, 0.32, 1.275);
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            overflow: hidden;
        }
        .quick-card::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 5px;
            background: var(--card-color, #126e51);
            transition: height 0.3s ease;
        }
        .quick-card:hover {
            transform: translateY(-10px);
            box-shadow: 0 22px 44px rgba(15, 23, 42, 0.12);
            border-color: var(--card-color, #126e51);
        }
        .quick-card-badge {
            position: absolute;
            top: 14px;
            right: 14px;
            font-size: 0.68rem;
            font-weight: 700;
            padding: 0.15rem 0.65rem;
            border-radius: 999px;
            background: var(--card-bg, #f1f5f9);
            color: var(--card-color, #0f172a);
        }
        .quick-icon-wrapper {
            width: 80px;
            height: 80px;
            border-radius: 24px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2.2rem;
            margin-top: 0.4rem;
            margin-bottom: 1rem;
            background: var(--card-bg, #ecfdf5);
            color: var(--card-color, #126e51);
            transition: all 0.35s ease;
            box-shadow: 0 10px 20px rgba(15, 23, 42, 0.06);
        }
        .quick-card:hover .quick-icon-wrapper {
            background: var(--card-color, #126e51);
            color: #ffffff !important;
            transform: scale(1.1) rotate(-5deg);
        }
        .quick-card h4 {
            font-size: 1.12rem;
            font-weight: 700;
            color: var(--text-main);
            margin-bottom: 0.4rem;
            line-height: 1.35;
        }
        .quick-card p {
            font-size: 0.86rem;
            color: var(--text-muted);
            margin-bottom: 1.1rem;
            line-height: 1.5;
            flex: 1;
        }
        .quick-arrow {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 0.82rem;
            font-weight: 600;
            padding: 0.38rem 1rem;
            border-radius: 999px;
            background: var(--card-bg, #f1f5f9);
            color: var(--card-color, #126e51);
            transition: all 0.3s ease;
        }
        .quick-card:hover .quick-arrow {
            background: var(--card-color, #126e51);
            color: #ffffff !important;
        }

        /* ============================================================
           ABOUT / FEATURED NEWS SECTION
           ============================================================ */
        .about-section {
            padding: 4.5rem 0;
            background: #ffffff;
        }
        .about-grid {
            display: grid;
            grid-template-columns: 1fr 1.1fr;
            gap: 3rem;
            align-items: center;
            background: linear-gradient(135deg, #f8fafc 0%, #f0fdf4 100%);
            border-radius: 28px;
            padding: 2.5rem;
            border: 1px solid #dcfce7;
            box-shadow: 0 14px 35px rgba(15, 23, 42, 0.05);
        }
        .about-image-wrapper {
            width: 100%;
            aspect-ratio: 4/3;
            border-radius: 20px;
            overflow: hidden;
            box-shadow: 0 12px 30px rgba(15, 23, 42, 0.1);
            background: #e2e8f0;
        }
        .about-image-wrapper img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.5s ease;
        }
        .about-image-wrapper:hover img { transform: scale(1.04); }
        .about-image-placeholder {
            width: 100%; height: 100%;
            display: flex; align-items: center; justify-content: center;
            font-size: 4.5rem; color: #10b981;
            background: linear-gradient(135deg, #ecfdf5, #d1fae5);
        }
        .about-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: linear-gradient(135deg, #f59e0b, #ea580c);
            color: white;
            padding: 0.3rem 1.1rem;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 600;
            margin-bottom: 0.8rem;
        }
        .about-content h3 {
            font-size: 1.85rem;
            font-weight: 800;
            color: var(--text-main);
            margin-bottom: 0.8rem;
            line-height: 1.35;
        }
        .about-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 0.8rem 1.2rem;
            margin-bottom: 1rem;
            padding-bottom: 0.8rem;
            border-bottom: 1px solid var(--border-light);
            font-size: 0.85rem;
            color: var(--text-muted);
        }
        .about-meta span { display: inline-flex; align-items: center; gap: 6px; }
        .about-meta i { color: var(--gov-green-main); }
        .about-category {
            background: #ecfdf5;
            padding: 0.15rem 0.8rem;
            border-radius: 999px;
            font-weight: 600;
            color: var(--gov-green-dark);
        }
        .about-excerpt {
            color: var(--text-muted);
            font-size: 1rem;
            line-height: 1.75;
            margin-bottom: 1.5rem;
        }
        .about-buttons { display: flex; gap: 1rem; flex-wrap: wrap; }
        .btn-about-readmore {
            display: inline-flex; align-items: center; gap: 8px;
            background: linear-gradient(135deg, var(--gov-green-dark), var(--gov-green-main));
            color: white;
            padding: 0.65rem 1.7rem;
            border-radius: 999px;
            font-weight: 600;
            transition: all 0.3s;
        }
        .btn-about-readmore:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 24px rgba(18, 110, 81, 0.3);
        }
        .btn-about-all {
            display: inline-flex; align-items: center; gap: 8px;
            background: #ffffff;
            color: var(--gov-green-dark);
            padding: 0.65rem 1.7rem;
            border-radius: 999px;
            font-weight: 600;
            border: 1.5px solid #cbd5e1;
            transition: all 0.3s;
        }
        .btn-about-all:hover {
            border-color: var(--gov-green-main);
            background: #f0fdf4;
        }

        /* ============================================================
           SERVICES SECTION (การ์ดบริการหลากสีสัน)
           ============================================================ */
        .services-section {
            padding: 4.5rem 0;
            background: var(--bg-light);
        }
        .services-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1.75rem;
        }
        .service-card {
            background: #ffffff;
            border-radius: 22px;
            padding: 2.1rem 1.75rem;
            box-shadow: 0 8px 25px rgba(15, 23, 42, 0.04);
            text-align: center;
            transition: all 0.35s ease;
            border: 1px solid var(--border-light);
            position: relative;
            overflow: hidden;
        }
        .service-card:hover {
            transform: translateY(-8px);
            box-shadow: 0 18px 40px rgba(15, 23, 42, 0.1);
            border-color: var(--srv-color, #126e51);
        }
        .service-icon-box {
            width: 76px;
            height: 76px;
            margin: 0 auto 1.2rem;
            border-radius: 22px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2.1rem;
            background: var(--srv-bg, #ecfdf5);
            color: var(--srv-color, #126e51);
            transition: all 0.35s ease;
        }
        .service-card:hover .service-icon-box {
            background: var(--srv-color, #126e51);
            color: #ffffff;
            transform: rotate(6deg) scale(1.08);
        }
        .service-card h4 {
            font-size: 1.25rem;
            color: var(--text-main);
            margin-bottom: 0.5rem;
            font-weight: 700;
        }
        .service-card p {
            color: var(--text-muted);
            font-size: 0.92rem;
        }

        /* ============================================================
           ACTIVITIES SECTION (ปรับพื้นหลังให้สว่างสดใส ไม่มืดทึบ)
           ============================================================ */
        .activities-section {
            padding: 4.5rem 0;
            background: linear-gradient(135deg, #fffbeb 0%, #f0f9ff 50%, #f0fdf4 100%);
            border-top: 1px solid var(--border-light);
            border-bottom: 1px solid var(--border-light);
        }
        .activities-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 1.5rem;
        }
        .activity-card {
            background: #ffffff;
            border-radius: 20px;
            overflow: hidden;
            border: 1px solid var(--border-light);
            box-shadow: 0 10px 28px rgba(15, 23, 42, 0.06);
            transition: all 0.35s ease;
            display: flex;
            flex-direction: column;
        }
        .activity-card:hover {
            transform: translateY(-8px);
            box-shadow: 0 20px 44px rgba(15, 23, 42, 0.12);
            border-color: var(--gov-gold);
        }
        .activity-card-image {
            position: relative;
            height: 175px;
            background: linear-gradient(135deg, #fef3c7, #fde68a);
            overflow: hidden;
        }
        .activity-card-image img {
            width: 100%; height: 100%;
            object-fit: cover;
            transition: transform 0.5s ease;
        }
        .activity-card:hover .activity-card-image img { transform: scale(1.06); }
        .activity-icon-placeholder {
            display: flex; align-items: center; justify-content: center;
            height: 100%; font-size: 3rem; color: #d97706;
        }
        .activity-date-badge {
            position: absolute;
            bottom: 10px; left: 10px;
            background: rgba(15, 23, 42, 0.8);
            backdrop-filter: blur(6px);
            color: white;
            padding: 4px 12px;
            border-radius: 999px;
            font-size: 0.74rem;
            display: flex; align-items: center; gap: 6px;
        }
        .activity-date-badge i { color: #fbbf24; }
        .activity-attachment-badge {
            position: absolute;
            top: 10px; right: 10px;
            background: #ffffff;
            color: var(--text-main);
            padding: 3px 10px;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 600;
            box-shadow: 0 2px 8px rgba(0,0,0,0.12);
        }
        .activity-card-body {
            padding: 1.25rem 1.35rem 1.4rem;
            display: flex;
            flex-direction: column;
            flex: 1;
        }
        .activity-meta-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 8px;
            gap: 4px;
        }
        .activity-category {
            display: inline-flex; align-items: center; gap: 5px;
            background: #fef3c7; color: #b45309;
            padding: 2px 10px; border-radius: 999px;
            font-size: 0.72rem; font-weight: 600;
        }
        .activity-status {
            display: inline-flex; align-items: center; gap: 4px;
            padding: 2px 10px; border-radius: 999px;
            font-size: 0.68rem; font-weight: 600;
        }
        .activity-status.upcoming { background: #dcfce7; color: #15803d; }
        .activity-status.ended { background: #f1f5f9; color: #64748b; }
        .activity-card-body h3 {
            font-size: 1.06rem;
            font-weight: 700;
            color: var(--text-main);
            margin-bottom: 6px;
            line-height: 1.4;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .activity-excerpt {
            color: var(--text-muted);
            font-size: 0.85rem;
            line-height: 1.6;
            margin-bottom: 12px;
            flex: 1;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .activity-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding-top: 12px;
            border-top: 1px solid var(--border-light);
            gap: 6px;
        }
        .activity-location {
            font-size: 0.76rem;
            color: var(--text-muted);
            display: flex; align-items: center; gap: 4px;
        }
        .activity-location i { color: #ef4444; }
        .btn-activity-detail {
            background: linear-gradient(135deg, #f59e0b, #ea580c);
            color: #ffffff;
            padding: 5px 14px;
            border-radius: 999px;
            font-size: 0.76rem;
            font-weight: 600;
            display: inline-flex; align-items: center; gap: 5px;
            transition: 0.25s;
        }
        .btn-activity-detail:hover {
            transform: translateX(3px);
            box-shadow: 0 4px 12px rgba(234, 88, 12, 0.3);
        }
        .no-activities {
            grid-column: 1 / -1;
            text-align: center;
            padding: 3rem 1rem;
            background: #ffffff;
            border-radius: 18px;
            border: 1px solid var(--border-light);
        }

        /* ============================================================
           GALLERY SECTION
           ============================================================ */
        .gallery-section {
            padding: 4.5rem 0;
            background: #ffffff;
        }
        .gallery-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
            gap: 1.75rem;
        }
        .gallery-card {
            background: #ffffff;
            border-radius: 20px;
            overflow: hidden;
            box-shadow: 0 8px 26px rgba(15, 23, 42, 0.06);
            transition: all 0.35s ease;
            border: 1px solid var(--border-light);
        }
        .gallery-card:hover {
            transform: translateY(-8px);
            box-shadow: 0 18px 42px rgba(15, 23, 42, 0.12);
            border-color: var(--gov-sky);
        }
        .gallery-card-image {
            position: relative;
            height: 200px;
            background: #e0f2fe;
            overflow: hidden;
        }
        .gallery-card-image img {
            width: 100%; height: 100%;
            object-fit: cover;
            transition: transform 0.5s ease;
        }
        .gallery-card:hover .gallery-card-image img { transform: scale(1.06); }
        .gallery-badge {
            position: absolute; top: 12px; right: 12px;
            background: rgba(15, 23, 42, 0.72);
            backdrop-filter: blur(6px);
            color: white; padding: 4px 12px; border-radius: 999px;
            font-size: 0.68rem; font-weight: 600;
            display: flex; align-items: center; gap: 5px;
        }
        .gallery-badge i { color: #38bdf8; }
        .gallery-date-badge {
            position: absolute; bottom: 12px; left: 12px;
            background: rgba(15, 23, 42, 0.72);
            color: white; padding: 4px 12px; border-radius: 999px;
            font-size: 0.7rem; display: flex; align-items: center; gap: 5px;
        }
        .gallery-date-badge i { color: #fbbf24; }
        .gallery-card-body { padding: 1.35rem 1.5rem 1.5rem; }
        .gallery-type-badge {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 2px 10px; border-radius: 999px;
            font-size: 0.68rem; font-weight: 600;
            background: #e0f2fe; color: #0284c7;
            margin-bottom: 6px;
        }
        .gallery-card-body h3 {
            font-size: 1.08rem; font-weight: 700; color: var(--text-main);
            margin-bottom: 6px;
            display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
        }
        .gallery-excerpt {
            color: var(--text-muted); font-size: 0.88rem; margin-bottom: 12px;
            display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
        }
        .gallery-footer {
            display: flex; align-items: center; justify-content: space-between;
            padding-top: 12px; border-top: 1px solid var(--border-light);
            font-size: 0.76rem; color: var(--text-muted);
        }
        .btn-gallery-view {
            background: linear-gradient(135deg, #0284c7, #2563eb);
            color: white; padding: 5px 14px; border-radius: 999px;
            font-size: 0.75rem; font-weight: 600;
            display: inline-flex; align-items: center; gap: 5px;
        }
        .no-gallery {
            grid-column: 1 / -1; text-align: center; padding: 3.5rem 1.5rem;
            background: var(--bg-light); border-radius: 20px; border: 1px solid var(--border-light);
        }

        /* ============================================================
           NEWS SECTION
           ============================================================ */
        .news-section {
            padding: 4.5rem 0;
            background: var(--bg-light);
        }
        .search-result-info {
            text-align: center; background: white; padding: 0.8rem 1.5rem;
            border-radius: 12px; margin: 0 auto 2rem; max-width: 600px;
            border: 1px solid var(--border-light);
        }
        .news-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(340px, 1fr));
            gap: 1.85rem;
        }
        .news-card {
            background: white; border-radius: 22px; overflow: hidden;
            box-shadow: 0 8px 26px rgba(15, 23, 42, 0.05);
            transition: all 0.35s ease;
            border: 1px solid var(--border-light);
            display: flex; flex-direction: column;
        }
        .news-card:hover {
            transform: translateY(-8px);
            box-shadow: 0 20px 44px rgba(15, 23, 42, 0.11);
            border-color: var(--gov-green-main);
        }
        .news-card-image {
            position: relative; height: 200px;
            background: linear-gradient(135deg, #ecfdf5, #d1fae5);
            overflow: hidden;
        }
        .news-card-image img {
            width: 100%; height: 100%; object-fit: cover;
            transition: transform 0.5s ease;
        }
        .news-card:hover .news-card-image img { transform: scale(1.05); }
        .news-image-placeholder {
            display: flex; align-items: center; justify-content: center;
            height: 100%; font-size: 3.8rem; color: #10b981;
        }
        .news-category-badge {
            position: absolute; top: 14px; left: 14px;
            background: rgba(15, 23, 42, 0.75); color: white;
            padding: 4px 14px; border-radius: 999px; font-size: 0.72rem; font-weight: 600;
            display: flex; align-items: center; gap: 5px;
        }
        .news-category-badge i { color: #fbbf24; }
        .news-attachment-badge {
            position: absolute; top: 14px; right: 14px;
            background: white; color: var(--text-main);
            padding: 4px 12px; border-radius: 999px; font-size: 0.72rem; font-weight: 600;
        }
        .news-card-body {
            padding: 1.5rem 1.65rem 1.65rem;
            display: flex; flex-direction: column; flex: 1;
        }
        .news-title {
            font-size: 1.18rem; font-weight: 700; color: var(--text-main);
            margin-bottom: 0.6rem; line-height: 1.4;
            display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
        }
        .news-title a:hover { color: var(--gov-green-main); }
        .news-meta {
            display: flex; flex-wrap: wrap; gap: 0.8rem 1.1rem;
            font-size: 0.8rem; color: var(--text-muted);
            margin-bottom: 0.8rem; padding-bottom: 0.8rem;
            border-bottom: 1px solid var(--border-light);
        }
        .news-meta span { display: inline-flex; align-items: center; gap: 5px; }
        .news-meta i { color: var(--gov-green-main); }
        .news-excerpt {
            color: var(--text-muted); font-size: 0.92rem; line-height: 1.65;
            margin-bottom: 1.2rem; flex: 1;
        }
        .news-footer { padding-top: 0.9rem; border-top: 1px solid var(--border-light); }
        .btn-news-readmore {
            display: inline-flex; align-items: center; gap: 6px;
            background: linear-gradient(135deg, var(--gov-green-dark), var(--gov-green-main));
            color: white; padding: 0.45rem 1.4rem; border-radius: 999px;
            font-size: 0.84rem; font-weight: 600; transition: 0.3s;
        }
        .btn-news-readmore:hover {
            transform: translateX(4px);
            box-shadow: 0 6px 18px rgba(18, 110, 81, 0.28);
        }
        .no-news-found {
            grid-column: 1 / -1; text-align: center; padding: 3.5rem 1.5rem;
            background: white; border-radius: 20px; border: 1px solid var(--border-light);
        }

        /* ============================================================
           SOCIAL FEED SECTION
           ============================================================ */
        .social-feed-section {
            padding: 4.5rem 0;
            background: #ffffff;
        }
        .social-feed-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
            gap: 1.8rem;
        }
        .social-card {
            background: #ffffff;
            border-radius: 22px;
            padding: 1.6rem 1.5rem;
            box-shadow: 0 8px 25px rgba(15, 23, 42, 0.05);
            border: 1px solid var(--border-light);
            transition: all 0.3s ease;
        }
        .social-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 15px 35px rgba(15, 23, 42, 0.09);
        }
        .social-card-header {
            display: flex; align-items: center; gap: 10px;
            margin-bottom: 1.2rem; padding-bottom: 0.8rem;
            border-bottom: 2px solid var(--bg-soft);
        }
        .social-card-header i { font-size: 1.85rem; }
        .social-card-header h4 { font-size: 1.1rem; font-weight: 700; color: var(--text-main); }
        .facebook-card .social-card-header i { color: #1877f2; }
        .youtube-card .social-card-header i { color: #ff0000; }
        .tiktok-card .social-card-header i { color: #000000; }
        .social-card-body {
            min-height: 240px;
            display: flex; align-items: center; justify-content: center; overflow: hidden;
        }
        .video-wrapper {
            position: relative; width: 100%; padding-bottom: 56.25%; height: 0;
            overflow: hidden; border-radius: 14px; background: var(--bg-soft);
        }
        .video-wrapper iframe {
            position: absolute; top: 0; left: 0; width: 100% !important; height: 100% !important;
            border: none; border-radius: 14px;
        }

        /* ============================================================
           CTA & FOOTER
           ============================================================ */
        .cta-section {
            padding: 4rem 0;
            background: linear-gradient(135deg, var(--gov-green-dark) 0%, #0f766e 55%, #0369a1 100%);
            color: white;
            text-align: center;
        }
        .cta-section h3 { font-size: 2.1rem; font-weight: 800; margin-bottom: 0.75rem; }
        .cta-section p { font-size: 1.05rem; opacity: 0.92; max-width: 620px; margin: 0 auto 1.8rem; }
        .cta-section .btn-group { display: flex; gap: 1rem; justify-content: center; flex-wrap: wrap; }

        footer {
            background: #0f172a;
            color: #cbd5e1;
            padding: 3.5rem 0 1.5rem;
            border-top: 4px solid var(--gov-gold);
        }
        .footer-grid {
            display: grid;
            grid-template-columns: 1.4fr 1fr 1fr 1fr;
            gap: 2rem;
            margin-bottom: 2.2rem;
        }
        .footer-grid h4 {
            color: #ffffff;
            margin-bottom: 1rem;
            font-size: 1.12rem;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .footer-grid h4 i { color: var(--gov-gold); }
        .footer-grid a {
            color: #94a3b8;
            display: block;
            margin: 0.45rem 0;
            transition: 0.25s;
            font-size: 0.92rem;
        }
        .footer-grid a:hover { color: #fbbf24; transform: translateX(4px); }
        .footer-grid .contact-info p { margin: 0.4rem 0; font-size: 0.92rem; color: #94a3b8; }
        .footer-grid .contact-info i { width: 24px; color: #38bdf8; }
        .footer-bottom {
            border-top: 1px solid #1e293b;
            padding-top: 1.4rem;
            text-align: center;
            font-size: 0.88rem;
            color: #64748b;
        }

        /* Паุ่มลอย Back to top */
        .back-to-top {
            position: fixed;
            bottom: 24px;
            right: 24px;
            width: 48px;
            height: 48px;
            border-radius: 50%;
            background: linear-gradient(135deg, var(--gov-green-dark), var(--gov-green-main));
            color: #fff;
            border: none;
            box-shadow: 0 8px 24px rgba(15, 23, 42, 0.25);
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.1rem;
            opacity: 0;
            visibility: hidden;
            transition: all 0.3s ease;
            z-index: 99;
        }
        .back-to-top.visible {
            opacity: 1;
            visibility: visible;
        }
        .back-to-top:hover {
            background: var(--gov-gold);
            transform: translateY(-4px);
        }

        /* ============================================================
           RESPONSIVE
           ============================================================ */
        @media (max-width: 1024px) {
            .stats-ribbon-grid { grid-template-columns: repeat(2, 1fr); }
            .quick-grid { grid-template-columns: repeat(3, 1fr); }
            .services-grid { grid-template-columns: repeat(2, 1fr); }
            .activities-grid { grid-template-columns: repeat(2, 1fr); }
            .about-grid { grid-template-columns: 1fr; padding: 1.8rem; }
            .footer-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 768px) {
            .top-bar .container { justify-content: center; text-align: center; }
            .hamburger { display: block; }
            .header-flex { flex-wrap: wrap; }
            nav > ul {
                display: none;
                flex-direction: column !important;
                width: 100%;
                background: #ffffff;
                padding: 0.6rem 0;
                margin-top: 0.8rem;
                border-radius: 16px;
                box-shadow: 0 12px 35px rgba(15, 23, 42, 0.12);
            }
            nav > ul.open { display: flex; }
            nav > ul > li { width: 100%; }
            nav > ul > li > a { padding: 0.7rem 1.4rem; border-radius: 0; }
            .dropdown-menu {
                position: static; box-shadow: none; border: none;
                opacity: 1; visibility: visible; transform: none;
                background: var(--bg-soft); display: none;
            }
            .dropdown-menu.show { display: block; }
            .quick-grid { grid-template-columns: repeat(2, 1fr); gap: 1rem; }
            .services-grid { grid-template-columns: 1fr; }
            .news-grid { grid-template-columns: 1fr; }
            .slide-content h2 { font-size: 1.85rem; }
            .section-title { font-size: 1.75rem; }
        }
        @media (max-width: 480px) {
            .stats-ribbon-grid { grid-template-columns: 1fr; }
            .quick-grid { grid-template-columns: repeat(2, 1fr); gap: 0.85rem; }
            .quick-card { padding: 1.25rem 0.85rem; }
            .quick-icon-wrapper { width: 62px; height: 62px; font-size: 1.65rem; }
            .quick-card h4 { font-size: 0.95rem; }
            .quick-card p { font-size: 0.76rem; }
            .activities-grid { grid-template-columns: 1fr; }
            .footer-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <!-- ===== TOP BAR ===== -->
    <div class="top-bar">
        <div class="container">
            <div class="top-bar-left">
                <span><i class="fas fa-building-columns" style="color:#fbbf24;"></i> สำนักงานสาธารณสุขอำเภอเทพา จังหวัดสงขลา</span>
                <span><i class="fas fa-location-dot" style="color:#38bdf8;"></i> 190 ถ.เกษตรขันต์ อ.เทพา จ.สงขลา 90150</span>
            </div>
            <div class="top-bar-right">
                <a href="tel:074376296" class="emergency-pill">
                    <i class="fas fa-phone-volume"></i> สายด่วน: (074) 376-296
                </a>
                <div class="social-mini">
                    <a href="https://www.facebook.com/profile.php?id=100088729981396" target="_blank" rel="noopener noreferrer" aria-label="Facebook"><i class="fab fa-facebook-f"></i></a>
                    <a href="#" aria-label="Line"><i class="fab fa-line"></i></a>
                    <a href="https://www.youtube.com/@thephadho/featured" target="_blank" rel="noopener noreferrer" aria-label="YouTube"><i class="fab fa-youtube"></i></a>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== HEADER ===== -->
    <?php
    if (file_exists(__DIR__ . '/header.php')) {
        require_once __DIR__ . '/header.php';
    }
    ?>

    <!-- ===== NEWS TICKER (แถบข่าวสารวิ่ง) ===== -->
    <div class="ticker-bar">
        <div class="container">
            <div class="ticker-wrap">
                <span class="ticker-badge"><i class="fas fa-bullhorn"></i> ประกาศล่าสุด</span>
                <div class="ticker-content">
                    <div class="ticker-track">
                        <?php if (!empty($news_with_images)): ?>
                            <?php foreach (array_slice($news_with_images, 0, 4) as $t_news): ?>
                                <span class="ticker-item">
                                    <i class="fas fa-circle-check"></i>
                                    <?php echo htmlspecialchars($t_news['title'], ENT_QUOTES, 'UTF-8'); ?>
                                    (<?php echo date('d/m/Y', strtotime($t_news['created_at'])); ?>)
                                </span>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <span class="ticker-item"><i class="fas fa-circle-check"></i> ยินดีต้อนรับสู่ระบบสารสนเทศและการบริการสุขภาพดิจิทัล สำนักงานสาธารณสุขอำเภอเทพา จังหวัดสงขลา</span>
                            <span class="ticker-item"><i class="fas fa-shield-halved"></i> ยกระดับความปลอดภัยบัญชีผู้ใช้งานด้วยระบบยืนยันตัวตน 2 ขั้นตอน (Google Authenticator 2FA)</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== HERO SLIDESHOW ===== -->
    <section class="hero-slideshow" id="heroSlider">
        <?php foreach ($hero_slides as $index => $slide): ?>
            <?php
            $slide_image = getHeroImageUrl($slide['image_path'] ?? '');
            $slide_badge = trim((string)($slide['badge'] ?? ''));
            $slide_title = trim((string)($slide['title'] ?? ''));
            $slide_highlight = trim((string)($slide['highlight'] ?? ''));
            $slide_description = trim((string)($slide['description'] ?? ''));
            $slide_primary_text = trim((string)($slide['primary_text'] ?? ''));
            $slide_primary_link = trim((string)($slide['primary_link'] ?? '#'));
            $slide_secondary_text = trim((string)($slide['secondary_text'] ?? ''));
            $slide_secondary_link = trim((string)($slide['secondary_link'] ?? '#'));
            $slide_stats = [];
            $stats_raw = trim((string)($slide['stats_json'] ?? ''));
            if (!empty($stats_raw)) {
                $decoded = json_decode($stats_raw, true);
                if (is_array($decoded)) {
                    $slide_stats = $decoded;
                }
            }
            if (empty($slide_stats)) {
                $slide_stats = [
                    ['value' => '11+', 'label' => 'รพ.สต. ในเครือข่าย'],
                    ['value' => '67,000+', 'label' => 'ประชากร'],
                    ['value' => '98%', 'label' => 'ความพึงพอใจ']
                ];
            }
            ?>
            <div class="slide<?php echo $index === 0 ? ' active' : ''; ?>">
                <img
                    class="slide-media"
                    src="<?php echo htmlspecialchars($slide_image, ENT_QUOTES, 'UTF-8'); ?>"
                    alt="<?php echo htmlspecialchars($slide_title !== '' ? $slide_title : 'สไลด์', ENT_QUOTES, 'UTF-8'); ?>"
                    loading="<?php echo $index === 0 ? 'eager' : 'lazy'; ?>"
                >
                <div class="container" style="width:100%;">
                    <div class="slide-content">
                        <?php if (!empty($slide_badge)): ?>
                            <span class="badge"><i class="fas fa-award"></i> <?php echo htmlspecialchars($slide_badge, ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php endif; ?>
                        <h2>
                            <?php echo htmlspecialchars($slide_title, ENT_QUOTES, 'UTF-8'); ?>
                            <?php if (!empty($slide_highlight)): ?>
                                <span class="highlight"><?php echo htmlspecialchars($slide_highlight, ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                        </h2>
                        <?php if (!empty($slide_description)): ?>
                            <p><?php echo htmlspecialchars($slide_description, ENT_QUOTES, 'UTF-8'); ?></p>
                        <?php endif; ?>
                        <div class="hero-buttons">
                            <?php if (!empty($slide_primary_text)): ?>
                                <a href="<?php echo htmlspecialchars(safePublicUrl($slide_primary_link ?: '#'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary">
                                    <i class="fas fa-bolt"></i> <?php echo htmlspecialchars($slide_primary_text, ENT_QUOTES, 'UTF-8'); ?>
                                </a>
                            <?php endif; ?>
                            <?php if (!empty($slide_secondary_text)): ?>
                                <a href="<?php echo htmlspecialchars(safePublicUrl($slide_secondary_link ?: '#'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-secondary">
                                    <i class="fas fa-compass"></i> <?php echo htmlspecialchars($slide_secondary_text, ENT_QUOTES, 'UTF-8'); ?>
                                </a>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($slide_stats)): ?>
                            <div class="hero-stats">
                                <?php foreach ($slide_stats as $stat): ?>
                                    <?php
                                    $stat_value = htmlspecialchars((string)($stat['value'] ?? ''), ENT_QUOTES, 'UTF-8');
                                    $stat_label = htmlspecialchars((string)($stat['label'] ?? ''), ENT_QUOTES, 'UTF-8');
                                    ?>
                                    <?php if ($stat_value !== '' || $stat_label !== ''): ?>
                                        <div class="hero-stats-item">
                                            <h3><?php echo $stat_value; ?></h3>
                                            <p><?php echo $stat_label; ?></p>
                                        </div>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
        <button class="slider-btn prev" id="prevSlide" aria-label="ก่อนหน้า"><i class="fas fa-chevron-left"></i></button>
        <button class="slider-btn next" id="nextSlide" aria-label="ถัดไป"><i class="fas fa-chevron-right"></i></button>
        <div class="slider-dots" id="sliderDots">
            <?php foreach ($hero_slides as $index => $slide): ?>
                <span class="dot<?php echo $index === 0 ? ' active' : ''; ?>" data-index="<?php echo (int)$index; ?>"></span>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- ===== STATS RIBBON (4 สีสดใส) ===== -->
    <section class="stats-ribbon">
        <div class="container">
            <div class="stats-ribbon-grid">
                <div class="ribbon-card">
                    <div class="ribbon-icon" style="background:#dcfce7; color:#059669;">
                        <i class="fas fa-hospital"></i>
                    </div>
                    <div class="ribbon-info">
                        <h4 style="color:#059669;">11 แห่ง</h4>
                        <p>เครือข่าย รพ.สต. อำเภอเทพา</p>
                    </div>
                </div>
                <div class="ribbon-card">
                    <div class="ribbon-icon" style="background:#e0f2fe; color:#0284c7;">
                        <i class="fas fa-user-doctor"></i>
                    </div>
                    <div class="ribbon-info">
                        <h4 style="color:#0284c7;">500+ คน</h4>
                        <p>บุคลากรทางการแพทย์และ อสม.</p>
                    </div>
                </div>
                <div class="ribbon-card">
                    <div class="ribbon-icon" style="background:#fef3c7; color:#d97706;">
                        <i class="fas fa-users"></i>
                    </div>
                    <div class="ribbon-info">
                        <h4 style="color:#d97706;">67,000+ คน</h4>
                        <p>ประชากรในพื้นที่รับผิดชอบ</p>
                    </div>
                </div>
                <div class="ribbon-card">
                    <div class="ribbon-icon" style="background:#ffe4e6; color:#e11d48;">
                        <i class="fas fa-heart-circle-check"></i>
                    </div>
                    <div class="ribbon-info">
                        <h4 style="color:#e11d48;">24 ชั่วโมง</h4>
                        <p>เฝ้าระวังและประสานงานฉุกเฉิน</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ============================================================
    QUICK LINKS PORTAL (ระบบงานและบริการดิจิทัล — ไอคอนใหญ่หลากสี)
    ============================================================ -->
    <section class="quick-links" id="quick-portal">
        <div class="container">
            <div class="quick-header">
                <span class="section-badge-top" style="background:#fef3c7; color:#b45309;">
                    <i class="fas fa-grid-2"></i> SMART DIGITAL PORTAL
                </span>
                <h2 class="section-title">
                    <i class="fas fa-rocket" style="color:#f59e0b;"></i>
                    ระบบสารสนเทศและบริการประชาชน
                </h2>
                <p class="section-subtitle">ศูนย์รวมระบบปฏิบัติการดิจิทัลและบริการออนไลน์ของสำนักงานสาธารณสุขอำเภอเทพา</p>
            </div>

            <div class="quick-grid">
                <?php if (!empty($quick_menus)): ?>
                    <?php
                    $fallbackPalette = array_values($menuColors);
                    foreach ($quick_menus as $idx => $menu):
                        $title = $menu['title'];
                        $link = htmlspecialchars(safePublicUrl($menu['link'] ?? ''), ENT_QUOTES, 'UTF-8');
                        $target = !empty($menu['target']) ? ' target="' . htmlspecialchars($menu['target'], ENT_QUOTES) . '"' : '';
                        
                        $palette = $menuColors[$title] ?? $fallbackPalette[$idx % count($fallbackPalette)];
                        $icon    = $palette['icon'] ?? 'fa-layer-group';
                        $color   = $palette['color'] ?? '#0284c7';
                        $bgColor = $palette['bg'] ?? '#e0f2fe';
                        $badge   = $palette['badge'] ?? 'System';
                    ?>
                        <a href="<?php echo $link; ?>" class="quick-card" <?php echo $target; ?> style="--card-color: <?php echo $color; ?>; --card-bg: <?php echo $bgColor; ?>;">
                            <span class="quick-card-badge"><?php echo htmlspecialchars($badge, ENT_QUOTES, 'UTF-8'); ?></span>
                            <div class="quick-icon-wrapper">
                                <i class="fas <?php echo htmlspecialchars($icon, ENT_QUOTES); ?>"></i>
                            </div>
                            <h4><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></h4>
                            <p><?php echo htmlspecialchars($menu['description'] ?? 'เข้าใช้งานระบบ ' . $title, ENT_QUOTES, 'UTF-8'); ?></p>
                            <span class="quick-arrow">
                                เข้าสู่ระบบงาน <i class="fas fa-arrow-right"></i>
                            </span>
                        </a>
                    <?php endforeach; ?>
                <?php else: ?>
                    <?php foreach ($default_portal_items as $item): ?>
                        <a href="<?php echo htmlspecialchars(safePublicUrl($item['link'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" class="quick-card" style="--card-color: <?php echo $item['color']; ?>; --card-bg: <?php echo $item['bg']; ?>;">
                            <span class="quick-card-badge"><?php echo htmlspecialchars($item['badge'], ENT_QUOTES); ?></span>
                            <div class="quick-icon-wrapper">
                                <i class="fas <?php echo htmlspecialchars($item['icon'], ENT_QUOTES); ?>"></i>
                            </div>
                            <h4><?php echo htmlspecialchars($item['title'], ENT_QUOTES); ?></h4>
                            <p><?php echo htmlspecialchars($item['desc'], ENT_QUOTES); ?></p>
                            <span class="quick-arrow">
                                เข้าสู่บริการ <i class="fas fa-arrow-right"></i>
                            </span>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- ===== ABOUT / FEATURED NEWS SECTION ===== -->
    <section class="about-section">
        <div class="container">
            <div class="about-grid">
                <div class="about-image-wrapper">
                    <?php
                    $about_image = '';
                    if ($latest_news_about && !empty($latest_news_about['id'])) {
                        try {
                            $stmt_img = $pdo->prepare("
                                SELECT file_path, is_image 
                                FROM web_news_attachments 
                                WHERE news_id = ? AND is_image = 1 
                                ORDER BY id ASC 
                                LIMIT 1
                            ");
                            $stmt_img->execute([$latest_news_about['id']]);
                            $img_data = $stmt_img->fetch(PDO::FETCH_ASSOC);
                            if ($img_data) {
                                $about_image = $img_data['file_path'];
                            }
                        } catch (PDOException $e) {
                            $about_image = '';
                        }
                    }
                    ?>
                    <?php if ($about_image): ?>
                        <img src="<?php echo htmlspecialchars(safePublicImageUrl($about_image), ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($latest_news_about['title'] ?? 'ข่าวประชาสัมพันธ์', ENT_QUOTES, 'UTF-8'); ?>">
                    <?php else: ?>
                        <div class="about-image-placeholder">
                            <i class="fas fa-newspaper"></i>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="about-content">
                    <?php if ($latest_news_about): ?>
                        <div class="about-badge">
                            <i class="fas fa-star"></i> ข่าวประชาสัมพันธ์เด่น
                        </div>
                        <h3><?php echo htmlspecialchars($latest_news_about['title'], ENT_QUOTES, 'UTF-8'); ?></h3>
                        <div class="about-meta">
                            <span class="about-category">
                                <i class="fas fa-tag"></i> <?php echo htmlspecialchars($latest_news_about['category_name'] ?? 'ประชาสัมพันธ์', ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                            <span>
                                <i class="fas fa-calendar-alt"></i> <?php echo date('d/m/Y H:i', strtotime($latest_news_about['created_at'])); ?>
                            </span>
                            <span>
                                <i class="fas fa-user"></i> <?php echo htmlspecialchars($latest_news_about['created_by'] ?? 'Admin', ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                            <?php if (!empty($latest_news_about['views'])): ?>
                                <span>
                                    <i class="fas fa-eye"></i> <?php echo number_format((int)$latest_news_about['views']); ?> ครั้ง
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="about-excerpt">
                            <?php echo htmlspecialchars(truncateText($latest_news_about['content'], 260), ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                        <div class="about-buttons">
                            <a href="<?php echo htmlspecialchars(safePublicUrl($latest_news_about['link_url'] ?? '', '#news'), ENT_QUOTES, 'UTF-8'); ?>" class="btn-about-readmore" <?php echo !empty($latest_news_about['link_url']) && safePublicUrl($latest_news_about['link_url']) !== '#' ? 'target="_blank" rel="noopener noreferrer"' : ''; ?>>
                                <i class="fas fa-book-open"></i> อ่านรายละเอียด
                            </a>
                            <a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES); ?>/page/news/new_main.php" class="btn-about-all">
                                <i class="fas fa-list"></i> ข่าวสารทั้งหมด
                            </a>
                        </div>
                    <?php else: ?>
                        <div class="about-badge">
                            <i class="fas fa-bullhorn"></i> ข่าวประชาสัมพันธ์
                        </div>
                        <h3>ศูนย์ข้อมูลข่าวสาร สำนักงานสาธารณสุขอำเภอเทพา</h3>
                        <p class="about-excerpt">ติดตามประกาศ นโยบายสาธารณสุข โครงการส่งเสริมสุขภาพ และข่าวสารการจัดซื้อจัดจ้างของหน่วยงานได้อย่างรวดเร็วและโปร่งใส</p>
                        <div class="about-buttons">
                            <a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES); ?>/page/news/new_main.php" class="btn-about-all">
                                <i class="fas fa-list"></i> ดูข่าวทั้งหมด
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- ===== SERVICES SECTION ===== -->
    <section class="services-section" id="services">
        <div class="container">
            <div style="text-align:center;">
                <span class="section-badge-top" style="background:#e0f2fe; color:#0284c7;">
                    <i class="fas fa-hand-holding-medical"></i> HEALTHCARE SERVICES
                </span>
            </div>
            <h2 class="section-title"><i class="fas fa-heart-pulse" style="color:#e11d48;"></i> ภารกิจและบริการด้านสุขภาพ</h2>
            <p class="section-subtitle">มุ่งเน้นการส่งเสริมสุขภาพ การป้องกันโรค และการคุ้มครองผู้บริโภคอย่างทั่วถึงทุกครัวเรือน</p>
            <?php
            $srvPalette = [
                ['color' => '#059669', 'bg' => '#d1fae5'],
                ['color' => '#0284c7', 'bg' => '#e0f2fe'],
                ['color' => '#d97706', 'bg' => '#fef3c7'],
                ['color' => '#7c3aed', 'bg' => '#ede9fe'],
                ['color' => '#e11d48', 'bg' => '#ffe4e6'],
                ['color' => '#ea580c', 'bg' => '#ffedd5'],
            ];
            ?>
            <div class="services-grid">
                <?php if (!empty($services)): ?>
                    <?php foreach ($services as $idx => $service):
                        $sp = $srvPalette[$idx % count($srvPalette)];
                    ?>
                        <div class="service-card" style="--srv-color: <?php echo $sp['color']; ?>; --srv-bg: <?php echo $sp['bg']; ?>;">
                            <div class="service-icon-box">
                                <i class="fas <?php echo htmlspecialchars($service['icon'] ?? 'fa-stethoscope', ENT_QUOTES); ?>"></i>
                            </div>
                            <h4><?php echo htmlspecialchars($service['title'], ENT_QUOTES, 'UTF-8'); ?></h4>
                            <p><?php echo htmlspecialchars($service['description'], ENT_QUOTES, 'UTF-8'); ?></p>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="service-card" style="--srv-color:#059669; --srv-bg:#d1fae5;">
                        <div class="service-icon-box"><i class="fas fa-stethoscope"></i></div>
                        <h4>ตรวจคัดกรองสุขภาพ</h4>
                        <p>ประเมินสุขภาพเบื้องต้น คัดกรองความเสี่ยง และวางแผนดูแลสุขภาพเชิงรุกในชุมชน</p>
                    </div>
                    <div class="service-card" style="--srv-color:#0284c7; --srv-bg:#e0f2fe;">
                        <div class="service-icon-box"><i class="fas fa-tooth"></i></div>
                        <h4>ทันตสาธารณสุข</h4>
                        <p>ส่งเสริมสุขภาพช่องปากในโรงเรียนและชุมชน บริการตรวจและป้องกันโรคฟันผุ</p>
                    </div>
                    <div class="service-card" style="--srv-color:#d97706; --srv-bg:#fef3c7;">
                        <div class="service-icon-box"><i class="fas fa-baby"></i></div>
                        <h4>อนามัยแม่และเด็ก</h4>
                        <p>ติดตามพัฒนาการเด็กปฐมวัย โภชนาการ และการสร้างเสริมภูมิคุ้มกันโรคตามเกณฑ์</p>
                    </div>
                    <div class="service-card" style="--srv-color:#7c3aed; --srv-bg:#ede9fe;">
                        <div class="service-icon-box"><i class="fas fa-brain"></i></div>
                        <h4>สุขภาพจิตและยาเสพติด</h4>
                        <p>ให้คำปรึกษาสุขภาพจิต คัดกรองความเครียด และบำบัดฟื้นฟูผู้ป่วยในชุมชน</p>
                    </div>
                    <div class="service-card" style="--srv-color:#e11d48; --srv-bg:#ffe4e6;">
                        <div class="service-icon-box"><i class="fas fa-heart-circle-bolt"></i></div>
                        <h4>คลินิกโรคไม่ติดต่อเรื้อรัง</h4>
                        <p>ดูแลต่อเนื่องผู้ป่วยเบาหวาน ความดันโลหิตสูง และป้องกันภาวะแทรกซ้อน</p>
                    </div>
                    <div class="service-card" style="--srv-color:#ea580c; --srv-bg:#ffedd5;">
                        <div class="service-icon-box"><i class="fas fa-shield-virus"></i></div>
                        <h4>ควบคุมและเฝ้าระวังโรค</h4>
                        <p>ทีมสอบสวนโรคเคลื่อนที่เร็ว (SRRT) เฝ้าระวังโรคติดต่อและภัยสุขภาพตลอด 24 ชม.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- ============================================================
    ACTIVITIES SECTION
    ============================================================ -->
    <section class="activities-section">
        <div class="container">
            <div style="text-align:center;">
                <span class="section-badge-top" style="background:#fef3c7; color:#b45309;">
                    <i class="fas fa-calendar-star"></i> UPCOMING & RECENT EVENTS
                </span>
            </div>
            <h2 class="section-title"><i class="fas fa-calendar-check" style="color:#f59e0b;"></i> กิจกรรมและโครงการสำคัญ</h2>
            <p class="section-subtitle">ติดตามกำหนดการอบรม ประชุมวิชาการ และการลงพื้นที่ออกหน่วยบริการสุขภาพ</p>
            <div class="activities-grid">
                <?php if (!empty($activities)): ?>
                    <?php foreach ($activities as $activity): 
                        $thumbnail = getActivityThumbnail($activity);
                        $attachmentCount = (int)($activity['attachment_count'] ?? 0);
                        $statusBadge = getActivityStatus($activity['event_date'] ?? '');
                        $category_names = ['1'=>'กิจกรรมพิเศษ','2'=>'งานสัมมนา','3'=>'อบรม','4'=>'จิตอาสา','5'=>'การศึกษา','6'=>'ประชุม','7'=>'กีฬา','8'=>'สิ่งแวดล้อม','9'=>'วิชาการ','10'=>'ประกวด'];
                        $catName = $category_names[$activity['category_id'] ?? ''] ?? 'กิจกรรม';
                        $catIcon = getCategoryIcon($activity['category_id'] ?? 0);
                    ?>
                        <div class="activity-card">
                            <div class="activity-card-image">
                                <?php if ($thumbnail): ?>
                                    <img src="<?php echo htmlspecialchars($thumbnail, ENT_QUOTES); ?>" alt="<?php echo htmlspecialchars($activity['title'], ENT_QUOTES); ?>">
                                <?php else: ?>
                                    <div class="activity-icon-placeholder">
                                        <i class="fas fa-calendar-check"></i>
                                    </div>
                                <?php endif; ?>
                                <div class="activity-date-badge">
                                    <i class="fas fa-calendar-alt"></i>
                                    <?php echo formatActivityDate($activity['event_date'] ?? ''); ?>
                                </div>
                                <?php if ($attachmentCount > 0): ?>
                                    <div class="activity-attachment-badge">
                                        <i class="fas fa-paperclip"></i> <?php echo $attachmentCount; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="activity-card-body">
                                <div class="activity-meta-top">
                                    <span class="activity-category">
                                        <i class="fas <?php echo htmlspecialchars($catIcon, ENT_QUOTES); ?>"></i> <?php echo htmlspecialchars($catName, ENT_QUOTES); ?>
                                    </span>
                                    <?php echo $statusBadge; ?>
                                </div>
                                <h3><?php echo htmlspecialchars($activity['title'], ENT_QUOTES, 'UTF-8'); ?></h3>
                                <p class="activity-excerpt">
                                    <?php echo htmlspecialchars(truncateText($activity['content'] ?? '', 100), ENT_QUOTES, 'UTF-8'); ?>
                                </p>
                                <div class="activity-footer">
                                    <div class="activity-location">
                                        <i class="fas fa-map-marker-alt"></i>
                                        <?php echo !empty($activity['event_location']) ? htmlspecialchars($activity['event_location'], ENT_QUOTES) : 'สสอ.เทพา'; ?>
                                    </div>
                                    <a href="<?php echo htmlspecialchars(safePublicUrl($activity['link_url'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" class="btn-activity-detail">
                                        ดูรายละเอียด <i class="fas fa-arrow-right"></i>
                                    </a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="no-activities">
                        <i class="fas fa-calendar-alt" style="font-size:3rem;color:#f59e0b;display:block;margin-bottom:0.8rem;"></i>
                        <h4 style="color:var(--text-main);">ยังไม่มีรายการกิจกรรมใหม่ในขณะนี้</h4>
                        <p style="color:var(--text-muted);">ท่านสามารถติดตามปฏิทินกิจกรรมประจำเดือนได้เร็วๆ นี้</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- ============================================================
    LATEST NEWS SECTION
    ============================================================ -->
    <section class="news-section" id="news">
        <div class="container">
            <div style="text-align:center;">
                <span class="section-badge-top" style="background:#dcfce7; color:#15803d;">
                    <i class="fas fa-newspaper"></i> PUBLIC RELATIONS & ANNOUNCEMENTS
                </span>
            </div>
            <h2 class="section-title"><i class="fas fa-bullhorn" style="color:#126e51;"></i> ข่าวสารและประกาศราชการ</h2>
            <p class="section-subtitle">อัปเดตข่าวประชาสัมพันธ์ ประกาศรับสมัครงาน และการจัดซื้อจัดจ้าง</p>

            <?php if ($search_performed && !empty($search_query)): ?>
                <div class="search-result-info">
                    <i class="fas fa-search"></i> ผลการค้นหา "<strong><?php echo htmlspecialchars($search_query, ENT_QUOTES); ?></strong>" พบ <?php echo count($search_results); ?> รายการ
                </div>
            <?php endif; ?>

            <div class="news-grid">
                <?php
                $display_news = $search_performed ? $search_results : $news_with_images;
                if (!empty($display_news)):
                    foreach ($display_news as $news):
                        $thumbnail = getNewsThumbnail($news);
                        $attachmentCount = (int)($news['attachment_count'] ?? 0);
                        $createdDate = !empty($news['created_at']) ? date('d/m/Y', strtotime($news['created_at'])) : '-';
                        $createdTime = !empty($news['created_at']) ? date('H:i', strtotime($news['created_at'])) : '';
                        $categoryName = $news['category_name'] ?? 'ทั่วไป';
                ?>
                    <div class="news-card">
                        <div class="news-card-image">
                            <?php if ($thumbnail): ?>
                                <img src="<?php echo htmlspecialchars($thumbnail, ENT_QUOTES); ?>" alt="<?php echo htmlspecialchars($news['title'], ENT_QUOTES); ?>">
                            <?php else: ?>
                                <div class="news-image-placeholder">
                                    <i class="fas fa-newspaper"></i>
                                </div>
                            <?php endif; ?>
                            <div class="news-category-badge">
                                <i class="fas fa-tag"></i> <?php echo htmlspecialchars($categoryName, ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                            <?php if ($attachmentCount > 0): ?>
                                <div class="news-attachment-badge">
                                    <i class="fas fa-paperclip"></i> <?php echo $attachmentCount; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div class="news-card-body">
                            <h3 class="news-title">
                                <a href="<?php echo htmlspecialchars(safePublicUrl($news['link_url'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" <?php echo !empty($news['link_url']) && safePublicUrl($news['link_url']) !== '#' ? 'target="_blank" rel="noopener noreferrer"' : ''; ?>>
                                    <?php echo htmlspecialchars($news['title'], ENT_QUOTES, 'UTF-8'); ?>
                                </a>
                            </h3>
                            <div class="news-meta">
                                <span><i class="fas fa-calendar-alt"></i> <?php echo $createdDate; ?></span>
                                <?php if ($createdTime): ?>
                                    <span><i class="fas fa-clock"></i> <?php echo $createdTime; ?></span>
                                <?php endif; ?>
                                <span><i class="fas fa-user"></i> <?php echo htmlspecialchars($news['created_by'] ?? 'Admin', ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php if (!empty($news['views'])): ?>
                                    <span><i class="fas fa-eye"></i> <?php echo number_format((int)$news['views']); ?></span>
                                <?php endif; ?>
                            </div>
                            <p class="news-excerpt">
                                <?php echo htmlspecialchars(truncateText($news['content'] ?? '', 120), ENT_QUOTES, 'UTF-8'); ?>
                            </p>
                            <div class="news-footer">
                                <?php if (!empty($news['link_url'])): ?>
                                    <a href="<?php echo htmlspecialchars(safePublicUrl($news['link_url'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="btn-news-readmore">
                                        อ่านเพิ่มเติม <i class="fas fa-arrow-right"></i>
                                    </a>
                                <?php else: ?>
                                    <span style="color:#94a3b8; font-size:0.84rem;">อ่านเพิ่มเติม</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; else: ?>
                    <div class="no-news-found">
                        <i class="fas fa-inbox" style="font-size:3rem;color:#10b981;display:block;margin-bottom:1rem;"></i>
                        <h4 style="color:var(--text-main);"><?php echo $search_performed ? 'ไม่พบข่าวที่ค้นหา' : 'ยังไม่มีข่าวประชาสัมพันธ์ในขณะนี้'; ?></h4>
                        <p style="color:var(--text-muted);"><?php echo $search_performed ? 'กรุณาลองค้นหาด้วยคำสำคัญอื่น' : 'โปรดติดตามอัปเดตข่าวสารใหม่เร็วๆ นี้'; ?></p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- ============================================================
    GALLERY IMAGES SECTION
    ============================================================ -->
    <section class="gallery-section" id="gallery">
        <div class="container">
            <div style="text-align:center;">
                <span class="section-badge-top" style="background:#ede9fe; color:#6d28d9;">
                    <i class="fas fa-camera-retro"></i> PHOTO GALLERY
                </span>
            </div>
            <h2 class="section-title"><i class="fas fa-images" style="color:#7c3aed;"></i> ประมวลภาพกิจกรรม</h2>
            <p class="section-subtitle">ภาพบรรยากาศการปฏิบัติงานและกิจกรรมส่งเสริมสุขภาพในพื้นที่อำเภอเทพา</p>

            <div class="gallery-grid">
                <?php if (!empty($gallery_images)): ?>
                    <?php foreach ($gallery_images as $img):
                        $img_url = getGalleryImageUrl($img['image_path'] ?? '');
                        $img_date = !empty($img['created_at']) ? date('d/m/Y', strtotime($img['created_at'])) : '';
                        $file_size = formatFileSize($img['file_size'] ?? 0);
                        $created_by = $img['created_by'] ?? 'Admin';
                        $has_link = !empty($img['link_url']);
                    ?>
                        <div class="gallery-card">
                            <div class="gallery-card-image">
                                <?php if ($img_url): ?>
                                    <img src="<?php echo htmlspecialchars($img_url, ENT_QUOTES); ?>" alt="<?php echo htmlspecialchars($img['alt_text'] ?? $img['title'], ENT_QUOTES, 'UTF-8'); ?>" onerror="this.style.display='none';">
                                <?php endif; ?>
                                <span class="gallery-badge">
                                    <i class="fas fa-camera"></i> ภาพกิจกรรม
                                </span>
                                <?php if ($img_date): ?>
                                    <span class="gallery-date-badge">
                                        <i class="fas fa-calendar-alt"></i> <?php echo $img_date; ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <div class="gallery-card-body">
                                <span class="gallery-type-badge">
                                    <i class="fas fa-file-image"></i> <?php echo strtoupper(pathinfo($img['image_name'] ?? 'JPG', PATHINFO_EXTENSION) ?: 'IMAGE'); ?>
                                </span>
                                <h3><?php echo htmlspecialchars($img['title'], ENT_QUOTES, 'UTF-8'); ?></h3>
                                <p class="gallery-excerpt">
                                    <?php echo htmlspecialchars(truncateText($img['description'] ?? 'ประมวลภาพกิจกรรม สสอ.เทพา', 80), ENT_QUOTES, 'UTF-8'); ?>
                                </p>
                                <div class="gallery-footer">
                                    <span><i class="fas fa-user"></i> <?php echo htmlspecialchars($created_by, ENT_QUOTES, 'UTF-8'); ?> (<?php echo $file_size; ?>)</span>
                                    <a href="<?php echo htmlspecialchars(safePublicUrl($has_link ? ($img['link_url'] ?? '') : $img_url), ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="btn-gallery-view">
                                        ดูภาพ <i class="fas fa-up-right-from-square"></i>
                                    </a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="no-gallery">
                        <i class="fas fa-images" style="font-size:3rem; color:#7c3aed; margin-bottom:0.8rem; display:block;"></i>
                        <h4>ยังไม่มีภาพกิจกรรมในอัลบั้ม</h4>
                        <p>โปรดติดตามภาพกิจกรรมใหม่เร็วๆ นี้</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- ===== SOCIAL FEED SECTION ===== -->
    <section class="social-feed-section" id="social-feed">
        <div class="container">
            <div style="text-align:center;">
                <span class="section-badge-top" style="background:#ffe4e6; color:#e11d48;">
                    <i class="fas fa-hashtag"></i> SOCIAL MEDIA CHANNELS
                </span>
            </div>
            <h2 class="section-title"><i class="fas fa-share-nodes" style="color:#0284c7;"></i> ติดตามความเคลื่อนไหวออนไลน์</h2>
            <p class="section-subtitle">เชื่อมต่อข่าวสารและสาระสุขภาพผ่านช่องทางโซเชียลมีเดียอย่างเป็นทางการ</p>

            <div class="social-feed-grid">
                <div class="social-card facebook-card">
                    <div class="social-card-header">
                        <i class="fab fa-facebook"></i>
                        <h4>Facebook Official</h4>
                    </div>
                    <div class="social-card-body">
                        <div class="fb-page"
                             data-tabs="timeline,events"
                             data-href="https://www.facebook.com/profile.php?id=100088729981396"
                             data-width="340"
                             data-height="380"
                             data-hide-cover="false"
                             data-adapt-container-width="true"
                             data-show-facepile="true">
                            <blockquote cite="https://www.facebook.com/profile.php?id=100088729981396" class="fb-xfbml-parse-ignore">
                                <a href="https://www.facebook.com/profile.php?id=100088729981396">สำนักงานสาธารณสุขอำเภอเทพา จังหวัดสงขลา</a>
                            </blockquote>
                        </div>
                        <div id="fb-root"></div>
                        <script async defer crossorigin="anonymous" src="https://connect.facebook.net/th_TH/sdk.js#xfbml=1&version=v18.0"></script>
                    </div>
                </div>

                <div class="social-card youtube-card">
                    <div class="social-card-header">
                        <i class="fab fa-youtube"></i>
                        <h4>YouTube Channel</h4>
                    </div>
                    <div class="social-card-body">
                        <div class="video-wrapper">
                            <iframe src="https://www.youtube-nocookie.com/embed/PB1ynjOk0CU" 
                                    title="งานเกษียณ สสอ67 — thepha dho official" 
                                    allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" 
                                    referrerpolicy="strict-origin-when-cross-origin"
                                    allowfullscreen>
                            </iframe>
                            <p style="margin-top:0.6rem;font-size:0.82rem;text-align:center;">
                                <a href="https://www.youtube.com/@thephadho/featured" target="_blank" rel="noopener noreferrer">ติดตามช่อง thepha dho official บน YouTube <i class="fas fa-external-link-alt"></i></a>
                            </p>
                        </div>
                    </div>
                </div>

                <div class="social-card tiktok-card">
                    <div class="social-card-header">
                        <i class="fab fa-tiktok"></i>
                        <h4>TikTok สุขภาพ</h4>
                    </div>
                    <div class="social-card-body">
                        <div class="video-wrapper" style="display:flex; align-items:center; justify-content:center; padding:1.5rem; text-align:center;">
                            <div>
                                <i class="fab fa-tiktok" style="font-size:3rem; color:#0f172a; margin-bottom:0.8rem;"></i>
                                <p style="font-size:0.9rem; color:var(--text-muted); margin-bottom:0.8rem;">คลิปสั้นความรู้สุขภาพจากทีมบุคลากรสาธารณสุขอำเภอเทพา</p>
                                <a href="https://www.tiktok.com" target="_blank" rel="noopener noreferrer" class="btn-news-readmore">
                                    ติดตามบน TikTok <i class="fas fa-external-link-alt"></i>
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ===== CTA SECTION ===== -->
    <section class="cta-section">
        <div class="container">
            <h3><i class="fas fa-headset" style="margin-right:10px; color:#fbbf24;"></i> ต้องการติดต่อสอบถามหรือแจ้งเหตุฉุกเฉิน?</h3>
            <p>เจ้าหน้าที่สำนักงานสาธารณสุขอำเภอเทพา และเครือข่าย รพ.สต. พร้อมดูแลและประสานงานช่วยเหลือประชาชน</p>
            <div class="btn-group">
                <a href="tel:074376296" class="btn btn-primary"><i class="fas fa-phone-alt"></i> โทรศัพท์ (074) 376-296</a>
                <a href="tel:1669" class="btn btn-secondary"><i class="fas fa-truck-medical"></i> เจ็บป่วยฉุกเฉิน โทร. 1669</a>
            </div>
        </div>
    </section>

    <!-- ===== FOOTER ===== -->
    <footer>
        <div class="container">
            <div class="footer-grid">
                <div class="contact-info">
                    <h4><i class="fas fa-hospital-user"></i> สำนักงานสาธารณสุขอำเภอเทพา</h4>
                    <p><i class="fas fa-map-marker-alt"></i> เลขที่ 190 ถ.เกษตรขันต์ อ.เทพา จ.สงขลา 90150</p>
                    <p><i class="fas fa-phone-alt"></i> โทรศัพท์: (074) 376-296</p>
                    <p><i class="fas fa-kit-medical"></i> สายด่วนการแพทย์ฉุกเฉิน: 1669</p>
                    <p><i class="fas fa-clock"></i> เวลาทำการ: จันทร์ - ศุกร์ (08:30 - 16:30 น.)</p>
                </div>
                <div>
                    <h4><i class="fas fa-sitemap"></i> ระบบสารสนเทศหลัก</h4>
                    <a href="#quick-portal"><i class="fas fa-angle-right"></i> ระบบสารบรรณอิเล็กทรอนิกส์</a>
                    <a href="#quick-portal"><i class="fas fa-angle-right"></i> ศูนย์ปฏิบัติการภาวะฉุกเฉิน (EOC)</a>
                    <a href="#quick-portal"><i class="fas fa-angle-right"></i> การประเมินคุณธรรมและความโปร่งใส (ITA)</a>
                    <a href="#quick-portal"><i class="fas fa-angle-right"></i> คลังเอกสารและดาวน์โหลด</a>
                </div>
                <div>
                    <h4><i class="fas fa-users"></i> บริการสำหรับประชาชน</h4>
                    <a href="#services"><i class="fas fa-angle-right"></i> ค้นหาสถานบริการ รพ.สต.</a>
                    <a href="#services"><i class="fas fa-angle-right"></i> ตรวจสอบสิทธิการรักษาพยาบาล</a>
                    <a href="#news"><i class="fas fa-angle-right"></i> ข่าวสารและประกาศ</a>
                    <a href="login.php"><i class="fas fa-angle-right"></i> เข้าสู่ระบบสมาชิก</a>
                </div>
                <div>
                    <h4><i class="fas fa-share-alt"></i> ช่องทางติดต่อออนไลน์</h4>
                    <a href="https://www.facebook.com/profile.php?id=100088729981396" target="_blank" rel="noopener noreferrer"><i class="fab fa-facebook-square"></i> Facebook สสอ.เทพา</a>
                    <a href="#"><i class="fab fa-line"></i> Line Official Account</a>
                    <a href="https://www.youtube.com/@thephadho/featured" target="_blank" rel="noopener noreferrer"><i class="fab fa-youtube"></i> YouTube Channel</a>
                    <a href="#"><i class="fas fa-shield-halved"></i> นโยบายคุ้มครองข้อมูลส่วนบุคคล (PDPA)</a>
                </div>
            </div>
            <div class="footer-bottom">
                &copy; <?php echo date('Y') + 543; ?> สำนักงานสาธารณสุขอำเภอเทพา จังหวัดสงขลา | พัฒนาระบบตามมาตรฐานเว็บไซต์ภาครัฐ
            </div>
        </div>
    </footer>

    <!-- ปุ่มเลื่อนกลับด้านบน -->
    <button class="back-to-top" id="backToTop" aria-label="กลับขึ้นด้านบน">
        <i class="fas fa-arrow-up"></i>
    </button>

    <!-- ============================================================
    JAVASCRIPT
    ============================================================ -->
    <script>
        (function(){
            var canAccess = <?php echo $can_access ? 'true' : 'false'; ?>;
            var isLoggedIn = <?php echo $logged_in ? 'true' : 'false'; ?>;
            var loginSuccess = <?php echo $login_success ? 'true' : 'false'; ?>;
            var visitorAlert = <?php echo $visitor_alert ? 'true' : 'false'; ?>;
            var authFlashError = <?php echo json_encode($auth_flash_error, JSON_UNESCAPED_UNICODE); ?>;
            var userName = <?php echo json_encode($user_name, JSON_UNESCAPED_UNICODE); ?>;
            var protectedLinks = <?php echo json_encode($protected_link_urls, JSON_UNESCAPED_UNICODE); ?>;

            function normalizeHref(href) {
                if (!href || href === '#' || href.startsWith('tel:') || href.startsWith('mailto:') || href.startsWith('javascript:')) return '';
                href = href.trim().replace(/^\.\//, '').replace(/\\/g, '/');
                try {
                    const parsed = new URL(href, window.location.origin);
                    href = parsed.pathname;
                } catch (e) {
                    href = href.split('?')[0];
                }
                return href.replace(/^\//, '').replace(/\/$/, '').toLowerCase();
            }

            function needsLoginForLink(href) {
                const normalized = normalizeHref(href);
                if (!normalized) return false;
                return protectedLinks.some(function(item) {
                    if (!item) return false;
                    return normalized === item || normalized.startsWith(item + '/');
                });
            }

            // แจ้งเตือนเมื่อเข้าสู่ระบบสำเร็จจาก login.php
            if (loginSuccess) {
                window.showSwal({
                    icon: 'success',
                    title: 'เข้าสู่ระบบสำเร็จ',
                    text: 'ยินดีต้อนรับ ' + (userName ? userName : 'เข้าสู่ระบบสำนักงานสาธารณสุขอำเภอเทพา'),
                    timer: 3000,
                    timerProgressBar: true,
                    confirmButtonColor: '#126e51',
                    confirmButtonText: 'ตกลง'
                });
            }

            // ข้อผิดพลาดจากการยืนยันตัวตนที่ส่งมาหน้าเว็บหลัก (เช่น 2FA หมดอายุ/CSRF/callback)
            if (authFlashError) {
                window.showSwal({
                    icon: 'error',
                    title: 'เข้าสู่ระบบไม่สำเร็จ',
                    text: authFlashError,
                    confirmButtonColor: '#126e51',
                    confirmButtonText: 'รับทราบ'
                });
            }

            // แจ้งเตือนกรณีเป็น Visitor (m_web = 0)
            if (visitorAlert) {
                window.showSwal({
                    icon: 'info',
                    title: 'สถานะผู้มาเยือน',
                    text: 'บัญชีของท่านยังไม่ได้เปิดสิทธิ์เข้าใช้งานระบบภายใน กรุณาติดต่อผู้ดูแลระบบ',
                    confirmButtonColor: '#126e51',
                    confirmButtonText: 'รับทราบ'
                });
            }

            // DROPDOWN MENU
            const dropdownTriggers = document.querySelectorAll('.dropdown-trigger');
            dropdownTriggers.forEach(trigger => {
                const menu = trigger.querySelector('.dropdown-menu');
                if (!menu) return;

                const toggleLink = trigger.querySelector('a.dropdown-toggle');
                if (toggleLink) {
                    toggleLink.addEventListener('click', function(e) {
                        e.preventDefault();
                        e.stopPropagation();
                        document.querySelectorAll('.dropdown-menu.show').forEach(m => {
                            if (m !== menu) m.classList.remove('show');
                        });
                        menu.classList.toggle('show');
                    });
                }

                trigger.addEventListener('mouseenter', function() {
                    if (window.innerWidth > 768) {
                        document.querySelectorAll('.dropdown-menu.show').forEach(m => {
                            if (m !== menu) m.classList.remove('show');
                        });
                        menu.classList.add('show');
                    }
                });

                trigger.addEventListener('mouseleave', function() {
                    if (window.innerWidth > 768) {
                        setTimeout(() => {
                            if (!trigger.matches(':hover') && !menu.matches(':hover')) {
                                menu.classList.remove('show');
                            }
                        }, 120);
                    }
                });
            });

            document.addEventListener('click', function(e) {
                if (!e.target.closest('.dropdown-trigger')) {
                    document.querySelectorAll('.dropdown-menu.show').forEach(m => m.classList.remove('show'));
                }
            });

            // ยืนยันการออกจากระบบด้วย SweetAlert2
            const logoutLink = document.querySelector('a.logout-link');
            if (logoutLink) {
                logoutLink.addEventListener('click', function(e) {
                    e.preventDefault();
                    const targetHref = logoutLink.getAttribute('href') || 'main.php?action=logout';
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'question',
                            title: 'ยืนยันการออกจากระบบ?',
                            text: 'คุณต้องการออกจากระบบใช่หรือไม่',
                            showCancelButton: true,
                            confirmButtonColor: '#dc2626',
                            cancelButtonColor: '#64748b',
                            confirmButtonText: 'ออกจากระบบ',
                            cancelButtonText: 'ยกเลิก'
                        }).then(result => {
                            if (result.isConfirmed) {
                                window.location.href = targetHref;
                            }
                        });
                    } else if (window.confirm('คุณต้องการออกจากระบบใช่หรือไม่?')) {
                        window.location.href = targetHref;
                    }
                });
            }

            // นาฬิกานับถอยหลังเซสชัน 24 นาที (สอดคล้องกับ lifetime 1440 วินาทีของ login.php)
            const sessionTimerEl = document.getElementById('sessionTimer');
            if (sessionTimerEl) {
                let remaining = 24 * 60;
                const logoutUrl = logoutLink ? logoutLink.getAttribute('href') : 'main.php?action=logout';

                function formatTime(sec) {
                    const m = Math.floor(sec / 60);
                    const s = sec % 60;
                    return (m < 10 ? '0' + m : m) + ':' + (s < 10 ? '0' + s : s);
                }

                const sessionInterval = setInterval(function() {
                    remaining--;
                    if (remaining <= 0) {
                        clearInterval(sessionInterval);
                        sessionTimerEl.textContent = '00:00';
                        window.showSwal({
                            icon: 'info',
                            title: 'เซสชันหมดอายุ',
                            text: 'ระบบได้ออกจากระบบอัตโนมัติเพื่อความปลอดภัย',
                            confirmButtonColor: '#126e51',
                            confirmButtonText: 'ตกลง'
                        }).then(() => {
                            window.location.href = logoutUrl;
                        });
                        return;
                    }
                    sessionTimerEl.textContent = formatTime(remaining);
                }, 1000);

                sessionTimerEl.textContent = formatTime(remaining);
            }

            // HERO SLIDESHOW
            const slides = document.querySelectorAll('.slide');
            const dots = document.querySelectorAll('.dot');
            const prevBtn = document.getElementById('prevSlide');
            const nextBtn = document.getElementById('nextSlide');
            let currentIndex = 0, slideInterval, isPaused = false;

            function goToSlide(index) {
                if (!slides.length) return;
                slides.forEach(s => s.classList.remove('active'));
                dots.forEach(d => d.classList.remove('active'));
                if (index < 0) index = slides.length - 1;
                if (index >= slides.length) index = 0;
                currentIndex = index;
                slides[currentIndex].classList.add('active');
                if (dots[currentIndex]) dots[currentIndex].classList.add('active');
            }

            function nextSlide() { goToSlide(currentIndex + 1); }
            function prevSlide() { goToSlide(currentIndex - 1); }

            function startAutoPlay() {
                if (isPaused || slides.length <= 1) return;
                stopAutoPlay();
                slideInterval = setInterval(nextSlide, 5000);
            }
            function stopAutoPlay() {
                if (slideInterval) { clearInterval(slideInterval); slideInterval = null; }
            }
            function pauseAutoPlay() { isPaused = true; stopAutoPlay(); }
            function resumeAutoPlay() { isPaused = false; startAutoPlay(); }

            if (nextBtn) nextBtn.addEventListener('click', function() { nextSlide(); resumeAutoPlay(); });
            if (prevBtn) prevBtn.addEventListener('click', function() { prevSlide(); resumeAutoPlay(); });
            dots.forEach(dot => {
                dot.addEventListener('click', function() {
                    goToSlide(parseInt(this.getAttribute('data-index'), 10));
                    resumeAutoPlay();
                });
            });

            const slider = document.getElementById('heroSlider');
            if (slider) {
                slider.addEventListener('mouseenter', pauseAutoPlay);
                slider.addEventListener('mouseleave', resumeAutoPlay);
                startAutoPlay();
            }

            // MOBILE MENU
            const menuToggle = document.getElementById('menuToggle');
            const navMenu = document.getElementById('navMenu');
            if (menuToggle && navMenu) {
                menuToggle.addEventListener('click', function() {
                    navMenu.classList.toggle('open');
                    const icon = this.querySelector('i');
                    if (icon) {
                        icon.className = navMenu.classList.contains('open') ? 'fas fa-times' : 'fas fa-bars';
                    }
                });
            }

            // SMOOTH SCROLL
            document.querySelectorAll('a[href^="#"]').forEach(anchor => {
                anchor.addEventListener('click', function(e) {
                    const targetId = this.getAttribute('href');
                    if (!targetId || targetId === '#') return;
                    const targetElement = document.querySelector(targetId);
                    if (targetElement) {
                        e.preventDefault();
                        targetElement.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }
                });
            });

            // BACK TO TOP BUTTON
            const backToTopBtn = document.getElementById('backToTop');
            if (backToTopBtn) {
                window.addEventListener('scroll', function() {
                    if (window.scrollY > 400) {
                        backToTopBtn.classList.add('visible');
                    } else {
                        backToTopBtn.classList.remove('visible');
                    }
                });
                backToTopBtn.addEventListener('click', function() {
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                });
            }

            // ตรวจสอบลิงก์ที่ต้องยืนยันตัวตนก่อนเข้าใช้งาน
            document.addEventListener('click', function(e) {
                const link = e.target.closest('a');
                if (!link) return;

                const href = link.getAttribute('href');
                if (!href || href === '#' || href.startsWith('#')) return;
                if (href.includes('logout.php') || href.includes('login.php')) return;
                if (link.classList.contains('dropdown-toggle')) return;

                if (!isLoggedIn && needsLoginForLink(href)) {
                    e.preventDefault();
                    e.stopPropagation();
                    window.showSwal({
                        icon: 'warning',
                        title: 'กรุณาเข้าสู่ระบบ',
                        text: 'ระบบงานนี้สำหรับสมาชิกที่ยืนยันตัวตนแล้วเท่านั้น',
                        showCancelButton: true,
                        confirmButtonColor: '#126e51',
                        cancelButtonColor: '#64748b',
                        confirmButtonText: 'ไปหน้าเข้าสู่ระบบ',
                        cancelButtonText: 'ยกเลิก'
                    }).then(function(result) {
                        if (result && result.isConfirmed) {
                            window.location.href = 'login.php?return=' + encodeURIComponent(href);
                        }
                    });
                }
            }, true);
        })();
    </script>

    <!-- 2FA Setup Prompt -->
    <?php if (!empty($_SESSION['show_2fa_prompt'])): ?>
    <script>
    (function() {
        var show2FAPrompt = function() {
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    icon: 'info',
                    title: 'เสริมความปลอดภัยบัญชีของคุณ',
                    text: 'กรุณาตั้งค่ายืนยันตัวตน 2 ขั้นตอน (Google Authenticator) เพื่อความปลอดภัยสูงสุด',
                    confirmButtonColor: '#126e51',
                    confirmButtonText: 'ตั้งค่า 2FA ตอนนี้'
                }).then(function(result) {
                    if (result.isConfirmed) {
                        window.location.href = 'setup_2fa.php';
                    }
                });
            } else {
                setTimeout(show2FAPrompt, 200);
            }
        };
        setTimeout(show2FAPrompt, 150);
    })();
    </script>
    <?php unset($_SESSION['show_2fa_prompt']); endif; ?>
</body>
</html>