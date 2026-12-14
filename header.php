<?php
/**
 * =============================================
 * ไฟล์ส่วนหัวของเว็บไซต์
 * สำนักงานสาธารณสุขอำเภอเทพา
 * =============================================
 * ใช้ require หรือ include จากไฟล์หลัก (main.php)
 * ต้องมีตัวแปรต่อไปนี้ในขอบเขตการทำงาน:
 *   $pdo, $logged_in, $user_name, $user_email,
 *   $user_role, $user_hosp, $search_query
 * และฟังก์ชัน buildMenuHTML()
 * =============================================
 */
?>
    <!-- ===== HEADER ===== -->
    <header>
        <div class="container header-flex">
            <div class="logo">
                <img src="<?php echo BASE_URL; ?>/img/logo.jpg" alt="สำนักงานสาธารณสุขอำเภอเทพา" class="logo-image">
                <div>
                    <h1>สำนักงานสาธารณสุขอำเภอเทพา</h1>
                    <span>Thepha District Public Health Office</span>
                </div>
            </div>
            <button class="hamburger" id="menuToggle" aria-label="เมนู">
                <i class="fas fa-bars"></i>
            </button>
            <nav>
                <ul id="navMenu">
                    <?php echo buildMenuHTML($pdo, 0, 'main'); ?>
                    <li class="dropdown-trigger">
                        <?php if ($logged_in): ?>
                        <a href="#" class="dropdown-toggle nav-cta user-cta logged-in">
                            <span class="user-cta-inner">
                                <span class="avatar-sm"><?php echo htmlspecialchars(mb_substr($user_name,0,1,'UTF-8'), ENT_QUOTES, 'UTF-8'); ?></span>
                                <span class="user-text"><?php echo htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8'); ?></span>
                                <span class="session-timer" id="sessionTimer">14:00</span>
                            </span>
                            <i class="fas fa-chevron-down"></i>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-right user-dropdown">
                            <li class="dropdown-user-card">
                                <div class="user-card-left">
                                    <div class="avatar-lg"><?php echo htmlspecialchars(mb_substr($user_name,0,1,'UTF-8'), ENT_QUOTES, 'UTF-8'); ?></div>
                                </div>
                                <div class="user-card-right">
                                    <div class="name"><?php echo htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="email"><?php echo htmlspecialchars($user_email, ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="meta"><?php echo $user_role ? 'บทบาท: '.htmlspecialchars($user_role, ENT_QUOTES, 'UTF-8') : ''; ?> <?php echo $user_hosp ? ' | หน่วยงาน: '.htmlspecialchars($user_hosp, ENT_QUOTES, 'UTF-8') : ''; ?></div>
                                </div>
                            </li>
                            <li class="divider"></li>
                            <li><a href="profile.php"><i class="fas fa-user-circle"></i> ดูโปรไฟล์</a></li>
                            <li>
                                <a href="<?php echo BASE_PATH; ?>/page/admin/main_admin.php" 
                                onclick="if('<?php echo $user_role; ?>' !== 'admin') { event.preventDefault(); window.showSwal({icon: 'warning', title: 'เข้าถึงไม่สำเร็จ', text: 'สำหรับ admin เท่านั่น', confirmButtonColor: '#1a7a5a', confirmButtonText: 'ตกลง'}); }">
                                    <i class="fas fa-cog"></i> ตั้งค่าระบบ
                                </a>
                            </li>
                            <li><a href="<?php echo BASE_PATH; ?>/page/admin/admin_news.php"><i class="fas fa-newspaper"></i> จัดการข่าว</a></li>
                            <li class="divider"></li>
                            <li><a href="<?php echo BASE_PATH; ?>/logout.php" class="logout-link"><i class="fas fa-sign-out-alt"></i> ออกจากระบบ</a></li>
                        </ul>
                        <?php else: ?>
                        <a href="login.php" class="nav-cta">
                            <i class="fas fa-sign-in-alt"></i> ลงชื่อเข้าใช้งาน
                        </a>
                        <a href="login.php?citizen=1" class="nav-cta" style="background:#fff; color:#1a7a5a; border:1px solid #1a7a5a; margin-left:.5rem;">
                            <i class="fas fa-user"></i> สำหรับประชาชน
                        </a>
                        <?php endif; ?>
                    </li>
                    <li style="display: flex; align-items: center; list-style: none;">
                        <form class="search-form" action="<?php echo BASE_PATH; ?>/" method="GET" role="search">
                            <input type="text" name="q" placeholder="ค้นหาข่าว..." value="<?php echo htmlspecialchars($search_query, ENT_QUOTES, 'UTF-8'); ?>" aria-label="ค้นหา">
                            <button type="submit"><i class="fas fa-search"></i></button>
                        </form>
                    </li>
                </ul>
            </nav>
        </div>
    </header>
