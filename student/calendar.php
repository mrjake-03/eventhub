<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mailer.php';
require_role(['student', 'approver', 'admin']);

$userId = current_user_id();
$role   = current_user_role();

// Handle register / cancel actions (students)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $role === 'student') {
    require_csrf();
    $action  = (string) ($_POST['action'] ?? '');
    $eventId = (int) ($_POST['event_id'] ?? 0);

    $stmt = $pdo->prepare(
        "SELECT e.*, v.venue_name, v.location,
                (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.event_id AND r.status = 'registered') AS reg_count
         FROM events e
         LEFT JOIN venues v ON v.venue_id = e.venue_id
         WHERE e.event_id = ? AND e.status = 'approved'"
    );
    $stmt->execute([$eventId]);
    $ev = $stmt->fetch();

    if (!$ev) {
        flash_set('error', 'Event not found or not open for registration.');
        redirect_to('student/calendar.php');
    }

    if ($action === 'register') {
        $deadlinePassed = $ev['registration_deadline'] && strtotime((string) $ev['registration_deadline']) < time();
        $alreadyStarted = strtotime((string) $ev['end_datetime']) < time();

        if ($alreadyStarted) {
            flash_set('error', 'This event has already ended.');
        } elseif ($deadlinePassed) {
            flash_set('error', 'The registration deadline for this event has passed.');
        } else {
            // Check existing registration
            $ex = $pdo->prepare('SELECT * FROM registrations WHERE event_id = ? AND student_id = ? LIMIT 1');
            $ex->execute([$eventId, $userId]);
            $existingReg = $ex->fetch();

            if ($existingReg && $existingReg['status'] === 'registered') {
                flash_set('info', 'You are already registered for this event.');
                redirect_to('student/ticket.php?code=' . urlencode((string) $existingReg['ticket_code']));
            }

            if ((int) $ev['reg_count'] >= (int) $ev['capacity']) {
                flash_set('error', 'Sorry, this event is already full.');
            } else {
                $ticketCode = $existingReg ? (string) $existingReg['ticket_code'] : generate_ticket_code();
                if ($existingReg) {
                    $pdo->prepare("UPDATE registrations SET status = 'registered', cancelled_at = NULL, registered_at = NOW() WHERE registration_id = ?")
                        ->execute([(int) $existingReg['registration_id']]);
                } else {
                    $pdo->prepare('INSERT INTO registrations (event_id, student_id, ticket_code, status) VALUES (?, ?, ?, ?)')
                        ->execute([$eventId, $userId, $ticketCode, 'registered']);
                }

                $uStmt = $pdo->prepare('SELECT user_id, full_name, email FROM users WHERE user_id = ?');
                $uStmt->execute([$userId]);
                $student = $uStmt->fetch();
                if ($student) {
                    send_registration_confirmation($pdo, $student, $ev, $ticketCode);
                }

                log_action($pdo, $userId, 'event_registered', 'event', $eventId, $ev['title'] . " ($ticketCode)");
                flash_set('success', 'You are registered! Your QR ticket is ready and a confirmation email has been queued.');
                redirect_to('student/ticket.php?code=' . urlencode($ticketCode));
            }
        }
        redirect_to('student/calendar.php');
    }

    if ($action === 'cancel') {
        $pdo->prepare("UPDATE registrations SET status = 'cancelled', cancelled_at = NOW() WHERE event_id = ? AND student_id = ? AND status = 'registered'")
            ->execute([$eventId, $userId]);
        log_action($pdo, $userId, 'registration_cancelled', 'event', $eventId, $ev['title']);
        flash_set('success', 'Registration cancelled.');
        redirect_to('student/calendar.php');
    }
}

