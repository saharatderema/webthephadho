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
// โหลด Header
// ============================================================
require_once '../../header.php';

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
// ดึงหมวดหมู่ทั้งหมด
// ============================================================
try {
    $stmt = $pdo->query("SELECT id, name FROM web_news_category ORDER BY name");
    $category_list = $stmt->fetchAll();
} catch (PDOException $e) {
    $category_list = [];
    error_log('Category fetch error: ' . $e->getMessage());
}

// ============================================================
// ดึงข่าวตามเงื่อนไข
// ============================================================
$sql = "SELECT n.*, c.name as category_name,
        (SELECT COUNT(*) FROM web_news_attachments WHERE news_id = n.id) as attachment_count
        FROM web_news n
        LEFT JOIN web_news_category c ON n.category_id = c.id
        WHERE n.status = 'published'";
$count_sql = "SELECT COUNT(*) FROM web_news n WHERE n.status = 'published'";
$params = [];

if (!empty($search_query)) {
    $search_performed = true;
    $sql .= " AND (n.title LIKE :search OR n.content LIKE :search OR c.name LIKE :search)";
    $count_sql .= " AND (n.title LIKE :search OR n.content LIKE :search)";
    // เพิ่ม LEFT JOIN สำหรับค้นหาหมวดหมู่ใน count_sql
    $count_sql = "SELECT COUNT(*) FROM web_news n 
                  LEFT JOIN web_news_category c ON n.category_id = c.id 
                  WHERE n.status = 'published' 
                  AND (n.title LIKE :search OR n.content LIKE :search OR c.name LIKE :search)";
    $params[':search'] = '%' . $search_query . '%';
}

if ($category_filter > 0) {
    $sql .= " AND n.category_id = :category";
    $count_sql .= " AND n.category_id = :category";
    $params[':category'] = $category_filter;
}

$sql .= " ORDER BY n.created_at DESC, n.id DESC LIMIT :offset, :per_page";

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
    error_log('News fetch error: ' . $e->getMessage());
}

