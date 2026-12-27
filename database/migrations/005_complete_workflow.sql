-- Migration 005: Agent IDs, Granular Project Manager Permissions, Least-Loaded Limits,
-- WhatsApp Chat Attachments, Multi-OTP Request History & Standardized Lifecycle Statuses

CREATE TABLE IF NOT EXISTS `application_otp_requests` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `request_uid` VARCHAR(32) NOT NULL,
    `application_id` BIGINT UNSIGNED NOT NULL,
    `campaign_id` BIGINT UNSIGNED NOT NULL,
    `requested_by` BIGINT UNSIGNED NOT NULL,
    `sequence_no` INT UNSIGNED NOT NULL DEFAULT 1,
    `purpose_label` VARCHAR(120) NOT NULL DEFAULT 'Customer OTP',
    `status` ENUM('pending', 'submitted', 'wrong_otp', 'verified', 'expired') NOT NULL DEFAULT 'pending',
    `otp_ciphertext` TEXT DEFAULT NULL,
    `otp_masked` VARCHAR(16) DEFAULT NULL,
    `wrong_reason` VARCHAR(255) DEFAULT NULL,
    `submitted_by` BIGINT UNSIGNED DEFAULT NULL,
    `submitted_at` DATETIME DEFAULT NULL,
    `verified_by` BIGINT UNSIGNED DEFAULT NULL,
    `verified_at` DATETIME DEFAULT NULL,
    `expires_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_otp_req_uid` (`request_uid`),
    KEY `idx_otp_req_app` (`application_id`, `sequence_no`),
    KEY `idx_otp_req_status` (`application_id`, `status`),
    CONSTRAINT `fk_or_app` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_or_camp` FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_or_req_by` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_or_sub_by` FOREIGN KEY (`submitted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_or_ver_by` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES
('auto_assign_enabled', '1'),
('queue_poll_interval_seconds', '5'),
('default_max_active_leads', '5');
