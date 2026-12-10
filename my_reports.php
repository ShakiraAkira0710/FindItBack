<?php
require_once 'config/config.php';
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/submissions.php';

requireLogin();

$userId = currentUserId();
$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $successCode = $_GET['success'] ?? '';
    if ($successCode === 'submitted') {
        $success = 'Your report has been submitted successfully and is pending campus review and possible match checks.';
    } elseif ($successCode === 'updated') {
        $success = 'Your report submission updates have been saved while awaiting review.';
    } elseif ($successCode === 'resubmitted') {
        $success = 'Your updated report has been resubmitted to SSG / campus administrators for review.';
    }
}

// Handle withdraw/cancel action
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Invalid security token. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';
        $itemId = filter_input(INPUT_POST, 'item_id', FILTER_VALIDATE_INT);

        if ($action === 'withdraw' && $itemId) {
            $reasonOption = trim($_POST['withdraw_reason'] ?? '');
            $customText = mb_substr(trim($_POST['custom_reason'] ?? ''), 0, 100);
            $finalReason = $reasonOption;
            if ($reasonOption === 'Other' && $customText !== '') {
                $finalReason = 'Other: ' . $customText;
            } elseif ($finalReason === '') {
                $finalReason = 'Self-resolved by owner';
            }

            try {
                $pdo->beginTransaction();
                // Verify ownership and eligible status under row lock; preserve all original clues and review notes
                $chk = $pdo->prepare('SELECT id, user_id, title, type, status, custody_status, disposition_status, received_at FROM items WHERE id = ? FOR UPDATE');
                $chk->execute([$itemId]);
                $item = $chk->fetch(PDO::FETCH_ASSOC);

                if (!$item) {
                    $pdo->rollBack();
                    $error = 'Report not found.';
                } elseif ((int)$item['user_id'] !== $userId) {
                    $pdo->rollBack();
                    http_response_code(403);
                    $error = 'Access denied: you can only withdraw your own lost item reports.';
                } else {
                    $curType = strtolower(trim((string)($item['type'] ?? '')));
                    $curStatus = strtolower(trim((string)($item['status'] ?? '')));
                    $curCustody = strtolower(trim((string)($item['custody_status'] ?? 'none')));

                    $claimChk = $pdo->prepare("SELECT COUNT(*) FROM claims WHERE item_id = ? AND status IN ('pending', 'needs_information', 'under_verification', 'approved', 'completed') FOR UPDATE");
                    $claimChk->execute([$itemId]);
                    $hasLinkedClaims = (int)$claimChk->fetchColumn() > 0;

                    if ($curType !== 'lost') {
                        $pdo->rollBack();
                        $error = 'Only Lost item reports can be self-withdrawn. Surrendered/Found reports remain under SSG custody records.';
                    } elseif (!in_array($curStatus, ['pending', 'needs_information', 'approved'], true)) {
                        $pdo->rollBack();
                        $error = 'This report cannot be withdrawn in its current status.';
                    } elseif (!empty($item['received_at']) || !in_array($curCustody, ['', 'none'], true) || !empty($item['disposition_status'])) {
                        $pdo->rollBack();
                        $error = 'This report already has active custody or disposition history and cannot be withdrawn.';
                    } elseif ($hasLinkedClaims) {
                        $pdo->rollBack();
                        $error = 'This report has active or completed claim records and cannot be withdrawn.';
                    } else {
                        $update = $pdo->prepare("
                            UPDATE items
                            SET status = 'hidden',
                                withdrawal_reason = ?,
                                withdrawn_at = NOW(),
                                updated_at = NOW()
                            WHERE id = ? AND user_id = ? AND type = 'lost' AND status IN ('pending', 'needs_information', 'approved')
                        ");
                        $update->execute([mb_substr($finalReason, 0, 255), $itemId, $userId]);

                        if ($update->rowCount() > 0) {
                            logAudit($pdo, $userId, 'withdraw_report', 'item', $itemId, "User withdrew report #{$itemId} ({$item['title']}): {$finalReason}");
                            $pdo->commit();
                            $success = "Your report '{$item['title']}' has been withdrawn ({$finalReason}). Original report details were preserved.";
                        } else {
                            $pdo->rollBack();
                            $error = 'This report cannot be withdrawn in its current status.';
                        }
                    }
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Withdraw report error: ' . $e->getMessage());
                $error = 'Unable to withdraw this report right now. Please try again.';
            }
        }
    }
}

