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
define('UPLOAD_DIR_EVENT', 'img/events/');
$upload_path = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . UPLOAD_DIR_EVENT;
if (!is_dir($upload_path)) {
    mkdir($upload_path, 0755, true);
}

// ตัวแปรข้อความ
$message = '';
$message_type = '';

// ============================================================
// ฟังก์ชันอัปโหลดไฟล์
// ============================================================
function uploadEventAttachments($pdo, $event_id, $files) {
    global $upload_path;
    $allowed_ext = ['jpg','jpeg','png','gif','pdf','doc','docx','xls','xlsx','ppt','pptx','zip','rar','txt','mp4','mp3','webm','avi','mov'];
    $max_size = 10 * 1024 * 1024;
    $uploaded = [];
    $errors = [];

    if (!isset($files['tmp_name']) || !is_array($files['tmp_name'])) {
        return ['success' => false, 'errors' => ['ไม่มีไฟล์ให้อัปโหลด']];
    }

    foreach ($files['tmp_name'] as $key => $tmp_name) {
        if ($files['error'][$key] !== UPLOAD_ERR_OK) continue;

        $original_name = basename($files['name'][$key]);
        $file_size = $files['size'][$key];
        $file_tmp = $tmp_name;
        $ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));

        if ($file_size > $max_size) {
            $errors[] = "ไฟล์ {$original_name} มีขนาดเกิน 10MB";
            continue;
        }
        if (!in_array($ext, $allowed_ext)) {
            $errors[] = "ไฟล์ {$original_name} เป็นนามสกุลที่ไม่รองรับ";
            continue;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file_tmp);
        finfo_close($finfo);
        $allowed_mime = ['image/jpeg','image/png','image/gif','application/pdf','application/msword','application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/vnd.ms-excel','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/vnd.ms-powerpoint','application/vnd.openxmlformats-officedocument.presentationml.presentation','application/zip','application/x-rar-compressed','text/plain','video/mp4','video/mpeg','video/quicktime','audio/mpeg','audio/mp3'];
        if (!in_array($mime, $allowed_mime)) {
            $errors[] = "ไฟล์ {$original_name} เป็นประเภทไฟล์ที่ไม่ปลอดภัย";
            continue;
        }

        $new_filename = uniqid() . '.' . $ext;
        $target_file = $upload_path . $new_filename;
        if (!move_uploaded_file($file_tmp, $target_file)) {
            $errors[] = "ไม่สามารถย้ายไฟล์ {$original_name}";
            continue;
        }

        $is_image = (strpos($mime, 'image/') === 0) ? 1 : 0;
        $file_path = UPLOAD_DIR_EVENT . $new_filename;
        try {
            $stmt = $pdo->prepare("INSERT INTO web_event_attachments (event_id, filename, original_name, file_path, file_type, file_size, is_image) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$event_id, $new_filename, $original_name, $file_path, $mime, $file_size, $is_image]);
            $uploaded[] = $original_name;
        } catch (PDOException $e) {
            if (file_exists($target_file)) unlink($target_file);
            $errors[] = "เกิดข้อผิดพลาดในการบันทึกข้อมูลไฟล์ {$original_name}";
        }
    }
    return ['success' => empty($errors), 'uploaded' => $uploaded, 'errors' => $errors];
}

// ============================================================
// ฟังก์ชันดึงหมวดหมู่กิจกรรม
// ============================================================
function getEventCategories($pdo) {
    try {
        $stmt = $pdo->query("SELECT id, name FROM web_event_category WHERE status = 'active' ORDER BY sort_order, name");
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

// ============================================================
// CRUD ประเภทกิจกรรม
// ============================================================

// เพิ่มประเภทกิจกรรม
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_category') {
    $category_name = trim($_POST['category_name'] ?? '');
    if (empty($category_name)) {
        $message = 'กรุณากรอกชื่อประเภทกิจกรรม';
        $message_type = 'error';
    } else {
        try {
            $stmt = $pdo->prepare("INSERT INTO web_event_category (name, status, sort_order) VALUES (?, 'active', 0)");
            $stmt->execute([$category_name]);
            $message = 'เพิ่มประเภทกิจกรรมสำเร็จ';
            $message_type = 'success';
        } catch (PDOException $e) {
            $message = 'เกิดข้อผิดพลาด: ' . $e->getMessage();
            $message_type = 'error';
        }
    }
    $_SESSION['category_message'] = $message;
    $_SESSION['category_message_type'] = $message_type;
    header('Location: ' . BASE_PATH . '/page/admin/admin_event.php?action=' . $action . '&id=' . $id . '&cat_msg=1');
    exit;
}

// แก้ไขประเภทกิจกรรม
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_category') {
    $category_id = intval($_POST['category_id'] ?? 0);
    $category_name = trim($_POST['category_name'] ?? '');
    if ($category_id <= 0 || empty($category_name)) {
        $message = 'ข้อมูลไม่ถูกต้อง';
        $message_type = 'error';
    } else {
        try {
            $stmt = $pdo->prepare("UPDATE web_event_category SET name = ? WHERE id = ?");
            $stmt->execute([$category_name, $category_id]);
            $message = 'แก้ไขประเภทกิจกรรมสำเร็จ';
            $message_type = 'success';
        } catch (PDOException $e) {
            $message = 'เกิดข้อผิดพลาด: ' . $e->getMessage();
            $message_type = 'error';
        }
    }
    $_SESSION['category_message'] = $message;
    $_SESSION['category_message_type'] = $message_type;
    header('Location: ' . BASE_PATH . '/page/admin/admin_event.php?action=' . $action . '&id=' . $id . '&cat_msg=1');
    exit;
}

// ลบประเภทกิจกรรม
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_category') {
    $category_id = intval($_POST['category_id'] ?? 0);
    if ($category_id <= 0) {
        $message = 'ข้อมูลไม่ถูกต้อง';
        $message_type = 'error';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM web_events WHERE category_id = ?");
            $stmt->execute([$category_id]);
            $count = $stmt->fetchColumn();
            if ($count > 0) {
                $message = 'ไม่สามารถลบได้ เนื่องจากมีกิจกรรมที่ใช้หมวดหมู่นี้อยู่ ' . $count . ' รายการ';
                $message_type = 'error';
            } else {
                $stmt = $pdo->prepare("DELETE FROM web_event_category WHERE id = ?");
                $stmt->execute([$category_id]);
                $message = 'ลบประเภทกิจกรรมสำเร็จ';
                $message_type = 'success';
            }
        } catch (PDOException $e) {
            $message = 'เกิดข้อผิดพลาด: ' . $e->getMessage();
            $message_type = 'error';
        }
    }
    $_SESSION['category_message'] = $message;
    $_SESSION['category_message_type'] = $message_type;
    header('Location: ' . BASE_PATH . '/page/admin/admin_event.php?action=' . $action . '&id=' . $id . '&cat_msg=1');
    exit;
}

// ============================================================
// จัดการ Session message สำหรับประเภทกิจกรรม
// ============================================================
if (isset($_SESSION['category_message']) && isset($_GET['cat_msg'])) {
    $message = $_SESSION['category_message'];
    $message_type = $_SESSION['category_message_type'] ?? 'success';
    unset($_SESSION['category_message']);
    unset($_SESSION['category_message_type']);
}

