<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/db.php';

$pdo = getDBConnection();

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS web_intro (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL DEFAULT '',
        subtitle VARCHAR(255) NOT NULL DEFAULT '',
        image_path VARCHAR(500) NOT NULL DEFAULT '',
        image_name VARCHAR(255) NOT NULL DEFAULT '',
        button_primary_text VARCHAR(150) NOT NULL DEFAULT 'เข้าสู่เว็บไซต์ สสอ.เทพา',
        button_primary_url VARCHAR(500) NOT NULL DEFAULT 'main.php',
        button_secondary_text VARCHAR(150) NOT NULL DEFAULT 'ถวายพระพร',
        button_secondary_url VARCHAR(500) NOT NULL DEFAULT 'https://www.royaloffice.th/',
        notes TEXT NULL,
        status ENUM('active','inactive') NOT NULL DEFAULT 'active',
        sort_order INT NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) {
    error_log('Failed to create intro table: ' . $e->getMessage());
}

function resolveIntroImage($path) {
    if (empty($path)) {
        return BASE_PATH . '/img/intro/intro1.jpg';
    }

    if (preg_match('/^https?:\/\//', $path)) {
        return $path;
    }

    if (strpos($path, '/') === 0) {
        return BASE_PATH . $path;
    }

    return BASE_PATH . '/' . ltrim($path, '/');
}

$intro = [
    'title' => 'สำนักงานสาธารณสุขอำเภอเทพา',
    'subtitle' => 'อำเภอเทพา จังหวัดสงขลา',
    'image_path' => 'img/intro/intro1.jpg',
    'button_primary_text' => 'เข้าสู่เว็บไซต์ สสอ.เทพา',
    'button_primary_url' => 'main.php',
    'button_secondary_text' => 'ถวายพระพร',
    'button_secondary_url' => 'https://www.royaloffice.th/'
];

try {
    $stmt = $pdo->query("SELECT * FROM web_intro WHERE status = 'active' ORDER BY sort_order ASC, id DESC LIMIT 1");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $intro = array_merge($intro, $row);
    }
} catch (PDOException $e) {
    error_log('Failed to load intro record: ' . $e->getMessage());
}

$imageSrc = resolveIntroImage($intro['image_path'] ?? 'img/intro/intro1.jpg');

