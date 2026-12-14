<?php
session_start();

// โหลด Config และ Database
require_once '../../config/config.php';
require_once '../../config/db.php';

$pdo = getDBConnection();

// ============================================================
// ตรวจสอบสิทธิ์การเข้าถึง
// ============================================================
$can_access = false;
$visitor_message = false;

if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    $role = $_SESSION['user_role'] ?? '';
    $m_web = $_SESSION['m_web'] ?? 0;
    if (($role == 'admin' || $role == 'user' || $role == 'public' || $role == 'citizen') && $m_web == 1) {
        $can_access = true;
    } else {
        $visitor_message = true;
        $_SESSION['visitor'] = true;
    }
} else {
    $_SESSION['visitor'] = true;
}

$login_success = isset($_SESSION['login_success']) && $_SESSION['login_success'] === true;
if ($login_success) unset($_SESSION['login_success']);
$visitor_alert = isset($_SESSION['visitor_message']) && $_SESSION['visitor_message'] === true;
if ($visitor_alert) unset($_SESSION['visitor_message']);

// ============================================================
// ฟังก์ชัน buildMenuHTML
// ============================================================
function getMenuItems($pdo, $parent = 0, $menu_type = 'main') {
    $stmt = $pdo->prepare("SELECT * FROM web_menu WHERE parent_id = ? AND status = 'active' AND menu_type = ? ORDER BY sort_order");
    $stmt->execute([$parent, $menu_type]);
    return $stmt->fetchAll();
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
        'กิจกรรม' => 'fa-calendar-alt',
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
    ];
    
    $html = '';
    foreach ($items as $item) {
        $hasChildren = count(getMenuItems($pdo, $item['id'], $menu_type)) > 0;
        $target = $item['target'] ? ' target="' . $item['target'] . '"' : '';
        $icon = $iconMap[$item['title']] ?? 'fa-link';
        
        $html .= '<li class="' . ($hasChildren ? 'dropdown-trigger' : '') . '">';
        if ($hasChildren) {
            $html .= '<a href="#" class="dropdown-toggle">';
        } else {
            $html .= '<a href="' . htmlspecialchars($item['link'], ENT_QUOTES) . '"' . $target . '>';
        }
        $html .= '<i class="fas ' . $icon . '"></i> ';
        $html .= htmlspecialchars($item['title'], ENT_QUOTES);
        if ($hasChildren) {
            $html .= ' <i class="fas fa-chevron-down"></i>';
        }
        $html .= '</a>';
        if ($hasChildren) {
            $html .= '<ul class="dropdown-menu">';
            $children = getMenuItems($pdo, $item['id'], $menu_type);
            foreach ($children as $child) {
                $targetChild = $child['target'] ? ' target="' . $child['target'] . '"' : '';
                $childIcon = $iconMap[$child['title']] ?? 'fa-circle';
                $html .= '<li><a href="' . htmlspecialchars($child['link'], ENT_QUOTES) . '"' . $targetChild . '>';
                $html .= '<i class="fas ' . $childIcon . '"></i> ' . htmlspecialchars($child['title'], ENT_QUOTES);
                $html .= '</a></li>';
            }
            $html .= '</ul>';
        }
        $html .= '</li>';
    }
    return $html;
}

// ============================================================
// ตัวแปร Session
// ============================================================
$logged_in = $_SESSION['logged_in'] ?? false;
$user_name = $_SESSION['user_name'] ?? '';
$user_email = $_SESSION['user_email'] ?? '';
$user_role = $_SESSION['user_role'] ?? '';
$user_hosp = $_SESSION['user_hospcode'] ?? '';

// ============================================================
// CSRF Token
// ============================================================
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ============================================================
// ตัวแปรสำหรับการค้นหาและกรอง
// ============================================================
$search_query = isset($_GET['q']) ? trim($_GET['q']) : '';
$category_filter = isset($_GET['category']) ? intval($_GET['category']) : 0;
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$per_page = 9;
$offset = ($page - 1) * $per_page;

$search_performed = false;
$search_results = [];
$total_results = 0;
$total_pages = 0;
$category_list = [];

// ============================================================
// ดึงหมวดหมู่กิจกรรมทั้งหมด
// ============================================================
try {
    $stmt = $pdo->query("SELECT id, name FROM web_event_category WHERE status = 'active' ORDER BY sort_order, name");
    $category_list = $stmt->fetchAll();
} catch (PDOException $e) {
    $category_list = [];
    error_log('Event category fetch error: ' . $e->getMessage());
}

// ============================================================
// ดึงกิจกรรมตามเงื่อนไข
// ============================================================
$sql = "SELECT e.*, c.name as category_name,
        (SELECT COUNT(*) FROM web_event_attachments WHERE event_id = e.id) as attachment_count
        FROM web_events e
        LEFT JOIN web_event_category c ON e.category_id = c.id
        WHERE e.status = 'published'";
$count_sql = "SELECT COUNT(*) FROM web_events e WHERE e.status = 'published'";
$params = [];

if (!empty($search_query)) {
    $search_performed = true;
    $sql .= " AND (e.title LIKE :search OR e.content LIKE :search OR e.event_location LIKE :search OR c.name LIKE :search)";
    $count_sql = "SELECT COUNT(*) FROM web_events e 
                  LEFT JOIN web_event_category c ON e.category_id = c.id 
                  WHERE e.status = 'published' 
                  AND (e.title LIKE :search OR e.content LIKE :search OR e.event_location LIKE :search OR c.name LIKE :search)";
    $params[':search'] = '%' . $search_query . '%';
}

if ($category_filter > 0) {
    $sql .= " AND e.category_id = :category";
    $count_sql .= " AND e.category_id = :category";
    $params[':category'] = $category_filter;
}

$sql .= " ORDER BY e.event_date DESC, e.created_at DESC, e.id DESC LIMIT :offset, :per_page";

