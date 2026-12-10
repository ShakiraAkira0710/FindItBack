<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/notifications.php';

requireLogin();

$userId = currentUserId();
$noticeError = '';
$noticeSuccess = '';

// Handle opening & automatically marking a notification as read before redirecting
if (isset($_GET['open'])) {
    $openId = filter_input(INPUT_GET, 'open', FILTER_VALIDATE_INT);
    if (!$openId) {
        header('Location: ' . BASE_URL . 'notifications.php?access=invalid');
        exit;
    }

    try {
        $stmtOpen = $pdo->prepare('SELECT id, link, is_read FROM notifications WHERE id = ? AND user_id = ? LIMIT 1');
        $stmtOpen->execute([$openId, $userId]);
        $targetNotice = $stmtOpen->fetch(PDO::FETCH_ASSOC);

        if (!$targetNotice) {
            // Do not allow accessing another user's notification
            header('Location: ' . BASE_URL . 'notifications.php?access=denied');
            exit;
        }

        if (!(int)$targetNotice['is_read']) {
            $markStmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?');
            $markStmt->execute([$openId, $userId]);
        }

        $safeLink = sanitizeNotificationLink($targetNotice['link'] ?? null);
        if ($safeLink !== null && !canAccessNotificationLink($safeLink)) {
            $safeLink = null;
        }

        if ($safeLink !== null) {
            header('Location: ' . BASE_URL . $safeLink);
            exit;
        }

        header('Location: ' . BASE_URL . 'notifications.php');
        exit;
    } catch (Throwable $e) {
        error_log('Notification open error: ' . $e->getMessage());
        header('Location: ' . BASE_URL . 'notifications.php');
        exit;
    }
}

// Handle POST actions (Mark as Read / Mark All as Read)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrf()) {
        $noticeError = 'Security token expired or invalid. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';

        try {
            if ($action === 'mark_all_read') {
                $stmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0');
                $stmt->execute([$userId]);
                header('Location: ' . BASE_URL . 'notifications.php?marked=all');
                exit;
            } elseif ($action === 'mark_read') {
                $notificationId = filter_input(INPUT_POST, 'notification_id', FILTER_VALIDATE_INT);
                if ($notificationId) {
                    $stmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?');
                    $stmt->execute([$notificationId, $userId]);
                    if ($stmt->rowCount() === 0) {
                        // Confirm whether it exists under another user vs already read
                        $ownCheck = $pdo->prepare('SELECT id FROM notifications WHERE id = ? AND user_id = ?');
                        $ownCheck->execute([$notificationId, $userId]);
                        if (!$ownCheck->fetchColumn()) {
                            header('Location: ' . BASE_URL . 'notifications.php?access=denied');
                            exit;
                        }
                    }
                }
                header('Location: ' . BASE_URL . 'notifications.php');
                exit;
            }
        } catch (Throwable $e) {
            error_log('Notification update error: ' . $e->getMessage());
            $noticeError = 'Could not update notification status. Please try again.';
        }
    }
}

if (isset($_GET['access']) && $_GET['access'] === 'denied') {
    $noticeError = 'That notification does not exist or you do not have permission to access it.';
} elseif (isset($_GET['marked']) && $_GET['marked'] === 'all') {
    $noticeSuccess = 'All unread notifications have been marked as read.';
}

$filter = ($_GET['filter'] ?? 'all') === 'unread' ? 'unread' : 'all';

// Fetch total and unread counts strictly scoped to the authenticated user
$countStmt = $pdo->prepare(
    "SELECT COUNT(*) AS all_count,
            COALESCE(SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END), 0) AS unread_count
     FROM notifications
     WHERE user_id = ?"
);
$countStmt->execute([$userId]);
$countRow = $countStmt->fetch(PDO::FETCH_ASSOC);
$allCount = (int)($countRow['all_count'] ?? 0);
$unreadCount = (int)($countRow['unread_count'] ?? 0);

