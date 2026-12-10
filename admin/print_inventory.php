<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';
require_once __DIR__ . '/../includes/print_helpers.php';

requireCustodian();

$custodyOfficeName = getSystemSetting($pdo, 'custody_office_name', 'Supreme Student Government (SSG) Office');

$filterStatus = trim((string)($_GET['status'] ?? ''));
$filterType = trim((string)($_GET['type'] ?? ''));
$filterCustody = trim((string)($_GET['custody_status'] ?? ''));
$search = trim((string)($_GET['search'] ?? ''));
$dateRange = parsePrintDateRange($_GET['date_from'] ?? '', $_GET['date_to'] ?? '');

$sql = "SELECT items.id, items.title, items.type, items.category, items.location,
               items.item_date, items.status, items.custody_status, items.disposition_status,
               items.storage_location, items.received_at, items.published_at,
               items.released_at, items.internal_notes, items.review_notes,
               items.release_notes, items.disposition_notes, items.created_at
        FROM items
        WHERE 1=1";
$params = [];

if ($filterStatus !== '') {
    $sql .= " AND items.status = ?";
    $params[] = $filterStatus;
}

if ($filterType !== '') {
    $sql .= " AND LOWER(items.type) = ?";
    $params[] = strtolower($filterType);
}

if ($filterCustody !== '') {
    $sql .= " AND items.custody_status = ?";
    $params[] = $filterCustody;
}

if ($dateRange['from'] !== '') {
    $sql .= " AND DATE(COALESCE(items.received_at, items.created_at)) >= ?";
    $params[] = $dateRange['from'];
}

if ($dateRange['to'] !== '') {
    $sql .= " AND DATE(COALESCE(items.received_at, items.created_at)) <= ?";
    $params[] = $dateRange['to'];
}

if ($search !== '') {
    $sql .= " AND (items.title LIKE ? ESCAPE '!' OR items.category LIKE ? ESCAPE '!' OR items.location LIKE ? ESCAPE '!' OR COALESCE(items.storage_location, '') LIKE ? ESCAPE '!' OR CAST(items.id AS CHAR) = ?)";
    $term = '%' . escapeLike($search) . '%';
    array_push($params, $term, $term, $term, $term, $search);
}

$sql .= " ORDER BY COALESCE(items.received_at, items.created_at) DESC, items.id DESC LIMIT 500";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

$activeFilters = [];
if ($filterType !== '') $activeFilters[] = 'Classification: ' . ucfirst($filterType);
if ($filterStatus !== '') $activeFilters[] = 'Listing Status: ' . ucwords(str_replace('_', ' ', $filterStatus));
if ($filterCustody !== '') $activeFilters[] = 'Custody: ' . strtoupper(str_replace('_', ' ', $filterCustody));
if ($dateRange['from'] !== '' || $dateRange['to'] !== '') {
    $activeFilters[] = 'Period: ' . ($dateRange['from'] ?: 'Start') . ' to ' . ($dateRange['to'] ?: 'Present');
}
if ($search !== '') $activeFilters[] = 'Search: "' . $search . '"';
$filterSummary = !empty($activeFilters) ? implode(' · ', $activeFilters) : 'All Registry Records';

$printDate = date('F d, Y · h:i A');
$preparedBy = currentUserName();
$preparedRole = isSsg() ? ($_SESSION['ssg_designation'] ?: 'SSG Property Custodian') : 'System Administrator';
$reportRef = 'CTU-DB-INV-' . date('Ymd-His');

logAudit($pdo, currentUserId(), 'print_inventory_report', 'system', 0, "Viewed/printed SSG Inventory Report {$reportRef} ({$filterSummary})");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SSG Inventory Report - <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?> - FindItBack</title>
    <?= renderPrintStyles('landscape') ?>
</head>
<body>

    <?= renderPrintActionsBar(BASE_URL . 'admin/reports.php', 'Printable Reports', 'Print Inventory Report') ?>

    <div class="sheet">
        <?= renderPrintLetterhead('SSG PROPERTY INVENTORY REPORT', $custodyOfficeName) ?>

        <div class="meta-bar">
            <div><strong>Report Ref:</strong> <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Period / Filters:</strong> <?= htmlspecialchars($filterSummary, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Generated:</strong> <?= htmlspecialchars($printDate, ENT_QUOTES, 'UTF-8') ?></div>
        </div>

        <div class="table-wrap">
            <table class="report-table">
                <thead>
                    <tr>
                        <th style="width:6%;">Ref #</th>
                        <th style="width:19%;">Item &amp; Category</th>
                        <th style="width:9%;">Type</th>
                        <th style="width:14%;">Reported / Received</th>
                        <th style="width:15%;">Location &amp; Storage</th>
                        <th style="width:10%;">Listing Status</th>
                        <th style="width:11%;">Physical Custody</th>
                        <th style="width:16%;">Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($items)): ?>
                        <tr>
                            <td colspan="8" style="text-align:center; padding:18px; color:#64748b;">
                                No inventory records match the selected filters.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($items as $r): ?>
                            <?php
                            $cStat = strtolower((string)($r['custody_status'] ?? 'none'));
                            $dispStat = trim((string)($r['disposition_status'] ?? ''));
                            $custodyLabel = ($cStat !== '' && $cStat !== 'none')
                                ? strtoupper(str_replace('_', ' ', $cStat))
                                : 'NOT IN CUSTODY';
                            $remarkSource = trim((string)($r['release_notes'] ?? ''))
                                ?: (trim((string)($r['disposition_notes'] ?? ''))
                                ?: (trim((string)($r['internal_notes'] ?? ''))
                                ?: trim((string)($r['review_notes'] ?? ''))));
                            ?>
                            <tr>
                                <td><strong>#<?= (int)$r['id'] ?></strong></td>
                                <td>
                                    <strong><?= htmlspecialchars($r['title'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                                    <span style="color:#64748b;"><?= htmlspecialchars($r['category'], ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td>
                                    <span class="badge <?= strtolower($r['type']) === 'found' ? 'badge-navy' : 'badge-gold' ?>">
                                        <?= strtoupper(htmlspecialchars($r['type'], ENT_QUOTES, 'UTF-8')) ?>
                                    </span>
                                </td>
                                <td>
                                    <span>Rpt: <?= date('M d, Y', strtotime($r['created_at'])) ?></span><br>
                                    <span style="color:#475569;">
                                        <?= !empty($r['received_at']) ? 'Rcvd: ' . date('M d, Y', strtotime($r['received_at'])) : 'Rcvd: Not Recorded' ?>
                                    </span>
                                </td>
                                <td>
                                    <span><?= htmlspecialchars($r['location'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php if (!empty($r['storage_location'])): ?>
                                        <br><span style="color:#475569;">Bin: <?= htmlspecialchars($r['storage_location'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars(ucwords(str_replace('_', ' ', $r['status'])), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <strong><?= htmlspecialchars($custodyLabel, ENT_QUOTES, 'UTF-8') ?></strong>
                                    <?php if ($dispStat !== ''): ?>
                                        <br><span style="color:#475569;"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $dispStat)), ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars(condensePrintText($remarkSource, 110), ENT_QUOTES, 'UTF-8') ?></td>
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

        <?= renderPrintFooter($reportRef, 'Official SSG Custody Registry Record') ?>
    </div>

</body>
</html>
