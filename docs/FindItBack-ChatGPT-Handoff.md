# FindItBack â€” Project Overview and Technical Handoff for ChatGPT

**Project Title:** FindItBack: A Web-Based Student Lost and Found Management System for Cebu Technological University â€“ Daanbantayan Campus
**Workspace:** `C:\xampp\htdocs\LostandFoundSystem`
**Execution Environment:** XAMPP (Apache, MariaDB/MySQL), PHP 8.2, HTML5, CSS3, JavaScript (ES6)
**Database Name:** `findly_db`
**Base URL:** `http://localhost/LostandFoundSystem/`

---

## 1. Project Summary & Architecture

FindItBack is an institutional lost-and-found management portal designed for **Cebu Technological University â€“ Daanbantayan Campus**. It replaces informal and fragmented word-of-mouth recovery methods with a centralized, verified, and moderated web platform.

The system features:
- A responsive public homepage and searchable item catalog with category/keyword filters.
- A student portal for reporting lost and found belongings with photo uploads.
- An asynchronous real-time cross-matching API (`api/check_matches.php`) that detects possible matching items as students fill out report forms.
- A multi-stage claim verification workflow requiring claimants to state private ownership proof.
- An administrative dashboard for reviewing reports, managing item statuses (`pending`, `approved`, `rejected`, `hidden`, `returned`), verifying ownership claims, printing physical custody intake slips (`admin/print_intake.php`) and claim release turnover receipts (`admin/print_receipt.php`), enforcing unclaimed property retention policies (`admin/unclaimed.php`), and exporting datasets to CSV (`admin/export_items.php`, `admin/export_claims.php`).
- A built-in security audit log table (`audit_logs`) and an in-app user notification center (`notifications`).

---

## 2. Directory Structure and File Manifest

