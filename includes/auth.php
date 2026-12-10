<?php
if (session_status() === PHP_SESSION_NONE) {
    $isHttpsRequest = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
    );

    // Enable strict session mode and hardened cookie attributes before starting the session
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.cookie_httponly', '1');
        @ini_set('session.cookie_samesite', 'Lax');
        if ($isHttpsRequest) {
            @ini_set('session.cookie_secure', '1');
        }
    }

    $cookieParams = session_get_cookie_params();
    session_set_cookie_params([
        'lifetime' => $cookieParams['lifetime'],
        'path'     => $cookieParams['path'] ?: '/',
        'domain'   => $cookieParams['domain'],
        'secure'   => $isHttpsRequest,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
}

require_once __DIR__ . '/legal.php';

function isLoggedIn(): bool {
    return !empty($_SESSION['user_id']);
}

function clearSessionAndCookie(): void {
    $_SESSION = [];
    if (PHP_SAPI !== 'cli' && !headers_sent() && ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        $isHttpsRequest = (
            (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
            (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
        );
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => ($p['path'] ?? '') !== '' ? $p['path'] : '/',
            'domain'   => $p['domain'] ?? '',
            'secure'   => (bool) ($p['secure'] ?: $isHttpsRequest),
            'httponly' => true,
            'samesite' => $p['samesite'] ?: 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

// 30-minute idle session timeout check for campus lab/kiosk computers
if (isLoggedIn()) {
    $maxIdleTime = 1800; // 30 minutes in seconds
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $maxIdleTime)) {
        clearSessionAndCookie();
        header('Location: ' . BASE_URL . 'login.php?timeout=1');
        exit;
    }
    $_SESSION['last_activity'] = time();
}

function forceLogoutAndRedirect(string $queryParam = 'inactive=1'): void {
    clearSessionAndCookie();
    header('Location: ' . BASE_URL . 'login.php?' . $queryParam);
    exit;
}

/**
 * Synchronize session state with live DB record and revoke deactivated/suspended sessions.
 */
function syncActiveUserSession(?PDO $pdo = null, bool $redirectIfInactive = true): bool {
    if (!isLoggedIn()) {
        return false;
    }

    if (!$pdo && isset($GLOBALS['pdo'])) {
        $pdo = $GLOBALS['pdo'];
    }
    if (!$pdo) {
        return true;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT id, name, email, student_id, role, ssg_designation, user_type,
                    verification_status, email_verification_status, profile_picture, account_status,
                    terms_accepted_version, privacy_acknowledged_version
             FROM users WHERE id = ? LIMIT 1'
        );
        $stmt->execute([currentUserId()]);
        $accRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$accRow || strtolower((string) ($accRow['account_status'] ?? 'active')) !== 'active') {
            if ($redirectIfInactive && PHP_SAPI !== 'cli' && !headers_sent()) {
                forceLogoutAndRedirect('inactive=1');
            }
            clearSessionAndCookie();
            return false;
        }

        $_SESSION['user_name'] = $accRow['name'];
        $_SESSION['name'] = $accRow['name'];
        $_SESSION['email'] = $accRow['email'];
        $_SESSION['student_id'] = $accRow['student_id'] ?? '';
        $_SESSION['role'] = $accRow['role'];
        $_SESSION['ssg_designation'] = $accRow['ssg_designation'] ?? null;
        $_SESSION['user_type'] = $accRow['user_type'] ?? 'student';
        $_SESSION['verification_status'] = $accRow['verification_status'] ?? 'pending';
        $_SESSION['email_verification_status'] = $accRow['email_verification_status'] ?? 'unverified';
        $_SESSION['profile_picture'] = $accRow['profile_picture'] ?? null;
        $_SESSION['account_status'] = 'active';
        $_SESSION['terms_accepted_version'] = $accRow['terms_accepted_version'] ?? null;
        $_SESSION['privacy_acknowledged_version'] = $accRow['privacy_acknowledged_version'] ?? null;
        return true;
    } catch (Throwable $e) {
        error_log('Session verification sync error: ' . $e->getMessage());
        return true;
    }
}

function requireLogin(): void {
    if (!isLoggedIn()) {
        $currentUrl = $_SERVER['REQUEST_URI'] ?? '';
        // Never store auth endpoints or setup scripts as redirect target
        if (
            strpos($currentUrl, 'create_admin.php') === false &&
            strpos($currentUrl, 'setup_admin.php') === false &&
            strpos($currentUrl, 'login.php') === false &&
            strpos($currentUrl, 'logout.php') === false &&
            strpos($currentUrl, 'register.php') === false &&
            strpos($currentUrl, 'forgot_password.php') === false &&
            strpos($currentUrl, 'reset_password.php') === false
        ) {
            $_SESSION['redirect_after_login'] = $currentUrl;
        } else {
            unset($_SESSION['redirect_after_login']);
        }
        header('Location: ' . BASE_URL . 'login.php');
        exit;
    }

    syncActiveUserSession($GLOBALS['pdo'] ?? null, true);

    if (PHP_SAPI !== 'cli' && !headers_sent() && function_exists('userNeedsLegalReacceptance')) {
        $scriptBase = strtolower(basename(str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '')));
        $legalExempt = ['legal_update.php', 'logout.php', 'terms.php', 'privacy.php', 'help.php'];
        if (!in_array($scriptBase, $legalExempt, true) && userNeedsLegalReacceptance($_SESSION, $GLOBALS['pdo'] ?? null)) {
            $reqUri = $_SERVER['REQUEST_URI'] ?? '';
            if ($reqUri !== '' && strpos($reqUri, 'legal_update.php') === false) {
                $_SESSION['redirect_after_legal'] = $reqUri;
            }
            header('Location: ' . BASE_URL . 'legal_update.php');
            exit;
        }
    }
}

