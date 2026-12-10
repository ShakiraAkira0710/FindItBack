<?php
require_once 'config/config.php';
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/notifications.php';
require_once 'includes/submissions.php';
require_once 'includes/mailer.php';

requireLogin();

$sysSettings = getSystemSettings($pdo);
$custodyOfficeName = $sysSettings['custody_office_name'] ?? 'Supreme Student Government (SSG) Office';
$custodyOfficeLocation = $sysSettings['custody_office_location'] ?? 'SSG Office, CTU Daanbantayan Campus';

$eligibility = canUserReportOrClaim($pdo);
$userVStatus = $eligibility['id_status'] ?? 'verified';
$isUserVerified = $eligibility['eligible'];
$isCustodianUser = canManageCustody();
$currentUid = currentUserId();

$editId = filter_input(INPUT_GET, 'edit_id', FILTER_VALIDATE_INT) ?: (filter_input(INPUT_POST, 'edit_id', FILTER_VALIDATE_INT) ?: 0);
$isEditMode = $editId > 0;
$existingItem = null;
$editBlockedReason = '';
$openInfoRequest = null;
$itemRevisions = [];
$itemInfoHistory = [];

if ($isEditMode) {
    $stmtEdit = $pdo->prepare('SELECT * FROM items WHERE id = ? LIMIT 1');
    $stmtEdit->execute([$editId]);
    $existingItem = $stmtEdit->fetch(PDO::FETCH_ASSOC);

    if (!$existingItem) {
        http_response_code(404);
        $editBlockedReason = 'The requested lost-item report could not be found.';
    } else {
        $chkClaims = $pdo->prepare("SELECT COUNT(*) FROM claims WHERE item_id = ? AND status IN ('pending', 'needs_information', 'under_verification', 'approved', 'completed')");
        $chkClaims->execute([$editId]);
        $hasBlockingClaims = ((int)$chkClaims->fetchColumn()) > 0;
        $editCheck = canUserEditLostReport($existingItem, $currentUid, $hasBlockingClaims);
        if (!$editCheck['editable']) {
            if ((int)$existingItem['user_id'] !== $currentUid) {
                http_response_code(403);
            }
            $editBlockedReason = $editCheck['reason'];
        } else {
            $itemInfoHistory = fetchEntityInfoRequests($pdo, 'item', [$editId])[$editId] ?? [];
            foreach ($itemInfoHistory as $irRow) {
                if (($irRow['status'] ?? '') === 'open') {
                    $openInfoRequest = $irRow;
                    break;
                }
            }
            $itemRevisions = fetchEntityRevisions($pdo, 'item', [$editId])[$editId] ?? [];
        }
    }
}

$error = '';
$success = '';

