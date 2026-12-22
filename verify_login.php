<?php
/**
 * Capstone Nexus - Login Email OTP Verification (verify_login.php)
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - One real numeric input drives six display boxes, so Android one-time-code
 *   suggestions (Gboard "from email/SMS"), paste, long-press and Backspace all work
 * - Auto-verifies on the 6th digit, 16px input (no zoom-on-focus), 56px buttons
 * - Visible active-box + blinking caret, error shake, live expiry + resend countdown
 * - Safe-area / dynamic viewport aware, keyboard-friendly on short screens
 * - Masked e-mail address on screen; verification logic is unchanged
 *
 * v3: bright institutional background (ivory / sky-blue mesh with soft orange glow and a
 * fine grid), branded header, and a security footer. Effects are static on phones.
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
                // Atomic single-use consumption inside a transaction to prevent race conditions
                $pdo->beginTransaction();
                $consume = $pdo->prepare("
                    UPDATE login_otp_challenges
                    SET used_at = CURRENT_TIMESTAMP
                    WHERE id = :cid
                      AND user_id = :uid
                      AND used_at IS NULL
                      AND invalidated_at IS NULL
                      AND expires_at >= CURRENT_TIMESTAMP
                      AND attempts < max_attempts
                    RETURNING id
                ");
                $consume->execute([':cid' => $challengeId, ':uid' => $userId]);
                if (!$consume->fetchColumn()) {
                    $pdo->rollBack();
                    $error = 'This verification code has already been used or expired.';
                } else {
                    $uStmt = $pdo->prepare("
                        SELECT u.id, u.email, u.full_name, u.status, u.role_id, u.session_version,
                               r.name as role_name, r.display_name as role_display
                        FROM users u
                        JOIN roles r ON u.role_id = r.id
                        WHERE u.id = :uid AND u.status = 'active'
                        LIMIT 1
                    ");
                    $uStmt->execute([':uid' => $userId]);
                    $user = $uStmt->fetch();
                    $pdo->commit();

                    if (!$user) {
                        unset($_SESSION['pending_login']);
                        header('Location: login.php');
                        exit;
                    }

                    unset($_SESSION['pending_login']);
                    require_once __DIR__ . '/includes/mfa.php';
                    if (\CapstoneNexus\Security\Mfa::isEnabled($pdo, $userId)) {
                        $_SESSION['pending_mfa'] = [
                            'user'       => $user,
                            'expires_at' => time() + 300,
                        ];
                        header("Location: {$baseUrl}/account/mfa_verify.php");
                        exit;
                    }
                    Auth::completeLogin($user);
                    $role = $user['role_name'];
                    header("Location: {$baseUrl}/{$role}/dashboard.php");
                    exit;
                }
            }
        }
    } catch (\Throwable $e) {
        error_log('Verify login OTP error: ' . $e->getMessage());
        $error = 'Unable to verify code right now. Please try again.';
    }
}

// Display helpers
$maskEmail = static function (string $email): string {
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2 || $parts[0] === '') {
        return $email;
    }
    $local = $parts[0];
    $len = mb_strlen($local);
    $visible = mb_substr($local, 0, min(2, $len));
    return $visible . str_repeat('•', max(2, $len - 2)) . '@' . $parts[1];
};
$maskedEmail = $maskEmail((string)$pending['email']);
$hasError = $error !== '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#f0f9ff">
    <title>Two-Step Verification | Capstone Nexus</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; text-size-adjust: 100%; }
        body {
            min-height: 100vh;
            min-height: 100dvh;
            margin: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, #fff7ed 0%, #f0f9ff 46%, #dbeafe 100%);
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            padding: max(20px, env(safe-area-inset-top)) max(16px, env(safe-area-inset-right)) max(20px, env(safe-area-inset-bottom)) max(16px, env(safe-area-inset-left));
            color: #0f172a;
            -webkit-tap-highlight-color: transparent;
            position: relative;
            overflow-x: hidden;
        }

        /* ---------- Background: bright institutional mesh ---------- */
        .bg-canvas { position: fixed; inset: 0; z-index: 0; overflow: hidden; pointer-events: none; }
        .bg-blob { position: absolute; border-radius: 50%; filter: blur(80px); will-change: transform; animation: floatBlob 18s ease-in-out infinite alternate; }
        .bg-blob.b1 { top: -18vmax; right: -12vmax; width: 52vmax; height: 52vmax; background: radial-gradient(circle, rgba(251, 146, 60, 0.5), rgba(251, 146, 60, 0) 68%); }
        .bg-blob.b2 { bottom: -22vmax; left: -14vmax; width: 56vmax; height: 56vmax; background: radial-gradient(circle, rgba(56, 189, 248, 0.5), rgba(56, 189, 248, 0) 68%); animation-duration: 22s; animation-delay: -6s; }
        .bg-blob.b3 { top: 32%; left: 38%; width: 36vmax; height: 36vmax; background: radial-gradient(circle, rgba(129, 140, 248, 0.28), rgba(129, 140, 248, 0) 68%); animation-duration: 26s; animation-delay: -11s; }
        .bg-grid {
            position: absolute; inset: 0;
            background-image:
                linear-gradient(rgba(234, 88, 12, 0.07) 1px, transparent 1px),
                linear-gradient(90deg, rgba(14, 116, 144, 0.07) 1px, transparent 1px);
            background-size: 44px 44px;
            -webkit-mask-image: radial-gradient(ellipse at center, #000 20%, transparent 78%);
            mask-image: radial-gradient(ellipse at center, #000 20%, transparent 78%);
        }
        .bg-ring {
            position: absolute; border-radius: 50%; border: 1.5px solid rgba(234, 88, 12, 0.14);
        }
        .bg-ring.r1 { width: 46vmax; height: 46vmax; top: -16vmax; left: -14vmax; }
        .bg-ring.r2 { width: 30vmax; height: 30vmax; bottom: -10vmax; right: -8vmax; border-color: rgba(14, 165, 233, 0.2); }
        @keyframes floatBlob { 0% { transform: translate(0, 0) scale(1); } 100% { transform: translate(3vmax, -2.5vmax) scale(1.08); } }

        /* ---------- Layout ---------- */
        .verify-wrap { position: relative; z-index: 1; width: 100%; max-width: 440px; display: flex; flex-direction: column; align-items: stretch; }

        .brand { display: flex; align-items: center; justify-content: center; gap: 12px; margin-bottom: 18px; }
        .brand-mark {
            width: 44px; height: 44px; border-radius: 14px; flex-shrink: 0;
            display: flex; align-items: center; justify-content: center; color: #fff;
            background: linear-gradient(135deg, #fb923c 0%, #ea580c 55%, #c2410c 100%);
            box-shadow: 0 10px 24px rgba(234, 88, 12, 0.35), inset 0 1px 0 rgba(255, 255, 255, 0.35);
        }
        .brand-text { line-height: 1.15; }
        .brand-name { display: block; font-size: 1.2rem; font-weight: 800; letter-spacing: -0.02em; color: #0f172a; }
        .brand-tag { display: block; margin-top: 2px; font-size: 0.7rem; font-weight: 700; letter-spacing: 0.1em; text-transform: uppercase; color: #64748b; }

        .verify-card {
            position: relative;
            width: 100%;
            background: rgba(255, 255, 255, 0.94);
            -webkit-backdrop-filter: blur(18px); backdrop-filter: blur(18px);
            border-radius: 24px;
            overflow: hidden;
            box-shadow: 0 30px 70px -18px rgba(14, 116, 144, 0.28), 0 12px 28px -10px rgba(234, 88, 12, 0.12), 0 0 0 1px rgba(186, 230, 253, 0.8);
            animation: cardIn 0.45s cubic-bezier(0.16, 1, 0.3, 1);
        }
        @keyframes cardIn { from { opacity: 0; transform: translateY(18px) scale(0.98); } to { opacity: 1; transform: none; } }
        .verify-accent { height: 5px; background: linear-gradient(90deg, #f97316, #38bdf8, #6366f1); }
        .verify-body { padding: 32px 30px 26px; }

        .verify-step {
            display: block; width: max-content; margin: 0 auto 16px; padding: 5px 12px; border-radius: 100px;
            font-size: 0.7rem; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase;
            color: #c2410c; background: #fff7ed; border: 1px solid #fed7aa;
        }
        .verify-icon {
            width: 60px; height: 60px; border-radius: 18px; margin: 0 auto 18px;
            background: linear-gradient(135deg, #fff7ed, #ffedd5); border: 1px solid #fed7aa; color: #ea580c;
            display: flex; align-items: center; justify-content: center;
            box-shadow: 0 10px 24px rgba(234, 88, 12, 0.16);
        }
        .verify-title {
            margin: 0 0 8px; font-size: clamp(1.35rem, 6vw, 1.6rem); font-weight: 800; text-align: center;
            color: #0f172a; letter-spacing: -0.02em; line-height: 1.25;
        }
        .verify-sub { margin: 0 0 24px; text-align: center; font-size: 0.92rem; line-height: 1.6; color: #64748b; }
        .verify-sub strong { color: #0f172a; word-break: break-all; }

        .alert-err, .alert-ok {
            display: flex; align-items: flex-start; gap: 10px; text-align: left;
            padding: 12px 14px; border-radius: 12px; font-size: 0.86rem; line-height: 1.5; font-weight: 600; margin-bottom: 18px;
        }
        .alert-err svg, .alert-ok svg { flex-shrink: 0; margin-top: 1px; }
        .alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; }
        .alert-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }

        /* ---------- OTP field: one real input over six display boxes ---------- */
        .otp-field { position: relative; margin-bottom: 16px; }
        .otp-boxes { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: clamp(6px, 2.3vw, 10px); }
        .otp-box {
            position: relative; display: flex; align-items: center; justify-content: center;
            aspect-ratio: 1 / 1.18; min-height: 54px;
            border: 2px solid #dbeafe; border-radius: 14px; background: #f8fafc;
            font-family: 'SFMono-Regular', ui-monospace, Menlo, Consolas, 'Courier New', monospace;
            font-size: clamp(1.4rem, 7vw, 1.8rem); font-weight: 800; color: #0f172a;
            transition: border-color 0.15s ease, box-shadow 0.15s ease, background 0.15s ease, transform 0.15s ease;
            user-select: none; -webkit-user-select: none;
        }
        .otp-box.filled { background: #fff; border-color: #bae6fd; animation: pop 0.18s ease; }
        .otp-box.active { border-color: #f97316; background: #fff; box-shadow: 0 0 0 4px rgba(249, 115, 22, 0.16); transform: translateY(-1px); }
        .otp-box.active:not(.filled)::after {
            content: ''; width: 2px; height: 46%; background: #f97316; border-radius: 2px; animation: blink 1s steps(1) infinite;
        }
        .otp-field.has-error .otp-box { border-color: #fca5a5; background: #fff7f7; }
        .otp-field.has-error.shake .otp-boxes { animation: shake 0.45s ease; }
        @keyframes blink { 50% { opacity: 0; } }
        @keyframes pop { 0% { transform: scale(0.92); } 100% { transform: scale(1); } }
        @keyframes shake { 0%, 100% { transform: translateX(0); } 20% { transform: translateX(-7px); } 40% { transform: translateX(7px); } 60% { transform: translateX(-5px); } 80% { transform: translateX(5px); } }

        .otp-input {
            position: absolute; inset: 0; width: 100%; height: 100%; margin: 0; padding: 0; border: 0; outline: none;
            background: transparent; color: transparent; caret-color: transparent; opacity: 0;
            font-size: 16px; /* prevents Android/iOS zoom on focus */
            letter-spacing: 1em; cursor: pointer;
        }

        .timer-row {
            display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px 12px;
            font-size: 0.82rem; color: #64748b; margin-bottom: 20px;
        }
        .timer-pill {
            background: #f0f9ff; border: 1px solid #bae6fd; padding: 6px 12px; border-radius: 999px; font-weight: 700; color: #0f172a;
            font-variant-numeric: tabular-nums;
        }
        .timer-pill.expired { background: #fef2f2; border-color: #fecaca; color: #b91c1c; }

        .btn-submit {
            display: flex; align-items: center; justify-content: center; gap: 10px;
            width: 100%; min-height: 56px; padding: 0 16px; border: none; border-radius: 14px;
            background: linear-gradient(135deg, #f97316 0%, #ea580c 55%, #c2410c 100%); color: #ffffff; font-family: inherit;
            font-weight: 700; font-size: 1rem; cursor: pointer;
            box-shadow: 0 12px 26px rgba(234, 88, 12, 0.38);
            transition: transform 0.15s ease, box-shadow 0.15s ease, opacity 0.15s ease; touch-action: manipulation;
        }
        .btn-submit:active:not(:disabled) { transform: scale(0.98); }
        .btn-submit:disabled { opacity: 0.55; cursor: not-allowed; box-shadow: none; }
        .btn-submit .spin { display: none; width: 18px; height: 18px; border: 2.5px solid rgba(255, 255, 255, 0.4); border-top-color: #fff; border-radius: 50%; animation: spin 0.7s linear infinite; }
        .btn-submit.loading .spin { display: inline-block; }
        @keyframes spin { to { transform: rotate(360deg); } }

        .btn-resend {
            width: 100%; min-height: 52px; padding: 0 16px; margin-top: 12px;
            border: 1.5px solid #bae6fd; border-radius: 14px; background: #ffffff; color: #0369a1; font-family: inherit;
            font-weight: 700; font-size: 0.92rem; cursor: pointer; touch-action: manipulation;
            transition: background 0.15s ease, border-color 0.15s ease, transform 0.15s ease;
        }
        .btn-resend:active:not(:disabled) { transform: scale(0.98); }
        .btn-resend:disabled { opacity: 0.55; cursor: not-allowed; color: #64748b; border-color: #e2e8f0; }
        .btn-submit:focus-visible, .btn-resend:focus-visible, .back-link:focus-visible { outline: 3px solid rgba(249, 115, 22, 0.55); outline-offset: 2px; }

        .back-link {
            display: flex; align-items: center; justify-content: center; min-height: 48px; margin-top: 12px;
            font-size: 0.9rem; color: #64748b; text-decoration: none; font-weight: 600; border-radius: 12px;
        }

        .secure-note {
            display: flex; align-items: center; justify-content: center; gap: 8px; margin: 18px 8px 0;
            font-size: 0.78rem; font-weight: 600; line-height: 1.4; color: #64748b; text-align: center;
        }
        .secure-note svg { flex-shrink: 0; color: #059669; }

        @media (hover: hover) {
            .btn-submit:hover:not(:disabled) { transform: translateY(-1px); box-shadow: 0 16px 32px rgba(234, 88, 12, 0.48); }
            .btn-resend:hover:not(:disabled) { background: #f0f9ff; border-color: #7dd3fc; }
            .back-link:hover { color: #ea580c; }
        }

        /* ---------- Phones: calmer, cheaper background ---------- */
        @media (max-width: 720px) {
            .bg-blob { animation: none; filter: blur(60px); }
            .bg-grid { background-size: 34px 34px; }
            .verify-card { -webkit-backdrop-filter: none; backdrop-filter: none; background: #ffffff; }
        }
        @media (max-width: 480px) {
            body { padding-left: 12px; padding-right: 12px; }
            .brand { margin-bottom: 14px; }
            .brand-mark { width: 40px; height: 40px; border-radius: 12px; }
            .brand-name { font-size: 1.1rem; }
            .verify-card { border-radius: 22px; }
            .verify-body { padding: 26px 18px 20px; }
            .verify-icon { width: 54px; height: 54px; margin-bottom: 14px; }
            .verify-sub { margin-bottom: 20px; font-size: 0.88rem; }
        }
        /* Short screens / on-screen keyboard open: keep the card reachable from the top */
        @media (max-height: 640px) {
            body { align-items: flex-start; }
            .verify-icon, .verify-step, .brand-tag, .secure-note { display: none; }
            .brand { margin-bottom: 10px; }
            .verify-body { padding-top: 22px; }
        }
        @media (max-width: 340px) {
            .otp-box { min-height: 48px; border-radius: 11px; }
        }
        @media (prefers-reduced-motion: reduce) {
            .verify-card, .otp-box, .otp-field.has-error.shake .otp-boxes, .btn-submit .spin, .bg-blob { animation: none; }
            .otp-box.active:not(.filled)::after { animation: none; }
        }
    </style>
    <noscript>
        <style>
            /* Without JavaScript, show the real input instead of the decorative boxes */
            .otp-boxes { display: none; }
            .otp-input { position: static; opacity: 1; color: #0f172a; caret-color: auto; height: 58px; padding: 0 14px; text-align: center; letter-spacing: 0.5em; border: 2px solid #bae6fd; border-radius: 14px; background: #f8fafc; font-weight: 800; }
        </style>
    </noscript>
</head>
<body>
    <!-- Background -->
    <div class="bg-canvas" aria-hidden="true">
        <div class="bg-grid"></div>
        <div class="bg-ring r1"></div>
        <div class="bg-ring r2"></div>
        <div class="bg-blob b1"></div>
        <div class="bg-blob b2"></div>
        <div class="bg-blob b3"></div>
    </div>

    <div class="verify-wrap">
        <!-- Brand -->
        <div class="brand">
            <div class="brand-mark" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M22 10L12 5 2 10l10 5 10-5z"></path>
                    <path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path>
                </svg>
            </div>
            <div class="brand-text">
                <span class="brand-name">Capstone Nexus</span>
                <span class="brand-tag">Project Management Portal</span>
            </div>
        </div>

        <main class="verify-card">
            <div class="verify-accent"></div>
            <div class="verify-body">
                <span class="verify-step">Step 2 of 2</span>
                <div class="verify-icon" aria-hidden="true">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                        <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                    </svg>
                </div>
                <h1 class="verify-title">Two-Step Verification</h1>
                <p class="verify-sub">Enter the 6-digit code sent to<br><strong><?= htmlspecialchars($maskedEmail) ?></strong></p>

                <?php if ($error !== ''): ?>
                    <div class="alert-err" role="alert">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                        <span><?= htmlspecialchars($error) ?></span>
                    </div>
                <?php endif; ?>
                <?php if ($success !== ''): ?>
                    <div class="alert-ok" role="status">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"></polyline></svg>
                        <span><?= htmlspecialchars($success) ?></span>
                    </div>
                <?php endif; ?>

                <form id="otpForm" method="POST" action="verify_login.php" autocomplete="off">
                    <?= Csrf::input() ?>
                    <input type="hidden" name="action" value="verify">

                    <div class="otp-field <?= $hasError ? 'has-error shake' : '' ?>" id="otpField">
                        <div class="otp-boxes" id="otpBoxes" aria-hidden="true">
                            <?php for ($i = 0; $i < 6; $i++): ?><div class="otp-box"></div><?php endfor; ?>
                        </div>
                        <input type="text" id="otpInput" name="otp" class="otp-input"
                               inputmode="numeric" pattern="\d{6}" maxlength="6" minlength="6"
                               autocomplete="one-time-code" autocapitalize="off" autocorrect="off" spellcheck="false"
                               enterkeyhint="done" aria-label="6-digit verification code" required autofocus>
                    </div>

                    <div class="timer-row">
                        <span class="timer-pill" id="timerPill">Expires in <span id="expiryTimer">--:--</span></span>
                    </div>

                    <button type="submit" id="verifyBtn" class="btn-submit">
                        <span class="spin" aria-hidden="true"></span>
                        <span id="verifyLabel">Verify &amp; Sign In</span>
                    </button>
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
        </main>

        <div class="secure-note">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path><polyline points="9 12 11 14 15 10"></polyline></svg>
            <span>Protected by email two-step verification</span>
        </div>
    </div>

    <script>
        (function () {
            var form = document.getElementById('otpForm');
            var input = document.getElementById('otpInput');
            var field = document.getElementById('otpField');
            var boxes = Array.prototype.slice.call(document.querySelectorAll('.otp-box'));
            var verifyBtn = document.getElementById('verifyBtn');
            var verifyLabel = document.getElementById('verifyLabel');
            var submitting = false;
            var expired = false;

            function render() {
                var val = input.value;
                var focused = document.activeElement === input;
                var activeIdx = Math.min(val.length, boxes.length - 1);
                boxes.forEach(function (box, i) {
                    var ch = val.charAt(i);
                    box.textContent = ch;
                    box.classList.toggle('filled', ch !== '');
                    box.classList.toggle('active', focused && i === activeIdx);
                });
            }

            function sanitize() {
                var clean = input.value.replace(/\D/g, '').slice(0, 6);
                if (clean !== input.value) input.value = clean;
            }

            function keepCaretAtEnd() {
                var n = input.value.length;
                try { input.setSelectionRange(n, n); } catch (e) {}
            }

            function maybeSubmit() {
                if (input.value.length === 6 && !submitting && !expired) {
                    submitting = true;
                    input.readOnly = true;
                    verifyBtn.disabled = true;
                    verifyBtn.classList.add('loading');
                    verifyLabel.textContent = 'Verifying...';
                    // brief pause so the 6th digit is visible before the page navigates
                    setTimeout(function () { form.submit(); }, 140);
                }
            }

            input.addEventListener('input', function () {
                field.classList.remove('has-error', 'shake');
                sanitize();
                keepCaretAtEnd();
                render();
                maybeSubmit();
            });
            input.addEventListener('focus', function () { keepCaretAtEnd(); render(); });
            input.addEventListener('blur', render);
            input.addEventListener('click', keepCaretAtEnd);
            input.addEventListener('select', keepCaretAtEnd);
            input.addEventListener('keyup', keepCaretAtEnd);

            // Tapping anywhere on the boxes focuses the real input (opens the numeric keypad)
            field.addEventListener('click', function () { input.focus(); });

            form.addEventListener('submit', function (e) {
                sanitize();
                if (input.value.length !== 6) {
                    e.preventDefault();
                    field.classList.add('has-error', 'shake');
                    input.focus();
                    return;
                }
                if (!submitting) {
                    submitting = true;
                    verifyBtn.disabled = true;
                    verifyBtn.classList.add('loading');
                    verifyLabel.textContent = 'Verifying...';
                }
            });

            // Restore interactivity when returning via the browser back button (bfcache)
            window.addEventListener('pageshow', function (e) {
                if (e.persisted) {
                    submitting = false;
                    input.readOnly = false;
                    input.value = '';
                    verifyBtn.disabled = expired;
                    verifyBtn.classList.remove('loading');
                    verifyLabel.textContent = 'Verify & Sign In';
                    render();
                }
            });

            render();

            /* ---------- Countdown timers ---------- */
            var expSec = <?= (int)$expiresRemaining ?>;
            var cdSec = <?= (int)$cooldownRemaining ?>;
            var expEl = document.getElementById('expiryTimer');
            var pill = document.getElementById('timerPill');
            var resendBtn = document.getElementById('resendBtn');

            function tick() {
                if (expSec > 0) {
                    var m = String(Math.floor(expSec / 60)).padStart(2, '0');
                    var s = String(expSec % 60).padStart(2, '0');
                    pill.firstChild.textContent = 'Expires in ';
                    expEl.textContent = m + ':' + s;
                    pill.classList.remove('expired');
                    expSec--;
                } else {
                    pill.firstChild.textContent = '';
                    expEl.textContent = 'Code expired';
                    pill.classList.add('expired');
                    if (!expired) {
                        expired = true;
                        if (!submitting) verifyBtn.disabled = true;
                    }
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
        })();
    </script>
</body>
</html>
