-- Migration 009: Rich Icon & Banner Image Support for Notifications

ALTER TABLE `notifications`
    ADD COLUMN `icon_url` VARCHAR(512) DEFAULT NULL AFTER `deep_link`,
    ADD COLUMN `image_url` VARCHAR(512) DEFAULT NULL AFTER `icon_url`;
