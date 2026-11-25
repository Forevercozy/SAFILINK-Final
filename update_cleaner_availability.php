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
$status = strtolower(trim((string) ($_POST['availability_status'] ?? '')));

$allowedStatuses = [
    'available' => 'Available Now',
    'busy'      => 'Busy',
    'offline'   => 'Offline',
];

if (!isset($allowedStatuses[$status])) {
    $_SESSION['cleaner_flash_error'] = 'Invalid availability status selected.';
    header('Location: cleaner-dashboard.php');
    exit;
}

$isAvailableBit = $status === 'available' ? 1 : 0;

try {
    $checkStmt = $pdo->prepare('SELECT id FROM cleaner_profiles WHERE user_id = :user_id LIMIT 1');
    $checkStmt->execute([':user_id' => $userId]);
    $profile = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if (!$profile) {
        $_SESSION['cleaner_flash_error'] = 'Please complete your cleaner profile setup before setting your availability.';
        header('Location: cleaner-dashboard.php?setup=1');
        exit;
    }

    $updStmt = $pdo->prepare('
        UPDATE cleaner_profiles
        SET availability_status = :status,
            is_available = :is_available
        WHERE user_id = :user_id
    ');
    $updStmt->execute([
        ':status'       => $status,
        ':is_available' => $isAvailableBit,
        ':user_id'      => $userId,
    ]);

    $_SESSION['cleaner_flash_success'] = 'Your availability status is now set to "' . $allowedStatuses[$status] . '".';
} catch (Throwable $e) {
    $_SESSION['cleaner_flash_error'] = 'Could not update availability: ' . $e->getMessage();
}

header('Location: cleaner-dashboard.php');
exit;