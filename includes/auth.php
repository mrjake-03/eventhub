<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/db.php';

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
    session_start();
}

function sync_ended_events(PDO $pdo): int
{
    try {
        return $pdo->exec("UPDATE events SET status = 'ended' WHERE status = 'approved' AND end_datetime <= NOW()") ?: 0;
    } catch (Throwable $ignored) {
        return 0;
    }
}

sync_ended_events($pdo);

function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function app_url(string $path = ''): string
{
    $base = rtrim(APP_BASE_PATH, '/');
    $path = ltrim($path, '/');
    return $path === '' ? ($base === '' ? '/' : $base . '/') : $base . '/' . $path;
}

function app_full_url(string $path = ''): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host . app_url($path);
}

function redirect_to(string $path): never
{
    header('Location: ' . app_url($path));
    exit;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): bool
{
    $token = $_POST['csrf'] ?? '';
    return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

function require_csrf(): void
{
    if (!verify_csrf()) {
        flash_set('error', 'Your session token expired. Please try again.');
        $ref = $_SERVER['REQUEST_URI'] ?? app_url('dashboard.php');
        header('Location: ' . $ref);
        exit;
    }
}

function flash_set(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function flash_get_all(): array
{
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($items) ? $items : [];
}

function is_logged_in(): bool
{
    return !empty($_SESSION['user_id']) && !empty($_SESSION['user_role']);
}

function current_user_id(): int
{
    return (int) ($_SESSION['user_id'] ?? 0);
}

function current_user_role(): string
{
    return (string) ($_SESSION['user_role'] ?? '');
}

function current_user_name(): string
{
    return (string) ($_SESSION['full_name'] ?? '');
}

function require_login(): void
{
    if (!is_logged_in()) {
        flash_set('error', 'Please log in to continue.');
        redirect_to('login.php');
    }
}

/**
 * @param string|string[] $roles
 */
function require_role(string|array $roles): void
{
    require_login();
    $allowed = is_array($roles) ? $roles : [$roles];
    if (!in_array(current_user_role(), $allowed, true)) {
        http_response_code(403);
        $pageTitle = 'Access Denied';
        $activeNav = '';
        require __DIR__ . '/header.php';
        echo '<section class="card"><div class="empty-state"><h2>Access denied</h2>'
           . '<p>Your role (' . e(ucfirst(current_user_role())) . ') does not have permission to view this page.</p>'
           . '<a class="btn btn-primary btn-inline" href="' . e(app_url('dashboard.php')) . '">Back to dashboard</a></div></section>';
        require __DIR__ . '/footer.php';
        exit;
    }
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45);
}

function log_action(PDO $pdo, ?int $userId, string $action, ?string $entityType = null, ?int $entityId = null, ?string $details = null): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO system_logs (user_id, action, entity_type, entity_id, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $action, $entityType, $entityId, $details, client_ip()]);
    } catch (Throwable $ignored) {
        // Do not break user flows if audit logging fails.
    }
}

function format_datetime(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts ? date('M j, Y g:i A', $ts) : $dt;
}

function format_date(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts ? date('M j, Y', $ts) : $dt;
}

function format_time(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts ? date('g:i A', $ts) : $dt;
}

function format_input_datetime(?string $dt): string
{
    if (!$dt) {
        return '';
    }
    $ts = strtotime($dt);
    return $ts ? date('Y-m-d\TH:i', $ts) : '';
}

function parse_datetime_input(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $normalized = str_replace('T', ' ', $value);
    $ts = strtotime($normalized);
    if ($ts === false) {
        return null;
    }
    return date('Y-m-d H:i:s', $ts);
}

function generate_username_from_email(string $email): string
{
    $local = strtolower(explode('@', $email)[0] ?? 'user');
    $clean = preg_replace('/[^a-z0-9._-]/', '', $local) ?: 'user';
    return substr($clean, 0, 55);
}

