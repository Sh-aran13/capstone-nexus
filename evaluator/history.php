<?php
/**
 * Capstone Nexus - Evaluator Evaluation History (evaluator/history.php)
 * Module 9: Review historical evaluations, scores breakdown, and feedback comments.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Summary tiles (count / average / highest), live search
 * - History table collapses into scorecard cards on phones with a score bar,
 *   expandable jury feedback (strengths + weaknesses) and full-width action
 * - Light-theme colours, 46-52px touch targets, 16px inputs, safe-area aware
 */

declare(strict_types=1);

$pageTitle = 'Evaluation History';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;

Auth::requireRole('evaluator');

$evaluatorId = Auth::id();
$history = [];
$error = null;

try {
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare("
        SELECT e.*, rr.round_name, rr.max_total_marks,
               p.project_code, p.title as project_title,
               t.team_name, ra.id as assignment_id
        FROM evaluations e
        JOIN review_assignments ra ON e.review_assignment_id = ra.id
        JOIN review_rounds rr ON ra.review_round_id = rr.id
        JOIN projects p ON ra.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        WHERE ra.evaluator_user_id = :eid
        ORDER BY e.submitted_at DESC
    ");
    $stmt->execute([':eid' => $evaluatorId]);
    $history = $stmt->fetchAll();

} catch (\Throwable $e) {
    error_log("Evaluator history error: " . $e->getMessage());
    $error = 'Service unavailable: Unable to load your evaluation history right now. Please try again.';
}

// Derived metrics
$pcts = [];
foreach ($history as $h) {
    $max = (float)$h['max_total_marks'];
    $pcts[] = $max > 0 ? min(100, ((float)$h['total_score'] / $max) * 100) : 0.0;
}
$count = count($history);
$avgPct = $count > 0 ? (int)round(array_sum($pcts) / $count) : 0;
$topPct = $count > 0 ? (int)round(max($pcts)) : 0;

$tier = static function (int $pct): string {
    if ($pct >= 75) return 'high';
    if ($pct >= 50) return 'mid';
    return 'low';
};
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f0f9ff">

<style>
    /* Evaluation History: Light Glass, Mobile-first (scoped under .hs-page) */
    .hs-page {
        --hs-glass: rgba(255, 255, 255, 0.86);
        --hs-border: rgba(255, 255, 255, 0.95);
        --hs-line: rgba(186, 230, 253, 0.7);
        --hs-heading: #0f172a;
        --hs-body: #475569;
        --hs-muted: #64748b;
        --hs-primary: #EA580C;
        --hs-primary-dark: #C2410C;
        --hs-sky: #38bdf8;
        --hs-indigo: #6366f1;
        --hs-emerald: #059669;
        --hs-amber: #d97706;
        --hs-rose: #e11d48;
        --hs-shadow: 0 20px 45px -12px rgba(14, 165, 233, 0.14), 0 0 0 1px rgba(255, 255, 255, 0.95);
        --hs-shadow-sm: 0 4px 16px -2px rgba(14, 165, 233, 0.1);

        max-width: 1240px;
        width: 100%;
        margin: 0 auto;
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Roboto', sans-serif;
        color: var(--hs-body);
        padding-bottom: calc(2.5rem + env(safe-area-inset-bottom, 0px));
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }
    .hs-page, .hs-page *, .hs-page *::before, .hs-page *::after { box-sizing: border-box; }
    .hs-page button, .hs-page a, .hs-page summary, .hs-page input { touch-action: manipulation; }

    .hs-alert {
        display: flex; align-items: flex-start; gap: 12px; margin-bottom: 18px; padding: 14px 16px;
        border-radius: 16px; background: var(--hs-glass); border: 1px solid var(--hs-border);
        border-left: 5px solid var(--hs-rose); color: var(--hs-rose);
        box-shadow: var(--hs-shadow-sm); font-size: 0.92rem; font-weight: 600; line-height: 1.45;
    }
    .hs-alert svg { flex-shrink: 0; margin-top: 1px; }

    /* Hero */
    .hs-hero {
        position: relative; overflow: hidden;
        background: var(--hs-glass); backdrop-filter: blur(26px); -webkit-backdrop-filter: blur(26px);
        border: 1px solid var(--hs-border); border-radius: 24px;
        padding: 28px 32px; box-shadow: var(--hs-shadow); margin-bottom: 20px;
    }
    .hs-hero::before, .hs-card::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px;
        background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1);
    }
    .hs-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.35rem, 5.6vw, 1.9rem); font-weight: 800; letter-spacing: -0.03em;
        line-height: 1.2; color: var(--hs-heading); margin: 0 0 6px;
    }
    .hs-desc { margin: 0; font-size: clamp(0.88rem, 3.5vw, 0.95rem); line-height: 1.55; color: var(--hs-muted); }

    /* Summary tiles */
    .hs-stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14px; margin-top: 20px; }
    .hs-stat { background: #fff; border: 1px solid var(--hs-line); border-top: 3px solid var(--hs-sky); border-radius: 18px; padding: 14px 16px; box-shadow: var(--hs-shadow-sm); min-width: 0; }
    .hs-stat.avg { border-top-color: var(--hs-indigo); }
    .hs-stat.top { border-top-color: var(--hs-emerald); }
    .hs-stat-label { display: block; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.68rem; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: var(--hs-muted); }
    .hs-stat-value { display: block; margin-top: 4px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: clamp(1.4rem, 6vw, 1.8rem); font-weight: 800; line-height: 1.1; color: var(--hs-heading); }
    .hs-stat.avg .hs-stat-value { color: var(--hs-indigo); }
    .hs-stat.top .hs-stat-value { color: var(--hs-emerald); }

    /* Card */
    .hs-card {
        position: relative; overflow: hidden;
        background: var(--hs-glass); backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
        border: 1px solid var(--hs-border); border-radius: 24px;
        padding: 26px 28px; box-shadow: var(--hs-shadow);
    }
    .hs-card-head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px 16px; margin-bottom: 16px; }
    .hs-card-title {
        margin: 0; min-width: 0; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.05rem, 4.6vw, 1.3rem); font-weight: 800; letter-spacing: -0.01em; color: var(--hs-heading);
    }

    /* Search */
    .hs-search { position: relative; flex: 0 1 320px; min-width: 0; }
    .hs-search svg { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: var(--hs-muted); pointer-events: none; }
    .hs-search input {
        width: 100%; min-height: 46px; padding: 0 14px 0 42px; font-size: 16px; font-family: 'Inter', sans-serif; color: var(--hs-heading);
        background: rgba(248, 250, 252, 0.95); border: 1px solid rgba(186, 230, 253, 0.9); border-radius: 14px;
        transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
    }
    .hs-search input:focus { outline: none; background: #fff; border-color: var(--hs-primary); box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.16); }

    /* Table (tablet / desktop) */
    .hs-table-wrap { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 16px; border: 1px solid var(--hs-line); background: #fff; }
    .hs-table { width: 100%; border-collapse: collapse; text-align: left; }
    .hs-table th {
        background: rgba(240, 246, 255, 0.75); font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.72rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--hs-muted);
        padding: 13px 16px; border-bottom: 1px solid var(--hs-line); white-space: nowrap;
    }
    .hs-table td { padding: 15px 16px; border-bottom: 1px solid var(--hs-line); vertical-align: middle; font-size: 0.9rem; color: var(--hs-body); }
    .hs-table tbody tr:last-child td { border-bottom: none; }
    @media (hover: hover) { .hs-table tbody tr:hover td { background: rgba(234, 88, 12, 0.03); } }

    .hs-round { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-weight: 800; color: var(--hs-heading); font-size: 0.96rem; line-height: 1.3; }
    .hs-project { font-weight: 700; color: var(--hs-heading); line-height: 1.35; }
    .hs-team { font-size: 0.78rem; color: var(--hs-muted); margin-top: 2px; }
    .hs-when { white-space: nowrap; font-weight: 600; color: var(--hs-heading); }

    /* Score */
    .hs-score { min-width: 130px; }
    .hs-score-num { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.2rem; font-weight: 800; line-height: 1; }
    .hs-score-max { font-size: 0.78rem; font-weight: 600; color: var(--hs-muted); }
    .hs-score-pct { margin-left: 6px; font-size: 0.72rem; font-weight: 800; padding: 3px 8px; border-radius: 100px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); vertical-align: middle; }
    .hs-bar { height: 7px; border-radius: 100px; background: rgba(203, 213, 225, 0.5); overflow: hidden; margin-top: 8px; }
    .hs-bar-fill { height: 100%; border-radius: 100px; transition: width 0.6s cubic-bezier(0.16, 1, 0.3, 1); }
    .tier-high .hs-score-num { color: var(--hs-emerald); } .tier-high .hs-score-pct { background: rgba(5, 150, 105, 0.1); color: var(--hs-emerald); } .tier-high .hs-bar-fill { background: linear-gradient(90deg, #059669, #34d399); }
    .tier-mid .hs-score-num { color: var(--hs-amber); }    .tier-mid .hs-score-pct { background: rgba(217, 119, 6, 0.1); color: var(--hs-amber); }       .tier-mid .hs-bar-fill { background: linear-gradient(90deg, #d97706, #fbbf24); }
    .tier-low .hs-score-num { color: var(--hs-rose); }     .tier-low .hs-score-pct { background: rgba(225, 29, 72, 0.1); color: var(--hs-rose); }       .tier-low .hs-bar-fill { background: linear-gradient(90deg, #e11d48, #fb7185); }

    /* Feedback */
    .hs-fb { max-width: 300px; }
    .hs-fb details { border: 1px solid var(--hs-line); border-radius: 14px; background: rgba(248, 250, 252, 0.85); overflow: hidden; }
    .hs-fb summary {
        list-style: none; cursor: pointer; display: flex; align-items: center; justify-content: space-between; gap: 10px;
        min-height: 44px; padding: 8px 12px; user-select: none; -webkit-user-select: none;
        font-size: 0.82rem; color: var(--hs-body); line-height: 1.4;
    }
    .hs-fb summary::-webkit-details-marker { display: none; }
    .hs-fb summary:focus-visible, .hs-btn:focus-visible { outline: 3px solid rgba(56, 189, 248, 0.65); outline-offset: 2px; }
    .hs-fb-preview { display: -webkit-box; -webkit-line-clamp: 1; -webkit-box-orient: vertical; overflow: hidden; min-width: 0; }
    .hs-fb summary svg { flex-shrink: 0; color: var(--hs-muted); transition: transform 0.25s ease; }
    .hs-fb details[open] summary svg { transform: rotate(180deg); }
    .hs-fb details[open] .hs-fb-preview { -webkit-line-clamp: unset; display: block; font-weight: 700; color: var(--hs-heading); }
    .hs-fb-body { padding: 4px 12px 14px; border-top: 1px dashed var(--hs-line); font-size: 0.86rem; line-height: 1.6; color: var(--hs-body); }
    .hs-fb-block { margin-top: 10px; }
    .hs-fb-label { display: inline-block; margin-bottom: 3px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.68rem; font-weight: 800; letter-spacing: 0.06em; text-transform: uppercase; }
    .hs-fb-label.s { color: var(--hs-emerald); }
    .hs-fb-label.w { color: var(--hs-amber); }
    .hs-dash { color: var(--hs-muted); }

    .hs-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px; white-space: nowrap;
        min-height: 42px; padding: 0 18px; border-radius: 12px; text-decoration: none;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.84rem; font-weight: 700;
        color: var(--hs-primary); background: rgba(234, 88, 12, 0.08); border: 1px solid rgba(234, 88, 12, 0.28);
        transition: background 0.2s ease, transform 0.2s ease;
    }
    .hs-btn:active { transform: scale(0.97); background: rgba(234, 88, 12, 0.18); }
    @media (hover: hover) { .hs-btn:hover { background: rgba(234, 88, 12, 0.16); color: var(--hs-primary-dark); } }

    .hs-empty { text-align: center; padding: 42px 18px; color: var(--hs-muted); font-size: 0.92rem; line-height: 1.55; }
    .hs-empty strong { display: block; color: var(--hs-heading); font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.05rem; margin-bottom: 4px; }
    .hs-no-match { display: none; text-align: center; padding: 30px 16px; color: var(--hs-muted); font-size: 0.9rem; }

    /* ============================================================
       Responsive
       ============================================================ */
    @media (max-width: 900px) {
        .hs-hero { padding: 24px 24px; }
        .hs-card { padding: 22px 20px; }
        .hs-fb { max-width: 220px; }
    }

    @media (max-width: 720px) {
        .hs-hero, .hs-card { backdrop-filter: none; -webkit-backdrop-filter: none; background: rgba(255, 255, 255, 0.95); }
        .hs-hero { padding: 22px 16px; border-radius: 22px; margin-bottom: 14px; }
        .hs-stats { gap: 10px; margin-top: 16px; }
        .hs-stat { padding: 12px 10px; border-radius: 16px; }
        .hs-stat-label { font-size: 0.62rem; letter-spacing: 0.05em; }
        .hs-card { padding: 18px 14px; border-radius: 22px; }
        .hs-search { flex: 1 1 100%; }

        /* Table -> scorecard cards */
        .hs-table-wrap { border: none; background: transparent; overflow: visible; border-radius: 0; }
        .hs-table, .hs-table tbody, .hs-table tr, .hs-table td { display: block; width: 100%; }
        .hs-table thead { display: none; }
        .hs-table tbody { display: flex; flex-direction: column; gap: 14px; }

        .hs-table tr.hs-row {
            display: grid; grid-template-columns: 1fr auto; column-gap: 12px; align-items: start;
            background: #fff; border: 1px solid var(--hs-line); border-left: 5px solid var(--hs-emerald);
            border-radius: 18px; padding: 16px 16px 14px; box-shadow: var(--hs-shadow-sm);
        }
        .hs-table tr.hs-row.tier-mid { border-left-color: var(--hs-amber); }
        .hs-table tr.hs-row.tier-low { border-left-color: var(--hs-rose); }
        .hs-table td { padding: 0; border-bottom: none; }

        .hs-table td.c-round { grid-column: 1; grid-row: 1; min-width: 0; padding-bottom: 6px; }
        .hs-table td.c-project { grid-column: 1; grid-row: 2; min-width: 0; padding-bottom: 12px; }
        .hs-project { font-size: 1rem; }
        .hs-table td.c-score { grid-column: 2; grid-row: 1 / span 2; width: auto; min-width: 0; text-align: right; }
        .hs-score { min-width: 0; }
        .hs-score-num { font-size: 1.6rem; }
        .hs-score-pct { display: block; margin: 6px 0 0 auto; width: max-content; }
        .hs-table td.c-score .hs-bar { display: none; }

        .hs-table td.c-detail {
            grid-column: 1 / -1; display: flex; justify-content: space-between; align-items: flex-start; gap: 16px;
            padding: 10px 0; border-top: 1px dashed var(--hs-line); text-align: right;
        }
        .hs-table td.c-detail::before {
            content: attr(data-label); flex: 0 0 auto; padding-top: 2px; text-align: left;
            font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.7rem; font-weight: 700;
            letter-spacing: 0.06em; text-transform: uppercase; color: var(--hs-muted);
        }
        .hs-when { white-space: normal; }
        .hs-table td.c-fb { grid-column: 1 / -1; padding: 10px 0; border-top: 1px dashed var(--hs-line); }
        .hs-table td.c-fb::before { content: 'Jury feedback'; display: block; margin-bottom: 8px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.7rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--hs-muted); }
        .hs-fb { max-width: none; }
        .hs-table td.c-action { grid-column: 1 / -1; padding-top: 12px; border-top: 1px dashed var(--hs-line); }
        .hs-table td.c-action .hs-btn { width: 100%; min-height: 50px; font-size: 0.92rem; }
        .hs-table tr.hs-empty-row, .hs-table tr.hs-empty-row td { display: block; }
    }

    @media (max-width: 380px) {
        .hs-card { padding: 16px 12px; }
        .hs-score-num { font-size: 1.4rem; }
        .hs-stat-value { font-size: 1.25rem; }
    }

    @media (prefers-reduced-motion: reduce) {
        .hs-bar-fill, .hs-btn, .hs-fb summary svg { transition: none; }
    }
</style>

<div class="hs-page">

    <?php if ($error): ?>
        <div class="hs-alert" role="alert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
    <?php endif; ?>

    <!-- Hero -->
    <div class="hs-hero">
        <h1 class="hs-title">Evaluation Scorecard History</h1>
        <p class="hs-desc">Review all past project scorecards and jury remarks submitted under your evaluator profile.</p>

        <div class="hs-stats">
            <div class="hs-stat">
                <span class="hs-stat-label">Submitted</span>
                <span class="hs-stat-value"><?= $count ?></span>
            </div>
            <div class="hs-stat avg">
                <span class="hs-stat-label">Avg Score</span>
                <span class="hs-stat-value"><?= $count > 0 ? $avgPct . '%' : '&mdash;' ?></span>
            </div>
            <div class="hs-stat top">
                <span class="hs-stat-label">Highest</span>
                <span class="hs-stat-value"><?= $count > 0 ? $topPct . '%' : '&mdash;' ?></span>
            </div>
        </div>
    </div>

    <!-- History -->
    <div class="hs-card">
        <div class="hs-card-head">
            <h3 class="hs-card-title">Submitted Scorecards (<?= $count ?>)</h3>
            <?php if ($count > 0): ?>
                <div class="hs-search">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>
                    <input type="search" id="hsSearch" placeholder="Search project, team or round" aria-label="Search evaluations" autocomplete="off" enterkeyhint="search">
                </div>
            <?php endif; ?>
        </div>

        <div class="hs-table-wrap">
            <table class="hs-table">
                <thead>
                    <tr>
                        <th>Review Round</th>
                        <th>Project &amp; Team</th>
                        <th>Awarded Score</th>
                        <th>Submitted On</th>
                        <th>Jury Feedback</th>
                        <th style="text-align:right;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($history)): ?>
                        <tr class="hs-empty-row"><td colspan="6" class="hs-empty"><strong>No Evaluations Submitted Yet</strong>Completed scorecards will appear here after you submit a rubric evaluation.</td></tr>
                    <?php else: ?>
                        <?php foreach ($history as $i => $h): ?>
                            <?php
                                $pct = (int)round($pcts[$i]);
                                $tierClass = 'tier-' . $tier($pct);
                                $strengths = trim((string)($h['strengths'] ?? ''));
                                $weaknesses = trim((string)($h['weaknesses'] ?? ''));
                                $hasFb = $strengths !== '' || $weaknesses !== '';
                                $preview = $strengths !== '' ? $strengths : $weaknesses;
                                $searchBlob = strtolower($h['round_name'] . ' ' . $h['project_title'] . ' ' . $h['team_name'] . ' ' . $h['project_code']);
                            ?>
                            <tr class="hs-row <?= $tierClass ?>" data-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES) ?>">
                                <td class="c-round"><div class="hs-round"><?= htmlspecialchars($h['round_name']) ?></div></td>
                                <td class="c-project">
                                    <div class="hs-project"><?= htmlspecialchars($h['project_title']) ?></div>
                                    <div class="hs-team"><?= htmlspecialchars($h['team_name']) ?> (<?= htmlspecialchars($h['project_code']) ?>)</div>
                                </td>
                                <td class="c-score">
                                    <div class="hs-score">
                                        <span class="hs-score-num"><?= htmlspecialchars((string)$h['total_score']) ?></span>
                                        <span class="hs-score-max">/ <?= htmlspecialchars((string)$h['max_total_marks']) ?></span>
                                        <span class="hs-score-pct"><?= $pct ?>%</span>
                                        <div class="hs-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $pct ?>"><div class="hs-bar-fill" style="width:<?= $pct ?>%;"></div></div>
                                    </div>
                                </td>
                                <td class="c-detail" data-label="Submitted">
                                    <span class="hs-when"><?= !empty($h['submitted_at']) ? date('M d, Y h:i A', strtotime($h['submitted_at'])) : '&mdash;' ?></span>
                                </td>
                                <td class="c-fb">
                                    <?php if ($hasFb): ?>
                                        <div class="hs-fb">
                                            <details>
                                                <summary>
                                                    <span class="hs-fb-preview"><?= htmlspecialchars($preview) ?></span>
                                                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7"/></svg>
                                                </summary>
                                                <div class="hs-fb-body">
                                                    <?php if ($strengths !== ''): ?>
                                                        <div class="hs-fb-block"><span class="hs-fb-label s">Strengths</span><br><?= nl2br(htmlspecialchars($strengths)) ?></div>
                                                    <?php endif; ?>
                                                    <?php if ($weaknesses !== ''): ?>
                                                        <div class="hs-fb-block"><span class="hs-fb-label w">Areas to improve</span><br><?= nl2br(htmlspecialchars($weaknesses)) ?></div>
                                                    <?php endif; ?>
                                                </div>
                                            </details>
                                        </div>
                                    <?php else: ?>
                                        <span class="hs-dash">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <td class="c-action" style="text-align:right;">
                                    <a href="evaluation.php?assignment_id=<?= (int)$h['assignment_id'] ?>" class="hs-btn">
                                        View Scorecard
                                        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="hs-no-match" id="hsNoMatch">No scorecards match your search.</div>
    </div>
</div>

<script>
(function () {
    var input = document.getElementById('hsSearch');
    if (!input) return;
    var rows = document.querySelectorAll('.hs-row');
    var none = document.getElementById('hsNoMatch');

    input.addEventListener('input', function () {
        var q = input.value.trim().toLowerCase();
        var shown = 0;
        rows.forEach(function (row) {
            var match = q === '' || (row.getAttribute('data-search') || '').indexOf(q) !== -1;
            row.style.display = match ? '' : 'none';
            if (match) shown++;
        });
        if (none) none.style.display = shown === 0 ? 'block' : 'none';
    });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>