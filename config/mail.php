<?php
/**
 * Capstone Nexus - Mail & SMTP Configuration (config/mail.php)
 * Configure SMTP credentials via environment variables.
 */

declare(strict_types=1);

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
