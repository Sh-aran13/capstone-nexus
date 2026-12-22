<?php
/**
 * Capstone Nexus - Shared UI Header and Navigation Shell
 * Responsive design system: charcoal + orange institutional theme, frosted glass,
 * slide-in mobile drawer, Android-style bottom navigation, bottom-sheet modals,
 * and safe-area aware layout.
 */

declare(strict_types=1);
date_default_timezone_set('Asia/Kolkata');

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
}

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/functions.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Utils\Functions;

$user = Auth::user();
$role = $user['role_name'] ?? 'guest';
$pageTitle = $pageTitle ?? 'Capstone Nexus - Academic Supervision & Evaluation';
$csrfToken = Csrf::getToken();
$baseUrl = Functions::baseUrl();

// Detect active navigation link
$currentScript = basename($_SERVER['PHP_SELF']);

/**
 * Inline SVG icon helper (stroke icons, inherit currentColor).
 */
if (!function_exists('nxIcon')) {
    function nxIcon(string $name, int $size = 18): string
    {
        static $paths = [
            'home'      => 'M3 11l9-8 9 8v9a1 1 0 01-1 1h-5v-6h-6v6H4a1 1 0 01-1-1z',
            'users'     => 'M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2M9 11a4 4 0 100-8 4 4 0 000 8zM23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75',
            'building'  => 'M3 21h18M5 21V7l7-4 7 4v14M9 9h2M13 9h2M9 13h2M13 13h2M10 21v-4h4v4',
            'calendar'  => 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 012 2v14a2 2 0 01-2 2H5a2 2 0 01-2-2V6a2 2 0 012-2z',
            'shield'    => 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z',
            'file'      => 'M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8zM14 2v6h6M8 13h8M8 17h8',
            'folder'    => 'M22 19a2 2 0 01-2 2H4a2 2 0 01-2-2V5a2 2 0 012-2h5l2 3h9a2 2 0 012 2z',
            'check'     => 'M9 11l3 3L22 4M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11',
            'chart'     => 'M18 20V10M12 20V4M6 20v-6',
            'usercheck' => 'M16 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2M8.5 11a4 4 0 100-8 4 4 0 000 8zM17 11l2 2 4-4',
            'clipboard' => 'M16 4h2a2 2 0 012 2v14a2 2 0 01-2 2H6a2 2 0 01-2-2V6a2 2 0 012-2h2M9 2h6a1 1 0 011 1v2a1 1 0 01-1 1H9a1 1 0 01-1-1V3a1 1 0 011-1z',
            'chat'      => 'M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z',
            'upload'    => 'M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M17 8l-5-5-5 5M12 3v12',
            'layout'    => 'M3 3h7v9H3zM14 3h7v5h-7zM14 12h7v9h-7zM3 16h7v5H3z',
            'flag'      => 'M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1zM4 22v-7',
            'clock'     => 'M12 22a10 10 0 100-20 10 10 0 000 20zM12 6v6l4 2',
            'menu'      => 'M3 6h18M3 12h18M3 18h18',
            'grid'      => 'M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z',
            'bell'      => 'M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 00-4-5.66V5a2 2 0 10-4 0v.34C7.67 6.16 6 8.39 6 11v3.2c0 .53-.21 1.04-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9',
            'logout'    => 'M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1',
            'x'         => 'M18 6L6 18M6 6l12 12',
        ];
        $d = $paths[$name] ?? $paths['grid'];
        return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
             . 'stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
             . '<path d="' . $d . '"/></svg>';
    }
}

/**
 * Navigation map per role.
 * item = [file, full label, short (bottom-nav) label, icon]
 * bottom = indexes of the items shown in the mobile bottom bar.
 */
$navMap = [
    'admin' => [
        'title' => 'Administration', 'dir' => 'admin', 'bottom' => [0, 1, 3, 4],
        'items' => [
            ['dashboard.php',       'Dashboard',        'Home',   'home'],
            ['users.php',           'User Management',  'Users',  'users'],
            ['departments.php',     'Departments',      'Depts',  'building'],
            ['academic_cycles.php', 'Academic Cycles',  'Cycles', 'calendar'],
            ['audit_logs.php',      'Audit Logs',       'Logs',   'shield'],
        ],
    ],
    'coordinator' => [
        'title' => 'Project Coordination', 'dir' => 'coordinator', 'bottom' => [0, 1, 2, 5],
        'items' => [
            ['dashboard.php',        'Dashboard',             'Home',      'home'],
            ['proposals.php',        'Proposals & Approvals', 'Proposals', 'check'],
            ['projects.php',         'Active Projects',       'Projects',  'folder'],
            ['guide_allocation.php', 'Guide Allocation',      'Guides',    'usercheck'],
            ['review_schedule.php',  'Reviews & Rubrics',     'Reviews',   'clipboard'],
            ['reports.php',          'Reports & Analytics',   'Reports',   'chart'],
        ],
    ],
    'faculty' => [
        'title' => 'Faculty Supervision', 'dir' => 'faculty', 'bottom' => [0, 1, 2, 3],
        'items' => [
            ['dashboard.php',  'Dashboard',               'Home',       'home'],
            ['projects.php',   'Allocated Projects',      'Projects',   'folder'],
            ['milestones.php', 'Milestones & Submissions','Milestones', 'flag'],
            ['meetings.php',   'Guide Meetings',          'Meetings',   'calendar'],
            ['feedback.php',   'Feedback & Reviews',      'Feedback',   'chat'],
            ['documents.php',  'Project Documents',       'Docs',       'file'],
        ],
    ],
    'student' => [
        'title' => 'Student Workspace', 'dir' => 'student', 'bottom' => [0, 4, 5, 6],
        'items' => [
            ['dashboard.php',        'Dashboard',              'Home',     'home'],
            ['team.php',             'My Team',                'Team',     'users'],
            ['proposal.php',         'Project Proposal',       'Proposal', 'file'],
            ['workspace.php',        'Workspace & Overview',   'Overview', 'layout'],
            ['milestones.php',       'Milestones & Tasks',     'Tasks',    'flag'],
            ['documents.php',        'Document Repository',    'Docs',     'folder'],
            ['meetings.php',         'Meetings & Feedback',    'Meetings', 'chat'],
            ['final_submission.php', 'Final Submission',       'Submit',   'upload'],
        ],
    ],
    'evaluator' => [
        'title' => 'Evaluation Portal', 'dir' => 'evaluator', 'bottom' => [0, 1, 2],
        'items' => [
            ['dashboard.php', 'Dashboard',          'Home',    'home'],
            ['schedule.php',  'Assigned Reviews',   'Reviews', 'clipboard'],
            ['history.php',   'Evaluation History', 'History', 'clock'],
        ],
    ],
];

