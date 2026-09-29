-- ==================== schema_mysql_utf8.sql ====================
-- MariaDB dump 10.19  Distrib 10.4.32-MariaDB, for Win64 (AMD64)
--
-- Host: localhost    Database: ffms
-- ------------------------------------------------------
-- Server version	10.4.32-MariaDB

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Table structure for table `animal_breeding`
--

DROP TABLE IF EXISTS `animal_breeding`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `animal_breeding` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `animal_id` int(11) NOT NULL,
  `date` date NOT NULL,
  `type` varchar(100) DEFAULT NULL,
  `outcome` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `animal_id` (`animal_id`),
  CONSTRAINT `animal_breeding_ibfk_1` FOREIGN KEY (`animal_id`) REFERENCES `animals` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `animal_vaccinations`
--

DROP TABLE IF EXISTS `animal_vaccinations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `animal_vaccinations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `animal_id` int(11) NOT NULL,
  `vaccine_name` varchar(150) NOT NULL,
  `date` date NOT NULL,
  `next_due_date` date DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `animal_id` (`animal_id`),
  CONSTRAINT `animal_vaccinations_ibfk_1` FOREIGN KEY (`animal_id`) REFERENCES `animals` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `animal_weights`
--

DROP TABLE IF EXISTS `animal_weights`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `animal_weights` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `animal_id` int(11) NOT NULL,
  `date` date NOT NULL,
  `weight_kg` decimal(8,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `animal_id` (`animal_id`),
  CONSTRAINT `animal_weights_ibfk_1` FOREIGN KEY (`animal_id`) REFERENCES `animals` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `animals`
--

DROP TABLE IF EXISTS `animals`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `animals` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `tag_number` varchar(50) NOT NULL,
  `species` varchar(100) NOT NULL,
  `breed` varchar(100) DEFAULT NULL,
  `dob` date DEFAULT NULL,
  `sex` enum('male','female') DEFAULT NULL,
  `status` enum('alive','sold','dead') NOT NULL DEFAULT 'alive',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_farm_tag` (`farm_id`,`tag_number`),
  KEY `idx_animals_farm` (`farm_id`),
  CONSTRAINT `animals_ibfk_1` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `audit_logs`
--

DROP TABLE IF EXISTS `audit_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `audit_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `resource_id` int(11) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `timestamp` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_audit_logs_user` (`user_id`),
  CONSTRAINT `audit_logs_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `crop_activities`
--

DROP TABLE IF EXISTS `crop_activities`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `crop_activities` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `crop_id` int(11) NOT NULL,
  `type` enum('fertilizer','spray','weeding','other') NOT NULL,
  `date` date NOT NULL,
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `crop_id` (`crop_id`),
  CONSTRAINT `crop_activities_ibfk_1` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `crops`
--

DROP TABLE IF EXISTS `crops`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `crops` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `field_id` int(11) NOT NULL,
  `crop_name` varchar(100) NOT NULL,
  `variety` varchar(100) DEFAULT NULL,
  `planting_date` date DEFAULT NULL,
  `planting_density` varchar(50) DEFAULT NULL,
  `expected_harvest_date` date DEFAULT NULL,
  `actual_harvest_date` date DEFAULT NULL,
  `status` enum('planned','growing','harvested','failed') NOT NULL DEFAULT 'planned',
  `yield_kg` decimal(10,2) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_crops_field` (`field_id`),
  KEY `idx_crops_status` (`status`),
  CONSTRAINT `crops_ibfk_1` FOREIGN KEY (`field_id`) REFERENCES `fields` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `customers`
--

DROP TABLE IF EXISTS `customers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `customers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `location` varchar(255) DEFAULT NULL,
  `type` enum('individual','business') NOT NULL DEFAULT 'individual',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `employee_attendance`
--

DROP TABLE IF EXISTS `employee_attendance`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `employee_attendance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `employee_id` int(11) NOT NULL,
  `date` date NOT NULL,
  `status` enum('present','absent','half_day') NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_employee_date` (`employee_id`,`date`),
  CONSTRAINT `employee_attendance_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `employee_tasks`
--

DROP TABLE IF EXISTS `employee_tasks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `employee_tasks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `employee_id` int(11) NOT NULL,
  `date` date NOT NULL,
  `description` varchar(255) NOT NULL,
  `status` enum('pending','done') NOT NULL DEFAULT 'pending',
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`),
  CONSTRAINT `employee_tasks_ibfk_1` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `employees`
