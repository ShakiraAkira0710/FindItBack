<?php
require_once 'config/config.php';
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/icons.php';
require_once 'includes/notifications.php';
require_once 'includes/mailer.php';
require_once 'includes/academic_catalog.php';

requireLogin();

$userId = currentUserId();

$stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
$stmt->execute([$userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    forceLogoutAndRedirect('inactive=1');
}

$avatarSuccess = '';
$avatarError = '';
$emailSuccess = '';
$emailError = '';
$profileSuccess = '';
$profileError = '';
$passwordSuccess = '';
$passwordError = '';

$unverifiedNotice = isset($_GET['unverified']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $avatarError = $profileError = $passwordError = $emailError = 'Security token invalid or expired. Please refresh and try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'upload_avatar') {
            if (!isset($_FILES['avatar']) || $_FILES['avatar']['error'] === UPLOAD_ERR_NO_FILE) {
                $avatarError = 'Please select a profile picture (JPG, JPEG, PNG, or WEBP, max 2MB).';
            } else {
                $val = validateSecureUpload($_FILES['avatar'], 2 * 1024 * 1024, false);
                if (!$val['ok']) {
                    $avatarError = $val['error'];
                } else {
                    $avatarDir = __DIR__ . '/uploads/avatars/';
                    if (!is_dir($avatarDir)) {
                        mkdir($avatarDir, 0755, true);
                    }

                    $safeAvatarName = bin2hex(random_bytes(16)) . '.' . $val['ext'];
                    $targetPath = $avatarDir . $safeAvatarName;
                    $relativeAvatar = 'uploads/avatars/' . $safeAvatarName;

                    if (move_uploaded_file($_FILES['avatar']['tmp_name'], $targetPath)) {
                        try {
                            $oldAvatar = $user['profile_picture'] ?? null;
                            $upd = $pdo->prepare('UPDATE users SET profile_picture = ? WHERE id = ?');
                            $upd->execute([$relativeAvatar, $userId]);

                            if (!empty($oldAvatar) && strpos($oldAvatar, 'uploads/avatars/') === 0) {
                                $oldFull = __DIR__ . '/' . ltrim($oldAvatar, '/');
                                if (is_file($oldFull) && realpath($oldFull) !== realpath($targetPath)) {
                                    @unlink($oldFull);
                                }
                            }

                            refreshUserSession($pdo);
                            $stmt->execute([$userId]);
                            $user = $stmt->fetch(PDO::FETCH_ASSOC);

                            logAudit($pdo, $userId, 'update_avatar', 'user', $userId, 'User updated profile picture');
                            $avatarSuccess = 'Profile picture updated successfully!';
                        } catch (Throwable $e) {
                            if (is_file($targetPath)) {
                                @unlink($targetPath);
                            }
                            error_log('Avatar update DB error: ' . $e->getMessage());
                            $avatarError = 'Could not update your profile picture right now. Please try again.';
                        }
                    } else {
                        $avatarError = 'Could not save the uploaded profile picture. Please try again.';
                    }
                }
            }

        } elseif ($action === 'remove_avatar') {
            $oldAvatar = $user['profile_picture'] ?? null;
            $upd = $pdo->prepare('UPDATE users SET profile_picture = NULL WHERE id = ?');
            $upd->execute([$userId]);

            if (!empty($oldAvatar) && strpos($oldAvatar, 'uploads/avatars/') === 0) {
                $oldFull = __DIR__ . '/' . ltrim($oldAvatar, '/');
                if (is_file($oldFull)) {
                    @unlink($oldFull);
                }
            }

            refreshUserSession($pdo);
            $stmt->execute([$userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            logAudit($pdo, $userId, 'remove_avatar', 'user', $userId, 'User removed profile picture');
            $avatarSuccess = 'Profile picture removed. Default initials avatar restored.';

        } elseif ($action === 'send_email_verification') {
            if (($user['email_verification_status'] ?? 'unverified') === 'verified') {
                $emailSuccess = 'Your personal email address is already verified.';
            } elseif (!isSmtpConfigured()) {
                $emailError = 'Automated email delivery (SMTP) is currently unavailable on this server. Please contact the CTU FindItBack administrator or configure PHPMailer SMTP in config/config.php.';
            } else {
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);
                $upd = $pdo->prepare('UPDATE users SET email_verification_token = ? WHERE id = ?');
                $upd->execute([$tokenHash, $userId]);

                createNotification(
                    $pdo,
                    $userId,
                    'Email verification is required for your personal email address before submitting reports or claims.',
                    null,
                    'profile.php',
                    'Email Verification Required',
                    true
                );

                $verifyUrl = buildAppAbsoluteUrl('verify_email.php?token=' . urlencode($rawToken));
                if ($verifyUrl === '') {
                    $emailError = 'Verification link could not be constructed due to an invalid canonical server URL configuration.';
                } else {
                    $mailBody = '<p>Hello ' . htmlspecialchars((string)$user['name'], ENT_QUOTES, 'UTF-8') . ',</p>'
                        . '<p>Please confirm your personal email address for FindItBack by clicking the link below:</p>'
                        . '<p><a href="' . htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8') . '">Verify Personal Email Address</a></p>';
                    $mailRes = sendAppEmail((string)$user['email'], (string)$user['name'], 'FindItBack - Confirm Personal Email', $mailBody);

                    logAudit($pdo, $userId, 'email_verification_requested', 'user', $userId, 'Personal email verification email requested');
                    if ($mailRes['ok']) {
                        $emailSuccess = 'A verification link has been sent to your personal email inbox.';
                    } else {
                        $emailError = $mailRes['error'] ?: 'Email delivery failed right now. Please try again later.';
                    }
                }
            }

        } elseif ($action === 'update_profile') {
            $isIdentityLocked = (($user['verification_status'] ?? 'pending') === 'verified') && !isAdmin();

            $postedName = trim($_POST['name'] ?? '');
            $postedIdNumber = trim($_POST['student_id'] ?? '');
            $contactNumber = trim($_POST['contact_number'] ?? '');
            $userType = $user['user_type'] ?? 'student';

            $collegeDept = trim($_POST['college_department'] ?? '');
            $academicProg = trim($_POST['academic_program'] ?? '');
            $yearLevel = trim($_POST['year_level'] ?? '');
            $section = trim($_POST['section'] ?? '');
            $deptOffice = trim($_POST['department_office'] ?? '');
            $position = trim($_POST['position'] ?? '');

            // Phase 3 & 4: Prevent ordinary users from modifying verified legal name or institutional ID
            if ($isIdentityLocked) {
                $postedNormId = normalizeInstitutionalId($postedIdNumber);
                $currentNormId = $user['normalized_student_id'] ?? normalizeInstitutionalId((string)($user['student_id'] ?? ''));

                if (
                    ($postedName !== '' && $postedName !== $user['name']) ||
                    ($postedIdNumber !== '' && $postedNormId !== $currentNormId)
                ) {
                    logAudit(
                        $pdo,
                        $userId,
                        'blocked_identity_modification',
                        'user',
                        $userId,
                        'Blocked attempt by verified user to alter legal name or institutional ID'
                    );
                    $profileError = 'Verified legal name and institutional ID are locked. Contact an administrator if a formal correction is needed.';
                }

                $name = $user['name'];
                $idNumber = (string)($user['student_id'] ?? '');
                $normalizedId = $currentNormId !== '' ? $currentNormId : null;
            } else {
                $name = $postedName;
                $idNumber = $postedIdNumber;
                $normalizedId = normalizeInstitutionalId($idNumber);

                if ($name === '' || strlen($name) < 2 || strlen($name) > 100) {
                    $profileError = 'Legal name must be between 2 and 100 characters.';
                } elseif (!isAdmin() && ($idNumber === '' || strlen($normalizedId) < 4)) {
                    $profileError = 'Campus ID number must contain at least 4 alphanumeric characters.';
                }
            }

            if ($profileError === '' && !$isIdentityLocked && $normalizedId !== null && $normalizedId !== '') {
                $chk = $pdo->prepare('SELECT id FROM users WHERE (normalized_student_id = ? OR student_id = ?) AND id != ? LIMIT 1');
                $chk->execute([$normalizedId, $idNumber, $userId]);
                if ($chk->fetch()) {
                    $profileError = 'That institutional ID number is already registered to another campus account.';
                }
            }

            if ($profileError === '' && $userType === 'student') {
                $existingCollege = trim((string)($user['college_department'] ?? ''));
                $existingProgram = trim((string)($user['academic_program'] ?? ''));
                $isUntouchedLegacyAcademic = ($existingCollege !== '' || $existingProgram !== '')
                    && !isValidAcademicProgramForCollege($existingCollege, $existingProgram)
                    && ($collegeDept === $existingCollege)
                    && ($academicProg === $existingProgram);

                if (!$isUntouchedLegacyAcademic) {
                    if ($collegeDept === '' || !isValidCollegeDepartment($collegeDept)) {
                        $profileError = 'Please select a valid College / Department.';
                    } elseif ($academicProg === '' || !isValidAcademicProgramForCollege($collegeDept, $academicProg)) {
                        $profileError = 'Please select a valid Academic Program for your chosen College / Department.';
                    }
                }
            }

            // Handle institutional ID document resubmission (strictly separate from profile picture!)
            $newIdImage = null;
            if ($profileError === '' && isset($_FILES['new_id_image']) && $_FILES['new_id_image']['error'] !== UPLOAD_ERR_NO_FILE) {
                $valId = validateSecureUpload($_FILES['new_id_image'], 5 * 1024 * 1024, true);
                if (!$valId['ok']) {
                    $profileError = $valId['error'];
                } else {
                    $uploadDir = __DIR__ . '/uploads/private/id_documents/';
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }

                    $safeFilename = bin2hex(random_bytes(16)) . '.' . $valId['ext'];
                    $targetPath = $uploadDir . $safeFilename;

                    if (move_uploaded_file($_FILES['new_id_image']['tmp_name'], $targetPath)) {
                        $newIdImage = 'uploads/private/id_documents/' . $safeFilename;
                    } else {
                        $profileError = 'Could not save the new ID document. Please try again.';
                    }
                }
            }

            if ($profileError === '') {
                try {
                    $pdo->beginTransaction();

                    $statusUpdate = $user['verification_status'];
                    $notesUpdate = $user['verification_notes'];
                    if ($newIdImage !== null) {
                        $statusUpdate = 'pending';
                        $notesUpdate = ($notesUpdate ? $notesUpdate . " | " : "") . "[User resubmitted ID on " . date('Y-m-d H:i') . "]";
                    }

                    $idDocToSave = $newIdImage ?? $user['id_image'];

                    $updateStmt = $pdo->prepare('
                        UPDATE users
                        SET name = ?,
                            student_id = ?,
                            normalized_student_id = ?,
                            contact_number = ?,
                            college_department = ?,
                            academic_program = ?,
                            year_level = ?,
                            section = ?,
                            department_office = ?,
                            position = ?,
                            id_image = ?,
                            verification_status = ?,
                            verification_notes = ?
                        WHERE id = ?
                    ');

                    $updateStmt->execute([
                        $name,
                        $idNumber !== '' ? $idNumber : null,
                        ($normalizedId !== null && $normalizedId !== '') ? $normalizedId : null,
                        $contactNumber ?: null,
                        $userType === 'student' ? ($collegeDept ?: null) : null,
                        $userType === 'student' ? ($academicProg ?: null) : null,
                        $userType === 'student' ? ($yearLevel ?: null) : null,
                        $userType === 'student' ? ($section ?: null) : null,
                        $userType === 'staff' ? ($deptOffice ?: null) : null,
                        $userType === 'staff' ? ($position ?: null) : null,
                        $idDocToSave,
                        $statusUpdate,
                        $notesUpdate,
                        $userId
                    ]);

                    $auditMsg = 'User updated profile details';
                    $auditAction = 'update_profile';
                    if ($newIdImage !== null) {
                        $auditMsg = 'User resubmitted institutional ID document for verification';
                        $auditAction = 'resubmit_id';
                    }
                    logAudit($pdo, $userId, $auditAction, 'user', $userId, $auditMsg);

                    $pdo->commit();

                    if ($newIdImage !== null && !empty($user['id_image']) && strpos($user['id_image'], 'uploads/private/id_documents/') === 0) {
                        $oldDoc = __DIR__ . '/' . ltrim($user['id_image'], '/');
                        if (is_file($oldDoc) && realpath($oldDoc) !== realpath(__DIR__ . '/' . $newIdImage)) {
                            @unlink($oldDoc);
                        }
                    }

                    refreshUserSession($pdo);
                    $stmt->execute([$userId]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);

                    $profileSuccess = $newIdImage !== null
                        ? 'Profile updated and your new ID document was submitted for administrator review!'
                        : 'Your profile details have been successfully updated.';
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if ($newIdImage && is_file(__DIR__ . '/' . $newIdImage)) {
                        @unlink(__DIR__ . '/' . $newIdImage);
                    }
                    error_log('Profile update error: ' . $e->getMessage());
                    $profileError = 'Could not update profile details. Please verify that your ID number is unique.';
                }
            }

        } elseif ($action === 'change_password') {
            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
                $passwordError = 'All password fields are required.';
            } elseif (!password_verify($currentPassword, $user['password'])) {
                $passwordError = 'Your current password is incorrect. Please try again.';
            } elseif (strlen($newPassword) < 8 || !preg_match('/[A-Za-z]/', $newPassword) || !preg_match('/[0-9]/', $newPassword)) {
                $passwordError = 'New password must be at least 8 characters long and contain both letters and numbers.';
            } elseif (!hash_equals($newPassword, $confirmPassword)) {
                $passwordError = 'The new passwords do not match. Please verify.';
            } else {
                $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                $updatePass = $pdo->prepare('UPDATE users SET password = ? WHERE id = ?');
                $updatePass->execute([$newHash, $userId]);

                logAudit($pdo, $userId, 'change_password', 'user', $userId, 'User changed account password');
                $passwordSuccess = 'Password updated successfully! Please use your new password next time you log in.';
            }
        }
    }
}

