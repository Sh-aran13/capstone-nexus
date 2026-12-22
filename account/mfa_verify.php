<?php
/**
 * Capstone Nexus - TOTP / Recovery Code Verification (account/mfa_verify.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/mfa.php';
require_once __DIR__ . '/../includes/rate_limiter.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Security\Mfa;
use CapstoneNexus\Security\RateLimiter;
use CapstoneNexus\Utils\Functions;

Auth::init();
if (Auth::check()) {
    header('Location: ../' . Auth::role() . '/dashboard.php');
    exit;
}

$pending = $_SESSION['pending_mfa'] ?? null;
if (!$pending || empty($pending['user']['id']) || time() > (int)($pending['expires_at'] ?? 0)) {
    unset($_SESSION['pending_mfa']);
    header('Location: ../login.php');
    exit;
}

$user = $pending['user'];
$userId = (int)$user['id'];
$baseUrl = Functions::baseUrl();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::enforce();
    $ip = Functions::getClientIp();
    $rlKey = $ip . '|mfa_' . $userId;
    $rl = RateLimiter::check('mfa_verify', $rlKey, 5, 300);

    if (!$rl['allowed']) {
        $error = 'Too many MFA verification attempts. Please wait before trying again.';
    } else {
        $code = trim((string)($_POST['mfa_code'] ?? ''));
        $pdo = Database::getConnection();
        if (Mfa::verifyUserCode($pdo, $userId, $code)) {
            RateLimiter::clear('mfa_verify', $rlKey);
            unset($_SESSION['pending_mfa']);
            Auth::completeLogin($user);
            Auth::logAudit('MFA_VERIFY_SUCCESS', 'users', $userId, []);
            header("Location: {$baseUrl}/{$user['role_name']}/dashboard.php");
            exit;
        } else {
            RateLimiter::hit('mfa_verify', $rlKey, 5, 300, 300);
            Auth::logAudit('MFA_VERIFY_FAILED', 'users', $userId, []);
            $error = 'Invalid authenticator or recovery code.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MFA Verification - Capstone Nexus</title>
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body>
<div class="nexus-card" style="max-width:440px;margin:60px auto;padding:28px;">
    <h2>Multi-Factor Authentication</h2>
    <p>Enter the 6-digit code from your authenticator app or a single-use recovery code.</p>
    <?php if ($error !== ''): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <form method="POST" action="mfa_verify.php">
        <?= Csrf::input() ?>
        <div style="margin-bottom:16px;">
            <label for="mfa_code">Authenticator / Recovery Code</label>
            <input type="text" id="mfa_code" name="mfa_code" required autofocus autocomplete="one-time-code" style="width:100%;padding:10px;">
        </div>
        <button type="submit" class="btn btn-primary" style="width:100%;">Verify &amp; Sign In</button>
    </form>
</div>
</body>
</html>

