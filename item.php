<?php
require_once 'config/config.php';
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/notifications.php';
require_once 'includes/submissions.php';
require_once 'includes/mailer.php';

// Sync active session state and validate logged-in status immediately after auth.php
$isLoggedIn = syncActiveUserSession($pdo, $_SERVER['REQUEST_METHOD'] !== 'POST');

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$id) {
    http_response_code(404);
    $pageTitle = 'Item Not Found - FindItBack';
    $footerMode = 'compact';
    require 'includes/header.php';
    echo '<div class="fib-page-narrow"><div class="fib-card"><div class="fib-empty">
            <div class="fib-empty-icon">' . renderIcon('search', '', 24) . '</div>
            <h3>Item Not Found</h3>
            <p>The requested item ID is invalid or does not exist.</p>
            <a href="' . BASE_URL . 'browse_items.php" class="fib-btn fib-btn-primary">Browse Other Items</a>
          </div></div></div>';
    require 'includes/footer.php';
    exit;
}

// Fetch item with safe reporter classification (avoid selecting student_id publicly)
$stmt = $pdo->prepare(
    "SELECT items.*, users.name AS reporter, users.user_type AS reporter_user_type, users.role AS reporter_role
     FROM items
     JOIN users ON items.user_id = users.id
     WHERE items.id = ?"
);
$stmt->execute([$id]);
$item = $stmt->fetch(PDO::FETCH_ASSOC);

$currentUid = currentUserId();
$isCustodianUser = canManageCustody();
$isOwner = $isLoggedIn && ($currentUid === (int)($item['user_id'] ?? 0));
$isClosedDisposition = $item && isItemClosedDisposition($item);

// Public users can only see active approved or returned items. Owners and SSG custodians/admins can see pending/hidden/disposed items.
if (
    !$item ||
    (!in_array($item['status'], ['approved', 'returned'], true) && !$isOwner && !$isCustodianUser) ||
    ($isClosedDisposition && !$isOwner && !$isCustodianUser)
) {
    http_response_code(404);
    $pageTitle = 'Item Not Available - FindItBack';
    $footerMode = 'compact';
    require 'includes/header.php';
    echo '<div class="fib-page-narrow"><div class="fib-card"><div class="fib-empty">
            <div class="fib-empty-icon">' . renderIcon('lock', '', 24) . '</div>
            <h3>Listing Not Available</h3>
            <p>This lost or found report is currently under review, closed, or no longer publicly visible.</p>
            <a href="' . BASE_URL . 'browse_items.php" class="fib-btn fib-btn-primary">Browse Live Listings</a>
          </div></div></div>';
    require 'includes/footer.php';
    exit;
}

$error = '';
$success = '';

// Check session flash messages from successful claim or additional evidence submission redirect
if (!empty($_SESSION['claim_success'])) {
    $success = $_SESSION['claim_success'];
    unset($_SESSION['claim_success']);
}

// Fetch existing claim for current user if logged in and not owner
$existingClaim = null;
$claimOpenInfoRequest = null;
$itemOpenInfoRequest = null;
$claimEditEligibility = ['editable' => false, 'reason' => ''];
if ($isLoggedIn && !$isOwner) {
    $chkClaim = $pdo->prepare(
        "SELECT id, item_id, user_id, status, message, evidence, attachment, secondary_attachment,
                photo_unavailable, alternative_evidence, admin_verification_questions,
                review_notes, evidence_requested_at, evidence_request_note, evidence_submitted_at,
                resubmitted_at, released_to, released_at, release_notes, created_at
         FROM claims
         WHERE item_id = ? AND user_id = ?
         ORDER BY CASE WHEN LOWER(status) = 'rejected' THEN 1 ELSE 0 END ASC, created_at DESC, id DESC
         LIMIT 1"
    );
    $chkClaim->execute([$id, $currentUid]);
    $existingClaim = $chkClaim->fetch(PDO::FETCH_ASSOC);

    if ($existingClaim) {
        $claimEditEligibility = canUserEditClaim($existingClaim, $item, $currentUid);
        $cInfoList = fetchEntityInfoRequests($pdo, 'claim', [(int)$existingClaim['id']])[(int)$existingClaim['id']] ?? [];
        foreach ($cInfoList as $ir) {
            if (($ir['status'] ?? '') === 'open') {
                $claimOpenInfoRequest = $ir;
                break;
            }
        }
    }
}
if ($isOwner || $isCustodianUser) {
    $iInfoList = fetchEntityInfoRequests($pdo, 'item', [(int)$item['id']])[(int)$item['id']] ?? [];
    foreach ($iInfoList as $ir) {
        if (($ir['status'] ?? '') === 'open') {
            $itemOpenInfoRequest = $ir;
            break;
        }
    }
}

// Check if item already has an active approved or completed claim reservation
$activeApprovedMap = (strtolower(trim((string)($item['type'] ?? ''))) === 'found')
    ? fetchActiveApprovedItemIds($pdo, [(int)$id])
    : [];
$itemHasApprovedClaim = !empty($activeApprovedMap[(int)$id]) || strtolower(trim((string)($item['custody_status'] ?? ''))) === 'ready_for_release';

$claimViewEligibility = $isLoggedIn
    ? canUserReportOrClaim($pdo)
    : ['eligible' => false, 'email_verified' => false, 'id_verified' => false, 'id_status' => 'pending', 'reasons' => []];
$claimAvailability = evaluateItemClaimAvailability(
    $item,
    $isLoggedIn,
    $currentUid,
    $isCustodianUser,
    $claimViewEligibility,
    $existingClaim ?: null,
    $itemHasApprovedClaim
);

$sysSettings = getSystemSettings($pdo);
$custodyOfficeName = $sysSettings['custody_office_name'] ?? 'Supreme Student Government (SSG) Office';
$custodyOfficeLocation = $sysSettings['custody_office_location'] ?? 'SSG Office, CTU Daanbantayan Campus';
$custodyOfficeHours = $sysSettings['custody_office_hours'] ?? 'Monday to Friday, 8:00 AM - 5:00 PM';
$requireClaimEvidence = ($sysSettings['require_claim_evidence'] ?? '1') === '1';

