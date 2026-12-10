<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        http_response_code(403);
        if (isLoggedIn()) {
            renderForbiddenPage(
                'Logout Verification Failed',
                'Security token invalid or expired. Please use the Log Out button in the navigation menu.',
                defaultHomeForRole(),
                'Return to Portal'
            );
        }
        $pageTitle = 'Sign Out - FindItBack';
        $footerMode = 'none';
        require __DIR__ . '/includes/header.php';
        echo '<div class="fib-auth-wrap"><section class="fib-auth-card"><div class="fib-alert fib-alert-danger" role="alert"><div class="fib-alert-body">'
            . renderIcon('alert', '', 16)
            . '<div>Security token invalid or expired. Please reload and try again.</div></div></div>'
            . '<a href="' . htmlspecialchars(BASE_URL . 'login.php', ENT_QUOTES, 'UTF-8') . '" class="fib-btn fib-btn-primary fib-btn-block">Return to Sign In</a>'
            . '</section></div>';
        require __DIR__ . '/includes/footer.php';
        exit;
    }

    if (isLoggedIn()) {
        logAudit($pdo, currentUserId(), 'logout', 'user', currentUserId(), 'User logged out securely');
    }

    clearSessionAndCookie();
    header('Location: ' . BASE_URL . 'login.php?logged_out=1');
    exit;
}

// GET requests never mutate authentication state (CSRF defense)
if (!isLoggedIn()) {
    clearSessionAndCookie();
    header('Location: ' . BASE_URL . 'login.php');
    exit;
}

syncActiveUserSession($pdo, true);

$pageTitle = 'Confirm Sign Out - FindItBack';
$footerMode = 'none';
require __DIR__ . '/includes/header.php';
?>

<div class="fib-auth-wrap">
    <section class="fib-auth-card fib-auth-card-clean" style="text-align:center;">
        <div class="fib-auth-brand" style="justify-content:center;">
            <span class="fib-auth-mark" aria-hidden="true"><span></span><span></span><span></span><span></span></span>
            <span class="fib-auth-wordmark">FindItBack<span class="brand-period">.</span></span>
        </div>

        <div class="fib-auth-header">
            <h1 class="fib-auth-title">Confirm sign out</h1>
            <p class="fib-auth-subtitle">For your security, signing out requires confirmation.</p>
        </div>

        <form method="POST" action="<?= BASE_URL ?>logout.php" class="fib-form-stack">
            <?= csrfField() ?>
            <button type="submit" class="fib-btn fib-btn-danger fib-btn-block">
                <?= renderIcon('logout', '', 15) ?> Sign Out Now
            </button>
            <a href="<?= BASE_URL . htmlspecialchars(defaultHomeForRole(), ENT_QUOTES, 'UTF-8') ?>" class="fib-btn fib-btn-outline fib-btn-block">
                Cancel &amp; Return to Portal
            </a>
        </form>
    </section>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
