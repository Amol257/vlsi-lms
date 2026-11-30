-- ==============================================================================
-- Migration 007: Admin-Editable LMS Settings & Resource Approval Workflow
-- Idempotent for MySQL 8.0 and MariaDB.
-- ==============================================================================

-- 1. Key-value LMS settings table (editable from Admin -> Subscriptions & Fees)
CREATE TABLE IF NOT EXISTS `lms_settings` (
  `setting_key` varchar(64) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`),
  CONSTRAINT `fk_settings_user` FOREIGN KEY (`updated_by`) REFERENCES `lms_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. resources: add status ('pending','approved','rejected') and uploaded_by
SET @col_rst = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resources' AND COLUMN_NAME = 'status'
);
SET @sql_rst = IF(@col_rst = 0, 'ALTER TABLE `resources` ADD COLUMN `status` ENUM(\'pending\',\'approved\',\'rejected\') NOT NULL DEFAULT \'approved\' AFTER `is_free`', 'SELECT 1');
PREPARE stmt FROM @sql_rst; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_rup = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resources' AND COLUMN_NAME = 'uploaded_by'
);
SET @sql_rup = IF(@col_rup = 0, 'ALTER TABLE `resources` ADD COLUMN `uploaded_by` INT(11) DEFAULT NULL AFTER `status`', 'SELECT 1');
PREPARE stmt FROM @sql_rup; EXECUTE stmt; DEALLOCATE PREPARE stmt;
