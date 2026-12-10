<?php
require_once 'config/config.php';
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/notifications.php';
require_once 'includes/mailer.php';
require_once 'includes/legal.php';
require_once 'includes/academic_catalog.php';

$legalVersions = getCurrentLegalVersions($pdo);

if (isLoggedIn() && syncActiveUserSession($pdo, false)) {
    header('Location: ' . BASE_URL . defaultHomeForRole($_SESSION['role'] ?? 'user'));
    exit;
}

$error = '';
$success = '';
$emailDeliveryNote = '';

$userType = 'student';
$name = '';
$idNumber = '';
$email = '';
$contactNumber = '';
$collegeDepartment = '';
$academicProgram = '';
$yearLevel = '';
$section = '';
$departmentOffice = '';
$position = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token expired or invalid. Please submit the form again.';
    } else {
        $userType = in_array($_POST['user_type'] ?? '', ['student', 'staff'], true) ? $_POST['user_type'] : 'student';
        $name = trim($_POST['name'] ?? '');
        $idNumber = trim($_POST['id_number'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $contactNumber = trim($_POST['contact_number'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if ($userType === 'student') {
            $collegeDepartment = trim($_POST['college_department'] ?? '');
            $academicProgram = trim($_POST['academic_program'] ?? '');
            $yearLevel = trim($_POST['year_level'] ?? '');
            $section = trim($_POST['section'] ?? '');
        } else {
            $departmentOffice = trim($_POST['department_office'] ?? '');
            $position = trim($_POST['position'] ?? '');
        }

        $normalizedId = normalizeInstitutionalId($idNumber);
        $agreeLegal = (($_POST['agree_legal'] ?? '') === '1');

        if ($name === '' || strlen($name) < 2 || strlen($name) > 100) {
            $error = 'Please enter your complete legal name as printed on your ID (2 to 100 characters).';
        } elseif ($idNumber === '' || strlen($normalizedId) < 4 || strlen($normalizedId) > 50) {
            $error = ($userType === 'student' ? 'Please enter a valid Student ID number' : 'Please enter a valid Employee / Staff ID number') . ' (at least 4 alphanumeric characters).';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            $error = 'Please enter a valid personal email address.';
        } elseif ($contactNumber === '' || strlen($contactNumber) < 7 || strlen($contactNumber) > 20) {
            $error = 'Please provide a valid contact number (e.g. 09123456789).';
        } elseif ($userType === 'student' && ($collegeDepartment === '' || !isValidCollegeDepartment($collegeDepartment))) {
            $error = 'Please select a valid College / Department.';
        } elseif ($userType === 'student' && ($academicProgram === '' || !isValidAcademicProgramForCollege($collegeDepartment, $academicProgram))) {
            $error = 'Please select a valid Academic Program for your chosen College / Department.';
        } elseif ($userType === 'student' && $yearLevel === '') {
            $error = 'Please select your year level.';
        } elseif ($userType === 'staff' && ($departmentOffice === '' || $position === '')) {
            $error = 'Please provide your department/office and position.';
        } elseif (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            $error = 'Password must be at least 8 characters long and include both letters and numbers.';
        } elseif ($password !== $confirmPassword) {
            $error = 'Passwords do not match. Please re-enter them carefully.';
        } elseif (!$agreeLegal) {
            $error = 'You must read and agree to the Terms of Use and acknowledge the Privacy Notice before registering.';
        } else {
            // Check for duplicate email
            $checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
            $checkStmt->execute([$email]);
            if ($checkStmt->fetch()) {
                $error = 'This email address is already registered. Please log in or use another email.';
            }

            // Phase 3: Strict One-Account-Per-Institutional-ID check (across active, deactivated, and suspended accounts)
            if ($error === '') {
                $checkId = $pdo->prepare('SELECT id FROM users WHERE normalized_student_id = ? OR student_id = ? LIMIT 1');
                $checkId->execute([$normalizedId, $idNumber]);
                if ($checkId->fetch()) {
                    $error = 'An account is already associated with this institutional ID number. Only one account per CTU ID is allowed.';
                }
            }

            // Validate uploaded identification document
            $idImagePath = null;
            if ($error === '') {
                if (!isset($_FILES['id_image']) || $_FILES['id_image']['error'] === UPLOAD_ERR_NO_FILE) {
                    $error = 'Please upload a photo or scan of your institutional ID for identity verification.';
                } else {
                    $val = validateSecureUpload($_FILES['id_image'], 5 * 1024 * 1024, true);
                    if (!$val['ok']) {
                        $error = $val['error'];
                    } else {
                        $uploadDir = __DIR__ . '/uploads/private/id_documents/';
                        if (!is_dir($uploadDir)) {
                            mkdir($uploadDir, 0755, true);
                        }

                        $safeFilename = bin2hex(random_bytes(16)) . '.' . $val['ext'];
                        $targetPath = $uploadDir . $safeFilename;

                        if (move_uploaded_file($_FILES['id_image']['tmp_name'], $targetPath)) {
                            $idImagePath = 'uploads/private/id_documents/' . $safeFilename;
                        } else {
                            $error = 'Could not save the identification document securely. Please try again.';
                        }
                    }
                }
            }

            if ($error === '') {
                try {
                    $pdo->beginTransaction();

                    // Re-check uniqueness inside transaction to guard against concurrent duplicate IDs
                    $lockDup = $pdo->prepare('SELECT id FROM users WHERE normalized_student_id = ? OR student_id = ? LIMIT 1 FOR UPDATE');
                    $lockDup->execute([$normalizedId, $idNumber]);
                    if ($lockDup->fetch()) {
                        $pdo->rollBack();
                        if ($idImagePath && is_file(__DIR__ . '/' . $idImagePath)) {
                            @unlink(__DIR__ . '/' . $idImagePath);
                        }
                        $error = 'An account is already associated with this institutional ID number.';
                    } else {
                        $rawEmailToken = bin2hex(random_bytes(32));
                        $emailTokenHash = hash('sha256', $rawEmailToken);

                        $stmt = $pdo->prepare(
                            'INSERT INTO users (
                                name, student_id, normalized_student_id, email, contact_number,
                                college_department, academic_program, year_level, section,
                                department_office, position, id_image,
                                password, role, user_type, verification_status,
                                email_verification_status, email_verification_token, account_status,
                                terms_accepted_version, terms_accepted_at,
                                privacy_acknowledged_version, privacy_acknowledged_at,
                                created_at
                            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "user", ?, "pending", "unverified", ?, "active", ?, NOW(), ?, NOW(), NOW())'
                        );

                        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                        $stmt->execute([
                            $name,
                            $idNumber,
                            $normalizedId,
                            $email,
                            $contactNumber,
                            $userType === 'student' ? ($collegeDepartment ?: null) : null,
                            $userType === 'student' ? ($academicProgram ?: null) : null,
                            $userType === 'student' ? ($yearLevel ?: null) : null,
                            $userType === 'student' ? ($section ?: null) : null,
                            $userType === 'staff' ? ($departmentOffice ?: null) : null,
                            $userType === 'staff' ? ($position ?: null) : null,
                            $idImagePath,
                            $hashedPassword,
                            $userType,
                            $emailTokenHash,
                            $legalVersions['terms_version'],
                            $legalVersions['privacy_version'],
                        ]);

                        $newUserId = (int) $pdo->lastInsertId();

                        createNotification(
                            $pdo,
                            $newUserId,
                            'Welcome to FindItBack! Please verify your personal email address in My Profile while your institutional ID is pending administrator review.',
                            null,
                            'profile.php',
                            'Email Verification Required',
                            true
                        );

                        logAudit(
                            $pdo,
                            $newUserId,
                            'user_register',
                            'user',
                            $newUserId,
                            ucfirst($userType) . " registered: $email ($name) [Normalized ID: {$normalizedId}; Terms v{$legalVersions['terms_version']}; Privacy v{$legalVersions['privacy_version']}] - Pending Verification"
                        );

                        $pdo->commit();

                        $verifyAbsUrl = buildAppAbsoluteUrl('verify_email.php?token=' . urlencode($rawEmailToken));
                        if (isSmtpConfigured() && $verifyAbsUrl !== '') {
                            $mailRes = sendUserEventEmail($pdo, $newUserId, [
                                'event_key'   => 'account_registered_verify_email',
                                'entity_type' => 'user',
                                'entity_id'   => $newUserId,
                                'subject'     => 'Verify Your FindItBack Personal Email Address',
                                'badge'       => 'Account Created',
                                'headline'    => 'Welcome to FindItBack — Verify Your Email',
                                'intro'       => 'Your CTU Daanbantayan FindItBack account was created and your institutional ID is pending administrator review. Verify your personal email using the link below.',
                                'cta_label'   => 'Verify Personal Email',
                                'cta_path'    => 'verify_email.php?token=' . urlencode($rawEmailToken),
                                'dedup_key'   => "register_verify_{$newUserId}",
                            ]);
                            $emailDeliveryNote = !empty($mailRes['ok'])
                                ? 'A verification link has been sent to your personal email inbox.'
                                : 'Your account was registered, but email delivery failed right now. Please try re-sending verification from My Profile.';
                        } else {
                            recordEmailLog($pdo, [
                                'recipient_user_id' => $newUserId,
                                'recipient_email'   => $email,
                                'recipient_role'    => 'user',
                                'event_key'         => 'account_registered_verify_email',
                                'entity_type'       => 'user',
                                'entity_id'         => $newUserId,
                                'subject'           => 'Verify Your FindItBack Personal Email Address',
                                'status'            => 'skipped',
                                'error_summary'     => 'SMTP disabled or unconfigured during registration.',
                                'dedup_key'         => "register_verify_{$newUserId}",
                            ]);
                            $emailDeliveryNote = 'Automated email delivery (SMTP) is not currently configured on this server. Your institutional ID will still be reviewed by the campus administrator, and you can request email verification from My Profile once SMTP is enabled or coordinate with the administrator.';
                        }
                        $success = 'Account created successfully! Your institutional ID submission is now pending administrator verification.';
                        $name = '';
                        $idNumber = '';
                        $email = '';
                        $contactNumber = '';
                        $collegeDepartment = '';
                        $academicProgram = '';
                        $yearLevel = '';
                        $section = '';
                        $departmentOffice = '';
                        $position = '';
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if ($idImagePath && is_file(__DIR__ . '/' . $idImagePath)) {
                        @unlink(__DIR__ . '/' . $idImagePath);
                    }
                    error_log('Registration failed: ' . $e->getMessage());
                    $error = 'Registration could not be completed. That email or institutional ID may already be in use.';
                }
            }
        }
    }
}

$pageTitle = 'Create Account - FindItBack';
$footerMode = 'none';
require 'includes/header.php';
?>

<div class="fib-auth-wrap fib-auth-wrap-wide auth-container">
    <section class="fib-auth-card fib-auth-card-clean form-card">
        <div class="fib-auth-brand">
            <span class="fib-auth-mark" aria-hidden="true"><span></span><span></span><span></span><span></span></span>
            <span class="fib-auth-wordmark">FindItBack<span class="brand-period">.</span></span>
        </div>

        <div class="fib-auth-header">
            <h1 class="fib-auth-title">Create your account</h1>
            <p class="fib-auth-subtitle">Create your student or staff account.</p>
        </div>

        <?php if ($error): ?>
            <div class="fib-alert fib-alert-danger error" role="alert">
                <div class="fib-alert-body">
                    <?= renderIcon('alert', '', 16) ?>
                    <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="fib-alert fib-alert-success success" role="status">
                <div class="fib-alert-body">
                    <?= renderIcon('check', '', 18) ?>
                    <div>
                        <strong style="display:block; margin-bottom:4px;"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></strong>
                        <p style="margin:0 0 6px; font-size:12.5px;"><?= htmlspecialchars($emailDeliveryNote, ENT_QUOTES, 'UTF-8') ?></p>
                        <p style="margin:0 0 12px; font-size:12.5px;">Your institutional ID document is stored outside public URLs for administrator review.</p>
                        <a href="login.php" class="fib-btn fib-btn-success fib-btn-sm">Proceed to Sign In <?= renderIcon('arrow-right', '', 13) ?></a>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!$success): ?>
            <form method="POST" action="register.php" enctype="multipart/form-data" class="fib-form-stack">
                <?= csrfField() ?>

                <div>
                    <label class="fib-label">Account Classification <span class="fib-req">*</span></label>
                    <div class="fib-choice-grid">
                        <label id="card_student" class="fib-choice-card <?= $userType === 'student' ? 'active' : '' ?>">
                            <input type="radio" name="user_type" value="student" <?= $userType === 'student' ? 'checked' : '' ?> onchange="toggleAccountType(this.value)">
                            <div>
                                <span class="fib-choice-title">Student</span>
                                <span class="fib-choice-desc">Enrolled Student</span>
                            </div>
                        </label>

                        <label id="card_staff" class="fib-choice-card <?= $userType === 'staff' ? 'active' : '' ?>">
                            <input type="radio" name="user_type" value="staff" <?= $userType === 'staff' ? 'checked' : '' ?> onchange="toggleAccountType(this.value)">
                            <div>
                                <span class="fib-choice-title">Staff / Faculty</span>
                                <span class="fib-choice-desc">Employee or Faculty</span>
                            </div>
                        </label>
                    </div>
                </div>

                <div>
                    <label for="name" class="fib-label">
                        Complete Legal Name (must match institutional ID) <span class="fib-req">*</span>
                    </label>
                    <input
                        type="text"
                        id="name"
                        name="name"
                        maxlength="100"
                        class="fib-input"
                        placeholder="e.g. Juan Dela Cruz"
                        value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>"
                        required
                        autofocus
                    >
                </div>

                <div class="fib-grid-2">
                    <div>
                        <label for="id_number" id="label_id_number" class="fib-label">
                            <?= $userType === 'student' ? 'Student ID Number' : 'Employee / Staff ID Number' ?> <span class="fib-req">*</span>
                        </label>
                        <input
                            type="text"
                            id="id_number"
                            name="id_number"
                            maxlength="50"
                            class="fib-input"
                            placeholder="e.g. 8240779 or EMP-2024"
                            value="<?= htmlspecialchars($idNumber, ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <div>
                        <label for="contact_number" class="fib-label">
                            Contact / Mobile Number <span class="fib-req">*</span>
                        </label>
                        <input
                            type="tel"
                            id="contact_number"
                            name="contact_number"
                            maxlength="20"
                            class="fib-input"
                            placeholder="e.g. 09123456789"
                            value="<?= htmlspecialchars($contactNumber, ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>
                </div>

                <div>
                    <label for="email" class="fib-label">
                        Personal Email Address <span class="fib-req">*</span>
                    </label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        maxlength="150"
                        class="fib-input"
                        placeholder="e.g. juandelacruz@gmail.com"
                        value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                        required
                    >
                    <span class="fib-help">Use an active email address for account verification and claim notifications.</span>
                </div>

                <!-- STUDENT SPECIFIC FIELDS -->
                <div id="student_fields" class="fib-subpanel" style="display: <?= $userType === 'student' ? 'block' : 'none' ?>;">
                    <div class="fib-subpanel-title">Academic Details</div>
                    <div class="fib-grid-2" style="margin-bottom:10px;">
                        <div>
                            <label for="college_department" class="fib-label">
                                College / Department <span class="fib-req">*</span>
                            </label>
                            <select
                                id="college_department"
                                name="college_department"
                                class="fib-select"
                                <?= $userType === 'student' ? 'required' : '' ?>
                            >
                                <?= renderCollegeDepartmentOptions($collegeDepartment, false) ?>
                            </select>
                        </div>
                        <div>
                            <?php $hasValidRegCollege = isValidCollegeDepartment($collegeDepartment); ?>
                            <label for="academic_program" class="fib-label">
                                Academic Program <span class="fib-req">*</span>
                            </label>
                            <select
                                id="academic_program"
                                name="academic_program"
                                class="fib-select"
                                <?= $hasValidRegCollege ? ($userType === 'student' ? 'required' : '') : 'disabled' ?>
                            >
                                <?= renderAcademicProgramOptions($collegeDepartment, $academicProgram, false) ?>
                            </select>
                        </div>
                    </div>
                    <div class="fib-grid-2">
                        <div>
                            <label for="year_level" class="fib-label">
                                Year Level <span class="fib-req">*</span>
                            </label>
                            <select id="year_level" name="year_level" class="fib-select">
                                <option value="">Select Year Level</option>
                                <option value="1st Year" <?= $yearLevel === '1st Year' ? 'selected' : '' ?>>1st Year</option>
                                <option value="2nd Year" <?= $yearLevel === '2nd Year' ? 'selected' : '' ?>>2nd Year</option>
                                <option value="3rd Year" <?= $yearLevel === '3rd Year' ? 'selected' : '' ?>>3rd Year</option>
                                <option value="4th Year" <?= $yearLevel === '4th Year' ? 'selected' : '' ?>>4th Year</option>
                            </select>
                        </div>
                        <div>
                            <label for="section" class="fib-label">Section</label>
                            <input
                                type="text"
                                id="section"
                                name="section"
                                class="fib-input"
                                placeholder="e.g. Day 1A, Eve 3B"
                                value="<?= htmlspecialchars($section, ENT_QUOTES, 'UTF-8') ?>"
                            >
                        </div>
                    </div>
                </div>

                <!-- STAFF SPECIFIC FIELDS -->
                <div id="staff_fields" class="fib-subpanel" style="display: <?= $userType === 'staff' ? 'block' : 'none' ?>;">
                    <div class="fib-subpanel-title">Employment Details</div>
                    <div class="fib-grid-2">
                        <div>
                            <label for="department_office" class="fib-label">
                                Department or Office <span class="fib-req">*</span>
                            </label>
                            <input
                                type="text"
                                id="department_office"
                                name="department_office"
                                class="fib-input"
                                placeholder="e.g. Registrar, SSG Adviser, IT Dept"
                                value="<?= htmlspecialchars($departmentOffice, ENT_QUOTES, 'UTF-8') ?>"
                            >
                        </div>
                        <div>
                            <label for="position" class="fib-label">
                                Position / Designation <span class="fib-req">*</span>
                            </label>
                            <input
                                type="text"
                                id="position"
                                name="position"
                                class="fib-input"
                                placeholder="e.g. Instructor I, Admin Aide"
                                value="<?= htmlspecialchars($position, ENT_QUOTES, 'UTF-8') ?>"
                            >
                        </div>
                    </div>
                </div>

                <!-- INSTITUTIONAL ID DOCUMENT UPLOAD -->
                <div>
                    <label for="id_image" id="label_id_image" class="fib-label">
                        <?= $userType === 'student' ? 'Upload School ID Image' : 'Upload Institutional Identification' ?> <span class="fib-req">*</span>
                    </label>
                    <input
                        type="file"
                        id="id_image"
                        name="id_image"
                        accept="image/jpeg,image/png,image/webp,application/pdf"
                        required
                        class="fib-file-input"
                    >
                    <span class="fib-help">Accepted formats: JPG, PNG, WEBP, or PDF (max 5 MB). Stored in protected administrator storage.</span>
                </div>

                <!-- PASSWORD -->
                <div class="fib-grid-2">
                    <div>
                        <label for="password" class="fib-label">Password <span class="fib-req">*</span></label>
                        <div class="fib-password-wrap">
                            <input
                                type="password"
                                id="password"
                                name="password"
                                class="fib-input"
                                required
                                placeholder="At least 8 characters"
                            >
                            <button type="button" class="fib-password-toggle" data-toggle-password="password" aria-label="Show password" aria-pressed="false">
                                <span class="icon-eye-show" style="display:inline-flex;"><?= renderIcon('eye', '', 15) ?></span>
                                <span class="icon-eye-hide" style="display:none;"><?= renderIcon('eye-off', '', 15) ?></span>
                            </button>
                        </div>
                    </div>

                    <div>
                        <label for="confirm_password" class="fib-label">Confirm Password <span class="fib-req">*</span></label>
                        <div class="fib-password-wrap">
                            <input
                                type="password"
                                id="confirm_password"
                                name="confirm_password"
                                class="fib-input"
                                required
                                placeholder="Re-enter password"
                            >
                            <button type="button" class="fib-password-toggle" data-toggle-password="confirm_password" aria-label="Show password" aria-pressed="false">
                                <span class="icon-eye-show" style="display:inline-flex;"><?= renderIcon('eye', '', 15) ?></span>
                                <span class="icon-eye-hide" style="display:none;"><?= renderIcon('eye-off', '', 15) ?></span>
                            </button>
                        </div>
                    </div>
                </div>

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
                    <span class="fib-help" style="margin-left:26px; display:block; margin-top:4px;">
                        Recorded versions: Terms v<?= htmlspecialchars($legalVersions['terms_version'], ENT_QUOTES, 'UTF-8') ?> &middot; Privacy v<?= htmlspecialchars($legalVersions['privacy_version'], ENT_QUOTES, 'UTF-8') ?>.
                    </span>
                </div>

                <button type="submit" class="fib-btn fib-btn-primary fib-btn-block" style="padding:11px 16px; margin-top:4px;">
                    Create Account &amp; Submit for Verification
                </button>
            </form>

            <?= renderAcademicDependentScript('college_department', 'academic_program', true) ?>
            <script>
            function toggleAccountType(type) {
                const isStudent = type === 'student';
                document.getElementById('student_fields').style.display = isStudent ? 'block' : 'none';
                document.getElementById('staff_fields').style.display = isStudent ? 'none' : 'block';
                document.getElementById('label_id_number').innerHTML = (isStudent ? 'Student ID Number' : 'Employee / Staff ID Number') + ' <span class="fib-req">*</span>';
                document.getElementById('label_id_image').innerHTML = (isStudent ? 'Upload School ID Image' : 'Upload Institutional Identification') + ' <span class="fib-req">*</span>';

                const cardStudent = document.getElementById('card_student');
                const cardStaff = document.getElementById('card_staff');
                if (cardStudent && cardStaff) {
                    cardStudent.classList.toggle('active', isStudent);
                    cardStaff.classList.toggle('active', !isStudent);
                }

                if (typeof window.syncAcademicProgramRequired === 'function') {
                    window.syncAcademicProgramRequired();
                }
            }
            </script>
        <?php endif; ?>

        <div class="fib-auth-footer">
            Already have an account?
            <a href="login.php">Sign in</a>
        </div>
    </section>
</div>

<?php require 'includes/footer.php'; ?>
