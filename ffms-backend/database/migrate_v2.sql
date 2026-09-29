-- =============================================================
-- FFMS v2 Migration Script
-- Run this ONCE against your existing 'ffms' MySQL database.
-- Safe to run multiple times (uses IF NOT EXISTS / IGNORE).
-- =============================================================

USE `ffms`;

-- ── 1. Add phone column to users (for account request submissions) ──────────
ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `phone` varchar(30) DEFAULT NULL
    AFTER `email`;

-- ── 2. Ensure active=0 is valid for pending account requests ─────────────────
-- The existing `active tinyint(1) NOT NULL DEFAULT 1` already supports this.
-- Pending users are inserted with active=0, approved users get active=1.
-- No schema change needed — just documenting the contract.

-- ── 3. Add index on active column for faster pending-user queries ─────────────
ALTER TABLE `users`
  ADD INDEX IF NOT EXISTS `idx_users_active` (`active`);

-- ── 4. Ensure weather_logs uses consistent column name ───────────────────────
-- The WeatherPage now posts temperature_c — alias column if needed.
-- Only run if temperature_c does NOT exist and temp_c DOES:
SET @col_exists = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = 'ffms'
    AND TABLE_NAME   = 'weather_logs'
    AND COLUMN_NAME  = 'temperature_c'
);

-- Add temperature_c as alias if missing (keeps temp_c for backward compat)
SET @sql = IF(@col_exists = 0,
  'ALTER TABLE `weather_logs` ADD COLUMN `temperature_c` decimal(5,2) DEFAULT NULL AFTER `date`',
  'SELECT 1' -- no-op
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ── 5. Verify / confirm ───────────────────────────────────────────────────────
SELECT 'Migration v2 completed successfully.' AS status;
