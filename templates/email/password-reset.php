<?php
/**
 * Password reset email template.
 *
 * Variables expected:
 *   $resetUrl   string  The full reset URL with token
 *   $email      string  The recipient's email address
 *   $ttlMinutes int     Token TTL in minutes
 *   $siteName   string  Site display name
 *   $siteUrl    string  Site base URL
 */
$siteName   = $siteName   ?? 'Panic Booking';
$siteUrl    = $siteUrl    ?? 'https://panicbooking.com';
$ttlMinutes = $ttlMinutes ?? 30;
$email      = $email      ?? '';
$resetUrl   = $resetUrl   ?? '#';

$expiryText = $ttlMinutes >= 60
    ? round($ttlMinutes / 60) . ' hour' . (round($ttlMinutes / 60) !== 1 ? 's' : '')
    : $ttlMinutes . ' minute' . ($ttlMinutes !== 1 ? 's' : '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reset your <?= htmlspecialchars($siteName) ?> password</title>
<style>
  body { margin: 0; padding: 0; background: #0f0f13; font-family: 'Inter', Arial, sans-serif; color: #e8e8f0; }
  .wrapper { max-width: 560px; margin: 40px auto; background: #1a1a22; border-radius: 12px; overflow: hidden; }
  .header { background: #e63946; padding: 28px 36px; }
  .header h1 { margin: 0; font-size: 22px; font-weight: 700; color: #fff; letter-spacing: -0.5px; }
  .header p  { margin: 4px 0 0; font-size: 13px; color: rgba(255,255,255,0.75); }
  .body { padding: 36px; }
  .body p { margin: 0 0 16px; font-size: 15px; line-height: 1.6; color: #c8c8d8; }
  .cta-wrap { text-align: center; margin: 28px 0; }
  .cta { display: inline-block; background: #e63946; color: #fff; text-decoration: none;
         padding: 14px 32px; border-radius: 8px; font-size: 16px; font-weight: 600;
         letter-spacing: 0.2px; }
  .url-fallback { background: #12121a; border: 1px solid #2a2a38; border-radius: 6px;
                  padding: 12px 16px; font-size: 12px; color: #888899;
                  word-break: break-all; margin: 0 0 16px; }
  .footer { padding: 20px 36px; border-top: 1px solid #2a2a38; }
  .footer p { margin: 0; font-size: 12px; color: #555568; line-height: 1.5; }
  .footer a { color: #888899; }
</style>
</head>
<body>
<div class="wrapper">
  <div class="header">
    <h1>⚡ <?= htmlspecialchars($siteName) ?></h1>
    <p>SF music venue &amp; band booking</p>
  </div>
  <div class="body">
    <p>Hi there,</p>
    <p>We received a request to reset the password for your account <strong><?= htmlspecialchars($email) ?></strong>.</p>
    <p>Click the button below to choose a new password. This link expires in <strong><?= htmlspecialchars($expiryText) ?></strong>.</p>

    <div class="cta-wrap">
      <a href="<?= htmlspecialchars($resetUrl) ?>" class="cta">Reset My Password</a>
    </div>

    <p style="font-size:13px;color:#888899;">If the button doesn't work, paste this link into your browser:</p>
    <div class="url-fallback"><?= htmlspecialchars($resetUrl) ?></div>

    <p style="font-size:13px;color:#888899;">If you didn't request a password reset, you can safely ignore this email. Your password won't change.</p>
  </div>
  <div class="footer">
    <p>This message was sent to <?= htmlspecialchars($email) ?> because a password reset was requested for your account at <a href="<?= htmlspecialchars($siteUrl) ?>"><?= htmlspecialchars($siteName) ?></a>.</p>
  </div>
</div>
</body>
</html>
