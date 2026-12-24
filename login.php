<?php
/**
 * Capstone Nexus - Authentication Portal (login.php)
 * Mobile-first, Android-optimised UI:
 *   - Orange + charcoal institutional theme, frosted-glass cards, ambient mesh
 *   - Smart mobile ordering: Sign-in form -> Quick demo access -> Role registration
 *   - Large touch targets, 16px inputs (no zoom), keyboard-friendly attributes
 *   - Floating bottom dock that tucks away while the keyboard is open
 *   - Full CSRF protection, server-side validation, animated alert toasts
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

if (Auth::check()) {
    $role = Auth::role();
    header("Location: {$role}/dashboard.php");
    exit;
}

$error = null;
$emailValue = '';
$csrfToken = Csrf::getToken();
$baseUrl = Functions::baseUrl();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::enforce();

    $emailValue = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    $validator = new Validator($_POST);
    $validator->required('email')->email('email')->required('password');

    if ($validator->isValid()) {
        $result = Auth::verifyCredentials($emailValue, $password);
        if ($result['success']) {
            try {
                $user = $result['user'];

                // Admin bypasses login OTP verification and signs in directly
                if (($user['role_name'] ?? '') === 'admin') {
                    Auth::completeLogin($user);
                    header("Location: {$baseUrl}/admin/dashboard.php");
                    exit;
                }

                $pdo = Database::getConnection();

                // Invalidate previous active OTP challenges for this user
                $inv = $pdo->prepare("
                    UPDATE login_otp_challenges
                    SET invalidated_at = CURRENT_TIMESTAMP
                    WHERE user_id = :uid AND used_at IS NULL AND invalidated_at IS NULL
                ");
                $inv->execute([':uid' => (int)$user['id']]);

                // Generate cryptographically secure 6-digit OTP
                $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $otpHash = password_hash($otp, PASSWORD_DEFAULT);

                $ins = $pdo->prepare("
                    INSERT INTO login_otp_challenges (user_id, otp_hash, expires_at)
                    VALUES (:uid, :hash, CURRENT_TIMESTAMP + INTERVAL '5 minutes')
                    RETURNING id
                ");
                $ins->execute([
                    ':uid'  => (int)$user['id'],
                    ':hash' => $otpHash,
                ]);
                $challengeId = (int)$ins->fetchColumn();

                $sent = Mailer::sendLoginOtp((string)$user['email'], (string)$user['full_name'], $otp);
                if (!$sent) {
                    $error = 'Unable to send verification email. Please check SMTP configuration.';
                } else {
                    $_SESSION['pending_login'] = [
                        'user_id'      => (int)$user['id'],
                        'challenge_id' => $challengeId,
                        'email'        => (string)$user['email'],
                        'name'         => (string)$user['full_name'],
                        'last_sent'    => time(),
                        'expires_at'   => time() + 300,
                    ];
                    header("Location: {$baseUrl}/verify_login.php");
                    exit;
                }
            } catch (\Throwable $e) {
                error_log('Login OTP challenge error: ' . $e->getMessage());
                $error = 'Unable to initiate OTP verification. Please try again.';
            }
        } else {
            $error = $result['error'];
        }
    } else {
        $error = $validator->getFirstError();
    }
}

/* ---------- View data ---------- */
$regRoles = [
    ['student',     '🎓', 'Student Account', 'Register with Roll Number'],
    ['faculty',     '👨‍🏫', 'Faculty Mentor',  'Supervise Project Teams'],
    ['coordinator', '🏛️', 'Coordinator',     'Manage Workflows & Cycles'],
    ['evaluator',   '⚖️', 'Evaluator',       'Score Defense Rubrics'],
];

