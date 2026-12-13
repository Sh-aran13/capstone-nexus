<?php
declare(strict_types=1);

$baseUrl = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
if ($baseUrl === '/') {
    $baseUrl = '';
}
$b = htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8');

/* ---------- Content (kept in arrays so the markup stays clean) ---------- */
$kpis = [
    ['100%',       'Rubric Compliance & Auditing',        ''],
    ['Live',       'Visibility-Aware Polling Alerts',     'sky'],
    ['4 Roles',    'Granular RBAC Enforced Policies',     'indigo'],
    ['12 Modules', 'Integrated Lifecycle Governance',     'emerald'],
];

$personas = [
    ['student',     '🎓', 'Students',             'Form multidisciplinary teams by roll number, manage live Kanban task boards, submit versioned documents, and track milestone grades.',                     'Register as Student'],
    ['faculty',     '👨‍🏫', 'Faculty Mentors',      'Supervise allocated teams within capacity quotas, define weighted milestones, log minutes of meetings, and issue targeted warnings.',                      'Register as Faculty'],
    ['coordinator', '🏛️', 'Project Coordinators', 'Manage active cycles, allocate faculty mentors, review initial proposals, orchestrate defense panels, and export accreditation CSVs.',                       'Register as Coordinator'],
    ['evaluator',   '⚖️', 'Project Evaluators',   'Inspect project portfolios and documentation, join defense jury sessions, and score presentations against criteria rubrics.',                              'Register as Evaluator'],
];

$sheetRoles = [
    ['student',     '🎓', 'Student',          'Form teams & submit your capstone'],
    ['faculty',     '👨‍🏫', 'Faculty Mentor',   'Guide teams & log feedback'],
    ['coordinator', '🏛️', 'Coordinator',      'Run cycles, proposals & reviews'],
    ['evaluator',   '⚖️', 'Evaluator',        'Score defenses with rubrics'],
];

