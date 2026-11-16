-- ==============================================================================
-- Migration 003: Video Data Model Cleanup and Foreign Key Hardening
-- Adds sort_order to videos, allows null uploader, and restricts payment deletes.
-- Idempotent for MySQL 8.0 and MariaDB.
-- ==============================================================================

-- 1. Add sort_order to videos if not exists
SET @col_exists = (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'videos'
    AND COLUMN_NAME = 'sort_order'
);
SET @sql = IF(
  @col_exists = 0,
  'ALTER TABLE `videos` ADD COLUMN `sort_order` INT NOT NULL DEFAULT 0 AFTER `title`',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Make uploaded_by in videos nullable
ALTER TABLE `videos` MODIFY COLUMN `uploaded_by` INT(11) NULL;

-- 3. Update fk_vid_uploader foreign key on videos to ON DELETE SET NULL
SET @fk_vid = (
  SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND TABLE_NAME = 'videos'
    AND CONSTRAINT_NAME = 'fk_vid_uploader'
);
SET @sql = IF(
  @fk_vid > 0,
  'ALTER TABLE `videos` DROP FOREIGN KEY `fk_vid_uploader`',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

ALTER TABLE `videos`
  ADD CONSTRAINT `fk_vid_uploader`
  FOREIGN KEY (`uploaded_by`) REFERENCES `lms_users` (`id`)
  ON DELETE SET NULL;

-- 4. Update fk_pay_user on payments to ON DELETE RESTRICT
SET @fk_pu = (
  SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND TABLE_NAME = 'payments'
    AND CONSTRAINT_NAME = 'fk_pay_user'
);
SET @sql = IF(
  @fk_pu > 0,
  'ALTER TABLE `payments` DROP FOREIGN KEY `fk_pay_user`',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

ALTER TABLE `payments`
  ADD CONSTRAINT `fk_pay_user`
  FOREIGN KEY (`user_id`) REFERENCES `lms_users` (`id`)
  ON DELETE RESTRICT;

-- 5. Update fk_pay_prog on payments to ON DELETE RESTRICT
SET @fk_pp = (
  SELECT COUNT(*)
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = DATABASE()
    AND TABLE_NAME = 'payments'
    AND CONSTRAINT_NAME = 'fk_pay_prog'
);
SET @sql = IF(
  @fk_pp > 0,
  'ALTER TABLE `payments` DROP FOREIGN KEY `fk_pay_prog`',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

ALTER TABLE `payments`
  ADD CONSTRAINT `fk_pay_prog`
  FOREIGN KEY (`program_id`) REFERENCES `programs` (`id`)
  ON DELETE RESTRICT;
