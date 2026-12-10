<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/icons.php';

if (function_exists('syncActiveUserSession') && isset($pdo) && function_exists('isLoggedIn') && isLoggedIn()) {
    syncActiveUserSession($pdo, true);
}

$isLoggedIn = function_exists('isLoggedIn') ? isLoggedIn() : !empty($_SESSION['user_id']);
$userRole = strtolower(trim((string)($_SESSION['role'] ?? 'user')));
$isAdmin = $userRole === 'admin';
$isSsg = $userRole === 'ssg';
$isCustodian = $isSsg || $isAdmin;

$scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? 'index.php');
$isAdminPath = strpos($scriptName, '/admin/') !== false || basename($scriptName) === 'create_admin.php';
$isSsgPath = strpos($scriptName, '/ssg/') !== false;
$isConsoleRoute = $isAdminPath || $isSsgPath;

$currentPage = basename($scriptName);
$isHomePage = $currentPage === 'index.php' && !$isConsoleRoute;
$queryStatus = strtolower(trim((string)($_GET['status'] ?? '')));
$queryType = strtolower(trim((string)($_GET['type'] ?? '')));
$queryCustody = strtolower(trim((string)($_GET['custody_status'] ?? '')));

$unreadNoticeCount = 0;
$headerAvatar = null;
$headerInitials = 'U';
if ($isLoggedIn && isset($pdo)) {
    try {
        $stmtNotice = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
        $stmtNotice->execute([(int)$_SESSION['user_id']]);
        $unreadNoticeCount = (int)$stmtNotice->fetchColumn();
    } catch (Throwable $e) {
        $unreadNoticeCount = 0;
    }
    if (function_exists('userProfilePicture')) {
        $headerAvatar = userProfilePicture($pdo);
    }
}
if ($isLoggedIn) {
    $hdrParts = preg_split('/\s+/', trim((string)($_SESSION['name'] ?? $_SESSION['user_name'] ?? 'U')));
    $headerInitials = strtoupper(substr($hdrParts[0] ?? 'U', 0, 1) . (isset($hdrParts[1]) ? substr($hdrParts[1], 0, 1) : ''));
}

if ($isConsoleRoute && $isCustodian) {
    $bodyLayoutClass = 'admin-layout';
} elseif ($isLoggedIn) {
    $bodyLayoutClass = 'user-layout';
} else {
    $bodyLayoutClass = 'public-layout';
}

$cleanPageLabel = trim(preg_replace('/\s*[-–—|]\s*FindItBack.*$/i', '', (string)($pageTitle ?? 'FindItBack')));
if ($cleanPageLabel === '') {
    $cleanPageLabel = 'Campus Registry';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle ?? 'FindItBack') ?></title>
    <link rel="stylesheet" href="<?= BASE_URL ?>style.css?v=19">
    <link rel="stylesheet" href="<?= BASE_URL ?>app.css?v=12">
</head>
<body class="<?= $bodyLayoutClass ?>">
<a href="#main-content" class="skip-link">Skip to main content</a>

<?php if ($isConsoleRoute && $isCustodian): ?>
    <div class="fib-drawer-backdrop" id="fibDrawerBackdrop" aria-hidden="true"></div>
<?php elseif ($isLoggedIn): ?>
    <div class="fib-drawer-backdrop" id="fibDrawerBackdrop" aria-hidden="true"></div>
<?php endif; ?>