function defaultHomeForRole(?string $role = null): string {
    $r = strtolower(trim((string)($role ?? ($_SESSION['role'] ?? 'user'))));
    if ($r === 'admin') {
        return 'admin/index.php';
    }
    if ($r === 'ssg') {
        return 'ssg/index.php';
    }
    return 'dashboard.php';
}

function renderForbiddenPage(string $title, string $message, string $backHref, string $backLabel): void {
    http_response_code(403);
    require_once __DIR__ . '/../config/config.php';
    $pageTitle = $title . ' - FindItBack';
    $footerMode = 'none';
    require_once __DIR__ . '/header.php';
    echo '<div class="fib-page-narrow"><div class="fib-card"><div class="fib-empty">
            <div class="fib-empty-icon">' . renderIcon('lock', '', 24) . '</div>
            <h1 style="margin:0 0 8px; font-size:22px; font-weight:800; color:var(--fib-danger-text);">403 - Access Denied</h1>
            <p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>
            <a href="' . htmlspecialchars(BASE_URL . ltrim($backHref, '/'), ENT_QUOTES, 'UTF-8') . '" class="fib-btn fib-btn-primary">' . htmlspecialchars($backLabel, ENT_QUOTES, 'UTF-8') . '</a>
          </div></div></div>';
    require_once __DIR__ . '/footer.php';
    exit;
}

function requireAdmin(): void {
    requireLogin();

    if (($_SESSION['role'] ?? 'user') !== 'admin') {
        $back = isSsg() ? 'ssg/index.php' : 'dashboard.php';
        $backLabel = isSsg() ? 'Go to SSG Portal' : 'Go to Student Dashboard';
        renderForbiddenPage('Access Denied', 'System Administrator privileges are required to view this page.', $back, $backLabel);
    }
}

function requireCustodian(): void {
    requireLogin();

    if (!canManageCustody()) {
        renderForbiddenPage('Access Denied', 'Authorized SSG Lost & Found personnel privileges are required to view this page.', 'dashboard.php', 'Go to Student Dashboard');
    }
}

