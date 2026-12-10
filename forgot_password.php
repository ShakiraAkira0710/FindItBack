<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';

if (isLoggedIn() && syncActiveUserSession($pdo, false)) {
    header('Location: ' . BASE_URL . defaultHomeForRole());
    exit;
}

$error = '';
$submittedMsg = '';
$email = '';
$smtpReady = isSmtpConfigured();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token expired or invalid. Please try again.';
    } elseif (!$smtpReady) {
        $error = 'Automated password reset email delivery is currently unavailable because SMTP is not configured on this server. Please contact the CTU FindItBack administrator for account recovery.';
    } else {
        $email = strtolower(trim($_POST['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            try {
                $stmt = $pdo->prepare('SELECT id, name, account_status FROM users WHERE email = ? LIMIT 1');
                $stmt->execute([$email]);
                $u = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($u && strtolower((string)$u['account_status']) === 'active') {
                    $rawToken = bin2hex(random_bytes(32));
                    $tokenHash = hash('sha256', $rawToken);
                    $resetLink = buildAppAbsoluteUrl('reset_password.php?token=' . urlencode($rawToken));

                    if ($resetLink === '') {
                        error_log('Password reset aborted: invalid canonical APP_URL configuration.');
                        $error = 'Automated password reset is unavailable due to an invalid server URL configuration. Please contact the administrator.';
                    } else {
                        $upd = $pdo->prepare('UPDATE users SET password_reset_token = ?, password_reset_expires = DATE_ADD(NOW(), INTERVAL 30 MINUTE) WHERE id = ?');
                        $upd->execute([$tokenHash, (int)$u['id']]);

                        $htmlBody = '<p>Hello ' . htmlspecialchars($u['name'], ENT_QUOTES, 'UTF-8') . ',</p>'
                            . '<p>We received a password reset request for your FindItBack account. Click the link below within 30 minutes to set a new password:</p>'
                            . '<p><a href="' . htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8') . '">Reset My FindItBack Password</a></p>'
                            . '<p>If you did not request this, you may safely ignore this email.</p>';
                        $mailRes = sendAppEmail($email, (string)$u['name'], 'FindItBack Password Reset Request', $htmlBody);

                        if (!empty($mailRes['ok'])) {
                            logAudit($pdo, (int)$u['id'], 'password_reset_requested', 'user', (int)$u['id'], 'Password reset email dispatched');
                        } else {
                            // Clear unused token and report delivery failure truthfully
                            $clearStmt = $pdo->prepare('UPDATE users SET password_reset_token = NULL, password_reset_expires = NULL WHERE id = ?');
                            $clearStmt->execute([(int)$u['id']]);
                            logAudit($pdo, (int)$u['id'], 'password_reset_delivery_failed', 'user', (int)$u['id'], 'Password reset email delivery failed');
                            $error = $mailRes['error'] ?: 'Unable to send password reset email right now. Please contact your campus administrator.';
                        }
                    }
                }

                // Only report dispatched confirmation when no delivery/configuration error occurred
                if ($error === '') {
                    $submittedMsg = 'If an active account matches that email address, a password reset link (valid for 30 minutes) has been sent to your registered email inbox.';
                }
            } catch (Throwable $e) {
                error_log('Forgot password error: database/mail handling failure');
                $error = 'Unable to process password reset request right now.';
            }
        }
    }
}

$pageTitle = 'Forgot Password - FindItBack';
$footerMode = 'none';
require __DIR__ . '/includes/header.php';
?>

<div class="fib-auth-wrap auth-container">
    <section class="fib-auth-card form-card">
        <div class="fib-auth-brand">
            <span class="fib-auth-mark" aria-hidden="true"><span></span><span></span><span></span><span></span></span>
            <span class="fib-auth-wordmark">FindItBack<span class="brand-period">.</span></span>
        </div>

        <div class="fib-auth-header">
            <h1 class="fib-auth-title">Reset your password</h1>
            <p class="fib-auth-subtitle">Enter your registered email address for a 30-minute recovery link.</p>
        </div>

        <?php if (!$smtpReady && !$error && !$submittedMsg): ?>
            <div class="fib-alert fib-alert-warning" role="status">
                <div class="fib-alert-body">
                    <?= renderIcon('alert', '', 16) ?>
                    <div>
                        <strong>Email delivery is offline:</strong> SMTP is not configured. Contact your campus administrator to reset access.
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="fib-alert fib-alert-danger error" role="alert">
                <div class="fib-alert-body">
                    <?= renderIcon('alert', '', 16) ?>
                    <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($submittedMsg): ?>
            <div class="fib-alert fib-alert-success" role="status">
                <div class="fib-alert-body">
                    <?= renderIcon('check', '', 16) ?>
                    <div>
                        <strong>Request Sent</strong><br>
                        <?= htmlspecialchars($submittedMsg, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <form method="POST" action="forgot_password.php" class="fib-form-stack">
            <?= csrfField() ?>
            <div>
                <label for="email" class="fib-label">
                    Registered Email Address <span class="fib-req">*</span>
                </label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    class="fib-input"
                    required
                    placeholder="Enter your email"
                    value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                >
            </div>

            <button type="submit" class="fib-btn fib-btn-primary fib-btn-block" style="min-height:40px;">
                Send Reset Link <?= renderIcon('arrow-right', '', 14) ?>
            </button>
        </form>

        <div class="fib-auth-footer">
            <a href="<?= BASE_URL ?>login.php">&larr; Back to Sign In</a>
        </div>
        <div class="fib-auth-attribution">
            Cebu Technological University &ndash; Daanbantayan Campus
        </div>
    </section>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
