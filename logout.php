<?php
session_start();

// กำหน드ด่วน session cookie params สำหรับ PHP 8.3
session_set_cookie_params([
    'lifetime' => 1440,
    'path' => '/',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'httponly' => true,
    'samesite' => 'Lax'
]);

// Unset all session variables
$_SESSION = array();

// ลบ session cookie
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time()-42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

// Destroy session
session_destroy();

// Load config for BASE_PATH
require_once 'config/config.php';

// กำหนด URL redirect
$redirectUrl = (!empty(BASE_PATH) && BASE_PATH !== '/') ? BASE_PATH . '/main.php' : 'main.php';

// Redirect
header('Location: ' . $redirectUrl, true, 302);
exit;
?>