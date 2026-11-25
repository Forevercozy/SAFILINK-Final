<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if (!$currentUser) {
    header('Location: login.php?redirect=' . urlencode('admin-password-requests.php'));
    exit;
}

$currentRole = strtolower(trim((string) ($currentUser['role'] ?? '')));
$isAnyAdmin = ($currentRole === 'super_admin' || $currentRole === 'admin');
if (!$isAnyAdmin) {
    header('Location: ' . safilink_dashboard_url($currentRole));
    exit;
}

$feedback = '';
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pcr_action'])) {
    $reqId = (int) ($_POST['request_id'] ?? 0);
    $action = strtolower(trim((string) ($_POST['pcr_action'] ?? '')));

    if ($reqId > 0 && in_array($action, ['approved', 'declined'], true)) {
        $upd = $pdo->prepare("
            UPDATE password_change_requests
            SET status = :status,
                reviewed_by = :admin_id
            WHERE id = :id
        ");
        $upd->execute([
            ':status'   => $action,
            ':admin_id' => (int) $currentUser['id'],
            ':id'       => $reqId,
        ]);
        $feedback = 'Password change request #' . $reqId . ' has been marked as ' . $action . '.';
    }
}

$requests = $pdo->query("
    SELECT *
    FROM password_change_requests
    ORDER BY FIELD(LOWER(status), 'pending', 'approved', 'declined', 'completed'), id DESC
")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Password Change Requests | SAFILINK Admin</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .dash-shell { max-width: 1120px; margin: 32px auto; padding: 0 20px 60px; }
        .dash-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 20px; }
        .dash-nav { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .dash-nav a { text-decoration: none; font-weight: 600; color: #0f172a; padding: 8px 12px; border-radius: 8px; background: #f1f5f9; font-size: 14px; }
        .dash-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 22px; box-shadow: 0 4px 16px rgba(15,23,42,0.04); }
        .alert-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-weight: 600; }
        .data-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .data-table th, .data-table td { text-align: left; padding: 11px 10px; border-bottom: 1px solid #e2e8f0; }
        .data-table th { font-size: 12px; text-transform: uppercase; color: #64748b; }
        .badge { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; text-transform: capitalize; }
        .badge-pending { background: #fef3c7; color: #92400e; }
        .badge-approved { background: #d1fae5; color: #065f46; }
        .badge-declined { background: #fee2e2; color: #991b1b; }
        .badge-completed { background: #e2e8f0; color: #334155; }
        .btn-ok { background: #047857; color: #fff; border: none; padding: 6px 12px; border-radius: 7px; font-weight: 700; cursor: pointer; font-size: 12px; }
        .btn-warn { background: #b91c1c; color: #fff; border: none; padding: 6px 12px; border-radius: 7px; font-weight: 700; cursor: pointer; font-size: 12px; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="dash-shell">
    <div class="dash-top">
        <div>
            <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">Admin · Security &amp; Access</p>
            <h1 style="margin: 4px 0 0; font-size: 26px;">Password Change Requests</h1>
        </div>
        <nav class="dash-nav">
            <a href="admin-dashboard.php">← Dashboard</a>
            <?php echo safilink_notification_nav_link($pdo, $currentUser); ?>
        </nav>
    </div>

    <?php if ($feedback !== ''): ?><div class="alert-ok"><?php echo htmlspecialchars($feedback); ?></div><?php endif; ?>

    <div class="dash-card" id="pending-requests">
        <div style="overflow-x: auto;">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>User</th>
                        <th>Role</th>
                        <th>Email</th>
                        <th>Phone</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($requests)): ?>
                        <tr><td colspan="7" style="color: #64748b;">No password change requests yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($requests as $r): ?>
                            <?php $st = strtolower((string) ($r['status'] ?? 'pending')); ?>
                            <tr>
                                <td>#<?php echo (int) $r['id']; ?></td>
                                <td><strong><?php echo htmlspecialchars((string) $r['username']); ?></strong></td>
                                <td><?php echo htmlspecialchars((string) $r['role']); ?></td>
                                <td><?php echo htmlspecialchars((string) $r['email']); ?></td>
                                <td><?php echo htmlspecialchars((string) $r['phone_primary']); ?></td>
                                <td><span class="badge badge-<?php echo htmlspecialchars($st); ?>"><?php echo htmlspecialchars($st); ?></span></td>
                                <td>
                                    <?php if ($st === 'pending'): ?>
                                        <form method="POST" action="admin-password-requests.php" style="display: inline-flex; gap: 6px;">
                                            <input type="hidden" name="request_id" value="<?php echo (int) $r['id']; ?>">
                                            <button type="submit" name="pcr_action" value="approved" class="btn-ok">Approve</button>
                                            <button type="submit" name="pcr_action" value="declined" class="btn-warn">Decline</button>
                                        </form>
                                    <?php else: ?>
                                        <span style="font-size: 12px; color: #64748b;">Reviewed</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>