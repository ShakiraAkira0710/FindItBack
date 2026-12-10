<?php

/**
 * Validate and normalize an internal notification link so only safe relative
 * application paths are stored and redirected to.
 */
function sanitizeNotificationLink(?string $link): ?string {
    if ($link === null) {
        return null;
    }

    $link = trim($link);
    if ($link === '') {
        return null;
    }

    // Reject absolute URLs, protocol-relative URLs, JS schemes, and traversal
    if (
        preg_match('#^(?:[a-z][a-z0-9+\-.]*:|//)#i', $link) ||
        strpos($link, '..') !== false ||
        strpos($link, "\0") !== false
    ) {
        return null;
    }

    $link = ltrim($link, '/');

    // Strip leading project folder if passed accidentally
    if (defined('BASE_URL')) {
        $baseTrimmed = ltrim(BASE_URL, '/');
        if ($baseTrimmed !== '' && stripos($link, $baseTrimmed) === 0) {
            $link = substr($link, strlen($baseTrimmed));
        }
    }

    if (!preg_match('#^[a-zA-Z0-9_/\-]+\.php(?:\?[a-zA-Z0-9_=&%\-.+]*)?(?:\#[a-zA-Z0-9_\-]+)?$#', $link)) {
        return null;
    }

    return $link;
}

function canAccessNotificationLink(?string $safeLink): bool {
    if ($safeLink === null) {
        return false;
    }
    $path = strtolower((string)strtok($safeLink, '?'));
    $adminOnlyPaths = [
        'admin/index.php',
        'admin/users.php',
        'admin/ssg_accounts.php',
        'admin/audit_logs.php',
        'admin/settings.php',
        'create_admin.php',
    ];
    if (in_array($path, $adminOnlyPaths, true)) {
        return isAdmin();
    }
    if (strpos($path, 'admin/') === 0 || strpos($path, 'ssg/') === 0) {
        return canManageCustody();
    }
    return true;
}

/**
 * Derive a clear fallback title when legacy callers omit $title.
 */
function inferNotificationTitle(string $message, ?string $link = null): string {
    $lower = strtolower($message);

    if (strpos($lower, 'may match') !== false || strpos($lower, 'possible match') !== false) {
        return 'Possible Match Found';
    }
    if (strpos($lower, 'submitted a claim') !== false || strpos($lower, 'submitted an ownership claim') !== false) {
        return 'New Claim Submitted';
    }
    if (strpos($lower, 'under verification') !== false) {
        return 'Claim Under Verification';
    }
    if (strpos($lower, 'ready for physical collection') !== false || strpos($lower, 'ready for collection') !== false || strpos($lower, 'has been approved!') !== false || strpos($lower, 'claim approved') !== false) {
        return 'Claim Approved - Ready for Collection';
    }
    if (strpos($lower, 'additional evidence') !== false) {
        return 'Additional Evidence Requested';
    }
    if (strpos($lower, 'revoked') !== false && strpos($lower, 'claim') !== false) {
        return 'Claim Approval Revoked';
    }
    if (strpos($lower, 'claim') !== false && strpos($lower, 'not approved') !== false) {
        return 'Claim Rejected';
    }
    if (strpos($lower, 'return confirmed') !== false || strpos($lower, 'physically released') !== false || strpos($lower, 'marked as returned') !== false || strpos($lower, 'successfully verified and returned') !== false) {
        return 'Physical Release Completed';
    }
    if (strpos($lower, 'ssg personnel') !== false || strpos($lower, 'custodian') !== false) {
        return 'SSG Role Update';
    }
    if (strpos($lower, 'has been approved') !== false || strpos($lower, 'live on the campus board') !== false) {
        return 'Report Approved';
    }
    if (strpos($lower, 'was not approved') !== false || strpos($lower, 'rejected') !== false) {
        return 'Report Rejected';
    }
    if (strpos($lower, 'has been hidden') !== false) {
        return 'Report Hidden';
    }
    if (strpos($lower, 'requested additional details') !== false) {
        return 'Additional Info Requested';
    }
    if (strpos($lower, 'verified') !== false && ($link === 'profile.php' || strpos($lower, 'identity') !== false)) {
        return 'Identity Verified';
    }
    if (strpos($lower, 'resubmission') !== false) {
        return 'ID Resubmission Required';
    }
    if (strpos($lower, 'declined') !== false && $link === 'profile.php') {
        return 'Identity Verification Declined';
    }

    return 'Campus Activity Update';
}

/**
 * Insert a notification for a user, with optional title and duplicate prevention.
 */
