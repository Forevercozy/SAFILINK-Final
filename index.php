<?php
require_once 'db.php';
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

$dashboardUrl = 'customer-dashboard.php';
if ($currentUser !== null) {
    $role = strtolower((string) ($currentUser['role'] ?? 'customer'));
    if ($role === 'admin' || $role === 'super_admin') {
        $dashboardUrl = 'admin-dashboard.php';
    } elseif ($role === 'cleaner') {
        $dashboardUrl = 'cleaner-dashboard.php';
    } else {
        $dashboardUrl = 'customer-dashboard.php';
    }
}

$serviceCatalog = [
    [
        'slug'        => 'standard-home',
        'name'        => 'Standard Home Cleaning',
        'image'       => 'assets/images/services/standard-home.jpg',
        'alt'         => 'Standard home cleaning service',
        'description' => 'Routine tidying, dusting, sweeping, and mopping for everyday living spaces.',
    ],
    [
        'slug'        => 'deep-cleaning',
        'name'        => 'Deep Cleaning',
        'image'       => 'assets/images/services/deep-cleaning.jpg',
        'alt'         => 'Detailed deep cleaning service',
        'description' => 'Thorough top-to-bottom sanitization for kitchens, bathrooms, and high-touch areas.',
    ],
    [
        'slug'        => 'move-in-out',
        'name'        => 'Move-In / Move-Out Cleaning',
        'image'       => 'assets/images/services/move-in-out.jpg',
        'alt'         => 'Move-in and move-out property cleaning',
        'description' => 'Complete interior preparation for vacated or newly leased homes and apartments.',
    ],
    [
        'slug'        => 'office-commercial',
        'name'        => 'Office & Commercial Cleaning',
        'image'       => 'assets/images/services/office-commercial.jpg',
        'alt'         => 'Office and commercial space cleaning',
        'description' => 'Dependable upkeep for offices, retail spaces, and commercial properties.',
    ],
    [
        'slug'        => 'carpet-upholstery',
        'name'        => 'Carpet & Upholstery Cleaning',
        'image'       => 'assets/images/services/carpet-upholstery.jpg',
        'alt'         => 'Carpet and upholstery cleaning service',
        'description' => 'Targeted stain, odor, and fabric care for rugs, sofas, and seating.',
    ],
    [
        'slug'        => 'window-cleaning',
        'name'        => 'Window Cleaning',
        'image'       => 'assets/images/services/window-cleaning.jpg',
        'alt'         => 'Professional window glass cleaning',
        'description' => 'Streak-free glass, frame, and sill cleaning for clear natural light.',
    ],
    [
        'slug'        => 'house-laundry',
        'name'        => 'House Laundry',
        'image'       => 'assets/images/services/house-laundry.jpg',
        'alt'         => 'Household laundry washing and folding',
        'description' => 'Washing, drying, folding, and pressing for personal and household clothing.',
    ],
    [
        'slug'        => 'commercial-laundry',
        'name'        => 'Commercial Laundry',
        'image'       => 'assets/images/services/commercial-laundry.jpg',
        'alt'         => 'Commercial linen and garment laundry service',
        'description' => 'High-volume linen, uniform, and fabric care for businesses and hospitality.',
    ],
    [
        'slug'        => 'car-washing',
        'name'        => 'Car Washing',
        'image'       => 'assets/images/services/car-washing.jpg',
        'alt'         => 'Exterior and interior car washing service',
        'description' => 'Exterior wash and interior cabin detailing for personal and fleet vehicles.',
    ],
    [
        'slug'        => 'heavy-machinery-cleaning',
        'name'        => 'Heavy Machinery Cleaning',
        'image'       => 'assets/images/services/heavy-machinery-cleaning.jpg',
        'alt'         => 'Heavy machinery and equipment cleaning',
        'description' => 'Degreasing and grime removal for industrial and construction equipment.',
    ],
    [
        'slug'        => 'electronic-devices-cleaning',
        'name'        => 'Electronic Devices Cleaning',
        'image'       => 'assets/images/services/electronic-devices-cleaning.jpg',
        'alt'         => 'Careful cleaning of electronic devices and workstations',
        'description' => 'Safe dust and surface care for monitors, keyboards, office electronics, server cabinets, network apparatus and everything electronic',
    ],
];

