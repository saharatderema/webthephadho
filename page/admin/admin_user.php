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

// CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$message_type = '';
$error = '';

// ============================================================
// โหลดค่าตั้งค่าระบบผู้ใช้ (จากตาราง settings)
// ============================================================
$settings = [];
try {
    $tableExists = false;
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'settings'");
        $tableExists = $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        $tableExists = false;
    }

    if ($tableExists) {
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_group = 'user'");
        $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }
} catch (PDOException $e) {
    $settings = [];
}

$default_settings = [
    'password_min_length' => '12',
    'password_require_uppercase' => '1',
    'password_require_lowercase' => '1',
    'password_require_number' => '1',
    'password_require_special' => '0',
    'login_max_attempts' => '5',
    'login_lockout_minutes' => '15',
    'default_m_web' => '1',
    'default_m_doc' => '0',
    'default_m_eoc' => '0',
    'default_m_eve' => '0',
    'default_m_rep' => '0',
    'default_m_set' => '0',
    'default_m_par' => '0',
    'default_m_tcis' => '0',
    'default_status_user' => 'user',
    'enable_registration' => '1',
    'require_approval' => '0',
];

foreach ($default_settings as $key => $value) {
    if (!isset($settings[$key])) {
        $settings[$key] = $value;
    }
}

// ============================================================
// ดึงข้อมูลผู้ใช้ทั้งหมด
// ============================================================
$stmt = $pdo->query("
    SELECT id, name, email, hospcode, status_user, status_active, is_active,
           m_doc, m_eoc, m_eve, m_rep, m_set, m_par, m_tcis, m_web,
           create_at, d_update, failed_login, locked_until
    FROM users 
    ORDER BY id DESC
");
$users = $stmt->fetchAll();

// ============================================================
// เพิ่มผู้ใช้
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error = "CSRF token ไม่ถูกต้อง";
    } else {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $password_confirm = $_POST['password_confirm'] ?? '';
        $status_user = $_POST['status_user'] ?? 'user';
        $hospcode = trim($_POST['hospcode'] ?? '');
        
        $perms = [];
        $perm_fields = ['m_web', 'm_doc', 'm_eoc', 'm_eve', 'm_rep', 'm_set', 'm_par', 'm_tcis'];
        foreach ($perm_fields as $field) {
            $perms[$field] = isset($_POST[$field]) ? 1 : 0;
        }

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
        } elseif (!in_array($status_user, ['admin', 'user', 'staff'])) {
            $error = "บทบาทผู้ใช้ไม่ถูกต้อง";
        } else {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
            $stmt->execute(['email' => $email]);
            if ($stmt->fetch()) {
                $error = "อีเมลนี้มีอยู่ในระบบแล้ว";
            } else {
                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                try {
                    $stmt = $pdo->prepare("
                        INSERT INTO users (
                            name, email, password, hospcode, status_user, 
                            status_active, is_active,
                            m_doc, m_eoc, m_eve, m_rep, m_set, m_par, m_tcis, m_web,
                            create_at, d_update, failed_login, locked_until
                        ) VALUES (
                            :name, :email, :password, :hospcode, :status_user,
                            1, 1,
                            :m_doc, :m_eoc, :m_eve, :m_rep, :m_set, :m_par, :m_tcis, :m_web,
                            NOW(), NOW(), 0, NULL
                        )
                    ");
                    $stmt->execute([
                        'name' => $name,
                        'email' => $email,
                        'password' => $hashed_password,
                        'hospcode' => $hospcode,
                        'status_user' => $status_user,
                        'm_doc' => $perms['m_doc'],
                        'm_eoc' => $perms['m_eoc'],
                        'm_eve' => $perms['m_eve'],
                        'm_rep' => $perms['m_rep'],
                        'm_set' => $perms['m_set'],
                        'm_par' => $perms['m_par'],
                        'm_tcis' => $perms['m_tcis'],
                        'm_web' => $perms['m_web']
                    ]);
                    $message = "เพิ่มผู้ใช้สำเร็จ";
                    $message_type = 'success';
                    header("Location: " . BASE_PATH . "/page/admin/admin_user.php");
                    exit;
                } catch (PDOException $e) {
                    $error = "เกิดข้อผิดพลาด: " . $e->getMessage();
                }
            }
        }
    }
}

// ============================================================
// แก้ไขผู้ใช้ (อ้างอิง id)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error = "CSRF token ไม่ถูกต้อง";
    } else {
        $user_id = intval($_POST['user_id']);
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $status_user = $_POST['status_user'] ?? 'user';
        $hospcode = trim($_POST['hospcode'] ?? '');
        $status_active = isset($_POST['status_active']) ? 1 : 0;
        $is_active = isset($_POST['is_active']) ? 1 : 0;
        
        $perms = [];
        $perm_fields = ['m_web', 'm_doc', 'm_eoc', 'm_eve', 'm_rep', 'm_set', 'm_par', 'm_tcis'];
        foreach ($perm_fields as $field) {
            $perms[$field] = isset($_POST[$field]) ? 1 : 0;
        }

        if (empty($name) || strlen($name) < 2) {
            $error = "กรุณากรอกชื่อ-นามสกุล (อย่างน้อย 2 ตัวอักษร)";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "รูปแบบอีเมลไม่ถูกต้อง";
        } elseif (!empty($password) && strlen($password) < 12) {
            $error = "รหัสผ่านต้องมีความยาวอย่างน้อย 12 ตัวอักษร";
        } elseif (!empty($password) && !preg_match('/[A-Z]/', $password)) {
            $error = "รหัสผ่านต้องมีตัวพิมพ์ใหญ่อย่างน้อย 1 ตัว (A-Z)";
        } elseif (!empty($password) && !preg_match('/[a-z]/', $password)) {
            $error = "รหัสผ่านต้องมีตัวพิมพ์เล็กอย่างน้อย 1 ตัว (a-z)";
        } elseif (!empty($password) && !preg_match('/[0-9]/', $password)) {
            $error = "รหัสผ่านต้องมีตัวเลขอย่างน้อย 1 ตัว (0-9)";
        } elseif (!in_array($status_user, ['admin', 'user', 'staff'])) {
            $error = "บทบาทผู้ใช้ไม่ถูกต้อง";
        } else {
            try {
                $sql = "UPDATE users SET 
                            name = :name,
                            email = :email,
                            hospcode = :hospcode,
                            status_user = :status_user,
                            status_active = :status_active,
                            is_active = :is_active,
                            m_doc = :m_doc,
                            m_eoc = :m_eoc,
                            m_eve = :m_eve,
                            m_rep = :m_rep,
                            m_set = :m_set,
                            m_par = :m_par,
                            m_tcis = :m_tcis,
                            m_web = :m_web,
                            d_update = NOW()
                ";
                $params = [
                    'name' => $name,
                    'email' => $email,
                    'hospcode' => $hospcode,
                    'status_user' => $status_user,
                    'status_active' => $status_active,
                    'is_active' => $is_active,
                    'm_doc' => $perms['m_doc'],
                    'm_eoc' => $perms['m_eoc'],
                    'm_eve' => $perms['m_eve'],
                    'm_rep' => $perms['m_rep'],
                    'm_set' => $perms['m_set'],
                    'm_par' => $perms['m_par'],
                    'm_tcis' => $perms['m_tcis'],
                    'm_web' => $perms['m_web'],
                    'id' => $user_id
                ];

                if (!empty($password)) {
                    $sql .= ", password = :password";
                    $params['password'] = password_hash($password, PASSWORD_DEFAULT);
                }

                $sql .= " WHERE id = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);

                $message = "อัปเดตข้อมูลผู้ใช้สำเร็จ";
                $message_type = 'success';
                header("Location: " . BASE_PATH . "/page/admin/admin_user.php");
                exit;
            } catch (PDOException $e) {
                $error = "เกิดข้อผิดพลาด: " . $e->getMessage();
            }
        }
    }
}

