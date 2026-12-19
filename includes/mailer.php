<?php
/**
 * Capstone Nexus - Mailer Utility (includes/mailer.php)
 * Sends HTML emails via SMTP (STARTTLS/SSL + AUTH LOGIN) with automatic
 * local log fallback when SMTP host/credentials are not configured.
 */

declare(strict_types=1);

namespace CapstoneNexus\Utils;

class Mailer
{
    private static function config(): array
    {
        $path = __DIR__ . '/../config/mail.php';
        return file_exists($path) ? require $path : [];
    }

    public static function sendLoginOtp(string $toEmail, string $toName, string $otp): bool
    {
        $subject = 'Your Capstone Nexus Login Verification Code';
        $body = self::buildOtpTemplate(
            $toName,
            'Login Verification Code',
            'Use the 6-digit verification code below to complete your sign-in to Capstone Nexus:',
            $otp,
            'This code expires in 5 minutes. Never share this code with anyone. If you did not attempt to sign in, please change your password immediately.'
        );
        return self::send($toEmail, $toName, $subject, $body);
    }

    public static function sendPasswordResetLink(string $toEmail, string $toName, string $resetUrl): bool
    {
        $subject = 'Reset Your Capstone Nexus Password';
        $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
        $safeUrl = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');
        $year = date('Y');
        $body = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"></head>
<body style="margin:0;padding:0;background-color:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;color:#1e293b;">
  <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="background-color:#f1f5f9;padding:40px 16px;">
    <tr>
      <td align="center">
        <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="max-width:560px;background-color:#ffffff;border-radius:16px;border:1px solid #e2e8f0;overflow:hidden;box-shadow:0 10px 25px rgba(15,23,42,0.06);">
          <tr>
            <td style="height:4px;background:linear-gradient(90deg,#f97316,#ea580c,#0f172a);"></td>
          </tr>
          <tr>
            <td style="background-color:#0f172a;padding:28px 32px;">
              <div style="font-size:20px;font-weight:800;letter-spacing:-0.02em;color:#ffffff;">Capstone Nexus</div>
              <div style="font-size:12px;color:#94a3b8;margin-top:4px;text-transform:uppercase;letter-spacing:0.08em;">Academic Project Governance Portal</div>
            </td>
          </tr>
          <tr>
            <td style="padding:36px 32px 28px;">
              <span style="display:inline-block;background-color:#fff7ed;color:#c2410c;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;padding:4px 10px;border-radius:999px;border:1px solid #fed7aa;margin-bottom:14px;">Security Notice</span>
              <h2 style="margin:0 0 12px;font-size:22px;font-weight:700;color:#0f172a;letter-spacing:-0.01em;">Reset Your Password</h2>
              <p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#334155;">Hello <strong>{$safeName}</strong>,</p>
              <p style="margin:0 0 26px;font-size:15px;line-height:1.6;color:#475569;">We received a request to reset the password for your Capstone Nexus account. Click the button below to choose a new password:</p>
              <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin:0 0 26px;">
                <tr>
                  <td align="center">
                    <a href="{$safeUrl}" style="display:inline-block;background-color:#0f172a;color:#ffffff;text-decoration:none;font-weight:600;font-size:15px;padding:14px 32px;border-radius:10px;box-shadow:0 4px 12px rgba(15,23,42,0.18);">Reset Password &rarr;</a>
                  </td>
                </tr>
              </table>
              <div style="background-color:#f8fafc;border-left:3px solid #f97316;border-radius:0 8px 8px 0;padding:12px 16px;margin-bottom:16px;">
                <p style="margin:0;font-size:13px;line-height:1.5;color:#475569;"><strong>Expires in 15 minutes:</strong> This link can only be used once. If you did not request a password reset, you can safely ignore this email.</p>
              </div>
            </td>
          </tr>
          <tr>
            <td style="background-color:#f8fafc;padding:18px 32px;border-top:1px solid #e2e8f0;text-align:center;">
              <p style="margin:0;font-size:12px;color:#94a3b8;">&copy; {$year} Capstone Nexus &bull; Automated Security Notification</p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
        return self::send($toEmail, $toName, $subject, $body);
    }

