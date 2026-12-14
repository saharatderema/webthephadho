<?php
session_start();

// โหลด Config และ Database
require_once '../../config/config.php';
require_once '../../config/db.php';

$pdo = getDBConnection();

// ============================================================
// ตรวจสอบสิทธิ์การเข้าถึง (can_access)
// ============================================================
$can_access = false;
$visitor_message = false;

if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    // ผู้ใช้ล็อกอินแล้ว
    $role = $_SESSION['user_role'] ?? '';
    $m_web = $_SESSION['m_web'] ?? 0;
    if (($role == 'admin' || $role == 'user' || $role == 'staff' || $role == 'public' || $role == 'citizen') && $m_web == 1) {
        $can_access = true;
    } else {
        // เป็นผู้มาเยือน (visitor)
        $visitor_message = true;
        $_SESSION['visitor_message'] = true;
    }
} else {
    // ผู้มาเยือน (ไม่ล็อกอิน)
    $_SESSION['visitor'] = true;
}

// จัดการข้อความแจ้งเตือนจาก visitor
$visitor_alert = isset($_SESSION['visitor_message']) && $_SESSION['visitor_message'] === true;
if ($visitor_alert) {
    unset($_SESSION['visitor_message']);
}

// ============================================================
// ฟังก์ชันช่วยเหลือ
// ============================================================
function getMenuItems($pdo, $parent = 0, $menu_type = 'main') {
    $stmt = $pdo->prepare("SELECT * FROM web_menu WHERE parent_id = ? AND status = 'active' AND menu_type = ? ORDER BY sort_order");
    $stmt->execute([$parent, $menu_type]);
    return $stmt->fetchAll();
}

function buildMenuHTML($pdo, $parent = 0, $menu_type = 'main') {
    $items = getMenuItems($pdo, $parent, $menu_type);
    if (empty($items)) return '';
    
    $iconMap = [
        'หน้าแรก' => 'fa-home',
        'เกี่ยวกับ' => 'fa-info-circle',
        'ระบบงาน' => 'fa-cogs',
        'ITA' => 'fa-clipboard-check',
        'ดาวน์โหลด' => 'fa-download',
        'ทีมแพทย์' => 'fa-user-md',
        'ข่าวสาร' => 'fa-newspaper',
        'ติดต่อ' => 'fa-phone-alt',
        'ประวัติ' => 'fa-history',
        'วิสัยทัศน์' => 'fa-eye',
        'โครงสร้าบรรษัท' => 'fa-sitemap',
        'ผู้บริหาร' => 'fa-users-cog',
        'ระบบส่งเสริมสุขภาพ' => 'fa-heart',
        'ระบบคุ้มครองผู้บริโภค' => 'fa-shield-alt',
        'ระบบเฝ้าระวังโรค' => 'fa-virus',
        'ระบบบริการปฐมภูมิ' => 'fa-clinic-medical',
        'เกณฑ์การประเมิน' => 'fa-check-double',
        'ผลการดำเนินงาน' => 'fa-chart-line',
        'เอกสารประกอบ' => 'fa-file-pdf',
        'กิจกรรม' => 'fa-calendar-check',
    ];
    
    $html = '';
    foreach ($items as $item) {
        $hasChildren = count(getMenuItems($pdo, $item['id'], $menu_type)) > 0;
        $target = $item['target'] ? ' target="' . $item['target'] . '"' : '';
        $icon = $iconMap[$item['title']] ?? 'fa-link';
        
        $html .= '<li class="' . ($hasChildren ? 'dropdown-trigger' : '') . '">';
        if ($hasChildren) {
            $html .= '<a href="#" class="dropdown-toggle">';
        } else {
            $html .= '<a href="' . htmlspecialchars($item['link'], ENT_QUOTES) . '"' . $target . '>';
        }
        $html .= '<i class="fas ' . $icon . '"></i> ';
        $html .= htmlspecialchars($item['title'], ENT_QUOTES);
        if ($hasChildren) {
            $html .= ' <i class="fas fa-chevron-down"></i>';
        }
        $html .= '</a>';
        if ($hasChildren) {
            $html .= '<ul class="dropdown-menu">';
            $children = getMenuItems($pdo, $item['id'], $menu_type);
            foreach ($children as $child) {
                $targetChild = $child['target'] ? ' target="' . $child['target'] . '"' : '';
                $childIcon = $iconMap[$child['title']] ?? 'fa-circle';
                $html .= '<li><a href="' . htmlspecialchars($child['link'], ENT_QUOTES) . '"' . $targetChild . '>';
                $html .= '<i class="fas ' . $childIcon . '"></i> ' . htmlspecialchars($child['title'], ENT_QUOTES);
                $html .= '</a></li>';
            }
            $html .= '</ul>';
        }
        $html .= '</li>';
    }
    return $html;
}

// ============================================================
// ตัวแปร Session
// ============================================================
$logged_in = $_SESSION['logged_in'] ?? false;
$user_name = $_SESSION['user_name'] ?? '';
$user_email = $_SESSION['user_email'] ?? '';
$user_role = $_SESSION['user_role'] ?? '';
$user_hosp = $_SESSION['user_hospcode'] ?? '';
$search_query = $_GET['q'] ?? '';

// ============================================================
// CSRF Token
// ============================================================
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ============================================================
// ข้อมูลสำนักงานสาธารณสุขอำเภอเทพา
// ============================================================
$org_name = 'สำนักงานสาธารณสุขอำเภอเทพา';
$org_slogan = 'ทีมงานมืออาชีพ ดูแลสุขภาพชุมชนด้วยใจและความเชี่ยวชาญ';
$org_address = 'เลขที่ 190 ถนนเกษตรขันต์ อำเภอเทพา จังหวัดสงขลา 90150';
$org_phone = '(074) 376-296';
$org_email = 'info@thephadho.moph.go.th';

// ============================================================
// ข้อมูลผู้บริหารระดับสูง (ทำเนียบผู้บริหาร)
// ============================================================
$executives = [
    [
        'name' => 'นายแพทย์ สมชาย ใจดี',
        'position' => 'สาธารณสุขอำเภอเทพา (ผู้อำนวยการ)',
        'image' => 'executive1.jpg',
        'education' => [
            'ปริญญาแพทยศาสตรบัณฑิต (ม.บ.) - มหาวิทยาลัยสงขลานครินทร์',
            'ปริญญาโทสาธารณสุข학 (M.P.H.) - มหาวิทยาลัยมหิดล',
            'วิชาชีพเฉพาะทางการแพทย์ป้องกัน (ป้องกันโรค)'
        ],
        'experience' => [
            'สาธารณสุขอำเภอเทพา (ปัจจุบัน)',
            'แพทย์ผู้เชี่ยวชาญ สสจ.สงขลา',
            'แพทย์ประจำโรงพยาบาลทั่วไปจังหวัดสงขลา',
            'แพทย์สาขาป้องกันโรค โรงพยาบาลเขต'
        ],
        'achievements' => [
            'ได้รับเหรียญราชการดีเด่นระดับกระทรวงสาธารณสุข',
            'ผู้นำโครงการสุขภาพดิจิทัลอำเภอเทพา',
            'นวัตกรรมบริการสุขภาพชุมชนยอดเยี่ยมระดับชาติ'
        ]
    ],
    [
        'name' => 'นายแพทย์ วิชัย สุขสมบัติ',
        'position' => 'รองสาธารณสุขอำเภอ (ฝ่ายบริหาร)',
        'image' => 'executive2.jpg',
        'education' => [
            'ปริญญาแพทยศาสตรบัณฑิต (ม.บ.) - มหาวิทยาลัยขอนแก่น',
            'ปริญญาโทการบริหารสาธารณสุข (M.H.A.) - มหาวิทยาลัยมหิดล'
        ],
        'experience' => [
            'รองสาธารณสุขอำเภอเทพา (ปัจจุบัน)',
            'ผู้จัดการโรงพยาบาลส่งเสริมสุขภาพตำบล',
            'หัวหน้างานบริหารทั่วไป สสอ.เทพา'
        ],
        'achievements' => [
            'พัฒนาระบบบริหารจัดการทรัพยากรบุคคลดิจิทัล',
            'ได้รับรางวัลการบริหารงานสาธารณสุขดีเด่นระดับจังหวัด'
        ]
    ],
    [
        'name' => 'นายแพทย์ สุรชัย จริงใจ',
        'position' => 'รองสาธารณสุขอำเภอ (ฝ่ายวิชาการ)',
        'image' => 'executive3.jpg',
        'education' => [
            'ปริญญาแพทยศาสตรบัณฑิต (ม.บ.) - มหาวิทยาลัยสงขลานครินทร์',
            'ปริญญาเอกสาธารณสุข (Dr.P.H.) - มหาวิทยาลัยมหิดล',
            'วิชาชีพเฉพาะทางระบาดวิทยา'
        ],
        'experience' => [
            'รองสาธารณสุขอำเภอเทพา (ปัจจุบัน)',
            'หัวหน้างานโรคระบาด สสจ.สงขลา',
            'แพทย์เฝ้าระวังโรคระดับชาติ'
        ],
        'achievements' => [
            'ผู้นำโครงการกำจัดมาลาเรียอำเภอเทพา',
            'วิจัยระบาดวิทยาโรคติดต่อใหม่ตีพิมพ์ในวารสารระดับนานาชาติ'
        ]
    ]
];

