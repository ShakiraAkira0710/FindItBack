<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

requireAdmin();

// 1. Core Metrics & 7 Dedicated Verification Counters
$totalUsers = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$studentUsers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'user' AND user_type = 'student'")->fetchColumn();
$staffUsers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'user' AND user_type = 'staff'")->fetchColumn();
$ssgUsers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'ssg' AND account_status = 'active'")->fetchColumn();
$adminUsers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();

$sysSettings = getSystemSettings($pdo);
$reviewDays = max(1, (int)($sysSettings['unclaimed_review_days'] ?? 60));

// 7 Verification & Oversight counters
$pendingStudentVerifications = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'user' AND user_type = 'student' AND verification_status = 'pending'")->fetchColumn();
$pendingStaffVerifications = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'user' AND user_type = 'staff' AND verification_status = 'pending'")->fetchColumn();
$pendingReports = (int) $pdo->query("SELECT COUNT(*) FROM items WHERE status IN ('pending', 'needs_information')")->fetchColumn();
$pendingClaims = (int) $pdo->query("SELECT COUNT(*) FROM claims WHERE status IN ('pending', 'needs_information', 'under_verification')")->fetchColumn();
$approvedReports = (int) $pdo->query("SELECT COUNT(*) FROM items WHERE status = 'approved' AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))")->fetchColumn();
$rejectedReports = (int) $pdo->query("SELECT COUNT(*) FROM items WHERE status = 'rejected'")->fetchColumn();
$returnedReports = (int) $pdo->query("SELECT COUNT(*) FROM items WHERE status = 'returned'")->fetchColumn();

$totalReports = (int) $pdo->query('SELECT COUNT(*) FROM items')->fetchColumn();
$totalClaims = (int) $pdo->query('SELECT COUNT(*) FROM claims')->fetchColumn();
$unclaimedCount = (int) $pdo->query("SELECT COUNT(*) FROM items WHERE status = 'approved' AND LOWER(TRIM(type)) = 'found' AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned')) AND DATEDIFF(NOW(), COALESCE(received_at, created_at)) >= " . $reviewDays)->fetchColumn();

// 2. Fetch Lists for the 7 Verification Hub Panels
// Section 1: Pending Student Verification
$pendingStudents = $pdo->query("
    SELECT id, name, id_printed_name, student_id, email, email_verification_status, contact_number, academic_program, year_level, section, id_image, created_at
    FROM users
    WHERE role = 'user' AND user_type = 'student' AND verification_status = 'pending'
    ORDER BY created_at DESC LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);

// Section 2: Pending Staff Verification
$pendingStaff = $pdo->query("
    SELECT id, name, id_printed_name, student_id, email, email_verification_status, contact_number, department_office, position, id_image, created_at
    FROM users
    WHERE role = 'user' AND user_type = 'staff' AND verification_status = 'pending'
    ORDER BY created_at DESC LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);

// Section 3: Pending & Needs-Info Lost and Found Reports
$pendingReportsList = $pdo->query("
    SELECT items.*, users.name AS reporter, users.user_type, users.student_id AS reporter_id_num, users.verification_status AS reporter_vstatus
    FROM items
    JOIN users ON items.user_id = users.id
    WHERE items.status IN ('pending', 'needs_information')
    ORDER BY items.created_at DESC LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);

// Section 4: Pending Claim Requests
$pendingClaimsList = $pdo->query("
    SELECT claims.*, items.title, items.category, users.name AS claimant_name, users.user_type, users.student_id AS claimant_id_num, users.verification_status AS claimant_vstatus
    FROM claims
    JOIN items ON claims.item_id = items.id
    JOIN users ON claims.user_id = users.id
    WHERE claims.status IN ('pending', 'needs_information', 'under_verification')
    ORDER BY claims.created_at DESC LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);

// Section 5: Approved Reports
$approvedReportsList = $pdo->query("
    SELECT items.*, users.name AS reporter
    FROM items
    JOIN users ON items.user_id = users.id
    WHERE items.status = 'approved'
      AND (items.disposition_status IS NULL OR items.disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))
    ORDER BY items.created_at DESC LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);

// Section 6: Rejected Reports
$rejectedReportsList = $pdo->query("
    SELECT items.*, users.name AS reporter
    FROM items
    JOIN users ON items.user_id = users.id
    WHERE items.status = 'rejected'
    ORDER BY items.created_at DESC LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);

