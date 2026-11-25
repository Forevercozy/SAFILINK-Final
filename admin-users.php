<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if (!$currentUser) {
    header('Location: login.php?redirect=' . urlencode('admin-users.php'));
    exit;
}

$currentRole = strtolower(trim((string) ($currentUser['role'] ?? '')));
$isSuperAdmin = ($currentRole === 'super_admin');
$isAnyAdmin = ($currentRole === 'super_admin' || $currentRole === 'admin');

if (!$isAnyAdmin) {
    header('Location: ' . safilink_dashboard_url($currentRole));
    exit;
}

$roleFilter = strtolower(trim((string) ($_GET['role'] ?? 'all')));
$allowedFilters = $isSuperAdmin
    ? ['all', 'customer', 'cleaner', 'admin', 'super_admin']
    : ['all', 'customer', 'cleaner'];

if (!in_array($roleFilter, $allowedFilters, true)) {
    $roleFilter = 'all';
}

$sql = 'SELECT id, name, email, role, is_blocked FROM users';
$params = [];
$where = [];

if (!$isSuperAdmin) {
    $where[] = "LOWER(role) NOT IN ('admin', 'super_admin')";
}

if ($roleFilter !== 'all') {
    $where[] = 'LOWER(role) = :role';
    $params[':role'] = $roleFilter;
}

if (!empty($where)) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY id DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Users | SAFILINK Admin</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .dash-shell { max-width: 1120px; margin: 32px auto; padding: 0 20px 60px; }
        .dash-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 20px; }
        .dash-nav { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .dash-nav a { text-decoration: none; font-weight: 600; color: #0f172a; padding: 8px 12px; border-radius: 8px; background: #f1f5f9; font-size: 14px; }
        .dash-nav a.signout { background: #fee2e2; color: #991b1b; }
        .dash-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 22px; box-shadow: 0 4px 16px rgba(15,23,42,0.04); }
        .filter-bar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 16px; }
        .data-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .data-table th, .data-table td { text-align: left; padding: 12px 10px; border-bottom: 1px solid #e2e8f0; }
        .data-table th { font-size: 12px; text-transform: uppercase; color: #64748b; }
        .user-link { font-weight: 700; color: #1f3a60; text-decoration: none; }
        .user-link:hover { text-decoration: underline; }
        .badge { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; text-transform: capitalize; }
        .badge-ok { background: #d1fae5; color: #065f46; }
        .badge-bad { background: #fee2e2; color: #991b1b; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="dash-shell">
    <div class="dash-top">
        <div>
            <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">Admin · Users Directory</p>
            <h1 style="margin: 4px 0 0; font-size: 26px;">Platform Users</h1>
        </div>
        <nav class="dash-nav">
            <a href="admin-dashboard.php">← Dashboard</a>
            <a href="admin-bookings.php">Bookings</a>
            <a href="admin-password-requests.php">Password Requests</a>
            <?php if ($isSuperAdmin): ?>
                <a href="admin-configurations.php">Admin Configurations</a>
            <?php endif; ?>
            <?php echo safilink_notification_nav_link($pdo, $currentUser); ?>
            <a href="logout.php" class="signout">Sign Out</a>
        </nav>
    </div>

    <div class="dash-card">
        <div class="filter-bar">
            <p style="margin: 0; font-size: 14px; color: #475569;">Click a username to view full details, bookings, reviews, edit info, or delete the user.</p>
            <form method="GET" action="admin-users.php" style="display: flex; align-items: center; gap: 8px;">
                <label for="roleFilter" style="font-size: 13px; font-weight: 700;">Filter Role:</label>
                <select id="roleFilter" name="role" onchange="this.form.submit()" style="padding: 7px 12px; border-radius: 8px; border: 1px solid #cbd5e1;">
                    <option value="all" <?php echo $roleFilter === 'all' ? 'selected' : ''; ?>>All</option>
                    <option value="customer" <?php echo $roleFilter === 'customer' ? 'selected' : ''; ?>>Customers</option>
                    <option value="cleaner" <?php echo $roleFilter === 'cleaner' ? 'selected' : ''; ?>>Cleaners</option>
                    <?php if ($isSuperAdmin): ?>
                        <option value="admin" <?php echo $roleFilter === 'admin' ? 'selected' : ''; ?>>Admins</option>
                        <option value="super_admin" <?php echo $roleFilter === 'super_admin' ? 'selected' : ''; ?>>Super Admins</option>
                    <?php endif; ?>
                </select>
            </form>
        </div>

        <div style="overflow-x: auto;">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($users)): ?>
                        <tr><td colspan="5" style="color: #64748b;">No users found for this filter.</td></tr>
                    <?php else: ?>
                        <?php foreach ($users as $u): ?>
                            <?php $blocked = (int) ($u['is_blocked'] ?? 0) === 1; ?>
                            <tr>
                                <td>#<?php echo (int) $u['id']; ?></td>
                                <td>
                                    <a href="admin-user-detail.php?id=<?php echo (int) $u['id']; ?>" class="user-link">
                                        <?php echo htmlspecialchars((string) $u['name']); ?>
                                    </a>
                                </td>
                                <td><?php echo htmlspecialchars((string) $u['email']); ?></td>
                                <td><?php echo htmlspecialchars((string) $u['role']); ?></td>
                                <td>
                                    <span class="badge <?php echo $blocked ? 'badge-bad' : 'badge-ok'; ?>">
                                        <?php echo $blocked ? 'Blocked' : 'Active'; ?>
                                    </span>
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