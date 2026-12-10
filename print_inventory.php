<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/icons.php';

requireCustodian();

$custodyOfficeName = getSystemSetting($pdo, 'custody_office_name', 'Supreme Student Government (SSG) Office');

$filterStatus = trim($_GET['status'] ?? '');
$filterType = trim($_GET['type'] ?? '');
$filterCustody = trim($_GET['custody_status'] ?? '');
$search = trim($_GET['search'] ?? '');

$sql = "SELECT items.id, items.title, items.type, items.category, items.location,
               items.item_date, items.status, items.custody_status, items.storage_location,
               items.finder_name, items.received_at, items.published_at,
               items.released_at, items.released_to, items.created_at,
               users.name AS reporter_name, rec.name AS receiver_name
        FROM items
        JOIN users ON items.user_id = users.id
        LEFT JOIN users rec ON items.received_by = rec.id
        WHERE 1=1";
$params = [];

if ($filterStatus !== '') {
    $sql .= " AND items.status = ?";
    $params[] = $filterStatus;
}

if ($filterType !== '') {
    $sql .= " AND LOWER(items.type) = ?";
    $params[] = strtolower($filterType);
}

if ($filterCustody !== '') {
    $sql .= " AND items.custody_status = ?";
    $params[] = $filterCustody;
}

if ($search !== '') {
    $sql .= " AND (items.title LIKE ? ESCAPE '!' OR items.location LIKE ? ESCAPE '!' OR users.name LIKE ? ESCAPE '!' OR users.student_id LIKE ? ESCAPE '!' OR COALESCE(items.storage_location, '') LIKE ? ESCAPE '!' OR COALESCE(items.finder_name, '') LIKE ? ESCAPE '!' OR CAST(items.id AS CHAR) = ?)";
    $term = '%' . escapeLike($search) . '%';
    array_push($params, $term, $term, $term, $term, $term, $term, $search);
}

$sql .= " ORDER BY COALESCE(items.received_at, items.created_at) DESC, items.id DESC LIMIT 500";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

$activeFilters = [];
if ($filterType !== '') $activeFilters[] = 'Type: ' . ucfirst($filterType);
if ($filterStatus !== '') $activeFilters[] = 'Board Status: ' . ucfirst($filterStatus);
if ($filterCustody !== '') $activeFilters[] = 'Custody: ' . strtoupper(str_replace('_', ' ', $filterCustody));
if ($search !== '') $activeFilters[] = 'Search: "' . $search . '"';
$filterSummary = !empty($activeFilters) ? implode(' · ', $activeFilters) : 'All Registry Records';

