<?php
// ตั้งค่า session cookie ให้ตรงกับ login.php (อายุ 7200 วินาที, HttpOnly, SameSite=Lax, Secure เมื่อเป็น HTTPS)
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

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: ../../login.php?return=' . urlencode($_SERVER['REQUEST_URI'] ?? 'main_admin.php'));
    exit;
}
$allowed_roles = ['admin', 'administrator'];
if (!isset($_SESSION['user_role']) || !in_array($_SESSION['user_role'], $allowed_roles, true)) {
    header('Location: ../../index.php');
    exit;
}

require_once '../../config/config.php';
require_once '../../config/db.php';
$pdo = getDBConnection();

// CSRF token (สำหรับฟอร์มตั้งค่าเว็บไซต์)
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Flash message แบบ Post/Redirect/Get (แสดงครั้งเดียวหลังบันทึก/ผิดพลาด)
$message = '';
$message_type = '';
if (!empty($_SESSION['flash_success'])) {
    $message = (string)$_SESSION['flash_success'];
    $message_type = 'success';
    unset($_SESSION['flash_success']);
} elseif (!empty($_SESSION['flash_error'])) {
    $message = (string)$_SESSION['flash_error'];
    $message_type = 'error';
    unset($_SESSION['flash_error']);
}

// ============================================================
// ค่าตั้งค่าเว็บไซต์ (บันทึกถาวรในตาราง settings กลุ่ม 'site')
// ============================================================
$siteSettingsDefaults = [
    'site_name'        => 'สำนักงานสาธารณสุขอำเภอเทพา',
    'site_description' => '',
    'site_logo'        => 'img/logo.jpg',
    'contact_email'    => 'admin@thephadho.moph.go.th',
    'contact_phone'    => '(074) 376-296',
    'address'          => 'เลขที่ 190 ถ.เกษตรขันต์ อ.เทพา จ.สงขลา 90150',
    'footer_text'      => '© 2568 สำนักงานสาธารณสุขอำเภอเทพา | ออกแบบและพัฒนาเพื่อชุมชนสุขภาพดี',
];
$siteSettings = $siteSettingsDefaults;
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        setting_key VARCHAR(100) NOT NULL UNIQUE,
        setting_value TEXT,
        setting_group VARCHAR(50) DEFAULT 'general',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_setting_key (setting_key),
        INDEX idx_setting_group (setting_group)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM settings WHERE setting_group = 'site'");
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
        if (array_key_exists($k, $siteSettings)) {
            $siteSettings[$k] = (string)$v;
        }
    }
} catch (PDOException $e) {
    error_log('Load site settings error: ' . $e->getMessage());
}

// ============================================================
// ดึงข้อมูลสถิติภาพ
// ============================================================
$totalImages = 0;
$activeImages = 0;
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM web_images");
    $totalImages = $stmt->fetchColumn();
    $stmt = $pdo->query("SELECT COUNT(*) FROM web_images WHERE status = 'active'");
    $activeImages = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalImages = 0;
    $activeImages = 0;
}

// ============================================================
// บันทึกการตั้งค่าเว็บไซต์ (CSRF + ตรวจข้อมูล + บันทึกลง DB + PRG)
// ============================================================
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['save_settings'])) {
    $csrfPost = $_POST['csrf_token'] ?? '';
    if (!is_string($csrfPost) || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), $csrfPost)) {
        $_SESSION['flash_error'] = 'คำขอไม่ถูกต้องหรือหมดอายุ กรุณาโหลดหน้านี้ใหม่อีกครั้ง';
        header('Location: main_admin.php#settings');
        exit;
    }

    $siteSettings['site_name']        = mb_substr(trim((string)($_POST['site_name'] ?? '')), 0, 150, 'UTF-8');
    $siteSettings['site_description'] = mb_substr(trim((string)($_POST['site_description'] ?? '')), 0, 160, 'UTF-8');
    $siteSettings['site_logo']        = mb_substr(trim((string)($_POST['site_logo'] ?? '')), 0, 500, 'UTF-8');
    $siteSettings['contact_email']    = mb_substr(trim((string)($_POST['contact_email'] ?? '')), 0, 190, 'UTF-8');
    $siteSettings['contact_phone']    = mb_substr(trim((string)($_POST['contact_phone'] ?? '')), 0, 80, 'UTF-8');
    $siteSettings['address']          = mb_substr(trim((string)($_POST['address'] ?? '')), 0, 2000, 'UTF-8');
    $siteSettings['footer_text']      = mb_substr(trim((string)($_POST['footer_text'] ?? '')), 0, 500, 'UTF-8');

    $validateError = '';
    if ($siteSettings['site_name'] === '') {
        $validateError = 'กรุณากรอกชื่อเว็บไซต์';
    } elseif ($siteSettings['contact_email'] !== '' && !filter_var($siteSettings['contact_email'], FILTER_VALIDATE_EMAIL)) {
        $validateError = 'รูปแบบอีเมลติดต่อไม่ถูกต้อง';
    }

    if ($validateError !== '') {
        $_SESSION['flash_error'] = $validateError;
        header('Location: main_admin.php#settings');
        exit;
    }

    try {
        $upsert = $pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value, setting_group)
             VALUES (:k, :v, 'site')
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), setting_group = VALUES(setting_group), updated_at = NOW()"
        );
        foreach ($siteSettings as $k => $v) {
            $upsert->execute(['k' => $k, 'v' => $v]);
        }
        // อัปเดต session ให้ตรงกับค่าที่บันทึก (เผื่อจุดอื่นในหน้านี้อ่านต่อ)
        foreach ($siteSettings as $k => $v) {
            $_SESSION[$k] = $v;
        }
        $_SESSION['flash_success'] = 'บันทึกการตั้งค่าเรียบร้อยแล้ว';
    } catch (PDOException $e) {
        error_log('Save site settings error: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'บันทึกการตั้งค่าไม่สำเร็จ กรุณาลองใหม่อีกครั้ง';
    }

    // หมุน CSRF token ทุกครั้งหลังบันทึก และ redirect กันส่งซ้ำเมื่อรีเฟรช (PRG)
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    header('Location: main_admin.php#settings');
    exit;
}

