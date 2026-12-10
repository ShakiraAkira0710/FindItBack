<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/mailer.php';

requireAdmin();

$error = '';
$success = '';

// Handle actions: verification moderation, identity correction, status control, password reset
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token invalid or expired. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';
        $targetUserId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
        $adminNotes = trim($_POST['admin_notes'] ?? '');
        $submittedPrintedName = trim($_POST['id_printed_name'] ?? '');

        if (!$targetUserId) {
            $error = 'Invalid user account specified.';
        } else {
            $uStmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
            $uStmt->execute([$targetUserId]);
            $targetUser = $uStmt->fetch(PDO::FETCH_ASSOC);

            if (!$targetUser) {
                $error = 'User account not found.';
            } elseif ($action === 'verify_approve') {
                $finalPrintedName = $submittedPrintedName !== '' ? $submittedPrintedName : ($targetUser['id_printed_name'] ?? null);
                $matchInfo = compareInstitutionalNames((string)$targetUser['name'], $finalPrintedName);

                $stmt = $pdo->prepare('
                    UPDATE users
                    SET verification_status = "verified",
                        id_printed_name = ?,
                        verification_notes = ?,
                        verified_at = NOW(),
                        verified_by = ?
                    WHERE id = ?
                ');
                $noteToSave = $adminNotes !== '' ? $adminNotes : 'Identity verified by administration.';
                $stmt->execute([$finalPrintedName, $noteToSave, currentUserId(), $targetUserId]);

                createNotification(
                    $pdo,
                    $targetUserId,
                    "Congratulations! Your institutional identity has been verified by the CTU Daanbantayan administrator. You now have full access to report items and file ownership claims (provided your personal email is also verified).",
                    null,
                    'profile.php',
                    'Identity Verification Approved'
                );

                logAudit(
                    $pdo,
                    currentUserId(),
                    'verify_user_approve',
                    'user',
                    $targetUserId,
                    "Approved identity verification for {$targetUser['name']} (Match: {$matchInfo['label']})"
                );
                sendUserEventEmail($pdo, $targetUserId, [
                    'event_key'   => 'account_id_verified',
                    'entity_type' => 'user',
                    'entity_id'   => $targetUserId,
                    'subject'     => 'FindItBack Account Identity Verified',
                    'badge'       => 'Identity Approved',
                    'headline'    => 'Your Institutional ID Has Been Verified',
                    'intro'       => 'Your CTU Daanbantayan identity verification was approved. Once your personal email is verified, you can submit lost-item reports and ownership claims.',
                    'details'     => ['Account Name' => (string)$targetUser['name'], 'Institutional ID' => (string)($targetUser['student_id'] ?? '')],
                    'cta_label'   => 'Go to Profile',
                    'cta_path'    => 'profile.php',
                    'dedup_key'   => "id_verified_{$targetUserId}_" . date('YmdH'),
                ]);
                $success = "User <strong>" . htmlspecialchars($targetUser['name']) . "</strong> identity marked as <strong>Verified</strong> ({$matchInfo['label']}).";

            } elseif ($action === 'verify_resubmit') {
                if ($adminNotes === '') {
                    $error = 'Please provide instructions explaining why an institutional ID resubmission is required.';
                } else {
                    $finalPrintedName = $submittedPrintedName !== '' ? $submittedPrintedName : ($targetUser['id_printed_name'] ?? null);
                    $stmt = $pdo->prepare('
                        UPDATE users
                        SET verification_status = "requires_resubmission",
                            id_printed_name = ?,
                            verification_notes = ?,
                            verified_at = NOW(),
                            verified_by = ?
                        WHERE id = ?
                    ');
                    $stmt->execute([$finalPrintedName, $adminNotes, currentUserId(), $targetUserId]);

                    createNotification(
                        $pdo,
                        $targetUserId,
                        "Action Required: The campus administrator reviewed your institutional identity submission and requested resubmission: " . $adminNotes,
                        null,
                        'profile.php',
                        'ID Resubmission Required'
                    );

                    logAudit($pdo, currentUserId(), 'verify_user_resubmit', 'user', $targetUserId, "Requested ID resubmission for {$targetUser['name']}: {$adminNotes}");
                    sendUserEventEmail($pdo, $targetUserId, [
                        'event_key'   => 'account_id_resubmission',
                        'entity_type' => 'user',
                        'entity_id'   => $targetUserId,
                        'subject'     => 'Action Required: Institutional ID Resubmission — FindItBack',
                        'badge'       => 'Action Required',
                        'headline'    => 'Institutional ID Resubmission Requested',
                        'intro'       => 'An administrator reviewed your identity document and requested an updated ID upload or clarification.',
                        'action_note' => $adminNotes,
                        'cta_label'   => 'Update Profile & Re-Upload ID',
                        'cta_path'    => 'profile.php',
                        'dedup_key'   => '',
                    ]);
                    $success = "Resubmission request sent to <strong>" . htmlspecialchars($targetUser['name']) . "</strong>.";
                }

            } elseif ($action === 'verify_reject') {
                if ($adminNotes === '') {
                    $error = 'Please provide a clear reason for rejecting identity verification.';
                } else {
                    $finalPrintedName = $submittedPrintedName !== '' ? $submittedPrintedName : ($targetUser['id_printed_name'] ?? null);
                    $stmt = $pdo->prepare('
                        UPDATE users
                        SET verification_status = "rejected",
                            id_printed_name = ?,
                            verification_notes = ?,
                            verified_at = NOW(),
                            verified_by = ?
                        WHERE id = ?
                    ');
                    $stmt->execute([$finalPrintedName, $adminNotes, currentUserId(), $targetUserId]);

                    createNotification(
                        $pdo,
                        $targetUserId,
                        "Notice: Your institutional identity verification was declined. Reason: " . $adminNotes,
                        null,
                        'profile.php',
                        'Identity Verification Declined'
                    );

                    logAudit($pdo, currentUserId(), 'verify_user_reject', 'user', $targetUserId, "Rejected identity verification for {$targetUser['name']}: {$adminNotes}");
                    $success = "Verification rejected for <strong>" . htmlspecialchars($targetUser['name']) . "</strong>.";
                }

            } elseif ($action === 'admin_update_identity') {
                $newLegalName = preg_replace('/\s+/', ' ', trim($_POST['legal_name'] ?? ''));
                $newInstId = trim($_POST['institutional_id'] ?? '');
                $newNormalizedId = normalizeInstitutionalId($newInstId);
                $reason = $adminNotes !== '' ? $adminNotes : 'Administrator identity record correction';

                if ($newLegalName === '' || mb_strlen($newLegalName) < 2) {
                    $error = 'Registered legal name cannot be empty.';
                } elseif ($newInstId === '' || $newNormalizedId === '') {
                    $error = 'Institutional ID cannot be empty.';
                } else {
                    try {
                        $pdo->beginTransaction();

                        $dupStmt = $pdo->prepare('SELECT id, name, account_status FROM users WHERE normalized_student_id = ? AND id != ? FOR UPDATE');
                        $dupStmt->execute([$newNormalizedId, $targetUserId]);
                        $dupRow = $dupStmt->fetch(PDO::FETCH_ASSOC);

                        if ($dupRow) {
                            $pdo->rollBack();
                            $error = 'Institutional ID conflict: That normalized ID is already assigned to account #' . (int)$dupRow['id'] . ' (' . $dupRow['account_status'] . '). One institutional ID can belong to only one account.';
                        } else {
                            $upd = $pdo->prepare('
                                UPDATE users
                                SET name = ?,
                                    student_id = ?,
                                    normalized_student_id = ?,
                                    id_printed_name = ?,
                                    verification_notes = CONCAT(COALESCE(NULLIF(verification_notes, ""), ""), CASE WHEN COALESCE(verification_notes, "") = "" THEN "" ELSE " | " END, ?)
                                WHERE id = ?
                            ');
                            $newPrinted = $submittedPrintedName !== '' ? $submittedPrintedName : ($targetUser['id_printed_name'] ?? null);
                            $auditNoteText = '[Admin Correction]: ' . $reason;
                            $upd->execute([$newLegalName, $newInstId, $newNormalizedId, $newPrinted, $auditNoteText, $targetUserId]);

                            $pdo->commit();

                            logAudit(
                                $pdo,
                                currentUserId(),
                                'admin_update_identity',
                                'user',
                                $targetUserId,
                                "Corrected identity record for user #{$targetUserId}: name ['{$targetUser['name']}' -> '{$newLegalName}'], ID ['{$targetUser['student_id']}' -> '{$newInstId}']. Reason: {$reason}"
                            );

                            createNotification(
                                $pdo,
                                $targetUserId,
                                "An administrator updated your official registered identity details on your FindItBack profile. Reason: " . $reason,
                                null,
                                'profile.php',
                                'Identity Profile Updated'
                            );

                            $success = "Official legal name and institutional ID updated for <strong>" . htmlspecialchars($newLegalName) . "</strong> (audit logged).";
                        }
                    } catch (PDOException $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        if ($e->getCode() === '23000') {
                            $error = 'That institutional ID is already registered to another account.';
                        } else {
                            error_log('Admin identity update error: ' . $e->getMessage());
                            $error = 'Unable to update identity details due to a database error.';
                        }
                    }
                }

            } elseif ($action === 'toggle_status') {
                $newStatus = trim($_POST['account_status'] ?? '');

                if (in_array($newStatus, ['active', 'deactivated', 'suspended'], true)) {
                    if ($targetUserId === currentUserId()) {
                        $error = 'You cannot change the status of your own administrator account.';
                    } else {
                        $stmt = $pdo->prepare('UPDATE users SET account_status = ? WHERE id = ?');
                        $stmt->execute([$newStatus, $targetUserId]);

                        $actionMap = [
                            'active'      => 'reactivate_account',
                            'deactivated' => 'deactivate_account',
                            'suspended'   => 'suspend_account',
                        ];
                        $actionType = $actionMap[$newStatus];
                        $reasonText = $adminNotes !== '' ? " Reason: {$adminNotes}" : '';
                        logAudit($pdo, currentUserId(), $actionType, 'user', $targetUserId, "Changed account status to {$newStatus} for {$targetUser['name']}.{$reasonText}");

                        $notifTitles = [
                            'active'      => 'Account Reactivated',
                            'deactivated' => 'Account Deactivated',
                            'suspended'   => 'Account Suspended',
                        ];
                        $notifMsgs = [
                            'active'      => 'Your FindItBack account has been reactivated by the campus administrator.',
                            'deactivated' => 'Your FindItBack account has been deactivated by the campus administrator.' . ($adminNotes !== '' ? ' Note: ' . $adminNotes : ''),
                            'suspended'   => 'Your FindItBack account has been temporarily suspended by the campus administrator.' . ($adminNotes !== '' ? ' Note: ' . $adminNotes : ''),
                        ];
                        createNotification($pdo, $targetUserId, $notifMsgs[$newStatus], null, 'profile.php', $notifTitles[$newStatus]);

                        $success = "Account #{$targetUserId} status changed to <strong>" . htmlspecialchars(ucfirst($newStatus)) . "</strong> (institutional ID uniqueness preserved).";
                    }
                }

            } elseif ($action === 'verify_email') {
                $confirmedFlag = ($_POST['confirm_verify_email'] ?? '') === '1';
                if (($targetUser['account_status'] ?? 'active') !== 'active') {
                    $error = 'Only active user accounts can undergo administrator-assisted email verification.';
                } elseif (($targetUser['email_verification_status'] ?? 'unverified') === 'verified') {
                    $error = 'This user account already has a verified email address.';
                } elseif (!$confirmedFlag) {
                    $error = 'Please check the confirmation box verifying that you confirmed the user\'s email/identity before proceeding.';
                } elseif ($adminNotes === '' || mb_strlen($adminNotes) < 5) {
                    $error = 'Please record a clear verification note (at least 5 characters, e.g., verified CTU ID and email in person).';
                } else {
                    try {
                        $pdo->beginTransaction();
                        $lockUser = $pdo->prepare('SELECT id, name, email, account_status, email_verification_status FROM users WHERE id = ? FOR UPDATE');
                        $lockUser->execute([$targetUserId]);
                        $locked = $lockUser->fetch(PDO::FETCH_ASSOC);

                        if (!$locked || strtolower((string) ($locked['account_status'] ?? 'active')) !== 'active') {
                            $pdo->rollBack();
                            $error = 'Account is missing or inactive.';
                        } elseif (($locked['email_verification_status'] ?? 'unverified') === 'verified') {
                            $pdo->rollBack();
                            $error = 'This account\'s email is already verified.';
                        } else {
                            $upd = $pdo->prepare(
                                "UPDATE users
                                 SET email_verification_status = 'verified',
                                     email_verified_at = NOW(),
                                     email_verification_token = NULL
                                 WHERE id = ?"
                            );
                            $upd->execute([$targetUserId]);

                            createNotification(
                                $pdo,
                                $targetUserId,
                                'Your personal email address was marked verified by the campus administrator (' . $adminNotes . ').',
                                null,
                                'profile.php',
                                'Personal Email Verified by Administrator',
                                true
                            );

                            logAudit(
                                $pdo,
                                currentUserId(),
                                'verify_email',
                                'user',
                                $targetUserId,
                                "Administrator manually verified personal email for {$locked['name']} ({$locked['email']}). Note: {$adminNotes}"
                            );

                            $pdo->commit();
                            sendUserEventEmail($pdo, $targetUserId, [
                                'event_key'   => 'account_email_verified_admin',
                                'entity_type' => 'user',
                                'entity_id'   => $targetUserId,
                                'subject'     => 'FindItBack Email Verification Confirmed',
                                'badge'       => 'Email Verified',
                                'headline'    => 'Personal Email Marked Verified by Administrator',
                                'intro'       => 'An administrator confirmed and verified your personal email address on FindItBack.',
                                'action_note' => $adminNotes,
                                'cta_label'   => 'Open Profile',
                                'cta_path'    => 'profile.php',
                                'dedup_key'   => "email_verified_adm_{$targetUserId}",
                            ]);
                            $success = 'Administrator-assisted email verification completed for <strong>' . htmlspecialchars($locked['name'], ENT_QUOTES, 'UTF-8') . '</strong> (audit logged).';
                        }
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        error_log('Admin verify_email error: ' . $e->getMessage());
                        $error = 'Could not complete administrator email verification right now.';
                    }
                }

            } elseif ($action === 'reset_password') {
                $tempPass = 'CTU@' . bin2hex(random_bytes(3)) . '9aA!';
                $hashed = password_hash($tempPass, PASSWORD_DEFAULT);

                $updateStmt = $pdo->prepare('UPDATE users SET password = ?, password_reset_token = NULL, password_reset_expires = NULL WHERE id = ?');
                $updateStmt->execute([$hashed, $targetUserId]);

                logAudit($pdo, currentUserId(), 'reset_user_password', 'user', $targetUserId, "Generated temporary password for {$targetUser['name']} ({$targetUser['email']})");

                // Note: Temporary password is displayed once to the admin here and NEVER placed in notifications.
                $success = "Temporary password generated for <strong>" . htmlspecialchars($targetUser['name']) . "</strong>: <code style='background:#fef08a; color:#854d0e; padding:3px 8px; border-radius:4px; font-weight:800; font-size:14px;'>" . htmlspecialchars($tempPass) . "</code> (share securely out-of-band; advise immediate password change).";
            }
        }
    }
}

$search = trim($_GET['search'] ?? '');
$filterType = trim($_GET['user_type'] ?? '');
$filterVerification = trim($_GET['verification_status'] ?? '');
$filterAccountStatus = trim($_GET['account_status'] ?? '');
$filterEmailStatus = trim($_GET['email_verification_status'] ?? '');
$filterRole = trim($_GET['role'] ?? '');

$whereSql = " WHERE 1=1";
$params = [];

if ($filterRole !== '') {
    $whereSql .= " AND users.role = ?";
    $params[] = $filterRole;
}

if ($filterType !== '') {
    $whereSql .= " AND users.user_type = ?";
    $params[] = $filterType;
}

if ($filterVerification !== '') {
    $whereSql .= " AND users.verification_status = ?";
    $params[] = $filterVerification;
}

if ($filterAccountStatus !== '') {
    $whereSql .= " AND users.account_status = ?";
    $params[] = $filterAccountStatus;
}

if ($filterEmailStatus !== '') {
    $whereSql .= " AND users.email_verification_status = ?";
    $params[] = $filterEmailStatus;
}

if ($search !== '') {
    $normSearch = normalizeInstitutionalId($search);
    $whereSql .= " AND (users.name LIKE ? ESCAPE '!' OR users.email LIKE ? ESCAPE '!' OR users.student_id LIKE ? ESCAPE '!' OR users.normalized_student_id LIKE ? ESCAPE '!' OR users.contact_number LIKE ? ESCAPE '!' OR users.id_printed_name LIKE ? ESCAPE '!')";
    $term = '%' . escapeLike($search) . '%';
    $normTerm = '%' . escapeLike($normSearch !== '' ? $normSearch : $search) . '%';
    array_push($params, $term, $term, $term, $normTerm, $term, $term);
}

$countSql = "SELECT COUNT(*) FROM users" . $whereSql;
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$totalMatching = (int) $countStmt->fetchColumn();

$perPage = 15;
$totalPages = max(1, (int) ceil($totalMatching / $perPage));
$page = max(1, (int) ($_GET['page'] ?? 1));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$sql = "SELECT users.*,
               verifier.name AS verifier_name,
               (SELECT COUNT(*) FROM items WHERE items.user_id = users.id) AS report_count,
               (SELECT COUNT(*) FROM claims WHERE claims.user_id = users.id) AS claim_count
        FROM users
        LEFT JOIN users verifier ON users.verified_by = verifier.id" . $whereSql . " ORDER BY FIELD(users.verification_status, 'pending', 'requires_resubmission', 'rejected', 'verified'), users.created_at DESC LIMIT " . (int) $perPage . " OFFSET " . (int) $offset;

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch recent verification audit history grouped by target user ID
$historyByUser = [];
$histStmt = $pdo->query("
    SELECT a.entity_id, a.action, a.details, a.created_at, actor.name AS actor_name
    FROM audit_logs a
    LEFT JOIN users actor ON a.actor_user_id = actor.id
    WHERE a.entity_type = 'user'
      AND a.action IN ('verify_user_approve', 'verify_user_resubmit', 'verify_user_reject', 'admin_update_identity', 'suspend_account', 'deactivate_account', 'reactivate_account', 'verify_email')
    ORDER BY a.created_at DESC
    LIMIT 300
");
if ($histStmt) {
    foreach ($histStmt->fetchAll(PDO::FETCH_ASSOC) as $hRow) {
        $uid = (int)$hRow['entity_id'];
        if (!isset($historyByUser[$uid])) {
            $historyByUser[$uid] = [];
        }
        if (count($historyByUser[$uid]) < 5) {
            $historyByUser[$uid][] = $hRow;
        }
    }
}

// Legacy Duplicate Normalized Institutional ID Check (non-destructive reporting only)
$duplicateIds = $pdo->query("
    SELECT normalized_student_id,
           COUNT(*) AS dup_count,
           GROUP_CONCAT(CONCAT('#', id, ' ', name, ' [', account_status, ']') ORDER BY id SEPARATOR '; ') AS accounts
    FROM users
    WHERE normalized_student_id IS NOT NULL AND normalized_student_id != ''
    GROUP BY normalized_student_id
    HAVING dup_count > 1
")->fetchAll(PDO::FETCH_ASSOC);

$totalUsers = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$pendingStudentVerifications = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'user' AND user_type = 'student' AND verification_status = 'pending'")->fetchColumn();
$pendingStaffVerifications = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'user' AND user_type = 'staff' AND verification_status = 'pending'")->fetchColumn();
$resubmitVerifications = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'user' AND verification_status = 'requires_resubmission'")->fetchColumn();

$pageTitle = 'User Management - FindItBack';
$footerMode = 'none';
require __DIR__ . '/../includes/header.php';
?>

<div class="fib-page fib-page-wide">

    <header class="fib-page-header">
        <div>
            <span class="fib-eyebrow">Identity Verification &amp; Security Console</span>
            <h1 class="fib-page-title">Campus User Records &amp; Identity Review</h1>
            <p class="fib-page-subtitle">Review institutional IDs, verify legal name alignment, audit unique ID enforcement, and manage account security.</p>
        </div>

        <div class="fib-header-actions">
            <span class="fib-badge fib-badge-primary" style="padding:7px 12px; font-size:12px;">
                <?= $totalUsers ?> Total Account(s)
            </span>
            <span class="fib-badge <?= empty($duplicateIds) ? 'fib-badge-success' : 'fib-badge-danger' ?>" style="padding:7px 12px; font-size:12px;">
                <?= empty($duplicateIds) ? '0 Duplicate IDs Detected' : count($duplicateIds) . ' Legacy Duplicate ID(s)' ?>
            </span>
            <a href="print_account_verifications.php" target="_blank" class="fib-btn fib-btn-soft fib-btn-sm">
                <?= renderIcon('printer', '', 14) ?> Print Verification Report
            </a>
            <a href="ssg_accounts.php" class="fib-btn fib-btn-outline fib-btn-sm">
                SSG Personnel
            </a>
            <a href="<?= BASE_URL ?>create_admin.php" class="fib-btn fib-btn-primary fib-btn-sm">
                <?= renderIcon('shield', '', 14) ?> Admin Role Assignment
            </a>
        </div>
    </header>

    <?php if (!empty($duplicateIds)): ?>
        <div class="fib-alert fib-alert-danger" role="alert">
            <?= renderIcon('alert', '', 18) ?>
            <div class="fib-alert-body">
                <strong>Duplicate Normalized Institutional ID Report (Requires Manual Review)</strong>
                <span>Legacy records below share the same normalized institutional ID. Existing records are preserved for manual administrator resolution:</span>
                <ul style="margin:6px 0 0 18px; padding:0; font-size:12.5px;">
                    <?php foreach ($duplicateIds as $d): ?>
                        <li><strong><?= htmlspecialchars($d['normalized_student_id']) ?></strong> (<?= (int)$d['dup_count'] ?> accounts): <?= htmlspecialchars($d['accounts']) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($pendingStudentVerifications > 0 || $pendingStaffVerifications > 0 || $resubmitVerifications > 0): ?>
        <div class="fib-alert fib-alert-warning" style="justify-content:space-between; align-items:center; flex-wrap:wrap;">
            <div style="display:flex; align-items:flex-start; gap:10px;">
                <?= renderIcon('clock', '', 20) ?>
                <div class="fib-alert-body">
                    <strong>Identity Verification Queue</strong>
                    <span><?= $pendingStudentVerifications ?> Student(s) pending &middot; <?= $pendingStaffVerifications ?> Staff pending &middot; <?= $resubmitVerifications ?> awaiting resubmission</span>
                </div>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <?php if ($pendingStudentVerifications > 0): ?>
                    <a href="users.php?user_type=student&amp;verification_status=pending" class="fib-btn fib-btn-soft fib-btn-xs">
                        Pending Students (<?= $pendingStudentVerifications ?>)
                    </a>
                <?php endif; ?>
                <?php if ($pendingStaffVerifications > 0): ?>
                    <a href="users.php?user_type=staff&amp;verification_status=pending" class="fib-btn fib-btn-soft fib-btn-xs">
                        Pending Staff (<?= $pendingStaffVerifications ?>)
                    </a>
                <?php endif; ?>
                <?php if ($resubmitVerifications > 0): ?>
                    <a href="users.php?verification_status=requires_resubmission" class="fib-btn fib-btn-warning fib-btn-xs">
                        Resubmissions (<?= $resubmitVerifications ?>)
                    </a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="fib-alert fib-alert-danger" role="alert">
            <?= renderIcon('alert', '', 18) ?>
            <div class="fib-alert-body"><?= htmlspecialchars($error) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="fib-alert fib-alert-success" role="status">
            <?= renderIcon('check', '', 18) ?>
            <div class="fib-alert-body"><?= $success ?></div>
        </div>
    <?php endif; ?>

    <div class="fib-toolbar">
        <form method="GET" action="users.php" class="fib-filter-form">
            <div class="fib-filter-group-grow">
                <label for="search" class="fib-label">Search Name, Printed Name, Email, or ID</label>
                <input
                    type="search"
                    id="search"
                    name="search"
                    class="fib-input"
                    placeholder="Name, email, 8240779, CTU-DB-..."
                    value="<?= htmlspecialchars($search) ?>"
                >
            </div>

            <div class="fib-filter-group">
                <label for="role" class="fib-label">System Role</label>
                <select id="role" name="role" class="fib-select">
                    <option value="">All Roles</option>
                    <option value="user" <?= $filterRole === 'user' ? 'selected' : '' ?>>Campus Users</option>
                    <option value="ssg" <?= $filterRole === 'ssg' ? 'selected' : '' ?>>SSG Custodians</option>
                    <option value="admin" <?= $filterRole === 'admin' ? 'selected' : '' ?>>Administrators</option>
                </select>
            </div>

            <div class="fib-filter-group">
                <label for="user_type" class="fib-label">User Type</label>
                <select id="user_type" name="user_type" class="fib-select">
                    <option value="">All Types</option>
                    <option value="student" <?= $filterType === 'student' ? 'selected' : '' ?>>Students</option>
                    <option value="staff" <?= $filterType === 'staff' ? 'selected' : '' ?>>Staff / Faculty</option>
                </select>
            </div>

            <div class="fib-filter-group">
                <label for="verification_status" class="fib-label">ID Verification</label>
                <select id="verification_status" name="verification_status" class="fib-select">
                    <option value="">All ID Statuses</option>
                    <option value="pending" <?= $filterVerification === 'pending' ? 'selected' : '' ?>>Pending Review</option>
                    <option value="verified" <?= $filterVerification === 'verified' ? 'selected' : '' ?>>Verified</option>
                    <option value="requires_resubmission" <?= $filterVerification === 'requires_resubmission' ? 'selected' : '' ?>>Requires Resubmission</option>
                    <option value="rejected" <?= $filterVerification === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                </select>
            </div>

            <div class="fib-filter-group">
                <label for="email_verification_status" class="fib-label">Email Status</label>
                <select id="email_verification_status" name="email_verification_status" class="fib-select">
                    <option value="">All Emails</option>
                    <option value="verified" <?= $filterEmailStatus === 'verified' ? 'selected' : '' ?>>Verified</option>
                    <option value="unverified" <?= $filterEmailStatus === 'unverified' ? 'selected' : '' ?>>Unverified</option>
                </select>
            </div>

            <div class="fib-filter-group">
                <label for="account_status" class="fib-label">Account Status</label>
                <select id="account_status" name="account_status" class="fib-select">
                    <option value="">All Accounts</option>
                    <option value="active" <?= $filterAccountStatus === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="deactivated" <?= $filterAccountStatus === 'deactivated' ? 'selected' : '' ?>>Deactivated</option>
                    <option value="suspended" <?= $filterAccountStatus === 'suspended' ? 'selected' : '' ?>>Suspended</option>
                </select>
            </div>

            <div class="fib-filter-actions">
                <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                    Filter
                </button>
                <?php if ($filterType !== '' || $filterVerification !== '' || $filterAccountStatus !== '' || $filterEmailStatus !== '' || $filterRole !== '' || $search !== ''): ?>
                    <a href="users.php" class="fib-btn fib-btn-soft fib-btn-sm">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <section class="fib-card">
        <div class="fib-card-header">
            <h2 class="fib-card-title">Campus Directory (<?= count($users) ?> of <?= $totalMatching ?> matching)</h2>
        </div>

        <div class="fib-table-wrap">
            <table class="fib-table" style="min-width:1180px;">
                <thead>
                    <tr>
                        <th>User &amp; Name Comparison</th>
                        <th>Personal Email &amp; Program / Dept</th>
                        <th>Institutional ID Document</th>
                        <th>Verification &amp; History</th>
                        <th>Account Security</th>
                        <th>Moderation &amp; Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($users)): ?>
                        <tr>
                            <td colspan="6" style="padding:20px;">
                                <div class="fib-empty" style="padding:36px 20px;">
                                    <div class="fib-empty-icon"><?= renderIcon('users', '', 24) ?></div>
                                    <h3>No campus accounts found</h3>
                                    <p>No student, staff, SSG, or administrator accounts match the selected filters.</p>
                                    <?php if ($filterType !== '' || $filterVerification !== '' || $filterAccountStatus !== '' || $filterEmailStatus !== '' || $filterRole !== '' || $search !== ''): ?>
                                        <a href="users.php" class="fib-btn fib-btn-outline fib-btn-sm">Reset Filters</a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($users as $u): ?>
                            <?php
                            $vStatus = $u['verification_status'] ?? 'pending';
                            $vBadges = [
                                'verified'              => ['cls' => 'fib-badge-success', 'label' => 'ID Verified'],
                                'pending'               => ['cls' => 'fib-badge-warning', 'label' => 'Pending Review'],
                                'requires_resubmission' => ['cls' => 'fib-badge-warning', 'label' => 'Needs Resubmit'],
                                'rejected'              => ['cls' => 'fib-badge-danger',  'label' => 'ID Rejected'],
                            ];
                            $vBadge = $vBadges[$vStatus] ?? $vBadges['pending'];

                            $emailVerified = ($u['email_verification_status'] ?? 'unverified') === 'verified';
                            $accStatus = strtolower($u['account_status'] ?? 'active');
                            $accBadgeCls = match ($accStatus) {
                                'active'    => 'fib-badge-success',
                                'suspended' => 'fib-badge-danger',
                                default     => 'fib-badge-neutral',
                            };

                            $uType = $u['user_type'] ?? 'student';
                            $nameMatch = compareInstitutionalNames((string)$u['name'], $u['id_printed_name'] ?? null);
                            $matchCls = match ($nameMatch['status']) {
                                'exact'      => 'fib-badge-success',
                                'compatible' => 'fib-badge-info',
                                'partial'    => 'fib-badge-warning',
                                'mismatch'   => 'fib-badge-danger',
                                default      => 'fib-badge-neutral',
                            };

                            $avatarRel = $u['profile_picture'] ?? '';
                            $hasAvatar = $avatarRel !== '' && is_file(__DIR__ . '/../' . $avatarRel);
                            $userHistory = $historyByUser[(int)$u['id']] ?? [];
                            ?>
                            <tr>
                                <td>
                                    <div style="display:flex; gap:10px; align-items:flex-start;">
                                        <?php if ($hasAvatar): ?>
                                            <img src="<?= BASE_URL . htmlspecialchars($avatarRel) ?>" alt="Profile avatar" style="width:38px; height:38px; border-radius:50%; object-fit:cover; border:1px solid var(--fib-border); flex-shrink:0;">
                                        <?php else: ?>
                                            <div style="width:38px; height:38px; border-radius:50%; background:var(--fib-primary-soft); color:var(--fib-primary); display:flex; align-items:center; justify-content:center; font-weight:800; font-size:13px; flex-shrink:0; border:1px solid var(--fib-primary-border);">
                                                <?= htmlspecialchars(strtoupper(substr((string)$u['name'], 0, 1))) ?>
                                            </div>
                                        <?php endif; ?>
                                        <div>
                                            <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin-bottom:3px;">
                                                <strong style="color:var(--fib-ink); font-size:13.5px;"><?= htmlspecialchars($u['name']) ?></strong>
                                                <?php if ((int)$u['id'] === currentUserId()): ?>
                                                    <span class="fib-badge fib-badge-info fib-badge-upper">YOU</span>
                                                <?php endif; ?>
                                                <?php if (($u['role'] ?? 'user') === 'ssg'): ?>
                                                    <span class="fib-badge fib-badge-info">SSG Custodian</span>
                                                <?php elseif (($u['role'] ?? 'user') === 'admin'): ?>
                                                    <span class="fib-badge fib-badge-danger">Admin</span>
                                                <?php endif; ?>
                                                <span class="fib-badge <?= $uType === 'staff' ? 'fib-badge-success' : 'fib-badge-primary' ?>">
                                                    <?= htmlspecialchars(ucfirst($uType)) ?>
                                                </span>
                                            </div>
                                            <div style="font-size:12px; color:var(--fib-primary); font-weight:700;">
                                                <?= $uType === 'staff' ? 'Staff ID' : 'Student ID' ?>: <?= htmlspecialchars($u['student_id'] ?: 'Not Specified') ?>
                                            </div>
                                            <?php if (!empty($u['normalized_student_id'])): ?>
                                                <div style="font-size:10.5px; color:var(--fib-muted);">Normalized Key: <code><?= htmlspecialchars($u['normalized_student_id']) ?></code></div>
                                            <?php endif; ?>
                                            <div class="fib-subpanel" style="margin-top:6px; padding:7px 9px; font-size:11px;">
                                                <div style="color:var(--fib-text);"><strong>Printed on ID:</strong> <?= !empty($u['id_printed_name']) ? htmlspecialchars($u['id_printed_name']) : '<em>Not recorded</em>' ?></div>
                                                <span class="fib-badge <?= $matchCls ?>" style="margin-top:4px;">
                                                    <?= htmlspecialchars($nameMatch['label']) ?>
                                                </span>
                                            </div>
                                            <small style="color:var(--fib-muted); font-size:11px; display:block; margin-top:4px;">
                                                Role: <?= htmlspecialchars($u['role']) ?> &middot; Joined <?= date('M d, Y', strtotime($u['created_at'])) ?>
                                            </small>
                                        </div>
                                    </div>
                                </td>

                                <td>
                                    <span style="color:var(--fib-ink); font-weight:600; display:block; font-size:12.5px;"><?= htmlspecialchars($u['email']) ?></span>
                                    <span class="fib-badge <?= $emailVerified ? 'fib-badge-success' : 'fib-badge-danger' ?>" style="margin:5px 0;">
                                        <?= $emailVerified ? 'Personal Email Verified' : 'Email Unverified' ?>
                                    </span>
                                    <?php if (!empty($u['contact_number'])): ?>
                                        <span style="font-size:11.5px; color:var(--fib-text); display:block; margin-top:2px;"><?= htmlspecialchars($u['contact_number']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($uType === 'student'): ?>
                                        <span style="font-size:11.5px; color:var(--fib-muted); display:block; margin-top:4px;">
                                            <?= htmlspecialchars($u['academic_program'] ?: 'Program N/A') ?>
                                            <?= !empty($u['year_level']) ? '(' . htmlspecialchars($u['year_level']) . ')' : '' ?>
                                            <?= !empty($u['section']) ? '&middot; Sec ' . htmlspecialchars($u['section']) : '' ?>
                                        </span>
                                        <?php if (!empty($u['department_office'])): ?>
                                            <span style="font-size:11px; color:var(--fib-muted); display:block;"><?= htmlspecialchars($u['department_office']) ?></span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="font-size:11.5px; color:var(--fib-muted); display:block; margin-top:4px;">
                                            <?= htmlspecialchars($u['department_office'] ?: 'Department N/A') ?> &middot; <?= htmlspecialchars($u['position'] ?: 'Position N/A') ?>
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php if (!empty($u['id_image'])): ?>
                                        <?php $idDocFile = basename($u['id_image']); ?>
                                        <a
                                            href="<?= BASE_URL ?>serve_file.php?type=id_document&amp;file=<?= urlencode($idDocFile) ?>"
                                            target="_blank"
                                            class="fib-btn fib-btn-soft fib-btn-xs"
                                        >
                                            <?= renderIcon('id-card', '', 13) ?> Preview ID <?= renderIcon('arrow-up-right', '', 11) ?>
                                        </a>
                                        <small style="display:block; color:var(--fib-muted); font-size:10.5px; margin-top:4px;">Protected private storage</small>
                                    <?php else: ?>
                                        <span style="color:var(--fib-muted); font-size:11.5px; font-style:italic;">No ID document uploaded</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <span class="fib-badge <?= $vBadge['cls'] ?>">
                                        <?= $vBadge['label'] ?>
                                    </span>
                                    <?php if (!empty($u['verified_at'])): ?>
                                        <div style="font-size:11px; color:var(--fib-muted); margin-top:5px; line-height:1.4;">
                                            Reviewed: <?= date('M d, Y g:i A', strtotime($u['verified_at'])) ?>
                                            <?php if (!empty($u['verifier_name'])): ?>
                                                <br>By: <strong><?= htmlspecialchars($u['verifier_name']) ?></strong>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($u['verification_notes'])): ?>
                                        <div style="font-size:11px; color:var(--fib-warning-text); background:var(--fib-warning-bg); padding:5px 8px; border-radius:var(--fib-radius-sm); margin-top:6px; border:1px solid var(--fib-warning-border); max-width:220px;">
                                            <?= htmlspecialchars($u['verification_notes']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <div style="font-size:11px; color:var(--fib-muted); margin-top:6px;">
                                        <?= (int)$u['report_count'] ?> reports &middot; <?= (int)$u['claim_count'] ?> claims
                                    </div>
                                    <?php if (!empty($userHistory)): ?>
                                        <details class="fib-details-box" style="margin-top:6px;">
                                            <summary>Verification History (<?= count($userHistory) ?>)</summary>
                                            <div class="fib-details-panel" style="max-width:240px; font-size:11px; color:var(--fib-text);">
                                                <?php foreach ($userHistory as $h): ?>
                                                    <div style="padding-bottom:4px; border-bottom:1px dashed var(--fib-border);">
                                                        <strong><?= htmlspecialchars($h['action']) ?></strong>
                                                        <span style="color:var(--fib-muted);">&middot; <?= date('M d, H:i', strtotime($h['created_at'])) ?></span>
                                                        <div><?= htmlspecialchars($h['details']) ?></div>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </details>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <span class="fib-badge <?= $accBadgeCls ?>">
                                        <?= ucfirst($accStatus) ?>
                                    </span>
                                    <?php if ((int)$u['id'] !== currentUserId()): ?>
                                        <form method="POST" style="margin-top:8px; display:flex; flex-direction:column; gap:5px; max-width:150px;">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <select name="account_status" class="fib-select" style="padding:5px 7px; font-size:11.5px;" aria-label="Account status for <?= htmlspecialchars($u['name']) ?>">
                                                <option value="active" <?= $accStatus === 'active' ? 'selected' : '' ?>>Active</option>
                                                <option value="suspended" <?= $accStatus === 'suspended' ? 'selected' : '' ?>>Suspended</option>
                                                <option value="deactivated" <?= $accStatus === 'deactivated' ? 'selected' : '' ?>>Deactivated</option>
                                            </select>
                                            <input type="text" name="admin_notes" class="fib-input" placeholder="Optional reason..." aria-label="Status change reason for <?= htmlspecialchars($u['name']) ?>" style="padding:5px 7px; font-size:11px;">
                                            <button type="submit" data-confirm-message="Apply account status update for this user?" class="fib-btn fib-btn-outline fib-btn-xs">
                                                Update Status
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <div style="display:flex; flex-direction:column; gap:6px; min-width:205px;">

                                        <?php if ($vStatus !== 'verified'): ?>
                                            <form method="POST" class="fib-details-panel" style="background:var(--fib-success-bg); border-color:var(--fib-success-border); margin-top:0;">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                <input type="hidden" name="action" value="verify_approve">
                                                <input
                                                    type="text"
                                                    name="id_printed_name"
                                                    class="fib-input"
                                                    style="padding:5px 7px; font-size:11.5px;"
                                                    value="<?= htmlspecialchars($u['id_printed_name'] ?? $u['name']) ?>"
                                                    placeholder="Exact name printed on ID"
                                                    aria-label="Printed name on ID for <?= htmlspecialchars($u['name']) ?>"
                                                >
                                                <input
                                                    type="text"
                                                    name="admin_notes"
                                                    class="fib-input"
                                                    style="padding:5px 7px; font-size:11.5px;"
                                                    placeholder="Approval notes (optional)"
                                                    aria-label="Verification approval notes for <?= htmlspecialchars($u['name']) ?>"
                                                >
                                                <button
                                                    type="submit"
                                                    class="fib-btn fib-btn-success fib-btn-xs fib-btn-block"
                                                    data-confirm-message="Confirm manual verification for <?= htmlspecialchars($u['name'], ENT_QUOTES, 'UTF-8') ?>?"
                                                >
                                                    Approve Identity
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                        <?php if (!$emailVerified && $accStatus === 'active' && ($u['role'] ?? 'user') !== 'admin'): ?>
                                            <details class="fib-details-box">
                                                <summary style="color:var(--fib-info-text);">Verify Personal Email...</summary>
                                                <form method="POST" class="fib-details-panel">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                    <input type="hidden" name="action" value="verify_email">
                                                    <label style="display:flex; align-items:flex-start; gap:6px; font-size:11px; color:var(--fib-ink); cursor:pointer;">
                                                        <input type="checkbox" name="confirm_verify_email" value="1" required style="margin-top:2px;">
                                                        <span>Confirm user's personal email &amp; campus identity were verified in person</span>
                                                    </label>
                                                    <input
                                                        type="text"
                                                        name="admin_notes"
                                                        class="fib-input"
                                                        style="padding:5px 7px; font-size:11.5px;"
                                                        placeholder="Verification basis (required, e.g. In-person ID check)..."
                                                        aria-label="Email verification basis for <?= htmlspecialchars($u['name']) ?>"
                                                        minlength="5"
                                                        maxlength="200"
                                                        required
                                                    >
                                                    <button
                                                        type="submit"
                                                        class="fib-btn fib-btn-info fib-btn-xs"
                                                        data-confirm-message="Verify personal email address for <?= htmlspecialchars($u['name'], ENT_QUOTES, 'UTF-8') ?>?"
                                                    >
                                                        Verify Email (Audit Logged)
                                                    </button>
                                                </form>
                                            </details>
                                        <?php endif; ?>

                                        <?php if ($vStatus !== 'requires_resubmission'): ?>
                                            <details class="fib-details-box">
                                                <summary style="color:var(--fib-warning-text);">Request Resubmission...</summary>
                                                <form method="POST" class="fib-details-panel">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                    <input type="hidden" name="action" value="verify_resubmit">
                                                    <input
                                                        type="text"
                                                        name="id_printed_name"
                                                        class="fib-input"
                                                        style="padding:5px 7px; font-size:11.5px;"
                                                        value="<?= htmlspecialchars($u['id_printed_name'] ?? '') ?>"
                                                        placeholder="Name seen on ID (optional)"
                                                        aria-label="Name seen on ID for resubmission request on <?= htmlspecialchars($u['name']) ?>"
                                                    >
                                                    <input
                                                        type="text"
                                                        name="admin_notes"
                                                        class="fib-input"
                                                        style="padding:5px 7px; font-size:11.5px;"
                                                        placeholder="Reason / instructions (required)..."
                                                        aria-label="Resubmission instructions for <?= htmlspecialchars($u['name']) ?>"
                                                        required
                                                    >
                                                    <button type="submit" class="fib-btn fib-btn-warning fib-btn-xs">
                                                        Send Request
                                                    </button>
                                                </form>
                                            </details>
                                        <?php endif; ?>

                                        <?php if ($vStatus !== 'rejected'): ?>
                                            <details class="fib-details-box">
                                                <summary style="color:var(--fib-danger-text);">Reject Identity...</summary>
                                                <form method="POST" class="fib-details-panel">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                    <input type="hidden" name="action" value="verify_reject">
                                                    <input
                                                        type="text"
                                                        name="id_printed_name"
                                                        class="fib-input"
                                                        style="padding:5px 7px; font-size:11.5px;"
                                                        value="<?= htmlspecialchars($u['id_printed_name'] ?? '') ?>"
                                                        placeholder="Name seen on ID (optional)"
                                                        aria-label="Name seen on ID for rejection on <?= htmlspecialchars($u['name']) ?>"
                                                    >
                                                    <input
                                                        type="text"
                                                        name="admin_notes"
                                                        class="fib-input"
                                                        style="padding:5px 7px; font-size:11.5px;"
                                                        placeholder="Rejection reason (required)..."
                                                        aria-label="Identity rejection reason for <?= htmlspecialchars($u['name']) ?>"
                                                        required
                                                    >
                                                    <button type="submit" class="fib-btn fib-btn-danger fib-btn-xs">
                                                        Confirm Reject
                                                    </button>
                                                </form>
                                            </details>
                                        <?php endif; ?>

                                        <details class="fib-details-box">
                                            <summary>Correct Legal Name / ID...</summary>
                                            <form method="POST" class="fib-details-panel">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                <input type="hidden" name="action" value="admin_update_identity">
                                                <input type="text" name="legal_name" class="fib-input" style="padding:5px 7px; font-size:11.5px;" value="<?= htmlspecialchars($u['name']) ?>" required placeholder="Corrected legal name" aria-label="Corrected legal name for <?= htmlspecialchars($u['name']) ?>">
                                                <input type="text" name="institutional_id" class="fib-input" style="padding:5px 7px; font-size:11.5px;" value="<?= htmlspecialchars($u['student_id'] ?? '') ?>" required placeholder="Corrected Student/Staff ID" aria-label="Corrected institutional ID for <?= htmlspecialchars($u['name']) ?>">
                                                <input type="text" name="id_printed_name" class="fib-input" style="padding:5px 7px; font-size:11.5px;" value="<?= htmlspecialchars($u['id_printed_name'] ?? '') ?>" placeholder="Printed name on ID" aria-label="Corrected printed ID name for <?= htmlspecialchars($u['name']) ?>">
                                                <input type="text" name="admin_notes" class="fib-input" style="padding:5px 7px; font-size:11.5px;" placeholder="Correction reason..." aria-label="Identity correction reason for <?= htmlspecialchars($u['name']) ?>" required>
                                                <button type="submit" data-confirm-message="Apply administrator correction to legal name / institutional ID? This is audit logged." class="fib-btn fib-btn-primary fib-btn-xs">
                                                    Save Correction
                                                </button>
                                            </form>
                                        </details>

                                        <form method="POST" data-confirm-message="Generate a temporary password for this user?" style="margin-top:2px;">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                            <input type="hidden" name="action" value="reset_password">
                                            <button type="submit" class="fib-btn fib-btn-soft fib-btn-xs fib-btn-block">
                                                Reset Password
                                            </button>
                                        </form>

                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($totalPages > 1): ?>
            <?php
            $usersQueryBase = array_filter([
                'search' => $search,
                'role' => $filterRole,
                'user_type' => $filterType,
                'verification_status' => $filterVerification,
                'email_verification_status' => $filterEmailStatus,
                'account_status' => $filterAccountStatus,
            ], fn($v) => $v !== '');
            ?>
            <div class="fib-pagination" style="padding:14px 20px; border-top:1px solid var(--fib-border); margin-top:0;">
                <span class="fib-page-info">Showing <?= count($users) ?> of <?= $totalMatching ?> account(s) &middot; Page <?= $page ?> of <?= $totalPages ?></span>
                <div class="fib-page-links">
                    <?php if ($page > 1): ?>
                        <a class="fib-page-btn" href="users.php?<?= htmlspecialchars(http_build_query($usersQueryBase + ['page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>">&larr; Prev</a>
                    <?php else: ?>
                        <span class="fib-page-btn disabled">&larr; Prev</span>
                    <?php endif; ?>
                    <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                        <a class="fib-page-btn <?= $p === $page ? 'active' : '' ?>" href="users.php?<?= htmlspecialchars(http_build_query($usersQueryBase + ['page' => $p]), ENT_QUOTES, 'UTF-8') ?>"><?= $p ?></a>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages): ?>
                        <a class="fib-page-btn" href="users.php?<?= htmlspecialchars(http_build_query($usersQueryBase + ['page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>">Next &rarr;</a>
                    <?php else: ?>
                        <span class="fib-page-btn disabled">Next &rarr;</span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
