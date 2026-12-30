-- Campaign Management & Agent Processing Platform
-- MySQL 8.0+ / MariaDB 10.6+ Normalized Schema

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `roles` (
    `id` TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `slug` VARCHAR(40) NOT NULL,
    `name` VARCHAR(80) NOT NULL,
    `permissions_json` JSON NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_roles_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `role_id` TINYINT UNSIGNED NOT NULL,
    `agent_code` VARCHAR(32) DEFAULT NULL,
    `full_name` VARCHAR(120) NOT NULL,
    `email` VARCHAR(160) DEFAULT NULL,
    `mobile` VARCHAR(24) NOT NULL,
    `password_hash` VARCHAR(255) DEFAULT NULL,
    `status` ENUM('active', 'inactive', 'suspended') NOT NULL DEFAULT 'active',
    `availability_status` ENUM('online', 'busy', 'take_break', 'offline') NOT NULL DEFAULT 'offline',
    `max_active_leads` INT UNSIGNED NOT NULL DEFAULT 5,
    `daily_target` INT UNSIGNED NOT NULL DEFAULT 10,
    `monthly_target` INT UNSIGNED NOT NULL DEFAULT 200,
    `last_assigned_at` DATETIME DEFAULT NULL,
    `last_heartbeat_at` DATETIME DEFAULT NULL,
    `fcm_token` VARCHAR(255) DEFAULT NULL,
    `last_login_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_users_mobile` (`mobile`),
    UNIQUE KEY `uk_users_email` (`email`),
    UNIQUE KEY `uk_users_agent_code` (`agent_code`),
    KEY `idx_users_role_status` (`role_id`, `status`),
    KEY `idx_users_availability` (`availability_status`, `last_heartbeat_at`),
    CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_sessions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `device_type` ENUM('web', 'android') NOT NULL DEFAULT 'web',
    `ip_address` VARCHAR(45) DEFAULT NULL,
    `user_agent` VARCHAR(255) DEFAULT NULL,
    `expires_at` TIMESTAMP NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_sessions_token` (`token_hash`),
    KEY `idx_sessions_user` (`user_id`, `expires_at`),
    CONSTRAINT `fk_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `otp_challenges` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `mobile` VARCHAR(24) NOT NULL,
    `purpose` ENUM('agent_login') NOT NULL DEFAULT 'agent_login',
    `otp_hash` CHAR(64) NOT NULL,
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `expires_at` TIMESTAMP NOT NULL,
    `verified_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_otp_mobile_created` (`mobile`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `campaigns` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(160) NOT NULL,
    `slug` VARCHAR(180) NOT NULL,
    `category` VARCHAR(80) NOT NULL DEFAULT 'General',
    `description` TEXT DEFAULT NULL,
    `logo_url` VARCHAR(512) DEFAULT NULL,
    `status` ENUM('draft', 'published', 'paused', 'closed') NOT NULL DEFAULT 'draft',
    `visibility` ENUM('public', 'need_approval', 'private') NOT NULL DEFAULT 'public',
    `allow_direct_public` TINYINT(1) NOT NULL DEFAULT 0,
    `commission_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `duplicate_mobile_scope` ENUM('none', 'campaign', 'global') NOT NULL DEFAULT 'campaign',
    `requires_admin_approval` TINYINT(1) NOT NULL DEFAULT 1,
    `provider_otp_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `provider_code` VARCHAR(80) DEFAULT NULL,
    `priority_weight` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `lock_ttl_seconds` INT UNSIGNED NOT NULL DEFAULT 300,
    `next_queue_seq` INT UNSIGNED NOT NULL DEFAULT 0,
    `starts_at` DATETIME DEFAULT NULL,
    `ends_at` DATETIME DEFAULT NULL,
    `stages_json` JSON NOT NULL,
    `settings_json` JSON DEFAULT NULL,
    `created_by` BIGINT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_campaigns_slug` (`slug`),
    KEY `idx_campaigns_status_dates` (`status`, `starts_at`, `ends_at`),
    CONSTRAINT `fk_campaigns_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `campaign_fields` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `campaign_id` BIGINT UNSIGNED NOT NULL,
    `field_key` VARCHAR(80) NOT NULL,
    `label` VARCHAR(120) NOT NULL,
    `field_type` ENUM('text', 'number', 'email', 'date', 'dropdown', 'file') NOT NULL,
    `is_required` TINYINT(1) NOT NULL DEFAULT 1,
    `options_json` JSON DEFAULT NULL,
    `validation_rules_json` JSON DEFAULT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_campaign_field_key` (`campaign_id`, `field_key`),
    KEY `idx_campaign_fields_order` (`campaign_id`, `sort_order`),
    CONSTRAINT `fk_campaign_fields_campaign` FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `campaign_managers` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `campaign_id` BIGINT UNSIGNED NOT NULL,
    `manager_id` BIGINT UNSIGNED NOT NULL,
    `can_process` TINYINT(1) NOT NULL DEFAULT 1,
    `can_verify_otp` TINYINT(1) NOT NULL DEFAULT 1,
    `can_view_leads` TINYINT(1) NOT NULL DEFAULT 1,
    `can_view_customer` TINYINT(1) NOT NULL DEFAULT 1,
    `can_view_docs` TINYINT(1) NOT NULL DEFAULT 1,
    `can_chat` TINYINT(1) NOT NULL DEFAULT 1,
    `can_request_otp` TINYINT(1) NOT NULL DEFAULT 1,
    `can_mark_wrong_otp` TINYINT(1) NOT NULL DEFAULT 1,
    `can_update_status` TINYINT(1) NOT NULL DEFAULT 1,
    `can_complete` TINYINT(1) NOT NULL DEFAULT 1,
    `can_push_admin_review` TINYINT(1) NOT NULL DEFAULT 1,
    `can_direct_approve` TINYINT(1) NOT NULL DEFAULT 0,
    `can_approve_with_credit` TINYINT(1) NOT NULL DEFAULT 0,
    `can_reject` TINYINT(1) NOT NULL DEFAULT 1,
    `can_hold` TINYINT(1) NOT NULL DEFAULT 1,
    `assigned_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_campaign_manager` (`campaign_id`, `manager_id`),
    CONSTRAINT `fk_cm_campaign` FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cm_manager` FOREIGN KEY (`manager_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `campaign_agent_access` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `campaign_id` BIGINT UNSIGNED NOT NULL,
    `agent_id` BIGINT UNSIGNED NOT NULL,
    `status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    `request_note` VARCHAR(255) DEFAULT NULL,
    `admin_note` VARCHAR(255) DEFAULT NULL,
    `reviewed_by` BIGINT UNSIGNED DEFAULT NULL,
    `reviewed_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_caa_camp_agent` (`campaign_id`, `agent_id`),
    KEY `idx_caa_status` (`campaign_id`, `status`),
    KEY `idx_caa_agent` (`agent_id`, `status`),
    CONSTRAINT `fk_caa_camp` FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_caa_agent` FOREIGN KEY (`agent_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_caa_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `applications` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `app_uid` VARCHAR(32) NOT NULL,
    `campaign_id` BIGINT UNSIGNED NOT NULL,
    `agent_id` BIGINT UNSIGNED NOT NULL,
    `assigned_manager_id` BIGINT UNSIGNED DEFAULT NULL,
    `customer_name` VARCHAR(120) NOT NULL,
    `customer_mobile` VARCHAR(24) NOT NULL,
    `customer_email` VARCHAR(160) DEFAULT NULL,
    `form_data_json` JSON NOT NULL,
    `status` VARCHAR(40) NOT NULL DEFAULT 'New',
    `session_action` VARCHAR(40) DEFAULT NULL,
    `session_action_by` BIGINT UNSIGNED DEFAULT NULL,
    `session_action_at` DATETIME DEFAULT NULL,
    `queue_number` INT UNSIGNED DEFAULT NULL,
    `priority` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `lock_version` INT UNSIGNED NOT NULL DEFAULT 1,
    `assigned_at` DATETIME DEFAULT NULL,
    `lock_expires_at` DATETIME DEFAULT NULL,
    `provider_ref` VARCHAR(120) DEFAULT NULL,
    `verification_status` ENUM('none', 'pending', 'successful', 'failed', 'expired') NOT NULL DEFAULT 'none',
    `commission_snapshot` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `submitted_at` DATETIME DEFAULT NULL,
    `completed_at` DATETIME DEFAULT NULL,
    `agent_completed_at` DATETIME DEFAULT NULL,
    `review_token` VARCHAR(64) DEFAULT NULL,
    `dispute_status` ENUM('none', 'open', 'reverify', 'resolved') NOT NULL DEFAULT 'none',
    `dispute_reason` VARCHAR(500) DEFAULT NULL,
    `dispute_raised_by` BIGINT UNSIGNED DEFAULT NULL,
    `dispute_raised_at` DATETIME DEFAULT NULL,
    `approved_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_app_uid` (`app_uid`),
    UNIQUE KEY `uk_app_review_token` (`review_token`),
    KEY `idx_app_dispute` (`dispute_status`, `updated_at`),
    KEY `idx_app_campaign_queue` (`campaign_id`, `status`, `queue_number`),
    KEY `idx_app_priority_fifo` (`status`, `priority`, `queue_number`, `id`),
    KEY `idx_app_manager_status` (`assigned_manager_id`, `status`, `lock_expires_at`),
    KEY `idx_app_agent_status` (`agent_id`, `status`, `created_at`),
    KEY `idx_app_mobile_campaign` (`customer_mobile`, `campaign_id`),
    CONSTRAINT `fk_app_campaign` FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`),
    CONSTRAINT `fk_app_agent` FOREIGN KEY (`agent_id`) REFERENCES `users` (`id`),
    CONSTRAINT `fk_app_manager` FOREIGN KEY (`assigned_manager_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `application_documents` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `application_id` BIGINT UNSIGNED NOT NULL,
    `field_key` VARCHAR(80) NOT NULL,
    `original_name` VARCHAR(255) NOT NULL,
    `stored_path` VARCHAR(255) NOT NULL,
    `mime_type` VARCHAR(100) NOT NULL,
    `file_size` INT UNSIGNED NOT NULL,
    `uploaded_by` BIGINT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_docs_app` (`application_id`),
    CONSTRAINT `fk_docs_app` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_docs_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `application_status_history` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `application_id` BIGINT UNSIGNED NOT NULL,
    `from_status` VARCHAR(40) DEFAULT NULL,
    `to_status` VARCHAR(40) NOT NULL,
    `changed_by` BIGINT UNSIGNED DEFAULT NULL,
    `note` VARCHAR(500) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_history_app_time` (`application_id`, `created_at`),
    CONSTRAINT `fk_history_app` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_history_user` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `application_notes` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `application_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `is_internal` TINYINT(1) NOT NULL DEFAULT 1,
    `message_type` ENUM('text', 'document', 'system', 'otp_event') NOT NULL DEFAULT 'text',
    `note` TEXT NOT NULL,
    `document_id` BIGINT UNSIGNED DEFAULT NULL,
    `attachment_name` VARCHAR(255) DEFAULT NULL,
    `attachment_mime` VARCHAR(100) DEFAULT NULL,
    `delivered_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `read_at` DATETIME DEFAULT NULL,
    `read_by` BIGINT UNSIGNED DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_notes_app` (`application_id`, `created_at`),
    KEY `idx_notes_unread` (`application_id`, `is_internal`, `read_at`),
    KEY `idx_notes_doc` (`document_id`),
    CONSTRAINT `fk_notes_app` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_notes_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `provider_verifications` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `application_id` BIGINT UNSIGNED NOT NULL,
    `provider_code` VARCHAR(80) NOT NULL,
    `provider_session_id` VARCHAR(120) NOT NULL,
    `status` ENUM('pending', 'successful', 'failed', 'expired') NOT NULL DEFAULT 'pending',
    `response_code` VARCHAR(60) DEFAULT NULL,
    `response_message` VARCHAR(255) DEFAULT NULL,
    `initiated_by` BIGINT UNSIGNED NOT NULL,
    `verified_at` DATETIME DEFAULT NULL,
    `expires_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_pv_session` (`provider_session_id`),
    KEY `idx_pv_app` (`application_id`, `created_at`),
    CONSTRAINT `fk_pv_app` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pv_user` FOREIGN KEY (`initiated_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wallets` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `currency` CHAR(3) NOT NULL DEFAULT 'INR',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_wallets_user` (`user_id`),
    CONSTRAINT `fk_wallets_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `withdrawal_requests` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `request_uid` VARCHAR(32) NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `wallet_id` BIGINT UNSIGNED NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL,
    `payout_method` VARCHAR(60) NOT NULL DEFAULT 'bank_transfer',
    `payout_details_json` JSON NOT NULL,
    `status` ENUM('pending', 'approved', 'rejected', 'paid') NOT NULL DEFAULT 'pending',
    `payment_reference` VARCHAR(120) DEFAULT NULL,
    `admin_note` VARCHAR(255) DEFAULT NULL,
    `reviewed_by` BIGINT UNSIGNED DEFAULT NULL,
    `reviewed_at` DATETIME DEFAULT NULL,
    `paid_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_wr_uid` (`request_uid`),
    KEY `idx_wr_user_status` (`user_id`, `status`),
    CONSTRAINT `fk_wr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
    CONSTRAINT `fk_wr_wallet` FOREIGN KEY (`wallet_id`) REFERENCES `wallets` (`id`),
    CONSTRAINT `fk_wr_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wallet_transactions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `wallet_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `application_id` BIGINT UNSIGNED DEFAULT NULL,
    `withdrawal_id` BIGINT UNSIGNED DEFAULT NULL,
    `tx_type` ENUM('credit', 'debit') NOT NULL,
    `category` ENUM('commission', 'withdrawal', 'adjustment') NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL,
    `reference_id` VARCHAR(64) NOT NULL,
    `description` VARCHAR(255) NOT NULL,
    `created_by` BIGINT UNSIGNED DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_wt_reference` (`reference_id`),
    UNIQUE KEY `uk_wt_app_commission` (`application_id`, `tx_type`, `category`),
    KEY `idx_wt_wallet_time` (`wallet_id`, `created_at`),
    KEY `idx_wt_user` (`user_id`, `created_at`),
    CONSTRAINT `fk_wt_wallet` FOREIGN KEY (`wallet_id`) REFERENCES `wallets` (`id`),
    CONSTRAINT `fk_wt_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
    CONSTRAINT `fk_wt_app` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_wt_withdrawal` FOREIGN KEY (`withdrawal_id`) REFERENCES `withdrawal_requests` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED DEFAULT NULL,
    `role_target` VARCHAR(40) DEFAULT NULL,
    `event_type` VARCHAR(60) NOT NULL,
    `title` VARCHAR(160) NOT NULL,
    `body` VARCHAR(500) NOT NULL,
    `entity_type` VARCHAR(40) DEFAULT NULL,
    `entity_id` BIGINT UNSIGNED DEFAULT NULL,
    `deep_link` VARCHAR(255) DEFAULT NULL,
    `icon_url` VARCHAR(512) DEFAULT NULL,
    `image_url` VARCHAR(512) DEFAULT NULL,
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `push_sent` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_notif_user_read` (`user_id`, `is_read`, `created_at`),
    KEY `idx_notif_role_time` (`role_target`, `created_at`),
    CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notification_reads` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `notification_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `read_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_nr_notif_user` (`notification_id`, `user_id`),
    KEY `idx_nr_user` (`user_id`, `notification_id`),
    CONSTRAINT `fk_nr_notif` FOREIGN KEY (`notification_id`) REFERENCES `notifications` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_nr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notification_groups` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(120) NOT NULL,
    `description` VARCHAR(255) DEFAULT NULL,
    `member_user_ids_json` JSON NOT NULL,
    `created_by` BIGINT UNSIGNED DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ng_name` (`name`),
    CONSTRAINT `fk_ng_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `user_payout_profiles` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `label` VARCHAR(80) NOT NULL,
    `payout_method` VARCHAR(60) NOT NULL DEFAULT 'upi',
    `payout_account` VARCHAR(255) NOT NULL,
    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_upp_user` (`user_id`, `is_default`),
    CONSTRAINT `fk_upp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_devices` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `device_uuid` VARCHAR(120) NOT NULL,
    `platform` ENUM('android', 'ios', 'web') NOT NULL DEFAULT 'android',
    `fcm_token` VARCHAR(512) NOT NULL,
    `app_version` VARCHAR(40) DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `last_seen_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_user_device` (`user_id`, `device_uuid`),
    KEY `idx_devices_token` (`fcm_token`(191)),
    KEY `idx_devices_active` (`user_id`, `is_active`),
    CONSTRAINT `fk_devices_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notification_outbox` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `notification_id` BIGINT UNSIGNED DEFAULT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `device_id` BIGINT UNSIGNED DEFAULT NULL,
    `fcm_token` VARCHAR(512) NOT NULL,
    `title` VARCHAR(160) NOT NULL,
    `body` VARCHAR(500) NOT NULL,
    `deep_link` VARCHAR(160) DEFAULT NULL,
    `data_json` JSON DEFAULT NULL,
    `status` ENUM('pending', 'sent', 'failed') NOT NULL DEFAULT 'pending',
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `next_retry_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_error` VARCHAR(500) DEFAULT NULL,
    `sent_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_outbox_dispatch` (`status`, `next_retry_at`, `attempts`),
    KEY `idx_outbox_user` (`user_id`, `created_at`),
    CONSTRAINT `fk_outbox_notif` FOREIGN KEY (`notification_id`) REFERENCES `notifications` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_outbox_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rate_limits` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `bucket_key` CHAR(64) NOT NULL,
    `hits` INT UNSIGNED NOT NULL DEFAULT 1,
    `window_expires_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_rl_bucket` (`bucket_key`),
    KEY `idx_rl_expires` (`window_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED DEFAULT NULL,
    `action` VARCHAR(80) NOT NULL,
    `entity_type` VARCHAR(50) DEFAULT NULL,
    `entity_id` BIGINT UNSIGNED DEFAULT NULL,
    `details_json` JSON DEFAULT NULL,
    `ip_address` VARCHAR(45) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_user_time` (`user_id`, `created_at`),
    KEY `idx_audit_action` (`action`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_settings` (
    `setting_key` VARCHAR(80) NOT NULL,
    `setting_value` TEXT DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `version` VARCHAR(80) NOT NULL,
    `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `application_reviews` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `application_id` BIGINT UNSIGNED NOT NULL,
    `campaign_id` BIGINT UNSIGNED NOT NULL,
    `reviewer_id` BIGINT UNSIGNED NOT NULL,
    `reviewer_role` VARCHAR(32) NOT NULL DEFAULT 'field_agent',
    `reviewee_id` BIGINT UNSIGNED DEFAULT NULL,
    `overall_rating` TINYINT UNSIGNED NOT NULL,
    `q_behavior` TINYINT UNSIGNED NOT NULL,
    `q_professionalism` TINYINT UNSIGNED NOT NULL,
    `q_communication` TINYINT UNSIGNED NOT NULL,
    `q_speed` TINYINT UNSIGNED NOT NULL,
    `admin_message` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_review_app_reviewer` (`application_id`, `reviewer_id`),
    KEY `idx_reviews_reviewee` (`reviewee_id`, `overall_rating`),
    KEY `idx_reviews_campaign` (`campaign_id`, `created_at`),
    CONSTRAINT `fk_reviews_app` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_reviews_camp` FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_reviews_reviewer` FOREIGN KEY (`reviewer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_reviews_reviewee` FOREIGN KEY (`reviewee_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `roles` (`id`, `slug`, `name`, `permissions_json`) VALUES
(1, 'super_admin', 'Super Admin', JSON_ARRAY('*')),
(2, 'backend_manager', 'Backend Manager', JSON_ARRAY('campaigns.view', 'queue.claim', 'applications.process', 'otp.initiate', 'notes.create', 'reports.own')),
(3, 'field_agent', 'Field Agent', JSON_ARRAY('campaigns.view_live', 'campaigns.request_access', 'applications.submit', 'applications.view_own', 'wallet.view_own', 'withdrawals.request', 'notifications.view_own'));

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES
('platform_name', 'PulseFlow Campaign Platform'),
('currency_symbol', 'INR'),
('default_lock_ttl_seconds', '300'),
('min_withdrawal_amount', '100.00'),
('auto_assign_enabled', '1'),
('queue_poll_interval_seconds', '5'),
('default_max_active_leads', '5'),
('default_manager_daily_target', '10'),
('default_manager_monthly_target', '200');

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

SET FOREIGN_KEY_CHECKS = 1;
