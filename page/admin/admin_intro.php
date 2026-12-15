<?php
session_start();

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: ../../login.php?return=' . urlencode($_SERVER['REQUEST_URI']));
    exit;
}

$allowed_roles = ['admin', 'administrator'];
if (!isset($_SESSION['user_role']) || !in_array($_SESSION['user_role'], $allowed_roles)) {
    header('Location: ../index.php');
    exit;
}

require_once '../../config/config.php';
require_once '../../config/db.php';
$pdo = getDBConnection();

$message = '';
$message_type = '';

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS web_intro (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL DEFAULT '',
        subtitle VARCHAR(255) NOT NULL DEFAULT '',
        image_path VARCHAR(500) NOT NULL DEFAULT '',
        image_name VARCHAR(255) NOT NULL DEFAULT '',
        button_primary_text VARCHAR(150) NOT NULL DEFAULT 'เข้าสู่เว็บไซต์ สสอ.เทพา',
        button_primary_url VARCHAR(500) NOT NULL DEFAULT 'main.php',
        button_secondary_text VARCHAR(150) NOT NULL DEFAULT 'ถวายพระพร',
        button_secondary_url VARCHAR(500) NOT NULL DEFAULT 'https://www.royaloffice.th/',
        notes TEXT NULL,
        status ENUM('active','inactive') NOT NULL DEFAULT 'active',
        sort_order INT NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) {
    error_log('Failed to create web_intro table: ' . $e->getMessage());
}

function uploadIntroImage($file) {
    $uploadDir = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/uploads/images';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    if (!isset($file) || !is_array($file) || $file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'message' => 'เกิดข้อผิดพลาดในการอัปโหลดภาพ'];
    }

    $allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    $allowedMime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    $maxSize = 10 * 1024 * 1024;

    $filename = basename($file['name']);
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $size = (int)$file['size'];

    if ($size <= 0 || $size > $maxSize) {
        return ['success' => false, 'message' => 'ขนาดไฟล์ต้องไม่เกิน 10 MB'];
    }

    if (!in_array($ext, $allowedExt)) {
        return ['success' => false, 'message' => 'รองรับเฉพาะไฟล์ jpg, jpeg, png, gif, webp'];
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!in_array($mime, $allowedMime)) {
        return ['success' => false, 'message' => 'ประเภทไฟล์ไม่ใช่รูปภาพที่รองรับ'];
    }

    $newName = 'intro_' . time() . '_' . uniqid() . '.' . $ext;
    $target = $uploadDir . '/' . $newName;

    if (!move_uploaded_file($file['tmp_name'], $target)) {
        return ['success' => false, 'message' => 'ไม่สามารถย้ายไฟล์เข้าสู่โฟลเดอร์ได้'];
    }

    return [
        'success' => true,
        'path' => 'uploads/images/' . $newName,
        'name' => $newName
    ];
}

function resolveIntroImage($path) {
    if (empty($path)) {
        return BASE_PATH . '/img/intro/intro1.jpg';
    }

    if (preg_match('/^https?:\/\//', $path)) {
        return $path;
    }

    if (strpos($path, '/') === 0) {
        return BASE_PATH . $path;
    }

    return BASE_PATH . '/' . ltrim($path, '/');
}

$action = $_GET['action'] ?? 'list';
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$introData = null;

if ($action === 'view' || $action === 'edit') {
    if ($id > 0) {
        $stmt = $pdo->prepare('SELECT * FROM web_intro WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $introData = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$introData) {
            $message = 'ไม่พบข้อมูลภาพหน้าหลัก';
            $message_type = 'error';
            $action = 'list';
        }
    }
}

if ($action === 'delete' && $id > 0) {
    try {
        $stmt = $pdo->prepare('SELECT image_path FROM web_intro WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($row['image_path']) && !preg_match('/^https?:\/\//', $row['image_path'])) {
            $localFile = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . ltrim($row['image_path'], '/');
            if (file_exists($localFile)) {
                @unlink($localFile);
            }
        }

        $stmt = $pdo->prepare('DELETE FROM web_intro WHERE id = ?');
        $stmt->execute([$id]);

        $message = 'ลบข้อมูลเรียบร้อยแล้ว';
        $message_type = 'success';
    } catch (PDOException $e) {
        $message = 'เกิดข้อผิดพลาดในการลบข้อมูล: ' . $e->getMessage();
        $message_type = 'error';
    }

    header('Location: ' . BASE_PATH . '/page/admin/admin_intro.php?msg=' . urlencode($message) . '&type=' . $message_type);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = $_POST['action'] ?? 'add';
    $targetId = isset($_POST['id']) ? (int)$_POST['id'] : 0;

    $title = trim($_POST['title'] ?? '');
    $subtitle = trim($_POST['subtitle'] ?? '');
    $primaryText = trim($_POST['button_primary_text'] ?? 'เข้าสู่เว็บไซต์ สสอ.เทพา');
    $primaryUrl = trim($_POST['button_primary_url'] ?? 'main.php');
    $secondaryText = trim($_POST['button_secondary_text'] ?? 'ถวายพระพร');
    $secondaryUrl = trim($_POST['button_secondary_url'] ?? 'https://www.royaloffice.th/');
    $status = $_POST['status'] ?? 'active';
    $sortOrder = isset($_POST['sort_order']) ? (int)$_POST['sort_order'] : 0;
    $notes = trim($_POST['notes'] ?? '');

    if ($title === '') {
        $message = 'กรุณากรอกหัวข้อหน้าเว็บ';
        $message_type = 'error';
    } else {
        $imagePath = trim($_POST['image_path'] ?? '');
        $uploaded = null;

        if (!empty($_FILES['image']['name'])) {
            $uploaded = uploadIntroImage($_FILES['image']);
            if (!$uploaded['success']) {
                $message = $uploaded['message'];
                $message_type = 'error';
            } else {
                $imagePath = $uploaded['path'];
            }
        }

        if ($message_type !== 'error') {
            if ($imagePath === '') {
                $imagePath = 'img/intro/intro1.jpg';
            }

            try {
                if ($postAction === 'edit' && $targetId > 0) {
                    $oldRow = $pdo->prepare('SELECT image_path FROM web_intro WHERE id = ? LIMIT 1');
                    $oldRow->execute([$targetId]);
                    $oldData = $oldRow->fetch(PDO::FETCH_ASSOC);

                    if ($uploaded && $oldData && !empty($oldData['image_path']) && !preg_match('/^https?:\/\//', $oldData['image_path'])) {
                        $oldFile = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . ltrim($oldData['image_path'], '/');
                        if (file_exists($oldFile) && $oldData['image_path'] !== $imagePath) {
                            @unlink($oldFile);
                        }
                    }

                    $stmt = $pdo->prepare('UPDATE web_intro SET title = ?, subtitle = ?, image_path = ?, image_name = ?, button_primary_text = ?, button_primary_url = ?, button_secondary_text = ?, button_secondary_url = ?, notes = ?, status = ?, sort_order = ?, updated_at = NOW() WHERE id = ?');
                    $stmt->execute([
                        $title,
                        $subtitle,
                        $imagePath,
                        basename($imagePath),
                        $primaryText,
                        $primaryUrl,
                        $secondaryText,
                        $secondaryUrl,
                        $notes,
                        $status,
                        $sortOrder,
                        $targetId
                    ]);
                    $message = 'อัปเดตข้อมูลหน้าเว็บเรียบร้อยแล้ว';
                } else {
                    $stmt = $pdo->prepare('INSERT INTO web_intro (title, subtitle, image_path, image_name, button_primary_text, button_primary_url, button_secondary_text, button_secondary_url, notes, status, sort_order, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())');
                    $stmt->execute([
                        $title,
                        $subtitle,
                        $imagePath,
                        basename($imagePath),
                        $primaryText,
                        $primaryUrl,
                        $secondaryText,
                        $secondaryUrl,
                        $notes,
                        $status,
                        $sortOrder
                    ]);
                    $message = 'เพิ่มข้อมูลหน้าเว็บเรียบร้อยแล้ว';
                }
                $message_type = 'success';
            } catch (PDOException $e) {
                $message = 'เกิดข้อผิดพลาดในการบันทึกข้อมูล: ' . $e->getMessage();
                $message_type = 'error';
            }
        }
    }

    if ($message_type === 'success') {
        header('Location: ' . BASE_PATH . '/page/admin/admin_intro.php?msg=' . urlencode($message) . '&type=' . $message_type);
        exit;
    }
}