// ขนาดจริงของรูป (เพื่อแสดงเต็มรูปตามสัดส่วน + ใส่ width/height กันหน้าเด้ง)
// อ่านเฉพาะไฟล์ในเครื่องเว็บเท่านั้น; ถ้าเป็น URL ภายนอกหรือไฟล์หาย จะไม่ใส่ขนาด (auto)
$heroWidth = 0;
$heroHeight = 0;
if (!preg_match('/^https?:\/\//', $imageSrc)) {
    $relPath = ltrim(str_replace('\\', '/', (string)parse_url($imageSrc, PHP_URL_PATH)), '/');
    if (!empty(BASE_PATH) && str_starts_with($relPath, ltrim(BASE_PATH, '/') . '/')) {
        $relPath = substr($relPath, strlen(ltrim(BASE_PATH, '/')) + 1);
    }
    $localFile = __DIR__ . '/' . $relPath;
    if (file_exists($localFile)) {
        $info = @getimagesize($localFile);
        if ($info) {
            $heroWidth = (int)$info[0];
            $heroHeight = (int)$info[1];
        }
    }
}
$primaryText = trim($intro['button_primary_text'] ?? 'เข้าสู่เว็บไซต์ สสอ.เทพา');
$primaryUrl = trim($intro['button_primary_url'] ?? 'main.php');
$secondaryText = trim($intro['button_secondary_text'] ?? 'ถวายพระพร');
$secondaryUrl = trim($intro['button_secondary_url'] ?? 'https://www.royaloffice.th/');
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($intro['title'] ?? 'สำนักงานสาธารณสุขอำเภอเทพา', ENT_QUOTES, 'UTF-8'); ?></title>
    <style>
        :root {
            --gov-green-900: #0f3b2e;
            --gov-green-800: #13573f;
            --gov-green-700: #1d6b4d;
            --gov-gold-500: #d9b15f;
            --gov-gold-400: #e9cf8d;
            --gov-ivory: #f7f4ee;
            --gov-text: #1d2b2d;
            --gov-border: rgba(15, 59, 46, 0.12);
            --gov-shadow: 0 20px 60px rgba(12, 41, 33, 0.12);
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        html, body {
            min-height: 100%;
        }

        body {
            font-family: 'Sarabun', 'TH Sarabun New', sans-serif;
            background:
                radial-gradient(circle at top, rgba(233, 207, 141, 0.35), transparent 20%),
                linear-gradient(135deg, #edf7ef 0%, #dfeee4 28%, #d8e7dc 100%);
            color: var(--gov-text);
            display: flex;
            align-items: center;
            justify-content: center;
            /* ใช้ dvh ให้พอดีจอจริงของมือถือ/โน้ตบุ๊ก (เผื่อแถบที่อยู่เบราว์เซอร์) โดยมี vh สำรอง */
            min-height: 100vh;
            min-height: 100dvh;
            padding: clamp(12px, 3vh, 28px) 16px;
        }

        .page-shell {
            width: min(100%, 980px);
            margin: auto;
        }

        .gov-card {
            background: rgba(255, 255, 255, 0.96);
            border: 1px solid var(--gov-border);
            border-radius: 28px;
            box-shadow: var(--gov-shadow);
            overflow: hidden;
            position: relative;
        }

        .gov-card::before {
            content: "";
            position: absolute;
            inset: 0 auto auto 0;
            width: 100%;
            height: 7px;
            background: linear-gradient(90deg, var(--gov-green-900) 0%, var(--gov-gold-500) 50%, var(--gov-green-700) 100%);
        }

        .header-bar {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 18px;
            padding: clamp(14px, 3vh, 26px) 28px clamp(10px, 2vh, 18px);
            background: linear-gradient(180deg, rgba(17, 87, 66, 0.04), rgba(255,255,255,0));
            text-align: center;
        }

        .logo-mark {
            width: 70px;
            height: 70px;
            border-radius: 20px;
            object-fit: contain;
            background: #f1f8f3;
            border: 1px solid rgba(19, 87, 63, 0.1);
            padding: 8px;
        }

        .brand-copy {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            text-align: left;
        }

        .eyebrow {
            font-size: 0.76rem;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            font-weight: 700;
            color: #6d8b7b;
        }

        .brand-copy h1 {
            margin-top: 4px;
            font-size: clamp(1.3rem, 2vw, 2rem);
            line-height: 1.2;
            color: var(--gov-green-900);
            font-weight: 800;
        }

        .hero-panel {
            padding: 0 28px clamp(10px, 2vh, 18px);
            display: flex;
            justify-content: center;
        }

        .hero-image-wrap {
            position: relative;
            border-radius: 24px;
            overflow: hidden;
            border: 1px solid rgba(15, 59, 46, 0.12);
            background: #edf5f0;
            box-shadow: inset 0 0 0 1px rgba(255,255,255,0.5);
            /* จำกัดขนาดกล่องรูปไม่ให้เกินจอ: กว้างตามการ์ด แต่สูงไม่เกิน ~52dvh */
            width: 100%;
            max-height: 52vh;
            max-height: 52dvh;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .hero-image-wrap::after {
            content: "";
            position: absolute;
            inset: 0;
            background: linear-gradient(180deg, rgba(3, 34, 27, 0.08), rgba(3, 34, 27, 0.22));
        }

        .hero-image {
            display: block;
            /* พอดีจอโดยไม่ตัดรูป: กว้างเต็มกล่อง แต่แคบลงเองเมื่อติดเพดานความสูง */
            width: 100%;
            height: 100%;
            max-height: 52vh;
            max-height: 52dvh;
            object-fit: contain;
            object-position: center;
        }

        .cta-row {
            display: flex;
            justify-content: center;
            gap: 16px;
            flex-wrap: wrap;
            padding: clamp(12px, 2.5vh, 26px) 28px clamp(14px, 3vh, 32px);
        }

        .cta-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 240px;
            padding: 16px 26px;
            border-radius: 14px;
            text-decoration: none;
            font-size: 1.05rem;
            font-weight: 700;
            letter-spacing: 0.02em;
            transition: transform 0.22s ease, box-shadow 0.22s ease, filter 0.22s ease;
            border: 1px solid transparent;
        }

        .cta-btn:hover {
            transform: translateY(-2px);
            filter: brightness(1.02);
        }

        .cta-btn.primary {
            background: linear-gradient(135deg, var(--gov-green-800), var(--gov-green-700));
            color: #fff;
            box-shadow: 0 10px 24px rgba(19, 87, 63, 0.22);
        }

        .cta-btn.secondary {
            background: linear-gradient(135deg, #f8f3e7, #f0e2bc);
            color: #3c2d00;
            border-color: rgba(157, 126, 47, 0.45);
            box-shadow: 0 8px 22px rgba(201, 159, 72, 0.18);
        }

        .site-note {
            padding: 0 28px clamp(14px, 2.5vh, 26px);
            text-align: center;
            font-size: 0.9rem;
            color: #5d766d;
            font-weight: 600;
        }

        @media (max-width: 640px) {
            body {
                padding: 12px 14px;
            }

            .header-bar {
                flex-direction: column;
                padding: 16px 18px 12px;
                gap: 10px;
            }

            .logo-mark {
                width: 56px;
                height: 56px;
            }

            .hero-image-wrap,
            .hero-image {
                max-height: 48vh;
                max-height: 48dvh;
            }

            .brand-copy {
                align-items: center;
                text-align: center;
            }

            .hero-panel,
            .cta-row,
            .site-note {
                padding-left: 16px;
                padding-right: 16px;
            }

            .cta-btn {
                width: 100%;
                min-width: 100%;
            }
        }
    </style>
</head>
<body>
    <div class="page-shell">
        <div class="gov-card">
            <div class="header-bar">
                <img class="logo-mark" src="<?php echo htmlspecialchars(BASE_PATH . '/img/logo.jpg', ENT_QUOTES, 'UTF-8'); ?>" alt="ตราสัญลักษณ์สำนักงานสาธารณสุขอำเภอเทพา">
                <div class="brand-copy">
                    <div class="eyebrow">Thepha District Public Health Office</div>
                    <h1><?php echo htmlspecialchars($intro['title'] ?? 'สำนักงานสาธารณสุขอำเภอเทพา', ENT_QUOTES, 'UTF-8'); ?></h1>
                </div>
            </div>

            <div class="hero-panel">
                <div class="hero-image-wrap">
                    <img class="hero-image" src="<?php echo htmlspecialchars($imageSrc, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($intro['title'] ?? 'ภาพถวายพระพร', ENT_QUOTES, 'UTF-8'); ?>"<?php if ($heroWidth > 0 && $heroHeight > 0): ?> width="<?php echo $heroWidth; ?>" height="<?php echo $heroHeight; ?>"<?php endif; ?> fetchpriority="high">
                </div>
            </div>

            <div class="cta-row">
                <a class="cta-btn primary" href="<?php echo htmlspecialchars($primaryUrl, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($primaryText, ENT_QUOTES, 'UTF-8'); ?></a>
                <a class="cta-btn secondary" href="<?php echo htmlspecialchars($secondaryUrl, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer"><?php echo htmlspecialchars($secondaryText, ENT_QUOTES, 'UTF-8'); ?></a>
            </div>

            <div class="site-note"><?php echo htmlspecialchars($intro['subtitle'] ?? 'อำเภอเทพา จังหวัดสงขลา', ENT_QUOTES, 'UTF-8'); ?></div>
        </div>
    </div>
</body>
</html>