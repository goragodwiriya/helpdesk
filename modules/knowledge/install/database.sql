-- ---------------------------------------------------------------------------
-- modules/knowledge/install/database.sql — ตารางของโมดูลคลังความรู้
-- ประกาศที่นี่ที่เดียว ทั้งการติดตั้งใหม่และการปรับรุ่น (ensureTable) อ่านจากไฟล์นี้
--
-- search_topic / search_text คือข้อความที่ Knowledge\Search\Model ปรับรูปแล้ว ใช้ค้นหาเท่านั้น
-- import_key / import_hash มีเฉพาะบทความที่นำเข้าทั้งชุด (Knowledge\Import\Model)
-- utf8mb4_bin: เทียบตัวอักษรตรงตัว สระและวรรณยุกต์ไทยจึงไม่ถูกมองข้าม
-- ---------------------------------------------------------------------------

CREATE TABLE `{prefix}_knowledge` (
`id` int(11) NOT NULL AUTO_INCREMENT,
`category` varchar(10) NOT NULL DEFAULT '',
`topic` varchar(190) NOT NULL,
`keywords` varchar(255) NOT NULL DEFAULT '',
`detail` mediumtext NOT NULL,
`search_topic` text COLLATE utf8mb4_bin NOT NULL,
`search_text` mediumtext COLLATE utf8mb4_bin NOT NULL,
`status` tinyint(1) NOT NULL DEFAULT 0,
`views` int(11) NOT NULL DEFAULT 0,
`helpful` int(11) NOT NULL DEFAULT 0,
`unhelpful` int(11) NOT NULL DEFAULT 0,
`helpdesk_id` int(11) NOT NULL DEFAULT 0,
`member_id` int(11) NOT NULL DEFAULT 0,
`import_key` varchar(100) DEFAULT NULL,
`import_hash` varchar(81) DEFAULT NULL,
`created_at` datetime NOT NULL,
`updated_at` datetime NOT NULL,
PRIMARY KEY (`id`),
UNIQUE KEY `import_key` (`import_key`),
KEY `idx_status_category` (`status`,`category`),
KEY `helpdesk_id` (`helpdesk_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