// Handle claim or supplemental evidence submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireLogin();

    $itemType = strtolower($item['type'] ?? '');
    $claimEligibility = canUserReportOrClaim($pdo);
    $isUserVerified = $claimEligibility['eligible'];
    $postAction = trim($_POST['claim_action'] ?? 'submit_claim');

    if (!validateCsrf()) {
        $error = 'Security token invalid or expired. Please submit your request again.';
    } elseif ($isCustodianUser) {
        $error = 'SSG custodians and system administrators manage custody reviews from the operational console and cannot submit personal ownership claims from a custodian/admin account.';
    } elseif (!$isUserVerified) {
        $error = implode(' ', $claimEligibility['reasons']) ?: 'Only verified CTU students and staff with verified email and institutional ID can submit ownership claims.';
    } elseif ($itemType !== 'found') {
        $error = 'Ownership claims can only be submitted for found items.';
    } elseif ($isClosedDisposition) {
        $error = 'This item has already undergone formal campus disposition and is closed for new claims or updates.';
    } elseif ($item['status'] === 'returned' || ($item['custody_status'] ?? '') === 'released') {
        $error = 'This item has already been physically released and returned to its verified owner.';
    } elseif ($item['status'] !== 'approved') {
        $error = 'This item is not currently published for ownership claims.';
    } elseif ($isOwner) {
        $error = 'You cannot submit an ownership claim for an item you logged.';
    } elseif ($postAction === 'edit_claim') {
        $postedClaimId = filter_input(INPUT_POST, 'edit_claim_id', FILTER_VALIDATE_INT) ?: (int)($existingClaim['id'] ?? 0);
        $postedTargetItemId = filter_input(INPUT_POST, 'target_item_id', FILTER_VALIDATE_INT) ?: $id;

        if ($postedTargetItemId !== (int)$id) {
            http_response_code(403);
            $error = 'Restricted action: you cannot reassign a claim to a different found item listing.';
        } elseif ($postedClaimId <= 0) {
            $error = 'Claim record could not be identified.';
        } else {
            $preAuthStmt = $pdo->prepare('SELECT * FROM claims WHERE id = ? LIMIT 1');
            $preAuthStmt->execute([$postedClaimId]);
            $preAuthClaim = $preAuthStmt->fetch(PDO::FETCH_ASSOC);

            $preAuthError = '';
            if (!$preAuthClaim) {
                $preAuthError = 'Claim record no longer exists.';
            } elseif ((int)$preAuthClaim['item_id'] !== (int)$id || (int)$preAuthClaim['user_id'] !== $currentUid) {
                http_response_code(403);
                $preAuthError = 'Access denied: you cannot edit another user\'s claim or change the target item.';
            } else {
                $preEditCheck = canUserEditClaim($preAuthClaim, $item, $currentUid);
                if (!$preEditCheck['editable']) {
                    http_response_code(403);
                    $preAuthError = $preEditCheck['reason'];
                }
            }

            if ($preAuthError !== '') {
                $error = $preAuthError;
            } else {
                $message = trim($_POST['message'] ?? '');
                $evidence = trim($_POST['evidence'] ?? '');
                $responseNote = mb_substr(trim($_POST['response_note'] ?? ''), 0, 500);
                $removeAttachment = !empty($_POST['remove_existing_attachment']) && $_POST['remove_existing_attachment'] === '1';
                $altParsed = extractAlternativeEvidenceFromPost($_POST, true);

                if ($message === '') {
                    $error = 'Please provide your explanation of ownership.';
                } elseif (
                    $requireClaimEvidence
                    && $evidence === ''
                    && !$altParsed['has_any']
                    && (empty($preAuthClaim['attachment']) || $removeAttachment)
                    && (!isset($_FILES['attachment']) || $_FILES['attachment']['error'] === UPLOAD_ERR_NO_FILE)
                ) {
                    $error = 'Please provide identifying details or alternative evidence (or attach a file) so SSG custodians can verify ownership.';
                } else {
                $newAttachmentPath = null;
                $newAttachmentFull = null;
                if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $attCheck = validateSecureUpload($_FILES['attachment'], 5 * 1024 * 1024, true);
                    if (!$attCheck['ok']) {
                        $error = $attCheck['error'];
                    } else {
                        $uploadDir = __DIR__ . '/uploads/private/claim_evidence/';
                        if (!is_dir($uploadDir)) {
                            mkdir($uploadDir, 0755, true);
                        }
                        $safeName = bin2hex(random_bytes(16)) . '.' . $attCheck['ext'];
                        $newAttachmentFull = $uploadDir . $safeName;
                        if (move_uploaded_file($_FILES['attachment']['tmp_name'], $newAttachmentFull)) {
                            $newAttachmentPath = 'uploads/private/claim_evidence/' . $safeName;
                        } else {
                            $newAttachmentFull = null;
                            $error = 'Failed to securely store supporting proof attachment.';
                        }
                    }
                }

                if ($error === '') {
                    try {
                        $pdo->beginTransaction();

                        $lockItemStmt = $pdo->prepare('SELECT * FROM items WHERE id = ? FOR UPDATE');
                        $lockItemStmt->execute([$id]);
                        $lockedItemRow = $lockItemStmt->fetch(PDO::FETCH_ASSOC);

                        $lockClaimStmt = $pdo->prepare('SELECT * FROM claims WHERE id = ? FOR UPDATE');
                        $lockClaimStmt->execute([$postedClaimId]);
                        $lockedClaim = $lockClaimStmt->fetch(PDO::FETCH_ASSOC);

                        if (!$lockedClaim) {
                            $pdo->rollBack();
                            if (!empty($newAttachmentFull) && is_file($newAttachmentFull)) @unlink($newAttachmentFull);
                            $error = 'Claim record no longer exists.';
                        } elseif ((int)$lockedClaim['item_id'] !== (int)$id || (int)$lockedClaim['user_id'] !== $currentUid) {
                            $pdo->rollBack();
                            if (!empty($newAttachmentFull) && is_file($newAttachmentFull)) @unlink($newAttachmentFull);
                            http_response_code(403);
                            $error = 'Access denied: you cannot edit another user\'s claim or change the target item.';
                        } else {
                            $lockEditCheck = canUserEditClaim($lockedClaim, $lockedItemRow ?: $item, $currentUid);
                            if (!$lockEditCheck['editable']) {
                                $pdo->rollBack();
                                if (!empty($newAttachmentFull) && is_file($newAttachmentFull)) @unlink($newAttachmentFull);
                                http_response_code(403);
                                $error = $lockEditCheck['reason'];
                            } else {
                                $curCStatus = strtolower((string)$lockedClaim['status']);
                                $wasNeedsInfo = ($curCStatus === 'needs_information' || !empty($lockedClaim['evidence_requested_at']));
                                $nextClaimStatus = ($curCStatus === 'under_verification') ? 'under_verification' : 'pending';
                                $finalAttachment = $newAttachmentPath !== null
                                    ? $newAttachmentPath
                                    : ($removeAttachment ? null : ($lockedClaim['attachment'] ?? null));

                                $prevSnap = [
                                    'message'              => (string)$lockedClaim['message'],
                                    'evidence'             => (string)($lockedClaim['evidence'] ?? ''),
                                    'attachment'           => (string)($lockedClaim['attachment'] ?? ''),
                                    'photo_unavailable'    => (int)($lockedClaim['photo_unavailable'] ?? 0),
                                    'alternative_evidence' => (string)($lockedClaim['alternative_evidence'] ?? ''),
                                ];
                                $newSnap = [
                                    'message'              => $message,
                                    'evidence'             => $evidence,
                                    'attachment'           => (string)($finalAttachment ?? ''),
                                    'photo_unavailable'    => $altParsed['photo_unavailable'],
                                    'alternative_evidence' => (string)($altParsed['json'] ?? ''),
                                ];

                                $changed = [];
                                foreach ($prevSnap as $k => $v) {
                                    if ((string)$v !== (string)$newSnap[$k]) {
                                        $changed[] = $k;
                                    }
                                }
                                $summary = ($wasNeedsInfo ? 'Resubmitted claim after information request' : 'Edited unverified claim submission')
                                    . (!empty($changed) ? ' (' . implode(', ', $changed) . ')' : '')
                                    . ($responseNote !== '' ? ' | Response: ' . $responseNote : '');

                                $updClaim = $pdo->prepare(
                                    "UPDATE claims
                                     SET message = ?,
                                         evidence = ?,
                                         attachment = ?,
                                         photo_unavailable = ?,
                                         alternative_evidence = ?,
                                         status = ?,
                                         evidence_requested_at = NULL,
                                         evidence_submitted_at = NOW(),
                                         resubmitted_at = CASE WHEN ? = 1 THEN NOW() ELSE resubmitted_at END,
                                         updated_at = NOW()
                                     WHERE id = ? AND user_id = ? AND item_id = ?"
                                );
                                $updClaim->execute([
                                    $message,
                                    $evidence !== '' ? $evidence : null,
                                    $finalAttachment,
                                    $altParsed['photo_unavailable'],
                                    $altParsed['json'],
                                    $nextClaimStatus,
                                    $wasNeedsInfo ? 1 : 0,
                                    $postedClaimId,
                                    $currentUid,
                                    $id,
                                ]);

                                recordSubmissionRevision($pdo, 'claim', $postedClaimId, $currentUid, $summary, $prevSnap, $newSnap);
                                $answeredReq = answerOpenInformationRequests($pdo, 'claim', $postedClaimId, $currentUid, $responseNote ?: 'Claim updated and resubmitted by claimant.');
                                $auditAct = ($wasNeedsInfo || $answeredReq > 0) ? 'user_resubmit_claim' : 'edit_claim_submission';
                                logAudit($pdo, $currentUid, $auditAct, 'claim', $postedClaimId, "Claimant updated claim #{$postedClaimId} for item #{$id} ({$item['title']}): {$summary}");

                                $custRecipients = $pdo->query("SELECT id FROM users WHERE role = 'ssg' AND account_status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                                if (empty($custRecipients)) {
                                    $custRecipients = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND account_status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                                }
                                $nTitle = $wasNeedsInfo ? 'Claim Resubmitted After Info Request' : 'Pending Claim Updated by Claimant';
                                $nMsg = $wasNeedsInfo
                                    ? currentUserName() . " updated and resubmitted claim #{$postedClaimId} for \"{$item['title']}\" after your information request."
                                    : currentUserName() . " edited claim #{$postedClaimId} for \"{$item['title']}\" prior to verification completion.";
                                foreach ($custRecipients as $custUid) {
                                    createNotification($pdo, (int)$custUid, $nMsg, (int)$id, 'admin/claims.php?claim_id=' . $postedClaimId, $nTitle, false);
                                }

                                $pdo->commit();

                                if (
                                    ($newAttachmentPath !== null || $removeAttachment) &&
                                    !empty($lockedClaim['attachment']) &&
                                    strpos((string)$lockedClaim['attachment'], 'uploads/private/claim_evidence/') === 0
                                ) {
                                    $oldAttFull = __DIR__ . '/' . ltrim((string)$lockedClaim['attachment'], '/');
                                    if (is_file($oldAttFull) && (empty($newAttachmentFull) || realpath($oldAttFull) !== realpath($newAttachmentFull))) {
                                        @unlink($oldAttFull);
                                    }
                                }

                                if ($wasNeedsInfo || $answeredReq > 0) {
                                    notifyAdminsByEmail($pdo, [
                                        'event_key'   => 'admin_claim_resubmitted',
                                        'entity_type' => 'claim',
                                        'entity_id'   => $postedClaimId,
                                        'subject'     => "Claim Resubmitted (#{$postedClaimId}): {$item['title']} — FindItBack",
                                        'badge'       => 'Claim Resubmission',
                                        'headline'    => 'Claimant Updated & Resubmitted Claim',
                                        'intro'       => currentUserName() . ' responded to the additional information request on claim #' . $postedClaimId . '.',
                                        'details'     => [
                                            'Claim ID' => '#' . $postedClaimId,
                                            'Item'     => '#' . $id . ' — ' . $item['title'],
                                            'Status'   => ucwords(str_replace('_', ' ', $nextClaimStatus)),
                                        ],
                                        'action_note' => $responseNote !== '' ? $responseNote : $summary,
                                        'cta_label'   => 'Review Claim Resubmission',
                                        'cta_path'    => 'admin/claims.php?claim_id=' . $postedClaimId,
                                        'dedup_key'   => '',
                                    ]);
                                }

                                $_SESSION['claim_success'] = $wasNeedsInfo
                                    ? 'Your claim has been updated and resubmitted for SSG verification review.'
                                    : 'Your ownership claim updates have been saved.';
                                header('Location: ' . BASE_URL . 'item.php?id=' . $id);
                                exit;
                            }
                        }
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        if (!empty($newAttachmentFull) && is_file($newAttachmentFull)) {
                            @unlink($newAttachmentFull);
                        }
                        error_log('Claim edit error: ' . $e->getMessage());
                        $error = 'Unable to save claim updates right now. Please try again.';
                    }
                }
            }
        }
    }
    } elseif ($postAction === 'add_evidence') {
        if (!$existingClaim || !in_array($existingClaim['status'], ['pending', 'needs_information', 'under_verification'], true)) {
            $error = 'Additional evidence can only be submitted for your active pending or under-verification claim.';
        } else {
            $extraEvidence = trim($_POST['additional_evidence'] ?? '');
            $hasNewFile = isset($_FILES['additional_attachment']) && $_FILES['additional_attachment']['error'] !== UPLOAD_ERR_NO_FILE;
            $secondaryPath = null;
            $secondaryFullPath = null;

            if ($extraEvidence === '' && !$hasNewFile) {
                $error = 'Please enter additional identifying details or attach a supporting proof file.';
            } else {
                if ($hasNewFile) {
                    $attCheck = validateSecureUpload($_FILES['additional_attachment'], 5 * 1024 * 1024, true);
                    if (!$attCheck['ok']) {
                        $error = $attCheck['error'];
                    } else {
                        $uploadDir = __DIR__ . '/uploads/private/claim_evidence/';
                        if (!is_dir($uploadDir)) {
                            mkdir($uploadDir, 0755, true);
                        }
                        $safeName = bin2hex(random_bytes(16)) . '.' . $attCheck['ext'];
                        $secondaryFullPath = $uploadDir . $safeName;
                        if (move_uploaded_file($_FILES['additional_attachment']['tmp_name'], $secondaryFullPath)) {
                            $secondaryPath = 'uploads/private/claim_evidence/' . $safeName;
                        } else {
                            $secondaryFullPath = null;
                            $error = 'Failed to securely store your additional proof attachment.';
                        }
                    }
                }

                if ($error === '') {
                    try {
                        $pdo->beginTransaction();

                        $lockStmt = $pdo->prepare("SELECT id, user_id, status, evidence, secondary_attachment FROM claims WHERE id = ? AND user_id = ? AND status IN ('pending', 'needs_information', 'under_verification') FOR UPDATE");
                        $lockStmt->execute([(int)$existingClaim['id'], $currentUid]);
                        $lockedClaim = $lockStmt->fetch(PDO::FETCH_ASSOC);

                        if (!$lockedClaim) {
                            $pdo->rollBack();
                            if (!empty($secondaryFullPath) && is_file($secondaryFullPath)) {
                                @unlink($secondaryFullPath);
                            }
                            $error = 'Your claim is no longer open for supplemental evidence.';
                        } else {
                            $oldEvidence = trim((string)($lockedClaim['evidence'] ?? ''));
                            $timestamp = date('M d, Y g:i A');
                            $appendChunk = $extraEvidence !== ''
                                ? "[Additional Evidence Submitted {$timestamp}]: " . $extraEvidence
                                : "[Additional Proof File Uploaded {$timestamp}]";
                            $combinedEvidence = $oldEvidence !== '' ? $oldEvidence . "\n\n" . $appendChunk : $appendChunk;
                            $finalSecondaryAttachment = $secondaryPath ?? ($lockedClaim['secondary_attachment'] ?? null);
                            $nextEvStatus = strtolower((string)$lockedClaim['status']) === 'needs_information' ? 'pending' : 'under_verification';

                            $updStmt = $pdo->prepare("
                                UPDATE claims
                                SET evidence = ?,
                                    secondary_attachment = ?,
                                    status = ?,
                                    evidence_requested_at = NULL,
                                    evidence_submitted_at = NOW(),
                                    resubmitted_at = NOW(),
                                    updated_at = NOW()
                                WHERE id = ? AND user_id = ? AND status IN ('pending', 'needs_information', 'under_verification')
                            ");
                            $updStmt->execute([$combinedEvidence, $finalSecondaryAttachment, $nextEvStatus, (int)$lockedClaim['id'], $currentUid]);
                            recordSubmissionRevision(
                                $pdo,
                                'claim',
                                (int)$lockedClaim['id'],
                                $currentUid,
                                'Appended supplemental ownership proof' . ($extraEvidence !== '' ? ': ' . mb_substr($extraEvidence, 0, 120) : ''),
                                ['evidence' => $oldEvidence],
                                ['evidence' => $combinedEvidence, 'secondary_attachment' => (string)($finalSecondaryAttachment ?? '')]
                            );
                            answerOpenInformationRequests($pdo, 'claim', (int)$lockedClaim['id'], $currentUid, $extraEvidence ?: 'Supplemental proof attachment uploaded.');

                            // Notify active SSG custodians (or fallback active admins if no SSG assigned yet)
                            $custRecipients = $pdo->query("SELECT id FROM users WHERE role = 'ssg' AND account_status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                            if (empty($custRecipients)) {
                                $custRecipients = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND account_status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                            }
                            foreach ($custRecipients as $custUid) {
                                createNotification(
                                    $pdo,
                                    (int)$custUid,
                                    "Claim #" . (int)$lockedClaim['id'] . " for \"" . $item['title'] . "\" has new supplemental evidence ready for SSG verification.",
                                    (int)$id,
                                    'admin/claims.php?claim_id=' . (int)$lockedClaim['id'],
                                    'Supplemental Claim Evidence Submitted',
                                    true
                                );
                            }

                            $pdo->commit();

                            if (
                                $secondaryPath !== null &&
                                !empty($lockedClaim['secondary_attachment']) &&
                                strpos((string)$lockedClaim['secondary_attachment'], 'uploads/private/claim_evidence/') === 0
                            ) {
                                $oldSecFull = __DIR__ . '/' . ltrim((string)$lockedClaim['secondary_attachment'], '/');
                                if (is_file($oldSecFull) && realpath($oldSecFull) !== realpath($secondaryFullPath)) {
                                    @unlink($oldSecFull);
                                }
                            }

                            logAudit($pdo, $currentUid, 'submit_additional_evidence', 'claim', (int)$lockedClaim['id'], "Claimant submitted supplemental evidence for claim #" . (int)$lockedClaim['id'] . " (item #{$id})");

                            $_SESSION['claim_success'] = 'Your additional ownership proof has been appended to your claim for SSG verification.';
                            header('Location: ' . BASE_URL . 'item.php?id=' . $id);
                            exit;
                        }
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        if (!empty($secondaryFullPath) && is_file($secondaryFullPath)) {
                            @unlink($secondaryFullPath);
                        }
                        error_log('Additional evidence submission error: ' . $e->getMessage());
                        $error = 'Unable to save supplemental evidence right now. Please try again.';
                    }
                }
            }
        }
    } elseif ($itemHasApprovedClaim) {
        $error = 'An approved claim is already awaiting physical collection at the SSG Office for this item.';
    } elseif ($existingClaim && in_array(strtolower((string)$existingClaim['status']), ['pending', 'needs_information', 'under_verification', 'approved', 'completed'], true)) {
        $error = strtolower((string)$existingClaim['status']) === 'completed'
            ? 'You already completed an ownership claim and physical release for this item.'
            : 'You already have an active claim submitted for this item. Use Edit Submission to update it.';
    } else {
        $message = trim($_POST['message'] ?? '');
        $evidence = trim($_POST['evidence'] ?? '');
        $altParsed = extractAlternativeEvidenceFromPost($_POST, false);

        if ($message === '') {
            $error = 'Please provide an explanation of why this item belongs to you.';
        } elseif (
            $requireClaimEvidence
            && $evidence === ''
            && !$altParsed['has_any']
            && (!isset($_FILES['attachment']) || $_FILES['attachment']['error'] === UPLOAD_ERR_NO_FILE)
        ) {
            $error = 'Please provide identifying details, alternative identifying evidence, or upload supporting proof to help SSG custodians verify your ownership.';
        } else {
            // Process optional supporting attachment (receipt, proof of purchase, photo of item prior to loss)
            $attachmentPath = null;
            $attachmentFullPath = null;
            if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
                $attCheck = validateSecureUpload($_FILES['attachment'], 5 * 1024 * 1024, true);
                if (!$attCheck['ok']) {
                    $error = $attCheck['error'];
                } else {
                    $uploadDir = __DIR__ . '/uploads/private/claim_evidence/';
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }
                    $safeName = bin2hex(random_bytes(16)) . '.' . $attCheck['ext'];
                    $attachmentFullPath = $uploadDir . $safeName;
                    if (move_uploaded_file($_FILES['attachment']['tmp_name'], $attachmentFullPath)) {
                        $attachmentPath = 'uploads/private/claim_evidence/' . $safeName;
                    } else {
                        $attachmentFullPath = null;
                        $error = 'Failed to securely store supporting proof attachment.';
                    }
                }
            }

            if ($error === '') {
                try {
                    $pdo->beginTransaction();

                    // Double check item state and existing active claim or approved pickup lock
                    $lockItemChk = $pdo->prepare('SELECT status, custody_status, disposition_status FROM items WHERE id = ? LIMIT 1 FOR UPDATE');
                    $lockItemChk->execute([$id]);
                    $lockedItemState = $lockItemChk->fetch(PDO::FETCH_ASSOC);
                    $lockCheck = $pdo->prepare("SELECT id FROM claims WHERE item_id = ? AND user_id = ? AND status IN ('pending', 'needs_information', 'under_verification', 'approved', 'completed') FOR UPDATE");
                    $lockCheck->execute([$id, $currentUid]);
                    $approvedOtherChk = $pdo->prepare("SELECT id FROM claims WHERE item_id = ? AND status IN ('approved', 'completed') LIMIT 1 FOR UPDATE");
                    $approvedOtherChk->execute([$id]);
                    if (
                        !$lockedItemState
                        || strtolower((string)($lockedItemState['status'] ?? '')) !== 'approved'
                        || strtolower((string)($lockedItemState['custody_status'] ?? '')) === 'released'
                        || isItemClosedDisposition($lockedItemState)
                    ) {
                        $pdo->rollBack();
                        if (!empty($attachmentFullPath) && is_file($attachmentFullPath)) {
                            @unlink($attachmentFullPath);
                        }
                        $error = 'This item is no longer eligible for new ownership claims.';
                    } elseif ($approvedOtherChk->fetch() || strtolower((string)($lockedItemState['custody_status'] ?? '')) === 'ready_for_release') {
                        $pdo->rollBack();
                        if (!empty($attachmentFullPath) && is_file($attachmentFullPath)) {
                            @unlink($attachmentFullPath);
                        }
                        $error = 'An approved claim is already scheduled for collection on this item.';
                    } elseif ($lockCheck->fetch()) {
                        $pdo->rollBack();
                        if (!empty($attachmentFullPath) && is_file($attachmentFullPath)) {
                            @unlink($attachmentFullPath);
                        }
                        $error = 'You already have an active claim submitted for this item.';
                    } else {
                        $stmt = $pdo->prepare(
                            'INSERT INTO claims (item_id, user_id, message, evidence, attachment, photo_unavailable, alternative_evidence, status, created_at)
                             VALUES (?, ?, ?, ?, ?, ?, ?, "pending", NOW())'
                        );
                        $stmt->execute([
                            $id,
                            $currentUid,
                            $message,
                            $evidence !== '' ? $evidence : null,
                            $attachmentPath,
                            $altParsed['photo_unavailable'],
                            $altParsed['json'],
                        ]);
                        $claimId = (int) $pdo->lastInsertId();

                        recordSubmissionRevision(
                            $pdo,
                            'claim',
                            $claimId,
                            $currentUid,
                            'Initial ownership claim submitted' . ($altParsed['photo_unavailable'] ? ' (photo unavailable — alternative evidence provided)' : ''),
                            [],
                            [
                                'message'              => $message,
                                'evidence'             => $evidence,
                                'attachment'           => (string)($attachmentPath ?? ''),
                                'photo_unavailable'    => $altParsed['photo_unavailable'],
                                'alternative_evidence' => (string)($altParsed['json'] ?? ''),
                            ]
                        );

                        // Notify active SSG custodians (never expose private claimant info to finder/public)
                        $custRecipients = $pdo->query("SELECT id FROM users WHERE role = 'ssg' AND account_status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                        if (empty($custRecipients)) {
                            $custRecipients = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND account_status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                        }
                        foreach ($custRecipients as $custUid) {
                            createNotification(
                                $pdo,
                                (int)$custUid,
                                'New ownership claim #' . $claimId . ' submitted for found item "' . $item['title'] . '" and requires SSG verification.',
                                (int) $id,
                                'admin/claims.php?claim_id=' . (int)$claimId,
                                'New Claim Requires Review',
                                true
                            );
                        }

                        // Log audit
                        logAudit($pdo, currentUserId(), 'submit_claim', 'claim', $claimId, "Submitted claim for item #{$id} ({$item['title']})");

                        $pdo->commit();

                        sendUserEventEmail($pdo, $currentUid, [
                            'event_key'   => 'claim_submitted_user',
                            'entity_type' => 'claim',
                            'entity_id'   => $claimId,
                            'subject'     => "Ownership Claim Submitted (#{$claimId}): {$item['title']} — FindItBack",
                            'badge'       => 'Claim Submitted',
                            'headline'    => 'Your Ownership Claim Was Received',
                            'intro'       => 'Your ownership claim has been queued for SSG verification against the surrendered item.',
                            'details'     => [
                                'Claim ID' => '#' . $claimId,
                                'Item'     => '#' . $id . ' — ' . $item['title'],
                                'Location' => (string)($item['location'] ?? ''),
                                'Status'   => 'Pending SSG Review',
                            ],
                            'cta_label'   => 'Track My Claims',
                            'cta_path'    => 'my_claims.php',
                            'dedup_key'   => "claim_submit_user_{$claimId}",
                        ]);

                        notifyAdminsByEmail($pdo, [
                            'event_key'   => 'admin_new_claim',
                            'entity_type' => 'claim',
                            'entity_id'   => $claimId,
                            'subject'     => "New Ownership Claim (#{$claimId}): {$item['title']} — FindItBack",
                            'badge'       => 'New Ownership Claim',
                            'headline'    => 'New Ownership Claim Submitted for Review',
                            'intro'       => currentUserName() . ' filed an ownership claim requiring verification.',
                            'details'     => [
                                'Claim ID'     => '#' . $claimId,
                                'Target Item'  => '#' . $id . ' — ' . $item['title'],
                                'Claimant'     => currentUserName(),
                                'Photo / Proof' => $attachmentPath ? 'Attachment Uploaded' : ($altParsed['photo_unavailable'] ? 'No Photo (Alternative Evidence Provided)' : 'Text Details Only'),
                            ],
                            'cta_label'   => 'Open Claim Verification Queue',
                            'cta_path'    => 'admin/claims.php?claim_id=' . $claimId,
                            'dedup_key'   => "admin_claim_new_{$claimId}",
                        ]);

                        $_SESSION['claim_success'] = 'Your ownership claim and evidence have been submitted to the SSG Office for verification.';
                        header('Location: ' . BASE_URL . 'item.php?id=' . $id);
                        exit;
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if (!empty($attachmentFullPath) && is_file($attachmentFullPath)) {
                        @unlink($attachmentFullPath);
                    }
                    $success = '';
                    error_log('Claim submission error for item #' . $id . ' by user #' . $currentUid . ': ' . $e->getMessage());
                    $error = 'An unexpected error occurred while saving your claim. Please try again.';
                }
            }
        }
    }
}