function createNotification(
    PDO $pdo,
    int $userId,
    string $message,
    ?int $itemId = null,
    ?string $link = null,
    ?string $title = null,
    bool $preventDuplicate = false
): bool {
    if ($userId <= 0 || trim($message) === '') {
        return false;
    }

    $safeLink = sanitizeNotificationLink($link);
    $finalTitle = trim((string)($title ?? ''));
    if ($finalTitle === '') {
        $finalTitle = inferNotificationTitle($message, $safeLink);
    }
    if (strlen($finalTitle) > 150) {
        $finalTitle = substr($finalTitle, 0, 147) . '...';
    }

    if ($preventDuplicate) {
        if ($finalTitle === 'Possible Match Found') {
            $dupStmt = $pdo->prepare(
                "SELECT id FROM notifications
                 WHERE user_id = :user_id
                   AND (item_id <=> :item_id)
                   AND COALESCE(title, '') = :title
                   AND COALESCE(link, '') = :link
                 LIMIT 1"
            );
            $dupStmt->execute([
                ':user_id' => $userId,
                ':item_id' => $itemId,
                ':title'   => $finalTitle,
                ':link'    => $safeLink ?? '',
            ]);
        } else {
            $dupStmt = $pdo->prepare(
                "SELECT id FROM notifications
                 WHERE user_id = :user_id
                   AND (item_id <=> :item_id)
                   AND COALESCE(title, '') = :title
                   AND COALESCE(link, '') = :link
                   AND message = :message
                 LIMIT 1"
            );
            $dupStmt->execute([
                ':user_id' => $userId,
                ':item_id' => $itemId,
                ':title'   => $finalTitle,
                ':link'    => $safeLink ?? '',
                ':message' => $message,
            ]);
        }
        if ($dupStmt->fetchColumn()) {
            return true;
        }
    }

    $sql = "INSERT INTO notifications
            (user_id, item_id, title, message, link)
            VALUES (:user_id, :item_id, :title, :message, :link)";

    $stmt = $pdo->prepare($sql);

    return $stmt->execute([
        ':user_id' => $userId,
        ':item_id' => $itemId,
        ':title'   => $finalTitle,
        ':message' => $message,
        ':link'    => $safeLink,
    ]);
}

/**
 * Extract normalized meaningful keywords for item match scoring.
 */
function extractMatchKeywords(?string $text): array {
    static $stopWords = [
        'the', 'a', 'an', 'my', 'and', 'or', 'for', 'with', 'from', 'near', 'around',
        'lost', 'found', 'item', 'belonging', 'please', 'help', 'is', 'in', 'at', 'on',
        'of', 'to', 'it', 'this', 'that', 'was', 'were', 'color', 'colored', 'ctu',
        'daanbantayan', 'campus', 'building', 'floor', 'room'
    ];

    $text = strtolower((string) $text);
    $words = preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
    if (!$words) {
        return [];
    }

    $filtered = [];
    foreach ($words as $w) {
        if (strlen($w) >= 2 && !in_array($w, $stopWords, true)) {
            $filtered[] = $w;
        }
    }

    return array_values(array_unique($filtered));
}

/**
 * Score similarity between a lost report and a found report using
 * title, category, description/identifying features, location, and date.
 */
function evaluateItemMatchScore(array $lostItem, array $foundItem): array {
    $lostTitleWords = extractMatchKeywords($lostItem['title'] ?? '');
    $foundTitleWords = extractMatchKeywords($foundItem['title'] ?? '');

    $lostDetailWords = extractMatchKeywords(
        ($lostItem['title'] ?? '') . ' ' .
        ($lostItem['description'] ?? '') . ' ' .
        ($lostItem['identifying_features'] ?? '')
    );
    $foundDetailWords = extractMatchKeywords(
        ($foundItem['title'] ?? '') . ' ' .
        ($foundItem['description'] ?? '') . ' ' .
        ($foundItem['identifying_features'] ?? '')
    );

    $titleOverlap = array_values(array_intersect($lostTitleWords, $foundTitleWords));
    $detailOverlap = array_values(array_intersect($lostDetailWords, $foundDetailWords));

    // Require at least one keyword overlap in title/description/features to avoid category-only noise
    if (empty($detailOverlap)) {
        return ['is_match' => false, 'score' => 0, 'matched_keywords' => []];
    }

    $score = 0;
    $score += count($titleOverlap) * 3;
    $extraDetailCount = max(0, count($detailOverlap) - count($titleOverlap));
    $score += $extraDetailCount * 1;

    $sameCategory = strtolower(trim((string)($lostItem['category'] ?? ''))) !== ''
        && strtolower(trim((string)($lostItem['category'] ?? ''))) === strtolower(trim((string)($foundItem['category'] ?? '')));
    if ($sameCategory) {
        $score += 2;
    }

    $lostLocWords = extractMatchKeywords($lostItem['location'] ?? '');
    $foundLocWords = extractMatchKeywords($foundItem['location'] ?? '');
    $locOverlap = array_values(array_intersect($lostLocWords, $foundLocWords));
    if (!empty($locOverlap)) {
        $score += 2;
    }

    if (!empty($lostItem['item_date']) && !empty($foundItem['item_date'])) {
        $lostTs = strtotime((string)$lostItem['item_date']);
        $foundTs = strtotime((string)$foundItem['item_date']);
        if ($lostTs !== false && $foundTs !== false) {
            $diffDays = abs($foundTs - $lostTs) / 86400;
            if ($diffDays <= 14) {
                $score += 1;
            }
        }
    }

    $isMatch = (count($detailOverlap) >= 2)
        || (count($titleOverlap) >= 1 && ($sameCategory || !empty($locOverlap)))
        || ($score >= 4);

    return [
        'is_match'         => $isMatch,
        'score'            => $score,
        'matched_keywords' => $detailOverlap,
    ];
}

