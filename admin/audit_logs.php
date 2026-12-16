<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

requireAdmin();

$search = trim($_GET['search'] ?? '');
$filterAction = trim($_GET['action_filter'] ?? '');

$whereSql = " WHERE 1=1";
$params = [];

if ($filterAction !== '') {
    $whereSql .= " AND audit_logs.action = ?";
    $params[] = $filterAction;
}

if ($search !== '') {
    $whereSql .= " AND (audit_logs.details LIKE ? ESCAPE '!' OR users.name LIKE ? ESCAPE '!' OR audit_logs.entity_type LIKE ? ESCAPE '!')";
    $term = '%' . escapeLike($search) . '%';
    array_push($params, $term, $term, $term);
}

$countSql = "SELECT COUNT(*) FROM audit_logs LEFT JOIN users ON audit_logs.actor_user_id = users.id" . $whereSql;
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$totalMatching = (int) $countStmt->fetchColumn();

$perPage = 25;
$totalPages = max(1, (int) ceil($totalMatching / $perPage));
$page = max(1, (int) ($_GET['page'] ?? 1));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$sql = "SELECT audit_logs.*, users.name AS actor_name, users.email AS actor_email, users.role AS actor_role
        FROM audit_logs
        LEFT JOIN users ON audit_logs.actor_user_id = users.id" . $whereSql . " ORDER BY audit_logs.created_at DESC, audit_logs.id DESC LIMIT " . (int) $perPage . " OFFSET " . (int) $offset;

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Distinct actions
$actionTypes = $pdo->query("SELECT DISTINCT action FROM audit_logs ORDER BY action")->fetchAll(PDO::FETCH_COLUMN);

$totalLogs = (int) $pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();

$pageTitle = 'Audit Logs - FindItBack';
$footerMode = 'none';
require __DIR__ . '/../includes/header.php';
?>

