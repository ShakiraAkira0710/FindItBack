<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/notifications.php';
require_once __DIR__ . '/includes/mailer.php';

requireAdmin();

$error = '';
$success = '';
$actorId = currentUserId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token invalid or expired. Please refresh and try again.';
    } else {
        $action = trim((string)($_POST['action'] ?? ''));

        if ($action === 'promote_admin') {
            $selectedUserId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT) ?: 0;
            $lookupTerm = trim((string)($_POST['lookup_identifier'] ?? ''));
            $assignmentNotes = mb_substr(trim((string)($_POST['assignment_notes'] ?? '')), 0, 255);
            $confirmed = ($_POST['confirm_promote'] ?? '') === '1';

            if (!$selectedUserId && $lookupTerm === '') {
                $error = 'Select an eligible verified staff account or enter a staff email / Staff ID.';
            } elseif (!$confirmed) {
                $error = 'Please check the confirmation box verifying that you intend to grant full System Administrator access.';
            } else {
                try {
                    $pdo->beginTransaction();

                    if ($selectedUserId > 0) {
                        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
                        $stmt->execute([$selectedUserId]);
                    } else {
                        $normalizedLookup = normalizeInstitutionalId($lookupTerm);
                        $stmt = $pdo->prepare(
                            'SELECT * FROM users
                             WHERE LOWER(email) = LOWER(?)
                                OR student_id = ?
                                OR (normalized_student_id IS NOT NULL AND normalized_student_id = ?)
                             LIMIT 1 FOR UPDATE'
                        );
                        $stmt->execute([$lookupTerm, $lookupTerm, $normalizedLookup !== '' ? $normalizedLookup : $lookupTerm]);
                    }
                    $targetUser = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$targetUser) {
                        $pdo->rollBack();
                        $error = 'Matching campus user account was not found.';
                    } else {
                        $targetId = (int)$targetUser['id'];
                        $targetRole = strtolower(trim((string)($targetUser['role'] ?? 'user')));
                        $targetType = strtolower(trim((string)($targetUser['user_type'] ?? 'student')));
                        $targetAccStatus = strtolower(trim((string)($targetUser['account_status'] ?? 'active')));
                        $targetIdStatus = strtolower(trim((string)($targetUser['verification_status'] ?? 'pending')));
                        $targetEmailStatus = strtolower(trim((string)($targetUser['email_verification_status'] ?? 'unverified')));

                        if ($targetRole === 'admin') {
                            $pdo->rollBack();
                            $error = htmlspecialchars((string)$targetUser['name'], ENT_QUOTES, 'UTF-8') . ' already holds System Administrator privileges.';
                        } elseif ($targetAccStatus !== 'active') {
                            $pdo->rollBack();
                            $error = 'Only active accounts can be promoted to System Administrator (this account is currently ' . htmlspecialchars($targetAccStatus, ENT_QUOTES, 'UTF-8') . ').';
                        } elseif ($targetType !== 'staff') {
                            $pdo->rollBack();
                            $error = 'Only verified CTU staff/faculty accounts may be promoted to System Administrator. Manage verified student officers under SSG Accounts instead.';
                        } elseif ($targetIdStatus !== 'verified') {
                            $pdo->rollBack();
                            $error = 'Institutional ID verification must be approved in User Management before assigning System Administrator privileges.';
                        } elseif ($targetEmailStatus !== 'verified') {
                            $pdo->rollBack();
                            $error = 'Personal email verification must be completed before assigning System Administrator privileges.';
                        } else {
                            $upd = $pdo->prepare(
                                "UPDATE users
                                 SET role = 'admin',
                                     ssg_designation = NULL,
                                     updated_at = NOW()
                                 WHERE id = ? AND role != 'admin'"
                            );
                            $upd->execute([$targetId]);

                            if ($upd->rowCount() > 0) {
                                $notePart = $assignmentNotes !== '' ? " Note: {$assignmentNotes}" : '';
                                createNotification(
                                    $pdo,
                                    $targetId,
                                    "Your CTU staff account has been granted System Administrator privileges by " . currentUserName() . "." . $notePart,
                                    null,
                                    'admin/index.php',
                                    'System Administrator Access Granted',
                                    false
                                );

                                $pdo->commit();

                                $priorRoleLabel = $targetRole === 'ssg' ? 'ssg' : 'user';
                                logAudit(
                                    $pdo,
                                    $actorId,
                                    'promote_admin',
                                    'user',
                                    $targetId,
                                    "Promoted verified staff {$targetUser['name']} ({$targetUser['email']}) from role '{$priorRoleLabel}' to 'admin'." . ($assignmentNotes !== '' ? " Reason: {$assignmentNotes}" : '')
                                );

                                sendUserEventEmail($pdo, $targetId, [
                                    'event_key'   => 'admin_role_granted',
                                    'entity_type' => 'user',
                                    'entity_id'   => $targetId,
                                    'subject'     => 'System Administrator Access Granted — FindItBack',
                                    'badge'       => 'Administrator Assignment',
                                    'headline'    => 'You Have Been Assigned as System Administrator',
                                    'intro'       => 'An existing FindItBack System Administrator promoted your verified CTU staff account to System Administrator.',
                                    'details'     => [
                                        'Account'     => (string)$targetUser['name'],
                                        'Email'       => (string)$targetUser['email'],
                                        'Assigned By' => currentUserName(),
                                    ],
                                    'action_note' => $assignmentNotes !== '' ? $assignmentNotes : 'You now have access to User Management, SSG Accounts, Audit Logs, and System Settings.',
                                    'cta_label'   => 'Open Admin Dashboard',
                                    'cta_path'    => 'admin/index.php',
                                    'dedup_key'   => '',
                                ]);

                                $success = '<strong>' . htmlspecialchars((string)$targetUser['name'], ENT_QUOTES, 'UTF-8') . '</strong> (' . htmlspecialchars((string)$targetUser['email'], ENT_QUOTES, 'UTF-8') . ') has been promoted to <strong>System Administrator</strong>.';
                            } else {
                                $pdo->rollBack();
                                $error = 'Unable to update administrator role for this account. Please try again.';
                            }
                        }
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Admin promotion error: ' . $e->getMessage());
                    $error = 'Administrator assignment failed due to a system error.';
                }
            }
        } elseif ($action === 'revoke_admin') {
            $targetId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT) ?: 0;
            $revokeReason = mb_substr(trim((string)($_POST['revoke_reason'] ?? '')), 0, 255);
            $confirmed = ($_POST['confirm_revoke'] ?? '') === '1';

            if ($targetId <= 0) {
                $error = 'Invalid administrator account selection.';
            } elseif ($targetId === $actorId) {
                $error = 'You cannot revoke your own System Administrator privileges while signed in.';
            } elseif (!$confirmed) {
                $error = 'Please check the confirmation box before revoking System Administrator access.';
            } elseif (mb_strlen($revokeReason) < 5) {
                $error = 'Please provide a clear reason (at least 5 characters) for revoking administrator privileges.';
            } else {
                try {
                    $pdo->beginTransaction();

                    $stmt = $pdo->prepare('SELECT id, name, email, role, account_status FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
                    $stmt->execute([$targetId]);
                    $targetAdmin = $stmt->fetch(PDO::FETCH_ASSOC);

                    $otherActiveAdminsStmt = $pdo->prepare(
                        "SELECT COUNT(*) FROM users WHERE role = 'admin' AND account_status = 'active' AND id != ? FOR UPDATE"
                    );
                    $otherActiveAdminsStmt->execute([$targetId]);
                    $remainingActiveAdmins = (int)$otherActiveAdminsStmt->fetchColumn();

                    if (!$targetAdmin || strtolower((string)$targetAdmin['role']) !== 'admin') {
                        $pdo->rollBack();
                        $error = 'Selected account is not currently assigned as a System Administrator.';
                    } elseif ($remainingActiveAdmins < 1) {
                        $pdo->rollBack();
                        $error = 'Cannot revoke administrator privileges: at least one active System Administrator account must remain.';
                    } else {
                        $upd = $pdo->prepare("UPDATE users SET role = 'user', updated_at = NOW() WHERE id = ? AND role = 'admin'");
                        $upd->execute([$targetId]);

                        if ($upd->rowCount() > 0) {
                            createNotification(
                                $pdo,
                                $targetId,
                                "Your FindItBack System Administrator privileges were revoked by " . currentUserName() . ". Reason: {$revokeReason}",
                                null,
                                'dashboard.php',
                                'System Administrator Role Ended',
                                false
                            );

                            $pdo->commit();

                            logAudit(
                                $pdo,
                                $actorId,
                                'revoke_admin',
                                'user',
                                $targetId,
                                "Revoked System Administrator role from {$targetAdmin['name']} ({$targetAdmin['email']}). Reason: {$revokeReason}"
                            );

                            $success = 'System Administrator privileges revoked for <strong>' . htmlspecialchars((string)$targetAdmin['name'], ENT_QUOTES, 'UTF-8') . '</strong>. The account remains active as a standard campus staff account.';
                        } else {
                            $pdo->rollBack();
                            $error = 'Unable to revoke administrator privileges right now.';
                        }
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Admin revoke error: ' . $e->getMessage());
                    $error = 'Failed to revoke System Administrator role due to a system error.';
                }
            }
        } else {
            $error = 'Unsupported admin assignment action requested.';
        }
    }
}

