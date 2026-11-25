<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if (!$currentUser) {
    header('Location: login.php?redirect=' . urlencode('cleaner-dashboard.php'));
    exit;
}

if ($currentUser['role'] !== 'cleaner' && $currentUser['role'] !== 'admin') {
    header('Location: ' . safilink_dashboard_url($currentUser['role']));
    exit;
}

$cleanerUserId = (int) $currentUser['id'];
$feedback = '';
$errorMsg = '';

function safilink_cleaner_dash_table_exists(PDO $pdo, string $tableName): bool
{
    $stmt = $pdo->prepare('
        SELECT COUNT(*)
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name = :table_name
    ');
    $stmt->execute([':table_name' => $tableName]);
    return (int) $stmt->fetchColumn() > 0;
}

function safilink_cleaner_dash_columns(PDO $pdo, string $tableName): array
{
    $stmt = $pdo->prepare('
        SELECT COLUMN_NAME
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = :table_name
    ');
    $stmt->execute([':table_name' => $tableName]);
    return array_flip(array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN)));
}

function safilink_upload_pfp(array $fileInput, int $userId, string $prefix, ?string &$uploadError): ?string
{
    $uploadError = null;
    if (!isset($fileInput['error']) || (int) $fileInput['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ((int) $fileInput['error'] !== UPLOAD_ERR_OK) {
        $uploadError = 'Failed to upload profile photo (upload error code ' . (int) $fileInput['error'] . ').';
        return null;
    }

    $tmpName = (string) ($fileInput['tmp_name'] ?? '');
    $sizeBytes = (int) ($fileInput['size'] ?? 0);
    if ($sizeBytes <= 0 || $sizeBytes > 5 * 1024 * 1024) {
        $uploadError = 'Profile photo must be smaller than 5 MB.';
        return null;
    }

    $imgInfo = @getimagesize($tmpName);
    if ($imgInfo === false || empty($imgInfo['mime'])) {
        $uploadError = 'Please upload a valid image file (JPG, PNG, or WEBP).';
        return null;
    }

    $ext = match (strtolower((string) $imgInfo['mime'])) {
        'image/jpeg', 'image/pjpeg' => 'jpg',
        'image/png'                 => 'png',
        'image/webp'                => 'webp',
        default                     => '',
    };

    if ($ext === '') {
        $uploadError = 'Only JPG, PNG, and WEBP images are allowed.';
        return null;
    }

    $uploadDir = __DIR__ . '/uploads';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true)) {
        $uploadError = 'Could not create uploads directory.';
        return null;
    }

    $fileName = $prefix . '_' . $userId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destPath = $uploadDir . '/' . $fileName;

    if (!move_uploaded_file($tmpName, $destPath)) {
        $uploadError = 'Could not save uploaded profile photo.';
        return null;
    }

    return 'uploads/' . $fileName;
}

