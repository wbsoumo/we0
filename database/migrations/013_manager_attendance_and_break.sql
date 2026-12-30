-- 013: Manager Take Break Availability Status & Daily Attendance Check-In / Check-Out

ALTER TABLE `users`
    MODIFY COLUMN `availability_status` ENUM('online', 'busy', 'take_break', 'offline') NOT NULL DEFAULT 'offline';

CREATE TABLE IF NOT EXISTS `manager_attendance` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `work_date` DATE NOT NULL,
    `checked_in_at` DATETIME NOT NULL,
    `checked_out_at` DATETIME DEFAULT NULL,
    `last_heartbeat_at` DATETIME DEFAULT NULL,
    `total_active_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
    `check_in_ip` VARCHAR(45) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_mgr_att_user_date` (`user_id`, `work_date`),
    KEY `idx_mgr_att_date` (`work_date`, `checked_in_at`),
    CONSTRAINT `fk_mgr_att_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
