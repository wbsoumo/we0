-- Migration 006: Manager Expected Daily & Monthly Application Targets

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES
('default_manager_daily_target', '10'),
('default_manager_monthly_target', '200');
