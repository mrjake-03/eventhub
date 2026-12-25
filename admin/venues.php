<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_venue') {
        $editId   = (int) ($_POST['venue_id'] ?? 0);
        $name     = trim((string) ($_POST['venue_name'] ?? ''));
        $location = trim((string) ($_POST['location'] ?? ''));
        $capacity = (int) ($_POST['capacity'] ?? 0);
        $desc     = trim((string) ($_POST['description'] ?? ''));

        if ($name === '' || $location === '' || $capacity < 1) {
            flash_set('error', 'Venue name, location, and a capacity of at least 1 are required.');
        } else {
            $dup = $pdo->prepare('SELECT venue_id FROM venues WHERE venue_name = ? AND venue_id <> ? LIMIT 1');
            $dup->execute([$name, $editId]);
            if ($dup->fetch()) {
                flash_set('error', 'A venue with that name already exists.');
            } elseif ($editId > 0) {
                $pdo->prepare(
                    'UPDATE venues SET venue_name = ?, location = ?, capacity = ?, description = ? WHERE venue_id = ?'
                )->execute([$name, $location, $capacity, $desc !== '' ? $desc : null, $editId]);
                log_action($pdo, current_user_id(), 'venue_updated', 'venue', $editId, $name);
                flash_set('success', 'Venue updated.');
            } else {
                $pdo->prepare(
                    'INSERT INTO venues (venue_name, location, capacity, description, is_active) VALUES (?, ?, ?, ?, 1)'
                )->execute([$name, $location, $capacity, $desc !== '' ? $desc : null]);
                $newId = (int) $pdo->lastInsertId();
                log_action($pdo, current_user_id(), 'venue_created', 'venue', $newId, "$name (cap: $capacity)");
                flash_set('success', "Added venue: $name.");
            }
        }
        redirect_to('admin/venues.php');
    }

    if ($action === 'toggle_active') {
        $venueId = (int) ($_POST['venue_id'] ?? 0);
        $stmt = $pdo->prepare('SELECT venue_name, is_active FROM venues WHERE venue_id = ?');
        $stmt->execute([$venueId]);
        $v = $stmt->fetch();
        if ($v) {
            $newState = ((int) $v['is_active'] === 1) ? 0 : 1;
            $pdo->prepare('UPDATE venues SET is_active = ? WHERE venue_id = ?')->execute([$newState, $venueId]);
            log_action($pdo, current_user_id(), $newState ? 'venue_activated' : 'venue_deactivated', 'venue', $venueId, $v['venue_name']);
            flash_set('success', $newState ? 'Venue activated.' : 'Venue deactivated.');
        }
        redirect_to('admin/venues.php');
    }

    if ($action === 'delete_venue') {
        $venueId = (int) ($_POST['venue_id'] ?? 0);
        $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM events WHERE venue_id = ?');
        $cntStmt->execute([$venueId]);
        if ((int) $cntStmt->fetchColumn() > 0) {
            flash_set('error', 'Cannot delete a venue that has events attached. Deactivate it instead.');
        } else {
            $pdo->prepare('DELETE FROM venues WHERE venue_id = ?')->execute([$venueId]);
            log_action($pdo, current_user_id(), 'venue_deleted', 'venue', $venueId, 'Deleted unused venue');
            flash_set('success', 'Venue deleted.');
        }
        redirect_to('admin/venues.php');
    }
}

$editId = (int) ($_GET['edit'] ?? 0);
$editing = null;
if ($editId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM venues WHERE venue_id = ?');
    $stmt->execute([$editId]);
    $editing = $stmt->fetch() ?: null;
}

$venues = $pdo->query(
    "SELECT v.*,
            (SELECT COUNT(*) FROM events e WHERE e.venue_id = v.venue_id AND e.status = 'approved' AND e.end_datetime >= NOW()) AS upcoming_events,
            (SELECT COUNT(*) FROM events e WHERE e.venue_id = v.venue_id) AS total_events
     FROM venues v
     ORDER BY v.is_active DESC, v.venue_name ASC"
)->fetchAll();

