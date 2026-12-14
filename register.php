<?php
session_start();
require __DIR__ . '/config/db.php';
$pdo = getDBConnection();

function ensurePersonTable($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS person (
        id INT AUTO_INCREMENT PRIMARY KEY,
        fullname VARCHAR(255) NOT NULL,
        idcard VARCHAR(20) NOT NULL UNIQUE,
                mobile VARCHAR(20) NOT NULL,
        hospcode VARCHAR(50) DEFAULT NULL,
        google_auth_secret VARCHAR(255) DEFAULT NULL,
        status VARCHAR(50) DEFAULT 'active',
        create_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        d_update TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // เพิ่มคอลัมน์ google_auth_secret หากยังไม่มี (สำหรับตารางเดิม)
    try {
        $pdo->exec("ALTER TABLE person ADD COLUMN IF NOT EXISTS google_auth_secret VARCHAR(255) DEFAULT NULL AFTER hospcode");
    } catch (Exception $e) { /* คอลัมน์มีอยู่แล้ว */ }
}

function ensureUsersTable($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        email VARCHAR(255) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        hospcode VARCHAR(50) DEFAULT NULL,
        google_auth_secret VARCHAR(255) DEFAULT NULL,
        status_user ENUM('admin', 'staff', 'user') DEFAULT 'staff',
        status_active TINYINT(1) DEFAULT 0,
        is_active TINYINT(1) DEFAULT 0,
        m_doc TINYINT(1) DEFAULT 0,
        m_eoc TINYINT(1) DEFAULT 0,
        m_eve TINYINT(1) DEFAULT 0,
        m_rep TINYINT(1) DEFAULT 0,
        m_set TINYINT(1) DEFAULT 0,
        m_par TINYINT(1) DEFAULT 0,
        m_tcis TINYINT(1) DEFAULT 0,
        m_web TINYINT(1) DEFAULT 1,
        create_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        d_update TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        failed_login INT DEFAULT 0,
        locked_until TIMESTAMP NULL DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

ensurePersonTable($pdo);
ensureUsersTable($pdo);

// สร้าง CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';
$success = false;
$success_message = '';
$register_mode = $_POST['register_mode'] ?? ($_SESSION['register_mode'] ?? 'staff');
$form_data = [
    'name' => '',
    'email' => '',
    'status_user' => 'staff',
    'm_web' => 1,
    'm_doc' => 0,
    'm_eoc' => 0,
    'm_eve' => 0,
    'm_rep' => 0,
    'm_set' => 0,
    'm_par' => 0,
    'm_tcis' => 0,
    'hospcode' => ''
];
$citizen_form_data = [
    'citizen_name' => '',
    'citizen_idcard' => '',
    'citizen_mobile' => ''
];

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['action'])) {
    $register_mode = $_POST['register_mode'] ?? $register_mode;
    $_SESSION['register_mode'] = $register_mode;

    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error = "CSRF token ไม่ถูกต้อง กรุณาลองใหม่";
    } elseif ($_POST['action'] === 'register_staff') {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $password_confirm = $_POST['password_confirm'] ?? '';
        $status_user = $_POST['status_user'] ?? 'staff';
        $hospcode = trim($_POST['hospcode'] ?? '');
        $m_web = isset($_POST['m_web']) ? 1 : 0;

        $permission_fields = ['m_doc', 'm_eoc', 'm_eve', 'm_rep', 'm_set', 'm_par', 'm_tcis'];
        $permissions = [];
        foreach ($permission_fields as $field) {
            $permissions[$field] = isset($_POST[$field]) ? 1 : 0;
        }

        $form_data = [
            'name' => $name,
            'email' => $email,
            'status_user' => $status_user,
            'm_web' => $m_web,
            'hospcode' => $hospcode,
            'm_doc' => $permissions['m_doc'],
            'm_eoc' => $permissions['m_eoc'],
            'm_eve' => $permissions['m_eve'],
            'm_rep' => $permissions['m_rep'],
            'm_set' => $permissions['m_set'],
            'm_par' => $permissions['m_par'],
            'm_tcis' => $permissions['m_tcis']
        ];

        if (empty($name) || strlen($name) < 2) {
            $error = "กรุณากรอกชื่อ-นามสกุล (อย่างน้อย 2 ตัวอักษร)";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "รูปแบบอีเมลไม่ถูกต้อง";
        } elseif (strlen($password) < 12) {
            $error = "รหัสผ่านต้องมีความยาวอย่างน้อย 12 ตัวอักษร";
        } elseif (!preg_match('/[A-Z]/', $password)) {
            $error = "รหัสผ่านต้องมีตัวพิมพ์ใหญ่อย่างน้อย 1 ตัว (A-Z)";
        } elseif (!preg_match('/[a-z]/', $password)) {
            $error = "รหัสผ่านต้องมีตัวพิมพ์เล็กอย่างน้อย 1 ตัว (a-z)";
        } elseif (!preg_match('/[0-9]/', $password)) {
            $error = "รหัสผ่านต้องมีตัวเลขอย่างน้อย 1 ตัว (0-9)";
        } elseif ($password !== $password_confirm) {
            $error = "รหัสผ่านและการยืนยันรหัสผ่านไม่ตรงกัน";
        } elseif (!in_array($status_user, ['admin', 'staff'])) {
            $error = "บทบาทเจ้าหน้าที่ไม่ถูกต้อง";
        } else {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
            $stmt->execute(['email' => $email]);
            if ($stmt->fetch()) {
                $error = "อีเมลนี้มีอยู่ในระบบแล้ว กรุณาใช้อีเมลอื่น";
            } else {
                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                try {
                    $stmt = $pdo->prepare("
                        INSERT INTO users (
                            name, email, password, hospcode,
                            status_user, status_active, is_active,
                            m_doc, m_eoc, m_eve, m_rep, m_set, m_par, m_tcis, m_web,
                            create_at, d_update,
                            failed_login, locked_until
                        ) VALUES (
                            :name, :email, :password, :hospcode,
                            :status_user, :status_active, :is_active,
                            :m_doc, :m_eoc, :m_eve, :m_rep, :m_set, :m_par, :m_tcis, :m_web,
                            NOW(), NOW(),
                            0, NULL
                        )
                    ");
                    $stmt->execute([
                        'name' => $name,
                        'email' => $email,
                        'password' => $hashed_password,
                        'hospcode' => $hospcode,
                        'status_user' => $status_user,
                        'status_active' => 0,
                        'is_active' => 0,
                        'm_doc' => $permissions['m_doc'],
                        'm_eoc' => $permissions['m_eoc'],
                        'm_eve' => $permissions['m_eve'],
                        'm_rep' => $permissions['m_rep'],
                        'm_set' => $permissions['m_set'],
                        'm_par' => $permissions['m_par'],
                        'm_tcis' => $permissions['m_tcis'],
                        'm_web' => $m_web
                    ]);

                    $success = true;
                    $success_message = 'ลงทะเบียนเจ้าหน้าที่สำเร็จ คุณสามารถเข้าสู่ระบบได้ทันที';
                    $form_data = [
                        'name' => '', 'email' => '', 'status_user' => 'staff',
                        'm_web' => 1, 'hospcode' => '',
                        'm_doc' => 0, 'm_eoc' => 0, 'm_eve' => 0,
                        'm_rep' => 0, 'm_set' => 0, 'm_par' => 0, 'm_tcis' => 0
                    ];
                } catch (PDOException $e) {
                    $error = "เกิดข้อผิดพลาดในการบันทึกข้อมูลเจ้าหน้าที่: " . $e->getMessage();
                }
            }
        }
    } elseif ($_POST['action'] === 'register_citizen') {
        $citizen_name = trim($_POST['citizen_name'] ?? '');
        $citizen_idcard = preg_replace('/[^0-9]/', '', $_POST['citizen_idcard'] ?? '');
        $citizen_mobile = preg_replace('/[^0-9]/', '', $_POST['citizen_mobile'] ?? '');

        $citizen_form_data = [
            'citizen_name' => $citizen_name,
            'citizen_idcard' => $citizen_idcard,
            'citizen_mobile' => $citizen_mobile
        ];

        if (empty($citizen_name) || mb_strlen($citizen_name) < 2) {
            $error = "กรุณากรอกชื่อ-นามสกุลของประชาชนให้ครบถ้วน";
        } elseif (strlen($citizen_idcard) !== 13) {
            $error = "เลขบัตรประชาชนต้องมี 13 หลัก";
        } elseif (strlen($citizen_mobile) < 9 || strlen($citizen_mobile) > 10) {
            $error = "เบอร์โทรศัพท์ต้องมี 9-10 หลัก";
        } else {
            try {
                $stmt = $pdo->prepare("SELECT id FROM person WHERE idcard = :idcard OR mobile = :mobile LIMIT 1");
                $stmt->execute(['idcard' => $citizen_idcard, 'mobile' => $citizen_mobile]);
                if ($stmt->fetch()) {
                    $error = "ข้อมูลประชาชนนี้มีอยู่ในระบบแล้ว";
                } else {
                    $columns = [];
                    $columnStmt = $pdo->query("SHOW COLUMNS FROM person");
                    if ($columnStmt) {
                        $columns = array_map(fn($row) => $row['Field'], $columnStmt->fetchAll(PDO::FETCH_ASSOC));
                    }

                    $insertCols = [];
                    $insertValues = [];
                    $params = [];

                    if (in_array('fullname', $columns, true)) {
                        $insertCols[] = 'fullname';
                        $insertValues[] = '?';
                        $params[] = $citizen_name;
                    } elseif (in_array('name', $columns, true)) {
                        $insertCols[] = 'name';
                        $insertValues[] = '?';
                        $params[] = $citizen_name;
                    }

                    if (in_array('idcard', $columns, true)) {
                        $insertCols[] = 'idcard';
                        $insertValues[] = '?';
                        $params[] = $citizen_idcard;
                    }

                    if (in_array('mobile', $columns, true)) {
                        $insertCols[] = 'mobile';
                        $insertValues[] = '?';
                        $params[] = $citizen_mobile;
                    }

                    if (in_array('hospcode', $columns, true)) {
                        $insertCols[] = 'hospcode';
                        $insertValues[] = '?';
                        $params[] = '';
                    }

                    if (in_array('status', $columns, true)) {
                        $insertCols[] = 'status';
                        $insertValues[] = '?';
                        $params[] = 'active';
                    }

                    if (empty($insertCols)) {
                        throw new Exception('ระบบไม่พบโครงสร้างข้อมูลประชาชนที่รองรับ');
                    }

                    $insertStmt = $pdo->prepare("INSERT INTO person (" . implode(', ', $insertCols) . ") VALUES (" . implode(', ', $insertValues) . ")");
                    $insertStmt->execute($params);

                    $success = true;
                    $success_message = 'ลงทะเบียนประชาชนสำเร็จ คุณสามารถเข้าสู่ระบบด้วยเลขบัตรประชาชนและเบอร์โทรศัพท์ได้เลย';
                    $citizen_form_data = [
                        'citizen_name' => '',
                        'citizen_idcard' => '',
                        'citizen_mobile' => ''
                    ];
                }
            } catch (Exception $e) {
                $error = 'ไม่สามารถบันทึกข้อมูลประชาชนได้ในขณะนี้ กรุณาลองใหม่อีกครั้ง';
                error_log('Citizen registration failed: ' . $e->getMessage());
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สำนักงานสาธารณสุขอำเภอเทพา | ระบบจัดการสมาชิก - ลงทะเบียน</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <script>
        // SweetAlert2 โหลดภายหลังแบบ idle ไม่บล็อกการแสดงหน้าแรก
        // หน้าลงทะเบียนไม่ใช้ Swal ตอนเปิดหน้า จึงเลื่อน CSS/JS ไปโหลดเมื่อเบราว์เซอร์ว่าง
        function loadSwalLazy() {
            var css = document.createElement('link');
            css.rel = 'stylesheet';
            css.href = 'https://cdnjs.cloudflare.com/ajax/libs/sweetalert2/11.10.7/sweetalert2.min.css';
            document.head.appendChild(css);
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
        }
        if ('requestIdleCallback' in window) {
            requestIdleCallback(loadSwalLazy, { timeout: 2500 });
        } else {
            window.addEventListener('load', function () { setTimeout(loadSwalLazy, 800); });
        }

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
        .register-wrapper {
            position: relative;
            z-index: 1;
            width: 100%;
            max-width: 540px;
            margin: 0 auto;
        }
        .register-card {
            background: rgba(255, 255, 255, 0.96);
            border-radius: 2rem;
            padding: 2.5rem 2rem;
            box-shadow: 0 8px 24px rgba(10, 76, 58, 0.18);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }
        .register-card .card-header {
            text-align: center;
            margin-bottom: 1.5rem;
        }
        .register-card .card-header .icon-wrap {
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
        .register-card .card-header .icon-wrap i {
            font-size: 2.2rem;
            color: white;
        }
        .register-card .card-header h2 {
            font-size: 1.8rem;
            font-weight: 700;
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            margin-bottom: 0.25rem;
        }
        .register-card .card-header p {
            color: #5a7a6a;
            font-size: 0.95rem;
        }
        .register-card .card-header .org-name {
            font-size: 1.1rem;
            font-weight: 600;
            color: #1a7a5a;
            margin-top: 0.25rem;
        }
        .input-group {
            position: relative;
            margin-bottom: 0.7rem;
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
            padding: 0.7rem 1rem 0.7rem 2.8rem;
            border: 2px solid #e2e8f0;
            border-radius: 14px;
            font-family: 'Kanit', sans-serif;
            font-size: 0.95rem;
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

        .password-requirements {
            background: #f8fbfa;
            border-radius: 12px;
            padding: 0.7rem 1rem;
            margin: 0.3rem 0 0.8rem 0;
            border: 1px solid #e2e8f0;
            transition: all 0.3s ease;
        }
        .password-requirements .req-title {
            font-size: 0.8rem;
            color: #5a7a6a;
            margin-bottom: 0.3rem;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .password-requirements .req-title i { color: #f6c445; }
        .req-item {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.8rem;
            color: #8aae9e;
            padding: 0.1rem 0;
            transition: all 0.3s ease;
        }
        .req-item i { width: 16px; font-size: 0.7rem; text-align: center; transition: all 0.3s ease; }
        .req-item .req-icon-pass { color: #22c55e; }
        .req-item .req-icon-fail { color: #e2e8f0; }
        .req-item .req-text-pass { color: #22c55e; font-weight: 500; }
        .req-item .req-text-fail { color: #8aae9e; }

        .select-field {
            width: 100%;
            padding: 0.7rem 1rem 0.7rem 2.8rem;
            border: 2px solid #e2e8f0;
            border-radius: 14px;
            font-family: 'Kanit', sans-serif;
            font-size: 0.95rem;
            background: #f8fbfa;
            color: #1a3a3a;
            appearance: none;
            cursor: pointer;
        }
        .select-field:focus {
            border-color: #1a7a5a;
            box-shadow: 0 0 0 4px rgba(26, 106, 74, 0.1);
            outline: none;
        }
        .checkbox-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 0.3rem 0.8rem;
            margin: 0.4rem 0 0.8rem;
            padding: 0.7rem 1rem;
            background: #f8fbfa;
            border-radius: 14px;
            border: 2px solid #e2e8f0;
        }
        .checkbox-group {
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        .checkbox-group input[type="checkbox"] {
            width: 1rem;
            height: 1rem;
            accent-color: #1a7a5a;
            cursor: pointer;
            flex-shrink: 0;
        }
        .checkbox-group label {
            color: #1a3a3a;
            font-size: 0.85rem;
            cursor: pointer;
        }
        .checkbox-group label i { color: #1a7a5a; width: 16px; }
        .btn-register {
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
            transition: filter .15s ease;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            margin-top: 0.5rem;
        }
        .btn-register:hover { filter: brightness(1.05); }
        .btn-register:disabled { opacity: .7; cursor: progress; }
        .register-footer {
            margin-top: 1.5rem;
            padding-top: 1.5rem;
            border-top: 1px solid #e2e8f0;
            text-align: center;
        }
        .register-footer .login-link {
            color: #1a7a5a;
            font-weight: 600;
            transition: 0.3s;
            text-decoration: none;
        }
        .register-footer .login-link:hover { color: #0a4c3a; text-decoration: underline; }
        .register-footer .footer-note {
            font-size: 0.8rem;
            color: #8aae9e;
            margin-top: 0.5rem;
        }
        .register-footer .footer-note i { color: #f6c445; }
        .section-label {
            font-size: 0.85rem;
            font-weight: 600;
            color: #0a4c3a;
            margin-bottom: 0.3rem;
            display: block;
        }
        .mode-switch {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 0.7rem;
            margin-bottom: 1rem;
        }
        .mode-btn {
            border: 2px solid #dceee8;
            background: #f8fbfa;
            color: #5a7a6a;
            padding: 0.8rem 0.9rem;
            border-radius: 14px;
            font-family: 'Kanit', sans-serif;
            font-size: 0.95rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.45rem;
        }
        .mode-btn.active {
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            color: white;
            border-color: #1a7a5a;
            box-shadow: 0 8px 20px rgba(10, 76, 58, 0.2);
        }
        .role-panel {
            display: none;
        }
        .role-panel.active {
            display: block;
        }
        .role-hint {
            font-size: 0.8rem;
            color: #5a7a6a;
            margin-bottom: 0.8rem;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .role-hint i {
            color: #1a7a5a;
        }
        /* ===== ปุ่มกลับหน้าหลัก ===== */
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
        @media (max-width: 480px) {
            .register-card { padding: 1.5rem 1rem; border-radius: 1.5rem; }
            .register-card .card-header h2 { font-size: 1.5rem; }
            .register-card .card-header .org-name { font-size: 0.9rem; }
            .checkbox-grid { grid-template-columns: 1fr; }
            .password-requirements { padding: 0.5rem 0.7rem; }
            .req-item { font-size: 0.75rem; }
        }
    </style>
</head>
<body>

<div class="register-wrapper">
    <div class="register-card">
        <!-- ปุ่มกลับหน้าหลัก -->
        <a href="main.php" class="btn-back-home">
            <i class="fas fa-arrow-left"></i> กลับหน้าหลัก
        </a>

        <div class="card-header">
            <div class="icon-wrap">
                <i class="fas fa-user-plus"></i>
            </div>
            <h2>ลงทะเบียนผู้ใช้งาน</h2>
            <div class="org-name">สำนักงานสาธารณสุขอำเภอเทพา</div>
            <p style="color: #5a7a6a; font-size: 0.9rem; margin-top: 0.25rem;">กรอกข้อมูลเพื่อสร้างบัญชีใหม่</p>
        </div>

        <?php if ($success): ?>
            <script>
                window.showSwal({
                    icon: 'success',
                    title: 'ลงทะเบียนสำเร็จ',
                    text: <?= json_encode($success_message, JSON_UNESCAPED_UNICODE) ?>,
                    confirmButtonColor: '#1a7a5a',
                    confirmButtonText: 'ไปที่หน้าเข้าสู่ระบบ'
                }).then(() => {
                    window.location.href = 'login.php';
                });
            </script>
        <?php endif; ?>

        <div class="mode-switch" role="tablist" aria-label="เลือกประเภทการลงทะเบียน">
            <button type="button" class="mode-btn <?= $register_mode === 'staff' ? 'active' : '' ?>" data-mode="staff">
                <i class="fas fa-user-shield"></i> เจ้าหน้าที่
            </button>
            <button type="button" class="mode-btn <?= $register_mode === 'citizen' ? 'active' : '' ?>" data-mode="citizen">
                <i class="fas fa-users"></i> ประชาชน
            </button>
        </div>

        <div class="role-panel <?= $register_mode === 'staff' ? 'active' : '' ?>" id="staffPanel">
            <div class="role-hint">
                <i class="fas fa-id-badge"></i> สำหรับบัญชีเจ้าหน้าที่และผู้ดูแลระบบ
            </div>
            <form method="post" id="staffForm" class="role-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="register_staff">
                <input type="hidden" name="register_mode" value="staff">

                <div class="input-group">
                    <input type="text" name="name" class="input-field" placeholder="ชื่อ-นามสกุล" value="<?= htmlspecialchars($form_data['name']) ?>" required>
                    <i class="fas fa-user input-icon"></i>
                </div>

                <div class="input-group">
                    <input type="email" name="email" class="input-field" placeholder="อีเมล" value="<?= htmlspecialchars($form_data['email']) ?>" required>
                    <i class="fas fa-envelope input-icon"></i>
                </div>

                <div class="input-group">
                    <input type="password" name="password" id="password" class="input-field input-field-with-toggle" placeholder="รหัสผ่าน" required>
                    <i class="fas fa-lock input-icon"></i>
                    <button type="button" class="password-toggle" id="togglePassword" aria-label="แสดง/ซ่อนรหัสผ่าน">
                        <i class="fas fa-eye" id="passwordIcon"></i>
                    </button>
                </div>

                <div class="password-requirements" id="passwordRequirements">
                    <div class="req-title">
                        <i class="fas fa-shield-alt"></i> เงื่อนไขรหัสผ่านที่ปลอดภัย
                    </div>
                    <div class="req-item" id="reqLength">
                        <i class="fas fa-circle req-icon-fail"></i>
                        <span class="req-text-fail">ความยาวอย่างน้อย <strong>12</strong> ตัวอักษร</span>
                    </div>
                    <div class="req-item" id="reqUppercase">
                        <i class="fas fa-circle req-icon-fail"></i>
                        <span class="req-text-fail">มีตัวพิมพ์ใหญ่ <strong>A-Z</strong> อย่างน้อย 1 ตัว</span>
                    </div>
                    <div class="req-item" id="reqLowercase">
                        <i class="fas fa-circle req-icon-fail"></i>
                        <span class="req-text-fail">มีตัวพิมพ์เล็ก <strong>a-z</strong> อย่างน้อย 1 ตัว</span>
                    </div>
                    <div class="req-item" id="reqNumber">
                        <i class="fas fa-circle req-icon-fail"></i>
                        <span class="req-text-fail">มีตัวเลข <strong>0-9</strong> อย่างน้อย 1 ตัว</span>
                    </div>
                </div>

                <div class="input-group">
                    <input type="password" name="password_confirm" id="password_confirm" class="input-field input-field-with-toggle" placeholder="ยืนยันรหัสผ่าน" required>
                    <i class="fas fa-check-circle input-icon"></i>
                    <button type="button" class="password-toggle" id="togglePasswordConfirm" aria-label="แสดง/ซ่อนรหัสผ่าน">
                        <i class="fas fa-eye" id="passwordConfirmIcon"></i>
                    </button>
                </div>

                <div class="input-group">
                    <select name="status_user" class="select-field" required>
                        <option value="staff" <?= $form_data['status_user'] === 'staff' ? 'selected' : '' ?>>เจ้าหน้าที่ (staff)</option>
                        <option value="admin" <?= $form_data['status_user'] === 'admin' ? 'selected' : '' ?>>ผู้ดูแลระบบ (admin)</option>
                    </select>
                    <i class="fas fa-user-tag input-icon"></i>
                </div>

                <div class="input-group">
                    <input type="text" name="hospcode" class="input-field" placeholder="รหัสหน่วยงาน (ถ้ามี)" value="<?= htmlspecialchars($form_data['hospcode']) ?>">
                    <i class="fas fa-hospital input-icon"></i>
                </div>

                <span class="section-label"><i class="fas fa-shield-alt"></i> สิทธิ์การเข้าถึงระบบ</span>
                <div class="checkbox-grid">
                    <div class="checkbox-group">
                        <input type="checkbox" name="m_web" id="m_web" value="1" <?= $form_data['m_web'] ? 'checked' : '' ?>>
                        <label for="m_web"><i class="fas fa-globe"></i> m_web</label>
                    </div>
                    <div class="checkbox-group">
                        <input type="checkbox" name="m_doc" id="m_doc" value="1" <?= $form_data['m_doc'] ? 'checked' : '' ?>>
                        <label for="m_doc"><i class="fas fa-file-medical"></i> m_doc</label>
                    </div>
                    <div class="checkbox-group">
                        <input type="checkbox" name="m_eoc" id="m_eoc" value="1" <?= $form_data['m_eoc'] ? 'checked' : '' ?>>
                        <label for="m_eoc"><i class="fas fa-ambulance"></i> m_eoc</label>
                    </div>
                    <div class="checkbox-group">
                        <input type="checkbox" name="m_eve" id="m_eve" value="1" <?= $form_data['m_eve'] ? 'checked' : '' ?>>
                        <label for="m_eve"><i class="fas fa-calendar-check"></i> m_eve</label>
                    </div>
                    <div class="checkbox-group">
                        <input type="checkbox" name="m_rep" id="m_rep" value="1" <?= $form_data['m_rep'] ? 'checked' : '' ?>>
                        <label for="m_rep"><i class="fas fa-chart-bar"></i> m_rep</label>
                    </div>
                    <div class="checkbox-group">
                        <input type="checkbox" name="m_set" id="m_set" value="1" <?= $form_data['m_set'] ? 'checked' : '' ?>>
                        <label for="m_set"><i class="fas fa-cogs"></i> m_set</label>
                    </div>
                    <div class="checkbox-group">
                        <input type="checkbox" name="m_par" id="m_par" value="1" <?= $form_data['m_par'] ? 'checked' : '' ?>>
                        <label for="m_par"><i class="fas fa-users"></i> m_par</label>
                    </div>
                    <div class="checkbox-group">
                        <input type="checkbox" name="m_tcis" id="m_tcis" value="1" <?= $form_data['m_tcis'] ? 'checked' : '' ?>>
                        <label for="m_tcis"><i class="fas fa-database"></i> m_tcis</label>
                    </div>
                </div>

                <button type="submit" class="btn-register">
                    <i class="fas fa-user-plus"></i> ลงทะเบียนเจ้าหน้าที่
                </button>
            </form>
        </div>

        <div class="role-panel <?= $register_mode === 'citizen' ? 'active' : '' ?>" id="citizenPanel">
            <div class="role-hint">
                <i class="fas fa-user-check"></i> สำหรับผู้ใช้งานทั่วไปที่เข้าสู่ระบบด้วยบัตรประชาชน
            </div>
            <form method="post" id="citizenForm" class="role-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="register_citizen">
                <input type="hidden" name="register_mode" value="citizen">

                <div class="input-group">
                    <input type="text" name="citizen_name" class="input-field" placeholder="ชื่อ-นามสกุล" value="<?= htmlspecialchars($citizen_form_data['citizen_name']) ?>" required>
                    <i class="fas fa-user input-icon"></i>
                </div>

                <div class="input-group">
                    <input type="text" name="citizen_idcard" class="input-field" placeholder="เลขบัตรประชาชน 13 หลัก" maxlength="13" inputmode="numeric" value="<?= htmlspecialchars($citizen_form_data['citizen_idcard']) ?>" required>
                    <i class="fas fa-id-card input-icon"></i>
                </div>

                <div class="input-group">
                    <input type="tel" name="citizen_mobile" class="input-field" placeholder="เบอร์โทรศัพท์" maxlength="10" inputmode="numeric" value="<?= htmlspecialchars($citizen_form_data['citizen_mobile']) ?>" required>
                    <i class="fas fa-phone-alt input-icon"></i>
                </div>

                <button type="submit" class="btn-register">
                    <i class="fas fa-user-plus"></i> ลงทะเบียนประชาชน
                </button>
            </form>
        </div>

        <div class="register-footer">
            <div>
                <a href="login.php" class="login-link">
                    <i class="fas fa-sign-in-alt"></i> มีบัญชีแล้ว? เข้าสู่ระบบ
                </a>
            </div>
            <div class="footer-note">
                <i class="fas fa-shield-alt"></i> ข้อมูลของคุณจะถูกเก็บเป็นความลับ
            </div>
        </div>
    </div>
</div>

<script>
    // ===== Toggle Register Mode =====
    const modeButtons = document.querySelectorAll('.mode-btn');
    const rolePanels = document.querySelectorAll('.role-panel');

    modeButtons.forEach(button => {
        button.addEventListener('click', function() {
            const targetMode = this.getAttribute('data-mode');
            modeButtons.forEach(btn => btn.classList.toggle('active', btn === this));
            rolePanels.forEach(panel => {
                panel.classList.toggle('active', panel.id === `${targetMode}Panel`);
            });
        });
    });

    // ===== Toggle Password =====
    const togglePassword = document.getElementById('togglePassword');
    const passwordField = document.getElementById('password');
    const passwordIcon = document.getElementById('passwordIcon');

    if (togglePassword) {
        togglePassword.addEventListener('click', function() {
            const type = passwordField.getAttribute('type') === 'password' ? 'text' : 'password';
            passwordField.setAttribute('type', type);
            if (type === 'password') {
                passwordIcon.classList.remove('fa-eye-slash');
                passwordIcon.classList.add('fa-eye');
            } else {
                passwordIcon.classList.remove('fa-eye');
                passwordIcon.classList.add('fa-eye-slash');
            }
        });
    }

    const togglePasswordConfirm = document.getElementById('togglePasswordConfirm');
    const passwordConfirmField = document.getElementById('password_confirm');
    const passwordConfirmIcon = document.getElementById('passwordConfirmIcon');

    if (togglePasswordConfirm) {
        togglePasswordConfirm.addEventListener('click', function() {
            const type = passwordConfirmField.getAttribute('type') === 'password' ? 'text' : 'password';
            passwordConfirmField.setAttribute('type', type);
            if (type === 'password') {
                passwordConfirmIcon.classList.remove('fa-eye-slash');
                passwordConfirmIcon.classList.add('fa-eye');
            } else {
                passwordConfirmIcon.classList.remove('fa-eye');
                passwordConfirmIcon.classList.add('fa-eye-slash');
            }
        });
    }

    // ===== Real-time Password Validation =====
    const reqLength = document.getElementById('reqLength');
    const reqUppercase = document.getElementById('reqUppercase');
    const reqLowercase = document.getElementById('reqLowercase');
    const reqNumber = document.getElementById('reqNumber');

    function validatePassword(password) {
        const hasLength = password.length >= 12;
        const hasUppercase = /[A-Z]/.test(password);
        const hasLowercase = /[a-z]/.test(password);
        const hasNumber = /[0-9]/.test(password);

        updateRequirement(reqLength, hasLength, 'ความยาวอย่างน้อย <strong>12</strong> ตัวอักษร');
        updateRequirement(reqUppercase, hasUppercase, 'มีตัวพิมพ์ใหญ่ <strong>A-Z</strong> อย่างน้อย 1 ตัว');
        updateRequirement(reqLowercase, hasLowercase, 'มีตัวพิมพ์เล็ก <strong>a-z</strong> อย่างน้อย 1 ตัว');
        updateRequirement(reqNumber, hasNumber, 'มีตัวเลข <strong>0-9</strong> อย่างน้อย 1 ตัว');

        return hasLength && hasUppercase && hasLowercase && hasNumber;
    }

    function updateRequirement(element, isValid, text) {
        const icon = element.querySelector('i');
        const span = element.querySelector('span');
        if (isValid) {
            icon.className = 'fas fa-check-circle req-icon-pass';
            span.className = 'req-text-pass';
            span.innerHTML = '✅ ' + text;
        } else {
            icon.className = 'fas fa-circle req-icon-fail';
            span.className = 'req-text-fail';
            span.innerHTML = '❌ ' + text;
        }
    }

    passwordField.addEventListener('input', function() {
        validatePassword(this.value);
    });

    if (passwordField.value) {
        validatePassword(passwordField.value);
    }

    // ===== สถานะกำลังส่งฟอร์ม (ลดอาการเหมือนค้าง/กดซ้ำ) =====
    ['staffForm', 'citizenForm'].forEach(function (fid) {
        var f = document.getElementById(fid);
        if (!f) return;
        f.addEventListener('submit', function () {
            var btn = f.querySelector('button[type="submit"]');
            if (btn && !btn.disabled) {
                btn.disabled = true;
                btn.dataset.orig = btn.innerHTML;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> กำลังดำเนินการ…';
            }
        });
    });

    // ===== Form Validation =====
    document.getElementById('staffForm').addEventListener('submit', function(e) {
        const name = document.querySelector('input[name="name"]').value.trim();
        const email = document.querySelector('input[name="email"]').value.trim();
        const password = document.querySelector('input[name="password"]').value;
        const confirm = document.querySelector('input[name="password_confirm"]').value;

        if (name.length < 2) {
            e.preventDefault();
            window.showSwal({
                icon: 'warning',
                title: 'ชื่อ-นามสกุล',
                text: 'กรุณากรอกชื่อ-นามสกุลให้ถูกต้อง (อย่างน้อย 2 ตัวอักษร)',
                confirmButtonColor: '#1a7a5a',
                confirmButtonText: 'ตกลง'
            });
            return;
        }

        if (!email || !email.includes('@')) {
            e.preventDefault();
            window.showSwal({
                icon: 'warning',
                title: 'อีเมลไม่ถูกต้อง',
                text: 'กรุณากรอกอีเมลให้ถูกต้อง',
                confirmButtonColor: '#1a7a5a',
                confirmButtonText: 'ตกลง'
            });
            return;
        }

        if (password.length < 12) {
            e.preventDefault();
            window.showSwal({
                icon: 'warning',
                title: 'รหัสผ่านไม่ปลอดภัย',
                html: 'รหัสผ่านต้องมีความยาว <strong>อย่างน้อย 12 ตัวอักษร</strong>',
                confirmButtonColor: '#1a7a5a',
                confirmButtonText: 'ตกลง'
            });
            return;
        }

        if (!/[A-Z]/.test(password)) {
            e.preventDefault();
            window.showSwal({
                icon: 'warning',
                title: 'รหัสผ่านไม่ปลอดภัย',
                html: 'รหัสผ่านต้องมี <strong>ตัวพิมพ์ใหญ่ (A-Z)</strong> อย่างน้อย 1 ตัว',
                confirmButtonColor: '#1a7a5a',
                confirmButtonText: 'ตกลง'
            });
            return;
        }

        if (!/[a-z]/.test(password)) {
            e.preventDefault();
            window.showSwal({
                icon: 'warning',
                title: 'รหัสผ่านไม่ปลอดภัย',
                html: 'รหัสผ่านต้องมี <strong>ตัวพิมพ์เล็ก (a-z)</strong> อย่างน้อย 1 ตัว',
                confirmButtonColor: '#1a7a5a',
                confirmButtonText: 'ตกลง'
            });
            return;
        }

        if (!/[0-9]/.test(password)) {
            e.preventDefault();
            window.showSwal({
                icon: 'warning',
                title: 'รหัสผ่านไม่ปลอดภัย',
                html: 'รหัสผ่านต้องมี <strong>ตัวเลข (0-9)</strong> อย่างน้อย 1 ตัว',
                confirmButtonColor: '#1a7a5a',
                confirmButtonText: 'ตกลง'
            });
            return;
        }

        if (password !== confirm) {
            e.preventDefault();
            window.showSwal({
                icon: 'warning',
                title: 'รหัสผ่านไม่ตรงกัน',
                text: 'กรุณายืนยันรหัสผ่านให้ตรงกัน',
                confirmButtonColor: '#1a7a5a',
                confirmButtonText: 'ตกลง'
            });
        }
    });

    <?php if (!empty($error)): ?>
    window.showSwal({
        icon: 'error',
        title: 'เกิดข้อผิดพลาด',
        html: `<?= htmlspecialchars($error, ENT_QUOTES) ?>`,
        confirmButtonColor: '#1a7a5a',
        confirmButtonText: 'ตกลง'
    });
    <?php endif; ?>
</script>

</body>
</html>