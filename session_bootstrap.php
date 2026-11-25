<?php
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_samesite', 'Lax');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/db.php';

function safilink_ensure_platform_tables(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS customer_reviews (
                id INT(11) NOT NULL AUTO_INCREMENT,
                booking_id INT(11) NULL,
                cleaner_user_id INT(11) NOT NULL,
                customer_user_id INT(11) NOT NULL,
                rating TINYINT(1) NOT NULL DEFAULT 5,
                comment TEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_cust_rev_customer (customer_user_id),
                KEY idx_cust_rev_cleaner (cleaner_user_id),
                KEY idx_cust_rev_booking (booking_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS password_change_requests (
                id INT(11) NOT NULL AUTO_INCREMENT,
                user_id INT(11) NOT NULL,
                username VARCHAR(150) NOT NULL,
                email VARCHAR(150) NOT NULL,
                phone_primary VARCHAR(50) NOT NULL,
                role VARCHAR(30) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                reviewed_by INT(11) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_pcr_user (user_id),
                KEY idx_pcr_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS notification_reads (
                id INT(11) NOT NULL AUTO_INCREMENT,
                user_id INT(11) NOT NULL,
                notif_key VARCHAR(120) NOT NULL,
                read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_user_notif (user_id, notif_key),
                KEY idx_nr_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Throwable $e) {
        // Ignore if permissions restrict DDL
    }
}

safilink_ensure_platform_tables($pdo);

function safilink_current_user(PDO $pdo): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    $userId = (int) $_SESSION['user_id'];
    if ($userId <= 0) {
        return null;
    }

    try {
        $stmt = $pdo->prepare('
            SELECT id, name, email, role, is_blocked
            FROM users
            WHERE id = :id
            LIMIT 1
        ');
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            return null;
        }

        if ((int) ($user['is_blocked'] ?? 0) === 1) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    time() - 42000,
                    $params['path'],
                    $params['domain'],
                    $params['secure'],
                    $params['httponly']
                );
            }
            session_destroy();
            return null;
        }

        $role = strtolower(trim((string) ($user['role'] ?? 'customer')));
        if (!in_array($role, ['super_admin', 'admin', 'cleaner', 'customer'], true)) {
            $role = 'customer';
        }

        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['name'] = (string) $user['name'];
        $_SESSION['email'] = (string) $user['email'];
        $_SESSION['role'] = $role;

        return [
            'id'    => (int) $user['id'],
            'name'  => (string) $user['name'],
            'email' => (string) $user['email'],
            'role'  => $role,
        ];
    } catch (Throwable $e) {
        $role = strtolower(trim((string) ($_SESSION['role'] ?? 'customer')));
        return [
            'id'    => $userId,
            'name'  => (string) ($_SESSION['name'] ?? ''),
            'email' => (string) ($_SESSION['email'] ?? ''),
            'role'  => in_array($role, ['super_admin', 'admin', 'cleaner', 'customer'], true) ? $role : 'customer',
        ];
    }
}

function safilink_dashboard_url(string $role): string
{
    return match (strtolower(trim($role))) {
        'super_admin', 'admin' => 'admin-dashboard.php',
        'cleaner'              => 'cleaner-dashboard.php',
        default                => 'customer-dashboard.php',
    };
}

/**
 * Builds the full notification list for a user, flagging each item as read/unread.
 */
