<?php
/**
 * Capstone Nexus - Disable MFA (account/mfa_disable.php)
 * Requires password re-authentication.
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

Auth::requireRole(['admin', 'coordinator', 'faculty', 'evaluator', 'student']);
$user = Auth::user();
$userId = (int)$user['id'];
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::enforce();
    if ($user['role_name'] === 'admin') {
        $error = 'Administrators cannot disable MFA directly. Contact another administrator for an audited MFA reset.';
    } else {
        $password = (string)($_POST['password'] ?? '');
        $pdo = Database::getConnection();
        if (Mfa::disable($pdo, $userId, $password)) {
            $success = 'MFA has been disabled and active sessions rotated.';
        } else {
            $error = 'Password verification failed.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Disable MFA - Capstone Nexus</title>
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body>
<div class="nexus-card" style="max-width:460px;margin:40px auto;padding:28px;">
    <h2>Disable Multi-Factor Authentication</h2>
    <?php if ($error !== ''): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
    <form method="POST" action="mfa_disable.php">
        <?= Csrf::input() ?>
        <div style="margin-bottom:14px;">
            <label for="password">Confirm Current Password</label>
            <input type="password" id="password" name="password" required style="width:100%;padding:10px;">
        </div>
        <button type="submit" class="btn btn-danger">Disable MFA</button>
    </form>
</div>
</body>
</html>

