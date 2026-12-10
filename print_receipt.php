<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/icons.php';

requireCustodian();

$custodyOfficeName = getSystemSetting($pdo, 'custody_office_name', 'CTU Daanbantayan SSG Office');

$claimId = filter_input(INPUT_GET, 'claim_id', FILTER_VALIDATE_INT);
if (!$claimId) {
    http_response_code(400);
    die('Invalid claim reference.');
}

$stmt = $pdo->prepare("
    SELECT claims.*,
           items.id AS item_id, items.title AS item_title, items.category AS item_category,
           items.location AS item_location, items.item_date, items.type AS item_type,
           items.description AS item_description, items.identifying_features AS item_identifying_features,
           items.status AS item_status, items.storage_location AS item_storage_location,
           users.id AS claimant_id, users.name AS claimant_name, users.email AS claimant_email,
           users.student_id AS claimant_student_id, users.user_type AS claimant_user_type,
           users.contact_number AS claimant_contact, users.college_department AS claimant_college,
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
if (!in_array($claimState, ['approved', 'completed'], true)) {
    http_response_code(403);
    die('Official collection slips and handover receipts can only be generated for approved or completed claims.');
}

$isReleased = ($claimState === 'completed');
$receiptNo = 'CTU-DB-LF-' . date('Y', strtotime($data['created_at'])) . '-' . str_pad($data['id'], 5, '0', STR_PAD_LEFT);
logAudit($pdo, currentUserId(), 'view_release_receipt', 'claim', (int)$claimId, "Generated/viewed {$claimState} slip {$receiptNo}");
$printDate = date('F d, Y · h:i A');
$releaseDateFormatted = !empty($data['released_at']) ? date('F d, Y · h:i A', strtotime($data['released_at'])) : 'Pending Physical Handover';
$releasingAdminName = $data['releaser_name'] ?: currentUserName();
$claimantClassification = ucfirst($data['claimant_user_type'] ?? 'student');
$recipientName = trim((string)($data['released_to'] ?? '')) !== '' ? $data['released_to'] : $data['claimant_name'];
$recipientIdNo = trim((string)($data['released_to_id_number'] ?? '')) !== '' ? $data['released_to_id_number'] : ($data['claimant_student_id'] ?: 'Validated');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Release Slip - <?= htmlspecialchars($receiptNo) ?> - CTU Daanbantayan</title>
    <style>
        * {
            box-sizing: border-box;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
        }
        body {
            background: #f5f4f8;
            color: #19162b;
            margin: 0;
            padding: 24px;
        }
        .sheet {
            background: #fff;
            max-width: 820px;
            margin: 0 auto;
            padding: 44px;
            border-radius: 10px;
            box-shadow: 0 4px 20px rgba(25,22,43,0.08);
            border: 1px solid #e2dfe9;
        }
        .header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            text-align: center;
            border-bottom: 2px solid #1d1832;
            padding-bottom: 18px;
            margin-bottom: 24px;
        }
        .header-seal,
        .header-seal-ssg {
            height: 58px;
            width: auto;
            object-fit: contain;
            flex-shrink: 0;
        }
        .header-text {
            flex: 1;
            min-width: 0;
        }
        .header-text h3 {
            margin: 0;
            font-size: 11px;
            font-weight: 700;
            color: #5b5570;
            letter-spacing: 1.4px;
            text-transform: uppercase;
        }
        .header-text h1 {
            margin: 3px 0 2px;
            font-size: 20px;
            font-weight: 800;
            color: #1d1832;
        }
        .header-text h2 {
            margin: 0 0 4px;
            font-size: 13px;
            font-weight: 700;
            color: #4f2d9f;
        }
        .header-text p {
            margin: 0;
            font-size: 11px;
            color: #5b5570;
        }
        .meta-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 12px 18px;
            margin-bottom: 24px;
            font-size: 12px;
        }
        .meta-bar strong {
            color: #1e3a8a;
        }
        .section-title {
            font-size: 12px;
            font-weight: 800;
            color: #1e3a8a;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            border-left: 3px solid #1e3a8a;
            padding-left: 8px;
            margin: 20px 0 10px;
        }
        table.slip-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
            font-size: 12px;
        }
        table.slip-table th, table.slip-table td {
            padding: 10px 12px;
            border: 1px solid #e2e8f0;
            text-align: left;
        }
        table.slip-table th {
            background: #f8fafc;
            width: 25%;
            color: #475569;
            font-weight: 600;
        }
        table.slip-table td {
            color: #0f172a;
        }
        .statement {
            background: #fbfcfe;
            border: 1px dashed #cbd5e1;
            padding: 14px;
            border-radius: 8px;
            font-size: 11px;
            line-height: 1.6;
            color: #334155;
            margin: 24px 0;
        }
        .signatures {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 40px;
            margin-top: 36px;
        }
        .sig-box {
            text-align: center;
        }
        .sig-line {
            border-top: 1px solid #1e293b;
            margin-top: 50px;
            padding-top: 6px;
            font-size: 12px;
            font-weight: 700;
            color: #0f172a;
        }
        .sig-role {
            font-size: 11px;
            color: #64748b;
        }
        .actions-bar {
            max-width: 820px;
            margin: 0 auto 16px;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }
        .btn {
            padding: 9px 18px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .btn-print {
            background: #1e3a8a;
            color: #fff;
            border: none;
        }
        .btn-print:hover {
            background: #172554;
        }
        .btn-close {
            background: #e2e8f0;
            color: #334155;
            border: none;
        }
        @media screen and (max-width: 640px) {
            body { padding: 10px; }
            .sheet { padding: 16px; }
            .header { flex-wrap: wrap; justify-content: center; text-align: center; gap: 12px; }
            .header-seal, .header-seal-ssg { height: 48px; }
            .header-text { flex-basis: 100%; order: 3; }
            .meta-bar { flex-direction: column; align-items: flex-start; gap: 6px; padding: 10px 12px; }
            table.slip-table, table.slip-table tbody, table.slip-table tr, table.slip-table th, table.slip-table td {
                display: block;
                width: 100%;
            }
            table.slip-table tr {
                border: 1px solid #e2dfe9;
                border-bottom: none;
                margin-bottom: 10px;
            }
            table.slip-table th, table.slip-table td {
                border: none;
                border-bottom: 1px solid #e2dfe9;
                padding: 8px 10px;
            }
            .signatures { grid-template-columns: 1fr; gap: 18px; margin-top: 24px; }
            .actions-bar { flex-wrap: wrap; }
        }
        @page {
            size: A4 portrait;
            margin: 12mm;
        }
        @media print {
            body {
                background: #fff;
                padding: 0;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .sheet {
                box-shadow: none;
                border: none;
                padding: 16px;
                max-width: 100%;
                page-break-inside: avoid;
            }
            .actions-bar {
                display: none !important;
            }
        }
    </style>
</head>
<body>

    <div class="actions-bar">
        <button class="btn btn-print" onclick="window.print()"><?= renderIcon('printer', '', 14) ?> Print Release Slip</button>
        <button class="btn btn-close" onclick="window.close()"><?= renderIcon('clear', '', 12) ?> Close Window</button>
    </div>

    <div class="sheet">
        <div class="header">
            <img src="<?= BASE_URL ?>assets/images/ctu-logo.jpg" alt="CTU Seal" class="header-seal">
            <div class="header-text">
                <h3>Republic of the Philippines</h3>
                <h1>CEBU TECHNOLOGICAL UNIVERSITY</h1>
                <h2>DAANBANTAYAN CAMPUS &middot; SSG PROPERTY RELEASE SLIP</h2>
                <p>Agujo, Daanbantayan, Cebu &middot; <?= htmlspecialchars($custodyOfficeName) ?> &middot; FindItBack Registry</p>
            </div>
            <img src="<?= BASE_URL ?>assets/images/ssg-logo.jpg" alt="Supreme Student Government (SSG) Seal" class="header-seal-ssg">
        </div>

        <div style="text-align: center; margin-bottom: 20px;">
            <?php if ($isReleased): ?>
                <h2 style="margin: 0; font-size: 17px; color: #1e3a8a; letter-spacing: 0.5px;">OFFICIAL PROPERTY HANDOVER &amp; RELEASE RECEIPT</h2>
                <p style="margin: 4px 0 0; font-size: 11px; color: #64748b;">Official institutional confirmation of verified physical release</p>
            <?php else: ?>
                <h2 style="margin: 0; font-size: 17px; color: #9a3412; letter-spacing: 0.5px;">APPROVED COLLECTION AUTHORIZATION SLIP (PENDING HANDOVER)</h2>
                <p style="margin: 4px 0 0; font-size: 11px; color: #64748b;">Ownership claim approved — confirm physical release after in-person ID check at <?= htmlspecialchars($custodyOfficeName) ?></p>
            <?php endif; ?>
        </div>

        <div class="meta-bar">
            <div>
                <strong>Receipt Ref:</strong> <?= htmlspecialchars($receiptNo) ?>
            </div>
            <div>
                <strong>Release Status:</strong>
                <span style="color:<?= $isReleased ? '#15803d' : '#b45309' ?>; font-weight:800;">
                    <?= $isReleased ? 'PHYSICALLY RELEASED' : 'READY FOR COLLECTION' ?>
                </span>
            </div>
            <div>
                <strong><?= $isReleased ? 'Release Date' : 'Issued' ?>:</strong> <?= htmlspecialchars($isReleased ? $releaseDateFormatted : $printDate) ?>
            </div>
        </div>

        <div class="section-title">1. Recovered Property Information</div>
        <table class="slip-table">
            <tr>
                <th>Item Reference</th>
                <td><strong>#<?= (int)$data['item_id'] ?> — <?= htmlspecialchars($data['item_title']) ?></strong></td>
                <th>Category</th>
                <td><?= htmlspecialchars(ucfirst($data['item_category'] ?? 'General')) ?></td>
            </tr>
            <tr>
                <th>Campus Location</th>
                <td><?= htmlspecialchars($data['item_location']) ?></td>
                <th>Date Lost / Found</th>
                <td><?= htmlspecialchars(date('F d, Y', strtotime($data['item_date']))) ?></td>
            </tr>
            <tr>
                <th>Item Description</th>
                <td colspan="3"><?= nl2br(htmlspecialchars($data['item_description'])) ?></td>
            </tr>
            <?php if (!empty($data['item_identifying_features'])): ?>
            <tr>
                <th>Distinguishing Traits</th>
                <td colspan="3"><?= nl2br(htmlspecialchars($data['item_identifying_features'])) ?></td>
            </tr>
            <?php endif; ?>
        </table>

        <div class="section-title">2. Claimant & Ownership Verification</div>
        <table class="slip-table">
            <tr>
                <th>Claimant Complete Name</th>
                <td><strong><?= htmlspecialchars($data['claimant_name']) ?></strong></td>
                <th>Account Classification</th>
                <td><strong><?= htmlspecialchars($claimantClassification) ?> Account</strong></td>
            </tr>
            <tr>
                <th><?= $claimantClassification === 'Staff' ? 'Staff / Employee ID' : 'Student ID Number' ?></th>
                <td><strong><?= htmlspecialchars($data['claimant_student_id'] ?: 'Validated') ?></strong></td>
                <th>Contact Number</th>
                <td><?= htmlspecialchars($data['claimant_contact'] ?: 'On File') ?></td>
            </tr>
            <tr>
                <th>Department / Program</th>
                <td>
                    <?php if ($claimantClassification === 'Staff'): ?>
                        <?= htmlspecialchars($data['claimant_dept_office'] ?: 'Campus Staff') ?> (<?= htmlspecialchars($data['claimant_position'] ?? '') ?>)
                    <?php else: ?>
                        <?= htmlspecialchars($data['claimant_program'] ?: 'Enrolled Student') ?> <?= !empty($data['claimant_year_level']) ? '(' . htmlspecialchars($data['claimant_year_level']) . ')' : '' ?>
                    <?php endif; ?>
                </td>
                <th>Claim Date</th>
                <td><?= htmlspecialchars(date('F d, Y · h:i A', strtotime($data['created_at']))) ?></td>
            </tr>
            <tr>
                <th>Claim Statement</th>
                <td colspan="3"><?= nl2br(htmlspecialchars($data['message'])) ?></td>
            </tr>
            <tr>
                <th>Verified Receiver</th>
                <td><strong><?= htmlspecialchars($recipientName) ?></strong></td>
                <th>Presented ID No.</th>
                <td><strong><?= htmlspecialchars($recipientIdNo) ?></strong></td>
            </tr>
            <?php if (!empty($data['release_notes'])): ?>
            <tr>
                <th>Release Verification Notes</th>
                <td colspan="3"><strong><?= nl2br(htmlspecialchars($data['release_notes'])) ?></strong></td>
            </tr>
            <?php endif; ?>
        </table>

        <div class="statement">
            <strong>DECLARATION OF OWNERSHIP &amp; RELEASE OF CUSTODY:</strong><br>
            I hereby solemnly certify that I have claimed and physically received the personal property described above in satisfactory condition from <?= htmlspecialchars($custodyOfficeName) ?>. I affirm under oath that I am the rightful, authorized owner of this property. By affixing my signature below, I officially release Cebu Technological University – Daanbantayan Campus, <?= htmlspecialchars($custodyOfficeName) ?>, and its property custodians from any further custody liability regarding this item.
        </div>

        <div class="signatures">
            <div class="sig-box">
                <div class="sig-line">
                    <?= htmlspecialchars($recipientName) ?>
                </div>
                <div class="sig-role">
                    Verified Claimant / Receiver Signature<br>
                    <?= htmlspecialchars($claimantClassification) ?> ID: <?= htmlspecialchars($recipientIdNo) ?>
                </div>
            </div>

            <div class="sig-box">
                <div class="sig-line">
                    <?= htmlspecialchars($releasingAdminName) ?>
                </div>
                <div class="sig-role">
                    Releasing SSG Property Custodian<br>
                    <?= htmlspecialchars($custodyOfficeName) ?>
                </div>
            </div>
        </div>

        <div style="margin-top: 36px; padding-top: 14px; border-top: 1px solid #e2e8f0; display:flex; justify-content:space-between; font-size:10px; color:#94a3b8;">
            <span>Generated electronically via FindItBack System</span>
            <span>Document Ref: <?= htmlspecialchars($receiptNo) ?></span>
            <span>Recorded in System Audit Trail</span>
        </div>
    </div>

</body>
</html>
