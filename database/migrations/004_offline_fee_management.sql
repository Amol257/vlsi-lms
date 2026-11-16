-- ==============================================================================
-- Migration 004: Offline Monthly Fee Management and Payment Claims
-- Supports offline payment methods (Cash, UPI, Bank), monthly cycle access tracking,
-- and student payment claim verification. Idempotent for MySQL 8.0 and MariaDB.
-- ==============================================================================

-- 1. Enrollments Table: fee_model, reminder_stage, and updated source enum
SET @col_fm = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enrollments' AND COLUMN_NAME = 'fee_model'
);
SET @sql_fm = IF(
  @col_fm = 0,
  'ALTER TABLE `enrollments` ADD COLUMN `fee_model` ENUM(\'one_time\',\'monthly\') NOT NULL DEFAULT \'monthly\' AFTER `status`',
  'SELECT 1'
);
PREPARE stmt FROM @sql_fm;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_rs = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enrollments' AND COLUMN_NAME = 'reminder_stage'
);
SET @sql_rs = IF(
  @col_rs = 0,
  'ALTER TABLE `enrollments` ADD COLUMN `reminder_stage` TINYINT NOT NULL DEFAULT 0 AFTER `fee_model`',
  'SELECT 1'
);
PREPARE stmt FROM @sql_rs;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

ALTER TABLE `enrollments` MODIFY COLUMN `source` ENUM('razorpay','admin','import','website','offline') NOT NULL DEFAULT 'admin';

-- 2. Payments Table: Expand columns for offline tracking
SET @col_pm = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'method'
);
SET @sql_pm = IF(
  @col_pm = 0,
  'ALTER TABLE `payments` ADD COLUMN `method` ENUM(\'cash\',\'upi\',\'bank\',\'other\') NOT NULL DEFAULT \'upi\' AFTER `amount_inr`',
  'SELECT 1'
);
PREPARE stmt FROM @sql_pm;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_pref = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'reference'
);
SET @sql_pref = IF(
  @col_pref = 0,
  'ALTER TABLE `payments` ADD COLUMN `reference` VARCHAR(128) DEFAULT NULL AFTER `method`',
  'SELECT 1'
);
PREPARE stmt FROM @sql_pref;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_pon = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'paid_on'
);
SET @sql_pon = IF(
  @col_pon = 0,
  'ALTER TABLE `payments` ADD COLUMN `paid_on` DATE DEFAULT NULL AFTER `reference`',
  'SELECT 1'
);
PREPARE stmt FROM @sql_pon;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_pdg = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'days_granted'
);
SET @sql_pdg = IF(
  @col_pdg = 0,
  'ALTER TABLE `payments` ADD COLUMN `days_granted` SMALLINT NOT NULL DEFAULT 30 AFTER `paid_on`',
  'SELECT 1'
);
PREPARE stmt FROM @sql_pdg;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_prb = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'received_by'
);
SET @sql_prb = IF(
  @col_prb = 0,
  'ALTER TABLE `payments` ADD COLUMN `received_by` INT(11) DEFAULT NULL AFTER `days_granted`',
  'SELECT 1'
);
PREPARE stmt FROM @sql_prb;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_pnt = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'note'
);
SET @sql_pnt = IF(
  @col_pnt = 0,
  'ALTER TABLE `payments` ADD COLUMN `note` VARCHAR(255) DEFAULT NULL AFTER `received_by`',
  'SELECT 1'
);
PREPARE stmt FROM @sql_pnt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

ALTER TABLE `payments` MODIFY COLUMN `status` ENUM('created','paid','failed','refunded','pending','confirmed') NOT NULL DEFAULT 'confirmed';

-- Foreign key for payments.received_by
SET @fk_prb = (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND CONSTRAINT_NAME = 'fk_pay_received_by'
);
SET @sql_fk_prb = IF(
  @fk_prb > 0,
  'ALTER TABLE `payments` DROP FOREIGN KEY `fk_pay_received_by`',
  'SELECT 1'
);
PREPARE stmt FROM @sql_fk_prb;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

ALTER TABLE `payments`
  ADD CONSTRAINT `fk_pay_received_by`
  FOREIGN KEY (`received_by`) REFERENCES `lms_users` (`id`)
  ON DELETE SET NULL;

-- 3. Payment Claims Table
CREATE TABLE IF NOT EXISTS `payment_claims` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `program_id` int(11) NOT NULL,
  `amount_inr` int(11) NOT NULL,
  `method` enum('cash','upi','bank','other') NOT NULL DEFAULT 'upi',
  `reference` varchar(128) NOT NULL,
  `notes` text DEFAULT NULL,
  `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_claim` (`user_id`, `reference`),
  KEY `idx_claim_status` (`status`),
  KEY `idx_claim_prog` (`program_id`),
  CONSTRAINT `fk_claim_user` FOREIGN KEY (`user_id`) REFERENCES `lms_users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_claim_prog` FOREIGN KEY (`program_id`) REFERENCES `programs` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_claim_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `lms_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
