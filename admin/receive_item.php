<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../includes/icons.php';

requireCustodian();

$editId = filter_input(INPUT_GET, 'edit_id', FILTER_VALIDATE_INT) ?: (filter_input(INPUT_POST, 'edit_id', FILTER_VALIDATE_INT) ?: 0);
$isEditMode = $editId > 0;
$existingItem = null;

if ($isEditMode) {
    $stmtEdit = $pdo->prepare('SELECT * FROM items WHERE id = ? LIMIT 1');
    $stmtEdit->execute([$editId]);
    $existingItem = $stmtEdit->fetch(PDO::FETCH_ASSOC);
    if (!$existingItem) {
        http_response_code(404);
        $pageTitle = 'Item Not Found - SSG Portal';
        $footerMode = 'none';
        require __DIR__ . '/../includes/header.php';
        echo '<div class="fib-page-narrow"><div class="fib-card"><div class="fib-empty"><h3>Item Record Not Found</h3><p>The requested inventory record does not exist.</p><a href="items.php" class="fib-btn fib-btn-primary">Back to Inventory</a></div></div></div>';
        require __DIR__ . '/../includes/footer.php';
        exit;
    }
}

$error = '';
$success = '';
$createdItemId = null;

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
    'Other',
];

$closedDispositionKeys = ['archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'];
$getEditBlockReason = static function (array $row) use ($closedDispositionKeys): ?string {
    $itemType = strtolower(trim((string)($row['type'] ?? '')));
    $itemStatus = strtolower(trim((string)($row['status'] ?? '')));
    $itemCustody = strtolower(trim((string)($row['custody_status'] ?? 'none')));
    $itemDisp = strtolower(trim((string)($row['disposition_status'] ?? '')));
    $isDisposed = ($itemCustody === 'disposed') || in_array($itemDisp, $closedDispositionKeys, true);

    if ($itemType !== 'found') {
        return 'SSG Custody Intake editing applies only to Found item records. Lost item reports are read-only here.';
    }
    if ($itemStatus === 'returned' || $itemCustody === 'released') {
        return 'This item has already been physically returned/released to its verified owner and is permanently locked for audit integrity.';
    }
    if ($isDisposed) {
        $dispText = $itemDisp !== '' ? $itemDisp : 'disposed';
        return "This item is closed under unclaimed disposition ({$dispText}). Ordinary intake editing is locked until a System Administrator explicitly reopens it.";
    }
    return null;
};

$editLockError = $isEditMode ? $getEditBlockReason($existingItem) : null;
if ($editLockError !== null) {
    $error = $editLockError;
}

// Form field defaults
$title = $existingItem['title'] ?? '';
$category = $existingItem['category'] ?? '';
$location = $existingItem['location'] ?? '';
$storageLocation = $existingItem['storage_location'] ?? 'SSG Office Custody Cabinet';
$itemDate = $existingItem['item_date'] ?? date('Y-m-d');
$receivedAtLocal = !empty($existingItem['received_at'])
    ? date('Y-m-d\TH:i', strtotime($existingItem['received_at']))
    : date('Y-m-d\TH:i');
$description = $existingItem['description'] ?? '';
$identifyingFeatures = $existingItem['identifying_features'] ?? '';
$privateDetails = $existingItem['private_verification_details'] ?? '';
$internalNotes = $existingItem['internal_notes'] ?? '';

$finderMode = 'walk_in';
if ($existingItem) {
    if (!empty($existingItem['finder_user_id'])) {
        $finderMode = 'registered';
    } elseif (strcasecmp((string)($existingItem['finder_name'] ?? ''), 'Anonymous Finder') === 0) {
        $finderMode = 'anonymous';
    }
}
$finderUserId = (int)($existingItem['finder_user_id'] ?? 0);
$finderName = $existingItem['finder_name'] ?? '';
$finderIdNumber = $existingItem['finder_id_number'] ?? '';
$finderContact = $existingItem['finder_contact'] ?? '';
$intakeAction = 'inventory';

