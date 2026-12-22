<?php
/**
 * Capstone Nexus - TOTP MFA Enrollment (account/mfa_setup.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/mfa.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Security\Mfa;
use CapstoneNexus\Security\Totp;

Auth::requireRole(['admin', 'coordinator', 'faculty', 'evaluator', 'student']);
$user = Auth::user();
$userId = (int)$user['id'];
$pdo = Database::getConnection();

if (empty($_SESSION['mfa_enroll_secret'])) {
    $_SESSION['mfa_enroll_secret'] = Totp::generateSecret();
}
$secret = $_SESSION['mfa_enroll_secret'];
$uri = Totp::getProvisioningUri($secret, (string)$user['email']);
$recoveryCodes = null;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::enforce();
    $code = trim((string)($_POST['totp_code'] ?? ''));
    $recoveryCodes = Mfa::enroll($pdo, $userId, $secret, $code);
    if ($recoveryCodes !== null) {
        unset($_SESSION['mfa_enroll_secret']);
    } else {
        $error = 'Invalid verification code. Please check your authenticator app and try again.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MFA Setup - Capstone Nexus</title>
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body>
<div class="nexus-card" style="max-width:540px;margin:40px auto;padding:28px;">
    <h2>Enable Two-Factor Authentication (TOTP)</h2>
    <?php if ($recoveryCodes !== null): ?>
        <div class="alert alert-success">MFA is now enabled. Save these single-use recovery codes in a secure place:</div>
        <pre style="background:#0f172a;color:#f8fafc;padding:14px;border-radius:8px;"><?= htmlspecialchars(implode("\n", $recoveryCodes)) ?></pre>
        <a href="../<?= htmlspecialchars($user['role_name']) ?>/dashboard.php" class="btn btn-primary">Return to Dashboard</a>
    <?php else: ?>
        <?php if ($error !== ''): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <p>Add this secret key to your authenticator app (Google Authenticator, Authy, 1Password):</p>
        <p><code><?= htmlspecialchars($secret) ?></code></p>
        <p style="font-size:0.85em;word-break:break-all;">Provisioning URI: <code><?= htmlspecialchars($uri) ?></code></p>
        <form method="POST" action="mfa_setup.php">
            <?= Csrf::input() ?>
            <div style="margin-bottom:14px;">
                <label for="totp_code">Enter 6-digit code to confirm enrollment</label>
                <input type="text" id="totp_code" name="totp_code" required pattern="\d{6}" style="width:100%;padding:10px;">
            </div>
            <button type="submit" class="btn btn-primary">Verify &amp; Enable MFA</button>
        </form>
    <?php endif; ?>
</div>
</body>
</html>

