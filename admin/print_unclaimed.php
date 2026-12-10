<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';
require_once __DIR__ . '/../includes/print_helpers.php';

requireCustodian();

$sysSettings = getSystemSettings($pdo);
$reviewDays = max(1, (int)($sysSettings['unclaimed_review_days'] ?? 60));
$criticalDays = max($reviewDays + 1, (int)($sysSettings['unclaimed_critical_days'] ?? 90));
$custodyOfficeName = $sysSettings['custody_office_name'] ?? 'Supreme Student Government (SSG) Office';

$rawAge = strtolower(trim((string)($_GET['age'] ?? '60')));
$ageFilter = in_array($rawAge, ['all', '30', '60', '90'], true) ? $rawAge : '60';

$rawCustody = strtolower(trim((string)($_GET['custody'] ?? 'active')));
$custodyFilter = in_array($rawCustody, ['active', 'disposed', 'all'], true) ? $rawCustody : 'active';

$search = trim((string)($_GET['search'] ?? ''));

$whereClauses = [
    "LOWER(TRIM(items.type)) = 'found'",
    "items.status != 'returned'",
    "items.custody_status != 'released'",
];
$params = [];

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
    $whereClauses[] = "(items.title LIKE ? ESCAPE '!' OR items.location LIKE ? ESCAPE '!' OR items.category LIKE ? ESCAPE '!' OR COALESCE(items.storage_location, '') LIKE ? ESCAPE '!' OR CAST(items.id AS CHAR) = ?)";
    $term = '%' . escapeLike($search) . '%';
    array_push($params, $term, $term, $term, $term, $search);
}

