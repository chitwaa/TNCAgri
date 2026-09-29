-- =============================================================
-- FFMS v11 Migration: the AI assistant
--   conversations and messages (kept per person, so they can pick a chat up again and an audit can see what was asked),
--   a cached daily briefing per person, and small administrator settings (AI on/off, whether finance may be shared).
-- Safe to run multiple times.
-- =============================================================

CREATE TABLE IF NOT EXISTS `assistant_conversations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `title` varchar(120) NOT NULL DEFAULT 'New conversation',
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_conv_user` (`user_id`,`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `assistant_messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `conversation_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `role` enum('user','assistant') NOT NULL,
  `content` mediumtext NOT NULL,
  `sources` text DEFAULT NULL,
  `model` varchar(60) DEFAULT NULL,
  `tokens` int(11) DEFAULT NULL,
  `fallback` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_msg_conv` (`conversation_id`,`id`),
  KEY `idx_msg_user_time` (`user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `assistant_briefings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `brief_date` date NOT NULL,
  `content` mediumtext NOT NULL,
  `sources` text DEFAULT NULL,
  `model` varchar(60) DEFAULT NULL,
  `fallback` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_brief_user_day` (`user_id`,`brief_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `app_settings` (
  `k` varchar(60) NOT NULL,
  `v` varchar(500) NOT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `app_settings` (`k`, `v`) VALUES ('ai_enabled', '1'), ('ai_share_finance', '1');
