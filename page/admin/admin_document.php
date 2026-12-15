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
define('UPLOAD_DIR_DOC', 'uploads/documents/');
$upload_path = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . UPLOAD_DIR_DOC;
if (!is_dir($upload_path)) {
    mkdir($upload_path, 0755, true);
}

// รับค่า action
$action = isset($_GET['action']) ? $_GET['action'] : 'list';
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

// ตัวแปรข้อความ
$message = '';
$message_type = '';

// ============================================================
// ฟังก์ชันอัปโหลดไฟล์เอกสาร
// ============================================================
function uploadDocument($file) {
    global $upload_path;
    
    $allowed_ext = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'rar', 'txt', 'jpg', 'jpeg', 'png'];
    $max_size = 50 * 1024 * 1024; // 50MB
    
    if (!isset($file) || $file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'error' => 'เกิดข้อผิดพลาดในการอัปโหลด'];
    }
    
    $original_name = basename($file['name']);
    $file_size = $file['size'];
    $file_tmp = $file['tmp_name'];
    $ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));
    
    if ($file_size > $max_size) {
        return ['success' => false, 'error' => 'ไฟล์มีขนาดเกิน 50MB'];
    }
    
    if (!in_array($ext, $allowed_ext)) {
        return ['success' => false, 'error' => 'นามสกุลไฟล์ไม่รองรับ (รองรับ: pdf, doc, docx, xls, xlsx, ppt, pptx, zip, rar, txt, jpg, png)'];
    }
    
    $new_filename = uniqid('doc_') . '.' . $ext;
    $target_file = $upload_path . $new_filename;
    
    if (!move_uploaded_file($file_tmp, $target_file)) {
        return ['success' => false, 'error' => 'ไม่สามารถบันทึกไฟล์ได้'];
    }
    
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $target_file);
    finfo_close($finfo);
    
    return [
        'success' => true,
        'filename' => $new_filename,
        'original_name' => $original_name,
        'file_size' => $file_size,
        'file_type' => $mime,
        'file_path' => UPLOAD_DIR_DOC . $new_filename
    ];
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
// ฟังก์ชันดึงหมวดหมู่เอกสาร
// ============================================================
function getDocumentCategories($pdo) {
    try {
        $stmt = $pdo->query("SELECT id, name FROM web_document_categories WHERE status = 'active' ORDER BY sort_order, name");
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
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

// ============================================================
// CRUD ประเภทเอกสาร
// ============================================================

// เพิ่มประเภทเอกสาร
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_category') {
    $category_name = trim($_POST['category_name'] ?? '');
    if (empty($category_name)) {
        $message = 'กรุณากรอกชื่อประเภทเอกสาร';
        $message_type = 'error';
    } else {
        try {
            $stmt = $pdo->prepare("INSERT INTO web_document_categories (name, status, sort_order) VALUES (?, 'active', 0)");
            $stmt->execute([$category_name]);
            $message = 'เพิ่มประเภทเอกสารสำเร็จ';
            $message_type = 'success';
        } catch (PDOException $e) {
            $message = 'เกิดข้อผิดพลาด: ' . $e->getMessage();
            $message_type = 'error';
        }
    }
    $_SESSION['category_message'] = $message;
    $_SESSION['category_message_type'] = $message_type;
    header('Location: ' . BASE_PATH . '/page/admin/admin_document.php?action=' . $action . '&id=' . $id . '&cat_msg=1');
    exit;
}

// แก้ไขประเภทเอกสาร
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_category') {
    $category_id = intval($_POST['category_id'] ?? 0);
    $category_name = trim($_POST['category_name'] ?? '');
    if ($category_id <= 0 || empty($category_name)) {
        $message = 'ข้อมูลไม่ถูกต้อง';
        $message_type = 'error';
    } else {
        try {
            $stmt = $pdo->prepare("UPDATE web_document_categories SET name = ? WHERE id = ?");
            $stmt->execute([$category_name, $category_id]);
            $message = 'แก้ไขประเภทเอกสารสำเร็จ';
            $message_type = 'success';
        } catch (PDOException $e) {
            $message = 'เกิดข้อผิดพลาด: ' . $e->getMessage();
            $message_type = 'error';
        }
    }
    $_SESSION['category_message'] = $message;
    $_SESSION['category_message_type'] = $message_type;
    header('Location: ' . BASE_PATH . '/page/admin/admin_document.php?action=' . $action . '&id=' . $id . '&cat_msg=1');
    exit;
}

// ลบประเภทเอกสาร
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_category') {
    $category_id = intval($_POST['category_id'] ?? 0);
    if ($category_id <= 0) {
        $message = 'ข้อมูลไม่ถูกต้อง';
        $message_type = 'error';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM web_documents WHERE category_id = ?");
            $stmt->execute([$category_id]);
            $count = $stmt->fetchColumn();
            if ($count > 0) {
                $message = 'ไม่สามารถลบได้ เนื่องจากมีเอกสารที่ใช้หมวดหมู่นี้อยู่ ' . $count . ' รายการ';
                $message_type = 'error';
            } else {
                $stmt = $pdo->prepare("DELETE FROM web_document_categories WHERE id = ?");
                $stmt->execute([$category_id]);
                $message = 'ลบประเภทเอกสารสำเร็จ';
                $message_type = 'success';
            }
        } catch (PDOException $e) {
            $message = 'เกิดข้อผิดพลาด: ' . $e->getMessage();
            $message_type = 'error';
        }
    }
    $_SESSION['category_message'] = $message;
    $_SESSION['category_message_type'] = $message_type;
    header('Location: ' . BASE_PATH . '/page/admin/admin_document.php?action=' . $action . '&id=' . $id . '&cat_msg=1');
    exit;
}

// ============================================================
// จัดการ Session message สำหรับประเภทเอกสาร
// ============================================================
if (isset($_SESSION['category_message']) && isset($_GET['cat_msg'])) {
    $message = $_SESSION['category_message'];
    $message_type = $_SESSION['category_message_type'] ?? 'success';
    unset($_SESSION['category_message']);
    unset($_SESSION['category_message_type']);
}

