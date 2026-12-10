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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token invalid or expired. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'bulk_approve' || $action === 'bulk_hide') {
            $selected = $_POST['selected_ids'] ?? [];
            if (!is_array($selected)) {
                $selected = [];
            }
            $targetIds = array_values(array_filter(array_map('intval', $selected), fn($v) => $v > 0));

            if (empty($targetIds)) {
                $error = 'Please select at least one report using the checkboxes to perform bulk actions.';
            } else {
                $targetStatus = ($action === 'bulk_approve') ? 'approved' : 'hidden';
                $inQuery = implode(',', array_fill(0, count($targetIds), '?'));

                try {
                    $pdo->beginTransaction();
                    $fetchStmt = $pdo->prepare(
                        "SELECT id, user_id, title, type, category, description, identifying_features, location, item_date,
                                status, custody_status, disposition_status, received_by, received_at, published_at,
                                (SELECT COUNT(*) FROM claims c WHERE c.item_id = items.id AND c.status = 'approved') AS approved_claims_count
                         FROM items
                         WHERE id IN ($inQuery)
                         FOR UPDATE"
                    );
                    $fetchStmt->execute($targetIds);
                    $allSelected = $fetchStmt->fetchAll(PDO::FETCH_ASSOC);

                    $terminalDispositions = ['archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'];
                    $itemsToUpdate = array_values(array_filter($allSelected, function ($row) use ($targetStatus, $terminalDispositions) {
                        $st = strtolower((string)$row['status']);
                        $disp = (string)($row['disposition_status'] ?? '');
                        $isFoundRow = strtolower(trim((string)$row['type'])) === 'found';
                        if (in_array($disp, $terminalDispositions, true)) {
                            return false;
                        }
                        if ($targetStatus === 'approved') {
                            // Found items cannot be published unless physically received by SSG
                            if ($isFoundRow && (empty($row['received_at']) || empty($row['received_by']))) {
                                return false;
                            }
                            return $st === 'pending' || ($isFoundRow && $st === 'hidden' && ($row['custody_status'] ?? '') === 'in_custody');
                        }
                        if ((int)($row['approved_claims_count'] ?? 0) > 0 || ($row['custody_status'] ?? '') === 'ready_for_release') {
                            return false;
                        }
                        return in_array($st, ['pending', 'approved'], true);
                    }));

                    if (!empty($itemsToUpdate)) {
                        $approveFoundStmt = $pdo->prepare(
                            "UPDATE items
                             SET status = 'approved',
                                 custody_status = 'published',
                                 published_by = ?,
                                 published_at = COALESCE(published_at, NOW()),
                                 reviewed_by = ?,
                                 reviewed_at = NOW(),
                                 updated_by = ?,
                                 updated_at = NOW()
                             WHERE id = ? AND received_at IS NOT NULL AND received_by IS NOT NULL"
                        );
                        $approveLostStmt = $pdo->prepare(
                            "UPDATE items
                             SET status = 'approved',
                                 custody_status = 'none',
                                 reviewed_by = ?,
                                 reviewed_at = NOW(),
                                 updated_by = ?,
                                 updated_at = NOW()
                             WHERE id = ?"
                        );
                        $hideStmt = $pdo->prepare(
                            "UPDATE items
                             SET status = 'hidden',
                                 custody_status = ?,
                                 reviewed_by = ?,
                                 reviewed_at = NOW(),
                                 updated_by = ?,
                                 updated_at = NOW()
                             WHERE id = ?"
                        );

                        $actorId = currentUserId();
                        foreach ($itemsToUpdate as $it) {
                            $isFound = strtolower(trim((string)$it['type'])) === 'found';
                            if ($targetStatus === 'approved') {
                                if ($isFound) {
                                    $approveFoundStmt->execute([$actorId, $actorId, $actorId, (int)$it['id']]);
                                } else {
                                    $approveLostStmt->execute([$actorId, $actorId, (int)$it['id']]);
                                }
                                createNotification(
                                    $pdo,
                                    (int)$it['user_id'],
                                    "Your report \"{$it['title']}\" has been approved and published to the campus board.",
                                    (int)$it['id'],
                                    'item.php?id=' . (int)$it['id'],
                                    'Report Approved & Published',
                                    true
                                );
                                $it['status'] = 'approved';
                                findAndNotifyPossibleMatches($pdo, $it);
                            } else {
                                $nextCustody = $isFound ? 'in_custody' : 'none';
                                $hideStmt->execute([$nextCustody, $actorId, $actorId, (int)$it['id']]);
                                createNotification(
                                    $pdo,
                                    (int)$it['user_id'],
                                    "Your report \"{$it['title']}\" has been moved off the public board by the CTU SSG Office.",
                                    (int)$it['id'],
                                    'my_reports.php',
                                    'Report Hidden from Public Board',
                                    true
                                );
                            }
                        }

                        logAudit($pdo, $actorId, $action, 'item', 0, "{$actorLabel} performed {$action} on " . count($itemsToUpdate) . " eligible record(s)");
                        $pdo->commit();
                        $skippedCount = count($allSelected) - count($itemsToUpdate);
                        $success = "Updated " . count($itemsToUpdate) . " eligible record(s) to " . ucfirst($targetStatus) . ($skippedCount > 0 ? " ({$skippedCount} ineligible or claim-locked record(s) skipped)." : '.');
                    } else {
                        $pdo->rollBack();
                        $error = $targetStatus === 'approved'
                            ? 'None of the selected records are pending or eligible for publication.'
                            : 'None of the selected records can be hidden (disposed or claim-approved items cannot be hidden).';
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $error = 'Failed to execute bulk action. Please try again.';
                }
            }
        } else {
            $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
            $rejectionReason = trim($_POST['rejection_reason'] ?? '');
            $adminNotes = trim($_POST['admin_notes'] ?? '');

            $statuses = [
                'receive_custody' => 'hidden',
                'approve'         => 'approved',
                'reject'          => 'rejected',
                'hide'            => 'hidden',
                'return'          => 'returned',
                'request_info'    => 'needs_information',
            ];

            if (!$id || !isset($statuses[$action])) {
                $error = 'Invalid report or action specified.';
            } elseif ($action === 'request_info' && $adminNotes === '') {
                $error = 'Please specify what additional information or clarification is needed.';
            } else {
                $reasonCat = trim((string)($_POST['reason_category'] ?? 'Additional Details Needed'));
                $specificFields = trim((string)($_POST['specific_fields_needed'] ?? ''));
                $photoRequested = strtolower(trim((string)($_POST['photo_requested'] ?? 'optional')));
                if (!in_array($photoRequested, ['required', 'optional', 'not_needed'], true)) {
                    $photoRequested = 'optional';
                }

                try {
                    $pdo->beginTransaction();

                    $stmt = $pdo->prepare(
                        "SELECT items.id, items.user_id, items.title, items.type, items.category, items.description,
                                items.identifying_features, items.location, items.item_date, items.status,
                                items.custody_status, items.review_notes, items.disposition_status,
                                items.received_by, items.received_at,
                                (SELECT COUNT(*) FROM claims c WHERE c.item_id = items.id AND c.status = 'approved') AS approved_claims_count
                         FROM items
                         WHERE items.id = ?
                         FOR UPDATE"
                    );
                    $stmt->execute([$id]);
                    $item = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$item) {
                        $pdo->rollBack();
                        $error = 'Record not found.';
                    } else {
                        $currentStatus = strtolower((string)$item['status']);
                        $isFoundItem = strtolower(trim((string)$item['type'])) === 'found';
                        $isPhysicallyReceived = !empty($item['received_at']) && !empty($item['received_by']);
                        $isDisposed = in_array((string)($item['disposition_status'] ?? ''), ['archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'], true);
                        $hasApprovedClaim = ((int)($item['approved_claims_count'] ?? 0) > 0 || ($item['custody_status'] ?? '') === 'ready_for_release');
                        $allowed = false;
                        $blockReason = '';

                        if (!$isDisposed) {
                            $canPublishInventory = ($action === 'approve' && $isFoundItem && $currentStatus === 'hidden' && ($item['custody_status'] ?? '') === 'in_custody');
                            if ($action === 'receive_custody') {
                                $allowed = $isFoundItem && !$isPhysicallyReceived && in_array($currentStatus, ['pending', 'hidden'], true);
                            } elseif ($action === 'approve') {
                                if ($isFoundItem && !$isPhysicallyReceived) {
                                    $allowed = false;
                                    $blockReason = "Found item #{$id} cannot be published before physical receipt at the SSG Office is logged. Record physical surrender first.";
                                } else {
                                    $allowed = in_array($currentStatus, ['pending', 'needs_information'], true) || $canPublishInventory;
                                }
                            } elseif (in_array($action, ['reject', 'request_info'], true)) {
                                $allowed = in_array($currentStatus, ['pending', 'needs_information'], true);
                            } elseif ($action === 'hide') {
                                $allowed = in_array($currentStatus, ['pending', 'needs_information', 'approved'], true) && !$hasApprovedClaim;
                            } elseif ($action === 'return') {
                                if ($isFoundItem) {
                                    $allowed = false;
                                    $blockReason = "Found item #{$id} cannot be released directly without an approved ownership claim. Complete verification & physical handover in Claim Verification.";
                                } else {
                                    $allowed = ($currentStatus === 'approved');
                                }
                            }
                        }

                        if (!$allowed) {
                            $pdo->rollBack();
                            if ($blockReason !== '') {
                                $error = $blockReason;
                            } elseif ($action === 'hide' && $hasApprovedClaim) {
                                $error = "Cannot hide record #{$id} because it already has an approved claim awaiting release at the SSG Office.";
                            } else {
                                $error = "Action '{$action}' is not allowed while record #{$id} is in '" . ucwords(str_replace('_', ' ', $currentStatus)) . "'" . ($isDisposed ? ' (disposed)' : '') . ' state.';
                            }
                        } else {
                            $newStatus = $statuses[$action];
                            $reporterId = (int)$item['user_id'];
                            $title = $item['title'];
                            $isFound = $isFoundItem;
                            $actorId = currentUserId();

                            if ($action === 'receive_custody') {
                                $stmt = $pdo->prepare(
                                    "UPDATE items
                                     SET status = 'hidden',
                                         custody_status = 'in_custody',
                                         received_by = COALESCE(received_by, ?),
                                         received_at = COALESCE(received_at, NOW()),
                                         updated_by = ?,
                                         updated_at = NOW()
                                     WHERE id = ?"
                                );
                                $stmt->execute([$actorId, $actorId, $id]);
                            } elseif ($action === 'approve') {
                                if ($isFound) {
                                    $stmt = $pdo->prepare(
                                        "UPDATE items
                                         SET status = 'approved',
                                             custody_status = 'published',
                                             published_by = ?,
                                             published_at = COALESCE(published_at, NOW()),
                                             reviewed_by = ?,
                                             reviewed_at = NOW(),
                                             updated_by = ?,
                                             updated_at = NOW()
                                         WHERE id = ? AND received_at IS NOT NULL AND received_by IS NOT NULL AND (status IN ('pending', 'needs_information') OR (status = 'hidden' AND custody_status = 'in_custody'))"
                                    );
                                    $stmt->execute([$actorId, $actorId, $actorId, $id]);
                                } else {
                                    $stmt = $pdo->prepare(
                                        "UPDATE items
                                         SET status = 'approved',
                                             custody_status = 'none',
                                             reviewed_by = ?,
                                             reviewed_at = NOW(),
                                             updated_by = ?,
                                             updated_at = NOW()
                                         WHERE id = ? AND status IN ('pending', 'needs_information')"
                                    );
                                    $stmt->execute([$actorId, $actorId, $id]);
                                }
                                $pdo->prepare("UPDATE information_requests SET status = 'closed' WHERE entity_type = 'item' AND entity_id = ? AND status = 'open'")->execute([$id]);
                            } elseif ($action === 'reject') {
                                $note = $rejectionReason !== '' ? $rejectionReason : 'Does not comply with campus lost-and-found guidelines.';
                                $nextCustody = ($isFound && !empty($item['received_at'])) ? 'in_custody' : 'none';
                                $stmt = $pdo->prepare("UPDATE items SET status = ?, custody_status = ?, review_notes = ?, reviewed_by = ?, reviewed_at = NOW(), updated_by = ?, updated_at = NOW() WHERE id = ? AND status IN ('pending', 'needs_information')");
                                $stmt->execute([$newStatus, $nextCustody, $note, $actorId, $actorId, $id]);
                                $pdo->prepare("UPDATE information_requests SET status = 'closed' WHERE entity_type = 'item' AND entity_id = ? AND status = 'open'")->execute([$id]);
                            } elseif ($action === 'request_info') {
                                $safeNote = mb_substr($adminNotes, 0, 500);
                                $combinedNote = ($item['review_notes'] ? $item['review_notes'] . " | " : "") . "[Info Requested by {$actorLabel}]: " . $safeNote;
                                $stmt = $pdo->prepare(
                                    "UPDATE items
                                     SET status = 'needs_information',
                                         review_notes = ?,
                                         info_request_note = ?,
                                         info_requested_at = NOW(),
                                         info_requested_by = ?,
                                         reviewed_by = ?,
                                         reviewed_at = NOW(),
                                         updated_by = ?,
                                         updated_at = NOW()
                                     WHERE id = ? AND status IN ('pending', 'needs_information')"
                                );
                                $stmt->execute([$combinedNote, $safeNote, $actorId, $actorId, $actorId, $id]);
                                createInformationRequest($pdo, 'item', $id, $actorId, $reasonCat, $safeNote, $specificFields ?: null, $photoRequested, null);
                            } elseif ($action === 'hide') {
                                $nextCustody = $isFound ? 'in_custody' : 'none';
                                $stmt = $pdo->prepare('UPDATE items SET status = ?, custody_status = ?, reviewed_by = ?, reviewed_at = NOW(), updated_by = ?, updated_at = NOW() WHERE id = ?');
                                $stmt->execute([$newStatus, $nextCustody, $actorId, $actorId, $id]);
                            } else {
                                $nextCustody = $isFound ? 'released' : 'none';
                                $stmt = $pdo->prepare(
                                    "UPDATE items
                                     SET status = 'returned',
                                         custody_status = ?,
                                         released_by = COALESCE(released_by, ?),
                                         released_at = COALESCE(released_at, NOW()),
                                         reviewed_by = ?,
                                         reviewed_at = NOW(),
                                         updated_by = ?,
                                         updated_at = NOW()
                                     WHERE id = ?"
                                );
                                $stmt->execute([$nextCustody, $actorId, $actorId, $actorId, $id]);
                            }

                            if ($action === 'return') {
                                notifyOnItemReturned($pdo, $item, $actorId);
                            } else {
                                $titles = [
                                    'receive_custody' => 'Surrendered Item Physically Logged',
                                    'approve'         => 'Report Approved & Published',
                                    'reject'          => 'Report Rejected',
                                    'request_info'    => 'Additional Info Requested',
                                    'hide'            => 'Report Hidden',
                                ];

                                $messages = [
                                    'receive_custody' => "The CTU SSG Office has physically logged custody of \"$title\" (Ref #{$id}) into internal inventory.",
                                    'approve'         => "Your item report \"$title\" has been approved and published on the campus board." . ($adminNotes !== '' ? " Note: $adminNotes" : ''),
                                    'reject'          => "Your item report \"$title\" was rejected." . ($rejectionReason !== '' ? " Reason: $rejectionReason" : " Please coordinate with the SSG Office."),
                                    'request_info'    => "CTU {$actorLabel} reviewed your report \"$title\" and requested additional details (" . $reasonCat . "): " . ($adminNotes ?: "Please provide clearer identifying details."),
                                    'hide'            => "Your item report \"$title\" has been hidden from public view by the CTU SSG Office." . ($adminNotes !== '' ? " Note: $adminNotes" : ''),
                                ];

                                $targetLink = ($action === 'approve')
                                    ? 'item.php?id=' . (int)$id
                                    : (($action === 'request_info' && !$isFound) ? 'report.php?edit_id=' . (int)$id : 'my_reports.php');

                                createNotification(
                                    $pdo,
                                    $reporterId,
                                    $messages[$action],
                                    (int)$id,
                                    $targetLink,
                                    $titles[$action],
                                    $action !== 'request_info'
                                );
                            }

                            $auditActionName = $action === 'receive_custody' ? 'ssg_receive_item' : "item_{$action}";
                            logAudit($pdo, $actorId, $auditActionName, 'item', (int)$id, "{$actorLabel} {$action} record: {$title}");

                            if ($action === 'approve') {
                                $item['status'] = 'approved';
                                findAndNotifyPossibleMatches($pdo, $item);
                            }

                            $pdo->commit();

                            if ($action === 'request_info') {
                                sendUserEventEmail($pdo, $reporterId, [
                                    'event_key'   => 'report_needs_info',
                                    'entity_type' => 'item',
                                    'entity_id'   => (int)$id,
                                    'subject'     => "Action Required: Additional Details Needed for Report #{$id} — FindItBack",
                                    'badge'       => 'Needs Information',
                                    'headline'    => 'Administrator Requested Additional Information',
                                    'intro'       => "Your report \"{$title}\" requires additional clarification or identifying details before review can be finalized.",
                                    'details'     => [
                                        'Report ID'        => '#' . $id,
                                        'Item'             => $title,
                                        'Reason Category'  => $reasonCat,
                                        'Suggested Fields' => $specificFields ?: 'General clarification',
                                        'Photo Guidance'   => ucwords(str_replace('_', ' ', $photoRequested)),
                                    ],
                                    'action_note' => $adminNotes,
                                    'cta_label'   => 'Edit & Resubmit Report',
                                    'cta_path'    => !$isFound ? 'report.php?edit_id=' . (int)$id : 'my_reports.php',
                                    'dedup_key'   => '',
                                ]);
                            } elseif ($action === 'approve') {
                                sendUserEventEmail($pdo, $reporterId, [
                                    'event_key'   => 'report_approved',
                                    'entity_type' => 'item',
                                    'entity_id'   => (int)$id,
                                    'subject'     => "Report Approved (#{$id}): {$title} — FindItBack",
                                    'badge'       => 'Approved & Published',
                                    'headline'    => 'Your Report Is Live on the Campus Board',
                                    'intro'       => "Your report \"{$title}\" passed screening and is now visible on the FindItBack campus registry.",
                                    'details'     => ['Report ID' => '#' . $id, 'Item' => $title, 'Status' => 'Approved'],
                                    'cta_label'   => 'View Public Listing',
                                    'cta_path'    => 'item.php?id=' . (int)$id,
                                    'dedup_key'   => "report_approved_{$id}",
                                ]);
                            } elseif ($action === 'reject') {
                                sendUserEventEmail($pdo, $reporterId, [
                                    'event_key'   => 'report_rejected',
                                    'entity_type' => 'item',
                                    'entity_id'   => (int)$id,
                                    'subject'     => "Report Status Update (#{$id}): {$title} — FindItBack",
                                    'badge'       => 'Report Rejected',
                                    'headline'    => 'Your Item Report Was Not Approved',
                                    'intro'       => "Your report \"{$title}\" was rejected during administrative screening.",
                                    'action_note' => $rejectionReason !== '' ? $rejectionReason : 'Please coordinate with the SSG Office.',
                                    'cta_label'   => 'View My Reports',
                                    'cta_path'    => 'my_reports.php',
                                    'dedup_key'   => "report_rejected_{$id}",
                                ]);
                            } elseif ($action === 'return') {
                                sendUserEventEmail($pdo, $reporterId, [
                                    'event_key'   => 'item_returned_reporter',
                                    'entity_type' => 'item',
                                    'entity_id'   => (int)$id,
                                    'subject'     => "Item Marked Returned (#{$id}): {$title} — FindItBack",
                                    'badge'       => 'Returned / Resolved',
                                    'headline'    => 'Your Reported Item Has Been Marked Returned',
                                    'intro'       => "Your report \"{$title}\" has been officially resolved and marked returned.",
                                    'cta_label'   => 'View My Reports',
                                    'cta_path'    => 'my_reports.php',
                                    'dedup_key'   => "item_returned_{$id}",
                                ]);
                            }

                            $success = $action === 'receive_custody'
                                ? "Found item #{$id} physically received into SSG Office inventory."
                                : ($action === 'request_info'
                                    ? "Record #{$id} set to Needs Information and notification sent to the submitter."
                                    : "Record #{$id} updated to " . ucfirst($newStatus) . ".");
                        }
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Custodian item action failed: ' . $e->getMessage());
                    $error = 'The action could not be completed. Please try again.';
                }
            }
        }
    }
}

