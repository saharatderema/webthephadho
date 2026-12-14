<?php
session_start();

// โหลด Config และ Database
require_once '../../config/config.php';
require_once '../../config/db.php';

$pdo = getDBConnection();

// ============================================================
// ตรวจสอบสิทธิ์การเข้าถึง (can_access)
// ============================================================
$can_access = false;
$visitor_message = false;

if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    // ผู้ใช้ล็อกอินแล้ว
    $role = $_SESSION['user_role'] ?? '';
    $m_web = $_SESSION['m_web'] ?? 0;
    if (($role == 'admin' || $role == 'user' || $role == 'staff' || $role == 'public' || $role == 'citizen') && $m_web == 1) {
        $can_access = true;
    } else {
        // เป็นผู้มาเยือน (visitor)
        $visitor_message = true;
        $_SESSION['visitor_message'] = true;
    }
} else {
    // ผู้มาเยือน (ไม่ล็อกอิน)
    $_SESSION['visitor'] = true;
}

// จัดการข้อความแจ้งเตือนจาก visitor
$visitor_alert = isset($_SESSION['visitor_message']) && $_SESSION['visitor_message'] === true;
if ($visitor_alert) {
    unset($_SESSION['visitor_message']);
}

// ============================================================
// ฟังก์ชันช่วยเหลือ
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
        'โครงสร้าบรรษัท' => 'fa-sitemap',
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
$search_query = $_GET['q'] ?? '';

// ============================================================
// CSRF Token
// ============================================================
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ============================================================
// ข้อมูลสำนักงานสาธารณสุขอำเภอเทพา
// ============================================================
$org_name = 'สำนักงานสาธารณสุขอำเภอเทพา';
$org_slogan = 'วิสัยทัศน์ พันธกิจ และค่าทำงาน เพื่อชุมชนสุขภาพที่แข็งแรง';
$org_address = 'เลขที่ 190 ถนนเกษตรขันต์ อำเภอเทพา จังหวัดสงขลา 90150';
$org_phone = '(074) 376-296';
$org_email = 'info@thephadho.moph.go.th';
$org_founded_year = 2567;

// วิสัยทัศน์
$vision = 'เป็นศูนย์กลางดูแลสุขภาพอย่างครบวงจร เพื่อสร้างชุมชนสุขภาพที่แข็งแรงและมีคุณภาพสูง';

// พันธกิจ
$missions = [
    'ให้บริการสุขภาพทั่วไป' => 'เดินการบริการสุขภาพทั่วไปให้กับทุกส่วนของชุมชนอย่างเป็นธรรม',
    'ป้องกันโรค' => 'ส่งเสริมการป้องกันโรคและเฝ้าระวังเพื่อลดอัตราการเบาหวานและความดันโลหิตสูง',
    'ส่งเสริมสุขภาพจิต' => 'ให้การสนับสนุนและดูแลสุขภาพจิตของประชาชนอย่างเต็มที่',
    'ฝึกอบรมสุขภาพ' => 'ส่งเสริมการสอนและให้ความรู้เกี่ยวกับประเภทการดูแลสุขภาพให้กับประชาชน',
    'สร้างความเข้าใจสุขภาพ' => 'ส่งเสริมให้ประชาชนมีความรู้และใจความเข้าใจในด้านสุขภาพ',
];

// ค่าทำงาน (Values)
$values = [
    'ความเป็นมืออาชีพ' => 'ทุกเจตหารือทำงานด้วยมืออาชีพและเทคโนโลยีที่ทันสมัย',
    'ความยุติธรรม' => 'ให้บริการอย่างเป็นธรรม ไม่แบ่งแยกตามใครบางคน',
    'ความเป็นมิติ' => 'ดูแลประชาชนด้วยความเมตตาและใจอุ่น',
    'ความรับผู้เยาว์' => 'สนับสนุนเยาวชนให้เป็นผู้เชี่ยวชาญด้านสุขภาพ',
    'ความยั่งยืน' => 'พัฒนาอย่างยั่งยืนเพื่อสุขภาพของอนาคต',
];