```
C:\xampp\htdocs\LostandFoundSystem\
â”œâ”€â”€ admin\                         # Administrator management portal
â”‚   â”œâ”€â”€ audit_logs.php             # System security and admin activity logs
â”‚   â”œâ”€â”€ claims.php                 # Claim review, approval, rejection, and completion
â”‚   â”œâ”€â”€ export_claims.php          # CSV data exporter for claim records
â”‚   â”œâ”€â”€ export_items.php           # CSV data exporter for lost and found items
â”‚   â”œâ”€â”€ index.php                  # Admin dashboard with operational statistics & quick actions
â”‚   â”œâ”€â”€ items.php                  # Item moderation (single & bulk approve, hide, reject, return)
â”‚   â”œâ”€â”€ print_intake.php           # Printable physical custody turnover / intake slip
â”‚   â”œâ”€â”€ print_receipt.php          # Printable property release & claim handover receipt
â”‚   â”œâ”€â”€ unclaimed.php              # 60+ day unclaimed inventory retention & disposition policy
â”‚   â””â”€â”€ users.php                  # User account management, status toggle, and password resets
â”œâ”€â”€ api\
â”‚   â””â”€â”€ check_matches.php          # Asynchronous JSON endpoint for real-time item cross-matching
â”œâ”€â”€ assets\
â”‚   â””â”€â”€ images\                    # Static site images & hero photography
â”‚       â”œâ”€â”€ media_1793592740480_b35c2834.jpg  # Hero card 2: Everyday stationery & items
â”‚       â”œâ”€â”€ media_1793592753284_ec9491e5.jpg  # Hero card 1: School backpack & supplies
â”‚       â”œâ”€â”€ stuff.jpeg             # Preserved backup image
â”‚       â””â”€â”€ things.jpeg            # Preserved backup image
â”œâ”€â”€ config\
â”‚   â”œâ”€â”€ config.php                 # Global constants (DB credentials, BASE_URL) & security headers
â”‚   â””â”€â”€ database.php               # PDO database connection provider with error handling
â”œâ”€â”€ docs\
â”‚   â”œâ”€â”€ database-schema-review.md  # Detailed schema documentation and relationship audit
â”‚   â”œâ”€â”€ FindItBack-ChatGPT-Handoff.md # This comprehensive technical handoff document
â”‚   â””â”€â”€ FindItBack-System-Documentation.md # Formal academic system documentation manuscript
â”œâ”€â”€ includes\
â”‚   â”œâ”€â”€ auth.php                   # Authentication helpers, session timeout, CSRF, and RBAC
â”‚   â”œâ”€â”€ footer.php                 # Global page footer and script inclusion
â”‚   â”œâ”€â”€ header.php                 # Global HTML head, responsive sidebar, topbar, and branding
â”‚   â”œâ”€â”€ icons.php                  # Self-contained zero-dependency inline SVG vector icon renderer
â”‚   â””â”€â”€ notifications.php          # Notification creation helper function
â”œâ”€â”€ sql\
â”‚   â””â”€â”€ 001_schema.sql             # Authoritative database schema definition
â”œâ”€â”€ uploads\                       # User-uploaded item photos
â”‚   â””â”€â”€ .htaccess                  # Directory hardening blocking script execution
â”œâ”€â”€ app.css                        # Secondary card elevation, mobile drawer, and component styles
â”œâ”€â”€ app.js                         # Card interaction effects and mobile drawer toggle logic
â”œâ”€â”€ browse_items.php               # Public catalog with keyword search, category, type filter, & pagination
â”œâ”€â”€ create_admin.php               # Initial administrative setup/bootstrap promotion utility
â”œâ”€â”€ dashboard.php                  # Student dashboard with personal statistics and activity widgets
â”œâ”€â”€ help.php                       # Student & faculty user manual, guidelines, and retention rules
â”œâ”€â”€ index.php                      # Public homepage with modern hero section, quick search, & cards
â”œâ”€â”€ item.php                       # Item detail view, large photo preview, and ownership claim form
â”œâ”€â”€ login.php                      # User & admin login with brute-force lockout protection
â”œâ”€â”€ logout.php                     # Secure session termination and redirection
â”œâ”€â”€ my_claims.php                  # Student tracker for submitted ownership claims and pickup instructions
â”œâ”€â”€ my_reports.php                 # Student tracker for submitted item reports with withdraw action
â”œâ”€â”€ notifications.php              # Student notification center with read-state management
â”œâ”€â”€ profile.php                    # Student profile update and password change interface
â”œâ”€â”€ register.php                   # Public student account registration
â”œâ”€â”€ report.php                     # Lost and found reporting form with photo upload & live match alerts
â””â”€â”€ style.css                      # Primary site stylesheet (typography, hero, layouts, responsive rules)
```

---

## 3. Database Architecture (`findly_db`)

The database consists of **5 relational tables**:

```
users (1) â”€â”€â”€â”€< items (user_id)           [Reporter]
users (1) â”€â”€â”€â”€< items (reviewed_by)       [Moderating Admin]
users (1) â”€â”€â”€â”€< claims (user_id)          [Claimant]
users (1) â”€â”€â”€â”€< claims (reviewed_by)      [Verifying Admin]
users (1) â”€â”€â”€â”€< notifications (user_id)   [Recipient]
users (1) â”€â”€â”€â”€< audit_logs (actor_user_id)

items (1) â”€â”€â”€â”€< claims (item_id)
items (1) â”€â”€â”€â”€< notifications (item_id)
```

### 3.1. Tables and Field Specifications

1. **`users`**
   - `id` (INT UNSIGNED, PK, AUTO_INCREMENT)
   - `name` (VARCHAR(100), NOT NULL)
   - `student_id` (VARCHAR(50), NULL, UNIQUE) â€” Campus student ID number
   - `email` (VARCHAR(150), NOT NULL, UNIQUE)
   - `password` (VARCHAR(255), NOT NULL) â€” BCrypt hash
   - `role` (VARCHAR(20), NOT NULL, DEFAULT `'user'`) â€” Values: `'user'`, `'admin'`
   - `account_status` (VARCHAR(20), NOT NULL, DEFAULT `'active'`) â€” Values: `'active'`, `'deactivated'`
   - `created_at`, `updated_at` (DATETIME)

