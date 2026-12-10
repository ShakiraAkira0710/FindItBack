<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';
require_once __DIR__ . '/../includes/print_helpers.php';

requireCustodian();

$custodyOfficeName = getSystemSetting($pdo, 'custody_office_name', 'Supreme Student Government (SSG) Office');

$rawCustody = strtolower(trim((string)($_GET['custody_status'] ?? '')));
$allowedCustody = ['in_custody', 'published', 'ready_for_release', 'released', 'disposed'];
$filterCustody = in_array($rawCustody, $allowedCustody, true) ? $rawCustody : '';
$search = trim((string)($_GET['search'] ?? ''));
$dateRange = parsePrintDateRange($_GET['date_from'] ?? '', $_GET['date_to'] ?? '');

$whereClauses = [
    "LOWER(TRIM(items.type)) = 'found'",
    "(items.received_at IS NOT NULL OR items.custody_status != 'none' OR items.released_at IS NOT NULL OR items.disposed_at IS NOT NULL)",
];
$params = [];

if ($filterCustody !== '') {
    $whereClauses[] = "items.custody_status = ?";
    $params[] = $filterCustody;
}

if ($dateRange['from'] !== '') {
    $whereClauses[] = "DATE(COALESCE(items.received_at, items.created_at)) >= ?";
    $params[] = $dateRange['from'];
}

if ($dateRange['to'] !== '') {
    $whereClauses[] = "DATE(COALESCE(items.received_at, items.created_at)) <= ?";
    $params[] = $dateRange['to'];
}

if ($search !== '') {
    $whereClauses[] = "(items.title LIKE ? ESCAPE '!' OR items.category LIKE ? ESCAPE '!' OR COALESCE(items.storage_location, '') LIKE ? ESCAPE '!' OR COALESCE(items.finder_name, '') LIKE ? ESCAPE '!' OR CAST(items.id AS CHAR) = ?)";
    $term = '%' . escapeLike($search) . '%';
    array_push($params, $term, $term, $term, $term, $search);
}

$sql = "
    SELECT items.id, items.title, items.category, items.location, items.storage_location,
           items.custody_status, items.disposition_status, items.finder_name,
           items.received_at, items.published_at, items.released_at, items.released_to,
           items.disposed_at, items.internal_notes, items.release_notes, items.disposition_notes,
           items.created_at,
           rec.name AS receiver_name,
           pub.name AS publisher_name,
           rel.name AS releaser_name,
           disp.name AS disposer_name
    FROM items
    LEFT JOIN users AS rec ON items.received_by = rec.id
    LEFT JOIN users AS pub ON items.published_by = pub.id
    LEFT JOIN users AS rel ON items.released_by = rel.id
    LEFT JOIN users AS disp ON items.disposed_by = disp.id
    WHERE " . implode(' AND ', $whereClauses) . "
    ORDER BY COALESCE(items.received_at, items.created_at) DESC, items.id DESC
    LIMIT 500
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

$scopeParts = [];
if ($filterCustody !== '') {
    $scopeParts[] = 'Custody: ' . strtoupper(str_replace('_', ' ', $filterCustody));
}
if ($dateRange['from'] !== '' || $dateRange['to'] !== '') {
    $scopeParts[] = 'Period: ' . ($dateRange['from'] ?: 'Start') . ' to ' . ($dateRange['to'] ?: 'Present');
}
if ($search !== '') {
    $scopeParts[] = 'Search: "' . $search . '"';
}
$scopeSummary = !empty($scopeParts) ? implode(' · ', $scopeParts) : 'All Physical Custody Records';

$reportRef = 'CTU-DB-CLOG-' . date('Ymd-His');
$printDate = date('F d, Y · h:i A');
$preparedBy = currentUserName();
$preparedRole = isSsg() ? ($_SESSION['ssg_designation'] ?: 'SSG Property Custodian') : 'System Administrator';

logAudit($pdo, currentUserId(), 'print_custody_log', 'system', 0, "Viewed/printed Physical Custody Log {$reportRef} ({$scopeSummary})");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Physical Custody Log - <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?> - FindItBack</title>
    <?= renderPrintStyles('landscape') ?>
