<?php
require_once 'config/config.php';
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/submissions.php';

$isLoggedIn = isLoggedIn() ? syncActiveUserSession($pdo, true) : false;
$currentUid = currentUserId();
$isCustodianUser = canManageCustody();
$browseEligibility = $isLoggedIn
    ? canUserReportOrClaim($pdo)
    : ['eligible' => false, 'email_verified' => false, 'id_verified' => false];

$search = trim($_GET['search'] ?? '');
$type = strtolower(trim($_GET['type'] ?? ''));
$category = trim($_GET['category'] ?? '');
$location = trim($_GET['location'] ?? '');
$sort = trim($_GET['sort'] ?? 'newest');

$allowedTypes = ['lost', 'found'];
if (!in_array($type, $allowedTypes, true)) {
    $type = '';
}
if (!in_array($sort, ['newest', 'oldest', 'date_desc'], true)) {
    $sort = 'newest';
}

// Base query for approved public listings (exclude items formally closed or released)
$publicActiveFilter = "items.status = 'approved' AND items.custody_status NOT IN ('disposed', 'released') AND (items.disposition_status IS NULL OR items.disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))";
$countSql = "SELECT COUNT(*) FROM items WHERE {$publicActiveFilter}";
$sql = "SELECT items.id, items.user_id, items.title, items.category, items.location, items.item_date,
               items.type, items.status, items.custody_status, items.disposition_status, items.image, items.created_at
        FROM items
        WHERE {$publicActiveFilter}";

$params = [];
$filterSql = "";

if ($search !== '') {
    $filterSql .= " AND (
        items.title LIKE ? ESCAPE '!'
        OR items.category LIKE ? ESCAPE '!'
        OR items.location LIKE ? ESCAPE '!'
        OR items.description LIKE ? ESCAPE '!'
    )";
    $term = '%' . escapeLike($search) . '%';
    array_push($params, $term, $term, $term, $term);
}

if ($type !== '') {
    $filterSql .= " AND LOWER(items.type) = ?";
    $params[] = $type;
}

if ($category !== '') {
    $filterSql .= " AND items.category = ?";
    $params[] = $category;
}

if ($location !== '') {
    $filterSql .= " AND items.location = ?";
    $params[] = $location;
}

// Count total matching items
$countStmt = $pdo->prepare($countSql . $filterSql);
$countStmt->execute($params);
$totalMatching = (int) $countStmt->fetchColumn();