--

DROP TABLE IF EXISTS `employees`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `employees` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL,
  `role` varchar(100) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `wage_rate` decimal(10,2) DEFAULT NULL,
  `wage_type` enum('daily','monthly') DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_employees_farm` (`farm_id`),
  CONSTRAINT `employees_ibfk_1` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `equipment`
--

DROP TABLE IF EXISTS `equipment`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `equipment` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL,
  `type` varchar(100) DEFAULT NULL,
  `purchase_date` date DEFAULT NULL,
  `fuel_type` varchar(50) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `farm_id` (`farm_id`),
  CONSTRAINT `equipment_ibfk_1` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `equipment_maintenance`
--

DROP TABLE IF EXISTS `equipment_maintenance`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `equipment_maintenance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `equipment_id` int(11) NOT NULL,
  `date` date NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `cost` decimal(10,2) DEFAULT NULL,
  `next_due_date` date DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `equipment_id` (`equipment_id`),
  CONSTRAINT `equipment_maintenance_ibfk_1` FOREIGN KEY (`equipment_id`) REFERENCES `equipment` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `equipment_usage_logs`
--

DROP TABLE IF EXISTS `equipment_usage_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `equipment_usage_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `equipment_id` int(11) NOT NULL,
  `date` date NOT NULL,
  `hours_used` decimal(6,2) DEFAULT NULL,
  `fuel_consumed_liters` decimal(8,2) DEFAULT NULL,
  `operator_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `equipment_id` (`equipment_id`),
  KEY `operator_id` (`operator_id`),
  CONSTRAINT `equipment_usage_logs_ibfk_1` FOREIGN KEY (`equipment_id`) REFERENCES `equipment` (`id`) ON DELETE CASCADE,
  CONSTRAINT `equipment_usage_logs_ibfk_2` FOREIGN KEY (`operator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `farms`
--

DROP TABLE IF EXISTS `farms`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `farms` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `location` varchar(255) DEFAULT NULL,
  `latitude` decimal(9,6) DEFAULT NULL,
  `longitude` decimal(9,6) DEFAULT NULL,
  `owner_id` int(11) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `owner_id` (`owner_id`),
  CONSTRAINT `farms_ibfk_1` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `fields`
--

DROP TABLE IF EXISTS `fields`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `fields` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `size_hectares` decimal(10,2) NOT NULL,
  `soil_type` varchar(100) DEFAULT NULL,
  `boundary_geojson` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`boundary_geojson`)),
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_fields_farm` (`farm_id`),
  CONSTRAINT `fields_ibfk_1` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `finance_transactions`
--

DROP TABLE IF EXISTS `finance_transactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `finance_transactions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `type` enum('income','expense') NOT NULL,
  `category` varchar(100) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `currency` varchar(10) NOT NULL DEFAULT 'ZMW',
  `description` varchar(255) DEFAULT NULL,
  `crop_id` int(11) DEFAULT NULL,
  `date` date NOT NULL,
  `created_by` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `crop_id` (`crop_id`),
  KEY `created_by` (`created_by`),
  KEY `idx_finance_farm_date` (`farm_id`,`date`),
  CONSTRAINT `finance_transactions_ibfk_1` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`) ON DELETE CASCADE,
  CONSTRAINT `finance_transactions_ibfk_2` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`) ON DELETE SET NULL,
  CONSTRAINT `finance_transactions_ibfk_3` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `harvests`
--

DROP TABLE IF EXISTS `harvests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `harvests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `crop_id` int(11) NOT NULL,
  `harvest_date` date NOT NULL,
  `quantity_kg` decimal(10,2) NOT NULL,
  `grade` varchar(50) DEFAULT NULL,
  `losses_kg` decimal(10,2) DEFAULT 0.00,
  `storage_location` varchar(150) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `crop_id` (`crop_id`),
  CONSTRAINT `harvests_ibfk_1` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `inventory_items`
--

DROP TABLE IF EXISTS `inventory_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `inventory_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `item_name` varchar(150) NOT NULL,
  `category` enum('seed','fertilizer','chemical','feed','veterinary','fuel','tool','other') NOT NULL,
  `quantity` decimal(10,2) NOT NULL DEFAULT 0.00,
  `unit` varchar(30) NOT NULL,
  `reorder_level` decimal(10,2) NOT NULL DEFAULT 0.00,
  `expiry_date` date DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_inventory_farm` (`farm_id`),
  CONSTRAINT `inventory_items_ibfk_1` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `irrigation_schedules`
