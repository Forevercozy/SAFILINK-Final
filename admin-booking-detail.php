<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if (!$currentUser) {
    header('Location: login.php?redirect=' . urlencode('admin-bookings.php'));
    exit;
}

$currentRole = strtolower(trim((string) ($currentUser['role'] ?? '')));
$isAnyAdmin = ($currentRole === 'super_admin' || $currentRole === 'admin');

if (!$isAnyAdmin) {
    header('Location: ' . safilink_dashboard_url($currentRole));
    exit;
}

$bookingId = (int) ($_GET['id'] ?? $_POST['booking_id'] ?? 0);
$feedback = '';
$errorMsg = '';

$stmt = $pdo->prepare("
    SELECT
        b.*,
        cu.id AS cleaner_user_exists_id,
        COALESCE(NULLIF(TRIM(cp.display_name), ''), cu.name, 'Cleaner') AS cleaner_name,
        cust_u.id AS customer_user_exists_id
    FROM bookings b
    LEFT JOIN users cu ON cu.id = b.cleaner_user_id
    LEFT JOIN cleaner_profiles cp ON cp.user_id = cu.id
    LEFT JOIN users cust_u ON cust_u.id = b.customer_user_id
    WHERE b.id = :id
    LIMIT 1
");
$stmt->execute([':id' => $bookingId]);
$booking = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$booking) {
    header('Location: admin-bookings.php');
    exit;
}

$currentStatus = strtolower(trim((string) ($booking['status'] ?? 'pending')));
$cleanerId = (int) ($booking['cleaner_user_id'] ?? 0);
$customerId = (int) ($booking['customer_user_id'] ?? 0);

$cleanerMissing = ($cleanerId > 0 && empty($booking['cleaner_user_exists_id']));
$customerMissing = ($customerId > 0 && empty($booking['customer_user_exists_id']));

$missingPartyMessage = '';
if ($cleanerMissing) {
    $missingPartyMessage = 'cleaner dosent exist anymore';
} elseif ($customerMissing) {
    $missingPartyMessage = 'customer dosent exist anymore';
}

