<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/legal.php';

if (!isLoggedIn() || !syncActiveUserSession($pdo, true)) {
    header('Location: ' . BASE_URL . 'login.php');
    exit;
}

$userId = currentUserId();
$stmt = $pdo->prepare('SELECT id, name, email, role, terms_accepted_version, terms_accepted_at, privacy_acknowledged_version, privacy_acknowledged_at FROM users WHERE id = ? LIMIT 1');
$stmt->execute([$userId]);
$userRow = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$userRow) {
    forceLogoutAndRedirect('inactive=1');
}

$legalVersions = getCurrentLegalVersions($pdo);
$error = '';
$success = '';
$mustReaccept = userNeedsLegalReacceptance($userRow, $pdo);
$alreadyMatchesCurrent = hasAcceptedCurrentLegal($userRow, $legalVersions);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token expired or invalid. Please submit your confirmation again.';
    } elseif (($_POST['agree_legal'] ?? '') !== '1') {
        $error = 'Please check the confirmation box to agree to the Terms of Use and acknowledge the Privacy Notice.';
    } else {
        try {
            $pdo->beginTransaction();
            recordUserLegalAcceptance(
                $pdo,
                $userId,
                $legalVersions['terms_version'],
                $legalVersions['privacy_version'],
                $alreadyMatchesCurrent ? 'legal_consent_confirmed' : 'legal_reacceptance_recorded'
            );
            $pdo->commit();

            refreshUserSession($pdo);
            $_SESSION['terms_accepted_version'] = $legalVersions['terms_version'];
            $_SESSION['privacy_acknowledged_version'] = $legalVersions['privacy_version'];

            $redirect = $_SESSION['redirect_after_legal'] ?? '';
            unset($_SESSION['redirect_after_legal']);
            if (!empty($redirect) && strpos($redirect, BASE_URL) === 0 && stripos($redirect, 'legal_update.php') === false) {
                header('Location: ' . $redirect);
                exit;
            }
            header('Location: ' . BASE_URL . defaultHomeForRole($userRow['role'] ?? null));
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Legal re-acceptance update failed: ' . $e->getMessage());
            $error = 'Unable to record your acknowledgment right now. Please try again.';
        }
    }
}

$pageTitle = 'Updated Terms of Use & Privacy Notice - FindItBack';
$footerMode = 'compact';
require __DIR__ . '/includes/header.php';
?>

<div class="fib-auth-wrap auth-container">
    <section class="fib-auth-card form-card">
        <div class="fib-auth-brand">
            <span class="fib-auth-mark" aria-hidden="true"><span></span><span></span><span></span><span></span></span>
            <span class="fib-auth-wordmark">FindItBack<span class="brand-period">.</span></span>
        </div>

        <div class="fib-auth-header">
            <h1 class="fib-auth-title"><?= $mustReaccept ? 'Review &amp; Confirm Updated Policies' : 'Terms of Use &amp; Privacy Notice' ?></h1>
            <p class="fib-auth-subtitle">
                <?= $mustReaccept
                    ? 'A material policy update took effect. Please review and confirm the current Terms of Use and Privacy Notice to continue.'
                    : 'Review and record your acknowledgment for the active FindItBack campus Terms of Use and Privacy Notice.' ?>
            </p>
        </div>

        <?php if ($error !== ''): ?>
            <div class="fib-alert fib-alert-danger" role="alert">
                <div class="fib-alert-body">
                    <?= renderIcon('alert', '', 16) ?>
                    <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
                </div>
            </div>
        <?php endif; ?>

        <div class="fib-subpanel" style="font-size:12.5px; margin-bottom:16px; display:flex; flex-direction:column; gap:6px;">
            <div>
                <strong>Terms of Use:</strong>
                Current Version <strong><?= htmlspecialchars($legalVersions['terms_version'], ENT_QUOTES, 'UTF-8') ?></strong>
                (Your record: <?= !empty($userRow['terms_accepted_version']) ? 'v' . htmlspecialchars($userRow['terms_accepted_version'], ENT_QUOTES, 'UTF-8') : 'Not yet recorded' ?>)
            </div>
            <div>
                <strong>Privacy Notice:</strong>
                Current Version <strong><?= htmlspecialchars($legalVersions['privacy_version'], ENT_QUOTES, 'UTF-8') ?></strong>
                (Your record: <?= !empty($userRow['privacy_acknowledged_version']) ? 'v' . htmlspecialchars($userRow['privacy_acknowledged_version'], ENT_QUOTES, 'UTF-8') : 'Not yet recorded' ?>)
            </div>
            <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:4px;">
                <a href="<?= BASE_URL ?>terms.php" target="_blank" rel="noopener" style="font-weight:700; text-decoration:underline;">Read Terms of Use &rarr;</a>
                <a href="<?= BASE_URL ?>privacy.php" target="_blank" rel="noopener" style="font-weight:700; text-decoration:underline;">Read Privacy Notice &rarr;</a>
            </div>
        </div>

        <?php if ($alreadyMatchesCurrent): ?>
            <div class="fib-alert fib-alert-success" style="margin-bottom:16px;">
                <div class="fib-alert-body">
                    <?= renderIcon('check', '', 16) ?>
                    <div>You have already acknowledged the current Terms of Use (v<?= htmlspecialchars($legalVersions['terms_version'], ENT_QUOTES, 'UTF-8') ?>) and Privacy Notice (v<?= htmlspecialchars($legalVersions['privacy_version'], ENT_QUOTES, 'UTF-8') ?>).</div>
                </div>
            </div>
            <a href="<?= BASE_URL . defaultHomeForRole($userRow['role'] ?? null) ?>" class="fib-btn fib-btn-primary fib-btn-block">
                Continue to Portal
            </a>
        <?php else: ?>
            <form method="POST" action="legal_update.php" class="fib-form-stack">
                <?= csrfField() ?>

                <div class="fib-subpanel" style="padding:12px 14px;">
                    <label for="agree_legal" style="display:flex; align-items:flex-start; gap:10px; cursor:pointer; font-size:13px; color:var(--fib-ink); line-height:1.5; margin:0;">
                        <input
                            type="checkbox"
                            id="agree_legal"
                            name="agree_legal"
                            value="1"
                            required
                            style="width:16px; height:16px; margin-top:3px; accent-color:var(--fib-primary); flex-shrink:0;"
                        >
                        <span>
                            I have read and agree to the
                            <a href="<?= BASE_URL ?>terms.php" target="_blank" rel="noopener" style="color:var(--fib-primary); font-weight:700; text-decoration:underline;">Terms of Use</a>
                            and acknowledge the
                            <a href="<?= BASE_URL ?>privacy.php" target="_blank" rel="noopener" style="color:var(--fib-primary); font-weight:700; text-decoration:underline;">Privacy Notice</a>.
                            <span class="fib-req">*</span>
                        </span>
                    </label>
                </div>

                <button type="submit" class="fib-btn fib-btn-primary fib-btn-block">
                    Confirm &amp; Continue
                </button>
            </form>

            <form method="POST" action="<?= BASE_URL ?>logout.php" style="margin-top:10px; text-align:center;">
                <?= csrfField() ?>
                <button type="submit" style="background:none; border:none; color:var(--fib-muted); font-size:12.5px; text-decoration:underline; cursor:pointer;">
                    Sign out instead
                </button>
            </form>
        <?php endif; ?>
    </section>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
