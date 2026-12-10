<?php
/**
 * Shared submission lifecycle, editability, alternative evidence,
 * structured information-request, and revision history helpers.
 */

if (!defined('FIB_SUBMISSIONS_LOADED')) {
    define('FIB_SUBMISSIONS_LOADED', true);

    /**
     * Valid report / item statuses across user & custodian workflows.
     */
    function validItemStatuses(): array {
        return ['pending', 'needs_information', 'approved', 'rejected', 'hidden', 'returned'];
    }

    /**
     * Valid claim statuses across user & custodian workflows.
     */
    function validClaimStatuses(): array {
        return ['pending', 'needs_information', 'under_verification', 'approved', 'completed', 'rejected'];
    }

    /**
     * Decode JSON alternative evidence payload safely into normalized keys.
     */
    function parseAlternativeEvidence(?string $json): array {
        $defaults = [
            'brand_model'          => '',
            'color_size'           => '',
            'unique_marks'         => '',
            'contents_accessories' => '',
            'purchase_info'        => '',
            'owner_only_details'   => '',
            'verification_answers' => '',
            'no_photo_reason'      => '',
        ];

        if ($json === null || trim($json) === '') {
            return $defaults;
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return $defaults;
        }

        foreach ($defaults as $k => $empty) {
            if (isset($decoded[$k]) && is_string($decoded[$k])) {
                $defaults[$k] = trim($decoded[$k]);
            }
        }
        return $defaults;
    }

    /**
     * Extract, validate, and encode alternative identifying evidence from POST data.
     */
    function extractAlternativeEvidenceFromPost(array $post, bool $includeVerificationAnswers = false): array {
        $photoUnavailable = !empty($post['photo_unavailable']) && (string)$post['photo_unavailable'] === '1';

        $data = [
            'brand_model'          => mb_substr(trim((string)($post['alt_brand_model'] ?? '')), 0, 200),
            'color_size'           => mb_substr(trim((string)($post['alt_color_size'] ?? '')), 0, 200),
            'unique_marks'         => mb_substr(trim((string)($post['alt_unique_marks'] ?? '')), 0, 400),
            'contents_accessories' => mb_substr(trim((string)($post['alt_contents_accessories'] ?? '')), 0, 400),
            'purchase_info'        => mb_substr(trim((string)($post['alt_purchase_info'] ?? '')), 0, 250),
            'owner_only_details'   => mb_substr(trim((string)($post['alt_owner_only_details'] ?? '')), 0, 500),
            'verification_answers' => $includeVerificationAnswers
                ? mb_substr(trim((string)($post['alt_verification_answers'] ?? '')), 0, 600)
                : '',
            'no_photo_reason'      => $photoUnavailable
                ? mb_substr(trim((string)($post['no_photo_reason'] ?? '')), 0, 250)
                : '',
        ];

        $hasAny = false;
        foreach ($data as $val) {
            if ($val !== '') {
                $hasAny = true;
                break;
            }
        }

        $parts = [];
        $labelMap = [
            'brand_model'          => 'Brand / Model',
            'color_size'           => 'Color / Size',
            'unique_marks'         => 'Unique Marks / Stickers / Scratches',
            'contents_accessories' => 'Contents / Accessories',
            'purchase_info'        => 'Approx. Purchase Date / Location',
            'owner_only_details'   => 'Owner-Only Details',
            'verification_answers' => 'Answers to Admin Verification Questions',
            'no_photo_reason'      => 'Photo Unavailable Note',
        ];
        foreach ($labelMap as $k => $lbl) {
            if ($data[$k] !== '') {
                $parts[] = $lbl . ': ' . $data[$k];
            }
        }

        $json = $hasAny ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

        return [
            'photo_unavailable' => $photoUnavailable ? 1 : 0,
            'has_any'           => $hasAny,
            'data'              => $data,
            'json'              => $json !== false ? $json : null,
            'summary'           => implode('; ', $parts),
        ];
    }

    /**
     * Render structured alternative evidence HTML cleanly and safely.
     * Hides confidential owner-only fields when $includeConfidential is false.
     */
    function renderAlternativeEvidenceHtml(?string $json, bool $photoUnavailable = false, bool $includeConfidential = true): string {
        $alt = parseAlternativeEvidence($json);
        $fieldLabels = [
            'brand_model' => 'Brand / Model',
            'color_size'  => 'Color / Size',
        ];
        if ($includeConfidential) {
            $fieldLabels['unique_marks'] = 'Unique Marks / Stickers / Scratches';
            $fieldLabels['contents_accessories'] = 'Contents / Accessories';
            $fieldLabels['purchase_info'] = 'Purchase Date / Place';
            $fieldLabels['owner_only_details'] = 'Confidential Owner-Only Details';
            $fieldLabels['verification_answers'] = 'Answers to Verification Questions';
            $fieldLabels['no_photo_reason'] = 'Photo Unavailable Context';
        }

        $rows = [];
        foreach ($fieldLabels as $key => $label) {
            if ($alt[$key] !== '') {
                $rows[] = '<div style="font-size:12px; line-height:1.45;">'
                    . '<strong style="color:var(--fib-ink);">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ':</strong> '
                    . '<span style="color:var(--fib-text);">' . nl2br(htmlspecialchars($alt[$key], ENT_QUOTES, 'UTF-8')) . '</span>'
                    . '</div>';
            }
        }

        if (!$photoUnavailable && empty($rows)) {
            return '';
        }

        $html = '<div class="fib-subpanel" style="margin-top:8px; padding:10px 12px; display:flex; flex-direction:column; gap:5px; border-color:var(--fib-info-border); background:var(--fib-surface-alt);">';
        if ($photoUnavailable) {
            $html .= '<div style="display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap;">'
                . '<strong style="font-size:12px; color:var(--fib-primary-strong);">Alternative Identifying Evidence</strong>'
                . '<span class="fib-badge fib-badge-info" style="font-size:10.5px;">Photo Unavailable &mdash; Descriptive Evidence</span>'
                . '</div>';
        } else {
            $html .= '<strong style="font-size:12px; color:var(--fib-primary-strong);">Supplemental Structured Details</strong>';
        }
        $html .= implode('', $rows);
        if ($photoUnavailable && empty($rows)) {
            $html .= '<div style="font-size:12px; color:var(--fib-muted);">Submitter indicated no photograph is currently available and provided detailed identifying descriptions.</div>';
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * Check whether a user may edit a lost-item report submission.
     */
    function canUserEditLostReport(array $item, int $userId, bool $hasBlockingClaims = false): array {
        if ($userId <= 0 || (int)($item['user_id'] ?? 0) !== $userId) {
            return ['editable' => false, 'reason' => 'Access denied: you may only edit your own lost-item reports.'];
        }
        if (strtolower(trim((string)($item['type'] ?? ''))) !== 'lost') {
            return ['editable' => false, 'reason' => 'Only student/staff lost-item reports can be edited through this form.'];
        }
        $status = strtolower(trim((string)($item['status'] ?? '')));
        if (!in_array($status, ['pending', 'needs_information'], true)) {
            return ['editable' => false, 'reason' => 'Locked: reports that are already ' . ucwords(str_replace('_', ' ', $status)) . ' cannot be edited.'];
        }
        if (!empty($item['received_at']) || !in_array(strtolower(trim((string)($item['custody_status'] ?? 'none'))), ['', 'none'], true)) {
            return ['editable' => false, 'reason' => 'Locked: this item already has active SSG custody tracking.'];
        }
        if (!empty($item['disposition_status'])) {
            return ['editable' => false, 'reason' => 'Locked: closed or disposed records cannot be modified.'];
        }
        if ($hasBlockingClaims) {
            return ['editable' => false, 'reason' => 'Locked: claims are linked to this record.'];
        }
        return ['editable' => true, 'reason' => ''];
    }

    /**
     * Check whether a user may edit their own ownership claim submission.
     */
    function canUserEditClaim(array $claim, array $item, int $userId): array {
        if ($userId <= 0 || (int)($claim['user_id'] ?? 0) !== $userId) {
            return ['editable' => false, 'reason' => 'Access denied: you may only edit ownership claims belonging to your account.'];
        }
        $cStatus = strtolower(trim((string)($claim['status'] ?? '')));
        $iStatus = strtolower(trim((string)($item['status'] ?? '')));
        $iCustody = strtolower(trim((string)($item['custody_status'] ?? 'none')));
        $iDisp = trim((string)($item['disposition_status'] ?? ''));

        if ($iStatus === 'returned' || $iCustody === 'released' || !empty($claim['released_at'])) {
            return ['editable' => false, 'reason' => 'Locked: this item has already been physically released or returned.'];
        }
        if (in_array($iDisp, ['archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'], true)) {
            return ['editable' => false, 'reason' => 'Locked: this item has closed under administrative disposition.'];
        }
        if (in_array($cStatus, ['approved', 'completed', 'rejected'], true)) {
            return ['editable' => false, 'reason' => 'Locked: claims with status "' . ucwords(str_replace('_', ' ', $cStatus)) . '" are finalized and cannot be edited.'];
        }
        if ($cStatus === 'under_verification' && empty($claim['evidence_requested_at'])) {
            return ['editable' => false, 'reason' => 'This claim is currently locked in active SSG verification unless the reviewer requests additional information.'];
        }
        if (!in_array($cStatus, ['pending', 'needs_information', 'under_verification'], true)) {
            return ['editable' => false, 'reason' => 'This claim is not editable in its current status.'];
        }
        return ['editable' => true, 'reason' => ''];
    }

    /**
     * Record a structured revision row capturing what changed on a user or resubmitted record.
     */
    function recordSubmissionRevision(
        PDO $pdo,
        string $entityType,
        int $entityId,
        int $editedBy,
        string $changeSummary,
        array $previousSnapshot,
        array $updatedSnapshot
    ): int {
        $revStmt = $pdo->prepare('SELECT COALESCE(MAX(revision_number), 0) + 1 FROM submission_revisions WHERE entity_type = ? AND entity_id = ?');
        $revStmt->execute([$entityType, $entityId]);
        $nextRev = (int)$revStmt->fetchColumn();
        if ($nextRev < 1) {
            $nextRev = 1;
        }

        $prevJson = json_encode($previousSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $updJson = json_encode($updatedSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $ins = $pdo->prepare(
            "INSERT INTO submission_revisions
                (entity_type, entity_id, edited_by, revision_number, change_summary, previous_snapshot, updated_snapshot, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())"
        );
        $ins->execute([
            $entityType,
            $entityId,
            $editedBy > 0 ? $editedBy : null,
            $nextRev,
            mb_substr($changeSummary, 0, 500),
            $prevJson !== false ? $prevJson : null,
            $updJson !== false ? $updJson : null,
        ]);

        return (int)$pdo->lastInsertId();
    }

    /**
     * Create a structured information request for an item or claim, superseding prior open prompts.
     */
    function createInformationRequest(
        PDO $pdo,
        string $entityType,
        int $entityId,
        int $requestedBy,
        string $reasonCategory,
        string $message,
        ?string $specificFieldsNeeded = null,
        string $photoRequested = 'optional',
        ?string $verificationQuestions = null
    ): int {
        $photoVal = in_array($photoRequested, ['required', 'optional', 'not_needed'], true) ? $photoRequested : 'optional';

        $sup = $pdo->prepare("UPDATE information_requests SET status = 'superseded' WHERE entity_type = ? AND entity_id = ? AND status = 'open'");
        $sup->execute([$entityType, $entityId]);

        $ins = $pdo->prepare(
            "INSERT INTO information_requests
                (entity_type, entity_id, requested_by, reason_category, message, specific_fields_needed, photo_requested, verification_questions, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'open', NOW())"
        );
        $ins->execute([
            $entityType,
            $entityId,
            $requestedBy > 0 ? $requestedBy : null,
            mb_substr(trim($reasonCategory) !== '' ? trim($reasonCategory) : 'Additional Details Needed', 0, 80),
            trim($message),
            $specificFieldsNeeded !== null && trim($specificFieldsNeeded) !== '' ? mb_substr(trim($specificFieldsNeeded), 0, 255) : null,
            $photoVal,
            $verificationQuestions !== null && trim($verificationQuestions) !== '' ? trim($verificationQuestions) : null,
        ]);

        return (int)$pdo->lastInsertId();
    }

    /**
     * Mark open information requests as answered when the submitter edits and resubmits.
     */
    function answerOpenInformationRequests(
        PDO $pdo,
        string $entityType,
        int $entityId,
        int $respondedBy,
        ?string $responseNote = null
    ): int {
        $upd = $pdo->prepare(
            "UPDATE information_requests
             SET status = 'answered',
                 response_note = ?,
                 responded_by = ?,
                 responded_at = NOW()
             WHERE entity_type = ? AND entity_id = ? AND status = 'open'"
        );
        $upd->execute([
            $responseNote !== null && trim($responseNote) !== '' ? trim($responseNote) : 'Updated and resubmitted by owner.',
            $respondedBy > 0 ? $respondedBy : null,
            $entityType,
            $entityId,
        ]);
        return $upd->rowCount();
    }

    /**
     * Batch fetch information requests grouped cleanly by entity_id (descending newest-first).
     */
    function fetchEntityInfoRequests(PDO $pdo, string $entityType, array $entityIds): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $entityIds), static fn($v) => $v > 0)));
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT ir.*, req.name AS requested_by_name, resp.name AS responded_by_name
                FROM information_requests ir
                LEFT JOIN users req ON ir.requested_by = req.id
                LEFT JOIN users resp ON ir.responded_by = resp.id
                WHERE ir.entity_type = ? AND ir.entity_id IN ({$placeholders})
                ORDER BY ir.created_at DESC, ir.id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([$entityType], $ids));
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[(int)$row['entity_id']][] = $row;
        }
        return $grouped;
    }

    /**
     * Batch fetch submission revisions grouped cleanly by entity_id (newest-first).
     */
    function fetchEntityRevisions(PDO $pdo, string $entityType, array $entityIds): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $entityIds), static fn($v) => $v > 0)));
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT sr.*, u.name AS editor_name
                FROM submission_revisions sr
                LEFT JOIN users u ON sr.edited_by = u.id
                WHERE sr.entity_type = ? AND sr.entity_id IN ({$placeholders})
                ORDER BY sr.revision_number DESC, sr.id DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([$entityType], $ids));
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[(int)$row['entity_id']][] = $row;
        }
        return $grouped;
    }

    /**
     * Return shared photo unavailable informational notice text.
     */
    function photoUnavailableNoticeText(): string {
        return "Don't have a photograph? That's okay. You may provide a detailed description and other identifying information to help the SSG office verify your submission.";
    }

    /**
     * Render standardized "I cannot provide a photograph" checkbox + alternative evidence fields + notice.
     */
    function renderAlternativeEvidenceFormBlock(
        array $altData,
        bool $photoUnavailable,
        bool $isClaimContext = false,
        ?string $adminVerificationQuestions = null,
        string $idPrefix = 'alt'
    ): string {
        $checkedAttr = $photoUnavailable ? 'checked' : '';
        $panelDisplay = ($photoUnavailable || !empty(array_filter($altData))) ? 'flex' : 'none';
        $noticeText = photoUnavailableNoticeText();

        ob_start();
        ?>
        <div class="fib-subpanel" style="padding:14px 16px; border-color:var(--fib-info-border); background:var(--fib-surface-alt);">
            <label style="display:flex; align-items:flex-start; gap:9px; cursor:pointer; font-size:13.5px; font-weight:700; color:var(--fib-ink); margin:0;">
                <input
                    type="checkbox"
                    id="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_photo_unavailable"
                    name="photo_unavailable"
                    value="1"
                    class="fib-alt-evidence-toggle"
                    data-target="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_alt_fields"
                    style="width:16px; height:16px; margin-top:2px; accent-color:var(--fib-primary); flex-shrink:0;"
                    <?= $checkedAttr ?>
                >
                <span>I cannot provide a photograph.</span>
            </label>
            <p style="margin:6px 0 0 25px; font-size:12px; color:var(--fib-info-text); line-height:1.5;">
                <?= htmlspecialchars($noticeText, ENT_QUOTES, 'UTF-8') ?>
            </p>

            <div id="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_alt_fields" style="display:<?= $panelDisplay ?>; flex-direction:column; gap:10px; margin-top:12px; padding-top:12px; border-top:1px dashed var(--fib-border-strong);">
                <?php if ($isClaimContext && $adminVerificationQuestions !== null && trim($adminVerificationQuestions) !== ''): ?>
                    <div style="background:var(--fib-warning-bg); border:1px solid var(--fib-warning-border); border-radius:var(--fib-radius-sm); padding:9px 11px; font-size:12px; color:var(--fib-warning-text);">
                        <strong style="display:block; margin-bottom:3px;">Administrator Verification Questions:</strong>
                        <?= nl2br(htmlspecialchars(trim($adminVerificationQuestions), ENT_QUOTES, 'UTF-8')) ?>
                    </div>
                    <div>
                        <label for="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_verification_answers" class="fib-label">Answers to Administrator Questions <span style="font-weight:400; color:var(--fib-muted);">(Optional)</span></label>
                        <textarea id="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_verification_answers" name="alt_verification_answers" rows="2" maxlength="600" class="fib-textarea" placeholder="Answer any questions raised by SSG / Administrator..."><?= htmlspecialchars($altData['verification_answers'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                    </div>
                <?php endif; ?>

                <div class="fib-grid-2">
                    <div>
                        <label for="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_brand_model" class="fib-label">Brand / Model <span style="font-weight:400; color:var(--fib-muted);">(Optional)</span></label>
                        <input type="text" id="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_brand_model" name="alt_brand_model" class="fib-input" maxlength="200" placeholder="e.g. Casio F-91W, Aquaflask 32oz" value="<?= htmlspecialchars($altData['brand_model'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div>
                        <label for="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_color_size" class="fib-label">Color / Size <span style="font-weight:400; color:var(--fib-muted);">(Optional)</span></label>
                        <input type="text" id="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_color_size" name="alt_color_size" class="fib-input" maxlength="200" placeholder="e.g. Matte Navy Blue, Medium" value="<?= htmlspecialchars($altData['color_size'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>

                <div>
                    <label for="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_unique_marks" class="fib-label">Unique Marks, Scratches, or Stickers <span style="font-weight:400; color:var(--fib-muted);">(Optional)</span></label>
                    <textarea id="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_unique_marks" name="alt_unique_marks" rows="2" maxlength="400" class="fib-textarea" placeholder="Describe dents, engravings, keychains, stickers, or worn edges..."><?= htmlspecialchars($altData['unique_marks'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>

                <div class="fib-grid-2">
                    <div>
                        <label for="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_contents_accessories" class="fib-label">Contents / Accessories <span style="font-weight:400; color:var(--fib-muted);">(Optional)</span></label>
                        <input type="text" id="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_contents_accessories" name="alt_contents_accessories" class="fib-input" maxlength="400" placeholder="e.g. USB cord inside pouch, two coins" value="<?= htmlspecialchars($altData['contents_accessories'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div>
                        <label for="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_purchase_info" class="fib-label">Approx. Purchase Date / Place <span style="font-weight:400; color:var(--fib-muted);">(Optional)</span></label>
                        <input type="text" id="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_purchase_info" name="alt_purchase_info" class="fib-input" maxlength="250" placeholder="e.g. Ayala Cebu Store, Jan 2026" value="<?= htmlspecialchars($altData['purchase_info'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>

                <div>
                    <label for="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_owner_only_details" class="fib-label"><?= renderIcon('lock', '', 12) ?> Additional Owner-Only Details <span style="font-weight:400; color:var(--fib-muted);">(Confidential &amp; Optional)</span></label>
                    <textarea id="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_owner_only_details" name="alt_owner_only_details" rows="2" maxlength="500" class="fib-textarea" placeholder="Details only the true owner would know (e.g., wallpaper, hidden notes, partial PIN/initials)..."><?= htmlspecialchars($altData['owner_only_details'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>

                <div>
                    <label for="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_no_photo_reason" class="fib-label">Note on Photo Availability <span style="font-weight:400; color:var(--fib-muted);">(Optional)</span></label>
                    <input type="text" id="<?= htmlspecialchars($idPrefix, ENT_QUOTES, 'UTF-8') ?>_no_photo_reason" name="no_photo_reason" class="fib-input" maxlength="250" placeholder="e.g. Never took a picture prior to losing the item" value="<?= htmlspecialchars($altData['no_photo_reason'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
            </div>
        </div>
        <?php
        return (string)ob_get_clean();
    }

    /**
     * Determine whether an item record has closed under formal campus disposition.
     */
    function isItemClosedDisposition(array $item): bool {
        $disp = strtolower(trim((string)($item['disposition_status'] ?? '')));
        $custody = strtolower(trim((string)($item['custody_status'] ?? '')));
        return $custody === 'disposed'
            || in_array($disp, ['archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'], true);
    }

    /**
     * Batch fetch item IDs that currently have an approved or completed claim reservation.
     *
     * @return array<int, bool>
     */
    function fetchActiveApprovedItemIds(PDO $pdo, array $itemIds): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn($v) => $v > 0)));
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            "SELECT DISTINCT item_id
             FROM claims
             WHERE item_id IN ({$placeholders})
               AND LOWER(status) IN ('approved', 'completed')"
        );
        $stmt->execute($ids);
        $reserved = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $iid) {
            $reserved[(int)$iid] = true;
        }
        return $reserved;
    }

    /**
     * Batch fetch the current user's highest-priority claim summary per item ID.
     * Active/completed claims always take precedence over earlier rejected claims.
     *
     * @return array<int, array<string, mixed>>
     */
    function fetchUserLatestClaimsByItem(PDO $pdo, int $userId, array $itemIds): array {
        if ($userId <= 0) {
            return [];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn($v) => $v > 0)));
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            "SELECT id, item_id, status, created_at
             FROM claims
             WHERE user_id = ?
               AND item_id IN ({$placeholders})
             ORDER BY CASE WHEN LOWER(status) = 'rejected' THEN 1 ELSE 0 END ASC, created_at DESC, id DESC"
        );
        $stmt->execute(array_merge([$userId], $ids));
        $byItem = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $iid = (int)$row['item_id'];
            if (!isset($byItem[$iid])) {
                $byItem[$iid] = $row;
            }
        }
        return $byItem;
    }

    /**
     * Single source of truth for whether a student/user may initiate a new ownership claim on an item.
     *
     * @return array{
     *   can_request_claim: bool,
     *   reason_code: string,
     *   existing_claim_status: string,
     *   is_closed_disposition: bool,
     *   is_owner: bool,
     *   is_reserved: bool
     * }
     */
    function evaluateItemClaimAvailability(
        array $item,
        bool $isLoggedIn,
        int $currentUid,
        bool $isCustodianUser,
        array $userEligibility,
        ?array $existingClaim = null,
        bool $itemHasApprovedOrCompletedClaim = false
    ): array {
        $itemType = strtolower(trim((string)($item['type'] ?? '')));
        $itemStatus = strtolower(trim((string)($item['status'] ?? '')));
        $itemCustody = strtolower(trim((string)($item['custody_status'] ?? 'none')));
        $isClosed = isItemClosedDisposition($item);
        $isOwner = $isLoggedIn && $currentUid > 0 && ($currentUid === (int)($item['user_id'] ?? 0));
        $claimStatus = $existingClaim ? strtolower(trim((string)($existingClaim['status'] ?? ''))) : '';
        $isActiveClaim = in_array($claimStatus, ['pending', 'needs_information', 'under_verification', 'approved'], true);
        $isCompletedClaim = ($claimStatus === 'completed');
        $isReserved = $itemHasApprovedOrCompletedClaim || ($itemCustody === 'ready_for_release');

        $reasonCode = 'eligible';
        $canRequest = false;

        if ($itemType !== 'found') {
            $reasonCode = 'not_found_item';
        } elseif ($itemStatus === 'returned' || $itemCustody === 'released') {
            $reasonCode = 'returned_or_released';
        } elseif ($isClosed) {
            $reasonCode = 'closed_disposition';
        } elseif ($itemStatus !== 'approved') {
            $reasonCode = 'not_published';
        } elseif ($isOwner) {
            $reasonCode = 'is_owner';
        } elseif (!$isLoggedIn || $currentUid <= 0) {
            $reasonCode = 'not_logged_in';
        } elseif ($isCustodianUser) {
            $reasonCode = 'is_custodian';
        } elseif ($isActiveClaim) {
            $reasonCode = 'existing_active_claim';
        } elseif ($isCompletedClaim) {
            $reasonCode = 'existing_completed_claim';
        } elseif ($isReserved) {
            $reasonCode = 'item_reserved';
        } elseif (empty($userEligibility['eligible'])) {
            $reasonCode = 'user_unverified';
        } else {
            $canRequest = true;
        }

        return [
            'can_request_claim'     => $canRequest,
            'reason_code'           => $reasonCode,
            'existing_claim_status' => $claimStatus,
            'is_closed_disposition' => $isClosed,
            'is_owner'              => $isOwner,
            'is_reserved'           => $isReserved,
        ];
    }
}
