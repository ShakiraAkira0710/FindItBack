<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/submissions.php';
require_once __DIR__ . '/../includes/mailer.php';

requireCustodian();

$error = '';
$success = '';
$actorLabel = isSsg() ? 'SSG Custodian' : 'System Admin';
$sysSettings = getSystemSettings($pdo);
$custodyOfficeName = $sysSettings['custody_office_name'] ?? 'CTU Daanbantayan SSG Office';
$custodyOfficeLocation = $sysSettings['custody_office_location'] ?? 'Student Center / SSG Office, CTU Daanbantayan Campus';
$custodyOfficeHours = $sysSettings['custody_office_hours'] ?? 'Monday to Friday, 8:00 AM - 5:00 PM';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token invalid or expired. Please try again.';
    } else {
        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
        $action = $_POST['action'] ?? '';
        $adminNotes = trim($_POST['admin_notes'] ?? '');
        $releaseNotes = trim($_POST['release_notes'] ?? '');
        $releasedToInput = trim($_POST['released_to'] ?? '');
        $releasedToIdInput = trim($_POST['released_to_id_number'] ?? '');

        if ($action === 'revoke_approval' && !isAdmin()) {
            http_response_code(403);
            $error = 'Access denied: Only System Administrators may revoke an approved claim.';
        } elseif ($id && in_array($action, ['start_verification', 'approve', 'reject', 'complete', 'request_evidence', 'request_info', 'revoke_approval'], true)) {
            $getClaimantEligibilityError = static function (array $claimRow, string $actionLabel): ?string {
                if (strtolower((string)($claimRow['claimant_account_status'] ?? 'active')) !== 'active') {
                    return "Cannot {$actionLabel}: claimant account is no longer active.";
                }
                if (strtolower((string)($claimRow['claimant_email_verification_status'] ?? 'unverified')) !== 'verified') {
                    return "Cannot {$actionLabel}: claimant personal email verification is not verified.";
                }
                if (strtolower((string)($claimRow['claimant_verification_status'] ?? 'pending')) !== 'verified') {
                    return "Cannot {$actionLabel}: claimant Institutional ID verification is not verified.";
                }
                return null;
            };

            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare(
                    "SELECT claims.*,
                            items.title, items.status AS item_status, items.type AS item_type,
                            items.custody_status AS item_custody_status,
                            items.user_id AS item_reporter_id, items.disposition_status AS item_disposition,
                            claimant.account_status AS claimant_account_status,
                            claimant.verification_status AS claimant_verification_status,
                            claimant.email_verification_status AS claimant_email_verification_status
                     FROM claims
                     JOIN items ON claims.item_id = items.id
                     JOIN users AS claimant ON claims.user_id = claimant.id
                     WHERE claims.id = ?
                     FOR UPDATE"
                );
                $stmt->execute([$id]);
                $claim = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$claim) {
                    $pdo->rollBack();
                    $error = 'Claim record not found.';
                } else {
                    $actorId = currentUserId();
                    $claimantId = (int)$claim['user_id'];
                    $itemId = (int)$claim['item_id'];
                    $itemTitle = $claim['title'];
                    $curClaimStatus = strtolower((string)$claim['status']);
                    $curItemStatus = strtolower((string)$claim['item_status']);
                    $curItemType = strtolower(trim((string)($claim['item_type'] ?? '')));
                    $curCustodyStatus = strtolower((string)($claim['item_custody_status'] ?? 'none'));
                    $isItemDisposed = in_array((string)($claim['item_disposition'] ?? ''), ['archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'], true);

                    if ($action === 'start_verification') {
                        if (!in_array($curClaimStatus, ['pending', 'needs_information'], true)) {
                            $pdo->rollBack();
                            $error = "Only Pending or Needs Information claims can move into Under Verification (claim #{$id} is currently '" . ucwords(str_replace('_', ' ', $curClaimStatus)) . "').";
                        } elseif ($claimantId === $actorId) {
                            $pdo->rollBack();
                            $error = 'Custodians cannot verify or process their own ownership claim.';
                        } elseif ($curItemType !== 'found' || $curItemStatus !== 'approved' || $isItemDisposed) {
                            $pdo->rollBack();
                            $error = "Cannot verify claim #{$id}: item #{$itemId} is not an active published found item.";
                        } else {
                            $updateClaim = $pdo->prepare(
                                "UPDATE claims
                                 SET status = 'under_verification',
                                     verification_started_by = ?,
                                     verification_started_at = NOW(),
                                     reviewed_by = ?,
                                     reviewed_at = NOW()
                                 WHERE id = ? AND status IN ('pending', 'needs_information')"
                            );
                            $updateClaim->execute([$actorId, $actorId, $id]);

                            if ($updateClaim->rowCount() > 0) {
                                $msg = "Your ownership claim for \"$itemTitle\" is now under verification by {$custodyOfficeName}.";
                                createNotification($pdo, $claimantId, $msg, $itemId, 'my_claims.php', 'Claim Under Verification', true);
                                logAudit($pdo, $actorId, 'start_claim_verification', 'claim', $id, "{$actorLabel} started verification on claim #{$id} ({$itemTitle})");
                                $pdo->commit();
                                sendUserEventEmail($pdo, $claimantId, [
                                    'event_key'   => 'claim_under_verification',
                                    'entity_type' => 'claim',
                                    'entity_id'   => $id,
                                    'subject'     => "Claim Under Verification (#{$id}): {$itemTitle} — FindItBack",
                                    'badge'       => 'Under Verification',
                                    'headline'    => 'Your Ownership Claim Is Under Review',
                                    'intro'       => "SSG personnel at {$custodyOfficeName} have started verifying your ownership details for \"{$itemTitle}\".",
                                    'details'     => ['Claim ID' => '#' . $id, 'Item' => $itemTitle, 'Status' => 'Under Verification'],
                                    'cta_label'   => 'Track My Claim',
                                    'cta_path'    => 'my_claims.php',
                                    'dedup_key'   => "claim_verif_{$id}",
                                ]);
                                $success = "Claim #{$id} moved to Under Verification.";
                            } else {
                                $pdo->rollBack();
                                $error = 'This claim is no longer pending initial verification.';
                            }
                        }

                    } elseif ($action === 'approve') {
                        if (!in_array($curClaimStatus, ['pending', 'needs_information', 'under_verification'], true)) {
                            $pdo->rollBack();
                            $error = "Only Pending, Needs Information, or Under Verification claims can be approved (claim #{$id} is currently '" . ucwords(str_replace('_', ' ', $curClaimStatus)) . "').";
                        } elseif ($claimantId === $actorId) {
                            $pdo->rollBack();
                            $error = 'You cannot approve your own ownership claim.';
                        } elseif ($curItemType !== 'found') {
                            $pdo->rollBack();
                            $error = "Claims can only be approved for Found items.";
                        } elseif ($curItemStatus !== 'approved' || $isItemDisposed) {
                            $pdo->rollBack();
                            $error = "Cannot approve claim #{$id}: item #{$itemId} is no longer an active published found item.";
                        } elseif (($eligErr = $getClaimantEligibilityError($claim, "approve claim #{$id}")) !== null) {
                            $pdo->rollBack();
                            $error = $eligErr;
                        } else {
                            // Verify no competing approved or completed claim already holds this item
                            $compCheck = $pdo->prepare("SELECT id FROM claims WHERE item_id = ? AND id != ? AND status IN ('approved', 'completed') LIMIT 1 FOR UPDATE");
                            $compCheck->execute([$itemId, $id]);
                            $existingActiveClaimId = $compCheck->fetchColumn();

                            if ($existingActiveClaimId) {
                                $pdo->rollBack();
                                $error = "Cannot approve claim #{$id}: Found item #{$itemId} already has an approved or completed claim (#{$existingActiveClaimId}).";
                            } else {
                                $safeAdminNotes = $adminNotes !== '' ? mb_substr($adminNotes, 0, 500) : $claim['review_notes'];
                                $updateClaim = $pdo->prepare(
                                    "UPDATE claims
                                     SET status = 'approved',
                                         review_notes = ?,
                                         reviewed_by = ?,
                                         reviewed_at = NOW(),
                                         verification_started_by = COALESCE(verification_started_by, ?),
                                         verification_started_at = COALESCE(verification_started_at, NOW()),
                                         evidence_requested_at = NULL
                                     WHERE id = ? AND status IN ('pending', 'needs_information', 'under_verification')"
                                );
                                $updateClaim->execute([
                                    $safeAdminNotes,
                                    $actorId,
                                    $actorId,
                                    $id
                                ]);

                                if ($updateClaim->rowCount() > 0) {
                                    $pdo->prepare("UPDATE information_requests SET status = 'closed' WHERE entity_type = 'claim' AND entity_id = ? AND status = 'open'")->execute([$id]);
                                    $updateCustody = $pdo->prepare(
                                        "UPDATE items
                                         SET custody_status = 'ready_for_release',
                                             updated_by = ?,
                                             updated_at = NOW()
                                         WHERE id = ? AND status = 'approved'"
                                    );
                                    $updateCustody->execute([$actorId, $itemId]);

                                    $msg = "Your claim for \"$itemTitle\" has been APPROVED and is ready for physical collection at {$custodyOfficeName} ({$custodyOfficeLocation}, {$custodyOfficeHours}). Please bring your valid CTU ID.";
                                    if ($adminNotes !== '') {
                                        $msg .= " Verification Notes: " . mb_substr($adminNotes, 0, 500);
                                    }

                                    createNotification($pdo, $claimantId, $msg, $itemId, 'my_claims.php', 'Claim Approved — Ready for Collection', true);
                                    logAudit($pdo, $actorId, 'approve_claim', 'claim', $id, "{$actorLabel} approved claim #{$id} for {$itemTitle} (ready for collection at SSG Office)");
                                    $pdo->commit();
                                    sendUserEventEmail($pdo, $claimantId, [
                                        'event_key'   => 'claim_approved',
                                        'entity_type' => 'claim',
                                        'entity_id'   => $id,
                                        'subject'     => "Claim Approved — Ready for Collection (#{$id}): {$itemTitle} — FindItBack",
                                        'badge'       => 'Ready for Physical Collection',
                                        'headline'    => 'Your Ownership Claim Has Been Approved',
                                        'intro'       => "Your claim for \"{$itemTitle}\" was verified. Present your valid CTU ID at {$custodyOfficeName} to claim the item in person.",
                                        'details'     => [
                                            'Claim ID'       => '#' . $id,
                                            'Item'           => $itemTitle,
                                            'Pickup Office'  => $custodyOfficeName,
                                            'Campus Address' => $custodyOfficeLocation,
                                            'Office Hours'   => $custodyOfficeHours,
                                        ],
                                        'action_note' => $adminNotes !== '' ? $adminNotes : 'Bring your physical CTU ID to complete handover.',
                                        'cta_label'   => 'View Claim & Pickup Details',
                                        'cta_path'    => 'my_claims.php',
                                        'dedup_key'   => "claim_approved_{$id}",
                                    ]);
                                    $success = "Claim #{$id} approved! Item #{$itemId} is now marked Ready for Collection.";
                                } else {
                                    $pdo->rollBack();
                                    $error = 'Only pending, needs-information, or under-verification claims can be approved.';
                                }
                            }
                        }

                    } elseif ($action === 'request_info') {
                        $reasonCat = trim((string)($_POST['reason_category'] ?? 'Ownership Clarification Needed'));
                        $specificFields = trim((string)($_POST['specific_fields_needed'] ?? ''));
                        $photoRequested = strtolower(trim((string)($_POST['photo_requested'] ?? 'optional')));
                        $verifQuestions = trim((string)($_POST['verification_questions'] ?? ''));
                        if (!in_array($photoRequested, ['required', 'optional', 'not_needed'], true)) {
                            $photoRequested = 'optional';
                        }

                        if (!in_array($curClaimStatus, ['pending', 'needs_information', 'under_verification'], true)) {
                            $pdo->rollBack();
                            $error = "Additional information can only be requested while a claim is Pending, Needs Information, or Under Verification (claim #{$id} is '" . ucwords(str_replace('_', ' ', $curClaimStatus)) . "').";
                        } elseif ($curItemType !== 'found' || $curItemStatus !== 'approved' || $isItemDisposed) {
                            $pdo->rollBack();
                            $error = "Cannot request information for claim #{$id}: the associated found item listing is closed.";
                        } elseif ($adminNotes === '') {
                            $pdo->rollBack();
                            $error = 'Please specify what additional information or verification answers the claimant must provide.';
                        } else {
                            $safeReqNote = mb_substr($adminNotes, 0, 500);
                            $safeQuestions = $verifQuestions !== '' ? mb_substr($verifQuestions, 0, 600) : null;
                            $combinedNotes = ($claim['review_notes'] ? $claim['review_notes'] . " | " : "") . "[Info Requested by {$actorLabel}]: " . $safeReqNote;

                            $updateClaim = $pdo->prepare("
                                UPDATE claims
                                SET status = 'needs_information',
                                    verification_started_by = COALESCE(verification_started_by, ?),
                                    verification_started_at = COALESCE(verification_started_at, NOW()),
                                    review_notes = ?,
                                    evidence_requested_at = NOW(),
                                    evidence_request_note = ?,
                                    admin_verification_questions = COALESCE(?, admin_verification_questions),
                                    reviewed_by = ?,
                                    reviewed_at = NOW()
                                WHERE id = ? AND status IN ('pending', 'needs_information', 'under_verification')
                            ");
                            $updateClaim->execute([$actorId, $combinedNotes, $safeReqNote, $safeQuestions, $actorId, $id]);

                            if ($updateClaim->rowCount() > 0) {
                                createInformationRequest($pdo, 'claim', $id, $actorId, $reasonCat, $safeReqNote, $specificFields ?: null, $photoRequested, $safeQuestions);
                                $msg = "Additional Information Requested for claim on \"$itemTitle\" ({$reasonCat}): " . $safeReqNote;
                                createNotification($pdo, $claimantId, $msg, $itemId, 'item.php?id=' . $itemId . '&edit_claim=1#edit-claim-form', 'Additional Info Requested', false);
                                logAudit($pdo, $actorId, 'request_claim_info', 'claim', $id, "{$actorLabel} requested additional information for claim #{$id} ({$itemTitle}): {$safeReqNote}");
                                $pdo->commit();
                                sendUserEventEmail($pdo, $claimantId, [
                                    'event_key'   => 'claim_needs_info',
                                    'entity_type' => 'claim',
                                    'entity_id'   => $id,
                                    'subject'     => "Action Required: Additional Claim Information Needed (#{$id}) — FindItBack",
                                    'badge'       => 'Needs Information',
                                    'headline'    => 'SSG / Administrator Requested Additional Claim Information',
                                    'intro'       => "Please update your ownership claim for \"{$itemTitle}\" with additional identifying details or verification answers.",
                                    'details'     => [
                                        'Claim ID'               => '#' . $id,
                                        'Item'                   => $itemTitle,
                                        'Reason Category'        => $reasonCat,
                                        'Suggested Fields'       => $specificFields ?: 'Additional proof or description',
                                        'Verification Questions' => $safeQuestions ?: 'See message below',
                                    ],
                                    'action_note' => $safeReqNote,
                                    'cta_label'   => 'Edit & Resubmit Claim',
                                    'cta_path'    => 'item.php?id=' . $itemId . '&edit_claim=1#edit-claim-form',
                                    'dedup_key'   => '',
                                ]);
                                $success = "Claim #{$id} marked as Needs Information and request sent to claimant.";
                            } else {
                                $pdo->rollBack();
                                $error = 'This claim is no longer eligible for an information request.';
                            }
                        }

                    } elseif ($action === 'request_evidence') {
                        if (!in_array($curClaimStatus, ['pending', 'needs_information', 'under_verification'], true)) {
                            $pdo->rollBack();
                            $error = "Additional evidence can only be requested while a claim is Pending, Needs Information, or Under Verification (claim #{$id} is currently '" . ucwords(str_replace('_', ' ', $curClaimStatus)) . "').";
                        } elseif ($curItemType !== 'found' || $curItemStatus !== 'approved' || $isItemDisposed) {
                            $pdo->rollBack();
                            $error = "Cannot request evidence for claim #{$id}: the associated found item listing is closed.";
                        } elseif ($adminNotes === '') {
                            $pdo->rollBack();
                            $error = 'Please specify what additional proof or details the claimant must submit.';
                        } else {
                            $safeReqNote = mb_substr($adminNotes, 0, 500);
                            $combinedNotes = ($claim['review_notes'] ? $claim['review_notes'] . " | " : "") . "[Evidence Requested by {$actorLabel}]: " . $safeReqNote;
                            $updateClaim = $pdo->prepare("
                                UPDATE claims
                                SET status = 'under_verification',
                                    verification_started_by = COALESCE(verification_started_by, ?),
                                    verification_started_at = COALESCE(verification_started_at, NOW()),
                                    review_notes = ?,
                                    evidence_requested_at = NOW(),
                                    evidence_request_note = ?,
                                    reviewed_by = ?,
                                    reviewed_at = NOW()
                                WHERE id = ? AND status IN ('pending', 'needs_information', 'under_verification')
                            ");
                            $updateClaim->execute([$actorId, $combinedNotes, $safeReqNote, $actorId, $id]);

                            if ($updateClaim->rowCount() > 0) {
                                createInformationRequest($pdo, 'claim', $id, $actorId, 'Supplemental Evidence Needed', $safeReqNote, null, 'optional', null);
                                $msg = "Additional Proof Requested for \"$itemTitle\" ({$custodyOfficeName}): " . $safeReqNote;
                                createNotification($pdo, $claimantId, $msg, $itemId, 'item.php?id=' . $itemId . '#submit-additional-evidence', 'Additional Evidence Requested', true);
                                logAudit($pdo, $actorId, 'request_claim_evidence', 'claim', $id, "{$actorLabel} requested evidence for claim #{$id} ({$itemTitle}): {$safeReqNote}");
                                $pdo->commit();
                                sendUserEventEmail($pdo, $claimantId, [
                                    'event_key'   => 'claim_evidence_requested',
                                    'entity_type' => 'claim',
                                    'entity_id'   => $id,
                                    'subject'     => "Supplemental Evidence Requested for Claim #{$id} — FindItBack",
                                    'badge'       => 'Additional Proof Requested',
                                    'headline'    => 'SSG Requested Supplemental Ownership Proof',
                                    'intro'       => "SSG personnel reviewed claim #{$id} for \"{$itemTitle}\" and requested further supporting evidence.",
                                    'action_note' => $safeReqNote,
                                    'cta_label'   => 'Submit Supplemental Evidence',
                                    'cta_path'    => 'item.php?id=' . $itemId . '#submit-additional-evidence',
                                    'dedup_key'   => '',
                                ]);
                                $success = "Claim #{$id} set to Under Verification and evidence request sent to claimant.";
                            } else {
                                $pdo->rollBack();
                                $error = 'This claim is no longer eligible for an evidence request.';
                            }
                        }

                    } elseif ($action === 'reject') {
                        if (!in_array($curClaimStatus, ['pending', 'needs_information', 'under_verification'], true)) {
                            $pdo->rollBack();
                            $error = "Only Pending, Needs Information, or Under Verification claims can be rejected (claim #{$id} is currently '" . ucwords(str_replace('_', ' ', $curClaimStatus)) . "').";
                        } else {
                            $rejectionNote = $adminNotes !== '' ? mb_substr($adminNotes, 0, 500) : 'Ownership details did not match SSG Office item verification checks.';
                            $updateClaim = $pdo->prepare("UPDATE claims SET status = 'rejected', review_notes = ?, reviewed_by = ?, reviewed_at = NOW(), evidence_requested_at = NULL WHERE id = ? AND status IN ('pending', 'needs_information', 'under_verification')");
                            $updateClaim->execute([$rejectionNote, $actorId, $id]);

                            if ($updateClaim->rowCount() > 0) {
                                $pdo->prepare("UPDATE information_requests SET status = 'closed' WHERE entity_type = 'claim' AND entity_id = ? AND status = 'open'")->execute([$id]);
                                $msg = "Your claim for \"$itemTitle\" was rejected after verification review. Notes: $rejectionNote";
                                createNotification($pdo, $claimantId, $msg, $itemId, 'my_claims.php', 'Claim Rejected', true);
                                logAudit($pdo, $actorId, 'reject_claim', 'claim', $id, "{$actorLabel} rejected claim #{$id} for {$itemTitle}");
                                $pdo->commit();
                                sendUserEventEmail($pdo, $claimantId, [
                                    'event_key'   => 'claim_rejected',
                                    'entity_type' => 'claim',
                                    'entity_id'   => $id,
                                    'subject'     => "Claim Decision Update (#{$id}): {$itemTitle} — FindItBack",
                                    'badge'       => 'Claim Not Approved',
                                    'headline'    => 'Your Ownership Claim Was Rejected',
                                    'intro'       => "Your claim for \"{$itemTitle}\" did not confirm sufficient ownership verification match.",
                                    'action_note' => $rejectionNote,
                                    'cta_label'   => 'View My Claims',
                                    'cta_path'    => 'my_claims.php',
                                    'dedup_key'   => "claim_rejected_{$id}",
                                ]);
                                $success = "Claim #{$id} has been marked as rejected. The found item remains open to verified owners.";
                            } else {
                                $pdo->rollBack();
                                $error = 'This claim cannot be rejected in its current status.';
                            }
                        }

                    } elseif ($action === 'revoke_approval') {
                        if (!isAdmin()) {
                            $pdo->rollBack();
                            http_response_code(403);
                            $error = 'Access denied: Only System Administrators may revoke an approved claim.';
                        } elseif ($curClaimStatus === 'completed' || !empty($claim['released_at']) || $curItemStatus === 'returned' || $curCustodyStatus === 'released') {
                            $pdo->rollBack();
                            $error = "Cannot revoke claim #{$id}: physical release has already been recorded for item #{$itemId}. Completed handovers cannot be undone.";
                        } elseif ($curClaimStatus !== 'approved') {
                            $pdo->rollBack();
                            $error = "Only Approved claims awaiting collection can be revoked (claim #{$id} is currently '" . ucwords(str_replace('_', ' ', $curClaimStatus)) . "').";
                        } elseif ($isItemDisposed) {
                            $pdo->rollBack();
                            $error = "Cannot revoke claim #{$id}: item #{$itemId} is already closed under disposition ({$claim['item_disposition']}).";
                        } elseif (($_POST['confirm_revoke'] ?? '') !== '1') {
                            $pdo->rollBack();
                            $error = 'Please check the confirmation checkbox to confirm revoking this approved claim.';
                        } elseif ($adminNotes === '' || mb_strlen($adminNotes) < 5) {
                            $pdo->rollBack();
                            $error = 'Please provide a clear revocation reason (at least 5 characters).';
                        } else {
                            $safeReason = mb_substr($adminNotes, 0, 500);
                            $revocationStamp = '[Approval Revoked by Admin ' . date('Y-m-d H:i') . ']: ' . $safeReason;
                            $combinedReviewNotes = trim((string)($claim['review_notes'] ?? '')) !== ''
                                ? ($claim['review_notes'] . ' | ' . $revocationStamp)
                                : $revocationStamp;

                            $updateClaim = $pdo->prepare(
                                "UPDATE claims
                                 SET status = 'rejected',
                                     review_notes = ?,
                                     reviewed_by = ?,
                                     reviewed_at = NOW()
                                 WHERE id = ? AND status = 'approved' AND released_at IS NULL"
                            );
                            $updateClaim->execute([$combinedReviewNotes, $actorId, $id]);

                            if ($updateClaim->rowCount() > 0) {
                                $restoredCustody = ($curItemStatus === 'approved') ? 'published' : 'in_custody';
                                $updateItem = $pdo->prepare(
                                    "UPDATE items
                                     SET custody_status = ?,
                                         updated_by = ?,
                                         updated_at = NOW()
                                     WHERE id = ? AND status != 'returned' AND custody_status != 'released'"
                                );
                                $updateItem->execute([$restoredCustody, $actorId, $itemId]);

                                $msg = "Your previously approved claim (#{$id}) for \"{$itemTitle}\" was revoked by a System Administrator prior to physical collection. Reason: {$safeReason}";
                                createNotification($pdo, $claimantId, $msg, $itemId, 'my_claims.php', 'Claim Approval Revoked', true);
                                logAudit(
                                    $pdo,
                                    $actorId,
                                    'revoke_claim_approval',
                                    'claim',
                                    $id,
                                    "{$actorLabel} revoked approved claim #{$id} for item #{$itemId} ({$itemTitle}). Custody restored to '{$restoredCustody}'. Reason: {$safeReason}"
                                );
                                $pdo->commit();
                                sendUserEventEmail($pdo, $claimantId, [
                                    'event_key'   => 'claim_approval_revoked',
                                    'entity_type' => 'claim',
                                    'entity_id'   => $id,
                                    'subject'     => "Important Notice: Claim Approval Revoked (#{$id}) — FindItBack",
                                    'badge'       => 'Approval Revoked',
                                    'headline'    => 'Your Claim Reservation Was Revoked',
                                    'intro'       => "Your previously approved claim for \"{$itemTitle}\" was revoked by a System Administrator prior to physical collection.",
                                    'action_note' => $safeReason,
                                    'cta_label'   => 'View My Claims',
                                    'cta_path'    => 'my_claims.php',
                                    'dedup_key'   => "claim_revoked_{$id}",
                                ]);
                                $success = "Approved claim #{$id} revoked. Item #{$itemId} is now reopened ('{$restoredCustody}') for other verified claimants.";
                            } else {
                                $pdo->rollBack();
                                $error = 'This claim is no longer eligible for approval revocation.';
                            }
                        }

                    } elseif ($action === 'complete') {
                        if ($curClaimStatus !== 'approved') {
                            $pdo->rollBack();
                            $error = 'Only approved claims (Ready for Collection) can be confirmed for physical release.';
                        } elseif ($claimantId === $actorId) {
                            $pdo->rollBack();
                            $error = 'Custodians cannot process a physical release for their own claim.';
                        } elseif (!empty($claim['released_at']) || $curItemStatus === 'returned' || $curCustodyStatus === 'released') {
                            $pdo->rollBack();
                            $error = "Physical release has already been recorded for item #{$itemId} / claim #{$id}. Duplicate release blocked.";
                        } elseif ($curItemType !== 'found' || $curItemStatus !== 'approved' || $isItemDisposed) {
                            $pdo->rollBack();
                            $error = "Cannot release item #{$itemId}: it is no longer an active published found item in SSG custody.";
                        } elseif (($eligErr = $getClaimantEligibilityError($claim, "complete physical release for claim #{$id}")) !== null) {
                            $pdo->rollBack();
                            $error = $eligErr;
                        } elseif ($releasedToInput === '' || $releasedToIdInput === '') {
                            $pdo->rollBack();
                            $error = 'Recipient full name and Institutional ID number are required to log the physical release.';
                        } elseif (mb_strlen($releasedToInput) > 150 || mb_strlen($releasedToIdInput) > 60) {
                            $pdo->rollBack();
                            $error = 'Recipient full name (max 150 characters) or Institutional ID number (max 60 characters) exceeds allowed length.';
                        } else {
                            $finalReleaseNotes = $releaseNotes !== ''
                                ? mb_substr($releaseNotes, 0, 500)
                                : ($adminNotes !== '' ? mb_substr($adminNotes, 0, 500) : 'Physical ID presented and property released at SSG Office.');

                            $updateClaim = $pdo->prepare("
                                UPDATE claims
                                SET status = 'completed',
                                    review_notes = ?,
                                    released_at = NOW(),
                                    released_by = ?,
                                    released_to = ?,
                                    released_to_id_number = ?,
                                    release_notes = ?
                                WHERE id = ? AND status = 'approved' AND released_at IS NULL
                            ");
                            $updateClaim->execute([
                                $adminNotes !== '' ? mb_substr($adminNotes, 0, 500) : $claim['review_notes'],
                                $actorId,
                                $releasedToInput,
                                $releasedToIdInput,
                                $finalReleaseNotes,
                                $id
                            ]);

                            if ($updateClaim->rowCount() > 0) {
                                $updateItem = $pdo->prepare(
                                    "UPDATE items
                                     SET status = 'returned',
                                         custody_status = 'released',
                                         released_by = ?,
                                         released_to = ?,
                                         released_to_user_id = ?,
                                         released_to_id_number = ?,
                                         released_at = NOW(),
                                         release_notes = ?,
                                         updated_by = ?,
                                         updated_at = NOW()
                                     WHERE id = ? AND status != 'returned'"
                                );
                                $updateItem->execute([
                                    $actorId,
                                    $releasedToInput,
                                    $claimantId,
                                    $releasedToIdInput,
                                    $finalReleaseNotes,
                                    $actorId,
                                    $itemId
                                ]);

                                notifyOnItemReturned($pdo, [
                                    'id'      => $itemId,
                                    'title'   => $itemTitle,
                                    'user_id' => $claim['item_reporter_id'],
                                ], $actorId, $id, $finalReleaseNotes);

                                logAudit($pdo, $actorId, 'item_release', 'claim', $id, "{$actorLabel} released item #{$itemId} ({$itemTitle}) for claim #{$id} to {$releasedToInput} (ID: {$releasedToIdInput}). Notes: {$finalReleaseNotes}");
                                $pdo->commit();
                                sendUserEventEmail($pdo, $claimantId, [
                                    'event_key'   => 'claim_completed_released',
                                    'entity_type' => 'claim',
                                    'entity_id'   => $id,
                                    'subject'     => "Item Physically Released (#{$id}): {$itemTitle} — FindItBack",
                                    'badge'       => 'Release Completed',
                                    'headline'    => 'Physical Handover Completed at SSG Office',
                                    'intro'       => "Your claim for \"{$itemTitle}\" is now completed and official physical handover has been recorded.",
                                    'details'     => [
                                        'Claim ID'    => '#' . $id,
                                        'Item'        => $itemTitle,
                                        'Released To' => $releasedToInput . ' (' . $releasedToIdInput . ')',
                                        'Handled By'  => currentUserName(),
                                    ],
                                    'action_note' => $finalReleaseNotes,
                                    'cta_label'   => 'View Receipt History in My Claims',
                                    'cta_path'    => 'my_claims.php',
                                    'dedup_key'   => "claim_released_{$id}",
                                ]);
                                $success = "Physical release confirmed! Item #{$itemId} is marked Returned/Released and official handover receipt is ready.";
                            } else {
                                $pdo->rollBack();
                                $error = 'This claim is no longer eligible for physical release.';
                            }
                        }
                    }
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e->getCode() === '23000') {
                    $error = "Cannot approve claim #{$id}: Another claim for this found item is already approved or completed.";
                } else {
                    error_log('Custodian claim PDO error: ' . $e->getMessage());
                    $error = 'Action could not be completed due to a database error.';
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Custodian claim error: ' . $e->getMessage());
                $error = 'Action could not be completed. Please try again.';
            }
        } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $error = 'Invalid claim reference or verification action.';
        }
    }
}

