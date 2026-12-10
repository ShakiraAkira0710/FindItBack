-- =============================================================================
-- FindItBack — Rollback for 006_ssg_workflow_integration.sql
-- Safely reverses schema additions from SSG Workflow Integration.
-- Warning: Demotes any role='ssg' accounts back to 'user' before column drop.
-- =============================================================================

USE findly_db;

UPDATE users SET role = 'user' WHERE role = 'ssg';
UPDATE claims SET status = 'pending' WHERE status = 'under_verification';

ALTER TABLE claims
  DROP FOREIGN KEY fk_claims_verification_started_by,
  DROP INDEX idx_claims_verification_started_by,
  DROP COLUMN IF EXISTS released_to_id_number,
  DROP COLUMN IF EXISTS released_to,
  DROP COLUMN IF EXISTS verification_started_at,
  DROP COLUMN IF EXISTS verification_started_by;

ALTER TABLE items
  DROP FOREIGN KEY fk_items_updated_by,
  DROP FOREIGN KEY fk_items_released_to_user,
  DROP FOREIGN KEY fk_items_released_by,
  DROP FOREIGN KEY fk_items_published_by,
  DROP FOREIGN KEY fk_items_received_by,
  DROP FOREIGN KEY fk_items_finder_user,
  DROP INDEX idx_items_updated_by,
  DROP INDEX idx_items_released_to_user_id,
  DROP INDEX idx_items_released_by,
  DROP INDEX idx_items_published_by,
  DROP INDEX idx_items_received_by,
  DROP INDEX idx_items_finder_user_id,
  DROP INDEX idx_items_custody_status,
  DROP COLUMN IF EXISTS updated_by,
  DROP COLUMN IF EXISTS release_notes,
  DROP COLUMN IF EXISTS released_at,
  DROP COLUMN IF EXISTS released_to_id_number,
  DROP COLUMN IF EXISTS released_to_user_id,
  DROP COLUMN IF EXISTS released_to,
  DROP COLUMN IF EXISTS released_by,
  DROP COLUMN IF EXISTS published_at,
  DROP COLUMN IF EXISTS published_by,
  DROP COLUMN IF EXISTS received_at,
  DROP COLUMN IF EXISTS received_by,
  DROP COLUMN IF EXISTS internal_notes,
  DROP COLUMN IF EXISTS storage_location,
  DROP COLUMN IF EXISTS finder_contact,
  DROP COLUMN IF EXISTS finder_id_number,
  DROP COLUMN IF EXISTS finder_name,
  DROP COLUMN IF EXISTS finder_user_id,
  DROP COLUMN IF EXISTS custody_status;

DROP TABLE IF EXISTS system_settings;

ALTER TABLE users
  DROP FOREIGN KEY fk_users_ssg_authorized_by,
  DROP INDEX idx_users_ssg_authorized_by,
  DROP COLUMN IF EXISTS ssg_authorized_at,
  DROP COLUMN IF EXISTS ssg_authorized_by,
  DROP COLUMN IF EXISTS ssg_designation;