<?php if ($isConsoleRoute && $isSsg): ?>

    <!-- SSG CUSTODIAN TOPBAR -->
    <header class="admin-topbar">
        <div class="topbar-left">
            <button type="button" class="mobile-nav-toggle" aria-label="Toggle Navigation" aria-expanded="false">
                <?= renderIcon('menu', '', 18) ?>
            </button>
            <img
                src="<?= BASE_URL ?>assets/images/ssg-logo.jpg"
                alt="Supreme Student Government (SSG) Seal"
                class="ssg-seal-topbar"
            >
            <div class="topbar-context-stack">
                <span class="topbar-title-main">SSG Custody Portal</span>
                <span class="topbar-campus-sub">CTU &ndash; Daanbantayan</span>
            </div>
        </div>
        <div class="topbar-right">
            <a href="<?= BASE_URL ?>notifications.php" class="topbar-icon-btn" title="Notifications" aria-label="Notifications">
                <?= renderIcon('bell', '', 17) ?>
                <?php if ($unreadNoticeCount > 0): ?>
                    <span class="topbar-icon-badge"><?= $unreadNoticeCount ?></span>
                <?php endif; ?>
            </a>
            <a href="<?= BASE_URL ?>profile.php" class="topbar-profile-link" title="My Profile">
                <?php if ($headerAvatar): ?>
                    <img src="<?= BASE_URL . htmlspecialchars($headerAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="Profile avatar" class="topbar-avatar-img">
                <?php else: ?>
                    <span class="topbar-avatar-initials"><?= htmlspecialchars($headerInitials) ?></span>
                <?php endif; ?>
                <span class="topbar-user-name"><?= htmlspecialchars(currentUserName()) ?></span>
            </a>
            <span class="admin-label"><?= htmlspecialchars($_SESSION['ssg_designation'] ?: 'SSG Custodian') ?></span>
        </div>
    </header>

    <!-- SSG PORTAL SIDEBAR -->
    <aside class="admin-sidebar" aria-label="SSG Portal navigation">
        <div class="sidebar-brand-row">
            <a class="sidebar-brand" href="<?= BASE_URL ?>ssg/index.php">
                <span class="sidebar-brand-mark" aria-hidden="true">
                    <span></span><span></span><span></span><span></span>
                </span>
                <span>FindItBack<span class="brand-period">.</span></span>
            </a>
            <button type="button" class="sidebar-close-btn" aria-label="Close navigation">
                <?= renderIcon('clear', '', 16) ?>
            </button>
        </div>

        <p class="sidebar-menu-title">Custody Operations</p>

        <a href="<?= BASE_URL ?>ssg/index.php" class="<?= $isSsgPath && $currentPage === 'index.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('dashboard', '', 16) ?></span>SSG Dashboard
        </a>

        <a href="<?= BASE_URL ?>admin/receive_item.php" class="<?= $currentPage === 'receive_item.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('plus', '', 16) ?></span>Receive Found Item
        </a>

        <a href="<?= BASE_URL ?>admin/items.php?custody_status=in_custody&amp;type=found" class="<?= ($currentPage === 'items.php' && $queryCustody === 'in_custody') ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('archive', '', 16) ?></span>Item Inventory
        </a>

        <a href="<?= BASE_URL ?>admin/items.php?type=found&amp;status=approved" class="<?= ($currentPage === 'items.php' && $queryCustody !== 'in_custody' && $queryStatus === 'approved') ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('reports', '', 16) ?></span>Manage Found Listings
        </a>

        <a href="<?= BASE_URL ?>admin/items.php?type=found" class="<?= ($currentPage === 'items.php' && $queryCustody !== 'in_custody' && $queryStatus !== 'approved') ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('printer', '', 16) ?></span>Intake Records
        </a>

        <p class="sidebar-menu-title" style="margin-top:12px;">Claims &amp; Releases</p>

        <a href="<?= BASE_URL ?>admin/claims.php?status=queue" class="<?= ($currentPage === 'claims.php' && in_array($queryStatus, ['', 'queue', 'pending', 'under_verification'], true)) ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('search', '', 16) ?></span>Claim Verification
        </a>

        <a href="<?= BASE_URL ?>admin/claims.php?status=approved" class="<?= ($currentPage === 'claims.php' && $queryStatus === 'approved') ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('clock', '', 16) ?></span>Approved for Collection
        </a>

        <a href="<?= BASE_URL ?>admin/claims.php?status=completed" class="<?= ($currentPage === 'claims.php' && $queryStatus === 'completed') ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('check', '', 16) ?></span>Release Records
        </a>

        <a href="<?= BASE_URL ?>admin/unclaimed.php" class="<?= $currentPage === 'unclaimed.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('archive', '', 16) ?></span>Unclaimed Items
        </a>

        <a href="<?= BASE_URL ?>admin/reports.php" class="<?= $currentPage === 'reports.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('printer', '', 16) ?></span>Printable Reports
        </a>

        <div class="sidebar-bottom">
            <a href="<?= BASE_URL ?>notifications.php" class="sidebar-nav-split">
                <span class="sidebar-nav-split-label">
                    <span class="sidebar-icon"><?= renderIcon('bell', '', 16) ?></span>Notifications
                </span>
                <?php if ($unreadNoticeCount > 0): ?>
                    <span class="notice-pill-badge"><?= $unreadNoticeCount ?></span>
                <?php endif; ?>
            </a>
            <a href="<?= BASE_URL ?>help.php">
                <span class="sidebar-icon"><?= renderIcon('help', '', 16) ?></span>Guidelines
            </a>
            <a href="<?= BASE_URL ?>">
                <span class="sidebar-icon"><?= renderIcon('home', '', 16) ?></span>Public Portal
            </a>
            <form method="POST" action="<?= BASE_URL ?>logout.php" class="sidebar-logout-form">
                <?= function_exists('csrfField') ? csrfField() : '' ?>
                <button type="submit" class="logout-link">
                    <span class="sidebar-icon"><?= renderIcon('logout', '', 16) ?></span>Log Out
                </button>
            </form>
        </div>
    </aside>