// Filter and search (shared with export_claims.php)
$claimFilter = buildClaimsFilterWhere($_GET);
$filterStatus = $claimFilter['status'];
$filterItemId = $claimFilter['item_id'];
$filterClaimId = $claimFilter['claim_id'];
$search = $claimFilter['search'];
$whereSql = $claimFilter['whereSql'];
$params = $claimFilter['params'];
$claimsQueryBase = array_filter([
    'status'   => $filterStatus,
    'item_id'  => $filterItemId > 0 ? (string)$filterItemId : '',
    'claim_id' => $filterClaimId > 0 ? (string)$filterClaimId : '',
    'search'   => $search,
], static fn($v) => $v !== '');
$hasActiveFilter = !empty($claimsQueryBase);

$countSql = "SELECT COUNT(*) FROM claims JOIN items ON claims.item_id = items.id JOIN users ON claims.user_id = users.id" . $whereSql;
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$totalMatching = (int)$countStmt->fetchColumn();

$perPage = 15;
$totalPages = max(1, (int)ceil($totalMatching / $perPage));
$page = max(1, (int)($_GET['page'] ?? 1));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$sql = "SELECT claims.*,
               items.title, items.description AS item_description, items.category AS item_category,
               items.location AS item_location, items.item_date, items.image AS item_image,
               items.identifying_features AS item_identifying_features,
               items.private_verification_details AS item_private_clues,
               items.review_notes AS item_review_notes,
               items.storage_location AS item_storage_location,
               items.custody_status AS item_custody_status,
               items.status AS item_status, items.type AS item_type,
               items.disposition_status AS item_disposition,
               users.name AS claimant_name, users.email AS claimant_email, users.student_id AS claimant_student_id,
               users.user_type AS claimant_user_type, users.contact_number AS claimant_contact,
               users.college_department AS claimant_college, users.academic_program AS claimant_program,
               users.year_level AS claimant_year_level, users.section AS claimant_section,
               users.department_office AS claimant_dept_office, users.position AS claimant_position,
               users.verification_status AS claimant_verification_status,
               releaser.name AS releaser_name,
               verifier.name AS verifier_name
        FROM claims
        JOIN items ON claims.item_id = items.id
        JOIN users ON claims.user_id = users.id
        LEFT JOIN users AS releaser ON claims.released_by = releaser.id
        LEFT JOIN users AS verifier ON claims.verification_started_by = verifier.id" . $whereSql . " ORDER BY claims.created_at DESC LIMIT " . (int)$perPage . " OFFSET " . (int)$offset;

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$claims = $stmt->fetchAll(PDO::FETCH_ASSOC);