--

DROP TABLE IF EXISTS `irrigation_schedules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `irrigation_schedules` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `system_id` int(11) NOT NULL,
  `scheduled_date` date NOT NULL,
  `duration_minutes` int(11) DEFAULT NULL,
  `water_used_liters` decimal(10,2) DEFAULT NULL,
  `cost` decimal(10,2) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `system_id` (`system_id`),
  CONSTRAINT `irrigation_schedules_ibfk_1` FOREIGN KEY (`system_id`) REFERENCES `irrigation_systems` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `irrigation_systems`
--

DROP TABLE IF EXISTS `irrigation_systems`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `irrigation_systems` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `field_id` int(11) NOT NULL,
  `type` enum('drip','sprinkler','flood','other') NOT NULL,
  `water_source` varchar(100) DEFAULT NULL,
  `status` enum('active','inactive','maintenance') NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `field_id` (`field_id`),
  CONSTRAINT `irrigation_systems_ibfk_1` FOREIGN KEY (`field_id`) REFERENCES `fields` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `notifications`
--

DROP TABLE IF EXISTS `notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `type` varchar(50) NOT NULL,
  `message` varchar(255) NOT NULL,
  `read_flag` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_notifications_user` (`user_id`,`read_flag`),
  CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pest_disease_reports`
--

DROP TABLE IF EXISTS `pest_disease_reports`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pest_disease_reports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `field_id` int(11) DEFAULT NULL,
  `animal_id` int(11) DEFAULT NULL,
  `type` enum('pest','disease') NOT NULL,
  `name` varchar(150) NOT NULL,
  `severity` enum('low','medium','high') NOT NULL DEFAULT 'medium',
  `date` date NOT NULL,
  `control_measure` varchar(255) DEFAULT NULL,
  `resolved` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `field_id` (`field_id`),
  KEY `animal_id` (`animal_id`),
  CONSTRAINT `pest_disease_reports_ibfk_1` FOREIGN KEY (`field_id`) REFERENCES `fields` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pest_disease_reports_ibfk_2` FOREIGN KEY (`animal_id`) REFERENCES `animals` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_report_target` CHECK (`field_id` is not null or `animal_id` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `purchase_orders`
--

DROP TABLE IF EXISTS `purchase_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `purchase_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `supplier_id` int(11) NOT NULL,
  `item_description` varchar(255) NOT NULL,
  `quantity` decimal(10,2) NOT NULL,
  `unit_cost` decimal(10,2) NOT NULL,
  `total` decimal(12,2) GENERATED ALWAYS AS (`quantity` * `unit_cost`) STORED,
  `status` enum('pending','received','paid') NOT NULL DEFAULT 'pending',
  `order_date` date NOT NULL,
  PRIMARY KEY (`id`),
  KEY `supplier_id` (`supplier_id`),
  CONSTRAINT `purchase_orders_ibfk_1` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `sales_orders`
--

DROP TABLE IF EXISTS `sales_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `sales_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) NOT NULL,
  `harvest_id` int(11) DEFAULT NULL,
  `quantity_kg` decimal(10,2) NOT NULL,
  `unit_price` decimal(10,2) NOT NULL,
  `total` decimal(12,2) GENERATED ALWAYS AS (`quantity_kg` * `unit_price`) STORED,
  `status` enum('pending','paid','delivered') NOT NULL DEFAULT 'pending',
  `order_date` date NOT NULL,
  PRIMARY KEY (`id`),
  KEY `customer_id` (`customer_id`),
  KEY `harvest_id` (`harvest_id`),
  CONSTRAINT `sales_orders_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `sales_orders_ibfk_2` FOREIGN KEY (`harvest_id`) REFERENCES `harvests` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `stock_movements`
--

DROP TABLE IF EXISTS `stock_movements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `stock_movements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `item_id` int(11) NOT NULL,
  `type` enum('stock_in','stock_out') NOT NULL,
  `quantity` decimal(10,2) NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `date` date NOT NULL,
  `created_by` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `created_by` (`created_by`),
  KEY `idx_stock_movements_item` (`item_id`),
  CONSTRAINT `stock_movements_ibfk_1` FOREIGN KEY (`item_id`) REFERENCES `inventory_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `stock_movements_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suppliers`
