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
    if (($role == 'admin' || $role == 'user' || $role == 'public' || $role == 'citizen') && $m_web == 1) {
        $can_access = true;
    } else {
        // เป็นผู้มาเยือน (visitor)
        $visitor_message = true;
        $_SESSION['visitor'] = true;
    }
} else {
    // ผู้มาเยือน (ไม่ล็อกอิน)
    // ตรวจสอบการเข้าสู่ระบบสำหรับประชาชน
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login_public'])) {
        $idcard = trim($_POST['idcard'] ?? '');
        $mobile = trim($_POST['mobile'] ?? '');
        $idcard = preg_replace('/[^0-9]/', '', $idcard);
        $mobile = preg_replace('/[^0-9]/', '', $mobile);
        if (!empty($idcard) && !empty($mobile)) {
            // ค้นหาผู้ใช้ในตาราง person
            $stmt = $pdo->prepare("SELECT * FROM person WHERE REPLACE(REPLACE(idcard, ' ', ''), '-', '') = ? AND REPLACE(REPLACE(mobile, ' ', ''), '-', '') = ? AND status = 'active' AND m_web = 1");
            $stmt->execute([$idcard, $mobile]);
            $person = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($person) {
                // ตั้งค่าการเข้าสู่ระบบ
                $_SESSION['logged_in'] = true;
                $_SESSION['user_role'] = 'public';
                $_SESSION['user_name'] = $person['fullname'] ?? $person['name'] ?? 'ประชาชน';
                $_SESSION['m_web'] = $person['m_web'] ?? 1;
                $_SESSION['id'] = $person['id'];
                $_SESSION['mobile'] = $person['mobile'];
                $_SESSION['hospcode'] = $person['hospcode'];
                $_SESSION['status'] = $person['status'];
                // เปลี่ยน URL กลับไปยังหน้าเดิม
                header('Location: ' . $_SERVER['PHP_SELF']);
                exit;
            } else {
                $_SESSION['login_success'] = false;
                $_SESSION['login_error'] = 'ข้อมูลไม่ถูกต้อง กรุณาตรวจสอบเลขบัตรประชาชนและเบอร์โทรศัพท์';
            }
        }
    }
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
        'เอกสาร' => 'fa-file-alt',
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
$per_page = 12;
$offset = ($page - 1) * $per_page;

$search_performed = false;
$search_results = [];
$total_results = 0;
$total_pages = 0;
$category_list = [];

// ============================================================
// ดึงหมวดหมู่เอกสารทั้งหมด
// ============================================================
try {
    $stmt = $pdo->query("SELECT id, name FROM web_document_categories WHERE status = 'active' ORDER BY sort_order, name");
    $category_list = $stmt->fetchAll();
} catch (PDOException $e) {
    $category_list = [];
}

// ============================================================
// ดึงเอกสารตามเงื่อนไข
// ============================================================
$sql = "SELECT d.*, c.name as category_name
        FROM web_documents d
        LEFT JOIN web_document_categories c ON d.category_id = c.id
        WHERE d.status = 'published'";
$count_sql = "SELECT COUNT(*) FROM web_documents d WHERE d.status = 'published'";
$params = [];

if (!empty($search_query)) {
    $search_performed = true;
    $sql .= " AND (d.title LIKE :search OR d.description LIKE :search OR d.original_name LIKE :search OR c.name LIKE :search)";
    $count_sql = "SELECT COUNT(*) FROM web_documents d 
                  LEFT JOIN web_document_categories c ON d.category_id = c.id 
                  WHERE d.status = 'published' 
                  AND (d.title LIKE :search OR d.description LIKE :search OR d.original_name LIKE :search OR c.name LIKE :search)";
    $params[':search'] = '%' . $search_query . '%';
}

if ($category_filter > 0) {
    $sql .= " AND d.category_id = :category";
    $count_sql .= " AND d.category_id = :category";
    $params[':category'] = $category_filter;
}

$sql .= " ORDER BY d.created_at DESC, d.id DESC LIMIT :offset, :per_page";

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
}

// ============================================================
// ดึงเอกสารล่าสุด (Featured) – 4 รายการ
// ============================================================
$featured_docs = [];
try {
    $stmt = $pdo->query("
        SELECT d.*, c.name as category_name
        FROM web_documents d
        LEFT JOIN web_document_categories c ON d.category_id = c.id
        WHERE d.status = 'published'
        ORDER BY d.download_count DESC, d.created_at DESC
        LIMIT 4
    ");
    $featured_docs = $stmt->fetchAll();
} catch (PDOException $e) {
    $featured_docs = [];
}

// ============================================================
// ฟังก์ชันฟอร์แมตขนาดไฟล์
// ============================================================
function formatFileSize($bytes) {
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    }
    return $bytes . ' bytes';
}

// ============================================================
// ฟังก์ชันหาไอคอนตามนามสกุลไฟล์
// ============================================================
function getFileIcon($filename) {
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $icons = [
        'pdf' => 'fa-file-pdf',
        'doc' => 'fa-file-word',
        'docx' => 'fa-file-word',
        'xls' => 'fa-file-excel',
        'xlsx' => 'fa-file-excel',
        'ppt' => 'fa-file-powerpoint',
        'pptx' => 'fa-file-powerpoint',
        'zip' => 'fa-file-archive',
        'rar' => 'fa-file-archive',
        'txt' => 'fa-file-alt',
        'jpg' => 'fa-file-image',
        'jpeg' => 'fa-file-image',
        'png' => 'fa-file-image',
    ];
    return $icons[$ext] ?? 'fa-file';
}