// Fetch active verified campus members for optional finder lookup
$registeredUsers = $pdo->query("
    SELECT id, name, student_id, user_type, email
    FROM users
    WHERE account_status = 'active'
    ORDER BY name ASC
")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $error = 'Security token expired or invalid. Please submit the form again.';
    } elseif ($isEditMode && $editLockError !== null) {
        http_response_code(403);
        $error = $editLockError;
    } else {
        $title = trim($_POST['title'] ?? '');
        $category = trim($_POST['category'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $storageLocation = trim($_POST['storage_location'] ?? '');
        $itemDate = trim($_POST['item_date'] ?? '');
        $receivedAtLocal = trim($_POST['received_at'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $identifyingFeatures = trim($_POST['identifying_features'] ?? '');
        $privateDetails = trim($_POST['private_details'] ?? '');
        $internalNotes = trim($_POST['internal_notes'] ?? '');
        $finderMode = in_array($_POST['finder_mode'] ?? '', ['registered', 'walk_in', 'anonymous'], true) ? $_POST['finder_mode'] : 'walk_in';
        $finderUserId = filter_input(INPUT_POST, 'finder_user_id', FILTER_VALIDATE_INT) ?: 0;
        $finderName = trim($_POST['finder_name'] ?? '');
        $finderIdNumber = trim($_POST['finder_id_number'] ?? '');
        $finderContact = trim($_POST['finder_contact'] ?? '');
        $intakeAction = ($_POST['intake_action'] ?? 'inventory') === 'publish' ? 'publish' : 'inventory';

        if ($finderMode === 'registered') {
            $matchedRegUser = null;
            if ($finderUserId > 0) {
                foreach ($registeredUsers as $ru) {
                    if ((int)$ru['id'] === $finderUserId) {
                        $matchedRegUser = $ru;
                        break;
                    }
                }
            }
            if ($matchedRegUser) {
                $finderName = $matchedRegUser['name'];
                $finderIdNumber = $matchedRegUser['student_id'] ?? '';
                $finderContact = '';
            } else {
                $finderUserId = 0;
                $finderName = '';
                $finderIdNumber = '';
                $finderContact = '';
            }
        } elseif ($finderMode === 'anonymous') {
            $finderUserId = 0;
            $finderName = 'Anonymous Finder';
            $finderIdNumber = '';
            $finderContact = '';
        } else {
            $finderUserId = 0;
        }

        $receivedTs = $receivedAtLocal !== '' ? strtotime($receivedAtLocal) : time();
        $receivedSqlDt = $receivedTs !== false ? date('Y-m-d H:i:s', $receivedTs) : date('Y-m-d H:i:s');

        if ($title === '' || $category === '' || $location === '' || $itemDate === '' || $description === '') {
            $error = 'Please fill in all required fields marked with an asterisk (*).';
        } elseif (!in_array($category, $categories, true)) {
            $error = 'Please select a valid item category from the list.';
        } elseif (mb_strlen($title) > 150 || mb_strlen($location) > 255 || mb_strlen($storageLocation) > 150) {
            $error = 'Item title, location, or storage location exceeds maximum character length.';
        } elseif (mb_strlen($finderName) > 120 || mb_strlen($finderIdNumber) > 50 || mb_strlen($finderContact) > 50) {
            $error = 'Finder name, ID number, or contact information exceeds maximum allowed length.';
        } elseif (strtotime($itemDate) === false || $itemDate > date('Y-m-d')) {
            $error = 'Date found cannot be invalid or in the future.';
        } elseif (!$isEditMode && $finderMode === 'walk_in' && $finderName === '') {
            $error = 'Please enter the surrendering person\'s name or select Anonymous / Registered Finder.';
        } elseif ($finderMode === 'registered' && $finderUserId <= 0) {
            $error = 'Please select the registered student or staff member who surrendered the item.';
        } else {
            // Optional image upload / replacement
            $newImagePath = null;
            $newImageFull = null;
            if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
                $uploadCheck = validateSecureUpload($_FILES['image'], 3 * 1024 * 1024, false);
                if (!$uploadCheck['ok']) {
                    $error = $uploadCheck['error'];
                } else {
                    $uploadDir = __DIR__ . '/../uploads/';
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }
                    $filename = bin2hex(random_bytes(16)) . '.' . $uploadCheck['ext'];
                    $newImageFull = $uploadDir . $filename;
                    if (move_uploaded_file($_FILES['image']['tmp_name'], $newImageFull)) {
                        $newImagePath = 'uploads/' . $filename;
                    } else {
                        $newImageFull = null;
                        $error = 'Failed to save item photograph securely.';
                    }
                }
            }

            if ($error === '') {
                try {
                    $pdo->beginTransaction();

                    if ($isEditMode) {
                        $lockStmt = $pdo->prepare('SELECT * FROM items WHERE id = ? FOR UPDATE');
                        $lockStmt->execute([$editId]);
                        $lockedItem = $lockStmt->fetch(PDO::FETCH_ASSOC);

                        if (!$lockedItem) {
                            $pdo->rollBack();
                            if ($newImageFull && is_file($newImageFull)) @unlink($newImageFull);
                            $error = 'Item record no longer exists.';
                        } elseif (($concurrentLockError = $getEditBlockReason($lockedItem)) !== null) {
                            $pdo->rollBack();
                            if ($newImageFull && is_file($newImageFull)) @unlink($newImageFull);
                            http_response_code(403);
                            $editLockError = $concurrentLockError;
                            $error = $concurrentLockError;
                        } else {
                            $trackedFields = [
                                'title' => [$lockedItem['title'], $title],
                                'category' => [$lockedItem['category'], $category],
                                'location' => [$lockedItem['location'], $location],
                                'storage_location' => [$lockedItem['storage_location'], $storageLocation ?: null],
                                'item_date' => [$lockedItem['item_date'], $itemDate],
                                'description' => [$lockedItem['description'], $description],
                                'identifying_features' => [$lockedItem['identifying_features'], $identifyingFeatures ?: null],
                                'private_verification_details' => [$lockedItem['private_verification_details'], $privateDetails ?: null],
                                'internal_notes' => [$lockedItem['internal_notes'], $internalNotes ?: null],
                                'finder_name' => [$lockedItem['finder_name'], $finderName ?: null],
                            ];
                            $changedNames = [];
                            foreach ($trackedFields as $fName => [$oldVal, $newVal]) {
                                if ((string)$oldVal !== (string)$newVal) {
                                    $changedNames[] = $fName;
                                }
                            }
                            if ($newImagePath !== null) {
                                $changedNames[] = 'image';
                            }

                            $finalImg = $newImagePath ?? ($lockedItem['image'] ?? null);
                            $shouldPublishOnEdit = (
                                $intakeAction === 'publish'
                                && strtolower(trim((string)$lockedItem['type'])) === 'found'
                                && in_array(strtolower((string)$lockedItem['status']), ['pending', 'hidden'], true)
                            );
                            $actorId = currentUserId();

                            if ($shouldPublishOnEdit) {
                                $upd = $pdo->prepare("
                                    UPDATE items
                                    SET title = ?,
                                        category = ?,
                                        location = ?,
                                        storage_location = ?,
                                        item_date = ?,
                                        description = ?,
                                        identifying_features = ?,
                                        private_verification_details = ?,
                                        internal_notes = ?,
                                        finder_user_id = ?,
                                        finder_name = ?,
                                        finder_id_number = ?,
                                        finder_contact = ?,
                                        image = ?,
                                        received_by = COALESCE(received_by, ?),
                                        received_at = COALESCE(received_at, NOW()),
                                        status = 'approved',
                                        custody_status = 'published',
                                        published_by = COALESCE(published_by, ?),
                                        published_at = COALESCE(published_at, NOW()),
                                        reviewed_by = COALESCE(reviewed_by, ?),
                                        reviewed_at = COALESCE(reviewed_at, NOW()),
                                        updated_by = ?,
                                        updated_at = NOW()
                                    WHERE id = ?
                                ");
                                $upd->execute([
                                    $title,
                                    $category,
                                    $location,
                                    $storageLocation ?: null,
                                    $itemDate,
                                    $description,
                                    $identifyingFeatures ?: null,
                                    $privateDetails ?: null,
                                    $internalNotes ?: null,
                                    $finderUserId > 0 ? $finderUserId : null,
                                    $finderName ?: null,
                                    $finderIdNumber ?: null,
                                    $finderContact ?: null,
                                    $finalImg,
                                    $actorId,
                                    $actorId,
                                    $actorId,
                                    $actorId,
                                    $editId,
                                ]);
                            } else {
                                $upd = $pdo->prepare("
                                    UPDATE items
                                    SET title = ?,
                                        category = ?,
                                        location = ?,
                                        storage_location = ?,
                                        item_date = ?,
                                        description = ?,
                                        identifying_features = ?,
                                        private_verification_details = ?,
                                        internal_notes = ?,
                                        finder_user_id = ?,
                                        finder_name = ?,
                                        finder_id_number = ?,
                                        finder_contact = ?,
                                        image = ?,
                                        received_by = COALESCE(received_by, ?),
                                        received_at = COALESCE(received_at, NOW()),
                                        updated_by = ?,
                                        updated_at = NOW()
                                    WHERE id = ?
                                ");
                                $upd->execute([
                                    $title,
                                    $category,
                                    $location,
                                    $storageLocation ?: null,
                                    $itemDate,
                                    $description,
                                    $identifyingFeatures ?: null,
                                    $privateDetails ?: null,
                                    $internalNotes ?: null,
                                    $finderUserId > 0 ? $finderUserId : null,
                                    $finderName ?: null,
                                    $finderIdNumber ?: null,
                                    $finderContact ?: null,
                                    $finalImg,
                                    $actorId,
                                    $actorId,
                                    $editId,
                                ]);
                            }

                            $diffSummary = !empty($changedNames)
                                ? 'Updated fields: ' . implode(', ', $changedNames)
                                : 'Saved record review with no field changes';

                            logAudit($pdo, $actorId, 'ssg_edit_item', 'item', $editId, "SSG edited item #{$editId} ({$title}). {$diffSummary}");
                            if ($shouldPublishOnEdit) {
                                logAudit($pdo, $actorId, 'ssg_publish_item', 'item', $editId, "Published inventory item #{$editId} ({$title}) to public campus board");
                                findAndNotifyPossibleMatches($pdo, [
                                    'id'                   => $editId,
                                    'user_id'              => (int)$lockedItem['user_id'],
                                    'title'                => $title,
                                    'description'          => $description,
                                    'identifying_features' => $identifyingFeatures ?: null,
                                    'category'             => $category,
                                    'location'             => $location,
                                    'item_date'            => $itemDate,
                                    'type'                 => 'found',
                                    'status'               => 'approved',
                                ]);
                            }
                            $pdo->commit();

                            // Remove replaced photo file safely after commit
                            if ($newImagePath !== null && !empty($lockedItem['image']) && strpos($lockedItem['image'], 'uploads/') === 0) {
                                $oldImgFull = __DIR__ . '/../' . ltrim($lockedItem['image'], '/');
                                if (is_file($oldImgFull) && realpath($oldImgFull) !== realpath($newImageFull)) {
                                    @unlink($oldImgFull);
                                }
                            }

                            $existingItem = array_merge($lockedItem, [
                                'title' => $title,
                                'category' => $category,
                                'location' => $location,
                                'storage_location' => $storageLocation,
                                'item_date' => $itemDate,
                                'description' => $description,
                                'identifying_features' => $identifyingFeatures,
                                'private_verification_details' => $privateDetails,
                                'internal_notes' => $internalNotes,
                                'status' => $shouldPublishOnEdit ? 'approved' : $lockedItem['status'],
                                'custody_status' => $shouldPublishOnEdit ? 'published' : ($lockedItem['custody_status'] ?? 'in_custody'),
                                'image' => $finalImg,
                            ]);
                            $createdItemId = $editId;
                            $success = $shouldPublishOnEdit
                                ? "Inventory record #{$editId} updated and published to the public registry."
                                : "Inventory record #{$editId} updated and logged in audit trail.";
                        }
                    } else {
                        $statusToSave = $intakeAction === 'publish' ? 'approved' : 'hidden';
                        $custodyStatus = $intakeAction === 'publish' ? 'published' : 'in_custody';
                        $publishedBy = $intakeAction === 'publish' ? currentUserId() : null;
                        $publishedAt = $intakeAction === 'publish' ? date('Y-m-d H:i:s') : null;
                        $reviewedBy = $intakeAction === 'publish' ? currentUserId() : null;
                        $reviewedAt = $intakeAction === 'publish' ? date('Y-m-d H:i:s') : null;

                        $ins = $pdo->prepare("
                            INSERT INTO items (
                                user_id, finder_user_id, finder_name, finder_id_number, finder_contact,
                                title, description, identifying_features, private_verification_details, internal_notes,
                                category, location, storage_location, item_date, type, image,
                                status, custody_status, reviewed_by, reviewed_at,
                                received_by, received_at, published_by, published_at, created_at
                            ) VALUES (
                                ?, ?, ?, ?, ?,
                                ?, ?, ?, ?, ?,
                                ?, ?, ?, ?, 'found', ?,
                                ?, ?, ?, ?,
                                ?, ?, ?, ?, NOW()
                            )
                        ");
                        $ins->execute([
                            currentUserId(),
                            $finderUserId > 0 ? $finderUserId : null,
                            $finderName ?: null,
                            $finderIdNumber ?: null,
                            $finderContact ?: null,
                            $title,
                            $description,
                            $identifyingFeatures ?: null,
                            $privateDetails ?: null,
                            $internalNotes ?: null,
                            $category,
                            $location,
                            $storageLocation ?: null,
                            $itemDate,
                            $newImagePath,
                            $statusToSave,
                            $custodyStatus,
                            $reviewedBy,
                            $reviewedAt,
                            currentUserId(),
                            $receivedSqlDt,
                            $publishedBy,
                            $publishedAt,
                        ]);

                        $newId = (int)$pdo->lastInsertId();
                        logAudit(
                            $pdo,
                            currentUserId(),
                            'ssg_receive_item',
                            'item',
                            $newId,
                            "SSG logged found item #{$newId} ({$title}) surrendered by " . ($finderName ?: 'Finder') . ($intakeAction === 'publish' ? ' [Published immediately]' : ' [Internal inventory]')
                        );

                        if ($intakeAction === 'publish') {
                            logAudit($pdo, currentUserId(), 'ssg_publish_item', 'item', $newId, "Published found item #{$newId} ({$title}) to campus registry");
                            findAndNotifyPossibleMatches($pdo, [
                                'id'                   => $newId,
                                'user_id'              => currentUserId(),
                                'title'                => $title,
                                'description'          => $description,
                                'identifying_features' => $identifyingFeatures ?: null,
                                'category'             => $category,
                                'location'             => $location,
                                'item_date'            => $itemDate,
                                'type'                 => 'found',
                                'status'               => 'approved',
                            ]);
                        }

                        if ($finderUserId > 0 && $finderUserId !== currentUserId()) {
                            createNotification(
                                $pdo,
                                $finderUserId,
                                "Thank you! The SSG Office recorded your surrendered found item \"{$title}\" (Ref #{$newId}).",
                                $newId,
                                $intakeAction === 'publish' ? 'item.php?id=' . $newId : 'my_reports.php',
                                'Surrendered Item Logged by SSG',
                                true
                            );
                        }

                        $pdo->commit();
                        $createdItemId = $newId;

                        notifyAdminsByEmail($pdo, [
                            'event_key'   => 'admin_new_found_report',
                            'entity_type' => 'item',
                            'entity_id'   => $newId,
                            'subject'     => "New Found Item Logged (#{$newId}): {$title} — FindItBack",
                            'badge'       => 'New Found Item Intake',
                            'headline'    => 'New Surrendered Found Item Logged in SSG Custody',
                            'intro'       => 'SSG Office logged a physically surrendered found belonging.',
                            'details'     => [
                                'Item ID'    => '#' . $newId,
                                'Title'      => $title,
                                'Category'   => $category,
                                'Location'   => $location,
                                'Logged By'  => currentUserName(),
                                'Visibility' => $intakeAction === 'publish' ? 'Published Live' : 'Internal Inventory (Hidden)',
                            ],
                            'cta_label'   => 'View Inventory Queue',
                            'cta_path'    => 'admin/items.php?type=found',
                            'dedup_key'   => "admin_found_new_{$newId}",
                        ]);

                        $success = $intakeAction === 'publish'
                            ? "Found item #{$newId} received into SSG custody and published to the public registry."
                            : "Found item #{$newId} received into internal SSG inventory.";

                        // Reset creation fields for quick next intake
                        $title = $category = $location = $description = $identifyingFeatures = $privateDetails = $internalNotes = '';
                        $finderName = $finderIdNumber = $finderContact = '';
                        $finderUserId = 0;
                        $finderMode = 'walk_in';
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if ($newImageFull && is_file($newImageFull)) {
                        @unlink($newImageFull);
                    }
                    error_log('SSG receive/edit item error: ' . $e->getMessage());
                    $error = 'Unable to save the custody record. Please try again.';
                }
            }
        }
    }
}

$pageTitle = ($isEditMode ? 'Edit Custody Item #' . (int)$editId : 'Receive Surrendered Found Item') . ' - SSG Portal';
$footerMode = 'none';
require __DIR__ . '/../includes/header.php';
?>

<div class="fib-page fib-page-wide">

    <a href="<?= BASE_URL . (isSsg() ? 'ssg/index.php' : 'admin/items.php') ?>" class="fib-back-link">
        <?= renderIcon('arrow-left', '', 14) ?> Back to <?= isSsg() ? 'SSG Dashboard' : 'Custody Inventory' ?>
    </a>

    <header class="fib-page-header" style="margin-top:8px;">
        <div>
            <span class="fib-eyebrow">SSG Office Physical Custody</span>
            <h1 class="fib-page-title"><?= $isEditMode ? 'Edit Item Record #' . (int)$editId : 'Receive Surrendered Found Item' ?></h1>
            <p class="fib-page-subtitle">
                <?= $isEditMode
                    ? 'Update item details, confidential verification clues, or SSG custody metadata. All modifications are recorded in audit logs.'
                    : 'Record an item physically turned over to the SSG Office, separate public traits from confidential verification clues, and optionally publish it.' ?>
            </p>
        </div>
        <?php if ($isEditMode): ?>
            <div class="fib-header-actions">
                <a href="print_intake.php?item_id=<?= (int)$editId ?>" target="_blank" class="fib-btn fib-btn-outline fib-btn-sm">
                    <?= renderIcon('printer', '', 14) ?> Print Intake Slip
                </a>
            </div>
        <?php endif; ?>
    </header>

    <?php if ($error): ?>
        <div class="fib-alert fib-alert-danger" role="alert">
            <?= renderIcon('alert', '', 18) ?>
            <div class="fib-alert-body"><?= htmlspecialchars($error) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="fib-alert fib-alert-success" role="status" style="justify-content:space-between; align-items:center; flex-wrap:wrap;">
            <div style="display:flex; align-items:center; gap:10px;">
                <?= renderIcon('check', '', 18) ?>
                <div class="fib-alert-body"><strong><?= htmlspecialchars($success) ?></strong></div>
            </div>
            <?php if ($createdItemId): ?>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <a href="print_intake.php?item_id=<?= (int)$createdItemId ?>" target="_blank" class="fib-btn fib-btn-soft fib-btn-xs">
                        <?= renderIcon('printer', '', 13) ?> Print Intake Slip
                    </a>
                    <a href="items.php" class="fib-btn fib-btn-outline fib-btn-xs">View Inventory</a>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($isEditMode && $editLockError !== null): ?>
        <div class="fib-card fib-card-pad" style="max-width:740px;">
            <h2 class="fib-card-title" style="margin-bottom:8px;">Custody Record Locked</h2>
            <p style="margin:0 0 16px; color:var(--fib-muted); font-size:14px;">
                To protect audit integrity, non-found, returned/released, and closed-disposition items cannot be modified on this form.
            </p>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <a href="items.php" class="fib-btn fib-btn-primary fib-btn-sm">Back to Custody Inventory</a>
                <?php if (isAdmin()): ?>
                    <a href="unclaimed.php?custody=disposed" class="fib-btn fib-btn-outline fib-btn-sm">Open Closed Dispositions</a>
                <?php endif; ?>
            </div>
        </div>
    <?php else: ?>
    <form method="POST" action="receive_item.php<?= $isEditMode ? '?edit_id=' . (int)$editId : '' ?>" enctype="multipart/form-data">
        <?= csrfField() ?>
        <?php if ($isEditMode): ?>
            <input type="hidden" name="edit_id" value="<?= (int)$editId ?>">
        <?php endif; ?>

        <div class="fib-report-grid">
            <div class="fib-card fib-card-pad fib-form-stack">

                <div class="fib-grid-2">
                    <div>
                        <label for="title" class="fib-label">Item Name / General Title <span class="fib-req">*</span></label>
                        <input type="text" id="title" name="title" class="fib-input" maxlength="150" required placeholder="e.g. Black Wallet or Silver Casio Calculator" value="<?= htmlspecialchars($title) ?>">
                    </div>
                    <div>
                        <label for="category" class="fib-label">Category <span class="fib-req">*</span></label>
                        <select id="category" name="category" class="fib-select" required>
                            <option value="">Select Category</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= htmlspecialchars($cat) ?>" <?= $category === $cat ? 'selected' : '' ?>><?= htmlspecialchars($cat) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="fib-grid-2">
                    <div>
                        <label for="location" class="fib-label">Where Found (Campus Location) <span class="fib-req">*</span></label>
                        <input type="text" id="location" name="location" class="fib-input" maxlength="255" required placeholder="e.g. Main Academic Building - Room 203" value="<?= htmlspecialchars($location) ?>">
                    </div>
                    <div>
                        <label for="item_date" class="fib-label">Date Found <span class="fib-req">*</span></label>
                        <input type="date" id="item_date" name="item_date" class="fib-input" max="<?= date('Y-m-d') ?>" required value="<?= htmlspecialchars($itemDate) ?>">
                    </div>
                </div>

                <div class="fib-grid-2">
                    <div>
                        <label for="storage_location" class="fib-label">SSG Storage Shelf / Locker Reference</label>
                        <input type="text" id="storage_location" name="storage_location" class="fib-input" maxlength="150" placeholder="e.g. SSG Vault Shelf A-2" value="<?= htmlspecialchars($storageLocation) ?>">
                        <span class="fib-help">Internal custody tracking only (never shown publicly).</span>
                    </div>
                    <div>
                        <label for="received_at" class="fib-label">Date &amp; Time Physically Received</label>
                        <input type="datetime-local" id="received_at" name="received_at" class="fib-input" value="<?= htmlspecialchars($receivedAtLocal) ?>" <?= $isEditMode ? 'readonly' : '' ?>>
                    </div>
                </div>

                <div>
                    <label for="description" class="fib-label">Public Description <span class="fib-req">*</span></label>
                    <textarea id="description" name="description" class="fib-textarea" rows="3" maxlength="1000" required placeholder="Describe only safe general appearance (type, general color, size). Avoid giving away secret proofs needed to verify the real owner."><?= htmlspecialchars($description) ?></textarea>
                    <span class="fib-help">Displayed publicly if published. Do NOT put serial numbers or secret owner-test details here.</span>
                </div>

                <div class="fib-subpanel" style="border-style:dashed; border-color:var(--fib-border-strong);">
                    <label for="private_details" class="fib-subpanel-title">
                        <?= renderIcon('lock', '', 14) ?> Confidential Verification Clues (Private SSG Use Only)
                    </label>
                    <textarea id="private_details" name="private_details" class="fib-textarea" rows="3" placeholder="e.g. Exact card names inside wallet, serial number, wallpaper description, engraved initials..."><?= htmlspecialchars($privateDetails) ?></textarea>
                    <span class="fib-help">Never exposed on public pages. Used strictly by SSG personnel to test ownership claims.</span>
                </div>

                <div>
                    <label for="identifying_features" class="fib-label">Additional Observable Traits <span style="font-weight:400; color:var(--fib-muted);">(Internal Reference)</span></label>
                    <textarea id="identifying_features" name="identifying_features" class="fib-textarea" rows="2" maxlength="500" placeholder="Distinctive marks noted during physical inspection..."><?= htmlspecialchars($identifyingFeatures) ?></textarea>
                </div>

                <div>
                    <label for="internal_notes" class="fib-label">Internal SSG Custody Notes</label>
                    <textarea id="internal_notes" name="internal_notes" class="fib-textarea" rows="2" placeholder="Internal condition notes, handover circumstances, or locker logs..."><?= htmlspecialchars($internalNotes) ?></textarea>
                </div>

                <div style="display:flex; justify-content:flex-end; gap:10px; flex-wrap:wrap; padding-top:16px; border-top:1px solid var(--fib-border);">
                    <a href="items.php" class="fib-btn fib-btn-outline">Cancel</a>
                    <?php if ($isEditMode): ?>
                        <button type="submit" name="intake_action" value="inventory" class="fib-btn fib-btn-outline">
                            Save Changes (Audit Logged)
                        </button>
                        <?php if (strtolower(trim((string)($existingItem['type'] ?? ''))) === 'found' && in_array(strtolower((string)($existingItem['status'] ?? '')), ['pending', 'hidden'], true)): ?>
                            <button type="submit" name="intake_action" value="publish" class="fib-btn fib-btn-primary">
                                Save &amp; Publish Listing
                            </button>
                        <?php endif; ?>
                    <?php else: ?>
                        <button type="submit" name="intake_action" value="inventory" class="fib-btn fib-btn-outline">
                            Save to Internal Inventory Only
                        </button>
                        <button type="submit" name="intake_action" value="publish" class="fib-btn fib-btn-primary">
                            Save &amp; Publish Listing
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <div style="display:flex; flex-direction:column; gap:20px;">

                <!-- FINDER / SURRENDERING PARTY (PRIVATE) -->
                <div class="fib-card fib-card-pad fib-form-stack">
                    <h2 class="fib-card-title" style="display:flex; align-items:center; gap:8px;">
                        <?= renderIcon('user', '', 17) ?> Surrendering Party (Finder)
                    </h2>
                    <p class="fib-card-subtitle" style="margin-top:-10px;">Stored privately in SSG custody intake records and intake slips only.</p>

                    <div>
                        <label for="finder_mode" class="fib-label">Finder Classification</label>
                        <select id="finder_mode" name="finder_mode" class="fib-select" onchange="toggleFinderFields()">
                            <option value="walk_in" <?= $finderMode === 'walk_in' ? 'selected' : '' ?>>Walk-In Student / Staff (Manual Entry)</option>
                            <option value="registered" <?= $finderMode === 'registered' ? 'selected' : '' ?>>Select Registered Account</option>
                            <option value="anonymous" <?= $finderMode === 'anonymous' ? 'selected' : '' ?>>Anonymous Surrender</option>
                        </select>
                    </div>

                    <div id="finderRegisteredGroup" style="display:<?= $finderMode === 'registered' ? 'block' : 'none' ?>;">
                        <label for="finder_user_id" class="fib-label">Select Registered Finder</label>
                        <select id="finder_user_id" name="finder_user_id" class="fib-select">
                            <option value="0">Choose registered CTU member...</option>
                            <?php foreach ($registeredUsers as $ru): ?>
                                <option value="<?= (int)$ru['id'] ?>" <?= $finderUserId === (int)$ru['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ru['name']) ?> (<?= htmlspecialchars($ru['student_id'] ?: $ru['email']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div id="finderManualGroup" class="fib-form-stack" style="display:<?= $finderMode === 'walk_in' ? 'flex' : 'none' ?>;">
                        <div>
                            <label for="finder_name" class="fib-label">Surrendered By (Full Name)</label>
                            <input type="text" id="finder_name" name="finder_name" class="fib-input" maxlength="120" placeholder="e.g. Maria Santos" value="<?= htmlspecialchars($finderName) ?>">
                        </div>
                        <div>
                            <label for="finder_id_number" class="fib-label">Finder Student / Staff ID</label>
                            <input type="text" id="finder_id_number" name="finder_id_number" class="fib-input" maxlength="50" placeholder="Optional ID number" value="<?= htmlspecialchars($finderIdNumber) ?>">
                        </div>
                        <div>
                            <label for="finder_contact" class="fib-label">Contact Number / Info</label>
                            <input type="text" id="finder_contact" name="finder_contact" class="fib-input" maxlength="50" placeholder="Optional phone or department" value="<?= htmlspecialchars($finderContact) ?>">
                        </div>
                    </div>
                </div>

                <!-- ITEM PHOTOGRAPH -->
                <div class="fib-card fib-card-pad fib-form-stack">
                    <h2 class="fib-card-title" style="display:flex; align-items:center; gap:8px;">
                        <?= renderIcon('upload', '', 17) ?> Item Photograph
                    </h2>
                    <?php if (!empty($existingItem['image'])): ?>
                        <div class="fib-subpanel" style="text-align:center;">
                            <img src="<?= BASE_URL . htmlspecialchars($existingItem['image']) ?>" alt="Current Photo" style="max-height:150px; border-radius:var(--fib-radius-md); object-fit:contain;">
                            <span class="fib-help">Upload a new file below only if replacing the current photo.</span>
                        </div>
                    <?php endif; ?>
                    <div>
                        <label for="image" class="fib-label">Upload Photo (JPG, PNG, WEBP, max 3MB)</label>
                        <input type="file" id="image" name="image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" class="fib-file-input">
                        <span class="fib-help">Only upload photos that do not expose sensitive personal numbers (e.g., cover card numbers before photographing).</span>
                    </div>
                </div>

            </div>
        </div>
    </form>
    <?php endif; ?>
</div>

<script>
function toggleFinderFields() {
    const mode = document.getElementById('finder_mode')?.value || 'walk_in';
    const reg = document.getElementById('finderRegisteredGroup');
    const man = document.getElementById('finderManualGroup');
    if (reg) reg.style.display = mode === 'registered' ? 'block' : 'none';
    if (man) man.style.display = mode === 'walk_in' ? 'flex' : 'none';
}
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
