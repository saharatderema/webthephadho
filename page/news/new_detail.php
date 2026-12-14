<?php
session_start();

// โหลด Config และ Database
require_once '../../config/config.php';
require_once '../../config/db.php';

$pdo = getDBConnection();

// ============================================================
// ตรวจสอบสิทธิ์การเข้าถึง (เหมือน main.php)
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
// ฟังก์ชัน buildMenuHTML – เหมือน main.php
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
// รับ ID ข่าว
// ============================================================
$news_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if ($news_id <= 0) {
    // ถ้าไม่มี ID ให้ไปที่หน้าหลักข่าว
    header('Location: ' . BASE_PATH . '/page/news/new_main.php');
    exit;
}

// ============================================================
// ดึงข้อมูลข่าว
// ============================================================
$news = null;
$attachments = [];
$related_news = [];

try {
    // ดึงข้อมูลข่าวหลัก
    $stmt = $pdo->prepare("
        SELECT n.*, c.name as category_name 
        FROM web_news n
        LEFT JOIN web_news_category c ON n.category_id = c.id
        WHERE n.id = :id AND n.status = 'published'
        LIMIT 1
    ");
    $stmt->execute(['id' => $news_id]);
    $news = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$news) {
        // ถ้าไม่มีข่าว ให้ไปที่หน้าหลักข่าว
        header('Location: ' . BASE_PATH . '/page/news/new_main.php');
        exit;
    }

    // ✅ อัปเดตจำนวนการดู (views + 1)
    $updateStmt = $pdo->prepare("UPDATE web_news SET views = views + 1 WHERE id = :id");
    $updateStmt->execute(['id' => $news_id]);

    // ดึงไฟล์แนบ
    $stmt = $pdo->prepare("SELECT * FROM web_news_attachments WHERE news_id = :news_id ORDER BY id");
    $stmt->execute(['news_id' => $news_id]);
    $attachments = $stmt->fetchAll();

    // ดึงข่าวที่เกี่ยวข้อง (หมวดหมู่เดียวกัน, ไม่รวมข่าวปัจจุบัน, จำกัด 4 รายการ)
    $stmt = $pdo->prepare("
        SELECT n.*, c.name as category_name 
        FROM web_news n
        LEFT JOIN web_news_category c ON n.category_id = c.id
        WHERE n.category_id = :category_id 
        AND n.id != :current_id 
        AND n.status = 'published'
        ORDER BY n.created_at DESC, n.id DESC
        LIMIT 4
    ");
    $stmt->execute([
        'category_id' => $news['category_id'],
        'current_id' => $news_id
    ]);
    $related_news = $stmt->fetchAll();

} catch (PDOException $e) {
    error_log('News detail fetch error: ' . $e->getMessage());
    header('Location: ' . BASE_PATH . '/page/news/new_main.php');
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
// ฟังก์ชันจัดรูปแบบวันที่
// ============================================================
function formatDate($date) {
    return date('d/m/Y H:i', strtotime($date));
}

// ============================================================
// ตัวแปรอื่นๆ
// ============================================================
$page_title = htmlspecialchars($news['title'] ?? 'ข่าวสาร', ENT_QUOTES, 'UTF-8');
$meta_description = truncateText($news['content'] ?? '', 160);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $page_title; ?> - สำนักงานสาธารณสุขอำเภอเทพา</title>

    <!-- SEO Meta Tags -->
    <meta name="description" content="<?php echo htmlspecialchars($meta_description, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="keywords" content="<?php echo htmlspecialchars($news['category_name'] ?? 'ข่าวสาร', ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars($news['title'], ENT_QUOTES, 'UTF-8'); ?>, สำนักงานสาธารณสุขอำเภอเทพา">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="https://thephadho.com/page/news/new_detail.php?id=<?php echo $news_id; ?>">

    <!-- Open Graph -->
    <meta property="og:title" content="<?php echo $page_title; ?> - สำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:description" content="<?php echo htmlspecialchars($meta_description, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:url" content="https://thephadho.com/page/news/new_detail.php?id=<?php echo $news_id; ?>">
    <meta property="og:type" content="article">
    <meta property="og:image" content="<?php echo !empty($news['image']) ? htmlspecialchars($news['image'], ENT_QUOTES, 'UTF-8') : BASE_URL . '/img/og-image.jpg'; ?>">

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
           CSS – ใช้ร่วมกับ new_main.php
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
           NEWS DETAIL SECTION
           ============================================================ */
        .news-detail-section {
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

        /* News Main Content */
        .news-detail-wrapper {
            display: grid;
            grid-template-columns: 3fr 1fr;
            gap: 2.5rem;
        }

        .news-detail-main {
            background: white;
            border-radius: 20px;
            padding: 2.5rem;
            box-shadow: 0 4px 25px rgba(10, 76, 58, 0.04);
            border: 1px solid rgba(26, 106, 74, 0.06);
        }

        .news-detail-main .news-header {
            margin-bottom: 1.5rem;
        }
        .news-detail-main .news-header .news-badge {
            display: inline-block;
            padding: 0.2rem 1rem;
            border-radius: 30px;
            font-size: 0.75rem;
            font-weight: 600;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #0a4c3a;
            margin-bottom: 0.8rem;
        }
        .news-detail-main .news-header h1 {
            font-size: 2rem;
            font-weight: 800;
            color: #0a4c3a;
            line-height: 1.3;
            margin-bottom: 0.8rem;
        }
        .news-detail-main .news-header .news-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 1.2rem;
            font-size: 0.85rem;
            color: #6a9a8a;
            border-bottom: 1px solid rgba(26, 106, 74, 0.06);
            padding-bottom: 1rem;
        }
        .news-detail-main .news-header .news-meta i {
            margin-right: 0.3rem;
        }

        .news-detail-main .news-image {
            margin: 1.5rem 0;
            border-radius: 16px;
            overflow: hidden;
            background: linear-gradient(135deg, #c8e8dc, #8ac8b4);
            max-height: 500px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .news-detail-main .news-image img {
            width: 100%;
            height: auto;
            max-height: 500px;
            object-fit: cover;
        }
        .news-detail-main .news-image .no-image {
            padding: 4rem;
            font-size: 4rem;
            color: white;
        }

        .news-detail-main .news-content {
            font-size: 1.05rem;
            line-height: 1.9;
            color: #1a3a3a;
        }
        .news-detail-main .news-content p {
            margin-bottom: 1rem;
        }
        .news-detail-main .news-content img {
            max-width: 100%;
            height: auto;
            border-radius: 12px;
            margin: 1rem 0;
        }
        .news-detail-main .news-content ul,
        .news-detail-main .news-content ol {
            padding-left: 1.5rem;
            margin-bottom: 1rem;
        }

        .news-detail-main .news-attachments {
            margin-top: 2rem;
            padding-top: 1.5rem;
            border-top: 1px solid rgba(26, 106, 74, 0.06);
        }
        .news-detail-main .news-attachments h4 {
            font-size: 1rem;
            font-weight: 600;
            color: #0a4c3a;
            margin-bottom: 0.8rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        .news-detail-main .news-attachments h4 i {
            color: #f6c445;
        }
        .news-detail-main .news-attachments .attachment-item {
            display: inline-block;
            background: #f0f7f4;
            padding: 0.4rem 1rem;
            border-radius: 12px;
            margin: 0.2rem 0.4rem 0.2rem 0;
            transition: 0.3s;
            font-size: 0.85rem;
            color: #1a7a5a;
        }
        .news-detail-main .news-attachments .attachment-item:hover {
            background: #1a7a5a;
            color: white;
        }

        .news-detail-main .news-link-external {
            margin-top: 1.5rem;
        }
        .news-detail-main .news-link-external a {
            display: inline-block;
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            color: white;
            padding: 0.5rem 1.5rem;
            border-radius: 30px;
            transition: 0.3s;
            font-weight: 600;
        }
        .news-detail-main .news-link-external a:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(10, 76, 58, 0.25);
        }

        /* Share Buttons */
        .news-share {
            margin-top: 2rem;
            padding-top: 1.5rem;
            border-top: 1px solid rgba(26, 106, 74, 0.06);
        }
        .news-share h4 {
            font-size: 0.95rem;
            font-weight: 600;
            color: #0a4c3a;
            margin-bottom: 0.8rem;
        }
        .news-share .share-buttons {
            display: flex;
            gap: 0.5rem;
            flex-wrap: wrap;
        }
        .news-share .share-buttons a {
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
        .news-share .share-buttons a:hover {
            transform: translateY(-2px);
        }
        .news-share .share-buttons .share-facebook { background: #1877f2; }
        .news-share .share-buttons .share-line { background: #00c300; }
        .news-share .share-buttons .share-twitter { background: #000000; }
        .news-share .share-buttons .share-copy {
            background: #5a7a6a;
            cursor: pointer;
            border: none;
            font-family: 'Kanit', sans-serif;
        }
        .news-share .share-buttons .share-copy:hover {
            background: #0a4c3a;
        }

        /* ============================================================
           SIDEBAR
           ============================================================ */
        .news-sidebar {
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

        /* Related News */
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
            background: linear-gradient(135deg, #c8e8dc, #8ac8b4);
            overflow: hidden;
        }
        .related-item .related-image img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .related-item .related-image i {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            height: 100%;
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
            background: linear-gradient(135deg, #0a4c3a 0%, #1a7a5a 100%);
            color: white;
            text-align: center;
        }
        .cta-section h3 {
            font-size: 2.2rem;
            margin-bottom: 1rem;
        }
        .cta-section h3 i { color: #f6c445; margin-right: 0.8rem; }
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
            background: linear-gradient(135deg, #f6c445, #f8d76a);
            color: #0a4c3a;
            padding: 0.7rem 2.2rem;
            border-radius: 50px;
            font-weight: 700;
            border: none;
            cursor: pointer;
            transition: 0.3s;
            font-family: 'Kanit', sans-serif;
            font-size: 0.95rem;
            box-shadow: 0 4px 25px rgba(246, 196, 69, 0.3);
        }
        .cta-section .btn-primary:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 40px rgba(246, 196, 69, 0.4);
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
            color: #0a4c3a;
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
            .news-detail-wrapper {
                grid-template-columns: 1fr;
            }
            .news-detail-main { padding: 1.8rem; }
            .news-detail-main .news-header h1 { font-size: 1.6rem; }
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

            .news-detail-section { padding: 2rem 0; }
            .news-detail-main { padding: 1.2rem; }
            .news-detail-main .news-header h1 { font-size: 1.3rem; }
            .news-detail-main .news-content { font-size: 0.95rem; }
            .news-detail-main .news-image .no-image { padding: 2rem; font-size: 3rem; }

            .breadcrumb { font-size: 0.75rem; }
            .news-share .share-buttons a { font-size: 0.7rem; padding: 0.2rem 0.8rem; }
            .sidebar-widget { padding: 1rem; }
        }

        @media (max-width: 480px) {
            .logo h1 { font-size: 0.9rem; }
            .logo span { font-size: 0.6rem; }
            .logo-image { width: 45px; height: 45px; }

            .news-detail-main { padding: 1rem; }
            .news-detail-main .news-header h1 { font-size: 1.1rem; }
            .news-detail-main .news-content { font-size: 0.9rem; }
            .news-detail-main .news-image .no-image { padding: 1.5rem; font-size: 2.5rem; }
            .news-detail-main .news-header .news-meta { gap: 0.8rem; font-size: 0.75rem; flex-wrap: wrap; }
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
                            <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_news.php"><i class="fas fa-newspaper"></i> จัดการข่าว</a></li>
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
                        <form class="search-form" action="<?php echo BASE_PATH; ?>/page/news/new_main.php" method="GET" role="search">
                            <input type="text" name="q" placeholder="ค้นหาข่าว..." value="" aria-label="ค้นหา">
                            <button type="submit"><i class="fas fa-search"></i></button>
                        </form>
                    </li>
                </ul>
            </nav>
        </div>
    </header>

    <!-- ===== NEWS DETAIL SECTION ===== -->
    <section class="news-detail-section">
        <div class="container">
            <!-- Breadcrumb -->
            <nav class="breadcrumb" aria-label="breadcrumb">
                <a href="<?php echo BASE_PATH; ?>/main.php"><i class="fas fa-home"></i> หน้าแรก</a>
                <span class="separator"><i class="fas fa-chevron-right"></i></span>
                <a href="<?php echo BASE_PATH; ?>/page/news/new_main.php">ข่าวสาร</a>
                <span class="separator"><i class="fas fa-chevron-right"></i></span>
                <?php if (!empty($news['category_name'])): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/news/new_main.php?type=<?php echo urlencode($news['category_name']); ?>">
                        <?php echo htmlspecialchars($news['category_name'], ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                    <span class="separator"><i class="fas fa-chevron-right"></i></span>
                <?php endif; ?>
                <span class="current"><?php echo htmlspecialchars($news['title'], ENT_QUOTES, 'UTF-8'); ?></span>
            </nav>

            <div class="news-detail-wrapper">
                <!-- ===== MAIN CONTENT ===== -->
                <div class="news-detail-main">
                    <div class="news-header">
                        <span class="news-badge">
                            <?php echo htmlspecialchars($news['category_name'] ?? 'ทั่วไป', ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                        <h1><?php echo htmlspecialchars($news['title'], ENT_QUOTES, 'UTF-8'); ?></h1>
                        <div class="news-meta">
                            <span><i class="far fa-calendar-alt"></i> <?php echo formatDate($news['created_at']); ?></span>
                            <?php if (!empty($news['created_by'])): ?>
                                <span><i class="far fa-user"></i> โดย <?php echo htmlspecialchars($news['created_by'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                            <span><i class="far fa-eye"></i> <?php echo intval($news['views'] ?? 0); ?> ครั้ง</span>
                            <?php if (!empty($news['updated_at']) && $news['updated_at'] != $news['created_at']): ?>
                                <span><i class="far fa-edit"></i> แก้ไขล่าสุด: <?php echo formatDate($news['updated_at']); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Image -->
                    <div class="news-image">
                        <?php if (!empty($news['image'])): ?>
                            <img src="<?php echo htmlspecialchars($news['image'], ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($news['title'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy">
                        <?php else: ?>
                            <div class="no-image"><i class="fas fa-newspaper"></i></div>
                        <?php endif; ?>
                    </div>

                    <!-- Content -->
                    <div class="news-content">
                        <?php echo nl2br(htmlspecialchars($news['content'] ?? '', ENT_QUOTES, 'UTF-8')); ?>
                    </div>

                    <!-- External Link -->
                    <?php if (!empty($news['link_url'])): ?>
                        <div class="news-link-external">
                            <a href="<?php echo htmlspecialchars($news['link_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">
                                <i class="fas fa-external-link-alt"></i> ไปยังลิงก์ภายนอก
                            </a>
                        </div>
                    <?php endif; ?>

                    <!-- Attachments -->
                    <?php if (!empty($attachments)): ?>
                        <div class="news-attachments">
                            <h4><i class="fas fa-paperclip"></i> ไฟล์แนบ</h4>
                            <?php foreach ($attachments as $att): ?>
                                <a href="<?php echo htmlspecialchars($att['file_path'] ?? '#', ENT_QUOTES, 'UTF-8'); ?>" class="attachment-item" <?php echo !empty($att['file_path']) ? 'target="_blank" rel="noopener noreferrer"' : ''; ?>>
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
                    <div class="news-share">
                        <h4><i class="fas fa-share-alt"></i> แชร์ข่าวนี้</h4>
                        <div class="share-buttons">
                            <?php 
                            $share_url = urlencode(BASE_URL . '/page/news/new_detail.php?id=' . $news_id);
                            $share_title = urlencode($news['title']);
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
                            <button class="share-copy" onclick="copyToClipboard('<?php echo BASE_URL; ?>/page/news/new_detail.php?id=<?php echo $news_id; ?>')">
                                <i class="fas fa-copy"></i> คัดลอกลิงก์
                            </button>
                        </div>
                    </div>
                </div>

                <!-- ===== SIDEBAR ===== -->
                <aside class="news-sidebar">
                    <!-- Related News -->
                    <?php if (!empty($related_news)): ?>
                    <div class="sidebar-widget">
                        <div class="widget-title">
                            <i class="fas fa-layer-group"></i> ข่าวที่เกี่ยวข้อง
                        </div>
                        <?php foreach ($related_news as $rel): ?>
                            <div class="related-item">
                                <div class="related-image">
                                    <?php if (!empty($rel['image'])): ?>
                                        <img src="<?php echo htmlspecialchars($rel['image'], ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($rel['title'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy">
                                    <?php else: ?>
                                        <i class="fas fa-newspaper"></i>
                                    <?php endif; ?>
                                </div>
                                <div class="related-content">
                                    <h5><a href="<?php echo BASE_PATH; ?>/page/news/new_detail.php?id=<?php echo $rel['id']; ?>"><?php echo htmlspecialchars($rel['title'], ENT_QUOTES, 'UTF-8'); ?></a></h5>
                                    <div class="related-date"><i class="far fa-calendar-alt"></i> <?php echo date('d/m/Y', strtotime($rel['created_at'])); ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <!-- Categories -->
                    <?php 
                    // ดึงหมวดหมู่พร้อมจำนวนข่าว
                    $cat_list = [];
                    try {
                        $stmt = $pdo->query("
                            SELECT c.id, c.name, COUNT(n.id) as total 
                            FROM web_news_category c
                            LEFT JOIN web_news n ON c.id = n.category_id AND n.status = 'published'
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
                            <i class="fas fa-tags"></i> หมวดหมู่
                        </div>
                        <ul class="category-list">
                            <li><a href="<?php echo BASE_PATH; ?>/page/news/new_main.php">ทั้งหมด <span class="cat-count"><?php echo $total_results ?? 0; ?></span></a></li>
                            <?php foreach ($cat_list as $cat): ?>
                                <li>
                                    <a href="<?php echo BASE_PATH; ?>/page/news/new_main.php?category=<?php echo $cat['id']; ?>">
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
            <h3><i class="fas fa-phone-alt"></i> ต้องการความช่วยเหลือด่วน?</h3>
            <p>ทีมดูแลของเราพร้อมให้บริการ 24/7 สำหรับกรณีฉุกเฉิน การปรึกษาเร่งด่วน และการสนับสนุนผู้ป่วย</p>
            <div class="btn-group">
                <a href="tel:4065550120" class="btn btn-primary"><i class="fas fa-phone-alt"></i> สายด่วนฉุกเฉิน (406) 555-0120</a>
                <a href="#" class="btn btn-outline"><i class="fas fa-comment"></i> สอบถามข้อมูลทั่วไป</a>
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
                    <a href="#"><i class="fas fa-chevron-right"></i> ตารางแพทย์</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> เอกสารดาวน์โหลด</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> คำถามที่พบบ่อย</a>
                </div>
                <div>
                    <h4><i class="fas fa-user-injured" style="margin-right:8px;"></i>สำหรับผู้ป่วย</h4>
                    <a href="#"><i class="fas fa-chevron-right"></i> การนัดหมาย</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> สิทธิผู้ป่วย</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> คำแนะนำก่อนพบแพทย์</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> รีวิวและคำบอกเล่า</a>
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
            // ตัวแปรควบคุมสิทธิ์จาก PHP
            var canAccess = <?php echo $can_access ? 'true' : 'false'; ?>;
            var loginSuccess = <?php echo $login_success ? 'true' : 'false'; ?>;
            var visitorAlert = <?php echo $visitor_alert ? 'true' : 'false'; ?>;

            // ===== แจ้งเตือนเมื่อเข้าสู่ระบบสำเร็จ =====
            if (loginSuccess) {
                Swal.fire({
                    icon: 'success',
                    title: 'เข้าสู่ระบบสำเร็จ',
                    text: 'ยินดีต้อนรับสู่ระบบ OneCare+',
                    timer: 3000,
                    timerProgressBar: true,
                    confirmButtonColor: '#1a7a5a',
                    confirmButtonText: 'ตกลง'
                });
            }

            // ===== แจ้งเตือนผู้มาเยือน (visitor) =====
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

            // ============================================================
            // ฟังก์ชันคัดลอกลิงก์
            // ============================================================
            window.copyToClipboard = function(url) {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(url).then(function() {
                        Swal.fire({
                            icon: 'success',
                            title: 'คัดลอกลิงก์สำเร็จ',
                            text: 'ลิงก์ข่าวถูกคัดลอกไปยังคลิปบอร์ดแล้ว',
                            timer: 2000,
                            timerProgressBar: true,
                            confirmButtonColor: '#1a7a5a',
                            confirmButtonText: 'ตกลง'
                        });
                    }).catch(function() {
                        // Fallback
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
                        text: 'ลิงก์ข่าวถูกคัดลอกไปยังคลิปบอร์ดแล้ว',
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

            // ============================================================
            // ควบคุมการคลิกลิงก์ – ถ้าไม่มีสิทธิ์ (canAccess == false) ให้แจ้งเตือน
            // ============================================================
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

                    // ข้ามลิงก์ที่อยู่ในส่วนเนื้อหาข่าว (ไม่ intercept)
                    if (link.closest('.news-content') || link.closest('.news-header')) return;
                    if (link.closest('.share-buttons') || link.closest('.news-attachments')) return;
                    if (link.closest('.news-link-external')) return;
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

            console.log('✅ new_detail.php - ระบบแสดงรายละเอียดข่าวแบบมืออาชีพ พร้อมใช้งาน');
            console.log('📰 ข่าว ID: <?php echo $news_id; ?>');
        })();
    </script>
</body>
</html>