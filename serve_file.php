<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

requireLogin();

$type = $_GET['type'] ?? '';
$filename = basename($_GET['file'] ?? '');

if (empty($filename) || !in_array($type, ['id_document', 'claim_evidence'], true)) {
    http_response_code(400);
    exit('Invalid request parameters.');
}

$currentUid = currentUserId();
$isUserAdmin = isAdmin();
$isCustodianUser = canManageCustody();

$allowed = false;

if ($type === 'id_document') {
    $relative = 'uploads/private/id_documents/' . $filename;
    // Authorized strictly for system administrator or the document owner (SSG role does not access user ID docs)
    if ($isUserAdmin) {
        $allowed = true;
    } else {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE id = ? AND id_image = ? LIMIT 1');
        $stmt->execute([$currentUid, $relative]);
        if ($stmt->fetch()) {
            $allowed = true;
        }
    }
    $fullPath = __DIR__ . '/uploads/private/id_documents/' . $filename;
} else { // claim_evidence
    $relative = 'uploads/private/claim_evidence/' . $filename;
    // Authorized if SSG custodian / admin, or user is the claimant
    if ($isCustodianUser) {
        $allowed = true;
    } else {
        $stmt = $pdo->prepare('SELECT id FROM claims WHERE user_id = ? AND (attachment = ? OR secondary_attachment = ?) LIMIT 1');
        $stmt->execute([$currentUid, $relative, $relative]);
        if ($stmt->fetch()) {
            $allowed = true;
        }
    }
    $fullPath = __DIR__ . '/uploads/private/claim_evidence/' . $filename;
}

if (!$allowed) {
    http_response_code(403);
    exit('Access denied: You do not have permission to view this document.');
}

if (!file_exists($fullPath) || !is_file($fullPath)) {
    http_response_code(404);
    exit('The requested document was not found.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($fullPath);

$allowedMimes = [
    'image/jpeg'      => 'image/jpeg',
    'image/png'       => 'image/png',
    'image/webp'      => 'image/webp',
    'application/pdf' => 'application/pdf',
];

if (!isset($allowedMimes[$mime])) {
    http_response_code(415);
    exit('Unsupported document media format.');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($fullPath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');
header('Content-Disposition: inline; filename="' . $filename . '"');

readfile($fullPath);
exit;
