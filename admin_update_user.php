<?php
session_start();
require_once 'db.php';
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: admin-dashboard.php');
    exit;
}

if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: login.php');
    exit;
}

$adminId = (int) $_SESSION['user_id'];
$action = trim((string) ($_POST['action'] ?? 'save_full'));
$targetUserId = (int) ($_POST['user_id'] ?? 0);

if ($targetUserId <= 0) {
    $_SESSION['admin_flash_error'] = 'Invalid user selected.';
    header('Location: admin-dashboard.php');
    exit;
}

$projectRoot = is_file(__DIR__ . DIRECTORY_SEPARATOR . 'admin-dashboard.php')
    ? __DIR__
    : dirname(__DIR__);

try {
    $uStmt = $pdo->prepare('SELECT id, name, email, role, is_blocked, blocked_at FROM users WHERE id = :id LIMIT 1');
    $uStmt->execute([':id' => $targetUserId]);
    $targetUser = $uStmt->fetch(PDO::FETCH_ASSOC);

    if (!$targetUser) {
        throw new RuntimeException('Target user account was not found.');
    }

    // 1. Quick Block / Unblock action
    if ($action === 'toggle_block' || $action === 'block' || $action === 'unblock') {
        if ($targetUserId === $adminId && $action !== 'unblock') {
            throw new RuntimeException('You cannot block your own currently active admin account.');
        }

        $newBlocked = match ($action) {
            'block'        => 1,
            'unblock'      => 0,
            'toggle_block' => ((int) ($targetUser['is_blocked'] ?? 0) === 1) ? 0 : 1,
        };

        $blkStmt = $pdo->prepare('
            UPDATE users
            SET is_blocked = :is_blocked,
                blocked_at = :blocked_at
            WHERE id = :id
        ');
        $blkStmt->execute([
            ':is_blocked' => $newBlocked,
            ':blocked_at' => $newBlocked === 1 ? date('Y-m-d H:i:s') : null,
            ':id'         => $targetUserId,
        ]);

        $_SESSION['admin_flash_success'] = $newBlocked === 1
            ? 'Blocked user "' . $targetUser['name'] . '" (' . $targetUser['email'] . '). They will see "User blocked, contact admin" on login.'
            : 'Unblocked user "' . $targetUser['name'] . '" (' . $targetUser['email'] . ').';

        header('Location: admin-dashboard.php?inspect_user=' . $targetUserId);
        exit;
    }

    // 2. Full user + cleaner/customer profile update
    $name = trim((string) ($_POST['name'] ?? ''));
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $role = strtolower(trim((string) ($_POST['role'] ?? (string) $targetUser['role'])));
    $isBlocked = isset($_POST['is_blocked']) && (string) $_POST['is_blocked'] === '1' ? 1 : 0;

    if ($name === '') {
        throw new RuntimeException('User name cannot be empty.');
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Please provide a valid email address.');
    }
    if (!in_array($role, ['admin', 'cleaner', 'customer'], true)) {
        throw new RuntimeException('Invalid role selected.');
    }
    if ($targetUserId === $adminId && $isBlocked === 1) {
        throw new RuntimeException('You cannot block your own currently active admin account.');
    }

    // Ensure email uniqueness across other users
    $dupStmt = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = :email AND id <> :id LIMIT 1');
    $dupStmt->execute([':email' => $email, ':id' => $targetUserId]);
    if ($dupStmt->fetch()) {
        throw new RuntimeException('Another user account already uses that email address.');
    }

    $displayName = trim((string) ($_POST['display_name'] ?? $name));
    $phonePrimary = trim((string) ($_POST['phone_primary'] ?? ''));
    $phoneSecondary = trim((string) ($_POST['phone_secondary'] ?? ''));
    $location = trim((string) ($_POST['location'] ?? ''));
    $bio = trim((string) ($_POST['bio'] ?? ''));
    $hourlyRateRaw = $_POST['hourly_rate'] ?? '1500.00';

    $availabilityStatus = strtolower(trim((string) ($_POST['availability_status'] ?? 'available')));
    if (!in_array($availabilityStatus, ['available', 'busy', 'offline'], true)) {
        $availabilityStatus = 'available';
    }
    $isAvailable = $availabilityStatus === 'available' ? 1 : 0;
    $profileCompleted = isset($_POST['profile_completed']) && (string) $_POST['profile_completed'] === '1' ? 1 : 1;

    if (!is_numeric($hourlyRateRaw) || (float) $hourlyRateRaw < 0) {
        throw new RuntimeException('Please enter a valid hourly rate (0 or higher).');
    }
    $hourlyRate = round((float) $hourlyRateRaw, 2);

    if ($phonePrimary !== '' && !preg_match('/^[0-9+\-\s()]{7,25}$/', $phonePrimary)) {
        throw new RuntimeException('Please enter a valid primary phone number.');
    }
    if ($phoneSecondary !== '' && !preg_match('/^[0-9+\-\s()]{7,25}$/', $phoneSecondary)) {
        throw new RuntimeException('Please enter a valid secondary phone number.');
    }

    $selectedServiceIds = isset($_POST['services']) && is_array($_POST['services'])
        ? array_map('intval', $_POST['services'])
        : [];
    $selectedServiceIds = array_values(array_unique(array_filter($selectedServiceIds, fn($id) => $id > 0)));
    $serviceRatesInput = isset($_POST['service_rates']) && is_array($_POST['service_rates'])
        ? $_POST['service_rates']
        : [];

    $pStmt = $pdo->prepare('SELECT id, profile_photo FROM cleaner_profiles WHERE user_id = :user_id LIMIT 1');
    $pStmt->execute([':user_id' => $targetUserId]);
    $existingProfile = $pStmt->fetch(PDO::FETCH_ASSOC);

    $custStmt = $pdo->prepare('SELECT id, profile_photo FROM customer_profiles WHERE user_id = :user_id LIMIT 1');
    $custStmt->execute([':user_id' => $targetUserId]);
    $existingCustomer = $custStmt->fetch(PDO::FETCH_ASSOC);

    $photoPath = trim((string) ($_POST['existing_profile_photo'] ?? ($existingProfile['profile_photo'] ?? ($existingCustomer['profile_photo'] ?? ''))));
    $photoPath = $photoPath !== '' ? $photoPath : null;

    if (isset($_FILES['profile_photo']) && ($_FILES['profile_photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $uploadError = (int) $_FILES['profile_photo']['error'];
        if ($uploadError !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Failed to upload profile photo (error code ' . $uploadError . ').');
        }

        $tmpPath = $_FILES['profile_photo']['tmp_name'] ?? '';
        $fileSize = (int) ($_FILES['profile_photo']['size'] ?? 0);
        $maxBytes = 3 * 1024 * 1024;

        if ($fileSize <= 0 || $fileSize > $maxBytes) {
            throw new RuntimeException('Profile photo must be smaller than 3 MB.');
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = $finfo ? finfo_file($finfo, $tmpPath) : '';
        if ($finfo) {
            finfo_close($finfo);
        }

        $allowedMimeToExt = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ];

        if (!isset($allowedMimeToExt[$mimeType])) {
            throw new RuntimeException('Only JPG, PNG, and WEBP images are allowed for profile photos.');
        }

        $uploadDir = $projectRoot . DIRECTORY_SEPARATOR . 'uploads';
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
            throw new RuntimeException('Could not create uploads directory.');
        }

        $ext = $allowedMimeToExt[$mimeType];
        $prefix = $role === 'customer' ? 'customer' : 'cleaner';
        $fileName = sprintf('%s_%d_%s.%s', $prefix, $targetUserId, bin2hex(random_bytes(6)), $ext);
        $destination = $uploadDir . DIRECTORY_SEPARATOR . $fileName;

        if (!move_uploaded_file($tmpPath, $destination)) {
            throw new RuntimeException('Could not save uploaded profile photo.');
        }

        $oldPhoto = $existingProfile['profile_photo'] ?? ($existingCustomer['profile_photo'] ?? '');
        if (!empty($oldPhoto) && preg_match('#^uploads/[a-zA-Z0-9._-]+$#', (string) $oldPhoto)) {
            $oldFile = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $oldPhoto);
            if (is_file($oldFile)) {
                @unlink($oldFile);
            }
        }

        $photoPath = 'uploads/' . $fileName;
    }

    $validServices = [];
    if (!empty($selectedServiceIds)) {
        $placeholders = implode(',', array_fill(0, count($selectedServiceIds), '?'));
        $svcStmt = $pdo->prepare("SELECT id FROM cleaning_services WHERE id IN ($placeholders)");
        $svcStmt->execute($selectedServiceIds);
        $validServices = array_map('intval', $svcStmt->fetchAll(PDO::FETCH_COLUMN));
    }

    $prevBlocked = (int) ($targetUser['is_blocked'] ?? 0);
    $blockedAtVal = null;
    if ($isBlocked === 1) {
        $blockedAtVal = $prevBlocked === 1 ? ($targetUser['blocked_at'] ?? date('Y-m-d H:i:s')) : date('Y-m-d H:i:s');
    }

    $pdo->beginTransaction();

    $updUser = $pdo->prepare('
        UPDATE users
        SET name = :name,
            email = :email,
            role = :role,
            is_blocked = :is_blocked,
            blocked_at = :blocked_at
        WHERE id = :id
    ');
    $updUser->execute([
        ':name'       => $name,
        ':email'      => $email,
        ':role'       => $role,
        ':is_blocked' => $isBlocked,
        ':blocked_at' => $blockedAtVal,
        ':id'         => $targetUserId,
    ]);

    // Sync customer_profiles if customer or existing record
    if ($role === 'customer' || $existingCustomer !== false) {
        if ($existingCustomer) {
            $updCust = $pdo->prepare('
                UPDATE customer_profiles
                SET full_name = :full_name,
                    email = :email,
                    phone_primary = :phone_primary,
                    phone_secondary = :phone_secondary,
                    profile_photo = :profile_photo,
                    profile_completed = 1
                WHERE id = :id AND user_id = :user_id
            ');
            $updCust->execute([
                ':full_name'       => $name,
                ':email'           => $email,
                ':phone_primary'   => $phonePrimary !== '' ? $phonePrimary : null,
                ':phone_secondary' => $phoneSecondary !== '' ? $phoneSecondary : null,
                ':profile_photo'   => $photoPath,
                ':id'              => (int) $existingCustomer['id'],
                ':user_id'         => $targetUserId,
            ]);
        } else {
            $insCust = $pdo->prepare('
                INSERT INTO customer_profiles
                    (user_id, full_name, email, phone_primary, phone_secondary, profile_photo, profile_completed)
                VALUES
                    (:user_id, :full_name, :email, :phone_primary, :phone_secondary, :profile_photo, 1)
            ');
            $insCust->execute([
                ':user_id'         => $targetUserId,
                ':full_name'       => $name,
                ':email'           => $email,
                ':phone_primary'   => $phonePrimary !== '' ? $phonePrimary : null,
                ':phone_secondary' => $phoneSecondary !== '' ? $phoneSecondary : null,
                ':profile_photo'   => $photoPath,
            ]);
        }
    }

    // Sync cleaner_profiles if cleaner or existing record
    $hasCleanerFields = $role === 'cleaner'
        || $existingProfile !== false
        || $location !== ''
        || $bio !== ''
        || !empty($validServices);

    if ($hasCleanerFields) {
        if ($existingProfile) {
            $profileId = (int) $existingProfile['id'];
            $updProf = $pdo->prepare('
                UPDATE cleaner_profiles
                SET display_name = :display_name,
                    phone_primary = :phone_primary,
                    phone_secondary = :phone_secondary,
                    location = :location,
                    bio = :bio,
                    hourly_rate = :hourly_rate,
                    profile_photo = :profile_photo,
                    is_available = :is_available,
                    availability_status = :availability_status,
                    profile_completed = :profile_completed
                WHERE id = :id AND user_id = :user_id
            ');
            $updProf->execute([
                ':display_name'        => $displayName !== '' ? $displayName : $name,
                ':phone_primary'       => $phonePrimary !== '' ? $phonePrimary : null,
                ':phone_secondary'     => $phoneSecondary !== '' ? $phoneSecondary : null,
                ':location'            => $location !== '' ? $location : null,
                ':bio'                 => $bio !== '' ? $bio : null,
                ':hourly_rate'         => $hourlyRate,
                ':profile_photo'       => $photoPath,
                ':is_available'        => $isAvailable,
                ':availability_status' => $availabilityStatus,
                ':profile_completed'   => $profileCompleted,
                ':id'                  => $profileId,
                ':user_id'             => $targetUserId,
            ]);
        } else {
            $insProf = $pdo->prepare('
                INSERT INTO cleaner_profiles
                    (user_id, display_name, phone_primary, phone_secondary, location, bio, hourly_rate, profile_photo, is_available, availability_status, profile_completed)
                VALUES
                    (:user_id, :display_name, :phone_primary, :phone_secondary, :location, :bio, :hourly_rate, :profile_photo, :is_available, :availability_status, :profile_completed)
            ');
            $insProf->execute([
                ':user_id'             => $targetUserId,
                ':display_name'        => $displayName !== '' ? $displayName : $name,
                ':phone_primary'       => $phonePrimary !== '' ? $phonePrimary : null,
                ':phone_secondary'     => $phoneSecondary !== '' ? $phoneSecondary : null,
                ':location'            => $location !== '' ? $location : null,
                ':bio'                 => $bio !== '' ? $bio : null,
                ':hourly_rate'         => $hourlyRate,
                ':profile_photo'       => $photoPath,
                ':is_available'        => $isAvailable,
                ':availability_status' => $availabilityStatus,
                ':profile_completed'   => $profileCompleted,
            ]);
            $profileId = (int) $pdo->lastInsertId();
        }

        $delSvc = $pdo->prepare('DELETE FROM cleaner_services WHERE cleaner_profile_id = :profile_id');
        $delSvc->execute([':profile_id' => $profileId]);

        if (!empty($validServices)) {
            $insSvc = $pdo->prepare('
                INSERT INTO cleaner_services (cleaner_profile_id, service_id, custom_rate)
                VALUES (:profile_id, :service_id, :custom_rate)
            ');

            foreach ($validServices as $serviceId) {
                $customRate = null;
                if (isset($serviceRatesInput[$serviceId]) && $serviceRatesInput[$serviceId] !== '') {
                    if (!is_numeric($serviceRatesInput[$serviceId]) || (float) $serviceRatesInput[$serviceId] < 0) {
                        throw new RuntimeException('Invalid custom rate entered for a selected service.');
                    }
                    $customRate = round((float) $serviceRatesInput[$serviceId], 2);
                }

                $insSvc->execute([
                    ':profile_id'  => $profileId,
                    ':service_id'  => $serviceId,
                    ':custom_rate' => $customRate,
                ]);
            }
        }
    }

    $pdo->commit();
    $_SESSION['admin_flash_success'] = 'Saved all changes for "' . $name . '" (ID #' . $targetUserId . ').';
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['admin_flash_error'] = $e->getMessage();
}

header('Location: admin-dashboard.php?inspect_user=' . $targetUserId);
exit;