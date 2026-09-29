-- =============================================================
-- FFMS v6 Migration: farm boundary (drawn on a map)
-- Safe to run multiple times.
-- =============================================================

-- The farm outline as a JSON list of [latitude, longitude] points, e.g. [[-15.41,28.28],[-15.41,28.29],[-15.42,28.29]].
-- The centre point (latitude/longitude) and the area are derived from it by the map picker.
ALTER TABLE `farms` ADD COLUMN IF NOT EXISTS `boundary` mediumtext DEFAULT NULL AFTER `longitude`;