$stmt = $pdo->query('SELECT * FROM web_intro ORDER BY sort_order ASC, id DESC');
$introRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
// ============================================================
// รับข้อความแจ้งเตือนจาก redirect (msg/type) - ให้ตรงกับต้นแบบ admin_news.php
// ============================================================
if (isset($_GET['msg'])) {
    $message = (string)$_GET['msg'];
    $message_type = in_array($_GET['type'] ?? '', ['success', 'error', 'warning'], true) ? $_GET['type'] : 'success';
}

// ============================================================
// สถิติสำหรับ Sidebar (ให้ตรงกับต้นแบบ admin_news.php)
// ============================================================
$totalNews = 0;
$totalEvents = 0;
$totalDocuments = 0;
$totalImages = 0;
try { $totalNews = (int)$pdo->query("SELECT COUNT(*) FROM web_news")->fetchColumn(); } catch (PDOException $e) { $totalNews = 0; }
try { $totalEvents = (int)$pdo->query("SELECT COUNT(*) FROM web_events")->fetchColumn(); } catch (PDOException $e) { $totalEvents = 0; }
try { $totalDocuments = (int)$pdo->query("SELECT COUNT(*) FROM web_documents")->fetchColumn(); } catch (PDOException $e) { $totalDocuments = 0; }
try { $totalImages = (int)$pdo->query("SELECT COUNT(*) FROM web_images")->fetchColumn(); } catch (PDOException $e) { $totalImages = 0; }

$currentUserName = (string)($_SESSION['user_name'] ?? ($_SESSION['username'] ?? 'Admin'));
$currentUserInitial = mb_substr($currentUserName, 0, 1, 'UTF-8');

