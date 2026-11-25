<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if (!$currentUser) {
    header('Location: login.php?redirect=' . urlencode('admin-configurations.php'));
    exit;
}

$currentRole = strtolower(trim((string) ($currentUser['role'] ?? '')));
if ($currentRole !== 'super_admin') {
    header('Location: admin-dashboard.php');
    exit;
}

$targetAdminId = (int) ($_GET['id'] ?? $_POST['target_admin_id'] ?? 0);
$feedback = '';
$errorMsg = '';

$stmt = $pdo->prepare("
    SELECT id, name, email, role, is_blocked
    FROM users
    WHERE id = :id
      AND LOWER(role) IN ('admin', 'super_admin')
    LIMIT 1
");
$stmt->execute([':id' => $targetAdminId]);
$targetAdmin = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$targetAdmin) {
    header('Location: admin-configurations.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_admin_details'])) {
    $newName = trim((string) ($_POST['name'] ?? ''));
    $newEmail = strtolower(trim((string) ($_POST['email'] ?? '')));
    $newRole = strtolower(trim((string) ($_POST['role'] ?? 'admin')));
    $newPass = (string) ($_POST['new_password'] ?? '');
    $newBlocked = isset($_POST['is_blocked']) ? 1 : 0;

    if (!in_array($newRole, ['admin', 'super_admin'], true)) {
        $newRole = 'admin';
    }

    if ($newName === '' || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
        $errorMsg = 'Please enter a valid name and email address.';
    } elseif ($newPass !== '' && strlen($newPass) < 6) {
        $errorMsg = 'New password must be at least 6 characters long.';
    } elseif ($targetAdminId === (int) $currentUser['id'] && $newBlocked === 1) {
        $errorMsg = 'You cannot block your own currently logged-in account.';
    } else {
        if ($newPass !== '') {
            $upd = $pdo->prepare('
                UPDATE users
                SET name = :name, email = :email, role = :role, is_blocked = :blocked, password = :pass
                WHERE id = :id
            ');
            $upd->execute([
                ':name'    => $newName,
                ':email'   => $newEmail,
                ':role'    => $newRole,
                ':blocked' => $newBlocked,
                ':pass'    => password_hash($newPass, PASSWORD_BCRYPT),
                ':id'      => $targetAdminId,
            ]);
        } else {
            $upd = $pdo->prepare('
                UPDATE users
                SET name = :name, email = :email, role = :role, is_blocked = :blocked
                WHERE id = :id
            ');
            $upd->execute([
                ':name'    => $newName,
                ':email'   => $newEmail,
                ':role'    => $newRole,
                ':blocked' => $newBlocked,
                ':id'      => $targetAdminId,
            ]);
        }

        if ($targetAdminId === (int) $currentUser['id']) {
            $_SESSION['name'] = $newName;
            $_SESSION['email'] = $newEmail;
            $_SESSION['role'] = $newRole;
        }

        $feedback = 'Admin account updated successfully.';
        $stmt->execute([':id' => $targetAdminId]);
        $targetAdmin = $stmt->fetch(PDO::FETCH_ASSOC);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Admin #<?php echo $targetAdminId; ?> | SAFILINK Super Admin</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .dash-shell { max-width: 880px; margin: 32px auto; padding: 0 20px 60px; }
        .dash-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 20px; }
        .dash-nav a { text-decoration: none; font-weight: 600; color: #0f172a; padding: 8px 12px; border-radius: 8px; background: #f1f5f9; font-size: 14px; }
        .dash-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 22px; box-shadow: 0 4px 16px rgba(15,23,42,0.04); }
        .alert-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-weight: 600; }
        .alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-weight: 600; }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        @media (max-width: 640px) { .form-grid { grid-template-columns: 1fr; } }
        .field { margin-bottom: 12px; }
        .field label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 5px; }
        .field input, .field select { width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box; }
        .btn-save { margin-top: 10px; background: #1f3a60; color: #fff; border: none; padding: 10px 18px; border-radius: 8px; font-weight: 700; cursor: pointer; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="dash-shell">
    <div class="dash-top">
        <div>
            <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">Super Admin · Admin Account Editor</p>
            <h1 style="margin: 4px 0 0; font-size: 26px;"><?php echo htmlspecialchars((string) $targetAdmin['name']); ?> (#<?php echo $targetAdminId; ?>)</h1>
        </div>
        <nav class="dash-nav">
            <a href="admin-configurations.php">← Back to Admin Configurations</a>
        </nav>
    </div>

    <?php if ($feedback !== ''): ?><div class="alert-ok"><?php echo htmlspecialchars($feedback); ?></div><?php endif; ?>
    <?php if ($errorMsg !== ''): ?><div class="alert-err"><?php echo htmlspecialchars($errorMsg); ?></div><?php endif; ?>

    <div class="dash-card">
        <form method="POST" action="admin-config-detail.php?id=<?php echo $targetAdminId; ?>">
            <input type="hidden" name="target_admin_id" value="<?php echo $targetAdminId; ?>">
            <div class="form-grid">
                <div class="field">
                    <label for="name">Name</label>
                    <input type="text" id="name" name="name" value="<?php echo htmlspecialchars((string) $targetAdmin['name']); ?>" required>
                </div>
                <div class="field">
                    <label for="email">Email</label>
                    <input type="email" id="email" name="email" value="<?php echo htmlspecialchars((string) $targetAdmin['email']); ?>" required>
                </div>
                <div class="field">
                    <label for="role">Role</label>
                    <select id="role" name="role">
                        <option value="admin" <?php echo strtolower((string) $targetAdmin['role']) === 'admin' ? 'selected' : ''; ?>>admin</option>
                        <option value="super_admin" <?php echo strtolower((string) $targetAdmin['role']) === 'super_admin' ? 'selected' : ''; ?>>super_admin</option>
                    </select>
                </div>
                <div class="field">
                    <label for="new_password">New Login Password (leave blank to keep current)</label>
                    <input type="password" id="new_password" name="new_password" minlength="6" placeholder="Enter new password">
                </div>
            </div>
            <div class="field" style="display: flex; align-items: center; gap: 8px;">
                <input type="checkbox" id="is_blocked" name="is_blocked" value="1" <?php echo (int) ($targetAdmin['is_blocked'] ?? 0) === 1 ? 'checked' : ''; ?> style="width: auto;">
                <label for="is_blocked" style="margin: 0;">Block Account</label>
            </div>
            <button type="submit" name="save_admin_details" value="1" class="btn-save">Save Admin Details</button>
        </form>
    </div>
</div>
</body>
</html>