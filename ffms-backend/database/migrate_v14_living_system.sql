-- =============================================================
-- v14: the living system
--   The system now acts on its own (the Autopilot), prepares work for people to confirm, keeps records flowing
--   between modules, draws fields on the map and keeps a tamper-evident audit trail.
--
--   assistant_actions   now also holds work the Autopilot and photo diagnosis prepared for a whole farm (user_id and
--                       conversation_id are empty for those), grouped into plans, with a reason and an expiry.
--   autopilot_runs      one row per pass of the Autopilot (from the scheduler, the "Run now" button or a page load).
--   autopilot_events    what each pass did: acted, prepared, alerted, or checked and found nothing.
--   irrigation_schedules.postponed_from / auto_note   a watering moved by the weather guard keeps where it came from.
--   equipment.service_interval_hours                  servicing due by hours run, not only by date.
--   pest_disease_reports.item_id / quantity_used      the chemical used comes out of stock.
--   audit_logs.prev_hash / row_hash                   each entry carries the hash of the one before it.
-- Safe to run multiple times (MariaDB). For MySQL 8 use deploy_all.sql, rebuilt by build_deploy_sql.py.
-- =============================================================

ALTER TABLE `assistant_actions`
  MODIFY `user_id` int(11) DEFAULT NULL,
  MODIFY `conversation_id` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `farm_id` int(11) DEFAULT NULL AFTER `message_id`,
  ADD COLUMN IF NOT EXISTS `source` varchar(20) NOT NULL DEFAULT 'sprout' AFTER `farm_id`,
  ADD COLUMN IF NOT EXISTS `plan_id` int(11) DEFAULT NULL AFTER `source`,
  ADD COLUMN IF NOT EXISTS `dedupe_key` varchar(160) DEFAULT NULL AFTER `plan_id`,
  ADD COLUMN IF NOT EXISTS `reason` varchar(600) DEFAULT NULL AFTER `preview`,
  ADD COLUMN IF NOT EXISTS `expires_at` datetime DEFAULT NULL AFTER `created_at`,
  ADD COLUMN IF NOT EXISTS `decided_by` int(11) DEFAULT NULL AFTER `decided_at`;
ALTER TABLE `assistant_actions` ADD INDEX IF NOT EXISTS `idx_aa_farm_status` (`farm_id`, `status`);
ALTER TABLE `assistant_actions` ADD INDEX IF NOT EXISTS `idx_aa_dedupe` (`dedupe_key`);
ALTER TABLE `assistant_actions` ADD INDEX IF NOT EXISTS `idx_aa_plan` (`plan_id`);

CREATE TABLE IF NOT EXISTS `autopilot_runs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `trigger_kind` varchar(20) NOT NULL DEFAULT 'scheduler',
  `triggered_by` int(11) DEFAULT NULL,
  `started_at` datetime NOT NULL DEFAULT current_timestamp(),
  `finished_at` datetime DEFAULT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'running',
  `summary` mediumtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ar_started` (`started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `autopilot_events` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `run_id` int(11) DEFAULT NULL,
  `farm_id` int(11) DEFAULT NULL,
  `job` varchar(40) NOT NULL,
  `kind` varchar(12) NOT NULL DEFAULT 'info',
  `title` varchar(220) NOT NULL,
  `detail` text DEFAULT NULL,
  `ref_type` varchar(30) DEFAULT NULL,
  `ref_id` int(11) DEFAULT NULL,
  `payload` mediumtext DEFAULT NULL,
  `undone_at` datetime DEFAULT NULL,
  `undone_by` int(11) DEFAULT NULL,
  `dedupe_key` varchar(160) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ae_farm_time` (`farm_id`, `created_at`),
  KEY `idx_ae_run` (`run_id`),
  KEY `idx_ae_dedupe` (`dedupe_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `autopilot_events`
  ADD COLUMN IF NOT EXISTS `payload` mediumtext DEFAULT NULL AFTER `ref_id`,
  ADD COLUMN IF NOT EXISTS `undone_at` datetime DEFAULT NULL AFTER `payload`,
  ADD COLUMN IF NOT EXISTS `undone_by` int(11) DEFAULT NULL AFTER `undone_at`;

ALTER TABLE `irrigation_schedules`
  ADD COLUMN IF NOT EXISTS `postponed_from` date DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `auto_note` varchar(255) DEFAULT NULL;

ALTER TABLE `equipment`
  ADD COLUMN IF NOT EXISTS `service_interval_hours` decimal(8,1) DEFAULT NULL AFTER `fuel_type`;

ALTER TABLE `pest_disease_reports`
  ADD COLUMN IF NOT EXISTS `item_id` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `quantity_used` decimal(12,2) DEFAULT NULL;

ALTER TABLE `audit_logs`
  ADD COLUMN IF NOT EXISTS `prev_hash` char(64) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `row_hash` char(64) DEFAULT NULL;

-- The audit trail must keep WHO did something even after that account is deleted, and a deleted account must not
-- rewrite history (with ON DELETE SET NULL it did, which also breaks the hash chain). The user id stays as recorded;
-- the Audit Log page shows a deleted account as "deleted user #id".
ALTER TABLE `audit_logs` DROP FOREIGN KEY IF EXISTS `audit_logs_ibfk_1`;
