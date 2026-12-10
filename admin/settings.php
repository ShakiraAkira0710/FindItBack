<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mailer.php';

requireAdmin();

$error = '';
$success = '';
$settings = getSystemSettings($pdo, true);
$smtpReady = isSmtpConfigured();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token invalid or expired. Please try again.';
    } elseif (($_POST['form_action'] ?? 'save_settings') === 'send_test_email') {
        $testTarget = trim((string)($_POST['test_email_target'] ?? ''));
        if ($testTarget === '') {
            $testTarget = trim((string)($settings['admin_notification_email'] ?? ''));
        }
        if ($testTarget === '' || !filter_var($testTarget, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid recipient email address (or save an Administrator Notification Gmail Address first) to send a test email.';
        } else {
            $testRes = sendTrackedEventEmail($pdo, [
                'event_key'         => 'admin_smtp_test',
                'entity_type'       => 'system',
                'entity_id'         => 0,
                'recipient_user_id' => currentUserId(),
                'recipient_email'   => $testTarget,
                'recipient_name'    => currentUserName(),
                'recipient_role'    => 'admin',
                'subject'           => 'FindItBack SMTP Test Email — CTU Daanbantayan Campus',
                'badge'             => 'SMTP Diagnostic Test',
                'headline'          => 'Gmail Notification Connection Test',
                'intro'             => 'This test confirms whether outgoing Gmail SMTP delivery (smtp.gmail.com STARTTLS) is active and able to dispatch FindItBack campus alerts.',
                'details'           => [
                    'Tested By'      => currentUserName(),
                    'SMTP Host'      => (defined('SMTP_HOST') ? SMTP_HOST : 'smtp.gmail.com') . ':' . (defined('SMTP_PORT') ? (int)SMTP_PORT : 587) . ' (' . strtoupper((string)(defined('SMTP_ENCRYPTION') ? SMTP_ENCRYPTION : 'tls')) . ')',
                    'Sender Display' => resolveMailerSender()['name'] . ' <' . resolveMailerSender()['email'] . '>',
                    'Tested At'      => date('M d, Y g:i:s A'),
                ],
                'cta_label'         => 'Open Admin Settings',
                'cta_path'          => 'admin/settings.php',
                'dedup_key'         => '',
            ]);

            if (!empty($testRes['ok'])) {
                logAudit($pdo, currentUserId(), 'admin_smtp_test', 'system', 0, "Sent diagnostic SMTP test email to {$testTarget}");
                $success = 'Test email sent cleanly to ' . htmlspecialchars($testTarget, ENT_QUOTES, 'UTF-8') . '!';
            } else {
                logAudit($pdo, currentUserId(), 'admin_smtp_test_failed', 'system', 0, "SMTP test to {$testTarget} did not deliver: " . ($testRes['error'] ?? 'Unknown'));
                $error = 'Test email was logged (' . htmlspecialchars($testRes['status'] ?? 'skipped', ENT_QUOTES, 'UTF-8') . '): ' . htmlspecialchars((string)($testRes['error'] ?? 'SMTP not configured'), ENT_QUOTES, 'UTF-8');
            }
        }
    } else {
        $officeName = trim($_POST['custody_office_name'] ?? '');
        $officeLocation = trim($_POST['custody_office_location'] ?? '');
        $officeHours = trim($_POST['custody_office_hours'] ?? '');
        $reviewDays = filter_input(INPUT_POST, 'unclaimed_review_days', FILTER_VALIDATE_INT);
        $criticalDays = filter_input(INPUT_POST, 'unclaimed_critical_days', FILTER_VALIDATE_INT);
        $requireEvidence = isset($_POST['require_claim_evidence']) && $_POST['require_claim_evidence'] === '1' ? '1' : '0';
        $adminNotifyEmail = trim((string)($_POST['admin_notification_email'] ?? ''));
        $termsVerInput = trim((string)($_POST['terms_version'] ?? ($settings['terms_version'] ?? '2026.1')));
        $privacyVerInput = trim((string)($_POST['privacy_version'] ?? ($settings['privacy_version'] ?? '2026.1')));
        $reacceptPolicy = trim((string)($_POST['legal_reaccept_policy'] ?? ($settings['legal_reaccept_policy'] ?? 'version_mismatch')));
        if (!in_array($reacceptPolicy, ['version_mismatch', 'require_all', 'off'], true)) {
            $reacceptPolicy = 'version_mismatch';
        }

        if ($officeName === '' || mb_strlen($officeName) > 120) {
            $error = 'Custody Office Name is required and must be 120 characters or fewer.';
        } elseif ($officeLocation === '' || mb_strlen($officeLocation) > 180) {
            $error = 'Custody Office Location is required and must be 180 characters or fewer.';
        } elseif ($officeHours === '' || mb_strlen($officeHours) > 120) {
            $error = 'Custody Office Hours are required and must be 120 characters or fewer.';
        } elseif ($reviewDays === false || $reviewDays < 7 || $reviewDays > 365) {
            $error = 'Unclaimed review threshold must be between 7 and 365 days.';
        } elseif ($criticalDays === false || $criticalDays <= $reviewDays || $criticalDays > 730) {
            $error = 'Critical retention threshold must be greater than the review threshold and at most 730 days.';
        } elseif ($adminNotifyEmail !== '' && (mb_strlen($adminNotifyEmail) > 190 || !filter_var($adminNotifyEmail, FILTER_VALIDATE_EMAIL))) {
            $error = 'Administrator Notification Gmail Address must be a valid email address (or left blank to pause admin alert emails).';
        } elseif ($termsVerInput === '' || !preg_match('/^[a-zA-Z0-9._\-]{1,32}$/', $termsVerInput) || $privacyVerInput === '' || !preg_match('/^[a-zA-Z0-9._\-]{1,32}$/', $privacyVerInput)) {
            $error = 'Terms and Privacy version identifiers must be 1–32 alphanumeric/dot/dash characters (e.g. 2026.1).';
        } else {
            try {
                $pdo->beginTransaction();
                $upsert = $pdo->prepare(
                    "INSERT INTO system_settings (setting_key, setting_value, setting_label, setting_group, updated_by, updated_at)
                     VALUES (?, ?, ?, ?, ?, NOW())
                     ON DUPLICATE KEY UPDATE
                        setting_value = VALUES(setting_value),
                        updated_by = VALUES(updated_by),
                        updated_at = NOW()"
                );

                $actorId = currentUserId();
                $updates = [
                    'custody_office_name'      => [$officeName, 'Physical Custody Office Name', 'custody'],
                    'custody_office_location'  => [$officeLocation, 'Office Pickup Location', 'custody'],
                    'custody_office_hours'     => [$officeHours, 'Office Receiving & Pickup Hours', 'custody'],
                    'unclaimed_review_days'    => [(string)$reviewDays, 'Days Before Unclaimed Retention Review', 'retention'],
                    'unclaimed_critical_days'  => [(string)$criticalDays, 'Days Before Extended/OSAS Disposition Review', 'retention'],
                    'require_claim_evidence'   => [$requireEvidence, 'Require Confidential Ownership Clues on Claims (1=Yes, 0=No)', 'claims'],
                    'admin_notification_email' => [$adminNotifyEmail, 'Administrator Notification Gmail Address', 'notifications'],
                    'terms_version'            => [$termsVerInput, 'Active Terms of Use Version', 'legal'],
                    'privacy_version'          => [$privacyVerInput, 'Active Privacy Notice Version', 'legal'],
                    'legal_reaccept_policy'    => [$reacceptPolicy, 'Legal Re-Acknowledgment Enforcement Mode (version_mismatch | require_all | off)', 'legal'],
                ];

                foreach ($updates as $k => [$v, $lbl, $grp]) {
                    $upsert->execute([$k, $v, $lbl, $grp, $actorId]);
                }

                $pdo->commit();
                logAudit(
                    $pdo,
                    $actorId,
                    'update_system_settings',
                    'system',
                    0,
                    "Updated system configuration (Office: {$officeName}; Retention: {$reviewDays}/{$criticalDays} days; Require Claim Evidence: {$requireEvidence}; Legal: Terms v{$termsVerInput}/Privacy v{$privacyVerInput}/{$reacceptPolicy})"
                );
                $settings = getSystemSettings($pdo, true);
                $success = 'Campus Lost & Found system settings updated and applied across portals.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Settings save failed: ' . $e->getMessage());
                $error = 'Unable to save system settings right now. Please try again.';
            }
        }
    }
}