$hasServicesTables = safilink_cleaner_dash_table_exists($pdo, 'cleaning_services') && safilink_cleaner_dash_table_exists($pdo, 'cleaner_services');
$allServices = [];
if ($hasServicesTables) {
    $allServices = $pdo->query('SELECT id, slug, name, default_rate FROM cleaning_services ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
}

$pStmt = $pdo->prepare("SELECT * FROM cleaner_profiles WHERE user_id = :uid LIMIT 1");
$pStmt->execute([':uid' => $cleanerUserId]);
$existingProfile = $pStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$currentPhoto = trim((string) ($existingProfile['profile_photo'] ?? ''));

// Handle profile save
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_cleaner_profile'])) {
    $displayName = trim((string) ($_POST['display_name'] ?? ''));
    $phonePrimary = trim((string) ($_POST['phone_primary'] ?? ''));
    $phoneSecondary = trim((string) ($_POST['phone_secondary'] ?? ''));
    $location = trim((string) ($_POST['location'] ?? ''));
    $bio = trim((string) ($_POST['bio'] ?? ''));
    $hourlyRate = max(0, (float) ($_POST['hourly_rate'] ?? 0));
    $availabilityStatus = strtolower(trim((string) ($_POST['availability_status'] ?? 'available')));
    if (!in_array($availabilityStatus, ['available', 'busy', 'offline'], true)) {
        $availabilityStatus = 'available';
    }
    $isAvailableInt = ($availabilityStatus === 'available') ? 1 : 0;
    $selectedServiceIds = array_map('intval', (array) ($_POST['service_ids'] ?? []));

    $uploadError = null;
    $uploadedPhoto = safilink_upload_pfp($_FILES['profile_photo'] ?? [], $cleanerUserId, 'cleaner', $uploadError);

    if ($uploadError !== null) {
        $errorMsg = $uploadError;
    } elseif ($displayName === '' || $phonePrimary === '') {
        $errorMsg = 'Display name and primary phone number are required.';
    } else {
        $finalPhoto = $uploadedPhoto !== null ? $uploadedPhoto : ($currentPhoto !== '' ? $currentPhoto : null);

        $insStmt = $pdo->prepare("
            INSERT INTO cleaner_profiles (
                user_id, display_name, phone_primary, phone_secondary,
                location, bio, hourly_rate, profile_photo,
                is_available, availability_status, profile_completed
            ) VALUES (
                :user_id, :display_name, :phone_primary, :phone_secondary,
                :location, :bio, :hourly_rate, :profile_photo,
                :is_available, :availability_status, 1
            )
            ON DUPLICATE KEY UPDATE
                display_name = VALUES(display_name),
                phone_primary = VALUES(phone_primary),
                phone_secondary = VALUES(phone_secondary),
                location = VALUES(location),
                bio = VALUES(bio),
                hourly_rate = VALUES(hourly_rate),
                profile_photo = VALUES(profile_photo),
                is_available = VALUES(is_available),
                availability_status = VALUES(availability_status),
                profile_completed = 1
        ");
        $insStmt->execute([
            ':user_id'             => $cleanerUserId,
            ':display_name'        => $displayName,
            ':phone_primary'       => $phonePrimary,
            ':phone_secondary'     => $phoneSecondary !== '' ? $phoneSecondary : null,
            ':location'            => $location !== '' ? $location : null,
            ':bio'                 => $bio !== '' ? $bio : null,
            ':hourly_rate'         => $hourlyRate,
            ':profile_photo'       => $finalPhoto,
            ':is_available'        => $isAvailableInt,
            ':availability_status' => $availabilityStatus,
        ]);

        $pdo->prepare('UPDATE users SET name = :name WHERE id = :id')
            ->execute([':name' => $displayName, ':id' => $cleanerUserId]);
        $_SESSION['name'] = $displayName;

        if ($hasServicesTables) {
            $profRowStmt = $pdo->prepare('SELECT id FROM cleaner_profiles WHERE user_id = :uid LIMIT 1');
            $profRowStmt->execute([':uid' => $cleanerUserId]);
            $profileId = (int) ($profRowStmt->fetchColumn() ?: 0);

            if ($profileId > 0) {
                $pdo->prepare('DELETE FROM cleaner_services WHERE cleaner_profile_id = :pid')
                    ->execute([':pid' => $profileId]);

                $insSvc = $pdo->prepare('INSERT IGNORE INTO cleaner_services (cleaner_profile_id, service_id) VALUES (:pid, :sid)');
                foreach ($selectedServiceIds as $sid) {
                    if ($sid > 0) {
                        $insSvc->execute([':pid' => $profileId, ':sid' => $sid]);
                    }
                }
            }
        }

        $feedback = 'Your cleaner profile and photo have been saved.';
    }
}

// Handle Approve / Decline booking request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['booking_action'])) {
    $bookingId = (int) ($_POST['booking_id'] ?? 0);
    $action = strtolower(trim((string) ($_POST['booking_action'] ?? '')));

    if ($bookingId > 0 && in_array($action, ['approve', 'decline'], true)) {
        $newStatus = $action === 'approve' ? 'approved' : 'declined';

        $chkStmt = $pdo->prepare("SELECT id, cleaner_user_id FROM bookings WHERE id = :id LIMIT 1");
        $chkStmt->execute([':id' => $bookingId]);
        $existingBooking = $chkStmt->fetch(PDO::FETCH_ASSOC);

        if (!$existingBooking) {
            $errorMsg = 'Booking #' . $bookingId . ' was not found.';
        } elseif ((int) $existingBooking['cleaner_user_id'] !== $cleanerUserId && $currentUser['role'] !== 'admin') {
            $errorMsg = 'Booking #' . $bookingId . ' is assigned to a different cleaner account.';
        } else {
            $pdo->prepare("UPDATE bookings SET status = :status WHERE id = :id")
                ->execute([':status' => $newStatus, ':id' => $bookingId]);

            $feedback = $newStatus === 'approved'
                ? 'Booking #' . $bookingId . ' has been approved and moved to Historic Bookings.'
                : 'Booking #' . $bookingId . ' has been declined and moved to Historic Bookings.';
        }
    }
}