$view     = (string) ($_GET['view'] ?? 'list');
if (!in_array($view, ['list', 'month'], true)) {
    $view = 'list';
}
$search   = trim((string) ($_GET['q'] ?? ''));
$category = trim((string) ($_GET['category'] ?? ''));
$monthParam = (string) ($_GET['month'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
    $monthParam = date('Y-m');
}
$monthStart = strtotime($monthParam . '-01');
$prevMonth  = date('Y-m', strtotime('-1 month', $monthStart));
$nextMonth  = date('Y-m', strtotime('+1 month', $monthStart));

$where = [];
$params = [];
if ($view === 'list') {
    $where[] = "e.status = 'approved'";
    $where[] = 'e.end_datetime > NOW()';
} else {
    $where[] = "e.status IN ('approved', 'ended')";
    $mStartSql = date('Y-m-01 00:00:00', $monthStart);
    $mEndSql   = date('Y-m-t 23:59:59', $monthStart);
    $where[] = 'e.start_datetime BETWEEN ? AND ?';
    $params[] = $mStartSql;
    $params[] = $mEndSql;
}
if ($search !== '') {
    $where[] = '(e.title LIKE ? OR e.description LIKE ? OR v.venue_name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if ($category !== '') {
    $where[] = 'e.category = ?';
    $params[] = $category;
}

$sql = "SELECT e.*, v.venue_name, v.location, u.full_name AS organizer_name,
               (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.event_id AND r.status = 'registered') AS reg_count,
               (SELECT r2.ticket_code FROM registrations r2 WHERE r2.event_id = e.event_id AND r2.student_id = ? AND r2.status = 'registered' LIMIT 1) AS my_ticket
        FROM events e
        LEFT JOIN venues v ON v.venue_id = e.venue_id
        JOIN users u ON u.user_id = e.organizer_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY e.start_datetime ASC";
array_unshift($params, $userId);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$events = $stmt->fetchAll();

// Group by day for month view
$eventsByDay = [];
foreach ($events as $ev) {
    $day = date('Y-m-d', strtotime((string) $ev['start_datetime']));
    $eventsByDay[$day][] = $ev;
}

$pageTitle = 'Event Calendar';
$activeNav = 'calendar';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <h1>Event Calendar</h1>
        <p class="text-muted">Discover approved campus events, reserve your spot, and grab your QR ticket.</p>
    </div>
    <div class="hero-actions">
        <a class="tab<?= $view === 'list' ? ' is-active' : '' ?>" href="<?= e(app_url('student/calendar.php?view=list&q=' . urlencode($search) . '&category=' . urlencode($category))) ?>">Upcoming List</a>
        <a class="tab<?= $view === 'month' ? ' is-active' : '' ?>" href="<?= e(app_url('student/calendar.php?view=month&month=' . urlencode($monthParam) . '&category=' . urlencode($category))) ?>">Month Grid</a>
    </div>
</div>

<section class="card">
    <form class="filter-bar" method="get" action="<?= e(app_url('student/calendar.php')) ?>">
        <input type="hidden" name="view" value="<?= e($view) ?>">
        <input type="hidden" name="month" value="<?= e($monthParam) ?>">
        <div class="field">
            <label for="q">Search events</label>
            <input type="text" id="q" name="q" value="<?= e($search) ?>" placeholder="Title, keyword, or venue">
        </div>
        <div class="field field-sm">
            <label for="category">Category</label>
            <select id="category" name="category">
                <option value="">All categories</option>
                <?php foreach (EVENT_CATEGORIES as $cat): ?>
                    <option value="<?= e($cat) ?>" <?= $category === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-secondary btn-inline">Filter</button>
    </form>
</section>

<?php if ($view === 'month'): ?>
    <section class="card">
        <div class="card-head">
            <a class="btn btn-secondary btn-sm btn-inline" href="<?= e(app_url('student/calendar.php?view=month&month=' . $prevMonth . '&category=' . urlencode($category))) ?>">&larr; <?= e(date('M Y', strtotime($prevMonth . '-01'))) ?></a>
            <h2><?= e(date('F Y', $monthStart)) ?></h2>
            <a class="btn btn-secondary btn-sm btn-inline" href="<?= e(app_url('student/calendar.php?view=month&month=' . $nextMonth . '&category=' . urlencode($category))) ?>"><?= e(date('M Y', strtotime($nextMonth . '-01'))) ?> &rarr;</a>
        </div>
        <div class="calendar-grid">
            <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $dow): ?>
                <div class="cal-head"><?= $dow ?></div>
            <?php endforeach; ?>
            <?php
            $firstDow = (int) date('w', $monthStart);
            $daysInMonth = (int) date('t', $monthStart);
            $today = date('Y-m-d');
            for ($i = 0; $i < $firstDow; $i++) {
                echo '<div class="cal-cell is-muted"></div>';
            }
            for ($d = 1; $d <= $daysInMonth; $d++) {
                $dateKey = $monthParam . '-' . str_pad((string) $d, 2, '0', STR_PAD_LEFT);
                $isToday = ($dateKey === $today);
                echo '<div class="cal-cell' . ($isToday ? ' is-today' : '') . '">';
                echo '<div class="cal-day">' . $d . '</div>';
                foreach ($eventsByDay[$dateKey] ?? [] as $ev) {
                    $cls = !empty($ev['my_ticket']) ? 'cal-event is-registered' : 'cal-event';
                    $href = !empty($ev['my_ticket'])
                        ? app_url('student/ticket.php?code=' . urlencode((string) $ev['my_ticket']))
                        : app_url('student/calendar.php?view=list&q=' . urlencode((string) $ev['title']));
                    echo '<a class="' . $cls . '" href="' . e($href) . '" title="' . e($ev['title'] . ' (' . format_time($ev['start_datetime']) . ')') . '">'
                       . e(format_time($ev['start_datetime'])) . ' ' . e($ev['title']) . '</a>';
                }
                echo '</div>';
            }
            $trailing = (7 - (($firstDow + $daysInMonth) % 7)) % 7;
            for ($i = 0; $i < $trailing; $i++) {
                echo '<div class="cal-cell is-muted"></div>';
            }
            ?>
        </div>
        <p class="text-sm text-muted" style="margin:12px 0 0;">Green events indicate events you are already registered for.</p>
    </section>
