<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';

requireCustodian();

$sysSettings = getSystemSettings($pdo);
$reviewDays = max(1, (int)($sysSettings['unclaimed_review_days'] ?? 60));
$officeName = $sysSettings['custody_office_name'] ?? 'Supreme Student Government (SSG) Office';

// SSG Custody & Claim Metrics
$inCustodyCount = (int) $pdo->query("
    SELECT COUNT(*) FROM items
    WHERE LOWER(TRIM(type)) = 'found'
      AND status IN ('pending', 'hidden')
      AND custody_status NOT IN ('disposed', 'released')
      AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))
")->fetchColumn();

$publishedFoundCount = (int) $pdo->query("
    SELECT COUNT(*) FROM items
    WHERE LOWER(TRIM(type)) = 'found'
      AND status = 'approved'
      AND custody_status NOT IN ('disposed', 'released')
      AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))
")->fetchColumn();

$pendingClaimsCount = (int) $pdo->query("SELECT COUNT(*) FROM claims WHERE status IN ('pending', 'needs_information')")->fetchColumn();
$underVerifClaimsCount = (int) $pdo->query("SELECT COUNT(*) FROM claims WHERE status = 'under_verification'")->fetchColumn();
$readyCollectionCount = (int) $pdo->query("SELECT COUNT(*) FROM claims WHERE status = 'approved'")->fetchColumn();
$completedReleasesCount = (int) $pdo->query("SELECT COUNT(*) FROM claims WHERE status = 'completed'")->fetchColumn();
$pendingLostCount = (int) $pdo->query("SELECT COUNT(*) FROM items WHERE LOWER(TRIM(type)) = 'lost' AND status IN ('pending', 'needs_information')")->fetchColumn();

$unclaimedStmt = $pdo->prepare("
    SELECT COUNT(*) FROM items
    WHERE status = 'approved'
      AND LOWER(TRIM(type)) = 'found'
      AND DATEDIFF(NOW(), COALESCE(received_at, created_at)) >= ?
      AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))
");
$unclaimedStmt->execute([$reviewDays]);
$unclaimedCount = (int) $unclaimedStmt->fetchColumn();