// Pagination settings
$perPage = 12;
$page = max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1);
$totalPages = max(1, ceil($totalMatching / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$orderClause = match ($sort) {
    'oldest'    => ' ORDER BY items.created_at ASC, items.id ASC',
    'date_desc' => ' ORDER BY items.item_date DESC, items.created_at DESC',
    default     => ' ORDER BY items.created_at DESC, items.id DESC',
};

$sql .= $filterSql . $orderClause . " LIMIT {$perPage} OFFSET {$offset}";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

$foundItemIds = [];
foreach ($items as $itRow) {
    if (strtolower(trim((string)($itRow['type'] ?? ''))) === 'found') {
        $foundItemIds[] = (int)$itRow['id'];
    }
}
$reservedFoundMap = fetchActiveApprovedItemIds($pdo, $foundItemIds);
$userClaimsByItem = ($isLoggedIn && !empty($foundItemIds))
    ? fetchUserLatestClaimsByItem($pdo, $currentUid, $foundItemIds)
    : [];

// Distinct approved categories & campus locations
$categories = $pdo->query(
    "SELECT DISTINCT category FROM items
     WHERE {$publicActiveFilter}
       AND category IS NOT NULL AND category != ''
     ORDER BY category"
)->fetchAll(PDO::FETCH_COLUMN);

$locations = $pdo->query(
    "SELECT DISTINCT location FROM items
     WHERE {$publicActiveFilter}
       AND location IS NOT NULL AND location != ''
     ORDER BY location"
)->fetchAll(PDO::FETCH_COLUMN);

$pageTitle = 'Browse Registry - FindItBack';
$footerMode = 'compact';
require 'includes/header.php';
?>

<div class="fib-page browse-page">

    <div class="fib-page-header">
        <div>
            <span class="fib-eyebrow">Campus Registry</span>
            <h1 class="fib-page-title">Browse Items</h1>
            <p class="fib-page-subtitle">Search approved lost notices and found items currently in SSG custody.</p>
        </div>
        <div class="fib-header-actions">
            <a href="<?= BASE_URL ?>report.php" class="fib-btn fib-btn-primary">
                <?= renderIcon('plus', '', 14) ?> Report Lost Item
            </a>
        </div>
    </div>

    <!-- SEARCH & FILTER TOOLBAR -->
    <div class="fib-toolbar">
        <form method="GET" action="browse_items.php" class="fib-filter-form">
            <div class="fib-filter-group-grow">
                <label for="search" class="fib-label">Keyword Search</label>
                <input
                    type="search"
                    id="search"
                    name="search"
                    class="fib-input"
                    placeholder="Title, description, building, or room..."
                    value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
                >
            </div>

            <div class="fib-filter-group">
                <label for="type" class="fib-label">Report Type</label>
                <select id="type" name="type" class="fib-select">
                    <option value="">All Types (Lost &amp; Found)</option>
                    <option value="lost" <?= $type === 'lost' ? 'selected' : '' ?>>Lost Notices Only</option>
                    <option value="found" <?= $type === 'found' ? 'selected' : '' ?>>Found Items Only</option>
                </select>
            </div>

            <div class="fib-filter-group">
                <label for="category" class="fib-label">Category</label>
                <select id="category" name="category" class="fib-select">
                    <option value="">All Categories</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>" <?= $category === $cat ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="fib-filter-group">
                <label for="location" class="fib-label">Campus Location</label>
                <select id="location" name="location" class="fib-select">
                    <option value="">All Locations</option>
                    <?php foreach ($locations as $loc): ?>
                        <option value="<?= htmlspecialchars($loc, ENT_QUOTES, 'UTF-8') ?>" <?= $location === $loc ? 'selected' : '' ?>>
                            <?= htmlspecialchars($loc, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="fib-filter-group">
                <label for="sort" class="fib-label">Sort Order</label>
                <select id="sort" name="sort" class="fib-select">
                    <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest Posted</option>
                    <option value="oldest" <?= $sort === 'oldest' ? 'selected' : '' ?>>Oldest Posted</option>
                    <option value="date_desc" <?= $sort === 'date_desc' ? 'selected' : '' ?>>Recent Incident Date</option>
                </select>
            </div>

            <div class="fib-filter-actions">
                <button type="submit" class="fib-btn fib-btn-primary">
                    <?= renderIcon('search', '', 14) ?> Filter
                </button>
                <?php if ($search !== '' || $type !== '' || $category !== '' || $location !== '' || $sort !== 'newest'): ?>
                    <a href="browse_items.php" class="fib-btn fib-btn-outline">Clear</a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- RESULT SUMMARY -->
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
        <span style="font-size:13px; font-weight:600; color:var(--fib-muted);">
            Showing <strong style="color:var(--fib-ink);"><?= count($items) ?></strong> of <strong style="color:var(--fib-ink);"><?= (int)$totalMatching ?></strong> approved campus listing(s)
        </span>
        <?php if ($totalPages > 1): ?>
            <span style="font-size:12.5px; color:var(--fib-muted);">Page <?= (int)$page ?> of <?= (int)$totalPages ?></span>
        <?php endif; ?>
    </div>

    <!-- ITEMS GRID -->
    <?php if (!empty($items)): ?>
        <div class="fib-item-grid">
            <?php foreach ($items as $item): ?>
                <?php
                $isLost = strtolower($item['type']) === 'lost';
                $iid = (int)$item['id'];
                $itemClaimRow = $userClaimsByItem[$iid] ?? null;
                $isReservedItem = !empty($reservedFoundMap[$iid])
                    || strtolower(trim((string)($item['custody_status'] ?? ''))) === 'ready_for_release';
                $itemClaimAvail = evaluateItemClaimAvailability(
                    $item,
                    $isLoggedIn,
                    $currentUid,
                    $isCustodianUser,
                    $browseEligibility,
                    $itemClaimRow,
                    $isReservedItem
                );
                $myClaimBadgeMap = [
                    'pending'            => ['cls' => 'fib-badge-warning', 'label' => 'Claim Pending'],
                    'needs_information'  => ['cls' => 'fib-badge-warning', 'label' => 'Claim Needs Info'],
                    'under_verification' => ['cls' => 'fib-badge-info',    'label' => 'Claim Verifying'],
                    'approved'           => ['cls' => 'fib-badge-success', 'label' => 'Ready for Pickup'],
                    'completed'          => ['cls' => 'fib-badge-primary', 'label' => 'Released to You'],
                ];
                $myClaimBadge = $myClaimBadgeMap[$itemClaimAvail['existing_claim_status']] ?? null;
                ?>
                <article class="fib-item-card">
                    <a href="<?= BASE_URL ?>item.php?id=<?= $iid ?>" class="fib-item-thumb">
                        <?php if (!empty($item['image'])): ?>
                            <img
                                src="<?= BASE_URL . htmlspecialchars($item['image'], ENT_QUOTES, 'UTF-8') ?>"
                                alt="<?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>"
                                loading="lazy"
                            >
                        <?php else: ?>
                            <div class="fib-item-thumb-empty">
                                <?= renderIcon('image-placeholder', '', 36) ?>
                                <span>No Photo Attached</span>
                            </div>
                        <?php endif; ?>

                        <span class="fib-badge fib-badge-upper <?= $isLost ? 'fib-badge-lost' : 'fib-badge-found' ?>" style="position:absolute; top:10px; left:10px;">
                            <?= htmlspecialchars($item['type'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </a>

                    <div class="fib-item-body">
                        <div>
                            <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                <span class="fib-badge fib-badge-neutral"><?= htmlspecialchars($item['category'], ENT_QUOTES, 'UTF-8') ?></span>
                                <?php if (!$isLost): ?>
                                    <?php if ($isReservedItem): ?>
                                        <span class="fib-badge fib-badge-info" title="An approved claim is awaiting pickup at the SSG Office">Collection Pending</span>
                                    <?php else: ?>
                                        <span class="fib-badge fib-badge-success">In SSG Custody</span>
                                    <?php endif; ?>
                                    <?php if ($myClaimBadge !== null): ?>
                                        <span class="fib-badge <?= $myClaimBadge['cls'] ?>"><?= htmlspecialchars($myClaimBadge['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>

                            <h3 class="fib-item-title">
                                <a href="<?= BASE_URL ?>item.php?id=<?= $iid ?>">
                                    <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>
                                </a>
                            </h3>

                            <div class="fib-item-meta">
                                <span class="fib-item-meta-row"><?= renderIcon('location', '', 13) ?> <?= htmlspecialchars($item['location'], ENT_QUOTES, 'UTF-8') ?></span>
                                <span class="fib-item-meta-row"><?= renderIcon('calendar', '', 13) ?> <?= date('M d, Y', strtotime($item['item_date'])) ?></span>
                            </div>
                        </div>

                        <?php if ($itemClaimAvail['can_request_claim']): ?>
                            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                                <a href="<?= BASE_URL ?>item.php?id=<?= $iid ?>" class="fib-btn fib-btn-soft fib-btn-sm" style="flex:1;">
                                    View Details
                                </a>
                                <a href="<?= BASE_URL ?>item.php?id=<?= $iid ?>&amp;request_claim=1#claim-request-panel" class="fib-btn fib-btn-primary fib-btn-sm" style="flex:1;">
                                    Request Claim <?= renderIcon('arrow-right', '', 13) ?>
                                </a>
                            </div>
                        <?php elseif (in_array($itemClaimAvail['reason_code'], ['existing_active_claim', 'existing_completed_claim'], true)): ?>
                            <a href="<?= BASE_URL ?>item.php?id=<?= $iid ?>" class="fib-btn fib-btn-soft fib-btn-sm fib-btn-block">
                                View Claim Status <?= renderIcon('arrow-right', '', 13) ?>
                            </a>
                        <?php elseif ($itemClaimAvail['reason_code'] === 'user_unverified'): ?>
                            <a href="<?= BASE_URL ?>item.php?id=<?= $iid ?>" class="fib-btn fib-btn-soft fib-btn-sm fib-btn-block">
                                View Details &amp; Verify <?= renderIcon('arrow-right', '', 13) ?>
                            </a>
                        <?php else: ?>
                            <a href="<?= BASE_URL ?>item.php?id=<?= $iid ?>" class="fib-btn fib-btn-soft fib-btn-sm fib-btn-block">
                                View Details<?= $isLost ? ' &amp; Info' : (!$isLoggedIn ? ' &amp; Claim' : '') ?> <?= renderIcon('arrow-right', '', 13) ?>
                            </a>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <?php if ($totalPages > 1): ?>
            <?php $queryParams = $_GET; ?>
            <div class="fib-pagination" style="margin-top:24px; border:1px solid var(--fib-border); border-radius:var(--fib-radius-lg);">
                <span class="fib-page-info">Showing <?= count($items) ?> of <?= (int)$totalMatching ?> item(s) &middot; Page <?= (int)$page ?> of <?= (int)$totalPages ?></span>
                <div class="fib-page-links">
                    <?php if ($page > 1): ?>
                        <?php $queryParams['page'] = $page - 1; ?>
                        <a class="fib-page-btn" href="browse_items.php?<?= htmlspecialchars(http_build_query($queryParams), ENT_QUOTES, 'UTF-8') ?>">&larr; Prev</a>
                    <?php else: ?>
                        <span class="fib-page-btn disabled">&larr; Prev</span>
                    <?php endif; ?>

                    <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                        <?php $queryParams['page'] = $p; ?>
                        <a class="fib-page-btn <?= $p === $page ? 'active' : '' ?>" href="browse_items.php?<?= htmlspecialchars(http_build_query($queryParams), ENT_QUOTES, 'UTF-8') ?>">
                            <?= $p ?>
                        </a>
                    <?php endfor; ?>

                    <?php if ($page < $totalPages): ?>
                        <?php $queryParams['page'] = $page + 1; ?>
                        <a class="fib-page-btn" href="browse_items.php?<?= htmlspecialchars(http_build_query($queryParams), ENT_QUOTES, 'UTF-8') ?>">Next &rarr;</a>
                    <?php else: ?>
                        <span class="fib-page-btn disabled">Next &rarr;</span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <div class="fib-card">
            <div class="fib-empty">
                <div class="fib-empty-icon"><?= renderIcon('search', '', 26) ?></div>
                <h3>No matching items found</h3>
                <p>We couldn't find any approved reports matching your search or filters. You can clear your filters or submit a new report.</p>
                <div style="display:flex; justify-content:center; gap:10px; flex-wrap:wrap;">
                    <?php if ($search !== '' || $type !== '' || $category !== '' || $location !== '' || $sort !== 'newest'): ?>
                        <a href="browse_items.php" class="fib-btn fib-btn-outline">Clear Filters</a>
                    <?php endif; ?>
                    <a href="<?= BASE_URL ?>report.php" class="fib-btn fib-btn-primary">
                        <?= renderIcon('plus', '', 14) ?> Report an Item
                    </a>
                </div>
            </div>
        </div>
    <?php endif; ?>

</div>

<?php require 'includes/footer.php'; ?>
