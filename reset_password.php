<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

if (isLoggedIn() && syncActiveUserSession($pdo, false)) {
    header('Location: ' . BASE_URL . defaultHomeForRole());
    exit;
}

$rawToken = trim((string)($_POST['token'] ?? $_GET['token'] ?? ''));
$error = '';
$success = '';
$validUser = null;

if ($rawToken !== '' && preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
    $tokenHash = hash('sha256', $rawToken);
    $stmt = $pdo->prepare(
        "SELECT id, account_status
         FROM users
         WHERE password_reset_token = ?
           AND password_reset_expires IS NOT NULL
           AND password_reset_expires > NOW()
         LIMIT 1"
    );
    $stmt->execute([$tokenHash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && strtolower((string)$row['account_status']) === 'active') {
        $validUser = $row;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token invalid or expired. Please try again.';
    } elseif (!$validUser) {
        $error = 'This password reset link is invalid or has expired.';
    } else {
        $pw = $_POST['password'] ?? '';
        $cpw = $_POST['confirm_password'] ?? '';
        if (strlen($pw) < 8) {
            $error = 'Password must be at least 8 characters long.';
        } elseif (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/[0-9]/', $pw)) {
            $error = 'Password must include both letters and numbers.';
        } elseif (!hash_equals($pw, $cpw)) {
            $error = 'Passwords do not match.';
        } else {
            try {
                $pdo->beginTransaction();
                $newHash = password_hash($pw, PASSWORD_DEFAULT);
                $upd = $pdo->prepare('UPDATE users SET password = ?, password_reset_token = NULL, password_reset_expires = NULL WHERE id = ?');
                $upd->execute([$newHash, (int)$validUser['id']]);
                logAudit($pdo, (int)$validUser['id'], 'password_reset_completed', 'user', (int)$validUser['id'], 'User completed self-service password reset');
                $pdo->commit();
                session_regenerate_id(true);
                $success = 'Your password has been updated securely! You may now log in.';
                $validUser = null;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Reset password error: ' . $e->getMessage());
                $error = 'Could not update password. Please try again.';
            }
        }
    }
}

$pageTitle = 'Create New Password - FindItBack';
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
            <h1 class="fib-auth-title">Create new password</h1>
            <p class="fib-auth-subtitle">Use at least 8 characters with letters and numbers.</p>
        </div>

        <?php if ($success): ?>
            <div class="fib-alert fib-alert-success" role="status">
                <div class="fib-alert-body">
                    <?= renderIcon('check', '', 16) ?>
                    <div>
                        <strong><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></strong>
                        <div style="margin-top:12px;">
                            <a href="<?= BASE_URL ?>login.php" class="fib-btn fib-btn-success fib-btn-sm">Sign In Now <?= renderIcon('arrow-right', '', 13) ?></a>
                        </div>
                    </div>
                </div>
            </div>
        <?php elseif (!$validUser): ?>
            <div class="fib-alert fib-alert-danger" role="alert">
                <div class="fib-alert-body">
                    <?= renderIcon('alert', '', 16) ?>
                    <div>
                        This reset link is invalid or expired.
                        <div style="margin-top:8px;">
                            <a href="<?= BASE_URL ?>forgot_password.php" style="font-weight:700; text-decoration:underline;">Request a new link</a>
                        </div>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <?php if ($error): ?>
                <div class="fib-alert fib-alert-danger error" role="alert">
                    <div class="fib-alert-body">
                        <?= renderIcon('alert', '', 16) ?>
                        <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
            <?php endif; ?>

            <form method="POST" action="reset_password.php" class="fib-form-stack">
                <?= csrfField() ?>
                <input type="hidden" name="token" value="<?= htmlspecialchars($rawToken, ENT_QUOTES, 'UTF-8') ?>">

                <div>
                    <label for="password" class="fib-label">New Password <span class="fib-req">*</span></label>
                    <div class="fib-password-wrap">
                        <input type="password" id="password" name="password" class="fib-input" required placeholder="At least 8 characters">
                        <button type="button" class="fib-password-toggle" data-toggle-password="password" aria-label="Show password" aria-pressed="false">
                            <span class="icon-eye-show" style="display:inline-flex;"><?= renderIcon('eye', '', 16) ?></span>
                            <span class="icon-eye-hide" style="display:none;"><?= renderIcon('eye-off', '', 16) ?></span>
                        </button>
                    </div>
                </div>

                <div>
                    <label for="confirm_password" class="fib-label">Confirm Password <span class="fib-req">*</span></label>
                    <div class="fib-password-wrap">
                        <input type="password" id="confirm_password" name="confirm_password" class="fib-input" required placeholder="Re-enter password">
                        <button type="button" class="fib-password-toggle" data-toggle-password="confirm_password" aria-label="Show password" aria-pressed="false">
                            <span class="icon-eye-show" style="display:inline-flex;"><?= renderIcon('eye', '', 16) ?></span>
                            <span class="icon-eye-hide" style="display:none;"><?= renderIcon('eye-off', '', 16) ?></span>
                        </button>
                    </div>
                </div>

                <button type="submit" class="fib-btn fib-btn-primary fib-btn-block" style="min-height:40px;">
                    Save Password
                </button>
            </form>
        <?php endif; ?>

        <div class="fib-auth-attribution">
            Cebu Technological University &ndash; Daanbantayan Campus
        </div>
    </section>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
