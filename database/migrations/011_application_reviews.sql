-- 011: Session Actions, Agent Completion, Review Links & Structured 1-5 Survey Ratings

ALTER TABLE `applications`
    ADD COLUMN `session_action` VARCHAR(40) NULL DEFAULT NULL AFTER `status`,
    ADD COLUMN `session_action_by` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `session_action`,
    ADD COLUMN `session_action_at` DATETIME NULL DEFAULT NULL AFTER `session_action_by`,
    ADD COLUMN `agent_completed_at` DATETIME NULL DEFAULT NULL AFTER `completed_at`,
    ADD COLUMN `review_token` VARCHAR(64) NULL DEFAULT NULL AFTER `agent_completed_at`,
    ADD UNIQUE KEY `uk_app_review_token` (`review_token`);

CREATE TABLE IF NOT EXISTS `application_reviews` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `application_id` BIGINT UNSIGNED NOT NULL,
    `campaign_id` BIGINT UNSIGNED NOT NULL,
    `reviewer_id` BIGINT UNSIGNED NOT NULL,
    `reviewer_role` VARCHAR(32) NOT NULL DEFAULT 'field_agent',
    `reviewee_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `overall_rating` TINYINT UNSIGNED NOT NULL,
    `q_behavior` TINYINT UNSIGNED NOT NULL,
    `q_professionalism` TINYINT UNSIGNED NOT NULL,
    `q_communication` TINYINT UNSIGNED NOT NULL,
    `q_speed` TINYINT UNSIGNED NOT NULL,
    `admin_message` TEXT NULL DEFAULT NULL,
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
