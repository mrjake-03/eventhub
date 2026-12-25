<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role(['approver', 'admin']);

$statusFilter = (string) ($_GET['status'] ?? 'pending');
$validStatuses = ['pending', 'approved', 'ended', 'rejected', 'draft', 'cancelled', 'all'];
if (!in_array($statusFilter, $validStatuses, true)) {
    $statusFilter = 'pending';
}

$sql = "SELECT e.*, v.venue_name, v.capacity AS venue_capacity,
               u.full_name AS organizer_name, ap.full_name AS approver_name
        FROM events e
        JOIN users u ON u.user_id = e.organizer_id
        LEFT JOIN venues v ON v.venue_id = e.venue_id
        LEFT JOIN users ap ON ap.user_id = e.approved_by";
$params = [];
if ($statusFilter !== 'all') {
    $sql .= ' WHERE e.status = ?';
    $params[] = $statusFilter;
}
$sql .= ' ORDER BY CASE WHEN e.status = "pending" THEN 0 ELSE 1 END, e.submitted_at ASC, e.start_datetime ASC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$events = $stmt->fetchAll();

// Precompute conflict count for pending events
$conflictCounts = [];
foreach ($events as $ev) {
    if ($ev['status'] === 'pending' && $ev['venue_id']) {
        $conflicts = find_venue_conflicts($pdo, (int) $ev['venue_id'], (string) $ev['start_datetime'], (string) $ev['end_datetime'], (int) $ev['event_id'], false);
        $conflictCounts[(int) $ev['event_id']] = count($conflicts);
    } else {
        $conflictCounts[(int) $ev['event_id']] = 0;
    }
}

$counts = [];
foreach ($pdo->query('SELECT status, COUNT(*) AS c FROM events GROUP BY status')->fetchAll() as $row) {
    $counts[$row['status']] = (int) $row['c'];
}

$pageTitle = current_user_role() === 'admin' ? 'All Events & Approvals' : 'Event Approvals';
$activeNav = 'reviews';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <h1><?= e($pageTitle) ?></h1>
        <p class="text-muted">Review event submissions, run venue conflict checks, and approve or reject requests.</p>
    </div>
</div>

<div class="tabs">
    <?php foreach ($validStatuses as $st): ?>
        <?php $label = $st === 'all' ? 'All' : ucfirst($st) . (isset($counts[$st]) ? ' (' . $counts[$st] . ')' : ''); ?>
        <a class="tab<?= $statusFilter === $st ? ' is-active' : '' ?>"
           href="<?= e(app_url('approver/reviews.php?status=' . $st)) ?>">
            <?= e($label) ?>
        </a>
    <?php endforeach; ?>
</div>

<section class="card">
    <?php if (empty($events)): ?>
        <div class="empty-state">
            <p>No events found in this status queue.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Organizer</th>
                        <th>Venue</th>
                        <th>Schedule</th>
                        <th>Conflict Check</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($events as $ev): ?>
                    <?php $cCount = $conflictCounts[(int) $ev['event_id']] ?? 0; ?>
                    <tr>
                        <td>
                            <strong><?= e($ev['title']) ?></strong>
                            <div class="text-sm text-muted"><?= e($ev['category']) ?> &middot; Cap: <?= (int) $ev['capacity'] ?></div>
                        </td>
                        <td><?= e($ev['organizer_name']) ?></td>
                        <td><?= e($ev['venue_name'] ?? 'TBA') ?></td>
                        <td class="nowrap">
                            <?= e(format_datetime($ev['start_datetime'])) ?>
                            <div class="text-sm text-muted">to <?= e(format_time($ev['end_datetime'])) ?></div>
                        </td>
                        <td>
                            <?php if ($ev['status'] === 'pending'): ?>
                                <?php if ($cCount > 0): ?>
                                    <span class="badge badge-rejected"><?= $cCount ?> conflict<?= $cCount === 1 ? '' : 's' ?></span>
                                <?php elseif (!$ev['venue_id']): ?>
                                    <span class="badge badge-pending">No venue</span>
                                <?php else: ?>
                                    <span class="badge badge-approved">Clear</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="text-muted text-sm">—</span>
                            <?php endif; ?>
                        </td>
                        <td><?= status_badge((string) $ev['status']) ?></td>
                        <td>
                            <a class="btn <?= $ev['status'] === 'pending' ? 'btn-inline' : 'btn-secondary btn-inline' ?> btn-sm"
                               href="<?= e(app_url('approver/review_event.php?id=' . (int) $ev['event_id'])) ?>">
                                <?= $ev['status'] === 'pending' ? 'Review' : 'View' ?>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
