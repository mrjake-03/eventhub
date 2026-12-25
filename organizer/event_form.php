<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role(['organizer', 'admin']);

$userId  = current_user_id();
$isAdmin = current_user_role() === 'admin';
$eventId = (int) ($_GET['id'] ?? $_POST['event_id'] ?? 0);

$existing = null;
if ($eventId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM events WHERE event_id = ?');
    $stmt->execute([$eventId]);
    $existing = $stmt->fetch();
    if (!$existing || (!$isAdmin && (int) $existing['organizer_id'] !== $userId)) {
        flash_set('error', 'Event not found or access denied.');
        redirect_to('organizer/events.php');
    }
    if (!in_array($existing['status'], ['draft', 'rejected'], true) && !$isAdmin) {
        flash_set('error', 'Only draft or rejected events can be edited.');
        redirect_to('organizer/event_view.php?id=' . $eventId);
    }
}

$venues = $pdo->query('SELECT venue_id, venue_name, location, capacity FROM venues WHERE is_active = 1 ORDER BY venue_name ASC')->fetchAll();
$venueMap = [];
foreach ($venues as $v) {
    $venueMap[(int) $v['venue_id']] = $v;
}

$form = [
    'title'                 => (string) ($existing['title'] ?? ''),
    'category'              => (string) ($existing['category'] ?? 'Workshop'),
    'venue_id'              => (int) ($existing['venue_id'] ?? 0),
    'description'           => (string) ($existing['description'] ?? ''),
    'start_datetime'        => format_input_datetime($existing['start_datetime'] ?? null),
    'end_datetime'          => format_input_datetime($existing['end_datetime'] ?? null),
    'registration_deadline' => format_input_datetime($existing['registration_deadline'] ?? null),
    'capacity'              => (string) ($existing['capacity'] ?? 50),
];

