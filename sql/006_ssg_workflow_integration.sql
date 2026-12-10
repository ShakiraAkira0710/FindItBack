-- =============================================================================
-- FindItBack — SSG Lost & Found Workflow Integration Migration
-- Target DB: findly_db (MariaDB 10.4.x)
-- Non-destructive additive migration preserving all existing accounts, items,
-- claims, notifications, uploads, and audit logs.
-- Reversal script: sql/006_ssg_workflow_integration_rollback.sql
-- =============================================================================

USE findly_db;

-- 1. Users: support controlled SSG custodian role ('ssg') & authorization metadata
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS ssg_designation VARCHAR(120) NULL DEFAULT NULL AFTER role,
  ADD COLUMN IF NOT EXISTS ssg_authorized_by INT UNSIGNED NULL DEFAULT NULL AFTER ssg_designation,
  ADD COLUMN IF NOT EXISTS ssg_authorized_at DATETIME NULL DEFAULT NULL AFTER ssg_authorized_by,
  ADD KEY IF NOT EXISTS idx_users_ssg_authorized_by (ssg_authorized_by),
  ADD CONSTRAINT fk_users_ssg_authorized_by
    FOREIGN KEY (ssg_authorized_by) REFERENCES users (id)
    ON DELETE SET NULL ON UPDATE CASCADE;

-- 2. System Settings table for Administrator portal configuration
CREATE TABLE IF NOT EXISTS system_settings (
  setting_key VARCHAR(64) NOT NULL,
  setting_value TEXT NOT NULL,
  setting_label VARCHAR(150) NOT NULL,
  setting_group VARCHAR(40) NOT NULL DEFAULT 'general',
  updated_by INT UNSIGNED NULL DEFAULT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key),
  KEY idx_settings_group (setting_group),
  KEY idx_settings_updated_by (updated_by),
  CONSTRAINT fk_settings_updated_by
    FOREIGN KEY (updated_by) REFERENCES users (id)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO system_settings (setting_key, setting_value, setting_label, setting_group) VALUES
  ('custody_office_name', 'Supreme Student Government (SSG) Office', 'Physical Custody Office Name', 'custody'),
  ('custody_office_location', 'SSG Office, Cebu Technological University - Daanbantayan Campus', 'Office Pickup Location', 'custody'),
  ('custody_office_hours', 'Monday to Friday, 8:00 AM - 5:00 PM', 'Office Receiving & Pickup Hours', 'custody'),
  ('unclaimed_review_days', '60', 'Days Before Unclaimed Retention Review', 'retention'),
  ('unclaimed_critical_days', '90', 'Days Before Extended/OSAS Disposition Review', 'retention'),
  ('require_claim_evidence', '1', 'Require Confidential Ownership Clues on Claims (1=Yes, 0=No)', 'claims');

-- 3. Items: SSG physical custody, private finder records, publication & release metadata
ALTER TABLE items
  ADD COLUMN IF NOT EXISTS custody_status VARCHAR(30) NOT NULL DEFAULT 'none' AFTER status,
  ADD COLUMN IF NOT EXISTS finder_user_id INT UNSIGNED NULL DEFAULT NULL AFTER user_id,
  ADD COLUMN IF NOT EXISTS finder_name VARCHAR(120) NULL DEFAULT NULL AFTER finder_user_id,
  ADD COLUMN IF NOT EXISTS finder_id_number VARCHAR(50) NULL DEFAULT NULL AFTER finder_name,
  ADD COLUMN IF NOT EXISTS finder_contact VARCHAR(50) NULL DEFAULT NULL AFTER finder_id_number,
  ADD COLUMN IF NOT EXISTS storage_location VARCHAR(150) NULL DEFAULT NULL AFTER location,
  ADD COLUMN IF NOT EXISTS internal_notes TEXT NULL AFTER private_verification_details,
  ADD COLUMN IF NOT EXISTS received_by INT UNSIGNED NULL DEFAULT NULL AFTER reviewed_at,
  ADD COLUMN IF NOT EXISTS received_at DATETIME NULL DEFAULT NULL AFTER received_by,
  ADD COLUMN IF NOT EXISTS published_by INT UNSIGNED NULL DEFAULT NULL AFTER received_at,
  ADD COLUMN IF NOT EXISTS published_at DATETIME NULL DEFAULT NULL AFTER published_by,
  ADD COLUMN IF NOT EXISTS released_by INT UNSIGNED NULL DEFAULT NULL AFTER published_at,
  ADD COLUMN IF NOT EXISTS released_to VARCHAR(150) NULL DEFAULT NULL AFTER released_by,
  ADD COLUMN IF NOT EXISTS released_to_user_id INT UNSIGNED NULL DEFAULT NULL AFTER released_to,
  ADD COLUMN IF NOT EXISTS released_to_id_number VARCHAR(60) NULL DEFAULT NULL AFTER released_to_user_id,
  ADD COLUMN IF NOT EXISTS released_at DATETIME NULL DEFAULT NULL AFTER released_to_id_number,
  ADD COLUMN IF NOT EXISTS release_notes TEXT NULL AFTER released_at,
  ADD COLUMN IF NOT EXISTS updated_by INT UNSIGNED NULL DEFAULT NULL AFTER release_notes,
  ADD KEY IF NOT EXISTS idx_items_custody_status (custody_status),
  ADD KEY IF NOT EXISTS idx_items_finder_user_id (finder_user_id),
  ADD KEY IF NOT EXISTS idx_items_received_by (received_by),
  ADD KEY IF NOT EXISTS idx_items_published_by (published_by),
  ADD KEY IF NOT EXISTS idx_items_released_by (released_by),
  ADD KEY IF NOT EXISTS idx_items_released_to_user_id (released_to_user_id),
  ADD KEY IF NOT EXISTS idx_items_updated_by (updated_by),
  ADD CONSTRAINT fk_items_finder_user FOREIGN KEY (finder_user_id) REFERENCES users (id) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT fk_items_received_by FOREIGN KEY (received_by) REFERENCES users (id) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT fk_items_published_by FOREIGN KEY (published_by) REFERENCES users (id) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT fk_items_released_by FOREIGN KEY (released_by) REFERENCES users (id) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT fk_items_released_to_user FOREIGN KEY (released_to_user_id) REFERENCES users (id) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT fk_items_updated_by FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL ON UPDATE CASCADE;

