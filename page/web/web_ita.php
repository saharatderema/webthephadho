<?php
session_start();
require_once '../../config/config.php';
require_once '../../config/db.php';

$pdo = getDBConnection();
$groups = [];

$stmt = $pdo->query("SELECT s.*, l.id AS link_id, l.link_url, l.link_label, l.link_description, y.year_name_th
    FROM web_ita_structure s
    LEFT JOIN web_ita_links l ON l.structure_id = s.id AND l.is_approved = 1
    LEFT JOIN web_ita_fiscal_years y ON y.id = l.fiscal_year_id
    WHERE s.is_active = 1
    ORDER BY s.category_code, s.group_code, s.display_order, s.id, y.year_code DESC");
foreach ($stmt as $row) {
    $groups[$row['category_code']]['name'] = $row['category_name'];
    $groups[$row['category_code']]['groups'][$row['group_code']]['name'] = $row['group_name'];
    $groups[$row['category_code']]['groups'][$row['group_code']]['items'][$row['id']]['data'] = $row;
    if ($row['link_id']) {
        $groups[$row['category_code']]['groups'][$row['group_code']]['items'][$row['id']]['links'][] = $row;
    }
}

function ita_public_h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
function ita_public_url($url) {
    $url = trim((string)$url);
    if (preg_match('#^(https?://|/|\./|[A-Za-z0-9_./-]+\.[A-Za-z0-9]{2,})#i', $url)) return $url;
    return '#';
}
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>ตัวชี้วัด ITA</title>
<base href="<?php echo ita_public_h(BASE_HREF); ?>">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<style>
:root{--brand:#8b0000;--dark:#20252d;--red:#b42318;--green:#2e7d32;--bg:#f5f7fb;--line:#e4e9f0;--muted:#6d7889}*{box-sizing:border-box}body{margin:0;background:radial-gradient(circle at 100% 0,#fff1ef,transparent 28%),var(--bg);font-family:Kanit,sans-serif;color:var(--dark)}.page{max-width:1180px;margin:auto;padding:28px 20px 50px}.hero{display:flex;justify-content:space-between;align-items:center;gap:20px;padding:28px 30px;border-radius:20px;color:#fff;background:linear-gradient(130deg,#470303,#8b0000 58%,#bd3b36);box-shadow:0 15px 35px #8b000026}.hero h1{margin:0;font-size:clamp(1.6rem,4vw,2.35rem)}.hero p{margin:5px 0 0;color:#ffe5e2}.back{color:#fff;border:1px solid #ffffff55;border-radius:10px;padding:9px 13px;white-space:nowrap}.category{margin-top:24px}.category-title{display:flex;align-items:center;gap:10px;margin:0 0 12px;color:var(--brand);font-size:1.35rem}.category-title i{font-size:1rem}.group{background:#fff;border:1px solid var(--line);border-radius:16px;margin:12px 0;padding:18px 20px;box-shadow:0 8px 22px #1b2b4109}.group-title{display:flex;align-items:center;gap:9px;margin:0 0 12px;color:#404c5d;font-size:1.08rem}.item{border-radius:11px;padding:13px 15px;margin:8px 0;border:1px solid #dfe4ea}.item.heading{background:#fff;color:#161a20}.item.indicator{background:linear-gradient(135deg,#fff5f5,#ffe8e8);border-color:#efb0b0}.item-title{display:block;font-weight:600;line-height:1.55}.indicator .item-title{color:var(--red)}.item-meta{display:block;margin-top:3px;color:var(--muted);font-size:.8rem}.links{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}.links a{display:inline-flex;align-items:center;gap:7px;padding:7px 11px;border-radius:8px;background:#eef8f0;color:#216c3d;border:1px solid #b9dfbf;font-size:.86rem}.empty{padding:30px;text-align:center;background:#fff;border:1px dashed var(--line);border-radius:14px;color:var(--muted)}@media(max-width:650px){.hero{align-items:flex-start;flex-direction:column;padding:22px}.page{padding:16px 12px 35px}.group{padding:14px}.links a{width:100%}}
</style></head>
<body><main class="page">
<header class="hero"><div><h1><i class="fas fa-clipboard-check"></i> ตัวชี้วัด ITA</h1><p>รายการตัวชี้วัดแยกตามหมวดหมู่และกลุ่มตัวชี้วัด</p></div><a class="back" href="<?php echo ita_public_h(BASE_PATH); ?>/main.php"><i class="fas fa-home"></i> หน้าแรก</a></header>
<?php if (!$groups): ?><div class="empty" style="margin-top:24px">ยังไม่มีข้อมูลตัวชี้วัด ITA</div><?php else: foreach ($groups as $categoryCode => $category): ?><section class="category"><h2 class="category-title"><i class="fas fa-layer-group"></i><?php echo ita_public_h($categoryCode . ' ' . $category['name']); ?></h2><?php foreach ($category['groups'] as $groupCode => $group): ?><div class="group"><h3 class="group-title"><i class="fas fa-folder-open"></i><?php echo ita_public_h($groupCode . ' ' . $group['name']); ?></h3><?php foreach ($group['items'] as $item): $row=$item['data']; $isIndicator=(int)$row['has_link']===1; ?><article class="item <?php echo $isIndicator?'indicator':'heading'; ?>"><span class="item-title"><i class="fas <?php echo $isIndicator?'fa-link':'fa-heading'; ?>"></i> <?php echo ita_public_h($row['item_text']); ?></span><span class="item-meta"><?php echo ita_public_h($row['item_code'] ?? ''); ?></span><?php if ($isIndicator && !empty($item['links'])): ?><div class="links"><?php foreach ($item['links'] as $link): ?><a href="<?php echo ita_public_h(ita_public_url($link['link_url'])); ?>" target="_blank" rel="noopener noreferrer"><i class="fas fa-arrow-up-right-from-square"></i><?php echo ita_public_h($link['link_label'] ?: 'เปิดเอกสาร'); ?><?php echo $link['year_name_th'] ? ' · '.ita_public_h($link['year_name_th']) : ''; ?></a><?php endforeach; ?></div><?php endif; ?></article><?php endforeach; ?></div><?php endforeach; ?></section><?php endforeach; endif; ?>
</main></body></html>
