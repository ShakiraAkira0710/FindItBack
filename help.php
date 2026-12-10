<?php
require_once 'config/config.php';
require_once 'config/database.php';
require_once 'includes/auth.php';

$pageTitle = 'Help & Guidelines - FindItBack';
$footerMode = 'full';
require 'includes/header.php';
?>

<div class="fib-page-narrow help-page">

    <div class="fib-page-header">
        <div>
            <span class="fib-eyebrow">Guidelines</span>
            <h1 class="fib-page-title">Campus Lost &amp; Found Procedures</h1>
            <p class="fib-page-subtitle">How reporting, SSG office surrender, ownership verification, and item collection work.</p>
        </div>
        <div class="fib-header-actions">
            <a href="<?= BASE_URL ?>browse_items.php" class="fib-btn fib-btn-outline fib-btn-sm">Browse Registry</a>
            <a href="<?= BASE_URL ?>report.php" class="fib-btn fib-btn-primary fib-btn-sm">Report Item</a>
        </div>
    </div>

    <!-- QUICK NAVIGATION DIRECTORY -->
    <div class="fib-stats-grid" style="margin-bottom:24px;">
        <a href="#reporting" class="fib-stat-card">
            <div class="fib-stat-top">
                <span class="fib-stat-label">Section 1</span>
                <span style="color:var(--fib-primary);"><?= renderIcon('reports', '', 18) ?></span>
            </div>
            <strong style="display:block; font-size:14.5px; color:var(--fib-ink);">Reporting Items</strong>
            <p class="fib-stat-hint">Submitting lost or found notices</p>
        </a>

        <a href="#claiming" class="fib-stat-card accent-warning">
            <div class="fib-stat-top">
                <span class="fib-stat-label">Section 2</span>
                <span style="color:var(--fib-warning-text);"><?= renderIcon('search', '', 18) ?></span>
            </div>
            <strong style="display:block; font-size:14.5px; color:var(--fib-ink);">Filing a Claim</strong>
            <p class="fib-stat-hint">Private proof &amp; verification</p>
        </a>

        <a href="#pickup" class="fib-stat-card accent-success">
            <div class="fib-stat-top">
                <span class="fib-stat-label">Section 3</span>
                <span style="color:var(--fib-success-text);"><?= renderIcon('check', '', 18) ?></span>
            </div>
            <strong style="display:block; font-size:14.5px; color:var(--fib-ink);">Office Handover</strong>
            <p class="fib-stat-hint">Physical retrieval &amp; receipt</p>
        </a>

        <a href="#retention" class="fib-stat-card accent-info">
            <div class="fib-stat-top">
                <span class="fib-stat-label">Section 4</span>
                <span style="color:var(--fib-info-text);"><?= renderIcon('clock', '', 18) ?></span>
            </div>
            <strong style="display:block; font-size:14.5px; color:var(--fib-ink);">Retention Rules</strong>
            <p class="fib-stat-hint">60-day custody &amp; disposition</p>
        </a>
    </div>

    <div class="fib-form-stack">

        <!-- 1. REPORTING SECTION -->
        <section id="reporting" class="fib-card">
            <div class="fib-card-header">
                <div>
                    <span class="fib-badge fib-badge-primary">Section 1</span>
                    <h2 class="fib-card-title" style="margin-top:6px;">Reporting a Lost or Found Item</h2>
                </div>
            </div>
            <div class="fib-card-body">
                <p style="margin:0 0 12px; color:var(--fib-text);">
                    Enrolled students, faculty, and staff of Cebu Technological University &ndash; Daanbantayan Campus with verified personal email and institutional IDs may submit lost or found reports.
                </p>
                <ul style="margin:0; padding-left:20px; color:var(--fib-text); line-height:1.75;">
                    <li><strong>Lost Reports:</strong> Verified students and staff report misplaced belongings online with category, campus landmark, room details, and private clues for matching.</li>
                    <li><strong>Found Items (Surrender to SSG Office):</strong> Found belongings discovered anywhere on campus should be surrendered physically to the <strong>Supreme Student Government (SSG) Office</strong> (or logged at the Main Campus Guardhouse after hours). Authorized SSG personnel record receipt, photograph the item, keep private identifiers confidential, and publish the listing.</li>
                    <li><strong>Duplicate &amp; Match Check:</strong> When filing a lost report, FindItBack alerts you if a similar found item has already been published in SSG custody.</li>
                </ul>
            </div>
        </section>

        <!-- 2. CLAIMING SECTION -->
        <section id="claiming" class="fib-card">
            <div class="fib-card-header">
                <div>
                    <span class="fib-badge fib-badge-warning">Section 2</span>
                    <h2 class="fib-card-title" style="margin-top:6px;">Item Claiming &amp; SSG Verification Process</h2>
                </div>
            </div>
            <div class="fib-card-body">
                <p style="margin:0 0 12px; color:var(--fib-text);">
                    To protect student and staff belongings against unauthorized claims, FindItBack and the SSG Office enforce a multi-stage verification workflow:
                </p>
                <ol style="margin:0; padding-left:20px; color:var(--fib-text); line-height:1.75;">
                    <li><strong>Open Published Found Listing:</strong> Locate the found item in the Campus Registry and review its general name, category, location, and date.</li>
                    <li><strong>Submit Ownership Claim:</strong> Describe where and when the item was lost, and enter confidential proof details matching hidden characteristics recorded at the SSG Office.</li>
                    <li><strong>SSG Verification:</strong> SSG custodians move the claim into verification, compare answers against the physical item, and may request additional supporting proof.</li>
                    <li><strong>Ready for Collection Notice:</strong> Once approved, you will be notified to visit the SSG Office for physical release.</li>
                </ol>
            </div>
        </section>

        <!-- 3. PICKUP & OFFICE HANDOVER -->
        <section id="pickup" class="fib-card">
            <div class="fib-card-header">
                <div>
                    <span class="fib-badge fib-badge-success">Section 3</span>
                    <h2 class="fib-card-title" style="margin-top:6px;">Physical Collection &amp; Release Receipt</h2>
                </div>
            </div>
            <div class="fib-card-body">
                <p style="margin:0 0 12px; color:var(--fib-text);">
                    Online claim approval does not complete custody transfer. Physical handover takes place in person at the <strong>SSG Office</strong>:
                </p>
                <div class="fib-subpanel">
                    <strong style="display:block; margin-bottom:6px; color:var(--fib-ink);">Requirements When Collecting Property:</strong>
                    <ol style="margin:0; padding-left:18px; color:var(--fib-text); line-height:1.7;">
                        <li>Present your valid CTU Student ID, Employee ID, or recognized government ID card at the SSG Office desk.</li>
                        <li>Confirm item inspection (e.g., unlocking a device or matching contents) if requested by SSG personnel.</li>
                        <li>Sign the official <em>Property Handover &amp; Custody Release Receipt</em> documenting the releasing custodian and recipient.</li>
                    </ol>
                </div>
            </div>
        </section>

        <!-- 4. RETENTION & UNCLAIMED PROPERTY -->
        <section id="retention" class="fib-card">
            <div class="fib-card-header">
                <div>
                    <span class="fib-badge fib-badge-info">Section 4</span>
                    <h2 class="fib-card-title" style="margin-top:6px;">Unclaimed Property &amp; Custody Retention</h2>
                </div>
            </div>
            <div class="fib-card-body">
                <p style="margin:0 0 12px; color:var(--fib-text);">
                    In alignment with Philippine Civil Code property principles (Art. 719) and institutional property stewardship:
                </p>
                <ul style="margin:0; padding-left:20px; color:var(--fib-text); line-height:1.75;">
                    <li>Published found items remain in SSG Office inventory until claimed and physically released.</li>
                    <li>Items unclaimed for 60 days or more are flagged in the Unclaimed Property console for custody review and follow-up.</li>
                    <li>Items held beyond 90 days may be archived under long-term SSG retention protocols, allocated for student welfare, or lawfully decommissioned under audit-logged custody records.</li>
                </ul>
            </div>
        </section>

        <!-- 5. CONTACT & CAMPUS LOCATIONS -->
        <section class="fib-card">
            <div class="fib-card-header">
                <h2 class="fib-card-title">Campus Assistance &amp; Office Locations</h2>
            </div>
            <div class="fib-card-body">
                <div class="fib-grid-2" style="margin-bottom:14px;">
                    <div class="fib-subpanel">
                        <strong style="display:block; font-size:14px; color:var(--fib-ink);">Supreme Student Government (SSG) Office</strong>
                        <span style="display:block; font-size:12px; color:var(--fib-primary); font-weight:600; margin:2px 0 6px;">Physical Property Custodian</span>
                        <p style="margin:0; font-size:12.5px; color:var(--fib-muted);">Designated operational custodian for receiving found items, verifying ownership claims, and issuing physical release receipts.</p>
                    </div>
                    <div class="fib-subpanel">
                        <strong style="display:block; font-size:14px; color:var(--fib-ink);">System Administration</strong>
                        <span style="display:block; font-size:12px; color:var(--fib-primary); font-weight:600; margin:2px 0 6px;">Identity Verification &amp; Governance</span>
                        <p style="margin:0; font-size:12.5px; color:var(--fib-muted);">System administrators verify CTU accounts, designate authorized SSG officers, and monitor system audit logs.</p>
                    </div>
                </div>
                <div class="fib-alert fib-alert-info" style="margin-bottom:0;">
                    <div class="fib-alert-body">
                        <?= renderIcon('info', '', 16) ?>
                        <div>
                            <strong>Office Hours:</strong> The SSG Office processes found-item intake and physical releases during regular campus hours (Monday&ndash;Friday, 8:00 AM &ndash; 5:00 PM).
                        </div>
                    </div>
                </div>
            </div>
        </section>

    </div>

</div>

<?php require 'includes/footer.php'; ?>
