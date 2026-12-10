<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';
require_once __DIR__ . '/../includes/submissions.php';
require_once __DIR__ . '/../includes/print_helpers.php';

requireCustodian();

$custodyOfficeName = getSystemSetting($pdo, 'custody_office_name', 'Supreme Student Government (SSG) Office');

$itemId = filter_input(INPUT_GET, 'item_id', FILTER_VALIDATE_INT);
if (!$itemId) {
    $itemId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
}
if (!$itemId) {
    http_response_code(400);
    die('Invalid item reference.');
}

$stmt = $pdo->prepare("
    SELECT items.*,
           users.id AS reporter_id, users.name AS reporter_name,
           users.student_id AS reporter_student_id,
           users.user_type AS reporter_user_type,
           rec.name AS receiver_name
    FROM items
    JOIN users ON items.user_id = users.id
    LEFT JOIN users rec ON items.received_by = rec.id
    WHERE items.id = ?
");
$stmt->execute([$itemId]);
$item = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$item) {
    http_response_code(404);
    die('Item record not found.');
}

if (strtolower((string)$item['type']) !== 'found') {
    http_response_code(400);
    die('Official property intake slips can only be generated for Found item reports.');
}

$receiptNo = 'CTU-DB-INTAKE-' . date('Y', strtotime($item['received_at'] ?: $item['created_at'])) . '-' . str_pad((string)$item['id'], 5, '0', STR_PAD_LEFT);
logAudit($pdo, currentUserId(), 'view_intake_slip', 'item', (int)$itemId, "Generated/viewed intake slip {$receiptNo}");

$printDate = date('F d, Y · h:i A');
$custodianRecorded = !empty($item['receiver_name']);
$custodianName = $custodianRecorded ? $item['receiver_name'] : 'Not Recorded';
$receivedRecorded = !empty($item['received_at']);
$receivedDisplay = $receivedRecorded
    ? date('F d, Y · h:i A', strtotime($item['received_at']))
    : 'Not Recorded (Pending Physical Turn-in)';

$finderName = trim((string)($item['finder_name'] ?? ''));
if ($finderName === '' && !empty($item['finder_user_id'])) {
    $finderName = $item['reporter_name'];
}
$finderDisplay = $finderName !== '' ? $finderName : 'Not Recorded';

$finderIdDisplay = trim((string)($item['finder_id_number'] ?? '')) !== ''
    ? $item['finder_id_number']
    : (!empty($item['finder_user_id']) && !empty($item['reporter_student_id']) ? $item['reporter_student_id'] : 'Not Recorded');

$finderContactDisplay = trim((string)($item['finder_contact'] ?? '')) !== ''
    ? $item['finder_contact']
    : 'Not Recorded';

$conditionRemarks = trim((string)($item['internal_notes'] ?? ''));
if ($conditionRemarks === '') {
    $conditionRemarks = trim((string)($item['review_notes'] ?? ''));
}

$altEvidence = !empty($item['alternative_evidence']) ? parseAlternativeEvidence($item['alternative_evidence']) : null;
$custodyLabel = strtoupper(str_replace('_', ' ', (string)($item['custody_status'] ?: 'none')));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Item Intake &amp; Receiving Form - <?= htmlspecialchars($receiptNo, ENT_QUOTES, 'UTF-8') ?> - FindItBack</title>
    <?= renderPrintStyles('portrait') ?>
