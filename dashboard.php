<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_login();

$role   = current_user_role();
$userId = current_user_id();

$hour = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$todayLabel = date('l, M j, Y');

$stats = [];
$tableTitle = '';
$tableSubtitle = '';
$tableViewAllUrl = '';
$tableRows = [];
$tableType = '';
$quickActions = [];
$heroMeta = ['label' => 'Today', 'value' => date('M j'), 'sub' => date('Y')];
$statusCounts = [];
$roleCounts = [];
$spotlight = null;
$conflictSummary = ['clear' => 0, 'conflict' => 0, 'no_venue' => 0];

if ($role === 'admin') {
    $activeUsers = (int) $pdo->query('SELECT COUNT(*) FROM users WHERE is_active = 1')->fetchColumn();
    $activeVenues = (int) $pdo->query('SELECT COUNT(*) FROM venues WHERE is_active = 1')->fetchColumn();
    $pendingCount = (int) $pdo->query("SELECT COUNT(*) FROM events WHERE status = 'pending'")->fetchColumn();
    $regTotal = (int) $pdo->query("SELECT COUNT(*) FROM registrations WHERE status = 'registered'")->fetchColumn();
    $emailTotal = (int) $pdo->query('SELECT COUNT(*) FROM email_queue')->fetchColumn();

    $heroMeta = [
        'label' => 'Pending Queue',
        'value' => (string) $pendingCount,
        'sub'   => $pendingCount === 1 ? 'event awaiting review' : 'events awaiting review',
    ];

    $stats = [
        ['label' => 'Active Users', 'value' => $activeUsers, 'meta' => 'Across all 4 roles', 'icon' => 'users', 'tone' => 'navy', 'url' => 'admin/users.php'],
        ['label' => 'Active Venues', 'value' => $activeVenues, 'meta' => 'Available for booking', 'icon' => 'map-pin', 'tone' => 'teal', 'url' => 'admin/venues.php'],
        ['label' => 'Pending Approvals', 'value' => $pendingCount, 'meta' => $pendingCount > 0 ? 'Needs review' : 'All caught up', 'icon' => 'check-square', 'tone' => 'marigold', 'url' => 'approver/reviews.php'],
        ['label' => 'Registrations', 'value' => $regTotal, 'meta' => $emailTotal . ' emails logged', 'icon' => 'ticket', 'tone' => 'green', 'url' => 'reports/index.php'],
    ];

    foreach ($pdo->query('SELECT status, COUNT(*) AS c FROM events GROUP BY status')->fetchAll() as $r) {
        $statusCounts[$r['status']] = (int) $r['c'];
    }
    foreach ($pdo->query('SELECT user_role, COUNT(*) AS c FROM users WHERE is_active = 1 GROUP BY user_role')->fetchAll() as $r) {
        $roleCounts[$r['user_role']] = (int) $r['c'];
    }

    $tableTitle = 'Recent System Activity';
    $tableSubtitle = 'Latest logins, approvals, and account changes';
    $tableViewAllUrl = 'admin/logs.php';
    $tableType = 'logs';
    $tableRows = $pdo->query(
        'SELECT l.created_at, l.action, l.details, u.full_name, u.user_role
         FROM system_logs l
         LEFT JOIN users u ON u.user_id = l.user_id
         ORDER BY l.created_at DESC
         LIMIT 7'
    )->fetchAll();

    $quickActions = [
        ['label' => 'Create Event', 'desc' => 'Draft or approve now', 'icon' => 'plus', 'url' => 'organizer/event_form.php', 'tone' => 'marigold'],
        ['label' => 'Event Approvals', 'desc' => 'Review & check conflicts', 'icon' => 'check-square', 'url' => 'approver/reviews.php?status=pending', 'tone' => 'teal'],
        ['label' => 'QR Scanner', 'desc' => 'Check in attendees', 'icon' => 'qr', 'url' => 'organizer/scan.php', 'tone' => 'navy'],
        ['label' => 'Manage Users', 'desc' => 'EVSU accounts & roles', 'icon' => 'users', 'url' => 'admin/users.php', 'tone' => 'green'],
    ];
} elseif ($role === 'organizer') {
    $s = $pdo->prepare('SELECT COUNT(*) FROM events WHERE organizer_id = ?');
    $s->execute([$userId]);
    $totalMy = (int) $s->fetchColumn();

    $s = $pdo->prepare("SELECT COUNT(*) FROM events WHERE organizer_id = ? AND status = 'pending'");
    $s->execute([$userId]);
    $pendingMy = (int) $s->fetchColumn();

    $s = $pdo->prepare("SELECT COUNT(*) FROM events WHERE organizer_id = ? AND status = 'approved' AND end_datetime >= NOW()");
    $s->execute([$userId]);
    $upcomingMy = (int) $s->fetchColumn();

    $s = $pdo->prepare(
        'SELECT COUNT(*) FROM attendance a
         JOIN events e ON e.event_id = a.event_id
         WHERE e.organizer_id = ?'
    );
    $s->execute([$userId]);
    $checkedInMy = (int) $s->fetchColumn();

    $spStmt = $pdo->prepare(
        "SELECT e.event_id, e.title, e.category, e.start_datetime, e.end_datetime, e.capacity, v.venue_name,
                (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.event_id AND r.status = 'registered') AS reg_count
         FROM events e
         LEFT JOIN venues v ON v.venue_id = e.venue_id
         WHERE e.organizer_id = ? AND e.status = 'approved' AND e.end_datetime >= NOW()
         ORDER BY e.start_datetime ASC
         LIMIT 1"
    );
    $spStmt->execute([$userId]);
    $spotlight = $spStmt->fetch() ?: null;

    $heroMeta = [
        'label' => 'Upcoming Live',
        'value' => (string) $upcomingMy,
        'sub'   => $upcomingMy === 1 ? 'approved event ahead' : 'approved events ahead',
    ];

    $stats = [
        ['label' => 'My Events', 'value' => $totalMy, 'meta' => 'All drafts & live', 'icon' => 'calendar', 'tone' => 'navy', 'url' => 'organizer/events.php'],
        ['label' => 'Pending Review', 'value' => $pendingMy, 'meta' => 'Waiting for approver', 'icon' => 'check-square', 'tone' => 'marigold', 'url' => 'organizer/events.php?status=pending'],
        ['label' => 'Upcoming Approved', 'value' => $upcomingMy, 'meta' => 'Open to students', 'icon' => 'plus', 'tone' => 'teal', 'url' => 'organizer/events.php?status=approved'],
        ['label' => 'Total Check-Ins', 'value' => $checkedInMy, 'meta' => 'Scanned via QR/manual', 'icon' => 'qr', 'tone' => 'green', 'url' => 'organizer/scan.php'],
    ];

    $tableTitle = 'My Upcoming & Recent Events';
    $tableSubtitle = 'Track submissions, capacity fill, and check-ins';
    $tableViewAllUrl = 'organizer/events.php';
    $tableType = 'events';
    $stmt = $pdo->prepare(
        "SELECT e.event_id, e.title, e.category, e.start_datetime, e.status, e.capacity, v.venue_name,
                (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.event_id AND r.status = 'registered') AS reg_count
         FROM events e
         LEFT JOIN venues v ON v.venue_id = e.venue_id
         WHERE e.organizer_id = ?
         ORDER BY e.updated_at DESC
         LIMIT 6"
    );
    $stmt->execute([$userId]);
    $tableRows = $stmt->fetchAll();

    $quickActions = [
        ['label' => 'Create Event', 'desc' => 'Start a new draft', 'icon' => 'plus', 'url' => 'organizer/event_form.php', 'tone' => 'marigold'],
        ['label' => 'QR Scanner', 'desc' => 'Day-of check-in', 'icon' => 'qr', 'url' => 'organizer/scan.php', 'tone' => 'navy'],
        ['label' => 'My Events', 'desc' => 'Edit & submit', 'icon' => 'calendar', 'url' => 'organizer/events.php', 'tone' => 'teal'],
        ['label' => 'Reports', 'desc' => 'Attendance rates', 'icon' => 'bar-chart', 'url' => 'reports/index.php', 'tone' => 'green'],
    ];
} elseif ($role === 'approver') {
    $pendingCount = (int) $pdo->query("SELECT COUNT(*) FROM events WHERE status = 'pending'")->fetchColumn();
    $approvedCount = (int) $pdo->query("SELECT COUNT(*) FROM events WHERE status = 'approved'")->fetchColumn();
    $rejectedCount = (int) $pdo->query("SELECT COUNT(*) FROM events WHERE status = 'rejected'")->fetchColumn();
    $activeVenues = (int) $pdo->query('SELECT COUNT(*) FROM venues WHERE is_active = 1')->fetchColumn();

    $heroMeta = [
        'label' => 'Needs Review',
        'value' => (string) $pendingCount,
        'sub'   => $pendingCount === 1 ? 'pending submission' : 'pending submissions',
    ];

    $stats = [
        ['label' => 'Pending Review', 'value' => $pendingCount, 'meta' => $pendingCount > 0 ? 'Action required' : 'Queue is clear', 'icon' => 'check-square', 'tone' => 'marigold', 'url' => 'approver/reviews.php?status=pending'],
        ['label' => 'Approved Events', 'value' => $approvedCount, 'meta' => 'Published to calendar', 'icon' => 'calendar', 'tone' => 'green', 'url' => 'approver/reviews.php?status=approved'],
        ['label' => 'Rejected Events', 'value' => $rejectedCount, 'meta' => 'Returned with feedback', 'icon' => 'shield', 'tone' => 'navy', 'url' => 'approver/reviews.php?status=rejected'],
        ['label' => 'Active Venues', 'value' => $activeVenues, 'meta' => 'Checked for conflicts', 'icon' => 'map-pin', 'tone' => 'teal', 'url' => 'reports/index.php'],
    ];

    $tableTitle = 'Events Waiting for Approval';
    $tableSubtitle = 'Oldest submissions first with live conflict status';
    $tableViewAllUrl = 'approver/reviews.php';
    $tableType = 'approvals';
    $tableRows = $pdo->query(
        "SELECT e.event_id, e.title, e.category, e.venue_id, e.start_datetime, e.end_datetime, e.status,
                u.full_name AS organizer_name, v.venue_name
         FROM events e
         JOIN users u ON u.user_id = e.organizer_id
         LEFT JOIN venues v ON v.venue_id = e.venue_id
         WHERE e.status = 'pending'
         ORDER BY e.submitted_at ASC, e.start_datetime ASC
         LIMIT 8"
    )->fetchAll();

    foreach ($tableRows as &$row) {
        if (!$row['venue_id']) {
            $row['conflict_state'] = 'no_venue';
            $conflictSummary['no_venue']++;
        } else {
            $c = find_venue_conflicts($pdo, (int) $row['venue_id'], (string) $row['start_datetime'], (string) $row['end_datetime'], (int) $row['event_id'], false);
            if (!empty($c)) {
                $row['conflict_state'] = 'conflict';
                $row['conflict_count'] = count($c);
                $conflictSummary['conflict']++;
            } else {
                $row['conflict_state'] = 'clear';
                $conflictSummary['clear']++;
            }
        }
    }
    unset($row);

    $quickActions = [
        ['label' => 'Review Queue', 'desc' => 'Pending approvals', 'icon' => 'check-square', 'url' => 'approver/reviews.php?status=pending', 'tone' => 'marigold'],
        ['label' => 'Event Calendar', 'desc' => 'See full schedule', 'icon' => 'calendar', 'url' => 'student/calendar.php', 'tone' => 'navy'],
        ['label' => 'Reports', 'desc' => 'Venue utilization', 'icon' => 'bar-chart', 'url' => 'reports/index.php', 'tone' => 'teal'],
        ['label' => 'My Profile', 'desc' => 'Account settings', 'icon' => 'user', 'url' => 'profile.php', 'tone' => 'green'],
    ];
} else {
    // student
    $upcomingAll = (int) $pdo->query("SELECT COUNT(*) FROM events WHERE status = 'approved' AND start_datetime >= NOW()")->fetchColumn();

    $s = $pdo->prepare(
        "SELECT COUNT(*) FROM registrations r
         JOIN events e ON e.event_id = r.event_id
         WHERE r.student_id = ? AND r.status = 'registered' AND e.status = 'approved' AND e.end_datetime >= NOW()"
    );
    $s->execute([$userId]);
    $myUpcoming = (int) $s->fetchColumn();

    $s = $pdo->prepare('SELECT COUNT(*) FROM attendance WHERE student_id = ?');
    $s->execute([$userId]);
    $myAttended = (int) $s->fetchColumn();

    $heroMeta = [
        'label' => 'Active Tickets',
        'value' => (string) $myUpcoming,
        'sub'   => $myUpcoming === 1 ? 'upcoming event saved' : 'upcoming events saved',
    ];

    $stats = [
        ['label' => 'Upcoming Events', 'value' => $upcomingAll, 'meta' => 'Open for registration', 'icon' => 'calendar', 'tone' => 'navy', 'url' => 'student/calendar.php'],
        ['label' => 'My Registrations', 'value' => $myUpcoming, 'meta' => 'Ready with QR code', 'icon' => 'ticket', 'tone' => 'marigold', 'url' => 'student/my_registrations.php'],
        ['label' => 'Events Attended', 'value' => $myAttended, 'meta' => 'Verified check-ins', 'icon' => 'check-square', 'tone' => 'green', 'url' => 'student/my_registrations.php'],
    ];

    $tableTitle = 'My Upcoming Tickets';
    $tableSubtitle = 'Open your QR code to check in at the door';
    $tableViewAllUrl = 'student/my_registrations.php';
    $tableType = 'tickets';
    $stmt = $pdo->prepare(
        "SELECT e.event_id, e.title, e.category, e.start_datetime, e.end_datetime, v.venue_name, r.ticket_code,
                (SELECT COUNT(*) FROM attendance a WHERE a.registration_id = r.registration_id) AS checked_in
         FROM registrations r
         JOIN events e ON e.event_id = r.event_id
         LEFT JOIN venues v ON v.venue_id = e.venue_id
         WHERE r.student_id = ? AND r.status = 'registered' AND e.status = 'approved' AND e.end_datetime >= NOW()
         ORDER BY e.start_datetime ASC
         LIMIT 6"
    );
    $stmt->execute([$userId]);
    $tableRows = $stmt->fetchAll();
    $spotlight = $tableRows[0] ?? null;

    $quickActions = [
        ['label' => 'Browse Calendar', 'desc' => 'Find campus events', 'icon' => 'calendar', 'url' => 'student/calendar.php', 'tone' => 'marigold'],
        ['label' => 'My Tickets', 'desc' => 'QR codes & history', 'icon' => 'ticket', 'url' => 'student/my_registrations.php', 'tone' => 'navy'],
        ['label' => 'Month Grid', 'desc' => 'See full month', 'icon' => 'grid', 'url' => 'student/calendar.php?view=month', 'tone' => 'teal'],
        ['label' => 'My Profile', 'desc' => 'Name & password', 'icon' => 'user', 'url' => 'profile.php', 'tone' => 'green'],
    ];
}

