<?php
/**
 * Capstone Nexus - Secure Password Reset (reset_password.php)
 * Validates SHA-256 token hash from PostgreSQL, updates password in a transaction,
 * marks token used, and invalidates outstanding reset tokens & login OTPs.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Utils\Functions;

Auth::init();
if (Auth::check()) {
    header('Location: ' . Auth::role() . '/dashboard.php');
    exit;
}

$rawToken = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$tokenValid = false;
$tokenRecord = null;
$error = '';

if ($rawToken !== '' && preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
    try {
        $pdo = Database::getConnection();
        $tokenHash = hash('sha256', $rawToken);
        $stmt = $pdo->prepare("
            SELECT id, user_id, expires_at, used_at, invalidated_at
            FROM password_reset_tokens
            WHERE token_hash = :hash
            LIMIT 1
        ");
        $stmt->execute([':hash' => $tokenHash]);
        $row = $stmt->fetch();

        if ($row && $row['used_at'] === null && $row['invalidated_at'] === null && strtotime((string)$row['expires_at']) >= time()) {
            $tokenValid = true;
            $tokenRecord = $row;
        }
    } catch (\Throwable $e) {
        error_log('Reset token lookup error: ' . $e->getMessage());
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::enforce();
    $newPassword = (string)($_POST['password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');

    if (!$tokenValid || !$tokenRecord) {
        $error = 'This password reset link is invalid or has expired.';
    } elseif (strlen($newPassword) < 8) {
        $error = 'Password must be at least 8 characters long.';
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'Passwords do not match.';
    } else {
        try {
            $pdo = Database::getConnection();
            $pdo->beginTransaction();

            $uid = (int)$tokenRecord['user_id'];
            $tid = (int)$tokenRecord['id'];

            $pdo->prepare('UPDATE users SET password_hash = :hash, updated_at = CURRENT_TIMESTAMP WHERE id = :uid')
                ->execute([':hash' => password_hash($newPassword, PASSWORD_BCRYPT), ':uid' => $uid]);

            $pdo->prepare('UPDATE password_reset_tokens SET used_at = CURRENT_TIMESTAMP WHERE id = :tid')
                ->execute([':tid' => $tid]);

            $pdo->prepare('UPDATE password_reset_tokens SET invalidated_at = CURRENT_TIMESTAMP WHERE user_id = :uid AND id != :tid AND used_at IS NULL AND invalidated_at IS NULL')
                ->execute([':uid' => $uid, ':tid' => $tid]);

            $pdo->prepare('UPDATE login_otp_challenges SET invalidated_at = CURRENT_TIMESTAMP WHERE user_id = :uid AND used_at IS NULL AND invalidated_at IS NULL')
                ->execute([':uid' => $uid]);

            $ip = Functions::getClientIp();
            $pdo->prepare("
                INSERT INTO audit_logs (user_id, ip_address, action, entity_type, entity_id, details)
                VALUES (:uid, :ip, 'PASSWORD_RESET', 'users', :uid, :details)
            ")->execute([
                ':uid'     => $uid,
                ':ip'      => $ip,
                ':details' => json_encode(['method' => 'email_reset_link']),
            ]);

            $pdo->commit();
            header('Location: login.php?reset=1');
            exit;
        } catch (\Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Reset password update error: ' . $e->getMessage());
            $error = 'Unable to update password. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Set New Password | Capstone Nexus</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        body { min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f4f4f5; padding: 20px; }
        .auth-card { width: 100%; max-width: 440px; background: #ffffff; border: 1px solid #e4e4e7; border-radius: 16px; padding: 36px; box-shadow: 0 12px 32px rgba(0,0,0,0.06); }
        .auth-card h1 { margin: 0 0 8px; font-size: 1.5rem; color: #18181b; }
        .auth-card p.sub { margin: 0 0 22px; color: #71717a; font-size: 0.92rem; line-height: 1.5; }
        .alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; padding: 12px 14px; border-radius: 10px; font-size: 0.88rem; margin-bottom: 18px; }
        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; font-size: 0.86rem; font-weight: 600; color: #27272a; margin-bottom: 6px; }
        .form-control { width: 100%; padding: 11px 14px; border: 1px solid #d4d4d8; border-radius: 10px; font-size: 0.95rem; box-sizing: border-box; }
        .btn-submit { width: 100%; padding: 12px; border: none; border-radius: 10px; background: #0f172a; color: #ffffff; font-weight: 600; font-size: 0.95rem; cursor: pointer; margin-top: 6px; }
        .btn-submit:hover { background: #1e293b; }
        .back-link { display: block; text-align: center; margin-top: 18px; font-size: 0.88rem; color: #52525b; text-decoration: none; }
    </style>
</head>
<body>
    <div class="auth-card">
        <h1>Set New Password</h1>

        <?php if (!$tokenValid): ?>
            <div class="alert-err">This password reset link is invalid, expired, or has already been used.</div>
            <a href="forgot_password.php" class="btn-submit" style="display:block;text-align:center;text-decoration:none;box-sizing:border-box;">Request a New Reset Link</a>
        <?php else: ?>
            <p class="sub">Choose a strong new password (at least 8 characters).</p>
            <?php if ($error !== ''): ?>
                <div class="alert-err"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>
            <form method="POST" action="reset_password.php">
                <?= Csrf::input() ?>
                <input type="hidden" name="token" value="<?= htmlspecialchars($rawToken) ?>">
                <div class="form-group">
                    <label for="password">New Password (min 8 chars)</label>
                    <input type="password" id="password" name="password" class="form-control" minlength="8" required>
                </div>
                <div class="form-group">
                    <label for="confirm_password">Confirm New Password</label>
                    <input type="password" id="confirm_password" name="confirm_password" class="form-control" minlength="8" required>
                </div>
                <button type="submit" class="btn-submit">Update Password</button>
            </form>
        <?php endif; ?>

        <a href="login.php" class="back-link">&larr; Back to Sign In</a>
    </div>
</body>
</html>
