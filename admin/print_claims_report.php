<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';
require_once __DIR__ . '/../includes/print_helpers.php';

requireCustodian();

$custodyOfficeName = getSystemSetting($pdo, 'custody_office_name', 'Supreme Student Government (SSG) Office');

$claimFilter = buildClaimsFilterWhere($_GET);
$whereSql = $claimFilter['whereSql'];
$params = $claimFilter['params'];
$dateRange = parsePrintDateRange($_GET['date_from'] ?? '', $_GET['date_to'] ?? '');

if ($dateRange['from'] !== '') {
    $whereSql .= " AND DATE(claims.created_at) >= ?";
    $params[] = $dateRange['from'];
}
if ($dateRange['to'] !== '') {
    $whereSql .= " AND DATE(claims.created_at) <= ?";
    $params[] = $dateRange['to'];
}

$sql = "
    SELECT claims.id, claims.item_id, claims.status, claims.created_at,
           claims.reviewed_at, claims.review_notes, claims.released_at,
           claims.released_to, claims.release_notes,
           items.title AS item_title, items.category AS item_category,
           claimant.name AS claimant_name, claimant.user_type AS claimant_type,
           COALESCE(reviewer.name, verifier.name) AS reviewer_name,
           releaser.name AS releaser_name
    FROM claims
    JOIN items ON claims.item_id = items.id
    JOIN users AS claimant ON claims.user_id = claimant.id
    LEFT JOIN users AS reviewer ON claims.reviewed_by = reviewer.id
    LEFT JOIN users AS verifier ON claims.verification_started_by = verifier.id
    LEFT JOIN users AS releaser ON claims.released_by = releaser.id
" . $whereSql . "
    ORDER BY claims.created_at DESC, claims.id DESC
    LIMIT 500
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$claims = $stmt->fetchAll(PDO::FETCH_ASSOC);

$scopeParts = [];
if ($claimFilter['status'] !== '') {
    $scopeParts[] = 'Status: ' . ucwords(str_replace('_', ' ', $claimFilter['status']));
}
if ($dateRange['from'] !== '' || $dateRange['to'] !== '') {
    $scopeParts[] = 'Period: ' . ($dateRange['from'] ?: 'Start') . ' to ' . ($dateRange['to'] ?: 'Present');
}
if ($claimFilter['search'] !== '') {
    $scopeParts[] = 'Search: "' . $claimFilter['search'] . '"';
}
$scopeSummary = !empty($scopeParts) ? implode(' · ', $scopeParts) : 'All Submitted Claims';

$reportRef = 'CTU-DB-CLM-' . date('Ymd-His');
$printDate = date('F d, Y · h:i A');
$preparedBy = currentUserName();
$preparedRole = isSsg() ? ($_SESSION['ssg_designation'] ?: 'SSG Property Custodian') : 'System Administrator';

logAudit($pdo, currentUserId(), 'print_claims_summary', 'system', 0, "Viewed/printed Claims Summary Report {$reportRef} ({$scopeSummary})");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Claims Summary Report - <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?> - FindItBack</title>
    <?= renderPrintStyles('landscape') ?>
</head>
<body>

    <?= renderPrintActionsBar(BASE_URL . 'admin/claims.php', 'Back to Claims Desk', 'Print Claims Summary') ?>

    <div class="sheet">
        <?= renderPrintLetterhead('SSG CLAIMS SUMMARY REPORT', $custodyOfficeName) ?>

        <div class="meta-bar">
            <div><strong>Report Ref:</strong> <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Scope:</strong> <?= htmlspecialchars($scopeSummary, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Generated:</strong> <?= htmlspecialchars($printDate, ENT_QUOTES, 'UTF-8') ?></div>
        </div>

        <div class="table-wrap">
            <table class="report-table">
                <thead>
                    <tr>
                        <th style="width:7%;">Claim #</th>
                        <th style="width:18%;">Subject Property</th>
                        <th style="width:14%;">Claimant</th>
                        <th style="width:11%;">Submitted</th>
                        <th style="width:12%;">Decision Status</th>
                        <th style="width:13%;">Reviewer &amp; Date</th>
                        <th style="width:12%;">Release Status</th>
                        <th style="width:13%;">Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($claims)): ?>
                        <tr>
                            <td colspan="8" style="text-align:center; padding:18px; color:#64748b;">
                                No claim records match the selected filters.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($claims as $c): ?>
                            <?php
                            $cStat = strtolower((string)$c['status']);
                            $remark = trim((string)($c['release_notes'] ?? '')) ?: trim((string)($c['review_notes'] ?? ''));
                            ?>
                            <tr>
                                <td><strong>#<?= (int)$c['id'] ?></strong></td>
                                <td>
                                    <strong>#<?= (int)$c['item_id'] ?> — <?= htmlspecialchars($c['item_title'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                                    <span style="color:#64748b;"><?= htmlspecialchars($c['item_category'], ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td>
                                    <strong><?= htmlspecialchars($c['claimant_name'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                                    <span style="color:#64748b;"><?= htmlspecialchars(ucfirst($c['claimant_type'] ?? 'student'), ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td><?= date('M d, Y', strtotime($c['created_at'])) ?></td>
                                <td><strong><?= htmlspecialchars(ucwords(str_replace('_', ' ', $cStat)), ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td>
                                    <?= htmlspecialchars($c['reviewer_name'] ?: 'Not Assigned', ENT_QUOTES, 'UTF-8') ?><br>
                                    <span style="color:#64748b; font-size:9.5px;">
                                        <?= !empty($c['reviewed_at']) ? date('M d, Y', strtotime($c['reviewed_at'])) : 'Pending' ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($cStat === 'completed' && !empty($c['released_at'])): ?>
                                        <strong>Released</strong><br>
                                        <span style="color:#475569; font-size:9.5px;"><?= date('M d, Y', strtotime($c['released_at'])) ?></span>
                                    <?php elseif ($cStat === 'approved'): ?>
                                        <span>Approved (Pending Handover)</span>
                                    <?php else: ?>
                                        <span style="color:#64748b;">—</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars(condensePrintText($remark, 95), ENT_QUOTES, 'UTF-8') ?></td>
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

        <?= renderPrintFooter($reportRef, 'Official SSG Claims Summary — Confidential Evidence Omitted') ?>
    </div>

</body>
</html>
