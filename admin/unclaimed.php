<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/icons.php';

requireCustodian();

$error = '';
$success = '';
$sysSettings = getSystemSettings($pdo);
$reviewDays = max(1, (int)($sysSettings['unclaimed_review_days'] ?? 60));
$criticalDays = max($reviewDays + 1, (int)($sysSettings['unclaimed_critical_days'] ?? 90));
$custodyOfficeName = $sysSettings['custody_office_name'] ?? 'CTU Daanbantayan SSG Office';

$dispositionOptions = [
    'vault_custody'      => 'SSG Custody Locker — Extended Holding',
    'contact_attempted'  => 'Owner Outreach Attempted (Awaiting Claim)',
    'archived_unclaimed' => 'SSG Archive — Extended Unclaimed Retention (Closed)',
    'transferred_osas'   => 'SSG Archive — Legacy Long-Term Turnover (Closed)',
    'donated'            => 'Approved for Student Welfare / Campus Donation (Closed)',
    'decommissioned'     => 'Lawfully Decommissioned / Recycled (Closed)',
];
$closedDispositionKeys = ['archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'];

// Handle Administrative Disposition & Admin Reopen Updates
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token invalid or expired. Please refresh and try again.';
    } else {
        $itemId = filter_input(INPUT_POST, 'item_id', FILTER_VALIDATE_INT);
        $action = trim($_POST['action'] ?? '');
        $dispositionKey = trim($_POST['disposition'] ?? '');
        $notes = trim($_POST['disposition_notes'] ?? '');

        if ($action === 'reopen_disposed' && !isAdmin()) {
            http_response_code(403);
            $error = 'Access denied: Only System Administrators may reopen a closed unclaimed disposition record.';
        } elseif ($itemId > 0) {
            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare('SELECT id, title, user_id, type, status, custody_status, disposition_status, disposition_notes FROM items WHERE id = ? FOR UPDATE');
                $stmt->execute([$itemId]);
                $item = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$item) {
                    $pdo->rollBack();
                    $error = 'Specified item record was not found.';
                } else {
                    $curType = strtolower(trim((string)($item['type'] ?? '')));
                    $curStatus = strtolower(trim((string)($item['status'] ?? '')));
                    $curCustody = strtolower(trim((string)($item['custody_status'] ?? 'none')));
                    $curDisp = strtolower(trim((string)($item['disposition_status'] ?? '')));
                    $isAlreadyClosed = ($curCustody === 'disposed') || in_array($curDisp, $closedDispositionKeys, true);
                    $actorName = currentUserName();
                    $actorId = currentUserId();
                    $timestamp = date('M d, Y H:i');

                    if ($action === 'update_disposition') {
                        if (!isset($dispositionOptions[$dispositionKey])) {
                            $pdo->rollBack();
                            $error = 'Invalid disposition option selected.';
                        } elseif ($curType !== 'found') {
                            $pdo->rollBack();
                            $error = 'Unclaimed retention dispositions apply only to Found item records.';
                        } elseif ($curStatus === 'returned' || $curCustody === 'released') {
                            $pdo->rollBack();
                            $error = "Item #{$itemId} has already been returned/released and cannot receive a disposition update.";
                        } elseif ($isAlreadyClosed) {
                            $pdo->rollBack();
                            $error = "Item #{$itemId} is already in a closed disposition ({$curDisp}). A System Administrator must reopen it before modifying its state.";
                        } elseif (mb_strlen($notes) > 1000) {
                            $pdo->rollBack();
                            $error = 'Administrative disposition notes cannot exceed 1000 characters.';
                        } else {
                            $isClosed = in_array($dispositionKey, $closedDispositionKeys, true);
                            if ($isClosed) {
                                $openClaimsStmt = $pdo->prepare(
                                    "SELECT COUNT(*) FROM claims WHERE item_id = ? AND status IN ('pending', 'under_verification', 'approved') FOR UPDATE"
                                );
                                $openClaimsStmt->execute([$itemId]);
                                $openClaimCount = (int)$openClaimsStmt->fetchColumn();
                                if ($openClaimCount > 0) {
                                    $pdo->rollBack();
                                    $error = "Cannot close/dispose item #{$itemId}: there are {$openClaimCount} active claim(s) (Pending, Under Verification, or Approved). Resolve or revoke them first.";
                                }
                            }

                            if ($error === '') {
                                $label = $dispositionOptions[$dispositionKey];
                                $newEntry = "[$timestamp by $actorName] {$label}" . ($notes !== '' ? " - Notes: {$notes}" : '');
                                $existingDispNotes = trim((string)($item['disposition_notes'] ?? ''));
                                $combinedDispNotes = $existingDispNotes !== '' ? $existingDispNotes . "\n" . $newEntry : $newEntry;

                                if ($isClosed) {
                                    $updateStmt = $pdo->prepare("
                                        UPDATE items
                                        SET disposition_status = ?,
                                            disposition_notes = ?,
                                            status = 'hidden',
                                            custody_status = 'disposed',
                                            disposed_at = NOW(),
                                            disposed_by = ?,
                                            updated_by = ?,
                                            updated_at = NOW()
                                        WHERE id = ?
                                    ");
                                    $updateStmt->execute([$dispositionKey, $combinedDispNotes, $actorId, $actorId, $itemId]);
                                } else {
                                    $updateStmt = $pdo->prepare('
                                        UPDATE items
                                        SET disposition_status = ?,
                                            disposition_notes = ?,
                                            disposed_at = NULL,
                                            disposed_by = NULL,
                                            updated_by = ?,
                                            updated_at = NOW()
                                        WHERE id = ?
                                    ');
                                    $updateStmt->execute([$dispositionKey, $combinedDispNotes, $actorId, $itemId]);
                                }

                                logAudit($pdo, $actorId, 'unclaimed_disposition', 'item', $itemId, "Updated unclaimed disposition to '{$dispositionKey}' ({$label}) for item #{$itemId} ({$item['title']})");
                                $pdo->commit();
                                $closedNotice = $isClosed
                                    ? " Item status set to 'hidden' / custody 'disposed' and removed from active public & dashboard counts."
                                    : '';
                                $success = "Disposition '{$label}' recorded for item #{$itemId}." . $closedNotice;
                            }
                        }
                    } elseif ($action === 'reopen_disposed') {
                        if (!isAdmin()) {
                            $pdo->rollBack();
                            http_response_code(403);
                            $error = 'Access denied: Only System Administrators may reopen a closed unclaimed disposition record.';
                        } elseif ($curStatus === 'returned' || $curCustody === 'released') {
                            $pdo->rollBack();
                            $error = "Item #{$itemId} was already physically returned/released to an owner and can never be reopened.";
                        } elseif (!$isAlreadyClosed) {
                            $pdo->rollBack();
                            $error = "Item #{$itemId} is not currently in a closed disposition.";
                        } elseif (($_POST['confirm_reopen'] ?? '') !== '1') {
                            $pdo->rollBack();
                            $error = 'Please check the confirmation checkbox to reopen this closed disposition record.';
                        } elseif ($notes === '' || mb_strlen($notes) < 5) {
                            $pdo->rollBack();
                            $error = 'Please enter a justification reason (at least 5 characters) for reopening this closed disposition.';
                        } else {
                            $safeReason = mb_substr($notes, 0, 500);
                            $reopenEntry = "[$timestamp by Admin $actorName] Reopened from '{$curDisp}' to internal SSG custody - Reason: {$safeReason}";
                            $existingDispNotes = trim((string)($item['disposition_notes'] ?? ''));
                            $combinedDispNotes = $existingDispNotes !== '' ? $existingDispNotes . "\n" . $reopenEntry : $reopenEntry;

                            $updateStmt = $pdo->prepare("
                                UPDATE items
                                SET status = 'hidden',
                                    custody_status = 'in_custody',
                                    disposition_status = NULL,
                                    disposition_notes = ?,
                                    disposed_at = NULL,
                                    disposed_by = NULL,
                                    updated_by = ?,
                                    updated_at = NOW()
                                WHERE id = ? AND status != 'returned' AND custody_status != 'released'
                            ");
                            $updateStmt->execute([$combinedDispNotes, $actorId, $itemId]);

                            if ($updateStmt->rowCount() > 0) {
                                logAudit(
                                    $pdo,
                                    $actorId,
                                    'reopen_disposed_item',
                                    'item',
                                    $itemId,
                                    "System Admin reopened disposed item #{$itemId} ({$item['title']}) from '{$curDisp}' to internal custody ('hidden'/'in_custody'). Reason: {$safeReason}"
                                );
                                $pdo->commit();
                                $success = "Closed item #{$itemId} reopened into internal SSG custody ('in_custody'). You may now inspect/publish it from Custody Inventory.";
                            } else {
                                $pdo->rollBack();
                                $error = "Item #{$itemId} could not be reopened.";
                            }
                        }
                    } elseif ($action === 'notify_submitter') {
                        if ($isAlreadyClosed || $curStatus !== 'approved') {
                            $pdo->rollBack();
                            $error = "Retention notices apply only to active approved items in custody.";
                        } else {
                            $noticeText = "Retention Notice ({$custodyOfficeName}): Found property \"{$item['title']}\" (ID #{$itemId}) has reached or exceeded the {$reviewDays}-day campus custody window. Please coordinate with {$custodyOfficeName} regarding retention or verification.";
                            createNotification(
                                $pdo,
                                (int)$item['user_id'],
                                $noticeText,
                                $itemId,
                                'my_reports.php',
                                "{$reviewDays}-Day Custody Retention Notice",
                                true
                            );

                            logAudit($pdo, $actorId, 'unclaimed_notify', 'item', $itemId, "Dispatched retention review notice to submitter for item #$itemId");
                            $pdo->commit();
                            $success = "In-app retention notice successfully dispatched for item #{$itemId}.";
                        }
                    } else {
                        $pdo->rollBack();
                        $error = 'Invalid retention action requested.';
                    }
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Unclaimed disposition error: ' . $e->getMessage());
                $error = 'Action could not be completed. Please try again.';
            }
        } else {
            $error = 'Invalid item identifier.';
        }
    }
}

// Filter parameters
$ageFilter = $_GET['age'] ?? '60'; // '60' (configured review threshold), '90' (critical), '30', 'all'
$custodyFilter = $_GET['custody'] ?? 'active'; // 'active', 'disposed', 'all'
$typeFilter = $_GET['type'] ?? 'found'; // 'found', 'all'
$search = trim($_GET['search'] ?? '');

// Base query for custody items (closed/disposed items have status='hidden' and custody_status='disposed')
$whereClauses = ["items.status != 'returned'", "items.custody_status != 'released'"];
$params = [];

if ($typeFilter === 'found') {
    $whereClauses[] = "LOWER(TRIM(items.type)) = 'found'";
}

if ($custodyFilter === 'active') {
    $whereClauses[] = "items.status = 'approved'";
    $whereClauses[] = "items.custody_status != 'disposed'";
    $whereClauses[] = "(items.disposition_status IS NULL OR items.disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))";
} elseif ($custodyFilter === 'disposed') {
    $whereClauses[] = "items.status IN ('approved', 'hidden')";
    $whereClauses[] = "(items.custody_status = 'disposed' OR items.disposition_status IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))";
} else {
    $whereClauses[] = "((items.status = 'approved') OR (items.status IN ('approved', 'hidden') AND (items.custody_status = 'disposed' OR items.disposition_status IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))))";
}

if ($ageFilter === '60') {
    $whereClauses[] = "DATEDIFF(NOW(), COALESCE(items.received_at, items.created_at)) >= " . (int)$reviewDays;
} elseif ($ageFilter === '90') {
    $whereClauses[] = "DATEDIFF(NOW(), COALESCE(items.received_at, items.created_at)) >= " . (int)$criticalDays;
} elseif ($ageFilter === '30') {
    $whereClauses[] = "DATEDIFF(NOW(), COALESCE(items.received_at, items.created_at)) BETWEEN 30 AND " . max(30, $reviewDays - 1);
}

if ($search !== '') {
    $whereClauses[] = "(items.title LIKE ? ESCAPE '!' OR items.location LIKE ? ESCAPE '!' OR items.category LIKE ? ESCAPE '!' OR users.name LIKE ? ESCAPE '!' OR COALESCE(items.storage_location, '') LIKE ? ESCAPE '!')";
    $term = '%' . escapeLike($search) . '%';
    array_push($params, $term, $term, $term, $term, $term);
}

$whereSql = implode(' AND ', $whereClauses);

// Count metrics
$activeCustodySql = "status = 'approved' AND LOWER(TRIM(type)) = 'found' AND custody_status NOT IN ('disposed', 'released') AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))";
$count60Plus = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE {$activeCustodySql} AND DATEDIFF(NOW(), COALESCE(received_at, created_at)) >= " . (int)$reviewDays)->fetchColumn();
$count90Plus = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE {$activeCustodySql} AND DATEDIFF(NOW(), COALESCE(received_at, created_at)) >= " . (int)$criticalDays)->fetchColumn();
$countTotalCustody = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE {$activeCustodySql}")->fetchColumn();
$countDisposed = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE LOWER(TRIM(type)) = 'found' AND status IN ('approved', 'hidden') AND (custody_status = 'disposed' OR disposition_status IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))")->fetchColumn();

