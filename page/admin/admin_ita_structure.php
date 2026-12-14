<?php
require_once __DIR__ . '/admin_ita_common.php';

$message = null;
$editStructureId = (int)($_GET['edit'] ?? 0);
$editStructure = null;

if ($editStructureId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM web_ita_structure WHERE id = ?');
    $stmt->execute([$editStructureId]);
    $editStructure = $stmt->fetch(PDO::FETCH_ASSOC);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action = $_POST['action'] ?? '';
        if ($action === 'save_structure') {
            $id = (int)($_POST['structure_id'] ?? 0);
            $values = [
                trim((string)($_POST['category_code'] ?? '')),
                trim((string)($_POST['category_name'] ?? '')),
                trim((string)($_POST['group_code'] ?? '')),
                trim((string)($_POST['group_name'] ?? '')),
                trim((string)($_POST['item_code'] ?? '')) ?: null,
                trim((string)($_POST['item_text'] ?? '')),
                (int)($_POST['item_level'] ?? 1),
                trim((string)($_POST['parent_item_code'] ?? '')) ?: null,
                (int)($_POST['display_order'] ?? 0),
                isset($_POST['is_active']) ? 1 : 0,
            ];
            if ($values[0] === '' || $values[1] === '' || $values[2] === '' || $values[3] === '' || $values[5] === '') {
                throw new RuntimeException('กรุณากรอกข้อมูลโครงสร้างให้ครบ');
            }
            if ($id > 0) {
                $stmt = $pdo->prepare('UPDATE web_ita_structure SET category_code=?, category_name=?, group_code=?, group_name=?, item_code=?, item_text=?, item_level=?, parent_item_code=?, display_order=?, is_active=? WHERE id=?');
                $stmt->execute(array_merge($values, [$id]));
            } else {
                $stmt = $pdo->prepare('INSERT INTO web_ita_structure (category_code, category_name, group_code, group_name, item_code, item_text, item_level, parent_item_code, display_order, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->execute($values);
            }
            $message = ita_flash('success', 'บันทึกโครงสร้าง ITA สำเร็จ');
        } elseif ($action === 'delete_structure') {
            $id = (int)($_POST['structure_id'] ?? 0);
            if ($id > 0) {
                // ตรวจสอบว่ามีการใช้งานในตารางอื่นหรือไม่ (เฉพาะ web_ita_links)
                $check = $pdo->prepare('SELECT COUNT(*) FROM web_ita_links WHERE structure_id = ?');
                $check->execute([$id]);
                if ((int)$check->fetchColumn() > 0) {
                    throw new RuntimeException('ไม่สามารถลบหัวข้อที่มีลิงก์อยู่ในระบบได้ กรุณาลบลิงก์ที่เกี่ยวข้องก่อน');
                }
                $pdo->prepare('DELETE FROM web_ita_structure WHERE id = ?')->execute([$id]);
                $message = ita_flash('success', 'ลบหัวข้อ ITA สำเร็จ');
            }
        }
    } catch (Throwable $e) {
        $message = ita_flash('error', $e->getMessage());
    }
}

// ดึงข้อมูลโครงสร้างทั้งหมด
$rows = ita_structures($pdo);
$categories = [];
foreach ($rows as $row) {
    $categories[$row['category_code']][] = $row;
}

ita_start('จัดการโครงสร้าง ITA', 'admin_ita_structure.php');
if ($message) echo '<div class="notice ' . ita_h($message['type']) . '"><i class="fas fa-' . ($message['type'] === 'success' ? 'check-circle' : 'exclamation-circle') . '"></i> ' . ita_h($message['text']) . '</div>';
?>
<style>
/* ============================================================
   CSS – จัดการโครงสร้าง ITA (เฉพาะโครงสร้าง ไม่มีลิงก์)
   ============================================================ */

