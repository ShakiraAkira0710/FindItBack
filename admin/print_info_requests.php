<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';
require_once __DIR__ . '/../includes/print_helpers.php';

requireCustodian();

$custodyOfficeName = getSystemSetting($pdo, 'custody_office_name', 'Supreme Student Government (SSG) Office');

$rawEntity = strtolower(trim((string)($_GET['entity_type'] ?? '')));
$entityFilter = in_array($rawEntity, ['item', 'claim'], true) ? $rawEntity : '';

$rawStatus = strtolower(trim((string)($_GET['status'] ?? '')));
$statusFilter = in_array($rawStatus, ['open', 'answered', 'closed'], true) ? $rawStatus : '';

$search = trim((string)($_GET['search'] ?? ''));
$dateRange = parsePrintDateRange($_GET['date_from'] ?? '', $_GET['date_to'] ?? '');

$whereClauses = ['1=1'];
$params = [];

if ($entityFilter !== '') {
    $whereClauses[] = 'ir.entity_type = ?';
    $params[] = $entityFilter;
}
if ($statusFilter !== '') {
    $whereClauses[] = 'ir.status = ?';
    $params[] = $statusFilter;
}
if ($dateRange['from'] !== '') {
    $whereClauses[] = 'DATE(ir.created_at) >= ?';
    $params[] = $dateRange['from'];
}
if ($dateRange['to'] !== '') {
    $whereClauses[] = 'DATE(ir.created_at) <= ?';
    $params[] = $dateRange['to'];
}
if ($search !== '') {
    $term = '%' . escapeLike($search) . '%';
    $whereClauses[] = "(ir.reason_category LIKE ? ESCAPE '!' OR ir.message LIKE ? ESCAPE '!' OR COALESCE(ir.response_note, '') LIKE ? ESCAPE '!' OR COALESCE(i_direct.title, i_claim.title, '') LIKE ? ESCAPE '!')";
    array_push($params, $term, $term, $term, $term);
}

$sql = "
    SELECT ir.*,
           req.name AS requested_by_name,
           resp.name AS responded_by_name,
           CASE
               WHEN ir.entity_type = 'item' THEN i_direct.title
               WHEN ir.entity_type = 'claim' THEN i_claim.title
               ELSE NULL
           END AS subject_title
    FROM information_requests AS ir
    LEFT JOIN users AS req ON ir.requested_by = req.id
    LEFT JOIN users AS resp ON ir.responded_by = resp.id
    LEFT JOIN items AS i_direct ON ir.entity_type = 'item' AND ir.entity_id = i_direct.id
    LEFT JOIN claims AS c_link ON ir.entity_type = 'claim' AND ir.entity_id = c_link.id
    LEFT JOIN items AS i_claim ON c_link.item_id = i_claim.id
    WHERE " . implode(' AND ', $whereClauses) . "
    ORDER BY ir.created_at DESC, ir.id DESC
    LIMIT 500
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

$scopeParts = [];
if ($entityFilter !== '') $scopeParts[] = 'Submission Type: ' . ucfirst($entityFilter);
if ($statusFilter !== '') $scopeParts[] = 'Status: ' . ucfirst($statusFilter);
if ($dateRange['from'] !== '' || $dateRange['to'] !== '') {
    $scopeParts[] = 'Period: ' . ($dateRange['from'] ?: 'Start') . ' to ' . ($dateRange['to'] ?: 'Present');
}
if ($search !== '') $scopeParts[] = 'Search: "' . $search . '"';
$scopeSummary = !empty($scopeParts) ? implode(' · ', $scopeParts) : 'All Information Requests';

$reportRef = 'CTU-DB-IRQ-' . date('Ymd-His');
$printDate = date('F d, Y · h:i A');
$preparedBy = currentUserName();
$preparedRole = isSsg() ? ($_SESSION['ssg_designation'] ?: 'SSG Property Custodian') : 'System Administrator';

logAudit($pdo, currentUserId(), 'print_info_requests_report', 'system', 0, "Viewed/printed Information Request History {$reportRef}");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Information Request History - <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?> - FindItBack</title>
    <?= renderPrintStyles('landscape') ?>
</head>
<body>

    <?= renderPrintActionsBar(BASE_URL . 'admin/reports.php', 'Printable Reports', 'Print Request History') ?>

    <div class="sheet">
        <?= renderPrintLetterhead('SSG INFORMATION REQUEST HISTORY REPORT', $custodyOfficeName) ?>

        <div class="meta-bar">
            <div><strong>Report Ref:</strong> <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Scope:</strong> <?= htmlspecialchars($scopeSummary, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Generated:</strong> <?= htmlspecialchars($printDate, ENT_QUOTES, 'UTF-8') ?></div>
        </div>

        <div class="table-wrap">
            <table class="report-table">
                <thead>
                    <tr>
                        <th style="width:6%;">Req #</th>
                        <th style="width:12%;">Requested At</th>
                        <th style="width:16%;">Submission Ref</th>
                        <th style="width:14%;">Reason Category</th>
                        <th style="width:22%;">Request &amp; Questions</th>
                        <th style="width:9%;">Status</th>
                        <th style="width:10%;">Requested By</th>
                        <th style="width:11%;">Response</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($requests)): ?>
                        <tr>
                            <td colspan="8" style="text-align:center; padding:18px; color:#64748b;">
                                No information request records match the selected filters.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($requests as $req): ?>
                            <tr>
                                <td><strong>#<?= (int)$req['id'] ?></strong></td>
                                <td><?= date('M d, Y h:i A', strtotime($req['created_at'])) ?></td>
                                <td>
                                    <strong><?= htmlspecialchars(ucfirst($req['entity_type']) . ' #' . (int)$req['entity_id'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                                    <span style="color:#64748b;"><?= htmlspecialchars($req['subject_title'] ?: 'Record Unavailable', ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td><?= htmlspecialchars($req['reason_category'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <?= htmlspecialchars(condensePrintText($req['message'], 120), ENT_QUOTES, 'UTF-8') ?>
                                    <?php if (!empty($req['verification_questions'])): ?>
                                        <br><span style="color:#475569; font-size:9.5px;">Q: <?= htmlspecialchars(condensePrintText($req['verification_questions'], 90), ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?= htmlspecialchars(ucfirst($req['status']), ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td><?= htmlspecialchars($req['requested_by_name'] ?: 'System', ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <?php if (!empty($req['responded_at'])): ?>
                                        <span><?= date('M d, Y', strtotime($req['responded_at'])) ?></span><br>
                                        <span style="color:#475569; font-size:9.5px;"><?= htmlspecialchars(condensePrintText($req['response_note'] ?? '', 75), ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php else: ?>
                                        <span style="color:#64748b;">Awaiting response</span>
                                    <?php endif; ?>
                                </td>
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

        <?= renderPrintFooter($reportRef, 'Official SSG Clarification Request Log') ?>
    </div>

</body>
</html>