function make_unique_username(PDO $pdo, string $preferred, ?int $excludeUserId = null): string
{
    $base = strtolower(trim(preg_replace('/[^a-zA-Z0-9._-]/', '', $preferred) ?? ''));
    if ($base === '') {
        $base = 'user';
    }
    $base = substr($base, 0, 52);
    $candidate = $base;
    $suffix = 1;
    while (true) {
        if ($excludeUserId) {
            $stmt = $pdo->prepare('SELECT user_id FROM users WHERE username = ? AND user_id <> ? LIMIT 1');
            $stmt->execute([$candidate, $excludeUserId]);
        } else {
            $stmt = $pdo->prepare('SELECT user_id FROM users WHERE username = ? LIMIT 1');
            $stmt->execute([$candidate]);
        }
        if (!$stmt->fetch()) {
            return $candidate;
        }
        $suffix++;
        $candidate = $base . $suffix;
    }
}

function is_valid_evsu_email(string $email): bool
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $atPos = strrpos($email, '@');
    if ($atPos === false || $atPos === 0) {
        return false;
    }
    $domain = substr($email, $atPos + 1);
    return $domain === strtolower(ALLOWED_EMAIL_DOMAIN);
}

/**
 * Generates a cryptographically secure, readable temporary password (default 8 chars).
 * Excludes easily confused characters (0, O, 1, l, I).
 */
function generate_temp_password(int $length = 8): string
{
    $length = max(8, $length);
    $upper  = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower  = 'abcdefghijkmnopqrstuvwxyz';
    $digits = '23456789';
    $all    = $upper . $lower . $digits;

    // Guarantee at least one uppercase, one lowercase, and one digit
    $chars = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
    ];
    for ($i = count($chars); $i < $length; $i++) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    // Fisher-Yates shuffle with random_int
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

function generate_otp_code(int $digits = 6): string
{
    $max = (10 ** $digits) - 1;
    return str_pad((string) random_int(0, $max), $digits, '0', STR_PAD_LEFT);
}

function generate_ticket_code(): string
{
    return 'EVH-' . strtoupper(bin2hex(random_bytes(5)));
}

/**
 * Cancel an event and mark all student registrations for it as cancelled.
 * Returns the number of registrations transitioned to cancelled.
 */
function cancel_event_and_registrations(PDO $pdo, int $eventId, int $actorId, string $eventTitle): int
{
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE events SET status = 'cancelled' WHERE event_id = ?")
            ->execute([$eventId]);

        $regStmt = $pdo->prepare(
            "UPDATE registrations
             SET status = 'cancelled', cancelled_at = COALESCE(cancelled_at, NOW())
             WHERE event_id = ? AND status <> 'cancelled'"
        );
        $regStmt->execute([$eventId]);
        $affectedRegs = $regStmt->rowCount();

        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }

    $details = $eventTitle . ($affectedRegs > 0 ? " ($affectedRegs registration(s) cancelled)" : '');
    log_action($pdo, $actorId, 'event_cancelled', 'event', $eventId, $details);

    return $affectedRegs;
}

/**
 * Find venue booking conflicts for a given venue and time window.
 * Checks events that are currently 'approved' (and optionally 'pending').
 */