// ============================================================
// ข้อมูลเจ้าหน้าที่ 12 ท่าน แยกตามสายงาน
// ============================================================

// ฝ่ายบริหาร (6 ท่าน)
$admin_staff = [
    [
        'name' => 'นางสาววิลาสinee สายสุข',
        'position' => 'นักวิชาการศึกษาบัณฑิต (ฝ่ายบริหาร)',
        'division' => 'งานบริหารทั่วไป',
        'phone' => '074-376-296 ต่อ 101',
        'email' => 'wilasinee@thephadho.moph.go.th',
        'image' => 'staff_admin1.jpg',
        'expertise' => ['บริหารงานทั่วไป', 'จัดการเอกสาร', 'สารบรรณ']
    ],
    [
        'name' => 'นายสมชาย รักคุณธรรม',
        'position' => 'เจ้าพนักงานบริหาร (ชำนาญการพิเศษ)',
        'division' => 'งานบุคคล',
        'phone' => '074-376-296 ต่อ 102',
        'email' => 'somchai@thephadho.moph.go.th',
        'image' => 'staff_admin2.jpg',
        'expertise' => ['บริหารทรัพยากรบุคคล', 'พัฒนาบุคลากร', 'สวัสดิการ']
    ],
    [
        'name' => 'นางมาลี ใจเย็น',
        'position' => 'นักการเงินและบัญชี (ปฏิบัติการ)',
        'division' => 'งานคลังและการเงิน',
        'phone' => '074-376-296 ต่อ 103',
        'email' => 'malee@thephadho.moph.go.th',
        'image' => 'staff_admin3.jpg',
        'expertise' => ['งบประมาณ', 'บัญชีราชการ', 'จัดซื้อจัดจ้าง']
    ],
    [
        'name' => 'นายประยูร เก่งงาน',
        'position' => 'วิศวกร (ปฏิบัติการ)',
        'division' => 'งานสิ่งปลูกสร้างและครุภัณฑ์',
        'phone' => '074-376-296 ต่อ 104',
        'email' => 'prayoon@thephadho.moph.go.th',
        'image' => 'staff_admin4.jpg',
        'expertise' => ['บำรุงรักษาอาคาร', 'ครุภัณฑ์แพทย์', 'ระบบสาธารณูปโภค']
    ],
    [
        'name' => 'นางสาวอนุสรณ์ สายใส',
        'position' => 'นักวิชาการคอมพิวเตอร์ (ปฏิบัติการ)',
        'division' => 'งานเทคโนโลยีสารสนเทศ',
        'phone' => '074-376-296 ต่อ 105',
        'email' => 'anusorn@thephadho.moph.go.th',
        'image' => 'staff_admin5.jpg',
        'expertise' => ['ระบบสารสนเทศสุขภาพ', 'ฐานข้อมูล', 'ความปลอดภัยไซเบอร์']
    ],
    [
        'name' => 'นายวิชิต เก่งมาก',
        'position' => 'เจ้าพนักงานพัสดุ (ปฏิบัติการ)',
        'division' => 'งานพัสดุและคลัง',
        'phone' => '074-376-296 ต่อ 106',
        'email' => 'wichit@thephadho.moph.go.th',
        'image' => 'staff_admin6.jpg',
        'expertise' => ['จัดการคลังยา', 'วัสดุแพทย์', 'เบิกจ่ายพัสดุ']
    ]
];

// ฝ่ายวิชาการ (6 ท่าน)
$academic_staff = [
    [
        'name' => 'นายแพทย์ สมศักดิ์ ใจบุญ',
        'position' => 'แพทย์ (ชำนาญการพิเศษ) / หัวหน้างานสุขภาพชุมชน',
        'division' => 'งานส่งเสริมและป้องกันโรค',
        'phone' => '074-376-296 ต่อ 201',
        'email' => 'somsak@thephadho.moph.go.th',
        'image' => 'staff_academic1.jpg',
        'expertise' => ['ส่งเสริมสุขภาพ', 'ป้องกันโรคไม่ติดต่อ', 'สุขภาพชุมชน']
    ],
    [
        'name' => 'นางสาวสุดารัตน์ สวยงาม',
        'position' => 'พยาบาลวิชาชีพ (ชำนาญการ) / หัวหน้างานเฝ้าระวังโรค',
        'division' => 'งานเฝ้าระวังโรค',
        'phone' => '074-376-296 ต่อ 202',
        'email' => 'sudarat@thephadho.moph.go.th',
        'image' => 'staff_academic2.jpg',
        'expertise' => ['เฝ้าระวังโรคระบาด', 'ระบาดวิทยา', 'วัคซีน']
    ],
    [
        'name' => 'นายแพทย์ วีระชัย กล้าหาญ',
        'position' => 'แพทย์ (ปฏิบัติการ) / หัวหน้างานคุ้มครองผู้บริโภค',
        'division' => 'งานคุ้มครองผู้บริโภค',
        'phone' => '074-376-296 ต่อ 203',
        'email' => 'wirawat@thephadho.moph.go.th',
        'image' => 'staff_academic3.jpg',
        'expertise' => ['ความปลอดภัยอาหาร', 'ยาและสารเสพติด', 'ผลิตภัณฑ์สุขภาพ']
    ],
    [
        'name' => 'นางอมรพรรณ รักความดี',
        'position' => 'นักวิชาการสาธารณสุข (ชำนาญการ) / หัวหน้างานบริการปฐมภูมิ',
        'division' => 'งานบริการสุขภาพปฐมภูมิ',
        'phone' => '074-376-296 ต่อ 204',
        'email' => 'amornphan@thephadho.moph.go.th',
        'image' => 'staff_academic4.jpg',
        'expertise' => ['บริการสุขภาพปฐมภูมิ', 'ทีมแพทย์ครอบครัว', 'การส่งต่อผู้ป่วย']
    ],
    [
        'name' => 'นายแพทย์ อภิชาติ มั่นคง',
        'position' => 'แพทย์ (ปฏิบัติการ) / หัวหน้างานสุขภาพจิต',
        'division' => 'งานสุขภาพจิต',
        'phone' => '074-376-296 ต่อ 205',
        'email' => 'apichat@thephadho.moph.go.th',
        'image' => 'staff_academic5.jpg',
        'expertise' => ['สุขภาพจิตและจิตเวช', 'การให้คำปรึกษา', 'การบำบัดยา']
    ],
    [
        'name' => 'นางสาวรัตนพร สว่างอ่อน',
        'position' => 'เภสัชกร (ปฏิบัติการ) / หัวหน้างานยาและสารเสพติด',
        'division' => 'งานเภสัชกรรม',
        'phone' => '074-376-296 ต่อ 206',
        'email' => 'rattanaporn@thephadho.moph.go.th',
        'image' => 'staff_academic6.jpg',
        'expertise' => ['การจัดการยา', 'ข้อมูลยา', 'การใช้ยาอย่างเหมาะสม']
    ]
];

// รวมเจ้าหน้าที่ทั้งหมด 12 ท่าน
$all_staff = array_merge($admin_staff, $academic_staff);