.structure-list .item {
    background: #fff;
    border-color: #dfe5ec;
}
.structure-list .item:hover {
    box-shadow: 0 4px 16px rgba(0,0,0,0.06);
}
.structure-list .item.heading-item {
    background: #fff;
    border-color: #d9dee6;
}
.structure-list .heading-text {
    display: block;
    color: #111827;
    font-size: 1.18rem;
    font-weight: 800;
    line-height: 1.65;
}
.structure-list .heading-item {
    border-left: 5px solid #20252d;
    background: linear-gradient(135deg, #fff, #f4f6f8);
}
.structure-list .sub-item {
    border-left: 3px solid #6c7a8a;
    margin-left: 2rem;
    background: #fafbfc;
}
.structure-list .sub-item .heading-text {
    font-size: 1rem;
    font-weight: 600;
    color: #2c3e50;
}
.structure-list .item .actions {
    display: flex;
    gap: 6px;
    flex-shrink: 0;
}
.structure-list .item .actions a,
.structure-list .item .actions button {
    border: 0;
    border-radius: 7px;
    padding: 6px 10px;
    color: #fff;
    background: #1565c0;
    cursor: pointer;
    text-decoration: none;
    font-size: 0.85rem;
    transition: 0.2s;
}
.structure-list .item .actions a:hover,
.structure-list .item .actions button:hover {
    opacity: 0.85;
    transform: translateY(-1px);
}
.structure-list .item .actions .danger {
    background: #c62828;
}
.structure-list .item .actions .danger:hover {
    background: #b71c1c;
}
.structure-list .item .meta {
    font-size: 0.8rem;
    color: #6c7a8a;
}
.structure-list .item .meta i {
    margin-right: 4px;
}
.structure-list .item .status-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 0.15rem 0.6rem;
    border-radius: 12px;
    font-size: 0.65rem;
    font-weight: 600;
}
.structure-list .item .status-badge.active {
    background: #e8f5e9;
    color: #2e7d32;
}
.structure-list .item .status-badge.inactive {
    background: #fce4ec;
    color: #c62828;
}
.structure-list .item .has-link-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 0.15rem 0.6rem;
    border-radius: 12px;
    font-size: 0.65rem;
    font-weight: 600;
    background: #fff3e0;
    color: #e65100;
}
.structure-list .item .has-link-badge.yes {
    background: #e8f5e9;
    color: #2e7d32;
}
.structure-list .item .has-link-badge.no {
    background: #f5f5f5;
    color: #757575;
}

/* ประเภทหัวข้อ */
.item-type-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    border-radius: 6px;
    margin-right: 8px;
    font-size: 0.8rem;
}
.item-type-icon.heading {
    background: #e8eaf6;
    color: #1a237e;
}
.item-type-icon.link {
    background: #fce4ec;
    color: #b42318;
}

/* Form */
.form .form-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
}
.form .form-row label {
    display: block;
}
.form .form-row label input,
.form .form-row label select {
    width: 100%;
}
@media (max-width: 650px) {
    .form .form-row {
        grid-template-columns: 1fr;
    }
}
</style>

