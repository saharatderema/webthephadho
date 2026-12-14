<?php
// page/ita/ita_admin.php
session_start();

require_once __DIR__ . '/../../config/db.php';
$pdo = getDBConnection();

$year = isset($_GET['year']) ? (int)$_GET['year'] : 2569;

// ตรวจสอบการ login และสิทธิ์ Admin เท่านั้น
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php?return=' . urlencode('page/ita/ita_admin.php?year=' . $year));
    exit;
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? '';

// เฉพาะ Admin เท่านั้นที่เข้าได้
if ($user_role !== 'admin') {
    $_SESSION['message'] = 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้';
    $_SESSION['message_type'] = 'danger';
    header('Location: ita_main.php');
    exit;
}

// ดึงข้อมูลปีงบประมาณ
$stmt = $pdo->prepare("SELECT * FROM web_ita_fiscal_years WHERE year_code = ?");
$stmt->execute([$year]);
$fiscal_year = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$fiscal_year) {
    die("ไม่พบข้อมูลปีงบประมาณที่เลือก");
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <base href="/page/ita/">
    <title>จัดการระบบ ITA - Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        body { background: #f0f2f5; font-family: 'Sarabun', sans-serif; }
        .navbar-brand { font-weight: 700; font-size: 1.4rem; }
        .navbar-brand i { color: #ffc107; }
        .page-header {
            background: linear-gradient(135deg, #1a237e, #0d47a1);
            color: white;
            padding: 30px 0;
            border-radius: 0 0 30px 30px;
            margin-bottom: 30px;
        }
        .page-header h1 { font-size: 2rem; font-weight: 700; }
        .admin-card {
            background: white;
            border-radius: 16px;
            padding: 25px;
            margin-bottom: 20px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.08);
            border-left: 5px solid #1a237e;
        }
        .admin-card .card-icon {
            font-size: 2.5rem;
            color: #1a237e;
        }
        .btn-action {
            border-radius: 10px;
            padding: 10px 20px;
            font-weight: 600;
        }
    </style>
</head>
<body>

<!-- Navbar -->
<nav class="navbar navbar-expand-lg navbar-dark bg-dark">
    <div class="container">
        <a class="navbar-brand" href="ita_main.php">
            <i class="bi bi-shield-check"></i> ITA System
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="navbarNav">
            <ul class="navbar-nav ms-auto">
                <li class="nav-item">
                    <a class="nav-link" href="ita_main.php"><i class="bi bi-house"></i> หน้าแรก</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="ita_detail.php?year=<?= $year ?>">
                        <i class="bi bi-list-check"></i> ปี <?= $year ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link active text-warning" href="#">
                        <i class="bi bi-gear"></i> จัดการ
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="../../logout.php">
                        <i class="bi bi-box-arrow-right"></i> ออกจากระบบ
                    </a>
                </li>
            </ul>
        </div>
    </div>
</nav>

<!-- Header -->
<div class="page-header">
    <div class="container">
        <div class="row align-items-center">
            <div class="col-md-8">
                <h1><i class="bi bi-gear"></i> จัดการระบบ ITA</h1>
                <div class="subtitle">เฉพาะผู้ดูแลระบบ (Admin) เท่านั้น</div>
            </div>
            <div class="col-md-4 text-end">
                <span class="badge bg-light text-dark p-2">
                    <i class="bi bi-person-circle"></i> <?= $_SESSION['full_name'] ?? 'Admin' ?>
                    <span class="badge bg-danger ms-1"><?= $user_role ?></span>
                </span>
            </div>
        </div>
    </div>
</div>

<!-- Admin Menu -->
<div class="container">
    <div class="row">
        <div class="col-md-4">
            <div class="admin-card">
                <div class="d-flex align-items-center">
                    <div class="card-icon me-3">
                        <i class="bi bi-calendar"></i>
                    </div>
                    <div>
                        <h5>จัดการปีงบประมาณ</h5>
                        <p class="text-muted small">เพิ่ม/แก้ไข/ปิดปีงบประมาณ</p>
                        <a href="#" class="btn btn-primary btn-action btn-sm">
                            <i class="bi bi-arrow-right"></i> จัดการ
                        </a>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-4">
            <div class="admin-card">
                <div class="d-flex align-items-center">
                    <div class="card-icon me-3">
                        <i class="bi bi-person-badge"></i>
                    </div>
                    <div>
                        <h5>จัดการผู้ใช้</h5>
                        <p class="text-muted small">เพิ่ม/แก้ไข/ลบผู้ใช้</p>
                        <a href="#" class="btn btn-primary btn-action btn-sm">
                            <i class="bi bi-arrow-right"></i> จัดการ
                        </a>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-4">
            <div class="admin-card">
                <div class="d-flex align-items-center">
                    <div class="card-icon me-3">
                        <i class="bi bi-file-text"></i>
                    </div>
                    <div>
                        <h5>จัดการโครงสร้าง</h5>
                        <p class="text-muted small">เพิ่ม/แก้ไขหัวข้อตัวชี้วัด</p>
                        <a href="#" class="btn btn-primary btn-action btn-sm">
                            <i class="bi bi-arrow-right"></i> จัดการ
                        </a>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-4">
            <div class="admin-card">
                <div class="d-flex align-items-center">
                    <div class="card-icon me-3">
                        <i class="bi bi-clock-history"></i>
                    </div>
                    <div>
                        <h5>ประวัติการอัปเดต</h5>
                        <p class="text-muted small">ดูประวัติการแก้ไขทั้งหมด</p>
                        <a href="#" class="btn btn-primary btn-action btn-sm">
                            <i class="bi bi-arrow-right"></i> ดูประวัติ
                        </a>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-4">
            <div class="admin-card">
                <div class="d-flex align-items-center">
                    <div class="card-icon me-3">
                        <i class="bi bi-download"></i>
                    </div>
                    <div>
                        <h5>ส่งออกข้อมูล</h5>
                        <p class="text-muted small">Export เป็น Excel/PDF</p>
                        <a href="#" class="btn btn-primary btn-action btn-sm">
                            <i class="bi bi-arrow-right"></i> ส่งออก
                        </a>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-4">
            <div class="admin-card">
                <div class="d-flex align-items-center">
                    <div class="card-icon me-3">
                        <i class="bi bi-gear"></i>
                    </div>
                    <div>
                        <h5>ตั้งค่าระบบ</h5>
                        <p class="text-muted small">ตั้งค่าทั่วไปของระบบ</p>
                        <a href="#" class="btn btn-primary btn-action btn-sm">
                            <i class="bi bi-arrow-right"></i> ตั้งค่า
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- สถิติระบบ -->
    <div class="row mt-4">
        <div class="col-12">
            <div class="admin-card" style="border-left-color: #ffc107;">
                <h5><i class="bi bi-bar-chart"></i> สถิติระบบ</h5>
                <div class="row">
                    <?php
                    // ดึงสถิติ
                    $total_users = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
                    $total_structures = $pdo->query("SELECT COUNT(*) FROM web_ita_structure WHERE is_active = 1")->fetchColumn();
                    $total_links = $pdo->query("SELECT COUNT(*) FROM web_ita_links")->fetchColumn();
                    $total_years = $pdo->query("SELECT COUNT(*) FROM web_ita_fiscal_years")->fetchColumn();
                    ?>
                    <div class="col-md-3 col-6 text-center">
                        <h3 class="text-primary"><?= $total_users ?></h3>
                        <small class="text-muted">ผู้ใช้ทั้งหมด</small>
                    </div>
                    <div class="col-md-3 col-6 text-center">
                        <h3 class="text-success"><?= $total_structures ?></h3>
                        <small class="text-muted">ตัวชี้วัดทั้งหมด</small>
                    </div>
                    <div class="col-md-3 col-6 text-center">
                        <h3 class="text-warning"><?= $total_links ?></h3>
                        <small class="text-muted">ลิงก์ทั้งหมด</small>
                    </div>
                    <div class="col-md-3 col-6 text-center">
                        <h3 class="text-info"><?= $total_years ?></h3>
                        <small class="text-muted">ปีงบประมาณ</small>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Footer -->
<div class="footer text-center py-3 text-muted" style="border-top: 1px solid #e0e0e0; margin-top: 30px;">
    <div class="container">
        <small>© <?= date('Y') + 543 ?> ระบบประเมินคุณธรรมและความโปร่งใส (ITA) | Admin Panel</small>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>