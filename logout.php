<?php
/**
 * Capstone Nexus - Logout Handler (POST-only with CSRF protection)
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/functions.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Utils\Functions;

Auth::init();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method Not Allowed');
}

Csrf::enforce();
Auth::logout();

$baseUrl = Functions::baseUrl();
header("Location: {$baseUrl}/login.php?logged_out=1");
exit;
