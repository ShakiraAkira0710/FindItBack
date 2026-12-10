<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';

requireCustodian();

$sysSettings = getSystemSettings($pdo);
$custodyOfficeName = $sysSettings['custody_office_name'] ?? 'Supreme Student Government (SSG) Office';
$reviewDays = max(1, (int)($sysSettings['unclaimed_review_days'] ?? 60));
$criticalDays = max($reviewDays + 1, (int)($sysSettings['unclaimed_critical_days'] ?? 90));

// Real record selectors for Item Processing documents (read-only)
$foundItems = $pdo->query("
    SELECT id, title, category, custody_status, received_at, created_at
    FROM items
    WHERE LOWER(TRIM(type)) = 'found'
    ORDER BY COALESCE(received_at, created_at) DESC, id DESC
    LIMIT 100
")->fetchAll(PDO::FETCH_ASSOC);

$allClaims = $pdo->query("
    SELECT claims.id, claims.status, claims.created_at,
           items.title AS item_title,
           users.name AS claimant_name
    FROM claims
    JOIN items ON claims.item_id = items.id
    JOIN users ON claims.user_id = users.id
    ORDER BY claims.created_at DESC, claims.id DESC
    LIMIT 100
")->fetchAll(PDO::FETCH_ASSOC);

$releasedClaims = $pdo->query("
    SELECT claims.id, claims.released_to, claims.released_at,
           items.title AS item_title
    FROM claims
    JOIN items ON claims.item_id = items.id
    WHERE claims.status = 'completed' AND claims.released_at IS NOT NULL
    ORDER BY claims.released_at DESC, claims.id DESC
    LIMIT 100
")->fetchAll(PDO::FETCH_ASSOC);

$auditActionTypes = isAdmin()
    ? $pdo->query('SELECT DISTINCT action FROM audit_logs ORDER BY action')->fetchAll(PDO::FETCH_COLUMN)
    : [];

$pageTitle = 'Printable Documents & Reports - FindItBack';
$footerMode = 'none';
require __DIR__ . '/../includes/header.php';
?>

<div class="fib-page fib-page-wide">

    <header class="fib-page-header">
        <div>
            <span class="fib-eyebrow"><?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?></span>
            <h1 class="fib-page-title">Printable Documents &amp; Official Reports</h1>
            <p class="fib-page-subtitle">Generate CTU–Daanbantayan institutional custody forms, verification records, release receipts, and monitoring registers.</p>
        </div>
        <div class="fib-header-actions">
            <a href="<?= BASE_URL . (isAdmin() ? 'admin/index.php' : 'ssg/index.php') ?>" class="fib-btn fib-btn-soft fib-btn-sm">
                <?= renderIcon('arrow-left', '', 14) ?> Back to Dashboard
            </a>
        </div>
    </header>

    <!-- SECTION 1: INVENTORY AND MONITORING -->
    <section class="fib-card" style="margin-bottom:20px;" aria-labelledby="sec-inv-monitoring">
        <div class="fib-card-header">
            <div>
                <h2 class="fib-card-title" id="sec-inv-monitoring">Inventory and Monitoring</h2>
                <p class="fib-card-subtitle">A4 landscape operational registers for campus inventory, unclaimed custody review, and physical custody tracking.</p>
            </div>
        </div>
        <div class="fib-card-body" style="display:flex; flex-direction:column; gap:14px;">

            <!-- Inventory Report -->
            <div class="fib-subpanel">
                <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:10px; margin-bottom:10px;">
                    <div>
                        <strong style="color:var(--fib-ink); font-size:14px;">Inventory Report</strong>
                        <span class="fib-help" style="margin-top:2px;">Official list of items managed in FindItBack with classification, dates, location, listing status, custody state, and remarks.</span>
                    </div>
                </div>
                <form method="GET" action="<?= BASE_URL ?>admin/print_inventory.php" target="_blank" class="fib-filter-form" style="align-items:flex-end;">
                    <div class="fib-filter-group">
                        <label for="inv_type" class="fib-label">Classification</label>
                        <select id="inv_type" name="type" class="fib-select">
                            <option value="">All (Found &amp; Lost)</option>
                            <option value="found">Found Items Only</option>
                            <option value="lost">Lost Notices Only</option>
                        </select>
                    </div>
                    <div class="fib-filter-group">
                        <label for="inv_status" class="fib-label">Listing Status</label>
                        <select id="inv_status" name="status" class="fib-select">
                            <option value="">All Statuses</option>
                            <option value="pending">Pending</option>
                            <option value="needs_information">Needs Information</option>
                            <option value="approved">Published / Approved</option>
                            <option value="hidden">Hidden / Internal</option>
                            <option value="returned">Returned</option>
                            <option value="rejected">Rejected</option>
                        </select>
                    </div>
                    <div class="fib-filter-group">
                        <label for="inv_custody" class="fib-label">Custody Status</label>
                        <select id="inv_custody" name="custody_status" class="fib-select">
                            <option value="">All Custody States</option>
                            <option value="in_custody">In Custody</option>
                            <option value="published">Published</option>
                            <option value="ready_for_release">Ready for Release</option>
                            <option value="released">Released</option>
                            <option value="disposed">Closed / Disposed</option>
                        </select>
                    </div>
                    <div class="fib-filter-group">
                        <label for="inv_from" class="fib-label">Date From</label>
                        <input type="date" id="inv_from" name="date_from" class="fib-input">
                    </div>
                    <div class="fib-filter-group">
                        <label for="inv_to" class="fib-label">Date To</label>
                        <input type="date" id="inv_to" name="date_to" class="fib-input">
                    </div>
                    <div class="fib-filter-group-grow">
                        <label for="inv_search" class="fib-label">Keyword / Location</label>
                        <input type="search" id="inv_search" name="search" class="fib-input" placeholder="Title, category, location...">
                    </div>
                    <div class="fib-filter-actions">
                        <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                            <?= renderIcon('printer', '', 14) ?> Open Inventory Report
                        </button>
                    </div>
                </form>
            </div>

            <!-- Unclaimed Items Report -->
            <div class="fib-subpanel">
                <div style="margin-bottom:10px;">
                    <strong style="color:var(--fib-ink); font-size:14px;">Unclaimed Items Report</strong>
                    <span class="fib-help" style="margin-top:2px;">Monitors active unclaimed found property at SSG Desk with days held and latest audit actions. Excludes lost reports and returned/released items.</span>
                </div>
                <form method="GET" action="<?= BASE_URL ?>admin/print_unclaimed.php" target="_blank" class="fib-filter-form" style="align-items:flex-end;">
                    <div class="fib-filter-group">
                        <label for="unc_custody" class="fib-label">Custody Queue</label>
                        <select id="unc_custody" name="custody" class="fib-select">
                            <option value="active">Active Unclaimed Custody</option>
                            <option value="disposed">Closed / Disposed Archive</option>
                            <option value="all">All Custody Queues</option>
                        </select>
                    </div>
                    <div class="fib-filter-group">
                        <label for="unc_age" class="fib-label">Holding Period</label>
                        <select id="unc_age" name="age" class="fib-select">
                            <option value="60"><?= $reviewDays ?>+ Days (Retention Review)</option>
                            <option value="90"><?= $criticalDays ?>+ Days (Extended Holding)</option>
                            <option value="30">30–<?= max(30, $reviewDays - 1) ?> Days (Approaching Threshold)</option>
                            <option value="all">All Holding Periods</option>
                        </select>
                    </div>
                    <div class="fib-filter-group-grow">
                        <label for="unc_search" class="fib-label">Keyword / Storage</label>
                        <input type="search" id="unc_search" name="search" class="fib-input" placeholder="Item title, category, locker...">
                    </div>
                    <div class="fib-filter-actions">
                        <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                            <?= renderIcon('printer', '', 14) ?> Open Unclaimed Report
                        </button>
                    </div>
                </form>
            </div>

            <!-- Physical Custody Log -->
            <div class="fib-subpanel">
                <div style="margin-bottom:10px;">
                    <strong style="color:var(--fib-ink); font-size:14px;">Physical Custody Log</strong>
                    <span class="fib-help" style="margin-top:2px;">Chronological ledger of surrendered found items tracked through intake, shelf storage, release, or closed disposition.</span>
                </div>
                <form method="GET" action="<?= BASE_URL ?>admin/print_custody_log.php" target="_blank" class="fib-filter-form" style="align-items:flex-end;">
                    <div class="fib-filter-group">
                        <label for="clog_status" class="fib-label">Custody State</label>
                        <select id="clog_status" name="custody_status" class="fib-select">
                            <option value="">All Tracked States</option>
                            <option value="in_custody">In Custody</option>
                            <option value="published">Published</option>
                            <option value="ready_for_release">Ready for Release</option>
                            <option value="released">Released</option>
                            <option value="disposed">Closed / Disposed</option>
                        </select>
                    </div>
                    <div class="fib-filter-group">
                        <label for="clog_from" class="fib-label">Date From</label>
                        <input type="date" id="clog_from" name="date_from" class="fib-input">
                    </div>
                    <div class="fib-filter-group">
                        <label for="clog_to" class="fib-label">Date To</label>
                        <input type="date" id="clog_to" name="date_to" class="fib-input">
                    </div>
                    <div class="fib-filter-group-grow">
                        <label for="clog_search" class="fib-label">Keyword</label>
                        <input type="search" id="clog_search" name="search" class="fib-input" placeholder="Item title, bin, surrenderer...">
                    </div>
                    <div class="fib-filter-actions">
                        <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                            <?= renderIcon('printer', '', 14) ?> Open Custody Log
                        </button>
                    </div>
                </form>
            </div>

        </div>
    </section>

    <!-- SECTION 2: ITEM PROCESSING -->
    <section class="fib-card" style="margin-bottom:20px;" aria-labelledby="sec-item-processing">
        <div class="fib-card-header">
            <div>
                <h2 class="fib-card-title" id="sec-item-processing">Item Processing</h2>
                <p class="fib-card-subtitle">Standalone A4 portrait forms tied directly to recorded found-property intakes, ownership claims, and confirmed handovers.</p>
            </div>
        </div>
        <div class="fib-card-body">
            <div class="fib-grid-3" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:14px;">

                <!-- Item Intake / Receiving Form -->
                <div class="fib-subpanel" style="display:flex; flex-direction:column; justify-content:space-between; gap:10px;">
                    <div>
                        <strong style="color:var(--fib-ink); font-size:14px;">Item Intake / Receiving Form</strong>
                        <span class="fib-help" style="margin-top:3px;">Documents physical surrender of a found item, storage location, receiving SSG custodian, and turnover acknowledgment.</span>
                    </div>
                    <?php if (empty($foundItems)): ?>
                        <div style="font-size:12px; color:var(--fib-muted); padding:8px 0;">
                            No found-item intake records exist yet. Log a surrendered item in <a href="<?= BASE_URL ?>admin/receive_item.php" style="color:var(--fib-primary); font-weight:700;">Receive Found Item</a> first.
                        </div>
                    <?php else: ?>
                        <form method="GET" action="<?= BASE_URL ?>admin/print_intake.php" target="_blank" style="display:flex; flex-direction:column; gap:8px;">
                            <label for="intake_item_id" class="fib-label">Select Found Item Record</label>
                            <select id="intake_item_id" name="item_id" class="fib-select" required>
                                <?php foreach ($foundItems as $fi): ?>
                                    <option value="<?= (int)$fi['id'] ?>">
                                        #<?= (int)$fi['id'] ?> — <?= htmlspecialchars($fi['title'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars(strtoupper(str_replace('_', ' ', $fi['custody_status'] ?: 'none')), ENT_QUOTES, 'UTF-8') ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                                <?= renderIcon('printer', '', 14) ?> Open Intake Form
                            </button>
                        </form>
                    <?php endif; ?>
                </div>

                <!-- Claim Verification Record -->
                <div class="fib-subpanel" style="display:flex; flex-direction:column; justify-content:space-between; gap:10px;">
                    <div>
                        <strong style="color:var(--fib-ink); font-size:14px;">Claim Verification Record</strong>
                        <span class="fib-help" style="margin-top:3px;">Restricted SSG assessment sheet summarizing claim evidence, verification questions, decision, and reviewing custodian.</span>
                    </div>
                    <?php if (empty($allClaims)): ?>
                        <div style="font-size:12px; color:var(--fib-muted); padding:8px 0;">
                            No ownership claims have been submitted yet. Verification records become available once a claim is filed.
                        </div>
                    <?php else: ?>
                        <form method="GET" action="<?= BASE_URL ?>admin/print_claim_verification.php" target="_blank" style="display:flex; flex-direction:column; gap:8px;">
                            <label for="verif_claim_id" class="fib-label">Select Claim Record</label>
                            <select id="verif_claim_id" name="claim_id" class="fib-select" required>
                                <?php foreach ($allClaims as $cl): ?>
                                    <option value="<?= (int)$cl['id'] ?>">
                                        Claim #<?= (int)$cl['id'] ?> — <?= htmlspecialchars($cl['item_title'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars(ucwords(str_replace('_', ' ', $cl['status'])), ENT_QUOTES, 'UTF-8') ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                                <?= renderIcon('printer', '', 14) ?> Open Verification Record
                            </button>
                        </form>
                    <?php endif; ?>
                </div>

                <!-- Item Release / Return Receipt -->
                <div class="fib-subpanel" style="display:flex; flex-direction:column; justify-content:space-between; gap:10px;">
                    <div>
                        <strong style="color:var(--fib-ink); font-size:14px;">Item Release / Return Receipt</strong>
                        <span class="fib-help" style="margin-top:3px;">Generated exclusively for claims whose actual physical handover has been completed and logged at the SSG Desk.</span>
                    </div>
                    <?php if (empty($releasedClaims)): ?>
                        <div style="font-size:12px; color:var(--fib-muted); padding:8px 0;">
                            No completed physical handovers recorded yet. Confirm release on an approved claim in <a href="<?= BASE_URL ?>admin/claims.php?status=approved" style="color:var(--fib-primary); font-weight:700;">Claims Desk</a> before generating a receipt.
                        </div>
                    <?php else: ?>
                        <form method="GET" action="<?= BASE_URL ?>admin/print_receipt.php" target="_blank" style="display:flex; flex-direction:column; gap:8px;">
                            <input type="hidden" name="doc" value="release">
                            <label for="rel_claim_id" class="fib-label">Select Completed Release</label>
                            <select id="rel_claim_id" name="claim_id" class="fib-select" required>
                                <?php foreach ($releasedClaims as $rc): ?>
                                    <option value="<?= (int)$rc['id'] ?>">
                                        Claim #<?= (int)$rc['id'] ?> — <?= htmlspecialchars($rc['item_title'], ENT_QUOTES, 'UTF-8') ?> (Released <?= date('M d, Y', strtotime($rc['released_at'])) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                                <?= renderIcon('printer', '', 14) ?> Open Release Receipt
                            </button>
                        </form>
                    <?php endif; ?>
                </div>

            </div>
        </div>
    </section>

    <!-- SECTION 3: ADMINISTRATIVE RECORDS -->
    <section class="fib-card" aria-labelledby="sec-admin-records">
        <div class="fib-card-header">
            <div>
                <h2 class="fib-card-title" id="sec-admin-records">Administrative Records</h2>
                <p class="fib-card-subtitle">Operational summaries of ownership claims, information requests, and administrator-level governance trails.</p>
            </div>
        </div>
        <div class="fib-card-body" style="display:flex; flex-direction:column; gap:14px;">

            <!-- Claims Summary Report -->
            <div class="fib-subpanel">
                <div style="margin-bottom:10px;">
                    <strong style="color:var(--fib-ink); font-size:14px;">Claims Summary Report</strong>
                    <span class="fib-help" style="margin-top:2px;">Summary register of claim statuses, review dates, and physical releases without exposing confidential proof attachments.</span>
                </div>
                <form method="GET" action="<?= BASE_URL ?>admin/print_claims_report.php" target="_blank" class="fib-filter-form" style="align-items:flex-end;">
                    <div class="fib-filter-group">
                        <label for="clm_status" class="fib-label">Claim Status</label>
                        <select id="clm_status" name="status" class="fib-select">
                            <option value="">All Claims</option>
                            <option value="queue">Active Verification Queue</option>
                            <option value="pending">Pending</option>
                            <option value="needs_information">Needs Information</option>
                            <option value="under_verification">Under Verification</option>
                            <option value="approved">Approved (Ready for Collection)</option>
                            <option value="completed">Completed Releases</option>
                            <option value="rejected">Rejected</option>
                        </select>
                    </div>
                    <div class="fib-filter-group">
                        <label for="clm_from" class="fib-label">Date From</label>
                        <input type="date" id="clm_from" name="date_from" class="fib-input">
                    </div>
                    <div class="fib-filter-group">
                        <label for="clm_to" class="fib-label">Date To</label>
                        <input type="date" id="clm_to" name="date_to" class="fib-input">
                    </div>
                    <div class="fib-filter-group-grow">
                        <label for="clm_search" class="fib-label">Search</label>
                        <input type="search" id="clm_search" name="search" class="fib-input" placeholder="Item title, claimant name...">
                    </div>
                    <div class="fib-filter-actions">
                        <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                            <?= renderIcon('printer', '', 14) ?> Open Claims Summary
                        </button>
                    </div>
                </form>
            </div>

            <!-- Information Request History -->
            <div class="fib-subpanel">
                <div style="margin-bottom:10px;">
                    <strong style="color:var(--fib-ink); font-size:14px;">Information Request History</strong>
                    <span class="fib-help" style="margin-top:2px;">Chronological record of additional information and verification questions sent on lost reports and ownership claims.</span>
                </div>
                <form method="GET" action="<?= BASE_URL ?>admin/print_info_requests.php" target="_blank" class="fib-filter-form" style="align-items:flex-end;">
                    <div class="fib-filter-group">
                        <label for="irq_entity" class="fib-label">Submission Type</label>
                        <select id="irq_entity" name="entity_type" class="fib-select">
                            <option value="">Items &amp; Claims</option>
                            <option value="item">Item Reports</option>
                            <option value="claim">Ownership Claims</option>
                        </select>
                    </div>
                    <div class="fib-filter-group">
                        <label for="irq_status" class="fib-label">Request Status</label>
                        <select id="irq_status" name="status" class="fib-select">
                            <option value="">All States</option>
                            <option value="open">Open</option>
                            <option value="answered">Answered</option>
                            <option value="closed">Closed</option>
                        </select>
                    </div>
                    <div class="fib-filter-group">
                        <label for="irq_from" class="fib-label">Date From</label>
                        <input type="date" id="irq_from" name="date_from" class="fib-input">
                    </div>
                    <div class="fib-filter-group">
                        <label for="irq_to" class="fib-label">Date To</label>
                        <input type="date" id="irq_to" name="date_to" class="fib-input">
                    </div>
                    <div class="fib-filter-actions">
                        <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                            <?= renderIcon('printer', '', 14) ?> Open Request History
                        </button>
                    </div>
                </form>
            </div>

            <?php if (isAdmin()): ?>
                <!-- Audit Log Report (System Administrator Only) -->
                <div class="fib-subpanel">
                    <div style="margin-bottom:10px;">
                        <strong style="color:var(--fib-ink); font-size:14px;">Audit Log Report <span class="fib-badge fib-badge-primary" style="margin-left:6px;">Admin Only</span></strong>
                        <span class="fib-help" style="margin-top:2px;">Printable register of recorded administrative and custodian accountability events.</span>
                    </div>
                    <form method="GET" action="<?= BASE_URL ?>admin/print_audit_logs.php" target="_blank" class="fib-filter-form" style="align-items:flex-end;">
                        <div class="fib-filter-group">
                            <label for="aud_action" class="fib-label">Action Filter</label>
                            <select id="aud_action" name="action_filter" class="fib-select">
                                <option value="">All Actions</option>
                                <?php foreach ($auditActionTypes as $act): ?>
                                    <option value="<?= htmlspecialchars($act, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($act, ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="fib-filter-group">
                            <label for="aud_from" class="fib-label">Date From</label>
                            <input type="date" id="aud_from" name="date_from" class="fib-input">
                        </div>
                        <div class="fib-filter-group">
                            <label for="aud_to" class="fib-label">Date To</label>
                            <input type="date" id="aud_to" name="date_to" class="fib-input">
                        </div>
                        <div class="fib-filter-group-grow">
                            <label for="aud_search" class="fib-label">Search Actor / Details</label>
                            <input type="search" id="aud_search" name="search" class="fib-input" placeholder="Actor name, entity, keyword...">
                        </div>
                        <div class="fib-filter-actions">
                            <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                                <?= renderIcon('printer', '', 14) ?> Open Audit Log Report
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Account Verification Report (System Administrator Only) -->
                <div class="fib-subpanel">
                    <div style="margin-bottom:10px;">
                        <strong style="color:var(--fib-ink); font-size:14px;">Account Verification Report <span class="fib-badge fib-badge-primary" style="margin-left:6px;">Admin Only</span></strong>
                        <span class="fib-help" style="margin-top:2px;">Summary of campus ID verification, email confirmation, and account statuses without exposing ID document images or tokens.</span>
                    </div>
                    <form method="GET" action="<?= BASE_URL ?>admin/print_account_verifications.php" target="_blank" class="fib-filter-form" style="align-items:flex-end;">
                        <div class="fib-filter-group">
                            <label for="acc_verif" class="fib-label">ID Verification Status</label>
                            <select id="acc_verif" name="verification_status" class="fib-select">
                                <option value="">All Verification States</option>
                                <option value="pending">Pending Review</option>
                                <option value="verified">Verified</option>
                                <option value="requires_resubmission">Requires Resubmission</option>
                                <option value="rejected">Rejected</option>
                            </select>
                        </div>
                        <div class="fib-filter-group">
                            <label for="acc_type" class="fib-label">Account Type</label>
                            <select id="acc_type" name="user_type" class="fib-select">
                                <option value="">Students &amp; Staff</option>
                                <option value="student">Students Only</option>
                                <option value="staff">Staff Only</option>
                            </select>
                        </div>
                        <div class="fib-filter-group-grow">
                            <label for="acc_search" class="fib-label">Search Name / ID / Unit</label>
                            <input type="search" id="acc_search" name="search" class="fib-input" placeholder="Name, ID number, program...">
                        </div>
                        <div class="fib-filter-actions">
                            <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                                <?= renderIcon('printer', '', 14) ?> Open Verification Report
                            </button>
                        </div>
                    </form>
                </div>
            <?php else: ?>
                <div style="font-size:12px; color:var(--fib-muted); padding:4px 2px;">
                    System-wide Audit Log Reports and Account Verification Reports require System Administrator privileges and are restricted from SSG Custody accounts.
                </div>
            <?php endif; ?>

        </div>
    </section>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
