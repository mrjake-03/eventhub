<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mailer.php';
require_role(['approver', 'admin']);

$eventId = (int) ($_GET['id'] ?? $_POST['event_id'] ?? 0);
$userId  = current_user_id();

$stmt = $pdo->prepare(
    'SELECT e.*, v.venue_name, v.location, v.capacity AS venue_capacity,
            u.user_id AS org_user_id, u.full_name AS organizer_name, u.email AS organizer_email,
            ap.full_name AS approver_name
     FROM events e
     JOIN users u ON u.user_id = e.organizer_id
     LEFT JOIN venues v ON v.venue_id = e.venue_id
     LEFT JOIN users ap ON ap.user_id = e.approved_by
     WHERE e.event_id = ?'
);
$stmt->execute([$eventId]);
$ev = $stmt->fetch();

if (!$ev) {
    flash_set('error', 'Event not found.');
    redirect_to('approver/reviews.php');
}

$approvedConflicts = [];
$pendingConflicts  = [];
if ($ev['venue_id']) {
    $approvedConflicts = find_venue_conflicts($pdo, (int) $ev['venue_id'], (string) $ev['start_datetime'], (string) $ev['end_datetime'], $eventId, false);
    $allConflicts      = find_venue_conflicts($pdo, (int) $ev['venue_id'], (string) $ev['start_datetime'], (string) $ev['end_datetime'], $eventId, true);
    $pendingConflicts  = array_values(array_filter($allConflicts, fn($c) => $c['status'] === 'pending'));
}
$capacityOk = !$ev['venue_id'] || ((int) $ev['capacity'] <= (int) $ev['venue_capacity']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $decision = (string) ($_POST['decision'] ?? '');
    $reason   = trim((string) ($_POST['rejection_reason'] ?? ''));

    if ($ev['status'] !== 'pending') {
        flash_set('error', 'Only pending events can be approved or rejected.');
        redirect_to('approver/review_event.php?id=' . $eventId);
    }

    if ($decision === 'approve') {
        if (!$ev['venue_id']) {
            flash_set('error', 'Cannot approve an event without an assigned venue.');
        } elseif (!empty($approvedConflicts)) {
            flash_set('error', 'Cannot approve: venue conflict exists with an already approved event.');
        } elseif (!$capacityOk) {
            flash_set('error', 'Cannot approve: event capacity exceeds venue capacity.');
        } else {
            $pdo->prepare(
                "UPDATE events SET status = 'approved', approved_by = ?, approved_at = NOW(), rejection_reason = NULL WHERE event_id = ?"
            )->execute([$userId, $eventId]);

            send_event_status_notification($pdo, $ev, ['user_id' => $ev['org_user_id'], 'full_name' => $ev['organizer_name'], 'email' => $ev['organizer_email']], 'approved');
            log_action($pdo, $userId, 'event_approved', 'event', $eventId, $ev['title']);
            flash_set('success', 'Event approved! Organizer has been notified.');
            redirect_to('approver/reviews.php?status=pending');
        }
        redirect_to('approver/review_event.php?id=' . $eventId);
    }

    if ($decision === 'reject') {
        if ($reason === '') {
            flash_set('error', 'Please provide a rejection reason so the organizer knows what to fix.');
            redirect_to('approver/review_event.php?id=' . $eventId);
        }
        $pdo->prepare(
            "UPDATE events SET status = 'rejected', approved_by = ?, approved_at = NOW(), rejection_reason = ? WHERE event_id = ?"
        )->execute([$userId, $reason, $eventId]);

        send_event_status_notification($pdo, $ev, ['user_id' => $ev['org_user_id'], 'full_name' => $ev['organizer_name'], 'email' => $ev['organizer_email']], 'rejected', $reason);
        log_action($pdo, $userId, 'event_rejected', 'event', $eventId, $ev['title'] . ' — ' . $reason);
        flash_set('success', 'Event rejected and feedback sent to organizer.');
        redirect_to('approver/reviews.php?status=pending');
    }
}

$pageTitle = 'Review: ' . $ev['title'];
$activeNav = 'reviews';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <div class="mb-2"><?= status_badge((string) $ev['status']) ?></div>
        <h1><?= e($ev['title']) ?></h1>
        <p class="text-muted">Submitted by <?= e($ev['organizer_name']) ?> (<?= e($ev['organizer_email']) ?>)</p>
    </div>
    <div class="hero-actions">
        <a class="btn btn-secondary btn-inline" href="<?= e(app_url('approver/reviews.php')) ?>">&larr; Back to Queue</a>
        <?php if (current_user_role() === 'admin'): ?>
            <a class="btn btn-secondary btn-inline" href="<?= e(app_url('organizer/event_form.php?id=' . $eventId)) ?>">Edit Event</a>
            <a class="btn btn-secondary btn-inline" href="<?= e(app_url('organizer/event_view.php?id=' . $eventId)) ?>">Event Details</a>
        <?php endif; ?>
    </div>
