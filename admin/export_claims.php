<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

requireCustodian();

$claimFilter = buildClaimsFilterWhere($_GET);
$params = $claimFilter['params'];

$sql = "SELECT claims.id, claims.item_id, items.title AS item_title, items.type AS item_type,
               items.location AS item_location, claims.status, claims.message,
               claims.review_notes, claims.released_to, claims.released_to_id_number,
               claims.released_at, claims.release_notes, claims.created_at, claims.updated_at,
               users.name AS claimant_name, users.student_id AS claimant_student_id,
               users.email AS claimant_email
        FROM claims
        JOIN items ON claims.item_id = items.id
        JOIN users ON claims.user_id = users.id" . $claimFilter['whereSql'] . "
        ORDER BY claims.created_at DESC";

try {
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
} catch (Throwable $e) {
    error_log('Claims CSV export query failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to export claims right now. Please try again later.');
}

// Reuses centralized sanitizeCsvCell() from includes/auth.php
$filename = 'CTU_Daanbantayan_Claims_' . date('Ymd_His') . '.csv';
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$out = fopen('php://output', 'w');
$exportedCount = 0;

if ($out !== false) {
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

    fputcsv($out, [
        'Claim ID',
        'Item ID',
        'Item Title',
        'Item Type',
        'Campus Location',
        'Claimant Name',
        'Claimant Student ID',
        'Claimant Email',
        'Claim Status',
        'Claim Explanation',
        'Verification Notes',
        'Released To',
        'Recipient ID No.',
        'Released At',
        'Release Notes',
        'Filing Date',
        'Last Updated'
    ]);

    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $exportedCount++;
        fputcsv($out, [
            sanitizeCsvCell($r['id']),
            sanitizeCsvCell($r['item_id']),
            sanitizeCsvCell($r['item_title']),
            sanitizeCsvCell(strtoupper($r['item_type'])),
            sanitizeCsvCell($r['item_location']),
            sanitizeCsvCell($r['claimant_name']),
            sanitizeCsvCell($r['claimant_student_id'] ?: 'N/A'),
            sanitizeCsvCell($r['claimant_email']),
            sanitizeCsvCell(strtoupper($r['status'])),
            sanitizeCsvCell($r['message']),
            sanitizeCsvCell($r['review_notes'] ?: 'None'),
            sanitizeCsvCell($r['released_to'] ?: ''),
            sanitizeCsvCell($r['released_to_id_number'] ?: ''),
            sanitizeCsvCell($r['released_at'] ?: ''),
            sanitizeCsvCell($r['release_notes'] ?: ''),
            sanitizeCsvCell($r['created_at']),
            sanitizeCsvCell($r['updated_at'])
        ]);
    }

    fclose($out);
}

$stmt->closeCursor();
$pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);

// Log administrative export in audit logs after streaming completes
logAudit($pdo, currentUserId(), 'export_claims_csv', 'system', 0, 'Exported ' . $exportedCount . ' claim records to CSV');
exit;
