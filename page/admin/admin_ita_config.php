<?php
require_once __DIR__ . '/admin_ita_common.php';
$message = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $key = trim((string)($_POST['config_key'] ?? ''));
        $value = trim((string)($_POST['config_value'] ?? ''));
        $type = in_array($_POST['config_type'] ?? 'text', ['text', 'number', 'boolean'], true) ? $_POST['config_type'] : 'text';
        $description = trim((string)($_POST['description'] ?? ''));
        if ($key === '') throw new RuntimeException('กรุณาระบุรหัสการตั้งค่า');
        $stmt = $pdo->prepare('INSERT INTO web_ita_system_configs (config_key, config_value, config_type, description) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE config_value=VALUES(config_value), config_type=VALUES(config_type), description=VALUES(description)');
        $stmt->execute([$key, $value, $type, $description ?: null]);
        $message = ita_flash('success', 'บันทึกค่าระบบสำเร็จ');
    } catch (Throwable $e) { $message = ita_flash('error', $e->getMessage()); }
}
$configs = $pdo->query('SELECT * FROM web_ita_system_configs ORDER BY config_key')->fetchAll(PDO::FETCH_ASSOC);
ita_start('ค่าระบบ ITA', 'admin_ita_config.php');
if ($message) echo '<div class="notice '.ita_h($message['type']).'">'.ita_h($message['text']).'</div>';
echo '<section class="grid"><div class="card"><h2>เพิ่มหรือแก้ไขค่าระบบ</h2><form class="form" method="post"><label>รหัสการตั้งค่า<input name="config_key" required></label><label>ค่า<input name="config_value"></label><label>ชนิดข้อมูล<select name="config_type"><option value="text">ข้อความ</option><option value="number">ตัวเลข</option><option value="boolean">Boolean</option></select></label><label>คำอธิบาย<textarea name="description"></textarea></label><button class="btn">บันทึกค่าระบบ</button></form></div><div class="card"><h2>รายการค่าระบบ ('.count($configs).')</h2>';
if (!$configs) echo '<div class="empty">ยังไม่มีข้อมูล</div>'; else foreach ($configs as $config) echo '<div class="item"><strong>'.ita_h($config['config_key']).'</strong><span class="meta">'.ita_h($config['config_value']).' | '.ita_h($config['config_type']).'<br>'.ita_h($config['description'] ?? '').'</span></div>';
echo '</div></section>'; ita_end();
