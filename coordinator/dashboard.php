<?php
/**
 * Capstone Nexus - Project Coordinator Dashboard (coordinator/dashboard.php)
 * Modules 4, 10, 11: Workflow status, proposals pending review, guide allocation alerts,
 * and Chart.js departmental project health analytics.
 *
 * Mobile-first, Android-optimised UI: tappable KPI cards, quick-action chips,
 * doughnut chart with a custom legend, and a proposals table that becomes cards on phones.
 */

declare(strict_types=1);

$pageTitle = 'Project Coordinator Dashboard';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Utils\Functions;

Auth::requireRole('coordinator');
require_once __DIR__ . '/../includes/header.php';

$stats = [
    'pending_proposals' => 0,
    'active_projects'   => 0,
    'unassigned_guides' => 0,
    'completed_reviews' => 0,
];

$pendingProposals = [];
$activeCycle = null;
$healthCounts = ['On Track' => 0, 'Needs Attention' => 0, 'Delayed' => 0, 'Insufficient Data' => 0];

try {
    $pdo = Database::getConnection();

    // Active cycle
    $activeCycle = $pdo->query("SELECT id, code, name FROM academic_cycles WHERE is_active = TRUE LIMIT 1")->fetch();
    $cycleId = $activeCycle ? (int)$activeCycle['id'] : 0;

    // Metrics
    $stats['pending_proposals'] = (int)$pdo->query("SELECT COUNT(*) FROM proposals WHERE status = 'pending'")->fetchColumn();
    $stats['active_projects'] = (int)$pdo->query("SELECT COUNT(*) FROM projects WHERE status IN ('proposal_approved', 'in_progress', 'under_review')")->fetchColumn();
    $stats['unassigned_guides'] = (int)$pdo->query("
        SELECT COUNT(*) FROM projects p
        WHERE p.status != 'proposal_rejected'
        AND NOT EXISTS (SELECT 1 FROM guide_allocations ga WHERE ga.project_id = p.id AND ga.status = 'active')
    ")->fetchColumn();
    $stats['completed_reviews'] = (int)$pdo->query("SELECT COUNT(*) FROM evaluations WHERE status = 'submitted'")->fetchColumn();

    // Proposals needing review
    $stmtProp = $pdo->query("
        SELECT pr.id, pr.title, pr.created_at, pr.version_number,
               p.project_code, t.team_name, u.full_name as leader_name
        FROM proposals pr
        JOIN projects p ON pr.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        JOIN users u ON t.created_by_student_id = u.id
        WHERE pr.status = 'pending'
        ORDER BY pr.created_at ASC
        LIMIT 5
    ");
    $pendingProposals = $stmtProp->fetchAll();

    // Compute Health Counts for active projects
    $stmtPrjs = $pdo->query("SELECT id FROM projects WHERE status IN ('proposal_approved', 'in_progress')");
    $projects = $stmtPrjs->fetchAll();
    foreach ($projects as $pr) {
        $health = Functions::calculateProjectHealth((int)$pr['id']);
        $statusKey = $health['status'];
        if (isset($healthCounts[$statusKey])) {
            $healthCounts[$statusKey]++;
        }
    }

} catch (\Throwable $e) {
    error_log("Coordinator dashboard error: " . $e->getMessage());
}

/* ---------- View helpers ---------- */
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$healthTotal = array_sum($healthCounts);
$firstName = trim((string)strtok((string)($userName ?? 'Coordinator'), ' ')) ?: 'Coordinator';
$greetingText = $greeting ?? 'Welcome back';
$unassigned = (int)$stats['unassigned_guides'];

$kpis = [
    [
        'label' => 'Proposals Pending Review', 'value' => $stats['pending_proposals'], 'sub' => 'Require coordinator decision',
        'href'  => 'proposals.php', 'tone' => 'amber',
        'icon'  => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
    ],
    [
        'label' => 'Active Capstone Projects', 'value' => $stats['active_projects'], 'sub' => 'In current academic phase',
        'href'  => 'projects.php', 'tone' => 'orange',
        'icon'  => 'M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5',
    ],
    [
        'label' => 'Unassigned Projects', 'value' => $unassigned, 'sub' => $unassigned > 0 ? 'Awaiting guide allocation' : 'All projects have a guide',
        'href'  => 'guide_allocation.php', 'tone' => $unassigned > 0 ? 'rose' : 'green',
        'icon'  => 'M16 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2M8.5 11a4 4 0 100-8 4 4 0 000 8zM17 11l2 2 4-4',
    ],
    [
        'label' => 'Evaluations Submitted', 'value' => $stats['completed_reviews'], 'sub' => 'Completed rubric scorings',
        'href'  => 'reports.php', 'tone' => 'green',
        'icon'  => 'M9 11l3 3L22 4M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11',
    ],
];

$quickActions = [
    ['proposals.php',        'Review Proposals', 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
    ['guide_allocation.php', 'Allocate Guides',  'M16 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2M8.5 11a4 4 0 100-8 4 4 0 000 8zM17 11l2 2 4-4'],
    ['review_schedule.php',  'Schedule Reviews', 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 012 2v14a2 2 0 01-2 2H5a2 2 0 01-2-2V6a2 2 0 012-2z'],
    ['reports.php',          'Reports',          'M18 20V10M12 20V4M6 20v-6'],
];

$healthMeta = [
    'On Track'          => '#16A34A',
    'Needs Attention'   => '#F59E0B',
    'Delayed'           => '#DC2626',
    'Insufficient Data' => '#A1A1AA',
];
?>

<style>
    /* -------------------------------------------------------------
       Coordinator Dashboard - Orange / Charcoal, mobile-first
       ------------------------------------------------------------- */
    .cd-page {
        --cd-heading: #18181B;
        --cd-body: #52525B;
        --cd-muted: #71717A;
        --cd-line: #E4E4E7;
        --cd-orange: #EA580C;
        --cd-orange-dark: #C2410C;
        --cd-orange-bg: #FFF7ED;
        --cd-shadow: 0 10px 30px -10px rgba(24, 24, 27, 0.12), 0 0 0 1px rgba(255, 255, 255, 0.9);
        max-width: 1240px; margin: 0 auto; color: var(--cd-body);
    }
    .cd-page * { min-width: 0; }

    /* ---------- Welcome strip ---------- */
    .cd-welcome { display: flex; align-items: flex-end; justify-content: space-between; flex-wrap: wrap; gap: 14px 20px; margin-bottom: 18px; }
    .cd-welcome h2 { margin: 0; font-family: var(--font-app); font-size: 1.6rem; font-weight: 800; letter-spacing: -0.03em; color: var(--cd-heading); line-height: 1.2; }
    .cd-welcome p { margin: 4px 0 0; font-size: 0.9rem; color: var(--cd-muted); }
    .cd-cycle-chip {
        display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px; border-radius: 100px;
        background: rgba(255,255,255,.9); border: 1px solid var(--cd-line); box-shadow: 0 4px 14px -6px rgba(24,24,27,.12);
        font-size: 0.8rem; font-weight: 700; color: var(--cd-heading);
    }
    .cd-cycle-chip .dot { width: 8px; height: 8px; border-radius: 50%; background: #16A34A; box-shadow: 0 0 0 4px rgba(22,163,74,.18); }

    /* ---------- Quick actions ---------- */
    .cd-actions { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 22px; }
    .cd-action {
        display: inline-flex; align-items: center; gap: 8px; min-height: 44px; padding: 0 16px;
        border-radius: 14px; text-decoration: none; white-space: nowrap;
        background: rgba(255,255,255,.92); border: 1px solid var(--cd-line); color: var(--cd-heading);
        font-family: var(--font-app); font-size: 0.86rem; font-weight: 700;
        box-shadow: 0 4px 14px -8px rgba(24,24,27,.18);
        transition: transform .2s, box-shadow .2s, border-color .2s, color .2s, background .2s;
    }
    .cd-action svg { color: var(--cd-orange); flex-shrink: 0; }
    .cd-action:active { transform: scale(.97); background: var(--cd-orange-bg); }

    /* ---------- KPI cards ---------- */
    .cd-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 18px; margin-bottom: 24px; }
    .cd-kpi {
        position: relative; display: flex; flex-direction: column; gap: 14px; padding: 20px 20px 18px;
        border-radius: 20px; text-decoration: none; color: inherit; overflow: hidden;
        background: rgba(255,255,255,.88); border: 1px solid var(--cd-line);
        -webkit-backdrop-filter: blur(18px); backdrop-filter: blur(18px);
        box-shadow: var(--cd-shadow);
        transition: transform .25s cubic-bezier(.16,1,.3,1), box-shadow .25s, border-color .25s;
    }
    .cd-kpi::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 4px; background: var(--t); }
    .cd-kpi.t-amber  { --t: #F59E0B; --tb: rgba(245,158,11,.12); --tc: #B45309; }
    .cd-kpi.t-orange { --t: #EA580C; --tb: rgba(234,88,12,.12);  --tc: #C2410C; }
    .cd-kpi.t-rose   { --t: #DC2626; --tb: rgba(220,38,38,.10);  --tc: #B91C1C; }
    .cd-kpi.t-green  { --t: #16A34A; --tb: rgba(22,163,74,.11);  --tc: #15803D; }
    .cd-kpi-top { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
    .cd-kpi-ico { width: 42px; height: 42px; flex-shrink: 0; border-radius: 13px; display: flex; align-items: center; justify-content: center; background: var(--tb); color: var(--tc); }
    .cd-kpi-go { color: var(--cd-muted); opacity: .7; flex-shrink: 0; }
    .cd-kpi-value { font-family: var(--font-app); font-size: 2.1rem; font-weight: 800; letter-spacing: -0.03em; line-height: 1; color: var(--tc); }
    .cd-kpi-label { font-size: 0.74rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--cd-muted); line-height: 1.3; margin-bottom: 4px; }
    .cd-kpi-sub { font-size: 0.8rem; color: var(--cd-muted); line-height: 1.4; margin-top: 6px; }

    /* ---------- Panels ---------- */
    .cd-grid { display: grid; grid-template-columns: minmax(0, 5fr) minmax(0, 7fr); gap: 22px; align-items: start; }
    .cd-card {
        background: rgba(255,255,255,.88); border: 1px solid var(--cd-line); border-radius: 22px;
        -webkit-backdrop-filter: blur(20px); backdrop-filter: blur(20px);
        box-shadow: var(--cd-shadow); padding: 24px 26px;
    }
    .cd-card-head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px 14px; margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px solid var(--cd-line); }
    .cd-card-head h3 { margin: 0; font-family: var(--font-app); font-size: 1.15rem; font-weight: 800; letter-spacing: -0.01em; color: var(--cd-heading); line-height: 1.3; }

    .cd-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 40px; padding: 0 14px;
        border-radius: 11px; text-decoration: none; white-space: nowrap; font-family: var(--font-app); font-size: 0.82rem; font-weight: 700;
        transition: transform .2s, box-shadow .2s, background .2s, color .2s;
    }
    .cd-btn:active { transform: scale(.97); }
    .cd-btn.primary { color: #fff; background: linear-gradient(135deg, #F97316, #EA580C 55%, #C2410C); box-shadow: 0 6px 16px rgba(234,88,12,.32); border: 1px solid rgba(255,255,255,.3); }
    .cd-btn.ghost { color: var(--cd-heading); background: #fff; border: 1px solid var(--cd-line); box-shadow: 0 2px 6px rgba(24,24,27,.05); }

    /* ---------- Chart ---------- */
    .cd-chart-wrap { position: relative; height: 230px; }
    .cd-legend { list-style: none; margin: 18px 0 0; padding: 0; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
    .cd-legend li { display: flex; align-items: center; gap: 10px; padding: 10px 12px; border-radius: 12px; background: #FAFAF9; border: 1px solid var(--cd-line); }
    .cd-legend .sw { width: 12px; height: 12px; border-radius: 4px; flex-shrink: 0; }
    .cd-legend .nm { flex: 1; font-size: 0.8rem; font-weight: 600; color: var(--cd-heading); line-height: 1.25; }
    .cd-legend .ct { font-family: var(--font-app); font-size: 0.95rem; font-weight: 800; color: var(--cd-heading); }
    .cd-legend .pc { font-size: 0.68rem; font-weight: 700; color: var(--cd-muted); margin-left: 4px; }
    .cd-empty { text-align: center; padding: 40px 16px; color: var(--cd-muted); font-size: 0.92rem; line-height: 1.55; }
    .cd-empty-ico { width: 60px; height: 60px; margin: 0 auto 12px; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: var(--cd-orange-bg); color: var(--cd-orange); border: 1px solid rgba(234,88,12,.2); }

    /* ---------- Proposals table ---------- */
    .cd-table-wrap { border: 1px solid var(--cd-line); border-radius: 16px; overflow: hidden; background: rgba(255,255,255,.7); }
    .cd-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .cd-table th { background: #FAFAF9; color: var(--cd-muted); text-align: left; font-size: 0.7rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; padding: 12px 16px; border-bottom: 1px solid var(--cd-line); }
    .cd-table td { padding: 14px 16px; border-bottom: 1px solid var(--cd-line); font-size: 0.88rem; color: var(--cd-body); vertical-align: middle; overflow-wrap: anywhere; }
    .cd-table tbody tr:last-child td { border-bottom: none; }
    .cd-table col.c-title { width: 38%; } .cd-table col.c-lead { width: 22%; } .cd-table col.c-date { width: 22%; } .cd-table col.c-act { width: 18%; }
    .cd-table .p-title { font-weight: 700; color: var(--cd-heading); line-height: 1.35; }
    .cd-table .p-team { font-size: 0.76rem; font-weight: 600; color: var(--cd-orange); margin-top: 2px; }
    .cd-table .act { text-align: right; }
    .cd-age { display: inline-block; margin-top: 4px; font-size: 0.66rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; padding: 2px 8px; border-radius: 100px; }
    .cd-age.ok { color: #15803D; background: rgba(22,163,74,.1); border: 1px solid rgba(22,163,74,.25); }
    .cd-age.mid { color: #B45309; background: rgba(245,158,11,.12); border: 1px solid rgba(245,158,11,.3); }
    .cd-age.old { color: #B91C1C; background: rgba(220,38,38,.09); border: 1px solid rgba(220,38,38,.25); }

    /* ---------- Hover (real hover devices only) ---------- */
    @media (hover: hover) and (pointer: fine) {
        .cd-action:hover { transform: translateY(-2px); border-color: rgba(234,88,12,.4); color: var(--cd-orange-dark); box-shadow: 0 10px 20px -8px rgba(234,88,12,.3); }
        .cd-kpi:hover { transform: translateY(-4px); border-color: rgba(234,88,12,.35); box-shadow: 0 22px 40px -12px rgba(234,88,12,.22); }
        .cd-btn.primary:hover { transform: translateY(-1.5px); box-shadow: 0 10px 22px rgba(234,88,12,.45); color: #fff; }
        .cd-btn.ghost:hover { color: var(--cd-orange); border-color: rgba(234,88,12,.4); transform: translateY(-1px); }
        .cd-table tbody tr:hover td { background: var(--cd-orange-bg); }
    }

    /* ---------- Tablet ---------- */
    @media (max-width: 1100px) {
        .cd-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .cd-grid { grid-template-columns: minmax(0, 1fr); gap: 18px; }
        .cd-legend { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    }
    @media (max-width: 860px) { .cd-legend { grid-template-columns: repeat(2, minmax(0, 1fr)); } }

    /* ---------- Phones ---------- */
    @media (max-width: 720px) {
        .cd-card, .cd-kpi { -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); }

        .cd-welcome { margin-bottom: 14px; }
        .cd-welcome h2 { font-size: 1.3rem; }
        .cd-welcome p { font-size: 0.84rem; }
        .cd-cycle-chip { font-size: 0.74rem; padding: 7px 12px; }

        /* quick actions: swipeable chip row */
        .cd-actions { flex-wrap: nowrap; overflow-x: auto; margin: 0 -14px 16px; padding: 2px 14px 6px; scroll-snap-type: x proximity; -webkit-overflow-scrolling: touch; scrollbar-width: none; }
        .cd-actions::-webkit-scrollbar { display: none; }
        .cd-action { scroll-snap-align: start; flex-shrink: 0; }

        /* KPI 2x2 */
        .cd-kpis { gap: 10px; margin-bottom: 16px; }
        .cd-kpi { padding: 14px 12px 12px 14px; gap: 10px; border-radius: 16px; }
        .cd-kpi-ico { width: 34px; height: 34px; border-radius: 10px; }
        .cd-kpi-ico svg { width: 18px; height: 18px; }
        .cd-kpi-value { font-size: 1.6rem; }
        .cd-kpi-label { font-size: 0.62rem; letter-spacing: 0.04em; }
        .cd-kpi-sub { font-size: 0.7rem; margin-top: 4px; }

        .cd-card { padding: 16px 14px; border-radius: 18px; }
        .cd-card-head { margin-bottom: 14px; padding-bottom: 12px; }
        .cd-card-head h3 { font-size: 1.05rem; }

        .cd-chart-wrap { height: 210px; }
        .cd-legend { gap: 8px; margin-top: 14px; }
        .cd-legend li { padding: 9px 10px; gap: 8px; }

        /* proposals: table -> cards */
        .cd-table-wrap { border: none; background: transparent; border-radius: 0; overflow: visible; }
        .cd-table, .cd-table tbody, .cd-table tr, .cd-table td { display: block; width: 100%; }
        .cd-table colgroup, .cd-table thead { display: none; }
        .cd-table tbody { display: flex; flex-direction: column; gap: 10px; }
        .cd-table tr { background: #fff; border: 1px solid var(--cd-line); border-radius: 16px; padding: 14px; box-shadow: 0 4px 14px -6px rgba(24,24,27,.1); }
        .cd-table td { padding: 0; border: none; font-size: 0.86rem; }
        .cd-table td.t-main { padding-bottom: 10px; }
        .cd-table td.t-lead, .cd-table td.t-date { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; padding: 8px 0; border-top: 1px dashed var(--cd-line); text-align: right; }
        .cd-table td.t-lead::before, .cd-table td.t-date::before { content: attr(data-label); flex-shrink: 0; text-align: left; font-size: 0.64rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--cd-muted); }
        .cd-table td.act { padding-top: 10px; text-align: left; }
        .cd-table td.act .cd-btn { width: 100%; min-height: 46px; }
        .cd-empty-row td { text-align: center !important; }
    }

    @media (max-width: 360px) {
        .cd-kpis { grid-template-columns: minmax(0, 1fr); }
        .cd-legend { grid-template-columns: minmax(0, 1fr); }
    }

    @media (prefers-reduced-motion: reduce) { * { transition-duration: 0.01ms !important; } }
</style>

<div class="cd-page">

    <!-- Welcome strip -->
    <div class="cd-welcome">
        <div>
            <h2><?= $e($greetingText) ?>, <?= $e($firstName) ?></h2>
            <p>Here&rsquo;s what needs your attention across the capstone programme.</p>
        </div>
        <span class="cd-cycle-chip"><span class="dot"></span> Cycle: <?= $e($activeCycle['code'] ?? 'All') ?><?= !empty($activeCycle['name']) ? ' &bull; ' . $e($activeCycle['name']) : '' ?></span>
    </div>

    <!-- Quick actions -->
    <nav class="cd-actions" aria-label="Quick actions">
        <?php foreach ($quickActions as [$href, $label, $icon]): ?>
            <a href="<?= $e($href) ?>" class="cd-action">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="<?= $icon ?>"/></svg>
                <?= $e($label) ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <!-- KPI cards (tap to open the related page) -->
    <div class="cd-kpis">
        <?php foreach ($kpis as $k): ?>
            <a href="<?= $e($k['href']) ?>" class="cd-kpi t-<?= $e($k['tone']) ?>" aria-label="<?= $e($k['label']) ?>: <?= (int)$k['value'] ?>">
                <div class="cd-kpi-top">
                    <span class="cd-kpi-ico"><svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="<?= $k['icon'] ?>"/></svg></span>
                    <svg class="cd-kpi-go" width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.4" d="M7 17L17 7M8 7h9v9"/></svg>
                </div>
                <div>
                    <div class="cd-kpi-label"><?= $e($k['label']) ?></div>
                    <div class="cd-kpi-value"><?= (int)$k['value'] ?></div>
                    <div class="cd-kpi-sub"><?= $e($k['sub']) ?></div>
                </div>
            </a>
        <?php endforeach; ?>
    </div>

    <div class="cd-grid">
        <!-- Health Analytics Chart (Module 11) -->
        <section class="cd-card" aria-labelledby="cdHealthTitle">
            <div class="cd-card-head">
                <h3 id="cdHealthTitle">Project Health Analytics</h3>
                <span class="badge badge-info">Cycle: <?= $e($activeCycle['code'] ?? 'All') ?></span>
            </div>

            <?php if ($healthTotal > 0): ?>
                <div class="cd-chart-wrap">
                    <canvas id="healthPieChart" role="img" aria-label="Project health distribution doughnut chart"></canvas>
                </div>
                <ul class="cd-legend">
                    <?php foreach ($healthCounts as $label => $count): ?>
                        <?php $pct = (int)round(($count / $healthTotal) * 100); ?>
                        <li>
                            <span class="sw" style="background: <?= $e($healthMeta[$label]) ?>;"></span>
                            <span class="nm"><?= $e($label) ?></span>
                            <span><span class="ct"><?= (int)$count ?></span><span class="pc"><?= $pct ?>%</span></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <div class="cd-empty">
                    <div class="cd-empty-ico"><svg width="28" height="28" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 20V10M12 20V4M6 20v-6"/></svg></div>
                    No active projects to analyse yet.<br>Health analytics will appear once projects are approved.
                </div>
            <?php endif; ?>
        </section>

        <!-- Proposals Pending Review -->
        <section class="cd-card" aria-labelledby="cdPropTitle">
            <div class="cd-card-head">
                <h3 id="cdPropTitle">Proposals Awaiting Approval</h3>
                <a href="proposals.php" class="cd-btn ghost">Review All &rarr;</a>
            </div>

            <div class="cd-table-wrap">
                <table class="cd-table">
                    <colgroup><col class="c-title"><col class="c-lead"><col class="c-date"><col class="c-act"></colgroup>
                    <thead>
                        <tr>
                            <th scope="col">Title / Team</th>
                            <th scope="col">Leader</th>
                            <th scope="col">Submitted</th>
                            <th scope="col" style="text-align:right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($pendingProposals)): ?>
                            <tr class="cd-empty-row">
                                <td colspan="4">
                                    <div class="cd-empty" style="padding:30px 10px;">
                                        <div class="cd-empty-ico" style="background:rgba(22,163,74,.1);color:#16A34A;border-color:rgba(22,163,74,.25);"><svg width="28" height="28" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.4" d="M5 13l4 4L19 7"/></svg></div>
                                        No pending proposals. All caught up!
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($pendingProposals as $p): ?>
                                <?php
                                    $ts = strtotime((string)$p['created_at']);
                                    $ageDays = $ts ? (int)max(0, floor((time() - $ts) / 86400)) : 0;
                                    $ageClass = $ageDays >= 7 ? 'old' : ($ageDays >= 3 ? 'mid' : 'ok');
                                    $ageText = $ageDays === 0 ? 'Today' : ($ageDays === 1 ? '1 day waiting' : $ageDays . ' days waiting');
                                ?>
                                <tr>
                                    <td class="t-main">
                                        <div class="p-title"><?= $e($p['title']) ?></div>
                                        <div class="p-team"><?= $e($p['team_name']) ?> (v<?= (int)$p['version_number'] ?>)</div>
                                        <span class="cd-age <?= $ageClass ?>"><?= $e($ageText) ?></span>
                                    </td>
                                    <td class="t-lead" data-label="Leader"><?= $e($p['leader_name']) ?></td>
                                    <td class="t-date" data-label="Submitted"><?= $ts ? $e(date('M d, Y', $ts)) : '&mdash;' ?></td>
                                    <td class="act">
                                        <a href="proposals.php?proposal_id=<?= (int)$p['id'] ?>" class="cd-btn primary">Evaluate</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var canvas = document.getElementById('healthPieChart');
    if (!canvas || typeof Chart === 'undefined') { return; }

    var labels = <?= json_encode(array_keys($healthCounts), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var values = <?= json_encode(array_values($healthCounts), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var colors = <?= json_encode(array_values($healthMeta), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var total = values.reduce(function (a, b) { return a + b; }, 0);

    /* Centre label: total project count */
    var centerText = {
        id: 'centerText',
        afterDraw: function (chart) {
            var ctx = chart.ctx, a = chart.chartArea;
            var x = (a.left + a.right) / 2, y = (a.top + a.bottom) / 2;
            ctx.save();
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillStyle = '#18181B';
            ctx.font = '800 28px Inter, system-ui, sans-serif';
            ctx.fillText(String(total), x, y - 8);
            ctx.fillStyle = '#71717A';
            ctx.font = '600 11px Inter, system-ui, sans-serif';
            ctx.fillText('ACTIVE PROJECTS', x, y + 16);
            ctx.restore();
        }
    };

    new Chart(canvas, {
        type: 'doughnut',
        data: {
            labels: labels,
            datasets: [{ data: values, backgroundColor: colors, borderColor: '#ffffff', borderWidth: 3, hoverOffset: 6 }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '68%',
            animation: { duration: 700 },
            plugins: {
                legend: { display: false }, /* custom legend below the chart is easier to read on phones */
                tooltip: {
                    backgroundColor: '#18181B',
                    padding: 10,
                    titleFont: { family: 'Inter', weight: '700' },
                    bodyFont: { family: 'Inter' },
                    callbacks: {
                        label: function (c) {
                            var pct = total ? Math.round((c.parsed / total) * 100) : 0;
                            return ' ' + c.parsed + ' project' + (c.parsed === 1 ? '' : 's') + ' (' + pct + '%)';
                        }
                    }
                }
            }
        },
        plugins: [centerText]
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
