<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';
require_once __DIR__ . '/../includes/print_helpers.php';

requireCustodian();

$custodyOfficeName = getSystemSetting($pdo, 'custody_office_name', 'Supreme Student Government (SSG) Office');

$claimId = filter_input(INPUT_GET, 'claim_id', FILTER_VALIDATE_INT);
if (!$claimId) {
    http_response_code(400);
    die('Invalid claim reference.');
}

$docMode = strtolower(trim((string)($_GET['doc'] ?? '')));

$stmt = $pdo->prepare("
    SELECT claims.*,
           items.id AS item_id, items.title AS item_title, items.category AS item_category,
           items.location AS item_location, items.item_date, items.type AS item_type,
           items.description AS item_description, items.identifying_features AS item_identifying_features,
           items.status AS item_status, items.storage_location AS item_storage_location,
           users.id AS claimant_id, users.name AS claimant_name,
           users.student_id AS claimant_student_id, users.user_type AS claimant_user_type,
           users.college_department AS claimant_college,
           users.academic_program AS claimant_program, users.year_level AS claimant_year_level,
           users.department_office AS claimant_dept_office, users.position AS claimant_position,
           releaser.name AS releaser_name
    FROM claims
    JOIN items ON claims.item_id = items.id
    JOIN users ON claims.user_id = users.id
    LEFT JOIN users AS releaser ON claims.released_by = releaser.id
    WHERE claims.id = ?
");
$stmt->execute([$claimId]);
$data = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$data) {
    http_response_code(404);
    die('Claim record not found.');
}

$claimState = strtolower((string)$data['status']);
$hasReleaseTimestamp = !empty($data['released_at']);
$isReleased = ($claimState === 'completed' && $hasReleaseTimestamp);

if ($docMode === 'release' && !$isReleased) {
    http_response_code(403);
    die('Completed Item Release / Return Receipts can only be generated after actual physical handover has been recorded in the system.');
}

if (!in_array($claimState, ['approved', 'completed'], true)) {
    http_response_code(403);
    die('Official collection slips and handover receipts can only be generated for approved or completed claims.');
}

$receiptNo = 'CTU-DB-LF-' . date('Y', strtotime($data['created_at'])) . '-' . str_pad((string)$data['id'], 5, '0', STR_PAD_LEFT);
logAudit(
    $pdo,
    currentUserId(),
    'view_release_receipt',
    'claim',
    (int)$claimId,
    "Generated/viewed " . ($isReleased ? 'completed release receipt' : 'pre-handover collection authorization slip') . " {$receiptNo}"
);

$printDate = date('F d, Y · h:i A');
$releaseDateFormatted = $isReleased
    ? date('F d, Y · h:i A', strtotime($data['released_at']))
    : 'Not Yet Released (Pending Physical Handover)';
$releasingAdminName = $isReleased ? ($data['releaser_name'] ?: 'Not Recorded') : 'Pending Handover';
$claimantClassification = ucfirst((string)($data['claimant_user_type'] ?? 'student'));
$recipientName = $isReleased
    ? (trim((string)($data['released_to'] ?? '')) !== '' ? $data['released_to'] : $data['claimant_name'])
    : $data['claimant_name'];
$recipientIdNo = $isReleased
    ? (trim((string)($data['released_to_id_number'] ?? '')) !== '' ? $data['released_to_id_number'] : ($data['claimant_student_id'] ?: 'Not Recorded'))
    : ($data['claimant_student_id'] ?: 'Verify Upon Pickup');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $isReleased ? 'Item Release / Return Receipt' : 'Collection Authorization Slip' ?> - <?= htmlspecialchars($receiptNo, ENT_QUOTES, 'UTF-8') ?> - FindItBack</title>
    <?= renderPrintStyles('portrait') ?>