$sql = "
    SELECT items.id, items.title, items.category, items.location, items.storage_location,
           items.status, items.custody_status, items.disposition_status,
           items.disposition_notes, items.internal_notes, items.review_notes,
           items.received_at, items.created_at, items.updated_at,
           DATEDIFF(NOW(), COALESCE(items.received_at, items.created_at)) AS days_unclaimed
    FROM items
    WHERE " . implode(' AND ', $whereClauses) . "
    ORDER BY COALESCE(items.received_at, items.created_at) ASC, items.id ASC
    LIMIT 500
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch last recorded audit action per item cleanly
$lastActionByItem = [];
if (!empty($items)) {
    $ids = array_values(array_map(static fn($r) => (int)$r['id'], $items));
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $aStmt = $pdo->prepare("
        SELECT audit_logs.entity_id, audit_logs.action, audit_logs.details, audit_logs.created_at,
               users.name AS actor_name
        FROM audit_logs
        LEFT JOIN users ON audit_logs.actor_user_id = users.id
        WHERE audit_logs.entity_type = 'item'
          AND audit_logs.entity_id IN ({$ph})
        ORDER BY audit_logs.created_at DESC, audit_logs.id DESC
    ");
    $aStmt->execute($ids);
    foreach ($aStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
        $eid = (int)$ar['entity_id'];
        if (!isset($lastActionByItem[$eid])) {
            $lastActionByItem[$eid] = $ar;
        }
    }
}

$ageLabels = [
    '60'  => "{$reviewDays}+ Days Unclaimed",
    '90'  => "{$criticalDays}+ Days Extended Holding",
    '30'  => "30–" . max(30, $reviewDays - 1) . " Days Approaching Threshold",
    'all' => 'All Active Custody Holding Periods',
];
$custodyLabels = [
    'active'   => 'Active Unclaimed Custody',
    'disposed' => 'Closed / Disposed Archive',
    'all'      => 'All Custody Queues',
];
$scopeParts = [
    $custodyLabels[$custodyFilter] ?? 'Active Unclaimed Custody',
    $ageLabels[$ageFilter] ?? '',
];
if ($search !== '') {
    $scopeParts[] = 'Search: "' . $search . '"';
}
$scopeSummary = implode(' · ', array_filter($scopeParts));

$reportRef = 'CTU-DB-UNC-' . date('Ymd-His');
$printDate = date('F d, Y · h:i A');
$preparedBy = currentUserName();
$preparedRole = isSsg() ? ($_SESSION['ssg_designation'] ?: 'SSG Property Custodian') : 'System Administrator';

logAudit($pdo, currentUserId(), 'print_unclaimed_report', 'system', 0, "Viewed/printed Unclaimed Items Report {$reportRef} ({$scopeSummary})");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Unclaimed Items Report - <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?> - FindItBack</title>
    <?= renderPrintStyles('landscape') ?>
</head>
<body>

    <?= renderPrintActionsBar(BASE_URL . 'admin/unclaimed.php', 'Back to Unclaimed Queue', 'Print Unclaimed Report') ?>

    <div class="sheet">
        <?= renderPrintLetterhead('SSG UNCLAIMED ITEMS REPORT', $custodyOfficeName) ?>

        <div class="meta-bar">
            <div><strong>Report Ref:</strong> <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Scope:</strong> <?= htmlspecialchars($scopeSummary, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Generated:</strong> <?= htmlspecialchars($printDate, ENT_QUOTES, 'UTF-8') ?></div>
        </div>

        <div class="table-wrap">
            <table class="report-table">
                <thead>
                    <tr>
                        <th style="width:6%;">Ref #</th>
                        <th style="width:17%;">Item &amp; Category</th>
                        <th style="width:13%;">Date Received</th>
                        <th style="width:10%;">Days Unclaimed</th>
                        <th style="width:10%;">Listing Status</th>
                        <th style="width:12%;">Custody Status</th>
                        <th style="width:16%;">Last Recorded Action</th>
                        <th style="width:16%;">Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($items)): ?>
                        <tr>
                            <td colspan="8" style="text-align:center; padding:18px; color:#64748b;">
                                No found items match the unclaimed custody criteria (<?= htmlspecialchars($scopeSummary, ENT_QUOTES, 'UTF-8') ?>).
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($items as $r): ?>
                            <?php
                            $id = (int)$r['id'];
                            $days = max(0, (int)$r['days_unclaimed']);
                            $hasReceivedAt = !empty($r['received_at']);
                            $lastAct = $lastActionByItem[$id] ?? null;
                            $dispNote = trim((string)($r['disposition_notes'] ?? ''))
                                ?: (trim((string)($r['internal_notes'] ?? ''))
                                ?: trim((string)($r['review_notes'] ?? '')));
                            ?>
                            <tr>
                                <td><strong>#<?= $id ?></strong></td>
                                <td>
                                    <strong><?= htmlspecialchars($r['title'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                                    <span style="color:#64748b;"><?= htmlspecialchars($r['category'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php if (!empty($r['storage_location'])): ?>
                                        <br><span style="color:#475569;">Bin: <?= htmlspecialchars($r['storage_location'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($hasReceivedAt): ?>
                                        <?= date('M d, Y', strtotime($r['received_at'])) ?>
                                    <?php else: ?>
                                        <span>Not Recorded</span><br>
                                        <span style="color:#64748b; font-size:9.5px;">Rpt: <?= date('M d, Y', strtotime($r['created_at'])) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= $days ?> day(s)</strong><br>
                                    <span style="color:#64748b; font-size:9.5px;"><?= $hasReceivedAt ? 'From intake' : 'From report' ?></span>
                                </td>
                                <td><?= htmlspecialchars(ucwords(str_replace('_', ' ', $r['status'])), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <strong><?= htmlspecialchars(strtoupper(str_replace('_', ' ', $r['custody_status'] ?: 'none')), ENT_QUOTES, 'UTF-8') ?></strong>
                                    <?php if (!empty($r['disposition_status'])): ?>
                                        <br><span style="color:#475569;"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $r['disposition_status'])), ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($lastAct): ?>
                                        <strong><?= htmlspecialchars(ucwords(str_replace('_', ' ', $lastAct['action'])), ENT_QUOTES, 'UTF-8') ?></strong><br>
                                        <span style="color:#64748b; font-size:9.5px;">
                                            <?= date('M d, Y h:i A', strtotime($lastAct['created_at'])) ?>
                                            <?= !empty($lastAct['actor_name']) ? ' · ' . htmlspecialchars($lastAct['actor_name'], ENT_QUOTES, 'UTF-8') : '' ?>
                                        </span>
                                    <?php else: ?>
                                        <span style="color:#64748b;">Updated <?= date('M d, Y', strtotime($r['updated_at'])) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars(condensePrintText($dispNote, 110), ENT_QUOTES, 'UTF-8') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="sig-footer">
            <div class="sig-box">
                <div class="sig-line"><?= htmlspecialchars($preparedBy, ENT_QUOTES, 'UTF-8') ?></div>
                <div class="sig-role">
                    Prepared By &middot; <?= htmlspecialchars($preparedRole, ENT_QUOTES, 'UTF-8') ?><br>
                    <?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>
        </div>

        <?= renderPrintFooter($reportRef, 'Official SSG Unclaimed Custody Review Record') ?>
    </div>

</body>
</html>