$countQuery = "
    SELECT COUNT(*)
    FROM items
    JOIN users ON items.user_id = users.id
    WHERE $whereSql
";
$countStmt = $pdo->prepare($countQuery);
$countStmt->execute($params);
$totalMatching = (int)$countStmt->fetchColumn();

$perPage = 15;
$totalPages = max(1, (int)ceil($totalMatching / $perPage));
$page = max(1, (int)($_GET['page'] ?? 1));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

// Fetch records
$query = "
    SELECT items.*,
           DATEDIFF(NOW(), COALESCE(items.received_at, items.created_at)) AS days_in_custody,
           users.name AS reporter_name,
           users.student_id AS reporter_student_id,
           users.email AS reporter_email,
           disposer.name AS disposer_name
    FROM items
    JOIN users ON items.user_id = users.id
    LEFT JOIN users AS disposer ON items.disposed_by = disposer.id
    WHERE $whereSql
    ORDER BY COALESCE(items.received_at, items.created_at) ASC
    LIMIT " . (int)$perPage . " OFFSET " . (int)$offset . "
";
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Unclaimed Property - FindItBack';
$footerMode = 'none';
require __DIR__ . '/../includes/header.php';
?>

<div class="fib-page fib-page-wide admin-unclaimed-page">

    <div class="fib-print-letterhead">
        <img src="<?= BASE_URL ?>assets/images/ctu-logo.jpg" alt="CTU Seal" class="fib-print-letterhead-seal">
        <div class="fib-print-letterhead-text">
            <span>Cebu Technological University &middot; Daanbantayan Campus</span>
            <h2>SSG UNCLAIMED PROPERTY &amp; RETENTION REPORT</h2>
            <p><?= htmlspecialchars($custodyOfficeName) ?> &middot; FindItBack Registry &middot; Printed <?= date('F d, Y · h:i A') ?></p>
        </div>
        <img src="<?= BASE_URL ?>assets/images/ssg-logo.jpg" alt="Supreme Student Government Seal" class="fib-print-letterhead-seal">
    </div>

    <header class="fib-page-header fib-print-screen-only">
        <div>
            <span class="fib-eyebrow">SSG Custody Retention Management</span>
            <h1 class="fib-page-title">Unclaimed Property &amp; Custody Retention</h1>
            <p class="fib-page-subtitle">Review found items held in <?= htmlspecialchars($custodyOfficeName) ?> beyond the <?= $reviewDays ?>-day retention threshold and log long-term SSG custody or formal archive/disposal.</p>
        </div>

        <div class="fib-header-actions fib-no-print">
            <a href="<?= BASE_URL ?>help.php" target="_blank" class="fib-btn fib-btn-outline fib-btn-sm">
                <?= renderIcon('help', '', 14) ?> Retention Policy Guidelines
            </a>
            <a
                href="print_unclaimed.php?<?= htmlspecialchars(http_build_query(array_filter(['custody' => $custodyFilter, 'age' => $ageFilter, 'search' => $search], static fn($v) => $v !== '')), ENT_QUOTES, 'UTF-8') ?>"
                target="_blank"
                class="fib-btn fib-btn-primary fib-btn-sm"
            >
                <?= renderIcon('printer', '', 14) ?> Print Unclaimed Report
            </a>
        </div>
    </header>

    <?php if ($error !== ''): ?>
        <div class="fib-alert fib-alert-danger" role="alert">
            <?= renderIcon('alert', '', 18) ?>
            <div class="fib-alert-body"><?= htmlspecialchars($error) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($success !== ''): ?>
        <div class="fib-alert fib-alert-success" role="status">
            <?= renderIcon('check', '', 18) ?>
            <div class="fib-alert-body"><?= htmlspecialchars($success) ?></div>
        </div>
    <?php endif; ?>

    <section class="fib-stats-grid" aria-label="Retention Summary">
        <div class="fib-stat-card accent-warning">
            <div class="fib-stat-top">
                <span class="fib-stat-label"><?= $reviewDays ?>+ Days in Custody</span>
                <span style="color:var(--fib-warning-text); display:inline-flex;"><?= renderIcon('clock', '', 18) ?></span>
            </div>
            <div class="fib-stat-value" style="color:var(--fib-warning-text);"><?= $count60Plus ?></div>
            <div class="fib-stat-hint">Retention review required</div>
        </div>

        <div class="fib-stat-card accent-danger">
            <div class="fib-stat-top">
                <span class="fib-stat-label"><?= $criticalDays ?>+ Days Critical</span>
                <span style="color:var(--fib-danger-text); display:inline-flex;"><?= renderIcon('archive', '', 18) ?></span>
            </div>
            <div class="fib-stat-value" style="color:var(--fib-danger-text);"><?= $count90Plus ?></div>
            <div class="fib-stat-hint">Eligible for final disposition</div>
        </div>

        <div class="fib-stat-card">
            <div class="fib-stat-top">
                <span class="fib-stat-label">Active Found In Custody</span>
                <span style="color:var(--fib-primary); display:inline-flex;"><?= renderIcon('reports', '', 18) ?></span>
            </div>
            <div class="fib-stat-value"><?= $countTotalCustody ?></div>
            <div class="fib-stat-hint">Open approved found property</div>
        </div>

        <div class="fib-stat-card accent-neutral">
            <div class="fib-stat-top">
                <span class="fib-stat-label">Closed / Disposed Archive</span>
                <span style="color:var(--fib-muted); display:inline-flex;"><?= renderIcon('lock', '', 18) ?></span>
            </div>
            <div class="fib-stat-value" style="color:var(--fib-neutral-text);"><?= $countDisposed ?></div>
            <div class="fib-stat-hint">Hidden from public board</div>
        </div>
    </section>

    <div class="fib-toolbar fib-no-print">
        <form method="GET" action="unclaimed.php" class="fib-filter-form">
            <div class="fib-filter-group">
                <label for="custody" class="fib-label">Custody Queue</label>
                <select id="custody" name="custody" class="fib-select">
                    <option value="active" <?= $custodyFilter === 'active' ? 'selected' : '' ?>>Active Unclaimed Custody</option>
                    <option value="disposed" <?= $custodyFilter === 'disposed' ? 'selected' : '' ?>>Closed / Disposed Archive</option>
                    <option value="all" <?= $custodyFilter === 'all' ? 'selected' : '' ?>>All Custody Records</option>
                </select>
            </div>

            <div class="fib-filter-group">
                <label for="age" class="fib-label">Holding Period Threshold</label>
                <select id="age" name="age" class="fib-select">
                    <option value="60" <?= $ageFilter === '60' ? 'selected' : '' ?>><?= $reviewDays ?>+ Days (Retention Review Triggered)</option>
                    <option value="90" <?= $ageFilter === '90' ? 'selected' : '' ?>><?= $criticalDays ?>+ Days (Extended Holding / Final Disposition)</option>
                    <option value="30" <?= $ageFilter === '30' ? 'selected' : '' ?>>30 - <?= max(30, $reviewDays - 1) ?> Days (Approaching Threshold)</option>
                    <option value="all" <?= $ageFilter === 'all' ? 'selected' : '' ?>>All Holding Periods</option>
                </select>
            </div>

            <div class="fib-filter-group-grow">
                <label for="search" class="fib-label">Property Category / Keyword</label>
                <input type="text" id="search" name="search" class="fib-input" value="<?= htmlspecialchars($search) ?>" placeholder="Search title, location, finder...">
            </div>

            <div class="fib-filter-actions">
                <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                    Filter Records
                </button>
                <?php if ($ageFilter !== '60' || $custodyFilter !== 'active' || $search !== ''): ?>
                    <a href="unclaimed.php" class="fib-btn fib-btn-soft fib-btn-sm">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <section class="fib-card">
        <div class="fib-card-header">
            <div>
                <h2 class="fib-card-title">
                    Unclaimed Property Custody Roster (<?= count($items) ?> of <?= $totalMatching ?> Records)
                </h2>
                <p class="fib-card-subtitle">Approved found property held on campus.</p>
            </div>
        </div>

        <?php if (empty($items)): ?>
            <div class="fib-empty">
                <div class="fib-empty-icon"><?= renderIcon('check', '', 24) ?></div>
                <h3>No Items Exceed Current Holding Threshold</h3>
                <p style="margin-bottom:0;">All active found items in campus custody are within their standard retention window or match no active filter.</p>
            </div>
        <?php else: ?>
            <div class="fib-table-wrap">
                <table class="fib-table" style="min-width:960px;">
                    <thead>
                        <tr>
                            <th>Item / Photo</th>
                            <th>Category &amp; Landmark</th>
                            <th>Custody Duration</th>
                            <th>Finder / Submitter</th>
                            <th>Current Disposition &amp; Notes</th>
                            <th style="text-align:right;">Administrative Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item):
                            $days = (int)$item['days_in_custody'];
                            $isCritical = $days >= $criticalDays;
                            $img = !empty($item['image']) ? $item['image'] : (!empty($item['image_path']) ? $item['image_path'] : '');
                            $thumbUrl = !empty($img) ? BASE_URL . ltrim((string)$img, '/') : '';
                            $dispKey = (string)($item['disposition_status'] ?? '');
                            $dispLabel = $dispositionOptions[$dispKey] ?? '';
                            $isClosedDisposition = in_array($dispKey, $closedDispositionKeys, true);
                        ?>
                            <tr>
                                <td>
                                    <div style="display:flex; gap:12px; align-items:center;">
                                        <?php if ($thumbUrl !== ''): ?>
                                            <img src="<?= htmlspecialchars($thumbUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($item['title']) ?>" class="fib-table-thumb">
                                        <?php else: ?>
                                            <div class="fib-table-thumb-placeholder">
                                                <?= renderIcon('image-placeholder', '', 20) ?>
                                            </div>
                                        <?php endif; ?>
                                        <div>
                                            <a href="<?= BASE_URL ?>item.php?id=<?= (int)$item['id'] ?>" target="_blank" style="font-weight:700; color:var(--fib-ink); font-size:13.5px; display:block;">
                                                <?= htmlspecialchars($item['title']) ?>
                                            </a>
                                            <span style="font-size:11px; color:var(--fib-muted);">ID #<?= (int)$item['id'] ?> &bull; Logged <?= date('M d, Y', strtotime($item['created_at'])) ?></span>
                                        </div>
                                    </div>
                                </td>

                                <td>
                                    <span class="fib-badge fib-badge-primary" style="margin-bottom:5px;">
                                        <?= htmlspecialchars($item['category']) ?>
                                    </span>
                                    <div style="color:var(--fib-muted); font-size:12px; display:flex; align-items:center; gap:4px;">
                                        <?= renderIcon('location', '', 12) ?> <?= htmlspecialchars($item['location'] ?: 'Campus Grounds') ?>
                                    </div>
                                    <?php if (!empty($item['storage_location'])): ?>
                                        <div style="margin-top:4px; font-size:11px; color:var(--fib-primary-strong); font-weight:600;">
                                            Storage: <?= htmlspecialchars($item['storage_location']) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <span class="fib-badge <?= $isCritical ? 'fib-badge-danger' : 'fib-badge-warning' ?>">
                                        <?= $days ?> Days in Custody
                                    </span>
                                    <div style="font-size:11px; color:var(--fib-muted); margin-top:4px;">
                                        <?= $isCritical ? 'Eligible for SSG archive / disposal' : "{$reviewDays}+ days retention alert" ?>
                                    </div>
                                </td>

                                <td>
                                    <strong style="color:var(--fib-ink); display:block; font-size:13px;"><?= htmlspecialchars($item['finder_name'] ?: $item['reporter_name']) ?></strong>
                                    <span style="color:var(--fib-muted); font-size:11.5px;"><?= htmlspecialchars($item['finder_id_number'] ?: ($item['reporter_student_id'] ?: 'No Student ID')) ?></span>
                                </td>

                                <td style="max-width:280px;">
                                    <?php if ($dispLabel !== ''): ?>
                                        <span class="fib-badge <?= $isClosedDisposition ? 'fib-badge-neutral' : 'fib-badge-primary' ?>" style="margin-bottom:6px;">
                                            <?= htmlspecialchars($dispLabel) ?>
                                        </span>
                                        <?php if (!empty($item['disposed_at'])): ?>
                                            <div style="font-size:11px; color:var(--fib-muted); margin-bottom:4px;">
                                                Logged: <?= date('M d, Y g:i A', strtotime($item['disposed_at'])) ?>
                                                <?= !empty($item['disposer_name']) ? ' by <strong>' . htmlspecialchars($item['disposer_name']) . '</strong>' : '' ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if (!empty($item['disposition_notes'])): ?>
                                        <div class="fib-subpanel" style="padding:7px 9px; font-size:11px; color:var(--fib-text); white-space:pre-wrap; max-height:80px; overflow-y:auto; font-family:monospace; line-height:1.4;">
                                            <?= htmlspecialchars($item['disposition_notes']) ?>
                                        </div>
                                    <?php elseif ($dispLabel === ''): ?>
                                        <span style="color:var(--fib-muted); font-size:12px; font-style:italic;">No disposition logged yet</span>
                                    <?php endif; ?>
                                </td>

                                <td class="fib-no-print" style="text-align:right;">
                                    <div style="display:flex; gap:6px; justify-content:flex-end; flex-wrap:wrap; align-items:center;">
                                        <a href="print_intake.php?item_id=<?= (int)$item['id'] ?>" target="_blank" class="fib-btn fib-btn-soft fib-btn-xs" title="Print Intake Turnover Slip">
                                            <?= renderIcon('printer', '', 12) ?> Intake Slip
                                        </a>

                                        <?php if (!$isClosedDisposition): ?>
                                            <form method="POST" action="unclaimed.php" style="margin:0; display:inline;" data-confirm-message="Send an official in-app retention notice to this submitter?">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="notify_submitter">
                                                <input type="hidden" name="item_id" value="<?= (int)$item['id'] ?>">
                                                <button type="submit" class="fib-btn fib-btn-warning fib-btn-xs" title="Dispatch in-app retention notification">
                                                    <?= renderIcon('bell', '', 12) ?> Send Notice
                                                </button>
                                            </form>

                                            <a href="claims.php?item_id=<?= (int)$item['id'] ?>" class="fib-btn fib-btn-outline fib-btn-xs">
                                                Claims Queue
                                            </a>

                                            <button type="button" class="fib-btn fib-btn-primary fib-btn-xs btn-log-disposition" data-item-id="<?= (int)$item['id'] ?>" data-item-title="<?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>" onclick="openDispositionModalFromBtn(this)" title="Update Administrative Disposition">
                                                Log Disposition
                                            </button>
                                        <?php elseif (isAdmin()): ?>
                                            <details class="fib-details-box" style="text-align:left; min-width:210px;">
                                                <summary class="fib-btn fib-btn-outline fib-btn-xs" style="list-style:none;">
                                                    Reopen to Custody...
                                                </summary>
                                                <form method="POST" action="unclaimed.php?custody=disposed" class="fib-details-panel" data-confirm-message="Reopen closed item #<?= (int)$item['id'] ?> back into internal SSG custody?">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="reopen_disposed">
                                                    <input type="hidden" name="item_id" value="<?= (int)$item['id'] ?>">
                                                    <input
                                                        type="text"
                                                        name="disposition_notes"
                                                        class="fib-input"
                                                        style="padding:6px 8px; font-size:12px;"
                                                        placeholder="Reason for reopening..."
                                                        aria-label="Reason for reopening closed item #<?= (int)$item['id'] ?>"
                                                        minlength="5"
                                                        maxlength="500"
                                                        required
                                                    >
                                                    <label style="display:flex; align-items:flex-start; gap:6px; font-size:11px; color:var(--fib-ink); cursor:pointer; line-height:1.35;">
                                                        <input type="checkbox" name="confirm_reopen" value="1" required style="margin-top:2px;">
                                                        <span>Confirm reopening Item #<?= (int)$item['id'] ?> into internal custody.</span>
                                                    </label>
                                                    <button type="submit" class="fib-btn fib-btn-primary fib-btn-xs">
                                                        Confirm Reopen
                                                    </button>
                                                </form>
                                            </details>
                                        <?php else: ?>
                                            <span style="font-size:11.5px; color:var(--fib-muted); font-weight:600;">
                                                Closed (Admin reopen only)
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($totalPages > 1): ?>
                <?php
                $unclaimedQueryBase = array_filter([
                    'custody' => $custodyFilter,
                    'age' => $ageFilter,
                    'search' => $search,
                ], fn($v) => $v !== '');
                ?>
                <div class="fib-pagination" style="padding:14px 22px; border-top:1px solid var(--fib-border); margin-top:0;">
                    <span class="fib-page-info">Showing <?= count($items) ?> of <?= $totalMatching ?> record(s) &middot; Page <?= $page ?> of <?= $totalPages ?></span>
                    <div class="fib-page-links">
                        <?php if ($page > 1): ?>
                            <a class="fib-page-btn" href="unclaimed.php?<?= htmlspecialchars(http_build_query($unclaimedQueryBase + ['page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>">&larr; Prev</a>
                        <?php else: ?>
                            <span class="fib-page-btn disabled">&larr; Prev</span>
                        <?php endif; ?>
                        <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                            <a class="fib-page-btn <?= $p === $page ? 'active' : '' ?>" href="unclaimed.php?<?= htmlspecialchars(http_build_query($unclaimedQueryBase + ['page' => $p]), ENT_QUOTES, 'UTF-8') ?>"><?= $p ?></a>
                        <?php endfor; ?>
                        <?php if ($page < $totalPages): ?>
                            <a class="fib-page-btn" href="unclaimed.php?<?= htmlspecialchars(http_build_query($unclaimedQueryBase + ['page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>">Next &rarr;</a>
                        <?php else: ?>
                            <span class="fib-page-btn disabled">Next &rarr;</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>

