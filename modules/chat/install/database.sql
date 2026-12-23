-- ---------------------------------------------------------------------------
-- modules/chat/install/database.sql — ตารางของโมดูลแชต
-- ประกาศที่นี่ที่เดียว ทั้งการติดตั้งใหม่และการปรับรุ่น (ensureTable) อ่านจากไฟล์นี้
--
-- token คือ SHA-256 ของรหัสลับในคุกกี้ของลูกค้า, visitor คือค่าแทนที่อยู่ IP สำหรับจำกัดจำนวน
-- chat_ai คือจำนวนครั้งที่ใช้ AI ต่อวัน visitor ว่าง = รวมทุกคน
-- ---------------------------------------------------------------------------

CREATE TABLE `{prefix}_chat` (
`id` int(11) NOT NULL AUTO_INCREMENT,
`token` char(64) NOT NULL,
`member_id` int(11) NOT NULL DEFAULT 0,
`name` varchar(100) NOT NULL DEFAULT '',
`email` varchar(190) NOT NULL DEFAULT '',
`status` tinyint(1) NOT NULL DEFAULT 0,
`agent_id` int(11) NOT NULL DEFAULT 0,
`helpdesk_id` int(11) NOT NULL DEFAULT 0,
`visitor` char(32) NOT NULL DEFAULT '',
`customer_last_id` int(11) NOT NULL DEFAULT 0,
`agent_read_id` int(11) NOT NULL DEFAULT 0,
`seen_at` datetime NOT NULL,
`waiting_at` datetime DEFAULT NULL,
`created_at` datetime NOT NULL,
`updated_at` datetime NOT NULL,
PRIMARY KEY (`id`),
UNIQUE KEY `token` (`token`),
KEY `idx_status_updated` (`status`,`updated_at`),
KEY `idx_visitor_created` (`visitor`,`created_at`),
KEY `waiting_at` (`waiting_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `{prefix}_chat_message` (
`id` int(11) NOT NULL AUTO_INCREMENT,
`chat_id` int(11) NOT NULL,
`sender` tinyint(1) NOT NULL DEFAULT 0,
`agent_id` int(11) NOT NULL DEFAULT 0,
`text` text NOT NULL,
`data` text NOT NULL,
`created_at` datetime NOT NULL,
PRIMARY KEY (`id`),
KEY `idx_chat` (`chat_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `{prefix}_chat_ai` (
`day` date NOT NULL,
`visitor` char(32) NOT NULL DEFAULT '',
`used` int(11) NOT NULL DEFAULT 0,
`failed` int(11) NOT NULL DEFAULT 0,
`input_tokens` bigint(20) NOT NULL DEFAULT 0,
`output_tokens` bigint(20) NOT NULL DEFAULT 0,
`error` varchar(30) NOT NULL DEFAULT '',
`busy_until` datetime DEFAULT NULL,
`paused_until` datetime DEFAULT NULL,
PRIMARY KEY (`day`,`visitor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