function safilink_fetch_user_notifications(PDO $pdo, array $currentUser): array
{
    $uid = (int) ($currentUser['id'] ?? 0);
    $role = strtolower(trim((string) ($currentUser['role'] ?? '')));
    if ($uid <= 0) {
        return [];
    }

    $readSet = [];
    try {
        $rStmt = $pdo->prepare('SELECT notif_key FROM notification_reads WHERE user_id = :uid');
        $rStmt->execute([':uid' => $uid]);
        foreach ($rStmt->fetchAll(PDO::FETCH_COLUMN) as $k) {
            $readSet[(string) $k] = true;
        }
    } catch (Throwable $e) {
        $readSet = [];
    }

    $items = [];
    try {
        if ($role === 'cleaner') {
            $bkStmt = $pdo->prepare("
                SELECT id, customer_name, service_slug, preferred_date, preferred_time, created_at
                FROM bookings
                WHERE cleaner_user_id = :uid
                  AND LOWER(status) = 'pending'
                ORDER BY id DESC
                LIMIT 40
            ");
            $bkStmt->execute([':uid' => $uid]);
            foreach ($bkStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
                $key = 'cleaner_booking_' . (int) $b['id'];
                $items[] = [
                    'key'     => $key,
                    'is_read' => isset($readSet[$key]),
                    'type'    => 'New Booking Request',
                    'title'   => 'Booking #' . (int) $b['id'] . ' from ' . (string) $b['customer_name'],
                    'body'    => ucwords(str_replace('-', ' ', (string) $b['service_slug'])) . ' on ' . (string) ($b['preferred_date'] ?? '') . ' ' . (string) ($b['preferred_time'] ?? ''),
                    'time'    => (string) ($b['created_at'] ?? ''),
                    'target'  => 'cleaner-dashboard.php#pending-bookings',
                ];
            }

            $revStmt = $pdo->prepare("
                SELECT r.id, r.booking_id, r.rating, r.comment, r.created_at, COALESCE(u.name, 'Customer') AS reviewer_name
                FROM cleaner_reviews r
                LEFT JOIN users u ON u.id = r.customer_user_id
                WHERE r.cleaner_user_id = :uid
                ORDER BY r.id DESC
                LIMIT 40
            ");
            $revStmt->execute([':uid' => $uid]);
            foreach ($revStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $key = 'cleaner_review_' . (int) $r['id'];
                $items[] = [
                    'key'     => $key,
                    'is_read' => isset($readSet[$key]),
                    'type'    => 'New Customer Review',
                    'title'   => (string) $r['reviewer_name'] . ' rated you ★ ' . (int) $r['rating'] . '/5' . (!empty($r['booking_id']) ? ' (Booking #' . (int) $r['booking_id'] . ')' : ''),
                    'body'    => trim((string) ($r['comment'] ?? '')) !== '' ? (string) $r['comment'] : 'No comment text provided.',
                    'time'    => (string) ($r['created_at'] ?? ''),
                    'target'  => 'cleaner-dashboard.php#historic-bookings',
                ];
            }
        } elseif ($role === 'customer') {
            $bkStmt = $pdo->prepare("
                SELECT
                    b.id,
                    b.service_slug,
                    b.status,
                    b.preferred_date,
                    b.updated_at,
                    COALESCE(NULLIF(TRIM(cp.display_name), ''), u.name, 'Cleaner') AS cleaner_name
                FROM bookings b
                LEFT JOIN users u ON u.id = b.cleaner_user_id
                LEFT JOIN cleaner_profiles cp ON cp.user_id = u.id
                WHERE b.customer_user_id = :uid
                  AND LOWER(b.status) IN ('approved', 'declined')
                ORDER BY b.updated_at DESC, b.id DESC
                LIMIT 40
            ");
            $bkStmt->execute([':uid' => $uid]);
            foreach ($bkStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
                $st = strtolower((string) $b['status']);
                $key = 'customer_booking_' . (int) $b['id'] . '_' . $st;
                $label = $st === 'approved'
                    ? 'Booking #' . (int) $b['id'] . ' Approved by ' . (string) $b['cleaner_name']
                    : 'Booking #' . (int) $b['id'] . ' Declined by ' . (string) $b['cleaner_name'];
                $items[] = [
                    'key'     => $key,
                    'is_read' => isset($readSet[$key]),
                    'type'    => 'Booking ' . ucfirst($st),
                    'title'   => $label,
                    'body'    => ucwords(str_replace('-', ' ', (string) $b['service_slug'])) . ' · Scheduled: ' . (string) ($b['preferred_date'] ?? ''),
                    'time'    => (string) ($b['updated_at'] ?? ''),
                    'target'  => 'customer-dashboard.php#historic-bookings',
                ];
            }

            $revStmt = $pdo->prepare("
                SELECT
                    r.id,
                    r.booking_id,
                    r.rating,
                    r.comment,
                    r.created_at,
                    COALESCE(NULLIF(TRIM(cp.display_name), ''), u.name, 'Cleaner') AS cleaner_name
                FROM customer_reviews r
                LEFT JOIN users u ON u.id = r.cleaner_user_id
                LEFT JOIN cleaner_profiles cp ON cp.user_id = u.id
                WHERE r.customer_user_id = :uid
                ORDER BY r.id DESC
                LIMIT 40
            ");
            $revStmt->execute([':uid' => $uid]);
            foreach ($revStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $key = 'customer_review_' . (int) $r['id'];
                $items[] = [
                    'key'     => $key,
                    'is_read' => isset($readSet[$key]),
                    'type'    => 'New Cleaner Review',
                    'title'   => (string) $r['cleaner_name'] . ' rated you ★ ' . (int) $r['rating'] . '/5' . (!empty($r['booking_id']) ? ' (Booking #' . (int) $r['booking_id'] . ')' : ''),
                    'body'    => trim((string) ($r['comment'] ?? '')) !== '' ? (string) $r['comment'] : 'No comment text provided.',
                    'time'    => (string) ($r['created_at'] ?? ''),
                    'target'  => 'customer-dashboard.php#historic-bookings',
                ];
            }
        } elseif ($role === 'admin' || $role === 'super_admin') {
            $pcrStmt = $pdo->query("
                SELECT id, user_id, username, email, phone_primary, role, status, created_at
                FROM password_change_requests
                WHERE LOWER(status) = 'pending'
                ORDER BY id DESC
                LIMIT 50
            ");
            foreach ($pcrStmt->fetchAll(PDO::FETCH_ASSOC) as $req) {
                $key = 'admin_pcr_' . (int) $req['id'];
                $items[] = [
                    'key'     => $key,
                    'is_read' => isset($readSet[$key]),
                    'type'    => 'Password Change Request',
                    'title'   => 'Request #' . (int) $req['id'] . ' — ' . (string) $req['username'] . ' (' . (string) $req['role'] . ')',
                    'body'    => 'Email: ' . (string) $req['email'] . ' · Phone: ' . (string) $req['phone_primary'],
                    'time'    => (string) ($req['created_at'] ?? ''),
                    'target'  => 'admin-password-requests.php#pending-requests',
                ];
            }
        }
    } catch (Throwable $e) {
        return [];
    }

    return $items;
}

/**
 * Counts only unopened notifications for the logged-in user.
 */
function safilink_notification_count(PDO $pdo, array $currentUser): int
{
    $items = safilink_fetch_user_notifications($pdo, $currentUser);
    $unread = 0;
    foreach ($items as $item) {
        if (empty($item['is_read'])) {
            $unread++;
        }
    }
    return $unread;
}

function safilink_notification_nav_link(PDO $pdo, ?array $currentUser): string
{
    if (!$currentUser) {
        return '';
    }
    $cnt = safilink_notification_count($pdo, $currentUser);
    $badge = $cnt > 0
        ? ' <span style="display:inline-flex;align-items:center;justify-content:center;min-width:18px;height:18px;padding:0 5px;border-radius:999px;background:#dc2626;color:#ffffff;font-size:11px;font-weight:700;margin-left:4px;">' . $cnt . '</span>'
        : '';

    return '<a href="notifications.php" class="safilink-notif-link" aria-label="Notifications" title="Notifications" style="display:inline-flex;align-items:center;gap:4px;">🔔 Notifications' . $badge . '</a>';
}