</head>
<body>

    <?= renderPrintActionsBar(BASE_URL . 'admin/reports.php', 'Printable Reports', 'Print Intake Form') ?>

    <div class="sheet">
        <?= renderPrintLetterhead('SSG PROPERTY INTAKE & RECEIVING FORM', $custodyOfficeName) ?>

        <div class="doc-heading">
            <h2>Found Property Intake &amp; Receiving Form</h2>
            <p>Official SSG custody receiving record documenting physical item turnover</p>
        </div>

        <div class="meta-bar">
            <div><strong>Intake Ref:</strong> <?= htmlspecialchars($receiptNo, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Custody Status:</strong> <span class="badge badge-navy"><?= htmlspecialchars($custodyLabel, ENT_QUOTES, 'UTF-8') ?></span></div>
            <div><strong>Printed:</strong> <?= htmlspecialchars($printDate, ENT_QUOTES, 'UTF-8') ?></div>
        </div>

        <div class="section-title">1. Surrendered Item Information</div>
        <table class="slip-table">
            <tr>
                <th>Item Reference No.</th>
                <td><strong>#<?= (int)$item['id'] ?> — <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                <th>Item Category</th>
                <td><?= htmlspecialchars(ucfirst((string)($item['category'] ?? 'General')), ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Location Found</th>
                <td><?= htmlspecialchars($item['location'], ENT_QUOTES, 'UTF-8') ?></td>
                <th>Date Found</th>
                <td><?= htmlspecialchars(date('F d, Y', strtotime($item['item_date'])), ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Storage Shelf / Bin</th>
                <td><?= htmlspecialchars($item['storage_location'] ?: 'Not Recorded', ENT_QUOTES, 'UTF-8') ?></td>
                <th>Listing Status</th>
                <td><?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$item['status'])), ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Item Description</th>
                <td colspan="3"><?= nl2br(htmlspecialchars($item['description'], ENT_QUOTES, 'UTF-8')) ?></td>
            </tr>
            <?php if (!empty($item['identifying_features'])): ?>
                <tr>
                    <th>Identifying Details</th>
                    <td colspan="3"><?= nl2br(htmlspecialchars($item['identifying_features'], ENT_QUOTES, 'UTF-8')) ?></td>
                </tr>
            <?php endif; ?>
            <?php if ($altEvidence && ($altEvidence['brand_model'] !== '' || $altEvidence['color_size'] !== '' || $altEvidence['unique_marks'] !== '')): ?>
                <tr>
                    <th>Supplemental Specs</th>
                    <td colspan="3">
                        <?php
                        $specParts = array_filter([
                            $altEvidence['brand_model'] !== '' ? 'Brand/Model: ' . $altEvidence['brand_model'] : '',
                            $altEvidence['color_size'] !== '' ? 'Color/Size: ' . $altEvidence['color_size'] : '',
                            $altEvidence['unique_marks'] !== '' ? 'Marks: ' . $altEvidence['unique_marks'] : '',
                        ]);
                        echo htmlspecialchars(implode(' · ', $specParts), ENT_QUOTES, 'UTF-8');
                        ?>
                    </td>
                </tr>
            <?php endif; ?>
            <tr>
                <th>Condition &amp; Remarks</th>
                <td colspan="3"><?= $conditionRemarks !== '' ? nl2br(htmlspecialchars($conditionRemarks, ENT_QUOTES, 'UTF-8')) : 'Not Recorded' ?></td>
            </tr>
        </table>

        <div class="section-title">2. Surrender &amp; Receiving Custody Record</div>
        <table class="slip-table">
            <tr>
                <th>Surrendered By</th>
                <td><strong><?= htmlspecialchars($finderDisplay, ENT_QUOTES, 'UTF-8') ?></strong></td>
                <th>Surrenderer ID Ref</th>
                <td><?= htmlspecialchars($finderIdDisplay, ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Surrenderer Contact</th>
                <td><?= htmlspecialchars($finderContactDisplay, ENT_QUOTES, 'UTF-8') ?></td>
                <th>Date Reported Online</th>
                <td><?= htmlspecialchars(date('F d, Y · h:i A', strtotime($item['created_at'])), ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Receiving SSG Personnel</th>
                <td><strong><?= htmlspecialchars($custodianName, ENT_QUOTES, 'UTF-8') ?></strong></td>
                <th>Date &amp; Time Received</th>
                <td><strong><?= htmlspecialchars($receivedDisplay, ENT_QUOTES, 'UTF-8') ?></strong></td>
            </tr>
        </table>

        <div class="statement">
            <strong>SSG CUSTODY RECEIVING ACKNOWLEDGMENT:</strong><br>
            The <?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?> at Cebu Technological University – Daanbantayan Campus documents the physical condition and custody intake of the item listed above for safekeeping and rightful-owner verification under Art. 719 of the Civil Code of the Philippines.
        </div>

        <div class="signatures">
            <div class="sig-box">
                <div class="sig-line">
                    <?= htmlspecialchars($finderDisplay !== 'Not Recorded' ? $finderDisplay : '____________________________', ENT_QUOTES, 'UTF-8') ?>
                </div>
                <div class="sig-role">
                    Surrendering Party / Finder<br>
                    ID Ref: <?= htmlspecialchars($finderIdDisplay, ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>

            <div class="sig-box">
                <div class="sig-line">
                    <?= htmlspecialchars($custodianRecorded ? $custodianName : '____________________________', ENT_QUOTES, 'UTF-8') ?>
                </div>
                <div class="sig-role">
                    Receiving SSG Personnel Signature<br>
                    <?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>
        </div>

        <?= renderPrintFooter($receiptNo, 'Official SSG Custody Intake Form') ?>
    </div>

</body>
</html>