--

DROP TABLE IF EXISTS `suppliers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `suppliers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `category` varchar(100) DEFAULT NULL,
  `rating` decimal(2,1) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('admin','farm_owner','manager','agronomist','worker','accountant') NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `warehouse_stock`
--

DROP TABLE IF EXISTS `warehouse_stock`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `warehouse_stock` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `warehouse_id` int(11) NOT NULL,
  `harvest_id` int(11) NOT NULL,
  `quantity_kg` decimal(10,2) NOT NULL,
  `date_in` date NOT NULL,
  `date_out` date DEFAULT NULL,
  `spoilage_kg` decimal(10,2) DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `warehouse_id` (`warehouse_id`),
  KEY `harvest_id` (`harvest_id`),
  CONSTRAINT `warehouse_stock_ibfk_1` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `warehouse_stock_ibfk_2` FOREIGN KEY (`harvest_id`) REFERENCES `harvests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `warehouses`
--

DROP TABLE IF EXISTS `warehouses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `warehouses` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL,
  `capacity_kg` decimal(10,2) DEFAULT NULL,
  `type` enum('dry','cold') NOT NULL DEFAULT 'dry',
  PRIMARY KEY (`id`),
  KEY `farm_id` (`farm_id`),
  CONSTRAINT `warehouses_ibfk_1` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `weather_logs`
--

DROP TABLE IF EXISTS `weather_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `weather_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `date` date NOT NULL,
  `rainfall_mm` decimal(6,2) DEFAULT NULL,
  `temp_c` decimal(5,2) DEFAULT NULL,
  `humidity_pct` decimal(5,2) DEFAULT NULL,
  `source` enum('manual','api') NOT NULL DEFAULT 'manual',
  PRIMARY KEY (`id`),
  KEY `farm_id` (`farm_id`),
  CONSTRAINT `weather_logs_ibfk_1` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-09-01  9:34:41

-- ==================== migrate_v2.sql ====================
-- =============================================================
-- FFMS v2 Migration Script
-- Run this ONCE against your existing 'ffms' MySQL database.
-- Safe to run multiple times (uses IF NOT EXISTS / IGNORE).
-- =============================================================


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

-- ==================== migrate_v3_pest_management.sql ====================
-- =============================================================
-- FFMS v3 Migration: pest & disease treatment tracking + knowledge base
-- Safe to run multiple times.
-- NOTE: the knowledge base is general guidance, not a prescription.
--       Always follow product labels and confirm with a local agronomist or veterinarian.
-- =============================================================

ALTER TABLE `pest_disease_reports`
  ADD COLUMN IF NOT EXISTS `treatment_type` varchar(20) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `treatment_details` varchar(255) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `treatment_date` date DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `treatment_cost` decimal(12,2) NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS `followup_date` date DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `outcome` varchar(20) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `finance_transaction_id` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `created_at` datetime NOT NULL DEFAULT current_timestamp();

