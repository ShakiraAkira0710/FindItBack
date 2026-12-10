<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['matches' => [], 'error' => 'Method not allowed.']);
    exit;
}

if (!isLoggedIn() || !syncActiveUserSession($pdo, false)) {
    http_response_code(401);
    echo json_encode(['matches' => [], 'error' => 'Authentication required.']);
    exit;
}

$title = mb_substr(trim((string)($_GET['title'] ?? '')), 0, 120);
$type = strtolower(trim((string)($_GET['type'] ?? '')));
$category = mb_substr(trim((string)($_GET['category'] ?? '')), 0, 100);

if (!in_array($type, ['', 'lost', 'found'], true)) {
    http_response_code(400);
    echo json_encode(['matches' => [], 'error' => 'Invalid report type.']);
    exit;
}

if (mb_strlen($title) < 3 && $category === '') {
    echo json_encode(['matches' => []]);
    exit;
}

$oppositeType = ($type === 'lost') ? 'found' : (($type === 'found') ? 'lost' : '');

$sql = "SELECT id, title, category, location, item_date, type
        FROM items
        WHERE status = 'approved'
          AND custody_status NOT IN ('disposed', 'released')
          AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))";
$params = [];

if ($oppositeType !== '') {
    $sql .= ' AND LOWER(type) = ?';
    $params[] = $oppositeType;
}

if ($title !== '') {
    // Extract first keyword with at least 3 characters and escape LIKE wildcards
    $words = preg_split('/\s+/u', $title) ?: [];
    $keyword = '';
    foreach ($words as $w) {
        if (mb_strlen($w) >= 3) {
            $keyword = mb_substr($w, 0, 60);
            break;
        }
    }
    if ($keyword !== '') {
        $sql .= " AND (title LIKE ? ESCAPE '!' OR description LIKE ? ESCAPE '!')";
        $term = '%' . escapeLike($keyword) . '%';
        $params[] = $term;
        $params[] = $term;
    }
}

if ($category !== '') {
    $sql .= ' AND category = ?';
    $params[] = $category;
}

$sql .= ' ORDER BY created_at DESC LIMIT 3';

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['matches' => $matches]);
} catch (Throwable $e) {
    error_log('Check matches error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['matches' => [], 'error' => 'Unable to check potential matches right now.']);
}
