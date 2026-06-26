<?php
/**
 * Panic Booking — lightweight mailer
 *
 * Supports three driver modes, selected via PB_MAIL_DRIVER env var:
 *
 *   log    (default) — writes the email to log/app.log only; nothing is sent.
 *                      Safe for local dev and staging.
 *   mail             — uses PHP's built-in mail() / sendmail; works on most
 *                      shared-hosting environments where sendmail is configured.
 *   smtp             — connects directly to an SMTP server via PHP socket.
 *                      Supports STARTTLS, SSL/TLS, and AUTH LOGIN.
 *
 * Environment variables:
 *   PB_MAIL_DRIVER        log | mail | smtp           (default: log)
 *   PB_MAIL_FROM          from address                (default: noreply@panicbooking.com)
 *   PB_MAIL_FROM_NAME     from display name           (default: Panic Booking)
 *   PB_SMTP_HOST          SMTP hostname               (e.g. smtp.gmail.com)
 *   PB_SMTP_PORT          SMTP port                   (default: 587)
 *   PB_SMTP_USERNAME      SMTP auth username
 *   PB_SMTP_PASSWORD      SMTP auth password
 *   PB_SMTP_ENCRYPTION    tls | ssl | ''              (default: tls)
 *   PB_SMTP_TIMEOUT       connection timeout seconds   (default: 15)
 *
 * Usage:
 *   panicSendMail('user@example.com', 'Subject', '<p>HTML body</p>', 'Plain text body');
 */

/**
 * Send an email. Returns true on success, false on failure.
 * Never throws — errors are logged internally.
 *
 * @param string $to        Recipient email address
 * @param string $subject   Email subject
 * @param string $htmlBody  HTML message body
 * @param string $textBody  Optional plain-text fallback (auto-stripped from HTML if empty)
 * @param array  $extra     Optional: ['reply_to' => 'addr', 'headers' => [...]]
 */
function panicSendMail(
    string $to,
    string $subject,
    string $htmlBody,
    string $textBody = '',
    array $extra = []
): bool {
    if ($textBody === '') {
        $textBody = panicMailerStripHtml($htmlBody);
    }

    $driver = strtolower(trim(panicEnv('PB_MAIL_DRIVER', 'log') ?? 'log'));

    switch ($driver) {
        case 'smtp':
            return panicMailerSmtp($to, $subject, $htmlBody, $textBody, $extra);
        case 'mail':
            return panicMailerNative($to, $subject, $htmlBody, $textBody, $extra);
        case 'log':
        default:
            return panicMailerLog($to, $subject, $htmlBody, $textBody);
    }
}

// ---------------------------------------------------------------------------
// Drivers
// ---------------------------------------------------------------------------

/**
 * Log driver — records email to log/app.log without sending.
 */
function panicMailerLog(string $to, string $subject, string $htmlBody, string $textBody): bool
{
    // Extract all absolute hrefs so links (e.g. password-reset URLs) are always
    // visible in the log regardless of where they fall in the body text.
    preg_match_all('/href=["\']([^"\']+)["\']/', $htmlBody, $m);
    $urls = array_values(array_filter($m[1], fn($u) => str_starts_with($u, 'http')));

    panicLog('mail_logged', [
        'to'      => $to,
        'subject' => $subject,
        'urls'    => $urls,
        'text'    => substr($textBody, 0, 500),
    ], 'info');
    return true;
}

/**
 * Native PHP mail() driver.
 */
function panicMailerNative(
    string $to,
    string $subject,
    string $htmlBody,
    string $textBody,
    array $extra = []
): bool {
    [$fromAddr, $fromName] = panicMailerFromInfo();
    $boundary = '=_pb_' . bin2hex(random_bytes(8));
    $replyTo  = (string)($extra['reply_to'] ?? '');

    $headers  = "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n";
    $headers .= 'From: ' . panicMailerFormatAddress($fromName, $fromAddr) . "\r\n";
    if ($replyTo !== '') {
        $headers .= "Reply-To: {$replyTo}\r\n";
    }
    $headers .= "X-Mailer: PanicBooking/1.0\r\n";

    $body  = "--{$boundary}\r\n";
    $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: quoted-printable\r\n\r\n";
    $body .= quoted_printable_encode($textBody) . "\r\n";
    $body .= "--{$boundary}\r\n";
    $body .= "Content-Type: text/html; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: quoted-printable\r\n\r\n";
    $body .= quoted_printable_encode($htmlBody) . "\r\n";
    $body .= "--{$boundary}--\r\n";

    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $result = @mail($to, $encodedSubject, $body, $headers);

    if (!$result) {
        panicLog('mail_send_failed', ['driver' => 'mail', 'to' => $to, 'subject' => $subject], 'error');
    } else {
        panicLog('mail_sent', ['driver' => 'mail', 'to' => $to, 'subject' => $subject], 'info');
    }
    return $result;
}

