<?php
require_once 'config/config.php';
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/legal.php';

if (isLoggedIn() && syncActiveUserSession($pdo, false)) {
    header('Location: ' . BASE_URL . defaultHomeForRole($_SESSION['role'] ?? 'user'));
    exit;
}

$error = '';
$loginInput = '';
$infoMessage = '';

if (isset($_GET['timeout'])) {
    $infoMessage = 'Your session timed out after 30 minutes of inactivity for your security. Please log in again.';
} elseif (isset($_GET['logged_out'])) {
    $infoMessage = 'You have been signed out securely.';
} elseif (isset($_GET['inactive'])) {
    $error = 'Your account is currently deactivated or suspended. Please contact the campus administrator for assistance.';
} elseif (isset($_GET['setup']) && $_GET['setup'] === 'complete') {
    $infoMessage = 'Initial FindItBack Administrator account has been created and the setup wizard has been disabled. Please log in with your credentials.';
}

// Database-backed rate-limiting configuration (falls back safely if table is unavailable)
$maxAttempts = 5;
$lockoutSeconds = 900; // 15 minutes
$clientIp = substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
$dbLockedUntil = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Session expired or invalid security token. Please try again.';
    } else {
        $loginInput = trim($_POST['login_input'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($loginInput === '' || $password === '') {
            $error = 'Please enter your email or institutional ID, and your password.';
        } else {
            $normalizedLogin = normalizeInstitutionalId($loginInput);
            $idScope = $normalizedLogin !== '' ? $normalizedLogin : strtolower($loginInput);
            $identifierHash = hash('sha256', strtolower($idScope));

            // Check database rate-limit window for this IP + identifier hash (expire automatically after 15 mins)
            try {
                $rlStmt = $pdo->prepare('SELECT failed_attempts, UNIX_TIMESTAMP(locked_until) AS lock_ts, UNIX_TIMESTAMP(last_failed_at) AS last_ts FROM login_attempts WHERE ip_address = ? AND identifier_hash = ? LIMIT 1');
                $rlStmt->execute([$clientIp, $identifierHash]);
                $rlRow = $rlStmt->fetch(PDO::FETCH_ASSOC);
                if ($rlRow && !empty($rlRow['lock_ts']) && (int)$rlRow['lock_ts'] > time()) {
                    $dbLockedUntil = (int)$rlRow['lock_ts'];
                } elseif ($rlRow && !empty($rlRow['lock_ts']) && (int)$rlRow['lock_ts'] <= time()) {
                    // Lock window expired; reset counter so legitimate users are never permanently locked out
                    $pdo->prepare('DELETE FROM login_attempts WHERE ip_address = ? AND identifier_hash = ?')
                        ->execute([$clientIp, $identifierHash]);
                }
            } catch (Throwable $e) {
                $dbLockedUntil = 0;
            }

            if ($dbLockedUntil > time()) {
                $remainingMinutes = (int) ceil(($dbLockedUntil - time()) / 60);
                $error = "Too many failed login attempts for this account from your network. Please try again in {$remainingMinutes} minute(s).";
            } else {
                // Check if user entered email, formatted ID, or normalized institutional ID
                $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? OR student_id = ? OR normalized_student_id = ? LIMIT 1');
                $stmt->execute([strtolower($loginInput), $loginInput, $normalizedLogin !== '' ? $normalizedLogin : $loginInput]);
                $user = $stmt->fetch();

                if ($user && password_verify($password, $user['password'])) {
                    $accStatus = strtolower((string)($user['account_status'] ?? 'active'));
                    if ($accStatus !== 'active') {
                        logAudit($pdo, (int)$user['id'], 'login_blocked_inactive', 'user', (int)$user['id'], "Blocked login for {$accStatus} account");
                        $error = $accStatus === 'suspended'
                            ? 'Your account has been suspended by campus administration. Please contact the administrator.'
                            : 'Your account has been deactivated. Please contact the campus administrator.';
                    } else {
                        // Reset rate-limiting counters in both DB and session
                        unset($_SESSION['login_failed_attempts'], $_SESSION['login_lockout_until']);
                        try {
                            $pdo->prepare('DELETE FROM login_attempts WHERE ip_address = ? AND identifier_hash = ?')
                                ->execute([$clientIp, $identifierHash]);
                        } catch (Throwable $e) {}

                        session_regenerate_id(true);

                        $_SESSION['user_id'] = (int) $user['id'];
                        $_SESSION['user_name'] = $user['name'];
                        $_SESSION['name'] = $user['name'];
                        $_SESSION['email'] = $user['email'];
                        $_SESSION['student_id'] = $user['student_id'] ?? '';
                        $_SESSION['role'] = $user['role'];
                        $_SESSION['ssg_designation'] = $user['ssg_designation'] ?? null;
                        $_SESSION['user_type'] = $user['user_type'] ?? 'student';
                        $_SESSION['verification_status'] = $user['verification_status'] ?? 'pending';
                        $_SESSION['email_verification_status'] = $user['email_verification_status'] ?? 'unverified';
                        $_SESSION['profile_picture'] = $user['profile_picture'] ?? null;
                        $_SESSION['account_status'] = $accStatus;
                        $_SESSION['terms_accepted_version'] = $user['terms_accepted_version'] ?? null;
                        $_SESSION['privacy_acknowledged_version'] = $user['privacy_acknowledged_version'] ?? null;

                        logAudit($pdo, (int)$user['id'], 'login_success', 'user', (int)$user['id'], "User logged in successfully");

                        // Optional redirect if they tried accessing a protected page earlier
                        $redirect = $_SESSION['redirect_after_login'] ?? '';
                        unset($_SESSION['redirect_after_login']);

                        $disallowed = [
                            'create_admin.php',
                            'setup_admin.php',
                            'login.php',
                            'logout.php',
                            'register.php'
                        ];

                        $isTargetAllowed = false;
                        if (!empty($redirect) && strpos($redirect, BASE_URL) === 0) {
                            $isTargetAllowed = true;
                            foreach ($disallowed as $blocked) {
                                if (stripos($redirect, $blocked) !== false) {
                                    $isTargetAllowed = false;
                                    break;
                                }
                            }
                            // Students must never be redirected into /admin/ or /ssg/
                            if ($user['role'] === 'user' && (stripos($redirect, '/admin/') !== false || stripos($redirect, '/ssg/') !== false)) {
                                $isTargetAllowed = false;
                            }
                            // SSG personnel must never be redirected into system-admin-only endpoints
                            if ($user['role'] === 'ssg') {
                                foreach (['/admin/index.php', '/admin/users.php', '/admin/ssg_accounts.php', '/admin/audit_logs.php', '/admin/settings.php', 'create_admin.php'] as $adminOnlyPath) {
                                    if (stripos($redirect, $adminOnlyPath) !== false) {
                                        $isTargetAllowed = false;
                                        break;
                                    }
                                }
                            }
                        }

                        if (userNeedsLegalReacceptance($user, $pdo)) {
                            if ($isTargetAllowed) {
                                $_SESSION['redirect_after_legal'] = $redirect;
                            }
                            header('Location: ' . BASE_URL . 'legal_update.php');
                            exit;
                        }

                        if ($isTargetAllowed) {
                            header('Location: ' . $redirect);
                            exit;
                        }

                        header('Location: ' . BASE_URL . defaultHomeForRole($user['role']));
                        exit;
                    }
                } else {
                    $failedCount = 1;
                    try {
                        $pdo->prepare("
                            INSERT INTO login_attempts (ip_address, identifier_hash, failed_attempts, last_failed_at, locked_until)
                            VALUES (?, ?, 1, NOW(), NULL)
                            ON DUPLICATE KEY UPDATE
                                failed_attempts = IF(last_failed_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE), 1, failed_attempts + 1),
                                last_failed_at = NOW(),
                                locked_until = IF(
                                    IF(last_failed_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE), 1, failed_attempts + 1) >= ?,
                                    DATE_ADD(NOW(), INTERVAL ? SECOND),
                                    NULL
                                )
                        ")->execute([$clientIp, $identifierHash, $maxAttempts, $lockoutSeconds]);

                        $cntStmt = $pdo->prepare('SELECT failed_attempts, UNIX_TIMESTAMP(locked_until) AS lock_ts FROM login_attempts WHERE ip_address = ? AND identifier_hash = ? LIMIT 1');
                        $cntStmt->execute([$clientIp, $identifierHash]);
                        $cntRow = $cntStmt->fetch(PDO::FETCH_ASSOC);
                        if ($cntRow) {
                            $failedCount = (int)$cntRow['failed_attempts'];
                        }
                    } catch (Throwable $e) {
                        $failedCount = ($_SESSION['login_failed_attempts'] ?? 0) + 1;
                        $_SESSION['login_failed_attempts'] = $failedCount;
                    }

                    if ($failedCount >= $maxAttempts) {
                        $error = 'Too many failed login attempts. Access for this account from your network is temporarily locked for 15 minutes.';
                    } else {
                        $remaining = $maxAttempts - $failedCount;
                        $error = "Invalid credentials. Please verify your email/student ID and password. ({$remaining} attempt(s) remaining before temporary cooldown).";
                    }
                }
            }
        }
    }
}