// ค่าเริ่มต้นของฟอร์ม (ใช้ทั้งโหมดเพิ่มและแก้ไข)
$formIntro = $introData ?? [
    'title' => '',
    'subtitle' => '',
    'image_path' => '',
    'button_primary_text' => 'เข้าสู่เว็บไซต์ สสอ.เทพา',
    'button_primary_url' => 'main.php',
    'button_secondary_text' => 'ถวายพระพร',
    'button_secondary_url' => 'https://www.royaloffice.th/',
    'notes' => '',
    'status' => 'active',
    'sort_order' => 0
];
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>จัดการภาพหน้าแรก - สำนักงานสาธารณสุขอำเภอเทพา</title>
    <base href="<?php echo BASE_HREF; ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" defer></script>
    <style>
        /* ===== CSS (โทนสีแดงตาม main_admin.php) ===== */
        * { margin:0; padding:0; box-sizing:border-box; }
        body { font-family: 'Kanit', sans-serif; background: #f5f7fb; color: #1a1a2e; min-height:100vh; }
        :root {
            --gradient-primary: linear-gradient(135deg, #7f0000 0%, #d32f2f 50%, #ff6f60 100%);
            --gradient-red: linear-gradient(135deg, #c62828 0%, #e53935 50%, #ef5350 100%);
            --gradient-blue: linear-gradient(135deg, #1565c0 0%, #1976d2 50%, #1e88e5 100%);
            --gradient-orange: linear-gradient(135deg, #e65100 0%, #f57c00 50%, #ff9800 100%);
            --gradient-purple: linear-gradient(135deg, #6a1b9a 0%, #7b1fa2 50%, #9c27b0 100%);
            --gradient-gold: linear-gradient(135deg, #b8860b 0%, #d4a017 50%, #f6c445 100%);
            --shadow-card: 0 10px 30px rgba(20, 29, 45, 0.06);
            --radius-lg: 20px;
            --radius-md: 14px;
            --radius-sm: 10px;
            --transition: background-color .15s ease, border-color .15s ease, color .15s ease;
            --line: #eef0f4;
            --panel-soft: #fafbfd;
        }
        a { text-decoration:none; }
        ::-webkit-scrollbar { width:8px; }
        ::-webkit-scrollbar-track { background:#f1f1f1; border-radius:10px; }
        ::-webkit-scrollbar-thumb { background:linear-gradient(180deg,#7f0000,#d32f2f); border-radius:10px; }

        .hamburger {
            display: none;
            background: none;
            border: none;
            font-size: 1.8rem;
            color: #1a1a2e;
            cursor: pointer;
            padding: 8px;
            transition: var(--transition);
            position: fixed;
            top: 16px;
            left: 16px;
            z-index: 1001;
            background: white;
            border-radius: var(--radius-sm);
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
            width: 48px;
            height: 48px;
            display: none;
            align-items: center;
            justify-content: center;
        }
        .hamburger:hover { background: #f0f0f0; }
        .hamburger.open { left: 296px; }

        .sidebar-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.5);
            z-index: 999;
        }
        .sidebar-overlay.show { display: block; }

        .admin-wrapper { display:flex; min-height:100vh; }
        .sidebar { width: 280px; background: linear-gradient(180deg, #4a0404 0%, #8b0000 100%); color: rgba(255,255,255,0.85); padding: 0 0 20px 0; position: fixed; top:0; left:0; bottom:0; overflow-y:auto; transition: var(--transition); z-index:1000; box-shadow: 4px 0 30px rgba(0,0,0,0.15); }
        .sidebar-brand { padding: 28px 24px 24px; border-bottom: 1px solid rgba(255,255,255,0.06); display: flex; align-items: center; gap: 16px; }
        .sidebar-brand .brand-icon { width: 52px; height: 52px; background: var(--gradient-primary); border-radius: var(--radius-md); display: flex; align-items: center; justify-content: center; font-size: 1.8rem; color: white; box-shadow: 0 4px 20px rgba(10,76,58,0.4); }
        .sidebar-brand .brand-text { font-weight: 700; font-size: 1.1rem; line-height: 1.3; color: white; }
        .sidebar-brand .brand-text small { display: block; font-weight: 300; font-size: 0.7rem; color: rgba(255,255,255,0.5); letter-spacing: 1px; }
        .sidebar-menu { list-style: none; padding: 16px 12px; }
        .sidebar-menu .menu-label { font-size: 0.65rem; text-transform: uppercase; letter-spacing: 1.5px; color: rgba(255,255,255,0.25); padding: 12px 12px 8px; font-weight: 600; }
        .sidebar-menu li { margin: 2px 0; }
        .sidebar-menu li a { display: flex; align-items: center; gap: 14px; padding: 12px 18px; color: rgba(255,255,255,0.6); transition: var(--transition); border-radius: var(--radius-sm); font-weight: 400; font-size: 0.92rem; }
        .sidebar-menu li a i { width: 22px; text-align: center; font-size: 1.1rem; color: rgba(255,255,255,0.35); transition: var(--transition); }
        .sidebar-menu li a:hover { background: rgba(211,47,47,0.2); color: white; }
        .sidebar-menu li a:hover i { color: #f6c445; }
        .sidebar-menu li a.active { background: rgba(211,47,47,0.25); color: white; box-shadow: inset 4px 0 0 #f6c445; }
        .sidebar-menu li a.active i { color: #f6c445; }
        .sidebar-menu li a .badge-menu { margin-left: auto; background: var(--gradient-primary); color: white; font-size: 0.65rem; padding: 2px 10px; border-radius: 30px; font-weight: 600; }
        
        /* ===== GOLD MENU ITEM (จัดการภาพ) — เด่นแยกจากโทนแดงหลัก ===== */
        .sidebar-menu li a.menu-red {
            color: #f6c445;
            position: relative;
            overflow: hidden;
        }
        .sidebar-menu li a.menu-red i {
            color: #f6c445;
        }
        .sidebar-menu li a.menu-red::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: linear-gradient(135deg, rgba(246, 196, 69, 0.10) 0%, rgba(212, 160, 23, 0.06) 100%);
            border-radius: var(--radius-sm);
            opacity: 0;
            transition: var(--transition);
        }
        .sidebar-menu li a.menu-red:hover::before {
            opacity: 1;
        }
        .sidebar-menu li a.menu-red:hover {
            color: #ffd873;
            background: rgba(246, 196, 69, 0.12);
        }
        .sidebar-menu li a.menu-red:hover i {
            color: #ffd873;
        }
        .sidebar-menu li a.menu-red .badge-red {
            margin-left: auto;
            background: var(--gradient-gold);
            color: #4a2e00;
            font-size: 0.65rem;
            padding: 2px 10px;
            border-radius: 30px;
            font-weight: 600;
            box-shadow: 0 2px 12px rgba(212, 160, 23, 0.45);
        }
        
        .sidebar-footer { position: absolute; bottom: 20px; width: 100%; padding: 0 20px; border-top: 1px solid rgba(255,255,255,0.06); padding-top: 16px; }
        .sidebar-footer a { color: rgba(255,255,255,0.4); display: flex; align-items: center; gap: 12px; padding: 10px 16px; border-radius: var(--radius-sm); transition: var(--transition); font-size: 0.9rem; }
        .sidebar-footer a:hover { background: rgba(211,47,47,0.2); color: white; }
        .sidebar-footer a i { width: 20px; }

        .main-content { margin-left: 280px; flex:1; padding: 28px 32px 40px; transition: var(--transition); }
        .topbar { display: flex; justify-content: space-between; align-items: center; background: white; padding: 16px 28px; border-radius: var(--radius-md); box-shadow: 0 2px 12px rgba(0,0,0,0.04); margin-bottom: 28px; border: 1px solid rgba(0,0,0,0.02); }
        .topbar .page-title { display: flex; align-items: center; gap: 12px; }
        .topbar .page-title h2 { font-size: 1.4rem; font-weight: 700; background: var(--gradient-primary); -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text; }
        .topbar .page-title i { font-size: 1.6rem; color: #d32f2f; }
        .topbar .user-info { display: flex; align-items: center; gap: 14px; }
        .topbar .user-info .user-name { font-weight: 500; color: #1a1a2e; }
        .topbar .user-info .avatar { width: 42px; height: 42px; border-radius: 50%; background: var(--gradient-primary); color: white; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 1.1rem; box-shadow: 0 4px 15px rgba(10,76,58,0.3); cursor: pointer; flex-shrink: 0; }

        .breadcrumb { font-size: 0.85rem; color: #888; margin-bottom: 24px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .breadcrumb a { color: #d32f2f; font-weight: 500; transition: var(--transition); }
        .breadcrumb a:hover { opacity: 0.7; }
        .breadcrumb span { color: #aaa; }

        .card { background: white; border-radius: var(--radius-lg); box-shadow: var(--shadow-card); padding: 28px 30px; margin-bottom: 28px; border: 1px solid rgba(0,0,0,0.02); transition: var(--transition); }
        .card:hover { box-shadow: 0 12px 45px rgba(0,0,0,0.07); }
        .card-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #f0f2f5; padding-bottom: 16px; margin-bottom: 22px; flex-wrap: wrap; gap: 12px; }
        .card-header h3 { font-size: 1.1rem; font-weight: 600; color: #1a1a2e; display: flex; align-items: center; gap: 10px; }
        .card-header h3 i { color: #d32f2f; }

        .btn { padding: 10px 30px; border: none; border-radius: var(--radius-sm); font-weight: 600; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-size: 0.9rem; display: inline-flex; align-items: center; gap: 8px; }
        .btn-primary { background: var(--gradient-primary); color: white; box-shadow: 0 4px 20px rgba(10,76,58,0.25); }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 8px 35px rgba(10,76,58,0.35); }
        .btn-secondary { background: #eef0f4; color: #444; }
        .btn-secondary:hover { background: #e2e5ea; }
        .btn-danger { background: var(--gradient-red); color: white; box-shadow: 0 4px 20px rgba(198,40,40,0.25); }
        .btn-danger:hover { background: #b71c1c; transform: translateY(-2px); box-shadow: 0 8px 35px rgba(198,40,40,0.35); }

        .btn-add { background: var(--gradient-primary); color: white; padding: 8px 22px; border-radius: 30px; font-size: 0.85rem; border: none; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 4px 15px rgba(10,76,58,0.25); white-space: nowrap; }
        .btn-add:hover { transform: translateY(-2px); box-shadow: 0 8px 30px rgba(10,76,58,0.35); }
        .btn-category { background: #6c757d; color: white; padding: 6px 16px; border-radius: 30px; font-size: 0.8rem; border: none; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
        .btn-category:hover { background: #5a6268; transform: translateY(-2px); }

        .btn-sm { padding: 6px 14px; border: none; border-radius: var(--radius-sm); font-weight: 600; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; }
        .btn-view { background: #6c757d; color: white; }
        .btn-view:hover { background: #5a6268; transform: translateY(-2px); }
        .btn-edit { background: #1976d2; color: white; }
        .btn-edit:hover { background: #0d47a1; transform: translateY(-2px); }
        .btn-delete { background: var(--gradient-red); color: white; }
        .btn-delete:hover { background: #b71c1c; transform: translateY(-2px); }
        .btn-publish { background: #2e7d32; color: white; }
        .btn-publish:hover { background: #1b5e20; transform: translateY(-2px); }

        .table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 0 -10px; padding: 0 10px; }
        table { width: 100%; border-collapse: collapse; font-size: 0.9rem; min-width: 700px; }
        table th { background: #f8f9fc; text-align: left; padding: 12px 16px; border-bottom: 2px solid #eef0f4; font-weight: 600; color: #444; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.5px; }
        table td { padding: 12px 16px; border-bottom: 1px solid #f0f2f5; vertical-align: middle; }
        table tr:hover td { background: #fafbfd; }

        .status-badge { display: inline-block; padding: 3px 14px; border-radius: 30px; font-size: 0.75rem; font-weight: 600; white-space: nowrap; }
        .status-published { background: #e8f5e9; color: #2e7d32; }
        .status-draft { background: #fff3e0; color: #e65100; }

        .form-group { margin-bottom: 22px; }
        .form-group label { display: block; font-weight: 600; margin-bottom: 6px; color: #333; font-size: 0.9rem; }
        .form-group label .required { color: #c62828; }
        .form-group input, .form-group textarea, .form-group select {
            width: 100%; padding: 12px 16px; border: 2px solid #eef0f4; border-radius: var(--radius-sm); font-family: 'Kanit', sans-serif; font-size: 0.95rem; transition: var(--transition); background: #fafbfd; color: #1a1a2e;
        }
        .form-group input:focus, .form-group textarea:focus, .form-group select:focus {
            border-color: #d32f2f; outline: none; box-shadow: 0 0 0 4px rgba(211,47,47,0.10); background: white;
        }
        .form-group textarea { resize: vertical; min-height: 120px; }
        .form-group select { appearance: none; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 12 12'%3E%3Cpath fill='%23666' d='M6 8L1 3h10z'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 14px center; padding-right: 40px; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }

        .category-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 6px;
        }
        .category-header label {
            font-weight: 600;
            color: #333;
            font-size: 0.9rem;
            margin-bottom: 0;
        }

        .form-actions { display: flex; gap: 12px; margin-top: 6px; flex-wrap: wrap; }
        .help-text { font-size: 0.8rem; color: #888; margin-top: 4px; }

        .upload-zone { border: 2px dashed #d32f2f; padding: 30px; text-align: center; border-radius: var(--radius-sm); background: #f0f7f4; transition: var(--transition); cursor: pointer; }
        .upload-zone:hover { background: #e8f5f0; border-color: #7f0000; }
        .upload-zone i { font-size: 3rem; color: #d32f2f; margin-bottom: 10px; display: block; }
        .upload-zone p { color: #666; font-weight: 400; }

        .file-item { display: inline-flex; align-items: center; gap: 10px; background: #f8f9fc; border: 1px solid #eef0f4; border-radius: var(--radius-sm); padding: 8px 14px; margin: 4px; }
        .file-item .file-icon { font-size: 1.2rem; color: #d32f2f; }
        .file-item .file-name { font-weight: 500; font-size: 0.85rem; }
        .file-item .file-size { font-size: 0.75rem; color: #888; }

        .file-list { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 10px; }
        .file-item-existing {
            background: #f8f9fc;
            border: 1px solid #eef0f4;
            border-radius: var(--radius-sm);
            padding: 10px 14px;
            display: flex;
            align-items: center;
            gap: 12px;
            transition: var(--transition);
        }
        .file-item-existing:hover { background: #f0f2f5; }
        .file-item-existing .file-icon { font-size: 1.5rem; color: #d32f2f; }
        .file-item-existing .file-info { flex:1; }
        .file-item-existing .file-info .file-name { font-weight:500; font-size:0.9rem; }
        .file-item-existing .file-info .file-size { font-size:0.75rem; color:#888; }
        .file-item-existing .file-thumb { width: 60px; height: 60px; object-fit: cover; border-radius: 6px; border: 1px solid #ddd; }
        .file-item-existing .file-actions { display: flex; gap: 6px; }

        .delete-section {
            margin-top: 25px;
            padding-top: 25px;
            border-top: 2px solid #ffebee;
        }
        .delete-section .btn-danger { font-size: 1rem; padding: 12px 35px; }

        .news-content { line-height: 1.8; font-size: 1rem; }
        .news-meta { display: flex; gap: 20px; flex-wrap: wrap; color: #666; font-size: 0.9rem; margin-bottom: 15px; padding-bottom: 15px; border-bottom: 1px solid #eee; }
        .news-meta i { margin-right: 5px; color: #d32f2f; }

        .cover-image { max-width: 100%; max-height: 400px; border-radius: var(--radius-sm); box-shadow: 0 4px 15px rgba(0,0,0,0.08); margin-bottom: 20px; object-fit: cover; }
        .cover-placeholder { background: #f0f2f5; border-radius: var(--radius-sm); padding: 40px; text-align: center; color: #aaa; margin-bottom: 20px; }
        .cover-placeholder i { font-size: 3rem; display: block; margin-bottom: 10px; color: #ddd; }

        .link-detail-section {
            margin-top: 20px;
            padding-top: 20px;
            border-top: 2px solid #f0f2f5;
        }
        .link-detail-section .btn-link { font-size: 1rem; padding: 12px 35px; }

        .alert { padding: 16px 22px; border-radius: var(--radius-sm); margin-bottom: 22px; font-weight: 500; display: flex; align-items: center; gap: 12px; border-left: 4px solid; }
        .alert-success { background: #e8f5e9; color: #2e7d32; border-left-color: #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; border-left-color: #c62828; }
        .alert-warning { background: #fff3e0; color: #e65100; border-left-color: #e65100; }
        .alert i { font-size: 1.2rem; }

        /* ===== MODAL ===== */
        .category-modal-overlay {
            display: none;
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.5);
            z-index: 2000;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .category-modal-overlay.show { display: flex; }
        .category-modal-box {
            background: white;
            border-radius: var(--radius-lg);
            max-width: 600px;
            width: 100%;
            max-height: 90vh;
            overflow-y: auto;
            padding: 32px 36px;
            box-shadow: 0 25px 60px rgba(0,0,0,0.2);
            animation: modalIn 0.3s ease;
        }
        @keyframes modalIn {
            from { opacity: 0; transform: scale(0.95) translateY(20px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }
        .category-modal-box .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 2px solid #f0f2f5;
            padding-bottom: 12px;
            margin-bottom: 20px;
        }
        .category-modal-box .modal-header h3 {
            font-size: 1.3rem;
            font-weight: 700;
            color: #1a1a2e;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .category-modal-box .modal-header h3 i { color: #d32f2f; }
        .category-modal-box .modal-close {
            background: none;
            border: none;
            font-size: 1.5rem;
            color: #999;
            cursor: pointer;
            transition: var(--transition);
            padding: 4px 8px;
            border-radius: 8px;
        }
        .category-modal-box .modal-close:hover { background: #f0f0f0; color: #333; }
        .category-modal-box .form-actions { display: flex; gap: 12px; justify-content: flex-end; margin-top: 20px; padding-top: 16px; border-top: 1px solid #f0f2f5; flex-wrap: wrap; }

        .category-table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
        .category-table th { background: #f8f9fc; text-align: left; padding: 10px 12px; border-bottom: 2px solid #eef0f4; font-weight: 600; color: #444; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.5px; }
        .category-table td { padding: 10px 12px; border-bottom: 1px solid #f0f2f5; vertical-align: middle; }
        .category-table tr:hover td { background: #fafbfd; }
        .category-table .btn-sm-cat { padding: 2px 10px; border: none; border-radius: var(--radius-sm); font-weight: 600; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-size: 0.7rem; display: inline-flex; align-items: center; gap: 4px; }
        .category-table .btn-sm-cat.btn-edit-cat { background: #1976d2; color: white; }
        .category-table .btn-sm-cat.btn-edit-cat:hover { background: #0d47a1; }
        .category-table .btn-sm-cat.btn-delete-cat { background: var(--gradient-red); color: white; }
        .category-table .btn-sm-cat.btn-delete-cat:hover { background: #b71c1c; }
        .category-table .btn-sm-cat.btn-save-cat { background: #2e7d32; color: white; }
        .category-table .btn-sm-cat.btn-save-cat:hover { background: #1b5e20; }
        .category-table .btn-sm-cat.btn-cancel-cat { background: #6c757d; color: white; }
        .category-table .btn-sm-cat.btn-cancel-cat:hover { background: #5a6268; }

        @media (max-width: 992px) {
            .hamburger { display: flex !important; }
            .sidebar { transform: translateX(-100%); }
            .sidebar.open { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 20px; padding-top: 80px; }
            .topbar { padding: 14px 20px; flex-wrap: wrap; gap: 8px; }
            .topbar .page-title h2 { font-size: 1.2rem; }
            .topbar .user-info .user-name { font-size: 0.9rem; }
            .topbar .user-info .avatar { width: 36px; height: 36px; font-size: 0.9rem; }
            .card { padding: 20px 18px; border-radius: var(--radius-md); }
            .card-header h3 { font-size: 1rem; }
            .breadcrumb { font-size: 0.8rem; }
            .form-row { grid-template-columns: 1fr; gap: 12px; }
            .form-actions { flex-wrap: wrap; }
            .form-actions .btn { width: 100%; justify-content: center; }
            .upload-zone { padding: 20px; }
            .upload-zone i { font-size: 2rem; }
            table { font-size: 0.82rem; min-width: 600px; }
            table th, table td { padding: 8px 12px; }
            .delete-section .btn-danger { width: 100%; justify-content: center; }
            .category-modal-box { padding: 24px 20px; margin: 10px; }
        }
        @media (max-width: 768px) {
            .hamburger { width: 44px; height: 44px; font-size: 1.5rem; top: 12px; left: 12px; }
            .hamburger.open { left: 296px; }
            .main-content { padding: 16px; padding-top: 72px; }
            .topbar { padding: 12px 16px; border-radius: var(--radius-sm); }
            .topbar .page-title h2 { font-size: 1rem; }
            .topbar .page-title i { font-size: 1.2rem; }
            .topbar .user-info .user-name { font-size: 0.8rem; }
            .topbar .user-info .avatar { width: 32px; height: 32px; font-size: 0.8rem; }
            .card { padding: 16px 14px; border-radius: var(--radius-sm); margin-bottom: 16px; }
            .card-header { padding-bottom: 10px; margin-bottom: 12px; }
            .card-header h3 { font-size: 0.9rem; }
            .breadcrumb { font-size: 0.75rem; }
            .form-group { margin-bottom: 14px; }
            .form-group label { font-size: 0.85rem; }
            .form-group input, .form-group textarea, .form-group select { padding: 10px 14px; font-size: 0.9rem; }
            .form-group textarea { min-height: 100px; }
            .upload-zone { padding: 16px; }
            .upload-zone i { font-size: 1.8rem; }
            .upload-zone p { font-size: 0.85rem; }
            .file-item { padding: 6px 10px; font-size: 0.8rem; }
            .file-item-existing { flex-wrap: wrap; width: 100%; }
            .file-item-existing .file-thumb { width: 100%; height: auto; }
            table { font-size: 0.75rem; min-width: 500px; }
            table th, table td { padding: 6px 10px; }
            .btn-sm { padding: 4px 8px; font-size: 0.65rem; }
            .btn-add { padding: 5px 14px; font-size: 0.75rem; }
            .delete-section .btn-danger { width: 100%; justify-content: center; }
            .category-modal-box { padding: 16px 14px; }
            .category-header { flex-direction: column; align-items: stretch; gap: 8px; }
            .category-header .btn-category { justify-content: center; }
        }
        @media (max-width: 480px) {
            .hamburger { width: 40px; height: 40px; font-size: 1.3rem; top: 10px; left: 10px; }
            .hamburger.open { left: 296px; }
            .main-content { padding: 12px; padding-top: 64px; }
            .topbar { padding: 10px 12px; border-radius: var(--radius-sm); margin-bottom: 12px; }
            .topbar .page-title h2 { font-size: 0.9rem; }
            .topbar .page-title i { font-size: 1rem; }
            .topbar .user-info .user-name { font-size: 0.7rem; max-width: 80px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .topbar .user-info .avatar { width: 28px; height: 28px; font-size: 0.7rem; }
            .card { padding: 12px 10px; border-radius: var(--radius-sm); margin-bottom: 12px; }
            .card-header { padding-bottom: 8px; margin-bottom: 10px; }
            .card-header h3 { font-size: 0.85rem; }
            .breadcrumb { font-size: 0.7rem; }
            .form-group { margin-bottom: 12px; }
            .form-group label { font-size: 0.8rem; }
            .form-group input, .form-group textarea, .form-group select { padding: 8px 12px; font-size: 0.85rem; }
            .form-group textarea { min-height: 80px; }
            .upload-zone { padding: 12px; }
            .upload-zone i { font-size: 1.5rem; }
            .upload-zone p { font-size: 0.8rem; }
            .file-item { padding: 4px 8px; font-size: 0.75rem; gap: 6px; }
            .file-item .file-icon { font-size: 1rem; }
            .file-item .file-size { font-size: 0.65rem; }
            table { font-size: 0.7rem; min-width: 420px; }
            table th, table td { padding: 5px 8px; }
            .btn-sm { padding: 3px 6px; font-size: 0.6rem; }
            .btn-add { padding: 4px 12px; font-size: 0.7rem; }
            .btn { padding: 8px 20px; font-size: 0.85rem; }
            .alert { padding: 10px 14px; font-size: 0.8rem; }
            .category-modal-box { padding: 12px 10px; }
        }
        .sidebar::-webkit-scrollbar { width: 4px; }
        .sidebar::-webkit-scrollbar-track { background: transparent; }
        .sidebar::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.2); border-radius: 10px; }
    </style>
<link rel="stylesheet" href="<?php echo BASE_PATH; ?>/assets/css/admin-lte.css?v=1">
</head>
<body>
    <button class="hamburger" id="hamburgerBtn" aria-label="เปิดเมนู">
        <i class="fas fa-bars"></i>
    </button>
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <div class="admin-wrapper">
        <aside class="sidebar" id="sidebar">
            <div class="sidebar-brand">
                <div class="brand-icon"><i class="fas fa-heartbeat"></i></div>
                <div class="brand-text">
                    สสอ.เทพา
                    <small>ADMIN PANEL</small>
                </div>
            </div>
            <ul class="sidebar-menu">
                <li class="menu-label"><i class="fas fa-th-large"></i> หลัก</li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/main_admin.php" class="active"><i class="fas fa-tachometer-alt"></i> แดชบอร์ด</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/main.php" target="_blank" rel="noopener noreferrer"><i class="fas fa-home"></i> หน้าเว็บหลัก</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/main_admin.php#settings"><i class="fas fa-cog"></i> ตั้งค่าเว็บไซต์</a></li>
                
                <li class="menu-label"><i class="fas fa-content"></i> เนื้อหา</li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_news.php"><i class="fas fa-newspaper"></i> จัดการข่าว <span class="badge-menu"><?php echo $totalNews; ?></span></a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php"><i class="fas fa-calendar-alt"></i> จัดการกิจกรรม <span class="badge-menu"><?php echo $totalEvents; ?></span></a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php"><i class="fas fa-file-alt"></i> จัดการเอกสาร <span class="badge-menu"><?php echo $totalDocuments; ?></span></a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_link.php"><i class="fas fa-link"></i> จัดการลิงก์</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_ita.php"><i class="fas fa-clipboard-check"></i> จัดการระบบ ITA</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php" class="menu-red active"><i class="fas fa-monument"></i> จัดการภาพหน้าแรก</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_heroslide.php" class="menu-red"><i class="fas fa-sliders-h"></i> จัดการ Hero Slideshow</a></li>
                
                <!-- ===== เมนูจัดการภาพ (โทนสีแดง) ===== -->
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php" class="menu-red"><i class="fas fa-images"></i> จัดการภาพ <span class="badge-red"><i class="fas fa-image" style="font-size:0.55rem;margin-right:3px;"></i> <?php echo $totalImages; ?></span></a></li>
                
                <li class="menu-label"><i class="fas fa-users"></i> ระบบ</li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_user.php"><i class="fas fa-users-cog"></i> จัดการผู้ใช้</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_user_setup.php"><i class="fas fa-sliders-h"></i> ตั้งค่าระบบผู้ใช้</a></li>
                <li><a href="#"><i class="fas fa-chart-bar"></i> รายงาน</a></li>
            </ul>
            <div class="sidebar-footer">
                <a href="<?php echo BASE_PATH; ?>/logout.php"><i class="fas fa-sign-out-alt"></i> ออกจากระบบ</a>
            </div>
        </aside>

        <main class="main-content">
            <div class="topbar">
                <div class="page-title"><button type="button" class="lte-push" id="ltePushBtn" aria-label="ยุบ/ขยายเมนู" title="ยุบ/ขยายเมนู"><i class="fas fa-bars"></i></button>
                    <i class="fas <?php echo ($action === 'add') ? 'fa-plus-circle' : (($action === 'edit') ? 'fa-edit' : (($action === 'view') ? 'fa-eye' : 'fa-monument')); ?>"></i>
                    <h2>
                        <?php
                        if ($action === 'add') echo 'เพิ่มภาพหน้าแรก';
                        elseif ($action === 'edit') echo 'แก้ไขภาพหน้าแรก';
                        elseif ($action === 'view') echo 'ดูรายละเอียดภาพหน้าแรก';
                        else echo 'จัดการภาพหน้าแรก';
                        ?>
                    </h2>
                </div>
                <div class="user-info">
                    <span class="user-name">สวัสดี, <?php echo htmlspecialchars($currentUserName, ENT_QUOTES, 'UTF-8'); ?></span>
                    <div class="avatar" id="avatarBtn"><?php echo htmlspecialchars($currentUserInitial, ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
            </div>

            <div class="breadcrumb">
                <a href="<?php echo BASE_PATH; ?>/index.php"><i class="fas fa-home"></i> หน้าแรก</a>
                <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                <a href="<?php echo BASE_PATH; ?>/page/admin/main_admin.php">ผู้ดูแลระบบ</a>
                <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                <?php if ($action === 'add'): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php">จัดการภาพหน้าแรก</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>เพิ่มข้อมูล</span>
                <?php elseif ($action === 'edit'): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php">จัดการภาพหน้าแรก</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>แก้ไขข้อมูล</span>
                <?php elseif ($action === 'view'): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php">จัดการภาพหน้าแรก</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>ดูรายละเอียด</span>
                <?php else: ?>
                    <span>จัดการภาพหน้าแรก</span>
                <?php endif; ?>
            </div>

            <?php if (!empty($message)): ?>
                <div class="alert alert-<?php echo $message_type === 'success' ? 'success' : ($message_type === 'warning' ? 'warning' : 'error'); ?>">
                    <i class="fas fa-<?php echo $message_type === 'success' ? 'check-circle' : ($message_type === 'warning' ? 'exclamation-triangle' : 'exclamation-circle'); ?>"></i>
                    <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>
            <?php if ($action === 'view' && $introData): ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-info-circle"></i> รายละเอียดภาพหน้าแรก</h3>
                        <div style="display:flex; gap:8px; flex-wrap:wrap;">
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php?action=edit&id=<?php echo (int)$introData['id']; ?>" class="btn btn-secondary" style="padding:8px 18px; font-size:0.85rem;"><i class="fas fa-edit"></i> แก้ไข</a>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php" class="btn btn-secondary" style="padding:8px 18px; font-size:0.85rem;"><i class="fas fa-arrow-left"></i> กลับรายการ</a>
                        </div>
                    </div>

                    <div style="margin-bottom:22px;">
                        <img src="<?php echo htmlspecialchars(resolveIntroImage($introData['image_path'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                             alt="<?php echo htmlspecialchars($introData['title'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                             style="width:100%; max-height:340px; object-fit:cover; border-radius:var(--radius-md); border:1px solid #eef0f4; background:#fafbfd;">
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>หัวข้อหลัก</label>
                            <div style="font-weight:600; font-size:1.05rem;"><?php echo htmlspecialchars($introData['title'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                        <div class="form-group">
                            <label>ข้อความย่อ</label>
                            <div><?php echo htmlspecialchars($introData['subtitle'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>สถานะ</label>
                            <div>
                                <span class="status-badge <?php echo ($introData['status'] ?? 'active') === 'active' ? 'status-published' : 'status-draft'; ?>">
                                    <?php echo ($introData['status'] ?? 'active') === 'active' ? 'แสดงผล' : 'ซ่อน'; ?>
                                </span>
                            </div>
                        </div>
                        <div class="form-group">
                            <label>ลำดับการแสดง</label>
                            <div><?php echo (int)($introData['sort_order'] ?? 0); ?></div>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>ปุ่มแรก</label>
                            <div>
                                <strong><?php echo htmlspecialchars($introData['button_primary_text'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></strong>
                                <p class="help-text"><i class="fas fa-link"></i> <?php echo htmlspecialchars($introData['button_primary_url'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></p>
                            </div>
                        </div>
                        <div class="form-group">
                            <label>ปุ่มที่สอง</label>
                            <div>
                                <strong><?php echo htmlspecialchars($introData['button_secondary_text'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></strong>
                                <p class="help-text"><i class="fas fa-link"></i> <?php echo htmlspecialchars($introData['button_secondary_url'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></p>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>หมายเหตุ</label>
                        <div><?php echo nl2br(htmlspecialchars($introData['notes'] ?? '-', ENT_QUOTES, 'UTF-8')); ?></div>
                    </div>

                    <div class="form-group" style="margin-bottom:0;">
                        <label>ข้อมูลระบบ</label>
                        <p class="help-text">
                            <i class="fas fa-clock"></i> สร้างเมื่อ: <?php echo !empty($introData['created_at']) ? date('d/m/Y H:i', strtotime($introData['created_at'])) : '-'; ?>
                            &nbsp;|&nbsp;
                            <i class="fas fa-sync"></i> แก้ไขล่าสุด: <?php echo !empty($introData['updated_at']) ? date('d/m/Y H:i', strtotime($introData['updated_at'])) : '-'; ?>
                            &nbsp;|&nbsp;
                            <i class="fas fa-image"></i> ไฟล์ภาพ: <?php echo htmlspecialchars($introData['image_name'] ?? basename((string)($introData['image_path'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>
                        </p>
                    </div>
                </div>
            <?php elseif ($action === 'add' || $action === 'edit'): ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-edit"></i> <?php echo $action === 'edit' ? 'แก้ไขข้อมูลภาพหน้าแรก' : 'เพิ่มข้อมูลภาพหน้าแรก'; ?></h3>
                        <a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php" class="btn btn-secondary" style="padding:8px 18px; font-size:0.85rem;"><i class="fas fa-list"></i> กลับรายการ</a>
                    </div>

                    <form method="POST" action="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="<?php echo $action === 'edit' ? 'edit' : 'add'; ?>">
                        <?php if ($action === 'edit' && $introData): ?>
                            <input type="hidden" name="id" value="<?php echo (int)$introData['id']; ?>">
                        <?php endif; ?>
                        <input type="hidden" name="image_path" value="<?php echo htmlspecialchars($formIntro['image_path'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">

                        <div class="form-row">
                            <div class="form-group">
                                <label for="title">หัวข้อหลัก <span class="required">*</span></label>
                                <input type="text" id="title" name="title" required value="<?php echo htmlspecialchars($formIntro['title'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น สำนักงานสาธารณสุขอำเภอเทพา">
                            </div>
                            <div class="form-group">
                                <label for="subtitle">ข้อความย่อ</label>
                                <input type="text" id="subtitle" name="subtitle" value="<?php echo htmlspecialchars($formIntro['subtitle'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น อำเภอเทพา จังหวัดสงขลา">
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="introImage">ภาพหน้าแรก</label>
                            <input type="file" id="introImage" name="image" accept="image/jpeg,image/png,image/gif,image/webp" style="padding:10px 14px; background:white;">
                            <p class="help-text">รองรับไฟล์ jpg, jpeg, png, gif, webp ขนาดไม่เกิน 10 MB (ถ้าไม่เลือกไฟล์ใหม่ ระบบจะใช้ภาพเดิม)</p>
                            <div style="margin-top:12px;">
                                <img id="imagePreview" src="<?php echo htmlspecialchars(resolveIntroImage($formIntro['image_path'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                     alt="ตัวอย่างภาพ"
                                     style="width:100%; max-height:300px; object-fit:cover; border-radius:var(--radius-md); border:1px solid #eef0f4; background:#fafbfd;">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="button_primary_text">ปุ่มแรก - ข้อความ</label>
                                <input type="text" id="button_primary_text" name="button_primary_text" value="<?php echo htmlspecialchars($formIntro['button_primary_text'], ENT_QUOTES, 'UTF-8'); ?>">
                            </div>
                            <div class="form-group">
                                <label for="button_primary_url">ปุ่มแรก - ลิงก์</label>
                                <input type="text" id="button_primary_url" name="button_primary_url" value="<?php echo htmlspecialchars($formIntro['button_primary_url'], ENT_QUOTES, 'UTF-8'); ?>">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="button_secondary_text">ปุ่มที่สอง - ข้อความ</label>
                                <input type="text" id="button_secondary_text" name="button_secondary_text" value="<?php echo htmlspecialchars($formIntro['button_secondary_text'], ENT_QUOTES, 'UTF-8'); ?>">
                            </div>
                            <div class="form-group">
                                <label for="button_secondary_url">ปุ่มที่สอง - ลิงก์</label>
                                <input type="text" id="button_secondary_url" name="button_secondary_url" value="<?php echo htmlspecialchars($formIntro['button_secondary_url'], ENT_QUOTES, 'UTF-8'); ?>">
                            </div>
                        </div>
                    <div class="form-row">
                            <div class="form-group">
                                <label for="status">สถานะ</label>
                                <select id="status" name="status">
                                    <option value="active" <?php echo ($formIntro['status'] ?? 'active') === 'active' ? 'selected' : ''; ?>>แสดงผล</option>
                                    <option value="inactive" <?php echo ($formIntro['status'] ?? 'active') === 'inactive' ? 'selected' : ''; ?>>ซ่อน</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="sort_order">ลำดับการแสดง</label>
                                <input type="number" id="sort_order" name="sort_order" value="<?php echo (int)($formIntro['sort_order'] ?? 0); ?>">
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="notes">หมายเหตุ</label>
                            <textarea id="notes" name="notes" placeholder="ใส่หมายเหตุหรือคำอธิบายเพิ่มเติม"><?php echo htmlspecialchars($formIntro['notes'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>

                        <div class="form-actions">
                            <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> <?php echo $action === 'edit' ? 'บันทึกการแก้ไข' : 'บันทึกข้อมูล'; ?></button>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php" class="btn btn-secondary"><i class="fas fa-times"></i> ยกเลิก</a>
                        </div>
                    </form>
                </div>
            <?php else: ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-list"></i> รายการข้อมูลภาพหน้าแรก</h3>
                        <a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php?action=add" class="btn-add"><i class="fas fa-plus"></i> เพิ่มข้อมูล</a>
                    </div>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th style="width:150px;">ภาพ</th>
                                    <th>หัวข้อ</th>
                                    <th>ลำดับ</th>
                                    <th>สถานะ</th>
                                    <th>ปุ่ม</th>
                                    <th style="width:220px; min-width:200px;">จัดการ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($introRows)): ?>
                                    <?php foreach ($introRows as $row): ?>
                                        <tr>
                                            <td>
                                                <img src="<?php echo htmlspecialchars(resolveIntroImage($row['image_path'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                                     alt="<?php echo htmlspecialchars($row['title'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                                     style="width:120px; height:70px; object-fit:cover; border-radius:var(--radius-sm); border:1px solid #eef0f4; background:#fafbfd;">
                                            </td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($row['title'] ?? '', ENT_QUOTES, 'UTF-8'); ?></strong>
                                                <?php if (!empty($row['subtitle'])): ?>
                                                    <div class="help-text"><?php echo htmlspecialchars($row['subtitle'], ENT_QUOTES, 'UTF-8'); ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo (int)($row['sort_order'] ?? 0); ?></td>
                                            <td>
                                                <span class="status-badge <?php echo ($row['status'] ?? 'active') === 'active' ? 'status-published' : 'status-draft'; ?>">
                                                    <?php echo ($row['status'] ?? 'active') === 'active' ? 'แสดงผล' : 'ซ่อน'; ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="help-text" style="margin-top:0;"><i class="fas fa-hand-pointer"></i> <?php echo htmlspecialchars($row['button_primary_text'] ?? 'เข้าสู่เว็บไซต์ สสอ.เทพา', ENT_QUOTES, 'UTF-8'); ?></div>
                                                <div class="help-text" style="margin-top:0;"><i class="fas fa-hand-pointer"></i> <?php echo htmlspecialchars($row['button_secondary_text'] ?? 'ถวายพระพร', ENT_QUOTES, 'UTF-8'); ?></div>
                                            </td>
                                            <td>
                                                <a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php?action=view&id=<?php echo (int)$row['id']; ?>" class="btn-sm btn-view"><i class="fas fa-eye"></i> ดู</a>
                                                <a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php?action=edit&id=<?php echo (int)$row['id']; ?>" class="btn-sm btn-edit"><i class="fas fa-edit"></i> แก้ไข</a>
                                                <a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php?action=delete&id=<?php echo (int)$row['id']; ?>" class="btn-sm btn-delete js-del-intro" data-title="<?php echo htmlspecialchars($row['title'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"><i class="fas fa-trash"></i> ลบ</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="6" style="text-align:center; padding:30px; color:#999;">ยังไม่มีข้อมูลภาพหน้าแรก</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </main>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // ===== SIDEBAR TOGGLE =====
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            const hamburgerBtn = document.getElementById('hamburgerBtn');
            const avatarBtn = document.getElementById('avatarBtn');
            let isSidebarOpen = false;

            function toggleSidebar() {
                isSidebarOpen = !isSidebarOpen;
                sidebar.classList.toggle('open', isSidebarOpen);
                overlay.classList.toggle('show', isSidebarOpen);
                hamburgerBtn.classList.toggle('open', isSidebarOpen);
                const icon = hamburgerBtn.querySelector('i');
                icon.className = isSidebarOpen ? 'fas fa-times' : 'fas fa-bars';
            }

            hamburgerBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                toggleSidebar();
            });

            if (avatarBtn && window.innerWidth <= 992) {
                avatarBtn.addEventListener('click', function(e) {
                    e.stopPropagation();
                    if (!isSidebarOpen) toggleSidebar();
                });
            }

            overlay.addEventListener('click', function() {
                if (isSidebarOpen) toggleSidebar();
            });

            document.querySelectorAll('.sidebar-menu a, .sidebar-footer a').forEach(function(link) {
                link.addEventListener('click', function() {
                    if (window.innerWidth <= 992 && isSidebarOpen) toggleSidebar();
                });
            });

            let resizeTimeout;
            window.addEventListener('resize', function() {
                clearTimeout(resizeTimeout);
                resizeTimeout = setTimeout(function() {
                    if (window.innerWidth > 992 && isSidebarOpen) toggleSidebar();
                }, 300);
            });

            document.addEventListener('click', function(e) {
                if (window.innerWidth <= 992 && isSidebarOpen) {
                    if (!sidebar.contains(e.target) && !hamburgerBtn.contains(e.target)) {
                        toggleSidebar();
                    }
                }
            });

// ============================================================
            // IMAGE PREVIEW (แสดงตัวอย่างภาพก่อนบันทึก)
            // ============================================================
            const introImageInput = document.getElementById('introImage');
            const imagePreview = document.getElementById('imagePreview');
            if (introImageInput && imagePreview) {
                introImageInput.addEventListener('change', function() {
                    const file = this.files && this.files[0];
                    if (!file) return;
                    if (!file.type.match(/^image\//)) {
                        Swal.fire({
                            icon: 'error',
                            title: 'ไฟล์ไม่ถูกต้อง',
                            text: 'กรุณาเลือกไฟล์รูปภาพเท่านั้น',
                            confirmButtonColor: '#d32f2f',
                            confirmButtonText: 'ตกลง'
                        });
                        this.value = '';
                        return;
                    }
                    imagePreview.src = URL.createObjectURL(file);
                });
            }

            // ============================================================
            // SweetAlert2: ยืนยันการลบข้อมูลภาพหน้าแรก
            // ============================================================
            document.querySelectorAll('.js-del-intro').forEach(function(link) {
                link.addEventListener('click', function(e) {
                    e.preventDefault();
                    const href = this.getAttribute('href');
                    const title = this.getAttribute('data-title') || '';
                    Swal.fire({
                        title: 'คุณแน่ใจหรือไม่?',
                        html: 'คุณกำลังจะลบ <strong>"' + title + '"</strong><br>การดำเนินการนี้ไม่สามารถกู้คืนได้!',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonColor: '#c62828',
                        cancelButtonColor: '#6c757d',
                        confirmButtonText: 'ใช่, ลบเลย!',
                        cancelButtonText: 'ยกเลิก',
                        reverseButtons: true,
                        customClass: {
                            confirmButton: 'btn btn-danger',
                            cancelButton: 'btn btn-secondary'
                        }
                    }).then((result) => {
                        if (result.isConfirmed) {
                            window.location.href = href;
                        }
                    });
                });
            });
        });
    </script>
<script>/* ADMIN_BUSY_STATE_V1 */
(function(){
  var forms = document.querySelectorAll('form[method="POST" i], form[method="post" i]');
  if (!forms || !forms.length) return;
  forms.forEach(function(f){
    f.addEventListener('submit', function(){
      var btn = f.querySelector('button[type="submit"], input[type="submit"], button:not([type])');
      if (btn && !btn.disabled) {
        btn.disabled = true;
        btn.dataset.orig = btn.innerHTML !== undefined ? btn.innerHTML : (btn.value || '');
        if (btn.tagName === 'INPUT') { btn.value = 'เธเธณเธฅเธฑเธเธ”เธณเน€เธเธดเธเธเธฒเธฃโ€ฆ'; }
        else { btn.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> เธเธณเธฅเธฑเธเธ”เธณเน€เธเธดเธเธเธฒเธฃโ€ฆ'; }
      }
    });
  });
})();
</script><script src="<?php echo BASE_PATH; ?>/assets/js/admin-lte.js?v=1" defer></script>
</body>
</html>
