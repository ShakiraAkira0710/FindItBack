<?php
require_once 'config/config.php';
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/submissions.php';

requireLogin();

$userId = currentUserId();

$allowedClaimFilters = ['pending', 'needs_information', 'under_verification', 'approved', 'completed', 'rejected'];
$filterStatus = strtolower(trim((string)($_GET['status'] ?? '')));
if (!in_array($filterStatus, $allowedClaimFilters, true)) {
    $filterStatus = '';
}

$countStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total,
        COALESCE(SUM(status = 'pending'), 0) AS pending,
        COALESCE(SUM(status = 'needs_information'), 0) AS needs_information,
        COALESCE(SUM(status = 'under_verification'), 0) AS under_verification,
        COALESCE(SUM(status = 'approved'), 0) AS approved,
        COALESCE(SUM(status = 'completed'), 0) AS completed,
        COALESCE(SUM(status = 'rejected'), 0) AS rejected
     FROM claims
     WHERE user_id = ?"
);
$countStmt->execute([$userId]);
$claimCounts = $countStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$totalClaimsAll = (int)($claimCounts['total'] ?? 0);

$whereSql = ' WHERE claims.user_id = ?';
$params = [$userId];
if ($filterStatus !== '') {
    $whereSql .= ' AND claims.status = ?';
    $params[] = $filterStatus;
}

$matchCountStmt = $pdo->prepare("SELECT COUNT(*) FROM claims JOIN items ON claims.item_id = items.id{$whereSql}");
$matchCountStmt->execute($params);
$totalMatching = (int)$matchCountStmt->fetchColumn();

$perPage = 10;
$totalPages = max(1, (int)ceil($totalMatching / $perPage));
$page = max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1);
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$stmt = $pdo->prepare(
    "SELECT claims.*, items.title, items.type, items.image, items.location, items.status AS item_status,
            items.custody_status AS item_custody_status, items.disposition_status AS item_disposition_status
     FROM claims
     JOIN items ON claims.item_id = items.id{$whereSql}
     ORDER BY claims.created_at DESC, claims.id DESC
     LIMIT {$perPage} OFFSET {$offset}"
);
$stmt->execute($params);
$claims = $stmt->fetchAll(PDO::FETCH_ASSOC);
$claimInfoRequests = fetchEntityInfoRequests($pdo, 'claim', array_map(static fn($c) => (int)$c['id'], $claims));

$sysSettings = getSystemSettings($pdo);
$custodyOfficeName = $sysSettings['custody_office_name'] ?? 'Supreme Student Government (SSG) Office';
$custodyOfficeLocation = $sysSettings['custody_office_location'] ?? 'SSG Office, CTU Daanbantayan Campus';
$custodyOfficeHours = $sysSettings['custody_office_hours'] ?? 'Monday to Friday, 8:00 AM - 5:00 PM';

$pageTitle = 'My Submitted Claims - FindItBack';
$footerMode = 'compact';
require 'includes/header.php';
?>

