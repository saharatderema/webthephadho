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

$upload_dir = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/img/slide/';
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0755, true);
}

$message = '';
$message_type = '';
$action = $_GET['action'] ?? 'list';
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$edit_data = null;
$open_modal = false;   // true = เปิด popup ฟอร์มทันทีเมื่อโหลดหน้า
$form_old = [];        // ค่าที่ผู้ใช้กรอกไว้ (ใช้เมื่อ validation ไม่ผ่าน)
$editing_id = 0;       // id ของสไลด์ที่กำลังแก้ไข
$is_edit = false;      // อยู่ในโหมดแก้ไขหรือไม่
$show_form = false;    // แสดงฟอร์มเพิ่ม/แก้ไขแบบ inline (ไม่ใช่ popup)
$just_saved = (isset($_GET['saved']) && $_GET['saved'] === '1');

// โหลดข้อความแจ้งเตือนแบบ flash (หลัง redirect กลับมาที่หน้านี้)
$flash = $_SESSION['hero_flash'] ?? null;
unset($_SESSION['hero_flash']);
if (is_array($flash)) {
    $message = (string)($flash['message'] ?? '');
    $message_type = (string)($flash['type'] ?? 'info');
    $show_form = !empty($flash['save']); // แสดงฟอร์มเมื่อมีข้อความแจ้งเตือน (บันทึกสำเร็จ/ลบ)
    $form_old = (isset($flash['old']) && is_array($flash['old'])) ? $flash['old'] : [];
    if (!empty($flash['save'])) {
        $just_saved = true;
    }
}

/**
 * ดึงค่าที่จะแสดงในฟอร์ม popup
 * ลำดับความสำคัญ: ค่าที่เพิ่งส่งมา (form_old) > ข้อมูลเดิมในฐานข้อมูล > ค่าเริ่มต้น
 * หมายเหตุ: ค่าว่าง ("") ใน form_old จะถือว่า "ไม่ได้กรอก" จึง fallback ไปค่าในฐานข้อมูล
 */
function heroField($key, $default = '') {
    global $form_old, $edit_data;
    if (is_array($form_old) && array_key_exists($key, $form_old)) {
        $val = $form_old[$key];
        if ($val !== null && $val !== '') {
            return (string)$val;
        }
    }
    if (is_array($edit_data) && array_key_exists($key, $edit_data) && $edit_data[$key] !== null) {
        return (string)$edit_data[$key];
    }
    return (string)$default;
}

/**
 * สร้าง URL ของหน้านี้ (ใช้สำหรับ redirect หลังบันทึกข้อมูลสำเร็จ)
 */
function heroPageUrl($query = '') {
    $url = BASE_PATH . '/page/admin/admin_heroslide.php';
    return $query === '' ? $url : $url . '?' . $query;
}