CREATE TABLE IF NOT EXISTS `pest_knowledge_base` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `type` enum('pest','disease') NOT NULL,
  `aliases` varchar(255) DEFAULT NULL,
  `affects` varchar(255) DEFAULT NULL,
  `symptoms` text DEFAULT NULL,
  `prevention` text DEFAULT NULL,
  `season` varchar(100) DEFAULT NULL,
  `followup_days` int(11) NOT NULL DEFAULT 5,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pest_kb_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pest_treatments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `kb_id` int(11) NOT NULL,
  `treatment_type` varchar(20) NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `min_severity` enum('low','medium','high') NOT NULL DEFAULT 'low',
  `cost_level` enum('low','medium','high') NOT NULL DEFAULT 'medium',
  `labour_level` enum('low','medium','high') NOT NULL DEFAULT 'medium',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pest_treatment` (`kb_id`,`title`),
  CONSTRAINT `pest_treatments_kb_fk` FOREIGN KEY (`kb_id`) REFERENCES `pest_knowledge_base` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Fall armyworm','pest','Spodoptera frugiperda,FAW,armyworm','Maize, sorghum, millet, rice','Ragged holes and windowing in young leaves, sawdust-like frass in the whorl, small green-brown caterpillars with an inverted Y on the head.','Plant early and together with neighbours, scout 20 plants in a W pattern every week from emergence, remove egg masses, intercrop with legumes such as beans or desmodium, keep the field free of grass weeds.','Rainy season, roughly Nov to Mar',3);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Hand-pick egg masses and young larvae','Crush egg masses and small caterpillars in the early morning. Most effective when fewer than about 1 in 5 plants is infested and the crop is small.','low','low','high' FROM `pest_knowledge_base` WHERE `name`='Fall armyworm';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'organic','Neem seed extract or Bacillus thuringiensis (Bt)','Spray into the whorl in the evening when larvae are active. Repeat after 5 to 7 days. Works best on small larvae.','low','medium','medium' FROM `pest_knowledge_base` WHERE `name`='Fall armyworm';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'chemical','Registered insecticide, rotate modes of action','Use a product registered in Zambia for fall armyworm and apply into the whorl, following the label rate and pre-harvest interval. Rotate active ingredients between sprays to slow resistance.','high','high','medium' FROM `pest_knowledge_base` WHERE `name`='Fall armyworm';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('African armyworm','pest','Spodoptera exempta','Maize, sorghum, millet, pasture grasses','Sudden mass of dark caterpillars that strip leaves overnight, often starting in grassy areas early in the rains.','Watch for early-warning bulletins and moth catches, scout pasture edges and fields after the first heavy rains, and act on small larvae quickly.','Early rainy season, Nov to Jan',2);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Trench and hand-pick at field edges','Dig a trench across the direction of march and collect larvae there. Only practical for small plots.','low','low','high' FROM `pest_knowledge_base` WHERE `name`='African armyworm';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'chemical','Registered insecticide sprayed at first sight','Outbreaks spread within days. Apply a registered insecticide per the label and report the outbreak to your local agricultural office.','medium','high','medium' FROM `pest_knowledge_base` WHERE `name`='African armyworm';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Aphids','pest','Aphis,green aphids,black aphids','Beans, groundnuts, vegetables, brassicas, tobacco','Clusters of tiny insects on shoots and under leaves, curled or yellowing leaves, sticky honeydew and sooty mould.','Avoid over-fertilising with nitrogen, encourage ladybirds and lacewings, use reflective mulch, control weeds that host aphids.','Dry and cool periods, Apr to Sep',5);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Wash off with water or wipe colonies','Spray a strong jet of water or crush colonies on small plants. Repeat every 2 to 3 days.','low','low','medium' FROM `pest_knowledge_base` WHERE `name`='Aphids';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'organic','Soap and neem spray','Mix mild liquid soap with neem oil in water and spray both sides of leaves. Repeat weekly. Avoid spraying at midday.','low','low','medium' FROM `pest_knowledge_base` WHERE `name`='Aphids';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'chemical','Registered aphicide','Use only when colonies keep growing after organic control. Follow the label and protect pollinators by spraying late in the day.','high','medium','low' FROM `pest_knowledge_base` WHERE `name`='Aphids';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Stalk borer','pest','Busseola fusca,Chilo partellus,maize stalk borer','Maize, sorghum, sugarcane','Pinhole windows on young leaves, dead heart (central leaf dies), tunnels inside stalks, broken stems.','Destroy crop residues after harvest, rotate away from cereals, plant early, use push-pull intercropping with desmodium and Napier grass.','Rainy season, Dec to Mar',7);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Remove and destroy infested plants and stubble','Uproot dead-heart plants and burn or deep-bury residues to kill overwintering larvae.','low','low','high' FROM `pest_knowledge_base` WHERE `name`='Stalk borer';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'chemical','Granular or foliar insecticide in the whorl','Apply a registered product to the whorl at 3 to 4 weeks after emergence, per the label.','high','medium','medium' FROM `pest_knowledge_base` WHERE `name`='Stalk borer';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Red spider mite','pest','Tetranychus,spider mite','Tomatoes, beans, vegetables, ornamentals','Fine yellow speckling on leaves, webbing under leaves, leaves turning bronze and dropping in hot dry weather.','Avoid dusty conditions and water stress, keep field edges clean, avoid broad-spectrum insecticides that kill mite predators.','Hot dry season, Sep to Nov',5);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'organic','Water spray and neem or soap solution','Increase humidity and spray the undersides of leaves. Repeat every 5 days for three rounds.','low','low','medium' FROM `pest_knowledge_base` WHERE `name`='Red spider mite';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'chemical','Registered acaricide','Use only when infestation is spreading, per the label, rotating products between sprays.','high','high','low' FROM `pest_knowledge_base` WHERE `name`='Red spider mite';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Maize streak virus','disease','MSV,maize streak','Maize','Narrow broken yellow streaks along the leaf veins, stunted plants, poor cobs. Spread by leafhoppers.','Plant resistant or tolerant varieties, plant early, remove volunteer maize and grass hosts, rogue out infected seedlings.','Rainy season, Dec to Mar',7);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Rogue out infected plants early','Pull and bury plants showing streaks in the first weeks after emergence. There is no cure for infected plants.','low','low','medium' FROM `pest_knowledge_base` WHERE `name`='Maize streak virus';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'chemical','Control leafhoppers on young crop','Seed treatment or a registered insecticide on seedlings reduces spread. It does not cure infected plants.','medium','medium','low' FROM `pest_knowledge_base` WHERE `name`='Maize streak virus';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Grey leaf spot','disease','Cercospora zeae-maydis,GLS','Maize','Rectangular grey-tan lesions running between the leaf veins, starting on lower leaves in warm humid weather.','Rotate with non-cereal crops, bury maize residues, plant tolerant varieties, avoid very dense planting.','Warm humid weather, Jan to Apr',7);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Residue management and rotation','Bury or remove infected residues after harvest and rotate away from maize for a season.','low','low','medium' FROM `pest_knowledge_base` WHERE `name`='Grey leaf spot';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'chemical','Registered fungicide at first lesions','Apply a registered fungicide when lesions appear on leaves below the ear in a susceptible variety, per the label.','high','high','low' FROM `pest_knowledge_base` WHERE `name`='Grey leaf spot';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Early blight','disease','Alternaria solani','Tomatoes, potatoes','Dark brown spots with concentric rings on older leaves, yellow halo, leaves dying from the bottom up.','Rotate with non-solanaceous crops for 2 to 3 years, stake and mulch plants, water at the base, remove infected leaves, avoid overhead irrigation.','Warm wet weather, Nov to Apr',5);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Prune infected lower leaves and mulch','Remove and destroy affected leaves, mulch to stop soil splash and water at the base of plants.','low','low','medium' FROM `pest_knowledge_base` WHERE `name`='Early blight';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'chemical','Registered protectant fungicide','Copper or other registered fungicides applied on a preventive schedule per the label.','medium','medium','low' FROM `pest_knowledge_base` WHERE `name`='Early blight';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Late blight','disease','Phytophthora infestans','Potatoes, tomatoes','Water-soaked dark blotches on leaves that turn brown, white mould underneath in humid weather, rapid collapse of the crop.','Use certified seed, plant resistant varieties, ridge well, avoid overhead irrigation, destroy volunteer plants and cull piles.','Cool wet weather, Dec to Mar',3);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Remove and destroy infected plants','Cut and bury or burn infected foliage immediately to slow spread. Do not compost.','medium','low','high' FROM `pest_knowledge_base` WHERE `name`='Late blight';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'chemical','Registered fungicide on a tight schedule','Late blight spreads fast, so start protectant sprays before symptoms in wet weather, per the label.','high','high','medium' FROM `pest_knowledge_base` WHERE `name`='Late blight';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Cassava mosaic disease','disease','CMD','Cassava','Yellow and green mosaic on leaves, leaf distortion, stunted plants and small tubers. Spread by whiteflies and infected cuttings.','Plant clean cuttings from healthy plants, use tolerant or resistant varieties, rogue infected plants early.','Year round',14);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Rogue infected plants and replant with clean cuttings','Uproot infected plants and replace with cuttings from symptom-free mother plants.','low','low','medium' FROM `pest_knowledge_base` WHERE `name`='Cassava mosaic disease';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Groundnut rosette','disease','Rosette virus','Groundnuts','Stunted bushy plants with yellow or green mottled small leaves. Spread by aphids.','Plant early, plant densely, use resistant varieties, remove infected plants early.','Rainy season, Dec to Feb',7);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Early planting and roguing','Pull infected plants in the first month and keep weeds down to reduce aphid build-up.','low','low','medium' FROM `pest_knowledge_base` WHERE `name`='Groundnut rosette';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Newcastle disease','disease','NCD,fowl pest','Chickens and other poultry','Sudden deaths, greenish diarrhoea, twisted neck, drop in egg production, gasping.','Vaccinate on schedule with a vaccine from a reputable supplier, keep a closed flock, isolate new birds, disinfect housing.','Peaks in dry season',1);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Isolate sick birds and call a vet','There is no cure once birds are sick. Isolate, dispose of dead birds safely and contact the district veterinary office.','low','low','medium' FROM `pest_knowledge_base` WHERE `name`='Newcastle disease';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'chemical','Vaccinate the remaining flock','Vaccinate healthy birds and keep to the recommended booster schedule.','medium','low','medium' FROM `pest_knowledge_base` WHERE `name`='Newcastle disease';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('East Coast fever','disease','ECF,Theileria parva','Cattle','High fever, swollen lymph nodes, laboured breathing, frothy nose discharge. Spread by brown ear ticks.','Regular dipping or spraying, keep records of tick control, buy animals only from known clean herds.','Rainy season, tick peak',1);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'chemical','Veterinary treatment and tick control','Sick animals need prompt treatment by a veterinarian. Increase dipping frequency for the herd.','medium','high','medium' FROM `pest_knowledge_base` WHERE `name`='East Coast fever';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Foot and mouth disease','disease','FMD','Cattle, goats, pigs, sheep','Blisters and erosions on the mouth and feet, drooling, lameness, drop in milk yield.','Vaccinate where campaigns are run, control livestock movement, quarantine new animals for at least 2 weeks.','Year round',1);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Isolate the herd and notify the vet immediately','FMD is a notifiable disease. Stop all animal movement and inform the district veterinary office at once.','low','low','medium' FROM `pest_knowledge_base` WHERE `name`='Foot and mouth disease';
INSERT IGNORE INTO `pest_knowledge_base` (`name`,`type`,`aliases`,`affects`,`symptoms`,`prevention`,`season`,`followup_days`) VALUES ('Ticks','pest','Rhipicephalus,tick infestation','Cattle, goats, sheep','Visible ticks on ears, udder and belly, anaemia, swelling, tick-borne diseases.','Dip or spray on a fixed schedule, rotate acaricide classes, rotate pastures, hand-pick from a few animals.','Rainy season',7);
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'manual','Hand-pick and clean sheds','Remove ticks from ears, udder and belly. Clean and treat cracks where ticks hide.','low','low','high' FROM `pest_knowledge_base` WHERE `name`='Ticks';
INSERT IGNORE INTO `pest_treatments` (`kb_id`,`treatment_type`,`title`,`description`,`min_severity`,`cost_level`,`labour_level`) SELECT id,'chemical','Dip or spray with a registered acaricide','Follow the dilution and dipping interval on the label and rotate acaricide classes.','medium','medium','medium' FROM `pest_knowledge_base` WHERE `name`='Ticks';

-- ==================== migrate_v4_rbac.sql ====================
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

-- ==================== migrate_v5_advisor.sql ====================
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

-- ==================== migrate_v6_farm_boundary.sql ====================
-- =============================================================
-- FFMS v6 Migration: farm boundary (drawn on a map)
-- Safe to run multiple times.
-- =============================================================

-- The farm outline as a JSON list of [latitude, longitude] points, e.g. [[-15.41,28.28],[-15.41,28.29],[-15.42,28.29]].
-- The centre point (latitude/longitude) and the area are derived from it by the map picker.
ALTER TABLE `farms` ADD COLUMN IF NOT EXISTS `boundary` mediumtext DEFAULT NULL AFTER `longitude`;

-- ==================== migrate_v7_spec_gaps.sql ====================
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

-- ==================== migrate_v8_token_epoch.sql ====================
-- =============================================================
-- FFMS v8 Migration: sessions can be ended
--   token_epoch: any login token issued before this moment is rejected (set on password change / reset).
--   Run after migrate_v7_spec_gaps.sql (which creates revoked_tokens and password_resets).
-- Safe to run multiple times.
-- =============================================================
ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `token_epoch` datetime DEFAULT NULL;

-- ==================== migrate_v9_agronomy_health.sql ====================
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

-- ==================== migrate_v10_crop_area.sql ====================
-- =============================================================
-- FFMS v10 Migration: the area a crop actually covers
-- A field often carries more than one crop (or only part of it is planted), so yields per hectare, expected yield and
-- expected revenue need the planted area, not the size of the whole field. Blank means "the whole field".
-- Safe to run multiple times.
-- =============================================================
ALTER TABLE `crops` ADD COLUMN IF NOT EXISTS `area_ha` decimal(10,2) DEFAULT NULL AFTER `planting_density`;

-- ==================== migrate_v11_assistant.sql ====================
-- =============================================================
-- FFMS v11 Migration: the AI assistant
--   conversations and messages (kept per person, so they can pick a chat up again and an audit can see what was asked),
--   a cached daily briefing per person, and small administrator settings (AI on/off, whether finance may be shared).
-- Safe to run multiple times.
-- =============================================================

CREATE TABLE IF NOT EXISTS `assistant_conversations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `title` varchar(120) NOT NULL DEFAULT 'New conversation',
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_conv_user` (`user_id`,`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `assistant_messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `conversation_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `role` enum('user','assistant') NOT NULL,
  `content` mediumtext NOT NULL,
  `sources` text DEFAULT NULL,
  `model` varchar(60) DEFAULT NULL,
  `tokens` int(11) DEFAULT NULL,
  `fallback` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_msg_conv` (`conversation_id`,`id`),
  KEY `idx_msg_user_time` (`user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `assistant_briefings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `brief_date` date NOT NULL,
  `content` mediumtext NOT NULL,
  `sources` text DEFAULT NULL,
  `model` varchar(60) DEFAULT NULL,
  `fallback` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_brief_user_day` (`user_id`,`brief_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `app_settings` (
  `k` varchar(60) NOT NULL,
  `v` varchar(500) NOT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `app_settings` (`k`, `v`) VALUES ('ai_enabled', '1'), ('ai_share_finance', '1');

-- ==================== migrate_v12_photos.sql ====================
-- =============================================================
-- v12: photos (photo diagnosis of pests and diseases)
--   Every photo a person sends for diagnosis is kept with what the AI said, so the report it leads to has evidence,
--   and an agronomist can look again later. Files live in api/uploads/photos (web-blocked), never in the database.
-- Safe to run multiple times.
-- =============================================================

CREATE TABLE IF NOT EXISTS `photos` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `farm_id` int(11) NOT NULL,
  `field_id` int(11) DEFAULT NULL,
  `animal_id` int(11) DEFAULT NULL,
  `user_id` int(11) NOT NULL,
  `purpose` varchar(30) NOT NULL DEFAULT 'diagnosis',
  `file` varchar(80) NOT NULL,
  `bytes` int(11) NOT NULL DEFAULT 0,
  `analysis` mediumtext DEFAULT NULL,
  `model` varchar(60) DEFAULT NULL,
  `suggested_name` varchar(150) DEFAULT NULL,
  `confidence` varchar(10) DEFAULT NULL,
  `report_id` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_photos_farm` (`farm_id`,`created_at`),
  KEY `idx_photos_report` (`report_id`),
  KEY `idx_photos_user_time` (`user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

