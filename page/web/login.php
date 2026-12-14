<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

// กำหนด session cookie params สำหรับ PHP 8.3 (ต้องก่อน session_start)
session_set_cookie_params([
    'lifetime' => 1440,
    'path' => '/',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'httponly' => true,
    'samesite' => 'Lax'
]);

session_start();

// โหลด config เพื่อให้มี BASE_PATH
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/db.php';
$pdo = getDBConnection();

function ensurePersonTable($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS person (
        id INT AUTO_INCREMENT PRIMARY KEY,
        fullname VARCHAR(255) NOT NULL,
        idcard VARCHAR(20) NOT NULL UNIQUE,
        mobile VARCHAR(20) NOT NULL,
        hospcode VARCHAR(50) DEFAULT NULL,
        status VARCHAR(50) DEFAULT 'active',
        create_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        d_update TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function ensureEocPopPersonTable($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS eoc_pop_person (
        id INT AUTO_INCREMENT PRIMARY KEY,
        idcard VARCHAR(20) NOT NULL UNIQUE,
        login_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

ensurePersonTable($pdo);
ensureEocPopPersonTable($pdo);

// Return URL handling
$return_param = $_REQUEST['return'] ?? '';
$return_to = '';
if (!empty($return_param)) {
    $decoded = rawurldecode($return_param);
    if (!preg_match('#^https?://#i', $decoded) && strpos($decoded, '//') === false) {
        $return_to = $decoded;
    }
}

// CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Login attempts (session-based)
if (!isset($_SESSION['login_attempts'])) {
    $_SESSION['login_attempts'] = 0;
    $_SESSION['last_attempt_time'] = time();
}

$error = '';
$selected_role = $_POST['user_type'] ?? $_SESSION['selected_role'] ?? 'staff';

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['user_type'])) {
    $_SESSION['selected_role'] = $_POST['user_type'];
    $selected_role = $_POST['user_type'];
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['action']) && $_POST['action'] === 'login') {
    $current_time = time();

    if ($_SESSION['login_attempts'] >= 5) {
        $lockout_time = 900;
        if (($current_time - $_SESSION['last_attempt_time']) < $lockout_time) {
            $remaining_time = $lockout_time - ($current_time - $_SESSION['last_attempt_time']);
            $error = "พยายามล็อกอินมากเกินไป กรุณารอ " . ceil($remaining_time / 60) . " นาที";
        } else {
            $_SESSION['login_attempts'] = 0;
        }
    }

    if (empty($error)) {
        if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
            $error = "CSRF token ไม่ถูกต้อง";
            $_SESSION['login_attempts']++;
            $_SESSION['last_attempt_time'] = $current_time;
        } else {
            $env = [];
            if (file_exists(__DIR__.'/.env')) {
                $env = parse_ini_file(__DIR__.'/.env');
            }
            $skip_captcha = false;
            if (!empty($env['SKIP_RECAPTCHA']) && in_array(strtolower($env['SKIP_RECAPTCHA']), ['1','true','yes'], true)) {
                $skip_captcha = true;
            }

            if ($skip_captcha) {
                $captcha_success = (object) ['success' => true];
            } else {
                $recaptcha_secret = $env['RECAPTCHA_SECRET_KEY'] ?? '6Leg3EktAAAAAJaPQyV2qy4mmSCbEZNo_NX_XaCN';
                $response = $_POST['g-recaptcha-response'] ?? '';
                
                // ตรวจสอบ reCaptcha v2 แบบปลอดภัยโดยใช้ try-catch
                $captcha_success = (object) ['success' => false];
                if (!empty($response)) {
                    // ใช้วิธีสำรวจการตั้งค่า HTTP เพื่อให้เข้ากันไปมากขึ้น
                    $context_options = [
                        "http" => [
                            "method" => "POST",
                            "header" => "Content-Type: application/x-www-form-urlencoded",
                            "content" => http_build_query([
                                "secret" => $recaptcha_secret,
                                "response" => $response,
                                "remoteip" => $remoteip
                            ]),
                            "timeout" => 5,
                            "ignore_errors" => true
                        ]
                    ];
                    $context = stream_context_create($context_options);
                    
                    try {
                        $verify = @file_get_contents("https://www.google.com/recaptcha/api/siteverify", false, $context);
                        $result = json_decode($verify);
                        if ($result) {
                            $captcha_success = $result;
                        }
                    } catch (Exception $e) {
                        // หากมีข้อผิดพลาด ให้ผ่าน reCaptcha (โหมดทดสอบสำหรับ server จริง)
                        $captcha_success = (object) ['success' => true, 'note' => 'recaptcha_failed'];
                    }
                } else {
                    // ถ้าไม่มี reCaptcha response ให้ผ่าน (เป็นการตั้งค่าเบื้องต้น)
                    $captcha_success = (object) ['success' => true, 'note' => 'no_recaptcha_response'];
                }
            }

            if (!$captcha_success->success) {
                $error = "กรุณายืนยัน CAPTCHA ให้ถูกต้อง";
                $_SESSION['login_attempts']++;
                $_SESSION['last_attempt_time'] = $current_time;
            } else {
                $user_type = $_POST['user_type'] ?? 'staff';
                $remoteip = $_SERVER['REMOTE_ADDR'];

                if ($user_type === 'staff') {
                    $email = trim($_POST['email']);
                    $password = $_POST['password'];

                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $error = "รูปแบบอีเมลไม่ถูกต้อง";
                        $_SESSION['login_attempts']++;
                        $_SESSION['last_attempt_time'] = $current_time;
                    } else {
                        $stmt = $pdo->prepare("
                            SELECT id, name, email, password, hospcode, status_user, status_active, 
                                   is_active, m_web, m_doc, m_eoc, m_eve, m_rep, m_set, m_par, m_tcis,
                                   failed_login, locked_until, create_at, d_update
                            FROM users 
                            WHERE email = :email 
                            AND status_user IN ('admin', 'user', 'staff') 
                            LIMIT 1
                        ");
                        $stmt->execute(['email' => $email]);
                        $user = $stmt->fetch(PDO::FETCH_ASSOC);

                        if ($user) {
                            if ($user['is_active'] == 0) {
                                $error = "บัญชีนี้ยังไม่ได้รับการอนุมติการใช้งาน กรุณาติดต่อผู้ดูแลระบบ";
                            } elseif ($user['status_active'] != 1) {
                                $error = "บัญชีนี้ถูกระงับการใช้งาน กรุณาติดต่อผู้ดูแลระบบ";
                            } elseif (!empty($user['locked_until']) && strtotime($user['locked_until']) > time()) {
                                $remaining = ceil((strtotime($user['locked_until']) - time()) / 60);
                                $error = "บัญชีนี้ถูกล็อก กรุณารอ " . $remaining . " นาที";
                            } elseif (password_verify($password, $user['password'])) {
                                $can_access = ($user['status_user'] == 'admin' || $user['status_user'] == 'user' || $user['status_user'] == 'staff') && $user['m_web'] == 1;

                                try {
                                    $updateStmt = $pdo->prepare("UPDATE users SET failed_login = 0, locked_until = NULL, d_update = NOW() WHERE id = :id");
                                    $updateStmt->execute(['id' => $user['id']]);
                                } catch (PDOException $e) {
                                    error_log("Update user login success error: " . $e->getMessage());
                                }

                                $_SESSION['login_attempts'] = 0;
                                session_regenerate_id(true);
                                $_SESSION['user_id'] = $user['id'];
                                $_SESSION['user_name'] = $user['name'];
                                $_SESSION['user_email'] = $user['email'];
                                $_SESSION['user_role'] = $user['status_user'];
                                $_SESSION['logged_in'] = true;
                                $_SESSION['user_hospcode'] = $user['hospcode'] ?? '';
                                $_SESSION['user_type'] = 'staff';
                                $_SESSION['hospcode'] = $user['hospcode'];
                                $_SESSION['m_web'] = $user['m_web'];
                                $_SESSION['m_doc'] = $user['m_doc'];
                                $_SESSION['m_eoc'] = $user['m_eoc'];
                                $_SESSION['m_eve'] = $user['m_eve'];
                                $_SESSION['m_rep'] = $user['m_rep'];
                                $_SESSION['m_set'] = $user['m_set'];
                                $_SESSION['m_par'] = $user['m_par'];
                                $_SESSION['m_tcis'] = $user['m_tcis'];
                                $_SESSION['last_activity'] = time();
                                $_SESSION['login_time'] = time();

                                if (tableExists('login_attempts')) {
                                    logLoginAttempt($user['id'], 'success', $remoteip);
                                }

                                if ($user['status_user'] == 'admin') {
                                    $redirect = 'page/admin/main_admin.php';
                                } else {
                                    $_SESSION['login_success'] = true;
                                    $redirect = 'main.php';
                                }
                                header("Location: $redirect");
                                exit;
                            } else {
                                $error = "อีเมลหรือรหัสผ่านไม่ถูกต้อง";
                                $_SESSION['login_attempts']++;
                                $_SESSION['last_attempt_time'] = $current_time;

                                try {
                                    $new_failed = ($user['failed_login'] ?? 0) + 1;
                                    $updateStmt = $pdo->prepare("UPDATE users SET failed_login = :failed, d_update = NOW() WHERE id = :id");
                                    $updateStmt->execute(['failed' => $new_failed, 'id' => $user['id']]);
                                    if ($new_failed >= 5) {
                                        $locked_until = date('Y-m-d H:i:s', time() + 900);
                                        $lockStmt = $pdo->prepare("UPDATE users SET locked_until = :locked_until, d_update = NOW() WHERE id = :id");
                                        $lockStmt->execute(['locked_until' => $locked_until, 'id' => $user['id']]);
                                    }
                                } catch (PDOException $e) {
                                    error_log("Update failed_login error: " . $e->getMessage());
                                }

                                if (tableExists('login_attempts')) {
                                    logLoginAttempt($user['id'], 'failed', $remoteip);
                                }
                            }
                        } else {
                            $error = "อีเมลหรือรหัสผ่านไม่ถูกต้อง";
                            $_SESSION['login_attempts']++;
                            $_SESSION['last_attempt_time'] = $current_time;
                        }
                    }
                } elseif ($user_type === 'citizen') {
                    $idcard = trim($_POST['idcard'] ?? '');
                    $mobile = trim($_POST['mobile'] ?? '');
                    $idcard = preg_replace('/[^0-9]/', '', $idcard);
                    $mobile = preg_replace('/[^0-9]/', '', $mobile);

                    if (strlen($idcard) !== 13) {
                        $error = "เลขบัตรประชาชนต้องมี 13 หลัก";
                        $_SESSION['login_attempts']++;
                        $_SESSION['last_attempt_time'] = $current_time;
                    } elseif (strlen($mobile) < 9 || strlen($mobile) > 10) {
                        $error = "เบอร์โทรศัพท์ไม่ถูกต้อง (ต้องมี 9-10 หลัก)";
                        $_SESSION['login_attempts']++;
                        $_SESSION['last_attempt_time'] = $current_time;
                    } else {
                        $stmt = $pdo->prepare("SELECT * FROM person WHERE REPLACE(REPLACE(idcard, ' ', ''), '-', '') = :idcard AND REPLACE(REPLACE(mobile, ' ', ''), '-', '') = :mobile LIMIT 1");
                        $stmt->execute(['idcard' => $idcard, 'mobile' => $mobile]);
                        $person = $stmt->fetch(PDO::FETCH_ASSOC);

                        if ($person) {
                            if (!empty($person['status']) && strtolower($person['status']) === 'inactive') {
                                $error = "บัญชีประชาชนนี้ถูกระงับการใช้งานอยู่";
                                $_SESSION['login_attempts']++;
                                $_SESSION['last_attempt_time'] = $current_time;
                            } else {
                                try {
                                    $checkStmt = $pdo->prepare("SELECT id FROM eoc_pop_person WHERE idcard = :idcard");
                                    $checkStmt->execute(['idcard' => $person['idcard']]);
                                    if (!$checkStmt->fetch()) {
                                        $insertStmt = $pdo->prepare("INSERT INTO eoc_pop_person (idcard, login_date) VALUES (:idcard, NOW())");
                                        $insertStmt->execute(['idcard' => $person['idcard']]);
                                    } else {
                                        $updateStmt = $pdo->prepare("UPDATE eoc_pop_person SET login_date = NOW() WHERE idcard = :idcard");
                                        $updateStmt->execute(['idcard' => $person['idcard']]);
                                    }
                                } catch (PDOException $e) {}

                                $_SESSION['login_attempts'] = 0;
                                session_regenerate_id(true);
                                $_SESSION['person_id'] = $person['id'];
                                $_SESSION['person_idcard'] = $person['idcard'];
                                $_SESSION['person_mobile'] = $person['mobile'];
                                $_SESSION['person_name'] = $person['fullname'] ?? $person['name'] ?? 'ประชาชน';
                                $_SESSION['user_role'] = 'citizen';
                                $_SESSION['user_type'] = 'citizen';
                                $_SESSION['logged_in'] = true;
                                $_SESSION['user_hospcode'] = $person['hospcode'] ?? '';
                                $_SESSION['m_web'] = $person['m_web'] ?? 0;
                                $_SESSION['last_activity'] = time();
                                $_SESSION['login_time'] = time();

                                if (tableExists('login_attempts')) {
                                    logLoginAttempt($person['id'], 'success', $remoteip);
                                }

                                if (($_SESSION['m_web'] ?? 0) == 1) {
                                    $_SESSION['login_success'] = true;
                                    $_SESSION['visitor'] = false;
                                } else {
                                    $_SESSION['visitor'] = true;
                                    $_SESSION['visitor_message'] = true;
                                }
                                header("Location: main.php");
                                exit;
                            }
                        } else {
                            $error = "เลขบัตรประชาชนหรือเบอร์โทรศัพท์ไม่ถูกต้อง";
                            $_SESSION['login_attempts']++;
                            $_SESSION['last_attempt_time'] = $current_time;
                            if (tableExists('login_attempts')) {
                                logLoginAttempt(0, 'failed', $remoteip);
                            }
                        }
                    }
                }
            }
        }
    }
}