// Fetch potential matching items on campus of opposite type
$oppositeType = strtolower($item['type']) === 'lost' ? 'found' : 'lost';
$firstWord = strtok(trim($item['title']), ' ');
$keyword = ($firstWord !== false && strlen($firstWord) >= 3) ? $firstWord : $item['title'];
$matchParam = '%' . $keyword . '%';

$matchingStmt = $pdo->prepare("
    SELECT id, title, category, location, item_date, type, image
    FROM items
    WHERE id != ?
      AND status = 'approved'
      AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))
      AND LOWER(type) = ?
      AND (
          category = ?
          OR title LIKE ?
      )
    ORDER BY created_at DESC
    LIMIT 3
");
$matchingStmt->execute([$id, $oppositeType, $item['category'], $matchParam]);
$matchingItems = $matchingStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = $item['title'] . ' - FindItBack';
$footerMode = 'compact';
require 'includes/header.php';
?>

<div class="fib-page item-detail-page">

    <a href="<?= BASE_URL ?>browse_items.php" class="fib-back-link">
        <?= renderIcon('arrow-left', '', 14) ?> Back to Campus Registry
    </a>

    <!-- MAIN ITEM DETAILS CARD -->
    <div class="fib-detail-grid">

        <!-- LEFT: PHOTO & CLASSIFICATION BADGES -->
        <div class="fib-detail-media">
            <?php if (!empty($item['image'])): ?>
                <img
                    src="<?= BASE_URL . htmlspecialchars($item['image'], ENT_QUOTES, 'UTF-8') ?>"
                    alt="<?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>"
                >
            <?php else: ?>
                <div class="fib-item-thumb-empty" style="width:200px; height:200px; border-radius:var(--fib-radius-lg); border:1px solid var(--fib-border); background:var(--fib-surface);">
                    <?= renderIcon('image-placeholder', '', 48) ?>
                    <span>No Photo Attached</span>
                </div>
            <?php endif; ?>

            <div style="display:flex; gap:8px; flex-wrap:wrap; justify-content:center;">
                <span class="fib-badge fib-badge-upper <?= strtolower($item['type']) === 'lost' ? 'fib-badge-lost' : 'fib-badge-found' ?>">
                    <?= htmlspecialchars($item['type'], ENT_QUOTES, 'UTF-8') ?> Item
                </span>

                <?php
                $isReleasedOrReturned = ($item['status'] === 'returned' || strtolower(trim((string)($item['custody_status'] ?? ''))) === 'released');
                ?>
                <span class="fib-badge fib-badge-upper <?= $isReleasedOrReturned ? 'fib-badge-info' : ($item['status'] === 'approved' ? ($itemHasApprovedClaim ? 'fib-badge-info' : 'fib-badge-success') : 'fib-badge-warning') ?>">
                    <?php if ($isReleasedOrReturned): ?>
                        Returned / Released
                    <?php elseif ($item['status'] === 'approved' && strtolower((string)$item['type']) === 'found'): ?>
                        <?= $itemHasApprovedClaim ? 'Approved for Collection' : 'In SSG Custody &mdash; Available' ?>
                    <?php elseif ($item['status'] === 'needs_information'): ?>
                        Needs Information
                    <?php else: ?>
                        Status: <?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$item['status'])), ENT_QUOTES, 'UTF-8') ?>
                    <?php endif; ?>
                </span>

                <?php
                $daysElapsed = floor((time() - strtotime($item['item_date'])) / 86400);
                if ($item['status'] === 'approved' && $daysElapsed >= 60):
                ?>
                    <span class="fib-badge fib-badge-warning" title="Campus Property Retention: Unclaimed for more than 60 days">
                        <?= renderIcon('clock', '', 12) ?> 60+ Days Unclaimed
                    </span>
                <?php endif; ?>
            </div>
        </div>

        <!-- RIGHT: DETAILS & CLAIM WORKFLOW -->
        <div class="fib-detail-content">
            <div>
                <span class="fib-badge fib-badge-primary" style="margin-bottom:8px;">
                    <?= htmlspecialchars($item['category'], ENT_QUOTES, 'UTF-8') ?>
                </span>

                <h1 class="fib-page-title" style="margin-bottom:10px;">
                    <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>
                </h1>

                <div style="display:flex; flex-wrap:wrap; gap:14px; font-size:13px; color:var(--fib-muted); margin-bottom:18px; padding-bottom:14px; border-bottom:1px solid var(--fib-border);">
                    <span class="fib-item-meta-row"><?= renderIcon('location', '', 14) ?> <strong style="color:var(--fib-ink);">Location:</strong> <?= htmlspecialchars($item['location'], ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="fib-item-meta-row"><?= renderIcon('calendar', '', 14) ?> <strong style="color:var(--fib-ink);">Date:</strong> <?= date('M d, Y', strtotime($item['item_date'])) ?></span>
                    <?php
                    if ($isCustodianUser || $isOwner) {
                        $reporterLabel = $item['reporter'];
                    } elseif (($item['reporter_role'] ?? '') === 'ssg' || !empty($item['received_by'])) {
                        $reporterLabel = 'CTU SSG Office Custodian';
                    } elseif (($item['reporter_role'] ?? 'user') === 'admin') {
                        $reporterLabel = 'Campus Administrator';
                    } else {
                        $reporterLabel = 'Verified CTU ' . ucfirst($item['reporter_user_type'] ?? 'student');
                    }
                    ?>
                    <span class="fib-item-meta-row"><?= renderIcon('user', '', 14) ?> <strong style="color:var(--fib-ink);"><?= strtolower((string)$item['type']) === 'found' ? 'Logged by:' : 'Reported by:' ?></strong> <?= htmlspecialchars($reporterLabel, ENT_QUOTES, 'UTF-8') ?></span>
                </div>

                <div>
                    <h2 style="margin:0 0 6px; font-size:13px; font-weight:700; color:var(--fib-muted); text-transform:uppercase; letter-spacing:0.5px;">
                        Item Description
                    </h2>
                    <p style="margin:0; font-size:14px; line-height:1.65; color:var(--fib-text); white-space:pre-line;">
                        <?= htmlspecialchars($item['description'], ENT_QUOTES, 'UTF-8') ?>
                    </p>
                    <?= renderAlternativeEvidenceHtml($item['alternative_evidence'] ?? null, !empty($item['photo_unavailable']), $isOwner || $isCustodianUser) ?>
                </div>

                <?php if ($error): ?>
                    <div class="fib-alert fib-alert-danger" style="margin-top:16px;" role="alert">
                        <div class="fib-alert-body">
                            <?= renderIcon('alert', '', 16) ?>
                            <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($success): ?>
                    <div class="fib-alert fib-alert-success" style="margin-top:16px;" role="status">
                        <div class="fib-alert-body" style="justify-content:space-between; align-items:center; flex-wrap:wrap; width:100%;">
                            <div style="display:flex; align-items:flex-start; gap:10px; flex:1; min-width:220px;">
                                <?= renderIcon('check', '', 16) ?>
                                <div>
                                    <strong style="display:block;"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></strong>
                                    <span style="font-size:12.5px; display:block; margin-top:2px;">Track reviewer updates and verification progress in My Claims.</span>
                                </div>
                            </div>
                            <a href="<?= BASE_URL ?>my_claims.php" class="fib-btn fib-btn-success fib-btn-xs">
                                Go to My Claims <?= renderIcon('arrow-right', '', 12) ?>
                            </a>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <!-- CLAIM / INTERACTION AREA -->
            <div style="padding-top:18px; border-top:1px solid var(--fib-border);">

                <?php if (strtolower($item['type']) === 'lost'): ?>
                    <?php if ($isOwner && in_array($item['status'], ['pending', 'needs_information'], true)): ?>
                        <div class="fib-alert <?= $item['status'] === 'needs_information' ? 'fib-alert-warning' : 'fib-alert-info' ?>" style="display:block; margin-bottom:12px;">
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:6px;">
                                <strong style="font-size:14px; display:inline-flex; align-items:center; gap:6px;">
                                    <?= renderIcon('alert', '', 16) ?>
                                    <?= $item['status'] === 'needs_information' ? 'Action Required &mdash; Additional Information Requested' : 'Your Lost Report Is Pending Review' ?>
                                </strong>
                                <a href="<?= BASE_URL ?>report.php?edit_id=<?= (int)$item['id'] ?>" class="fib-btn <?= $item['status'] === 'needs_information' ? 'fib-btn-warning' : 'fib-btn-primary' ?> fib-btn-xs">
                                    Edit Submission <?= renderIcon('arrow-right', '', 12) ?>
                                </a>
                            </div>
                            <?php if ($itemOpenInfoRequest): ?>
                                <p style="margin:0 0 6px; font-size:12.5px;">
                                    <strong>Reviewer Request (<?= date('M d, Y', strtotime($itemOpenInfoRequest['created_at'])) ?>):</strong>
                                    <?= nl2br(htmlspecialchars($itemOpenInfoRequest['message'], ENT_QUOTES, 'UTF-8')) ?>
                                </p>
                            <?php elseif (!empty($item['info_request_note'])): ?>
                                <p style="margin:0 0 6px; font-size:12.5px;">
                                    <strong>Reviewer Request:</strong> <?= nl2br(htmlspecialchars((string)$item['info_request_note'], ENT_QUOTES, 'UTF-8')) ?>
                                </p>
                            <?php else: ?>
                                <p style="margin:0; font-size:12.5px;">You can still refine descriptions, identifying details, or upload a photo before an administrator finalizes review.</p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="fib-subpanel">
                        <div style="display:flex; align-items:flex-start; gap:10px;">
                            <span style="color:var(--fib-primary); margin-top:2px;"><?= renderIcon('info', '', 18) ?></span>
                            <div>
                                <h3 style="margin:0 0 4px; font-size:14.5px; font-weight:700; color:var(--fib-ink);">Lost Belonging Notice</h3>
                                <p style="margin:0 0 10px; font-size:13px; color:var(--fib-text); line-height:1.5;">
                                    This listing is a lost report submitted by an owner searching for their property. If you found this belonging, please surrender it physically to the <strong><?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?></strong> so authorized SSG personnel can log intake and coordinate verification.
                                </p>
                                <?php if ($isCustodianUser): ?>
                                    <a href="<?= BASE_URL ?>admin/receive_item.php" class="fib-btn fib-btn-primary fib-btn-sm">
                                        <?= renderIcon('plus', '', 13) ?> Record Surrendered Found Item
                                    </a>
                                <?php else: ?>
                                    <a href="<?= BASE_URL ?>help.php#pickup" class="fib-btn fib-btn-soft fib-btn-sm">
                                        SSG Surrender Guidelines <?= renderIcon('arrow-right', '', 13) ?>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                <?php elseif ($item['status'] === 'returned' || strtolower(trim((string)($item['custody_status'] ?? ''))) === 'released'): ?>
                    <div class="fib-alert fib-alert-info" style="margin-bottom:0;">
                        <div class="fib-alert-body">
                            <?= renderIcon('check', '', 18) ?>
                            <div>
                                <strong style="display:block; margin-bottom:2px;">Item Returned to Owner</strong>
                                <span>This found item case is officially closed. Property ownership was verified and released.</span>
                            </div>
                        </div>
                    </div>

                <?php elseif ($isClosedDisposition): ?>
                    <div class="fib-subpanel">
                        <div style="display:flex; align-items:flex-start; gap:10px;">
                            <span style="color:var(--fib-muted); margin-top:2px;"><?= renderIcon('lock', '', 18) ?></span>
                            <div>
                                <strong style="display:block; color:var(--fib-ink); margin-bottom:2px;">Closed via Formal Campus Disposition</strong>
                                <p style="margin:0; font-size:13px; color:var(--fib-muted);">
                                    This custody record has undergone formal campus disposition (<?= htmlspecialchars(str_replace('_', ' ', (string)$item['disposition_status']), ENT_QUOTES, 'UTF-8') ?>) and is closed for claims.
                                </p>
                            </div>
                        </div>
                    </div>

                <?php elseif ($item['status'] !== 'approved'): ?>
                    <div class="fib-alert fib-alert-warning" style="margin-bottom:0;">
                        <div class="fib-alert-body">
                            <?= renderIcon('clock', '', 18) ?>
                            <div>
                                <strong style="display:block; margin-bottom:2px;">Listing Not Open for Claims</strong>
                                <span>This report is currently <?= htmlspecialchars(ucfirst($item['status']), ENT_QUOTES, 'UTF-8') ?> and not open for public ownership claims.</span>
                            </div>
                        </div>
                    </div>

                <?php elseif ($isOwner): ?>
                    <?php
                    $ownerClaimStmt = $pdo->prepare('SELECT id, status, created_at FROM claims WHERE item_id = ? ORDER BY created_at DESC');
                    $ownerClaimStmt->execute([$id]);
                    $ownerClaims = $ownerClaimStmt->fetchAll(PDO::FETCH_ASSOC);
                    ?>
                    <div class="fib-subpanel" style="display:flex; flex-direction:column; gap:12px;">
                        <div style="display:flex; align-items:flex-start; gap:10px;">
                            <span style="color:var(--fib-primary); margin-top:2px;"><?= renderIcon('user', '', 18) ?></span>
                            <div>
                                <strong style="display:block; color:var(--fib-ink); margin-bottom:3px;">You Submitted This Found Item Report</strong>
                                <p style="margin:0 0 10px; font-size:13px; color:var(--fib-text);">
                                    Submitting parties cannot claim their own found reports. Campus administrators verify incoming claimant evidence.
                                </p>
                                <a href="<?= BASE_URL ?>my_reports.php" class="fib-btn fib-btn-soft fib-btn-sm">
                                    Manage in My Reports <?= renderIcon('arrow-right', '', 12) ?>
                                </a>
                            </div>
                        </div>

                        <?php if (!empty($ownerClaims)): ?>
                            <div style="background:var(--fib-surface); border:1px solid var(--fib-border); border-radius:var(--fib-radius-md); padding:12px;">
                                <strong style="display:block; font-size:11.5px; color:var(--fib-ink); text-transform:uppercase; letter-spacing:0.4px; margin-bottom:8px;">
                                    Claim Activity Summary (<?= count($ownerClaims) ?>)
                                </strong>
                                <div class="fib-form-stack" style="gap:6px;">
                                    <?php foreach ($ownerClaims as $oc): ?>
                                        <div style="display:flex; justify-content:space-between; align-items:center; font-size:12px; padding:6px 10px; background:var(--fib-surface-subtle); border-radius:var(--fib-radius-sm);">
                                            <span>Claim #<?= (int)$oc['id'] ?> &middot; <?= date('M d, Y g:i A', strtotime($oc['created_at'])) ?></span>
                                            <span class="fib-badge fib-badge-primary fib-badge-upper"><?= htmlspecialchars($oc['status'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <span class="fib-help" style="margin-top:8px;">Confidential claimant identities and evidence are restricted to campus administrators.</span>
                            </div>
                        <?php endif; ?>
                    </div>

                <?php elseif (!$isLoggedIn): ?>
                    <div class="fib-subpanel" style="text-align:center; padding:20px;">
                        <h3 style="margin:0 0 6px; font-size:15.5px; font-weight:700; color:var(--fib-ink);">Is this your belonging?</h3>
                        <p style="margin:0 auto 14px; font-size:13px; color:var(--fib-muted); max-width:420px;">
                            Sign in with your verified CTU FindItBack account to submit an ownership claim with confidential proof.
                        </p>
                        <a href="<?= BASE_URL ?>login.php" class="fib-btn fib-btn-primary">
                            Sign In to Claim Item <?= renderIcon('arrow-right', '', 14) ?>
                        </a>
                    </div>

                <?php elseif ($isCustodianUser): ?>
                    <div class="fib-alert fib-alert-success" style="margin-bottom:0;">
                        <div class="fib-alert-body">
                            <?= renderIcon('shield', '', 18) ?>
                            <div>
                                <strong style="display:block; margin-bottom:4px;"><?= isSsg() ? 'SSG Custodian Console View' : 'Administrator Oversight View' ?></strong>
                                <p style="margin:0 0 10px; font-size:13px;">Inspect confidential verification clues, manage submitted claims, edit inventory records, or generate official receipts from the custody console.</p>
                                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                                    <?php if (strtolower((string)$item['type']) === 'found'): ?>
                                        <a href="<?= BASE_URL ?>admin/claims.php?item_id=<?= (int)$item['id'] ?>" class="fib-btn fib-btn-success fib-btn-sm">
                                            Open Claim Verification <?= renderIcon('arrow-right', '', 13) ?>
                                        </a>
                                        <?php if ($item['status'] !== 'returned' && strtolower((string)($item['custody_status'] ?? '')) !== 'released' && !in_array((string)($item['disposition_status'] ?? ''), ['archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'], true)): ?>
                                            <a href="<?= BASE_URL ?>admin/receive_item.php?edit_id=<?= (int)$item['id'] ?>" class="fib-btn fib-btn-outline fib-btn-sm">
                                                Edit Inventory Record
                                            </a>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                <?php elseif ($existingClaim && in_array($existingClaim['status'], ['pending', 'needs_information', 'under_verification'], true)): ?>
                    <?php
                    $isNeedsInfo = $existingClaim['status'] === 'needs_information';
                    $isUnderVerif = $existingClaim['status'] === 'under_verification';
                    $expandClaimEdit = $isNeedsInfo || (isset($_GET['edit_claim']) && $_GET['edit_claim'] === '1') || (($_POST['claim_action'] ?? '') === 'edit_claim');
                    $claimAltData = parseAlternativeEvidence($existingClaim['alternative_evidence'] ?? null);
                    ?>
                    <div id="submit-additional-evidence" class="fib-alert <?= $isUnderVerif ? 'fib-alert-info' : 'fib-alert-warning' ?>" style="display:block; margin-bottom:0;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
                            <strong style="font-size:14.5px; display:inline-flex; align-items:center; gap:6px;">
                                <?= renderIcon($isNeedsInfo ? 'alert' : 'clock', '', 16) ?>
                                <?= $isNeedsInfo ? 'Action Required &mdash; Additional Claim Information Requested' : ($isUnderVerif ? 'Claim Under SSG Verification' : 'Your Claim is Awaiting SSG Review') ?>
                            </strong>
                            <span class="fib-badge <?= $isUnderVerif ? 'fib-badge-info' : 'fib-badge-warning' ?> fib-badge-upper">
                                <?php
                                if ($isNeedsInfo) {
                                    echo 'Needs Information';
                                } elseif (!empty($existingClaim['evidence_requested_at'])) {
                                    echo 'Proof Requested';
                                } elseif ($isUnderVerif) {
                                    echo 'Under Verification';
                                } else {
                                    echo 'Pending Review';
                                }
                                ?>
                            </span>
                        </div>

                        <?php if ($isNeedsInfo && ($claimOpenInfoRequest || !empty($existingClaim['evidence_request_note']) || !empty($existingClaim['admin_verification_questions']))): ?>
                            <div style="background:var(--fib-surface); border:1px solid var(--fib-warning-border); border-radius:var(--fib-radius-md); padding:12px 14px; margin-bottom:12px; color:var(--fib-ink); font-size:12.5px;">
                                <strong style="color:var(--fib-warning-text); display:block; margin-bottom:4px;">
                                    SSG / Administrator Information Request<?= $claimOpenInfoRequest ? ' (' . date('M d, Y · g:i A', strtotime($claimOpenInfoRequest['created_at'])) . ')' : '' ?>:
                                </strong>
                                <?php if ($claimOpenInfoRequest): ?>
                                    <p style="margin:0 0 6px;"><strong>Reason:</strong> <?= htmlspecialchars($claimOpenInfoRequest['reason_category'] ?? 'Additional Details Needed', ENT_QUOTES, 'UTF-8') ?></p>
                                    <p style="margin:0 0 6px;"><?= nl2br(htmlspecialchars($claimOpenInfoRequest['message'], ENT_QUOTES, 'UTF-8')) ?></p>
                                    <?php if (!empty($claimOpenInfoRequest['specific_fields_needed'])): ?>
                                        <p style="margin:0 0 6px;"><strong>Specific Details Needed:</strong> <?= htmlspecialchars($claimOpenInfoRequest['specific_fields_needed'], ENT_QUOTES, 'UTF-8') ?></p>
                                    <?php endif; ?>
                                <?php elseif (!empty($existingClaim['evidence_request_note'])): ?>
                                    <p style="margin:0 0 6px;"><?= nl2br(htmlspecialchars((string)$existingClaim['evidence_request_note'], ENT_QUOTES, 'UTF-8')) ?></p>
                                <?php endif; ?>
                                <?php if (!empty($existingClaim['admin_verification_questions'])): ?>
                                    <p style="margin:4px 0 0;"><strong>Verification Questions:</strong><br><?= nl2br(htmlspecialchars((string)$existingClaim['admin_verification_questions'], ENT_QUOTES, 'UTF-8')) ?></p>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <p style="margin:0 0 10px; font-size:13px;">
                            Submitted on <strong><?= date('M d, Y · g:i A', strtotime($existingClaim['created_at'])) ?></strong>. SSG custody personnel check your ownership details against the physical item.
                        </p>
                        <div style="background:var(--fib-surface); border-radius:var(--fib-radius-md); padding:12px 14px; border:1px solid var(--fib-border); font-size:12.5px; color:var(--fib-text); margin-bottom:12px;">
                            <strong style="color:var(--fib-ink);">Your Submitted Explanation:</strong>
                            <p style="margin:4px 0 8px;"><?= nl2br(htmlspecialchars($existingClaim['message'], ENT_QUOTES, 'UTF-8')) ?></p>
                            <?php if (!empty($existingClaim['evidence'])): ?>
                                <strong style="color:var(--fib-ink);">Submitted Ownership Proof:</strong>
                                <p style="margin:4px 0 6px;"><?= nl2br(htmlspecialchars($existingClaim['evidence'], ENT_QUOTES, 'UTF-8')) ?></p>
                            <?php endif; ?>
                            <?= renderAlternativeEvidenceHtml($existingClaim['alternative_evidence'] ?? null, !empty($existingClaim['photo_unavailable']), true) ?>
                            <?php if (!empty($existingClaim['attachment']) || !empty($existingClaim['secondary_attachment'])): ?>
                                <div style="display:flex; gap:8px; flex-wrap:wrap; margin-top:8px;">
                                    <?php if (!empty($existingClaim['attachment'])): ?>
                                        <a href="<?= BASE_URL ?>serve_file.php?type=claim_evidence&file=<?= urlencode(basename($existingClaim['attachment'])) ?>" target="_blank" class="fib-btn fib-btn-soft fib-btn-xs">
                                            Initial Attachment <?= renderIcon('arrow-up-right', '', 11) ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php if (!empty($existingClaim['secondary_attachment'])): ?>
                                        <a href="<?= BASE_URL ?>serve_file.php?type=claim_evidence&file=<?= urlencode(basename($existingClaim['secondary_attachment'])) ?>" target="_blank" class="fib-btn fib-btn-outline fib-btn-xs">
                                            Additional Attachment <?= renderIcon('arrow-up-right', '', 11) ?>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if ($claimEditEligibility['editable']): ?>
                            <?php $footerMode = 'none'; ?>
                            <details id="edit-claim-form" class="fib-details-box" style="margin-bottom:12px; background:var(--fib-surface); border:1px solid var(--fib-border); border-radius:var(--fib-radius-md); padding:10px 14px;" <?= $expandClaimEdit ? 'open' : '' ?>>
                                <summary class="fib-btn fib-btn-primary fib-btn-xs" style="list-style:none; display:inline-flex; align-items:center; gap:6px; cursor:pointer;">
                                    Edit Submission <?= $isNeedsInfo ? '&amp; Respond to Info Request' : '' ?>
                                </summary>
                                <form method="POST" action="item.php?id=<?= (int)$item['id'] ?>" enctype="multipart/form-data" class="fib-form-stack" style="margin-top:14px;">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="claim_action" value="edit_claim">
                                    <input type="hidden" name="edit_claim_id" value="<?= (int)$existingClaim['id'] ?>">
                                    <input type="hidden" name="target_item_id" value="<?= (int)$item['id'] ?>">

                                    <div>
                                        <label for="edit_claim_message" class="fib-label">Ownership Explanation <span class="fib-req">*</span></label>
                                        <textarea id="edit_claim_message" name="message" rows="2" required class="fib-textarea"><?= htmlspecialchars($_POST['message'] ?? $existingClaim['message'], ENT_QUOTES, 'UTF-8') ?></textarea>
                                    </div>

                                    <div>
                                        <label for="edit_claim_evidence" class="fib-label">Confidential Identifying Details</label>
                                        <textarea id="edit_claim_evidence" name="evidence" rows="2" class="fib-textarea" placeholder="Serial numbers, scratches, contents, receipts..."><?= htmlspecialchars($_POST['evidence'] ?? (string)($existingClaim['evidence'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                                    </div>

                                    <div>
                                        <label for="edit_claim_attachment" class="fib-label">Replace Supporting Proof File <span style="font-weight:400; color:var(--fib-muted);">(Optional, Max 5MB)</span></label>
                                        <input type="file" id="edit_claim_attachment" name="attachment" accept="image/jpeg,image/png,image/webp,application/pdf" class="fib-file-input">
                                        <?php if (!empty($existingClaim['attachment'])): ?>
                                            <label style="display:flex; align-items:center; gap:6px; font-size:12px; color:var(--fib-danger-text); margin-top:6px; cursor:pointer;">
                                                <input type="checkbox" name="remove_existing_attachment" value="1">
                                                <span>Remove existing supporting attachment</span>
                                            </label>
                                        <?php endif; ?>
                                    </div>

                                    <?= renderAlternativeEvidenceFormBlock(
                                        $claimAltData,
                                        !empty($existingClaim['photo_unavailable']),
                                        true,
                                        $existingClaim['admin_verification_questions'] ?? ($claimOpenInfoRequest['verification_questions'] ?? null),
                                        'edit_claim_alt'
                                    ) ?>

                                    <div>
                                        <label for="edit_claim_response_note" class="fib-label">Response Summary for Reviewer <span style="font-weight:400; color:var(--fib-muted);">(Optional)</span></label>
                                        <input type="text" id="edit_claim_response_note" name="response_note" maxlength="500" class="fib-input" placeholder="e.g. Added serial number details and answered verification questions.">
                                    </div>

                                    <div>
                                        <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                                            <?= $isNeedsInfo ? 'Save &amp; Resubmit Claim for Review' : 'Save Claim Updates' ?> <?= renderIcon('arrow-right', '', 13) ?>
                                        </button>
                                    </div>
                                </form>
                            </details>
                        <?php endif; ?>

                        <?php if (!$isNeedsInfo && !empty($existingClaim['evidence_requested_at'])): ?>
                            <?php $footerMode = 'none'; ?>
                            <div style="background:var(--fib-surface); border:1px solid var(--fib-warning-border); border-radius:var(--fib-radius-md); padding:14px; margin-bottom:12px; color:var(--fib-ink);">
                                <strong style="color:var(--fib-warning-text); font-size:13px; display:block; margin-bottom:4px;">SSG Requested Supplemental Evidence:</strong>
                                <p style="margin:0 0 10px; font-size:12.5px; color:var(--fib-text);"><?= nl2br(htmlspecialchars((string)($existingClaim['evidence_request_note'] ?? 'Please provide clearer proof of ownership.'), ENT_QUOTES, 'UTF-8')) ?></p>

                                <form method="POST" action="item.php?id=<?= (int)$item['id'] ?>" enctype="multipart/form-data" class="fib-form-stack">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="claim_action" value="add_evidence">
                                    <div>
                                        <label for="additional_evidence" class="fib-label">Additional Proof Details</label>
                                        <textarea id="additional_evidence" name="additional_evidence" rows="3" maxlength="800" class="fib-textarea" placeholder="Add serial numbers, receipts, or clarifying ownership details..."></textarea>
                                    </div>
                                    <div>
                                        <label for="additional_attachment" class="fib-label">Additional Proof Attachment (Optional, Max 5MB)</label>
                                        <input type="file" id="additional_attachment" name="additional_attachment" accept="image/jpeg,image/png,image/webp,application/pdf" class="fib-file-input">
                                    </div>
                                    <div>
                                        <button type="submit" class="fib-btn fib-btn-warning fib-btn-sm">
                                            Submit Supplemental Evidence <?= renderIcon('arrow-right', '', 13) ?>
                                        </button>
                                    </div>
                                </form>
                            </div>
                        <?php endif; ?>

                        <a href="<?= BASE_URL ?>my_claims.php" style="font-weight:700; font-size:12.5px; text-decoration:underline;">
                            Track All My Claims
                        </a>
                    </div>

                <?php elseif ($existingClaim && $existingClaim['status'] === 'approved'): ?>
                    <div class="fib-alert fib-alert-success" style="display:block; margin-bottom:0;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                            <strong style="font-size:14.5px; display:inline-flex; align-items:center; gap:6px;">
                                <?= renderIcon('check', '', 16) ?> Claim Approved &mdash; Ready for Physical Collection
                            </strong>
                            <span class="fib-badge fib-badge-success fib-badge-upper">Ready for Collection</span>
                        </div>
                        <p style="margin:0 0 10px; font-size:13px;">
                            Your ownership claim has been verified by SSG personnel. Visit the <strong><?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?></strong> (<?= htmlspecialchars($custodyOfficeLocation, ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($custodyOfficeHours, ENT_QUOTES, 'UTF-8') ?>) with your valid CTU ID to complete physical release.
                        </p>
                        <?php if (!empty($existingClaim['review_notes'])): ?>
                            <div style="background:var(--fib-surface); border-radius:var(--fib-radius-md); padding:10px 12px; border:1px solid var(--fib-success-border); color:var(--fib-text); font-size:12.5px; margin-bottom:10px;">
                                <strong>SSG Pickup Instructions:</strong>
                                <p style="margin:4px 0 0;"><?= nl2br(htmlspecialchars($existingClaim['review_notes'], ENT_QUOTES, 'UTF-8')) ?></p>
                            </div>
                        <?php endif; ?>
                        <a href="<?= BASE_URL ?>my_claims.php" style="font-weight:700; font-size:12.5px; text-decoration:underline;">View in My Claims</a>
                    </div>

                <?php elseif ($existingClaim && $existingClaim['status'] === 'completed'): ?>
                    <div class="fib-alert fib-alert-info" style="margin-bottom:0;">
                        <div class="fib-alert-body">
                            <?= renderIcon('check', '', 18) ?>
                            <div>
                                <strong style="display:block; margin-bottom:2px;">Physical Release Completed</strong>
                                <span>
                                    Handover recorded<?= !empty($existingClaim['released_at']) ? ' on ' . date('M d, Y g:i A', strtotime($existingClaim['released_at'])) : '' ?><?= !empty($existingClaim['released_to']) ? ' to ' . htmlspecialchars($existingClaim['released_to'], ENT_QUOTES, 'UTF-8') : '' ?>.
                                </span>
                            </div>
                        </div>
                    </div>

                <?php elseif ($claimAvailability['reason_code'] === 'item_reserved'): ?>
                    <div class="fib-subpanel">
                        <div style="display:flex; align-items:flex-start; gap:10px;">
                            <span style="color:var(--fib-info-text); margin-top:2px;"><?= renderIcon('clock', '', 18) ?></span>
                            <div>
                                <strong style="display:block; color:var(--fib-ink); margin-bottom:2px;">Approved Claim Awaiting Physical Collection</strong>
                                <p style="margin:0; font-size:13px; color:var(--fib-muted);">
                                    SSG personnel have already approved an ownership claim for this item and scheduled pickup at the <?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?>. New claims are temporarily paused while physical collection completes.
                                </p>
                            </div>
                        </div>
                    </div>

                <?php elseif ($claimAvailability['reason_code'] === 'user_unverified'): ?>
                    <div class="fib-alert fib-alert-warning" style="display:block; margin-bottom:0;">
                        <div style="display:flex; align-items:center; gap:8px; margin-bottom:6px;">
                            <?= renderIcon('lock', '', 17) ?>
                            <strong style="font-size:14.5px;">Account Verification Required Before Claiming</strong>
                        </div>
                        <p style="margin:0 0 10px; font-size:13px;">
                            Submitting a claim requires both a <strong>verified personal email</strong> and an <strong>administrator-approved institutional ID</strong>.
                        </p>
                        <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px;">
                            <span class="fib-badge <?= $claimViewEligibility['email_verified'] ? 'fib-badge-success' : 'fib-badge-danger' ?>">
                                Email: <?= $claimViewEligibility['email_verified'] ? 'Verified' : 'Unverified' ?>
                            </span>
                            <span class="fib-badge <?= $claimViewEligibility['id_verified'] ? 'fib-badge-success' : 'fib-badge-warning' ?>">
                                Institutional ID: <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $claimViewEligibility['id_status'])), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>
                        <a href="<?= BASE_URL ?>profile.php" class="fib-btn fib-btn-warning fib-btn-sm">
                            Complete Verification in Profile <?= renderIcon('arrow-right', '', 13) ?>
                        </a>
                    </div>

                <?php elseif ($claimAvailability['can_request_claim']): ?>
                    <?php if ($existingClaim && strtolower((string)$existingClaim['status']) === 'rejected'): ?>
                        <div class="fib-alert fib-alert-danger" style="display:block; margin-bottom:14px;">
                            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:6px;">
                                <strong style="font-size:13.5px; display:inline-flex; align-items:center; gap:6px;">
                                    <?= renderIcon('clear', '', 15) ?> Previous Claim Was Not Approved
                                </strong>
                                <span class="fib-badge fib-badge-danger fib-badge-upper">Not Approved</span>
                            </div>
                            <p style="margin:0 0 8px; font-size:12.5px;">
                                Your prior claim on <?= date('M d, Y', strtotime($existingClaim['created_at'])) ?> did not provide sufficient verification. If you have stronger identifying evidence, you may submit a revised claim below.
                            </p>
                            <?php if (!empty($existingClaim['review_notes'])): ?>
                                <div style="background:var(--fib-surface); border-radius:var(--fib-radius-sm); padding:8px 10px; border:1px solid var(--fib-danger-border); color:var(--fib-text); font-size:12px;">
                                    <strong>Administrator Feedback:</strong> <?= nl2br(htmlspecialchars($existingClaim['review_notes'], ENT_QUOTES, 'UTF-8')) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php
                    $footerMode = 'none';
                    $openClaimForm = (($_GET['request_claim'] ?? '') === '1')
                        || ($_SERVER['REQUEST_METHOD'] === 'POST' && trim($_POST['claim_action'] ?? 'submit_claim') === 'submit_claim' && $error !== '');
                    ?>
                    <div class="fib-subpanel" id="claim-request-launcher" style="display:flex; flex-direction:column; gap:10px; border-color:var(--fib-primary-border); background:var(--fib-primary-soft);">
                        <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
                            <div>
                                <h3 style="margin:0 0 3px; font-size:15.5px; font-weight:700; color:var(--fib-ink);">
                                    <?= ($existingClaim && strtolower((string)$existingClaim['status']) === 'rejected') ? 'Submit a Revised Ownership Claim' : 'Recognize This Found Item?' ?>
                                </h3>
                                <p style="margin:0; font-size:12.5px; color:var(--fib-text);">
                                    Request an ownership claim and submit identifying details for confidential SSG verification.
                                </p>
                            </div>
                            <button
                                type="button"
                                id="requestClaimBtn"
                                class="fib-btn fib-btn-primary"
                                aria-expanded="<?= $openClaimForm ? 'true' : 'false' ?>"
                                aria-controls="claim-request-panel"
                            >
                                <?= renderIcon('check', '', 15) ?> Request Claim
                            </button>
                        </div>
                        <noscript>
                            <?php if (!$openClaimForm): ?>
                                <a href="<?= BASE_URL ?>item.php?id=<?= (int)$item['id'] ?>&amp;request_claim=1#claim-request-panel" class="fib-btn fib-btn-primary fib-btn-sm">
                                    Open Claim Form <?= renderIcon('arrow-right', '', 13) ?>
                                </a>
                            <?php endif; ?>
                        </noscript>
                    </div>

                    <div id="claim-request-panel" class="fib-subpanel" style="margin-top:12px;<?= $openClaimForm ? '' : ' display:none;' ?>">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; margin-bottom:12px;">
                            <div>
                                <h3 style="margin:0 0 3px; font-size:15.5px; font-weight:700; color:var(--fib-ink);">Claim This Item</h3>
                                <p style="margin:0; font-size:12.5px; color:var(--fib-muted);">Explain why you believe this item belongs to you and provide supporting proof or alternative identifying details.</p>
                            </div>
                            <button type="button" id="cancelClaimBtn" class="fib-btn fib-btn-outline fib-btn-xs">
                                Cancel
                            </button>
                        </div>

                        <form
                            id="claimRequestForm"
                            method="POST"
                            action="item.php?id=<?= (int)$item['id'] ?>#claim-request-panel"
                            enctype="multipart/form-data"
                            class="fib-form-stack"
                            data-require-evidence="<?= $requireClaimEvidence ? '1' : '0' ?>"
                            data-confirm-message="Submit this ownership claim for SSG verification?"
                        >
                            <?= csrfField() ?>
                            <input type="hidden" name="claim_action" value="submit_claim">

                            <div>
                                <label for="message" class="fib-label">
                                    Ownership Explanation <span class="fib-req">*</span>
                                </label>
                                <textarea
                                    id="message"
                                    name="message"
                                    rows="3"
                                    required
                                    class="fib-textarea"
                                    placeholder="Explain why you believe this item belongs to you, including when and where you lost it..."
                                ><?= htmlspecialchars($_POST['message'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                            </div>

                            <div>
                                <label for="evidence" class="fib-label" style="display:inline-flex; align-items:center; gap:5px;">
                                    <?= renderIcon('lock', '', 13) ?> Confidential Identifying Details <?= $requireClaimEvidence ? '<span class="fib-req">*</span> <span style="font-weight:400; color:var(--fib-muted);">(or provide Attachment / Alternative Evidence below)</span>' : '<span style="font-weight:400; color:var(--fib-muted);">(Optional)</span>' ?>
                                </label>
                                <textarea
                                    id="evidence"
                                    name="evidence"
                                    rows="2"
                                    class="fib-textarea"
                                    placeholder="Serial numbers, unique scratches, inside contents, receipts, or lock-screen details..."
                                ><?= htmlspecialchars($_POST['evidence'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                                <span class="fib-help">Strictly confidential: visible only to authorized SSG custodians and system administrators.</span>
                            </div>

                            <div>
                                <label for="attachment" class="fib-label">
                                    Supporting Proof Attachment <span style="font-weight:400; color:var(--fib-muted);">(Optional, Max 5MB)</span>
                                </label>
                                <input
                                    type="file"
                                    id="attachment"
                                    name="attachment"
                                    accept="image/jpeg,image/png,image/webp,application/pdf"
                                    class="fib-file-input"
                                >
                                <span class="fib-help">Upload purchase receipt, warranty card, or prior item photo (protected private storage).</span>
                            </div>

                            <?php
                            $draftClaimAlt = extractAlternativeEvidenceFromPost($_POST, false);
                            echo renderAlternativeEvidenceFormBlock($draftClaimAlt['data'], $draftClaimAlt['photo_unavailable'] === 1, false, null, 'new_claim_alt');
                            ?>

                            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                                <button
                                    type="submit"
                                    class="fib-btn fib-btn-primary"
                                    style="flex:1;"
                                >
                                    Submit Ownership Claim <?= renderIcon('arrow-right', '', 14) ?>
                                </button>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>

            </div>
        </div>

    </div>

    <!-- POSSIBLE MATCHING LISTINGS -->
    <?php if (!empty($matchingItems)): ?>
        <div style="margin-top:28px;">
            <div class="fib-section-head">
                <div>
                    <span class="fib-eyebrow">Related Campus Listings</span>
                    <h2>Possible Matching <?= ucfirst($oppositeType) ?> Items</h2>
                </div>
                <a href="<?= BASE_URL ?>browse_items.php?type=<?= urlencode($oppositeType) ?>&amp;category=<?= urlencode($item['category']) ?>" class="fib-btn fib-btn-outline fib-btn-sm">
                    View All <?= ucfirst($oppositeType) ?> <?= renderIcon('arrow-right', '', 13) ?>
                </a>
            </div>

            <div class="fib-item-grid">
                <?php foreach ($matchingItems as $match): ?>
                    <article class="fib-card" style="display:flex; flex-direction:column; justify-content:space-between;">
                        <div class="fib-card-body">
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:8px;">
                                <span class="fib-badge fib-badge-upper <?= strtolower($match['type']) === 'lost' ? 'fib-badge-lost' : 'fib-badge-found' ?>">
                                    <?= htmlspecialchars($match['type'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <span style="font-size:12px; color:var(--fib-muted);">
                                    <?= date('M d, Y', strtotime($match['item_date'])) ?>
                                </span>
                            </div>

                            <h3 class="fib-item-title" style="margin-top:0;">
                                <?= htmlspecialchars($match['title'], ENT_QUOTES, 'UTF-8') ?>
                            </h3>

                            <div class="fib-item-meta">
                                <span class="fib-item-meta-row"><?= renderIcon('location', '', 13) ?> <?= htmlspecialchars($match['location'], ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                        </div>

                        <div style="padding:11px 16px; background:var(--fib-surface-subtle); border-top:1px solid var(--fib-border); display:flex; justify-content:space-between; align-items:center;">
                            <span style="font-size:12px; color:var(--fib-muted);"><?= htmlspecialchars($match['category'], ENT_QUOTES, 'UTF-8') ?></span>
                            <a href="<?= BASE_URL ?>item.php?id=<?= (int)$match['id'] ?>" style="font-size:12.5px; font-weight:700; color:var(--fib-primary); display:inline-flex; align-items:center; gap:4px;">
                                Inspect Listing <?= renderIcon('arrow-right', '', 12) ?>
                            </a>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.fib-alt-evidence-toggle').forEach((cb) => {
        const panel = document.getElementById(cb.dataset.target || '');
        if (!panel) return;
        const sync = () => {
            panel.style.display = cb.checked ? 'flex' : 'none';
        };
        cb.addEventListener('change', sync);
    });

    const requestBtn = document.getElementById('requestClaimBtn');
    const cancelBtn = document.getElementById('cancelClaimBtn');
    const claimPanel = document.getElementById('claim-request-panel');
    const claimForm = document.getElementById('claimRequestForm');
    const messageEl = document.getElementById('message');
    const evidenceEl = document.getElementById('evidence');
    const attachmentEl = document.getElementById('attachment');

    const setClaimPanelOpen = (open, focusInput = false) => {
        if (!claimPanel || !requestBtn) return;
        claimPanel.style.display = open ? 'block' : 'none';
        requestBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            claimPanel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            if (focusInput && messageEl) {
                messageEl.focus({ preventScroll: true });
            }
        }
    };

    if (requestBtn && claimPanel) {
        requestBtn.addEventListener('click', () => {
            const isCurrentlyOpen = claimPanel.style.display !== 'none';
            setClaimPanelOpen(!isCurrentlyOpen, !isCurrentlyOpen);
        });
    }

    if (cancelBtn && claimPanel) {
        cancelBtn.addEventListener('click', () => {
            setClaimPanelOpen(false, false);
            if (requestBtn) requestBtn.focus();
        });
    }

    if (claimForm && evidenceEl && claimForm.dataset.requireEvidence === '1') {
        const altInputs = Array.from(claimForm.querySelectorAll(
            'input[name^="alt_"], textarea[name^="alt_"], input[name="no_photo_reason"]'
        ));
        const clearEvidenceValidity = () => evidenceEl.setCustomValidity('');

        evidenceEl.addEventListener('input', clearEvidenceValidity);
        if (attachmentEl) attachmentEl.addEventListener('change', clearEvidenceValidity);
        altInputs.forEach((el) => el.addEventListener('input', clearEvidenceValidity));

        claimForm.addEventListener('submit', (e) => {
            const hasEvidence = evidenceEl.value.trim() !== '';
            const hasAttachment = Boolean(attachmentEl && attachmentEl.files && attachmentEl.files.length > 0);
            const hasAltDetails = altInputs.some((el) => el.value.trim() !== '');

            if (!hasEvidence && !hasAttachment && !hasAltDetails) {
                evidenceEl.setCustomValidity('Please provide confidential identifying details, alternative identifying evidence, or upload a supporting attachment.');
                evidenceEl.reportValidity();
                e.preventDefault();
                e.stopImmediatePropagation();
                return;
            }
            clearEvidenceValidity();
        }, true);
    }
});
</script>

<?php require 'includes/footer.php'; ?>