// Extract initials from user name
$nameParts = preg_split('/\s+/', trim((string)$user['name']));
$initials = strtoupper(substr($nameParts[0] ?? 'U', 0, 1) . (isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : ''));

$vStatus = $user['verification_status'] ?? 'pending';
$emailVStatus = $user['email_verification_status'] ?? 'unverified';
$uType = $user['user_type'] ?? 'student';
$isIdentityLocked = ($vStatus === 'verified' && !isAdmin());
$currentAvatar = userProfilePicture($pdo);

$statusBadges = [
    'verified'              => ['label' => 'ID Verified', 'bg' => '#eefbf5', 'color' => '#10b981', 'border' => '#c0edd8', 'icon' => 'check'],
    'pending'               => ['label' => 'ID Pending Review', 'bg' => '#fef9ee', 'color' => '#b45309', 'border' => '#fed7aa', 'icon' => 'clock'],
    'requires_resubmission' => ['label' => 'Resubmission Required', 'bg' => '#fff7ed', 'color' => '#c2410c', 'border' => '#ffedd5', 'icon' => 'help'],
    'rejected'              => ['label' => 'ID Rejected', 'bg' => '#fff0f2', 'color' => '#be2d46', 'border' => '#f6d1d8', 'icon' => 'close']
];
$badge = $statusBadges[$vStatus] ?? $statusBadges['pending'];

