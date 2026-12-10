-- FindItBack Terms of Use & Privacy Notice Migration (Non-Destructive)
-- Separately records accepted Terms of Use version/timestamp and
-- acknowledged Privacy Notice version/timestamp per user account.
-- Preserves 100% of existing accounts and historical records.

ALTER TABLE `users`
    ADD COLUMN `terms_accepted_version` VARCHAR(32) DEFAULT NULL AFTER `account_status`,
    ADD COLUMN `terms_accepted_at` DATETIME DEFAULT NULL AFTER `terms_accepted_version`,
    ADD COLUMN `privacy_acknowledged_version` VARCHAR(32) DEFAULT NULL AFTER `terms_accepted_at`,
    ADD COLUMN `privacy_acknowledged_at` DATETIME DEFAULT NULL AFTER `privacy_acknowledged_version`;

ALTER TABLE `users`
    ADD KEY `idx_users_legal_versions` (`terms_accepted_version`, `privacy_acknowledged_version`);

-- Explicit version tracking & material update policy keys in system_settings
INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`, `setting_label`, `setting_group`) VALUES
('terms_version', '2026.1', 'Active Terms of Use Version', 'legal'),
('privacy_version', '2026.1', 'Active Privacy Notice Version', 'legal'),
('legal_reaccept_policy', 'version_mismatch', 'Legal Re-Acknowledgment Enforcement Mode (version_mismatch | require_all | off)', 'legal');
