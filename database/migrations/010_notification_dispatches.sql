-- Migration 010: Admin Sent Notifications Dispatch History Log

CREATE TABLE IF NOT EXISTS `notification_dispatches` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `sent_by` BIGINT UNSIGNED DEFAULT NULL,
    `target_mode` VARCHAR(40) NOT NULL DEFAULT 'users',
    `target_summary` VARCHAR(160) NOT NULL DEFAULT '',
    `alert_style` VARCHAR(30) NOT NULL DEFAULT 'standard',
    `title` VARCHAR(160) NOT NULL,
    `body` VARCHAR(500) NOT NULL,
    `deep_link` VARCHAR(255) DEFAULT NULL,
    `icon_url` VARCHAR(512) DEFAULT NULL,
    `image_url` VARCHAR(512) DEFAULT NULL,
    `recipient_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `queued_devices` INT UNSIGNED NOT NULL DEFAULT 0,
    `fcm_sent_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_nd_created` (`created_at`, `id`),
    CONSTRAINT `fk_nd_sender` FOREIGN KEY (`sent_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
