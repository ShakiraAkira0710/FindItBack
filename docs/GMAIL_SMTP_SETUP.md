# FindItBack Gmail SMTP & Email Notification Setup Guide

FindItBack supports sending official email notifications for students, staff, and administrators using **Gmail SMTP (`smtp.gmail.com`, port `587`, STARTTLS)** while keeping all in-app notifications (`notifications`) active and intact.

---

## 1. Where Credentials Are Stored Safely

**Never put real Gmail addresses, App Passwords, or secrets inside `C:\xampp\htdocs\`, public project files (`config/config.php`), or Git.**

Instead, configure credentials using **either**:

1. **External protected PHP config file outside Apache DocumentRoot (`C:\xampp\htdocs`)**:
   - Sample template: `C:\xampp\_config\finditback_mail.sample.php`
   - Copy it to: `C:\xampp\_config\finditback_mail.php`
   - Edit `SMTP_ENABLED`, `SMTP_USER`, `SMTP_PASS` (16-character Google App Password), and `MAIL_FROM_EMAIL`.
   - `config/config.php` resolves `dirname(__DIR__, 3) . '/_config/finditback_mail.php'` automatically if it exists (or a custom path defined in environment variable `FIB_MAIL_CONFIG_FILE`).

2. **Environment variables**:
   - `FIB_SMTP_ENABLED=true`
   - `FIB_SMTP_HOST=smtp.gmail.com`
   - `FIB_SMTP_PORT=587`
   - `FIB_SMTP_ENCRYPTION=tls`
   - `FIB_SMTP_USER=your-notifications@gmail.com`
   - `FIB_SMTP_PASS=<16-character App Password>`
   - `FIB_MAIL_FROM_EMAIL=your-notifications@gmail.com`
   - `FIB_MAIL_FROM_NAME=FindItBack – Campus Lost & Found`

---

## 2. How to Generate a Gmail App Password

1. Sign in to the Google Account you will use to send campus alerts.
2. Open **Google Account -> Security** and turn on **2-Step Verification**.
3. Open **App Passwords**, choose App Name `FindItBack Campus Mailer`, and generate a **16-character App Password**.
4. Paste that App Password into `SMTP_PASS` inside `C:\xampp\_config\finditback_mail.php` (never inside `C:\xampp\htdocs\` and never use your normal Gmail login password).
5. Open **Admin Portal -> System Settings** (`admin/settings.php`), enter the **Administrator Notification Gmail Address** (`admin_notification_email`), save settings, and click **Send Test Email**.

---

## 3. Delivery Behavior, Failures & Shared Hosting Caveats

- **Graceful Degradation:** Database transactions (submitting reports, filing claims, editing/resubmitting, approvals, revocations, physical releases) ALWAYS commit safely first. Email sending runs *after* DB commit; SMTP timeouts or offline servers NEVER fail or roll back user/SSG actions.
- **Audit Trail (`email_logs`):** Delivery outcomes (`sent`, `failed`, `skipped`) are recorded safely in `email_logs` with duplicate suppression (`dedup_key`) and without ever recording passwords or sensitive verification tokens.
- **Free Shared Hosting (InfinityFree / Free Tiers):** Free shared hosting plans frequently block outbound SMTP ports (`587` / `465`) at the firewall level. When deployed on such hosting, FindItBack continues working cleanly with **in-app notifications** and logs `failed`/`skipped` outcomes safely until upgraded to a host/VPS permitting outbound STARTTLS SMTP or HTTP mail relays.