$totalFiltered = $filter === 'unread' ? $unreadCount : $allCount;
$perPage = 15;
$totalPages = max(1, (int)ceil($totalFiltered / $perPage));
$page = max(1, (int)($_GET['page'] ?? 1));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$whereFilter = $filter === 'unread' ? ' AND is_read = 0' : '';
$stmt = $pdo->prepare(
    "SELECT id, item_id, title, message, link, is_read, created_at
     FROM notifications
     WHERE user_id = :user_id{$whereFilter}
     ORDER BY created_at DESC, id DESC
     LIMIT :limit OFFSET :offset"
);
$stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Notifications - FindItBack';
$footerMode = 'compact';
require_once __DIR__ . '/includes/header.php';
?>

<div class="fib-page notifications-page">

    <header class="fib-page-header">
        <div>
            <span class="fib-eyebrow">Activity Alerts</span>
            <h1 class="fib-page-title" style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                <span>Notifications</span>
                <?php if ($unreadCount > 0): ?>
                    <span class="fib-badge fib-badge-primary"><?= $unreadCount ?> Unread</span>
                <?php endif; ?>
            </h1>
            <p class="fib-page-subtitle">Updates about your lost and found reports, possible matches, claim decisions, and account status.</p>
        </div>

        <?php if ($unreadCount > 0): ?>
            <div class="fib-header-actions">
                <form method="POST" action="notifications.php">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="mark_all_read">
                    <button type="submit" class="fib-btn fib-btn-primary fib-btn-sm">
                        <?= renderIcon('check', '', 14) ?> Mark All as Read (<?= $unreadCount ?>)
                    </button>
                </form>
            </div>
        <?php endif; ?>
    </header>

    <?php if ($noticeError): ?>
        <div class="fib-alert fib-alert-danger" role="alert">
            <?= renderIcon('alert', '', 18) ?>
            <div class="fib-alert-body"><?= htmlspecialchars($noticeError, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
    <?php endif; ?>

    <?php if ($noticeSuccess): ?>
        <div class="fib-alert fib-alert-success" role="status">
            <?= renderIcon('check', '', 18) ?>
            <div class="fib-alert-body"><?= htmlspecialchars($noticeSuccess, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
    <?php endif; ?>

    <section class="fib-card">

        <div class="fib-card-header">
            <div class="notice-filter-tabs">
                <a href="notifications.php" class="notice-tab-link <?= $filter === 'all' ? 'active' : '' ?>">
                    All (<?= $allCount ?>)
                </a>
                <a href="notifications.php?filter=unread" class="notice-tab-link <?= $filter === 'unread' ? 'active' : '' ?>">
                    Unread (<?= $unreadCount ?>)
                </a>
            </div>

            <span style="font-size:12px; color:var(--fib-muted); font-weight:500;">
                Showing <?= count($notifications) ?> of <?= $totalFiltered ?> notification(s)
            </span>
        </div>

        <?php if (empty($notifications)): ?>
            <div class="fib-empty">
                <div class="fib-empty-icon"><?= renderIcon('bell', '', 26) ?></div>
                <h3><?= $filter === 'unread' ? 'No unread notifications' : "You're all caught up" ?></h3>
                <p>
                    <?= $filter === 'unread'
                        ? 'All of your notifications have been read.'
                        : 'No alerts yet. When your reports, matches, or claims have updates, notices will appear here.' ?>
                </p>
                <?php if ($filter === 'unread' && $allCount > 0): ?>
                    <a href="notifications.php" class="fib-btn fib-btn-soft fib-btn-sm">
                        View All Notifications
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="fib-record-list">
                <?php foreach ($notifications as $n): ?>
                    <?php
                    $isUnread = !(int)$n['is_read'];
                    $displayTitle = trim((string)($n['title'] ?? ''));
                    if ($displayTitle === '') {
                        $displayTitle = inferNotificationTitle((string)$n['message'], $n['link'] ?? null);
                    }
                    $safeLink = sanitizeNotificationLink($n['link'] ?? null);
                    if ($safeLink !== null && !canAccessNotificationLink($safeLink)) {
                        $safeLink = null;
                    }
                    $openUrl = BASE_URL . 'notifications.php?open=' . (int)$n['id'];
                    ?>
                    <article class="notice-row <?= $isUnread ? 'unread' : 'read' ?>">
                        <div style="width:38px; height:38px; border-radius:10px; background:<?= $isUnread ? 'var(--fib-primary)' : 'var(--fib-surface-muted)' ?>; color:<?= $isUnread ? '#fff' : 'var(--fib-primary)' ?>; display:grid; place-items:center; flex-shrink:0; margin-top:2px;">
                            <?= renderIcon($isUnread ? 'bell' : 'check', '', 17) ?>
                        </div>

                        <a href="<?= htmlspecialchars($openUrl, ENT_QUOTES, 'UTF-8') ?>" class="notice-main-link">
                            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:4px;">
                                <strong style="font-size:14px; color:var(--fib-ink); font-weight:<?= $isUnread ? '700' : '600' ?>;">
                                    <?= htmlspecialchars($displayTitle, ENT_QUOTES, 'UTF-8') ?>
                                </strong>
                                <?php if ($isUnread): ?>
                                    <span class="fib-badge fib-badge-primary fib-badge-upper">NEW</span>
                                <?php endif; ?>
                            </div>

                            <p style="margin:0 0 8px; font-size:13.5px; line-height:1.55; color:<?= $isUnread ? 'var(--fib-ink)' : 'var(--fib-text)' ?>; font-weight:<?= $isUnread ? '500' : '400' ?>;">
                                <?= htmlspecialchars($n['message'], ENT_QUOTES, 'UTF-8') ?>
                            </p>

                            <div style="display:flex; align-items:center; gap:14px; flex-wrap:wrap; font-size:12px; color:var(--fib-muted);">
                                <span><?= date('M d, Y · g:i A', strtotime($n['created_at'])) ?></span>
                                <?php if ($safeLink !== null): ?>
                                    <span style="display:inline-flex; align-items:center; gap:4px; color:var(--fib-primary); font-weight:700;">
                                        Open Details <?= renderIcon('arrow-right', '', 12) ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </a>

                        <div class="notice-actions">
                            <?php if ($isUnread): ?>
                                <form method="POST" action="notifications.php?filter=<?= urlencode($filter) ?>&amp;page=<?= (int)$page ?>">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="mark_read">
                                    <input type="hidden" name="notification_id" value="<?= (int)$n['id'] ?>">
                                    <button type="submit" class="fib-btn fib-btn-outline fib-btn-xs">
                                        Mark as Read
                                    </button>
                                </form>
                            <?php else: ?>
                                <span class="fib-badge fib-badge-neutral">Read</span>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($totalPages > 1): ?>
                <div class="fib-pagination" style="padding:14px 22px; border-top:1px solid var(--fib-border); margin-top:0;">
                    <span class="fib-page-info">Page <?= (int)$page ?> of <?= (int)$totalPages ?> (<?= (int)$totalFiltered ?> total)</span>
                    <div class="fib-page-links">
                        <?php $navParams = ['filter' => $filter]; ?>
                        <?php if ($page > 1): ?>
                            <a class="fib-page-btn" href="notifications.php?<?= htmlspecialchars(http_build_query($navParams + ['page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>">&larr; Prev</a>
                        <?php else: ?>
                            <span class="fib-page-btn disabled">&larr; Prev</span>
                        <?php endif; ?>
                        <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                            <a class="fib-page-btn <?= $p === $page ? 'active' : '' ?>" href="notifications.php?<?= htmlspecialchars(http_build_query($navParams + ['page' => $p]), ENT_QUOTES, 'UTF-8') ?>"><?= $p ?></a>
                        <?php endfor; ?>
                        <?php if ($page < $totalPages): ?>
                            <a class="fib-page-btn" href="notifications.php?<?= htmlspecialchars(http_build_query($navParams + ['page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>">Next &rarr;</a>
                        <?php else: ?>
                            <span class="fib-page-btn disabled">Next &rarr;</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>

    </section>

</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