// Fetch all reports owned by the logged-in student
$allowedStatuses = ['pending', 'needs_information', 'approved', 'rejected', 'hidden', 'returned'];
$filterStatus = strtolower(trim($_GET['status'] ?? ''));
if (!in_array($filterStatus, $allowedStatuses, true)) {
    $filterStatus = '';
}

$whereSql = ' WHERE user_id = ?';
$params = [$userId];

if ($filterStatus !== '') {
    $whereSql .= ' AND status = ?';
    $params[] = $filterStatus;
}

$matchStmt = $pdo->prepare("SELECT COUNT(*) FROM items{$whereSql}");
$matchStmt->execute($params);
$totalMatching = (int)$matchStmt->fetchColumn();

$perPage = 10;
$totalPages = max(1, (int)ceil($totalMatching / $perPage));
$page = max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1);
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$stmt = $pdo->prepare("SELECT * FROM items{$whereSql} ORDER BY created_at DESC, id DESC LIMIT {$perPage} OFFSET {$offset}");
$stmt->execute($params);
$reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

$claimBlockedItemIds = [];
$itemInfoRequests = [];
if (!empty($reports)) {
    $repIds = array_values(array_map(static fn($r) => (int)$r['id'], $reports));
    $placeholders = implode(',', array_fill(0, count($repIds), '?'));
    $claimCheckStmt = $pdo->prepare(
        "SELECT DISTINCT item_id FROM claims WHERE item_id IN ({$placeholders}) AND status IN ('pending', 'needs_information', 'under_verification', 'approved', 'completed')"
    );
    $claimCheckStmt->execute($repIds);
    foreach ($claimCheckStmt->fetchAll(PDO::FETCH_COLUMN) as $blockedId) {
        $claimBlockedItemIds[(int)$blockedId] = true;
    }
    $itemInfoRequests = fetchEntityInfoRequests($pdo, 'item', $repIds);
}