/**
 * Find potential matches for an item and notify the relevant lost-item owner(s)
 * without duplicates, automatic claiming, or exposing private user details.
 *
 * @return int Number of match notifications triggered/verified
 */
function findAndNotifyPossibleMatches(PDO $pdo, array $item): int {
    $itemId = (int)($item['id'] ?? 0);
    $itemUserId = (int)($item['user_id'] ?? 0);
    $itemType = strtolower(trim((string)($item['type'] ?? '')));
    $itemStatus = strtolower(trim((string)($item['status'] ?? '')));

    if ($itemId <= 0 || $itemUserId <= 0 || !in_array($itemType, ['lost', 'found'], true)) {
        return 0;
    }

    $notified = 0;

    if ($itemType === 'lost') {
        if (!in_array($itemStatus, ['pending', 'approved'], true)) {
            return 0;
        }

        // Notify this lost-item owner about already-approved found listings
        $stmt = $pdo->prepare(
            "SELECT id, user_id, title, category, description, identifying_features, location, item_date, status
             FROM items
             WHERE LOWER(TRIM(type)) = 'found'
               AND LOWER(TRIM(status)) = 'approved'
               AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))
               AND user_id != ?
               AND id != ?
             ORDER BY created_at DESC"
        );
        $stmt->execute([$itemUserId, $itemId]);
        $foundItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($foundItems as $found) {
            $eval = evaluateItemMatchScore($item, $found);
            if ($eval['is_match']) {
                $ok = createNotification(
                    $pdo,
                    $itemUserId,
                    'A found item ("' . $found['title'] . '") may match your lost item ("' . $item['title'] . '"). Please review the listing.',
                    (int)$found['id'],
                    'item.php?id=' . (int)$found['id'],
                    'Possible Match Found',
                    true
                );
                if ($ok) {
                    $notified++;
                }
            }
        }
    } elseif ($itemType === 'found' && $itemStatus === 'approved') {
        // When a found item becomes approved & publicly viewable, notify owners of matching lost reports
        $stmt = $pdo->prepare(
            "SELECT id, user_id, title, category, description, identifying_features, location, item_date, status
             FROM items
             WHERE LOWER(TRIM(type)) = 'lost'
               AND LOWER(TRIM(status)) IN ('approved', 'pending')
               AND user_id != ?
               AND id != ?
             ORDER BY created_at DESC"
        );
        $stmt->execute([$itemUserId, $itemId]);
        $lostItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($lostItems as $lost) {
            $eval = evaluateItemMatchScore($lost, $item);
            if ($eval['is_match']) {
                $ok = createNotification(
                    $pdo,
                    (int)$lost['user_id'],
                    'A found item ("' . $item['title'] . '") may match your lost item ("' . $lost['title'] . '"). Please review the listing.',
                    $itemId,
                    'item.php?id=' . $itemId,
                    'Possible Match Found',
                    true
                );
                if ($ok) {
                    $notified++;
                }
            }
        }
    }

    return $notified;
}

/**
 * Synchronize claims and dispatch deduplicated notifications when an item is marked returned.
 * Must be called inside an active DB transaction after updating items.status = 'returned'.
 */
