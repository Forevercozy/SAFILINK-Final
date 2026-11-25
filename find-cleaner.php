<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

$locationInput = trim((string) ($_GET['location'] ?? ''));
$serviceInput = strtolower(trim((string) ($_GET['service'] ?? 'all')));
$availabilityInput = strtolower(trim((string) ($_GET['availability'] ?? 'all')));
if (!in_array($availabilityInput, ['all', 'available', 'busy', 'offline'], true)) {
    $availabilityInput = 'all';
}

$maxPriceInput = trim((string) ($_GET['max_price'] ?? 'all'));
$maxPriceVal = ($maxPriceInput !== 'all' && is_numeric($maxPriceInput) && (float) $maxPriceInput > 0)
    ? (float) $maxPriceInput
    : null;

$sortInput = strtolower(trim((string) ($_GET['sort'] ?? 'default')));
if (!in_array($sortInput, ['default', 'price-low', 'price-high', 'rating-high'], true)) {
    $sortInput = 'default';
}

function safilinkTableExists(PDO $pdo, string $tableName): bool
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

$hasServicesTables = safilinkTableExists($pdo, 'cleaning_services') && safilinkTableExists($pdo, 'cleaner_services');
$hasReviewsTable = safilinkTableExists($pdo, 'cleaner_reviews');

$servicesList = [];
if ($hasServicesTables) {
    $servicesList = $pdo->query('
        SELECT id, slug, name, default_rate
        FROM cleaning_services
        ORDER BY id ASC
    ')->fetchAll(PDO::FETCH_ASSOC);
}

$validServiceSlugs = [];
foreach ($servicesList as $svcRow) {
    $validServiceSlugs[] = strtolower((string) $svcRow['slug']);
}
if ($serviceInput !== 'all' && !in_array($serviceInput, $validServiceSlugs, true)) {
    $serviceInput = 'all';
}

$serviceSelectSql = $hasServicesTables
    ? "GROUP_CONCAT(DISTINCT s.name ORDER BY s.id ASC SEPARATOR ', ') AS service_names,"
    : "'' AS service_names,";

$serviceJoinSql = $hasServicesTables
    ? "LEFT JOIN cleaner_services cs ON cs.cleaner_profile_id = cp.id LEFT JOIN cleaning_services s ON s.id = cs.service_id"
    : "";

$reviewSelectSql = $hasReviewsTable
    ? "COALESCE(rev.review_count, 0) AS review_count, COALESCE(rev.avg_rating, 0) AS avg_rating"
    : "0 AS review_count, 0 AS avg_rating";

$reviewJoinSql = $hasReviewsTable
    ? "LEFT JOIN (SELECT cleaner_user_id, COUNT(*) AS review_count, AVG(rating) AS avg_rating FROM cleaner_reviews GROUP BY cleaner_user_id) rev ON rev.cleaner_user_id = u.id"
    : "";

$sql = "
    SELECT
        u.id AS user_id,
        u.name AS account_name,
        cp.id AS profile_id,
        COALESCE(NULLIF(TRIM(cp.display_name), ''), u.name) AS display_name,
        cp.phone_primary,
        cp.phone_secondary,
        cp.location,
        cp.bio,
        cp.hourly_rate,
        cp.profile_photo,
        cp.is_available,
        cp.availability_status,
        {$serviceSelectSql}
        {$reviewSelectSql}
    FROM users u
    INNER JOIN cleaner_profiles cp ON cp.user_id = u.id
    {$serviceJoinSql}
    {$reviewJoinSql}
    WHERE u.role = 'cleaner'
      AND u.is_blocked = 0
";

$params = [];

if ($locationInput !== '') {
    $sql .= " AND COALESCE(cp.location, '') LIKE :location";
    $params[':location'] = '%' . $locationInput . '%';
}

if ($serviceInput !== 'all' && $hasServicesTables) {
    $sql .= " AND EXISTS (
        SELECT 1
        FROM cleaner_services cs_f
        INNER JOIN cleaning_services s_f ON s_f.id = cs_f.service_id
        WHERE cs_f.cleaner_profile_id = cp.id
          AND LOWER(s_f.slug) = :service_slug
    )";
    $params[':service_slug'] = $serviceInput;
}

if ($availabilityInput !== 'all') {
    if ($availabilityInput === 'available') {
        $sql .= " AND (LOWER(COALESCE(cp.availability_status, '')) = 'available' OR (COALESCE(cp.availability_status, '') = '' AND cp.is_available = 1))";
    } else {
        $sql .= " AND LOWER(COALESCE(cp.availability_status, '')) = :availability_status";
        $params[':availability_status'] = $availabilityInput;
    }
}

