-- =============================================================
-- FFMS v5 Migration: weather forecast cache + advisor feedback
-- Safe to run multiple times.
-- =============================================================

-- Last forecast fetched for each farm. Served (marked stale) when the weather service is unreachable,
-- so the advisor keeps working through a network outage.
CREATE TABLE IF NOT EXISTS `weather_cache` (
  `farm_id` int(11) NOT NULL,
  `fetched_at` datetime NOT NULL,
  `retry_after` datetime DEFAULT NULL,
  `payload` longtext DEFAULT NULL,
  PRIMARY KEY (`farm_id`),
  CONSTRAINT `weather_cache_farm_fk` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- "Was this advice useful?" — the raw material for evaluating (and later training) the advisor.
CREATE TABLE IF NOT EXISTS `advisor_feedback` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `farm_id` int(11) DEFAULT NULL,
  `rec_id` varchar(120) NOT NULL,
  `rule` varchar(60) NOT NULL,
  `helpful` tinyint(1) NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_advisor_feedback_rule` (`rule`),
  KEY `idx_advisor_feedback_user` (`user_id`),
  CONSTRAINT `advisor_feedback_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `weather_logs` ADD INDEX IF NOT EXISTS `idx_weather_logs_farm_date` (`farm_id`, `date`, `source`);
