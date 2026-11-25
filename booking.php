<?php
require_once __DIR__ . '/session_bootstrap.php';
$currentUser = safilink_current_user($pdo);

$cleanersStmt = $pdo->query("
    SELECT
        u.id AS cleaner_user_id,
        cp.id AS cleaner_profile_id,
        COALESCE(NULLIF(TRIM(cp.display_name), ''), u.name) AS display_name,
        COALESCE(cp.location, '') AS location,
        COALESCE(cp.hourly_rate, 0) AS hourly_rate,
        COALESCE(cp.profile_photo, '') AS profile_photo,
        COALESCE(cp.availability_status, IF(cp.is_available = 1, 'available', 'offline')) AS availability_status
    FROM users u
    INNER JOIN cleaner_profiles cp ON cp.user_id = u.id
    WHERE u.role = 'cleaner'
      AND u.is_blocked = 0
    ORDER BY display_name ASC
");
$dbCleaners = $cleanersStmt->fetchAll(PDO::FETCH_ASSOC);

$servicesByCleanerId = [];
try {
    $csStmt = $pdo->query("
        SELECT
            cp.user_id AS cleaner_user_id,
            s.id AS service_id,
            s.slug,
            s.name,
            COALESCE(s.default_rate, cp.hourly_rate, 1500) AS rate
        FROM cleaner_services cs
        INNER JOIN cleaner_profiles cp ON cp.id = cs.cleaner_profile_id
        INNER JOIN cleaning_services s ON s.id = cs.service_id
        INNER JOIN users u ON u.id = cp.user_id
        WHERE u.role = 'cleaner'
          AND u.is_blocked = 0
        ORDER BY s.id ASC
    ");
    foreach ($csStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cid = (int) $row['cleaner_user_id'];
        if (!isset($servicesByCleanerId[$cid])) {
            $servicesByCleanerId[$cid] = [];
        }
        $servicesByCleanerId[$cid][] = [
            'id'   => (int) $row['service_id'],
            'slug' => strtolower(trim((string) $row['slug'])),
            'name' => trim((string) $row['name']),
            'rate' => (float) ($row['rate'] ?? 1500),
        ];
    }
} catch (Throwable $e) {
    $servicesByCleanerId = [];
}

$prefill = [
    'is_logged_in'  => $currentUser !== null,
    'user_id'       => $currentUser ? (int) $currentUser['id'] : 0,
    'role'          => $currentUser ? (string) $currentUser['role'] : '',
    'full_name'     => $currentUser ? (string) $currentUser['name'] : '',
    'email'         => $currentUser ? (string) $currentUser['email'] : '',
    'phone_primary' => '',
    'location'      => '',
];

if ($currentUser !== null) {
    try {
        if ($currentUser['role'] === 'customer') {
            $pStmt = $pdo->prepare('SELECT full_name, email, phone_primary, location FROM customer_profiles WHERE user_id = :uid LIMIT 1');
            $pStmt->execute([':uid' => (int) $currentUser['id']]);
            if ($row = $pStmt->fetch(PDO::FETCH_ASSOC)) {
                if (trim((string) ($row['full_name'] ?? '')) !== '') $prefill['full_name'] = trim((string) $row['full_name']);
                if (trim((string) ($row['email'] ?? '')) !== '') $prefill['email'] = trim((string) $row['email']);
                $prefill['phone_primary'] = trim((string) ($row['phone_primary'] ?? ''));
                $prefill['location'] = trim((string) ($row['location'] ?? ''));
            }
        } elseif ($currentUser['role'] === 'cleaner') {
            $pStmt = $pdo->prepare('SELECT display_name, phone_primary, location FROM cleaner_profiles WHERE user_id = :uid LIMIT 1');
            $pStmt->execute([':uid' => (int) $currentUser['id']]);
            if ($row = $pStmt->fetch(PDO::FETCH_ASSOC)) {
                if (trim((string) ($row['display_name'] ?? '')) !== '') $prefill['full_name'] = trim((string) $row['display_name']);
                $prefill['phone_primary'] = trim((string) ($row['phone_primary'] ?? ''));
                $prefill['location'] = trim((string) ($row['location'] ?? ''));
            }
        }
    } catch (Throwable $e) {
        // Keep defaults
    }
}

$requestedCleanerId = (int) ($_GET['cleaner_id'] ?? 0);
$requestedServiceSlug = strtolower(trim((string) ($_GET['service'] ?? '')));
$resumePendingBooking = isset($_GET['resume']) && $_GET['resume'] === '1';

$dashUrl = safilink_dashboard_url($currentUser ? (string) $currentUser['role'] : 'customer');
$returnToBookingUrl = urlencode('booking.php?resume=1');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Schedule your cleaning service booking with SAFILINK.">
    <title>Book a Cleaner | SAFILINK</title>

    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/booking.css">
</head>

<body class="booking-page">

    <header class="booking-header">
        <a href="index.php" class="booking-logo">
            ✦ SAFI<span>LINK</span>
        </a>

        <nav class="booking-header-links" aria-label="Booking navigation">
            <a href="index.php">Home</a>
            <a href="find-cleaner.php">Find Cleaners</a>
            <a href="all-cleaners.php">All Professionals</a>
            <?php if ($currentUser): ?>
                <a href="<?php echo htmlspecialchars($dashUrl); ?>">My Dashboard</a>
                <?php echo safilink_notification_nav_link($pdo, $currentUser); ?>
                <a href="logout.php">Sign Out</a>
            <?php else: ?>
                <a href="login.php?redirect=<?php echo $returnToBookingUrl; ?>">Login</a>
                <a href="register.php?redirect=<?php echo $returnToBookingUrl; ?>">Register</a>
            <?php endif; ?>
        </nav>
    </header>

    <main class="booking-main">

        <section class="booking-intro">
            <a href="find-cleaner.php" class="booking-back-link">
                ← Back to Cleaners
            </a>

            <p class="booking-eyebrow">SAFILINK BOOKING EXPERIENCE</p>

            <h1>
                A cleaner space is
                <span>just a few steps away.</span>
            </h1>

            <p>
                Personalize your cleaning service,
                choose your preferred schedule and
                review the details before sending your request.
            </p>

            <span class="booking-demo-label">
                SAFILINK Service Booking
            </span>
        </section>

        <div class="booking-progress" aria-label="Booking progress">
            <div class="booking-progress-step active" data-progress="1">
                <span class="progress-number">1</span>
                <span>Service</span>
            </div>
            <div class="booking-progress-line"></div>
            <div class="booking-progress-step" data-progress="2">
                <span class="progress-number">2</span>
                <span>Schedule</span>
            </div>
            <div class="booking-progress-line"></div>
            <div class="booking-progress-step" data-progress="3">
                <span class="progress-number">3</span>
                <span>Details</span>
            </div>
            <div class="booking-progress-line"></div>
            <div class="booking-progress-step" data-progress="4">
                <span class="progress-number">4</span>
                <span>Review</span>
            </div>
        </div>

        <div class="booking-layout">

            <div class="booking-workspace">

                <form id="bookingForm" method="POST" action="submit_booking.php" novalidate>
                    <input type="hidden" id="selectedServiceSlug" name="service_slug" value="<?php echo htmlspecialchars($requestedServiceSlug); ?>">
                    <input type="hidden" id="selectedTimeSlot" name="preferred_time" value="">
                    <input type="hidden" id="estimatedTotalInput" name="estimated_total" value="0">
                    <input type="hidden" id="customDetailsInput" name="custom_details" value="">

                    <!-- STEP 1: CLEANER & CLEANER'S OFFERED SERVICES -->
                    <section class="booking-step active" id="bookingStep1" data-step="1">
                        <div class="booking-card">
                            <div class="booking-section-heading">
                                <p class="booking-eyebrow">STEP 01</p>
                                <h2>Select a cleaner and their service</h2>
                                <p>Choose an available cleaner first to view only the services they offer.</p>
                            </div>

                            <div class="booking-form-grid">
                                <div class="booking-field">
                                    <label for="cleanerSelect">Cleaning Professional</label>
                                    <select id="cleanerSelect" name="cleaner_user_id" required>
                                        <option value="">Select a cleaner</option>
                                        <?php foreach ($dbCleaners as $cln): ?>
                                            <?php
                                            $cid = (int) $cln['cleaner_user_id'];
                                            $cStatus = strtolower((string) ($cln['availability_status'] ?? 'available'));
                                            $isAvail = ($cStatus === 'available');
                                            ?>
                                            <option
                                                value="<?php echo $cid; ?>"
                                                data-name="<?php echo htmlspecialchars((string) $cln['display_name']); ?>"
                                                data-location="<?php echo htmlspecialchars((string) $cln['location']); ?>"
                                                data-rate="<?php echo htmlspecialchars((string) $cln['hourly_rate']); ?>"
                                                data-photo="<?php echo htmlspecialchars((string) $cln['profile_photo']); ?>"
                                                data-status="<?php echo htmlspecialchars($cStatus); ?>"
                                                <?php echo !$isAvail ? 'disabled' : ''; ?>
                                                <?php echo ($requestedCleanerId === $cid && $isAvail) ? 'selected' : ''; ?>
                                            >
                                                <?php echo htmlspecialchars((string) $cln['display_name']); ?>
                                                — KSh <?php echo number_format((float) $cln['hourly_rate'], 0); ?>/hr
                                                (<?php echo ucfirst($cStatus); ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <div id="bookingServices" class="booking-service-grid">
                                <p class="booking-info-note">
                                    Select a cleaner above to see the services they offer.
                                </p>
                            </div>

                            <p id="serviceError" class="booking-error" role="alert"></p>

                            <div class="booking-form-grid">
                                <div class="booking-field">
                                    <label for="propertySize">Property / Job Size</label>
                                    <select id="propertySize" name="property_size">
                                        <option value="small">Small</option>
                                        <option value="medium">Medium</option>
                                        <option value="large">Large</option>
                                    </select>
                                </div>
                                <div class="booking-field">
                                    <label for="cleaningFrequency">Cleaning Frequency</label>
                                    <select id="cleaningFrequency" name="cleaning_frequency">
                                        <option value="once">One-Time</option>
                                        <option value="weekly">Weekly</option>
                                        <option value="monthly">Monthly</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </section>

                    <!-- STEP 2: SCHEDULE -->
                    <section class="booking-step" id="bookingStep2" data-step="2" hidden>
                        <div class="booking-card">
                            <div class="booking-section-heading">
                                <p class="booking-eyebrow">STEP 02</p>
                                <h2>When should we come over?</h2>
                                <p>Select your preferred cleaning date and starting time.</p>
                            </div>

                            <div class="booking-field">
                                <label for="bookingDate">Preferred Date</label>
                                <input type="date" id="bookingDate" name="preferred_date" required>
                            </div>

                            <h3>Preferred Time</h3>
                            <div id="bookingTimeSlots" class="booking-time-grid">
                                <button type="button" class="booking-time-slot" data-time="08:00">8:00 AM</button>
                                <button type="button" class="booking-time-slot" data-time="10:00">10:00 AM</button>
                                <button type="button" class="booking-time-slot" data-time="12:00">12:00 PM</button>
                                <button type="button" class="booking-time-slot" data-time="14:00">2:00 PM</button>
                                <button type="button" class="booking-time-slot" data-time="16:00">4:00 PM</button>
                            </div>

                            <p id="scheduleError" class="booking-error" role="alert"></p>

                            <div class="booking-info-note">
                                Select a convenient time slot. Your cleaner can approve or decline the request from their dashboard.
                            </div>
                        </div>
                    </section>

                    <!-- STEP 3: DETAILS -->
                    <section class="booking-step" id="bookingStep3" data-step="3" hidden>
                        <div class="booking-card">
                            <div class="booking-section-heading">
                                <p class="booking-eyebrow">STEP 03</p>
                                <h2>Tell us where to find you.</h2>
                                <p>Enter the details needed for your cleaning appointment.</p>
                            </div>

                            <div class="booking-form-grid">
                                <div class="booking-field">
                                    <label for="customerName">Full Name</label>
                                    <input
                                        type="text"
                                        id="customerName"
                                        name="customer_name"
                                        value="<?php echo htmlspecialchars($prefill['full_name']); ?>"
                                        placeholder="Your full name"
                                        required
                                    >
                                </div>

                                <div class="booking-field">
                                    <label for="customerPhone">Phone Number</label>
                                    <input
                                        type="tel"
                                        id="customerPhone"
                                        name="customer_phone"
                                        value="<?php echo htmlspecialchars($prefill['phone_primary']); ?>"
                                        placeholder="e.g. 0712 345 678"
                                        required
                                    >
                                </div>

                                <div class="booking-field">
                                    <label for="customerEmail">Email Address</label>
                                    <input
                                        type="email"
                                        id="customerEmail"
                                        name="customer_email"
                                        value="<?php echo htmlspecialchars($prefill['email']); ?>"
                                        placeholder="you@example.com"
                                        required
                                    >
                                </div>

                                <div class="booking-field">
                                    <label for="bookingCounty">County</label>
                                    <select id="bookingCounty" name="county" required>
                                        <option value="">Select County</option>
                                        <option value="Nairobi">Nairobi</option>
                                        <option value="Kiambu">Kiambu</option>
                                        <option value="Kajiado">Kajiado</option>
                                        <option value="Machakos">Machakos</option>
                                    </select>
                                </div>
                            </div>

                            <div class="booking-field">
                                <label for="bookingAddress">Estate / Area / Location</label>
                                <input
                                    type="text"
                                    id="bookingAddress"
                                    name="location"
                                    value="<?php echo htmlspecialchars($prefill['location']); ?>"
                                    placeholder="e.g. Westlands, Nairobi"
                                    required
                                >
                            </div>

                            <div class="booking-field">
                                <label for="bookingInstructions">
                                    Special Instructions <span>(Optional)</span>
                                </label>
                                <textarea
                                    id="bookingInstructions"
                                    name="notes"
                                    rows="4"
                                    maxlength="500"
                                    placeholder="Anything the cleaner should know?"
                                ></textarea>
                            </div>

                            <p id="detailsError" class="booking-error" role="alert"></p>
                        </div>
                    </section>

                    <!-- STEP 4: REVIEW & AUTH GATE -->
                    <section class="booking-step" id="bookingStep4" data-step="4" hidden>
                        <div class="booking-card">
                            <div class="booking-section-heading">
                                <p class="booking-eyebrow">STEP 04</p>
                                <h2>Everything looking good?</h2>
                                <p>Review your selections before sending your booking request.</p>
                            </div>

                            <div id="bookingReview" class="booking-review-details"></div>

                            <?php if (!$prefill['is_logged_in']): ?>
                                <div class="booking-info-note" id="guestAuthGate">
                                    Sign in or register to finish your booking:
                                    <a href="login.php?redirect=<?php echo $returnToBookingUrl; ?>" id="saveAndLoginLink">Login</a>
                                    ·
                                    <a href="register.php?redirect=<?php echo $returnToBookingUrl; ?>" id="saveAndRegisterLink">Register</a>
                                </div>
                            <?php endif; ?>

                            <label class="booking-checkbox">
                                <input type="checkbox" id="bookingAgreement" required>
                                <span>
                                    I confirm that the booking details and contact information provided above are accurate.
                                </span>
                            </label>

                            <p id="reviewError" class="booking-error" role="alert"></p>
                        </div>
                    </section>

                    <!-- NAVIGATION CONTROLS -->
                    <div class="booking-navigation">
                        <button type="button" id="bookingPrevious" class="booking-secondary-button" hidden>
                            ← Previous
                        </button>

                        <button type="button" id="bookingNext" class="booking-primary-button">
                            Continue →
                        </button>

                        <?php if ($prefill['is_logged_in']): ?>
                            <button type="submit" id="bookingConfirm" class="booking-primary-button" hidden>
                                Confirm Booking ✓
                            </button>
                        <?php else: ?>
                            <button type="button" id="bookingConfirm" class="booking-primary-button" hidden>
                                Login / Register to Finish →
                            </button>
                        <?php endif; ?>
                    </div>

                </form>

            </div>

            <!-- SIDEBAR SUMMARY -->
            <aside class="booking-sidebar">
                <div class="booking-summary-card">
                    <div class="booking-summary-heading">
                        <p class="booking-eyebrow">YOUR BOOKING</p>
                        <h2>Booking Summary</h2>
                    </div>

                    <div class="booking-cleaner-card">
                        <img
                            id="bookingCleanerImage"
                            src="assets/images/cleaners/cleaner-1.jpg"
                            alt="Selected cleaning professional"
                            onerror="this.style.display='none';"
                        >
                        <div>
                            <span>YOUR PROFESSIONAL</span>
                            <h3 id="bookingCleanerName">Cleaning Professional</h3>
                            <p id="bookingCleanerLocation">Nairobi, Westlands</p>
                        </div>
                    </div>

                    <div class="booking-summary-items">
                        <div>
                            <span>Cleaning Service</span>
                            <strong id="summaryService">Not selected</strong>
                        </div>
                        <div>
                            <span>Job Size</span>
                            <strong id="summarySize">Small</strong>
                        </div>
                        <div>
                            <span>Frequency</span>
                            <strong id="summaryFrequency">One-Time</strong>
                        </div>
                        <div>
                            <span>Preferred Date</span>
                            <strong id="summaryDate">Not selected</strong>
                        </div>
                        <div>
                            <span>Preferred Time</span>
                            <strong id="summaryTime">Not selected</strong>
                        </div>
                    </div>

                    <div class="booking-total">
                        <span>Estimated Total</span>
                        <strong id="summaryTotal">KSh 0</strong>
                    </div>
                </div>
            </aside>

        </div>

    </main>

    <footer class="booking-footer">
        <p>© 2026 SAFILINK — Your Cleaning Connection</p>
        <p>Clean Spaces · Brighter Lives</p>
    </footer>

    <script>
    (function () {
        const DRAFT_KEY = 'safilink_pending_booking_draft';
        const SERVICES_BY_CLEANER = <?php echo json_encode($servicesByCleanerId, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
        const isLoggedIn = <?php echo $prefill['is_logged_in'] ? 'true' : 'false'; ?>;
        const shouldResume = <?php echo $resumePendingBooking ? 'true' : 'false'; ?>;
        const initialServiceSlug = <?php echo json_encode($requestedServiceSlug, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

        const steps = Array.from(document.querySelectorAll('.booking-step'));
        const progressSteps = Array.from(document.querySelectorAll('.booking-progress-step'));
        const prevBtn = document.getElementById('bookingPrevious');
        const nextBtn = document.getElementById('bookingNext');
        const confirmBtn = document.getElementById('bookingConfirm');
        const form = document.getElementById('bookingForm');

        const cleanerSelect = document.getElementById('cleanerSelect');
        const servicesContainer = document.getElementById('bookingServices');
        const serviceSlugInput = document.getElementById('selectedServiceSlug');
        const propertySizeEl = document.getElementById('propertySize');
        const frequencyEl = document.getElementById('cleaningFrequency');
        const dateEl = document.getElementById('bookingDate');
        const timeSlots = Array.from(document.querySelectorAll('.booking-time-slot'));
        const timeInput = document.getElementById('selectedTimeSlot');

        const nameEl = document.getElementById('customerName');
        const phoneEl = document.getElementById('customerPhone');
        const emailEl = document.getElementById('customerEmail');
        const countyEl = document.getElementById('bookingCounty');
        const addressEl = document.getElementById('bookingAddress');
        const notesEl = document.getElementById('bookingInstructions');
        const agreementEl = document.getElementById('bookingAgreement');
        const estimatedTotalInput = document.getElementById('estimatedTotalInput');
        const customDetailsInput = document.getElementById('customDetailsInput');

        let currentStep = 1;

        function escapeHtml(str) {
            return String(str || '').replace(/[&<>"']/g, m => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
            }[m]));
        }

        function getSelectedCleanerData() {
            const opt = cleanerSelect.options[cleanerSelect.selectedIndex];
            if (!opt || !opt.value) {
                return { id: '', name: 'Cleaning Professional', location: 'Nairobi, Westlands', rate: 0, photo: '' };
            }
            return {
                id: opt.value,
                name: opt.dataset.name || opt.textContent.trim(),
                location: opt.dataset.location || 'Location not specified',
                rate: parseFloat(opt.dataset.rate || '0') || 0,
                photo: opt.dataset.photo || ''
            };
        }

        function renderCleanerServices(preferredSlug) {
            const cid = cleanerSelect.value;
            servicesContainer.innerHTML = '';

            if (!cid) {
                serviceSlugInput.value = '';
                servicesContainer.innerHTML = '<p class="booking-info-note">Select a cleaner above to see the services they offer.</p>';
                return;
            }

            const offered = Array.isArray(SERVICES_BY_CLEANER[String(cid)])
                ? SERVICES_BY_CLEANER[String(cid)]
                : [];

            if (offered.length === 0) {
                serviceSlugInput.value = '';
                servicesContainer.innerHTML = '<p class="booking-info-note">This cleaner has not listed any services yet. Please choose another cleaner.</p>';
                return;
            }

            const targetSlug = (preferredSlug || serviceSlugInput.value || '').toLowerCase();
            let matchedAny = false;

            offered.forEach(svc => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'booking-service-option';
                btn.dataset.slug = svc.slug;
                btn.dataset.name = svc.name;
                btn.dataset.rate = String(svc.rate || 0);

                if (targetSlug && svc.slug === targetSlug) {
                    btn.classList.add('selected');
                    matchedAny = true;
                }

                btn.innerHTML = `
                    <strong>${escapeHtml(svc.name)}</strong>
                    <span>From KSh ${Number(svc.rate || 0).toLocaleString()} / hr</span>
                `;

                btn.addEventListener('click', () => {
                    servicesContainer.querySelectorAll('.booking-service-option').forEach(b => b.classList.remove('selected'));
                    btn.classList.add('selected');
                    serviceSlugInput.value = btn.dataset.slug || '';
                    updateSummary();
                });

                servicesContainer.appendChild(btn);
            });

            if (!matchedAny) {
                serviceSlugInput.value = '';
            }
        }

        function getSelectedServiceData() {
            const activeBtn = servicesContainer.querySelector('.booking-service-option.selected');
            if (!activeBtn) return { slug: '', name: '', rate: 0 };
            return {
                slug: activeBtn.dataset.slug || '',
                name: activeBtn.dataset.name || '',
                rate: parseFloat(activeBtn.dataset.rate || '0') || 0
            };
        }

        function computeEstimate() {
            const cln = getSelectedCleanerData();
            const svc = getSelectedServiceData();
            const baseRate = svc.rate > 0 ? svc.rate : (cln.rate > 0 ? cln.rate : 1500);
            const sizeMult = propertySizeEl.value === 'large' ? 1.5 : (propertySizeEl.value === 'medium' ? 1.25 : 1.0);
            const freqMult = frequencyEl.value === 'weekly' ? 0.9 : (frequencyEl.value === 'monthly' ? 0.95 : 1.0);
            const total = Math.round(baseRate * sizeMult * freqMult);
            estimatedTotalInput.value = String(total);
            return total;
        }

        function updateSummary() {
            const cln = getSelectedCleanerData();
            const svc = getSelectedServiceData();
            const total = computeEstimate();

            document.getElementById('bookingCleanerName').textContent = cln.name;
            document.getElementById('bookingCleanerLocation').textContent = cln.location;

            const imgEl = document.getElementById('bookingCleanerImage');
            if (cln.photo) {
                imgEl.src = cln.photo;
                imgEl.style.display = '';
            }

            document.getElementById('summaryService').textContent = svc.name || 'Not selected';
            document.getElementById('summarySize').textContent = propertySizeEl.options[propertySizeEl.selectedIndex]?.text || 'Small';
            document.getElementById('summaryFrequency').textContent = frequencyEl.options[frequencyEl.selectedIndex]?.text || 'One-Time';
            document.getElementById('summaryDate').textContent = dateEl.value || 'Not selected';
            document.getElementById('summaryTime').textContent = timeInput.value || 'Not selected';
            document.getElementById('summaryTotal').textContent = 'KSh ' + total.toLocaleString();

            customDetailsInput.value = JSON.stringify({
                property_size: propertySizeEl.value,
                cleaning_frequency: frequencyEl.value,
                county: countyEl.value
            });
        }

        function renderReview() {
            const cln = getSelectedCleanerData();
            const svc = getSelectedServiceData();
            const total = computeEstimate();
            const reviewBox = document.getElementById('bookingReview');

            reviewBox.innerHTML = `
                <p><strong>Cleaner:</strong> ${escapeHtml(cln.name)} (${escapeHtml(cln.location)})</p>
                <p><strong>Service:</strong> ${escapeHtml(svc.name)} (${escapeHtml(propertySizeEl.value)}, ${escapeHtml(frequencyEl.value)})</p>
                <p><strong>Schedule:</strong> ${escapeHtml(dateEl.value)} at ${escapeHtml(timeInput.value)}</p>
                <p><strong>Client:</strong> ${escapeHtml(nameEl.value)} · ${escapeHtml(phoneEl.value)} · ${escapeHtml(emailEl.value)}</p>
                <p><strong>Address:</strong> ${escapeHtml(addressEl.value)}${countyEl.value ? ', ' + escapeHtml(countyEl.value) : ''}</p>
                <p><strong>Estimated Total:</strong> KSh ${total.toLocaleString()}</p>
            `;
        }

        function goToStep(stepNum) {
            currentStep = stepNum;
            steps.forEach(s => {
                const match = Number(s.dataset.step) === stepNum;
                s.hidden = !match;
                s.classList.toggle('active', match);
            });
            progressSteps.forEach(p => {
                const num = Number(p.dataset.progress);
                p.classList.toggle('active', num === stepNum);
                p.classList.toggle('completed', num < stepNum);
            });

            prevBtn.hidden = stepNum === 1;
            nextBtn.hidden = stepNum === 4;
            confirmBtn.hidden = stepNum !== 4;

            if (stepNum === 4) {
                renderReview();
            }
            updateSummary();
        }

        function validateStep(stepNum) {
            if (stepNum === 1) {
                const err = document.getElementById('serviceError');
                if (!cleanerSelect.value) {
                    err.textContent = 'Please select an available cleaner.';
                    return false;
                }
                const offered = Array.isArray(SERVICES_BY_CLEANER[String(cleanerSelect.value)])
                    ? SERVICES_BY_CLEANER[String(cleanerSelect.value)]
                    : [];
                if (offered.length === 0) {
                    err.textContent = 'This cleaner does not have any services available to book.';
                    return false;
                }
                if (!serviceSlugInput.value) {
                    err.textContent = 'Please choose one of the services offered by this cleaner.';
                    return false;
                }
                err.textContent = '';
                return true;
            }
            if (stepNum === 2) {
                const err = document.getElementById('scheduleError');
                if (!dateEl.value) {
                    err.textContent = 'Please select a preferred date.';
                    return false;
                }
                if (!timeInput.value) {
                    err.textContent = 'Please select a preferred time slot.';
                    return false;
                }
                err.textContent = '';
                return true;
            }
            if (stepNum === 3) {
                const err = document.getElementById('detailsError');
                if (!nameEl.value.trim() || !phoneEl.value.trim() || !emailEl.value.trim() || !addressEl.value.trim()) {
                    err.textContent = 'Please complete your name, phone number, email, and location.';
                    return false;
                }
                err.textContent = '';
                return true;
            }
            return true;
        }

        function saveDraftToSession() {
            const draft = {
                cleaner_user_id: cleanerSelect.value,
                service_slug: serviceSlugInput.value,
                property_size: propertySizeEl.value,
                cleaning_frequency: frequencyEl.value,
                preferred_date: dateEl.value,
                preferred_time: timeInput.value,
                customer_name: nameEl.value,
                customer_phone: phoneEl.value,
                customer_email: emailEl.value,
                county: countyEl.value,
                location: addressEl.value,
                notes: notesEl.value,
                step: currentStep
            };
            try {
                sessionStorage.setItem(DRAFT_KEY, JSON.stringify(draft));
            } catch (e) {}
        }

        function restoreDraftFromSession() {
            try {
                const raw = sessionStorage.getItem(DRAFT_KEY);
                if (!raw) return false;
                const d = JSON.parse(raw);
                if (!d) return false;

                if (d.cleaner_user_id) cleanerSelect.value = d.cleaner_user_id;
                renderCleanerServices(d.service_slug || '');
                if (d.service_slug) {
                    serviceSlugInput.value = d.service_slug;
                }
                if (d.property_size) propertySizeEl.value = d.property_size;
                if (d.cleaning_frequency) frequencyEl.value = d.cleaning_frequency;
                if (d.preferred_date) dateEl.value = d.preferred_date;
                if (d.preferred_time) {
                    timeInput.value = d.preferred_time;
                    timeSlots.forEach(slot => slot.classList.toggle('active', slot.dataset.time === d.preferred_time));
                }
                if (!isLoggedIn && d.customer_name) nameEl.value = d.customer_name;
                if (!isLoggedIn && d.customer_phone) phoneEl.value = d.customer_phone;
                if (!isLoggedIn && d.customer_email) emailEl.value = d.customer_email;
                if (d.county) countyEl.value = d.county;
                if (d.location) addressEl.value = d.location;
                if (d.notes) notesEl.value = d.notes;

                if (shouldResume) {
                    sessionStorage.removeItem(DRAFT_KEY);
                    goToStep(4);
                }
                return true;
            } catch (e) {
                return false;
            }
        }

        cleanerSelect.addEventListener('change', () => {
            serviceSlugInput.value = '';
            renderCleanerServices('');
            updateSummary();
        });

        timeSlots.forEach(slot => {
            slot.addEventListener('click', () => {
                timeSlots.forEach(s => s.classList.remove('active'));
                slot.classList.add('active');
                timeInput.value = slot.dataset.time || '';
                updateSummary();
            });
        });

        [propertySizeEl, frequencyEl, dateEl, countyEl, addressEl, nameEl, phoneEl, emailEl, notesEl].forEach(el => {
            if (el) el.addEventListener('change', updateSummary);
        });

        nextBtn.addEventListener('click', () => {
            if (!validateStep(currentStep)) return;
            goToStep(Math.min(4, currentStep + 1));
        });

        prevBtn.addEventListener('click', () => {
            goToStep(Math.max(1, currentStep - 1));
        });

        const loginGateLink = document.getElementById('saveAndLoginLink');
        const registerGateLink = document.getElementById('saveAndRegisterLink');
        if (loginGateLink) loginGateLink.addEventListener('click', saveDraftToSession);
        if (registerGateLink) registerGateLink.addEventListener('click', saveDraftToSession);

        if (!isLoggedIn && confirmBtn) {
            confirmBtn.addEventListener('click', () => {
                saveDraftToSession();
                window.location.href = 'login.php?redirect=' + encodeURIComponent('booking.php?resume=1');
            });
        }

        form.addEventListener('submit', (e) => {
            if (!isLoggedIn) {
                e.preventDefault();
                saveDraftToSession();
                window.location.href = 'login.php?redirect=' + encodeURIComponent('booking.php?resume=1');
                return;
            }
            const err = document.getElementById('reviewError');
            if (!validateStep(1) || !validateStep(2) || !validateStep(3)) {
                e.preventDefault();
                err.textContent = 'Please complete all required booking steps before sending.';
                return;
            }
            if (!agreementEl.checked) {
                e.preventDefault();
                err.textContent = 'Please confirm that your booking details are accurate.';
                return;
            }
            err.textContent = '';
            sessionStorage.removeItem(DRAFT_KEY);
        });

        const restored = restoreDraftFromSession();
        if (!restored) {
            renderCleanerServices(initialServiceSlug);
        }
        updateSummary();
    })();
    </script>

</body>
</html>