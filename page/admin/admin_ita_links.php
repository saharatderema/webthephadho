<?php
require_once __DIR__ . '/admin_ita_common.php';

$message = null;
$editId = (int)($_GET['edit'] ?? 0);
$edit = null;
if ($editId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM web_ita_links WHERE id = ?');
    $stmt->execute([$editId]);
    $edit = $stmt->fetch(PDO::FETCH_ASSOC);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action = $_POST['action'] ?? '';
        $id = (int)($_POST['link_id'] ?? 0);
        if ($action === 'save_link') {
            $structureId = (int)($_POST['structure_id'] ?? 0);
            $yearId = (int)($_POST['fiscal_year_id'] ?? 0);
            $url = trim((string)($_POST['link_url'] ?? ''));
            $label = trim((string)($_POST['link_label'] ?? ''));
            $description = trim((string)($_POST['link_description'] ?? ''));
            $approved = isset($_POST['is_approved']) ? 1 : 0;
            $userId = (int)($_SESSION['user_id'] ?? 0) ?: null;
            if ($structureId <= 0 || $yearId <= 0 || $url === '') throw new RuntimeException('กรุณาเลือกหัวข้อ ปีงบประมาณ และระบุ URL');
            $check = $pdo->prepare('SELECT has_link FROM web_ita_structure WHERE id = ? AND is_active = 1');
            $check->execute([$structureId]);
            if (!(int)$check->fetchColumn()) throw new RuntimeException('หัวข้อนี้ไม่รองรับการจัดการลิงก์');
            if ($id > 0) {
                $oldStmt = $pdo->prepare('SELECT fiscal_year_id, link_url FROM web_ita_links WHERE id = ?');
                $oldStmt->execute([$id]);
                $old = $oldStmt->fetch(PDO::FETCH_ASSOC);
                if (!$old) throw new RuntimeException('ไม่พบลิงก์ที่ต้องการแก้ไข');
                $stmt = $pdo->prepare('UPDATE web_ita_links SET structure_id=?, fiscal_year_id=?, link_url=?, link_label=?, link_description=?, is_approved=?, approved_by=?, approved_date=CASE WHEN ?=1 THEN NOW() ELSE NULL END, updated_at=CURRENT_TIMESTAMP WHERE id=?');
                $stmt->execute([$structureId, $yearId, $url, $label ?: null, $description ?: null, $approved, $approved ? $userId : null, $approved, $id]);
                ita_history($pdo, $id, $yearId, 'update', $old['link_url'], $url, 'แก้ไขลิงก์');
            } else {
                $stmt = $pdo->prepare('INSERT INTO web_ita_links (structure_id, fiscal_year_id, link_url, link_label, link_description, uploaded_by, upload_date, is_approved, approved_by, approved_date, version) VALUES (?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, CASE WHEN ?=1 THEN NOW() ELSE NULL END, 1)');
                $stmt->execute([$structureId, $yearId, $url, $label ?: null, $description ?: null, $userId, $approved, $approved ? $userId : null, $approved]);
                ita_history($pdo, (int)$pdo->lastInsertId(), $yearId, 'create', null, $url, 'เพิ่มลิงก์');
            }
            $message = ita_flash('success', 'บันทึกลิงก์ ITA สำเร็จ');
        } elseif ($action === 'delete_link' && $id > 0) {
            $pdo->prepare('DELETE FROM web_ita_links WHERE id = ?')->execute([$id]);
            $message = ita_flash('success', 'ลบลิงก์ ITA สำเร็จ');
        }
    } catch (Throwable $e) {
        $message = ita_flash('error', $e->getMessage());
    }
}

