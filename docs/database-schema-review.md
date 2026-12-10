# FindItBack database schema review (Stage 2)

This document describes the **proposed** schema in `sql/001_schema.sql`.

**Status:** review only. The SQL file has **not** been executed. No database or table was created, dropped, or imported. The unrelated `kitech` database and MariaDB system schemas were not modified.

**Live connection today:** `config/config.php` still points at `findly_db`. MariaDB currently returns `Unknown database 'findly_db'`. Importing this file is the intended later fix, after approval.

**File backup (Stage 2):** `C:\xampp\htdocs\_backups\LostandFoundSystem_20261024_170630`
SHA-256 hashes of all original PHP, CSS, JavaScript, configuration, and admin files matched the live copies at backup time. Six existing `uploads/*.webp` files were included. `C:\xampp\mysql\data` was not copied or changed.

---

## 1. Purpose of each table

### `users`

Campus accounts for students and administrators.

Used for registration, login, report ownership, claim ownership, notification recipients, and the admin student list.

Current PHP never inserts `role`; the table default `'user'` is required so public registration cannot self-assign admin.

### `items`

Lost-item and found-item **reports**.

Public pages only list rows with `status = 'approved'`. New reports must start as `'pending'` so they are not visible until an administrator reviews them.

### `claims`

Ownership requests against a report.

`message` is the ownership explanation the current claim form already stores. `evidence` is reserved for private identifying details that must not appear on public item pages.

### `notifications`

In-app messages for a single recipient (`user_id`).

May optionally point at a related report (`item_id`) and a relative URL (`link`).

### `audit_logs` (new, unused)

Intended for later recording of admin decisions (report review, claim decisions, account status changes). **No current PHP file queries this table.** Creating it does not break existing queries.

---

## 2. Relationships

```
users 1 â”€â”€< items.user_id          (reporter)
users 1 â”€â”€< items.reviewed_by      (admin; nullable)
users 1 â”€â”€< claims.user_id         (claimant)
users 1 â”€â”€< claims.reviewed_by     (admin; nullable)
users 1 â”€â”€< notifications.user_id  (recipient)
users 1 â”€â”€< audit_logs.actor_user_id

items 1 â”€â”€< claims.item_id
items 1 â”€â”€< notifications.item_id  (nullable; SET NULL if the item row is removed later)
```

Delete rules:

| Foreign key | On delete | Reason |
|---|---|---|
| `items.user_id` | RESTRICT | Do not silently erase reports if a user row is removed |
| `claims.item_id` / `claims.user_id` | RESTRICT | Keep claim history |
| `notifications.user_id` | CASCADE | Notifications belong to that account |
| `notifications.item_id` | SET NULL | Keep the message if a report is later removed |
| `reviewed_by` / `actor_user_id` | SET NULL | Preserve history if an admin account is removed |

There is no university student-directory table and no external authentication service.

---

## 3. Assumptions

No original `.sql` dump was found. The following defaults are **inferred** because current `INSERT` statements omit the columns:

| Column | Assumed default | Why |
|---|---|---|
| `users.role` | `'user'` | `register.php` inserts only name, email, password |
| `items.status` | `'pending'` | `report.php` does not set status; admin and public pages treat new work as pending vs approved |
| `claims.status` | `'pending'` | `item.php` inserts only item_id, user_id, message |
| `notifications.is_read` | `0` | helper insert does not set `is_read` |
| `*.created_at` | `CURRENT_TIMESTAMP` | every list query orders by `created_at` |

Additional unused-but-justified columns (`student_id`, `account_status`, `review_notes`, `reviewed_by`, `evidence`, `notifications.title`, `audit_logs`) have defaults or are nullable so **existing INSERT lists still succeed**.

Column types and lengths follow form `maxlength` attributes where present (`name` 100, `email` 150, `title` 150, `location` 255). Password column length 255 is assumed for `password_hash()` output; that is a standard PHP assumption, not recovered from a dump.

---

## 4. How the schema supports the existing PHP

Role and status **strings stay as the current application already uses them**. No coordinated rename to `student` / `resolved` is included in this file.

### Registration and login