// ============================================================
// ผังองค์กร - โครงสร้าง
// ============================================================
$org_structure = [
    'director' => [
        'name' => 'นายแพทย์ สมชาย ใจดี',
        'position' => 'สาธารณสุขอำเภอเทพา',
        'level' => 1
    ],
    'deputy_admin' => [
        'name' => 'นายแพทย์ วิชัย สุขสมบัติ',
        'position' => 'รองสาธารณสุขอำเภอ (ฝ่ายบริหาร)',
        'level' => 2
    ],
    'deputy_academic' => [
        'name' => 'นายแพทย์ สุรชัย จริงใจ',
        'position' => 'รองสาธารณสุขอำเภอ (ฝ่ายวิชาการ)',
        'level' => 2
    ],
    'admin_divisions' => [
        ['name' => 'งานบริหารทั่วไป', 'head' => 'นางสาววิลาสinee สายสุข', 'staff_count' => 1],
        ['name' => 'งานบุคคล', 'head' => 'นายสมชาย รักคุณธรรม', 'staff_count' => 1],
        ['name' => 'งานคลังและการเงิน', 'head' => 'นางมาลี ใจเย็น', 'staff_count' => 1],
        ['name' => 'งานสิ่งปลูกสร้างและครุภัณฑ์', 'head' => 'นายประยูร เก่งงาน', 'staff_count' => 1],
        ['name' => 'งานเทคโนโลยีสารสนเทศ', 'head' => 'นางสาวอนุสรณ์ สายใส', 'staff_count' => 1],
        ['name' => 'งานพัสดุและคลัง', 'head' => 'นายวิชิต เก่งมาก', 'staff_count' => 1],
    ],
    'academic_divisions' => [
        ['name' => 'งานส่งเสริมและป้องกันโรค', 'head' => 'นายแพทย์ สมศักดิ์ ใจบุญ', 'staff_count' => 1],
        ['name' => 'งานเฝ้าระวังโรค', 'head' => 'นางสาวสุดารัตน์ สวยงาม', 'staff_count' => 1],
        ['name' => 'งานคุ้มครองผู้บริโภค', 'head' => 'นายแพทย์ วีระชัย กล้าหาญ', 'staff_count' => 1],
        ['name' => 'งานบริการสุขภาพปฐมภูมิ', 'head' => 'นางอมรพรรณ รักความดี', 'staff_count' => 1],
        ['name' => 'งานสุขภาพจิต', 'head' => 'นายแพทย์ อภิชาติ มั่นคง', 'staff_count' => 1],
        ['name' => 'งานเภสัชกรรม', 'head' => 'นางสาวรัตนพร สว่างอ่อน', 'staff_count' => 1],
    ]
];
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>เจ้าหน้าที่ ผังองค์กร ทำเนียบผู้บริหาร - สำนักงานสาธารณสุขอำเภอเทพา</title>

    <!-- SEO Meta Tags -->
    <meta name="description" content="ข้อมูลเจ้าหน้าที่ ผังองค์กร และทำเนียบผู้บริหารของสำนักงานสาธารณสุขอำเภอเทพา อ.เทพา จ.สงขลา 90150 ทีมงาน 12 ท่าน แบ่งฝ่ายบริหารและฝ่ายวิชาการ">
    <meta name="keywords" content="สสอ.เทพา, เจ้าหน้าที่, ผังองค์กร, ผู้บริหาร, ทำเนียบ, สาธารณสุขอำเภอเทพา">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="<?php echo BASE_URL; ?>/page/web/web_provider.php">

    <!-- Open Graph -->
    <meta property="og:title" content="เจ้าหน้าที่ ผังองค์กร ทำเนียบผู้บริหาร - สสอ.เทพา">
    <meta property="og:description" content="ข้อมูลเจ้าหน้าที่ ผังองค์กร และทำเนียบผู้บริหารของสำนักงานสาธารณสุขอำเภอเทพา">
    <meta property="og:url" content="<?php echo BASE_URL; ?>/page/web/web_provider.php">
    <meta property="og:type" content="website">
    <meta property="og:image" content="<?php echo BASE_URL; ?>/img/logo.jpg">

    <!-- Twitter Card -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="เจ้าหน้าที่ ผังองค์กร ทำเนียบผู้บริหาร - สสอ.เทพา">
    <meta name="twitter:description" content="ข้อมูลเจ้าหน้าที่ ผังองค์กร และทำเนียบผู้บริหารของสำนักงานสาธารณสุขอำเภอเทพา">

    <!-- Google Fonts & Font Awesome -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    
    <!-- SweetAlert2 -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>

    <style>
        * { margin:0; padding:0; box-sizing:border-box; }
        body {
            font-family: 'Kanit', sans-serif;
            color: #1a2a3a;
            line-height: 1.7;
            background: #f0f7f4;
        }
        .container { max-width: 1200px; margin: 0 auto; padding: 0 20px; }
        a { text-decoration: none; color: inherit; }

        .top-bar {
            background: linear-gradient(135deg, #0a4c3a 0%, #1a6a4a 100%);
            color: #d4ece4;
            padding: 0.4rem 0;
            font-size: 0.9rem;
        }
        .top-bar .container { display: flex; justify-content: space-between; flex-wrap: wrap; gap: 0.5rem 1rem; }
        .top-bar a { color: #a8d4c8; margin: 0 0.5rem; transition: 0.3s; }
        .top-bar a:hover { color: #f6c445; }
        .top-bar .emergency { color: #ff6b6b; font-weight: 700; }

        header {
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(12px);
            box-shadow: 0 4px 30px rgba(10, 76, 58, 0.12);
            position: sticky;
            top: 0;
            z-index: 100;
            padding: 0.5rem 0;
            overflow: visible;
            border-bottom: 2px solid rgba(26, 106, 74, 0.15);
        }
        .header-flex { display: flex; justify-content: space-between; align-items: center; flex-wrap: nowrap; gap: 1rem; }

        .back-home-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 0.5rem 1.2rem;
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            color: white;
            border-radius: 30px;
            font-size: 0.9rem;
            font-weight: 600;
            transition: all 0.3s ease;
            text-decoration: none;
            box-shadow: 0 4px 15px rgba(10, 76, 58, 0.25);
            position: absolute;
            top: 70px;
            left: 20px;
            z-index: 50;
        }
        .back-home-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 25px rgba(10, 76, 58, 0.35);
            background: linear-gradient(135deg, #0a5a42, #1a8a62);
        }
        .back-home-btn i { font-size: 0.85rem; }

        .hamburger {
            display: none;
            font-size: 1.5rem;
            cursor: pointer;
            background: none;
            border: none;
            color: #0a4c3a;
        }

        .logo { display: flex; align-items: center; gap: 12px; flex-shrink: 0; }
        .logo-image {
            width: 55px;
            height: 55px;
            object-fit: contain;
            border-radius: 14px;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            padding: 4px;
            box-shadow: 0 2px 12px rgba(10, 76, 58, 0.15);
        }
        .logo h1 {
            font-size: 1.2rem;
            font-weight: 800;
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            line-height: 1.2;
        }
        .logo span {
            font-weight: 300;
            font-size: 0.7rem;
            display: block;
            color: #4a7a6a;
            margin-top: -2px;
        }

        nav { flex: 1; overflow: visible; }
        nav > ul {
            display: flex;
            flex-direction: row !important;
            list-style: none;
            gap: 0.15rem;
            font-weight: 500;
            align-items: center;
            flex-wrap: wrap;
            justify-content: flex-end;
            margin: 0;
            padding: 0;
        }
        nav > ul > li { position: relative; list-style: none; }
        nav > ul > li > a {
            color: #1a4a3a;
            padding: 0.4rem 0.8rem;
            border-radius: 8px;
            transition: all 0.3s ease;
            font-size: 0.9rem;
            display: flex;
            align-items: center;
            gap: 6px;
            white-space: nowrap;
            font-weight: 500;
        }
        nav > ul > li > a i { font-size: 0.85rem; color: #1a7a5a; transition: 0.3s; }
        nav > ul > li > a i.fa-chevron-down { font-size: 0.55rem; color: #4a7a6a; margin-left: 2px; }
        nav > ul > li > a:hover,
        nav > ul > li > a.active {
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #0a4c3a;
        }
        nav > ul > li > a:hover i { color: #0a4c3a; }
        nav > ul > li > a.nav-cta {
            background: linear-gradient(135deg, #c0392b, #e74c3c);
            color: white !important;
            padding: 0.4rem 1.4rem !important;
            border-radius: 30px;
            font-size: 0.85rem;
            box-shadow: 0 4px 15px rgba(192, 57, 43, 0.25);
            font-weight: 600;
        }
        nav > ul > li > a.nav-cta:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 25px rgba(192, 57, 43, 0.35);
            background: linear-gradient(135deg, #a93226, #c0392b);
        }
        nav > ul > li > a.nav-cta.logged-in {
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            box-shadow: 0 4px 15px rgba(10, 76, 58, 0.25);
        }
        nav > ul > li > a.nav-cta.logged-in:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 25px rgba(10, 76, 58, 0.35);
            background: linear-gradient(135deg, #0a5a42, #1a8a62);
        }
        .session-timer {
            font-size: 0.7rem;
            font-weight: 500;
            opacity: 0.85;
            margin-left: 4px;
            padding: 1px 8px;
            border-radius: 12px;
            background: rgba(255, 255, 255, 0.2);
        }

        .dropdown-menu {
            position: absolute;
            top: 100%;
            left: 0;
            min-width: 230px;
            background: rgba(255, 255, 255, 0.96);
            backdrop-filter: blur(12px);
            border-radius: 14px;
            box-shadow: 0 20px 60px rgba(10, 76, 58, 0.15);
            padding: 0.5rem 0;
            opacity: 0;
            visibility: hidden;
            transform: translateY(8px) scale(0.97);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            z-index: 1000;
            border: 1px solid rgba(26, 106, 74, 0.1);
            list-style: none;
            margin: 0;
        }
        .dropdown-menu.show { opacity: 1; visibility: visible; transform: translateY(0) scale(1); }
        .dropdown-menu li a {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 0.55rem 1.2rem;
            color: #1a3a3a;
            font-weight: 400;
            font-size: 0.85rem;
            transition: all 0.2s;
            border-left: 3px solid transparent;
        }
        .dropdown-menu li a:hover {
            background: linear-gradient(135deg, #e8f5f0, #d4ece4);
            color: #0a4c3a;
            border-left-color: #1a7a5a;
        }
        .dropdown-menu li a i { width: 20px; color: #1a7a5a; font-size: 0.85rem; text-align: center; }
        .dropdown-menu .divider { height: 1px; background: linear-gradient(to right, transparent, #c8e8dc, transparent); margin: 0.3rem 1rem; }
        .dropdown-menu-right { left: auto; right: 0; }

        .user-cta { padding: 0.2rem 0.6rem; display: flex; align-items: center; gap: 8px; }
        .user-cta .user-cta-inner { display: flex; align-items: center; gap: 8px; }
        .avatar-sm {
            width: 30px;
            height: 30px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #0a4c3a;
            font-weight: 700;
            font-size: 0.8rem;
        }
        .user-text {
            font-weight: 600;
            color: #0a4c3a;
            max-width: 110px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .user-dropdown { min-width: 280px; padding: 0.5rem; }
        .dropdown-user-card { display: flex; gap: 14px; align-items: center; padding: 0.6rem 0.8rem; }
        .user-card-left { flex: 0 0 70px; }
        .avatar-lg {
            width: 64px;
            height: 64px;
            border-radius: 14px;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.6rem;
            color: #0a4c3a;
            font-weight: 800;
        }
        .user-card-right .name { font-weight: 700; color: #0a4c3a; font-size: 1.05rem; }
        .user-card-right .email { color: #5a7a6a; font-size: 0.85rem; }
        .user-card-right .meta { color: #4a7a6a; font-size: 0.8rem; }
        .user-dropdown li a { padding: 0.55rem 0.9rem; }
        .user-dropdown li a i { width: 18px; }
        .user-dropdown .divider { margin: 0.5rem 0; }
        .dropdown-menu li a.logout-link { color: #b91c1c; font-weight: 600; }
        .dropdown-menu li a.logout-link:hover { background: #fff0f0; color: #7f1d1d; border-left-color: #b91c1c; }

        .search-form {
            display: flex;
            align-items: center;
            background: linear-gradient(135deg, #f0f7f4, #e8f5f0);
            border-radius: 30px;
            padding: 0.15rem 0.15rem 0.15rem 1rem;
            margin-left: 0.5rem;
            border: 1px solid rgba(26, 106, 74, 0.12);
            transition: all 0.3s;
        }
        .search-form:focus-within { border-color: #1a7a5a; box-shadow: 0 0 0 3px rgba(26, 106, 74, 0.15); }
        .search-form input {
            border: none;
            background: transparent;
            padding: 0.3rem 0.5rem;
            font-family: 'Kanit', sans-serif;
            font-size: 0.85rem;
            outline: none;
            width: 120px;
            transition: 0.3s;
            color: #1a4a3a;
        }
        .search-form input::placeholder { color: #8aae9e; }
        .search-form input:focus { width: 180px; }
        .search-form button {
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            color: white;
            border: none;
            border-radius: 30px;
            padding: 0.3rem 1rem;
            cursor: pointer;
            font-size: 0.8rem;
            transition: all 0.3s;
            font-family: 'Kanit', sans-serif;
        }
        .search-form button:hover { transform: scale(1.03); box-shadow: 0 2px 12px rgba(10, 76, 58, 0.25); }

        .hamburger { display: none; font-size: 1.5rem; cursor: pointer; background: none; border: none; color: #0a4c3a; }

        /* ===== HERO SECTION ===== */
        .provider-hero {
            position: relative;
            background: linear-gradient(135deg, #0a4c3a 0%, #1a6a4a 50%, #0a5a42 100%);
            color: white;
            padding: 4rem 0;
            text-align: center;
            overflow: hidden;
        }
        .provider-hero::before {
            content: '';
            position: absolute;
            top: -100px;
            right: -100px;
            width: 300px;
            height: 300px;
            background: rgba(255, 255, 255, 0.05);
            border-radius: 50%;
            transform: rotate(30deg);
        }
        .provider-hero h1 {
            font-size: 2.8rem;
            font-weight: 800;
            margin-bottom: 1rem;
            text-shadow: 0 4px 30px rgba(0,0,0,0.3);
            position: relative;
            z-index: 2;
        }
        .provider-hero p {
            font-size: 1.3rem;
            opacity: 0.95;
            max-width: 600px;
            margin: 0 auto;
            text-shadow: 0 2px 20px rgba(0,0,0,0.3);
            position: relative;
            z-index: 2;
        }
        .hero-stats {
            display: flex;
            justify-content: center;
            gap: 3rem;
            margin-top: 2.5rem;
            position: relative;
            z-index: 2;
            flex-wrap: wrap;
        }
        .hero-stat {
            text-align: center;
        }
        .hero-stat .number {
            font-size: 2.5rem;
            font-weight: 800;
            color: #f6c445;
            text-shadow: 0 2px 10px rgba(0,0,0,0.2);
        }
        .hero-stat .label {
            font-size: 0.95rem;
            opacity: 0.9;
            margin-top: 0.3rem;
        }

        /* ===== SECTION COMMON ===== */
        .section-title {
            text-align: center;
            color: #0a4c3a;
            margin-bottom: 3rem;
            display: inline-block;
            font-size: 2rem;
            font-weight: 800;
        }
        .section-title i { margin-right: 15px; }

        /* ===== ORGANIZATIONAL CHART ===== */
        .org-chart-section {
            padding: 4rem 0;
            background: white;
        }
        .org-chart-container {
            max-width: 1100px;
            margin: 0 auto;
        }
        .org-chart {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 1.5rem;
        }
        
        /* Level 1 - Director */
        .org-level-1 {
            display: flex;
            justify-content: center;
        }
        .org-box {
            background: white;
            border: 2px solid #1a7a5a;
            border-radius: 16px;
            padding: 1.2rem 1.5rem;
            text-align: center;
            box-shadow: 0 8px 30px rgba(10, 76, 58, 0.12);
            transition: all 0.3s ease;
            position: relative;
            min-width: 280px;
        }
        .org-box.director {
            border-color: #f6c445;
            background: linear-gradient(135deg, #fffdf5 0%, #fff8e8 100%);
            box-shadow: 0 12px 40px rgba(246, 196, 69, 0.2);
        }
        .org-box.deputy-admin {
            border-color: #3b82f6;
            background: linear-gradient(135deg, #eff6ff 0%, #dbeafe 100%);
        }
        .org-box.deputy-academic {
            border-color: #10b981;
            background: linear-gradient(135deg, #ecfdf5 0%, #d1fae5 100%);
        }
        .org-box.division {
            border-color: #c8e8dc;
            background: linear-gradient(135deg, #f8fff9 0%, #f0f7f4 100%);
            min-width: 220px;
            padding: 1rem 1.2rem;
            font-size: 0.9rem;
        }
        .org-box:hover {
            transform: translateY(-4px);
            box-shadow: 0 16px 50px rgba(10, 76, 58, 0.15);
        }
        .org-box .role-badge {
            display: inline-block;
            padding: 0.3rem 0.8rem;
            border-radius: 20px;
            font-size: 0.7rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .org-box.director .role-badge { background: #f6c445; color: #7a5a00; }
        .org-box.deputy-admin .role-badge { background: #3b82f6; color: white; }
        .org-box.deputy-academic .role-badge { background: #10b981; color: white; }
        .org-box.division .role-badge { background: #c8e8dc; color: #0a4c3a; }
        .org-box .name { font-size: 1.1rem; font-weight: 800; color: #0a4c3a; margin-bottom: 0.2rem; }
        .org-box .position { font-size: 0.85rem; color: #5a7a6a; font-weight: 500; }
        .org-box.division .name { font-size: 0.95rem; font-weight: 700; }
        .org-box.division .position { font-size: 0.8rem; color: #1a7a5a; }

        /* Connector lines */
        .connector {
            display: flex;
            align-items: center;
            justify-content: center;
            color: #1a7a5a;
        }
        .connector-vertical {
            width: 2px;
            height: 30px;
            background: linear-gradient(to bottom, #1a7a5a, #c8e8dc);
        }
        .connector-horizontal {
            display: flex;
            gap: 0.5rem;
            margin-top: 1rem;
        }
        .connector-line {
            flex: 1;
            height: 2px;
            background: linear-gradient(to right, #1a7a5a, #c8e8dc);
            max-width: 100px;
        }
        .connector-line.short { max-width: 60px; }
        
        /* Level 2 - Deputies */
        .org-level-2 {
            display: flex;
            justify-content: center;
            gap: 4rem;
            flex-wrap: wrap;
        }
        
        /* Level 3 - Divisions */
        .org-level-3 {
            display: flex;
            justify-content: center;
            gap: 1rem;
            flex-wrap: wrap;
            margin-top: 1rem;
        }
        .org-level-3.admin { border-top: 3px solid #3b82f6; padding-top: 1.5rem; }
        .org-level-3.academic { border-top: 3px solid #10b981; padding-top: 1.5rem; }

        /* Division groups */
        .division-group {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 1rem;
        }
        .division-group-label {
            font-size: 0.85rem;
            font-weight: 700;
            padding: 0.4rem 1rem;
            border-radius: 20px;
            color: white;
            margin-bottom: 0.5rem;
        }
        .division-group.admin .division-group-label { background: #3b82f6; }
        .division-group.academic .division-group-label { background: #10b981; }

        /* ===== EXECUTIVE BIOGRAPHY ===== */
        .executive-section {
            padding: 4rem 0;
            background: linear-gradient(180deg, #f8fbfa 0%, #ffffff 100%);
            position: relative;
        }
        .executive-section::before {
            content: '';
            position: absolute;
            top: -50px;
            left: 50%;
            transform: translateX(-50%);
            width: 200px;
            height: 200px;
            background: rgba(10, 76, 58, 0.03);
            border-radius: 50%;
        }
        .executive-container {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(350px, 1fr));
            gap: 2rem;
        }
        .executive-card {
            background: white;
            border-radius: 20px;
            overflow: hidden;
            box-shadow: 0 6px 30px rgba(10, 76, 58, 0.06);
            border: 1px solid rgba(26, 106, 74, 0.06);
            transition: all 0.4s ease;
        }
        .executive-card:hover {
            transform: translateY(-10px);
            box-shadow: 0 20px 50px rgba(10, 76, 58, 0.12);
            border-color: #1a7a5a;
        }
        .executive-header {
            background: linear-gradient(135deg, #0a4c3a 0%, #1a6a4a 100%);
            color: white;
            padding: 2rem;
            text-align: center;
            position: relative;
        }
        .executive-header.director { background: linear-gradient(135deg, #b8860b 0%, #daa520 100%); }
        .executive-header.deputy-admin { background: linear-gradient(135deg, #1e40af 0%, #3b82f6 100%); }
        .executive-header.deputy-academic { background: linear-gradient(135deg, #065f46 0%, #10b981 100%); }
        .executive-avatar {
            width: 120px;
            height: 120px;
            border-radius: 50%;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 3rem;
            color: #0a4c3a;
            font-weight: 800;
            margin: 0 auto 1rem;
            border: 4px solid rgba(255,255,255,0.3);
            box-shadow: 0 8px 30px rgba(0,0,0,0.15);
        }
        .executive-header.director .executive-avatar { background: linear-gradient(135deg, #fff8e8, #ffe8a8); color: #b8860b; border-color: rgba(255,255,255,0.5); }
        .executive-header.deputy-admin .executive-avatar { background: linear-gradient(135deg, #dbeafe, #bfdbfe); color: #1e40af; }
        .executive-header.deputy-academic .executive-avatar { background: linear-gradient(135deg, #d1fae5, #a7f3d0); color: #065f46; }
        .executive-header h3 { font-size: 1.4rem; font-weight: 800; margin-bottom: 0.3rem; }
        .executive-header .exec-position { font-size: 0.95rem; opacity: 0.9; font-weight: 400; }
        .executive-body { padding: 2rem; }
        .exec-info-section { margin-bottom: 1.5rem; }
        .exec-info-section:last-child { margin-bottom: 0; }
        .exec-info-title {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 1rem;
            font-weight: 700;
            color: #0a4c3a;
            margin-bottom: 0.8rem;
            padding-bottom: 0.5rem;
            border-bottom: 2px solid #e8f5f0;
        }
        .exec-info-title i { color: #1a7a5a; }
        .exec-info-list { list-style: none; }
        .exec-info-list li {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 0.5rem 0;
            color: #5a7a6a;
            font-size: 0.9rem;
            line-height: 1.5;
            border-bottom: 1px dashed rgba(26, 106, 74, 0.1);
        }
        .exec-info-list li:last-child { border-bottom: none; }
        .exec-info-list li i { color: #1a7a5a; font-size: 0.75rem; margin-top: 4px; flex-shrink: 0; }

        /* ===== STAFF SECTION ===== */
        .staff-section {
            padding: 4rem 0;
            background: white;
        }
        .staff-tabs {
            display: flex;
            justify-content: center;
            gap: 1rem;
            margin-bottom: 2.5rem;
            flex-wrap: wrap;
        }
        .staff-tab {
            padding: 0.8rem 2rem;
            background: linear-gradient(145deg, #f0f7f4, #e8f5f0);
            border: 2px solid #c8e8dc;
            border-radius: 30px;
            font-size: 1rem;
            font-weight: 600;
            color: #0a4c3a;
            cursor: pointer;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .staff-tab:hover,
        .staff-tab.active {
            background: linear-gradient(135deg, #0a4c3a, #1a7a5a);
            border-color: #1a7a5a;
            color: white;
            box-shadow: 0 6px 20px rgba(10, 76, 58, 0.2);
        }
        .staff-tab.active i { color: #f6c445; }
        .staff-tab-content { display: none; }
        .staff-tab-content.active { display: block; animation: fadeIn 0.3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }

        .staff-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
            gap: 1.5rem;
        }
        .staff-card {
            background: linear-gradient(145deg, #ffffff 0%, #f7fcfa 45%, #eef8f3 100%);
            border-radius: 16px;
            padding: 1.5rem;
            box-shadow: 0 4px 20px rgba(10, 76, 58, 0.04);
            border: 1.5px solid rgba(255, 255, 255, 0.9);
            transition: all 0.4s ease;
            position: relative;
            overflow: hidden;
        }
        .staff-card::before {
            content: '';
            position: absolute;
            inset: 0;
            background: linear-gradient(135deg, rgba(255,255,255,0.7) 0%, rgba(255,255,255,0) 45%, rgba(255,255,255,0.3) 100%);
            pointer-events: none;
            opacity: 0.9;
        }
        .staff-card:hover {
            transform: translateY(-8px) scale(1.02);
            box-shadow: 0 16px 40px rgba(10, 76, 58, 0.1);
            border-color: #1a7a5a;
        }
        .staff-header {
            display: flex;
            align-items: center;
            gap: 1rem;
            margin-bottom: 1rem;
            position: relative;
            z-index: 1;
        }
        .staff-avatar {
            width: 70px;
            height: 70px;
            border-radius: 16px;
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.8rem;
            color: #0a4c3a;
            font-weight: 800;
            flex-shrink: 0;
            box-shadow: inset 0 2px 0 rgba(255, 255, 255, 0.8), 0 8px 16px rgba(10, 76, 58, 0.12);
            border: 2px solid rgba(255, 255, 255, 0.85);
        }
        .staff-card.admin .staff-avatar { background: linear-gradient(135deg, #dbeafe, #bfdbfe); color: #1e40af; }
        .staff-card.academic .staff-avatar { background: linear-gradient(135deg, #d1fae5, #a7f3d0); color: #065f46; }
        .staff-info h4 { font-size: 1.1rem; font-weight: 800; color: #0a4c3a; margin-bottom: 0.2rem; }
        .staff-position { font-size: 0.8rem; color: #5a7a6a; font-weight: 500; }
        .staff-division { font-size: 0.75rem; color: #1a7a5a; font-weight: 600; background: rgba(26, 122, 90, 0.1); padding: 0.2rem 0.6rem; border-radius: 12px; display: inline-block; margin-top: 0.3rem; }
        .staff-details { position: relative; z-index: 1; }
        .staff-contact {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
            margin-bottom: 1rem;
            padding: 0.8rem;
            background: rgba(248, 255, 253, 0.8);
            border-radius: 10px;
            border: 1px solid rgba(26, 106, 74, 0.06);
        }
        .staff-contact-item {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.85rem;
            color: #5a7a6a;
        }
        .staff-contact-item i { width: 18px; color: #1a7a5a; font-size: 0.9rem; }
        .staff-expertise {
            display: flex;
            flex-wrap: wrap;
            gap: 0.4rem;
        }
        .expertise-tag {
            background: linear-gradient(135deg, #e8f5f0, #c8e8dc);
            color: #0a4c3a;
            padding: 0.3rem 0.7rem;
            border-radius: 12px;
            font-size: 0.75rem;
            font-weight: 600;
            border: 1px solid rgba(26, 106, 74, 0.1);
        }
        .staff-card.admin .expertise-tag { background: linear-gradient(135deg, #dbeafe, #bfdbfe); color: #1e40af; border-color: rgba(59, 130, 246, 0.2); }
        .staff-card.academic .expertise-tag { background: linear-gradient(135deg, #d1fae5, #a7f3d0); color: #065f46; border-color: rgba(16, 185, 129, 0.2); }

        /* ===== SUMMARY STATS ===== */
        .summary-section {
            padding: 3rem 0;
            background: linear-gradient(135deg, #0a4c3a 0%, #1a6a4a 100%);
            color: white;
        }
        .summary-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            text-align: center;
        }
        .summary-item .number { font-size: 3rem; font-weight: 800; color: #f6c445; line-height: 1; margin-bottom: 0.5rem; text-shadow: 0 2px 10px rgba(0,0,0,0.2); }
        .summary-item .label { font-size: 1rem; opacity: 0.95; font-weight: 500; }

        /* ===== FOOTER ===== */
        footer {
            background: #0a3a2e;
            color: #b0d4c8;
            padding: 3rem 0 1.5rem;
        }
        .footer-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 2rem;
            margin-bottom: 2rem;
        }
        .footer-grid h4 { color: white; margin-bottom: 1rem; font-size: 1.2rem; }
        .footer-grid a { color: #a0c8ba; display: block; margin: 0.4rem 0; transition: 0.3s; }
        .footer-grid a:hover { color: #f6c445; padding-left: 5px; }
        .footer-grid .contact-info p { margin: 0.3rem 0; }
        .footer-grid .contact-info i { width: 25px; color: #f6c445; }
        .footer-bottom {
            border-top: 1px solid #1a4a3a;
            padding-top: 1.5rem;
            text-align: center;
            font-size: 0.9rem;
            color: #7aaa9a;
        }

        /* ===== RESPONSIVE ===== */
        @media (max-width: 1024px) {
            .org-level-2 { gap: 2rem; }
            .executive-container { grid-template-columns: 1fr; }
            .hero-stats { gap: 2rem; }
        }
        @media (max-width: 768px) {
            .hamburger { display: block; }
            .back-home-btn {
                position: static;
                top: auto;
                left: auto;
                display: inline-block;
                margin-bottom: 1.5rem;
            }
            .provider-hero h1 { font-size: 2rem; }
            .provider-hero p { font-size: 1rem; }
            .hero-stats { gap: 1.5rem; }
            .hero-stat .number { font-size: 2rem; }
            .org-level-2 { flex-direction: column; align-items: center; gap: 1.5rem; }
            .org-level-3 { gap: 0.8rem; }
            .staff-grid { grid-template-columns: 1fr; }
            .staff-tab { padding: 0.7rem 1.5rem; font-size: 0.9rem; }
            
            nav > ul {
                display: none;
                flex-direction: column;
                width: 100%;
                gap: 0;
                background: white;
                padding: 0.5rem 0;
                margin-top: 1rem;
                border-radius: 12px;
                box-shadow: 0 8px 30px rgba(0, 0, 0, 0.1);
            }
            nav > ul.open { display: flex; }
            nav > ul > li { width: 100%; }
            nav > ul > li > a { padding: 0.7rem 1.5rem; border-radius: 0; white-space: normal; font-size: 0.95rem; }
            nav > ul > li > a.nav-cta { margin: 0.5rem 1rem; text-align: center; justify-content: center; }
            .dropdown-menu {
                position: static;
                box-shadow: none;
                border: none;
                border-radius: 0;
                padding: 0;
                opacity: 1;
                visibility: visible;
                transform: none;
                background: #f8fafc;
                margin: 0 0.5rem;
                display: none;
                min-width: auto;
            }
            .dropdown-menu.show { display: block; }
            .dropdown-menu li a { padding: 0.5rem 1.5rem 0.5rem 2.5rem; border-left: none; }
            .dropdown-menu li a:hover { border-left: none; background: #eaf6f6; }
        }
        @media (max-width: 480px) {
            .provider-hero h1 { font-size: 1.8rem; }
            .provider-hero p { font-size: 0.95rem; }
            .org-box { min-width: 240px; padding: 1rem 1.2rem; }
            .org-box.division { min-width: 200px; }
            .executive-avatar { width: 100px; height: 100px; font-size: 2.5rem; }
            .summary-item .number { font-size: 2.5rem; }
        }
    </style>
</head>
<body>
    <a href="<?php echo BASE_URL; ?>/" class="back-home-btn">
        <i class="fas fa-arrow-left"></i> กลับหน้าหลัก
    </a>

    <div class="top-bar">
        <div class="container">
            <div>
                <i class="fas fa-map-marker-alt"></i> เลขที่ 190 ถ.เกษตรขันต์ อ.เทพา จ.สงขลา 90150
            </div>
            <div>
                <i class="fas fa-phone-alt"></i> สายด่วนฉุกเฉิน: <span class="emergency">(074) 376-296</span>
                <a href="#"><i class="fab fa-facebook-square"></i></a>
                <a href="#"><i class="fab fa-line"></i></a>
                <a href="#"><i class="fab fa-youtube"></i></a>
            </div>
        </div>
    </div>

    <?php require_once __DIR__ . '/../../header.php'; ?>

    <!-- ===== HERO SECTION ===== -->
    <section class="provider-hero">
        <h1><?php echo htmlspecialchars($org_name, ENT_QUOTES, 'UTF-8'); ?></h1>
        <p><?php echo htmlspecialchars($org_slogan, ENT_QUOTES, 'UTF-8'); ?></p>
        
        <div class="hero-stats">
            <div class="hero-stat">
                <div class="number">12</div>
                <div class="label">เจ้าหน้าที่ทั้งหมด</div>
            </div>
            <div class="hero-stat">
                <div class="number">2</div>
                <div class="label">ฝ่ายงาน (บริหาร/วิชาการ)</div>
            </div>
            <div class="hero-stat">
                <div class="number">6</div>
                <div class="label">เจ้าหน้าที่ต่อฝ่าย</div>
            </div>
            <div class="hero-stat">
                <div class="number">1</div>
                <div class="label">ผู้นำองค์กร</div>
            </div>
        </div>
    </section>

    <!-- ===== ORGANIZATIONAL CHART ===== -->
    <section class="org-chart-section">
        <div class="container">
            <h2 class="section-title"><i class="fas fa-sitemap"></i>ผังองค์กร</h2>
            
            <div class="org-chart-container">
                <div class="org-chart">
                    <!-- Level 1: Director -->
                    <div class="org-level-1">
                        <div class="org-box director">
                            <div class="role-badge"><i class="fas fa-user-tie"></i> ผู้นำองค์กร</div>
                            <div class="name"><?php echo htmlspecialchars($org_structure['director']['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="position"><?php echo htmlspecialchars($org_structure['director']['position'], ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                    </div>

                    <!-- Connector -->
                    <div class="connector">
                        <div class="connector-vertical"></div>
                    </div>

                    <!-- Level 2: Deputies -->
                    <div class="org-level-2">
                        <div class="org-box deputy-admin">
                            <div class="role-badge"><i class="fas fa-user-shield"></i> รองผู้อำนวยการ</div>
                            <div class="name"><?php echo htmlspecialchars($org_structure['deputy_admin']['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="position"><?php echo htmlspecialchars($org_structure['deputy_admin']['position'], ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                        <div class="org-box deputy-academic">
                            <div class="role-badge"><i class="fas fa-user-graduate"></i> รองผู้อำนวยการ</div>
                            <div class="name"><?php echo htmlspecialchars($org_structure['deputy_academic']['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="position"><?php echo htmlspecialchars($org_structure['deputy_academic']['position'], ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                    </div>

                    <!-- Connector Horizontal -->
                    <div class="connector connector-horizontal">
                        <div class="connector-line"></div>
                        <div class="connector-line"></div>
                    </div>

                    <!-- Level 3: Admin Divisions -->
                    <div class="org-level-3 admin">
                        <div class="division-group admin">
                            <div class="division-group-label">ฝ่ายบริหาร (6 งาน)</div>
                            <?php foreach ($org_structure['admin_divisions'] as $div): ?>
                            <div class="org-box division">
                                <div class="role-badge"><i class="fas fa-building"></i> หน่วยงาน</div>
                                <div class="name"><?php echo htmlspecialchars($div['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="position">หัวหน้า: <?php echo htmlspecialchars($div['head'], ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Level 3: Academic Divisions -->
                    <div class="org-level-3 academic">
                        <div class="division-group academic">
                            <div class="division-group-label">ฝ่ายวิชาการ (6 งาน)</div>
                            <?php foreach ($org_structure['academic_divisions'] as $div): ?>
                            <div class="org-box division">
                                <div class="role-badge"><i class="fas fa-flask"></i> หน่วยงาน</div>
                                <div class="name"><?php echo htmlspecialchars($div['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="position">หัวหน้า: <?php echo htmlspecialchars($div['head'], ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- Legend -->
                <div style="margin-top: 3rem; padding: 1.5rem; background: #f8fff9; border-radius: 16px; border: 1px solid #c8e8dc;">
                    <h4 style="color: #0a4c3a; margin-bottom: 1rem; display: flex; align-items: center; gap: 8px;"><i class="fas fa-info-circle"></i> คำอธิบายผังองค์กร</h4>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 1rem; font-size: 0.9rem; color: #5a7a6a;">
                        <div><strong style="color: #0a4c3a;">🟡 สีทอง:</strong> สาธารณสุขอำเภอ (ผู้อำนวยการ) - ผู้นำองค์กรระดับสูงสุด</div>
                        <div><strong style="color: #0a4c3a;">🔵 สีน้ำเงิน:</strong> รองสาธารณสุขอำเภอฝ่ายบริหาร - ดูแลงานบริหาร 6 งาน</div>
                        <div><strong style="color: #0a4c3a;">🟢 สีเขียว:</strong> รองสาธารณสุขอำเภอฝ่ายวิชาการ - ดูแลงานวิชาการ 6 งาน</div>
                        <div><strong style="color: #0a4c3a;">⚪ สีขาว/เขียวอ่อน:</strong> หัวหน้างาน/หน่วยงาน - ผู้รับผิดชอบระดับปฏิบัติการ</div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- ===== EXECUTIVE BIOGRAPHY ===== -->
    <section class="executive-section">
        <div class="container">
            <h2 class="section-title"><i class="fas fa-user-tie"></i>ทำเนียบผู้บริหาร</h2>
            
            <div class="executive-container">
                <?php foreach ($executives as $index => $exec): ?>
                <?php 
                    $headerClass = '';
                    if ($index === 0) $headerClass = 'director';
                    elseif ($index === 1) $headerClass = 'deputy-admin';
                    elseif ($index === 2) $headerClass = 'deputy-academic';
                    
                    // Get initials for avatar
                    $nameParts = explode(' ', $exec['name']);
                    $initials = '';
                    foreach ($nameParts as $part) {
                        if (preg_match('/[ก-๙]/', $part)) {
                            $initials .= mb_substr($part, 0, 1);
                        }
                    }
                    if (!$initials) $initials = 'ผบ.';
                ?>
                <div class="executive-card">
                    <div class="executive-header <?php echo $headerClass; ?>">
                        <div class="executive-avatar"><?php echo $initials; ?></div>
                        <h3><?php echo htmlspecialchars($exec['name'], ENT_QUOTES, 'UTF-8'); ?></h3>
                        <div class="exec-position"><?php echo htmlspecialchars($exec['position'], ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                    <div class="executive-body">
                        <!-- Education -->
                        <div class="exec-info-section">
                            <div class="exec-info-title"><i class="fas fa-graduation-cap"></i> การศึกษา</div>
                            <ul class="exec-info-list">
                                <?php foreach ($exec['education'] as $edu): ?>
                                <li><i class="fas fa-chevron-right"></i><?php echo htmlspecialchars($edu, ENT_QUOTES, 'UTF-8'); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        
                        <!-- Experience -->
                        <div class="exec-info-section">
                            <div class="exec-info-title"><i class="fas fa-briefcase"></i> ประสบการณ์ทำงาน</div>
                            <ul class="exec-info-list">
                                <?php foreach ($exec['experience'] as $exp): ?>
                                <li><i class="fas fa-chevron-right"></i><?php echo htmlspecialchars($exp, ENT_QUOTES, 'UTF-8'); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        
                        <!-- Achievements -->
                        <div class="exec-info-section">
                            <div class="exec-info-title"><i class="fas fa-award"></i> ผลงาน/ความสำเร็จ</div>
                            <ul class="exec-info-list">
                                <?php foreach ($exec['achievements'] as $ach): ?>
                                <li><i class="fas fa-chevron-right"></i><?php echo htmlspecialchars($ach, ENT_QUOTES, 'UTF-8'); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- ===== STAFF SECTION ===== -->
    <section class="staff-section">
        <div class="container">
            <h2 class="section-title"><i class="fas fa-users"></i>เจ้าหน้าที่สำนักงาน</h2>
            
            <div class="staff-tabs">
                <button class="staff-tab active" data-tab="all" onclick="switchTab('all')">
                    <i class="fas fa-list"></i> ทั้งหมด (12 ท่าน)
                </button>
                <button class="staff-tab" data-tab="admin" onclick="switchTab('admin')">
                    <i class="fas fa-building"></i> ฝ่ายบริหาร (6 ท่าน)
                </button>
                <button class="staff-tab" data-tab="academic" onclick="switchTab('academic')">
                    <i class="fas fa-flask"></i> ฝ่ายวิชาการ (6 ท่าน)
                </button>
            </div>

            <!-- All Staff -->
            <div class="staff-tab-content active" id="tab-all">
                <div class="staff-grid">
                    <?php foreach ($all_staff as $staff): ?>
                    <?php 
                        $type = in_array($staff, $admin_staff) ? 'admin' : 'academic';
                        $nameParts = explode(' ', $staff['name']);
                        $initials = '';
                        foreach ($nameParts as $part) {
                            if (preg_match('/[ก-๙]/', $part)) {
                                $initials .= mb_substr($part, 0, 1);
                            }
                        }
                        if (!$initials) $initials = 'ผบ.';
                    ?>
                    <div class="staff-card <?php echo $type; ?>">
                        <div class="staff-header">
                            <div class="staff-avatar"><?php echo $initials; ?></div>
                            <div class="staff-info">
                                <h4><?php echo htmlspecialchars($staff['name'], ENT_QUOTES, 'UTF-8'); ?></h4>
                                <div class="staff-position"><?php echo htmlspecialchars($staff['position'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="staff-division"><?php echo htmlspecialchars($staff['division'], ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                        </div>
                        <div class="staff-details">
                            <div class="staff-contact">
                                <div class="staff-contact-item">
                                    <i class="fas fa-phone"></i>
                                    <span><?php echo htmlspecialchars($staff['phone'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                                <div class="staff-contact-item">
                                    <i class="fas fa-envelope"></i>
                                    <span><?php echo htmlspecialchars($staff['email'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                            </div>
                            <div class="staff-expertise">
                                <?php foreach ($staff['expertise'] as $exp): ?>
                                <span class="expertise-tag"><?php echo htmlspecialchars($exp, ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Admin Staff -->
            <div class="staff-tab-content" id="tab-admin">
                <div class="staff-grid">
                    <?php foreach ($admin_staff as $staff): ?>
                    <?php 
                        $nameParts = explode(' ', $staff['name']);
                        $initials = '';
                        foreach ($nameParts as $part) {
                            if (preg_match('/[ก-๙]/', $part)) {
                                $initials .= mb_substr($part, 0, 1);
                            }
                        }
                        if (!$initials) $initials = 'ผบ.';
                    ?>
                    <div class="staff-card admin">
                        <div class="staff-header">
                            <div class="staff-avatar"><?php echo $initials; ?></div>
                            <div class="staff-info">
                                <h4><?php echo htmlspecialchars($staff['name'], ENT_QUOTES, 'UTF-8'); ?></h4>
                                <div class="staff-position"><?php echo htmlspecialchars($staff['position'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="staff-division"><?php echo htmlspecialchars($staff['division'], ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                        </div>
                        <div class="staff-details">
                            <div class="staff-contact">
                                <div class="staff-contact-item">
                                    <i class="fas fa-phone"></i>
                                    <span><?php echo htmlspecialchars($staff['phone'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                                <div class="staff-contact-item">
                                    <i class="fas fa-envelope"></i>
                                    <span><?php echo htmlspecialchars($staff['email'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                            </div>
                            <div class="staff-expertise">
                                <?php foreach ($staff['expertise'] as $exp): ?>
                                <span class="expertise-tag"><?php echo htmlspecialchars($exp, ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Academic Staff -->
            <div class="staff-tab-content" id="tab-academic">
                <div class="staff-grid">
                    <?php foreach ($academic_staff as $staff): ?>
                    <?php 
                        $nameParts = explode(' ', $staff['name']);
                        $initials = '';
                        foreach ($nameParts as $part) {
                            if (preg_match('/[ก-๙]/', $part)) {
                                $initials .= mb_substr($part, 0, 1);
                            }
                        }
                        if (!$initials) $initials = 'ผบ.';
                    ?>
                    <div class="staff-card academic">
                        <div class="staff-header">
                            <div class="staff-avatar"><?php echo $initials; ?></div>
                            <div class="staff-info">
                                <h4><?php echo htmlspecialchars($staff['name'], ENT_QUOTES, 'UTF-8'); ?></h4>
                                <div class="staff-position"><?php echo htmlspecialchars($staff['position'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="staff-division"><?php echo htmlspecialchars($staff['division'], ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                        </div>
                        <div class="staff-details">
                            <div class="staff-contact">
                                <div class="staff-contact-item">
                                    <i class="fas fa-phone"></i>
                                    <span><?php echo htmlspecialchars($staff['phone'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                                <div class="staff-contact-item">
                                    <i class="fas fa-envelope"></i>
                                    <span><?php echo htmlspecialchars($staff['email'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                            </div>
                            <div class="staff-expertise">
                                <?php foreach ($staff['expertise'] as $exp): ?>
                                <span class="expertise-tag"><?php echo htmlspecialchars($exp, ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- ===== SUMMARY STATS ===== -->
    <section class="summary-section">
        <div class="container">
            <div class="summary-grid">
                <div class="summary-item">
                    <div class="number">1</div>
                    <div class="label">สาธารณสุขอำเภอ (ผู้อำนวยการ)</div>
                </div>
                <div class="summary-item">
                    <div class="number">2</div>
                    <div class="label">รองสาธารณสุขอำเภอ</div>
                </div>
                <div class="summary-item">
                    <div class="number">6</div>
                    <div class="label">งานฝ่ายบริหาร</div>
                </div>
                <div class="summary-item">
                    <div class="number">6</div>
                    <div class="label">งานฝ่ายวิชาการ</div>
                </div>
                <div class="summary-item">
                    <div class="number">12</div>
                    <div class="label">เจ้าหน้าที่ทั้งหมด</div>
                </div>
            </div>
        </div>
    </section>

    <footer>
        <div class="container">
            <div class="footer-grid">
                <div class="contact-info">
                    <h4><i class="fas fa-hospital" style="margin-right:8px;"></i>สำนักงานสาธารณสุขอำเภอเทพา</h4>
                    <p><i class="fas fa-map-marker-alt"></i> เลขที่ 190 ถ.เกษตรขันต์ อ.เทพา จ.สงขลา 90150</p>
                    <p><i class="fas fa-phone-alt"></i> โทร: (074) 376-296</p>
                    <p><i class="fas fa-envelope"></i> admin@thephadho.moph.go.th</p>
                </div>
                <div>
                    <h4><i class="fas fa-link" style="margin-right:8px;"></i>ลิงก์สำคัญ</h4>
                    <a href="<?php echo BASE_URL; ?>/">หน้าแรก</a>
                    <a href="<?php echo BASE_URL; ?>/page/web/web_org.php">ข้อมูลพื้นฐาน</a>
                    <a href="<?php echo BASE_URL; ?>/page/web/web_mission.php">วิสัยทัศน์ พันธกิจ</a>
                    <a href="<?php echo BASE_URL; ?>/page/web/web_provider.php">เจ้าหน้าที่/ผังองค์กร</a>
                </div>
                <div>
                    <h4><i class="fas fa-clock" style="margin-right:8px;"></i>เวลาทำการ</h4>
                    <p style="margin:0.3rem 0;"><i class="fas fa-calendar-check" style="color:#f6c445;"></i> วันจันทร์-วันศุกร์</p>
                    <p style="margin:0.3rem 0;">เวลา 08:00 - 17:00 น.</p>
                </div>
                <div>
                    <h4><i class="fas fa-share-alt" style="margin-right:8px;"></i>ติดตามเรา</h4>
                    <a href="#"><i class="fab fa-facebook-square"></i> Facebook</a>
                    <a href="#"><i class="fab fa-line"></i> Line Official</a>
                    <a href="#"><i class="fab fa-youtube"></i> YouTube</a>
                </div>
            </div>
            <div class="footer-bottom">
                &copy; <?php echo date('Y'); ?> สำนักงานสาธารณสุขอำเภอเทพา | ออกแบบและพัฒนาเพื่อชุมชนสุขภาพดี
            </div>
        </div>
    </footer>

    <script>
        (function(){
            var canAccess = <?php echo $can_access ? 'true' : 'false'; ?>;
            var visitorAlert = <?php echo $visitor_alert ? 'true' : 'false'; ?>;

            if (visitorAlert) {
                window.showSwal({
                    icon: 'info',
                    title: 'สถานะผู้มาเยือน',
                    text: 'คุณยังไม่ได้ลงทะเบียนใช้งาน กรุณาติดต่อผู้ดูแลระบบ',
                    confirmButtonColor: '#1a7a5a',
                    confirmButtonText: 'ตกลง'
                });
            }

            const dropdownTriggers = document.querySelectorAll('.dropdown-trigger');
            dropdownTriggers.forEach(trigger => {
                const menu = trigger.querySelector('.dropdown-menu');
                if (!menu) return;

                const toggleLink = trigger.querySelector('a.dropdown-toggle');
                if (toggleLink) {
                    toggleLink.addEventListener('click', function(e) {
                        e.preventDefault();
                        e.stopPropagation();
                        document.querySelectorAll('.dropdown-menu.show').forEach(m => {
                            if (m !== menu) m.classList.remove('show');
                        });
                        menu.classList.toggle('show');
                    });
                }

                trigger.addEventListener('mouseenter', function() {
                    if (window.innerWidth > 768) {
                        document.querySelectorAll('.dropdown-menu.show').forEach(m => {
                            if (m !== menu) m.classList.remove('show');
                        });
                        menu.classList.add('show');
                    }
                });

                trigger.addEventListener('mouseleave', function() {
                    if (window.innerWidth > 768) {
                        setTimeout(() => {
                            if (!trigger.matches(':hover') && !menu.matches(':hover')) {
                                menu.classList.remove('show');
                            }
                        }, 100);
                    }
                });
            });

            document.addEventListener('click', function(e) {
                if (!e.target.closest('.dropdown-trigger')) {
                    document.querySelectorAll('.dropdown-menu.show').forEach(m => m.classList.remove('show'));
                }
            });

            const menuToggle = document.getElementById('menuToggle');
            const navMenu = document.getElementById('navMenu');

            if (menuToggle && navMenu) {
                menuToggle.addEventListener('click', function() {
                    navMenu.classList.toggle('open');
                    const icon = this.querySelector('i');
                    if (navMenu.classList.contains('open')) {
                        icon.classList.remove('fa-bars');
                        icon.classList.add('fa-times');
                    } else {
                        icon.classList.remove('fa-times');
                        icon.classList.add('fa-bars');
                    }
                });

                document.querySelectorAll('#navMenu a').forEach(link => {
                    link.addEventListener('click', function() {
                        if (window.innerWidth <= 768) {
                            if (!this.classList.contains('dropdown-toggle')) {
                                navMenu.classList.remove('open');
                                const icon = menuToggle.querySelector('i');
                                icon.classList.remove('fa-times');
                                icon.classList.add('fa-bars');
                            }
                        }
                    });
                });
            }

            const logoutLink = document.querySelector('a.logout-link');
            if (logoutLink) {
                logoutLink.addEventListener('click', function(e) {
                    e.preventDefault();
                    if (window.confirm('คุณต้องการออกจากระบบใช่หรือไม่?')) {
                        window.location.href = logoutLink.getAttribute('href');
                    }
                });
            }

            // นาฬิกาจับเวลาถอยหลัง 14 นาที อัตโนมัติออกจากระบบ
            const sessionTimerEl = document.getElementById('sessionTimer');
            if (sessionTimerEl) {
                let remaining = 14 * 60;
                const logoutUrl = logoutLink ? logoutLink.getAttribute('href') : 'logout.php';

                function formatTime(sec) {
                    const m = Math.floor(sec / 60);
                    const s = sec % 60;
                    return (m < 10 ? '0' + m : m) + ':' + (s < 10 ? '0' + s : s);
                }

                function tick() {
                    remaining--;
                    if (remaining <= 0) {
                        clearInterval(sessionInterval);
                        sessionTimerEl.textContent = '00:00';
                        window.showSwal({
                            icon: 'info',
                            title: 'ออกจากระบบอัตโนมัติ',
                            text: 'เซสชันหมดอายุ ระบบได้ออกจากระบบให้อัตโนมัติ',
                            confirmButtonColor: '#1a7a5a',
                            confirmButtonText: 'ตกลง'
                        }).then(() => {
                            window.location.href = logoutUrl;
                        });
                        return;
                    }
                    sessionTimerEl.textContent = formatTime(remaining);
                    if (remaining === 60) {
                        window.showSwal({
                            icon: 'warning',
                            title: 'ใกล้หมดเวลาเซสชัน',
                            text: 'จะออกจากระบบอัตโนมัติในอีก 1 นาที',
                            timer: 5000,
                            timerProgressBar: true,
                            confirmButtonColor: '#1a7a5a',
                            confirmButtonText: 'ตกลง'
                        });
                    }
                }

                sessionTimerEl.textContent = formatTime(remaining);
                const sessionInterval = setInterval(tick, 1000);
            }

            console.log('✅ web_provider.php - ควบคุมการเข้าถึงลิงก์เรียบร้อย (canAccess=' + canAccess + ')');
        })();

        // Tab switching functionality
        function switchTab(tabName) {
            // Update tab buttons
            document.querySelectorAll('.staff-tab').forEach(tab => {
                tab.classList.remove('active');
                if (tab.dataset.tab === tabName) {
                    tab.classList.add('active');
                }
            });

            // Update tab content
            document.querySelectorAll('.staff-tab-content').forEach(content => {
                content.classList.remove('active');
            });
            document.getElementById('tab-' + tabName).classList.add('active');
        }
    </script>
</body>
</html>