$pageTitle = 'Dashboard';
$activeNav = 'dashboard';
require __DIR__ . '/includes/header.php';
?>

<section class="dash-hero">
    <div class="dash-hero-copy">
        <div class="dash-hero-eyebrow">
            <span class="dash-date-chip"><?= e($todayLabel) ?></span>
            <span class="dash-role-chip"><?= e(ucfirst($role)) ?> Workspace</span>
        </div>
        <h1><?= e($greeting) ?>, <?= e(current_user_name()) ?></h1>
        <p>
            <?php if ($role === 'admin'): ?>
                Keep EventHub running smoothly — manage accounts, venues, approvals, and system logs from one place.
            <?php elseif ($role === 'organizer'): ?>
                Plan campus events, submit them for venue approval, and scan students in smoothly on event day.
            <?php elseif ($role === 'approver'): ?>
                Review incoming event requests with instant venue conflict checks and fast organizer feedback.
            <?php else: ?>
                Discover upcoming campus events, reserve your seat in one click, and bring your QR ticket to check in.
            <?php endif; ?>
        </p>
        <div class="dash-hero-actions">
            <?php if ($role === 'organizer'): ?>
                <a class="btn btn-accent btn-inline" href="<?= e(app_url('organizer/event_form.php')) ?>">+ Create Event</a>
                <a class="btn btn-ghost btn-inline" href="<?= e(app_url('organizer/scan.php')) ?>">Open QR Scanner</a>
            <?php elseif ($role === 'approver'): ?>
                <a class="btn btn-accent btn-inline" href="<?= e(app_url('approver/reviews.php?status=pending')) ?>">Review Queue</a>
                <a class="btn btn-ghost btn-inline" href="<?= e(app_url('student/calendar.php')) ?>">View Calendar</a>
            <?php elseif ($role === 'admin'): ?>
                <a class="btn btn-accent btn-inline" href="<?= e(app_url('organizer/event_form.php')) ?>">+ Create Event</a>
                <a class="btn btn-ghost btn-inline" href="<?= e(app_url('approver/reviews.php?status=pending')) ?>">Review Approvals</a>
                <a class="btn btn-ghost btn-inline" href="<?= e(app_url('admin/users.php')) ?>">Manage Users</a>
            <?php else: ?>
                <a class="btn btn-accent btn-inline" href="<?= e(app_url('student/calendar.php')) ?>">Browse Events</a>
                <a class="btn btn-ghost btn-inline" href="<?= e(app_url('student/my_registrations.php')) ?>">My Tickets</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="dash-hero-stub" aria-hidden="true">
        <div class="stub-top">
            <span class="stub-kicker"><?= e($heroMeta['label']) ?></span>
            <span class="stub-big"><?= e($heroMeta['value']) ?></span>
            <span class="stub-sub"><?= e($heroMeta['sub']) ?></span>
        </div>
        <div class="stub-bottom">
            <span class="stub-brand">EventHub</span>
            <span class="stub-dot"></span>
            <span>Live</span>
        </div>
    </div>
