<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/mailer.php';

requireAdmin();

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token invalid or expired. Please try again.';
    } else {
        $action = trim($_POST['action'] ?? '');

        if ($action === 'authorize_ssg') {
            $selectedUserId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
            $lookupTerm = trim($_POST['lookup_identifier'] ?? '');
            $designation = trim($_POST['ssg_designation'] ?? 'SSG Property Custodian');
            if ($designation === '') {
                $designation = 'SSG Property Custodian';
            }

            if (mb_strlen($designation) > 100) {
                $error = 'SSG designation must be 100 characters or fewer.';
            } elseif (!$selectedUserId && $lookupTerm === '') {
                $error = 'Select an eligible verified campus account or enter an email / CTU ID number.';
            } else {
                try {
                    $pdo->beginTransaction();

                    if ($selectedUserId) {
                        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
                        $stmt->execute([$selectedUserId]);
                    } else {
                        $normalizedLookup = normalizeInstitutionalId($lookupTerm);
                        $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? OR student_id = ? OR (normalized_student_id IS NOT NULL AND normalized_student_id = ?) LIMIT 1 FOR UPDATE');
                        $stmt->execute([$lookupTerm, $lookupTerm, $normalizedLookup]);
                    }
                    $targetUser = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$targetUser) {
                        $pdo->rollBack();
                        $error = 'Matching campus user account was not found.';
                    } elseif ($targetUser['role'] === 'admin') {
                        $pdo->rollBack();
                        $error = 'System Administrators already hold oversight permissions and cannot be reassigned as SSG Personnel.';
                    } elseif ($targetUser['role'] === 'ssg') {
                        $pdo->rollBack();
                        $error = htmlspecialchars($targetUser['name']) . ' is already authorized as SSG Personnel.';
                    } elseif (($targetUser['account_status'] ?? 'active') !== 'active') {
                        $pdo->rollBack();
                        $error = 'Only active accounts can be granted SSG Custody access.';
                    } elseif (($targetUser['verification_status'] ?? 'pending') !== 'verified') {
                        $pdo->rollBack();
                        $error = 'Account identity must be ID-verified before assigning SSG Office custody permissions.';
                    } else {
                        $actorId = currentUserId();
                        $targetId = (int)$targetUser['id'];
                        $upd = $pdo->prepare(
                            "UPDATE users
                             SET role = 'ssg',
                                 ssg_designation = ?,
                                 ssg_authorized_by = ?,
                                 ssg_authorized_at = NOW(),
                                 updated_at = NOW()
                             WHERE id = ? AND role = 'user'"
                        );
                        $upd->execute([$designation, $actorId, $targetId]);

                        if ($upd->rowCount() > 0) {
                            createNotification(
                                $pdo,
                                $targetId,
                                "Your CTU account has been designated as {$designation}. You now have access to the SSG Lost & Found Custody Portal.",
                                null,
                                'ssg/index.php',
                                'SSG Custody Access Granted',
                                true
                            );
                            $pdo->commit();
                            logAudit($pdo, $actorId, 'authorize_ssg_account', 'user', $targetId, "Authorized {$targetUser['name']} ({$targetUser['email']}) as SSG Personnel ({$designation})");
                            sendUserEventEmail($pdo, $targetId, [
                                'event_key'   => 'ssg_role_granted',
                                'entity_type' => 'user',
                                'entity_id'   => $targetId,
                                'subject'     => 'SSG Custody Portal Access Granted — FindItBack',
                                'badge'       => 'Role Update',
                                'headline'    => 'You Have Been Designated as ' . $designation,
                                'intro'       => 'A FindItBack System Administrator granted your account SSG custody and property management permissions.',
                                'details'     => ['Designation' => $designation],
                                'cta_label'   => 'Open SSG Custody Hub',
                                'cta_path'    => 'ssg/index.php',
                                'dedup_key'   => '',
                            ]);
                            $success = htmlspecialchars($targetUser['name']) . ' is now authorized as ' . htmlspecialchars($designation) . '.';
                        } else {
                            $pdo->rollBack();
                            $error = 'Unable to update account role. Please try again.';
                        }
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('SSG authorize failed: ' . $e->getMessage());
                    $error = 'Authorization failed due to a system error.';
                }
            }
        } elseif ($action === 'update_designation') {
            $targetId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
            $designation = trim($_POST['ssg_designation'] ?? '');

            if (!$targetId || $designation === '' || mb_strlen($designation) > 100) {
                $error = 'Provide a valid SSG designation (1 to 100 characters).';
            } else {
                try {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare("SELECT id, name, email, role, ssg_designation FROM users WHERE id = ? FOR UPDATE");
                    $stmt->execute([$targetId]);
                    $u = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$u || $u['role'] !== 'ssg') {
                        $pdo->rollBack();
                        $error = 'SSG custodian account not found.';
                    } else {
                        $upd = $pdo->prepare("UPDATE users SET ssg_designation = ?, updated_at = NOW() WHERE id = ? AND role = 'ssg'");
                        $upd->execute([$designation, $targetId]);
                        $pdo->commit();
                        logAudit($pdo, currentUserId(), 'update_ssg_designation', 'user', $targetId, "Updated SSG designation for {$u['name']} from '" . ($u['ssg_designation'] ?? 'None') . "' to '{$designation}'");
                        $success = 'Updated SSG designation for ' . htmlspecialchars($u['name']) . '.';
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $error = 'Could not update SSG designation.';
                }
            }
        } elseif ($action === 'revoke_ssg') {
            $targetId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
            $reason = trim($_POST['revoke_reason'] ?? '');

            if (!$targetId) {
                $error = 'Invalid SSG user selection.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare("SELECT id, name, email, role, ssg_designation FROM users WHERE id = ? FOR UPDATE");
                    $stmt->execute([$targetId]);
                    $u = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$u || $u['role'] !== 'ssg') {
                        $pdo->rollBack();
                        $error = 'Selected account is not currently assigned to the SSG custody role.';
                    } else {
                        $upd = $pdo->prepare("UPDATE users SET role = 'user', updated_at = NOW() WHERE id = ? AND role = 'ssg'");
                        $upd->execute([$targetId]);

                        if ($upd->rowCount() > 0) {
                            createNotification(
                                $pdo,
                                $targetId,
                                "Your SSG Office Lost & Found custody authorization has ended. Your regular campus account remains active." . ($reason !== '' ? " Note: {$reason}" : ''),
                                null,
                                'dashboard.php',
                                'SSG Custody Role Ended',
                                true
                            );
                            $pdo->commit();
                            logAudit($pdo, currentUserId(), 'revoke_ssg_account', 'user', $targetId, "Revoked SSG role from {$u['name']} ({$u['email']})" . ($reason !== '' ? ". Reason: {$reason}" : ''));
                            $success = 'SSG custody role revoked for ' . htmlspecialchars($u['name']) . '. Historical intake and verification records remain preserved.';
                        } else {
                            $pdo->rollBack();
                            $error = 'Failed to revoke SSG role.';
                        }
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('SSG revoke failed: ' . $e->getMessage());
                    $error = 'Failed to revoke SSG authorization.';
                }
            }
        } else {
            $error = 'Unsupported action.';
        }
    }
}

