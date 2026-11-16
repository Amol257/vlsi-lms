-- Migration 005: Live Classes and Session Scheduling Enhancements
-- Adds duration_min and classroom_url to live_sessions

SET @dbname = DATABASE();
SET @tablename = "live_sessions";

-- Add duration_min column if not exists
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE
      (TABLE_SCHEMA = @dbname)
      AND (TABLE_NAME = @tablename)
      AND (COLUMN_NAME = "duration_min")
  ) > 0,
  "SELECT 1",
  "ALTER TABLE live_sessions ADD COLUMN `duration_min` smallint(6) NOT NULL DEFAULT 180 AFTER `starts_at`"
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

-- Add classroom_url column if not exists
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE
      (TABLE_SCHEMA = @dbname)
      AND (TABLE_NAME = @tablename)
      AND (COLUMN_NAME = "classroom_url")
  ) > 0,
  "SELECT 1",
  "ALTER TABLE live_sessions ADD COLUMN `classroom_url` varchar(255) DEFAULT NULL AFTER `meet_url`"
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;
