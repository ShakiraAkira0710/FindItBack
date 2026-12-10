<?php
require_once 'config/config.php';
require_once 'config/database.php';
require_once 'includes/auth.php';

requireLogin();

$userId = currentUserId();

// Student summary statistics from database
$statsStmt = $pdo->prepare("
    SELECT
        COUNT(*) as total_reports,
        SUM(status = 'pending') as pending_reports,
        SUM(status = 'needs_information') as info_reports,
        SUM(status = 'approved') as approved_reports
    FROM items
    WHERE user_id = ?
");
$statsStmt->execute([$userId]);
$itemStats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$claimStatsStmt = $pdo->prepare("
    SELECT
        COUNT(*) as total_claims,
        SUM(status = 'pending') as pending_claims,
        SUM(status = 'needs_information') as info_claims,
        SUM(status = 'approved') as approved_claims,
        SUM(status = 'completed') as completed_claims
    FROM claims
    WHERE user_id = ?
");
$claimStatsStmt->execute([$userId]);
$claimStats = $claimStatsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$actionNeededReportsStmt = $pdo->prepare("SELECT id, title, info_request_note, info_requested_at FROM items WHERE user_id = ? AND status = 'needs_information' ORDER BY COALESCE(info_requested_at, updated_at) DESC LIMIT 3");
$actionNeededReportsStmt->execute([$userId]);
$actionNeededReports = $actionNeededReportsStmt->fetchAll(PDO::FETCH_ASSOC);

$actionNeededClaimsStmt = $pdo->prepare("SELECT claims.id, claims.item_id, claims.evidence_request_note, claims.evidence_requested_at, items.title FROM claims JOIN items ON claims.item_id = items.id WHERE claims.user_id = ? AND claims.status = 'needs_information' ORDER BY claims.updated_at DESC LIMIT 3");
$actionNeededClaimsStmt->execute([$userId]);
$actionNeededClaims = $actionNeededClaimsStmt->fetchAll(PDO::FETCH_ASSOC);

// Recent reports by this student
$reportStmt = $pdo->prepare("
    SELECT *
    FROM items
    WHERE user_id = ?
    ORDER BY created_at DESC
    LIMIT 4
");
$reportStmt->execute([$userId]);
$myRecentReports = $reportStmt->fetchAll(PDO::FETCH_ASSOC);

// Recent claims by this student
$claimStmt = $pdo->prepare("
    SELECT claims.*, items.title AS item_title, items.type AS item_type
    FROM claims
    JOIN items ON claims.item_id = items.id
    WHERE claims.user_id = ?
    ORDER BY claims.created_at DESC
    LIMIT 4
");
$claimStmt->execute([$userId]);
$myRecentClaims = $claimStmt->fetchAll(PDO::FETCH_ASSOC);

// Recently approved campus items (public-safe columns only)
$recentCampusItems = $pdo->query("
    SELECT id, title, category, location, item_date, type, status, custody_status, image
    FROM items
    WHERE status = 'approved'
      AND custody_status NOT IN ('disposed', 'released')
      AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))
    ORDER BY created_at DESC
    LIMIT 4
")->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Dashboard - FindItBack';
$footerMode = 'none';
require 'includes/header.php';
?>

<div class="fib-page">

    <header class="fib-page-header">
        <div>
            <span class="fib-eyebrow">Student &amp; Staff Portal</span>
            <h1 class="fib-page-title">Welcome back, <?= htmlspecialchars(currentUserName()) ?></h1>
            <p class="fib-page-subtitle">Track your lost reports, follow active ownership claims, and browse items in SSG custody.</p>
        </div>
        <div class="fib-header-actions">
            <a href="<?= BASE_URL ?>report.php" class="fib-btn fib-btn-primary">
                <?= renderIcon('plus', '', 15) ?> Report Lost Item
            </a>
            <a href="<?= BASE_URL ?>browse_items.php?type=found" class="fib-btn fib-btn-outline">
                <?= renderIcon('search', '', 15) ?> Browse Found Items
            </a>
        </div>
    </header>

    <?php
    $dashEligibility = canUserReportOrClaim($pdo);
    $dashVStatus = $dashEligibility['id_status'] ?? 'verified';
    if (!$dashEligibility['eligible'] && !isAdmin()):
    ?>
        <div class="fib-alert fib-alert-warning" role="alert" style="justify-content:space-between; align-items:center; flex-wrap:wrap;">
            <div style="display:flex; align-items:flex-start; gap:12px; flex:1; min-width:240px;">
                <?= renderIcon('clock', '', 20) ?>
                <div class="fib-alert-body">
                    <strong>Verification Required — Email: <?= $dashEligibility['email_verified'] ? 'Verified' : 'Unverified' ?> · Institutional ID: <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $dashVStatus))) ?></strong>
                    <span><?= htmlspecialchars(implode(' ', $dashEligibility['reasons'])) ?> Item reporting and ownership claims are enabled once both checks are completed.</span>
                </div>
            </div>
            <a href="<?= BASE_URL ?>profile.php" class="fib-btn fib-btn-soft fib-btn-sm">
                Complete Verification &rarr;
            </a>
        </div>
    <?php endif; ?>

    <?php if (!empty($actionNeededReports) || !empty($actionNeededClaims)): ?>
        <div class="fib-alert fib-alert-warning" role="status" style="display:block; margin-bottom:20px;">
            <strong style="display:inline-flex; align-items:center; gap:7px; font-size:14.5px; margin-bottom:8px;">
                <?= renderIcon('alert', '', 17) ?> Action Required &mdash; Additional Information Requested by Administration
            </strong>
            <div style="display:flex; flex-direction:column; gap:8px;">
                <?php foreach ($actionNeededReports as $anr): ?>
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; background:var(--fib-surface); border:1px solid var(--fib-warning-border); border-radius:var(--fib-radius-sm); padding:8px 12px;">
                        <div style="font-size:12.5px; color:var(--fib-ink);">
                            <strong>Lost Report: <?= htmlspecialchars($anr['title']) ?></strong>
                            <?php if (!empty($anr['info_request_note'])): ?>
                                &mdash; <?= htmlspecialchars(mb_substr((string)$anr['info_request_note'], 0, 120)) ?>
                            <?php endif; ?>
                        </div>
                        <a href="<?= BASE_URL ?>report.php?edit_id=<?= (int)$anr['id'] ?>" class="fib-btn fib-btn-warning fib-btn-xs">Edit Submission &rarr;</a>
                    </div>
                <?php endforeach; ?>
                <?php foreach ($actionNeededClaims as $anc): ?>
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; background:var(--fib-surface); border:1px solid var(--fib-warning-border); border-radius:var(--fib-radius-sm); padding:8px 12px;">
                        <div style="font-size:12.5px; color:var(--fib-ink);">
                            <strong>Ownership Claim: <?= htmlspecialchars($anc['title']) ?></strong>
                            <?php if (!empty($anc['evidence_request_note'])): ?>
                                &mdash; <?= htmlspecialchars(mb_substr((string)$anc['evidence_request_note'], 0, 120)) ?>
                            <?php endif; ?>
                        </div>
                        <a href="<?= BASE_URL ?>item.php?id=<?= (int)$anc['item_id'] ?>&amp;edit_claim=1#edit-claim-form" class="fib-btn fib-btn-warning fib-btn-xs">Edit Submission &rarr;</a>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <section class="fib-stats-grid" aria-label="Activity Summary">
        <div class="fib-stat-card">
            <div class="fib-stat-top">
                <span class="fib-stat-label">Total Reports</span>
                <span style="color:var(--fib-primary); display:inline-flex;"><?= renderIcon('reports', '', 18) ?></span>
            </div>
            <div class="fib-stat-value"><?= (int)($itemStats['total_reports'] ?? 0) ?></div>
            <div class="fib-stat-hint">Items you reported</div>
        </div>

        <div class="fib-stat-card accent-warning">
            <div class="fib-stat-top">
                <span class="fib-stat-label">Pending Reports</span>
                <span style="color:var(--fib-warning-text); display:inline-flex;"><?= renderIcon('clock', '', 18) ?></span>
            </div>
            <div class="fib-stat-value" style="color:var(--fib-warning-text);"><?= (int)($itemStats['pending_reports'] ?? 0) ?></div>
            <div class="fib-stat-hint">Awaiting admin review</div>
        </div>

        <div class="fib-stat-card accent-success">
            <div class="fib-stat-top">
                <span class="fib-stat-label">Approved &amp; Live</span>
                <span style="color:var(--fib-success-text); display:inline-flex;"><?= renderIcon('check', '', 18) ?></span>
            </div>
            <div class="fib-stat-value" style="color:var(--fib-success-text);"><?= (int)($itemStats['approved_reports'] ?? 0) ?></div>
            <div class="fib-stat-hint">Visible on campus board</div>
        </div>

        <div class="fib-stat-card accent-info">
            <div class="fib-stat-top">
                <span class="fib-stat-label">My Claims</span>
                <span style="color:var(--fib-info-text); display:inline-flex;"><?= renderIcon('check', '', 18) ?></span>
            </div>
            <div class="fib-stat-value" style="color:var(--fib-info-text);"><?= (int)($claimStats['total_claims'] ?? 0) ?></div>
            <div class="fib-stat-hint"><?= (int)($claimStats['approved_claims'] ?? 0) ?> approved / ready</div>
        </div>
    </section>

    <div class="fib-forms-2col" style="margin-bottom:24px;">

        <section class="fib-card">
            <div class="fib-card-header">
                <div>
                    <h2 class="fib-card-title">My Recent Reports</h2>
                    <p class="fib-card-subtitle">Latest items you reported</p>
                </div>
                <a href="<?= BASE_URL ?>my_reports.php" class="fib-btn fib-btn-outline fib-btn-sm">
                    View All (<?= (int)($itemStats['total_reports'] ?? 0) ?>)
                </a>
            </div>

            <?php if (!empty($myRecentReports)): ?>
                <div class="fib-record-list">
                    <?php foreach ($myRecentReports as $rep): ?>
                        <?php
                        $repHref = ($rep['status'] === 'approved')
                            ? (BASE_URL . 'item.php?id=' . (int)$rep['id'])
                            : (($rep['status'] === 'needs_information') ? (BASE_URL . 'report.php?edit_id=' . (int)$rep['id']) : (BASE_URL . 'my_reports.php'));
                        $repStatusKey = strtolower((string)$rep['status']);
                        $repMeta = match ($repStatusKey) {
                            'approved'          => ['cls' => 'fib-badge-success', 'label' => 'Approved & Live'],
                            'pending'           => ['cls' => 'fib-badge-warning', 'label' => 'Pending Review'],
                            'needs_information' => ['cls' => 'fib-badge-warning', 'label' => 'Needs Info'],
                            'returned'          => ['cls' => 'fib-badge-info',    'label' => 'Returned'],
                            'rejected'          => ['cls' => 'fib-badge-danger',  'label' => 'Rejected'],
                            'hidden'            => ['cls' => 'fib-badge-neutral', 'label' => !empty($rep['withdrawal_reason']) ? 'Withdrawn' : 'Hidden'],
                            default             => ['cls' => 'fib-badge-neutral', 'label' => ucfirst($repStatusKey)],
                        };
                        ?>
                        <a href="<?= $repHref ?>" class="fib-record-row" style="transition:background .15s ease;">
                            <div style="min-width:0; flex:1;">
                                <strong style="font-size:14px; font-weight:700; color:var(--fib-ink); display:block; margin-bottom:2px;"><?= htmlspecialchars($rep['title']) ?></strong>
                                <span style="font-size:12px; color:var(--fib-muted);">
                                    <?= htmlspecialchars(ucfirst($rep['type'])) ?> &middot; <?= htmlspecialchars($rep['location']) ?> &middot; <?= date('M d', strtotime($rep['item_date'])) ?>
                                </span>
                            </div>
                            <span class="fib-badge fib-badge-upper <?= $repMeta['cls'] ?>">
                                <?= htmlspecialchars($repMeta['label']) ?>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="fib-empty" style="padding:36px 20px;">
                    <h3>No submitted reports yet</h3>
                    <p style="margin-bottom:14px;">Submit a lost or found item report when you misplace or recover something on campus.</p>
                    <a href="<?= BASE_URL ?>report.php" class="fib-btn fib-btn-soft fib-btn-sm">Report Lost or Found Item</a>
                </div>
            <?php endif; ?>
        </section>

        <section class="fib-card">
            <div class="fib-card-header">
                <div>
                    <h2 class="fib-card-title">My Recent Claims</h2>
                    <p class="fib-card-subtitle">Ownership claims you submitted</p>
                </div>
                <a href="<?= BASE_URL ?>my_claims.php" class="fib-btn fib-btn-outline fib-btn-sm">
                    View All (<?= (int)($claimStats['total_claims'] ?? 0) ?>)
                </a>
            </div>

            <?php if (!empty($myRecentClaims)): ?>
                <div class="fib-record-list">
                    <?php foreach ($myRecentClaims as $cl): ?>
                        <?php
                        $clStatusKey = strtolower((string)$cl['status']);
                        $clMeta = match ($clStatusKey) {
                            'approved'           => ['cls' => 'fib-badge-success', 'label' => 'Ready for Collection'],
                            'completed'          => ['cls' => 'fib-badge-primary', 'label' => 'Physically Released'],
                            'needs_information'  => ['cls' => 'fib-badge-warning', 'label' => 'Needs Info'],
                            'under_verification' => ['cls' => 'fib-badge-info',    'label' => 'Under Verification'],
                            'pending'            => ['cls' => 'fib-badge-warning', 'label' => 'Pending Review'],
                            'rejected'           => ['cls' => 'fib-badge-danger',  'label' => 'Not Approved'],
                            default              => ['cls' => 'fib-badge-neutral', 'label' => ucwords(str_replace('_', ' ', $clStatusKey))],
                        };
                        ?>
                        <a href="<?= BASE_URL ?>item.php?id=<?= (int)$cl['item_id'] ?>" class="fib-record-row" style="transition:background .15s ease;">
                            <div style="min-width:0; flex:1;">
                                <strong style="font-size:14px; font-weight:700; color:var(--fib-ink); display:block; margin-bottom:2px;"><?= htmlspecialchars($cl['item_title']) ?></strong>
                                <span style="font-size:12px; color:var(--fib-muted);">
                                    Submitted <?= date('M d, Y', strtotime($cl['created_at'])) ?>
                                </span>
                            </div>
                            <span class="fib-badge fib-badge-upper <?= $clMeta['cls'] ?>">
                                <?= htmlspecialchars($clMeta['label']) ?>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="fib-empty" style="padding:36px 20px;">
                    <h3>No claim requests yet</h3>
                    <p style="margin-bottom:14px;">Browse the campus registry to verify and claim belongings that match yours.</p>
                    <a href="<?= BASE_URL ?>browse_items.php" class="fib-btn fib-btn-soft fib-btn-sm">Browse Active Listings</a>
                </div>
            <?php endif; ?>
        </section>

    </div>

    <section class="fib-card">
        <div class="fib-card-header">
            <div>
                <h2 class="fib-card-title">Recently Listed on Campus</h2>
                <p class="fib-card-subtitle">Latest approved lost notices and found items in SSG custody</p>
            </div>
            <a href="<?= BASE_URL ?>browse_items.php" class="fib-btn fib-btn-outline fib-btn-sm">
                Explore All Items <?= renderIcon('arrow-up-right', '', 13) ?>
            </a>
        </div>

        <div class="fib-card-body">
            <?php if (!empty($recentCampusItems)): ?>
                <div class="fib-item-grid">
                    <?php foreach ($recentCampusItems as $cItem): ?>
                        <?php $isLostItem = strtolower((string)$cItem['type']) === 'lost'; ?>
                        <article class="fib-item-card">
                            <a href="<?= BASE_URL ?>item.php?id=<?= (int)$cItem['id'] ?>" class="fib-item-thumb">
                                <?php if (!empty($cItem['image'])): ?>
                                    <img src="<?= BASE_URL . htmlspecialchars($cItem['image']) ?>" alt="<?= htmlspecialchars($cItem['title']) ?>">
                                <?php else: ?>
                                    <div class="fib-item-thumb-empty">
                                        <?= renderIcon('image-placeholder', '', 28) ?>
                                        <span>No Photo</span>
                                    </div>
                                <?php endif; ?>
                            </a>

                            <div class="fib-item-body">
                                <div>
                                    <span class="fib-badge fib-badge-upper <?= $isLostItem ? 'fib-badge-lost' : 'fib-badge-found' ?>">
                                        <?= htmlspecialchars($cItem['type']) ?>
                                    </span>
                                    <h3 class="fib-item-title"><?= htmlspecialchars($cItem['title']) ?></h3>
                                    <div class="fib-item-meta">
                                        <span class="fib-item-meta-row">
                                            <?= renderIcon('location', '', 12) ?> <?= htmlspecialchars($cItem['location']) ?>
                                        </span>
                                    </div>
                                </div>
                                <a href="<?= BASE_URL ?>item.php?id=<?= (int)$cItem['id'] ?>" class="fib-btn fib-btn-soft fib-btn-sm fib-btn-block">
                                    View Details <?= renderIcon('arrow-right', '', 12) ?>
                                </a>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="fib-empty" style="padding:32px 20px;">
                    <h3>No approved listings right now</h3>
                    <p style="margin-bottom:14px;">Active lost notices and found items in SSG custody will appear here once approved.</p>
                    <a href="<?= BASE_URL ?>report.php" class="fib-btn fib-btn-soft fib-btn-sm">Report a Lost Item</a>
                </div>
            <?php endif; ?>
        </div>
    </section>

</div>

<?php require 'includes/footer.php'; ?>