// Search and filter parameters
$filterStatus = trim($_GET['status'] ?? '');
$filterType = trim($_GET['type'] ?? '');
$filterCustody = trim($_GET['custody_status'] ?? '');
$search = trim($_GET['search'] ?? '');

$whereSql = " WHERE 1=1";
$params = [];

if ($filterStatus !== '') {
    $whereSql .= " AND items.status = ?";
    $params[] = $filterStatus;
}

if ($filterType !== '') {
    $whereSql .= " AND items.type = ?";
    $params[] = $filterType;
}

if ($filterCustody !== '') {
    $whereSql .= " AND items.custody_status = ?";
    $params[] = $filterCustody;
}

if ($search !== '') {
    $whereSql .= " AND (items.title LIKE ? ESCAPE '!' OR items.location LIKE ? ESCAPE '!' OR users.name LIKE ? ESCAPE '!' OR COALESCE(items.storage_location, '') LIKE ? ESCAPE '!' OR COALESCE(items.finder_name, '') LIKE ? ESCAPE '!' OR CAST(items.id AS CHAR) = ?)";
    $term = '%' . escapeLike($search) . '%';
    array_push($params, $term, $term, $term, $term, $term, $search);
}

$countQuery = "SELECT COUNT(*) FROM items JOIN users ON items.user_id = users.id" . $whereSql;
$countStmt = $pdo->prepare($countQuery);
$countStmt->execute($params);
$totalMatching = (int)$countStmt->fetchColumn();