$dbRatesBySlug = [];
try {
    $stmt = $pdo->query('SELECT LOWER(slug) AS slug, name, default_rate FROM cleaning_services');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dbRatesBySlug[(string) $row['slug']] = [
            'name'         => (string) ($row['name'] ?? ''),
            'default_rate' => (float) ($row['default_rate'] ?? 0),
        ];
    }
} catch (Throwable $e) {
    $dbRatesBySlug = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="SAFILINK connects customers with independent cleaning professionals. Explore services and request bookings.">
    <title>SAFILINK | Clean Spaces, Brighter Lives</title>

    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .nav-profile-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background-color: #1f3a60;
            color: #ffffff;
            text-decoration: none;
            font-weight: 700;
            font-size: 15px;
            line-height: 1;
            transition: background-color 0.2s ease, transform 0.15s ease;
        }
        .nav-profile-link:hover {
            background-color: #152843;
            transform: translateY(-1px);
        }
        .nav-signout-link {
            font-weight: 600;
            text-decoration: none;
        }
    </style>

    <script defer src="https://cdn.jsdelivr.net/npm/gsap@3.14.2/dist/gsap.min.js"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/gsap@3.14.2/dist/ScrollTrigger.min.js"></script>
    <script defer src="assets/js/main.js"></script>
</head>

