<?php
/**
 * Capstone Nexus - Secure Password Reset (reset_password.php)
 * Validates SHA-256 token hash from PostgreSQL, updates password in a transaction,
 * marks token used, and invalidates outstanding reset tokens & login OTPs.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Bright institutional background + branded header (matches the other sign-in pages)
 * - Show/hide password toggles (48px targets), live strength meter, requirement checklist,
 *   live "passwords match" feedback, 16px inputs (no zoom-on-focus), 56px submit button
 * - Clear invalid / expired link state, loading state, safe-area / dynamic viewport aware
 * - Hardening: no-store + no-referrer headers so the reset token is not cached or leaked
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

// The URL carries a secret token: never cache the page and never send it as a Referer
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');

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
    } elseif (strlen($newPassword) > 72) {
        // bcrypt only uses the first 72 bytes; reject longer input instead of silently truncating it
        $error = 'Password must be 72 characters or fewer.';
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'Passwords do not match.';
    } else {
        try {
            $pdo = Database::getConnection();
            $pdo->beginTransaction();

            $uid = (int)$tokenRecord['user_id'];
            $tid = (int)$tokenRecord['id'];

            $pdo->prepare('UPDATE users SET password_hash = :hash, session_version = session_version + 1, updated_at = CURRENT_TIMESTAMP WHERE id = :uid')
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
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#f0f9ff">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>Set New Password | Capstone Nexus</title>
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
        .bg-ring { position: absolute; border-radius: 50%; border: 1.5px solid rgba(234, 88, 12, 0.14); }
        .bg-ring.r1 { width: 46vmax; height: 46vmax; top: -16vmax; left: -14vmax; }
        .bg-ring.r2 { width: 30vmax; height: 30vmax; bottom: -10vmax; right: -8vmax; border-color: rgba(14, 165, 233, 0.2); }
        @keyframes floatBlob { 0% { transform: translate(0, 0) scale(1); } 100% { transform: translate(3vmax, -2.5vmax) scale(1.08); } }

        /* ---------- Layout ---------- */
        .auth-wrap { position: relative; z-index: 1; width: 100%; max-width: 440px; display: flex; flex-direction: column; align-items: stretch; }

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

        .auth-card {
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
        .auth-accent { height: 5px; background: linear-gradient(90deg, #f97316, #38bdf8, #6366f1); }
        .auth-body { padding: 32px 30px 26px; }

        .auth-icon {
            width: 60px; height: 60px; border-radius: 18px; margin: 0 auto 18px;
            background: linear-gradient(135deg, #fff7ed, #ffedd5); border: 1px solid #fed7aa; color: #ea580c;
            display: flex; align-items: center; justify-content: center;
            box-shadow: 0 10px 24px rgba(234, 88, 12, 0.16);
        }
        .auth-icon.bad { background: linear-gradient(135deg, #fef2f2, #fee2e2); border-color: #fecaca; color: #dc2626; box-shadow: 0 10px 24px rgba(220, 38, 38, 0.16); }
        .auth-title {
            margin: 0 0 8px; font-size: clamp(1.35rem, 6vw, 1.6rem); font-weight: 800; text-align: center;
            color: #0f172a; letter-spacing: -0.02em; line-height: 1.25;
        }
        .auth-sub { margin: 0 0 22px; text-align: center; font-size: 0.92rem; line-height: 1.6; color: #64748b; }

        .alert-err {
            display: flex; align-items: flex-start; gap: 10px; text-align: left;
            padding: 12px 14px; border-radius: 12px; font-size: 0.86rem; line-height: 1.5; font-weight: 600; margin-bottom: 18px;
            background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c;
        }
        .alert-err svg { flex-shrink: 0; margin-top: 1px; }

        /* ---------- Form ---------- */
        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; font-size: 0.86rem; font-weight: 700; color: #0f172a; margin-bottom: 8px; }
        .input-wrap { position: relative; }
        .input-wrap > svg.lead { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #94a3b8; pointer-events: none; transition: color 0.15s ease; }
        .form-control {
            display: block; width: 100%; min-height: 54px; padding: 0 58px 0 46px;
            font-family: inherit; font-size: 16px; /* prevents Android zoom on focus */
            color: #0f172a; background: #f8fafc;
            border: 2px solid #dbeafe; border-radius: 14px;
            -webkit-appearance: none; appearance: none;
            transition: border-color 0.15s ease, box-shadow 0.15s ease, background 0.15s ease;
        }
        .form-control::placeholder { color: #94a3b8; }
        .form-control:focus { outline: none; background: #fff; border-color: #f97316; box-shadow: 0 0 0 4px rgba(249, 115, 22, 0.16); }
        .input-wrap:focus-within > svg.lead { color: #ea580c; }
        .form-control.invalid { border-color: #fca5a5; background: #fff7f7; }
        .form-control.valid { border-color: #6ee7b7; }
        .form-control::-ms-reveal, .form-control::-ms-clear { display: none; }

        .toggle-pw {
            position: absolute; right: 5px; top: 50%; transform: translateY(-50%);
            width: 46px; height: 46px; border: none; border-radius: 12px; background: transparent; color: #64748b;
            display: flex; align-items: center; justify-content: center; cursor: pointer; touch-action: manipulation;
        }
        .toggle-pw:active { background: #f1f5f9; }
        .toggle-pw .eye-off { display: none; }
        .toggle-pw[aria-pressed="true"] .eye-on { display: none; }
        .toggle-pw[aria-pressed="true"] .eye-off { display: block; }
        .toggle-pw[aria-pressed="true"] { color: #ea580c; }

        /* Strength meter */
        .meter { margin: 10px 2px 0; }
        .meter-bars { display: grid; grid-template-columns: repeat(4, 1fr); gap: 6px; }
        .meter-bars span { height: 6px; border-radius: 100px; background: #e2e8f0; transition: background 0.2s ease; }
        .meter[data-level="1"] .meter-bars span:nth-child(-n+1) { background: #ef4444; }
        .meter[data-level="2"] .meter-bars span:nth-child(-n+2) { background: #f59e0b; }
        .meter[data-level="3"] .meter-bars span:nth-child(-n+3) { background: #84cc16; }
        .meter[data-level="4"] .meter-bars span:nth-child(-n+4) { background: #10b981; }
        .meter-label { display: flex; justify-content: space-between; margin-top: 6px; font-size: 0.76rem; font-weight: 700; color: #64748b; }
        .meter-label b { color: #0f172a; }

        /* Requirements */
        .reqs { list-style: none; margin: 14px 0 4px; padding: 12px 14px; border-radius: 14px; background: #f8fafc; border: 1px solid #e2e8f0; display: grid; grid-template-columns: 1fr 1fr; gap: 8px 12px; }
        .reqs li { display: flex; align-items: center; gap: 8px; font-size: 0.78rem; font-weight: 600; line-height: 1.3; color: #64748b; }
        .reqs li.main { grid-column: 1 / -1; color: #0f172a; }
        .reqs .tick { flex-shrink: 0; width: 18px; height: 18px; border-radius: 50%; border: 2px solid #cbd5e1; display: flex; align-items: center; justify-content: center; color: transparent; transition: all 0.15s ease; }
        .reqs li.ok { color: #047857; }
        .reqs li.ok .tick { background: #10b981; border-color: #10b981; color: #fff; }

        .match-msg { display: none; align-items: center; gap: 7px; margin: 8px 2px 0; font-size: 0.8rem; font-weight: 700; line-height: 1.4; }
        .match-msg.show { display: flex; }
        .match-msg.good { color: #047857; }
        .match-msg.bad { color: #b91c1c; }

        .btn-submit {
            display: flex; align-items: center; justify-content: center; gap: 10px;
            width: 100%; min-height: 56px; padding: 0 16px; margin-top: 20px; border: none; border-radius: 14px;
            background: linear-gradient(135deg, #f97316 0%, #ea580c 55%, #c2410c 100%); color: #ffffff; font-family: inherit;
            font-weight: 700; font-size: 1rem; cursor: pointer; text-decoration: none;
            box-shadow: 0 12px 26px rgba(234, 88, 12, 0.38);
            transition: transform 0.15s ease, box-shadow 0.15s ease, opacity 0.15s ease; touch-action: manipulation;
        }
        .btn-submit.first { margin-top: 0; }
        .btn-submit:active:not(:disabled) { transform: scale(0.98); }
        .btn-submit:disabled { opacity: 0.6; cursor: progress; box-shadow: none; }
        .btn-submit .spin { display: none; width: 18px; height: 18px; border: 2.5px solid rgba(255, 255, 255, 0.4); border-top-color: #fff; border-radius: 50%; animation: spin 0.7s linear infinite; }
        .btn-submit.loading .spin { display: inline-block; }
        @keyframes spin { to { transform: rotate(360deg); } }
        .btn-submit:focus-visible, .back-link:focus-visible, .toggle-pw:focus-visible { outline: 3px solid rgba(249, 115, 22, 0.55); outline-offset: 2px; }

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
            .toggle-pw:hover { background: #f1f5f9; }
            .back-link:hover { color: #ea580c; }
        }

        /* ---------- Phones: calmer, cheaper background ---------- */
        @media (max-width: 720px) {
            .bg-blob { animation: none; filter: blur(60px); }
            .bg-grid { background-size: 34px 34px; }
            .auth-card { -webkit-backdrop-filter: none; backdrop-filter: none; background: #ffffff; }
        }
        @media (max-width: 480px) {
            body { padding-left: 12px; padding-right: 12px; }
            .brand { margin-bottom: 14px; }
            .brand-mark { width: 40px; height: 40px; border-radius: 12px; }
            .brand-name { font-size: 1.1rem; }
            .auth-card { border-radius: 22px; }
            .auth-body { padding: 26px 18px 20px; }
            .auth-icon { width: 54px; height: 54px; margin-bottom: 14px; }
            .auth-sub { margin-bottom: 18px; font-size: 0.88rem; }
        }
        @media (max-width: 340px) {
            .reqs { grid-template-columns: 1fr; }
        }
        /* Short screens / on-screen keyboard open: keep the form reachable from the top */
        @media (max-height: 700px) {
            body { align-items: flex-start; }
            .auth-icon, .brand-tag, .secure-note { display: none; }
            .brand { margin-bottom: 10px; }
            .auth-body { padding-top: 22px; }
        }
        @media (prefers-reduced-motion: reduce) {
            .auth-card, .btn-submit .spin, .bg-blob { animation: none; }
            .meter-bars span, .reqs .tick { transition: none; }
        }
    </style>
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

    <div class="auth-wrap">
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

        <main class="auth-card">
            <div class="auth-accent"></div>
            <div class="auth-body">

                <?php if (!$tokenValid): ?>
                    <!-- Invalid / expired / used link -->
                    <div class="auth-icon bad" aria-hidden="true">
                        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"></circle>
                            <line x1="15" y1="9" x2="9" y2="15"></line>
                            <line x1="9" y1="9" x2="15" y2="15"></line>
                        </svg>
                    </div>
                    <h1 class="auth-title">Link Not Valid</h1>
                    <p class="auth-sub">This password reset link is invalid, expired, or has already been used. Reset links work once and expire after 15 minutes.</p>

                    <a href="forgot_password.php" class="btn-submit first">Request a New Reset Link</a>
                    <a href="login.php" class="back-link">&larr; Back to Sign In</a>

                <?php else: ?>
                    <div class="auth-icon" aria-hidden="true">
                        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                            <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                        </svg>
                    </div>
                    <h1 class="auth-title">Set New Password</h1>
                    <p class="auth-sub">Choose a strong new password for your account (at least 8 characters).</p>

                    <?php if ($error !== ''): ?>
                        <div class="alert-err" role="alert" id="serverError">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                            <span><?= htmlspecialchars($error) ?></span>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="reset_password.php" id="resetForm" novalidate>
                        <?= Csrf::input() ?>
                        <input type="hidden" name="token" value="<?= htmlspecialchars($rawToken) ?>">

                        <div class="form-group">
                            <label for="password">New Password</label>
                            <div class="input-wrap">
                                <svg class="lead" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                                <input type="password" id="password" name="password" class="form-control" minlength="8" maxlength="72" required
                                       placeholder="At least 8 characters" autocomplete="new-password" autocapitalize="none" autocorrect="off" spellcheck="false" enterkeyhint="next">
                                <button type="button" class="toggle-pw" data-target="password" aria-label="Show password" aria-pressed="false">
                                    <svg class="eye-on" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                    <svg class="eye-off" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                                </button>
                            </div>

                            <div class="meter" id="meter" data-level="0" aria-live="polite">
                                <div class="meter-bars"><span></span><span></span><span></span><span></span></div>
                                <div class="meter-label"><span>Password strength</span><b id="meterText">&mdash;</b></div>
                            </div>

                            <ul class="reqs" id="reqs">
                                <li class="main" data-req="len"><span class="tick" aria-hidden="true"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg></span>At least 8 characters (required)</li>
                                <li data-req="case"><span class="tick" aria-hidden="true"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg></span>Upper &amp; lower case</li>
                                <li data-req="num"><span class="tick" aria-hidden="true"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg></span>A number</li>
                                <li data-req="sym"><span class="tick" aria-hidden="true"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg></span>A symbol (!@#&hellip;)</li>
                            </ul>
                        </div>

                        <div class="form-group">
                            <label for="confirm_password">Confirm New Password</label>
                            <div class="input-wrap">
                                <svg class="lead" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>
                                <input type="password" id="confirm_password" name="confirm_password" class="form-control" minlength="8" maxlength="72" required
                                       placeholder="Re-enter your password" autocomplete="new-password" autocapitalize="none" autocorrect="off" spellcheck="false" enterkeyhint="done">
                                <button type="button" class="toggle-pw" data-target="confirm_password" aria-label="Show password" aria-pressed="false">
                                    <svg class="eye-on" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                    <svg class="eye-off" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                                </button>
                            </div>
                            <div class="match-msg" id="matchMsg" aria-live="polite"></div>
                        </div>

                        <button type="submit" class="btn-submit" id="updateBtn">
                            <span class="spin" aria-hidden="true"></span>
                            <span id="updateLabel">Update Password</span>
                        </button>
                    </form>

                    <a href="login.php" class="back-link">&larr; Back to Sign In</a>
                <?php endif; ?>
            </div>
        </main>

        <div class="secure-note">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path><polyline points="9 12 11 14 15 10"></polyline></svg>
            <span>Your password is encrypted and never stored in plain text</span>
        </div>
    </div>

    <?php if ($tokenValid): ?>
    <script>
        (function () {
            var form = document.getElementById('resetForm');
            var pw = document.getElementById('password');
            var cf = document.getElementById('confirm_password');
            var meter = document.getElementById('meter');
            var meterText = document.getElementById('meterText');
            var reqs = document.getElementById('reqs');
            var matchMsg = document.getElementById('matchMsg');
            var btn = document.getElementById('updateBtn');
            var label = document.getElementById('updateLabel');
            var busy = false;

            var CHECK = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"></polyline></svg>';
            var CROSS = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>';

            /* Show / hide password toggles */
            document.querySelectorAll('.toggle-pw').forEach(function (b) {
                b.addEventListener('click', function () {
                    var input = document.getElementById(b.getAttribute('data-target'));
                    var show = input.type === 'password';
                    input.type = show ? 'text' : 'password';
                    b.setAttribute('aria-pressed', show ? 'true' : 'false');
                    b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                    input.focus();
                });
            });

            function setReq(name, ok) {
                var li = reqs.querySelector('[data-req="' + name + '"]');
                if (li) li.classList.toggle('ok', ok);
            }

            function evaluate() {
                var v = pw.value;
                var hasLen = v.length >= 8;
                var hasCase = /[a-z]/.test(v) && /[A-Z]/.test(v);
                var hasNum = /\d/.test(v);
                var hasSym = /[^A-Za-z0-9]/.test(v);
                setReq('len', hasLen); setReq('case', hasCase); setReq('num', hasNum); setReq('sym', hasSym);

                var level = 0;
                if (v.length > 0) {
                    var score = (hasLen ? 1 : 0) + (hasCase ? 1 : 0) + (hasNum ? 1 : 0) + (hasSym ? 1 : 0);
                    if (v.length >= 12 && score >= 3) score = 4;
                    level = hasLen ? Math.max(1, Math.min(4, score)) : 1;
                }
                meter.setAttribute('data-level', String(level));
                meterText.textContent = ['\u2014', 'Weak', 'Fair', 'Good', 'Strong'][level];
                checkMatch();
            }

            function checkMatch() {
                if (cf.value === '') {
                    matchMsg.className = 'match-msg';
                    matchMsg.innerHTML = '';
                    cf.classList.remove('valid', 'invalid');
                    return false;
                }
                var same = pw.value === cf.value;
                matchMsg.className = 'match-msg show ' + (same ? 'good' : 'bad');
                matchMsg.innerHTML = (same ? CHECK : CROSS) + '<span>' + (same ? 'Passwords match' : 'Passwords do not match yet') + '</span>';
                cf.classList.toggle('valid', same);
                cf.classList.toggle('invalid', !same);
                return same;
            }

            pw.addEventListener('input', function () { pw.classList.remove('invalid'); evaluate(); });
            cf.addEventListener('input', checkMatch);

            form.addEventListener('submit', function (e) {
                if (busy) { e.preventDefault(); return; }
                if (pw.value.length < 8) {
                    e.preventDefault();
                    pw.classList.add('invalid');
                    pw.focus();
                    return;
                }
                if (pw.value !== cf.value) {
                    e.preventDefault();
                    checkMatch();
                    cf.classList.add('invalid');
                    cf.focus();
                    return;
                }
                busy = true;
                btn.classList.add('loading');
                label.textContent = 'Updating...';
                setTimeout(function () { btn.disabled = true; }, 0);
            });

            // Re-enable if the user returns with the browser back button (bfcache)
            window.addEventListener('pageshow', function (e) {
                if (e.persisted) {
                    busy = false;
                    btn.disabled = false;
                    btn.classList.remove('loading');
                    label.textContent = 'Update Password';
                }
            });

            var serverError = document.getElementById('serverError');
            if (serverError) serverError.scrollIntoView({ block: 'nearest' });

            evaluate();
        })();
    </script>
    <?php endif; ?>
</body>
</html>