function getFileColor($filename) {
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $colors = [
        'pdf' => '#c62828',
        'doc' => '#1565c0', 'docx' => '#1565c0',
        'xls' => '#2e7d32', 'xlsx' => '#2e7d32',
        'ppt' => '#e65100', 'pptx' => '#e65100',
        'zip' => '#6a1b9a', 'rar' => '#6a1b9a',
        'txt' => '#616161',
        'jpg' => '#00695c', 'jpeg' => '#00695c', 'png' => '#00695c',
    ];
    return $colors[$ext] ?? '#616161';
}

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
    <title>เอกสารดาวน์โหลด - สำนักงานสาธารณสุขอำเภอเทพา</title>

    <meta name="description" content="ดาวน์โหลดเอกสาร รายงานการประชุม วาระการประชุม แบบฟอร์ม และเอกสารเผยแพร่จากสำนักงานสาธารณสุขอำเภอเทพา">
    <meta name="keywords" content="สสอ.เทพา, ดาวน์โหลดเอกสาร, รายงานการประชุม, แบบฟอร์ม, เอกสารเผยแพร่">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="<?php echo BASE_URL; ?>/page/document/document_main.php">

    <meta property="og:title" content="เอกสารดาวน์โหลด - สำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:description" content="ดาวน์โหลดเอกสาร รายงานการประชุม และแบบฟอร์มจากสำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:url" content="<?php echo BASE_URL; ?>/page/document/document_main.php">
    <meta property="og:type" content="website">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>
        * { margin:0; padding:0; box-sizing:border-box; }
        body { font-family: 'Kanit', sans-serif; color: #1a2a3a; line-height: 1.7; background: #f0f7f4; }
        .container { max-width: 1200px; margin: 0 auto; padding: 0 20px; }
        a { text-decoration: none; color: inherit; }

        .top-bar { background: linear-gradient(135deg, #0a4c3a 0%, #1a6a4a 100%); color: #d4ece4; padding: 0.4rem 0; font-size: 0.9rem; }
        .top-bar .container { display: flex; justify-content: space-between; flex-wrap: wrap; gap: 0.5rem 1rem; }
        .top-bar a { color: #a8d4c8; margin: 0 0.5rem; transition: 0.3s; }
        .top-bar a:hover { color: #f6c445; }
        .top-bar .emergency { color: #ff6b6b; font-weight: 700; }

        header { background: rgba(255,255,255,0.92); backdrop-filter: blur(12px); box-shadow: 0 4px 30px rgba(10,76,58,0.12); position: sticky; top:0; z-index:100; padding:0.5rem 0; border-bottom:2px solid rgba(26,106,74,0.15); }
        .header-flex { display:flex; justify-content:space-between; align-items:center; gap:1rem; }
        .logo { display:flex; align-items:center; gap:12px; flex-shrink:0; }
        .logo-image { width:55px; height:55px; object-fit:contain; border-radius:14px; background:linear-gradient(135deg,#e8f5f0,#c8e8dc); padding:4px; box-shadow:0 2px 12px rgba(10,76,58,0.15); }
        .logo h1 { font-size:1.2rem; font-weight:800; background:linear-gradient(135deg,#0a4c3a,#1a7a5a); -webkit-background-clip:text; -webkit-text-fill-color:transparent; background-clip:text; line-height:1.2; }
        .logo span { font-weight:300; font-size:0.7rem; display:block; color:#4a7a6a; margin-top:-2px; -webkit-text-fill-color:#4a7a6a; }

        nav { flex:1; overflow:visible; }
        nav > ul { display:flex; list-style:none; gap:0.15rem; font-weight:500; align-items:center; flex-wrap:wrap; justify-content:flex-end; margin:0; padding:0; }
        nav > ul > li { position:relative; }
        nav > ul > li > a { color:#1a4a3a; padding:0.4rem 0.8rem; border-radius:8px; transition:all 0.3s; font-size:0.9rem; display:flex; align-items:center; gap:6px; white-space:nowrap; font-weight:500; }
        nav > ul > li > a i { font-size:0.85rem; color:#1a7a5a; transition:0.3s; }
        nav > ul > li > a i.fa-chevron-down { font-size:0.55rem; color:#4a7a6a; margin-left:2px; }
        nav > ul > li > a:hover, nav > ul > li > a.active { background:linear-gradient(135deg,#e8f5f0,#c8e8dc); color:#0a4c3a; }
        nav > ul > li > a.nav-cta { background:linear-gradient(135deg,#0a4c3a,#1a7a5a); color:white!important; padding:0.4rem 1.4rem!important; border-radius:30px; font-size:0.85rem; box-shadow:0 4px 15px rgba(10,76,58,0.25); font-weight:600; }
        nav > ul > li > a.nav-cta i { color:white!important; }
        nav > ul > li > a.nav-cta:hover { transform:translateY(-2px); box-shadow:0 6px 25px rgba(10,76,58,0.35); }

        .dropdown-menu { position:absolute; top:100%; left:0; min-width:230px; background:rgba(255,255,255,0.96); backdrop-filter:blur(12px); border-radius:14px; box-shadow:0 20px 60px rgba(10,76,58,0.15); padding:0.5rem 0; opacity:0; visibility:hidden; transform:translateY(8px) scale(0.97); transition:all 0.3s cubic-bezier(0.4,0,0.2,1); z-index:1000; border:1px solid rgba(26,106,74,0.1); list-style:none; margin:0; }
        .dropdown-menu.show { opacity:1; visibility:visible; transform:translateY(0) scale(1); }
        .dropdown-menu li a { display:flex; align-items:center; gap:12px; padding:0.55rem 1.2rem; color:#1a3a3a; font-weight:400; font-size:0.85rem; transition:all 0.2s; border-left:3px solid transparent; }
        .dropdown-menu li a:hover { background:linear-gradient(135deg,#e8f5f0,#d4ece4); color:#0a4c3a; border-left-color:#1a7a5a; }
        .dropdown-menu li a i { width:20px; color:#1a7a5a; font-size:0.85rem; text-align:center; }
        .dropdown-menu .divider { height:1px; background:linear-gradient(to right,transparent,#c8e8dc,transparent); margin:0.3rem 1rem; }
        .dropdown-menu-right { left:auto; right:0; }

        .user-cta { padding:0.2rem 0.6rem; display:flex; align-items:center; gap:8px; }
        .avatar-sm { width:30px; height:30px; display:inline-flex; align-items:center; justify-content:center; border-radius:50%; background:linear-gradient(135deg,#e8f5f0,#c8e8dc); color:#0a4c3a; font-weight:700; font-size:0.8rem; }
        .user-text { font-weight:600; color:#0a4c3a; max-width:110px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .user-dropdown { min-width:280px; padding:0.5rem; }
        .dropdown-user-card { display:flex; gap:14px; align-items:center; padding:0.6rem 0.8rem; }
        .avatar-lg { width:64px; height:64px; border-radius:14px; background:linear-gradient(135deg,#e8f5f0,#c8e8dc); display:flex; align-items:center; justify-content:center; font-size:1.6rem; color:#0a4c3a; font-weight:800; }
        .user-card-right .name { font-weight:700; color:#0a4c3a; font-size:1.05rem; }
        .user-card-right .email { color:#5a7a6a; font-size:0.85rem; }
        .user-card-right .meta { color:#4a7a6a; font-size:0.8rem; }
        .dropdown-menu li a.logout-link { color:#b91c1c; font-weight:600; }
        .dropdown-menu li a.logout-link:hover { background:#fff0f0; color:#7f1d1d; border-left-color:#b91c1c; }

        .search-form { display:flex; align-items:center; background:linear-gradient(135deg,#f0f7f4,#e8f5f0); border-radius:30px; padding:0.15rem 0.15rem 0.15rem 1rem; margin-left:0.5rem; border:1px solid rgba(26,106,74,0.12); transition:all 0.3s; }
        .search-form:focus-within { border-color:#1a7a5a; box-shadow:0 0 0 3px rgba(26,106,74,0.15); }
        .search-form input { border:none; background:transparent; padding:0.3rem 0.5rem; font-family:'Kanit',sans-serif; font-size:0.85rem; outline:none; width:120px; transition:0.3s; color:#1a4a3a; }
        .search-form input:focus { width:180px; }
        .search-form button { background:linear-gradient(135deg,#0a4c3a,#1a7a5a); color:white; border:none; border-radius:30px; padding:0.3rem 1rem; cursor:pointer; font-size:0.8rem; transition:all 0.3s; font-family:'Kanit',sans-serif; }
        .search-form button:hover { transform:scale(1.03); }

        .hamburger { display:none; font-size:1.5rem; cursor:pointer; background:none; border:none; color:#0a4c3a; }

        /* ===== DOCUMENT HERO ===== */
        .doc-hero {
            background: linear-gradient(135deg, #e65100 0%, #f57c00 40%, #ff9800 100%);
            padding: 4rem 0; color: white; margin-bottom: 2rem;
            position: relative; overflow: hidden;
        }
        .doc-hero::before { content:''; position:absolute; top:-50%; right:-20%; width:600px; height:600px; background:rgba(255,255,255,0.03); border-radius:50%; pointer-events:none; }
        .doc-hero::after { content:''; position:absolute; bottom:-30%; left:-10%; width:400px; height:400px; background:rgba(255,255,255,0.02); border-radius:50%; pointer-events:none; }
        .doc-hero .container { position:relative; z-index:1; }
        .doc-hero h2 { font-size:2.8rem; font-weight:800; margin-bottom:0.5rem; }
        .doc-hero h2 i { color:#ffecb3; margin-right:0.8rem; }
        .doc-hero .subtitle { font-size:1.15rem; opacity:0.9; margin-bottom:1.5rem; max-width:600px; }
        .doc-hero .search-form { display:flex; gap:0.5rem; flex-wrap:wrap; max-width:700px; background:transparent; padding:0; border:none; box-shadow:none; }
        .doc-hero .search-form input[type="text"] { flex:1; min-width:200px; padding:0.9rem 1.5rem; border:none; border-radius:50px; font-size:1rem; font-family:'Kanit',sans-serif; outline:none; box-shadow:0 4px 20px rgba(0,0,0,0.1); background:white; color:#1a3a3a; }
        .doc-hero .search-form button { padding:0.9rem 2.5rem; border:none; border-radius:50px; background:linear-gradient(135deg,#ffecb3,#fff8e1); color:#e65100; font-weight:700; font-size:1rem; cursor:pointer; transition:all 0.3s; font-family:'Kanit',sans-serif; box-shadow:0 4px 20px rgba(255,236,179,0.3); }
        .doc-hero .search-form button:hover { transform:translateY(-2px); box-shadow:0 8px 35px rgba(255,236,179,0.4); }

        .filter-tabs { display:flex; gap:0.5rem; flex-wrap:wrap; margin-top:1.5rem; }
        .filter-tabs a { padding:0.5rem 1.4rem; border-radius:50px; background:rgba(255,255,255,0.08); color:white; text-decoration:none; font-size:0.9rem; transition:all 0.3s; border:1px solid rgba(255,255,255,0.15); font-weight:500; backdrop-filter:blur(4px); }
        .filter-tabs a:hover, .filter-tabs a.active { background:#ffecb3; color:#e65100; border-color:#ffecb3; transform:translateY(-2px); }
        .filter-tabs a .badge-count { background:rgba(0,0,0,0.2); padding:0.1rem 0.5rem; border-radius:20px; font-size:0.7rem; margin-left:0.3rem; }

        /* ===== STATS ROW ===== */
        .stats-row { display:grid; grid-template-columns:repeat(3, 1fr); gap:16px; margin-bottom:2rem; }
        .stat-card { background:white; border-radius:16px; padding:1.5rem; box-shadow:0 4px 25px rgba(0,0,0,0.04); border:1px solid rgba(0,0,0,0.02); transition:all 0.3s; display:flex; align-items:center; gap:16px; }
        .stat-card:hover { transform:translateY(-4px); box-shadow:0 12px 40px rgba(0,0,0,0.08); }
        .stat-card .stat-icon { width:52px; height:52px; border-radius:14px; display:flex; align-items:center; justify-content:center; font-size:1.5rem; flex-shrink:0; }
        .stat-card .stat-icon.orange { background:#fff3e0; color:#e65100; }
        .stat-card .stat-icon.green { background:#e8f5e9; color:#2e7d32; }
        .stat-card .stat-icon.blue { background:#e3f2fd; color:#1565c0; }
        .stat-card .stat-info .stat-number { font-size:1.6rem; font-weight:700; color:#1a1a2e; line-height:1; }
        .stat-card .stat-info .stat-label { font-size:0.8rem; color:#888; margin-top:4px; }

        /* ===== FEATURED DOCS ===== */
        .featured-docs { padding:2.5rem 0; background:white; border-bottom:1px solid rgba(26,106,74,0.06); }
        .featured-docs .section-title { font-size:1.8rem; font-weight:700; color:#e65100; margin-bottom:1.5rem; display:flex; align-items:center; gap:0.8rem; }
        .featured-docs .section-title i { color:#ff9800; }
        .featured-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(280px, 1fr)); gap:1.5rem; }
        .featured-doc-card {
            background: linear-gradient(135deg, #fff8e1, #fff3e0);
            border-radius: 16px; padding: 1.5rem;
            border: 1px solid rgba(230, 81, 0, 0.1);
            transition: all 0.3s ease;
            display: flex; align-items: flex-start; gap: 1rem;
            cursor: pointer;
        }
        .featured-doc-card:hover { transform: translateY(-4px); box-shadow: 0 12px 40px rgba(230,81,0,0.15); }
        .featured-doc-card .doc-icon-big {
            width: 56px; height: 56px; border-radius: 14px;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.8rem; flex-shrink: 0;
            background: white; box-shadow: 0 2px 12px rgba(0,0,0,0.08);
        }
        .featured-doc-card .doc-info { flex: 1; }
        .featured-doc-card .doc-info h4 { font-size:1rem; color:#1a1a2e; margin-bottom:0.3rem; line-height:1.3; }
        .featured-doc-card .doc-info h4 a:hover { color:#e65100; }
        .featured-doc-card .doc-info .doc-meta { font-size:0.8rem; color:#888; }
        .featured-doc-card .doc-info .doc-meta i { margin-right:4px; color:#e65100; }
        .featured-doc-card .doc-download {
            display: inline-flex; align-items: center; gap: 6px;
            margin-top: 0.8rem;
            padding: 0.3rem 1rem;
            background: #e65100; color: white;
            border-radius: 30px; font-size: 0.8rem; font-weight: 600;
            transition: 0.3s;
        }
        .featured-doc-card .doc-download:hover { background: #bf360c; transform: translateY(-2px); }
        .featured-doc-card .doc-detail-link {
            display: inline-flex; align-items: center; gap: 6px;
            margin-top: 0.8rem; margin-left: 0.5rem;
            padding: 0.3rem 1rem;
            background: transparent; color: #e65100;
            border: 1px solid #e65100;
            border-radius: 30px; font-size: 0.8rem; font-weight: 600;
            transition: 0.3s;
        }
        .featured-doc-card .doc-detail-link:hover { background: #fff3e0; }

        /* ===== DOCUMENT LIST ===== */
        .doc-list-section { padding:3rem 0 4rem; }
        .doc-list-section .section-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:2rem; flex-wrap:wrap; gap:1rem; }
        .doc-list-section .section-header h2 { font-size:1.8rem; font-weight:700; color:#0a4c3a; }
        .doc-list-section .section-header .result-count { color:#5a7a6a; font-size:0.95rem; background:white; padding:0.3rem 1.2rem; border-radius:30px; border:1px solid rgba(26,106,74,0.1); }
        
        .doc-table-card { background:white; border-radius:20px; overflow:hidden; box-shadow:0 4px 25px rgba(10,76,58,0.04); border:1px solid rgba(26,106,74,0.06); }
        .table-responsive { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; font-size:0.9rem; min-width:800px; }
        table th { background:#f8f9fc; text-align:left; padding:14px 18px; border-bottom:2px solid #eef0f4; font-weight:600; color:#444; font-size:0.78rem; text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; }
        table td { padding:14px 18px; border-bottom:1px solid #f0f2f5; vertical-align:middle; }
        table tbody tr { transition:all 0.2s; cursor: pointer; }
        table tbody tr:hover { background:#fafbfd; }

        .doc-name-cell { display:flex; align-items:center; gap:12px; }
        .doc-icon-sm {
            width:40px; height:40px; border-radius:10px;
            display:flex; align-items:center; justify-content:center;
            font-size:1.2rem; flex-shrink:0;
        }
        .doc-title { font-weight:600; color:#1a1a2e; }
        .doc-title:hover { color:#e65100; }
        .doc-desc { font-size:0.8rem; color:#888; margin-top:2px; }

        .btn-download-sm {
            display:inline-flex; align-items:center; gap:6px;
            padding:6px 16px; border-radius:30px; font-weight:600;
            font-size:0.8rem; transition:all 0.3s; font-family:'Kanit',sans-serif;
            background:#e65100; color:white; white-space:nowrap;
        }
        .btn-download-sm:hover { background:#bf360c; transform:translateY(-2px); box-shadow:0 4px 15px rgba(230,81,0,0.3); }
        .btn-external-sm {
            display:inline-flex; align-items:center; gap:6px;
            padding:6px 16px; border-radius:30px; font-weight:600;
            font-size:0.8rem; transition:all 0.3s; font-family:'Kanit',sans-serif;
            background:#1565c0; color:white; white-space:nowrap;
        }
        .btn-external-sm:hover { background:#0d47a1; transform:translateY(-2px); box-shadow:0 4px 15px rgba(21,101,192,0.3); }
        .btn-detail-sm {
            display:inline-flex; align-items:center; gap:6px;
            padding:6px 16px; border-radius:30px; font-weight:600;
            font-size:0.8rem; transition:all 0.3s; font-family:'Kanit',sans-serif;
            background:transparent; color:#e65100; border:1px solid #e65100; white-space:nowrap;
            margin-left: 6px;
        }
        .btn-detail-sm:hover { background:#fff3e0; }

        .category-badge { display:inline-block; padding:3px 12px; border-radius:20px; font-size:0.75rem; font-weight:500; background:#f0f7f4; color:#1a7a5a; }

        /* ===== PAGINATION ===== */
        .pagination { display:flex; justify-content:center; align-items:center; gap:0.5rem; margin-top:3rem; flex-wrap:wrap; }
        .pagination a, .pagination span { padding:0.5rem 1.2rem; border-radius:10px; text-decoration:none; color:#1a4a3a; font-weight:600; transition:all 0.3s; border:1px solid rgba(26,106,74,0.1); background:white; min-width:44px; text-align:center; }
        .pagination a:hover { background:#e65100; color:white; border-color:#e65100; transform:translateY(-2px); }
        .pagination .active { background:#e65100; color:white; border-color:#e65100; }
        .pagination .disabled { opacity:0.4; cursor:not-allowed; }
        .pagination .page-info { color:#5a7a6a; font-size:0.85rem; padding:0.5rem 1rem; border:none; background:transparent; }

        /* ===== NO RESULTS ===== */
        .no-results { text-align:center; padding:4rem 2rem; background:white; border-radius:16px; border:1px solid rgba(26,106,74,0.06); }
        .no-results i { font-size:4rem; color:#b0d4c8; margin-bottom:1rem; }
        .no-results h3 { font-size:1.5rem; color:#0a4c3a; margin-bottom:0.5rem; }
        .no-results p { color:#5a7a6a; }
        .no-results .btn-back { display:inline-block; margin-top:1rem; background:linear-gradient(135deg,#e65100,#f57c00); color:white; padding:0.6rem 2rem; border-radius:50px; transition:0.3s; }
        .no-results .btn-back:hover { transform:translateY(-2px); box-shadow:0 8px 25px rgba(230,81,0,0.25); }

        /* ===== CTA ===== */
        .cta-section { padding:4rem 0; background:linear-gradient(135deg,#e65100 0%,#f57c00 100%); color:white; text-align:center; }
        .cta-section h3 { font-size:2.2rem; margin-bottom:1rem; }
        .cta-section h3 i { color:#ffecb3; margin-right:0.8rem; }
        .cta-section p { font-size:1.1rem; opacity:0.9; max-width:600px; margin:0 auto 2rem; }
        .cta-section .btn-group { display:flex; gap:1rem; justify-content:center; flex-wrap:wrap; }
        .cta-section .btn-primary { background:linear-gradient(135deg,#ffecb3,#fff8e1); color:#e65100; padding:0.7rem 2.2rem; border-radius:50px; font-weight:700; border:none; cursor:pointer; transition:0.3s; font-family:'Kanit',sans-serif; font-size:0.95rem; box-shadow:0 4px 25px rgba(255,236,179,0.3); }
        .cta-section .btn-primary:hover { transform:translateY(-3px); box-shadow:0 8px 40px rgba(255,236,179,0.4); }
        .cta-section .btn-outline { background:transparent; color:white; border:2px solid rgba(255,255,255,0.4); padding:0.7rem 2.2rem; border-radius:50px; font-weight:700; cursor:pointer; transition:0.3s; font-family:'Kanit',sans-serif; font-size:0.95rem; }
        .cta-section .btn-outline:hover { background:white; color:#e65100; }

        /* ===== FOOTER ===== */
        footer { background:#0a3a2e; color:#b0d4c8; padding:3rem 0 1.5rem; }
        .footer-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:2rem; margin-bottom:2rem; }
        .footer-grid h4 { color:white; margin-bottom:1rem; font-size:1.2rem; }
        .footer-grid a { color:#a0c8ba; display:block; margin:0.4rem 0; transition:0.3s; }
        .footer-grid a:hover { color:#f6c445; padding-left:5px; }
        .footer-grid .contact-info p { margin:0.3rem 0; }
        .footer-grid .contact-info i { width:25px; color:#f6c445; }
        .footer-bottom { border-top:1px solid #1a4a3a; padding-top:1.5rem; text-align:center; font-size:0.9rem; color:#7aaa9a; }

        /* ===== RESPONSIVE ===== */
        @media (max-width:1200px) { nav > ul { gap:0.1rem; } nav > ul > li > a { font-size:0.82rem; padding:0.3rem 0.5rem; } .logo h1 { font-size:1rem; } }
        @media (max-width:992px) {
            .doc-hero h2 { font-size:2.2rem; }
            .stats-row { grid-template-columns:1fr 1fr; }
            .featured-grid { grid-template-columns:1fr 1fr; }
        }
        @media (max-width:768px) {
            .top-bar .container { flex-direction:column; align-items:center; text-align:center; }
            .hamburger { display:block; }
            .header-flex { flex-wrap:wrap; }
            nav > ul { display:none; flex-direction:column!important; width:100%; gap:0; background:rgba(255,255,255,0.98); backdrop-filter:blur(12px); padding:0.5rem 0; margin-top:1rem; border-radius:16px; box-shadow:0 8px 40px rgba(10,76,58,0.12); }
            nav > ul.open { display:flex; }
            nav > ul > li { width:100%; }
            nav > ul > li > a { padding:0.7rem 1.5rem; border-radius:0; white-space:normal; font-size:0.95rem; }
            nav > ul > li > a.nav-cta { margin:0.5rem 1rem; text-align:center; justify-content:center; }
            .dropdown-menu { position:static; box-shadow:none; border:none; border-radius:0; padding:0; opacity:1; visibility:visible; transform:none; background:#f0f7f4; margin:0 0.5rem; display:none; min-width:auto; backdrop-filter:none; }
            .dropdown-menu.show { display:block; }
            .dropdown-menu li a { padding:0.5rem 1.5rem 0.5rem 2.5rem; border-left:none; }
            .search-form { margin-left:0; width:calc(100% - 2rem); margin:0 1rem; border-radius:10px; }
            .search-form input { width:100%; padding:0.5rem; }
            .search-form input:focus { width:100%; }
            .doc-hero { padding:3rem 0; }
            .doc-hero h2 { font-size:1.8rem; }
            .doc-hero .search-form input[type="text"] { min-width:100%; }
            .doc-hero .search-form button { width:100%; justify-content:center; }
            .filter-tabs a { font-size:0.8rem; padding:0.3rem 1rem; }
            .stats-row { grid-template-columns:1fr; }
            .featured-grid { grid-template-columns:1fr; }
            table { font-size:0.75rem; min-width:600px; }
            table th, table td { padding:8px 12px; }
            .btn-download-sm, .btn-external-sm, .btn-detail-sm { padding:4px 12px; font-size:0.7rem; }
        }
        @media (max-width:480px) {
            .logo h1 { font-size:0.9rem; }
            .doc-hero h2 { font-size:1.5rem; }
            .doc-hero .subtitle { font-size:0.9rem; }
            .filter-tabs a { font-size:0.75rem; padding:0.25rem 0.8rem; }
            .doc-table-card { border-radius:12px; }
            table { font-size:0.7rem; min-width:450px; }
            table th, table td { padding:6px 10px; }
            .doc-icon-sm { width:32px; height:32px; font-size:1rem; }
            .pagination a, .pagination span { padding:0.3rem 0.6rem; font-size:0.8rem; min-width:32px; }
            .btn-detail-sm { margin-left: 0; margin-top: 4px; }
        }
    </style>
</head>
<body>
    <!-- ===== TOP BAR ===== -->
    <div class="top-bar">
        <div class="container">
            <div><i class="fas fa-map-marker-alt"></i> เลขที่ 190 ถ.เกษตรขันต์ อ.เทพา จ.สงขลา 90150</div>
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
            <button class="hamburger" id="menuToggle" aria-label="เมนู"><i class="fas fa-bars"></i></button>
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
                                <div class="user-card-left"><div class="avatar-lg"><?php echo htmlspecialchars(mb_substr($user_name,0,1,'UTF-8'), ENT_QUOTES, 'UTF-8'); ?></div></div>
                                <div class="user-card-right">
                                    <div class="name"><?php echo htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="email"><?php echo htmlspecialchars($user_email, ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="meta"><?php echo $user_role ? 'บทบาท: '.htmlspecialchars($user_role, ENT_QUOTES, 'UTF-8') : ''; ?> <?php echo $user_hosp ? ' | หน่วยงาน: '.htmlspecialchars($user_hosp, ENT_QUOTES, 'UTF-8') : ''; ?></div>
                                </div>
                            </li>
                            <li class="divider"></li>
                            <li><a href="<?php echo BASE_PATH; ?>/profile.php"><i class="fas fa-user-circle"></i> ดูโปรไฟล์</a></li>
                            <li><a href="<?php echo BASE_PATH; ?>/page/admin/main_admin.php"><i class="fas fa-cog"></i> ตั้งค่าระบบ</a></li>
                            <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php"><i class="fas fa-file-alt"></i> จัดการเอกสาร</a></li>
                            <li class="divider"></li>
                            <li><a href="<?php echo BASE_PATH; ?>/logout.php" class="logout-link"><i class="fas fa-sign-out-alt"></i> ออกจากระบบ</a></li>
                        </ul>
                        <?php else: ?>
                        <a href="<?php echo BASE_PATH; ?>/login.php" class="nav-cta"><i class="fas fa-sign-in-alt"></i> ลงชื่อเข้าใช้งาน</a>
                        <?php endif; ?>
                    </li>
                    <li style="display:flex;align-items:center;list-style:none;">
                        <form class="search-form" action="<?php echo BASE_PATH; ?>/page/document/document_main.php" method="GET">
                            <input type="text" name="q" placeholder="ค้นหาเอกสาร..." value="<?php echo htmlspecialchars($search_query, ENT_QUOTES, 'UTF-8'); ?>" aria-label="ค้นหา">
                            <button type="submit"><i class="fas fa-search"></i></button>
                        </form>
                    </li>
                </ul>
            </nav>
        </div>
    </header>

    <!-- ===== DOCUMENT HERO ===== -->
    <section class="doc-hero">
        <div class="container">
            <h2><i class="fas fa-file-alt"></i> เอกสารดาวน์โหลด</h2>
            <p class="subtitle">ดาวน์โหลดเอกสาร รายงานการประชุม วาระการประชุม แบบฟอร์ม และเอกสารเผยแพร่จากสำนักงานสาธารณสุขอำเภอเทพา</p>
            
            <form class="search-form" method="GET" action="<?php echo BASE_PATH; ?>/page/document/document_main.php">
                <input type="text" name="q" placeholder="ค้นหาเอกสาร..." value="<?php echo htmlspecialchars($search_query, ENT_QUOTES, 'UTF-8'); ?>">
                <button type="submit"><i class="fas fa-search"></i> ค้นหา</button>
            </form>

            <div class="filter-tabs">
                <a href="<?php echo BASE_PATH; ?>/page/document/document_main.php" <?php echo empty($category_filter) ? 'class="active"' : ''; ?>>
                    <i class="fas fa-folder-open"></i> ทั้งหมด <span class="badge-count"><?php echo $total_results; ?></span>
                </a>
                <?php foreach ($category_list as $cat): 
                    try {
                        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM web_documents WHERE category_id = :cat_id AND status = 'published'");
                        $countStmt->execute(['cat_id' => $cat['id']]);
                        $cat_count = $countStmt->fetchColumn();
                    } catch (PDOException $e) { $cat_count = 0; }
                ?>
                    <a href="<?php echo BASE_PATH; ?>/page/document/document_main.php?category=<?php echo $cat['id']; ?>" <?php echo ($category_filter == $cat['id']) ? 'class="active"' : ''; ?>>
                        <i class="fas fa-folder"></i> <?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?>
                        <span class="badge-count"><?php echo $cat_count; ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- ===== FEATURED DOCUMENTS ===== -->
    <?php if (!empty($featured_docs) && empty($search_query) && $category_filter == 0): ?>
    <section class="featured-docs">
        <div class="container">
            <div class="section-title">
                <i class="fas fa-star"></i> เอกสารแนะนำ
                <span style="font-size:0.8rem;font-weight:400;color:#888;margin-left:0.5rem;">(ดาวน์โหลดสูงสุด)</span>
            </div>
            <div class="featured-grid">
                <?php foreach ($featured_docs as $doc): 
                    $is_external = !empty($doc['link_url']);
                    $icon = $is_external ? 'fa-link' : getFileIcon($doc['original_name']);
                    $color = $is_external ? '#1565c0' : getFileColor($doc['original_name']);
                    $bg = $is_external ? '#e3f2fd' : '#fff';
                    $detail_url = BASE_PATH . '/page/document/document_detail.php?id=' . $doc['id'];
                    $download_url = $is_external ? htmlspecialchars($doc['link_url'], ENT_QUOTES, 'UTF-8') : (BASE_PATH . '/' . $doc['file_path']);
                ?>
                <div class="featured-doc-card" onclick="window.location.href='<?php echo $detail_url; ?>'">
                    <div class="doc-icon-big" style="color:<?php echo $color; ?>;background:<?php echo $bg; ?>;">
                        <i class="fas <?php echo $icon; ?>"></i>
                    </div>
                    <div class="doc-info">
                        <span class="category-badge" style="margin-bottom:0.3rem;display:inline-block;"><?php echo htmlspecialchars($doc['category_name'] ?? 'ทั่วไป', ENT_QUOTES, 'UTF-8'); ?></span>
                        <h4><a href="<?php echo $detail_url; ?>"><?php echo htmlspecialchars($doc['title'], ENT_QUOTES, 'UTF-8'); ?></a></h4>
                        <div class="doc-meta">
                            <?php if (!$is_external): ?>
                                <span><i class="fas fa-file"></i> <?php echo formatFileSize($doc['file_size']); ?></span>
                            <?php endif; ?>
                            <span style="margin-left:8px;"><i class="fas fa-download"></i> <?php echo $doc['download_count']; ?> ครั้ง</span>
                        </div>
                        <div style="display:flex; gap:8px; flex-wrap:wrap;">
                            <a href="<?php echo $download_url; ?>" class="doc-download" <?php echo $is_external ? 'target="_blank" rel="noopener"' : ''; ?> onclick="event.stopPropagation();">
                                <i class="fas <?php echo $is_external ? 'fa-external-link-alt' : 'fa-download'; ?>"></i>
                                <?php echo $is_external ? 'เปิดลิงก์' : 'ดาวน์โหลด'; ?>
                            </a>
                            <a href="<?php echo $detail_url; ?>" class="doc-detail-link" onclick="event.stopPropagation();">
                                <i class="fas fa-info-circle"></i> รายละเอียด
                            </a>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- ===== DOCUMENT LIST ===== -->
    <section class="doc-list-section">
        <div class="container">
            <div class="section-header">
                <h2>
                    <?php 
                    if ($search_performed) {
                        echo '<i class="fas fa-search" style="margin-right:0.5rem;color:#e65100;"></i> ผลการค้นหา';
                    } elseif ($category_filter > 0) {
                        $cat_name = '';
                        foreach ($category_list as $cat) {
                            if ($cat['id'] == $category_filter) { $cat_name = $cat['name']; break; }
                        }
                        echo '<i class="fas fa-folder" style="margin-right:0.5rem;color:#e65100;"></i> หมวดหมู่: ' . htmlspecialchars($cat_name, ENT_QUOTES, 'UTF-8');
                    } else {
                        echo '<i class="fas fa-file-alt" style="margin-right:0.5rem;color:#e65100;"></i> เอกสารทั้งหมด';
                    }
                    ?>
                </h2>
                <span class="result-count"><i class="fas fa-list"></i> พบ <?php echo $total_results; ?> รายการ</span>
            </div>

            <?php if (empty($search_results)): ?>
                <div class="no-results">
                    <i class="fas fa-folder-open"></i>
                    <h3><?php echo $search_performed ? 'ไม่พบเอกสารที่ค้นหา' : 'ยังไม่มีเอกสารในขณะนี้'; ?></h3>
                    <p><?php echo $search_performed ? 'ลองค้นหาด้วยคำอื่น หรือเลือกหมวดหมู่อื่น' : 'กรุณาติดตามเอกสารในภายหลัง'; ?></p>
                    <?php if ($search_performed || $category_filter > 0): ?>
                        <a href="<?php echo BASE_PATH; ?>/page/document/document_main.php" class="btn-back"><i class="fas fa-arrow-left"></i> ดูเอกสารทั้งหมด</a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="doc-table-card">
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th>ชื่อเอกสาร</th>
                                    <th>หมวดหมู่</th>
                                    <th>ประเภท</th>
                                    <th>ขนาด</th>
                                    <th>ดาวน์โหลด</th>
                                    <th>วันที่อัปโหลด</th>
                                    <th style="width:200px;">จัดการ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($search_results as $doc): 
                                    $is_external = !empty($doc['link_url']);
                                    $icon = $is_external ? 'fa-link' : getFileIcon($doc['original_name']);
                                    $color = $is_external ? '#1565c0' : getFileColor($doc['original_name']);
                                    $bg = $is_external ? '#e3f2fd' : '#f5f5f5';
                                    $detail_url = BASE_PATH . '/page/document/document_detail.php?id=' . $doc['id'];
                                    $download_url = $is_external ? htmlspecialchars($doc['link_url'], ENT_QUOTES, 'UTF-8') : (BASE_PATH . '/' . $doc['file_path']);
                                ?>
                                <tr onclick="window.location.href='<?php echo $detail_url; ?>'" style="cursor:pointer;">
                                    <td>
                                        <div class="doc-name-cell">
                                            <div class="doc-icon-sm" style="color:<?php echo $color; ?>;background:<?php echo $bg; ?>;">
                                                <i class="fas <?php echo $icon; ?>"></i>
                                            </div>
                                            <div>
                                                <a href="<?php echo $detail_url; ?>" class="doc-title">
                                                    <?php echo htmlspecialchars($doc['title'], ENT_QUOTES, 'UTF-8'); ?>
                                                </a>
                                                <?php if (!empty($doc['description'])): ?>
                                                    <div class="doc-desc"><?php echo htmlspecialchars(mb_substr($doc['description'], 0, 80, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?><?php echo mb_strlen($doc['description'], 'UTF-8') > 80 ? '...' : ''; ?></div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                    <td><span class="category-badge"><?php echo htmlspecialchars($doc['category_name'] ?? 'ทั่วไป', ENT_QUOTES, 'UTF-8'); ?></span></td>
                                    <td>
                                        <?php if ($is_external): ?>
                                            <span style="color:#1565c0;"><i class="fas fa-link"></i> ลิงก์ภายนอก</span>
                                        <?php else: ?>
                                            <span><?php echo strtoupper(pathinfo($doc['original_name'], PATHINFO_EXTENSION)); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo $is_external ? '-' : formatFileSize($doc['file_size']); ?></td>
                                    <td><i class="fas fa-download" style="color:#e65100;margin-right:4px;"></i> <?php echo $doc['download_count']; ?> ครั้ง</td>
                                    <td><?php echo date('d/m/Y', strtotime($doc['created_at'])); ?></td>
                                    <td>
                                        <?php if ($is_external): ?>
                                            <a href="<?php echo $download_url; ?>" target="_blank" rel="noopener" class="btn-external-sm" onclick="event.stopPropagation();">
                                                <i class="fas fa-external-link-alt"></i> เปิด
                                            </a>
                                        <?php else: ?>
                                            <a href="<?php echo $download_url; ?>" class="btn-download-sm" download onclick="event.stopPropagation();">
                                                <i class="fas fa-download"></i> ดาวน์โหลด
                                            </a>
                                        <?php endif; ?>
                                        <a href="<?php echo $detail_url; ?>" class="btn-detail-sm" onclick="event.stopPropagation();">
                                            <i class="fas fa-info-circle"></i> รายละเอียด
                                        </a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- ===== PAGINATION ===== -->
                <?php if ($total_pages > 1): ?>
                <div class="pagination">
                    <?php if ($page > 1): ?>
                        <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page - 1])); ?>"><i class="fas fa-chevron-left"></i></a>
                    <?php else: ?>
                        <span class="disabled"><i class="fas fa-chevron-left"></i></span>
                    <?php endif; ?>

                    <?php
                    $start_page = max(1, $page - 2);
                    $end_page = min($total_pages, $page + 2);
                    for ($i = $start_page; $i <= $end_page; $i++) {
                        $active = ($i == $page) ? 'active' : '';
                        echo '<a href="?' . http_build_query(array_merge($_GET, ['page' => $i])) . '" class="' . $active . '">' . $i . '</a>';
                    }
                    ?>

                    <span class="page-info">หน้า <?php echo $page; ?> / <?php echo $total_pages; ?></span>

                    <?php if ($page < $total_pages): ?>
                        <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page + 1])); ?>"><i class="fas fa-chevron-right"></i></a>
                    <?php else: ?>
                        <span class="disabled"><i class="fas fa-chevron-right"></i></span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>

    <!-- ===== CTA SECTION ===== -->
    <section class="cta-section">
        <div class="container">
            <h3><i class="fas fa-question-circle"></i> ไม่พบเอกสารที่ต้องการ?</h3>
            <p>ติดต่อสอบถามข้อมูลเพิ่มเติมเกี่ยวกับเอกสาร รายงานการประชุม และแบบฟอร์มต่างๆ จากสำนักงานสาธารณสุขอำเภอเทพา</p>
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
                    <p><i class="fas fa-envelope"></i> admin@thephadho.moph.go.th</p>
                </div>
                <div>
                    <h4><i class="fas fa-link" style="margin-right:8px;"></i>ลิงก์ด่วน</h4>
                    <a href="#"><i class="fas fa-chevron-right"></i> บริการของเรา</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> เอกสารทั้งหมด</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> ข่าวสาร</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> กิจกรรม</a>
                </div>
                <div>
                    <h4><i class="fas fa-folder" style="margin-right:8px;"></i>หมวดหมู่เอกสาร</h4>
                    <?php foreach (array_slice($category_list, 0, 4) as $cat): ?>
                        <a href="<?php echo BASE_PATH; ?>/page/document/document_main.php?category=<?php echo $cat['id']; ?>"><i class="fas fa-chevron-right"></i> <?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?></a>
                    <?php endforeach; ?>
                </div>
                <div>
                    <h4><i class="fas fa-share-alt" style="margin-right:8px;"></i>ติดตามเรา</h4>
                    <a href="#"><i class="fab fa-facebook-square"></i> Facebook</a>
                    <a href="#"><i class="fab fa-line"></i> Line Official</a>
                    <a href="#"><i class="fab fa-youtube"></i> YouTube</a>
                </div>
            </div>
            <div class="footer-bottom">
                &copy; 2568 สำนักงานสาธารณสุขอำเภอเทพา | ออกแบบและพัฒนาเพื่อชุมชนสุขภาพดี
            </div>
        </div>
    </footer>

    <script>
        (function(){
            var canAccess = <?php echo $can_access ? 'true' : 'false'; ?>;
            var loginSuccess = <?php echo $login_success ? 'true' : 'false'; ?>;
            var visitorAlert = <?php echo $visitor_alert ? 'true' : 'false'; ?>;

            if (loginSuccess) { Swal.fire({ icon:'success', title:'เข้าสู่ระบบสำเร็จ', timer:3000, confirmButtonColor:'#1a7a5a' }); }
            if (visitorAlert) { Swal.fire({ icon:'info', title:'สถานะผู้มาเยือน', text:'คุณยังไม่ได้ลงทะเบียนใช้งาน', confirmButtonColor:'#1a7a5a' }); }

            // Dropdown
            document.querySelectorAll('.dropdown-trigger').forEach(trigger => {
                const menu = trigger.querySelector('.dropdown-menu');
                if (!menu) return;
                const toggleLink = trigger.querySelector('a.dropdown-toggle');
                if (toggleLink) {
                    toggleLink.addEventListener('click', function(e) {
                        e.preventDefault(); e.stopPropagation();
                        document.querySelectorAll('.dropdown-menu.show').forEach(m => { if (m !== menu) m.classList.remove('show'); });
                        menu.classList.toggle('show');
                    });
                }
                trigger.addEventListener('mouseenter', function() { if (window.innerWidth > 768) menu.classList.add('show'); });
                trigger.addEventListener('mouseleave', function() { if (window.innerWidth > 768) setTimeout(() => { if (!trigger.matches(':hover')) menu.classList.remove('show'); }, 100); });
            });
            document.addEventListener('click', function(e) { if (!e.target.closest('.dropdown-trigger')) document.querySelectorAll('.dropdown-menu.show').forEach(m => m.classList.remove('show')); });

            // Mobile menu
            const menuToggle = document.getElementById('menuToggle');
            const navMenu = document.getElementById('navMenu');
            menuToggle.addEventListener('click', function() {
                navMenu.classList.toggle('open');
                const icon = this.querySelector('i');
                icon.className = navMenu.classList.contains('open') ? 'fas fa-times' : 'fas fa-bars';
            });

            if (!canAccess) {
                document.addEventListener('click', function(e) {
                    const link = e.target.closest('a');
                    if (!link) return;
                    const href = link.getAttribute('href');
                    if (!href || href === '#' || href.includes('logout.php') || href.includes('login.php')) return;
                    if (link.classList.contains('dropdown-toggle')) return;
                    if (link.closest('.doc-table-card') || link.closest('.featured-doc-card') || link.closest('.pagination') || link.closest('.filter-tabs') || link.closest('.doc-hero')) return;
                    e.preventDefault();
                    Swal.fire({ icon:'warning', title:'ไม่สามารถเข้าถึงได้', text:'ท่านยังไม่ได้ลงทะเบียนใช้งาน หรือไม่มีสิทธิ์เข้าถึงหน้านี้', confirmButtonColor:'#1a7a5a' });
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
                            confirmButtonText: 'ตกลง'
                        });
                    }
                }

                sessionTimerEl.textContent = formatTime(remaining);
                const sessionInterval = setInterval(tick, 1000);
            }

            console.log('✅ document_main.php - ระบบเอกสารดาวน์โหลด พร้อมใช้งาน (รองรับการดูรายละเอียด)');
        })();
    </script>
</body>
</html>