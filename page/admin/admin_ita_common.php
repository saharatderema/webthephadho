<?php
session_start();
require_once '../../config/config.php';
require_once '../../config/db.php';

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: ../../login.php?return=' . urlencode($_SERVER['REQUEST_URI']));
    exit;
}
if (!in_array($_SESSION['user_role'] ?? '', ['admin', 'administrator'], true)) {
    header('Location: ' . BASE_PATH . '/index.php');
    exit;
}

$pdo = getDBConnection();

function ita_h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function ita_flash($type, $text) {
    return ['type' => $type, 'text' => $text];
}

function ita_history($pdo, $linkId, $yearId, $action, $oldUrl = null, $newUrl = null, $notes = null) {
    $stmt = $pdo->prepare('INSERT INTO web_ita_link_history (link_id, fiscal_year_id, user_id, action, old_link_url, new_link_url, notes, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([$linkId, $yearId, (int)($_SESSION['user_id'] ?? 0) ?: null, $action, $oldUrl, $newUrl, $notes, $_SERVER['REMOTE_ADDR'] ?? null]);
}

    function ita_structures($pdo, $activeOnly = false) {
    $where = $activeOnly ? ' WHERE is_active = 1' : '';
    return $pdo->query('SELECT * FROM web_ita_structure' . $where . ' ORDER BY category_code, group_code, display_order, id')->fetchAll(PDO::FETCH_ASSOC);
}

function ita_start($title, $active) {
    global $pdo;
    $itaTotalNews = 0; $itaTotalEvents = 0; $itaTotalDocuments = 0; $itaTotalImages = 0;
    try { $itaTotalNews = (int)$pdo->query('SELECT COUNT(*) FROM web_news')->fetchColumn(); } catch (Throwable $e) { $itaTotalNews = 0; }
    try { $itaTotalEvents = (int)$pdo->query('SELECT COUNT(*) FROM web_events')->fetchColumn(); } catch (Throwable $e) { $itaTotalEvents = 0; }
    try { $itaTotalDocuments = (int)$pdo->query('SELECT COUNT(*) FROM web_documents')->fetchColumn(); } catch (Throwable $e) { $itaTotalDocuments = 0; }
    try { $itaTotalImages = (int)$pdo->query('SELECT COUNT(*) FROM web_images')->fetchColumn(); } catch (Throwable $e) { $itaTotalImages = 0; }
    $items = [
        'admin_ita.php' => ['ภาพรวม', 'fa-chart-pie'],
        'admin_ita_config.php' => ['ค่าระบบ', 'fa-sliders'],
        'admin_ita_fiscal_year.php' => ['ปีงบประมาณ', 'fa-calendar-days'],
        'admin_ita_structure.php' => ['โครงสร้าง', 'fa-sitemap'],
        'admin_ita_links.php' => ['ลิงก์ ITA', 'fa-link'],
        'admin_ita_history.php' => ['ประวัติ', 'fa-clock-rotate-left'],
    ];
    $mainMenu = [
        ['main_admin.php', 'แดชบอร์ด', 'fa-tachometer-alt'],
        ['admin_news.php', 'จัดการข่าว', 'fa-newspaper'],
        ['admin_event.php', 'จัดการกิจกรรม', 'fa-calendar-alt'],
        ['admin_document.php', 'จัดการเอกสาร', 'fa-file-alt'],
        ['admin_link.php', 'จัดการลิงก์', 'fa-link'],
        ['admin_ita.php', 'จัดการระบบ ITA', 'fa-clipboard-check'],
        ['admin_intro.php', 'จัดการภาพหน้าแรก', 'fa-monument'],
        ['admin_heroslide.php', 'จัดการ Hero Slideshow', 'fa-sliders-h'],
        ['admin_pic.php', 'จัดการภาพ', 'fa-images'],
        ['admin_user.php', 'จัดการผู้ใช้', 'fa-users-cog'],
        ['logout.php', 'ออกจากระบบ', 'fa-sign-out-alt'],
    ];
    $currentFile = basename($_SERVER['PHP_SELF'] ?? '');
    $bp = ita_h(BASE_PATH);
    $badgeNews = '<span class="badge-menu">' . (int)$itaTotalNews . '</span>';
    $badgeEvent = '<span class="badge-menu">' . (int)$itaTotalEvents . '</span>';
    $badgeDoc = '<span class="badge-menu">' . (int)$itaTotalDocuments . '</span>';
    $badgeImg = '<span class="badge-red"><i class="fas fa-image" style="font-size:0.55rem;margin-right:3px;"></i> ' . (int)$itaTotalImages . '</span>';
    $itaFiles = ['admin_ita.php', 'admin_ita_config.php', 'admin_ita_fiscal_year.php', 'admin_ita_structure.php', 'admin_ita_links.php', 'admin_ita_history.php'];
    $onIta = in_array($currentFile, $itaFiles, true);
    $mainMenuHtml = ''
        . '<li class="menu-label"><i class="fas fa-th-large"></i> หลัก</li>'
        . '<li><a href="' . $bp . '/page/admin/main_admin.php"' . ($currentFile === 'main_admin.php' ? ' class="active"' : '') . '><i class="fas fa-tachometer-alt"></i> แดชบอร์ด</a></li>'
        . '<li><a href="' . $bp . '/main.php" target="_blank" rel="noopener noreferrer"><i class="fas fa-home"></i> หน้าเว็บหลัก</a></li>'
        . '<li><a href="' . $bp . '/page/admin/main_admin.php#settings"><i class="fas fa-cog"></i> ตั้งค่าเว็บไซต์</a></li>'
        . '<li class="menu-label"><i class="fas fa-content"></i> เนื้อหา</li>'
        . '<li><a href="' . $bp . '/page/admin/admin_news.php"><i class="fas fa-newspaper"></i> จัดการข่าว ' . $badgeNews . '</a></li>'
        . '<li><a href="' . $bp . '/page/admin/admin_event.php"><i class="fas fa-calendar-alt"></i> จัดการกิจกรรม ' . $badgeEvent . '</a></li>'
        . '<li><a href="' . $bp . '/page/admin/admin_document.php"><i class="fas fa-file-alt"></i> จัดการเอกสาร ' . $badgeDoc . '</a></li>'
        . '<li><a href="' . $bp . '/page/admin/admin_link.php"><i class="fas fa-link"></i> จัดการลิงก์</a></li>'
        . '<li><a href="' . $bp . '/page/admin/admin_ita.php"' . ($onIta ? ' class="active"' : '') . '><i class="fas fa-clipboard-check"></i> จัดการระบบ ITA</a></li>'
        . '<li><a href="' . $bp . '/page/admin/admin_intro.php" class="menu-red"><i class="fas fa-monument"></i> จัดการภาพหน้าแรก</a></li>'
        . '<li><a href="' . $bp . '/page/admin/admin_heroslide.php" class="menu-red"><i class="fas fa-sliders-h"></i> จัดการ Hero Slideshow</a></li>'
        . '<!-- ===== เมนูจัดการภาพ (โทนสีแดง) ===== -->'
        . '<li><a href="' . $bp . '/page/admin/admin_pic.php" class="menu-red"><i class="fas fa-images"></i> จัดการภาพ ' . $badgeImg . '</a></li>'
        . '<li class="menu-label"><i class="fas fa-users"></i> ระบบ</li>'
        . '<li><a href="' . $bp . '/page/admin/admin_user.php"><i class="fas fa-users-cog"></i> จัดการผู้ใช้</a></li>'
        . '<li><a href="' . $bp . '/page/admin/admin_user_setup.php"><i class="fas fa-sliders-h"></i> ตั้งค่าระบบผู้ใช้</a></li>'
        . '<li><a href="#"><i class="fas fa-chart-bar"></i> รายงาน</a></li>';

    echo '<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.ita_h($title).' - Admin</title><base href="'.ita_h(BASE_HREF).'"><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Kanit:wght@400;600;700&display=swap" rel="stylesheet"><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css"><style>
:root{--brand:#8b0000;--brand-dark:#4a0404;--brand-soft:#fff3f2;--accent:#2e7d32;--ink:#20283a;--muted:#738096;--line:#e6ebf2;--bg:#f6f8fb;--white:#fff;--shadow:0 12px 30px rgba(35,48,70,.07);--radius:16px;--sidebar-w:280px}*{box-sizing:border-box}html{scroll-behavior:smooth}body{margin:0;background:radial-gradient(circle at 100% 0,#fff1ef 0,transparent 28%),var(--bg);color:var(--ink);font-family:Kanit,sans-serif}.admin-shell{display:flex;min-height:100vh}.sidebar{width:var(--sidebar-w);background:linear-gradient(180deg,#4a0404 0%,#8b0000 100%);color:rgba(255,255,255,.85);position:sticky;top:0;height:100vh;overflow-y:auto;padding:0 0 20px;box-shadow:4px 0 30px rgba(0,0,0,.15)}.sidebar-brand{padding:28px 24px 24px;border-bottom:1px solid rgba(255,255,255,.06);display:flex;align-items:center;gap:16px}.sidebar-brand .brand-icon{width:52px;height:52px;background:linear-gradient(135deg,#7f0000 0%,#d32f2f 100%);border-radius:14px;display:flex;align-items:center;justify-content:center;font-size:1.8rem;color:#fff;box-shadow:0 4px 20px rgba(127,0,0,.4)}.sidebar-brand .brand-text{font-weight:700;font-size:1.1rem;line-height:1.3;color:#fff}.sidebar-brand .brand-text small{display:block;font-weight:300;font-size:.7rem;color:rgba(255,255,255,.5);letter-spacing:1px}.sidebar-menu{list-style:none;padding:16px 12px;margin:0}.sidebar-menu .menu-label{font-size:.65rem;text-transform:uppercase;letter-spacing:1.5px;color:rgba(255,255,255,.25);padding:12px 12px 8px;font-weight:600}.sidebar-menu li{margin:2px 0}.sidebar-menu li a{display:flex;align-items:center;gap:14px;padding:12px 18px;color:rgba(255,255,255,.6);transition:.2s ease;border-radius:10px;font-weight:400;font-size:.92rem}.sidebar-menu li a i{width:22px;text-align:center;font-size:1.1rem;color:rgba(255,255,255,.35);transition:.2s ease}.sidebar-menu li a:hover{background:rgba(211,47,47,.2);color:#fff}.sidebar-menu li a:hover i{color:#f6c445}.sidebar-menu li a.active{background:rgba(211,47,47,.25);color:#fff;box-shadow:inset 4px 0 0 #f6c445}.sidebar-menu li a.active i{color:#f6c445}.sidebar-footer{padding:0 20px;border-top:1px solid rgba(255,255,255,.06);margin-top:14px;padding-top:16px}.sidebar-footer a{color:rgba(255,255,255,.4);display:flex;align-items:center;gap:12px;padding:10px 16px;border-radius:10px;transition:.2s ease;font-size:.9rem}.sidebar-footer a:hover{background:rgba(211,47,47,.2);color:#fff}.main-content{flex:1;padding:28px 24px 50px}.wrap{max-width:1440px;margin:auto;padding:0}.top{display:flex;justify-content:space-between;align-items:center;gap:20px;margin-bottom:22px}.eyebrow{display:flex;align-items:center;gap:8px;color:var(--brand);font-size:.78rem;font-weight:700;letter-spacing:.7px;text-transform:uppercase}.top h1{margin:4px 0 0;font-size:clamp(1.55rem,3vw,2.15rem);font-weight:700;letter-spacing:0}.top p{margin:4px 0 0;color:var(--muted);font-size:.95rem}.back{display:inline-flex;align-items:center;gap:8px;color:var(--brand);font-weight:600;white-space:nowrap}.nav{display:flex;flex-wrap:wrap;gap:8px;padding:8px;margin-bottom:24px;background:rgba(255,255,255,.78);border:1px solid var(--line);border-radius:14px;box-shadow:0 4px 16px rgba(35,48,70,.04)}.nav a{display:inline-flex;align-items:center;gap:8px;padding:10px 14px;border-radius:10px;color:var(--muted);font-size:.9rem;font-weight:500;transition:.2s ease}.nav a:hover{color:var(--brand);background:var(--brand-soft)}.nav a.active{color:#fff;background:linear-gradient(135deg,var(--brand-dark),var(--brand));box-shadow:0 5px 12px rgba(139,0,0,.2)}.grid{display:grid;grid-template-columns:minmax(300px,360px) minmax(0,1fr);gap:22px}.card{background:rgba(255,255,255,.96);border:1px solid var(--line);border-radius:var(--radius);padding:22px;margin-bottom:22px;box-shadow:var(--shadow)}.card h2{display:flex;align-items:center;gap:10px;margin:0 0 18px;font-size:1.17rem}.card h2:before{content:"";width:4px;height:20px;border-radius:4px;background:linear-gradient(var(--brand),#ed6a60)}.form{display:grid;gap:13px}.form label{font-weight:600;font-size:.9rem}.form input,.form textarea,.form select{width:100%;margin-top:6px;border:1px solid var(--line);border-radius:9px;padding:10px 12px;font:inherit;background:#fff}.form textarea{min-height:75px;resize:vertical}.check{display:flex!important;align-items:center;gap:8px}.check input{width:17px!important;margin:0!important;accent-color:var(--accent)}.btn{border:0;border-radius:9px;padding:9px 13px;color:#fff;background:linear-gradient(135deg,var(--brand-dark),var(--brand));font:inherit;font-weight:600;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:7px}.item{display:flex;flex-direction:column;gap:6px;padding:12px 14px;border:1px solid var(--line);border-radius:12px;background:#fff;box-shadow:0 4px 12px rgba(35,48,70,.03);margin-bottom:10px}.item strong{font-size:1rem}.meta{display:block;color:var(--muted);font-size:.84rem;line-height:1.6}.notice{padding:12px 15px;border-radius:10px;margin-bottom:18px}.success{background:#ecf8ef;color:#216c3d}.error{background:#fff0f0;color:#a42d2d}.empty{padding:18px 12px;color:var(--muted);text-align:center}.item a{color:var(--brand)}@media(max-width:980px){.admin-shell{display:block}.sidebar{position:relative;height:auto}.main-content{padding:20px 16px 32px}.grid{grid-template-columns:1fr}}</style><link rel="stylesheet" href="'.ita_h(BASE_PATH).'/assets/css/admin-lte.css?v=1"></head><body class="lte-body"><div class="admin-shell"><aside class="sidebar"><div class="sidebar-brand"><div class="brand-icon"><i class="fas fa-heartbeat"></i></div><div class="brand-text">สสอ.เทพา<small>ADMIN PANEL</small></div></div><ul class="sidebar-menu">';

    echo $mainMenuHtml;
    echo '</ul><div class="sidebar-footer"><a href="'.ita_h(BASE_PATH).'/logout.php"><i class="fas fa-sign-out-alt"></i> ออกจากระบบ</a></div></aside><main class="main-content"><header class="top"><div><div class="eyebrow"><i class="fas fa-shield-heart"></i> ITA MANAGEMENT</div><h1><i class="fas fa-clipboard-check" style="color:var(--brand);font-size:.85em"></i> จัดการระบบ ITA</h1><p>'.ita_h($title).'</p></div><a class="back" href="'.ita_h(BASE_PATH).'/page/admin/main_admin.php"><i class="fas fa-arrow-left"></i> กลับแดชบอร์ด</a></header><nav class="nav">';

    foreach ($items as $file => $item) {
        echo '<a class="'.($file === $active ? 'active' : '').'" href="'.ita_h(BASE_PATH).'/page/admin/'.$file.'"><i class="fas '.ita_h($item[1]).'"></i> '.ita_h($item[0]).'</a>';
    }

    echo '</nav>';
}

function ita_end() {
    echo '</main></div><script src="'.ita_h(BASE_PATH).'/assets/js/admin-lte.js?v=1" defer></script></body></html>';
}
