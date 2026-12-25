<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mailer.php';
require_role('admin');

$roles = ['student', 'organizer', 'approver', 'admin'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_user') {
        $editId   = (int) ($_POST['user_id'] ?? 0);
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $email    = strtolower(trim((string) ($_POST['email'] ?? '')));
        $username = strtolower(trim((string) ($_POST['username'] ?? '')));
        $contact  = trim((string) ($_POST['contact_number'] ?? ''));
        $course   = trim((string) ($_POST['course'] ?? ''));
        $section  = trim((string) ($_POST['section'] ?? ''));
        $role     = (string) ($_POST['user_role'] ?? 'student');

        $existingRow = null;
        if ($editId > 0) {
            $exStmt = $pdo->prepare('SELECT user_id, email FROM users WHERE user_id = ? LIMIT 1');
            $exStmt->execute([$editId]);
            $existingRow = $exStmt->fetch() ?: null;
            if (!$existingRow) {
                flash_set('error', 'User account not found.');
                redirect_to('admin/users.php');
            }
        }

        $emailChanged = ($editId === 0) || (strtolower((string) $existingRow['email']) !== $email);

        if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash_set('error', 'Enter a valid full name and email address.');
        } elseif ($emailChanged && !is_valid_evsu_email($email)) {
            flash_set('error', 'Only EVSU email addresses (@' . ALLOWED_EMAIL_DOMAIN . ') are allowed. Example: nino.olorvid@' . ALLOWED_EMAIL_DOMAIN);
        } elseif (!in_array($role, $roles, true)) {
            flash_set('error', 'Invalid role selected.');
        } else {
            // Check duplicate email
            $dup = $pdo->prepare('SELECT user_id FROM users WHERE email = ? AND user_id <> ? LIMIT 1');
            $dup->execute([$email, $editId]);
            if ($dup->fetch()) {
                flash_set('error', 'Another account is already using that email address.');
            } else {
                if ($username === '') {
                    $username = make_unique_username($pdo, generate_username_from_email($email), $editId > 0 ? $editId : null);
                } else {
                    $username = make_unique_username($pdo, $username, $editId > 0 ? $editId : null);
                }

                $contactVal = $contact !== '' ? $contact : null;
                $courseVal  = $course !== '' ? $course : null;
                $sectionVal = $section !== '' ? $section : null;

                if ($editId > 0) {
                    $pdo->prepare(
                        'UPDATE users
                         SET full_name = ?, username = ?, email = ?, contact_number = ?, course = ?, section = ?, user_role = ?
                         WHERE user_id = ?'
                    )->execute([$fullName, $username, $email, $contactVal, $courseVal, $sectionVal, $role, $editId]);

                    if ($editId === current_user_id()) {
                        $_SESSION['full_name'] = $fullName;
                        $_SESSION['user_role'] = $role;
                        $_SESSION['username']  = $username;
                    }
                    log_action($pdo, current_user_id(), 'user_updated', 'user', $editId, "Updated $email ($role)");
                    flash_set('success', 'User account updated.');
                } else {
                    // Auto-generate secure 8-character password and email login credentials
                    $plainPassword = generate_temp_password(8);
                    $stmt = $pdo->prepare(
                        'INSERT INTO users (full_name, username, email, contact_number, course, section, password_hash, user_role, is_active)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)'
                    );
                    $stmt->execute([
                        $fullName,
                        $username,
                        $email,
                        $contactVal,
                        $courseVal,
                        $sectionVal,
                        password_hash($plainPassword, PASSWORD_DEFAULT),
                        $role,
                    ]);
                    $newId = (int) $pdo->lastInsertId();

                    $mailResult = send_account_credentials_email($pdo, [
                        'user_id'   => $newId,
                        'full_name' => $fullName,
                        'username'  => $username,
                        'email'     => $email,
                        'course'    => $courseVal,
                        'section'   => $sectionVal,
                        'user_role' => $role,
                    ], $plainPassword);

                    log_action($pdo, current_user_id(), 'user_created', 'user', $newId, "Created $email ($role, credentials {$mailResult['status']})");

                    if ($mailResult['status'] === 'sent') {
                        flash_set('success', "Created account for $fullName (username: $username). Login credentials were emailed to $email from " . MAIL_FROM_ADDRESS . '.');
                    } elseif ($mailResult['status'] === 'logged') {
                        flash_set('warning', "Created account for $fullName (username: $username). Credentials were saved in Admin → Email Outbox. Add the Gmail App Password for " . MAIL_FROM_ADDRESS . ' in config/app.php to send live emails.');
                    } else {
                        flash_set('warning', "Created account for $fullName (username: $username), but sending email failed: {$mailResult['error']}. Preview the credentials in Admin → Email Outbox.");
                    }
                }
            }
        }
        redirect_to('admin/users.php');
    }

    if ($action === 'resend_credentials') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $stmt = $pdo->prepare('SELECT user_id, full_name, username, email, course, section, user_role FROM users WHERE user_id = ? LIMIT 1');
        $stmt->execute([$targetId]);
        $u = $stmt->fetch();

        if (!$u) {
            flash_set('error', 'User account not found.');
        } else {
            $newPassword = generate_temp_password(8);
            $pdo->prepare('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE user_id = ?')
                ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $targetId]);

            $mailResult = send_account_credentials_email($pdo, $u, $newPassword);
            log_action($pdo, current_user_id(), 'credentials_resent', 'user', $targetId, "Generated new 8-char password for {$u['email']} ({$mailResult['status']})");

            if ($mailResult['status'] === 'sent') {
                flash_set('success', "New login credentials emailed to {$u['email']} from " . MAIL_FROM_ADDRESS . '.');
            } elseif ($mailResult['status'] === 'logged') {
                flash_set('warning', "New 8-character password generated for {$u['email']} and saved in Admin → Email Outbox. Set SMTP_PASS in config/app.php to send live via Gmail.");
            } else {
                flash_set('warning', "New password saved for {$u['email']}, but email dispatch failed: {$mailResult['error']}. Check Admin → Email Outbox.");
            }
        }
        redirect_to('admin/users.php');
    }

    if ($action === 'toggle_active') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        if ($targetId === current_user_id()) {
            flash_set('error', 'You cannot deactivate your own account.');
        } else {
            $stmt = $pdo->prepare('SELECT email, is_active FROM users WHERE user_id = ?');
            $stmt->execute([$targetId]);
            $u = $stmt->fetch();
            if ($u) {
                $newState = ((int) $u['is_active'] === 1) ? 0 : 1;
                $pdo->prepare('UPDATE users SET is_active = ? WHERE user_id = ?')->execute([$newState, $targetId]);
                log_action($pdo, current_user_id(), $newState ? 'user_activated' : 'user_deactivated', 'user', $targetId, $u['email']);
                flash_set('success', $newState ? 'Account activated.' : 'Account deactivated.');
            }
        }
        redirect_to('admin/users.php');
    }

    if ($action === 'delete_user') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        if ($targetId === current_user_id()) {
            flash_set('error', 'You cannot delete your own currently logged-in account.');
        } else {
            $stmt = $pdo->prepare('SELECT full_name, email FROM users WHERE user_id = ? LIMIT 1');
            $stmt->execute([$targetId]);
            $u = $stmt->fetch();
            if (!$u) {
                flash_set('error', 'User account not found.');
            } else {
                $orgCnt = (int) $pdo->query("SELECT COUNT(*) FROM events WHERE organizer_id = {$targetId}")->fetchColumn();
                $scanCnt = (int) $pdo->query("SELECT COUNT(*) FROM attendance WHERE scanned_by = {$targetId}")->fetchColumn();
                if ($orgCnt > 0 || $scanCnt > 0) {
                    flash_set('error', "Cannot permanently delete {$u['full_name']} because they own {$orgCnt} event(s) and/or {$scanCnt} attendance scan record(s). Deactivate them instead.");
                } else {
                    $pdo->beginTransaction();
                    try {
                        $pdo->prepare('UPDATE events SET approved_by = NULL WHERE approved_by = ?')->execute([$targetId]);
                        $pdo->prepare('DELETE FROM users WHERE user_id = ?')->execute([$targetId]);
                        $pdo->commit();
                        log_action($pdo, current_user_id(), 'user_deleted', 'user', $targetId, "Deleted {$u['full_name']} ({$u['email']})");
                        flash_set('success', "Deleted account for {$u['full_name']} ({$u['email']}).");
                    } catch (Throwable $ex) {
                        $pdo->rollBack();
                        flash_set('error', 'Could not delete this account: ' . $ex->getMessage());
                    }
                }
            }
        }
        redirect_to('admin/users.php');
    }

    if ($action === 'unlock') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE user_id = ?')->execute([$targetId]);
        log_action($pdo, current_user_id(), 'user_unlocked', 'user', $targetId, 'Cleared login lockout');
        flash_set('success', 'Account unlocked.');
        redirect_to('admin/users.php');
    }
}