$pageTitle = 'Manage Venues';
$activeNav = 'venues';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <h1>Venues</h1>
        <p class="text-muted">Manage campus rooms, halls, and capacities used for event scheduling and conflict checks.</p>
    </div>
</div>

<section class="card">
    <div class="card-head">
        <h2><?= $editing ? 'Edit Venue' : 'Add New Venue' ?></h2>
        <?php if ($editing): ?>
            <a class="link text-sm" href="<?= e(app_url('admin/venues.php')) ?>">Cancel edit</a>
        <?php endif; ?>
    </div>
    <form method="post" action="<?= e(app_url('admin/venues.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_venue">
        <input type="hidden" name="venue_id" value="<?= (int) ($editing['venue_id'] ?? 0) ?>">
        <div class="form-grid">
            <div class="field">
                <label for="venue_name">Venue name</label>
                <input type="text" id="venue_name" name="venue_name" value="<?= e($editing['venue_name'] ?? '') ?>" placeholder="e.g. Main Auditorium" required>
            </div>
            <div class="field">
                <label for="location">Building / Location</label>
                <input type="text" id="location" name="location" value="<?= e($editing['location'] ?? '') ?>" placeholder="e.g. Science Building, 2F" required>
            </div>
            <div class="field">
                <label for="capacity">Maximum capacity</label>
                <input type="number" id="capacity" name="capacity" min="1" max="50000" value="<?= e($editing['capacity'] ?? 50) ?>" required>
            </div>
            <div class="field span-2">
                <label for="description">Notes / Amenities</label>
                <textarea id="description" name="description" rows="2" placeholder="Projector, sound system, air-conditioning, etc."><?= e($editing['description'] ?? '') ?></textarea>
            </div>
        </div>
        <button type="submit" class="btn btn-inline"><?= $editing ? 'Save Venue' : 'Add Venue' ?></button>
    </form>
</section>

<section class="card">
    <div class="card-head">
        <h2>Venue Directory (<?= count($venues) ?>)</h2>
    </div>
    <?php if (empty($venues)): ?>
        <div class="empty-state">
            <p>No venues yet. Add your first campus venue above so organizers can schedule events.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Venue</th>
                        <th>Location</th>
                        <th>Capacity</th>
                        <th>Upcoming Approved</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($venues as $v): ?>
                    <tr>
                        <td>
                            <strong><?= e($v['venue_name']) ?></strong>
                            <?php if (!empty($v['description'])): ?>
                                <div class="text-sm text-muted"><?= e($v['description']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= e($v['location']) ?></td>
                        <td><?= (int) $v['capacity'] ?></td>
                        <td><?= (int) $v['upcoming_events'] ?></td>
                        <td>
                            <?= (int) $v['is_active'] === 1
                                ? '<span class="badge badge-approved">Active</span>'
                                : '<span class="badge badge-cancelled">Inactive</span>' ?>
                        </td>
                        <td>
                            <div class="actions-cell">
                                <a class="btn btn-secondary btn-sm btn-inline" href="<?= e(app_url('admin/venues.php?edit=' . (int) $v['venue_id'])) ?>">Edit</a>
                                <form class="inline-form" method="post" action="<?= e(app_url('admin/venues.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="venue_id" value="<?= (int) $v['venue_id'] ?>">
                                    <button type="submit" class="btn <?= (int) $v['is_active'] === 1 ? 'btn-danger' : 'btn-success' ?> btn-sm btn-inline">
                                        <?= (int) $v['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>
                                    </button>
                                </form>
                                <?php if ((int) $v['total_events'] === 0): ?>
                                    <form class="inline-form" method="post" action="<?= e(app_url('admin/venues.php')) ?>" onsubmit="return confirm('Delete this venue?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete_venue">
                                        <input type="hidden" name="venue_id" value="<?= (int) $v['venue_id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm btn-inline">Delete</button>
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