<?php elseif ($isConsoleRoute && $isAdmin): ?>

    <!-- ADMIN TOPBAR -->
    <header class="admin-topbar">
        <div class="topbar-left">
            <button type="button" class="mobile-nav-toggle" aria-label="Toggle Navigation" aria-expanded="false">
                <?= renderIcon('menu', '', 18) ?>
            </button>
            <div class="topbar-context-stack">
                <span class="topbar-title-main">System Administration</span>
                <span class="topbar-campus-sub">CTU &ndash; Daanbantayan</span>
            </div>
        </div>
        <div class="topbar-right">
            <a href="<?= BASE_URL ?>notifications.php" class="topbar-icon-btn" title="Notifications" aria-label="Notifications">
                <?= renderIcon('bell', '', 17) ?>
                <?php if ($unreadNoticeCount > 0): ?>
                    <span class="topbar-icon-badge"><?= $unreadNoticeCount ?></span>
                <?php endif; ?>
            </a>
            <a href="<?= BASE_URL ?>profile.php" class="topbar-profile-link" title="My Profile">
                <?php if ($headerAvatar): ?>
                    <img src="<?= BASE_URL . htmlspecialchars($headerAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="Profile avatar" class="topbar-avatar-img">
                <?php else: ?>
                    <span class="topbar-avatar-initials"><?= htmlspecialchars($headerInitials) ?></span>
                <?php endif; ?>
                <span class="topbar-user-name"><?= htmlspecialchars(currentUserName()) ?></span>
            </a>
            <span class="admin-label">Administrator</span>
        </div>
    </header>

    <!-- ADMIN SIDEBAR -->
    <aside class="admin-sidebar" aria-label="Administrator navigation">
        <div class="sidebar-brand-row">
            <a class="sidebar-brand" href="<?= BASE_URL ?>admin/index.php">
                <span class="sidebar-brand-mark" aria-hidden="true">
                    <span></span><span></span><span></span><span></span>
                </span>
                <span>FindItBack<span class="brand-period">.</span></span>
            </a>
            <button type="button" class="sidebar-close-btn" aria-label="Close navigation">
                <?= renderIcon('clear', '', 16) ?>
            </button>
        </div>

        <p class="sidebar-menu-title">Administration</p>

        <a href="<?= BASE_URL ?>admin/index.php" class="<?= $isAdminPath && $currentPage === 'index.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('dashboard', '', 16) ?></span>Admin Dashboard
        </a>

        <a href="<?= BASE_URL ?>admin/users.php" class="<?= $currentPage === 'users.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('users', '', 16) ?></span>User Management
        </a>

        <a href="<?= BASE_URL ?>admin/ssg_accounts.php" class="<?= $currentPage === 'ssg_accounts.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('shield', '', 16) ?></span>SSG Accounts
        </a>

        <a href="<?= BASE_URL ?>admin/audit_logs.php" class="<?= $currentPage === 'audit_logs.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('lock', '', 16) ?></span>Audit Logs
        </a>

        <a href="<?= BASE_URL ?>admin/settings.php" class="<?= $currentPage === 'settings.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('sliders', '', 16) ?></span>System Settings
        </a>

        <p class="sidebar-menu-title" style="margin-top:12px;">Custody Monitoring</p>

        <a href="<?= BASE_URL ?>admin/items.php" class="<?= $currentPage === 'items.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('reports', '', 16) ?></span>Inventory &amp; Reports
        </a>

        <a href="<?= BASE_URL ?>admin/claims.php" class="<?= $currentPage === 'claims.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('check', '', 16) ?></span>Claims Monitor
        </a>

        <a href="<?= BASE_URL ?>admin/unclaimed.php" class="<?= $currentPage === 'unclaimed.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('archive', '', 16) ?></span>Unclaimed Retention
        </a>

        <a href="<?= BASE_URL ?>admin/reports.php" class="<?= $currentPage === 'reports.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('printer', '', 16) ?></span>Printable Reports
        </a>

        <div class="sidebar-bottom">
            <a href="<?= BASE_URL ?>notifications.php" class="sidebar-nav-split <?= $currentPage === 'notifications.php' ? 'active' : '' ?>">
                <span class="sidebar-nav-split-label">
                    <span class="sidebar-icon"><?= renderIcon('bell', '', 16) ?></span>Notifications
                </span>
                <?php if ($unreadNoticeCount > 0): ?>
                    <span class="notice-pill-badge"><?= $unreadNoticeCount ?></span>
                <?php endif; ?>
            </a>
            <a href="<?= BASE_URL ?>create_admin.php" class="<?= $currentPage === 'create_admin.php' ? 'active' : '' ?>">
                <span class="sidebar-icon"><?= renderIcon('shield', '', 16) ?></span>Admin Assignment
            </a>
            <a href="<?= BASE_URL ?>help.php">
                <span class="sidebar-icon"><?= renderIcon('help', '', 16) ?></span>Guidelines
            </a>
            <a href="<?= BASE_URL ?>">
                <span class="sidebar-icon"><?= renderIcon('home', '', 16) ?></span>Public Portal
            </a>
            <form method="POST" action="<?= BASE_URL ?>logout.php" class="sidebar-logout-form">
                <?= function_exists('csrfField') ? csrfField() : '' ?>
                <button type="submit" class="logout-link">
                    <span class="sidebar-icon"><?= renderIcon('logout', '', 16) ?></span>Log Out
                </button>
            </form>
        </div>
    </aside>

