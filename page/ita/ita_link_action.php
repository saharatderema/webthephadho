<?php
// page/ita/ita_link_action.php
session_start();

require_once __DIR__ . '/../../config/db.php';
$pdo = getDBConnection();

// ดึง year ก่อนตรวจสอบการ login เพื่อใช้ใน return URL
$year = $_POST['year'] ?? 2569;

// ตรวจสอบการ login และสิทธิ์
if (!isset($_SESSION['user_id'])) {
    $_SESSION['message'] = 'กรุณาเข้าสู่ระบบก่อน';
    $_SESSION['message_type'] = 'danger';
    header('Location: ../../login.php?return=' . urlencode('page/ita/ita_detail.php?year=' . $year));
    exit;
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? '';

// ตรวจสอบสิทธิ์ (เฉพาะ admin)
if ($user_role !== 'admin') {
    $_SESSION['message'] = 'คุณไม่มีสิทธิ์ในการจัดการข้อมูลนี้';
    $_SESSION['message_type'] = 'danger';
    header('Location: ita_main.php');
    exit;
}

$action = $_POST['action'] ?? '';
$fiscal_year_id = $_POST['fiscal_year_id'] ?? null;

// ดึง fiscal_year_id ถ้าไม่ได้รับมา
if (!$fiscal_year_id && $year) {
    $stmt = $pdo->prepare("SELECT id FROM web_ita_fiscal_years WHERE year_code = ?");
    $stmt->execute([$year]);
    $fy = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($fy) {
        $fiscal_year_id = $fy['id'];
    }
}

try {
    switch ($action) {
        case 'add':
            // เพิ่มลิงก์ใหม่
            $structure_id = $_POST['structure_id'] ?? 0;
            $link_url = $_POST['link_url'] ?? '';
            $link_label = $_POST['link_label'] ?? 'คลิกเพื่อดูเอกสาร';
            $link_description = $_POST['link_description'] ?? '';
            
            if (empty($link_url)) {
                throw new Exception('กรุณากรอก URL ลิงก์');
            }
            
            // ตรวจสอบว่ามีลิงก์นี้แล้วหรือยัง
            $check = $pdo->prepare("SELECT id FROM web_ita_links WHERE structure_id = ? AND fiscal_year_id = ?");
            $check->execute([$structure_id, $fiscal_year_id]);
            if ($check->fetch()) {
                throw new Exception('มีลิงก์สำหรับรายการนี้แล้ว กรุณาแก้ไขแทน');
            }
            
            $stmt = $pdo->prepare("
                INSERT INTO web_ita_links (structure_id, fiscal_year_id, link_url, link_label, link_description, uploaded_by, upload_date)
                VALUES (?, ?, ?, ?, ?, ?, CURDATE())
            ");
            $stmt->execute([$structure_id, $fiscal_year_id, $link_url, $link_label, $link_description, $user_id]);
            
            // บันทึกประวัติ
            $history = $pdo->prepare("
                INSERT INTO web_ita_link_history (link_id, fiscal_year_id, user_id, action, new_link_url, notes)
                VALUES (LAST_INSERT_ID(), ?, ?, 'create', ?, 'เพิ่มลิงก์ใหม่')
            ");
            $history->execute([$fiscal_year_id, $user_id, $link_url]);
            
            $_SESSION['message'] = 'เพิ่มลิงก์สำเร็จ';
            $_SESSION['message_type'] = 'success';
            break;
            
        case 'edit':
            // แก้ไขลิงก์
            $link_id = $_POST['link_id'] ?? 0;
            $link_url = $_POST['link_url'] ?? '';
            $link_label = $_POST['link_label'] ?? 'คลิกเพื่อดูเอกสาร';
            $link_description = $_POST['link_description'] ?? '';
            
            if (empty($link_url)) {
                throw new Exception('กรุณากรอก URL ลิงก์');
            }
            
            // ดึงข้อมูลเก่า
            $old = $pdo->prepare("SELECT * FROM web_ita_links WHERE id = ?");
            $old->execute([$link_id]);
            $old_data = $old->fetch(PDO::FETCH_ASSOC);
            
            if (!$old_data) {
                throw new Exception('ไม่พบลิงก์ที่ต้องการแก้ไข');
            }
            
            $stmt = $pdo->prepare("
                UPDATE web_ita_links SET 
                    link_url = ?,
                    link_label = ?,
                    link_description = ?,
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$link_url, $link_label, $link_description, $link_id]);
            
            // บันทึกประวัติ
            $history = $pdo->prepare("
                INSERT INTO web_ita_link_history (link_id, fiscal_year_id, user_id, action, old_link_url, new_link_url, notes)
                VALUES (?, ?, ?, 'update', ?, ?, 'แก้ไขลิงก์')
            ");
            $history->execute([$link_id, $fiscal_year_id, $user_id, $old_data['link_url'], $link_url]);
            
            $_SESSION['message'] = 'อัปเดตลิงก์สำเร็จ';
            $_SESSION['message_type'] = 'success';
            break;
            
        case 'delete':
            // ลบลิงก์
            $link_id = $_POST['link_id'] ?? 0;
            
            // ดึงข้อมูลก่อนลบ
            $old = $pdo->prepare("SELECT * FROM web_ita_links WHERE id = ?");
            $old->execute([$link_id]);
            $old_data = $old->fetch(PDO::FETCH_ASSOC);
            
            if (!$old_data) {
                throw new Exception('ไม่พบลิงก์ที่ต้องการลบ');
            }
            
            // บันทึกประวัติ
            $history = $pdo->prepare("
                INSERT INTO web_ita_link_history (link_id, fiscal_year_id, user_id, action, old_link_url, notes)
                VALUES (?, ?, ?, 'delete', ?, 'ลบลิงก์')
            ");
            $history->execute([$link_id, $fiscal_year_id, $user_id, $old_data['link_url']]);
            
            $stmt = $pdo->prepare("DELETE FROM web_ita_links WHERE id = ?");
            $stmt->execute([$link_id]);
            
            $_SESSION['message'] = 'ลบลิงก์สำเร็จ';
            $_SESSION['message_type'] = 'success';
            break;
            
        default:
            throw new Exception('ไม่พบคำสั่งที่ต้องการ');
    }
} catch (Exception $e) {
    $_SESSION['message'] = $e->getMessage();
    $_SESSION['message_type'] = 'danger';
}

// กลับไปหน้ารายละเอียด
header('Location: ita_detail.php?year=' . $year);
exit;
?>