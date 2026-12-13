<?php
/**
 * Capstone Nexus - Evaluator Schedule (evaluator/schedule.php)
 * Module 9: Review session schedule, venues, assigned project submissions.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Timeline grouped by day (Today / Tomorrow / date / TBD)
 * - Filter chips (All / Pending / Completed)
 * - Review cards with time + venue chips, collapsible abstract, full-width action button
 * - Light-theme colours, 46-52px touch targets, safe-area aware
 */

declare(strict_types=1);

$pageTitle = 'Assigned Review Schedule';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;

Auth::requireRole('evaluator');

$evaluatorId = Auth::id();
$assignments = [];
$error = null;

try {
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare("
        SELECT ra.*, rr.round_name, rr.max_total_marks,
               p.project_code, p.title as project_title, p.abstract,
               t.team_name,
               (SELECT total_score FROM evaluations WHERE review_assignment_id = ra.id) as score
        FROM review_assignments ra
        JOIN review_rounds rr ON ra.review_round_id = rr.id
        JOIN projects p ON ra.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        WHERE ra.evaluator_user_id = :eid
        ORDER BY ra.scheduled_datetime ASC NULLS LAST
    ");
    $stmt->execute([':eid' => $evaluatorId]);
    $assignments = $stmt->fetchAll();

} catch (\Throwable $e) {
    error_log("Evaluator schedule error: " . $e->getMessage());
    $error = 'Service unavailable: Unable to load your review schedule right now. Please try again.';
}

// Group by day
$todayKey = date('Y-m-d');
$tomorrowKey = date('Y-m-d', strtotime('+1 day'));
$groups = [];
$pendingCount = 0;
$doneCount = 0;
foreach ($assignments as $a) {
    $key = !empty($a['scheduled_datetime']) ? date('Y-m-d', strtotime($a['scheduled_datetime'])) : 'tbd';
    $groups[$key][] = $a;
    if ($a['status'] === 'completed') { $doneCount++; } else { $pendingCount++; }
}
$total = count($assignments);

$groupLabel = static function (string $key) use ($todayKey, $tomorrowKey): array {
    if ($key === 'tbd') {
        return ['Time To Be Decided', 'Awaiting schedule'];
    }
    $ts = strtotime($key);
    $full = date('D, M d, Y', $ts);
    if ($key === $todayKey) return ['Today', $full];
    if ($key === $tomorrowKey) return ['Tomorrow', $full];
    return [date('l', $ts), date('M d, Y', $ts)];
};
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f0f9ff">

<style>
    /* Evaluator Schedule: Light Glass, Mobile-first (scoped under .sc-page) */
    .sc-page {
        --sc-glass: rgba(255, 255, 255, 0.86);
        --sc-border: rgba(255, 255, 255, 0.95);
        --sc-line: rgba(186, 230, 253, 0.7);
        --sc-heading: #0f172a;
        --sc-body: #475569;
        --sc-muted: #64748b;
        --sc-primary: #EA580C;
        --sc-primary-dark: #C2410C;
        --sc-sky: #38bdf8;
        --sc-indigo: #6366f1;
        --sc-emerald: #059669;
        --sc-amber: #d97706;
        --sc-rose: #e11d48;
        --sc-shadow: 0 20px 45px -12px rgba(14, 165, 233, 0.14), 0 0 0 1px rgba(255, 255, 255, 0.95);
        --sc-shadow-sm: 0 4px 16px -2px rgba(14, 165, 233, 0.1);

        max-width: 1000px;
        width: 100%;
        margin: 0 auto;
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Roboto', sans-serif;
        color: var(--sc-body);
        padding-bottom: calc(2.5rem + env(safe-area-inset-bottom, 0px));
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }
    .sc-page, .sc-page *, .sc-page *::before, .sc-page *::after { box-sizing: border-box; }
    .sc-page button, .sc-page a, .sc-page summary { touch-action: manipulation; }

    .sc-alert {
        display: flex; align-items: flex-start; gap: 12px; margin-bottom: 18px; padding: 14px 16px;
        border-radius: 16px; background: var(--sc-glass); border: 1px solid var(--sc-border);
        border-left: 5px solid var(--sc-rose); color: var(--sc-rose);
        box-shadow: var(--sc-shadow-sm); font-size: 0.92rem; font-weight: 600; line-height: 1.45;
    }
    .sc-alert svg { flex-shrink: 0; margin-top: 1px; }

    /* Hero */
    .sc-hero {
        position: relative; overflow: hidden;
        background: var(--sc-glass); backdrop-filter: blur(26px); -webkit-backdrop-filter: blur(26px);
        border: 1px solid var(--sc-border); border-radius: 24px;
        padding: 28px 32px; box-shadow: var(--sc-shadow); margin-bottom: 20px;
    }
    .sc-hero::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px;
        background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1);
    }
    .sc-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.35rem, 5.6vw, 1.9rem); font-weight: 800; letter-spacing: -0.03em;
        line-height: 1.2; color: var(--sc-heading); margin: 0 0 6px;
    }
    .sc-desc { margin: 0; font-size: clamp(0.88rem, 3.5vw, 0.95rem); line-height: 1.55; color: var(--sc-muted); }
    .sc-stats { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 16px; }
    .sc-stat {
        display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px; border-radius: 100px;
        font-size: 0.8rem; font-weight: 700; background: #fff; border: 1px solid var(--sc-line); color: var(--sc-muted);
    }
    .sc-stat b { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1rem; color: var(--sc-heading); }
    .sc-stat.warn b { color: var(--sc-amber); }
    .sc-stat.ok b { color: var(--sc-emerald); }

    /* Filters */
    .sc-filters { display: flex; gap: 8px; margin-bottom: 18px; overflow-x: auto; -webkit-overflow-scrolling: touch; scrollbar-width: none; padding-bottom: 2px; }
    .sc-filters::-webkit-scrollbar { display: none; }
    .sc-filter {
        flex: 0 0 auto; display: inline-flex; align-items: center; gap: 8px; min-height: 44px; padding: 0 16px;
        border-radius: 100px; cursor: pointer; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.84rem; font-weight: 700; color: var(--sc-muted); background: #fff; border: 1px solid var(--sc-line);
        transition: all 0.2s ease; user-select: none; -webkit-user-select: none;
    }
    .sc-filter .n { font-size: 0.72rem; padding: 3px 8px; border-radius: 100px; background: rgba(100, 116, 139, 0.12); color: var(--sc-muted); line-height: 1; }
    .sc-filter.active { color: #fff; border-color: transparent; background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 4px 12px rgba(234, 88, 12, 0.3); }
    .sc-filter.active .n { background: rgba(255, 255, 255, 0.25); color: #fff; }
    .sc-filter:focus-visible, .sc-btn:focus-visible, .sc-abs summary:focus-visible { outline: 3px solid rgba(56, 189, 248, 0.65); outline-offset: 2px; }

    /* Day groups */
    .sc-group { margin-bottom: 26px; }
    .sc-group-head { display: flex; align-items: baseline; flex-wrap: wrap; gap: 4px 12px; margin: 0 4px 12px; }
    .sc-group-title { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.15rem; font-weight: 800; color: var(--sc-heading); margin: 0; letter-spacing: -0.01em; }
    .sc-group-sub { font-size: 0.82rem; font-weight: 600; color: var(--sc-muted); }
    .sc-group.is-today .sc-group-title { color: var(--sc-primary); }
    .sc-group-list { display: flex; flex-direction: column; gap: 16px; }

    /* Review card */
    .sc-card {
        position: relative; overflow: hidden;
        background: var(--sc-glass); backdrop-filter: blur(20px); -webkit-backdrop-filter: blur(20px);
        border: 1px solid var(--sc-border); border-left: 5px solid var(--sc-amber);
        border-radius: 22px; padding: 22px 24px; box-shadow: var(--sc-shadow);
        transition: transform 0.25s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.25s ease;
    }
    .sc-card.is-done { border-left-color: var(--sc-emerald); }
    @media (hover: hover) { .sc-card:hover { transform: translateY(-2px); box-shadow: 0 24px 50px -10px rgba(234, 88, 12, 0.16), 0 6px 14px -3px rgba(0, 0, 0, 0.04); } }

    .sc-badges { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 12px; }
    .sc-badge {
        display: inline-flex; align-items: center; white-space: nowrap; line-height: 1; border-radius: 100px;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.72rem; font-weight: 700;
        letter-spacing: 0.05em; text-transform: uppercase; padding: 6px 11px;
    }
    .sc-badge.round { background: rgba(234, 88, 12, 0.1); color: var(--sc-primary); border: 1px solid rgba(234, 88, 12, 0.28); }
    .sc-badge.todo { background: rgba(217, 119, 6, 0.1); color: var(--sc-amber); border: 1px solid rgba(217, 119, 6, 0.28); }
    .sc-badge.done { background: rgba(5, 150, 105, 0.1); color: var(--sc-emerald); border: 1px solid rgba(5, 150, 105, 0.28); }
    .sc-badge.marks { background: rgba(99, 102, 241, 0.1); color: #4f46e5; border: 1px solid rgba(99, 102, 241, 0.28); }

    .sc-project { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: clamp(1.05rem, 4.6vw, 1.2rem); font-weight: 800; line-height: 1.3; color: var(--sc-heading); margin: 0 0 6px; }
    .sc-meta { font-size: 0.84rem; color: var(--sc-muted); line-height: 1.5; }
    .sc-meta strong { color: var(--sc-primary); font-weight: 700; }

    .sc-info { display: flex; flex-wrap: wrap; gap: 10px; margin: 16px 0; }
    .sc-chip {
        display: inline-flex; align-items: center; gap: 8px; min-width: 0; max-width: 100%;
        padding: 9px 14px; border-radius: 14px; background: rgba(240, 249, 255, 0.85); border: 1px solid var(--sc-line);
        font-size: 0.86rem; font-weight: 600; color: var(--sc-heading); line-height: 1.35;
    }
    .sc-chip svg { flex-shrink: 0; color: var(--sc-primary); }
    .sc-chip.tbd { color: var(--sc-muted); font-style: italic; font-weight: 600; }
    .sc-today-tag {
        padding: 3px 8px; border-radius: 100px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.62rem; font-weight: 800; letter-spacing: 0.06em; text-transform: uppercase;
        background: rgba(234, 88, 12, 0.12); color: var(--sc-primary); border: 1px solid rgba(234, 88, 12, 0.3);
    }
    .sc-score { background: rgba(236, 253, 245, 0.9); border-color: rgba(5, 150, 105, 0.3); }
    .sc-score b { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); color: var(--sc-emerald); }

    /* Abstract */
    .sc-abs { border: 1px solid var(--sc-line); border-radius: 16px; background: rgba(248, 250, 252, 0.85); overflow: hidden; }
    .sc-abs summary {
        list-style: none; cursor: pointer; display: flex; align-items: center; justify-content: space-between; gap: 12px;
        min-height: 48px; padding: 0 16px; user-select: none; -webkit-user-select: none;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.86rem; font-weight: 700; color: var(--sc-heading);
    }
    .sc-abs summary::-webkit-details-marker { display: none; }
    .sc-abs summary svg { flex-shrink: 0; color: var(--sc-muted); transition: transform 0.25s ease; }
    .sc-abs[open] summary svg { transform: rotate(180deg); }
    .sc-abs-body { padding: 0 16px 16px; font-size: 0.9rem; line-height: 1.65; color: var(--sc-body); border-top: 1px dashed var(--sc-line); padding-top: 14px; }
    .sc-abs-empty { color: var(--sc-muted); font-style: italic; }

    .sc-actions { margin-top: 16px; display: flex; justify-content: flex-end; }
    .sc-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px; white-space: nowrap;
        min-height: 46px; padding: 0 22px; border-radius: 14px; text-decoration: none; border: 1px solid transparent;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.9rem; font-weight: 700; color: #fff;
        background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 6px 16px rgba(234, 88, 12, 0.32);
        transition: transform 0.2s ease, box-shadow 0.2s ease;
    }
    .sc-btn.alt { color: var(--sc-primary); background: rgba(234, 88, 12, 0.08); border-color: rgba(234, 88, 12, 0.28); box-shadow: none; }
    .sc-btn:active { transform: scale(0.97); }
    @media (hover: hover) { .sc-btn:hover { transform: translateY(-1px); box-shadow: 0 10px 22px rgba(234, 88, 12, 0.42); color: #fff; } .sc-btn.alt:hover { color: var(--sc-primary-dark); box-shadow: none; background: rgba(234, 88, 12, 0.16); } }

    .sc-empty {
        text-align: center; padding: 48px 20px; border-radius: 24px; background: var(--sc-glass);
        border: 1px solid var(--sc-border); box-shadow: var(--sc-shadow); color: var(--sc-muted); font-size: 0.92rem; line-height: 1.55;
    }
    .sc-empty-icon {
        width: 64px; height: 64px; border-radius: 50%; margin: 0 auto 14px; color: var(--sc-primary);
        display: flex; align-items: center; justify-content: center; background: rgba(234, 88, 12, 0.08); border: 1px solid rgba(234, 88, 12, 0.2);
    }
    .sc-empty strong { display: block; color: var(--sc-heading); font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.1rem; margin-bottom: 4px; }
    .sc-no-match { display: none; }

    /* ============================================================
       Responsive
       ============================================================ */
    @media (max-width: 900px) {
        .sc-hero { padding: 24px 24px; }
    }

    @media (max-width: 720px) {
        .sc-hero, .sc-card, .sc-empty { backdrop-filter: none; -webkit-backdrop-filter: none; background: rgba(255, 255, 255, 0.95); }
        .sc-hero { padding: 22px 16px; border-radius: 22px; margin-bottom: 14px; }
        .sc-stats { gap: 8px; }
        .sc-stat { padding: 7px 12px; }

        .sc-filters { margin: 0 -14px 16px; padding: 0 14px 2px; }
        .sc-group { margin-bottom: 20px; }
        .sc-group-list { gap: 14px; }

        .sc-card { padding: 18px 14px; border-radius: 20px; }
        .sc-info { flex-direction: column; gap: 8px; margin: 14px 0; }
        .sc-chip { width: 100%; }

        .sc-actions { justify-content: stretch; }
        .sc-btn { width: 100%; min-height: 52px; font-size: 0.95rem; }
    }

    @media (max-width: 380px) {
        .sc-card { padding: 16px 12px; }
        .sc-badge { font-size: 0.68rem; padding: 5px 9px; }
    }

    @media (prefers-reduced-motion: reduce) {
        .sc-card, .sc-btn, .sc-filter, .sc-abs summary svg { transition: none; }
    }
</style>

<div class="sc-page">

    <?php if ($error): ?>
        <div class="sc-alert" role="alert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
    <?php endif; ?>

    <!-- Hero -->
    <div class="sc-hero">
        <h1 class="sc-title">Capstone Reviews &amp; Oral Defenses</h1>
        <p class="sc-desc">Review presentation schedules, project abstracts, and submit rubric-based evaluations.</p>
        <div class="sc-stats">
            <span class="sc-stat"><b><?= $total ?></b> Total</span>
            <span class="sc-stat warn"><b><?= $pendingCount ?></b> Pending</span>
            <span class="sc-stat ok"><b><?= $doneCount ?></b> Completed</span>
        </div>
    </div>

    <?php if (empty($assignments)): ?>
        <div class="sc-empty">
            <div class="sc-empty-icon">
                <svg width="30" height="30" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
            </div>
            <strong>No Review Assignments Yet</strong>
            No review assignments are currently allocated to your profile. They will appear here once the coordinator schedules them.
        </div>
    <?php else: ?>

        <div class="sc-filters" role="tablist" aria-label="Filter reviews">
            <button type="button" class="sc-filter active" data-filter="all" role="tab" aria-selected="true">All <span class="n"><?= $total ?></span></button>
            <button type="button" class="sc-filter" data-filter="todo" role="tab" aria-selected="false">Pending <span class="n"><?= $pendingCount ?></span></button>
            <button type="button" class="sc-filter" data-filter="done" role="tab" aria-selected="false">Completed <span class="n"><?= $doneCount ?></span></button>
        </div>

        <?php foreach ($groups as $key => $items): ?>
            <?php [$gTitle, $gSub] = $groupLabel((string)$key); ?>
            <section class="sc-group <?= $key === $todayKey ? 'is-today' : '' ?>">
                <div class="sc-group-head">
                    <h2 class="sc-group-title"><?= htmlspecialchars($gTitle) ?></h2>
                    <span class="sc-group-sub"><?= htmlspecialchars($gSub) ?></span>
                </div>

                <div class="sc-group-list">
                    <?php foreach ($items as $a): ?>
                        <?php
                            $isDone = $a['status'] === 'completed';
                            $hasWhen = !empty($a['scheduled_datetime']);
                            $isToday = $key === $todayKey;
                            $abstract = trim((string)($a['abstract'] ?? ''));
                        ?>
                        <article class="sc-card <?= $isDone ? 'is-done' : '' ?>" data-status="<?= $isDone ? 'done' : 'todo' ?>">
                            <div class="sc-badges">
                                <span class="sc-badge round"><?= htmlspecialchars($a['round_name']) ?></span>
                                <span class="sc-badge <?= $isDone ? 'done' : 'todo' ?>"><?= htmlspecialchars(ucfirst((string)$a['status'])) ?></span>
                                <span class="sc-badge marks">Max <?= htmlspecialchars((string)$a['max_total_marks']) ?> marks</span>
                            </div>

                            <h3 class="sc-project"><?= htmlspecialchars($a['project_title']) ?></h3>
                            <div class="sc-meta">
                                Code: <strong><?= htmlspecialchars($a['project_code']) ?></strong> &bull; Team: <?= htmlspecialchars($a['team_name']) ?>
                            </div>

                            <div class="sc-info">
                                <?php if ($hasWhen): ?>
                                    <span class="sc-chip">
                                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                        <span><?= date('M d, Y h:i A', strtotime($a['scheduled_datetime'])) ?></span>
                                        <?php if ($isToday && !$isDone): ?><span class="sc-today-tag">Today</span><?php endif; ?>
                                    </span>
                                <?php else: ?>
                                    <span class="sc-chip tbd">
                                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                        <span>Time TBD</span>
                                    </span>
                                <?php endif; ?>

                                <span class="sc-chip <?= empty($a['venue']) ? 'tbd' : '' ?>">
                                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                                    <?php if (!empty($a['venue'])): ?>
                                        <?php $venue = trim($a['venue']); ?>
                                        <?php if (preg_match('/^https?:\/\//i', $venue)): ?>
                                            <span>Venue: <a href="<?= htmlspecialchars($venue) ?>" target="_blank" rel="noopener noreferrer" style="color:inherit;text-decoration:underline;"><?= htmlspecialchars($venue) ?></a></span>
                                        <?php else: ?>
                                            <span>Venue: <?= htmlspecialchars($a['venue']) ?></span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span>Venue: TBD</span>
                                    <?php endif; ?>
                                </span>

                                <?php if ($isDone && $a['score'] !== null): ?>
                                    <span class="sc-chip sc-score">
                                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color:var(--sc-emerald);"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                        <span>Score: <b><?= htmlspecialchars((string)$a['score']) ?></b> / <?= htmlspecialchars((string)$a['max_total_marks']) ?></span>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <details class="sc-abs">
                                <summary>
                                    <span>Project abstract</span>
                                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7"/></svg>
                                </summary>
                                <div class="sc-abs-body">
                                    <?php if ($abstract !== ''): ?>
                                        <?= nl2br(htmlspecialchars($abstract)) ?>
                                    <?php else: ?>
                                        <span class="sc-abs-empty">No abstract provided for this project.</span>
                                    <?php endif; ?>
                                </div>
                            </details>

                            <div class="sc-actions">
                                <a href="evaluation.php?assignment_id=<?= (int)$a['id'] ?>" class="sc-btn <?= $isDone ? 'alt' : '' ?>">
                                    <?= $isDone ? 'View / Modify Score' : 'Open Rubric Scoring' ?>
                                    <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                                </a>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>

        <div class="sc-empty sc-no-match" id="scNoMatch">No reviews in this filter.</div>
    <?php endif; ?>
</div>

<script>
(function () {
    var chips = document.querySelectorAll('.sc-filter');
    if (!chips.length) return;
    var groups = document.querySelectorAll('.sc-group');
    var none = document.getElementById('scNoMatch');

    chips.forEach(function (chip) {
        chip.addEventListener('click', function () {
            var f = chip.getAttribute('data-filter');
            chips.forEach(function (c) {
                var on = c === chip;
                c.classList.toggle('active', on);
                c.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            var totalShown = 0;
            groups.forEach(function (g) {
                var shown = 0;
                g.querySelectorAll('.sc-card').forEach(function (card) {
                    var show = f === 'all' || card.getAttribute('data-status') === f;
                    card.style.display = show ? '' : 'none';
                    if (show) shown++;
                });
                g.style.display = shown ? '' : 'none';
                totalShown += shown;
            });
            if (none) none.style.display = totalShown === 0 ? 'block' : 'none';
        });
    });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>