$loadedClaimIds = array_values(array_map(static fn($c) => (int)$c['id'], $claims));
$claimInfoHistory = fetchEntityInfoRequests($pdo, 'claim', $loadedClaimIds);
$claimRevisionHistory = fetchEntityRevisions($pdo, 'claim', $loadedClaimIds);

// Counts
$totalClaims = (int)$pdo->query('SELECT COUNT(*) FROM claims')->fetchColumn();
$queueClaims = (int)$pdo->query("SELECT COUNT(*) FROM claims WHERE status IN ('pending', 'needs_information', 'under_verification')")->fetchColumn();
$needsInfoClaims = (int)$pdo->query("SELECT COUNT(*) FROM claims WHERE status = 'needs_information'")->fetchColumn();
$approvedClaims = (int)$pdo->query("SELECT COUNT(*) FROM claims WHERE status = 'approved'")->fetchColumn();
$completedClaims = (int)$pdo->query("SELECT COUNT(*) FROM claims WHERE status = 'completed'")->fetchColumn();

$pageTitle = 'Claim Verification - FindItBack';
$footerMode = 'none';
require __DIR__ . '/../includes/header.php';
?>

<div class="fib-page fib-page-wide">

    <header class="fib-page-header">
        <div>
            <span class="fib-eyebrow">SSG Custody Verification &amp; Release</span>
            <h1 class="fib-page-title">Claim Verification Queue</h1>
            <p class="fib-page-subtitle">Compare student ownership claims against confidential SSG intake details, verify identities, and issue physical handover receipts at <?= htmlspecialchars($custodyOfficeName) ?>.</p>
        </div>

        <div class="fib-header-actions">
            <a
                href="print_claims_report.php<?= !empty($claimsQueryBase) ? '?' . htmlspecialchars(http_build_query($claimsQueryBase), ENT_QUOTES, 'UTF-8') : '' ?>"
                target="_blank"
                class="fib-btn fib-btn-outline fib-btn-sm"
            >
                <?= renderIcon('printer', '', 14) ?> Print Claims Report
            </a>
            <a
                href="export_claims.php<?= !empty($claimsQueryBase) ? '?' . htmlspecialchars(http_build_query($claimsQueryBase), ENT_QUOTES, 'UTF-8') : '' ?>"
                class="fib-btn fib-btn-primary fib-btn-sm"
            >
                <?= renderIcon('download', '', 14) ?> Export Claims CSV
            </a>
        </div>
    </header>

    <?php if ($error): ?>
        <div class="fib-alert fib-alert-danger" role="alert">
            <?= renderIcon('alert', '', 18) ?>
            <div class="fib-alert-body"><?= htmlspecialchars($error) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="fib-alert fib-alert-success" role="status">
            <?= renderIcon('check', '', 18) ?>
            <div class="fib-alert-body"><?= htmlspecialchars($success) ?></div>
        </div>
    <?php endif; ?>

    <section class="fib-stats-grid" aria-label="Claim Totals">
        <a href="claims.php" class="fib-stat-card">
            <span class="fib-stat-label">Total Claims</span>
            <span class="fib-stat-value"><?= $totalClaims ?></span>
        </a>

        <a href="claims.php?status=queue" class="fib-stat-card accent-warning">
            <span class="fib-stat-label">Verification Queue</span>
            <span class="fib-stat-value" style="color:var(--fib-warning-text);"><?= $queueClaims ?></span>
        </a>

        <a href="claims.php?status=needs_information" class="fib-stat-card accent-warning">
            <span class="fib-stat-label">Needs Information</span>
            <span class="fib-stat-value" style="color:var(--fib-warning-text);"><?= $needsInfoClaims ?></span>
        </a>

        <a href="claims.php?status=approved" class="fib-stat-card accent-success">
            <span class="fib-stat-label">Ready for Collection</span>
            <span class="fib-stat-value" style="color:var(--fib-success-text);"><?= $approvedClaims ?></span>
        </a>

        <a href="claims.php?status=completed" class="fib-stat-card accent-info">
            <span class="fib-stat-label">Released / Completed</span>
            <span class="fib-stat-value" style="color:var(--fib-info-text);"><?= $completedClaims ?></span>
        </a>
    </section>

    <div class="fib-toolbar">
        <form method="GET" action="claims.php" class="fib-filter-form">
            <?php if ($filterItemId > 0): ?>
                <input type="hidden" name="item_id" value="<?= $filterItemId ?>">
            <?php endif; ?>
            <?php if ($filterClaimId > 0): ?>
                <input type="hidden" name="claim_id" value="<?= $filterClaimId ?>">
            <?php endif; ?>
            <div class="fib-filter-group-grow">
                <label for="search" class="fib-label">Search Item, Claimant, Recipient, or #ID</label>
                <input
                    type="search"
                    id="search"
                    name="search"
                    class="fib-input"
                    placeholder="Search item title, claimant, ID, or #claim/#item..."
                    value="<?= htmlspecialchars($search) ?>"
                >
            </div>

            <div class="fib-filter-group">
                <label for="status" class="fib-label">Claim Status</label>
                <select id="status" name="status" class="fib-select">
                    <option value="">All Statuses</option>
                    <option value="queue" <?= $filterStatus === 'queue' ? 'selected' : '' ?>>Verification Queue (Pending + Info Needed + Under Review)</option>
                    <option value="pending" <?= $filterStatus === 'pending' ? 'selected' : '' ?>>Pending Verification</option>
                    <option value="needs_information" <?= $filterStatus === 'needs_information' ? 'selected' : '' ?>>Needs Information</option>
                    <option value="under_verification" <?= $filterStatus === 'under_verification' ? 'selected' : '' ?>>Under Verification</option>
                    <option value="approved" <?= $filterStatus === 'approved' ? 'selected' : '' ?>>Approved (Ready for Collection)</option>
                    <option value="completed" <?= $filterStatus === 'completed' ? 'selected' : '' ?>>Released / Completed</option>
                    <option value="rejected" <?= $filterStatus === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                </select>
            </div>

            <div class="fib-filter-actions">
                <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                    Filter
                </button>
                <?php if ($hasActiveFilter): ?>
                    <a href="claims.php" class="fib-btn fib-btn-soft fib-btn-sm">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($filterItemId > 0 || $filterClaimId > 0): ?>
            <div style="margin-top:10px; display:flex; flex-wrap:wrap; gap:8px; align-items:center; font-size:12px;">
                <span style="color:var(--fib-muted); font-weight:700;">Active Filter:</span>
                <?php if ($filterItemId > 0): ?>
                    <span class="fib-badge fib-badge-navy">Found Item #<?= $filterItemId ?></span>
                <?php endif; ?>
                <?php if ($filterClaimId > 0): ?>
                    <span class="fib-badge fib-badge-amber">Claim #<?= $filterClaimId ?></span>
                <?php endif; ?>
                <a href="claims.php" style="font-weight:700; color:var(--fib-navy);">Clear ID filter</a>
            </div>
        <?php endif; ?>
    </div>

    <section class="fib-card">
        <div class="fib-card-header">
            <h2 class="fib-card-title">
                Claim Requests (<?= count($claims) ?> of <?= $totalMatching ?> matching)
            </h2>
        </div>

        <div class="fib-table-wrap">
            <table class="fib-table" style="min-width:980px;">
                <thead>
                    <tr>
                        <th>Target Item</th>
                        <th>Claimant Info</th>
                        <th>Claim Explanation &amp; Private Evidence</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($claims)): ?>
                        <tr>
                            <td colspan="5" style="padding:48px 20px; text-align:center; color:var(--fib-muted);">
                                No claims match the selected criteria.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($claims as $claim): ?>
                            <?php
                            $status = strtolower($claim['status']);
                            $statusBadges = [
                                'pending'            => ['cls' => 'fib-badge-warning', 'label' => 'Pending Review'],
                                'needs_information'  => ['cls' => 'fib-badge-warning', 'label' => 'Needs Information'],
                                'under_verification' => ['cls' => 'fib-badge-info',    'label' => 'Under Verification'],
                                'approved'           => ['cls' => 'fib-badge-success', 'label' => 'Ready for Collection'],
                                'rejected'           => ['cls' => 'fib-badge-danger',  'label' => 'Rejected'],
                                'completed'          => ['cls' => 'fib-badge-primary', 'label' => 'Released / Completed'],
                            ];
                            $badge = $statusBadges[$status] ?? ['cls' => 'fib-badge-neutral', 'label' => ucwords(str_replace('_', ' ', $status))];
                            $cReqs = $claimInfoHistory[(int)$claim['id']] ?? [];
                            $cRevs = $claimRevisionHistory[(int)$claim['id']] ?? [];
                            $latestCReq = $cReqs[0] ?? null;
                            $isClaimResubmitted = (!empty($claim['resubmitted_at']) && in_array($status, ['pending', 'under_verification'], true));
                            ?>
                            <tr>
                                <td>
                                    <div style="display:flex; align-items:flex-start; gap:10px;">
                                        <?php if (!empty($claim['item_image'])): ?>
                                            <a href="<?= BASE_URL . htmlspecialchars($claim['item_image']) ?>" target="_blank" title="View full photo">
                                                <img src="<?= BASE_URL . htmlspecialchars($claim['item_image']) ?>" alt="Photo" class="fib-table-thumb" style="width:46px; height:46px;">
                                            </a>
                                        <?php else: ?>
                                            <div class="fib-table-thumb-placeholder" style="width:46px; height:46px;">
                                                <?= renderIcon('image-placeholder', '', 18) ?>
                                            </div>
                                        <?php endif; ?>
                                        <div>
                                            <strong style="color:var(--fib-ink); font-size:13.5px; display:block;">
                                                <?= htmlspecialchars($claim['title']) ?>
                                            </strong>
                                            <small style="color:var(--fib-muted); font-size:11px;">
                                                Claim #<?= (int)$claim['id'] ?> &middot; Item #<?= (int)$claim['item_id'] ?> &middot; <?= htmlspecialchars($claim['item_category'] ?? '') ?>
                                            </small>
                                            <span style="display:flex; align-items:center; gap:4px; font-size:11.5px; color:var(--fib-muted); margin-top:2px;">
                                                <?= renderIcon('location', '', 11) ?> <?= htmlspecialchars($claim['item_location'] ?? '') ?>
                                            </span>
                                            <?php if (!empty($claim['item_storage_location'])): ?>
                                                <span style="display:inline-block; margin-top:4px; font-size:11px; color:var(--fib-primary-strong); background:var(--fib-primary-soft); border:1px solid var(--fib-primary-border); padding:2px 6px; border-radius:var(--fib-radius-sm); font-weight:600;">
                                                    Storage: <?= htmlspecialchars($claim['item_storage_location']) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <details class="fib-details-box" style="margin-top:8px;">
                                        <summary>Original Report Details</summary>
                                        <div class="fib-details-panel" style="font-size:11.5px; line-height:1.45; color:var(--fib-text);">
                                            <div><strong>Public Description:</strong><br><?= nl2br(htmlspecialchars($claim['item_description'] ?? '')) ?></div>
                                            <?php if (!empty($claim['item_identifying_features'])): ?>
                                                <div style="color:var(--fib-primary-strong);">
                                                    <strong>Distinctive Traits:</strong><br><?= nl2br(htmlspecialchars($claim['item_identifying_features'])) ?>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($claim['item_private_clues'])): ?>
                                                <div style="color:var(--fib-info-text);">
                                                    <strong>Reporter Confidential Clues:</strong><br><?= nl2br(htmlspecialchars($claim['item_private_clues'])) ?>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($claim['item_review_notes'])): ?>
                                                <div style="color:var(--fib-warning-text);">
                                                    <strong>Admin Review Notes:</strong><br><?= nl2br(htmlspecialchars($claim['item_review_notes'])) ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </details>
                                </td>

                                <td>
                                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin-bottom:2px;">
                                        <strong style="color:var(--fib-ink); font-size:13px;"><?= htmlspecialchars($claim['claimant_name']) ?></strong>
                                        <span class="fib-badge <?= ($claim['claimant_user_type'] ?? 'student') === 'staff' ? 'fib-badge-success' : 'fib-badge-primary' ?>">
                                            <?= ucfirst($claim['claimant_user_type'] ?? 'student') ?>
                                        </span>
                                    </div>

                                    <span style="font-size:11.5px; color:var(--fib-primary); font-weight:700; display:block;">
                                        <?= ($claim['claimant_user_type'] ?? 'student') === 'staff' ? 'Staff ID' : 'Student ID' ?>: <?= htmlspecialchars($claim['claimant_student_id'] ?: 'N/A') ?>
                                    </span>
                                    <span style="font-size:11.5px; color:var(--fib-muted); display:block;"><?= htmlspecialchars($claim['claimant_email']) ?></span>

                                    <?php if (!empty($claim['claimant_contact'])): ?>
                                        <span style="font-size:11.5px; color:var(--fib-text); display:block;"><?= htmlspecialchars($claim['claimant_contact']) ?></span>
                                    <?php endif; ?>

                                    <?php if (!empty($claim['claimant_program'])): ?>
                                        <span style="font-size:11px; color:var(--fib-muted); display:block;"><?= htmlspecialchars($claim['claimant_program']) ?> <?= !empty($claim['claimant_year_level']) ? '(' . htmlspecialchars($claim['claimant_year_level']) . ')' : '' ?></span>
                                    <?php elseif (!empty($claim['claimant_dept_office'])): ?>
                                        <span style="font-size:11px; color:var(--fib-muted); display:block;"><?= htmlspecialchars($claim['claimant_dept_office']) ?> &middot; <?= htmlspecialchars($claim['claimant_position'] ?? '') ?></span>
                                    <?php endif; ?>

                                    <div style="margin-top:5px;">
                                        <?php
                                        $cVStatus = $claim['claimant_verification_status'] ?? 'pending';
                                        $cVBadges = [
                                            'verified'              => ['cls' => 'fib-badge-success', 'label' => 'Verified User'],
                                            'pending'               => ['cls' => 'fib-badge-warning', 'label' => 'Pending Verification'],
                                            'requires_resubmission' => ['cls' => 'fib-badge-warning', 'label' => 'Needs ID Resubmit'],
                                            'rejected'              => ['cls' => 'fib-badge-danger',  'label' => 'Unverified'],
                                        ];
                                        $cvb = $cVBadges[$cVStatus] ?? $cVBadges['pending'];
                                        ?>
                                        <span class="fib-badge <?= $cvb['cls'] ?>"><?= $cvb['label'] ?></span>
                                    </div>

                                    <small style="display:block; color:var(--fib-muted); font-size:10.5px; margin-top:4px;">
                                        Submitted <?= date('M d, Y · g:i A', strtotime($claim['created_at'])) ?>
                                    </small>
                                </td>

                                <td style="max-width:340px;">
                                    <div style="font-size:12.5px; color:var(--fib-text); line-height:1.45; margin-bottom:8px;">
                                        <strong style="color:var(--fib-ink);">Statement of Ownership:</strong><br>
                                        <?= nl2br(htmlspecialchars($claim['message'])) ?>
                                    </div>

                                    <?php if (!empty($claim['evidence'])): ?>
                                        <div style="background:var(--fib-primary-soft); border-left:3px solid var(--fib-primary); padding:8px 10px; border-radius:var(--fib-radius-sm); font-size:12px; color:var(--fib-ink); margin-bottom:6px;">
                                            <strong style="color:var(--fib-primary-strong); display:inline-flex; align-items:center; gap:4px; margin-bottom:2px;">
                                                <?= renderIcon('lock', '', 12) ?> Confidential Proof Details:
                                            </strong><br>
                                            <?= nl2br(htmlspecialchars($claim['evidence'])) ?>
                                        </div>
                                    <?php endif; ?>

                                    <?= renderAlternativeEvidenceHtml($claim['alternative_evidence'] ?? null, !empty($claim['photo_unavailable']), true) ?>

                                    <?php if ($latestCReq || count($cRevs) > 1): ?>
                                        <details class="fib-details-box" style="margin-top:6px; margin-bottom:6px;">
                                            <summary style="font-size:11px; color:var(--fib-primary);">
                                                Info Request &amp; Revision History (<?= count($cReqs) ?> req &middot; <?= count($cRevs) ?> rev)
                                            </summary>
                                            <div class="fib-details-panel" style="font-size:11px; line-height:1.45;">
                                                <?php if ($latestCReq): ?>
                                                    <div style="border-bottom:1px dashed var(--fib-border); padding-bottom:5px;">
                                                        <strong>Info Request (<?= htmlspecialchars($latestCReq['reason_category']) ?> &middot; <?= date('M d, Y g:i A', strtotime($latestCReq['created_at'])) ?>):</strong><br>
                                                        <?= nl2br(htmlspecialchars($latestCReq['message'])) ?>
                                                        <?php if (!empty($latestCReq['verification_questions'])): ?>
                                                            <div style="margin-top:3px;"><strong>Questions:</strong> <?= htmlspecialchars($latestCReq['verification_questions']) ?></div>
                                                        <?php endif; ?>
                                                        <?php if (($latestCReq['status'] ?? '') === 'answered' && !empty($latestCReq['response_note'])): ?>
                                                            <div style="color:var(--fib-success-text); margin-top:3px;">
                                                                <strong>Claimant Response (<?= !empty($latestCReq['responded_at']) ? date('M d, Y g:i A', strtotime($latestCReq['responded_at'])) : 'Submitted' ?>):</strong> <?= htmlspecialchars($latestCReq['response_note']) ?>
                                                            </div>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endif; ?>
                                                <?php foreach (array_slice($cRevs, 0, 3) as $cRev): ?>
                                                    <div>
                                                        <strong>Rev #<?= (int)$cRev['revision_number'] ?></strong> (<?= date('M d g:i A', strtotime($cRev['created_at'])) ?>): <?= htmlspecialchars($cRev['change_summary']) ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </details>
                                    <?php endif; ?>

                                    <?php if (!empty($claim['attachment'])): ?>
                                        <?php $attFilename = basename($claim['attachment']); ?>
                                        <div style="margin-top:6px;">
                                            <a
                                                href="<?= BASE_URL ?>serve_file.php?type=claim_evidence&amp;file=<?= urlencode($attFilename) ?>"
                                                target="_blank"
                                                class="fib-btn fib-btn-soft fib-btn-xs"
                                            >
                                                <?= renderIcon('lock', '', 12) ?> View Initial Proof Attachment <?= renderIcon('arrow-up-right', '', 11) ?>
                                            </a>
                                        </div>
                                    <?php endif; ?>

                                    <?php if (!empty($claim['secondary_attachment'])): ?>
                                        <?php $att2Filename = basename($claim['secondary_attachment']); ?>
                                        <div style="margin-top:6px;">
                                            <a
                                                href="<?= BASE_URL ?>serve_file.php?type=claim_evidence&amp;file=<?= urlencode($att2Filename) ?>"
                                                target="_blank"
                                                class="fib-btn fib-btn-soft fib-btn-xs"
                                            >
                                                <?= renderIcon('lock', '', 12) ?> View Additional Proof Attachment <?= renderIcon('arrow-up-right', '', 11) ?>
                                            </a>
                                        </div>
                                    <?php endif; ?>

                                    <?php if (!empty($claim['evidence_submitted_at'])): ?>
                                        <div style="margin-top:6px; background:var(--fib-success-bg); padding:5px 8px; border-radius:var(--fib-radius-sm); font-size:11px; color:var(--fib-success-text); border:1px solid var(--fib-success-border);">
                                            <strong>Supplemental Evidence Submitted:</strong> <?= date('M d, Y g:i A', strtotime($claim['evidence_submitted_at'])) ?>
                                        </div>
                                    <?php elseif (!empty($claim['evidence_requested_at'])): ?>
                                        <div style="margin-top:6px; background:var(--fib-warning-bg); padding:5px 8px; border-radius:var(--fib-radius-sm); font-size:11px; color:var(--fib-warning-text); border:1px solid var(--fib-warning-border);">
                                            <strong>Awaiting Claimant Proof</strong> (requested <?= date('M d, Y', strtotime($claim['evidence_requested_at'])) ?>)
                                        </div>
                                    <?php endif; ?>

                                    <?php if (!empty($claim['review_notes'])): ?>
                                        <div style="margin-top:6px; background:var(--fib-warning-bg); padding:6px 10px; border-radius:var(--fib-radius-sm); font-size:11px; color:var(--fib-warning-text); border:1px solid var(--fib-warning-border);">
                                            <strong>Verification Notes:</strong> <?= htmlspecialchars($claim['review_notes']) ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if (!empty($claim['release_notes'])): ?>
                                        <div style="margin-top:6px; background:var(--fib-info-bg); padding:6px 10px; border-radius:var(--fib-radius-sm); font-size:11px; color:var(--fib-info-text); border:1px solid var(--fib-info-border);">
                                            <strong>Release Confirmation:</strong> <?= htmlspecialchars($claim['release_notes']) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <span class="fib-badge <?= $badge['cls'] ?>">
                                        <?= $badge['label'] ?>
                                    </span>
                                    <?php if ($status === 'under_verification' && !empty($claim['verifier_name'])): ?>
                                        <div style="font-size:11px; color:var(--fib-muted); margin-top:6px; line-height:1.4;">
                                            Reviewer: <?= htmlspecialchars($claim['verifier_name']) ?>
                                        </div>
                                    <?php elseif ($status === 'completed' && !empty($claim['released_at'])): ?>
                                        <div style="font-size:11px; color:var(--fib-muted); margin-top:6px; line-height:1.4;">
                                            Released: <?= date('M d, Y', strtotime($claim['released_at'])) ?><br>
                                            To: <?= htmlspecialchars($claim['released_to'] ?? $claim['claimant_name']) ?><?= !empty($claim['released_to_id_number']) ? ' (' . htmlspecialchars($claim['released_to_id_number']) . ')' : '' ?><br>
                                            By: <?= htmlspecialchars($claim['releaser_name'] ?? 'SSG Custodian') ?>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <div style="display:flex; flex-direction:column; gap:6px; min-width:165px;">

                                        <?php if ($isClaimResubmitted): ?>
                                            <span class="fib-badge fib-badge-info" style="font-size:10.5px; text-align:center;">Resubmitted &mdash; Review Updates</span>
                                        <?php endif; ?>

                                        <?php if (in_array($claim['status'], ['pending', 'needs_information'], true)): ?>
                                            <form method="POST">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="id" value="<?= (int)$claim['id'] ?>">
                                                <input type="hidden" name="action" value="start_verification">
                                                <button type="submit" class="fib-btn fib-btn-outline fib-btn-xs fib-btn-block">
                                                    <?= $claim['status'] === 'needs_information' ? 'Continue Verification' : 'Start Verification' ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                        <?php if (in_array($claim['status'], ['pending', 'needs_information', 'under_verification'], true)): ?>
                                            <form method="POST">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="id" value="<?= (int)$claim['id'] ?>">
                                                <input type="hidden" name="action" value="approve">
                                                <button
                                                    type="submit"
                                                    class="fib-btn fib-btn-success fib-btn-xs fib-btn-block"
                                                    data-confirm-message="Approve ownership verification? Claimant will be notified to collect the item at the SSG Office."
                                                >
                                                    Approve for Collection
                                                </button>
                                            </form>

                                            <details class="fib-details-box">
                                                <summary style="color:var(--fib-warning-text);">Request Additional Information...</summary>
                                                <form method="POST" class="fib-details-panel">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="id" value="<?= (int)$claim['id'] ?>">
                                                    <input type="hidden" name="action" value="request_info">
                                                    <select name="reason_category" class="fib-select" style="padding:5px 7px; font-size:11.5px;" aria-label="Reason category for Claim #<?= (int)$claim['id'] ?>">
                                                        <option value="Ownership Clarification Needed">Ownership Clarification Needed</option>
                                                        <option value="Additional Identifying Details">Additional Identifying Details</option>
                                                        <option value="Verification Questions Required">Verification Questions Required</option>
                                                        <option value="Proof Attachment Unclear">Proof Attachment Unclear</option>
                                                        <option value="Other">Other</option>
                                                    </select>
                                                    <input type="text" name="specific_fields_needed" class="fib-input" style="padding:5px 7px; font-size:11.5px;" placeholder="Fields needed (e.g. receipt, contents)..." maxlength="255">
                                                    <textarea name="verification_questions" rows="2" class="fib-textarea" style="padding:6px 8px; font-size:11.5px;" placeholder="Verification questions for claimant (optional)..." maxlength="600"></textarea>
                                                    <textarea name="admin_notes" rows="2" class="fib-textarea" style="padding:6px 8px; font-size:12px;" placeholder="Request message to claimant..." aria-label="Information request message for Claim #<?= (int)$claim['id'] ?>" maxlength="500" required></textarea>
                                                    <button type="submit" class="fib-btn fib-btn-warning fib-btn-xs">
                                                        Send Info Request
                                                    </button>
                                                </form>
                                            </details>

                                            <details class="fib-details-box">
                                                <summary style="color:var(--fib-warning-text);">Request more proof...</summary>
                                                <form method="POST" class="fib-details-panel">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="id" value="<?= (int)$claim['id'] ?>">
                                                    <input type="hidden" name="action" value="request_evidence">
                                                    <input type="text" name="admin_notes" class="fib-input" style="padding:6px 8px; font-size:12px;" placeholder="What proof is needed..." aria-label="Additional proof requested for Claim #<?= (int)$claim['id'] ?>" maxlength="500" required>
                                                    <button type="submit" class="fib-btn fib-btn-warning fib-btn-xs">
                                                        Request Proof
                                                    </button>
                                                </form>
                                            </details>

                                            <details class="fib-details-box">
                                                <summary style="color:var(--fib-danger-text);">Reject claim...</summary>
                                                <form method="POST" class="fib-details-panel">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="id" value="<?= (int)$claim['id'] ?>">
                                                    <input type="hidden" name="action" value="reject">
                                                    <input type="text" name="admin_notes" class="fib-input" style="padding:6px 8px; font-size:12px;" placeholder="Reason for rejection..." aria-label="Rejection reason for Claim #<?= (int)$claim['id'] ?>" maxlength="500" required>
                                                    <button type="submit" class="fib-btn fib-btn-danger fib-btn-xs">
                                                        Confirm Reject
                                                    </button>
                                                </form>
                                            </details>
                                        <?php endif; ?>

                                        <?php if ($claim['status'] === 'approved'): ?>
                                            <details class="fib-details-box">
                                                <summary class="fib-btn fib-btn-primary fib-btn-xs fib-btn-block" style="list-style:none;">
                                                    Confirm Physical Release
                                                </summary>
                                                <form method="POST" class="fib-details-panel" data-confirm-message="Confirm claimant presented their valid CTU ID in person and physically received the item?">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="id" value="<?= (int)$claim['id'] ?>">
                                                    <input type="hidden" name="action" value="complete">
                                                    <span style="font-size:11px; color:var(--fib-ink); font-weight:700;">Released To (Full Name):</span>
                                                    <input
                                                        type="text"
                                                        name="released_to"
                                                        class="fib-input"
                                                        style="padding:6px 8px; font-size:12px;"
                                                        value="<?= htmlspecialchars($claim['claimant_name']) ?>"
                                                        aria-label="Recipient full name for Claim #<?= (int)$claim['id'] ?>"
                                                        maxlength="120"
                                                        required
                                                    >
                                                    <span style="font-size:11px; color:var(--fib-ink); font-weight:700;">CTU ID Number Presented:</span>
                                                    <input
                                                        type="text"
                                                        name="released_to_id_number"
                                                        class="fib-input"
                                                        style="padding:6px 8px; font-size:12px;"
                                                        value="<?= htmlspecialchars($claim['claimant_student_id'] ?? '') ?>"
                                                        placeholder="e.g. CTU-2026-0001"
                                                        aria-label="CTU ID number presented for Claim #<?= (int)$claim['id'] ?>"
                                                        maxlength="60"
                                                        required
                                                    >
                                                    <span style="font-size:11px; color:var(--fib-ink); font-weight:700;">Handover Notes:</span>
                                                    <input
                                                        type="text"
                                                        name="release_notes"
                                                        class="fib-input"
                                                        style="padding:6px 8px; font-size:12px;"
                                                        placeholder="e.g. Verified physical ID &amp; signed SSG release log"
                                                        aria-label="Physical handover notes for Claim #<?= (int)$claim['id'] ?>"
                                                        maxlength="200"
                                                        required
                                                    >
                                                    <button type="submit" class="fib-btn fib-btn-success fib-btn-xs">
                                                        Complete Release <?= renderIcon('check', '', 12) ?>
                                                    </button>
                                                </form>
                                            </details>

                                            <?php if (isAdmin()): ?>
                                                <details class="fib-details-box">
                                                    <summary style="color:var(--fib-danger-text);">Revoke approval...</summary>
                                                    <form method="POST" class="fib-details-panel" data-confirm-message="Revoke approval for Claim #<?= (int)$claim['id'] ?>? This will cancel the claimant's reservation so another verified claim may be reviewed.">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="id" value="<?= (int)$claim['id'] ?>">
                                                        <input type="hidden" name="action" value="revoke_approval">
                                                        <span style="font-size:11px; color:var(--fib-danger-text); font-weight:700;">Revocation Reason (Required):</span>
                                                        <input
                                                            type="text"
                                                            name="admin_notes"
                                                            class="fib-input"
                                                            style="padding:6px 8px; font-size:12px;"
                                                            placeholder="e.g. Uncollected past grace period"
                                                            aria-label="Revocation reason for Claim #<?= (int)$claim['id'] ?>"
                                                            minlength="5"
                                                            maxlength="500"
                                                            required
                                                        >
                                                        <label style="display:flex; align-items:flex-start; gap:6px; font-size:11px; color:var(--fib-ink); cursor:pointer; line-height:1.35;">
                                                            <input type="checkbox" name="confirm_revoke" value="1" required style="margin-top:2px;">
                                                            <span>Confirm revoking Claim #<?= (int)$claim['id'] ?> approval before physical release.</span>
                                                        </label>
                                                        <button type="submit" class="fib-btn fib-btn-danger fib-btn-xs">
                                                            Confirm Revoke Approval
                                                        </button>
                                                    </form>
                                                </details>
                                            <?php else: ?>
                                                <div style="font-size:11px; color:var(--fib-muted); line-height:1.35;">
                                                    To revoke an uncollected approval on Claim #<?= (int)$claim['id'] ?>, escalate to a System Administrator.
                                                </div>
                                            <?php endif; ?>
                                        <?php endif; ?>

                                        <a
                                            href="print_claim_verification.php?claim_id=<?= (int)$claim['id'] ?>"
                                            target="_blank"
                                            class="fib-btn fib-btn-outline fib-btn-xs fib-btn-block"
                                        >
                                            <?= renderIcon('printer', '', 12) ?> Verification Record
                                        </a>

                                        <?php if ($claim['status'] === 'approved'): ?>
                                            <a
                                                href="print_receipt.php?claim_id=<?= (int)$claim['id'] ?>"
                                                target="_blank"
                                                class="fib-btn fib-btn-soft fib-btn-xs fib-btn-block"
                                            >
                                                <?= renderIcon('printer', '', 12) ?> Collection Slip
                                            </a>
                                        <?php elseif ($claim['status'] === 'completed'): ?>
                                            <a
                                                href="print_receipt.php?claim_id=<?= (int)$claim['id'] ?>&amp;doc=release"
                                                target="_blank"
                                                class="fib-btn fib-btn-soft fib-btn-xs fib-btn-block"
                                            >
                                                <?= renderIcon('printer', '', 12) ?> Release Receipt
                                            </a>
                                        <?php endif; ?>

                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($totalPages > 1): ?>
            <div class="fib-pagination" style="padding:14px 22px; border-top:1px solid var(--fib-border); margin-top:0;">
                <span class="fib-page-info">Showing <?= count($claims) ?> of <?= $totalMatching ?> claim(s) &middot; Page <?= $page ?> of <?= $totalPages ?></span>
                <div class="fib-page-links">
                    <?php if ($page > 1): ?>
                        <a class="fib-page-btn" href="claims.php?<?= htmlspecialchars(http_build_query($claimsQueryBase + ['page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>">&larr; Prev</a>
                    <?php else: ?>
                        <span class="fib-page-btn disabled">&larr; Prev</span>
                    <?php endif; ?>
                    <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                        <a class="fib-page-btn <?= $p === $page ? 'active' : '' ?>" href="claims.php?<?= htmlspecialchars(http_build_query($claimsQueryBase + ['page' => $p]), ENT_QUOTES, 'UTF-8') ?>"><?= $p ?></a>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages): ?>
                        <a class="fib-page-btn" href="claims.php?<?= htmlspecialchars(http_build_query($claimsQueryBase + ['page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>">Next &rarr;</a>
                    <?php else: ?>
                        <span class="fib-page-btn disabled">Next &rarr;</span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