$errors = [];
$conflicts = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $submitMode = (string) ($_POST['submit_mode'] ?? 'draft');

    $form['title']                 = trim((string) ($_POST['title'] ?? ''));
    $form['category']              = trim((string) ($_POST['category'] ?? 'General'));
    $form['venue_id']              = (int) ($_POST['venue_id'] ?? 0);
    $form['description']           = trim((string) ($_POST['description'] ?? ''));
    $form['start_datetime']        = trim((string) ($_POST['start_datetime'] ?? ''));
    $form['end_datetime']          = trim((string) ($_POST['end_datetime'] ?? ''));
    $form['registration_deadline'] = trim((string) ($_POST['registration_deadline'] ?? ''));
    $form['capacity']              = trim((string) ($_POST['capacity'] ?? ''));

    $startSql    = parse_datetime_input($form['start_datetime']);
    $endSql      = parse_datetime_input($form['end_datetime']);
    $deadlineSql = parse_datetime_input($form['registration_deadline']);
    $capacity    = (int) $form['capacity'];

    if ($form['title'] === '') {
        $errors[] = 'Event title is required.';
    }
    if ($form['description'] === '') {
        $errors[] = 'Event description is required.';
    }
    if (!$startSql || !$endSql) {
        $errors[] = 'Valid start and end date/times are required.';
    } elseif (strtotime($endSql) <= strtotime($startSql)) {
        $errors[] = 'End time must be after the start time.';
    }
    if ($deadlineSql && $startSql && strtotime($deadlineSql) > strtotime($startSql)) {
        $errors[] = 'Registration deadline cannot be after the event starts.';
    }
    if ($capacity < 1) {
        $errors[] = 'Capacity must be at least 1.';
    }
    if ($form['venue_id'] > 0 && isset($venueMap[$form['venue_id']])) {
        $venueCap = (int) $venueMap[$form['venue_id']]['capacity'];
        if ($capacity > $venueCap) {
            $errors[] = "Event capacity ($capacity) exceeds {$venueMap[$form['venue_id']]['venue_name']} capacity ($venueCap).";
        }
    } elseif (in_array($submitMode, ['submit', 'approve'], true)) {
        $errors[] = 'Select a venue before submitting or approving an event.';
    }

    if ($submitMode === 'approve' && !$isAdmin) {
        $errors[] = 'Only administrators can directly approve from this form.';
    }

    if ($form['venue_id'] > 0 && $startSql && $endSql && strtotime($endSql) > strtotime($startSql)) {
        $conflicts = find_venue_conflicts($pdo, $form['venue_id'], $startSql, $endSql, $eventId > 0 ? $eventId : null, false);
        if (!empty($conflicts) && in_array($submitMode, ['submit', 'approve'], true)) {
            $errors[] = 'This venue already has an approved event overlapping that time. Pick another time or venue first.';
        }
    }

    if (empty($errors)) {
        if ($submitMode === 'approve' && $isAdmin) {
            $newStatus   = 'approved';
            $submittedAt = date('Y-m-d H:i:s');
            $approvedBy  = $userId;
            $approvedAt  = date('Y-m-d H:i:s');
        } elseif ($submitMode === 'keep' && $existing && $isAdmin) {
            $newStatus   = (string) $existing['status'];
            $submittedAt = null;
            $approvedBy  = $existing['approved_by'];
            $approvedAt  = $existing['approved_at'];
        } elseif ($submitMode === 'submit') {
            $newStatus   = 'pending';
            $submittedAt = date('Y-m-d H:i:s');
            $approvedBy  = null;
            $approvedAt  = null;
        } else {
            $newStatus   = 'draft';
            $submittedAt = null;
            $approvedBy  = null;
            $approvedAt  = null;
        }
        $venueVal = $form['venue_id'] > 0 ? $form['venue_id'] : null;

        if ($eventId > 0) {
            $pdo->prepare(
                'UPDATE events
                 SET venue_id = ?, title = ?, category = ?, description = ?,
                     start_datetime = ?, end_datetime = ?, capacity = ?, registration_deadline = ?,
                     status = ?, submitted_at = COALESCE(?, submitted_at),
                     approved_by = ?, approved_at = ?, rejection_reason = NULL
                 WHERE event_id = ?'
            )->execute([
                $venueVal, $form['title'], $form['category'], $form['description'],
                $startSql, $endSql, $capacity, $deadlineSql,
                $newStatus, $submittedAt,
                $approvedBy, $approvedAt, $eventId,
            ]);
            $actionLog = $submitMode === 'approve' ? 'event_approved' : ($submitMode === 'submit' ? 'event_submitted' : 'event_updated');
            log_action($pdo, $userId, $actionLog, 'event', $eventId, $form['title']);
            $msg = match ($submitMode) {
                'approve' => 'Event saved and approved immediately!',
                'submit'  => 'Event updated and submitted for approval.',
                'keep'    => 'Event changes saved.',
                default   => 'Event draft saved.',
            };
            flash_set('success', $msg);
            redirect_to('organizer/event_view.php?id=' . $eventId);
        } else {
            $pdo->prepare(
                'INSERT INTO events
                    (organizer_id, venue_id, title, category, description, start_datetime, end_datetime, capacity, registration_deadline, status, submitted_at, approved_by, approved_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $userId, $venueVal, $form['title'], $form['category'], $form['description'],
                $startSql, $endSql, $capacity, $deadlineSql, $newStatus, $submittedAt, $approvedBy, $approvedAt,
            ]);
            $newId = (int) $pdo->lastInsertId();
            $actionLog = $submitMode === 'approve' ? 'event_approved' : ($submitMode === 'submit' ? 'event_submitted' : 'event_created');
            log_action($pdo, $userId, $actionLog, 'event', $newId, $form['title']);
            $msg = match ($submitMode) {
                'approve' => 'Event created and approved immediately!',
                'submit'  => 'Event created and submitted for approval.',
                default   => 'Event draft created.',
            };
            flash_set('success', $msg);
            redirect_to('organizer/event_view.php?id=' . $newId);
        }
    }
}

$pageTitle = $eventId > 0 ? 'Edit Event' : 'Create Event';
$activeNav = 'new_event';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <h1><?= $eventId > 0 ? 'Edit Event' : 'Create Event' ?></h1>
        <p class="text-muted">Save a draft to refine later, or submit directly to an approver.</p>
    </div>
    <div class="hero-actions">
        <a class="btn btn-secondary btn-inline" href="<?= e(app_url('organizer/events.php')) ?>">&larr; Back to My Events</a>
    </div>
</div>

<?php if ($existing && $existing['status'] === 'rejected' && !empty($existing['rejection_reason'])): ?>
    <div class="alert">
        <strong>Previous rejection reason:</strong> <?= e($existing['rejection_reason']) ?>
    </div>
<?php endif; ?>

