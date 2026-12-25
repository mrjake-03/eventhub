<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mailer.php';
require_role(['organizer', 'admin', 'approver']);

$eventId = (int) ($_GET['id'] ?? $_POST['event_id'] ?? 0);
$userId  = current_user_id();
$role    = current_user_role();

$stmt = $pdo->prepare(
    'SELECT e.*, v.venue_name, v.location, v.capacity AS venue_capacity,
            u.full_name AS organizer_name, u.email AS organizer_email,
            ap.full_name AS approver_name
     FROM events e
     JOIN users u ON u.user_id = e.organizer_id
     LEFT JOIN venues v ON v.venue_id = e.venue_id
     LEFT JOIN users ap ON ap.user_id = e.approved_by
     WHERE e.event_id = ?'
);
$stmt->execute([$eventId]);
$ev = $stmt->fetch();

if (!$ev || ($role === 'organizer' && (int) $ev['organizer_id'] !== $userId)) {
    flash_set('error', 'Event not found or access denied.');
    redirect_to($role === 'approver' ? 'approver/reviews.php' : 'organizer/events.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($role, ['organizer', 'admin'], true)) {
    require_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'submit' && in_array($ev['status'], ['draft', 'rejected'], true)) {
        if (!$ev['venue_id']) {
            flash_set('error', 'Assign a venue first.');
        } else {
            $pdo->prepare("UPDATE events SET status = 'pending', submitted_at = NOW(), rejection_reason = NULL WHERE event_id = ?")
                ->execute([$eventId]);
            log_action($pdo, $userId, 'event_submitted', 'event', $eventId, $ev['title']);
            flash_set('success', 'Event submitted for approval.');
        }
        redirect_to('organizer/event_view.php?id=' . $eventId);
    }

    if ($action === 'cancel' && $ev['status'] !== 'cancelled') {
        $cancelledRegs = cancel_event_and_registrations($pdo, $eventId, $userId, (string) $ev['title']);
        $msg = 'Event cancelled.';
        if ($cancelledRegs > 0) {
            $msg .= " {$cancelledRegs} student registration" . ($cancelledRegs === 1 ? '' : 's') . ' also marked as cancelled.';
        }
        flash_set('success', $msg);
        redirect_to('organizer/event_view.php?id=' . $eventId);
    }

    if ($action === 'send_reminders' && $ev['status'] === 'approved') {
        $sent = send_upcoming_reminders($pdo, 24, $eventId, true);
        log_action($pdo, $userId, 'reminders_sent', 'event', $eventId, "Queued $sent reminder(s)");
        flash_set('success', "Queued $sent reminder email(s) to registered students (viewable in Admin → Email Outbox).");
        redirect_to('organizer/event_view.php?id=' . $eventId);
    }
}

$attStmt = $pdo->prepare(
    "SELECT r.registration_id, r.ticket_code, r.status, r.registered_at,
            u.full_name, u.email, u.username,
            a.checked_in_at, a.check_in_method, a.attendance_status
     FROM registrations r
     JOIN users u ON u.user_id = r.student_id
     LEFT JOIN attendance a ON a.registration_id = r.registration_id
     WHERE r.event_id = ?
     ORDER BY r.status ASC, a.checked_in_at DESC, u.full_name ASC"
);
$attStmt->execute([$eventId]);
$attendees = $attStmt->fetchAll();

$isEventEnded = ($ev['status'] === 'ended' || strtotime((string) $ev['end_datetime']) <= time());

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $rows = [];
    foreach ($attendees as $a) {
        if ($ev['status'] === 'cancelled' || $a['status'] === 'cancelled') {
            $attLabel = 'cancelled';
        } elseif (!empty($a['checked_in_at'])) {
            $attLabel = ($a['attendance_status'] ?? 'on_time');
        } elseif ($isEventEnded) {
            $attLabel = 'missed';
        } else {
            $attLabel = 'pending';
        }
        $rows[] = [
            $a['full_name'],
            $a['email'],
            $a['ticket_code'],
            $a['status'],
            $attLabel,
            $a['registered_at'],
            $a['checked_in_at'] ?? '',
            $a['check_in_method'] ?? '',
        ];
    }
    send_csv_download('attendance_event_' . $eventId . '.csv', ['Name', 'Email', 'Ticket Code', 'Registration Status', 'Attendance Status', 'Registered At', 'Checked In At', 'Method'], $rows);
}

$registeredCount = 0;
$checkedInCount  = 0;
foreach ($attendees as $a) {
    if ($a['status'] === 'registered') {
        $registeredCount++;
    }
    if (!empty($a['checked_in_at'])) {
        $checkedInCount++;
    }
}
$rate = $registeredCount > 0 ? round(($checkedInCount / $registeredCount) * 100) : 0;

