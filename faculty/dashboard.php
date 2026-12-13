<?php
/**
 * Capstone Nexus - Faculty Guide Dashboard (redesigned)
 * Modules 3, 6, 8: mentored teams, pending milestone submissions,
 * upcoming guide meetings, and project health indicators.
 */

declare(strict_types=1);

$pageTitle = 'Faculty Supervision Dashboard';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Utils\Functions;

Auth::requireRole('faculty');
require_once __DIR__ . '/../includes/header.php';

$guideId = Auth::id();
$stats = [
    'allocated_projects' => 0,
    'pending_milestones' => 0,
    'scheduled_meetings' => 0,
    'open_action_items'  => 0,
];

$myProjects         = [];
$upcomingMeetings   = [];
$pendingSubmissions = [];
$healthCounts       = ['good' => 0, 'watch' => 0, 'risk' => 0];

/** Map a health label to one of three tones (good / watch / risk). */
function nxHealthTone(string $label): string
{
    $l = strtolower($label);
    foreach (['risk', 'delay', 'critical', 'behind', 'overdue', 'poor'] as $k) {
        if (str_contains($l, $k)) return 'risk';
    }
    foreach (['track', 'good', 'healthy', 'excellent', 'on time', 'complete'] as $k) {
        if (str_contains($l, $k)) return 'good';
    }
    return 'watch';
}

/** Escape helper. */
function e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