// ============================================================
// จัดการ Action: PUBLISH
// ============================================================
if ($action === 'publish' && $id > 0) {
    try {
        $stmt = $pdo->prepare("UPDATE web_documents SET status = 'published' WHERE id = ?");
        $stmt->execute([$id]);
        $message = 'เผยแพร่เอกสารสำเร็จ';
        $message_type = 'success';
    } catch (PDOException $e) {
        $message = 'เกิดข้อผิดพลาดในการเผยแพร่เอกสาร';
        $message_type = 'error';
    }
    header('Location: ' . BASE_PATH . '/page/admin/admin_document.php?msg=' . urlencode($message) . '&type=' . $message_type);
    exit;
}

// ============================================================
// จัดการ Action: UNPUBLISH
// ============================================================
if ($action === 'unpublish' && $id > 0) {
    try {
        $stmt = $pdo->prepare("UPDATE web_documents SET status = 'draft' WHERE id = ?");
        $stmt->execute([$id]);
        $message = 'ยกเลิกการเผยแพร่เอกสารสำเร็จ';
        $message_type = 'success';
    } catch (PDOException $e) {
        $message = 'เกิดข้อผิดพลาด';
        $message_type = 'error';
    }
    header('Location: ' . BASE_PATH . '/page/admin/admin_document.php?msg=' . urlencode($message) . '&type=' . $message_type);
    exit;
}

// ============================================================
// จัดการ Action: DELETE
// ============================================================
if ($action === 'delete' && $id > 0) {
    try {
        // ดึงข้อมูลไฟล์ก่อนลบ
        $stmt = $pdo->prepare("SELECT file_path FROM web_documents WHERE id = ?");
        $stmt->execute([$id]);
        $document = $stmt->fetch();
        
        if ($document && !empty($document['file_path'])) {
            $full_path = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $document['file_path'];
            if (file_exists($full_path)) unlink($full_path);
        }
        
        $stmt = $pdo->prepare("DELETE FROM web_documents WHERE id = ?");
        $stmt->execute([$id]);
        $message = 'ลบเอกสารสำเร็จ';
        $message_type = 'success';
    } catch (PDOException $e) {
        error_log('Delete document error: ' . $e->getMessage());
        $message = 'เกิดข้อผิดพลาดในการลบเอกสาร';
        $message_type = 'error';
    }
    header('Location: ' . BASE_PATH . '/page/admin/admin_document.php?msg=' . urlencode($message) . '&type=' . $message_type);
    exit;
}

// ============================================================
// จัดการ Action: ADD
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add') {
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $category_id = !empty($_POST['category_id']) ? intval($_POST['category_id']) : null;
    $status = $_POST['status'] ?? 'draft';
    $link_url = trim($_POST['link_url'] ?? '');
    $created_by = $_SESSION['user_name'] ?? 'admin';

    // ตรวจสอบว่าเป็นเอกสารอัปโหลด หรือลิงก์ภายนอก
    $is_external_link = !empty($link_url);
    $has_upload_file = isset($_FILES['document_file']) && $_FILES['document_file']['error'] === UPLOAD_ERR_OK;

    if (empty($title)) {
        $message = 'กรุณากรอกชื่อเอกสาร';
        $message_type = 'error';
    } elseif (!$is_external_link && !$has_upload_file) {
        $message = 'กรุณาอัปโหลดไฟล์ หรือระบุลิงก์ภายนอก (Google Drive ฯลฯ)';
        $message_type = 'error';
    } elseif ($is_external_link && !filter_var($link_url, FILTER_VALIDATE_URL)) {
        $message = 'กรุณากรอก URL ให้ถูกต้อง (เช่น https://drive.google.com/...)';
        $message_type = 'error';
    } else {
        try {
            if ($is_external_link) {
                // ✅ กรณีลิงก์ภายนอก ไม่ต้องอัปโหลดไฟล์
                $stmt = $pdo->prepare("
                    INSERT INTO web_documents (title, description, link_url, file_path, original_name, file_size, file_type, category_id, status, created_by) 
                    VALUES (?, ?, ?, '', 'ลิงก์ภายนอก', 0, '', ?, ?, ?)
                ");
                $stmt->execute([
                    $title, $description, $link_url,
                    $category_id, $status, $created_by
                ]);
            } else {
                // ✅ กรณีอัปโหลดไฟล์
                $upload_result = uploadDocument($_FILES['document_file']);
                
                if (!$upload_result['success']) {
                    $message = $upload_result['error'];
                    $message_type = 'error';
                    // break out
                    $_SESSION['form_message'] = $message;
                    $_SESSION['form_message_type'] = $message_type;
                    header('Location: ' . BASE_PATH . '/page/admin/admin_document.php?action=add');
                    exit;
                }
                
                $stmt = $pdo->prepare("
                    INSERT INTO web_documents (title, description, link_url, file_path, original_name, file_size, file_type, category_id, status, created_by) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $title, $description, $link_url,
                    $upload_result['file_path'], $upload_result['original_name'],
                    $upload_result['file_size'], $upload_result['file_type'],
                    $category_id, $status, $created_by
                ]);
            }
            
            $message = 'เพิ่มเอกสารสำเร็จ';
            $message_type = 'success';
            
            header('Location: ' . BASE_PATH . '/page/admin/admin_document.php?msg=' . urlencode($message) . '&type=' . $message_type);
            exit;
        } catch (PDOException $e) {
            // ลบไฟล์ที่อัปโหลดไว้ (ถ้ามี)
            if (isset($upload_result) && $upload_result['success']) {
                $uploaded_file = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $upload_result['file_path'];
                if (file_exists($uploaded_file)) unlink($uploaded_file);
            }
            
            $message = 'เกิดข้อผิดพลาดในการบันทึกข้อมูล: ' . $e->getMessage();
            $message_type = 'error';
        }
    }
}