function find_venue_conflicts(
    PDO $pdo,
    int $venueId,
    string $startDatetime,
    string $endDatetime,
    ?int $excludeEventId = null,
    bool $includePending = false
): array {
    $statuses = $includePending ? "('approved','pending')" : "('approved')";
    $sql = "SELECT e.event_id, e.title, e.start_datetime, e.end_datetime, e.status,
                   u.full_name AS organizer_name, v.venue_name
            FROM events e
            JOIN users u ON u.user_id = e.organizer_id
            JOIN venues v ON v.venue_id = e.venue_id
            WHERE e.venue_id = ?
              AND e.status IN $statuses
              AND e.start_datetime < ?
              AND e.end_datetime > ?";
    $params = [$venueId, $endDatetime, $startDatetime];

    if ($excludeEventId !== null) {
        $sql .= ' AND e.event_id <> ?';
        $params[] = $excludeEventId;
    }

    $sql .= ' ORDER BY e.start_datetime ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function status_badge(string $status): string
{
    $labels = [
        'draft'      => 'Draft',
        'pending'    => 'Pending Approval',
        'approved'   => 'Approved',
        'rejected'   => 'Rejected',
        'cancelled'           => 'Cancelled',
        'ended'               => 'Event Ended',
        'missed'              => 'Missed',
        'on_time'             => 'On Time',
        'late'                => 'Late',
        'registered'          => 'Registered',
        'logged'              => 'Logged',
        'sent'                => 'Sent',
        'failed'              => 'Failed',
        'account_credentials' => 'Credentials',
        'otp'                 => 'OTP',
    ];
    $label = $labels[$status] ?? ucfirst($status);
    $cls = preg_replace('/[^a-z0-9_-]/', '', strtolower($status));
    return '<span class="badge badge-' . e($cls) . '">' . e($label) . '</span>';
}

function role_menu(string $role): array
{
    $items = [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'url' => 'dashboard.php', 'icon' => 'grid'],
    ];

    if ($role === 'admin') {
        $items[] = ['key' => 'users', 'label' => 'Users', 'url' => 'admin/users.php', 'icon' => 'users'];
        $items[] = ['key' => 'venues', 'label' => 'Venues', 'url' => 'admin/venues.php', 'icon' => 'map-pin'];
        $items[] = ['key' => 'my_events', 'label' => 'Manage Events', 'url' => 'organizer/events.php', 'icon' => 'calendar'];
        $items[] = ['key' => 'new_event', 'label' => 'Create Event', 'url' => 'organizer/event_form.php', 'icon' => 'plus'];
        $items[] = ['key' => 'reviews', 'label' => 'Event Approvals', 'url' => 'approver/reviews.php', 'icon' => 'check-square'];
        $items[] = ['key' => 'scan', 'label' => 'QR Scanner', 'url' => 'organizer/scan.php', 'icon' => 'qr'];
        $items[] = ['key' => 'calendar', 'label' => 'Event Calendar', 'url' => 'student/calendar.php', 'icon' => 'ticket'];
        $items[] = ['key' => 'reports', 'label' => 'Reports', 'url' => 'reports/index.php', 'icon' => 'bar-chart'];
        $items[] = ['key' => 'emails', 'label' => 'Email Outbox', 'url' => 'admin/emails.php', 'icon' => 'mail'];
        $items[] = ['key' => 'logs', 'label' => 'Audit Logs', 'url' => 'admin/logs.php', 'icon' => 'shield'];
    } elseif ($role === 'organizer') {
        $items[] = ['key' => 'my_events', 'label' => 'My Events', 'url' => 'organizer/events.php', 'icon' => 'calendar'];
        $items[] = ['key' => 'new_event', 'label' => 'Create Event', 'url' => 'organizer/event_form.php', 'icon' => 'plus'];
        $items[] = ['key' => 'scan', 'label' => 'QR Scanner', 'url' => 'organizer/scan.php', 'icon' => 'qr'];
        $items[] = ['key' => 'reports', 'label' => 'Reports', 'url' => 'reports/index.php', 'icon' => 'bar-chart'];
    } elseif ($role === 'approver') {
        $items[] = ['key' => 'reviews', 'label' => 'Event Approvals', 'url' => 'approver/reviews.php', 'icon' => 'check-square'];
        $items[] = ['key' => 'calendar', 'label' => 'Event Calendar', 'url' => 'student/calendar.php', 'icon' => 'calendar'];
        $items[] = ['key' => 'reports', 'label' => 'Reports', 'url' => 'reports/index.php', 'icon' => 'bar-chart'];
    } elseif ($role === 'student') {
        $items[] = ['key' => 'calendar', 'label' => 'Event Calendar', 'url' => 'student/calendar.php', 'icon' => 'calendar'];
        $items[] = ['key' => 'my_registrations', 'label' => 'My Registrations', 'url' => 'student/my_registrations.php', 'icon' => 'ticket'];
    }

    $items[] = ['key' => 'profile', 'label' => 'My Profile', 'url' => 'profile.php', 'icon' => 'user'];
    return $items;
}

function nav_icon_svg(string $name): string
{
    return match ($name) {
        'grid' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg>',
        'users' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'map-pin' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>',
        'calendar' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>',
        'plus' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/></svg>',
        'qr' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3z"/><path d="M19 14h2v2"/><path d="M14 19h2v2"/><path d="M19 19h2v2"/></svg>',
        'check-square' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>',
        'ticket' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2"/><path d="M13 17v2"/><path d="M13 11v2"/></svg>',
        'bar-chart' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/></svg>',
        'mail' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/></svg>',
        'shield' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/></svg>',
        'user' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>',
        default => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/></svg>',
    };
}

function send_csv_download(string $filename, array $headers, array $rows): never
{
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename) . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers);
    foreach ($rows as $row) {
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}