<div class="fib-page fib-page-wide">

    <header class="fib-page-header">
        <div>
            <span class="fib-eyebrow">Security &amp; Accountability</span>
            <h1 class="fib-page-title">Audit Logs</h1>
            <p class="fib-page-subtitle">Review timestamped records of administrative decisions, claim reviews, and system activities.</p>
        </div>

        <div class="fib-header-actions">
            <span class="fib-badge fib-badge-primary" style="padding:7px 14px; font-size:12.5px;">
                <?= $totalLogs ?> Total Recorded Action(s)
            </span>
            <a
                href="print_audit_logs.php<?= ($filterAction !== '' || $search !== '') ? '?' . htmlspecialchars(http_build_query(array_filter(['action_filter' => $filterAction, 'search' => $search], static fn($v) => $v !== '')), ENT_QUOTES, 'UTF-8') : '' ?>"
                target="_blank"
                class="fib-btn fib-btn-primary fib-btn-sm"
            >
                <?= renderIcon('printer', '', 14) ?> Print Audit Report
            </a>
        </div>
    </header>

    <div class="fib-toolbar">
        <form method="GET" action="audit_logs.php" class="fib-filter-form">
            <div class="fib-filter-group-grow">
                <label for="search" class="fib-label">Search Details or Actor</label>
                <input
                    type="search"
                    id="search"
                    name="search"
                    class="fib-input"
                    placeholder="Search keywords, details, user..."
                    value="<?= htmlspecialchars($search) ?>"
                >
            </div>

            <div class="fib-filter-group" style="min-width:210px;">
                <label for="action_filter" class="fib-label">Filter by Action</label>
                <select id="action_filter" name="action_filter" class="fib-select">
                    <option value="">All Action Types</option>
                    <?php foreach ($actionTypes as $at): ?>
                        <option value="<?= htmlspecialchars($at) ?>" <?= $filterAction === $at ? 'selected' : '' ?>>
                            <?= htmlspecialchars($at) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="fib-filter-actions">
                <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                    Filter
                </button>
                <?php if ($filterAction !== '' || $search !== ''): ?>
                    <a href="audit_logs.php" class="fib-btn fib-btn-soft fib-btn-sm">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <section class="fib-card">
        <div class="fib-card-header">
            <h2 class="fib-card-title">System Audit Trail (<?= count($logs) ?> of <?= $totalMatching ?> entry(ies))</h2>
        </div>

        <div class="fib-table-wrap">
            <table class="fib-table" style="min-width:900px;">
                <thead>
                    <tr>
                        <th>Timestamp</th>
                        <th>Action Type</th>
                        <th>Actor</th>
                        <th>Target Entity</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                        <tr>
                            <td colspan="5" style="padding:20px;">
                                <div class="fib-empty" style="padding:36px 20px;">
                                    <div class="fib-empty-icon"><?= renderIcon('lock', '', 24) ?></div>
                                    <h3>No audit log entries found</h3>
                                    <p>No recorded actions match the current search or action filter.</p>
                                    <?php if ($filterAction !== '' || $search !== ''): ?>
                                        <a href="audit_logs.php" class="fib-btn fib-btn-outline fib-btn-sm">Reset Filters</a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($logs as $log): ?>
                            <tr>
                                <td style="color:var(--fib-muted); white-space:nowrap;">
                                    <?= date('M d, Y · g:i A', strtotime($log['created_at'])) ?>
                                </td>

                                <td>
                                    <?php
                                    $actionMeta = match ($log['action']) {
                                        'verify_user_approve'           => ['cls' => 'fib-badge-success', 'label' => 'User Verified'],
                                        'verify_user_resubmit'          => ['cls' => 'fib-badge-warning', 'label' => 'Resubmit ID Requested'],
                                        'verify_user_reject'            => ['cls' => 'fib-badge-danger',  'label' => 'User Rejected'],
                                        'verify_email'                  => ['cls' => 'fib-badge-success', 'label' => 'Admin Email Verified'],
                                        'email_verification_requested'  => ['cls' => 'fib-badge-info',    'label' => 'Email Code Sent'],
                                        'email_verified'                => ['cls' => 'fib-badge-success', 'label' => 'Email Verified'],
                                        'item_approve', 'report_approve'=> ['cls' => 'fib-badge-success', 'label' => 'Report Approved'],
                                        'item_reject', 'report_reject'  => ['cls' => 'fib-badge-danger',  'label' => 'Report Rejected'],
                                        'item_request_info', 'request_item_info' => ['cls' => 'fib-badge-primary', 'label' => 'Item Info Requested'],
                                        'edit_lost_report'              => ['cls' => 'fib-badge-info',    'label' => 'Lost Report Edited'],
                                        'user_resubmit_item'            => ['cls' => 'fib-badge-primary', 'label' => 'Report Resubmitted'],
                                        'request_claim_info'            => ['cls' => 'fib-badge-warning', 'label' => 'Claim Info Requested'],
                                        'edit_claim_submission'         => ['cls' => 'fib-badge-info',    'label' => 'Claim Edited'],
                                        'user_resubmit_claim'           => ['cls' => 'fib-badge-primary', 'label' => 'Claim Resubmitted'],
                                        'admin_smtp_test'               => ['cls' => 'fib-badge-info',    'label' => 'SMTP Test Sent'],
                                        'admin_smtp_test_failed'        => ['cls' => 'fib-badge-warning', 'label' => 'SMTP Test Offline'],
                                        'legal_consent_recorded'        => ['cls' => 'fib-badge-success', 'label' => 'Terms & Privacy Recorded'],
                                        'legal_reacceptance_recorded'   => ['cls' => 'fib-badge-info',    'label' => 'Policy Re-Accepted'],
                                        'legal_consent_confirmed'       => ['cls' => 'fib-badge-success', 'label' => 'Terms & Privacy Confirmed'],
                                        'item_hide'                     => ['cls' => 'fib-badge-neutral', 'label' => 'Listing Hidden'],
                                        'item_return'                   => ['cls' => 'fib-badge-info',    'label' => 'Item Returned'],
                                        'ssg_receive_item'              => ['cls' => 'fib-badge-info',    'label' => 'SSG Item Intake'],
                                        'ssg_publish_item'              => ['cls' => 'fib-badge-success', 'label' => 'SSG Item Published'],
                                        'ssg_edit_item'                 => ['cls' => 'fib-badge-primary', 'label' => 'SSG Record Edited'],
                                        'bulk_approve'                  => ['cls' => 'fib-badge-success', 'label' => 'Bulk Approved'],
                                        'bulk_hide'                     => ['cls' => 'fib-badge-neutral', 'label' => 'Bulk Hidden'],
                                        'create_report', 'item_create'  => ['cls' => 'fib-badge-info',    'label' => 'Report Created'],
                                        'withdraw_report'               => ['cls' => 'fib-badge-neutral', 'label' => 'Report Withdrawn'],
                                        'submit_claim', 'claim_submit'  => ['cls' => 'fib-badge-primary', 'label' => 'Claim Submitted'],
                                        'start_claim_verification'      => ['cls' => 'fib-badge-info',    'label' => 'Verification Started'],
                                        'approve_claim', 'claim_approve'=> ['cls' => 'fib-badge-success', 'label' => 'Claim Approved'],
                                        'reject_claim', 'claim_reject'  => ['cls' => 'fib-badge-danger',  'label' => 'Claim Rejected'],
                                        'revoke_claim_approval'         => ['cls' => 'fib-badge-danger',  'label' => 'Claim Approval Revoked'],
                                        'request_claim_evidence'        => ['cls' => 'fib-badge-warning', 'label' => 'Evidence Requested'],
                                        'submit_additional_evidence'    => ['cls' => 'fib-badge-info',    'label' => 'Evidence Submitted'],
                                        'item_release'                  => ['cls' => 'fib-badge-success', 'label' => 'Item Released'],
                                        'authorize_ssg_account'         => ['cls' => 'fib-badge-success', 'label' => 'SSG Authorized'],
                                        'update_ssg_designation'        => ['cls' => 'fib-badge-info',    'label' => 'SSG Designation Updated'],
                                        'revoke_ssg_account'            => ['cls' => 'fib-badge-warning', 'label' => 'SSG Revoked'],
                                        'update_system_settings'        => ['cls' => 'fib-badge-primary', 'label' => 'Settings Updated'],
                                        'unclaimed_disposition'         => ['cls' => 'fib-badge-warning', 'label' => 'Custody Disposition'],
                                        'reopen_disposed_item'          => ['cls' => 'fib-badge-warning', 'label' => 'Disposed Item Reopened'],
                                        'unclaimed_returned'            => ['cls' => 'fib-badge-success', 'label' => 'Unclaimed Returned'],
                                        'unclaimed_notify'              => ['cls' => 'fib-badge-warning', 'label' => 'Retention Notice'],
                                        'view_intake_slip'              => ['cls' => 'fib-badge-success', 'label' => 'Intake Slip Viewed'],
                                        'view_release_receipt'          => ['cls' => 'fib-badge-info',    'label' => 'Release Receipt Viewed'],
                                        'export_reports_csv'            => ['cls' => 'fib-badge-success', 'label' => 'Reports CSV Exported'],
                                        'export_claims_csv'             => ['cls' => 'fib-badge-success', 'label' => 'Claims CSV Exported'],
                                        'admin_update_identity'         => ['cls' => 'fib-badge-info',    'label' => 'Identity Corrected'],
                                        'blocked_identity_modification' => ['cls' => 'fib-badge-warning', 'label' => 'Blocked ID Edit'],
                                        'user_register'                 => ['cls' => 'fib-badge-info',    'label' => 'User Registered'],
                                        'resubmit_id'                   => ['cls' => 'fib-badge-warning', 'label' => 'ID Resubmitted'],
                                        'update_avatar'                 => ['cls' => 'fib-badge-primary', 'label' => 'Avatar Updated'],
                                        'remove_avatar'                 => ['cls' => 'fib-badge-neutral', 'label' => 'Avatar Removed'],
                                        'suspend_account'               => ['cls' => 'fib-badge-warning', 'label' => 'Account Suspended'],
                                        'deactivate_account'            => ['cls' => 'fib-badge-danger',  'label' => 'Account Deactivated'],
                                        'reactivate_account'            => ['cls' => 'fib-badge-success', 'label' => 'Account Reactivated'],
                                        'reset_user_password'           => ['cls' => 'fib-badge-warning', 'label' => 'Temp Password Issued'],
                                        'password_reset_requested'      => ['cls' => 'fib-badge-info',    'label' => 'Reset Requested'],
                                        'password_reset_completed'      => ['cls' => 'fib-badge-success', 'label' => 'Password Reset Done'],
                                        'login_success'                 => ['cls' => 'fib-badge-success', 'label' => 'Login Success'],
                                        'login_blocked_inactive'        => ['cls' => 'fib-badge-danger',  'label' => 'Login Blocked'],
                                        'promote_admin'                 => ['cls' => 'fib-badge-primary', 'label' => 'Admin Promoted'],
                                        'revoke_admin'                  => ['cls' => 'fib-badge-warning', 'label' => 'Admin Revoked'],
                                        default                         => ['cls' => 'fib-badge-primary', 'label' => ucwords(str_replace('_', ' ', $log['action']))]
                                    };
                                    ?>
                                    <span class="fib-badge <?= $actionMeta['cls'] ?>">
                                        <?= htmlspecialchars($actionMeta['label']) ?>
                                    </span>
                                    <div style="font-family:monospace; font-size:10.5px; color:var(--fib-muted); margin-top:4px;">
                                        <?= htmlspecialchars($log['action']) ?>
                                    </div>
                                </td>

                                <td>
                                    <?php if (!empty($log['actor_name'])): ?>
                                        <strong style="color:var(--fib-ink);"><?= htmlspecialchars($log['actor_name']) ?></strong>
                                        <small style="display:block; color:var(--fib-muted); font-size:11px;">
                                            <?= htmlspecialchars($log['actor_email']) ?> (<?= htmlspecialchars($log['actor_role']) ?>)
                                        </small>
                                    <?php else: ?>
                                        <span style="color:var(--fib-muted);">System / Guest</span>
                                    <?php endif; ?>
                                </td>

                                <td style="color:var(--fib-text);">
                                    <span class="fib-badge fib-badge-neutral fib-badge-upper">
                                        <?= htmlspecialchars($log['entity_type']) ?>
                                    </span>
                                    <?php if (!empty($log['entity_id'])): ?>
                                        <strong style="margin-left:4px;">#<?= (int)$log['entity_id'] ?></strong>
                                    <?php endif; ?>
                                </td>

                                <td style="color:var(--fib-ink); line-height:1.45;">
                                    <?= htmlspecialchars($log['details'] ?? '—') ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($totalPages > 1): ?>
            <?php
            $logsQueryBase = array_filter([
                'search' => $search,
                'action_filter' => $filterAction,
            ], fn($v) => $v !== '');
            ?>
            <div class="fib-pagination" style="padding:14px 20px; border-top:1px solid var(--fib-border); margin-top:0;">
                <span class="fib-page-info">Showing <?= count($logs) ?> of <?= $totalMatching ?> log entry(ies) &middot; Page <?= $page ?> of <?= $totalPages ?></span>
                <div class="fib-page-links">
                    <?php if ($page > 1): ?>
                        <a class="fib-page-btn" href="audit_logs.php?<?= htmlspecialchars(http_build_query($logsQueryBase + ['page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>">&larr; Prev</a>
                    <?php else: ?>
                        <span class="fib-page-btn disabled">&larr; Prev</span>
                    <?php endif; ?>
                    <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                        <a class="fib-page-btn <?= $p === $page ? 'active' : '' ?>" href="audit_logs.php?<?= htmlspecialchars(http_build_query($logsQueryBase + ['page' => $p]), ENT_QUOTES, 'UTF-8') ?>"><?= $p ?></a>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages): ?>
                        <a class="fib-page-btn" href="audit_logs.php?<?= htmlspecialchars(http_build_query($logsQueryBase + ['page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>">Next &rarr;</a>
                    <?php else: ?>
                        <span class="fib-page-btn disabled">Next &rarr;</span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