// ============================================================
// รับค่า action
// ============================================================
$action = isset($_GET['action']) ? $_GET['action'] : 'list';
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

// ============================================================
// จัดการ Action: PUBLISH
// ============================================================
if ($action === 'publish' && $id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT status FROM web_events WHERE id = ?");
        $stmt->execute([$id]);
        $current_status = $stmt->fetchColumn();
        
        if ($current_status === 'published') {
            $message = 'กิจกรรมนี้เผยแพร่แล้ว';
            $message_type = 'warning';
        } else {
            $stmt = $pdo->prepare("UPDATE web_events SET status = 'published' WHERE id = ?");
            $stmt->execute([$id]);
            $message = 'เผยแพร่กิจกรรมสำเร็จ';
            $message_type = 'success';
        }
    } catch (PDOException $e) {
        error_log('Publish event error: ' . $e->getMessage());
        $message = 'เกิดข้อผิดพลาดในการเผยแพร่กิจกรรม';
        $message_type = 'error';
    }
    header('Location: ' . BASE_PATH . '/page/admin/admin_event.php?msg=' . urlencode($message) . '&type=' . $message_type);
    exit;
}

// ============================================================
// จัดการ Action: DELETE
// ============================================================
if ($action === 'delete' && $id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT file_path FROM web_event_attachments WHERE event_id = ?");
        $stmt->execute([$id]);
        $files = $stmt->fetchAll();
        foreach ($files as $file) {
            $full_path = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $file['file_path'];
            if (file_exists($full_path)) unlink($full_path);
        }
        $stmt = $pdo->prepare("DELETE FROM web_events WHERE id = ?");
        $stmt->execute([$id]);
        $message = 'ลบกิจกรรมและไฟล์ทั้งหมดสำเร็จ';
        $message_type = 'success';
    } catch (PDOException $e) {
        error_log('Delete event error: ' . $e->getMessage());
        $message = 'เกิดข้อผิดพลาดในการลบกิจกรรม';
        $message_type = 'error';
    }
    header('Location: ' . BASE_PATH . '/page/admin/admin_event.php?msg=' . urlencode($message) . '&type=' . $message_type);
    exit;
}

// ============================================================
// จัดการ Action: ADD
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add') {
    $title = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');
    $category_id = !empty($_POST['category_id']) ? intval($_POST['category_id']) : null;
    $status = $_POST['status'] ?? 'draft';
    $image = trim($_POST['image'] ?? '');
    $link_url = trim($_POST['link_url'] ?? '');
    $event_date = trim($_POST['event_date'] ?? '');
    $event_location = trim($_POST['event_location'] ?? '');
    $created_by = $_SESSION['user_name'] ?? 'admin';

    if (empty($title) || empty($content)) {
        $message = 'กรุณากรอกชื่อเรื่องและเนื้อหากิจกรรม';
        $message_type = 'error';
    } else {
        if (!empty($link_url) && !filter_var($link_url, FILTER_VALIDATE_URL)) {
            $message = 'กรุณากรอก URL ให้ถูกต้อง (เช่น https://example.com)';
            $message_type = 'error';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("INSERT INTO web_events (title, content, image, link_url, event_date, event_location, category_id, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$title, $content, $image, $link_url, $event_date, $event_location, $category_id, $status, $created_by]);
                $event_id = $pdo->lastInsertId();

                if (isset($_FILES['attachments']) && !empty($_FILES['attachments']['tmp_name'][0])) {
                    $upload_result = uploadEventAttachments($pdo, $event_id, $_FILES['attachments']);
                    if (!$upload_result['success']) {
                        $pdo->rollBack();
                        $stmt = $pdo->prepare("DELETE FROM web_events WHERE id = ?");
                        $stmt->execute([$event_id]);
                        $message = 'เกิดข้อผิดพลาดในการอัปโหลดไฟล์: ' . implode(', ', $upload_result['errors']);
                        $message_type = 'error';
                    } else {
                        $pdo->commit();
                        $message = 'เพิ่มกิจกรรมสำเร็จ พร้อมอัปโหลดไฟล์ ' . count($upload_result['uploaded']) . ' รายการ';
                        $message_type = 'success';
                    }
                } else {
                    $pdo->commit();
                    $message = 'เพิ่มกิจกรรมสำเร็จ';
                    $message_type = 'success';
                }
                header('Location: ' . BASE_PATH . '/page/admin/admin_event.php?msg=' . urlencode($message) . '&type=' . $message_type);
                exit;
            } catch (PDOException $e) {
                $pdo->rollBack();
                error_log('Add event error: ' . $e->getMessage());
                $message = 'เกิดข้อผิดพลาดในการเพิ่มกิจกรรม';
                $message_type = 'error';
            }
        }
    }
}

// ============================================================
// จัดการ Action: EDIT (POST)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'edit' && $id > 0) {
    $title = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');
    $category_id = !empty($_POST['category_id']) ? intval($_POST['category_id']) : null;
    $status = $_POST['status'] ?? 'draft';
    $image = trim($_POST['image'] ?? '');
    $link_url = trim($_POST['link_url'] ?? '');
    $event_date = trim($_POST['event_date'] ?? '');
    $event_location = trim($_POST['event_location'] ?? '');

    if (empty($title) || empty($content)) {
        $message = 'กรุณากรอกชื่อเรื่องและเนื้อหากิจกรรม';
        $message_type = 'error';
    } else {
        if (!empty($link_url) && !filter_var($link_url, FILTER_VALIDATE_URL)) {
            $message = 'กรุณากรอก URL ให้ถูกต้อง (เช่น https://example.com)';
            $message_type = 'error';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("UPDATE web_events SET title = ?, content = ?, image = ?, link_url = ?, event_date = ?, event_location = ?, category_id = ?, status = ? WHERE id = ?");
                $stmt->execute([$title, $content, $image, $link_url, $event_date, $event_location, $category_id, $status, $id]);

                if (isset($_FILES['attachments']) && !empty($_FILES['attachments']['tmp_name'][0])) {
                    $upload_result = uploadEventAttachments($pdo, $id, $_FILES['attachments']);
                    if (!$upload_result['success']) {
                        $pdo->rollBack();
                        $message = 'เกิดข้อผิดพลาดในการอัปโหลดไฟล์: ' . implode(', ', $upload_result['errors']);
                        $message_type = 'error';
                    } else {
                        $pdo->commit();
                        $message = 'แก้ไขกิจกรรมสำเร็จ พร้อมอัปโหลดไฟล์ ' . count($upload_result['uploaded']) . ' รายการ';
                        $message_type = 'success';
                    }
                } else {
                    $pdo->commit();
                    $message = 'แก้ไขกิจกรรมสำเร็จ';
                    $message_type = 'success';
                }
                header('Location: ' . BASE_PATH . '/page/admin/admin_event.php?msg=' . urlencode($message) . '&type=' . $message_type);
                exit;
            } catch (PDOException $e) {
                $pdo->rollBack();
                error_log('Edit event error: ' . $e->getMessage());
                $message = 'เกิดข้อผิดพลาดในการแก้ไขกิจกรรม';
                $message_type = 'error';
            }
        }
    }
}

