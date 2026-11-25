<?php
require_once __DIR__ . '/session_bootstrap.php';

$feedback = '';
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $phone = preg_replace('/\s+/', '', trim((string) ($_POST['phone_primary'] ?? '')));

    if ($username === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $phone === '') {
        $errorMsg = 'Please enter your username, email address, and phone number.';
    } else {
        $uStmt = $pdo->prepare('SELECT id, name, email, role, is_blocked FROM users WHERE LOWER(email) = :email LIMIT 1');
        $uStmt->execute([':email' => $email]);
        $user = $uStmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            $errorMsg = 'The account details provided do not match any customer or cleaner account.';
        } else {
            $role = strtolower(trim((string) ($user['role'] ?? '')));
            if (!in_array($role, ['customer', 'cleaner'], true)) {
                $errorMsg = 'Password change requests here are only available for customers and cleaners.';
            } elseif ((int) ($user['is_blocked'] ?? 0) === 1) {
                $errorMsg = 'This account is currently blocked. Please contact support.';
            } elseif (strcasecmp(trim((string) $user['name']), $username) !== 0) {
                $errorMsg = 'The username does not match our records for that email.';
            } else {
                $uid = (int) $user['id'];
                $dbPhone = '';

                if ($role === 'customer') {
                    $pStmt = $pdo->prepare('SELECT phone_primary FROM customer_profiles WHERE user_id = :uid LIMIT 1');
                    $pStmt->execute([':uid' => $uid]);
                    $dbPhone = preg_replace('/\s+/', '', trim((string) ($pStmt->fetchColumn() ?: '')));
                } else {
                    $pStmt = $pdo->prepare('SELECT phone_primary FROM cleaner_profiles WHERE user_id = :uid LIMIT 1');
                    $pStmt->execute([':uid' => $uid]);
                    $dbPhone = preg_replace('/\s+/', '', trim((string) ($pStmt->fetchColumn() ?: '')));
                }

                if ($dbPhone === '' || $dbPhone !== $phone) {
                    $errorMsg = 'The phone number does not match our records for this account.';
                } else {
                    // Check if there is already an approved request ready to reset
                    $appStmt = $pdo->prepare("
                        SELECT id
                        FROM password_change_requests
                        WHERE user_id = :uid
                          AND LOWER(status) = 'approved'
                        ORDER BY id DESC
                        LIMIT 1
                    ");
                    $appStmt->execute([':uid' => $uid]);
                    $approvedReqId = (int) ($appStmt->fetchColumn() ?: 0);

                    if ($approvedReqId > 0) {
                        $_SESSION['approved_password_reset_user_id'] = $uid;
                        $_SESSION['approved_password_reset_req_id'] = $approvedReqId;
                        header('Location: reset-password.php');
                        exit;
                    }

                    // Check if a pending request already exists
                    $pendStmt = $pdo->prepare("
                        SELECT id
                        FROM password_change_requests
                        WHERE user_id = :uid
                          AND LOWER(status) = 'pending'
                        LIMIT 1
                    ");
                    $pendStmt->execute([':uid' => $uid]);
                    if ($pendStmt->fetch()) {
                        $feedback = 'Your password change request is already pending admin approval. Once approved, return to the Login page to set your new password.';
                    } else {
                        $ins = $pdo->prepare("
                            INSERT INTO password_change_requests (user_id, username, email, phone_primary, role, status)
                            VALUES (:uid, :username, :email, :phone, :role, 'pending')
                        ");
                        $ins->execute([
                            ':uid'      => $uid,
                            ':username' => (string) $user['name'],
                            ':email'    => (string) $user['email'],
                            ':phone'    => trim((string) ($_POST['phone_primary'] ?? '')),
                            ':role'     => $role,
                        ]);
                        $feedback = 'Account verified! Your password change request has been sent to the Admin for approval. Once approved, visit the Login page to enter your new password.';
                    }
                }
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
    <title>Request Password Change | SAFILINK</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .auth-box { max-width: 460px; margin: 54px auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 26px; box-shadow: 0 6px 24px rgba(15,23,42,0.06); }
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
    <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">SAFILINK Account Recovery</p>
    <h1 style="margin: 4px 0 8px; font-size: 24px;">Request Password Change</h1>
    <p style="margin: 0 0 18px; font-size: 13px; color: #475569;">
        Enter your account username, email address, and registered phone number to send a password change request to the admin.
    </p>

    <?php if ($feedback !== ''): ?><div class="alert-ok"><?php echo htmlspecialchars($feedback); ?></div><?php endif; ?>
    <?php if ($errorMsg !== ''): ?><div class="alert-err"><?php echo htmlspecialchars($errorMsg); ?></div><?php endif; ?>

    <form method="POST" action="forgot-password.php">
        <div class="field">
            <label for="username">Username / Account Name *</label>
            <input type="text" id="username" name="username" value="<?php echo htmlspecialchars((string) ($_POST['username'] ?? '')); ?>" required>
        </div>
        <div class="field">
            <label for="email">Email Address *</label>
            <input type="email" id="email" name="email" value="<?php echo htmlspecialchars((string) ($_POST['email'] ?? '')); ?>" required>
        </div>
        <div class="field">
            <label for="phone_primary">Registered Phone Number *</label>
            <input type="text" id="phone_primary" name="phone_primary" value="<?php echo htmlspecialchars((string) ($_POST['phone_primary'] ?? '')); ?>" placeholder="e.g. 0712345678" required>
        </div>
        <button type="submit" class="btn-submit">Submit Password Change Request</button>
    </form>

    <p style="margin: 16px 0 0; font-size: 13px; text-align: center;">
        <a href="login.php" style="color: #1f3a60; font-weight: 700; text-decoration: none;">← Back to Login</a>
    </p>
</div>
</body>
</html>