$pageTitle = $ev['title'];
$activeNav = $role === 'approver' ? 'reviews' : 'my_events';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <div class="mb-2"><?= status_badge((string) $ev['status']) ?></div>
        <h1><?= e($ev['title']) ?></h1>
        <p class="text-muted"><?= e($ev['category']) ?> &middot; Organized by <?= e($ev['organizer_name']) ?></p>
    </div>
    <div class="hero-actions">
        <a class="btn btn-secondary btn-inline" href="<?= e(app_url($role === 'approver' ? 'approver/reviews.php' : 'organizer/events.php')) ?>">&larr; Back</a>
        <?php if ($role === 'admin' || (in_array($role, ['organizer', 'admin'], true) && in_array($ev['status'], ['draft', 'rejected'], true))): ?>
            <a class="btn btn-secondary btn-inline" href="<?= e(app_url('organizer/event_form.php?id=' . $eventId)) ?>">Edit</a>
        <?php endif; ?>
        <?php if (in_array($role, ['organizer', 'admin'], true) && in_array($ev['status'], ['draft', 'rejected'], true)): ?>
            <form class="inline-form" method="post" action="<?= e(app_url('organizer/event_view.php?id=' . $eventId)) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="submit">
                <button type="submit" class="btn btn-accent btn-inline">Submit for Approval</button>
            </form>
        <?php endif; ?>
        <?php if (in_array($role, ['approver', 'admin'], true) && $ev['status'] === 'pending'): ?>
            <a class="btn btn-success btn-inline" href="<?= e(app_url('approver/review_event.php?id=' . $eventId)) ?>">Review / Approve</a>
        <?php endif; ?>
        <?php if ($ev['status'] === 'approved' && in_array($role, ['organizer', 'admin'], true)): ?>
            <a class="btn btn-inline" href="<?= e(app_url('organizer/scan.php?event_id=' . $eventId)) ?>">Open QR Scanner</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($ev['status'] === 'rejected' && !empty($ev['rejection_reason'])): ?>
    <div class="alert">
        <strong>Rejection reason:</strong> <?= nl2br(e($ev['rejection_reason'])) ?>
    </div>
<?php endif; ?>

<div class="stat-grid">
    <div class="stat-card">
        <span class="stat-value"><?= $registeredCount ?> / <?= (int) $ev['capacity'] ?></span>
        <span class="stat-label">Registered Students</span>
    </div>
    <div class="stat-card">
        <span class="stat-value"><?= $checkedInCount ?></span>
        <span class="stat-label">Checked In</span>
    </div>
    <div class="stat-card">
        <span class="stat-value"><?= $rate ?>%</span>
        <span class="stat-label">Attendance Rate</span>
    </div>
</div>

<div class="grid-2">
    <section class="card">
        <div class="card-head"><h2>Event Details</h2></div>
        <dl class="kv-list">
            <dt>Schedule</dt>
            <dd><?= e(format_datetime($ev['start_datetime'])) ?> – <?= e(format_datetime($ev['end_datetime'])) ?></dd>
            <dt>Venue</dt>
            <dd><?= e($ev['venue_name'] ?? 'TBA') ?><?php if (!empty($ev['location'])): ?> <span class="text-muted">(<?= e($ev['location']) ?>)</span><?php endif; ?></dd>
            <dt>Reg. Deadline</dt>
            <dd><?= e(format_datetime($ev['registration_deadline'])) ?></dd>
            <dt>Approver</dt>
            <dd><?= e($ev['approver_name'] ?? '—') ?><?php if (!empty($ev['approved_at'])): ?> on <?= e(format_datetime($ev['approved_at'])) ?><?php endif; ?></dd>
            <dt>Description</dt>
            <dd><?= nl2br(e($ev['description'])) ?></dd>
        </dl>
    </section>

    <section class="card">
        <div class="card-head"><h2>Quick Actions</h2></div>
        <div class="form-actions" style="flex-direction:column;align-items:stretch;">
            <a class="btn btn-secondary" href="<?= e(app_url('organizer/event_view.php?id=' . $eventId . '&export=csv')) ?>">Export Attendance CSV</a>
            <?php if ($ev['status'] === 'approved' && in_array($role, ['organizer', 'admin'], true)): ?>
                <form method="post" action="<?= e(app_url('organizer/event_view.php?id=' . $eventId)) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="send_reminders">
                    <button type="submit" class="btn btn-accent">Send Reminder Emails Now</button>
                </form>
            <?php endif; ?>
            <?php if (!in_array($ev['status'], ['cancelled', 'ended'], true) && in_array($role, ['organizer', 'admin'], true)): ?>
                <form method="post" action="<?= e(app_url('organizer/event_view.php?id=' . $eventId)) ?>" onsubmit="return confirm('Cancel this event?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cancel">
                    <button type="submit" class="btn btn-danger">Cancel Event</button>
                </form>
            <?php endif; ?>
        </div>
    </section>
</div>

<section class="card">
    <div class="card-head">
        <h2>Attendee Roster (<?= count($attendees) ?>)</h2>
    </div>
    <?php if (empty($attendees)): ?>
        <div class="empty-state"><p>No students have registered yet.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Email</th>
                        <th>Ticket Code</th>
                        <th>Registration</th>
                        <th>Check-In</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($attendees as $a): ?>
                    <tr>
                        <td><strong><?= e($a['full_name']) ?></strong></td>
                        <td><?= e($a['email']) ?></td>
                        <td><code><?= e($a['ticket_code']) ?></code></td>
                        <td><?= status_badge((string) $a['status']) ?></td>
                        <td>
                            <?php if ($ev['status'] === 'cancelled' || $a['status'] === 'cancelled'): ?>
                                <span class="badge badge-cancelled">Cancelled</span>
                            <?php elseif (!empty($a['checked_in_at'])): ?>
                                <?php if (($a['attendance_status'] ?? 'on_time') === 'late'): ?>
                                    <span class="badge badge-late">Checked in (Late)</span>
                                <?php else: ?>
                                    <span class="badge badge-approved">Checked in</span>
                                <?php endif; ?>
                                <div class="text-sm text-muted"><?= e(format_datetime($a['checked_in_at'])) ?> (<?= e($a['check_in_method']) ?>)</div>
                            <?php elseif ($isEventEnded): ?>
                                <span class="badge badge-missed">Missed</span>
                                <div class="text-sm text-muted">Did not attend</div>
                            <?php else: ?>
                                <span class="text-muted">Not yet</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
