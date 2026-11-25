<?php
require_once __DIR__ . '/session_bootstrap.php';

$resetUserId = (int) ($_SESSION['approved_password_reset_user_id'] ?? 0);
$resetReqId = (int) ($_SESSION['approved_password_reset_req_id'] ?? 0);

if ($resetUserId <= 0 || $resetReqId <= 0) {
    header('Location: login.php');
    exit;
}

// Verify request is still approved
$reqStmt = $pdo->prepare("
    SELECT id, user_id, username, email
    FROM password_change_requests
    WHERE id = :rid
      AND user_id = :uid
      AND LOWER(status) = 'approved'
    LIMIT 1
");
$reqStmt->execute([':rid' => $resetReqId, ':uid' => $resetUserId]);
$reqRow = $reqStmt->fetch(PDO::FETCH_ASSOC);

if (!$reqRow) {
    unset($_SESSION['approved_password_reset_user_id'], $_SESSION['approved_password_reset_req_id']);
    header('Location: login.php');
    exit;
}

$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $newPass = (string) ($_POST['new_password'] ?? '');
    $confirmPass = (string) ($_POST['confirm_password'] ?? '');

    if (strlen($newPass) < 6) {
        $errorMsg = 'New password must be at least 6 characters long.';
    } elseif ($newPass !== $confirmPass) {
        $errorMsg = 'Passwords do not match. Please confirm your new password.';
    } else {
        $hash = password_hash($newPass, PASSWORD_BCRYPT);
        $pdo->prepare('UPDATE users SET password = :pass WHERE id = :uid')
            ->execute([':pass' => $hash, ':uid' => $resetUserId]);

        $pdo->prepare("UPDATE password_change_requests SET status = 'completed' WHERE id = :rid")
            ->execute([':rid' => $resetReqId]);

        unset($_SESSION['approved_password_reset_user_id'], $_SESSION['approved_password_reset_req_id']);
        header('Location: login.php?password_updated=1&email=' . urlencode((string) $reqRow['email']));
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Set New Password | SAFILINK</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .auth-box { max-width: 460px; margin: 54px auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 26px; box-shadow: 0 6px 24px rgba(15,23,42,0.06); }
        .field { margin-bottom: 14px; }
        .field label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; }
        .field input { width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box; }
        .btn-submit { width: 100%; background: #1f3a60; color: #fff; border: none; padding: 11px 16px; border-radius: 8px; font-weight: 700; cursor: pointer; }
        .alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px; border-radius: 8px; margin-bottom: 14px; font-size: 13px; font-weight: 600; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="auth-box">
    <p style="margin: 0; font-size: 12px; font-weight: 700; color: #065f46; text-transform: uppercase;">Password Change Approved</p>
    <h1 style="margin: 4px 0 8px; font-size: 24px;">Create Your New Password</h1>
    <p style="margin: 0 0 18px; font-size: 13px; color: #475569;">
        Account: <strong><?php echo htmlspecialchars((string) $reqRow['username']); ?></strong> (<?php echo htmlspecialchars((string) $reqRow['email']); ?>)
    </p>

    <?php if ($errorMsg !== ''): ?><div class="alert-err"><?php echo htmlspecialchars($errorMsg); ?></div><?php endif; ?>

    <form method="POST" action="reset-password.php">
        <div class="field">
            <label for="new_password">New Password (min 6 characters) *</label>
            <input type="password" id="new_password" name="new_password" minlength="6" required>
        </div>
        <div class="field">
            <label for="confirm_password">Confirm New Password *</label>
            <input type="password" id="confirm_password" name="confirm_password" minlength="6" required>
        </div>
        <button type="submit" class="btn-submit">Save New Password &amp; Login</button>
    </form>
</div>
</body>
</html>