$search     = trim((string) ($_GET['q'] ?? ''));
$roleFilter = (string) ($_GET['role'] ?? '');
$editId     = (int) ($_GET['edit'] ?? 0);
$editing    = null;

if ($editId > 0) {
    $stmt = $pdo->prepare('SELECT user_id, full_name, username, email, contact_number, course, section, user_role FROM users WHERE user_id = ?');
    $stmt->execute([$editId]);
    $editing = $stmt->fetch() ?: null;
}

$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(full_name LIKE ? OR email LIKE ? OR username LIKE ? OR course LIKE ? OR section LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
if ($roleFilter !== '' && in_array($roleFilter, $roles, true)) {
    $where[] = 'user_role = ?';
    $params[] = $roleFilter;
}

$sql = 'SELECT user_id, full_name, username, email, contact_number, course, section, user_role, is_active, failed_attempts, locked_until, created_at
        FROM users';
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY created_at DESC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll();

$pageTitle = 'Manage Users';
$activeNav = 'users';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-hero">
    <div>
        <h1>Users</h1>
        <p class="text-muted">Register EVSU accounts (<code>@<?= e(ALLOWED_EMAIL_DOMAIN) ?></code>). An 8-character password is generated automatically and emailed to the user.</p>
    </div>
</div>

<section class="card">
    <div class="card-head">
        <h2><?= $editing ? 'Edit User' : 'Register New User' ?></h2>
        <?php if ($editing): ?>
            <a class="link text-sm" href="<?= e(app_url('admin/users.php')) ?>">Cancel edit</a>
        <?php endif; ?>
    </div>

    <?php if (!$editing): ?>
        <div class="alert alert-info mb-2">
            Only <strong>@<?= e(ALLOWED_EMAIL_DOMAIN) ?></strong> emails are accepted (e.g. <code>nino.olorvid@<?= e(ALLOWED_EMAIL_DOMAIN) ?></code>).
            The system automatically generates an 8-character password and sends the login credentials from <strong><?= e(MAIL_FROM_ADDRESS) ?></strong>.
        </div>
    <?php endif; ?>

    <form method="post" action="<?= e(app_url('admin/users.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_user">
        <input type="hidden" name="user_id" value="<?= (int) ($editing['user_id'] ?? 0) ?>">
        <div class="form-grid">
            <div class="field">
                <label for="full_name">Full name</label>
                <input type="text" id="full_name" name="full_name" value="<?= e($editing['full_name'] ?? '') ?>" placeholder="e.g. Nino Olorvida" required>
            </div>
            <div class="field">
                <label for="email">EVSU Email</label>
                <input type="email" id="email" name="email" value="<?= e($editing['email'] ?? '') ?>"
                       placeholder="nino.olorvid@<?= e(ALLOWED_EMAIL_DOMAIN) ?>" required>
                <span class="field-help">Must end with <code>@<?= e(ALLOWED_EMAIL_DOMAIN) ?></code> (no Gmail or other domains).</span>
            </div>
            <div class="field">
                <label for="username">Username</label>
                <input type="text" id="username" name="username" value="<?= e($editing['username'] ?? '') ?>" placeholder="Auto-generated from email if blank">
            </div>
            <div class="field">
                <label for="contact_number">Contact number</label>
                <input type="text" id="contact_number" name="contact_number" value="<?= e($editing['contact_number'] ?? '') ?>" placeholder="Optional">
            </div>
            <div class="field">
                <label for="course">Course</label>
                <input type="text" id="course" name="course" list="courseSuggestions" value="<?= e($editing['course'] ?? '') ?>" placeholder="e.g. BSIT, BSCS, BSED">
                <datalist id="courseSuggestions">
                    <option value="BSIT">
                    <option value="BSCS">
                    <option value="BSIS">
                    <option value="BSED">
                    <option value="BEED">
                    <option value="BSBA">
                    <option value="BSCE">
                    <option value="BSEE">
                    <option value="BSME">
                    <option value="BSHM">
                    <option value="BSTM">
                    <option value="BSOA">
                </datalist>
            </div>
            <div class="field">
                <label for="section">Section</label>
                <input type="text" id="section" name="section" value="<?= e($editing['section'] ?? '') ?>" placeholder="e.g. 3A, 1B, 2C">
            </div>
            <div class="field">
                <label for="user_role">Role</label>
                <select id="user_role" name="user_role" required>
                    <?php foreach ($roles as $r): ?>
                        <option value="<?= e($r) ?>" <?= ($editing['user_role'] ?? 'student') === $r ? 'selected' : '' ?>>
                            <?= e(ucfirst($r)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-inline"><?= $editing ? 'Save User' : 'Register & Send Credentials' ?></button>
        </div>
    </form>
</section>

<section class="card">
    <div class="card-head">
        <h2>All Accounts (<?= count($users) ?>)</h2>
    </div>
    <form class="filter-bar" method="get" action="<?= e(app_url('admin/users.php')) ?>">
        <div class="field">
            <label for="q">Search</label>
            <input type="text" id="q" name="q" value="<?= e($search) ?>" placeholder="Name, email, username, course, or section">
        </div>
        <div class="field field-sm">
            <label for="role">Role</label>
            <select id="role" name="role">
                <option value="">All roles</option>
                <?php foreach ($roles as $r): ?>
                    <option value="<?= e($r) ?>" <?= $roleFilter === $r ? 'selected' : '' ?>><?= e(ucfirst($r)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-secondary btn-inline">Filter</button>
    </form>

    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Username</th>
                    <th>Email</th>
                    <th>Course &amp; Section</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($users)): ?>
                <tr><td colspan="7" class="text-muted">No users match your filter.</td></tr>
            <?php endif; ?>
            <?php foreach ($users as $u): ?>
                <?php
                $isLocked = $u['locked_until'] && strtotime((string) $u['locked_until']) > time();
                $cs = trim(implode(' ', array_filter([trim((string) ($u['course'] ?? '')), trim((string) ($u['section'] ?? ''))])));
                ?>
                <tr>
                    <td>
                        <strong><?= e($u['full_name']) ?></strong>
                        <?php if (!empty($u['contact_number'])): ?>
                            <div class="text-sm text-muted"><?= e($u['contact_number']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><code><?= e($u['username'] ?? '—') ?></code></td>
                    <td><?= e($u['email']) ?></td>
                    <td><?= $cs !== '' ? e($cs) : '<span class="text-muted">—</span>' ?></td>
                    <td><span class="role-pill role-<?= e($u['user_role']) ?>"><?= e(ucfirst($u['user_role'])) ?></span></td>
                    <td>
                        <?php if ($isLocked): ?>
                            <span class="badge badge-rejected">Locked</span>
                        <?php elseif ((int) $u['is_active'] === 1): ?>
                            <span class="badge badge-approved">Active</span>
                        <?php else: ?>
                            <span class="badge badge-cancelled">Inactive</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="actions-cell">
                            <a class="btn btn-secondary btn-sm btn-inline" href="<?= e(app_url('admin/users.php?edit=' . (int) $u['user_id'])) ?>">Edit</a>
                            <form class="inline-form" method="post" action="<?= e(app_url('admin/users.php')) ?>" onsubmit="return confirm('Generate a new 8-character password and email it to <?= e($u['email']) ?>?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="resend_credentials">
                                <input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
                                <button type="submit" class="btn btn-secondary btn-sm btn-inline">Send New Password</button>
                            </form>
                            <?php if ($isLocked || (int) $u['failed_attempts'] > 0): ?>
                                <form class="inline-form" method="post" action="<?= e(app_url('admin/users.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="unlock">
                                    <input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
                                    <button type="submit" class="btn btn-accent btn-sm btn-inline">Unlock</button>
                                </form>
                            <?php endif; ?>
                            <?php if ((int) $u['user_id'] !== current_user_id()): ?>
                                <form class="inline-form" method="post" action="<?= e(app_url('admin/users.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
                                    <button type="submit" class="btn <?= (int) $u['is_active'] === 1 ? 'btn-danger' : 'btn-success' ?> btn-sm btn-inline">
                                        <?= (int) $u['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>
                                    </button>
                                </form>
                                <form class="inline-form" method="post" action="<?= e(app_url('admin/users.php')) ?>" onsubmit="return confirm('Permanently delete <?= e($u['full_name']) ?> (<?= e($u['email']) ?>)? This cannot be undone.');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_user">
                                    <input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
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
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