// ============================================================
// จัดการ Action: EDIT (POST)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'edit' && $id > 0) {
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $category_id = !empty($_POST['category_id']) ? intval($_POST['category_id']) : null;
    $status = $_POST['status'] ?? 'draft';
    $link_url = trim($_POST['link_url'] ?? '');

    if (empty($title)) {
        $message = 'กรุณากรอกชื่อเอกสาร';
        $message_type = 'error';
    } elseif (!empty($link_url) && !filter_var($link_url, FILTER_VALIDATE_URL)) {
        $message = 'กรุณากรอก URL ให้ถูกต้อง (เช่น https://drive.google.com/...)';
        $message_type = 'error';
    } else {
        try {
            $has_upload_file = isset($_FILES['document_file']) && $_FILES['document_file']['error'] === UPLOAD_ERR_OK;
            
            if ($has_upload_file) {
                // ✅ อัปโหลดไฟล์ใหม่
                $upload_result = uploadDocument($_FILES['document_file']);
                
                if (!$upload_result['success']) {
                    $message = $upload_result['error'];
                    $message_type = 'error';
                } else {
                    // ดึงไฟล์เก่าเพื่อลบ
                    $stmt = $pdo->prepare("SELECT file_path FROM web_documents WHERE id = ?");
                    $stmt->execute([$id]);
                    $old_doc = $stmt->fetch();
                    
                    if ($old_doc && !empty($old_doc['file_path'])) {
                        $old_file = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $old_doc['file_path'];
                        if (file_exists($old_file)) unlink($old_file);
                    }
                    
                    // อัปเดตข้อมูลพร้อมไฟล์ใหม่
                    $stmt = $pdo->prepare("
                        UPDATE web_documents SET 
                            title = ?, description = ?, link_url = ?, file_path = ?, original_name = ?, file_size = ?, file_type = ?, 
                            category_id = ?, status = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([
                        $title, $description, $link_url,
                        $upload_result['file_path'], $upload_result['original_name'],
                        $upload_result['file_size'], $upload_result['file_type'],
                        $category_id, $status, $id
                    ]);
                    
                    $message = 'แก้ไขเอกสารสำเร็จ';
                    $message_type = 'success';
                }
            } else {
                // ✅ อัปเดตเฉพาะข้อมูล ไม่เปลี่ยนไฟล์
                $stmt = $pdo->prepare("
                    UPDATE web_documents SET 
                        title = ?, description = ?, link_url = ?, category_id = ?, status = ?
                    WHERE id = ?
                ");
                $stmt->execute([$title, $description, $link_url, $category_id, $status, $id]);
                
                $message = 'แก้ไขเอกสารสำเร็จ';
                $message_type = 'success';
            }
            
            if ($message_type === 'success') {
                header('Location: ' . BASE_PATH . '/page/admin/admin_document.php?msg=' . urlencode($message) . '&type=' . $message_type);
                exit;
            }
        } catch (PDOException $e) {
            error_log('Edit document error: ' . $e->getMessage());
            $message = 'เกิดข้อผิดพลาดในการแก้ไขเอกสาร';
            $message_type = 'error';
        }
    }
}

// ============================================================
// ดึงข้อมูลตาม action
// ============================================================
$categories = getDocumentCategories($pdo);
$documentList = [];
$edit_data = null;
$totalDocuments = 0;
$totalNews = 0;
$totalEvents = 0;

if ($action === 'list' || $action === '') {
    try {
        $stmt = $pdo->query("
            SELECT d.*, c.name as category_name
            FROM web_documents d
            LEFT JOIN web_document_categories c ON d.category_id = c.id
            ORDER BY d.created_at DESC
        ");
        $documentList = $stmt->fetchAll();
        $totalDocuments = count($documentList);
    } catch (PDOException $e) {
        error_log('Fetch documents error: ' . $e->getMessage());
        $documentList = [];
        $totalDocuments = 0;
    }
}

if ($action === 'edit' && $id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM web_documents WHERE id = ?");
        $stmt->execute([$id]);
        $edit_data = $stmt->fetch();
        if (!$edit_data) {
            header('Location: ' . BASE_PATH . '/page/admin/admin_document.php?msg=' . urlencode('ไม่พบเอกสาร') . '&type=error');
            exit;
        }
    } catch (PDOException $e) {
        header('Location: ' . BASE_PATH . '/page/admin/admin_document.php?msg=' . urlencode('เกิดข้อผิดพลาด') . '&type=error');
        exit;
    }
}

// ดึงข้อมูลสถิติ
if (!isset($totalDocuments)) {
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM web_documents");
        $totalDocuments = $stmt->fetchColumn();
    } catch (PDOException $e) {
        $totalDocuments = 0;
    }
}

// ดึงข้อมูลสถิติภาพ
$totalImages = 0;
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM web_images");
    $totalImages = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalImages = 0;
}

try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM web_news");
    $totalNews = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalNews = 0;
}
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM web_events");
    $totalEvents = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalEvents = 0;
}