// Summary counts
$countStmt = $pdo->prepare("
    SELECT
        COUNT(*) as total,
        COALESCE(SUM(status = 'pending'), 0) as pending,
        COALESCE(SUM(status = 'needs_information'), 0) as needs_information,
        COALESCE(SUM(status = 'approved'), 0) as approved,
        COALESCE(SUM(status = 'rejected'), 0) as rejected,
        COALESCE(SUM(status = 'returned'), 0) as returned
    FROM items
    WHERE user_id = ?
");
$countStmt->execute([$userId]);
$counts = $countStmt->fetch(PDO::FETCH_ASSOC);

$pageTitle = 'My Submitted Reports - FindItBack';
$footerMode = 'compact';
require 'includes/header.php';
?>

<div class="fib-page my-reports-page">

    <div class="fib-page-header">
        <div>
            <span class="fib-eyebrow">Submitted Activity</span>
            <h1 class="fib-page-title">My Submitted Reports</h1>
            <p class="fib-page-subtitle">Track screening decisions, active public listings, and withdrawal status for reports you filed.</p>
        </div>
        <div class="fib-header-actions">
            <a href="<?= BASE_URL ?>report.php" class="fib-btn fib-btn-primary">
                <?= renderIcon('plus', '', 14) ?> Report New Item
            </a>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="fib-alert fib-alert-danger" role="alert">
            <div class="fib-alert-body">
                <?= renderIcon('alert', '', 16) ?>
                <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="fib-alert fib-alert-success" role="status">
            <div class="fib-alert-body">
                <?= renderIcon('check', '', 16) ?>
                <div><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
        </div>
    <?php endif; ?>

    <!-- STATUS FILTER TILES -->
    <div class="fib-stats-grid">
        <a href="my_reports.php" class="fib-stat-card">
            <div class="fib-stat-top"><span class="fib-stat-label">Total Reports</span></div>
            <h3 class="fib-stat-value"><?= (int)($counts['total'] ?? 0) ?></h3>
        </a>

        <a href="my_reports.php?status=pending" class="fib-stat-card accent-warning">
            <div class="fib-stat-top"><span class="fib-stat-label">Pending Review</span></div>
            <h3 class="fib-stat-value"><?= (int)($counts['pending'] ?? 0) ?></h3>
        </a>

        <a href="my_reports.php?status=needs_information" class="fib-stat-card accent-warning">
            <div class="fib-stat-top"><span class="fib-stat-label">Needs Information</span></div>
            <h3 class="fib-stat-value"><?= (int)($counts['needs_information'] ?? 0) ?></h3>
        </a>

        <a href="my_reports.php?status=approved" class="fib-stat-card accent-success">
            <div class="fib-stat-top"><span class="fib-stat-label">Approved &amp; Active</span></div>
            <h3 class="fib-stat-value"><?= (int)($counts['approved'] ?? 0) ?></h3>
        </a>

        <a href="my_reports.php?status=returned" class="fib-stat-card accent-info">
            <div class="fib-stat-top"><span class="fib-stat-label">Returned / Resolved</span></div>
            <h3 class="fib-stat-value"><?= (int)($counts['returned'] ?? 0) ?></h3>
        </a>

        <a href="my_reports.php?status=rejected" class="fib-stat-card accent-danger">
            <div class="fib-stat-top"><span class="fib-stat-label">Rejected</span></div>
            <h3 class="fib-stat-value"><?= (int)($counts['rejected'] ?? 0) ?></h3>
        </a>
    </div>

    <!-- LIST OF REPORTS -->
    <div class="fib-card" style="overflow:visible;">
        <div class="fib-card-header">
            <div>
                <h2 class="fib-card-title">
                    <?= $filterStatus !== '' ? htmlspecialchars(ucfirst($filterStatus), ENT_QUOTES, 'UTF-8') . ' Reports' : 'All My Submissions' ?>
                </h2>
                <p class="fib-card-subtitle">Showing <?= count($reports) ?> of <?= $totalMatching ?> report(s)</p>
            </div>
            <?php if ($filterStatus !== ''): ?>
                <a href="my_reports.php" class="fib-btn fib-btn-outline fib-btn-xs">
                    <?= renderIcon('clear', '', 12) ?> Clear Status Filter
                </a>
            <?php endif; ?>
        </div>

        <?php if (empty($reports)): ?>
            <div class="fib-empty">
                <div class="fib-empty-icon"><?= renderIcon('reports', '', 24) ?></div>
                <h3><?= $filterStatus !== '' ? 'No reports match this status' : 'No reports submitted yet' ?></h3>
                <p><?= $filterStatus !== '' ? 'You have no submitted reports in this status category.' : 'Report lost belongings so SSG personnel and matching alerts can help recover them.' ?></p>
                <div style="display:flex; justify-content:center; gap:10px; flex-wrap:wrap;">
                    <?php if ($filterStatus !== ''): ?>
                        <a href="my_reports.php" class="fib-btn fib-btn-outline fib-btn-sm">View All Reports</a>
                    <?php endif; ?>
                    <a href="<?= BASE_URL ?>report.php" class="fib-btn fib-btn-primary fib-btn-sm">
                        <?= renderIcon('plus', '', 13) ?> Report an Item Now
                    </a>
                </div>
            </div>
        <?php else: ?>
            <div class="fib-record-list">
                <?php foreach ($reports as $item): ?>
                    <?php
                    $status = strtolower($item['status']);
                    $hiddenLabel = !empty($item['withdrawal_reason']) ? 'Withdrawn' : ((strtolower((string)($item['custody_status'] ?? '')) === 'disposed') ? 'Closed Disposition' : 'Hidden');
                    $statusMap = [
                        'pending'           => ['class' => 'fib-badge-warning', 'label' => 'Pending Review'],
                        'needs_information' => ['class' => 'fib-badge-warning', 'label' => 'Needs Information'],
                        'approved'          => ['class' => 'fib-badge-success', 'label' => 'Approved & Public'],
                        'rejected'          => ['class' => 'fib-badge-danger',  'label' => 'Rejected'],
                        'hidden'            => ['class' => 'fib-badge-neutral', 'label' => $hiddenLabel],
                        'returned'          => ['class' => 'fib-badge-info',    'label' => 'Returned to Owner'],
                    ];
                    $badge = $statusMap[$status] ?? ['class' => 'fib-badge-neutral', 'label' => ucwords(str_replace('_', ' ', $status))];
                    $hasBlocking = isset($claimBlockedItemIds[(int)$item['id']]);
                    $editEligibility = canUserEditLostReport($item, $userId, $hasBlocking);
                    $openInfoReq = null;
                    foreach ($itemInfoRequests[(int)$item['id']] ?? [] as $ir) {
                        if (($ir['status'] ?? '') === 'open') {
                            $openInfoReq = $ir;
                            break;
                        }
                    }
                    ?>
                    <article class="fib-record-row">
                        <div style="display:flex; align-items:flex-start; gap:14px; min-width:min(100%, 220px); flex:1;">
                            <?php if (!empty($item['image'])): ?>
                                <img src="<?= BASE_URL . htmlspecialchars($item['image'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>" class="fib-table-thumb" style="width:60px; height:60px;">
                            <?php else: ?>
                                <div class="fib-table-thumb-placeholder" style="width:60px; height:60px;">
                                    <?= renderIcon('image-placeholder', '', 24) ?>
                                </div>
                            <?php endif; ?>

                            <div style="min-width:0; flex:1;">
                                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:4px;">
                                    <span class="fib-badge fib-badge-upper <?= strtolower($item['type']) === 'lost' ? 'fib-badge-lost' : 'fib-badge-found' ?>">
                                        <?= htmlspecialchars($item['type'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <span style="font-size:12px; color:var(--fib-muted);"><?= htmlspecialchars($item['category'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span style="font-size:12px; color:var(--fib-muted);">&middot; <?= htmlspecialchars($item['location'], ENT_QUOTES, 'UTF-8') ?></span>
                                </div>

                                <h3 style="margin:0 0 3px; font-size:15.5px; font-weight:700; color:var(--fib-ink);">
                                    <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>
                                </h3>

                                <p style="margin:0; font-size:12px; color:var(--fib-muted);">
                                    Reported on <?= date('M d, Y', strtotime($item['created_at'])) ?>
                                    <?= !empty($item['resubmitted_at']) ? ' &middot; Resubmitted ' . date('M d, Y', strtotime($item['resubmitted_at'])) : '' ?>
                                </p>

                                <?php if ($status === 'needs_information'): ?>
                                    <div class="fib-alert fib-alert-warning" style="margin:8px 0 0; padding:10px 12px; font-size:12.5px; display:block;">
                                        <strong>Action Required &mdash; Additional Information Requested<?= $openInfoReq ? ' (' . date('M d, Y', strtotime($openInfoReq['created_at'])) . ')' : (!empty($item['info_requested_at']) ? ' (' . date('M d, Y', strtotime($item['info_requested_at'])) . ')' : '') ?>:</strong>
                                        <p style="margin:4px 0 0; color:var(--fib-ink);">
                                            <?= nl2br(htmlspecialchars((string)($openInfoReq['message'] ?? ($item['info_request_note'] ?? 'Please provide clearer identifying details or an item photo.')), ENT_QUOTES, 'UTF-8')) ?>
                                        </p>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($item['identifying_features'])): ?>
                                    <div class="fib-subpanel" style="margin-top:8px; padding:7px 10px; font-size:12px;">
                                        <strong>Distinctive Traits:</strong> <?= htmlspecialchars($item['identifying_features'], ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                <?php endif; ?>

                                <?= renderAlternativeEvidenceHtml($item['alternative_evidence'] ?? null, !empty($item['photo_unavailable']), true) ?>

                                <?php if (!empty($item['private_verification_details'])): ?>
                                    <div class="fib-subpanel" style="margin-top:6px; padding:7px 10px; font-size:12px; border-color:var(--fib-info-border); background:var(--fib-info-bg); color:var(--fib-info-text);">
                                        <strong>Confidential Ownership Clues (Private to You &amp; Admins):</strong> <?= htmlspecialchars($item['private_verification_details'], ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($item['withdrawal_reason'])): ?>
                                    <div class="fib-subpanel" style="margin-top:6px; padding:7px 10px; font-size:12px;">
                                        <strong>Withdrawal Reason:</strong> <?= htmlspecialchars($item['withdrawal_reason'], ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div style="display:flex; align-items:center; flex-wrap:wrap; gap:8px;">
                            <span class="fib-badge <?= $badge['class'] ?>"><?= $badge['label'] ?></span>

                            <?php if ($editEligibility['editable']): ?>
                                <a href="<?= BASE_URL ?>report.php?edit_id=<?= (int)$item['id'] ?>" class="fib-btn <?= $status === 'needs_information' ? 'fib-btn-warning' : 'fib-btn-primary' ?> fib-btn-xs">
                                    Edit Submission
                                </a>
                            <?php endif; ?>

                            <?php if ($item['status'] === 'approved'): ?>
                                <a href="<?= BASE_URL ?>item.php?id=<?= (int)$item['id'] ?>" class="fib-btn fib-btn-soft fib-btn-xs">
                                    View Listing <?= renderIcon('arrow-up-right', '', 11) ?>
                                </a>
                            <?php endif; ?>

                            <?php
                            $canWithdraw = (
                                strtolower(trim((string)($item['type'] ?? ''))) === 'lost'
                                && in_array($item['status'], ['pending', 'needs_information', 'approved'], true)
                                && empty($item['received_at'])
                                && in_array(strtolower((string)($item['custody_status'] ?? 'none')), ['', 'none'], true)
                                && empty($item['disposition_status'])
                                && !isset($claimBlockedItemIds[(int)$item['id']])
                            );
                            ?>
                            <?php if ($canWithdraw): ?>
                                <details style="position:relative;">
                                    <summary class="fib-btn fib-btn-danger-outline fib-btn-xs" style="list-style:none;">
                                        Withdraw <?= renderIcon('chevron-down', '', 12) ?>
                                    </summary>
                                    <div class="fib-withdraw-popover">
                                        <strong style="display:block; font-size:12.5px; color:var(--fib-ink); margin-bottom:8px;">Reason for Withdrawal</strong>
                                        <form method="POST" class="fib-form-stack" style="gap:8px;" data-confirm-message="Confirm withdrawal of this lost item report?">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="withdraw">
                                            <input type="hidden" name="item_id" value="<?= (int)$item['id'] ?>">

                                            <select name="withdraw_reason" required class="fib-select" style="padding:6px 8px; font-size:12px;" aria-label="Reason for withdrawing report #<?= (int)$item['id'] ?>">
                                                <option value="Found the item myself">Found the item myself</option>
                                                <option value="Duplicate or mistaken report">Duplicate or mistaken report</option>
                                                <option value="No longer searching">No longer searching</option>
                                                <option value="Other">Other</option>
                                            </select>

                                            <input type="text" name="custom_reason" placeholder="Optional details..." maxlength="100" class="fib-input" style="padding:6px 8px; font-size:12px;" aria-label="Optional withdrawal details for report #<?= (int)$item['id'] ?>">

                                            <button type="submit" class="fib-btn fib-btn-danger fib-btn-xs">
                                                Confirm Withdraw
                                            </button>
                                        </form>
                                    </div>
                                </details>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($totalPages > 1): ?>
                <?php $repQueryBase = $filterStatus !== '' ? ['status' => $filterStatus] : []; ?>
                <div class="fib-pagination" style="padding:14px 22px; border-top:1px solid var(--fib-border); margin-top:0;">
                    <span class="fib-page-info">Showing <?= count($reports) ?> of <?= $totalMatching ?> report(s) &middot; Page <?= $page ?> of <?= $totalPages ?></span>
                    <div class="fib-page-links">
                        <?php if ($page > 1): ?>
                            <a class="fib-page-btn" href="my_reports.php?<?= htmlspecialchars(http_build_query($repQueryBase + ['page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>">&larr; Prev</a>
                        <?php else: ?>
                            <span class="fib-page-btn disabled">&larr; Prev</span>
                        <?php endif; ?>
                        <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                            <a class="fib-page-btn <?= $p === $page ? 'active' : '' ?>" href="my_reports.php?<?= htmlspecialchars(http_build_query($repQueryBase + ['page' => $p]), ENT_QUOTES, 'UTF-8') ?>"><?= $p ?></a>
                        <?php endfor; ?>
                        <?php if ($page < $totalPages): ?>
                            <a class="fib-page-btn" href="my_reports.php?<?= htmlspecialchars(http_build_query($repQueryBase + ['page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>">Next &rarr;</a>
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
