<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$search       = trim((string) ($_GET['q'] ?? ''));
$actionFilter = trim((string) ($_GET['action'] ?? ''));
$fromDate     = trim((string) ($_GET['from'] ?? ''));
$toDate       = trim((string) ($_GET['to'] ?? ''));

$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(l.details LIKE ? OR u.full_name LIKE ? OR u.email LIKE ? OR l.ip_address LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($actionFilter !== '') {
    $where[] = 'l.action = ?';
    $params[] = $actionFilter;
}
if ($fromDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
    $where[] = 'l.created_at >= ?';
    $params[] = $fromDate . ' 00:00:00';
}
if ($toDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
    $where[] = 'l.created_at <= ?';
    $params[] = $toDate . ' 23:59:59';
}

$sql = 'SELECT l.*, u.full_name, u.email, u.user_role
        FROM system_logs l
        LEFT JOIN users u ON u.user_id = l.user_id';
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY l.created_at DESC LIMIT 300';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $rows = [];
    foreach ($logs as $l) {
        $rows[] = [
            $l['created_at'],
            $l['full_name'] ?? 'System',
            $l['email'] ?? '',
            $l['action'],
            $l['entity_type'] ?? '',
            $l['entity_id'] ?? '',
            $l['details'] ?? '',
            $l['ip_address'] ?? '',
        ];
    }
    send_csv_download('eventhub_audit_logs.csv', ['Timestamp', 'User', 'Email', 'Action', 'Entity', 'Entity ID', 'Details', 'IP'], $rows);
}

$actionOptions = $pdo->query('SELECT DISTINCT action FROM system_logs ORDER BY action ASC')->fetchAll(PDO::FETCH_COLUMN);

$pageTitle = 'Audit Logs';
$activeNav = 'logs';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <h1>Audit Logs</h1>
        <p class="text-muted">Track logins, approvals, user/venue changes, registrations, and check-ins.</p>
    </div>
    <div class="hero-actions">
        <a class="btn btn-secondary btn-inline" href="<?= e(app_url('admin/logs.php?export=csv&q=' . urlencode($search) . '&action=' . urlencode($actionFilter) . '&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate))) ?>">Export CSV</a>
    </div>
</div>

<section class="card">
    <form class="filter-bar" method="get" action="<?= e(app_url('admin/logs.php')) ?>">
        <div class="field">
            <label for="q">Search</label>
            <input type="text" id="q" name="q" value="<?= e($search) ?>" placeholder="User, details, or IP">
        </div>
        <div class="field field-sm">
            <label for="action">Action</label>
            <select id="action" name="action">
                <option value="">All actions</option>
                <?php foreach ($actionOptions as $act): ?>
                    <option value="<?= e($act) ?>" <?= $actionFilter === $act ? 'selected' : '' ?>><?= e($act) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field field-sm">
            <label for="from">From</label>
            <input type="date" id="from" name="from" value="<?= e($fromDate) ?>">
        </div>
        <div class="field field-sm">
            <label for="to">To</label>
            <input type="date" id="to" name="to" value="<?= e($toDate) ?>">
        </div>
        <button type="submit" class="btn btn-secondary btn-inline">Filter</button>
    </form>

    <?php if (empty($logs)): ?>
        <div class="empty-state"><p>No audit log entries match your filter.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Timestamp</th>
                        <th>User</th>
                        <th>Action</th>
                        <th>Details</th>
                        <th>IP</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($logs as $l): ?>
                    <tr>
                        <td class="nowrap"><?= e(format_datetime($l['created_at'])) ?></td>
                        <td>
                            <strong><?= e($l['full_name'] ?? 'System') ?></strong>
                            <?php if (!empty($l['user_role'])): ?>
                                <div class="text-sm text-muted"><?= e(ucfirst($l['user_role'])) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><code><?= e($l['action']) ?></code></td>
                        <td><?= e($l['details'] ?? '—') ?></td>
                        <td class="nowrap text-muted text-sm"><?= e($l['ip_address'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