<?php else: ?>
    <?php if (empty($events)): ?>
        <section class="card"><div class="empty-state"><p>No upcoming approved events match your search right now.</p></div></section>
    <?php else: ?>
        <div class="grid-3">
            <?php foreach ($events as $ev): ?>
                <?php
                $spotsLeft = max(0, (int) $ev['capacity'] - (int) $ev['reg_count']);
                $fillPct = (int) $ev['capacity'] > 0 ? min(100, round(((int) $ev['reg_count'] / (int) $ev['capacity']) * 100)) : 0;
                $deadlinePassed = $ev['registration_deadline'] && strtotime((string) $ev['registration_deadline']) < time();
                ?>
                <article class="event-card">
                    <div class="event-card-top">
                        <span class="badge badge-logged"><?= e($ev['category']) ?></span>
                        <?php if (!empty($ev['my_ticket'])): ?>
                            <span class="badge badge-approved">Registered</span>
                        <?php elseif ($spotsLeft === 0): ?>
                            <span class="badge badge-rejected">Full</span>
                        <?php endif; ?>
                    </div>
                    <h3><?= e($ev['title']) ?></h3>
                    <div class="event-meta">
                        <span><strong>When:</strong> <?= e(format_datetime($ev['start_datetime'])) ?> – <?= e(format_time($ev['end_datetime'])) ?></span>
                        <span><strong>Venue:</strong> <?= e($ev['venue_name'] ?? 'TBA') ?></span>
                        <span><strong>Host:</strong> <?= e($ev['organizer_name']) ?></span>
                    </div>
                    <p class="text-sm text-muted mb-0"><?= e(mb_strimwidth((string) $ev['description'], 0, 120, '…')) ?></p>
                    <div>
                        <div class="text-sm text-muted" style="display:flex;justify-content:space-between;margin-bottom:4px;">
                            <span><?= (int) $ev['reg_count'] ?> / <?= (int) $ev['capacity'] ?> registered</span>
                            <span><?= $spotsLeft ?> left</span>
                        </div>
                        <div class="progress-bar"><div class="progress-fill<?= $fillPct >= 85 ? ' is-accent' : '' ?>" style="width:<?= $fillPct ?>%"></div></div>
                    </div>
                    <div class="event-card-foot">
                        <?php if (!empty($ev['my_ticket'])): ?>
                            <a class="btn btn-sm btn-inline" href="<?= e(app_url('student/ticket.php?code=' . urlencode((string) $ev['my_ticket']))) ?>">View QR Ticket</a>
                            <form class="inline-form" method="post" action="<?= e(app_url('student/calendar.php')) ?>" onsubmit="return confirm('Cancel your registration?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="cancel">
                                <input type="hidden" name="event_id" value="<?= (int) $ev['event_id'] ?>">
                                <button type="submit" class="btn btn-danger btn-sm btn-inline">Cancel</button>
                            </form>
                        <?php elseif ($role === 'student'): ?>
                            <form method="post" action="<?= e(app_url('student/calendar.php')) ?>" style="width:100%;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="register">
                                <input type="hidden" name="event_id" value="<?= (int) $ev['event_id'] ?>">
                                <button type="submit" class="btn btn-sm" <?= ($spotsLeft === 0 || $deadlinePassed) ? 'disabled' : '' ?>>
                                    <?= $deadlinePassed ? 'Deadline Passed' : ($spotsLeft === 0 ? 'Event Full' : 'Register & Get QR') ?>
                                </button>
                            </form>
                        <?php else: ?>
                            <a class="btn btn-secondary btn-sm btn-inline" href="<?= e(app_url('organizer/event_view.php?id=' . (int) $ev['event_id'])) ?>">View Details</a>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