function isAdmin(): bool {
    return ($_SESSION['role'] ?? '') === 'admin';
}

function isSsg(): bool {
    return ($_SESSION['role'] ?? '') === 'ssg';
}

function canManageCustody(): bool {
    $r = $_SESSION['role'] ?? '';
    return $r === 'ssg' || $r === 'admin';
}

function getSystemSettings(?PDO $pdo = null, bool $fresh = false): array {
    static $cache = null;
    if ($cache !== null && !$fresh) {
        return $cache;
    }

    $defaults = [
        'custody_office_name'      => 'Supreme Student Government (SSG) Office',
        'custody_office_location'  => 'SSG Office, Cebu Technological University - Daanbantayan Campus',
        'custody_office_hours'     => 'Monday to Friday, 8:00 AM - 5:00 PM',
        'unclaimed_review_days'    => '60',
        'unclaimed_critical_days'  => '90',
        'require_claim_evidence'   => '1',
        'admin_notification_email' => '',
        'terms_version'            => '2026.1',
        'privacy_version'          => '2026.1',
        'legal_reaccept_policy'    => 'version_mismatch',
    ];

    if (!$pdo && isset($GLOBALS['pdo'])) {
        $pdo = $GLOBALS['pdo'];
    }
    if ($pdo) {
        try {
            $rows = $pdo->query('SELECT setting_key, setting_value FROM system_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
            if (is_array($rows)) {
                $defaults = array_merge($defaults, $rows);
            }
        } catch (Throwable $e) {
            // Fallback cleanly if settings table is unavailable
        }
    }

    $cache = $defaults;
    return $cache;
}

function getSystemSetting(?PDO $pdo, string $key, string $default = ''): string {
    $all = getSystemSettings($pdo);
    return isset($all[$key]) && $all[$key] !== '' ? (string)$all[$key] : $default;
}

function currentUserId(): int {
    return (int) ($_SESSION['user_id'] ?? 0);
}

function currentUserName(): string {
    return $_SESSION['name'] ?? $_SESSION['user_name'] ?? 'User';
}

function userType(): string {
    return $_SESSION['user_type'] ?? 'student';
}

/**
 * Normalize student/staff institutional ID for canonical duplicate prevention.
 * Strips spaces, dashes, dots, slashes and converts to uppercase.
 */
function normalizeInstitutionalId(string $raw): string {
    $cleaned = strtoupper(trim($raw));
    return (string) preg_replace('/[^A-Z0-9]/', '', $cleaned);
}

/**
 * Compare registered legal name against printed institutional ID name while
 * reasonably tolerating middle names/initials, ordering (LAST, FIRST), and suffixes.
 */
function compareInstitutionalNames(string $registeredName, ?string $idPrintedName): array {
    $idPrintedName = trim((string)($idPrintedName ?? ''));
    if ($idPrintedName === '') {
        return ['status' => 'unreviewed', 'label' => 'ID Name Not Recorded', 'score' => 0];
    }

    static $suffixes = ['JR', 'SR', 'II', 'III', 'IV', 'V'];

    $tokenize = function (string $name) use ($suffixes): array {
        $upper = strtoupper(trim($name));
        $upper = str_replace([',', '.', '-', "'"], ' ', $upper);
        $parts = preg_split('/\s+/', $upper, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $core = [];
        $suffixList = [];
        foreach ($parts as $p) {
            if (in_array($p, $suffixes, true)) {
                $suffixList[] = $p;
            } elseif (strlen($p) >= 1) {
                $core[] = $p;
            }
        }
        return ['raw' => $upper, 'core' => $core, 'suffix' => $suffixList];
    };

    $reg = $tokenize($registeredName);
    $prt = $tokenize($idPrintedName);

    if (empty($reg['core']) || empty($prt['core'])) {
        return ['status' => 'mismatch', 'label' => 'Mismatch', 'score' => 0];
    }

    if ($reg['raw'] === $prt['raw']) {
        return ['status' => 'exact', 'label' => 'Exact Match', 'score' => 100];
    }

    // Expandable token match allowing middle initials (e.g., "D" matching "Dela") and Last, First reordering
    $matchedTokens = 0;
    $unmatchedShort = 0;
    $shorter = count($reg['core']) <= count($prt['core']) ? $reg['core'] : $prt['core'];
    $longer  = count($reg['core']) > count($prt['core'])  ? $reg['core'] : $prt['core'];

    foreach ($shorter as $tok) {
        $found = false;
        foreach ($longer as $ltok) {
            if ($tok === $ltok) {
                $found = true;
                break;
            }
            // Middle initial tolerance (1-letter token matches prefix of full middle name)
            if ((strlen($tok) === 1 && strpos($ltok, $tok) === 0) || (strlen($ltok) === 1 && strpos($tok, $ltok) === 0)) {
                $found = true;
                break;
            }
        }
        if ($found) {
            $matchedTokens++;
        } else {
            $unmatchedShort++;
        }
    }

    $ratio = count($shorter) > 0 ? ($matchedTokens / count($shorter)) : 0.0;
    if ($ratio >= 0.999 && $matchedTokens >= 2) {
        return ['status' => 'compatible', 'label' => 'Compatible Match (Format / Middle Name Variance)', 'score' => 90];
    }
    if ($ratio >= 0.65 && $matchedTokens >= 2) {
        return ['status' => 'partial', 'label' => 'Partial Overlap — Review Carefully', 'score' => 65];
    }

    return ['status' => 'mismatch', 'label' => 'Possible Name Mismatch', 'score' => 20];
}

/**
 * Validate uploaded image or institutional ID file rigorously on server side.
 */
function validateSecureUpload(array $file, int $maxBytes, bool $allowPdf = false, bool $allowLocalFile = false): array {
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'error' => 'No file was uploaded.'];
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        $mb = round($maxBytes / (1024 * 1024), 1);
        return ['ok' => false, 'error' => "File size exceeds the maximum allowed limit ({$mb}MB)."];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'File upload encountered a server error. Please try again.'];
    }
    if (($file['size'] ?? 0) <= 0 || $file['size'] > $maxBytes) {
        $mb = round($maxBytes / (1024 * 1024), 1);
        return ['ok' => false, 'error' => "File size must be greater than 0 and under {$mb}MB."];
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    $isValidSource = $allowLocalFile
        ? ($tmpPath !== '' && (is_uploaded_file($tmpPath) || is_file($tmpPath)))
        : ($tmpPath !== '' && is_uploaded_file($tmpPath));
    if (!$isValidSource) {
        return ['ok' => false, 'error' => 'Invalid uploaded file source.'];
    }

    // Reject null bytes, control chars, or disallowed/executable extensions cleanly
    $origName = (string) ($file['name'] ?? '');
    if (strpos($origName, "\0") !== false || preg_match('/[\x00-\x1F\x7F]/', $origName)) {
        return ['ok' => false, 'error' => 'Invalid characters in uploaded filename.'];
    }
    $origBase = basename($origName);
    if (preg_match('/\.(php|phtml|phar|php[3-8]|phps|cgi|pl|sh|exe|bat|cmd|asp|aspx|jsp|shtml|js|svg|html|htm)(\.|$)/i', $origBase)) {
        return ['ok' => false, 'error' => 'Executable or active-script filenames are not permitted.'];
    }
    $origExt = strtolower(pathinfo($origBase, PATHINFO_EXTENSION));
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
    if ($allowPdf) {
        $allowedExts[] = 'pdf';
    }
    if ($origExt === '' || !in_array($origExt, $allowedExts, true)) {
        $fmtList = $allowPdf ? 'JPG, JPEG, PNG, WEBP, or PDF' : 'JPG, JPEG, PNG, or WEBP';
        return ['ok' => false, 'error' => "Invalid file extension. Only {$fmtList} files are allowed."];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmpPath);

    $allowedMimes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    if ($allowPdf) {
        $allowedMimes['application/pdf'] = 'pdf';
    }

    if (!isset($allowedMimes[$mime])) {
        $fmtList = $allowPdf ? 'JPG, PNG, WEBP, or PDF' : 'JPG, PNG, or WEBP';
        return ['ok' => false, 'error' => "File content does not match an allowed format ({$fmtList})."];
    }

    // Scan first 4KB for embedded PHP / script / binary headers + full payload for <?php tags
    $head = (string) @file_get_contents($tmpPath, false, null, 0, 4096);
    if ($head === '' || preg_match('/<\?php|<\?=|<script\b/i', $head) || strpos($head, "MZ") === 0) {
        return ['ok' => false, 'error' => 'Rejected potentially unsafe file contents.'];
    }
    $fullContent = (string) @file_get_contents($tmpPath);
    if ($fullContent !== '' && preg_match('/<\?php\b/i', $fullContent)) {
        return ['ok' => false, 'error' => 'Rejected potentially unsafe embedded code in file.'];
    }

    // Validate PDF magic header or image dimensions/MIME
    if ($mime === 'application/pdf') {
        if (strpos(substr($head, 0, 1024), '%PDF-') === false) {
            return ['ok' => false, 'error' => 'Uploaded PDF document failed signature verification.'];
        }
    } else {
        $imgInfo = @getimagesize($tmpPath);
        if (!$imgInfo || empty($imgInfo[0]) || empty($imgInfo[1]) || ($imgInfo['mime'] ?? '') !== $mime) {
            return ['ok' => false, 'error' => 'Uploaded file is not a valid, readable image.'];
        }
    }

    return [
        'ok'   => true,
        'mime' => $mime,
        'ext'  => $allowedMimes[$mime],
    ];
}

