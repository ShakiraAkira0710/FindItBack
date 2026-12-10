-- =============================================================================
-- FindItBack — Stage 2: User Verification, Claim Security & Admin Monitoring
-- Database: findly_db
-- Safe, backward-compatible migration. Preserves all existing records.
-- =============================================================================

USE findly_db;

-- 1. Enhance users table with student/staff classification and identity verification
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS user_type VARCHAR(20) NOT NULL DEFAULT 'student' AFTER role,
  ADD COLUMN IF NOT EXISTS contact_number VARCHAR(30) NULL AFTER email,
  ADD COLUMN IF NOT EXISTS college_department VARCHAR(150) NULL AFTER contact_number,
  ADD COLUMN IF NOT EXISTS academic_program VARCHAR(150) NULL AFTER college_department,
  ADD COLUMN IF NOT EXISTS year_level VARCHAR(30) NULL AFTER academic_program,
  ADD COLUMN IF NOT EXISTS section VARCHAR(50) NULL AFTER year_level,
  ADD COLUMN IF NOT EXISTS department_office VARCHAR(150) NULL AFTER section,
  ADD COLUMN IF NOT EXISTS position VARCHAR(100) NULL AFTER department_office,
  ADD COLUMN IF NOT EXISTS id_image VARCHAR(255) NULL AFTER position,
  ADD COLUMN IF NOT EXISTS verification_status VARCHAR(30) NOT NULL DEFAULT 'pending' AFTER id_image,
  ADD COLUMN IF NOT EXISTS verification_notes TEXT NULL AFTER verification_status,
  ADD COLUMN IF NOT EXISTS verified_at DATETIME NULL AFTER verification_notes,
  ADD COLUMN IF NOT EXISTS verified_by INT UNSIGNED NULL AFTER verified_at,
  ADD KEY IF NOT EXISTS idx_users_user_type (user_type),
  ADD KEY IF NOT EXISTS idx_users_verification_status (verification_status);

-- 2. Enhance items table with distinct identifying characteristics
ALTER TABLE items
  ADD COLUMN IF NOT EXISTS identifying_features TEXT NULL AFTER description;

-- 3. Enhance claims table with supporting attachments and formal item release tracking
ALTER TABLE claims
  ADD COLUMN IF NOT EXISTS attachment VARCHAR(255) NULL AFTER evidence,
  ADD COLUMN IF NOT EXISTS released_at DATETIME NULL AFTER reviewed_at,
  ADD COLUMN IF NOT EXISTS released_by INT UNSIGNED NULL AFTER released_at,
  ADD COLUMN IF NOT EXISTS release_notes TEXT NULL AFTER released_by,
  ADD KEY IF NOT EXISTS idx_claims_released_by (released_by);

-- 4. Preserve existing accounts by grandfathering them as verified so active demo users are not locked out
UPDATE users
SET verification_status = 'verified',
    verified_at = NOW()
WHERE verification_status = 'pending';