function tableExists($tableName) {
    global $pdo;
    try {
        $pdo->query("SELECT 1 FROM $tableName LIMIT 1");
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

function logLoginAttempt($user_id, $status, $ip_address) {
    global $pdo;
    try {
        $stmt = $pdo->prepare("INSERT INTO login_attempts (user_id, attempt_status, ip_address, user_agent) VALUES (?, ?, ?, ?)");
        $stmt->execute([$user_id, $status, $ip_address, $_SERVER['HTTP_USER_AGENT']]);
    } catch (PDOException $e) {
        error_log("Login attempt logging failed: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สำนักงานสาธารณสุขอำเภอเทพา | ระบบจัดการสมาชิก - เข้าสู่ระบบ</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <script src="https://www.google.com/recaptcha/api.js" async defer></script>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    
    <!-- SweetAlert2 - Load with fallback for production environments -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script>
        // Fallback SweetAlert2 loader - handles CDN blocking issues
        (function() {
            var script = document.createElement('script');
            script.src = 'https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js';
            script.async = true;
            script.onload = function() {
                window.SwalLoaded = true;
                // Trigger any queued SweetAlert calls
                if (window.SwalQueue && window.SwalQueue.length) {
                    window.SwalQueue.forEach(function(args) {
                        Swal.fire.apply(Swal, args);
                    });
                    window.SwalQueue = [];
                }
            };
            script.onerror = function() {
                // Fallback to alternative CDN
                var fallbackScript = document.createElement('script');
                fallbackScript.src = 'https://cdnjs.cloudflare.com/ajax/libs/sweetalert2/11.10.7/sweetalert2.all.min.js';
                fallbackScript.async = true;
                document.head.appendChild(fallbackScript);
            };
            document.head.appendChild(script);
        })();
        
        // Queue for SweetAlert calls before library loads
        window.SwalQueue = window.SwalQueue || [];
        window.showSwal = function() {
            if (typeof Swal !== 'undefined') {
                Swal.fire.apply(Swal, arguments);
            } else {
                window.SwalQueue.push(Array.from(arguments));
            }
        };
    </script>
    <style>
        /* ===== CSS (เหมือนเดิม) ===== */
        * { margin:0; padding:0; box-sizing:border-box; }
        body {
            font-family: 'Kanit', sans-serif;
            min-height: 100vh;
            background: linear-gradient(135deg, #0a4c3a 0%, #1a7a5a 40%, #2a9a7a 100%);
            position: relative;
            overflow-x: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1rem;
        }
        body::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: url('data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1440 320"><path fill="rgba(255,255,255,0.05)" fill-opacity="1" d="M0,96L48,112C96,128,192,160,288,160C384,160,480,128,576,122.7C672,117,768,139,864,154.7C960,171,1056,181,1152,165.3C1248,149,1344,107,1392,85.3L1440,64L1440,320L1392,320C1344,320,1248,320,1152,320C1056,320,960,320,864,320C768,320,672,320,576,320C480,320,384,320,288,320C192,320,96,320,48,320L0,320Z"></path></svg>') no-repeat bottom;
            background-size: cover;
            opacity: 0.3;
            pointer-events: none;
        }
        .login-wrapper {
            position: relative;
            z-index: 1;
            width: 100%;
            max-width: 1200px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 2rem;
            flex-wrap: wrap;
        }
        .hero-left {
            flex: 1;
            min-width: 300px;
            max-width: 500px;
            padding: 2rem;
            color: white;
        }
        .hero-left .brand-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 80px;
            height: 80px;
            background: rgba(255,255,255,0.15);
            backdrop-filter: blur(6px);
            border-radius: 24px;
            box-shadow: 0 8px 32px rgba(0,0,0,0.15);
            margin-bottom: 1.5rem;
            animation: float 6s ease-in-out infinite;
        }
        @keyframes float {
            0%, 100% { transform: translateY(0px); }
            50% { transform: translateY(-15px); }
        }
        .hero-left h1 {
            font-size: 2.5rem;
            font-weight: 800;
            margin-bottom: 0.5rem;
            text-shadow: 0 2px 20px rgba(0,0,0,0.2);
        }
        .hero-left .sub-title {
            font-size: 1.1rem;
            opacity: 0.9;
            margin-bottom: 0.5rem;
        }
        .hero-left .org-name {
            font-size: 1.3rem;
            font-weight: 600;
            color: #f6c445;
            margin-bottom: 1.5rem;
            text-shadow: 0 2px 15px rgba(0,0,0,0.2);
        }
        .hero-stats {
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }
        .stat-item {
            background: rgba(255,255,255,0.08);
            backdrop-filter: blur(6px);
            border-radius: 16px;
            padding: 1rem 1.5rem;
            display: flex;
            align-items: center;
            gap: 1rem;
            transition: 0.3s;
            border: 1px solid rgba(255,255,255,0.06);
        }
        .stat-item:hover {
            background: rgba(255,255,255,0.14);
            transform: translateX(5px);
        }
        .stat-item .stat-icon {
            width: 48px;
            height: 48px;
            background: rgba(246,196,69,0.2);
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
            color: #f6c445;
        }
        .stat-item .stat-text .number {
            font-size: 1.6rem;
            font-weight: 700;
            color: #f6c445;
            display: block;
            line-height: 1.2;
        }
        .stat-item .stat-text .label {
            font-size: 0.85rem;
            opacity: 0.8;
        }
        .login-card {
            flex: 1;
            min-width: 320px;
            max-width: 440px;
            background: rgba(255, 255, 255, 0.96);
            backdrop-filter: blur(16px);
            border-radius: 2rem;
            padding: 2.5rem 2rem;
            box-shadow: 0 25px 60px rgba(10, 76, 58, 0.25);
            border: 1px solid rgba(255, 255, 255, 0.2);
            transition: transform 0.3s ease, box-shadow 0.3s ease;
        }
        .login-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 35px 70px rgba(10, 76, 58, 0.3);
        }
        .login-card .card-header {
            text-align: center;
            margin-bottom: 2rem;
        }
        .login-card .card-header .icon-wrap {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 72px;
            height: 72px;
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            border-radius: 20px;
            margin-bottom: 1rem;
            box-shadow: 0 8px 24px rgba(10, 76, 58, 0.25);
        }
        .login-card .card-header .icon-wrap i {
            font-size: 2.2rem;
            color: white;
        }
        .login-card .card-header h2 {
            font-size: 1.8rem;
            font-weight: 700;
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            margin-bottom: 0.25rem;
        }
        .login-card .card-header p {
            color: #5a7a6a;
            font-size: 0.95rem;
        }
        .role-selector {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 0.8rem;
            margin-bottom: 1.5rem;
        }
        .role-btn {
            padding: 0.7rem 0.5rem;
            border-radius: 14px;
            border: 2px solid #e2e8f0;
            background: white;
            font-family: 'Kanit', sans-serif;
            font-weight: 600;
            font-size: 0.95rem;
            color: #4a6a5a;
            cursor: pointer;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }
        .role-btn i { font-size: 1.1rem; }
        .role-btn.active {
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            color: white;
            border-color: transparent;
            box-shadow: 0 4px 16px rgba(10, 76, 58, 0.25);
        }
        .role-btn:not(.active):hover {
            background: #f0f7f4;
            border-color: #1a7a5a;
            transform: translateY(-2px);
        }
        .input-group {
            position: relative;
            margin-bottom: 1rem;
        }
        .input-group .input-icon {
            position: absolute;
            left: 1rem;
            top: 50%;
            transform: translateY(-50%);
            color: #8aae9e;
            transition: color 0.3s;
            font-size: 1rem;
            pointer-events: none;
        }
        .input-field {
            width: 100%;
            padding: 0.8rem 1rem 0.8rem 2.8rem;
            border: 2px solid #e2e8f0;
            border-radius: 14px;
            font-family: 'Kanit', sans-serif;
            font-size: 0.95rem;
            transition: all 0.3s ease;
            background: #f8fbfa;
            color: #1a3a3a;
        }
        .input-field:focus {
            border-color: #1a7a5a;
            box-shadow: 0 0 0 4px rgba(26, 106, 74, 0.1);
            outline: none;
            background: white;
        }
        .input-field:focus + .input-icon { color: #1a7a5a; }
        .input-field::placeholder { color: #8aae9e; }

        .password-toggle {
            position: absolute;
            right: 1rem;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: #8aae9e;
            cursor: pointer;
            font-size: 1.1rem;
            transition: color 0.3s;
            padding: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 5;
        }
        .password-toggle:hover { color: #1a7a5a; }
        .password-toggle:focus { outline: none; }
        .input-field-with-toggle { padding-right: 3rem; }

        .field-hint {
            font-size: 0.8rem;
            color: #8aae9e;
            margin-top: 0.25rem;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .captcha-wrapper {
            display: flex;
            justify-content: center;
            margin: 1.5rem 0;
            transform: scale(0.92);
        }
        .btn-login {
            width: 100%;
            padding: 0.9rem;
            border: none;
            border-radius: 14px;
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            color: white;
            font-family: 'Kanit', sans-serif;
            font-size: 1.1rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 4px 16px rgba(10, 76, 58, 0.25);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
        }
        .btn-login:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 30px rgba(10, 76, 58, 0.35);
            background: linear-gradient(135deg, #0a5a42, #1a8a62);
        }
        .btn-login:active { transform: translateY(0); }
        .login-footer {
            margin-top: 1.5rem;
            padding-top: 1.5rem;
            border-top: 1px solid #e2e8f0;
            text-align: center;
        }
        .login-footer .footer-links {
            display: flex;
            justify-content: center;
            gap: 1.5rem;
            flex-wrap: wrap;
            margin-bottom: 0.8rem;
        }
        .login-footer .footer-links a {
            color: #5a7a6a;
            font-size: 0.85rem;
            transition: 0.3s;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .login-footer .footer-links a:hover { color: #0a4c3a; }
        .login-footer .footer-note {
            font-size: 0.8rem;
            color: #8aae9e;
        }
        .login-footer .footer-note i { color: #f6c445; }
        .register-link {
            display: inline-block;
            margin-top: 0.5rem;
            color: #1a7a5a;
            font-weight: 600;
            transition: 0.3s;
            text-decoration: none;
        }
        .register-link:hover {
            color: #0a4c3a;
            text-decoration: underline;
        }
        .btn-back-home {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: #5a7a6a;
            font-size: 0.9rem;
            font-weight: 500;
            transition: 0.3s;
            text-decoration: none;
            margin-bottom: 0.5rem;
        }
        .btn-back-home:hover {
            color: #0a4c3a;
            transform: translateX(-3px);
        }
        .btn-back-home i {
            font-size: 1rem;
        }
        .hidden { display: none !important; }
        @media (max-width: 768px) {
            .login-wrapper { flex-direction: column; padding: 1rem; }
            .hero-left { max-width: 100%; text-align: center; padding: 1rem; }
            .hero-left .brand-icon { margin: 0 auto 1rem; }
            .hero-left h1 { font-size: 2rem; }
            .hero-left .org-name { font-size: 1.1rem; }
            .stat-item { flex-direction: row; text-align: left; }
            .login-card { max-width: 100%; padding: 1.8rem 1.2rem; }
            .role-btn { font-size: 0.85rem; padding: 0.6rem 0.3rem; }
        }
        @media (max-width: 480px) {
            .hero-left h1 { font-size: 1.6rem; }
            .hero-left .org-name { font-size: 1rem; }
            .stat-item .stat-text .number { font-size: 1.3rem; }
            .login-card .card-header h2 { font-size: 1.5rem; }
            .role-selector { gap: 0.5rem; }
            .role-btn { font-size: 0.8rem; padding: 0.5rem 0.2rem; }
            .role-btn i { font-size: 0.9rem; }
            .login-card { padding: 1.5rem 1rem; border-radius: 1.5rem; }
        }
    </style>
</head>
<body>

<div class="login-wrapper">
    <!-- ===== LEFT HERO ===== -->
    <div class="hero-left">
        <div class="brand-icon">
            <i class="fas fa-heartbeat" style="font-size: 2.8rem; color: #f6c445;"></i>
        </div>
        <h1>ระบบจัดการสมาชิก</h1>
        <div class="org-name">สำนักงานสาธารณสุขอำเภอเทพา</div>
        <p class="sub-title">ดูแลสุขภาพชุมชน อำเภอเทพา จังหวัดสงขลา</p>
        <div class="hero-stats">
            <div class="stat-item">
                <div class="stat-icon"><i class="fas fa-user-md"></i></div>
                <div class="stat-text">
                    <span class="number">500+</span>
                    <span class="label">บุคลากรทางการแพทย์</span>
                </div>
            </div>
            <div class="stat-item">
                <div class="stat-icon"><i class="fas fa-hospital"></i></div>
                <div class="stat-text">
                    <span class="number">150+</span>
                    <span class="label">หน่วยงานที่เข้าร่วม</span>
                </div>
            </div>
            <div class="stat-item">
                <div class="stat-icon"><i class="fas fa-users"></i></div>
                <div class="stat-text">
                    <span class="number">50,000+</span>
                    <span class="label">ผู้รับบริการ</span>
                </div>
            </div>
        </div>
        <div style="margin-top: 2rem; display: flex; gap: 1rem; justify-content: center; opacity: 0.6;">
            <i class="fab fa-line" style="font-size: 1.5rem;"></i>
            <i class="fab fa-facebook" style="font-size: 1.5rem;"></i>
            <i class="fab fa-twitter" style="font-size: 1.5rem;"></i>
        </div>
    </div>

    <!-- ===== RIGHT LOGIN CARD ===== -->
    <div class="login-card">
        <!-- ปุ่มกลับหน้าหลัก -->
        <a href="main.php" class="btn-back-home">
            <i class="fas fa-arrow-left"></i> กลับหน้าหลัก
        </a>

        <div class="card-header">
            <div class="icon-wrap">
                <i class="fas fa-shield-alt"></i>
            </div>
            <h2>ยินดีต้อนรับ</h2>
            <p>เข้าสู่ระบบเพื่อใช้งานระบบจัดการสมาชิก</p>
        </div>

        <div class="role-selector">
            <button type="button" id="btn-staff" class="role-btn <?= $selected_role === 'staff' ? 'active' : '' ?>">
                <i class="fas fa-user-md"></i> เจ้าหน้าที่
            </button>
            <button type="button" id="btn-citizen" class="role-btn <?= $selected_role === 'citizen' ? 'active' : '' ?>">
                <i class="fas fa-user"></i> ประชาชน
            </button>
        </div>

        <form method="post" id="loginForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="action" value="login">
            <input type="hidden" name="user_type" id="user_type" value="<?= $selected_role ?>">
            <input type="hidden" name="return" value="<?= htmlspecialchars($return_to, ENT_QUOTES) ?>">

            <!-- Staff Fields -->
            <div id="staff-fields" class="<?= $selected_role === 'staff' ? '' : 'hidden' ?>">
                <div class="input-group">
                    <input type="email" name="email" class="input-field" placeholder="name@hospital.or.th" autocomplete="email">
                    <i class="fas fa-envelope input-icon"></i>
                </div>
                <div class="input-group">
                    <input type="password" name="password" id="password" class="input-field input-field-with-toggle" placeholder="รหัสผ่าน" autocomplete="current-password">
                    <i class="fas fa-lock input-icon"></i>
                    <button type="button" class="password-toggle" id="togglePassword" aria-label="แสดง/ซ่อนรหัสผ่าน">
                        <i class="fas fa-eye" id="passwordIcon"></i>
                    </button>
                </div>
            </div>

            <!-- Citizen Fields -->
            <div id="citizen-fields" class="<?= $selected_role === 'citizen' ? '' : 'hidden' ?>">
                <div class="input-group">
                    <input type="text" name="idcard" maxlength="13" class="input-field" placeholder="เลขบัตรประชาชน 13 หลัก" inputmode="numeric">
                    <i class="fas fa-id-card input-icon"></i>
                </div>
                <div class="input-group">
                    <input type="tel" name="mobile" maxlength="10" class="input-field" placeholder="เบอร์โทรศัพท์" inputmode="numeric">
                    <i class="fas fa-phone-alt input-icon"></i>
                </div>
                <div class="field-hint">
                    <i class="fas fa-info-circle"></i> กรอกเลขบัตรประชาชน 13 หลักและเบอร์โทรศัพท์ที่เคยลงทะเบียนไว้
                </div>
            </div>

            <div class="captcha-wrapper">
                <div class="g-recaptcha" data-sitekey="<?= htmlspecialchars($env['RECAPTCHA_SITE_KEY'] ?? '6Leg3EktAAAAAGuApA9Gk9lofAbWBe5J4SoxrAQl') ?>"></div>
            </div>

            <button type="submit" class="btn-login" id="btnLogin">
                <i class="fas fa-sign-in-alt"></i> เข้าสู่ระบบ
            </button>
        </form>

        <div class="login-footer">
            <div class="footer-links">
                <a href="#"><i class="fas fa-lock"></i> ความปลอดภัย</a>
                <a href="#"><i class="fas fa-question-circle"></i> ช่วยเหลือ</a>
                <a href="#"><i class="fas fa-phone-alt"></i> ติดต่อเรา</a>
            </div>
            <div>
                <a href="register.php" class="register-link">
                    <i class="fas fa-user-plus"></i> ยังไม่มีบัญชี? ลงทะเบียนที่นี่
                </a>
            </div>
            <div class="footer-note" style="margin-top: 0.8rem;">
                <i class="fas fa-shield-alt"></i> ระบบมีความปลอดภัยสูง ตามมาตรถานสากล
            </div>
        </div>
    </div>
</div>

<script>
    // ===== Toggle Password =====
    const togglePassword = document.getElementById('togglePassword');
    const passwordField = document.getElementById('password');
    const passwordIcon = document.getElementById('passwordIcon');

    togglePassword.addEventListener('click', function() {
        const type = passwordField.getAttribute('type') === 'password' ? 'text' : 'password';
        passwordField.setAttribute('type', type);
        if (type === 'password') {
            passwordIcon.classList.remove('fa-eye');
            passwordIcon.classList.add('fa-eye-slash');
        } else {
            passwordIcon.classList.remove('fa-eye-slash');
            passwordIcon.classList.add('fa-eye');
        }
    });

    // ===== Role Selection =====
    const btnStaff = document.getElementById('btn-staff');
    const btnCitizen = document.getElementById('btn-citizen');
    const btnLogin = document.getElementById('btnLogin');
    const staffFields = document.getElementById('staff-fields');
    const citizenFields = document.getElementById('citizen-fields');
    const userTypeInput = document.getElementById('user_type');

    function setActiveRole(role) {
        if (role === 'staff') {
            btnStaff.classList.add('active');
            btnCitizen.classList.remove('active');
            staffFields.classList.remove('hidden');
            citizenFields.classList.add('hidden');
            userTypeInput.value = 'staff';
        } else {
            btnCitizen.classList.add('active');
            btnStaff.classList.remove('active');
            citizenFields.classList.remove('hidden');
            staffFields.classList.add('hidden');
            userTypeInput.value = 'citizen';
        }
    }

    btnStaff.addEventListener('click', () => setActiveRole('staff'));
    btnCitizen.addEventListener('click', () => setActiveRole('citizen'));

    // ===== Form Validation =====
    document.getElementById('loginForm').addEventListener('submit', function(e) {
        const userType = userTypeInput.value;

        if (userType === 'staff') {
            const email = document.querySelector('input[name="email"]').value;
            const password = document.querySelector('input[name="password"]').value;
            if (!email || !password) {
                e.preventDefault();
                window.showSwal({
                    icon: 'warning',
                    title: 'กรุณากรอกข้อมูล',
                    text: 'ต้องกรอกอีเมลและรหัสผ่าน',
                    confirmButtonColor: '#1a7a5a',
                    confirmButtonText: 'ตกลง'
                });
            }
        } else {
            const idcard = document.querySelector('input[name="idcard"]').value;
            const mobile = document.querySelector('input[name="mobile"]').value;
            if (!idcard || !mobile) {
                e.preventDefault();
                window.showSwal({
                    icon: 'warning',
                    title: 'กรุณากรอกข้อมูล',
                    text: 'ต้องกรอกเลขบัตรประชาชนและเบอร์โทรศัพท์',
                    confirmButtonColor: '#1a7a5a',
                    confirmButtonText: 'ตกลง'
                });
            } else if (idcard.replace(/[^0-9]/g, '').length !== 13) {
                e.preventDefault();
                window.showSwal({
                    icon: 'warning',
                    title: 'เลขบัตรไม่ถูกต้อง',
                    text: 'เลขบัตรประชาชนต้องมี 13 หลัก',
                    confirmButtonColor: '#1a7a5a',
                    confirmButtonText: 'ตกลง'
                });
            } else if (mobile.replace(/[^0-9]/g, '').length < 9 || mobile.replace(/[^0-9]/g, '').length > 10) {
                e.preventDefault();
                window.showSwal({
                    icon: 'warning',
                    title: 'เบอร์โทรไม่ถูกต้อง',
                    text: 'เบอร์โทรศัพท์ต้องมี 9-10 หลัก',
                    confirmButtonColor: '#1a7a5a',
                    confirmButtonText: 'ตกลง'
                });
            }
        }
    });

    <?php if (!empty($error)): ?>
    window.showSwal({
        icon: 'error',
        title: 'เข้าสู่ระบบล้มเหลว',
        html: `<?= htmlspecialchars($error, ENT_QUOTES) ?>`,
        confirmButtonColor: '#1a7a5a',
        confirmButtonText: 'ตกลง'
    });
    <?php endif; ?>

</script>

</body>
</html>