<section class="grid">
    <!-- ===== ส่วนเพิ่ม/แก้ไขโครงสร้าง ===== -->
    <div class="card">
        <h2>
            <i class="fas <?php echo $editStructure ? 'fa-edit' : 'fa-plus-circle'; ?>"></i>
            <?php echo $editStructure ? 'แก้ไข' : 'เพิ่ม'; ?> โครงสร้าง
        </h2>
        <form class="form" method="post">
            <input type="hidden" name="action" value="save_structure">
            <input type="hidden" name="structure_id" value="<?php echo (int)($editStructure['id'] ?? 0); ?>">

            <div class="form-row">
                <label>
                    รหัสหมวดหมู่ (Category Code)
                    <input name="category_code" required value="<?php echo ita_h($editStructure['category_code'] ?? ''); ?>" placeholder="เช่น A, B, C">
                </label>
                <label>
                    ชื่อหมวดหมู่ (Category Name)
                    <input name="category_name" required value="<?php echo ita_h($editStructure['category_name'] ?? ''); ?>" placeholder="ชื่อหมวดหมู่">
                </label>
            </div>

            <div class="form-row">
                <label>
                    รหัสกลุ่ม (Group Code)
                    <input name="group_code" required value="<?php echo ita_h($editStructure['group_code'] ?? ''); ?>" placeholder="เช่น MOIT1, MOIT2">
                </label>
                <label>
                    ชื่อกลุ่ม (Group Name)
                    <input name="group_name" required value="<?php echo ita_h($editStructure['group_name'] ?? ''); ?>" placeholder="ชื่อกลุ่ม">
                </label>
            </div>

            <div class="form-row">
                <label>
                    รหัสรายการ (Item Code)
                    <input name="item_code" value="<?php echo ita_h($editStructure['item_code'] ?? ''); ?>" placeholder="รหัสรายการย่อย (ถ้ามี)">
                </label>
                <label>
                    ระดับ (Level)
                    <input name="item_level" type="number" min="1" value="<?php echo (int)($editStructure['item_level'] ?? 1); ?>">
                </label>
            </div>

            <label>
                หัวข้อรายการ (Item Text)
                <textarea name="item_text" required rows="2"><?php echo ita_h($editStructure['item_text'] ?? ''); ?></textarea>
            </label>

            <div class="form-row">
                <label>
                    รหัสรายการแม่ (Parent Item Code)
                    <input name="parent_item_code" value="<?php echo ita_h($editStructure['parent_item_code'] ?? ''); ?>" placeholder="รหัสรายการหลัก (ถ้ามี)">
                </label>
                <label>
                    ลำดับแสดงผล (Display Order)
                    <input name="display_order" type="number" value="<?php echo (int)($editStructure['display_order'] ?? 0); ?>">
                </label>
            </div>

            <div style="display:flex;gap:1.5rem;flex-wrap:wrap;margin-top:0.5rem;">
                <label class="check">
                    <input type="checkbox" name="has_link" <?php echo (($editStructure['has_link'] ?? 0) ? 'checked' : ''); ?>>
                    <span style="color:#b42318;font-weight:600;">รองรับลิงก์ URL</span>
                    <small style="display:block;color:#6c7a8a;font-weight:400;">(หัวข้อนี้สามารถเพิ่มลิงก์เอกสารได้)</small>
                </label>
                <label class="check">
                    <input type="checkbox" name="is_active" <?php echo (($editStructure['is_active'] ?? 1) ? 'checked' : ''); ?>>
                    <span style="font-weight:600;">เปิดใช้งาน</span>
                    <small style="display:block;color:#6c7a8a;font-weight:400;">(แสดงในหน้าเว็บไซต์)</small>
                </label>
            </div>

            <button class="btn" style="margin-top:0.8rem;">
                <i class="fas fa-save"></i> บันทึกโครงสร้าง
            </button>
            <?php if ($editStructure): ?>
                <a href="<?php echo BASE_PATH; ?>/page/admin/admin_ita_structure.php" class="btn" style="background:#6c7a8a;text-decoration:none;display:inline-block;padding:0.6rem 1.2rem;border-radius:8px;color:#fff;font-weight:600;margin-left:0.5rem;">
                    <i class="fas fa-times"></i> ยกเลิก
                </a>
            <?php endif; ?>
        </form>
    </div>

    <!-- ===== รายการโครงสร้างทั้งหมด ===== -->
    <div class="card structure-list">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.5rem;margin-bottom:1rem;">
            <h2 style="margin:0;">
                <i class="fas fa-list-check"></i> รายการโครงสร้าง
                <span style="font-size:0.8rem;font-weight:400;color:#6c7a8a;">(<?php echo count($rows); ?> รายการ)</span>
            </h2>
            <span style="font-size:0.8rem;color:#6c7a8a;">
                <i class="fas fa-info-circle"></i> จัดการเฉพาะโครงสร้างหัวข้อเท่านั้น
            </span>
        </div>

        <?php if (!$rows): ?>
            <div class="empty">
                <i class="fas fa-sitemap" style="font-size:2rem;color:#b0c4d8;display:block;margin-bottom:0.5rem;"></i>
                ยังไม่มีข้อมูลโครงสร้าง
                <span style="display:block;font-size:0.85rem;color:#8a9aa8;">กรุณาเพิ่มโครงสร้างหัวข้อแรก</span>
            </div>
        <?php else: ?>
            <?php foreach ($categories as $cat_code => $cat_items): ?>
                <div style="margin-top:0.5rem;padding:0.3rem 0.5rem;background:#f0f2f5;border-radius:6px;font-weight:700;color:#1a237e;font-size:0.85rem;">
                    <i class="fas fa-folder"></i> หมวด <?php echo ita_h($cat_code); ?> - <?php echo ita_h($cat_items[0]['category_name'] ?? ''); ?>
                </div>
                <?php foreach ($cat_items as $row): ?>
                    <?php 
                        $supportsLinks = (int)$row['has_link'] === 1;
                        $isActive = (int)$row['is_active'] === 1;
                        $isHeading = empty($row['item_code']) || (int)$row['item_level'] === 1;
                    ?>
                    <div class="item <?php echo $isHeading ? 'heading-item' : 'sub-item'; ?>">
                        <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:0.5rem;width:100%;">
                            <div style="flex:1;min-width:150px;">
                                <div style="display:flex;align-items:center;flex-wrap:wrap;gap:6px;">
                                    <span class="item-type-icon <?php echo $supportsLinks ? 'link' : 'heading'; ?>">
                                        <i class="fas <?php echo $supportsLinks ? 'fa-link' : 'fa-heading'; ?>"></i>
                                    </span>
                                    <strong class="heading-text" style="<?php echo !$isHeading ? 'font-size:0.95rem;font-weight:600;' : ''; ?>">
                                        <?php echo ita_h($row['item_text']); ?>
                                    </strong>
                                </div>
                                <div style="display:flex;flex-wrap:wrap;gap:0.3rem 0.8rem;margin-top:0.2rem;">
                                    <span class="meta">
                                        <i class="fas fa-tag"></i> <?php echo ita_h($row['category_code'] . ' / ' . $row['group_code']); ?>
                                        <?php if (!empty($row['item_code'])): ?>
                                            | <i class="fas fa-code"></i> <?php echo ita_h($row['item_code']); ?>
                                        <?php endif; ?>
                                    </span>
                                    <span class="meta">
                                        <i class="fas fa-layer-group"></i> ระดับ <?php echo (int)$row['item_level']; ?>
                                        <?php if (!empty($row['parent_item_code'])): ?>
                                            | แม่: <?php echo ita_h($row['parent_item_code']); ?>
                                        <?php endif; ?>
                                    </span>
                                    <span class="meta">
                                        <i class="fas fa-sort-numeric-down"></i> ลำดับ <?php echo (int)$row['display_order']; ?>
                                    </span>
                                </div>
                            </div>
                            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:0.5rem;flex-shrink:0;">
                                <span class="status-badge <?php echo $isActive ? 'active' : 'inactive'; ?>">
                                    <i class="fas <?php echo $isActive ? 'fa-circle' : 'fa-circle'; ?>"></i>
                                    <?php echo $isActive ? 'ใช้งาน' : 'ปิดใช้งาน'; ?>
                                </span>
                                <span class="has-link-badge <?php echo $supportsLinks ? 'yes' : 'no'; ?>">
                                    <i class="fas <?php echo $supportsLinks ? 'fa-link' : 'fa-times'; ?>"></i>
                                    <?php echo $supportsLinks ? 'รองรับลิงก์' : 'ไม่รองรับลิงก์'; ?>
                                </span>
                                <div class="actions">
                                    <a href="<?php echo BASE_PATH; ?>/page/admin/admin_ita_structure.php?edit=<?php echo (int)$row['id']; ?>" title="แก้ไขโครงสร้าง">
                                        <i class="fas fa-edit"></i>
                                    </a>
                                    <?php if (!$supportsLinks || empty($linksByStructure[$row['id']])): ?>
                                        <form method="post" style="display:inline" onsubmit="return confirm('ต้องการลบหัวข้อนี้ใช่หรือไม่? หากมีลิงก์ในระบบจะไม่สามารถลบได้')">
                                            <input type="hidden" name="action" value="delete_structure">
                                            <input type="hidden" name="structure_id" value="<?php echo (int)$row['id']; ?>">
                                            <button class="danger" title="ลบหัวข้อ">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <button class="danger" style="opacity:0.5;cursor:not-allowed;" title="ไม่สามารถลบได้หากมีลิงก์ในระบบ">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>

<?php ita_end(); ?>