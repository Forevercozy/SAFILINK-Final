<?php
require_once __DIR__ . '/session_bootstrap.php';

$currentUser = safilink_current_user($pdo);
if ($currentUser !== null) {
    header('Location: ' . safilink_dashboard_url($currentUser['role']));
    exit;
}

// Check if an approved password change request exists (via GET email or POST email)
$checkEmail = strtolower(trim((string) ($_POST['email'] ?? $_GET['email'] ?? '')));
if ($checkEmail !== '' && filter_var($checkEmail, FILTER_VALIDATE_EMAIL)) {
    $aprStmt = $pdo->prepare("
        SELECT id, user_id
        FROM password_change_requests
        WHERE LOWER(email) = :email
          AND LOWER(status) = 'approved'
        ORDER BY id DESC
        LIMIT 1
    ");
    $aprStmt->execute([':email' => $checkEmail]);
    if ($aprRow = $aprStmt->fetch(PDO::FETCH_ASSOC)) {
        $_SESSION['approved_password_reset_user_id'] = (int) $aprRow['user_id'];
        $_SESSION['approved_password_reset_req_id'] = (int) $aprRow['id'];
        header('Location: reset-password.php');
        exit;
    }
}

$redirectTarget = trim((string) ($_GET['redirect'] ?? $_POST['redirect'] ?? ''));
if ($redirectTarget !== '' && (str_starts_with($redirectTarget, 'http://') || str_starts_with($redirectTarget, 'https://') || str_starts_with($redirectTarget, '//'))) {
    $redirectTarget = '';
}

$errorMsg = '';
$infoMsg = isset($_GET['password_updated']) && $_GET['password_updated'] === '1'
    ? 'Your password has been updated. Please sign in with your new password.'
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');

    if ($email === '' || $password === '') {
        $errorMsg = 'Please enter both your email address and password.';
    } else {
        $stmt = $pdo->prepare('
            SELECT id, name, email, password, role, is_blocked
            FROM users
            WHERE LOWER(email) = :email
            LIMIT 1
        ');
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            $errorMsg = 'Invalid email address or password.';
        } elseif ((int) ($user['is_blocked'] ?? 0) === 1) {
            $errorMsg = 'Your account has been blocked. Please contact support.';
        } else {
            // Check if this user has an approved password change request waiting
            $aprUserStmt = $pdo->prepare("
                SELECT id
                FROM password_change_requests
                WHERE user_id = :uid
                  AND LOWER(status) = 'approved'
                ORDER BY id DESC
                LIMIT 1
            ");
            $aprUserStmt->execute([':uid' => (int) $user['id']]);
            $approvedId = (int) ($aprUserStmt->fetchColumn() ?: 0);

            if ($approvedId > 0) {
                $_SESSION['approved_password_reset_user_id'] = (int) $user['id'];
                $_SESSION['approved_password_reset_req_id'] = $approvedId;
                header('Location: reset-password.php');
                exit;
            }

            if (!password_verify($password, (string) $user['password'])) {
                $errorMsg = 'Invalid email address or password.';
            } else {
                session_regenerate_id(true);
                $role = strtolower(trim((string) ($user['role'] ?? 'customer')));
                if (!in_array($role, ['super_admin', 'admin', 'cleaner', 'customer'], true)) {
                    $role = 'customer';
                }

                $_SESSION['user_id'] = (int) $user['id'];
                $_SESSION['name'] = (string) $user['name'];
                $_SESSION['email'] = (string) $user['email'];
                $_SESSION['role'] = $role;

                if ($redirectTarget !== '') {
                    header('Location: ' . $redirectTarget);
                } else {
                    header('Location: ' . safilink_dashboard_url($role));
                }
                exit;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | SAFILINK</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .auth-box { max-width: 440px; margin: 54px auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 26px; box-shadow: 0 6px 24px rgba(15,23,42,0.06); }
        .field { margin-bottom: 14px; }
        .field label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; }
        .field input { width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box; }
        .btn-submit { width: 100%; background: #1f3a60; color: #fff; border: none; padding: 11px 16px; border-radius: 8px; font-weight: 700; cursor: pointer; }
        .alert-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px; border-radius: 8px; margin-bottom: 14px; font-size: 13px; font-weight: 600; }
        .alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px; border-radius: 8px; margin-bottom: 14px; font-size: 13px; font-weight: 600; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="auth-box">
    <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">✦ SAFILINK</p>
    <h1 style="margin: 4px 0 16px; font-size: 24px;">Sign In</h1>

    <?php if ($infoMsg !== ''): ?><div class="alert-ok"><?php echo htmlspecialchars($infoMsg); ?></div><?php endif; ?>
    <?php if ($errorMsg !== ''): ?><div class="alert-err"><?php echo htmlspecialchars($errorMsg); ?></div><?php endif; ?>

    <form method="POST" action="login.php" id="loginForm">
        <input type="hidden" name="redirect" value="<?php echo htmlspecialchars($redirectTarget); ?>">
        <div class="field">
            <label for="email">Email Address</label>
            <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($checkEmail); ?>" required>
        </div>
        <div class="field">
            <label for="password">Password</label>
            <input type="password" id="password" name="password" required>
        </div>
        <button type="submit" class="btn-submit">Sign In</button>
    </form>

    <div style="margin-top: 16px; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 8px; font-size: 13px;">
        <a href="forgot-password.php" style="color: #1f3a60; font-weight: 700; text-decoration: none;">Request Password Change</a>
        <a href="register.php" style="color: #475569; font-weight: 600; text-decoration: none;">Create an Account</a>
    </div>
    <p style="margin: 12px 0 0; font-size: 13px; text-align: center;">
        <a href="index.php" style="color: #64748b; text-decoration: none;">← Back to Home</a>
    </p>
</div>
<script>
    // Automatically check if an approved password reset is ready when email is entered
    (function () {
        const emailEl = document.getElementById('email');
        if (!emailEl) return;
        emailEl.addEventListener('blur', () => {
            const val = emailEl.value.trim();
            if (val && val.includes('@')) {
                fetch('check-password-reset.php?email=' + encodeURIComponent(val))
                    .then(r => r.json())
                    .then(data => {
                        if (data && data.approved) {
                            window.location.href = 'login.php?email=' + encodeURIComponent(val);
                        }
                    })
                    .catch(() => {});
            }
        });
    })();
</script>
</body>
</html>