<body>

    <!-- NAVIGATION -->
    <header class="site-header" id="siteHeader">
        <nav class="navbar" aria-label="Main navigation">

            <a href="index.php" class="logo">
                <span class="logo-symbol">✦</span>
                <span class="logo-text">
                    SAFI<span>LINK</span>
                    <small>CLEAN SPACES · BRIGHTER LIVES</small>
                </span>
            </a>

            <button class="menu-toggle"
                    id="menuToggle"
                    aria-label="Open navigation"
                    aria-controls="navLinks"
                    aria-expanded="false">
                ☰
            </button>

            <div class="nav-links" id="navLinks">
                <a href="#home">Home</a>
                <a href="#services">Services</a>
                <a href="#how-it-works">How It Works</a>
                <a href="#about">Cleaners</a>
                <a href="#join">Become a Cleaner</a>

                <?php if ($currentUser !== null): ?>
                    <?php echo safilink_notification_nav_link($pdo, $currentUser); ?>
                    <a href="<?php echo htmlspecialchars($dashboardUrl); ?>"
                       class="nav-profile-link"
                       title="Go to Dashboard"
                       aria-label="Go to Dashboard">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                            <circle cx="12" cy="7" r="4"></circle>
                        </svg>
                    </a>
                    <a href="logout.php" class="nav-signout-link">Sign Out</a>
                <?php else: ?>
                    <a href="login.php" class="login-link">Login</a>
                    <a href="register.php" class="nav-signup">Sign Up</a>
                <?php endif; ?>
            </div>

        </nav>
    </header>

    <main>

        <!-- CINEMATIC HERO -->
        <section class="hero" id="home">

            <div class="hero-overlay"></div>
            <div class="hero-glow" aria-hidden="true"></div>

            <div class="hero-container">

                <div class="hero-content">

                    <div class="hero-eyebrow">
                        <span class="eyebrow-line"></span>
                        WELCOME TO SAFILINK
                    </div>

                    <h1>
                        Professional
                        <br>
                        Cleaning Services
                        <br>
                        <span>At Your Fingertips.</span>
                    </h1>

                    <p class="hero-description">
                        Discover independent cleaning professionals
                        for your home, office and business.
                        Explore services, compare profiles,
                        and enjoy a simpler way to access cleaning services.
                    </p>

                    <div class="hero-actions">
                        <a href="find-cleaner.php" class="btn btn-primary">
                            Find a Cleaner
                            <span aria-hidden="true">↗</span>
                        </a>

                        <a href="#how-it-works" class="btn btn-outline">
                            How It Works
                        </a>
                    </div>

                    <div class="hero-note">
                        <span class="note-icon">✦</span>
                        Clean spaces. Brighter lives.
                    </div>

                </div>

                <!-- GLASS SEARCH PANEL -->
                <div class="search-panel" id="search">

                    <div class="search-heading">
                        <span class="search-icon">⌕</span>
                        <div>
                            <h2>Find Your Perfect Cleaner</h2>
                            <p>Your clean space starts here.</p>
                        </div>
                    </div>

                    <form id="cleanerSearchForm" action="find-cleaner.php" method="GET">

                        <label for="location">Your Location</label>
                        <input
                            type="text"
                            id="location"
                            name="location"
                            placeholder="e.g. Nairobi, Westlands"
                        >

                        <label for="service">Cleaning Service</label>
                        <select id="service" name="service">
                            <option value="all">All Services</option>
                            <?php foreach ($serviceCatalog as $svc): ?>
                                <?php $label = ($dbRatesBySlug[$svc['slug']]['name'] ?? '') !== '' ? $dbRatesBySlug[$svc['slug']]['name'] : $svc['name']; ?>
                                <option value="<?php echo htmlspecialchars($svc['slug']); ?>">
                                    <?php echo htmlspecialchars($label); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <label for="availability">Availability</label>
                        <select id="availability" name="availability">
                            <option value="all">All Statuses</option>
                            <option value="available">Available Now</option>
                            <option value="busy">Busy</option>
                            <option value="offline">Offline</option>
                        </select>

                        <button type="submit" class="search-button">
                            <span aria-hidden="true">⌕</span>
                            Search Cleaners
                            <span aria-hidden="true">→</span>
                        </button>

                        <p class="search-feedback"
                           id="searchFeedback"
                           role="status"
                           aria-live="polite"></p>

                    </form>
                </div>

            </div>
        </section>

        <!-- FLOATING FEATURE CARDS -->
        <section class="feature-section" id="services" aria-label="Platform benefits">

            <div class="feature-grid">

                <article class="feature-card">
                    <div class="feature-icon">✧</div>
                    <h3>Explore Professionals</h3>
                    <p>
                        Discover cleaner profiles,
                        offered services and pricing
                        in one convenient place.
                    </p>
                    <a href="all-cleaners.php">Explore Now →</a>
                </article>

                <article class="feature-card">
                    <div class="feature-icon">⌕</div>
                    <h3>Effortless Booking</h3>
                    <p>
                        Find suitable cleaners and
                        request your preferred date
                        and cleaning service.
                    </p>
                    <a href="find-cleaner.php">Find a Cleaner →</a>
                </article>

                <article class="feature-card">
                    <div class="feature-icon">♢</div>
                    <h3>Transparent Profiles</h3>
                    <p>
                        Compare service information,
                        prices and available reviews
                        before making a decision.
                    </p>
                    <a href="#how-it-works">Learn More →</a>
                </article>

            </div>
        </section>

        <!-- POPULAR CLEANING SERVICES -->
        <section class="services-showcase" id="popular-services">
            <div class="section-heading">
                <div>
                    <p class="section-eyebrow">WHAT WE HELP YOU FIND</p>
                    <h2>Discover Cleaning <span>Services</span></h2>
                    <p class="section-intro">
                        From everyday home care to specialized equipment
                        and commercial spaces, find the right service for your needs.
                    </p>
                </div>
                <a href="find-cleaner.php" class="section-link">
                    Find a Cleaner <span aria-hidden="true">↗</span>
                </a>
            </div>

            <div class="services-grid">
                <?php foreach ($serviceCatalog as $index => $svc): ?>
                    <?php
                    $slug = $svc['slug'];
                    $displayName = ($dbRatesBySlug[$slug]['name'] ?? '') !== '' ? $dbRatesBySlug[$slug]['name'] : $svc['name'];
                    $defaultRate = (float) ($dbRatesBySlug[$slug]['default_rate'] ?? 0);
                    $cardNum = str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
                    ?>
                    <article class="service-card">
                        <div class="service-image">
                            <img src="<?php echo htmlspecialchars($svc['image']); ?>"
                                 alt="<?php echo htmlspecialchars($svc['alt']); ?>"
                                 loading="lazy">
                            <span class="service-number"><?php echo htmlspecialchars($cardNum); ?></span>
                        </div>
                        <div class="service-info">
                            <h3><?php echo htmlspecialchars($displayName); ?></h3>
                            <p>
                                <?php echo htmlspecialchars($svc['description']); ?>
                                <?php if ($defaultRate > 0): ?>
                                    <br><small style="color: #64748b; font-weight: 600;">From KSh <?php echo number_format($defaultRate, 0); ?> / hr</small>
                                <?php endif; ?>
                            </p>
                            <a href="find-cleaner.php?service=<?php echo urlencode($slug); ?>" data-service="<?php echo htmlspecialchars($slug); ?>">
                                Explore Service <span aria-hidden="true">↗</span>
                            </a>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- WHY CHOOSE SAFILINK -->
        <section class="why-section" id="how-it-works">
            <div class="why-container">

                <div class="why-visual">
                    <img src="assets/images/services/standard-home.jpg"
                         alt="Cleaning professional working in a welcoming home"
                         loading="lazy">

                    <div class="why-floating-label">
                        <span class="why-label-icon">✦</span>
                        <div>
                            <strong>Made for everyday living</strong>
                            <small>Find cleaning support that fits your needs</small>
                        </div>
                    </div>
                </div>

                <div class="why-content">
                    <p class="section-eyebrow">THE SAFILINK EXPERIENCE</p>

                    <h2>
                        A Cleaner Space,
                        <span>A Better You.</span>
                    </h2>

                    <p class="why-intro">
                        We believe finding cleaning services should
                        be straightforward. SAFILINK brings service
                        information and booking requests together
                        in one convenient platform.
                    </p>

                    <div class="why-benefits">
                        <div class="why-benefit">
                            <div class="benefit-icon">⌕</div>
                            <div>
                                <h3>Discover With Ease</h3>
                                <p>Search for cleaners by location and service.</p>
                            </div>
                        </div>

                        <div class="why-benefit">
                            <div class="benefit-icon">✧</div>
                            <div>
                                <h3>Compare Your Options</h3>
                                <p>Explore profiles, pricing and available reviews.</p>
                            </div>
                        </div>

                        <div class="why-benefit">
                            <div class="benefit-icon">▣</div>
                            <div>
                                <h3>Convenient Booking</h3>
                                <p>Request a suitable service date and track its status.</p>
                            </div>
                        </div>
                    </div>

                    <a href="find-cleaner.php" class="btn btn-primary why-button">
                        Get a cleaner Now! <span aria-hidden="true">↗</span>
                    </a>
                </div>

            </div>
        </section>

        <!-- COMMUNITY & DIRECTORY -->
        <section class="placeholder-section" id="about">
            <p class="section-eyebrow">OUR COMMUNITY</p>
            <h2>Meet the People Behind Cleaner Spaces.</h2>
            <p>Browse our full directory of independent cleaning professionals across Kenya.</p>
            <a href="all-cleaners.php" style="display: inline-block; margin-top: 20px; padding: 12px 24px; background-color: #1f3a60; color: #ffffff; border-radius: 6px; text-decoration: none; font-weight: 600;">View All Professionals</a>
        </section>

        <section class="placeholder-section alternate" id="join">
            <p class="section-eyebrow">BECOME A CLEANER</p>
            <h2>Grow Your Cleaning Business With SAFILINK.</h2>
            <a href="register.php" style="display: inline-block; margin-top: 20px; padding: 12px 24px; background-color: #1f3a60; color: #ffffff; border-radius: 6px; text-decoration: none; font-weight: 600; text-align: center;">Register as a Cleaner</a>
        </section>

    </main>

    <footer>
        <p>© 2026 SAFILINK. All rights reserved.</p>
    </footer>

</body>
</html>