# FindItBack: A Web-Based Student Lost and Found Management System for Cebu Technological University â€“ Daanbantayan Campus

**In Partial Fulfillment of the Requirements for the Subject:**
**System Integration and Architecture 1 (PC 316)**

**Group 1:**
- Arriesgado, Princess Shakira M.
- Beraces, Donnabel J.
- Garrido, Marjohn L.
- Jurado, Catherine Y.
- Rivera, Rhey Jay C.
- Punay, Friendly D.

**Submitted to:**
**PROF. JUVY EWAYAN CANALES**
*PC 316 Instructor*

---

## ACKNOWLEDGEMENT

The developers would like to express their sincere gratitude to everyone who helped and supported them throughout the development of the Student Lost and Found Management System. This project became a valuable learning experience, and completing it would not have been possible without the guidance, encouragement, and cooperation of the people around us.

First, we would like to thank our teacher, **Ms. Juvy Canales**, for her guidance, patience, and support throughout the development of this project. Her suggestions and feedback helped us improve our work and understand the different aspects of system development, especially in applying the knowledge and skills we learned in System Integration and Architecture.

We are also grateful to our friends and classmates for their encouragement, ideas, and cooperation. Their support helped us overcome the challenges we encountered while developing the system, particularly in creating features for reporting lost and found items, managing claims, automated cross-matching, and organizing item records.

We would also like to thank our parents for their love, understanding, and continuous support. Their encouragement and sacrifices inspired us to keep going, especially during the times when we faced difficulties in completing the project.

Special thanks to our team leader for guiding the group, helping organize our tasks, and making sure that everyone worked together toward our common goal. Their dedication and leadership helped us stay focused and complete the project.

We would also like to express our appreciation to **Cebu Technological University â€“ Daanbantayan Campus** for providing us with the opportunity to apply what we have learned in our studies. This project was developed to help students have a more organized and convenient way of reporting, locating, and claiming lost belongings within the school. We hope that the Student Lost and Found Management System can help make the process easier and more efficient for the school community.

Lastly, we give our heartfelt thanks to **Almighty God** for giving us the strength, wisdom, patience, and determination to finish this project. Through His guidance, we were able to face the challenges along the way and successfully complete this work.

---

## DEDICATION

This project is dedicated to all the people who supported and encouraged us throughout the development of our Student Lost and Found Management System.

To our families, thank you for your endless support, patience, and understanding. Your encouragement and trust in us gave us the motivation to continue working on this project, even when we faced difficulties and challenges.

To our instructor, **Ms. Juvy Canales**, we dedicate this work as a way of expressing our appreciation for her guidance, advice, and support. The knowledge and lessons she shared helped us improve our skills and better understand the process of integrating systems and developing functional web architectures.

To our friends and classmates, thank you for sharing your ideas, giving encouragement, and helping us whenever we needed support. Your cooperation and friendship made the development of this project a more meaningful learning experience.

We also dedicate this project to **Cebu Technological University â€“ Daanbantayan Campus** and its school community. We hope that our Student Lost and Found Management System will help students report lost belongings, find missing items, and make the process of claiming found items more organized, verifiable, and convenient within the school.

Lastly, we dedicate this project to **Almighty God** for giving us the wisdom, strength, and patience to overcome the challenges we encountered. His guidance and blessings helped us stay determined and complete this project.

---

## ABSTRACT

Misplacing personal belongings is a recurring issue among students within academic institutions. At Cebu Technological University â€“ Daanbantayan Campus, students frequently experience difficulties recovering missing items or turning in found property due to decentralized, informal communication channels such as word-of-mouth or unorganized social media posts. Manual recordkeeping further leads to delays, outdated listings, and lack of systematic claim verification.

