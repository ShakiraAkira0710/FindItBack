</main>

<?php
$footerMode = strtolower(trim((string)($footerMode ?? '')));
if (!in_array($footerMode, ['full', 'compact', 'none'], true)) {
    $footerScriptPath = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? 'index.php');
    $footerScriptName = basename($footerScriptPath);
    $isConsoleScript = (strpos($footerScriptPath, '/admin/') !== false || strpos($footerScriptPath, '/ssg/') !== false);

    if (!$isConsoleScript && in_array($footerScriptName, ['index.php', 'help.php', 'terms.php', 'privacy.php'], true)) {
        $footerMode = 'full';
    } elseif (!$isConsoleScript && in_array($footerScriptName, ['browse_items.php', 'my_reports.php', 'my_claims.php', 'notifications.php', 'profile.php', 'legal_update.php'], true)) {
        $footerMode = 'compact';
    } else {
        $footerMode = 'none';
    }
}

$footerDashboardPath = function_exists('isLoggedIn') && isLoggedIn() && function_exists('defaultHomeForRole')
    ? BASE_URL . defaultHomeForRole()
    : BASE_URL . 'login.php';
$footerDashboardLabel = (function_exists('isLoggedIn') && isLoggedIn()) ? 'My Portal' : 'Sign In';
?>

<?php if ($footerMode === 'full'): ?>
    <footer class="site-footer site-footer-full">
        <div class="site-footer-inner site-footer-grid">
            <div class="site-footer-col-main">
                <div class="site-footer-brand">
                    <img src="<?= BASE_URL ?>assets/images/ctu-logo.jpg" alt="CTU Seal" class="ctu-seal-logo" style="width:26px; height:26px;">
                    <div>
                        <strong>FindItBack</strong>
                        <span class="site-footer-campus">Cebu Technological University &ndash; Daanbantayan Campus</span>
                    </div>
                </div>
                <p class="site-footer-desc">
                    Official campus lost-and-found coordination registry. Surrendered belongings are physically received, safeguarded, verified, and released by the Supreme Student Government (SSG) Office.
                </p>
            </div>

            <div class="site-footer-col">
                <h2 class="site-footer-heading">Navigation</h2>
                <ul class="site-footer-list">
                    <li><a href="<?= BASE_URL ?>">Home</a></li>
                    <li><a href="<?= BASE_URL ?>browse_items.php">Browse Registry</a></li>
                    <li><a href="<?= BASE_URL ?>help.php">Procedures &amp; Guidelines</a></li>
                    <li><a href="<?= htmlspecialchars($footerDashboardPath, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($footerDashboardLabel, ENT_QUOTES, 'UTF-8') ?></a></li>
                </ul>
            </div>

            <div class="site-footer-col">
                <h2 class="site-footer-heading">Custody &amp; Policy</h2>
                <ul class="site-footer-list">
                    <li><a href="<?= BASE_URL ?>help.php#claiming">Claim Verification Rules</a></li>
                    <li><a href="<?= BASE_URL ?>help.php#pickup">SSG Office Collection</a></li>
                    <li><a href="<?= BASE_URL ?>help.php#retention">Retention &amp; Unclaimed Policy</a></li>
                    <li><a href="<?= BASE_URL ?>terms.php">Terms of Use</a></li>
                    <li><a href="<?= BASE_URL ?>privacy.php">Privacy Notice</a></li>
                </ul>
                <p class="site-footer-privacy">
                    Ownership evidence and identity documents are kept confidential for authorized custody review only.
                </p>
            </div>
        </div>
        <div class="site-footer-bottom">
            <div class="site-footer-inner">
                <span>&copy; <?= date('Y') ?> <strong>FindItBack</strong> &middot; Cebu Technological University &ndash; Daanbantayan Campus</span>
            </div>
        </div>
    </footer>
<?php elseif ($footerMode === 'compact'): ?>
    <footer class="site-footer site-footer-compact">
        <div class="site-footer-inner">
            <div class="site-footer-brand">
                <img src="<?= BASE_URL ?>assets/images/ctu-logo.jpg" alt="CTU Seal" class="ctu-seal-logo" style="width:20px; height:20px;">
                <span>&copy; <?= date('Y') ?> <strong>FindItBack</strong> &middot; Cebu Technological University &ndash; Daanbantayan Campus</span>
            </div>
            <nav class="site-footer-compact-links" aria-label="Registry and policy links">
                <a href="<?= BASE_URL ?>browse_items.php">Browse Registry</a>
                <a href="<?= BASE_URL ?>help.php">Guidelines</a>
                <a href="<?= BASE_URL ?>terms.php">Terms of Use</a>
                <a href="<?= BASE_URL ?>privacy.php">Privacy Notice</a>
            </nav>
        </div>
    </footer>
<?php endif; ?>

<script src="<?= BASE_URL ?>app.js?v=14"></script>
</body>
</html>
