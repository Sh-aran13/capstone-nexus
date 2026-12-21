<?php
/**
 * Capstone Nexus - Forgot Password (forgot_password.php)
 * Generates a cryptographically secure reset token, stores its SHA-256 hash
 * in PostgreSQL (15-min expiry), and emails the reset link.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Bright institutional background + branded header (matches verify_login.php)
 * - 16px e-mail input with icon (no zoom-on-focus), e-mail keyboard, 56px button
 * - Loading state, clear generic success state with tips, safe-area / dynamic viewport aware
 * - Reset-link host is validated (or taken from APP_URL) to prevent Host-header poisoning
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

                $baseUrl = Functions::baseUrl();

                // Build the link from a trusted origin. If APP_URL is configured
                // (e.g. https://capstone.university.edu) it is used as-is; otherwise the
                // Host header is accepted only when it is a plain hostname[:port].
                $appUrl = rtrim((string)(getenv('APP_URL') ?: ''), '/');
                if ($appUrl !== '') {
                    $origin = $appUrl;
                } else {
                    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
                    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $host)) {
                        $host = 'localhost';
                    }
                    $origin = "{$scheme}://{$host}";
                }
                $resetUrl = "{$origin}{$baseUrl}/reset_password.php?token={$rawToken}";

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
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#f0f9ff">
    <title>Forgot Password | Capstone Nexus</title>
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
        .auth-icon.ok { background: linear-gradient(135deg, #ecfdf5, #d1fae5); border-color: #a7f3d0; color: #059669; box-shadow: 0 10px 24px rgba(5, 150, 105, 0.18); }
        .auth-title {
            margin: 0 0 8px; font-size: clamp(1.35rem, 6vw, 1.6rem); font-weight: 800; text-align: center;
            color: #0f172a; letter-spacing: -0.02em; line-height: 1.25;
        }
        .auth-sub { margin: 0 0 22px; text-align: center; font-size: 0.92rem; line-height: 1.6; color: #64748b; }
        .auth-sub strong { color: #0f172a; word-break: break-all; }

        .alert-err {
            display: flex; align-items: flex-start; gap: 10px; text-align: left;
            padding: 12px 14px; border-radius: 12px; font-size: 0.86rem; line-height: 1.5; font-weight: 600; margin-bottom: 18px;
            background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c;
        }
        .alert-err svg { flex-shrink: 0; margin-top: 1px; }

        /* ---------- Form ---------- */
        .form-group { margin-bottom: 18px; }
        .form-group label { display: block; font-size: 0.86rem; font-weight: 700; color: #0f172a; margin-bottom: 8px; }
        .input-wrap { position: relative; }
        .input-wrap > svg { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: #94a3b8; pointer-events: none; transition: color 0.15s ease; }
        .form-control {
            display: block; width: 100%; min-height: 54px; padding: 0 16px 0 46px;
            font-family: inherit; font-size: 16px; /* prevents Android zoom on focus */
            color: #0f172a; background: #f8fafc;
            border: 2px solid #dbeafe; border-radius: 14px;
            -webkit-appearance: none; appearance: none;
            transition: border-color 0.15s ease, box-shadow 0.15s ease, background 0.15s ease;
        }
        .form-control::placeholder { color: #94a3b8; }
        .form-control:focus { outline: none; background: #fff; border-color: #f97316; box-shadow: 0 0 0 4px rgba(249, 115, 22, 0.16); }
        .input-wrap:focus-within > svg { color: #ea580c; }
        .form-control.invalid { border-color: #fca5a5; background: #fff7f7; }

        .hint-row { display: flex; align-items: center; gap: 8px; margin: -4px 0 20px; font-size: 0.8rem; color: #64748b; line-height: 1.4; }
        .hint-row svg { flex-shrink: 0; color: #0ea5e9; }

        .btn-submit {
            display: flex; align-items: center; justify-content: center; gap: 10px;
            width: 100%; min-height: 56px; padding: 0 16px; border: none; border-radius: 14px;
            background: linear-gradient(135deg, #f97316 0%, #ea580c 55%, #c2410c 100%); color: #ffffff; font-family: inherit;
            font-weight: 700; font-size: 1rem; cursor: pointer; text-decoration: none;
            box-shadow: 0 12px 26px rgba(234, 88, 12, 0.38);
            transition: transform 0.15s ease, box-shadow 0.15s ease, opacity 0.15s ease; touch-action: manipulation;
        }
        .btn-submit:active:not(:disabled) { transform: scale(0.98); }
        .btn-submit:disabled { opacity: 0.6; cursor: progress; box-shadow: none; }
        .btn-submit .spin { display: none; width: 18px; height: 18px; border: 2.5px solid rgba(255, 255, 255, 0.4); border-top-color: #fff; border-radius: 50%; animation: spin 0.7s linear infinite; }
        .btn-submit.loading .spin { display: inline-block; }
        @keyframes spin { to { transform: rotate(360deg); } }

        .btn-outline {
            display: flex; align-items: center; justify-content: center; width: 100%; min-height: 52px; padding: 0 16px; margin-top: 12px;
            border: 1.5px solid #bae6fd; border-radius: 14px; background: #ffffff; color: #0369a1; font-family: inherit;
            font-weight: 700; font-size: 0.92rem; text-decoration: none; touch-action: manipulation;
            transition: background 0.15s ease, border-color 0.15s ease, transform 0.15s ease;
        }
        .btn-outline:active { transform: scale(0.98); }
        .btn-submit:focus-visible, .btn-outline:focus-visible, .back-link:focus-visible, .form-control:focus-visible { outline: 3px solid rgba(249, 115, 22, 0.55); outline-offset: 2px; }
        .form-control:focus-visible { outline: none; }

        /* ---------- Success state ---------- */
        .ok-box {
            padding: 14px 16px; border-radius: 14px; margin-bottom: 18px; font-size: 0.9rem; line-height: 1.6; color: #065f46;
            background: #ecfdf5; border: 1px solid #a7f3d0;
        }
        .ok-box strong { color: #064e3b; word-break: break-all; }
        .tips { list-style: none; margin: 0 0 4px; padding: 0; display: flex; flex-direction: column; gap: 10px; }
        .tips li { display: flex; align-items: flex-start; gap: 12px; font-size: 0.86rem; line-height: 1.5; color: #475569; }
        .tips .dot { flex-shrink: 0; width: 26px; height: 26px; border-radius: 9px; display: flex; align-items: center; justify-content: center; background: #f0f9ff; border: 1px solid #bae6fd; color: #0284c7; }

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
            .btn-outline:hover { background: #f0f9ff; border-color: #7dd3fc; }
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
            .auth-sub { margin-bottom: 20px; font-size: 0.88rem; }
        }
        /* Short screens / on-screen keyboard open: keep the form reachable from the top */
        @media (max-height: 640px) {
            body { align-items: flex-start; }
            .auth-icon, .brand-tag, .secure-note { display: none; }
            .brand { margin-bottom: 10px; }
            .auth-body { padding-top: 22px; }
        }
        @media (prefers-reduced-motion: reduce) {
            .auth-card, .btn-submit .spin, .bg-blob { animation: none; }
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

                <?php if ($submitted): ?>
                    <!-- Success (generic: never reveals whether the account exists) -->
                    <div class="auth-icon ok" aria-hidden="true">
                        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M4 4h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z"></path>
                            <polyline points="22,6 12,13 2,6"></polyline>
                        </svg>
                    </div>
                    <h1 class="auth-title">Check Your Email</h1>
                    <p class="auth-sub">We've processed your request.</p>

                    <div class="ok-box" role="status">
                        If an account exists for <strong><?= htmlspecialchars($emailValue) ?></strong>, a password reset link has been sent. Please check your inbox (and spam folder).
                    </div>

                    <ul class="tips">
                        <li>
                            <span class="dot" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg></span>
                            <span>The link works for <strong>15 minutes</strong> and can be used once.</span>
                        </li>
                        <li>
                            <span class="dot" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-6l-2 3h-4l-2-3H2"></path><path d="M5.45 5.11L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"></path></svg></span>
                            <span>Can't find it? Check your spam or promotions folder.</span>
                        </li>
                    </ul>

                    <a href="forgot_password.php" class="btn-outline">Try a different email</a>
                    <a href="login.php" class="back-link">&larr; Back to Sign In</a>

                <?php else: ?>
                    <div class="auth-icon" aria-hidden="true">
                        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.78 7.78 5.5 5.5 0 0 1 7.78-7.78zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"></path>
                        </svg>
                    </div>
                    <h1 class="auth-title">Reset Your Password</h1>
                    <p class="auth-sub">Enter your registered email address and we'll send you a secure password reset link.</p>

                    <?php if ($error !== ''): ?>
                        <div class="alert-err" role="alert">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                            <span><?= htmlspecialchars($error) ?></span>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="forgot_password.php" id="forgotForm" novalidate>
                        <?= Csrf::input() ?>
                        <div class="form-group">
                            <label for="email">Email Address</label>
                            <div class="input-wrap">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
                                <input type="email" id="email" name="email" class="form-control <?= $error !== '' ? 'invalid' : '' ?>"
                                       required placeholder="you@university.edu" value="<?= htmlspecialchars($emailValue) ?>"
                                       inputmode="email" autocomplete="email" autocapitalize="none" autocorrect="off" spellcheck="false"
                                       enterkeyhint="send" aria-describedby="emailHint" <?= $error !== '' ? 'aria-invalid="true"' : '' ?>>
                            </div>
                        </div>

                        <div class="hint-row" id="emailHint">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>
                            <span>The reset link stays valid for 15 minutes.</span>
                        </div>

                        <button type="submit" class="btn-submit" id="sendBtn">
                            <span class="spin" aria-hidden="true"></span>
                            <span id="sendLabel">Send Reset Link</span>
                        </button>
                    </form>

                    <a href="login.php" class="back-link">&larr; Back to Sign In</a>
                <?php endif; ?>
            </div>
        </main>

        <div class="secure-note">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path><polyline points="9 12 11 14 15 10"></polyline></svg>
            <span>Reset links are single-use and expire automatically</span>
        </div>
    </div>

    <script>
        (function () {
            var form = document.getElementById('forgotForm');
            if (!form) return;
            var email = document.getElementById('email');
            var btn = document.getElementById('sendBtn');
            var label = document.getElementById('sendLabel');
            var busy = false;

            email.addEventListener('input', function () {
                email.classList.remove('invalid');
                email.removeAttribute('aria-invalid');
            });

            form.addEventListener('submit', function (e) {
                // Light client-side check; the server validates as well
                var v = email.value.trim();
                if (v === '' || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) {
                    e.preventDefault();
                    email.classList.add('invalid');
                    email.setAttribute('aria-invalid', 'true');
                    email.focus();
                    return;
                }
                if (busy) { e.preventDefault(); return; }
                busy = true;
                btn.classList.add('loading');
                label.textContent = 'Sending...';
                setTimeout(function () { btn.disabled = true; }, 0);
            });

            // Re-enable if the user returns with the browser back button (bfcache)
            window.addEventListener('pageshow', function (e) {
                if (e.persisted) {
                    busy = false;
                    btn.disabled = false;
                    btn.classList.remove('loading');
                    label.textContent = 'Send Reset Link';
                }
            });
        })();
    </script>
</body>
</html>