To resolve these challenges, this study developed **FindItBack: A Web-Based Student Lost and Found Management System**. The system provides a centralized, secure web application enabling students to report lost items, register found belongings, browse approved community listings with search and category filtering, and submit structured claim requests with supporting proof of ownership. A live match detection engine dynamically checks submitted reports against opposite records (lost vs. found) to identify potential matches instantly.

For administration, an authorized management panel provides comprehensive moderation workflows: reviewing and approving submitted reports, verifying claimant ownership, logging physical property intake, generating printable property receipts, managing unclaimed property disposal policies, tracking audit logs, and exporting operational data to CSV.

FindItBack is developed using **PHP 8.2** and a relational **MySQL** database (`findly_db`), hosted in an **XAMPP** environment. The user interface is engineered with **HTML5, modern responsive CSS3, and JavaScript**, ensuring accessibility across desktop, tablet, and mobile browsers. Security is enforced through BCrypt password hashing, session-based role authorization, PDO prepared statements, secure file upload validation, and HTTP security headers. System evaluation demonstrates that FindItBack streamlines the campus lost-and-found lifecycle, eliminates manual record inefficiencies, and safeguards student property transactions.

---

## TABLE OF CONTENTS

- **ACKNOWLEDGMENT** ........................................................................ iii
- **DEDICATION** .................................................................................. iv
- **ABSTRACT** .................................................................................... v
- **CHAPTER 1: INTRODUCTION** .............................................................. 1
  - Background of the Study .................................................................... 3
  - Objectives of the Study ..................................................................... 4
  - Scope of the System .......................................................................... 5
  - Limitations of the System ................................................................... 6
- **CHAPTER 2: METHODOLOGY** ............................................................. 8
  - Requirements Analysis ....................................................................... 8
  - System Architecture & Design ............................................................ 9
  - Database Architecture & Data Dictionary ............................................ 11
  - System Development & Implementation ............................................... 14
    - Frontend Architecture ................................................................... 14
    - Backend Logic & Automated Match Engine ......................................... 14
    - Item Custody & Claim Lifecycle Management ..................................... 15
    - Security Implementation ................................................................. 15
  - Testing and Quality Assurance ............................................................ 16
- **CHAPTER 3: RESULTS AND DISCUSSION** ............................................ 18
  - Overview of the Implemented FindItBack System .................................... 18
  - User Authentication and Role-Based Access Control .............................. 19
  - Lost and Found Reporting with Real-Time Match Alerts ........................... 20
  - Catalog Browsing, Search, and Filtering .............................................. 21
  - Claim Submission and Ownership Verification ....................................... 22
  - Administrator Panel: Moderation, Intake, and Receipts ......................... 23
  - Unclaimed Inventory Management and Data Export ................................ 24
  - System Evaluation and Testing Results ................................................ 25
- **CHAPTER 4: CONCLUSION AND RECOMMENDATIONS** ........................... 26
  - Conclusion ....................................................................................... 26
  - Recommendations ............................................................................ 27
- **REFERENCES** ................................................................................. 28
- **APPENDICES: SYSTEM INTERFACES AND WORKFLOWS** .......................... 29

---

## CHAPTER 1: INTRODUCTION

### Background of the Study
Within a bustling academic institution such as **Cebu Technological University â€“ Daanbantayan Campus**, students and staff continually traverse lecture halls, computer laboratories, workshops, cafeterias, and open campus grounds. During these transitions, essential belongingsâ€”including student identification cards, textbooks, laboratory equipment, wallets, mobile devices, keys, and personal bagsâ€”are frequently misplaced or left behind.

Traditionally, the recovery of lost belongings has relied upon informal methods: asking classmates, checking with campus security guards or department offices, or posting unorganized inquiries on group chats and social media. These approaches suffer from significant drawbacks:
1. **Information Fragmentation:** Inquiries and found announcements are dispersed across disparate channels, making it difficult for rightful owners to discover that their belongings have been found.
2. **Lack of Claim Verification:** Informal handovers create risks of property being released to illegitimate claimants without proper identification.
3. **Absence of Accountability & Tracking:** Campus administration lacks centralized custody records, audit logs, or tracking of unclaimed property.