// Fetch current administrators
$adminStmt = $pdo->prepare(
    "SELECT id, name, student_id, email, user_type, department_office, position,
            account_status, verification_status, email_verification_status, created_at, updated_at
     FROM users
     WHERE role = 'admin'
     ORDER BY CASE WHEN id = ? THEN 0 ELSE 1 END,
              CASE WHEN account_status = 'active' THEN 0 ELSE 1 END,
              name ASC"
);
$adminStmt->execute([$actorId]);
$adminAccounts = $adminStmt->fetchAll(PDO::FETCH_ASSOC);

$activeAdminCount = 0;
foreach ($adminAccounts as $adm) {
    if (strtolower((string)($adm['account_status'] ?? 'active')) === 'active') {
        $activeAdminCount++;
    }
}

// Fetch active, fully verified staff eligible for System Administrator promotion
$eligibleStaff = $pdo->query(
    "SELECT id, name, student_id, email, role, department_office, position
     FROM users
     WHERE role != 'admin'
       AND user_type = 'staff'
       AND account_status = 'active'
       AND verification_status = 'verified'
       AND email_verification_status = 'verified'
     ORDER BY name ASC
     LIMIT 200"
)->fetchAll(PDO::FETCH_ASSOC);

// Count non-admin staff accounts still needing verification so admins understand why the dropdown might be empty
$pendingStaffReviewCount = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM users
     WHERE role != 'admin'
       AND user_type = 'staff'
       AND account_status = 'active'
       AND (verification_status != 'verified' OR email_verification_status != 'verified')"
)->fetchColumn();