// Section 7: Returned Items
$returnedItemsList = $pdo->query("
    SELECT items.*, users.name AS reporter,
           (SELECT name FROM users WHERE id = (SELECT user_id FROM claims WHERE item_id = items.id AND status = 'completed' LIMIT 1)) AS claimant_name,
           (SELECT id FROM claims WHERE item_id = items.id AND status = 'completed' LIMIT 1) AS release_claim_id
    FROM items
    JOIN users ON items.user_id = users.id
    WHERE items.status = 'returned'
    ORDER BY items.updated_at DESC LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Admin Dashboard - FindItBack';
$footerMode = 'none';
require __DIR__ . '/../includes/header.php';
?>

<div class="fib-page fib-page-wide">

    <header class="fib-page-header">
        <div>
            <span class="fib-eyebrow">System Administration</span>
            <h1 class="fib-page-title">Administration Dashboard</h1>
            <p class="fib-page-subtitle">Manage user verification, authorize SSG custodians, configure policy settings, and monitor audit logs.</p>
        </div>

        <div class="fib-header-actions">
            <a href="users.php?verification_status=pending" class="fib-btn fib-btn-secondary">
                Verify Users (<?= $pendingStudentVerifications + $pendingStaffVerifications ?>)
            </a>
            <a href="ssg_accounts.php" class="fib-btn fib-btn-primary fib-btn-sm">
                SSG Personnel (<?= $ssgUsers ?>)
            </a>
            <a href="settings.php" class="fib-btn fib-btn-outline fib-btn-sm">
                System Settings
            </a>
            <a href="audit_logs.php" class="fib-btn fib-btn-outline fib-btn-sm">
                Audit Logs
            </a>
        </div>
    </header>

    <div style="margin-bottom:10px;">
        <span class="fib-eyebrow" style="margin-bottom:0;">System Queues &amp; Custody Activity</span>
    </div>

    <section class="fib-stats-grid-4" aria-label="Operational Queues">
        <button type="button" onclick="switchHubTab('tab-students')" class="fib-stat-card" style="text-align:left; cursor:pointer;">
            <span class="fib-stat-label">1. Pending Students</span>
            <span class="fib-stat-value" style="color:<?= $pendingStudentVerifications > 0 ? 'var(--fib-primary)' : 'var(--fib-ink)' ?>;"><?= $pendingStudentVerifications ?></span>
            <span class="fib-stat-hint">ID review required</span>
        </button>

        <button type="button" onclick="switchHubTab('tab-staff')" class="fib-stat-card accent-info" style="text-align:left; cursor:pointer;">
            <span class="fib-stat-label">2. Pending Staff</span>
            <span class="fib-stat-value" style="color:<?= $pendingStaffVerifications > 0 ? 'var(--fib-info-text)' : 'var(--fib-ink)' ?>;"><?= $pendingStaffVerifications ?></span>
            <span class="fib-stat-hint">Faculty / employee ID</span>
        </button>

        <button type="button" onclick="switchHubTab('tab-reports')" class="fib-stat-card accent-warning" style="text-align:left; cursor:pointer;">
            <span class="fib-stat-label">3. Pending Reports</span>
            <span class="fib-stat-value" style="color:<?= $pendingReports > 0 ? 'var(--fib-warning-text)' : 'var(--fib-ink)' ?>;"><?= $pendingReports ?></span>
            <span class="fib-stat-hint">Lost / found approval</span>
        </button>

        <button type="button" onclick="switchHubTab('tab-claims')" class="fib-stat-card accent-warning" style="text-align:left; cursor:pointer;">
            <span class="fib-stat-label">4. Claim Queue</span>
            <span class="fib-stat-value" style="color:<?= $pendingClaims > 0 ? 'var(--fib-warning-text)' : 'var(--fib-ink)' ?>;"><?= $pendingClaims ?></span>
            <span class="fib-stat-hint">SSG verification queue</span>
        </button>

        <button type="button" onclick="switchHubTab('tab-approved')" class="fib-stat-card accent-success" style="text-align:left; cursor:pointer;">
            <span class="fib-stat-label">5. Published Reports</span>
            <span class="fib-stat-value" style="color:var(--fib-success-text);"><?= $approvedReports ?></span>
            <span class="fib-stat-hint">Active on campus board</span>
        </button>

        <button type="button" onclick="switchHubTab('tab-rejected')" class="fib-stat-card accent-danger" style="text-align:left; cursor:pointer;">
            <span class="fib-stat-label">6. Rejected Reports</span>
            <span class="fib-stat-value" style="color:var(--fib-danger-text);"><?= $rejectedReports ?></span>
            <span class="fib-stat-hint">Declined submissions</span>
        </button>

        <button type="button" onclick="switchHubTab('tab-returned')" class="fib-stat-card accent-info" style="text-align:left; cursor:pointer;">
            <span class="fib-stat-label">7. Returned Items</span>
            <span class="fib-stat-value" style="color:var(--fib-info-text);"><?= $returnedReports ?></span>
            <span class="fib-stat-hint">Completed handovers</span>
        </button>

        <a href="ssg_accounts.php" class="fib-stat-card accent-neutral">
            <span class="fib-stat-label">8. SSG Custodians</span>
            <span class="fib-stat-value" style="color:var(--fib-primary);"><?= $ssgUsers ?></span>
            <span class="fib-stat-hint">Authorized officers</span>
        </a>
    </section>

    <section class="fib-card" style="margin-bottom:24px;">

        <div class="fib-tab-bar" role="tablist" aria-label="Operational Moderation Queues">
            <button type="button" role="tab" aria-selected="true" aria-controls="tab-students" class="hub-tab-btn active" id="btn-tab-students" onclick="switchHubTab('tab-students')">
                1. Pending Students (<?= $pendingStudentVerifications ?>)
            </button>
            <button type="button" role="tab" aria-selected="false" aria-controls="tab-staff" class="hub-tab-btn" id="btn-tab-staff" onclick="switchHubTab('tab-staff')">
                2. Pending Staff (<?= $pendingStaffVerifications ?>)
            </button>
            <button type="button" role="tab" aria-selected="false" aria-controls="tab-reports" class="hub-tab-btn" id="btn-tab-reports" onclick="switchHubTab('tab-reports')">
                3. Pending Reports (<?= $pendingReports ?>)
            </button>
            <button type="button" role="tab" aria-selected="false" aria-controls="tab-claims" class="hub-tab-btn" id="btn-tab-claims" onclick="switchHubTab('tab-claims')">
                4. Pending Claims (<?= $pendingClaims ?>)
            </button>
            <button type="button" role="tab" aria-selected="false" aria-controls="tab-approved" class="hub-tab-btn" id="btn-tab-approved" onclick="switchHubTab('tab-approved')">
                5. Approved (<?= $approvedReports ?>)
            </button>
            <button type="button" role="tab" aria-selected="false" aria-controls="tab-rejected" class="hub-tab-btn" id="btn-tab-rejected" onclick="switchHubTab('tab-rejected')">
                6. Rejected (<?= $rejectedReports ?>)
            </button>
            <button type="button" role="tab" aria-selected="false" aria-controls="tab-returned" class="hub-tab-btn" id="btn-tab-returned" onclick="switchHubTab('tab-returned')">
                7. Returned (<?= $returnedReports ?>)
            </button>
        </div>

        <div class="fib-card-body">

            <!-- SECTION 1: PENDING STUDENT VERIFICATION -->
            <div id="tab-students" class="hub-panel" role="tabpanel" aria-labelledby="btn-tab-students" style="display:block;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h3 class="fib-card-title">Pending Student Identity Verifications</h3>
                        <p class="fib-card-subtitle">Review submitted school ID photos and enrollments before granting report or claim access.</p>
                    </div>
                    <a href="users.php?user_type=student&amp;verification_status=pending" class="fib-btn fib-btn-soft fib-btn-xs">View All in Student Records &rarr;</a>
                </div>

                <?php if (empty($pendingStudents)): ?>
                    <div class="fib-empty" style="padding:32px 20px;">
                        <div class="fib-empty-icon"><?= renderIcon('check', '', 22) ?></div>
                        <h3>No pending student verifications</h3>
                        <p style="margin-bottom:0;">All registered student accounts have been reviewed.</p>
                    </div>
                <?php else: ?>
                    <div class="fib-table-wrap">
                        <table class="fib-table">
                            <thead>
                                <tr>
                                    <th>Student Name</th>
                                    <th>Student ID</th>
                                    <th>Program / Year</th>
                                    <th>Contact &amp; Email</th>
                                    <th>Submitted School ID</th>
                                    <th>Quick Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pendingStudents as $ps): ?>
                                    <?php $psEmailOk = ($ps['email_verification_status'] ?? 'unverified') === 'verified'; ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($ps['name']) ?></strong></td>
                                        <td style="color:var(--fib-primary); font-weight:700;"><?= htmlspecialchars($ps['student_id'] ?: 'N/A') ?></td>
                                        <td><?= htmlspecialchars($ps['academic_program'] ?? 'General') ?> <?= !empty($ps['year_level']) ? '(' . htmlspecialchars($ps['year_level']) . ')' : '' ?></td>
                                        <td>
                                            <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                                <span><?= htmlspecialchars($ps['email']) ?></span>
                                                <span class="fib-badge <?= $psEmailOk ? 'fib-badge-success' : 'fib-badge-danger' ?>">
                                                    <?= $psEmailOk ? 'Email OK' : 'Unverified' ?>
                                                </span>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if (!empty($ps['id_image'])): ?>
                                                <a href="<?= BASE_URL ?>serve_file.php?type=id_document&amp;file=<?= urlencode(basename($ps['id_image'])) ?>" target="_blank" class="fib-btn fib-btn-soft fib-btn-xs">
                                                    View School ID <?= renderIcon('arrow-up-right', '', 11) ?>
                                                </a>
                                            <?php else: ?>
                                                <span style="color:var(--fib-muted); font-size:12px;">No file</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <a href="users.php?search=<?= urlencode($ps['email']) ?>" class="fib-btn fib-btn-success fib-btn-xs">
                                                Review in Directory
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- SECTION 2: PENDING STAFF VERIFICATION -->
            <div id="tab-staff" class="hub-panel" role="tabpanel" aria-labelledby="btn-tab-staff" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h3 class="fib-card-title">Pending Staff &amp; Faculty Verifications</h3>
                        <p class="fib-card-subtitle">Validate employee ID cards and campus departments.</p>
                    </div>
                    <a href="users.php?user_type=staff&amp;verification_status=pending" class="fib-btn fib-btn-soft fib-btn-xs">View All Staff &rarr;</a>
                </div>

                <?php if (empty($pendingStaff)): ?>
                    <div class="fib-empty" style="padding:32px 20px;">
                        <div class="fib-empty-icon"><?= renderIcon('check', '', 22) ?></div>
                        <h3>No pending staff or faculty verifications</h3>
                        <p style="margin-bottom:0;">All staff verification submissions are up to date.</p>
                    </div>
                <?php else: ?>
                    <div class="fib-table-wrap">
                        <table class="fib-table">
                            <thead>
                                <tr>
                                    <th>Staff Name</th>
                                    <th>Employee ID</th>
                                    <th>Department / Office</th>
                                    <th>Position</th>
                                    <th>Institutional ID</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pendingStaff as $pf): ?>
                                    <?php $pfEmailOk = ($pf['email_verification_status'] ?? 'unverified') === 'verified'; ?>
                                    <tr>
                                        <td>
                                            <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                                <strong><?= htmlspecialchars($pf['name']) ?></strong>
                                                <span class="fib-badge <?= $pfEmailOk ? 'fib-badge-success' : 'fib-badge-danger' ?>">
                                                    <?= $pfEmailOk ? 'Email OK' : 'Unverified' ?>
                                                </span>
                                            </div>
                                        </td>
                                        <td style="color:var(--fib-info-text); font-weight:700;"><?= htmlspecialchars($pf['student_id'] ?: 'N/A') ?></td>
                                        <td><?= htmlspecialchars($pf['department_office'] ?? 'Office') ?></td>
                                        <td><?= htmlspecialchars($pf['position'] ?? 'Staff') ?></td>
                                        <td>
                                            <?php if (!empty($pf['id_image'])): ?>
                                                <a href="<?= BASE_URL ?>serve_file.php?type=id_document&amp;file=<?= urlencode(basename($pf['id_image'])) ?>" target="_blank" class="fib-btn fib-btn-soft fib-btn-xs">
                                                    View ID <?= renderIcon('arrow-up-right', '', 11) ?>
                                                </a>
                                            <?php else: ?>
                                                <span style="color:var(--fib-muted); font-size:12px;">No file</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <a href="users.php?search=<?= urlencode($pf['email']) ?>" class="fib-btn fib-btn-success fib-btn-xs">
                                                Review in Directory
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- SECTION 3: PENDING LOST AND FOUND REPORTS -->
            <div id="tab-reports" class="hub-panel" role="tabpanel" aria-labelledby="btn-tab-reports" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h3 class="fib-card-title">Pending Lost &amp; Found Reports</h3>
                        <p class="fib-card-subtitle">Review submitted items, inspect photos, and approve for public campus view.</p>
                    </div>
                    <a href="items.php?status=pending" class="fib-btn fib-btn-soft fib-btn-xs">Open Moderation Queue &rarr;</a>
                </div>

                <?php if (empty($pendingReportsList)): ?>
                    <div class="fib-empty" style="padding:32px 20px;">
                        <div class="fib-empty-icon"><?= renderIcon('check', '', 22) ?></div>
                        <h3>All reports reviewed</h3>
                        <p style="margin-bottom:0;">No items currently awaiting moderation.</p>
                    </div>
                <?php else: ?>
                    <div class="fib-table-wrap">
                        <table class="fib-table">
                            <thead>
                                <tr>
                                    <th>Item Title</th>
                                    <th>Type / Category</th>
                                    <th>Campus Location</th>
                                    <th>Reported By</th>
                                    <th>Date Reported</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pendingReportsList as $pr): ?>
                                    <tr>
                                        <td>
                                            <div style="display:flex; align-items:center; gap:10px;">
                                                <?php if (!empty($pr['image'])): ?>
                                                    <img src="<?= BASE_URL . htmlspecialchars($pr['image']) ?>" alt="Photo" style="width:36px; height:36px; border-radius:var(--fib-radius-sm); object-fit:cover; border:1px solid var(--fib-border); flex-shrink:0;">
                                                <?php endif; ?>
                                                <strong>#<?= (int)$pr['id'] ?> <?= htmlspecialchars($pr['title']) ?></strong>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="fib-badge fib-badge-upper <?= strtolower($pr['type']) === 'lost' ? 'fib-badge-lost' : 'fib-badge-found' ?>">
                                                <?= htmlspecialchars($pr['type']) ?>
                                            </span>
                                            <span style="margin-left:4px;"><?= htmlspecialchars($pr['category']) ?></span>
                                        </td>
                                        <td><?= htmlspecialchars($pr['location']) ?></td>
                                        <td>
                                            <strong><?= htmlspecialchars($pr['reporter']) ?></strong>
                                            <span style="font-size:11px; color:var(--fib-primary); display:block;">ID: <?= htmlspecialchars($pr['reporter_id_num'] ?: 'N/A') ?></span>
                                        </td>
                                        <td style="color:var(--fib-muted);"><?= date('M d, Y', strtotime($pr['created_at'])) ?></td>
                                        <td>
                                            <a href="items.php?search=<?= (int)$pr['id'] ?>" class="fib-btn fib-btn-primary fib-btn-xs">
                                                Moderate &rarr;
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- SECTION 4: PENDING CLAIM REQUESTS -->
            <div id="tab-claims" class="hub-panel" role="tabpanel" aria-labelledby="btn-tab-claims" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h3 class="fib-card-title">Pending Claim Requests</h3>
                        <p class="fib-card-subtitle">Compare private identifying evidence with original found item reports.</p>
                    </div>
                    <a href="claims.php?status=pending" class="fib-btn fib-btn-soft fib-btn-xs">Open Claims Console &rarr;</a>
                </div>

                <?php if (empty($pendingClaimsList)): ?>
                    <div class="fib-empty" style="padding:32px 20px;">
                        <div class="fib-empty-icon"><?= renderIcon('check', '', 22) ?></div>
                        <h3>No pending claim requests</h3>
                        <p style="margin-bottom:0;">No claims currently awaiting ownership assessment.</p>
                    </div>
                <?php else: ?>
                    <div class="fib-table-wrap">
                        <table class="fib-table">
                            <thead>
                                <tr>
                                    <th>Target Item</th>
                                    <th>Claimant Profile</th>
                                    <th>Claim Statement</th>
                                    <th>Private Evidence</th>
                                    <th>Claim Date</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pendingClaimsList as $pcl): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($pcl['title']) ?></strong> <span style="color:var(--fib-muted);">(<?= htmlspecialchars($pcl['category']) ?>)</span></td>
                                        <td>
                                            <strong><?= htmlspecialchars($pcl['claimant_name']) ?></strong>
                                            <span style="font-size:11px; color:var(--fib-primary); display:block;">ID: <?= htmlspecialchars($pcl['claimant_id_num'] ?: 'N/A') ?> (<?= ucfirst($pcl['user_type']) ?>)</span>
                                        </td>
                                        <td style="max-width:220px;"><?= htmlspecialchars(substr($pcl['message'], 0, 70)) ?>...</td>
                                        <td>
                                            <span style="display:inline-flex; align-items:center; gap:5px; color:var(--fib-primary); font-weight:600;">
                                                <?= renderIcon('lock', '', 13) ?> <?= !empty($pcl['evidence']) ? 'Provided (' . strlen($pcl['evidence']) . ' chars)' : 'None' ?>
                                            </span>
                                            <?php if (!empty($pcl['attachment'])): ?>
                                                <span style="display:block; font-size:11px; color:var(--fib-info-text); font-weight:600;">+ Proof attachment</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="color:var(--fib-muted);"><?= date('M d, Y', strtotime($pcl['created_at'])) ?></td>
                                        <td>
                                            <a href="claims.php?claim_id=<?= (int)$pcl['id'] ?>" class="fib-btn fib-btn-primary fib-btn-xs">
                                                Verify Proof &rarr;
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- SECTION 5: APPROVED REPORTS -->
            <div id="tab-approved" class="hub-panel" role="tabpanel" aria-labelledby="btn-tab-approved" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h3 class="fib-card-title">Approved Reports (Live on Campus Board)</h3>
                        <p class="fib-card-subtitle">Active listings publicly visible to students and faculty.</p>
                    </div>
                    <a href="items.php?status=approved" class="fib-btn fib-btn-soft fib-btn-xs">View All Approved &rarr;</a>
                </div>

                <div class="fib-table-wrap">
                    <table class="fib-table">
                        <thead>
                            <tr>
                                <th>Item Title</th>
                                <th>Type</th>
                                <th>Category</th>
                                <th>Location</th>
                                <th>Reporter</th>
                                <th>Public Link</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($approvedReportsList)): ?>
                                <tr>
                                    <td colspan="6" style="padding:28px 14px; text-align:center; color:var(--fib-muted);">
                                        No approved reports are currently active on the campus board.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($approvedReportsList as $ar): ?>
                                    <tr>
                                        <td><strong>#<?= (int)$ar['id'] ?> <?= htmlspecialchars($ar['title']) ?></strong></td>
                                        <td>
                                            <span class="fib-badge fib-badge-upper <?= strtolower($ar['type']) === 'lost' ? 'fib-badge-lost' : 'fib-badge-found' ?>">
                                                <?= htmlspecialchars($ar['type']) ?>
                                            </span>
                                        </td>
                                        <td><?= htmlspecialchars($ar['category']) ?></td>
                                        <td><?= htmlspecialchars($ar['location']) ?></td>
                                        <td><?= htmlspecialchars($ar['reporter']) ?></td>
                                        <td>
                                            <a href="<?= BASE_URL ?>item.php?id=<?= (int)$ar['id'] ?>" target="_blank" class="fib-btn fib-btn-outline fib-btn-xs">
                                                View Page <?= renderIcon('arrow-up-right', '', 11) ?>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- SECTION 6: REJECTED REPORTS -->
            <div id="tab-rejected" class="hub-panel" role="tabpanel" aria-labelledby="btn-tab-rejected" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h3 class="fib-card-title">Rejected Submissions</h3>
                        <p class="fib-card-subtitle">Reports declined due to guideline violations, duplicate postings, or incomplete content.</p>
                    </div>
                    <a href="items.php?status=rejected" class="fib-btn fib-btn-soft fib-btn-xs">View All Rejected &rarr;</a>
                </div>

                <?php if (empty($rejectedReportsList)): ?>
                    <div class="fib-empty" style="padding:32px 20px;">
                        <h3>No rejected reports found</h3>
                        <p style="margin-bottom:0;">Declined submissions will be logged here with administrative notes.</p>
                    </div>
                <?php else: ?>
                    <div class="fib-table-wrap">
                        <table class="fib-table">
                            <thead>
                                <tr>
                                    <th>Item Title</th>
                                    <th>Category</th>
                                    <th>Reporter</th>
                                    <th>Recorded Reason</th>
                                    <th>Date Rejected</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rejectedReportsList as $rj): ?>
                                    <tr>
                                        <td><strong>#<?= (int)$rj['id'] ?> <?= htmlspecialchars($rj['title']) ?></strong></td>
                                        <td><?= htmlspecialchars($rj['category']) ?></td>
                                        <td><?= htmlspecialchars($rj['reporter']) ?></td>
                                        <td style="color:var(--fib-danger-text); font-style:italic;"><?= htmlspecialchars($rj['review_notes'] ?: 'No specific reason recorded') ?></td>
                                        <td style="color:var(--fib-muted);"><?= date('M d, Y', strtotime($rj['updated_at'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- SECTION 7: RETURNED ITEMS -->
            <div id="tab-returned" class="hub-panel" role="tabpanel" aria-labelledby="btn-tab-returned" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h3 class="fib-card-title">Returned Items (Successfully Handed Over)</h3>
                        <p class="fib-card-subtitle">Completed recoveries with recorded handover receipts and release timestamps.</p>
                    </div>
                    <a href="items.php?status=returned" class="fib-btn fib-btn-soft fib-btn-xs">View All Returned &rarr;</a>
                </div>

                <div class="fib-table-wrap">
                    <table class="fib-table">
                        <thead>
                            <tr>
                                <th>Item Title</th>
                                <th>Category</th>
                                <th>Verified Claimant</th>
                                <th>Finder / Reporter</th>
                                <th>Release Date</th>
                                <th>Handover Receipt</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($returnedItemsList)): ?>
                                <tr>
                                    <td colspan="6" style="padding:28px 14px; text-align:center; color:var(--fib-muted);">
                                        No returned or completed item releases recorded yet.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($returnedItemsList as $rt): ?>
                                    <tr>
                                        <td><strong>#<?= (int)$rt['id'] ?> <?= htmlspecialchars($rt['title']) ?></strong></td>
                                        <td><?= htmlspecialchars($rt['category']) ?></td>
                                        <td style="color:var(--fib-success-text); font-weight:700;"><?= htmlspecialchars($rt['claimant_name'] ?: 'Verified Owner') ?></td>
                                        <td><?= htmlspecialchars($rt['reporter']) ?></td>
                                        <td style="color:var(--fib-muted);"><?= date('M d, Y', strtotime($rt['updated_at'])) ?></td>
                                        <td>
                                            <?php if (!empty($rt['release_claim_id'])): ?>
                                                <a href="print_receipt.php?claim_id=<?= (int)$rt['release_claim_id'] ?>" target="_blank" class="fib-btn fib-btn-soft fib-btn-xs">
                                                    <?= renderIcon('printer', '', 12) ?> Print Receipt
                                                </a>
                                            <?php else: ?>
                                                <span class="fib-badge fib-badge-neutral">Archived</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </section>

    <section aria-label="System Governance and Monitoring" class="fib-stats-grid-4">
        <a href="users.php" class="fib-card fib-card-pad" style="display:flex; align-items:center; gap:14px;">
            <div style="width:44px; height:44px; border-radius:var(--fib-radius-md); background:var(--fib-info-bg); color:var(--fib-info-text); display:grid; place-items:center; flex-shrink:0;">
                <?= renderIcon('users', '', 20) ?>
            </div>
            <div>
                <strong style="color:var(--fib-ink); font-size:14.5px; display:block;">User Directory &amp; ID Verification</strong>
                <small style="color:var(--fib-muted); font-size:12px;">Approve student and staff institutional IDs</small>
            </div>
        </a>

        <a href="ssg_accounts.php" class="fib-card fib-card-pad" style="display:flex; align-items:center; gap:14px;">
            <div style="width:44px; height:44px; border-radius:var(--fib-radius-md); background:var(--fib-primary-soft); color:var(--fib-primary); display:grid; place-items:center; flex-shrink:0;">
                <?= renderIcon('shield', '', 20) ?>
            </div>
            <div>
                <strong style="color:var(--fib-ink); font-size:14.5px; display:block;">SSG Personnel Management (<?= $ssgUsers ?>)</strong>
                <small style="color:var(--fib-muted); font-size:12px;">Authorize, update, or revoke SSG custodian roles</small>
            </div>
        </a>

        <a href="settings.php" class="fib-card fib-card-pad" style="display:flex; align-items:center; gap:14px;">
            <div style="width:44px; height:44px; border-radius:var(--fib-radius-md); background:var(--fib-success-bg); color:var(--fib-success-text); display:grid; place-items:center; flex-shrink:0;">
                <?= renderIcon('check', '', 20) ?>
            </div>
            <div>
                <strong style="color:var(--fib-ink); font-size:14.5px; display:block;">System Settings</strong>
                <small style="color:var(--fib-muted); font-size:12px;">SSG Office location, hours, &amp; retention rules</small>
            </div>
        </a>

        <a href="audit_logs.php" class="fib-card fib-card-pad" style="display:flex; align-items:center; gap:14px;">
            <div style="width:44px; height:44px; border-radius:var(--fib-radius-md); background:var(--fib-warning-bg); color:var(--fib-warning-text); display:grid; place-items:center; flex-shrink:0;">
                <?= renderIcon('lock', '', 20) ?>
            </div>
            <div>
                <strong style="color:var(--fib-ink); font-size:14.5px; display:block;">Security Audit Logs</strong>
                <small style="color:var(--fib-muted); font-size:12px;">Inspect complete audit history across roles</small>
            </div>
        </a>

        <a href="items.php" class="fib-card fib-card-pad" style="display:flex; align-items:center; gap:14px;">
            <div style="width:44px; height:44px; border-radius:var(--fib-radius-md); background:var(--fib-primary-soft); color:var(--fib-primary); display:grid; place-items:center; flex-shrink:0;">
                <?= renderIcon('reports', '', 20) ?>
            </div>
            <div>
                <strong style="color:var(--fib-ink); font-size:14.5px; display:block;">Monitor Custody Inventory</strong>
                <small style="color:var(--fib-muted); font-size:12px;">Oversight access to found inventory &amp; reports</small>
            </div>
        </a>

        <a href="claims.php" class="fib-card fib-card-pad" style="display:flex; align-items:center; gap:14px;">
            <div style="width:44px; height:44px; border-radius:var(--fib-radius-md); background:var(--fib-info-bg); color:var(--fib-info-text); display:grid; place-items:center; flex-shrink:0;">
                <?= renderIcon('check', '', 20) ?>
            </div>
            <div>
                <strong style="color:var(--fib-ink); font-size:14.5px; display:block;">Monitor Claim Decisions</strong>
                <small style="color:var(--fib-muted); font-size:12px;">Oversight view of claim verifications &amp; releases</small>
            </div>
        </a>

        <a href="unclaimed.php" class="fib-card fib-card-pad" style="display:flex; align-items:center; gap:14px;">
            <div style="width:44px; height:44px; border-radius:var(--fib-radius-md); background:var(--fib-warning-bg); color:var(--fib-warning-text); display:grid; place-items:center; flex-shrink:0;">
                <?= renderIcon('archive', '', 20) ?>
            </div>
            <div>
                <strong style="color:var(--fib-ink); font-size:14.5px; display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                    <span>Unclaimed Retention</span>
                    <?php if ($unclaimedCount > 0): ?>
                        <span class="fib-badge fib-badge-danger fib-badge-upper"><?= $unclaimedCount ?> review</span>
                    <?php endif; ?>
                </strong>
                <small style="color:var(--fib-muted); font-size:12px;"><?= $reviewDays ?>+ days retention review &amp; long-term archive</small>
            </div>
        </a>

        <a href="<?= BASE_URL ?>create_admin.php" class="fib-card fib-card-pad" style="display:flex; align-items:center; gap:14px;">
            <div style="width:44px; height:44px; border-radius:var(--fib-radius-md); background:var(--fib-primary-soft); color:var(--fib-primary); display:grid; place-items:center; flex-shrink:0;">
                <?= renderIcon('shield', '', 20) ?>
            </div>
            <div>
                <strong style="color:var(--fib-ink); font-size:14.5px; display:block;">Admin Role Assignment</strong>
                <small style="color:var(--fib-muted); font-size:12px;">Promote verified staff to system administrator</small>
            </div>
        </a>
    </section>

</div>

<script>
function switchHubTab(tabId) {
    document.querySelectorAll('.hub-panel').forEach(p => { p.style.display = 'none'; });
    document.querySelectorAll('.hub-tab-btn').forEach(b => {
        b.classList.remove('active');
        b.setAttribute('aria-selected', 'false');
    });

    const activePanel = document.getElementById(tabId);
    if (activePanel) {
        activePanel.style.display = 'block';
    }

    const activeBtn = document.getElementById('btn-' + tabId);
    if (activeBtn) {
        activeBtn.classList.add('active');
        activeBtn.setAttribute('aria-selected', 'true');
    }
}
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