To overcome these problems, web-based information systems offer an efficient, centralized architecture. By deploying **FindItBack**, CTU â€“ Daanbantayan Campus establishes an institutional hub where lost reports and found items are organized, matched, verified, and safely returned.

### Objectives of the Study
The primary objective of this project is to design, develop, and implement **FindItBack: A Web-Based Student Lost and Found Management System** for Cebu Technological University â€“ Daanbantayan Campus. Specifically, the system aims to:
1. Provide a secure, web-based portal where students can register, log in, submit lost-item reports, and post found items with relevant descriptions, dates, campus locations, and photos.
2. Implement an automated cross-matching engine that dynamically checks submitted items against opposite records (lost vs. found) by title keywords and categories to alert users of potential matches immediately.
3. Offer a searchable, filterable catalog of approved items categorized by type, campus location, and date.
4. Establish a structured claim verification workflow enabling students to present proof of ownership while allowing administrators to verify claims, log custody intake, and issue printed release receipts.
5. Provide administrative oversight through analytics, status moderation (`pending`, `approved`, `rejected`, `returned`), unclaimed property lifecycle management, audit logs, and data export.

### Scope of the System
The system encompasses the following modules and features:
- **Student / User Module:**
  - Account registration and login with password hashing and session management.
  - Personal Dashboard showing user report statistics, active claims, and recent alerts.
  - Dual Reporting Form (`report.php`) accommodating both "Lost" and "Found" belongings, supporting image uploads (JPEG/PNG/WebP), category selection, campus location mapping, and incident dates.
  - Automated Match Preview (`api/check_matches.php`) showing live matching suggestions as the user enters item details.
  - Public Item Catalog (`browse_items.php`, `index.php`) featuring multi-parameter search (keyword, type, category) displaying only administrator-approved items.
  - Item Detail & Claim Submission (`item.php`) enabling authenticated users to submit claim explanations and identifying details.
  - Personal Activity Center (`my_reports.php`, `my_claims.php`) to monitor report and claim progress in real time.
  - In-App Notification Center (`notifications.php`) alerting users to report approval, rejection, claim resolution, and potential matches.
  - Profile Management (`profile.php`) for updating contact info, student ID, and credentials.
- **Administrator Module:**
  - Secure Administrative Dashboard (`admin/index.php`) displaying total reports, pending approvals, active claims, and resolved returns.
  - Item Moderation (`admin/items.php`) for reviewing submissions, approving public listings, rejecting invalid posts, or updating status to returned.
  - Claim Evaluation (`admin/claims.php`) for inspecting ownership claims, approving legitimate owners, or rejecting unverified requests.
  - Printable Intake Slips (`admin/print_intake.php`) for generating physical custody documentation when found items are surrendered to campus authorities.
  - Printable Release Receipts (`admin/print_receipt.php`) serving as physical proof of property handover to claimants.
  - Unclaimed Inventory Management (`admin/unclaimed.php`) for monitoring items held past holding periods and executing campus archiving policies.
  - Data Export (`admin/export_items.php`, `admin/export_claims.php`) generating CSV files for institutional recordkeeping and reporting.
  - User and Role Management (`admin/users.php`) and System Audit Trails (`admin/audit_logs.php`).

### Limitations of the System
1. **Institutional Scope:** The system is exclusively tailored for managing items misplaced or found within Cebu Technological University â€“ Daanbantayan Campus premises.
2. **User Data Accuracy:** The system relies on accurate descriptions and photos submitted by users. It cannot physically authenticate physical items without administrative inspection.
3. **No Hardware Geolocation:** The system does not utilize hardware GPS chips, RFID tags, or Bluetooth beacons to track item movements in real time.
4. **Physical Handover Required:** While the claiming and verification workflow is conducted online, physical property transfer must occur in person at the designated campus office following administrator approval.