if ($maxPriceVal !== null) {
    $sql .= " AND COALESCE(cp.hourly_rate, 0) <= :max_price";
    $params[':max_price'] = $maxPriceVal;
}

$sql .= "
    GROUP BY
        u.id, u.name, cp.id, cp.display_name, cp.phone_primary, cp.phone_secondary,
        cp.location, cp.bio, cp.hourly_rate, cp.profile_photo, cp.is_available,
        cp.availability_status
";

if ($sortInput === 'price-low') {
    $sql .= " ORDER BY COALESCE(cp.hourly_rate, 0) ASC, u.id ASC";
} elseif ($sortInput === 'price-high') {
    $sql .= " ORDER BY COALESCE(cp.hourly_rate, 0) DESC, u.id ASC";
} elseif ($sortInput === 'rating-high' && $hasReviewsTable) {
    $sql .= " ORDER BY COALESCE(rev.avg_rating, 0) DESC, COALESCE(rev.review_count, 0) DESC, u.id ASC";
} else {
    $sql .= " ORDER BY u.id ASC";
}

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$cleaners = $stmt->fetchAll(PDO::FETCH_ASSOC);

$statusLabels = [
    'available' => 'Available Now',
    'busy'      => 'Busy',
    'offline'   => 'Offline',
];

$isLoggedIn = $currentUser !== null;
$userRole = $currentUser ? (string) ($currentUser['role'] ?? '') : '';
$dashLink = safilink_dashboard_url($userRole);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Discover cleaning professionals and compare services on SAFILINK.">
    <title>Find a Cleaner | SAFILINK</title>

    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/marketplace.css">
    <style>
        .cleaner-card {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 14px;
            border-radius: 14px;
            padding: 20px;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .cleaner-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 24px rgba(31, 58, 96, 0.08);
        }
        .cleaner-profile-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .cleaner-profile-identity {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
        }
        .cleaner-photo {
            width: 56px;
            height: 56px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid #cbd5e1;
            flex-shrink: 0;
        }
        .cleaner-photo-placeholder {
            width: 56px;
            height: 56px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: #1f3a60;
            color: #ffffff;
            font-weight: 700;
            font-size: 18px;
            flex-shrink: 0;
        }
        .cleaner-card-header h3 {
            margin: 0 0 4px;
        }
        .cleaner-info-rows {
            display: flex;
            flex-direction: column;
            gap: 6px;
            padding: 12px;
            border-radius: 10px;
            background: rgba(248, 250, 252, 0.9);
            border: 1px solid #cbd5e1;
            font-size: 14px;
        }
        .cleaner-info-rows p {
            margin: 0;
        }
        .cleaner-book-box {
            margin-top: 12px;
            padding: 10px 12px;
            border-radius: 10px;
            border: 1.5px solid #1f3a60;
            background: #f0f4f8;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .cleaner-book-box.is-unavailable {
            border-color: #cbd5e1;
            background: #f8fafc;
        }
        .cleaner-book-box .book-cleaner-btn {
            width: 100%;
            text-align: center;
        }
        .book-cleaner-btn.is-disabled,
        .book-cleaner-btn:disabled {
            opacity: 0.55;
            cursor: not-allowed;
            pointer-events: none;
        }
    </style>
</head>

<body>

<header class="site-header">
    <nav class="navbar" aria-label="Main navigation">
        <a href="index.php" class="logo">
            <span class="logo-symbol">✦</span>
            <span class="logo-text">
                SAFI<span>LINK</span>
                <small>CLEAN SPACES · BRIGHTER LIVES</small>
            </span>
        </a>

        <div class="nav-links">
            <a href="all-cleaners.php">All Professionals</a>
            <?php if ($isLoggedIn): ?>
                <a href="<?php echo htmlspecialchars($dashLink); ?>">Dashboard</a>
                <?php echo safilink_notification_nav_link($pdo, $currentUser); ?>
                <a href="logout.php">Sign Out</a>
            <?php else: ?>
                <a href="login.php">Sign In</a>
                <a href="register.php">Register</a>
            <?php endif; ?>
            <a class="market-home-link" href="index.php">← Back to Home</a>
        </div>
    </nav>
</header>