// ============================================================
// ดึงข่าวเด่น (Featured) – 3 รายการล่าสุด
// ============================================================
$featured_news = [];
try {
    $stmt = $pdo->query("
        SELECT n.*, c.name as category_name,
        (SELECT COUNT(*) FROM web_news_attachments WHERE news_id = n.id) as attachment_count
        FROM web_news n
        LEFT JOIN web_news_category c ON n.category_id = c.id
        WHERE n.status = 'published'
        ORDER BY n.created_at DESC, n.id DESC
        LIMIT 3
    ");
    $featured_news = $stmt->fetchAll();
} catch (PDOException $e) {
    $featured_news = [];
    error_log('Featured news fetch error: ' . $e->getMessage());
}

// ============================================================
// ดึงไฟล์แนบสำหรับข่าวแต่ละรายการ
// ============================================================
$attachments = [];
if (!empty($search_results)) {
    $news_ids = array_column($search_results, 'id');
    if (!empty($news_ids)) {
        $placeholders = implode(',', array_fill(0, count($news_ids), '?'));
        try {
            $stmt = $pdo->prepare("SELECT * FROM web_news_attachments WHERE news_id IN ($placeholders) ORDER BY id");
            $stmt->execute($news_ids);
            $all_attachments = $stmt->fetchAll();
            foreach ($all_attachments as $att) {
                $attachments[$att['news_id']][] = $att;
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
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ข่าวสารและประกาศ - สำนักงานสาธารณสุขอำเภอเทพา</title>

    <!-- SEO Meta Tags -->
    <meta name="description" content="ติดตามข่าวสาร กิจกรรม และประกาศสำคัญจากสำนักงานสาธารณสุขอำเภอเทพา อำเภอเทพา จังหวัดสงขลา">
    <meta name="keywords" content="สสอ.เทพา, ข่าวสาร, ประกาศ, กิจกรรม, สำนักงานสาธารณสุขอำเภอเทพา, โรงพยาบาลส่งเสริมสุขภาพ">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="https://thephadho.com/page/news/new_main.php">

    <!-- Open Graph -->
    <meta property="og:title" content="ข่าวสารและประกาศ - สำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:description" content="ติดตามข่าวสาร กิจกรรม และประกาศสำคัญจากสำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:url" content="https://thephadho.com/page/news/new_main.php">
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
           CSS – ระบบข่าวสารแบบมืออาชีพ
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
           NEWS HERO SECTION
           ============================================================ */
        .news-hero {
            background: linear-gradient(135deg, #0a4c3a 0%, #1a7a5a 40%, #2a9a7a 100%);
            padding: 4rem 0;
            color: white;
            margin-bottom: 2rem;
            position: relative;
            overflow: hidden;
        }
        .news-hero::before {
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
        .news-hero::after {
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
        .news-hero .container { position: relative; z-index: 1; }
        .news-hero h2 {
            font-size: 2.8rem;
            font-weight: 800;
            margin-bottom: 0.5rem;
        }
        .news-hero h2 i { color: #f6c445; margin-right: 0.8rem; }
        .news-hero .subtitle {
            font-size: 1.15rem;
            opacity: 0.9;
            margin-bottom: 1.5rem;
            max-width: 600px;
        }
        .news-hero .search-form {
            display: flex;
            gap: 0.5rem;
            flex-wrap: wrap;
            max-width: 700px;
            background: transparent;
            padding: 0;
            border: none;
            box-shadow: none;
        }
        .news-hero .search-form input[type="text"] {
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
        .news-hero .search-form input[type="text"]:focus {
            box-shadow: 0 4px 30px rgba(0, 0, 0, 0.15);
        }
        .news-hero .search-form button {
            padding: 0.9rem 2.5rem;
            border: none;
            border-radius: 50px;
            background: linear-gradient(135deg, #f6c445, #f8d76a);
            color: #0a4c3a;
            font-weight: 700;
            font-size: 1rem;
            cursor: pointer;
            transition: all 0.3s ease;
            font-family: 'Kanit', sans-serif;
            box-shadow: 0 4px 20px rgba(246, 196, 69, 0.3);
        }
        .news-hero .search-form button:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 35px rgba(246, 196, 69, 0.4);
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
            background: #f6c445;
            color: #0a4c3a;
            border-color: #f6c445;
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
           FEATURED NEWS SECTION
           ============================================================ */
        .featured-news {
            padding: 2.5rem 0;
            background: white;
            border-bottom: 1px solid rgba(26, 106, 74, 0.06);
        }
        .featured-news .section-title {
            font-size: 1.8rem;
            font-weight: 700;
            color: #0a4c3a;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.8rem;
        }
        .featured-news .section-title i { color: #f6c445; }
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
        .featured-main .news-badge {
            display: inline-block;
            background: #f6c445;
            color: #0a4c3a;
            padding: 0.2rem 1rem;
            border-radius: 30px;
            font-size: 0.7rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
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
        .featured-main .news-meta {
            display: flex;
            gap: 1.2rem;
            font-size: 0.8rem;
            color: #6a9a8a;
            flex-wrap: wrap;
        }
        .featured-main .news-meta i { margin-right: 4px; }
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
        .featured-item .news-badge {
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
        .featured-item .news-meta {
            font-size: 0.75rem;
            color: #6a9a8a;
        }
        .featured-item .news-meta i { margin-right: 4px; }
        .featured-item .read-more {
            color: #1a7a5a;
            font-weight: 600;
            font-size: 0.8rem;
            transition: 0.3s;
        }
        .featured-item .read-more:hover { color: #f6c445; }

        /* ============================================================
           NEWS LIST SECTION
           ============================================================ */
        .news-list-section {
            padding: 3rem 0 4rem;
        }
        .news-list-section .section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 2rem;
            flex-wrap: wrap;
            gap: 1rem;
        }
        .news-list-section .section-header h2 {
            font-size: 1.8rem;
            font-weight: 700;
            color: #0a4c3a;
        }
        .news-list-section .section-header .result-count {
            color: #5a7a6a;
            font-size: 0.95rem;
            background: white;
            padding: 0.3rem 1.2rem;
            border-radius: 30px;
            border: 1px solid rgba(26, 106, 74, 0.1);
        }
        .news-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(340px, 1fr));
            gap: 2rem;
        }
        .news-card {
            background: white;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 4px 25px rgba(10, 76, 58, 0.04);
            border: 1px solid rgba(26, 106, 74, 0.06);
            transition: all 0.3s ease;
        }
        .news-card:hover {
            transform: translateY(-6px);
            box-shadow: 0 20px 50px rgba(10, 76, 58, 0.08);
            border-color: #1a7a5a;
        }
        .news-card .news-image {
            width: 100%;
            height: 220px;
            background: linear-gradient(135deg, #c8e8dc, #8ac8b4);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 3rem;
            color: white;
            overflow: hidden;
            position: relative;
        }
        .news-card .news-image img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: 0.5s ease;
        }
        .news-card:hover .news-image img {
            transform: scale(1.05);
        }
        .news-card .news-image .image-overlay {
            position: absolute;
            top: 10px;
            left: 10px;
            display: flex;
            gap: 0.5rem;
        }
        .news-card .news-body { padding: 1.5rem; }
        .news-card .news-badge {
            display: inline-block;
            padding: 0.2rem 1rem;
            border-radius: 30px;
            font-size: 0.7rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #0a4c3a;
        }
        .news-card .news-badge.type-announcement { background: #fff3e0; color: #e67e22; }
        .news-card .news-badge.type-activity { background: #e8f5e9; color: #2e7d32; }
        .news-card .news-badge.type-general { background: #e3f2fd; color: #1565c0; }
        .news-card .news-badge.type-download { background: #fce4ec; color: #c62828; }
        .news-card .news-badge.pinned { background: #f6c445; color: #0a4c3a; }
        .news-card h3 {
            font-size: 1.15rem;
            color: #0a4c3a;
            margin-bottom: 0.5rem;
            line-height: 1.3;
        }
        .news-card h3 a:hover { color: #1a7a5a; }
        .news-card .news-excerpt {
            color: #4a7a6a;
            font-size: 0.9rem;
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
            margin-bottom: 1rem;
        }
        .news-card .news-meta {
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
        .news-card .news-meta i { margin-right: 4px; }
        .news-card .news-meta .read-more {
            color: #1a7a5a;
            font-weight: 600;
            transition: 0.3s;
        }
        .news-card .news-meta .read-more:hover { color: #f6c445; }
        .news-card .news-attachments {
            margin-top: 0.8rem;
            padding-top: 0.8rem;
            border-top: 1px solid rgba(26, 106, 74, 0.06);
        }
        .news-card .news-attachments a {
            display: inline-block;
            background: #f0f7f4;
            padding: 0.2rem 0.8rem;
            border-radius: 12px;
            font-size: 0.75rem;
            color: #1a7a5a;
            margin: 0.2rem 0.2rem 0 0;
            transition: 0.3s;
        }
        .news-card .news-attachments a:hover {
            background: #1a7a5a;
            color: white;
        }
        .news-card .news-link-external {
            margin-top: 0.5rem;
        }
        .news-card .news-link-external a {
            display: inline-block;
            background: #1a7a5a;
            color: white;
            padding: 0.2rem 0.8rem;
            border-radius: 12px;
            font-size: 0.75rem;
            transition: 0.3s;
        }
        .news-card .news-link-external a:hover {
            background: #0a4c3a;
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
            .news-hero h2 { font-size: 2.2rem; }
            .featured-grid { grid-template-columns: 1fr; }
            .featured-side { display: grid; grid-template-columns: 1fr 1fr; }
            .news-grid { grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); }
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

            .news-hero { padding: 3rem 0; }
            .news-hero h2 { font-size: 1.8rem; }
            .news-hero .subtitle { font-size: 1rem; }
            .news-hero .search-form input[type="text"] { min-width: 100%; }
            .news-hero .search-form button { width: 100%; justify-content: center; }
            .filter-tabs a { font-size: 0.8rem; padding: 0.3rem 1rem; }

            .featured-side { grid-template-columns: 1fr; }
            .featured-main .featured-content { padding: 1.2rem; }
            .featured-main h3 { font-size: 1.2rem; }

            .news-grid { grid-template-columns: 1fr; }
            .news-list-section .section-header { flex-direction: column; align-items: flex-start; }
            .pagination a, .pagination span { padding: 0.4rem 0.8rem; font-size: 0.85rem; min-width: 36px; }

            .cta-section h3 { font-size: 1.8rem; }
        }

        @media (max-width: 480px) {
            .logo h1 { font-size: 0.9rem; }
            .logo span { font-size: 0.6rem; }
            .logo-image { width: 45px; height: 45px; }

            .news-hero h2 { font-size: 1.5rem; }
            .news-hero .subtitle { font-size: 0.9rem; }
            .filter-tabs a { font-size: 0.75rem; padding: 0.25rem 0.8rem; }
            .filter-tabs { gap: 0.3rem; }

            .featured-main h3 { font-size: 1rem; }
            .featured-main .excerpt { font-size: 0.85rem; }
            .featured-item { padding: 1rem; }
            .featured-item h4 { font-size: 0.9rem; }

            .news-card .news-image { height: 180px; }
            .news-card .news-body { padding: 1rem; }
            .news-card h3 { font-size: 1rem; }

            .pagination a, .pagination span { padding: 0.3rem 0.6rem; font-size: 0.8rem; min-width: 32px; }
            .pagination .page-info { font-size: 0.75rem; padding: 0.3rem 0.6rem; }
        }
    </style>
</head>
<body>
    <!-- ===== TOP BAR ===== -->
    <?php // ส่วนนี้อาจต้องนำเข้าจากไฟล์อื่นหรือเป็นส่วนของ JavaScript ?>
    
    <!-- ===== NEWS HERO SECTION ===== -->
    <section class="news-hero">
        <div class="container">
            <h2><i class="fas fa-newspaper"></i> ข่าวสารและประกาศ</h2>
            <p class="subtitle">ติดตามข่าวสาร กิจกรรม และประกาศสำคัญจากสำนักงานสาธารณสุขอำเภอเทพา อำเภอเทพา จังหวัดสงขลา</p>
            
            <form class="search-form" method="GET" action="<?php echo BASE_PATH; ?>/page/news/new_main.php">
                <input type="text" name="q" placeholder="ค้นหาข่าวสาร..." value="<?php echo htmlspecialchars($search_query, ENT_QUOTES, 'UTF-8'); ?>">
                <button type="submit"><i class="fas fa-search"></i> ค้นหา</button>
            </form>

            <div class="filter-tabs">
                <a href="<?php echo BASE_PATH; ?>/page/news/new_main.php" <?php echo empty($category_filter) ? 'class="active"' : ''; ?>>
                    ทั้งหมด <span class="badge-count"><?php echo $total_results; ?></span>
                </a>
                <?php foreach ($category_list as $cat): 
                    // นับจำนวนข่าวในแต่ละหมวดหมู่
                    try {
                        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM web_news WHERE category_id = :cat_id AND status = 'published'");
                        $countStmt->execute(['cat_id' => $cat['id']]);
                        $cat_count = $countStmt->fetchColumn();
                    } catch (PDOException $e) {
                        $cat_count = 0;
                    }
                ?>
                    <a href="<?php echo BASE_PATH; ?>/page/news/new_main.php?category=<?php echo $cat['id']; ?>" <?php echo ($category_filter == $cat['id']) ? 'class="active"' : ''; ?>>
                        <?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?>
                        <span class="badge-count"><?php echo $cat_count; ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- ===== FEATURED NEWS ===== -->
    <?php if (!empty($featured_news) && empty($search_query) && $category_filter == 0): ?>
    <section class="featured-news">
        <div class="container">
            <div class="section-title">
                <i class="fas fa-star"></i> ข่าวเด่น
                <span style="font-size:0.8rem;font-weight:400;color:#5a7a6a;margin-left:0.5rem;">(ล่าสุด)</span>
            </div>
            <div class="featured-grid">
                <?php 
                $main_featured = array_shift($featured_news);
                $side_featured = $featured_news;
                ?>
                <?php if ($main_featured): ?>
                <div class="featured-main">
                    <div class="featured-content">
                        <span class="news-badge">
                            <?php echo htmlspecialchars($main_featured['category_name'] ?? 'ข่าว', ENT_QUOTES, 'UTF-8'); ?>
                            <?php if ($main_featured['attachment_count'] > 0): ?>
                                <i class="fas fa-paperclip" style="margin-left:0.5rem;"></i>
                            <?php endif; ?>
                        </span>
                        <h3><a href="<?php echo BASE_PATH; ?>/page/news/new_detail.php?id=<?php echo $main_featured['id']; ?>"><?php echo htmlspecialchars($main_featured['title'], ENT_QUOTES, 'UTF-8'); ?></a></h3>
                        <p class="excerpt"><?php echo htmlspecialchars(truncateText($main_featured['content'], 200), ENT_QUOTES, 'UTF-8'); ?></p>
                        <div class="news-meta">
                            <span><i class="far fa-calendar-alt"></i> <?php echo date('d/m/Y', strtotime($main_featured['created_at'])); ?></span>
                            <span><i class="far fa-eye"></i> <?php echo intval($main_featured['views'] ?? 0); ?> ครั้ง</span>
                            <?php if (!empty($main_featured['created_by'])): ?>
                                <span><i class="far fa-user"></i> <?php echo htmlspecialchars($main_featured['created_by'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                            <a href="<?php echo BASE_PATH; ?>/page/news/new_detail.php?id=<?php echo $main_featured['id']; ?>" class="read-more">อ่านเพิ่มเติม →</a>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!empty($side_featured)): ?>
                <div class="featured-side">
                    <?php foreach ($side_featured as $idx => $news): ?>
                    <div class="featured-item">
                        <span class="news-badge"><?php echo htmlspecialchars($news['category_name'] ?? 'ข่าว', ENT_QUOTES, 'UTF-8'); ?></span>
                        <h4><a href="<?php echo BASE_PATH; ?>/page/news/new_detail.php?id=<?php echo $news['id']; ?>"><?php echo htmlspecialchars($news['title'], ENT_QUOTES, 'UTF-8'); ?></a></h4>
                        <div class="news-meta">
                            <span><i class="far fa-calendar-alt"></i> <?php echo date('d/m/Y', strtotime($news['created_at'])); ?></span>
                            <a href="<?php echo BASE_PATH; ?>/page/news/new_detail.php?id=<?php echo $news['id']; ?>" class="read-more">อ่านเพิ่มเติม →</a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- ===== NEWS LIST SECTION ===== -->
    <section class="news-list-section">
        <div class="container">
            <div class="section-header">
                <h2>
                    <?php 
                    if ($search_performed) {
                        echo 'ผลการค้นหา';
                    } elseif ($category_filter > 0) {
                        $cat_name = '';
                        foreach ($category_list as $cat) {
                            if ($cat['id'] == $category_filter) {
                                $cat_name = $cat['name'];
                                break;
                            }
                        }
                        echo 'ข่าวหมวดหมู่: ' . htmlspecialchars($cat_name, ENT_QUOTES, 'UTF-8');
                    } else {
                        echo 'ข่าวสารทั้งหมด';
                    }
                    ?>
                </h2>
                <span class="result-count">พบ <?php echo $total_results; ?> รายการ</span>
            </div>

            <?php if (empty($search_results)): ?>
                <div class="no-results">
                    <i class="fas fa-inbox"></i>
                    <h3><?php echo $search_performed ? 'ไม่พบข่าวที่ค้นหา' : 'ยังไม่มีข่าวในขณะนี้'; ?></h3>
                    <p><?php echo $search_performed ? 'ลองค้นหาด้วยคำอื่น หรือเลือกหมวดหมู่อื่น' : 'กรุณาติดตามข่าวสารในภายหลัง'; ?></p>
                    <?php if ($search_performed || $category_filter > 0): ?>
                        <a href="<?php echo BASE_PATH; ?>/page/news/new_main.php" class="btn-back">ดูข่าวทั้งหมด</a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="news-grid">
                    <?php foreach ($search_results as $news): ?>
                    <div class="news-card">
                        <div class="news-image">
                            <?php if (!empty($news['image'])): ?>
                                <img src="<?php echo htmlspecialchars($news['image'], ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($news['title'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy">
                            <?php else: ?>
                                <i class="fas fa-newspaper"></i>
                            <?php endif; ?>
                        </div>
                        <div class="news-body">
                            <span class="news-badge">
                                <?php echo htmlspecialchars($news['category_name'] ?? 'ทั่วไป', ENT_QUOTES, 'UTF-8'); ?>
                                <?php if ($news['attachment_count'] > 0): ?>
                                    <i class="fas fa-paperclip" style="margin-left:0.3rem;"></i>
                                <?php endif; ?>
                            </span>
                            <h3><a href="<?php echo BASE_PATH; ?>/page/news/new_detail.php?id=<?php echo $news['id']; ?>"><?php echo htmlspecialchars($news['title'], ENT_QUOTES, 'UTF-8'); ?></a></h3>
                            <p class="news-excerpt"><?php echo htmlspecialchars(truncateText($news['content'], 150), ENT_QUOTES, 'UTF-8'); ?></p>
                            <div class="news-meta">
                                <span><i class="far fa-calendar-alt"></i> <?php echo date('d/m/Y', strtotime($news['created_at'])); ?></span>
                                <span><i class="far fa-eye"></i> <?php echo intval($news['views'] ?? 0); ?> ครั้ง</span>
                                <?php if (!empty($news['created_by'])): ?>
                                    <span><i class="far fa-user"></i> <?php echo htmlspecialchars($news['created_by'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php endif; ?>
                                <a href="<?php echo BASE_PATH; ?>/page/news/new_detail.php?id=<?php echo $news['id']; ?>" class="read-more">อ่านเพิ่มเติม →</a>
                            </div>
                            <?php if (!empty($news['link_url'])): ?>
                                <div class="news-link-external">
                                    <a href="<?php echo htmlspecialchars($news['link_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">
                                        <i class="fas fa-external-link-alt"></i> ลิงก์ภายนอก
                                    </a>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($attachments[$news['id']])): ?>
                                <div class="news-attachments">
                                    <?php foreach ($attachments[$news['id']] as $att): ?>
                                        <a href="<?php echo htmlspecialchars($att['file_path'] ?? '#', ENT_QUOTES, 'UTF-8'); ?>" <?php echo !empty($att['file_path']) ? 'target="_blank" rel="noopener noreferrer"' : ''; ?>>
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

            // ===== SMOOTH SCROLL =====
            document.querySelectorAll('a[href^="#"]').forEach(anchor => {
                anchor.addEventListener('click', function(e) {
                    const targetId = this.getAttribute('href');
                    if (targetId === '#') return;
                    const targetElement = document.querySelector(targetId);
                    if (targetElement) {
                        e.preventDefault();
                        targetElement.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }
                });
            });

            // ============================================================
            // ควบคุมการคลิกลิงก์ – ถ้าไม่มีสิทธิ์ (canAccess == false) ให้แจ้งเตือน
            // ============================================================
            if (!canAccess) {
                document.addEventListener('click', function(e) {
                    const link = e.target.closest('a');
                    if (!link) return;

                    const href = link.getAttribute('href');
                    if (!href || href === '#') return;
                    if (href === 'logout.php' || href === 'login.php') return;
                    if (link.classList.contains('nav-cta') && (href === 'login.php' || href === 'logout.php')) return;
                    if (link.classList.contains('dropdown-toggle')) return;

                    // ข้ามลิงก์ที่อยู่ในหมวดหมู่ข่าว (ไม่ intercept)
                    if (link.closest('.news-card') || link.closest('.featured-main') || link.closest('.featured-item')) return;
                    if (link.closest('.pagination')) return;
                    if (link.closest('.dropdown-menu')) return;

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
                            confirmButtonText: 'ตกลา'
                        });
                    }
                }

                sessionTimerEl.textContent = formatTime(remaining);
                const sessionInterval = setInterval(tick, 1000);
            }

            // ===== แสดงสถานะการโหลด =====
            console.log('✅ new_main.php - ระบบข่าวสารแบบมืออาชีพ พร้อมใช้งาน');
            console.log('📰 ดึงข้อมูลจากตาราง web_news และ web_news_attachments');
        })();
    </script>
</body>
</html>