function userVerificationStatus(?PDO $pdo = null): string {
    if (isAdmin()) {
        return 'verified';
    }
    if (!$pdo && isset($GLOBALS['pdo'])) {
        $pdo = $GLOBALS['pdo'];
    }
    if ($pdo && isLoggedIn()) {
        try {
            $stmt = $pdo->prepare('SELECT verification_status, email_verification_status, user_type, profile_picture, account_status FROM users WHERE id = ?');
            $stmt->execute([currentUserId()]);
            $row = $stmt->fetch();
            if ($row) {
                $_SESSION['verification_status'] = $row['verification_status'] ?? 'pending';
                $_SESSION['email_verification_status'] = $row['email_verification_status'] ?? 'unverified';
                $_SESSION['user_type'] = $row['user_type'] ?? 'student';
                $_SESSION['profile_picture'] = $row['profile_picture'] ?? null;
                $_SESSION['account_status'] = $row['account_status'] ?? 'active';
                return $_SESSION['verification_status'];
            }
        } catch (Throwable $e) {
            // fallback to session
        }
    }
    return $_SESSION['verification_status'] ?? 'pending';
}

function emailVerificationStatus(?PDO $pdo = null): string {
    if (isAdmin()) {
        return 'verified';
    }
    if (!$pdo && isset($GLOBALS['pdo'])) {
        $pdo = $GLOBALS['pdo'];
    }
    if ($pdo && isLoggedIn()) {
        userVerificationStatus($pdo);
    }
    return $_SESSION['email_verification_status'] ?? 'unverified';
}

