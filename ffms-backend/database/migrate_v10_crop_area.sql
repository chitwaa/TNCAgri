-- =============================================================
-- FFMS v10 Migration: the area a crop actually covers
-- A field often carries more than one crop (or only part of it is planted), so yields per hectare, expected yield and
-- expected revenue need the planted area, not the size of the whole field. Blank means "the whole field".
-- Safe to run multiple times.
-- =============================================================
ALTER TABLE `crops` ADD COLUMN IF NOT EXISTS `area_ha` decimal(10,2) DEFAULT NULL AFTER `planting_density`;
