<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';
require_once __DIR__ . '/../includes/print_helpers.php';

requireAdmin();

$custodyOfficeName = getSystemSetting($pdo, 'custody_office_name', 'Supreme Student Government (SSG) Office');

$rawVerif = strtolower(trim((string)($_GET['verification_status'] ?? '')));
$verifFilter = in_array($rawVerif, ['pending', 'verified', 'requires_resubmission', 'rejected'], true) ? $rawVerif : '';

$rawUserType = strtolower(trim((string)($_GET['user_type'] ?? '')));
$userTypeFilter = in_array($rawUserType, ['student', 'staff'], true) ? $rawUserType : '';

$search = trim((string)($_GET['search'] ?? ''));

$whereClauses = ['1=1'];
$params = [];

if ($verifFilter !== '') {
    $whereClauses[] = 'u.verification_status = ?';
    $params[] = $verifFilter;
}
if ($userTypeFilter !== '') {
    $whereClauses[] = 'u.user_type = ?';
    $params[] = $userTypeFilter;
}
if ($search !== '') {
    $term = '%' . escapeLike($search) . '%';
    $whereClauses[] = "(u.name LIKE ? ESCAPE '!' OR COALESCE(u.student_id, '') LIKE ? ESCAPE '!' OR COALESCE(u.college_department, '') LIKE ? ESCAPE '!' OR COALESCE(u.academic_program, '') LIKE ? ESCAPE '!')";
    array_push($params, $term, $term, $term, $term);
}

$sql = "
    SELECT u.id, u.name, u.id_printed_name, u.student_id, u.user_type, u.role,
           u.college_department, u.academic_program, u.department_office,
           u.verification_status, u.email_verification_status, u.account_status,
           u.verified_at, u.verification_notes, u.created_at,
           vby.name AS verified_by_name
    FROM users AS u
    LEFT JOIN users AS vby ON u.verified_by = vby.id
    WHERE " . implode(' AND ', $whereClauses) . "
    ORDER BY u.created_at DESC, u.id DESC
    LIMIT 500
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

$scopeParts = [];
if ($verifFilter !== '') $scopeParts[] = 'ID Verification: ' . ucwords(str_replace('_', ' ', $verifFilter));
if ($userTypeFilter !== '') $scopeParts[] = 'Account Type: ' . ucfirst($userTypeFilter);
if ($search !== '') $scopeParts[] = 'Search: "' . $search . '"';
$scopeSummary = !empty($scopeParts) ? implode(' · ', $scopeParts) : 'All Registered Accounts';

$reportRef = 'CTU-DB-ACC-' . date('Ymd-His');
$printDate = date('F d, Y · h:i A');
$preparedBy = currentUserName();

logAudit($pdo, currentUserId(), 'print_account_verifications', 'system', 0, "Admin generated Account Verification Report {$reportRef}");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Account Verification Report - <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?> - FindItBack</title>
    <?= renderPrintStyles('landscape') ?>
</head>
<body>

    <?= renderPrintActionsBar(BASE_URL . 'admin/users.php', 'Back to User Records', 'Print Verification Report') ?>

    <div class="sheet">
        <?= renderPrintLetterhead('ACCOUNT VERIFICATION STATUS REPORT', $custodyOfficeName) ?>

        <div class="meta-bar">
            <div><strong>Report Ref:</strong> <?= htmlspecialchars($reportRef, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Scope:</strong> <?= htmlspecialchars($scopeSummary, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Generated:</strong> <?= htmlspecialchars($printDate, ENT_QUOTES, 'UTF-8') ?></div>
        </div>

        <div class="table-wrap">
            <table class="report-table">
                <thead>
                    <tr>
                        <th style="width:6%;">Acct #</th>
                        <th style="width:18%;">Account Name &amp; ID Name</th>
                        <th style="width:12%;">Institutional ID</th>
                        <th style="width:16%;">Unit / Program</th>
                        <th style="width:12%;">ID Status</th>
                        <th style="width:11%;">Email / Account</th>
                        <th style="width:12%;">Verified By &amp; Date</th>
                        <th style="width:13%;">Review Notes</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($users)): ?>
                        <tr>
                            <td colspan="8" style="text-align:center; padding:18px; color:#64748b;">
                                No account records match the selected filters.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($users as $u): ?>
                            <?php
                            $uType = strtolower((string)($u['user_type'] ?? 'student'));
                            $unitLabel = $uType === 'staff'
                                ? trim((string)($u['department_office'] ?: 'Campus Staff'))
                                : trim(implode(' · ', array_filter([$u['college_department'] ?? '', $u['academic_program'] ?? ''])));
                            ?>
                            <tr>
                                <td><strong>#<?= (int)$u['id'] ?></strong></td>
                                <td>
                                    <strong><?= htmlspecialchars($u['name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <?php if (!empty($u['id_printed_name'])): ?>
                                        <br><span style="color:#64748b; font-size:9.5px;">ID Name: <?= htmlspecialchars($u['id_printed_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= htmlspecialchars($u['student_id'] ?: '—', ENT_QUOTES, 'UTF-8') ?></strong><br>
                                    <span style="color:#64748b; font-size:9.5px;"><?= htmlspecialchars(ucfirst($uType) . ' · ' . strtoupper((string)$u['role']), ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td><?= htmlspecialchars($unitLabel !== '' ? $unitLabel : '—', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><strong><?= htmlspecialchars(ucwords(str_replace('_', ' ', $u['verification_status'])), ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td>
                                    Email: <?= htmlspecialchars(ucfirst($u['email_verification_status']), ENT_QUOTES, 'UTF-8') ?><br>
                                    <span style="color:#475569;">Acct: <?= htmlspecialchars(ucfirst($u['account_status']), ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td>
                                    <?= htmlspecialchars($u['verified_by_name'] ?: 'Pending', ENT_QUOTES, 'UTF-8') ?><br>
                                    <span style="color:#64748b; font-size:9.5px;">
                                        <?= !empty($u['verified_at']) ? date('M d, Y', strtotime($u['verified_at'])) : '—' ?>
                                    </span>
                                </td>
                                <td><?= htmlspecialchars(condensePrintText($u['verification_notes'] ?? '', 90), ENT_QUOTES, 'UTF-8') ?></td>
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

        <?= renderPrintFooter($reportRef, 'Restricted Administrative Verification Summary — Private IDs Omitted') ?>
    </div>

</body>
</html>
