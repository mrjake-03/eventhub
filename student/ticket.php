<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/qr.php';
require_login();

$code   = trim((string) ($_GET['code'] ?? ''));
$userId = current_user_id();
$role   = current_user_role();

$stmt = $pdo->prepare(
    "SELECT r.*, e.title, e.category, e.start_datetime, e.end_datetime, e.registration_deadline, e.status AS event_status,
            v.venue_name, v.location,
            u.full_name AS student_name, u.email AS student_email,
            a.checked_in_at, a.attendance_status
     FROM registrations r
     JOIN events e ON e.event_id = r.event_id
     JOIN users u ON u.user_id = r.student_id
     LEFT JOIN venues v ON v.venue_id = e.venue_id
     LEFT JOIN attendance a ON a.registration_id = r.registration_id
     WHERE r.ticket_code = ?
     LIMIT 1"
);
$stmt->execute([$code]);
$ticket = $stmt->fetch();

if (!$ticket || ($role === 'student' && (int) $ticket['student_id'] !== $userId)) {
    flash_set('error', 'Ticket not found or access denied.');
    redirect_to($role === 'student' ? 'student/my_registrations.php' : 'dashboard.php');
}

$qrSvg = QrSvg::render((string) $ticket['ticket_code'], 184, 4);

$pageTitle = 'Event Ticket';
$activeNav = 'my_registrations';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero no-print">
    <div>
        <h1>Your Event Ticket</h1>
        <p class="text-muted">Show this QR code at the venue entrance to check in.</p>
    </div>
    <div class="hero-actions">
        <button type="button" class="btn btn-inline" onclick="window.print()">Print / Save PDF</button>
        <a class="btn btn-secondary btn-inline" href="<?= e(app_url('student/my_registrations.php')) ?>">&larr; My Registrations</a>
    </div>
</div>

<div class="ticket ticket-real">
    <div class="ticket-main">
        <p class="ticket-label">EventHub &middot; <?= e($ticket['category']) ?></p>
        <p class="ticket-title"><?= e($ticket['title']) ?></p>
        <p class="ticket-detail"><?= e(format_datetime($ticket['start_datetime'])) ?> – <?= e(format_time($ticket['end_datetime'])) ?></p>
        <p class="ticket-detail"><?= e($ticket['venue_name'] ?? 'TBA') ?><?php if (!empty($ticket['location'])): ?>, <?= e($ticket['location']) ?><?php endif; ?></p>
        <p class="ticket-detail" style="margin-top:12px;">Attendee: <strong style="color:#fff;"><?= e($ticket['student_name']) ?></strong></p>
        <?php
        $ticketEnded = ($ticket['event_status'] === 'ended' || strtotime((string) $ticket['end_datetime']) <= time());
        $ticketDeadlinePassed = (!empty($ticket['registration_deadline']) && strtotime((string) $ticket['registration_deadline']) <= time());
        ?>
        <?php if ($ticket['event_status'] === 'cancelled' || $ticket['status'] === 'cancelled'): ?>
            <p style="margin:12px 0 0;"><span class="badge badge-rejected"><?= $ticket['event_status'] === 'cancelled' ? 'Event Cancelled' : 'Ticket Cancelled' ?></span></p>
        <?php elseif (!empty($ticket['checked_in_at'])): ?>
            <?php if (($ticket['attendance_status'] ?? 'on_time') === 'late'): ?>
                <p style="margin:12px 0 0;"><span class="badge badge-late">Checked in (Late) &middot; <?= e(format_datetime($ticket['checked_in_at'])) ?></span></p>
            <?php else: ?>
                <p style="margin:12px 0 0;"><span class="badge badge-approved">Checked in <?= e(format_datetime($ticket['checked_in_at'])) ?></span></p>
            <?php endif; ?>
        <?php elseif ($ticketEnded): ?>
            <p style="margin:12px 0 0;"><span class="badge badge-missed">Event Ended &middot; Ticket Expired</span></p>
        <?php elseif ($ticketDeadlinePassed): ?>
            <p style="margin:12px 0 0;"><span class="badge badge-late">Registration Deadline Passed &middot; May be marked Late</span></p>
        <?php endif; ?>
    </div>
    <div class="ticket-stub">
        <div class="qr-box"><?= $qrSvg ?></div>
        <div>
            <p>Scan this code at the door or provide the ticket code below:</p>
            <div class="ticket-code-pill"><?= e($ticket['ticket_code']) ?></div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
