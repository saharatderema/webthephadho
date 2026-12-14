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
// รับค่าปีจาก URL
// ============================================================
$selected_year = isset($_GET['year']) ? intval($_GET['year']) : 0;
if ($selected_year == 0) {
    header('Location: ita_main.php');
    exit;
}

// ============================================================
// ดึงข้อมูลปีงบประมาณที่เลือก
// ============================================================
$year_info = null;
try {
    $stmt = $pdo->prepare("SELECT * FROM web_ita_fiscal_years WHERE year_code = :year");
    $stmt->execute([':year' => $selected_year]);
    $year_info = $stmt->fetch();
} catch (PDOException $e) {
    $year_info = null;
    error_log('ITA year fetch error: ' . $e->getMessage());
}

if (!$year_info) {
    header('Location: ita_main.php');
    exit;
}

// ============================================================
// ดึงข้อมูล ITA ทั้งหมดตามปีที่เลือก (สอดคล้องกับ admin_ita_link.php)
// ============================================================
$ita_structure = [];
$total_items = 0;
$completed_items = 0;
$progress_percentage = 0;

try {
    // ดึงโครงสร้าง ITA (เฉพาะที่มี is_active = 1)
    $stmt = $pdo->prepare("
        SELECT s.*,
            (SELECT COUNT(*) FROM web_ita_links l WHERE l.structure_id = s.id AND l.fiscal_year_id = :fiscal_year_id) as link_count
        FROM web_ita_structure s
        WHERE s.is_active = 1
        ORDER BY s.category_code, s.group_code, s.item_level, s.display_order
    ");
    $fiscal_year_id = (int)$year_info['id'];

    $stmt->execute([':fiscal_year_id' => $fiscal_year_id]);
    $ita_structure = $stmt->fetchAll();
    
    $total_items = count($ita_structure);
    
    $completed_items = 0;
    foreach ($ita_structure as $item) {
        if ($item['link_count'] > 0) {
            $completed_items++;
        }
    }
    
    $progress_percentage = $total_items > 0 ? round(($completed_items / $total_items) * 100) : 0;
    
    // ดึงลิงก์สำหรับแต่ละรายการ
    if (!empty($ita_structure)) {
        $structure_ids = array_column($ita_structure, 'id');
        $placeholders = implode(',', array_fill(0, count($structure_ids), '?'));
        $stmt = $pdo->prepare("
            SELECT l.*, 
                   s.category_code, 
                   s.group_code, 
                   s.item_text,
                   s.item_code,
                   y.year_name_th
            FROM web_ita_links l
            JOIN web_ita_structure s ON l.structure_id = s.id
            JOIN web_ita_fiscal_years y ON y.id = l.fiscal_year_id
            WHERE l.structure_id IN ($placeholders) AND l.fiscal_year_id = ?
            ORDER BY l.id DESC
        ");
        $params = array_merge($structure_ids, [$fiscal_year_id]);
        $stmt->execute($params);
        $links = $stmt->fetchAll();
        
        $link_map = [];
        foreach ($links as $link) {
            $link_map[$link['structure_id']][] = $link;
        }
        
        foreach ($ita_structure as &$item) {
            $item['links'] = $link_map[$item['id']] ?? [];
        }
    }
} catch (PDOException $e) {
    $ita_structure = [];
    error_log('ITA data fetch error: ' . $e->getMessage());
}

// ============================================================
// ฟังก์ชัน
// ============================================================
function getColorByCategory($category_code) {
    $colors = [
        'A' => '#1a237e',
        'B' => '#0d47a1',
        'C' => '#1565c0',
        'D' => '#1976d2',
        'E' => '#1e88e5',
        'F' => '#2196f3',
        'G' => '#42a5f5',
        'H' => '#64b5f6',
        'I' => '#90caf9',
    ];
    return $colors[$category_code] ?? '#1a237e';
}

function getCategoryName($category_code) {
    $names = [
        'A' => 'การปฏิบัติตามกฎหมาย',
        'B' => 'การป้องกันผลประโยชน์ทับซ้อน',
        'C' => 'การใช้ดุลยพินิจ',
        'D' => 'การบริหารทรัพยากรบุคคล',
        'E' => 'การบริหารงบประมาณ',
        'F' => 'การใช้จ่ายเงิน',
        'G' => 'การบริหารจัดการ',
        'H' => 'การรายงานผล',
        'I' => 'การมีส่วนร่วม',
    ];
    return $names[$category_code] ?? 'หมวดอื่นๆ';
}

function getCategoryIcon($category_code) {
    $icons = [
        'A' => 'fa-gavel',
        'B' => 'fa-handshake',
        'C' => 'fa-balance-scale',
        'D' => 'fa-users-cog',
        'E' => 'fa-coins',
        'F' => 'fa-money-bill-wave',
        'G' => 'fa-cogs',
        'H' => 'fa-file-alt',
        'I' => 'fa-users',
    ];
    return $icons[$category_code] ?? 'fa-folder';
}

?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ITA รายละเอียด ปี <?php echo $selected_year; ?> - สำนักงานสาธารณสุขอำเภอเทพา</title>

    <!-- SEO Meta Tags -->
    <meta name="description" content="ITA การประเมินคุณธรรมและความโปร่งใส ปี <?php echo $selected_year; ?> สำนักงานสาธารณสุขอำเภอเทพา">
    <meta name="keywords" content="สสอ.เทพา, ITA, การประเมินคุณธรรม, ความโปร่งใส, ปี <?php echo $selected_year; ?>">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="<?php echo BASE_URL; ?>/page/ita/ita_detail.php?year=<?php echo $selected_year; ?>">

    <!-- Open Graph -->
    <meta property="og:title" content="ITA รายละเอียด ปี <?php echo $selected_year; ?> - สำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:description" content="การประเมินคุณธรรมและความโปร่งใส ปี <?php echo $selected_year; ?> สำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:url" content="<?php echo BASE_URL; ?>/page/ita/ita_detail.php?year=<?php echo $selected_year; ?>">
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
           CSS – ITA Detail Page (สอดคล้องกับ admin_ita_link.php)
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

        .hamburger {
            display: none;
            font-size: 1.5rem;
            cursor: pointer;
            background: none;
            border: none;
            color: #0a4c3a;
        }

        /* ============================================================
           ITA DETAIL HERO
           ============================================================ */
        .ita-detail-hero {
            background: linear-gradient(135deg, #1a237e 0%, #283593 40%, #3949ab 100%);
            padding: 2.5rem 0;
            color: white;
            margin-bottom: 2rem;
            position: relative;
            overflow: hidden;
        }
        .ita-detail-hero::before {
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
        .ita-detail-hero .container { position: relative; z-index: 1; }
        .ita-detail-hero .breadcrumb {
            font-size: 0.85rem;
            opacity: 0.8;
            margin-bottom: 0.5rem;
        }
        .ita-detail-hero .breadcrumb a { color: #ffd54f; }
        .ita-detail-hero .breadcrumb a:hover { text-decoration: underline; }
        .ita-detail-hero h2 {
            font-size: 2.2rem;
            font-weight: 800;
        }
        .ita-detail-hero h2 i { color: #ffd54f; margin-right: 0.8rem; }
        .ita-detail-hero .subtitle {
            font-size: 1rem;
            opacity: 0.9;
            margin-top: 0.3rem;
        }
        .ita-detail-hero .year-meta {
            display: flex;
            gap: 2rem;
            flex-wrap: wrap;
            margin-top: 1rem;
            padding-top: 1rem;
            border-top: 1px solid rgba(255,255,255,0.1);
        }
        .ita-detail-hero .year-meta .meta-item {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 0.9rem;
            opacity: 0.9;
        }
        .ita-detail-hero .year-meta .meta-item i { color: #ffd54f; }

        /* ============================================================
           PROGRESS OVERVIEW
           ============================================================ */
        .progress-overview {
            background: white;
            border-radius: 16px;
            padding: 1.5rem 2rem;
            margin-bottom: 2rem;
            box-shadow: 0 2px 20px rgba(10, 76, 58, 0.04);
            border: 1px solid rgba(26, 106, 74, 0.06);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
        }
        .progress-overview .progress-info {
            display: flex;
            align-items: center;
            gap: 2rem;
            flex-wrap: wrap;
        }
        .progress-overview .progress-info .stat {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 0.95rem;
            color: #4a7a6a;
        }
        .progress-overview .progress-info .stat strong {
            color: #1a237e;
            font-size: 1.1rem;
        }
        .progress-overview .progress-info .stat i { color: #1a7a5a; }
        .progress-overview .progress-bar-large {
            width: 200px;
            height: 10px;
            background: #e8ecec;
            border-radius: 10px;
            overflow: hidden;
        }
        .progress-overview .progress-bar-large .fill {
            height: 100%;
            border-radius: 10px;
            background: linear-gradient(90deg, #1a7a5a, #2e7d32);
            transition: width 1s ease;
        }
        .progress-overview .progress-percent {
            font-size: 1.4rem;
            font-weight: 800;
            color: #1a237e;
            min-width: 60px;
            text-align: right;
        }
        .btn-back-main {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 0.5rem 1.5rem;
            border-radius: 30px;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #1a7a5a;
            font-weight: 600;
            font-size: 0.85rem;
            transition: 0.3s;
        }
        .btn-back-main:hover {
            background: linear-gradient(135deg, #1a7a5a, #0a4c3a);
            color: white;
            transform: translateY(-2px);
            box-shadow: 0 4px 20px rgba(26, 106, 74, 0.2);
        }

        /* ============================================================
           ITA CONTENT - ACCORDION
           ============================================================ */
        .ita-content-section {
            padding-bottom: 4rem;
        }
        .ita-accordion {
            display: flex;
            flex-direction: column;
            gap: 0.8rem;
        }
        .ita-category {
            background: white;
            border-radius: 16px;
            border: 1px solid rgba(26, 106, 74, 0.06);
            overflow: hidden;
            box-shadow: 0 2px 15px rgba(10, 76, 58, 0.03);
            transition: all 0.3s ease;
        }
        .ita-category:hover {
            box-shadow: 0 6px 30px rgba(10, 76, 58, 0.06);
        }
        .ita-category .category-header {
            padding: 1.2rem 1.8rem;
            cursor: pointer;
            display: flex;
            justify-content: space-between;
            align-items: center;
            transition: 0.3s;
            background: linear-gradient(135deg, #fafafa, #f5f5f5);
        }
        .ita-category .category-header:hover {
            background: linear-gradient(135deg, #f0f7f4, #e8f5f0);
        }
        .ita-category .category-header .category-title {
            display: flex;
            align-items: center;
            gap: 1rem;
            font-size: 1.1rem;
            font-weight: 600;
            color: #1a3a3a;
        }
        .ita-category .category-header .category-title i {
            font-size: 1.4rem;
            width: 40px;
            height: 40px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 10px;
            color: white;
        }
        .ita-category .category-header .category-stats {
            display: flex;
            align-items: center;
            gap: 1.5rem;
            font-size: 0.85rem;
            color: #5a7a6a;
        }
        .ita-category .category-header .category-stats .stat-item {
            display: flex;
            align-items: center;
            gap: 4px;
        }
        .ita-category .category-header .category-stats .stat-item i {
            color: #1a7a5a;
        }
        .ita-category .category-header .toggle-icon {
            font-size: 1.2rem;
            color: #8aae9e;
            transition: 0.3s;
        }
        .ita-category .category-header .toggle-icon.open {
            transform: rotate(180deg);
        }
        .ita-category .category-body {
            display: none;
            padding: 0 1.8rem 1.8rem;
            border-top: 1px solid rgba(26, 106, 74, 0.06);
        }
        .ita-category .category-body.open {
            display: block;
        }

        /* ============================================================
           ITEM LIST - สอดคล้องกับ admin_ita_link.php
           ============================================================ */
        .ita-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.8rem 0.5rem;
            border-bottom: 1px solid rgba(26, 106, 74, 0.04);
            transition: 0.3s;
            flex-wrap: wrap;
            gap: 0.8rem;
        }
        .ita-item:last-child {
            border-bottom: none;
        }
        .ita-item:hover {
            background: #f8fbfa;
            border-radius: 8px;
            padding-left: 1rem;
            padding-right: 1rem;
        }

        /* สไตล์เหมือน admin_ita_link.php */
        .ita-item.has-links {
            background: linear-gradient(135deg, #d9ffdf, #63ef78);
            border-color: #20c43d;
            box-shadow: 0 7px 18px rgba(25, 190, 55, 0.15);
        }
        .ita-item.has-links:hover {
            background: linear-gradient(135deg, #c8ffd0, #3de85a);
            border-color: #0cae2b;
        }
        .ita-item.has-links .item-text {
            color: #075d1b;
            font-weight: 600;
        }

        .ita-item.heading-item {
            border-left: 5px solid #20252d;
            background: linear-gradient(135deg, #fff, #f4f6f8);
        }
        .ita-item.heading-item .item-text {
            font-size: 1.1rem;
            font-weight: 700;
            color: #111827;
        }

        .ita-item .item-info {
            flex: 1;
            min-width: 200px;
        }
        .ita-item .item-info .item-code {
            font-size: 0.7rem;
            color: #8aae9e;
            font-weight: 600;
        }
        .ita-item .item-info .item-text {
            font-size: 0.95rem;
            color: #1a3a3a;
            font-weight: 500;
        }
        .ita-item .item-info .item-level {
            display: inline-block;
            font-size: 0.6rem;
            background: #e8ecec;
            padding: 0.1rem 0.5rem;
            border-radius: 10px;
            color: #5a7a6a;
            margin-left: 0.5rem;
        }
        .ita-item .item-info .item-meta {
            font-size: 0.7rem;
            color: #8aae9e;
            margin-top: 0.2rem;
        }
        .ita-item .item-info .item-meta i { margin-right: 2px; }

        /* ============================================================
           LINK ROW - สอดคล้องกับ admin_ita_link.php
           ============================================================ */
        .link-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-top: 8px;
            padding: 9px 11px;
            border-radius: 9px;
            background: #f4fbf5;
            border: 1px solid #c6e3c9;
            width: 100%;
        }
        .link-row a {
            color: #1769aa;
            overflow-wrap: anywhere;
        }
        .link-row .link-status {
            font-size: 0.6rem;
            padding: 0.1rem 0.5rem;
            border-radius: 10px;
            font-weight: 600;
        }
        .link-row .link-status.approved {
            background: #e8f5e9;
            color: #2e7d32;
        }
        .link-row .link-status.pending {
            background: #fff3e0;
            color: #e65100;
        }
        .link-row .link-version {
            font-size: 0.55rem;
            color: #8aae9e;
            background: #e8ecec;
            padding: 0.1rem 0.4rem;
            border-radius: 8px;
        }
        .link-row .link-meta {
            font-size: 0.7rem;
            color: #6c7a8a;
        }

        /* ============================================================
           ACTION BUTTONS - สอดคล้องกับ admin_ita_link.php
           ============================================================ */
        .ita-item .item-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            align-items: center;
        }

        /* ปุ่มสีเขียว - มีลิงก์แล้ว (เหมือน link-exists-badge ใน admin) */
        .btn-link-success {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 0.3rem 1rem;
            border-radius: 20px;
            background: #e8f5e9;
            color: #2e7d32;
            font-weight: 600;
            font-size: 0.8rem;
            border: 1px solid #a5d6a7;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
        }
        .btn-link-success:hover {
            background: #c8e6c9;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(46, 125, 50, 0.2);
        }
        .btn-link-success i {
            color: #43a047;
            font-size: 0.7rem;
        }

        /* ป้าย "ครบถ้วน" - เหมือนใน admin */
        .link-complete-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 0.2rem 0.8rem;
            border-radius: 20px;
            background: linear-gradient(135deg, #2e7d32, #43a047);
            color: #ffffff;
            font-weight: 700;
            font-size: 0.75rem;
            box-shadow: 0 2px 8px rgba(46, 125, 50, 0.3);
        }
        .link-complete-badge i {
            font-size: 0.7rem;
        }

        /* ปุ่มสีแดง - ยังไม่มีลิงก์ */
        .btn-link-danger {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 0.3rem 1rem;
            border-radius: 20px;
            background: #fce4ec;
            color: #c62828;
            font-weight: 600;
            font-size: 0.8rem;
            border: 1px solid #ef9a9a;
            cursor: not-allowed;
            opacity: 0.8;
        }
        .btn-link-danger i {
            font-size: 0.7rem;
            color: #c62828;
        }

        /* ปุ่มสำหรับหัวข้อหลัก */
        .btn-link-info {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 0.3rem 1rem;
            border-radius: 20px;
            background: #e8ecec;
            color: #5a7a6a;
            font-weight: 600;
            font-size: 0.8rem;
            border: 1px solid #d4dcdc;
            cursor: default;
        }
        .btn-link-info i {
            font-size: 0.7rem;
        }

        /* ============================================================
           NO DATA
           ============================================================ */
        .no-data {
            text-align: center;
            padding: 4rem 2rem;
            background: white;
            border-radius: 16px;
            border: 1px solid rgba(26, 106, 74, 0.06);
        }
        .no-data i {
            font-size: 4rem;
            color: #b0d4c8;
            margin-bottom: 1rem;
        }
        .no-data h3 {
            font-size: 1.5rem;
            color: #0a4c3a;
            margin-bottom: 0.5rem;
        }
        .no-data p {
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
            .ita-detail-hero h2 { font-size: 1.8rem; }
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

            .ita-detail-hero { padding: 2rem 0; }
            .ita-detail-hero h2 { font-size: 1.5rem; }
            .ita-detail-hero .year-meta { gap: 1rem; }

            .progress-overview {
                flex-direction: column;
                align-items: stretch;
                padding: 1rem;
            }
            .progress-overview .progress-info { gap: 1rem; }
            .progress-overview .progress-bar-large { width: 100%; }
            .progress-overview .progress-percent { text-align: left; }

            .ita-item {
                flex-direction: column;
                align-items: flex-start;
            }
            .ita-item .item-actions {
                width: 100%;
            }
            .link-row {
                flex-direction: column;
                align-items: flex-start;
            }
            .ita-category .category-header {
                flex-direction: column;
                align-items: flex-start;
                gap: 0.5rem;
                padding: 1rem;
            }
            .ita-category .category-header .category-stats {
                flex-wrap: wrap;
                gap: 0.5rem;
            }
            .ita-category .category-body {
                padding: 0 1rem 1rem;
            }

            .cta-section h3 { font-size: 1.8rem; }
        }

        @media (max-width: 480px) {
            .logo h1 { font-size: 0.9rem; }
            .logo span { font-size: 0.6rem; }
            .logo-image { width: 45px; height: 45px; }

            .ita-detail-hero h2 { font-size: 1.3rem; }
            .ita-detail-hero .subtitle { font-size: 0.85rem; }

            .ita-category .category-header .category-title { font-size: 0.95rem; }
            .ita-item .item-info .item-text { font-size: 0.85rem; }
            
            .btn-link-success,
            .btn-link-danger,
            .btn-link-info {
                font-size: 0.7rem;
                padding: 0.2rem 0.7rem;
            }
            .link-row { font-size: 0.75rem; padding: 6px 8px; }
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
                            <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_ita.php"><i class="fas fa-clipboard-check"></i> จัดการ ITA</a></li>
                            <li class="divider"></li>
                            <li><a href="<?php echo BASE_PATH; ?>/logout.php" class="logout-link"><i class="fas fa-sign-out-alt"></i> ออกจากระบบ</a></li>
                        </ul>
                        <?php else: ?>
                        <a href="<?php echo BASE_PATH; ?>/login.php" class="nav-cta">
                            <i class="fas fa-sign-in-alt"></i> ลงชื่อเข้าใช้งาน
                        </a>
                        <?php endif; ?>
                    </li>
                </ul>
            </nav>
        </div>
    </header>

    <!-- ===== ITA DETAIL HERO ===== -->
    <section class="ita-detail-hero">
        <div class="container">
            <div class="breadcrumb">
                <a href="<?php echo BASE_PATH; ?>/page/ita/ita_main.php"><i class="fas fa-home"></i> ITA</a>
                <span> / </span>
                <span>ปี <?php echo $selected_year; ?></span>
            </div>
            <h2><i class="fas fa-clipboard-list"></i> รายละเอียด ITA ปี <?php echo $selected_year; ?></h2>
            <p class="subtitle"><?php echo htmlspecialchars($year_info['year_name_th'] ?? 'ปีงบประมาณ ' . $selected_year, ENT_QUOTES, 'UTF-8'); ?></p>
            <div class="year-meta">
                <span class="meta-item">
                    <i class="fas fa-calendar-alt"></i>
                    <?php 
                    if (!empty($year_info['start_date']) && !empty($year_info['end_date'])) {
                        echo date('d/m/Y', strtotime($year_info['start_date'])) . ' - ' . date('d/m/Y', strtotime($year_info['end_date']));
                    } else {
                        echo 'ไม่ระบุช่วงเวลา';
                    }
                    ?>
                </span>
                <span class="meta-item">
                    <i class="fas <?php echo $year_info['is_closed'] ? 'fa-lock' : ($year_info['is_active'] ? 'fa-circle' : 'fa-clock'); ?>"></i>
                    <?php echo $year_info['is_closed'] ? 'ปิดการประเมิน' : ($year_info['is_active'] ? 'เปิดการประเมิน' : 'ยังไม่เปิด'); ?>
                </span>
                <span class="meta-item">
                    <i class="fas fa-list"></i>
                    <?php echo $total_items; ?> รายการ
                </span>
            </div>
        </div>
    </section>

    <!-- ===== PROGRESS OVERVIEW ===== -->
    <section class="progress-overview container">
        <div class="progress-info">
            <span class="stat">
                <i class="fas fa-check-circle" style="color:#4caf50;"></i>
                <strong><?php echo $completed_items; ?></strong> / <?php echo $total_items; ?> รายการ
            </span>
            <span class="stat">
                <i class="fas fa-percent" style="color:#1a237e;"></i>
                <strong><?php echo $progress_percentage; ?>%</strong> ความคืบหน้า
            </span>
        </div>
        <div style="display:flex;align-items:center;gap:1rem;flex-wrap:wrap;">
            <div class="progress-bar-large">
                <div class="fill" style="width:<?php echo $progress_percentage; ?>%;"></div>
            </div>
            <span class="progress-percent"><?php echo $progress_percentage; ?>%</span>
        </div>
        <a href="<?php echo BASE_PATH; ?>/page/ita/ita_main.php" class="btn-back-main">
            <i class="fas fa-arrow-left"></i> กลับไปหน้าหลัก
        </a>
    </section>

    <!-- ===== ITA CONTENT SECTION ===== -->
    <section class="ita-content-section">
        <div class="container">
            <?php if (empty($ita_structure)): ?>
                <div class="no-data">
                    <i class="fas fa-clipboard"></i>
                    <h3>ไม่มีข้อมูลการประเมิน</h3>
                    <p>ยังไม่มีข้อมูล ITA สำหรับปีงบประมาณนี้ หรือยังไม่ได้กำหนดโครงสร้างการประเมิน</p>
                    <a href="<?php echo BASE_PATH; ?>/page/ita/ita_main.php" style="display:inline-block;margin-top:1rem;padding:0.6rem 2rem;background:linear-gradient(135deg,#0a4c3a,#1a7a5a);color:white;border-radius:50px;transition:0.3s;">
                        <i class="fas fa-arrow-left"></i> กลับไปเลือกปี
                    </a>
                </div>
            <?php else: ?>
                <?php 
                $categories = [];
                foreach ($ita_structure as $item) {
                    $cat_code = $item['category_code'];
                    if (!isset($categories[$cat_code])) {
                        $categories[$cat_code] = [
                            'name' => $item['category_name'] ?? getCategoryName($cat_code),
                            'items' => []
                        ];
                    }
                    $categories[$cat_code]['items'][] = $item;
                }
                ?>

                <div class="ita-accordion">
                    <?php foreach ($categories as $cat_code => $cat_data): 
                        $cat_color = getColorByCategory($cat_code);
                        $cat_icon = getCategoryIcon($cat_code);
                        $total_cat = count($cat_data['items']);
                        $completed_cat = 0;
                        foreach ($cat_data['items'] as $item) {
                            if (!empty($item['links'])) $completed_cat++;
                        }
                        $cat_progress = $total_cat > 0 ? round(($completed_cat / $total_cat) * 100) : 0;
                    ?>
                        <div class="ita-category">
                            <div class="category-header" onclick="toggleCategory(this)">
                                <div class="category-title">
                                    <i style="background:<?php echo $cat_color; ?>;">
                                        <i class="fas <?php echo $cat_icon; ?>" style="color:white;font-size:0.9rem;"></i>
                                    </i>
                                    <span>
                                        <?php echo htmlspecialchars($cat_data['name'], ENT_QUOTES, 'UTF-8'); ?>
                                        <span style="font-size:0.7rem;color:#8aae9e;font-weight:400;margin-left:0.5rem;">
                                            (หมวด <?php echo $cat_code; ?>)
                                        </span>
                                    </span>
                                </div>
                                <div class="category-stats">
                                    <span class="stat-item">
                                        <i class="fas fa-check-circle" style="color:#4caf50;"></i>
                                        <?php echo $completed_cat; ?>/<?php echo $total_cat; ?>
                                    </span>
                                    <span class="stat-item">
                                        <i class="fas fa-percent"></i>
                                        <?php echo $cat_progress; ?>%
                                    </span>
                                    <span class="toggle-icon" id="toggleIcon_<?php echo $cat_code; ?>">
                                        <i class="fas fa-chevron-down"></i>
                                    </span>
                                </div>
                            </div>
                            <div class="category-body" id="categoryBody_<?php echo $cat_code; ?>">
                                <?php foreach ($cat_data['items'] as $item): 
                                    $has_link = !empty($item['links']);
                                    $link_count = $item['link_count'] ?? 0;
                                    $is_heading = (int)$item['has_link'] === 0;
                                    $has_links_class = $has_link ? 'has-links' : '';
                                    $heading_class = $is_heading ? 'heading-item' : '';
                                    $first_link_url = $has_link ? $item['links'][0]['link_url'] : '#';
                                    $first_link_label = $has_link ? ($item['links'][0]['link_label'] ?? 'ไฟล์แนบ') : '';
                                    $first_link_approved = $has_link ? $item['links'][0]['is_approved'] : 0;
                                ?>
                                    <div class="ita-item <?php echo $has_links_class . ' ' . $heading_class; ?>">
                                        <div class="item-info">
                                            <div class="item-code">
                                                <?php if ($is_heading): ?>
                                                    <i class="fas fa-heading" style="color:#171b22;"></i>
                                                <?php else: ?>
                                                    <i class="fas fa-link" style="color:#b42318;"></i>
                                                <?php endif; ?>
                                                <?php echo htmlspecialchars($item['category_code'] . ' / ' . $item['group_code'], ENT_QUOTES, 'UTF-8'); ?>
                                                <?php if (!empty($item['item_code'])): ?>
                                                    - <?php echo htmlspecialchars($item['item_code'], ENT_QUOTES, 'UTF-8'); ?>
                                                <?php endif; ?>
                                                <?php if (!empty($item['item_level'])): ?>
                                                    <span class="item-level">ระดับ <?php echo $item['item_level']; ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="item-text">
                                                <?php echo htmlspecialchars($item['item_text'], ENT_QUOTES, 'UTF-8'); ?>
                                                <?php if ($is_heading): ?>
                                                    <span style="font-size:0.7rem;color:#8aae9e;font-weight:400;margin-left:0.5rem;">(หัวข้อหลัก)</span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($has_link && !$is_heading): ?>
                                                <div class="item-meta">
                                                    <i class="fas fa-check-circle" style="color:#20c43d;"></i> มีลิงก์ <?php echo $link_count; ?> รายการ
                                                </div>
                                            <?php elseif (!$has_link && !$is_heading): ?>
                                                <div class="item-meta">
                                                    <i class="fas fa-clock" style="color:#e65100;"></i> ยังไม่มีลิงก์
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($has_link && !$is_heading): ?>
                                                <!-- แสดงลิงก์แบบ link-row (เหมือน admin) -->
                                                <?php foreach ($item['links'] as $link): ?>
                                                    <div class="link-row">
                                                        <div>
                                                            <i class="fas fa-arrow-up-right-from-square"></i> 
                                                            <a href="<?php echo htmlspecialchars($link['link_url'], ENT_QUOTES, 'UTF-8'); ?>" 
                                                               target="_blank" rel="noopener noreferrer"
                                                               title="<?php echo htmlspecialchars($link['link_description'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                                                                <?php echo htmlspecialchars($link['link_label'] ?: $link['link_url'], ENT_QUOTES, 'UTF-8'); ?>
                                                            </a>
                                                            <?php if (!empty($link['version'])): ?>
                                                                <span class="link-version">v<?php echo $link['version']; ?></span>
                                                            <?php endif; ?>
                                                            <div class="link-meta">
                                                                <?php echo htmlspecialchars($link['year_name_th'] ?? ''); ?>
                                                                | <span class="link-status <?php echo $link['is_approved'] ? 'approved' : 'pending'; ?>">
                                                                    <?php echo $link['is_approved'] ? 'อนุมัติแล้ว' : 'รออนุมัติ'; ?>
                                                                </span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </div>
                                        <div class="item-actions">
                                            <?php if ($is_heading): ?>
                                                <!-- หัวข้อหลัก -->
                                                <span class="btn-link-info">
                                                    <i class="fas fa-info-circle"></i> หัวข้อหลัก
                                                </span>
                                            <?php elseif ($has_link): ?>
                                                <!-- มีลิงก์แล้ว: แสดงปุ่มเปิดลิงก์ และป้ายครบถ้วน -->
                                                <a href="<?php echo htmlspecialchars($first_link_url, ENT_QUOTES, 'UTF-8'); ?>" 
                                                   class="btn-link-success" 
                                                   target="_blank" 
                                                   rel="noopener noreferrer"
                                                   title="คลิกเพื่อดูเอกสาร">
                                                    <i class="fas fa-check-circle"></i> 
                                                    📎 เปิดเอกสาร
                                                    <?php if (!empty($first_link_label)): ?>
                                                        <span style="font-size:0.65rem;opacity:0.8;">(<?php echo htmlspecialchars($first_link_label, ENT_QUOTES, 'UTF-8'); ?>)</span>
                                                    <?php endif; ?>
                                                </a>
                                                <span class="link-complete-badge">
                                                    <i class="fas fa-check-double"></i> ครบถ้วน
                                                </span>
                                                <?php if ($link_count > 1): ?>
                                                    <span style="font-size:0.65rem;color:#6a9a8a;">
                                                        +<?php echo ($link_count - 1); ?> รายการ
                                                    </span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <!-- ยังไม่มีลิงก์ -->
                                                <span class="btn-link-danger">
                                                    <i class="fas fa-times-circle"></i> 
                                                    ⏳ ยังไม่ได้ดำเนินการ
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- ===== CTA SECTION ===== -->
    <section class="cta-section">
        <div class="container">
            <h3><i class="fas fa-handshake"></i> สนใจข้อมูลเพิ่มเติม?</h3>
            <p>ติดต่อสอบถามเกี่ยวกับการประเมินคุณธรรมและความโปร่งใสของหน่วยงาน</p>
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
                    <h4><i class="fas fa-clipboard-check" style="margin-right:8px;"></i>ITA</h4>
                    <a href="#"><i class="fas fa-chevron-right"></i> เกณฑ์การประเมิน</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> ผลการดำเนินงาน</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> เอกสารประกอบ</a>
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

            // ===== TOGGLE CATEGORY =====
            window.toggleCategory = function(header) {
                const body = header.nextElementSibling;
                const icon = header.querySelector('.toggle-icon');
                if (!body || !icon) return;

                body.classList.toggle('open');
                icon.classList.toggle('open');
            };

            // ===== SESSION TIMER =====
            const logoutLink = document.querySelector('a.logout-link');
            const sessionTimerEl = document.getElementById('sessionTimer');
            if (sessionTimerEl && logoutLink) {
                let remaining = 15 * 60;
                const logoutUrl = logoutLink.getAttribute('href');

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

            // ===== ACCESS CONTROL =====
            if (!canAccess) {
                document.addEventListener('click', function(e) {
                    const link = e.target.closest('a');
                    if (!link) return;

                    const href = link.getAttribute('href');
                    if (!href || href === '#') return;
                    if (href === 'logout.php' || href === 'login.php') return;
                    if (link.classList.contains('nav-cta') && (href === 'login.php' || href === 'logout.php')) return;
                    if (link.classList.contains('dropdown-toggle')) return;
                    if (link.closest('.ita-item') || link.closest('.btn-back-main')) return;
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

            // ===== เปิดหมวดหมู่แรกโดยอัตโนมัติ =====
            const firstCategory = document.querySelector('.ita-category .category-body');
            if (firstCategory) {
                firstCategory.classList.add('open');
                const firstIcon = document.querySelector('.ita-category .toggle-icon');
                if (firstIcon) firstIcon.classList.add('open');
            }

            console.log('✅ ita_detail.php - รายละเอียด ITA ปี <?php echo $selected_year; ?>');
            console.log('📊 รายการทั้งหมด: <?php echo $total_items; ?>, ดำเนินการแล้ว: <?php echo $completed_items; ?>');
            console.log('📁 สอดคล้องกับ admin_ita_link.php');
        })();
    </script>
</body>
</html>