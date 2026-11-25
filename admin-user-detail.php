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

$adminUserId = (int) $currentUser['id'];
$targetUserId = (int) ($_GET['id'] ?? $_POST['target_user_id'] ?? 0);
$hintedRole = strtolower(trim((string) ($_GET['role'] ?? $_POST['hinted_role'] ?? '')));
if (!in_array($hintedRole, ['cleaner', 'customer'], true)) {
    $hintedRole = '';
}

$feedback = '';
$errorMsg = '';

function safilink_ud_table_exists(PDO $pdo, string $tableName): bool
{
    $stmt = $pdo->prepare('
        SELECT COUNT(*)
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name = :table_name
    ');
    $stmt->execute([':table_name' => $tableName]);
    return (int) $stmt->fetchColumn() > 0;
}

function safilink_ud_column_exists(PDO $pdo, string $tableName, string $columnName): bool
{
    $stmt = $pdo->prepare('
        SELECT COUNT(*)
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = :table_name
          AND column_name = :column_name
    ');
    $stmt->execute([
        ':table_name'  => $tableName,
        ':column_name' => $columnName,
    ]);
    return (int) $stmt->fetchColumn() > 0;
}

function safilink_ud_delete_completely(PDO $pdo, int $uid): void
{
    $pdo->beginTransaction();
    try {
        if (safilink_ud_table_exists($pdo, 'cleaner_profiles')) {
            $cpStmt = $pdo->prepare('SELECT id, profile_photo FROM cleaner_profiles WHERE user_id = :uid');
            $cpStmt->execute([':uid' => $uid]);
            foreach ($cpStmt->fetchAll(PDO::FETCH_ASSOC) as $cp) {
                $pid = (int) ($cp['id'] ?? 0);
                if ($pid > 0 && safilink_ud_table_exists($pdo, 'cleaner_services')) {
                    $pdo->prepare('DELETE FROM cleaner_services WHERE cleaner_profile_id = :pid')->execute([':pid' => $pid]);
                }
                $photo = trim((string) ($cp['profile_photo'] ?? ''));
                if ($photo !== '' && str_starts_with($photo, 'uploads/') && is_file(__DIR__ . '/' . ltrim($photo, '/'))) {
                    @unlink(__DIR__ . '/' . ltrim($photo, '/'));
                }
            }
            $pdo->prepare('DELETE FROM cleaner_profiles WHERE user_id = :uid')->execute([':uid' => $uid]);
        }

        if (safilink_ud_table_exists($pdo, 'customer_profiles')) {
            $custStmt = $pdo->prepare('SELECT profile_photo FROM customer_profiles WHERE user_id = :uid');
            $custStmt->execute([':uid' => $uid]);
            foreach ($custStmt->fetchAll(PDO::FETCH_ASSOC) as $cust) {
                $photo = trim((string) ($cust['profile_photo'] ?? ''));
                if ($photo !== '' && str_starts_with($photo, 'uploads/') && is_file(__DIR__ . '/' . ltrim($photo, '/'))) {
                    @unlink(__DIR__ . '/' . ltrim($photo, '/'));
                }
            }
            $pdo->prepare('DELETE FROM customer_profiles WHERE user_id = :uid')->execute([':uid' => $uid]);
        }

        if (safilink_ud_table_exists($pdo, 'cleaner_reviews')) {
            $pdo->prepare('DELETE FROM cleaner_reviews WHERE customer_user_id = :uid1 OR cleaner_user_id = :uid2')
                ->execute([':uid1' => $uid, ':uid2' => $uid]);
        }

        if (safilink_ud_table_exists($pdo, 'customer_reviews')) {
            $pdo->prepare('DELETE FROM customer_reviews WHERE customer_user_id = :uid1 OR cleaner_user_id = :uid2')
                ->execute([':uid1' => $uid, ':uid2' => $uid]);
        }

        $pdo->prepare('DELETE FROM users WHERE id = :uid')->execute([':uid' => $uid]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

$uStmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
$uStmt->execute([':id' => $targetUserId]);
$targetUser = $uStmt->fetch(PDO::FETCH_ASSOC);
$userExists = ($targetUser !== false && $targetUser !== null);

$inferredDeletedRole = $hintedRole;
if (!$userExists && $targetUserId > 0) {
    if ($inferredDeletedRole === '' && safilink_ud_table_exists($pdo, 'bookings')) {
        $asCleanerStmt = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE cleaner_user_id = :uid');
        $asCleanerStmt->execute([':uid' => $targetUserId]);
        $asCustStmt = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE customer_user_id = :uid');
        $asCustStmt->execute([':uid' => $targetUserId]);

        $cCount = (int) $asCleanerStmt->fetchColumn();
        $uCount = (int) $asCustStmt->fetchColumn();
        if ($cCount > 0 && $uCount === 0) {
            $inferredDeletedRole = 'cleaner';
        } elseif ($uCount > 0 && $cCount === 0) {
            $inferredDeletedRole = 'customer';
        }
    }
    if ($inferredDeletedRole === '') {
        $inferredDeletedRole = 'customer';
    }
}

$deletedEntityMessage = $inferredDeletedRole === 'cleaner'
    ? 'cleaner dosent exist anymore'
    : 'customer dosent exist anymore';

if (!$userExists && $targetUserId <= 0) {
    header('Location: admin-users.php');
    exit;
}

$targetRole = $userExists
    ? strtolower(trim((string) ($targetUser['role'] ?? 'customer')))
    : $inferredDeletedRole;

$targetIsAdmin = $userExists && in_array($targetRole, ['admin', 'super_admin'], true);

if ($targetIsAdmin && !$isSuperAdmin && (int) $targetUser['id'] !== $adminUserId) {
    header('Location: admin-users.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['user_action'])) {
    if (!$userExists) {
        $errorMsg = $deletedEntityMessage;
    } else {
        $action = strtolower(trim((string) ($_POST['user_action'] ?? '')));

        if ($action === 'update_user') {
            $newName = trim((string) ($_POST['name'] ?? ''));
            $newEmail = strtolower(trim((string) ($_POST['email'] ?? '')));
            $newRole = strtolower(trim((string) ($_POST['role'] ?? $targetRole)));
            $newBlocked = isset($_POST['is_blocked']) ? 1 : 0;
            $newPassword = (string) ($_POST['new_password'] ?? '');

            $allowedRoles = $isSuperAdmin ? ['customer', 'cleaner', 'admin', 'super_admin'] : ['customer', 'cleaner'];
            if ($newName === '' || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                $errorMsg = 'Please provide a valid name and email address.';
            } elseif (!in_array($newRole, $allowedRoles, true)) {
                $errorMsg = 'Permission denied for selected role.';
            } elseif ($targetUserId === $adminUserId && $newBlocked === 1) {
                $errorMsg = 'You cannot block your own account.';
            } elseif ($newPassword !== '' && !$isSuperAdmin) {
                $errorMsg = 'Only a Super Admin can reset passwords here.';
            } elseif ($newPassword !== '' && strlen($newPassword) < 6) {
                $errorMsg = 'New password must be at least 6 characters.';
            } else {
                if ($newPassword !== '' && $isSuperAdmin) {
                    $pdo->prepare('UPDATE users SET name = :name, email = :email, role = :role, is_blocked = :blocked, password = :pass WHERE id = :id')
                        ->execute([
                            ':name'    => $newName,
                            ':email'   => $newEmail,
                            ':role'    => $newRole,
                            ':blocked' => $newBlocked,
                            ':pass'    => password_hash($newPassword, PASSWORD_BCRYPT),
                            ':id'      => $targetUserId,
                        ]);
                } else {
                    $pdo->prepare('UPDATE users SET name = :name, email = :email, role = :role, is_blocked = :blocked WHERE id = :id')
                        ->execute([
                            ':name'    => $newName,
                            ':email'   => $newEmail,
                            ':role'    => $newRole,
                            ':blocked' => $newBlocked,
                            ':id'      => $targetUserId,
                        ]);
                }

                if ($targetUserId === $adminUserId) {
                    $_SESSION['name'] = $newName;
                    $_SESSION['email'] = $newEmail;
                    $_SESSION['role'] = $newRole;
                }
                $feedback = 'User details updated successfully.';
            }
        } elseif ($action === 'delete_user') {
            if ($targetUserId === $adminUserId) {
                $errorMsg = 'You cannot delete your own currently logged-in account.';
            } elseif ($targetRole === 'super_admin') {
                $errorMsg = 'Super Admin accounts cannot be deleted.';
            } elseif ($targetRole === 'admin' && !$isSuperAdmin) {
                $errorMsg = 'Only a Super Admin can delete an Admin account.';
            } else {
                safilink_ud_delete_completely($pdo, $targetUserId);
                header('Location: admin-users.php');
                exit;
            }
        }

        $uStmt->execute([':id' => $targetUserId]);
        $targetUser = $uStmt->fetch(PDO::FETCH_ASSOC);
        $userExists = ($targetUser !== false && $targetUser !== null);
        if ($userExists) {
            $targetRole = strtolower(trim((string) ($targetUser['role'] ?? 'customer')));
            $targetIsAdmin = in_array($targetRole, ['admin', 'super_admin'], true);
        }
    }
}

$createdAtRaw = $userExists ? trim((string) ($targetUser['created_at'] ?? '')) : '';
$createdAtFormatted = $createdAtRaw !== ''
    ? date('M j, Y · g:i A', strtotime($createdAtRaw))
    : 'Not recorded';

$cleanerProfile = null;
$cleanerOfferedJobs = [];
$customerProfile = null;

if ($userExists && safilink_ud_table_exists($pdo, 'cleaner_profiles')) {
    $cpQ = $pdo->prepare('SELECT * FROM cleaner_profiles WHERE user_id = :uid LIMIT 1');
    $cpQ->execute([':uid' => $targetUserId]);
    $cleanerProfile = $cpQ->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($cleanerProfile && safilink_ud_table_exists($pdo, 'cleaner_services') && safilink_ud_table_exists($pdo, 'cleaning_services')) {
        $customRateExpr = safilink_ud_column_exists($pdo, 'cleaner_services', 'custom_rate')
            ? 'COALESCE(cs.custom_rate, s.default_rate, cp.hourly_rate, 0)'
            : (safilink_ud_column_exists($pdo, 'cleaner_services', 'rate')
                ? 'COALESCE(cs.rate, s.default_rate, cp.hourly_rate, 0)'
                : 'COALESCE(s.default_rate, cp.hourly_rate, 0)');

        $jobsStmt = $pdo->prepare("
            SELECT
                s.id,
                s.name,
                s.slug,
                s.default_rate,
                {$customRateExpr} AS effective_rate
            FROM cleaner_services cs
            INNER JOIN cleaning_services s ON s.id = cs.service_id
            INNER JOIN cleaner_profiles cp ON cp.id = cs.cleaner_profile_id
            WHERE cs.cleaner_profile_id = :pid
            ORDER BY s.id ASC
        ");
        $jobsStmt->execute([':pid' => (int) $cleanerProfile['id']]);
        $cleanerOfferedJobs = $jobsStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if ($userExists && safilink_ud_table_exists($pdo, 'customer_profiles')) {
    $custQ = $pdo->prepare('SELECT * FROM customer_profiles WHERE user_id = :uid LIMIT 1');
    $custQ->execute([':uid' => $targetUserId]);
    $customerProfile = $custQ->fetch(PDO::FETCH_ASSOC) ?: null;
}

$allUserBookings = [];
if (safilink_ud_table_exists($pdo, 'bookings')) {
    $bQ = $pdo->prepare('
        SELECT *
        FROM bookings
        WHERE customer_user_id = :uid1 OR cleaner_user_id = :uid2
        ORDER BY id DESC
    ');
    $bQ->execute([':uid1' => $targetUserId, ':uid2' => $targetUserId]);
    $allUserBookings = $bQ->fetchAll(PDO::FETCH_ASSOC);
}

$pendingBookings = [];
$approvedBookings = [];
$historicBookings = [];

foreach ($allUserBookings as $bk) {
    $st = strtolower(trim((string) ($bk['status'] ?? 'pending')));
    if ($st === 'pending') {
        $pendingBookings[] = $bk;
    } elseif ($st === 'approved') {
        $approvedBookings[] = $bk;
        $historicBookings[] = $bk;
    } else {
        $historicBookings[] = $bk;
    }
}

$reviewsList = [];
$avgRating = 0.0;
if (safilink_ud_table_exists($pdo, 'cleaner_reviews')) {
    $rQ = $pdo->prepare('
        SELECT r.*, COALESCE(u.name, "Customer") AS reviewer_name
        FROM cleaner_reviews r
        LEFT JOIN users u ON u.id = r.customer_user_id
        WHERE r.cleaner_user_id = :cid
        ORDER BY r.id DESC
    ');
    $rQ->execute([':cid' => $targetUserId]);
    $reviewsList = $rQ->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($reviewsList)) {
        $sum = array_sum(array_map(fn($item) => (int) ($item['rating'] ?? 0), $reviewsList));
        $avgRating = $sum / count($reviewsList);
    }
}

$custReviewsList = [];
$custAvgRating = 0.0;
if (safilink_ud_table_exists($pdo, 'customer_reviews')) {
    $crQ = $pdo->prepare('
        SELECT cr.*, COALESCE(NULLIF(TRIM(cp.display_name), ""), u.name, "Cleaner") AS cleaner_reviewer
        FROM customer_reviews cr
        LEFT JOIN users u ON u.id = cr.cleaner_user_id
        LEFT JOIN cleaner_profiles cp ON cp.user_id = u.id
        WHERE cr.customer_user_id = :uid
        ORDER BY cr.id DESC
    ');
    $crQ->execute([':uid' => $targetUserId]);
    $custReviewsList = $crQ->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($custReviewsList)) {
        $cSum = array_sum(array_map(fn($item) => (int) ($item['rating'] ?? 0), $custReviewsList));
        $custAvgRating = $cSum / count($custReviewsList);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Details | SAFILINK Admin</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .dash-shell { max-width: 1120px; margin: 32px auto; padding: 0 20px 60px; }
        .dash-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 20px; }
        .dash-nav { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .dash-nav a { text-decoration: none; font-weight: 600; color: #0f172a; padding: 8px 12px; border-radius: 8px; background: #f1f5f9; font-size: 14px; }
        .dash-nav a.signout { background: #fee2e2; color: #991b1b; }
        .dash-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 22px; margin-bottom: 22px; box-shadow: 0 4px 16px rgba(15,23,42,0.04); }
        .alert-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-weight: 600; }
        .alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-weight: 600; }
        .info-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-bottom: 16px; }
        @media (max-width: 780px) { .info-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 520px) { .info-grid { grid-template-columns: 1fr; } }
        .info-item { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 10px 12px; }
        .info-item span { display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #64748b; margin-bottom: 3px; }
        .info-item strong { font-size: 14px; color: #0f172a; word-break: break-word; }
        .pfp-thumb { width: 68px; height: 68px; border-radius: 50%; object-fit: cover; border: 2px solid #cbd5e1; margin-bottom: 14px; }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        @media (max-width: 640px) { .form-grid { grid-template-columns: 1fr; } }
        .field label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 5px; }
        .field input, .field select { width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box; }
        .btn-save { background: #1f3a60; color: #fff; border: none; padding: 10px 18px; border-radius: 8px; font-weight: 700; cursor: pointer; }
        .btn-del { background: #dc2626; color: #fff; border: none; padding: 10px 18px; border-radius: 8px; font-weight: 700; cursor: pointer; }
        .data-table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 14px; }
        .data-table th, .data-table td { text-align: left; padding: 10px; border-bottom: 1px solid #e2e8f0; }
        .data-table th { font-size: 12px; text-transform: uppercase; color: #64748b; }
        .bk-link { font-weight: 700; color: #1f3a60; text-decoration: none; }
        .bk-link:hover { text-decoration: underline; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="dash-shell">
    <div class="dash-top">
        <div>
            <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">User Profile &amp; Records</p>
            <h1 style="margin: 4px 0 0; font-size: 26px;">
                <?php echo $userExists ? htmlspecialchars((string) $targetUser['name']) : 'Deleted ' . htmlspecialchars(ucfirst($targetRole)); ?> (#<?php echo $targetUserId; ?>)
            </h1>
        </div>
        <nav class="dash-nav">
            <a href="admin-users.php">← Back to Users</a>
            <a href="admin-bookings.php">Bookings</a>
            <a href="admin-dashboard.php">Dashboard</a>
            <?php echo safilink_notification_nav_link($pdo, $currentUser); ?>
            <a href="logout.php" class="signout">Sign Out</a>
        </nav>
    </div>

    <?php if (!$userExists): ?>
        <div class="alert-err"><?php echo htmlspecialchars($deletedEntityMessage); ?></div>
    <?php endif; ?>

    <?php if ($feedback !== ''): ?><div class="alert-ok"><?php echo htmlspecialchars($feedback); ?></div><?php endif; ?>
    <?php if ($errorMsg !== ''): ?><div class="alert-err"><?php echo htmlspecialchars($errorMsg); ?></div><?php endif; ?>

    <?php if ($userExists): ?>
        <div class="dash-card">
            <h2 style="margin: 0 0 14px; font-size: 19px;">Complete Account Information</h2>

            <?php
            $photoSrc = '';
            if ($cleanerProfile && !empty($cleanerProfile['profile_photo'])) {
                $photoSrc = trim((string) $cleanerProfile['profile_photo']);
            } elseif ($customerProfile && !empty($customerProfile['profile_photo'])) {
                $photoSrc = trim((string) $customerProfile['profile_photo']);
            }
            ?>
            <?php if ($photoSrc !== ''): ?>
                <img src="<?php echo htmlspecialchars($photoSrc); ?>" alt="Profile photo" class="pfp-thumb" onerror="this.style.display='none';">
            <?php endif; ?>

            <div class="info-grid">
                <div class="info-item">
                    <span>User ID</span>
                    <strong>#<?php echo $targetUserId; ?></strong>
                </div>
                <div class="info-item">
                    <span>Account Name</span>
                    <strong><?php echo htmlspecialchars((string) $targetUser['name']); ?></strong>
                </div>
                <div class="info-item">
                    <span>Email Address</span>
                    <strong><?php echo htmlspecialchars((string) $targetUser['email']); ?></strong>
                </div>
                <div class="info-item">
                    <span>Account Role</span>
                    <strong><?php echo htmlspecialchars((string) $targetUser['role']); ?></strong>
                </div>
                <div class="info-item">
                    <span>Account Status</span>
                    <strong><?php echo ((int) ($targetUser['is_blocked'] ?? 0) === 1) ? 'Blocked' : 'Active'; ?></strong>
                </div>
                <div class="info-item">
                    <span>Account Created (Date &amp; Time)</span>
                    <strong><?php echo htmlspecialchars($createdAtFormatted); ?></strong>
                </div>

                <?php if ($cleanerProfile): ?>
                    <div class="info-item">
                        <span>Cleaner Profile ID</span>
                        <strong>#<?php echo (int) $cleanerProfile['id']; ?></strong>
                    </div>
                    <div class="info-item">
                        <span>Display Name</span>
                        <strong><?php echo htmlspecialchars((string) ($cleanerProfile['display_name'] ?: $targetUser['name'])); ?></strong>
                    </div>
                    <div class="info-item">
                        <span>Primary Phone</span>
                        <strong><?php echo htmlspecialchars((string) ($cleanerProfile['phone_primary'] ?: 'Not provided')); ?></strong>
                    </div>
                    <div class="info-item">
                        <span>Secondary Phone</span>
                        <strong><?php echo htmlspecialchars((string) ($cleanerProfile['phone_secondary'] ?: 'Not provided')); ?></strong>
                    </div>
                    <div class="info-item">
                        <span>Location</span>
                        <strong><?php echo htmlspecialchars((string) ($cleanerProfile['location'] ?: 'Not specified')); ?></strong>
                    </div>
                    <div class="info-item">
                        <span>Base Hourly Rate</span>
                        <strong>KSh <?php echo number_format((float) ($cleanerProfile['hourly_rate'] ?? 0), 2); ?> / hr</strong>
                    </div>
                    <div class="info-item">
                        <span>Availability Status</span>
                        <strong><?php echo htmlspecialchars(ucfirst((string) ($cleanerProfile['availability_status'] ?? 'available'))); ?></strong>
                    </div>
                    <div class="info-item">
                        <span>Profile Completed</span>
                        <strong><?php echo ((int) ($cleanerProfile['profile_completed'] ?? 0) === 1) ? 'Yes' : 'No'; ?></strong>
                    </div>
                    <div class="info-item" style="grid-column: 1 / -1;">
                        <span>Bio / Summary</span>
                        <strong><?php echo htmlspecialchars((string) ($cleanerProfile['bio'] ?: 'No bio provided')); ?></strong>
                    </div>
                <?php endif; ?>

                <?php if ($customerProfile): ?>
                    <div class="info-item">
                        <span>Customer Profile ID</span>
                        <strong>#<?php echo (int) $customerProfile['id']; ?></strong>
                    </div>
                    <div class="info-item">
                        <span>Full Name</span>
                        <strong><?php echo htmlspecialchars((string) ($customerProfile['full_name'] ?: $targetUser['name'])); ?></strong>
                    </div>
                    <div class="info-item">
                        <span>Profile Email</span>
                        <strong><?php echo htmlspecialchars((string) ($customerProfile['email'] ?: $targetUser['email'])); ?></strong>
                    </div>
                    <div class="info-item">
                        <span>Primary Phone</span>
                        <strong><?php echo htmlspecialchars((string) ($customerProfile['phone_primary'] ?: 'Not provided')); ?></strong>
                    </div>
                    <div class="info-item">
                        <span>Secondary Phone</span>
                        <strong><?php echo htmlspecialchars((string) ($customerProfile['phone_secondary'] ?: 'Not provided')); ?></strong>
                    </div>
                    <div class="info-item">
                        <span>Location</span>
                        <strong><?php echo htmlspecialchars((string) ($customerProfile['location'] ?: 'Not specified')); ?></strong>
                    </div>
                    <div class="info-item">
                        <span>Profile Completed</span>
                        <strong><?php echo ((int) ($customerProfile['profile_completed'] ?? 0) === 1) ? 'Yes' : 'No'; ?></strong>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($targetRole === 'cleaner'): ?>
                <h3 style="margin: 18px 0 8px; font-size: 16px;">Jobs / Services Offered &amp; Rates</h3>
                <?php if (empty($cleanerOfferedJobs)): ?>
                    <p style="color: #64748b; font-size: 14px; margin: 0 0 16px;">
                        No specific services assigned yet (base cleaner rate: KSh <?php echo number_format((float) ($cleanerProfile['hourly_rate'] ?? 0), 0); ?> / hr).
                    </p>
                <?php else: ?>
                    <table class="data-table" style="margin-bottom: 18px;">
                        <thead>
                            <tr>
                                <th>Service / Job</th>
                                <th>Slug</th>
                                <th>Service Rate</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($cleanerOfferedJobs as $job): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars((string) $job['name']); ?></strong></td>
                                    <td><?php echo htmlspecialchars((string) $job['slug']); ?></td>
                                    <td>KSh <?php echo number_format((float) ($job['effective_rate'] ?? 0), 2); ?> / hr</td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            <?php endif; ?>

            <h3 style="margin: 18px 0 10px; font-size: 16px;">Edit Account Details</h3>
            <form method="POST" action="admin-user-detail.php?id=<?php echo $targetUserId; ?>">
                <input type="hidden" name="target_user_id" value="<?php echo $targetUserId; ?>">
                <div class="form-grid">
                    <div class="field">
                        <label for="name">Name</label>
                        <input type="text" id="name" name="name" value="<?php echo htmlspecialchars((string) $targetUser['name']); ?>" required>
                    </div>
                    <div class="field">
                        <label for="email">Email</label>
                        <input type="email" id="email" name="email" value="<?php echo htmlspecialchars((string) $targetUser['email']); ?>" required>
                    </div>
                    <div class="field">
                        <label for="role">Role</label>
                        <select id="role" name="role">
                            <option value="customer" <?php echo $targetRole === 'customer' ? 'selected' : ''; ?>>customer</option>
                            <option value="cleaner" <?php echo $targetRole === 'cleaner' ? 'selected' : ''; ?>>cleaner</option>
                            <?php if ($isSuperAdmin): ?>
                                <option value="admin" <?php echo $targetRole === 'admin' ? 'selected' : ''; ?>>admin</option>
                                <option value="super_admin" <?php echo $targetRole === 'super_admin' ? 'selected' : ''; ?>>super_admin</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <?php if ($isSuperAdmin): ?>
                        <div class="field">
                            <label for="new_password">Reset Login Password (optional, min 6 chars)</label>
                            <input type="password" id="new_password" name="new_password" minlength="6" placeholder="Leave blank to keep current">
                        </div>
                    <?php endif; ?>
                    <div class="field" style="display: flex; align-items: center; gap: 8px; padding-top: 8px;">
                        <input type="checkbox" id="is_blocked" name="is_blocked" value="1" <?php echo (int) ($targetUser['is_blocked'] ?? 0) === 1 ? 'checked' : ''; ?> style="width: auto;">
                        <label for="is_blocked" style="margin: 0;">Block Account</label>
                    </div>
                </div>

                <div style="display: flex; gap: 12px; margin-top: 16px; flex-wrap: wrap;">
                    <button type="submit" name="user_action" value="update_user" class="btn-save">Save Changes</button>
                    <button
                        type="submit"
                        name="user_action"
                        value="delete_user"
                        class="btn-del"
                        onclick="return confirm('Delete this user and all associated profiles, bookings, and reviews permanently?');"
                    >
                        Delete User Completely
                    </button>
                </div>
            </form>
        </div>
    <?php else: ?>
        <div class="dash-card">
            <p style="margin: 0; font-weight: 700; color: #991b1b;"><?php echo htmlspecialchars($deletedEntityMessage); ?></p>
            <p style="margin: 8px 0 0; font-size: 13px; color: #64748b;">No profile changes can be made because this account has been deleted.</p>
        </div>
    <?php endif; ?>

    <div class="dash-card">
        <h2 style="margin: 0 0 8px; font-size: 19px;">Pending Bookings (<?php echo count($pendingBookings); ?>)</h2>
        <?php if (empty($pendingBookings)): ?>
            <p style="color: #64748b; font-size: 14px;">No pending bookings.</p>
        <?php else: ?>
            <table class="data-table">
                <thead><tr><th>Booking ID</th><th>Service</th><th>Date</th><th>Location</th><th>Total</th></tr></thead>
                <tbody>
                    <?php foreach ($pendingBookings as $b): ?>
                        <?php $bid = (int) $b['id']; ?>
                        <tr>
                            <td><a href="admin-booking-detail.php?id=<?php echo $bid; ?>" class="bk-link">#<?php echo $bid; ?></a></td>
                            <td><?php echo htmlspecialchars((string) $b['service_slug']); ?></td>
                            <td><?php echo htmlspecialchars((string) ($b['preferred_date'] ?? '')); ?> <?php echo htmlspecialchars((string) ($b['preferred_time'] ?? '')); ?></td>
                            <td><?php echo htmlspecialchars((string) ($b['location'] ?? '')); ?></td>
                            <td>KSh <?php echo number_format((float) ($b['estimated_total'] ?? 0), 0); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <div class="dash-card">
        <h2 style="margin: 0 0 8px; font-size: 19px;">Approved Bookings (<?php echo count($approvedBookings); ?>)</h2>
        <?php if (empty($approvedBookings)): ?>
            <p style="color: #64748b; font-size: 14px;">No approved bookings.</p>
        <?php else: ?>
            <table class="data-table">
                <thead><tr><th>Booking ID</th><th>Service</th><th>Date</th><th>Location</th><th>Total</th></tr></thead>
                <tbody>
                    <?php foreach ($approvedBookings as $b): ?>
                        <?php $bid = (int) $b['id']; ?>
                        <tr>
                            <td><a href="admin-booking-detail.php?id=<?php echo $bid; ?>" class="bk-link">#<?php echo $bid; ?></a></td>
                            <td><?php echo htmlspecialchars((string) $b['service_slug']); ?></td>
                            <td><?php echo htmlspecialchars((string) ($b['preferred_date'] ?? '')); ?> <?php echo htmlspecialchars((string) ($b['preferred_time'] ?? '')); ?></td>
                            <td><?php echo htmlspecialchars((string) ($b['location'] ?? '')); ?></td>
                            <td>KSh <?php echo number_format((float) ($b['estimated_total'] ?? 0), 0); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <div class="dash-card">
        <h2 style="margin: 0 0 8px; font-size: 19px;">Historic Bookings (<?php echo count($historicBookings); ?>)</h2>
        <?php if (empty($historicBookings)): ?>
            <p style="color: #64748b; font-size: 14px;">No historic bookings.</p>
        <?php else: ?>
            <table class="data-table">
                <thead><tr><th>Booking ID</th><th>Service</th><th>Date</th><th>Location</th><th>Status</th></tr></thead>
                <tbody>
                    <?php foreach ($historicBookings as $b): ?>
                        <?php $bid = (int) $b['id']; ?>
                        <tr>
                            <td><a href="admin-booking-detail.php?id=<?php echo $bid; ?>" class="bk-link">#<?php echo $bid; ?></a></td>
                            <td><?php echo htmlspecialchars((string) $b['service_slug']); ?></td>
                            <td><?php echo htmlspecialchars((string) ($b['preferred_date'] ?? '')); ?> <?php echo htmlspecialchars((string) ($b['preferred_time'] ?? '')); ?></td>
                            <td><?php echo htmlspecialchars((string) ($b['location'] ?? '')); ?></td>
                            <td><?php echo htmlspecialchars((string) ($b['status'] ?? '')); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <?php if ($targetRole === 'cleaner'): ?>
        <div class="dash-card">
            <h2 style="margin: 0 0 8px; font-size: 19px;">
                Cleaner Reviews (<?php echo count($reviewsList); ?> · Avg: <?php echo count($reviewsList) > 0 ? number_format($avgRating, 1) . ' / 5.0' : 'N/A'; ?>)
            </h2>
            <?php if (empty($reviewsList)): ?>
                <p style="color: #64748b; font-size: 14px;">No reviews recorded for this cleaner.</p>
            <?php else: ?>
                <table class="data-table">
                    <thead><tr><th>Booking</th><th>Reviewer</th><th>Rating</th><th>Comment</th></tr></thead>
                    <tbody>
                        <?php foreach ($reviewsList as $rev): ?>
                            <?php $revBid = (int) ($rev['booking_id'] ?? 0); ?>
                            <tr>
                                <td><?php echo $revBid > 0 ? '<a href="admin-booking-detail.php?id=' . $revBid . '" class="bk-link">#' . $revBid . '</a>' : '—'; ?></td>
                                <td><?php echo htmlspecialchars((string) $rev['reviewer_name']); ?></td>
                                <td>★ <?php echo (int) ($rev['rating'] ?? 5); ?> / 5</td>
                                <td><?php echo htmlspecialchars((string) ($rev['comment'] ?? '')); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($targetRole === 'customer'): ?>
        <div class="dash-card">
            <h2 style="margin: 0 0 8px; font-size: 19px;">
                Customer Reviews (<?php echo count($custReviewsList); ?> · Avg: <?php echo count($custReviewsList) > 0 ? number_format($custAvgRating, 1) . ' / 5.0' : 'N/A'; ?>)
            </h2>
            <?php if (empty($custReviewsList)): ?>
                <p style="color: #64748b; font-size: 14px;">No reviews recorded for this customer.</p>
            <?php else: ?>
                <table class="data-table">
                    <thead><tr><th>Booking</th><th>Cleaner</th><th>Rating</th><th>Comment</th></tr></thead>
                    <tbody>
                        <?php foreach ($custReviewsList as $rev): ?>
                            <?php $revBid = (int) ($rev['booking_id'] ?? 0); ?>
                            <tr>
                                <td><?php echo $revBid > 0 ? '<a href="admin-booking-detail.php?id=' . $revBid . '" class="bk-link">#' . $revBid . '</a>' : '—'; ?></td>
                                <td><?php echo htmlspecialchars((string) $rev['cleaner_reviewer']); ?></td>
                                <td>★ <?php echo (int) ($rev['rating'] ?? 5); ?> / 5</td>
                                <td><?php echo htmlspecialchars((string) ($rev['comment'] ?? '')); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
</body>
</html>