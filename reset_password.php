<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';

$token = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$step  = (string) ($_GET['step'] ?? $_POST['step'] ?? 'request');
if ($token !== '') {
    $step = 'token_reset';
} elseif (!in_array($step, ['request', 'verify'], true)) {
    $step = 'request';
}

$error = '';
$info  = '';
$identifier = trim((string) ($_POST['identifier'] ?? $_SESSION['otp_reset_identifier'] ?? ''));
$validResetRow = null;

if ($step === 'token_reset') {
    $tokenHash = hash('sha256', $token);
    $stmt = $pdo->prepare(
        'SELECT pr.reset_id, pr.user_id, pr.expires_at, pr.used_at, u.full_name, u.email
         FROM password_resets pr
         JOIN users u ON u.user_id = pr.user_id
         WHERE pr.token_hash = ?
         LIMIT 1'
    );
    $stmt->execute([$tokenHash]);
    $row = $stmt->fetch();

    if (!$row) {
        $error = 'This password reset link is invalid.';
    } elseif ($row['used_at']) {
        $error = 'This password reset link has already been used.';
    } elseif (strtotime((string) $row['expires_at']) <= time()) {
        $error = 'This password reset link has expired. Please request a new OTP.';
    } else {
        $validResetRow = $row;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($step === 'request') {
        $identifier = trim((string) ($_POST['identifier'] ?? ''));
        if ($identifier === '') {
            $error = 'Enter your email address or username.';
        } else {
            $stmt = $pdo->prepare(
                'SELECT user_id, full_name, email, is_active FROM users WHERE email = ? OR username = ? LIMIT 1'
            );
            $stmt->execute([strtolower($identifier), strtolower($identifier)]);
            $user = $stmt->fetch();

            if ($user && (int) $user['is_active'] === 1) {
                // Invalidate previous unused password_reset OTPs for this user
                $pdo->prepare("UPDATE otp_codes SET used_at = NOW() WHERE user_id = ? AND purpose = 'password_reset' AND used_at IS NULL")
                    ->execute([(int) $user['user_id']]);

                $otpCode   = generate_otp_code(6);
                $codeHash  = hash('sha256', $otpCode);
                $expiresAt = date('Y-m-d H:i:s', time() + OTP_EXPIRY_MINUTES * 60);

                $pdo->prepare('INSERT INTO otp_codes (user_id, purpose, code_hash, expires_at) VALUES (?, ?, ?, ?)')
                    ->execute([(int) $user['user_id'], 'password_reset', $codeHash, $expiresAt]);

                $mailResult = send_otp_email($pdo, $user, $otpCode, 'password reset');
                log_action($pdo, (int) $user['user_id'], 'otp_requested', 'user', (int) $user['user_id'], "Password reset OTP ({$mailResult['status']})");
            }

            $_SESSION['otp_reset_identifier'] = $identifier;
            $step = 'verify';
            $info = 'If that account exists and is active, a 6-digit OTP has been sent from ' . MAIL_FROM_ADDRESS . ' (valid for ' . OTP_EXPIRY_MINUTES . ' minutes).';
        }
    } elseif ($step === 'verify') {
        $identifier = trim((string) ($_POST['identifier'] ?? $_SESSION['otp_reset_identifier'] ?? ''));
        $otpInput   = preg_replace('/\D+/', '', (string) ($_POST['otp_code'] ?? '')) ?? '';
        $newPass    = (string) ($_POST['password'] ?? '');
        $confirm    = (string) ($_POST['password_confirm'] ?? '');

        if ($identifier === '') {
            $error = 'Enter your email or username.';
        } elseif (strlen($otpInput) !== 6) {
            $error = 'Enter the 6-digit OTP code from your email.';
        } elseif (strlen($newPass) < 8) {
            $error = 'New password must be at least 8 characters long.';
        } elseif ($newPass !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $stmt = $pdo->prepare(
                'SELECT user_id, email, is_active FROM users WHERE email = ? OR username = ? LIMIT 1'
            );
            $stmt->execute([strtolower($identifier), strtolower($identifier)]);
            $user = $stmt->fetch();

            if (!$user || (int) $user['is_active'] !== 1) {
                $error = 'Invalid OTP code or account.';
            } else {
                $codeHash = hash('sha256', $otpInput);
                $oStmt = $pdo->prepare(
                    "SELECT otp_id, expires_at, used_at
                     FROM otp_codes
                     WHERE user_id = ? AND purpose = 'password_reset' AND code_hash = ?
                     ORDER BY created_at DESC
                     LIMIT 1"
                );
                $oStmt->execute([(int) $user['user_id'], $codeHash]);
                $otpRow = $oStmt->fetch();

                if (!$otpRow) {
                    $error = 'Incorrect OTP code. Please check your email and try again.';
                } elseif ($otpRow['used_at']) {
                    $error = 'This OTP code has already been used. Request a new one.';
                } elseif (strtotime((string) $otpRow['expires_at']) <= time()) {
                    $error = 'This OTP code has expired. Please request a new one.';
                } else {
                    $pdo->beginTransaction();
                    try {
                        $pdo->prepare('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE user_id = ?')
                            ->execute([password_hash($newPass, PASSWORD_DEFAULT), (int) $user['user_id']]);
                        $pdo->prepare('UPDATE otp_codes SET used_at = NOW() WHERE otp_id = ?')
                            ->execute([(int) $otpRow['otp_id']]);
                        $pdo->commit();
                    } catch (Throwable $ex) {
                        $pdo->rollBack();
                        throw $ex;
                    }
                    unset($_SESSION['otp_reset_identifier']);
                    log_action($pdo, (int) $user['user_id'], 'password_reset_completed', 'user', (int) $user['user_id'], 'Password updated via 6-digit OTP');
                    flash_set('success', 'Your password has been updated. You can now log in.');
                    redirect_to('login.php');
                }
            }
        }
    } elseif ($step === 'token_reset' && $validResetRow) {
        $newPass = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirm'] ?? '');

        if (strlen($newPass) < 8) {
            $error = 'Password must be at least 8 characters long.';
        } elseif ($newPass !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE user_id = ?')
                    ->execute([password_hash($newPass, PASSWORD_DEFAULT), (int) $validResetRow['user_id']]);
                $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE reset_id = ?')
                    ->execute([(int) $validResetRow['reset_id']]);
                $pdo->commit();
            } catch (Throwable $ex) {
                $pdo->rollBack();
                throw $ex;
            }
            log_action($pdo, (int) $validResetRow['user_id'], 'password_reset_completed', 'user', (int) $validResetRow['user_id'], 'Password updated via reset token');
            flash_set('success', 'Your password has been updated. You can now log in.');
            redirect_to('login.php');
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset Password | <?= e(APP_NAME) ?></title>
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
            <h1>Account recovery.</h1>
            <p>We send a secure 6-digit OTP from <strong><?= e(MAIL_FROM_ADDRESS) ?></strong> valid for <?= OTP_EXPIRY_MINUTES ?> minutes.</p>
        </div>
        <div class="muted-note" style="font-size:0.9rem;color:#3d2f0c;">
            Check your spam folder if the OTP does not appear within a minute.
        </div>
    </section>

    <section class="login-panel">
        <div class="login-form">
            <?php if ($step === 'request'): ?>
                <form method="post" action="<?= e(app_url('reset_password.php')) ?>" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="step" value="request">
                    <h2>Forgot password?</h2>
                    <p class="hint">Enter your EVSU email or username and we will send you a 6-digit OTP.</p>

                    <?php if ($error !== ''): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
                    <?php if ($info !== ''): ?><div class="alert alert-success" role="status"><?= e($info) ?></div><?php endif; ?>

                    <div class="field">
                        <label for="identifier">Email or username</label>
                        <input type="text" id="identifier" name="identifier" value="<?= e($identifier) ?>" placeholder="nino.olorvid@<?= e(ALLOWED_EMAIL_DOMAIN) ?>" required autofocus>
                    </div>
                    <button type="submit" class="btn">Send 6-Digit OTP</button>
                </form>
                <p class="footnote"><a href="<?= e(app_url('reset_password.php?step=verify')) ?>">Already have an OTP? Enter it here</a></p>
            <?php elseif ($step === 'verify'): ?>
                <form method="post" action="<?= e(app_url('reset_password.php')) ?>" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="step" value="verify">
                    <h2>Enter OTP &amp; new password</h2>
                    <p class="hint">Check <strong><?= e($identifier !== '' ? $identifier : 'your email') ?></strong> for your 6-digit code.</p>

                    <?php if ($error !== ''): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
                    <?php if ($info !== ''): ?><div class="alert alert-success" role="status"><?= e($info) ?></div><?php endif; ?>

                    <div class="field">
                        <label for="identifier">Email or username</label>
                        <input type="text" id="identifier" name="identifier" value="<?= e($identifier) ?>" required>
                    </div>
                    <div class="field">
                        <label for="otp_code">6-digit OTP code</label>
                        <input type="text" id="otp_code" name="otp_code" inputmode="numeric" pattern="\d{6}" maxlength="6"
                               placeholder="000000" style="letter-spacing:0.25em;font-weight:700;font-size:1.1rem;" required autofocus>
                    </div>
                    <div class="field">
                        <label for="password">New password (min. 8 characters)</label>
                        <input type="password" id="password" name="password" minlength="8" required>
                    </div>
                    <div class="field">
                        <label for="password_confirm">Confirm new password</label>
                        <input type="password" id="password_confirm" name="password_confirm" minlength="8" required>
                    </div>
                    <button type="submit" class="btn">Verify OTP &amp; Update Password</button>
                </form>
                <form method="post" action="<?= e(app_url('reset_password.php')) ?>" style="margin-top:12px;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="step" value="request">
                    <input type="hidden" name="identifier" value="<?= e($identifier) ?>">
                    <button type="submit" class="btn btn-secondary btn-sm">Resend OTP</button>
                </form>
            <?php else: ?>
                <form method="post" action="<?= e(app_url('reset_password.php')) ?>" novalidate>
                    <?= csrf_field() ?>
                    <h2>Choose a new password</h2>
                    <p class="hint">
                        <?php if ($validResetRow): ?>
                            Resetting password for <strong><?= e($validResetRow['email']) ?></strong>.
                        <?php else: ?>
                            Password reset link status
                        <?php endif; ?>
                    </p>

                    <?php if ($error !== ''): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>

                    <?php if ($validResetRow): ?>
                        <input type="hidden" name="token" value="<?= e($token) ?>">
                        <div class="field">
                            <label for="password">New password</label>
                            <input type="password" id="password" name="password" minlength="8" required autofocus>
                        </div>
                        <div class="field">
                            <label for="password_confirm">Confirm new password</label>
                            <input type="password" id="password_confirm" name="password_confirm" minlength="8" required>
                        </div>
                        <button type="submit" class="btn">Update password</button>
                    <?php endif; ?>
                </form>
            <?php endif; ?>

            <p class="footnote"><a href="<?= e(app_url('login.php')) ?>">&larr; Back to login</a></p>
        </div>
    </section>
</main>
</body>
</html>