</div>

<div class="grid-2">
    <section class="card">
        <div class="card-head"><h2>Submission Details</h2></div>
        <dl class="kv-list">
            <dt>Category</dt><dd><?= e($ev['category']) ?></dd>
            <dt>Venue</dt><dd><?= e($ev['venue_name'] ?? 'Not assigned') ?><?php if (!empty($ev['location'])): ?> <span class="text-muted">(<?= e($ev['location']) ?>)</span><?php endif; ?></dd>
            <dt>Schedule</dt><dd><?= e(format_datetime($ev['start_datetime'])) ?> – <?= e(format_datetime($ev['end_datetime'])) ?></dd>
            <dt>Reg. Deadline</dt><dd><?= e(format_datetime($ev['registration_deadline'])) ?></dd>
            <dt>Capacity</dt>
            <dd>
                <?= (int) $ev['capacity'] ?>
                <?php if ($ev['venue_id']): ?>
                    / <?= (int) $ev['venue_capacity'] ?> venue max
                    <?= $capacityOk ? '<span class="badge badge-approved">OK</span>' : '<span class="badge badge-rejected">Exceeds</span>' ?>
                <?php endif; ?>
            </dd>
            <dt>Submitted</dt><dd><?= e(format_datetime($ev['submitted_at'])) ?></dd>
            <dt>Description</dt><dd><?= nl2br(e($ev['description'])) ?></dd>
        </dl>
    </section>

    <section class="card">
        <div class="card-head"><h2>Venue Conflict Check</h2></div>
        <?php if (!$ev['venue_id']): ?>
            <div class="alert">No venue is assigned to this event. Reject it so the organizer can select a venue.</div>
        <?php elseif (!empty($approvedConflicts)): ?>
            <div class="alert">
                <strong>Blocking conflict found!</strong> This venue already has <?= count($approvedConflicts) ?> approved overlapping event(s):
                <ul style="margin:6px 0 0;padding-left:18px;">
                    <?php foreach ($approvedConflicts as $c): ?>
                        <li>
                            <strong><?= e($c['title']) ?></strong> by <?= e($c['organizer_name']) ?><br>
                            <span class="text-sm"><?= e(format_datetime($c['start_datetime'])) ?> – <?= e(format_time($c['end_datetime'])) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php else: ?>
            <div class="alert alert-success">
                <strong>No approved conflicts.</strong> <?= e($ev['venue_name']) ?> is available for this time window.
            </div>
        <?php endif; ?>

        <?php if (!empty($pendingConflicts)): ?>
            <div class="alert alert-warning">
                <strong>Heads up:</strong> <?= count($pendingConflicts) ?> other <em>pending</em> event(s) also request this venue and time:
                <ul style="margin:6px 0 0;padding-left:18px;">
                    <?php foreach ($pendingConflicts as $c): ?>
                        <li>
                            <a class="link" href="<?= e(app_url('approver/review_event.php?id=' . (int) $c['event_id'])) ?>"><?= e($c['title']) ?></a>
                            (<?= e(format_datetime($c['start_datetime'])) ?> – <?= e(format_time($c['end_datetime'])) ?>)
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($ev['status'] === 'pending'): ?>
            <hr style="border:0;border-top:1px solid var(--line-light);margin:20px 0;">
            <form method="post" action="<?= e(app_url('approver/review_event.php?id=' . $eventId)) ?>" class="mb-2">
                <?= csrf_field() ?>
                <input type="hidden" name="decision" value="approve">
                <button type="submit" class="btn btn-success" <?= (!$ev['venue_id'] || !empty($approvedConflicts) || !$capacityOk) ? 'disabled' : '' ?>>
                    Approve Event
                </button>
            </form>

            <form method="post" action="<?= e(app_url('approver/review_event.php?id=' . $eventId)) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="decision" value="reject">
                <div class="field">
                    <label for="rejection_reason">Rejection reason (required if rejecting)</label>
                    <textarea id="rejection_reason" name="rejection_reason" rows="3" placeholder="Explain why the request is rejected or what needs to change..." required></textarea>
                </div>
                <button type="submit" class="btn btn-danger">Reject Event</button>
            </form>
        <?php else: ?>
            <p class="text-muted mb-0">
                Status: <strong><?= e(ucfirst($ev['status'])) ?></strong>
                <?php if (!empty($ev['approver_name'])): ?>
                    by <?= e($ev['approver_name']) ?> on <?= e(format_datetime($ev['approved_at'])) ?>
                <?php endif; ?>
            </p>
            <?php if (!empty($ev['rejection_reason'])): ?>
                <div class="alert mt-2" style="margin-top:12px;">
                    <strong>Reason:</strong> <?= nl2br(e($ev['rejection_reason'])) ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