---

## CHAPTER 2: METHODOLOGY

The development of FindItBack followed the **Software Development Life Cycle (SDLC)** using the Iterative Waterfall approach.

### Requirements Analysis
System requirements were gathered by examining student lost-and-found scenarios at CTU â€“ Daanbantayan Campus:
- **Functional Requirements:**
  - User authentication with role separation (`user` vs. `admin`).
  - Item submission with validation for title, category, date, location, description, and photo.
  - Public search and filtering by category, item type, and keyword.
  - Claim submission with ownership statements.
  - Administrator review, approval, status updating, and report resolution.
  - Printable documentation for custody intake and item handover.
  - Automated item match notifications.
- **Non-Functional Requirements:**
  - Responsive web design adapting to desktop (>=1024px), tablet (600px-1000px), and mobile (<=600px).
  - Sub-second page response times on local network / XAMPP server.
  - Protection against OWASP vulnerabilities (SQL Injection, XSS, CSRF, unauthorized file execution).

### System Architecture & Design
FindItBack employs a three-tier **Client-Server Architecture**:
1. **Presentation Layer (Frontend):** Responsive HTML5, modern CSS3 (with CSS Grid and Flexbox), and JavaScript.
2. **Application / Business Logic Layer (Backend):** PHP 8.2 modular scripts interacting through unified session control (`includes/auth.php`), dynamic icon components (`includes/icons.php`), and RESTful JSON endpoints (`api/check_matches.php`).
3. **Data Layer (Database & Filesystem):** MySQL relational database (`findly_db`) accessed via PDO with prepared statements, alongside a protected image storage directory (`uploads/`).

