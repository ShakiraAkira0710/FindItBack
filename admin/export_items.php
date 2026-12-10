<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

requireCustodian();

$filterStatus = trim($_GET['status'] ?? '');
$filterType = trim($_GET['type'] ?? '');
$filterCustody = trim($_GET['custody_status'] ?? '');
$search = trim($_GET['search'] ?? '');

$sql = "SELECT items.id, items.title, items.type, items.category, items.location,
               items.item_date, items.status, items.custody_status, items.storage_location,
               items.finder_name, items.received_at, items.published_at,
               items.released_at, items.released_to, items.created_at, items.updated_at,
               users.name AS reporter_name, users.student_id AS reporter_student_id,
               users.email AS reporter_email
        FROM items
        JOIN users ON items.user_id = users.id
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

$sql .= " ORDER BY items.created_at DESC";

try {
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
} catch (Throwable $e) {
    error_log('Items CSV export query failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to export reports right now. Please try again later.');
}

// Output clean CSV headers (reuses centralized sanitizeCsvCell from includes/auth.php)
$filename = 'CTU_Daanbantayan_Reports_' . date('Ymd_His') . '.csv';
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$out = fopen('php://output', 'w');
$exportedCount = 0;

if ($out !== false) {
    // UTF-8 BOM for Excel compatibility
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

    // Column Header Row
    fputcsv($out, [
        'Item ID',
        'Title',
        'Report Type',
        'Category',
        'Campus Location',
        'Incident Date',
        'Board Status',
        'SSG Custody Status',
        'Storage Location',
        'Finder / Surrenderer',
        'Received At',
        'Published At',
        'Released To',
        'Released At',
        'Logged By Account',
        'Account ID',
        'Email Address',
        'Date Submitted',
        'Last Updated'
    ]);

    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $exportedCount++;
        fputcsv($out, [
            sanitizeCsvCell($r['id']),
            sanitizeCsvCell($r['title']),
            sanitizeCsvCell(strtoupper($r['type'])),
            sanitizeCsvCell($r['category']),
            sanitizeCsvCell($r['location']),
            sanitizeCsvCell($r['item_date']),
            sanitizeCsvCell(strtoupper($r['status'])),
            sanitizeCsvCell(strtoupper($r['custody_status'] ?? 'none')),
            sanitizeCsvCell($r['storage_location'] ?: ''),
            sanitizeCsvCell($r['finder_name'] ?: ''),
            sanitizeCsvCell($r['received_at'] ?: ''),
            sanitizeCsvCell($r['published_at'] ?: ''),
            sanitizeCsvCell($r['released_to'] ?: ''),
            sanitizeCsvCell($r['released_at'] ?: ''),
            sanitizeCsvCell($r['reporter_name']),
            sanitizeCsvCell($r['reporter_student_id'] ?: 'N/A'),
            sanitizeCsvCell($r['reporter_email']),
            sanitizeCsvCell($r['created_at']),
            sanitizeCsvCell($r['updated_at'])
        ]);
    }

    fclose($out);
}

$stmt->closeCursor();
$pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);

// Log administrative export in audit logs after streaming completes
logAudit($pdo, currentUserId(), 'export_reports_csv', 'system', 0, 'Exported ' . $exportedCount . ' report records to CSV');
exit;