// Queue lists for tabbed hub
$claimsQueueList = $pdo->query("
    SELECT claims.id, claims.item_id, claims.status, claims.message, claims.evidence, claims.attachment, claims.secondary_attachment, claims.created_at,
           items.title, items.category,
           users.name AS claimant_name, users.student_id AS claimant_sid, users.user_type AS claimant_type, users.verification_status AS claimant_vstatus
    FROM claims
    JOIN items ON claims.item_id = items.id
    JOIN users ON claims.user_id = users.id
    WHERE claims.status IN ('pending', 'needs_information', 'under_verification')
    ORDER BY claims.created_at DESC
    LIMIT 8
")->fetchAll(PDO::FETCH_ASSOC);

$readyCollectionList = $pdo->query("
    SELECT claims.id, claims.item_id, claims.reviewed_at, claims.review_notes,
           items.title, items.category, items.storage_location,
           users.name AS claimant_name, users.student_id AS claimant_sid, users.user_type AS claimant_type
    FROM claims
    JOIN items ON claims.item_id = items.id
    JOIN users ON claims.user_id = users.id
    WHERE claims.status = 'approved'
    ORDER BY claims.reviewed_at DESC, claims.created_at DESC
    LIMIT 8
")->fetchAll(PDO::FETCH_ASSOC);

$inventoryList = $pdo->query("
    SELECT items.id, items.title, items.category, items.location, items.storage_location, items.status, items.custody_status,
           items.received_at, items.finder_name, items.image, rec.name AS received_by_name
    FROM items
    LEFT JOIN users rec ON items.received_by = rec.id
    WHERE LOWER(TRIM(items.type)) = 'found'
      AND items.status IN ('pending', 'hidden')
      AND items.custody_status NOT IN ('disposed', 'released')
      AND (items.disposition_status IS NULL OR items.disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))
    ORDER BY items.created_at DESC
    LIMIT 8
")->fetchAll(PDO::FETCH_ASSOC);

$lostNoticesList = $pdo->query("
    SELECT items.id, items.title, items.category, items.location, items.status, items.item_date, items.created_at,
           users.name AS reporter_name, users.student_id AS reporter_sid
    FROM items
    JOIN users ON items.user_id = users.id
    WHERE LOWER(TRIM(items.type)) = 'lost'
      AND items.status IN ('pending', 'needs_information', 'approved')
    ORDER BY items.created_at DESC
    LIMIT 8
")->fetchAll(PDO::FETCH_ASSOC);

$recentReleasesList = $pdo->query("
    SELECT claims.id, claims.item_id, claims.released_to, claims.released_to_id_number, claims.released_at, claims.release_notes,
           items.title, items.category,
           rel.name AS releaser_name
    FROM claims
    JOIN items ON claims.item_id = items.id
    LEFT JOIN users rel ON claims.released_by = rel.id
    WHERE claims.status = 'completed'
    ORDER BY claims.released_at DESC, claims.id DESC
    LIMIT 8
")->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'SSG Dashboard - FindItBack';
$footerMode = 'none';
require __DIR__ . '/../includes/header.php';
?>

<div class="fib-page fib-page-wide">

    <header class="fib-page-header">
        <div>
            <span class="fib-eyebrow"><?= htmlspecialchars($officeName, ENT_QUOTES, 'UTF-8') ?></span>
            <h1 class="fib-page-title">SSG Custody Dashboard</h1>
            <p class="fib-page-subtitle">Log surrendered belongings, manage inventory, verify ownership claims, and record physical releases.</p>
        </div>
        <div class="fib-header-actions">
            <a href="<?= BASE_URL ?>admin/receive_item.php" class="fib-btn fib-btn-primary">
                <?= renderIcon('plus', '', 15) ?> Receive Found Item
            </a>
            <a href="<?= BASE_URL ?>admin/claims.php?status=queue" class="fib-btn fib-btn-secondary">
                Verify Claims (<?= $pendingClaimsCount + $underVerifClaimsCount ?>)
            </a>
            <a href="<?= BASE_URL ?>admin/claims.php?status=approved" class="fib-btn fib-btn-outline">
                Ready for Collection (<?= $readyCollectionCount ?>)
            </a>
            <a href="<?= BASE_URL ?>admin/reports.php" class="fib-btn fib-btn-soft">
                <?= renderIcon('printer', '', 15) ?> Printable Reports
            </a>
        </div>
    </header>

    <section class="fib-stats-grid-3" aria-label="SSG Operational Counters">
        <button type="button" onclick="switchSsgTab('tab-inventory')" class="fib-stat-card accent-warning" style="text-align:left; cursor:pointer;">
            <span class="fib-stat-label">Internal Custody (Unpublished)</span>
            <span class="fib-stat-value" style="color:var(--fib-warning-text);"><?= $inCustodyCount ?></span>
            <span class="fib-stat-hint">Logged at SSG awaiting publication</span>
        </button>

        <a href="<?= BASE_URL ?>admin/items.php?type=found&amp;status=approved" class="fib-stat-card accent-success">
            <span class="fib-stat-label">Published Found Listings</span>
            <span class="fib-stat-value" style="color:var(--fib-success-text);"><?= $publishedFoundCount ?></span>
            <span class="fib-stat-hint">Visible on campus board</span>
        </a>

        <button type="button" onclick="switchSsgTab('tab-claims')" class="fib-stat-card" style="text-align:left; cursor:pointer;">
            <span class="fib-stat-label">Claim Verification Queue</span>
            <span class="fib-stat-value" style="color:var(--fib-primary);"><?= $pendingClaimsCount + $underVerifClaimsCount ?></span>
            <span class="fib-stat-hint"><?= $pendingClaimsCount ?> pending &middot; <?= $underVerifClaimsCount ?> verifying</span>
        </button>

        <button type="button" onclick="switchSsgTab('tab-collection')" class="fib-stat-card accent-info" style="text-align:left; cursor:pointer;">
            <span class="fib-stat-label">Approved for Collection</span>
            <span class="fib-stat-value" style="color:var(--fib-info-text);"><?= $readyCollectionCount ?></span>
            <span class="fib-stat-hint">Awaiting physical pickup at SSG</span>
        </button>

        <button type="button" onclick="switchSsgTab('tab-releases')" class="fib-stat-card accent-success" style="text-align:left; cursor:pointer;">
            <span class="fib-stat-label">Completed Releases</span>
            <span class="fib-stat-value" style="color:var(--fib-success-text);"><?= $completedReleasesCount ?></span>
            <span class="fib-stat-hint">Verified handovers with receipt</span>
        </button>

        <a href="<?= BASE_URL ?>admin/unclaimed.php" class="fib-stat-card <?= $unclaimedCount > 0 ? 'accent-danger' : 'accent-neutral' ?>">
            <span class="fib-stat-label"><?= $reviewDays ?>+ Days Unclaimed</span>
            <span class="fib-stat-value" style="color:<?= $unclaimedCount > 0 ? 'var(--fib-danger-text)' : 'var(--fib-ink)' ?>;"><?= $unclaimedCount ?></span>
            <span class="fib-stat-hint">Custody retention review</span>
        </a>
    </section>

    <section class="fib-card" style="margin-bottom:24px;">
        <div class="fib-tab-bar" role="tablist" aria-label="SSG Custody Workflows">
            <button type="button" role="tab" aria-selected="true" aria-controls="tab-claims" id="btn-tab-claims" class="hub-tab-btn active" onclick="switchSsgTab('tab-claims')">
                Claim Verification (<?= $pendingClaimsCount + $underVerifClaimsCount ?>)
            </button>
            <button type="button" role="tab" aria-selected="false" aria-controls="tab-collection" id="btn-tab-collection" class="hub-tab-btn" onclick="switchSsgTab('tab-collection')">
                Ready for Collection (<?= $readyCollectionCount ?>)
            </button>
            <button type="button" role="tab" aria-selected="false" aria-controls="tab-inventory" id="btn-tab-inventory" class="hub-tab-btn" onclick="switchSsgTab('tab-inventory')">
                Unpublished Inventory (<?= $inCustodyCount ?>)
            </button>
            <button type="button" role="tab" aria-selected="false" aria-controls="tab-lost" id="btn-tab-lost" class="hub-tab-btn" onclick="switchSsgTab('tab-lost')">
                Student Lost Notices (<?= $pendingLostCount ?> pending)
            </button>
            <button type="button" role="tab" aria-selected="false" aria-controls="tab-releases" id="btn-tab-releases" class="hub-tab-btn" onclick="switchSsgTab('tab-releases')">
                Release Records (<?= $completedReleasesCount ?>)
            </button>
        </div>

        <div class="fib-card-body">

            <!-- TAB 1: CLAIM VERIFICATION QUEUE -->
            <div id="tab-claims" class="hub-panel" role="tabpanel" aria-labelledby="btn-tab-claims" style="display:block;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h2 class="fib-card-title">Claim Verification Queue</h2>
                        <p class="fib-card-subtitle">Compare student evidence against physical items and private clues held at the SSG Office.</p>
                    </div>
                    <a href="<?= BASE_URL ?>admin/claims.php?status=queue" class="fib-btn fib-btn-soft fib-btn-xs">Open Full Verification Console &rarr;</a>
                </div>

                <?php if (empty($claimsQueueList)): ?>
                    <div class="fib-empty" style="padding:32px 20px;">
                        <div class="fib-empty-icon"><?= renderIcon('check', '', 22) ?></div>
                        <h3>No claims awaiting review</h3>
                        <p style="margin-bottom:0;">Pending and under-verification claims will appear here when submitted.</p>
                    </div>
                <?php else: ?>
                    <div class="fib-table-wrap">
                        <table class="fib-table">
                            <thead>
                                <tr>
                                    <th>Found Item</th>
                                    <th>Claimant</th>
                                    <th>Status</th>
                                    <th>Evidence Summary</th>
                                    <th>Filed</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($claimsQueueList as $cq): ?>
                                    <tr>
                                        <td><strong>#<?= (int)$cq['item_id'] ?> <?= htmlspecialchars($cq['title']) ?></strong> <span style="color:var(--fib-muted); font-size:12px;">(<?= htmlspecialchars($cq['category']) ?>)</span></td>
                                        <td>
                                            <strong><?= htmlspecialchars($cq['claimant_name']) ?></strong>
                                            <span style="display:block; font-size:11px; color:var(--fib-muted);"><?= htmlspecialchars($cq['claimant_sid'] ?: 'N/A') ?> &middot; <?= ucfirst($cq['claimant_type']) ?></span>
                                        </td>
                                        <td>
                                            <span class="fib-badge <?= $cq['status'] === 'under_verification' ? 'fib-badge-info' : 'fib-badge-warning' ?> fib-badge-upper">
                                                <?= htmlspecialchars(str_replace('_', ' ', $cq['status'])) ?>
                                            </span>
                                        </td>
                                        <td style="max-width:260px;"><?= htmlspecialchars(mb_substr((string)$cq['message'], 0, 75)) ?><?= mb_strlen((string)$cq['message']) > 75 ? '...' : '' ?></td>
                                        <td style="color:var(--fib-muted);"><?= date('M d, Y', strtotime($cq['created_at'])) ?></td>
                                        <td>
                                            <a href="<?= BASE_URL ?>admin/claims.php?claim_id=<?= (int)$cq['id'] ?>" class="fib-btn fib-btn-primary fib-btn-xs">Verify Proof &rarr;</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 2: APPROVED FOR COLLECTION -->
            <div id="tab-collection" class="hub-panel" role="tabpanel" aria-labelledby="btn-tab-collection" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h2 class="fib-card-title">Approved for Physical Collection</h2>
                        <p class="fib-card-subtitle">Verified claimants scheduled to visit the SSG Office for physical identification and handover.</p>
                    </div>
                    <a href="<?= BASE_URL ?>admin/claims.php?status=approved" class="fib-btn fib-btn-soft fib-btn-xs">Open Collection Desk &rarr;</a>
                </div>

                <?php if (empty($readyCollectionList)): ?>
                    <div class="fib-empty" style="padding:32px 20px;">
                        <h3>No items currently waiting for pickup</h3>
                        <p style="margin-bottom:0;">Approved claims awaiting physical handover will appear here.</p>
                    </div>
                <?php else: ?>
                    <div class="fib-table-wrap">
                        <table class="fib-table">
                            <thead>
                                <tr>
                                    <th>Item</th>
                                    <th>Authorized Claimant</th>
                                    <th>SSG Storage Location</th>
                                    <th>Approved On</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($readyCollectionList as $rc): ?>
                                    <tr>
                                        <td><strong>#<?= (int)$rc['item_id'] ?> <?= htmlspecialchars($rc['title']) ?></strong></td>
                                        <td>
                                            <strong><?= htmlspecialchars($rc['claimant_name']) ?></strong>
                                            <span style="display:block; font-size:11px; color:var(--fib-primary);">ID: <?= htmlspecialchars($rc['claimant_sid'] ?: 'N/A') ?></span>
                                        </td>
                                        <td><?= htmlspecialchars($rc['storage_location'] ?: 'SSG Office Custody') ?></td>
                                        <td style="color:var(--fib-muted);"><?= !empty($rc['reviewed_at']) ? date('M d, Y g:i A', strtotime($rc['reviewed_at'])) : 'N/A' ?></td>
                                        <td>
                                            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                                                <a href="<?= BASE_URL ?>admin/claims.php?status=approved&amp;claim_id=<?= (int)$rc['id'] ?>" class="fib-btn fib-btn-success fib-btn-xs">Record Release</a>
                                                <a href="<?= BASE_URL ?>admin/print_receipt.php?claim_id=<?= (int)$rc['id'] ?>" target="_blank" class="fib-btn fib-btn-soft fib-btn-xs"><?= renderIcon('printer', '', 12) ?> Collection Slip</a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 3: INTERNAL CUSTODY INVENTORY -->
            <div id="tab-inventory" class="hub-panel" role="tabpanel" aria-labelledby="btn-tab-inventory" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h2 class="fib-card-title">Internal Found-Item Inventory (Not Yet Published)</h2>
                        <p class="fib-card-subtitle">Physically received items safeguarded at the SSG Office awaiting public listing publication.</p>
                    </div>
                    <div style="display:flex; gap:8px; flex-wrap:wrap;">
                        <a href="<?= BASE_URL ?>admin/receive_item.php" class="fib-btn fib-btn-primary fib-btn-xs">+ Receive Item</a>
                        <a href="<?= BASE_URL ?>admin/items.php?custody_status=in_custody&amp;type=found" class="fib-btn fib-btn-soft fib-btn-xs">View Full Inventory &rarr;</a>
                    </div>
                </div>

                <?php if (empty($inventoryList)): ?>
                    <div class="fib-empty" style="padding:32px 20px;">
                        <h3>No unpublished inventory items</h3>
                        <p style="margin-bottom:0;">All physically surrendered found items are currently published or closed.</p>
                    </div>
                <?php else: ?>
                    <div class="fib-table-wrap">
                        <table class="fib-table">
                            <thead>
                                <tr>
                                    <th>Item</th>
                                    <th>Storage Reference</th>
                                    <th>Surrendered By</th>
                                    <th>Received</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($inventoryList as $inv): ?>
                                    <tr>
                                        <td><strong>#<?= (int)$inv['id'] ?> <?= htmlspecialchars($inv['title']) ?></strong> <span style="font-size:12px; color:var(--fib-muted);">(<?= htmlspecialchars($inv['category']) ?>)</span></td>
                                        <td><?= htmlspecialchars($inv['storage_location'] ?: 'SSG Office') ?></td>
                                        <td><?= htmlspecialchars($inv['finder_name'] ?: 'Logged Record') ?></td>
                                        <td style="color:var(--fib-muted);"><?= !empty($inv['received_at']) ? date('M d, Y', strtotime($inv['received_at'])) : 'N/A' ?></td>
                                        <td>
                                            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                                                <a href="<?= BASE_URL ?>admin/items.php?search=<?= (int)$inv['id'] ?>" class="fib-btn fib-btn-primary fib-btn-xs">Publish</a>
                                                <?php if (strtolower((string)$inv['type']) === 'found' && $inv['status'] !== 'returned' && strtolower((string)($inv['custody_status'] ?? '')) !== 'released' && !in_array((string)($inv['disposition_status'] ?? ''), ['archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'], true)): ?>
                                                    <a href="<?= BASE_URL ?>admin/receive_item.php?edit_id=<?= (int)$inv['id'] ?>" class="fib-btn fib-btn-outline fib-btn-xs">Edit</a>
                                                <?php endif; ?>
                                                <a href="<?= BASE_URL ?>admin/print_intake.php?item_id=<?= (int)$inv['id'] ?>" target="_blank" class="fib-btn fib-btn-soft fib-btn-xs"><?= renderIcon('printer', '', 12) ?> Intake</a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 4: STUDENT LOST NOTICES -->
            <div id="tab-lost" class="hub-panel" role="tabpanel" aria-labelledby="btn-tab-lost" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h2 class="fib-card-title">Recent Student/Staff Lost Notices</h2>
                        <p class="fib-card-subtitle">Compare incoming surrendered belongings against student lost-item reports.</p>
                    </div>
                    <a href="<?= BASE_URL ?>admin/items.php?type=lost" class="fib-btn fib-btn-soft fib-btn-xs">Review All Lost Notices &rarr;</a>
                </div>

                <?php if (empty($lostNoticesList)): ?>
                    <div class="fib-empty" style="padding:32px 20px;">
                        <h3>No active lost notices</h3>
                        <p style="margin-bottom:0;">Student lost reports will display here for screening and custody matching.</p>
                    </div>
                <?php else: ?>
                    <div class="fib-table-wrap">
                        <table class="fib-table">
                            <thead>
                                <tr>
                                    <th>Lost Item</th>
                                    <th>Location Last Seen</th>
                                    <th>Reported By</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($lostNoticesList as $ln): ?>
                                    <tr>
                                        <td><strong>#<?= (int)$ln['id'] ?> <?= htmlspecialchars($ln['title']) ?></strong></td>
                                        <td><?= htmlspecialchars($ln['location']) ?></td>
                                        <td><?= htmlspecialchars($ln['reporter_name']) ?> <span style="font-size:11px; color:var(--fib-muted);">(<?= htmlspecialchars($ln['reporter_sid'] ?: 'N/A') ?>)</span></td>
                                        <td><span class="fib-badge <?= $ln['status'] === 'approved' ? 'fib-badge-success' : 'fib-badge-warning' ?> fib-badge-upper"><?= $ln['status'] === 'approved' ? 'Published Notice' : 'Pending Review' ?></span></td>
                                        <td><a href="<?= BASE_URL ?>admin/items.php?type=lost&amp;search=<?= (int)$ln['id'] ?>" class="fib-btn fib-btn-outline fib-btn-xs">Review</a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 5: RELEASE RECORDS -->
            <div id="tab-releases" class="hub-panel" role="tabpanel" aria-labelledby="btn-tab-releases" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h2 class="fib-card-title">Completed Physical Release Records</h2>
                        <p class="fib-card-subtitle">Audit-verified handovers completed at the SSG Office.</p>
                    </div>
                    <a href="<?= BASE_URL ?>admin/claims.php?status=completed" class="fib-btn fib-btn-soft fib-btn-xs">All Release Records &rarr;</a>
                </div>

                <?php if (empty($recentReleasesList)): ?>
                    <div class="fib-empty" style="padding:32px 20px;">
                        <h3>No completed releases logged yet</h3>
                        <p style="margin-bottom:0;">Physical release receipts appear here once SSG personnel confirm handover.</p>
                    </div>
                <?php else: ?>
                    <div class="fib-table-wrap">
                        <table class="fib-table">
                            <thead>
                                <tr>
                                    <th>Item</th>
                                    <th>Released To</th>
                                    <th>Released By</th>
                                    <th>Release Date</th>
                                    <th>Receipt</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentReleasesList as $rr): ?>
                                    <tr>
                                        <td><strong>#<?= (int)$rr['item_id'] ?> <?= htmlspecialchars($rr['title']) ?></strong></td>
                                        <td>
                                            <strong><?= htmlspecialchars($rr['released_to'] ?: 'Verified Claimant') ?></strong>
                                            <?php if (!empty($rr['released_to_id_number'])): ?>
                                                <span style="display:block; font-size:11px; color:var(--fib-muted);">ID: <?= htmlspecialchars($rr['released_to_id_number']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($rr['releaser_name'] ?: 'SSG Personnel') ?></td>
                                        <td style="color:var(--fib-muted);"><?= !empty($rr['released_at']) ? date('M d, Y g:i A', strtotime($rr['released_at'])) : 'N/A' ?></td>
                                        <td>
                                            <a href="<?= BASE_URL ?>admin/print_receipt.php?claim_id=<?= (int)$rr['id'] ?>&amp;doc=release" target="_blank" class="fib-btn fib-btn-soft fib-btn-xs">
                                                <?= renderIcon('printer', '', 12) ?> Release Slip
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

        </div>
    </section>

    <section aria-label="SSG Portal Shortcuts" class="fib-stats-grid-4">
        <a href="<?= BASE_URL ?>admin/receive_item.php" class="fib-card fib-card-pad" style="display:flex; align-items:center; gap:14px;">
            <div style="width:44px; height:44px; border-radius:var(--fib-radius-md); background:var(--fib-primary-soft); color:var(--fib-primary); display:grid; place-items:center; flex-shrink:0;">
                <?= renderIcon('plus', '', 20) ?>
            </div>
            <div>
                <strong style="color:var(--fib-ink); font-size:14.5px; display:block;">Receive Found Item</strong>
                <small style="color:var(--fib-muted); font-size:12px;">Record physical surrender &amp; generate intake slip</small>
            </div>
        </a>

        <a href="<?= BASE_URL ?>admin/items.php?custody_status=in_custody&amp;type=found" class="fib-card fib-card-pad" style="display:flex; align-items:center; gap:14px;">
            <div style="width:44px; height:44px; border-radius:var(--fib-radius-md); background:var(--fib-warning-bg); color:var(--fib-warning-text); display:grid; place-items:center; flex-shrink:0;">
                <?= renderIcon('archive', '', 20) ?>
            </div>
            <div>
                <strong style="color:var(--fib-ink); font-size:14.5px; display:block;">Inventory &amp; Publishing</strong>
                <small style="color:var(--fib-muted); font-size:12px;">Manage SSG custody items &amp; publish listings</small>
            </div>
        </a>

        <a href="<?= BASE_URL ?>admin/claims.php?status=queue" class="fib-card fib-card-pad" style="display:flex; align-items:center; gap:14px;">
            <div style="width:44px; height:44px; border-radius:var(--fib-radius-md); background:var(--fib-info-bg); color:var(--fib-info-text); display:grid; place-items:center; flex-shrink:0;">
                <?= renderIcon('search', '', 20) ?>
            </div>
            <div>
                <strong style="color:var(--fib-ink); font-size:14.5px; display:block;">Claim Verification</strong>
                <small style="color:var(--fib-muted); font-size:12px;">Inspect confidential proof &amp; approve collection</small>
            </div>
        </a>

        <a href="<?= BASE_URL ?>admin/claims.php?status=completed" class="fib-card fib-card-pad" style="display:flex; align-items:center; gap:14px;">
            <div style="width:44px; height:44px; border-radius:var(--fib-radius-md); background:var(--fib-success-bg); color:var(--fib-success-text); display:grid; place-items:center; flex-shrink:0;">
                <?= renderIcon('printer', '', 20) ?>
            </div>
            <div>
                <strong style="color:var(--fib-ink); font-size:14.5px; display:block;">Release Records &amp; Receipts</strong>
                <small style="color:var(--fib-muted); font-size:12px;">Confirm handovers &amp; reprint official slips</small>
            </div>
        </a>
    </section>

</div>

<script>
function switchSsgTab(tabId) {
    document.querySelectorAll('.hub-panel').forEach(p => { p.style.display = 'none'; });
    document.querySelectorAll('.hub-tab-btn').forEach(b => {
        b.classList.remove('active');
        b.setAttribute('aria-selected', 'false');
    });
    const activePanel = document.getElementById(tabId);
    if (activePanel) activePanel.style.display = 'block';
    const activeBtn = document.getElementById('btn-' + tabId);
    if (activeBtn) {
        activeBtn.classList.add('active');
        activeBtn.setAttribute('aria-selected', 'true');
    }
}
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