$modules = [
    ['Authentication & RBAC',      'Bcrypt password hashing, brute-force rate-limiting, and server-enforced role access boundaries.'],
    ['Academic Cycles & Depts',    'Single active cycle enforcement, team size boundaries (2–4), and departmental cataloging.'],
    ['Teams & Faculty Allocation', 'Roll-number peer enrollment and guide mentorship workload capacity constraints.'],
    ['Proposal & Approval',        'Document versioning, problem statements, revision logs, and coordinator approvals.'],
    ['Project Workspace',          'Centralized project portal with abstracts, team rosters, guide profiles, and milestone timelines.'],
    ['Milestones & Tasks',         'Weighted milestone progress tracking, automated deadline alerts, and interactive Kanban boards.'],
    ['Document Repository',        'MIME-checked version preservation (SRS, source ZIPs, thesis reports) with secure access-controlled downloads.'],
    ['Meetings & Feedback',        'Minutes of meetings, student action items, and guide feedback threads with urgency markers.'],
    ['Reviews & Rubrics',          'Scheduled oral defense rounds, rubric criteria scoring bounds, and independent jury scorecards.'],
    ['Real-Time Polling',          'Tab-visibility-aware 20-second AJAX background polling and unobtrusive toast delivery.'],
    ['Health Analytics',           'Multi-factor risk evaluation (On Track, Needs Attention, Delayed) paired with interactive visual indicators.'],
    ['Reports & Audit History',    'Spreadsheet formula-injection safe CSV exports and immutable chronological audit logging.'],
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
    <meta name="description" content="Capstone Nexus connects students, faculty guides, coordinators and external juries across the complete capstone project lifecycle.">
    <title>Capstone Nexus — Institutional Project Governance & Evaluation Platform</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&family=Kelly+Slab&display=swap" rel="stylesheet">
    <script>document.documentElement.classList.add('js');</script>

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
            --card-bg: #FFFFFF;
            --text-primary: #27272A;
            --text-secondary: #71717A;
            --border-color: #E4E4E7;
            --success: #16A34A;
            --warning: #D97706;

            --font-brand: 'Kelly Slab', Georgia, serif;
            --font-app: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;

            --bg-base: var(--page-bg);
            --surface-glass: rgba(255, 255, 255, 0.82);
            --border-glass: rgba(255, 255, 255, 0.95);
            --border-subtle: var(--border-color);

            --text-heading: var(--charcoal-primary);
            --text-body: #52525B;
            --text-muted: var(--text-secondary);
            --text-sub: #3F3F46;

            --primary: var(--orange-primary);
            --primary-dark: var(--orange-hover);

            --shadow-subtle: 0 6px 20px -8px rgba(24, 24, 27, 0.10), 0 2px 6px -2px rgba(24, 24, 27, 0.04);
            --shadow-hover: 0 24px 42px -12px rgba(234, 88, 12, 0.22), 0 8px 18px -6px rgba(24, 24, 27, 0.06);
            --shadow-elevated: 0 32px 60px -16px rgba(24, 24, 27, 0.28);

            --header-h: 76px;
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
            overflow-x: hidden;
            position: relative;
            min-height: 100vh;
            min-height: 100dvh;
            -webkit-font-smoothing: antialiased;
        }
        body.sheet-open { overflow: hidden; touch-action: none; }

        a { color: inherit; }
        img, svg { max-width: 100%; }
        :focus-visible { outline: 3px solid rgba(234, 88, 12, 0.5); outline-offset: 3px; border-radius: 8px; }

        .skip-link {
            position: absolute; left: 12px; top: -60px; z-index: 5000;
            background: var(--charcoal-primary); color: #fff; padding: 10px 16px;
            border-radius: 10px; font-weight: 700; font-size: 0.85rem; text-decoration: none;
        }
        .skip-link:focus { top: calc(10px + var(--safe-top)); }

        /* ---------- Ambient mesh ---------- */
        .bg-mesh { position: fixed; inset: 0; z-index: -1; pointer-events: none; overflow: hidden; contain: strict; }
        .aurora-blob {
            position: absolute; border-radius: 50%; filter: blur(120px); opacity: 0.5;
            animation: pulse-aurora 18s infinite alternate ease-in-out; will-change: transform;
        }
        .blob-1 { top: -18%; left: 15%; width: 55vw; height: 55vw; background: radial-gradient(circle, rgba(56,189,248,.30) 0%, rgba(56,189,248,0) 70%); animation-duration: 20s; }
        .blob-2 { top: 35%; right: -12%; width: 48vw; height: 48vw; background: radial-gradient(circle, rgba(99,102,241,.16) 0%, rgba(99,102,241,0) 70%); animation-duration: 24s; animation-delay: -4s; }
        .blob-3 { bottom: -20%; left: -5%; width: 50vw; height: 50vw; background: radial-gradient(circle, rgba(234,88,12,.15) 0%, rgba(234,88,12,0) 70%); animation-duration: 26s; animation-delay: -9s; }
        .bg-grid {
            position: absolute; inset: 0;
            background-image:
                linear-gradient(rgba(234, 88, 12, 0.04) 1px, transparent 1px),
                linear-gradient(90deg, rgba(234, 88, 12, 0.04) 1px, transparent 1px);
            background-size: 56px 56px;
            -webkit-mask-image: radial-gradient(ellipse at 50% 30%, rgba(0,0,0,.9) 10%, transparent 70%);
            mask-image: radial-gradient(ellipse at 50% 30%, rgba(0,0,0,.9) 10%, transparent 70%);
        }
        @keyframes pulse-aurora {
            0%   { transform: scale(1) translate(0, 0); }
            50%  { transform: scale(1.08) translate(-20px, 25px); }
            100% { transform: scale(0.95) translate(25px, -15px); }
        }

        .container {
            width: 100%;
            max-width: 1280px;
            margin: 0 auto;
            padding: 0 28px;
            padding-left: max(28px, var(--safe-left));
            padding-right: max(28px, var(--safe-right));
        }

        /* ---------- Header ---------- */
        .landing-header {
            position: sticky; top: 0; z-index: 1000;
            padding-top: var(--safe-top);
            background: rgba(255, 255, 255, 0.8);
            -webkit-backdrop-filter: blur(18px);
            backdrop-filter: blur(18px);
            border-bottom: 1px solid rgba(228, 228, 231, 0.9);
            box-shadow: 0 6px 24px -12px rgba(24, 24, 27, 0.12);
        }
        .nav-wrapper { display: flex; align-items: center; justify-content: space-between; gap: 12px; height: var(--header-h); }

        .brand { display: flex; align-items: center; gap: 14px; text-decoration: none; min-width: 0; }
        .brand-badge {
            width: 46px; height: 46px; border-radius: 14px; flex-shrink: 0;
            background: linear-gradient(145deg, #F97316 0%, var(--orange-primary) 100%);
            display: flex; align-items: center; justify-content: center;
            font-family: var(--font-brand); font-size: 1.25rem; color: #fff;
            box-shadow: 0 8px 18px -6px rgba(234, 88, 12, 0.5);
            border: 1px solid rgba(255, 255, 255, 0.6);
            position: relative; overflow: hidden;
        }
        .brand-badge::after { content: ''; position: absolute; inset: 0; background: linear-gradient(145deg, rgba(255,255,255,.45), transparent 60%); }
        .brand-text { min-width: 0; }
        .brand-text h1 { font-family: var(--font-brand); font-size: 1.4rem; font-weight: 400; letter-spacing: 0.02em; color: var(--text-heading); line-height: 1.2; white-space: nowrap; }
        .brand-text p { font-size: 0.68rem; color: var(--primary); text-transform: uppercase; font-weight: 700; letter-spacing: 0.1em; white-space: nowrap; }

        .nav-actions { display: flex; align-items: center; gap: 12px; flex-shrink: 0; }

        .btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            min-height: 44px; padding: 11px 24px;
            font-family: var(--font-app); font-size: 0.92rem; font-weight: 700; line-height: 1.2;
            border-radius: 12px; text-decoration: none; cursor: pointer;
            border: 1px solid transparent;
            transition: transform .28s cubic-bezier(.16,1,.3,1), box-shadow .28s, background .28s, color .28s, border-color .28s;
            white-space: nowrap;
        }
        .btn:active { transform: scale(0.97); }
        .btn-primary {
            background: linear-gradient(135deg, #F97316 0%, var(--orange-primary) 55%, var(--orange-hover) 100%);
            color: #fff;
            box-shadow: 0 8px 22px -6px rgba(234, 88, 12, 0.5);
            border: 1px solid rgba(255, 255, 255, 0.3);
        }
        .btn-secondary {
            background: #fff; color: var(--text-sub);
            border: 1px solid var(--border-color);
            box-shadow: var(--shadow-subtle);
        }

        /* ---------- Register dropdown (desktop / tablet) ---------- */
        .register-dropdown { position: relative; display: inline-block; }
        .register-menu {
            opacity: 0; visibility: hidden; transform: translateY(10px) scale(0.97);
            position: absolute; top: 100%; right: 0; margin-top: 10px;
            background: rgba(255, 255, 255, 0.98);
            border: 1px solid var(--border-color);
            border-radius: 18px; width: 300px; max-width: calc(100vw - 24px);
            box-shadow: var(--shadow-elevated); padding: 12px; z-index: 100;
            transition: opacity .25s cubic-bezier(.16,1,.3,1), transform .25s cubic-bezier(.16,1,.3,1), visibility .25s;
        }
        .register-dropdown.open .register-menu,
        .register-dropdown:focus-within .register-menu { opacity: 1; visibility: visible; transform: translateY(0) scale(1); }
        .register-menu-item {
            display: flex; align-items: center; gap: 14px; min-height: 48px;
            padding: 10px 14px; border-radius: 12px; text-decoration: none;
            color: var(--text-sub); font-size: 0.9rem; font-weight: 600;
            transition: background .2s, color .2s, transform .2s;
        }
        .item-icon {
            width: 38px; height: 38px; font-size: 1.25rem; border-radius: 10px; flex-shrink: 0;
            background: var(--orange-bg); border: 1px solid rgba(234, 88, 12, 0.15);
            display: flex; align-items: center; justify-content: center;
        }

        /* ---------- Hero ---------- */
        .hero { padding: 96px 0 70px; text-align: center; position: relative; }
        .hero-pill {
            display: inline-flex; align-items: center; justify-content: center; gap: 10px;
            max-width: 100%;
            background: rgba(255, 255, 255, 0.9); color: var(--primary-dark);
            border: 1px solid rgba(234, 88, 12, 0.22);
            padding: 8px 22px; border-radius: 100px;
            font-size: 0.86rem; font-weight: 700; line-height: 1.35;
            box-shadow: 0 0 0 1px rgba(234, 88, 12, 0.06), 0 12px 28px -8px rgba(234, 88, 12, 0.18);
            margin-bottom: 28px;
            animation: float 5s ease-in-out infinite;
        }
        @keyframes float { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-5px); } }

        .hero-title {
            font-size: clamp(2.1rem, 6.4vw, 4.2rem);
            font-weight: 900; line-height: 1.12; letter-spacing: -0.04em;
            margin-bottom: 24px; color: var(--text-heading);
            text-wrap: balance;
        }
        .gradient-text {
            background: linear-gradient(135deg, #C2410C 0%, #EA580C 45%, #F59E0B 100%);
            -webkit-background-clip: text; background-clip: text;
            -webkit-text-fill-color: transparent; color: transparent;
            display: inline-block;
        }
        .hero-desc { font-size: 1.15rem; color: var(--text-body); max-width: 860px; margin: 0 auto 40px; line-height: 1.75; }
        .hero-actions { display: flex; align-items: center; justify-content: center; gap: 16px; flex-wrap: wrap; }
        .hero-actions .btn { padding: 15px 36px; font-size: 1.02rem; border-radius: 14px; min-height: 52px; }

        .kpi-container { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 22px; margin-top: 60px; }
        .kpi-card {
            background: var(--surface-glass); border: 1px solid var(--border-glass); border-radius: 20px;
            padding: 24px 22px; text-align: left; position: relative; overflow: hidden;
            -webkit-backdrop-filter: blur(16px); backdrop-filter: blur(16px);
            box-shadow: var(--shadow-subtle);
            transition: transform .3s cubic-bezier(.16,1,.3,1), box-shadow .3s, border-color .3s, background .3s;
        }
        .kpi-card::before { content: ''; position: absolute; top: 0; left: 0; width: 4px; height: 100%; background: var(--primary); }
        .kpi-card.sky::before { background: #38bdf8; }
        .kpi-card.indigo::before { background: var(--charcoal-tertiary); }
        .kpi-card.emerald::before { background: var(--success); }
        .kpi-value { font-size: 1.9rem; font-weight: 800; color: var(--text-heading); margin-bottom: 2px; letter-spacing: -0.02em; }
        .kpi-label { font-size: 0.85rem; color: var(--text-body); font-weight: 500; line-height: 1.4; }

        /* ---------- Sections ---------- */
        section[id] { scroll-margin-top: calc(var(--header-h) + var(--safe-top) + 12px); }
        #home { scroll-margin-top: 0; }

        .roles-section { padding: 70px 0 90px; }
        .section-header { text-align: center; margin-bottom: 52px; }
        .section-badge { color: var(--primary); font-size: 0.8rem; font-weight: 800; letter-spacing: 0.14em; text-transform: uppercase; margin-bottom: 12px; display: block; }
        .section-header h2 { font-size: clamp(1.6rem, 4.6vw, 2.6rem); font-weight: 800; color: var(--text-heading); letter-spacing: -0.03em; line-height: 1.18; margin-bottom: 14px; text-wrap: balance; }
        .section-header p { font-size: 1.04rem; color: var(--text-body); max-width: 650px; margin: 0 auto; }

        .persona-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr)); gap: 26px; }
        .persona-card {
            background: var(--surface-glass); border: 1px solid var(--border-glass); border-radius: 24px;
            padding: 34px 28px; position: relative; overflow: hidden;
            display: flex; flex-direction: column; justify-content: space-between;
            -webkit-backdrop-filter: blur(18px); backdrop-filter: blur(18px);
            box-shadow: var(--shadow-subtle);
            transition: transform .35s cubic-bezier(.16,1,.3,1), box-shadow .35s, border-color .35s, background .35s;
        }
        .persona-card::after { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 2px; background: linear-gradient(90deg, transparent, rgba(234, 88, 12, 0.55), transparent); }
        .persona-icon-wrapper {
            width: 60px; height: 60px; border-radius: 18px; margin-bottom: 22px; font-size: 1.8rem;
            background: var(--orange-bg); border: 1px solid rgba(234, 88, 12, 0.18);
            display: flex; align-items: center; justify-content: center;
        }
        .persona-card h3 { font-size: 1.35rem; font-weight: 800; color: var(--text-heading); margin-bottom: 12px; letter-spacing: -0.01em; }
        .persona-card p { font-size: 0.93rem; color: var(--text-body); line-height: 1.65; margin-bottom: 26px; flex-grow: 1; }
        .persona-link {
            display: inline-flex; align-items: center; gap: 8px; min-height: 44px;
            font-size: 0.93rem; font-weight: 700; color: var(--primary); text-decoration: none;
            transition: gap .2s ease, color .2s ease;
        }

        .features-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr)); gap: 24px; margin-bottom: 100px; }
        .feature-box {
            background: var(--surface-glass); border: 1px solid var(--border-glass); border-radius: 20px;
            padding: 28px; position: relative;
            -webkit-backdrop-filter: blur(16px); backdrop-filter: blur(16px);
            box-shadow: var(--shadow-subtle);
            transition: transform .3s cubic-bezier(.16,1,.3,1), box-shadow .3s, border-color .3s, background .3s;
        }
        .feature-num {
            display: inline-block; font-size: 0.7rem; font-weight: 800; color: var(--primary);
            background: var(--orange-bg); padding: 4px 12px; border-radius: 8px;
            letter-spacing: 0.1em; margin-bottom: 14px; border: 1px solid rgba(234, 88, 12, 0.22);
        }
        .feature-box h4 { font-size: 1.15rem; font-weight: 800; color: var(--text-heading); margin-bottom: 10px; letter-spacing: -0.01em; }
        .feature-box p { font-size: 0.9rem; color: var(--text-body); line-height: 1.65; }

        /* ---------- Footer ---------- */
        footer {
            border-top: 1px solid var(--border-color);
            padding: 42px 0; text-align: center; font-size: 0.92rem; color: var(--text-muted);
            background: rgba(255, 255, 255, 0.75);
            -webkit-backdrop-filter: blur(18px); backdrop-filter: blur(18px);
        }
        footer .foot-brand { font-family: var(--font-brand); font-size: 1.1rem; color: var(--text-heading); display: block; margin-bottom: 6px; }

        /* ---------- Reveal on scroll (only when JS is running) ---------- */
        .js .reveal { opacity: 0; transform: translateY(18px); transition: opacity .6s cubic-bezier(.16,1,.3,1), transform .6s cubic-bezier(.16,1,.3,1); }
        .js .reveal.in { opacity: 1; transform: none; }

        /* ---------- Bottom dock + sheet (hidden on large screens) ---------- */
        .mobile-bottom-nav { display: none; }
        .sheet-overlay {
            position: fixed; inset: 0; z-index: 1200;
            background: rgba(24, 24, 27, 0.55);
            -webkit-backdrop-filter: blur(6px); backdrop-filter: blur(6px);
            display: flex; align-items: flex-end; justify-content: center;
            opacity: 0; visibility: hidden;
            transition: opacity .28s ease, visibility .28s;
        }
        .sheet-overlay.active { opacity: 1; visibility: visible; }
        .sheet {
            position: relative; width: 100%; max-width: 520px;
            background: #fff; border-radius: 26px 26px 0 0;
            padding: 22px 18px calc(18px + var(--safe-bottom));
            max-height: 86vh; max-height: 86dvh; overflow-y: auto; overscroll-behavior: contain;
            box-shadow: 0 -20px 60px -10px rgba(24, 24, 27, 0.35);
            transform: translateY(100%); transition: transform .32s cubic-bezier(.16,1,.3,1);
        }
        .sheet-overlay.active .sheet { transform: translateY(0); }
        .sheet::before { content: ''; position: absolute; top: 8px; left: 50%; width: 42px; height: 4px; margin-left: -21px; border-radius: 4px; background: #D4D4D8; }
        .sheet-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 8px 4px 14px; }
        .sheet-head h3 { font-size: 1.15rem; font-weight: 800; color: var(--text-heading); letter-spacing: -0.01em; }
        .sheet-head p { font-size: 0.8rem; color: var(--text-muted); }
        .sheet-close {
            width: 40px; height: 40px; border-radius: 12px; border: 1px solid var(--border-color);
            background: #fff; color: var(--text-sub); font-size: 1.3rem; line-height: 1; cursor: pointer; flex-shrink: 0;
        }
        .sheet-list { display: flex; flex-direction: column; gap: 8px; }
        .sheet-item {
            display: flex; align-items: center; gap: 14px; min-height: 64px; padding: 12px 14px;
            border-radius: 16px; text-decoration: none; background: #FAFAF9; border: 1px solid var(--border-color);
            transition: background .2s, border-color .2s, transform .15s;
        }
        .sheet-item:active { transform: scale(0.98); background: var(--orange-bg); border-color: rgba(234, 88, 12, 0.35); }
        .sheet-item .item-icon { width: 44px; height: 44px; font-size: 1.4rem; }
        .sheet-item strong { display: block; font-size: 0.96rem; color: var(--text-heading); font-weight: 700; line-height: 1.25; }
        .sheet-item span.sub { display: block; font-size: 0.78rem; color: var(--text-muted); line-height: 1.35; }
        .sheet-item .chev { margin-left: auto; color: var(--orange-primary); flex-shrink: 0; }

        /* ---------- Hover (real hover devices only) ---------- */
        @media (hover: hover) and (pointer: fine) {
            .register-dropdown:hover .register-menu { opacity: 1; visibility: visible; transform: translateY(0) scale(1); }
            .register-menu-item:hover { background: var(--orange-bg); color: var(--primary); transform: translateX(4px); }
            .btn-primary:hover { box-shadow: 0 14px 30px -6px rgba(234, 88, 12, 0.6); transform: translateY(-2px); background: linear-gradient(135deg, #EA580C 0%, #C2410C 100%); }
            .btn-secondary:hover { color: var(--primary); border-color: rgba(234, 88, 12, 0.45); box-shadow: var(--shadow-hover); transform: translateY(-2px); }
            .kpi-card:hover { background: #fff; border-color: rgba(234, 88, 12, 0.4); transform: translateY(-4px); box-shadow: var(--shadow-hover); }
            .persona-card:hover { background: #fff; border-color: rgba(234, 88, 12, 0.4); transform: translateY(-7px); box-shadow: var(--shadow-hover); }
            .persona-card:hover .persona-link { color: var(--primary-dark); gap: 12px; }
            .feature-box:hover { background: #fff; border-color: rgba(234, 88, 12, 0.35); transform: translateY(-5px); box-shadow: var(--shadow-hover); }
            .sheet-item:hover { background: var(--orange-bg); border-color: rgba(234, 88, 12, 0.35); }
        }

        /* ---------- Tablet ---------- */
        @media (max-width: 1000px) {
            .hero { padding: 72px 0 56px; }
            .hero-desc { font-size: 1.06rem; }
        }

        @media (max-width: 900px) {
            :root { --header-h: 64px; }

            /* lighter effects for smooth scrolling on mid-range Android */
            .landing-header, .kpi-card, .persona-card, .feature-box, footer {
                -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px);
            }
            .aurora-blob { filter: blur(70px); }
            .blob-3 { display: none; }
            .bg-grid { background-size: 40px 40px; }

            body { padding-bottom: calc(92px + var(--safe-bottom)); }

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
            }
            .mobile-nav-item {
                flex: 1 1 0; min-width: 0;
                display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 3px;
                padding: 4px 2px; border: none; border-radius: 18px;
                background: transparent; color: #A1A1AA; cursor: pointer;
                font-family: var(--font-app); font-size: 0.66rem; font-weight: 600; letter-spacing: 0.01em;
                text-decoration: none;
                transition: color .2s ease, background .25s ease, transform .15s ease, box-shadow .25s ease;
            }
            .mobile-nav-item svg { flex-shrink: 0; transition: transform .2s ease; }
            .mobile-nav-item .lbl { max-width: 100%; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; line-height: 1.1; }
            .mobile-nav-item:active { transform: scale(0.93); }
            .mobile-nav-item.active {
                color: #fff; font-weight: 700;
                background: linear-gradient(135deg, #F97316 0%, var(--orange-primary) 100%);
                box-shadow: 0 6px 16px rgba(234, 88, 12, 0.45);
            }
            .mobile-nav-item.active svg { transform: translateY(-1px) scale(1.1); }
        }

        /* ---------- Phones ---------- */
        @media (max-width: 700px) {
            .container { padding-left: max(16px, var(--safe-left)); padding-right: max(16px, var(--safe-right)); }

            /* Header: compact brand + single Sign In button (Register lives in the dock) */
            .nav-wrapper { gap: 8px; }
            .brand { gap: 10px; }
            .brand-badge { width: 40px; height: 40px; border-radius: 12px; font-size: 1.05rem; }
            .brand-text h1 { font-size: 1.12rem; }
            .brand-text p { font-size: 0.56rem; letter-spacing: 0.07em; }
            .register-dropdown { display: none; }
            .nav-actions .btn-primary { min-height: 40px; padding: 8px 16px; font-size: 0.84rem; border-radius: 11px; }
            .nav-actions .btn-primary .long { display: none; }

            /* Hero */
            .hero { padding: 30px 0 26px; }
            .hero-pill { font-size: 0.74rem; padding: 7px 14px; margin-bottom: 18px; border-radius: 16px; }
            .hero-title { margin-bottom: 14px; letter-spacing: -0.035em; }
            .hero-title br { display: none; }
            .hero-desc { font-size: 0.96rem; line-height: 1.65; margin-bottom: 24px; }
            .hero-actions { flex-direction: column; gap: 10px; }
            .hero-actions .btn { width: 100%; padding: 14px 20px; font-size: 0.98rem; white-space: normal; text-align: center; }

            .kpi-container { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-top: 28px; }
            .kpi-card { padding: 14px 14px 14px 16px; border-radius: 16px; }
            .kpi-value { font-size: 1.3rem; }
            .kpi-label { font-size: 0.74rem; }

            /* Sections */
            .roles-section { padding: 40px 0 50px; }
            .section-header { margin-bottom: 26px; }
            .section-header p { font-size: 0.94rem; }

            .persona-grid, .features-grid { grid-template-columns: minmax(0, 1fr); gap: 14px; }
            .persona-card { padding: 20px 18px; border-radius: 20px; }
            .persona-icon-wrapper { width: 50px; height: 50px; border-radius: 15px; font-size: 1.5rem; margin-bottom: 14px; }
            .persona-card h3 { font-size: 1.15rem; margin-bottom: 8px; }
            .persona-card p { font-size: 0.9rem; margin-bottom: 14px; }
            .persona-link {
                width: 100%; justify-content: space-between;
                padding: 10px 14px; border-radius: 12px;
                background: var(--orange-bg); border: 1px solid rgba(234, 88, 12, 0.2);
            }

            .features-grid { margin-bottom: 56px; }
            .feature-box { padding: 18px; border-radius: 16px; }
            .feature-num { margin-bottom: 10px; }
            .feature-box h4 { font-size: 1.04rem; margin-bottom: 6px; }
            .feature-box p { font-size: 0.88rem; line-height: 1.6; }

            footer { padding: 28px 0 calc(100px + var(--safe-bottom)); font-size: 0.8rem; }
            footer .container { padding-left: 20px; padding-right: 20px; }
        }

        @media (max-width: 360px) {
            .brand-text p { display: none; }
            .mobile-nav-item { font-size: 0.6rem; }
            .hero-title { font-size: 1.95rem; }
            .kpi-container { grid-template-columns: minmax(0, 1fr); }
        }

        @media (max-height: 480px) and (orientation: landscape) {
            .mobile-bottom-nav { height: 54px; bottom: calc(6px + var(--safe-bottom)); }
            .mobile-nav-item:not(.active) .lbl { display: none; }
            .mobile-nav-item { flex-direction: row; gap: 6px; }
            .hero { padding: 24px 0; }
        }

        @media (prefers-reduced-motion: reduce) {
            html { scroll-behavior: auto; }
            .aurora-blob, .hero-pill { animation: none; }
            .js .reveal { opacity: 1; transform: none; transition: none; }
            * { transition-duration: 0.01ms !important; }
        }
    </style>
</head>
<body>

<a href="#roles" class="skip-link">Skip to content</a>

<!-- Ambient Animated Light Mesh Backdrop -->
<div class="bg-mesh" aria-hidden="true">
    <div class="bg-grid"></div>
    <div class="aurora-blob blob-1"></div>
    <div class="aurora-blob blob-2"></div>
    <div class="aurora-blob blob-3"></div>
</div>

<header class="landing-header">
    <div class="container nav-wrapper">
        <a href="<?= $b ?>/index.php" class="brand" aria-label="Capstone Nexus home">
            <div class="brand-badge">CN</div>
            <div class="brand-text">
                <h1>Capstone Nexus</h1>
                <p>Institutional Project Platform</p>
            </div>
        </a>

        <div class="nav-actions">
            <!-- Role Registration Dropdown (desktop / tablet) -->
            <div class="register-dropdown" id="registerDropdown">
                <button type="button" class="btn btn-secondary" id="registerToggle" aria-haspopup="true" aria-expanded="false">
                    <span>Role Registration</span>
                    <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7"/></svg>
                </button>
                <div class="register-menu">
                    <?php foreach ($sheetRoles as [$key, $icon, $label]): ?>
                        <a href="<?= $b ?>/register.php?role=<?= h($key) ?>" class="register-menu-item">
                            <span class="item-icon"><?= $icon ?></span>
                            <div><?= h($label) ?> Registration</div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <a href="<?= $b ?>/login.php" class="btn btn-primary">
                <span>Sign In<span class="long"> to Portal</span></span> <span aria-hidden="true">&rarr;</span>
            </a>
        </div>
    </div>
</header>

<main class="container">
    <section class="hero" id="home">
        <div class="hero-pill reveal">
            <span>🛡️ Enterprise Capstone Monitoring &amp; Evaluation Ecosystem</span>
        </div>
        <h1 class="hero-title reveal">
            Academic Project Governance,<br>
            <span class="gradient-text">Seamlessly Unified.</span>
        </h1>
        <p class="hero-desc reveal">
            Capstone Nexus connects undergraduate and postgraduate students, faculty guides, coordinators, and external juries across the complete project lifecycle—from proposal review to rubric evaluations and accredited telemetry.
        </p>

        <div class="hero-actions reveal">
            <a href="<?= $b ?>/login.php" class="btn btn-primary">Launch Portal (Demo Auto-Fill) &rarr;</a>
            <a href="<?= $b ?>/register.php?role=student" class="btn btn-secondary">Register Student Account</a>
        </div>

        <!-- KPI Telemetry Badges -->
        <div class="kpi-container">
            <?php foreach ($kpis as [$value, $label, $tone]): ?>
                <div class="kpi-card <?= h($tone) ?> reveal">
                    <div class="kpi-value"><?= h($value) ?></div>
                    <div class="kpi-label"><?= h($label) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- Role Personas Section -->
    <section class="roles-section" id="roles">
        <div class="section-header reveal">
            <span class="section-badge">System Personas</span>
            <h2>Engineered for Every Academic Stakeholder</h2>
            <p>Tailored access controls, live health analytics, and frictionless workflows designed specifically for university capstones.</p>
        </div>

        <div class="persona-grid">
            <?php foreach ($personas as [$key, $icon, $title, $desc, $cta]): ?>
                <div class="persona-card reveal">
                    <div>
                        <div class="persona-icon-wrapper" aria-hidden="true"><?= $icon ?></div>
                        <h3><?= h($title) ?></h3>
                        <p><?= h($desc) ?></p>
                    </div>
                    <a href="<?= $b ?>/register.php?role=<?= h($key) ?>" class="persona-link"><?= h($cta) ?> <span aria-hidden="true">&rarr;</span></a>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- 12-Module Architecture Grid -->
    <section id="features">
        <div class="section-header reveal">
            <span class="section-badge">Architecture</span>
            <h2>The Complete 12-Module Lifecycle</h2>
            <p>Built strictly in compliance with high-performance institutional project governance specifications.</p>
        </div>

        <div class="features-grid">
            <?php foreach ($modules as $i => [$title, $desc]): ?>
                <div class="feature-box reveal">
                    <div class="feature-num">Module <?= str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT) ?></div>
                    <h4><?= h($title) ?></h4>
                    <p><?= h($desc) ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
</main>

<footer>
    <div class="container">
        <span class="foot-brand">Capstone Nexus</span>
        &copy; <?= date('Y') ?> Institutional Project Supervision &amp; Evaluation Platform. Built with PHP 8.2 &amp; PostgreSQL 15.
    </div>
</footer>

<!-- Android-style floating bottom dock -->
<nav class="mobile-bottom-nav" id="mobileBottomNav" aria-label="Quick navigation">
    <a href="#home" class="mobile-nav-item active" data-target="home">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 11l9-8 9 8v9a1 1 0 01-1 1h-5v-6h-6v6H4a1 1 0 01-1-1z"/></svg>
        <span class="lbl">Home</span>
    </a>
    <a href="#roles" class="mobile-nav-item" data-target="roles">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2M9 11a4 4 0 100-8 4 4 0 000 8zM23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/></svg>
        <span class="lbl">Roles</span>
    </a>
    <a href="#features" class="mobile-nav-item" data-target="features">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z"/></svg>
        <span class="lbl">Modules</span>
    </a>
    <a href="<?= $b ?>/login.php" class="mobile-nav-item">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 012 2v14a2 2 0 01-2 2h-4M10 17l5-5-5-5M15 12H3"/></svg>
        <span class="lbl">Sign In</span>
    </a>
    <button type="button" class="mobile-nav-item" id="openRegisterSheet" aria-haspopup="dialog" aria-controls="registerSheet">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2M8.5 11a4 4 0 100-8 4 4 0 000 8zM20 8v6M23 11h-6"/></svg>
        <span class="lbl">Register</span>
    </button>
</nav>

<!-- Role registration bottom sheet (mobile) -->
<div class="sheet-overlay" id="registerSheet" role="dialog" aria-modal="true" aria-labelledby="sheetTitle">
    <div class="sheet">
        <div class="sheet-head">
            <div>
                <h3 id="sheetTitle">Create your account</h3>
                <p>Choose your role to get started</p>
            </div>
            <button type="button" class="sheet-close" id="closeRegisterSheet" aria-label="Close">&times;</button>
        </div>
        <div class="sheet-list">
            <?php foreach ($sheetRoles as [$key, $icon, $label, $sub]): ?>
                <a href="<?= $b ?>/register.php?role=<?= h($key) ?>" class="sheet-item">
                    <span class="item-icon" aria-hidden="true"><?= $icon ?></span>
                    <div>
                        <strong><?= h($label) ?></strong>
                        <span class="sub"><?= h($sub) ?></span>
                    </div>
                    <svg class="chev" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';

    /* ---- Register dropdown: tap/click toggle (hover alone fails on touch) ---- */
    var dd = document.getElementById('registerDropdown');
    var ddBtn = document.getElementById('registerToggle');
    if (dd && ddBtn) {
        var setDd = function (open) {
            dd.classList.toggle('open', open);
            ddBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        };
        ddBtn.addEventListener('click', function (e) { e.stopPropagation(); setDd(!dd.classList.contains('open')); });
        document.addEventListener('click', function (e) { if (!dd.contains(e.target)) { setDd(false); } });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { setDd(false); } });
    }

    /* ---- Register bottom sheet ---- */
    var sheet = document.getElementById('registerSheet');
    var openBtn = document.getElementById('openRegisterSheet');
    var closeBtn = document.getElementById('closeRegisterSheet');
    if (sheet && openBtn) {
        var setSheet = function (open) {
            sheet.classList.toggle('active', open);
            document.body.classList.toggle('sheet-open', open);
            if (open && closeBtn) { closeBtn.focus({ preventScroll: true }); }
            if (!open) { openBtn.focus({ preventScroll: true }); }
        };
        openBtn.addEventListener('click', function () { setSheet(true); });
        if (closeBtn) { closeBtn.addEventListener('click', function () { setSheet(false); }); }
        sheet.addEventListener('click', function (e) { if (e.target === sheet) { setSheet(false); } });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && sheet.classList.contains('active')) { setSheet(false); } });
        window.addEventListener('resize', function () { if (window.innerWidth > 900 && sheet.classList.contains('active')) { setSheet(false); } });
    }

    /* ---- Scroll spy for the dock (Home / Roles / Modules) ---- */
    var items = document.querySelectorAll('.mobile-nav-item[data-target]');
    if ('IntersectionObserver' in window && items.length) {
        var setActive = function (id) {
            items.forEach(function (a) { a.classList.toggle('active', a.getAttribute('data-target') === id); });
        };
        var spy = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) { if (en.isIntersecting) { setActive(en.target.id); } });
        }, { rootMargin: '-40% 0px -55% 0px', threshold: 0 });
        ['home', 'roles', 'features'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) { spy.observe(el); }
        });
    }

    /* ---- Reveal on scroll ---- */
    var reveals = document.querySelectorAll('.reveal');
    if ('IntersectionObserver' in window && reveals.length) {
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (en.isIntersecting) { en.target.classList.add('in'); io.unobserve(en.target); }
            });
        }, { rootMargin: '0px 0px -8% 0px', threshold: 0.05 });
        reveals.forEach(function (el, i) {
            el.style.transitionDelay = ((i % 4) * 60) + 'ms';
            io.observe(el);
        });
    } else {
        reveals.forEach(function (el) { el.classList.add('in'); });
    }
})();
</script>

</body>
</html>