// Fetch recent admin role audit events
$adminAuditLogs = $pdo->query(
    "SELECT a.*, actor.name AS actor_name
     FROM audit_logs a
     LEFT JOIN users actor ON a.actor_user_id = actor.id
     WHERE a.action IN ('promote_admin', 'revoke_admin', 'initial_admin_setup')
     ORDER BY a.created_at DESC, a.id DESC
     LIMIT 10"
)->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Admin Role Assignment - FindItBack';
$footerMode = 'none';
require __DIR__ . '/includes/header.php';
?>

<div class="fib-page fib-page-wide">

    <header class="fib-page-header">
        <div>
            <span class="fib-eyebrow">System Governance &amp; Access Control</span>
            <h1 class="fib-page-title">Admin Role Assignment</h1>
            <p class="fib-page-subtitle">Promote active, verified CTU staff/faculty accounts to System Administrator or review existing administrator access.</p>
        </div>
        <div class="fib-header-actions">
            <a href="<?= BASE_URL ?>admin/ssg_accounts.php" class="fib-btn fib-btn-outline fib-btn-sm">
                <?= renderIcon('shield', '', 14) ?> SSG Accounts
            </a>
            <a href="<?= BASE_URL ?>admin/users.php?user_type=staff" class="fib-btn fib-btn-outline fib-btn-sm">
                <?= renderIcon('users', '', 14) ?> Staff Directory
            </a>
            <a href="<?= BASE_URL ?>admin/index.php" class="fib-btn fib-btn-soft fib-btn-sm">
                Admin Dashboard
            </a>
        </div>
    </header>

    <?php if ($error !== ''): ?>
        <div class="fib-alert fib-alert-danger" role="alert">
            <?= renderIcon('alert', '', 18) ?>
            <div class="fib-alert-body"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
    <?php endif; ?>

    <?php if ($success !== ''): ?>
        <div class="fib-alert fib-alert-success" role="status">
            <?= renderIcon('check', '', 18) ?>
            <div class="fib-alert-body"><?= $success ?></div>
        </div>
    <?php endif; ?>

    <section class="fib-stats-grid-3" aria-label="Administrator Summary">
        <div class="fib-stat-card">
            <span class="fib-stat-label">Active System Administrators</span>
            <span class="fib-stat-value" style="color:var(--fib-primary);"><?= $activeAdminCount ?></span>
            <span class="fib-stat-hint">Accounts holding full governance rights</span>
        </div>

        <div class="fib-stat-card accent-success">
            <span class="fib-stat-label">Eligible Verified Staff</span>
            <span class="fib-stat-value" style="color:var(--fib-success-text);"><?= count($eligibleStaff) ?></span>
            <span class="fib-stat-hint">Active staff with verified ID &amp; email</span>
        </div>

        <div class="fib-stat-card accent-warning">
            <span class="fib-stat-label">Staff Awaiting Verification</span>
            <span class="fib-stat-value" style="color:var(--fib-warning-text);"><?= $pendingStaffReviewCount ?></span>
            <span class="fib-stat-hint">Require ID or email approval in User Management</span>
        </div>
    </section>

    <section class="fib-card fib-card-pad" style="margin-bottom:24px;">
        <h2 class="fib-card-title">Promote Verified Staff to System Administrator</h2>
        <p class="fib-card-subtitle" style="margin-bottom:16px;">
            Only active CTU staff or faculty accounts with both an approved Institutional ID and verified personal email may be elevated to System Administrator. Student accounts and SSG officers are managed separately under <a href="<?= BASE_URL ?>admin/ssg_accounts.php" style="color:var(--fib-primary); font-weight:700; text-decoration:underline;">SSG Accounts</a>.
        </p>

        <?php if (empty($eligibleStaff)): ?>
            <div class="fib-alert fib-alert-info" style="margin-bottom:16px;">
                <div class="fib-alert-body" style="justify-content:space-between; align-items:center; flex-wrap:wrap;">
                    <div style="display:flex; align-items:flex-start; gap:10px;">
                        <?= renderIcon('info', '', 17) ?>
                        <div>
                            <strong style="display:block;">No Eligible Verified Staff Available in Dropdown</strong>
                            <span>Register or verify a CTU staff account's ID and email in User Management first, or look up an account directly below.</span>
                        </div>
                    </div>
                    <a href="<?= BASE_URL ?>admin/users.php?user_type=staff" class="fib-btn fib-btn-soft fib-btn-xs">
                        Review Staff in User Management <?= renderIcon('arrow-right', '', 12) ?>
                    </a>
                </div>
            </div>
        <?php endif; ?>

        <form method="POST" action="<?= htmlspecialchars(BASE_URL . 'create_admin.php', ENT_QUOTES, 'UTF-8') ?>" class="fib-form-stack" data-confirm-message="Grant System Administrator access to the selected verified staff account?">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="promote_admin">

            <div class="fib-grid-3">
                <div>
                    <label for="user_id" class="fib-label">Select Eligible Verified Staff</label>
                    <select id="user_id" name="user_id" class="fib-select">
                        <option value="">-- Choose verified staff account --</option>
                        <?php foreach ($eligibleStaff as $staff): ?>
                            <option value="<?= (int)$staff['id'] ?>">
                                <?= htmlspecialchars((string)$staff['name'], ENT_QUOTES, 'UTF-8') ?>
                                (<?= htmlspecialchars((string)($staff['student_id'] ?: $staff['email']), ENT_QUOTES, 'UTF-8') ?>
                                <?= !empty($staff['department_office']) ? ' · ' . htmlspecialchars((string)$staff['department_office'], ENT_QUOTES, 'UTF-8') : '' ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label for="lookup_identifier" class="fib-label">Or Lookup Staff by Email / Staff ID</label>
                    <input
                        type="text"
                        id="lookup_identifier"
                        name="lookup_identifier"
                        class="fib-input"
                        placeholder="e.g. staff@ctu.edu.ph or EMP-1024"
                        maxlength="120"
                    >
                </div>

                <div>
                    <label for="assignment_notes" class="fib-label">Assignment Reason / Office Note <span style="font-weight:400; color:var(--fib-muted);">(Optional)</span></label>
                    <input
                        type="text"
                        id="assignment_notes"
                        name="assignment_notes"
                        class="fib-input"
                        placeholder="e.g. Designated Campus MIS / OSA Adviser"
                        maxlength="255"
                    >
                </div>
            </div>

            <div class="fib-subpanel" style="display:flex; justify-content:space-between; align-items:center; gap:14px; flex-wrap:wrap;">
                <label style="display:flex; align-items:flex-start; gap:9px; font-size:13px; color:var(--fib-ink); cursor:pointer; margin:0;">
                    <input type="checkbox" name="confirm_promote" value="1" required style="width:16px; height:16px; margin-top:2px; accent-color:var(--fib-primary); flex-shrink:0;">
                    <span>I confirm that this CTU staff member is authorized to hold System Administrator privileges (User Verification, SSG Role Control, System Settings, and Audit Logs).</span>
                </label>

                <button type="submit" class="fib-btn fib-btn-primary">
                    <?= renderIcon('shield', '', 15) ?> Assign Administrator Role
                </button>
            </div>
        </form>
    </section>

    <section class="fib-card" style="margin-bottom:24px;">
        <div class="fib-card-header">
            <div>
                <h2 class="fib-card-title">Current System Administrators (<?= count($adminAccounts) ?>)</h2>
                <p class="fib-card-subtitle">Active and historical accounts assigned with System Administrator role.</p>
            </div>
        </div>

        <div class="fib-table-wrap">
            <table class="fib-table" style="min-width:860px;">
                <thead>
                    <tr>
                        <th>Administrator Name &amp; ID</th>
                        <th>Email &amp; Office Assignment</th>
                        <th>Verification &amp; Status</th>
                        <th>Account Role Control</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($adminAccounts)): ?>
                        <tr>
                            <td colspan="4" style="padding:36px 20px; text-align:center; color:var(--fib-muted);">
                                No administrator accounts found.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($adminAccounts as $adm): ?>
                            <?php
                            $isSelf = ((int)$adm['id'] === $actorId);
                            $admAccStatus = strtolower((string)($adm['account_status'] ?? 'active'));
                            $admIdVerified = strtolower((string)($adm['verification_status'] ?? 'pending')) === 'verified';
                            $admEmailVerified = strtolower((string)($adm['email_verification_status'] ?? 'unverified')) === 'verified';
                            $canRevokeThisAdmin = !$isSelf && $admAccStatus === 'active' && $activeAdminCount > 1;
                            ?>
                            <tr>
                                <td>
                                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin-bottom:2px;">
                                        <strong style="color:var(--fib-ink); font-size:13.5px;"><?= htmlspecialchars((string)$adm['name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                        <?php if ($isSelf): ?>
                                            <span class="fib-badge fib-badge-info fib-badge-upper">YOU</span>
                                        <?php endif; ?>
                                        <span class="fib-badge fib-badge-danger">Admin</span>
                                    </div>
                                    <span style="font-size:12px; color:var(--fib-primary); font-weight:700; display:block;">
                                        <?= !empty($adm['student_id']) ? 'ID: ' . htmlspecialchars((string)$adm['student_id'], ENT_QUOTES, 'UTF-8') : 'Primary System Account #' . (int)$adm['id'] ?>
                                    </span>
                                    <small style="color:var(--fib-muted); font-size:11px;">
                                        Joined <?= date('M d, Y', strtotime((string)$adm['created_at'])) ?>
                                    </small>
                                </td>

                                <td>
                                    <strong style="color:var(--fib-ink); font-size:12.5px; display:block;"><?= htmlspecialchars((string)$adm['email'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <span style="font-size:12px; color:var(--fib-muted); display:block; margin-top:2px;">
                                        <?= htmlspecialchars((string)($adm['department_office'] ?: 'Campus Administration'), ENT_QUOTES, 'UTF-8') ?>
                                        <?= !empty($adm['position']) ? ' · ' . htmlspecialchars((string)$adm['position'], ENT_QUOTES, 'UTF-8') : '' ?>
                                    </span>
                                </td>

                                <td>
                                    <div style="display:flex; gap:6px; flex-wrap:wrap;">
                                        <span class="fib-badge <?= $admAccStatus === 'active' ? 'fib-badge-success' : 'fib-badge-danger' ?>">
                                            <?= htmlspecialchars(ucfirst($admAccStatus), ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                        <span class="fib-badge <?= $admIdVerified ? 'fib-badge-success' : 'fib-badge-warning' ?>">
                                            <?= $admIdVerified ? 'ID Verified' : 'ID Unverified' ?>
                                        </span>
                                        <span class="fib-badge <?= $admEmailVerified ? 'fib-badge-success' : 'fib-badge-warning' ?>">
                                            <?= $admEmailVerified ? 'Email Verified' : 'Email Unverified' ?>
                                        </span>
                                    </div>
                                </td>

                                <td>
                                    <?php if ($isSelf): ?>
                                        <span style="font-size:12px; color:var(--fib-muted);">Current signed-in administrator (self-revocation disabled).</span>
                                    <?php elseif ($admAccStatus !== 'active'): ?>
                                        <span style="font-size:12px; color:var(--fib-muted);">Account is inactive; manage status in <a href="<?= BASE_URL ?>admin/users.php" style="color:var(--fib-primary); font-weight:700;">User Management</a>.</span>
                                    <?php elseif ($activeAdminCount <= 1): ?>
                                        <span style="font-size:12px; color:var(--fib-muted);">Protected: at least one active administrator is required.</span>
                                    <?php else: ?>
                                        <details class="fib-details-box">
                                            <summary style="color:var(--fib-danger-text);">Revoke Admin Access...</summary>
                                            <form method="POST" action="<?= htmlspecialchars(BASE_URL . 'create_admin.php', ENT_QUOTES, 'UTF-8') ?>" class="fib-details-panel" data-confirm-message="Revoke System Administrator privileges for <?= htmlspecialchars((string)$adm['name'], ENT_QUOTES, 'UTF-8') ?>?">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="revoke_admin">
                                                <input type="hidden" name="user_id" value="<?= (int)$adm['id'] ?>">
                                                <input
                                                    type="text"
                                                    name="revoke_reason"
                                                    class="fib-input"
                                                    style="padding:6px 8px; font-size:12px;"
                                                    placeholder="Reason for revocation (min 5 chars)..."
                                                    aria-label="Revocation reason for <?= htmlspecialchars((string)$adm['name'], ENT_QUOTES, 'UTF-8') ?>"
                                                    minlength="5"
                                                    maxlength="255"
                                                    required
                                                >
                                                <label style="display:flex; align-items:flex-start; gap:6px; font-size:11px; color:var(--fib-ink); cursor:pointer;">
                                                    <input type="checkbox" name="confirm_revoke" value="1" required style="margin-top:2px;">
                                                    <span>Confirm returning account to standard campus role</span>
                                                </label>
                                                <button type="submit" class="fib-btn fib-btn-danger fib-btn-xs">Confirm Revoke</button>
                                            </form>
                                        </details>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="fib-card">
        <div class="fib-card-header">
            <div>
                <h2 class="fib-card-title">Recent Admin Assignment Audit Trail</h2>
                <p class="fib-card-subtitle">Latest administrator role grants and changes logged by the system.</p>
            </div>
            <a href="<?= BASE_URL ?>admin/audit_logs.php" class="fib-btn fib-btn-outline fib-btn-xs">
                Open Full Audit Logs <?= renderIcon('arrow-right', '', 12) ?>
            </a>
        </div>

        <div class="fib-table-wrap">
            <table class="fib-table">
                <thead>
                    <tr>
                        <th>Timestamp</th>
                        <th>Action</th>
                        <th>Performed By</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($adminAuditLogs)): ?>
                        <tr>
                            <td colspan="4" style="padding:28px 20px; text-align:center; color:var(--fib-muted);">
                                No admin assignment events logged yet.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($adminAuditLogs as $log): ?>
                            <tr>
                                <td style="white-space:nowrap; font-size:12px; color:var(--fib-muted);">
                                    <?= date('M d, Y · g:i A', strtotime((string)$log['created_at'])) ?>
                                </td>
                                <td>
                                    <span class="fib-badge <?= ($log['action'] ?? '') === 'revoke_admin' ? 'fib-badge-warning' : 'fib-badge-primary' ?>">
                                        <?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$log['action'])), ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td style="font-size:12.5px; font-weight:600; color:var(--fib-ink);">
                                    <?= htmlspecialchars((string)($log['actor_name'] ?: 'System'), ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td style="font-size:12.5px; color:var(--fib-text);">
                                    <?= htmlspecialchars((string)($log['details'] ?? '—'), ENT_QUOTES, 'UTF-8') ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
