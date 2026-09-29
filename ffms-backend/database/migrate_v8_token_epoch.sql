-- =============================================================
-- FFMS v8 Migration: sessions can be ended
--   token_epoch: any login token issued before this moment is rejected (set on password change / reset).
--   Run after migrate_v7_spec_gaps.sql (which creates revoked_tokens and password_resets).
-- Safe to run multiple times.
-- =============================================================
ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `token_epoch` datetime DEFAULT NULL;