$perPage = 15;
$totalPages = max(1, (int)ceil($totalMatching / $perPage));
$page = max(1, (int)($_GET['page'] ?? 1));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$query = "SELECT items.*,
                 users.name AS reporter, users.email AS reporter_email, users.student_id AS reporter_student_id,
                 users.user_type AS reporter_user_type, users.contact_number AS reporter_contact,
                 users.college_department AS reporter_college, users.academic_program AS reporter_program,
                 users.year_level AS reporter_year_level, users.section AS reporter_section,
                 users.department_office AS reporter_dept_office, users.position AS reporter_position,
                 users.verification_status AS reporter_verification_status,
                 rec.name AS receiver_name,
                 pub.name AS publisher_name,
                 rel.name AS releaser_name
          FROM items
          JOIN users ON items.user_id = users.id
          LEFT JOIN users rec ON items.received_by = rec.id
          LEFT JOIN users pub ON items.published_by = pub.id
          LEFT JOIN users rel ON items.released_by = rel.id"
       . $whereSql . " ORDER BY items.created_at DESC LIMIT " . (int)$perPage . " OFFSET " . (int)$offset;

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch per-item claim review/approval counts for clear custody status badges
$claimCountsByItem = [];
$itemInfoHistory = [];
$itemRevisionHistory = [];
if (!empty($items)) {
    $loadedItemIds = array_values(array_map(static fn($r) => (int)$r['id'], $items));
    $cPlaceholders = implode(',', array_fill(0, count($loadedItemIds), '?'));
    $cStmt = $pdo->prepare(
        "SELECT item_id,
                COALESCE(SUM(status IN ('pending', 'needs_information', 'under_verification')), 0) AS review_cnt,
                COALESCE(SUM(status = 'approved'), 0) AS approved_cnt
         FROM claims
         WHERE item_id IN ({$cPlaceholders})
         GROUP BY item_id"
    );
    $cStmt->execute($loadedItemIds);
    foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
        $claimCountsByItem[(int)$cRow['item_id']] = [
            'review'   => (int)$cRow['review_cnt'],
            'approved' => (int)$cRow['approved_cnt'],
        ];
    }
    $itemInfoHistory = fetchEntityInfoRequests($pdo, 'item', $loadedItemIds);
    $itemRevisionHistory = fetchEntityRevisions($pdo, 'item', $loadedItemIds);
}

