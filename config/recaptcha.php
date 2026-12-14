<?php
// ตรวจสอบไฟล์ .env ก่อนอ่านค่า (อ่านแบบ manual รองรับคอมเมนต์ # และ ; รวมถึงวงเล็บในคอมเมนต์)
$envFile = __DIR__ . '/../.env';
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

define('RECAPTCHA_SITE_KEY', $dotenv['RECAPTCHA_SITE_KEY'] ?? '');
define('RECAPTCHA_SECRET_KEY', $dotenv['RECAPTCHA_SECRET_KEY'] ?? '');
define('RECAPTCHA_ENABLED', filter_var($dotenv['ENABLE_RECAPTCHA'] ?? 'true', FILTER_VALIDATE_BOOLEAN));
?>