try {
    $stmt = $pdo->prepare($count_sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $total_results = $stmt->fetchColumn();
    $total_pages = ceil($total_results / $per_page);

    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->bindValue(':per_page', $per_page, PDO::PARAM_INT);
    $stmt->execute();
    $search_results = $stmt->fetchAll();
} catch (PDOException $e) {
    $search_results = [];
    $total_results = 0;
    $total_pages = 0;
    error_log('Event fetch error: ' . $e->getMessage());
}

// ============================================================
// ดึงกิจกรรมเด่น (Featured) – 3 รายการล่าสุด
// ============================================================
$featured_events = [];
try {
    $stmt = $pdo->query("
        SELECT e.*, c.name as category_name,
        (SELECT COUNT(*) FROM web_event_attachments WHERE event_id = e.id) as attachment_count
        FROM web_events e
        LEFT JOIN web_event_category c ON e.category_id = c.id
        WHERE e.status = 'published'
        ORDER BY e.event_date DESC, e.created_at DESC, e.id DESC
        LIMIT 3
    ");
    $featured_events = $stmt->fetchAll();
} catch (PDOException $e) {
    $featured_events = [];
    error_log('Featured events fetch error: ' . $e->getMessage());
}

// ============================================================
// ดึงกิจกรรมที่กำลังจะเกิดขึ้น (Upcoming)
// ============================================================
$upcoming_events = [];
try {
    $stmt = $pdo->query("
        SELECT e.*, c.name as category_name,
        (SELECT COUNT(*) FROM web_event_attachments WHERE event_id = e.id) as attachment_count
        FROM web_events e
        LEFT JOIN web_event_category c ON e.category_id = c.id
        WHERE e.status = 'published' AND e.event_date >= CURDATE()
        ORDER BY e.event_date ASC
        LIMIT 4
    ");
    $upcoming_events = $stmt->fetchAll();
} catch (PDOException $e) {
    $upcoming_events = [];
}

// ============================================================
// ดึงไฟล์แนบสำหรับกิจกรรมแต่ละรายการ
// ============================================================
$attachments = [];
if (!empty($search_results)) {
    $event_ids = array_column($search_results, 'id');
    if (!empty($event_ids)) {
        $placeholders = implode(',', array_fill(0, count($event_ids), '?'));
        try {
            $stmt = $pdo->prepare("SELECT * FROM web_event_attachments WHERE event_id IN ($placeholders) ORDER BY id");
            $stmt->execute($event_ids);
            $all_attachments = $stmt->fetchAll();
            foreach ($all_attachments as $att) {
                $attachments[$att['event_id']][] = $att;
            }
        } catch (PDOException $e) {
            $attachments = [];
        }
    }
}

// ============================================================
// ฟังก์ชันตัดข้อความ
// ============================================================
function truncateText($text, $length = 150) {
    $text = strip_tags($text);
    if (mb_strlen($text, 'UTF-8') > $length) {
        return mb_substr($text, 0, $length, 'UTF-8') . '...';
    }
    return $text;
}

// ============================================================
// ฟังก์ชัน format วันที่ภาษาไทย
// ============================================================
function formatThaiDate($date) {
    if (empty($date)) return '-';
    $months = ['', 'มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'];
    $timestamp = strtotime($date);
    $day = date('j', $timestamp);
    $month = $months[intval(date('n', $timestamp))];
    $year = date('Y', $timestamp) + 543;
    $time = date('H:i', $timestamp);
    return $day . ' ' . $month . ' ' . $year . ' เวลา ' . $time . ' น.';
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>กิจกรรมและปฏิทิน - สำนักงานสาธารณสุขอำเภอเทพา</title>

    <!-- SEO Meta Tags -->
    <meta name="description" content="ติดตามกิจกรรม อบรม สัมมนา และปฏิทินงานจากสำนักงานสาธารณสุขอำเภอเทพา อำเภอเทพา จังหวัดสงขลา">
    <meta name="keywords" content="สสอ.เทพา, กิจกรรม, อบรม, สัมมนา, ปฏิทิน, สำนักงานสาธารณสุขอำเภอเทพา">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="<?php echo BASE_URL; ?>/page/event/event_main.php">

    <!-- Open Graph -->
    <meta property="og:title" content="กิจกรรมและปฏิทิน - สำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:description" content="ติดตามกิจกรรม อบรม สัมมนา จากสำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:url" content="<?php echo BASE_URL; ?>/page/event/event_main.php">
    <meta property="og:type" content="website">
    <meta property="og:image" content="<?php echo BASE_URL; ?>/img/og-image.jpg">

    <!-- Google Fonts & Font Awesome -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>
        /* ============================================================
           CSS – ระบบกิจกรรมแบบมืออาชีพ
           ============================================================ */

        /* ----- RESET & BASE ----- */
        * { margin:0; padding:0; box-sizing:border-box; }
        body {
            font-family: 'Kanit', sans-serif;
            color: #1a2a3a;
            line-height: 1.7;
            background: #f0f7f4;
        }
        .container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 20px;
        }
        a { text-decoration: none; color: inherit; }

        /* ----- TOP BAR ----- */
        .top-bar {
            background: linear-gradient(135deg, #0a4c3a 0%, #1a6a4a 100%);
            color: #d4ece4;
            padding: 0.4rem 0;
            font-size: 0.9rem;
        }
        .top-bar .container {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 0.5rem 1rem;
        }
        .top-bar a { color: #a8d4c8; margin: 0 0.5rem; transition: 0.3s; }
        .top-bar a:hover { color: #f6c445; }
        .top-bar .emergency { color: #ff6b6b; font-weight: 700; }

        /* ----- HEADER ----- */
        header {
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(12px);
            box-shadow: 0 4px 30px rgba(10, 76, 58, 0.12);
            position: sticky;
            top: 0;
            z-index: 100;
            padding: 0.5rem 0;
            overflow: visible;
            border-bottom: 2px solid rgba(26, 106, 74, 0.15);
        }
        .header-flex {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: nowrap;
            gap: 1rem;
        }

        /* ----- LOGO ----- */
        .logo {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-shrink: 0;
        }
        .logo-image {
            width: 55px;
            height: 55px;
            object-fit: contain;
            border-radius: 14px;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            padding: 4px;
            box-shadow: 0 2px 12px rgba(10, 76, 58, 0.15);
        }
        .logo h1 {
            font-size: 1.2rem;
            font-weight: 800;
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            line-height: 1.2;
        }
        .logo span {
            font-weight: 300;
            font-size: 0.7rem;
            display: block;
            color: #4a7a6a;
            margin-top: -2px;
            -webkit-text-fill-color: #4a7a6a;
        }

        /* ----- NAVIGATION ----- */
        nav {
            flex: 1;
            overflow: visible;
        }
        nav > ul {
            display: flex;
            flex-direction: row !important;
            list-style: none;
            gap: 0.15rem;
            font-weight: 500;
            align-items: center;
            flex-wrap: wrap;
            justify-content: flex-end;
            margin: 0;
            padding: 0;
        }
        nav > ul > li {
            position: relative;
            list-style: none;
        }
        nav > ul > li > a {
            color: #1a4a3a;
            padding: 0.4rem 0.8rem;
            border-radius: 8px;
            transition: all 0.3s ease;
            font-size: 0.9rem;
            display: flex;
            align-items: center;
            gap: 6px;
            white-space: nowrap;
            font-weight: 500;
        }
        nav > ul > li > a i {
            font-size: 0.85rem;
            color: #1a7a5a;
            transition: 0.3s;
        }
        nav > ul > li > a i.fa-chevron-down {
            font-size: 0.55rem;
            color: #4a7a6a;
            margin-left: 2px;
        }
        nav > ul > li > a:hover,
        nav > ul > li > a.active {
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #0a4c3a;
        }
        nav > ul > li > a:hover i {
            color: #0a4c3a;
        }
        nav > ul > li > a.nav-cta {
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            color: white !important;
            padding: 0.4rem 1.4rem !important;
            border-radius: 30px;
            font-size: 0.85rem;
            box-shadow: 0 4px 15px rgba(10, 76, 58, 0.25);
            font-weight: 600;
        }
        nav > ul > li > a.nav-cta i {
            color: white !important;
        }
        nav > ul > li > a.nav-cta:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 25px rgba(10, 76, 58, 0.35);
            background: linear-gradient(135deg, #0a5a42, #1a8a62);
        }

        /* ----- DROPDOWN ----- */
        .dropdown-menu {
            position: absolute;
            top: 100%;
            left: 0;
            min-width: 230px;
            background: rgba(255, 255, 255, 0.96);
            backdrop-filter: blur(12px);
            border-radius: 14px;
            box-shadow: 0 20px 60px rgba(10, 76, 58, 0.15);
            padding: 0.5rem 0;
            opacity: 0;
            visibility: hidden;
            transform: translateY(8px) scale(0.97);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            z-index: 1000;
            border: 1px solid rgba(26, 106, 74, 0.1);
            list-style: none;
            margin: 0;
        }
        .dropdown-menu.show {
            opacity: 1;
            visibility: visible;
            transform: translateY(0) scale(1);
        }
        .dropdown-menu li a {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 0.55rem 1.2rem;
            color: #1a3a3a;
            font-weight: 400;
            font-size: 0.85rem;
            transition: all 0.2s;
            border-left: 3px solid transparent;
        }
        .dropdown-menu li a:hover {
            background: linear-gradient(135deg, #e8f5f0, #d4ece4);
            color: #0a4c3a;
            border-left-color: #1a7a5a;
        }
        .dropdown-menu li a i {
            width: 20px;
            color: #1a7a5a;
            font-size: 0.85rem;
            text-align: center;
        }
        .dropdown-menu .divider {
            height: 1px;
            background: linear-gradient(to right, transparent, #c8e8dc, transparent);
            margin: 0.3rem 1rem;
        }
        .dropdown-menu-right { left: auto; right: 0; }

        /* ----- USER DROPDOWN ----- */
        .user-cta { padding: 0.2rem 0.6rem; display: flex; align-items: center; gap: 8px; }
        .user-cta .user-cta-inner { display: flex; align-items: center; gap: 8px; }
        .avatar-sm {
            width: 30px;
            height: 30px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #0a4c3a;
            font-weight: 700;
            font-size: 0.8rem;
        }
        .user-text {
            font-weight: 600;
            color: #0a4c3a;
            max-width: 110px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .user-dropdown { min-width: 280px; padding: 0.5rem; }
        .dropdown-user-card {
            display: flex;
            gap: 14px;
            align-items: center;
            padding: 0.6rem 0.8rem;
        }
        .user-card-left { flex: 0 0 70px; }
        .avatar-lg {
            width: 64px;
            height: 64px;
            border-radius: 14px;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.6rem;
            color: #0a4c3a;
            font-weight: 800;
        }
        .user-card-right .name {
            font-weight: 700;
            color: #0a4c3a;
            font-size: 1.05rem;
        }
        .user-card-right .email {
            color: #5a7a6a;
            font-size: 0.85rem;
        }
        .user-card-right .meta {
            color: #4a7a6a;
            font-size: 0.8rem;
        }
        .user-dropdown li a { padding: 0.55rem 0.9rem; }
        .user-dropdown li a i { width: 18px; }
        .user-dropdown .divider { margin: 0.5rem 0; }
        .dropdown-menu li a.logout-link { color: #b91c1c; font-weight: 600; }
        .dropdown-menu li a.logout-link:hover {
            background: #fff0f0;
            color: #7f1d1d;
            border-left-color: #b91c1c;
        }

        /* ----- SEARCH ----- */
        .search-form {
            display: flex;
            align-items: center;
            background: linear-gradient(135deg, #f0f7f4, #e8f5f0);
            border-radius: 30px;
            padding: 0.15rem 0.15rem 0.15rem 1rem;
            margin-left: 0.5rem;
            border: 1px solid rgba(26, 106, 74, 0.12);
            transition: all 0.3s;
        }
        .search-form:focus-within {
            border-color: #1a7a5a;
            box-shadow: 0 0 0 3px rgba(26, 106, 74, 0.15);
        }
        .search-form input {
            border: none;
            background: transparent;
            padding: 0.3rem 0.5rem;
            font-family: 'Kanit', sans-serif;
            font-size: 0.85rem;
            outline: none;
            width: 120px;
            transition: 0.3s;
            color: #1a4a3a;
        }
        .search-form input::placeholder { color: #8aae9e; }
        .search-form input:focus { width: 180px; }
        .search-form button {
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            color: white;
            border: none;
            border-radius: 30px;
            padding: 0.3rem 1rem;
            cursor: pointer;
            font-size: 0.8rem;
            transition: all 0.3s;
            font-family: 'Kanit', sans-serif;
        }
        .search-form button:hover {
            transform: scale(1.03);
            box-shadow: 0 2px 12px rgba(10, 76, 58, 0.25);
        }

        .hamburger {
            display: none;
            font-size: 1.5rem;
            cursor: pointer;
            background: none;
            border: none;
            color: #0a4c3a;
        }

        /* ============================================================
           EVENT HERO SECTION
           ============================================================ */
        .event-hero {
            background: linear-gradient(135deg, #1a237e 0%, #283593 40%, #3949ab 100%);
            padding: 4rem 0;
            color: white;
            margin-bottom: 2rem;
            position: relative;
            overflow: hidden;
        }
        .event-hero::before {
            content: '';
            position: absolute;
            top: -50%;
            right: -20%;
            width: 600px;
            height: 600px;
            background: rgba(255, 255, 255, 0.03);
            border-radius: 50%;
            pointer-events: none;
        }
        .event-hero::after {
            content: '';
            position: absolute;
            bottom: -30%;
            left: -10%;
            width: 400px;
            height: 400px;
            background: rgba(255, 255, 255, 0.02);
            border-radius: 50%;
            pointer-events: none;
        }
        .event-hero .container { position: relative; z-index: 1; }
        .event-hero h2 {
            font-size: 2.8rem;
            font-weight: 800;
            margin-bottom: 0.5rem;
        }
        .event-hero h2 i { color: #ffd54f; margin-right: 0.8rem; }
        .event-hero .subtitle {
            font-size: 1.15rem;
            opacity: 0.9;
            margin-bottom: 1.5rem;
            max-width: 600px;
        }
        .event-hero .search-form {
            display: flex;
            gap: 0.5rem;
            flex-wrap: wrap;
            max-width: 700px;
            background: transparent;
            padding: 0;
            border: none;
            box-shadow: none;
        }
        .event-hero .search-form input[type="text"] {
            flex: 1;
            min-width: 200px;
            padding: 0.9rem 1.5rem;
            border: none;
            border-radius: 50px;
            font-size: 1rem;
            font-family: 'Kanit', sans-serif;
            outline: none;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.1);
            background: white;
            color: #1a3a3a;
            transition: 0.3s;
        }
        .event-hero .search-form input[type="text"]:focus {
            box-shadow: 0 4px 30px rgba(0, 0, 0, 0.15);
        }
        .event-hero .search-form button {
            padding: 0.9rem 2.5rem;
            border: none;
            border-radius: 50px;
            background: linear-gradient(135deg, #ffd54f, #ffecb3);
            color: #1a237e;
            font-weight: 700;
            font-size: 1rem;
            cursor: pointer;
            transition: all 0.3s ease;
            font-family: 'Kanit', sans-serif;
            box-shadow: 0 4px 20px rgba(255, 213, 79, 0.3);
        }
        .event-hero .search-form button:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 35px rgba(255, 213, 79, 0.4);
        }

        .filter-tabs {
            display: flex;
            gap: 0.5rem;
            flex-wrap: wrap;
            margin-top: 1.5rem;
        }
        .filter-tabs a {
            padding: 0.5rem 1.4rem;
            border-radius: 50px;
            background: rgba(255, 255, 255, 0.08);
            color: white;
            text-decoration: none;
            font-size: 0.9rem;
            transition: all 0.3s ease;
            border: 1px solid rgba(255, 255, 255, 0.15);
            font-weight: 500;
            backdrop-filter: blur(4px);
        }
        .filter-tabs a:hover,
        .filter-tabs a.active {
            background: #ffd54f;
            color: #1a237e;
            border-color: #ffd54f;
            transform: translateY(-2px);
        }
        .filter-tabs a .badge-count {
            background: rgba(0,0,0,0.2);
            padding: 0.1rem 0.5rem;
            border-radius: 20px;
            font-size: 0.7rem;
            margin-left: 0.3rem;
        }
        .filter-tabs a.active .badge-count {
            background: rgba(0,0,0,0.15);
        }

        /* ============================================================
           UPCOMING EVENTS SECTION
           ============================================================ */
        .upcoming-events {
            padding: 2.5rem 0;
            background: white;
            border-bottom: 1px solid rgba(26, 106, 74, 0.06);
        }
        .upcoming-events .section-title {
            font-size: 1.8rem;
            font-weight: 700;
            color: #1a237e;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.8rem;
        }
        .upcoming-events .section-title i { color: #ffd54f; }
        .upcoming-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            gap: 1.5rem;
        }
        .upcoming-card {
            background: linear-gradient(135deg, #e8eaf6, #c5cae9);
            border-radius: 16px;
            padding: 1.5rem;
            border: 1px solid rgba(26, 35, 126, 0.1);
            transition: all 0.3s ease;
            position: relative;
            overflow: hidden;
        }
        .upcoming-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 40px rgba(26, 35, 126, 0.15);
        }
        .upcoming-card .date-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #1a237e;
            color: #ffd54f;
            padding: 0.3rem 1rem;
            border-radius: 30px;
            font-size: 0.8rem;
            font-weight: 600;
            margin-bottom: 0.8rem;
        }
        .upcoming-card .date-badge i { color: #ffd54f; }
        .upcoming-card h3 {
            font-size: 1.1rem;
            color: #1a237e;
            margin-bottom: 0.5rem;
            line-height: 1.3;
        }
        .upcoming-card h3 a:hover { color: #3949ab; }
        .upcoming-card .event-location {
            color: #5c6bc0;
            font-size: 0.85rem;
            margin-bottom: 0.5rem;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .upcoming-card .event-location i { color: #ef5350; }
        .upcoming-card .read-more {
            display: inline-block;
            color: #1a237e;
            font-weight: 600;
            font-size: 0.85rem;
            transition: 0.3s;
            margin-top: 0.5rem;
        }
        .upcoming-card .read-more:hover { color: #ffd54f; }

        /* ============================================================
           FEATURED EVENTS SECTION
           ============================================================ */
        .featured-events {
            padding: 2.5rem 0;
            background: #f8fafc;
            border-bottom: 1px solid rgba(26, 106, 74, 0.06);
        }
        .featured-events .section-title {
            font-size: 1.8rem;
            font-weight: 700;
            color: #0a4c3a;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.8rem;
        }
        .featured-events .section-title i { color: #f6c445; }
        .featured-grid {
            display: grid;
            grid-template-columns: 2fr 1fr 1fr;
            gap: 1.5rem;
        }
        .featured-main {
            position: relative;
            border-radius: 16px;
            overflow: hidden;
            background: #f8fbfa;
            border: 1px solid rgba(26, 106, 74, 0.08);
            transition: all 0.3s ease;
            min-height: 300px;
        }
        .featured-main:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 40px rgba(10, 76, 58, 0.08);
            border-color: #1a7a5a;
        }
        .featured-main .featured-content { padding: 2rem; }
        .featured-main .event-badge {
            display: inline-block;
            background: linear-gradient(135deg, #e8f5e9, #c8e6c9);
            color: #2e7d32;
            padding: 0.2rem 1rem;
            border-radius: 30px;
            font-size: 0.7rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
        }
        .featured-main .event-date-badge {
            display: inline-block;
            background: #ffd54f;
            color: #1a237e;
            padding: 0.2rem 1rem;
            border-radius: 30px;
            font-size: 0.7rem;
            font-weight: 600;
            margin-left: 0.5rem;
        }
        .featured-main h3 {
            font-size: 1.5rem;
            color: #0a4c3a;
            margin-bottom: 0.5rem;
            line-height: 1.3;
        }
        .featured-main h3 a:hover { color: #1a7a5a; }
        .featured-main .excerpt {
            color: #4a7a6a;
            font-size: 0.95rem;
            margin-bottom: 0.8rem;
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .featured-main .event-meta {
            display: flex;
            gap: 1.2rem;
            font-size: 0.8rem;
            color: #6a9a8a;
            flex-wrap: wrap;
        }
        .featured-main .event-meta i { margin-right: 4px; }
        .featured-main .event-meta .location i { color: #ef5350; }
        .featured-main .event-meta .date i { color: #1a237e; }
        .featured-main .read-more {
            color: #1a7a5a;
            font-weight: 600;
            transition: 0.3s;
        }
        .featured-main .read-more:hover { color: #f6c445; }

        .featured-side {
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }
        .featured-item {
            background: #f8fbfa;
            border-radius: 12px;
            padding: 1.2rem 1.5rem;
            border: 1px solid rgba(26, 106, 74, 0.08);
            transition: all 0.3s ease;
            flex: 1;
        }
        .featured-item:hover {
            transform: translateX(6px);
            border-color: #1a7a5a;
            box-shadow: 0 4px 20px rgba(10, 76, 58, 0.06);
        }
        .featured-item .event-badge {
            display: inline-block;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #0a4c3a;
            padding: 0.1rem 0.8rem;
            border-radius: 30px;
            font-size: 0.65rem;
            font-weight: 600;
            margin-bottom: 0.3rem;
        }
        .featured-item h4 {
            font-size: 1rem;
            color: #0a4c3a;
            margin-bottom: 0.3rem;
            line-height: 1.3;
        }
        .featured-item h4 a:hover { color: #1a7a5a; }
        .featured-item .event-meta {
            font-size: 0.75rem;
            color: #6a9a8a;
        }
        .featured-item .event-meta i { margin-right: 4px; }
        .featured-item .read-more {
            color: #1a7a5a;
            font-weight: 600;
            font-size: 0.8rem;
            transition: 0.3s;
        }
        .featured-item .read-more:hover { color: #f6c445; }

        /* ============================================================
           EVENT LIST SECTION
           ============================================================ */
        .event-list-section {
            padding: 3rem 0 4rem;
        }
        .event-list-section .section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 2rem;
            flex-wrap: wrap;
            gap: 1rem;
        }
        .event-list-section .section-header h2 {
            font-size: 1.8rem;
            font-weight: 700;
            color: #0a4c3a;
        }
        .event-list-section .section-header .result-count {
            color: #5a7a6a;
            font-size: 0.95rem;
            background: white;
            padding: 0.3rem 1.2rem;
            border-radius: 30px;
            border: 1px solid rgba(26, 106, 74, 0.1);
        }
        .event-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(360px, 1fr));
            gap: 2rem;
        }
        .event-card {
            background: white;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 4px 25px rgba(10, 76, 58, 0.04);
            border: 1px solid rgba(26, 106, 74, 0.06);
            transition: all 0.3s ease;
        }
        .event-card:hover {
            transform: translateY(-6px);
            box-shadow: 0 20px 50px rgba(10, 76, 58, 0.08);
            border-color: #1a7a5a;
        }
        .event-card .event-image {
            width: 100%;
            height: 200px;
            background: linear-gradient(135deg, #e8eaf6, #c5cae9);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 3rem;
            color: white;
            overflow: hidden;
            position: relative;
        }
        .event-card .event-image img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: 0.5s ease;
        }
        .event-card:hover .event-image img {
            transform: scale(1.05);
        }
        .event-card .event-image .image-overlay {
            position: absolute;
            top: 10px;
            left: 10px;
            display: flex;
            gap: 0.5rem;
        }
        .event-card .event-body { padding: 1.5rem; }
        .event-card .event-badge {
            display: inline-block;
            padding: 0.2rem 1rem;
            border-radius: 30px;
            font-size: 0.7rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #0a4c3a;
        }
        .event-card .event-date {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: #1a237e;
            font-size: 0.85rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
            background: #e8eaf6;
            padding: 0.3rem 1rem;
            border-radius: 20px;
        }
        .event-card .event-date i { color: #ffd54f; }
        .event-card h3 {
            font-size: 1.15rem;
            color: #0a4c3a;
            margin-bottom: 0.5rem;
            line-height: 1.3;
        }
        .event-card h3 a:hover { color: #1a7a5a; }
        .event-card .event-excerpt {
            color: #4a7a6a;
            font-size: 0.9rem;
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
            margin-bottom: 0.8rem;
        }
        .event-card .event-location {
            color: #5c6bc0;
            font-size: 0.85rem;
            margin-bottom: 0.5rem;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .event-card .event-location i { color: #ef5350; }
        .event-card .event-meta {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 0.8rem;
            color: #6a9a8a;
            border-top: 1px solid rgba(26, 106, 74, 0.06);
            padding-top: 0.8rem;
            flex-wrap: wrap;
            gap: 0.5rem;
        }
        .event-card .event-meta i { margin-right: 4px; }
        .event-card .event-meta .read-more {
            color: #1a7a5a;
            font-weight: 600;
            transition: 0.3s;
        }
        .event-card .event-meta .read-more:hover { color: #f6c445; }
        .event-card .event-attachments {
            margin-top: 0.8rem;
            padding-top: 0.8rem;
            border-top: 1px solid rgba(26, 106, 74, 0.06);
        }
        .event-card .event-attachments a {
            display: inline-block;
            background: #f0f7f4;
            padding: 0.2rem 0.8rem;
            border-radius: 12px;
            font-size: 0.75rem;
            color: #1a7a5a;
            margin: 0.2rem 0.2rem 0 0;
            transition: 0.3s;
        }
        .event-card .event-attachments a:hover {
            background: #1a7a5a;
            color: white;
        }
        .event-card .event-link-external {
            margin-top: 0.5rem;
        }
        .event-card .event-link-external a {
            display: inline-block;
            background: #1a237e;
            color: white;
            padding: 0.2rem 0.8rem;
            border-radius: 12px;
            font-size: 0.75rem;
            transition: 0.3s;
        }
        .event-card .event-link-external a:hover {
            background: #283593;
            transform: scale(1.05);
        }

        /* ===== PAGINATION ===== */
        .pagination {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 0.5rem;
            margin-top: 3rem;
            flex-wrap: wrap;
        }
        .pagination a,
        .pagination span {
            padding: 0.5rem 1.2rem;
            border-radius: 10px;
            text-decoration: none;
            color: #1a4a3a;
            font-weight: 600;
            transition: all 0.3s ease;
            border: 1px solid rgba(26, 106, 74, 0.1);
            background: white;
            min-width: 44px;
            text-align: center;
        }
        .pagination a:hover {
            background: #0a4c3a;
            color: white;
            border-color: #0a4c3a;
            transform: translateY(-2px);
        }
        .pagination .active {
            background: #0a4c3a;
            color: white;
            border-color: #0a4c3a;
        }
        .pagination .disabled {
            opacity: 0.4;
            cursor: not-allowed;
        }
        .pagination .page-info {
            color: #5a7a6a;
            font-size: 0.85rem;
            padding: 0.5rem 1rem;
            border: none;
            background: transparent;
        }

        /* ===== NO RESULTS ===== */
        .no-results {
            text-align: center;
            padding: 4rem 2rem;
            background: white;
            border-radius: 16px;
            border: 1px solid rgba(26, 106, 74, 0.06);
        }
        .no-results i {
            font-size: 4rem;
            color: #b0d4c8;
            margin-bottom: 1rem;
        }
        .no-results h3 {
            font-size: 1.5rem;
            color: #0a4c3a;
            margin-bottom: 0.5rem;
        }
        .no-results p {
            color: #5a7a6a;
        }
        .no-results .btn-back {
            display: inline-block;
            margin-top: 1rem;
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            color: white;
            padding: 0.6rem 2rem;
            border-radius: 50px;
            transition: 0.3s;
        }
        .no-results .btn-back:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(10, 76, 58, 0.25);
        }

        /* ============================================================
           CTA SECTION
           ============================================================ */
        .cta-section {
            padding: 4rem 0;
            background: linear-gradient(135deg, #1a237e 0%, #283593 100%);
            color: white;
            text-align: center;
        }
        .cta-section h3 {
            font-size: 2.2rem;
            margin-bottom: 1rem;
        }
        .cta-section h3 i { color: #ffd54f; margin-right: 0.8rem; }
        .cta-section p {
            font-size: 1.1rem;
            opacity: 0.9;
            max-width: 600px;
            margin: 0 auto 2rem;
        }
        .cta-section .btn-group {
            display: flex;
            gap: 1rem;
            justify-content: center;
            flex-wrap: wrap;
        }
        .cta-section .btn-primary {
            background: linear-gradient(135deg, #ffd54f, #ffecb3);
            color: #1a237e;
            padding: 0.7rem 2.2rem;
            border-radius: 50px;
            font-weight: 700;
            border: none;
            cursor: pointer;
            transition: 0.3s;
            font-family: 'Kanit', sans-serif;
            font-size: 0.95rem;
            box-shadow: 0 4px 25px rgba(255, 213, 79, 0.3);
        }
        .cta-section .btn-primary:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 40px rgba(255, 213, 79, 0.4);
        }
        .cta-section .btn-outline {
            background: transparent;
            color: white;
            border: 2px solid rgba(255, 255, 255, 0.4);
            padding: 0.7rem 2.2rem;
            border-radius: 50px;
            font-weight: 700;
            cursor: pointer;
            transition: 0.3s;
            font-family: 'Kanit', sans-serif;
            font-size: 0.95rem;
        }
        .cta-section .btn-outline:hover {
            background: white;
            color: #1a237e;
        }

        /* ============================================================
           FOOTER
           ============================================================ */
        footer {
            background: #0a3a2e;
            color: #b0d4c8;
            padding: 3rem 0 1.5rem;
        }
        .footer-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 2rem;
            margin-bottom: 2rem;
        }
        .footer-grid h4 {
            color: white;
            margin-bottom: 1rem;
            font-size: 1.2rem;
        }
        .footer-grid a {
            color: #a0c8ba;
            display: block;
            margin: 0.4rem 0;
            transition: 0.3s;
        }
        .footer-grid a:hover {
            color: #f6c445;
            padding-left: 5px;
        }
        .footer-grid .contact-info p { margin: 0.3rem 0; }
        .footer-grid .contact-info i {
            width: 25px;
            color: #f6c445;
        }
        .footer-bottom {
            border-top: 1px solid #1a4a3a;
            padding-top: 1.5rem;
            text-align: center;
            font-size: 0.9rem;
            color: #7aaa9a;
        }

        /* ============================================================
           RESPONSIVE
           ============================================================ */
        @media (max-width: 1200px) {
            nav > ul { gap: 0.1rem; }
            nav > ul > li > a { font-size: 0.82rem; padding: 0.3rem 0.5rem; }
            .logo h1 { font-size: 1rem; }
        }

        @media (max-width: 992px) {
            .event-hero h2 { font-size: 2.2rem; }
            .featured-grid { grid-template-columns: 1fr; }
            .featured-side { display: grid; grid-template-columns: 1fr 1fr; }
            .event-grid { grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); }
            .upcoming-grid { grid-template-columns: 1fr 1fr; }
        }

        @media (max-width: 768px) {
            .top-bar .container { flex-direction: column; align-items: center; text-align: center; }
            .hamburger { display: block; }
            .header-flex { flex-wrap: wrap; }
            nav > ul {
                display: none;
                flex-direction: column !important;
                width: 100%;
                gap: 0;
                background: rgba(255, 255, 255, 0.98);
                backdrop-filter: blur(12px);
                padding: 0.5rem 0;
                margin-top: 1rem;
                border-radius: 16px;
                box-shadow: 0 8px 40px rgba(10, 76, 58, 0.12);
            }
            nav > ul.open { display: flex; }
            nav > ul > li { width: 100%; }
            nav > ul > li > a { padding: 0.7rem 1.5rem; border-radius: 0; white-space: normal; font-size: 0.95rem; }
            nav > ul > li > a.nav-cta { margin: 0.5rem 1rem; text-align: center; justify-content: center; }
            .dropdown-menu {
                position: static;
                box-shadow: none;
                border: none;
                border-radius: 0;
                padding: 0;
                opacity: 1;
                visibility: visible;
                transform: none;
                background: #f0f7f4;
                margin: 0 0.5rem;
                display: none;
                min-width: auto;
                backdrop-filter: none;
            }
            .dropdown-menu.show { display: block; }
            .dropdown-menu li a { padding: 0.5rem 1.5rem 0.5rem 2.5rem; border-left: none; }
            .dropdown-menu li a:hover { border-left: none; background: #dcece4; }
            .search-form {
                margin-left: 0;
                width: calc(100% - 2rem);
                margin: 0 1rem;
                border-radius: 10px;
            }
            .search-form input { width: 100%; padding: 0.5rem; }
            .search-form input:focus { width: 100%; }

            .event-hero { padding: 3rem 0; }
            .event-hero h2 { font-size: 1.8rem; }
            .event-hero .subtitle { font-size: 1rem; }
            .event-hero .search-form input[type="text"] { min-width: 100%; }
            .event-hero .search-form button { width: 100%; justify-content: center; }
            .filter-tabs a { font-size: 0.8rem; padding: 0.3rem 1rem; }

            .featured-side { grid-template-columns: 1fr; }
            .featured-main .featured-content { padding: 1.2rem; }
            .featured-main h3 { font-size: 1.2rem; }
            .upcoming-grid { grid-template-columns: 1fr; }

            .event-grid { grid-template-columns: 1fr; }
            .event-list-section .section-header { flex-direction: column; align-items: flex-start; }
            .pagination a, .pagination span { padding: 0.4rem 0.8rem; font-size: 0.85rem; min-width: 36px; }

            .cta-section h3 { font-size: 1.8rem; }
        }

        @media (max-width: 480px) {
            .logo h1 { font-size: 0.9rem; }
            .logo span { font-size: 0.6rem; }
            .logo-image { width: 45px; height: 45px; }

            .event-hero h2 { font-size: 1.5rem; }
            .event-hero .subtitle { font-size: 0.9rem; }
            .filter-tabs a { font-size: 0.75rem; padding: 0.25rem 0.8rem; }
            .filter-tabs { gap: 0.3rem; }

            .featured-main h3 { font-size: 1rem; }
            .featured-main .excerpt { font-size: 0.85rem; }
            .featured-item { padding: 1rem; }
            .featured-item h4 { font-size: 0.9rem; }
            .upcoming-card { padding: 1rem; }
            .upcoming-card h3 { font-size: 0.95rem; }

            .event-card .event-image { height: 180px; }
            .event-card .event-body { padding: 1rem; }
            .event-card h3 { font-size: 1rem; }

            .pagination a, .pagination span { padding: 0.3rem 0.6rem; font-size: 0.8rem; min-width: 32px; }
            .pagination .page-info { font-size: 0.75rem; padding: 0.3rem 0.6rem; }
        }
    </style>
</head>
<body>
    <!-- ===== TOP BAR ===== -->
    <div class="top-bar">
        <div class="container">
            <div>
                <i class="fas fa-map-marker-alt"></i> เลขที่ 190 ถ.เกษตรขันต์ อ.เทพา จ.สงขลา 90150
            </div>
            <div>
                <i class="fas fa-phone-alt"></i> สายด่วนฉุกเฉิน: <span class="emergency">(074) 376-296</span>
                <a href="#"><i class="fab fa-facebook-square"></i></a>
                <a href="#"><i class="fab fa-line"></i></a>
                <a href="#"><i class="fab fa-youtube"></i></a>
            </div>
        </div>
    </div>

    <!-- ===== HEADER ===== -->
    <header>
        <div class="container header-flex">
            <div class="logo">
                <img src="<?php echo BASE_URL; ?>/img/logo.jpg" alt="สำนักงานสาธารณสุขอำเภอเทพา" class="logo-image">
                <div>
                    <h1>สำนักงานสาธารณสุขอำเภอเทพา</h1>
                    <span>Thepha District Public Health Office</span>
                </div>
            </div>
            <button class="hamburger" id="menuToggle" aria-label="เมนู">
                <i class="fas fa-bars"></i>
            </button>
            <nav>
                <ul id="navMenu">
                    <?php echo buildMenuHTML($pdo, 0, 'main'); ?>
                    <li class="dropdown-trigger">
                        <?php if ($logged_in): ?>
                        <a href="#" class="dropdown-toggle nav-cta user-cta">
                            <span class="user-cta-inner">
                                <span class="avatar-sm"><?php echo htmlspecialchars(mb_substr($user_name,0,1,'UTF-8'), ENT_QUOTES, 'UTF-8'); ?></span>
                                <span class="user-text"><?php echo htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8'); ?></span>
                            </span>
                            <i class="fas fa-chevron-down"></i>
                            <span class="session-timer" id="sessionTimer">15:00</span>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-right user-dropdown">
                            <li class="dropdown-user-card">
                                <div class="user-card-left">
                                    <div class="avatar-lg"><?php echo htmlspecialchars(mb_substr($user_name,0,1,'UTF-8'), ENT_QUOTES, 'UTF-8'); ?></div>
                                </div>
                                <div class="user-card-right">
                                    <div class="name"><?php echo htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="email"><?php echo htmlspecialchars($user_email, ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="meta"><?php echo $user_role ? 'บทบาท: '.htmlspecialchars($user_role, ENT_QUOTES, 'UTF-8') : ''; ?> <?php echo $user_hosp ? ' | หน่วยงาน: '.htmlspecialchars($user_hosp, ENT_QUOTES, 'UTF-8') : ''; ?></div>
                                </div>
                            </li>
                            <li class="divider"></li>
                            <li><a href="<?php echo BASE_PATH; ?>/profile.php"><i class="fas fa-user-circle"></i> ดูโปรไฟล์</a></li>
                            <li><a href="<?php echo BASE_PATH; ?>/page/admin/main_admin.php"><i class="fas fa-cog"></i> ตั้งค่าระบบ</a></li>
                            <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php"><i class="fas fa-calendar-alt"></i> จัดการกิจกรรม</a></li>
                            <li class="divider"></li>
                            <li><a href="<?php echo BASE_PATH; ?>/logout.php" class="logout-link"><i class="fas fa-sign-out-alt"></i> ออกจากระบบ</a></li>
                        </ul>
                        <?php else: ?>
                        <a href="<?php echo BASE_PATH; ?>/login.php" class="nav-cta">
                            <i class="fas fa-sign-in-alt"></i> ลงชื่อเข้าใช้งาน
                        </a>
                        <?php endif; ?>
                    </li>
                    <li style="display: flex; align-items: center; list-style: none;">
                        <form class="search-form" action="<?php echo BASE_PATH; ?>/page/event/event_main.php" method="GET" role="search">
                            <input type="text" name="q" placeholder="ค้นหากิจกรรม..." value="<?php echo htmlspecialchars($search_query, ENT_QUOTES, 'UTF-8'); ?>" aria-label="ค้นหา">
                            <button type="submit"><i class="fas fa-search"></i></button>
                        </form>
                    </li>
                </ul>
            </nav>
        </div>
    </header>

    <!-- ===== EVENT HERO SECTION ===== -->
    <section class="event-hero">
        <div class="container">
            <h2><i class="fas fa-calendar-alt"></i> กิจกรรมและปฏิทิน</h2>
            <p class="subtitle">ติดตามกิจกรรม อบรม สัมมนา และประชุมจากสำนักงานสาธารณสุขอำเภอเทพา อำเภอเทพา จังหวัดสงขลา</p>
            
            <form class="search-form" method="GET" action="<?php echo BASE_PATH; ?>/page/event/event_main.php">
                <input type="text" name="q" placeholder="ค้นหากิจกรรม..." value="<?php echo htmlspecialchars($search_query, ENT_QUOTES, 'UTF-8'); ?>">
                <button type="submit"><i class="fas fa-search"></i> ค้นหา</button>
            </form>

            <div class="filter-tabs">
                <a href="<?php echo BASE_PATH; ?>/page/event/event_main.php" <?php echo empty($category_filter) ? 'class="active"' : ''; ?>>
                    <i class="fas fa-calendar-check"></i> ทั้งหมด <span class="badge-count"><?php echo $total_results; ?></span>
                </a>
                <?php foreach ($category_list as $cat): 
                    try {
                        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM web_events WHERE category_id = :cat_id AND status = 'published'");
                        $countStmt->execute(['cat_id' => $cat['id']]);
                        $cat_count = $countStmt->fetchColumn();
                    } catch (PDOException $e) {
                        $cat_count = 0;
                    }
                ?>
                    <a href="<?php echo BASE_PATH; ?>/page/event/event_main.php?category=<?php echo $cat['id']; ?>" <?php echo ($category_filter == $cat['id']) ? 'class="active"' : ''; ?>>
                        <i class="fas fa-tag"></i> <?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?>
                        <span class="badge-count"><?php echo $cat_count; ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- ===== UPCOMING EVENTS ===== -->
    <?php if (!empty($upcoming_events) && empty($search_query) && $category_filter == 0): ?>
    <section class="upcoming-events">
        <div class="container">
            <div class="section-title">
                <i class="fas fa-clock"></i> กิจกรรมที่กำลังจะมาถึง
                <span style="font-size:0.8rem;font-weight:400;color:#5a7a6a;margin-left:0.5rem;">(อย่าพลาด!)</span>
            </div>
            <div class="upcoming-grid">
                <?php foreach ($upcoming_events as $event): ?>
                <div class="upcoming-card">
                    <div class="date-badge">
                        <i class="fas fa-calendar-day"></i> <?php echo formatThaiDate($event['event_date']); ?>
                    </div>
                    <h3><a href="<?php echo BASE_PATH; ?>/page/event/event_detail.php?id=<?php echo $event['id']; ?>"><?php echo htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8'); ?></a></h3>
                    <?php if (!empty($event['event_location'])): ?>
                        <div class="event-location">
                            <i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($event['event_location'], ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                    <?php endif; ?>
                    <a href="<?php echo BASE_PATH; ?>/page/event/event_detail.php?id=<?php echo $event['id']; ?>" class="read-more">ดูรายละเอียด →</a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- ===== FEATURED EVENTS ===== -->
    <?php if (!empty($featured_events) && empty($search_query) && $category_filter == 0): ?>
    <section class="featured-events">
        <div class="container">
            <div class="section-title">
                <i class="fas fa-star"></i> กิจกรรมเด่น
                <span style="font-size:0.8rem;font-weight:400;color:#5a7a6a;margin-left:0.5rem;">(ล่าสุด)</span>
            </div>
            <div class="featured-grid">
                <?php 
                $main_featured = array_shift($featured_events);
                $side_featured = $featured_events;
                ?>
                <?php if ($main_featured): ?>
                <div class="featured-main">
                    <div class="featured-content">
                        <span class="event-badge">
                            <i class="fas fa-tag"></i> <?php echo htmlspecialchars($main_featured['category_name'] ?? 'กิจกรรม', ENT_QUOTES, 'UTF-8'); ?>
                            <?php if ($main_featured['attachment_count'] > 0): ?>
                                <i class="fas fa-paperclip" style="margin-left:0.5rem;"></i>
                            <?php endif; ?>
                        </span>
                        <?php if (!empty($main_featured['event_date'])): ?>
                            <span class="event-date-badge">
                                <i class="fas fa-calendar-day"></i> <?php echo date('d/m/Y', strtotime($main_featured['event_date'])); ?>
                            </span>
                        <?php endif; ?>
                        <h3><a href="<?php echo BASE_PATH; ?>/page/event/event_detail.php?id=<?php echo $main_featured['id']; ?>"><?php echo htmlspecialchars($main_featured['title'], ENT_QUOTES, 'UTF-8'); ?></a></h3>
                        <p class="excerpt"><?php echo htmlspecialchars(truncateText($main_featured['content'], 200), ENT_QUOTES, 'UTF-8'); ?></p>
                        <div class="event-meta">
                            <?php if (!empty($main_featured['event_date'])): ?>
                                <span class="date"><i class="fas fa-calendar-alt"></i> <?php echo formatThaiDate($main_featured['event_date']); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($main_featured['event_location'])): ?>
                                <span class="location"><i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($main_featured['event_location'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                            <span><i class="far fa-eye"></i> <?php echo intval($main_featured['views'] ?? 0); ?> ครั้ง</span>
                            <a href="<?php echo BASE_PATH; ?>/page/event/event_detail.php?id=<?php echo $main_featured['id']; ?>" class="read-more">ดูรายละเอียด →</a>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!empty($side_featured)): ?>
                <div class="featured-side">
                    <?php foreach ($side_featured as $idx => $event): ?>
                    <div class="featured-item">
                        <span class="event-badge"><?php echo htmlspecialchars($event['category_name'] ?? 'กิจกรรม', ENT_QUOTES, 'UTF-8'); ?></span>
                        <h4><a href="<?php echo BASE_PATH; ?>/page/event/event_detail.php?id=<?php echo $event['id']; ?>"><?php echo htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8'); ?></a></h4>
                        <div class="event-meta">
                            <?php if (!empty($event['event_date'])): ?>
                                <span><i class="fas fa-calendar-alt"></i> <?php echo date('d/m/Y', strtotime($event['event_date'])); ?></span>
                            <?php endif; ?>
                            <a href="<?php echo BASE_PATH; ?>/page/event/event_detail.php?id=<?php echo $event['id']; ?>" class="read-more">ดูรายละเอียด →</a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- ===== EVENT LIST SECTION ===== -->
    <section class="event-list-section">
        <div class="container">
            <div class="section-header">
                <h2>
                    <?php 
                    if ($search_performed) {
                        echo '<i class="fas fa-search" style="margin-right:0.5rem;"></i> ผลการค้นหา';
                    } elseif ($category_filter > 0) {
                        $cat_name = '';
                        foreach ($category_list as $cat) {
                            if ($cat['id'] == $category_filter) {
                                $cat_name = $cat['name'];
                                break;
                            }
                        }
                        echo '<i class="fas fa-tag" style="margin-right:0.5rem;"></i> กิจกรรมหมวดหมู่: ' . htmlspecialchars($cat_name, ENT_QUOTES, 'UTF-8');
                    } else {
                        echo '<i class="fas fa-calendar-alt" style="margin-right:0.5rem;"></i> กิจกรรมทั้งหมด';
                    }
                    ?>
                </h2>
                <span class="result-count"><i class="fas fa-list"></i> พบ <?php echo $total_results; ?> รายการ</span>
            </div>

            <?php if (empty($search_results)): ?>
                <div class="no-results">
                    <i class="fas fa-calendar-times"></i>
                    <h3><?php echo $search_performed ? 'ไม่พบกิจกรรมที่ค้นหา' : 'ยังไม่มีกิจกรรมในขณะนี้'; ?></h3>
                    <p><?php echo $search_performed ? 'ลองค้นหาด้วยคำอื่น หรือเลือกหมวดหมู่อื่น' : 'กรุณาติดตามกิจกรรมในภายหลัง'; ?></p>
                    <?php if ($search_performed || $category_filter > 0): ?>
                        <a href="<?php echo BASE_PATH; ?>/page/event/event_main.php" class="btn-back"><i class="fas fa-arrow-left"></i> ดูกิจกรรมทั้งหมด</a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="event-grid">
                    <?php foreach ($search_results as $event): 
                        $img_url = getImageUrl($event['image'] ?? '');
                    ?>
                    <div class="event-card">
                        <div class="event-image">
                            <?php if (!empty($event['image']) && $img_url && file_exists($_SERVER['DOCUMENT_ROOT'] . $img_url)): ?>
                                <img src="<?php echo htmlspecialchars($img_url, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy">
                            <?php else: ?>
                                <i class="fas fa-calendar-alt"></i>
                            <?php endif; ?>
                        </div>
                        <div class="event-body">
                            <span class="event-badge">
                                <i class="fas fa-tag"></i> <?php echo htmlspecialchars($event['category_name'] ?? 'กิจกรรม', ENT_QUOTES, 'UTF-8'); ?>
                                <?php if ($event['attachment_count'] > 0): ?>
                                    <i class="fas fa-paperclip" style="margin-left:0.3rem;"></i>
                                <?php endif; ?>
                            </span>
                            <?php if (!empty($event['event_date'])): ?>
                                <div class="event-date">
                                    <i class="fas fa-calendar-day"></i> <?php echo formatThaiDate($event['event_date']); ?>
                                </div>
                            <?php endif; ?>
                            <h3><a href="<?php echo BASE_PATH; ?>/page/event/event_detail.php?id=<?php echo $event['id']; ?>"><?php echo htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8'); ?></a></h3>
                            <?php if (!empty($event['event_location'])): ?>
                                <div class="event-location">
                                    <i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($event['event_location'], ENT_QUOTES, 'UTF-8'); ?>
                                </div>
                            <?php endif; ?>
                            <p class="event-excerpt"><?php echo htmlspecialchars(truncateText($event['content'], 150), ENT_QUOTES, 'UTF-8'); ?></p>
                            <div class="event-meta">
                                <span><i class="far fa-eye"></i> <?php echo intval($event['views'] ?? 0); ?> ครั้ง</span>
                                <?php if (!empty($event['created_by'])): ?>
                                    <span><i class="far fa-user"></i> <?php echo htmlspecialchars($event['created_by'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php endif; ?>
                                <a href="<?php echo BASE_PATH; ?>/page/event/event_detail.php?id=<?php echo $event['id']; ?>" class="read-more">ดูรายละเอียด →</a>
                            </div>
                            <?php if (!empty($event['link_url'])): ?>
                                <div class="event-link-external">
                                    <a href="<?php echo htmlspecialchars($event['link_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">
                                        <i class="fas fa-external-link-alt"></i> ลิงก์ภายนอก
                                    </a>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($attachments[$event['id']])): ?>
                                <div class="event-attachments">
                                    <?php foreach ($attachments[$event['id']] as $att): 
                                        $att_url = getImageUrl($att['file_path']);
                                    ?>
                                        <a href="<?php echo htmlspecialchars($att_url, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">
                                            <i class="fas <?php echo $att['is_image'] ? 'fa-image' : 'fa-paperclip'; ?>"></i>
                                            <?php echo htmlspecialchars($att['original_name'] ?? $att['filename'], ENT_QUOTES, 'UTF-8'); ?>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- ===== PAGINATION ===== -->
                <?php if ($total_pages > 1): ?>
                <div class="pagination">
                    <?php if ($page > 1): ?>
                        <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page - 1])); ?>"><i class="fas fa-chevron-left"></i> ก่อนหน้า</a>
                    <?php else: ?>
                        <span class="disabled"><i class="fas fa-chevron-left"></i> ก่อนหน้า</span>
                    <?php endif; ?>

                    <span class="page-info">หน้า <?php echo $page; ?> จาก <?php echo $total_pages; ?></span>

                    <?php
                    $start_page = max(1, $page - 2);
                    $end_page = min($total_pages, $page + 2);
                    if ($start_page > 1) {
                        echo '<a href="?' . http_build_query(array_merge($_GET, ['page' => 1])) . '">1</a>';
                        if ($start_page > 2) echo '<span>...</span>';
                    }
                    for ($i = $start_page; $i <= $end_page; $i++) {
                        $active = ($i == $page) ? 'active' : '';
                        echo '<a href="?' . http_build_query(array_merge($_GET, ['page' => $i])) . '" class="' . $active . '">' . $i . '</a>';
                    }
                    if ($end_page < $total_pages) {
                        if ($end_page < $total_pages - 1) echo '<span>...</span>';
                        echo '<a href="?' . http_build_query(array_merge($_GET, ['page' => $total_pages])) . '">' . $total_pages . '</a>';
                    }
                    ?>

                    <?php if ($page < $total_pages): ?>
                        <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page + 1])); ?>">ถัดไป <i class="fas fa-chevron-right"></i></a>
                    <?php else: ?>
                        <span class="disabled">ถัดไป <i class="fas fa-chevron-right"></i></span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>

    <!-- ===== CTA SECTION ===== -->
    <section class="cta-section">
        <div class="container">
            <h3><i class="fas fa-handshake"></i> สนใจเข้าร่วมกิจกรรม?</h3>
            <p>ติดต่อสอบถามข้อมูลเพิ่มเติมเกี่ยวกับกิจกรรม อบรม และสัมมนาจากสำนักงานสาธารณสุขอำเภอเทพา</p>
            <div class="btn-group">
                <a href="tel:074376296" class="btn btn-primary"><i class="fas fa-phone-alt"></i> โทร: (074) 376-296</a>
                <a href="#" class="btn btn-outline"><i class="fas fa-envelope"></i> ติดต่อสอบถาม</a>
            </div>
        </div>
    </section>

    <!-- ===== FOOTER ===== -->
    <footer>
        <div class="container">
            <div class="footer-grid">
                <div class="contact-info">
                    <h4><i class="fas fa-hospital" style="margin-right:8px;"></i>สำนักงานสาธารณสุขอำเภอเทพา</h4>
                    <p><i class="fas fa-map-marker-alt"></i> เลขที่ 190 ถ.เกษตรขันต์ อ.เทพา จ.สงขลา 90150</p>
                    <p><i class="fas fa-phone-alt"></i> โทร: (074) 376-296</p>
                    <p><i class="fas fa-phone-alt"></i> ฉุกเฉิน: (074) 376-296</p>
                    <p><i class="fas fa-envelope"></i> admin@thephadho.moph.go.th</p>
                </div>
                <div>
                    <h4><i class="fas fa-link" style="margin-right:8px;"></i>ลิงก์ด่วน</h4>
                    <a href="#"><i class="fas fa-chevron-right"></i> บริการของเรา</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> กิจกรรมทั้งหมด</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> เอกสารดาวน์โหลด</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> คำถามที่พบบ่อย</a>
                </div>
                <div>
                    <h4><i class="fas fa-calendar-check" style="margin-right:8px;"></i>ปฏิทินกิจกรรม</h4>
                    <a href="#"><i class="fas fa-chevron-right"></i> กิจกรรมล่าสุด</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> กิจกรรมที่กำลังจะมาถึง</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> ผลการดำเนินงาน</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> รายงานประจำปี</a>
                </div>
                <div>
                    <h4><i class="fas fa-share-alt" style="margin-right:8px;"></i>ติดตามเรา</h4>
                    <a href="#"><i class="fab fa-facebook-square"></i> Facebook</a>
                    <a href="#"><i class="fab fa-line"></i> Line Official</a>
                    <a href="#"><i class="fab fa-youtube"></i> YouTube</a>
                    <a href="#"><i class="fab fa-tiktok"></i> TikTok</a>
                </div>
            </div>
            <div class="footer-bottom">
                &copy; 2568 สำนักงานสาธารณสุขอำเภอเทพา | ออกแบบและพัฒนาเพื่อชุมชนสุขภาพดี
            </div>
        </div>
    </footer>

    <!-- ============================================================
    JAVASCRIPT
    ============================================================ -->
    <script>
        (function(){
            var canAccess = <?php echo $can_access ? 'true' : 'false'; ?>;
            var loginSuccess = <?php echo $login_success ? 'true' : 'false'; ?>;
            var visitorAlert = <?php echo $visitor_alert ? 'true' : 'false'; ?>;

            if (loginSuccess) {
                Swal.fire({
                    icon: 'success',
                    title: 'เข้าสู่ระบบสำเร็จ',
                    text: 'ยินดีต้อนรับสู่ระบบ',
                    timer: 3000,
                    timerProgressBar: true,
                    confirmButtonColor: '#1a7a5a',
                    confirmButtonText: 'ตกลง'
                });
            }

            if (visitorAlert) {
                Swal.fire({
                    icon: 'info',
                    title: 'สถานะผู้มาเยือน',
                    text: 'คุณยังไม่ได้ลงทะเบียนใช้งาน กรุณาติดต่อผู้ดูแลระบบ',
                    confirmButtonColor: '#1a7a5a',
                    confirmButtonText: 'ตกลง'
                });
            }

            // ===== DROPDOWN MENU =====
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
                        }, 100);
                    }
                });
            });

            document.addEventListener('click', function(e) {
                if (!e.target.closest('.dropdown-trigger')) {
                    document.querySelectorAll('.dropdown-menu.show').forEach(m => m.classList.remove('show'));
                }
            });

            // ===== TOGGLE MOBILE MENU =====
            const menuToggle = document.getElementById('menuToggle');
            const navMenu = document.getElementById('navMenu');

            menuToggle.addEventListener('click', function() {
                navMenu.classList.toggle('open');
                const icon = this.querySelector('i');
                if (navMenu.classList.contains('open')) {
                    icon.classList.remove('fa-bars');
                    icon.classList.add('fa-times');
                } else {
                    icon.classList.remove('fa-times');
                    icon.classList.add('fa-bars');
                }
            });

            document.querySelectorAll('#navMenu a').forEach(link => {
                link.addEventListener('click', function() {
                    if (window.innerWidth <= 768) {
                        if (!this.classList.contains('dropdown-toggle')) {
                            navMenu.classList.remove('open');
                            const icon = menuToggle.querySelector('i');
                            icon.classList.remove('fa-times');
                            icon.classList.add('fa-bars');
                        }
                    }
                });
            });

            // ยืนยันการออกจากระบบด้วย SweetAlert2
            const logoutLink = document.querySelector('a.logout-link');
            if (logoutLink) {
                logoutLink.addEventListener('click', function(e) {
                    e.preventDefault();
                    Swal.fire({
                        icon: 'question',
                        title: 'ยืนยันการออกจากระบบ',
                        text: 'คุณต้องการออกจากระบบใช่หรือไม่?',
                        showCancelButton: true,
                        confirmButtonColor: '#1a7a5a',
                        cancelButtonColor: '#b91c1c',
                        confirmButtonText: 'ออกจากระบบ',
                        cancelButtonText: 'ยกเลิก'
                    }).then((result) => {
                        if (result.isConfirmed) {
                            window.location.href = logoutLink.getAttribute('href');
                        }
                    });
                });
            }

            // นาฬิกาจับเวลาถอยหลัง 15 นาที อัตโนมัติออกจากระบบ
            const sessionTimerEl = document.getElementById('sessionTimer');
            if (sessionTimerEl) {
                let remaining = 15 * 60; // 15 นาทีในหน่วยวินาที
                const logoutUrl = logoutLink ? logoutLink.getAttribute('href') : 'logout.php';

                function formatTime(sec) {
                    const m = Math.floor(sec / 60);
                    const s = sec % 60;
                    return (m < 10 ? '0' + m : m) + ':' + (s < 10 ? '0' + s : s);
                }

                function tick() {
                    remaining--;
                    if (remaining <= 0) {
                        clearInterval(sessionInterval);
                        sessionTimerEl.textContent = '00:00';
                        Swal.fire({
                            icon: 'info',
                            title: 'ออกจากระบบอัตโนมัติ',
                            text: 'เซสชันหมดอายุ ระบบได้ออกจากระบบให้อัตโนมัติ',
                            confirmButtonColor: '#1a7a5a',
                            confirmButtonText: 'ตกลง'
                        }).then(() => {
                            window.location.href = logoutUrl;
                        });
                        return;
                    }
                    sessionTimerEl.textContent = formatTime(remaining);
                    // เตือนเมื่อเหลือ 1 นาที
                    if (remaining === 60) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'ใกล้หมดเวลาเซสชัน',
                            text: 'จะออกจากระบบอัตโนมัติในอีก 1 นาที',
                            timer: 5000,
                            timerProgressBar: true,
                            confirmButtonColor: '#1a7a5a',
                            confirmButtonText: 'ตกลง'
                        });
                    }
                }

                sessionTimerEl.textContent = formatTime(remaining);
                const sessionInterval = setInterval(tick, 1000);
            }

            if (!canAccess) {
                document.addEventListener('click', function(e) {
                    const link = e.target.closest('a');
                    if (!link) return;

                    const href = link.getAttribute('href');
                    if (!href || href === '#') return;
                    if (href === 'logout.php' || href === 'login.php') return;
                    if (link.classList.contains('nav-cta') && (href === 'login.php' || href === 'logout.php')) return;
                    if (link.classList.contains('dropdown-toggle')) return;

                    if (link.closest('.event-card') || link.closest('.featured-main') || link.closest('.featured-item') || link.closest('.upcoming-card')) return;
                    if (link.closest('.pagination')) return;

                    e.preventDefault();
                    e.stopPropagation();

                    Swal.fire({
                        icon: 'warning',
                        title: 'ไม่สามารถเข้าถึงได้',
                        text: 'ท่านยังไม่ได้ลงทะเบียนใช้งาน หรือไม่มีสิทธิ์เข้าถึงหน้านี้',
                        confirmButtonColor: '#1a7a5a',
                        confirmButtonText: 'ตกลง'
                    });
                }, true);
            }

            console.log('✅ event_main.php - ระบบกิจกรรมแบบมืออาชีพ พร้อมใช้งาน');
            console.log('📅 ดึงข้อมูลจากตาราง web_events และ web_event_attachments');
            console.log('🖼️ ไฟล์รูปภาพจาก img/events/');
        })();
    </script>
</body>
</html>