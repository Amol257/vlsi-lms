-- ==============================================================================
-- Migration 006: Batch-Scoped Videos/Resources/Live Classes & Direct MP4 Support
-- Idempotent for MySQL 8.0 and MariaDB.
-- ==============================================================================

-- 1. videos: add batch_id, video_format ('hls' | 'mp4'), file_path
SET @col_vb = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'videos' AND COLUMN_NAME = 'batch_id'
);
SET @sql_vb = IF(@col_vb = 0, 'ALTER TABLE `videos` ADD COLUMN `batch_id` INT(11) DEFAULT NULL AFTER `program_id`', 'SELECT 1');
PREPARE stmt FROM @sql_vb; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_vf = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'videos' AND COLUMN_NAME = 'video_format'
);
SET @sql_vf = IF(@col_vf = 0, 'ALTER TABLE `videos` ADD COLUMN `video_format` ENUM(\'hls\',\'mp4\') NOT NULL DEFAULT \'hls\' AFTER `uploaded_by`', 'SELECT 1');
PREPARE stmt FROM @sql_vf; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_vp = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'videos' AND COLUMN_NAME = 'file_path'
);
SET @sql_vp = IF(@col_vp = 0, 'ALTER TABLE `videos` ADD COLUMN `file_path` VARCHAR(255) DEFAULT NULL AFTER `key_enc`', 'SELECT 1');
PREPARE stmt FROM @sql_vp; EXECUTE stmt; DEALLOCATE PREPARE stmt;

ALTER TABLE `videos` MODIFY COLUMN `hls_dir` VARCHAR(64) NOT NULL DEFAULT '';
ALTER TABLE `videos` MODIFY COLUMN `key_enc` VARCHAR(255) NOT NULL DEFAULT '';

-- 2. resources: add batch_id and is_free
SET @col_rb = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resources' AND COLUMN_NAME = 'batch_id'
);
SET @sql_rb = IF(@col_rb = 0, 'ALTER TABLE `resources` ADD COLUMN `batch_id` INT(11) DEFAULT NULL AFTER `program_id`', 'SELECT 1');
PREPARE stmt FROM @sql_rb; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_rf = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resources' AND COLUMN_NAME = 'is_free'
);
SET @sql_rf = IF(@col_rf = 0, 'ALTER TABLE `resources` ADD COLUMN `is_free` TINYINT(1) NOT NULL DEFAULT 0 AFTER `type`', 'SELECT 1');
PREPARE stmt FROM @sql_rf; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. live_sessions: add batch_id
SET @col_lb = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_sessions' AND COLUMN_NAME = 'batch_id'
);
SET @sql_lb = IF(@col_lb = 0, 'ALTER TABLE `live_sessions` ADD COLUMN `batch_id` INT(11) DEFAULT NULL AFTER `program_id`', 'SELECT 1');
PREPARE stmt FROM @sql_lb; EXECUTE stmt; DEALLOCATE PREPARE stmt;
