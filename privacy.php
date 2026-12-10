<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/legal.php';

$legalVersions = getCurrentLegalVersions($pdo);
$sysSettings = getSystemSettings($pdo);
$custodyOfficeName = $sysSettings['custody_office_name'] ?? 'Supreme Student Government (SSG) Office';
$custodyOfficeLocation = $sysSettings['custody_office_location'] ?? 'SSG Office, CTU Daanbantayan Campus';
$reviewDays = (int)($sysSettings['unclaimed_review_days'] ?? 60);
$criticalDays = (int)($sysSettings['unclaimed_critical_days'] ?? 90);

$pageTitle = 'Privacy Notice - FindItBack';
$footerMode = 'full';
require __DIR__ . '/includes/header.php';
?>

<div class="fib-page-narrow">

    <div class="fib-page-header">
        <div>
            <span class="fib-eyebrow">Data Protection &amp; Transparency</span>
            <h1 class="fib-page-title">Privacy Notice</h1>
            <p class="fib-page-subtitle">
                How FindItBack collects, uses, safeguards, and retains personal data in alignment with the Philippine Data Privacy Act of 2012 (Republic Act No. 10173).
            </p>
        </div>
        <div class="fib-header-actions">
            <span class="fib-badge fib-badge-primary">Version <?= htmlspecialchars($legalVersions['privacy_version'], ENT_QUOTES, 'UTF-8') ?></span>
            <a href="<?= BASE_URL ?>terms.php" class="fib-btn fib-btn-outline fib-btn-sm">Terms of Use</a>
            <?php if (!isLoggedIn()): ?>
                <a href="<?= BASE_URL ?>register.php" class="fib-btn fib-btn-primary fib-btn-sm">Register</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="fib-alert fib-alert-info" style="margin-bottom:20px;">
        <div class="fib-alert-body">
            <?= renderIcon('lock', '', 18) ?>
            <div>
                <strong>Document Version &amp; Legal Framework:</strong>
                Privacy Notice Version <strong><?= htmlspecialchars($legalVersions['privacy_version'], ENT_QUOTES, 'UTF-8') ?></strong> (Effective <?= htmlspecialchars($legalVersions['privacy_date'], ENT_QUOTES, 'UTF-8') ?>) &middot; Aligned with <strong>Republic Act No. 10173 (Philippine Data Privacy Act of 2012)</strong> and its Implementing Rules and Regulations.
            </div>
        </div>
    </div>

    <div class="fib-stats-grid" style="margin-bottom:22px;">
        <a href="#data-collected" class="fib-stat-card">
            <div class="fib-stat-top"><span class="fib-stat-label">Section 1</span></div>
            <strong style="font-size:14px; color:var(--fib-ink);">Data Collected</strong>
            <p class="fib-stat-hint">Identity, reports &amp; claim records</p>
        </a>
        <a href="#purposes" class="fib-stat-card accent-info">
            <div class="fib-stat-top"><span class="fib-stat-label">Section 2</span></div>
            <strong style="font-size:14px; color:var(--fib-ink);">Purpose &amp; Access</strong>
            <p class="fib-stat-hint">Custody workflows &amp; safeguards</p>
        </a>
        <a href="#retention-rights" class="fib-stat-card accent-success">
            <div class="fib-stat-top"><span class="fib-stat-label">Section 3</span></div>
            <strong style="font-size:14px; color:var(--fib-ink);">Retention &amp; Rights</strong>
            <p class="fib-stat-hint">Your rights under R.A. 10173</p>
        </a>
        <a href="#inquiries" class="fib-stat-card accent-warning">
            <div class="fib-stat-top"><span class="fib-stat-label">Section 4</span></div>
            <strong style="font-size:14px; color:var(--fib-ink);">Privacy Inquiries</strong>
            <p class="fib-stat-hint">Institutional office coordination</p>
        </a>
    </div>

    <div class="fib-form-stack">

        <section id="data-collected" class="fib-card">
            <div class="fib-card-header">
                <div>
                    <span class="fib-badge fib-badge-primary">Section 1</span>
                    <h2 class="fib-card-title" style="margin-top:6px;">Personal Information We Collect</h2>
                </div>
            </div>
            <div class="fib-card-body" style="color:var(--fib-text); font-size:14px; line-height:1.7;">
                <p style="margin-top:0;">
                    To provide secure campus lost-and-found verification and property custody at Cebu Technological University &ndash; Daanbantayan Campus, FindItBack collects only the minimum information needed:
                </p>
                <ul style="margin:0; padding-left:20px;">
                    <li><strong>Account &amp; Identity Verification Data:</strong> Complete legal name, account classification (Student or Staff/Faculty), CTU Institutional ID number, normalized ID identifier, academic program / department / office / year level / section / position, personal email address, contact number, uploaded Institutional ID scan or photo, optional profile picture, and hashed password credentials.</li>
                    <li><strong>Lost &amp; Found Report Details:</strong> Item title, category, campus location, incident date, item photograph (optional), public description, and confidential verification details or alternative descriptive clues provided by the submitter.</li>
                    <li><strong>Ownership Claim &amp; Custody Records:</strong> Ownership explanations, confidential identifying proof, optional claim proof attachments, answers to SSG/admin verification questions, custody intake details, physical release recipient verification notes, and revision/information-request histories.</li>
                    <li><strong>System Accountability &amp; Security Logs:</strong> Terms and Privacy version acceptance records with timestamps, in-app notifications, email delivery audit metadata (recipient address, event type, and delivery status &mdash; never SMTP passwords or recovery tokens), security audit logs, and temporary login rate-limit records.</li>
                </ul>
            </div>
        </section>

        <section id="purposes" class="fib-card">
            <div class="fib-card-header">
                <div>
                    <span class="fib-badge fib-badge-info">Section 2</span>
                    <h2 class="fib-card-title" style="margin-top:6px;">Purposes of Processing &amp; Access Restrictions</h2>
                </div>
            </div>
            <div class="fib-card-body" style="color:var(--fib-text); font-size:14px; line-height:1.7;">
                <ul style="margin:0; padding-left:20px;">
                    <li><strong>Purposes of Processing:</strong> Your information is processed strictly to verify your campus identity, enforce the one-account-per-CTU-ID safeguard, match lost belongings against turned-in found property, enable SSG personnel to validate rightful ownership before release, maintain custody and release accountability receipts, send important system notifications, and preserve security/audit logs.</li>
                    <li><strong>Lawful Criteria (R.A. 10173):</strong> Processing relies on your informed consent and acknowledgment upon registration/update, as well as the legitimate institutional interest and operational mandate of safeguarding campus property and preventing identity fraud. FindItBack does not sell, rent, or use your personal data for commercial marketing.</li>
                    <li><strong>Role-Based Confidentiality Controls:</strong>
                        <ul style="margin:6px 0; padding-left:18px;">
                            <li>Public visitors can view only approved item titles, categories, general locations, dates, public descriptions, and non-confidential appearance attributes.</li>
                            <li><strong>Institutional ID scans</strong> and <strong>private claim attachments</strong> are stored outside public directory browsing inside protected storage and served solely through authenticated authorization checks to authorized administrators/SSG personnel (for claims) or administrators (for ID verification).</li>
                            <li><strong>Confidential owner-only details, purchase details, contents, and claimant evidence</strong> are hidden from unauthorized campus users and public viewers.</li>
                        </ul>
                    </li>
                </ul>
            </div>
        </section>

        <section id="retention-rights" class="fib-card">
            <div class="fib-card-header">
                <div>
                    <span class="fib-badge fib-badge-success">Section 3</span>
                    <h2 class="fib-card-title" style="margin-top:6px;">Data Retention, Safeguards &amp; Your Data Privacy Rights</h2>
                </div>
            </div>
            <div class="fib-card-body" style="color:var(--fib-text); font-size:14px; line-height:1.7;">
                <p style="margin-top:0;">
                    <strong>Retention &amp; Protection:</strong> Account, custody, and release records are retained for active service operation, unclaimed-property governance (review thresholds of <?= $reviewDays ?> and <?= $criticalDays ?> days), and custody/audit accountability. Technical safeguards include password hashing via <code>password_hash()</code>, CSRF token verification, prepared PDO database queries, role-based access enforcement, protected private file handling, and storing mail relay credentials outside public web folders.
                </p>
                <p style="margin-bottom:6px;"><strong>Your Rights as a Data Subject under the Philippine Data Privacy Act of 2012 (R.A. 10173):</strong></p>
                <ul style="margin:0; padding-left:20px;">
                    <li><strong>Right to Be Informed:</strong> To receive clear notice of what personal data is collected, how it is used, who can access it, and why it is processed.</li>
                    <li><strong>Right to Access:</strong> To inspect your profile details, submitted reports, submitted claims, notifications, and recorded Terms/Privacy version acceptance through your FindItBack portal.</li>
                    <li><strong>Right to Rectification / Correction:</strong> To update your contact profile details in <em>My Profile</em>, edit eligible pending/needs-information submissions, or request administrator correction of verified identity records.</li>
                    <li><strong>Right to Erasure, Blocking, or Objection:</strong> To withdraw eligible lost reports, request deactivation or review of personal records where no overriding custody, legal, or institutional audit obligation requires retention.</li>
                    <li><strong>Right to Data Portability &amp; Redress:</strong> To obtain records of your own submissions and seek assistance or raise formal complaints regarding improper processing in accordance with R.A. 10173 and National Privacy Commission (NPC) guidelines.</li>
                </ul>
            </div>
        </section>

        <section id="inquiries" class="fib-card">
            <div class="fib-card-header">
                <div>
                    <span class="fib-badge fib-badge-warning">Section 4</span>
                    <h2 class="fib-card-title" style="margin-top:6px;">Privacy Inquiries, Updates &amp; Institutional Review</h2>
                </div>
            </div>
            <div class="fib-card-body" style="color:var(--fib-text); font-size:14px; line-height:1.7;">
                <ul style="margin:0; padding-left:20px;">
                    <li><strong>Submitting Privacy Questions or Record Requests:</strong> For questions about lost-and-found custody records, identity document review, or data rectification requests, coordinate directly in person with the <strong><?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?></strong> (<?= htmlspecialchars($custodyOfficeLocation, ENT_QUOTES, 'UTF-8') ?>) or Campus Administration.</li>
                    <li><strong>Institutional Data Protection Inquiries:</strong> Formal Data Privacy Act inquiries or institutional privacy coordination should be routed through official <strong>Cebu Technological University &ndash; Daanbantayan Campus Administration</strong> and the University's designated institutional Data Protection / Privacy channels. <em>(Specific Data Protection Officer contact details are intentionally omitted here until formally published by institutional authority.)</em></li>
                    <li><strong>Policy Revisions:</strong> Material updates to this Privacy Notice are published with a new version identifier (currently <strong>Privacy v<?= htmlspecialchars($legalVersions['privacy_version'], ENT_QUOTES, 'UTF-8') ?></strong>). Existing users will only be asked to re-acknowledge this notice when a material update requires refreshed acknowledgment.</li>
                </ul>

                <div style="margin-top:16px; display:flex; flex-wrap:wrap; gap:10px;">
                    <a href="<?= BASE_URL ?>terms.php" class="fib-btn fib-btn-primary fib-btn-sm">Read Terms of Use</a>
                    <a href="<?= BASE_URL ?>help.php" class="fib-btn fib-btn-outline fib-btn-sm">View Campus Guidelines</a>
                    <a href="<?= BASE_URL ?>index.php" class="fib-btn fib-btn-soft fib-btn-sm">Back to Home</a>
                </div>
            </div>
        </section>

    </div>

</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
