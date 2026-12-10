<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/notifications.php';
require_once __DIR__ . '/includes/mailer.php';

$rawToken = trim((string)($_GET['token'] ?? ''));
$status = 'invalid';
$message = 'The email verification link is invalid or has already been used.';

if ($rawToken !== '' && preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
    $tokenHash = hash('sha256', $rawToken);
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'SELECT id, name, email, email_verification_status, account_status
             FROM users
             WHERE email_verification_token = ?
             LIMIT 1
             FOR UPDATE'
        );
        $stmt->execute([$tokenHash]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($target) {
            if (strtolower((string)$target['account_status']) !== 'active') {
                $pdo->rollBack();
                $status = 'error';
                $message = 'This account is currently inactive or suspended and cannot be verified.';
            } else {
                $upd = $pdo->prepare(
                    "UPDATE users
                     SET email_verification_status = 'verified',
                         email_verified_at = NOW(),
                         email_verification_token = NULL
                     WHERE id = ?"
                );
                $upd->execute([(int)$target['id']]);

                createNotification(
                    $pdo,
                    (int)$target['id'],
                    'Your personal email address has been verified. Institutional ID verification determines final report and claim access.',
                    null,
                    'profile.php',
                    'Personal Email Verified',
                    true
                );

                logAudit($pdo, (int)$target['id'], 'email_verified', 'user', (int)$target['id'], 'Verified personal email address');
                $pdo->commit();

                sendUserEventEmail($pdo, (int)$target['id'], [
                    'event_key'   => 'account_email_verified',
                    'entity_type' => 'user',
                    'entity_id'   => (int)$target['id'],
                    'subject'     => 'Personal Email Verified — FindItBack',
                    'badge'       => 'Email Verified',
                    'headline'    => 'Your Personal Email Address Is Confirmed',
                    'intro'       => 'Your personal email address on FindItBack is now verified. Please check your profile for Institutional ID verification status.',
                    'cta_label'   => 'Open Profile',
                    'cta_path'    => 'profile.php',
                    'dedup_key'   => "email_verified_self_{$target['id']}",
                ]);

                if (isLoggedIn() && currentUserId() === (int)$target['id']) {
                    refreshUserSession($pdo);
                }

                $status = 'verified';
                $message = 'Your personal email address has been verified successfully!';
            }
        } else {
            $pdo->rollBack();
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Email verification error: ' . $e->getMessage());
        $status = 'error';
        $message = 'Could not verify email right now. Please try again later.';
    }
}

$pageTitle = 'Email Verification - FindItBack';
$footerMode = 'none';
require __DIR__ . '/includes/header.php';
?>

<div class="fib-auth-wrap auth-container">
    <section class="fib-auth-card form-card" style="text-align:center;">
        <div class="fib-auth-brand" style="justify-content:center;">
            <span class="fib-auth-mark" aria-hidden="true"><span></span><span></span><span></span><span></span></span>
            <span class="fib-auth-wordmark">FindItBack<span class="brand-period">.</span></span>
        </div>

        <?php if ($status === 'verified'): ?>
            <div style="width:46px; height:46px; margin:4px auto 12px; border-radius:50%; background:var(--fib-success-bg); border:1px solid var(--fib-success-border); color:var(--fib-success-text); display:grid; place-items:center;">
                <?= renderIcon('check', '', 22) ?>
            </div>
            <h1 class="fib-auth-title">Email verified</h1>
            <p class="fib-auth-subtitle" style="margin:6px 0 20px;">
                <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
            </p>
            <a href="<?= BASE_URL . (isLoggedIn() ? 'profile.php' : 'login.php') ?>" class="fib-btn fib-btn-primary fib-btn-block">
                <?= isLoggedIn() ? 'Back to Profile' : 'Sign In' ?> <?= renderIcon('arrow-right', '', 14) ?>
            </a>
        <?php else: ?>
            <div style="width:46px; height:46px; margin:4px auto 12px; border-radius:50%; background:var(--fib-danger-bg); border:1px solid var(--fib-danger-border); color:var(--fib-danger-text); display:grid; place-items:center;">
                <?= renderIcon('alert', '', 22) ?>
            </div>
            <h1 class="fib-auth-title">Verification link issue</h1>
            <p class="fib-auth-subtitle" style="margin:6px 0 20px;">
                <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
            </p>
            <a href="<?= BASE_URL . (isLoggedIn() ? 'profile.php' : 'login.php') ?>" class="fib-btn fib-btn-outline fib-btn-block">
                <?= isLoggedIn() ? 'Request New Link in Profile' : 'Back to Sign In' ?>
            </a>
        <?php endif; ?>

        <div class="fib-auth-attribution">
            Cebu Technological University &ndash; Daanbantayan Campus
        </div>
    </section>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
