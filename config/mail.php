<?php
/**
 * Capstone Nexus - Mail & SMTP Configuration (config/mail.php)
 * Configure SMTP credentials via environment variables or .env file.
 */

declare(strict_types=1);

$envFile = __DIR__ . '/../.env';
if (is_file($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v, " \t\n\r\0\x0B\"'");
        if (str_starts_with($k, 'MAIL_') && getenv($k) === false) {
            putenv("{$k}={$v}");
            $_ENV[$k] = $v;
        }
    }
}

return [
    'driver'     => getenv('MAIL_DRIVER') ?: 'smtp',
    'host'       => getenv('MAIL_HOST') ?: '',
    'port'       => (int)(getenv('MAIL_PORT') ?: 587),
    'encryption' => getenv('MAIL_ENCRYPTION') ?: 'tls',
    'username'   => getenv('MAIL_USER') ?: '',
    'password'   => getenv('MAIL_PASS') ?: '',
    'from_email' => getenv('MAIL_FROM') ?: 'noreply@capstonenexus.edu',
    'from_name'  => getenv('MAIL_FROM_NAME') ?: 'Capstone Nexus',
];