$printDate = date('F d, Y · h:i A');
$preparedBy = currentUserName();
$preparedRole = isSsg() ? ($_SESSION['ssg_designation'] ?: 'SSG Property Custodian') : 'System Administrator';
$reportRef = 'CTU-DB-INV-' . date('Ymd-His');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SSG Inventory Report - <?= htmlspecialchars($reportRef) ?> - FindItBack</title>
    <style>
        * {
            box-sizing: border-box;
            font-family: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
        }
        body {
            background: #f6f7f9;
            color: #0f172a;
            margin: 0;
            padding: 24px;
        }
        .actions-bar {
            max-width: 980px;
            margin: 0 auto 14px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
        }
        .actions-group {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
        .btn {
            padding: 8px 16px;
            border-radius: 7px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border: 1px solid #cbd5e1;
        }
        .btn-print {
            background: #142b4d;
            border-color: #142b4d;
            color: #fff;
        }
        .btn-print:hover {
            background: #0e1e36;
        }
        .btn-close {
            background: #fff;
            color: #334155;
        }
        .sheet {
            background: #fff;
            max-width: 980px;
            margin: 0 auto;
            padding: 36px;
            border-radius: 10px;
            box-shadow: 0 2px 12px rgba(15, 23, 42, 0.06);
            border: 1px solid #e2e8f0;
        }
        .header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            text-align: center;
            border-bottom: 2px solid #0e1e36;
            padding-bottom: 16px;
            margin-bottom: 20px;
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
            font-size: 10.5px;
            font-weight: 700;
            color: #64748b;
            letter-spacing: 1.3px;
            text-transform: uppercase;
        }
        .header-text h1 {
            margin: 3px 0 2px;
            font-size: 18px;
            font-weight: 800;
            color: #0e1e36;
        }
        .header-text h2 {
            margin: 0 0 3px;
            font-size: 12.5px;
            font-weight: 700;
            color: #142b4d;
        }
        .header-text p {
            margin: 0;
            font-size: 11px;
            color: #64748b;
        }
        .meta-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px 16px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 10px 14px;
            margin-bottom: 16px;
            font-size: 11.5px;
        }
        .meta-bar strong {
            color: #142b4d;
        }
        table.inv-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11.5px;
        }
        table.inv-table th,
        table.inv-table td {
            border: 1px solid #cbd5e1;
            padding: 8px 10px;
            text-align: left;
            vertical-align: top;
        }
        table.inv-table th {
            background: #f1f5f9;
            color: #0f172a;
            font-weight: 700;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        table.inv-table tr:nth-child(even) td {
            background: #fafbfc;
        }
        .badge {
            display: inline-block;
            font-size: 10px;
            font-weight: 700;
            padding: 2px 6px;
            border-radius: 4px;
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            color: #334155;
        }
        .sig-footer {
            margin-top: 28px;
            display: flex;
            justify-content: flex-end;
        }
        .sig-box {
            width: 260px;
            text-align: center;
        }
        .sig-line {
            border-top: 1px solid #1e293b;
            margin-top: 38px;
            padding-top: 5px;
            font-size: 11.5px;
            font-weight: 700;
        }
        .sig-role {
            font-size: 10.5px;
            color: #64748b;
        }
        .doc-footer {
            margin-top: 24px;
            padding-top: 12px;
            border-top: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            font-size: 10px;
            color: #94a3b8;
        }
        @media screen and (max-width: 720px) {
            body { padding: 10px; }
            .sheet { padding: 18px; }
            .header { flex-wrap: wrap; justify-content: center; gap: 10px; }
            .header-seal, .header-seal-ssg { height: 46px; }
            .header-text { flex-basis: 100%; order: 3; }
            .table-wrap { overflow-x: auto; }
        }
        @page {
            size: A4 landscape;
            margin: 12mm;
        }
        @media print {
            body {
                background: #fff;
                padding: 0;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .actions-bar {
                display: none !important;
            }
            .sheet {
                box-shadow: none;
                border: none;
                padding: 0;
                max-width: 100%;
            }
        }
    </style>
</head>
<body>

    <div class="actions-bar">
        <a href="items.php" class="btn btn-close"><?= renderIcon('arrow-left', '', 13) ?> Back to Inventory</a>
        <div class="actions-group">
            <button type="button" class="btn btn-print" onclick="window.print()"><?= renderIcon('printer', '', 14) ?> Print Inventory Report</button>
            <button type="button" class="btn btn-close" onclick="window.close()"><?= renderIcon('clear', '', 12) ?> Close Window</button>
        </div>
    </div>

    <div class="sheet">
        <div class="header">
            <img src="<?= BASE_URL ?>assets/images/ctu-logo.jpg" alt="CTU Seal" class="header-seal">
            <div class="header-text">
                <h3>Republic of the Philippines</h3>
                <h1>CEBU TECHNOLOGICAL UNIVERSITY</h1>
                <h2>DAANBANTAYAN CAMPUS &middot; SSG PROPERTY INVENTORY REPORT</h2>
                <p>Agujo, Daanbantayan, Cebu &middot; <?= htmlspecialchars($custodyOfficeName) ?> &middot; FindItBack Registry</p>
            </div>
            <img src="<?= BASE_URL ?>assets/images/ssg-logo.jpg" alt="Supreme Student Government (SSG) Seal" class="header-seal-ssg">
        </div>

        <div class="meta-bar">
            <div><strong>Report Ref:</strong> <?= htmlspecialchars($reportRef) ?></div>
            <div><strong>Scope:</strong> <?= htmlspecialchars($filterSummary) ?></div>
            <div><strong>Generated:</strong> <?= htmlspecialchars($printDate) ?></div>
        </div>

        <div class="table-wrap">
            <table class="inv-table">
                <thead>
                    <tr>
                        <th style="width:7%;">Ref #</th>
                        <th style="width:23%;">Item &amp; Category</th>
                        <th style="width:12%;">Type &amp; Board</th>
                        <th style="width:13%;">SSG Custody</th>
                        <th style="width:16%;">Storage Location</th>
                        <th style="width:15%;">Finder / Intake</th>
                        <th style="width:14%;">Release / Dates</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($items)): ?>
                        <tr>
                            <td colspan="7" style="text-align:center; padding:18px; color:#64748b;">
                                No inventory records match the selected filters.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($items as $r): ?>
                            <tr>
                                <td><strong>#<?= (int)$r['id'] ?></strong></td>
                                <td>
                                    <strong><?= htmlspecialchars($r['title']) ?></strong><br>
                                    <span style="color:#64748b;"><?= htmlspecialchars($r['category']) ?></span>
                                </td>
                                <td>
                                    <span class="badge"><?= strtoupper(htmlspecialchars($r['type'])) ?></span><br>
                                    <span style="color:#475569;"><?= ucfirst(htmlspecialchars($r['status'])) ?></span>
                                </td>
                                <td>
                                    <?php
                                    $cStat = $r['custody_status'] ?? 'none';
                                    echo $cStat && $cStat !== 'none' ? strtoupper(htmlspecialchars(str_replace('_', ' ', $cStat))) : 'N/A';
                                    ?>
                                </td>
                                <td><?= htmlspecialchars($r['storage_location'] ?: '—') ?></td>
                                <td>
                                    <?= htmlspecialchars($r['finder_name'] ?: ($r['reporter_name'] ?? '—')) ?><br>
                                    <?php if (!empty($r['received_at'])): ?>
                                        <span style="color:#64748b;">Rcvd: <?= date('M d, Y', strtotime($r['received_at'])) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($r['released_to'])): ?>
                                        <strong><?= htmlspecialchars($r['released_to']) ?></strong><br>
                                        <span style="color:#64748b;"><?= date('M d, Y', strtotime($r['released_at'] ?: $r['created_at'])) ?></span>
                                    <?php else: ?>
                                        <span style="color:#64748b;">Logged: <?= date('M d, Y', strtotime($r['created_at'])) ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="sig-footer">
            <div class="sig-box">
                <div class="sig-line"><?= htmlspecialchars($preparedBy) ?></div>
                <div class="sig-role">
                    Prepared By &middot; <?= htmlspecialchars($preparedRole) ?><br>
                    <?= htmlspecialchars($custodyOfficeName) ?>
                </div>
            </div>
        </div>

        <div class="doc-footer">
            <span>Generated electronically via FindItBack System</span>
            <span>Report Ref: <?= htmlspecialchars($reportRef) ?></span>
            <span>Official SSG Custody Registry Record</span>
        </div>
    </div>

</body>
</html>
