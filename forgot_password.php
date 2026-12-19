<?php
/**
 * Capstone Nexus - Forgot Password (forgot_password.php)
 * Generates a cryptographically secure reset token, stores its SHA-256 hash
 * in PostgreSQL (15-min expiry), and emails the reset link.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/validation.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Security\Validator;
use CapstoneNexus\Utils\Functions;
use CapstoneNexus\Utils\Mailer;

Auth::init();
if (Auth::check()) {
    header('Location: ' . Auth::role() . '/dashboard.php');
    exit;
}

$error = '';
$submitted = false;
$emailValue = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::enforce();
    $emailValue = strtolower(trim((string)($_POST['email'] ?? '')));

    $validator = new Validator($_POST);
    $validator->required('email')->email('email');

    if (!$validator->isValid()) {
        $error = $validator->getFirstError();
    } else {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare('SELECT id, full_name, email FROM users WHERE LOWER(email) = :email LIMIT 1');
            $stmt->execute([':email' => $emailValue]);
            $user = $stmt->fetch();

            if ($user) {
                $uid = (int)$user['id'];
                // Invalidate previous unused reset tokens
                $pdo->prepare("
                    UPDATE password_reset_tokens
                    SET invalidated_at = CURRENT_TIMESTAMP
                    WHERE user_id = :uid AND used_at IS NULL AND invalidated_at IS NULL
                ")->execute([':uid' => $uid]);

                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);

                $ins = $pdo->prepare("
                    INSERT INTO password_reset_tokens (user_id, token_hash, expires_at)
                    VALUES (:uid, :hash, CURRENT_TIMESTAMP + INTERVAL '15 minutes')
                ");
                $ins->execute([
                    ':uid'  => $uid,
                    ':hash' => $tokenHash,
                ]);

                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
                $baseUrl = Functions::baseUrl();
                $resetUrl = "{$scheme}://{$host}{$baseUrl}/reset_password.php?token={$rawToken}";

                Mailer::sendPasswordResetLink((string)$user['email'], (string)$user['full_name'], $resetUrl);
            }

            // Always show generic response to prevent email enumeration
            $submitted = true;
        } catch (\Throwable $e) {
            error_log('Forgot password error: ' . $e->getMessage());
            $error = 'Unable to process request right now. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password | Capstone Nexus</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        body { min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f4f4f5; padding: 20px; }
        .auth-card { width: 100%; max-width: 440px; background: #ffffff; border: 1px solid #e4e4e7; border-radius: 16px; padding: 36px; box-shadow: 0 12px 32px rgba(0,0,0,0.06); }
        .auth-card h1 { margin: 0 0 8px; font-size: 1.5rem; color: #18181b; }
        .auth-card p.sub { margin: 0 0 24px; color: #71717a; font-size: 0.92rem; line-height: 1.5; }
        .alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; padding: 12px 14px; border-radius: 10px; font-size: 0.88rem; margin-bottom: 18px; }
        .alert-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 14px; border-radius: 10px; font-size: 0.9rem; margin-bottom: 18px; line-height: 1.5; }
        .form-group { margin-bottom: 18px; }
        .form-group label { display: block; font-size: 0.86rem; font-weight: 600; color: #27272a; margin-bottom: 6px; }
        .form-control { width: 100%; padding: 11px 14px; border: 1px solid #d4d4d8; border-radius: 10px; font-size: 0.95rem; box-sizing: border-box; }
        .btn-submit { width: 100%; padding: 12px; border: none; border-radius: 10px; background: #0f172a; color: #ffffff; font-weight: 600; font-size: 0.95rem; cursor: pointer; }
        .btn-submit:hover { background: #1e293b; }
        .back-link { display: block; text-align: center; margin-top: 18px; font-size: 0.88rem; color: #52525b; text-decoration: none; }
        .back-link:hover { color: #18181b; }
    </style>
</head>
<body>
    <div class="auth-card">
        <h1>Reset Your Password</h1>
        <p class="sub">Enter your registered email address and we'll send you a secure password reset link.</p>

        <?php if ($error !== ''): ?>
            <div class="alert-err"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if ($submitted): ?>
            <div class="alert-ok">
                If an account exists for <strong><?= htmlspecialchars($emailValue) ?></strong>, a password reset link has been sent. Please check your inbox (and spam folder).
            </div>
        <?php else: ?>
            <form method="POST" action="forgot_password.php">
                <?= Csrf::input() ?>
                <div class="form-group">
                    <label for="email">Email Address</label>
                    <input type="email" id="email" name="email" class="form-control" required placeholder="you@university.edu" value="<?= htmlspecialchars($emailValue) ?>">
                </div>
                <button type="submit" class="btn-submit">Send Reset Link</button>
            </form>
        <?php endif; ?>

        <a href="login.php" class="back-link">&larr; Back to Sign In</a>
    </div>
</body>
</html>
