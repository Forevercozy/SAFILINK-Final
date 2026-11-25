<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

if (!$currentUser) {
    header('Location: login.php?redirect=' . urlencode('customer-dashboard.php'));
    exit;
}

if ($currentUser['role'] !== 'customer' && $currentUser['role'] !== 'admin') {
    header('Location: ' . safilink_dashboard_url($currentUser['role']));
    exit;
}

$customerUserId = (int) $currentUser['id'];
$feedback = '';
$errorMsg = '';

function safilink_cust_upload_pfp(array $fileInput, int $userId, ?string &$uploadError): ?string
{
    $uploadError = null;
    if (!isset($fileInput['error']) || (int) $fileInput['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ((int) $fileInput['error'] !== UPLOAD_ERR_OK) {
        $uploadError = 'Failed to upload profile photo (error code ' . (int) $fileInput['error'] . ').';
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

    $fileName = 'customer_' . $userId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destPath = $uploadDir . '/' . $fileName;

    if (!move_uploaded_file($tmpName, $destPath)) {
        $uploadError = 'Could not save uploaded profile photo.';
        return null;
    }

    return 'uploads/' . $fileName;
}

$pStmt = $pdo->prepare("SELECT * FROM customer_profiles WHERE user_id = :uid LIMIT 1");
$pStmt->execute([':uid' => $customerUserId]);
$existingProfile = $pStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$currentPhoto = trim((string) ($existingProfile['profile_photo'] ?? ''));

// Handle profile update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_profile'])) {
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $emailVal = strtolower(trim((string) ($_POST['email'] ?? (string) $currentUser['email'])));
    $phonePrimary = trim((string) ($_POST['phone_primary'] ?? ''));
    $phoneSecondary = trim((string) ($_POST['phone_secondary'] ?? ''));
    $location = trim((string) ($_POST['location'] ?? ''));

    $uploadError = null;
    $uploadedPhoto = safilink_cust_upload_pfp($_FILES['profile_photo'] ?? [], $customerUserId, $uploadError);

    if ($uploadError !== null) {
        $errorMsg = $uploadError;
    } elseif ($fullName === '' || $phonePrimary === '') {
        $errorMsg = 'Full name and primary phone number are required.';
    } else {
        $finalPhoto = $uploadedPhoto !== null ? $uploadedPhoto : ($currentPhoto !== '' ? $currentPhoto : null);

        $stmt = $pdo->prepare("
            INSERT INTO customer_profiles (
                user_id, full_name, email, phone_primary, phone_secondary, location, profile_photo, profile_completed
            ) VALUES (
                :uid, :full_name, :email, :phone_primary, :phone_secondary, :location, :profile_photo, 1
            )
            ON DUPLICATE KEY UPDATE
                full_name = VALUES(full_name),
                email = VALUES(email),
                phone_primary = VALUES(phone_primary),
                phone_secondary = VALUES(phone_secondary),
                location = VALUES(location),
                profile_photo = VALUES(profile_photo),
                profile_completed = 1
        ");
        $stmt->execute([
            ':uid'             => $customerUserId,
            ':full_name'       => $fullName,
            ':email'           => $emailVal !== '' ? $emailVal : (string) $currentUser['email'],
            ':phone_primary'   => $phonePrimary,
            ':phone_secondary' => $phoneSecondary !== '' ? $phoneSecondary : null,
            ':location'        => $location !== '' ? $location : null,
            ':profile_photo'   => $finalPhoto,
        ]);

        $pdo->prepare('UPDATE users SET name = :name WHERE id = :id')
            ->execute([':name' => $fullName, ':id' => $customerUserId]);
        $_SESSION['name'] = $fullName;

        $feedback = 'Your customer profile and photo have been saved.';
    }
}

// Handle customer submitting a 5-star review for cleaner on historic bookings
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_review'])) {
    $bookingId = (int) ($_POST['booking_id'] ?? 0);
    $rating = (int) ($_POST['rating'] ?? 5);
    $comment = trim((string) ($_POST['comment'] ?? ''));

    if ($rating < 1 || $rating > 5) {
        $errorMsg = 'Please select a star rating between 1 and 5.';
    } elseif ($bookingId <= 0) {
        $errorMsg = 'Invalid booking selected for review.';
    } else {
        $bkCheck = $pdo->prepare("
            SELECT id, customer_user_id, cleaner_user_id, status
            FROM bookings
            WHERE id = :bid
              AND customer_user_id = :uid
            LIMIT 1
        ");
        $bkCheck->execute([':bid' => $bookingId, ':uid' => $customerUserId]);
        $bookingRow = $bkCheck->fetch(PDO::FETCH_ASSOC);

        if (!$bookingRow) {
            $errorMsg = 'Booking not found under your account.';
        } else {
            $bkStatus = strtolower(trim((string) ($bookingRow['status'] ?? '')));
            if (!in_array($bkStatus, ['approved', 'declined'], true)) {
                $errorMsg = 'You can only review historic bookings that have been approved or declined.';
            } else {
                $targetCleanerId = (int) $bookingRow['cleaner_user_id'];

                $existingRevStmt = $pdo->prepare("
                    SELECT id
                    FROM cleaner_reviews
                    WHERE booking_id = :bid
                      AND customer_user_id = :uid
                    LIMIT 1
                ");
                $existingRevStmt->execute([':bid' => $bookingId, ':uid' => $customerUserId]);
                $existingRevId = (int) ($existingRevStmt->fetchColumn() ?: 0);

                if ($existingRevId > 0) {
                    $pdo->prepare("UPDATE cleaner_reviews SET rating = :rating, comment = :comment WHERE id = :id")
                        ->execute([
                            ':rating'  => $rating,
                            ':comment' => $comment !== '' ? $comment : null,
                            ':id'      => $existingRevId,
                        ]);
                    $feedback = 'Your review for Booking #' . $bookingId . ' has been updated (' . $rating . '/5 stars).';
                } else {
                    $pdo->prepare("
                        INSERT INTO cleaner_reviews (booking_id, customer_user_id, cleaner_user_id, rating, comment)
                        VALUES (:booking_id, :customer_user_id, :cleaner_user_id, :rating, :comment)
                    ")->execute([
                        ':booking_id'       => $bookingId,
                        ':customer_user_id' => $customerUserId,
                        ':cleaner_user_id'  => $targetCleanerId,
                        ':rating'           => $rating,
                        ':comment'          => $comment !== '' ? $comment : null,
                    ]);
                    $feedback = 'Thank you! Your ' . $rating . '-star review for Booking #' . $bookingId . ' has been saved.';
                }
            }
        }
    }
}

$pStmt = $pdo->prepare("SELECT * FROM customer_profiles WHERE user_id = :uid LIMIT 1");
$pStmt->execute([':uid' => $customerUserId]);
$profile = $pStmt->fetch(PDO::FETCH_ASSOC) ?: [
    'full_name'       => (string) $currentUser['name'],
    'email'           => (string) $currentUser['email'],
    'phone_primary'   => '',
    'phone_secondary' => '',
    'location'        => '',
    'profile_photo'   => '',
];
$profilePhoto = trim((string) ($profile['profile_photo'] ?? ''));

// Customer's own average rating from cleaners
$custRatingStmt = $pdo->prepare("
    SELECT COUNT(*) AS total_reviews, COALESCE(AVG(rating), 0) AS avg_rating
    FROM customer_reviews
    WHERE customer_user_id = :uid
");
$custRatingStmt->execute([':uid' => $customerUserId]);
$custRatingSummary = $custRatingStmt->fetch(PDO::FETCH_ASSOC) ?: ['total_reviews' => 0, 'avg_rating' => 0];
$custTotalReviews = (int) ($custRatingSummary['total_reviews'] ?? 0);
$custAvgRating = (float) ($custRatingSummary['avg_rating'] ?? 0);

// Fetch bookings + customer's review of cleaner + cleaner's review of customer
$myBookingsStmt = $pdo->prepare("
    SELECT
        b.*,
        COALESCE(NULLIF(TRIM(cp.display_name), ''), u.name, 'Cleaner') AS cleaner_name,
        COALESCE(cp.phone_primary, '') AS cleaner_phone,
        r.id AS review_id,
        r.rating AS review_rating,
        r.comment AS review_comment,
        cr.id AS cleaner_review_of_cust_id,
        cr.rating AS cleaner_review_of_cust_rating,
        cr.comment AS cleaner_review_of_cust_comment
    FROM bookings b
    LEFT JOIN users u ON u.id = b.cleaner_user_id
    LEFT JOIN cleaner_profiles cp ON cp.user_id = u.id
    LEFT JOIN cleaner_reviews r ON r.booking_id = b.id AND r.customer_user_id = b.customer_user_id
    LEFT JOIN customer_reviews cr ON cr.booking_id = b.id AND cr.customer_user_id = b.customer_user_id
    WHERE b.customer_user_id = :customer_id
    ORDER BY b.id DESC
");
$myBookingsStmt->execute([':customer_id' => $customerUserId]);

$pendingBookings = [];
$historicBookings = [];

foreach ($myBookingsStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
    $st = strtolower(trim((string) ($b['status'] ?? 'pending')));
    if ($st === 'approved' || $st === 'declined') {
        $historicBookings[] = $b;
    } else {
        $pendingBookings[] = $b;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Dashboard | SAFILINK</title>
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
        .rating-score { font-size: 19px; font-weight: 800; color: #1f3a60; }
        .pfp-preview-row { display: flex; align-items: center; gap: 16px; margin-bottom: 16px; }
        .pfp-img { width: 76px; height: 76px; border-radius: 50%; object-fit: cover; border: 2px solid #cbd5e1; }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        @media (max-width: 640px) { .form-grid { grid-template-columns: 1fr; } }
        .field label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; }
        .field input { width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box; }
        .btn-save { margin-top: 14px; background: #1f3a60; color: #fff; border: none; padding: 11px 20px; border-radius: 8px; font-weight: 700; cursor: pointer; }
        .booking-table { width: 100%; border-collapse: collapse; margin-top: 12px; font-size: 14px; }
        .booking-table th, .booking-table td { text-align: left; padding: 12px 10px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        .booking-table th { font-size: 12px; text-transform: uppercase; color: #64748b; letter-spacing: 0.04em; }
        .badge { display: inline-block; padding: 5px 11px; border-radius: 999px; font-size: 12px; font-weight: 700; }
        .badge-pending { background: #fef3c7; color: #92400e; }
        .badge-approved { background: #d1fae5; color: #065f46; }
        .badge-declined { background: #fee2e2; color: #991b1b; }
        .review-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 10px; max-width: 220px; }
        .review-stars { font-weight: 700; color: #1f3a60; font-size: 13px; }
        .review-comment { margin: 4px 0 0; font-size: 13px; color: #334155; }
        .no-review-text { color: #94a3b8; font-size: 13px; font-style: italic; }
        .review-form { display: flex; flex-direction: column; gap: 8px; min-width: 210px; }
        .review-form select, .review-form textarea { width: 100%; padding: 7px 9px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 13px; font-family: inherit; box-sizing: border-box; }
        .btn-review { align-self: flex-start; background: #1f3a60; color: #fff; border: none; padding: 6px 12px; border-radius: 7px; font-size: 12px; font-weight: 700; cursor: pointer; }
        .review-saved-note { font-size: 12px; color: #047857; font-weight: 600; }
    </style>
</head>
<body style="background: #f8fafc; color: #0f172a; margin: 0;">
<div class="dash-shell">
    <div class="dash-top">
        <div>
            <p style="margin: 0; font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase;">SAFILINK Customer Dashboard</p>
            <h1 style="margin: 4px 0 0; font-size: 26px;">Hello, <?php echo htmlspecialchars((string) ($profile['full_name'] ?: $currentUser['name'])); ?></h1>
        </div>
        <nav class="dash-nav" aria-label="Customer navigation">
            <a href="index.php">Home</a>
            <a href="find-cleaner.php">Find a Cleaner</a>
            <a href="all-cleaners.php">All Professionals</a>
            <a href="booking.php">New Booking</a>
            <?php echo safilink_notification_nav_link($pdo, $currentUser); ?>
            <a href="logout.php" class="signout">Sign Out</a>
        </nav>
    </div>

    <div class="rating-banner">
        <div>
            <div class="rating-score">
                <?php if ($custTotalReviews > 0): ?>
                    ★ <?php echo number_format($custAvgRating, 1); ?> / 5.0 Customer Rating
                <?php else: ?>
                    ★ New Customer (No cleaner reviews yet)
                <?php endif; ?>
            </div>
            <div style="font-size: 13px; color: #475569; margin-top: 2px;">
                Based on <?php echo $custTotalReviews; ?> cleaner <?php echo $custTotalReviews === 1 ? 'review' : 'reviews'; ?>
            </div>
        </div>
    </div>

    <?php if ($feedback !== ''): ?><div class="alert-ok"><?php echo htmlspecialchars($feedback); ?></div><?php endif; ?>
    <?php if ($errorMsg !== ''): ?><div class="alert-err"><?php echo htmlspecialchars($errorMsg); ?></div><?php endif; ?>

    <!-- ACTIVE / PENDING BOOKINGS -->
    <div class="dash-card" id="active-bookings">
        <h2 style="margin: 0 0 6px; font-size: 20px;">Active Booking Requests</h2>
        <?php if (empty($pendingBookings)): ?>
            <p style="color: #64748b; font-size: 14px;">
                No pending booking requests. <a href="booking.php" style="font-weight: 700; color: #0f172a;">Book a cleaner now →</a>
            </p>
        <?php else: ?>
            <div style="overflow-x: auto;">
                <table class="booking-table">
                    <thead>
                        <tr>
                            <th>Cleaner</th>
                            <th>Service</th>
                            <th>Date &amp; Time</th>
                            <th>Location</th>
                            <th>Est. Total</th>
                            <th>Response Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pendingBookings as $b): ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars((string) $b['cleaner_name']); ?></strong>
                                    <?php if (!empty($b['cleaner_phone'])): ?>
                                        <br><span style="color: #64748b; font-size: 12px;"><?php echo htmlspecialchars((string) $b['cleaner_phone']); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars(ucwords(str_replace('-', ' ', (string) $b['service_slug']))); ?></td>
                                <td><?php echo htmlspecialchars((string) ($b['preferred_date'] ?? '')); ?> <?php echo htmlspecialchars((string) ($b['preferred_time'] ?? '')); ?></td>
                                <td><?php echo htmlspecialchars((string) ($b['location'] ?? '')); ?></td>
                                <td><strong>KSh <?php echo number_format((float) ($b['estimated_total'] ?? 0), 0); ?></strong></td>
                                <td><span class="badge badge-pending">Pending Cleaner Response</span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- HISTORIC BOOKINGS + REVIEWS BOTH WAYS -->
    <div class="dash-card" id="historic-bookings">
        <h2 style="margin: 0 0 6px; font-size: 20px;">Historic Bookings</h2>
        <p style="margin: 0 0 12px; color: #64748b; font-size: 14px;">
            See your cleaner's review of you and leave your 5-star review and comment for the cleaner.
        </p>

        <?php if (empty($historicBookings)): ?>
            <p style="color: #64748b; font-size: 14px;">No historic bookings yet.</p>
        <?php else: ?>
            <div style="overflow-x: auto;">
                <table class="booking-table">
                    <thead>
                        <tr>
                            <th>Cleaner</th>
                            <th>Service &amp; Date</th>
                            <th>Response Status</th>
                            <th>Cleaner's Review of You</th>
                            <th>Your Review of Cleaner</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($historicBookings as $h): ?>
                            <?php
                            $st = strtolower(trim((string) ($h['status'] ?? 'approved')));
                            $cleanerLabel = trim((string) ($h['cleaner_name'] ?? 'the cleaner'));
                            $responseText = $st === 'approved'
                                ? 'Booking Approved by ' . $cleanerLabel
                                : 'Booking Declined by ' . $cleanerLabel;

                            $hasReview = !empty($h['review_id']);
                            $savedRating = (int) ($h['review_rating'] ?? 5);
                            if ($savedRating < 1 || $savedRating > 5) $savedRating = 5;
                            $savedComment = (string) ($h['review_comment'] ?? '');

                            $hasCleanerReview = !empty($h['cleaner_review_of_cust_id']);
                            $cleanerStars = (int) ($h['cleaner_review_of_cust_rating'] ?? 0);
                            $cleanerComment = trim((string) ($h['cleaner_review_of_cust_comment'] ?? ''));
                            ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars($cleanerLabel); ?></strong>
                                    <?php if (!empty($h['cleaner_phone'])): ?>
                                        <br><span style="color: #64748b; font-size: 12px;"><?php echo htmlspecialchars((string) $h['cleaner_phone']); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars(ucwords(str_replace('-', ' ', (string) $h['service_slug']))); ?>
                                    <br><small style="color: #64748b;"><?php echo htmlspecialchars((string) ($h['preferred_date'] ?? '')); ?> <?php echo htmlspecialchars((string) ($h['preferred_time'] ?? '')); ?></small>
                                </td>
                                <td>
                                    <span class="badge badge-<?php echo htmlspecialchars($st); ?>"><?php echo htmlspecialchars($responseText); ?></span>
                                </td>
                                <td>
                                    <?php if ($hasCleanerReview): ?>
                                        <div class="review-box">
                                            <div class="review-stars">★ <?php echo $cleanerStars; ?> / 5</div>
                                            <?php if ($cleanerComment !== ''): ?>
                                                <p class="review-comment"><?php echo htmlspecialchars($cleanerComment); ?></p>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="no-review-text">No review from cleaner yet</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <form method="POST" action="customer-dashboard.php#historic-bookings" class="review-form">
                                        <input type="hidden" name="booking_id" value="<?php echo (int) $h['id']; ?>">
                                        <select name="rating" aria-label="Star rating">
                                            <option value="5" <?php echo $savedRating === 5 ? 'selected' : ''; ?>>★★★★★ (5 - Excellent)</option>
                                            <option value="4" <?php echo $savedRating === 4 ? 'selected' : ''; ?>>★★★★☆ (4 - Good)</option>
                                            <option value="3" <?php echo $savedRating === 3 ? 'selected' : ''; ?>>★★★☆☆ (3 - Average)</option>
                                            <option value="2" <?php echo $savedRating === 2 ? 'selected' : ''; ?>>★★☆☆☆ (2 - Fair)</option>
                                            <option value="1" <?php echo $savedRating === 1 ? 'selected' : ''; ?>>★☆☆☆☆ (1 - Poor)</option>
                                        </select>
                                        <textarea name="comment" rows="2" maxlength="300" placeholder="Write a short comment..."><?php echo htmlspecialchars($savedComment); ?></textarea>
                                        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                            <button type="submit" name="submit_review" value="1" class="btn-review">
                                                <?php echo $hasReview ? 'Update Review' : 'Submit Review'; ?>
                                            </button>
                                            <?php if ($hasReview): ?>
                                                <span class="review-saved-note">★ <?php echo $savedRating; ?>/5 saved</span>
                                            <?php endif; ?>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="dash-card">
        <h2 style="margin: 0 0 14px; font-size: 20px;">Edit Profile Details &amp; Photo</h2>
        <form method="POST" action="customer-dashboard.php" enctype="multipart/form-data">
            <div class="pfp-preview-row">
                <?php if ($profilePhoto !== ''): ?>
                    <img src="<?php echo htmlspecialchars($profilePhoto); ?>" alt="Customer photo" class="pfp-img" onerror="this.style.display='none';">
                <?php endif; ?>
                <div class="field" style="margin: 0; flex: 1;">
                    <label for="customerPhoto">Profile Photo (JPG, PNG, WEBP)</label>
                    <input type="file" id="customerPhoto" name="profile_photo" accept="image/jpeg,image/png,image/webp">
                </div>
            </div>

            <div class="form-grid">
                <div class="field">
                    <label for="fullName">Full Name *</label>
                    <input type="text" id="fullName" name="full_name" value="<?php echo htmlspecialchars((string) ($profile['full_name'] ?? '')); ?>" required>
                </div>
                <div class="field">
                    <label for="emailField">Email Address</label>
                    <input type="email" id="emailField" name="email" value="<?php echo htmlspecialchars((string) ($profile['email'] ?? $currentUser['email'])); ?>" required>
                </div>
                <div class="field">
                    <label for="phonePrimary">Primary Phone Number *</label>
                    <input type="text" id="phonePrimary" name="phone_primary" value="<?php echo htmlspecialchars((string) ($profile['phone_primary'] ?? '')); ?>" required>
                </div>
                <div class="field">
                    <label for="phoneSecondary">Secondary Phone Number (Optional)</label>
                    <input type="text" id="phoneSecondary" name="phone_secondary" value="<?php echo htmlspecialchars((string) ($profile['phone_secondary'] ?? '')); ?>">
                </div>
                <div class="field" style="grid-column: 1 / -1;">
                    <label for="location">Default Location</label>
                    <input type="text" id="location" name="location" value="<?php echo htmlspecialchars((string) ($profile['location'] ?? '')); ?>">
                </div>
            </div>
            <button type="submit" name="save_profile" value="1" class="btn-save">Save Profile</button>
        </form>
    </div>
</div>
</body>
</html>