function isEmailVerified(?PDO $pdo = null): bool {
    return emailVerificationStatus($pdo) === 'verified';
}

function isVerified(?PDO $pdo = null): bool {
    if (isAdmin()) {
        return true;
    }
    return userVerificationStatus($pdo) === 'verified';
}

/**
 * Full Phase 5 eligibility check for reporting items or submitting claims.
 */
function canUserReportOrClaim(?PDO $pdo = null): array {
    if (!isLoggedIn()) {
        return [
            'eligible'       => false,
            'email_verified' => false,
            'id_verified'    => false,
            'account_active' => false,
            'reasons'        => ['You must be logged in to perform this action.'],
        ];
    }

    if (isAdmin()) {
        return [
            'eligible'       => true,
            'email_verified' => true,
            'id_verified'    => true,
            'id_status'      => 'verified',
            'account_active' => true,
            'reasons'        => [],
        ];
    }

    if (!$pdo && isset($GLOBALS['pdo'])) {
        $pdo = $GLOBALS['pdo'];
    }

    $idStatus = userVerificationStatus($pdo);
    $emailStatus = $_SESSION['email_verification_status'] ?? 'unverified';
    $accStatus = strtolower((string)($_SESSION['account_status'] ?? 'active'));

    $reasons = [];
    $accountActive = ($accStatus === 'active');
    $emailVerified = ($emailStatus === 'verified');
    $idVerified = ($idStatus === 'verified');

    if (!$accountActive) {
        $reasons[] = 'Your account is currently ' . $accStatus . '.';
    }
    if (!$emailVerified) {
        $reasons[] = 'Personal email verification is required.';
    }
    if (!$idVerified) {
        $reasons[] = 'Institutional ID identity verification is currently ' . str_replace('_', ' ', $idStatus) . '.';
    }

    return [
        'eligible'       => ($accountActive && $emailVerified && $idVerified),
        'email_verified' => $emailVerified,
        'id_verified'    => $idVerified,
        'id_status'      => $idStatus,
        'account_active' => $accountActive,
        'reasons'        => $reasons,
    ];
}