$nav = $navMap[$role] ?? null;
$userName = (string)($user['name'] ?? 'User');
$userInitial = function_exists('mb_substr')
    ? mb_strtoupper(mb_substr($userName, 0, 1))
    : strtoupper(substr($userName, 0, 1));
$roleLabel = (string)($user['role_display'] ?? ucfirst((string)$role));
$hour = (int)date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#18181B">
    <meta name="color-scheme" content="light">
    <meta name="mobile-web-app-capable" content="yes">
    <title><?= htmlspecialchars($pageTitle) ?> | Capstone Nexus</title>
    <!-- Google Fonts: Kelly Slab (Brand) & Inter (Application) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Kelly+Slab&display=swap" rel="stylesheet">
    <!-- Chart.js CDN for visual analytics -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <style>
        :root {
            /* Colour system: Charcoal + Orange + White */
            --charcoal-primary: #18181B;
            --charcoal-secondary: #27272A;
            --charcoal-tertiary: #3F3F46;
            --orange-primary: #EA580C;
            --orange-hover: #C2410C;
            --orange-light: #FDBA74;
            --orange-bg: #FFF7ED;
            --page-bg: #F4F1ED;
            --card-bg: #FFFFFF;
            --text-primary: #27272A;
            --text-secondary: #71717A;
            --border-color: #E4E4E7;
            --success: #16A34A;
            --warning: #D97706;
            --error: #DC2626;
            --info: #2563EB;

            --font-brand: 'Kelly Slab', Georgia, serif;
            --font-app: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;

            /* Legacy token aliases (other pages depend on these) */
            --bg-base: var(--page-bg);
            --bg-card: var(--card-bg);
            --surface-glass: var(--card-bg);
            --surface-glass-hover: #FFFFFF;
            --surface-solid: var(--card-bg);
            --border-glass: var(--border-color);
            --border-subtle: var(--border-color);
            --border-highlight: rgba(234, 88, 12, 0.35);

            --text-heading: var(--charcoal-primary);
            --text-body: var(--text-primary);
            --text-muted: var(--text-secondary);
            --text-sub: #52525B;

            --primary: var(--orange-primary);
            --primary-light: var(--orange-light);
            --primary-dark: var(--orange-hover);
            --accent: var(--orange-primary);
            --accent-glow: rgba(234, 88, 12, 0.22);
            --indigo-accent: var(--charcoal-tertiary);

            --success-bg: #DCFCE7;
            --warning-bg: #FEF3C7;
            --danger: var(--error);
            --danger-bg: #FEE2E2;

            /* Standardized Design Token Aliases */
            --color-background: var(--page-bg);
            --color-sidebar: var(--charcoal-primary);
            --color-primary: var(--orange-primary);
            --color-primary-hover: var(--orange-hover);
            --color-card: var(--card-bg);
            --color-text: var(--text-primary);
            --color-text-muted: var(--text-secondary);
            --color-border: var(--border-color);
            --color-success: var(--success);
            --color-warning: var(--warning);
            --color-danger: var(--error);
            --color-info: var(--info);
            --info-bg: #DBEAFE;

            --radius-sm: 8px;
            --radius-md: 12px;
            --radius-lg: 16px;
            --radius-xl: 20px;
            --shadow-subtle: 0 1px 3px rgba(24, 24, 27, 0.06), 0 1px 2px rgba(24, 24, 27, 0.04);
            --shadow-hover: 0 10px 24px -6px rgba(24, 24, 27, 0.12), 0 4px 10px -3px rgba(24, 24, 27, 0.06);
            --shadow-card: 0 1px 3px rgba(24, 24, 27, 0.06), 0 0 0 1px var(--border-color);
            --shadow-drawer: 0 20px 45px -12px rgba(24, 24, 27, 0.22);
            --transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);

            --sidebar-w: 270px;
            --navbar-h: 72px;
            --safe-top: env(safe-area-inset-top, 0px);
            --safe-right: env(safe-area-inset-right, 0px);
            --safe-bottom: env(safe-area-inset-bottom, 0px);
            --safe-left: env(safe-area-inset-left, 0px);
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        html {
            -webkit-text-size-adjust: 100%;
            text-size-adjust: 100%;
            -webkit-tap-highlight-color: transparent;
            scroll-behavior: smooth;
        }

        body {
            font-family: var(--font-app);
            background-color: var(--bg-base);
            color: var(--text-body);
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            flex-direction: column;
            line-height: 1.5;
            -webkit-font-smoothing: antialiased;
            overflow-x: hidden;
            position: relative;
        }

        body.nav-open { overflow: hidden; touch-action: none; }

        img, svg, video, canvas { max-width: 100%; }

        a { color: var(--primary); text-decoration: none; transition: var(--transition); }
        a:hover { color: var(--primary-dark); }

        :focus-visible { outline: 3px solid rgba(234, 88, 12, 0.45); outline-offset: 2px; border-radius: 6px; }

        .skip-link {
            position: absolute;
            left: 12px;
            top: -60px;
            background: var(--charcoal-primary);
            color: #fff;
            padding: 10px 16px;
            border-radius: 10px;
            z-index: 20000;
            font-weight: 700;
            font-size: 0.85rem;
        }
        .skip-link:focus { top: calc(10px + var(--safe-top)); color: #fff; }

        /* ---------- Ambient mesh ---------- */
        .bg-mesh-canvas {
            position: fixed;
            inset: 0;
            z-index: -1;
            pointer-events: none;
            overflow: hidden;
            contain: strict;
        }
        .aurora-blob {
            position: absolute;
            border-radius: 50%;
            filter: blur(100px);
            opacity: 0.62;
            animation: pulse-aurora 14s infinite alternate cubic-bezier(0.4, 0, 0.2, 1);
            will-change: transform;
        }
        .blob-1 { top: -12%; left: 20%; width: 50vw; height: 50vw; background: radial-gradient(circle, rgba(56,189,248,.38) 0%, rgba(56,189,248,0) 70%); animation-duration: 16s; }
        .blob-2 { top: 35%; right: -8%; width: 44vw; height: 44vw; background: radial-gradient(circle, rgba(99,102,241,.22) 0%, rgba(99,102,241,0) 70%); animation-duration: 20s; animation-delay: -3s; }
        .blob-3 { bottom: -15%; left: 5%; width: 48vw; height: 48vw; background: radial-gradient(circle, rgba(234,88,12,.16) 0%, rgba(234,88,12,0) 70%); animation-duration: 22s; animation-delay: -6s; }
        .bg-grid {
            position: absolute;
            inset: 0;
            background-image:
                linear-gradient(rgba(234, 88, 12, 0.045) 1px, transparent 1px),
                linear-gradient(90deg, rgba(234, 88, 12, 0.045) 1px, transparent 1px);
            background-size: 48px 48px;
            -webkit-mask-image: radial-gradient(ellipse at center, #000 15%, transparent 80%);
            mask-image: radial-gradient(ellipse at center, #000 15%, transparent 80%);
        }
        @keyframes pulse-aurora {
            0%   { transform: scale(1) translate(0, 0); }
            50%  { transform: scale(1.1) translate(-22px, 28px); }
            100% { transform: scale(0.94) translate(28px, -18px); }
        }

        /* ---------- Layout ---------- */
        .app-container { display: flex; min-height: 100vh; min-height: 100dvh; width: 100%; position: relative; }

        /* ---------- Sidebar ---------- */
        .sidebar {
            width: var(--sidebar-w);
            background: linear-gradient(180deg, #1c1c20 0%, var(--charcoal-primary) 100%);
            border-right: 1px solid var(--charcoal-secondary);
            display: flex;
            flex-direction: column;
            position: fixed;
            top: 0; bottom: 0; left: 0;
            z-index: 100;
            overflow-y: auto;
            overscroll-behavior: contain;
            -webkit-overflow-scrolling: touch;
            transition: transform 0.3s cubic-bezier(0.16, 1, 0.3, 1);
            box-shadow: 4px 0 24px rgba(24, 24, 27, 0.12);
            scrollbar-width: thin;
            scrollbar-color: #3F3F46 transparent;
        }

        .sidebar-brand {
            padding: calc(22px + var(--safe-top)) 20px 20px;
            display: flex;
            align-items: center;
            gap: 12px;
            border-bottom: 1px solid var(--charcoal-secondary);
        }
        .sidebar-brand-icon {
            width: 42px; height: 42px;
            border-radius: 12px;
            background: linear-gradient(135deg, #F97316 0%, var(--orange-primary) 100%);
            display: flex; align-items: center; justify-content: center;
            font-family: var(--font-brand);
            color: #fff;
            font-size: 1.15rem;
            box-shadow: 0 6px 16px rgba(234, 88, 12, 0.4);
            flex-shrink: 0;
        }
        .sidebar-brand-text { min-width: 0; flex: 1; }
        .sidebar-brand-text h2 {
            font-family: var(--font-brand);
            font-size: 1.25rem;
            font-weight: 400;
            letter-spacing: 0.03em;
            color: #fff;
            line-height: 1.2;
            white-space: nowrap;
        }
        .sidebar-brand-text p {
            font-size: 0.68rem;
            color: var(--orange-light);
            text-transform: uppercase;
            letter-spacing: 0.1em;
            font-weight: 700;
        }
        .sidebar-close {
            display: none;
            width: 38px; height: 38px;
            border-radius: 10px;
            border: 1px solid var(--charcoal-tertiary);
            background: var(--charcoal-secondary);
            color: #E4E4E7;
            cursor: pointer;
            align-items: center; justify-content: center;
            flex-shrink: 0;
        }

        /* Sidebar profile card (mobile drawer) */
        .sidebar-profile {
            display: none;
            margin: 14px 14px 2px;
            padding: 14px;
            border-radius: 14px;
            background: linear-gradient(135deg, rgba(234,88,12,0.18), rgba(234,88,12,0.04));
            border: 1px solid rgba(234, 88, 12, 0.28);
            align-items: center;
            gap: 12px;
        }
        .sidebar-profile .user-avatar { width: 42px; height: 42px; font-size: 1rem; }
        .sidebar-profile-name { color: #fff; font-weight: 700; font-size: 0.92rem; line-height: 1.25; overflow-wrap: anywhere; }
        .sidebar-profile-role { color: var(--orange-light); font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; }

        .sidebar-nav { padding: 16px 14px 20px; display: flex; flex-direction: column; gap: 4px; flex-grow: 1; }

        .nav-section-title {
            font-size: 0.7rem;
            font-weight: 800;
            text-transform: uppercase;
            color: #A1A1AA;
            letter-spacing: 0.1em;
            padding: 14px 12px 6px;
        }

        .nav-item {
            display: flex;
            align-items: center;
            gap: 12px;
            min-height: 44px;
            padding: 10px 14px;
            color: #D4D4D8;
            border-radius: 10px;
            font-size: 0.9rem;
            font-weight: 500;
            transition: var(--transition);
            border: 1px solid transparent;
            position: relative;
        }
        .nav-item svg { width: 18px; height: 18px; flex-shrink: 0; opacity: 0.9; }
        .nav-item:active { background-color: var(--charcoal-secondary); color: #fff; }
        .nav-item.active {
            background: linear-gradient(135deg, #F97316 0%, var(--orange-primary) 100%);
            color: #fff;
            border-color: rgba(255,255,255,0.12);
            box-shadow: 0 6px 16px rgba(234, 88, 12, 0.32);
            font-weight: 700;
        }
        .nav-item.active svg { opacity: 1; }
        .nav-item.nav-danger { color: #FDA4AF; cursor: pointer; }
        .nav-item.nav-danger:active { background: rgba(225, 29, 72, 0.15); color: #fff; }

        /* ---------- Main + top bar ---------- */
        .main-wrapper {
            margin-left: var(--sidebar-w);
            flex-grow: 1;
            display: flex;
            flex-direction: column;
            min-width: 0;
            background-color: transparent;
        }

        .top-navbar {
            height: calc(var(--navbar-h) + var(--safe-top));
            padding: var(--safe-top) 32px 0;
            background: rgba(255, 255, 255, 0.82);
            -webkit-backdrop-filter: blur(24px);
            backdrop-filter: blur(24px);
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            position: sticky;
            top: 0;
            z-index: 90;
            box-shadow: 0 4px 20px -10px rgba(24, 24, 27, 0.12);
        }
        .top-navbar-title { display: flex; align-items: center; min-width: 0; flex: 1; }
        .top-navbar-heading { min-width: 0; }
        .top-navbar-title h1 {
            font-size: 1.3rem;
            font-weight: 800;
            letter-spacing: -0.02em;
            color: var(--text-heading);
            line-height: 1.2;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .top-navbar-sub {
            font-size: 0.76rem;
            color: var(--text-muted);
            font-weight: 500;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .top-actions { display: flex; align-items: center; gap: 12px; flex-shrink: 0; }

        .mobile-menu-toggle {
            display: none;
            align-items: center;
            justify-content: center;
            width: 42px; height: 42px;
            border-radius: 12px;
            border: 1px solid var(--border-color);
            background: #fff;
            color: var(--charcoal-primary);
            cursor: pointer;
            margin-right: 10px;
            flex-shrink: 0;
            box-shadow: var(--shadow-subtle);
        }
        .mobile-menu-toggle:active { transform: scale(0.94); }

        .notif-bell-btn {
            position: relative;
            background: #fff;
            border: 1px solid var(--border-color);
            color: var(--text-sub);
            width: 42px; height: 42px;
            border-radius: 12px;
            display: flex; align-items: center; justify-content: center;
            cursor: pointer;
            transition: var(--transition);
            box-shadow: var(--shadow-subtle);
            flex-shrink: 0;
        }
        .notif-bell-btn:active { transform: scale(0.94); }
        .notif-badge-count {
            position: absolute;
            top: -5px; right: -5px;
            min-width: 20px; height: 20px;
            padding: 0 5px;
            background-color: var(--danger);
            color: #fff;
            font-size: 0.66rem;
            font-weight: 800;
            border-radius: 100px;
            display: flex; align-items: center; justify-content: center;
            box-shadow: 0 2px 6px rgba(220, 38, 38, 0.4);
            border: 2px solid #fff;
        }

        .user-profile-pill {
            display: flex;
            align-items: center;
            gap: 10px;
            background-color: #fff;
            border: 1px solid var(--border-color);
            padding: 5px 14px 5px 5px;
            border-radius: 100px;
            box-shadow: var(--shadow-subtle);
            min-width: 0;
        }
        .user-avatar {
            width: 34px; height: 34px;
            border-radius: 50%;
            background: linear-gradient(135deg, #F97316 0%, var(--orange-hover) 100%);
            display: flex; align-items: center; justify-content: center;
            font-weight: 800;
            color: #fff;
            font-size: 0.88rem;
            box-shadow: 0 4px 10px rgba(234, 88, 12, 0.3);
            border: 2px solid #fff;
            flex-shrink: 0;
        }
        .user-info-text { display: flex; flex-direction: column; line-height: 1.2; min-width: 0; }
        .user-info-name { font-size: 0.86rem; font-weight: 700; color: var(--text-heading); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 160px; }
        .user-info-role { font-size: 0.7rem; color: var(--primary); font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; }

        .content-area { padding: 32px; flex-grow: 1; min-width: 0; }

        /* ---------- Cards, grids, KPIs ---------- */
        .nexus-grid-4 { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 240px), 1fr)); gap: 20px; margin-bottom: 28px; }
        .nexus-grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 440px), 1fr)); gap: 24px; margin-bottom: 28px; }

        .nexus-card {
            background-color: var(--surface-glass);
            -webkit-backdrop-filter: blur(24px);
            backdrop-filter: blur(24px);
            border: 1px solid var(--border-glass);
            border-radius: var(--radius-lg);
            padding: 26px;
            box-shadow: var(--shadow-card);
            transition: var(--transition);
        }

        .card-header-flex {
            display: flex; align-items: center; justify-content: space-between;
            flex-wrap: wrap; gap: 10px;
            margin-bottom: 20px;
            border-bottom: 1px solid var(--border-subtle);
            padding-bottom: 14px;
        }
        .card-header-flex h3 { font-size: 1.18rem; font-weight: 800; color: var(--text-heading); }

        .kpi-card {
            background: var(--surface-glass);
            -webkit-backdrop-filter: blur(24px);
            backdrop-filter: blur(24px);
            border: 1px solid var(--border-glass);
            border-radius: var(--radius-md);
            padding: 22px;
            display: flex; align-items: center; justify-content: space-between;
            position: relative; overflow: hidden;
            box-shadow: var(--shadow-card);
            transition: var(--transition);
        }
        .kpi-card::after { content: ''; position: absolute; top: 0; left: 0; width: 4px; height: 100%; background: var(--primary); }
        .kpi-title { font-size: 0.76rem; font-weight: 700; text-transform: uppercase; color: var(--text-muted); letter-spacing: 0.06em; margin-bottom: 6px; }
        .kpi-value { font-size: 1.85rem; font-weight: 800; color: var(--text-heading); letter-spacing: -0.02em; }
        .kpi-subtitle { font-size: 0.8rem; color: var(--text-muted); margin-top: 4px; }

        /* ---------- Buttons & forms ---------- */
        .btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            padding: 10px 20px;
            font-family: var(--font-app);
            font-size: 0.9rem; font-weight: 700;
            border-radius: 12px;
            border: 1px solid transparent;
            cursor: pointer;
            transition: var(--transition);
            text-decoration: none;
            line-height: 1.2;
        }
        .btn:active { transform: scale(0.97); }
        .btn-primary {
            background: linear-gradient(135deg, #F97316 0%, var(--orange-primary) 55%, var(--orange-hover) 100%);
            color: #fff;
            box-shadow: 0 4px 14px rgba(234, 88, 12, 0.35);
            border: 1px solid rgba(255, 255, 255, 0.3);
        }
        .btn-secondary { background-color: #fff; color: var(--text-sub); border: 1px solid var(--border-color); box-shadow: var(--shadow-subtle); }
        .btn-success { background-color: var(--success); color: #fff; box-shadow: 0 4px 12px rgba(22, 163, 74, 0.3); }
        .btn-danger { background-color: var(--danger); color: #fff; box-shadow: 0 4px 12px rgba(220, 38, 38, 0.3); }
        .btn-sm { padding: 6px 12px; font-size: 0.8rem; border-radius: 9px; }

        .form-group { margin-bottom: 20px; }
        .form-group label { display: block; font-size: 0.82rem; font-weight: 700; color: var(--text-sub); margin-bottom: 6px; }
        .form-control {
            width: 100%;
            padding: 11px 15px;
            font-size: 0.92rem;
            font-family: var(--font-app);
            background-color: rgba(255, 255, 255, 0.95);
            border: 1px solid var(--border-subtle);
            border-radius: var(--radius-sm);
            color: var(--text-heading);
            transition: var(--transition);
            box-shadow: inset 0 2px 4px rgba(0, 0, 0, 0.02);
        }
        .form-control:focus { outline: none; background-color: #fff; border-color: var(--primary); box-shadow: 0 0 0 4px var(--accent-glow); }
        textarea.form-control { resize: vertical; min-height: 95px; }

        /* ---------- Tables ---------- */
        .nexus-table-wrapper {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            border-radius: var(--radius-md);
            border: 1px solid var(--border-subtle);
            background: rgba(255, 255, 255, 0.9);
            box-shadow: var(--shadow-subtle);
        }
        .nexus-table { width: 100%; border-collapse: collapse; font-size: 0.88rem; text-align: left; }
        .nexus-table th {
            background-color: #FAFAF9;
            color: var(--text-muted);
            padding: 14px 18px;
            font-weight: 700; text-transform: uppercase;
            font-size: 0.74rem; letter-spacing: 0.06em;
            border-bottom: 1px solid var(--border-subtle);
            white-space: nowrap;
        }
        .nexus-table td { padding: 15px 18px; border-bottom: 1px solid var(--border-subtle); color: var(--text-body); }
        .nexus-table tr:last-child td { border-bottom: none; }

        /* ---------- Badges ---------- */
        .badge {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 4px 10px;
            border-radius: 100px;
            font-size: 0.74rem; font-weight: 700; line-height: 1;
            white-space: nowrap;
        }
        .badge-success { background: var(--success-bg); color: var(--success); border: 1px solid rgba(22, 163, 74, 0.28); }
        .badge-warning { background: var(--warning-bg); color: var(--warning); border: 1px solid rgba(217, 119, 6, 0.28); }
        .badge-danger  { background: var(--danger-bg);  color: var(--danger);  border: 1px solid rgba(220, 38, 38, 0.25); }
        .badge-info    { background: var(--info-bg);    color: var(--info);    border: 1px solid rgba(37, 99, 235, 0.25); }
        .badge-secondary { background: rgba(100, 116, 139, 0.12); color: var(--text-muted); border: 1px solid rgba(100, 116, 139, 0.2); }

        /* ---------- Notification drawer ---------- */
        #notificationDrawer {
            position: fixed;
            top: calc(var(--navbar-h) + var(--safe-top) + 6px);
            right: 32px;
            width: 370px;
            max-width: calc(100vw - 20px);
            background: rgba(255, 255, 255, 0.97);
            -webkit-backdrop-filter: blur(28px);
            backdrop-filter: blur(28px);
            border: 1px solid var(--border-glass);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-drawer);
            z-index: 200;
            display: none;
            overflow: hidden;
            animation: drawerDrop 0.25s cubic-bezier(0.16, 1, 0.3, 1);
        }
        @keyframes drawerDrop { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: translateY(0); } }

        .drawer-header {
            padding: 14px 18px;
            background: #FAFAF9;
            border-bottom: 1px solid var(--border-subtle);
            display: flex; align-items: center; justify-content: space-between; gap: 10px;
        }
        .drawer-header h4 { font-size: 0.95rem; font-weight: 800; color: var(--text-heading); }
        .drawer-list { max-height: min(380px, 60vh); overflow-y: auto; overscroll-behavior: contain; -webkit-overflow-scrolling: touch; }
        .drawer-item { padding: 14px 18px; border-bottom: 1px solid var(--border-subtle); transition: var(--transition); }
        .drawer-item:active { background-color: var(--orange-bg); }
        .drawer-item h5 { font-size: 0.88rem; font-weight: 700; color: var(--text-heading); margin-bottom: 3px; }
        .drawer-item p { font-size: 0.8rem; color: var(--text-muted); line-height: 1.45; overflow-wrap: anywhere; }

        /* ---------- Sign-out modal ---------- */
        .nexus-modal-overlay {
            position: fixed; inset: 0;
            background: rgba(24, 24, 27, 0.5);
            -webkit-backdrop-filter: blur(10px);
            backdrop-filter: blur(10px);
            display: flex; align-items: center; justify-content: center;
            z-index: 10000;
            opacity: 0; visibility: hidden;
            transition: opacity 0.28s cubic-bezier(0.16, 1, 0.3, 1), visibility 0.28s;
            padding: 20px;
        }
        .nexus-modal-overlay.active { opacity: 1; visibility: visible; }

        .nexus-modal {
            background: rgba(255, 255, 255, 0.98);
            border: 1px solid var(--border-glass);
            border-radius: var(--radius-xl);
            width: 100%;
            max-width: 440px;
            max-height: 90vh;
            max-height: 90dvh;
            overflow-y: auto;
            padding: 34px 30px;
            box-shadow: 0 25px 60px -15px rgba(24, 24, 27, 0.35);
            transform: scale(0.94) translateY(10px);
            transition: transform 0.28s cubic-bezier(0.16, 1, 0.3, 1);
            text-align: center;
            position: relative;
        }
        .nexus-modal::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, #DC2626, #F59E0B, #DC2626); }
        .nexus-modal-overlay.active .nexus-modal { transform: scale(1) translateY(0); }

        .modal-icon-wrap {
            width: 64px; height: 64px; border-radius: 50%;
            background: rgba(220, 38, 38, 0.08);
            border: 2px solid rgba(220, 38, 38, 0.25);
            display: flex; align-items: center; justify-content: center;
            margin: 0 auto 18px;
            color: var(--danger);
            animation: pulseLogout 2.5s infinite;
        }
        @keyframes pulseLogout { 0%, 100% { box-shadow: 0 4px 15px rgba(220, 38, 38, 0.2); } 50% { box-shadow: 0 8px 25px rgba(220, 38, 38, 0.35); } }
        .modal-title { font-size: 1.35rem; font-weight: 800; color: var(--text-heading); margin-bottom: 8px; letter-spacing: -0.02em; }
        .modal-desc { font-size: 0.9rem; color: var(--text-body); line-height: 1.55; margin-bottom: 26px; }
        .modal-actions { display: flex; gap: 12px; justify-content: center; }
        .modal-actions .btn { flex: 1; padding: 12px 20px; min-height: 46px; }
        .btn-modal-cancel { background: #fff; border: 1px solid var(--border-color); color: var(--text-sub); }
        .btn-modal-confirm { background: linear-gradient(135deg, #DC2626 0%, #B91C1C 100%); color: #fff; border: none; box-shadow: 0 4px 14px rgba(220, 38, 38, 0.35); }

        /* ---------- Toasts ---------- */
        #toastContainer {
            position: fixed;
            top: calc(24px + var(--safe-top));
            right: 24px;
            z-index: 10001;
            display: flex; flex-direction: column; gap: 12px;
            pointer-events: none;
        }
        .nexus-toast {
            pointer-events: auto;
            min-width: 320px; max-width: 420px;
            background: rgba(255, 255, 255, 0.98);
            border-radius: 16px;
            padding: 16px 18px;
            box-shadow: 0 20px 40px -10px rgba(24, 24, 27, 0.25), 0 4px 12px rgba(0, 0, 0, 0.05);
            border: 1px solid var(--border-glass);
            display: flex; align-items: flex-start; gap: 14px;
            color: var(--text-heading);
            transform: translateX(110%);
            opacity: 0;
            transition: all 0.35s cubic-bezier(0.16, 1, 0.3, 1);
            position: relative; overflow: hidden;
        }
        .nexus-toast.show { transform: translateX(0); opacity: 1; }
        .nexus-toast.toast-success { border-left: 5px solid var(--success); }
        .nexus-toast.toast-danger  { border-left: 5px solid var(--danger); }
        .nexus-toast.toast-warning { border-left: 5px solid var(--warning); }
        .nexus-toast.toast-info    { border-left: 5px solid var(--primary); }
        .toast-icon { width: 34px; height: 34px; border-radius: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .toast-success .toast-icon { background: rgba(22, 163, 74, 0.12); color: var(--success); }
        .toast-danger .toast-icon  { background: rgba(220, 38, 38, 0.12); color: var(--danger); }
        .toast-warning .toast-icon { background: rgba(217, 119, 6, 0.12); color: var(--warning); }
        .toast-info .toast-icon    { background: rgba(234, 88, 12, 0.12); color: var(--primary); }
        .toast-content { flex-grow: 1; min-width: 0; }
        .toast-title { font-size: 0.92rem; font-weight: 700; color: var(--text-heading); margin-bottom: 2px; }
        .toast-msg { font-size: 0.82rem; color: var(--text-body); line-height: 1.45; overflow-wrap: anywhere; }
        .toast-close { background: transparent; border: none; color: var(--text-muted); cursor: pointer; padding: 4px 6px; line-height: 1; font-size: 1.25rem; }
        .toast-progress { position: absolute; bottom: 0; left: 0; height: 3px; background: linear-gradient(90deg, var(--primary), var(--primary-light)); width: 100%; transform-origin: left; animation: toastProgress 4s linear forwards; }
        @keyframes toastProgress { from { transform: scaleX(1); } to { transform: scaleX(0); } }

        /* ---------- Mobile scrim + bottom nav (hidden on desktop) ---------- */
        .sidebar-scrim {
            position: fixed; inset: 0;
            background: rgba(24, 24, 27, 0.55);
            -webkit-backdrop-filter: blur(3px);
            backdrop-filter: blur(3px);
            z-index: 1000;
            opacity: 0; visibility: hidden;
            transition: opacity 0.28s ease, visibility 0.28s;
        }
        .sidebar-scrim.show { opacity: 1; visibility: visible; }
        .mobile-bottom-nav { display: none; }

        /* ---------- Hover effects only for real hover devices ---------- */
        @media (hover: hover) and (pointer: fine) {
            .nav-item:hover { background-color: var(--charcoal-secondary); color: #fff; transform: translateX(3px); }
            .nav-item.nav-danger:hover { background: rgba(225, 29, 72, 0.15); color: #fff; }
            .notif-bell-btn:hover { color: var(--primary); border-color: rgba(234, 88, 12, 0.4); transform: translateY(-1px); box-shadow: var(--shadow-hover); }
            .nexus-card:hover { border-color: rgba(234, 88, 12, 0.3); box-shadow: var(--shadow-hover); }
            .kpi-card:hover { transform: translateY(-3px); box-shadow: var(--shadow-hover); border-color: rgba(234, 88, 12, 0.3); }
            .btn-primary:hover { box-shadow: 0 8px 22px rgba(234, 88, 12, 0.5); transform: translateY(-2px); color: #fff; }
            .btn-secondary:hover { color: var(--primary); border-color: rgba(234, 88, 12, 0.4); transform: translateY(-2px); box-shadow: var(--shadow-hover); }
            .btn-success:hover { background-color: #15803D; color: #fff; transform: translateY(-1px); }
            .btn-danger:hover { background-color: #B91C1C; color: #fff; transform: translateY(-1px); }
            .btn-modal-cancel:hover { color: var(--text-heading); border-color: rgba(234, 88, 12, 0.4); }
            .btn-modal-confirm:hover { box-shadow: 0 6px 20px rgba(220, 38, 38, 0.5); transform: translateY(-1px); color: #fff; }
            .nexus-table tr:hover td { background-color: var(--orange-bg); color: var(--text-heading); }
            .drawer-item:hover { background-color: var(--orange-bg); }
            .toast-close:hover { color: var(--text-heading); }
        }

        /* ---------- Small laptops ---------- */
        @media (max-width: 1100px) and (min-width: 901px) {
            :root { --sidebar-w: 240px; }
            .top-navbar { padding-left: 22px; padding-right: 22px; }
            .content-area { padding: 24px; }
            .top-navbar-sub { display: none; }
        }

        /* ---------- Tablets & phones ---------- */
        @media (max-width: 900px) {
            :root { --navbar-h: 60px; }

            /* Off-canvas drawer */
            .sidebar {
                width: min(84vw, 310px);
                transform: translateX(-105%);
                z-index: 1001;
                padding-left: var(--safe-left);
                box-shadow: none;
            }
            .sidebar.mobile-open, .sidebar.open {
                transform: translateX(0);
                box-shadow: 0 0 60px rgba(0, 0, 0, 0.4);
            }
            .sidebar-close { display: inline-flex; }
            .sidebar-profile { display: flex; }
            .sidebar-brand { padding-top: calc(18px + var(--safe-top)); padding-bottom: 16px; }
            .sidebar-nav { padding-bottom: calc(24px + var(--safe-bottom)); }

            .main-wrapper { margin-left: 0; }

            /* Lighter effects = smooth scrolling on mid-range Android */
            .nexus-card, .kpi-card { -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); }
            .top-navbar { -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
            .aurora-blob { filter: blur(60px); }
            .blob-3 { display: none; }
            .bg-grid { background-size: 36px 36px; }

            .top-navbar { padding-left: max(12px, var(--safe-left)); padding-right: max(12px, var(--safe-right)); gap: 8px; }
            .mobile-menu-toggle { display: inline-flex; }
            .top-navbar-title h1 { font-size: 1.05rem; }
            .top-navbar-sub { display: none; }
            .top-actions { gap: 8px; }
            .user-profile-pill { padding: 3px; border-radius: 50%; }
            .user-info-text { display: none; }

            .content-area {
                padding: 16px 14px calc(88px + var(--safe-bottom));
                padding-left: max(14px, var(--safe-left));
                padding-right: max(14px, var(--safe-right));
            }

            .nexus-grid-2 { grid-template-columns: minmax(0, 1fr); gap: 14px; margin-bottom: 18px; }
            .nexus-grid-3, .nexus-grid-4, .stats-grid, .dashboard-grid, .form-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
                gap: 12px !important;
            }
            .page-header { flex-direction: column; align-items: flex-start !important; gap: 12px; }

            .nexus-card, .card { padding: 16px !important; border-radius: 16px !important; }
            .kpi-card { padding: 16px; }
            .kpi-value { font-size: 1.45rem; }
            .card-header-flex h3 { font-size: 1.05rem; }

            .nexus-table { min-width: 560px; }
            .nexus-table th, .nexus-table td { padding: 12px 14px; }

            .btn, button[type="submit"], input[type="submit"] { min-height: 44px; }

            footer { padding-bottom: calc(84px + var(--safe-bottom)) !important; }

            /* Bottom navigation */
            .mobile-bottom-nav {
                display: flex;
                align-items: stretch;
                justify-content: space-around;
                position: fixed;
                bottom: 0; left: 0; right: 0;
                height: calc(66px + var(--safe-bottom));
                padding: 6px max(6px, var(--safe-right)) calc(6px + var(--safe-bottom)) max(6px, var(--safe-left));
                background: rgba(255, 255, 255, 0.96);
                -webkit-backdrop-filter: blur(16px);
                backdrop-filter: blur(16px);
                border-top: 1px solid rgba(148, 163, 184, 0.28);
                box-shadow: 0 -6px 24px rgba(24, 24, 27, 0.08);
                z-index: 950;
            }
            .mobile-nav-item {
                flex: 1 1 0;
                min-width: 0;
                display: flex; flex-direction: column; align-items: center; justify-content: center;
                gap: 3px;
                color: var(--text-secondary);
                font-family: var(--font-app);
                font-size: 0.68rem; font-weight: 600;
                padding: 2px;
                background: transparent; border: none; cursor: pointer;
                text-decoration: none;
            }
            .mobile-nav-item span.lbl { max-width: 100%; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
            .mobile-nav-pill {
                display: flex; align-items: center; justify-content: center;
                width: 56px; height: 30px;
                border-radius: 999px;
                transition: background-color 0.2s ease, color 0.2s ease, transform 0.15s ease;
            }
            .mobile-nav-item.active { color: var(--orange-primary); font-weight: 700; }
            .mobile-nav-item.active .mobile-nav-pill { background: rgba(234, 88, 12, 0.14); }
            .mobile-nav-item:active .mobile-nav-pill { transform: scale(0.9); }

            /* Notification drawer becomes a floating full-width card */
            #notificationDrawer {
                left: 10px; right: 10px;
                width: auto; max-width: none;
                top: calc(var(--navbar-h) + var(--safe-top) + 8px);
            }

            /* Toasts span the width, slide from top */
            #toastContainer { left: 12px; right: 12px; top: calc(var(--navbar-h) + var(--safe-top) + 10px); }
            .nexus-toast { min-width: 0; max-width: none; width: 100%; transform: translateY(-24px); }
            .nexus-toast.show { transform: translateY(0); }

            /* Sign-out modal turns into a bottom sheet */
            .nexus-modal-overlay { align-items: flex-end; padding: 0; }
            .nexus-modal {
                max-width: none;
                border-radius: 24px 24px 0 0;
                padding: 26px 20px calc(22px + var(--safe-bottom));
                transform: translateY(40px);
            }
            .nexus-modal-overlay.active .nexus-modal { transform: translateY(0); }
            .nexus-modal::after {
                content: ''; position: absolute; top: 9px; left: 50%;
                width: 40px; height: 4px; margin-left: -20px;
                border-radius: 4px; background: #D4D4D8;
            }
            .modal-icon-wrap { width: 56px; height: 56px; margin-bottom: 14px; }
            .modal-title { font-size: 1.2rem; }
            .modal-desc { font-size: 0.86rem; margin-bottom: 20px; }
        }

        @media (max-width: 600px) {
            .btn, button[type="submit"], input[type="text"], input[type="email"], input[type="password"],
            input[type="number"], input[type="date"], input[type="tel"], input[type="search"], select, textarea {
                min-height: 44px;
                font-size: 16px; /* prevents zoom-on-focus */
            }
            textarea { min-height: 96px; }
        }

        @media (max-width: 480px) {
            .nexus-grid-3, .nexus-grid-4, .stats-grid, .dashboard-grid, .form-grid {
                grid-template-columns: minmax(0, 1fr) !important;
            }
            .sidebar-brand-text h2 { font-size: 1.1rem; }
            .modal-actions { flex-direction: column-reverse; }
        }

        @media (max-width: 360px) {
            .mobile-nav-item { font-size: 0.62rem; }
            .mobile-nav-pill { width: 46px; }
            .top-navbar-title h1 { font-size: 0.98rem; }
        }

        @media (max-height: 480px) and (orientation: landscape) {
            .mobile-bottom-nav { height: calc(52px + var(--safe-bottom)); }
            .mobile-nav-item span.lbl { display: none; }
            .nexus-modal { max-height: 96vh; }
        }

        @media (prefers-reduced-motion: reduce) {
            .aurora-blob, .modal-icon-wrap { animation: none; }
            * { transition-duration: 0.01ms !important; scroll-behavior: auto !important; }
        }
    </style>
</head>
<body>

<a href="#mainContent" class="skip-link">Skip to content</a>

<!-- Ambient Animated Light Mesh Backdrop -->
<div class="bg-mesh-canvas" aria-hidden="true">
    <div class="bg-grid"></div>
    <div class="aurora-blob blob-1"></div>
    <div class="aurora-blob blob-2"></div>
    <div class="aurora-blob blob-3"></div>
</div>

<div class="app-container">
    <?php if ($user): ?>
    <!-- Drawer scrim (mobile) -->
    <div class="sidebar-scrim" id="sidebarScrim" aria-hidden="true"></div>

    <!-- Sidebar Navigation -->
    <aside class="sidebar" id="sidebar" aria-label="Main navigation">
        <div class="sidebar-brand">
            <div class="sidebar-brand-icon">CN</div>
            <div class="sidebar-brand-text">
                <h2>Capstone Nexus</h2>
                <p>Academic Portal</p>
            </div>
            <button type="button" class="sidebar-close" id="sidebarClose" aria-label="Close navigation menu">
                <?= nxIcon('x', 18) ?>
            </button>
        </div>

        <!-- Profile card (shown in mobile drawer only) -->
        <div class="sidebar-profile">
            <div class="user-avatar"><?= htmlspecialchars($userInitial) ?></div>
            <div style="min-width:0;">
                <div class="sidebar-profile-name"><?= htmlspecialchars($userName) ?></div>
                <div class="sidebar-profile-role"><?= htmlspecialchars($roleLabel) ?></div>
            </div>
        </div>

        <nav class="sidebar-nav">
            <?php if ($nav): ?>
                <div class="nav-section-title"><?= htmlspecialchars($nav['title']) ?></div>
                <?php foreach ($nav['items'] as $item): ?>
                    <?php [$file, $label, , $icon] = $item; ?>
                    <a href="<?= htmlspecialchars($baseUrl) ?>/<?= $nav['dir'] ?>/<?= $file ?>"
                       class="nav-item <?= $currentScript === $file ? 'active' : '' ?>"
                       <?= $currentScript === $file ? 'aria-current="page"' : '' ?>>
                        <?= nxIcon($icon, 18) ?>
                        <span><?= htmlspecialchars($label) ?></span>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>

            <div class="nav-section-title" style="margin-top:auto;">Session</div>
            <a href="javascript:void(0);" id="signOutNavBtn" class="nav-item nav-danger" role="button">
                <?= nxIcon('logout', 18) ?>
                <span>Sign Out</span>
            </a>
        </nav>
    </aside>

    <!-- Android-style bottom navigation (mobile only) -->
    <?php if ($nav): ?>
    <nav class="mobile-bottom-nav" aria-label="Quick navigation">
        <?php foreach ($nav['bottom'] as $idx): ?>
            <?php [$file, $label, $short, $icon] = $nav['items'][$idx]; ?>
            <a href="<?= htmlspecialchars($baseUrl) ?>/<?= $nav['dir'] ?>/<?= $file ?>"
               class="mobile-nav-item <?= $currentScript === $file ? 'active' : '' ?>"
               aria-label="<?= htmlspecialchars($label) ?>"
               <?= $currentScript === $file ? 'aria-current="page"' : '' ?>>
                <span class="mobile-nav-pill"><?= nxIcon($icon, 20) ?></span>
                <span class="lbl"><?= htmlspecialchars($short) ?></span>
            </a>
        <?php endforeach; ?>
        <button type="button" class="mobile-nav-item" id="mobileMoreBtn" aria-label="Open full menu">
            <span class="mobile-nav-pill"><?= nxIcon('grid', 20) ?></span>
            <span class="lbl">Menu</span>
        </button>
    </nav>
    <?php endif; ?>

    <!-- Themed Signout Confirmation Modal -->
    <div class="nexus-modal-overlay" id="signoutModalOverlay" role="dialog" aria-modal="true" aria-labelledby="modalSignOutTitle">
        <div class="nexus-modal">
            <div class="modal-icon-wrap"><?= nxIcon('logout', 30) ?></div>
            <h3 class="modal-title" id="modalSignOutTitle">Sign Out Confirmation</h3>
            <p class="modal-desc">
                Are you sure you want to end your current session? You will need to re-authenticate with your institutional credentials to access your capstone workspace.
            </p>
            <div class="modal-actions">
                <button type="button" class="btn btn-modal-cancel" id="cancelSignoutBtn">Cancel</button>
                <form method="POST" action="<?= htmlspecialchars($baseUrl) ?>/logout.php" style="margin:0; display:inline;">
                    <?= \CapstoneNexus\Security\Csrf::input() ?>
                    <button type="submit" class="btn btn-modal-confirm" id="confirmSignoutBtn">Yes, Sign Out</button>
                </form>
            </div>
        </div>
    </div>

    <div class="main-wrapper">
        <!-- Top Navbar -->
        <header class="top-navbar">
            <div class="top-navbar-title">
                <button type="button" class="mobile-menu-toggle" id="mobileMenuToggle" aria-label="Open navigation menu" aria-controls="sidebar" aria-expanded="false">
                    <?= nxIcon('menu', 20) ?>
                </button>
                <div class="top-navbar-heading">
                    <h1><?= htmlspecialchars($pageTitle) ?></h1>
                    <div class="top-navbar-sub"><?= $greeting ?>, <?= htmlspecialchars(strtok($userName, ' ') ?: $userName) ?> &bull; <?= date('l, d M Y') ?></div>
                </div>
            </div>

            <div class="top-actions">
                <!-- Notifications Bell -->
                <button class="notif-bell-btn" id="notifBell" title="Notifications" aria-label="View notifications">
                    <?= nxIcon('bell', 20) ?>
                    <span class="notif-badge-count" id="notifBadge" style="display:none;">0</span>
                </button>

                
            </div>
        </header>

        <!-- Notification Dropdown Drawer -->
        <div id="notificationDrawer">
            <div class="drawer-header">
                <h4>Notifications</h4>
                <button class="btn btn-secondary btn-sm" id="markAllReadBtn" style="padding:6px 12px;font-size:0.75rem;">Mark all read</button>
            </div>
            <div class="drawer-list" id="drawerList">
                <div style="padding:22px;text-align:center;color:var(--text-muted);font-size:0.84rem;">Loading notifications...</div>
            </div>
        </div>

        <main class="content-area" id="mainContent">

        <script>
        /* Mobile drawer controller: hamburger, "Menu" tab, scrim, Esc, link tap, resize. */
        (function () {
            var sidebar = document.getElementById('sidebar');
            var scrim = document.getElementById('sidebarScrim');
            var toggle = document.getElementById('mobileMenuToggle');
            if (!sidebar || !scrim) { return; }

            function setOpen(open) {
                sidebar.classList.toggle('mobile-open', open);
                sidebar.classList.remove('open');
                scrim.classList.toggle('show', open);
                document.body.classList.toggle('nav-open', open);
                if (toggle) { toggle.setAttribute('aria-expanded', open ? 'true' : 'false'); }
            }

            /* Capture phase + stopImmediatePropagation prevents double-toggling
               if footer.php also binds a handler to the same buttons. */
            document.addEventListener('click', function (e) {
                var t = e.target;
                if (!t.closest) { return; }
                if (t.closest('#mobileMenuToggle') || t.closest('#mobileMoreBtn')) {
                    e.stopImmediatePropagation();
                    setOpen(!sidebar.classList.contains('mobile-open'));
                } else if (t.closest('#sidebarClose') || t.closest('#sidebarScrim')) {
                    setOpen(false);
                } else if (t.closest('#sidebar a.nav-item') && !t.closest('#signOutNavBtn')) {
                    setOpen(false);
                } else if (t.closest('#signOutNavBtn')) {
                    setOpen(false);
                    var m = document.getElementById('signoutModalOverlay');
                    if (m) { m.classList.add('active'); }
                } else if (t.closest('#cancelSignoutBtn')) {
                    var o = document.getElementById('signoutModalOverlay');
                    if (o) { o.classList.remove('active'); }
                }
            }, true);

            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') {
                    setOpen(false);
                    var o = document.getElementById('signoutModalOverlay');
                    if (o) { o.classList.remove('active'); }
                }
            });

            window.addEventListener('resize', function () {
                if (window.innerWidth > 900) { setOpen(false); }
            });

            /* Swipe left on the open drawer to close it */
            var startX = null;
            sidebar.addEventListener('touchstart', function (e) { startX = e.touches[0].clientX; }, { passive: true });
            sidebar.addEventListener('touchend', function (e) {
                if (startX !== null && startX - e.changedTouches[0].clientX > 60) { setOpen(false); }
                startX = null;
            }, { passive: true });
        })();
        </script>
    <?php endif; ?>