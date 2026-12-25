<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role(['organizer', 'admin']);

$userId  = current_user_id();
$isAdmin = current_user_role() === 'admin';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action  = (string) ($_POST['action'] ?? '');
    $eventId = (int) ($_POST['event_id'] ?? 0);

    $stmt = $pdo->prepare('SELECT * FROM events WHERE event_id = ?');
    $stmt->execute([$eventId]);
    $ev = $stmt->fetch();

    if (!$ev || (!$isAdmin && (int) $ev['organizer_id'] !== $userId)) {
        flash_set('error', 'Event not found or access denied.');
        redirect_to('organizer/events.php');
    }

    if ($action === 'submit') {
        if (!in_array($ev['status'], ['draft', 'rejected'], true)) {
            flash_set('error', 'Only draft or rejected events can be submitted for approval.');
        } elseif (!$ev['venue_id']) {
            flash_set('error', 'Please assign a venue before submitting for approval.');
        } else {
            $pdo->prepare("UPDATE events SET status = 'pending', submitted_at = NOW(), rejection_reason = NULL WHERE event_id = ?")
                ->execute([$eventId]);
            log_action($pdo, $userId, 'event_submitted', 'event', $eventId, $ev['title']);
            flash_set('success', 'Event submitted for approval.');
        }
        redirect_to('organizer/events.php');
    }

    if ($action === 'cancel') {
        if ($ev['status'] === 'cancelled') {
            flash_set('error', 'Event is already cancelled.');
        } else {
            $cancelledRegs = cancel_event_and_registrations($pdo, $eventId, $userId, (string) $ev['title']);
            $msg = 'Event cancelled.';
            if ($cancelledRegs > 0) {
                $msg .= " {$cancelledRegs} student registration" . ($cancelledRegs === 1 ? '' : 's') . ' also marked as cancelled.';
            }
            flash_set('success', $msg);
        }
        redirect_to('organizer/events.php');
    }
}

$statusFilter = (string) ($_GET['status'] ?? 'all');
$validStatuses = ['all', 'draft', 'pending', 'approved', 'ended', 'rejected', 'cancelled'];
if (!in_array($statusFilter, $validStatuses, true)) {
    $statusFilter = 'all';
}

$where = [];
$params = [];
if (!$isAdmin) {
    $where[] = 'e.organizer_id = ?';
    $params[] = $userId;
}
if ($statusFilter !== 'all') {
    $where[] = 'e.status = ?';
    $params[] = $statusFilter;
}

$sql = "SELECT e.*, v.venue_name, u.full_name AS organizer_name,
               (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.event_id AND r.status = 'registered') AS reg_count,
               (SELECT COUNT(*) FROM attendance a WHERE a.event_id = e.event_id) AS att_count
        FROM events e
        LEFT JOIN venues v ON v.venue_id = e.venue_id
        JOIN users u ON u.user_id = e.organizer_id";
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY e.start_datetime DESC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$events = $stmt->fetchAll();

$pageTitle = $isAdmin ? 'Manage Events' : 'My Events';
$activeNav = 'my_events';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <h1><?= $isAdmin ? 'Manage Events' : 'My Events' ?></h1>
        <p class="text-muted"><?= $isAdmin ? 'Create, edit, approve, scan, or cancel any campus event.' : 'Create drafts, submit events for approval, and track registrations.' ?></p>
    </div>
    <div class="hero-actions">
        <a class="btn btn-inline" href="<?= e(app_url('organizer/event_form.php')) ?>">+ Create Event</a>
        <?php if ($isAdmin): ?>
            <a class="btn btn-secondary btn-inline" href="<?= e(app_url('approver/reviews.php?status=pending')) ?>">Approval Queue</a>
        <?php endif; ?>
    </div>
</div>

<div class="tabs">
    <?php foreach ($validStatuses as $st): ?>
        <a class="tab<?= $statusFilter === $st ? ' is-active' : '' ?>"
           href="<?= e(app_url('organizer/events.php?status=' . $st)) ?>">
            <?= e($st === 'all' ? 'All' : ucfirst($st)) ?>
        </a>
    <?php endforeach; ?>
</div>

<section class="card">
    <?php if (empty($events)): ?>
        <div class="empty-state">
            <p>No events found in this view.</p>
            <a class="btn btn-inline" href="<?= e(app_url('organizer/event_form.php')) ?>">Create your first event</a>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Title</th>
                        <?php if ($isAdmin): ?><th>Organizer</th><?php endif; ?>
                        <th>Schedule</th>
                        <th>Venue</th>
                        <th>Registered / Attended</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($events as $ev): ?>
                    <tr>
                        <td>
                            <strong><?= e($ev['title']) ?></strong>
                            <div class="text-sm text-muted"><?= e($ev['category']) ?></div>
                            <?php if ($ev['status'] === 'rejected' && !empty($ev['rejection_reason'])): ?>
                                <div class="text-sm" style="color:var(--error-text);">Reason: <?= e($ev['rejection_reason']) ?></div>
                            <?php endif; ?>
                        </td>
                        <?php if ($isAdmin): ?>
                            <td><?= e($ev['organizer_name']) ?></td>
                        <?php endif; ?>
                        <td class="nowrap">
                            <?= e(format_datetime($ev['start_datetime'])) ?>
                            <div class="text-sm text-muted">to <?= e(format_time($ev['end_datetime'])) ?></div>
                        </td>
                        <td><?= e($ev['venue_name'] ?? 'TBA') ?></td>
                        <td><?= (int) $ev['reg_count'] ?> / <?= (int) $ev['capacity'] ?>
                            <span class="text-muted text-sm">(<?= (int) $ev['att_count'] ?> in)</span>
                        </td>
                        <td><?= status_badge((string) $ev['status']) ?></td>
                        <td>
                            <div class="actions-cell">
                                <a class="btn btn-secondary btn-sm btn-inline" href="<?= e(app_url('organizer/event_view.php?id=' . (int) $ev['event_id'])) ?>">View</a>
                                <?php if ($isAdmin || in_array($ev['status'], ['draft', 'rejected'], true)): ?>
                                    <a class="btn btn-secondary btn-sm btn-inline" href="<?= e(app_url('organizer/event_form.php?id=' . (int) $ev['event_id'])) ?>">Edit</a>
                                <?php endif; ?>
                                <?php if (in_array($ev['status'], ['draft', 'rejected'], true)): ?>
                                    <form class="inline-form" method="post" action="<?= e(app_url('organizer/events.php')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="submit">
                                        <input type="hidden" name="event_id" value="<?= (int) $ev['event_id'] ?>">
                                        <button type="submit" class="btn btn-accent btn-sm btn-inline">Submit</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($isAdmin && $ev['status'] === 'pending'): ?>
                                    <a class="btn btn-success btn-sm btn-inline" href="<?= e(app_url('approver/review_event.php?id=' . (int) $ev['event_id'])) ?>">Approve / Review</a>
                                <?php endif; ?>
                                <?php if ($ev['status'] === 'approved'): ?>
                                    <a class="btn btn-sm btn-inline" href="<?= e(app_url('organizer/scan.php?event_id=' . (int) $ev['event_id'])) ?>">Scan</a>
                                <?php endif; ?>
                                <?php if ($isAdmin && !in_array($ev['status'], ['cancelled', 'ended'], true)): ?>
                                    <form class="inline-form" method="post" action="<?= e(app_url('organizer/events.php')) ?>" onsubmit="return confirm('Cancel this event and all student registrations?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="cancel">
                                        <input type="hidden" name="event_id" value="<?= (int) $ev['event_id'] ?>">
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