2. **`items`**
   - `id` (INT UNSIGNED, PK, AUTO_INCREMENT)
   - `user_id` (INT UNSIGNED, FK -> `users.id`, ON DELETE RESTRICT)
   - `title` (VARCHAR(150), NOT NULL)
   - `description` (TEXT, NOT NULL)
   - `category` (VARCHAR(100), NOT NULL)
   - `location` (VARCHAR(255), NOT NULL)
   - `item_date` (DATE, NOT NULL)
   - `type` (VARCHAR(10), NOT NULL) â€” Values: `'lost'`, `'found'`
   - `image` (VARCHAR(255), NULL) â€” e.g., `'uploads/<random_hex>.jpg'`
   - `status` (VARCHAR(20), NOT NULL, DEFAULT `'pending'`) â€” Values: `'pending'`, `'approved'`, `'rejected'`, `'hidden'`, `'returned'`
   - `reviewed_by` (INT UNSIGNED, NULL, FK -> `users.id`, ON DELETE SET NULL)
   - `review_notes` (TEXT, NULL) â€” Stores admin notes, confidential verification clues, or withdrawal reasons
   - `reviewed_at`, `created_at`, `updated_at` (DATETIME)

3. **`claims`**
   - `id` (INT UNSIGNED, PK, AUTO_INCREMENT)
   - `item_id` (INT UNSIGNED, FK -> `items.id`, ON DELETE RESTRICT)
   - `user_id` (INT UNSIGNED, FK -> `users.id`, ON DELETE RESTRICT)
   - `message` (TEXT, NOT NULL) â€” Public statement of ownership
   - `evidence` (TEXT, NULL) â€” Confidential identifying details (serial numbers, distinguishing marks)
   - `status` (VARCHAR(20), NOT NULL, DEFAULT `'pending'`) â€” Values: `'pending'`, `'approved'`, `'rejected'`, `'completed'`
   - `reviewed_by` (INT UNSIGNED, NULL, FK -> `users.id`, ON DELETE SET NULL)
   - `review_notes` (TEXT, NULL) â€” Administrator instructions or rejection rationale
   - `reviewed_at`, `created_at`, `updated_at` (DATETIME)

4. **`notifications`**
   - `id` (INT UNSIGNED, PK, AUTO_INCREMENT)
   - `user_id` (INT UNSIGNED, FK -> `users.id`, ON DELETE CASCADE)
   - `item_id` (INT UNSIGNED, NULL, FK -> `items.id`, ON DELETE SET NULL)
   - `title` (VARCHAR(150), NULL)
   - `message` (TEXT, NOT NULL)
   - `link` (VARCHAR(255), NULL) â€” Target URL (e.g., `'my_claims.php'`, `'my_reports.php'`)
   - `is_read` (TINYINT(1), NOT NULL, DEFAULT 0)
   - `created_at` (DATETIME)

5. **`audit_logs`**
   - `id` (INT UNSIGNED, PK, AUTO_INCREMENT)
   - `actor_user_id` (INT UNSIGNED, NULL, FK -> `users.id`, ON DELETE SET NULL)
   - `action` (VARCHAR(80), NOT NULL) â€” e.g., `'login_success'`, `'create_report'`, `'approve_claim'`, `'reset_user_password'`
   - `entity_type` (VARCHAR(40), NOT NULL) â€” e.g., `'user'`, `'item'`, `'claim'`
   - `entity_id` (INT UNSIGNED, NULL)
   - `details` (TEXT, NULL)
   - `created_at` (DATETIME)

---

## 4. Workflows and Lifecycle Traces

### Workflow 1: Guest Browsing & Discovery
- File: `index.php` and `browse_items.php`
- Queries `items WHERE status = 'approved'`.
- Supports multi-parameter filtering: keyword search (matches `title`, `description`, `location`), category select, item type (`lost` or `found`), and pagination (`12` items/page).
- Unapproved (`pending`), rejected, hidden, or returned items are excluded from public search.