</head>
<body>

    <?= renderPrintActionsBar(BASE_URL . 'admin/reports.php', 'Printable Reports', 'Print Custody Log') ?>

    <div class="sheet">
        <?= renderPrintLetterhead('SSG PHYSICAL CUSTODY LOG', $custodyOfficeName) ?>

        <div class="meta-bar">
            <div><strong>Log Ref:</strong> <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Scope:</strong> <?= htmlspecialchars($scopeSummary, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Generated:</strong> <?= htmlspecialchars($printDate, ENT_QUOTES, 'UTF-8') ?></div>
        </div>

        <div class="table-wrap">
            <table class="report-table">
                <thead>
                    <tr>
                        <th style="width:6%;">Ref #</th>
                        <th style="width:17%;">Item &amp; Category</th>
                        <th style="width:12%;">Intake Date &amp; Officer</th>
                        <th style="width:13%;">Surrenderer &amp; Bin</th>
                        <th style="width:11%;">Current State</th>
                        <th style="width:23%;">Custody Milestones</th>
                        <th style="width:18%;">Custody Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                        <tr>
                            <td colspan="7" style="text-align:center; padding:18px; color:#64748b;">
                                No physical custody log entries match the selected filters.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($logs as $row): ?>
                            <?php
                            $milestones = [];
                            if (!empty($row['published_at'])) {
                                $milestones[] = 'Published ' . date('M d, Y', strtotime($row['published_at'])) . (!empty($row['publisher_name']) ? ' (' . $row['publisher_name'] . ')' : '');
                            }
                            if (!empty($row['released_at'])) {
                                $milestones[] = 'Released ' . date('M d, Y h:i A', strtotime($row['released_at'])) . (!empty($row['released_to']) ? ' to ' . $row['released_to'] : '') . (!empty($row['releaser_name']) ? ' by ' . $row['releaser_name'] : '');
                            }
                            if (!empty($row['disposed_at'])) {
                                $milestones[] = 'Disposition logged ' . date('M d, Y', strtotime($row['disposed_at'])) . (!empty($row['disposer_name']) ? ' (' . $row['disposer_name'] . ')' : '');
                            }
                            $remark = trim((string)($row['release_notes'] ?? ''))
                                ?: (trim((string)($row['disposition_notes'] ?? ''))
                                ?: trim((string)($row['internal_notes'] ?? '')));
                            ?>
                            <tr>
                                <td><strong>#<?= (int)$row['id'] ?></strong></td>
                                <td>
                                    <strong><?= htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                                    <span style="color:#64748b;"><?= htmlspecialchars($row['category'], ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td>
                                    <?= !empty($row['received_at']) ? date('M d, Y h:i A', strtotime($row['received_at'])) : 'Not Recorded' ?><br>
                                    <span style="color:#475569;"><?= htmlspecialchars($row['receiver_name'] ?: 'Officer Not Recorded', ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td>
                                    <?= htmlspecialchars($row['finder_name'] ?: 'Not Recorded', ENT_QUOTES, 'UTF-8') ?><br>
                                    <span style="color:#475569;">Bin: <?= htmlspecialchars($row['storage_location'] ?: '—', ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td>
                                    <strong><?= htmlspecialchars(strtoupper(str_replace('_', ' ', $row['custody_status'] ?: 'none')), ENT_QUOTES, 'UTF-8') ?></strong>
                                    <?php if (!empty($row['disposition_status'])): ?>
                                        <br><span style="color:#475569;"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $row['disposition_status'])), ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?= !empty($milestones) ? htmlspecialchars(implode(' · ', $milestones), ENT_QUOTES, 'UTF-8') : 'In custody intake stage' ?></td>
                                <td><?= htmlspecialchars(condensePrintText($remark, 120), ENT_QUOTES, 'UTF-8') ?></td>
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

        <?= renderPrintFooter($reportRef, 'Official SSG Physical Custody Register') ?>
    </div>

</body>
</html>
