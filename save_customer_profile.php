<?php
session_start();
require_once 'db.php';
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: customer-dashboard.php');
    exit;
}

if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'customer') {
    header('Location: login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];
$fullName = trim((string) ($_POST['full_name'] ?? ''));
$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$phonePrimary = trim((string) ($_POST['phone_primary'] ?? ''));
$phoneSecondary = trim((string) ($_POST['phone_secondary'] ?? ''));

if ($fullName === '') {
    $_SESSION['customer_flash_error'] = 'Please enter your full name.';
    header('Location: customer-dashboard.php?setup=1');
    exit;
}

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $_SESSION['customer_flash_error'] = 'Please enter a valid email address.';
    header('Location: customer-dashboard.php?setup=1');
    exit;
}

if ($phonePrimary === '') {
    $_SESSION['customer_flash_error'] = 'Phone Number 1 is required.';
    header('Location: customer-dashboard.php?setup=1');
    exit;
}

if (!preg_match('/^[0-9+\-\s()]{7,25}$/', $phonePrimary)) {
    $_SESSION['customer_flash_error'] = 'Please enter a valid Phone Number 1.';
    header('Location: customer-dashboard.php?setup=1');
    exit;
}

if ($phoneSecondary !== '' && !preg_match('/^[0-9+\-\s()]{7,25}$/', $phoneSecondary)) {
    $_SESSION['customer_flash_error'] = 'Please enter a valid Phone Number 2 or leave it blank.';
    header('Location: customer-dashboard.php?setup=1');
    exit;
}

$projectRoot = is_file(__DIR__ . DIRECTORY_SEPARATOR . 'customer-dashboard.php')
    ? __DIR__
    : dirname(__DIR__);

try {
    $dupStmt = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = :email AND id <> :id LIMIT 1');
    $dupStmt->execute([':email' => $email, ':id' => $userId]);
    if ($dupStmt->fetch()) {
        throw new RuntimeException('That email address is already used by another account.');
    }

    $stmt = $pdo->prepare('SELECT id, profile_photo FROM customer_profiles WHERE user_id = :user_id LIMIT 1');
    $stmt->execute([':user_id' => $userId]);
    $existingProfile = $stmt->fetch(PDO::FETCH_ASSOC);

    $photoPath = $existingProfile['profile_photo'] ?? null;

    if (isset($_FILES['profile_photo']) && ($_FILES['profile_photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $uploadError = (int) $_FILES['profile_photo']['error'];
        if ($uploadError !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Failed to upload profile photo (error code ' . $uploadError . ').');
        }

        $tmpPath = $_FILES['profile_photo']['tmp_name'] ?? '';
        $fileSize = (int) ($_FILES['profile_photo']['size'] ?? 0);
        $maxBytes = 3 * 1024 * 1024; // 3 MB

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
        $fileName = sprintf('customer_%d_%s.%s', $userId, bin2hex(random_bytes(6)), $ext);
        $destination = $uploadDir . DIRECTORY_SEPARATOR . $fileName;

        if (!move_uploaded_file($tmpPath, $destination)) {
            throw new RuntimeException('Could not save uploaded profile photo.');
        }

        if (!empty($photoPath) && preg_match('#^uploads/[a-zA-Z0-9._-]+$#', (string) $photoPath)) {
            $oldFile = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $photoPath);
            if (is_file($oldFile)) {
                @unlink($oldFile);
            }
        }

        $photoPath = 'uploads/' . $fileName;
    }

    $pdo->beginTransaction();

    $updUser = $pdo->prepare('
        UPDATE users
        SET name = :name,
            email = :email
        WHERE id = :id
    ');
    $updUser->execute([
        ':name'  => $fullName,
        ':email' => $email,
        ':id'    => $userId,
    ]);

    if ($existingProfile) {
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
            ':full_name'       => $fullName,
            ':email'           => $email,
            ':phone_primary'   => $phonePrimary,
            ':phone_secondary' => $phoneSecondary !== '' ? $phoneSecondary : null,
            ':profile_photo'   => $photoPath,
            ':id'              => (int) $existingProfile['id'],
            ':user_id'         => $userId,
        ]);
    } else {
        $insCust = $pdo->prepare('
            INSERT INTO customer_profiles
                (user_id, full_name, email, phone_primary, phone_secondary, profile_photo, profile_completed)
            VALUES
                (:user_id, :full_name, :email, :phone_primary, :phone_secondary, :profile_photo, 1)
        ');
        $insCust->execute([
            ':user_id'         => $userId,
            ':full_name'       => $fullName,
            ':email'           => $email,
            ':phone_primary'   => $phonePrimary,
            ':phone_secondary' => $phoneSecondary !== '' ? $phoneSecondary : null,
            ':profile_photo'   => $photoPath,
        ]);
    }

    $pdo->commit();

    $_SESSION['name'] = $fullName;
    $_SESSION['email'] = $email;
    $_SESSION['customer_flash_success'] = 'Your customer profile has been saved.';
    header('Location: customer-dashboard.php');
    exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['customer_flash_error'] = $e->getMessage();
    header('Location: customer-dashboard.php?setup=1');
    exit;
}