| File | SQL | Schema support |
|---|---|---|
| `register.php` | `INSERT INTO users (name, email, password)` | Those three columns exist; unique `email`; `role` defaults to `'user'` |
| `register.php` | catch duplicate email | `UNIQUE (email)` |
| `login.php` | `SELECT * FROM users WHERE email = ?` | `email`, `password`, `role`, `id`, `name` present |
| `create_admin.php` | `UPDATE users SET role = 'admin' WHERE email = ?` | `role` is a string column |

### Item reporting

| File | SQL | Schema support |
|---|---|---|
| `report.php` | `INSERT INTO items (user_id, title, description, category, location, item_date, type, image)` | Exact column names; `image` nullable; `status` defaults to `'pending'` |
| `dashboard.php` | `SELECT * FROM items WHERE user_id = ? ORDER BY created_at DESC` | `user_id`, `created_at`, `title`, `type`, `location`, `status` |

### Public browsing and search

| File | SQL | Schema support |
|---|---|---|
| `index.php`, `browse_items.php` | `SELECT items.*, users.name AS reporter ... WHERE items.status = 'approved'` | Join on `items.user_id = users.id`; public filter uses `'approved'` |
| `index.php` | `title` / `description` / `location` `LIKE` | those columns exist |
| `browse_items.php` | `title` / `category` / `location` `LIKE` | those columns exist |
| both | `items.type` `lost`/`found` | `type` VARCHAR |
| `index.php` | `SELECT DISTINCT category FROM items WHERE status = 'approved'` | `category`, `status` |
| `item.php` | `WHERE items.id = ? AND items.status = 'approved'` | pending/rejected/hidden/returned stay off the public detail page |

### Claims

| File | SQL | Schema support |
|---|---|---|
| `item.php` | `SELECT id FROM claims WHERE item_id = ? AND user_id = ? AND status IN ('pending', 'approved')` | those columns and values |
| `item.php` | `INSERT INTO claims (item_id, user_id, message)` | exact names; `status` defaults to `'pending'` |
| `my_claims.php`, `dashboard.php` | `claims.*` joined to `items.title` / `type` | join keys and `created_at` |
| `admin/claims.php` | join claims + items + users; `FOR UPDATE` | InnoDB; `items.status AS item_status` |
| `admin/claims.php` | set claim status to `'approved'`, `'rejected'`, `'completed'` | allowed by VARCHAR; not restricted by ENUM |
| `admin/claims.php` | `UPDATE items SET status = 'returned' WHERE id = ? AND status = 'approved'` | `'returned'` is a documented item status |

No unique constraint was placed on `(item_id, user_id)` for all rows. After a **rejected** claim, current PHP allows a new claim. A full unique key would have blocked that.

### Notifications

| File | SQL | Schema support |
|---|---|---|
| `includes/notifications.php` | `INSERT INTO notifications (user_id, item_id, message, link)` | exact names; `item_id` and `link` nullable; `is_read` defaults to 0 |
| `notifications.php` | `SELECT id, item_id, message, link, is_read, created_at WHERE user_id = ?` | all selected columns exist |
| `notifications.php` | `UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?` | `is_read`, scoped by recipient |

### Admin item management

| File | SQL | Schema support |
|---|---|---|
| `admin/index.php` | counts on `items` / `items.status` / `claims.status` / `users.role = 'user'` | those values exist |
| `admin/items.php` | `SELECT id, user_id, title, type, category, status` then `UPDATE items SET status = ?` | columns exist; values include `'hidden'` and `'returned'` |

**Runtime note:** `admin/items.php` currently has a PHP parse error (`Unclosed '{' on line 32`). The SQL in that file is valid against this schema, but the page cannot run until a later code fix (not part of Stage 2).

### Admin claim management

Covered above. Claim `'completed'` is kept because `admin/claims.php` writes it. That is **not** in the later recommended trio (`pending` / `approved` / `rejected`); changing it needs a coordinated PHP update.

### User management

| File | SQL | Schema support |
|---|---|---|
| `admin/users.php` | `SELECT id, name, email, role, created_at FROM users ORDER BY created_at DESC` | exact columns |
| `admin/index.php` | `COUNT(*) FROM users WHERE role = 'user'` | default role `'user'` |