### Workflow 2: Student Registration & Login
- Registration (`register.php`): Validates full name, email uniqueness, optional `student_id` uniqueness, and minimum 8-character password. Automatically assigns `role = 'user'` and `account_status = 'active'`.
- Login (`login.php`): Accepts either email or Student ID. Employs session rate-limiting: 5 failed attempts locks the login form for 15 minutes. Regenerates session ID on success. Redirects admins to `admin/index.php` and students to `dashboard.php` (or a preserved return URL).

### Workflow 3: Reporting an Item & Live Match Detection
- File: `report.php`
- Student selects type (`lost` vs. `found`), title, category, campus location, incident date, public description, optional private verification details, and an optional image (JPG/PNG/WebP <= 3MB).
- Front-end JavaScript asynchronously queries `api/check_matches.php?title=...&category=...&type=...`. The API cross-checks approved items of the opposite type and returns top matches.
- On submit, record is saved with `status = 'pending'`. The student is redirected to `my_reports.php`.

### Workflow 4: Administrative Moderation & Physical Custody
- File: `admin/items.php`
- Admin inspects pending reports.
- For found items turned into the office, admin prints an official **Intake & Turnover Slip** (`admin/print_intake.php`).
- Admin approves (`status = 'approved'`) or rejects with reason (`status = 'rejected'`). Notifications are dispatched automatically.

### Workflow 5: Claiming an Item & Physical Release
- File: `item.php`
- Student views an approved found item and clicks "Claim This Item".
- Claimant provides an ownership explanation and private distinguishing evidence.
- Record inserted into `claims` with `status = 'pending'`.
- Admin reviews claim at `admin/claims.php`:
  - If approved, claimant receives an in-app notification instructing them to bring their Student ID to the campus office.
  - When the item is retrieved in person, admin marks the claim as `completed`, which updates the item to `returned`.
  - Admin prints the **Handover Release Receipt** (`admin/print_receipt.php`).

### Workflow 6: Unclaimed Property Retention Policy
- File: `admin/unclaimed.php`
- Queries found items in custody exceeding 60 days (`DATEDIFF(NOW(), created_at) >= 60`).
- Provides administrative actions: log disposition notes, notify the original finder/submitter, or mark as resolved/returned.

---

## 5. Visual Design & UI System

- **Color Palette:**
  - Primary Brand / Purple: `#6b38df` (accents: `#8055e8`, `#efe7ff`, `#f0eaff`)
  - Dark Slate / Headers: `#251b3e`, `#1f1635`, `#30234f`
  - Background Neutral: `#f8f7fc` (canvas), `#ffffff` (cards/sheets)
  - Success Green: `#10b981`, `#eefbf5`, `#187a4d`
  - Warning / Gold: `#f59e0b`, `#e0b44c`, `#fef3c7`
  - Danger / Crimson: `#d93856`, `#fff0f2`, `#be2d46`
- **Typography:** System font stack (`-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif`).
- **Icons:** Inline SVG rendered dynamically by `renderIcon($name, $class, $size)` in `includes/icons.php`. Zero external CDN or Font Awesome dependencies.
- **Hero Image Layout:**
  - Double photographic cards rotated `-5deg` (backpack card) and `+5deg` (stationery card) with rounded corners (`border-radius: 24px`), white borders, and soft drop shadows.
  - Card 1: `assets/images/media_1793592753284_ec9491e5.jpg` (`object-position: 72% 20%`)
  - Card 2: `assets/images/media_1793592740480_b35c2834.jpg` (`object-position: center 40%`)
- **Responsive Layout:**
  - Desktop: Grid layout with fixed 245px sidebar navigation.
  - Tablet (<=900px): Adjusted grid fractions, reduced hero min-height.
  - Mobile (<=650px): Off-canvas collapsible sidebar drawer toggled via `.mobile-nav-toggle`, single-column forms and cards.

---

## 6. Audit Findings & Bugs

