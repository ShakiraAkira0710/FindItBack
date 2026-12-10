<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

$search = trim($_GET['search'] ?? '');
$type = strtolower(trim($_GET['type'] ?? ''));
$category = trim($_GET['category'] ?? '');

if (!in_array($type, ['lost', 'found'], true)) {
    $type = '';
}

$activeFilter = "items.status = 'approved'
    AND items.custody_status NOT IN ('disposed', 'released')
    AND (items.disposition_status IS NULL OR items.disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))";

$sql = "SELECT items.id, items.title, items.category, items.location, items.item_date,
               items.type, items.status, items.custody_status, items.image, items.created_at
        FROM items
        WHERE {$activeFilter}";
$params = [];

if ($search !== '') {
    $sql .= " AND (items.title LIKE ? ESCAPE '!' OR items.description LIKE ? ESCAPE '!' OR items.location LIKE ? ESCAPE '!')";
    $term = '%' . escapeLike($search) . '%';
    array_push($params, $term, $term, $term);
}

if ($type !== '') {
    $sql .= " AND LOWER(items.type) = ?";
    $params[] = $type;
}

if ($category !== '') {
    $sql .= " AND items.category = ?";
    $params[] = $category;
}

$sql .= " ORDER BY items.created_at DESC LIMIT 6";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

$countSql = "SELECT COUNT(*) FROM items WHERE {$activeFilter}";
$countParams = [];
if ($search !== '') {
    $countSql .= " AND (title LIKE ? ESCAPE '!' OR description LIKE ? ESCAPE '!' OR location LIKE ? ESCAPE '!')";
    array_push($countParams, $term, $term, $term);
}
if ($type !== '') {
    $countSql .= " AND LOWER(type) = ?";
    $countParams[] = $type;
}
if ($category !== '') {
    $countSql .= " AND category = ?";
    $countParams[] = $category;
}
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($countParams);
$matchingCount = (int)$countStmt->fetchColumn();