$title = $existingItem ? (string)$existingItem['title'] : '';
$description = $existingItem ? (string)$existingItem['description'] : '';
$identifyingFeatures = $existingItem ? (string)($existingItem['identifying_features'] ?? '') : '';
$category = $existingItem ? (string)$existingItem['category'] : '';
$location = $existingItem ? (string)$existingItem['location'] : '';
$itemDate = $existingItem ? (string)$existingItem['item_date'] : '';
$type = 'lost';
$privateDetails = $existingItem ? (string)($existingItem['private_verification_details'] ?? '') : '';
$existingImage = $existingItem ? (string)($existingItem['image'] ?? '') : '';
$photoUnavailable = $existingItem ? !empty($existingItem['photo_unavailable']) : false;
$altData = parseAlternativeEvidence($existingItem['alternative_evidence'] ?? null);
$responseNote = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token expired or invalid. Please submit the form again.';
    } elseif ($isEditMode && $editBlockedReason !== '') {
        $error = $editBlockedReason;
    } elseif (!$isUserVerified) {
        $error = implode(' ', $eligibility['reasons']) ?: 'Both personal email verification and administrator ID approval are required before submitting reports.';
    } else {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $identifyingFeatures = trim($_POST['identifying_features'] ?? '');
        $category = trim($_POST['category'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $itemDate = $_POST['item_date'] ?? '';
        $submittedType = strtolower(trim($_POST['type'] ?? 'lost'));
        $privateDetails = trim($_POST['private_details'] ?? '');
        $responseNote = mb_substr(trim($_POST['response_note'] ?? ''), 0, 500);
        $removeExistingPhoto = !empty($_POST['remove_existing_photo']) && $_POST['remove_existing_photo'] === '1';

        $altParsed = extractAlternativeEvidenceFromPost($_POST, false);
        $photoUnavailable = $altParsed['photo_unavailable'] === 1;
        $altData = $altParsed['data'];
        $altJson = $altParsed['json'];

        if (!$isEditMode && $submittedType === 'found' && !$isCustodianUser) {
            $error = "Found belongings must be physically surrendered to the {$custodyOfficeName} so authorized SSG personnel can log custody and verify ownership safely.";
        } elseif (!$isEditMode && $submittedType === 'found' && $isCustodianUser) {
            header('Location: ' . BASE_URL . 'admin/receive_item.php');
            exit;
        } elseif (
            $title === '' || $description === '' || $category === '' ||
            $location === '' || $itemDate === '' ||
            (!$isEditMode && $submittedType !== 'lost')
        ) {
            $error = 'Please complete all required fields marked with an asterisk (*).';
        } elseif (mb_strlen($title) > 150 || mb_strlen($location) > 255 || mb_strlen($description) > 1000 || mb_strlen($identifyingFeatures) > 500) {
            $error = 'One or more entered fields (title max 150, location max 255, description max 1000) exceeds allowed length.';
        } elseif (strtotime($itemDate) === false || $itemDate > date('Y-m-d')) {
            $error = 'Please enter a valid date that is not in the future.';
        } else {
            $imagePath = null;
            $targetPath = null;

            if (
                isset($_FILES['image']) &&
                $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE
            ) {
                $uploadCheck = validateSecureUpload($_FILES['image'], 3 * 1024 * 1024, false);
                if (!$uploadCheck['ok']) {
                    $error = $uploadCheck['error'];
                } else {
                    $uploadDir = __DIR__ . '/uploads/';
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }

                    $filename = bin2hex(random_bytes(16)) . '.' . $uploadCheck['ext'];
                    $targetPath = $uploadDir . $filename;

                    if (move_uploaded_file($_FILES['image']['tmp_name'], $targetPath)) {
                        $imagePath = 'uploads/' . $filename;
                    } else {
                        $targetPath = null;
                        $error = 'Could not save the uploaded photo. Please try again.';
                    }
                }
            }

            if ($error === '') {
                $fullDescription = $description;
                $confidentialClues = $privateDetails !== '' ? $privateDetails : null;

                try {
                    $pdo->beginTransaction();

                    if ($isEditMode) {
                        $lockStmt = $pdo->prepare('SELECT * FROM items WHERE id = ? FOR UPDATE');
                        $lockStmt->execute([$editId]);
                        $lockedItem = $lockStmt->fetch(PDO::FETCH_ASSOC);

                        $lockClaimStmt = $pdo->prepare("SELECT COUNT(*) FROM claims WHERE item_id = ? AND status IN ('pending', 'needs_information', 'under_verification', 'approved', 'completed') FOR UPDATE");
                        $lockClaimStmt->execute([$editId]);
                        $hasClaimsNow = ((int)$lockClaimStmt->fetchColumn()) > 0;

                        $lockEditCheck = $lockedItem ? canUserEditLostReport($lockedItem, $currentUid, $hasClaimsNow) : ['editable' => false, 'reason' => 'Report not found.'];
                        if (!$lockEditCheck['editable']) {
                            $pdo->rollBack();
                            if (!empty($targetPath) && is_file($targetPath)) {
                                @unlink($targetPath);
                            }
                            if ($lockedItem && (int)$lockedItem['user_id'] !== $currentUid) {
                                http_response_code(403);
                            }
                            $editBlockedReason = $lockEditCheck['reason'];
                            $error = $lockEditCheck['reason'];
                        } else {
                            $finalImage = $imagePath !== null
                                ? $imagePath
                                : ($removeExistingPhoto ? null : ($lockedItem['image'] ?? null));

                            $wasNeedsInfo = strtolower((string)$lockedItem['status']) === 'needs_information';
                            $prevSnapshot = [
                                'title'                        => (string)$lockedItem['title'],
                                'category'                     => (string)$lockedItem['category'],
                                'location'                     => (string)$lockedItem['location'],
                                'item_date'                    => (string)$lockedItem['item_date'],
                                'description'                  => (string)$lockedItem['description'],
                                'identifying_features'         => (string)($lockedItem['identifying_features'] ?? ''),
                                'private_verification_details' => (string)($lockedItem['private_verification_details'] ?? ''),
                                'image'                        => (string)($lockedItem['image'] ?? ''),
                                'photo_unavailable'            => (int)($lockedItem['photo_unavailable'] ?? 0),
                                'alternative_evidence'         => (string)($lockedItem['alternative_evidence'] ?? ''),
                            ];
                            $newSnapshot = [
                                'title'                        => $title,
                                'category'                     => $category,
                                'location'                     => $location,
                                'item_date'                    => $itemDate,
                                'description'                  => $fullDescription,
                                'identifying_features'         => $identifyingFeatures,
                                'private_verification_details' => $privateDetails,
                                'image'                        => (string)($finalImage ?? ''),
                                'photo_unavailable'            => $photoUnavailable ? 1 : 0,
                                'alternative_evidence'         => (string)($altJson ?? ''),
                            ];

                            $changedFields = [];
                            foreach ($prevSnapshot as $fKey => $oldV) {
                                if ((string)$oldV !== (string)$newSnapshot[$fKey]) {
                                    $changedFields[] = $fKey;
                                }
                            }
                            $changeSummary = ($wasNeedsInfo ? 'Resubmitted after information request' : 'Edited unverified submission')
                                . (!empty($changedFields) ? ' (' . implode(', ', $changedFields) . ')' : ' (no field diff)')
                                . ($responseNote !== '' ? ' | Note: ' . $responseNote : '');

                            $upd = $pdo->prepare(
                                "UPDATE items
                                 SET title = ?,
                                     description = ?,
                                     identifying_features = ?,
                                     private_verification_details = ?,
                                     category = ?,
                                     location = ?,
                                     item_date = ?,
                                     image = ?,
                                     photo_unavailable = ?,
                                     alternative_evidence = ?,
                                     status = 'pending',
                                     resubmitted_at = CASE WHEN ? = 1 THEN NOW() ELSE resubmitted_at END,
                                     updated_by = ?,
                                     updated_at = NOW()
                                 WHERE id = ? AND user_id = ? AND type = 'lost' AND status IN ('pending', 'needs_information')"
                            );
                            $upd->execute([
                                $title,
                                $fullDescription,
                                $identifyingFeatures ?: null,
                                $confidentialClues,
                                $category,
                                $location,
                                $itemDate,
                                $finalImage,
                                $photoUnavailable ? 1 : 0,
                                $altJson,
                                $wasNeedsInfo ? 1 : 0,
                                $currentUid,
                                $editId,
                                $currentUid,
                            ]);

                            recordSubmissionRevision($pdo, 'item', $editId, $currentUid, $changeSummary, $prevSnapshot, $newSnapshot);
                            $answeredCount = answerOpenInformationRequests($pdo, 'item', $editId, $currentUid, $responseNote ?: 'Updated and resubmitted lost-item details.');

                            $auditAct = ($wasNeedsInfo || $answeredCount > 0) ? 'user_resubmit_item' : 'edit_lost_report';
                            logAudit($pdo, $currentUid, $auditAct, 'item', $editId, "Owner updated lost report #{$editId} ({$title}): {$changeSummary}");

                            $custRecipients = $pdo->query("SELECT id FROM users WHERE role = 'ssg' AND account_status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                            if (empty($custRecipients)) {
                                $custRecipients = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND account_status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                            }
                            $notifHeading = $wasNeedsInfo ? 'Lost Report Resubmitted After Info Request' : 'Unverified Lost Report Updated';
                            $notifMsg = $wasNeedsInfo
                                ? currentUserName() . " updated and resubmitted lost report #{$editId} (\"{$title}\") in response to your information request."
                                : currentUserName() . " edited unverified lost report #{$editId} (\"{$title}\") prior to review.";
                            foreach ($custRecipients as $custUid) {
                                createNotification(
                                    $pdo,
                                    (int)$custUid,
                                    $notifMsg,
                                    $editId,
                                    'admin/items.php?status=pending&search=' . urlencode('#' . $editId),
                                    $notifHeading,
                                    false
                                );
                            }

                            findAndNotifyPossibleMatches($pdo, [
                                'id'                   => $editId,
                                'user_id'              => $currentUid,
                                'title'                => $title,
                                'description'          => $fullDescription,
                                'identifying_features' => $identifyingFeatures ?: null,
                                'category'             => $category,
                                'location'             => $location,
                                'item_date'            => $itemDate,
                                'type'                 => 'lost',
                                'status'               => 'pending',
                            ]);

                            $pdo->commit();

                            // Safely remove superseded uploaded image file if replaced or removed
                            if (
                                ($imagePath !== null || $removeExistingPhoto) &&
                                !empty($lockedItem['image']) &&
                                strpos((string)$lockedItem['image'], 'uploads/') === 0
                            ) {
                                $oldImgFull = __DIR__ . '/' . ltrim((string)$lockedItem['image'], '/');
                                if (is_file($oldImgFull) && (empty($targetPath) || realpath($oldImgFull) !== realpath($targetPath))) {
                                    @unlink($oldImgFull);
                                }
                            }

                            if ($wasNeedsInfo || $answeredCount > 0) {
                                notifyAdminsByEmail($pdo, [
                                    'event_key'   => 'admin_item_resubmitted',
                                    'entity_type' => 'item',
                                    'entity_id'   => $editId,
                                    'subject'     => "Lost Report Resubmitted (#{$editId}): {$title} — FindItBack",
                                    'badge'       => 'Resubmission Ready for Review',
                                    'headline'    => 'User Responded & Resubmitted Lost Report',
                                    'intro'       => currentUserName() . ' updated their lost-item report in response to an information request. Status returned to Pending Review.',
                                    'details'     => [
                                        'Report ID'    => '#' . $editId,
                                        'Title'        => $title,
                                        'Category'     => $category,
                                        'Photo Status' => $finalImage ? 'Photo Attached' : ($photoUnavailable ? 'No Photo (Alternative Evidence Provided)' : 'No Photo'),
                                    ],
                                    'action_note' => $responseNote !== '' ? $responseNote : $changeSummary,
                                    'cta_label'   => 'Review Resubmission',
                                    'cta_path'    => 'admin/items.php?status=pending',
                                    'dedup_key'   => '',
                                ]);
                            }

                            $redirectSuccess = $wasNeedsInfo ? 'resubmitted' : 'updated';
                            header('Location: ' . BASE_URL . 'my_reports.php?success=' . $redirectSuccess);
                            exit;
                        }
                    } else {
                        $stmt = $pdo->prepare(
                            "INSERT INTO items
                            (user_id, title, description, identifying_features, private_verification_details, category, location, item_date, type, status, custody_status, image, photo_unavailable, alternative_evidence, created_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'lost', 'pending', 'none', ?, ?, ?, NOW())"
                        );

                        $stmt->execute([
                            $currentUid,
                            $title,
                            $fullDescription,
                            $identifyingFeatures ?: null,
                            $confidentialClues,
                            $category,
                            $location,
                            $itemDate,
                            $imagePath,
                            $photoUnavailable ? 1 : 0,
                            $altJson,
                        ]);

                        $newReportId = (int) $pdo->lastInsertId();
                        recordSubmissionRevision(
                            $pdo,
                            'item',
                            $newReportId,
                            $currentUid,
                            'Initial lost-item report submitted' . ($photoUnavailable ? ' (photo unavailable — alternative evidence provided)' : ''),
                            [],
                            [
                                'title'             => $title,
                                'category'          => $category,
                                'location'          => $location,
                                'item_date'         => $itemDate,
                                'image'             => (string)($imagePath ?? ''),
                                'photo_unavailable' => $photoUnavailable ? 1 : 0,
                            ]
                        );
                        logAudit($pdo, $currentUid, 'create_report', 'item', $newReportId, "Created lost report: {$title}");

                        $custRecipients = $pdo->query("SELECT id FROM users WHERE role = 'ssg' AND account_status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                        if (empty($custRecipients)) {
                            $custRecipients = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND account_status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                        }
                        foreach ($custRecipients as $custUid) {
                            createNotification(
                                $pdo,
                                (int)$custUid,
                                "New lost-item report #{$newReportId} (\"{$title}\") submitted by " . currentUserName() . ' for campus notice review.',
                                $newReportId,
                                'admin/items.php?status=pending&type=lost',
                                'New Lost Item Report',
                                true
                            );
                        }

                        findAndNotifyPossibleMatches($pdo, [
                            'id'                   => $newReportId,
                            'user_id'              => $currentUid,
                            'title'                => $title,
                            'description'          => $fullDescription,
                            'identifying_features' => $identifyingFeatures ?: null,
                            'category'             => $category,
                            'location'             => $location,
                            'item_date'            => $itemDate,
                            'type'                 => 'lost',
                            'status'               => 'pending',
                        ]);

                        $pdo->commit();

                        // Post-commit email notifications (failures never roll back report)
                        sendUserEventEmail($pdo, $currentUid, [
                            'event_key'   => 'report_submitted_user',
                            'entity_type' => 'item',
                            'entity_id'   => $newReportId,
                            'subject'     => "Lost Report Received (#{$newReportId}): {$title} — FindItBack",
                            'badge'       => 'Report Submitted',
                            'headline'    => 'Your Lost-Item Report Is Pending Review',
                            'intro'       => 'Thank you for submitting your lost-item report. SSG custodians and campus administrators will review your listing and notify you of any potential matches.',
                            'details'     => [
                                'Report ID' => '#' . $newReportId,
                                'Item'      => $title,
                                'Category'  => $category,
                                'Location'  => $location,
                                'Date Lost' => $itemDate,
                                'Status'    => 'Pending Review',
                            ],
                            'cta_label'   => 'View My Reports',
                            'cta_path'    => 'my_reports.php',
                            'dedup_key'   => "report_submit_user_{$newReportId}",
                        ]);

                        notifyAdminsByEmail($pdo, [
                            'event_key'   => 'admin_new_lost_report',
                            'entity_type' => 'item',
                            'entity_id'   => $newReportId,
                            'subject'     => "New Lost Item Report (#{$newReportId}): {$title} — FindItBack",
                            'badge'       => 'New Lost Report',
                            'headline'    => 'A New Lost-Item Report Awaits Screening',
                            'intro'       => currentUserName() . ' submitted a lost-item notice for review.',
                            'details'     => [
                                'Report ID'    => '#' . $newReportId,
                                'Item'         => $title,
                                'Category'     => $category,
                                'Location'     => $location,
                                'Submitted By' => currentUserName(),
                                'Photo'        => $imagePath ? 'Uploaded' : ($photoUnavailable ? 'Unavailable (Alternative Info Provided)' : 'None'),
                            ],
                            'cta_label'   => 'Review Pending Reports',
                            'cta_path'    => 'admin/items.php?status=pending&type=lost',
                            'dedup_key'   => "admin_lost_new_{$newReportId}",
                        ]);

                        header('Location: ' . BASE_URL . 'my_reports.php?success=submitted');
                        exit;
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if (!empty($targetPath) && is_file($targetPath)) {
                        @unlink($targetPath);
                    }
                    error_log('Report submission failed: ' . $e->getMessage());
                    $error = 'An unexpected error occurred while saving your report. Please try again.';
                }
            }
        }
    }
}

$pageTitle = ($isEditMode ? 'Edit Lost Item Report - ' : 'Report Lost Item - ') . 'FindItBack';
$footerMode = 'none';
require 'includes/header.php';
?>

<div class="fib-page fib-page-wide">

    <a href="<?= BASE_URL . ($isEditMode ? 'my_reports.php' : ($isCustodianUser ? defaultHomeForRole() : 'dashboard.php')) ?>" class="fib-back-link">
        <?= renderIcon('arrow-left', '', 14) ?> <?= $isEditMode ? 'Back to My Reports' : 'Back to Dashboard' ?>
    </a>

    <header class="fib-page-header" style="margin-top:8px;">
        <div>
            <span class="fib-eyebrow"><?= $isEditMode ? 'Edit / Resubmit Report #' . (int)$editId : 'Lost Property Report' ?></span>
            <h1 class="fib-page-title"><?= $isEditMode ? 'Edit Your Lost-Item Submission' : 'Report a Lost Belonging' ?></h1>
            <p class="fib-page-subtitle">
                <?= $isEditMode
                    ? 'Update your details, respond to administrator questions, or attach alternative identifying proof while your submission is open for review.'
                    : 'Submit details of your missing item so SSG custodians can match it with turned-in belongings.' ?>
            </p>
        </div>
        <?php if ($isCustodianUser && !$isEditMode): ?>
            <div class="fib-header-actions">
                <a href="<?= BASE_URL ?>admin/receive_item.php" class="fib-btn fib-btn-secondary fib-btn-sm">
                    <?= renderIcon('plus', '', 14) ?> Receive Found Item (SSG Intake)
                </a>
            </div>
        <?php endif; ?>
    </header>

    <?php if ($isEditMode && $editBlockedReason !== ''): ?>
        <div class="fib-alert fib-alert-danger" role="alert">
            <?= renderIcon('lock', '', 18) ?>
            <div class="fib-alert-body">
                <strong>Editing Not Permitted</strong>
                <span><?= htmlspecialchars($editBlockedReason, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        </div>
        <div style="margin-top:16px;">
            <a href="<?= BASE_URL ?>my_reports.php" class="fib-btn fib-btn-primary">Return to My Reports</a>
        </div>
    </div>
    <?php require 'includes/footer.php'; exit; endif; ?>

    <?php if ($openInfoRequest): ?>
        <div class="fib-alert fib-alert-warning" role="status" style="margin-bottom:20px; display:block;">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:6px;">
                <strong style="display:inline-flex; align-items:center; gap:7px; font-size:14.5px;">
                    <?= renderIcon('alert', '', 17) ?> Action Required &mdash; Administrator Requested Additional Information
                </strong>
                <span class="fib-badge fib-badge-warning fib-badge-upper">
                    Requested <?= date('M d, Y · g:i A', strtotime($openInfoRequest['created_at'])) ?>
                </span>
            </div>
            <p style="margin:0 0 6px; font-size:13.5px; line-height:1.5;">
                <strong>Reason:</strong> <?= htmlspecialchars($openInfoRequest['reason_category'] ?? 'Additional Details Needed', ENT_QUOTES, 'UTF-8') ?>
            </p>
            <p style="margin:0 0 8px; font-size:13.5px; line-height:1.55;">
                <?= nl2br(htmlspecialchars($openInfoRequest['message'], ENT_QUOTES, 'UTF-8')) ?>
            </p>
            <?php if (!empty($openInfoRequest['specific_fields_needed'])): ?>
                <div style="font-size:12.5px; margin-bottom:4px;">
                    <strong>Suggested Details Needed:</strong> <?= htmlspecialchars($openInfoRequest['specific_fields_needed'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>
            <div style="font-size:12.5px;">
                <strong>Photograph Request:</strong>
                <?php
                $pReq = $openInfoRequest['photo_requested'] ?? 'optional';
                echo $pReq === 'required'
                    ? 'A photograph was requested if available; otherwise tick "I cannot provide a photograph." below and complete alternative details.'
                    : ($pReq === 'not_needed' ? 'Additional photo not required unless helpful.' : 'Photo optional (alternative detailed evidence accepted).');
                ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if (!$isEditMode): ?>
        <div class="fib-alert fib-alert-info" style="margin-bottom:20px;">
            <div class="fib-alert-body">
                <?= renderIcon('info', '', 18) ?>
                <div>
                    <strong>Found an item?</strong>
                    Please surrender found belongings physically to the <strong><?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?></strong> (<?= htmlspecialchars($custodyOfficeLocation, ENT_QUOTES, 'UTF-8') ?>) so authorized SSG personnel can log custody and publish the listing.
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if (!$isUserVerified): ?>
        <div class="fib-alert fib-alert-warning" role="alert" style="justify-content:space-between; align-items:center; flex-wrap:wrap;">
            <div style="display:flex; align-items:flex-start; gap:12px; flex:1; min-width:250px;">
                <?= renderIcon('lock', '', 19) ?>
                <div class="fib-alert-body">
                    <strong>Account &amp; Identity Verification Required Before Reporting</strong>
                    <ul style="margin:4px 0 6px 18px; padding:0; font-size:13px; line-height:1.5;">
                        <?php if (!$eligibility['email_verified']): ?>
                            <li><strong>Personal Email Verification:</strong> Required (currently <strong>Unverified</strong>).</li>
                        <?php endif; ?>
                        <?php if (!$eligibility['id_verified']): ?>
                            <li><strong>Institutional Identity Verification:</strong> Required (currently <strong><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $userVStatus))) ?></strong>).</li>
                        <?php endif; ?>
                        <?php if (!$eligibility['account_active']): ?>
                            <li><strong>Account Status:</strong> Must be active to submit reports.</li>
                        <?php endif; ?>
                    </ul>
                    <span>Complete the required checks in My Profile. No repeat ID upload is required once your institutional ID is approved.</span>
                </div>
            </div>
            <a href="<?= BASE_URL ?>profile.php" class="fib-btn fib-btn-soft fib-btn-sm" style="white-space:nowrap;">
                Complete Verification in Profile &rarr;
            </a>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="fib-alert fib-alert-danger" role="alert">
            <?= renderIcon('alert', '', 18) ?>
            <div class="fib-alert-body">
                <strong>Submission Error</strong>
                <span><?= htmlspecialchars($error) ?></span>
            </div>
        </div>
    <?php endif; ?>

    <form method="POST" action="report.php<?= $isEditMode ? '?edit_id=' . (int)$editId : '' ?>" enctype="multipart/form-data" id="reportForm">
        <?= csrfField() ?>
        <?php if ($isEditMode): ?>
            <input type="hidden" name="edit_id" value="<?= (int)$editId ?>">
        <?php endif; ?>

        <div class="fib-report-grid">

            <!-- LEFT COLUMN: MAIN FORM FIELDS -->
            <div class="fib-card fib-card-pad fib-form-stack">

                <!-- DYNAMIC COLLISION WARNING BANNER -->
                <div id="matchWarningBox" class="fib-alert fib-alert-warning" style="display:none; margin-bottom:0;">
                    <div style="display:flex; align-items:flex-start; gap:10px;">
                        <span style="display:inline-flex; flex-shrink:0; margin-top:2px;"><?= renderIcon('lightbulb', '', 18) ?></span>
                        <div style="flex:1; min-width:0;">
                            <strong style="display:block; margin-bottom:4px;">Possible Matching Items Found on Campus</strong>
                            <p style="margin:0 0 10px; font-size:12.5px;">Before submitting, check if this item has already been reported by another campus member:</p>
                            <div id="matchingItemsList" style="display:flex; flex-direction:column; gap:6px;"></div>
                        </div>
                    </div>
                </div>

                <!-- REPORT TYPE -->
                <div>
                    <label class="fib-label">Report Classification</label>
                    <input type="hidden" name="type" value="lost">
                    <div class="fib-choice-card active-type" id="cardLost" style="cursor:default;">
                        <div style="color:var(--fib-primary); margin-top:2px;"><?= renderIcon('search', '', 17) ?></div>
                        <div style="flex:1; min-width:0;">
                            <div class="fib-choice-title">
                                <span>Lost Belonging Notice</span>
                            </div>
                            <p class="fib-choice-desc">
                                Report an item you misplaced on campus. Check the <a href="<?= BASE_URL ?>browse_items.php?type=found" style="color:var(--fib-primary); font-weight:700; text-decoration:underline;">Published Found Items</a> first to see if it has already been turned in to the SSG Office.
                            </p>
                        </div>
                    </div>
                </div>

                <!-- TITLE & CATEGORY -->
                <div class="fib-grid-2">
                    <div>
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                            <label for="title" class="fib-label" style="margin-bottom:0;">
                                Item Title / Name <span class="fib-req">*</span>
                            </label>
                            <span id="titleCounter" style="font-size:11px; color:var(--fib-muted); font-weight:600;">0 / 150</span>
                        </div>
                        <input
                            type="text"
                            id="title"
                            name="title"
                            class="fib-input"
                            maxlength="150"
                            placeholder="e.g. Navy Blue Asus Laptop or Black Leather Wallet"
                            value="<?= htmlspecialchars($title) ?>"
                            required
                        >
                    </div>

                    <div>
                        <label for="category" class="fib-label">
                            Category <span class="fib-req">*</span>
                        </label>
                        <select
                            id="category"
                            name="category"
                            class="fib-select"
                            required
                        >
                            <option value="">Select an Item Category</option>
                            <?php
                            $categories = [
                                'Electronics',
                                'Wallet or Money',
                                'IDs and Documents',
                                'Keys',
                                'Bags',
                                'Clothing',
                                'School Supplies',
                                'Tumbler or Bottle',
                                'Jewelry & Watches',
                                'Other'
                            ];
                            foreach ($categories as $cat):
                            ?>
                                <option value="<?= htmlspecialchars($cat) ?>" <?= $category === $cat ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($cat) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- LOCATION & DATE -->
                <div class="fib-grid-2">
                    <div>
                        <label for="campus_landmark" class="fib-label">
                            CTU Campus Landmark <span class="fib-req">*</span>
                        </label>
                        <select
                            id="campus_landmark"
                            class="fib-select"
                            style="margin-bottom:10px;"
                        >
                            <option value="">Select Landmark / Building...</option>
                            <option value="Main Academic Building">Main Academic Building (Rooms 101–308)</option>
                            <option value="Campus Library & Learning Commons">Campus Library &amp; Learning Commons</option>
                            <option value="Fisheries & Marine Biology Complex">Fisheries &amp; Marine Biology Complex</option>
                            <option value="University Gymnasium & Sports Arena">University Gymnasium &amp; Sports Arena</option>
                            <option value="Administration Building">Administration Building</option>
                            <option value="Campus Canteen & Student Pavilion">Campus Canteen &amp; Student Pavilion</option>
                            <option value="Athletic Oval & Grandstand">Athletic Oval &amp; Grandstand</option>
                            <option value="Science & Computer Laboratories">Science &amp; Computer Laboratories</option>
                            <option value="Campus Gate & Guardhouse">Campus Gate &amp; Guardhouse</option>
                            <option value="Other Campus Location">Other Campus Location</option>
                        </select>

                        <label for="location" class="fib-label" style="font-size:12px;">
                            Room / Specific Spot Details <span class="fib-req">*</span>
                        </label>
                        <input
                            type="text"
                            id="location"
                            name="location"
                            class="fib-input"
                            maxlength="255"
                            placeholder="e.g. Room 204, Table 3, Near counter"
                            value="<?= htmlspecialchars($location) ?>"
                            required
                        >
                    </div>

                    <div>
                        <label for="item_date" class="fib-label">
                            Date Lost or Found <span class="fib-req">*</span>
                        </label>
                        <input
                            type="date"
                            id="item_date"
                            name="item_date"
                            class="fib-input"
                            max="<?= date('Y-m-d') ?>"
                            value="<?= htmlspecialchars($itemDate) ?>"
                            required
                        >
                        <span class="fib-help">Select the date the item was misplaced or discovered on campus.</span>
                    </div>
                </div>

                <!-- PUBLIC DESCRIPTION -->
                <div>
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                        <label for="description" class="fib-label" style="margin-bottom:0;">
                            Public Description <span class="fib-req">*</span>
                        </label>
                        <span id="descCounter" style="font-size:11px; color:var(--fib-muted); font-weight:600;">0 / 1000</span>
                    </div>
                    <textarea
                        id="description"
                        name="description"
                        class="fib-textarea"
                        rows="4"
                        maxlength="1000"
                        required
                        placeholder="Describe general appearance, color, brand, condition, and any external stickers or marks..."
                    ><?= htmlspecialchars($description) ?></textarea>
                    <span class="fib-help">This description is displayed publicly once reviewed and approved by administration.</span>
                </div>

                <!-- ADDITIONAL IDENTIFYING CHARACTERISTICS -->
                <div>
                    <label for="identifying_features" class="fib-label">
                        Additional Identifying Characteristics <span style="font-size:11px; color:var(--fib-muted); font-weight:500;">(Optional)</span>
                    </label>
                    <textarea
                        id="identifying_features"
                        name="identifying_features"
                        class="fib-textarea"
                        rows="2"
                        maxlength="500"
                        placeholder="e.g. Brand/Model, distinctive color markings, stickers, engravings, keychains, physical wear..."
                    ><?= htmlspecialchars($identifyingFeatures) ?></textarea>
                    <span class="fib-help">Specific external traits that distinguish this item from similar campus belongings.</span>
                </div>

                <!-- PRIVATE IDENTIFYING DETAILS -->
                <div class="fib-subpanel" style="border-style:dashed; border-color:var(--fib-border-strong);">
                    <label for="private_details" class="fib-subpanel-title">
                        <?= renderIcon('lock', '', 14) ?> Private Verification Details <span style="color:var(--fib-muted); font-weight:500;">(Confidential — admin use only)</span>
                    </label>
                    <textarea
                        id="private_details"
                        name="private_details"
                        class="fib-textarea"
                        rows="2"
                        placeholder="e.g. Serial number, wallet contents, lock screen wallpaper, hidden scratches..."
                    ><?= htmlspecialchars($privateDetails) ?></textarea>
                    <span class="fib-help">Administrators use this to verify claimant answers before releasing the item. It never appears publicly.</span>
                </div>

                <?= renderAlternativeEvidenceFormBlock($altData, $photoUnavailable, false, null, 'report_alt') ?>

                <?php if ($isEditMode): ?>
                    <div>
                        <label for="response_note" class="fib-label">
                            Response Note to Reviewer <span style="font-size:11px; color:var(--fib-muted); font-weight:500;">(Optional summary of updates made)</span>
                        </label>
                        <textarea
                            id="response_note"
                            name="response_note"
                            class="fib-textarea"
                            rows="2"
                            maxlength="500"
                            placeholder="Explain what details you added or clarified for the SSG / Admin reviewer..."
                        ><?= htmlspecialchars($responseNote) ?></textarea>
                    </div>
                <?php endif; ?>

                <!-- ACTIONS -->
                <div style="display:flex; justify-content:flex-end; gap:10px; flex-wrap:wrap; padding-top:16px; border-top:1px solid var(--fib-border);">
                    <a href="<?= BASE_URL . ($isEditMode ? 'my_reports.php' : 'dashboard.php') ?>" class="fib-btn fib-btn-outline">
                        Cancel
                    </a>
                    <button
                        type="submit"
                        class="fib-btn fib-btn-primary"
                        <?= !$isUserVerified ? 'disabled' : '' ?>
                    >
                        <?php
                        if (!$isUserVerified) {
                            echo 'Verification Required to Submit';
                        } elseif ($isEditMode) {
                            echo ($existingItem && ($existingItem['status'] ?? '') === 'needs_information')
                                ? 'Save &amp; Resubmit for Review &rarr;'
                                : 'Save Report Updates &rarr;';
                        } else {
                            echo 'Submit Report for Review &rarr;';
                        }
                        ?>
                    </button>
                </div>

            </div>

            <!-- RIGHT COLUMN: PHOTO UPLOAD & GUIDELINES -->
            <div style="display:flex; flex-direction:column; gap:20px;">

                <!-- PHOTO UPLOAD CARD -->
                <div class="fib-card fib-card-pad">
                    <div style="display:flex; align-items:center; justify-content:space-between; gap:10px; margin-bottom:6px;">
                        <h2 class="fib-card-title" style="display:inline-flex; align-items:center; gap:8px;">
                            <span style="color:var(--fib-primary); display:inline-flex;"><?= renderIcon('image-placeholder', '', 18) ?></span>
                            Item Photo
                        </h2>
                        <span class="fib-badge fib-badge-neutral">Optional</span>
                    </div>
                    <p style="margin:0 0 14px; font-size:12.5px; color:var(--fib-muted); line-height:1.5;">
                        Attach a clear photograph of the item if available to speed up identification and admin matching.
                    </p>

                    <?php if ($isEditMode && $existingImage !== ''): ?>
                        <div class="fib-subpanel" style="margin-bottom:12px; padding:10px 12px;">
                            <div style="display:flex; align-items:center; gap:10px; margin-bottom:8px;">
                                <img src="<?= BASE_URL . htmlspecialchars($existingImage, ENT_QUOTES, 'UTF-8') ?>" alt="Current Photo" style="width:58px; height:58px; border-radius:var(--fib-radius-md); object-fit:cover; border:1px solid var(--fib-border-strong);">
                                <div style="font-size:12px;">
                                    <strong style="display:block; color:var(--fib-ink);">Current Uploaded Photo</strong>
                                    <span style="color:var(--fib-muted);">Upload a replacement below or check remove to rely on descriptive evidence.</span>
                                </div>
                            </div>
                            <label style="display:flex; align-items:center; gap:6px; font-size:12px; color:var(--fib-danger-text); cursor:pointer; margin:0;">
                                <input type="checkbox" name="remove_existing_photo" value="1">
                                <span>Remove current photo without replacement</span>
                            </label>
                        </div>
                    <?php endif; ?>

                    <input
                        type="file"
                        id="image"
                        name="image"
                        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                        style="display:none;"
                    >

                    <div
                        id="dropzone"
                        class="fib-dropzone"
                        role="button"
                        tabindex="0"
                        aria-label="Upload item photo"
                    >
                        <div style="color:var(--fib-primary); margin-bottom:8px; display:flex; justify-content:center;">
                            <?= renderIcon('upload', '', 28) ?>
                        </div>
                        <strong style="color:var(--fib-ink); font-size:14px; display:block; margin-bottom:4px;">
                            Drag &amp; drop your photo here
                        </strong>
                        <p style="margin:0 0 14px; font-size:12px; color:var(--fib-muted);">
                            or select a file from your device
                        </p>
                        <button
                            type="button"
                            id="browseFilesBtn"
                            class="fib-btn fib-btn-primary fib-btn-sm"
                        >
                            <?= renderIcon('upload', '', 14) ?> Browse Files
                        </button>
                    </div>

                    <div id="uploadErrorBox" class="fib-alert fib-alert-danger" style="display:none; margin-top:12px; margin-bottom:0;" role="alert"></div>

                    <div id="imagePreviewContainer" class="fib-subpanel" style="display:none; margin-top:14px;">
                        <div style="display:flex; align-items:center; gap:12px; margin-bottom:12px;">
                            <img id="imagePreviewImg" src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7" alt="Selected Photo Preview" style="width:68px; height:68px; border-radius:var(--fib-radius-md); object-fit:cover; border:1px solid var(--fib-border-strong); flex-shrink:0;">
                            <div style="flex:1; min-width:0;">
                                <strong id="imagePreviewName" style="font-size:13px; color:var(--fib-ink); display:block; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">filename.jpg</strong>
                                <span id="imagePreviewSize" style="font-size:11.5px; color:var(--fib-muted); display:block; margin-top:2px;">Size: 0 KB</span>
                                <span style="display:inline-flex; align-items:center; gap:4px; font-size:11.5px; color:var(--fib-success-text); font-weight:700; margin-top:4px;">
                                    <?= renderIcon('check', '', 12) ?> Ready to upload
                                </span>
                            </div>
                        </div>
                        <div style="display:flex; gap:8px;">
                            <button type="button" id="changeImageBtn" class="fib-btn fib-btn-soft fib-btn-xs" style="flex:1;">
                                Change Photo
                            </button>
                            <button type="button" id="removeImageBtn" class="fib-btn fib-btn-danger-outline fib-btn-xs" style="flex:1;">
                                Remove Photo
                            </button>
                        </div>
                    </div>

                    <div style="margin-top:14px; padding-top:12px; border-top:1px solid var(--fib-border); display:flex; justify-content:space-between; align-items:center; font-size:11.5px; color:var(--fib-muted);">
                        <span>Formats: JPG, PNG, WEBP</span>
                        <span>Max size: 3 MB</span>
                    </div>
                </div>

                <!-- CAMPUS GUIDELINES CARD -->
                <div class="fib-card fib-card-pad">
                    <h3 class="fib-card-title" style="display:flex; align-items:center; gap:8px; margin-bottom:14px;">
                        <span style="color:#b45309; display:inline-flex;"><?= renderIcon('lightbulb', '', 17) ?></span>
                        Campus Reporting Guidelines
                    </h3>
                    <ul style="margin:0; padding:0; list-style:none; display:flex; flex-direction:column; gap:12px; font-size:12.5px; line-height:1.5;">
                        <li style="display:flex; gap:10px; align-items:flex-start;">
                            <span class="fib-badge fib-badge-primary" style="flex-shrink:0;">1</span>
                            <div>
                                <strong style="color:var(--fib-ink); display:block;">Describe Specifics</strong>
                                <span style="color:var(--fib-muted);">Include brand, color, stickers, scratches, or protective case details.</span>
                            </div>
                        </li>
                        <li style="display:flex; gap:10px; align-items:flex-start;">
                            <span class="fib-badge fib-badge-warning" style="flex-shrink:0;">2</span>
                            <div>
                                <strong style="color:var(--fib-ink); display:block;">Campus Review &amp; Matching</strong>
                                <span style="color:var(--fib-muted);">Submissions are reviewed before public listing and matched automatically against found items in SSG custody.</span>
                            </div>
                        </li>
                        <li style="display:flex; gap:10px; align-items:flex-start;">
                            <span class="fib-badge fib-badge-success" style="flex-shrink:0;">3</span>
                            <div>
                                <strong style="color:var(--fib-ink); display:block;">SSG Office Collection</strong>
                                <span style="color:var(--fib-muted);">Verified claimants present their valid CTU ID at the SSG Office for physical release.</span>
                            </div>
                        </li>
                    </ul>

                    <div class="fib-subpanel" style="margin-top:14px;">
                        <strong style="color:var(--fib-ink); display:block; font-size:12px; margin-bottom:2px;">Surrendering a Found Item?</strong>
                        <span style="font-size:12px; color:var(--fib-muted);">Please hand found property to the <?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?> or Main Campus Guardhouse.</span>
                    </div>
                </div>

            </div>

        </div>

    </form>

</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const fileInput = document.getElementById('image');
    const dropzone = document.getElementById('dropzone');
    const browseBtn = document.getElementById('browseFilesBtn');
    const changeBtn = document.getElementById('changeImageBtn');
    const removeBtn = document.getElementById('removeImageBtn');
    const previewContainer = document.getElementById('imagePreviewContainer');
    const previewImg = document.getElementById('imagePreviewImg');
    const previewName = document.getElementById('imagePreviewName');
    const previewSize = document.getElementById('imagePreviewSize');
    const errorBox = document.getElementById('uploadErrorBox');

    function showError(msg) {
        if (!errorBox) return;
        errorBox.textContent = msg;
        errorBox.style.display = 'block';
    }

    function clearError() {
        if (!errorBox) return;
        errorBox.textContent = '';
        errorBox.style.display = 'none';
    }

    function handleFile(file) {
        clearError();
        if (!file) {
            previewContainer.style.display = 'none';
            return;
        }

        // Validate MIME / extension
        const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!allowedTypes.includes(file.type)) {
            showError('Invalid file type (' + (file.type || 'unknown') + '). Only JPG, PNG, and WEBP images are supported.');
            fileInput.value = '';
            previewContainer.style.display = 'none';
            return;
        }

        // Validate size (3MB = 3,145,728 bytes)
        if (file.size > 3 * 1024 * 1024) {
            showError('Image file is too large (' + (file.size / (1024 * 1024)).toFixed(1) + ' MB). Maximum allowed size is 3MB.');
            fileInput.value = '';
            previewContainer.style.display = 'none';
            return;
        }

        previewName.textContent = file.name;
        previewSize.textContent = 'Size: ' + (file.size / 1024).toFixed(1) + ' KB';
        const reader = new FileReader();
        reader.onload = function (e) {
            previewImg.src = e.target.result;
            previewContainer.style.display = 'block';
        };
        reader.readAsDataURL(file);
    }

    if (fileInput) {
        fileInput.addEventListener('change', function () {
            if (this.files && this.files.length > 0) {
                handleFile(this.files[0]);
            }
        });
    }

    if (dropzone && fileInput) {
        // Dropzone click opens native file picker
        dropzone.addEventListener('click', (e) => {
            if (e.target.id === 'browseFilesBtn' || e.target.closest('#browseFilesBtn')) {
                return;
            }
            fileInput.click();
        });

        // Keyboard accessibility
        dropzone.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                fileInput.click();
            }
        });

        if (browseBtn) {
            browseBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                fileInput.click();
            });
        }

        // Drag & Drop events
        ['dragenter', 'dragover'].forEach(eventName => {
            dropzone.addEventListener(eventName, (e) => {
                e.preventDefault();
                e.stopPropagation();
                dropzone.classList.add('drag-active');
            });
        });

        ['dragleave', 'dragend'].forEach(eventName => {
            dropzone.addEventListener(eventName, (e) => {
                e.preventDefault();
                e.stopPropagation();
                dropzone.classList.remove('drag-active');
            });
        });

        dropzone.addEventListener('drop', (e) => {
            e.preventDefault();
            e.stopPropagation();
            dropzone.classList.remove('drag-active');

            if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                fileInput.files = e.dataTransfer.files;
                handleFile(e.dataTransfer.files[0]);
            }
        });
    }

    if (changeBtn && fileInput) {
        changeBtn.addEventListener('click', () => {
            fileInput.click();
        });
    }

    if (removeBtn && fileInput) {
        removeBtn.addEventListener('click', () => {
            fileInput.value = '';
            clearError();
            if (previewContainer) previewContainer.style.display = 'none';
            if (previewImg) previewImg.src = '';
        });
    }

    // Live Character Counters
    const titleInput = document.getElementById('title');
    const titleCounter = document.getElementById('titleCounter');
    if (titleInput && titleCounter) {
        const updateTitleCount = () => {
            titleCounter.textContent = titleInput.value.length + ' / 150';
        };
        titleInput.addEventListener('input', updateTitleCount);
        updateTitleCount();
    }

    const descInput = document.getElementById('description');
    const descCounter = document.getElementById('descCounter');
    if (descInput && descCounter) {
        const updateDescCount = () => {
            descCounter.textContent = descInput.value.length + ' / 1000';
        };
        descInput.addEventListener('input', updateDescCount);
        updateDescCount();
    }

    // Landmark auto-sync
    const landmarkSelect = document.getElementById('campus_landmark');
    const locationInput = document.getElementById('location');
    if (landmarkSelect && locationInput) {
        landmarkSelect.addEventListener('change', function() {
            const selectedLandmark = this.value;
            if (!selectedLandmark) return;
            const currentVal = locationInput.value.trim();
            if (!currentVal) {
                locationInput.value = selectedLandmark;
            } else if (!currentVal.toLowerCase().includes(selectedLandmark.toLowerCase())) {
                locationInput.value = selectedLandmark + ' - ' + currentVal;
            }
        });
    }

    // Live collision check for duplicate/existing matching items
    const categorySelect = document.getElementById('category');
    const typeRadios = document.querySelectorAll('input[name="type"]');
    const matchBox = document.getElementById('matchWarningBox');
    const matchList = document.getElementById('matchingItemsList');
    let debounceTimer = null;

    function checkExistingMatches() {
        if (!titleInput || !matchBox || !matchList) return;
        const titleVal = titleInput.value.trim();
        const catVal = categorySelect ? categorySelect.value : '';
        let typeVal = 'lost';
        typeRadios.forEach(r => { if (r.type === 'hidden' || r.checked) typeVal = r.value; });

        if (titleVal.length < 3 && !catVal) {
            matchBox.style.display = 'none';
            return;
        }

        const params = new URLSearchParams({
            title: titleVal,
            category: catVal,
            type: typeVal
        });

        fetch('<?= BASE_URL ?>api/check_matches.php?' + params.toString())
            .then(res => res.json())
            .then(data => {
                if (data.matches && data.matches.length > 0) {
                    matchList.innerHTML = '';
                    data.matches.forEach(item => {
                        const itemLink = document.createElement('a');
                        itemLink.href = '<?= BASE_URL ?>item.php?id=' + item.id;
                        itemLink.target = '_blank';
                        itemLink.style.cssText = 'display:flex; justify-content:space-between; align-items:center; background:#fff; padding:8px 12px; border-radius:6px; border:1px solid #fef08a; text-decoration:none; font-size:12px; color:#1e1b29;';
                        itemLink.innerHTML = `<strong>${escapeHtml(item.title)}</strong> <span style="color:#713f12;">${escapeHtml(item.location)} &bull; View Item &rarr;</span>`;
                        matchList.appendChild(itemLink);
                    });
                    matchBox.style.display = 'block';
                } else {
                    matchBox.style.display = 'none';
                }
            })
            .catch(() => {
                matchBox.style.display = 'none';
            });
    }

    // Radio change visual feedback & collision update
    typeRadios.forEach(radio => {
        radio.addEventListener('change', () => {
            const cardLost = document.getElementById('cardLost');
            const cardFound = document.getElementById('cardFound');
            if (cardLost && cardFound) {
                if (radio.value === 'lost' && radio.checked) {
                    cardLost.classList.add('active-type');
                    cardFound.classList.remove('active-type');
                } else if (radio.value === 'found' && radio.checked) {
                    cardFound.classList.add('active-type');
                    cardLost.classList.remove('active-type');
                }
            }
            checkExistingMatches();
        });
    });

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    if (titleInput) {
        titleInput.addEventListener('input', () => {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(checkExistingMatches, 400);
        });
    }
    if (categorySelect) {
        categorySelect.addEventListener('change', checkExistingMatches);
    }

    document.querySelectorAll('.fib-alt-evidence-toggle').forEach((cb) => {
        const panel = document.getElementById(cb.dataset.target || '');
        if (!panel) return;
        const sync = () => {
            panel.style.display = cb.checked ? 'flex' : 'none';
        };
        cb.addEventListener('change', sync);
    });
});
</script>

<?php require 'includes/footer.php'; ?>
