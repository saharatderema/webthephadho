<?php
session_start();

// ตรวจสอบการล็อกอินและสิทธิ์ admin
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: ../../login.php?return=' . urlencode($_SERVER['REQUEST_URI']));
    exit;
}
$allowed_roles = ['admin', 'administrator'];
if (!isset($_SESSION['user_role']) || !in_array($_SESSION['user_role'], $allowed_roles)) {
    header('Location: ../index.php');
    exit;
}

// โหลด Config และเชื่อมต่อฐานข้อมูล
require_once '../../config/config.php';
require_once '../../config/db.php';
$pdo = getDBConnection();

// กำหนดค่าคงที่สำหรับอัปโหลด
define('UPLOAD_DIR', 'uploads/images/');
$upload_path = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . UPLOAD_DIR;
if (!is_dir($upload_path)) {
    mkdir($upload_path, 0755, true);
}

// ตัวแปรข้อความ
$message = '';
$message_type = '';

// ============================================================
// สร้างตารางเก็บภาพ (ถ้ายังไม่มี)
// ============================================================
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS web_images (
            id INT PRIMARY KEY AUTO_INCREMENT,
            title VARCHAR(255) NOT NULL,
            description TEXT,
            image_path VARCHAR(500) NOT NULL,
            image_name VARCHAR(255) NOT NULL,
            file_size BIGINT DEFAULT 0,
            link_url VARCHAR(500) DEFAULT NULL,
            alt_text VARCHAR(255),
            status ENUM('active','inactive') DEFAULT 'active',
            sort_order INT DEFAULT 0,
            created_by VARCHAR(100),
            created_at DATETIME,
            updated_at DATETIME
        )
    ");
} catch (PDOException $e) {
    // ตารางอาจมีอยู่แล้ว
}

// ============================================================
// ฟังก์ชันอัปโหลดภาพ
// ============================================================
function uploadImage($file) {
    global $upload_path;
    $allowed_ext = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];
    $max_size = 10 * 1024 * 1024;
    $errors = [];

    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'errors' => ['เกิดข้อผิดพลาดในการอัปโหลด']];
    }

    $original_name = basename($file['name']);
    $file_size = $file['size'];
    $file_tmp = $file['tmp_name'];
    $ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));

    if ($file_size > $max_size) {
        return ['success' => false, 'errors' => ['ไฟล์มีขนาดเกิน 10MB']];
    }
    if (!in_array($ext, $allowed_ext)) {
        return ['success' => false, 'errors' => ['รองรับเฉพาะไฟล์ JPG, PNG, GIF, WEBP, SVG']];
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file_tmp);
    finfo_close($finfo);
    $allowed_mime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/svg+xml'];
    if (!in_array($mime, $allowed_mime)) {
        return ['success' => false, 'errors' => ['ไฟล์ไม่ใช่ภาพที่รองรับ']];
    }

    $new_filename = uniqid() . '.' . $ext;
    $target_file = $upload_path . $new_filename;
    
    if (!move_uploaded_file($file_tmp, $target_file)) {
        return ['success' => false, 'errors' => ['ไม่สามารถย้ายไฟล์']];
    }

    $file_path = UPLOAD_DIR . $new_filename;
    return [
        'success' => true,
        'file_path' => $file_path,
        'file_name' => $new_filename,
        'original_name' => $original_name,
        'file_size' => $file_size,
        'mime_type' => $mime
    ];
}

// ============================================================
// ฟังก์ชันตรวจสอบ URL
// ============================================================
function isValidUrl($url) {
    return filter_var($url, FILTER_VALIDATE_URL) !== false;
}

// ============================================================
// CRUD ภาพ
// ============================================================
$action = isset($_GET['action']) ? $_GET['action'] : 'list';
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

// ดูรายละเอียดภาพ
if ($action === 'view' && $id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM web_images WHERE id = ?");
        $stmt->execute([$id]);
        $view_data = $stmt->fetch();
        if (!$view_data) {
            header('Location: ' . BASE_PATH . '/page/admin/admin_pic.php?msg=' . urlencode('ไม่พบภาพที่ต้องการดู') . '&type=error');
            exit;
        }
    } catch (PDOException $e) {
        header('Location: ' . BASE_PATH . '/page/admin/admin_pic.php?msg=' . urlencode('เกิดข้อผิดพลาด') . '&type=error');
        exit;
    }
}

// ลบภาพ
if ($action === 'delete' && $id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT image_path FROM web_images WHERE id = ?");
        $stmt->execute([$id]);
        $img = $stmt->fetch();
        if ($img && !empty($img['image_path']) && !filter_var($img['image_path'], FILTER_VALIDATE_URL) && file_exists($_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $img['image_path'])) {
            unlink($_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $img['image_path']);
        }
        $stmt = $pdo->prepare("DELETE FROM web_images WHERE id = ?");
        $stmt->execute([$id]);
        $message = 'ลบภาพเรียบร้อยแล้ว';
        $message_type = 'success';
    } catch (PDOException $e) {
        $message = 'เกิดข้อผิดพลาด: ' . $e->getMessage();
        $message_type = 'error';
    }
    header('Location: ' . BASE_PATH . '/page/admin/admin_pic.php?msg=' . urlencode($message) . '&type=' . $message_type);
    exit;
}

