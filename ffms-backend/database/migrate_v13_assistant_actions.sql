-- =============================================================
-- v13: assistant_actions (Sprout can prepare a change; the person confirms it)
--   Sprout never saves anything by itself. When someone asks it to log a spray, assign a task, record stock use,
--   a harvest or an expense, it writes a proposal here. The proposal is shown as a card with exactly what would
--   happen, and only the person's tap on Confirm runs it (through the same controllers, role checks and farm scope
--   as the normal pages). Cancelled and expired proposals stay here as a record of what was suggested.
-- Safe to run multiple times.
-- =============================================================

CREATE TABLE IF NOT EXISTS `assistant_actions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `conversation_id` int(11) NOT NULL,
  `message_id` int(11) DEFAULT NULL,
  `action` varchar(40) NOT NULL,
  `title` varchar(160) NOT NULL,
  `args` mediumtext NOT NULL,
  `preview` mediumtext NOT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'pending',
  `result` mediumtext DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `decided_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_aa_conversation` (`conversation_id`),
  KEY `idx_aa_user_status` (`user_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