    public static function sendOtp(string $toEmail, string $toName, string $otp): bool
    {
        $subject = 'Your Capstone Nexus Verification Code: ' . $otp;
        $body = self::buildOtpTemplate(
            $toName,
            'Email Verification Code',
            'Use the 6-digit verification code below to complete your Capstone Nexus registration:',
            $otp,
            'This code expires in 10 minutes. If you did not request this, please ignore this email.'
        );
        return self::send($toEmail, $toName, $subject, $body);
    }

    public static function sendPasswordResetOtp(string $toEmail, string $toName, string $otp): bool
    {
        $subject = 'Capstone Nexus Password Reset Code: ' . $otp;
        $body = self::buildOtpTemplate(
            $toName,
            'Password Reset Request',
            'We received a request to reset your Capstone Nexus password. Enter the 6-digit code below to proceed:',
            $otp,
            'This code expires in 10 minutes. If you did not request a password reset, you can safely ignore this email.'
        );
        return self::send($toEmail, $toName, $subject, $body);
    }

    private static function buildOtpTemplate(string $name, string $heading, string $intro, string $otp, string $footerNote): string
    {
        $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $safeHeading = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');
        $safeIntro = htmlspecialchars($intro, ENT_QUOTES, 'UTF-8');
        $safeOtp = htmlspecialchars($otp, ENT_QUOTES, 'UTF-8');
        $safeFooter = htmlspecialchars($footerNote, ENT_QUOTES, 'UTF-8');
        $year = date('Y');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"></head>
<body style="margin:0;padding:0;background-color:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;color:#1e293b;">
  <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="background-color:#f1f5f9;padding:40px 16px;">
    <tr>
      <td align="center">
        <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="max-width:560px;background-color:#ffffff;border-radius:16px;border:1px solid #e2e8f0;overflow:hidden;box-shadow:0 10px 25px rgba(15,23,42,0.06);">
          <tr>
            <td style="height:4px;background:linear-gradient(90deg,#f97316,#ea580c,#0f172a);"></td>
          </tr>
          <tr>
            <td style="background-color:#0f172a;padding:28px 32px;">
              <div style="font-size:20px;font-weight:800;letter-spacing:-0.02em;color:#ffffff;">Capstone Nexus</div>
              <div style="font-size:12px;color:#94a3b8;margin-top:4px;text-transform:uppercase;letter-spacing:0.08em;">Academic Project Governance Portal</div>
            </td>
          </tr>
          <tr>
            <td style="padding:36px 32px 28px;">
              <span style="display:inline-block;background-color:#eff6ff;color:#1d4ed8;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;padding:4px 10px;border-radius:999px;border:1px solid #bfdbfe;margin-bottom:14px;">One-Time Passcode</span>
              <h2 style="margin:0 0 12px;font-size:22px;font-weight:700;color:#0f172a;letter-spacing:-0.01em;">{$safeHeading}</h2>
              <p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#334155;">Hello <strong>{$safeName}</strong>,</p>
              <p style="margin:0 0 24px;font-size:15px;line-height:1.6;color:#475569;">{$safeIntro}</p>
              <div style="background-color:#f8fafc;border:1px dashed #cbd5e1;border-radius:12px;padding:22px;text-align:center;margin:0 0 24px;">
                <div style="font-size:11px;text-transform:uppercase;letter-spacing:0.1em;color:#64748b;margin-bottom:8px;font-weight:600;">Verification Code</div>
                <span style="font-size:36px;font-weight:800;letter-spacing:10px;color:#0f172a;font-family:'Courier New',Courier,monospace;">{$safeOtp}</span>
              </div>
              <div style="background-color:#fffbeb;border-left:3px solid #f59e0b;border-radius:0 8px 8px 0;padding:12px 16px;">
                <p style="margin:0;font-size:13px;line-height:1.5;color:#78350f;">{$safeFooter}</p>
              </div>
            </td>
          </tr>
          <tr>
            <td style="background-color:#f8fafc;padding:18px 32px;border-top:1px solid #e2e8f0;text-align:center;">
              <p style="margin:0;font-size:12px;color:#94a3b8;">&copy; {$year} Capstone Nexus &bull; Automated Security Notification</p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    public static function send(string $toEmail, string $toName, string $subject, string $htmlBody): bool
    {
        $cfg = self::config();
        $host = trim((string)($cfg['host'] ?? ''));
        $user = trim((string)($cfg['username'] ?? ''));
        $pass = (string)($cfg['password'] ?? '');
        $driver = (string)($cfg['driver'] ?? 'smtp');

        // Local development fallback when SMTP is not configured
        if ($driver === 'log' || $host === '' || $user === '' || $pass === '') {
            self::logMail($toEmail, $subject, $htmlBody);
            return true;
        }

        return self::sendSmtp($cfg, $toEmail, $toName, $subject, $htmlBody);
    }

    private static function logMail(string $toEmail, string $subject, string $htmlBody): void
    {
        $logDir = __DIR__ . '/../storage';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        $plain = trim(strip_tags(str_replace(['<br>', '<br/>', '</p>', '</div>', '</h2>'], "\n", $htmlBody)));
        $entry = sprintf(
            "[%s] TO: %s | SUBJECT: %s\n%s\n%s\n",
            date('Y-m-d H:i:s'),
            $toEmail,
            $subject,
            $plain,
            str_repeat('-', 60)
        );
        @file_put_contents($logDir . '/mail_log.txt', $entry, FILE_APPEND);
    }

    private static function sendSmtp(array $cfg, string $toEmail, string $toName, string $subject, string $htmlBody): bool
    {
        $host = (string)$cfg['host'];
        $port = (int)($cfg['port'] ?? 587);
        $enc  = strtolower((string)($cfg['encryption'] ?? 'tls'));
        $user = (string)$cfg['username'];
        $pass = (string)$cfg['password'];
        $fromEmail = (string)($cfg['from_email'] ?? $user);
        $fromName  = (string)($cfg['from_name'] ?? 'Capstone Nexus');

        $remote = ($enc === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
        $socket = @stream_socket_client($remote, $errno, $errstr, 15);
        if (!$socket) {
            error_log("SMTP connect failed ({$errno}): {$errstr}");
            return false;
        }

        $read = static function () use ($socket): string {
            $resp = '';
            while ($line = fgets($socket, 515)) {
                $resp .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            return $resp;
        };

        $cmd = static function (string $command) use ($socket, $read): string {
            fwrite($socket, $command . "\r\n");
            return $read();
        };

        $read(); // greeting
        $cmd('EHLO ' . (gethostname() ?: 'localhost'));

        if ($enc === 'tls') {
            $tlsResp = $cmd('STARTTLS');
            if (strpos($tlsResp, '220') === 0) {
                stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                $cmd('EHLO ' . (gethostname() ?: 'localhost'));
            }
        }

        $cmd('AUTH LOGIN');
        $cmd(base64_encode($user));
        $authResp = $cmd(base64_encode($pass));
        if (strpos($authResp, '235') !== 0) {
            error_log('SMTP auth failed: ' . trim($authResp));
            fclose($socket);
            return false;
        }

        $cmd("MAIL FROM:<{$fromEmail}>");
        $cmd("RCPT TO:<{$toEmail}>");
        $cmd('DATA');

        $headers = [
            'From: ' . $fromName . " <{$fromEmail}>",
            'To: ' . $toName . " <{$toEmail}>",
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
        ];
        $message = implode("\r\n", $headers) . "\r\n\r\n" . $htmlBody . "\r\n.";
        $dataResp = $cmd($message);
        $cmd('QUIT');
        fclose($socket);

        return strpos($dataResp, '250') === 0;
    }
}

