-- =============================================================
-- v12: photos (photo diagnosis of pests and diseases)
--   Every photo a person sends for diagnosis is kept with what the AI said, so the report it leads to has evidence,
--   and an agronomist can look again later. Files live in api/uploads/photos (web-blocked), never in the database.
-- Safe to run multiple times.
-- =============================================================

CREATE TABLE IF NOT EXISTS `photos` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `field_id` int(11) DEFAULT NULL,
  `animal_id` int(11) DEFAULT NULL,
  `user_id` int(11) NOT NULL,
  `purpose` varchar(30) NOT NULL DEFAULT 'diagnosis',
  `file` varchar(80) NOT NULL,
  `bytes` int(11) NOT NULL DEFAULT 0,
  `analysis` mediumtext DEFAULT NULL,
  `model` varchar(60) DEFAULT NULL,
  `suggested_name` varchar(150) DEFAULT NULL,
  `confidence` varchar(10) DEFAULT NULL,
  `report_id` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_photos_farm` (`farm_id`,`created_at`),
  KEY `idx_photos_report` (`report_id`),
  KEY `idx_photos_user_time` (`user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
