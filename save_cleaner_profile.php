<?php
session_start();
require_once 'db.php';
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: cleaner-dashboard.php');
    exit;
}

if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'cleaner') {
    header('Location: login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];
$displayName = trim($_POST['display_name'] ?? '');
$location = trim($_POST['location'] ?? '');
$phonePrimary = trim($_POST['phone_primary'] ?? '');
$phoneSecondary = trim($_POST['phone_secondary'] ?? '');
$bio = trim($_POST['bio'] ?? '');
$hourlyRateRaw = $_POST['hourly_rate'] ?? '0';

$availabilityStatus = strtolower(trim((string) ($_POST['availability_status'] ?? 'available')));
if (!in_array($availabilityStatus, ['available', 'busy', 'offline'], true)) {
    $availabilityStatus = 'available';
}
$isAvailable = $availabilityStatus === 'available' ? 1 : 0;

$selectedServiceIds = isset($_POST['services']) && is_array($_POST['services'])
    ? array_map('intval', $_POST['services'])
    : [];
$selectedServiceIds = array_values(array_unique(array_filter($selectedServiceIds, fn($id) => $id > 0)));

$serviceRatesInput = isset($_POST['service_rates']) && is_array($_POST['service_rates'])
    ? $_POST['service_rates']
    : [];

if ($displayName === '') {
    $_SESSION['cleaner_flash_error'] = 'Please enter your desired display name.';
    header('Location: cleaner-dashboard.php?setup=1');
    exit;
}

if ($phonePrimary === '') {
    $_SESSION['cleaner_flash_error'] = 'Phone Number 1 is required.';
    header('Location: cleaner-dashboard.php?setup=1');
    exit;
}

if (!preg_match('/^[0-9+\-\s()]{7,25}$/', $phonePrimary)) {
    $_SESSION['cleaner_flash_error'] = 'Please enter a valid Phone Number 1.';
    header('Location: cleaner-dashboard.php?setup=1');
    exit;
}

if ($phoneSecondary !== '' && !preg_match('/^[0-9+\-\s()]{7,25}$/', $phoneSecondary)) {
    $_SESSION['cleaner_flash_error'] = 'Please enter a valid Phone Number 2 or leave it blank.';
    header('Location: cleaner-dashboard.php?setup=1');
    exit;
}

if (!is_numeric($hourlyRateRaw) || (float) $hourlyRateRaw < 0) {
    $_SESSION['cleaner_flash_error'] = 'Please enter a valid hourly rate (0 or higher).';
    header('Location: cleaner-dashboard.php?setup=1');
    exit;
}
$hourlyRate = round((float) $hourlyRateRaw, 2);

$projectRoot = is_file(__DIR__ . DIRECTORY_SEPARATOR . 'cleaner-dashboard.php')
    ? __DIR__
    : dirname(__DIR__);

try {
    $stmt = $pdo->prepare('SELECT id, profile_photo FROM cleaner_profiles WHERE user_id = :user_id LIMIT 1');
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
        $fileName = sprintf('cleaner_%d_%s.%s', $userId, bin2hex(random_bytes(6)), $ext);
        $destination = $uploadDir . DIRECTORY_SEPARATOR . $fileName;

        if (!move_uploaded_file($tmpPath, $destination)) {
            throw new RuntimeException('Could not save uploaded profile photo.');
        }

        if (!empty($photoPath) && preg_match('#^uploads/[a-zA-Z0-9._-]+$#', $photoPath)) {
            $oldFile = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $photoPath);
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

    $pdo->beginTransaction();

    if ($existingProfile) {
        $profileId = (int) $existingProfile['id'];
        $updateStmt = $pdo->prepare('
            UPDATE cleaner_profiles
            SET display_name = :display_name,
                location = :location,
                phone_primary = :phone_primary,
                phone_secondary = :phone_secondary,
                bio = :bio,
                hourly_rate = :hourly_rate,
                profile_photo = :profile_photo,
                is_available = :is_available,
                availability_status = :availability_status,
                profile_completed = 1
            WHERE id = :id AND user_id = :user_id
        ');
        $updateStmt->execute([
            ':display_name'        => $displayName,
            ':location'            => $location !== '' ? $location : null,
            ':phone_primary'       => $phonePrimary,
            ':phone_secondary'     => $phoneSecondary !== '' ? $phoneSecondary : null,
            ':bio'                 => $bio !== '' ? $bio : null,
            ':hourly_rate'         => $hourlyRate,
            ':profile_photo'       => $photoPath,
            ':is_available'        => $isAvailable,
            ':availability_status' => $availabilityStatus,
            ':id'                  => $profileId,
            ':user_id'             => $userId,
        ]);
    } else {
        $insertStmt = $pdo->prepare('
            INSERT INTO cleaner_profiles
                (user_id, display_name, location, phone_primary, phone_secondary, bio, hourly_rate, profile_photo, is_available, availability_status, profile_completed)
            VALUES
                (:user_id, :display_name, :location, :phone_primary, :phone_secondary, :bio, :hourly_rate, :profile_photo, :is_available, :availability_status, 1)
        ');
        $insertStmt->execute([
            ':user_id'             => $userId,
            ':display_name'        => $displayName,
            ':location'            => $location !== '' ? $location : null,
            ':phone_primary'       => $phonePrimary,
            ':phone_secondary'     => $phoneSecondary !== '' ? $phoneSecondary : null,
            ':bio'                 => $bio !== '' ? $bio : null,
            ':hourly_rate'         => $hourlyRate,
            ':profile_photo'       => $photoPath,
            ':is_available'        => $isAvailable,
            ':availability_status' => $availabilityStatus,
        ]);
        $profileId = (int) $pdo->lastInsertId();
    }

    $delStmt = $pdo->prepare('DELETE FROM cleaner_services WHERE cleaner_profile_id = :profile_id');
    $delStmt->execute([':profile_id' => $profileId]);

    if (!empty($validServices)) {
        $insSvcStmt = $pdo->prepare('
            INSERT INTO cleaner_services (cleaner_profile_id, service_id, custom_rate)
            VALUES (:profile_id, :service_id, :custom_rate)
        ');

        foreach ($validServices as $serviceId) {
            $customRate = null;
            if (isset($serviceRatesInput[$serviceId]) && $serviceRatesInput[$serviceId] !== '') {
                if (!is_numeric($serviceRatesInput[$serviceId]) || (float) $serviceRatesInput[$serviceId] < 0) {
                    throw new RuntimeException('Invalid rate entered for one of your selected services.');
                }
                $customRate = round((float) $serviceRatesInput[$serviceId], 2);
            }

            $insSvcStmt->execute([
                ':profile_id'  => $profileId,
                ':service_id'  => $serviceId,
                ':custom_rate' => $customRate,
            ]);
        }
    }

    $pdo->commit();
    $_SESSION['cleaner_flash_success'] = 'Your cleaner profile, phone numbers, availability, and service rates have been saved.';
    header('Location: cleaner-dashboard.php');
    exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['cleaner_flash_error'] = $e->getMessage();
    header('Location: cleaner-dashboard.php?setup=1');
    exit;
}