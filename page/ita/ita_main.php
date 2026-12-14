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
// ดึงข้อมูลปีงบประมาณทั้งหมด
// ============================================================
$fiscal_years = [];
try {
    $stmt = $pdo->query("SELECT * FROM web_ita_fiscal_years ORDER BY year_code DESC");
    $fiscal_years = $stmt->fetchAll();
} catch (PDOException $e) {
    $fiscal_years = [];
    error_log('ITA fiscal years fetch error: ' . $e->getMessage());
}

// ============================================================
// ดึงสถิติแต่ละปี (สอดคล้องกับ admin_ita_link.php)
// ============================================================
$year_stats = [];
foreach ($fiscal_years as $year) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                COUNT(DISTINCT s.id) as total_items,
                COUNT(DISTINCT l.structure_id) as completed_items
            FROM web_ita_structure s
            LEFT JOIN web_ita_links l ON l.structure_id = s.id AND l.fiscal_year_id = :year
            WHERE s.is_active = 1
        ");
        $stmt->execute([':year' => $year['year_code']]);
        $stats = $stmt->fetch();
        $year_stats[$year['year_code']] = [
            'total' => $stats['total_items'] ?? 0,
            'completed' => $stats['completed_items'] ?? 0,
            'progress' => ($stats['total_items'] ?? 0) > 0 ? round(($stats['completed_items'] / $stats['total_items']) * 100) : 0,
        ];
    } catch (PDOException $e) {
        $year_stats[$year['year_code']] = ['total' => 0, 'completed' => 0, 'progress' => 0];
    }
}

