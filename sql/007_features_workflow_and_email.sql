-- FindItBack Feature Upgrade Migration
-- Adds support for:
--   1. Submission editing history (submission_revisions)
--   2. Structured Needs Information requests (information_requests)
--   3. Alternative evidence when photos are unavailable (items & claims columns)
--   4. Email notification settings & safe delivery audit logging (email_logs)
-- Non-destructive & backward-compatible with all Stage 1-4 records.

-- 1. Extend `items` table cleanly
ALTER TABLE `items`
    ADD COLUMN `photo_unavailable` TINYINT(1) NOT NULL DEFAULT 0 AFTER `image`,
    ADD COLUMN `alternative_evidence` TEXT DEFAULT NULL AFTER `photo_unavailable`,
    ADD COLUMN `info_request_note` TEXT DEFAULT NULL AFTER `review_notes`,
    ADD COLUMN `info_requested_at` DATETIME DEFAULT NULL AFTER `info_request_note`,
    ADD COLUMN `info_requested_by` INT(10) UNSIGNED DEFAULT NULL AFTER `info_requested_at`,
    ADD COLUMN `resubmitted_at` DATETIME DEFAULT NULL AFTER `info_requested_by`;

ALTER TABLE `items`
    ADD KEY `idx_items_info_requested_by` (`info_requested_by`),
    ADD CONSTRAINT `fk_items_info_requested_by`
        FOREIGN KEY (`info_requested_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE;

-- 2. Extend `claims` table cleanly
ALTER TABLE `claims`
    ADD COLUMN `photo_unavailable` TINYINT(1) NOT NULL DEFAULT 0 AFTER `secondary_attachment`,
    ADD COLUMN `alternative_evidence` TEXT DEFAULT NULL AFTER `photo_unavailable`,
    ADD COLUMN `admin_verification_questions` TEXT DEFAULT NULL AFTER `evidence_request_note`,
    ADD COLUMN `resubmitted_at` DATETIME DEFAULT NULL AFTER `evidence_submitted_at`;

-- 3. Structured Information Requests table (items & claims)
CREATE TABLE IF NOT EXISTS `information_requests` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `entity_type` VARCHAR(20) NOT NULL,
    `entity_id` INT(10) UNSIGNED NOT NULL,
    `requested_by` INT(10) UNSIGNED DEFAULT NULL,
    `reason_category` VARCHAR(80) NOT NULL DEFAULT 'Additional Details Needed',
    `message` TEXT NOT NULL,
    `specific_fields_needed` VARCHAR(255) DEFAULT NULL,
    `photo_requested` VARCHAR(20) NOT NULL DEFAULT 'optional',
    `verification_questions` TEXT DEFAULT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'open',
    `response_note` TEXT DEFAULT NULL,
    `responded_by` INT(10) UNSIGNED DEFAULT NULL,
    `responded_at` DATETIME DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_info_req_entity` (`entity_type`, `entity_id`, `status`, `created_at`),
    KEY `idx_info_req_requested_by` (`requested_by`),
    KEY `idx_info_req_responded_by` (`responded_by`),
    CONSTRAINT `fk_info_req_requested_by`
        FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_info_req_responded_by`
        FOREIGN KEY (`responded_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Submission Revisions / Change History table
CREATE TABLE IF NOT EXISTS `submission_revisions` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `entity_type` VARCHAR(20) NOT NULL,
    `entity_id` INT(10) UNSIGNED NOT NULL,
    `edited_by` INT(10) UNSIGNED DEFAULT NULL,
    `revision_number` INT(10) UNSIGNED NOT NULL DEFAULT 1,
    `change_summary` VARCHAR(500) NOT NULL,
    `previous_snapshot` MEDIUMTEXT DEFAULT NULL,
    `updated_snapshot` MEDIUMTEXT DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rev_entity` (`entity_type`, `entity_id`, `revision_number`),
    KEY `idx_rev_edited_by` (`edited_by`),
    CONSTRAINT `fk_rev_edited_by`
        FOREIGN KEY (`edited_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Safe Email Delivery Audit Log table (never stores SMTP credentials or tokens)
CREATE TABLE IF NOT EXISTS `email_logs` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `recipient_user_id` INT(10) UNSIGNED DEFAULT NULL,
    `recipient_email` VARCHAR(190) NOT NULL,
    `recipient_role` VARCHAR(30) NOT NULL DEFAULT 'user',
    `event_key` VARCHAR(80) NOT NULL,
    `entity_type` VARCHAR(30) DEFAULT NULL,
    `entity_id` INT(10) UNSIGNED DEFAULT NULL,
    `subject` VARCHAR(255) NOT NULL,
    `status` VARCHAR(20) NOT NULL,
    `error_summary` VARCHAR(255) DEFAULT NULL,
    `dedup_key` VARCHAR(120) DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_email_logs_event` (`event_key`, `entity_type`, `entity_id`, `created_at`),
    KEY `idx_email_logs_dedup` (`dedup_key`),
    KEY `idx_email_logs_status` (`status`, `created_at`),
    KEY `idx_email_logs_user` (`recipient_user_id`),
    CONSTRAINT `fk_email_logs_user`
        FOREIGN KEY (`recipient_user_id`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Default setting key for Administrator Notification Gmail Address
INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`, `setting_label`, `setting_group`)
VALUES ('admin_notification_email', '', 'Administrator Notification Gmail Address', 'notifications');
