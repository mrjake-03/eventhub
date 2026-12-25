<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mailer.php';
require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'run_reminders') {
        $hours = max(1, min(168, (int) ($_POST['hours'] ?? 24)));
        $sent = send_upcoming_reminders($pdo, $hours);
        log_action($pdo, current_user_id(), 'reminders_batch_run', 'email', null, "Queued $sent reminder(s) for next {$hours}h");
        flash_set('success', "Reminder check complete: $sent new reminder email(s) queued for events starting within {$hours} hours.");
        redirect_to('admin/emails.php');
    }
}

$typeFilter = (string) ($_GET['type'] ?? 'all');
$validTypes = ['all', 'account_credentials', 'otp', 'registration_confirmation', 'event_reminder', 'event_status', 'password_reset', 'general'];
if (!in_array($typeFilter, $validTypes, true)) {
    $typeFilter = 'all';
}

$previewId = (int) ($_GET['preview'] ?? 0);
$previewEmail = null;
if ($previewId > 0) {
    $pStmt = $pdo->prepare('SELECT * FROM email_queue WHERE email_id = ?');
    $pStmt->execute([$previewId]);
    $previewEmail = $pStmt->fetch() ?: null;
}

$sql = 'SELECT email_id, recipient_email, email_type, subject, status, error_message, sent_at, created_at
        FROM email_queue';
$params = [];
if ($typeFilter !== 'all') {
    $sql .= ' WHERE email_type = ?';
    $params[] = $typeFilter;
}
$sql .= ' ORDER BY created_at DESC LIMIT 100';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$emails = $stmt->fetchAll();

$pageTitle = 'Email Outbox & Reminders';
$activeNav = 'emails';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <h1>Email Outbox &amp; Reminders</h1>
        <p class="text-muted">
            Inspect login credentials, OTPs, confirmations, reminders, and approvals.
            Sender: <strong><?= e(MAIL_FROM_ADDRESS) ?></strong> &middot;
            <?php if (MAIL_SEND_ENABLED && MAIL_DRIVER === 'smtp' && trim(SMTP_PASS) !== ''): ?>
                Gmail SMTP: <strong style="color:var(--success-text);">Connected</strong>
            <?php elseif (MAIL_SEND_ENABLED && MAIL_DRIVER === 'smtp'): ?>
                Gmail SMTP: <strong style="color:var(--warn-text);">Waiting for App Password (<code>SMTP_PASS</code> in <code>config/app.php</code>)</strong>
            <?php else: ?>
                Mode: <strong>Local outbox log</strong>
            <?php endif; ?>
        </p>
    </div>
    <form class="hero-actions" method="post" action="<?= e(app_url('admin/emails.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="run_reminders">
        <input type="hidden" name="hours" value="24">
        <button type="submit" class="btn btn-accent btn-inline">Send 24h Event Reminders</button>
    </form>
</div>

<?php if ($previewEmail): ?>
    <section class="card">
        <div class="card-head">
            <div>
                <h2 style="margin-bottom:4px;"><?= e($previewEmail['subject']) ?></h2>
                <div class="text-sm text-muted">
                    To: <strong><?= e($previewEmail['recipient_email']) ?></strong> &middot;
                    <?= e(format_datetime($previewEmail['created_at'])) ?> &middot;
                    <?= status_badge((string) $previewEmail['status']) ?>
                </div>
            </div>
            <a class="btn btn-secondary btn-sm btn-inline" href="<?= e(app_url('admin/emails.php?type=' . urlencode($typeFilter))) ?>">Close preview</a>
        </div>
        <iframe class="email-preview-frame" sandbox="" srcdoc="<?= e($previewEmail['body_html']) ?>" title="Email preview"></iframe>
        <?php if (!empty($previewEmail['error_message'])): ?>
            <div class="alert" style="margin-top:12px;margin-bottom:0;"><?= e($previewEmail['error_message']) ?></div>
        <?php endif; ?>
    </section>
<?php endif; ?>

<div class="tabs">
    <?php foreach ($validTypes as $t): ?>
        <a class="tab<?= $typeFilter === $t ? ' is-active' : '' ?>"
           href="<?= e(app_url('admin/emails.php?type=' . $t)) ?>">
            <?= e($t === 'all' ? 'All' : ucwords(str_replace('_', ' ', $t))) ?>
        </a>
    <?php endforeach; ?>
</div>

<section class="card">
    <?php if (empty($emails)): ?>
        <div class="empty-state"><p>No emails recorded yet. Register for an event, approve a submission, or request a password reset to see emails here.</p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Recipient</th>
                        <th>Type</th>
                        <th>Subject</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($emails as $em): ?>
                    <tr>
                        <td class="nowrap"><?= e(format_datetime($em['created_at'])) ?></td>
                        <td><?= e($em['recipient_email']) ?></td>
                        <td><span class="badge badge-draft"><?= e(ucwords(str_replace('_', ' ', (string) $em['email_type']))) ?></span></td>
                        <td><strong><?= e($em['subject']) ?></strong></td>
                        <td><?= status_badge((string) $em['status']) ?></td>
                        <td>
                            <a class="btn btn-secondary btn-sm btn-inline" href="<?= e(app_url('admin/emails.php?type=' . urlencode($typeFilter) . '&preview=' . (int) $em['email_id'])) ?>">Preview</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