<?php if (!empty($errors)): ?>
    <div class="alert">
        <strong>Please fix the following:</strong>
        <ul style="margin:6px 0 0;padding-left:18px;">
            <?php foreach ($errors as $err): ?>
                <li><?= e($err) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if (!empty($conflicts)): ?>
    <div class="alert alert-warning">
        <strong>Venue conflict detected:</strong>
        <ul style="margin:6px 0 0;padding-left:18px;">
            <?php foreach ($conflicts as $c): ?>
                <li><?= e($c['title']) ?> (<?= e(format_datetime($c['start_datetime'])) ?> – <?= e(format_time($c['end_datetime'])) ?>)</li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if (empty($venues)): ?>
    <div class="alert alert-info">
        No active venues exist yet. You can save as a draft now, and ask an administrator to add a venue in <strong>Admin → Venues</strong> before submitting for approval.
    </div>
<?php endif; ?>

<section class="card">
    <form method="post" action="<?= e(app_url('organizer/event_form.php' . ($eventId > 0 ? '?id=' . $eventId : ''))) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="event_id" value="<?= $eventId ?>">
        <div class="form-grid">
            <div class="field span-2">
                <label for="title">Event title</label>
                <input type="text" id="title" name="title" value="<?= e($form['title']) ?>" placeholder="e.g. Intro to IoT Workshop" required>
            </div>

            <div class="field">
                <label for="category">Category</label>
                <select id="category" name="category">
                    <?php foreach (EVENT_CATEGORIES as $cat): ?>
                        <option value="<?= e($cat) ?>" <?= $form['category'] === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <label for="venue_id">Venue</label>
                <select id="venue_id" name="venue_id">
                    <option value="0">— Select venue —</option>
                    <?php foreach ($venues as $v): ?>
                        <option value="<?= (int) $v['venue_id'] ?>"
                                data-capacity="<?= (int) $v['capacity'] ?>"
                                <?= $form['venue_id'] === (int) $v['venue_id'] ? 'selected' : '' ?>>
                            <?= e($v['venue_name']) ?> — <?= e($v['location']) ?> (cap: <?= (int) $v['capacity'] ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <label for="start_datetime">Start date &amp; time</label>
                <input type="datetime-local" id="start_datetime" name="start_datetime" value="<?= e($form['start_datetime']) ?>" required>
            </div>

            <div class="field">
                <label for="end_datetime">End date &amp; time</label>
                <input type="datetime-local" id="end_datetime" name="end_datetime" value="<?= e($form['end_datetime']) ?>" required>
            </div>

            <div class="field">
                <label for="capacity">Expected capacity (max attendees)</label>
                <input type="number" id="capacity" name="capacity" min="1" value="<?= e($form['capacity']) ?>" required>
                <span class="field-help" id="capacityHelp">Must not exceed the selected venue capacity.</span>
            </div>

            <div class="field">
                <label for="registration_deadline">Registration deadline (optional)</label>
                <input type="datetime-local" id="registration_deadline" name="registration_deadline" value="<?= e($form['registration_deadline']) ?>">
            </div>

            <div class="field span-2">
                <label for="description">Description</label>
                <textarea id="description" name="description" rows="5" placeholder="Describe the event, speakers, prerequisites, and what attendees should bring." required><?= e($form['description']) ?></textarea>
            </div>
        </div>

        <div class="form-actions">
            <?php if ($isAdmin && $existing && in_array($existing['status'], ['pending', 'approved', 'cancelled'], true)): ?>
                <button type="submit" name="submit_mode" value="keep" class="btn btn-inline">Save Changes</button>
            <?php endif; ?>
            <button type="submit" name="submit_mode" value="draft" class="btn btn-secondary btn-inline">Save as Draft</button>
            <button type="submit" name="submit_mode" value="submit" class="btn btn-accent btn-inline">Save &amp; Submit for Approval</button>
            <?php if ($isAdmin): ?>
                <button type="submit" name="submit_mode" value="approve" class="btn btn-success btn-inline">Save &amp; Approve Now</button>
            <?php endif; ?>
        </div>
    </form>
</section>

<?php
$extraScripts = <<<'HTML'
<script>
(() => {
    const sel = document.getElementById('venue_id');
    const help = document.getElementById('capacityHelp');
    const capInput = document.getElementById('capacity');
    const update = () => {
        const opt = sel.options[sel.selectedIndex];
        const cap = opt?.dataset?.capacity;
        if (cap) {
            help.textContent = `Venue maximum capacity: ${cap}.`;
            capInput.max = cap;
        } else {
            help.textContent = 'Must not exceed the selected venue capacity.';
            capInput.removeAttribute('max');
        }
    };
    sel?.addEventListener('change', update);
    update();
})();
</script>
HTML;
require __DIR__ . '/../includes/footer.php';
?>