### Bug #1: Uninitialized Variable `$isLoggedIn` in `item.php`
- **Severity:** High
- **Location:** `item.php`, Lines 34, 55, and 253
- **Problem:** `item.php` evaluates `$isLoggedIn` at lines 34 and 55 (`$isOwner = $isLoggedIn && ...` and `if ($isLoggedIn && !$isOwner)`), but `$isLoggedIn` is defined inside `includes/header.php`, which is only included down at line 147! Consequently, `$isLoggedIn` is `null` during initialization.
- **Impact:** Logged-in students viewing `item.php` are not recognized as owners or logged-in users before POST, and existing active claims are not queried properly.
- **Recommended Fix:** Add `$isLoggedIn = isLoggedIn();` near the top of `item.php` (right after requiring `includes/auth.php`).

### Bug #2: Publicly Exposed `create_admin.php`
- **Severity:** Medium
- **Location:** `create_admin.php` (project root)
- **Problem:** When any admin exists, the script safely requires admin authorization (`requireAdmin()`). However, leaving an administrative promotion script in the public web root creates unnecessary risk if the database is unpopulated or during staging.
- **Recommended Fix:** Move into `admin/create_admin.php` or require a secure server-side environment key for initial bootstrap.

### Issue #3: Duplicate CSS Hero Rules in `style.css`
- **Severity:** Low
- **Location:** `style.css` (lines 3006-3042 vs. lines 4721-4893)
- **Problem:** The stylesheet contains earlier hero photo definitions that are later superseded by responsive rules at the end of the file.
- **Impact:** Bloats CSS file size slightly; causes potential confusion for future maintainers.
- **Recommended Fix:** Consolidate the hero card rules into a single section.

---

## 7. File Change Map for Future Work

| Requested Improvement | Relevant File(s) | Related CSS/JS | Database Impact | Risk |
|---|---|---|---|---|
| **Fix `item.php` Login State** | `item.php` (Lines 34, 55) | None | None | Very Low (Fixes claim display) |
| **Replace Hero Images** | `index.php` (Lines 88-122) | `style.css` (lines 4772-4788) | None | Low (Requires matching aspect ratios) |
| **Relocate Admin Bootstrapper** | `create_admin.php` -> `admin/` | `includes/header.php` | None | Low |
| **Email/SMS Notification Integration** | `includes/notifications.php` | None | Optional `users.phone` | Medium |
| **QR Code Verification on Receipts** | `admin/print_intake.php`, `admin/print_receipt.php` | None | None | Low |
| **Consolidate Duplicate Hero CSS** | `style.css` | `app.css` | None | Low |

---

## 8. Verification Results

- **PHP Syntax (`php -l`):** 32 of 32 PHP files passed syntax validation with zero parse errors.
- **Database & Query Compatibility:** All active queries in PHP scripts match columns in `sql/001_schema.sql`.
- **Assets Check:** All referenced image paths (`assets/images/media_1793592753284_ec9491e5.jpg`, `assets/images/media_1793592740480_b35c2834.jpg`) exist and load with correct MIME types.

---

# COPY EVERYTHING BELOW THIS LINE INTO CHATGPT