// ============================================================
// ดึงข้อมูลสถิติ
// ============================================================
try {
    // ข่าว
    $row = $pdo->query("SELECT COUNT(*) AS total, SUM(status = 'published') AS published FROM web_news")->fetch(PDO::FETCH_ASSOC);
    $totalNews = (int)($row['total'] ?? 0);
    $publishedNews = (int)($row['published'] ?? 0);
    
    // กิจกรรม
    $row = $pdo->query("SELECT COUNT(*) AS total, SUM(status = 'published') AS published FROM web_events")->fetch(PDO::FETCH_ASSOC);
    $totalEvents = (int)($row['total'] ?? 0);
    $publishedEvents = (int)($row['published'] ?? 0);
    
    // เอกสาร
    $totalDocuments = 0;
    $publishedDocuments = 0;
    try {
        $row = $pdo->query("SELECT COUNT(*) AS total, SUM(status = 'published') AS published FROM web_documents")->fetch(PDO::FETCH_ASSOC);
        $totalDocuments = (int)($row['total'] ?? 0);
        $publishedDocuments = (int)($row['published'] ?? 0);
    } catch (PDOException $e) {
        // ตาราง web_documents อาจยังไม่มี
    }
    
    // ข่าวล่าสุด 5 รายการ
    $stmt = $pdo->query("
        SELECT n.id, n.title, n.status, n.created_at, n.views, c.name as category_name,
               (SELECT COUNT(*) FROM web_news_attachments WHERE news_id = n.id) as file_count
        FROM web_news n
        LEFT JOIN web_news_category c ON n.category_id = c.id
        ORDER BY n.created_at DESC LIMIT 5
    ");
    $latestNews = $stmt->fetchAll();
    
    // กิจกรรมล่าสุด 5 รายการ
    $stmt = $pdo->query("
        SELECT e.id, e.title, e.status, e.event_date, e.event_location, e.created_at, e.views, c.name as category_name
        FROM web_events e
        LEFT JOIN web_event_category c ON e.category_id = c.id
        ORDER BY e.created_at DESC LIMIT 5
    ");
    $latestEvents = $stmt->fetchAll();
    
    // สถิติตามหมวดหมู่ข่าว
    $stmt = $pdo->query("
        SELECT c.name, COUNT(n.id) as total
        FROM web_news_category c
        LEFT JOIN web_news n ON c.id = n.category_id
        GROUP BY c.id
        ORDER BY total DESC
    ");
    $categoryStats = $stmt->fetchAll();
    
} catch (PDOException $e) {
    error_log('Dashboard stats error: ' . $e->getMessage());
    $totalNews = 0;
    $publishedNews = 0;
    $totalEvents = 0;
    $publishedEvents = 0;
    $totalDocuments = 0;
    $publishedDocuments = 0;
    $latestNews = [];
    $latestEvents = [];
    $categoryStats = [];
}

// ผู้ใช้ (นับจากฐานข้อมูลจริง แทนค่าตายตัวเดิม)
$totalUsers = 0;
try {
    $totalUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
} catch (PDOException $e) {
    error_log('Count users error: ' . $e->getMessage());
    $totalUsers = 0;
}

// พื้นที่จัดเก็บ (upload folders) — แคชใน session 10 นาที ไม่สแกนโฟลเดอร์ทุกครั้งที่เปิดหน้า
$totalStorage = 0;
if (isset($_SESSION['admin_storage_cache'], $_SESSION['admin_storage_cache_at'])
    && is_int($_SESSION['admin_storage_cache'])
    && (time() - (int)$_SESSION['admin_storage_cache_at']) < 600) {
    $totalStorage = (int)$_SESSION['admin_storage_cache'];
} else {
    $uploadDirs = ['uploads/documents/', 'img/events/', 'img/news/', 'uploads/images/'];
    foreach ($uploadDirs as $dir) {
        $fullDir = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $dir;
        if (is_dir($fullDir)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fullDir, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $totalStorage += $file->getSize();
            }
        }
    }
    $_SESSION['admin_storage_cache'] = (int)$totalStorage;
    $_SESSION['admin_storage_cache_at'] = time();
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>แดชบอร์ด - สำนักงานสาธารณสุขอำเภอเทพา</title>
    <base href="<?php echo htmlspecialchars((string)BASE_HREF, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        /* ===== CSS (โทนแดง) ===== */
        * { margin:0; padding:0; box-sizing:border-box; }
        body { font-family: 'Kanit', sans-serif; background: #f5f7fb; color: #1a1a2e; min-height:100vh; }
        :root {
            --gradient-primary: linear-gradient(135deg, #7f0000 0%, #d32f2f 50%, #ff6f60 100%);
            --gradient-blue: linear-gradient(135deg, #1565c0 0%, #1976d2 50%, #1e88e5 100%);
            --gradient-orange: linear-gradient(135deg, #e65100 0%, #f57c00 50%, #ff9800 100%);
            --gradient-purple: linear-gradient(135deg, #6a1b9a 0%, #7b1fa2 50%, #9c27b0 100%);
            --gradient-red: linear-gradient(135deg, #c62828 0%, #e53935 50%, #ef5350 100%);
            --gradient-gold: linear-gradient(135deg, #b8860b 0%, #d4a017 50%, #f6c445 100%);
            --shadow-card: 0 2px 10px rgba(0,0,0,0.05);
            --radius-lg: 20px;
            --radius-md: 14px;
            --radius-sm: 10px;
            --transition: background-color .15s ease, border-color .15s ease, color .15s ease;
        }
        a { text-decoration:none; }
        ::-webkit-scrollbar { width:8px; }
        ::-webkit-scrollbar-track { background:#f1f1f1; border-radius:10px; }
        ::-webkit-scrollbar-thumb { background:linear-gradient(180deg,#7f0000,#d32f2f); border-radius:10px; }

        .hamburger {
            display: none;
            background: none;
            border: none;
            font-size: 1.8rem;
            color: #1a1a2e;
            cursor: pointer;
            padding: 8px;
            transition: var(--transition);
            position: fixed;
            top: 16px;
            left: 16px;
            z-index: 1001;
            background: white;
            border-radius: var(--radius-sm);
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
            width: 48px;
            height: 48px;
            display: none;
            align-items: center;
            justify-content: center;
        }
        .hamburger:hover { background: #f0f0f0; }
        .hamburger.open { left: 296px; }

        .sidebar-overlay {
            display: none;
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.5);
            z-index: 999;
        }
        .sidebar-overlay.show { display: block; }

        .admin-wrapper { display:flex; min-height:100vh; }
        .sidebar { width: 280px; background: linear-gradient(180deg, #4a0404 0%, #8b0000 100%); color: rgba(255,255,255,0.85); padding: 0 0 20px 0; position: fixed; top:0; left:0; bottom:0; overflow-y:auto; transition: var(--transition); z-index:1000; box-shadow: 4px 0 30px rgba(0,0,0,0.15); }
        .sidebar-brand { padding: 28px 24px 24px; border-bottom: 1px solid rgba(255,255,255,0.06); display: flex; align-items: center; gap: 16px; }
        .sidebar-brand .brand-icon { width: 52px; height: 52px; background: var(--gradient-primary); border-radius: var(--radius-md); display: flex; align-items: center; justify-content: center; font-size: 1.8rem; color: white; position: relative; }
        .sidebar-brand .brand-text { font-weight: 700; font-size: 1.1rem; line-height: 1.3; color: white; }
        .sidebar-brand .brand-text small { display: block; font-weight: 300; font-size: 0.7rem; color: rgba(255,255,255,0.5); letter-spacing: 1px; }
        .sidebar-menu { list-style: none; padding: 16px 12px; }
        .sidebar-menu .menu-label { font-size: 0.65rem; text-transform: uppercase; letter-spacing: 1.5px; color: rgba(255,255,255,0.25); padding: 12px 12px 8px; font-weight: 600; }
        .sidebar-menu li { margin: 2px 0; }
        .sidebar-menu li a { display: flex; align-items: center; gap: 14px; padding: 12px 18px; color: rgba(255,255,255,0.6); transition: var(--transition); border-radius: var(--radius-sm); font-weight: 400; font-size: 0.92rem; }
        .sidebar-menu li a i { width: 22px; text-align: center; font-size: 1.1rem; color: rgba(255,255,255,0.35); transition: var(--transition); }
        .sidebar-menu li a:hover { background: rgba(211,47,47,0.2); color: white; }
        .sidebar-menu li a:hover i { color: #f6c445; }
        .sidebar-menu li a.active { background: rgba(211,47,47,0.25); color: white; box-shadow: inset 4px 0 0 #f6c445; }
        .sidebar-menu li a.active i { color: #f6c445; }
        .sidebar-menu li a .badge-menu { margin-left: auto; background: var(--gradient-primary); color: white; font-size: 0.65rem; padding: 2px 10px; border-radius: 30px; font-weight: 600; }
        .sidebar-footer { position: absolute; bottom: 20px; width: 100%; padding: 0 20px; border-top: 1px solid rgba(255,255,255,0.06); padding-top: 16px; }
        .sidebar-footer a { color: rgba(255,255,255,0.4); display: flex; align-items: center; gap: 12px; padding: 10px 16px; border-radius: var(--radius-sm); transition: var(--transition); font-size: 0.9rem; }
        .sidebar-footer a:hover { background: rgba(211,47,47,0.2); color: white; }
        .sidebar-footer a i { width: 20px; }

        /* ===== GOLD MENU ITEM (จัดการภาพ) — เด่นแยกจากโทนแดงหลัก ===== */
        .sidebar-menu li a.menu-red {
            color: #f6c445;
            position: relative;
            overflow: hidden;
        }
        .sidebar-menu li a.menu-red i {
            color: #f6c445;
        }
        .sidebar-menu li a.menu-red::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: linear-gradient(135deg, rgba(246, 196, 69, 0.10) 0%, rgba(212, 160, 23, 0.06) 100%);
            border-radius: var(--radius-sm);
            opacity: 0;
            transition: var(--transition);
        }
        .sidebar-menu li a.menu-red:hover::before {
            opacity: 1;
        }
        .sidebar-menu li a.menu-red:hover {
            color: #ffd873;
            background: rgba(246, 196, 69, 0.12);
        }
        .sidebar-menu li a.menu-red:hover i {
            color: #ffd873;
        }
        .sidebar-menu li a.menu-red .badge-red {
            margin-left: auto;
            background: var(--gradient-gold);
            color: #4a2e00;
            font-size: 0.65rem;
            padding: 2px 10px;
            border-radius: 30px;
            font-weight: 600;
        }

        /* ===== STATS CARD ภาพ (โทนทอง เพื่อความโดดเด่น) ===== */
        .stat-card.red::before { background: var(--gradient-gold); }
        .stat-card.red .stat-icon { background: #fff8e1; color: #b8860b; }

        .main-content { margin-left: 280px; flex:1; padding: 28px 32px 40px; transition: var(--transition); }
        .topbar { display: flex; justify-content: space-between; align-items: center; background: white; padding: 16px 28px; border-radius: var(--radius-md); box-shadow: 0 2px 12px rgba(0,0,0,0.04); margin-bottom: 28px; border: 1px solid rgba(0,0,0,0.02); }
        .topbar .page-title { display: flex; align-items: center; gap: 12px; }
        .topbar .page-title h2 { font-size: 1.4rem; font-weight: 700; background: var(--gradient-primary); -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text; }
        .topbar .page-title i { font-size: 1.1rem; color: white; width: 38px; height: 38px; border-radius: 50%; background: var(--gradient-primary); display: flex; align-items: center; justify-content: center; box-shadow: 0 4px 14px rgba(211,47,47,0.35); }
        .topbar .user-info { display: flex; align-items: center; gap: 14px; }
        .topbar .user-info .user-name { font-weight: 500; color: #1a1a2e; }
        .topbar .user-info .avatar { width: 42px; height: 42px; border-radius: 50%; background: var(--gradient-primary); color: white; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 1.1rem; box-shadow: 0 4px 15px rgba(127,0,0,0.3); cursor: pointer; flex-shrink: 0; }

        .breadcrumb { font-size: 0.85rem; color: #888; margin-bottom: 24px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .breadcrumb a { color: #d32f2f; font-weight: 500; transition: var(--transition); }
        .breadcrumb a:hover { opacity: 0.7; }
        .breadcrumb span { color: #aaa; }

        .card { background: white; border-radius: var(--radius-lg); box-shadow: var(--shadow-card); padding: 28px 30px; margin-bottom: 28px; border: 1px solid rgba(0,0,0,0.02); transition: var(--transition); }
        .card:hover {}
        .card-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #f0f2f5; padding-bottom: 16px; margin-bottom: 22px; flex-wrap: wrap; gap: 12px; }
        .card-header h3 { font-size: 1.1rem; font-weight: 600; color: #1a1a2e; display: flex; align-items: center; gap: 10px; }
        .card-header h3 i { font-size: 0.85rem; color: white; width: 30px; height: 30px; border-radius: 9px; background: var(--gradient-primary); display: flex; align-items: center; justify-content: center; box-shadow: 0 3px 10px rgba(211,47,47,0.3); }

        /* ===== STATS GRID ===== */
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 20px; margin-bottom: 28px; }
        .stat-card { background: white; padding: 24px 28px; border-radius: var(--radius-md); box-shadow: var(--shadow-card); border: 1px solid rgba(0,0,0,0.02); transition: var(--transition); position: relative; overflow: hidden; cursor: pointer; }
        .stat-card::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; }
        .stat-card.green::before { background: var(--gradient-primary); }
        .stat-card.blue::before { background: var(--gradient-blue); }
        .stat-card.orange::before { background: var(--gradient-orange); }
        .stat-card.purple::before { background: var(--gradient-purple); }
        .stat-card.red::before { background: var(--gradient-gold); }
        .stat-card:hover { filter: brightness(1.01); }
        .stat-card .stat-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8px; }
        .stat-card .stat-icon { 
            width: 52px; height: 52px; 
            border-radius: 50%; 
            display: flex; align-items: center; justify-content: center; 
            font-size: 1.4rem;
            transition: var(--transition);
            box-shadow: 0 4px 14px rgba(0,0,0,0.08);
        }
        .stat-card:hover .stat-icon { transform: scale(1.1) rotate(-4deg); }
        .stat-card.green .stat-icon { background: linear-gradient(135deg, #e8f5e9, #c8e6c9); color: #2e7d32; }
        .stat-card.blue .stat-icon { background: linear-gradient(135deg, #e3f2fd, #bbdefb); color: #1565c0; }
        .stat-card.orange .stat-icon { background: linear-gradient(135deg, #fff3e0, #ffe0b2); color: #e65100; }
        .stat-card.purple .stat-icon { background: linear-gradient(135deg, #f3e5f5, #e1bee7); color: #6a1b9a; }
        .stat-card.red .stat-icon { background: linear-gradient(135deg, #fff8e1, #ffecb3); color: #b8860b; }
        .stat-card .stat-number { font-size: 2.2rem; font-weight: 800; color: #1a1a2e; line-height: 1; }
        .stat-card .stat-label { color: #777; font-size: 0.85rem; font-weight: 400; margin-top: 4px; }
        .stat-card .stat-sub { font-size: 0.75rem; color: #aaa; margin-top: 2px; }

        /* ===== TWO COLUMN LAYOUT ===== */
        .dashboard-grid { display: grid; grid-template-columns: 2fr 1fr; gap: 24px; margin-bottom: 28px; }
        .dashboard-grid .card { margin-bottom: 0; }

        /* ===== TABLE ===== */
        .table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 0 -10px; padding: 0 10px; }
        table { width: 100%; border-collapse: collapse; font-size: 0.85rem; min-width: 600px; }
        table th { background: #f8f9fc; text-align: left; padding: 10px 14px; border-bottom: 2px solid #eef0f4; font-weight: 600; color: #444; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.5px; white-space: nowrap; }
        table td { padding: 10px 14px; border-bottom: 1px solid #f0f2f5; vertical-align: middle; }
        table tr:hover td { background: #fafbfd; }

        .status-badge { display: inline-block; padding: 3px 12px; border-radius: 30px; font-size: 0.7rem; font-weight: 600; white-space: nowrap; }
        .status-published { background: #e8f5e9; color: #2e7d32; }
        .status-draft { background: #fff3e0; color: #e65100; }

        .btn-sm { padding: 4px 12px; border: none; border-radius: var(--radius-sm); font-weight: 600; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-size: 0.75rem; display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; background: #eef0f4; color: #444; }
        .btn-sm:hover { background: #dde1e7; }

        /* ===== FORM ===== */
        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; font-weight: 600; margin-bottom: 6px; color: #333; font-size: 0.9rem; }
        .form-group input, .form-group textarea { width: 100%; padding: 12px 16px; border: 2px solid #eef0f4; border-radius: var(--radius-sm); font-family: 'Kanit', sans-serif; font-size: 0.95rem; transition: var(--transition); background: #fafbfd; color: #1a1a2e; }
        .form-group input:focus, .form-group textarea:focus { border-color: #d32f2f; outline: none; box-shadow: 0 0 0 4px rgba(211,47,47,0.10); background: white; }
        .form-group textarea { resize: vertical; min-height: 80px; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }

        .btn { padding: 10px 30px; border: none; border-radius: var(--radius-sm); font-weight: 600; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-size: 0.9rem; display: inline-flex; align-items: center; gap: 8px; }
        .btn-primary { background: var(--gradient-primary); color: white; box-shadow: 0 4px 20px rgba(127,0,0,0.25); }
        .btn-primary:hover { filter: brightness(1.05); }
        .btn-primary:disabled { opacity: .7; cursor: progress; }
        .btn-secondary { background: #eef0f4; color: #444; }
        .btn-secondary:hover { background: #e2e5ea; }

        .alert { padding: 16px 22px; border-radius: var(--radius-sm); margin-bottom: 22px; font-weight: 500; display: flex; align-items: center; gap: 12px; border-left: 4px solid; }
        .alert-success { background: #e8f5e9; color: #2e7d32; border-left-color: #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; border-left-color: #c62828; }
        .alert i { font-size: 1.2rem; }

        .category-stats-list { list-style: none; padding: 0; }
        .category-stats-list li { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid #f0f2f5; }
        .category-stats-list li:last-child { border-bottom: none; }
        .category-stats-list .cat-name { font-weight: 500; display: flex; align-items: center; gap: 8px; }
        .category-stats-list .cat-name i { color: #d32f2f; width: 20px; }
        .category-stats-list .cat-count { background: var(--gradient-primary); color: white; padding: 2px 16px; border-radius: 30px; font-size: 0.8rem; font-weight: 600; }

        .sys-info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 24px; }
        .sys-info-grid .info-item { padding: 10px 0; border-bottom: 1px solid #f5f6f8; display: flex; justify-content: space-between; }
        .sys-info-grid .info-item strong { color: #555; }
        .sys-info-grid .info-item span { color: #1a1a2e; font-weight: 500; }

        .text-muted { color: #999; font-size: 0.85rem; }
        .text-center { text-align: center; }

        /* ===== QUICK ACTIONS ===== */
        .quick-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .quick-action-btn {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 14px 16px;
            border-radius: var(--radius-sm);
            background: #f8f9fc;
            border: 1px solid #eef0f4;
            transition: var(--transition);
            font-family: 'Kanit', sans-serif;
            font-weight: 500;
            font-size: 0.85rem;
            color: #1a1a2e;
            cursor: pointer;
            text-decoration: none;
        }
        .quick-action-btn:hover {
            background: white;
            border-color: #d32f2f;
        }
        .quick-action-btn i { font-size: 1.05rem; width: 34px; height: 34px; border-radius: 50%; display: flex; align-items: center; justify-content: center; transition: var(--transition); flex-shrink: 0; }
        .quick-action-btn:hover i {}
        .quick-action-btn.green i { background: #e8f5e9; color: #2e7d32; }
        .quick-action-btn.blue i { background: #e3f2fd; color: #1565c0; }
        .quick-action-btn.orange i { background: #fff3e0; color: #e65100; }
        .quick-action-btn.purple i { background: #f3e5f5; color: #6a1b9a; }
        .quick-action-btn.red i { background: #fff8e1; color: #b8860b; }

        /* ===== RESPONSIVE ===== */
        @media (max-width: 1200px) {
            .dashboard-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 992px) {
            .hamburger { display: flex !important; }
            .sidebar { transform: translateX(-100%); }
            .sidebar.open { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 20px; padding-top: 80px; }
            .topbar { padding: 14px 20px; flex-wrap: wrap; gap: 8px; }
            .topbar .page-title h2 { font-size: 1.2rem; }
            .topbar .user-info .user-name { font-size: 0.9rem; }
            .topbar .user-info .avatar { width: 36px; height: 36px; font-size: 0.9rem; }
            .card { padding: 20px 18px; border-radius: var(--radius-md); }
            .card-header h3 { font-size: 1rem; }
            .breadcrumb { font-size: 0.8rem; }
            .stats-grid { grid-template-columns: 1fr 1fr; }
            .form-row { grid-template-columns: 1fr; }
            .sys-info-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 768px) {
            .hamburger { width: 44px; height: 44px; font-size: 1.5rem; top: 12px; left: 12px; }
            .hamburger.open { left: 296px; }
            .main-content { padding: 16px; padding-top: 72px; }
            .topbar { padding: 12px 16px; border-radius: var(--radius-sm); }
            .topbar .page-title h2 { font-size: 1rem; }
            .topbar .page-title i { font-size: 1.2rem; }
            .topbar .user-info .user-name { font-size: 0.8rem; }
            .topbar .user-info .avatar { width: 32px; height: 32px; font-size: 0.8rem; }
            .card { padding: 16px 14px; border-radius: var(--radius-sm); margin-bottom: 16px; }
            .card-header { padding-bottom: 10px; margin-bottom: 12px; }
            .card-header h3 { font-size: 0.9rem; }
            .breadcrumb { font-size: 0.75rem; }
            .stats-grid { grid-template-columns: 1fr 1fr; gap: 12px; }
            .stat-card { padding: 16px 20px; }
            .stat-card .stat-number { font-size: 1.6rem; }
            table { font-size: 0.75rem; min-width: 500px; }
            table th, table td { padding: 6px 10px; }
            .btn { padding: 8px 20px; font-size: 0.85rem; }
            .quick-actions { grid-template-columns: 1fr; }
        }
        @media (max-width: 480px) {
            .hamburger { width: 40px; height: 40px; font-size: 1.3rem; top: 10px; left: 10px; }
            .hamburger.open { left: 296px; }
            .main-content { padding: 12px; padding-top: 64px; }
            .topbar { padding: 10px 12px; border-radius: var(--radius-sm); margin-bottom: 12px; }
            .topbar .page-title h2 { font-size: 0.9rem; }
            .topbar .page-title i { font-size: 1rem; }
            .topbar .user-info .user-name { font-size: 0.7rem; max-width: 80px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .topbar .user-info .avatar { width: 28px; height: 28px; font-size: 0.7rem; }
            .card { padding: 12px 10px; border-radius: var(--radius-sm); margin-bottom: 12px; }
            .card-header { padding-bottom: 8px; margin-bottom: 10px; }
            .card-header h3 { font-size: 0.85rem; }
            .breadcrumb { font-size: 0.7rem; }
            .stats-grid { grid-template-columns: 1fr; }
            table { font-size: 0.7rem; min-width: 420px; }
            table th, table td { padding: 5px 8px; }
            .btn { padding: 6px 16px; font-size: 0.8rem; width: 100%; justify-content: center; }
            .alert { padding: 10px 14px; font-size: 0.8rem; }
        }
        .sidebar::-webkit-scrollbar { width: 4px; }
        .sidebar::-webkit-scrollbar-track { background: transparent; }
        .sidebar::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.2); border-radius: 10px; }
    </style>
<link rel="stylesheet" href="<?php echo BASE_PATH; ?>/assets/css/admin-lte.css?v=1">
</head>
<body>
    <button class="hamburger" id="hamburgerBtn" aria-label="เปิดเมนู">
        <i class="fas fa-bars"></i>
    </button>
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <div class="admin-wrapper">
        <!-- ===== SIDEBAR ===== -->
        <aside class="sidebar" id="sidebar">
            <div class="sidebar-brand">
                <div class="brand-icon"><i class="fas fa-heartbeat"></i></div>
                <div class="brand-text">
                    สสอ.เทพา
                    <small>ADMIN PANEL</small>
                </div>
            </div>
            <ul class="sidebar-menu">
                <li class="menu-label"><i class="fas fa-th-large"></i> หลัก</li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/main_admin.php" class="active"><i class="fas fa-tachometer-alt"></i> แดชบอร์ด</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/main.php" target="_blank" rel="noopener noreferrer"><i class="fas fa-home"></i> หน้าเว็บหลัก</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/main_admin.php#settings"><i class="fas fa-cog"></i> ตั้งค่าเว็บไซต์</a></li>
                
                <li class="menu-label"><i class="fas fa-content"></i> เนื้อหา</li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_news.php"><i class="fas fa-newspaper"></i> จัดการข่าว <span class="badge-menu"><?php echo $totalNews; ?></span></a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php"><i class="fas fa-calendar-alt"></i> จัดการกิจกรรม <span class="badge-menu"><?php echo $totalEvents; ?></span></a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php"><i class="fas fa-file-alt"></i> จัดการเอกสาร <span class="badge-menu"><?php echo $totalDocuments; ?></span></a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_link.php"><i class="fas fa-link"></i> จัดการลิงก์</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_ita.php"><i class="fas fa-clipboard-check"></i> จัดการระบบ ITA</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php" class="menu-red"><i class="fas fa-monument"></i> จัดการภาพหน้าแรก</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_heroslide.php" class="menu-red"><i class="fas fa-sliders-h"></i> จัดการ Hero Slideshow</a></li>
                
                <!-- ===== เมนูจัดการภาพ (โทนสีแดง) ===== -->
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php" class="menu-red"><i class="fas fa-images"></i> จัดการภาพ <span class="badge-red"><i class="fas fa-image" style="font-size:0.55rem;margin-right:3px;"></i> <?php echo $totalImages; ?></span></a></li>
                
                <li class="menu-label"><i class="fas fa-users"></i> ระบบ</li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_user.php"><i class="fas fa-users-cog"></i> จัดการผู้ใช้</a></li>
            </ul>
            <div class="sidebar-footer">
                <a href="<?php echo BASE_PATH; ?>/logout.php"><i class="fas fa-sign-out-alt"></i> ออกจากระบบ</a>
            </div>
        </aside>

        <!-- ===== MAIN CONTENT ===== -->
        <main class="main-content">
            <!-- Topbar -->
            <div class="topbar">
                <div class="page-title"><button type="button" class="lte-push" id="ltePushBtn" aria-label="ยุบ/ขยายเมนู" title="ยุบ/ขยายเมนู"><i class="fas fa-bars"></i></button>
                    <i class="fas fa-tachometer-alt"></i>
                    <h2>แดชบอร์ด</h2>
                </div>
                <div class="user-info">
                    <span class="user-name">สวัสดี, <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'Admin', ENT_QUOTES, 'UTF-8'); ?></span>
                    <div class="avatar" id="avatarBtn"><?php echo htmlspecialchars(mb_substr($_SESSION['user_name'] ?? 'A', 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
            </div>

            <!-- Breadcrumb -->
            <div class="breadcrumb">
                <a href="<?php echo BASE_PATH; ?>/index.php"><i class="fas fa-home"></i> หน้าแรก</a>
                <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                <span>แดชบอร์ด</span>
            </div>

            <!-- Alert Message -->
            <?php if ($message): ?>
                <div class="alert alert-<?php echo $message_type; ?>">
                    <i class="fas fa-<?php echo $message_type === 'success' ? 'check-circle' : 'exclamation-circle'; ?>"></i>
                    <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <!-- ===== STATS CARDS ===== -->
            <div class="stats-grid">
                <div class="stat-card green" onclick="window.location.href='<?php echo BASE_PATH; ?>/page/admin/admin_news.php'" style="cursor:pointer;">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-newspaper"></i></div>
                    </div>
                    <div class="stat-number"><?php echo $totalNews; ?></div>
                    <div class="stat-label">ข่าวทั้งหมด</div>
                    <div class="stat-sub"><?php echo $publishedNews; ?> เผยแพร่</div>
                </div>
                <div class="stat-card blue" onclick="window.location.href='<?php echo BASE_PATH; ?>/page/admin/admin_event.php'" style="cursor:pointer;">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-calendar-alt"></i></div>
                    </div>
                    <div class="stat-number"><?php echo $totalEvents; ?></div>
                    <div class="stat-label">กิจกรรมทั้งหมด</div>
                    <div class="stat-sub"><?php echo $publishedEvents; ?> เผยแพร่</div>
                </div>
                <div class="stat-card orange" onclick="window.location.href='<?php echo BASE_PATH; ?>/page/admin/admin_document.php'" style="cursor:pointer;">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-file-alt"></i></div>
                    </div>
                    <div class="stat-number"><?php echo $totalDocuments; ?></div>
                    <div class="stat-label">เอกสารทั้งหมด</div>
                    <div class="stat-sub"><?php echo $publishedDocuments; ?> เผยแพร่</div>
                </div>
                <div class="stat-card red" onclick="window.location.href='<?php echo BASE_PATH; ?>/page/admin/admin_pic.php'" style="cursor:pointer;">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-images"></i></div>
                    </div>
                    <div class="stat-number"><?php echo $totalImages; ?></div>
                    <div class="stat-label">ภาพทั้งหมด</div>
                    <div class="stat-sub"><?php echo $activeImages; ?> แสดงผล</div>
                </div>
                <div class="stat-card purple">
                    <div class="stat-header">
                        <div class="stat-icon"><i class="fas fa-users"></i></div>
                    </div>
                    <div class="stat-number"><?php echo $totalUsers; ?></div>
                    <div class="stat-label">ผู้ใช้ในระบบ</div>
                </div>
            </div>

            <!-- ===== DASHBOARD GRID ===== -->
            <div class="dashboard-grid">
                <!-- ข่าวล่าสุด + กิจกรรมล่าสุด -->
                <div>
                    <!-- ข่าวล่าสุด -->
                    <div class="card">
                        <div class="card-header">
                            <h3><i class="fas fa-newspaper"></i> ข่าวล่าสุด</h3>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_news.php" class="btn-sm">ดูทั้งหมด <i class="fas fa-arrow-right"></i></a>
                        </div>
                        <div class="table-responsive">
                            <table>
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>ชื่อเรื่อง</th>
                                        <th>หมวดหมู่</th>
                                        <th>สถานะ</th>
                                        <th>วันที่</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!empty($latestNews)): ?>
                                        <?php foreach ($latestNews as $news): ?>
                                            <tr>
                                                <td><?php echo $news['id']; ?></td>
                                                <td>
                                                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_news.php?action=edit&id=<?php echo $news['id']; ?>" style="color:#1a1a2e;">
                                                        <?php echo htmlspecialchars(mb_substr($news['title'], 0, 50, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?><?php echo mb_strlen($news['title'], 'UTF-8') > 50 ? '...' : ''; ?>
                                                    </a>
                                                </td>
                                                <td><?php echo htmlspecialchars($news['category_name'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                                <td>
                                                    <span class="status-badge <?php echo $news['status'] === 'published' ? 'status-published' : 'status-draft'; ?>">
                                                        <?php echo $news['status'] === 'published' ? 'เผยแพร่' : 'ฉบับร่าง'; ?>
                                                    </span>
                                                </td>
                                                <td><?php echo date('d/m/Y', strtotime($news['created_at'])); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr><td colspan="5" class="text-center text-muted" style="padding:30px;">ยังไม่มีข่าว</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- กิจกรรมล่าสุด -->
                    <div class="card">
                        <div class="card-header">
                            <h3><i class="fas fa-calendar-alt"></i> กิจกรรมล่าสุด</h3>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php" class="btn-sm">ดูทั้งหมด <i class="fas fa-arrow-right"></i></a>
                        </div>
                        <div class="table-responsive">
                            <table>
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>ชื่อกิจกรรม</th>
                                        <th>วันที่จัด</th>
                                        <th>สถานะ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!empty($latestEvents)): ?>
                                        <?php foreach ($latestEvents as $event): ?>
                                            <tr>
                                                <td><?php echo $event['id']; ?></td>
                                                <td>
                                                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php?action=edit&id=<?php echo $event['id']; ?>" style="color:#1a1a2e;">
                                                        <?php echo htmlspecialchars(mb_substr($event['title'], 0, 50, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?><?php echo mb_strlen($event['title'], 'UTF-8') > 50 ? '...' : ''; ?>
                                                    </a>
                                                </td>
                                                <td><?php echo !empty($event['event_date']) ? date('d/m/Y', strtotime($event['event_date'])) : '-'; ?></td>
                                                <td>
                                                    <span class="status-badge <?php echo $event['status'] === 'published' ? 'status-published' : 'status-draft'; ?>">
                                                        <?php echo $event['status'] === 'published' ? 'เผยแพร่' : 'ฉบับร่าง'; ?>
                                                    </span>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr><td colspan="4" class="text-center text-muted" style="padding:30px;">ยังไม่มีกิจกรรม</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Sidebar ขวา -->
                <div>
                    <!-- Quick Actions -->
                    <div class="card">
                        <div class="card-header">
                            <h3><i class="fas fa-bolt"></i> ทางลัด</h3>
                        </div>
                        <div class="quick-actions">
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_news.php?action=add" class="quick-action-btn green">
                                <i class="fas fa-plus-circle"></i> เพิ่มข่าวใหม่
                            </a>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php?action=add" class="quick-action-btn blue">
                                <i class="fas fa-plus-circle"></i> เพิ่มกิจกรรมใหม่
                            </a>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php?action=add" class="quick-action-btn orange">
                                <i class="fas fa-plus-circle"></i> เพิ่มเอกสารใหม่
                            </a>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php?action=add" class="quick-action-btn red">
                                <i class="fas fa-plus-circle"></i> เพิ่มภาพใหม่
                            </a>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_heroslide.php" class="quick-action-btn purple">
                                <i class="fas fa-sliders-h"></i> จัดการ Hero Slideshow
                            </a>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_link.php" class="quick-action-btn purple">
                                <i class="fas fa-link"></i> จัดการลิงก์
                            </a>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_ita.php" class="quick-action-btn purple">
                                <i class="fas fa-clipboard-check"></i> จัดการระบบ ITA
                            </a>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_user.php" class="quick-action-btn purple">
                                <i class="fas fa-user-plus"></i> จัดการผู้ใช้
                            </a>
                        </div>
                    </div>

                    <!-- สถิติตามหมวดหมู่ข่าว -->
                    <div class="card">
                        <div class="card-header">
                            <h3><i class="fas fa-chart-pie"></i> หมวดหมู่ข่าว</h3>
                        </div>
                        <?php if (!empty($categoryStats)): ?>
                            <ul class="category-stats-list">
                                <?php foreach ($categoryStats as $stat): ?>
                                    <li>
                                        <span class="cat-name"><i class="fas fa-folder"></i><?php echo htmlspecialchars($stat['name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <span class="cat-count"><?php echo $stat['total']; ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <p class="text-muted text-center" style="padding:20px;">ยังไม่มีข้อมูลหมวดหมู่</p>
                        <?php endif; ?>
                    </div>

                    <!-- ข้อมูลระบบ -->
                    <div class="card">
                        <div class="card-header">
                            <h3><i class="fas fa-server"></i> ข้อมูลระบบ</h3>
                        </div>
                        <div class="sys-info-grid">
                            <div class="info-item"><strong>PHP Version</strong> <span><?php echo phpversion(); ?></span></div>
                            <div class="info-item"><strong>เวลาเซิร์ฟเวอร์</strong> <span><?php echo date('d/m/Y H:i:s'); ?></span></div>
                            <div class="info-item"><strong>ผู้ใช้ปัจจุบัน</strong> <span><?php echo htmlspecialchars($_SESSION['user_name'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span></div>
                            <div class="info-item"><strong>บทบาท</strong> <span><?php echo htmlspecialchars($_SESSION['user_role'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span></div>
                            <div class="info-item"><strong>ฐานข้อมูล</strong> <span><?php echo htmlspecialchars((string)DB_NAME, ENT_QUOTES, 'UTF-8'); ?></span></div>
                            <div class="info-item"><strong>พื้นที่จัดเก็บ</strong> <span><?php echo round($totalStorage / 1048576, 1); ?> MB</span></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== ตั้งค่าเว็บไซต์ ===== -->
            <div class="card" id="settings">
                <div class="card-header">
                    <h3><i class="fas fa-globe"></i> ตั้งค่าเว็บไซต์</h3>
                    <span class="text-muted">แก้ไขข้อมูลทั่วไปของเว็บไซต์</span>
                </div>
                <form method="POST" action="main_admin.php#settings" id="siteSettingsForm">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)($_SESSION['csrf_token'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="form-row">
                        <div class="form-group">
                            <label for="site_name">ชื่อเว็บไซต์</label>
                            <input type="text" id="site_name" name="site_name" maxlength="150" required value="<?php echo htmlspecialchars($siteSettings['site_name'], ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                        <div class="form-group">
                            <label for="site_logo">URL โลโก้</label>
                            <input type="text" id="site_logo" name="site_logo" maxlength="500" value="<?php echo htmlspecialchars($siteSettings['site_logo'], ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="site_description">คำอธิบายเว็บไซต์ (SEO)</label>
                        <textarea id="site_description" name="site_description" rows="2" maxlength="160"><?php echo htmlspecialchars($siteSettings['site_description'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="contact_email">อีเมลติดต่อ</label>
                            <input type="email" id="contact_email" name="contact_email" maxlength="190" value="<?php echo htmlspecialchars($siteSettings['contact_email'], ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                        <div class="form-group">
                            <label for="contact_phone">เบอร์โทรศัพท์</label>
                            <input type="text" id="contact_phone" name="contact_phone" maxlength="80" value="<?php echo htmlspecialchars($siteSettings['contact_phone'], ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="address">ที่อยู่</label>
                        <textarea id="address" name="address" rows="2" maxlength="2000"><?php echo htmlspecialchars($siteSettings['address'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                    </div>
                    <div class="form-group">
                        <label for="footer_text">ข้อความส่วนท้าย (Footer)</label>
                        <input type="text" id="footer_text" name="footer_text" maxlength="500" value="<?php echo htmlspecialchars($siteSettings['footer_text'], ENT_QUOTES, 'UTF-8'); ?>">
                        <small class="text-muted">บันทึกถาวรในฐานข้อมูล (ตาราง settings กลุ่ม site) — หน้าเว็บสาธารณะยังไม่อ่านค่าชุดนี้ไปแสดงโดยตรง</small>
                    </div>
                    <div class="form-actions" style="display:flex; gap:12px; flex-wrap:wrap;">
                        <button type="submit" name="save_settings" class="btn btn-primary"><i class="fas fa-save"></i> บันทึกการตั้งค่า</button>
                        <button type="reset" class="btn btn-secondary"><i class="fas fa-undo"></i> รีเซ็ต</button>
                    </div>
                </form>
            </div>
        </main>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            const hamburgerBtn = document.getElementById('hamburgerBtn');
            const avatarBtn = document.getElementById('avatarBtn');
            let isSidebarOpen = false;

            function toggleSidebar() {
                isSidebarOpen = !isSidebarOpen;
                sidebar.classList.toggle('open', isSidebarOpen);
                overlay.classList.toggle('show', isSidebarOpen);
                hamburgerBtn.classList.toggle('open', isSidebarOpen);
                const icon = hamburgerBtn.querySelector('i');
                icon.className = isSidebarOpen ? 'fas fa-times' : 'fas fa-bars';
            }

            hamburgerBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                toggleSidebar();
            });

            if (avatarBtn && window.innerWidth <= 992) {
                avatarBtn.addEventListener('click', function(e) {
                    e.stopPropagation();
                    if (!isSidebarOpen) toggleSidebar();
                });
            }

            overlay.addEventListener('click', function() {
                if (isSidebarOpen) toggleSidebar();
            });

            document.querySelectorAll('.sidebar-menu a, .sidebar-footer a').forEach(function(link) {
                link.addEventListener('click', function() {
                    if (window.innerWidth <= 992 && isSidebarOpen) toggleSidebar();
                });
            });

            let resizeTimeout;
            window.addEventListener('resize', function() {
                clearTimeout(resizeTimeout);
                resizeTimeout = setTimeout(function() {
                    if (window.innerWidth > 992 && isSidebarOpen) toggleSidebar();
                }, 300);
            });

            document.addEventListener('click', function(e) {
                if (window.innerWidth <= 992 && isSidebarOpen) {
                    if (!sidebar.contains(e.target) && !hamburgerBtn.contains(e.target)) {
                        toggleSidebar();
                    }
                }
            });

            // สถานะกำลังบันทึก: ปิดปุ่ม+เปลี่ยนข้อความทันทีเมื่อส่งฟอร์มตั้งค่า (ลดอาการเหมือนค้าง/กดซ้ำ)
            var settingsForm = document.getElementById('siteSettingsForm');
            if (settingsForm) {
                settingsForm.addEventListener('submit', function() {
                    var btn = settingsForm.querySelector('button[type="submit"]');
                    if (btn && !btn.disabled) {
                        btn.disabled = true;
                        btn.dataset.orig = btn.innerHTML;
                        btn.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> กำลังบันทึก…';
                    }
                });
            }
        });
    </script>
<script src="<?php echo BASE_PATH; ?>/assets/js/admin-lte.js?v=1" defer></script>
</body>
</html>