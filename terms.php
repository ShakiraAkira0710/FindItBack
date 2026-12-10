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

$pageTitle = 'Terms of Use - FindItBack';
$footerMode = 'full';
require __DIR__ . '/includes/header.php';
?>

<div class="fib-page-narrow">

    <div class="fib-page-header">
        <div>
            <span class="fib-eyebrow">Campus Policy &amp; Terms</span>
            <h1 class="fib-page-title">Terms of Use</h1>
            <p class="fib-page-subtitle">
                Rules governing responsible use of FindItBack at Cebu Technological University &ndash; Daanbantayan Campus.
            </p>
        </div>
        <div class="fib-header-actions">
            <span class="fib-badge fib-badge-primary">Version <?= htmlspecialchars($legalVersions['terms_version'], ENT_QUOTES, 'UTF-8') ?></span>
            <a href="<?= BASE_URL ?>privacy.php" class="fib-btn fib-btn-outline fib-btn-sm">Privacy Notice</a>
            <?php if (!isLoggedIn()): ?>
                <a href="<?= BASE_URL ?>register.php" class="fib-btn fib-btn-primary fib-btn-sm">Register</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="fib-alert fib-alert-info" style="margin-bottom:20px;">
        <div class="fib-alert-body">
            <?= renderIcon('info', '', 18) ?>
            <div>
                <strong>Document Version &amp; Effective Date:</strong>
                Terms of Use Version <strong><?= htmlspecialchars($legalVersions['terms_version'], ENT_QUOTES, 'UTF-8') ?></strong> (Effective <?= htmlspecialchars($legalVersions['terms_date'], ENT_QUOTES, 'UTF-8') ?>). Please review this document carefully before registering an account or using the registry.
            </div>
        </div>
    </div>

    <div class="fib-stats-grid" style="margin-bottom:22px;">
        <a href="#acceptable-use" class="fib-stat-card">
            <div class="fib-stat-top"><span class="fib-stat-label">Section 1</span></div>
            <strong style="font-size:14px; color:var(--fib-ink);">Acceptable Usage</strong>
            <p class="fib-stat-hint">Eligibility &amp; prohibited conduct</p>
        </a>
        <a href="#reporting" class="fib-stat-card accent-info">
            <div class="fib-stat-top"><span class="fib-stat-label">Section 2</span></div>
            <strong style="font-size:14px; color:var(--fib-ink);">Reporting Duties</strong>
            <p class="fib-stat-hint">Lost reports &amp; SSG surrender</p>
        </a>
        <a href="#claims-release" class="fib-stat-card accent-success">
            <div class="fib-stat-top"><span class="fib-stat-label">Section 3</span></div>
            <strong style="font-size:14px; color:var(--fib-ink);">Claims &amp; Release</strong>
            <p class="fib-stat-hint">Verification &amp; physical ID check</p>
        </a>
        <a href="#restrictions" class="fib-stat-card accent-warning">
            <div class="fib-stat-top"><span class="fib-stat-label">Section 4</span></div>
            <strong style="font-size:14px; color:var(--fib-ink);">Account Controls</strong>
            <p class="fib-stat-hint">Verification, suspension &amp; updates</p>
        </a>
    </div>

    <div class="fib-form-stack">

        <section id="acceptable-use" class="fib-card">
            <div class="fib-card-header">
                <div>
                    <span class="fib-badge fib-badge-primary">Section 1</span>
                    <h2 class="fib-card-title" style="margin-top:6px;">Acceptable System Usage &amp; Account Eligibility</h2>
                </div>
            </div>
            <div class="fib-card-body" style="color:var(--fib-text); font-size:14px; line-height:1.7;">
                <p style="margin-top:0;">
                    FindItBack is operated as an official campus service to help students, faculty, and personnel of <strong>Cebu Technological University &ndash; Daanbantayan Campus</strong> recover lost belongings and return found property safely.
                </p>
                <ul style="margin:0; padding-left:20px;">
                    <li><strong>Eligible Users:</strong> Public visitors may browse approved lost-and-found notices. Creating lost-item reports or filing ownership claims requires an active personal account with both a verified email address and administrator-approved CTU institutional identification.</li>
                    <li><strong>One Account Per Institutional ID:</strong> Users may register only one personal account corresponding to their valid CTU Student ID or Employee/Staff ID. Creating duplicate accounts, using another person's identity, or falsifying affiliation is strictly prohibited.</li>
                    <li><strong>Prohibited Misuse:</strong> You must not submit fraudulent ownership claims, fabricated item reports, spam, offensive material, automated scraping requests, or attempt to bypass access controls, CSRF tokens, or another user's private files.</li>
                </ul>
            </div>
        </section>

        <section id="reporting" class="fib-card">
            <div class="fib-card-header">
                <div>
                    <span class="fib-badge fib-badge-info">Section 2</span>
                    <h2 class="fib-card-title" style="margin-top:6px;">Reporting Responsibilities</h2>
                </div>
            </div>
            <div class="fib-card-body" style="color:var(--fib-text); font-size:14px; line-height:1.7;">
                <ul style="margin:0; padding-left:20px;">
                    <li><strong>Accurate Lost Reports:</strong> When reporting a misplaced belonging, provide truthful descriptions, accurate dates, and campus locations. Do not publish sensitive personal data (such as government ID numbers, ATM/PINs, passwords, or confidential account numbers) inside public descriptions.</li>
                    <li><strong>No Photo Required:</strong> If you do not have a photograph of your belonging, you may select <em>&ldquo;I cannot provide a photograph.&rdquo;</em> and provide detailed descriptive and private identifying clues instead.</li>
                    <li><strong>Surrendering Found Belongings:</strong> Any found property discovered on campus must be physically surrendered to the <strong><?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?></strong> (<?= htmlspecialchars($custodyOfficeLocation, ENT_QUOTES, 'UTF-8') ?>) or Main Campus Guardhouse rather than held privately. Only authorized SSG custodians log physical custody and publish verified found listings.</li>
                    <li><strong>Prompt Withdrawal &amp; Updates:</strong> If you recover a lost item on your own before it is claimed or matched, promptly withdraw your lost report in <em>My Reports</em>. If an administrator requests additional clarification (<em>Needs Information</em>), respond truthfully via the <em>Edit Submission</em> action while the submission remains open for review.</li>
                </ul>
            </div>
        </section>

        <section id="claims-release" class="fib-card">
            <div class="fib-card-header">
                <div>
                    <span class="fib-badge fib-badge-success">Section 3</span>
                    <h2 class="fib-card-title" style="margin-top:6px;">Claim Procedures, SSG Verification &amp; Physical Item Release</h2>
                </div>
            </div>
            <div class="fib-card-body" style="color:var(--fib-text); font-size:14px; line-height:1.7;">
                <ul style="margin:0; padding-left:20px;">
                    <li><strong>Truthful Ownership Claims:</strong> You may submit an ownership claim only for property that genuinely belongs to you (or that you are formally authorized by the owner to claim through campus administration). Providing misleading answers or forged proof receipts may result in claim rejection and account restriction.</li>
                    <li><strong>SSG Verification Review:</strong> Authorized SSG personnel and system administrators compare claimant explanations, private identifying clues, alternative descriptions, and attachments against the physical item held in custody and may ask follow-up verification questions prior to deciding a claim.</li>
                    <li><strong>Approval Does Not Equal Final Handover:</strong> Online claim approval marks the item as <em>Ready for Collection</em> and reserves it for pickup. Ownership transfer and claim completion occur <strong>only</strong> after you appear in person at the <?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?>, present your physical CTU Institutional ID for identity matching, and an authorized SSG custodian logs the formal release receipt.</li>
                    <li><strong>Unclaimed Property Retention:</strong> Found belongings held for <?= $reviewDays ?>+ days without verified collection enter administrative retention review and may, after <?= $criticalDays ?> days, undergo institutional disposition (such as transfer to OSAS, archiving, or authorized campus action) under university property guidelines.</li>
                </ul>
            </div>
        </section>

        <section id="restrictions" class="fib-card">
            <div class="fib-card-header">
                <div>
                    <span class="fib-badge fib-badge-warning">Section 4</span>
                    <h2 class="fib-card-title" style="margin-top:6px;">User Responsibilities, Account Restrictions &amp; Document Updates</h2>
                </div>
            </div>
            <div class="fib-card-body" style="color:var(--fib-text); font-size:14px; line-height:1.7;">
                <ul style="margin:0; padding-left:20px;">
                    <li><strong>Credential Safeguarding:</strong> You are responsible for keeping your password confidential and signing out after using shared campus or library computers. Report suspected unauthorized access to campus administrators immediately.</li>
                    <li><strong>Moderation &amp; Enforcement:</strong> Campus administrators may reject listings, revoke uncollected claim approvals for valid operational reasons, or suspend/deactivate accounts involved in abuse, false claims, identity falsification, or policy violations.</li>
                    <li><strong>Material Revisions &amp; Re-Acknowledgment:</strong> FindItBack tracks document revisions by explicit version numbers (currently <strong>Terms v<?= htmlspecialchars($legalVersions['terms_version'], ENT_QUOTES, 'UTF-8') ?></strong>). When material changes are made to these Terms of Use, users may be asked upon sign-in to review and re-confirm the updated version before continuing.</li>
                    <li><strong>Institutional Review Notice:</strong> Operation of FindItBack remains subject to official Cebu Technological University &ndash; Daanbantayan Campus rules, SSG custody procedures, and applicable student/employee handbooks.</li>
                </ul>

                <div style="margin-top:16px; display:flex; flex-wrap:wrap; gap:10px;">
                    <a href="<?= BASE_URL ?>privacy.php" class="fib-btn fib-btn-primary fib-btn-sm">Read Privacy Notice</a>
                    <a href="<?= BASE_URL ?>help.php" class="fib-btn fib-btn-outline fib-btn-sm">View Campus Guidelines</a>
                    <a href="<?= BASE_URL ?>index.php" class="fib-btn fib-btn-soft fib-btn-sm">Back to Home</a>
                </div>
            </div>
        </section>

    </div>

</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
