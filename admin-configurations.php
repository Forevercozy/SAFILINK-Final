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

$feedback = '';
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_admin'])) {
    $newName = trim((string) ($_POST['name'] ?? ''));
    $newEmail = strtolower(trim((string) ($_POST['email'] ?? '')));
    $newPass = (string) ($_POST['password'] ?? '');
    $newRole = strtolower(trim((string) ($_POST['role'] ?? 'admin')));

    if (!in_array($newRole, ['admin', 'super_admin'], true)) {
        $newRole = 'admin';
    }

    if ($newName === '' || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
        $errorMsg = 'Please enter a valid name and email address.';
    } elseif (strlen($newPass) < 6) {
        $errorMsg = 'Password must be at least 6 characters.';
    } else {
        $dup = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = :email LIMIT 1');
        $dup->execute([':email' => $newEmail]);
        if ($dup->fetch()) {
            $errorMsg = 'An account with that email already exists.';
        } else {
            $ins = $pdo->prepare('INSERT INTO users (name, email, password, role, is_blocked) VALUES (:name, :email, :pass, :role, 0)');
            $ins->execute([
                ':name'  => $newName,
                ':email' => $newEmail,
                ':pass'  => password_hash($newPass, PASSWORD_BCRYPT),
                ':role'  => $newRole,
            ]);
            $feedback = 'Created ' . $newRole . ' account for ' . $newName . '.';
        }
    }
}

$adminsStmt = $pdo->query("
    SELECT id, name, email, role, is_blocked
    FROM users
    WHERE LOWER(role) IN ('admin', 'super_admin')
    ORDER BY id DESC
");
$adminUsers = $adminsStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Configurations | SAFILINK Super Admin</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .dash-shell { max-width: 1120px; margin: 32px auto; padding: 0 20px 60px; }
        .dash-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 20px; }
        .dash-nav { display: flex; gap: 10px; flex-wrap: wrap; }
        .dash-nav a { text-decoration: none; font-weight: 600; color: #0f172a; padding: 8px 12px; border-radius: 8px; background: #f1f5f9; font-size: 14px; }
        .dash-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 22px; margin-bottom: 22px; box-shadow: 0 4px 16px rgba(15,23,42,0.04); }
        .alert-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-weight: 600; }
        .alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-weight: 600; }
        .form-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
        @media (max-width: 780px) { .form-grid { grid-template-columns: 1fr; } }
        .field label { display: block; font-size: 12px; font-weight: 700; margin-bottom: 5px; }
        .field input, .field select { width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box; font-size: 13px; }
        .btn-save { margin-top: 12px; background: #1f3a60; color: #fff; border: none; padding: 10px 18px; border-radius: 8px; font-weight: 700; cursor: pointer; }
        .data-table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 14px; }
        .data-table th, .data-table td { text-align: left; padding: 11px 10px; border-bottom: 1px solid #e2e8f0; }
        .data-table th { font-size: 12px; text-transform: uppercase; color: #64748b; }
        .admin-link { font-weight: 700; color: #1f3a60; text-decoration: none; }
        .admin-link:hover { text-decoration: underline; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="dash-shell">
    <div class="dash-top">
        <div>
            <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">Super Admin · Admin Configurations</p>
            <h1 style="margin: 4px 0 0; font-size: 26px;">Admins &amp; Super Admins</h1>
        </div>
        <nav class="dash-nav">
            <a href="admin-dashboard.php">← Dashboard</a>
            <a href="admin-users.php">Users</a>
            <a href="admin-bookings.php">Bookings</a>
        </nav>
    </div>

    <?php if ($feedback !== ''): ?><div class="alert-ok"><?php echo htmlspecialchars($feedback); ?></div><?php endif; ?>
    <?php if ($errorMsg !== ''): ?><div class="alert-err"><?php echo htmlspecialchars($errorMsg); ?></div><?php endif; ?>

    <div class="dash-card">
        <h2 style="margin: 0 0 12px; font-size: 19px;">Create Admin or Super Admin</h2>
        <form method="POST" action="admin-configurations.php">
            <div class="form-grid">
                <div class="field">
                    <label for="name">Name</label>
                    <input type="text" id="name" name="name" required>
                </div>
                <div class="field">
                    <label for="email">Email</label>
                    <input type="email" id="email" name="email" required>
                </div>
                <div class="field">
                    <label for="password">Password (min 6 chars)</label>
                    <input type="password" id="password" name="password" minlength="6" required>
                </div>
                <div class="field">
                    <label for="role">Role</label>
                    <select id="role" name="role">
                        <option value="admin">admin</option>
                        <option value="super_admin">super_admin</option>
                    </select>
                </div>
            </div>
            <button type="submit" name="create_admin" value="1" class="btn-save">Create Account</button>
        </form>
    </div>

    <div class="dash-card">
        <h2 style="margin: 0 0 8px; font-size: 19px;">All Admin &amp; Super Admin Accounts</h2>
        <p style="margin: 0 0 12px; font-size: 13px; color: #64748b;">Click an admin's name to edit their details including their login password.</p>
        <table class="data-table">
            <thead><tr><th>ID</th><th>Name</th><th>Email</th><th>Role</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($adminUsers as $adm): ?>
                    <tr>
                        <td>#<?php echo (int) $adm['id']; ?></td>
                        <td>
                            <a href="admin-config-detail.php?id=<?php echo (int) $adm['id']; ?>" class="admin-link">
                                <?php echo htmlspecialchars((string) $adm['name']); ?>
                            </a>
                        </td>
                        <td><?php echo htmlspecialchars((string) $adm['email']); ?></td>
                        <td><?php echo htmlspecialchars((string) $adm['role']); ?></td>
                        <td><?php echo ((int) ($adm['is_blocked'] ?? 0) === 1) ? 'Blocked' : 'Active'; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
</body>
</html>