// ตรวจสอบ message จาก session (กรณี add แล้ว error)
if (isset($_SESSION['form_message'])) {
    $message = $_SESSION['form_message'];
    $message_type = $_SESSION['form_message_type'];
    unset($_SESSION['form_message'], $_SESSION['form_message_type']);
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>จัดการเอกสาร - สำนักงานสาธารณสุขอำเภอเทพา</title>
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
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php" class="active"><i class="fas fa-file-alt"></i> จัดการเอกสาร <span class="badge-menu"><?php echo $totalDocuments; ?></span></a></li>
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
            <!-- ===== TOPBAR ===== -->
            <div class="topbar">
                <div class="page-title"><button type="button" class="lte-push" id="ltePushBtn" aria-label="ยุบ/ขยายเมนู" title="ยุบ/ขยายเมนู"><i class="fas fa-bars"></i></button>
                    <i class="fas fa-file-alt"></i>
                    <h2>
                        <?php
                        if ($action === 'add') echo 'เพิ่มเอกสารใหม่';
                        elseif ($action === 'edit') echo 'แก้ไขเอกสาร';
                        else echo 'จัดการเอกสาร';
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
                <?php if ($action === 'list' || $action === ''): ?>
                    <span>จัดการเอกสาร</span>
                <?php elseif ($action === 'add'): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php">จัดการเอกสาร</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>เพิ่มเอกสาร</span>
                <?php elseif ($action === 'edit'): ?>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php">จัดการเอกสาร</a>
                    <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                    <span>แก้ไขเอกสาร</span>
                <?php endif; ?>
            </div>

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
            ADD: ฟอร์มเพิ่มเอกสาร
            ============================================================ -->
            <?php if ($action === 'add'): ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-file-upload"></i> ฟอร์มเพิ่มเอกสาร</h3>
                    </div>
                    <form method="POST" action="<?php echo BASE_PATH; ?>/page/admin/admin_document.php?action=add" enctype="multipart/form-data" id="addForm">
                        <div class="form-group">
                            <label for="title">ชื่อเอกสาร <span class="required">*</span></label>
                            <input type="text" id="title" name="title" placeholder="เช่น รายงานการประชุมเดือนมกราคม 2568" required>
                        </div>
                        <div class="form-group">
                            <label for="description">รายละเอียดเอกสาร</label>
                            <textarea id="description" name="description" rows="4" placeholder="คำอธิบายสั้นๆ เกี่ยวกับเอกสารนี้"></textarea>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <div class="category-header">
                                    <label for="category_id">หมวดหมู่เอกสาร</label>
                                    <button type="button" class="btn-category" id="btnManageCategory" data-action="add">
                                        <i class="fas fa-cog"></i> จัดการหมวดหมู่
                                    </button>
                                </div>
                                <select id="category_id" name="category_id">
                                    <option value="">-- ไม่ระบุหมวดหมู่ --</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?php echo $cat['id']; ?>"><?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="status">สถานะ</label>
                                <select id="status" name="status">
                                    <option value="published">เผยแพร่</option>
                                    <option value="draft">ฉบับร่าง</option>
                                </select>
                            </div>
                        </div>

                        <!-- ===== แหล่งที่มาเอกสาร (Toggle) ===== -->
                        <div class="form-group">
                            <label>แหล่งที่มาเอกสาร <span class="required">*</span></label>
                            <div class="source-toggle" id="sourceToggle">
                                <button type="button" class="active" data-source="upload" id="btnUploadSource">
                                    <i class="fas fa-cloud-upload-alt"></i> อัปโหลดไฟล์
                                </button>
                                <button type="button" data-source="link" id="btnLinkSource">
                                    <i class="fas fa-link"></i> ลิงก์ภายนอก
                                </button>
                            </div>
                        </div>

                        <!-- === ส่วนอัปโหลดไฟล์ === -->
                        <div id="uploadSection">
                            <div class="form-group">
                                <label>ไฟล์เอกสาร <span class="required">*</span> <small style="color:#888;font-weight:400;">(PDF, Word, Excel, PowerPoint, ZIP, รูปภาพ ขนาดสูงสุด 50MB)</small></label>
                                <div class="upload-zone" id="dropZone">
                                    <i class="fas fa-cloud-upload-alt"></i>
                                    <p>คลิกเพื่อเลือกไฟล์ หรือลากไฟล์มาวางที่นี่</p>
                                    <p style="font-size:0.8rem;color:#888;">รองรับไฟล์ .pdf .doc .docx .xls .xlsx .ppt .pptx .zip .rar .txt .jpg .png</p>
                                    <input type="file" name="document_file" id="fileInput" style="display:none;" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.txt,.jpg,.jpeg,.png">
                                </div>
                                <div id="filePreview" style="margin-top:10px;"></div>
                            </div>
                        </div>

                        <!-- === ส่วนลิงก์ภายนอก === -->
                        <div id="linkSection" style="display:none;">
                            <div class="form-group">
                                <label for="link_url">ลิงก์เอกสารภายนอก <span class="required">*</span></label>
                                <input type="url" id="link_url" name="link_url" placeholder="https://drive.google.com/file/d/... หรือ https://1drv.ms/..." style="border-color:#e65100;">
                                <div class="help-text">
                                    <i class="fas fa-info-circle"></i> 
                                    วางลิงก์ Google Drive, OneDrive, Dropbox หรือลิงก์อื่นๆ ที่ต้องการให้ผู้ใช้เข้าถึงเอกสาร
                                </div>
                            </div>
                        </div>

                        <div class="form-actions">
                            <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> บันทึกเอกสาร</button>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php" class="btn btn-secondary"><i class="fas fa-times"></i> ยกเลิก</a>
                        </div>
                    </form>
                </div>

            <!-- ============================================================
            EDIT: ฟอร์มแก้ไขเอกสาร
            ============================================================ -->
            <?php elseif ($action === 'edit' && $edit_data): 
                $has_file = !empty($edit_data['file_path']) && $edit_data['original_name'] !== 'ลิงก์ภายนอก';
                $has_link = !empty($edit_data['link_url']);
                $ext = strtolower(pathinfo($edit_data['original_name'], PATHINFO_EXTENSION));
            ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-edit"></i> ฟอร์มแก้ไขเอกสาร</h3>
                    </div>
                    <form method="POST" action="<?php echo BASE_PATH; ?>/page/admin/admin_document.php?action=edit&id=<?php echo $id; ?>" enctype="multipart/form-data" id="editForm">
                        <div class="form-group">
                            <label for="title">ชื่อเอกสาร <span class="required">*</span></label>
                            <input type="text" id="title" name="title" value="<?php echo htmlspecialchars($edit_data['title'], ENT_QUOTES, 'UTF-8'); ?>" required>
                        </div>
                        <div class="form-group">
                            <label for="description">รายละเอียดเอกสาร</label>
                            <textarea id="description" name="description" rows="4"><?php echo htmlspecialchars($edit_data['description'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <div class="category-header">
                                    <label for="category_id">หมวดหมู่เอกสาร</label>
                                    <button type="button" class="btn-category" id="btnManageCategoryEdit" data-action="add">
                                        <i class="fas fa-cog"></i> จัดการหมวดหมู่
                                    </button>
                                </div>
                                <select id="category_id" name="category_id">
                                    <option value="">-- ไม่ระบุหมวดหมู่ --</option>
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
                                    <option value="published" <?php echo ($edit_data['status'] === 'published') ? 'selected' : ''; ?>>เผยแพร่</option>
                                    <option value="draft" <?php echo ($edit_data['status'] === 'draft') ? 'selected' : ''; ?>>ฉบับร่าง</option>
                                </select>
                            </div>
                        </div>
                        
                        <!-- ===== ลิงก์ภายนอก (แสดง/แก้ไข) ===== -->
                        <div class="form-group">
                            <label for="link_url">ลิงก์เอกสารภายนอก <small style="color:#888;font-weight:400;">(เช่น Google Drive)</small></label>
                            <input type="url" id="link_url" name="link_url" placeholder="https://drive.google.com/file/d/..." value="<?php echo htmlspecialchars($edit_data['link_url'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                            <div class="help-text">
                                <i class="fas fa-info-circle"></i> 
                                ใส่ลิงก์ Google Drive, OneDrive, Dropbox หรือลิงก์อื่นๆ (ถ้ามี)
                            </div>
                        </div>

                        <?php if ($has_link): ?>
                        <div class="link-info">
                            <i class="fas fa-external-link-alt"></i>
                            <a href="<?php echo htmlspecialchars($edit_data['link_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="link-url">
                                <?php echo htmlspecialchars($edit_data['link_url'], ENT_QUOTES, 'UTF-8'); ?>
                            </a>
                            <a href="<?php echo htmlspecialchars($edit_data['link_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="btn-sm btn-external">
                                <i class="fas fa-external-link-alt"></i> เปิดลิงก์
                            </a>
                        </div>
                        <?php endif; ?>
                        
                        <!-- ไฟล์ปัจจุบัน (ถ้ามี) -->
                        <?php if ($has_file): ?>
                        <div class="form-group">
                            <label>ไฟล์ปัจจุบัน</label>
                            <div class="current-file">
                                <div class="file-icon-display">
                                    <i class="fas <?php echo getFileIcon($edit_data['original_name']); ?>" style="color: <?php echo $ext === 'pdf' ? '#c62828' : '#1565c0'; ?>;"></i>
                                </div>
                                <div class="file-details">
                                    <div class="file-name-display">
                                        <i class="fas <?php echo getFileIcon($edit_data['original_name']); ?>"></i>
                                        <?php echo htmlspecialchars($edit_data['original_name'], ENT_QUOTES, 'UTF-8'); ?>
                                    </div>
                                    <div class="file-meta">
                                        <?php echo formatFileSize($edit_data['file_size']); ?> | 
                                        อัปโหลดเมื่อ <?php echo date('d/m/Y H:i', strtotime($edit_data['created_at'])); ?> |
                                        ดาวน์โหลด <?php echo $edit_data['download_count']; ?> ครั้ง
                                    </div>
                                </div>
                                <a href="<?php echo BASE_PATH . '/' . $edit_data['file_path']; ?>" class="btn-sm btn-download" target="_blank" rel="noopener noreferrer">
                                    <i class="fas fa-download"></i> ดาวน์โหลด
                                </a>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- อัปโหลดไฟล์ใหม่ -->
                        <div class="form-group">
                            <label>เปลี่ยนไฟล์เอกสาร <small style="color:#888;font-weight:400;">(เว้นว่างไว้หากไม่ต้องการเปลี่ยน)</small></label>
                            <div class="upload-zone" id="dropZoneEdit">
                                <i class="fas fa-cloud-upload-alt"></i>
                                <p>คลิกเพื่อเลือกไฟล์ใหม่ หรือลากไฟล์มาวางที่นี่</p>
                                <input type="file" name="document_file" id="fileInputEdit" style="display:none;" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.txt,.jpg,.jpeg,.png">
                            </div>
                            <div id="filePreviewEdit" style="margin-top:10px;"></div>
                        </div>

                        <div class="form-actions">
                            <button type="submit" class="btn btn-sm btn-warning"><i class="fas fa-edit"></i> แก้ไข</button>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php" class="btn btn-secondary"><i class="fas fa-times"></i> ยกเลิก</a>
                        </div>
                    </form>

                    <!-- ===== DELETE BUTTON ===== -->
                    <div class="delete-section">
                        <button type="button" class="btn btn-danger" id="deleteDocumentBtn">
                            <i class="fas fa-trash-alt"></i> ลบเอกสารนี้
                        </button>
                        <p style="color:#999; font-size:0.8rem; margin-top:8px;">
                            <i class="fas fa-exclamation-triangle" style="color:#c62828;"></i> 
                            การลบเอกสารจะลบไฟล์ออกจากเซิร์ฟเวอร์อย่างถาวร
                        </p>
                    </div>
                </div>

            <!-- ============================================================
            LIST: รายการเอกสาร (Default)
            ============================================================ -->
            <?php else: ?>
                <!-- Stats Cards -->
                <div class="stats-row">
                    <div class="stat-card">
                        <div class="stat-icon blue"><i class="fas fa-file-alt"></i></div>
                        <div class="stat-info">
                            <div class="stat-number"><?php echo $totalDocuments; ?></div>
                            <div class="stat-label">เอกสารทั้งหมด</div>
                        </div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon green"><i class="fas fa-check-circle"></i></div>
                        <div class="stat-info">
                            <?php 
                            $published_count = 0;
                            foreach ($documentList as $doc) {
                                if ($doc['status'] === 'published') $published_count++;
                            }
                            ?>
                            <div class="stat-number"><?php echo $published_count; ?></div>
                            <div class="stat-label">เอกสารที่เผยแพร่</div>
                        </div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon orange"><i class="fas fa-download"></i></div>
                        <div class="stat-info">
                            <?php 
                            $total_downloads = array_sum(array_column($documentList, 'download_count'));
                            ?>
                            <div class="stat-number"><?php echo number_format($total_downloads); ?></div>
                            <div class="stat-label">ดาวน์โหลดทั้งหมด</div>
                        </div>
                    </div>
                </div>

                <!-- Document Table -->
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-list"></i> รายการเอกสารทั้งหมด</h3>
                        <div style="display:flex; gap:8px; flex-wrap:wrap;">
                            <button type="button" class="btn-category" id="btnManageCategoryList">
                                <i class="fas fa-cog"></i> จัดการหมวดหมู่
                            </button>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_link.php" class="btn-add" style="background:linear-gradient(135deg,#2e7d32,#4caf50);"><i class="fas fa-link"></i> จัดการลิงก์</a>
                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php?action=add" class="btn-add"><i class="fas fa-plus"></i> เพิ่มเอกสาร</a>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>ชื่อเอกสาร</th>
                                    <th>หมวดหมู่</th>
                                    <th>ไฟล์/ลิงก์</th>
                                    <th>ขนาด</th>
                                    <th>ดาวน์โหลด</th>
                                    <th>สถานะ</th>
                                    <th style="width:220px; min-width:180px;">จัดการ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($documentList)): ?>
                                    <?php foreach ($documentList as $row): 
                                        $is_external = !empty($row['link_url']);
                                        $docExt = $is_external ? '' : strtolower(pathinfo($row['original_name'], PATHINFO_EXTENSION));
                                        $iconClass = 'file-icon-other';
                                        if ($is_external) {
                                            $iconClass = 'file-icon-link';
                                        } elseif (in_array($docExt, ['pdf'])) {
                                            $iconClass = 'file-icon-pdf';
                                        } elseif (in_array($docExt, ['doc', 'docx'])) {
                                            $iconClass = 'file-icon-word';
                                        } elseif (in_array($docExt, ['xls', 'xlsx'])) {
                                            $iconClass = 'file-icon-excel';
                                        } elseif (in_array($docExt, ['ppt', 'pptx'])) {
                                            $iconClass = 'file-icon-powerpoint';
                                        } elseif (in_array($docExt, ['zip', 'rar'])) {
                                            $iconClass = 'file-icon-archive';
                                        } elseif (in_array($docExt, ['jpg', 'jpeg', 'png', 'gif'])) {
                                            $iconClass = 'file-icon-image';
                                        }
                                    ?>
                                        <tr>
                                            <td><?php echo $row['id']; ?></td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                                <?php if (!empty($row['description'])): ?>
                                                    <br><small style="color:#888;"><?php echo htmlspecialchars(mb_substr($row['description'], 0, 60, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>...</small>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo htmlspecialchars($row['category_name'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td>
                                                <?php if ($is_external): ?>
                                                    <div class="file-info-cell">
                                                        <div class="file-icon-cell <?php echo $iconClass; ?>">
                                                            <i class="fas fa-link"></i>
                                                        </div>
                                                        <a href="<?php echo htmlspecialchars($row['link_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" style="font-size:0.85rem;color:#1565c0;">
                                                            <i class="fas fa-external-link-alt"></i> ลิงก์ภายนอก
                                                        </a>
                                                    </div>
                                                <?php else: ?>
                                                    <div class="file-info-cell">
                                                        <div class="file-icon-cell <?php echo $iconClass; ?>">
                                                            <i class="fas <?php echo getFileIcon($row['original_name']); ?>"></i>
                                                        </div>
                                                        <span style="font-size:0.85rem;"><?php echo htmlspecialchars($row['original_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo $is_external ? '<span style="color:#e65100;">🔗 ลิงก์</span>' : formatFileSize($row['file_size']); ?></td>
                                            <td><span class="status-badge status-published"><?php echo $row['download_count']; ?> ครั้ง</span></td>
                                            <td>
                                                <span class="status-badge <?php echo $row['status'] === 'published' ? 'status-published' : 'status-draft'; ?>">
                                                    <?php echo $row['status'] === 'published' ? 'เผยแพร่' : 'ฉบับร่าง'; ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php if ($is_external): ?>
                                                    <a href="<?php echo htmlspecialchars($row['link_url'], ENT_QUOTES, 'UTF-8'); ?>" class="btn-sm btn-external" target="_blank" rel="noopener noreferrer" title="เปิดลิงก์">
                                                        <i class="fas fa-external-link-alt"></i>
                                                    </a>
                                                <?php else: ?>
                                                    <a href="<?php echo BASE_PATH . '/' . $row['file_path']; ?>" class="btn-sm btn-download" target="_blank" rel="noopener noreferrer" title="ดาวน์โหลด">
                                                        <i class="fas fa-download"></i>
                                                    </a>
                                                <?php endif; ?>
                                                <a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php?action=edit&id=<?php echo $row['id']; ?>" class="btn-sm btn-edit">
                                                    <i class="fas fa-edit"></i> แก้ไข
                                                </a>
                                                <?php if ($row['status'] === 'draft'): ?>
                                                    <button type="button" class="btn-sm btn-view publish-btn" data-id="<?php echo $row['id']; ?>" data-title="<?php echo htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8'); ?>">
                                                        <i class="fas fa-check-circle"></i> เผยแพร่
                                                    </button>
                                                <?php else: ?>
                                                    <button type="button" class="btn-sm unpublish-btn" data-id="<?php echo $row['id']; ?>" data-title="<?php echo htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8'); ?>" style="background:#ff9800;color:white;">
                                                        <i class="fas fa-eye-slash"></i>
                                                    </button>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="8" style="text-align:center; padding: 30px 0; color: #999;">
                                            <i class="fas fa-folder-open" style="font-size:2rem;display:block;margin-bottom:8px;color:#ddd;"></i>
                                            ยังไม่มีเอกสารในระบบ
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
    MODAL CRUD ประเภทเอกสาร
    ============================================================ -->
    <div class="category-modal-overlay" id="categoryModal">
        <div class="category-modal-box">
            <div class="modal-header">
                <h3><i class="fas fa-folder"></i> จัดการหมวดหมู่เอกสาร</h3>
                <button class="modal-close" id="closeCategoryModal">&times;</button>
            </div>

            <form method="POST" id="addCategoryForm" action="process_document.php?action=category_save">
                <input type="hidden" name="action" value="category_save">
                <input type="hidden" name="current_action" value="<?php echo $action; ?>">
                <input type="hidden" name="current_id" value="<?php echo $id; ?>">
                <div style="display:flex; gap:10px; margin-bottom:20px;">
                    <input type="text" name="category_name" id="newCategoryName" placeholder="ชื่อหมวดหมู่เอกสาร..." style="flex:1; padding:10px 14px; border:2px solid #eef0f4; border-radius:var(--radius-sm); font-family:'Kanit',sans-serif; font-size:0.95rem;">
                    <button type="submit" class="btn btn-primary" style="padding:10px 24px; white-space:nowrap;"><i class="fas fa-plus"></i> เพิ่ม</button>
                </div>
            </form>

            <div style="max-height:300px; overflow-y:auto;">
                <table class="category-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>ชื่อหมวดหมู่</th>
                            <th style="width:150px;">จัดการ</th>
                        </tr>
                    </thead>
                    <tbody id="categoryTableBody">
                        <?php $cat_list = getDocumentCategories($pdo); ?>
                        <?php if (!empty($cat_list)): ?>
                            <?php foreach ($cat_list as $cat): ?>
                                <tr id="cat-row-<?php echo $cat['id']; ?>">
                                    <td><?php echo $cat['id']; ?></td>
                                    <td id="cat-name-<?php echo $cat['id']; ?>"><?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>
                                        <button type="button" class="btn-sm-cat btn-edit-cat" onclick="editCategory(<?php echo $cat['id']; ?>, '<?php echo htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8'); ?>')">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <button type="button" class="btn-sm-cat btn-delete-cat" data-id="<?php echo $cat['id']; ?>" data-name="<?php echo htmlspecialchars($cat['name'], ENT_QUOTES); ?>"><i class="fas fa-trash"></i></button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="3" style="text-align:center;padding:20px;color:#999;">ยังไม่มีหมวดหมู่เอกสาร</td></tr>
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

            // ===== SOURCE TOGGLE (Add Page) =====
            <?php if ($action === 'add'): ?>
            const sourceToggle = document.getElementById('sourceToggle');
            const btnUploadSource = document.getElementById('btnUploadSource');
            const btnLinkSource = document.getElementById('btnLinkSource');
            const uploadSection = document.getElementById('uploadSection');
            const linkSection = document.getElementById('linkSection');
            const fileInput = document.getElementById('fileInput');
            const linkInput = document.getElementById('link_url');

            if (sourceToggle && btnUploadSource && btnLinkSource) {
                btnUploadSource.addEventListener('click', function() {
                    btnUploadSource.classList.add('active');
                    btnLinkSource.classList.remove('active');
                    uploadSection.style.display = 'block';
                    linkSection.style.display = 'none';
                    linkInput.value = '';
                });

                btnLinkSource.addEventListener('click', function() {
                    btnLinkSource.classList.add('active');
                    btnUploadSource.classList.remove('active');
                    uploadSection.style.display = 'none';
                    linkSection.style.display = 'block';
                    fileInput.value = '';
                    document.getElementById('filePreview').innerHTML = '';
                });
            }

            // ===== DRAG & DROP =====
            const dropZone = document.getElementById('dropZone');
            const filePreview = document.getElementById('filePreview');

            if (dropZone && fileInput) {
                dropZone.addEventListener('click', function() { fileInput.click(); });
                dropZone.addEventListener('dragover', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#0d47a1';
                    this.style.background = '#bbdefb';
                });
                dropZone.addEventListener('dragleave', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#1565c0';
                    this.style.background = '#e3f2fd';
                });
                dropZone.addEventListener('drop', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#1565c0';
                    this.style.background = '#e3f2fd';
                    if (e.dataTransfer.files.length) {
                        fileInput.files = e.dataTransfer.files;
                        showFileSelected(fileInput.files[0], filePreview);
                    }
                });
                fileInput.addEventListener('change', function() {
                    if (this.files.length > 0) {
                        showFileSelected(this.files[0], filePreview);
                    }
                });
            }

            function showFileSelected(file, preview) {
                const sizeMB = (file.size / (1024 * 1024)).toFixed(2);
                preview.innerHTML = `
                    <div class="file-selected">
                        <i class="fas fa-file"></i> ${file.name} (${sizeMB} MB)
                    </div>
                `;
            }
            <?php endif; ?>

            // ===== DRAG & DROP (EDIT) =====
            <?php if ($action === 'edit'): ?>
            const dropZoneEdit = document.getElementById('dropZoneEdit');
            const fileInputEdit = document.getElementById('fileInputEdit');
            const filePreviewEdit = document.getElementById('filePreviewEdit');

            if (dropZoneEdit && fileInputEdit) {
                dropZoneEdit.addEventListener('click', function() { fileInputEdit.click(); });
                dropZoneEdit.addEventListener('dragover', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#0d47a1';
                    this.style.background = '#bbdefb';
                });
                dropZoneEdit.addEventListener('dragleave', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#1565c0';
                    this.style.background = '#e3f2fd';
                });
                dropZoneEdit.addEventListener('drop', function(e) {
                    e.preventDefault();
                    this.style.borderColor = '#1565c0';
                    this.style.background = '#e3f2fd';
                    if (e.dataTransfer.files.length) {
                        fileInputEdit.files = e.dataTransfer.files;
                        showFileSelectedEdit(fileInputEdit.files[0], filePreviewEdit);
                    }
                });
                fileInputEdit.addEventListener('change', function() {
                    if (this.files.length > 0) {
                        showFileSelectedEdit(this.files[0], filePreviewEdit);
                    }
                });
            }

            function showFileSelectedEdit(file, preview) {
                const sizeMB = (file.size / (1024 * 1024)).toFixed(2);
                preview.innerHTML = `
                    <div class="file-selected">
                        <i class="fas fa-file"></i> ไฟล์ใหม่: ${file.name} (${sizeMB} MB)
                    </div>
                `;
            }
            <?php endif; ?>

            // ===== CATEGORY MODAL =====
            const categoryModal = document.getElementById('categoryModal');
            const btnManageCategory = document.getElementById('btnManageCategory');
            const btnManageCategoryEdit = document.getElementById('btnManageCategoryEdit');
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
            if (btnManageCategoryEdit) {
                btnManageCategoryEdit.addEventListener('click', openCategoryModal);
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
            
            // Handle category form submission via AJAX
            const addCategoryForm = document.getElementById('addCategoryForm');
            if (addCategoryForm) {
                addCategoryForm.addEventListener('submit', function(e) {
                    e.preventDefault();
                    const formData = new FormData(this);
                    
                    // Show loading
                    const submitBtn = this.querySelector('button[type="submit"]');
                    const originalText = submitBtn.innerHTML;
                    submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> กำลังบันทึก...';
                    submitBtn.disabled = true;
                    
                    fetch('process_document.php?action=category_save', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        submitBtn.innerHTML = originalText;
                        submitBtn.disabled = false;
                        
                        if (data.success) {
                            Swal.fire({
                                icon: 'success',
                                title: 'สำเร็จ!',
                                text: data.message,
                                confirmButtonColor: '#d32f2f',
                                confirmButtonText: 'ตกลง'
                            });
                            closeCategoryModalFunc();
                            // Reload page to refresh category list
                            location.reload();
                        } else {
                            Swal.fire({
                                icon: 'error',
                                title: 'ข้อผิดพลาด!',
                                text: data.error,
                                confirmButtonColor: '#d32f2f',
                                confirmButtonText: 'ตกลง'
                            });
                        }
                    })
                    .catch(error => {
                        submitBtn.innerHTML = originalText;
                        submitBtn.disabled = false;
                        Swal.fire({
                            icon: 'error',
                            title: 'ข้อผิด!',
                            text: 'ไม่สามารถเชื่อมต่อเซิร์ฟเวอร์ได้',
                            confirmButtonColor: '#d32f2f',
                            confirmButtonText: 'ตกลง'
                        });
                    });
                });
            }
            
            // Handle category edit
            window.editCategory = function(id, name) {
                // Pre-fill form with category data
                document.getElementById('newCategoryName').value = name;
                // Set form action to update
                const form = document.getElementById('addCategoryForm');
                form.dataset.action = 'edit';
                form.dataset.id = id;
                
                // Show modal
                openCategoryModal();
            };
            
            // Handle category delete with SweetAlert
            document.addEventListener('click', function(e) {
                if (e.target.classList.contains('btn-delete-cat')) {
                    const row = e.target.closest('tr');
                    const catId = row.querySelector('td:first-child').textContent.trim();
                    const catName = row.querySelector('td:nth-child(2)').textContent.trim();
                    
                    Swal.fire({
                        title: 'กรุณายืนยัน!',
                        text: 'คุณแน่ใจว่าต้องการ "' + catName + '"? การจะไม่สามารถย้อนกลับได้',
                        icon: 'warning',
                        showCancelButton: true,
                        showConfirmButton: true,
                        confirmButtonColor: '#d32f2f',
                        confirmButtonText: 'ใช่, ลบเลย!',
                        cancelButtonText: 'ยกเลิก'
                    }).then((result) => {
                        if (result.isConfirmed) {
                            fetch('process_document.php?action=category_delete', {
                                method: 'POST',
                                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                                body: 'category_id=' + catId
                            })
                            .then(response => response.json())
                            .then(data => {
                                if (data.success) {
                                    Swal.fire({
                                        icon: 'success',
                                        title: 'ลบสำเร็จ!',
                                        text: data.message,
                                        confirmButtonColor: '#d32f2f',
                                        confirmButtonText: 'ตกลง'
                                    });
                                    location.reload();
                                } else {
                                    Swal.fire({
                                        icon: 'error',
                                        title: 'ข้อผิด!',
                                        text: data.error,
                                        confirmButtonColor: '#d32f2f',
                                        confirmButtonText: 'ตกลง'
                                    });
                                }
                            });
                        }
                    });
                }
            });

            // ===== EDIT CATEGORY =====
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

            // ===== SweetAlert2: PUBLISH =====
            document.querySelectorAll('.publish-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const title = this.getAttribute('data-title');
                    
                    Swal.fire({
                        title: 'เผยแพร่เอกสาร?',
                        html: `คุณต้องการเผยแพร่ <strong>"${title}"</strong> หรือไม่?`,
                        icon: 'question',
                        showCancelButton: true,
                        confirmButtonColor: '#2e7d32',
                        cancelButtonColor: '#6c757d',
                        confirmButtonText: 'ใช่, เผยแพร่เลย!',
                        cancelButtonText: 'ยกเลิก'
                    }).then((result) => {
                        if (result.isConfirmed) {
                            window.location.href = '<?php echo BASE_PATH; ?>/page/admin/admin_document.php?action=publish&id=' + id;
                        }
                    });
                });
            });

            // ===== SweetAlert2: UNPUBLISH =====
            document.querySelectorAll('.unpublish-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const title = this.getAttribute('data-title');
                    
                    Swal.fire({
                        title: 'ยกเลิกการเผยแพร่?',
                        html: `คุณต้องการยกเลิกการเผยแพร่ <strong>"${title}"</strong> หรือไม่?`,
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonColor: '#ff9800',
                        cancelButtonColor: '#6c757d',
                        confirmButtonText: 'ใช่, ยกเลิกการเผยแพร่',
                        cancelButtonText: 'ยกเลิก'
                    }).then((result) => {
                        if (result.isConfirmed) {
                            window.location.href = '<?php echo BASE_PATH; ?>/page/admin/admin_document.php?action=unpublish&id=' + id;
                        }
                    });
                });
            });

            // ===== SweetAlert2: DELETE =====
            <?php if ($action === 'edit'): ?>
            const deleteBtn = document.getElementById('deleteDocumentBtn');
            if (deleteBtn) {
                deleteBtn.addEventListener('click', function() {
                    Swal.fire({
                        title: 'คุณแน่ใจหรือไม่?',
                        text: 'คุณกำลังจะลบเอกสารนี้พร้อมไฟล์ การดำเนินการนี้ไม่สามารถกู้คืนได้!',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonColor: '#c62828',
                        cancelButtonColor: '#6c757d',
                        confirmButtonText: 'ใช่, ลบเลย!',
                        cancelButtonText: 'ยกเลิก'
                    }).then((result) => {
                        if (result.isConfirmed) {
                            window.location.href = '<?php echo BASE_PATH; ?>/page/admin/admin_document.php?action=delete&id=<?php echo $id; ?>';
                        }
                    });
                });
            }
            <?php endif; ?>

            // ===== CATEGORY CRUD message =====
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