// ============================================================
// ดึงข้อมูลระบบปฏิบัติการ (System Configs)
// ============================================================
$system_configs = [];
try {
    $stmt = $pdo->query("SELECT * FROM web_ita_system_configs ORDER BY id");
    $system_configs = $stmt->fetchAll();
} catch (PDOException $e) {
    $system_configs = [];
    error_log('System configs fetch error: ' . $e->getMessage());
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

function getStatusBadge($is_active, $is_closed) {
    if ($is_closed == 1) {
        return '<span class="status-badge closed"><i class="fas fa-lock"></i> ปิดการประเมิน</span>';
    } elseif ($is_active == 1) {
        return '<span class="status-badge open"><i class="fas fa-circle"></i> เปิดการประเมิน</span>';
    } else {
        return '<span class="status-badge pending"><i class="fas fa-clock"></i> ยังไม่เปิด</span>';
    }
}

?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ITA - การประเมินคุณธรรมและความโปร่งใส - สำนักงานสาธารณสุขอำเภอเทพา</title>

    <!-- SEO Meta Tags -->
    <meta name="description" content="ITA การประเมินคุณธรรมและความโปร่งใสในการดำเนินงานของสำนักงานสาธารณสุขอำเภอเทพา อำเภอเทพา จังหวัดสงขลา">
    <meta name="keywords" content="สสอ.เทพา, ITA, การประเมินคุณธรรม, ความโปร่งใส, หน่วยงานภาครัฐ, อำเภอเทพา">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="<?php echo BASE_URL; ?>/page/ita/ita_main.php">

    <!-- Open Graph -->
    <meta property="og:title" content="ITA - การประเมินคุณธรรมและความโปร่งใส - สำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:description" content="การประเมินคุณธรรมและความโปร่งใสในการดำเนินงานของหน่วยงานภาครัฐ สำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:url" content="<?php echo BASE_URL; ?>/page/ita/ita_main.php">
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
           CSS – ITA Main Page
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
           ITA HERO SECTION
           ============================================================ */
        .ita-hero {
            background: linear-gradient(135deg, #1a237e 0%, #283593 40%, #3949ab 100%);
            padding: 3.5rem 0;
            color: white;
            margin-bottom: 2rem;
            position: relative;
            overflow: hidden;
        }
        .ita-hero::before {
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
        .ita-hero::after {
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
        .ita-hero .container { position: relative; z-index: 1; }
        .ita-hero h2 {
            font-size: 2.8rem;
            font-weight: 800;
            margin-bottom: 0.5rem;
        }
        .ita-hero h2 i { color: #ffd54f; margin-right: 0.8rem; }
        .ita-hero .subtitle {
            font-size: 1.15rem;
            opacity: 0.9;
            margin-bottom: 1.5rem;
            max-width: 700px;
        }

        /* ============================================================
           YEAR GRID - ITA CARDS
           ============================================================ */
        .year-section {
            padding: 2rem 0 4rem;
        }
        .year-section .section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 2rem;
            flex-wrap: wrap;
            gap: 1rem;
        }
        .year-section .section-header h3 {
            font-size: 1.6rem;
            font-weight: 700;
            color: #1a237e;
        }
        .year-section .section-header h3 i { color: #ffd54f; }
        .year-section .section-header .total-info {
            color: #5a7a6a;
            font-size: 0.95rem;
            background: white;
            padding: 0.4rem 1.5rem;
            border-radius: 30px;
            border: 1px solid rgba(26, 106, 74, 0.1);
        }

        .year-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            gap: 1.8rem;
        }

        .year-card {
            background: white;
            border-radius: 20px;
            padding: 2rem 1.8rem;
            box-shadow: 0 4px 25px rgba(10, 76, 58, 0.05);
            border: 2px solid rgba(26, 106, 74, 0.06);
            transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
            position: relative;
            overflow: hidden;
        }
        .year-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, #1a237e, #3949ab);
            opacity: 0;
            transition: 0.4s;
        }
        .year-card:hover::before {
            opacity: 1;
        }
        .year-card:hover {
            transform: translateY(-8px);
            box-shadow: 0 16px 50px rgba(10, 76, 58, 0.12);
            border-color: #1a7a5a;
        }
        .year-card .year-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: linear-gradient(135deg, #1a237e, #283593);
            color: white;
            padding: 0.3rem 1.2rem;
            border-radius: 30px;
            font-size: 1.2rem;
            font-weight: 700;
            margin-bottom: 0.8rem;
        }
        .year-card .year-badge i { color: #ffd54f; }
        .year-card .year-name {
            font-size: 0.95rem;
            color: #4a7a6a;
            margin-bottom: 0.8rem;
        }
        .year-card .year-name .date-range {
            display: block;
            font-size: 0.8rem;
            color: #8aae9e;
            font-weight: 400;
            margin-top: 0.2rem;
        }
        .year-card .progress-container {
            display: flex;
            align-items: center;
            gap: 1rem;
            margin-top: 0.5rem;
        }
        .year-card .progress-bar {
            flex: 1;
            height: 8px;
            background: #e8ecec;
            border-radius: 10px;
            overflow: hidden;
        }
        .year-card .progress-bar .fill {
            height: 100%;
            border-radius: 10px;
            background: linear-gradient(90deg, #1a7a5a, #2e7d32);
            transition: width 1s ease;
        }
        .year-card .progress-label {
            font-size: 0.9rem;
            font-weight: 700;
            color: #1a237e;
            white-space: nowrap;
            min-width: 48px;
            text-align: right;
        }
        .year-card .stats-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 0.8rem;
            flex-wrap: wrap;
            gap: 0.3rem;
        }
        .year-card .stats-row .stat-item {
            font-size: 0.8rem;
            color: #5a7a6a;
        }
        .year-card .stats-row .stat-item i {
            color: #1a7a5a;
            margin-right: 4px;
        }

        /* Status Badge (สอดคล้องกับ admin) */
        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 0.2rem 0.8rem;
            border-radius: 20px;
            font-size: 0.7rem;
            font-weight: 600;
        }
        .status-badge.open {
            background: #e8f5e9;
            color: #2e7d32;
        }
        .status-badge.closed {
            background: #fce4ec;
            color: #c62828;
        }
        .status-badge.pending {
            background: #fff3e0;
            color: #e65100;
        }

        .year-card .view-link {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-top: 1rem;
            padding: 0.4rem 1.2rem;
            border-radius: 30px;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #1a7a5a;
            font-weight: 600;
            font-size: 0.85rem;
            transition: all 0.3s;
            border: none;
            cursor: pointer;
            width: 100%;
            justify-content: center;
        }
        .year-card .view-link:hover {
            background: linear-gradient(135deg, #1a7a5a, #0a4c3a);
            color: white;
            transform: translateY(-2px);
            box-shadow: 0 4px 20px rgba(26, 106, 74, 0.25);
        }
        .year-card .view-link i { transition: 0.3s; }
        .year-card .view-link:hover i {
            transform: translateX(4px);
        }

        .year-card .check-mark {
            position: absolute;
            top: 1rem;
            right: 1rem;
            font-size: 1.8rem;
            color: #4caf50;
            opacity: 0.1;
        }
        .year-card.completed .check-mark {
            opacity: 0.8;
        }

        /* สถานะสมบูรณ์ */
        .year-card.completed {
            border-color: #4caf50;
        }
        .year-card.completed::before {
            background: linear-gradient(90deg, #4caf50, #66bb6a);
            opacity: 1;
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
            .ita-hero h2 { font-size: 2.2rem; }
            .year-grid { grid-template-columns: 1fr 1fr; }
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

            .ita-hero { padding: 2.5rem 0; }
            .ita-hero h2 { font-size: 1.8rem; }
            .ita-hero .subtitle { font-size: 1rem; }

            .year-grid { grid-template-columns: 1fr; }
            .year-card { padding: 1.5rem; }

            .year-section .section-header {
                flex-direction: column;
                align-items: flex-start;
            }

            .cta-section h3 { font-size: 1.8rem; }
        }

        @media (max-width: 480px) {
            .logo h1 { font-size: 0.9rem; }
            .logo span { font-size: 0.6rem; }
            .logo-image { width: 45px; height: 45px; }

            .ita-hero h2 { font-size: 1.5rem; }
            .ita-hero .subtitle { font-size: 0.9rem; }

            .year-card .year-badge { font-size: 1rem; padding: 0.2rem 1rem; }
            .year-card .view-link { font-size: 0.8rem; padding: 0.3rem 1rem; }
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

    <!-- ===== ITA HERO SECTION ===== -->
    <section class="ita-hero">
        <div class="container">
            <h2><i class="fas fa-clipboard-check"></i> ITA</h2>
            <p class="subtitle">การประเมินคุณธรรมและความโปร่งใสในการดำเนินงานของหน่วยงานภาครัฐ (Integrity and Transparency Assessment) สำนักงานสาธารณสุขอำเภอเทพา</p>
        </div>
    </section>

    <!-- ===== YEAR GRID SECTION ===== -->
    <section class="year-section">
        <div class="container">
            <div class="section-header">
                <h3>
                    <i class="fas fa-calendar-alt"></i> ปีงบประมาณ
                </h3>
                <span class="total-info">
                    <i class="fas fa-list"></i> ทั้งหมด <?php echo count($fiscal_years); ?> ปี
                </span>
            </div>

            <?php if (empty($fiscal_years)): ?>
                <div style="text-align:center;padding:4rem 2rem;background:white;border-radius:16px;border:1px solid rgba(26,106,74,0.06);">
                    <i class="fas fa-calendar-times" style="font-size:4rem;color:#b0d4c8;margin-bottom:1rem;"></i>
                    <h3 style="font-size:1.5rem;color:#0a4c3a;margin-bottom:0.5rem;">ยังไม่มีข้อมูลปีงบประมาณ</h3>
                    <p style="color:#5a7a6a;">กรุณาเพิ่มข้อมูลปีงบประมาณในระบบก่อน</p>
                </div>
            <?php else: ?>
                <div class="year-grid">
                    <?php foreach ($fiscal_years as $year): 
                        $stats = $year_stats[$year['year_code']] ?? ['total' => 0, 'completed' => 0, 'progress' => 0];
                        $is_active = $year['is_active'] == 1;
                        $is_closed = $year['is_closed'] == 1;
                        $is_completed = $stats['progress'] >= 100 && $stats['total'] > 0;
                        $card_class = $is_completed ? 'completed' : '';
                    ?>
                        <div class="year-card <?php echo $card_class; ?>">
                            <div class="year-badge">
                                <i class="fas fa-calendar-check"></i> ปี <?php echo htmlspecialchars($year['year_code'], ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                            <div class="year-name">
                                <?php echo htmlspecialchars($year['year_name_th'] ?? 'ปีงบประมาณ ' . $year['year_code'], ENT_QUOTES, 'UTF-8'); ?>
                                <?php if (!empty($year['start_date']) && !empty($year['end_date'])): ?>
                                    <span class="date-range">
                                        <i class="far fa-calendar-alt"></i> 
                                        <?php echo date('d/m/Y', strtotime($year['start_date'])); ?> - <?php echo date('d/m/Y', strtotime($year['end_date'])); ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <div class="progress-container">
                                <div class="progress-bar">
                                    <div class="fill" style="width:<?php echo $stats['progress']; ?>%;"></div>
                                </div>
                                <span class="progress-label"><?php echo $stats['progress']; ?>%</span>
                            </div>
                            <div class="stats-row">
                                <span class="stat-item">
                                    <i class="fas fa-list"></i> <?php echo $stats['completed']; ?>/<?php echo $stats['total']; ?> รายการ
                                </span>
                                <?php echo getStatusBadge($is_active, $is_closed); ?>
                            </div>
                            <?php if ($is_completed): ?>
                                <div class="check-mark"><i class="fas fa-check-circle"></i></div>
                            <?php endif; ?>
                            <a href="<?php echo BASE_PATH; ?>/page/ita/ita_detail.php?year=<?php echo $year['year_code']; ?>" class="view-link">
                                <span>ดูรายละเอียด</span>
                                <i class="fas fa-arrow-right"></i>
                            </a>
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
                    if (link.closest('.year-card')) return;
                    if (link.closest('.view-link')) return;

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

            console.log('✅ ita_main.php - ระบบ ITA พร้อมใช้งาน (สอดคล้องกับ admin_ita_link.php)');
            console.log('📅 จำนวนปีงบประมาณ: <?php echo count($fiscal_years); ?> ปี');
        })();
    </script>
</body>
</html>