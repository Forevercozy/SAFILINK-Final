<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

$searchInput = trim((string) ($_GET['q'] ?? ''));
$serviceInput = strtolower(trim((string) ($_GET['service'] ?? 'all')));
$availabilityInput = strtolower(trim((string) ($_GET['availability'] ?? 'all')));
if (!in_array($availabilityInput, ['all', 'available', 'busy', 'offline'], true)) {
    $availabilityInput = 'all';
}

$sortInput = strtolower(trim((string) ($_GET['sort'] ?? 'name')));
if (!in_array($sortInput, ['name', 'price-low', 'price-high', 'rating-high'], true)) {
    $sortInput = 'name';
}

function safilinkAllCleanersTableExists(PDO $pdo, string $tableName): bool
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

$hasServicesTables = safilinkAllCleanersTableExists($pdo, 'cleaning_services') && safilinkAllCleanersTableExists($pdo, 'cleaner_services');
$hasReviewsTable = safilinkAllCleanersTableExists($pdo, 'cleaner_reviews');

$totalProfessionals = (int) $pdo->query("
    SELECT COUNT(*)
    FROM users u
    INNER JOIN cleaner_profiles cp ON cp.user_id = u.id
    WHERE u.role = 'cleaner'
      AND u.is_blocked = 0
")->fetchColumn();

$servicesList = [];
$serviceCategoriesCount = 0;
if ($hasServicesTables) {
    $servicesList = $pdo->query('
        SELECT id, slug, name, default_rate
        FROM cleaning_services
        ORDER BY id ASC
    ')->fetchAll(PDO::FETCH_ASSOC);
    $serviceCategoriesCount = count($servicesList);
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

if ($searchInput !== '') {
    $sql .= " AND (
        COALESCE(cp.display_name, u.name) LIKE :q
        OR COALESCE(cp.location, '') LIKE :q
        OR COALESCE(cp.bio, '') LIKE :q
        OR COALESCE(cp.phone_primary, '') LIKE :q
    )";
    $params[':q'] = '%' . $searchInput . '%';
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

$sql .= "
    GROUP BY
        u.id, u.name, cp.id, cp.display_name, cp.phone_primary, cp.phone_secondary,
        cp.location, cp.bio, cp.hourly_rate, cp.profile_photo, cp.is_available,
        cp.availability_status
";

if ($sortInput === 'price-low') {
    $sql .= " ORDER BY COALESCE(cp.hourly_rate, 0) ASC, display_name ASC";
} elseif ($sortInput === 'price-high') {
    $sql .= " ORDER BY COALESCE(cp.hourly_rate, 0) DESC, display_name ASC";
} elseif ($sortInput === 'rating-high' && $hasReviewsTable) {
    $sql .= " ORDER BY COALESCE(rev.avg_rating, 0) DESC, COALESCE(rev.review_count, 0) DESC, display_name ASC";
} else {
    $sql .= " ORDER BY display_name ASC, u.id ASC";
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
    <title>All Cleaning Professionals | SAFILINK</title>

    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/all-cleaners.css">
    <style>
        .directory-card {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 14px;
            border-radius: 14px;
            padding: 20px;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .directory-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 24px rgba(31, 58, 96, 0.08);
        }
        .directory-profile-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .directory-profile-identity {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
        }
        .directory-photo {
            width: 56px;
            height: 56px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid #cbd5e1;
            flex-shrink: 0;
        }
        .directory-photo-placeholder {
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
        .directory-info-rows {
            display: flex;
            flex-direction: column;
            gap: 6px;
            padding: 12px;
            border-radius: 10px;
            background: rgba(248, 250, 252, 0.9);
            border: 1px solid #cbd5e1;
            font-size: 14px;
        }
        .directory-info-rows p {
            margin: 0;
        }
        .directory-book-box {
            margin-top: 12px;
            padding: 10px 12px;
            border-radius: 10px;
            border: 1.5px solid #1f3a60;
            background: #f0f4f8;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .directory-book-box.is-unavailable {
            border-color: #cbd5e1;
            background: #f8fafc;
        }
        .directory-book-box .directory-link {
            width: 100%;
            text-align: center;
        }
        .directory-link.is-disabled,
        .directory-link:disabled {
            opacity: 0.55;
            cursor: not-allowed;
            pointer-events: none;
        }
    </style>
</head>

<body class="all-cleaners-page">

<header class="directory-header">
    <a class="directory-logo" href="index.php">
        ✦ SAFI<span>LINK</span>
    </a>

    <nav aria-label="Main navigation">
        <a href="index.php">Home</a>
        <a href="find-cleaner.php">Find a Cleaner</a>
        <a href="all-cleaners.php" aria-current="page">All Professionals</a>
        <?php if ($isLoggedIn): ?>
            <a href="<?php echo htmlspecialchars($dashLink); ?>">Dashboard</a>
            <?php echo safilink_notification_nav_link($pdo, $currentUser); ?>
            <a href="logout.php" class="directory-join">Sign Out</a>
        <?php else: ?>
            <a href="login.php">Login</a>
            <a href="register.php" class="directory-join">Join SAFILINK</a>
        <?php endif; ?>
    </nav>
</header>

<main>
    <section class="directory-hero">
        <div class="directory-hero-inner">
            <span class="directory-eyebrow">✦ THE SAFILINK COMMUNITY</span>

            <h1>
                Meet the people
                <em>behind the clean.</em>
            </h1>

            <p>
                Explore cleaning professionals, compare
                specializations and discover the right
                person for your home, office or business.
            </p>

            <div class="directory-hero-stats">
                <div>
                    <strong id="totalProfessionals"><?php echo $totalProfessionals; ?></strong>
                    <span>Verified professionals</span>
                </div>
                <div>
                    <strong><?php echo $serviceCategoriesCount; ?></strong>
                    <span>Service categories</span>
                </div>
            </div>
        </div>
    </section>

    <section class="directory-section">
        <div class="directory-intro">
            <div>
                <span class="directory-eyebrow">EXPLORE OUR DIRECTORY</span>
                <h2>Discover your cleaning match</h2>
                <p>
                    Search by name or location, explore
                    specialties and view detailed profiles.
                </p>
            </div>
        </div>

        <form id="directoryFilters" class="directory-filters" method="GET" action="all-cleaners.php" role="search">

            <label class="directory-field directory-search">
                <span>Search professionals</span>
                <input
                    id="directorySearch"
                    name="q"
                    type="search"
                    value="<?php echo htmlspecialchars($searchInput); ?>"
                    placeholder="Name, location or specialty..."
                >
            </label>

            <label class="directory-field">
                <span>Service</span>
                <select id="directoryService" name="service">
                    <option value="all" <?php echo $serviceInput === 'all' ? 'selected' : ''; ?>>All Services</option>
                    <?php foreach ($servicesList as $svc): ?>
                        <?php $slugVal = strtolower((string) $svc['slug']); ?>
                        <option value="<?php echo htmlspecialchars($slugVal); ?>" <?php echo $serviceInput === $slugVal ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars((string) $svc['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label class="directory-field">
                <span>Availability</span>
                <select id="directoryAvailability" name="availability">
                    <option value="all" <?php echo $availabilityInput === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                    <option value="available" <?php echo $availabilityInput === 'available' ? 'selected' : ''; ?>>Available Now</option>
                    <option value="busy" <?php echo $availabilityInput === 'busy' ? 'selected' : ''; ?>>Busy</option>
                    <option value="offline" <?php echo $availabilityInput === 'offline' ? 'selected' : ''; ?>>Offline</option>
                </select>
            </label>

            <label class="directory-field">
                <span>Sort By</span>
                <select id="directorySort" name="sort">
                    <option value="name" <?php echo $sortInput === 'name' ? 'selected' : ''; ?>>Name A–Z</option>
                    <option value="price-low" <?php echo $sortInput === 'price-low' ? 'selected' : ''; ?>>Starting Price: Low to High</option>
                    <option value="price-high" <?php echo $sortInput === 'price-high' ? 'selected' : ''; ?>>Starting Price: High to Low</option>
                    <option value="rating-high" <?php echo $sortInput === 'rating-high' ? 'selected' : ''; ?>>Highest Rated</option>
                </select>
            </label>

            <button type="submit" class="directory-reset">
                Apply Filters
            </button>

            <a href="all-cleaners.php" class="directory-reset">
                Clear Filters
            </a>
        </form>

        <div class="directory-results-bar">
            <p id="directoryCount" aria-live="polite">
                Showing <?php echo count($cleaners); ?> <?php echo count($cleaners) === 1 ? 'professional' : 'professionals'; ?>
            </p>
            <span>SAFILINK Professional Directory</span>
        </div>

        <?php if (empty($cleaners)): ?>
            <div id="directoryEmpty" class="directory-empty">
                <h3>No matching professionals</h3>
                <p>Try another name, location or service.</p>
            </div>
        <?php else: ?>
            <div id="allCleanersGrid" class="directory-grid">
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
                    <article class="directory-card">
                        <div>
                            <div class="directory-profile-head">
                                <div class="directory-profile-identity">
                                    <?php if ($photoPath !== ''): ?>
                                        <img
                                            src="<?php echo htmlspecialchars($photoPath); ?>"
                                            alt="<?php echo htmlspecialchars($displayName); ?>"
                                            class="directory-photo"
                                            onerror="this.style.display='none'; this.nextElementSibling.style.display='inline-flex';"
                                        >
                                        <span class="directory-photo-placeholder" style="display: none;"><?php echo htmlspecialchars($initial); ?></span>
                                    <?php else: ?>
                                        <span class="directory-photo-placeholder"><?php echo htmlspecialchars($initial); ?></span>
                                    <?php endif; ?>

                                    <div>
                                        <h3 style="margin: 0 0 4px;"><?php echo htmlspecialchars($displayName); ?></h3>
                                        <span><?php echo htmlspecialchars($statusLabel); ?></span>
                                    </div>
                                </div>
                            </div>

                            <div class="directory-info-rows" style="margin-top: 12px;">
                                <p><strong>Availability:</strong> <?php echo htmlspecialchars($statusLabel); ?></p>
                                <p><strong>Location:</strong> <?php echo htmlspecialchars($locationText !== '' ? $locationText : 'Not specified'); ?></p>
                                <p><strong>Phone:</strong> <?php echo htmlspecialchars($phoneDisplay); ?></p>
                                <p><strong>What They Do:</strong> <?php echo htmlspecialchars($whatTheyDo); ?></p>
                            </div>
                        </div>

                        <div>
                            <p style="margin: 0;">
                                <strong>Rate:</strong> KSh <?php echo number_format($rateVal, 0); ?> / hr
                                <?php if ($reviewCount > 0): ?>
                                    · ★ <?php echo number_format($avgRating, 1); ?> (<?php echo $reviewCount; ?>)
                                <?php endif; ?>
                            </p>

                            <div class="directory-book-box <?php echo !$isAvailableNow ? 'is-unavailable' : ''; ?>">
                                <?php if ($isAvailableNow): ?>
                                    <a href="<?php echo htmlspecialchars($bookHref); ?>" class="directory-link">
                                        Book Cleaner →
                                    </a>
                                <?php else: ?>
                                    <button type="button" class="directory-link is-disabled" disabled aria-disabled="true" tabindex="-1">
                                        Book Cleaner (<?php echo htmlspecialchars($statusLabel); ?>)
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="directory-disclaimer">
            Profiles, pricing, and availability are updated regularly.
            Select any cleaner to inspect their full service list and proceed to booking.
        </div>
    </section>
</main>

<footer class="directory-footer">
    <span>✦ SAFILINK</span>
    <p>Clean spaces. Brighter lives.</p>
    <a href="index.php">Back to Home</a>
</footer>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const filterForm = document.getElementById('directoryFilters');
        const serviceSelect = document.getElementById('directoryService');
        const availSelect = document.getElementById('directoryAvailability');
        const sortSelect = document.getElementById('directorySort');

        [serviceSelect, availSelect, sortSelect].forEach((el) => {
            if (!el || !filterForm) return;
            el.addEventListener('change', () => filterForm.submit());
        });
    });
</script>

</body>
</html>