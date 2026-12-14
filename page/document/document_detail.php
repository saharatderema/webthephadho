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
// รับ ID เอกสาร
// ============================================================
$doc_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if ($doc_id <= 0) {
    header('Location: ' . BASE_PATH . '/page/document/document_main.php');
    exit;
}

// ============================================================
// ดึงข้อมูลเอกสาร
// ============================================================
$document = null;
$related_docs = [];

try {
    // ดึงข้อมูลเอกสารหลัก
    $stmt = $pdo->prepare("
        SELECT d.*, c.name as category_name 
        FROM web_documents d
        LEFT JOIN web_document_categories c ON d.category_id = c.id
        WHERE d.id = :id AND d.status = 'published'
        LIMIT 1
    ");
    $stmt->execute(['id' => $doc_id]);
    $document = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$document) {
        header('Location: ' . BASE_PATH . '/page/document/document_main.php');
        exit;
    }

    // อัปเดตจำนวนดาวน์โหลด (เมื่อกดดาวน์โหลดจริงๆ จะอัปเดตอีกครั้ง)
    // ที่นี่อัปเดตจำนวนการดูหน้า detail แทน
    // (ถ้าต้องการนับ view เพิ่มคอลัมน์ views ในตาราง web_documents)

    // ดึงเอกสารที่เกี่ยวข้อง (หมวดหมู่เดียวกัน, ไม่รวมเอกสารปัจจุบัน, จำกัด 5 รายการ)
    $stmt = $pdo->prepare("
        SELECT d.*, c.name as category_name 
        FROM web_documents d
        LEFT JOIN web_document_categories c ON d.category_id = c.id
        WHERE d.category_id = :category_id 
        AND d.id != :current_id 
        AND d.status = 'published'
        ORDER BY d.created_at DESC
        LIMIT 5
    ");
    $stmt->execute([
        'category_id' => $document['category_id'],
        'current_id' => $doc_id
    ]);
    $related_docs = $stmt->fetchAll();

} catch (PDOException $e) {
    error_log('Document detail fetch error: ' . $e->getMessage());
    header('Location: ' . BASE_PATH . '/page/document/document_main.php');
    exit;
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
        'doc' => 'fa-file-word', 'docx' => 'fa-file-word',
        'xls' => 'fa-file-excel', 'xlsx' => 'fa-file-excel',
        'ppt' => 'fa-file-powerpoint', 'pptx' => 'fa-file-powerpoint',
        'zip' => 'fa-file-archive', 'rar' => 'fa-file-archive',
        'txt' => 'fa-file-alt',
        'jpg' => 'fa-file-image', 'jpeg' => 'fa-file-image', 'png' => 'fa-file-image',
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

// ============================================================
// ตัวแปรอื่นๆ
// ============================================================
$page_title = htmlspecialchars($document['title'] ?? 'เอกสาร', ENT_QUOTES, 'UTF-8');
$meta_description = truncateText($document['description'] ?? '', 160);
$is_external = !empty($document['link_url']);
$has_file = !empty($document['file_path']) && $document['original_name'] !== 'ลิงก์ภายนอก';
$download_url = $is_external ? $document['link_url'] : (BASE_PATH . '/' . $document['file_path']);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $page_title; ?> - สำนักงานสาธารณสุขอำเภอเทพา</title>

    <meta name="description" content="<?php echo htmlspecialchars($meta_description, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="keywords" content="<?php echo htmlspecialchars($document['category_name'] ?? 'เอกสาร', ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars($document['title'], ENT_QUOTES, 'UTF-8'); ?>, เอกสาร, ดาวน์โหลด, สำนักงานสาธารณสุขอำเภอเทพา">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="<?php echo BASE_URL; ?>/page/document/document_detail.php?id=<?php echo $doc_id; ?>">

    <meta property="og:title" content="<?php echo $page_title; ?> - สำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:description" content="<?php echo htmlspecialchars($meta_description, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:url" content="<?php echo BASE_URL; ?>/page/document/document_detail.php?id=<?php echo $doc_id; ?>">
    <meta property="og:type" content="article">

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
        nav > ul > li > a i { font-size:0.85rem; color:#1a7a5a; }
        nav > ul > li > a i.fa-chevron-down { font-size:0.55rem; color:#4a7a6a; margin-left:2px; }
        nav > ul > li > a:hover, nav > ul > li > a.active { background:linear-gradient(135deg,#e8f5f0,#c8e8dc); color:#0a4c3a; }
        nav > ul > li > a.nav-cta { background:linear-gradient(135deg,#0a4c3a,#1a7a5a); color:white!important; padding:0.4rem 1.4rem!important; border-radius:30px; font-size:0.85rem; box-shadow:0 4px 15px rgba(10,76,58,0.25); font-weight:600; }
        nav > ul > li > a.nav-cta i { color:white!important; }
        nav > ul > li > a.nav-cta:hover { transform:translateY(-2px); box-shadow:0 6px 25px rgba(10,76,58,0.35); }

        .dropdown-menu { position:absolute; top:100%; left:0; min-width:230px; background:rgba(255,255,255,0.96); backdrop-filter:blur(12px); border-radius:14px; box-shadow:0 20px 60px rgba(10,76,58,0.15); padding:0.5rem 0; opacity:0; visibility:hidden; transform:translateY(8px) scale(0.97); transition:all 0.3s cubic-bezier(0.4,0,0.2,1); z-index:1000; border:1px solid rgba(26,106,74,0.1); list-style:none; margin:0; }
        .dropdown-menu.show { opacity:1; visibility:visible; transform:translateY(0) scale(1); }
        .dropdown-menu li a { display:flex; align-items:center; gap:12px; padding:0.55rem 1.2rem; color:#1a3a3a; font-weight:400; font-size:0.85rem; transition:all 0.2s; border-left:3px solid transparent; }
        .dropdown-menu li a:hover { background:linear-gradient(135deg,#e8f5f0,#d4ece4); color:#0a4c3a; border-left-color:#1a7a5a; }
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

        .search-form { display:flex; align-items:center; background:linear-gradient(135deg,#f0f7f4,#e8f5f0); border-radius:30px; padding:0.15rem 0.15rem 0.15rem 1rem; margin-left:0.5rem; border:1px solid rgba(26,106,74,0.12); }
        .search-form input { border:none; background:transparent; padding:0.3rem 0.5rem; font-family:'Kanit',sans-serif; font-size:0.85rem; outline:none; width:120px; color:#1a4a3a; }
        .search-form button { background:linear-gradient(135deg,#0a4c3a,#1a7a5a); color:white; border:none; border-radius:30px; padding:0.3rem 1rem; cursor:pointer; font-size:0.8rem; font-family:'Kanit',sans-serif; }
        .hamburger { display:none; font-size:1.5rem; cursor:pointer; background:none; border:none; color:#0a4c3a; }

        /* ===== DOCUMENT DETAIL SECTION ===== */
        .doc-detail-section { padding: 3rem 0 4rem; }
        .breadcrumb { font-size:0.85rem; color:#5a7a6a; margin-bottom:2rem; display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap; }
        .breadcrumb a { color:#1a7a5a; font-weight:500; transition:0.3s; }
        .breadcrumb a:hover { color:#e65100; }
        .breadcrumb .separator { color:#b0d4c8; font-size:0.6rem; }
        .breadcrumb .current { color:#e65100; font-weight:600; }

        .doc-detail-wrapper { display:grid; grid-template-columns:3fr 1fr; gap:2.5rem; }
        .doc-detail-main { background:white; border-radius:20px; padding:2.5rem; box-shadow:0 4px 25px rgba(10,76,58,0.04); border:1px solid rgba(26,106,74,0.06); }

        .doc-header { margin-bottom:1.5rem; }
        .doc-header .doc-badge { display:inline-block; padding:0.2rem 1rem; border-radius:30px; font-size:0.75rem; font-weight:600; background:#fff3e0; color:#e65100; margin-bottom:0.8rem; }
        .doc-header .doc-badge.external { background:#e3f2fd; color:#1565c0; }
        .doc-header h1 { font-size:2rem; font-weight:800; color:#1a1a2e; line-height:1.3; margin-bottom:0.8rem; }
        .doc-header .doc-meta { display:flex; flex-wrap:wrap; gap:1.2rem; font-size:0.85rem; color:#6a9a8a; border-bottom:1px solid rgba(26,106,74,0.06); padding-bottom:1rem; }
        .doc-header .doc-meta i { margin-right:0.3rem; color:#e65100; }

        /* File Preview Card */
        .file-preview-card {
            background: linear-gradient(135deg, #fff8e1, #fff3e0);
            border-radius: 16px;
            padding: 2rem;
            margin: 1.5rem 0;
            border: 1px solid rgba(230,81,0,0.1);
            display: flex;
            align-items: center;
            gap: 1.5rem;
        }
        .file-preview-card.external { background: linear-gradient(135deg, #e3f2fd, #bbdefb); border-color: rgba(21,101,192,0.1); }
        .file-preview-card .file-icon-xl {
            width: 80px; height: 80px;
            border-radius: 20px;
            display: flex; align-items: center; justify-content: center;
            font-size: 2.5rem;
            background: white;
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
            flex-shrink: 0;
        }
        .file-preview-card .file-info { flex:1; }
        .file-preview-card .file-info .file-name-display { font-size:1.1rem; font-weight:600; color:#1a1a2e; margin-bottom:0.3rem; }
        .file-preview-card .file-info .file-meta { font-size:0.85rem; color:#888; margin-bottom:1rem; }
        .file-preview-card .file-info .file-meta span { margin-right:1rem; }
        .file-preview-card .file-info .file-meta i { color:#e65100; margin-right:4px; }

        .btn-download-lg {
            display:inline-flex; align-items:center; gap:10px;
            padding:12px 28px; border-radius:30px; font-weight:600;
            font-size:0.95rem; transition:all 0.3s; font-family:'Kanit',sans-serif;
            background:linear-gradient(135deg,#e65100,#f57c00); color:white;
            box-shadow:0 4px 20px rgba(230,81,0,0.3);
        }
        .btn-download-lg:hover { transform:translateY(-3px); box-shadow:0 8px 35px rgba(230,81,0,0.4); }
        .btn-external-lg {
            display:inline-flex; align-items:center; gap:10px;
            padding:12px 28px; border-radius:30px; font-weight:600;
            font-size:0.95rem; transition:all 0.3s; font-family:'Kanit',sans-serif;
            background:linear-gradient(135deg,#1565c0,#1e88e5); color:white;
            box-shadow:0 4px 20px rgba(21,101,192,0.3);
        }
        .btn-external-lg:hover { transform:translateY(-3px); box-shadow:0 8px 35px rgba(21,101,192,0.4); }

        .doc-description { font-size:1.05rem; line-height:1.9; color:#1a3a3a; margin-top:1.5rem; }

        /* Info Card */
        .doc-info-card { background:#f8f9fc; border-radius:16px; padding:1.5rem; margin:1.5rem 0; border:1px solid #eef0f4; }
        .doc-info-card .info-item { display:flex; align-items:flex-start; gap:1rem; padding:0.8rem 0; }
        .doc-info-card .info-item:not(:last-child) { border-bottom:1px solid #eef0f4; }
        .doc-info-card .info-icon { flex:0 0 40px; height:40px; background:white; border-radius:12px; display:flex; align-items:center; justify-content:center; font-size:1.1rem; color:#e65100; box-shadow:0 2px 8px rgba(0,0,0,0.06); }
        .doc-info-card .info-content { flex:1; }
        .doc-info-card .info-label { font-size:0.75rem; color:#888; font-weight:600; text-transform:uppercase; letter-spacing:0.5px; margin-bottom:0.2rem; }
        .doc-info-card .info-value { font-size:0.95rem; color:#1a1a2e; font-weight:500; }

        /* Share */
        .doc-share { margin-top:2rem; padding-top:1.5rem; border-top:1px solid rgba(26,106,74,0.06); }
        .doc-share h4 { font-size:0.95rem; font-weight:600; color:#1a1a2e; margin-bottom:0.8rem; }
        .share-buttons { display:flex; gap:0.5rem; flex-wrap:wrap; }
        .share-buttons a, .share-buttons button {
            display:inline-flex; align-items:center; gap:0.5rem;
            padding:0.3rem 1rem; border-radius:30px; color:white;
            font-size:0.8rem; font-weight:600; transition:0.3s;
            border:none; cursor:pointer; font-family:'Kanit',sans-serif;
        }
        .share-buttons .share-facebook { background:#1877f2; }
        .share-buttons .share-line { background:#00c300; }
        .share-buttons .share-copy { background:#5a7a6a; }
        .share-buttons a:hover, .share-buttons button:hover { transform:translateY(-2px); }

        /* Sidebar */
        .doc-sidebar { display:flex; flex-direction:column; gap:2rem; }
        .sidebar-widget { background:white; border-radius:16px; padding:1.5rem; box-shadow:0 4px 20px rgba(10,76,58,0.04); border:1px solid rgba(26,106,74,0.06); }
        .sidebar-widget .widget-title { font-size:1rem; font-weight:700; color:#1a1a2e; margin-bottom:1rem; display:flex; align-items:center; gap:0.5rem; border-bottom:2px solid rgba(26,106,74,0.06); padding-bottom:0.5rem; }
        .sidebar-widget .widget-title i { color:#e65100; }

        .related-item { display:flex; gap:0.8rem; padding:0.8rem 0; border-bottom:1px solid rgba(26,106,74,0.04); }
        .related-item:last-child { border-bottom:none; }
        .related-item .related-icon {
            width:44px; height:44px; border-radius:10px;
            display:flex; align-items:center; justify-content:center;
            font-size:1.2rem; flex-shrink:0;
            background:#f5f5f5;
        }
        .related-item .related-content { flex:1; }
        .related-item .related-content h5 { font-size:0.85rem; font-weight:600; color:#1a1a2e; line-height:1.3; margin-bottom:0.2rem; }
        .related-item .related-content h5 a:hover { color:#e65100; }
        .related-item .related-content .related-meta { font-size:0.7rem; color:#888; }
        .related-item .related-content .related-meta i { margin-right:4px; color:#e65100; }

        .category-list { list-style:none; padding:0; }
        .category-list li { padding:0.4rem 0; border-bottom:1px solid rgba(26,106,74,0.04); }
        .category-list li:last-child { border-bottom:none; }
        .category-list li a { display:flex; justify-content:space-between; color:#1a4a3a; transition:0.3s; font-size:0.9rem; }
        .category-list li a:hover { color:#e65100; padding-left:5px; }
        .category-list li a .cat-count { background:#fff3e0; padding:0.1rem 0.6rem; border-radius:20px; font-size:0.7rem; color:#e65100; }

        /* CTA */
        .cta-section { padding:4rem 0; background:linear-gradient(135deg,#e65100 0%,#f57c00 100%); color:white; text-align:center; }
        .cta-section h3 { font-size:2.2rem; margin-bottom:1rem; }
        .cta-section h3 i { color:#ffecb3; margin-right:0.8rem; }
        .cta-section p { font-size:1.1rem; opacity:0.9; max-width:600px; margin:0 auto 2rem; }
        .cta-section .btn-group { display:flex; gap:1rem; justify-content:center; flex-wrap:wrap; }
        .cta-section .btn-primary { background:linear-gradient(135deg,#ffecb3,#fff8e1); color:#e65100; padding:0.7rem 2.2rem; border-radius:50px; font-weight:700; border:none; cursor:pointer; transition:0.3s; font-family:'Kanit',sans-serif; font-size:0.95rem; }
        .cta-section .btn-primary:hover { transform:translateY(-3px); }
        .cta-section .btn-outline { background:transparent; color:white; border:2px solid rgba(255,255,255,0.4); padding:0.7rem 2.2rem; border-radius:50px; font-weight:700; cursor:pointer; transition:0.3s; font-family:'Kanit',sans-serif; font-size:0.95rem; }
        .cta-section .btn-outline:hover { background:white; color:#e65100; }

        footer { background:#0a3a2e; color:#b0d4c8; padding:3rem 0 1.5rem; }
        .footer-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:2rem; margin-bottom:2rem; }
        .footer-grid h4 { color:white; margin-bottom:1rem; font-size:1.2rem; }
        .footer-grid a { color:#a0c8ba; display:block; margin:0.4rem 0; transition:0.3s; }
        .footer-grid a:hover { color:#f6c445; padding-left:5px; }
        .footer-bottom { border-top:1px solid #1a4a3a; padding-top:1.5rem; text-align:center; font-size:0.9rem; color:#7aaa9a; }

        @media (max-width:992px) { .doc-detail-wrapper { grid-template-columns:1fr; } .doc-detail-main { padding:1.8rem; } .doc-header h1 { font-size:1.6rem; } .file-preview-card { flex-direction:column; text-align:center; } }
        @media (max-width:768px) {
            .hamburger { display:block; }
            .header-flex { flex-wrap:wrap; }
            nav > ul { display:none; flex-direction:column!important; width:100%; background:rgba(255,255,255,0.98); padding:0.5rem 0; margin-top:1rem; border-radius:16px; box-shadow:0 8px 40px rgba(10,76,58,0.12); }
            nav > ul.open { display:flex; }
            nav > ul > li { width:100%; }
            nav > ul > li > a { padding:0.7rem 1.5rem; border-radius:0; white-space:normal; font-size:0.95rem; }
            .dropdown-menu { position:static; box-shadow:none; border:none; border-radius:0; padding:0; opacity:1; visibility:visible; transform:none; background:#f0f7f4; margin:0 0.5rem; display:none; }
            .dropdown-menu.show { display:block; }
            .doc-detail-section { padding:2rem 0; }
            .doc-detail-main { padding:1.2rem; }
            .doc-header h1 { font-size:1.3rem; }
        }
        @media (max-width:480px) {
            .logo h1 { font-size:0.9rem; }
            .doc-detail-main { padding:1rem; }
            .doc-header h1 { font-size:1.1rem; }
            .file-preview-card { padding:1.2rem; }
            .btn-download-lg, .btn-external-lg { padding:10px 20px; font-size:0.85rem; width:100%; justify-content:center; }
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
                            <input type="text" name="q" placeholder="ค้นหาเอกสาร..." aria-label="ค้นหา">
                            <button type="submit"><i class="fas fa-search"></i></button>
                        </form>
                    </li>
                </ul>
            </nav>
        </div>
    </header>

    <!-- ===== DOCUMENT DETAIL SECTION ===== -->
    <section class="doc-detail-section">
        <div class="container">
            <nav class="breadcrumb">
                <a href="<?php echo BASE_PATH; ?>/main.php"><i class="fas fa-home"></i> หน้าแรก</a>
                <span class="separator"><i class="fas fa-chevron-right"></i></span>
                <a href="<?php echo BASE_PATH; ?>/page/document/document_main.php">เอกสารดาวน์โหลด</a>
                <span class="separator"><i class="fas fa-chevron-right"></i></span>
                <?php if (!empty($document['category_name'])): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/document/document_main.php?category=<?php echo $document['category_id']; ?>">
                        <?php echo htmlspecialchars($document['category_name'], ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                    <span class="separator"><i class="fas fa-chevron-right"></i></span>
                <?php endif; ?>
                <span class="current"><?php echo htmlspecialchars($document['title'], ENT_QUOTES, 'UTF-8'); ?></span>
            </nav>

            <div class="doc-detail-wrapper">
                <!-- ===== MAIN CONTENT ===== -->
                <div class="doc-detail-main">
                    <div class="doc-header">
                        <span class="doc-badge <?php echo $is_external ? 'external' : ''; ?>">
                            <?php if ($is_external): ?>
                                <i class="fas fa-link"></i> ลิงก์ภายนอก
                            <?php else: ?>
                                <i class="fas fa-file"></i> เอกสารดาวน์โหลด
                            <?php endif; ?>
                        </span>
                        <h1><?php echo htmlspecialchars($document['title'], ENT_QUOTES, 'UTF-8'); ?></h1>
                        <div class="doc-meta">
                            <span><i class="fas fa-folder"></i> <?php echo htmlspecialchars($document['category_name'] ?? 'ทั่วไป', ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php if (!$is_external && $has_file): ?>
                                <span><i class="fas fa-file"></i> <?php echo htmlspecialchars($document['original_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($document['created_by'])): ?>
                                <span><i class="far fa-user"></i> โดย <?php echo htmlspecialchars($document['created_by'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                            <span><i class="fas fa-download"></i> <?php echo $document['download_count']; ?> ครั้ง</span>
                            <span><i class="far fa-calendar-alt"></i> <?php echo date('d/m/Y', strtotime($document['created_at'])); ?></span>
                        </div>
                    </div>

                    <!-- File Preview Card -->
                    <div class="file-preview-card <?php echo $is_external ? 'external' : ''; ?>">
                        <div class="file-icon-xl" style="color:<?php echo $is_external ? '#1565c0' : getFileColor($document['original_name']); ?>;">
                            <i class="fas <?php echo $is_external ? 'fa-link' : getFileIcon($document['original_name']); ?>"></i>
                        </div>
                        <div class="file-info">
                            <div class="file-name-display">
                                <?php echo $is_external ? 'ลิงก์เอกสารภายนอก' : htmlspecialchars($document['original_name'], ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                            <div class="file-meta">
                                <?php if (!$is_external && $has_file): ?>
                                    <span><i class="fas fa-hdd"></i> <?php echo formatFileSize($document['file_size']); ?></span>
                                    <span><i class="fas fa-file"></i> <?php echo strtoupper(pathinfo($document['original_name'], PATHINFO_EXTENSION)); ?></span>
                                <?php endif; ?>
                                <span><i class="fas fa-download"></i> <?php echo $document['download_count']; ?> ดาวน์โหลด</span>
                            </div>
                            <?php if ($is_external): ?>
                                <a href="<?php echo htmlspecialchars($document['link_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener" class="btn-external-lg">
                                    <i class="fas fa-external-link-alt"></i> เปิดลิงก์เอกสาร
                                </a>
                            <?php else: ?>
                                <a href="<?php echo $download_url; ?>" class="btn-download-lg" download>
                                    <i class="fas fa-download"></i> ดาวน์โหลดเอกสาร
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Document Info Card -->
                    <div class="doc-info-card">
                        <div class="info-item">
                            <div class="info-icon"><i class="fas fa-folder"></i></div>
                            <div class="info-content">
                                <div class="info-label">หมวดหมู่</div>
                                <div class="info-value"><?php echo htmlspecialchars($document['category_name'] ?? 'ไม่ระบุ', ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                        </div>
                        <?php if (!empty($document['created_by'])): ?>
                        <div class="info-item">
                            <div class="info-icon"><i class="fas fa-user-edit"></i></div>
                            <div class="info-content">
                                <div class="info-label">ผู้อัปโหลด</div>
                                <div class="info-value"><?php echo htmlspecialchars($document['created_by'], ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <div class="info-item">
                            <div class="info-icon"><i class="fas fa-calendar-check"></i></div>
                            <div class="info-content">
                                <div class="info-label">วันที่อัปโหลด</div>
                                <div class="info-value"><?php echo date('d/m/Y H:i', strtotime($document['created_at'])); ?> น.</div>
                            </div>
                        </div>
                        <?php if (!empty($document['updated_at']) && $document['updated_at'] != $document['created_at']): ?>
                        <div class="info-item">
                            <div class="info-icon"><i class="fas fa-edit"></i></div>
                            <div class="info-content">
                                <div class="info-label">อัปเดตล่าสุด</div>
                                <div class="info-value"><?php echo date('d/m/Y H:i', strtotime($document['updated_at'])); ?> น.</div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if ($is_external): ?>
                        <div class="info-item">
                            <div class="info-icon"><i class="fas fa-link"></i></div>
                            <div class="info-content">
                                <div class="info-label">ลิงก์ภายนอก</div>
                                <div class="info-value" style="word-break:break-all;">
                                    <a href="<?php echo htmlspecialchars($document['link_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener" style="color:#1565c0;">
                                        <?php echo htmlspecialchars($document['link_url'], ENT_QUOTES, 'UTF-8'); ?>
                                    </a>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Description -->
                    <?php if (!empty($document['description'])): ?>
                        <div class="doc-description">
                            <?php echo nl2br(htmlspecialchars($document['description'], ENT_QUOTES, 'UTF-8')); ?>
                        </div>
                    <?php endif; ?>

                    <!-- Share -->
                    <div class="doc-share">
                        <h4><i class="fas fa-share-alt"></i> แชร์เอกสารนี้</h4>
                        <div class="share-buttons">
                            <?php $share_url = urlencode(BASE_URL . '/page/document/document_detail.php?id=' . $doc_id); ?>
                            <a href="https://www.facebook.com/sharer/sharer.php?u=<?php echo $share_url; ?>" target="_blank" rel="noopener noreferrer" class="share-facebook"><i class="fab fa-facebook-f"></i> Facebook</a>
                            <a href="https://social-plugins.line.me/lineit/share?url=<?php echo $share_url; ?>" target="_blank" rel="noopener noreferrer" class="share-line"><i class="fab fa-line"></i> Line</a>
                            <button class="share-copy" onclick="copyToClipboard('<?php echo BASE_URL; ?>/page/document/document_detail.php?id=<?php echo $doc_id; ?>')"><i class="fas fa-copy"></i> คัดลอกลิงก์</button>
                        </div>
                    </div>
                </div>

                <!-- ===== SIDEBAR ===== -->
                <aside class="doc-sidebar">
                    <?php if (!empty($related_docs)): ?>
                    <div class="sidebar-widget">
                        <div class="widget-title"><i class="fas fa-layer-group"></i> เอกสารที่เกี่ยวข้อง</div>
                        <?php foreach ($related_docs as $rel): 
                            $rel_is_external = !empty($rel['link_url']);
                            $rel_icon = $rel_is_external ? 'fa-link' : getFileIcon($rel['original_name']);
                            $rel_color = $rel_is_external ? '#1565c0' : getFileColor($rel['original_name']);
                        ?>
                            <div class="related-item">
                                <div class="related-icon" style="color:<?php echo $rel_color; ?>;background:<?php echo $rel_is_external ? '#e3f2fd' : '#f5f5f5'; ?>;">
                                    <i class="fas <?php echo $rel_icon; ?>"></i>
                                </div>
                                <div class="related-content">
                                    <h5><a href="<?php echo BASE_PATH; ?>/page/document/document_detail.php?id=<?php echo $rel['id']; ?>"><?php echo htmlspecialchars($rel['title'], ENT_QUOTES, 'UTF-8'); ?></a></h5>
                                    <div class="related-meta">
                                        <?php if (!$rel_is_external): ?>
                                            <span><i class="fas fa-file"></i> <?php echo formatFileSize($rel['file_size']); ?></span>
                                        <?php endif; ?>
                                        <span><i class="fas fa-download"></i> <?php echo $rel['download_count']; ?> ครั้ง</span>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <?php 
                    $cat_list = [];
                    try {
                        $stmt = $pdo->query("SELECT c.id, c.name, COUNT(d.id) as total FROM web_document_categories c LEFT JOIN web_documents d ON c.id = d.category_id AND d.status = 'published' WHERE c.status = 'active' GROUP BY c.id ORDER BY c.name");
                        $cat_list = $stmt->fetchAll();
                    } catch (PDOException $e) { $cat_list = []; }
                    ?>
                    <?php if (!empty($cat_list)): ?>
                    <div class="sidebar-widget">
                        <div class="widget-title"><i class="fas fa-folder"></i> หมวดหมู่เอกสาร</div>
                        <ul class="category-list">
                            <?php foreach ($cat_list as $cat): ?>
                                <li>
                                    <a href="<?php echo BASE_PATH; ?>/page/document/document_main.php?category=<?php echo $cat['id']; ?>">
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

    <!-- ===== CTA ===== -->
    <section class="cta-section">
        <div class="container">
            <h3><i class="fas fa-file-download"></i> ดาวน์โหลดเอกสาร</h3>
            <p>คลิกปุ่มดาวน์โหลดเพื่อบันทึกไฟล์ หรือเปิดลิงก์ภายนอกเพื่อเข้าถึงเอกสาร</p>
            <div class="btn-group">
                <?php if ($is_external): ?>
                    <a href="<?php echo htmlspecialchars($document['link_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener" class="btn btn-primary"><i class="fas fa-external-link-alt"></i> เปิดเอกสาร</a>
                <?php else: ?>
                    <a href="<?php echo $download_url; ?>" class="btn btn-primary" download><i class="fas fa-download"></i> ดาวน์โหลดเอกสาร</a>
                <?php endif; ?>
                <a href="<?php echo BASE_PATH; ?>/page/document/document_main.php" class="btn btn-outline"><i class="fas fa-arrow-left"></i> กลับไปหน้าหลัก</a>
            </div>
        </div>
    </section>

    <!-- ===== FOOTER ===== -->
    <footer>
        <div class="container">
            <div class="footer-grid">
                <div class="contact-info">
                    <h4><i class="fas fa-hospital"></i> สำนักงานสาธารณสุขอำเภอเทพา</h4>
                    <p><i class="fas fa-map-marker-alt"></i> เลขที่ 190 ถ.เกษตรขันต์ อ.เทพา จ.สงขลา 90150</p>
                    <p><i class="fas fa-phone-alt"></i> โทร: (074) 376-296</p>
                    <p><i class="fas fa-envelope"></i> admin@thephadho.moph.go.th</p>
                </div>
                <div>
                    <h4><i class="fas fa-link"></i> ลิงก์ด่วน</h4>
                    <a href="#"><i class="fas fa-chevron-right"></i> เอกสารทั้งหมด</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> ข่าวสาร</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> กิจกรรม</a>
                </div>
                <div>
                    <h4><i class="fas fa-folder"></i> หมวดหมู่</h4>
                    <?php foreach (array_slice($cat_list, 0, 4) as $cat): ?>
                        <a href="<?php echo BASE_PATH; ?>/page/document/document_main.php?category=<?php echo $cat['id']; ?>"><i class="fas fa-chevron-right"></i> <?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?></a>
                    <?php endforeach; ?>
                </div>
                <div>
                    <h4><i class="fas fa-share-alt"></i> ติดตามเรา</h4>
                    <a href="#"><i class="fab fa-facebook-square"></i> Facebook</a>
                    <a href="#"><i class="fab fa-line"></i> Line Official</a>
                    <a href="#"><i class="fab fa-youtube"></i> YouTube</a>
                </div>
            </div>
            <div class="footer-bottom">&copy; 2568 สำนักงานสาธารณสุขอำเภอเทพา</div>
        </div>
    </footer>

    <script>
        (function(){
            var canAccess = <?php echo $can_access ? 'true' : 'false'; ?>;
            var loginSuccess = <?php echo $login_success ? 'true' : 'false'; ?>;
            var visitorAlert = <?php echo $visitor_alert ? 'true' : 'false'; ?>;

            if (loginSuccess) { Swal.fire({ icon:'success', title:'เข้าสู่ระบบสำเร็จ', timer:3000, confirmButtonColor:'#1a7a5a' }); }
            if (visitorAlert) { Swal.fire({ icon:'info', title:'สถานะผู้มาเยือน', text:'คุณยังไม่ได้ลงทะเบียนใช้งาน', confirmButtonColor:'#1a7a5a' }); }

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

            const menuToggle = document.getElementById('menuToggle');
            const navMenu = document.getElementById('navMenu');
            menuToggle.addEventListener('click', function() {
                navMenu.classList.toggle('open');
                const icon = this.querySelector('i');
                icon.className = navMenu.classList.contains('open') ? 'fas fa-times' : 'fas fa-bars';
            });

            window.copyToClipboard = function(url) {
                if (navigator.clipboard) {
                    navigator.clipboard.writeText(url).then(() => Swal.fire({ icon:'success', title:'คัดลอกลิงก์สำเร็จ', timer:2000, confirmButtonColor:'#1a7a5a' }));
                } else {
                    var ta = document.createElement('textarea'); ta.value = url; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); document.body.removeChild(ta);
                    Swal.fire({ icon:'success', title:'คัดลอกลิงก์สำเร็จ', timer:2000, confirmButtonColor:'#1a7a5a' });
                }
            };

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
                    var link = e.target.closest('a');
                    if (!link) return;
                    var href = link.getAttribute('href');
                    if (!href || href === '#' || href.includes('logout.php') || href.includes('login.php')) return;
                    if (link.classList.contains('dropdown-toggle')) return;
                    if (link.closest('.doc-detail-main') || link.closest('.sidebar-widget') || link.closest('.cta-section')) return;
                    e.preventDefault();
                    Swal.fire({ icon:'warning', title:'ไม่สามารถเข้าถึงได้', text:'ท่านยังไม่ได้ลงทะเบียนใช้งาน', confirmButtonColor:'#1a7a5a' });
                }, true);
            }

            console.log('✅ document_detail.php - พร้อมใช้งาน เอกสาร ID: <?php echo $doc_id; ?>');
        })();
    </script>
</body>
</html>