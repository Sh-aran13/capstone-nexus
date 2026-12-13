<?php
/**
 * Capstone Nexus - Logout Handler
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Utils\Functions;

Auth::logout();
header("Location: " . Functions::baseUrl('login.php?msg=logged_out'));
exit;
