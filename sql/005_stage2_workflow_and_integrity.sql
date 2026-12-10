-- =============================================================================
-- FindItBack — Stage 2: Workflow Integrity, Disposition, Evidence & DB Constraints
-- Target DB: findly_db (10.4.32-MariaDB)
-- Safe, non-destructive additive migration preserving all existing records.
-- =============================================================================

-- 1. Users: token lookup indexes & verified_by foreign key
ALTER TABLE users
  ADD KEY IF NOT EXISTS idx_users_verified_by (verified_by),
  ADD KEY IF NOT EXISTS idx_users_email_verification_token (email_verification_token),
  ADD KEY IF NOT EXISTS idx_users_password_reset_token (password_reset_token),
  ADD CONSTRAINT fk_users_verified_by
    FOREIGN KEY (verified_by) REFERENCES users (id)
    ON DELETE SET NULL ON UPDATE CASCADE;

-- 2. Items: separate confidential ownership clues, owner withdrawal tracking, and custody disposition
ALTER TABLE items
  ADD COLUMN IF NOT EXISTS private_verification_details TEXT NULL AFTER identifying_features,
  ADD COLUMN IF NOT EXISTS withdrawal_reason VARCHAR(255) NULL AFTER status,
  ADD COLUMN IF NOT EXISTS withdrawn_at DATETIME NULL AFTER withdrawal_reason,
  ADD COLUMN IF NOT EXISTS disposition_status VARCHAR(60) NULL AFTER reviewed_at,
  ADD COLUMN IF NOT EXISTS disposition_notes TEXT NULL AFTER disposition_status,
  ADD COLUMN IF NOT EXISTS disposed_at DATETIME NULL AFTER disposition_notes,
  ADD COLUMN IF NOT EXISTS disposed_by INT UNSIGNED NULL AFTER disposed_at,
  ADD KEY IF NOT EXISTS idx_items_disposition_status (disposition_status),
  ADD KEY IF NOT EXISTS idx_items_disposed_by (disposed_by),
  ADD CONSTRAINT fk_items_disposed_by
    FOREIGN KEY (disposed_by) REFERENCES users (id)
    ON DELETE SET NULL ON UPDATE CASCADE;

-- Preserve any historical confidential clues stored in review_notes before Stage 2
UPDATE items
SET private_verification_details = TRIM(SUBSTRING(review_notes, CHAR_LENGTH('[Confidential Verification Details]:') + 1)),
    review_notes = NULL
WHERE private_verification_details IS NULL
  AND review_notes LIKE '[Confidential Verification Details]:%';

-- Clear outdated schema comments on reviewed_by and review_notes
ALTER TABLE items
  MODIFY COLUMN reviewed_by INT UNSIGNED NULL COMMENT 'Admin user id who reviewed this report',
  MODIFY COLUMN review_notes TEXT NULL COMMENT 'Internal admin review notes';

-- 3. Claims: supplemental evidence workflow, released_by FK, and single-active-approval DB guard
ALTER TABLE claims
  ADD COLUMN IF NOT EXISTS secondary_attachment VARCHAR(255) NULL AFTER attachment,
  ADD COLUMN IF NOT EXISTS evidence_requested_at DATETIME NULL AFTER review_notes,
  ADD COLUMN IF NOT EXISTS evidence_request_note TEXT NULL AFTER evidence_requested_at,
  ADD COLUMN IF NOT EXISTS evidence_submitted_at DATETIME NULL AFTER evidence_request_note,
  ADD CONSTRAINT fk_claims_released_by
    FOREIGN KEY (released_by) REFERENCES users (id)
    ON DELETE SET NULL ON UPDATE CASCADE;

ALTER TABLE claims
  ADD COLUMN IF NOT EXISTS active_approved_item_id INT UNSIGNED
    GENERATED ALWAYS AS (CASE WHEN status IN ('approved', 'completed') THEN item_id ELSE NULL END) PERSISTENT AFTER item_id,
  ADD UNIQUE KEY IF NOT EXISTS uq_claims_single_active_approval (active_approved_item_id);
