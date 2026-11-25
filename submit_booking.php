<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: booking.php');
    exit;
}

if (!$currentUser) {
    header('Location: login.php?redirect=' . urlencode('booking.php?resume=1'));
    exit;
}

$requesterId = (int) $currentUser['id'];
$cleanerUserId = (int) ($_POST['cleaner_user_id'] ?? 0);
$serviceSlug = strtolower(trim((string) ($_POST['service_slug'] ?? '')));
$preferredDate = trim((string) ($_POST['preferred_date'] ?? ''));
$preferredTime = trim((string) ($_POST['preferred_time'] ?? ''));
$customerName = trim((string) ($_POST['customer_name'] ?? $currentUser['name']));
$customerPhone = trim((string) ($_POST['customer_phone'] ?? ''));
$customerEmail = trim((string) ($_POST['customer_email'] ?? $currentUser['email']));
$location = trim((string) ($_POST['location'] ?? ''));
$county = trim((string) ($_POST['county'] ?? ''));
$notes = trim((string) ($_POST['notes'] ?? ''));
$estimatedTotal = max(0, (float) ($_POST['estimated_total'] ?? 0));

$fullLocation = $location !== '' && $county !== '' && stripos($location, $county) === false
    ? ($location . ', ' . $county)
    : $location;

if ($cleanerUserId <= 0 || $serviceSlug === '' || $preferredDate === '' || $preferredTime === '' || $fullLocation === '') {
    header('Location: booking.php?error=missing_fields');
    exit;
}

// Verify cleaner exists and is not blocked
$clnStmt = $pdo->prepare("
    SELECT u.id, COALESCE(cp.hourly_rate, 0) AS hourly_rate
    FROM users u
    LEFT JOIN cleaner_profiles cp ON cp.user_id = u.id
    WHERE u.id = :cid
      AND u.role = 'cleaner'
      AND u.is_blocked = 0
    LIMIT 1
");
$clnStmt->execute([':cid' => $cleanerUserId]);
$cleanerRow = $clnStmt->fetch(PDO::FETCH_ASSOC);

if (!$cleanerRow) {
    header('Location: booking.php?error=invalid_cleaner');
    exit;
}

if ($estimatedTotal <= 0) {
    $estimatedTotal = (float) ($cleanerRow['hourly_rate'] ?? 0);
}

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS bookings (
            id INT(11) NOT NULL AUTO_INCREMENT,
            customer_user_id INT(11) NOT NULL,
            cleaner_user_id INT(11) NOT NULL,
            service_slug VARCHAR(100) NOT NULL,
            preferred_date DATE NOT NULL,
            preferred_time VARCHAR(20) NOT NULL,
            customer_name VARCHAR(150) NOT NULL,
            customer_phone VARCHAR(50) NOT NULL,
            customer_email VARCHAR(150) NOT NULL,
            location VARCHAR(255) NOT NULL,
            notes TEXT NULL,
            estimated_total DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            status ENUM('pending', 'approved', 'declined') NOT NULL DEFAULT 'pending',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_booking_customer (customer_user_id),
            KEY idx_booking_cleaner (cleaner_user_id),
            KEY idx_booking_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $ins = $pdo->prepare("
        INSERT INTO bookings (
            customer_user_id, cleaner_user_id, service_slug,
            preferred_date, preferred_time, customer_name,
            customer_phone, customer_email, location, notes,
            estimated_total, status
        ) VALUES (
            :customer_user_id, :cleaner_user_id, :service_slug,
            :preferred_date, :preferred_time, :customer_name,
            :customer_phone, :customer_email, :location, :notes,
            :estimated_total, 'pending'
        )
    ");
    $ins->execute([
        ':customer_user_id' => $requesterId,
        ':cleaner_user_id'  => $cleanerUserId,
        ':service_slug'     => $serviceSlug,
        ':preferred_date'   => $preferredDate,
        ':preferred_time'   => $preferredTime,
        ':customer_name'    => $customerName,
        ':customer_phone'   => $customerPhone,
        ':customer_email'   => $customerEmail,
        ':location'         => $fullLocation,
        ':notes'            => $notes !== '' ? $notes : null,
        ':estimated_total'  => $estimatedTotal,
    ]);

    $_SESSION['flash_success'] = 'Your booking request has been sent to the cleaner.';
    header('Location: index.php?booking_sent=1');
    exit;
} catch (Throwable $e) {
    header('Location: booking.php?error=save_failed');
    exit;
}