function uploadHeroImage($file) {
    global $upload_dir;
    $allowed_ext = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    $max_size = 8 * 1024 * 1024;

    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'errors' => ['เกิดข้อผิดพลาดในการอัปโหลดไฟล์']];
    }

    $original_name = basename($file['name']);
    $ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));
    $size = (int)$file['size'];
    if ($size > $max_size) {
        return ['success' => false, 'errors' => ['ไฟล์มีขนาดเกิน 8MB']];
    }
    if (!in_array($ext, $allowed_ext)) {
        return ['success' => false, 'errors' => ['รองรับเฉพาะ JPG, PNG, GIF, WEBP']];
    }

    $mime = mime_content_type($file['tmp_name']);
    $allowed_mime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    if (!in_array($mime, $allowed_mime, true)) {
        return ['success' => false, 'errors' => ['ประเภทไฟล์ไม่ถูกต้อง']];
    }

    $new_name = uniqid('hero_', true) . '.' . $ext;
    $target = $upload_dir . $new_name;
    if (!move_uploaded_file($file['tmp_name'], $target)) {
        return ['success' => false, 'errors' => ['ไม่สามารถย้ายไฟล์เข้าสู่บริการได้']];
    }

    return [
        'success' => true,
        'path' => 'img/slide/' . $new_name,
        'name' => $new_name,
    ];
}

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS web_hero_slides (
            id INT AUTO_INCREMENT PRIMARY KEY,
            badge VARCHAR(120) DEFAULT NULL,
            title VARCHAR(255) NOT NULL,
            highlight VARCHAR(255) DEFAULT NULL,
            description TEXT,
            image_path VARCHAR(500) NOT NULL,
            primary_text VARCHAR(120) DEFAULT NULL,
            primary_link VARCHAR(500) DEFAULT '#',
            secondary_text VARCHAR(120) DEFAULT NULL,
            secondary_link VARCHAR(500) DEFAULT '#',
            stats_json TEXT DEFAULT NULL,
            status ENUM('active','inactive') DEFAULT 'active',
            sort_order INT DEFAULT 0,
            created_by VARCHAR(120) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
} catch (PDOException $e) {
    // ignore, table may exist
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $mode = ($_POST['mode'] ?? 'add') === 'edit' ? 'edit' : 'add';
    $slide_id = isset($_POST['slide_id']) ? (int)$_POST['slide_id'] : 0;
    $title = trim($_POST['title'] ?? '');
    $badge = trim($_POST['badge'] ?? '');
    $highlight = trim($_POST['highlight'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $primary_text = trim($_POST['primary_text'] ?? '');
    $primary_link = trim($_POST['primary_link'] ?? '#');
    $secondary_text = trim($_POST['secondary_text'] ?? '');
    $secondary_link = trim($_POST['secondary_link'] ?? '#');
    $status = ($_POST['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
    $sort_order = (int)($_POST['sort_order'] ?? 0);
    $stats_json = trim($_POST['stats_json'] ?? '');

    // ค่าที่ผู้ใช้กรอก (เก็บไว้แสดงใน popup ฟอร์มอีกครั้งถ้าบันทึกไม่สำเร็จ)
    $submitted_old = [
        'slide_id' => ($mode === 'edit' && $slide_id > 0) ? $slide_id : 0,
        'title' => $title,
        'badge' => $badge,
        'highlight' => $highlight,
        'description' => $description,
        'primary_text' => $primary_text,
        'primary_link' => $primary_link,
        'secondary_text' => $secondary_text,
        'secondary_link' => $secondary_link,
        'status' => $status,
        'sort_order' => $sort_order,
        'stats_json' => $stats_json,
        'image_path' => trim($_POST['image_path'] ?? ''),
    ];

    $error = '';
    if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$csrf_token)) {
        $error = 'CSRF token ไม่ถูกต้อง กรุณาลองใหม่อีกครั้ง';
    } elseif (empty($title)) {
        $error = 'กรุณากรอกหัวเรื่องสไลด์';
    }

    $image_path = ''; // initialize image_path
    if ($error === '' && !empty($_FILES['image']['name'])) {
        $upload = uploadHeroImage($_FILES['image']);
        if (!$upload['success']) {
            $error = implode(' ', $upload['errors']);
        } else {
            $image_path = $upload['path'];
        }
    }

    // โหมดแก้ไข: ถ้าไม่ได้เลือกภาพใหม่และไม่ได้ระบุ URL ให้คงภาพเดิมในฐานข้อมูลไว้ (ไม่ลบภาพเดิมทิ้ง)
    if ($error === '' && $mode === 'edit' && $slide_id > 0 && $image_path === '') {
        try {
            $stmtPrev = $pdo->prepare('SELECT image_path FROM web_hero_slides WHERE id = :id LIMIT 1');
            $stmtPrev->execute(['id' => $slide_id]);
            $prevImagePath = $stmtPrev->fetchColumn();
            if (!empty($prevImagePath)) {
                $image_path = (string)$prevImagePath;
            }
        } catch (PDOException $e) {
            // ถ้าดึงภาพเดิมไม่ได้ ให้ใช้ค่าเดิม (ว่าง) ต่อไป
        }
    }

    // บังคับให้มีภาพเฉพาะการ "เพิ่มสไลด์ใหม่" เท่านั้น
    // การแก้ไขข้อมูลต้องบันทึกได้เสมอ แม้สไลด์นั้นจะไม่มีภาพ
    if ($error === '' && $image_path === '' && $mode !== 'edit') {
        $error = 'กรุณาเลือกภาพสไลด์หรือระบุ URL ภาพ';
    }

    if ($error !== '') {
        // ข้อมูลไม่ครบถ้วน: เก็บข้อความ + ค่าที่กรอกไว้ แล้ว redirect กลับไปเปิด popup ฟอร์ม
        $_SESSION['hero_flash'] = [
            'type' => 'error',
            'message' => $error,
            'open_modal' => true,
            'old' => $submitted_old,
        ];
        header('Location: ' . heroPageUrl($mode === 'edit' && $slide_id > 0 ? 'action=edit&id=' . $slide_id : 'action=add'));
        exit;
    }

    $stats_json = $stats_json !== '' ? $stats_json : json_encode([
        ['value' => '11+', 'label' => 'รพ.สต.'],
        ['value' => '67,000+', 'label' => 'ประชากร'],
        ['value' => '98%', 'label' => 'ความพึงพอใจ'],
    ], JSON_UNESCAPED_UNICODE);

    $created_by = $_SESSION['user_name'] ?? 'admin';

    if ($mode === 'edit' && $slide_id > 0) {
        $stmt = $pdo->prepare("SELECT image_path FROM web_hero_slides WHERE id = :id LIMIT 1");
        $stmt->execute(['id' => $slide_id]);
        $old = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($old && !empty($old['image_path']) && !preg_match('#^https?://#i', $old['image_path']) && $old['image_path'] !== $image_path && file_exists($_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $old['image_path'])) {
            @unlink($_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $old['image_path']);
        }

        $stmt = $pdo->prepare("
            UPDATE web_hero_slides
            SET badge = :badge,
                title = :title,
                highlight = :highlight,
                description = :description,
                image_path = :image_path,
                primary_text = :primary_text,
                primary_link = :primary_link,
                secondary_text = :secondary_text,
                secondary_link = :secondary_link,
                stats_json = :stats_json,
                status = :status,
                sort_order = :sort_order,
                updated_at = NOW()
            WHERE id = :id
        ");
        $stmt->execute([
            'badge' => $badge,
            'title' => $title,
            'highlight' => $highlight,
            'description' => $description,
            'image_path' => $image_path,
            'primary_text' => $primary_text,
            'primary_link' => $primary_link,
            'secondary_text' => $secondary_text,
            'secondary_link' => $secondary_link,
            'stats_json' => $stats_json,
            'status' => $status,
            'sort_order' => $sort_order,
            'id' => $slide_id,
        ]);

        $message = 'แก้ไขสไลด์เรียบร้อยแล้ว';
        $message_type = 'success';
    } else {
        $stmt = $pdo->prepare("
            INSERT INTO web_hero_slides (
                badge, title, highlight, description, image_path,
                primary_text, primary_link, secondary_text, secondary_link,
                stats_json, status, sort_order, created_by, created_at, updated_at
            ) VALUES (
                :badge, :title, :highlight, :description, :image_path,
                :primary_text, :primary_link, :secondary_text, :secondary_link,
                :stats_json, :status, :sort_order, :created_by, NOW(), NOW()
            )
        ");
        $stmt->execute([
            'badge' => $badge,
            'title' => $title,
            'highlight' => $highlight,
            'description' => $description,
            'image_path' => $image_path,
            'primary_text' => $primary_text,
            'primary_link' => $primary_link,
            'secondary_text' => $secondary_text,
            'secondary_link' => $secondary_link,
            'stats_json' => $stats_json,
            'status' => $status,
            'sort_order' => $sort_order,
            'created_by' => $created_by,
        ]);

        $message = 'เพิ่มสไลด์เรียบร้อยแล้ว';
        $message_type = 'success';
    }

    // บันทึกสำเร็จ: เก็บข้อความแจ้งเตือนไว้ใน session แล้ว redirect กลับมาที่
    // admin_heroslide.php?saved=1 เพื่อรีเฟรชหน้าจอและแสดงข้อมูลล่าสุด (Post/Redirect/Get)
    $_SESSION['hero_flash'] = [
        'saved' => true,
        'type' => 'success',
        'message' => $message,
    ];
    header('Location: ' . heroPageUrl('saved=1&action=list'));
    exit;
}

if ($action === 'delete' && $id > 0) {
    $stmt = $pdo->prepare('SELECT image_path FROM web_hero_slides WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $prev = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($prev && !empty($prev['image_path']) && !preg_match('#^https?://#i', $prev['image_path']) && file_exists($_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $prev['image_path'])) {
        @unlink($_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $prev['image_path']);
    }

    $stmt = $pdo->prepare('DELETE FROM web_hero_slides WHERE id = :id');
    $stmt->execute(['id' => $id]);

    // ลบสำเร็จ: เก็บข้อความไว้ใน session แล้ว redirect กลับไปหน้ารายการเพื่อรีเฟรชข้อมูลล่าสุด
    $_SESSION['hero_flash'] = [
        'saved' => true,
        'type' => 'success',
        'message' => 'ลบสไลด์เรียบร้อยแล้ว',
    ];
    header('Location: ' . heroPageUrl('saved=1&action=list'));
    exit;
}

if ($action === 'edit' && $id > 0) {
    $stmt = $pdo->prepare('SELECT * FROM web_hero_slides WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $edit_data = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$edit_data) {
        $message = 'ไม่พบสไลด์ที่ต้องการแก้ไข';
        $message_type = 'error';
        $action = 'list';
    } else {
        $open_modal = true; // เปิด popup ฟอร์มแก้ไขอัตโนมัติ
    }
}

// กำหนดสถานะของฟอร์ม (เพิ่มใหม่ / แก้ไข)
$editing_id = ($action === 'edit' && !empty($edit_data)) ? (int)$edit_data['id'] : (int)($form_old['slide_id'] ?? 0);
$is_edit = $editing_id > 0;
if ($is_edit && (!isset($form_old['slide_id']) || (int)$form_old['slide_id'] <= 0)) {
    $form_old['slide_id'] = $editing_id;
}

// แสดงฟอร์มแบบ inline เมื่อ action=edit หรือ action=add
$show_form = ($action === 'edit' || $action === 'add');

// ภาพปัจจุบันของสไลด์ (ใช้แสดงตัวอย่างใน popup ฟอร์ม)
$current_image = heroField('image_path');

$stmt = $pdo->query('SELECT * FROM web_hero_slides ORDER BY sort_order ASC, id ASC');
$slides = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
// ===== ตัวเลขสถิติ (Sidebar Menu / Stats Cards) =====
$totalDocuments = 0;
$totalNews = 0;
$totalEvents = 0;
$totalImages = 0;

try { $totalDocuments = (int)$pdo->query('SELECT COUNT(*) FROM web_documents')->fetchColumn(); } catch (PDOException $e) { $totalDocuments = 0; }
try { $totalNews = (int)$pdo->query('SELECT COUNT(*) FROM web_news')->fetchColumn(); } catch (PDOException $e) { $totalNews = 0; }
try { $totalEvents = (int)$pdo->query('SELECT COUNT(*) FROM web_events')->fetchColumn(); } catch (PDOException $e) { $totalEvents = 0; }
try { $totalImages = (int)$pdo->query('SELECT COUNT(*) FROM web_images')->fetchColumn(); } catch (PDOException $e) { $totalImages = 0; }

$active_slides = count(array_filter($slides, fn($slide) => ($slide['status'] ?? 'active') === 'active'));
$inactive_slides = count($slides) - $active_slides;
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>จัดการ Hero Slideshow - สำนักงานสาธารณสุขอำเภอเทพา</title>
    <base href="<?php echo BASE_HREF; ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" defer></script>
    <style>
        /* ===== GLOBAL ===== */
        * { margin:0; padding:0; box-sizing:border-box; }
        body { font-family: 'Kanit', sans-serif; background: #f5f7fb; color: #1a1a2e; min-height:100vh; }
        :root {
            --gradient-primary: linear-gradient(135deg, #7f0000 0%, #d32f2f 50%, #ff6f60 100%);
            --gradient-blue: linear-gradient(135deg, #1565c0 0%, #1976d2 50%, #1e88e5 100%);
            --gradient-orange: linear-gradient(135deg, #e65100 0%, #f57c00 50%, #ff9800 100%);
            --gradient-purple: linear-gradient(135deg, #6a1b9a 0%, #7b1fa2 50%, #9c27b0 100%);
            --gradient-red: linear-gradient(135deg, #c62828 0%, #e53935 50%, #ef5350 100%);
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

        /* ===== HAMBURGER ===== */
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

        /* ===== SIDEBAR ===== */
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

        /* ===== BUTTONS ===== */
        .btn-add { background: var(--gradient-primary); color: white; padding: 8px 22px; border-radius: 30px; font-size: 0.85rem; border: none; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 4px 15px rgba(127,0,0,0.25); white-space: nowrap; }
        .btn-add:hover { transform: translateY(-2px); box-shadow: 0 8px 30px rgba(127,0,0,0.35); }

        .btn-sm { padding: 6px 14px; border: none; border-radius: var(--radius-sm); font-weight: 600; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; }
        .btn-view { background: #1565c0; color: white; }
        .btn-view:hover { background: #0d47a1; transform: translateY(-2px); }
        .btn-edit { background: #1976d2; color: white; }
        .btn-edit:hover { background: #0d47a1; transform: translateY(-2px); }
        .btn-delete { background: #c62828; color: white; }
        .btn-delete:hover { background: #b71c1c; transform: translateY(-2px); }
        .btn-download { background: #2e7d32; color: white; }
        .btn-download:hover { background: #1b5e20; transform: translateY(-2px); }
        .btn-external { background: #e65100; color: white; }
        .btn-external:hover { background: #bf360c; transform: translateY(-2px); }

        .btn { padding: 10px 30px; border: none; border-radius: var(--radius-sm); font-weight: 600; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-size: 0.9rem; display: inline-flex; align-items: center; gap: 8px; }
        .btn-primary { background: var(--gradient-primary); color: white; box-shadow: 0 4px 20px rgba(127,0,0,0.25); }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 8px 35px rgba(127,0,0,0.35); }
        .btn-secondary { background: #eef0f4; color: #444; }
        .btn-secondary:hover { background: #e2e5ea; }
        .btn-danger { background: #c62828; color: white; box-shadow: 0 4px 20px rgba(198,40,40,0.25); }
        .btn-danger:hover { background: #b71c1c; transform: translateY(-2px); box-shadow: 0 8px 35px rgba(198,40,40,0.35); }

        .btn-category { background: #6c757d; color: white; padding: 6px 16px; border-radius: 30px; font-size: 0.8rem; border: none; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
        .btn-category:hover { background: #5a6268; transform: translateY(-2px); }

        /* ===== TABLE ===== */
        .table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 0 -10px; padding: 0 10px; }
        table { width: 100%; border-collapse: collapse; font-size: 0.9rem; min-width: 900px; }
        table th { background: #f8f9fc; text-align: left; padding: 12px 16px; border-bottom: 2px solid #eef0f4; font-weight: 600; color: #444; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.5px; }
        table td { padding: 12px 16px; border-bottom: 1px solid #f0f2f5; vertical-align: middle; }
        table tr:hover td { background: #fafbfd; }

        .status-badge { display: inline-block; padding: 3px 14px; border-radius: 30px; font-size: 0.75rem; font-weight: 600; white-space: nowrap; }
        .status-published { background: #e8f5e9; color: #2e7d32; }
        .status-draft { background: #fff3e0; color: #e65100; }

        .file-info-cell {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .file-icon-cell {
            width: 36px;
            height: 36px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
            font-size: 1.1rem;
            flex-shrink: 0;
        }
        .file-icon-pdf { background: #ffebee; color: #c62828; }
        .file-icon-word { background: #e3f2fd; color: #1565c0; }
        .file-icon-excel { background: #e8f5e9; color: #2e7d32; }
        .file-icon-powerpoint { background: #fff3e0; color: #e65100; }
        .file-icon-archive { background: #f3e5f5; color: #6a1b9a; }
        .file-icon-image { background: #e0f7fa; color: #00695c; }
        .file-icon-link { background: #fff8e1; color: #e65100; }
        .file-icon-other { background: #f5f5f5; color: #616161; }

        /* ===== FORM ===== */
        .form-group { margin-bottom: 22px; }
        .form-group label { display: block; font-weight: 600; margin-bottom: 6px; color: #333; font-size: 0.9rem; }
        .form-group label .required { color: #c62828; }
        .form-group input, .form-group textarea, .form-group select {
            width: 100%; padding: 12px 16px; border: 2px solid #eef0f4; border-radius: var(--radius-sm); font-family: 'Kanit', sans-serif; font-size: 0.95rem; transition: var(--transition); background: #fafbfd; color: #1a1a2e;
        }
        .form-group input:focus, .form-group textarea:focus, .form-group select:focus {
            border-color: #d32f2f; outline: none; box-shadow: 0 0 0 4px rgba(211,47,47,0.10); background: white;
        }
        .form-group textarea { resize: vertical; min-height: 100px; }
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

        /* ===== SOURCE TOGGLE ===== */
        .source-toggle {
            display: flex;
            gap: 0;
            margin-bottom: 16px;
            border-radius: var(--radius-sm);
            overflow: hidden;
            border: 2px solid #eef0f4;
        }
        .source-toggle button {
            flex: 1;
            padding: 10px;
            border: none;
            font-family: 'Kanit', sans-serif;
            font-weight: 600;
            font-size: 0.85rem;
            cursor: pointer;
            transition: var(--transition);
            background: #fafbfd;
            color: #888;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }
        .source-toggle button.active {
            background: #1565c0;
            color: white;
        }
        .source-toggle button:not(.active):hover {
            background: #e3f2fd;
            color: #1565c0;
        }

        /* ===== UPLOAD ZONE ===== */
        .upload-zone { 
            border: 2px dashed #1565c0; 
            padding: 30px; 
            text-align: center; 
            border-radius: var(--radius-sm); 
            background: #e3f2fd; 
            transition: var(--transition); 
            cursor: pointer; 
        }
        .upload-zone:hover { background: #bbdefb; border-color: #0d47a1; }
        .upload-zone i { font-size: 3rem; color: #1565c0; margin-bottom: 10px; display: block; }
        .upload-zone p { color: #555; font-weight: 400; }
        .upload-zone .file-selected {
            margin-top: 10px;
            padding: 8px 16px;
            background: white;
            border-radius: 8px;
            display: inline-block;
            font-weight: 500;
            color: #1565c0;
        }

        /* Current file */
        .current-file {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 16px;
            background: #f8f9fc;
            border-radius: var(--radius-sm);
            margin-bottom: 12px;
            border: 1px solid #eef0f4;
            flex-wrap: wrap;
        }
        .current-file .file-icon-display {
            font-size: 2rem;
            width: 50px;
            text-align: center;
        }
        .current-file .file-details {
            flex: 1;
            min-width: 150px;
        }
        .current-file .file-details .file-name-display {
            font-weight: 600;
            color: #1a1a2e;
        }
        .current-file .file-details .file-meta {
            font-size: 0.8rem;
            color: #888;
        }

        /* Link info */
        .link-info {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 16px;
            background: #fff8e1;
            border-radius: var(--radius-sm);
            margin-bottom: 12px;
            border: 1px solid #ffe0b2;
        }
        .link-info i { color: #e65100; font-size: 1.2rem; }
        .link-info .link-url {
            flex: 1;
            color: #1565c0;
            word-break: break-all;
            font-size: 0.9rem;
        }

        /* ===== DELETE SECTION ===== */
        .delete-section {
            margin-top: 25px;
            padding-top: 25px;
            border-top: 2px solid #ffebee;
        }
        .delete-section .btn-danger { font-size: 1rem; padding: 12px 35px; }

        /* ===== ALERT ===== */
        .alert { padding: 16px 22px; border-radius: var(--radius-sm); margin-bottom: 22px; font-weight: 500; display: flex; align-items: center; gap: 12px; border-left: 4px solid; }
        .alert-success { background: #e8f5e9; color: #2e7d32; border-left-color: #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; border-left-color: #c62828; }
        .alert-warning { background: #fff3e0; color: #e65100; border-left-color: #e65100; }
        .alert i { font-size: 1.2rem; }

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

        /* ===== MODAL CRUD ประเภทเอกสาร ===== */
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
        .category-table .btn-sm-cat.btn-delete-cat { background: #c62828; color: white; }
        .category-table .btn-sm-cat.btn-delete-cat:hover { background: #b71c1c; }
        .category-table .btn-sm-cat.btn-save-cat { background: #2e7d32; color: white; }
        .category-table .btn-sm-cat.btn-save-cat:hover { background: #1b5e20; }
        .category-table .btn-sm-cat.btn-cancel-cat { background: #6c757d; color: white; }
        .category-table .btn-sm-cat.btn-cancel-cat:hover { background: #5a6268; }

        /* ===== RESPONSIVE ===== */
        @media (max-width: 992px) {
            .hamburger { display: flex !important; }
            .sidebar { transform: translateX(-100%); }
            .sidebar.open { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 20px; padding-top: 80px; }
            .topbar { padding: 14px 20px; flex-wrap: wrap; gap: 8px; }
            .card { padding: 20px 18px; border-radius: var(--radius-md); }
            .form-row { grid-template-columns: 1fr; gap: 12px; }
            .form-actions .btn { width: 100%; justify-content: center; }
            .upload-zone { padding: 20px; }
            .upload-zone i { font-size: 2rem; }
            table { font-size: 0.82rem; min-width: 600px; }
            table th, table td { padding: 8px 12px; }
            .stats-row { grid-template-columns: 1fr 1fr; }
        }
        @media (max-width: 768px) {
            .hamburger { width: 44px; height: 44px; font-size: 1.5rem; top: 12px; left: 12px; }
            .main-content { padding: 16px; padding-top: 72px; }
            .topbar { padding: 12px 16px; border-radius: var(--radius-sm); }
            .card { padding: 16px 14px; border-radius: var(--radius-sm); margin-bottom: 16px; }
            .form-group { margin-bottom: 14px; }
            .form-group input, .form-group textarea, .form-group select { padding: 10px 14px; font-size: 0.9rem; }
            .upload-zone { padding: 16px; }
            .upload-zone i { font-size: 1.8rem; }
            table { font-size: 0.75rem; min-width: 500px; }
            table th, table td { padding: 6px 10px; }
            .btn-sm { padding: 4px 8px; font-size: 0.65rem; }
            .btn-add { padding: 5px 14px; font-size: 0.75rem; }
            .stats-row { grid-template-columns: 1fr; }
            .category-modal-box { padding: 16px 14px; }
            .category-header { flex-direction: column; align-items: stretch; gap: 8px; }
            .source-toggle button { font-size: 0.75rem; padding: 8px; }
        }
        @media (max-width: 480px) {
            .hamburger { width: 40px; height: 40px; font-size: 1.3rem; top: 10px; left: 10px; }
            .main-content { padding: 12px; padding-top: 64px; }
            .topbar { padding: 10px 12px; border-radius: var(--radius-sm); margin-bottom: 12px; }
            .card { padding: 12px 10px; border-radius: var(--radius-sm); margin-bottom: 12px; }
            .form-group input, .form-group textarea, .form-group select { padding: 8px 12px; font-size: 0.85rem; }
            .upload-zone { padding: 12px; }
            .upload-zone i { font-size: 1.5rem; }
            table { font-size: 0.7rem; min-width: 420px; }
            .btn-sm { padding: 3px 6px; font-size: 0.6rem; }
            .btn { padding: 8px 20px; font-size: 0.85rem; }
        }
        .sidebar::-webkit-scrollbar { width: 4px; }
        .sidebar::-webkit-scrollbar-track { background: transparent; }
        .sidebar::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.2); border-radius: 10px; }
        /* ===== HERO SLIDE : DESIGN TOKENS ===== */
        :root {
            --primary: #0a4c3a;
            --primary-2: #1a7a5a;
            --accent: #f6c445;
            --danger: #d93d3d;
            --danger-2: #ef5350;
            --gray: #eef0f4;
            --muted: #667085;
            --shadow: 0 16px 35px rgba(17, 24, 39, 0.08);
            --border: #ebedf3;
            --white: #ffffff;
        }

        /* ===== HERO SLIDE : POPUP ฟอร์มเพิ่ม/แก้ไขสไลด์ ===== */
        .modal {
            display: none;
            position: fixed;
            z-index: 1100;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            overflow-y: auto;
            opacity: 0;
            transition: opacity 0.3s ease;
        }
        .modal.show {
            display: block;
            opacity: 1;
        }
        .modal.show .modal-content {
            transform: translateY(0) scale(1);
        }
        .modal-content {
            background-color: #fefefe;
            margin: 2% auto;
            padding: 0;
            border-radius: 12px;
            width: 90%;
            max-width: 800px;
            box-shadow: 0 25px 50px rgba(0, 0, 0, 0.3);
            max-height: 90vh;
            overflow-y: auto;
            transform: translateY(-20px);
            transition: transform 0.3s ease;
        }
        .modal.show .modal-content {
            transform: translateY(0);
        }
        .modal-header {
            padding: 20px 24px;
            border-bottom: 1px solid #e5e7eb;
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: linear-gradient(135deg, #0a4c3a 0%, #1a7a5a 100%);
            color: white;
            border-radius: 12px 12px 0 0;
        }
        .modal-header h3 {
            margin: 0;
            font-size: 1.2rem;
        }
        .modal-close {
            background: rgba(255, 255, 255, 0.1);
            border: none;
            color: white;
            width: 32px;
            height: 32px;
            border-radius: 50%;
            cursor: pointer;
            font-size: 1.2rem;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .modal-close:hover {
            background: rgba(255, 255, 255, 0.2);
        }
        .modal-body {
            padding: 24px;
        }

        .modal-footer {
            padding: 20px 24px;
            border-top: 1px solid #e5e7eb;
            display: flex;
            justify-content: flex-end;
            gap: 12px;
            background: #f9fafb;
            border-radius: 0 0 12px 12px;
        }

        /* ===== HERO SLIDE : ตาราง / ฟอร์ม / พรีวิวสไลด์ ===== */
        .thumb {
            width: 100px;
            height: 64px;
            object-fit: cover;
            border-radius: 12px;
            border: 1px solid var(--border);
            background: #f4f5f7;
        }
        .status-pill {
            display: inline-flex;
            align-items: center;
            padding: 5px 10px;
            border-radius: 999px;
            font-size: 0.74rem;
            font-weight: 600;
        }
        .status-active { background: #e8f5e9; color: #2e7d32; }
        .status-inactive { background: #fff0f1; color: #c62828; }
        .row-actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .mini-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            border: none;
            border-radius: 10px;
            padding: 6px 12px;
            font-size: 0.85rem;
            transition: 0.2s ease;
            background: #f8fafc;
            color: #1a4a3a;
        }
        .mini-btn:hover { background: #eef2f1; transform: translateY(-1px); }
        .mini-btn.edit { background: #fef3c7; color: #a16207; }
        .mini-btn.edit:hover { background: #fde68a; }
        .mini-btn.delete { background: #fee2e2; color: #991b1b; }
        .mini-btn.delete:hover { background: #fca5a5; }
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
        .field { margin-bottom: 18px; }
        .field label {
            display: block;
            font-weight: 600;
            margin-bottom: 8px;
            color: #2d2f36;
        }
        .required { color: var(--danger); }
        input, textarea, select {
            width: 100%;
            border: 2px solid var(--border);
            background: #fafbfd;
            border-radius: 12px;
            padding: 12px 14px;
            font-family: 'Kanit', sans-serif;
            font-size: 0.95rem;
            transition: 0.2s ease;
            color: #1a1a2e;
        }
        input:focus, textarea:focus, select:focus {
            outline: none;
            border-color: var(--primary-2);
            box-shadow: 0 0 0 4px rgba(26, 122, 90, 0.08);
            background: white;
        }
        textarea { min-height: 110px; resize: vertical; }
        .field.full { grid-column: 1 / -1; }
        .upload-box {
            background: #f6faf8;
            border: 2.5px dashed #cfe1dc;
            border-radius: 16px;
            padding: 18px;
            text-align: center;
            color: var(--muted);
        }
        .upload-box i { font-size: 2rem; color: var(--primary-2); margin-bottom: 8px; display: block; }
        .preview-box {
            margin-top: 14px;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: #f8fafb;
            padding: 12px;
        }
        .preview-box img {
            display: block;
            max-width: 100%;
            max-height: 220px;
            border-radius: 12px;
            object-fit: cover;
        }

        .meta-note {
            color: var(--muted);
            font-size: 0.8rem;
            margin-top: 6px;
        }
        .empty-box {
            padding: 36px 18px;
            text-align: center;
            color: var(--muted);
            border: 1px dashed var(--border);
            border-radius: 16px;
            background: #fafbfd;
        }

        .preview-panel {
            margin-top: 22px;
            background: linear-gradient(135deg, #f7faf8 0%, #f4f7fb 100%);
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 18px;
        }
        .preview-panel h3 {
            margin: 0 0 14px;
            font-size: 1rem;
            color: #1d2433;
        }
        .preview-slide {
            position: relative;
            min-height: 250px;
            border-radius: 18px;
            overflow: hidden;
            background: linear-gradient(135deg, rgba(16, 58, 45, 0.82), rgba(14, 109, 82, 0.75)), url('https://images.unsplash.com/photo-1576091160550-2173dba999ef?auto=format&fit=crop&w=1200&q=80') center/cover no-repeat;
            box-shadow: inset 0 0 0 1px rgba(255,255,255,0.12);
        }
        .preview-slide .preview-overlay {
            position: absolute;
            inset: 0;
            background: linear-gradient(90deg, rgba(12, 19, 27, 0.72) 0%, rgba(12, 19, 27, 0.24) 40%, rgba(12, 19, 27, 0.15) 100%);
        }
        .preview-content {
            position: relative;
            z-index: 1;
            padding: 26px 24px;
            color: white;
            max-width: 82%;
        }
        .preview-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(246, 196, 69, 0.18);
            border: 1px solid rgba(246, 196, 69, 0.4);
            color: #fef3c7;
            padding: 7px 12px;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 600;
            margin-bottom: 10px;
        }
        .preview-slide h4 {
            margin: 0;
            font-size: clamp(1.3rem, 2vw, 2.2rem);
            line-height: 1.2;
        }
        .preview-slide h4 .highlight { color: #f6c445; }
        .preview-slide p {
            margin: 10px 0 14px;
            font-size: 0.96rem;
            line-height: 1.6;
            color: rgba(255,255,255,0.9);
        }
        .preview-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 18px;
        }
        .preview-actions .chip {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px 14px;
            border-radius: 999px;
            font-size: 0.82rem;
            font-weight: 600;
            border: 1px solid rgba(255,255,255,0.25);
            background: rgba(255,255,255,0.12);
            color: white;
        }
        .preview-actions .chip.primary {
            background: linear-gradient(135deg, #f6c445, #f59e0b);
            border-color: transparent;
            color: #0f172a;
        }
        .section-label {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 8px 0 16px;
            padding: 10px 12px;
            border-radius: 12px;
            background: #f4f7f9;
            color: #3b4450;
            font-weight: 600;
            border: 1px solid var(--border);
        }

        @media (max-width: 992px) {
            .form-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 560px) {
            .form-grid { grid-template-columns: 1fr; }
            .preview-slide { min-height: 240px; }
        }
    </style>
<link rel="stylesheet" href="<?php echo BASE_PATH; ?>/assets/css/admin-lte.css?v=1">
</head>
<body>
    <!-- ===== HAMBURGER ===== -->
    <button class="hamburger" id="hamburgerBtn" aria-label="เปิดเมนู">
        <i class="fas fa-bars"></i>
    </button>
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <div class="admin-wrapper">
        <!-- ===== SIDEBAR ===== -->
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
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_heroslide.php" class="menu-red active"><i class="fas fa-sliders-h"></i> จัดการ Hero Slideshow</a></li>
                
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

        <!-- ===== MAIN CONTENT ===== -->
        <main class="main-content">
            <!-- ===== TOPBAR ===== -->
            <div class="topbar">
                <div class="page-title"><button type="button" class="lte-push" id="ltePushBtn" aria-label="ยุบ/ขยายเมนู" title="ยุบ/ขยายเมนู"><i class="fas fa-bars"></i></button>
                    <i class="fas fa-sliders-h"></i>
                    <h2>
                        <?php
                        if ($is_edit) {
                            echo 'แก้ไขสไลด์';
                        } elseif ($open_modal && $action === 'add') {
                            echo 'เพิ่มสไลด์ใหม่';
                        } else {
                            echo 'จัดการ Hero Slideshow';
                        }
                        ?>
                    </h2>
                </div>
                <div class="user-info">
                    <span class="user-name">สวัสดี, <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'Admin', ENT_QUOTES, 'UTF-8'); ?></span>
                    <div class="avatar" id="avatarBtn"><?php echo htmlspecialchars(mb_substr($_SESSION['user_name'] ?? 'A', 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
            </div>

            <!-- ===== BREADCRUMB ===== -->
            <div class="breadcrumb">
                <a href="<?php echo BASE_PATH; ?>/index.php"><i class="fas fa-home"></i> หน้าแรก</a>
                <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                <?php if ($is_edit): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_heroslide.php">จัดการ Hero Slideshow</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>แก้ไขสไลด์</span>
                <?php else: ?>
                    <span>จัดการ Hero Slideshow</span>
                <?php endif; ?>
            </div>

            <!-- ===== ALERT MESSAGE ===== -->
            <?php if (!empty($message)): ?>
                <div class="alert alert-<?php echo $message_type === 'error' ? 'error' : 'success'; ?>">
                    <i class="fas fa-<?php echo $message_type === 'error' ? 'exclamation-circle' : 'check-circle'; ?>"></i>
                    <span><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endif; ?>

            <!-- ===== STATS CARDS ===== -->
            <div class="stats-row">
                <div class="stat-card">
                    <div class="stat-icon blue"><i class="fas fa-images"></i></div>
                    <div class="stat-info">
                        <div class="stat-number"><?php echo count($slides); ?></div>
                        <div class="stat-label">สไลด์ทั้งหมด</div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon green"><i class="fas fa-eye"></i></div>
                    <div class="stat-info">
                        <div class="stat-number"><?php echo $active_slides; ?></div>
                        <div class="stat-label">กำลังแสดง</div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon orange"><i class="fas fa-eye-slash"></i></div>
                    <div class="stat-info">
                        <div class="stat-number"><?php echo $inactive_slides; ?></div>
                        <div class="stat-label">ซ่อนอยู่</div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon blue"><i class="fas fa-database"></i></div>
                    <div class="stat-info">
                        <div class="stat-number"><?php echo !empty($slides) ? 'พร้อม' : 'ว่าง'; ?></div>
                        <div class="stat-label">สถานะระบบ</div>
                    </div>
                </div>
            </div>

            <!-- ===== SLIDE TABLE ===== -->
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-list"></i> รายการสไลด์ทั้งหมด</h3>
                    <div style="display:flex; gap:8px; flex-wrap:wrap;">
                        <a href="<?php echo BASE_PATH; ?>/main.php#heroSlider" target="_blank" rel="noopener noreferrer" class="btn-add" style="background:linear-gradient(135deg,#1565c0,#1e88e5);"><i class="fas fa-eye"></i> ดูหน้าเว็บจริง</a>
                        <button type="button" class="btn-add" id="openSlideFormBtn"><i class="fas fa-plus"></i> เพิ่มสไลด์</button>
                    </div>
                </div>

                <?php if (!empty($slides)): ?>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th style="width:70px;">ID</th>
                                    <th style="width:130px;">ภาพ</th>
                                    <th>หัวเรื่อง</th>
                                    <th>Badge</th>
                                    <th style="width:110px;">สถานะ</th>
                                    <th style="width:90px;">ลำดับ</th>
                                    <th style="width:240px; min-width:210px;">จัดการ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($slides as $slide): ?>
                                    <tr>
                                        <td><?php echo (int)$slide['id']; ?></td>
                                        <td>
                                            <img class="thumb" src="<?php echo htmlspecialchars($slide['image_path'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($slide['title'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                                        </td>
                                        <td>
                                            <strong><?php echo htmlspecialchars($slide['title'] ?? '', ENT_QUOTES, 'UTF-8'); ?></strong>
                                            <?php if (!empty($slide['highlight'])): ?>
                                                <br><small style="color:#888;"><?php echo htmlspecialchars($slide['highlight'], ENT_QUOTES, 'UTF-8'); ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo htmlspecialchars($slide['badge'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td>
                                            <span class="status-badge <?php echo $slide['status'] === 'active' ? 'status-published' : 'status-draft'; ?>">
                                                <?php echo $slide['status'] === 'active' ? 'แสดง' : 'ซ่อน'; ?>
                                            </span>
                                        </td>
                                        <td><?php echo (int)($slide['sort_order'] ?? 0); ?></td>
                                        <td>
                                            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                                                <a class="btn-sm btn-view" href="../../main.php#heroSlider" target="_blank" rel="noopener noreferrer"><i class="fas fa-eye"></i> ดู</a>
                                                <a class="btn-sm btn-edit" href="<?php echo BASE_PATH; ?>/page/admin/admin_heroslide.php?action=edit&id=<?php echo (int)$slide['id']; ?>"><i class="fas fa-edit"></i> แก้ไข</a>
                                                <a class="btn-sm btn-delete delete-slide" href="<?php echo BASE_PATH; ?>/page/admin/admin_heroslide.php?action=delete&id=<?php echo (int)$slide['id']; ?>" data-title="<?php echo htmlspecialchars($slide['title'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"><i class="fas fa-trash"></i> ลบ</a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty-box">
                        <i class="fas fa-photo-film" style="font-size: 2rem; margin-bottom: 10px; display: block;"></i>
                        ยังไม่มีสไลด์ในระบบ กรุณาเพิ่มสไลด์แรก
                    </div>
                <?php endif; ?>
            </div>
            <!-- Slide Form : ฟอร์มเพิ่ม/แก้ไขสไลด์ -->
            <div class="card hero-form-card" id="heroFormCard">
                <div class="card-header">
                    <h3><i class="fas fa-pen-to-square"></i> <?php echo $is_edit ? 'แก้ไขสไลด์' : 'เพิ่มสไลด์ใหม่'; ?></h3>
                    <a class="btn btn-secondary btn-sm" href="<?php echo BASE_PATH; ?>/page/admin/admin_heroslide.php"><i class="fas fa-arrow-left"></i> กลับสู่รายการ</a>
                </div>
                <form method="post" action="<?php echo BASE_PATH; ?>/page/admin/admin_heroslide.php" enctype="multipart/form-data" id="heroForm">
                    <div class="card-body">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="mode" id="heroFormMode" value="<?php echo $is_edit ? 'edit' : 'add'; ?>">
                        <input type="hidden" name="slide_id" id="heroFormSlideId" value="<?php echo $is_edit ? (int)$editing_id : ''; ?>">
                        <div class="section-label"><i class="fas fa-info-circle"></i> ข้อมูลหลักของสไลด์</div>

                            <div class="form-grid">
                                <div class="field">
                                    <label>หัวเรื่อง <span class="required">*</span></label>
                                    <input type="text" name="title" required value="<?php echo htmlspecialchars(heroField('title'), ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น ยกระดับคุณภาพชีวิตด้วยการดูแลสุขภาพที่ดีที่สุด">
                                </div>
                                <div class="field">
                                    <label>Highlight</label>
                                    <input type="text" name="highlight" value="<?php echo htmlspecialchars(heroField('highlight'), ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น ด้วยการดูแลสุขภาพ">
                                </div>

                                <div class="field">
                                    <label>Badge</label>
                                    <input type="text" name="badge" value="<?php echo htmlspecialchars(heroField('badge'), ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น บริการระดับแนวหน้า">
                                </div>
                                <div class="field">
                                    <label>ลำดับการแสดง</label>
                                    <input type="number" name="sort_order" value="<?php echo htmlspecialchars(heroField('sort_order', '0'), ENT_QUOTES, 'UTF-8'); ?>" min="0">
                                </div>

                                <div class="field full">
                                    <label>รายละเอียด</label>
                                    <textarea name="description" placeholder="พิมพ์ข้อความสรุปด้านบนสไลด์"><?php echo htmlspecialchars(heroField('description'), ENT_QUOTES, 'UTF-8'); ?></textarea>
                                </div>

                                <div class="field">
                                    <label>ปุ่มหลัก</label>
                                    <input type="text" name="primary_text" value="<?php echo htmlspecialchars(heroField('primary_text'), ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น นัดหมายออนไลน์">
                                </div>
                                <div class="field">
                                    <label>ลิงก์ปุ่มหลัก</label>
                                    <input type="text" name="primary_link" value="<?php echo htmlspecialchars(heroField('primary_link', '#'), ENT_QUOTES, 'UTF-8'); ?>" placeholder="# หรือ https://...">
                                </div>

                                <div class="field">
                                    <label>ปุ่มรอง</label>
                                    <input type="text" name="secondary_text" value="<?php echo htmlspecialchars(heroField('secondary_text'), ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น ค้นหาสถานบริการ">
                                </div>
                                <div class="field">
                                    <label>ลิงก์ปุ่มรอง</label>
                                    <input type="text" name="secondary_link" value="<?php echo htmlspecialchars(heroField('secondary_link', '#'), ENT_QUOTES, 'UTF-8'); ?>" placeholder="# หรือ https://...">
                                </div>

                                <div class="field">
                                    <label>สถานะ</label>
                                    <select name="status">
                                        <option value="active" <?php echo heroField('status', 'active') === 'active' ? 'selected' : ''; ?>>แสดง</option>
                                        <option value="inactive" <?php echo heroField('status', 'active') === 'inactive' ? 'selected' : ''; ?>>ซ่อน</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label>ข้อมูลสถิติ (JSON)</label>
                                    <input type="text" name="stats_json" value="<?php echo htmlspecialchars(heroField('stats_json'), ENT_QUOTES, 'UTF-8'); ?>" placeholder='[{"value":"11+","label":"รพ.สต."}]'>
                                </div>

                                <div class="field full">
                                    <label>ภาพสไลด์ <?php echo $is_edit ? '' : '<span class="required">*</span>'; ?>
                                        <?php if ($is_edit): ?>
                                            <span style="font-weight:400; color:#888; font-size:0.8rem;">(ไม่เลือกภาพใหม่ = ใช้ภาพเดิม)</span>
                                        <?php endif; ?>
                                    </label>
                                    <div class="upload-box" id="heroUploadBox">
                                        <i class="fas fa-cloud-upload-alt"></i>
                                        <div>เลือกรูปภาพ JPG, PNG, GIF, WEBP</div>
                                        <div class="meta-note">หากไม่ต้องการอัปโหลดใหม่ ให้ใช้ URL ภาพด้านล่าง</div>
                                        <input type="file" name="image" id="heroImageInput" accept="image/*" style="margin-top: 12px; width: 100%;">
                                    </div>
                                    <div class="meta-note" id="heroCurrentImageNote">รูปภาพเดิม: <?php echo htmlspecialchars($current_image !== '' ? $current_image : 'ยังไม่มีภาพ', ENT_QUOTES, 'UTF-8'); ?></div>
                                </div>

                                <div class="field full">
                                    <label>URL ภาพ (ถ้าต้องการใช้ภาพจากภายนอก)</label>
                                    <input type="text" name="image_path" value="<?php echo htmlspecialchars(heroField('image_path'), ENT_QUOTES, 'UTF-8'); ?>" placeholder="https://example.com/image.jpg">
                                </div>

                                <div class="field full" id="heroCurrentImagePreview"<?php echo $current_image === '' ? ' style="display: none;"' : ''; ?>>
                                    <label>ภาพปัจจุบัน</label>
                                    <div class="preview-box">
                                        <img src="<?php echo htmlspecialchars($current_image, ENT_QUOTES, 'UTF-8'); ?>" alt="preview">
                                    </div>
                                </div>
                            </div>

                        <div class="preview-panel">
                            <h3><i class="fas fa-eye"></i> ตัวอย่างสไลด์แบบ real-time</h3>
                            <div class="preview-slide" id="livePreviewSlide">
                                <div class="preview-overlay"></div>
                                <div class="preview-content">
                                    <span class="preview-badge" id="liveBadge"><i class="fas fa-star"></i> <?php echo htmlspecialchars(heroField('badge', 'บริการระดับแนวหน้า'), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <h4 id="liveTitle"><?php echo htmlspecialchars(heroField('title', 'ยกระดับคุณภาพชีวิต'), ENT_QUOTES, 'UTF-8'); ?><span class="highlight" id="liveHighlight"><?php echo heroField('highlight') !== '' ? ' ' . htmlspecialchars(heroField('highlight'), ENT_QUOTES, 'UTF-8') : ''; ?></span></h4>
                                    <p id="liveDescription"><?php echo htmlspecialchars(heroField('description', 'สำนักงานสาธารณสุขอำเภอเทพา อ.เทพา จ.สงขลา'), ENT_QUOTES, 'UTF-8'); ?></p>
                                    <div class="preview-actions">
                                        <span class="chip primary" id="livePrimary"><?php echo htmlspecialchars(heroField('primary_text', 'นัดหมายออนไลน์'), ENT_QUOTES, 'UTF-8'); ?></span>
                                        <span class="chip" id="liveSecondary"><?php echo htmlspecialchars(heroField('secondary_text', 'ค้นหาสถานบริการ'), ENT_QUOTES, 'UTF-8'); ?></span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card-footer">
                        <button type="button" class="btn btn-secondary" id="heroFormCancel"><i class="fas fa-xmark"></i> ยกเลิก</button>
                        <button type="submit" class="btn btn-primary" id="heroFormSubmit">
                            <i class="fas fa-save"></i> <?php echo $is_edit ? 'บันทึกการแก้ไข' : 'บันทึกสไลด์'; ?>
                        </button>
                    </div>
                </form>
            </div>
        </main>
    </div><!-- /.admin-wrapper -->
    <script>
// ===== ADMIN SHELL : SIDEBAR TOGGLE =====
        document.addEventListener('DOMContentLoaded', function () {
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

            if (hamburgerBtn && sidebar && overlay) {
                hamburgerBtn.addEventListener('click', function (e) {
                    e.stopPropagation();
                    toggleSidebar();
                });

                if (avatarBtn && window.innerWidth <= 992) {
                    avatarBtn.addEventListener('click', function (e) {
                        e.stopPropagation();
                        if (!isSidebarOpen) toggleSidebar();
                    });
                }

                overlay.addEventListener('click', function () {
                    if (isSidebarOpen) toggleSidebar();
                });

                document.querySelectorAll('.sidebar-menu a, .sidebar-footer a').forEach(function (link) {
                    link.addEventListener('click', function () {
                        if (window.innerWidth <= 992 && isSidebarOpen) toggleSidebar();
                    });
                });

                let resizeTimeout;
                window.addEventListener('resize', function () {
                    clearTimeout(resizeTimeout);
                    resizeTimeout = setTimeout(function () {
                        if (window.innerWidth > 992 && isSidebarOpen) toggleSidebar();
                    }, 300);
                });

                document.addEventListener('click', function (e) {
                    if (window.innerWidth <= 992 && isSidebarOpen) {
                        if (!sidebar.contains(e.target) && !hamburgerBtn.contains(e.target)) {
                            toggleSidebar();
                        }
                    }
                });
            }
        });
        (function () {
            'use strict';

            const baseUrl = '<?php echo BASE_PATH; ?>';
            const listUrl = baseUrl + '/page/admin/admin_heroslide.php?action=list';

            const modal = document.getElementById('slideFormModal');
            const form = document.getElementById('heroForm');
            if (!modal || !form) return;

            const formTitle = document.getElementById('slideFormTitle');
            const submitBtn = document.getElementById('slideFormSubmit');
            const modeInput = document.getElementById('heroFormMode');
            const idInput = document.getElementById('heroFormSlideId');
            const uploadBox = document.getElementById('heroUploadBox');
            const fileInput = document.getElementById('heroImageInput');
            const currentImageNote = document.getElementById('heroCurrentImageNote');
            const currentImagePreview = document.getElementById('heroCurrentImagePreview');
            const openBtn = document.getElementById('openSlideFormBtn');
            const closeBtn = document.getElementById('slideFormClose');
            const cancelBtn = document.getElementById('slideFormCancel');

            const TITLE_ADD = '<i class="fas fa-plus-circle"></i> เพิ่มสไลด์ใหม่';
            const TITLE_EDIT = '<i class="fas fa-pen-to-square"></i> แก้ไขสไลด์';
            const BTN_ADD = '<i class="fas fa-save"></i> บันทึกสไลด์';
            const BTN_EDIT = '<i class="fas fa-save"></i> บันทึกการแก้ไข';
            const NOTE_NONE = 'รูปภาพเดิม: ยังไม่มีภาพ';
            const FALLBACK_IMAGE = 'https://images.unsplash.com/photo-1576091160550-2173dba999ef?auto=format&fit=crop&w=1200&q=80';

            // popup ถูกเปิดอัตโนมัติจาก PHP (โหมดแก้ไข หรือกลับมาจากการบันทึกที่ไม่สำเร็จ)
            let autoOpened = <?php echo $open_modal ? 'true' : 'false'; ?>;

            const refs = {
                badge: form.querySelector('[name="badge"]'),
                title: form.querySelector('[name="title"]'),
                highlight: form.querySelector('[name="highlight"]'),
                description: form.querySelector('[name="description"]'),
                primaryText: form.querySelector('[name="primary_text"]'),
                secondaryText: form.querySelector('[name="secondary_text"]'),
                imageUrl: form.querySelector('[name="image_path"]'),
                imageFile: fileInput
            };

            const preview = {
                badge: document.getElementById('liveBadge'),
                title: document.getElementById('liveTitle'),
                highlight: document.getElementById('liveHighlight'),
                description: document.getElementById('liveDescription'),
                primary: document.getElementById('livePrimary'),
                secondary: document.getElementById('liveSecondary'),
                slide: document.getElementById('livePreviewSlide')
            };

            const escapeHtml = function (value) {
                return String(value === null || value === undefined ? '' : value).replace(/[&<>"']/g, function (ch) {
                    return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
                });
            };

            const setPreviewImage = function (url) {
                preview.slide.style.backgroundImage = "linear-gradient(135deg, rgba(16, 58, 45, 0.82), rgba(14, 109, 82, 0.75)), url('" + (url || FALLBACK_IMAGE) + "')";
            };

            const syncPreview = function () {
                const badge = (refs.badge && refs.badge.value.trim()) || 'บริการระดับแนวหน้า';
                const title = (refs.title && refs.title.value.trim()) || 'ยกระดับคุณภาพชีวิต';
                const highlight = (refs.highlight && refs.highlight.value.trim()) || '';
                const description = (refs.description && refs.description.value.trim()) || 'สำนักงานสาธารณสุขอำเภอเทพา อ.เทพา จ.สงขลา';
                const primary = (refs.primaryText && refs.primaryText.value.trim()) || 'นัดหมายออนไลน์';
                const secondary = (refs.secondaryText && refs.secondaryText.value.trim()) || 'ค้นหาสถานบริการ';
                const imageUrl = (refs.imageUrl && refs.imageUrl.value.trim()) || FALLBACK_IMAGE;

                preview.badge.innerHTML = '<i class="fas fa-star"></i> ' + escapeHtml(badge);
                preview.title.innerHTML = escapeHtml(title) + (highlight ? ' <span class="highlight">' + escapeHtml(highlight) + '</span>' : '');
                preview.description.textContent = description;
                preview.primary.textContent = primary;
                preview.secondary.textContent = secondary;
                setPreviewImage(imageUrl);
            };

            Object.keys(refs).forEach(function (key) {
                const input = refs[key];
                if (input) {
                    input.addEventListener('input', syncPreview);
                    input.addEventListener('change', syncPreview);
                }
            });

            if (fileInput) {
                fileInput.addEventListener('change', function () {
                    if (this.files && this.files[0]) {
                        setPreviewImage(URL.createObjectURL(this.files[0]));
                    }
                });
            }

            if (uploadBox && fileInput) {
                uploadBox.addEventListener('click', function (e) {
                    if (e.target !== fileInput) {
                        fileInput.click();
                    }
                });
            }
            // ===== เปิด / ปิด popup ฟอร์ม =====
            const showModal = function () {
                modal.classList.add('show');
                modal.setAttribute('aria-hidden', 'false');
                document.body.style.overflow = 'hidden';
                syncPreview();
            };

            const hideModal = function () {
                modal.classList.remove('show');
                modal.setAttribute('aria-hidden', 'true');
                document.body.style.overflow = '';
            };

            const resetToAddMode = function () {
                ['title', 'badge', 'highlight', 'description', 'primary_text', 'secondary_text', 'image_url', 'stats_json'].forEach(function (name) {
                    const el = form.querySelector('[name="' + name + '"]');
                    if (el) { el.value = ''; }
                });
                ['primary_link', 'secondary_link'].forEach(function (name) {
                    const el = form.querySelector('[name="' + name + '"]');
                    if (el) { el.value = '#'; }
                });
                const sortEl = form.querySelector('[name="sort_order"]');
                if (sortEl) { sortEl.value = '0'; }
                const statusEl = form.querySelector('[name="status"]');
                if (statusEl) { statusEl.value = 'active'; }
                if (fileInput) { fileInput.value = ''; }
                if (modeInput) { modeInput.value = 'add'; }
                if (idInput) { idInput.value = ''; }
                if (formTitle) { formTitle.innerHTML = TITLE_ADD; }
                if (submitBtn) { submitBtn.innerHTML = BTN_ADD; }
                if (currentImageNote) { currentImageNote.textContent = NOTE_NONE; }
                if (currentImagePreview) { currentImagePreview.style.display = 'none'; }
                syncPreview();
            };

            const openSlideForm = function (mode) {
                delete form.dataset.confirmed;
                if (mode === 'add') {
                    resetToAddMode();
                } else {
                    if (formTitle) { formTitle.innerHTML = TITLE_EDIT; }
                    if (submitBtn) { submitBtn.innerHTML = BTN_EDIT; }
                }
                showModal();
                if (refs.title) { refs.title.focus(); }
            };

            const closeSlideForm = function () {
                hideModal();
                // ถ้า popup ถูกเปิดอัตโนมัติ (โหมดแก้ไข / กลับจาก error) ให้กลับไปหน้ารายการเพื่อรีเฟรชข้อมูล
                if (autoOpened) {
                    autoOpened = false;
                    window.location.href = listUrl;
                }
            };

            if (openBtn) {
                openBtn.addEventListener('click', function () { openSlideForm('add'); });
            }
            if (closeBtn) { closeBtn.addEventListener('click', closeSlideForm); }
            if (cancelBtn) { cancelBtn.addEventListener('click', closeSlideForm); }
            modal.addEventListener('click', function (e) {
                if (e.target === modal) { closeSlideForm(); }
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && modal.classList.contains('show')) { closeSlideForm(); }
            });
// ===== ยืนยันการบันทึกข้อมูลด้วย SweetAlert2 =====
            form.addEventListener('submit', function (e) {
                // ยืนยันแล้ว: ปล่อยให้ submit ทำงานจริง
                if (form.dataset.confirmed === '1') { return; }

                e.preventDefault();

                if (typeof form.checkValidity === 'function' && !form.checkValidity()) {
                    form.reportValidity();
                    return;
                }

                const titleValue = refs.title ? refs.title.value.trim() : '';
                if (!titleValue) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'ข้อมูลไม่ครบถ้วน',
                        text: 'กรุณากรอกหัวเรื่องสไลด์',
                        confirmButtonColor: '#0a4c3a',
                        confirmButtonText: 'ตกลง'
                    }).then(function () {
                        if (refs.title) { refs.title.focus(); }
                    });
                    return;
                }

                const isEdit = !!(modeInput && modeInput.value === 'edit');

                Swal.fire({
                    title: isEdit ? 'ยืนยันการแก้ไขข้อมูล?' : 'ยืนยันการบันทึกข้อมูล?',
                    html: 'ต้องการบันทึกสไลด์ <strong>"' + escapeHtml(titleValue) + '"</strong> หรือไม่?',
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonColor: '#0a4c3a',
                    cancelButtonColor: '#6b7280',
                    confirmButtonText: 'ใช่, บันทึกเลย!',
                    cancelButtonText: 'ยกเลิก',
                    reverseButtons: true,
                    focusCancel: true
                }).then(function (result) {
                    if (!result.isConfirmed) { return; }

                    form.dataset.confirmed = '1';
                    if (submitBtn) {
                        submitBtn.disabled = true;
                        submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> กำลังบันทึก...';
                    }

                    Swal.fire({
                        title: 'กำลังบันทึกข้อมูล...',
                        allowOutsideClick: false,
                        allowEscapeKey: false,
                        showConfirmButton: false,
                        didOpen: function () { Swal.showLoading(); }
                    });

                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit();
                    } else {
                        form.submit();
                    }
                });
            });
            // ===== ลบสไลด์ (ยืนยันด้วย SweetAlert2) =====
            document.querySelectorAll('.delete-slide').forEach(function (link) {
                link.addEventListener('click', function (e) {
                    e.preventDefault();
                    const href = this.getAttribute('href');
                    const slideTitle = this.getAttribute('data-title') || '';

                    Swal.fire({
                        title: 'ยืนยันการลบข้อมูล?',
                        html: 'ต้องการลบสไลด์ <strong>"' + escapeHtml(slideTitle) + '"</strong> หรือไม่?<br><small>การดำเนินการนี้ไม่สามารถกู้คืนได้</small>',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonColor: '#c62828',
                        cancelButtonColor: '#6b7280',
                        confirmButtonText: 'ใช่, ลบเลย!',
                        cancelButtonText: 'ยกเลิก',
                        reverseButtons: true
                    }).then(function (result) {
                        if (result.isConfirmed) {
                            window.location.href = href;
                        }
                    });
                });
            });

            // ===== แจ้งผลหลังบันทึก/ลบข้อมูลสำเร็จ แล้ว redirect + รีเฟรชหน้าจอ =====
            <?php if (!empty($just_saved)): ?>
            Swal.fire({
                icon: 'success',
                title: 'บันทึกข้อมูลสำเร็จ',
                text: <?php echo json_encode($message !== '' ? $message : 'บันทึกข้อมูลเรียบร้อยแล้ว', JSON_UNESCAPED_UNICODE); ?>,
                confirmButtonColor: '#0a4c3a',
                confirmButtonText: 'ตกลง',
                allowOutsideClick: false
            }).then(function () {
                // redirect ไปที่ admin_heroslide.php และรีเฟรชหน้าจอเพื่อแสดงข้อมูลล่าสุด
                window.location.replace(listUrl + '&r=' + Date.now());
            });
            <?php elseif ($message_type === 'error' && $message !== ''): ?>
            Swal.fire({
                icon: 'error',
                title: 'ไม่สามารถบันทึกข้อมูลได้',
                text: <?php echo json_encode(strip_tags($message), JSON_UNESCAPED_UNICODE); ?>,
                confirmButtonColor: '#c62828',
                confirmButtonText: 'ตกลง'
            });
            <?php endif; ?>

            // เปิด popup ฟอร์มอัตโนมัติ (โหมดแก้ไข หรือกลับมาจากการบันทึกที่ผิดพลาด)
            if (autoOpened) {
                openSlideForm(modeInput && modeInput.value === 'edit' ? 'edit' : 'add');
            }

            syncPreview();
        })();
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
