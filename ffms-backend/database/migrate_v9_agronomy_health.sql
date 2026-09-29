-- =============================================================
-- FFMS v9 Migration: the remaining "partly built" items
--   seeds and nursery, animal births / deaths / treatments, field scouting sheets,
--   harvest scheduling, produce grading and quality checks.
-- (Mortality analysis, yield comparison, revenue forecast and crop-selection advice are computed from these and
--  existing tables, so they need no tables of their own.)
-- Safe to run multiple times. Run after migrate_v7_spec_gaps.sql.
-- =============================================================

CREATE TABLE IF NOT EXISTS `seed_lots` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `crop_name` varchar(100) NOT NULL,
  `variety` varchar(100) DEFAULT NULL,
  `lot_number` varchar(60) DEFAULT NULL,
  `supplier_id` int(11) DEFAULT NULL,
  `item_id` int(11) DEFAULT NULL,
  `quantity` decimal(10,2) NOT NULL DEFAULT 0.00,
  `unit` varchar(20) NOT NULL DEFAULT 'kg',
  `germination_pct` decimal(5,1) DEFAULT NULL,
  `germination_test_date` date DEFAULT NULL,
  `purchase_date` date DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
  `treatment` varchar(100) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_seed_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `seedling_batches` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `crop_name` varchar(100) NOT NULL,
  `variety` varchar(100) DEFAULT NULL,
  `seed_lot_id` int(11) DEFAULT NULL,
  `sown_date` date NOT NULL,
  `quantity_sown` int(11) NOT NULL,
  `germinated_qty` int(11) DEFAULT NULL,
  `transplant_date` date DEFAULT NULL,
  `transplanted_qty` int(11) DEFAULT NULL,
  `field_id` int(11) DEFAULT NULL,
  `status` enum('sown','hardening','transplanted','failed') NOT NULL DEFAULT 'sown',
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_nursery_farm` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `animal_events` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `animal_id` int(11) DEFAULT NULL,
  `event_type` enum('birth','death','sold') NOT NULL,
  `event_date` date NOT NULL,
  `dam_id` int(11) DEFAULT NULL,
  `sire_id` int(11) DEFAULT NULL,
  `birth_weight_kg` decimal(6,2) DEFAULT NULL,
  `litter_size` int(11) DEFAULT NULL,
  `stillborn` int(11) DEFAULT NULL,
  `cause` enum('disease','injury','predator','old_age','birth_complication','poisoning','theft','slaughter','unknown','other') DEFAULT NULL,
  `details` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_event_farm` (`farm_id`),
  KEY `idx_event_animal` (`animal_id`),
  KEY `idx_event_type_date` (`event_type`,`event_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `animal_treatments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `animal_id` int(11) DEFAULT NULL,
  `species` varchar(100) DEFAULT NULL,
  `condition_name` varchar(150) NOT NULL,
  `symptoms` varchar(255) DEFAULT NULL,
  `treatment` varchar(150) NOT NULL,
  `dose` varchar(80) DEFAULT NULL,
  `route` enum('oral','injection','topical','dip','pour_on','other') NOT NULL DEFAULT 'injection',
  `start_date` date NOT NULL,
  `end_date` date DEFAULT NULL,
  `withdrawal_days` int(11) NOT NULL DEFAULT 0,
  `medicine_item_id` int(11) DEFAULT NULL,
  `quantity_used` decimal(10,2) DEFAULT NULL,
  `vet_name` varchar(100) DEFAULT NULL,
  `outcome` enum('ongoing','recovered','died','culled','chronic') NOT NULL DEFAULT 'ongoing',
  `follow_up_date` date DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_treat_farm` (`farm_id`),
  KEY `idx_treat_animal` (`animal_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `scouting_observations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `field_id` int(11) NOT NULL,
  `crop_id` int(11) DEFAULT NULL,
  `scout_date` date NOT NULL,
  `sample_point` varchar(60) DEFAULT NULL,
  `growth_stage` varchar(60) DEFAULT NULL,
  `category` enum('pest','disease','weed','nutrient','water','other') NOT NULL DEFAULT 'pest',
  `finding` varchar(150) NOT NULL,
  `plants_checked` int(11) NOT NULL DEFAULT 20,
  `plants_affected` int(11) NOT NULL DEFAULT 0,
  `severity` tinyint(4) NOT NULL DEFAULT 0,
  `action` enum('none','monitor','spray','remove','irrigate','fertilise','other') NOT NULL DEFAULT 'monitor',
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_scout_farm` (`farm_id`),
  KEY `idx_scout_field_date` (`field_id`,`scout_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `harvest_plans` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `crop_id` int(11) NOT NULL,
  `planned_start` date NOT NULL,
  `planned_end` date NOT NULL,
  `target_kg` decimal(12,2) NOT NULL,
  `crew_size` int(11) DEFAULT NULL,
  `equipment_id` int(11) DEFAULT NULL,
  `warehouse_id` int(11) DEFAULT NULL,
  `status` enum('planned','in_progress','done','postponed') NOT NULL DEFAULT 'planned',
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_hplan_farm` (`farm_id`),
  KEY `idx_hplan_dates` (`planned_start`,`planned_end`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `quality_checks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `harvest_id` int(11) NOT NULL,
  `check_date` date NOT NULL,
  `grade_a_pct` decimal(5,1) NOT NULL DEFAULT 0.0,
  `grade_b_pct` decimal(5,1) NOT NULL DEFAULT 0.0,
  `grade_c_pct` decimal(5,1) NOT NULL DEFAULT 0.0,
  `reject_pct` decimal(5,1) NOT NULL DEFAULT 0.0,
  `moisture_pct` decimal(4,1) DEFAULT NULL,
  `brix` decimal(4,1) DEFAULT NULL,
  `avg_size_mm` decimal(5,1) DEFAULT NULL,
  `defects` varchar(255) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_qc_farm` (`farm_id`),
  KEY `idx_qc_harvest` (`harvest_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