// Statement to detect possible duplicates
$dupCheckStmt = $pdo->prepare("
    SELECT id, title, type, category, status
    FROM items
    WHERE id != ?
      AND category = ?
      AND (
          LOWER(title) LIKE ? ESCAPE '!'
          OR (location != '' AND LOWER(location) = LOWER(?))
      )
    LIMIT 1
");

// Counts
$totalReports = (int)$pdo->query('SELECT COUNT(*) FROM items')->fetchColumn();
$inCustodyCount = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE LOWER(TRIM(type)) = 'found' AND custody_status = 'in_custody'")->fetchColumn();
$pendingCount = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE status = 'pending'")->fetchColumn();
$needsInfoCount = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE status = 'needs_information'")->fetchColumn();
$approvedCount = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE status = 'approved' AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))")->fetchColumn();
$returnedCount = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE status = 'returned'")->fetchColumn();

$pageTitle = 'Found Inventory & Reports - FindItBack';
$footerMode = 'none';
require __DIR__ . '/../includes/header.php';
?>

<div class="fib-page fib-page-wide">

    <header class="fib-page-header">
        <div>
            <span class="fib-eyebrow">SSG Custody &amp; Moderation</span>
            <h1 class="fib-page-title">Found Inventory &amp; Lost Reports</h1>
            <p class="fib-page-subtitle">Manage physically surrendered found belongings in SSG Office custody, publish verified listings, and review student lost reports.</p>
        </div>

        <div class="fib-header-actions">
            <a href="receive_item.php" class="fib-btn fib-btn-primary fib-btn-sm">
                + Receive Found Item
            </a>
            <a
                href="print_inventory.php?status=<?= urlencode($filterStatus) ?>&amp;type=<?= urlencode($filterType) ?>&amp;custody_status=<?= urlencode($filterCustody) ?>&amp;search=<?= urlencode($search) ?>"
                target="_blank"
                class="fib-btn fib-btn-outline fib-btn-sm"
            >
                <?= renderIcon('printer', '', 14) ?> Print Report
            </a>
            <a
                href="export_items.php?status=<?= urlencode($filterStatus) ?>&amp;type=<?= urlencode($filterType) ?>&amp;custody_status=<?= urlencode($filterCustody) ?>&amp;search=<?= urlencode($search) ?>"
                class="fib-btn fib-btn-outline fib-btn-sm"
            >
                <?= renderIcon('download', '', 14) ?> Export CSV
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

    <section class="fib-stats-grid" aria-label="Report Totals">
        <a href="items.php" class="fib-stat-card">
            <span class="fib-stat-label">Total Records</span>
            <span class="fib-stat-value"><?= $totalReports ?></span>
        </a>

        <a href="items.php?custody_status=in_custody" class="fib-stat-card accent-warning">
            <span class="fib-stat-label">In SSG Inventory</span>
            <span class="fib-stat-value" style="color:var(--fib-warning-text);"><?= $inCustodyCount ?></span>
        </a>

        <a href="items.php?status=pending" class="fib-stat-card accent-warning">
            <span class="fib-stat-label">Pending Review</span>
            <span class="fib-stat-value" style="color:var(--fib-warning-text);"><?= $pendingCount ?></span>
        </a>

        <a href="items.php?status=needs_information" class="fib-stat-card accent-warning">
            <span class="fib-stat-label">Needs Information</span>
            <span class="fib-stat-value" style="color:var(--fib-warning-text);"><?= $needsInfoCount ?></span>
        </a>

        <a href="items.php?status=approved" class="fib-stat-card accent-success">
            <span class="fib-stat-label">Published Live</span>
            <span class="fib-stat-value" style="color:var(--fib-success-text);"><?= $approvedCount ?></span>
        </a>

        <a href="items.php?status=returned" class="fib-stat-card accent-info">
            <span class="fib-stat-label">Released / Returned</span>
            <span class="fib-stat-value" style="color:var(--fib-info-text);"><?= $returnedCount ?></span>
        </a>
    </section>

    <div class="fib-toolbar">
        <form method="GET" action="items.php" class="fib-filter-form">
            <div class="fib-filter-group-grow">
                <label for="search" class="fib-label">Search Item, ID, Storage, Finder or Reporter</label>
                <input
                    type="search"
                    id="search"
                    name="search"
                    class="fib-input"
                    placeholder="Title, #ID, locker shelf, finder, student..."
                    value="<?= htmlspecialchars($search) ?>"
                >
            </div>

            <div class="fib-filter-group">
                <label for="status" class="fib-label">Board Status</label>
                <select id="status" name="status" class="fib-select">
                    <option value="">All Statuses</option>
                    <option value="pending" <?= $filterStatus === 'pending' ? 'selected' : '' ?>>Pending Review</option>
                    <option value="needs_information" <?= $filterStatus === 'needs_information' ? 'selected' : '' ?>>Needs Information</option>
                    <option value="approved" <?= $filterStatus === 'approved' ? 'selected' : '' ?>>Approved / Live</option>
                    <option value="returned" <?= $filterStatus === 'returned' ? 'selected' : '' ?>>Returned / Released</option>
                    <option value="rejected" <?= $filterStatus === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                    <option value="hidden" <?= $filterStatus === 'hidden' ? 'selected' : '' ?>>Hidden / Internal</option>
                </select>
            </div>

            <div class="fib-filter-group">
                <label for="custody_status" class="fib-label">SSG Custody</label>
                <select id="custody_status" name="custody_status" class="fib-select">
                    <option value="">All Custody States</option>
                    <option value="in_custody" <?= $filterCustody === 'in_custody' ? 'selected' : '' ?>>In SSG Inventory (Unpublished)</option>
                    <option value="published" <?= $filterCustody === 'published' ? 'selected' : '' ?>>Published Found</option>
                    <option value="ready_for_release" <?= $filterCustody === 'ready_for_release' ? 'selected' : '' ?>>Approved / Ready for Release</option>
                    <option value="released" <?= $filterCustody === 'released' ? 'selected' : '' ?>>Released to Claimant</option>
                    <option value="disposed" <?= $filterCustody === 'disposed' ? 'selected' : '' ?>>Transferred / Disposed</option>
                    <option value="none" <?= $filterCustody === 'none' ? 'selected' : '' ?>>Lost Report (No Custody)</option>
                </select>
            </div>

            <div class="fib-filter-group">
                <label for="type" class="fib-label">Type</label>
                <select id="type" name="type" class="fib-select">
                    <option value="">All Types</option>
                    <option value="lost" <?= $filterType === 'lost' ? 'selected' : '' ?>>Lost</option>
                    <option value="found" <?= $filterType === 'found' ? 'selected' : '' ?>>Found</option>
                </select>
            </div>

            <div class="fib-filter-actions">
                <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                    Filter
                </button>
                <?php if ($filterStatus !== '' || $filterType !== '' || $filterCustody !== '' || $search !== ''): ?>
                    <a href="items.php" class="fib-btn fib-btn-soft fib-btn-sm">
                        Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <section class="fib-card">
        <?php
        $currentQuery = http_build_query(array_filter([
            'status'         => $filterStatus,
            'type'           => $filterType,
            'custody_status' => $filterCustody,
            'search'         => $search,
            'page'           => $page > 1 ? (string)$page : '',
        ], fn($v) => $v !== ''));
        $formActionUrl = 'items.php' . ($currentQuery !== '' ? '?' . $currentQuery : '');
        ?>
        <form method="POST" action="<?= htmlspecialchars($formActionUrl, ENT_QUOTES, 'UTF-8') ?>" id="bulkReportsForm">
            <?= csrfField() ?>

            <div class="fib-card-header">
                <h2 class="fib-card-title">
                    Student Reports (<?= count($items) ?> of <?= $totalMatching ?> matching)
                </h2>
            </div>

            <div id="bulkActionBar" style="display:none; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; background:var(--fib-primary-soft); padding:10px 22px; border-bottom:1px solid var(--fib-primary-border);">
                <span style="font-size:13px; font-weight:700; color:var(--fib-ink);">
                    <span id="bulkCountBadge">0</span> report(s) selected
                </span>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="submit" name="action" value="bulk_approve" class="fib-btn fib-btn-success fib-btn-xs" data-confirm-message="Approve all selected pending items for publication?">
                        <?= renderIcon('check', '', 13) ?> Approve Selected
                    </button>
                    <button type="submit" name="action" value="bulk_hide" class="fib-btn fib-btn-outline fib-btn-xs" data-confirm-message="Hide all selected items from campus board?">
                        Hide Selected
                    </button>
                </div>
            </div>
        </form>

        <div class="fib-table-wrap">
            <table class="fib-table" style="min-width:960px;">
                <thead>
                    <tr>
                        <th style="width:36px; text-align:center;">
                            <input type="checkbox" id="selectAllItems" style="cursor:pointer; accent-color:var(--fib-primary); width:16px; height:16px;" title="Select all reports on this page" aria-label="Select all reports on this page">
                        </th>
                        <th>Item / Photo</th>
                        <th>Student Reporter</th>
                        <th>Type / Category</th>
                        <th>Location &amp; Date</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($items)): ?>
                        <tr>
                            <td colspan="7" style="padding:20px;">
                                <div class="fib-empty" style="padding:36px 20px;">
                                    <div class="fib-empty-icon"><?= renderIcon('reports', '', 24) ?></div>
                                    <h3>No inventory or reports found</h3>
                                    <p>No records match the current filter selection.</p>
                                    <div style="display:flex; justify-content:center; gap:10px; flex-wrap:wrap;">
                                        <?php if ($filterStatus !== '' || $filterType !== '' || $filterCustody !== '' || $search !== ''): ?>
                                            <a href="items.php" class="fib-btn fib-btn-outline fib-btn-sm">Reset Filters</a>
                                        <?php endif; ?>
                                        <a href="receive_item.php" class="fib-btn fib-btn-primary fib-btn-sm">+ Receive Found Item</a>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($items as $item): ?>
                            <?php
                            $status = strtolower($item['status']);
                            $isDisposedRow = in_array((string)($item['disposition_status'] ?? ''), ['archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'], true) || strtolower((string)($item['custody_status'] ?? '')) === 'disposed';
                            $hiddenStatusLabel = $isDisposedRow ? 'Closed / Disposed' : (!empty($item['withdrawal_reason']) ? 'Withdrawn' : 'Internal / Hidden');
                            $statusBadges = [
                                'pending'           => ['cls' => 'fib-badge-warning', 'label' => 'Pending Review'],
                                'needs_information' => ['cls' => 'fib-badge-warning', 'label' => 'Needs Information'],
                                'approved'          => ['cls' => 'fib-badge-success', 'label' => 'Published Live'],
                                'rejected'          => ['cls' => 'fib-badge-danger',  'label' => 'Rejected'],
                                'hidden'            => ['cls' => 'fib-badge-neutral', 'label' => $hiddenStatusLabel],
                                'returned'          => ['cls' => 'fib-badge-info',    'label' => 'Returned'],
                            ];
                            $badge = $statusBadges[$status] ?? ['cls' => 'fib-badge-neutral', 'label' => ucwords(str_replace('_', ' ', $status))];
                            $itemReqs = $itemInfoHistory[(int)$item['id']] ?? [];
                            $itemRevs = $itemRevisionHistory[(int)$item['id']] ?? [];
                            $latestItemReq = $itemReqs[0] ?? null;
                            $isResubmittedRow = ($status === 'pending' && !empty($item['resubmitted_at']));

                            $possibleDuplicate = null;
                            if (in_array($item['status'], ['pending', 'approved'], true)) {
                                $firstWord = strtok(trim($item['title']), ' ');
                                $kwRaw = ($firstWord !== false && strlen($firstWord) >= 3) ? $firstWord : $item['title'];
                                $kw = '%' . escapeLike(strtolower((string)$kwRaw)) . '%';
                                $dupCheckStmt->execute([$item['id'], $item['category'], $kw, $item['location']]);
                                $possibleDuplicate = $dupCheckStmt->fetch(PDO::FETCH_ASSOC);
                            }
                            ?>
                            <tr>
                                <td style="text-align:center;">
                                    <input type="checkbox" form="bulkReportsForm" name="selected_ids[]" value="<?= (int)$item['id'] ?>" class="report-checkbox" style="cursor:pointer; accent-color:var(--fib-primary); width:16px; height:16px;" aria-label="Select report #<?= (int)$item['id'] ?>">
                                </td>
                                <td>
                                    <div style="display:flex; align-items:center; gap:12px;">
                                        <?php if (!empty($item['image'])): ?>
                                            <a href="<?= BASE_URL . htmlspecialchars($item['image']) ?>" target="_blank" title="View full photo">
                                                <img src="<?= BASE_URL . htmlspecialchars($item['image']) ?>" alt="Photo" class="fib-table-thumb">
                                            </a>
                                        <?php else: ?>
                                            <div class="fib-table-thumb-placeholder">
                                                <?= renderIcon('image-placeholder', '', 20) ?>
                                            </div>
                                        <?php endif; ?>

                                        <div>
                                            <strong style="color:var(--fib-ink); font-size:13.5px; display:block;">
                                                <?= htmlspecialchars($item['title']) ?>
                                            </strong>
                                            <small style="color:var(--fib-muted); font-size:11px;">#<?= (int)$item['id'] ?> &middot; <?= date('M d, Y', strtotime($item['created_at'])) ?></small>
                                        </div>
                                    </div>
                                    <div style="margin-top:6px; font-size:12px; color:var(--fib-text); max-width:300px; line-height:1.45;">
                                        <?= htmlspecialchars(substr($item['description'], 0, 100)) . (strlen($item['description']) > 100 ? '...' : '') ?>
                                    </div>
                                    <?php if (!empty($item['identifying_features'])): ?>
                                        <div style="margin-top:6px; font-size:11px; background:var(--fib-primary-soft); color:var(--fib-primary-strong); padding:4px 8px; border-radius:var(--fib-radius-sm); border:1px solid var(--fib-primary-border);">
                                            <strong>Distinctive Traits:</strong> <?= htmlspecialchars($item['identifying_features']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($item['private_verification_details'])): ?>
                                        <div style="margin-top:6px; font-size:11px; background:var(--fib-info-bg); color:var(--fib-info-text); padding:5px 8px; border-radius:var(--fib-radius-sm); border:1px solid var(--fib-info-border);">
                                            <strong>Confidential Clues:</strong> <?= htmlspecialchars($item['private_verification_details']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($item['storage_location'])): ?>
                                        <div style="margin-top:6px; font-size:11px; background:var(--fib-surface-alt); color:var(--fib-ink); padding:4px 8px; border-radius:var(--fib-radius-sm); border:1px solid var(--fib-border);">
                                            <strong>SSG Storage:</strong> <?= htmlspecialchars($item['storage_location']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($item['finder_name']) || !empty($item['receiver_name'])): ?>
                                        <div style="margin-top:6px; font-size:11px; color:var(--fib-muted);">
                                            <?php if (!empty($item['finder_name'])): ?>
                                                <span><strong>Surrendered by:</strong> <?= htmlspecialchars($item['finder_name']) ?></span>
                                            <?php endif; ?>
                                            <?php if (!empty($item['receiver_name'])): ?>
                                                <span><?= !empty($item['finder_name']) ? ' &middot; ' : '' ?><strong>Received by:</strong> <?= htmlspecialchars($item['receiver_name']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($item['released_to'])): ?>
                                        <div style="margin-top:6px; font-size:11px; background:var(--fib-info-bg); color:var(--fib-info-text); padding:4px 8px; border-radius:var(--fib-radius-sm); border:1px solid var(--fib-info-border);">
                                            <strong>Released to:</strong> <?= htmlspecialchars($item['released_to']) ?><?= !empty($item['releaser_name']) ? ' (by ' . htmlspecialchars($item['releaser_name']) . ')' : '' ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($item['review_notes'])): ?>
                                        <div style="margin-top:6px; font-size:11px; background:var(--fib-warning-bg); color:var(--fib-warning-text); padding:4px 8px; border-radius:var(--fib-radius-sm); border:1px solid var(--fib-warning-border);">
                                            <strong>Custodian Review Notes:</strong> <?= htmlspecialchars($item['review_notes']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?= renderAlternativeEvidenceHtml($item['alternative_evidence'] ?? null, !empty($item['photo_unavailable']), true) ?>
                                    <?php if ($latestItemReq || count($itemRevs) > 1): ?>
                                        <details class="fib-details-box" style="margin-top:6px;">
                                            <summary style="font-size:11px; color:var(--fib-primary);">
                                                Review &amp; Revision History (<?= count($itemReqs) ?> req &middot; <?= count($itemRevs) ?> rev)
                                            </summary>
                                            <div class="fib-details-panel" style="font-size:11px; line-height:1.45;">
                                                <?php if ($latestItemReq): ?>
                                                    <div style="border-bottom:1px dashed var(--fib-border); padding-bottom:5px;">
                                                        <strong>Info Request (<?= htmlspecialchars($latestItemReq['reason_category']) ?> &middot; <?= date('M d, Y g:i A', strtotime($latestItemReq['created_at'])) ?>):</strong><br>
                                                        <?= nl2br(htmlspecialchars($latestItemReq['message'])) ?>
                                                        <?php if (($latestItemReq['status'] ?? '') === 'answered' && !empty($latestItemReq['response_note'])): ?>
                                                            <div style="color:var(--fib-success-text); margin-top:3px;">
                                                                <strong>User Response (<?= !empty($latestItemReq['responded_at']) ? date('M d, Y g:i A', strtotime($latestItemReq['responded_at'])) : 'Submitted' ?>):</strong> <?= htmlspecialchars($latestItemReq['response_note']) ?>
                                                            </div>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endif; ?>
                                                <?php foreach (array_slice($itemRevs, 0, 3) as $rev): ?>
                                                    <div>
                                                        <strong>Rev #<?= (int)$rev['revision_number'] ?></strong> (<?= date('M d g:i A', strtotime($rev['created_at'])) ?>): <?= htmlspecialchars($rev['change_summary']) ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </details>
                                    <?php endif; ?>
                                    <?php if (!empty($item['withdrawal_reason'])): ?>
                                        <div style="margin-top:6px; font-size:11px; background:var(--fib-neutral-bg); color:var(--fib-neutral-text); padding:4px 8px; border-radius:var(--fib-radius-sm); border:1px solid var(--fib-neutral-border);">
                                            <strong>Withdrawn by Owner:</strong> <?= htmlspecialchars($item['withdrawal_reason']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($item['disposition_status'])): ?>
                                        <div style="margin-top:6px; font-size:11px; background:var(--fib-warning-bg); color:var(--fib-warning-text); padding:4px 8px; border-radius:var(--fib-radius-sm); border:1px solid var(--fib-warning-border);">
                                            <strong>Disposition:</strong> <?= htmlspecialchars(str_replace('_', ' ', strtoupper($item['disposition_status']))) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($possibleDuplicate): ?>
                                        <div style="margin-top:6px; background:var(--fib-warning-bg); color:var(--fib-warning-text); border:1px solid var(--fib-warning-border); padding:5px 8px; border-radius:var(--fib-radius-sm); font-size:11px; display:flex; align-items:center; gap:6px;">
                                            <span style="display:inline-flex; flex-shrink:0;"><?= renderIcon('alert', '', 13) ?></span>
                                            <span><strong>Possible Duplicate:</strong> Similar to <a href="items.php?search=<?= urlencode($possibleDuplicate['title']) ?>" style="color:var(--fib-warning-text); font-weight:700; text-decoration:underline;">#<?= (int)$possibleDuplicate['id'] ?> "<?= htmlspecialchars($possibleDuplicate['title']) ?>"</a> (<?= ucfirst($possibleDuplicate['status']) ?>)</span>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin-bottom:2px;">
                                        <strong style="color:var(--fib-ink); font-size:13px;"><?= htmlspecialchars($item['reporter']) ?></strong>
                                        <span class="fib-badge <?= ($item['reporter_user_type'] ?? 'student') === 'staff' ? 'fib-badge-success' : 'fib-badge-primary' ?>">
                                            <?= ucfirst($item['reporter_user_type'] ?? 'student') ?>
                                        </span>
                                    </div>
                                    <span style="font-size:11.5px; color:var(--fib-primary); font-weight:700; display:block;">
                                        ID: <?= htmlspecialchars($item['reporter_student_id'] ?: 'N/A') ?>
                                    </span>
                                    <span style="font-size:11.5px; color:var(--fib-muted); display:block;"><?= htmlspecialchars($item['reporter_email']) ?></span>
                                    <?php if (!empty($item['reporter_contact'])): ?>
                                        <span style="font-size:11.5px; color:var(--fib-text); display:block;"><?= htmlspecialchars($item['reporter_contact']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($item['reporter_program'])): ?>
                                        <span style="font-size:11px; color:var(--fib-muted); display:block;"><?= htmlspecialchars($item['reporter_program']) ?> <?= !empty($item['reporter_year_level']) ? '(' . htmlspecialchars($item['reporter_year_level']) . ')' : '' ?></span>
                                    <?php elseif (!empty($item['reporter_dept_office'])): ?>
                                        <span style="font-size:11px; color:var(--fib-muted); display:block;"><?= htmlspecialchars($item['reporter_dept_office']) ?> &middot; <?= htmlspecialchars($item['reporter_position'] ?? '') ?></span>
                                    <?php endif; ?>
                                    <div style="margin-top:5px;">
                                        <?php
                                        $rVStatus = $item['reporter_verification_status'] ?? 'pending';
                                        $rVBadges = [
                                            'verified'              => ['cls' => 'fib-badge-success', 'label' => 'Verified User'],
                                            'pending'               => ['cls' => 'fib-badge-warning', 'label' => 'Pending Verification'],
                                            'requires_resubmission' => ['cls' => 'fib-badge-warning', 'label' => 'Needs ID Resubmit'],
                                            'rejected'              => ['cls' => 'fib-badge-danger',  'label' => 'Unverified'],
                                        ];
                                        $rvb = $rVBadges[$rVStatus] ?? $rVBadges['pending'];
                                        ?>
                                        <span class="fib-badge <?= $rvb['cls'] ?>"><?= $rvb['label'] ?></span>
                                    </div>
                                </td>

                                <td>
                                    <span class="fib-badge fib-badge-upper <?= strtolower($item['type']) === 'lost' ? 'fib-badge-lost' : 'fib-badge-found' ?>">
                                        <?= htmlspecialchars($item['type']) ?>
                                    </span>
                                    <span style="font-size:12px; color:var(--fib-text); display:block; margin-top:5px;">
                                        <?= htmlspecialchars($item['category']) ?>
                                    </span>
                                </td>

                                <td style="font-size:12px; color:var(--fib-muted);">
                                    <strong style="color:var(--fib-ink); display:flex; align-items:center; gap:4px;"><?= renderIcon('location', '', 12) ?> <?= htmlspecialchars($item['location']) ?></strong>
                                    <span style="display:flex; align-items:center; gap:4px; margin-top:4px;"><?= renderIcon('calendar', '', 12) ?> <?= date('M d, Y', strtotime($item['item_date'])) ?></span>
                                </td>

                                <td>
                                    <span class="fib-badge <?= $badge['cls'] ?>">
                                        <?= $badge['label'] ?>
                                    </span>
                                    <?php
                                    $custodyVal = (string)($item['custody_status'] ?? 'none');
                                    $itemReviewCnt = $claimCountsByItem[(int)$item['id']]['review'] ?? 0;
                                    $custodyMap = [
                                        'in_custody'        => ['cls' => 'fib-badge-warning', 'label' => 'Received (SSG Custody)'],
                                        'published'         => ['cls' => 'fib-badge-success', 'label' => 'Published in Registry'],
                                        'ready_for_release' => ['cls' => 'fib-badge-info',    'label' => 'Approved for Collection'],
                                        'released'          => ['cls' => 'fib-badge-primary', 'label' => 'Physically Released'],
                                        'disposed'          => ['cls' => 'fib-badge-neutral', 'label' => 'Disposed / Closed'],
                                    ];
                                    if (isset($custodyMap[$custodyVal])):
                                    ?>
                                        <div style="margin-top:5px;">
                                            <span class="fib-badge <?= $custodyMap[$custodyVal]['cls'] ?>">
                                                <?= $custodyMap[$custodyVal]['label'] ?>
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($itemReviewCnt > 0 && $status === 'approved' && !$isDisposedRow): ?>
                                        <div style="margin-top:5px;">
                                            <span class="fib-badge fib-badge-info">
                                                Under Claim Review (<?= $itemReviewCnt ?>)
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <div style="display:flex; flex-direction:column; gap:6px; min-width:140px;">

                                        <?php $rowIsDisposed = in_array((string)($item['disposition_status'] ?? ''), ['archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'], true); ?>
                                        <?php $rowIsFound = strtolower(trim((string)$item['type'])) === 'found'; ?>
                                        <?php $rowPhysReceived = !empty($item['received_at']) && !empty($item['received_by']); ?>
                                        <?php $canQuickPublish = ((!$rowIsFound && in_array($item['status'], ['pending', 'needs_information'], true)) || ($rowIsFound && $rowPhysReceived && (in_array($item['status'], ['pending', 'needs_information'], true) || ($item['status'] === 'hidden' && ($item['custody_status'] ?? '') === 'in_custody')))); ?>
                                        <?php if ($isResubmittedRow): ?>
                                            <span class="fib-badge fib-badge-info" style="font-size:10.5px; text-align:center;">Resubmitted &mdash; Review Updates</span>
                                        <?php endif; ?>
                                        <?php if ($rowIsFound && !$rowPhysReceived && in_array($item['status'], ['pending', 'hidden'], true) && !$rowIsDisposed): ?>
                                            <form method="POST" action="<?= htmlspecialchars($formActionUrl, ENT_QUOTES, 'UTF-8') ?>">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                                <input type="hidden" name="action" value="receive_custody">
                                                <button type="submit" class="fib-btn fib-btn-primary fib-btn-xs fib-btn-block">
                                                    Confirm SSG Receipt
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($canQuickPublish && !$rowIsDisposed): ?>
                                            <form method="POST" action="<?= htmlspecialchars($formActionUrl, ENT_QUOTES, 'UTF-8') ?>">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                                <input type="hidden" name="action" value="approve">
                                                <button type="submit" class="fib-btn fib-btn-success fib-btn-xs fib-btn-block">
                                                    <?= $item['status'] === 'hidden' ? 'Publish Listing' : 'Approve &amp; Publish' ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                        <?php if (in_array($item['status'], ['pending', 'needs_information'], true) && !$rowIsDisposed): ?>
                                            <details class="fib-details-box">
                                                <summary style="color:var(--fib-warning-text);">Request Additional Information...</summary>
                                                <form method="POST" action="<?= htmlspecialchars($formActionUrl, ENT_QUOTES, 'UTF-8') ?>" class="fib-details-panel">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                                    <input type="hidden" name="action" value="request_info">
                                                    <select name="reason_category" class="fib-select" style="padding:5px 7px; font-size:11.5px;" aria-label="Reason category for item #<?= (int)$item['id'] ?>">
                                                        <option value="Missing Identifying Marks">Missing Identifying Marks</option>
                                                        <option value="Unclear Photo / Visual Proof">Unclear Photo / Visual Proof</option>
                                                        <option value="Incomplete Description / Location">Incomplete Description / Location</option>
                                                        <option value="Additional Verification Questions">Additional Verification Questions</option>
                                                        <option value="Other">Other</option>
                                                    </select>
                                                    <input type="text" name="specific_fields_needed" class="fib-input" style="padding:5px 7px; font-size:11.5px;" placeholder="Fields needed (e.g. photo, brand, serial)..." maxlength="255">
                                                    <select name="photo_requested" class="fib-select" style="padding:5px 7px; font-size:11.5px;" aria-label="Photo preference for item #<?= (int)$item['id'] ?>">
                                                        <option value="optional">Photo optional (alternative proof OK)</option>
                                                        <option value="required">Request clear photo if available</option>
                                                        <option value="not_needed">No extra photo needed</option>
                                                    </select>
                                                    <textarea name="admin_notes" rows="2" class="fib-textarea" style="padding:6px 8px; font-size:12px;" placeholder="Explain what additional info is needed..." aria-label="Additional details requested for item #<?= (int)$item['id'] ?>" maxlength="500" required></textarea>
                                                    <button type="submit" class="fib-btn fib-btn-warning fib-btn-xs">
                                                        Send Info Request
                                                    </button>
                                                </form>
                                            </details>
                                        <?php endif; ?>

                                        <?php if (in_array($item['status'], ['pending', 'needs_information'], true) && !$rowIsDisposed): ?>
                                            <details class="fib-details-box">
                                                <summary style="color:var(--fib-danger-text);">Reject with note...</summary>
                                                <form method="POST" action="<?= htmlspecialchars($formActionUrl, ENT_QUOTES, 'UTF-8') ?>" class="fib-details-panel">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                                    <input type="hidden" name="action" value="reject">
                                                    <input type="text" name="rejection_reason" class="fib-input" style="padding:6px 8px; font-size:12px;" placeholder="Reason for rejection..." aria-label="Rejection reason for item #<?= (int)$item['id'] ?>" required>
                                                    <button type="submit" class="fib-btn fib-btn-danger fib-btn-xs">
                                                        Confirm Reject
                                                    </button>
                                                </form>
                                            </details>
                                        <?php endif; ?>

                                        <?php if ($item['status'] === 'approved' && !$rowIsDisposed): ?>
                                            <?php if ($rowIsFound): ?>
                                                <a href="claims.php?item_id=<?= (int)$item['id'] ?>" class="fib-btn fib-btn-soft fib-btn-xs fib-btn-block">
                                                    Claims / Release
                                                </a>
                                            <?php else: ?>
                                                <form method="POST" action="<?= htmlspecialchars($formActionUrl, ENT_QUOTES, 'UTF-8') ?>" data-confirm-message="Confirm that the reporting owner has recovered this lost item?">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                                    <input type="hidden" name="action" value="return">
                                                    <button type="submit" class="fib-btn fib-btn-primary fib-btn-xs fib-btn-block">
                                                        Mark Returned <?= renderIcon('check', '', 12) ?>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        <?php endif; ?>

                                        <?php if (in_array($item['status'], ['pending', 'needs_information', 'approved'], true) && !$rowIsDisposed): ?>
                                            <form method="POST" action="<?= htmlspecialchars($formActionUrl, ENT_QUOTES, 'UTF-8') ?>">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                                <input type="hidden" name="action" value="hide">
                                                <button type="submit" class="fib-btn fib-btn-outline fib-btn-xs fib-btn-block">
                                                    Hide
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                        <?php if (strtolower($item['type']) === 'found'): ?>
                                            <?php if (!$rowIsDisposed && $item['status'] !== 'returned' && strtolower((string)($item['custody_status'] ?? '')) !== 'released'): ?>
                                                <a
                                                    href="receive_item.php?edit_id=<?= (int)$item['id'] ?>"
                                                    class="fib-btn fib-btn-outline fib-btn-xs fib-btn-block"
                                                >
                                                    Edit Custody Record
                                                </a>
                                            <?php endif; ?>
                                            <a
                                                href="print_intake.php?item_id=<?= (int)$item['id'] ?>"
                                                target="_blank"
                                                class="fib-btn fib-btn-soft fib-btn-xs fib-btn-block"
                                            >
                                                <?= renderIcon('printer', '', 12) ?> Intake Slip
                                            </a>
                                        <?php endif; ?>

                                        <a href="<?= BASE_URL ?>item.php?id=<?= (int)$item['id'] ?>" target="_blank" style="display:inline-flex; align-items:center; justify-content:center; gap:3px; text-align:center; font-size:11.5px; color:var(--fib-primary); font-weight:700; margin-top:2px;">
                                            Public View <?= renderIcon('arrow-up-right', '', 11) ?>
                                        </a>

                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($totalPages > 1): ?>
            <?php
            $pageQueryBase = array_filter([
                'status'         => $filterStatus,
                'type'           => $filterType,
                'custody_status' => $filterCustody,
                'search'         => $search,
            ], fn($v) => $v !== '');
            ?>
            <div class="fib-pagination" style="padding:14px 22px; border-top:1px solid var(--fib-border); margin-top:0;">
                <span class="fib-page-info">Showing <?= count($items) ?> of <?= $totalMatching ?> record(s) &middot; Page <?= $page ?> of <?= $totalPages ?></span>
                <div class="fib-page-links">
                    <?php if ($page > 1): ?>
                        <a class="fib-page-btn" href="items.php?<?= htmlspecialchars(http_build_query($pageQueryBase + ['page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>">&larr; Prev</a>
                    <?php else: ?>
                        <span class="fib-page-btn disabled">&larr; Prev</span>
                    <?php endif; ?>
                    <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                        <a class="fib-page-btn <?= $p === $page ? 'active' : '' ?>" href="items.php?<?= htmlspecialchars(http_build_query($pageQueryBase + ['page' => $p]), ENT_QUOTES, 'UTF-8') ?>"><?= $p ?></a>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages): ?>
                        <a class="fib-page-btn" href="items.php?<?= htmlspecialchars(http_build_query($pageQueryBase + ['page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>">Next &rarr;</a>
                    <?php else: ?>
                        <span class="fib-page-btn disabled">Next &rarr;</span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>

</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const selectAll = document.getElementById('selectAllItems');
    const checkboxes = document.querySelectorAll('.report-checkbox');
    const bulkBar = document.getElementById('bulkActionBar');
    const countBadge = document.getElementById('bulkCountBadge');

    function updateBulkState() {
        let checkedCount = 0;
        checkboxes.forEach(cb => {
            if (cb.checked) checkedCount++;
        });

        if (countBadge) {
            countBadge.textContent = checkedCount;
        }

        if (bulkBar) {
            bulkBar.style.display = checkedCount > 0 ? 'flex' : 'none';
        }

        if (selectAll) {
            selectAll.checked = (checkedCount > 0 && checkedCount === checkboxes.length);
        }
    }

    if (selectAll) {
        selectAll.addEventListener('change', function () {
            checkboxes.forEach(cb => {
                cb.checked = selectAll.checked;
            });
            updateBulkState();
        });
    }

    checkboxes.forEach(cb => {
        cb.addEventListener('change', updateBulkState);
    });
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
