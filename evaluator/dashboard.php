<?php
/**
 * Capstone Nexus - Project Evaluator Dashboard (evaluator/dashboard.php)
 * Module 9: Overview of assigned review rounds, scheduled oral defenses,
 * and scored project metrics.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Hero + completion meter, KPI tiles (2x2 on phones)
 * - Filter chips (All / Pending / Completed)
 * - Assignment table collapses into tappable review cards on phones
 *   with date/venue/marks rows and a full-width Score button
 * - 46-50px touch targets, safe-area aware, light-theme colours throughout
 */

declare(strict_types=1);

$pageTitle = 'Evaluator Dashboard';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;

Auth::requireRole('evaluator');

$evaluatorId = Auth::id();
$error = null;
$stats = [
    'assigned_reviews'  => 0,
    'pending_reviews'   => 0,
    'completed_reviews' => 0
];

$assignedReviews = [];

try {
    $pdo = Database::getConnection();

    $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM review_assignments WHERE evaluator_user_id = :uid");
    $stmtCount->execute([':uid' => $evaluatorId]);
    $stats['assigned_reviews'] = (int)$stmtCount->fetchColumn();

    $stmtPending = $pdo->prepare("SELECT COUNT(*) FROM review_assignments WHERE evaluator_user_id = :uid AND status = 'assigned'");
    $stmtPending->execute([':uid' => $evaluatorId]);
    $stats['pending_reviews'] = (int)$stmtPending->fetchColumn();

    $stmtCompleted = $pdo->prepare("SELECT COUNT(*) FROM review_assignments WHERE evaluator_user_id = :uid AND status = 'completed'");
    $stmtCompleted->execute([':uid' => $evaluatorId]);
    $stats['completed_reviews'] = (int)$stmtCompleted->fetchColumn();

    // Fetch assignments
    $stmt = $pdo->prepare("
        SELECT ra.id, ra.scheduled_datetime, ra.venue, ra.status,
               rr.round_name, rr.max_total_marks,
               p.id as project_id, p.project_code, p.title as project_title,
               t.team_name,
               (SELECT total_score FROM evaluations WHERE review_assignment_id = ra.id) as awarded_score
        FROM review_assignments ra
        JOIN review_rounds rr ON ra.review_round_id = rr.id
        JOIN projects p ON ra.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        WHERE ra.evaluator_user_id = :eid
        ORDER BY ra.status ASC, ra.scheduled_datetime ASC NULLS LAST
    ");
    $stmt->execute([':eid' => $evaluatorId]);
    $assignedReviews = $stmt->fetchAll();

} catch (\Throwable $e) {
    error_log("Evaluator dashboard error: " . $e->getMessage());
    $error = 'Service unavailable: Unable to load your review assignments right now. Please try again.';
}

$totalReviews = $stats['assigned_reviews'];
$completionPct = $totalReviews > 0 ? (int)round(($stats['completed_reviews'] / $totalReviews) * 100) : 0;
$todayStr = date('Y-m-d');
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f0f9ff">

<style>
    /* Evaluator Dashboard: Light Glass, Mobile-first (scoped under .ev-page) */
    .ev-page {
        --ev-glass: rgba(255, 255, 255, 0.86);
        --ev-border: rgba(255, 255, 255, 0.95);
        --ev-line: rgba(186, 230, 253, 0.7);
        --ev-heading: #0f172a;
        --ev-body: #475569;
        --ev-muted: #64748b;
        --ev-primary: #EA580C;
        --ev-primary-dark: #C2410C;
        --ev-sky: #38bdf8;
        --ev-indigo: #6366f1;
        --ev-emerald: #059669;
        --ev-amber: #d97706;
        --ev-rose: #e11d48;
        --ev-shadow: 0 20px 45px -12px rgba(14, 165, 233, 0.14), 0 0 0 1px rgba(255, 255, 255, 0.95);
        --ev-shadow-sm: 0 4px 16px -2px rgba(14, 165, 233, 0.1);

        max-width: 1240px;
        width: 100%;
        margin: 0 auto;
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Roboto', sans-serif;
        color: var(--ev-body);
        padding-bottom: calc(2.5rem + env(safe-area-inset-bottom, 0px));
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }
    .ev-page, .ev-page *, .ev-page *::before, .ev-page *::after { box-sizing: border-box; }
    .ev-page button, .ev-page a { touch-action: manipulation; }

    .ev-alert {
        display: flex; align-items: flex-start; gap: 12px; margin-bottom: 18px; padding: 14px 16px;
        border-radius: 16px; background: var(--ev-glass); border: 1px solid var(--ev-border);
        border-left: 5px solid var(--ev-rose); color: var(--ev-rose);
        box-shadow: var(--ev-shadow-sm); font-size: 0.92rem; font-weight: 600; line-height: 1.45;
    }
    .ev-alert svg { flex-shrink: 0; margin-top: 1px; }

    /* Hero */
    .ev-hero {
        position: relative; overflow: hidden;
        background: var(--ev-glass); backdrop-filter: blur(26px); -webkit-backdrop-filter: blur(26px);
        border: 1px solid var(--ev-border); border-radius: 24px;
        padding: 28px 32px; box-shadow: var(--ev-shadow); margin-bottom: 20px;
    }
    .ev-hero::before, .ev-card::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px;
        background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1);
    }
    .ev-chips { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 12px; }
    .ev-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.4rem, 5.8vw, 2rem); font-weight: 800; letter-spacing: -0.03em;
        line-height: 1.2; color: var(--ev-heading); margin: 0 0 6px;
    }
    .ev-desc { margin: 0; font-size: clamp(0.88rem, 3.5vw, 0.95rem); line-height: 1.55; color: var(--ev-muted); }

    .ev-meter { margin-top: 18px; }
    .ev-meter-meta { display: flex; justify-content: space-between; gap: 12px; font-size: 0.8rem; font-weight: 700; color: var(--ev-muted); margin-bottom: 7px; }
    .ev-meter-meta b { color: var(--ev-primary); font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); }
    .ev-meter-track { height: 10px; border-radius: 100px; background: rgba(186, 230, 253, 0.5); overflow: hidden; }
    .ev-meter-fill { height: 100%; border-radius: 100px; background: linear-gradient(90deg, #38bdf8, #EA580C 60%, #059669); transition: width 0.7s cubic-bezier(0.16, 1, 0.3, 1); }

    /* KPIs */
    .ev-kpis { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; margin-bottom: 20px; }
    .ev-kpi {
        background: var(--ev-glass); border: 1px solid var(--ev-border); border-top: 3px solid var(--ev-sky);
        border-radius: 20px; padding: 18px 20px; box-shadow: var(--ev-shadow-sm); min-width: 0;
        display: flex; flex-direction: column; gap: 4px;
    }
    .ev-kpi.warn { border-top-color: var(--ev-amber); }
    .ev-kpi.ok { border-top-color: var(--ev-emerald); }
    .ev-kpi.role { border-top-color: var(--ev-indigo); }
    .ev-kpi-label { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.7rem; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: var(--ev-muted); }
    .ev-kpi-value { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: clamp(1.6rem, 6.5vw, 2rem); font-weight: 800; line-height: 1.1; color: var(--ev-heading); }
    .ev-kpi.warn .ev-kpi-value { color: var(--ev-amber); }
    .ev-kpi.ok .ev-kpi-value { color: var(--ev-emerald); }
    .ev-kpi.role .ev-kpi-value { font-size: 1.05rem; line-height: 1.3; color: var(--ev-indigo); padding: 5px 0 3px; }
    .ev-kpi-sub { font-size: 0.78rem; color: var(--ev-muted); line-height: 1.35; }

    /* Card */
    .ev-card {
        position: relative; overflow: hidden;
        background: var(--ev-glass); backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
        border: 1px solid var(--ev-border); border-radius: 24px;
        padding: 26px 28px; box-shadow: var(--ev-shadow);
    }
    .ev-card-head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px 14px; margin-bottom: 16px; }
    .ev-card-title {
        margin: 0; min-width: 0; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.05rem, 4.6vw, 1.3rem); font-weight: 800; letter-spacing: -0.01em; color: var(--ev-heading);
    }

    .ev-link-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 42px; padding: 0 16px;
        border-radius: 12px; text-decoration: none; white-space: nowrap;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.84rem; font-weight: 700;
        color: var(--ev-primary); background: rgba(234, 88, 12, 0.08); border: 1px solid rgba(234, 88, 12, 0.25);
        transition: background 0.2s ease;
    }
    .ev-link-btn:active { background: rgba(234, 88, 12, 0.18); }
    @media (hover: hover) { .ev-link-btn:hover { background: rgba(234, 88, 12, 0.16); color: var(--ev-primary-dark); } }

    /* Filter chips */
    .ev-filters { display: flex; gap: 8px; margin-bottom: 18px; overflow-x: auto; -webkit-overflow-scrolling: touch; scrollbar-width: none; padding-bottom: 2px; }
    .ev-filters::-webkit-scrollbar { display: none; }
    .ev-filter {
        flex: 0 0 auto; display: inline-flex; align-items: center; gap: 8px; min-height: 42px; padding: 0 16px;
        border-radius: 100px; cursor: pointer; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.84rem; font-weight: 700; color: var(--ev-muted); background: #fff; border: 1px solid var(--ev-line);
        transition: all 0.2s ease; user-select: none; -webkit-user-select: none;
    }
    .ev-filter .n { font-size: 0.72rem; padding: 3px 8px; border-radius: 100px; background: rgba(100, 116, 139, 0.12); color: var(--ev-muted); line-height: 1; }
    .ev-filter.active { color: #fff; border-color: transparent; background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 4px 12px rgba(234, 88, 12, 0.3); }
    .ev-filter.active .n { background: rgba(255, 255, 255, 0.25); color: #fff; }
    .ev-filter:focus-visible, .ev-btn:focus-visible, .ev-link-btn:focus-visible { outline: 3px solid rgba(56, 189, 248, 0.65); outline-offset: 2px; }

    /* Table (tablet/desktop) */
    .ev-table-wrap { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 16px; border: 1px solid var(--ev-line); background: #fff; }
    .ev-table { width: 100%; border-collapse: collapse; text-align: left; }
    .ev-table th {
        background: rgba(240, 246, 255, 0.75); font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.72rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--ev-muted);
        padding: 13px 16px; border-bottom: 1px solid var(--ev-line); white-space: nowrap;
    }
    .ev-table td { padding: 15px 16px; border-bottom: 1px solid var(--ev-line); vertical-align: middle; font-size: 0.9rem; color: var(--ev-body); }
    .ev-table tbody tr:last-child td { border-bottom: none; }
    @media (hover: hover) { .ev-table tbody tr:hover td { background: rgba(234, 88, 12, 0.03); } }

    .ev-round { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-weight: 800; color: var(--ev-heading); font-size: 0.96rem; line-height: 1.3; }
    .ev-project { font-weight: 700; color: var(--ev-heading); line-height: 1.35; }
    .ev-team { font-size: 0.78rem; color: var(--ev-muted); margin-top: 2px; }
    .ev-when { white-space: nowrap; font-weight: 600; color: var(--ev-heading); }
    .ev-tbd { color: var(--ev-muted); font-weight: 600; font-style: italic; }
    .ev-today {
        display: inline-block; margin-left: 6px; padding: 3px 8px; border-radius: 100px; vertical-align: middle;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.64rem; font-weight: 800; letter-spacing: 0.06em; text-transform: uppercase;
        background: rgba(234, 88, 12, 0.12); color: var(--ev-primary); border: 1px solid rgba(234, 88, 12, 0.3);
    }

    .ev-badge {
        display: inline-flex; align-items: center; justify-content: center; white-space: nowrap; line-height: 1;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-weight: 700; border-radius: 100px;
    }
    .ev-badge.marks { padding: 6px 12px; font-size: 0.8rem; background: rgba(99, 102, 241, 0.1); color: #4f46e5; border: 1px solid rgba(99, 102, 241, 0.28); }
    .ev-badge.status { padding: 6px 12px; font-size: 0.72rem; letter-spacing: 0.05em; text-transform: uppercase; }
    .ev-badge.status.done { background: rgba(5, 150, 105, 0.1); color: var(--ev-emerald); border: 1px solid rgba(5, 150, 105, 0.28); }
    .ev-badge.status.todo { background: rgba(217, 119, 6, 0.1); color: var(--ev-amber); border: 1px solid rgba(217, 119, 6, 0.28); }
    .ev-score { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-weight: 800; color: var(--ev-emerald); }
    .ev-score small { color: var(--ev-muted); font-weight: 600; }

    .ev-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px; white-space: nowrap;
        min-height: 42px; padding: 0 18px; border-radius: 12px; text-decoration: none; border: 1px solid transparent;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.84rem; font-weight: 700; color: #fff;
        background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 4px 12px rgba(234, 88, 12, 0.3);
        transition: transform 0.2s ease, box-shadow 0.2s ease;
    }
    .ev-btn.alt { color: var(--ev-primary); background: rgba(234, 88, 12, 0.08); border-color: rgba(234, 88, 12, 0.28); box-shadow: none; }
    .ev-btn:active { transform: scale(0.97); }
    @media (hover: hover) { .ev-btn:hover { transform: translateY(-1px); box-shadow: 0 8px 18px rgba(234, 88, 12, 0.4); color: #fff; } .ev-btn.alt:hover { color: var(--ev-primary-dark); box-shadow: none; background: rgba(234, 88, 12, 0.16); } }

    .ev-empty { text-align: center; padding: 40px 18px; color: var(--ev-muted); font-size: 0.92rem; line-height: 1.55; }
    .ev-empty strong { display: block; color: var(--ev-heading); font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.05rem; margin-bottom: 4px; }
    .ev-no-match { display: none; text-align: center; padding: 30px 16px; color: var(--ev-muted); font-size: 0.9rem; }

    /* ============================================================
       Responsive
       ============================================================ */
    @media (max-width: 900px) {
        .ev-hero { padding: 24px 24px; }
        .ev-card { padding: 22px 20px; }
        .ev-kpis { grid-template-columns: repeat(2, 1fr); gap: 14px; }
    }

    @media (max-width: 720px) {
        .ev-hero, .ev-card, .ev-kpi { backdrop-filter: none; -webkit-backdrop-filter: none; background: rgba(255, 255, 255, 0.95); }
        .ev-hero { padding: 22px 16px; border-radius: 22px; margin-bottom: 14px; }
        .ev-kpis { gap: 12px; margin-bottom: 14px; }
        .ev-kpi { padding: 14px; border-radius: 18px; }
        .ev-card { padding: 18px 14px; border-radius: 22px; }
        .ev-card-head .ev-link-btn { width: 100%; min-height: 46px; }

        .ev-filters { margin: 0 -14px 16px; padding: 0 14px 2px; }

        /* Table -> review cards */
        .ev-table-wrap { border: none; background: transparent; overflow: visible; border-radius: 0; }
        .ev-table, .ev-table tbody, .ev-table tr, .ev-table td { display: block; width: 100%; }
        .ev-table thead { display: none; }
        .ev-table tbody { display: flex; flex-direction: column; gap: 14px; }

        .ev-table tr.ev-row {
            display: grid; grid-template-columns: 1fr auto; column-gap: 10px; align-items: start;
            background: #fff; border: 1px solid var(--ev-line); border-left: 5px solid var(--ev-amber);
            border-radius: 18px; padding: 16px 16px 14px; box-shadow: var(--ev-shadow-sm);
        }
        .ev-table tr.ev-row.is-done { border-left-color: var(--ev-emerald); }
        .ev-table td { padding: 0; border-bottom: none; }

        .ev-table td.c-round { grid-column: 1; grid-row: 1; min-width: 0; }
        .ev-table td.c-status { grid-column: 2; grid-row: 1; width: auto; }
        .ev-table td.c-project { grid-column: 1 / -1; grid-row: 2; padding: 8px 0 12px; }
        .ev-project { font-size: 1rem; }

        .ev-table td.c-detail {
            grid-column: 1 / -1; display: flex; justify-content: space-between; align-items: flex-start; gap: 16px;
            padding: 10px 0; border-top: 1px dashed var(--ev-line); text-align: right;
        }
        .ev-table td.c-detail::before {
            content: attr(data-label); flex: 0 0 auto; padding-top: 2px; text-align: left;
            font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.7rem; font-weight: 700;
            letter-spacing: 0.06em; text-transform: uppercase; color: var(--ev-muted);
        }
        .ev-when { white-space: normal; }
        .ev-table td.c-action { grid-column: 1 / -1; padding-top: 12px; border-top: 1px dashed var(--ev-line); text-align: stretch; }
        .ev-table td.c-action .ev-btn { width: 100%; min-height: 50px; font-size: 0.92rem; }
        .ev-table tr.ev-empty-row, .ev-table tr.ev-empty-row td { display: block; }
    }

    @media (max-width: 380px) {
        .ev-card { padding: 16px 12px; }
        .ev-kpi-label { font-size: 0.66rem; }
        .ev-kpi.role .ev-kpi-value { font-size: 0.95rem; }
    }

    @media (prefers-reduced-motion: reduce) {
        .ev-meter-fill, .ev-btn, .ev-filter { transition: none; }
    }
</style>

<div class="ev-page">

    <?php if ($error): ?>
        <div class="ev-alert" role="alert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
    <?php endif; ?>

    <!-- Hero -->
    <div class="ev-hero">
        <div class="ev-chips">
            <span class="badge badge-info">Independent Evaluator</span>
            <span class="badge badge-secondary">External / Internal Jury</span>
        </div>
        <h1 class="ev-title">Evaluator Dashboard</h1>
        <p class="ev-desc">Review assigned rounds, attend scheduled oral defenses, and submit rubric scorecards.</p>

        <div class="ev-meter">
            <div class="ev-meter-meta">
                <span><?= $stats['completed_reviews'] ?> of <?= $totalReviews ?> evaluations completed</span>
                <b><?= $completionPct ?>%</b>
            </div>
            <div class="ev-meter-track" role="progressbar" aria-label="Evaluation completion" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $completionPct ?>">
                <div class="ev-meter-fill" style="width:<?= $completionPct ?>%;"></div>
            </div>
        </div>
    </div>

    <!-- KPIs -->
    <div class="ev-kpis">
        <div class="ev-kpi">
            <span class="ev-kpi-label">Total Assigned</span>
            <span class="ev-kpi-value"><?= $stats['assigned_reviews'] ?></span>
            <span class="ev-kpi-sub">All scheduled rounds</span>
        </div>
        <div class="ev-kpi warn">
            <span class="ev-kpi-label">Pending</span>
            <span class="ev-kpi-value"><?= $stats['pending_reviews'] ?></span>
            <span class="ev-kpi-sub">Awaiting score entry</span>
        </div>
        <div class="ev-kpi ok">
            <span class="ev-kpi-label">Completed</span>
            <span class="ev-kpi-value"><?= $stats['completed_reviews'] ?></span>
            <span class="ev-kpi-sub">Submitted scorecards</span>
        </div>
        <div class="ev-kpi role">
            <span class="ev-kpi-label">Portal Role</span>
            <span class="ev-kpi-value">Independent Evaluator</span>
            <span class="ev-kpi-sub">External / Internal Jury</span>
        </div>
    </div>

    <!-- Assignments -->
    <div class="ev-card">
        <div class="ev-card-head">
            <h3 class="ev-card-title">Review Rounds &amp; Defenses (<?= count($assignedReviews) ?>)</h3>
            <a href="schedule.php" class="ev-link-btn">Full Schedule &rarr;</a>
        </div>

        <?php if (!empty($assignedReviews)): ?>
            <div class="ev-filters" role="tablist" aria-label="Filter evaluations">
                <button type="button" class="ev-filter active" data-filter="all" role="tab" aria-selected="true">All <span class="n"><?= $totalReviews ?></span></button>
                <button type="button" class="ev-filter" data-filter="todo" role="tab" aria-selected="false">Pending <span class="n"><?= $stats['pending_reviews'] ?></span></button>
                <button type="button" class="ev-filter" data-filter="done" role="tab" aria-selected="false">Completed <span class="n"><?= $stats['completed_reviews'] ?></span></button>
            </div>
        <?php endif; ?>

        <div class="ev-table-wrap">
            <table class="ev-table">
                <thead>
                    <tr>
                        <th>Review Round</th>
                        <th>Project &amp; Team</th>
                        <th>Date &amp; Time</th>
                        <th>Venue</th>
                        <th>Max Marks</th>
                        <th>Status</th>
                        <th style="text-align:right;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($assignedReviews)): ?>
                        <tr class="ev-empty-row"><td colspan="7" class="ev-empty"><strong>No Review Assignments Yet</strong>Scheduled review rounds and defenses will appear here once the coordinator assigns them to you.</td></tr>
                    <?php else: ?>
                        <?php foreach ($assignedReviews as $r): ?>
                            <?php
                                $isDone = $r['status'] === 'completed';
                                $hasWhen = !empty($r['scheduled_datetime']);
                                $isToday = $hasWhen && date('Y-m-d', strtotime($r['scheduled_datetime'])) === $todayStr;
                            ?>
                            <tr class="ev-row <?= $isDone ? 'is-done' : '' ?>" data-status="<?= $isDone ? 'done' : 'todo' ?>">
                                <td class="c-round">
                                    <div class="ev-round"><?= htmlspecialchars($r['round_name']) ?></div>
                                </td>
                                <td class="c-project">
                                    <div class="ev-project"><?= htmlspecialchars($r['project_title']) ?></div>
                                    <div class="ev-team"><?= htmlspecialchars($r['team_name']) ?> (<?= htmlspecialchars($r['project_code']) ?>)</div>
                                </td>
                                <td class="c-detail" data-label="When">
                                    <?php if ($hasWhen): ?>
                                        <span class="ev-when"><?= date('M d, Y h:i A', strtotime($r['scheduled_datetime'])) ?><?php if ($isToday && !$isDone): ?><span class="ev-today">Today</span><?php endif; ?></span>
                                    <?php else: ?>
                                        <span class="ev-tbd">TBD</span>
                                    <?php endif; ?>
                                </td>
                                <td class="c-detail" data-label="Venue">
                                    <?php if (!empty($r['venue'])): ?>
                                        <?php
                                            $venue = trim((string)$r['venue']);
                                            $isUrl = preg_match('/^https?:\/\//i', $venue) === 1
                                                || (preg_match('/^[a-z0-9.-]+\.[a-z]{2,}(\/\S*)?$/i', $venue) === 1 && !str_contains($venue, ' '));
                                        ?>
                                        <?php if ($isUrl): ?>
                                            <?php $href = preg_match('/^https?:\/\//i', $venue) ? $venue : 'https://' . $venue; ?>
                                            <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="color:var(--orange-primary);text-decoration:underline;"><?= htmlspecialchars($venue, ENT_QUOTES, 'UTF-8') ?></a>
                                        <?php else: ?>
                                            <span><?= htmlspecialchars($venue, ENT_QUOTES, 'UTF-8') ?></span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="ev-tbd">TBD</span>
                                    <?php endif; ?>
                                </td>
                                <td class="c-detail" data-label="<?= $isDone && $r['awarded_score'] !== null ? 'Score' : 'Max Marks' ?>">
                                    <?php if ($isDone && $r['awarded_score'] !== null): ?>
                                        <span class="ev-score"><?= htmlspecialchars((string)$r['awarded_score']) ?> <small>/ <?= htmlspecialchars((string)$r['max_total_marks']) ?></small></span>
                                    <?php else: ?>
                                        <span class="ev-badge marks"><?= htmlspecialchars((string)$r['max_total_marks']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="c-status">
                                    <span class="ev-badge status <?= $isDone ? 'done' : 'todo' ?>"><?= htmlspecialchars(ucfirst((string)$r['status'])) ?></span>
                                </td>
                                <td class="c-action" style="text-align:right;">
                                    <a href="evaluation.php?assignment_id=<?= (int)$r['id'] ?>" class="ev-btn <?= $isDone ? 'alt' : '' ?>">
                                        <?= $isDone ? 'View / Edit Score' : 'Score Rubric' ?>
                                        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="ev-no-match" id="evNoMatch">No evaluations in this filter.</div>
    </div>
</div>

<script>
(function () {
    var chips = document.querySelectorAll('.ev-filter');
    if (!chips.length) return;
    var rows = document.querySelectorAll('.ev-row');
    var none = document.getElementById('evNoMatch');

    chips.forEach(function (chip) {
        chip.addEventListener('click', function () {
            var f = chip.getAttribute('data-filter');
            chips.forEach(function (c) {
                var on = c === chip;
                c.classList.toggle('active', on);
                c.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            var shown = 0;
            rows.forEach(function (row) {
                var show = f === 'all' || row.getAttribute('data-status') === f;
                row.style.display = show ? '' : 'none';
                if (show) shown++;
            });
            if (none) none.style.display = shown === 0 ? 'block' : 'none';
        });
    });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
