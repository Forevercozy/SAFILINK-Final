<?php
require_once __DIR__ . '/session_bootstrap.php';

$currentUser = safilink_current_user($pdo);
$redirectParam = trim((string) ($_GET['redirect'] ?? $_POST['redirect'] ?? ''));

function safilink_reg_safe_redirect(string $target, string $fallback): string
{
    $target = trim($target);
    if ($target === '') {
        return $fallback;
    }
    if (preg_match('/^(https?:)?\/\//i', $target) || str_contains($target, "\n") || str_contains($target, "\r")) {
        return $fallback;
    }
    return ltrim($target, '/');
}

if ($currentUser) {
    $dest = safilink_reg_safe_redirect($redirectParam, safilink_dashboard_url($currentUser['role']));
    header('Location: ' . $dest);
    exit;
}

$error = '';
$emailInput = '';
$roleInput = 'customer';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $emailInput = strtolower(trim((string) ($_POST['email'] ?? '')));
    $passwordInput = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
    $roleInput = strtolower(trim((string) ($_POST['role'] ?? 'customer')));

    if (!in_array($roleInput, ['customer', 'cleaner'], true)) {
        $roleInput = 'customer';
    }

    $emailLocalPart = strstr($emailInput, '@', true);
    $derivedName = $emailLocalPart !== false && $emailLocalPart !== ''
        ? ucwords(str_replace(['.', '_', '-'], ' ', $emailLocalPart))
        : ($roleInput === 'cleaner' ? 'Cleaner Account' : 'Customer Account');

    if ($emailInput === '' || !filter_var($emailInput, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($passwordInput) < 6) {
        $error = 'Password must be at least 6 characters long.';
    } elseif ($passwordInput !== $confirmPassword) {
        $error = 'Passwords do not match.';
    } else {
        try {
            $checkStmt = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = :email LIMIT 1');
            $checkStmt->execute([':email' => $emailInput]);
            if ($checkStmt->fetch()) {
                $error = 'An account with that email address already exists.';
            } else {
                $hashedPassword = password_hash($passwordInput, PASSWORD_BCRYPT);

                $pdo->beginTransaction();

                $insUser = $pdo->prepare('
                    INSERT INTO users (name, email, password, role, is_blocked)
                    VALUES (:name, :email, :password, :role, 0)
                ');
                $insUser->execute([
                    ':name'     => $derivedName,
                    ':email'    => $emailInput,
                    ':password' => $hashedPassword,
                    ':role'     => $roleInput,
                ]);
                $newUserId = (int) $pdo->lastInsertId();

                if ($roleInput === 'cleaner') {
                    $insCleaner = $pdo->prepare("
                        INSERT INTO cleaner_profiles
                            (user_id, display_name, phone_primary, phone_secondary, location, bio, hourly_rate, profile_photo, is_available, availability_status, profile_completed)
                        VALUES
                            (:user_id, :display_name, NULL, NULL, NULL, NULL, 1500.00, NULL, 1, 'available', 0)
                    ");
                    $insCleaner->execute([
                        ':user_id'      => $newUserId,
                        ':display_name' => $derivedName,
                    ]);
                } else {
                    $insCust = $pdo->prepare('
                        INSERT INTO customer_profiles
                            (user_id, full_name, email, phone_primary, phone_secondary, location, profile_photo, profile_completed)
                        VALUES
                            (:user_id, :full_name, :email, NULL, NULL, NULL, NULL, 0)
                    ');
                    $insCust->execute([
                        ':user_id'   => $newUserId,
                        ':full_name' => $derivedName,
                        ':email'     => $emailInput,
                    ]);
                }

                $pdo->commit();

                session_regenerate_id(true);
                $_SESSION['user_id'] = $newUserId;
                $_SESSION['name'] = $derivedName;
                $_SESSION['email'] = $emailInput;
                $_SESSION['role'] = $roleInput;

                $defaultDash = $roleInput === 'cleaner'
                    ? 'cleaner-dashboard.php?setup=1'
                    : 'customer-dashboard.php?setup=1';
                $redirect = safilink_reg_safe_redirect($redirectParam, $defaultDash);

                header('Location: ' . $redirect);
                exit;
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Could not complete registration: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register | SAFILINK</title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body style="background: #f9fafb; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; color: #111827;">
    <div style="background: #fff; padding: 32px; border-radius: 10px; box-shadow: 0 4px 16px rgba(0,0,0,0.08); width: 100%; max-width: 440px;">
        <div class="logo" style="margin-bottom: 14px;">✦ SAFI<span>LINK</span></div>
        <h2 style="margin: 0 0 6px;">Create Your Account</h2>
        <p style="color: #6b7280; margin: 0 0 20px; font-size: 14px;">Enter your email and password, and select your role.</p>

        <?php if ($error !== ''): ?>
            <div style="background: #fdf2f2; color: #8f1d1d; border: 1px solid #e6a2a2; padding: 12px 14px; border-radius: 8px; margin-bottom: 16px; font-weight: 600; font-size: 14px;">
                <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="register.php<?php echo $redirectParam !== '' ? '?redirect=' . urlencode($redirectParam) : ''; ?>">
            <?php if ($redirectParam !== ''): ?>
                <input type="hidden" name="redirect" value="<?php echo htmlspecialchars($redirectParam); ?>">
            <?php endif; ?>

            <div style="margin-bottom: 16px;">
                <label style="display: block; font-weight: 600; margin-bottom: 8px; font-size: 14px;">Register As *</label>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                    <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 6px; cursor: pointer; font-size: 14px; font-weight: 600; background: #fafafa;">
                        <input
                            type="radio"
                            name="role"
                            value="customer"
                            <?php echo $roleInput === 'customer' ? 'checked' : ''; ?>
                            required
                        >
                        <span>Customer</span>
                    </label>
                    <label style="display: flex; align-items: center; gap: 8px; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 6px; cursor: pointer; font-size: 14px; font-weight: 600; background: #fafafa;">
                        <input
                            type="radio"
                            name="role"
                            value="cleaner"
                            <?php echo $roleInput === 'cleaner' ? 'checked' : ''; ?>
                            required
                        >
                        <span>Cleaner</span>
                    </label>
                </div>
            </div>

            <div style="margin-bottom: 14px;">
                <label for="email" style="display: block; font-weight: 600; margin-bottom: 6px; font-size: 14px;">Email Address *</label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    required
                    autocomplete="email"
                    value="<?php echo htmlspecialchars($emailInput); ?>"
                    placeholder="you@example.com"
                    style="width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 6px; box-sizing: border-box;"
                >
            </div>

            <div style="margin-bottom: 14px;">
                <label for="password" style="display: block; font-weight: 600; margin-bottom: 6px; font-size: 14px;">Password *</label>
                <input
                    type="password"
                    id="password"
                    name="password"
                    required
                    minlength="6"
                    autocomplete="new-password"
                    placeholder="At least 6 characters"
                    style="width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 6px; box-sizing: border-box;"
                >
            </div>

            <div style="margin-bottom: 20px;">
                <label for="confirmPassword" style="display: block; font-weight: 600; margin-bottom: 6px; font-size: 14px;">Confirm Password *</label>
                <input
                    type="password"
                    id="confirmPassword"
                    name="confirm_password"
                    required
                    minlength="6"
                    autocomplete="new-password"
                    placeholder="Re-enter your password"
                    style="width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 6px; box-sizing: border-box;"
                >
            </div>

            <button
                type="submit"
                style="width: 100%; background: #111827; color: #fff; border: none; padding: 11px 16px; border-radius: 6px; font-weight: 600; cursor: pointer; font-size: 15px;"
            >
                Register &amp; Continue
            </button>
        </form>

        <p style="margin: 16px 0 0; font-size: 13px; color: #6b7280; text-align: center;">
            Already have an account?
            <a href="login.php<?php echo $redirectParam !== '' ? '?redirect=' . urlencode($redirectParam) : ''; ?>" style="font-weight: 600; color: #111827;">Sign In</a>
        </p>
    </div>
</body>
</html>