<main>

    <section class="market-hero">
        <div class="market-hero-inner">
            <p class="market-eyebrow">DISCOVER YOUR CLEANING PROFESSIONAL</p>
            <h1>Find Your <span>Perfect Cleaner.</span></h1>
            <p>
                Explore services, compare professionals and
                find someone who fits your schedule and location.
            </p>
        </div>
    </section>

    <section class="marketplace-layout" aria-label="Find cleaning professionals">

        <!-- FILTERS -->
        <aside class="filter-panel">
            <h2>Filter Cleaners</h2>
            <p class="filter-subtitle">
                Narrow your search to what matters.
            </p>

            <form id="filterForm" method="GET" action="find-cleaner.php">

                <label for="locationFilter">Location</label>
                <input
                    type="search"
                    id="locationFilter"
                    name="location"
                    value="<?php echo htmlspecialchars($locationInput); ?>"
                    placeholder="e.g. Nairobi, Rongai"
                >

                <label for="serviceFilter">Cleaning Service</label>
                <select id="serviceFilter" name="service">
                    <option value="all" <?php echo $serviceInput === 'all' ? 'selected' : ''; ?>>All Services</option>
                    <?php foreach ($servicesList as $svc): ?>
                        <?php $slugVal = strtolower((string) $svc['slug']); ?>
                        <option value="<?php echo htmlspecialchars($slugVal); ?>" <?php echo $serviceInput === $slugVal ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars((string) $svc['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label for="availabilityFilter">Current Availability</label>
                <select id="availabilityFilter" name="availability">
                    <option value="all" <?php echo $availabilityInput === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                    <option value="available" <?php echo $availabilityInput === 'available' ? 'selected' : ''; ?>>Available Now</option>
                    <option value="busy" <?php echo $availabilityInput === 'busy' ? 'selected' : ''; ?>>Busy</option>
                    <option value="offline" <?php echo $availabilityInput === 'offline' ? 'selected' : ''; ?>>Offline</option>
                </select>

                <label for="maxPrice">Maximum Starting Price</label>
                <select id="maxPrice" name="max_price">
                    <option value="all" <?php echo $maxPriceVal === null ? 'selected' : ''; ?>>Any Price</option>
                    <option value="1000" <?php echo $maxPriceVal == 1000.0 ? 'selected' : ''; ?>>Up to KSh 1,000</option>
                    <option value="2000" <?php echo $maxPriceVal == 2000.0 ? 'selected' : ''; ?>>Up to KSh 2,000</option>
                    <option value="3000" <?php echo $maxPriceVal == 3000.0 ? 'selected' : ''; ?>>Up to KSh 3,000</option>
                    <option value="5000" <?php echo $maxPriceVal == 5000.0 ? 'selected' : ''; ?>>Up to KSh 5,000</option>
                </select>

                <button type="submit" class="reset-filters">
                    Apply Filters
                </button>

                <a href="find-cleaner.php" class="reset-filters">
                    Clear Filters
                </a>

            </form>
        </aside>

        <!-- SEARCH RESULTS -->
        <div class="results-panel">

            <div class="results-heading">
                <div>
                    <h2>Explore Professionals</h2>
                    <p id="resultsCount" role="status" aria-live="polite">
                        Showing <?php echo count($cleaners); ?> <?php echo count($cleaners) === 1 ? 'cleaner' : 'cleaners'; ?>
                    </p>
                </div>

                <select id="sortFilter" name="sort" form="filterForm" aria-label="Sort cleaners">
                    <option value="default" <?php echo $sortInput === 'default' ? 'selected' : ''; ?>>Recommended Order</option>
                    <option value="price-low" <?php echo $sortInput === 'price-low' ? 'selected' : ''; ?>>Price: Low to High</option>
                    <option value="price-high" <?php echo $sortInput === 'price-high' ? 'selected' : ''; ?>>Price: High to Low</option>
                    <option value="rating-high" <?php echo $sortInput === 'rating-high' ? 'selected' : ''; ?>>Highest Rated</option>
                </select>
            </div>

            <?php if (empty($cleaners)): ?>
                <div class="empty-results" id="emptyResults">
                    <h3>No matching cleaners</h3>
                    <p>Try changing the location, service or price filters.</p>
                </div>
            <?php else: ?>
                <div class="cleaner-grid" id="cleanerGrid">
                    <?php foreach ($cleaners as $cleaner): ?>
                        <?php
                        $displayName = trim((string) ($cleaner['display_name'] ?? 'Cleaner'));
                        $initial = strtoupper(substr($displayName, 0, 1)) ?: 'C';

                        $statusKey = strtolower(trim((string) ($cleaner['availability_status'] ?? '')));
                        if (!isset($statusLabels[$statusKey])) {
                            $statusKey = ((int) ($cleaner['is_available'] ?? 1) === 1) ? 'available' : 'offline';
                        }
                        $statusLabel = $statusLabels[$statusKey];
                        $isAvailableNow = ($statusKey === 'available');

                        $photoPath = trim((string) ($cleaner['profile_photo'] ?? ''));
                        if ($photoPath !== '' && !str_starts_with($photoPath, 'http://') && !str_starts_with($photoPath, 'https://') && !str_starts_with($photoPath, '/')) {
                            $photoPath = ltrim($photoPath, './');
                        }

                        $locationText = trim((string) ($cleaner['location'] ?? ''));
                        $phonePrimary = trim((string) ($cleaner['phone_primary'] ?? ''));
                        $phoneSecondary = trim((string) ($cleaner['phone_secondary'] ?? ''));
                        $phoneDisplay = $phonePrimary !== '' ? $phonePrimary : 'Not provided';
                        if ($phoneSecondary !== '') {
                            $phoneDisplay .= ' / ' . $phoneSecondary;
                        }

                        $servicesText = trim((string) ($cleaner['service_names'] ?? ''));
                        $bioText = trim((string) ($cleaner['bio'] ?? ''));
                        $whatTheyDo = $servicesText !== '' ? $servicesText : ($bioText !== '' ? $bioText : 'Cleaning services listed on profile');
                        $rateVal = (float) ($cleaner['hourly_rate'] ?? 0);
                        $reviewCount = (int) ($cleaner['review_count'] ?? 0);
                        $avgRating = (float) ($cleaner['avg_rating'] ?? 0);
                        $cleanerId = (int) $cleaner['user_id'];
                        $bookHref = 'booking.php?cleaner_id=' . $cleanerId;
                        ?>
                        <article class="cleaner-card">
                            <div>
                                <div class="cleaner-profile-head">
                                    <div class="cleaner-profile-identity">
                                        <?php if ($photoPath !== ''): ?>
                                            <img
                                                src="<?php echo htmlspecialchars($photoPath); ?>"
                                                alt="<?php echo htmlspecialchars($displayName); ?>"
                                                class="cleaner-photo"
                                                onerror="this.style.display='none'; this.nextElementSibling.style.display='inline-flex';"
                                            >
                                            <span class="cleaner-photo-placeholder" style="display: none;"><?php echo htmlspecialchars($initial); ?></span>
                                        <?php else: ?>
                                            <span class="cleaner-photo-placeholder"><?php echo htmlspecialchars($initial); ?></span>
                                        <?php endif; ?>

                                        <div class="cleaner-card-header">
                                            <h3><?php echo htmlspecialchars($displayName); ?></h3>
                                            <span class="availability-badge <?php echo htmlspecialchars($statusKey); ?>">
                                                <?php echo htmlspecialchars($statusLabel); ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>

                                <div class="cleaner-info-rows" style="margin-top: 12px;">
                                    <p><strong>Availability:</strong> <?php echo htmlspecialchars($statusLabel); ?></p>
                                    <p><strong>Location:</strong> <?php echo htmlspecialchars($locationText !== '' ? $locationText : 'Not specified'); ?></p>
                                    <p><strong>Phone:</strong> <?php echo htmlspecialchars($phoneDisplay); ?></p>
                                    <p><strong>What They Do:</strong> <?php echo htmlspecialchars($whatTheyDo); ?></p>
                                </div>
                            </div>

                            <div>
                                <div class="cleaner-meta">
                                    <span class="cleaner-price">KSh <?php echo number_format($rateVal, 0); ?></span>
                                    <span class="cleaner-rating">
                                        <?php if ($reviewCount > 0): ?>
                                            ★ <?php echo number_format($avgRating, 1); ?> (<?php echo $reviewCount; ?>)
                                        <?php else: ?>
                                            New
                                        <?php endif; ?>
                                    </span>
                                </div>

                                <div class="cleaner-book-box <?php echo !$isAvailableNow ? 'is-unavailable' : ''; ?>">
                                    <?php if ($isAvailableNow): ?>
                                        <a href="<?php echo htmlspecialchars($bookHref); ?>" class="book-cleaner-btn">
                                            Book Cleaner
                                        </a>
                                    <?php else: ?>
                                        <button type="button" class="book-cleaner-btn is-disabled" disabled aria-disabled="true" tabindex="-1">
                                            Book Cleaner (<?php echo htmlspecialchars($statusLabel); ?>)
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

        </div>
    </section>

</main>

<footer>
    <p>© 2026 SAFILINK. All rights reserved.</p>
</footer>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const filterForm = document.getElementById('filterForm');
        const serviceSelect = document.getElementById('serviceFilter');
        const availSelect = document.getElementById('availabilityFilter');
        const priceSelect = document.getElementById('maxPrice');
        const sortSelect = document.getElementById('sortFilter');

        [serviceSelect, availSelect, priceSelect, sortSelect].forEach((el) => {
            if (!el || !filterForm) return;
            el.addEventListener('change', () => filterForm.submit());
        });
    });
</script>

</body>
</html>