<?php
/**
 * ไฟล์ตั้งค่าฐานข้อมูล (ปรับปรุง)
 * สำนักงานสาธารณสุขอำเภอเทพา
 */

// ตรวจสอบ environment (production/development) - ใช้ค่าจาก config.php
$isProduction = (defined('ENVIRONMENT') ? ENVIRONMENT : 'production') === 'production';

// ตั้งค่าการแสดง error
error_reporting(E_ALL);
ini_set('display_errors', $isProduction ? '0' : '1');
ini_set('log_errors', '1');

// ตรวจสอบไฟล์ .env
$envFile = __DIR__ . '/../.env';
if (!file_exists($envFile)) {
    http_response_code(500);
    die('Server configuration error.'); // ไม่เปิดเผยรายละเอียด
}

// อ่าน .env (แบบ manual รองรับคอมเมนต์ # และ ; รวมถึงวงเล็บในคอมเมนต์)
$dotenv = [];
if (file_exists($envFile)) {
    $envLines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($envLines as $envLine) {
        $envLine = trim($envLine);
        if (empty($envLine) || substr($envLine, 0, 1) === '#' || substr($envLine, 0, 1) === ';') {
            continue;
        }
        if (strpos($envLine, '=') !== false) {
            $parts = explode('=', $envLine, 2);
            $dotenv[trim($parts[0])] = trim($parts[1] ?? '');
        }
    }
}
if (empty($dotenv)) {
    http_response_code(500);
    error_log('Invalid .env format');
    die('Server configuration error.');
}

// ตั้งค่าฐานข้อมูล
define('DB_HOST', $dotenv['DB_HOST'] ?? '');
define('DB_PORT', $dotenv['DB_PORT'] ?? '3306');
define('DB_NAME', $dotenv['DB_DATABASE'] ?? '');
define('DB_USER', $dotenv['DB_USERNAME'] ?? '');
define('DB_PASS', $dotenv['DB_PASSWORD'] ?? '');

// ตรวจสอบค่าจำเป็น
if (empty(DB_HOST) || empty(DB_NAME) || empty(DB_USER)) {
    http_response_code(500);
    die('Database configuration incomplete.');
}

// ============================================================
// การยืนยันตัวตนจากฐานกลาง (thephad_eds) — แบบที่ 1: สะพานบางในเว็บนี้
// ค่าเริ่มต้นปิด (fallback ไปตาราง users เดิม) เปิดด้วย USE_CENTRAL_AUTH=true ใน .env
// ถ้าไม่กำหนด AUTH_DB_* จะใช้ค่าการเชื่อมต่อเดิมและเปลี่ยนเฉพาะชื่อฐานข้อมูล
// ============================================================
define('USE_CENTRAL_AUTH', filter_var($dotenv['USE_CENTRAL_AUTH'] ?? 'false', FILTER_VALIDATE_BOOLEAN));
define('AUTH_DB_HOST', $dotenv['AUTH_DB_HOST'] ?? DB_HOST);
define('AUTH_DB_PORT', $dotenv['AUTH_DB_PORT'] ?? DB_PORT);
define('AUTH_DB_NAME', $dotenv['AUTH_DB_DATABASE'] ?? 'thephad_eds');
define('AUTH_DB_USER', $dotenv['AUTH_DB_USERNAME'] ?? DB_USER);
define('AUTH_DB_PASS', $dotenv['AUTH_DB_PASSWORD'] ?? DB_PASS);
define('AUTH_DB_TABLE', $dotenv['AUTH_DB_TABLE'] ?? 'users');
define('CENTRAL_AUTH_URL', $dotenv['CENTRAL_AUTH_URL'] ?? 'https://eds.thephadho.com/login.php');
// SSO แบบส่งต่อไป EDS (ระยะยาว): ปุ่มในหน้า login จะพาไป EDS แทนการกรอกเองที่นี่
// ค่าเริ่มต้นปิด — เปิดด้วย USE_SSO_REDIRECT=true ใน .env หลังทดสอบ callback แล้วเท่านั้น
// (ต้องเปิด USE_CENTRAL_AUTH=true คู่กัน เพราะ auth_callback.php อ่าน/ใช้โค้ดจากฐานกลาง)
define('USE_SSO_REDIRECT', filter_var($dotenv['USE_SSO_REDIRECT'] ?? 'false', FILTER_VALIDATE_BOOLEAN));
define('SSO_RETURN_URL', $dotenv['SSO_RETURN_URL'] ?? 'https://www.thephadho.com/auth_callback.php');