<div class="fib-page claims-page">

    <div class="fib-page-header">
        <div>
            <span class="fib-eyebrow">Ownership Tracker</span>
            <h1 class="fib-page-title">My Claims</h1>
            <p class="fib-page-subtitle">Monitor verification decisions, administrator feedback, and campus retrieval readiness for items you claimed.</p>
        </div>
        <div class="fib-header-actions">
            <a href="<?= BASE_URL ?>browse_items.php" class="fib-btn fib-btn-primary">
                <?= renderIcon('search', '', 14) ?> Browse Campus Registry
            </a>
        </div>
    </div>

    <div class="fib-stats-grid" style="margin-bottom:20px;">
        <a href="my_claims.php" class="fib-stat-card">
            <div class="fib-stat-top"><span class="fib-stat-label">Total Claims</span></div>
            <h3 class="fib-stat-value"><?= $totalClaimsAll ?></h3>
        </a>

        <a href="my_claims.php?status=pending" class="fib-stat-card accent-warning">
            <div class="fib-stat-top"><span class="fib-stat-label">Pending Review</span></div>
            <h3 class="fib-stat-value"><?= (int)($claimCounts['pending'] ?? 0) ?></h3>
        </a>

        <a href="my_claims.php?status=needs_information" class="fib-stat-card accent-warning">
            <div class="fib-stat-top"><span class="fib-stat-label">Needs Information</span></div>
            <h3 class="fib-stat-value"><?= (int)($claimCounts['needs_information'] ?? 0) ?></h3>
        </a>

        <a href="my_claims.php?status=under_verification" class="fib-stat-card accent-info">
            <div class="fib-stat-top"><span class="fib-stat-label">Under Verification</span></div>
            <h3 class="fib-stat-value"><?= (int)($claimCounts['under_verification'] ?? 0) ?></h3>
        </a>

        <a href="my_claims.php?status=approved" class="fib-stat-card accent-success">
            <div class="fib-stat-top"><span class="fib-stat-label">Ready for Collection</span></div>
            <h3 class="fib-stat-value"><?= (int)($claimCounts['approved'] ?? 0) ?></h3>
        </a>

        <a href="my_claims.php?status=completed" class="fib-stat-card accent-info">
            <div class="fib-stat-top"><span class="fib-stat-label">Physically Released</span></div>
            <h3 class="fib-stat-value"><?= (int)($claimCounts['completed'] ?? 0) ?></h3>
        </a>
    </div>

    <div class="fib-card fib-card-pad" style="margin-bottom:20px; display:flex; align-items:center; gap:14px;">
        <div style="width:42px; height:42px; border-radius:var(--fib-radius-md); background:var(--fib-success-bg); border:1px solid var(--fib-success-border); color:var(--fib-success-text); display:grid; place-items:center; flex-shrink:0;">
            <?= renderIcon('check', '', 20) ?>
        </div>
        <div>
            <strong style="color:var(--fib-ink); font-size:15px; display:block;">Physical Handover Verification Policy</strong>
            <span style="color:var(--fib-muted); font-size:13px;">An approved claim reserves the item for pickup, but completion occurs only after you present a valid CTU ID at the <?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?> and handover is logged.</span>
        </div>
    </div>

    <div class="fib-card">
        <div class="fib-card-header">
            <div>
                <h2 class="fib-card-title"><?= $filterStatus !== '' ? htmlspecialchars(ucwords(str_replace('_', ' ', $filterStatus)), ENT_QUOTES, 'UTF-8') . ' Claims' : 'Claim History & Status' ?></h2>
                <p class="fib-card-subtitle">Showing <?= count($claims) ?> of <?= $totalMatching ?> matching claim(s)</p>
            </div>
            <?php if ($filterStatus !== ''): ?>
                <a href="my_claims.php" class="fib-btn fib-btn-outline fib-btn-xs">
                    <?= renderIcon('clear', '', 12) ?> Clear Status Filter
                </a>
            <?php endif; ?>
        </div>

        <?php if (empty($claims)): ?>
            <div class="fib-empty">
                <div class="fib-empty-icon"><?= renderIcon('check', '', 24) ?></div>
                <h3><?= $filterStatus !== '' ? 'No claims match this status filter' : 'No claims submitted yet' ?></h3>
                <p><?= $filterStatus !== '' ? 'Try viewing all submitted claims or browse the campus registry for active found items.' : 'If you recognize a lost or found item listed in the campus registry, open its listing to submit an ownership claim.' ?></p>
                <div style="display:flex; justify-content:center; gap:10px; flex-wrap:wrap;">
                    <?php if ($filterStatus !== ''): ?>
                        <a href="my_claims.php" class="fib-btn fib-btn-outline fib-btn-sm">View All Claims</a>
                    <?php endif; ?>
                    <a href="<?= BASE_URL ?>browse_items.php" class="fib-btn fib-btn-primary fib-btn-sm">
                        Browse Lost &amp; Found Registry <?= renderIcon('arrow-right', '', 13) ?>
                    </a>
                </div>
            </div>
        <?php else: ?>
            <div class="fib-record-list">
                <?php foreach ($claims as $claim): ?>
                    <?php
                    $status = strtolower($claim['status']);
                    $isRevoked = ($status === 'rejected' && strpos((string)($claim['review_notes'] ?? ''), '[Approval Revoked') !== false);
                    $statusMap = [
                        'pending'            => ['class' => 'fib-badge-warning', 'alert' => 'fib-alert-warning', 'label' => 'Pending SSG Review', 'desc' => 'Waiting for authorized SSG custody personnel to begin reviewing your claim.'],
                        'needs_information'  => ['class' => 'fib-badge-warning', 'alert' => 'fib-alert-warning', 'label' => 'Needs Information', 'desc' => 'An SSG custodian or administrator requested additional ownership details or clarification before resuming review.'],
                        'under_verification' => ['class' => 'fib-badge-info',    'alert' => 'fib-alert-info',    'label' => 'Under Verification', 'desc' => 'SSG personnel are comparing your ownership evidence with the physical item in custody.'],
                        'approved'           => ['class' => 'fib-badge-success', 'alert' => 'fib-alert-success', 'label' => 'Approved (Ready for Collection)', 'desc' => "Claim verified! Visit the {$custodyOfficeLocation} ({$custodyOfficeHours}) with your valid CTU ID to collect your item."],
                        'rejected'           => ['class' => 'fib-badge-danger',  'alert' => 'fib-alert-danger',  'label' => $isRevoked ? 'Approval Revoked' : 'Claim Rejected', 'desc' => $isRevoked ? 'A previously approved claim reservation was revoked by a System Administrator before physical release.' : 'Ownership could not be confirmed from the submitted details.'],
                        'completed'          => ['class' => 'fib-badge-primary', 'alert' => 'fib-alert-info',    'label' => 'Completed (Physically Released)', 'desc' => 'Physical handover was verified and the item was released to you.'],
                    ];
                    $badge = $statusMap[$status] ?? ['class' => 'fib-badge-neutral', 'alert' => 'fib-alert-info', 'label' => ucfirst(str_replace('_', ' ', $status)), 'desc' => ''];
                    $claimItemMeta = [
                        'status'             => $claim['item_status'] ?? 'approved',
                        'custody_status'     => $claim['item_custody_status'] ?? 'published',
                        'disposition_status' => $claim['item_disposition_status'] ?? null,
                    ];
                    $claimEditCheck = canUserEditClaim($claim, $claimItemMeta, $userId);
                    $openClaimReq = null;
                    foreach ($claimInfoRequests[(int)$claim['id']] ?? [] as $cir) {
                        if (($cir['status'] ?? '') === 'open') {
                            $openClaimReq = $cir;
                            break;
                        }
                    }
                    ?>
                    <article class="fib-record-row" style="flex-direction:column; align-items:stretch;">
                        <div style="display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:14px;">
                            <div style="display:flex; align-items:center; gap:14px; min-width:min(100%, 220px); flex:1;">
                                <?php if (!empty($claim['image'])): ?>
                                    <img src="<?= BASE_URL . htmlspecialchars($claim['image'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($claim['title'], ENT_QUOTES, 'UTF-8') ?>" class="fib-table-thumb" style="width:54px; height:54px;">
                                <?php else: ?>
                                    <div class="fib-table-thumb-placeholder" style="width:54px; height:54px;">
                                        <?= renderIcon('image-placeholder', '', 22) ?>
                                    </div>
                                <?php endif; ?>

                                <div style="min-width:0;">
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:4px;">
                                        <span class="fib-badge fib-badge-upper <?= strtolower($claim['type']) === 'lost' ? 'fib-badge-lost' : 'fib-badge-found' ?>">
                                            <?= htmlspecialchars($claim['type'], ENT_QUOTES, 'UTF-8') ?> Item
                                        </span>
                                        <span style="font-size:12px; color:var(--fib-muted);">Location: <?= htmlspecialchars($claim['location'] ?? 'Campus', ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>

                                    <h3 style="margin:0 0 3px; font-size:16px; font-weight:700; color:var(--fib-ink);">
                                        <?= htmlspecialchars($claim['title'], ENT_QUOTES, 'UTF-8') ?>
                                    </h3>

                                    <p style="margin:0; font-size:12px; color:var(--fib-muted);">
                                        Submitted <?= date('M d, Y · g:i A', strtotime($claim['created_at'])) ?>
                                        <?= !empty($claim['resubmitted_at']) ? ' &middot; Resubmitted ' . date('M d, Y', strtotime($claim['resubmitted_at'])) : '' ?>
                                    </p>
                                </div>
                            </div>

                            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                <span class="fib-badge <?= $badge['class'] ?>"><?= $badge['label'] ?></span>
                                <?php if ($claimEditCheck['editable']): ?>
                                    <a href="<?= BASE_URL ?>item.php?id=<?= (int)$claim['item_id'] ?>&amp;edit_claim=1#edit-claim-form" class="fib-btn <?= $status === 'needs_information' ? 'fib-btn-warning' : 'fib-btn-primary' ?> fib-btn-xs">
                                        Edit Submission
                                    </a>
                                <?php endif; ?>
                                <a href="<?= BASE_URL ?>item.php?id=<?= (int)$claim['item_id'] ?>" class="fib-btn fib-btn-soft fib-btn-xs">
                                    View Item <?= renderIcon('arrow-up-right', '', 11) ?>
                                </a>
                            </div>
                        </div>

                        <div class="fib-subpanel" style="font-size:13px;">
                            <div>
                                <strong style="color:var(--fib-ink);">My Ownership Explanation:</strong>
                                <p style="margin:4px 0 0; color:var(--fib-text);"><?= nl2br(htmlspecialchars($claim['message'], ENT_QUOTES, 'UTF-8')) ?></p>
                            </div>
                            <?php if (!empty($claim['evidence'])): ?>
                                <div style="border-top:1px dashed var(--fib-border-strong); padding-top:8px; margin-top:8px;">
                                    <strong style="color:var(--fib-ink);">Submitted Identifying Proof:</strong>
                                    <p style="margin:4px 0 0; color:var(--fib-text);"><?= nl2br(htmlspecialchars($claim['evidence'], ENT_QUOTES, 'UTF-8')) ?></p>
                                </div>
                            <?php endif; ?>
                            <?= renderAlternativeEvidenceHtml($claim['alternative_evidence'] ?? null, !empty($claim['photo_unavailable']), true) ?>
                            <?php if (!empty($claim['attachment']) || !empty($claim['secondary_attachment'])): ?>
                                <div style="display:flex; flex-wrap:wrap; gap:8px; padding-top:8px;">
                                    <?php if (!empty($claim['attachment'])): ?>
                                        <a href="<?= BASE_URL ?>serve_file.php?type=claim_evidence&file=<?= urlencode(basename($claim['attachment'])) ?>" target="_blank" class="fib-btn fib-btn-soft fib-btn-xs">
                                            <?= renderIcon('lock', '', 11) ?> Initial Evidence <?= renderIcon('arrow-up-right', '', 11) ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php if (!empty($claim['secondary_attachment'])): ?>
                                        <a href="<?= BASE_URL ?>serve_file.php?type=claim_evidence&file=<?= urlencode(basename($claim['secondary_attachment'])) ?>" target="_blank" class="fib-btn fib-btn-outline fib-btn-xs">
                                            <?= renderIcon('lock', '', 11) ?> Additional Evidence <?= renderIcon('arrow-up-right', '', 11) ?>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if ($status === 'needs_information'): ?>
                            <div class="fib-alert fib-alert-warning" style="margin-bottom:0; align-items:center;">
                                <div class="fib-alert-body">
                                    <?= renderIcon('alert', '', 16) ?>
                                    <div>
                                        <strong>Action Required &mdash; Additional Information Requested<?= $openClaimReq ? ' (' . date('M d, Y', strtotime($openClaimReq['created_at'])) . ')' : '' ?>:</strong>
                                        <?= nl2br(htmlspecialchars((string)($openClaimReq['message'] ?? ($claim['evidence_request_note'] ?? 'Please update your ownership details or answer verification questions.')), ENT_QUOTES, 'UTF-8')) ?>
                                        <?php if (!empty($claim['admin_verification_questions'])): ?>
                                            <div style="margin-top:4px; font-size:12px;">
                                                <strong>Questions:</strong> <?= htmlspecialchars((string)$claim['admin_verification_questions'], ENT_QUOTES, 'UTF-8') ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <a href="<?= BASE_URL ?>item.php?id=<?= (int)$claim['item_id'] ?>&amp;edit_claim=1#edit-claim-form" class="fib-btn fib-btn-warning fib-btn-xs">
                                    Edit Submission <?= renderIcon('arrow-right', '', 12) ?>
                                </a>
                            </div>
                        <?php elseif (in_array($status, ['pending', 'under_verification'], true) && !empty($claim['evidence_requested_at'])): ?>
                            <div class="fib-alert fib-alert-warning" style="margin-bottom:0; align-items:center;">
                                <div class="fib-alert-body">
                                    <?= renderIcon('alert', '', 16) ?>
                                    <div>
                                        <strong>Action Required &mdash; Additional Evidence Requested:</strong>
                                        <?= htmlspecialchars((string)($claim['evidence_request_note'] ?? 'SSG custodian requested more supporting details.'), ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                </div>
                                <a href="<?= BASE_URL ?>item.php?id=<?= (int)$claim['item_id'] ?>#submit-additional-evidence" class="fib-btn fib-btn-warning fib-btn-xs">
                                    Submit Supplemental Evidence <?= renderIcon('arrow-right', '', 12) ?>
                                </a>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($badge['desc'])): ?>
                            <div class="fib-alert <?= $badge['alert'] ?>" style="margin-bottom:0; padding:9px 12px; font-size:12.5px;">
                                <div class="fib-alert-body">
                                    <?= renderIcon('info', '', 15) ?>
                                    <div>
                                        <strong>Status Notice:</strong> <?= htmlspecialchars($badge['desc'], ENT_QUOTES, 'UTF-8') ?>
                                        <?php if ($status === 'completed' && (!empty($claim['released_to']) || !empty($claim['released_at']))): ?>
                                            <div style="margin-top:4px; font-size:12px;">
                                                <strong>Released To:</strong> <?= htmlspecialchars((string)($claim['released_to'] ?? 'Verified Claimant'), ENT_QUOTES, 'UTF-8') ?>
                                                <?= !empty($claim['released_at']) ? ' &middot; ' . date('M d, Y g:i A', strtotime($claim['released_at'])) : '' ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($claim['review_notes'])): ?>
                            <div class="fib-subpanel" style="font-size:12.5px;">
                                <strong>SSG / Verification Notes:</strong> <?= htmlspecialchars($claim['review_notes'], ENT_QUOTES, 'UTF-8') ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($status === 'completed' && !empty($claim['release_notes'])): ?>
                            <div class="fib-subpanel" style="font-size:12.5px;">
                                <strong>Release Confirmation Notes:</strong> <?= htmlspecialchars($claim['release_notes'], ENT_QUOTES, 'UTF-8') ?>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($totalPages > 1): ?>
                <?php $claimQueryBase = $filterStatus !== '' ? ['status' => $filterStatus] : []; ?>
                <div class="fib-pagination" style="padding:14px 22px; border-top:1px solid var(--fib-border); margin-top:0;">
                    <span class="fib-page-info">Showing <?= count($claims) ?> of <?= $totalMatching ?> claim(s) &middot; Page <?= $page ?> of <?= $totalPages ?></span>
                    <div class="fib-page-links">
                        <?php if ($page > 1): ?>
                            <a class="fib-page-btn" href="my_claims.php?<?= htmlspecialchars(http_build_query($claimQueryBase + ['page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>">&larr; Prev</a>
                        <?php else: ?>
                            <span class="fib-page-btn disabled">&larr; Prev</span>
                        <?php endif; ?>
                        <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                            <a class="fib-page-btn <?= $p === $page ? 'active' : '' ?>" href="my_claims.php?<?= htmlspecialchars(http_build_query($claimQueryBase + ['page' => $p]), ENT_QUOTES, 'UTF-8') ?>"><?= $p ?></a>
                        <?php endfor; ?>
                        <?php if ($page < $totalPages): ?>
                            <a class="fib-page-btn" href="my_claims.php?<?= htmlspecialchars(http_build_query($claimQueryBase + ['page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>">Next &rarr;</a>
                        <?php else: ?>
                            <span class="fib-page-btn disabled">Next &rarr;</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

</div>

<?php require 'includes/footer.php'; ?>
