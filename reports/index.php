<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role(['admin', 'approver', 'organizer']);

$role   = current_user_role();
$userId = current_user_id();
$isOrg  = ($role === 'organizer');

$orgWhere = $isOrg ? ' WHERE e.organizer_id = ?' : '';
$orgAnd   = $isOrg ? ' AND e.organizer_id = ?' : '';
$params   = $isOrg ? [$userId] : [];

// Per-event summary
$evStmt = $pdo->prepare(
    "SELECT e.event_id, e.title, e.category, e.status, e.start_datetime, e.capacity,
            v.venue_name, u.full_name AS organizer_name,
            (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.event_id AND r.status = 'registered') AS reg_count,
            (SELECT COUNT(*) FROM attendance a WHERE a.event_id = e.event_id) AS att_count,
            (SELECT COUNT(*) FROM attendance a WHERE a.event_id = e.event_id AND a.attendance_status = 'late') AS late_count
     FROM events e
     LEFT JOIN venues v ON v.venue_id = e.venue_id
     JOIN users u ON u.user_id = e.organizer_id
     $orgWhere
     ORDER BY e.start_datetime DESC"
);
$evStmt->execute($params);
$events = $evStmt->fetchAll();

if (isset($_GET['export']) && $_GET['export'] === 'events') {
    $rows = [];
    foreach ($events as $ev) {
        $rate = (int) $ev['reg_count'] > 0 ? round(((int) $ev['att_count'] / (int) $ev['reg_count']) * 100, 1) . '%' : '0%';
        $rows[] = [
            $ev['event_id'],
            $ev['title'],
            $ev['category'],
            $ev['organizer_name'],
            $ev['venue_name'] ?? 'TBA',
            $ev['start_datetime'],
            $ev['status'],
            $ev['capacity'],
            $ev['reg_count'],
            $ev['att_count'],
            $rate,
        ];
    }
    send_csv_download('eventhub_events_report.csv', ['ID', 'Title', 'Category', 'Organizer', 'Venue', 'Start', 'Status', 'Capacity', 'Registered', 'Attended', 'Attendance Rate'], $rows);
}

$totalEvents = count($events);
$totalApproved = 0;
$totalReg = 0;
$totalAtt = 0;
$byCategory = [];
$byVenue = [];

foreach ($events as $ev) {
    if (in_array($ev['status'], ['approved', 'ended'], true)) {
        $totalApproved++;
    }
    $totalReg += (int) $ev['reg_count'];
    $totalAtt += (int) $ev['att_count'];

    $cat = (string) $ev['category'];
    $byCategory[$cat] = ($byCategory[$cat] ?? 0) + 1;

    $vName = (string) ($ev['venue_name'] ?? 'Unassigned');
    $byVenue[$vName] = ($byVenue[$vName] ?? 0) + 1;
}
arsort($byCategory);
arsort($byVenue);

$overallRate = $totalReg > 0 ? round(($totalAtt / $totalReg) * 100, 1) : 0;

$pageTitle = 'Reports & Analytics';
$activeNav = 'reports';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <h1>Reports &amp; Analytics</h1>
        <p class="text-muted"><?= $isOrg ? 'Performance summary for your events.' : 'Campus-wide event, registration, venue, and attendance metrics.' ?></p>
    </div>
    <div class="hero-actions no-print">
        <a class="btn btn-secondary btn-inline" href="<?= e(app_url('reports/index.php?export=events')) ?>">Export Events CSV</a>
        <button type="button" class="btn btn-inline" onclick="window.print()">Print Report</button>
    </div>
</div>

<section class="stat-grid">
    <div class="stat-card">
        <span class="stat-value"><?= $totalEvents ?></span>
        <span class="stat-label">Total Events</span>
    </div>
    <div class="stat-card">
        <span class="stat-value"><?= $totalApproved ?></span>
        <span class="stat-label">Approved Events</span>
    </div>
    <div class="stat-card">
        <span class="stat-value"><?= $totalReg ?></span>
        <span class="stat-label">Total Registrations</span>
    </div>
    <div class="stat-card">
        <span class="stat-value"><?= $totalAtt ?> <span class="text-sm text-muted">(<?= $overallRate ?>%)</span></span>
        <span class="stat-label">Checked In &amp; Rate</span>
    </div>
</section>

<div class="grid-2">
    <section class="card">
        <div class="card-head"><h2>Events by Category</h2></div>
        <?php if (empty($byCategory)): ?>
            <p class="text-muted mb-0">No event data yet.</p>
        <?php else: ?>
            <?php $maxCat = max($byCategory); ?>
            <?php foreach ($byCategory as $cat => $cnt): ?>
                <div class="bar-row">
                    <span><?= e($cat) ?></span>
                    <div class="progress-bar"><div class="progress-fill" style="width:<?= round(($cnt / $maxCat) * 100) ?>%"></div></div>
                    <span class="text-sm" style="text-align:right;font-weight:700;"><?= $cnt ?></span>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-head"><h2>Venue Utilization</h2></div>
        <?php if (empty($byVenue)): ?>
            <p class="text-muted mb-0">No venue data yet.</p>
        <?php else: ?>
            <?php $maxV = max($byVenue); ?>
            <?php foreach ($byVenue as $vName => $cnt): ?>
                <div class="bar-row">
                    <span title="<?= e($vName) ?>" style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= e($vName) ?></span>
                    <div class="progress-bar"><div class="progress-fill is-accent" style="width:<?= round(($cnt / $maxV) * 100) ?>%"></div></div>
                    <span class="text-sm" style="text-align:right;font-weight:700;"><?= $cnt ?></span>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <div class="card-head"><h2>Event Attendance Breakdown</h2></div>
    <?php if (empty($events)): ?>
        <div class="empty-state"><p>No events to report yet.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Date</th>
                        <th>Venue</th>
                        <th>Status</th>
                        <th>Registered</th>
                        <th>Attended</th>
                        <th>Rate</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($events as $ev): ?>
                    <?php $rate = (int) $ev['reg_count'] > 0 ? round(((int) $ev['att_count'] / (int) $ev['reg_count']) * 100) : 0; ?>
                    <tr>
                        <td>
                            <strong><?= e($ev['title']) ?></strong>
                            <div class="text-sm text-muted"><?= e($ev['category']) ?> &middot; <?= e($ev['organizer_name']) ?></div>
                        </td>
                        <td class="nowrap"><?= e(format_date($ev['start_datetime'])) ?></td>
                        <td><?= e($ev['venue_name'] ?? 'TBA') ?></td>
                        <td><?= status_badge((string) $ev['status']) ?></td>
                        <td><?= (int) $ev['reg_count'] ?> / <?= (int) $ev['capacity'] ?></td>
                        <td><?= (int) $ev['att_count'] ?><?php if ((int) ($ev['late_count'] ?? 0) > 0): ?> <span class="text-sm text-muted">(<?= (int) $ev['late_count'] ?> late)</span><?php endif; ?></td>
                        <td><strong><?= $rate ?>%</strong></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
