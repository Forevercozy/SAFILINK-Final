<?php
require_once __DIR__ . '/session_bootstrap.php';


/**
 * Builds prefilled customer/booking contact fields from the logged-in user's
 * account and role profile (customer_profiles or cleaner_profiles), while
 * allowing any remaining booking parameters (service, cleaner, date, time,
 * notes, or overrides) to be filled in by the user.
 */
function safilink_get_booking_prefill(PDO $pdo, ?array $currentUser): array
{
    $prefill = [
        'is_logged_in'     => false,
        'user_id'          => 0,
        'role'             => '',
        'full_name'        => '',
        'email'            => '',
        'phone_primary'    => '',
        'phone_secondary'  => '',
        'location'         => '',
        'service_slug'     => trim((string) ($_GET['service'] ?? '')),
        'cleaner_id'       => (int) ($_GET['cleaner_id'] ?? 0),
        'preferred_date'   => trim((string) ($_GET['date'] ?? '')),
        'preferred_time'   => trim((string) ($_GET['time'] ?? '')),
        'notes'            => trim((string) ($_GET['notes'] ?? '')),
    ];

    if (!$currentUser || empty($currentUser['id'])) {
        return $prefill;
    }

    $userId = (int) $currentUser['id'];
    $role = (string) ($currentUser['role'] ?? 'customer');

    $prefill['is_logged_in'] = true;
    $prefill['user_id'] = $userId;
    $prefill['role'] = $role;
    $prefill['full_name'] = (string) ($currentUser['name'] ?? '');
    $prefill['email'] = (string) ($currentUser['email'] ?? '');

    try {
        if ($role === 'customer') {
            $stmt = $pdo->prepare('
                SELECT full_name, email, phone_primary, phone_secondary, location
                FROM customer_profiles
                WHERE user_id = :uid
                LIMIT 1
            ');
            $stmt->execute([':uid' => $userId]);
            $profile = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($profile) {
                if (trim((string) ($profile['full_name'] ?? '')) !== '') {
                    $prefill['full_name'] = trim((string) $profile['full_name']);
                }
                if (trim((string) ($profile['email'] ?? '')) !== '') {
                    $prefill['email'] = trim((string) $profile['email']);
                }
                $prefill['phone_primary'] = trim((string) ($profile['phone_primary'] ?? ''));
                $prefill['phone_secondary'] = trim((string) ($profile['phone_secondary'] ?? ''));
                $prefill['location'] = trim((string) ($profile['location'] ?? ''));
            }
        } elseif ($role === 'cleaner') {
            $stmt = $pdo->prepare('
                SELECT display_name, phone_primary, phone_secondary, location
                FROM cleaner_profiles
                WHERE user_id = :uid
                LIMIT 1
            ');
            $stmt->execute([':uid' => $userId]);
            $profile = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($profile) {
                if (trim((string) ($profile['display_name'] ?? '')) !== '') {
                    $prefill['full_name'] = trim((string) $profile['display_name']);
                }
                $prefill['phone_primary'] = trim((string) ($profile['phone_primary'] ?? ''));
                $prefill['phone_secondary'] = trim((string) ($profile['phone_secondary'] ?? ''));
                $prefill['location'] = trim((string) ($profile['location'] ?? ''));
            }
        }
    } catch (Throwable $e) {
        // Keep base user fields if optional profile columns aren't present
    }

    // If location came via query string, allow override while defaulting to profile location
    if (isset($_GET['location']) && trim((string) $_GET['location']) !== '') {
        $prefill['location'] = trim((string) $_GET['location']);
    }

    return $prefill;
}