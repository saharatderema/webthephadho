<?php
/**
 * utility.php - ไฟล์ฟังก์ชันอรรถประโยชน์
 * สำนักงานสาธารณสุขอำเภอเทพา
 */

/**
 * ตรวจสอบว่าตารางมีอยู่ในฐานข้อมูลหรือไม่
 * 
 * @param PDO $pdo ออบเจ็กต์การเชื่อมต่อฐานข้อมูล
 * @param string $tableName ชื่อตารางที่ต้องการตรวจสอบ
 * @return bool คืนค่า true ถ้าตารางมีอยู่, false ถ้าไม่มี
 */
function tableExists($pdo, $tableName) {
    try {
        $pdo->query("SELECT 1 FROM $tableName LIMIT 1");
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * บันทึกประวัติการเข้าสู่ระบบ
 * 
 * @param PDO $pdo ออบเจ็กต์การเชื่อมต่อฐานข้อมูล
 * @param int $user_id ไอดีผู้ใช้
 * @param string $status สถานะ (success/failed)
 * @param string $ip_address ที่อยู่ IP
 */
function logLoginAttempt($pdo, $user_id, $status, $ip_address) {
    try {
        $stmt = $pdo->prepare("INSERT INTO login_attempts (user_id, attempt_status, ip_address, user_agent) VALUES (?, ?, ?, ?)");
        $stmt->execute([$user_id, $status, $ip_address, $_SERVER['HTTP_USER_AGENT']]);
    } catch (PDOException $e) {
        error_log("Login attempt logging failed: " . $e->getMessage());
    }
}