function notifyOnItemReturned(PDO $pdo, array $item, int $actorId, ?int $completedClaimId = null, ?string $releaseNotes = null): void {
    $itemId = (int)($item['id'] ?? 0);
    $itemTitle = (string)($item['title'] ?? 'Item');
    $reporterId = (int)($item['user_id'] ?? 0);

    if ($itemId <= 0) {
        return;
    }

    $releasedClaimantId = null;

    if ($completedClaimId !== null && $completedClaimId > 0) {
        $stmtCur = $pdo->prepare("SELECT user_id, release_notes FROM claims WHERE id = ? AND item_id = ?");
        $stmtCur->execute([$completedClaimId, $itemId]);
        $curRow = $stmtCur->fetch(PDO::FETCH_ASSOC);
        if ($curRow) {
            $releasedClaimantId = (int)$curRow['user_id'];
            $finalNote = trim((string)($releaseNotes ?: ($curRow['release_notes'] ?? '')));
            $claimMsg = "Return Confirmed! Your claim for \"$itemTitle\" is completed and the item is officially marked as returned.";
            if ($finalNote !== '') {
                $claimMsg .= " Release Notes: $finalNote";
            }
            createNotification(
                $pdo,
                $releasedClaimantId,
                $claimMsg,
                $itemId,
                'my_claims.php',
                'Claim Completed & Item Returned',
                true
            );
        }
    } else {
        // If returned via admin/items.php or admin/unclaimed.php, complete any approved claim first
        $stmtApproved = $pdo->prepare(
            "SELECT id, user_id, release_notes FROM claims
             WHERE item_id = ? AND status = 'approved'
             ORDER BY reviewed_at DESC, id DESC LIMIT 1"
        );
        $stmtApproved->execute([$itemId]);
        $approvedClaim = $stmtApproved->fetch(PDO::FETCH_ASSOC);

        if ($approvedClaim) {
            $completedClaimId = (int)$approvedClaim['id'];
            $releasedClaimantId = (int)$approvedClaim['user_id'];
            $finalNote = $releaseNotes ?: ($approvedClaim['release_notes'] ?: 'Physical release confirmed by authorized SSG custody personnel.');

            $updApp = $pdo->prepare(
                "UPDATE claims
                 SET status = 'completed',
                     released_at = COALESCE(released_at, NOW()),
                     released_by = COALESCE(released_by, ?),
                     release_notes = ?
                 WHERE id = ?"
            );
            $updApp->execute([$actorId, $finalNote, $completedClaimId]);

            createNotification(
                $pdo,
                $releasedClaimantId,
                "Release Completed! Your claim for \"$itemTitle\" has been completed and physical handover has been recorded.",
                $itemId,
                'my_claims.php',
                'Claim Completed & Item Released',
                true
            );
        }
    }

    // Reject and notify any other remaining active/paused competing claims on the item
    $compQuery = "SELECT id, user_id FROM claims WHERE item_id = ? AND status IN ('pending', 'needs_information', 'under_verification', 'approved')";
    $compParams = [$itemId];
    if ($completedClaimId !== null && $completedClaimId > 0) {
        $compQuery .= " AND id != ?";
        $compParams[] = $completedClaimId;
    }
    $stmtComp = $pdo->prepare($compQuery);
    $stmtComp->execute($compParams);
    $competingClaims = $stmtComp->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($competingClaims)) {
        $updCompSql = "UPDATE claims SET status = 'rejected', evidence_requested_at = NULL, review_notes = 'This item has been physically released to its verified rightful owner.' WHERE item_id = ? AND status IN ('pending', 'needs_information', 'under_verification', 'approved')";
        $updCompParams = [$itemId];
        if ($completedClaimId !== null && $completedClaimId > 0) {
            $updCompSql .= " AND id != ?";
            $updCompParams[] = $completedClaimId;
        }
        $updComp = $pdo->prepare($updCompSql);
        $updComp->execute($updCompParams);

        foreach ($competingClaims as $comp) {
            createNotification(
                $pdo,
                (int)$comp['user_id'],
                "Notice: The item \"$itemTitle\" you claimed has been officially marked as returned to its confirmed owner.",
                $itemId,
                'my_claims.php',
                'Claim Closed - Item Returned',
                true
            );
        }
    }

    // Notify original reporter (unless they somehow match releasedClaimantId)
    if ($reporterId > 0 && $reporterId !== $releasedClaimantId) {
        createNotification(
            $pdo,
            $reporterId,
            "Your item report \"$itemTitle\" has been officially marked as returned.",
            $itemId,
            'my_reports.php',
            'Item Marked as Returned',
            true
        );
    }
}
