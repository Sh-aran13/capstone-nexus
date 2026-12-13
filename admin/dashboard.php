<?php
/**
 * Capstone Nexus - Administrator Dashboard (v3: premium, Android-first)
 * Module 1 & 2: Institutional overview, user metrics, cycle status, and quick admin actions.
 */

declare(strict_types=1);

$pageTitle = 'Administrator Dashboard';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;

Auth::requireRole('admin');
require_once __DIR__ . '/../includes/header.php';

$stats = [
    'users'        => 0,
    'departments'  => 0,
    'cycles'       => 0,
    'projects'     => 0,
    'active_cycle' => 'None',
];

$recentUsers  = [];
$recentLogs   = [];
$roleBreakdown = [];
$activeUsers  = 0;
$dbConnected  = true;

/* ---------- helpers ---------- */
if (!function_exists('ad_e')) {
    function ad_e($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('ad_initial')) {
    function ad_initial(string $name): string
    {
        $name = trim($name);
        if ($name === '') return '?';
        $c = function_exists('mb_substr') ? mb_substr($name, 0, 1) : substr($name, 0, 1);
        return function_exists('mb_strtoupper') ? mb_strtoupper($c) : strtoupper($c);
    }
}
if (!function_exists('ad_ago')) {
    function ad_ago(?string $ts): string
    {
        $t = $ts ? strtotime($ts) : false;
        if (!$t) return '';
        $d = time() - $t;
        if ($d < 60)     return 'just now';
        if ($d < 3600)   return (int)($d / 60) . ' min ago';
        if ($d < 86400)  return (int)($d / 3600) . ' hr ago';
        if ($d < 604800) return (int)($d / 86400) . ' day' . ((int)($d / 86400) === 1 ? '' : 's') . ' ago';
        return '';
    }
}

try {
    $pdo = Database::getConnection();

    $stats['users']       = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    $stats['departments'] = (int)$pdo->query("SELECT COUNT(*) FROM departments")->fetchColumn();
    $stats['cycles']      = (int)$pdo->query("SELECT COUNT(*) FROM academic_cycles")->fetchColumn();
    $stats['projects']    = (int)$pdo->query("SELECT COUNT(*) FROM projects")->fetchColumn();

    $activeCycle = $pdo->query("SELECT name FROM academic_cycles WHERE is_active = TRUE LIMIT 1")->fetchColumn();
    if ($activeCycle) {
        $stats['active_cycle'] = (string)$activeCycle;
    }

    $recentUsers = $pdo->query("
        SELECT u.id, u.full_name, u.email, u.status, u.created_at, r.display_name AS role_name
        FROM users u
        JOIN roles r ON u.role_id = r.id
        ORDER BY u.created_at DESC
        LIMIT 5
    ")->fetchAll();

    $recentLogs = $pdo->query("
        SELECT a.id, a.action, a.ip_address, a.created_at, u.full_name, u.email
        FROM audit_logs a
        LEFT JOIN users u ON a.user_id = u.id
        ORDER BY a.created_at DESC
        LIMIT 6
    ")->fetchAll();

} catch (\Throwable $e) {
    $dbConnected = false;
    error_log("Admin dashboard error: " . $e->getMessage());
}

/* Extra insight queries, isolated so they can never break the page */
try {
    if ($dbConnected && isset($pdo)) {
        $roleBreakdown = $pdo->query("
            SELECT r.display_name AS role_name, COUNT(u.id) AS total
            FROM roles r
            LEFT JOIN users u ON u.role_id = r.id
            GROUP BY r.id, r.display_name
            ORDER BY total DESC, r.display_name ASC
        ")->fetchAll();

        $activeUsers = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn();
    }
} catch (\Throwable $e) {
    error_log("Admin dashboard insight error: " . $e->getMessage());
}

$hour      = (int)date('G');
$greeting  = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$adminName = trim((string)($user['full_name'] ?? 'Administrator'));
$firstName = explode(' ', $adminName)[0] ?: 'Administrator';
$hasCycle  = $stats['active_cycle'] !== 'None';
$activePct = $stats['users'] > 0 ? round($activeUsers / $stats['users'] * 100) : 0;
$roleColors = ['#0e7c86', '#1d4ed8', '#b45309', '#7c3aed', '#15803d', '#be123c'];
$roleTotal  = max(1, array_sum(array_map(static fn($r) => (int)$r['total'], $roleBreakdown)));
?>

<style>
    .ad {
        --ink: #0b1d38;
        --ink-2: #1c3a63;
        --teal: #0e7c86;
        --teal-soft: #dff1f2;
        --blue: #1d4ed8;
        --blue-soft: #e3ecfd;
        --green: #15803d;
        --green-soft: #e2f4e8;
        --amber: #b45309;
        --amber-soft: #fdf0da;
        --violet: #7c3aed;
        --violet-soft: #efe8fd;
        --rose: #be123c;
        --rose-soft: #fde8ed;
        --paper: #ffffff;
        --line: #e0e7f1;
        --text: #2a3a54;
        --muted: #62728b;
        font-family: 'Outfit', 'Roboto', 'Inter', system-ui, -apple-system, sans-serif;
        color: var(--text);
        display: grid;
        gap: 16px;
        width: 100%;
        max-width: 100%;
        padding-bottom: env(safe-area-inset-bottom, 0px);
        -webkit-tap-highlight-color: transparent;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
    }
    .ad *, .ad *::before, .ad *::after { box-sizing: border-box; }
    .ad a { text-decoration: none; color: inherit; }
    .ad a:focus-visible { outline: 3px solid var(--teal); outline-offset: 2px; border-radius: 12px; }
    .ad h2, .ad h3, .ad p { margin: 0; }
    .ad-wrap-text { overflow-wrap: anywhere; word-break: break-word; }

    /* ================= HERO ================= */
    .ad-hero {
        position: relative;
        overflow: hidden;
        color: #fff;
        border-radius: 22px;
        padding: 22px 18px 18px;
        background: linear-gradient(135deg, #0b1d38 0%, #12356a 55%, #0e7c86 120%);
        box-shadow: 0 18px 34px -18px rgba(11, 29, 56, .6);
        display: grid;
        gap: 18px;
    }
    .ad-hero::before, .ad-hero::after {
        content: ''; position: absolute; border-radius: 50%; pointer-events: none;
    }
    .ad-hero::before { width: 240px; height: 240px; right: -80px; top: -90px; border: 40px solid rgba(255,255,255,.06); }
    .ad-hero::after  { width: 160px; height: 160px; left: -60px; bottom: -70px; background: rgba(14,124,134,.35); filter: blur(30px); }
    .ad-hero > * { position: relative; z-index: 1; }

    .ad-hero-top { display: flex; align-items: center; gap: 14px; }
    .ad-hero-avatar {
        width: 54px; height: 54px; border-radius: 16px; flex: none;
        display: grid; place-items: center; font-size: 1.4rem; font-weight: 700;
        background: rgba(255,255,255,.14); border: 1px solid rgba(255,255,255,.28);
    }
    .ad-date { font-size: .8rem; color: #a9bddb; margin-bottom: 3px; }
    .ad-hero h2 { font-size: 1.5rem; font-weight: 700; line-height: 1.2; letter-spacing: -.01em; color: #fff; }
    .ad-hero-sub { font-size: .92rem; color: #c8d6ec; line-height: 1.5; }

    .ad-chips { display: flex; flex-wrap: wrap; gap: 8px; }
    .ad-chip {
        display: inline-flex; align-items: center; gap: 8px;
        background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.2);
        border-radius: 99px; padding: 8px 14px; font-size: .84rem; font-weight: 600; line-height: 1.25;
        max-width: 100%;
    }
    .ad-dot { width: 9px; height: 9px; border-radius: 50%; flex: none; }
    .ad-dot-on  { background: #4ade80; box-shadow: 0 0 0 4px rgba(74,222,128,.22); }
    .ad-dot-off { background: #fbbf5a; box-shadow: 0 0 0 4px rgba(251,191,90,.22); }

    .ad-tiles { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .ad-tile {
        display: flex; align-items: center; gap: 12px; min-height: 64px; padding: 12px 14px;
        border-radius: 16px; background: rgba(255,255,255,.1); border: 1px solid rgba(255,255,255,.2);
        transition: background .15s, transform .1s;
    }
    .ad-tile:hover, .ad-tile:active { background: rgba(255,255,255,.2); }
    .ad-tile:active { transform: scale(.98); }
    .ad-tile-ico { width: 38px; height: 38px; border-radius: 11px; background: #fff; color: var(--ink); display: grid; place-items: center; flex: none; }
    .ad-tile-ico svg { width: 20px; height: 20px; }
    .ad-tile b { display: block; font-size: .95rem; font-weight: 600; line-height: 1.2; }
    .ad-tile small { display: block; font-size: .76rem; color: #bccbe3; line-height: 1.3; margin-top: 2px; }

    /* ================= ALERT ================= */
    .ad-alert {
        background: var(--rose-soft); border: 1px solid #f6c1ce; border-left: 5px solid var(--rose);
        border-radius: 16px; padding: 14px 16px; font-size: .92rem; color: #7f0d2a; line-height: 1.55;
    }
    .ad-alert b { display: block; font-size: 1rem; color: var(--rose); margin-bottom: 3px; }
    .ad-alert code { background: rgba(190,18,60,.1); padding: 1px 6px; border-radius: 5px; font-size: .88em; }

    /* ================= KPIs ================= */
    .ad-kpis { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
    .ad-kpi {
        position: relative; overflow: hidden; background: var(--paper);
        border: 1px solid var(--line); border-radius: 18px; padding: 16px 14px 14px;
        display: flex; flex-direction: column; gap: 12px; min-width: 0;
        box-shadow: 0 6px 16px -12px rgba(11,29,56,.35);
    }
    .ad-kpi::before { content: ''; position: absolute; left: 0; right: 0; top: 0; height: 4px; background: var(--accent, var(--teal)); }
    .ad-kpi.t-teal  { --accent: var(--teal);  --soft: var(--teal-soft); }
    .ad-kpi.t-blue  { --accent: var(--blue);  --soft: var(--blue-soft); }
    .ad-kpi.t-green { --accent: var(--green); --soft: var(--green-soft); }
    .ad-kpi.t-amber { --accent: var(--amber); --soft: var(--amber-soft); }
    .ad-kpi-ico { width: 40px; height: 40px; border-radius: 12px; display: grid; place-items: center; background: var(--soft); color: var(--accent); }
    .ad-kpi-ico svg { width: 21px; height: 21px; }
    .ad-kpi-val { font-size: 1.85rem; font-weight: 700; line-height: 1.05; color: var(--ink); }
    .ad-kpi-val.txt { font-size: 1.15rem; line-height: 1.3; }
    .ad-kpi-lbl { font-size: .84rem; color: var(--muted); line-height: 1.35; margin-top: 4px; }
    .ad-kpi.wide { grid-column: 1 / -1; }

    /* ================= CARDS ================= */
    .ad-panels { display: grid; gap: 16px; min-width: 0; }
    .ad-card {
        background: var(--paper); border: 1px solid var(--line); border-radius: 20px;
        padding: 18px 16px 8px; min-width: 0; box-shadow: 0 6px 16px -12px rgba(11,29,56,.3);
    }
    .ad-card-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 8px; }
    .ad-card-head h3 { font-size: 1.1rem; font-weight: 700; color: var(--ink); line-height: 1.25; }
    .ad-card-head p { font-size: .84rem; color: var(--muted); margin-top: 3px; line-height: 1.4; }

    .ad-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        min-height: 48px; padding: 0 18px; border-radius: 13px;
        font: 600 .95rem 'Outfit', 'Roboto', system-ui, sans-serif;
        background: #fff; color: var(--ink-2); border: 1px solid var(--line); cursor: pointer;
        transition: border-color .15s, background .15s, transform .1s;
    }
    .ad-btn:hover, .ad-btn:active { border-color: var(--ink-2); background: #f5f8fc; }
    .ad-btn:active { transform: scale(.98); }
    .ad-btn svg { width: 16px; height: 16px; }
    .ad-head-btn { display: none; min-height: 42px; padding: 0 16px; font-size: .86rem; flex: none; }
    .ad-card-foot { padding: 10px 0 12px; border-top: 1px solid var(--line); }
    .ad-card-foot .ad-btn { width: 100%; }

    /* Role distribution */
    .ad-meter { display: flex; height: 14px; border-radius: 99px; overflow: hidden; background: #e8eef6; margin: 6px 0 16px; }
    .ad-meter span { display: block; height: 100%; }
    .ad-legend { display: grid; gap: 0; padding-bottom: 6px; }
    .ad-leg { display: flex; align-items: center; gap: 12px; padding: 12px 0; border-top: 1px solid var(--line); }
    .ad-leg:first-child { border-top: 0; }
    .ad-leg i { width: 12px; height: 12px; border-radius: 4px; flex: none; }
    .ad-leg-name { flex: 1; min-width: 0; font-weight: 600; color: var(--ink); font-size: .95rem; line-height: 1.3; overflow-wrap: anywhere; }
    .ad-leg-n { font-weight: 700; color: var(--ink); font-size: 1rem; }
    .ad-leg-p { font-size: .8rem; color: var(--muted); min-width: 42px; text-align: right; }
    .ad-health { background: var(--green-soft); border-radius: 14px; padding: 12px 14px; margin-bottom: 14px; }
    .ad-health-top { display: flex; justify-content: space-between; gap: 10px; font-size: .88rem; font-weight: 600; color: var(--green); margin-bottom: 8px; }
    .ad-health-bar { height: 8px; border-radius: 99px; background: rgba(21,128,61,.18); overflow: hidden; }
    .ad-health-bar span { display: block; height: 100%; background: var(--green); border-radius: 99px; }

    /* Rows */
    .ad-row { display: flex; gap: 13px; align-items: flex-start; padding: 15px 0; border-top: 1px solid var(--line); min-width: 0; }
    .ad-row:first-of-type { border-top: 0; }
    .ad-avatar {
        width: 46px; height: 46px; border-radius: 14px; flex: none;
        display: grid; place-items: center; font-weight: 700; font-size: 1.1rem; color: #fff;
        background: linear-gradient(135deg, var(--teal), var(--blue));
    }
    .ad-log-ico { width: 46px; height: 46px; border-radius: 14px; flex: none; display: grid; place-items: center; background: var(--blue-soft); color: var(--blue); }
    .ad-log-ico svg { width: 22px; height: 22px; }
    .ad-row-main { flex: 1; min-width: 0; }
    .ad-row-title { font-weight: 600; color: var(--ink); font-size: 1rem; line-height: 1.3; overflow-wrap: anywhere; }
    .ad-row-sub { font-size: .86rem; color: var(--muted); margin-top: 3px; line-height: 1.4; overflow-wrap: anywhere; word-break: break-word; }
    .ad-row-meta { display: flex; flex-wrap: wrap; gap: 6px 8px; margin-top: 9px; align-items: center; }
    .ad-when { display: inline-flex; align-items: center; gap: 6px; font-size: .8rem; color: var(--muted); margin-top: 9px; line-height: 1.3; }
    .ad-when svg { width: 14px; height: 14px; flex: none; }
    .ad-pill { display: inline-block; padding: 4px 11px; border-radius: 99px; font-size: .76rem; font-weight: 600; line-height: 1.3; }
    .ad-pill-role { background: var(--blue-soft); color: var(--blue); }
    .ad-pill-ok   { background: var(--green-soft); color: var(--green); }
    .ad-pill-warn { background: var(--amber-soft); color: var(--amber); }
    .ad-code {
        display: inline-block; max-width: 100%;
        font-family: ui-monospace, 'Roboto Mono', Menlo, Consolas, monospace;
        font-size: .84rem; font-weight: 600; color: var(--ink-2); background: var(--blue-soft);
        padding: 4px 10px; border-radius: 8px; overflow-wrap: anywhere; word-break: break-word; line-height: 1.4;
    }

    .ad-empty { text-align: center; padding: 30px 12px 34px; color: var(--muted); font-size: .92rem; line-height: 1.5; }
    .ad-empty b { display: block; color: var(--ink); font-size: 1rem; margin-bottom: 4px; }

    /* ================= TABLET ================= */
    @media (min-width: 640px) {
        .ad { gap: 20px; }
        .ad-hero { padding: 28px; }
        .ad-hero h2 { font-size: 1.9rem; }
        .ad-hero-avatar { width: 62px; height: 62px; font-size: 1.6rem; }
        .ad-tiles { grid-template-columns: repeat(2, minmax(0, 340px)); }
        .ad-kpis { grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; }
        .ad-kpi.wide { grid-column: auto; }
        .ad-kpi { padding: 20px 18px 18px; }
        .ad-card { padding: 22px 22px 10px; }
        .ad-head-btn { display: inline-flex; }
        .ad-card-foot { display: none; }
    }

    /* ================= DESKTOP ================= */
    @media (min-width: 1024px) {
        .ad-panels { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; }
        .ad-roles { grid-column: 1 / -1; }
        .ad-roles-body { display: grid; grid-template-columns: 1fr 1.2fr; gap: 34px; align-items: start; }
        .ad-hero { padding: 34px 38px; }
        .ad-hero h2 { font-size: 2.15rem; }
    }

    /* ================= SMALL ANDROID (<=360px) ================= */
    @media (max-width: 360px) {
        .ad { gap: 14px; }
        .ad-hero { padding: 18px 14px 14px; border-radius: 18px; }
        .ad-hero h2 { font-size: 1.3rem; }
        .ad-hero-avatar { width: 46px; height: 46px; font-size: 1.2rem; border-radius: 13px; }
        .ad-tiles { grid-template-columns: 1fr; }
        .ad-kpis { gap: 10px; }
        .ad-kpi { padding: 14px 12px 12px; }
        .ad-kpi-val { font-size: 1.6rem; }
        .ad-card { padding: 16px 13px 6px; border-radius: 18px; }
        .ad-avatar, .ad-log-ico { width: 42px; height: 42px; }
    }

    @media (prefers-reduced-motion: reduce) { .ad * { transition: none !important; } }
</style>

<div class="ad">

    <?php if (!$dbConnected): ?>
        <div class="ad-alert" role="alert">
            <b>Database connection notice</b>
            Unable to connect to PostgreSQL. Please verify that the database server is running and configured correctly in <code>.env</code>.
        </div>
    <?php endif; ?>

    <!-- ===== Hero ===== -->
    <section class="ad-hero" aria-label="Welcome">
        <div class="ad-hero-top">
            <div class="ad-hero-avatar" aria-hidden="true"><?= ad_e(ad_initial($firstName)) ?></div>
            <div>
                <p class="ad-date"><?= date('l, d F Y') ?></p>
                <h2 class="ad-wrap-text"><?= ad_e($greeting) ?>, <?= ad_e($firstName) ?></h2>
            </div>
        </div>
        <p class="ad-hero-sub">Here is the state of your institution at a glance.</p>

        <div class="ad-chips">
            <span class="ad-chip">
                <i class="ad-dot <?= $hasCycle ? 'ad-dot-on' : 'ad-dot-off' ?>"></i>
                <?= $hasCycle ? 'Active cycle: ' . ad_e($stats['active_cycle']) : 'No active cycle' ?>
            </span>
            <span class="ad-chip">
                <i class="ad-dot <?= $dbConnected ? 'ad-dot-on' : 'ad-dot-off' ?>"></i>
                <?= $dbConnected ? 'Database online' : 'Database offline' ?>
            </span>
        </div>

        <div class="ad-tiles">
            <a href="users.php" class="ad-tile">
                <span class="ad-tile-ico" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6"/><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.4c2 .7 3.5 2.4 3.5 5.6"/></svg>
                </span>
                <span><b>Manage users</b><small>Accounts, roles and status</small></span>
            </a>
            <a href="audit_logs.php" class="ad-tile">
                <span class="ad-tile-ico" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l8 3v6c0 4.5-3.2 8-8 9-4.8-1-8-4.5-8-9V6z"/><path d="M9 12l2 2 4-4"/></svg>
                </span>
                <span><b>Audit trail</b><small>Every system action</small></span>
            </a>
        </div>
    </section>

    <!-- ===== KPIs ===== -->
    <section class="ad-kpis" aria-label="Summary">
        <div class="ad-kpi t-teal">
            <div class="ad-kpi-ico" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6"/><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.4c2 .7 3.5 2.4 3.5 5.6"/></svg>
            </div>
            <div><div class="ad-kpi-val"><?= number_format($stats['users']) ?></div><div class="ad-kpi-lbl">Registered accounts</div></div>
        </div>
        <div class="ad-kpi t-blue">
            <div class="ad-kpi-ico" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18M5 21V9l7-5 7 5v12M9 21v-6h6v6"/></svg>
            </div>
            <div><div class="ad-kpi-val"><?= number_format($stats['departments']) ?></div><div class="ad-kpi-lbl">Academic departments</div></div>
        </div>
        <div class="ad-kpi t-green">
            <div class="ad-kpi-ico" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg>
            </div>
            <div><div class="ad-kpi-val"><?= number_format($stats['projects']) ?></div><div class="ad-kpi-lbl">Capstone projects</div></div>
        </div>
        <div class="ad-kpi t-amber wide">
            <div class="ad-kpi-ico" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18"/></svg>
            </div>
            <div>
                <div class="ad-kpi-val txt ad-wrap-text"><?= ad_e($stats['active_cycle']) ?></div>
                <div class="ad-kpi-lbl">Active cycle &middot; <?= number_format($stats['cycles']) ?> total</div>
            </div>
        </div>
    </section>

    <div class="ad-panels">

        <!-- ===== Role breakdown ===== -->
        <?php if (!empty($roleBreakdown)): ?>
        <section class="ad-card ad-roles" aria-labelledby="ad-roles-h">
            <div class="ad-card-head">
                <div>
                    <h3 id="ad-roles-h">Users by role</h3>
                    <p>How your <?= number_format($stats['users']) ?> accounts are distributed.</p>
                </div>
            </div>
            <div class="ad-roles-body">
                <?php
                    $pieStops = [];
                    $accDeg = 0.0;
                    foreach ($roleBreakdown as $i => $rb) {
                        $pct = ((int)$rb['total'] / $roleTotal) * 360;
                        $nextDeg = $accDeg + $pct;
                        $col = $roleColors[$i % count($roleColors)];
                        $pieStops[] = "{$col} " . round($accDeg, 2) . "deg " . round($nextDeg, 2) . "deg";
                        $accDeg = $nextDeg;
                    }
                    $pieGradient = !empty($pieStops) ? implode(', ', $pieStops) : '#e4e4e7 0deg 360deg';
                ?>
                <div style="display:flex;flex-direction:column;align-items:center;gap:18px;">
                    <div role="img" aria-label="Pie chart of users by role" style="position:relative;width:180px;height:180px;border-radius:50%;background:conic-gradient(<?= $pieGradient ?>);box-shadow:0 8px 24px rgba(15,23,42,0.10);display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                        <div style="width:104px;height:104px;border-radius:50%;background:#FFFFFF;box-shadow:inset 0 2px 6px rgba(15,23,42,0.06);display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;">
                            <span style="font-size:1.35rem;font-weight:800;color:#18181B;line-height:1.1;"><?= number_format($stats['users']) ?></span>
                            <span style="font-size:0.7rem;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:#71717A;">Users</span>
                        </div>
                    </div>
                    <div class="ad-health" style="width:100%;">
                        <div class="ad-health-top"><span>Active accounts</span><span><?= number_format($activeUsers) ?> of <?= number_format($stats['users']) ?> (<?= $activePct ?>%)</span></div>
                        <div class="ad-health-bar"><span style="width:<?= $activePct ?>%"></span></div>
                    </div>
                </div>
                <div class="ad-legend">
                    <?php foreach ($roleBreakdown as $i => $rb): ?>
                        <div class="ad-leg">
                            <i style="background:<?= $roleColors[$i % count($roleColors)] ?>"></i>
                            <span class="ad-leg-name"><?= ad_e($rb['role_name']) ?></span>
                            <span class="ad-leg-n"><?= number_format((int)$rb['total']) ?></span>
                            <span class="ad-leg-p"><?= round((int)$rb['total'] / $roleTotal * 100) ?>%</span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <!-- ===== Recent users ===== -->
        <section class="ad-card" aria-labelledby="ad-users-h">
            <div class="ad-card-head">
                <div>
                    <h3 id="ad-users-h">Recently registered</h3>
                    <p>Latest 5 accounts</p>
                </div>
                <a href="users.php" class="ad-btn ad-head-btn">Manage users</a>
            </div>

            <?php if (empty($recentUsers)): ?>
                <div class="ad-empty"><b>No user records yet</b>New registrations will appear here.</div>
            <?php else: ?>
                <?php foreach ($recentUsers as $u):
                    $isActive = ($u['status'] ?? '') === 'active';
                    $ts  = strtotime((string)$u['created_at']);
                    $ago = ad_ago((string)$u['created_at']);
                ?>
                    <div class="ad-row">
                        <div class="ad-avatar" aria-hidden="true"><?= ad_e(ad_initial((string)$u['full_name'])) ?></div>
                        <div class="ad-row-main">
                            <div class="ad-row-title"><?= ad_e($u['full_name']) ?></div>
                            <div class="ad-row-sub"><?= ad_e($u['email']) ?></div>
                            <div class="ad-row-meta">
                                <span class="ad-pill ad-pill-role"><?= ad_e($u['role_name']) ?></span>
                                <span class="ad-pill <?= $isActive ? 'ad-pill-ok' : 'ad-pill-warn' ?>"><?= ad_e(ucfirst((string)$u['status'])) ?></span>
                            </div>
                            <div class="ad-when">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                                Registered <?= $ts ? date('d M Y', $ts) : '-' ?><?= $ago ? ' &middot; ' . ad_e($ago) : '' ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <div class="ad-card-foot"><a href="users.php" class="ad-btn">Manage all users</a></div>
        </section>

        <!-- ===== Audit trail ===== -->
        <section class="ad-card" aria-labelledby="ad-logs-h">
            <div class="ad-card-head">
                <div>
                    <h3 id="ad-logs-h">System audit trail</h3>
                    <p>Latest 6 recorded actions</p>
                </div>
                <a href="audit_logs.php" class="ad-btn ad-head-btn">Full audit trail</a>
            </div>

            <?php if (empty($recentLogs)): ?>
                <div class="ad-empty"><b>No audit records yet</b>System activity will be recorded here.</div>
            <?php else: ?>
                <?php foreach ($recentLogs as $log):
                    $ts  = strtotime((string)$log['created_at']);
                    $ago = ad_ago((string)$log['created_at']);
                ?>
                    <div class="ad-row">
                        <div class="ad-log-ico" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l8 3v6c0 4.5-3.2 8-8 9-4.8-1-8-4.5-8-9V6z"/><path d="M9 12l2 2 4-4"/></svg>
                        </div>
                        <div class="ad-row-main">
                            <span class="ad-code"><?= ad_e($log['action']) ?></span>
                            <div class="ad-row-sub" style="margin-top:8px;">
                                By <strong style="color:var(--ink);font-weight:600;"><?= ad_e($log['full_name'] ?? 'System / Anonymous') ?></strong>
                            </div>
                            <div class="ad-row-sub">IP <?= ad_e($log['ip_address'] ?? '-') ?></div>
                            <div class="ad-when">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                                <?= $ts ? date('d M Y, H:i', $ts) : '-' ?><?= $ago ? ' &middot; ' . ad_e($ago) : '' ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <div class="ad-card-foot"><a href="audit_logs.php" class="ad-btn">View full audit trail</a></div>
        </section>

    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>