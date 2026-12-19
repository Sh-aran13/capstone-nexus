<?php
/**
 * Capstone Nexus - Login Email OTP Verification (verify_login.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Utils\Functions;
use CapstoneNexus\Utils\Mailer;

Auth::init();
if (Auth::check()) {
    header('Location: ' . Auth::role() . '/dashboard.php');
    exit;
}

$pending = $_SESSION['pending_login'] ?? null;
if (!$pending || empty($pending['user_id']) || empty($pending['challenge_id'])) {
    header('Location: login.php');
    exit;
}

$baseUrl = Functions::baseUrl();
$error = '';
$success = '';
$userId = (int)$pending['user_id'];
$challengeId = (int)$pending['challenge_id'];
$cooldownRemaining = max(0, 60 - (time() - (int)($pending['last_sent'] ?? 0)));
$expiresRemaining = max(0, (int)($pending['expires_at'] ?? 0) - time());

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::enforce();
    $action = (string)($_POST['action'] ?? 'verify');

    try {
        $pdo = Database::getConnection();

        if ($action === 'resend') {
            if ($cooldownRemaining > 0) {
                $error = "Please wait {$cooldownRemaining} seconds before requesting a new code.";
            } else {
                $pdo->prepare("
                    UPDATE login_otp_challenges
                    SET invalidated_at = CURRENT_TIMESTAMP
                    WHERE user_id = :uid AND used_at IS NULL AND invalidated_at IS NULL
                ")->execute([':uid' => $userId]);

                $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $ins = $pdo->prepare("
                    INSERT INTO login_otp_challenges (user_id, otp_hash, expires_at)
                    VALUES (:uid, :hash, CURRENT_TIMESTAMP + INTERVAL '5 minutes')
                    RETURNING id
                ");
                $ins->execute([
                    ':uid'  => $userId,
                    ':hash' => password_hash($otp, PASSWORD_DEFAULT),
                ]);
                $newChallengeId = (int)$ins->fetchColumn();

                if (Mailer::sendLoginOtp((string)$pending['email'], (string)$pending['name'], $otp)) {
                    $_SESSION['pending_login']['challenge_id'] = $newChallengeId;
                    $_SESSION['pending_login']['last_sent'] = time();
                    $_SESSION['pending_login']['expires_at'] = time() + 300;
                    $challengeId = $newChallengeId;
                    $cooldownRemaining = 60;
                    $expiresRemaining = 300;
                    $success = 'A new 6-digit verification code has been sent to your email.';
                } else {
                    $error = 'Failed to send verification email. Please try again.';
                }
            }
        } else {
            $otp = trim((string)($_POST['otp'] ?? ''));

            $stmt = $pdo->prepare("
                SELECT id, otp_hash, attempts, max_attempts, expires_at, used_at, invalidated_at
                FROM login_otp_challenges
                WHERE id = :cid AND user_id = :uid
                LIMIT 1
            ");
            $stmt->execute([':cid' => $challengeId, ':uid' => $userId]);
            $challenge = $stmt->fetch();

            if (!$challenge || $challenge['used_at'] !== null || $challenge['invalidated_at'] !== null) {
                $error = 'This verification challenge is no longer valid. Please request a new code.';
            } elseif (strtotime((string)$challenge['expires_at']) < time()) {
                $error = 'Your verification code has expired. Please request a new code.';
            } elseif ((int)$challenge['attempts'] >= (int)$challenge['max_attempts']) {
                $pdo->prepare("UPDATE login_otp_challenges SET invalidated_at = CURRENT_TIMESTAMP WHERE id = :cid")
                    ->execute([':cid' => $challengeId]);
                $error = 'Maximum verification attempts exceeded. Please request a new code.';
            } elseif (!preg_match('/^\d{6}$/', $otp) || !password_verify($otp, (string)$challenge['otp_hash'])) {
                $newAttempts = (int)$challenge['attempts'] + 1;
                if ($newAttempts >= (int)$challenge['max_attempts']) {
                    $pdo->prepare("UPDATE login_otp_challenges SET attempts = :att, invalidated_at = CURRENT_TIMESTAMP WHERE id = :cid")
                        ->execute([':att' => $newAttempts, ':cid' => $challengeId]);
                    $error = 'Incorrect code. Maximum attempts exceeded; please request a new code.';
                } else {
                    $pdo->prepare("UPDATE login_otp_challenges SET attempts = :att WHERE id = :cid")
                        ->execute([':att' => $newAttempts, ':cid' => $challengeId]);
                    $left = (int)$challenge['max_attempts'] - $newAttempts;
                    $error = "Incorrect verification code. {$left} attempt(s) remaining.";
                }
            } else {
                // Valid OTP: mark single-use and complete login
                $pdo->prepare("UPDATE login_otp_challenges SET used_at = CURRENT_TIMESTAMP WHERE id = :cid")
                    ->execute([':cid' => $challengeId]);

                $uStmt = $pdo->prepare("
                    SELECT u.id, u.email, u.full_name, u.status, u.role_id,
                           r.name as role_name, r.display_name as role_display
                    FROM users u
                    JOIN roles r ON u.role_id = r.id
                    WHERE u.id = :uid AND u.status = 'active'
                    LIMIT 1
                ");
                $uStmt->execute([':uid' => $userId]);
                $user = $uStmt->fetch();

                if (!$user) {
                    unset($_SESSION['pending_login']);
                    header('Location: login.php');
                    exit;
                }

                unset($_SESSION['pending_login']);
                Auth::completeLogin($user);
                $role = $user['role_name'];
                header("Location: {$baseUrl}/{$role}/dashboard.php");
                exit;
            }
        }
    } catch (\Throwable $e) {
        error_log('Verify login OTP error: ' . $e->getMessage());
        $error = 'Unable to verify code right now. Please try again.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify Login | Capstone Nexus</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        body { min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f4f4f5; padding: 20px; }
        .auth-card { width: 100%; max-width: 440px; background: #ffffff; border: 1px solid #e4e4e7; border-radius: 16px; padding: 36px; box-shadow: 0 12px 32px rgba(0,0,0,0.06); }
        .auth-card h1 { margin: 0 0 8px; font-size: 1.5rem; color: #18181b; }
        .auth-card p.sub { margin: 0 0 20px; color: #71717a; font-size: 0.92rem; line-height: 1.5; }
        .alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; padding: 12px 14px; border-radius: 10px; font-size: 0.88rem; margin-bottom: 16px; }
        .alert-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 14px; border-radius: 10px; font-size: 0.88rem; margin-bottom: 16px; }
        .otp-input { width: 100%; padding: 14px; border: 1px solid #d4d4d8; border-radius: 10px; font-size: 1.5rem; letter-spacing: 8px; text-align: center; font-family: monospace; font-weight: 700; box-sizing: border-box; margin-bottom: 14px; }
        .timer-row { display: flex; justify-content: space-between; font-size: 0.84rem; color: #52525b; margin-bottom: 18px; }
        .btn-submit { width: 100%; padding: 12px; border: none; border-radius: 10px; background: #0f172a; color: #ffffff; font-weight: 600; font-size: 0.95rem; cursor: pointer; }
        .btn-submit:hover { background: #1e293b; }
        .btn-resend { width: 100%; padding: 10px; border: 1px solid #d4d4d8; border-radius: 10px; background: #ffffff; color: #18181b; font-weight: 600; font-size: 0.88rem; cursor: pointer; margin-top: 10px; }
        .btn-resend:disabled { opacity: 0.55; cursor: not-allowed; }
        .back-link { display: block; text-align: center; margin-top: 18px; font-size: 0.88rem; color: #52525b; text-decoration: none; }
    </style>
</head>
<body>
    <div class="auth-card">
        <h1>Two-Step Verification</h1>
        <p class="sub">Enter the 6-digit verification code sent to <strong><?= htmlspecialchars((string)$pending['email']) ?></strong>.</p>

        <?php if ($error !== ''): ?>
            <div class="alert-err"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
            <div class="alert-ok"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>

        <form method="POST" action="verify_login.php">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="verify">
            <input type="text" name="otp" class="otp-input" maxlength="6" pattern="\d{6}" inputmode="numeric" autocomplete="one-time-code" required placeholder="000000" autofocus>
            <div class="timer-row">
                <span>Code expires in: <strong id="expiryTimer">--:--</strong></span>
                <span id="cooldownText"></span>
            </div>
            <button type="submit" class="btn-submit">Verify &amp; Sign In</button>
        </form>

        <form method="POST" action="verify_login.php">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="resend">
            <button type="submit" id="resendBtn" class="btn-resend" <?= $cooldownRemaining > 0 ? 'disabled' : '' ?>>
                <?= $cooldownRemaining > 0 ? "Resend Code ({$cooldownRemaining}s)" : 'Resend Verification Code' ?>
            </button>
        </form>

        <a href="login.php" class="back-link">&larr; Back to Sign In</a>
    </div>

    <script>
        let expSec = <?= (int)$expiresRemaining ?>;
        let cdSec = <?= (int)$cooldownRemaining ?>;
        const expEl = document.getElementById('expiryTimer');
        const resendBtn = document.getElementById('resendBtn');

        function tick() {
            if (expSec > 0) {
                const m = String(Math.floor(expSec / 60)).padStart(2, '0');
                const s = String(expSec % 60).padStart(2, '0');
                expEl.textContent = m + ':' + s;
                expSec--;
            } else {
                expEl.textContent = 'Expired';
            }
            if (cdSec > 0) {
                resendBtn.disabled = true;
                resendBtn.textContent = 'Resend Code (' + cdSec + 's)';
                cdSec--;
            } else {
                resendBtn.disabled = false;
                resendBtn.textContent = 'Resend Verification Code';
            }
        }
        tick();
        setInterval(tick, 1000);
    </script>
</body>
</html>

