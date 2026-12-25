<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/smtp.php';
require_once __DIR__ . '/qr.php';

/**
 * Saves an email into email_queue and optionally dispatches it via Gmail SMTP or PHP mail().
 * Inline attachments (e.g. ticket QR PNG) are sent via RFC 2387 CID for Gmail/Outlook compatibility,
 * while data-URI equivalents are kept in email_queue.body_html for Admin Outbox previewing.
 *
 * @param array<int, array{cid: string, filename: string, content_type: string, data: string}> $inlineAttachments
 * @return array{email_id: int, status: string, error: ?string}
 */
function dispatch_email(
    PDO $pdo,
    string $recipientEmail,
    string $subject,
    string $bodyHtml,
    string $bodyText,
    string $emailType = 'general',
    ?int $recipientUserId = null,
    ?int $eventId = null,
    array $inlineAttachments = []
): array {
    $status = 'logged';
    $errorMessage = null;
    $sentAt = null;

    if (MAIL_SEND_ENABLED) {
        if (MAIL_DRIVER === 'smtp') {
            $smtpPass = preg_replace('/\s+/', '', SMTP_PASS) ?? '';
            if ($smtpPass === '') {
                $status = 'logged';
                $errorMessage = 'Saved to Email Outbox. Paste the 16-character Gmail App Password for ' . SMTP_USER . ' into SMTP_PASS in config/app.php to send live emails.';
            } else {
                $res = smtp_send_email(
                    $recipientEmail,
                    $subject,
                    $bodyHtml,
                    $bodyText,
                    MAIL_FROM_ADDRESS,
                    MAIL_FROM_NAME,
                    $inlineAttachments
                );
                if ($res['ok']) {
                    $status = 'sent';
                    $sentAt = date('Y-m-d H:i:s');
                } else {
                    $status = 'failed';
                    $errorMessage = $res['error'];
                }
            }
        } else {
            $boundary = 'evh_' . bin2hex(random_bytes(8));
            $headers = [
                'MIME-Version: 1.0',
                'From: ' . MAIL_FROM_NAME . ' <' . MAIL_FROM_ADDRESS . '>',
                'Reply-To: ' . MAIL_FROM_ADDRESS,
                'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            ];
            $payload = "--$boundary\r\n"
                     . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
                     . $bodyText . "\r\n\r\n"
                     . "--$boundary\r\n"
                     . "Content-Type: text/html; charset=UTF-8\r\n\r\n"
                     . $bodyHtml . "\r\n\r\n"
                     . "--$boundary--";
            $ok = @mail($recipientEmail, $subject, $payload, implode("\r\n", $headers));
            if ($ok) {
                $status = 'sent';
                $sentAt = date('Y-m-d H:i:s');
            } else {
                $status = 'failed';
                $errorMessage = 'PHP mail() returned false. Check SMTP/sendmail settings in php.ini.';
            }
        }
    }

    // Replace cid: image sources with base64 data URIs strictly for Admin -> Email Outbox preview iframe
    $previewHtml = $bodyHtml;
    foreach ($inlineAttachments as $att) {
        $cid = trim((string) $att['cid'], '<>');
        $ctype = (string) ($att['content_type'] ?? 'application/octet-stream');
        $dataUri = 'data:' . $ctype . ';base64,' . base64_encode((string) $att['data']);
        $previewHtml = str_replace('cid:' . $cid, $dataUri, $previewHtml);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO email_queue
            (recipient_user_id, recipient_email, email_type, event_id, subject, body_html, body_text, status, error_message, sent_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $recipientUserId,
        $recipientEmail,
        $emailType,
        $eventId,
        $subject,
        $previewHtml,
        $bodyText,
        $status,
        $errorMessage,
        $sentAt,
    ]);

    return [
        'email_id' => (int) $pdo->lastInsertId(),
        'status'   => $status,
        'error'    => $errorMessage,
    ];
}

/**
 * Backward-compatible wrapper returning email_id.
 */
function queue_and_send_email(
    PDO $pdo,
    string $recipientEmail,
    string $subject,
    string $bodyHtml,
    string $bodyText,
    string $emailType = 'general',
    ?int $recipientUserId = null,
    ?int $eventId = null
): int {
    return dispatch_email(
        $pdo,
        $recipientEmail,
        $subject,
        $bodyHtml,
        $bodyText,
        $emailType,
        $recipientUserId,
        $eventId
    )['email_id'];
}

function wrap_email_html(string $title, string $innerHtml): string
{
    $safeTitle = e($title);
    return '<!DOCTYPE html><html><body style="margin:0;padding:24px;background:#F6F8FB;font-family:Segoe UI,Arial,sans-serif;color:#1B2A4A;">'
         . '<div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #CBD3E0;border-radius:12px;overflow:hidden;">'
         . '<div style="background:#1B2A4A;color:#F2B632;padding:18px 24px;font-weight:700;font-size:18px;">EventHub</div>'
         . '<div style="padding:24px;">'
         . '<h2 style="margin:0 0 12px;font-size:20px;color:#1B2A4A;">' . $safeTitle . '</h2>'
         . $innerHtml
         . '<p style="margin:24px 0 0;font-size:12px;color:#5B6679;">Sent by EventHub (' . e(MAIL_FROM_ADDRESS) . ').</p>'
         . '</div></div></body></html>';
}

/**
 * Sends a newly registered user their username and generated 8-character password.
 *
 * @return array{email_id: int, status: string, error: ?string}
 */
function send_account_credentials_email(PDO $pdo, array $user, string $plainPassword): array
{
    $loginUrl = app_full_url('login.php');
    $subject  = 'Your EventHub Account Credentials';

    $courseSection = trim(implode(' — ', array_filter([
        trim((string) ($user['course'] ?? '')),
        trim((string) ($user['section'] ?? '')),
    ])));

    $rows = '<tr><td style="padding:6px 0;color:#5B6679;width:130px;">Full Name</td><td style="padding:6px 0;"><strong>' . e($user['full_name']) . '</strong></td></tr>'
          . '<tr><td style="padding:6px 0;color:#5B6679;">Role</td><td style="padding:6px 0;">' . e(ucfirst((string) $user['user_role'])) . '</td></tr>';
    if ($courseSection !== '') {
        $rows .= '<tr><td style="padding:6px 0;color:#5B6679;">Course &amp; Section</td><td style="padding:6px 0;">' . e($courseSection) . '</td></tr>';
    }
    $rows .= '<tr><td style="padding:6px 0;color:#5B6679;">Email</td><td style="padding:6px 0;">' . e($user['email']) . '</td></tr>'
           . '<tr><td style="padding:6px 0;color:#5B6679;">Username</td><td style="padding:6px 0;"><code style="background:#F6F8FB;padding:3px 8px;border-radius:4px;font-weight:700;font-size:15px;">' . e($user['username']) . '</code></td></tr>'
           . '<tr><td style="padding:6px 0;color:#5B6679;">Password</td><td style="padding:6px 0;"><code style="background:#FDF3DC;color:#1B2A4A;padding:3px 8px;border-radius:4px;font-weight:700;font-size:15px;letter-spacing:0.06em;">' . e($plainPassword) . '</code></td></tr>';

    $inner = '<p>Hi ' . e($user['full_name']) . ',</p>'
           . '<p>Your <strong>EventHub</strong> account has been created by an administrator. Here are your login credentials:</p>'
           . '<table style="width:100%;border-collapse:collapse;margin:16px 0;font-size:14px;">' . $rows . '</table>'
           . '<div style="margin:16px 0;padding:12px 14px;background:#FEF6E0;border-left:4px solid #F2B632;border-radius:6px;font-size:13px;color:#5A3D00;">'
           . '<strong>Security recommendation:</strong> We recommend changing your password after logging in via <em>My Profile &rarr; Change Password</em>. '
           . 'However, this generated password will <strong>never expire until you change it</strong>.'
           . '</div>'
           . '<p><a href="' . e($loginUrl) . '" style="display:inline-block;background:#1B2A4A;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:600;">Log in to EventHub</a></p>';

    $text = "Hi {$user['full_name']},\n\n"
          . "Your EventHub account has been created. Here are your login credentials:\n"
          . "Role: " . ucfirst((string) $user['user_role']) . "\n"
          . ($courseSection !== '' ? "Course & Section: $courseSection\n" : '')
          . "Email: {$user['email']}\n"
          . "Username: {$user['username']}\n"
          . "Password: $plainPassword\n\n"
          . "Note: We recommend changing your password after logging in (My Profile -> Change Password).\n"
          . "Your generated password will never expire until you change it.\n\n"
          . "Log in here: $loginUrl\n";

    return dispatch_email(
        $pdo,
        (string) $user['email'],
        $subject,
        wrap_email_html('Welcome to EventHub!', $inner),
        $text,
        'account_credentials',
        (int) $user['user_id'],
        null
    );
}

/**
 * Sends a 6-digit OTP email for password reset or verification.
 *
 * @return array{email_id: int, status: string, error: ?string}
 */
function send_otp_email(PDO $pdo, array $user, string $otpCode, string $purposeLabel = 'password reset'): array
{
    $subject = 'Your EventHub OTP Code: ' . $otpCode;

    $inner = '<p>Hi ' . e($user['full_name']) . ',</p>'
           . '<p>Use the one-time password (OTP) below to complete your ' . e($purposeLabel) . ':</p>'
           . '<div style="margin:18px 0;padding:18px;text-align:center;background:#F6F8FB;border:2px dashed #CBD3E0;border-radius:10px;">'
           . '<span style="font-family:Consolas,Menlo,monospace;font-size:32px;font-weight:800;letter-spacing:0.25em;color:#1B2A4A;">' . e($otpCode) . '</span>'
           . '</div>'
           . '<p style="font-size:13px;color:#5B6679;">This code expires in <strong>' . OTP_EXPIRY_MINUTES . ' minutes</strong>. Do not share it with anyone.</p>'
           . '<p style="font-size:13px;color:#5B6679;">If you did not request this code, you can safely ignore this email.</p>';

    $text = "Hi {$user['full_name']},\n\n"
          . "Your EventHub OTP code for $purposeLabel is: $otpCode\n\n"
          . "This code expires in " . OTP_EXPIRY_MINUTES . " minutes. Do not share it with anyone.\n";

    return dispatch_email(
        $pdo,
        (string) $user['email'],
        $subject,
        wrap_email_html('Your One-Time Password (OTP)', $inner),
        $text,
        'otp',
        (int) $user['user_id'],
        null
    );
}

function send_registration_confirmation(PDO $pdo, array $student, array $event, string $ticketCode): int
{
    $ticketUrl = app_full_url('student/ticket.php?code=' . urlencode($ticketCode));
    $subject = 'Your QR Ticket & Registration Confirmed: ' . $event['title'];

    $qrPng = QrSvg::renderPng($ticketCode, 8, 4);
    $inlineAttachments = [[
        'cid'          => 'eventhub_qr',
        'filename'     => 'ticket-' . $ticketCode . '.png',
        'content_type' => 'image/png',
        'data'         => $qrPng,
    ]];

    $inner = '<p>Hi ' . e($student['full_name']) . ',</p>'
           . '<p>Your spot is confirmed for <strong>' . e($event['title']) . '</strong>. Keep this email ready — your QR ticket is right below!</p>'
           . '<table style="width:100%;border-collapse:collapse;margin:16px 0;font-size:14px;">'
           . '<tr><td style="padding:6px 0;color:#5B6679;width:110px;">When</td><td style="padding:6px 0;"><strong>' . e(format_datetime($event['start_datetime'])) . '</strong> to ' . e(format_time($event['end_datetime'])) . '</td></tr>'
           . '<tr><td style="padding:6px 0;color:#5B6679;">Venue</td><td style="padding:6px 0;">' . e($event['venue_name'] ?? 'TBA') . (!empty($event['location']) ? ' (' . e($event['location']) . ')' : '') . '</td></tr>'
           . '<tr><td style="padding:6px 0;color:#5B6679;">Attendee</td><td style="padding:6px 0;">' . e($student['full_name']) . '</td></tr>'
           . '</table>'
           . '<div style="margin:18px 0;padding:22px;text-align:center;background:#1B2A4A;border-radius:12px;color:#FFFFFF;">'
           . '<div style="font-size:11px;font-weight:700;letter-spacing:0.1em;text-transform:uppercase;color:#F2B632;margin-bottom:10px;">Your Event QR Ticket</div>'
           . '<div style="display:inline-block;background:#FFFFFF;padding:12px;border-radius:10px;">'
           . '<img src="cid:eventhub_qr" alt="QR Code for ' . e($ticketCode) . '" width="200" height="200" style="display:block;border:0;width:200px;height:200px;">'
           . '</div>'
           . '<div style="margin-top:12px;font-size:12px;color:#D5DCEA;">Ticket Code</div>'
           . '<div style="display:inline-block;margin-top:4px;padding:6px 14px;border-radius:6px;background:rgba(255,255,255,0.14);color:#F2B632;font-family:Consolas,Menlo,monospace;font-size:18px;font-weight:800;letter-spacing:0.08em;">' . e($ticketCode) . '</div>'
           . '</div>'
           . '<p style="text-align:center;"><a href="' . e($ticketUrl) . '" style="display:inline-block;background:#F2B632;color:#1B2A4A;text-decoration:none;padding:11px 20px;border-radius:8px;font-weight:700;">Open Printable Ticket</a></p>'
           . '<p style="font-size:13px;color:#5B6679;">Show the QR code above (or give your ticket code) at the entrance to check in. This ticket is linked strictly to your student account and cannot be reused.</p>';

    $text = "Hi {$student['full_name']},\n\n"
          . "Your registration is confirmed for {$event['title']}.\n"
          . "When: " . format_datetime($event['start_datetime']) . " - " . format_time($event['end_datetime']) . "\n"
          . "Venue: " . ($event['venue_name'] ?? 'TBA') . "\n"
          . "Ticket Code: $ticketCode\n"
          . "Your QR ticket PNG is attached to this email.\n"
          . "Open Printable Ticket: $ticketUrl\n";

    return dispatch_email(
        $pdo,
        (string) $student['email'],
        $subject,
        wrap_email_html('Registration Confirmed', $inner),
        $text,
        'registration_confirmation',
        (int) $student['user_id'],
        (int) $event['event_id'],
        $inlineAttachments
    )['email_id'];
}

function send_event_status_notification(PDO $pdo, array $event, array $organizer, string $decision, ?string $reason = null): int
{
    $label = $decision === 'approved' ? 'Approved' : 'Rejected';
    $subject = "Event {$label}: {$event['title']}";
    $eventUrl = app_full_url('organizer/event_view.php?id=' . (int) $event['event_id']);

    $inner = '<p>Hi ' . e($organizer['full_name']) . ',</p>'
           . '<p>Your event <strong>' . e($event['title']) . '</strong> has been <strong>' . e(strtolower($label)) . '</strong>.</p>';
    if ($reason !== null && $reason !== '') {
        $inner .= '<div style="margin:14px 0;padding:12px;background:#FDECEA;border-left:4px solid #A3231B;border-radius:6px;">'
                . '<strong>Reviewer feedback:</strong><br>' . nl2br(e($reason)) . '</div>';
    }
    $inner .= '<p><a href="' . e($eventUrl) . '" style="display:inline-block;background:#1B2A4A;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:600;">View Event</a></p>';

    $text = "Hi {$organizer['full_name']},\n\n"
          . "Your event '{$event['title']}' has been $decision.\n"
          . ($reason ? "Reason: $reason\n" : '')
          . "Link: $eventUrl\n";

    return queue_and_send_email(
        $pdo,
        (string) $organizer['email'],
        $subject,
        wrap_email_html("Event {$label}", $inner),
        $text,
        'event_status',
        (int) $organizer['user_id'],
        (int) $event['event_id']
    );
}

function send_event_reminder(PDO $pdo, array $student, array $event, string $ticketCode): int
{
    $ticketUrl = app_full_url('student/ticket.php?code=' . urlencode($ticketCode));
    $subject = 'Reminder & QR Ticket: ' . $event['title'] . ' starts ' . format_date($event['start_datetime']);

    $qrPng = QrSvg::renderPng($ticketCode, 8, 4);
    $inlineAttachments = [[
        'cid'          => 'eventhub_qr',
        'filename'     => 'ticket-' . $ticketCode . '.png',
        'content_type' => 'image/png',
        'data'         => $qrPng,
    ]];

    $inner = '<p>Hi ' . e($student['full_name']) . ',</p>'
           . '<p>This is a friendly reminder that <strong>' . e($event['title']) . '</strong> is coming up soon!</p>'
           . '<p><strong>When:</strong> ' . e(format_datetime($event['start_datetime'])) . ' – ' . e(format_time($event['end_datetime'])) . '<br>'
           . '<strong>Venue:</strong> ' . e($event['venue_name'] ?? 'TBA') . '</p>'
           . '<div style="margin:18px 0;padding:20px;text-align:center;background:#1B2A4A;border-radius:12px;color:#FFFFFF;">'
           . '<div style="font-size:11px;font-weight:700;letter-spacing:0.1em;text-transform:uppercase;color:#F2B632;margin-bottom:10px;">Your Event QR Ticket</div>'
           . '<div style="display:inline-block;background:#FFFFFF;padding:12px;border-radius:10px;">'
           . '<img src="cid:eventhub_qr" alt="QR Code for ' . e($ticketCode) . '" width="180" height="180" style="display:block;border:0;width:180px;height:180px;">'
           . '</div>'
           . '<div style="margin-top:10px;color:#F2B632;font-family:Consolas,Menlo,monospace;font-size:16px;font-weight:800;letter-spacing:0.08em;">' . e($ticketCode) . '</div>'
           . '</div>'
           . '<p style="text-align:center;"><a href="' . e($ticketUrl) . '" style="display:inline-block;background:#F2B632;color:#1B2A4A;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:700;">View My QR Ticket</a></p>';

    $text = "Reminder: {$event['title']}\n"
          . "When: " . format_datetime($event['start_datetime']) . "\n"
          . "Venue: " . ($event['venue_name'] ?? 'TBA') . "\n"
          . "Ticket Code: $ticketCode\n"
          . "Your QR ticket PNG is attached to this email.\n"
          . "Ticket Link: $ticketUrl\n";

    return dispatch_email(
        $pdo,
        (string) $student['email'],
        $subject,
        wrap_email_html('Event Reminder', $inner),
        $text,
        'event_reminder',
        (int) $student['user_id'],
        (int) $event['event_id'],
        $inlineAttachments
    )['email_id'];
}

/**
 * Send reminder emails to registered students for approved events starting within $hoursAhead hours.
 * Skips students who already received a reminder for that event (unless $specificEventId is passed with $force = true).
 */
function send_upcoming_reminders(PDO $pdo, int $hoursAhead = 24, ?int $specificEventId = null, bool $force = false): int
{
    $sql = "SELECT r.registration_id, r.ticket_code, r.event_id,
                   u.user_id, u.full_name, u.email,
                   e.title, e.start_datetime, e.end_datetime,
                   v.venue_name, v.location
            FROM registrations r
            JOIN users u ON u.user_id = r.student_id
            JOIN events e ON e.event_id = r.event_id
            LEFT JOIN venues v ON v.venue_id = e.venue_id
            WHERE r.status = 'registered'
              AND e.status = 'approved'
              AND u.is_active = 1
              AND e.start_datetime > NOW()";
    $params = [];

    if ($specificEventId !== null) {
        $sql .= ' AND e.event_id = ?';
        $params[] = $specificEventId;
    } else {
        $sql .= ' AND e.start_datetime <= DATE_ADD(NOW(), INTERVAL ? HOUR)';
        $params[] = $hoursAhead;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $checkStmt = $pdo->prepare(
        "SELECT email_id FROM email_queue
         WHERE email_type = 'event_reminder' AND event_id = ? AND recipient_user_id = ?
         LIMIT 1"
    );

    $sent = 0;
    foreach ($rows as $row) {
        if (!$force) {
            $checkStmt->execute([(int) $row['event_id'], (int) $row['user_id']]);
            if ($checkStmt->fetch()) {
                continue;
            }
        }
        send_event_reminder($pdo, $row, $row, (string) $row['ticket_code']);
        $sent++;
    }

    return $sent;
}

function send_password_reset_email(PDO $pdo, array $user, string $rawToken): int
{
    $resetUrl = app_full_url('reset_password.php?token=' . urlencode($rawToken));
    $subject = 'Reset your EventHub password';

    $inner = '<p>Hi ' . e($user['full_name']) . ',</p>'
           . '<p>We received a request to reset your password. This link expires in ' . RESET_TOKEN_MINUTES . ' minutes.</p>'
           . '<p><a href="' . e($resetUrl) . '" style="display:inline-block;background:#1B2A4A;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:600;">Reset Password</a></p>'
           . '<p style="font-size:13px;color:#5B6679;">If you did not request this, you can safely ignore this message.</p>';

    $text = "Hi {$user['full_name']},\n\n"
          . "Reset your password here (expires in " . RESET_TOKEN_MINUTES . " minutes):\n$resetUrl\n";

    return queue_and_send_email(
        $pdo,
        (string) $user['email'],
        $subject,
        wrap_email_html('Password Reset Request', $inner),
        $text,
        'password_reset',
        (int) $user['user_id'],
        null
    );
}