// ============================================================
// จัดการ Action: DELETE_FILE
// ============================================================
if (isset($_GET['delete_file']) && $id > 0) {
    $file_id = intval($_GET['delete_file']);
    $stmt = $pdo->prepare("SELECT * FROM web_event_attachments WHERE id = ? AND event_id = ?");
    $stmt->execute([$file_id, $id]);
    $file = $stmt->fetch();
    if ($file) {
        $full_path = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $file['file_path'];
        if (file_exists($full_path)) unlink($full_path);
        $stmt = $pdo->prepare("DELETE FROM web_event_attachments WHERE id = ?");
        $stmt->execute([$file_id]);
    }
    header('Location: ' . BASE_PATH . '/page/admin/admin_event.php?action=edit&id=' . $id . '&msg=' . urlencode('ลบไฟล์สำเร็จ') . '&type=success');
    exit;
}

// ============================================================
// ดึงข้อมูลตาม action
// ============================================================
$categories = getEventCategories($pdo);
$eventList = [];
$edit_data = null;
$attachments = [];
$view_data = null;
$totalEvents = 0;
$totalNews = 0;
$totalDocuments = 0;
$totalImages = 0;

// ดึงข้อมูลสถิติเอกสาร
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM web_documents");
    $totalDocuments = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalDocuments = 0;
}

// ดึงข้อมูลสถิติภาพ
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM web_images");
    $totalImages = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalImages = 0;
}

if ($action === 'list' || $action === '') {
    try {
        $stmt = $pdo->query("
            SELECT e.*, 
                   c.name as category_name,
                   (SELECT COUNT(*) FROM web_event_attachments WHERE event_id = e.id) as file_count
            FROM web_events e
            LEFT JOIN web_event_category c ON e.category_id = c.id
            ORDER BY e.created_at DESC
        ");
        $eventList = $stmt->fetchAll();
        $totalEvents = count($eventList);
    } catch (PDOException $e) {
        error_log('Fetch events error: ' . $e->getMessage());
        $eventList = [];
        $totalEvents = 0;
    }
}

if ($action === 'view' && $id > 0) {
    try {
        $stmt = $pdo->prepare("
            SELECT e.*, c.name as category_name
            FROM web_events e
            LEFT JOIN web_event_category c ON e.category_id = c.id
            WHERE e.id = ?
        ");
        $stmt->execute([$id]);
        $view_data = $stmt->fetch();
        if (!$view_data) {
            header('Location: ' . BASE_PATH . '/page/admin/admin_event.php?msg=' . urlencode('ไม่พบข้อมูลกิจกรรม') . '&type=error');
            exit;
        }
        $stmt = $pdo->prepare("UPDATE web_events SET views = views + 1 WHERE id = ?");
        $stmt->execute([$id]);
        $stmt = $pdo->prepare("SELECT * FROM web_event_attachments WHERE event_id = ? ORDER BY created_at");
        $stmt->execute([$id]);
        $attachments = $stmt->fetchAll();
        $stmt = $pdo->query("SELECT COUNT(*) FROM web_events");
        $totalEvents = $stmt->fetchColumn();
        $stmt = $pdo->query("SELECT COUNT(*) FROM web_news");
        $totalNews = $stmt->fetchColumn();
    } catch (PDOException $e) {
        header('Location: ' . BASE_PATH . '/page/admin/admin_event.php?msg=' . urlencode('เกิดข้อผิดพลาด') . '&type=error');
        exit;
    }
}

if ($action === 'edit' && $id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM web_events WHERE id = ?");
        $stmt->execute([$id]);
        $edit_data = $stmt->fetch();
        if (!$edit_data) {
            header('Location: ' . BASE_PATH . '/page/admin/admin_event.php?msg=' . urlencode('ไม่พบข้อมูลกิจกรรม') . '&type=error');
            exit;
        }
        $stmt = $pdo->prepare("SELECT * FROM web_event_attachments WHERE event_id = ? ORDER BY created_at");
        $stmt->execute([$id]);
        $attachments = $stmt->fetchAll();
        $stmt = $pdo->query("SELECT COUNT(*) FROM web_events");
        $totalEvents = $stmt->fetchColumn();
        $stmt = $pdo->query("SELECT COUNT(*) FROM web_news");
        $totalNews = $stmt->fetchColumn();
    } catch (PDOException $e) {
        header('Location: ' . BASE_PATH . '/page/admin/admin_event.php?msg=' . urlencode('เกิดข้อผิดพลาด') . '&type=error');
        exit;
    }
}

// ดึงข้อมูลสถิติเพิ่มเติม (สำหรับ stats cards)
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM web_events WHERE status = 'published'");
    $publishedEvents = $stmt->fetchColumn();
} catch (PDOException $e) {
    $publishedEvents = 0;
}

