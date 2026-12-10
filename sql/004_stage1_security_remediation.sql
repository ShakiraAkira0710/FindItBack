-- =============================================================================
-- FindItBack — Stage 1: Security Remediation Migration
-- Database: findly_db
-- Safe, non-destructive additive migration.
-- =============================================================================

USE findly_db;

CREATE TABLE IF NOT EXISTS login_attempts (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip_address VARCHAR(45) NOT NULL,
  identifier_hash CHAR(64) NOT NULL COMMENT 'SHA-256 hash of normalized login identifier; never stores passwords or tokens',
  failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
  last_failed_at DATETIME NULL,
  locked_until DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_login_attempt_scope (ip_address, identifier_hash),
  KEY idx_login_attempts_locked_until (locked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
