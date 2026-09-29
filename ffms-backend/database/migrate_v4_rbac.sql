-- =============================================================
-- FFMS v4 Migration: role-based access, farm-level data isolation
-- Safe to run multiple times.
--
--  * farm_members : which staff (manager/agronomist/worker/accountant) may work on which farm.
--                   Owners are implied by farms.owner_id, admins see everything.
--  * farm_id on customers / suppliers / sales_orders / purchase_orders so their data is per-farm.
--  * employees.user_id links a worker login to their employee record (own tasks / attendance).
--  * audit_logs.details so the audit trail says what happened.
-- =============================================================

CREATE TABLE IF NOT EXISTS `farm_members` (
  `farm_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `added_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`farm_id`,`user_id`),
  KEY `idx_farm_members_user` (`user_id`),
  CONSTRAINT `farm_members_farm_fk` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`) ON DELETE CASCADE,
  CONSTRAINT `farm_members_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `customers`       ADD COLUMN IF NOT EXISTS `farm_id` int(11) DEFAULT NULL;
ALTER TABLE `suppliers`       ADD COLUMN IF NOT EXISTS `farm_id` int(11) DEFAULT NULL;
ALTER TABLE `sales_orders`    ADD COLUMN IF NOT EXISTS `farm_id` int(11) DEFAULT NULL;
ALTER TABLE `purchase_orders` ADD COLUMN IF NOT EXISTS `farm_id` int(11) DEFAULT NULL;
ALTER TABLE `employees`       ADD COLUMN IF NOT EXISTS `user_id` int(11) DEFAULT NULL;
ALTER TABLE `audit_logs`      ADD COLUMN IF NOT EXISTS `details` varchar(255) DEFAULT NULL;

ALTER TABLE `customers`       ADD INDEX IF NOT EXISTS `idx_customers_farm` (`farm_id`);
ALTER TABLE `suppliers`       ADD INDEX IF NOT EXISTS `idx_suppliers_farm` (`farm_id`);
ALTER TABLE `sales_orders`    ADD INDEX IF NOT EXISTS `idx_sales_orders_farm` (`farm_id`);
ALTER TABLE `purchase_orders` ADD INDEX IF NOT EXISTS `idx_purchase_orders_farm` (`farm_id`);
ALTER TABLE `employees`       ADD INDEX IF NOT EXISTS `idx_employees_user` (`user_id`);

-- Backfill existing rows: sales orders take the farm of their harvest, everything else the first farm.
UPDATE `sales_orders` so
  JOIN `harvests` h ON so.harvest_id = h.id
  JOIN `crops` c ON h.crop_id = c.id
  JOIN `fields` f ON c.field_id = f.id
  SET so.farm_id = f.farm_id
  WHERE so.farm_id IS NULL;

UPDATE `sales_orders`    SET `farm_id` = (SELECT MIN(id) FROM `farms`) WHERE `farm_id` IS NULL;
UPDATE `customers`       SET `farm_id` = (SELECT MIN(id) FROM `farms`) WHERE `farm_id` IS NULL;
UPDATE `suppliers`       SET `farm_id` = (SELECT MIN(id) FROM `farms`) WHERE `farm_id` IS NULL;
UPDATE `purchase_orders` SET `farm_id` = (SELECT MIN(id) FROM `farms`) WHERE `farm_id` IS NULL;

-- Staff created before farm assignment existed could see every farm. Keep their access to the
-- farms that exist today so nobody is locked out by this upgrade (admins/owners are unaffected).
INSERT IGNORE INTO `farm_members` (`farm_id`, `user_id`)
  SELECT f.id, u.id FROM `farms` f
  JOIN `users` u ON u.role IN ('manager','agronomist','worker','accountant') AND u.active = 1;