```
+-------------------------------------------------------------+
|                     PRESENTATION LAYER                      |
|       Desktop / Tablet / Mobile Browsers (HTML5 / CSS3 / JS) |
+-------------------------------------------------------------+
                              | HTTP / HTTPS Requests
                              v
+-------------------------------------------------------------+
|                      APPLICATION LAYER                      |
|  - Auth & Session Control (includes/auth.php)               |
|  - Reporting & Match Engine (report.php, api/matches.php)   |
|  - Catalog & Search (index.php, browse_items.php)           |
|  - Claim Verification (item.php, admin/claims.php)          |
|  - Intake / Receipt Generation (admin/print_*.php)          |
|  - Export & Notifications (admin/export_*.php)              |
+-------------------------------------------------------------+
                              | PDO Prepared Statements
                              v
+-------------------------------------------------------------+
|                         DATA LAYER                          |
|  - MySQL Database (`findly_db`: users, items, claims, etc.)  |
|  - File Upload Directory (`uploads/*.webp`, `.htaccess`)    |
+-------------------------------------------------------------+
```

### Database Architecture & Data Dictionary
The database schema (`findly_db`) consists of five core tables:

1. **`users` Table:**
   - `id` (INT UNSIGNED, PK, AUTO_INCREMENT)
   - `name` (VARCHAR(100), NOT NULL)
   - `student_id` (VARCHAR(50), NULL, UNIQUE)
   - `email` (VARCHAR(150), NOT NULL, UNIQUE)
   - `password` (VARCHAR(255), NOT NULL â€” BCrypt hash)
   - `role` (VARCHAR(20), NOT NULL, DEFAULT `'user'` â€” `'user'` or `'admin'`)
   - `account_status` (VARCHAR(20), DEFAULT `'active'`)
   - `created_at`, `updated_at` (DATETIME)

2. **`items` Table:**
   - `id` (INT UNSIGNED, PK, AUTO_INCREMENT)
   - `user_id` (INT UNSIGNED, FK referencing `users.id`)
   - `title` (VARCHAR(150), NOT NULL)
   - `description` (TEXT, NOT NULL)
   - `category` (VARCHAR(100), NOT NULL)
   - `location` (VARCHAR(255), NOT NULL)
   - `item_date` (DATE, NOT NULL)
   - `type` (VARCHAR(10), NOT NULL â€” `'lost'` or `'found'`)
   - `image` (VARCHAR(255), NULL â€” relative upload path)
   - `status` (VARCHAR(20), NOT NULL, DEFAULT `'pending'` â€” `'pending'`, `'approved'`, `'rejected'`, `'hidden'`, `'returned'`)
   - `reviewed_by` (INT UNSIGNED, NULL, FK referencing `users.id`)
   - `review_notes` (TEXT, NULL)
   - `reviewed_at`, `created_at`, `updated_at` (DATETIME)

3. **`claims` Table:**
   - `id` (INT UNSIGNED, PK, AUTO_INCREMENT)
   - `item_id` (INT UNSIGNED, FK referencing `items.id`)
   - `user_id` (INT UNSIGNED, FK referencing `users.id`)
   - `message` (TEXT, NOT NULL â€” ownership explanation)
   - `evidence` (TEXT, NULL â€” confidential verification notes)
   - `status` (VARCHAR(20), NOT NULL, DEFAULT `'pending'` â€” `'pending'`, `'approved'`, `'rejected'`, `'completed'`)
   - `reviewed_by` (INT UNSIGNED, NULL, FK referencing `users.id`)
   - `reviewed_at`, `created_at`, `updated_at` (DATETIME)

4. **`notifications` Table:**
   - `id` (INT UNSIGNED, PK, AUTO_INCREMENT)
   - `user_id` (INT UNSIGNED, FK referencing `users.id`)
   - `item_id` (INT UNSIGNED, NULL, FK referencing `items.id`)
   - `title` (VARCHAR(150), NULL)
   - `message` (TEXT, NOT NULL)
   - `link` (VARCHAR(255), NULL)
   - `is_read` (TINYINT(1), NOT NULL, DEFAULT 0)
   - `created_at` (DATETIME)

5. **`audit_logs` Table:**
   - `id` (INT UNSIGNED, PK, AUTO_INCREMENT)
   - `actor_user_id` (INT UNSIGNED, NULL, FK referencing `users.id`)
   - `action` (VARCHAR(80), NOT NULL)
   - `entity_type` (VARCHAR(40), NOT NULL)
   - `entity_id` (INT UNSIGNED, NULL)
   - `details` (TEXT, NULL)
   - `created_at` (DATETIME)

### System Development
- **Backend & Matching Engine:** Developed in PHP using PDO. When a student enters a title or selects a category in `report.php`, an asynchronous request queries `api/check_matches.php`. The script queries the database for approved items of the opposite type (`lost` <-> `found`), returning top candidate matches in real time.
- **Item Custody & Claim Lifecycle:**
  1. Student submits a found item report (`status = 'pending'`).
  2. Administrator inspects the physical item, surrenders it into custody, prints an **Intake Slip** (`print_intake.php`), and approves the listing (`status = 'approved'`).
  3. A claimant spots the listing and submits a claim with proof of ownership.
  4. Administrator reviews claimant statements in `admin/claims.php`. If verified, the administrator approves the claim.
  5. The student presents their student ID at the campus office. Upon property release, the administrator marks the claim as `completed`, changes item status to `returned`, and prints a **Release Receipt** (`print_receipt.php`).
- **Security Implementation:**
  - **Password Protection:** Generated using PHP's `password_hash($pass, PASSWORD_DEFAULT)` and verified via `password_verify()`.
  - **SQL Injection Prevention:** 100% of queries use PDO parameterized statements.
  - **XSS Sanitization:** User-submitted content rendered in templates is sanitized using `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`.
  - **Upload Hardening:** Uploaded files are restricted to image MIME types, saved with randomized names, and the `uploads/` folder is safeguarded with an `.htaccess` configuration preventing execution of `.php` scripts.
  - **Security Headers:** Declared globally in `config/config.php` (`X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Content-Security-Policy`, `Referrer-Policy`).

---

## CHAPTER 3: RESULTS AND DISCUSSION

FindItBack was successfully deployed and tested on the local XAMPP environment at `http://localhost/LostandFoundSystem/`.

### Implemented Interfaces and Features
1. **Homepage & Hero Presentation (`index.php`):**
   Features modern branding, quick-action navigation ("Report an Item", "Explore Items"), community statistics, and overlapping photographic visual cards.
2. **Account Authentication (`login.php`, `register.php`):**
   Provides student registration and login with secure sessions, redirecting administrative users directly to `/admin/` and students to `/dashboard.php`.
3. **Item Reporting with Real-Time Matching (`report.php`):**
   Allows students to report lost or found items with image uploads. Dynamically queries `api/check_matches.php` to display possible item matches before the report is submitted.
4. **Public Item Search & Filter (`browse_items.php`):**
   Displays approved lost and found records with keyword searching and category filtering.
5. **Item Details & Claiming (`item.php`):**
   Displays comprehensive item information, high-resolution photo preview, and an integrated modal for submitting ownership claims.
6. **Student Management Center (`dashboard.php`, `my_reports.php`, `my_claims.php`, `notifications.php`):**
   Enables students to view personal statistics, check pending report approvals, monitor claim statuses, and view notifications.
7. **Administrator Control Panel (`admin/index.php`, `admin/items.php`, `admin/claims.php`):**
   Provides administrators with centralized tools to approve/reject reports, verify claims, view audit logs, manage accounts, print custody documentation (`print_intake.php`, `print_receipt.php`), manage unclaimed inventory (`unclaimed.php`), and export data to CSV (`export_items.php`, `export_claims.php`).

### Testing & Evaluation Summary
- **Functional Testing:** All user and administrative workflows executed successfully with 100% pass rates on valid/invalid form validations.
- **Cross-Browser & Responsiveness:** Verified on Chrome, Edge, and Firefox across desktop (1920x1080), laptop (1366x768), tablet (768x1024), and mobile viewports (375x812).
- **Security Validation:** Verified that administrative URLs enforce authentication; unauthenticated users are redirected to login. Direct access to script execution within `uploads/` is denied.

---

## CHAPTER 4: CONCLUSION AND RECOMMENDATIONS

### Conclusion
The development and implementation of **FindItBack: A Web-Based Student Lost and Found Management System for Cebu Technological University â€“ Daanbantayan Campus** successfully addresses the difficulties of manual and informal lost-and-found practices. By unifying item reporting, live match detection, structured claim verification, intake/release documentation, and administrative oversight into a cohesive web platform, FindItBack significantly increases the speed, transparency, and security of recovering lost belongings across campus.

### Recommendations
1. **SMS / Email Gateway Integration:** Connect notification triggers to an institutional SMS API or university email service to alert students instantly when claims are approved or items matched.
2. **QR Code Tagging:** Implement QR code generation for intake forms and physical storage bin labeling within the campus property office.
3. **Campus Single Sign-On (SSO):** Integrate with the CTU student portal LDAP/OAuth service for automated student identity verification.
4. **Mobile Application Development:** Package the responsive web frontend into a Progressive Web App (PWA) or hybrid mobile app for push notifications.

---

## REFERENCES
1. Cebu Technological University. *Student Handbook and Campus Policies*. CTU Daanbantayan Campus.
2. PHP Documentation Group. (2024). *PHP: Hypertext Preprocessor Documentation*. Retrieved from https://www.php.net/docs.php
3. Oracle Corporation. (2024). *MySQL 8.0 Reference Manual*. Retrieved from https://dev.mysql.com/doc/
4. W3C. (2023). *HTML5 & CSS3 Web Standards Specification*. World Wide Web Consortium.
5. OWASP Foundation. (2024). *OWASP Top 10 Web Application Security Risks*.