// อ่านค่า SSL จาก .env (ถ้ามี)
define('DB_SSL_ENABLED', filter_var($dotenv['DB_SSL_ENABLED'] ?? 'false', FILTER_VALIDATE_BOOLEAN));
define('DB_SSL_CA', $dotenv['DB_SSL_CA'] ?? '');

class Database
{
    private static $instance = null;
    private $connection;

    private function __construct()
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            DB_HOST,
            DB_PORT,
            DB_NAME
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        // เพิ่ม SSL option ถ้าเปิดใช้งานและระบุ CA
        if (DB_SSL_ENABLED && DB_SSL_CA && file_exists(DB_SSL_CA)) {
            $options[PDO::MYSQL_ATTR_SSL_CA] = DB_SSL_CA;
        }

        try {
            $this->connection = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log('Database connection error: ' . $e->getCode());
            http_response_code(500);
            die('Database connection failed. Please try again later.');
        }
    }

    // ป้องกันการ clone
    private function __clone() {}
    public function __wakeup() {}

    public static function getInstance()
    {
        if (!self::$instance) {
            self::$instance = new Database();
        }
        return self::$instance->connection;
    }
}

function getDBConnection()
{
    return Database::getInstance();
}

/**
 * ตัวเชื่อมต่อฐานข้อมูลกลาง (อ่านอย่างเดียวในช่วงแรก)
 * ใช้ host/port/user/pass เดียวกับฐานเว็บได้ถ้า AUTH_DB_* ไม่ได้แยกไว้ใน .env
 * คืนค่า PDO หรือ null ถ้าเชื่อมต่อไม่ได้ (ผู้เรียกต้อง fallback อย่างปลอดภัย)
 */
function getCentralAuthConnection()
{
    static $conn = null;
    static $tried = false;
    if ($tried) {
        return $conn;
    }
    $tried = true;
    if (!defined('USE_CENTRAL_AUTH') || !USE_CENTRAL_AUTH) {
        return null;
    }
    // ชื่อฐาน/ตารางต้องเป็นตัวระบุปลอดภัยเท่านั้น (ป้องกัน injection ผ่าน .env ที่แก้ผิด)
    if (!preg_match('/^[A-Za-z0-9_]+$/', (string)AUTH_DB_NAME) || !preg_match('/^[A-Za-z0-9_]+$/', (string)AUTH_DB_TABLE)) {
        error_log('Central auth config invalid: bad database/table name');
        return null;
    }
    try {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', AUTH_DB_HOST, AUTH_DB_PORT, AUTH_DB_NAME);
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        if (defined('DB_SSL_ENABLED') && DB_SSL_ENABLED && defined('DB_SSL_CA') && DB_SSL_CA && file_exists(DB_SSL_CA)) {
            $options[PDO::MYSQL_ATTR_SSL_CA] = DB_SSL_CA;
        }
        $conn = new PDO($dsn, AUTH_DB_USER, AUTH_DB_PASS, $options);
    } catch (PDOException $e) {
        error_log('Central auth connection failed: ' . $e->getCode());
        $conn = null;
    }
    return $conn;
}

/** เปิดใช้โหมดฐานกลางหรือไม่ (สวิตช์ USE_CENTRAL_AUTH และเชื่อมต่อสำเร็จ) */
function useCentralAuth()
{
    return defined('USE_CENTRAL_AUTH') && USE_CENTRAL_AUTH && getCentralAuthConnection() !== null;
}