// เพิ่มภาพ
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add') {
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $alt_text = trim($_POST['alt_text'] ?? '');
    $link_url = trim($_POST['link_url'] ?? '');
    $status = $_POST['status'] ?? 'active';
    $sort_order = isset($_POST['sort_order']) ? intval($_POST['sort_order']) : 0;
    $created_by = $_SESSION['user_name'] ?? 'admin';

    $errors = [];
    if (empty($title)) $errors[] = 'กรุณากรอกชื่อภาพ';
    
    $has_file = !empty($_FILES['image']['name']);
    $has_link = !empty($link_url) && isValidUrl($link_url);
    
    if (!$has_file && !$has_link) {
        $errors[] = 'กรุณาเลือกไฟล์ภาพ หรือกรอก URL ภาพภายนอก';
    }
    if ($has_link && !isValidUrl($link_url)) {
        $errors[] = 'กรุณากรอก URL ให้ถูกต้อง (เช่น https://example.com/image.jpg)';
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();
            
            $image_path = '';
            $image_name = '';
            $file_size = 0;
            
            if ($has_file) {
                $upload_result = uploadImage($_FILES['image']);
                if (!$upload_result['success']) {
                    $pdo->rollBack();
                    $message = 'เกิดข้อผิดพลาด: ' . implode(', ', $upload_result['errors']);
                    $message_type = 'error';
                    header('Location: ' . BASE_PATH . '/page/admin/admin_pic.php?msg=' . urlencode($message) . '&type=' . $message_type);
                    exit;
                }
                $image_path = $upload_result['file_path'];
                $image_name = $upload_result['original_name'];
                $file_size = $upload_result['file_size'];
            } else if ($has_link) {
                $image_path = $link_url;
                $image_name = basename($link_url);
                $file_size = 0;
            }
            
            $stmt = $pdo->prepare("
                INSERT INTO web_images (title, description, image_path, image_name, file_size, link_url, alt_text, status, sort_order, created_by, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
            ");
            $stmt->execute([
                $title,
                $description,
                $image_path,
                $image_name,
                $file_size,
                $link_url,
                $alt_text,
                $status,
                $sort_order,
                $created_by
            ]);
            
            $pdo->commit();
            $message = 'เพิ่มภาพสำเร็จ';
            $message_type = 'success';
        } catch (PDOException $e) {
            $pdo->rollBack();
            $message = 'เกิดข้อผิดพลาด: ' . $e->getMessage();
            $message_type = 'error';
        }
    } else {
        $message = implode('<br>', $errors);
        $message_type = 'error';
    }
    header('Location: ' . BASE_PATH . '/page/admin/admin_pic.php?msg=' . urlencode($message) . '&type=' . $message_type);
    exit;
}

// แก้ไขภาพ
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'edit' && $id > 0) {
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $alt_text = trim($_POST['alt_text'] ?? '');
    $link_url = trim($_POST['link_url'] ?? '');
    $status = $_POST['status'] ?? 'active';
    $sort_order = isset($_POST['sort_order']) ? intval($_POST['sort_order']) : 0;

    $errors = [];
    if (empty($title)) $errors[] = 'กรุณากรอกชื่อภาพ';
    
    $has_file = !empty($_FILES['image']['name']);
    $has_link = !empty($link_url) && isValidUrl($link_url);
    
    if ($has_link && !isValidUrl($link_url)) {
        $errors[] = 'กรุณากรอก URL ให้ถูกต้อง (เช่น https://example.com/image.jpg)';
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();
            
            $stmt = $pdo->prepare("SELECT image_path, image_name, file_size FROM web_images WHERE id = ?");
            $stmt->execute([$id]);
            $old_img = $stmt->fetch();
            
            $image_path = $old_img['image_path'] ?? '';
            $image_name = $old_img['image_name'] ?? '';
            $file_size = $old_img['file_size'] ?? 0;
            
            if ($has_file) {
                $upload_result = uploadImage($_FILES['image']);
                if (!$upload_result['success']) {
                    $pdo->rollBack();
                    $message = 'เกิดข้อผิดพลาด: ' . implode(', ', $upload_result['errors']);
                    $message_type = 'error';
                    header('Location: ' . BASE_PATH . '/page/admin/admin_pic.php?action=edit&id=' . $id . '&msg=' . urlencode($message) . '&type=' . $message_type);
                    exit;
                }
                if (!empty($old_img['image_path']) && !filter_var($old_img['image_path'], FILTER_VALIDATE_URL) && file_exists($_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $old_img['image_path'])) {
                    unlink($_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $old_img['image_path']);
                }
                $image_path = $upload_result['file_path'];
                $image_name = $upload_result['original_name'];
                $file_size = $upload_result['file_size'];
            } else if ($has_link) {
                if (!empty($old_img['image_path']) && !filter_var($old_img['image_path'], FILTER_VALIDATE_URL) && file_exists($_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $old_img['image_path'])) {
                    unlink($_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $old_img['image_path']);
                }
                $image_path = $link_url;
                $image_name = basename($link_url);
                $file_size = 0;
            }
            
            $stmt = $pdo->prepare("
                UPDATE web_images 
                SET title = ?, description = ?, image_path = ?, image_name = ?, file_size = ?,
                    link_url = ?, alt_text = ?, status = ?, sort_order = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$title, $description, $image_path, $image_name, $file_size, $link_url, $alt_text, $status, $sort_order, $id]);
            
            $pdo->commit();
            $message = 'แก้ไขภาพสำเร็จ';
            $message_type = 'success';
        } catch (PDOException $e) {
            $pdo->rollBack();
            $message = 'เกิดข้อผิดพลาด: ' . $e->getMessage();
            $message_type = 'error';
        }
    } else {
        $message = implode('<br>', $errors);
        $message_type = 'error';
    }
    header('Location: ' . BASE_PATH . '/page/admin/admin_pic.php?msg=' . urlencode($message) . '&type=' . $message_type);
    exit;
}

// ============================================================
// ดึงข้อมูลภาพทั้งหมด
// ============================================================
$images = [];
try {
    $stmt = $pdo->query("
        SELECT * FROM web_images 
        ORDER BY sort_order ASC, created_at DESC
    ");
    $images = $stmt->fetchAll();
} catch (PDOException $e) {
    $images = [];
}

// ============================================================
// ดึงข้อมูลภาพสำหรับแก้ไข
// ============================================================
$edit_data = null;
if ($action === 'edit' && $id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM web_images WHERE id = ?");
        $stmt->execute([$id]);
        $edit_data = $stmt->fetch();
        if (!$edit_data) {
            header('Location: ' . BASE_PATH . '/page/admin/admin_pic.php?msg=' . urlencode('ไม่พบภาพที่ต้องการแก้ไข') . '&type=error');
            exit;
        }
    } catch (PDOException $e) {
        header('Location: ' . BASE_PATH . '/page/admin/admin_pic.php?msg=' . urlencode('เกิดข้อผิดพลาด') . '&type=error');
        exit;
    }
}

// ============================================================
// ข้อมูลสำหรับ View Modal (แสดงเป็น JSON)
// ============================================================
$view_data_json = null;
if ($action === 'view' && $id > 0 && isset($view_data)) {
    $view_data_json = $view_data;
}

// ============================================================
// ดึงข้อมูลสถิติ
// ============================================================
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM web_images");
    $totalImages = $stmt->fetchColumn();
    $stmt = $pdo->query("SELECT COUNT(*) FROM web_images WHERE status = 'active'");
    $activeImages = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalImages = 0;
    $activeImages = 0;
}

