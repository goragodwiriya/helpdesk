<?php
/**
 * modules/knowledge/install/upgrade.php — ตารางและค่าเริ่มต้นของโมดูลคลังความรู้
 *
 * install/upgrade_core.php เรียกไฟล์นี้ให้เอง ตัวแปรที่ใช้ได้
 * $db, $db_config, $prefix, $content, $config
 */
if (!defined('ROOT_PATH')) {
    exit;
}

// นิยามตารางอยู่ที่ modules/knowledge/install/database.sql ที่เดียว
if (ensureTable($db, $prefix, $prefix.'_knowledge')) {
    $content[] = '<li class="correct">knowledge: สร้างตารางใหม่</li>';
    // หมวดหมู่ตั้งต้น ชุดเดียวกับ install/database.sql
    if (!$db->first($prefix.'_category', ['type' => 'knowledge'])) {
        foreach (['1' => 'ทั่วไป', '2' => 'วิธีใช้งาน', '3' => 'แก้ปัญหา'] as $_id => $_topic) {
            $db->insert($prefix.'_category', [
                'type' => 'knowledge',
                'category_id' => (string) $_id,
                'language' => '',
                'topic' => $_topic,
                'color' => null,
                'is_active' => 1
            ]);
        }
        $content[] = '<li class="correct">category: เพิ่มหมวดหมู่ของคลังความรู้</li>';
    }
}
// 7.0.13 นำเข้าบทความทั้งชุด
if (addColumn($db, $prefix.'_knowledge', 'import_key', 'varchar(100) DEFAULT NULL', 'member_id')) {
    $content[] = '<li class="correct">knowledge: เพิ่มคอลัมน์ import_key</li>';
}
if (addColumn($db, $prefix.'_knowledge', 'import_hash', 'varchar(81) DEFAULT NULL', 'import_key')) {
    $content[] = '<li class="correct">knowledge: เพิ่มคอลัมน์ import_hash</li>';
}
if (!$db->indexExists($prefix.'_knowledge', 'import_key')) {
    $db->query('ALTER TABLE `'.$prefix.'_knowledge` ADD UNIQUE KEY `import_key` (`import_key`)');
}
// บอกโมดูลว่าฐานข้อมูลพร้อมแล้ว (Gcms/Config.php ประกาศเป็น null) 2 = มีคอลัมน์ของการนำเข้า
if (!isset($config['knowledge_ready']) || $config['knowledge_ready'] < 2) {
    $config['knowledge_ready'] = 2;
}