$isPendingOrDeclined = in_array($currentStatus, ['pending', 'declined'], true);
$isLockedByDeletedParty = ($isPendingOrDeclined && $missingPartyMessage !== '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['booking_action'])) {
    $action = strtolower(trim((string) ($_POST['booking_action'] ?? '')));

    if ($isLockedByDeletedParty) {
        $errorMsg = $missingPartyMessage;
    } elseif ($currentStatus === 'approved') {
        $errorMsg = 'This booking has already been approved and cannot be modified, approved, or declined.';
    } elseif ($action === 'save_pending') {
        if ($currentStatus !== 'pending') {
            $errorMsg = 'Only bookings pending approval can have their schedule or details altered.';
        } else {
            $newDate = trim((string) ($_POST['preferred_date'] ?? ''));
            $newTime = trim((string) ($_POST['preferred_time'] ?? ''));
            $newLocation = trim((string) ($_POST['location'] ?? ''));
            $newNotes = trim((string) ($_POST['notes'] ?? ''));
            $newTotal = max(0, (float) ($_POST['estimated_total'] ?? $booking['estimated_total'] ?? 0));

            $upd = $pdo->prepare("
                UPDATE bookings
                SET preferred_date = :pdate,
                    preferred_time = :ptime,
                    location = :loc,
                    notes = :notes,
                    estimated_total = :tot
                WHERE id = :id
            ");
            $upd->execute([
                ':pdate' => $newDate !== '' ? $newDate : null,
                ':ptime' => $newTime !== '' ? $newTime : null,
                ':loc'   => $newLocation,
                ':notes' => $newNotes !== '' ? $newNotes : null,
                ':tot'   => $newTotal,
                ':id'    => $bookingId,
            ]);
            $feedback = 'Pending booking details updated.';
        }
    } elseif (in_array($action, ['approved', 'declined'], true)) {
        $pdo->prepare('UPDATE bookings SET status = :st WHERE id = :id')
            ->execute([':st' => $action, ':id' => $bookingId]);
        $feedback = 'Booking status updated to ' . $action . '.';
    }

    $stmt->execute([':id' => $bookingId]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC);
    $currentStatus = strtolower(trim((string) ($booking['status'] ?? 'pending')));
    $cleanerMissing = ($cleanerId > 0 && empty($booking['cleaner_user_exists_id']));
    $customerMissing = ($customerId > 0 && empty($booking['customer_user_exists_id']));
    $missingPartyMessage = $cleanerMissing
        ? 'cleaner dosent exist anymore'
        : ($customerMissing ? 'customer dosent exist anymore' : '');
    $isPendingOrDeclined = in_array($currentStatus, ['pending', 'declined'], true);
    $isLockedByDeletedParty = ($isPendingOrDeclined && $missingPartyMessage !== '');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Booking #<?php echo $bookingId; ?> Details | SAFILINK Admin</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .dash-shell { max-width: 960px; margin: 32px auto; padding: 0 20px 60px; }
        .dash-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 20px; }
        .dash-nav { display: flex; gap: 10px; flex-wrap: wrap; }
        .dash-nav a { text-decoration: none; font-weight: 600; color: #0f172a; padding: 8px 12px; border-radius: 8px; background: #f1f5f9; font-size: 14px; }
        .dash-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 22px; margin-bottom: 20px; box-shadow: 0 4px 16px rgba(15,23,42,0.04); }
        .alert-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-weight: 600; }
        .alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-weight: 600; }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        @media (max-width: 640px) { .form-grid { grid-template-columns: 1fr; } }
        .field { margin-bottom: 12px; }
        .field label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 5px; }
        .field input, .field textarea { width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box; font-family: inherit; }
        .btn-save { background: #1f3a60; color: #fff; border: none; padding: 10px 18px; border-radius: 8px; font-weight: 700; cursor: pointer; }
        .btn-ok { background: #047857; color: #fff; border: none; padding: 9px 16px; border-radius: 8px; font-weight: 700; cursor: pointer; }
        .btn-warn { background: #b91c1c; color: #fff; border: none; padding: 9px 16px; border-radius: 8px; font-weight: 700; cursor: pointer; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="dash-shell">
    <div class="dash-top">
        <div>
            <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">Booking Record · <?php echo htmlspecialchars(strtoupper($currentStatus)); ?></p>
            <h1 style="margin: 4px 0 0; font-size: 26px;">Booking #<?php echo $bookingId; ?></h1>
        </div>
        <nav class="dash-nav">
            <a href="admin-bookings.php">← Back to Bookings</a>
            <a href="admin-users.php">Users</a>
            <a href="admin-dashboard.php">Dashboard</a>
        </nav>
    </div>

    <?php if ($isLockedByDeletedParty): ?>
        <div class="alert-err"><?php echo htmlspecialchars($missingPartyMessage); ?></div>
    <?php endif; ?>

    <?php if ($feedback !== ''): ?><div class="alert-ok"><?php echo htmlspecialchars($feedback); ?></div><?php endif; ?>
    <?php if ($errorMsg !== ''): ?><div class="alert-err"><?php echo htmlspecialchars($errorMsg); ?></div><?php endif; ?>

    <div class="dash-card">
        <p style="margin: 0 0 8px;">
            <strong>Customer:</strong> <?php echo htmlspecialchars((string) ($booking['customer_name'] ?? '')); ?>
            (<?php echo htmlspecialchars((string) ($booking['customer_phone'] ?? '')); ?> · <?php echo htmlspecialchars((string) ($booking['customer_email'] ?? '')); ?>)
            <?php if ($customerMissing): ?>
                <span style="color: #991b1b; font-weight: 700;">— customer dosent exist anymore</span>
            <?php endif; ?>
        </p>
        <p style="margin: 0 0 8px;">
            <strong>Cleaner:</strong> <?php echo htmlspecialchars((string) ($booking['cleaner_name'] ?? '')); ?>
            <?php if ($cleanerMissing): ?>
                <span style="color: #991b1b; font-weight: 700;">— cleaner dosent exist anymore</span>
            <?php endif; ?>
        </p>
        <p style="margin: 0 0 8px;"><strong>Service:</strong> <?php echo htmlspecialchars((string) ($booking['service_slug'] ?? '')); ?></p>
        <p style="margin: 0;"><strong>Status:</strong> <?php echo htmlspecialchars(ucfirst($currentStatus)); ?></p>
    </div>

    <div class="dash-card">
        <h2 style="margin: 0 0 12px; font-size: 19px;">
            <?php echo ($currentStatus === 'pending' && !$isLockedByDeletedParty) ? 'Alter Pending Booking Details' : 'Booking Schedule & Details'; ?>
        </h2>

        <?php
        $canEditInputs = ($currentStatus === 'pending' && !$isLockedByDeletedParty);
        ?>

        <form method="POST" action="admin-booking-detail.php?id=<?php echo $bookingId; ?>">
            <input type="hidden" name="booking_id" value="<?php echo $bookingId; ?>">
            <div class="form-grid">
                <div class="field">
                    <label for="preferred_date">Preferred Date</label>
                    <input type="date" id="preferred_date" name="preferred_date" value="<?php echo htmlspecialchars((string) ($booking['preferred_date'] ?? '')); ?>" <?php echo !$canEditInputs ? 'readonly' : ''; ?>>
                </div>
                <div class="field">
                    <label for="preferred_time">Preferred Time</label>
                    <input type="text" id="preferred_time" name="preferred_time" value="<?php echo htmlspecialchars((string) ($booking['preferred_time'] ?? '')); ?>" placeholder="e.g. 10:00" <?php echo !$canEditInputs ? 'readonly' : ''; ?>>
                </div>
                <div class="field">
                    <label for="location">Location</label>
                    <input type="text" id="location" name="location" value="<?php echo htmlspecialchars((string) ($booking['location'] ?? '')); ?>" <?php echo !$canEditInputs ? 'readonly' : ''; ?>>
                </div>
                <div class="field">
                    <label for="estimated_total">Estimated Total (KSh)</label>
                    <input type="number" id="estimated_total" name="estimated_total" step="50" min="0" value="<?php echo htmlspecialchars((string) ($booking['estimated_total'] ?? 0)); ?>" <?php echo !$canEditInputs ? 'readonly' : ''; ?>>
                </div>
            </div>
            <div class="field">
                <label for="notes">Notes</label>
                <textarea id="notes" name="notes" rows="3" <?php echo !$canEditInputs ? 'readonly' : ''; ?>><?php echo htmlspecialchars((string) ($booking['notes'] ?? '')); ?></textarea>
            </div>

            <?php if ($isLockedByDeletedParty): ?>
                <p style="margin: 12px 0 0; font-size: 13px; font-weight: 700; color: #991b1b;">
                    <?php echo htmlspecialchars($missingPartyMessage); ?> — editing is disabled for this transaction.
                </p>
            <?php elseif ($currentStatus === 'approved'): ?>
                <p style="margin: 12px 0 0; font-size: 13px; font-weight: 600; color: #065f46;">
                    This booking is already approved. Approve and Decline actions are locked.
                </p>
            <?php else: ?>
                <div style="display: flex; gap: 10px; flex-wrap: wrap; margin-top: 12px;">
                    <?php if ($currentStatus === 'pending'): ?>
                        <button type="submit" name="booking_action" value="save_pending" class="btn-save">Save Altered Details</button>
                    <?php endif; ?>
                    <button type="submit" name="booking_action" value="approved" class="btn-ok">Approve Booking</button>
                    <button type="submit" name="booking_action" value="declined" class="btn-warn">Decline Booking</button>
                </div>
            <?php endif; ?>
        </form>
    </div>
</div>
</body>
</html>