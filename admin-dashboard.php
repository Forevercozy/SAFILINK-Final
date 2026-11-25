<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if (!$currentUser) {
    header('Location: login.php?redirect=' . urlencode('admin-dashboard.php'));
    exit;
}

$currentRole = strtolower(trim((string) ($currentUser['role'] ?? '')));
$isSuperAdmin = ($currentRole === 'super_admin');
$isAnyAdmin = ($currentRole === 'super_admin' || $currentRole === 'admin');

if (!$isAnyAdmin) {
    header('Location: ' . safilink_dashboard_url($currentRole));
    exit;
}

$totalUsersCount = (int) $pdo->query("
    SELECT COUNT(*)
    FROM users
    " . ($isSuperAdmin ? "" : "WHERE LOWER(role) NOT IN ('admin', 'super_admin')")
)->fetchColumn();

$totalBookingsCount = (int) $pdo->query("SELECT COUNT(*) FROM bookings")->fetchColumn();
$totalAdminsCount = $isSuperAdmin
    ? (int) $pdo->query("SELECT COUNT(*) FROM users WHERE LOWER(role) IN ('admin', 'super_admin')")->fetchColumn()
    : 0;
$pendingPwdRequests = (int) $pdo->query("SELECT COUNT(*) FROM password_change_requests WHERE LOWER(status) = 'pending'")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard | SAFILINK</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .dash-shell { max-width: 1120px; margin: 32px auto; padding: 0 20px 60px; }
        .dash-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 28px; }
        .dash-nav { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .dash-nav a { text-decoration: none; font-weight: 600; color: #0f172a; padding: 8px 12px; border-radius: 8px; background: #f1f5f9; font-size: 14px; }
        .dash-nav a.signout { background: #fee2e2; color: #991b1b; }
        .center-hub-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 42px 24px; text-align: center; box-shadow: 0 6px 24px rgba(15,23,42,0.05); }
        .center-hub-buttons { display: flex; justify-content: center; align-items: center; flex-wrap: wrap; gap: 16px; margin-top: 24px; }
        .hub-btn { display: inline-flex; flex-direction: column; align-items: center; justify-content: center; min-width: 210px; padding: 18px 26px; border-radius: 12px; text-decoration: none; font-weight: 700; transition: transform 0.15s ease, box-shadow 0.15s ease; }
        .hub-btn:hover { transform: translateY(-2px); box-shadow: 0 10px 20px rgba(31,58,96,0.12); }
        .hub-btn-users { background: #1f3a60; color: #ffffff; }
        .hub-btn-bookings { background: #0f766e; color: #ffffff; }
        .hub-btn-config { background: #334155; color: #ffffff; }
        .hub-btn-pwd { background: #92400e; color: #ffffff; }
        .hub-btn small { font-size: 12px; font-weight: 500; opacity: 0.9; margin-top: 4px; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="dash-shell">
    <div class="dash-top">
        <div>
            <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">
                SAFILINK Administration · <?php echo $isSuperAdmin ? 'Super Admin' : 'Normal Admin'; ?>
            </p>
            <h1 style="margin: 4px 0 0; font-size: 26px;">Admin Dashboard</h1>
        </div>
        <nav class="dash-nav" aria-label="Admin navigation">
            <a href="index.php">Home</a>
            <a href="find-cleaner.php">Find a Cleaner</a>
            <a href="all-cleaners.php">All Professionals</a>
            <a href="booking.php">Book a Service</a>
            <?php echo safilink_notification_nav_link($pdo, $currentUser); ?>
            <a href="logout.php" class="signout">Sign Out</a>
        </nav>
    </div>

    <div class="center-hub-card">
        <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.06em;">
            Management Console
        </p>
        <h2 style="margin: 6px 0 0; font-size: 24px;">Choose a Section to Manage</h2>
        <p style="margin: 8px auto 0; max-width: 580px; font-size: 14px; color: #475569;">
            Select <strong>Users</strong> to view and edit platform accounts, <strong>Bookings</strong> to review and update booking statuses, or <strong>Password Requests</strong> to approve or decline password resets.
            <?php if ($isSuperAdmin): ?>
                Use <strong>Admin Configurations</strong> to manage admin and super admin accounts.
            <?php endif; ?>
        </p>

        <div class="center-hub-buttons">
            <a href="admin-users.php" class="hub-btn hub-btn-users">
                <span>Users</span>
                <small><?php echo $totalUsersCount; ?> accounts</small>
            </a>

            <a href="admin-bookings.php" class="hub-btn hub-btn-bookings">
                <span>Bookings</span>
                <small><?php echo $totalBookingsCount; ?> total bookings</small>
            </a>

            <a href="admin-password-requests.php" class="hub-btn hub-btn-pwd">
                <span>Password Requests</span>
                <small><?php echo $pendingPwdRequests; ?> pending</small>
            </a>

            <?php if ($isSuperAdmin): ?>
                <a href="admin-configurations.php" class="hub-btn hub-btn-config">
                    <span>Admin Configurations</span>
                    <small><?php echo $totalAdminsCount; ?> admin accounts</small>
                </a>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>