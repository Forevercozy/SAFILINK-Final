<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if (!$currentUser) {
    header('Location: login.php?redirect=' . urlencode('admin-bookings.php'));
    exit;
}

$currentRole = strtolower(trim((string) ($currentUser['role'] ?? '')));
$isSuperAdmin = ($currentRole === 'super_admin');
$isAnyAdmin = ($currentRole === 'super_admin' || $currentRole === 'admin');

if (!$isAnyAdmin) {
    header('Location: ' . safilink_dashboard_url($currentRole));
    exit;
}

$stmt = $pdo->query("
    SELECT
        b.*,
        COALESCE(NULLIF(TRIM(cp.display_name), ''), cu.name, 'Cleaner') AS cleaner_name
    FROM bookings b
    LEFT JOIN users cu ON cu.id = b.cleaner_user_id
    LEFT JOIN cleaner_profiles cp ON cp.user_id = cu.id
    ORDER BY b.id DESC
");
$bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pending = [];
$approved = [];
$declined = [];

foreach ($bookings as $b) {
    $st = strtolower(trim((string) ($b['status'] ?? 'pending')));
    if ($st === 'approved') {
        $approved[] = $b;
    } elseif ($st === 'declined') {
        $declined[] = $b;
    } else {
        $pending[] = $b;
    }
}

function safilink_render_booking_rows(array $rows): void
{
    if (empty($rows)) {
        echo '<tr><td colspan="6" style="color: #64748b;">No bookings in this category.</td></tr>';
        return;
    }
    foreach ($rows as $b) {
        $bid = (int) $b['id'];
        echo '<tr>';
        echo '<td><a href="admin-booking-detail.php?id=' . $bid . '" class="booking-link">#' . $bid . '</a></td>';
        echo '<td>' . htmlspecialchars((string) ($b['customer_name'] ?? 'Customer')) . '</td>';
        echo '<td>' . htmlspecialchars((string) ($b['cleaner_name'] ?? 'Cleaner')) . '</td>';
        echo '<td>' . htmlspecialchars((string) ($b['service_slug'] ?? '')) . '</td>';
        echo '<td>' . htmlspecialchars((string) ($b['preferred_date'] ?? '')) . ' ' . htmlspecialchars((string) ($b['preferred_time'] ?? '')) . '</td>';
        echo '<td>KSh ' . number_format((float) ($b['estimated_total'] ?? 0), 0) . '</td>';
        echo '</tr>';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Bookings | SAFILINK Admin</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .dash-shell { max-width: 1120px; margin: 32px auto; padding: 0 20px 60px; }
        .dash-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 20px; }
        .dash-nav { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .dash-nav a { text-decoration: none; font-weight: 600; color: #0f172a; padding: 8px 12px; border-radius: 8px; background: #f1f5f9; font-size: 14px; }
        .dash-nav a.signout { background: #fee2e2; color: #991b1b; }
        .summary-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; margin-bottom: 22px; }
        @media (max-width: 680px) { .summary-grid { grid-template-columns: 1fr; } }
        .summary-box { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px; }
        .summary-box strong { display: block; font-size: 24px; margin-top: 4px; }
        .dash-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 22px; margin-bottom: 22px; box-shadow: 0 4px 16px rgba(15,23,42,0.04); }
        .data-table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 14px; }
        .data-table th, .data-table td { text-align: left; padding: 10px; border-bottom: 1px solid #e2e8f0; }
        .data-table th { font-size: 12px; text-transform: uppercase; color: #64748b; }
        .booking-link { font-weight: 700; color: #1f3a60; text-decoration: none; }
        .booking-link:hover { text-decoration: underline; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="dash-shell">
    <div class="dash-top">
        <div>
            <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">Admin · Bookings Overview</p>
            <h1 style="margin: 4px 0 0; font-size: 26px;">All Bookings</h1>
        </div>
        <nav class="dash-nav">
            <a href="admin-dashboard.php">← Dashboard</a>
            <a href="admin-users.php">Users</a>
            <?php if ($isSuperAdmin): ?><a href="admin-configurations.php">Admin Configurations</a><?php endif; ?>
            <?php echo safilink_notification_nav_link($pdo, $currentUser); ?>
            <a href="logout.php" class="signout">Sign Out</a>
        </nav>
    </div>

    <div class="summary-grid">
        <div class="summary-box">
            <span style="font-size: 12px; font-weight: 700; color: #065f46; text-transform: uppercase;">Approved Bookings</span>
            <strong><?php echo count($approved); ?></strong>
        </div>
        <div class="summary-box">
            <span style="font-size: 12px; font-weight: 700; color: #991b1b; text-transform: uppercase;">Declined Bookings</span>
            <strong><?php echo count($declined); ?></strong>
        </div>
        <div class="summary-box">
            <span style="font-size: 12px; font-weight: 700; color: #92400e; text-transform: uppercase;">Pending Bookings</span>
            <strong><?php echo count($pending); ?></strong>
        </div>
    </div>

    <div class="dash-card">
        <h2 style="margin: 0 0 8px; font-size: 19px;">Pending Bookings</h2>
        <table class="data-table">
            <thead><tr><th>Booking</th><th>Customer</th><th>Cleaner</th><th>Service</th><th>Schedule</th><th>Total</th></tr></thead>
            <tbody><?php safilink_render_booking_rows($pending); ?></tbody>
        </table>
    </div>

    <div class="dash-card">
        <h2 style="margin: 0 0 8px; font-size: 19px;">Approved Bookings</h2>
        <table class="data-table">
            <thead><tr><th>Booking</th><th>Customer</th><th>Cleaner</th><th>Service</th><th>Schedule</th><th>Total</th></tr></thead>
            <tbody><?php safilink_render_booking_rows($approved); ?></tbody>
        </table>
    </div>

    <div class="dash-card">
        <h2 style="margin: 0 0 8px; font-size: 19px;">Declined Bookings</h2>
        <table class="data-table">
            <thead><tr><th>Booking</th><th>Customer</th><th>Cleaner</th><th>Service</th><th>Schedule</th><th>Total</th></tr></thead>
            <tbody><?php safilink_render_booking_rows($declined); ?></tbody>
        </table>
    </div>
</div>
</body>
</html>