// Handle Cleaner submitting a 5-star review & comment for a Customer on a Historic Booking
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_customer_review'])) {
    $bookingId = (int) ($_POST['booking_id'] ?? 0);
    $rating = (int) ($_POST['rating'] ?? 5);
    $comment = trim((string) ($_POST['comment'] ?? ''));

    if ($rating < 1 || $rating > 5) {
        $errorMsg = 'Please select a star rating between 1 and 5.';
    } elseif ($bookingId <= 0) {
        $errorMsg = 'Invalid booking selected for customer review.';
    } else {
        $bkCheck = $pdo->prepare("
            SELECT id, customer_user_id, cleaner_user_id, status
            FROM bookings
            WHERE id = :bid
              AND cleaner_user_id = :cid
            LIMIT 1
        ");
        $bkCheck->execute([':bid' => $bookingId, ':cid' => $cleanerUserId]);
        $bookingRow = $bkCheck->fetch(PDO::FETCH_ASSOC);

        if (!$bookingRow) {
            $errorMsg = 'Booking not found under your cleaner account.';
        } else {
            $bkStatus = strtolower(trim((string) ($bookingRow['status'] ?? '')));
            $targetCustomerId = (int) ($bookingRow['customer_user_id'] ?? 0);
            if (!in_array($bkStatus, ['approved', 'declined'], true)) {
                $errorMsg = 'You can only review customers on historic bookings (approved or declined).';
            } elseif ($targetCustomerId <= 0) {
                $errorMsg = 'This booking does not have a registered customer account to review.';
            } else {
                $exStmt = $pdo->prepare("
                    SELECT id
                    FROM customer_reviews
                    WHERE booking_id = :bid
                      AND cleaner_user_id = :cid
                    LIMIT 1
                ");
                $exStmt->execute([':bid' => $bookingId, ':cid' => $cleanerUserId]);
                $existingId = (int) ($exStmt->fetchColumn() ?: 0);

                if ($existingId > 0) {
                    $pdo->prepare("UPDATE customer_reviews SET rating = :rating, comment = :comment WHERE id = :id")
                        ->execute([
                            ':rating'  => $rating,
                            ':comment' => $comment !== '' ? $comment : null,
                            ':id'      => $existingId,
                        ]);
                    $feedback = 'Your customer review for Booking #' . $bookingId . ' has been updated (' . $rating . '/5 stars).';
                } else {
                    $pdo->prepare("
                        INSERT INTO customer_reviews (booking_id, cleaner_user_id, customer_user_id, rating, comment)
                        VALUES (:bid, :cid, :uid, :rating, :comment)
                    ")->execute([
                        ':bid'     => $bookingId,
                        ':cid'     => $cleanerUserId,
                        ':uid'     => $targetCustomerId,
                        ':rating'  => $rating,
                        ':comment' => $comment !== '' ? $comment : null,
                    ]);
                    $feedback = 'Your ' . $rating . '-star review for the customer on Booking #' . $bookingId . ' has been saved.';
                }
            }
        }
    }
}

$pStmt = $pdo->prepare("SELECT * FROM cleaner_profiles WHERE user_id = :uid LIMIT 1");
$pStmt->execute([':uid' => $cleanerUserId]);
$profile = $pStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$displayName = trim((string) ($profile['display_name'] ?? '')) ?: (string) $currentUser['name'];
$phonePrimary = trim((string) ($profile['phone_primary'] ?? ''));
$phoneSecondary = trim((string) ($profile['phone_secondary'] ?? ''));
$location = trim((string) ($profile['location'] ?? ''));
$bio = trim((string) ($profile['bio'] ?? ''));
$hourlyRate = (float) ($profile['hourly_rate'] ?? 1500);
$profilePhoto = trim((string) ($profile['profile_photo'] ?? ''));
$availabilityStatus = strtolower(trim((string) ($profile['availability_status'] ?? 'available')));
if (!in_array($availabilityStatus, ['available', 'busy', 'offline'], true)) {
    $availabilityStatus = 'available';
}