// ============================================================
// ลบผู้ใช้ (เปลี่ยน is_active = 0)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error = "CSRF token ไม่ถูกต้อง";
    } else {
        $user_id = intval($_POST['user_id']);
        try {
            $stmt = $pdo->prepare("UPDATE users SET is_active = 0, status_active = 0, d_update = NOW() WHERE id = :id");
            $stmt->execute(['id' => $user_id]);
            $message = "ปิดการใช้งานผู้ใช้สำเร็จ";
            $message_type = 'success';
            header("Location: " . BASE_PATH . "/page/admin/admin_user.php");
            exit;
        } catch (PDOException $e) {
            $error = "เกิดข้อผิดพลาด: " . $e->getMessage();
        }
    }
}

// ============================================================
// เปิดใช้งานผู้ใช้
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'activate') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error = "CSRF token ไม่ถูกต้อง";
    } else {
        $user_id = intval($_POST['user_id']);
        try {
            $stmt = $pdo->prepare("UPDATE users SET is_active = 1, status_active = 1, failed_login = 0, locked_until = NULL, d_update = NOW() WHERE id = :id");
            $stmt->execute(['id' => $user_id]);
            $message = "เปิดการใช้งานผู้ใช้สำเร็จ";
            $message_type = 'success';
            header("Location: " . BASE_PATH . "/page/admin/admin_user.php");
            exit;
        } catch (PDOException $e) {
            $error = "เกิดข้อผิดพลาด: " . $e->getMessage();
        }
    }
}

// ============================================================
// บันทึกการตั้งค่าระบบผู้ใช้
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_settings') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error = "CSRF token ไม่ถูกต้อง";
    } else {
        try {
            $tableExists = false;
            try {
                $stmt = $pdo->query("SHOW TABLES LIKE 'settings'");
                $tableExists = $stmt->rowCount() > 0;
            } catch (PDOException $e) {
                $tableExists = false;
            }

            if (!$tableExists) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS settings (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        setting_key VARCHAR(100) NOT NULL UNIQUE,
                        setting_value TEXT,
                        setting_group VARCHAR(50) DEFAULT 'general',
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        INDEX idx_setting_key (setting_key),
                        INDEX idx_setting_group (setting_group)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ");
            }

            $settings_data = [
                'password_min_length' => intval($_POST['password_min_length'] ?? 12),
                'password_require_uppercase' => isset($_POST['password_require_uppercase']) ? 1 : 0,
                'password_require_lowercase' => isset($_POST['password_require_lowercase']) ? 1 : 0,
                'password_require_number' => isset($_POST['password_require_number']) ? 1 : 0,
                'password_require_special' => isset($_POST['password_require_special']) ? 1 : 0,
                'login_max_attempts' => intval($_POST['login_max_attempts'] ?? 5),
                'login_lockout_minutes' => intval($_POST['login_lockout_minutes'] ?? 15),
                'default_m_web' => isset($_POST['default_m_web']) ? 1 : 0,
                'default_m_doc' => isset($_POST['default_m_doc']) ? 1 : 0,
                'default_m_eoc' => isset($_POST['default_m_eoc']) ? 1 : 0,
                'default_m_eve' => isset($_POST['default_m_eve']) ? 1 : 0,
                'default_m_rep' => isset($_POST['default_m_rep']) ? 1 : 0,
                'default_m_set' => isset($_POST['default_m_set']) ? 1 : 0,
                'default_m_par' => isset($_POST['default_m_par']) ? 1 : 0,
                'default_m_tcis' => isset($_POST['default_m_tcis']) ? 1 : 0,
                'default_status_user' => $_POST['default_status_user'] ?? 'user',
                'enable_registration' => isset($_POST['enable_registration']) ? 1 : 0,
                'require_approval' => isset($_POST['require_approval']) ? 1 : 0,
            ];

            $stmt = $pdo->prepare("
                INSERT INTO settings (setting_key, setting_value, setting_group) 
                VALUES (:key, :value, 'user')
                ON DUPLICATE KEY UPDATE 
                    setting_value = VALUES(setting_value), 
                    updated_at = CURRENT_TIMESTAMP
            ");

            foreach ($settings_data as $key => $value) {
                $stmt->execute(['key' => $key, 'value' => $value]);
            }

            $message = "บันทึกการตั้งค่าสำเร็จ";
            $message_type = 'success';
            
            $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_group = 'user'");
            $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($default_settings as $key => $default) {
                if (!isset($settings[$key])) {
                    $settings[$key] = $default;
                }
            }

        } catch (PDOException $e) {
            $error = "เกิดข้อผิดพลาดในการบันทึก: " . $e->getMessage();
        }
    }
}

// ============================================================
// ดึงข้อมูลผู้ใช้สำหรับแก้ไข (modal)
// ============================================================
$edit_user = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => intval($_GET['edit'])]);
    $edit_user = $stmt->fetch(PDO::FETCH_ASSOC);
}

