-- Weekly attendance e-mail feature
-- Safe to run more than once. The portal also applies this automatically.

-- Recipient lists can exceed the original VARCHAR(100).
ALTER TABLE `system_settings` MODIFY `setting_value` TEXT NULL;

CREATE TABLE IF NOT EXISTS `attendance_report_log` (
    `log_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `week_start` DATE NOT NULL,
    `week_end` DATE NOT NULL,
    `recipients` TEXT NULL,
    `sections_count` INT NOT NULL DEFAULT 0,
    `students_count` INT NOT NULL DEFAULT 0,
    `sessions_count` INT NOT NULL DEFAULT 0,
    `status` ENUM('sent','failed','no_data','skipped') NOT NULL,
    `is_test` TINYINT(1) NOT NULL DEFAULT 0,
    `is_manual` TINYINT(1) NOT NULL DEFAULT 0,
    `error_message` TEXT NULL,
    `sent_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`log_id`),
    KEY `idx_attendance_report_week` (`week_start`),
    KEY `idx_attendance_report_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Existing installations: add the manual-send flag if it is missing.
SET @has_manual := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'attendance_report_log'
      AND COLUMN_NAME = 'is_manual'
);
SET @sql := IF(
    @has_manual = 0,
    'ALTER TABLE `attendance_report_log` ADD COLUMN `is_manual` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_test`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
