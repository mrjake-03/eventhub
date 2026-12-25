<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_login();

$userId = current_user_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'update_profile') {
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $contact  = trim((string) ($_POST['contact_number'] ?? ''));

        if ($fullName === '') {
            flash_set('error', 'Full name cannot be empty.');
        } else {
            $pdo->prepare('UPDATE users SET full_name = ?, contact_number = ? WHERE user_id = ?')
                ->execute([$fullName, $contact !== '' ? $contact : null, $userId]);
            $_SESSION['full_name'] = $fullName;
            log_action($pdo, $userId, 'profile_updated', 'user', $userId, 'Updated profile details');
            flash_set('success', 'Profile updated.');
        }
        redirect_to('profile.php');
    }

    if ($action === 'change_password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $new     = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');

        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE user_id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($current, (string) $row['password_hash'])) {
            flash_set('error', 'Current password is incorrect.');
        } elseif (strlen($new) < 8) {
            flash_set('error', 'New password must be at least 8 characters.');
        } elseif ($new !== $confirm) {
            flash_set('error', 'New passwords do not match.');
        } else {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), $userId]);
            log_action($pdo, $userId, 'password_changed', 'user', $userId, 'User changed own password');
            flash_set('success', 'Password changed successfully.');
        }
        redirect_to('profile.php');
    }
}

$stmt = $pdo->prepare('SELECT user_id, full_name, username, email, contact_number, course, section, user_role, created_at FROM users WHERE user_id = ?');
$stmt->execute([$userId]);
$me = $stmt->fetch();

$pageTitle = 'My Profile';
$activeNav = 'profile';
require __DIR__ . '/includes/header.php';
?>
<div class="grid-2">
    <section class="card">
        <div class="card-head">
            <h2>Account Details</h2>
            <span class="role-pill role-<?= e($me['user_role']) ?>"><?= e(ucfirst($me['user_role'])) ?></span>
        </div>
        <form method="post" action="<?= e(app_url('profile.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update_profile">
            <div class="field">
                <label for="full_name">Full name</label>
                <input type="text" id="full_name" name="full_name" value="<?= e($me['full_name']) ?>" required>
            </div>
            <div class="field">
                <label>Username</label>
                <input type="text" value="<?= e($me['username'] ?? '') ?>" disabled>
            </div>
            <div class="field">
                <label>Email</label>
                <input type="email" value="<?= e($me['email']) ?>" disabled>
            </div>
            <?php if (!empty($me['course']) || !empty($me['section'])): ?>
                <div class="form-grid">
                    <div class="field">
                        <label>Course</label>
                        <input type="text" value="<?= e($me['course'] ?? '—') ?>" disabled>
                    </div>
                    <div class="field">
                        <label>Section</label>
                        <input type="text" value="<?= e($me['section'] ?? '—') ?>" disabled>
                    </div>
                </div>
            <?php endif; ?>
            <div class="field">
                <label for="contact_number">Contact number</label>
                <input type="text" id="contact_number" name="contact_number" value="<?= e($me['contact_number'] ?? '') ?>" placeholder="Optional">
            </div>
            <p class="text-muted text-sm">Member since <?= e(format_date($me['created_at'])) ?></p>
            <button type="submit" class="btn btn-inline">Save changes</button>
        </form>
    </section>

    <section class="card">
        <div class="card-head">
            <h2>Change Password</h2>
        </div>
        <form method="post" action="<?= e(app_url('profile.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="change_password">
            <div class="field">
                <label for="current_password">Current password</label>
                <input type="password" id="current_password" name="current_password" required>
            </div>
            <div class="field">
                <label for="new_password">New password (min. 8 characters)</label>
                <input type="password" id="new_password" name="new_password" minlength="8" required>
            </div>
            <div class="field">
                <label for="confirm_password">Confirm new password</label>
                <input type="password" id="confirm_password" name="confirm_password" minlength="8" required>
            </div>
            <button type="submit" class="btn btn-inline">Update password</button>
        </form>
    </section>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