</head>
<body>

    <?= renderPrintActionsBar(
        BASE_URL . 'admin/claims.php?status=' . ($isReleased ? 'completed' : 'approved') . '&claim_id=' . (int)$claimId,
        'Back to Claims Desk',
        $isReleased ? 'Print Release Receipt' : 'Print Collection Slip'
    ) ?>

    <div class="sheet">
        <?= renderPrintLetterhead(
            $isReleased ? 'SSG ITEM RELEASE / RETURN RECEIPT' : 'SSG APPROVED COLLECTION AUTHORIZATION SLIP',
            $custodyOfficeName
        ) ?>

        <div class="doc-heading">
            <?php if ($isReleased): ?>
                <h2>Official Item Release &amp; Return Receipt</h2>
                <p>Institutional record confirming verified physical property handover to rightful owner</p>
            <?php else: ?>
                <h2 style="color:#9a3412;">Approved Collection Authorization Slip (Pending Handover)</h2>
                <p>Claim approved for verification — physical release not yet recorded; confirm handover at SSG Desk to issue final receipt</p>
            <?php endif; ?>
        </div>

        <div class="meta-bar">
            <div><strong><?= $isReleased ? 'Release Receipt No.:' : 'Authorization Ref:' ?></strong> <?= htmlspecialchars($receiptNo, ENT_QUOTES, 'UTF-8') ?></div>
            <div>
                <strong>Status:</strong>
                <span class="badge <?= $isReleased ? 'badge-green' : 'badge-gold' ?>">
                    <?= $isReleased ? 'PHYSICALLY RELEASED' : 'READY FOR COLLECTION' ?>
                </span>
            </div>
            <div>
                <strong><?= $isReleased ? 'Release Date &amp; Time:' : 'Issued:' ?></strong>
                <?= htmlspecialchars($isReleased ? $releaseDateFormatted : $printDate, ENT_QUOTES, 'UTF-8') ?>
            </div>
        </div>

        <div class="section-title">1. Property &amp; Claim Reference</div>
        <table class="slip-table">
            <tr>
                <th>Item Reference No.</th>
                <td><strong>Item #<?= (int)$data['item_id'] ?> — <?= htmlspecialchars($data['item_title'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                <th>Claim Reference No.</th>
                <td><strong>Claim #<?= (int)$data['id'] ?></strong></td>
            </tr>
            <tr>
                <th>Category</th>
                <td><?= htmlspecialchars(ucfirst((string)($data['item_category'] ?? 'General')), ENT_QUOTES, 'UTF-8') ?></td>
                <th>Location Found</th>
                <td><?= htmlspecialchars($data['item_location'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Item Description</th>
                <td colspan="3"><?= nl2br(htmlspecialchars($data['item_description'], ENT_QUOTES, 'UTF-8')) ?></td>
            </tr>
        </table>

        <div class="section-title">2. <?= $isReleased ? 'Recipient &amp; Physical Handover Details' : 'Authorized Claimant Details' ?></div>
        <table class="slip-table">
            <tr>
                <th><?= $isReleased ? 'Recipient Name' : 'Approved Claimant' ?></th>
                <td><strong><?= htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8') ?></strong></td>
                <th>Classification &amp; ID</th>
                <td>
                    <?= htmlspecialchars($claimantClassification, ENT_QUOTES, 'UTF-8') ?>
                    &middot; ID: <strong><?= htmlspecialchars($recipientIdNo, ENT_QUOTES, 'UTF-8') ?></strong>
                </td>
            </tr>
            <tr>
                <th>Department / Program</th>
                <td>
                    <?php if ($claimantClassification === 'Staff'): ?>
                        <?= htmlspecialchars(trim(($data['claimant_dept_office'] ?: 'Campus Staff') . (!empty($data['claimant_position']) ? ' (' . $data['claimant_position'] . ')' : '')), ENT_QUOTES, 'UTF-8') ?>
                    <?php else: ?>
                        <?= htmlspecialchars(trim(($data['claimant_program'] ?: 'Enrolled Student') . (!empty($data['claimant_year_level']) ? ' (' . $data['claimant_year_level'] . ')' : '')), ENT_QUOTES, 'UTF-8') ?>
                    <?php endif; ?>
                </td>
                <th>Claim Submitted Date</th>
                <td><?= htmlspecialchars(date('F d, Y · h:i A', strtotime($data['created_at'])), ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <?php if ($isReleased): ?>
                <tr>
                    <th>Physical Release Date</th>
                    <td><strong><?= htmlspecialchars($releaseDateFormatted, ENT_QUOTES, 'UTF-8') ?></strong></td>
                    <th>Releasing SSG Personnel</th>
                    <td><strong><?= htmlspecialchars($releasingAdminName, ENT_QUOTES, 'UTF-8') ?></strong></td>
                </tr>
                <tr>
                    <th>Handover Remarks</th>
                    <td colspan="3"><?= !empty($data['release_notes']) ? nl2br(htmlspecialchars($data['release_notes'], ENT_QUOTES, 'UTF-8')) : 'Verified physical handover completed at SSG Office.' ?></td>
                </tr>
            <?php else: ?>
                <tr>
                    <th>Handover Status</th>
                    <td colspan="3"><strong>Pending physical handover at <?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?>.</strong> An official release receipt cannot be finalized until handover is recorded.</td>
                </tr>
            <?php endif; ?>
        </table>

        <?php if ($isReleased): ?>
            <div class="statement">
                <strong>RECIPIENT ACKNOWLEDGMENT &amp; RELEASE OF CUSTODY:</strong><br>
                I hereby certify that I have physically received the property described above in satisfactory condition from the <?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?>. I affirm that I am the authorized rightful owner or representative, and release Cebu Technological University – Daanbantayan Campus and the SSG Custody Desk from further custody responsibility regarding this item.
            </div>

            <div class="signatures">
                <div class="sig-box">
                    <div class="sig-line">
                        <?= htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <div class="sig-role">
                        Signature of Recipient<br>
                        Presented ID: <?= htmlspecialchars($recipientIdNo, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                </div>

                <div class="sig-box">
                    <div class="sig-line">
                        <?= htmlspecialchars($releasingAdminName, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <div class="sig-role">
                        Signature of Releasing SSG Personnel<br>
                        <?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="statement statement-notice">
                <strong>NOTICE — PENDING PHYSICAL RELEASE:</strong><br>
                Claim #<?= (int)$data['id'] ?> is currently <strong>Approved for Collection</strong>, NOT physically released. Present valid institutional identification at the <?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?> and have the duty custodian record the physical release to issue the Official Item Release / Return Receipt.
            </div>
        <?php endif; ?>

        <?= renderPrintFooter($receiptNo, $isReleased ? 'Completed Physical Handover Receipt · Recorded in Audit Trail' : 'Pre-Handover Collection Slip · Pending Physical Release') ?>
    </div>

</body>
</html>