-- 4. Claims: support 'under_verification' start tracking and explicit recipient verification fields
ALTER TABLE claims
  ADD COLUMN IF NOT EXISTS verification_started_by INT UNSIGNED NULL DEFAULT NULL AFTER status,
  ADD COLUMN IF NOT EXISTS verification_started_at DATETIME NULL DEFAULT NULL AFTER verification_started_by,
  ADD COLUMN IF NOT EXISTS released_to VARCHAR(150) NULL DEFAULT NULL AFTER released_by,
  ADD COLUMN IF NOT EXISTS released_to_id_number VARCHAR(60) NULL DEFAULT NULL AFTER released_to,
  ADD KEY IF NOT EXISTS idx_claims_verification_started_by (verification_started_by),
  ADD CONSTRAINT fk_claims_verification_started_by
    FOREIGN KEY (verification_started_by) REFERENCES users (id)
    ON DELETE SET NULL ON UPDATE CASCADE;

-- 5. Safe backfill of custody_status and release/publication timestamps on existing rows
UPDATE items
SET custody_status = 'none'
WHERE LOWER(TRIM(type)) = 'lost';

UPDATE items
SET custody_status = 'disposed'
WHERE LOWER(TRIM(type)) = 'found'
  AND disposition_status IN ('transferred_osas', 'donated', 'decommissioned');

UPDATE items i
LEFT JOIN (
    SELECT c1.item_id, c1.user_id, c1.released_by, c1.released_at, c1.release_notes, u.name AS claimant_name, u.student_id AS claimant_sid
    FROM claims c1
    JOIN users u ON u.id = c1.user_id
    WHERE c1.status = 'completed'
) c ON c.item_id = i.id
SET i.custody_status = 'released',
    i.received_at = COALESCE(i.received_at, i.created_at),
    i.published_at = COALESCE(i.published_at, i.reviewed_at, i.created_at),
    i.released_at = COALESCE(i.released_at, c.released_at, i.updated_at),
    i.released_by = COALESCE(i.released_by, c.released_by, i.reviewed_by),
    i.released_to = COALESCE(i.released_to, c.claimant_name),
    i.released_to_user_id = COALESCE(i.released_to_user_id, c.user_id),
    i.released_to_id_number = COALESCE(i.released_to_id_number, c.claimant_sid),
    i.release_notes = COALESCE(i.release_notes, c.release_notes)
WHERE LOWER(TRIM(i.type)) = 'found'
  AND LOWER(TRIM(i.status)) = 'returned'
  AND i.custody_status != 'disposed';

UPDATE items i
SET i.custody_status = CASE
        WHEN EXISTS (SELECT 1 FROM claims c WHERE c.item_id = i.id AND c.status = 'approved') THEN 'ready_for_release'
        ELSE 'published'
    END,
    i.received_at = COALESCE(i.received_at, i.created_at),
    i.published_at = COALESCE(i.published_at, i.reviewed_at, i.created_at),
    i.published_by = COALESCE(i.published_by, i.reviewed_by)
WHERE LOWER(TRIM(i.type)) = 'found'
  AND LOWER(TRIM(i.status)) = 'approved'
  AND (i.disposition_status IS NULL OR i.disposition_status NOT IN ('transferred_osas', 'donated', 'decommissioned'));

UPDATE items
SET custody_status = 'in_custody',
    received_at = COALESCE(received_at, created_at)
WHERE LOWER(TRIM(type)) = 'found'
  AND LOWER(TRIM(status)) IN ('pending', 'hidden')
  AND (disposition_status IS NULL OR disposition_status NOT IN ('transferred_osas', 'donated', 'decommissioned'));