$emailStats = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
$recentEmailLogs = [];
try {
    $statRows = $pdo->query("SELECT status, COUNT(*) AS cnt FROM email_logs GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
    if (is_array($statRows)) {
        $emailStats['sent'] = (int)($statRows['sent'] ?? 0);
        $emailStats['failed'] = (int)($statRows['failed'] ?? 0);
        $emailStats['skipped'] = (int)($statRows['skipped'] ?? 0);
    }
    $recentEmailLogs = $pdo->query("SELECT recipient_email, recipient_role, event_key, subject, status, error_summary, created_at FROM email_logs ORDER BY id DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    // Graceful if table unavailable
}

$pageTitle = 'System Settings - Admin Portal - FindItBack';
$footerMode = 'none';
require __DIR__ . '/../includes/header.php';
?>

<div class="fib-page">
    <header class="fib-page-header">
        <div>
            <span class="fib-eyebrow">System Configuration</span>
            <h1 class="fib-page-title">SSG Custody &amp; Campus Policy Settings</h1>
            <p class="fib-page-subtitle">Configure institutional custody office details, retention timelines, and ownership claim verification policy across FindItBack.</p>
        </div>
        <div class="fib-header-actions">
            <a href="ssg_accounts.php" class="fib-btn fib-btn-outline fib-btn-sm">SSG Personnel</a>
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
            <div class="fib-alert-body"><?= htmlspecialchars($success) ?></div>
        </div>
    <?php endif; ?>

    <section class="fib-card fib-card-pad">
        <form method="POST" action="settings.php" class="fib-form-stack">
            <?= csrfField() ?>

            <div class="fib-subpanel" style="padding:18px;">
                <h2 class="fib-card-title" style="margin-bottom:12px;">1. SSG Custody Office Information</h2>
                <div class="fib-form-stack">
                    <div>
                        <label for="custody_office_name" class="fib-label">Official Custody Office Name <span class="fib-req">*</span></label>
                        <input
                            type="text"
                            id="custody_office_name"
                            name="custody_office_name"
                            class="fib-input"
                            value="<?= htmlspecialchars($settings['custody_office_name'] ?? 'CTU Daanbantayan SSG Office') ?>"
                            maxlength="120"
                            required
                        >
                    </div>

                    <div>
                        <label for="custody_office_location" class="fib-label">Campus Office Location <span class="fib-req">*</span></label>
                        <input
                            type="text"
                            id="custody_office_location"
                            name="custody_office_location"
                            class="fib-input"
                            value="<?= htmlspecialchars($settings['custody_office_location'] ?? '') ?>"
                            maxlength="180"
                            required
                        >
                    </div>

                    <div>
                        <label for="custody_office_hours" class="fib-label">Surrender &amp; Claim Collection Hours <span class="fib-req">*</span></label>
                        <input
                            type="text"
                            id="custody_office_hours"
                            name="custody_office_hours"
                            class="fib-input"
                            value="<?= htmlspecialchars($settings['custody_office_hours'] ?? '') ?>"
                            maxlength="120"
                            required
                        >
                    </div>
                </div>
            </div>

            <div class="fib-subpanel" style="padding:18px;">
                <h2 class="fib-card-title" style="margin-bottom:12px;">2. Retention Thresholds &amp; Claim Evidence Policy</h2>
                <div class="fib-grid-2">
                    <div>
                        <label for="unclaimed_review_days" class="fib-label">Unclaimed Review Threshold (Days) <span class="fib-req">*</span></label>
                        <input
                            type="number"
                            id="unclaimed_review_days"
                            name="unclaimed_review_days"
                            class="fib-input"
                            min="7"
                            max="365"
                            value="<?= htmlspecialchars($settings['unclaimed_review_days'] ?? '60') ?>"
                            required
                        >
                        <span class="fib-hint">Days in SSG custody before an unclaimed item triggers review alerts.</span>
                    </div>

                    <div>
                        <label for="unclaimed_critical_days" class="fib-label">Critical Retention / Archive Threshold (Days) <span class="fib-req">*</span></label>
                        <input
                            type="number"
                            id="unclaimed_critical_days"
                            name="unclaimed_critical_days"
                            class="fib-input"
                            min="14"
                            max="730"
                            value="<?= htmlspecialchars($settings['unclaimed_critical_days'] ?? '90') ?>"
                            required
                        >
                        <span class="fib-hint">Must exceed review threshold. Eligible for long-term SSG archive or disposal.</span>
                    </div>
                </div>

                <div style="margin-top:16px;">
                    <label for="require_claim_evidence" class="fib-label">Claim Evidence Policy</label>
                    <select id="require_claim_evidence" name="require_claim_evidence" class="fib-select">
                        <option value="1" <?= ($settings['require_claim_evidence'] ?? '0') === '1' ? 'selected' : '' ?>>Strict — Require supporting details or file upload when filing an ownership claim</option>
                        <option value="0" <?= ($settings['require_claim_evidence'] ?? '0') !== '1' ? 'selected' : '' ?>>Standard — Supporting proof upload optional (statement + secret details required)</option>
                    </select>
                </div>
            </div>

            <div class="fib-subpanel" style="padding:18px;">
                <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:12px;">
                    <h2 class="fib-card-title" style="margin:0;">3. Email Notifications &amp; Gmail SMTP Status</h2>
                    <span class="fib-badge <?= $smtpReady ? 'fib-badge-success' : 'fib-badge-warning' ?>">
                        <?= $smtpReady ? 'Gmail SMTP Configured' : 'SMTP Offline (In-App Active)' ?>
                    </span>
                </div>

                <div>
                    <label for="admin_notification_email" class="fib-label">Administrator Notification Gmail Address</label>
                    <input
                        type="email"
                        id="admin_notification_email"
                        name="admin_notification_email"
                        class="fib-input"
                        maxlength="190"
                        placeholder="e.g. ssg-admin-alerts@gmail.com"
                        value="<?= htmlspecialchars($settings['admin_notification_email'] ?? '') ?>"
                    >
                    <span class="fib-help">Receives alerts for new lost reports, surrendered found items, ownership claims, and user resubmissions after information requests. Leave blank to pause admin email alerts.</span>
                </div>

                <div style="margin-top:14px; display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:10px; font-size:12.5px; background:var(--fib-surface); border:1px solid var(--fib-border); border-radius:var(--fib-radius-md); padding:12px;">
                    <div>
                        <strong style="color:var(--fib-ink); display:block;">SMTP Relay Host</strong>
                        <span style="color:var(--fib-muted);"><?= htmlspecialchars((string)(defined('SMTP_HOST') ? SMTP_HOST : 'smtp.gmail.com')) ?>:<?= defined('SMTP_PORT') ? (int)SMTP_PORT : 587 ?> (<?= strtoupper((string)(defined('SMTP_ENCRYPTION') ? SMTP_ENCRYPTION : 'tls')) ?>)</span>
                    </div>
                    <div>
                        <strong style="color:var(--fib-ink); display:block;">Sender Display Name</strong>
                        <span style="color:var(--fib-muted);"><?= htmlspecialchars(resolveMailerSender()['name']) ?></span>
                    </div>
                    <div>
                        <strong style="color:var(--fib-ink); display:block;">Delivery Log Summary</strong>
                        <span style="color:var(--fib-muted);">Sent: <?= $emailStats['sent'] ?> &middot; Failed: <?= $emailStats['failed'] ?> &middot; Offline/Skipped: <?= $emailStats['skipped'] ?></span>
                    </div>
                </div>

                <p class="fib-help" style="margin-top:10px;">
                    Gmail App Passwords are stored strictly outside the Apache <code>htdocs</code> document root (see <code>C:\xampp\_config\finditback_mail.sample.php</code> and <code>docs/GMAIL_SMTP_SETUP.md</code>). On free shared hosting (such as InfinityFree) where outbound port 587/465 may be blocked, workflows continue without errors using in-app notifications.
                </p>
            </div>

            <div class="fib-subpanel" style="padding:18px;">
                <h2 class="fib-card-title" style="margin-bottom:12px;">4. Terms of Use &amp; Privacy Notice Versioning</h2>
                <div class="fib-grid-2">
                    <div>
                        <label for="terms_version" class="fib-label">Active Terms of Use Version <span class="fib-req">*</span></label>
                        <input type="text" id="terms_version" name="terms_version" class="fib-input" maxlength="32" value="<?= htmlspecialchars($settings['terms_version'] ?? '2026.1') ?>" required>
                        <span class="fib-help">Incrementing this after material updates triggers one-time re-acceptance for prior-version users.</span>
                    </div>
                    <div>
                        <label for="privacy_version" class="fib-label">Active Privacy Notice Version <span class="fib-req">*</span></label>
                        <input type="text" id="privacy_version" name="privacy_version" class="fib-input" maxlength="32" value="<?= htmlspecialchars($settings['privacy_version'] ?? '2026.1') ?>" required>
                        <span class="fib-help">Incrementing this after material updates tracks refreshed acknowledgment separately.</span>
                    </div>
                </div>
                <div style="margin-top:14px;">
                    <label for="legal_reaccept_policy" class="fib-label">Policy Re-Acknowledgment Mode</label>
                    <select id="legal_reaccept_policy" name="legal_reaccept_policy" class="fib-select">
                        <option value="version_mismatch" <?= ($settings['legal_reaccept_policy'] ?? 'version_mismatch') === 'version_mismatch' ? 'selected' : '' ?>>Standard &mdash; Prompt users whose previously accepted version differs from active version</option>
                        <option value="require_all" <?= ($settings['legal_reaccept_policy'] ?? '') === 'require_all' ? 'selected' : '' ?>>Strict &mdash; Prompt every signed-in account (including pre-policy accounts) until current version is recorded</option>
                        <option value="off" <?= ($settings['legal_reaccept_policy'] ?? '') === 'off' ? 'selected' : '' ?>>Audit Only &mdash; Record new registrations without blocking existing sessions</option>
                    </select>
                </div>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:12px;">
                <button type="submit" class="fib-btn fib-btn-primary">
                    Save System Settings
                </button>
            </div>
        </form>

        <div class="fib-subpanel" style="margin-top:20px; padding:18px;">
            <h2 class="fib-card-title" style="margin-bottom:8px;">Test Gmail SMTP Connection</h2>
            <p class="fib-help" style="margin:0 0 12px;">Dispatch a sample FindItBack notification to verify your outside-webroot Gmail SMTP configuration. Delivery attempts are safely recorded in <code>email_logs</code>.</p>
            <form method="POST" action="settings.php" style="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end;">
                <?= csrfField() ?>
                <input type="hidden" name="form_action" value="send_test_email">
                <div style="flex:1; min-width:240px;">
                    <label for="test_email_target" class="fib-label">Test Recipient Email</label>
                    <input
                        type="email"
                        id="test_email_target"
                        name="test_email_target"
                        class="fib-input"
                        maxlength="190"
                        placeholder="Defaults to Administrator Notification Gmail"
                        value="<?= htmlspecialchars($settings['admin_notification_email'] ?? '') ?>"
                    >
                </div>
                <button type="submit" class="fib-btn fib-btn-soft">
                    Send Test Email
                </button>
            </form>

            <?php if (!empty($recentEmailLogs)): ?>
                <div style="margin-top:16px;">
                    <strong style="font-size:12.5px; color:var(--fib-ink); display:block; margin-bottom:6px;">Recent Email Delivery Log</strong>
                    <div class="fib-table-wrap">
                        <table class="fib-table" style="min-width:600px; font-size:12px;">
                            <thead>
                                <tr>
                                    <th>Time</th>
                                    <th>Recipient</th>
                                    <th>Event</th>
                                    <th>Status</th>
                                    <th>Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentEmailLogs as $eLog): ?>
                                    <tr>
                                        <td style="white-space:nowrap;"><?= date('M d g:i A', strtotime($eLog['created_at'])) ?></td>
                                        <td><?= htmlspecialchars($eLog['recipient_email']) ?></td>
                                        <td><?= htmlspecialchars($eLog['event_key']) ?></td>
                                        <td>
                                            <span class="fib-badge <?= $eLog['status'] === 'sent' ? 'fib-badge-success' : ($eLog['status'] === 'failed' ? 'fib-badge-danger' : 'fib-badge-neutral') ?>">
                                                <?= htmlspecialchars(ucfirst($eLog['status'])) ?>
                                            </span>
                                        </td>
                                        <td><?= htmlspecialchars($eLog['error_summary'] ?: 'Delivered cleanly') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