function userProfilePicture(?PDO $pdo = null): ?string {
    if (!$pdo && isset($GLOBALS['pdo'])) {
        $pdo = $GLOBALS['pdo'];
    }
    if ($pdo && isLoggedIn() && !array_key_exists('profile_picture', $_SESSION)) {
        userVerificationStatus($pdo);
    }
    $path = $_SESSION['profile_picture'] ?? null;
    if (!empty($path)) {
        $clean = ltrim(str_replace('\\', '/', $path), '/');
        $full = __DIR__ . '/../' . $clean;
        if (is_file($full)) {
            return $clean;
        }
    }
    return null;
}

function refreshUserSession(PDO $pdo): void {
    if (!isLoggedIn()) {
        return;
    }
    try {
        $stmt = $pdo->prepare('SELECT name, student_id, email, role, ssg_designation, user_type, verification_status, email_verification_status, profile_picture, account_status, terms_accepted_version, privacy_acknowledged_version FROM users WHERE id = ?');
        $stmt->execute([currentUserId()]);
        $u = $stmt->fetch();
        if ($u) {
            $_SESSION['user_name'] = $u['name'];
            $_SESSION['name'] = $u['name'];
            $_SESSION['email'] = $u['email'];
            $_SESSION['student_id'] = $u['student_id'] ?? '';
            $_SESSION['role'] = $u['role'];
            $_SESSION['ssg_designation'] = $u['ssg_designation'] ?? null;
            $_SESSION['user_type'] = $u['user_type'] ?? 'student';
            $_SESSION['verification_status'] = $u['verification_status'] ?? 'pending';
            $_SESSION['email_verification_status'] = $u['email_verification_status'] ?? 'unverified';
            $_SESSION['profile_picture'] = $u['profile_picture'] ?? null;
            $_SESSION['account_status'] = $u['account_status'] ?? 'active';
            $_SESSION['terms_accepted_version'] = $u['terms_accepted_version'] ?? null;
            $_SESSION['privacy_acknowledged_version'] = $u['privacy_acknowledged_version'] ?? null;
        }
    } catch (Throwable $e) {}
}