// ดึงข้อมูลสถิติเพิ่มเติม (สำหรับ badge ในเมนู)
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM news");
    $totalNews = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalNews = 0;
}
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM events");
    $totalEvents = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalEvents = 0;
}
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM documents");
    $totalDocuments = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalDocuments = 0;
}
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM users");
    $totalUsers = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalUsers = 0;
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>จัดการภาพ - สำนักงานสาธารณสุขอำเภอเทพา</title>
    <base href="<?php echo BASE_HREF; ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" defer></script>
    <style>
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
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.5);
            z-index: 999;
        }
        .sidebar-overlay.show { display: block; }

        .admin-wrapper { display:flex; min-height:100vh; }
        .sidebar { width: 280px; background: linear-gradient(180deg, #4a0404 0%, #8b0000 100%); color: rgba(255,255,255,0.85); padding: 0 0 20px 0; position: fixed; top:0; left:0; bottom:0; overflow-y:auto; transition: var(--transition); z-index:1000; box-shadow: 4px 0 30px rgba(0,0,0,0.15); }
        .sidebar-brand { padding: 28px 24px 24px; border-bottom: 1px solid rgba(255,255,255,0.06); display: flex; align-items: center; gap: 16px; }
        .sidebar-brand .brand-icon { width: 52px; height: 52px; background: var(--gradient-primary); border-radius: var(--radius-md); display: flex; align-items: center; justify-content: center; font-size: 1.8rem; color: white; box-shadow: 0 4px 20px rgba(127,0,0,0.4); }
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
        .topbar .user-info .avatar { width: 42px; height: 42px; border-radius: 50%; background: var(--gradient-primary); color: white; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 1.1rem; box-shadow: 0 4px 15px rgba(127,0,0,0.3); cursor: pointer; flex-shrink: 0; }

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
        .btn-primary { background: var(--gradient-primary); color: white; box-shadow: 0 4px 20px rgba(127,0,0,0.25); }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 8px 35px rgba(127,0,0,0.35); }
        .btn-secondary { background: #eef0f4; color: #444; }
        .btn-secondary:hover { background: #e2e5ea; }
        .btn-danger { background: #c62828; color: white; box-shadow: 0 4px 20px rgba(198,40,40,0.25); }
        .btn-danger:hover { background: #b71c1c; transform: translateY(-2px); box-shadow: 0 8px 35px rgba(198,40,40,0.35); }

        .btn-add { background: var(--gradient-primary); color: white; padding: 8px 22px; border-radius: 30px; font-size: 0.85rem; border: none; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 4px 15px rgba(127,0,0,0.25); white-space: nowrap; }
        .btn-add:hover { transform: translateY(-2px); box-shadow: 0 8px 30px rgba(127,0,0,0.35); }

        .btn-sm { padding: 6px 14px; border: none; border-radius: var(--radius-sm); font-weight: 600; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; }
        .btn-view { background: #6c757d; color: white; }
        .btn-view:hover { background: #5a6268; transform: translateY(-2px); }
        .btn-edit { background: #1976d2; color: white; }
        .btn-edit:hover { background: #0d47a1; transform: translateY(-2px); }
        .btn-delete { background: #c62828; color: white; }
        .btn-delete:hover { background: #b71c1c; transform: translateY(-2px); }

        .table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 0 -10px; padding: 0 10px; }
        table { width: 100%; border-collapse: collapse; font-size: 0.9rem; min-width: 750px; }
        table th { background: #f8f9fc; text-align: left; padding: 12px 16px; border-bottom: 2px solid #eef0f4; font-weight: 600; color: #444; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.5px; }
        table td { padding: 12px 16px; border-bottom: 1px solid #f0f2f5; vertical-align: middle; }
        table tr:hover td { background: #fafbfd; }

        .status-badge { display: inline-block; padding: 3px 14px; border-radius: 30px; font-size: 0.75rem; font-weight: 600; white-space: nowrap; }
        .status-active { background: #e8f5e9; color: #2e7d32; }
        .status-inactive { background: #ffebee; color: #c62828; }

        .form-group { margin-bottom: 22px; }
        .form-group label { display: block; font-weight: 600; margin-bottom: 6px; color: #333; font-size: 0.9rem; }
        .form-group label .required { color: #c62828; }
        .form-group input, .form-group textarea, .form-group select {
            width: 100%; padding: 12px 16px; border: 2px solid #eef0f4; border-radius: var(--radius-sm); font-family: 'Kanit', sans-serif; font-size: 0.95rem; transition: var(--transition); background: #fafbfd; color: #1a1a2e;
        }
        .form-group input:focus, .form-group textarea:focus, .form-group select:focus {
            border-color: #d32f2f; outline: none; box-shadow: 0 0 0 4px rgba(26,122,90,0.10); background: white;
        }
        .form-group textarea { resize: vertical; min-height: 80px; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        .form-actions { display: flex; gap: 12px; margin-top: 6px; flex-wrap: wrap; }

        .upload-zone { border: 2px dashed #d32f2f; padding: 40px; text-align: center; border-radius: var(--radius-sm); background: #f0f7f4; transition: var(--transition); cursor: pointer; }
        .upload-zone:hover { background: #e8f5f0; border-color: #0a4c3a; }
        .upload-zone i { font-size: 4rem; color: #d32f2f; margin-bottom: 10px; display: block; }
        .upload-zone p { color: #666; font-weight: 400; }

        .image-preview { margin-top: 15px; position: relative; display: inline-block; }
        .image-preview img { max-width: 200px; max-height: 150px; border-radius: var(--radius-sm); border: 2px solid #eef0f4; object-fit: cover; }
        .image-preview .remove-img { position: absolute; top: -8px; right: -8px; background: #c62828; color: white; border: none; border-radius: 50%; width: 28px; height: 28px; font-size: 0.8rem; cursor: pointer; transition: var(--transition); display: flex; align-items: center; justify-content: center; }
        .image-preview .remove-img:hover { transform: scale(1.1); }

        .thumbnail-img { width: 60px; height: 60px; object-fit: cover; border-radius: 6px; border: 1px solid #ddd; }
        .link-icon { color: #1976d2; margin-left: 4px; }
        .link-detail-section { margin-top: 25px; padding-top: 20px; border-top: 2px solid #f0f2f5; }
        .cover-image { max-width: 100%; height: auto; display: block; margin: 0 auto; max-height: 300px; object-fit: contain; border-radius: var(--radius-sm); }
        .cover-placeholder { text-align: center; padding: 60px 20px; color: #aaa; background: #f8f9fc; border-radius: var(--radius-md); border: 2px dashed #e0e2e5; }
        .cover-placeholder i { font-size: 4rem; margin-bottom: 12px; display: block; color: #ddd; }
        .cover-placeholder p { margin: 0; font-weight: 500; color: #888; }
        .news-meta { display: flex; flex-wrap: wrap; gap: 18px; margin-bottom: 18px; padding: 12px 0; border-bottom: 1px solid #f0f2f5; }
        .news-meta span { font-size: 0.85rem; color: #666; display: flex; align-items: center; gap: 6px; }

        /* ===== STATS CARDS ===== */
        .stats-row {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 16px;
            margin-bottom: 28px;
        }
        .stat-card {
            background: white;
            border-radius: var(--radius-md);
            padding: 20px 24px;
            box-shadow: var(--shadow-card);
            display: flex;
            align-items: center;
            gap: 16px;
            border: 1px solid rgba(0,0,0,0.02);
            transition: var(--transition);
        }
        .stat-card:hover { transform: translateY(-3px); box-shadow: 0 12px 35px rgba(0,0,0,0.08); }
        .stat-card .stat-icon {
            width: 52px; height: 52px;
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
            flex-shrink: 0;
        }
        .stat-card .stat-icon.blue { background: #e3f2fd; color: #1565c0; }
        .stat-card .stat-icon.green { background: #e8f5e9; color: #2e7d32; }
        .stat-card .stat-icon.orange { background: #fff3e0; color: #e65100; }
        .stat-card .stat-info .stat-number { font-size: 1.6rem; font-weight: 700; color: #1a1a2e; line-height: 1; }
        .stat-card .stat-info .stat-label { font-size: 0.8rem; color: #888; margin-top: 4px; }

        .alert { padding: 16px 22px; border-radius: var(--radius-sm); margin-bottom: 22px; font-weight: 500; display: flex; align-items: center; gap: 12px; border-left: 4px solid; }
        .alert-success { background: #e8f5e9; color: #2e7d32; border-left-color: #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; border-left-color: #c62828; }
        .alert i { font-size: 1.2rem; }

        .text-muted { color: #999; font-size: 0.85rem; }
        .text-center { text-align: center; }

        .delete-section { margin-top: 25px; padding-top: 25px; border-top: 2px solid #ffebee; }
        .delete-section .btn-danger { font-size: 1rem; padding: 12px 35px; }

        .image-source-tabs { display: flex; gap: 10px; margin-bottom: 15px; border-bottom: 2px solid #eef0f4; padding-bottom: 10px; flex-wrap: wrap; }
        .image-source-tabs .tab-btn { padding: 6px 20px; border: none; background: none; font-family: 'Kanit', sans-serif; font-size: 0.9rem; font-weight: 600; color: #888; cursor: pointer; transition: var(--transition); border-bottom: 3px solid transparent; }
        .image-source-tabs .tab-btn.active { color: #d32f2f; border-bottom-color: #d32f2f; }
        .image-source-tabs .tab-btn:hover { color: #d32f2f; }

        .source-upload, .source-link { display: none; }
        .source-upload.active, .source-link.active { display: block; }

        @media (max-width: 992px) {
            .hamburger { display: flex !important; }
            .sidebar { transform: translateX(-100%); }
            .sidebar.open { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 20px; padding-top: 80px; }
            .topbar { padding: 14px 20px; flex-wrap: wrap; gap: 8px; }
            .topbar .page-title h2 { font-size: 1.2rem; }
            .card { padding: 20px 18px; border-radius: var(--radius-md); }
            .card-header h3 { font-size: 1rem; }
            .breadcrumb { font-size: 0.8rem; }
            .form-row { grid-template-columns: 1fr; gap: 12px; }
            .form-actions .btn { width: 100%; justify-content: center; }
            .upload-zone { padding: 30px; }
            .upload-zone i { font-size: 3rem; }
            table { font-size: 0.82rem; min-width: 600px; }
            table th, table td { padding: 8px 12px; }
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
            .upload-zone { padding: 20px; }
            .upload-zone i { font-size: 2.5rem; }
            table { font-size: 0.75rem; min-width: 500px; }
            table th, table td { padding: 6px 10px; }
            .btn-sm { padding: 4px 10px; font-size: 0.7rem; }
            .btn-add { padding: 5px 14px; font-size: 0.75rem; }
            .delete-section .btn-danger { width: 100%; justify-content: center; }
            .image-source-tabs .tab-btn { font-size: 0.8rem; padding: 4px 14px; }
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
            .upload-zone { padding: 16px; }
            .upload-zone i { font-size: 2rem; }
            .upload-zone p { font-size: 0.85rem; }
            table { font-size: 0.7rem; min-width: 420px; }
            table th, table td { padding: 5px 8px; }
            .btn-sm { padding: 3px 8px; font-size: 0.65rem; }
            .btn-add { padding: 4px 12px; font-size: 0.7rem; }
            .btn { padding: 8px 20px; font-size: 0.85rem; width: 100%; justify-content: center; }
            .alert { padding: 10px 14px; font-size: 0.8rem; }
            .image-source-tabs .tab-btn { font-size: 0.75rem; padding: 4px 10px; }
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
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php" class="menu-red"><i class="fas fa-monument"></i> จัดการภาพหน้าแรก</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_heroslide.php" class="menu-red"><i class="fas fa-sliders-h"></i> จัดการ Hero Slideshow</a></li>
                
                <!-- ===== เมนูจัดการภาพ (โทนสีแดง) ===== -->
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php" class="menu-red active"><i class="fas fa-images"></i> จัดการภาพ <span class="badge-red"><i class="fas fa-image" style="font-size:0.55rem;margin-right:3px;"></i> <?php echo $totalImages; ?></span></a></li>
                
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
                    <i class="fas <?php echo ($action === 'add') ? 'fa-plus-circle' : (($action === 'edit') ? 'fa-edit' : (($action === 'view') ? 'fa-eye' : 'fa-images')); ?>"></i>
                    <h2>
                        <?php
                        if ($action === 'add') echo 'เพิ่มภาพใหม่';
                        elseif ($action === 'edit') echo 'แก้ไขภาพ';
                        elseif ($action === 'view') echo 'ดูรายละเอียดภาพ';
                        else echo 'จัดการภาพ';
                        ?>
                    </h2>
                </div>
                <div class="user-info">
                    <span class="user-name">สวัสดี, <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'Admin', ENT_QUOTES, 'UTF-8'); ?></span>
                    <div class="avatar" id="avatarBtn"><?php echo htmlspecialchars(mb_substr($_SESSION['user_name'] ?? 'A', 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
            </div>

            <div class="breadcrumb">
                <a href="<?php echo BASE_PATH; ?>/index.php"><i class="fas fa-home"></i> หน้าแรก</a>
                <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                <?php if ($action === 'list' || $action === ''): ?>
                    <a href="#">ผู้ดูแลระบบ</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>จัดการภาพ</span>
                <?php elseif ($action === 'add'): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php">จัดการภาพ</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>เพิ่มภาพ</span>
                <?php elseif ($action === 'edit'): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php">จัดการภาพ</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>แก้ไขภาพ</span>
                <?php elseif ($action === 'view'): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php">จัดการภาพ</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>ดูภาพ</span>
                <?php endif; ?>
            </div>

            <!-- ===== STATS CARDS ===== -->
            <?php if ($action === 'list' || $action === ''): ?>
            <div class="stats-row">
                <div class="stat-card">
                    <div class="stat-icon blue">
                        <i class="fas fa-images"></i>
                    </div>
                    <div class="stat-info">
                        <div class="stat-number"><?php echo $totalImages; ?></div>
                        <div class="stat-label">ภาพทั้งหมด</div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon green">
                        <i class="fas fa-eye"></i>
                    </div>
                    <div class="stat-info">
                        <div class="stat-number"><?php echo $activeImages; ?></div>
                        <div class="stat-label">แสดงผล</div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon orange">
                        <i class="fas fa-eye-slash"></i>
                    </div>
                    <div class="stat-info">
                        <div class="stat-number"><?php echo $totalImages - $activeImages; ?></div>
                        <div class="stat-label">ซ่อน</div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- ===== ALERT MESSAGE ===== -->
            <?php if (isset($_GET['msg'])):
                $msg_type = $_GET['type'] ?? 'success';
                $icon = ($msg_type === 'success') ? 'check-circle' : 'exclamation-circle';
            ?>
                <div class="alert alert-<?php echo $msg_type; ?>">
                    <i class="fas fa-<?php echo $icon; ?>"></i>
                    <?php echo htmlspecialchars($_GET['msg'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($message)): ?>
                <div class="alert alert-<?php echo $message_type; ?>">
                    <i class="fas fa-<?php echo $message_type === 'success' ? 'check-circle' : 'exclamation-circle'; ?>"></i>
                    <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <!-- ============================================================
            VIEW
            ============================================================ -->
            <?php if ($action === 'view' && $view_data): ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-info-circle"></i> รายละเอียดภาพ</h3>
                        <div>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php?action=edit&id=<?php echo $id; ?>" class="btn btn-secondary" style="margin-right:8px;"><i class="fas fa-edit"></i> แก้ไข</a>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> กลับ</a>
                        </div>
                    </div>

                    <h2 style="font-size:1.8rem; font-weight:700; color:#1a1a2e; margin-bottom:10px;"><?php echo htmlspecialchars($view_data['title'], ENT_QUOTES, 'UTF-8'); ?></h2>

                    <div class="news-meta">
                        <span><i class="fas fa-image"></i> ภาพชื่อ: <?php echo htmlspecialchars($view_data['alt_text'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span>
                        <span><i class="fas fa-user"></i> ผู้สร้าง: <?php echo htmlspecialchars($view_data['created_by'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span>
                        <span><i class="fas fa-calendar-alt"></i> วันที่สร้าง: <?php echo date('d/m/Y H:i', strtotime($view_data['created_at'])); ?></span>
                        <span>
                            <span class="status-badge <?php echo $view_data['status'] === 'active' ? 'status-active' : 'status-inactive'; ?>">
                                <?php echo $view_data['status'] === 'active' ? 'แสดงผล' : 'ซ่อน'; ?>
                            </span>
                        </span>
                    </div>

                    <?php
                    $image_src = '';
                    if (!empty($view_data['image_path'])) {
                        if (filter_var($view_data['image_path'], FILTER_VALIDATE_URL)) {
                            $image_src = $view_data['image_path'];
                        } else {
                            $image_src = BASE_PATH . '/' . $view_data['image_path'];
                        }
                    }
                    ?>
                    <?php if (!empty($image_src)): ?>
                        <div style="margin-bottom:20px;">
                            <img src="<?php echo htmlspecialchars($image_src, ENT_QUOTES, 'UTF-8'); ?>" 
                                 alt="<?php echo htmlspecialchars($view_data['title'], ENT_QUOTES, 'UTF-8'); ?>" 
                                 class="cover-image">
                        </div>
                    <?php else: ?>
                        <div class="cover-placeholder">
                            <i class="fas fa-image"></i>
                            <p>ไม่มีภาพ</p>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($view_data['description'])): ?>
                        <div style="margin-top:20px;">
                            <?php echo nl2br(htmlspecialchars($view_data['description'], ENT_QUOTES, 'UTF-8')); ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($view_data['link_url'])): ?>
                        <div class="link-detail-section">
                            <a href="<?php echo htmlspecialchars($view_data['link_url'], ENT_QUOTES, 'UTF-8'); ?>" 
                               target="_blank" rel="noopener noreferrer" 
                               class="btn btn-primary">
                                <i class="fas fa-external-link-alt"></i> เปิดลิงก์ภายนอก
                            </a>
                            <p style="color:#999; font-size:0.8rem; margin-top:6px;">
                                <i class="fas fa-link"></i> 
                                ลิงก์: <?php echo htmlspecialchars($view_data['link_url'], ENT_QUOTES, 'UTF-8'); ?>
                            </p>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- ============================================================
            ADD
            ============================================================ -->
            <?php if ($action === 'add'): ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-plus-circle"></i> ฟอร์มเพิ่มภาพ</h3>
                    </div>
                    <form method="POST" action="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php?action=add" enctype="multipart/form-data">
                        <div class="form-row">
                            <div class="form-group">
                                <label for="title">ชื่อภาพ <span class="required">*</span></label>
                                <input type="text" id="title" name="title" required>
                            </div>
                            <div class="form-group">
                                <label for="alt_text">ข้อความ Alt (SEO)</label>
                                <input type="text" id="alt_text" name="alt_text" placeholder="คำอธิบายภาพสำหรับ SEO">
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="description">คำอธิบายภาพ</label>
                            <textarea id="description" name="description" rows="3"></textarea>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label for="status">สถานะ</label>
                                <select id="status" name="status">
                                    <option value="active">แสดงผล</option>
                                    <option value="inactive">ซ่อน</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="sort_order">ลำดับการแสดง</label>
                                <input type="number" id="sort_order" name="sort_order" value="0" min="0">
                            </div>
                        </div>

                        <div class="form-group">
                            <label>เลือกแหล่งที่มาของภาพ</label>
                            <div class="image-source-tabs">
                                <button type="button" class="tab-btn active" data-tab="upload"><i class="fas fa-upload"></i> อัปโหลดไฟล์</button>
                                <button type="button" class="tab-btn" data-tab="link"><i class="fas fa-link"></i> ใช้ลิงก์ภายนอก</button>
                            </div>
                            <div class="source-upload active" id="source-upload">
                                <div class="upload-zone" id="dropZone">
                                    <i class="fas fa-cloud-upload-alt"></i>
                                    <p>คลิกเพื่อเลือกไฟล์ หรือลากไฟล์มาวางที่นี่</p>
                                    <p style="font-size:0.8rem;color:#aaa;">รองรับ JPG, PNG, GIF, WEBP, SVG ขนาดสูงสุด 10MB</p>
                                    <input type="file" name="image" id="fileInput" style="display:none;" accept="image/*">
                                </div>
                                <div id="imagePreview" style="margin-top:10px;"></div>
                            </div>
                            <div class="source-link" id="source-link">
                                <div class="form-group" style="margin-bottom:0;">
                                    <label for="link_url">URL ภาพภายนอก</label>
                                    <input type="url" id="link_url" name="link_url" placeholder="https://example.com/image.jpg">
                                    <div style="margin-top:8px;">
                                        <button type="button" class="btn btn-secondary" id="previewLinkBtn"><i class="fas fa-eye"></i> แสดงตัวอย่าง</button>
                                    </div>
                                    <div id="linkPreview" style="margin-top:10px;display:none;">
                                        <img id="linkPreviewImg" src="" alt="ตัวอย่างภาพจากลิงก์" style="max-width:200px;max-height:150px;border-radius:var(--radius-sm);border:2px solid #eef0f4;object-fit:cover;">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="form-actions">
                            <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> เพิ่มภาพ</button>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php" class="btn btn-secondary"><i class="fas fa-times"></i> ยกเลิก</a>
                        </div>
                    </form>
                </div>

            <!-- ============================================================
            EDIT
            ============================================================ -->
            <?php elseif ($action === 'edit' && $edit_data): ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-edit"></i> ฟอร์มแก้ไขภาพ</h3>
                    </div>
                    <form method="POST" action="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php?action=edit&id=<?php echo $id; ?>" enctype="multipart/form-data">
                        <div class="form-row">
                            <div class="form-group">
                                <label for="title">ชื่อภาพ <span class="required">*</span></label>
                                <input type="text" id="title" name="title" value="<?php echo htmlspecialchars($edit_data['title'], ENT_QUOTES, 'UTF-8'); ?>" required>
                            </div>
                            <div class="form-group">
                                <label for="alt_text">ข้อความ Alt (SEO)</label>
                                <input type="text" id="alt_text" name="alt_text" value="<?php echo htmlspecialchars($edit_data['alt_text'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="description">คำอธิบายภาพ</label>
                            <textarea id="description" name="description" rows="3"><?php echo htmlspecialchars($edit_data['description'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label for="status">สถานะ</label>
                                <select id="status" name="status">
                                    <option value="active" <?php echo ($edit_data['status'] === 'active') ? 'selected' : ''; ?>>แสดงผล</option>
                                    <option value="inactive" <?php echo ($edit_data['status'] === 'inactive') ? 'selected' : ''; ?>>ซ่อน</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="sort_order">ลำดับการแสดง</label>
                                <input type="number" id="sort_order" name="sort_order" value="<?php echo $edit_data['sort_order'] ?? 0; ?>" min="0">
                            </div>
                        </div>

                        <div class="form-group">
                            <label>ภาพปัจจุบัน</label>
                            <?php
                            $image_display = '';
                            if (!empty($edit_data['image_path'])) {
                                if (filter_var($edit_data['image_path'], FILTER_VALIDATE_URL)) {
                                    $image_display = $edit_data['image_path'];
                                } else {
                                    $image_display = BASE_PATH . '/' . $edit_data['image_path'];
                                }
                            }
                            ?>
                            <?php if ($image_display && (filter_var($edit_data['image_path'], FILTER_VALIDATE_URL) || file_exists($_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $edit_data['image_path']))): ?>
                                <div class="image-preview">
                                    <img src="<?php echo htmlspecialchars($image_display, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($edit_data['title'], ENT_QUOTES, 'UTF-8'); ?>">
                                </div>
                                <p style="font-size:0.8rem;color:#888;margin-top:5px;">
                                    <i class="fas fa-info-circle"></i> 
                                    <?php if (filter_var($edit_data['image_path'], FILTER_VALIDATE_URL)): ?>
                                        <i class="fas fa-link link-icon"></i> ลิงก์: <?php echo htmlspecialchars($edit_data['image_path'], ENT_QUOTES, 'UTF-8'); ?>
                                    <?php else: ?>
                                        <?php echo htmlspecialchars($edit_data['image_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?> 
                                        (<?php echo number_format($edit_data['file_size'] / 1024, 1); ?> KB)
                                    <?php endif; ?>
                                </p>
                            <?php else: ?>
                                <p class="text-muted">ไม่มีภาพ</p>
                            <?php endif; ?>
                        </div>

                        <div class="form-group">
                            <label>เปลี่ยนภาพ (เลือกอย่างใดอย่างหนึ่ง)</label>
                            <div class="image-source-tabs">
                                <button type="button" class="tab-btn active" data-tab="upload"><i class="fas fa-upload"></i> อัปโหลดไฟล์ใหม่</button>
                                <button type="button" class="tab-btn" data-tab="link"><i class="fas fa-link"></i> เปลี่ยนเป็นลิงก์ภายนอก</button>
                            </div>
                            <div class="source-upload active" id="source-upload">
                                <div class="upload-zone" id="dropZoneEdit">
                                    <i class="fas fa-cloud-upload-alt"></i>
                                    <p>คลิกเพื่อเลือกไฟล์ หรือลากไฟล์มาวางที่นี่</p>
                                    <p style="font-size:0.8rem;color:#aaa;">รองรับ JPG, PNG, GIF, WEBP, SVG ขนาดสูงสุด 10MB</p>
                                    <input type="file" name="image" id="fileInputEdit" style="display:none;" accept="image/*">
                                </div>
                                <div id="imagePreviewEdit" style="margin-top:10px;"></div>
                            </div>
                            <div class="source-link" id="source-link">
                                <div class="form-group" style="margin-bottom:0;">
                                    <label for="link_url">URL ภาพภายนอก</label>
                                    <input type="url" id="link_url_edit" name="link_url" placeholder="https://example.com/image.jpg" value="<?php echo htmlspecialchars($edit_data['link_url'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                                    <div style="margin-top:8px;">
                                        <button type="button" class="btn btn-secondary" id="previewLinkBtnEdit"><i class="fas fa-eye"></i> แสดงตัวอย่าง</button>
                                    </div>
                                    <div id="linkPreviewEdit" style="margin-top:10px;display:none;">
                                        <img id="linkPreviewImgEdit" src="" alt="ตัวอย่างภาพจากลิงก์" style="max-width:200px;max-height:150px;border-radius:var(--radius-sm);border:2px solid #eef0f4;object-fit:cover;">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="form-actions">
                            <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> บันทึกการแก้ไข</button>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php" class="btn btn-secondary"><i class="fas fa-times"></i> ยกเลิก</a>
                        </div>
                    </form>

                    <div class="delete-section">
                        <button type="button" class="btn btn-danger" id="deleteImageBtn">
                            <i class="fas fa-trash-alt"></i> ลบภาพนี้
                        </button>
                        <p style="color:#999; font-size:0.8rem; margin-top:8px;">
                            <i class="fas fa-exclamation-triangle" style="color:#c62828;"></i> 
                            การลบภาพจะลบไฟล์ออกจากเซิร์ฟเวอร์อย่างถาวร (ถ้าเป็นไฟล์ในเครื่อง)
                        </p>
                    </div>
                </div>

            <!-- ============================================================
            LIST
            ============================================================ -->
            <?php else: ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-list"></i> รายการภาพทั้งหมด</h3>
                        <a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php?action=add" class="btn-add"><i class="fas fa-plus"></i> เพิ่มภาพ</a>
                    </div>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th style="width:50px;">ID</th>
                                    <th style="width:80px;">ภาพ</th>
                                    <th>ชื่อภาพ</th>
                                    <th>สถานะ</th>
                                    <th>ลำดับ</th>
                                    <th>วันที่สร้าง</th>
                                    <th style="width:200px; min-width:180px;">จัดการ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($images)): ?>
                                    <?php foreach ($images as $row): ?>
                                        <tr>
                                            <td><?php echo $row['id']; ?></td>
                                            <td>
                                                <?php
                                                $src = '';
                                                if (!empty($row['image_path'])) {
                                                    if (filter_var($row['image_path'], FILTER_VALIDATE_URL)) {
                                                        $src = $row['image_path'];
                                                    } else {
                                                        $src = BASE_PATH . '/' . $row['image_path'];
                                                    }
                                                }
                                                ?>
                                                <?php if ($src && (filter_var($row['image_path'], FILTER_VALIDATE_URL) || file_exists($_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $row['image_path']))): ?>
                                                    <img src="<?php echo htmlspecialchars($src, ENT_QUOTES, 'UTF-8'); ?>" class="thumbnail-img" alt="<?php echo htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <?php else: ?>
                                                    <div style="width:60px;height:60px;background:#f0f2f5;border-radius:6px;display:flex;align-items:center;justify-content:center;color:#ccc;">
                                                        <i class="fas fa-image"></i>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if (!empty($row['link_url'])): ?>
                                                    <i class="fas fa-link link-icon" title="มีลิงก์ภายนอก"></i>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td>
                                                <span class="status-badge <?php echo $row['status'] === 'active' ? 'status-active' : 'status-inactive'; ?>">
                                                    <?php echo $row['status'] === 'active' ? 'แสดงผล' : 'ซ่อน'; ?>
                                                </span>
                                            </td>
                                            <td><?php echo $row['sort_order'] ?? 0; ?></td>
                                            <td><?php echo date('d/m/Y H:i', strtotime($row['created_at'])); ?></td>
                                            <td>
                                                <a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php?action=view&id=<?php echo $row['id']; ?>" class="btn-sm btn-view"><i class="fas fa-eye"></i> ดู</a>
                                                <a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php?action=edit&id=<?php echo $row['id']; ?>" class="btn-sm btn-edit"><i class="fas fa-edit"></i> แก้ไข</a>
                                                <button type="button" class="btn-sm btn-delete" data-id="<?php echo $row['id']; ?>" data-title="<?php echo htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8'); ?>">
                                                    <i class="fas fa-trash"></i> ลบ
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" style="text-align:center; padding: 30px 0; color: #999;">
                                            <i class="fas fa-inbox" style="font-size:2rem;display:block;margin-bottom:8px;color:#ddd;"></i>
                                            ยังไม่มีภาพในระบบ
                                        </td>
                                    </tr>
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
            // TAB SWITCH
            // ============================================================
            document.querySelectorAll('.image-source-tabs').forEach(function(tabContainer) {
                const tabs = tabContainer.querySelectorAll('.tab-btn');
                const uploadDiv = tabContainer.parentElement.querySelector('.source-upload');
                const linkDiv = tabContainer.parentElement.querySelector('.source-link');

                tabs.forEach(function(tab) {
                    tab.addEventListener('click', function() {
                        tabs.forEach(t => t.classList.remove('active'));
                        this.classList.add('active');
                        const target = this.getAttribute('data-tab');
                        if (target === 'upload') {
                            uploadDiv.classList.add('active');
                            linkDiv.classList.remove('active');
                        } else {
                            linkDiv.classList.add('active');
                            uploadDiv.classList.remove('active');
                        }
                    });
                });
            });

            // ============================================================
            // PREVIEW LINK (เพิ่ม)
            // ============================================================
            <?php if ($action === 'add'): ?>
            const previewLinkBtn = document.getElementById('previewLinkBtn');
            const linkUrlInput = document.getElementById('link_url');
            const linkPreview = document.getElementById('linkPreview');
            const linkPreviewImg = document.getElementById('linkPreviewImg');

            if (previewLinkBtn) {
                previewLinkBtn.addEventListener('click', function() {
                    const url = linkUrlInput.value.trim();
                    if (url && isValidUrl(url)) {
                        linkPreviewImg.src = url;
                        linkPreview.style.display = 'block';
                    } else {
                        alert('กรุณากรอก URL ที่ถูกต้อง');
                    }
                });
            }
            <?php endif; ?>

            // ============================================================
            // PREVIEW LINK (แก้ไข)
            // ============================================================
            <?php if ($action === 'edit'): ?>
            const previewLinkBtnEdit = document.getElementById('previewLinkBtnEdit');
            const linkUrlInputEdit = document.getElementById('link_url_edit');
            const linkPreviewEdit = document.getElementById('linkPreviewEdit');
            const linkPreviewImgEdit = document.getElementById('linkPreviewImgEdit');

            if (previewLinkBtnEdit) {
                previewLinkBtnEdit.addEventListener('click', function() {
                    const url = linkUrlInputEdit.value.trim();
                    if (url && isValidUrl(url)) {
                        linkPreviewImgEdit.src = url;
                        linkPreviewEdit.style.display = 'block';
                    } else {
                        alert('กรุณากรอก URL ที่ถูกต้อง');
                    }
                });
            }
            <?php endif; ?>

            // ============================================================
            // ฟังก์ชันตรวจสอบ URL
            // ============================================================
            function isValidUrl(string) {
                try {
                    const url = new URL(string);
                    return url.protocol === 'http:' || url.protocol === 'https:';
                } catch (_) {
                    return false;
                }
            }

            // ============================================================
            // DRAG & DROP (ADD)
            // ============================================================
            <?php if ($action === 'add'): ?>
            const dropZone = document.getElementById('dropZone');
            const fileInput = document.getElementById('fileInput');
            const imagePreview = document.getElementById('imagePreview');

            if (dropZone) {
                dropZone.addEventListener('click', function() { fileInput.click(); });
                dropZone.addEventListener('dragover', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#0a4c3a';
                    this.style.background = '#e8f5f0';
                });
                dropZone.addEventListener('dragleave', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#d32f2f';
                    this.style.background = '#f0f7f4';
                });
                dropZone.addEventListener('drop', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#d32f2f';
                    this.style.background = '#f0f7f4';
                    if (e.dataTransfer.files.length) {
                        fileInput.files = e.dataTransfer.files;
                        updateImagePreview(fileInput, imagePreview);
                    }
                });
                fileInput.addEventListener('change', function() {
                    updateImagePreview(fileInput, imagePreview);
                });
            }

            function updateImagePreview(input, preview) {
                preview.innerHTML = '';
                const file = input.files[0];
                if (!file) return;
                const reader = new FileReader();
                reader.onload = function(e) {
                    preview.innerHTML = `
                        <div class="image-preview">
                            <img src="${e.target.result}" alt="ภาพตัวอย่าง">
                            <button type="button" class="remove-img" onclick="removeImage()"><i class="fas fa-times"></i></button>
                        </div>
                        <p style="font-size:0.8rem;color:#888;margin-top:5px;">
                            ${file.name} (${(file.size / 1024).toFixed(1)} KB)
                        </p>
                    `;
                };
                reader.readAsDataURL(file);
            }

            window.removeImage = function() {
                const preview = document.getElementById('imagePreview');
                preview.innerHTML = '';
                const input = document.getElementById('fileInput');
                input.value = '';
            };
            <?php endif; ?>

            // ============================================================
            // DRAG & DROP (EDIT)
            // ============================================================
            <?php if ($action === 'edit'): ?>
            const dropZoneEdit = document.getElementById('dropZoneEdit');
            const fileInputEdit = document.getElementById('fileInputEdit');
            const imagePreviewEdit = document.getElementById('imagePreviewEdit');

            if (dropZoneEdit) {
                dropZoneEdit.addEventListener('click', function() { fileInputEdit.click(); });
                dropZoneEdit.addEventListener('dragover', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#0a4c3a';
                    this.style.background = '#e8f5f0';
                });
                dropZoneEdit.addEventListener('dragleave', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#d32f2f';
                    this.style.background = '#f0f7f4';
                });
                dropZoneEdit.addEventListener('drop', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#d32f2f';
                    this.style.background = '#f0f7f4';
                    if (e.dataTransfer.files.length) {
                        fileInputEdit.files = e.dataTransfer.files;
                        updateImagePreviewEdit(fileInputEdit, imagePreviewEdit);
                    }
                });
                fileInputEdit.addEventListener('change', function() {
                    updateImagePreviewEdit(fileInputEdit, imagePreviewEdit);
                });
            }

            function updateImagePreviewEdit(input, preview) {
                preview.innerHTML = '';
                const file = input.files[0];
                if (!file) return;
                const reader = new FileReader();
                reader.onload = function(e) {
                    preview.innerHTML = `
                        <div class="image-preview">
                            <img src="${e.target.result}" alt="ภาพตัวอย่าง">
                            <button type="button" class="remove-img" onclick="removeImageEdit()"><i class="fas fa-times"></i></button>
                        </div>
                        <p style="font-size:0.8rem;color:#888;margin-top:5px;">
                            ${file.name} (${(file.size / 1024).toFixed(1)} KB)
                        </p>
                    `;
                };
                reader.readAsDataURL(file);
            }

            window.removeImageEdit = function() {
                const preview = document.getElementById('imagePreviewEdit');
                preview.innerHTML = '';
                const input = document.getElementById('fileInputEdit');
                input.value = '';
            };
            <?php endif; ?>

            // ============================================================
            // SweetAlert2: DELETE (List page)
            // ============================================================
            <?php if ($action === 'list'): ?>
            document.querySelectorAll('.btn-delete').forEach(function(btn) {
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    const id = this.getAttribute('data-id');
                    const title = this.getAttribute('data-title');
                    
                    Swal.fire({
                        title: 'คุณแน่ใจหรือไม่?',
                        text: `คุณกำลังจะลบภาพ "${title}" การดำเนินการนี้ไม่สามารถกู้คืนได้!`,
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonColor: '#c62828',
                        cancelButtonColor: '#6c757d',
                        confirmButtonText: 'ใช่, ลบเลย!',
                        cancelButtonText: 'ยกเลิก',
                        reverseButtons: true
                    }).then((result) => {
                        if (result.isConfirmed) {
                            window.location.href = '<?php echo BASE_PATH; ?>/page/admin/admin_pic.php?action=delete&id=' + id;
                        }
                    });
                });
            });
            <?php endif; ?>

            // ============================================================
            // SweetAlert2: DELETE (Edit page)
            // ============================================================
            <?php if ($action === 'edit'): ?>
            const deleteBtn = document.getElementById('deleteImageBtn');
            if (deleteBtn) {
                deleteBtn.addEventListener('click', function() {
                    Swal.fire({
                        title: 'คุณแน่ใจหรือไม่?',
                        text: 'คุณกำลังจะลบภาพนี้พร้อมไฟล์ทั้งหมด การดำเนินการนี้ไม่สามารถกู้คืนได้!',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonColor: '#c62828',
                        cancelButtonColor: '#6c757d',
                        confirmButtonText: 'ใช่, ลบเลย!',
                        cancelButtonText: 'ยกเลิก',
                        reverseButtons: true
                    }).then((result) => {
                        if (result.isConfirmed) {
                            window.location.href = '<?php echo BASE_PATH; ?>/page/admin/admin_pic.php?action=delete&id=<?php echo $id; ?>';
                        }
                    });
                });
            }
            <?php endif; ?>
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