`account_status` and `student_id` are **not** read or written by current PHP.

---

## 5. Incompatibilities and gaps that still need code (not this SQL)

These are **not** schema import blockers. They are application gaps to fix in later stages:

1. **`findly_db` does not exist yet.** Connection will keep failing until this file is imported (after approval).
2. **`admin/items.php` does not parse.** Report review cannot be tested until that file is repaired.
3. **Role name:** PHP uses `'user'`, not `'student'`. Keep `'user'` until a planned rename of both SQL and PHP.
4. **Item status `'hidden'`** is used by admin report actions but is not in the later recommended set. Kept for compatibility.
5. **Claim status `'completed'`** is used when marking an item returned. Kept for compatibility. A later change could keep claim `'approved'` and only set item `'returned'`.
6. **`'resolved'`** is allowed as a future string in comments only; current PHP never writes it.
7. **`account_status` is unused.** Disabled accounts could still log in until `login.php` checks this column.
8. **`student_id` is unused.** Registration does not collect it.
9. **`evidence`, `review_notes`, `reviewed_by` are unused.** Current claim INSERT only stores `message`; admin updates only change `status`.
10. **`notifications.title` is unused.** The helper only stores `message`.
11. **`audit_logs` is unused.**
12. **No duplicate-notification unique key.** Retrying an admin action can insert another notification (current PHP behaviour).
13. **Claims on lost items** are allowed by `item.php`; the schema does not forbid them (type lives on `items`, not a check constraint).
14. **Admin can mark a report `'returned'` without an approved claim** (`admin/items.php`). The schema does not encode that workflow rule.
15. **`create_admin.php` remains a public privilege-escalation page.** Schema cannot fix that.
16. Dashboard session key mismatch (`user_name` vs `name`) is PHP-only.

Foreign-key problems **in this proposed empty database:** none. There is no existing `findly_db` data that could violate FKs.

---

## 6. Safe later import through phpMyAdmin (do not do this in Stage 2)

Wait for explicit approval before any of these steps.

1. Start Apache and MySQL in XAMPP.
2. Confirm in phpMyAdmin that `findly_db` still does **not** exist, and that you will not select `kitech`, `mysql`, `phpmyadmin`, or `performance_schema`.
3. Open phpMyAdmin â†’ **Import**.
4. Choose `C:\xampp\htdocs\LostandFoundSystem\sql\001_schema.sql`.
5. Leave â€œDo not use AUTO_INCREMENT for zero valuesâ€ as default; character set **utf8mb4**.
6. Run the import. Expected objects: database `findly_db` and tables `users`, `items`, `claims`, `notifications`, `audit_logs`.
7. If `findly_db` were created empty in a previous attempt, `CREATE DATABASE IF NOT EXISTS` and `CREATE TABLE IF NOT EXISTS` will not drop data. They also **will not alter** tables that already exist with a different structure.
8. Do **not** use â€œDrop tablesâ€ import options.
9. After import, `config/config.php` already uses `DB_NAME` `findly_db` with `root` and an empty password (local XAMPP default). No password is stored in this SQL file.
10. Create the first admin later by registering a student account, then using a **protected** promotion method. Do not put a password in SQL.

If the import must be rolled back after approval, the safe rollback is `DROP DATABASE findly_db;` **only after a fresh confirmation**, and never by deleting `C:\xampp\mysql\data`.

---

## Validation summary

| Check | Result |
|---|---|
| Every current table name (`users`, `items`, `claims`, `notifications`) | Present |
| Every column referenced by current INSERT/SELECT/UPDATE | Present, same names |
| Defaults for omitted INSERT columns | Documented and set |
| Role/status strings vs current PHP | Compatible (`user`/`admin`; item `hidden`/`returned`; claim `completed`) |
| Extra upgrade columns | Nullable or defaulted; current PHP can ignore them |
| Destructive SQL in `001_schema.sql` | None (`DROP`/`TRUNCATE` not used) |
| Executed against MariaDB in Stage 2 | **No** |