<!-- DISPOSITION UPDATE MODAL -->
<div id="dispositionModal" class="fib-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="modalTitleHeading">
    <div class="fib-modal">
        <h3 id="modalTitleHeading" class="fib-card-title" style="margin-bottom:4px;">Log Retention Disposition</h3>
        <p id="modalItemTitle" style="margin:0 0 18px; font-size:13px; color:var(--fib-muted);"></p>

        <form method="POST" action="unclaimed.php" class="fib-form-stack">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_disposition">
            <input type="hidden" name="item_id" id="modalItemId" value="">

            <div>
                <label for="disposition" class="fib-label">Disposition Status <span class="fib-req">*</span></label>
                <select id="disposition" name="disposition" required class="fib-select">
                    <option value="vault_custody">SSG Custody Locker &mdash; Extended Holding</option>
                    <option value="contact_attempted">Owner Outreach Attempted (Awaiting Claim)</option>
                    <option value="archived_unclaimed">SSG Archive &mdash; Extended Unclaimed Retention (Close Listing)</option>
                    <option value="transferred_osas">SSG Archive &mdash; Legacy Long-Term Turnover (Close Listing)</option>
                    <option value="donated">Approved for Student Welfare / Campus Donation &mdash; Close Listing</option>
                    <option value="decommissioned">Lawfully Decommissioned / Recycled &mdash; Close Listing</option>
                </select>
            </div>

            <div>
                <label for="disposition_notes" class="fib-label">Administrative Notes &amp; Storage Reference</label>
                <textarea id="disposition_notes" name="disposition_notes" rows="3" class="fib-textarea" placeholder="e.g. SSG Locker Shelf B, verified no claimant after notice period."></textarea>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:4px;">
                <button type="button" onclick="closeDispositionModal()" class="fib-btn fib-btn-outline fib-btn-sm">
                    Cancel
                </button>
                <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                    Save Record
                </button>
            </div>
        </form>
    </div>
</div>

<script>
var lastDispositionTrigger = null;

function openDispositionModalFromBtn(btn) {
    lastDispositionTrigger = btn || document.activeElement;
    var id = btn.getAttribute('data-item-id');
    var title = btn.getAttribute('data-item-title');
    document.getElementById('modalItemId').value = id;
    document.getElementById('modalItemTitle').textContent = 'Item: ' + title + ' (ID #' + id + ')';
    var modal = document.getElementById('dispositionModal');
    if (modal) {
        modal.style.display = 'flex';
        document.body.classList.add('modal-open');
        var selectEl = document.getElementById('disposition');
        if (selectEl) {
            selectEl.focus();
        }
    }
}

function closeDispositionModal() {
    var modal = document.getElementById('dispositionModal');
    if (modal && modal.style.display === 'flex') {
        modal.style.display = 'none';
        document.body.classList.remove('modal-open');
        if (lastDispositionTrigger && typeof lastDispositionTrigger.focus === 'function') {
            lastDispositionTrigger.focus();
        }
    }
}

document.getElementById('dispositionModal')?.addEventListener('click', function (e) {
    if (e.target === this) closeDispositionModal();
});
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeDispositionModal();
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
