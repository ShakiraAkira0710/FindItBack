<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';
require_once __DIR__ . '/../includes/print_helpers.php';

requireAdmin();

$custodyOfficeName = getSystemSetting($pdo, 'custody_office_name', 'Supreme Student Government (SSG) Office');

$search = trim((string)($_GET['search'] ?? ''));
$filterAction = trim((string)($_GET['action_filter'] ?? ''));
$dateRange = parsePrintDateRange($_GET['date_from'] ?? '', $_GET['date_to'] ?? '');

$whereSql = ' WHERE 1=1';
$params = [];

if ($filterAction !== '') {
    $whereSql .= ' AND audit_logs.action = ?';
    $params[] = $filterAction;
}
if ($dateRange['from'] !== '') {
    $whereSql .= ' AND DATE(audit_logs.created_at) >= ?';
    $params[] = $dateRange['from'];
}
if ($dateRange['to'] !== '') {
    $whereSql .= ' AND DATE(audit_logs.created_at) <= ?';
    $params[] = $dateRange['to'];
}
if ($search !== '') {
    $term = '%' . escapeLike($search) . '%';
    $whereSql .= " AND (audit_logs.details LIKE ? ESCAPE '!' OR COALESCE(users.name, '') LIKE ? ESCAPE '!' OR audit_logs.entity_type LIKE ? ESCAPE '!')";
    array_push($params, $term, $term, $term);
}

$sql = "
    SELECT audit_logs.id, audit_logs.action, audit_logs.entity_type, audit_logs.entity_id,
           audit_logs.details, audit_logs.created_at,
           users.name AS actor_name, users.role AS actor_role
    FROM audit_logs
    LEFT JOIN users ON audit_logs.actor_user_id = users.id
" . $whereSql . "
    ORDER BY audit_logs.created_at DESC, audit_logs.id DESC
    LIMIT 500
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

$scopeParts = [];
if ($filterAction !== '') $scopeParts[] = 'Action: ' . $filterAction;
if ($dateRange['from'] !== '' || $dateRange['to'] !== '') {
    $scopeParts[] = 'Period: ' . ($dateRange['from'] ?: 'Start') . ' to ' . ($dateRange['to'] ?: 'Present');
}
if ($search !== '') $scopeParts[] = 'Search: "' . $search . '"';
$scopeSummary = !empty($scopeParts) ? implode(' · ', $scopeParts) : 'Latest System Audit Entries (Up to 500)';

$reportRef = 'CTU-DB-AUD-' . date('Ymd-His');
$printDate = date('F d, Y · h:i A');
$preparedBy = currentUserName();

logAudit($pdo, currentUserId(), 'print_audit_log_report', 'system', 0, "Admin generated Audit Log Report {$reportRef}");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Audit Log Report - <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?> - FindItBack</title>
    <?= renderPrintStyles('landscape') ?>
</head>
<body>

    <?= renderPrintActionsBar(BASE_URL . 'admin/audit_logs.php', 'Back to Audit Logs', 'Print Audit Report') ?>

    <div class="sheet">
        <?= renderPrintLetterhead('SYSTEM AUDIT LOG REPORT', $custodyOfficeName) ?>

        <div class="meta-bar">
            <div><strong>Report Ref:</strong> <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Scope:</strong> <?= htmlspecialchars($scopeSummary, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Generated:</strong> <?= htmlspecialchars($printDate, ENT_QUOTES, 'UTF-8') ?></div>
        </div>

        <div class="table-wrap">
            <table class="report-table">
                <thead>
                    <tr>
                        <th style="width:15%;">Timestamp</th>
                        <th style="width:16%;">Action Type</th>
                        <th style="width:16%;">Actor &amp; Role</th>
                        <th style="width:11%;">Target Entity</th>
                        <th style="width:42%;">Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                        <tr>
                            <td colspan="5" style="text-align:center; padding:18px; color:#64748b;">
                                No audit log entries match the selected filters.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($logs as $log): ?>
                            <tr>
                                <td><?= date('M d, Y h:i:s A', strtotime($log['created_at'])) ?></td>
                                <td><strong><?= htmlspecialchars(ucwords(str_replace('_', ' ', $log['action'])), ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td>
                                    <?= htmlspecialchars($log['actor_name'] ?: 'System', ENT_QUOTES, 'UTF-8') ?><br>
                                    <span style="color:#64748b; font-size:9.5px;"><?= htmlspecialchars(strtoupper((string)($log['actor_role'] ?: 'system')), ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td><?= htmlspecialchars(ucfirst($log['entity_type']) . (!empty($log['entity_id']) ? ' #' . (int)$log['entity_id'] : ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars(condensePrintText($log['details'] ?? '', 210), ENT_QUOTES, 'UTF-8') ?></td>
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
                    Certified By &middot; System Administrator<br>
                    CTU–Daanbantayan FindItBack
                </div>
            </div>
        </div>

        <?= renderPrintFooter($reportRef, 'Restricted Administrative Audit Record') ?>
    </div>

</body>
</html>