/**
 * SMTP driver — direct socket connection with optional STARTTLS and AUTH LOGIN.
 */
function panicMailerSmtp(
    string $to,
    string $subject,
    string $htmlBody,
    string $textBody,
    array $extra = []
): bool {
    $host       = (string)(panicEnv('PB_SMTP_HOST', '') ?? '');
    $port       = (int)(panicEnv('PB_SMTP_PORT', '587') ?? '587');
    $username   = (string)(panicEnv('PB_SMTP_USERNAME', '') ?? '');
    $password   = (string)(panicEnv('PB_SMTP_PASSWORD', '') ?? '');
    $encryption = strtolower(trim(panicEnv('PB_SMTP_ENCRYPTION', 'tls') ?? 'tls'));
    $timeout    = (int)(panicEnv('PB_SMTP_TIMEOUT', '15') ?? '15');

    if ($host === '') {
        panicLog('mail_smtp_no_host', ['to' => $to], 'error');
        return false;
    }

    [$fromAddr, $fromName] = panicMailerFromInfo();
    $replyTo  = (string)($extra['reply_to'] ?? '');
    $boundary = '=_pb_' . bin2hex(random_bytes(8));

    // Build multipart message
    $body  = "--{$boundary}\r\n";
    $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: quoted-printable\r\n\r\n";
    $body .= quoted_printable_encode($textBody) . "\r\n";
    $body .= "--{$boundary}\r\n";
    $body .= "Content-Type: text/html; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: quoted-printable\r\n\r\n";
    $body .= quoted_printable_encode($htmlBody) . "\r\n";
    $body .= "--{$boundary}--\r\n";

    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    $dateStr = date('r');
    $messageId = '<' . bin2hex(random_bytes(12)) . '@panicbooking>';

    $headers  = "Date: {$dateStr}\r\n";
    $headers .= "Message-ID: {$messageId}\r\n";
    $headers .= 'From: ' . panicMailerFormatAddress($fromName, $fromAddr) . "\r\n";
    $headers .= "To: {$to}\r\n";
    $headers .= "Subject: {$encodedSubject}\r\n";
    if ($replyTo !== '') {
        $headers .= "Reply-To: {$replyTo}\r\n";
    }
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n";
    $headers .= "X-Mailer: PanicBooking/1.0\r\n";

    $rawMessage = $headers . "\r\n" . $body;

    try {
        $socket = panicSmtpConnect($host, $port, $encryption, $timeout);
        panicSmtpGreet($socket, $host, $encryption, $username, $password);
        panicSmtpSendMessage($socket, $fromAddr, $to, $rawMessage);
        panicSmtpClose($socket);

        panicLog('mail_sent', ['driver' => 'smtp', 'to' => $to, 'subject' => $subject], 'info');
        return true;
    } catch (Throwable $e) {
        panicLog('mail_smtp_error', [
            'to'    => $to,
            'error' => $e->getMessage(),
        ], 'error');
        return false;
    }
}

// ---------------------------------------------------------------------------
// SMTP socket helpers
// ---------------------------------------------------------------------------

/** @return resource */
function panicSmtpConnect(string $host, int $port, string $encryption, int $timeout)
{
    $errNo  = 0;
    $errStr = '';
    $connectHost = ($encryption === 'ssl') ? "ssl://{$host}" : $host;
    $socket = @stream_socket_client("{$connectHost}:{$port}", $errNo, $errStr, $timeout);
    if ($socket === false) {
        throw new RuntimeException("SMTP connect failed to {$host}:{$port} — {$errStr}");
    }
    stream_set_timeout($socket, $timeout);
    panicSmtpExpect($socket, 220, 'connect');
    return $socket;
}