$structures = ita_structures($pdo, true);
$years = $pdo->query('SELECT id, year_name_th, year_code, is_active FROM web_ita_fiscal_years ORDER BY year_code DESC')->fetchAll(PDO::FETCH_ASSOC);
$selectedYearId = (int)($_GET['fiscal_year_id'] ?? ($_POST['fiscal_year_id'] ?? 0));
if ($selectedYearId <= 0) {
    foreach ($years as $year) {
        if ((int)$year['is_active'] === 1) {
            $selectedYearId = (int)$year['id'];
            break;
        }
    }
}
if ($selectedYearId <= 0 && $years) $selectedYearId = (int)$years[0]['id'];
$linksStmt = $pdo->prepare('SELECT l.*, y.year_name_th FROM web_ita_links l JOIN web_ita_fiscal_years y ON y.id = l.fiscal_year_id WHERE l.fiscal_year_id = ? ORDER BY l.id DESC');
$linksStmt->execute([$selectedYearId]);
$links = $linksStmt->fetchAll(PDO::FETCH_ASSOC);
$linksByStructure = [];
foreach ($links as $link) $linksByStructure[$link['structure_id']][] = $link;
ita_start('ลิงก์ ITA', 'admin_ita_links.php');
if ($message) echo '<div class="notice ' . ita_h($message['type']) . '">' . ita_h($message['text']) . '</div>';
?>
<style>
.heading-actions{display:flex;gap:8px;margin-top:10px;padding-top:10px;border-top:1px solid #e1e7ee}.heading-actions .btn{background:linear-gradient(135deg,#b42318,#d9534f)}
.link-row{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:8px;padding:9px 11px;border-radius:9px;background:#f4fbf5;border:1px solid #c6e3c9}.link-row a{color:#1769aa;overflow-wrap:anywhere}.link-row-actions{display:flex;gap:6px;flex-shrink:0}.link-row-actions button,.link-row-actions a{border:0;border-radius:7px;padding:6px 8px;color:#fff;background:#1565c0;cursor:pointer;text-decoration:none}.link-row-actions .danger{background:#c62828}.ita-modal{display:none;position:fixed;inset:0;z-index:1000;align-items:center;justify-content:center;padding:18px;background:rgba(20,28,42,.6)}.ita-modal.open{display:flex}.ita-modal-panel{width:min(620px,100%);max-height:calc(100vh - 36px);overflow:auto;position:relative}.ita-modal-close{position:absolute;top:14px;right:14px;width:34px;height:34px;border:0;border-radius:50%;background:#fff0f0;color:#a42d2d;cursor:pointer}@media(max-width:650px){.link-row{align-items:flex-start;flex-direction:column}.link-row-actions{width:100%}}
.item.has-links{background:linear-gradient(135deg,#d9ffdf,#63ef78);border-color:#20c43d;box-shadow:0 7px 18px rgba(25,190,55,.25)}.item.has-links:hover{background:linear-gradient(135deg,#c8ffd0,#3de85a);border-color:#0cae2b}.item.has-links>strong{color:#075d1b}
.item.heading-item>strong{font-size:1.18rem;font-weight:800;color:#111827;line-height:1.65}.item.heading-item{border-left:5px solid #20252d;background:linear-gradient(135deg,#fff,#f4f6f8)}
.year-filter{display:flex;align-items:center;gap:12px;margin-bottom:18px;padding:14px 16px;border:1px solid #e4e9f0;border-radius:12px;background:#fff}.year-filter label{display:flex;align-items:center;gap:8px;font-weight:600;color:#3c485c}.year-filter select{min-width:240px;border:1px solid #d9e1ea;border-radius:9px;padding:9px 11px;font:inherit}@media(max-width:650px){.year-filter{align-items:flex-start;flex-direction:column}.year-filter select{width:100%;min-width:0}}

/* ============================================================
   NEW: ซ่อนปุ่มเพิ่ม URL เมื่อมีลิงก์แล้ว และแสดงป้าย "ครบถ้วน"
   ============================================================ */
.item.has-links .add-link-btn {
    display: none !important;
}
.item.has-links .link-complete-badge {
    display: inline-flex !important;
}
.link-complete-badge {
    display: none;
    align-items: center;
    gap: 6px;
    padding: 0.2rem 0.8rem;
    border-radius: 20px;
    background: linear-gradient(135deg, #2e7d32, #43a047);
    color: #ffffff;
    font-weight: 700;
    font-size: 0.75rem;
    box-shadow: 0 2px 8px rgba(46, 125, 50, 0.3);
}
.link-complete-badge i {
    font-size: 0.7rem;
}
/* ปรับแต่งปุ่มเพิ่ม URL ให้มีคลาสสำหรับซ่อน */
.heading-actions .btn.add-link-btn {
    background: linear-gradient(135deg, #b42318, #d9534f);
}
.heading-actions .btn.add-link-btn:hover {
    background: linear-gradient(135deg, #8b1a10, #c62828);
}
/* ป้ายแสดงสถานะ "มีลิงก์แล้ว" แทนปุ่มเพิ่ม */
.link-exists-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0.2rem 0.8rem;
    border-radius: 20px;
    background: #e8f5e9;
    color: #2e7d32;
    font-weight: 600;
    font-size: 0.75rem;
    border: 1px solid #a5d6a7;
}
.link-exists-badge i {
    color: #43a047;
    font-size: 0.7rem;
}
</style>
<form class="year-filter" method="get">
    <label for="filter-fiscal-year"><i class="fas fa-calendar-days" style="color:#8b0000"></i> เลือกปีงบประมาณ</label>
    <select id="filter-fiscal-year" name="fiscal_year_id" onchange="this.form.submit()" required>
        <?php foreach ($years as $year): ?><option value="<?php echo (int)$year['id']; ?>" <?php echo $selectedYearId === (int)$year['id'] ? 'selected' : ''; ?>><?php echo ita_h($year['year_name_th']); ?><?php echo $year['is_active'] ? ' (ปีปัจจุบัน)' : ''; ?></option><?php endforeach; ?>
    </select>
</form>
<div class="card">
    <h2><i class="fas fa-list-check"></i> หัวข้อและลิงก์ทั้งหมด (<?php echo count($structures); ?> หัวข้อ)</h2>
    <?php if (!$structures): ?><div class="empty">ยังไม่มีหัวข้อตัวชี้วัด</div><?php endif; ?>
    <?php foreach ($structures as $structure): ?>
        <?php $structureLinks = $linksByStructure[$structure['id']] ?? []; ?>
        <?php $hasLinks = !empty($structureLinks); ?>
        <div class="item <?php echo $hasLinks ? 'has-links' : ''; ?><?php echo (int)$structure['has_link'] === 0 ? ' heading-item' : ''; ?>">
            <strong><i class="fas <?php echo (int)$structure['has_link'] === 1 ? 'fa-link' : 'fa-heading'; ?>" style="color:<?php echo (int)$structure['has_link'] === 1 ? '#b42318' : '#171b22'; ?>"></i> <?php echo ita_h($structure['item_text']); ?></strong>
            <span class="meta"><?php echo ita_h($structure['category_code'].' / '.$structure['group_code']); ?> | <?php echo (int)$structure['has_link'] === 1 ? 'รองรับลิงก์ URL' : 'หัวข้อ'; ?></span>
            <?php foreach ($structureLinks as $link): ?>
                <div class="link-row"><div><i class="fas fa-arrow-up-right-from-square"></i> <a href="<?php echo ita_h($link['link_url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo ita_h($link['link_label'] ?: $link['link_url']); ?></a><div class="meta"><?php echo ita_h($link['year_name_th']); ?> | <?php echo $link['is_approved'] ? 'อนุมัติแล้ว' : 'รออนุมัติ'; ?></div></div><div class="link-row-actions"><button type="button" class="open-link-edit" data-link-id="<?php echo (int)$link['id']; ?>" data-year-id="<?php echo (int)$link['fiscal_year_id']; ?>" title="แก้ไข URL"><i class="fas fa-edit"></i></button><form method="post" onsubmit="return confirm('ต้องการลบลิงก์นี้ใช่หรือไม่')"><input type="hidden" name="action" value="delete_link"><input type="hidden" name="link_id" value="<?php echo (int)$link['id']; ?>"><button class="danger" title="ลบ URL"><i class="fas fa-trash"></i></button></form></div></div>
            <?php endforeach; ?>
            <?php if ((int)$structure['has_link'] === 1): ?>
                <div class="heading-actions">
                    <?php if ($hasLinks): ?>
                        <!-- เมื่อมีลิงก์แล้ว: แสดงป้าย "มีลิงก์แล้ว" และปุ่มแก้ไข/ลบ (ไม่แสดงปุ่มเพิ่ม) -->
                        <span class="link-exists-badge">
                            <i class="fas fa-check-circle"></i> มีลิงก์แล้ว
                        </span>
                        <span class="link-complete-badge">
                            <i class="fas fa-check-double"></i> ครบถ้วน
                        </span>
                    <?php else: ?>
                        <!-- เมื่อยังไม่มีลิงก์: แสดงปุ่มเพิ่ม URL -->
                        <button type="button" class="btn add-link-btn open-link-modal" data-structure-id="<?php echo (int)$structure['id']; ?>">
                            <i class="fas fa-plus"></i> เพิ่ม URL
                        </button>
                        <span class="meta"><i class="fas fa-circle-exclamation"></i> ยังไม่มีลิงก์</span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
<div class="ita-modal" id="link-modal" role="dialog" aria-modal="true" aria-labelledby="link-modal-title">
    <section class="card ita-modal-panel">
        <button type="button" class="ita-modal-close" id="close-link-modal" aria-label="ปิด"><i class="fas fa-times"></i></button>
        <h2 id="link-modal-title"><i class="fas fa-link"></i> <?php echo $edit ? 'แก้ไข' : 'เพิ่ม'; ?> ลิงก์ URL</h2>
        <form class="form" method="post">
            <input type="hidden" name="action" value="save_link"><input type="hidden" name="link_id" value="<?php echo (int)($edit['id'] ?? 0); ?>">
            <label>หัวข้อตัวชี้วัด<select name="structure_id" id="modal-structure-id" required><option value="">-- เลือกหัวข้อ --</option><?php foreach ($structures as $structure): ?><?php if ((int)$structure['has_link'] !== 1) continue; ?><option value="<?php echo (int)$structure['id']; ?>" <?php echo (($edit['structure_id'] ?? 0) == $structure['id']) ? 'selected' : ''; ?>><?php echo ita_h($structure['category_code'].' / '.$structure['group_code'].' - '.$structure['item_text']); ?></option><?php endforeach; ?></select></label>
            <label>ปีงบประมาณ<select name="fiscal_year_id" required><option value="">-- เลือกปี --</option><?php foreach ($years as $year): ?><option value="<?php echo (int)$year['id']; ?>" <?php echo (($edit['fiscal_year_id'] ?? $selectedYearId) == $year['id']) ? 'selected' : ''; ?>><?php echo ita_h($year['year_name_th']); ?></option><?php endforeach; ?></select></label>
            <label>URL<input type="url" name="link_url" required value="<?php echo ita_h($edit['link_url'] ?? ''); ?>"></label>
            <label>ชื่อแสดงลิงก์<input name="link_label" value="<?php echo ita_h($edit['link_label'] ?? ''); ?>"></label>
            <label>รายละเอียด<textarea name="link_description"><?php echo ita_h($edit['link_description'] ?? ''); ?></textarea></label>
            <label class="check"><input type="checkbox" name="is_approved" <?php echo (($edit['is_approved'] ?? 0) ? 'checked' : ''); ?>> อนุมัติลิงก์</label>
            <button class="btn"><i class="fas fa-save"></i> บันทึกลิงก์</button>
        </form>
    </section>
</div>
<script>
const itaLinkModal = document.getElementById('link-modal');
const itaStructureSelect = document.getElementById('modal-structure-id');
document.querySelectorAll('.open-link-modal').forEach((button) => button.addEventListener('click', () => { itaStructureSelect.value = button.dataset.structureId; itaLinkModal.classList.add('open'); }));
document.querySelectorAll('.open-link-edit').forEach((button) => button.addEventListener('click', () => { window.location.href = '<?php echo BASE_PATH; ?>/page/admin/admin_ita_links.php?edit=' + button.dataset.linkId + '&fiscal_year_id=' + button.dataset.yearId; }));
document.getElementById('close-link-modal').addEventListener('click', () => itaLinkModal.classList.remove('open'));
itaLinkModal.addEventListener('click', (event) => { if (event.target === itaLinkModal) itaLinkModal.classList.remove('open'); });
document.addEventListener('keydown', (event) => { if (event.key === 'Escape') itaLinkModal.classList.remove('open'); });
<?php if ($edit): ?>itaLinkModal.classList.add('open');<?php endif; ?>
</script>
<?php ita_end(); ?>