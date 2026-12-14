<?php
require_once __DIR__ . '/admin_ita_common.php';
$counts = [];
foreach (['configs' => 'web_ita_system_configs', 'years' => 'web_ita_fiscal_years', 'structures' => 'web_ita_structure', 'links' => 'web_ita_links', 'history' => 'web_ita_link_history'] as $key => $table) {
    $counts[$key] = (int)$pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
}
$structures = ita_structures($pdo);
ita_start('ภาพรวมระบบ ITA', 'admin_ita.php');
echo '<div class="card"><h2>ภาพรวมข้อมูลระบบ ITA</h2><div class="grid">';
$pages = [['configs','ค่าระบบ','admin_ita_config.php','fa-cog'],['years','ปีงบประมาณ','admin_ita_fiscal_year.php','fa-calendar-alt'],['structures','โครงสร้าง','admin_ita_structure.php','fa-sitemap'],['links','ลิงก์ ITA','admin_ita_links.php','fa-link'],['history','ประวัติการแก้ไข','admin_ita_history.php','fa-history']];
foreach ($pages as $page) echo '<a class="item" href="'.ita_h(BASE_PATH.'/page/admin/'.$page[2]).'"><strong><i class="fas '.ita_h($page[3]).'"></i> '.ita_h($page[1]).'</strong><span class="meta">'.(int)$counts[$page[0]].' รายการ</span></a>';
echo '</div></div><div class="card"><h2><i class="fas fa-list-check"></i> หัวข้อตัวชี้วัด ITA ทั้งหมด ('.count($structures).')</h2>';
foreach ($structures as $structure) {
    echo '<div class="item"><strong><i class="fas '.((int)$structure['has_link'] === 1 ? 'fa-link' : 'fa-heading').'" style="color:'.((int)$structure['has_link'] === 1 ? '#b42318' : '#171b22').'"></i> '.ita_h($structure['item_text']).'</strong><span class="meta">'.ita_h($structure['category_code'].' / '.$structure['group_code']).' | '.((int)$structure['has_link'] === 1 ? 'รองรับลิงก์ URL' : 'หัวข้อ').'</span></div>';
}
echo '</div>'; ita_end();