try {
    $pdo = Database::getConnection();

    $stmtAlloc = $pdo->prepare("SELECT COUNT(*) FROM guide_allocations WHERE faculty_id = :fid AND status = 'active'");
    $stmtAlloc->execute([':fid' => $guideId]);
    $stats['allocated_projects'] = (int)$stmtAlloc->fetchColumn();

    $stmtM = $pdo->prepare("
        SELECT COUNT(*)
        FROM milestones m
        JOIN guide_allocations ga ON m.project_id = ga.project_id
        WHERE ga.faculty_id = :fid AND ga.status = 'active' AND m.status = 'submitted'
    ");
    $stmtM->execute([':fid' => $guideId]);
    $stats['pending_milestones'] = (int)$stmtM->fetchColumn();

    $stmtMt = $pdo->prepare("SELECT COUNT(*) FROM meetings WHERE guide_user_id = :fid AND status = 'scheduled'");
    $stmtMt->execute([':fid' => $guideId]);
    $stats['scheduled_meetings'] = (int)$stmtMt->fetchColumn();

    $stmtAct = $pdo->prepare("
        SELECT COUNT(*)
        FROM meeting_actions ma
        JOIN meetings mt ON ma.meeting_id = mt.id
        WHERE mt.guide_user_id = :fid AND ma.status = 'open'
    ");
    $stmtAct->execute([':fid' => $guideId]);
    $stats['open_action_items'] = (int)$stmtAct->fetchColumn();

    $stmtP = $pdo->prepare("
        SELECT p.id, p.project_code, p.title, p.status, t.team_name, ga.allocation_type
        FROM projects p
        JOIN teams t ON p.team_id = t.id
        JOIN guide_allocations ga ON p.id = ga.project_id
        WHERE ga.faculty_id = :fid AND ga.status = 'active'
        ORDER BY p.created_at DESC
    ");
    $stmtP->execute([':fid' => $guideId]);
    $myProjects = $stmtP->fetchAll();

    // Compute health once per project and tally it
    foreach ($myProjects as &$pr) {
        $pr['health'] = Functions::calculateProjectHealth((int)$pr['id']);
        $pr['tone']   = nxHealthTone((string)($pr['health']['status'] ?? ''));
        $healthCounts[$pr['tone']]++;
    }
    unset($pr);

    $stmtNextMt = $pdo->prepare("
        SELECT mt.id, mt.meeting_date, mt.agenda, mt.location_or_link, p.title AS project_title, t.team_name
        FROM meetings mt
        JOIN projects p ON mt.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        WHERE mt.guide_user_id = :fid AND mt.status = 'scheduled'
        ORDER BY mt.meeting_date ASC
        LIMIT 5
    ");
    $stmtNextMt->execute([':fid' => $guideId]);
    $upcomingMeetings = $stmtNextMt->fetchAll();

} catch (\Throwable $e) {
    error_log("Faculty dashboard error: " . $e->getMessage());
}

// Review queue: kept in its own block so a column mismatch never breaks the page.
// Adjust m.title / m.due_date to match your milestones table if they differ.
try {
    if (isset($pdo)) {
        $stmtQ = $pdo->prepare("
            SELECT m.id, m.title, m.due_date, p.id AS project_id, p.title AS project_title, t.team_name
            FROM milestones m
            JOIN guide_allocations ga ON m.project_id = ga.project_id
            JOIN projects p ON p.id = m.project_id
            JOIN teams t ON p.team_id = t.id
            WHERE ga.faculty_id = :fid AND ga.status = 'active' AND m.status = 'submitted'
            ORDER BY m.due_date ASC
            LIMIT 5
        ");
        $stmtQ->execute([':fid' => $guideId]);
        $pendingSubmissions = $stmtQ->fetchAll();
    }
} catch (\Throwable $e) {
    error_log("Faculty review queue error: " . $e->getMessage());
}

// Greeting
$hour     = (int)date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$fullName = trim((string)($user['full_name'] ?? ''));
if ($fullName === '' && $guideId > 0) {
    try {
        $stmtUser = Database::getConnection()->prepare("SELECT full_name FROM users WHERE id = :id LIMIT 1");
        $stmtUser->execute([':id' => $guideId]);
        $fullName = trim((string)($stmtUser->fetchColumn() ?: ''));
    } catch (\Throwable $e) {
        error_log("Faculty name lookup error: " . $e->getMessage());
    }
}
if ($fullName === '') {
    $fullName = 'Faculty Guide';
}
$firstName = trim(explode(' ', $fullName)[0]) ?: 'Guide';
$totalProj = max(1, count($myProjects));
$pct = static fn(int $n): float => round($n / $totalProj * 100, 1);
?>

<style>
    .fx {
        --fx-ink: #10233f;
        --fx-ink-2: #1c3a63;
        --fx-teal: #0e7c86;
        --fx-teal-soft: #e0f2f3;
        --fx-amber: #b45309;
        --fx-amber-soft: #fdf1dc;
        --fx-rose: #be123c;
        --fx-rose-soft: #fde8ed;
        --fx-green: #15803d;
        --fx-green-soft: #e3f5e9;
        --fx-paper: #ffffff;
        --fx-bg: #f2f5f9;
        --fx-line: #dde4ee;
        --fx-text: #26354d;
        --fx-muted: #6b7a92;
        font-family: 'Outfit', 'Segoe UI', system-ui, -apple-system, sans-serif;
        color: var(--fx-text);
        display: grid;
        gap: 22px;
    }
    .fx *, .fx *::before, .fx *::after { box-sizing: border-box; }
    .fx a { text-decoration: none; }
    .fx a:focus-visible, .fx button:focus-visible { outline: 3px solid var(--fx-teal); outline-offset: 2px; border-radius: 8px; }

    /* ---------- Hero ---------- */
    .fx-hero {
        position: relative;
        overflow: hidden;
        background: var(--fx-ink);
        color: #fff;
        border-radius: 20px;
        padding: 30px 34px;
        display: grid;
        grid-template-columns: 1.4fr 1fr;
        gap: 28px;
        align-items: center;
    }
    .fx-hero::after {
        content: '';
        position: absolute; right: -70px; top: -90px;
        width: 320px; height: 320px; border-radius: 50%;
        border: 46px solid rgba(255,255,255,0.05);
        pointer-events: none;
    }
    .fx-hero-date { font-size: .85rem; color: #9fb3d1; margin: 0 0 8px; }
    .fx-hero h2 { font-size: clamp(1.5rem, 2.6vw, 2.1rem); font-weight: 700; margin: 0 0 10px; letter-spacing: -.01em; line-height: 1.2; color: #fff; }
    .fx-hero p { margin: 0 0 20px; color: #c6d3e8; font-size: .98rem; line-height: 1.55; max-width: 52ch; }
    .fx-hero p b { color: #fff; }
    .fx-actions { display: flex; flex-wrap: wrap; gap: 10px; }
    .fx-btn {
        display: inline-flex; align-items: center; gap: 8px;
        padding: 10px 18px; border-radius: 10px;
        font-weight: 600; font-size: .88rem; cursor: pointer;
        border: 1px solid transparent; transition: background .15s, border-color .15s;
    }
    .fx-btn-light { background: #fff; color: var(--fx-ink); }
    .fx-btn-light:hover { background: #e7eef9; }
    .fx-btn-ghost { background: transparent; color: #fff; border-color: rgba(255,255,255,.35); }
    .fx-btn-ghost:hover { background: rgba(255,255,255,.1); }
    .fx-btn-solid { background: var(--fx-teal); color: #fff; padding: 8px 14px; font-size: .8rem; }
    .fx-btn-solid:hover { background: #0b6970; }
    .fx-btn-line { background: #fff; color: var(--fx-ink-2); border-color: var(--fx-line); padding: 8px 14px; font-size: .8rem; }
    .fx-btn-line:hover { border-color: var(--fx-ink-2); }

    /* Hero focus panel: today's priority */
    .fx-focus {
        background: rgba(255,255,255,.07);
        border: 1px solid rgba(255,255,255,.14);
        border-radius: 16px;
        padding: 20px 22px;
        position: relative; z-index: 1;
    }
    .fx-focus-title { font-size: .85rem; color: #9fb3d1; margin: 0 0 12px; }
    .fx-focus-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 0; border-top: 1px solid rgba(255,255,255,.1); font-size: .93rem; }
    .fx-focus-row:first-of-type { border-top: 0; }
    .fx-focus-num { font-size: 1.5rem; font-weight: 700; line-height: 1; }
    .fx-focus-num.warn { color: #fbbf5a; }
    .fx-focus-num.alert { color: #ff8fa8; }

    /* ---------- Stat strip ---------- */
    .fx-stats {
        background: var(--fx-paper);
        border: 1px solid var(--fx-line);
        border-radius: 18px;
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        overflow: hidden;
    }
    .fx-stat { padding: 20px 24px; display: flex; gap: 14px; align-items: center; border-left: 1px solid var(--fx-line); }
    .fx-stat:first-child { border-left: 0; }
    .fx-stat-ico { width: 46px; height: 46px; border-radius: 13px; display: grid; place-items: center; flex: none; }
    .fx-stat-ico svg { width: 22px; height: 22px; }
    .fx-ico-teal { background: var(--fx-teal-soft); color: var(--fx-teal); }
    .fx-ico-amber { background: var(--fx-amber-soft); color: var(--fx-amber); }
    .fx-ico-green { background: var(--fx-green-soft); color: var(--fx-green); }
    .fx-ico-rose { background: var(--fx-rose-soft); color: var(--fx-rose); }
    .fx-stat-val { font-size: 1.9rem; font-weight: 700; color: var(--fx-ink); line-height: 1; }
    .fx-stat-lbl { font-size: .84rem; color: var(--fx-muted); margin-top: 4px; }

    /* ---------- Layout ---------- */
    .fx-main { display: grid; grid-template-columns: minmax(0, 1.65fr) minmax(0, 1fr); gap: 22px; align-items: start; }
    .fx-col { display: grid; gap: 22px; }
    .fx-card { background: var(--fx-paper); border: 1px solid var(--fx-line); border-radius: 18px; padding: 22px 24px; }
    .fx-card-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
    .fx-card-head h3 { margin: 0; font-size: 1.08rem; font-weight: 700; color: var(--fx-ink); }
    .fx-link { font-size: .84rem; font-weight: 600; color: var(--fx-teal); }
    .fx-link:hover { text-decoration: underline; }

    /* Health overview bar */
    .fx-health { margin-bottom: 18px; }
    .fx-health-bar { display: flex; height: 10px; border-radius: 99px; overflow: hidden; background: #eaeff6; }
    .fx-health-bar span { display: block; height: 100%; }
    .fx-seg-good { background: #22a05a; }
    .fx-seg-watch { background: #e69a1e; }
    .fx-seg-risk { background: #d6335a; }
    .fx-health-legend { display: flex; flex-wrap: wrap; gap: 6px 18px; margin-top: 10px; font-size: .82rem; color: var(--fx-muted); }
    .fx-dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 6px; }

    /* Project rows */
    .fx-proj { display: grid; grid-template-columns: 5px 1fr auto; gap: 16px; align-items: center; padding: 16px 0; border-top: 1px solid var(--fx-line); }
    .fx-proj:first-of-type { border-top: 0; }
    .fx-proj-edge { align-self: stretch; border-radius: 99px; }
    .fx-edge-good { background: #22a05a; }
    .fx-edge-watch { background: #e69a1e; }
    .fx-edge-risk { background: #d6335a; }
    .fx-proj-title { font-weight: 700; color: var(--fx-ink); font-size: 1rem; margin: 0 0 4px; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
    .fx-proj-meta { font-size: .82rem; color: var(--fx-muted); display: flex; flex-wrap: wrap; gap: 4px 12px; align-items: center; }
    .fx-code { font-weight: 600; color: var(--fx-ink-2); }
    .fx-pill { display: inline-block; padding: 3px 10px; border-radius: 99px; font-size: .75rem; font-weight: 600; }
    .fx-pill-good { background: var(--fx-green-soft); color: var(--fx-green); }
    .fx-pill-watch { background: var(--fx-amber-soft); color: var(--fx-amber); }
    .fx-pill-risk { background: var(--fx-rose-soft); color: var(--fx-rose); }
    .fx-pill-role { background: var(--fx-teal-soft); color: var(--fx-teal); }
    .fx-proj-actions { display: flex; gap: 8px; flex-wrap: wrap; justify-content: flex-end; }

    /* Review queue */
    .fx-queue-item { display: flex; justify-content: space-between; gap: 12px; align-items: center; padding: 13px 0; border-top: 1px solid var(--fx-line); }
    .fx-queue-item:first-of-type { border-top: 0; }
    .fx-queue-title { font-weight: 600; color: var(--fx-ink); font-size: .94rem; }
    .fx-queue-sub { font-size: .8rem; color: var(--fx-muted); margin-top: 2px; }

    /* Meetings timeline */
    .fx-meet { display: grid; grid-template-columns: 56px 1fr; gap: 14px; padding: 14px 0; border-top: 1px solid var(--fx-line); }
    .fx-meet:first-of-type { border-top: 0; }
    .fx-date { background: var(--fx-teal-soft); color: var(--fx-teal); border-radius: 12px; text-align: center; padding: 8px 0; height: 60px; }
    .fx-date b { display: block; font-size: 1.35rem; line-height: 1.1; }
    .fx-date span { font-size: .72rem; font-weight: 600; }
    .fx-meet-team { font-weight: 700; color: var(--fx-ink); font-size: .95rem; }
    .fx-meet-proj { font-size: .8rem; color: var(--fx-muted); margin: 2px 0 6px; }
    .fx-meet-agenda { font-size: .84rem; margin-bottom: 6px; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
    .fx-meet-when { font-size: .78rem; color: var(--fx-muted); }

    /* Empty states */
    .fx-empty { text-align: center; padding: 26px 12px; color: var(--fx-muted); font-size: .92rem; line-height: 1.5; }
    .fx-empty strong { display: block; color: var(--fx-ink); font-size: 1rem; margin-bottom: 4px; }

    /* ---------- Responsive ---------- */
    @media (max-width: 1100px) {
        .fx-hero { grid-template-columns: 1fr; }
        .fx-main { grid-template-columns: 1fr; }
        .fx-stats { grid-template-columns: repeat(2, 1fr); }
        .fx-stat:nth-child(3) { border-left: 0; }
        .fx-stat:nth-child(n+3) { border-top: 1px solid var(--fx-line); }
    }
    @media (max-width: 640px) {
        .fx-hero { padding: 24px 20px; }
        .fx-stats { grid-template-columns: 1fr; }
        .fx-stat { border-left: 0; border-top: 1px solid var(--fx-line); }
        .fx-stat:first-child { border-top: 0; }
        .fx-proj { grid-template-columns: 5px 1fr; }
        .fx-proj-actions { grid-column: 2; justify-content: flex-start; }
        .fx-card { padding: 18px 16px; }
    }
    @media (prefers-reduced-motion: reduce) { .fx * { transition: none !important; } }
</style>

<div class="fx">

    <!-- Hero -->
    <section class="fx-hero" aria-label="Welcome">
        <div>
            <p class="fx-hero-date"><?= date('l, d F Y') ?></p>
            <h2><?= e($greeting) ?>, <?= e($fullName) ?></h2>
            <p>
                You are guiding <b><?= $stats['allocated_projects'] ?></b> active capstone project<?= $stats['allocated_projects'] === 1 ? '' : 's' ?>.
                <?php if ($stats['pending_milestones'] > 0): ?>
                    <b><?= $stats['pending_milestones'] ?></b> milestone<?= $stats['pending_milestones'] === 1 ? ' is' : 's are' ?> waiting for your review.
                <?php else: ?>
                    All milestone submissions are reviewed.
                <?php endif; ?>
            </p>
            <div class="fx-actions">
                <a href="meetings.php" class="fx-btn fx-btn-light">Schedule meeting</a>
                <a href="projects.php" class="fx-btn fx-btn-ghost">View all projects</a>
            </div>
        </div>

        <div class="fx-focus" aria-label="Today's priorities">
            <p class="fx-focus-title">What needs you now</p>
            <div class="fx-focus-row">
                <span>Milestones to review</span>
                <span class="fx-focus-num <?= $stats['pending_milestones'] > 0 ? 'warn' : '' ?>"><?= $stats['pending_milestones'] ?></span>
            </div>
            <div class="fx-focus-row">
                <span>Open action items</span>
                <span class="fx-focus-num <?= $stats['open_action_items'] > 0 ? 'alert' : '' ?>"><?= $stats['open_action_items'] ?></span>
            </div>
            <div class="fx-focus-row">
                <span>Teams needing attention</span>
                <span class="fx-focus-num <?= $healthCounts['risk'] > 0 ? 'alert' : '' ?>"><?= $healthCounts['risk'] ?></span>
            </div>
        </div>
    </section>

    <!-- Stat strip -->
    <section class="fx-stats" aria-label="Summary">
        <div class="fx-stat">
            <div class="fx-stat-ico fx-ico-teal" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg>
            </div>
            <div><div class="fx-stat-val"><?= $stats['allocated_projects'] ?></div><div class="fx-stat-lbl">Supervised projects</div></div>
        </div>
        <div class="fx-stat">
            <div class="fx-stat-ico fx-ico-amber" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
            </div>
            <div><div class="fx-stat-val"><?= $stats['pending_milestones'] ?></div><div class="fx-stat-lbl">Submissions to review</div></div>
        </div>
        <div class="fx-stat">
            <div class="fx-stat-ico fx-ico-green" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18"/></svg>
            </div>
            <div><div class="fx-stat-val"><?= $stats['scheduled_meetings'] ?></div><div class="fx-stat-lbl">Upcoming meetings</div></div>
        </div>
        <div class="fx-stat">
            <div class="fx-stat-ico fx-ico-rose" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h9"/></svg>
            </div>
            <div><div class="fx-stat-val"><?= $stats['open_action_items'] ?></div><div class="fx-stat-lbl">Open action items</div></div>
        </div>
    </section>

    <!-- Main -->
    <div class="fx-main">

        <!-- Projects -->
        <section class="fx-card" aria-labelledby="fx-proj-h">
            <div class="fx-card-head">
                <h3 id="fx-proj-h">My supervised projects</h3>
                <a href="projects.php" class="fx-link">Open workspace</a>
            </div>

            <?php if (!empty($myProjects)): ?>
                <div class="fx-health">
                    <div class="fx-health-bar" role="img" aria-label="Project health: <?= $healthCounts['good'] ?> on track, <?= $healthCounts['watch'] ?> to watch, <?= $healthCounts['risk'] ?> at risk">
                        <span class="fx-seg-good"  style="width:<?= $pct($healthCounts['good']) ?>%"></span>
                        <span class="fx-seg-watch" style="width:<?= $pct($healthCounts['watch']) ?>%"></span>
                        <span class="fx-seg-risk"  style="width:<?= $pct($healthCounts['risk']) ?>%"></span>
                    </div>
                    <div class="fx-health-legend">
                        <span><i class="fx-dot fx-seg-good"></i><?= $healthCounts['good'] ?> on track</span>
                        <span><i class="fx-dot fx-seg-watch"></i><?= $healthCounts['watch'] ?> to watch</span>
                        <span><i class="fx-dot fx-seg-risk"></i><?= $healthCounts['risk'] ?> at risk</span>
                    </div>
                </div>

                <?php foreach ($myProjects as $pr): ?>
                    <article class="fx-proj">
                        <div class="fx-proj-edge fx-edge-<?= e($pr['tone']) ?>"></div>
                        <div>
                            <h4 class="fx-proj-title" title="<?= e($pr['title']) ?>"><?= e($pr['title']) ?></h4>
                            <div class="fx-proj-meta">
                                <span><?= e($pr['team_name']) ?></span>
                                <span class="fx-code"><?= e($pr['project_code']) ?></span>
                                <span class="fx-pill fx-pill-<?= e($pr['tone']) ?>"><?= e($pr['health']['status'] ?? 'Unknown') ?></span>
                                <span class="fx-pill fx-pill-role"><?= e(ucfirst(str_replace('_', ' ', (string)$pr['allocation_type']))) ?></span>
                            </div>
                        </div>
                        <div class="fx-proj-actions">
                            <a href="milestones.php?project_id=<?= (int)$pr['id'] ?>" class="fx-btn fx-btn-solid">Milestones</a>
                            <a href="feedback.php?project_id=<?= (int)$pr['id'] ?>" class="fx-btn fx-btn-line">Feedback</a>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="fx-empty">
                    <strong>No projects allocated yet</strong>
                    Once the coordinator assigns you a team, it will appear here.
                </div>
            <?php endif; ?>
        </section>

        <!-- Right column -->
        <div class="fx-col">

            <section class="fx-card" aria-labelledby="fx-queue-h">
                <div class="fx-card-head">
                    <h3 id="fx-queue-h">Review queue</h3>
                    <?php if ($stats['pending_milestones'] > 0): ?>
                        <span class="fx-pill fx-pill-watch"><?= $stats['pending_milestones'] ?> pending</span>
                    <?php endif; ?>
                </div>
                <?php if (empty($pendingSubmissions)): ?>
                    <div class="fx-empty">
                        <strong>You're all caught up</strong>
                        New student submissions will show up here.
                    </div>
                <?php else: ?>
                    <?php foreach ($pendingSubmissions as $q): ?>
                        <div class="fx-queue-item">
                            <div>
                                <div class="fx-queue-title"><?= e($q['title'] ?? 'Milestone') ?></div>
                                <div class="fx-queue-sub">
                                    <?= e($q['team_name']) ?>
                                    <?php if (!empty($q['due_date'])): ?> &middot; due <?= e(date('d M', strtotime((string)$q['due_date']))) ?><?php endif; ?>
                                </div>
                            </div>
                            <a href="milestones.php?project_id=<?= (int)$q['project_id'] ?>" class="fx-btn fx-btn-solid">Review</a>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>

            <section class="fx-card" aria-labelledby="fx-meet-h">
                <div class="fx-card-head">
                    <h3 id="fx-meet-h">Upcoming meetings</h3>
                    <a href="meetings.php" class="fx-link">Schedule</a>
                </div>
                <?php if (empty($upcomingMeetings)): ?>
                    <div class="fx-empty">
                        <strong>No meetings scheduled</strong>
                        Book a session with one of your teams to keep progress on track.
                    </div>
                <?php else: ?>
                    <?php foreach ($upcomingMeetings as $m): $ts = strtotime((string)$m['meeting_date']); ?>
                        <div class="fx-meet">
                            <div class="fx-date" aria-hidden="true">
                                <b><?= date('d', $ts) ?></b><span><?= date('M', $ts) ?></span>
                            </div>
                            <div>
                                <div class="fx-meet-team"><?= e($m['team_name']) ?></div>
                                <div class="fx-meet-proj"><?= e($m['project_title']) ?></div>
                                <?php if (!empty($m['agenda'])): ?>
                                    <div class="fx-meet-agenda"><?= e($m['agenda']) ?></div>
                                <?php endif; ?>
                                <div class="fx-meet-when">
                                    <?= date('D, h:i A', $ts) ?> &middot; <?= e($m['location_or_link'] ?? 'Cabin') ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>

        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>