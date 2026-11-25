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

$cleanerUserId = (int) $_SESSION['user_id'];
$bookingId = (int) ($_POST['booking_id'] ?? 0);
$action = trim((string) ($_POST['action'] ?? ''));

if ($bookingId <= 0 || $action !== 'complete') {
    $_SESSION['cleaner_flash_error'] = 'Invalid booking update request.';
    header('Location: cleaner-dashboard.php');
    exit;
}

try {
    $stmt = $pdo->prepare('
        UPDATE bookings
        SET status = :new_status,
            completed_at = NOW()
        WHERE id = :id
          AND cleaner_user_id = :cleaner_user_id
          AND status IN (\'pending\', \'confirmed\')
    ');
    $stmt->execute([
        ':new_status'      => 'completed',
        ':id'              => $bookingId,
        ':cleaner_user_id' => $cleanerUserId,
    ]);

    if ($stmt->rowCount() > 0) {
        $_SESSION['cleaner_flash_success'] = 'Booking #' . $bookingId . ' has been confirmed as completed.';
    } else {
        $_SESSION['cleaner_flash_error'] = 'Booking could not be updated (it may already be completed or unavailable).';
    }
} catch (Throwable $e) {
    $_SESSION['cleaner_flash_error'] = 'Error updating booking status: ' . $e->getMessage();
}

header('Location: cleaner-dashboard.php');
exit;