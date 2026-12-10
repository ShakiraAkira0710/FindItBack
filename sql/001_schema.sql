-- =============================================================================
-- FindItBack — proposed schema (Stage 2)
-- Database name: findly_db  (matches config/config.php)
--
-- REVIEW ONLY. Do not import until approved.
-- This file is not executed by the application.
--
-- Safety:
--   * No DROP DATABASE, DROP TABLE, or TRUNCATE statements.
--   * Does not reference the unrelated `kitech` database.
--   * CREATE DATABASE IF NOT EXISTS will not overwrite an existing schema.
--   * CREATE TABLE IF NOT EXISTS will not replace existing tables.
--
-- Compatibility with current PHP (do not rename these columns):
--   users:  id, name, email, password, role, created_at
--   items:  id, user_id, title, description, category, location,
--           item_date, type, image, status, created_at
--   claims: id, item_id, user_id, message, status, created_at
--   notifications: id, user_id, item_id, message, link, is_read, created_at
--
-- Role values used by existing PHP: 'user', 'admin'
--   (login.php, auth.php, admin/index.php). Not 'student'.
--
-- Item status values used by existing PHP:
--   pending, approved, rejected, hidden, returned
--
-- Claim status values used by existing PHP:
--   pending, approved, rejected, completed
--
-- Assumptions (not recovered from a dump; inferred from INSERT statements
-- that omit these columns):
--   users.role            DEFAULT 'user'
--   items.status          DEFAULT 'pending'
--   claims.status         DEFAULT 'pending'
--   notifications.is_read DEFAULT 0
--   created_at            DEFAULT CURRENT_TIMESTAMP
-- =============================================================================

CREATE DATABASE IF NOT EXISTS findly_db
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE findly_db;

-- -----------------------------------------------------------------------------
-- users
-- Registration (register.php) inserts only: name, email, password
-- Login (login.php) selects * and uses password + role
-- Admin users list (admin/users.php) reads id, name, email, role, created_at
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  -- student_id is optional campus identifier supplied by the user.
  -- Not verified against any university directory. Unused by current PHP.
  student_id VARCHAR(50) NULL,
  email VARCHAR(150) NOT NULL,
  password VARCHAR(255) NOT NULL COMMENT 'password_hash() output only; never store plaintext',
  -- Existing PHP compares role to ''user'' and ''admin''.
  role VARCHAR(20) NOT NULL DEFAULT 'user',
  -- Unused by current login/register. Planned for disable/reactivate.
  account_status VARCHAR(20) NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_student_id (student_id),
  KEY idx_users_role (role),
  KEY idx_users_account_status (account_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- items  (lost/found reports)
-- report.php INSERT columns: user_id, title, description, category, location,
--                            item_date, type, image
-- Public browse filters status = 'approved'
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS items (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  title VARCHAR(150) NOT NULL,
  description TEXT NOT NULL,
  category VARCHAR(100) NOT NULL,
  location VARCHAR(255) NOT NULL,
  item_date DATE NOT NULL,
  -- Existing PHP uses 'lost' and 'found'
  type VARCHAR(10) NOT NULL,
  -- Relative path such as uploads/<random>.webp ; NULL when no photo
  image VARCHAR(255) NULL,
  -- Existing PHP: pending, approved, rejected, hidden, returned
  -- 'resolved' is reserved for a later coordinated code change; unused now.
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  reviewed_by INT UNSIGNED NULL COMMENT 'admin user id; unused by current PHP',
  review_notes TEXT NULL COMMENT 'internal notes; unused by current PHP',
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_items_user_id (user_id),
  KEY idx_items_status (status),
  KEY idx_items_type (type),
  KEY idx_items_category (category),
  KEY idx_items_item_date (item_date),
  KEY idx_items_created_at (created_at),
  KEY idx_items_status_created (status, created_at),
  KEY idx_items_reviewed_by (reviewed_by),
  CONSTRAINT fk_items_user
    FOREIGN KEY (user_id) REFERENCES users (id)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_items_reviewed_by
    FOREIGN KEY (reviewed_by) REFERENCES users (id)
    ON UPDATE CASCADE
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- claims
-- item.php INSERT columns: item_id, user_id, message
-- Duplicate active claims are currently enforced in PHP, not by a UNIQUE key,
-- because rejected claims may be resubmitted (item.php checks pending/approved).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS claims (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  message TEXT NOT NULL COMMENT 'ownership explanation shown to admins',
  -- Private identifying details. Unused by current item.php INSERT.
  evidence TEXT NULL,
  -- Existing PHP: pending, approved, rejected, completed
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  reviewed_by INT UNSIGNED NULL,
  review_notes TEXT NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_claims_item_id (item_id),
  KEY idx_claims_user_id (user_id),
  KEY idx_claims_status (status),
  KEY idx_claims_created_at (created_at),
  KEY idx_claims_item_user_status (item_id, user_id, status),
  KEY idx_claims_reviewed_by (reviewed_by),
  CONSTRAINT fk_claims_item
    FOREIGN KEY (item_id) REFERENCES items (id)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_claims_user
    FOREIGN KEY (user_id) REFERENCES users (id)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_claims_reviewed_by
    FOREIGN KEY (reviewed_by) REFERENCES users (id)
    ON UPDATE CASCADE
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- notifications
-- includes/notifications.php INSERT columns: user_id, item_id, message, link
-- notifications.php SELECT: id, item_id, message, link, is_read, created_at
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notifications (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  item_id INT UNSIGNED NULL,
  -- Unused by current createNotification(); nullable so existing INSERT works.
  title VARCHAR(150) NULL,
  message TEXT NOT NULL,
  link VARCHAR(255) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_notifications_user_id (user_id),
  KEY idx_notifications_user_read (user_id, is_read),
  KEY idx_notifications_item_id (item_id),
  KEY idx_notifications_created_at (created_at),
  CONSTRAINT fk_notifications_user
    FOREIGN KEY (user_id) REFERENCES users (id)
    ON UPDATE CASCADE
    ON DELETE CASCADE,
  CONSTRAINT fk_notifications_item
    FOREIGN KEY (item_id) REFERENCES items (id)
    ON UPDATE CASCADE
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- audit_logs
-- Not referenced by any current PHP query. Added for future admin actions.
-- Safe for the live app: unused tables do not break existing statements.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS audit_logs (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_user_id INT UNSIGNED NULL,
  action VARCHAR(80) NOT NULL,
  entity_type VARCHAR(40) NOT NULL,
  entity_id INT UNSIGNED NULL,
  details TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_actor (actor_user_id),
  KEY idx_audit_entity (entity_type, entity_id),
  KEY idx_audit_created_at (created_at),
  CONSTRAINT fk_audit_actor
    FOREIGN KEY (actor_user_id) REFERENCES users (id)
    ON UPDATE CASCADE
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