// ดึงจำนวนสำหรับ sidebar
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
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM web_images");
    $totalImages = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalImages = 0;
}
try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM web_documents");
    $totalDocuments = $stmt->fetchColumn();
} catch (PDOException $e) {
    $totalDocuments = 0;
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>จัดการผู้ใช้ - สำนักงานสาธารณสุขอำเภอเทพา</title>
    <base href="<?php echo BASE_HREF; ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" defer></script>
    <style>
        /* ===== CSS (มินิมอล & สม่ำเสมอ) ===== */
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

        .btn { padding: 10px 30px; border: none; border-radius: var(--radius-sm); font-weight: 600; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-size: 0.9rem; display: inline-flex; align-items: center; gap: 8px; }
        .btn-primary { background: var(--gradient-primary); color: white; box-shadow: 0 4px 20px rgba(10,76,58,0.25); }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 8px 35px rgba(10,76,58,0.35); }
        .btn-secondary { background: #eef0f4; color: #444; }
        .btn-secondary:hover { background: #e2e5ea; }
        .btn-danger { background: #c62828; color: white; box-shadow: 0 4px 20px rgba(198,40,40,0.25); }
        .btn-danger:hover { background: #b71c1c; transform: translateY(-2px); box-shadow: 0 8px 35px rgba(198,40,40,0.35); }
        .btn-success { background: #2e7d32; color: white; }
        .btn-success:hover { background: #1b5e20; transform: translateY(-2px); }

        .btn-sm { padding: 6px 14px; border: none; border-radius: var(--radius-sm); font-weight: 600; cursor: pointer; transition: var(--transition); font-family: 'Kanit', sans-serif; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; }

        .table-responsive { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 0 -10px; padding: 0 10px; }
        table { width: 100%; border-collapse: collapse; font-size: 0.9rem; min-width: 1200px; }
        table th { background: #f8f9fc; text-align: left; padding: 12px 16px; border-bottom: 2px solid #eef0f4; font-weight: 600; color: #444; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.5px; position: sticky; top: 0; z-index: 10; }
        table td { padding: 12px 16px; border-bottom: 1px solid #f0f2f5; vertical-align: middle; }
        table tr:hover td { background: #fafbfd; }

        .status-badge { display: inline-block; padding: 3px 14px; border-radius: 30px; font-size: 0.75rem; font-weight: 600; }
        .status-active { background: #e8f5e9; color: #2e7d32; }
        .status-inactive { background: #ffebee; color: #c62828; }
        .status-role-admin { background: #ff8a65; color: #4e342e; }
        .status-role-user { background: #e3f2fd; color: #1565c0; }
        .status-role-staff { background: #fff3e0; color: #e65100; }

        .perm-badge { display: inline-block; padding: 1px 10px; border-radius: 20px; font-size: 0.7rem; font-weight: 600; background: #e8f5e9; color: #2e7d32; margin: 1px 2px; }
        .perm-badge.disabled { background: #f5f5f5; color: #999; }

        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; font-weight: 600; margin-bottom: 4px; color: #333; font-size: 0.85rem; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px 14px; border: 2px solid #eef0f4; border-radius: var(--radius-sm); font-family: 'Kanit', sans-serif; font-size: 0.9rem; transition: var(--transition); background: #fafbfd; color: #1a1a2e; }
        .form-group input:focus, .form-group select:focus { border-color: #d32f2f; outline: none; box-shadow: 0 0 0 4px rgba(211,47,47,0.10); background: white; }

        .perm-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 8px; background: #f8f9fc; padding: 12px 16px; border-radius: var(--radius-sm); border: 2px solid #eef0f4; }
        .perm-checkbox { display: flex; align-items: center; gap: 8px; }
        .perm-checkbox input[type="checkbox"] { width: 1rem; height: 1rem; accent-color: #d32f2f; cursor: pointer; flex-shrink: 0; }
        .perm-checkbox label { font-size: 0.85rem; color: #444; cursor: pointer; }

        .modal-overlay {
            display: none;
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.5);
            z-index: 2000;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .modal-overlay.show { display: flex; }
        .modal-box {
            background: white;
            border-radius: var(--radius-lg);
            max-width: 800px;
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
        .modal-box .modal-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #f0f2f5; padding-bottom: 12px; margin-bottom: 20px; }
        .modal-box .modal-header h3 { font-size: 1.3rem; font-weight: 700; color: #1a1a2e; display: flex; align-items: center; gap: 10px; }
        .modal-box .modal-header h3 i { color: #d32f2f; }
        .modal-box .modal-close { background: none; border: none; font-size: 1.5rem; color: #999; cursor: pointer; transition: var(--transition); padding: 4px 8px; border-radius: 8px; }
        .modal-box .modal-close:hover { background: #f0f0f0; color: #333; }
        .modal-box .form-actions { display: flex; gap: 12px; justify-content: flex-end; margin-top: 20px; padding-top: 16px; border-top: 1px solid #f0f2f5; flex-wrap: wrap; }

        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }

        .alert { padding: 16px 22px; border-radius: var(--radius-sm); margin-bottom: 22px; font-weight: 500; display: flex; align-items: center; gap: 12px; border-left: 4px solid; }
        .alert-success { background: #e8f5e9; color: #2e7d32; border-left-color: #2e7d32; }
        .alert-error { background: #ffebee; color: #c62828; border-left-color: #c62828; }
        .alert i { font-size: 1.2rem; }

        /* ===== Settings Section ===== */
        .settings-section { margin-bottom: 24px; padding-bottom: 20px; border-bottom: 1px solid #f0f2f5; }
        .settings-section:last-child { border-bottom: none; margin-bottom: 0; padding-bottom: 0; }
        .settings-section .section-title { font-size: 1rem; font-weight: 700; color: #1a1a2e; margin-bottom: 12px; display: flex; align-items: center; gap: 10px; }
        .settings-section .section-title i { color: #d32f2f; }
        .checkbox-group { display: flex; align-items: center; gap: 10px; margin: 4px 0; }
        .checkbox-group input[type="checkbox"] { width: 1.1rem; height: 1.1rem; accent-color: #d32f2f; cursor: pointer; flex-shrink: 0; }
        .checkbox-group label { font-weight: 400; color: #444; cursor: pointer; font-size: 0.9rem; }
        .help-text { font-size: 0.8rem; color: #888; margin-top: 4px; }
        .status-summary { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 24px; font-size:0.9rem; }

        @media (max-width: 992px) {
            .hamburger { display: flex !important; }
            .sidebar { transform: translateX(-100%); }
            .sidebar.open { transform: translateX(0); }
            .main-content { margin-left: 0; padding: 20px; padding-top: 80px; }
            .topbar { padding: 14px 20px; flex-wrap: wrap; gap: 8px; }
            .topbar .page-title h2 { font-size: 1.2rem; }
            .table-responsive { margin: 0 -5px; padding: 0 5px; }
            table { font-size: 0.82rem; min-width: 1000px; }
            table th, table td { padding: 8px 12px; }
            .modal-box { padding: 24px 20px; margin: 10px; }
            .form-row { grid-template-columns: 1fr; }
            .perm-grid { grid-template-columns: 1fr 1fr; }
            .status-summary { grid-template-columns: 1fr; }
        }
        @media (max-width: 768px) {
            .hamburger { width: 44px; height: 44px; font-size: 1.5rem; top: 12px; left: 12px; }
            .hamburger.open { left: 296px; }
            .main-content { padding: 16px; padding-top: 72px; }
            .topbar { padding: 12px 16px; border-radius: var(--radius-sm); }
            .topbar .page-title h2 { font-size: 1rem; }
            .topbar .user-info .user-name { font-size: 0.8rem; }
            .topbar .user-info .avatar { width: 32px; height: 32px; font-size: 0.8rem; }
            .card { padding: 16px 14px; border-radius: var(--radius-sm); margin-bottom: 16px; }
            .card-header { padding-bottom: 10px; margin-bottom: 12px; }
            .card-header h3 { font-size: 0.9rem; }
            .breadcrumb { font-size: 0.75rem; }
            table { font-size: 0.75rem; min-width: 850px; }
            table th, table td { padding: 6px 8px; }
            .btn { padding: 6px 14px; font-size: 0.8rem; }
            .btn-sm { padding: 3px 8px; font-size: 0.7rem; }
            .modal-box { padding: 16px 14px; }
            .perm-grid { grid-template-columns: 1fr; }
            .status-summary { grid-template-columns: 1fr; }
        }
        @media (max-width: 480px) {
            .hamburger { width: 40px; height: 40px; font-size: 1.3rem; top: 10px; left: 10px; }
            .hamburger.open { left: 296px; }
            .main-content { padding: 12px; padding-top: 64px; }
            .topbar { padding: 10px 12px; border-radius: var(--radius-sm); margin-bottom: 12px; }
            .topbar .page-title h2 { font-size: 0.9rem; }
            .topbar .user-info .user-name { font-size: 0.7rem; max-width: 80px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .topbar .user-info .avatar { width: 28px; height: 28px; font-size: 0.7rem; }
            .card { padding: 12px 10px; border-radius: var(--radius-sm); margin-bottom: 12px; }
            .card-header { padding-bottom: 8px; margin-bottom: 10px; }
            .card-header h3 { font-size: 0.85rem; }
            table { font-size: 0.7rem; min-width: 700px; }
            table th, table td { padding: 4px 6px; }
            .btn { padding: 4px 12px; font-size: 0.75rem; }
            .modal-box { padding: 12px 10px; }
            .perm-grid { grid-template-columns: 1fr; }
            .status-summary { grid-template-columns: 1fr; }
        }
        .sidebar::-webkit-scrollbar { width: 4px; }
        .sidebar::-webkit-scrollbar-track { background: transparent; }
        .sidebar::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.2); border-radius: 10px; }
    </style>
<link rel="stylesheet" href="<?php echo BASE_PATH; ?>/assets/css/admin-lte.css?v=1">
</head>
<body>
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
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_event.php"><i class="fas fa-calendar-alt"></i> จัดการกิจกรรม <span class="badge-menu"><?php echo $totalEvents; ?></span></a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_document.php"><i class="fas fa-file-alt"></i> จัดการเอกสาร <span class="badge-menu"><?php echo $totalDocuments; ?></span></a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_link.php"><i class="fas fa-link"></i> จัดการลิงก์</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_ita.php"><i class="fas fa-clipboard-check"></i> จัดการระบบ ITA</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_intro.php" class="menu-red"><i class="fas fa-monument"></i> จัดการภาพหน้าแรก</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_heroslide.php" class="menu-red"><i class="fas fa-sliders-h"></i> จัดการ Hero Slideshow</a></li>
                
                <!-- ===== เมนูจัดการภาพ (โทนสีแดง) ===== -->
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_pic.php" class="menu-red"><i class="fas fa-images"></i> จัดการภาพ <span class="badge-red"><i class="fas fa-image" style="font-size:0.55rem;margin-right:3px;"></i> <?php echo $totalImages; ?></span></a></li>
                
                <li class="menu-label"><i class="fas fa-users"></i> ระบบ</li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_user.php" class="active"><i class="fas fa-users-cog"></i> จัดการผู้ใช้</a></li>
                <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_user_setup.php"><i class="fas fa-sliders-h"></i> ตั้งค่าระบบผู้ใช้</a></li>
                <li><a href="#"><i class="fas fa-chart-bar"></i> รายงาน</a></li>
            </ul>
            <div class="sidebar-footer">
                <a href="<?php echo BASE_PATH; ?>/logout.php"><i class="fas fa-sign-out-alt"></i> ออกจากระบบ</a>
            </div>
        </aside>

        <!-- ===== MAIN CONTENT ===== -->
        <main class="main-content">
            <div class="topbar">
                <div class="page-title"><button type="button" class="lte-push" id="ltePushBtn" aria-label="ยุบ/ขยายเมนู" title="ยุบ/ขยายเมนู"><i class="fas fa-bars"></i></button>
                    <i class="fas fa-users-cog"></i>
                    <h2>จัดการผู้ใช้</h2>
                </div>
                <div class="user-info">
                    <span class="user-name">สวัสดี, <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'Admin', ENT_QUOTES, 'UTF-8'); ?></span>
                    <div class="avatar" id="avatarBtn"><?php echo htmlspecialchars(mb_substr($_SESSION['user_name'] ?? 'A', 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
            </div>

            <div class="breadcrumb">
                <a href="<?php echo BASE_PATH; ?>/index.php"><i class="fas fa-home"></i> หน้าแรก</a>
                <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                <a href="<?php echo BASE_PATH; ?>/page/admin/main_admin.php">ผู้ดูแลระบบ</a>
                <span><i class="fas fa-chevron-right" style="font-size:0.6rem;"></i></span>
                <span>จัดการผู้ใช้</span>
            </div>

            <?php if ($message): ?>
                <div class="alert alert-<?php echo $message_type; ?>">
                    <i class="fas fa-<?php echo $message_type === 'success' ? 'check-circle' : 'exclamation-circle'; ?>"></i>
                    <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-error">
                    <i class="fas fa-exclamation-circle"></i>
                    <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <!-- ============================================================
            LIST - รายการผู้ใช้
            ============================================================ -->
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-users"></i> รายชื่อผู้ใช้ทั้งหมด (<?php echo count($users); ?> ราย)</h3>
                    <button class="btn btn-primary" id="btnAddUser">
                        <i class="fas fa-plus"></i> เพิ่มผู้ใช้
                    </button>
                </div>
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>ชื่อ</th>
                                <th>อีเมล</th>
                                <th>หน่วยงาน</th>
                                <th>บทบาท</th>
                                <th>สถานะ</th>
                                <th>สิทธิ์</th>
                                <th>วันที่สร้าง</th>
                                <th>จัดการ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($users)): ?>
                                <?php foreach ($users as $user): ?>
                                    <tr>
                                        <td><?php echo $user['id']; ?></td>
                                        <td><?php echo htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td><?php echo htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td><?php echo htmlspecialchars($user['hospcode'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td>
                                            <span class="status-badge <?php 
                                                echo $user['status_user'] === 'admin' ? 'status-role-admin' : 
                                                    ($user['status_user'] === 'staff' ? 'status-role-staff' : 'status-role-user'); 
                                            ?>">
                                                <?php 
                                                    echo $user['status_user'] === 'admin' ? 'ผู้ดูแลระบบ' : 
                                                        ($user['status_user'] === 'staff' ? 'เจ้าหน้าที่' : 'ผู้ใช้งานทั่วไป'); 
                                                ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="status-badge <?php echo ($user['is_active'] == 1 && $user['status_active'] == 1) ? 'status-active' : 'status-inactive'; ?>">
                                                <?php echo ($user['is_active'] == 1 && $user['status_active'] == 1) ? 'เปิดใช้งาน' : 'ปิดใช้งาน'; ?>
                                            </span>
                                            <?php if (!empty($user['locked_until']) && strtotime($user['locked_until']) > time()): ?>
                                                <span class="status-badge" style="background:#fff3e0;color:#e65100;">🔒 ถูกล็อก</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php 
                                                $perm_labels = [
                                                    'm_web' => 'web',
                                                    'm_doc' => 'doc',
                                                    'm_eoc' => 'eoc',
                                                    'm_eve' => 'eve',
                                                    'm_rep' => 'rep',
                                                    'm_set' => 'set',
                                                    'm_par' => 'par',
                                                    'm_tcis' => 'tcis'
                                                ];
                                                $has_perm = false;
                                                foreach ($perm_labels as $key => $label):
                                                    if ($user[$key] == 1):
                                                        $has_perm = true;
                                            ?>
                                                <span class="perm-badge"><?php echo $label; ?></span>
                                            <?php endif; endforeach; ?>
                                            <?php if (!$has_perm): ?>
                                                <span class="perm-badge disabled">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo date('d/m/Y', strtotime($user['create_at'])); ?></td>
                                        <td>
                                            <a href="<?php echo BASE_PATH; ?>/page/admin/admin_user.php?edit=<?php echo $user['id']; ?>" class="btn btn-primary btn-sm" data-edit="<?php echo $user['id']; ?>">
                                                <i class="fas fa-edit"></i>
                                            </a>
                                            <?php if ($user['is_active'] == 1 && $user['status_active'] == 1): ?>
                                                <form method="POST" style="display:inline;" onsubmit="return confirm('คุณต้องการปิดการใช้งานผู้ใช้นี้ใช่หรือไม่?')">
                                                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="user_id" value="<?php echo $user['id']; ?>">
                                                    <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-ban"></i></button>
                                                </form>
                                            <?php else: ?>
                                                <form method="POST" style="display:inline;" onsubmit="return confirm('คุณต้องการเปิดการใช้งานผู้ใช้นี้ใช่หรือไม่?')">
                                                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                                    <input type="hidden" name="action" value="activate">
                                                    <input type="hidden" name="user_id" value="<?php echo $user['id']; ?>">
                                                    <button type="submit" class="btn btn-success btn-sm"><i class="fas fa-check-circle"></i></button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="9" style="text-align:center;padding:30px;color:#999;">ยังไม่มีผู้ใช้ในระบบ</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ============================================================
            SETTINGS - ตั้งค่าระบบผู้ใช้
            ============================================================ -->
            <div class="card" id="settings">
                <div class="card-header">
                    <h3><i class="fas fa-cog"></i> ตั้งค่าระบบผู้ใช้</h3>
                    <span style="color:#999;font-size:0.85rem;">กำหนดค่าต่างๆ ที่เกี่ยวข้องกับระบบผู้ใช้</span>
                </div>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                    <input type="hidden" name="action" value="save_settings">

                    <!-- ===== ส่วนที่ 1: นโยบายรหัสผ่าน ===== -->
                    <div class="settings-section">
                        <div class="section-title"><i class="fas fa-lock"></i> นโยบายรหัสผ่าน</div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>ความยาวขั้นต่ำของรหัสผ่าน <span class="required">*</span></label>
                                <input type="number" name="password_min_length" value="<?php echo $settings['password_min_length']; ?>" min="6" max="20" required>
                                <div class="help-text">กำหนดจำนวนตัวอักษรขั้นต่ำของรหัสผ่าน (6-20)</div>
                            </div>
                            <div class="form-group">
                                <label>&nbsp;</label>
                                <div style="display:flex; flex-direction:column; gap:6px; padding-top:4px;">
                                    <div class="checkbox-group">
                                        <input type="checkbox" name="password_require_uppercase" id="require_uppercase" <?php echo $settings['password_require_uppercase'] ? 'checked' : ''; ?>>
                                        <label for="require_uppercase">ต้องมีตัวพิมพ์ใหญ่ (A-Z) อย่างน้อย 1 ตัว</label>
                                    </div>
                                    <div class="checkbox-group">
                                        <input type="checkbox" name="password_require_lowercase" id="require_lowercase" <?php echo $settings['password_require_lowercase'] ? 'checked' : ''; ?>>
                                        <label for="require_lowercase">ต้องมีตัวพิมพ์เล็ก (a-z) อย่างน้อย 1 ตัว</label>
                                    </div>
                                    <div class="checkbox-group">
                                        <input type="checkbox" name="password_require_number" id="require_number" <?php echo $settings['password_require_number'] ? 'checked' : ''; ?>>
                                        <label for="require_number">ต้องมีตัวเลข (0-9) อย่างน้อย 1 ตัว</label>
                                    </div>
                                    <div class="checkbox-group">
                                        <input type="checkbox" name="password_require_special" id="require_special" <?php echo $settings['password_require_special'] ? 'checked' : ''; ?>>
                                        <label for="require_special">ต้องมีอักขระพิเศษ (เช่น !@#$%^&*) อย่างน้อย 1 ตัว</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ===== ส่วนที่ 2: การล็อกอิน ===== -->
                    <div class="settings-section">
                        <div class="section-title"><i class="fas fa-sign-in-alt"></i> การล็อกอิน</div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>จำนวนครั้งที่ล็อกอินผิดพลาดสูงสุด <span class="required">*</span></label>
                                <input type="number" name="login_max_attempts" value="<?php echo $settings['login_max_attempts']; ?>" min="3" max="20" required>
                                <div class="help-text">เมื่อล็อกอินผิดเกินจำนวนนี้จะถูกล็อกบัญชีชั่วคราว (3-20)</div>
                            </div>
                            <div class="form-group">
                                <label>เวลาล็อกบัญชี (นาที) <span class="required">*</span></label>
                                <input type="number" name="login_lockout_minutes" value="<?php echo $settings['login_lockout_minutes']; ?>" min="5" max="120" required>
                                <div class="help-text">จำนวนนาทีที่ระบบจะล็อกบัญชีเมื่อล็อกอินผิดเกินกำหนด (5-120)</div>
                            </div>
                        </div>
                    </div>

                    <!-- ===== ส่วนที่ 3: ค่าเริ่มต้นสำหรับผู้ใช้ใหม่ ===== -->
                    <div class="settings-section">
                        <div class="section-title"><i class="fas fa-user-plus"></i> ค่าเริ่มต้นสำหรับผู้ใช้ใหม่</div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>บทบาทเริ่มต้น <span class="required">*</span></label>
                                <select name="default_status_user" required>
                                    <option value="user" <?php echo $settings['default_status_user'] === 'user' ? 'selected' : ''; ?>>ผู้ใช้งานทั่วไป (user)</option>
                                    <option value="staff" <?php echo $settings['default_status_user'] === 'staff' ? 'selected' : ''; ?>>เจ้าหน้าที่ (staff)</option>
                                    <option value="admin" <?php echo $settings['default_status_user'] === 'admin' ? 'selected' : ''; ?>>ผู้ดูแลระบบ (admin)</option>
                                </select>
                                <div class="help-text">บทบาทเริ่มต้นเมื่อสร้างผู้ใช้ใหม่</div>
                            </div>
                            <div class="form-group">
                                <label>สิทธิ์เริ่มต้น</label>
                                <div class="perm-grid">
                                    <div class="perm-checkbox">
                                        <input type="checkbox" name="default_m_web" id="default_m_web" <?php echo $settings['default_m_web'] ? 'checked' : ''; ?>>
                                        <label for="default_m_web">m_web</label>
                                    </div>
                                    <div class="perm-checkbox">
                                        <input type="checkbox" name="default_m_doc" id="default_m_doc" <?php echo $settings['default_m_doc'] ? 'checked' : ''; ?>>
                                        <label for="default_m_doc">m_doc</label>
                                    </div>
                                    <div class="perm-checkbox">
                                        <input type="checkbox" name="default_m_eoc" id="default_m_eoc" <?php echo $settings['default_m_eoc'] ? 'checked' : ''; ?>>
                                        <label for="default_m_eoc">m_eoc</label>
                                    </div>
                                    <div class="perm-checkbox">
                                        <input type="checkbox" name="default_m_eve" id="default_m_eve" <?php echo $settings['default_m_eve'] ? 'checked' : ''; ?>>
                                        <label for="default_m_eve">m_eve</label>
                                    </div>
                                    <div class="perm-checkbox">
                                        <input type="checkbox" name="default_m_rep" id="default_m_rep" <?php echo $settings['default_m_rep'] ? 'checked' : ''; ?>>
                                        <label for="default_m_rep">m_rep</label>
                                    </div>
                                    <div class="perm-checkbox">
                                        <input type="checkbox" name="default_m_set" id="default_m_set" <?php echo $settings['default_m_set'] ? 'checked' : ''; ?>>
                                        <label for="default_m_set">m_set</label>
                                    </div>
                                    <div class="perm-checkbox">
                                        <input type="checkbox" name="default_m_par" id="default_m_par" <?php echo $settings['default_m_par'] ? 'checked' : ''; ?>>
                                        <label for="default_m_par">m_par</label>
                                    </div>
                                    <div class="perm-checkbox">
                                        <input type="checkbox" name="default_m_tcis" id="default_m_tcis" <?php echo $settings['default_m_tcis'] ? 'checked' : ''; ?>>
                                        <label for="default_m_tcis">m_tcis</label>
                                    </div>
                                </div>
                                <div class="help-text">สิทธิ์ที่จะถูกตั้งค่าเริ่มต้นเมื่อสร้างผู้ใช้ใหม่</div>
                            </div>
                        </div>
                    </div>

                    <!-- ===== ส่วนที่ 4: การลงทะเบียน ===== -->
                    <div class="settings-section" style="border-bottom: none; padding-bottom: 0; margin-bottom: 0;">
                        <div class="section-title"><i class="fas fa-registered"></i> การลงทะเบียน</div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>&nbsp;</label>
                                <div style="display:flex; flex-direction:column; gap:8px; padding-top:4px;">
                                    <div class="checkbox-group">
                                        <input type="checkbox" name="enable_registration" id="enable_registration" <?php echo $settings['enable_registration'] ? 'checked' : ''; ?>>
                                        <label for="enable_registration">เปิดให้ลงทะเบียนผู้ใช้ใหม่</label>
                                    </div>
                                    <div class="checkbox-group">
                                        <input type="checkbox" name="require_approval" id="require_approval" <?php echo $settings['require_approval'] ? 'checked' : ''; ?>>
                                        <label for="require_approval">ต้องอนุมัติโดยผู้ดูแลระบบก่อนใช้งาน</label>
                                    </div>
                                </div>
                                <div class="help-text">ควบคุมการลงทะเบียนผู้ใช้ใหม่ผ่านหน้า register.php</div>
                            </div>
                        </div>
                    </div>

                    <div class="form-actions" style="margin-top: 24px; padding-top: 20px; border-top: 1px solid #f0f2f5;">
                        <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> บันทึกการตั้งค่า</button>
                        <button type="reset" class="btn btn-secondary"><i class="fas fa-undo"></i> รีเซ็ต</button>
                    </div>
                </form>
            </div>

            <!-- ============================================================
            STATUS SUMMARY
            ============================================================ -->
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-info-circle"></i> สถานะการตั้งค่าปัจจุบัน</h3>
                </div>
                <div class="status-summary">
                    <div style="padding:6px 0; border-bottom:1px solid #f5f6f8; display:flex; justify-content:space-between;">
                        <strong>ความยาวรหัสผ่านขั้นต่ำ</strong>
                        <span><?php echo $settings['password_min_length']; ?> ตัวอักษร</span>
                    </div>
                    <div style="padding:6px 0; border-bottom:1px solid #f5f6f8; display:flex; justify-content:space-between;">
                        <strong>ตัวพิมพ์ใหญ่</strong>
                        <span><?php echo $settings['password_require_uppercase'] ? '✅ ต้องมี' : '❌ ไม่ต้องมี'; ?></span>
                    </div>
                    <div style="padding:6px 0; border-bottom:1px solid #f5f6f8; display:flex; justify-content:space-between;">
                        <strong>ตัวพิมพ์เล็ก</strong>
                        <span><?php echo $settings['password_require_lowercase'] ? '✅ ต้องมี' : '❌ ไม่ต้องมี'; ?></span>
                    </div>
                    <div style="padding:6px 0; border-bottom:1px solid #f5f6f8; display:flex; justify-content:space-between;">
                        <strong>ตัวเลข</strong>
                        <span><?php echo $settings['password_require_number'] ? '✅ ต้องมี' : '❌ ไม่ต้องมี'; ?></span>
                    </div>
                    <div style="padding:6px 0; border-bottom:1px solid #f5f6f8; display:flex; justify-content:space-between;">
                        <strong>อักขระพิเศษ</strong>
                        <span><?php echo $settings['password_require_special'] ? '✅ ต้องมี' : '❌ ไม่ต้องมี'; ?></span>
                    </div>
                    <div style="padding:6px 0; border-bottom:1px solid #f5f6f8; display:flex; justify-content:space-between;">
                        <strong>จำนวนครั้งผิดพลาดสูงสุด</strong>
                        <span><?php echo $settings['login_max_attempts']; ?> ครั้ง</span>
                    </div>
                    <div style="padding:6px 0; border-bottom:1px solid #f5f6f8; display:flex; justify-content:space-between;">
                        <strong>เวลาล็อกบัญชี</strong>
                        <span><?php echo $settings['login_lockout_minutes']; ?> นาที</span>
                    </div>
                    <div style="padding:6px 0; border-bottom:1px solid #f5f6f8; display:flex; justify-content:space-between;">
                        <strong>บทบาทเริ่มต้น</strong>
                        <span><?php echo $settings['default_status_user'] === 'admin' ? 'ผู้ดูแลระบบ' : ($settings['default_status_user'] === 'staff' ? 'เจ้าหน้าที่' : 'ผู้ใช้งานทั่วไป'); ?></span>
                    </div>
                    <div style="padding:6px 0; border-bottom:1px solid #f5f6f8; display:flex; justify-content:space-between;">
                        <strong>เปิดลงทะเบียน</strong>
                        <span><?php echo $settings['enable_registration'] ? '✅ เปิด' : '❌ ปิด'; ?></span>
                    </div>
                    <div style="padding:6px 0; border-bottom:1px solid #f5f6f8; display:flex; justify-content:space-between;">
                        <strong>ต้องอนุมัติ</strong>
                        <span><?php echo $settings['require_approval'] ? '✅ ต้องอนุมัติ' : '❌ ไม่ต้องอนุมัติ'; ?></span>
                    </div>
                    <div style="padding:6px 0; border-bottom:1px solid #f5f6f8; display:flex; justify-content:space-between;">
                        <strong>สิทธิ์เริ่มต้น (m_web)</strong>
                        <span><?php echo $settings['default_m_web'] ? '✅ เปิด' : '❌ ปิด'; ?></span>
                    </div>
                    <div style="padding:6px 0; border-bottom:1px solid #f5f6f8; display:flex; justify-content:space-between;">
                        <strong>ตาราง settings</strong>
                        <span style="color: #2e7d32;">✅ พร้อมใช้งาน</span>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <!-- ============================================================
    MODAL: เพิ่มผู้ใช้
    ============================================================ -->
    <div class="modal-overlay" id="addUserModal">
        <div class="modal-box">
            <div class="modal-header">
                <h3><i class="fas fa-user-plus"></i> เพิ่มผู้ใช้ใหม่</h3>
                <button class="modal-close" id="closeAddModal">&times;</button>
            </div>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <input type="hidden" name="action" value="add">

                <div class="form-row">
                    <div class="form-group">
                        <label>ชื่อ-นามสกุล <span style="color:#c62828;">*</span></label>
                        <input type="text" name="name" placeholder="ชื่อ-นามสกุล" required>
                    </div>
                    <div class="form-group">
                        <label>อีเมล <span style="color:#c62828;">*</span></label>
                        <input type="email" name="email" placeholder="name@hospital.or.th" required>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>รหัสผ่าน <span style="color:#c62828;">*</span></label>
                        <input type="password" name="password" placeholder="อย่างน้อย 12 ตัวอักษร" required>
                    </div>
                    <div class="form-group">
                        <label>ยืนยันรหัสผ่าน <span style="color:#c62828;">*</span></label>
                        <input type="password" name="password_confirm" placeholder="ยืนยันรหัสผ่าน" required>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>บทบาท <span style="color:#c62828;">*</span></label>
                        <select name="status_user" required>
                            <option value="user">ผู้ใช้งานทั่วไป (user)</option>
                            <option value="staff">เจ้าหน้าที่ (staff)</option>
                            <option value="admin">ผู้ดูแลระบบ (admin)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>รหัสหน่วยงาน</label>
                        <input type="text" name="hospcode" placeholder="รหัสหน่วยงาน (ถ้ามี)">
                    </div>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-shield-alt"></i> สิทธิ์การใช้งานระบบต่างๆ</label>
                    <div class="perm-grid">
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_web" id="add_m_web" value="1" checked>
                            <label for="add_m_web">m_web</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_doc" id="add_m_doc" value="1">
                            <label for="add_m_doc">m_doc</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_eoc" id="add_m_eoc" value="1">
                            <label for="add_m_eoc">m_eoc</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_eve" id="add_m_eve" value="1">
                            <label for="add_m_eve">m_eve</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_rep" id="add_m_rep" value="1">
                            <label for="add_m_rep">m_rep</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_set" id="add_m_set" value="1">
                            <label for="add_m_set">m_set</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_par" id="add_m_par" value="1">
                            <label for="add_m_par">m_par</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_tcis" id="add_m_tcis" value="1">
                            <label for="add_m_tcis">m_tcis</label>
                        </div>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> บันทึก</button>
                    <button type="button" class="btn btn-secondary" id="closeAddModalBtn">ยกเลิก</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ============================================================
    MODAL: แก้ไขผู้ใช้
    ============================================================ -->
    <?php if ($edit_user): ?>
    <div class="modal-overlay show" id="editUserModal">
        <div class="modal-box">
            <div class="modal-header">
                <h3><i class="fas fa-user-edit"></i> แก้ไขผู้ใช้ (ID: <?php echo $edit_user['id']; ?>)</h3>
                <a href="<?php echo BASE_PATH; ?>/page/admin/admin_user.php" class="modal-close">&times;</a>
            </div>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="user_id" value="<?php echo $edit_user['id']; ?>">

                <div class="form-row">
                    <div class="form-group">
                        <label>ชื่อ-นามสกุล <span style="color:#c62828;">*</span></label>
                        <input type="text" name="name" value="<?php echo htmlspecialchars($edit_user['name'], ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div class="form-group">
                        <label>อีเมล <span style="color:#c62828;">*</span></label>
                        <input type="email" name="email" value="<?php echo htmlspecialchars($edit_user['email'], ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>รหัสผ่านใหม่ (เว้นว่างไว้หากไม่เปลี่ยน)</label>
                        <input type="password" name="password" placeholder="อย่างน้อย 12 ตัวอักษร">
                        <small style="color:#999;font-size:0.75rem;">ต้องมีตัวพิมพ์ใหญ่ ตัวพิมพ์เล็ก และตัวเลข อย่างน้อย 1 ตัว</small>
                    </div>
                    <div class="form-group">
                        <label>บทบาท <span style="color:#c62828;">*</span></label>
                        <select name="status_user" required>
                            <option value="user" <?php echo $edit_user['status_user'] === 'user' ? 'selected' : ''; ?>>ผู้ใช้งานทั่วไป (user)</option>
                            <option value="staff" <?php echo $edit_user['status_user'] === 'staff' ? 'selected' : ''; ?>>เจ้าหน้าที่ (staff)</option>
                            <option value="admin" <?php echo $edit_user['status_user'] === 'admin' ? 'selected' : ''; ?>>ผู้ดูแลระบบ (admin)</option>
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>รหัสหน่วยงาน</label>
                        <input type="text" name="hospcode" value="<?php echo htmlspecialchars($edit_user['hospcode'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label>สถานะบัญชี</label>
                        <div style="display:flex; gap:16px; padding-top:8px;">
                            <label style="font-weight:400; display:flex; align-items:center; gap:6px;">
                                <input type="checkbox" name="is_active" value="1" <?php echo $edit_user['is_active'] == 1 ? 'checked' : ''; ?>>
                                เปิดใช้งาน (is_active)
                            </label>
                            <label style="font-weight:400; display:flex; align-items:center; gap:6px;">
                                <input type="checkbox" name="status_active" value="1" <?php echo $edit_user['status_active'] == 1 ? 'checked' : ''; ?>>
                                สถานะใช้งาน (status_active)
                            </label>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-shield-alt"></i> สิทธิ์การใช้งานระบบต่างๆ</label>
                    <div class="perm-grid">
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_web" id="edit_m_web" value="1" <?php echo $edit_user['m_web'] == 1 ? 'checked' : ''; ?>>
                            <label for="edit_m_web">m_web</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_doc" id="edit_m_doc" value="1" <?php echo $edit_user['m_doc'] == 1 ? 'checked' : ''; ?>>
                            <label for="edit_m_doc">m_doc</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_eoc" id="edit_m_eoc" value="1" <?php echo $edit_user['m_eoc'] == 1 ? 'checked' : ''; ?>>
                            <label for="edit_m_eoc">m_eoc</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_eve" id="edit_m_eve" value="1" <?php echo $edit_user['m_eve'] == 1 ? 'checked' : ''; ?>>
                            <label for="edit_m_eve">m_eve</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_rep" id="edit_m_rep" value="1" <?php echo $edit_user['m_rep'] == 1 ? 'checked' : ''; ?>>
                            <label for="edit_m_rep">m_rep</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_set" id="edit_m_set" value="1" <?php echo $edit_user['m_set'] == 1 ? 'checked' : ''; ?>>
                            <label for="edit_m_set">m_set</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_par" id="edit_m_par" value="1" <?php echo $edit_user['m_par'] == 1 ? 'checked' : ''; ?>>
                            <label for="edit_m_par">m_par</label>
                        </div>
                        <div class="perm-checkbox">
                            <input type="checkbox" name="m_tcis" id="edit_m_tcis" value="1" <?php echo $edit_user['m_tcis'] == 1 ? 'checked' : ''; ?>>
                            <label for="edit_m_tcis">m_tcis</label>
                        </div>
                    </div>
                </div>

                <?php if (!empty($edit_user['locked_until']) && strtotime($edit_user['locked_until']) > time()): ?>
                    <div class="alert" style="background:#fff3e0;color:#e65100;border-left-color:#e65100;margin-bottom:16px;">
                        <i class="fas fa-lock"></i> บัญชีนี้ถูกล็อกจนถึง <?php echo date('d/m/Y H:i:s', strtotime($edit_user['locked_until'])); ?>
                    </div>
                <?php endif; ?>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> อัปเดต</button>
                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_user.php" class="btn btn-secondary">ยกเลิก</a>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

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

            // ============================================================
            // ADD USER MODAL
            // ============================================================
            const addModal = document.getElementById('addUserModal');
            const btnAdd = document.getElementById('btnAddUser');
            const closeAdd = document.getElementById('closeAddModal');
            const closeAddBtn = document.getElementById('closeAddModalBtn');

            if (btnAdd) {
                btnAdd.addEventListener('click', function() {
                    addModal.classList.add('show');
                });
            }
            if (closeAdd) {
                closeAdd.addEventListener('click', function() {
                    addModal.classList.remove('show');
                });
            }
            if (closeAddBtn) {
                closeAddBtn.addEventListener('click', function() {
                    addModal.classList.remove('show');
                });
            }
            addModal.addEventListener('click', function(e) {
                if (e.target === addModal) {
                    addModal.classList.remove('show');
                }
            });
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