$ratingSummaryStmt = $pdo->prepare("
    SELECT COUNT(*) AS total_reviews, COALESCE(AVG(rating), 0) AS avg_rating
    FROM cleaner_reviews
    WHERE cleaner_user_id = :cid
");
$ratingSummaryStmt->execute([':cid' => $cleanerUserId]);
$ratingSummary = $ratingSummaryStmt->fetch(PDO::FETCH_ASSOC) ?: ['total_reviews' => 0, 'avg_rating' => 0];
$totalReviewsCount = (int) ($ratingSummary['total_reviews'] ?? 0);
$avgRatingValue = (float) ($ratingSummary['avg_rating'] ?? 0);

$assignedServiceIds = [];
if ($hasServicesTables && !empty($profile['id'])) {
    $asStmt = $pdo->prepare('SELECT service_id FROM cleaner_services WHERE cleaner_profile_id = :pid');
    $asStmt->execute([':pid' => (int) $profile['id']]);
    $assignedServiceIds = array_map('intval', $asStmt->fetchAll(PDO::FETCH_COLUMN));
}

$pendingRequests = [];
$historicBookings = [];

$bookingsStmt = $pdo->prepare("
    SELECT
        b.*,
        r.id AS review_id,
        r.rating AS review_rating,
        r.comment AS review_comment,
        cr.id AS cust_review_id,
        cr.rating AS cust_review_rating,
        cr.comment AS cust_review_comment
    FROM bookings b
    LEFT JOIN cleaner_reviews r ON r.booking_id = b.id AND r.cleaner_user_id = b.cleaner_user_id
    LEFT JOIN customer_reviews cr ON cr.booking_id = b.id AND cr.cleaner_user_id = b.cleaner_user_id
    WHERE b.cleaner_user_id = :cleaner_id
    ORDER BY b.id DESC
");
$bookingsStmt->execute([':cleaner_id' => $cleanerUserId]);

foreach ($bookingsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $st = strtolower(trim((string) ($row['status'] ?? 'pending')));
    if ($st === 'approved' || $st === 'declined') {
        $historicBookings[] = $row;
    } else {
        $pendingRequests[] = $row;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cleaner Dashboard | SAFILINK</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .dash-shell { max-width: 1180px; margin: 32px auto; padding: 0 20px 60px; }
        .dash-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 24px; }
        .dash-nav { display: flex; gap: 12px; flex-wrap: wrap; align-items: center; }
        .dash-nav a { text-decoration: none; font-weight: 600; color: #0f172a; padding: 8px 12px; border-radius: 8px; background: #f1f5f9; font-size: 14px; }
        .dash-nav a.signout { background: #fee2e2; color: #991b1b; }
        .dash-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 22px; margin-bottom: 24px; box-shadow: 0 4px 16px rgba(15,23,42,0.04); }
        .alert-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 16px; border-radius: 10px; margin-bottom: 18px; font-weight: 600; }
        .alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px 16px; border-radius: 10px; margin-bottom: 18px; font-weight: 600; }
        .rating-banner { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; padding: 14px 18px; border-radius: 12px; background: #f0f4f8; border: 1px solid #cbd5e1; margin-bottom: 20px; }
        .rating-score { font-size: 20px; font-weight: 800; color: #1f3a60; }
        .pfp-preview-row { display: flex; align-items: center; gap: 16px; margin-bottom: 16px; }
        .pfp-img { width: 76px; height: 76px; border-radius: 50%; object-fit: cover; border: 2px solid #cbd5e1; }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        @media (max-width: 640px) { .form-grid { grid-template-columns: 1fr; } }
        .field { margin-bottom: 12px; }
        .field label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; }
        .field input, .field select, .field textarea { width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box; font-family: inherit; }
        .services-check-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 8px; margin-top: 8px; }
        .service-check-item { display: flex; align-items: center; gap: 8px; padding: 8px 10px; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc; font-size: 13px; }
        .btn-save { margin-top: 12px; background: #1f3a60; color: #fff; border: none; padding: 11px 20px; border-radius: 8px; font-weight: 700; cursor: pointer; }
        .booking-table { width: 100%; border-collapse: collapse; margin-top: 12px; font-size: 14px; }
        .booking-table th, .booking-table td { text-align: left; padding: 12px 10px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        .booking-table th { font-size: 12px; text-transform: uppercase; color: #64748b; letter-spacing: 0.04em; }
        .badge { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; }
        .badge-pending { background: #fef3c7; color: #92400e; }
        .badge-approved { background: #d1fae5; color: #065f46; }
        .badge-declined { background: #fee2e2; color: #991b1b; }
        .action-row { display: flex; gap: 8px; flex-wrap: wrap; }
        .btn-approve { background: #047857; color: #fff; border: none; padding: 7px 12px; border-radius: 8px; font-weight: 700; cursor: pointer; font-size: 13px; }
        .btn-decline { background: #b91c1c; color: #fff; border: none; padding: 7px 12px; border-radius: 8px; font-weight: 700; cursor: pointer; font-size: 13px; }
        .review-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 10px; max-width: 240px; }
        .review-stars { font-weight: 700; color: #1f3a60; font-size: 13px; }
        .review-comment { margin: 4px 0 0; font-size: 13px; color: #334155; }
        .no-review-text { color: #94a3b8; font-size: 13px; font-style: italic; }
        .review-form { display: flex; flex-direction: column; gap: 6px; min-width: 210px; }
        .review-form select, .review-form textarea { width: 100%; padding: 6px 8px; border: 1px solid #cbd5e1; border-radius: 7px; font-size: 12px; font-family: inherit; box-sizing: border-box; }
        .btn-review { align-self: flex-start; background: #1f3a60; color: #fff; border: none; padding: 6px 11px; border-radius: 7px; font-size: 12px; font-weight: 700; cursor: pointer; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="dash-shell">
    <div class="dash-top">
        <div>
            <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">SAFILINK Cleaner Workspace</p>
            <h1 style="margin: 4px 0 0; font-size: 26px;">Welcome, <?php echo htmlspecialchars($displayName); ?></h1>
        </div>
        <nav class="dash-nav" aria-label="Cleaner navigation">
            <a href="index.php">Home</a>
            <a href="find-cleaner.php">Find a Cleaner</a>
            <a href="all-cleaners.php">All Professionals</a>
            <a href="booking.php">Book a Service</a>
            <?php echo safilink_notification_nav_link($pdo, $currentUser); ?>
            <a href="logout.php" class="signout">Sign Out</a>
        </nav>
    </div>

    <div class="rating-banner">
        <div>
            <div class="rating-score">
                <?php if ($totalReviewsCount > 0): ?>
                    ★ <?php echo number_format($avgRatingValue, 1); ?> / 5.0 Average Rating
                <?php else: ?>
                    ★ New Cleaner (No ratings yet)
                <?php endif; ?>
            </div>
            <div style="font-size: 13px; color: #475569; margin-top: 2px;">
                Based on <?php echo $totalReviewsCount; ?> customer <?php echo $totalReviewsCount === 1 ? 'review' : 'reviews'; ?>
            </div>
        </div>
        <div style="font-size: 13px; font-weight: 600; color: #1f3a60;">
            Status: <?php echo htmlspecialchars(ucfirst($availabilityStatus)); ?> · Rate: KSh <?php echo number_format($hourlyRate, 0); ?>/hr
        </div>
    </div>

    <?php if ($feedback !== ''): ?><div class="alert-ok"><?php echo htmlspecialchars($feedback); ?></div><?php endif; ?>
    <?php if ($errorMsg !== ''): ?><div class="alert-err"><?php echo htmlspecialchars($errorMsg); ?></div><?php endif; ?>

    <div class="dash-card">
        <h2 style="margin: 0 0 14px; font-size: 20px;">Edit Cleaner Profile &amp; Photo</h2>
        <form method="POST" action="cleaner-dashboard.php" enctype="multipart/form-data">
            <div class="pfp-preview-row">
                <?php if ($profilePhoto !== ''): ?>
                    <img src="<?php echo htmlspecialchars($profilePhoto); ?>" alt="<?php echo htmlspecialchars($displayName); ?>" class="pfp-img" onerror="this.style.display='none';">
                <?php endif; ?>
                <div class="field" style="margin: 0; flex: 1;">
                    <label for="profilePhoto">Profile Photo (JPG, PNG, WEBP)</label>
                    <input type="file" id="profilePhoto" name="profile_photo" accept="image/jpeg,image/png,image/webp">
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="displayName">Display Name *</label>
                    <input type="text" id="displayName" name="display_name" value="<?php echo htmlspecialchars($displayName); ?>" required>
                </div>
                <div class="field">
                    <label for="availabilityStatus">Availability Status *</label>
                    <select id="availabilityStatus" name="availability_status">
                        <option value="available" <?php echo $availabilityStatus === 'available' ? 'selected' : ''; ?>>Available Now</option>
                        <option value="busy" <?php echo $availabilityStatus === 'busy' ? 'selected' : ''; ?>>Busy</option>
                        <option value="offline" <?php echo $availabilityStatus === 'offline' ? 'selected' : ''; ?>>Offline</option>
                    </select>
                </div>
                <div class="field">
                    <label for="phonePrimary">Primary Phone Number *</label>
                    <input type="text" id="phonePrimary" name="phone_primary" value="<?php echo htmlspecialchars($phonePrimary); ?>" required>
                </div>
                <div class="field">
                    <label for="phoneSecondary">Secondary Phone Number (Optional)</label>
                    <input type="text" id="phoneSecondary" name="phone_secondary" value="<?php echo htmlspecialchars($phoneSecondary); ?>">
                </div>
                <div class="field">
                    <label for="location">Location / Area</label>
                    <input type="text" id="location" name="location" value="<?php echo htmlspecialchars($location); ?>">
                </div>
                <div class="field">
                    <label for="hourlyRate">Hourly Rate (KSh)</label>
                    <input type="number" id="hourlyRate" name="hourly_rate" step="50" min="0" value="<?php echo htmlspecialchars((string) $hourlyRate); ?>">
                </div>
            </div>

            <div class="field">
                <label for="bio">Bio / Experience Summary</label>
                <textarea id="bio" name="bio" rows="3"><?php echo htmlspecialchars($bio); ?></textarea>
            </div>

            <?php if (!empty($allServices)): ?>
                <div class="field">
                    <label>Services You Offer</label>
                    <div class="services-check-grid">
                        <?php foreach ($allServices as $svc): ?>
                            <?php $sid = (int) $svc['id']; ?>
                            <label class="service-check-item">
                                <input type="checkbox" name="service_ids[]" value="<?php echo $sid; ?>" <?php echo in_array($sid, $assignedServiceIds, true) ? 'checked' : ''; ?>>
                                <span><?php echo htmlspecialchars((string) $svc['name']); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <button type="submit" name="save_cleaner_profile" value="1" class="btn-save">Save Cleaner Profile</button>
        </form>
    </div>

    <!-- PENDING BOOKING REQUESTS -->
    <div class="dash-card" id="pending-bookings">
        <h2 style="margin: 0 0 6px; font-size: 20px;">Incoming Booking Requests</h2>
        <?php if (empty($pendingRequests)): ?>
            <p style="color: #64748b; font-size: 14px; margin: 12px 0 0;">No pending booking requests at the moment.</p>
        <?php else: ?>
            <div style="overflow-x: auto;">
                <table class="booking-table">
                    <thead>
                        <tr>
                            <th>Client</th>
                            <th>Service</th>
                            <th>Date &amp; Time</th>
                            <th>Location</th>
                            <th>Status</th>
                            <th>Response</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pendingRequests as $req): ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars((string) $req['customer_name']); ?></strong><br>
                                    <span style="color: #64748b; font-size: 12px;"><?php echo htmlspecialchars((string) $req['customer_phone']); ?></span>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars(ucwords(str_replace('-', ' ', (string) $req['service_slug']))); ?>
                                    <br><small style="color: #64748b;">KSh <?php echo number_format((float) ($req['estimated_total'] ?? 0), 0); ?></small>
                                </td>
                                <td><?php echo htmlspecialchars((string) ($req['preferred_date'] ?? '')); ?> <?php echo htmlspecialchars((string) ($req['preferred_time'] ?? '')); ?></td>
                                <td><?php echo htmlspecialchars((string) ($req['location'] ?? '')); ?></td>
                                <td><span class="badge badge-pending">Pending</span></td>
                                <td>
                                    <form method="POST" action="cleaner-dashboard.php" class="action-row">
                                        <input type="hidden" name="booking_id" value="<?php echo (int) $req['id']; ?>">
                                        <button type="submit" name="booking_action" value="approve" class="btn-approve">Approve</button>
                                        <button type="submit" name="booking_action" value="decline" class="btn-decline">Decline</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- HISTORIC BOOKINGS + RATE CUSTOMER -->
    <div class="dash-card" id="historic-bookings">
        <h2 style="margin: 0 0 6px; font-size: 20px;">Historic Bookings &amp; Customer Reviews</h2>
        <p style="margin: 0 0 14px; color: #64748b; font-size: 14px;">
            View customer reviews left for you and rate your customers (1–5 stars + comment) on approved or declined bookings.
        </p>

        <?php if (empty($historicBookings)): ?>
            <p style="color: #64748b; font-size: 14px; margin: 12px 0 0;">No historic bookings yet.</p>
        <?php else: ?>
            <div style="overflow-x: auto;">
                <table class="booking-table">
                    <thead>
                        <tr>
                            <th>Client</th>
                            <th>Service &amp; Date</th>
                            <th>Response Status</th>
                            <th>Customer's Review of You</th>
                            <th>Rate Customer (5-Star &amp; Comment)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($historicBookings as $hist): ?>
                            <?php
                            $st = strtolower(trim((string) ($hist['status'] ?? 'approved')));
                            $statusLabel = $st === 'approved' ? 'Booking Approved' : 'Booking Declined';
                            $hasRev = !empty($hist['review_id']);
                            $revStars = (int) ($hist['review_rating'] ?? 0);
                            $revComment = trim((string) ($hist['review_comment'] ?? ''));

                            $hasCustRev = !empty($hist['cust_review_id']);
                            $custRevStars = (int) ($hist['cust_review_rating'] ?? 5);
                            if ($custRevStars < 1 || $custRevStars > 5) $custRevStars = 5;
                            $custRevComment = (string) ($hist['cust_review_comment'] ?? '');
                            ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars((string) $hist['customer_name']); ?></strong><br>
                                    <span style="color: #64748b; font-size: 12px;"><?php echo htmlspecialchars((string) $hist['customer_phone']); ?></span>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars(ucwords(str_replace('-', ' ', (string) $hist['service_slug']))); ?><br>
                                    <small style="color: #64748b;"><?php echo htmlspecialchars((string) ($hist['preferred_date'] ?? '')); ?> <?php echo htmlspecialchars((string) ($hist['preferred_time'] ?? '')); ?></small>
                                </td>
                                <td>
                                    <span class="badge badge-<?php echo htmlspecialchars($st); ?>"><?php echo htmlspecialchars($statusLabel); ?></span>
                                </td>
                                <td>
                                    <?php if ($hasRev): ?>
                                        <div class="review-box">
                                            <div class="review-stars">★ <?php echo $revStars; ?> / 5</div>
                                            <?php if ($revComment !== ''): ?>
                                                <p class="review-comment"><?php echo htmlspecialchars($revComment); ?></p>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="no-review-text">No review yet</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ((int) ($hist['customer_user_id'] ?? 0) > 0): ?>
                                        <form method="POST" action="cleaner-dashboard.php#historic-bookings" class="review-form">
                                            <input type="hidden" name="booking_id" value="<?php echo (int) $hist['id']; ?>">
                                            <select name="rating" aria-label="Customer rating">
                                                <option value="5" <?php echo $custRevStars === 5 ? 'selected' : ''; ?>>★★★★★ (5 - Excellent)</option>
                                                <option value="4" <?php echo $custRevStars === 4 ? 'selected' : ''; ?>>★★★★☆ (4 - Good)</option>
                                                <option value="3" <?php echo $custRevStars === 3 ? 'selected' : ''; ?>>★★★☆☆ (3 - Average)</option>
                                                <option value="2" <?php echo $custRevStars === 2 ? 'selected' : ''; ?>>★★☆☆☆ (2 - Fair)</option>
                                                <option value="1" <?php echo $custRevStars === 1 ? 'selected' : ''; ?>>★☆☆☆☆ (1 - Poor)</option>
                                            </select>
                                            <textarea name="comment" rows="2" maxlength="300" placeholder="Leave a review for this customer..."><?php echo htmlspecialchars($custRevComment); ?></textarea>
                                            <div style="display: flex; align-items: center; gap: 6px;">
                                                <button type="submit" name="submit_customer_review" value="1" class="btn-review">
                                                    <?php echo $hasCustRev ? 'Update Review' : 'Submit Review'; ?>
                                                </button>
                                                <?php if ($hasCustRev): ?>
                                                    <span style="font-size: 11px; color: #047857; font-weight: 700;">★ <?php echo $custRevStars; ?>/5 saved</span>
                                                <?php endif; ?>
                                            </div>
                                        </form>
                                    <?php else: ?>
                                        <span class="no-review-text">Guest booking</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
</body>
</html>