```markdown
You are an expert full-stack PHP/MySQL engineer acting as my pair programmer for my college system project.

### System Title & Context
Project: FindItBack: A Web-Based Student Lost and Found Management System for Cebu Technological University â€“ Daanbantayan Campus
Tech Stack: PHP 8.2 (Procedural with PDO), MySQL/MariaDB, XAMPP, Vanilla HTML5, Modern CSS3, JavaScript (ES6). No Node/React/Laravel frameworks.
Local URL: http://localhost/LostandFoundSystem/
Project Root Directory: C:\xampp\htdocs\LostandFoundSystem\

### Database Architecture (`findly_db`)
The system runs on a 5-table relational schema:
1. `users`: id, name, student_id (unique, optional), email (unique), password (BCrypt), role ('user' | 'admin'), account_status ('active' | 'deactivated'), created_at, updated_at.
2. `items`: id, user_id, title, description, category, location, item_date, type ('lost' | 'found'), image (relative 'uploads/...'), status ('pending' | 'approved' | 'rejected' | 'hidden' | 'returned'), reviewed_by, review_notes, reviewed_at, created_at, updated_at.
3. `claims`: id, item_id, user_id, message, evidence (confidential ownership details), status ('pending' | 'approved' | 'rejected' | 'completed'), reviewed_by, review_notes, reviewed_at, created_at, updated_at.
4. `notifications`: id, user_id, item_id, title, message, link, is_read, created_at.
5. `audit_logs`: id, actor_user_id, action, entity_type, entity_id, details, created_at.

### File Manifest & Responsibilities
- Public/Student Pages:
  - `index.php`: Homepage with hero section, community counters, quick search, and approved items.
  - `browse_items.php`: Search and multi-filter catalog with pagination.
  - `item.php`: Item details, photo preview, and ownership claim form.
  - `report.php`: Lost and found submission with photo upload and asynchronous live match suggestions (`api/check_matches.php`).
  - `login.php` & `register.php`: Session authentication with brute-force lockout and CSRF protection.
  - `dashboard.php`, `my_reports.php`, `my_claims.php`, `notifications.php`, `profile.php`: Student management portal.
  - `help.php`: Campus guidelines and property holding policies.
- Administrator Pages (`admin/`):
  - `admin/index.php`: Operational metrics and pending workload summary.
  - `admin/items.php`: Moderation panel (single & bulk approve, hide, reject, return).
  - `admin/claims.php`: Claim verification, admin notes, and completion.
  - `admin/print_intake.php`: Printable custody turnover slip with letterhead.
  - `admin/print_receipt.php`: Printable property release receipt.
  - `admin/unclaimed.php`: 60-day unclaimed property retention management.
  - `admin/export_items.php` & `admin/export_claims.php`: CSV report exporters.
  - `admin/users.php`: Student account status toggling and password resets.
  - `admin/audit_logs.php`: Security audit trail viewer.
- Core Shared Components (`includes/`, `config/`):
  - `config/config.php`: Constants (DB credentials, BASE_URL) and security headers.
  - `config/database.php`: PDO connection instance (`$pdo`).
  - `includes/auth.php`: `isLoggedIn()`, `requireLogin()`, `requireAdmin()`, `isAdmin()`, `currentUserId()`, `csrfToken()`, `validateCsrf()`, and `logAudit()`.
  - `includes/icons.php`: Zero-dependency inline SVG renderer `renderIcon($name, $class, $size)`.
  - `includes/header.php` & `includes/footer.php`: Global wrappers, responsive sidebar, and navigation.

### Visual Design System
- Colors: Deep Purple `#6b38df`, Midnight Navy `#251b3e`, Soft Canvas `#f8f7fc`, Success `#10b981`, Warning `#f59e0b`, Danger `#d93856`.
- Hero Section: Overlapping photographic cards tilted at -5deg and +5deg:
  - Card 1: `assets/images/media_1793592753284_ec9491e5.jpg` (`object-position: 72% 20%`)
  - Card 2: `assets/images/media_1793592740480_b35c2834.jpg` (`object-position: center 40%`)
- Icons: Clean vector SVGs via `renderIcon()` â€” no Font Awesome or external icon fonts.

### Confirmed Bugs to Address First
1. In `item.php` (lines 34 and 55), `$isLoggedIn` is evaluated before `includes/header.php` is included. Fix it by placing `$isLoggedIn = isLoggedIn();` right after requiring `includes/auth.php`.
2. Consolidate duplicate hero CSS in `style.css`.

### Rules for Assisting Me
1. Never suggest rewriting the project into React, Laravel, or another framework. Preserve the existing PHP/MySQL/XAMPP architecture.
2. Never suggest dropping, altering, or recreating the database as a routine fix.
3. Preserve existing database records, password hashes (`password_hash`), user accounts, and image uploads.
4. When editing code, provide complete drop-in replacement files or clearly marked code blocks with exact line references.
5. Respect existing function names and session variables (`$_SESSION['user_id']`, `$_SESSION['role']`, `$_SESSION['name']`).
6. Always ensure all form submissions include CSRF protection (`csrfField()` and `validateCsrf()`) and all database queries use PDO prepared statements.
```