// กรณีอื่นๆ
if (!isset($totalEvents)) {
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM web_events");
        $totalEvents = $stmt->fetchColumn();
    } catch (PDOException $e) {
        $totalEvents = 0;
    }
}
if (!isset($totalNews)) {
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM web_news");
        $totalNews = $stmt->fetchColumn();
    } catch (PDOException $e) {
        $totalNews = 0;
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>จัดการกิจกรรม - สำนักงานสาธารณสุขอำเภอเทพา</title>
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
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.5);
            z-index: 999;
        }
        .sidebar-overlay.show { display: block; }

        /* ===== SIDEBAR ===== */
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

        /* ===== BUTTONS ===== */
        .btn-add { background: var(--gradient-primary); color: white; padding: 8px 22px; border-radius: 30px; font-size: 0.85rem; border: none; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 4px 15px rgba(10,76,58,0.25); white-space: nowrap; }
        .btn-add:hover { transform: translateY(-2px); box-shadow: 0 8px 30px rgba(10,76,58,0.35); }

        .btn-sm { padding: 6px 14px; border: none; border-radius: var(--radius-sm); font-weight: 600; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; }
        .btn-view { background: #6c757d; color: white; }
        .btn-view:hover { background: #5a6268; transform: translateY(-2px); }
        .btn-edit { background: #1976d2; color: white; }
        .btn-edit:hover { background: #0d47a1; transform: translateY(-2px); }
        .btn-delete { background: #c62828; color: white; }
        .btn-delete:hover { background: #b71c1c; transform: translateY(-2px); }
        .btn-publish { background: #2e7d32; color: white; }
        .btn-publish:hover { background: #1b5e20; transform: translateY(-2px); }

        .btn { padding: 10px 30px; border: none; border-radius: var(--radius-sm); font-weight: 600; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-size: 0.9rem; display: inline-flex; align-items: center; gap: 8px; }
        .btn-primary { background: var(--gradient-primary); color: white; box-shadow: 0 4px 20px rgba(10,76,58,0.25); }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 8px 35px rgba(10,76,58,0.35); }
        .btn-secondary { background: #eef0f4; color: #444; }
        .btn-secondary:hover { background: #e2e5ea; }
        .btn-danger { background: #c62828; color: white; box-shadow: 0 4px 20px rgba(198,40,40,0.25); }
        .btn-danger:hover { background: #b71c1c; transform: translateY(-2px); box-shadow: 0 8px 35px rgba(198,40,40,0.35); }
        .btn-link { background: #0f4c5c; color: white; }
        .btn-link:hover { background: #1a6a7a; transform: translateY(-2px); box-shadow: 0 6px 20px rgba(15,76,92,0.3); }

        .btn-category { background: #6c757d; color: white; padding: 6px 16px; border-radius: 30px; font-size: 0.8rem; border: none; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
        .btn-category:hover { background: #5a6268; transform: translateY(-2px); }

        /* ===== TABLE ===== */
        .table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 0 -10px; padding: 0 10px; }
        table { width: 100%; border-collapse: collapse; font-size: 0.9rem; min-width: 700px; }
        table th { background: #f8f9fc; text-align: left; padding: 12px 16px; border-bottom: 2px solid #eef0f4; font-weight: 600; color: #444; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.5px; }
        table td { padding: 12px 16px; border-bottom: 1px solid #f0f2f5; vertical-align: middle; }
        table tr:hover td { background: #fafbfd; }

        .status-badge { display: inline-block; padding: 3px 14px; border-radius: 30px; font-size: 0.75rem; font-weight: 600; white-space: nowrap; }
        .status-published { background: #e8f5e9; color: #2e7d32; }
        .status-draft { background: #fff3e0; color: #e65100; }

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

        /* ===== UPLOAD ZONE ===== */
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

        /* ===== DELETE SECTION ===== */
        .delete-section {
            margin-top: 25px;
            padding-top: 25px;
            border-top: 2px solid #ffebee;
        }
        .delete-section .btn-danger { font-size: 1rem; padding: 12px 35px; }

        /* ===== VIEW ===== */
        .event-content { line-height: 1.8; font-size: 1rem; }
        .event-meta { display: flex; gap: 20px; flex-wrap: wrap; color: #666; font-size: 0.9rem; margin-bottom: 15px; padding-bottom: 15px; border-bottom: 1px solid #eee; }
        .event-meta i { margin-right: 5px; color: #d32f2f; }

        .cover-image { max-width: 100%; max-height: 400px; border-radius: var(--radius-sm); box-shadow: 0 4px 15px rgba(0,0,0,0.08); margin-bottom: 20px; object-fit: cover; }
        .cover-placeholder { background: #f0f2f5; border-radius: var(--radius-sm); padding: 40px; text-align: center; color: #aaa; margin-bottom: 20px; }
        .cover-placeholder i { font-size: 3rem; display: block; margin-bottom: 10px; color: #ddd; }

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

        .link-detail-section {
            margin-top: 20px;
            padding-top: 20px;
            border-top: 2px solid #f0f2f5;
        }
        .link-detail-section .btn-link { font-size: 1rem; padding: 12px 35px; }

        /* ===== ALERT ===== */
        .alert { padding: 16px 22px; border-radius: var(--radius-sm); margin-bottom: 22px; font-weight: 500; display: flex; align-items: center; gap: 12px; border-left: 4px solid; }
        .alert-success { background: #e8f5e9; color: #2e7d32; border-left-color: #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; border-left-color: #c62828; }
        .alert-warning { background: #fff3e0; color: #e65100; border-left-color: #e65100; }
        .alert i { font-size: 1.2rem; }

        /* ===== MODAL CRUD ประเภทกิจกรรม ===== */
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

        /* ============================================================
           RESPONSIVE
           ============================================================ */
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
    <!-- ===== HAMBURGER ===== -->
    <button class="hamburger" id="hamburgerBtn" aria-label="เปิดเมนู">
        <i class="fas fa-bars"></i>
    </button>
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <div class="admin-wrapper">
        <!-- ===== SIDEBAR (รวมในไฟล์) ===== -->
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
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php" class="active"><i class="fas fa-calendar-alt"></i> จัดการกิจกรรม <span class="badge-menu"><?php echo $totalEvents; ?></span></a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php"><i class="fas fa-file-alt"></i> จัดการเอกสาร <span class="badge-menu"><?php echo $totalDocuments; ?></span></a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_link.php"><i class="fas fa-link"></i> จัดการลิงก์</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_ita.php"><i class="fas fa-clipboard-check"></i> จัดการระบบ ITA</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php" class="menu-red"><i class="fas fa-monument"></i> จัดการภาพหน้าแรก</a></li>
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

        <!-- ===== MAIN CONTENT ===== -->
        <main class="main-content">
            <!-- ============================================================
            TOPBAR + BREADCRUMB (แสดงทุกหน้า)
            ============================================================ -->
            <div class="topbar">
                <div class="page-title"><button type="button" class="lte-push" id="ltePushBtn" aria-label="ยุบ/ขยายเมนู" title="ยุบ/ขยายเมนู"><i class="fas fa-bars"></i></button>
                    <i class="fas <?php echo ($action === 'add') ? 'fa-plus-circle' : (($action === 'edit') ? 'fa-edit' : (($action === 'view') ? 'fa-eye' : 'fa-calendar-alt')); ?>"></i>
                    <h2>
                        <?php
                        if ($action === 'add') echo 'เพิ่มกิจกรรมใหม่';
                        elseif ($action === 'edit') echo 'แก้ไขกิจกรรม';
                        elseif ($action === 'view') echo 'ดูรายละเอียดกิจกรรม';
                        else echo 'จัดการกิจกรรม';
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
                    <span>จัดการกิจกรรม</span>
                <?php elseif ($action === 'add'): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php">จัดการกิจกรรม</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>เพิ่มกิจกรรม</span>
                <?php elseif ($action === 'edit'): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php">จัดการกิจกรรม</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>แก้ไขกิจกรรม</span>
                <?php elseif ($action === 'view'): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php">จัดการกิจกรรม</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>ดูกิจกรรม</span>
                <?php endif; ?>
            </div>

            <!-- ===== STATS CARDS ===== -->
            <?php if ($action === 'list' || $action === ''): ?>
            <div class="stats-row">
                <div class="stat-card">
                    <div class="stat-icon blue">
                        <i class="fas fa-calendar-alt"></i>
                    </div>
                    <div class="stat-info">
                        <div class="stat-number"><?php echo $totalEvents; ?></div>
                        <div class="stat-label">กิจกรรมทั้งหมด</div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon green">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <div class="stat-info">
                        <div class="stat-number"><?php echo $publishedEvents; ?></div>
                        <div class="stat-label">เผยแพร่แล้ว</div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon orange">
                        <i class="fas fa-edit"></i>
                    </div>
                    <div class="stat-info">
                        <div class="stat-number"><?php echo $totalEvents - $publishedEvents; ?></div>
                        <div class="stat-label">ฉบับร่าง</div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- ===== ALERT MESSAGE ===== -->
            <?php if (isset($_GET['msg'])):
                $msg_type = $_GET['type'] ?? 'success';
                $icon = ($msg_type === 'success') ? 'check-circle' : (($msg_type === 'warning') ? 'exclamation-triangle' : 'exclamation-circle');
            ?>
                <div class="alert alert-<?php echo $msg_type; ?>">
                    <i class="fas fa-<?php echo $icon; ?>"></i>
                    <?php echo htmlspecialchars($_GET['msg'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($message)): ?>
                <div class="alert alert-<?php echo $message_type; ?>">
                    <i class="fas fa-<?php echo $message_type === 'success' ? 'check-circle' : ($message_type === 'warning' ? 'exclamation-triangle' : 'exclamation-circle'); ?>"></i>
                    <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <!-- ============================================================
            VIEW: รายละเอียดกิจกรรม
            ============================================================ -->
            <?php if ($action === 'view' && $view_data): ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-info-circle"></i> รายละเอียดกิจกรรม</h3>
                        <div>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php?action=edit&id=<?php echo $id; ?>" class="btn btn-secondary" style="margin-right:8px;"><i class="fas fa-edit"></i> แก้ไข</a>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> กลับ</a>
                        </div>
                    </div>

                    <h2 style="font-size:1.8rem; font-weight:700; color:#1a1a2e; margin-bottom:10px;"><?php echo htmlspecialchars($view_data['title'], ENT_QUOTES, 'UTF-8'); ?></h2>

                    <div class="event-meta">
                        <span><i class="fas fa-tag"></i> <?php echo htmlspecialchars($view_data['category_name'] ?? 'ไม่ระบุ', ENT_QUOTES, 'UTF-8'); ?></span>
                        <span><i class="fas fa-user"></i> <?php echo htmlspecialchars($view_data['created_by'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php if (!empty($view_data['event_date'])): ?>
                            <span><i class="fas fa-calendar-day"></i> <?php echo date('d/m/Y H:i', strtotime($view_data['event_date'])); ?></span>
                        <?php endif; ?>
                        <?php if (!empty($view_data['event_location'])): ?>
                            <span><i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($view_data['event_location'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php endif; ?>
                        <span><i class="fas fa-eye"></i> ดู <?php echo $view_data['views'] ?? 0; ?> ครั้ง</span>
                        <span>
                            <span class="status-badge <?php echo $view_data['status'] === 'published' ? 'status-published' : 'status-draft'; ?>">
                                <?php echo $view_data['status'] === 'published' ? 'เผยแพร่' : 'ฉบับร่าง'; ?>
                            </span>
                        </span>
                    </div>

                    <?php
                    $cover_url = getImageUrl($view_data['image'] ?? '');
                    if ($cover_url && file_exists($_SERVER['DOCUMENT_ROOT'] . $cover_url)):
                    ?>
                        <div style="margin-bottom:20px;">
                            <img src="<?php echo htmlspecialchars($cover_url, ENT_QUOTES, 'UTF-8'); ?>" 
                                 alt="<?php echo htmlspecialchars($view_data['title'], ENT_QUOTES, 'UTF-8'); ?>" 
                                 class="cover-image">
                        </div>
                    <?php else: ?>
                        <div class="cover-placeholder">
                            <i class="fas fa-image"></i>
                            <p>ไม่มีรูปภาพปก</p>
                            <?php if ($cover_url): ?>
                                <p style="font-size:0.8rem;color:#ccc;">(ไม่พบไฟล์: <?php echo htmlspecialchars($cover_url, ENT_QUOTES, 'UTF-8'); ?>)</p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="event-content">
                        <?php echo nl2br(htmlspecialchars($view_data['content'], ENT_QUOTES, 'UTF-8')); ?>
                    </div>

                    <?php if (!empty($view_data['link_url'])): ?>
                        <div class="link-detail-section">
                            <a href="<?php echo htmlspecialchars($view_data['link_url'], ENT_QUOTES, 'UTF-8'); ?>" 
                               target="_blank" rel="noopener noreferrer" 
                               class="btn btn-link">
                                <i class="fas fa-external-link-alt"></i> อ่านรายละเอียดเพิ่มเติม
                            </a>
                            <p style="color:#999; font-size:0.8rem; margin-top:6px;">
                                <i class="fas fa-link"></i> 
                                ลิงก์: <?php echo htmlspecialchars($view_data['link_url'], ENT_QUOTES, 'UTF-8'); ?>
                            </p>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($attachments)): ?>
                        <div style="margin-top:30px; padding-top:20px; border-top:2px solid #f0f2f5;">
                            <h4 style="margin-bottom:15px; font-weight:600;"><i class="fas fa-paperclip"></i> ไฟล์แนบ (<?php echo count($attachments); ?> ไฟล์)</h4>
                            <div class="file-list">
                                <?php foreach ($attachments as $att): ?>
                                    <?php $file_url = getImageUrl($att['file_path']); ?>
                                    <div class="file-item">
                                        <?php if ($att['is_image'] && $file_url && file_exists($_SERVER['DOCUMENT_ROOT'] . $file_url)): ?>
                                            <img src="<?php echo htmlspecialchars($file_url, ENT_QUOTES, 'UTF-8'); ?>" class="file-thumb" alt="<?php echo htmlspecialchars($att['original_name'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php else: ?>
                                            <div class="file-icon"><i class="fas fa-file"></i></div>
                                        <?php endif; ?>
                                        <div class="file-info">
                                            <div class="file-name"><?php echo htmlspecialchars($att['original_name'], ENT_QUOTES, 'UTF-8'); ?></div>
                                            <div class="file-size"><?php echo number_format($att['file_size'] / 1024, 1); ?> KB</div>
                                        </div>
                                        <a href="<?php echo htmlspecialchars($file_url, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-secondary" style="padding:4px 12px; font-size:0.8rem;"><i class="fas fa-download"></i></a>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

            <!-- ============================================================
            ADD: ฟอร์มเพิ่มกิจกรรม
            ============================================================ -->
            <?php elseif ($action === 'add'): ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-edit"></i> ฟอร์มเพิ่มกิจกรรม</h3>
                    </div>
                    <form method="POST" action="<?php echo BASE_PATH; ?>/page/admin/admin_event.php?action=add" enctype="multipart/form-data">
                        <div class="form-group">
                            <label for="title">ชื่อกิจกรรม <span class="required">*</span></label>
                            <input type="text" id="title" name="title" required>
                        </div>
                        <div class="form-group">
                            <label for="content">รายละเอียด <span class="required">*</span></label>
                            <textarea id="content" name="content" rows="6" required></textarea>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label for="event_date">วันที่จัดกิจกรรม</label>
                                <input type="datetime-local" id="event_date" name="event_date">
                            </div>
                            <div class="form-group">
                                <label for="event_location">สถานที่จัดกิจกรรม</label>
                                <input type="text" id="event_location" name="event_location" placeholder="เช่น ห้องประชุมสำนักงานสาธารณสุขอำเภอเทพา">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <div class="category-header">
                                    <label for="category_id">หมวดหมู่</label>
                                    <button type="button" class="btn-category" id="btnManageCategory">
                                        <i class="fas fa-cog"></i> กำหนดประเภทกิจกรรม
                                    </button>
                                </div>
                                <select id="category_id" name="category_id">
                                    <option value="">-- ไม่ระบุ --</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?php echo $cat['id']; ?>"><?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="status">สถานะ</label>
                                <select id="status" name="status">
                                    <option value="draft">ฉบับร่าง</option>
                                    <option value="published">เผยแพร่</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="image">URL รูปภาพปก (เว็บลิงก์)</label>
                            <input type="text" id="image" name="image" placeholder="เช่น img/events/cover.jpg หรือ https://example.com/cover.jpg">
                        </div>
                        <div class="form-group">
                            <label for="link_url">ลิงก์สำหรับอ่านรายละเอียดเพิ่มเติม</label>
                            <input type="url" id="link_url" name="link_url" placeholder="https://example.com/detail-page">
                            <div class="help-text">
                                <i class="fas fa-info-circle"></i> 
                                ใส่ URL สำหรับให้ผู้ใช้คลิกไปอ่านรายละเอียดเพิ่มเติม
                            </div>
                        </div>
                        <div class="form-group">
                            <label>ไฟล์แนบ <small style="color:#888;">(เลือกหลายไฟล์ ขนาดสูงสุด 10MB ต่อไฟล์)</small></label>
                            <div class="upload-zone" id="dropZone">
                                <i class="fas fa-cloud-upload-alt"></i>
                                <p>คลิกเพื่อเลือกไฟล์ หรือลากไฟล์มาวางที่นี่</p>
                                <input type="file" name="attachments[]" id="fileInput" multiple style="display:none;" accept=".jpg,.jpeg,.png,.gif,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.txt,.mp4,.mp3">
                            </div>
                            <div id="filePreview" style="margin-top:10px;display:flex;flex-wrap:wrap;gap:6px;"></div>
                        </div>
                        <div class="form-actions">
                            <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> เพิ่มกิจกรรม</button>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php" class="btn btn-secondary"><i class="fas fa-times"></i> ยกเลิก</a>
                        </div>
                    </form>
                </div>

            <!-- ============================================================
            EDIT: ฟอร์มแก้ไขกิจกรรม
            ============================================================ -->
            <?php elseif ($action === 'edit' && $edit_data): ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-edit"></i> ฟอร์มแก้ไขกิจกรรม</h3>
                    </div>
                    <form method="POST" action="<?php echo BASE_PATH; ?>/page/admin/admin_event.php?action=edit&id=<?php echo $id; ?>" enctype="multipart/form-data">
                        <div class="form-group">
                            <label for="title">ชื่อกิจกรรม <span class="required">*</span></label>
                            <input type="text" id="title" name="title" value="<?php echo htmlspecialchars($edit_data['title'], ENT_QUOTES, 'UTF-8'); ?>" required>
                        </div>
                        <div class="form-group">
                            <label for="content">รายละเอียด <span class="required">*</span></label>
                            <textarea id="content" name="content" rows="6" required><?php echo htmlspecialchars($edit_data['content'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label for="event_date">วันที่จัดกิจกรรม</label>
                                <input type="datetime-local" id="event_date" name="event_date" value="<?php echo htmlspecialchars($edit_data['event_date'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                            </div>
                            <div class="form-group">
                                <label for="event_location">สถานที่จัดกิจกรรม</label>
                                <input type="text" id="event_location" name="event_location" value="<?php echo htmlspecialchars($edit_data['event_location'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น ห้องประชุมสำนักงานสาธารณสุขอำเภอเทพา">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <div class="category-header">
                                    <label for="category_id">หมวดหมู่</label>
                                    <button type="button" class="btn-category" id="btnManageCategory">
                                        <i class="fas fa-cog"></i> กำหนดประเภทกิจกรรม
                                    </button>
                                </div>
                                <select id="category_id" name="category_id">
                                    <option value="">-- ไม่ระบุ --</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?php echo $cat['id']; ?>" <?php echo ($edit_data['category_id'] == $cat['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="status">สถานะ</label>
                                <select id="status" name="status">
                                    <option value="draft" <?php echo ($edit_data['status'] === 'draft') ? 'selected' : ''; ?>>ฉบับร่าง</option>
                                    <option value="published" <?php echo ($edit_data['status'] === 'published') ? 'selected' : ''; ?>>เผยแพร่</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="image">URL รูปภาพปก (เว็บลิงก์)</label>
                            <input type="text" id="image" name="image" value="<?php echo htmlspecialchars($edit_data['image'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" placeholder="เช่น img/events/cover.jpg">
                        </div>
                        <div class="form-group">
                            <label for="link_url">ลิงก์สำหรับอ่านรายละเอียดเพิ่มเติม</label>
                            <input type="url" id="link_url" name="link_url" placeholder="https://example.com/detail-page" value="<?php echo htmlspecialchars($edit_data['link_url'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                            <div class="help-text">
                                <i class="fas fa-info-circle"></i> 
                                ใส่ URL สำหรับให้ผู้ใช้คลิกไปอ่านรายละเอียดเพิ่มเติม
                            </div>
                        </div>

                        <?php if (!empty($attachments)): ?>
                            <div class="form-group">
                                <label>ไฟล์ที่อัปโหลดแล้ว</label>
                                <div class="file-list">
                                    <?php foreach ($attachments as $att): ?>
                                        <?php $file_url = getImageUrl($att['file_path']); ?>
                                        <div class="file-item-existing">
                                            <?php if ($att['is_image'] && $file_url && file_exists($_SERVER['DOCUMENT_ROOT'] . $file_url)): ?>
                                                <img src="<?php echo htmlspecialchars($file_url, ENT_QUOTES, 'UTF-8'); ?>" class="file-thumb">
                                            <?php else: ?>
                                                <div class="file-icon"><i class="fas fa-file"></i></div>
                                            <?php endif; ?>
                                            <div class="file-info">
                                                <div class="file-name"><?php echo htmlspecialchars($att['original_name'], ENT_QUOTES, 'UTF-8'); ?></div>
                                                <div class="file-size"><?php echo number_format($att['file_size'] / 1024, 1); ?> KB</div>
                                            </div>
                                            <div class="file-actions">
                                                <a href="<?php echo htmlspecialchars($file_url, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="btn-sm btn-edit" style="padding:2px 10px;font-size:0.7rem;"><i class="fas fa-eye"></i></a>
                                                <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php?action=edit&id=<?php echo $id; ?>&delete_file=<?php echo $att['id']; ?>" class="btn-sm btn-delete" style="padding:2px 10px;font-size:0.7rem;" onclick="return confirm('คุณแน่ใจว่าต้องการลบไฟล์นี้?');"><i class="fas fa-trash"></i></a>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <div class="form-group">
                            <label>เพิ่มไฟล์แนบใหม่ <small style="color:#888;">(เลือกหลายไฟล์ ขนาดสูงสุด 10MB ต่อไฟล์)</small></label>
                            <div class="upload-zone" id="dropZoneEdit">
                                <i class="fas fa-cloud-upload-alt"></i>
                                <p>คลิกเพื่อเลือกไฟล์ หรือลากไฟล์มาวางที่นี่</p>
                                <input type="file" name="attachments[]" id="fileInputEdit" multiple style="display:none;" accept=".jpg,.jpeg,.png,.gif,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.txt,.mp4,.mp3">
                            </div>
                            <div id="filePreviewEdit" style="margin-top:10px;display:flex;flex-wrap:wrap;gap:6px;"></div>
                        </div>

                        <div class="form-actions">
                            <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> บันทึกการแก้ไข</button>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php" class="btn btn-secondary"><i class="fas fa-times"></i> ยกเลิก</a>
                        </div>
                    </form>

                    <!-- ===== DELETE BUTTON (SweetAlert2) ===== -->
                    <div class="delete-section">
                        <button type="button" class="btn btn-danger" id="deleteEventBtn">
                            <i class="fas fa-trash-alt"></i> ลบกิจกรรมนี้
                        </button>
                        <p style="color:#999; font-size:0.8rem; margin-top:8px;">
                            <i class="fas fa-exclamation-triangle" style="color:#c62828;"></i> 
                            การลบกิจกรรมจะลบไฟล์แนบทั้งหมดอย่างถาวร
                        </p>
                    </div>
                </div>

            <!-- ============================================================
            LIST: รายการกิจกรรม (Default)
            ============================================================ -->
            <?php else: ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-list"></i> รายการกิจกรรมทั้งหมด</h3>
                        <div style="display:flex; gap:8px; flex-wrap:wrap;">
                            <button type="button" class="btn-category" id="btnManageCategoryList">
                                <i class="fas fa-cog"></i> กำหนดประเภทกิจกรรม
                            </button>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php?action=add" class="btn-add"><i class="fas fa-plus"></i> เพิ่มกิจกรรม</a>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>ชื่อกิจกรรม</th>
                                    <th>หมวดหมู่</th>
                                    <th>วันที่จัด</th>
                                    <th>สถานที่</th>
                                    <th>สถานะ</th>
                                    <th>ไฟล์</th>
                                    <th style="width:200px; min-width:160px;">จัดการ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($eventList)): ?>
                                    <?php foreach ($eventList as $row): ?>
                                        <tr>
                                            <td><?php echo $row['id']; ?></td>
                                            <td><?php echo htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><?php echo htmlspecialchars($row['category_name'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><?php echo !empty($row['event_date']) ? date('d/m/Y H:i', strtotime($row['event_date'])) : '-'; ?></td>
                                            <td><?php echo htmlspecialchars($row['event_location'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td>
                                                <span class="status-badge <?php echo $row['status'] === 'published' ? 'status-published' : 'status-draft'; ?>">
                                                    <?php echo $row['status'] === 'published' ? 'เผยแพร่' : 'ฉบับร่าง'; ?>
                                                </span>
                                            </td>
                                            <td><?php echo $row['file_count'] > 0 ? '<i class="fas fa-paperclip"></i> ' . $row['file_count'] . ' ไฟล์' : '-'; ?></td>
                                            <td>
                                                <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php?action=view&id=<?php echo $row['id']; ?>" class="btn-sm btn-view"><i class="fas fa-eye"></i> ดู</a>
                                                <a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php?action=edit&id=<?php echo $row['id']; ?>" class="btn-sm btn-edit"><i class="fas fa-edit"></i> แก้ไข</a>
                                                <?php if ($row['status'] === 'draft'): ?>
                                                    <button type="button" class="btn-sm btn-publish" data-id="<?php echo $row['id']; ?>" data-title="<?php echo htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8'); ?>">
                                                        <i class="fas fa-check-circle"></i> เผยแพร่
                                                    </button>
                                                <?php else: ?>
                                                    <span class="status-badge status-published" style="background:#e8f5e9;color:#2e7d32;padding:4px 12px;border-radius:30px;font-size:0.7rem;display:inline-block;">
                                                        <i class="fas fa-check-circle"></i> เผยแพร่แล้ว
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="8" style="text-align:center; padding: 30px 0; color: #999;">
                                            <i class="fas fa-inbox" style="font-size:2rem;display:block;margin-bottom:8px;color:#ddd;"></i>
                                            ยังไม่มีกิจกรรมในระบบ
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

    <!-- ============================================================
    MODAL CRUD ประเภทกิจกรรม
    ============================================================ -->
    <div class="category-modal-overlay" id="categoryModal">
        <div class="category-modal-box">
            <div class="modal-header">
                <h3><i class="fas fa-tags"></i> จัดการประเภทกิจกรรม</h3>
                <button class="modal-close" id="closeCategoryModal">&times;</button>
            </div>

            <!-- ฟอร์มเพิ่มประเภทกิจกรรม -->
            <form method="POST" id="addCategoryForm">
                <input type="hidden" name="action" value="add_category">
                <input type="hidden" name="current_action" value="<?php echo $action; ?>">
                <input type="hidden" name="current_id" value="<?php echo $id; ?>">
                <div style="display:flex; gap:10px; margin-bottom:20px;">
                    <input type="text" name="category_name" id="newCategoryName" placeholder="ชื่อประเภทกิจกรรม..." style="flex:1; padding:10px 14px; border:2px solid #eef0f4; border-radius:var(--radius-sm); font-family:'Kanit',sans-serif; font-size:0.95rem;">
                    <button type="submit" class="btn btn-primary" style="padding:10px 24px; white-space:nowrap;"><i class="fas fa-plus"></i> เพิ่ม</button>
                </div>
            </form>

            <!-- รายการประเภทกิจกรรม -->
            <div style="max-height:300px; overflow-y:auto;">
                <table class="category-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>ชื่อประเภท</th>
                            <th style="width:150px;">จัดการ</th>
                        </tr>
                    </thead>
                    <tbody id="categoryTableBody">
                        <?php $cat_list = getEventCategories($pdo); ?>
                        <?php if (!empty($cat_list)): ?>
                            <?php foreach ($cat_list as $cat): ?>
                                <tr id="cat-row-<?php echo $cat['id']; ?>">
                                    <td><?php echo $cat['id']; ?></td>
                                    <td id="cat-name-<?php echo $cat['id']; ?>"><?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>
                                        <button type="button" class="btn-sm-cat btn-edit-cat" onclick="editCategory(<?php echo $cat['id']; ?>, '<?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?>')">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('คุณแน่ใจว่าต้องการลบประเภทนี้?')">
                                            <input type="hidden" name="action" value="delete_category">
                                            <input type="hidden" name="category_id" value="<?php echo $cat['id']; ?>">
                                            <input type="hidden" name="current_action" value="<?php echo $action; ?>">
                                            <input type="hidden" name="current_id" value="<?php echo $id; ?>">
                                            <button type="submit" class="btn-sm-cat btn-delete-cat"><i class="fas fa-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="3" style="text-align:center;padding:20px;color:#999;">ยังไม่มีประเภทกิจกรรม</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="form-actions">
                <button type="button" class="btn btn-secondary" id="closeCategoryModalBtn">ปิด</button>
            </div>
        </div>
    </div>

    <!-- ============================================================
    JAVASCRIPT
    ============================================================ -->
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

            // ===== CATEGORY MODAL =====
            const categoryModal = document.getElementById('categoryModal');
            const btnManageCategory = document.getElementById('btnManageCategory');
            const btnManageCategoryList = document.getElementById('btnManageCategoryList');
            const closeCategoryModal = document.getElementById('closeCategoryModal');
            const closeCategoryModalBtn = document.getElementById('closeCategoryModalBtn');

            function openCategoryModal() {
                categoryModal.classList.add('show');
            }

            function closeCategoryModalFunc() {
                categoryModal.classList.remove('show');
            }

            if (btnManageCategory) {
                btnManageCategory.addEventListener('click', openCategoryModal);
            }
            if (btnManageCategoryList) {
                btnManageCategoryList.addEventListener('click', openCategoryModal);
            }
            if (closeCategoryModal) {
                closeCategoryModal.addEventListener('click', closeCategoryModalFunc);
            }
            if (closeCategoryModalBtn) {
                closeCategoryModalBtn.addEventListener('click', closeCategoryModalFunc);
            }
            categoryModal.addEventListener('click', function(e) {
                if (e.target === categoryModal) {
                    closeCategoryModalFunc();
                }
            });

            // ============================================================
            // EDIT CATEGORY (In-place edit)
            // ============================================================
            window.editCategory = function(id, name) {
                const td = document.getElementById('cat-name-' + id);
                const currentName = td.textContent;
                td.innerHTML = `
                    <form method="POST" style="display:flex; gap:6px; align-items:center;">
                        <input type="hidden" name="action" value="edit_category">
                        <input type="hidden" name="category_id" value="${id}">
                        <input type="hidden" name="current_action" value="<?php echo $action; ?>">
                        <input type="hidden" name="current_id" value="<?php echo $id; ?>">
                        <input type="text" name="category_name" value="${currentName}" style="flex:1; padding:4px 8px; border:2px solid #d32f2f; border-radius:6px; font-family:'Kanit',sans-serif; font-size:0.9rem;">
                        <button type="submit" class="btn-sm-cat btn-save-cat"><i class="fas fa-check"></i></button>
                        <button type="button" class="btn-sm-cat btn-cancel-cat" onclick="cancelEditCategory(${id}, '${currentName}')"><i class="fas fa-times"></i></button>
                    </form>
                `;
            };

            window.cancelEditCategory = function(id, name) {
                const td = document.getElementById('cat-name-' + id);
                td.textContent = name;
            };

            // ============================================================
            // DRAG & DROP (ADD)
            // ============================================================
            <?php if ($action === 'add'): ?>
            const dropZone = document.getElementById('dropZone');
            const fileInput = document.getElementById('fileInput');
            const filePreview = document.getElementById('filePreview');

            if (dropZone) {
                dropZone.addEventListener('click', function() { fileInput.click(); });
                dropZone.addEventListener('dragover', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#7f0000';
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
                        updateFilePreview(fileInput, filePreview);
                    }
                });
                fileInput.addEventListener('change', function() {
                    updateFilePreview(fileInput, filePreview);
                });
            }

            function updateFilePreview(input, preview) {
                preview.innerHTML = '';
                const files = input.files;
                if (files.length === 0) return;
                for (let i = 0; i < files.length; i++) {
                    const file = files[i];
                    const sizeKB = (file.size / 1024).toFixed(1);
                    const div = document.createElement('div');
                    div.className = 'file-item';
                    div.innerHTML = `
                        <span class="file-icon"><i class="fas fa-file"></i></span>
                        <span class="file-name">${file.name}</span>
                        <span class="file-size">${sizeKB} KB</span>
                    `;
                    preview.appendChild(div);
                }
            }
            <?php endif; ?>

            // ============================================================
            // DRAG & DROP (EDIT)
            // ============================================================
            <?php if ($action === 'edit'): ?>
            const dropZoneEdit = document.getElementById('dropZoneEdit');
            const fileInputEdit = document.getElementById('fileInputEdit');
            const filePreviewEdit = document.getElementById('filePreviewEdit');

            if (dropZoneEdit) {
                dropZoneEdit.addEventListener('click', function() { fileInputEdit.click(); });
                dropZoneEdit.addEventListener('dragover', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#7f0000';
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
                        updateFilePreview(fileInputEdit, filePreviewEdit);
                    }
                });
                fileInputEdit.addEventListener('change', function() {
                    updateFilePreview(fileInputEdit, filePreviewEdit);
                });
            }

            function updateFilePreview(input, preview) {
                preview.innerHTML = '';
                const files = input.files;
                if (files.length === 0) return;
                for (let i = 0; i < files.length; i++) {
                    const file = files[i];
                    const sizeKB = (file.size / 1024).toFixed(1);
                    const div = document.createElement('div');
                    div.className = 'file-item';
                    div.innerHTML = `
                        <span class="file-icon"><i class="fas fa-file"></i></span>
                        <span class="file-name">${file.name}</span>
                        <span class="file-size">${sizeKB} KB</span>
                    `;
                    preview.appendChild(div);
                }
            }
            <?php endif; ?>

            // ============================================================
            // SweetAlert2: PUBLISH
            // ============================================================
            document.querySelectorAll('.btn-publish').forEach(function(btn) {
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    const id = this.getAttribute('data-id');
                    const title = this.getAttribute('data-title');
                    
                    Swal.fire({
                        title: 'เผยแพร่กิจกรรม?',
                        html: `คุณกำลังจะเผยแพร่กิจกรรม <strong>"${title}"</strong><br><br>กิจกรรมนี้จะปรากฏให้ผู้ใช้ทั่วไปเห็น`,
                        icon: 'question',
                        showCancelButton: true,
                        confirmButtonColor: '#2e7d32',
                        cancelButtonColor: '#6c757d',
                        confirmButtonText: 'ใช่, เผยแพร่เลย!',
                        cancelButtonText: 'ยกเลิก',
                        reverseButtons: true,
                        customClass: {
                            confirmButton: 'btn btn-success',
                            cancelButton: 'btn btn-secondary'
                        }
                    }).then((result) => {
                        if (result.isConfirmed) {
                            window.location.href = '<?php echo BASE_PATH; ?>/page/admin/admin_event.php?action=publish&id=' + id;
                        }
                    });
                });
            });

            // ============================================================
            // SweetAlert2: DELETE (Edit page)
            // ============================================================
            <?php if ($action === 'edit'): ?>
            const deleteBtn = document.getElementById('deleteEventBtn');
            if (deleteBtn) {
                deleteBtn.addEventListener('click', function() {
                    Swal.fire({
                        title: 'คุณแน่ใจหรือไม่?',
                        text: 'คุณกำลังจะลบกิจกรรมนี้พร้อมไฟล์แนบทั้งหมด การดำเนินการนี้ไม่สามารถกู้คืนได้!',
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
                            window.location.href = '<?php echo BASE_PATH; ?>/page/admin/admin_event.php?action=delete&id=<?php echo $id; ?>';
                        }
                    });
                });
            }
            <?php endif; ?>

            // ============================================================
            // CATEGORY CRUD message
            // ============================================================
            <?php if (isset($_GET['cat_msg'])): ?>
                <?php if (!empty($message)): ?>
                    Swal.fire({
                        icon: '<?php echo $message_type === 'success' ? 'success' : 'error'; ?>',
                        title: '<?php echo $message_type === 'success' ? 'สำเร็จ' : 'ข้อผิดพลาด'; ?>',
                        text: '<?php echo addslashes($message); ?>',
                        confirmButtonColor: '#d32f2f',
                        confirmButtonText: 'ตกลง'
                    });
                <?php endif; ?>
                const url = new URL(window.location.href);
                url.searchParams.delete('cat_msg');
                window.history.replaceState({}, document.title, url.toString());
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