$ssgPersonnel = $pdo->query("
    SELECT u.*, auth.name AS authorized_by_name,
           (SELECT COUNT(*) FROM items i WHERE i.received_by = u.id) AS items_received_count,
           (SELECT COUNT(*) FROM claims c WHERE c.reviewed_by = u.id) AS claims_reviewed_count
    FROM users u
    LEFT JOIN users auth ON u.ssg_authorized_by = auth.id
    WHERE u.role = 'ssg'
    ORDER BY u.ssg_authorized_at DESC, u.name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$eligibleUsers = $pdo->query("
    SELECT id, name, email, student_id, user_type, academic_program, department_office
    FROM users
    WHERE role = 'user'
      AND account_status = 'active'
      AND verification_status = 'verified'
    ORDER BY name ASC
    LIMIT 200
")->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'SSG Personnel Authorization - Admin Portal - FindItBack';
$footerMode = 'none';
require __DIR__ . '/../includes/header.php';
?>

<div class="fib-page fib-page-wide">
    <header class="fib-page-header">
        <div>
            <span class="fib-eyebrow">System Administration &amp; Role Control</span>
            <h1 class="fib-page-title">SSG Personnel Management</h1>
            <p class="fib-page-subtitle">Authorize active, verified student officers or staff to operate the SSG Custody Portal, manage designations, or revoke custody privileges.</p>
        </div>
        <div class="fib-header-actions">
            <a href="users.php" class="fib-btn fib-btn-outline fib-btn-sm">User Directory</a>
            <a href="index.php" class="fib-btn fib-btn-soft fib-btn-sm">Admin Dashboard</a>
        </div>
    </header>

    <?php if ($error !== ''): ?>
        <div class="fib-alert fib-alert-danger" role="alert">
            <?= renderIcon('alert', '', 18) ?>
            <div class="fib-alert-body"><?= htmlspecialchars($error) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($success !== ''): ?>
        <div class="fib-alert fib-alert-success" role="status">
            <?= renderIcon('check', '', 18) ?>
            <div class="fib-alert-body"><?= $success ?></div>
        </div>
    <?php endif; ?>

    <section class="fib-card fib-card-pad" style="margin-bottom:24px;">
        <h2 class="fib-card-title">Authorize New SSG Custodian Account</h2>
        <p class="fib-card-subtitle" style="margin-bottom:16px;">Only active, ID-verified campus accounts may be authorized as SSG Office Custodians. Revoking custody access returns the user to standard campus privileges without altering historical audit records.</p>

        <form method="POST" action="ssg_accounts.php" class="fib-grid-3" style="align-items:end;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="authorize_ssg">

            <div>
                <label for="user_id" class="fib-label">Select Verified Account</label>
                <select id="user_id" name="user_id" class="fib-select">
                    <option value="">-- Choose from verified campus directory --</option>
                    <?php foreach ($eligibleUsers as $eu): ?>
                        <option value="<?= (int)$eu['id'] ?>">
                            <?= htmlspecialchars($eu['name']) ?> (<?= htmlspecialchars($eu['student_id'] ?: $eu['email']) ?> &middot; <?= ucfirst($eu['user_type'] ?? 'student') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label for="lookup_identifier" class="fib-label">Or Lookup by Email / CTU ID</label>
                <input
                    type="text"
                    id="lookup_identifier"
                    name="lookup_identifier"
                    class="fib-input"
                    placeholder="e.g. officer@ctu.edu.ph or CTU-2026-01"
                    maxlength="120"
                >
            </div>

            <div>
                <label for="ssg_designation" class="fib-label">Office Designation <span class="fib-req">*</span></label>
                <input
                    type="text"
                    id="ssg_designation"
                    name="ssg_designation"
                    class="fib-input"
                    value="SSG Property Custodian"
                    maxlength="100"
                    required
                >
            </div>

            <div style="grid-column: 1 / -1; display:flex; justify-content:flex-end; margin-top:4px;">
                <button type="submit" class="fib-btn fib-btn-primary">
                    Authorize SSG Custody Access
                </button>
            </div>
        </form>
    </section>

    <section class="fib-card">
        <div class="fib-card-header">
            <div>
                <h2 class="fib-card-title">Authorized SSG Personnel (<?= count($ssgPersonnel) ?>)</h2>
                <p class="fib-card-subtitle">Current SSG officers authorized to receive surrendered items, manage internal inventory, verify claims, and issue release receipts.</p>
            </div>
        </div>

        <?php if (empty($ssgPersonnel)): ?>
            <div class="fib-empty">
                <div class="fib-empty-icon"><?= renderIcon('users', '', 24) ?></div>
                <h3>No SSG Custodians Currently Designated</h3>
                <p style="margin-bottom:0;">Authorize a verified student or staff officer above so the SSG Office can operate daily lost-and-found custody workflows.</p>
            </div>
        <?php else: ?>
            <div class="fib-table-wrap">
                <table class="fib-table" style="min-width:960px;">
                    <thead>
                        <tr>
                            <th>Custodian Name &amp; ID</th>
                            <th>Office Designation &amp; Authorization</th>
                            <th>Custody Activity</th>
                            <th>Account State</th>
                            <th>Admin Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ssgPersonnel as $sp): ?>
                            <tr>
                                <td>
                                    <strong style="color:var(--fib-ink); font-size:13.5px; display:block;"><?= htmlspecialchars($sp['name']) ?></strong>
                                    <span style="font-size:12px; color:var(--fib-primary); font-weight:700; display:block;"><?= htmlspecialchars($sp['student_id'] ?: 'No ID') ?></span>
                                    <span style="font-size:11.5px; color:var(--fib-muted);"><?= htmlspecialchars($sp['email']) ?></span>
                                </td>

                                <td>
                                    <span class="fib-badge fib-badge-info" style="margin-bottom:5px;">
                                        <?= htmlspecialchars($sp['ssg_designation'] ?: 'SSG Property Custodian') ?>
                                    </span>
                                    <div style="font-size:11.5px; color:var(--fib-muted);">
                                        Authorized by: <strong><?= htmlspecialchars($sp['authorized_by_name'] ?: 'System Admin') ?></strong><br>
                                        <?= !empty($sp['ssg_authorized_at']) ? date('M d, Y · g:i A', strtotime($sp['ssg_authorized_at'])) : 'Direct DB Designation' ?>
                                    </div>
                                </td>

                                <td style="font-size:12px; color:var(--fib-text);">
                                    <div><strong><?= (int)$sp['items_received_count'] ?></strong> item(s) logged at intake</div>
                                    <div><strong><?= (int)$sp['claims_reviewed_count'] ?></strong> claim(s) reviewed</div>
                                </td>

                                <td>
                                    <span class="fib-badge <?= ($sp['account_status'] ?? 'active') === 'active' ? 'fib-badge-success' : 'fib-badge-danger' ?>">
                                        <?= ucfirst($sp['account_status'] ?? 'active') ?>
                                    </span>
                                    <div style="font-size:11px; color:var(--fib-muted); margin-top:4px;">
                                        ID: <?= ucfirst($sp['verification_status'] ?? 'pending') ?>
                                    </div>
                                </td>

                                <td>
                                    <div style="display:flex; flex-direction:column; gap:6px; min-width:170px;">
                                        <details class="fib-details-box">
                                            <summary style="color:var(--fib-primary);">Update designation...</summary>
                                            <form method="POST" action="ssg_accounts.php" class="fib-details-panel">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="update_designation">
                                                <input type="hidden" name="user_id" value="<?= (int)$sp['id'] ?>">
                                                <input type="text" name="ssg_designation" class="fib-input" style="padding:6px 8px; font-size:12px;" value="<?= htmlspecialchars($sp['ssg_designation'] ?: 'SSG Property Custodian') ?>" aria-label="SSG designation for <?= htmlspecialchars($sp['name']) ?>" maxlength="100" required>
                                                <button type="submit" class="fib-btn fib-btn-primary fib-btn-xs">Save Designation</button>
                                            </form>
                                        </details>

                                        <details class="fib-details-box">
                                            <summary style="color:var(--fib-danger-text);">Revoke SSG access...</summary>
                                            <form method="POST" action="ssg_accounts.php" class="fib-details-panel" data-confirm-message="Revoke SSG Office custody privileges for <?= htmlspecialchars($sp['name'], ENT_QUOTES, 'UTF-8') ?>?">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="revoke_ssg">
                                                <input type="hidden" name="user_id" value="<?= (int)$sp['id'] ?>">
                                                <input type="text" name="revoke_reason" class="fib-input" style="padding:6px 8px; font-size:12px;" placeholder="Optional reason (e.g. term ended)" aria-label="Revoke reason for <?= htmlspecialchars($sp['name']) ?>" maxlength="150">
                                                <button type="submit" class="fib-btn fib-btn-danger fib-btn-xs">Confirm Revoke</button>
                                            </form>
                                        </details>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
