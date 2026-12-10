<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/icons.php';

requireCustodian();

$custodyOfficeName = getSystemSetting($pdo, 'custody_office_name', 'CTU Daanbantayan SSG Office');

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
           users.email AS reporter_email, users.student_id AS reporter_student_id,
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

$receiptNo = 'CTU-DB-INTAKE-' . date('Y', strtotime($item['received_at'] ?: $item['created_at'])) . '-' . str_pad($item['id'], 5, '0', STR_PAD_LEFT);
logAudit($pdo, currentUserId(), 'view_intake_slip', 'item', (int)$itemId, "Generated/viewed intake slip {$receiptNo}");
$printDate = date('F d, Y · h:i A');
$custodianName = $item['receiver_name'] ?: currentUserName();
$finderDisplay = trim((string)($item['finder_name'] ?? '')) !== '' ? $item['finder_name'] : $item['reporter_name'];
$finderIdDisplay = trim((string)($item['finder_id_number'] ?? '')) !== '' ? $item['finder_id_number'] : ($item['reporter_student_id'] ?: 'Not Recorded');
$finderContactDisplay = trim((string)($item['finder_contact'] ?? '')) !== '' ? $item['finder_contact'] : ($item['reporter_email'] ?: 'On File');
$receivedStamp = $item['received_at'] ?: $item['created_at'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Property Intake & Turnover Slip - <?= htmlspecialchars($receiptNo) ?> - CTU Daanbantayan</title>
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
            background: #f0fdf4;
            border: 1px dashed #86efac;
            padding: 14px;
            border-radius: 8px;
            font-size: 11px;
            line-height: 1.6;
            color: #166534;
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
        <button class="btn btn-print" onclick="window.print()"><?= renderIcon('printer', '', 14) ?> Print Intake Slip</button>
        <button class="btn btn-close" onclick="window.close()"><?= renderIcon('clear', '', 12) ?> Close Window</button>
    </div>

    <div class="sheet">
        <div class="header">
            <img src="<?= BASE_URL ?>assets/images/ctu-logo.jpg" alt="CTU Seal" class="header-seal">
            <div class="header-text">
                <h3>Republic of the Philippines</h3>
                <h1>CEBU TECHNOLOGICAL UNIVERSITY</h1>
                <h2>DAANBANTAYAN CAMPUS &middot; SSG PROPERTY INTAKE &amp; TURNOVER SLIP</h2>
                <p>Agujo, Daanbantayan, Cebu &middot; <?= htmlspecialchars($custodyOfficeName) ?> &middot; FindItBack Registry</p>
            </div>
            <img src="<?= BASE_URL ?>assets/images/ssg-logo.jpg" alt="Supreme Student Government (SSG) Seal" class="header-seal-ssg">
        </div>

        <div style="text-align: center; margin-bottom: 20px;">
            <h2 style="margin: 0; font-size: 17px; color: #1e3a8a; letter-spacing: 0.5px;">FOUND PROPERTY INTAKE &amp; TURNOVER ACKNOWLEDGMENT</h2>
            <p style="margin: 4px 0 0; font-size: 11px; color: #64748b;">Official SSG custody intake certificate acknowledging property surrender</p>
        </div>

        <div class="meta-bar">
            <div>
                <strong>Intake Ref:</strong> <?= htmlspecialchars($receiptNo) ?>
            </div>
            <div>
                <strong>Custody State:</strong> <?= strtoupper(htmlspecialchars(str_replace('_', ' ', $item['custody_status'] ?: 'in_custody'))) ?>
            </div>
            <div>
                <strong>Printed:</strong> <?= htmlspecialchars($printDate) ?>
            </div>
        </div>

        <div class="section-title">1. Surrendered Property Information</div>
        <table class="slip-table">
            <tr>
                <th>Item Reference</th>
                <td><strong>#<?= (int)$item['id'] ?> — <?= htmlspecialchars($item['title']) ?></strong></td>
                <th>Category</th>
                <td><?= htmlspecialchars(ucfirst($item['category'] ?? 'General')) ?></td>
            </tr>
            <tr>
                <th>Campus Location Found</th>
                <td><?= htmlspecialchars($item['location']) ?></td>
                <th>Date Found</th>
                <td><?= htmlspecialchars(date('F d, Y', strtotime($item['item_date']))) ?></td>
            </tr>
            <?php if (!empty($item['storage_location']) || !empty($item['custody_status'])): ?>
            <tr>
                <th>SSG Storage Shelf / Bin</th>
                <td><?= htmlspecialchars($item['storage_location'] ?: 'SSG Office Main Custody') ?></td>
                <th>Board Visibility</th>
                <td><?= strtoupper(htmlspecialchars($item['status'])) ?></td>
            </tr>
            <?php endif; ?>
            <tr>
                <th>Physical Description</th>
                <td colspan="3"><?= nl2br(htmlspecialchars($item['description'])) ?></td>
            </tr>
            <?php if (!empty($item['internal_notes'])): ?>
            <tr>
                <th>SSG Internal Custody Note</th>
                <td colspan="3"><?= nl2br(htmlspecialchars($item['internal_notes'])) ?></td>
            </tr>
            <?php endif; ?>
        </table>

        <div class="section-title">2. Surrendering Finder &amp; Intake Officer</div>
        <table class="slip-table">
            <tr>
                <th>Surrendered By</th>
                <td><strong><?= htmlspecialchars($finderDisplay) ?></strong></td>
                <th>Finder ID Reference</th>
                <td><strong><?= htmlspecialchars($finderIdDisplay) ?></strong></td>
            </tr>
            <tr>
                <th>Finder Contact / Email</th>
                <td><?= htmlspecialchars($finderContactDisplay) ?></td>
                <th>Received Date &amp; Time</th>
                <td><?= htmlspecialchars(date('F d, Y · h:i A', strtotime($receivedStamp))) ?></td>
            </tr>
        </table>

        <div class="statement">
            <strong>SSG OFFICE CUSTODY ACKNOWLEDGMENT:</strong><br>
            The Cebu Technological University – Daanbantayan Campus <?= htmlspecialchars($custodyOfficeName) ?> formally acknowledges receipt of the found property described above. This item is securely logged under campus custody and will undergo formal ownership verification prior to release in accordance with CTU campus policies and Art. 719 of the Civil Code of the Philippines.
        </div>

        <div class="signatures">
            <div class="sig-box">
                <div class="sig-line">
                    <?= htmlspecialchars($finderDisplay) ?>
                </div>
                <div class="sig-role">
                    Finder / Surrendering Party<br>
                    ID: <?= htmlspecialchars($finderIdDisplay) ?>
                </div>
            </div>

            <div class="sig-box">
                <div class="sig-line">
                    <?= htmlspecialchars($custodianName) ?>
                </div>
                <div class="sig-role">
                    SSG Property Custodian / Intake Officer<br>
                    <?= htmlspecialchars($custodyOfficeName) ?>
                </div>
            </div>
        </div>

        <div style="margin-top: 36px; padding-top: 14px; border-top: 1px solid #e2e8f0; display:flex; justify-content:space-between; font-size:10px; color:#94a3b8;">
            <span>Generated electronically via FindItBack System</span>
            <span>Intake Document Ref: <?= htmlspecialchars($receiptNo) ?></span>
        </div>
    </div>

</body>
</html>
