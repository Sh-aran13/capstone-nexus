<?php
/**
 * Capstone Nexus - Student Workspace Dashboard
 * Modules 5, 10, 11: Real-time overview of current team, project milestone progress,
 * mentor announcements, and health analytics.
 *
 * Luminous light-mode glassmorphism, mobile-first and tuned for Android Chrome.
 */

declare(strict_types=1);

$pageTitle = 'Student Capstone Dashboard';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Utils\Functions;

Auth::requireRole('student');
require_once __DIR__ . '/../includes/header.php';

$studentId = Auth::id();
$team = null;
$project = null;
$health = ['status' => 'Insufficient Data', 'badge' => 'badge-secondary', 'color' => '#64748b', 'reason' => 'No active project'];
$milestones = [];
$recentFeedback = [];
$recentEvaluations = [];

try {
    $pdo = Database::getConnection();

    // Fetch Student Team
    $stmtTeam = $pdo->prepare("
        SELECT t.id, t.team_code, t.team_name, t.status, tm.role_in_team
        FROM team_members tm
        JOIN teams t ON tm.team_id = t.id
        WHERE tm.student_id = :sid
        LIMIT 1
    ");
    $stmtTeam->execute([':sid' => $studentId]);
    $team = $stmtTeam->fetch();

    if ($team) {
        // Fetch Project
        $stmtPrj = $pdo->prepare("
            SELECT p.id, p.project_code, p.title, p.abstract, p.domain, p.status, p.final_submission_status,
                   u_guide.full_name as guide_name, u_guide.email as guide_email
            FROM projects p
            LEFT JOIN guide_allocations ga ON p.id = ga.project_id AND ga.status = 'active'
            LEFT JOIN users u_guide ON ga.faculty_id = u_guide.id
            WHERE p.team_id = :tid
            LIMIT 1
        ");
        $stmtPrj->execute([':tid' => $team['id']]);
        $project = $stmtPrj->fetch();

        if ($project) {
            $health = Functions::calculateProjectHealth((int)$project['id']);

            // Fetch Milestones
            $stmtM = $pdo->prepare("
                SELECT m.*,
                       (SELECT COUNT(*) FROM tasks WHERE milestone_id = m.id) AS total_tasks,
                       (SELECT COUNT(*) FROM tasks WHERE milestone_id = m.id AND status = 'done') AS done_tasks
                FROM milestones m
                WHERE m.project_id = :pid
                ORDER BY m.due_date ASC
            ");
            $stmtM->execute([':pid' => $project['id']]);
            $milestones = $stmtM->fetchAll();

            // Fetch Recent Feedback
            $stmtF = $pdo->prepare("
                SELECT f.*, u.full_name as guide_name
                FROM feedback f
                JOIN users u ON f.faculty_user_id = u.id
                WHERE f.project_id = :pid
                ORDER BY f.created_at DESC
                LIMIT 3
            ");
            $stmtF->execute([':pid' => $project['id']]);
            $recentFeedback = $stmtF->fetchAll();

            // Fetch Recent Project Evaluations
            $stmtEv = $pdo->prepare("
                SELECT ra.scheduled_datetime, ra.venue, ra.status AS assignment_status,
                       rr.round_name, rr.max_total_marks,
                       u.full_name AS evaluator_name,
                       ev.total_score, ev.recommendations, ev.submitted_at
                FROM review_assignments ra
                JOIN review_rounds rr ON ra.review_round_id = rr.id
                JOIN users u ON ra.evaluator_user_id = u.id
                LEFT JOIN evaluations ev ON ev.review_assignment_id = ra.id
                WHERE ra.project_id = :pid
                ORDER BY COALESCE(ev.submitted_at, ra.scheduled_datetime) DESC NULLS LAST, ra.id DESC
                LIMIT 3
            ");
            $stmtEv->execute([':pid' => $project['id']]);
            $recentEvaluations = $stmtEv->fetchAll();
        }
    }

} catch (\Throwable $e) {
    error_log("Student dashboard error: " . $e->getMessage());
}

/* ---------- View helpers ---------- */
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$num = static fn($v): string => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
$tier = static fn(int $p): string => $p >= 75 ? 'tier-high' : ($p >= 50 ? 'tier-mid' : 'tier-low');

$fullName  = trim((string)($user['full_name'] ?? ''));
$firstName = $fullName !== '' ? explode(' ', $fullName)[0] : 'Student';
$hour      = (int)date('G');
$greeting  = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

// Milestone derived values (display status, overdue flags, overall progress, next deadline)
$today = strtotime('today');
$msTotal = count($milestones);
$msDone = 0;
$nextDue = null;
foreach ($milestones as $i => $m) {
    $totalTasks = (int)($m['total_tasks'] ?? 0);
    $doneTasks  = (int)($m['done_tasks'] ?? 0);
    $allTasksDone = $totalTasks > 0 && $doneTasks >= $totalTasks;
    $ds = ($allTasksDone && !in_array($m['status'], ['approved', 'submitted'], true)) ? 'done' : (string)$m['status'];
    $dueTs = strtotime((string)$m['due_date']);
    $isDone = in_array($ds, ['approved', 'done'], true);
    $milestones[$i]['_ds'] = $ds;
    $milestones[$i]['_due_ts'] = $dueTs;
    $milestones[$i]['_overdue'] = !$isDone && $ds !== 'submitted' && $dueTs && $dueTs < $today;
    if ($isDone) {
        $msDone++;
    } elseif ($nextDue === null && $dueTs && $dueTs >= $today) {
        $nextDue = $milestones[$i];
    }
}
$msPct = $msTotal > 0 ? (int)round($msDone / $msTotal * 100) : 0;
$daysToNext = $nextDue ? (int)ceil(($nextDue['_due_ts'] - time()) / 86400) : null;
?>

<!--
    NOTE: Make sure includes/header.php contains this tag inside <head>.
    Without it Android Chrome renders the page at ~980px and shrinks it:
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
-->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<style>
    :root {
        --font-app: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;

        --bg-base: #F5F3F0;
        --surface-glass: rgba(255, 255, 255, 0.8);
        --surface-glass-hover: rgba(255, 255, 255, 0.95);
        --border-glass: rgba(255, 255, 255, 0.9);
        --border-subtle: rgba(186, 230, 253, 0.65);
        --line: #E7E5E4;

        --text-heading: #0f172a;
        --text-body: #475569;
        --text-muted: #64748b;
        --text-sub: #334155;

        --primary: #EA580C;
        --primary-dark: #C2410C;
        --primary-soft: #FFF7ED;
        --sky-accent: #38bdf8;
        --indigo-accent: #6366f1;
        --emerald-accent: #059669;
        --warning: #f59e0b;
        --danger: #e11d48;

        --shadow-subtle: 0 4px 20px -2px rgba(14, 165, 233, 0.08), 0 2px 6px -1px rgba(0, 0, 0, 0.04);
        --shadow-hover: 0 18px 36px -8px rgba(234, 88, 12, 0.18), 0 6px 16px -4px rgba(0, 0, 0, 0.05);
        --shadow-card: 0 20px 45px -12px rgba(14, 165, 233, 0.16), 0 0 0 1px rgba(255, 255, 255, 0.95);

        --safe-top: env(safe-area-inset-top, 0px);
        --safe-right: env(safe-area-inset-right, 0px);
        --safe-bottom: env(safe-area-inset-bottom, 0px);
        --safe-left: env(safe-area-inset-left, 0px);
    }

    *, *::before, *::after { box-sizing: border-box; }
    html { -webkit-text-size-adjust: 100%; text-size-adjust: 100%; -webkit-tap-highlight-color: transparent; }

    body {
        font-family: var(--font-app);
        background-color: var(--bg-base);
        color: var(--text-body);
        position: relative;
        min-height: 100vh;
        min-height: 100dvh;
        overflow-x: hidden;
        -webkit-font-smoothing: antialiased;
    }

    /* ---------- Ambient background ---------- */
    .bg-mesh-dashboard { position: fixed; inset: 0; z-index: -1; pointer-events: none; overflow: hidden; contain: strict; }
    .aurora-blob { position: absolute; border-radius: 50%; filter: blur(100px); opacity: .6; animation: pulse-aurora 14s infinite alternate cubic-bezier(.4,0,.2,1); will-change: transform; }
    .blob-1 { top: -10%; left: 15%; width: 45vw; height: 45vw; background: radial-gradient(circle, rgba(56,189,248,.35) 0%, rgba(56,189,248,0) 70%); animation-duration: 16s; }
    .blob-2 { top: 30%; right: -5%; width: 40vw; height: 40vw; background: radial-gradient(circle, rgba(99,102,241,.22) 0%, rgba(99,102,241,0) 70%); animation-duration: 20s; animation-delay: -3s; }
    .blob-3 { bottom: -15%; left: 10%; width: 45vw; height: 45vw; background: radial-gradient(circle, rgba(14,165,233,.25) 0%, rgba(14,165,233,0) 70%); animation-duration: 22s; animation-delay: -6s; }
    .bg-grid {
        position: absolute; inset: 0;
        background-image: linear-gradient(rgba(234,88,12,.05) 1px, transparent 1px), linear-gradient(90deg, rgba(234,88,12,.05) 1px, transparent 1px);
        background-size: 48px 48px;
        -webkit-mask-image: radial-gradient(ellipse at center, #000 20%, transparent 80%);
        mask-image: radial-gradient(ellipse at center, #000 20%, transparent 80%);
    }
    @keyframes pulse-aurora { 0% { transform: scale(1) translate(0,0); } 50% { transform: scale(1.1) translate(-20px,25px); } 100% { transform: scale(.95) translate(25px,-15px); } }

    /* ---------- Layout ---------- */
    .dashboard-wrapper {
        width: 100%; max-width: 1300px; margin: 0 auto;
        padding: 24px 20px 48px;
        padding-left: max(20px, var(--safe-left));
        padding-right: max(20px, var(--safe-right));
        padding-bottom: max(48px, calc(24px + var(--safe-bottom)));
        display: grid; gap: 24px;
    }
    .dashboard-wrapper * { min-width: 0; }

    /* ---------- Hero ---------- */
    .hero-banner {
        background: var(--surface-glass);
        -webkit-backdrop-filter: blur(24px); backdrop-filter: blur(24px);
        border: 1px solid var(--border-glass); border-radius: 24px;
        padding: 28px 32px; box-shadow: var(--shadow-card);
        display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 18px;
        position: relative; overflow: hidden;
    }
    .hero-banner::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1); }
    .hero-hello { font-size: .86rem; font-weight: 600; color: var(--primary); margin: 0 0 6px; }
    .hero-text h1 { font-size: 1.85rem; font-weight: 800; color: var(--text-heading); letter-spacing: -.02em; line-height: 1.2; margin: 0 0 6px; }
    .hero-text p { font-size: .92rem; line-height: 1.5; color: var(--text-muted); margin: 0; }
    .cycle-chip {
        display: inline-block; font-weight: 700; font-size: .85rem; line-height: 1.3;
        background: rgba(234,88,12,.08); color: var(--primary); padding: 8px 16px;
        border-radius: 100px; border: 1px solid rgba(234,88,12,.22);
    }

    /* ---------- Notice ---------- */
    .notice-card {
        background: var(--surface-glass);
        -webkit-backdrop-filter: blur(20px); backdrop-filter: blur(20px);
        border-radius: 20px; padding: 24px 28px; box-shadow: var(--shadow-subtle);
        display: flex; align-items: center; justify-content: space-between; gap: 20px;
        border: 1px solid var(--border-glass);
    }
    .notice-card.warning { border-left: 6px solid var(--warning); }
    .notice-card.accent  { border-left: 6px solid var(--sky-accent); }
    .notice-content h3 { font-size: 1.2rem; font-weight: 700; color: var(--text-heading); margin: 0 0 4px; }
    .notice-content p { font-size: .9rem; line-height: 1.55; color: var(--text-body); margin: 0; }

    /* ---------- Buttons ---------- */
    .btn-primary-styled {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        min-height: 48px; padding: 12px 22px;
        background: linear-gradient(135deg, #EA580C 0%, #C2410C 100%); color: #fff;
        font: 700 .92rem var(--font-app); border-radius: 12px; text-decoration: none; text-align: center;
        box-shadow: 0 4px 14px rgba(234,88,12,.35); border: 1px solid rgba(255,255,255,.3);
        transition: transform .25s cubic-bezier(.16,1,.3,1), box-shadow .25s;
    }
    .btn-primary-styled:active { transform: scale(.98); color: #fff; }
    .btn-action-sm {
        display: inline-flex; align-items: center; justify-content: center; gap: 6px;
        min-height: 42px; padding: 8px 14px; font-size: .82rem; font-weight: 700; color: var(--primary);
        background: rgba(234,88,12,.08); border: 1px solid rgba(234,88,12,.2); border-radius: 10px;
        text-decoration: none; white-space: nowrap; flex-shrink: 0; transition: background .2s, color .2s, transform .2s;
    }
    .btn-action-sm:active { background: var(--primary); color: #fff; transform: scale(.97); }

    /* ---------- Quick actions ---------- */
    .qa-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
    .qa-tile {
        display: flex; align-items: center; gap: 12px; padding: 14px 16px; min-height: 68px;
        background: var(--surface-glass); border: 1px solid var(--border-glass); border-radius: 18px;
        box-shadow: var(--shadow-subtle); text-decoration: none; color: inherit;
        -webkit-backdrop-filter: blur(16px); backdrop-filter: blur(16px);
        transition: transform .25s cubic-bezier(.16,1,.3,1), box-shadow .25s, border-color .25s;
    }
    .qa-tile:active { transform: scale(.98); }
    .qa-ico { width: 42px; height: 42px; flex: none; border-radius: 13px; display: grid; place-items: center; }
    .qa-ico svg { width: 21px; height: 21px; }
    .ico-orange { background: rgba(234,88,12,.1); color: var(--primary); }
    .ico-sky    { background: rgba(56,189,248,.14); color: #0284c7; }
    .ico-indigo { background: rgba(99,102,241,.12); color: #4f46e5; }
    .ico-green  { background: rgba(5,150,105,.12); color: var(--emerald-accent); }
    .qa-tile b { display: block; font-size: .92rem; font-weight: 700; color: var(--text-heading); line-height: 1.25; }
    .qa-tile small { display: block; font-size: .76rem; color: var(--text-muted); margin-top: 2px; line-height: 1.3; }

    /* ---------- Progress overview ---------- */
    .prog-card {
        display: grid; grid-template-columns: auto 1fr auto; align-items: center; gap: 22px;
        background: var(--surface-glass); border: 1px solid var(--border-glass); border-radius: 22px;
        padding: 22px 28px; box-shadow: var(--shadow-card);
        -webkit-backdrop-filter: blur(20px); backdrop-filter: blur(20px);
    }
    .ring {
        --size: 88px; position: relative; flex: none; width: var(--size); height: var(--size); border-radius: 50%;
        background: conic-gradient(var(--tc, var(--primary)) calc(var(--p) * 1%), rgba(100,116,139,.16) 0);
        display: grid; place-items: center;
    }
    .ring::before { content: ''; position: absolute; inset: 9px; border-radius: 50%; background: #fff; }
    .ring span { position: relative; font-size: 1.05rem; font-weight: 800; color: var(--text-heading); }
    .prog-main h3 { margin: 0 0 4px; font-size: 1.15rem; font-weight: 800; color: var(--text-heading); }
    .prog-main p { margin: 0; font-size: .88rem; color: var(--text-muted); line-height: 1.5; }
    .prog-bar { height: 8px; border-radius: 100px; background: rgba(100,116,139,.16); margin-top: 12px; overflow: hidden; }
    .prog-bar span { display: block; height: 100%; border-radius: 100px; background: linear-gradient(90deg, #F59E0B, #EA580C); }
    .next-due {
        background: var(--primary-soft); border: 1px solid rgba(234,88,12,.24); border-radius: 16px;
        padding: 12px 16px; max-width: 260px;
    }
    .next-due small { display: block; font-size: .68rem; font-weight: 800; text-transform: uppercase; letter-spacing: .07em; color: var(--primary-dark); }
    .next-due b { display: block; font-size: .95rem; color: var(--text-heading); line-height: 1.3; margin: 3px 0 2px; overflow-wrap: anywhere; }
    .next-due span { font-size: .8rem; color: var(--text-muted); }

    /* ---------- KPI ---------- */
    .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 240px), 1fr)); gap: 20px; }
    .kpi-card-styled {
        background: var(--surface-glass); -webkit-backdrop-filter: blur(20px); backdrop-filter: blur(20px);
        border: 1px solid var(--border-glass); border-radius: 20px; padding: 22px 22px 22px 26px;
        box-shadow: var(--shadow-subtle); position: relative; overflow: hidden;
        transition: transform .3s cubic-bezier(.16,1,.3,1), box-shadow .3s, background .3s, border-color .3s;
    }
    .kpi-card-styled::after { content: ''; position: absolute; top: 0; left: 0; width: 5px; height: 100%; background: var(--primary); }
    .kpi-team::after { background: var(--sky-accent); }
    .kpi-project::after { background: var(--indigo-accent); }
    .kpi-guide::after { background: var(--emerald-accent); }
    .kpi-health::after { background: var(--primary); }
    .kpi-label { font-size: .74rem; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: var(--text-muted); margin-bottom: 8px; }
    .kpi-metric { font-size: 1.4rem; font-weight: 800; color: var(--text-heading); margin-bottom: 6px; line-height: 1.25; overflow-wrap: anywhere; }
    .kpi-footnote { font-size: .84rem; line-height: 1.45; color: var(--text-muted); overflow-wrap: anywhere; word-break: break-word; }

    /* ---------- Panels ---------- */
    .dashboard-split { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 440px), 1fr)); gap: 24px; align-items: start; }
    .glass-panel {
        background: var(--surface-glass); -webkit-backdrop-filter: blur(24px); backdrop-filter: blur(24px);
        border: 1px solid var(--border-glass); border-radius: 22px; padding: 28px; box-shadow: var(--shadow-card);
    }
    .panel-header { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 20px; padding-bottom: 14px; border-bottom: 1px solid var(--border-subtle); }
    .panel-header h3 { font-size: 1.2rem; font-weight: 800; color: var(--text-heading); margin: 0; line-height: 1.25; }
    .panel-sub { font-size: .8rem; color: var(--text-muted); margin-top: 2px; font-weight: 500; }

    .item-stream { display: flex; flex-direction: column; gap: 12px; }
    .stream-tile {
        position: relative; background: rgba(255,255,255,.7); border: 1px solid var(--border-subtle);
        border-radius: 16px; padding: 16px 18px 16px 20px; display: flex; flex-direction: column; gap: 10px;
        box-shadow: var(--shadow-subtle); overflow: hidden;
        transition: transform .25s cubic-bezier(.16,1,.3,1), box-shadow .25s, background .25s, border-color .25s;
    }
    .stream-tile::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 4px; background: #CBD5E1; }
    .stream-tile.st-approved::before, .stream-tile.st-done::before { background: var(--emerald-accent); }
    .stream-tile.st-submitted::before { background: var(--primary); }
    .stream-tile.st-in_progress::before { background: var(--warning); }
    .stream-tile.is-overdue::before { background: var(--danger); }
    .stream-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
    .stream-title { font-weight: 700; font-size: .96rem; line-height: 1.35; color: var(--text-heading); overflow-wrap: anywhere; }
    .stream-meta { display: flex; flex-wrap: wrap; gap: 6px 14px; font-size: .8rem; line-height: 1.4; color: var(--text-muted); }
    .stream-meta strong { color: var(--text-sub); font-weight: 600; }
    .progress-row { display: flex; align-items: center; gap: 10px; }
    .progress-track { flex: 1; height: 7px; border-radius: 100px; background: rgba(100,116,139,.15); overflow: hidden; }
    .progress-fill { height: 100%; border-radius: 100px; background: linear-gradient(90deg, #38bdf8, #059669); transition: width .6s cubic-bezier(.16,1,.3,1); }
    .progress-label { font-size: .74rem; font-weight: 700; color: var(--text-muted); white-space: nowrap; }

    /* Pills */
    .status-pill { font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; padding: 5px 11px; border-radius: 100px; white-space: nowrap; flex-shrink: 0; line-height: 1.2; }
    .pill-approved  { background: rgba(5,150,105,.12);  color: var(--emerald-accent); border: 1px solid rgba(5,150,105,.25); }
    .pill-submitted { background: rgba(234,88,12,.10);  color: var(--primary);        border: 1px solid rgba(234,88,12,.25); }
    .pill-progress  { background: rgba(245,158,11,.12); color: #b45309;               border: 1px solid rgba(245,158,11,.3); }
    .pill-overdue   { background: rgba(225,29,72,.10);  color: var(--danger);         border: 1px solid rgba(225,29,72,.25); }
    .pill-default   { background: rgba(100,116,139,.12);color: var(--text-muted);     border: 1px solid rgba(100,116,139,.2); }

    /* Feedback */
    .feedback-tile {
        background: rgba(255,255,255,.7); border: 1px solid var(--border-subtle); border-radius: 16px; padding: 16px 18px;
        box-shadow: var(--shadow-subtle); transition: transform .25s cubic-bezier(.16,1,.3,1), box-shadow .25s, background .25s;
    }
    .feedback-tile.is-critical { border-left: 4px solid var(--danger); background: rgba(225,29,72,.04); }
    .feedback-header { display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 4px 12px; margin-bottom: 8px; }
    .feedback-tag { font-size: .78rem; font-weight: 700; color: var(--primary); text-transform: uppercase; letter-spacing: .04em; }
    .feedback-tag.crit { color: var(--danger); }
    .feedback-date { font-size: .76rem; color: var(--text-muted); }
    .feedback-text { font-size: .9rem; color: var(--text-body); line-height: 1.65; margin: 0; overflow-wrap: anywhere; }
    .feedback-by { margin-top: 8px; font-size: .78rem; color: var(--text-muted); }

    .empty-state { text-align: center; padding: 34px 18px; color: var(--text-muted); font-size: .9rem; line-height: 1.55; }

    /* ---------- Evaluation cards ---------- */
    .tier-high { --tc: #16A34A; --tc-soft: rgba(22,163,74,.1); }
    .tier-mid  { --tc: #EA580C; --tc-soft: rgba(234,88,12,.1); }
    .tier-low  { --tc: #DC2626; --tc-soft: rgba(220,38,38,.1); }
    .ev-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 290px), 1fr)); gap: 14px; }
    .ev-mini {
        position: relative; background: #fff; border: 1px solid var(--line); border-radius: 18px;
        padding: 18px 18px 18px 22px; overflow: hidden; display: flex; flex-direction: column; gap: 14px;
        box-shadow: 0 8px 22px -14px rgba(15,23,42,.25);
    }
    .ev-mini::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 5px; background: var(--tc, #D97706); }
    .ev-mini-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
    .ev-mini h4 { margin: 0; font-size: 1.02rem; font-weight: 800; color: var(--text-heading); line-height: 1.3; overflow-wrap: anywhere; }
    .score-chip { flex: none; background: var(--tc-soft); color: var(--tc); border: 1px solid var(--tc-soft); font-size: .86rem; font-weight: 800; padding: 5px 12px; border-radius: 100px; white-space: nowrap; }
    .ev-rows { display: grid; gap: 10px; }
    .ev-row { display: grid; grid-template-columns: 74px 1fr; gap: 10px; align-items: start; font-size: .86rem; line-height: 1.45; }
    .ev-row dt { font-size: .66rem; font-weight: 800; text-transform: uppercase; letter-spacing: .07em; color: var(--text-muted); padding-top: 3px; margin: 0; }
    .ev-row dd { margin: 0; color: var(--text-heading); font-weight: 600; overflow-wrap: anywhere; word-break: break-word; }
    .ev-row dd small { display: block; color: var(--text-muted); font-weight: 500; font-size: .8rem; }
    .ev-link {
        display: inline-flex; align-items: center; gap: 6px; min-height: 38px; padding: 0 12px; margin-bottom: 4px;
        border-radius: 10px; background: var(--primary-soft); color: var(--primary-dark) !important;
        border: 1px solid rgba(234,88,12,.28); font-size: .8rem; font-weight: 700; text-decoration: none;
    }
    .ev-url { display: block; font-size: .74rem; font-weight: 500; color: var(--text-muted); overflow-wrap: anywhere; word-break: break-all; }
    .ev-score-line { display: flex; justify-content: space-between; font-size: .76rem; font-weight: 700; color: var(--text-muted); margin-bottom: 6px; }
    .ev-score-line b { color: var(--tc); }
    .ev-bar { height: 7px; border-radius: 100px; background: rgba(100,116,139,.16); overflow: hidden; }
    .ev-bar span { display: block; height: 100%; border-radius: 100px; background: var(--tc); }
    .ev-reco { margin: 12px 0 0; padding: 10px 12px; border-radius: 12px; background: #FAFAF9; border: 1px solid var(--line); font-size: .83rem; line-height: 1.6; color: var(--text-body); overflow-wrap: anywhere; }
    .ev-reco b { display: block; font-size: .68rem; text-transform: uppercase; letter-spacing: .07em; color: var(--text-muted); margin-bottom: 3px; }
    .ev-pending { font-size: .84rem; font-weight: 600; color: #92400E; background: rgba(217,119,6,.09); border: 1px solid rgba(217,119,6,.25); border-radius: 12px; padding: 9px 12px; }

    /* ---------- Hover only on real hover devices ---------- */
    @media (hover: hover) and (pointer: fine) {
        .kpi-card-styled:hover { transform: translateY(-4px); background: var(--surface-glass-hover); box-shadow: var(--shadow-hover); border-color: rgba(234,88,12,.3); }
        .qa-tile:hover { transform: translateY(-3px); box-shadow: var(--shadow-hover); border-color: rgba(234,88,12,.3); }
        .stream-tile:hover { background: #fff; border-color: rgba(234,88,12,.35); transform: translateX(4px); box-shadow: var(--shadow-hover); }
        .feedback-tile:hover { background: #fff; transform: translateY(-2px); box-shadow: var(--shadow-hover); }
        .btn-action-sm:hover { background: var(--primary); color: #fff; transform: translateY(-1px); }
        .btn-primary-styled:hover { transform: translateY(-2px); box-shadow: 0 8px 22px rgba(234,88,12,.45); background: linear-gradient(135deg, #C2410C 0%, #9A3412 100%); color: #fff; }
    }

    /* ---------- Tablet ---------- */
    @media (max-width: 1024px) {
        .qa-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .prog-card { grid-template-columns: auto 1fr; }
        .next-due { grid-column: 1 / -1; max-width: none; }
        .dashboard-split { gap: 18px; }
        .glass-panel { padding: 24px; }
    }

    /* ---------- Phones (Android) ---------- */
    @media (max-width: 768px) {
        .dashboard-wrapper { padding: 14px 14px 32px; padding-left: max(14px, var(--safe-left)); padding-right: max(14px, var(--safe-right)); padding-bottom: max(32px, calc(16px + var(--safe-bottom))); gap: 14px; }

        /* Lighter effects = smoother scrolling on mid-range Android */
        .hero-banner, .notice-card, .kpi-card-styled, .glass-panel, .qa-tile, .prog-card { -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); }
        .aurora-blob { filter: blur(60px); }
        .blob-3 { display: none; }
        .bg-grid { background-size: 36px 36px; }

        .hero-banner { flex-direction: column; align-items: flex-start; padding: 20px 18px; border-radius: 20px; gap: 12px; }
        .hero-text h1 { font-size: 1.4rem; }
        .hero-text p { font-size: .86rem; }
        .cycle-chip { font-size: .78rem; padding: 7px 13px; }

        .notice-card { flex-direction: column; align-items: stretch; padding: 18px 16px; border-radius: 18px; gap: 14px; }
        .notice-card.warning, .notice-card.accent { border-left-width: 4px; }
        .notice-content h3 { font-size: 1.05rem; }
        .notice-content p { font-size: .86rem; }
        .notice-card .btn-primary-styled { width: 100%; }

        .qa-grid { gap: 10px; }
        .qa-tile { flex-direction: column; align-items: flex-start; gap: 10px; padding: 14px; border-radius: 16px; min-height: 0; }
        .qa-ico { width: 38px; height: 38px; border-radius: 11px; }
        .qa-tile b { font-size: .9rem; }
        .qa-tile small { font-size: .74rem; }

        .prog-card { grid-template-columns: auto 1fr; gap: 14px; padding: 16px 14px; border-radius: 18px; }
        .ring { --size: 74px; }
        .ring::before { inset: 8px; }
        .ring span { font-size: .95rem; }
        .prog-main h3 { font-size: 1.02rem; }
        .prog-main p { font-size: .82rem; }
        .next-due { padding: 12px 14px; }

        .kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .kpi-card-styled { padding: 14px 14px 14px 18px; border-radius: 16px; }
        .kpi-label { font-size: .66rem; letter-spacing: .06em; margin-bottom: 6px; }
        .kpi-metric { font-size: 1.05rem; }
        .kpi-footnote { font-size: .76rem; }
        .kpi-guide, .kpi-health { grid-column: 1 / -1; }

        .dashboard-split { grid-template-columns: minmax(0, 1fr); gap: 14px; }
        .glass-panel { padding: 16px 14px; border-radius: 20px; }
        .panel-header { margin-bottom: 14px; padding-bottom: 12px; }
        .panel-header h3 { font-size: 1.05rem; }
        .stream-tile, .feedback-tile { padding: 14px 14px 14px 18px; border-radius: 14px; }
        .stream-title { font-size: .94rem; }
        .feedback-text { font-size: .88rem; }
        .empty-state { padding: 26px 12px; }

        .ev-grid { grid-template-columns: minmax(0, 1fr); gap: 12px; }
        .ev-mini { padding: 16px 14px 16px 18px; border-radius: 16px; }
        .ev-link { width: 100%; justify-content: center; min-height: 44px; }
    }

    /* ---------- Small phones ---------- */
    @media (max-width: 360px) {
        .kpi-grid { grid-template-columns: minmax(0, 1fr); }
        .qa-grid { grid-template-columns: minmax(0, 1fr); }
        .qa-tile { flex-direction: row; align-items: center; }
        .hero-text h1 { font-size: 1.22rem; }
        .stream-top { flex-direction: column; gap: 8px; }
        .ev-row { grid-template-columns: minmax(0, 1fr); gap: 2px; }
        .prog-card { grid-template-columns: minmax(0, 1fr); justify-items: start; }
    }

    @media (max-height: 480px) and (orientation: landscape) { .hero-banner { padding: 14px 18px; } }
    @media (prefers-reduced-motion: reduce) { .aurora-blob { animation: none; } * { transition-duration: .01ms !important; } }
</style>

<!-- Luminous Light Mesh Canvas -->
<div class="bg-mesh-dashboard" aria-hidden="true">
    <div class="bg-grid"></div>
    <div class="aurora-blob blob-1"></div>
    <div class="aurora-blob blob-2"></div>
    <div class="aurora-blob blob-3"></div>
</div>

<div class="dashboard-wrapper">

    <!-- Top Workspace Header Banner -->
    <header class="hero-banner">
        <div class="hero-text">
            <p class="hero-hello"><?= $e($greeting) ?>, <?= $e($firstName) ?></p>
            <h1>Engineering Workspace Portal</h1>
            <p>Unified telemetry, milestone delivery pipeline, and guide interaction analytics.</p>
        </div>
        <div>
            <span class="cycle-chip">Active Cycle &bull; <?= date('Y') ?> Capstone Program</span>
        </div>
    </header>

    <?php if (!$team): ?>
        <div class="notice-card warning">
            <div class="notice-content">
                <h3>Team Formation Required</h3>
                <p>You are not currently enrolled in a registered Capstone group. Form a collaborative squad or join fellow peers by university roll number.</p>
            </div>
            <a href="team.php" class="btn-primary-styled">Form or Join Team &rarr;</a>
        </div>
    <?php elseif (!$project): ?>
        <div class="notice-card accent">
            <div class="notice-content">
                <h3>Project Proposal Awaiting Submission</h3>
                <p>Team <strong><?= $e($team['team_name']) ?></strong> has been initialized. Prepare and submit your formal capstone proposal for review.</p>
            </div>
            <a href="proposal.php" class="btn-primary-styled">Draft Proposal &rarr;</a>
        </div>
    <?php endif; ?>

    <?php if ($project): ?>
        <!-- Quick actions -->
        <nav class="qa-grid" aria-label="Quick actions">
            <a href="milestones.php" class="qa-tile">
                <span class="qa-ico ico-orange" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg></span>
                <span><b>Milestones</b><small>Tasks and deadlines</small></span>
            </a>
            <a href="documents.php" class="qa-tile">
                <span class="qa-ico ico-sky" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1"/><path d="M12 4v12M8 8l4-4 4 4"/></svg></span>
                <span><b>Documents</b><small>Upload deliverables</small></span>
            </a>
            <a href="meetings.php" class="qa-tile">
                <span class="qa-ico ico-indigo" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18"/></svg></span>
                <span><b>Meetings</b><small>Guide sessions</small></span>
            </a>
            <a href="workspace.php" class="qa-tile">
                <span class="qa-ico ico-green" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg></span>
                <span><b>Workspace</b><small>Project overview</small></span>
            </a>
        </nav>

        <?php if ($msTotal > 0): ?>
            <!-- Overall progress -->
            <section class="prog-card" aria-label="Overall milestone progress">
                <div class="ring <?= $tier($msPct) ?>" style="--p: <?= $msPct ?>;" role="img" aria-label="<?= $msPct ?> percent of milestones complete"><span><?= $msPct ?>%</span></div>
                <div class="prog-main">
                    <h3>Overall progress</h3>
                    <p><strong><?= $msDone ?></strong> of <strong><?= $msTotal ?></strong> milestone<?= $msTotal === 1 ? '' : 's' ?> completed</p>
                    <div class="prog-bar"><span style="width: <?= $msPct ?>%;"></span></div>
                </div>
                <?php if ($nextDue): ?>
                    <div class="next-due">
                        <small>Next deadline</small>
                        <b><?= $e($nextDue['title']) ?></b>
                        <span><?= $e(date('M d, Y', $nextDue['_due_ts'])) ?> &bull; <?= $daysToNext === 0 ? 'due today' : ($daysToNext === 1 ? '1 day left' : $daysToNext . ' days left') ?></span>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    <?php endif; ?>

    <!-- KPI Metric Telemetry Cards -->
    <section class="kpi-grid" aria-label="Summary">
        <div class="kpi-card-styled kpi-team">
            <div class="kpi-label">Team Designation</div>
            <div class="kpi-metric" style="color:var(--primary);"><?= $e($team['team_name'] ?? 'No Team') ?></div>
            <div class="kpi-footnote">Role: <strong><?= $e(ucfirst((string)($team['role_in_team'] ?? 'None'))) ?></strong></div>
        </div>

        <div class="kpi-card-styled kpi-project">
            <div class="kpi-label">Project Status</div>
            <div class="kpi-metric"><?= $e(ucfirst(str_replace('_', ' ', (string)($project['status'] ?? 'No Proposal')))) ?></div>
            <div class="kpi-footnote">ID: <strong><?= $e($project['project_code'] ?? '-') ?></strong></div>
        </div>

        <div class="kpi-card-styled kpi-guide">
            <div class="kpi-label">Assigned Mentor</div>
            <div class="kpi-metric" style="color:var(--emerald-accent);"><?= $e($project['guide_name'] ?? 'Pending') ?></div>
            <div class="kpi-footnote"><?= $e($project['guide_email'] ?? 'Awaiting Allocation') ?></div>
        </div>

        <div class="kpi-card-styled kpi-health">
            <div class="kpi-label">Health Index</div>
            <div class="kpi-metric" style="color:<?= $e($health['color'] ?? '#64748b') ?>;"><?= $e($health['status'] ?? 'Insufficient Data') ?></div>
            <div class="kpi-footnote"><?= $e($health['reason'] ?? '') ?></div>
        </div>
    </section>

    <?php if ($project): ?>
        <div class="dashboard-split">
            <!-- Milestone Tracking Panel -->
            <section class="glass-panel" aria-labelledby="ms-h">
                <div class="panel-header">
                    <div>
                        <h3 id="ms-h">Milestones &amp; Deliverables</h3>
                        <div class="panel-sub"><?= $msTotal ?> total</div>
                    </div>
                    <a href="milestones.php" class="btn-action-sm">
                        <span>Details</span>
                        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                    </a>
                </div>
                <div class="item-stream">
                    <?php if (empty($milestones)): ?>
                        <div class="empty-state">No milestones have been defined yet by your faculty guide.</div>
                    <?php else: ?>
                        <?php foreach ($milestones as $m): ?>
                            <?php
                                $totalTasks = (int)($m['total_tasks'] ?? 0);
                                $doneTasks  = (int)($m['done_tasks'] ?? 0);
                                $pct = $totalTasks > 0 ? (int)round(($doneTasks / $totalTasks) * 100) : 0;
                                $ds = $m['_ds'];
                                $overdue = $m['_overdue'];

                                $badgeClass = match (true) {
                                    $overdue                      => 'pill-overdue',
                                    in_array($ds, ['approved', 'done'], true) => 'pill-approved',
                                    $ds === 'submitted'           => 'pill-submitted',
                                    $ds === 'in_progress'         => 'pill-progress',
                                    default                       => 'pill-default'
                                };
                                $label = $overdue ? 'Overdue' : ucfirst(str_replace('_', ' ', $ds));
                            ?>
                            <div class="stream-tile st-<?= $e($ds) ?> <?= $overdue ? 'is-overdue' : '' ?>">
                                <div class="stream-top">
                                    <div class="stream-title"><?= $e($m['title']) ?></div>
                                    <span class="status-pill <?= $badgeClass ?>"><?= $e($label) ?></span>
                                </div>
                                <div class="stream-meta">
                                    <span>Due: <strong><?= $m['_due_ts'] ? $e(date('M d, Y', $m['_due_ts'])) : '-' ?></strong></span>
                                    <span>Weight: <strong><?= $e($m['weightage_percent'] ?? 0) ?>%</strong></span>
                                </div>
                                <?php if ($totalTasks > 0): ?>
                                    <div class="progress-row" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $pct ?>">
                                        <div class="progress-track"><div class="progress-fill" style="width:<?= $pct ?>%;"></div></div>
                                        <span class="progress-label"><?= $doneTasks ?>/<?= $totalTasks ?> tasks</span>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </section>

            <!-- Faculty Guidance Stream -->
            <section class="glass-panel" aria-labelledby="fb-h">
                <div class="panel-header">
                    <div>
                        <h3 id="fb-h">Recent Faculty Guidance</h3>
                        <div class="panel-sub">Latest 3 notes</div>
                    </div>
                    <a href="meetings.php" class="btn-action-sm">
                        <span>Meetings</span>
                        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                    </a>
                </div>
                <div class="item-stream">
                    <?php if (empty($recentFeedback)): ?>
                        <div class="empty-state">No guidance or meeting minutes logged yet by your guide.</div>
                    <?php else: ?>
                        <?php foreach ($recentFeedback as $fb): $isCrit = !empty($fb['is_critical']); ?>
                            <div class="feedback-tile <?= $isCrit ? 'is-critical' : '' ?>">
                                <div class="feedback-header">
                                    <span class="feedback-tag <?= $isCrit ? 'crit' : '' ?>"><?= $isCrit ? 'Urgent &bull; ' : '' ?><?= $e(ucfirst(str_replace('_', ' ', (string)$fb['feedback_type']))) ?></span>
                                    <span class="feedback-date"><?= $e(date('d M Y, h:i A', strtotime((string)$fb['created_at']))) ?></span>
                                </div>
                                <p class="feedback-text"><?= $e($fb['content']) ?></p>
                                <?php if (!empty($fb['guide_name'])): ?>
                                    <div class="feedback-by">From <?= $e($fb['guide_name']) ?></div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </section>
        </div>

        <!-- Recent Project Evaluation Details -->
        <section class="glass-panel" aria-labelledby="ev-h">
            <div class="panel-header">
                <div>
                    <h3 id="ev-h">Recent Project Evaluation Details</h3>
                    <div class="panel-sub">Latest 3 review rounds</div>
                </div>
                <a href="workspace.php" class="btn-action-sm">
                    <span>Full Breakdown</span>
                    <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 5l7 7-7 7"/></svg>
                </a>
            </div>

            <?php if (empty($recentEvaluations)): ?>
                <div class="empty-state">No evaluator reviews scheduled or scored yet.</div>
            <?php else: ?>
                <div class="ev-grid">
                    <?php foreach ($recentEvaluations as $ev): ?>
                        <?php
                            $isScored = $ev['total_score'] !== null;
                            $maxTotal = max(1.0, (float)($ev['max_total_marks'] ?? 100));
                            $scoreVal = (float)($ev['total_score'] ?? 0);
                            $pct = $isScored ? (int)max(0, min(100, round(($scoreVal / $maxTotal) * 100))) : 0;
                            $schedTs = !empty($ev['scheduled_datetime']) ? strtotime((string)$ev['scheduled_datetime']) : false;
                            $venueRaw = trim((string)($ev['venue'] ?? ''));
                            $isVenueUrl = $venueRaw !== '' && (bool)preg_match('/^https?:\/\/\S+$/i', $venueRaw);
                        ?>
                        <article class="ev-mini <?= $isScored ? $tier($pct) : '' ?>">
                            <div class="ev-mini-top">
                                <h4><?= $e($ev['round_name']) ?></h4>
                                <?php if ($isScored): ?>
                                    <span class="score-chip"><?= $e($num($ev['total_score'])) ?> / <?= $e($num($ev['max_total_marks'])) ?></span>
                                <?php else: ?>
                                    <span class="status-pill pill-progress">Scheduled</span>
                                <?php endif; ?>
                            </div>

                            <dl class="ev-rows" style="margin:0;">
                                <div class="ev-row">
                                    <dt>Evaluator</dt>
                                    <dd><?= $e($ev['evaluator_name']) ?></dd>
                                </div>
                                <?php if ($schedTs): ?>
                                    <div class="ev-row">
                                        <dt>Date</dt>
                                        <dd><?= $e(date('D, d M Y', $schedTs)) ?><small><?= $e(date('h:i A', $schedTs)) ?></small></dd>
                                    </div>
                                <?php endif; ?>
                                <?php if ($venueRaw !== ''): ?>
                                    <div class="ev-row">
                                        <dt>Venue</dt>
                                        <dd>
                                            <?php if ($isVenueUrl): ?>
                                                <a class="ev-link" href="<?= $e($venueRaw) ?>" target="_blank" rel="noopener noreferrer">
                                                    Open meeting link
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17L17 7M8 7h9v9"/></svg>
                                                </a>
                                                <span class="ev-url"><?= $e($venueRaw) ?></span>
                                            <?php else: ?>
                                                <?= $e($venueRaw) ?>
                                            <?php endif; ?>
                                        </dd>
                                    </div>
                                <?php endif; ?>
                            </dl>

                            <?php if ($isScored): ?>
                                <div>
                                    <div class="ev-score-line"><span>Score progress</span><b><?= $pct ?>%</b></div>
                                    <div class="ev-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $pct ?>"><span style="width: <?= $pct ?>%;"></span></div>
                                    <?php if (!empty($ev['recommendations'])): ?>
                                        <p class="ev-reco"><b>Recommendations</b><?= $e($ev['recommendations']) ?></p>
                                    <?php endif; ?>
                                </div>
                            <?php else: ?>
                                <div class="ev-pending">Pending evaluation. Scores appear here once your evaluator submits them.</div>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>