$pageTitle = 'Profile & Verification - FindItBack';
$footerMode = 'compact';
require 'includes/header.php';
?>

<div class="fib-page profile-page">

    <?php if ($unverifiedNotice): ?>
        <div class="fib-alert fib-alert-warning" role="alert">
            <div class="fib-alert-body">
                <?= renderIcon('lock', '', 18) ?>
                <div>
                    <strong style="display:block; margin-bottom:2px;">Complete Both Email &amp; Institutional ID Verification</strong>
                    <span>To protect campus property and prevent duplicate accounts, item reporting and claiming require an active account, a verified personal email, and an administrator-approved institutional ID.</span>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- PAGE HEADER -->
    <div class="fib-page-header">
        <div>
            <span class="fib-eyebrow">Account &amp; Verification</span>
            <h1 class="fib-page-title"><?= $user['role'] === 'admin' ? 'Administrator' : ucfirst($uType) ?> Profile</h1>
            <p class="fib-page-subtitle">Manage your profile picture, confirm email and institutional ID status, and update password security.</p>
        </div>
    </div>

    <!-- PROFILE OVERVIEW & PROFILE PICTURE MANAGEMENT CARD -->
    <div class="fib-card fib-card-pad" style="margin-bottom:20px;">
        <div class="fib-profile-hero">
            <div style="display:flex; align-items:center; gap:16px; flex-wrap:wrap;">
                <div class="fib-avatar-frame" id="profileAvatarFrame">
                    <?php if ($currentAvatar): ?>
                        <img id="profileAvatarImg" src="<?= BASE_URL . htmlspecialchars($currentAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="Profile Picture">
                    <?php else: ?>
                        <span id="profileAvatarInitials"><?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>
                </div>
                <div>
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:6px;">
                        <h2 style="margin:0; font-size:20px; font-weight:800; color:var(--fib-ink);">
                            <?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?>
                        </h2>
                        <span class="fib-badge <?= $vStatus === 'verified' ? 'fib-badge-success' : ($vStatus === 'rejected' ? 'fib-badge-danger' : 'fib-badge-warning') ?>">
                            <?= renderIcon($badge['icon'], '', 12) ?>
                            <?= htmlspecialchars($badge['label'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <span class="fib-badge <?= $emailVStatus === 'verified' ? 'fib-badge-info' : 'fib-badge-danger' ?>">
                            <?= $emailVStatus === 'verified' ? renderIcon('check', '', 11) : '' ?>
                            <?= $emailVStatus === 'verified' ? 'Email Verified' : 'Email Unverified' ?>
                        </span>
                    </div>
                    <div style="display:flex; flex-wrap:wrap; gap:14px; color:var(--fib-muted); font-size:13px; align-items:center;">
                        <span class="fib-item-meta-row">
                            <span style="color:var(--fib-primary);"><?= renderIcon('mail', '', 14) ?></span>
                            <?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <span class="fib-item-meta-row">
                            <span style="color:var(--fib-primary);"><?= renderIcon('id-card', '', 14) ?></span>
                            <?= $uType === 'staff' ? 'Staff ID' : 'Student ID' ?>: <strong style="color:var(--fib-ink);"><?= htmlspecialchars($user['student_id'] ?: 'Not Assigned', ENT_QUOTES, 'UTF-8') ?></strong>
                        </span>
                        <?php if (!empty($user['contact_number'])): ?>
                            <span class="fib-item-meta-row">
                                <span style="color:var(--fib-primary);"><?= renderIcon('phone', '', 14) ?></span>
                                <?= htmlspecialchars($user['contact_number'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        <?php endif; ?>
                        <?php if ($uType === 'student'): ?>
                            <?php $academicSummary = formatAcademicClassification($user['college_department'] ?? null, $user['academic_program'] ?? null, $user['year_level'] ?? null); ?>
                            <?php if ($academicSummary !== ''): ?>
                                <span class="fib-item-meta-row" id="profileAcademicSummary">
                                    <span style="color:var(--fib-primary);"><?= renderIcon('tag', '', 14) ?></span>
                                    <?= htmlspecialchars($academicSummary, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            <?php endif; ?>
                        <?php elseif (!empty($user['department_office']) || !empty($user['position'])): ?>
                            <span class="fib-item-meta-row" id="profileStaffSummary">
                                <span style="color:var(--fib-primary);"><?= renderIcon('tag', '', 14) ?></span>
                                <?= htmlspecialchars(
                                    implode(' · ', array_filter([
                                        trim((string)($user['department_office'] ?? '')),
                                        trim((string)($user['position'] ?? '')),
                                    ])),
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div style="display:flex; flex-direction:column; align-items:flex-end; gap:8px;">
                <span class="fib-badge fib-badge-upper <?= $user['role'] === 'admin' ? 'fib-badge-success' : 'fib-badge-primary' ?>">
                    <?= renderIcon($user['role'] === 'admin' ? 'lock' : 'user', '', 13) ?>
                    <?= $user['role'] === 'admin' ? 'Administrator' : ($uType === 'staff' ? 'Campus Staff' : 'Enrolled Student') ?>
                </span>
                <?php if (!empty($user['id_image'])): ?>
                    <?php $docFilename = basename($user['id_image']); ?>
                    <a href="<?= BASE_URL ?>serve_file.php?type=id_document&file=<?= urlencode($docFilename) ?>" target="_blank" class="fib-btn fib-btn-outline fib-btn-xs">
                        <?= renderIcon('eye', '', 13) ?> View Protected ID Document
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- PROFILE PICTURE UPLOAD CONTROLS (SEPARATE FROM ID VERIFICATION) -->
        <div style="padding-top:16px;">
            <?php if ($avatarError): ?>
                <div class="fib-alert fib-alert-danger" role="alert">
                    <div class="fib-alert-body">
                        <?= renderIcon('alert', '', 15) ?>
                        <div><?= htmlspecialchars($avatarError, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
            <?php endif; ?>
            <?php if ($avatarSuccess): ?>
                <div class="fib-alert fib-alert-success" role="status">
                    <div class="fib-alert-body">
                        <?= renderIcon('check', '', 15) ?>
                        <div><?= htmlspecialchars($avatarSuccess, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
            <?php endif; ?>

            <div style="display:flex; flex-wrap:wrap; align-items:flex-end; justify-content:space-between; gap:12px;">
                <form method="POST" action="profile.php" enctype="multipart/form-data" id="avatarUploadForm" style="display:flex; flex-wrap:wrap; align-items:flex-end; gap:10px; flex:1; min-width:min(100%, 240px);">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="upload_avatar">

                    <div style="flex:1; min-width:min(100%, 220px);">
                        <label for="avatarInput" class="fib-label">
                            Profile Picture (JPG, PNG, WEBP &middot; Max 2 MB)
                        </label>
                        <input
                            type="file"
                            id="avatarInput"
                            name="avatar"
                            accept="image/jpeg,image/png,image/webp"
                            required
                            class="fib-file-input"
                        >
                    </div>

                    <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                        <?= $currentAvatar ? 'Replace Photo' : 'Upload Photo' ?>
                    </button>

                    <span id="avatarClientError" style="display:none; font-size:12px; color:var(--fib-danger-text); font-weight:700;"></span>
                </form>

                <?php if ($currentAvatar): ?>
                    <form method="POST" action="profile.php" onsubmit="return confirm('Remove your current profile picture?');">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="remove_avatar">
                        <button type="submit" class="fib-btn fib-btn-danger-outline fib-btn-sm">
                            Remove Photo
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- VERIFICATION STATUS CARDS (EMAIL VS INSTITUTIONAL ID) -->
    <div class="fib-grid-2" style="margin-bottom:20px;">
        <!-- PERSONAL EMAIL VERIFICATION -->
        <div class="fib-card fib-card-pad" style="border-left:4px solid <?= $emailVStatus === 'verified' ? 'var(--fib-success-text)' : 'var(--fib-danger-text)' ?>;">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; margin-bottom:8px;">
                <h3 class="fib-card-title" style="font-size:15px;">1. Personal Email Verification</h3>
                <span class="fib-badge <?= $emailVStatus === 'verified' ? 'fib-badge-success' : 'fib-badge-danger' ?>">
                    <?= $emailVStatus === 'verified' ? 'Verified' : 'Unverified' ?>
                </span>
            </div>

            <?php if ($emailError): ?>
                <div class="fib-alert fib-alert-danger" style="padding:8px 10px; margin-bottom:10px;"><?= htmlspecialchars($emailError, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <?php if ($emailSuccess): ?>
                <div class="fib-alert fib-alert-success" style="padding:8px 10px; margin-bottom:10px;"><?= htmlspecialchars($emailSuccess, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <?php if ($emailVStatus === 'verified'): ?>
                <p style="margin:0; color:var(--fib-success-text); font-size:13px;">
                    <?= renderIcon('check', '', 14) ?> Verified personal email (<?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?>).
                    <?php if (!empty($user['email_verified_at'])): ?>
                        <span class="fib-help">Confirmed on <?= date('M d, Y h:i A', strtotime($user['email_verified_at'])) ?></span>
                    <?php endif; ?>
                </p>
            <?php else: ?>
                <p style="margin:0 0 12px; color:var(--fib-muted); font-size:13px;">
                    Personal email confirmation is separate from campus ID approval and required to post reports or submit claims.
                </p>
                <form method="POST" action="profile.php">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="send_email_verification">
                    <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                        Verify Personal Email <?= renderIcon('arrow-right', '', 13) ?>
                    </button>
                </form>
            <?php endif; ?>
        </div>

        <!-- INSTITUTIONAL IDENTITY VERIFICATION -->
        <div class="fib-card fib-card-pad" style="border-left:4px solid <?= $vStatus === 'verified' ? 'var(--fib-success-text)' : ($vStatus === 'rejected' ? 'var(--fib-danger-text)' : '#b45309') ?>;">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; margin-bottom:8px;">
                <h3 class="fib-card-title" style="font-size:15px;">2. Institutional ID Verification</h3>
                <span class="fib-badge <?= $vStatus === 'verified' ? 'fib-badge-success' : ($vStatus === 'rejected' ? 'fib-badge-danger' : 'fib-badge-warning') ?>">
                    <?= htmlspecialchars($badge['label'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>

            <?php if ($vStatus === 'verified'): ?>
                <p style="margin:0; color:var(--fib-success-text); font-size:13px;">
                    <?= renderIcon('check', '', 14) ?> Institutional ID approved by campus administration. Legal name and institutional ID are locked for accountability.
                </p>
            <?php elseif ($vStatus === 'pending'): ?>
                <p style="margin:0; color:var(--fib-warning-text); font-size:13px; display:flex; align-items:flex-start; gap:7px;">
                    <?= renderIcon('clock', '', 15) ?>
                    <span>Your submitted institutional ID document is awaiting administrator verification of your name and ID number.</span>
                </p>
            <?php elseif ($vStatus === 'requires_resubmission'): ?>
                <p style="margin:0 0 6px; color:var(--fib-warning-text); font-size:13px;">
                    <strong>Resubmission Required:</strong> Upload a clearer ID document in the profile details panel below.
                </p>
                <?php if (!empty($user['verification_notes'])): ?>
                    <div class="fib-subpanel" style="font-size:12px;">
                        <strong>Admin Feedback:</strong> <?= htmlspecialchars($user['verification_notes'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            <?php elseif ($vStatus === 'rejected'): ?>
                <p style="margin:0 0 6px; color:var(--fib-danger-text); font-size:13px;">
                    <strong>Verification Rejected:</strong> Submitted identification was not accepted.
                </p>
                <?php if (!empty($user['verification_notes'])): ?>
                    <div class="fib-subpanel" style="font-size:12px;">
                        <strong>Reason:</strong> <?= htmlspecialchars($user['verification_notes'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- 2-COLUMN FORMS -->
    <div class="fib-forms-2col">

        <!-- EDIT PROFILE DETAILS -->
        <div class="fib-card fib-card-pad">
            <div style="display:flex; align-items:center; gap:10px; margin-bottom:16px; padding-bottom:12px; border-bottom:1px solid var(--fib-border);">
                <div style="width:36px; height:36px; border-radius:var(--fib-radius-md); background:var(--fib-primary-soft); color:var(--fib-primary); display:grid; place-items:center;">
                    <?= renderIcon('edit', '', 17) ?>
                </div>
                <div>
                    <h3 class="fib-card-title">Institutional Profile Details</h3>
                    <p class="fib-card-subtitle">
                        <?= $isIdentityLocked ? 'Verified legal name &amp; ID are protected by admin lock.' : 'Keep your campus records accurate.' ?>
                    </p>
                </div>
            </div>

            <?php if ($profileError): ?>
                <div class="fib-alert fib-alert-danger" role="alert">
                    <div class="fib-alert-body">
                        <?= renderIcon('alert', '', 15) ?>
                        <div><?= htmlspecialchars($profileError, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($profileSuccess): ?>
                <div class="fib-alert fib-alert-success" role="status">
                    <div class="fib-alert-body">
                        <?= renderIcon('check', '', 15) ?>
                        <div><?= htmlspecialchars($profileSuccess, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
            <?php endif; ?>

            <form method="POST" action="profile.php" enctype="multipart/form-data" class="fib-form-stack">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_profile">

                <div>
                    <label for="name" class="fib-label">
                        Complete Legal Name <span class="fib-req">*</span>
                        <?php if ($isIdentityLocked): ?>
                            <span class="fib-badge fib-badge-success" style="margin-left:6px;">Locked after verification</span>
                        <?php endif; ?>
                    </label>
                    <input
                        type="text"
                        id="name"
                        name="name"
                        class="fib-input"
                        value="<?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?>"
                        <?= $isIdentityLocked ? 'readonly' : 'required' ?>
                    >
                </div>

                <div class="fib-grid-2">
                    <div>
                        <label for="student_id" class="fib-label">
                            <?= $uType === 'staff' ? 'Employee / Staff ID' : 'Student ID' ?> <?= isAdmin() ? '' : '<span class="fib-req">*</span>' ?>
                            <?php if ($isIdentityLocked): ?>
                                <span style="font-size:11px; color:var(--fib-success-text); font-weight:700;">(Locked)</span>
                            <?php endif; ?>
                        </label>
                        <input
                            type="text"
                            id="student_id"
                            name="student_id"
                            class="fib-input"
                            value="<?= htmlspecialchars($user['student_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                            <?= $isIdentityLocked ? 'readonly' : (isAdmin() ? '' : 'required') ?>
                        >
                    </div>

                    <div>
                        <label for="contact_number" class="fib-label">Contact Number</label>
                        <input
                            type="tel"
                            id="contact_number"
                            name="contact_number"
                            class="fib-input"
                            placeholder="09123456789"
                            value="<?= htmlspecialchars($user['contact_number'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                        >
                    </div>
                </div>

                <div>
                    <label for="fixed_email" class="fib-label">Email Address (Fixed)</label>
                    <input
                        type="email"
                        id="fixed_email"
                        class="fib-input"
                        value="<?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?>"
                        disabled
                    >
                </div>

                <?php if ($uType === 'student'): ?>
                    <?php
                    $savedCollege = trim((string)($user['college_department'] ?? ''));
                    $savedProgram = trim((string)($user['academic_program'] ?? ''));
                    $displayCollege = $savedCollege;
                    $displayProgram = $savedProgram;
                    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_profile' && $profileError !== '') {
                        if (isValidCollegeDepartment($collegeDept) || ($collegeDept !== '' && $collegeDept === $savedCollege)) {
                            $displayCollege = $collegeDept;
                            if (isValidAcademicProgramForCollege($displayCollege, $academicProg) || ($displayCollege === $savedCollege && $academicProg === $savedProgram)) {
                                $displayProgram = $academicProg;
                            } else {
                                $displayProgram = '';
                            }
                        }
                    }
                    $hasEnabledProfileProgram = $displayCollege !== '' && (isValidCollegeDepartment($displayCollege) || $displayCollege === $savedCollege);
                    $hasLegacyProfileAcademic = ($displayCollege !== '' && !isValidCollegeDepartment($displayCollege))
                        || ($displayProgram !== '' && isValidCollegeDepartment($displayCollege) && !isValidAcademicProgramForCollege($displayCollege, $displayProgram));
                    ?>
                    <div class="fib-subpanel">
                        <div class="fib-subpanel-title">Student Academic Classification</div>
                        <div class="fib-grid-2" style="margin-bottom:10px;">
                            <div>
                                <label for="college_department" class="fib-label">
                                    College / Department <span class="fib-req">*</span>
                                </label>
                                <select id="college_department" name="college_department" class="fib-select" required>
                                    <?= renderCollegeDepartmentOptions($displayCollege, true) ?>
                                </select>
                            </div>
                            <div>
                                <label for="academic_program" class="fib-label">
                                    Academic Program <span class="fib-req">*</span>
                                </label>
                                <select
                                    id="academic_program"
                                    name="academic_program"
                                    class="fib-select"
                                    <?= $hasEnabledProfileProgram ? 'required' : 'disabled' ?>
                                >
                                    <?= renderAcademicProgramOptions($displayCollege, $displayProgram, true) ?>
                                </select>
                            </div>
                        </div>
                        <?php if ($hasLegacyProfileAcademic): ?>
                            <span class="fib-help" style="margin:-2px 0 10px;">
                                Existing saved classification preserved. Select an updated College / Department above to standardize it.
                            </span>
                        <?php endif; ?>
                        <div class="fib-grid-2">
                            <div>
                                <label for="year_level" class="fib-label">Year Level</label>
                                <select id="year_level" name="year_level" class="fib-select">
                                    <option value="">Select Year</option>
                                    <?php foreach (['1st Year', '2nd Year', '3rd Year', '4th Year'] as $yl): ?>
                                        <option value="<?= $yl ?>" <?= ($user['year_level'] ?? '') === $yl ? 'selected' : '' ?>><?= $yl ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label for="section" class="fib-label">Section</label>
                                <input type="text" id="section" name="section" class="fib-input" value="<?= htmlspecialchars($user['section'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="fib-subpanel">
                        <div class="fib-subpanel-title">Staff Employment Classification</div>
                        <div class="fib-grid-2">
                            <div>
                                <label for="department_office" class="fib-label">Department / Office</label>
                                <input type="text" id="department_office" name="department_office" class="fib-input" value="<?= htmlspecialchars($user['department_office'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div>
                                <label for="position" class="fib-label">Position / Title</label>
                                <input type="text" id="position" name="position" class="fib-input" value="<?= htmlspecialchars($user['position'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (!isAdmin()): ?>
                    <div style="border-top:1px dashed var(--fib-border-strong); padding-top:12px;">
                        <label for="new_id_image" class="fib-label">
                            <?= in_array($vStatus, ['rejected', 'requires_resubmission'], true) ? 'Upload Replacement Institutional ID Document *' : 'Update Uploaded Institutional ID Document (Optional)' ?>
                        </label>
                        <input
                            type="file"
                            id="new_id_image"
                            name="new_id_image"
                            accept="image/jpeg,image/png,image/webp,application/pdf"
                            class="fib-file-input"
                        >
                        <span class="fib-help">Stored securely outside public URLs. Uploading a replacement ID places your identity back into Pending Review.</span>
                    </div>
                <?php endif; ?>

                <button type="submit" class="fib-btn fib-btn-primary fib-btn-block">
                    Save Profile Details
                </button>
            </form>
        </div>

        <!-- CHANGE PASSWORD -->
        <div class="fib-card fib-card-pad" style="align-self:start;">
            <div style="display:flex; align-items:center; gap:10px; margin-bottom:16px; padding-bottom:12px; border-bottom:1px solid var(--fib-border);">
                <div style="width:36px; height:36px; border-radius:var(--fib-radius-md); background:var(--fib-primary-soft); color:var(--fib-primary); display:grid; place-items:center;">
                    <?= renderIcon('lock', '', 17) ?>
                </div>
                <div>
                    <h3 class="fib-card-title">Change Password</h3>
                    <p class="fib-card-subtitle">Maintain strong credential security.</p>
                </div>
            </div>

            <?php if ($passwordError): ?>
                <div class="fib-alert fib-alert-danger" role="alert">
                    <div class="fib-alert-body">
                        <?= renderIcon('alert', '', 15) ?>
                        <div><?= htmlspecialchars($passwordError, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($passwordSuccess): ?>
                <div class="fib-alert fib-alert-success" role="status">
                    <div class="fib-alert-body">
                        <?= renderIcon('check', '', 15) ?>
                        <div><?= htmlspecialchars($passwordSuccess, ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                </div>
            <?php endif; ?>

            <form method="POST" action="profile.php" class="fib-form-stack">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="change_password">

                <div>
                    <label for="current_password" class="fib-label">
                        Current Password <span class="fib-req">*</span>
                    </label>
                    <div class="fib-password-wrap">
                        <input type="password" id="current_password" name="current_password" class="fib-input" required>
                        <button type="button" class="fib-password-toggle" data-toggle-password="current_password" aria-label="Show password" aria-pressed="false">
                            <span class="icon-eye-show" style="display:inline-flex;"><?= renderIcon('eye', '', 15) ?></span>
                            <span class="icon-eye-hide" style="display:none;"><?= renderIcon('eye-off', '', 15) ?></span>
                        </button>
                    </div>
                </div>

                <div>
                    <label for="new_password" class="fib-label">
                        New Password <span class="fib-req">*</span>
                    </label>
                    <div class="fib-password-wrap">
                        <input type="password" id="new_password" name="new_password" class="fib-input" required placeholder="At least 8 chars (letters &amp; numbers)">
                        <button type="button" class="fib-password-toggle" data-toggle-password="new_password" aria-label="Show password" aria-pressed="false">
                            <span class="icon-eye-show" style="display:inline-flex;"><?= renderIcon('eye', '', 15) ?></span>
                            <span class="icon-eye-hide" style="display:none;"><?= renderIcon('eye-off', '', 15) ?></span>
                        </button>
                    </div>
                </div>

                <div>
                    <label for="confirm_password" class="fib-label">
                        Confirm New Password <span class="fib-req">*</span>
                    </label>
                    <div class="fib-password-wrap">
                        <input type="password" id="confirm_password" name="confirm_password" class="fib-input" required placeholder="Re-enter new password">
                        <button type="button" class="fib-password-toggle" data-toggle-password="confirm_password" aria-label="Show password" aria-pressed="false">
                            <span class="icon-eye-show" style="display:inline-flex;"><?= renderIcon('eye', '', 15) ?></span>
                            <span class="icon-eye-hide" style="display:none;"><?= renderIcon('eye-off', '', 15) ?></span>
                        </button>
                    </div>
                </div>

                <button type="submit" class="fib-btn fib-btn-secondary fib-btn-block">
                    Update Password
                </button>
            </form>

            <?php
            $curLegal = function_exists('getCurrentLegalVersions') ? getCurrentLegalVersions($pdo) : ['terms_version' => '2026.1', 'privacy_version' => '2026.1'];
            $uTermsVer = trim((string)($user['terms_accepted_version'] ?? ''));
            $uPrivacyVer = trim((string)($user['privacy_acknowledged_version'] ?? ''));
            ?>
            <div class="fib-subpanel" style="margin-top:18px; padding:12px 14px; font-size:12.5px;">
                <strong style="display:block; color:var(--fib-ink); margin-bottom:6px;">Terms &amp; Privacy Acknowledgments</strong>
                <div style="display:flex; flex-direction:column; gap:4px; color:var(--fib-text);">
                    <span>
                        <strong>Terms of Use:</strong>
                        <?= $uTermsVer !== '' ? 'Accepted v' . htmlspecialchars($uTermsVer, ENT_QUOTES, 'UTF-8') . (!empty($user['terms_accepted_at']) ? ' on ' . date('M d, Y g:i A', strtotime($user['terms_accepted_at'])) : '') : 'Not yet recorded (pre-policy account)' ?>
                    </span>
                    <span>
                        <strong>Privacy Notice:</strong>
                        <?= $uPrivacyVer !== '' ? 'Acknowledged v' . htmlspecialchars($uPrivacyVer, ENT_QUOTES, 'UTF-8') . (!empty($user['privacy_acknowledged_at']) ? ' on ' . date('M d, Y g:i A', strtotime($user['privacy_acknowledged_at'])) : '') : 'Not yet recorded (pre-policy account)' ?>
                    </span>
                </div>
                <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:8px;">
                    <a href="<?= BASE_URL ?>terms.php" style="font-weight:700; text-decoration:underline;">View Terms of Use</a>
                    <a href="<?= BASE_URL ?>privacy.php" style="font-weight:700; text-decoration:underline;">View Privacy Notice</a>
                    <?php if ($uTermsVer !== $curLegal['terms_version'] || $uPrivacyVer !== $curLegal['privacy_version']): ?>
                        <a href="<?= BASE_URL ?>legal_update.php" style="font-weight:700; color:var(--fib-primary); text-decoration:underline;">Acknowledge Current v<?= htmlspecialchars($curLegal['terms_version'], ENT_QUOTES, 'UTF-8') ?> &rarr;</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

    </div>
</div>

<?= $uType === 'student' ? renderAcademicDependentScript('college_department', 'academic_program', false) . "\n" : '' ?><script>
document.addEventListener('DOMContentLoaded', function () {
    const avatarInput = document.getElementById('avatarInput');
    const avatarFrame = document.getElementById('profileAvatarFrame');
    const clientErr = document.getElementById('avatarClientError');
    const maxBytes = 2 * 1024 * 1024;
    const allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];

    if (avatarInput && avatarFrame) {
        avatarInput.addEventListener('change', function () {
            if (clientErr) {
                clientErr.style.display = 'none';
                clientErr.textContent = '';
            }
            const file = avatarInput.files && avatarInput.files[0];
            if (!file) return;

            if (!allowedMimes.includes(file.type)) {
                if (clientErr) {
                    clientErr.textContent = 'Invalid format: only JPG, PNG, or WEBP allowed.';
                    clientErr.style.display = 'inline';
                }
                avatarInput.value = '';
                return;
            }
            if (file.size > maxBytes) {
                if (clientErr) {
                    clientErr.textContent = 'File exceeds 2MB limit.';
                    clientErr.style.display = 'inline';
                }
                avatarInput.value = '';
                return;
            }

            const reader = new FileReader();
            reader.onload = function (ev) {
                let img = document.getElementById('profileAvatarImg');
                const initialsSpan = document.getElementById('profileAvatarInitials');
                if (initialsSpan) {
                    initialsSpan.style.display = 'none';
                }
                if (!img) {
                    img = document.createElement('img');
                    img.id = 'profileAvatarImg';
                    img.alt = 'Preview Profile Picture';
                    avatarFrame.appendChild(img);
                }
                img.src = ev.target.result;
            };
            reader.readAsDataURL(file);
        });
    }
});
</script>

<?php require 'includes/footer.php'; ?>