function requireVerified(?PDO $pdo = null): void {
    requireLogin();
    $elig = canUserReportOrClaim($pdo);
    if (!$elig['eligible']) {
        header('Location: ' . BASE_URL . 'profile.php?unverified=1');
        exit;
    }
}

function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function validateCsrf(): bool {
    $token = $_POST['csrf_token'] ?? '';
    if (empty($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

function logAudit(PDO $pdo, ?int $actorId, string $action, string $entityType, ?int $entityId, ?string $details = null): void {
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, details, created_at)
             VALUES (?, ?, ?, ?, ?, NOW())"
        );
        $stmt->execute([$actorId, $action, $entityType, $entityId, $details]);
    } catch (Throwable $e) {
        // Fail silently so audit failures never break critical business transactions
        error_log("Failed to write audit log: " . $e->getMessage());
    }
}

function escapeLike(string $value): string {
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
}

/**
 * Shared filter/search builder for the custodian claims queue and CSV export.
 * Uses explicit item_id and claim_id filters plus escaped LIKE wildcards.
 *
 * @return array{whereSql:string, params:array, status:string, item_id:int, claim_id:int, search:string}
 */
function buildClaimsFilterWhere(array $input): array {
    $allowedStatuses = ['queue', 'pending', 'needs_information', 'under_verification', 'approved', 'completed', 'rejected'];
    $rawStatus = strtolower(trim((string)($input['status'] ?? '')));
    $filterStatus = in_array($rawStatus, $allowedStatuses, true) ? $rawStatus : '';

    $filterItemId = filter_var($input['item_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
    $filterClaimId = filter_var($input['claim_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
    $search = mb_substr(trim((string)($input['search'] ?? '')), 0, 120);

    $whereSql = ' WHERE 1=1';
    $params = [];

    if ($filterStatus === 'queue') {
        $whereSql .= " AND claims.status IN ('pending', 'needs_information', 'under_verification')";
    } elseif ($filterStatus !== '') {
        $whereSql .= ' AND claims.status = ?';
        $params[] = $filterStatus;
    }

    if ($filterItemId > 0) {
        $whereSql .= ' AND claims.item_id = ?';
        $params[] = $filterItemId;
    }

    if ($filterClaimId > 0) {
        $whereSql .= ' AND claims.id = ?';
        $params[] = $filterClaimId;
    }

    if ($search !== '') {
        $term = '%' . escapeLike($search) . '%';
        $whereSql .= " AND (items.title LIKE ? ESCAPE '!' OR users.name LIKE ? ESCAPE '!' OR users.student_id LIKE ? ESCAPE '!' OR COALESCE(claims.released_to, '') LIKE ? ESCAPE '!'";
        array_push($params, $term, $term, $term, $term);

        if (preg_match('/^#(\d+)$/', $search, $m)) {
            $idNum = (int)$m[1];
            if ($idNum > 0) {
                $whereSql .= ' OR claims.id = ? OR claims.item_id = ?';
                $params[] = $idNum;
                $params[] = $idNum;
            }
        }
        $whereSql .= ')';
    }

    return [
        'whereSql' => $whereSql,
        'params'   => $params,
        'status'   => $filterStatus,
        'item_id'  => $filterItemId,
        'claim_id' => $filterClaimId,
        'search'   => $search,
    ];
}

/**
 * Mitigate CSV formula injection (CWE-1236) including leading whitespace or control chars.
 */
function sanitizeCsvCell($value): string {
    $str = (string) $value;
    if ($str === '') {
        return '';
    }
    $trimmedLeft = ltrim($str, " \t\r\n\0\x0B");
    if (
        in_array($str[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true) ||
        ($trimmedLeft !== '' && in_array($trimmedLeft[0], ['=', '+', '-', '@'], true))
    ) {
        return "'" . $str;
    }
    return $str;
}
