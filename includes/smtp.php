<?php
declare(strict_types=1);

/**
 * Pure-PHP SMTP client (zero external dependencies) supporting Gmail STARTTLS (587) and SSL (465).
 *
 * @param array<int, array{cid: string, filename: string, content_type: string, data: string}> $inlineAttachments
 * @return array{ok: bool, error: ?string}
 */
function smtp_send_email(
    string $toEmail,
    string $subject,
    string $bodyHtml,
    string $bodyText,
    string $fromEmail,
    string $fromName = 'EventHub',
    array $inlineAttachments = []
): array {
    $host = SMTP_HOST;
    $port = SMTP_PORT;
    $enc  = strtolower(SMTP_ENCRYPTION);
    $user = SMTP_USER;
    $pass = preg_replace('/\s+/', '', SMTP_PASS) ?? '';

    if ($pass === '') {
        return [
            'ok'    => false,
            'error' => 'Gmail App Password (SMTP_PASS) is not configured in config/app.php yet.',
        ];
    }

    if (!extension_loaded('openssl')) {
        return [
            'ok'    => false,
            'error' => 'PHP OpenSSL extension is required for Gmail SMTP TLS/SSL.',
        ];
    }

    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $errno = 0;
    $errstr = '';

    $context = stream_context_create([
        'ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
            'allow_self_signed'=> false,
        ],
    ]);

    $socket = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
    if (!$socket) {
        return [
            'ok'    => false,
            'error' => "Could not connect to SMTP server {$host}:{$port} — {$errstr} ({$errno}).",
        ];
    }

    stream_set_timeout($socket, 15);

    $readResponse = static function () use ($socket): array {
        $lines = [];
        $code = 0;
        while (!feof($socket)) {
            $line = fgets($socket, 515);
            if ($line === false) {
                break;
            }
            $lines[] = rtrim($line, "\r\n");
            if (preg_match('/^(\d{3})([ -])/', $line, $m)) {
                $code = (int) $m[1];
                if ($m[2] === ' ') {
                    break;
                }
            } else {
                break;
            }
        }
        return ['code' => $code, 'text' => implode(' | ', $lines)];
    };

    $sendCmd = static function (string $cmd, array $expectedCodes) use ($socket, $readResponse): array {
        fwrite($socket, $cmd . "\r\n");
        $resp = $readResponse();
        if (!in_array($resp['code'], $expectedCodes, true)) {
            return ['ok' => false, 'error' => "SMTP error ({$resp['code']}): {$resp['text']}"];
        }
        return ['ok' => true, 'resp' => $resp];
    };

    try {
        $greet = $readResponse();
        if ($greet['code'] !== 220) {
            fclose($socket);
            return ['ok' => false, 'error' => "SMTP greeting failed ({$greet['code']}): {$greet['text']}"];
        }

        $ehloHost = preg_replace('/[^a-zA-Z0-9.-]/', '', (string) ($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost';
        $r = $sendCmd("EHLO {$ehloHost}", [250]);
        if (!$r['ok']) {
            fclose($socket);
            return $r;
        }

        if ($enc === 'tls') {
            $r = $sendCmd('STARTTLS', [220]);
            if (!$r['ok']) {
                fclose($socket);
                return $r;
            }
            $cryptoOk = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($cryptoOk !== true) {
                fclose($socket);
                return ['ok' => false, 'error' => 'Failed to start TLS encryption with Gmail SMTP server.'];
            }
            $r = $sendCmd("EHLO {$ehloHost}", [250]);
            if (!$r['ok']) {
                fclose($socket);
                return $r;
            }
        }

        // Authenticate with AUTH LOGIN
        $r = $sendCmd('AUTH LOGIN', [334]);
        if (!$r['ok']) {
            fclose($socket);
            return $r;
        }
        $r = $sendCmd(base64_encode($user), [334]);
        if (!$r['ok']) {
            fclose($socket);
            return $r;
        }
        $r = $sendCmd(base64_encode($pass), [235]);
        if (!$r['ok']) {
            fclose($socket);
            return ['ok' => false, 'error' => 'Gmail SMTP authentication failed. Verify SMTP_USER and your 16-character App Password. ' . $r['error']];
        }

        $r = $sendCmd("MAIL FROM:<{$fromEmail}>", [250]);
        if (!$r['ok']) {
            fclose($socket);
            return $r;
        }
        $r = $sendCmd("RCPT TO:<{$toEmail}>", [250, 251]);
        if (!$r['ok']) {
            fclose($socket);
            return $r;
        }
        $r = $sendCmd('DATA', [354]);
        if (!$r['ok']) {
            fclose($socket);
            return $r;
        }

        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $altBoundary = 'evh_alt_' . bin2hex(random_bytes(8));
        $messageId = '<' . bin2hex(random_bytes(12)) . '@eventhub.local>';

        $textEncoded = chunk_split(base64_encode($bodyText));
        $htmlEncoded = chunk_split(base64_encode($bodyHtml));

        $altPart = "--{$altBoundary}\r\n"
                 . "Content-Type: text/plain; charset=UTF-8\r\n"
                 . "Content-Transfer-Encoding: base64\r\n\r\n"
                 . $textEncoded . "\r\n"
                 . "--{$altBoundary}\r\n"
                 . "Content-Type: text/html; charset=UTF-8\r\n"
                 . "Content-Transfer-Encoding: base64\r\n\r\n"
                 . $htmlEncoded . "\r\n"
                 . "--{$altBoundary}--\r\n";

        if (!empty($inlineAttachments)) {
            $relBoundary = 'evh_rel_' . bin2hex(random_bytes(8));
            $headers = [
                'Date: ' . date('r'),
                "Message-ID: {$messageId}",
                "From: {$encodedFromName} <{$fromEmail}>",
                "Reply-To: {$fromEmail}",
                "To: <{$toEmail}>",
                "Subject: {$encodedSubject}",
                'MIME-Version: 1.0',
                "Content-Type: multipart/related; boundary=\"{$relBoundary}\"",
            ];

            $body = implode("\r\n", $headers) . "\r\n\r\n"
                  . "--{$relBoundary}\r\n"
                  . "Content-Type: multipart/alternative; boundary=\"{$altBoundary}\"\r\n\r\n"
                  . $altPart . "\r\n";

            foreach ($inlineAttachments as $att) {
                $safeFile = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string) $att['filename']);
                $cid      = trim((string) $att['cid'], '<>');
                $ctype    = (string) ($att['content_type'] ?? 'application/octet-stream');
                $encoded  = chunk_split(base64_encode((string) $att['data']));

                $body .= "--{$relBoundary}\r\n"
                       . "Content-Type: {$ctype}; name=\"{$safeFile}\"\r\n"
                       . "Content-Transfer-Encoding: base64\r\n"
                       . "Content-ID: <{$cid}>\r\n"
                       . "Content-Disposition: inline; filename=\"{$safeFile}\"\r\n\r\n"
                       . $encoded . "\r\n";
            }
            $body .= "--{$relBoundary}--\r\n";
        } else {
            $headers = [
                'Date: ' . date('r'),
                "Message-ID: {$messageId}",
                "From: {$encodedFromName} <{$fromEmail}>",
                "Reply-To: {$fromEmail}",
                "To: <{$toEmail}>",
                "Subject: {$encodedSubject}",
                'MIME-Version: 1.0',
                "Content-Type: multipart/alternative; boundary=\"{$altBoundary}\"",
            ];

            $body = implode("\r\n", $headers) . "\r\n\r\n" . $altPart;
        }

        // Dot-stuff lines starting with a period per RFC 5321
        $body = preg_replace('/^\./m', '..', $body) ?? $body;

        fwrite($socket, $body . "\r\n.\r\n");
        $dataResp = $readResponse();
        if ($dataResp['code'] !== 250) {
            fclose($socket);
            return ['ok' => false, 'error' => "SMTP DATA rejected ({$dataResp['code']}): {$dataResp['text']}"];
        }

        fwrite($socket, "QUIT\r\n");
        fclose($socket);

        return ['ok' => true, 'error' => null];
    } catch (Throwable $ex) {
        if (is_resource($socket)) {
            fclose($socket);
        }
        return ['ok' => false, 'error' => 'SMTP exception: ' . $ex->getMessage()];
    }
}