$demoAccounts = [
    ['admin@university.edu',       'Administrator',        '🛡️', 'Administrator'],
    ['coordinator@university.edu', 'Project Coordinator',  '🏛️', 'Project Coordinator'],
    ['guide1@university.edu',      'Faculty Mentor',       '👨‍🏫', 'Faculty Guide'],
    ['student1@university.edu',    'Student (Team Leader)','🎓', 'Student Leader'],
    ['evaluator1@university.edu',  'Project Evaluator',    '⚖️', 'Project Evaluator'],
];

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#F5F3F0">
    <meta name="color-scheme" content="light">
    <title>Sign In | Capstone Nexus</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Kelly+Slab&display=swap" rel="stylesheet">

    <style>
        :root {
            /* Charcoal + Orange + White design system */
            --charcoal-primary: #18181B;
            --charcoal-secondary: #27272A;
            --charcoal-tertiary: #3F3F46;
            --orange-primary: #EA580C;
            --orange-hover: #C2410C;
            --orange-light: #FDBA74;
            --orange-bg: #FFF7ED;
            --page-bg: #F5F3F0;
            --border-color: #E4E4E7;
            --success: #16A34A;
            --warning: #D97706;
            --danger: #DC2626;

            --font-brand: 'Kelly Slab', Georgia, serif;
            --font-app: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;

            --bg-base: var(--page-bg);
            --surface-glass: rgba(255, 255, 255, 0.84);
            --border-glass: rgba(255, 255, 255, 0.95);
            --border-subtle: var(--border-color);

            --text-heading: var(--charcoal-primary);
            --text-body: #52525B;
            --text-muted: #71717A;
            --text-sub: #3F3F46;

            --primary: var(--orange-primary);
            --primary-dark: var(--orange-hover);
            --focus-glow: rgba(234, 88, 12, 0.22);
            --danger-bg: rgba(220, 38, 38, 0.08);
            --danger-border: rgba(220, 38, 38, 0.28);

            --shadow-subtle: 0 4px 16px -4px rgba(24, 24, 27, 0.08), 0 2px 6px -1px rgba(24, 24, 27, 0.04);
            --shadow-hover: 0 18px 36px -8px rgba(234, 88, 12, 0.2), 0 6px 16px -4px rgba(24, 24, 27, 0.06);
            --shadow-card: 0 25px 60px -15px rgba(24, 24, 27, 0.22), 0 0 0 1px rgba(255, 255, 255, 0.95);

            --safe-top: env(safe-area-inset-top, 0px);
            --safe-right: env(safe-area-inset-right, 0px);
            --safe-bottom: env(safe-area-inset-bottom, 0px);
            --safe-left: env(safe-area-inset-left, 0px);
        }

        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        html {
            scroll-behavior: smooth;
            -webkit-text-size-adjust: 100%;
            text-size-adjust: 100%;
            -webkit-tap-highlight-color: transparent;
        }

        body {
            font-family: var(--font-app);
            background-color: var(--bg-base);
            color: var(--text-body);
            line-height: 1.6;
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 40px 20px;
            position: relative;
            overflow-x: hidden;
            -webkit-font-smoothing: antialiased;
        }

        :focus-visible { outline: 3px solid rgba(234, 88, 12, 0.5); outline-offset: 2px; border-radius: 8px; }

        /* ---------- Ambient mesh ---------- */
        .bg-mesh { position: fixed; inset: 0; z-index: -1; pointer-events: none; overflow: hidden; contain: strict; }
        .aurora-blob {
            position: absolute; border-radius: 50%; filter: blur(100px); opacity: 0.65;
            animation: pulse-aurora 14s infinite alternate cubic-bezier(0.4, 0, 0.2, 1); will-change: transform;
        }
        .blob-1 { top: -15%; left: 15%; width: 50vw; height: 50vw; background: radial-gradient(circle, rgba(56,189,248,.38) 0%, rgba(56,189,248,0) 70%); animation-duration: 16s; }
        .blob-2 { top: 35%; right: -10%; width: 48vw; height: 48vw; background: radial-gradient(circle, rgba(99,102,241,.2) 0%, rgba(99,102,241,0) 70%); animation-duration: 20s; animation-delay: -3s; }
        .blob-3 { bottom: -15%; left: 5%; width: 50vw; height: 50vw; background: radial-gradient(circle, rgba(234,88,12,.2) 0%, rgba(234,88,12,0) 70%); animation-duration: 22s; animation-delay: -6s; }
        .bg-grid {
            position: absolute; inset: 0;
            background-image:
                linear-gradient(rgba(234, 88, 12, 0.045) 1px, transparent 1px),
                linear-gradient(90deg, rgba(234, 88, 12, 0.045) 1px, transparent 1px);
            background-size: 48px 48px;
            -webkit-mask-image: radial-gradient(ellipse at center, #000 15%, transparent 80%);
            mask-image: radial-gradient(ellipse at center, #000 15%, transparent 80%);
        }
        @keyframes pulse-aurora {
            0%   { transform: scale(1) translate(0, 0); }
            50%  { transform: scale(1.12) translate(-25px, 30px); }
            100% { transform: scale(0.92) translate(30px, -20px); }
        }

        /* ---------- Layout ---------- */
        .auth-container {
            width: 100%; max-width: 1040px;
            display: grid; grid-template-columns: 1.15fr 0.85fr; gap: 28px;
            align-items: stretch; position: relative; z-index: 10;
        }
        .auth-main { display: flex; flex-direction: column; gap: 28px; min-width: 0; }
        .auth-container > *, .auth-main > * { min-width: 0; }

        .glass {
            background: var(--surface-glass);
            -webkit-backdrop-filter: blur(28px); backdrop-filter: blur(28px);
            border: 1px solid var(--border-glass);
            border-radius: 28px;
            box-shadow: var(--shadow-card);
            position: relative;
        }

        .auth-card { padding: 44px 40px; overflow: hidden; }
        .auth-card::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, #EA580C, #F59E0B, #38bdf8); }

        .auth-brand { display: flex; align-items: center; gap: 14px; margin-bottom: 26px; text-decoration: none; }
        .brand-badge {
            width: 46px; height: 46px; border-radius: 14px; flex-shrink: 0;
            background: linear-gradient(135deg, #F97316 0%, var(--orange-primary) 100%);
            display: flex; align-items: center; justify-content: center;
            font-family: var(--font-brand); font-size: 1.2rem; color: #fff;
            box-shadow: 0 8px 18px rgba(234, 88, 12, 0.4);
            border: 1px solid rgba(255, 255, 255, 0.7);
            position: relative; overflow: hidden;
        }
        .brand-badge::after { content: ''; position: absolute; inset: 0; background: linear-gradient(135deg, rgba(255,255,255,.45), transparent 70%); }
        .brand-title-wrap h2 { font-family: var(--font-brand); font-size: 1.35rem; font-weight: 400; color: var(--text-heading); letter-spacing: 0.02em; line-height: 1.2; }
        .brand-title-wrap p { font-size: 0.7rem; color: var(--primary); text-transform: uppercase; font-weight: 700; letter-spacing: 0.09em; }

        .auth-header { margin-bottom: 24px; }
        .auth-header h1 { font-size: 1.85rem; font-weight: 800; color: var(--text-heading); letter-spacing: -0.03em; line-height: 1.2; margin-bottom: 6px; }
        .auth-header p { font-size: 0.92rem; color: var(--text-muted); }

        .alert-error {
            background-color: var(--danger-bg); border: 1px solid var(--danger-border); color: #B91C1C;
            padding: 13px 16px; border-radius: 12px; font-size: 0.88rem; line-height: 1.45;
            margin-bottom: 20px; display: flex; align-items: flex-start; gap: 12px;
            animation: shake .4s ease;
        }
        .alert-error svg { flex-shrink: 0; margin-top: 1px; }
        @keyframes shake { 0%,100% { transform: translateX(0); } 25% { transform: translateX(-5px); } 75% { transform: translateX(5px); } }

        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; font-size: 0.84rem; font-weight: 700; color: var(--text-sub); margin-bottom: 8px; }

        .form-control {
            width: 100%; min-height: 50px; padding: 13px 16px;
            font-size: 1rem; font-family: var(--font-app);
            background-color: rgba(255, 255, 255, 0.95);
            border: 1px solid var(--border-subtle); border-radius: 12px;
            color: var(--text-heading);
            transition: border-color .25s, box-shadow .25s, background-color .25s;
            box-shadow: inset 0 2px 4px rgba(0, 0, 0, 0.02);
            -webkit-appearance: none; appearance: none;
        }
        .form-control:focus { outline: none; background-color: #fff; border-color: var(--primary); box-shadow: 0 0 0 4px var(--focus-glow); }
        .form-control::placeholder { color: #A1A1AA; }

        .password-input-wrapper { position: relative; display: flex; align-items: center; }
        .password-input-wrapper .form-control { padding-right: 56px; }
        .password-toggle-btn {
            position: absolute; right: 6px; top: 50%; transform: translateY(-50%);
            width: 42px; height: 42px;
            background: transparent; border: none; cursor: pointer; border-radius: 10px;
            display: inline-flex; align-items: center; justify-content: center;
            color: var(--text-muted);
            transition: color .2s, background-color .2s, transform .15s;
        }
        .password-toggle-btn:active { transform: translateY(-50%) scale(0.92); }
        .password-toggle-btn svg { width: 21px; height: 21px; }
        .eye-slash-path { stroke-dasharray: 28; stroke-dashoffset: 28; transition: stroke-dashoffset .28s cubic-bezier(.16,1,.3,1); }
        .password-toggle-btn.is-revealed .eye-slash-path { stroke-dashoffset: 0; }
        .password-toggle-btn.is-revealed { color: var(--primary); }

        .btn-submit {
            width: 100%; min-height: 52px; padding: 14px 22px; margin-top: 6px;
            background: linear-gradient(135deg, #F97316 0%, var(--orange-primary) 55%, var(--orange-hover) 100%);
            border: 1px solid rgba(255, 255, 255, 0.3); border-radius: 14px;
            color: #fff; font-family: var(--font-app); font-size: 1rem; font-weight: 700;
            cursor: pointer;
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            box-shadow: 0 8px 22px -4px rgba(234, 88, 12, 0.5);
            transition: transform .28s cubic-bezier(.16,1,.3,1), box-shadow .28s, background .28s, opacity .2s;
        }
        .btn-submit:active { transform: scale(0.98); }
        .btn-submit[disabled] { opacity: 0.8; cursor: progress; }
        .spinner { display: none; width: 18px; height: 18px; border: 2.5px solid rgba(255,255,255,.4); border-top-color: #fff; border-radius: 50%; animation: spin .7s linear infinite; }
        .is-loading .spinner { display: inline-block; }
        .is-loading .btn-arrow { display: none; }
        @keyframes spin { to { transform: rotate(360deg); } }

        /* ---------- Role registration card ---------- */
        .role-reg-box { padding: 26px 28px 28px; scroll-margin-top: 16px; }
        .role-reg-title { font-size: 0.76rem; text-transform: uppercase; font-weight: 800; color: var(--text-muted); letter-spacing: 0.08em; margin-bottom: 14px; }
        .role-reg-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .role-reg-card {
            background: rgba(255, 255, 255, 0.75); border: 1px solid var(--border-subtle); border-radius: 14px;
            padding: 11px 13px; min-height: 58px; text-decoration: none; color: var(--text-sub);
            display: flex; align-items: center; gap: 12px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.02);
            transition: transform .22s cubic-bezier(.16,1,.3,1), box-shadow .22s, border-color .22s, background .22s;
        }
        .role-reg-card:active { transform: scale(0.98); background: var(--orange-bg); border-color: rgba(234, 88, 12, 0.4); }
        .role-emoji {
            width: 38px; height: 38px; border-radius: 10px; flex-shrink: 0; font-size: 1.2rem;
            background: var(--orange-bg); border: 1px solid rgba(234, 88, 12, 0.16);
            display: flex; align-items: center; justify-content: center;
        }
        .role-reg-card > div:last-child { min-width: 0; }
        .role-name { font-size: 0.86rem; font-weight: 700; line-height: 1.25; color: var(--text-heading); }
        .role-sub { font-size: 0.72rem; color: var(--text-muted); margin-top: 2px; line-height: 1.3; }

        /* ---------- Demo panel ---------- */
        .demo-panel { padding: 36px 30px; display: flex; flex-direction: column; justify-content: space-between; }
        .demo-header h3 { font-size: 1.18rem; font-weight: 800; color: var(--text-heading); display: flex; align-items: center; gap: 8px; margin-bottom: 4px; }
        .demo-header p { font-size: 0.84rem; color: var(--text-muted); margin-bottom: 20px; }
        .demo-list { display: flex; flex-direction: column; gap: 10px; flex-grow: 1; }

        .demo-chip {
            width: 100%; text-align: left; font-family: inherit; color: inherit;
            background: rgba(255, 255, 255, 0.8); border: 1px solid var(--border-glass); border-radius: 14px;
            min-height: 62px; padding: 10px 14px; cursor: pointer;
            display: flex; align-items: center; justify-content: space-between; gap: 10px;
            box-shadow: var(--shadow-subtle);
            transition: transform .24s cubic-bezier(.16,1,.3,1), box-shadow .24s, border-color .24s, background .24s;
        }
        .demo-chip:active { transform: scale(0.98); background: var(--orange-bg); border-color: rgba(234, 88, 12, 0.45); }
        .demo-chip[disabled] { opacity: 0.65; cursor: progress; }
        .demo-chip-left { display: flex; align-items: center; gap: 12px; min-width: 0; }
        .demo-chip-icon {
            width: 38px; height: 38px; border-radius: 10px; flex-shrink: 0; font-size: 1.15rem;
            background: var(--orange-bg); border: 1px solid rgba(234, 88, 12, 0.16);
            display: flex; align-items: center; justify-content: center;
        }
        .demo-chip-text { min-width: 0; }
        .role-badge { font-size: 0.86rem; font-weight: 700; color: var(--text-heading); line-height: 1.25; }
        .user-email { font-size: 0.74rem; color: var(--text-muted); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .demo-chip-action {
            font-size: 0.74rem; font-weight: 700; color: var(--primary); flex-shrink: 0;
            background: var(--orange-bg); padding: 6px 11px; border-radius: 8px;
            border: 1px solid rgba(234, 88, 12, 0.22); transition: background .2s, color .2s, border-color .2s;
        }
        .demo-footer-info {
            margin-top: 22px; padding: 14px 16px; background: rgba(255, 255, 255, 0.7);
            border-radius: 14px; font-size: 0.8rem; color: var(--text-muted);
            border: 1px solid var(--border-subtle); line-height: 1.55;
        }
        .demo-footer-info strong {
            color: var(--text-heading); background: var(--orange-bg); padding: 2px 6px; border-radius: 5px;
            border: 1px solid rgba(234, 88, 12, 0.18); font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace; font-size: 0.78rem;
            white-space: nowrap;
        }

        /* ---------- Toasts ---------- */
        #toastContainer {
            position: fixed; top: calc(24px + var(--safe-top)); right: 24px; z-index: 9999;
            display: flex; flex-direction: column; gap: 12px; pointer-events: none;
        }
        .nexus-toast {
            pointer-events: auto; min-width: 320px; max-width: 420px;
            background: rgba(255, 255, 255, 0.98); border-radius: 16px; padding: 16px 18px;
            box-shadow: 0 20px 40px -10px rgba(24, 24, 27, 0.25), 0 4px 12px rgba(0, 0, 0, 0.05);
            border: 1px solid var(--border-glass);
            display: flex; align-items: flex-start; gap: 14px; color: var(--text-heading);
            transform: translateX(110%); opacity: 0;
            transition: transform .35s cubic-bezier(.16,1,.3,1), opacity .35s;
            position: relative; overflow: hidden;
        }
        .nexus-toast.show { transform: translateX(0); opacity: 1; }
        .nexus-toast.toast-success { border-left: 5px solid var(--success); }
        .nexus-toast.toast-info    { border-left: 5px solid var(--primary); }
        .nexus-toast.toast-warning { border-left: 5px solid var(--warning); }
        .toast-icon { width: 34px; height: 34px; border-radius: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .toast-success .toast-icon { background: rgba(22, 163, 74, 0.12); color: var(--success); }
        .toast-info .toast-icon    { background: rgba(234, 88, 12, 0.12); color: var(--primary); }
        .toast-warning .toast-icon { background: rgba(217, 119, 6, 0.12); color: var(--warning); }
        .toast-content { flex-grow: 1; min-width: 0; }
        .toast-title { font-size: 0.92rem; font-weight: 700; color: var(--text-heading); margin-bottom: 2px; }
        .toast-msg { font-size: 0.82rem; color: var(--text-body); line-height: 1.45; overflow-wrap: anywhere; }
        .toast-close { background: transparent; border: none; color: var(--text-muted); cursor: pointer; padding: 4px 8px; font-size: 1.25rem; line-height: 1; }
        .toast-progress { position: absolute; bottom: 0; left: 0; height: 3px; width: 100%; background: linear-gradient(90deg, var(--primary), var(--orange-light)); transform-origin: left; animation: toastProgress 4s linear forwards; }
        @keyframes toastProgress { from { transform: scaleX(1); } to { transform: scaleX(0); } }

        .mobile-bottom-nav { display: none; }

        /* ---------- Hover (real hover devices only) ---------- */
        @media (hover: hover) and (pointer: fine) {
            .password-toggle-btn:hover { color: var(--primary); background-color: var(--orange-bg); }
            .btn-submit:hover:not([disabled]) { box-shadow: 0 12px 30px -4px rgba(234, 88, 12, 0.6); transform: translateY(-2px); background: linear-gradient(135deg, #EA580C 0%, #C2410C 100%); }
            .role-reg-card:hover { background: #fff; border-color: var(--primary); color: var(--primary-dark); transform: translateY(-2px); box-shadow: 0 8px 18px -4px rgba(234, 88, 12, 0.2); }
            .role-reg-card:hover .role-name { color: var(--primary); }
            .demo-chip:hover:not([disabled]) { border-color: var(--primary); background: #fff; transform: translateX(4px) translateY(-1px); box-shadow: var(--shadow-hover); }
            .demo-chip:hover:not([disabled]) .demo-chip-action { background: var(--primary); color: #fff; border-color: var(--primary); }
            .toast-close:hover { color: var(--text-heading); }
        }

        /* ---------- Tablet / phone ---------- */
        @media (max-width: 900px) {
            body {
                align-items: flex-start;
                padding: calc(20px + var(--safe-top)) max(16px, var(--safe-right)) calc(100px + var(--safe-bottom)) max(16px, var(--safe-left));
            }

            /* lighter effects = smooth scrolling on mid-range Android */
            .glass { -webkit-backdrop-filter: blur(12px); backdrop-filter: blur(12px); }
            .aurora-blob { filter: blur(70px); }
            .blob-3 { display: none; }
            .bg-grid { background-size: 40px 40px; }

            .auth-container { grid-template-columns: minmax(0, 1fr); max-width: 580px; gap: 16px; margin: 0 auto; }
            /* Flatten the left column so the cards can be re-ordered: form -> demo -> register */
            .auth-main { display: contents; }
            .auth-card { order: 1; }
            .demo-panel { order: 2; }
            .role-reg-box { order: 3; }

            .glass { border-radius: 22px; }
            .auth-card { padding: 26px 20px 24px; }
            .demo-panel { padding: 22px 16px; }
            .role-reg-box { padding: 20px 16px 18px; }

            .auth-brand { margin-bottom: 20px; }
            .brand-badge { width: 42px; height: 42px; border-radius: 13px; }
            .brand-title-wrap h2 { font-size: 1.2rem; }
            .auth-header { margin-bottom: 20px; }
            .auth-header h1 { font-size: 1.55rem; }
            .auth-header p { font-size: 0.88rem; }

            /* Floating bottom dock */
            .mobile-bottom-nav {
                display: flex; align-items: stretch; gap: 2px;
                position: fixed; z-index: 950;
                left: max(10px, var(--safe-left)); right: max(10px, var(--safe-right));
                bottom: calc(10px + var(--safe-bottom));
                max-width: 560px; margin: 0 auto; height: 66px; padding: 6px;
                border-radius: 24px;
                background: rgba(24, 24, 27, 0.94);
                -webkit-backdrop-filter: blur(16px); backdrop-filter: blur(16px);
                border: 1px solid rgba(255, 255, 255, 0.08);
                box-shadow: 0 14px 34px -8px rgba(24, 24, 27, 0.55), 0 2px 8px rgba(24, 24, 27, 0.25);
                transition: transform .3s cubic-bezier(.16,1,.3,1), opacity .25s;
            }
            .kb-open .mobile-bottom-nav { transform: translateY(160%); opacity: 0; pointer-events: none; }
            .kb-open body, body.kb-open { padding-bottom: calc(24px + var(--safe-bottom)); }

            .mobile-nav-item {
                flex: 1 1 0; min-width: 0;
                display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 3px;
                padding: 4px 2px; border-radius: 18px; color: #A1A1AA;
                font-size: 0.66rem; font-weight: 600; letter-spacing: 0.01em; text-decoration: none;
                transition: color .2s, background .25s, transform .15s, box-shadow .25s;
            }
            .mobile-nav-item svg { flex-shrink: 0; transition: transform .2s; }
            .mobile-nav-item .lbl { max-width: 100%; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; line-height: 1.1; }
            .mobile-nav-item:active { transform: scale(0.93); }
            .mobile-nav-item.active {
                color: #fff; font-weight: 700;
                background: linear-gradient(135deg, #F97316 0%, var(--orange-primary) 100%);
                box-shadow: 0 6px 16px rgba(234, 88, 12, 0.45);
            }
            .mobile-nav-item.active svg { transform: translateY(-1px) scale(1.1); }

            /* Toasts: full width under the status bar */
            #toastContainer { left: max(12px, var(--safe-left)); right: max(12px, var(--safe-right)); top: calc(12px + var(--safe-top)); }
            .nexus-toast { min-width: 0; max-width: none; width: 100%; transform: translateY(-24px); }
            .nexus-toast.show { transform: translateY(0); }
        }

        @media (max-width: 480px) {
            .role-reg-grid { grid-template-columns: minmax(0, 1fr); gap: 8px; }
            .demo-footer-info { margin-top: 16px; font-size: 0.78rem; }
        }

        @media (max-width: 360px) {
            .auth-header h1 { font-size: 1.4rem; }
            .demo-chip-action { display: none; }
            .mobile-nav-item { font-size: 0.6rem; }
        }

        @media (max-height: 480px) and (orientation: landscape) {
            .mobile-bottom-nav { height: 54px; bottom: calc(6px + var(--safe-bottom)); }
            .mobile-nav-item:not(.active) .lbl { display: none; }
            .mobile-nav-item { flex-direction: row; gap: 6px; }
        }

        @media (prefers-reduced-motion: reduce) {
            html { scroll-behavior: auto; }
            .aurora-blob, .alert-error { animation: none; }
            * { transition-duration: 0.01ms !important; }
        }
    </style>
</head>
<body>

<!-- Ambient Animated Light Mesh Backdrop -->
<div class="bg-mesh" aria-hidden="true">
    <div class="bg-grid"></div>
    <div class="aurora-blob blob-1"></div>
    <div class="aurora-blob blob-2"></div>
    <div class="aurora-blob blob-3"></div>
</div>

<div class="auth-container">
    <div class="auth-main">
        <!-- Main Form Box -->
        <div class="auth-card glass" id="signin">
            <a href="index.php" class="auth-brand" aria-label="Capstone Nexus home">
                <div class="brand-badge">CN</div>
                <div class="brand-title-wrap">
                    <h2>Capstone Nexus</h2>
                    <p>Institutional Platform</p>
                </div>
            </a>

            <div class="auth-header">
                <h1>Sign In to Portal</h1>
                <p>Enter your university credentials or tap a demo persona</p>
            </div>

            <?php if ($error): ?>
                <div class="alert-error" role="alert">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                    <span><?= htmlspecialchars((string)$error) ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="login.php" id="loginForm" novalidate>
                <?= Csrf::input() ?>

                <div class="form-group">
                    <label for="email">Institutional Email Address</label>
                    <input type="email" id="email" name="email" class="form-control"
                           placeholder="name@university.edu" required
                           value="<?= htmlspecialchars($emailValue) ?>"
                           autocomplete="username" inputmode="email" enterkeyhint="next"
                           autocapitalize="none" autocorrect="off" spellcheck="false">
                </div>

                <div class="form-group">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                        <label for="password" style="margin-bottom:0;">Password</label>
                        <a href="forgot_password.php" style="font-size:0.82rem; font-weight:600; color:var(--primary); text-decoration:none;">Forgot password?</a>
                    </div>
                    <div class="password-input-wrapper">
                        <input type="password" id="password" name="password" class="form-control"
                               placeholder="••••••••••••" required
                               autocomplete="current-password" enterkeyhint="go"
                               autocapitalize="none" autocorrect="off" spellcheck="false">
                        <button type="button" class="password-toggle-btn" id="passwordToggleBtn" aria-label="Show password" aria-pressed="false">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"></path>
                                <circle cx="12" cy="12" r="3"></circle>
                                <line class="eye-slash-path" x1="3" y1="3" x2="21" y2="21"></line>
                            </svg>
                        </button>
                    </div>
                </div>

                <button type="submit" class="btn-submit" id="submitBtn">
                    <span class="spinner" aria-hidden="true"></span>
                    <span id="submitLabel">Sign In to Dashboard</span>
                    <svg class="btn-arrow" width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                </button>
            </form>
        </div>

        <!-- Role Registration Hub -->
        <div class="role-reg-box glass" id="register">
            <div class="role-reg-title">New user? Select role registration</div>
            <div class="role-reg-grid">
                <?php foreach ($regRoles as [$key, $emoji, $name, $sub]): ?>
                    <a href="register.php?role=<?= h($key) ?>" class="role-reg-card">
                        <span class="role-emoji" aria-hidden="true"><?= $emoji ?></span>
                        <div>
                            <div class="role-name"><?= h($name) ?></div>
                            <div class="role-sub"><?= h($sub) ?></div>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- Side Demo Accounts Interactive Panel -->
    <div class="demo-panel glass" id="demo">
        <div>
            <div class="demo-header">
                <h3>⚡ Quick Demo Access</h3>
                <p>Tap any institutional persona to auto-fill credentials and sign in</p>
            </div>

            <div class="demo-list">
                <?php foreach ($demoAccounts as [$email, $label, $icon, $roleName]): ?>
                    <button type="button" class="demo-chip"
                            data-email="<?= h($email) ?>" data-role="<?= h($roleName) ?>">
                        <span class="demo-chip-left">
                            <span class="demo-chip-icon" aria-hidden="true"><?= $icon ?></span>
                            <span class="demo-chip-text">
                                <span class="role-badge" style="display:block;"><?= h($label) ?></span>
                                <span class="user-email" style="display:block;"><?= h($email) ?></span>
                            </span>
                        </span>
                        <span class="demo-chip-action">Use &rarr;</span>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="demo-footer-info">
            Universal demo password: <strong>Password@123</strong>. Selecting any persona fills the form and signs you in immediately.
        </div>
    </div>
</div>

<!-- Toast Container -->
<div id="toastContainer" aria-live="polite" aria-atomic="false"></div>



<script>
(function () {
    'use strict';

    var DEMO_PASSWORD = 'Password@123';
    var form = document.getElementById('loginForm');
    var emailInput = document.getElementById('email');
    var passwordInput = document.getElementById('password');
    var submitBtn = document.getElementById('submitBtn');
    var submitLabel = document.getElementById('submitLabel');
    var chips = document.querySelectorAll('.demo-chip');

    function escapeHtml(text) {
        var d = document.createElement('div');
        d.textContent = (text === null || text === undefined) ? '' : String(text);
        return d.innerHTML;
    }

    /* ---------- Toasts ---------- */
    function showToast(message, type, title) {
        type = type || 'info';
        var container = document.getElementById('toastContainer');
        if (!container) { return; }
        var titles = { success: 'Session Notice', info: 'Information', warning: 'Access Restricted' };
        var icons = {
            success: '<svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>',
            info: '<svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>',
            warning: '<svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>'
        };
        var toast = document.createElement('div');
        toast.className = 'nexus-toast toast-' + type;
        toast.setAttribute('role', 'status');
        toast.innerHTML =
            '<div class="toast-icon">' + (icons[type] || icons.info) + '</div>' +
            '<div class="toast-content">' +
                '<div class="toast-title">' + escapeHtml(title || titles[type] || 'Notice') + '</div>' +
                '<div class="toast-msg">' + escapeHtml(message) + '</div>' +
            '</div>' +
            '<button type="button" class="toast-close" aria-label="Dismiss notification">&times;</button>' +
            '<div class="toast-progress"></div>';
        container.appendChild(toast);
        requestAnimationFrame(function () { toast.classList.add('show'); });
        var dismiss = function () {
            toast.classList.remove('show');
            setTimeout(function () { if (toast.parentNode) { toast.parentNode.removeChild(toast); } }, 350);
        };
        toast.querySelector('.toast-close').addEventListener('click', dismiss);
        setTimeout(dismiss, 4000);
    }
    window.showToast = showToast;

    /* ---------- Submit loading state (prevents double taps) ---------- */
    function setLoading(on) {
        if (!submitBtn) { return; }
        submitBtn.disabled = on;
        submitBtn.classList.toggle('is-loading', on);
        if (submitLabel) { submitLabel.textContent = on ? 'Signing in…' : 'Sign In to Dashboard'; }
        chips.forEach(function (c) { c.disabled = on; });
    }

    if (form) {
        form.addEventListener('submit', function () { setLoading(true); });
    }
    /* Restore the button if the user comes back via the browser's back button */
    window.addEventListener('pageshow', function (e) { if (e.persisted) { setLoading(false); } });

    /* ---------- Demo persona chips ---------- */
    chips.forEach(function (chip) {
        chip.addEventListener('click', function () {
            var email = chip.getAttribute('data-email');
            var roleName = chip.getAttribute('data-role') || 'Demo';
            if (!form || !emailInput || !passwordInput) { return; }
            emailInput.value = email;
            passwordInput.value = DEMO_PASSWORD;
            showToast('Loaded ' + roleName + ' credentials. Signing in...', 'info', 'Auto-Fill Activated');
            setLoading(true);
            setTimeout(function () { form.submit(); }, 450);
        });
    });

    /* ---------- Password visibility toggle ---------- */
    var toggleBtn = document.getElementById('passwordToggleBtn');
    if (passwordInput && toggleBtn) {
        toggleBtn.addEventListener('click', function () {
            var reveal = passwordInput.getAttribute('type') === 'password';
            passwordInput.setAttribute('type', reveal ? 'text' : 'password');
            toggleBtn.classList.toggle('is-revealed', reveal);
            toggleBtn.setAttribute('aria-pressed', reveal ? 'true' : 'false');
            toggleBtn.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
            passwordInput.focus({ preventScroll: true });
        });
    }

    /* ---------- Hide the dock while the on-screen keyboard is open ---------- */
    var textFields = document.querySelectorAll('input.form-control');
    textFields.forEach(function (el) {
        el.addEventListener('focus', function () { document.body.classList.add('kb-open'); });
        el.addEventListener('blur', function () {
            setTimeout(function () {
                if (!document.activeElement || !document.activeElement.classList.contains('form-control')) {
                    document.body.classList.remove('kb-open');
                }
            }, 80);
        });
    });

    /* ---------- Dock scroll-spy (Sign In / Demo / Register) ---------- */
    var items = document.querySelectorAll('.mobile-nav-item[data-target]');
    if ('IntersectionObserver' in window && items.length) {
        var setActive = function (id) {
            items.forEach(function (a) { a.classList.toggle('active', a.getAttribute('data-target') === id); });
        };
        var spy = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) { if (en.isIntersecting) { setActive(en.target.id); } });
        }, { rootMargin: '-35% 0px -55% 0px', threshold: 0 });
        ['signin', 'demo', 'register'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) { spy.observe(el); }
        });
    }

    /* ---------- Lockout countdown timer ---------- */
    var alertEl = document.querySelector('.alert-error');
    if (alertEl) {
        var alertSpan = alertEl.querySelector('span');
        var lockMatch = alertSpan && alertSpan.textContent.match(/Too many failed(?: login)? attempts\. Please wait (\d+) seconds before trying again\./);
        if (lockMatch) {
            var remaining = parseInt(lockMatch[1], 10);
            var lockTimer = setInterval(function () {
                remaining -= 1;
                if (remaining <= 0) {
                    clearInterval(lockTimer);
                    alertEl.remove();
                } else {
                    alertSpan.textContent = 'Too many failed login attempts. Please wait ' + remaining + ' seconds before trying again.';
                }
            }, 1000);
        }
    }

    /* ---------- Query-param toasts ---------- */
    document.addEventListener('DOMContentLoaded', function () {
        var params = new URLSearchParams(window.location.search);
        if (params.get('msg') === 'logged_out') {
            showToast('You have been securely signed out of Capstone Nexus.', 'success', 'Signed Out');
        } else if (params.get('registered') === '1') {
            showToast('Your institutional account was created successfully. You can now sign in.', 'success', 'Account Ready');
        } else if (params.get('msg') === 'unauthenticated') {
            showToast('Please sign in to access your protected portal dashboard.', 'warning', 'Authentication Required');
        }
    });
})();
</script>
</body>
</html>