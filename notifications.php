<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if (!$currentUser) {
    header('Location: login.php?redirect=' . urlencode('notifications.php'));
    exit;
}

$uid = (int) $currentUser['id'];
$role = strtolower(trim((string) ($currentUser['role'] ?? 'customer')));
$dashUrl = safilink_dashboard_url($role);

$notifications = safilink_fetch_user_notifications($pdo, $currentUser);

// Handle clicking a specific notification: mark as read so the counter drops, then redirect
$openKey = trim((string) ($_GET['open'] ?? ''));
if ($openKey !== '') {
    $matchedTarget = '';
    foreach ($notifications as $item) {
        if ($item['key'] === $openKey) {
            $matchedTarget = $item['target'];
            break;
        }
    }

    if ($matchedTarget !== '') {
        try {
            $markStmt = $pdo->prepare('
                INSERT IGNORE INTO notification_reads (user_id, notif_key)
                VALUES (:uid, :nkey)
            ');
            $markStmt->execute([
                ':uid'  => $uid,
                ':nkey' => $openKey,
            ]);
        } catch (Throwable $e) {
            // Continue to redirect even if insert fails
        }

        header('Location: ' . $matchedTarget);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications | SAFILINK</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .dash-shell { max-width: 980px; margin: 32px auto; padding: 0 20px 60px; }
        .dash-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 22px; }
        .dash-nav { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .dash-nav a { text-decoration: none; font-weight: 600; color: #0f172a; padding: 8px 12px; border-radius: 8px; background: #f1f5f9; font-size: 14px; }
        .dash-nav a.signout { background: #fee2e2; color: #991b1b; }
        .notif-list { display: flex; flex-direction: column; gap: 12px; }
        .notif-item { display: block; text-decoration: none; color: inherit; background: #ffffff; border: 1px solid #cbd5e1; border-left: 4px solid #1f3a60; border-radius: 12px; padding: 16px 18px; box-shadow: 0 4px 12px rgba(15,23,42,0.04); transition: transform 0.15s ease, border-color 0.15s ease; }
        .notif-item.is-read { border-color: #e2e8f0; border-left: 4px solid #cbd5e1; background: #f8fafc; opacity: 0.85; }
        .notif-item:hover { transform: translateY(-2px); border-color: #1f3a60; }
        .notif-top-row { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 6px; }
        .notif-type { display: inline-block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #1f3a60; background: #f0f4f8; padding: 3px 8px; border-radius: 999px; }
        .notif-status-pill { font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 999px; }
        .notif-status-unread { background: #fee2e2; color: #991b1b; }
        .notif-status-read { background: #e2e8f0; color: #475569; }
        .notif-title { margin: 0 0 4px; font-size: 16px; font-weight: 700; color: #0f172a; }
        .notif-body { margin: 0; font-size: 14px; color: #475569; }
        .notif-meta { margin-top: 8px; font-size: 12px; color: #64748b; display: flex; justify-content: space-between; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="dash-shell">
    <div class="dash-top">
        <div>
            <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">SAFILINK Alerts</p>
            <h1 style="margin: 4px 0 0; font-size: 26px;">Your Notifications</h1>
        </div>
        <nav class="dash-nav">
            <a href="index.php">Home</a>
            <a href="find-cleaner.php">Find a Cleaner</a>
            <a href="all-cleaners.php">All Professionals</a>
            <a href="<?php echo htmlspecialchars($dashUrl); ?>">My Dashboard</a>
            <?php echo safilink_notification_nav_link($pdo, $currentUser); ?>
            <a href="logout.php" class="signout">Sign Out</a>
        </nav>
    </div>

    <?php if (empty($notifications)): ?>
        <div class="notif-item is-read">
            <p class="notif-title">No notifications right now</p>
            <p class="notif-body">New booking activity, reviews, and account updates will appear here.</p>
        </div>
    <?php else: ?>
        <div class="notif-list">
            <?php foreach ($notifications as $n): ?>
                <?php $isRead = !empty($n['is_read']); ?>
                <a href="notifications.php?open=<?php echo urlencode($n['key']); ?>" class="notif-item <?php echo $isRead ? 'is-read' : ''; ?>">
                    <div class="notif-top-row">
                        <span class="notif-type"><?php echo htmlspecialchars($n['type']); ?></span>
                        <span class="notif-status-pill <?php echo $isRead ? 'notif-status-read' : 'notif-status-unread'; ?>">
                            <?php echo $isRead ? 'Opened' : 'New'; ?>
                        </span>
                    </div>
                    <h2 class="notif-title"><?php echo htmlspecialchars($n['title']); ?></h2>
                    <p class="notif-body"><?php echo htmlspecialchars($n['body']); ?></p>
                    <div class="notif-meta">
                        <span><?php echo htmlspecialchars($n['time']); ?></span>
                        <span style="font-weight: 700; color: #1f3a60;">Open in Dashboard →</span>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
</body>
</html>