$pageTitle = 'Sign In - FindItBack';
$footerMode = 'none';
require 'includes/header.php';
?>

<div class="fib-auth-wrap auth-container">
    <section class="fib-auth-card fib-auth-card-clean form-card">
        <div class="fib-auth-brand">
            <span class="fib-auth-mark" aria-hidden="true"><span></span><span></span><span></span><span></span></span>
            <span class="fib-auth-wordmark">FindItBack<span class="brand-period">.</span></span>
        </div>

        <div class="fib-auth-header">
            <h1 class="fib-auth-title">Welcome back</h1>
            <p class="fib-auth-subtitle">Sign in with your email, Student ID, or Staff ID.</p>
        </div>

        <?php if ($infoMessage): ?>
            <div class="fib-alert fib-alert-info" role="status">
                <div class="fib-alert-body">
                    <?= renderIcon('info', '', 16) ?>
                    <div><?= htmlspecialchars($infoMessage, ENT_QUOTES, 'UTF-8') ?></div>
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

        <form method="POST" action="login.php" class="fib-form-stack">
            <?= csrfField() ?>

            <div>
                <label for="login_input" class="fib-label">
                    Email or Institutional ID <span class="fib-req">*</span>
                </label>
                <input
                    type="text"
                    id="login_input"
                    name="login_input"
                    class="fib-input"
                    placeholder="e.g. 8240779, EMP-1024, or email"
                    value="<?= htmlspecialchars($loginInput, ENT_QUOTES, 'UTF-8') ?>"
                    required
                    autofocus
                >
            </div>

            <div>
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:5px;">
                    <label for="password" class="fib-label" style="margin-bottom:0;">
                        Password <span class="fib-req">*</span>
                    </label>
                    <a href="<?= BASE_URL ?>forgot_password.php" style="font-size:12px; font-weight:600; color:var(--fib-primary);">
                        Forgot password?
                    </a>
                </div>
                <div class="fib-password-wrap">
                    <input
                        type="password"
                        id="password"
                        name="password"
                        class="fib-input"
                        placeholder="Enter your password"
                        required
                    >
                    <button
                        type="button"
                        class="fib-password-toggle"
                        data-toggle-password="password"
                        aria-label="Show password"
                        aria-pressed="false"
                        title="Show or hide password"
                    >
                        <span class="icon-eye-show" style="display:inline-flex;"><?= renderIcon('eye', '', 16) ?></span>
                        <span class="icon-eye-hide" style="display:none;"><?= renderIcon('eye-off', '', 16) ?></span>
                    </button>
                </div>
            </div>

            <button
                type="submit"
                class="fib-btn fib-btn-primary fib-btn-block"
                <?= $dbLockedUntil > time() ? 'disabled' : '' ?>
                style="margin-top:4px; min-height:40px;"
            >
                <?php if ($dbLockedUntil > time()): ?>
                    <?= renderIcon('clock', '', 15) ?> Login Temporarily Locked
                <?php else: ?>
                    Sign In <?= renderIcon('arrow-right', '', 15) ?>
                <?php endif; ?>
            </button>
        </form>

        <div class="fib-auth-footer">
            Don't have an account?
            <a href="register.php">Create an account</a>
            <div style="margin-top:8px; font-size:12px; color:var(--fib-muted);">
                <a href="<?= BASE_URL ?>terms.php" style="color:var(--fib-muted); text-decoration:underline;">Terms of Use</a>
                &middot;
                <a href="<?= BASE_URL ?>privacy.php" style="color:var(--fib-muted); text-decoration:underline;">Privacy Notice</a>
            </div>
        </div>
    </section>
</div>

<?php require 'includes/footer.php'; ?>
