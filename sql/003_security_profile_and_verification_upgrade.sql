-- =============================================================================
-- FindItBack — Stage 3: Profile Pictures, Email Verification, Normalized Unique
-- Institutional IDs, Name Matching & Self-Service Password Reset
-- Database: findly_db
-- Safe, backward-compatible, non-destructive migration.
-- =============================================================================

USE findly_db;

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS normalized_student_id VARCHAR(50) NULL AFTER student_id,
  ADD COLUMN IF NOT EXISTS profile_picture VARCHAR(255) NULL AFTER id_image,
  ADD COLUMN IF NOT EXISTS email_verification_status VARCHAR(20) NOT NULL DEFAULT 'unverified' AFTER verification_status,
  ADD COLUMN IF NOT EXISTS email_verification_token VARCHAR(64) NULL AFTER email_verification_status,
  ADD COLUMN IF NOT EXISTS email_verified_at DATETIME NULL AFTER email_verification_token,
  ADD COLUMN IF NOT EXISTS id_printed_name VARCHAR(120) NULL AFTER verified_by,
  ADD COLUMN IF NOT EXISTS password_reset_token VARCHAR(64) NULL AFTER password,
  ADD COLUMN IF NOT EXISTS password_reset_expires DATETIME NULL AFTER password_reset_token,
  ADD UNIQUE KEY IF NOT EXISTS uq_users_normalized_student_id (normalized_student_id),
  ADD KEY IF NOT EXISTS idx_users_email_verification_status (email_verification_status);

-- Populate normalized_student_id safely for any existing accounts with student_id (only when unique)
UPDATE users u
JOIN (
    SELECT UPPER(REGEXP_REPLACE(TRIM(student_id), '[^A-Za-z0-9]', '')) AS norm_id, MIN(id) AS min_id, COUNT(*) AS cnt
    FROM users
    WHERE student_id IS NOT NULL AND TRIM(student_id) != ''
    GROUP BY norm_id
    HAVING cnt = 1
) t ON u.id = t.min_id
SET u.normalized_student_id = t.norm_id
WHERE u.normalized_student_id IS NULL;

-- Preserve existing verified administrator/grandfathered accounts' email verification status
UPDATE users
SET email_verification_status = 'verified',
    email_verified_at = COALESCE(email_verified_at, NOW())
WHERE (role = 'admin' OR verification_status = 'verified')
  AND email_verification_status = 'unverified';