// ข้อมูลที่ตั้ง
$location = [
    'latitude' => '7.4833',
    'longitude' => '100.2500',
];
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>วิสัยทัศน์ พันธกิจ และค่าทำงาน - สำนักงานสาธารณสุขอำเภอเทพา</title>

    <!-- SEO Meta Tags -->
    <meta name="description" content="เรียนรู้วิสัยทัศน์ พันธกิจ และค่าทำงานของสำนักงานสาธารณสุขอำเภอเทพา อ.เทพา จ.สงขลา">
    <meta name="keywords" content="วิสัยทัศน์, พันธกิจ, สำนักงานสาธารณสุขอำเภอเทพา">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="<?php echo BASE_URL; ?>/page/web/web_mission.php">

    <!-- Open Graph -->
    <meta property="og:title" content="วิสัยทัศน์และพันธกิจ - สำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:description" content="ข้อมูลวิสัยทัศน์ พันธกิจ และค่าทำงานของสำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:url" content="<?php echo BASE_URL; ?>/page/web/web_mission.php">
    <meta property="og:type" content="website">
    <meta property="og:image" content="<?php echo BASE_URL; ?>/img/logo.jpg">

    <!-- Twitter Card -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="วิสัยทัศน์และพันธกิจ - สำนักงานสาธารณสุขอำเภอเทพา">
    <meta name="twitter:description" content="ข้อมูลวิสัยทัศน์ พันธกิจ และค่าทำงานของสำนักงานสาธารณสุขอำเภอเทพา">

    <!-- Google Fonts & Font Awesome -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    
    <!-- SweetAlert2 -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>

    <style>
        * { margin:0; padding:0; box-sizing:border-box; }
        body {
            font-family: 'Kanit', sans-serif;
            color: #1a2a3a;
            line-height: 1.7;
            background: #f0f7f4;
        }
        .container { max-width: 1200px; margin: 0 auto; padding: 0 20px; }
        a { text-decoration: none; color: inherit; }

        .top-bar {
            background: linear-gradient(135deg, #0a4c3a 0%, #1a6a4a 100%);
            color: #d4ece4;
            padding: 0.4rem 0;
            font-size: 0.9rem;
        }
        .top-bar .container { display: flex; justify-content: space-between; flex-wrap: wrap; gap: 0.5rem 1rem; }
        .top-bar a { color: #a8d4c8; margin: 0 0.5rem; transition: 0.3s; }
        .top-bar a:hover { color: #f6c445; }
        .top-bar .emergency { color: #ff6b6b; font-weight: 700; }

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
        .header-flex { display: flex; justify-content: space-between; align-items: center; flex-wrap: nowrap; gap: 1rem; }

        .back-home-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 0.5rem 1.2rem;
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            color: white;
            border-radius: 30px;
            font-size: 0.9rem;
            font-weight: 600;
            transition: all 0.3s ease;
            text-decoration: none;
            box-shadow: 0 4px 15px rgba(10, 76, 58, 0.25);
            position: absolute;
            top: 70px;
            left: 20px;
            z-index: 50;
        }
        .back-home-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 25px rgba(10, 76, 58, 0.35);
            background: linear-gradient(135deg, #0a5a42, #1a8a62);
        }
        .back-home-btn i { font-size: 0.85rem; }

        .hamburger {
            display: none;
            font-size: 1.5rem;
            cursor: pointer;
            background: none;
            border: none;
            color: #0a4c3a;
        }

        .logo { display: flex; align-items: center; gap: 12px; flex-shrink: 0; }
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
        }

        nav { flex: 1; overflow: visible; }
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
        nav > ul > li { position: relative; list-style: none; }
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
        nav > ul > li > a i { font-size: 0.85rem; color: #1a7a5a; transition: 0.3s; }
        nav > ul > li > a i.fa-chevron-down { font-size: 0.55rem; color: #4a7a6a; margin-left: 2px; }
        nav > ul > li > a:hover,
        nav > ul > li > a.active {
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #0a4c3a;
        }
        nav > ul > li > a:hover i { color: #0a4c3a; }
        nav > ul > li > a.nav-cta {
            background: linear-gradient(135deg, #c0392b, #e74c3c);
            color: white !important;
            padding: 0.4rem 1.4rem !important;
            border-radius: 30px;
            font-size: 0.85rem;
            box-shadow: 0 4px 15px rgba(192, 57, 43, 0.25);
            font-weight: 600;
        }
        nav > ul > li > a.nav-cta:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 25px rgba(192, 57, 43, 0.35);
            background: linear-gradient(135deg, #a93226, #c0392b);
        }
        nav > ul > li > a.nav-cta.logged-in {
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            box-shadow: 0 4px 15px rgba(10, 76, 58, 0.25);
        }
        nav > ul > li > a.nav-cta.logged-in:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 25px rgba(10, 76, 58, 0.35);
            background: linear-gradient(135deg, #0a5a42, #1a8a62);
        }
        .session-timer {
            font-size: 0.7rem;
            font-weight: 500;
            opacity: 0.85;
            margin-left: 4px;
            padding: 1px 8px;
            border-radius: 12px;
            background: rgba(255, 255, 255, 0.2);
        }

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
        .dropdown-menu.show { opacity: 1; visibility: visible; transform: translateY(0) scale(1); }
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
        .dropdown-menu li a i { width: 20px; color: #1a7a5a; font-size: 0.85rem; text-align: center; }
        .dropdown-menu .divider { height: 1px; background: linear-gradient(to right, transparent, #c8e8dc, transparent); margin: 0.3rem 1rem; }
        .dropdown-menu-right { left: auto; right: 0; }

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
        .dropdown-user-card { display: flex; gap: 14px; align-items: center; padding: 0.6rem 0.8rem; }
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
        .user-card-right .name { font-weight: 700; color: #0a4c3a; font-size: 1.05rem; }
        .user-card-right .email { color: #5a7a6a; font-size: 0.85rem; }
        .user-card-right .meta { color: #4a7a6a; font-size: 0.8rem; }
        .user-dropdown li a { padding: 0.55rem 0.9rem; }
        .user-dropdown li a i { width: 18px; }
        .user-dropdown .divider { margin: 0.5rem 0; }
        .dropdown-menu li a.logout-link { color: #b91c1c; font-weight: 600; }
        .dropdown-menu li a.logout-link:hover { background: #fff0f0; color: #7f1d1d; border-left-color: #b91c1c; }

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
        .search-form:focus-within { border-color: #1a7a5a; box-shadow: 0 0 0 3px rgba(26, 106, 74, 0.15); }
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
        .search-form button:hover { transform: scale(1.03); box-shadow: 0 2px 12px rgba(10, 76, 58, 0.25); }

        .hamburger { display: none; font-size: 1.5rem; cursor: pointer; background: none; border: none; color: #0a4c3a; }

        .org-hero {
            position: relative;
            background: linear-gradient(135deg, #0a4c3a 0%, #1a6a4a 50%, #0a5a42 100%);
            color: white;
            padding: 4rem 0;
            text-align: center;
            overflow: hidden;
        }
        .org-hero::before {
            content: '';
            position: absolute;
            top: -100px;
            right: -100px;
            width: 300px;
            height: 300px;
            background: rgba(255, 255, 255, 0.05);
            border-radius: 50%;
            transform: rotate(30deg);
        }
        .org-hero h1 {
            font-size: 2.8rem;
            font-weight: 800;
            margin-bottom: 1rem;
            text-shadow: 0 4px 30px rgba(0,0,0,0.3);
            position: relative;
            z-index: 2;
        }
        .org-hero p {
            font-size: 1.3rem;
            opacity: 0.95;
            max-width: 600px;
            margin: 0 auto;
            text-shadow: 0 2px 20px rgba(0,0,0,0.3);
            position: relative;
            z-index: 2;
        }

        .vision-section {
            padding: 4rem 0;
            background: white;
        }

        .vision-container {
            max-width: 900px;
            margin: 0 auto;
            text-align: center;
        }

        .vision-badge {
            display: inline-block;
            padding: 0.8rem 2rem;
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            border-radius: 50px;
            color: white;
            font-size: 1.1rem;
            font-weight: 600;
            margin-bottom: 2rem;
            box-shadow: 0 8px 25px rgba(10, 76, 58, 0.15);
        }

        .vision-content {
            background: linear-gradient(145deg, #ffffff 0%, #f7fcfa 45%, #eef8f3 100%);
            border-radius: 20px;
            padding: 2.5rem;
            box-shadow: 0 12px 40px rgba(10, 76, 58, 0.08);
            border: 1px solid rgba(26, 106, 74, 0.06);
        }

        .vision-content h3 {
            font-size: 1.6rem;
            font-weight: 800;
            color: #0a4c3a;
            margin-bottom: 1.2rem;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
        }
        .vision-content h3 i { font-size: 1.8rem; }

        .vision-content p {
            color: #5a7a6a;
            font-size: 1rem;
            line-height: 1.8;
            text-align: center;
        }

        .mission-section {
            padding: 4rem 0;
            background: linear-gradient(180deg, #f8fbfa 0%, #ffffff 100%);
            position: relative;
        }
        .mission-section::before {
            content: '';
            position: absolute;
            top: -50px;
            left: 50%;
            transform: translateX(-50%);
            width: 200px;
            height: 200px;
            background: rgba(10, 76, 58, 0.03);
            border-radius: 50%;
        }

        .mission-container {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(400px, 1fr));
            gap: 2rem;
        }

        .mission-card {
            background: white;
            border-radius: 20px;
            padding: 2.5rem;
            box-shadow: 0 6px 30px rgba(10, 76, 58, 0.06);
            border: 1px solid rgba(26, 106, 74, 0.06);
            transition: all 0.4s ease;
            position: relative;
            overflow: hidden;
        }
        .mission-card:hover {
            transform: translateY(-10px);
            box-shadow: 0 20px 50px rgba(10, 76, 58, 0.12);
            border-color: #1a7a5a;
        }
        .mission-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 6px;
            background: linear-gradient(90deg, #0a4c3a, #1a7a5a);
        }

        .mission-title {
            font-size: 1.8rem;
            font-weight: 800;
            color: #0a4c3a;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .mission-title i { font-size: 2rem; }

        .mission-item {
            display: flex;
            align-items: flex-start;
            gap: 15px;
            margin-bottom: 1.5rem;
            padding: 1rem;
            background: linear-gradient(145deg, #f8fff9 0%, #ffffff 100%);
            border-radius: 12px;
            border-left: 4px solid #1a7a5a;
            transition: all 0.3s;
        }
        .mission-item:hover {
            background: linear-gradient(145deg, #e8f5f0 0%, #f0f7f4 100%);
            transform: translateX(5px);
        }
        .mission-item:last-child { margin-bottom: 0; }

        .mission-icon {
            width: 50px;
            height: 50px;
            border-radius: 14px;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
            color: #1a7a5a;
            flex-shrink: 0;
        }

        .mission-content h4 {
            font-size: 1.1rem;
            font-weight: 700;
            color: #0a4c3a;
            margin-bottom: 0.5rem;
        }
        .mission-content p {
            color: #5a7a6a;
            font-size: 0.95rem;
            line-height: 1.6;
        }

        .values-section {
            padding: 4rem 0;
            background: linear-gradient(180deg, #f8fbfa 0%, #ffffff 100%);
            position: relative;
        }
        .values-section::before {
            content: '';
            position: absolute;
            top: -50px;
            left: 50%;
            transform: translateX(-50%);
            width: 200px;
            height: 200px;
            background: rgba(10, 76, 58, 0.03);
            border-radius: 50%;
        }

        .values-container {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 2rem;
        }

        .value-card {
            background: white;
            border-radius: 20px;
            padding: 2rem 1.8rem;
            box-shadow: 0 6px 25px rgba(10, 76, 58, 0.04);
            border: 1px solid rgba(26, 106, 74, 0.06);
            transition: all 0.4s ease;
            text-align: center;
            position: relative;
            overflow: hidden;
        }
        .value-card::before {
            content: '';
            position: absolute;
            inset: 0;
            background: linear-gradient(135deg, rgba(255,255,255,0.7) 0%, rgba(255,255,255,0) 45%, rgba(255,255,255,0.3) 100%);
            pointer-events: none;
            opacity: 0.9;
        }
        .value-card:hover {
            transform: translateY(-10px) scale(1.02);
            box-shadow: 0 20px 50px rgba(10, 76, 58, 0.12);
            border-color: #1a7a5a;
        }

        .value-icon {
            width: 80px;
            height: 80px;
            border-radius: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2rem;
            margin-bottom: 1.2rem;
            transition: all 0.4s ease;
            flex-shrink: 0;
            box-shadow: inset 0 2px 0 rgba(255, 255, 255, 0.8), 0 12px 24px rgba(10, 76, 58, 0.12);
            border: 2px solid rgba(255, 255, 255, 0.85);
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #1a7a5a;
        }

        .value-card h4 {
            font-size: 1.2rem;
            font-weight: 700;
            margin-bottom: 0.8rem;
            color: #0a4c3a;
            transition: color 0.3s ease;
        }
        .value-card:hover .value-card-content h4 { color: #1a7a5a; }

        .value-card-content { position: relative; z-index: 1; }
        .value-card p { color: #5a7a6a; font-size: 0.9rem; line-height: 1.5; }

        .location-section {
            padding: 4rem 0;
            background: linear-gradient(180deg, #f8fbfa 0%, #ffffff 100%);
            position: relative;
        }
        .location-section::before {
            content: '';
            position: absolute;
            top: -50px;
            left: 50%;
            transform: translateX(-50%);
            width: 200px;
            height: 200px;
            background: rgba(10, 76, 58, 0.03);
            border-radius: 50%;
        }

        .location-container {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 3rem;
            align-items: center;
        }

        .location-info { padding-right: 2rem; }
        .location-info h3 {
            font-size: 2.2rem;
            font-weight: 700;
            color: #0a4c3a;
            margin-bottom: 1.5rem;
            display: inline-flex;
            align-items: center;
            gap: 12px;
        }
        .location-info h3 i { font-size: 2rem; }

        .address-card {
            background: white;
            border-radius: 16px;
            padding: 1.8rem;
            box-shadow: 0 6px 30px rgba(10, 76, 58, 0.06);
            border: 1px solid rgba(26, 106, 74, 0.06);
            margin-bottom: 1.5rem;
            transition: all 0.3s;
        }
        .address-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 12px 40px rgba(10, 76, 58, 0.12);
            border-color: #1a7a5a;
        }
        .address-card h4 {
            font-weight: 700;
            color: #0a4c3a;
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .address-card h4 i { color: #1a7a5a; }

        .info-item {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin-bottom: 1rem;
            padding: 0.8rem 0;
            border-bottom: 1px solid rgba(26, 106, 74, 0.04);
        }
        .info-item:last-child { border-bottom: none; }
        .info-item i { font-size: 1.4rem; color: #1a7a5a; flex-shrink: 0; margin-top: 2px; }
        .info-item-label { font-weight: 600; color: #0a4c3a; font-size: 0.9rem; }
        .info-item-value { color: #5a7a6a; font-size: 0.95rem; margin-left: 8px; }

        .map-container {
            background: white;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 6px 30px rgba(10, 76, 58, 0.06);
            border: 1px solid rgba(26, 106, 74, 0.06);
            position: relative;
            height: 400px;
            min-height: 400px;
        }
        .map-container iframe { width: 100%; height: 100%; border: none; }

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
        .footer-grid h4 { color: white; margin-bottom: 1rem; font-size: 1.2rem; }
        .footer-grid a { color: #a0c8ba; display: block; margin: 0.4rem 0; transition: 0.3s; }
        .footer-grid a:hover { color: #f6c445; padding-left: 5px; }
        .footer-grid .contact-info p { margin: 0.3rem 0; }
        .footer-grid .contact-info i { width: 25px; color: #f6c445; }
        .footer-bottom {
            border-top: 1px solid #1a4a3a;
            padding-top: 1.5rem;
            text-align: center;
            font-size: 0.9rem;
            color: #7aaa9a;
        }

        @media (max-width: 1024px) {
            .location-container { grid-template-columns: 1fr; }
            .location-info { padding-right: 0; }
            .map-container { height: 350px; min-height: 350px; }
            .mission-container { grid-template-columns: 1fr; }
        }
        @media (max-width: 768px) {
            .hamburger { display: block; }
            .back-home-btn {
                position: static;
                top: auto;
                left: auto;
                display: inline-block;
                margin-bottom: 1.5rem;
            }
            .mission-card { padding: 1.8rem; }
            .vision-badge { padding: 0.6rem 1.5rem; font-size: 1rem; }
            .vision-content { padding: 1.8rem; }
            .values-container { grid-template-columns: repeat(2, 1fr); }
            .map-container { height: 280px; min-height: 280px; }
            
            nav > ul {
                display: none;
                flex-direction: column;
                width: 100%;
                gap: 0;
                background: white;
                padding: 0.5rem 0;
                margin-top: 1rem;
                border-radius: 12px;
                box-shadow: 0 8px 30px rgba(0, 0, 0, 0.1);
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
                background: #f8fafc;
                margin: 0 0.5rem;
                display: none;
                min-width: auto;
            }
            .dropdown-menu.show { display: block; }
            .dropdown-menu li a { padding: 0.5rem 1.5rem 0.5rem 2.5rem; border-left: none; }
            .dropdown-menu li a:hover { border-left: none; background: #eaf6f6; }
        }
        @media (max-width: 480px) {
            .org-hero h1 { font-size: 2rem; }
            .org-hero p { font-size: 1rem; }
            .mission-card { padding: 1.5rem; }
            .vision-content { padding: 1.5rem; }
            .values-container { grid-template-columns: 1fr; }
            .location-info h3 { font-size: 1.8rem; }
        }
    </style>
</head>
<body>
    <a href="<?php echo BASE_URL; ?>/" class="back-home-btn">
        <i class="fas fa-arrow-left"></i> กลับหน้าหลัก
    </a>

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

    <?php require_once __DIR__ . '/../../header.php'; ?>

    <section class="org-hero">
        <h1><?php echo htmlspecialchars($org_name, ENT_QUOTES, 'UTF-8'); ?></h1>
        <p><?php echo htmlspecialchars($org_slogan, ENT_QUOTES, 'UTF-8'); ?></p>
    </section>

    <!-- ===== VISION SECTION ===== -->
    <section class="vision-section">
        <div class="container">
            <div class="vision-container">
                <div class="vision-badge">
                    <i class="fas fa-eye"></i> วิสัยทัศน์
                </div>
                <div class="vision-content">
                    <h3><i class="fas fa-bullseye"></i> วิสัยทัศน์</h3>
                    <p><?php echo htmlspecialchars($vision, ENT_QUOTES, 'UTF-8'); ?></p>
                </div>
            </div>
        </div>
    </section>

    <!-- ===== MISSION SECTION ===== -->
    <section class="mission-section">
        <div class="container">
            <h2 class="section-title" style="text-align:center; color:#0a4c3a; margin-bottom:3rem; display:inline-block;">
                <i class="fas fa-bullseye" style="font-size:2.5rem; margin-right:15px;"></i>พันธกิจ
            </h2>
            
            <div class="mission-container">
                <?php foreach ($missions as $title => $desc): ?>
                <div class="mission-card">
                    <div class="mission-title">
                        <i class="fas fa-check-circle"></i>
                        <span><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                    <div class="mission-item">
                        <div class="mission-icon">
                            <i class="fas fa-star"></i>
                        </div>
                        <div class="mission-content">
                            <p><?php echo htmlspecialchars($desc, ENT_QUOTES, 'UTF-8'); ?></p>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- ===== VALUES SECTION ===== -->
    <section class="values-section">
        <div class="container">
            <h2 class="section-title" style="text-align:center; color:#0a4c3a; margin-bottom:3rem; display:inline-block;">
                <i class="fas fa-heart" style="font-size:2.5rem; margin-right:15px;"></i>ค่าทำงาน
            </h2>
            
            <div class="values-container">
                <?php foreach ($values as $title => $desc): ?>
                <div class="value-card">
                    <div class="value-icon">
                        <i class="fas fa-star"></i>
                    </div>
                    <div class="value-card-content">
                        <h4><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></h4>
                        <p><?php echo htmlspecialchars($desc, ENT_QUOTES, 'UTF-8'); ?></p>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- ===== LOCATION SECTION ===== -->
    <section class="location-section">
        <div class="container">
            <h2 class="section-title" style="text-align:center; color:#0a4c3a; margin-bottom:3rem; display:inline-block;">
                <i class="fas fa-map-marker-alt" style="font-size:2.5rem; margin-right:15px;"></i>แผนที่และตำแหน่ง
            </h2>
            
            <div class="location-container">
                <div class="location-info">
                    <h3>ตำแหน่งที่ตั้ง</h3>
                    <p>เราอยู่ที่สำนักงานสาธารณสุขอำเภอเทพา ซึ่งเป็นศูนย์กลางดูแลสุขภาพของอำเภอเทพา จังหวัดสงขลา</p>
                    
                    <div class="address-card">
                        <h4><i class="fas fa-map-marker-alt"></i> ที่อยู่</h4>
                        <div class="info-item">
                            <i class="fas fa-map-marker-alt"></i>
                            <span>
                                <span class="info-item-label">ที่อยู่เต็ม:</span>
                                <span class="info-item-value"><?php echo htmlspecialchars($org_address, ENT_QUOTES, 'UTF-8'); ?></span>
                            </span>
                        </div>
                        <div class="info-item">
                            <i class="fas fa-clock"></i>
                            <span>
                                <span class="info-item-label">เวลาการเปิด-ปิด:</span>
                                <span class="info-item-value">08:00 - 17:00 น. (วันจันทร์-วันศุกร์)</span>
                            </span>
                        </div>
                        <div class="info-item">
                            <i class="fas fa-phone-alt"></i>
                            <span>
                                <span class="info-item-label">โทรศัพท์:</span>
                                <span class="info-item-value"><?php echo htmlspecialchars($org_phone, ENT_QUOTES, 'UTF-8'); ?></span>
                            </span>
                        </div>
                        <div class="info-item">
                            <i class="fas fa-envelope"></i>
                            <span>
                                <span class="info-item-label">อีเมล:</span>
                                <span class="info-item-value"><?php echo htmlspecialchars($org_email, ENT_QUOTES, 'UTF-8'); ?></span>
                            </span>
                        </div>
                    </div>
                    
                    <div style="margin-top:1.5rem; padding:1.5rem; background:linear-gradient(135deg,#e8f5f0,#c8e8dc); border-radius:12px;">
                        <h4 style="color:#0a4c3a; margin-bottom:0.8rem; display:inline-flex; align-items:center; gap:8px;"><i class="fas fa-bus"></i> วิธีไป</h4>
                        <p style="color:#5a7a6a; font-size:0.95rem; margin:0;">จากอำเภอเทพา ให้ขับรถช้าๆ ไปทางทิศตะวันออก ไปรอblvd เกษตรขันต์ จะเห็นสายบัดเต็นท์สีเขียวของสำนักงาน</p>
                    </div>
                </div>
                
                <div class="map-container">
                    <iframe 
                        src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d3919.1234567890123!2d100.250000!3d7.483333!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x30da1234567890ab%3A0x1234567890abcdef!2s%E0%B8%8A%E0%B8%B3%E0%B8%9E%E0%B8%B2%E0%B8%A5%E0%B8%B2%E0%B8%9E%E0%B8%B9%E0%B8%B2%E0%B9%80%E0%B8%8A%E0%B8%B9%E0%B8%81%E0%B8%B2%E0%B8%A5%E0%B8%A1%E0%B8%B2%E0%B8%97%E0%B8%B5%E0%B8%9A%E0%B8%97%E0%B8%B5%E0%B8%81%E0%B8%B2%E0%B8%A5%E0%B8%94%E0%B8%B7%E0%B8%AD%E0%B8%8A%E0%B8%B9%E0%B8%81%E0%B8%B2%E0%B8%A5%E0%B8%A1%E0%B8%B2!5e0!3m2!1sth!2sth!4v1712345678901!5m2!1sth!2sth" 
                        allowfullscreen="" 
                        loading="lazy"
                        referrerpolicy="no-referrer-when-downgrade">
                    </iframe>
                </div>
            </div>
        </div>
    </section>

    <footer>
        <div class="container">
            <div class="footer-grid">
                <div class="contact-info">
                    <h4><i class="fas fa-hospital" style="margin-right:8px;"></i>สำนักงานสาธารณสุขอำเภอเทพา</h4>
                    <p><i class="fas fa-map-marker-alt"></i> เลขที่ 190 ถ.เกษตรขันต์ อ.เทพา จ.สงขลา 90150</p>
                    <p><i class="fas fa-phone-alt"></i> โทร: (074) 376-296</p>
                    <p><i class="fas fa-envelope"></i> admin@thephadho.moph.go.th</p>
                </div>
                <div>
                    <h4><i class="fas fa-link" style="margin-right:8px;"></i>ลิงก์สำคัญ</h4>
                    <a href="<?php echo BASE_URL; ?>/">หน้าแรก</a>
                    <a href="<?php echo BASE_URL; ?>/page/web/web_org.php">ข้อมูลพื้นฐาน</a>
                    <a href="<?php echo BASE_URL; ?>/page/web/web_mission.php">วิสัยทัศน์ พันธกิจ</a>
                    <a href="#">ข่าวสาร</a>
                </div>
                <div>
                    <h4><i class="fas fa-clock" style="margin-right:8px;"></i>เวลาทำการ</h4>
                    <p style="margin:0.3rem 0;"><i class="fas fa-calendar-check" style="color:#f6c445;"></i> วันจันทร์-วันศุกร์</p>
                    <p style="margin:0.3rem 0;">เวลา 08:00 - 17:00 น.</p>
                </div>
                <div>
                    <h4><i class="fas fa-share-alt" style="margin-right:8px;"></i>ติดตามเรา</h4>
                    <a href="#"><i class="fab fa-facebook-square"></i> Facebook</a>
                    <a href="#"><i class="fab fa-line"></i> Line Official</a>
                    <a href="#"><i class="fab fa-youtube"></i> YouTube</a>
                </div>
            </div>
            <div class="footer-bottom">
                &copy; <?php echo date('Y'); ?> สำนักงานสาธารณสุขอำเภอเทพา | ออกแบบและพัฒนาเพื่อชุมชนสุขภาพดี
            </div>
        </div>
    </footer>

    <script>
        (function(){
            var canAccess = <?php echo $can_access ? 'true' : 'false'; ?>;
            var visitorAlert = <?php echo $visitor_alert ? 'true' : 'false'; ?>;

            if (visitorAlert) {
                window.showSwal({
                    icon: 'info',
                    title: 'สถานะผู้มาเยือน',
                    text: 'คุณยังไม่ได้ลงทะเบียนใช้งาน กรุณาติดต่อผู้ดูแลระบบ',
                    confirmButtonColor: '#1a7a5a',
                    confirmButtonText: 'ตกลง'
                });
            }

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

            const menuToggle = document.getElementById('menuToggle');
            const navMenu = document.getElementById('navMenu');

            if (menuToggle && navMenu) {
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
            }

            const logoutLink = document.querySelector('a.logout-link');
            if (logoutLink) {
                logoutLink.addEventListener('click', function(e) {
                    e.preventDefault();
                    if (window.confirm('คุณต้องการออกจากระบบใช่หรือไม่?')) {
                        window.location.href = logoutLink.getAttribute('href');
                    }
                });
            }

            // นาฬิกาจับเวลาถอยหลัง 14 นาที อัตโนมัติออกจากระบบ
            const sessionTimerEl = document.getElementById('sessionTimer');
            if (sessionTimerEl) {
                let remaining = 14 * 60;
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
                        window.showSwal({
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
                        window.showSwal({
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

            console.log('✅ web_mission.php - ควบคุมการเข้าถึงลิงก์เรียบร้อย (canAccess=' + canAccess + ')');
        })();
    </script>
</body>
</html>