</section>

<section class="dash-stat-grid">
    <?php foreach ($stats as $stat): ?>
        <a class="dash-stat-card tone-<?= e($stat['tone']) ?>" href="<?= e(app_url($stat['url'])) ?>">
            <div class="dash-stat-top">
                <span class="dash-stat-icon"><?= nav_icon_svg($stat['icon']) ?></span>
                <span class="dash-stat-arrow" aria-hidden="true">&rarr;</span>
            </div>
            <span class="dash-stat-value"><?= (int) $stat['value'] ?></span>
            <span class="dash-stat-label"><?= e($stat['label']) ?></span>
            <span class="dash-stat-meta"><?= e($stat['meta']) ?></span>
        </a>
    <?php endforeach; ?>
</section>

<div class="dash-grid">
    <section class="card dash-main-card">
        <div class="card-head">
            <div>
                <h2><?= e($tableTitle) ?></h2>
                <p class="text-sm text-muted mb-0"><?= e($tableSubtitle) ?></p>
            </div>
            <?php if ($tableViewAllUrl !== ''): ?>
                <a class="btn btn-secondary btn-sm btn-inline" href="<?= e(app_url($tableViewAllUrl)) ?>">View all</a>
            <?php endif; ?>
        </div>

        <?php if (empty($tableRows)): ?>
            <div class="dash-empty">
                <div class="dash-empty-icon"><?= nav_icon_svg($role === 'student' ? 'ticket' : 'calendar') ?></div>
                <h3>Nothing here yet</h3>
                <p class="text-muted">
                    <?php if ($role === 'admin'): ?>
                        Activity will appear as users log in, create venues, and manage events.
                    <?php elseif ($role === 'organizer'): ?>
                        Start by creating your first event draft and assigning a campus venue.
                    <?php elseif ($role === 'approver'): ?>
                        The approval queue is all clear! Check back when organizers submit new events.
                    <?php else: ?>
                        You have no upcoming tickets yet. Browse the calendar to grab your first spot!
                    <?php endif; ?>
                </p>
                <?php if ($role === 'organizer'): ?>
                    <a class="btn btn-inline" href="<?= e(app_url('organizer/event_form.php')) ?>">+ Create Event</a>
                <?php elseif ($role === 'student'): ?>
                    <a class="btn btn-inline" href="<?= e(app_url('student/calendar.php')) ?>">Explore Events</a>
                <?php elseif ($role === 'admin'): ?>
                    <a class="btn btn-secondary btn-inline" href="<?= e(app_url('admin/venues.php')) ?>">Add a Venue</a>
                <?php endif; ?>
            </div>
        <?php elseif ($tableType === 'logs'): ?>
            <div class="activity-list">
                <?php foreach ($tableRows as $r): ?>
                    <div class="activity-item">
                        <span class="activity-dot"></span>
                        <div class="activity-body">
                            <div class="activity-title">
                                <strong><?= e($r['full_name'] ?? 'System') ?></strong>
                                <code><?= e($r['action']) ?></code>
                            </div>
                            <div class="text-sm text-muted"><?= e($r['details'] ?? '—') ?></div>
                        </div>
                        <span class="activity-time nowrap"><?= e(format_datetime($r['created_at'])) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php elseif ($tableType === 'events'): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Event</th><th>Schedule</th><th>Fill</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($tableRows as $r): ?>
                        <?php $pct = (int) $r['capacity'] > 0 ? min(100, (int) round(((int) $r['reg_count'] / (int) $r['capacity']) * 100)) : 0; ?>
                        <tr>
                            <td>
                                <strong><?= e($r['title']) ?></strong>
                                <div class="text-sm text-muted"><?= e($r['venue_name'] ?? 'TBA') ?> &middot; <?= e($r['category']) ?></div>
                            </td>
                            <td class="nowrap text-sm"><?= e(format_datetime($r['start_datetime'])) ?></td>
                            <td style="min-width:110px;">
                                <div class="text-sm"><strong><?= (int) $r['reg_count'] ?></strong> / <?= (int) $r['capacity'] ?></div>
                                <div class="progress-bar" style="margin-top:4px;"><div class="progress-fill<?= $pct >= 80 ? ' is-accent' : '' ?>" style="width:<?= $pct ?>%"></div></div>
                            </td>
                            <td><?= status_badge((string) $r['status']) ?></td>
                            <td><a class="btn btn-secondary btn-sm btn-inline" href="<?= e(app_url('organizer/event_view.php?id=' . (int) $r['event_id'])) ?>">View</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php elseif ($tableType === 'approvals'): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Event</th><th>Organizer</th><th>Schedule</th><th>Conflict</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($tableRows as $r): ?>
                        <tr>
                            <td>
                                <strong><?= e($r['title']) ?></strong>
                                <div class="text-sm text-muted"><?= e($r['venue_name'] ?? 'No venue') ?> &middot; <?= e($r['category']) ?></div>
                            </td>
                            <td><?= e($r['organizer_name']) ?></td>
                            <td class="nowrap text-sm"><?= e(format_datetime($r['start_datetime'])) ?></td>
                            <td>
                                <?php if ($r['conflict_state'] === 'conflict'): ?>
                                    <span class="badge badge-rejected"><?= (int) $r['conflict_count'] ?> conflict<?= (int) $r['conflict_count'] === 1 ? '' : 's' ?></span>
                                <?php elseif ($r['conflict_state'] === 'no_venue'): ?>
                                    <span class="badge badge-pending">No venue</span>
                                <?php else: ?>
                                    <span class="badge badge-approved">Clear</span>
                                <?php endif; ?>
                            </td>
                            <td><a class="btn btn-sm btn-inline" href="<?= e(app_url('approver/review_event.php?id=' . (int) $r['event_id'])) ?>">Review</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php elseif ($tableType === 'tickets'): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Event</th><th>When</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($tableRows as $r): ?>
                        <tr>
                            <td>
                                <strong><?= e($r['title']) ?></strong>
                                <div class="text-sm text-muted"><?= e($r['venue_name'] ?? 'TBA') ?></div>
                            </td>
                            <td class="nowrap text-sm"><?= e(format_datetime($r['start_datetime'])) ?></td>
                            <td><?= (int) $r['checked_in'] > 0 ? '<span class="badge badge-approved">Checked In</span>' : '<span class="badge badge-registered">Registered</span>' ?></td>
                            <td><a class="btn btn-sm btn-inline" href="<?= e(app_url('student/ticket.php?code=' . urlencode((string) $r['ticket_code']))) ?>">QR Ticket</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <aside class="dash-side">
        <section class="card">
            <div class="card-head">
                <h2>Quick Actions</h2>
            </div>
            <div class="quick-grid">
                <?php foreach ($quickActions as $qa): ?>
                    <a class="quick-tile tone-<?= e($qa['tone']) ?>" href="<?= e(app_url($qa['url'])) ?>">
                        <span class="quick-icon"><?= nav_icon_svg($qa['icon']) ?></span>
                        <strong><?= e($qa['label']) ?></strong>
                        <span class="quick-desc"><?= e($qa['desc']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>

        <?php if ($role === 'admin'): ?>
            <section class="card">
                <div class="card-head">
                    <h2>Event Pipeline</h2>
                    <a class="link text-sm" href="<?= e(app_url('reports/index.php')) ?>">Details</a>
                </div>
                <?php
                $pipelineStatuses = [
                    'draft' => ['Draft', 'muted'],
                    'pending' => ['Pending', 'marigold'],
                    'approved' => ['Approved', 'green'],
                    'ended' => ['Ended', 'muted'],
                    'rejected' => ['Rejected', 'red'],
                ];
                $maxPipe = max(1, ...array_values(array_map(fn($k) => $statusCounts[$k] ?? 0, array_keys($pipelineStatuses))));
                ?>
                <?php foreach ($pipelineStatuses as $key => [$lbl, $barTone]): ?>
                    <?php $cnt = $statusCounts[$key] ?? 0; ?>
                    <div class="pipe-row">
                        <span><?= e($lbl) ?></span>
                        <div class="progress-bar"><div class="progress-fill bar-<?= e($barTone) ?>" style="width:<?= round(($cnt / $maxPipe) * 100) ?>%"></div></div>
                        <strong><?= $cnt ?></strong>
                    </div>
                <?php endforeach; ?>

                <div class="role-breakdown">
                    <?php foreach (['admin', 'approver', 'organizer', 'student'] as $rk): ?>
                        <div class="role-mini">
                            <span class="role-pill role-<?= e($rk) ?>"><?= e(ucfirst($rk)) ?></span>
                            <strong><?= (int) ($roleCounts[$rk] ?? 0) ?></strong>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php elseif ($role === 'approver'): ?>
            <section class="card">
                <div class="card-head"><h2>Conflict Snapshot</h2></div>
                <div class="snapshot-list">
                    <div class="snapshot-item">
                        <span class="badge badge-approved">Clear</span>
                        <span>Ready to approve</span>
                        <strong><?= (int) $conflictSummary['clear'] ?></strong>
                    </div>
                    <div class="snapshot-item">
                        <span class="badge badge-rejected">Conflict</span>
                        <span>Venue overlap found</span>
                        <strong><?= (int) $conflictSummary['conflict'] ?></strong>
                    </div>
                    <div class="snapshot-item">
                        <span class="badge badge-pending">No venue</span>
                        <span>Missing venue assignment</span>
                        <strong><?= (int) $conflictSummary['no_venue'] ?></strong>
                    </div>
                </div>
            </section>
        <?php elseif ($role === 'organizer' && $spotlight): ?>
            <?php $fillPct = (int) $spotlight['capacity'] > 0 ? min(100, (int) round(((int) $spotlight['reg_count'] / (int) $spotlight['capacity']) * 100)) : 0; ?>
            <section class="card spotlight-card">
                <p class="spotlight-kicker">Next Live Event</p>
                <h3><?= e($spotlight['title']) ?></h3>
                <p class="spotlight-meta">
                    <?= e(format_datetime($spotlight['start_datetime'])) ?><br>
                    <?= e($spotlight['venue_name'] ?? 'TBA') ?>
                </p>
                <div class="spotlight-progress">
                    <div class="text-sm" style="display:flex;justify-content:space-between;margin-bottom:5px;">
                        <span>Registrations</span>
                        <strong><?= (int) $spotlight['reg_count'] ?> / <?= (int) $spotlight['capacity'] ?></strong>
                    </div>
                    <div class="progress-bar progress-dark"><div class="progress-fill is-accent" style="width:<?= $fillPct ?>%"></div></div>
                </div>
                <a class="btn btn-accent btn-sm" href="<?= e(app_url('organizer/scan.php?event_id=' . (int) $spotlight['event_id'])) ?>">Launch QR Scanner</a>
            </section>
        <?php elseif ($role === 'student' && $spotlight): ?>
            <section class="card spotlight-card">
                <p class="spotlight-kicker">Next Ticket</p>
                <h3><?= e($spotlight['title']) ?></h3>
                <p class="spotlight-meta">
                    <?= e(format_datetime($spotlight['start_datetime'])) ?><br>
                    <?= e($spotlight['venue_name'] ?? 'TBA') ?>
                </p>
                <div class="ticket-code-pill" style="margin:0 0 14px;"><?= e($spotlight['ticket_code']) ?></div>
                <a class="btn btn-accent btn-sm" href="<?= e(app_url('student/ticket.php?code=' . urlencode((string) $spotlight['ticket_code']))) ?>">Open QR Ticket</a>
            </section>
        <?php endif; ?>
    </aside>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
