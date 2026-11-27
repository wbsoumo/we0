-- Single-Page Affiliate Link Tracker
-- MySQL 8+ / MariaDB 10.6+ Schema (we0_ prefixed tables)

CREATE TABLE IF NOT EXISTS `we0_tracking_links` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `campaign_name` VARCHAR(150) NOT NULL,
    `original_url` TEXT NOT NULL,
    `short_code` VARCHAR(32) NOT NULL,
    `utm_source` VARCHAR(100) DEFAULT NULL,
    `utm_medium` VARCHAR(100) DEFAULT NULL,
    `utm_campaign` VARCHAR(150) DEFAULT NULL,
    `status` ENUM('active', 'disabled') NOT NULL DEFAULT 'active',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_we0_short_code` (`short_code`),
    KEY `idx_we0_status` (`status`),
    KEY `idx_we0_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `we0_tracking_clicks` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tracking_link_id` BIGINT UNSIGNED NOT NULL,
    `click_id` VARCHAR(64) NOT NULL,
    `ip_address_hash` CHAR(64) NOT NULL,
    `country` VARCHAR(100) NOT NULL DEFAULT 'Unknown',
    `city` VARCHAR(100) NOT NULL DEFAULT 'Unknown',
    `referer` TEXT DEFAULT NULL,
    `traffic_source` VARCHAR(50) NOT NULL DEFAULT 'Direct',
    `browser` VARCHAR(80) NOT NULL DEFAULT 'Unknown',
    `operating_system` VARCHAR(80) NOT NULL DEFAULT 'Unknown',
    `device` VARCHAR(40) NOT NULL DEFAULT 'Desktop',
    `click_status` ENUM('Valid', 'Blocked') NOT NULL DEFAULT 'Valid',
    `clicked_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_we0_click_id` (`click_id`),
    KEY `idx_we0_link_clicked` (`tracking_link_id`, `clicked_at`),
    KEY `idx_we0_ip_link_clicked` (`ip_address_hash`, `tracking_link_id`, `clicked_at`),
    KEY `idx_we0_ip_clicked` (`ip_address_hash`, `clicked_at`),
    KEY `idx_we0_status_clicked` (`click_status`, `clicked_at`),
    KEY `idx_we0_source_clicked` (`traffic_source`, `clicked_at`),
    KEY `idx_we0_country` (`country`),
    KEY `idx_we0_clicked_at` (`clicked_at`),
    CONSTRAINT `fk_we0_tracking_clicks_link`
        FOREIGN KEY (`tracking_link_id`) REFERENCES `we0_tracking_links` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