<?php elseif ($isLoggedIn): ?>

    <!-- AUTHENTICATED USER TOPBAR -->
    <header class="user-topbar">
        <div class="topbar-left">
            <button type="button" class="mobile-nav-toggle" aria-label="Toggle Navigation" aria-expanded="false">
                <?= renderIcon('menu', '', 18) ?>
            </button>
            <div class="topbar-context-stack">
                <span class="topbar-title-text"><?= htmlspecialchars($cleanPageLabel) ?></span>
            </div>
        </div>

        <div class="topbar-right">
            <a href="<?= BASE_URL ?>notifications.php" class="topbar-icon-btn" title="Notifications" aria-label="Notifications">
                <?= renderIcon('bell', '', 17) ?>
                <?php if ($unreadNoticeCount > 0): ?>
                    <span class="topbar-icon-badge"><?= $unreadNoticeCount ?></span>
                <?php endif; ?>
            </a>
            <a href="<?= BASE_URL ?>profile.php" class="topbar-profile-link" title="My Profile">
                <?php if ($headerAvatar): ?>
                    <img src="<?= BASE_URL . htmlspecialchars($headerAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="Profile avatar" class="topbar-avatar-img">
                <?php else: ?>
                    <span class="topbar-avatar-initials"><?= htmlspecialchars($headerInitials) ?></span>
                <?php endif; ?>
                <span class="topbar-user-name"><?= htmlspecialchars(currentUserName()) ?></span>
            </a>
            <?php
            $headerUserType = function_exists('userType') ? userType() : 'student';
            $headerVStatus = function_exists('userVerificationStatus') ? userVerificationStatus() : 'verified';
            $headerEmailStatus = function_exists('emailVerificationStatus') ? emailVerificationStatus() : 'unverified';
            $headerBadgeClass = 'fib-badge-success';
            $headerBadgeLabel = 'ID Verified';
            if ($headerVStatus === 'pending') {
                $headerBadgeClass = 'fib-badge-warning';
                $headerBadgeLabel = 'ID Pending';
            } elseif ($headerVStatus === 'requires_resubmission') {
                $headerBadgeClass = 'fib-badge-warning';
                $headerBadgeLabel = 'Resubmit ID';
            } elseif ($headerVStatus === 'rejected') {
                $headerBadgeClass = 'fib-badge-danger';
                $headerBadgeLabel = 'ID Declined';
            }
            ?>
            <span class="user-account-label">
                <?= $isAdmin ? 'Admin' : ($isSsg ? 'SSG' : ($headerUserType === 'staff' ? 'Staff' : 'Student')) ?>
                <?php if (!$isAdmin): ?>
                    <span class="fib-badge <?= $headerBadgeClass ?>"><?= $headerBadgeLabel ?></span>
                    <?php if ($headerEmailStatus !== 'verified'): ?>
                        <span class="fib-badge fib-badge-danger" title="Personal email verification required">Email Unverified</span>
                    <?php endif; ?>
                <?php endif; ?>
            </span>
        </div>
    </header>

    <!-- AUTHENTICATED USER SIDEBAR -->
    <aside class="user-sidebar" aria-label="User navigation">
        <div class="sidebar-brand-row">
            <a class="sidebar-brand" href="<?= BASE_URL ?>dashboard.php">
                <span class="sidebar-brand-mark" aria-hidden="true">
                    <span></span><span></span><span></span><span></span>
                </span>
                <span>FindItBack<span class="brand-period">.</span></span>
            </a>
            <button type="button" class="sidebar-close-btn" aria-label="Close navigation">
                <?= renderIcon('clear', '', 16) ?>
            </button>
        </div>

        <p class="sidebar-menu-title">Navigation</p>

        <a href="<?= BASE_URL ?>dashboard.php" class="<?= $currentPage === 'dashboard.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('dashboard', '', 16) ?></span>Dashboard
        </a>

        <a href="<?= BASE_URL ?>browse_items.php?type=found" class="<?= $currentPage === 'browse_items.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('search', '', 16) ?></span>Browse Found Items
        </a>

        <a href="<?= BASE_URL ?>report.php" class="<?= $currentPage === 'report.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('plus', '', 16) ?></span>Report Lost Item
        </a>

        <p class="sidebar-menu-title" style="margin-top:12px;">Records</p>

        <a href="<?= BASE_URL ?>my_reports.php" class="<?= $currentPage === 'my_reports.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('reports', '', 16) ?></span>My Reports
        </a>

        <a href="<?= BASE_URL ?>my_claims.php" class="<?= $currentPage === 'my_claims.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('check', '', 16) ?></span>My Claims
        </a>

        <a href="<?= BASE_URL ?>notifications.php" class="sidebar-nav-split <?= $currentPage === 'notifications.php' ? 'active' : '' ?>">
            <span class="sidebar-nav-split-label">
                <span class="sidebar-icon"><?= renderIcon('bell', '', 16) ?></span>Notifications
            </span>
            <?php if ($unreadNoticeCount > 0): ?>
                <span class="notice-pill-badge"><?= $unreadNoticeCount ?></span>
            <?php endif; ?>
        </a>

        <a href="<?= BASE_URL ?>profile.php" class="<?= $currentPage === 'profile.php' ? 'active' : '' ?>">
            <span class="sidebar-icon"><?= renderIcon('user', '', 16) ?></span>Profile
        </a>

        <?php if ($isSsg): ?>
            <a href="<?= BASE_URL ?>ssg/index.php">
                <span class="sidebar-icon"><?= renderIcon('shield', '', 16) ?></span>SSG Portal
            </a>
        <?php elseif ($isAdmin): ?>
            <a href="<?= BASE_URL ?>admin/index.php">
                <span class="sidebar-icon"><?= renderIcon('lock', '', 16) ?></span>Admin Console
            </a>
        <?php endif; ?>

        <div class="sidebar-bottom">
            <a href="<?= BASE_URL ?>help.php" class="<?= $currentPage === 'help.php' ? 'active' : '' ?>">
                <span class="sidebar-icon"><?= renderIcon('help', '', 16) ?></span>Help &amp; Rules
            </a>
            <a href="<?= BASE_URL ?>" class="<?= $isHomePage ? 'active' : '' ?>">
                <span class="sidebar-icon"><?= renderIcon('home', '', 16) ?></span>Public Home
            </a>
            <form method="POST" action="<?= BASE_URL ?>logout.php" class="sidebar-logout-form">
                <?= function_exists('csrfField') ? csrfField() : '' ?>
                <button type="submit" class="logout-link">
                    <span class="sidebar-icon"><?= renderIcon('logout', '', 16) ?></span>Log Out
                </button>
            </form>
        </div>
    </aside>