/** @param resource $socket */
function panicSmtpGreet($socket, string $host, string $encryption, string $username, string $password): void
{
    panicSmtpWrite($socket, "EHLO {$host}");
    $ehloResponse = panicSmtpRead($socket);
    if ((int)substr($ehloResponse, 0, 3) !== 250) {
        panicSmtpWrite($socket, "HELO {$host}");
        panicSmtpExpect($socket, 250, 'HELO');
    }

    // STARTTLS upgrade for 'tls' encryption
    if ($encryption === 'tls') {
        panicSmtpWrite($socket, 'STARTTLS');
        panicSmtpExpect($socket, 220, 'STARTTLS');
        if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new RuntimeException('SMTP STARTTLS upgrade failed');
        }
        // Re-EHLO after TLS upgrade
        panicSmtpWrite($socket, "EHLO {$host}");
        panicSmtpExpect($socket, 250, 'EHLO after STARTTLS');
    }

    // AUTH LOGIN
    if ($username !== '' && $password !== '') {
        panicSmtpWrite($socket, 'AUTH LOGIN');
        panicSmtpExpect($socket, 334, 'AUTH LOGIN challenge');
        panicSmtpWrite($socket, base64_encode($username));
        panicSmtpExpect($socket, 334, 'AUTH LOGIN username');
        panicSmtpWrite($socket, base64_encode($password));
        panicSmtpExpect($socket, 235, 'AUTH LOGIN password');
    }
}

/** @param resource $socket */
function panicSmtpSendMessage($socket, string $from, string $to, string $rawMessage): void
{
    panicSmtpWrite($socket, "MAIL FROM:<{$from}>");
    panicSmtpExpect($socket, 250, 'MAIL FROM');

    panicSmtpWrite($socket, "RCPT TO:<{$to}>");
    panicSmtpExpect($socket, 250, 'RCPT TO');

    panicSmtpWrite($socket, 'DATA');
    panicSmtpExpect($socket, 354, 'DATA');

    // Dot-stuffing: lines starting with '.' get an extra '.' prepended
    $dotStuffed = preg_replace('/^\./', '..', $rawMessage, flags: PREG_OFFSET_CAPTURE) ?? $rawMessage;
    // Ensure CRLF line endings
    $dotStuffed = str_replace("\r\n", "\n", $dotStuffed);
    $dotStuffed = str_replace("\n", "\r\n", $dotStuffed);
    fwrite($socket, $dotStuffed . "\r\n.\r\n");

    panicSmtpExpect($socket, 250, 'DATA end');
}

/** @param resource $socket */
function panicSmtpClose($socket): void
{
    panicSmtpWrite($socket, 'QUIT');
    fclose($socket);
}

/** @param resource $socket */
function panicSmtpWrite($socket, string $command): void
{
    fwrite($socket, $command . "\r\n");
}

/** @param resource $socket */
function panicSmtpRead($socket): string
{
    $data = '';
    while (!feof($socket)) {
        $line = fgets($socket, 512);
        if ($line === false) {
            break;
        }
        $data .= $line;
        // Multi-line responses: "250-..." continues, "250 ..." ends
        if (strlen($line) >= 4 && $line[3] === ' ') {
            break;
        }
    }
    return $data;
}

/** @param resource $socket */
function panicSmtpExpect($socket, int $code, string $ctx): void
{
    $response = panicSmtpRead($socket);
    $actual   = (int)substr($response, 0, 3);
    if ($actual !== $code) {
        throw new RuntimeException("SMTP expected {$code} at '{$ctx}', got {$actual}: " . trim($response));
    }
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** @return array{string, string} [$address, $name] */
function panicMailerFromInfo(): array
{
    $addr = (string)(panicEnv('PB_MAIL_FROM', 'noreply@panicbooking.com') ?? 'noreply@panicbooking.com');
    $name = (string)(panicEnv('PB_MAIL_FROM_NAME', 'Panic Booking') ?? 'Panic Booking');
    return [$addr, $name];
}

function panicMailerFormatAddress(string $name, string $email): string
{
    if ($name === '') {
        return $email;
    }
    return '"' . addslashes($name) . '" <' . $email . '>';
}

/** Very lightweight HTML → plain-text stripping for fallback body. */
function panicMailerStripHtml(string $html): string
{
    // Convert common block elements to newlines before stripping tags
    $text = preg_replace('#<br\s*/?>|</(p|div|tr|li|h[1-6])>#i', "\n", $html) ?? $html;
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Collapse 3+ newlines into two
    $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
    return trim($text);
}