$statsStmt = $pdo->query("
    SELECT
        COALESCE(SUM(CASE WHEN status = 'approved' AND LOWER(type) = 'found' AND custody_status NOT IN ('disposed', 'released') AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned')) THEN 1 ELSE 0 END), 0) AS active_found,
        COALESCE(SUM(CASE WHEN status = 'approved' AND LOWER(type) = 'lost' AND custody_status NOT IN ('disposed', 'released') AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned')) THEN 1 ELSE 0 END), 0) AS active_lost,
        COALESCE(SUM(CASE WHEN status = 'returned' THEN 1 ELSE 0 END), 0) AS returned_count
    FROM items
");
$registryStats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: ['active_found' => 0, 'active_lost' => 0, 'returned_count' => 0];

$categories = $pdo->query(
    "SELECT DISTINCT category FROM items
     WHERE status = 'approved'
       AND (disposition_status IS NULL OR disposition_status NOT IN ('archived_unclaimed', 'transferred_osas', 'donated', 'decommissioned'))
     ORDER BY category"
)->fetchAll(PDO::FETCH_COLUMN);

$pageTitle = 'FindItBack - Lost and Found System';
$footerMode = 'full';
require __DIR__ . '/includes/header.php';
?>

<!-- HERO BAND -->
<section class="fib-hero-band">
    <div class="fib-container">
        <div class="fib-hero-grid">
            <div>
                <h1 class="fib-hero-title">Campus Lost &amp; Found Registry</h1>
                <p class="fib-hero-lead">
                    Report missing belongings, browse items in SSG Office custody, and submit verified ownership claims.
                </p>

                <div class="fib-hero-actions">
                    <a href="<?= BASE_URL ?>browse_items.php?type=found" class="fib-btn fib-btn-primary">
                        <?= renderIcon('search', '', 15) ?> Browse Found Items
                    </a>
                    <a href="<?= BASE_URL ?>report.php" class="fib-btn fib-btn-outline">
                        <?= renderIcon('plus', '', 15) ?> Report Lost Item
                    </a>
                    <a href="<?= BASE_URL ?>help.php" class="fib-btn fib-btn-soft">
                        <?= renderIcon('help', '', 15) ?> Guidelines
                    </a>
                </div>

                <div class="fib-hero-metrics">
                    <div class="fib-hero-metric">
                        <strong><?= (int)$registryStats['active_found'] ?></strong>
                        <span>In SSG Custody</span>
                    </div>
                    <div class="fib-hero-metric">
                        <strong><?= (int)$registryStats['active_lost'] ?></strong>
                        <span>Lost Notices</span>
                    </div>
                    <div class="fib-hero-metric">
                        <strong><?= (int)$registryStats['returned_count'] ?></strong>
                        <span>Released to Owners</span>
                    </div>
                </div>
            </div>

            <div class="fib-hero-media">
                <figure class="fib-media-frame" style="margin:0;">
                    <img
                        src="<?= BASE_URL ?>assets/images/media_1793592753284_ec9491e5.jpg"
                        alt="Academic gear and everyday student belongings"
                    >
                    <figcaption class="fib-media-caption">
                        <strong>Lost Notices</strong>
                        <small>Post alerts when personal items go missing.</small>
                    </figcaption>
                </figure>

                <figure class="fib-media-frame" style="margin:0;">
                    <img
                        src="<?= BASE_URL ?>assets/images/media_1793592740480_b35c2834.jpg"
                        alt="Found campus stationery and items turned in to SSG"
                    >
                    <figcaption class="fib-media-caption">
                        <strong>SSG Office Custody</strong>
                        <small>Surrendered items logged and verified safely.</small>
                    </figcaption>
                </figure>
            </div>
        </div>
    </div>
</section>

<!-- 3-STEP RECOVERY WORKFLOW -->
<section class="fib-section fib-section-muted">
    <div class="fib-container">
        <div class="fib-section-head">
            <div>
                <span class="fib-eyebrow">Campus Procedure</span>
                <h2>How It Works</h2>
            </div>
            <a href="<?= BASE_URL ?>help.php" class="fib-btn fib-btn-sm fib-btn-outline">
                Read Guidelines <?= renderIcon('arrow-right', '', 13) ?>
            </a>
        </div>

        <div class="fib-process-grid">
            <div class="fib-step-item">
                <span class="fib-step-num">Step 1</span>
                <h3>Surrender or Report</h3>
                <p>Report lost items online, or turn in recovered belongings physically to the SSG Office.</p>
            </div>

            <div class="fib-step-item">
                <span class="fib-step-num">Step 2</span>
                <h3>SSG Intake &amp; Claims</h3>
                <p>SSG custodians log found items, keep secret clues private, and review ownership claims.</p>
            </div>

            <div class="fib-step-item">
                <span class="fib-step-num">Step 3</span>
                <h3>Verified Release</h3>
                <p>Once approved, present a valid CTU ID at the SSG Office to collect your item with a release receipt.</p>
            </div>
        </div>
    </div>
</section>

<!-- LIVE REGISTRY PREVIEW & QUICK SEARCH -->
<section id="items" class="fib-section">
    <div class="fib-container">
        <div class="fib-section-head">
            <div>
                <span class="fib-eyebrow">Campus Bulletin</span>
                <h2>Recent Approved Listings</h2>
                <p>Showing latest verified campus reports (<?= $matchingCount ?> matching active listing<?= $matchingCount === 1 ? '' : 's' ?>).</p>
            </div>
            <a href="<?= BASE_URL ?>browse_items.php" class="fib-btn fib-btn-sm fib-btn-primary">
                Open Full Registry <?= renderIcon('arrow-right', '', 13) ?>
            </a>
        </div>

        <div class="fib-toolbar">
            <form method="GET" action="<?= BASE_URL ?>index.php#items" class="fib-filter-form">
                <div class="fib-filter-group-grow">
                    <label for="item-search" class="fib-label">Search Items or Location</label>
                    <input
                        id="item-search"
                        type="search"
                        name="search"
                        maxlength="255"
                        class="fib-input"
                        placeholder="Item name, brand, building, or room..."
                        value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
                    >
                </div>

                <div class="fib-filter-group">
                    <label for="item-type" class="fib-label">Listing Type</label>
                    <select id="item-type" name="type" class="fib-select">
                        <option value="">All Types</option>
                        <option value="found" <?= $type === 'found' ? 'selected' : '' ?>>Found Items</option>
                        <option value="lost" <?= $type === 'lost' ? 'selected' : '' ?>>Lost Notices</option>
                    </select>
                </div>

                <div class="fib-filter-group">
                    <label for="item-category" class="fib-label">Category</label>
                    <select id="item-category" name="category" class="fib-select">
                        <option value="">All Categories</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>" <?= $category === $cat ? 'selected' : '' ?>>
                                <?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="fib-filter-actions">
                    <button type="submit" class="fib-btn fib-btn-primary">
                        <?= renderIcon('search', '', 14) ?> Filter
                    </button>
                    <?php if ($search !== '' || $type !== '' || $category !== ''): ?>
                        <a href="<?= BASE_URL ?>index.php#items" class="fib-btn fib-btn-outline">Reset</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <?php if (!empty($items)): ?>
            <div class="fib-item-grid">
                <?php foreach ($items as $item): ?>
                    <?php $isLost = strtolower($item['type']) === 'lost'; ?>
                    <article class="fib-item-card">
                        <a href="<?= BASE_URL ?>item.php?id=<?= (int)$item['id'] ?>" class="fib-item-thumb">
                            <?php if (!empty($item['image'])): ?>
                                <img
                                    src="<?= BASE_URL . htmlspecialchars($item['image'], ENT_QUOTES, 'UTF-8') ?>"
                                    alt="<?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>"
                                    loading="lazy"
                                >
                            <?php else: ?>
                                <div class="fib-item-thumb-empty">
                                    <?= renderIcon('image-placeholder', '', 34) ?>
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
                                    <?php if (!$isLost && ($item['custody_status'] ?? '') === 'ready_for_release'): ?>
                                        <span class="fib-badge fib-badge-info">Collection Pending</span>
                                    <?php endif; ?>
                                </div>
                                <h3 class="fib-item-title">
                                    <a href="<?= BASE_URL ?>item.php?id=<?= (int)$item['id'] ?>">
                                        <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>
                                    </a>
                                </h3>
                                <div class="fib-item-meta">
                                    <span class="fib-item-meta-row"><?= renderIcon('location', '', 13) ?> <?= htmlspecialchars($item['location'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="fib-item-meta-row"><?= renderIcon('calendar', '', 13) ?> <?= date('M d, Y', strtotime($item['item_date'])) ?></span>
                                </div>
                            </div>

                            <a href="<?= BASE_URL ?>item.php?id=<?= (int)$item['id'] ?>" class="fib-btn fib-btn-soft fib-btn-sm fib-btn-block">
                                View Details &amp; <?= $isLost ? 'Info' : 'Claim' ?> <?= renderIcon('arrow-right', '', 13) ?>
                            </a>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($matchingCount > count($items)): ?>
                <div style="margin-top:20px; text-align:center;">
                    <a href="<?= BASE_URL ?>browse_items.php?<?= htmlspecialchars(http_build_query(array_filter(['search' => $search, 'type' => $type, 'category' => $category], fn($v) => $v !== '')), ENT_QUOTES, 'UTF-8') ?>" class="fib-btn fib-btn-outline">
                        View All <?= $matchingCount ?> Matching Listings <?= renderIcon('arrow-right', '', 14) ?>
                    </a>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <div class="fib-card">
                <div class="fib-empty">
                    <div class="fib-empty-icon"><?= renderIcon('search', '', 24) ?></div>
                    <h3>No active registry items match your search</h3>
                    <p>No approved campus items match the selected criteria. Adjust your filters or check back after SSG Office review.</p>
                    <div style="display:flex; justify-content:center; gap:10px; flex-wrap:wrap;">
                        <?php if ($search !== '' || $type !== '' || $category !== ''): ?>
                            <a href="<?= BASE_URL ?>index.php#items" class="fib-btn fib-btn-outline">Clear Filters</a>
                        <?php endif; ?>
                        <a href="<?= BASE_URL ?>report.php" class="fib-btn fib-btn-primary">Report an Item</a>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