<?php else: ?>

    <!-- PUBLIC TOPBAR -->
    <header class="public-header">
        <div class="public-header-inner">
            <a href="<?= BASE_URL ?>" class="public-brand">
                <img src="<?= BASE_URL ?>assets/images/ctu-logo.jpg" alt="CTU Seal" class="ctu-seal-logo ctu-seal-header">
                <span class="public-brand-system">
                    <span class="public-brand-mark" aria-hidden="true">
                        <span></span><span></span><span></span><span></span>
                    </span>
                    <div>
                        <span class="public-brand-name">FindItBack<span class="brand-period">.</span></span>
                        <span class="public-brand-tagline">CTU Daanbantayan</span>
                    </div>
                </span>
            </a>

            <button type="button" class="public-mobile-toggle" aria-label="Toggle Navigation Menu" aria-expanded="false">
                <?= renderIcon('menu', '', 20) ?>
            </button>

            <div class="public-nav-container">
                <ul class="public-nav-links">
                    <li>
                        <a href="<?= BASE_URL ?>" class="public-nav-link <?= $isHomePage ? 'active' : '' ?>">Home</a>
                    </li>
                    <li>
                        <a href="<?= BASE_URL ?>browse_items.php" class="public-nav-link <?= $currentPage === 'browse_items.php' ? 'active' : '' ?>">Browse Items</a>
                    </li>
                    <li>
                        <a href="<?= BASE_URL ?>help.php" class="public-nav-link <?= $currentPage === 'help.php' ? 'active' : '' ?>">Help</a>
                    </li>
                </ul>

                <div class="public-nav-actions">
                    <a href="<?= BASE_URL ?>login.php" class="public-btn-login <?= $currentPage === 'login.php' ? 'active' : '' ?>">Sign In</a>
                    <a href="<?= BASE_URL ?>register.php" class="public-btn-signup <?= $currentPage === 'register.php' ? 'active' : '' ?>">Register</a>
                </div>
            </div>
        </div>
    </header>

<?php endif; ?>

<main id="main-content" tabindex="-1">
