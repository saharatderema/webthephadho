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
// รับ ID กิจกรรม
// ============================================================
$event_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if ($event_id <= 0) {
    header('Location: ' . BASE_PATH . '/page/event/event_main.php');
    exit;
}

// ============================================================
// ดึงข้อมูลกิจกรรม
// ============================================================
$event = null;
$attachments = [];
$related_events = [];

try {
    // ดึงข้อมูลกิจกรรมหลัก
    $stmt = $pdo->prepare("
        SELECT e.*, c.name as category_name 
        FROM web_events e
        LEFT JOIN web_event_category c ON e.category_id = c.id
        WHERE e.id = :id AND e.status = 'published'
        LIMIT 1
    ");
    $stmt->execute(['id' => $event_id]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$event) {
        header('Location: ' . BASE_PATH . '/page/event/event_main.php');
        exit;
    }

    // อัปเดตจำนวนการดู (views + 1)
    $updateStmt = $pdo->prepare("UPDATE web_events SET views = views + 1 WHERE id = :id");
    $updateStmt->execute(['id' => $event_id]);

    // ดึงไฟล์แนบ
    $stmt = $pdo->prepare("SELECT * FROM web_event_attachments WHERE event_id = :event_id ORDER BY id");
    $stmt->execute(['event_id' => $event_id]);
    $attachments = $stmt->fetchAll();

    // ดึงกิจกรรมที่เกี่ยวข้อง (หมวดหมู่เดียวกัน, ไม่รวมกิจกรรมปัจจุบัน, จำกัด 4 รายการ)
    $stmt = $pdo->prepare("
        SELECT e.*, c.name as category_name 
        FROM web_events e
        LEFT JOIN web_event_category c ON e.category_id = c.id
        WHERE e.category_id = :category_id 
        AND e.id != :current_id 
        AND e.status = 'published'
        ORDER BY e.event_date DESC, e.created_at DESC
        LIMIT 4
    ");
    $stmt->execute([
        'category_id' => $event['category_id'],
        'current_id' => $event_id
    ]);
    $related_events = $stmt->fetchAll();

} catch (PDOException $e) {
    error_log('Event detail fetch error: ' . $e->getMessage());
    header('Location: ' . BASE_PATH . '/page/event/event_main.php');
    exit;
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
// ฟังก์ชันจัดรูปแบบวันที่ภาษาไทย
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

function formatDate($date) {
    if (empty($date)) return '-';
    return date('d/m/Y H:i', strtotime($date));
}

// ============================================================
// ตัวแปรอื่นๆ
// ============================================================
$page_title = htmlspecialchars($event['title'] ?? 'กิจกรรม', ENT_QUOTES, 'UTF-8');
$meta_description = truncateText($event['content'] ?? '', 160);
$is_upcoming = !empty($event['event_date']) && strtotime($event['event_date']) > time();
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $page_title; ?> - สำนักงานสาธารณสุขอำเภอเทพา</title>

    <!-- SEO Meta Tags -->
    <meta name="description" content="<?php echo htmlspecialchars($meta_description, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="keywords" content="<?php echo htmlspecialchars($event['category_name'] ?? 'กิจกรรม', ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8'); ?>, กิจกรรม, สำนักงานสาธารณสุขอำเภอเทพา">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="<?php echo BASE_URL; ?>/page/event/event_detail.php?id=<?php echo $event_id; ?>">

    <!-- Open Graph -->
    <meta property="og:title" content="<?php echo $page_title; ?> - สำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:description" content="<?php echo htmlspecialchars($meta_description, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:url" content="<?php echo BASE_URL; ?>/page/event/event_detail.php?id=<?php echo $event_id; ?>">
    <meta property="og:type" content="article">
    <meta property="og:image" content="<?php echo !empty($event['image']) ? htmlspecialchars(getImageUrl($event['image']), ENT_QUOTES, 'UTF-8') : BASE_URL . '/img/og-image.jpg'; ?>">

    <!-- Twitter Card -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?php echo $page_title; ?>">
    <meta name="twitter:description" content="<?php echo htmlspecialchars($meta_description, ENT_QUOTES, 'UTF-8'); ?>">

    <!-- Google Fonts & Font Awesome -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>
        /* ============================================================
           CSS – ระบบแสดงรายละเอียดกิจกรรม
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
           EVENT DETAIL SECTION
           ============================================================ */
        .event-detail-section {
            padding: 3rem 0 4rem;
        }

        /* Breadcrumb */
        .breadcrumb {
            font-size: 0.85rem;
            color: #5a7a6a;
            margin-bottom: 2rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            flex-wrap: wrap;
        }
        .breadcrumb a {
            color: #1a7a5a;
            font-weight: 500;
            transition: 0.3s;
        }
        .breadcrumb a:hover {
            color: #f6c445;
        }
        .breadcrumb .separator {
            color: #b0d4c8;
            font-size: 0.6rem;
        }
        .breadcrumb .current {
            color: #0a4c3a;
            font-weight: 600;
        }

        /* Event Main Content */
        .event-detail-wrapper {
            display: grid;
            grid-template-columns: 3fr 1fr;
            gap: 2.5rem;
        }

        .event-detail-main {
            background: white;
            border-radius: 20px;
            padding: 2.5rem;
            box-shadow: 0 4px 25px rgba(10, 76, 58, 0.04);
            border: 1px solid rgba(26, 106, 74, 0.06);
        }

        .event-detail-main .event-header {
            margin-bottom: 1.5rem;
        }
        .event-detail-main .event-header .event-badge {
            display: inline-block;
            padding: 0.2rem 1rem;
            border-radius: 30px;
            font-size: 0.75rem;
            font-weight: 600;
            background: linear-gradient(135deg, #e8eaf6, #c5cae9);
            color: #1a237e;
            margin-bottom: 0.8rem;
        }
        .event-detail-main .event-header .event-badge.upcoming {
            background: linear-gradient(135deg, #fff3e0, #ffe0b2);
            color: #e65100;
        }
        .event-detail-main .event-header .event-badge.upcoming i {
            animation: pulse 1.5s infinite;
        }
        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.5; }
        }
        .event-detail-main .event-header h1 {
            font-size: 2rem;
            font-weight: 800;
            color: #0a4c3a;
            line-height: 1.3;
            margin-bottom: 0.8rem;
        }
        .event-detail-main .event-header .event-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 1.2rem;
            font-size: 0.85rem;
            color: #6a9a8a;
            border-bottom: 1px solid rgba(26, 106, 74, 0.06);
            padding-bottom: 1rem;
        }
        .event-detail-main .event-header .event-meta i {
            margin-right: 0.3rem;
        }
        .event-detail-main .event-header .event-meta .event-date i { color: #1a237e; }
        .event-detail-main .event-header .event-meta .event-location i { color: #ef5350; }

        /* Event Info Card */
        .event-info-card {
            background: linear-gradient(135deg, #e8eaf6, #f5f5ff);
            border-radius: 16px;
            padding: 1.5rem;
            margin: 1.5rem 0;
            border: 1px solid rgba(26, 35, 126, 0.1);
        }
        .event-info-card .info-item {
            display: flex;
            align-items: flex-start;
            gap: 1rem;
            padding: 0.8rem 0;
        }
        .event-info-card .info-item:not(:last-child) {
            border-bottom: 1px solid rgba(26, 35, 126, 0.08);
        }
        .event-info-card .info-item .info-icon {
            flex: 0 0 40px;
            height: 40px;
            background: white;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.1rem;
            color: #1a237e;
            box-shadow: 0 2px 8px rgba(26, 35, 126, 0.1);
        }
        .event-info-card .info-item .info-content {
            flex: 1;
        }
        .event-info-card .info-item .info-label {
            font-size: 0.75rem;
            color: #5c6bc0;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 0.2rem;
        }
        .event-info-card .info-item .info-value {
            font-size: 0.95rem;
            color: #1a237e;
            font-weight: 500;
        }

        .event-detail-main .event-image {
            margin: 1.5rem 0;
            border-radius: 16px;
            overflow: hidden;
            background: linear-gradient(135deg, #e8eaf6, #c5cae9);
            max-height: 500px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .event-detail-main .event-image img {
            width: 100%;
            height: auto;
            max-height: 500px;
            object-fit: cover;
        }
        .event-detail-main .event-image .no-image {
            padding: 4rem;
            font-size: 4rem;
            color: white;
        }

        .event-detail-main .event-content {
            font-size: 1.05rem;
            line-height: 1.9;
            color: #1a3a3a;
        }
        .event-detail-main .event-content p {
            margin-bottom: 1rem;
        }

        .event-detail-main .event-attachments {
            margin-top: 2rem;
            padding-top: 1.5rem;
            border-top: 1px solid rgba(26, 106, 74, 0.06);
        }
        .event-detail-main .event-attachments h4 {
            font-size: 1rem;
            font-weight: 600;
            color: #0a4c3a;
            margin-bottom: 0.8rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        .event-detail-main .event-attachments h4 i {
            color: #f6c445;
        }
        .event-detail-main .event-attachments .attachment-item {
            display: inline-block;
            background: #f0f7f4;
            padding: 0.4rem 1rem;
            border-radius: 12px;
            margin: 0.2rem 0.4rem 0.2rem 0;
            transition: 0.3s;
            font-size: 0.85rem;
            color: #1a7a5a;
        }
        .event-detail-main .event-attachments .attachment-item:hover {
            background: #1a7a5a;
            color: white;
        }

        .event-detail-main .event-link-external {
            margin-top: 1.5rem;
        }
        .event-detail-main .event-link-external a {
            display: inline-block;
            background: linear-gradient(135deg, #1a237e, #283593);
            color: white;
            padding: 0.5rem 1.5rem;
            border-radius: 30px;
            transition: 0.3s;
            font-weight: 600;
        }
        .event-detail-main .event-link-external a:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(26, 35, 126, 0.25);
        }

        /* Share Buttons */
        .event-share {
            margin-top: 2rem;
            padding-top: 1.5rem;
            border-top: 1px solid rgba(26, 106, 74, 0.06);
        }
        .event-share h4 {
            font-size: 0.95rem;
            font-weight: 600;
            color: #0a4c3a;
            margin-bottom: 0.8rem;
        }
        .event-share .share-buttons {
            display: flex;
            gap: 0.5rem;
            flex-wrap: wrap;
        }
        .event-share .share-buttons a,
        .event-share .share-buttons button {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.3rem 1rem;
            border-radius: 30px;
            color: white;
            font-size: 0.8rem;
            font-weight: 600;
            transition: 0.3s;
        }
        .event-share .share-buttons a:hover,
        .event-share .share-buttons button:hover {
            transform: translateY(-2px);
        }
        .event-share .share-buttons .share-facebook { background: #1877f2; }
        .event-share .share-buttons .share-line { background: #00c300; }
        .event-share .share-buttons .share-twitter { background: #000000; }
        .event-share .share-buttons .share-copy {
            background: #5a7a6a;
            cursor: pointer;
            border: none;
            font-family: 'Kanit', sans-serif;
        }
        .event-share .share-buttons .share-copy:hover {
            background: #0a4c3a;
        }

        /* ============================================================
           SIDEBAR
           ============================================================ */
        .event-sidebar {
            display: flex;
            flex-direction: column;
            gap: 2rem;
        }

        .sidebar-widget {
            background: white;
            border-radius: 16px;
            padding: 1.5rem;
            box-shadow: 0 4px 20px rgba(10, 76, 58, 0.04);
            border: 1px solid rgba(26, 106, 74, 0.06);
        }
        .sidebar-widget .widget-title {
            font-size: 1rem;
            font-weight: 700;
            color: #0a4c3a;
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            border-bottom: 2px solid rgba(26, 106, 74, 0.06);
            padding-bottom: 0.5rem;
        }
        .sidebar-widget .widget-title i {
            color: #f6c445;
        }

        /* Related Events */
        .related-item {
            display: flex;
            gap: 0.8rem;
            padding: 0.8rem 0;
            border-bottom: 1px solid rgba(26, 106, 74, 0.04);
        }
        .related-item:last-child {
            border-bottom: none;
        }
        .related-item .related-image {
            flex: 0 0 70px;
            height: 60px;
            border-radius: 8px;
            background: linear-gradient(135deg, #e8eaf6, #c5cae9);
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .related-item .related-image img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .related-item .related-image i {
            color: white;
            font-size: 1.5rem;
        }
        .related-item .related-content {
            flex: 1;
        }
        .related-item .related-content h5 {
            font-size: 0.85rem;
            font-weight: 600;
            color: #0a4c3a;
            line-height: 1.3;
            margin-bottom: 0.2rem;
        }
        .related-item .related-content h5 a:hover {
            color: #1a7a5a;
        }
        .related-item .related-content .related-date {
            font-size: 0.7rem;
            color: #6a9a8a;
        }

        /* Category List */
        .category-list {
            list-style: none;
            padding: 0;
        }
        .category-list li {
            padding: 0.4rem 0;
            border-bottom: 1px solid rgba(26, 106, 74, 0.04);
        }
        .category-list li:last-child {
            border-bottom: none;
        }
        .category-list li a {
            display: flex;
            justify-content: space-between;
            color: #1a4a3a;
            transition: 0.3s;
            font-size: 0.9rem;
        }
        .category-list li a:hover {
            color: #1a7a5a;
            padding-left: 5px;
        }
        .category-list li a .cat-count {
            background: #f0f7f4;
            padding: 0.1rem 0.6rem;
            border-radius: 20px;
            font-size: 0.7rem;
            color: #5a7a6a;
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
            .event-detail-wrapper {
                grid-template-columns: 1fr;
            }
            .event-detail-main { padding: 1.8rem; }
            .event-detail-main .event-header h1 { font-size: 1.6rem; }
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

            .event-detail-section { padding: 2rem 0; }
            .event-detail-main { padding: 1.2rem; }
            .event-detail-main .event-header h1 { font-size: 1.3rem; }
            .event-detail-main .event-content { font-size: 0.95rem; }
            .event-detail-main .event-image .no-image { padding: 2rem; font-size: 3rem; }

            .breadcrumb { font-size: 0.75rem; }
            .event-share .share-buttons a,
            .event-share .share-buttons button { font-size: 0.7rem; padding: 0.2rem 0.8rem; }
            .sidebar-widget { padding: 1rem; }
            .event-info-card { padding: 1rem; }
        }

        @media (max-width: 480px) {
            .logo h1 { font-size: 0.9rem; }
            .logo span { font-size: 0.6rem; }
            .logo-image { width: 45px; height: 45px; }

            .event-detail-main { padding: 1rem; }
            .event-detail-main .event-header h1 { font-size: 1.1rem; }
            .event-detail-main .event-content { font-size: 0.9rem; }
            .event-detail-main .event-image .no-image { padding: 1.5rem; font-size: 2.5rem; }
            .event-detail-main .event-header .event-meta { gap: 0.8rem; font-size: 0.75rem; flex-wrap: wrap; }
            .event-info-card .info-item { flex-direction: column; gap: 0.5rem; }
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
                            <input type="text" name="q" placeholder="ค้นหากิจกรรม..." value="" aria-label="ค้นหา">
                            <button type="submit"><i class="fas fa-search"></i></button>
                        </form>
                    </li>
                </ul>
            </nav>
        </div>
    </header>

    <!-- ===== EVENT DETAIL SECTION ===== -->
    <section class="event-detail-section">
        <div class="container">
            <!-- Breadcrumb -->
            <nav class="breadcrumb" aria-label="breadcrumb">
                <a href="<?php echo BASE_PATH; ?>/main.php"><i class="fas fa-home"></i> หน้าแรก</a>
                <span class="separator"><i class="fas fa-chevron-right"></i></span>
                <a href="<?php echo BASE_PATH; ?>/page/event/event_main.php">กิจกรรม</a>
                <span class="separator"><i class="fas fa-chevron-right"></i></span>
                <?php if (!empty($event['category_name'])): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/event/event_main.php?category=<?php echo $event['category_id']; ?>">
                        <?php echo htmlspecialchars($event['category_name'], ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                    <span class="separator"><i class="fas fa-chevron-right"></i></span>
                <?php endif; ?>
                <span class="current"><?php echo htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8'); ?></span>
            </nav>

            <div class="event-detail-wrapper">
                <!-- ===== MAIN CONTENT ===== -->
                <div class="event-detail-main">
                    <div class="event-header">
                        <span class="event-badge <?php echo $is_upcoming ? 'upcoming' : ''; ?>">
                            <?php if ($is_upcoming): ?>
                                <i class="fas fa-clock"></i> กำลังจะมาถึง
                            <?php else: ?>
                                <i class="fas fa-tag"></i> <?php echo htmlspecialchars($event['category_name'] ?? 'กิจกรรม', ENT_QUOTES, 'UTF-8'); ?>
                            <?php endif; ?>
                        </span>
                        <h1><?php echo htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8'); ?></h1>
                        <div class="event-meta">
                            <?php if (!empty($event['event_date'])): ?>
                                <span class="event-date"><i class="fas fa-calendar-alt"></i> <?php echo formatThaiDate($event['event_date']); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($event['event_location'])): ?>
                                <span class="event-location"><i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($event['event_location'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($event['created_by'])): ?>
                                <span><i class="far fa-user"></i> โดย <?php echo htmlspecialchars($event['created_by'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                            <span><i class="far fa-eye"></i> <?php echo intval($event['views'] ?? 0); ?> ครั้ง</span>
                        </div>
                    </div>

                    <!-- Event Info Card -->
                    <div class="event-info-card">
                        <?php if (!empty($event['event_date'])): ?>
                        <div class="info-item">
                            <div class="info-icon"><i class="fas fa-calendar-day"></i></div>
                            <div class="info-content">
                                <div class="info-label">วันที่จัดกิจกรรม</div>
                                <div class="info-value"><?php echo formatThaiDate($event['event_date']); ?></div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($event['event_location'])): ?>
                        <div class="info-item">
                            <div class="info-icon"><i class="fas fa-map-marker-alt"></i></div>
                            <div class="info-content">
                                <div class="info-label">สถานที่</div>
                                <div class="info-value"><?php echo htmlspecialchars($event['event_location'], ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <div class="info-item">
                            <div class="info-icon"><i class="fas fa-tag"></i></div>
                            <div class="info-content">
                                <div class="info-label">หมวดหมู่</div>
                                <div class="info-value"><?php echo htmlspecialchars($event['category_name'] ?? 'ไม่ระบุ', ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                        </div>
                        <?php if (!empty($event['created_by'])): ?>
                        <div class="info-item">
                            <div class="info-icon"><i class="fas fa-user-edit"></i></div>
                            <div class="info-content">
                                <div class="info-label">ผู้สร้างกิจกรรม</div>
                                <div class="info-value"><?php echo htmlspecialchars($event['created_by'], ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Image -->
                    <?php $cover_url = getImageUrl($event['image'] ?? ''); ?>
                    <div class="event-image">
                        <?php if ($cover_url && file_exists($_SERVER['DOCUMENT_ROOT'] . $cover_url)): ?>
                            <img src="<?php echo htmlspecialchars($cover_url, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy">
                        <?php else: ?>
                            <div class="no-image"><i class="fas fa-calendar-alt"></i></div>
                        <?php endif; ?>
                    </div>

                    <!-- Content -->
                    <div class="event-content">
                        <?php echo nl2br(htmlspecialchars($event['content'] ?? '', ENT_QUOTES, 'UTF-8')); ?>
                    </div>

                    <!-- External Link -->
                    <?php if (!empty($event['link_url'])): ?>
                        <div class="event-link-external">
                            <a href="<?php echo htmlspecialchars($event['link_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">
                                <i class="fas fa-external-link-alt"></i> ไปยังลิงก์ภายนอก
                            </a>
                        </div>
                    <?php endif; ?>

                    <!-- Attachments -->
                    <?php if (!empty($attachments)): ?>
                        <div class="event-attachments">
                            <h4><i class="fas fa-paperclip"></i> ไฟล์แนบ</h4>
                            <?php foreach ($attachments as $att): 
                                $att_url = getImageUrl($att['file_path']);
                                $att_exists = $att_url && file_exists($_SERVER['DOCUMENT_ROOT'] . $att_url);
                            ?>
                                <a href="<?php echo $att_exists ? htmlspecialchars($att_url, ENT_QUOTES, 'UTF-8') : '#'; ?>" class="attachment-item" <?php echo $att_exists ? 'target="_blank" rel="noopener noreferrer"' : ''; ?>>
                                    <i class="fas <?php echo $att['is_image'] ? 'fa-image' : 'fa-paperclip'; ?>"></i>
                                    <?php echo htmlspecialchars($att['original_name'] ?? $att['filename'], ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if (!empty($att['file_size'])): ?>
                                        (<?php echo round($att['file_size'] / 1024, 1); ?> KB)
                                    <?php endif; ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <!-- Share -->
                    <div class="event-share">
                        <h4><i class="fas fa-share-alt"></i> แชร์กิจกรรมนี้</h4>
                        <div class="share-buttons">
                            <?php 
                            $share_url = urlencode(BASE_URL . '/page/event/event_detail.php?id=' . $event_id);
                            $share_title = urlencode($event['title']);
                            ?>
                            <a href="https://www.facebook.com/sharer/sharer.php?u=<?php echo $share_url; ?>" target="_blank" class="share-facebook" rel="noopener">
                                <i class="fab fa-facebook-f"></i> Facebook
                            </a>
                            <a href="https://social-plugins.line.me/lineit/share?url=<?php echo $share_url; ?>" target="_blank" class="share-line" rel="noopener">
                                <i class="fab fa-line"></i> Line
                            </a>
                            <a href="https://twitter.com/intent/tweet?text=<?php echo $share_title; ?>&url=<?php echo $share_url; ?>" target="_blank" class="share-twitter" rel="noopener">
                                <i class="fab fa-x-twitter"></i> Twitter
                            </a>
                            <button class="share-copy" onclick="copyToClipboard('<?php echo BASE_URL; ?>/page/event/event_detail.php?id=<?php echo $event_id; ?>')">
                                <i class="fas fa-copy"></i> คัดลอกลิงก์
                            </button>
                        </div>
                    </div>
                </div>

                <!-- ===== SIDEBAR ===== -->
                <aside class="event-sidebar">
                    <?php if (!empty($related_events)): ?>
                    <div class="sidebar-widget">
                        <div class="widget-title">
                            <i class="fas fa-layer-group"></i> กิจกรรมที่เกี่ยวข้อง
                        </div>
                        <?php foreach ($related_events as $rel): 
                            $rel_img_url = getImageUrl($rel['image'] ?? '');
                            $rel_img_exists = $rel_img_url && file_exists($_SERVER['DOCUMENT_ROOT'] . $rel_img_url);
                        ?>
                            <div class="related-item">
                                <div class="related-image">
                                    <?php if ($rel_img_exists): ?>
                                        <img src="<?php echo htmlspecialchars($rel_img_url, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($rel['title'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy">
                                    <?php else: ?>
                                        <i class="fas fa-calendar-alt"></i>
                                    <?php endif; ?>
                                </div>
                                <div class="related-content">
                                    <h5><a href="<?php echo BASE_PATH; ?>/page/event/event_detail.php?id=<?php echo $rel['id']; ?>"><?php echo htmlspecialchars($rel['title'], ENT_QUOTES, 'UTF-8'); ?></a></h5>
                                    <?php if (!empty($rel['event_date'])): ?>
                                        <div class="related-date"><i class="far fa-calendar-alt"></i> <?php echo date('d/m/Y', strtotime($rel['event_date'])); ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <?php 
                    $cat_list = [];
                    try {
                        $stmt = $pdo->query("
                            SELECT c.id, c.name, COUNT(e.id) as total 
                            FROM web_event_category c
                            LEFT JOIN web_events e ON c.id = e.category_id AND e.status = 'published'
                            WHERE c.status = 'active'
                            GROUP BY c.id
                            ORDER BY c.name
                        ");
                        $cat_list = $stmt->fetchAll();
                    } catch (PDOException $e) {
                        $cat_list = [];
                    }
                    ?>
                    <?php if (!empty($cat_list)): ?>
                    <div class="sidebar-widget">
                        <div class="widget-title">
                            <i class="fas fa-tags"></i> หมวดหมู่กิจกรรม
                        </div>
                        <ul class="category-list">
                            <?php foreach ($cat_list as $cat): ?>
                                <li>
                                    <a href="<?php echo BASE_PATH; ?>/page/event/event_main.php?category=<?php echo $cat['id']; ?>">
                                        <?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?>
                                        <span class="cat-count"><?php echo $cat['total']; ?></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endif; ?>
                </aside>
            </div>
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

            // ============================================================
            // ฟังก์ชันคัดลอกลิงก์
            // ============================================================
            window.copyToClipboard = function(url) {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(url).then(function() {
                        Swal.fire({
                            icon: 'success',
                            title: 'คัดลอกลิงก์สำเร็จ',
                            text: 'ลิงก์กิจกรรมถูกคัดลอกไปยังคลิปบอร์ดแล้ว',
                            timer: 2000,
                            timerProgressBar: true,
                            confirmButtonColor: '#1a7a5a',
                            confirmButtonText: 'ตกลง'
                        });
                    }).catch(function() {
                        copyFallback(url);
                    });
                } else {
                    copyFallback(url);
                }
            };

            function copyFallback(url) {
                var textArea = document.createElement('textarea');
                textArea.value = url;
                document.body.appendChild(textArea);
                textArea.select();
                try {
                    document.execCommand('copy');
                    Swal.fire({
                        icon: 'success',
                        title: 'คัดลอกลิงก์สำเร็จ',
                        text: 'ลิงก์กิจกรรมถูกคัดลอกไปยังคลิปบอร์ดแล้ว',
                        timer: 2000,
                        timerProgressBar: true,
                        confirmButtonColor: '#1a7a5a',
                        confirmButtonText: 'ตกลง'
                    });
                } catch (err) {
                    Swal.fire({
                        icon: 'error',
                        title: 'ไม่สามารถคัดลอกได้',
                        text: 'กรุณาคัดลอกลิงก์ด้วยตนเอง: ' + url,
                        confirmButtonColor: '#1a7a5a',
                        confirmButtonText: 'ตกลง'
                    });
                }
                document.body.removeChild(textArea);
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

                    if (link.closest('.event-content') || link.closest('.event-header')) return;
                    if (link.closest('.share-buttons') || link.closest('.event-attachments')) return;
                    if (link.closest('.event-link-external')) return;
                    if (link.closest('.related-content') || link.closest('.category-list')) return;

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

            console.log('✅ event_detail.php - ระบบแสดงรายละเอียดกิจกรรม พร้อมใช้งาน');
            console.log('📅 กิจกรรม ID: <?php echo $event_id; ?>');
            console.log('🖼️ ไฟล์รูปภาพจาก img/events/');
        })();
    </script>
</body>
</html>