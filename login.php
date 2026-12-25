<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if (is_logged_in()) {
    redirect_to('dashboard.php');
}

$error = '';
$identifier = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim((string) ($_POST['identifier'] ?? $_POST['email'] ?? ''));
    $password   = (string) ($_POST['password'] ?? '');

    if (!verify_csrf()) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($identifier === '' || $password === '') {
        $error = 'Enter your email or username and password.';
    } else {
        $stmt = $pdo->prepare(
            'SELECT user_id, full_name, username, email, password_hash, user_role, is_active, failed_attempts, locked_until
             FROM users
             WHERE email = ? OR username = ?
             LIMIT 1'
        );
        $stmt->execute([$identifier, strtolower($identifier)]);
        $user = $stmt->fetch();

        // Clear an expired lock so the user gets a fresh set of attempts.
        if ($user && $user['locked_until'] && strtotime((string) $user['locked_until']) <= time()) {
            $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE user_id = ?')
                ->execute([$user['user_id']]);
            $user['failed_attempts'] = 0;
            $user['locked_until']    = null;
        }

        if ($user && $user['locked_until']) {
            $remaining = max(1, (int) ceil((strtotime((string) $user['locked_until']) - time()) / 60));
            $error = 'Too many failed attempts. Try again in ' . $remaining . ' minute' . ($remaining === 1 ? '' : 's') . '.';
            log_action($pdo, (int) $user['user_id'], 'login_blocked_locked', 'user', (int) $user['user_id'], 'Account temporarily locked');
        } elseif ($user && password_verify($password, (string) $user['password_hash'])) {
            if ((int) $user['is_active'] === 0) {
                $error = 'This account is deactivated. Contact an administrator.';
                log_action($pdo, (int) $user['user_id'], 'login_blocked_inactive', 'user', (int) $user['user_id'], 'Deactivated account attempted login');
            } else {
                $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE user_id = ?')
                    ->execute([$user['user_id']]);
                session_regenerate_id(true);
                $_SESSION['user_id']   = (int) $user['user_id'];
                $_SESSION['full_name'] = (string) $user['full_name'];
                $_SESSION['user_role'] = (string) $user['user_role'];
                $_SESSION['username']  = (string) ($user['username'] ?? '');
                $_SESSION['csrf']      = bin2hex(random_bytes(32));

                log_action($pdo, (int) $user['user_id'], 'login_success', 'user', (int) $user['user_id'], 'Logged in as ' . $user['user_role']);
                redirect_to('dashboard.php');
            }
        } else {
            if ($user) {
                $pdo->prepare(
                    'UPDATE users
                     SET failed_attempts = failed_attempts + 1,
                         locked_until = IF(failed_attempts >= ?, DATE_ADD(NOW(), INTERVAL ? MINUTE), NULL)
                     WHERE user_id = ?'
                )->execute([MAX_ATTEMPTS, LOCK_MINUTES, $user['user_id']]);

                $newAttempts = (int) $user['failed_attempts'] + 1;
                if ($newAttempts >= MAX_ATTEMPTS) {
                    $error = 'Too many failed attempts. Your account is locked for ' . LOCK_MINUTES . ' minutes.';
                    log_action($pdo, (int) $user['user_id'], 'account_locked', 'user', (int) $user['user_id'], 'Locked after ' . MAX_ATTEMPTS . ' failed attempts');
                } else {
                    $error = 'Incorrect email/username or password.';
                    log_action($pdo, (int) $user['user_id'], 'login_failed', 'user', (int) $user['user_id'], "Failed attempt $newAttempts of " . MAX_ATTEMPTS);
                }
            } else {
                $error = 'Incorrect email/username or password.';
                log_action($pdo, null, 'login_failed', 'user', null, 'Unknown identifier: ' . substr($identifier, 0, 100));
            }
        }
    }
}

$flashes = flash_get_all();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Log in | <?= e(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,800&family=Figtree:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(app_url('assets/css/style.css')) ?>?v=<?= (int) @filemtime(__DIR__ . '/assets/css/style.css') ?>">
</head>
<body class="login-page">

<main class="login">
    <section class="login-brand" aria-label="About EventHub">
        <a class="wordmark" href="<?= e(app_url('index.php')) ?>" aria-label="EventHub home">
            <span class="brand-dot" aria-hidden="true"></span>
            <span>EventHub</span>
        </a>

        <div class="login-copy">
            <h1>Find an event. Register. Scan in.</h1>
            <p>Campus events, approvals and attendance in one place.</p>
        </div>

        <div class="ticket" aria-hidden="true">
            <div class="ticket-main">
                <p class="ticket-label">Sample ticket</p>
                <p class="ticket-title">Intro to IoT Workshop</p>
                <p class="ticket-detail">Friday, 2:00 PM</p>
                <p class="ticket-detail">Main Hall</p>
            </div>
            <div class="ticket-stub">
                <img src="<?= e(app_url('assets/img/qr-sample.svg')) ?>" alt="" width="84" height="84">
                <p>Show this code at the door to check in.</p>
            </div>
        </div>
    </section>

    <section class="login-panel">
        <form class="login-form" method="post" action="<?= e(app_url('login.php')) ?>" novalidate>
            <h2>Log in to EventHub</h2>
            <p class="hint">Use your campus email or username.</p>

            <?php foreach ($flashes as $f): ?>
                <div class="alert alert-<?= e($f['type']) ?>" role="alert"><?= e($f['message']) ?></div>
            <?php endforeach; ?>

            <?php if ($error !== ''): ?>
                <div class="alert" role="alert"><?= e($error) ?></div>
            <?php endif; ?>

            <?= csrf_field() ?>

            <div class="field">
                <label for="identifier">Email or username</label>
                <input type="text" id="identifier" name="identifier" autocomplete="username"
                       value="<?= e($identifier) ?>" placeholder="admin or admin@gmail.com" required autofocus>
            </div>

            <div class="field">
                <label for="password">Password</label>
                <div class="password-wrap">
                    <input type="password" id="password" name="password" autocomplete="current-password" required>
                    <button type="button" class="toggle" id="togglePassword" aria-label="Show password" aria-pressed="false">Show</button>
                </div>
            </div>

            <div class="form-row">
                <a href="<?= e(app_url('reset_password.php')) ?>">Forgot password?</a>
            </div>

            <button type="submit" class="btn">Log in</button>

            <p class="footnote">Need an account? Ask an administrator to create one for you.</p>
        </form>
    </section>
</main>

<script>
    const pw = document.getElementById('password');
    const btn = document.getElementById('togglePassword');
    btn.addEventListener('click', () => {
        const show = pw.type === 'password';
        pw.type = show ? 'text' : 'password';
        btn.textContent = show ? 'Hide' : 'Show';
        btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        btn.setAttribute('aria-pressed', String(show));
    });
</script>
</body>
</html>
