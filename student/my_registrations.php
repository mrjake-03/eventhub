<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('student');

$userId = current_user_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $regId  = (int) ($_POST['registration_id'] ?? 0);

    if ($action === 'cancel') {
        $stmt = $pdo->prepare(
            "SELECT r.registration_id, e.event_id, e.title, e.start_datetime
             FROM registrations r
             JOIN events e ON e.event_id = r.event_id
             WHERE r.registration_id = ? AND r.student_id = ? AND r.status = 'registered'"
        );
        $stmt->execute([$regId, $userId]);
        $row = $stmt->fetch();
        if ($row && strtotime((string) $row['start_datetime']) > time()) {
            $pdo->prepare("UPDATE registrations SET status = 'cancelled', cancelled_at = NOW() WHERE registration_id = ?")
                ->execute([$regId]);
            log_action($pdo, $userId, 'registration_cancelled', 'event', (int) $row['event_id'], $row['title']);
            flash_set('success', 'Registration cancelled.');
        } else {
            flash_set('error', 'Cannot cancel this registration.');
        }
        redirect_to('student/my_registrations.php');
    }
}

$stmt = $pdo->prepare(
    "SELECT r.*, e.title, e.category, e.start_datetime, e.end_datetime, e.status AS event_status,
            v.venue_name, v.location,
            a.checked_in_at, a.attendance_status
     FROM registrations r
     JOIN events e ON e.event_id = r.event_id
     LEFT JOIN venues v ON v.venue_id = e.venue_id
     LEFT JOIN attendance a ON a.registration_id = r.registration_id
     WHERE r.student_id = ?
     ORDER BY e.start_datetime DESC"
);
$stmt->execute([$userId]);
$regs = $stmt->fetchAll();

$pageTitle = 'My Registrations';
$activeNav = 'my_registrations';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <h1>My Registrations</h1>
        <p class="text-muted">Access your QR tickets and track your attendance history.</p>
    </div>
    <div class="hero-actions">
        <a class="btn btn-inline" href="<?= e(app_url('student/calendar.php')) ?>">Browse Events</a>
    </div>
</div>

<section class="card">
    <?php if (empty($regs)): ?>
        <div class="empty-state">
            <p>You have not registered for any events yet.</p>
            <a class="btn btn-inline" href="<?= e(app_url('student/calendar.php')) ?>">Explore Event Calendar</a>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Schedule</th>
                        <th>Venue</th>
                        <th>Ticket Code</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($regs as $r): ?>
                    <?php
                    $isCancelled = ($r['event_status'] === 'cancelled' || $r['status'] === 'cancelled');
                    $isEnded     = ($r['event_status'] === 'ended' || strtotime((string) $r['end_datetime']) <= time());
                    $isMissed    = (!$isCancelled && empty($r['checked_in_at']) && $isEnded);
                    $canCancel   = (!$isCancelled && !$isEnded && empty($r['checked_in_at']) && strtotime((string) $r['start_datetime']) > time());
                    ?>
                    <tr>
                        <td>
                            <strong><?= e($r['title']) ?></strong>
                            <div class="text-sm text-muted"><?= e($r['category']) ?></div>
                        </td>
                        <td class="nowrap"><?= e(format_datetime($r['start_datetime'])) ?></td>
                        <td><?= e($r['venue_name'] ?? 'TBA') ?></td>
                        <td><code><?= e($r['ticket_code']) ?></code></td>
                        <td>
                            <?php if ($isCancelled): ?>
                                <span class="badge badge-cancelled">Cancelled</span>
                                <?php if ($r['event_status'] === 'cancelled'): ?>
                                    <div class="text-sm text-muted">Event cancelled</div>
                                <?php endif; ?>
                            <?php elseif (!empty($r['checked_in_at'])): ?>
                                <?php if (($r['attendance_status'] ?? 'on_time') === 'late'): ?>
                                    <span class="badge badge-late">Attended (Late)</span>
                                <?php else: ?>
                                    <span class="badge badge-approved">Attended</span>
                                <?php endif; ?>
                                <div class="text-sm text-muted"><?= e(format_time($r['checked_in_at'])) ?></div>
                            <?php elseif ($isMissed): ?>
                                <span class="badge badge-missed">Missed</span>
                                <div class="text-sm text-muted">Event ended</div>
                            <?php else: ?>
                                <?= status_badge((string) $r['status']) ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="actions-cell">
                                <?php if (!$isCancelled && !$isMissed): ?>
                                    <a class="btn btn-sm btn-inline" href="<?= e(app_url('student/ticket.php?code=' . urlencode((string) $r['ticket_code']))) ?>">QR Ticket</a>
                                <?php elseif ($isMissed): ?>
                                    <span class="text-muted text-sm">Expired</span>
                                <?php endif; ?>
                                <?php if ($canCancel): ?>
                                    <form class="inline-form" method="post" action="<?= e(app_url('student/my_registrations.php')) ?>" onsubmit="return confirm('Cancel this registration?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="cancel">
                                        <input type="hidden" name="registration_id" value="<?= (int) $r['registration_id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm btn-inline">Cancel</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
