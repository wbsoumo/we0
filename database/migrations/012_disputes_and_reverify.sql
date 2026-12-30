-- 012: Manager Dispute Raising & Admin Re-Verify Workflow

ALTER TABLE `applications`
    ADD COLUMN `dispute_status` ENUM('none', 'open', 'reverify', 'resolved') NOT NULL DEFAULT 'none' AFTER `review_token`,
    ADD COLUMN `dispute_reason` VARCHAR(500) NULL DEFAULT NULL AFTER `dispute_status`,
    ADD COLUMN `dispute_raised_by` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `dispute_reason`,
    ADD COLUMN `dispute_raised_at` DATETIME NULL DEFAULT NULL AFTER `dispute_raised_by`,
    ADD KEY `idx_app_dispute` (`dispute_status`, `updated_at`);
