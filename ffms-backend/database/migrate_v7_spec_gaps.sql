-- =============================================================
-- FFMS v7 Migration: the specification gaps
--   money (invoices, loans, budgets, quotations, stock valuation, dispatch), contracts and markets,
--   machinery (depreciation, allocation, faults, pump readings), livestock feed and production,
--   labour reviews, land-use plans, post-harvest, reminders, soil tests, growth measurements,
--   message outbox (email / SMS), password reset and token revocation.
-- Every table carries farm_id so farm-level data scope (api/scope.php) applies uniformly.
-- Safe to run multiple times.
-- =============================================================

-- ── Money ────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `invoices` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `customer_id` int(11) DEFAULT NULL,
  `sales_order_id` int(11) DEFAULT NULL,
  `invoice_number` varchar(40) NOT NULL,
  `issue_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `amount` decimal(12,2) NOT NULL,
  `status` enum('draft','sent','partial','paid','void') NOT NULL DEFAULT 'sent',
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invoice_number` (`farm_id`,`invoice_number`),
  KEY `idx_inv_farm` (`farm_id`),
  KEY `idx_inv_customer` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `invoice_payments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `invoice_id` int(11) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `paid_date` date NOT NULL,
  `method` enum('cash','mobile_money','bank','cheque','other') NOT NULL DEFAULT 'cash',
  `reference` varchar(80) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_pay_invoice` (`invoice_id`),
  KEY `idx_pay_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `loans` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `lender` varchar(150) NOT NULL,
  `purpose` varchar(255) DEFAULT NULL,
  `principal` decimal(12,2) NOT NULL,
  `interest_rate_pct` decimal(6,2) NOT NULL DEFAULT 0.00,
  `term_months` int(11) NOT NULL DEFAULT 12,
  `start_date` date NOT NULL,
  `status` enum('active','paid_off','defaulted') NOT NULL DEFAULT 'active',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_loan_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `loan_repayments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `loan_id` int(11) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `paid_date` date NOT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_rep_loan` (`loan_id`),
  KEY `idx_rep_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `budgets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL,
  `category` varchar(100) DEFAULT NULL,
  `type` enum('expense','income') NOT NULL DEFAULT 'expense',
  `period_start` date NOT NULL,
  `period_end` date NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_bud_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `quotations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `supplier_id` int(11) NOT NULL,
  `item_description` varchar(255) NOT NULL,
  `quantity` decimal(10,2) NOT NULL DEFAULT 1.00,
  `unit_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `valid_until` date DEFAULT NULL,
  `status` enum('requested','received','accepted','rejected') NOT NULL DEFAULT 'received',
  `notes` varchar(255) DEFAULT NULL,
  `purchase_order_id` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_quo_farm` (`farm_id`),
  KEY `idx_quo_supplier` (`supplier_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- What one unit of each stock item cost, kept apart from inventory_items so only finance roles can see it.
CREATE TABLE IF NOT EXISTS `inventory_costs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `item_id` int(11) NOT NULL,
  `unit_cost` decimal(12,2) NOT NULL DEFAULT 0.00,
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cost_item` (`item_id`),
  KEY `idx_cost_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `finance_transactions` ADD COLUMN IF NOT EXISTS `cost_type` varchar(20) DEFAULT NULL AFTER `category`;

-- ── Contracts and markets ────────────────────────────────────
CREATE TABLE IF NOT EXISTS `market_destinations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL,
  `type` enum('local_market','wholesaler','retailer','processor','export','other') NOT NULL DEFAULT 'local_market',
  `location` varchar(255) DEFAULT NULL,
  `distance_km` decimal(8,1) DEFAULT NULL,
  `transport_cost_per_kg` decimal(8,2) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_dest_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `market_prices` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `crop_name` varchar(100) NOT NULL,
  `destination_id` int(11) DEFAULT NULL,
  `price_per_kg` decimal(10,2) NOT NULL,
  `price_date` date NOT NULL,
  `source` varchar(100) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_mp_farm` (`farm_id`),
  KEY `idx_mp_crop` (`crop_name`,`price_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `contracts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `contract_type` enum('buyer','supplier','contract_farming') NOT NULL DEFAULT 'buyer',
  `title` varchar(150) NOT NULL,
  `customer_id` int(11) DEFAULT NULL,
  `supplier_id` int(11) DEFAULT NULL,
  `crop_name` varchar(100) DEFAULT NULL,
  `quantity_kg` decimal(12,2) DEFAULT NULL,
  `price_per_kg` decimal(10,2) DEFAULT NULL,
  `start_date` date NOT NULL,
  `end_date` date DEFAULT NULL,
  `terms` text DEFAULT NULL,
  `status` enum('draft','active','completed','cancelled') NOT NULL DEFAULT 'active',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_con_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `dispatches` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `customer_id` int(11) DEFAULT NULL,
  `contract_id` int(11) DEFAULT NULL,
  `warehouse_id` int(11) DEFAULT NULL,
  `destination_id` int(11) DEFAULT NULL,
  `crop_name` varchar(100) DEFAULT NULL,
  `quantity_kg` decimal(12,2) NOT NULL,
  `dispatch_date` date NOT NULL,
  `vehicle` varchar(80) DEFAULT NULL,
  `driver` varchar(100) DEFAULT NULL,
  `status` enum('pending','in_transit','delivered','returned') NOT NULL DEFAULT 'pending',
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_dis_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Machinery ────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `equipment_assets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `equipment_id` int(11) NOT NULL,
  `purchase_cost` decimal(12,2) NOT NULL,
  `salvage_value` decimal(12,2) NOT NULL DEFAULT 0.00,
  `useful_life_years` decimal(4,1) NOT NULL DEFAULT 10.0,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_asset_equipment` (`equipment_id`),
  KEY `idx_asset_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `equipment_allocations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `equipment_id` int(11) NOT NULL,
  `field_id` int(11) DEFAULT NULL,
  `employee_id` int(11) DEFAULT NULL,
  `from_date` date NOT NULL,
  `to_date` date DEFAULT NULL,
  `purpose` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_alloc_farm` (`farm_id`),
  KEY `idx_alloc_equipment` (`equipment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `equipment_faults` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `equipment_id` int(11) NOT NULL,
  `reported_date` date NOT NULL,
  `severity` enum('low','medium','high') NOT NULL DEFAULT 'medium',
  `description` varchar(255) NOT NULL,
  `status` enum('open','resolved') NOT NULL DEFAULT 'open',
  `resolved_date` date DEFAULT NULL,
  `reported_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_fault_farm` (`farm_id`),
  KEY `idx_fault_equipment` (`equipment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pump_readings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `equipment_id` int(11) NOT NULL,
  `reading_date` date NOT NULL,
  `flow_lpm` decimal(8,1) DEFAULT NULL,
  `pressure_bar` decimal(6,2) DEFAULT NULL,
  `hours_run` decimal(6,1) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_pump_farm` (`farm_id`),
  KEY `idx_pump_equipment` (`equipment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Livestock ────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `feed_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `animal_id` int(11) DEFAULT NULL,
  `species` varchar(100) DEFAULT NULL,
  `feed_item_id` int(11) DEFAULT NULL,
  `quantity` decimal(10,2) NOT NULL,
  `log_date` date NOT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_feed_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `livestock_production` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `animal_id` int(11) DEFAULT NULL,
  `species` varchar(100) DEFAULT NULL,
  `product` enum('milk','eggs','meat','wool','other') NOT NULL DEFAULT 'milk',
  `quantity` decimal(10,2) NOT NULL,
  `unit` varchar(20) NOT NULL DEFAULT 'litres',
  `log_date` date NOT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_prod_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Labour ───────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `employee_reviews` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `employee_id` int(11) NOT NULL,
  `period_label` varchar(60) NOT NULL,
  `rating` tinyint(4) NOT NULL,
  `notes` varchar(500) DEFAULT NULL,
  `review_date` date NOT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_rev_farm` (`farm_id`),
  KEY `idx_rev_employee` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Land, harvest and planning ───────────────────────────────
CREATE TABLE IF NOT EXISTS `land_use_plans` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `field_id` int(11) NOT NULL,
  `season` varchar(40) NOT NULL,
  `planned_use` enum('crop','pasture','fallow','livestock','other') NOT NULL DEFAULT 'crop',
  `planned_crop` varchar(100) DEFAULT NULL,
  `area_ha` decimal(10,2) DEFAULT NULL,
  `status` enum('planned','active','done') NOT NULL DEFAULT 'planned',
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_plan_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `postharvest_records` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `harvest_id` int(11) NOT NULL,
  `record_date` date NOT NULL,
  `handling` enum('cleaning','sorting','washing','drying','curing','cooling','other') NOT NULL DEFAULT 'sorting',
  `packaging` varchar(80) DEFAULT NULL,
  `units` int(11) DEFAULT NULL,
  `unit_weight_kg` decimal(8,2) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ph_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `reminders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `type` enum('planting','fertilizer','spray','irrigation','vaccination','other') NOT NULL DEFAULT 'other',
  `title` varchar(150) NOT NULL,
  `due_date` date NOT NULL,
  `crop_id` int(11) DEFAULT NULL,
  `field_id` int(11) DEFAULT NULL,
  `repeat_days` int(11) DEFAULT NULL,
  `status` enum('open','done') NOT NULL DEFAULT 'open',
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_rem_farm` (`farm_id`),
  KEY `idx_rem_due` (`due_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `soil_tests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `field_id` int(11) NOT NULL,
  `test_date` date NOT NULL,
  `ph` decimal(4,2) DEFAULT NULL,
  `nitrogen_mgkg` decimal(8,2) DEFAULT NULL,
  `phosphorus_mgkg` decimal(8,2) DEFAULT NULL,
  `potassium_mgkg` decimal(8,2) DEFAULT NULL,
  `organic_matter_pct` decimal(5,2) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_soil_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `crop_measurements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `crop_id` int(11) NOT NULL,
  `measure_date` date NOT NULL,
  `height_cm` decimal(7,1) DEFAULT NULL,
  `leaf_count` int(11) DEFAULT NULL,
  `canopy_pct` decimal(5,1) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_meas_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Delivery of alerts by email / SMS ────────────────────────
ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `notify_email` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `notify_sms` tinyint(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS `message_outbox` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `channel` enum('email','sms') NOT NULL,
  `recipient` varchar(190) NOT NULL,
  `subject` varchar(190) DEFAULT NULL,
  `body` text NOT NULL,
  `status` enum('queued','sent','failed','skipped') NOT NULL DEFAULT 'queued',
  `error` varchar(255) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `sent_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_out_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Password reset and logout revocation ─────────────────────
CREATE TABLE IF NOT EXISTS `password_resets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reset_token` (`token_hash`),
  KEY `idx_reset_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `revoked_tokens` (
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  PRIMARY KEY (`token_hash`),
  KEY `idx_revoked_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
