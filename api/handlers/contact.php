<?php
// Contact form handler: POST /api/contact

function handleContactSubmit(PDO $pdo): void
{
    // Basic rate limit: 3 submissions per hour per IP
    if (!panicRateLimit($pdo, panicRateLimitKey('contact'), 3, 3600)) {
        errorResponse('Too many contact requests. Please try again later.', 429);
    }

    $body        = apiReadJsonBody();
    $name        = trim((string)($body['name'] ?? ''));
    $email       = strtolower(trim((string)($body['email'] ?? '')));
    $phone       = trim((string)($body['phone'] ?? ''));
    $inquiryType = trim((string)($body['inquiry_type'] ?? ''));
    $date        = trim((string)($body['date'] ?? ''));
    $message     = trim((string)($body['message'] ?? ''));

    // GDPR: require explicit agreement to the privacy policy before processing.
    $consent = $body['consent'] ?? false;
    $hasConsent = $consent === true || $consent === 'true' || $consent === 'on' || $consent === 1 || $consent === '1';

    // Validate required fields
    $errors = [];
    if ($name === '')    { $errors[] = 'name is required'; }
    if ($email === '')   { $errors[] = 'email is required'; }
    if ($message === '') { $errors[] = 'message is required'; }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'email is invalid';
    }
    if (!$hasConsent) {
        $errors[] = 'you must agree to the privacy policy';
    }
    if (!empty($errors)) {
        errorResponse(implode('; ', $errors), 422);
    }

    $adminEmail = (string)(panicEnv('PB_ADMIN_EMAIL', '') ?? '');
    $siteName   = (string)(panicEnv('PB_SITE_NAME', 'Panic Booking') ?? 'Panic Booking');

    $subject = "[{$siteName}] Contact form: " . ($inquiryType ?: 'General inquiry') . " from {$name}";

    $htmlBody = "
<html><body style='font-family:Arial,sans-serif;color:#333;max-width:600px;margin:0 auto'>
<h2 style='color:#e63946'>New Contact Form Submission</h2>
<table style='border-collapse:collapse;width:100%'>
<tr><td style='padding:8px;font-weight:bold;background:#f5f5f5;width:140px'>Name</td><td style='padding:8px'>" . htmlspecialchars($name) . "</td></tr>
<tr><td style='padding:8px;font-weight:bold;background:#f5f5f5'>Email</td><td style='padding:8px'><a href='mailto:" . htmlspecialchars($email) . "'>" . htmlspecialchars($email) . "</a></td></tr>
" . ($phone ? "<tr><td style='padding:8px;font-weight:bold;background:#f5f5f5'>Phone</td><td style='padding:8px'>" . htmlspecialchars($phone) . "</td></tr>" : '') . "
" . ($inquiryType ? "<tr><td style='padding:8px;font-weight:bold;background:#f5f5f5'>Type</td><td style='padding:8px'>" . htmlspecialchars($inquiryType) . "</td></tr>" : '') . "
" . ($date ? "<tr><td style='padding:8px;font-weight:bold;background:#f5f5f5'>Date</td><td style='padding:8px'>" . htmlspecialchars($date) . "</td></tr>" : '') . "
</table>
<h3 style='margin-top:1.5rem'>Message</h3>
<div style='background:#f9f9f9;padding:1rem;border-radius:6px;white-space:pre-wrap'>" . htmlspecialchars($message) . "</div>
<hr style='margin:1.5rem 0;border:none;border-top:1px solid #eee'>
<p style='color:#888;font-size:.85rem'>Submitted from {$siteName} contact form</p>
</body></html>
";

    $log = [
        'from'         => $email,
        'name'         => $name,
        'inquiry_type' => $inquiryType,
    ];

    if ($adminEmail !== '') {
        $sent = panicSendMail($adminEmail, $subject, $htmlBody, '', ['reply_to' => $email]);
        $log['email_sent'] = $sent;
    } else {
        $log['email_sent'] = false;
        $log['reason']     = 'PB_ADMIN_EMAIL not configured';
    }

    panicLog('contact_form_submitted', $log);
    jsonResponse(['success' => true, 'message' => 'Message received. We\'ll be in touch soon!']);
}
