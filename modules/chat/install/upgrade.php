<?php
/**
 * modules/chat/install/upgrade.php — ตารางและค่าเริ่มต้นของโมดูลแชต
 *
 * install/upgrade_core.php เรียกไฟล์นี้ให้เอง ตัวแปรที่ใช้ได้
 * $db, $db_config, $prefix, $content, $config
 */
if (!defined('ROOT_PATH')) {
    exit;
}

// นิยามตารางอยู่ที่ modules/chat/install/database.sql ที่เดียว
foreach (['chat', 'chat_message'] as $_table) {
    if (ensureTable($db, $prefix, $prefix.'_'.$_table)) {
        $content[] = '<li class="correct">'.$_table.': สร้างตารางใหม่</li>';
    }
}
// ปิดไว้จนกว่าจะเปิดในหน้าตั้งค่า (Gcms/Config.php ประกาศเป็น null = ยังไม่ได้ปรับรุ่น)
if (!isset($config['chat_enabled'])) {
    $config['chat_enabled'] = 0;
}
