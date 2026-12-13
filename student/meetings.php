<?php
/**
 * Capstone Nexus - Student Meetings & Feedback (student/meetings.php)
 * Module 8: View scheduled guide supervision meetings, agendas, action item tasks,
 * and review history of faculty mentor evaluations.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Single-column cards on phones, 2-column grid only when there is room
 * - Full-width 48px action buttons, wrapped long links / minutes, safe-area aware
 * - Lighter background effects on phones for smooth scrolling and battery life
 * - Action-item completion meter
 */

declare(strict_types=1);

$pageTitle = 'Guide Meetings & Feedback';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;

Auth::requireRole('student');

$studentId = Auth::id();
$project = null;
$meetings = [];
$actionItems = [];
$feedbackList = [];
$error = $_SESSION['flash_error'] ?? null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

try {
    $pdo = Database::getConnection();

    // Fetch student project
    $isLeader = false;
    $stmtPrj = $pdo->prepare("
        SELECT p.id, p.project_code, p.title, tm.role_in_team
        FROM team_members tm
        JOIN teams t ON tm.team_id = t.id
        JOIN projects p ON t.id = p.team_id
        WHERE tm.student_id = :sid
        LIMIT 1
    ");
    $stmtPrj->execute([':sid' => $studentId]);
    $project = $stmtPrj->fetch();

    if ($project) {
        $projectId = (int)$project['id'];
        $isLeader = ($project['role_in_team'] ?? '') === 'leader';

        // Handle Action Item Status Update (Team Leader only)
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Csrf::enforce();
            if (!$isLeader) {
                $error = 'Only the team leader can mark action items as done or re-open them.';
            } else {
                $actionId = (int)($_POST['action_id'] ?? 0);
                $newStatus = ($_POST['status'] ?? '') === 'completed' ? 'completed' : 'open';

                $stmtUpdAct = $pdo->prepare("
                    UPDATE meeting_actions 
                    SET status = :status
                    WHERE id = :id AND meeting_id IN (SELECT id FROM meetings WHERE project_id = :pid)
                ");
                $stmtUpdAct->execute([':status' => $newStatus, ':id' => $actionId, ':pid' => $projectId]);

                if ($stmtUpdAct->rowCount() > 0) {
                    $success = $newStatus === 'completed' ? 'Action item marked as done.' : 'Action item re-opened.';
                }
            }

            if ($success !== null) {
                $_SESSION['flash_success'] = $success;
            }
            if ($error !== null) {
                $_SESSION['flash_error'] = $error;
            }
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'meetings.php'));
            exit;
        }

        // Fetch Meetings
        $stmtM = $pdo->prepare("
            SELECT m.*, u.full_name as guide_name
            FROM meetings m
            JOIN users u ON m.guide_user_id = u.id
            WHERE m.project_id = :pid
            ORDER BY m.meeting_date DESC
        ");
        $stmtM->execute([':pid' => $projectId]);
        $meetings = $stmtM->fetchAll();

        // Fetch Action Items
        $stmtAct = $pdo->prepare("
            SELECT ma.*, m.meeting_date, u.full_name as assigned_name
            FROM meeting_actions ma
            JOIN meetings m ON ma.meeting_id = m.id
            LEFT JOIN users u ON ma.assigned_to_user_id = u.id
            WHERE m.project_id = :pid
            ORDER BY ma.due_date ASC NULLS LAST
        ");
        $stmtAct->execute([':pid' => $projectId]);
        $actionItems = $stmtAct->fetchAll();

        // Fetch Feedback
        $stmtF = $pdo->prepare("
            SELECT f.*, u.full_name as guide_name
            FROM feedback f
            JOIN users u ON f.faculty_user_id = u.id
            WHERE f.project_id = :pid
            ORDER BY f.created_at DESC
        ");
        $stmtF->execute([':pid' => $projectId]);
        $feedbackList = $stmtF->fetchAll();

        // Fetch Evaluator Review Meetings
        $stmtEv = $pdo->prepare("
            SELECT ra.id, ra.scheduled_datetime, ra.venue, ra.status,
                   rr.round_name, u.full_name AS evaluator_name
            FROM review_assignments ra
            JOIN review_rounds rr ON ra.review_round_id = rr.id
            JOIN users u ON ra.evaluator_user_id = u.id
            WHERE ra.project_id = :pid
            ORDER BY ra.scheduled_datetime ASC NULLS LAST, ra.id ASC
        ");
        $stmtEv->execute([':pid' => $projectId]);
        $evaluatorReviews = $stmtEv->fetchAll();
    }

} catch (\Throwable $e) {
    error_log("Student meetings error: " . $e->getMessage());
    $error = 'Service unavailable: Unable to load meetings right now. Please try again.';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $_SESSION['flash_error'] = $error;
        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'meetings.php'));
        exit;
    }
}

// Derived values
$actionTotal = count($actionItems);
$actionDone = count(array_filter($actionItems, static fn($a): bool => ($a['status'] ?? '') === 'completed'));
$actionPct = $actionTotal > 0 ? (int)round(($actionDone / $actionTotal) * 100) : 0;

require_once __DIR__ . '/../includes/header.php';
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f0f9ff">

<style>
    /* -------------------------------------------------------------
       Light-Mode Institutional Glassmorphism (Module 8), Mobile-first
       ------------------------------------------------------------- */
    :root {
        --mt-surface-glass: rgba(255, 255, 255, 0.82);
        --mt-border: rgba(255, 255, 255, 0.9);
        --mt-border-subtle: rgba(186, 230, 253, 0.65);
        --mt-text-heading: #0f172a;
        --mt-text-body: #475569;
        --mt-text-muted: #64748b;
        --mt-primary: #EA580C;
        --mt-primary-dark: #C2410C;
        --mt-sky: #38bdf8;
        --mt-indigo: #6366f1;
        --mt-emerald: #059669;
        --mt-amber: #d97706;
        --mt-rose: #e11d48;
        --mt-shadow-card: 0 20px 45px -12px rgba(14, 165, 233, 0.14), 0 0 0 1px rgba(255, 255, 255, 0.95);
        --mt-shadow-hover: 0 24px 50px -10px rgba(234, 88, 12, 0.18), 0 6px 14px -3px rgba(0, 0, 0, 0.04);
        --mt-shadow-subtle: 0 4px 16px -2px rgba(14, 165, 233, 0.08);
        --mt-tap: 46px;
    }

    .meetings-container,
    .meetings-container *,
    .meetings-container *::before,
    .meetings-container *::after { box-sizing: border-box; }

    .meetings-container {
        max-width: 1240px;
        width: 100%;
        margin: 0 auto;
        position: relative;
        z-index: 1;
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Roboto', sans-serif;
        color: var(--mt-text-body);
        padding-bottom: calc(3rem + env(safe-area-inset-bottom, 0px));
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }
    .meetings-container button { touch-action: manipulation; }

    /* Ambient mesh canvas */
    .mt-mesh {
        position: fixed;
        inset: 0;
        z-index: -1;
        pointer-events: none;
        overflow: hidden;
    }
    .mt-blob {
        position: absolute;
        border-radius: 50%;
        filter: blur(100px);
        opacity: 0.62;
        animation: mt-pulse 14s infinite alternate cubic-bezier(0.4, 0, 0.2, 1);
        will-change: transform;
    }
    .mt-blob-1 { top: -12%; left: 20%; width: 50vw; height: 50vw; background: radial-gradient(circle, rgba(56,189,248,0.38) 0%, rgba(56,189,248,0) 70%); animation-duration: 16s; }
    .mt-blob-2 { top: 35%; right: -8%; width: 44vw; height: 44vw; background: radial-gradient(circle, rgba(99,102,241,0.22) 0%, rgba(99,102,241,0) 70%); animation-duration: 20s; animation-delay: -3s; }
    .mt-blob-3 { bottom: -15%; left: 5%; width: 48vw; height: 48vw; background: radial-gradient(circle, rgba(14,165,233,0.26) 0%, rgba(14,165,233,0) 70%); animation-duration: 22s; animation-delay: -6s; }
    .mt-grid {
        position: absolute; inset: 0;
        background-image:
            linear-gradient(rgba(234,88,12,0.05) 1px, transparent 1px),
            linear-gradient(90deg, rgba(234,88,12,0.05) 1px, transparent 1px);
        background-size: 48px 48px;
        mask-image: radial-gradient(ellipse at center, #000 15%, transparent 80%);
        -webkit-mask-image: radial-gradient(ellipse at center, #000 15%, transparent 80%);
    }
    @keyframes mt-pulse {
        0% { transform: scale(1) translate(0, 0); }
        50% { transform: scale(1.1) translate(-22px, 28px); }
        100% { transform: scale(0.94) translate(28px, -18px); }
    }

    /* Alerts */
    .mt-alert {
        display: flex; align-items: flex-start; gap: 12px;
        margin-bottom: 20px; padding: 14px 18px; border-radius: 16px;
        background: var(--mt-surface-glass); border: 1px solid var(--mt-border);
        box-shadow: var(--mt-shadow-subtle);
        font-size: 0.92rem; font-weight: 600; line-height: 1.45;
    }
    .mt-alert svg { flex-shrink: 0; margin-top: 1px; }
    .mt-alert-error { border-left: 5px solid var(--mt-rose); color: var(--mt-rose); }
    .mt-alert-success { border-left: 5px solid var(--mt-emerald); color: var(--mt-emerald); }

    /* Hero */
    .meetings-hero {
        background: var(--mt-surface-glass);
        backdrop-filter: blur(28px); -webkit-backdrop-filter: blur(28px);
        border: 1px solid var(--mt-border);
        border-radius: 24px;
        padding: 32px 36px;
        box-shadow: var(--mt-shadow-card);
        margin-bottom: 28px;
        position: relative; overflow: hidden;
    }
    .meetings-hero::before, .mt-card::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px;
        background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1);
    }
    .hero-meta-badges { display: flex; align-items: center; gap: 8px; margin-bottom: 12px; flex-wrap: wrap; }
    .hero-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.4rem, 5.6vw, 2rem);
        font-weight: 800; color: var(--mt-text-heading);
        letter-spacing: -0.03em; line-height: 1.2; margin: 0 0 8px;
    }
    .hero-desc { font-size: clamp(0.88rem, 3.4vw, 0.95rem); color: var(--mt-text-muted); line-height: 1.55; margin: 0; }
    .hero-empty { text-align: center; padding: 56px 24px; }
    .hero-empty-icon {
        width: 68px; height: 68px; border-radius: 50%;
        background: rgba(234,88,12,0.08); border: 1px solid rgba(234,88,12,0.2);
        display: flex; align-items: center; justify-content: center;
        margin: 0 auto 18px; color: var(--mt-primary);
    }
    .hero-empty .hero-desc { max-width: 440px; margin: 0 auto 20px; }

    /* Layout: only 2 columns when each column can be at least 460px wide */
    .meetings-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(min(100%, 460px), 1fr));
        gap: 24px;
        margin-bottom: 28px;
        align-items: start;
    }

    /* Cards */
    .mt-card {
        background: var(--mt-surface-glass);
        backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
        border: 1px solid var(--mt-border);
        border-radius: 22px;
        padding: 28px 30px;
        box-shadow: var(--mt-shadow-card);
        position: relative; overflow: hidden; min-width: 0;
        transition: transform 0.28s cubic-bezier(0.16,1,0.3,1), box-shadow 0.28s cubic-bezier(0.16,1,0.3,1), border-color 0.28s ease;
    }
    @media (hover: hover) {
        .mt-card:hover { transform: translateY(-2px); box-shadow: var(--mt-shadow-hover); border-color: rgba(234,88,12,0.3); }
    }
    .mt-card-header {
        display: flex; justify-content: space-between; align-items: center;
        gap: 10px 14px; flex-wrap: wrap;
        margin-bottom: 20px; padding-bottom: 14px;
        border-bottom: 1px solid var(--mt-border-subtle);
    }
    .mt-card-header h3 {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.02rem, 4.4vw, 1.25rem);
        font-weight: 800; color: var(--mt-text-heading);
        display: flex; align-items: center; gap: 10px; margin: 0; min-width: 0;
    }
    .mt-card-header h3 svg { flex-shrink: 0; }

    .item-stream { display: flex; flex-direction: column; gap: 14px; }

    /* Meeting tiles */
    .meeting-tile, .action-tile, .feedback-tile {
        background: rgba(255,255,255,0.72);
        border: 1px solid var(--mt-border-subtle);
        border-radius: 16px;
        box-shadow: var(--mt-shadow-subtle);
        transition: background 0.24s ease, border-color 0.24s ease, transform 0.24s cubic-bezier(0.16,1,0.3,1), box-shadow 0.24s ease;
        min-width: 0;
    }
    @media (hover: hover) {
        .meeting-tile:hover, .action-tile:hover, .feedback-tile:hover {
            background: #fff; border-color: rgba(234,88,12,0.35);
            transform: translateY(-1.5px); box-shadow: var(--mt-shadow-hover);
        }
    }
    .meeting-tile { padding: 18px 20px; }
    .meeting-tile-top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; flex-wrap: wrap; gap: 8px; }
    .meeting-date-badge {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.95rem; font-weight: 800; color: var(--mt-text-heading);
        display: flex; align-items: center; gap: 6px;
    }
    .meeting-date-badge svg { flex-shrink: 0; }
    .meeting-guide { font-size: 0.78rem; color: var(--mt-text-muted); margin-bottom: 8px; }
    .meeting-agenda { font-size: 0.9rem; color: var(--mt-primary-dark); margin-bottom: 8px; line-height: 1.5; }
    .meeting-agenda strong { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); color: var(--mt-text-heading); font-weight: 700; }
    .meeting-venue { font-size: 0.82rem; color: var(--mt-text-muted); display: flex; align-items: flex-start; gap: 6px; margin-bottom: 8px; line-height: 1.5; }
    .meeting-venue svg { flex-shrink: 0; margin-top: 3px; }
    .meeting-venue a { color: var(--mt-primary); text-decoration: underline; font-weight: 700; word-break: break-all; }
    .meeting-minutes-box {
        font-size: 0.88rem; color: var(--mt-text-body);
        background: rgba(240,249,255,0.7); border: 1px solid var(--mt-border-subtle);
        padding: 12px 16px; border-radius: 12px; margin-top: 10px; line-height: 1.6;
    }
    .meeting-minutes-box strong {
        color: var(--mt-text-heading); font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-weight: 700; display: block; margin-bottom: 4px;
        font-size: 0.78rem; text-transform: uppercase; letter-spacing: 0.04em;
    }

    /* Action summary meter */
    .action-meter { margin: -4px 0 16px; }
    .action-meter-meta { display: flex; justify-content: space-between; font-size: 0.78rem; font-weight: 600; color: var(--mt-text-muted); margin-bottom: 6px; }
    .action-meter-track { height: 8px; border-radius: 100px; background: rgba(186,230,253,0.5); overflow: hidden; }
    .action-meter-fill { height: 100%; border-radius: 100px; background: linear-gradient(90deg, #EA580C, #38bdf8); transition: width 0.6s cubic-bezier(0.16,1,0.3,1); }
    .action-meter-fill.complete { background: linear-gradient(90deg, #059669, #34d399); }

    /* Action tiles */
    .action-tile { padding: 16px 18px; display: flex; justify-content: space-between; align-items: center; gap: 16px; }
    .action-tile.is-done { background: rgba(248,250,252,0.65); border-color: rgba(226,232,240,0.85); }
    .action-body { flex: 1 1 auto; min-width: 0; }
    .action-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.94rem; font-weight: 700; color: var(--mt-text-heading);
        line-height: 1.4; margin-bottom: 6px;
    }
    .action-tile.is-done .action-title { color: var(--mt-text-muted); text-decoration: line-through; }
    .action-meta { font-size: 0.78rem; color: var(--mt-text-muted); display: flex; align-items: center; gap: 4px 8px; flex-wrap: wrap; }
    .action-meta strong { color: var(--mt-text-heading); }
    .action-meta .due { color: var(--mt-primary-dark); }
    .action-form { margin: 0; flex-shrink: 0; }

    .btn-toggle-action {
        display: inline-flex; align-items: center; justify-content: center; gap: 6px;
        min-height: 42px; padding: 8px 16px;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.82rem; font-weight: 700;
        border-radius: 12px; border: 1px solid transparent;
        cursor: pointer; text-decoration: none; white-space: nowrap;
        transition: transform 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
        user-select: none; -webkit-user-select: none;
    }
    .btn-toggle-action:active { transform: scale(0.97); }
    .btn-toggle-action:focus-visible { outline: 3px solid rgba(56,189,248,0.6); outline-offset: 2px; }
    .btn-toggle-done { background: linear-gradient(135deg, #059669, #047857); color: #fff; box-shadow: 0 3px 10px rgba(5,150,105,0.25); }
    .btn-toggle-reopen { background: rgba(255,255,255,0.95); color: var(--mt-text-muted); border-color: var(--mt-border-subtle); box-shadow: var(--mt-shadow-subtle); }
    @media (hover: hover) {
        .btn-toggle-done:hover { transform: translateY(-1px); box-shadow: 0 5px 14px rgba(5,150,105,0.4); }
        .btn-toggle-reopen:hover { background: #fff; color: var(--mt-primary); border-color: rgba(234,88,12,0.35); transform: translateY(-1px); }
    }

    /* Feedback */
    .feedback-tile { padding: 20px 22px; }
    .feedback-tile.is-critical { border-left: 5px solid var(--mt-rose); background: rgba(255,241,242,0.5); }
    .feedback-top-bar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; flex-wrap: wrap; gap: 8px 12px; }
    .feedback-tags { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .feedback-date { font-size: 0.78rem; color: var(--mt-text-muted); font-weight: 600; }
    .feedback-guide { font-size: 0.78rem; color: var(--mt-text-muted); margin-bottom: 8px; }
    .feedback-body { font-size: 0.92rem; color: var(--mt-text-body); line-height: 1.65; }

    /* Pills */
    .status-pill {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em;
        padding: 6px 11px; border-radius: 100px;
        display: inline-flex; align-items: center; gap: 5px; line-height: 1;
    }
    .pill-conducted { background: rgba(5,150,105,0.1); color: var(--mt-emerald); border: 1px solid rgba(5,150,105,0.25); }
    .pill-scheduled { background: rgba(234,88,12,0.1); color: var(--mt-primary); border: 1px solid rgba(234,88,12,0.25); }
    .pill-critical { background: rgba(225,29,72,0.1); color: var(--mt-rose); border: 1px solid rgba(225,29,72,0.25); }
    .pill-neutral { background: rgba(100,116,139,0.1); color: var(--mt-text-muted); border: 1px solid rgba(100,116,139,0.2); }

    .empty-state-notice { text-align: center; padding: 34px 16px; color: var(--mt-text-muted); font-size: 0.9rem; line-height: 1.55; }

    /* =============================================================
       Responsive
       ============================================================= */
    @media (max-width: 900px) {
        .meetings-hero { padding: 26px 26px; margin-bottom: 22px; }
        .mt-card { padding: 24px 22px; }
        .meetings-grid { gap: 20px; margin-bottom: 20px; }
    }

    /* Phones */
    @media (max-width: 720px) {
        /* Lighter effects: smoother scrolling + better battery on Android */
        .mt-blob { filter: blur(60px); opacity: 0.5; animation: none; }
        .mt-grid { background-size: 36px 36px; }
        .meetings-hero, .mt-card { backdrop-filter: blur(14px); -webkit-backdrop-filter: blur(14px); }

        .meetings-hero { padding: 22px 18px; border-radius: 20px; margin-bottom: 18px; }
        .hero-empty { padding: 40px 18px; }
        .meetings-grid { gap: 16px; margin-bottom: 16px; }
        .mt-card { padding: 18px 14px; border-radius: 20px; }
        .mt-card-header { margin-bottom: 16px; padding-bottom: 12px; }
        .item-stream { gap: 12px; }

        .meeting-tile { padding: 14px 14px; }
        .meeting-minutes-box { padding: 12px 14px; }

        .action-tile { flex-direction: column; align-items: stretch; gap: 12px; padding: 14px 14px; }
        .action-form { width: 100%; }
        .btn-toggle-action { width: 100%; min-height: 48px; font-size: 0.9rem; }

        .feedback-tile { padding: 16px 14px; }
        .feedback-top-bar { flex-direction: column; align-items: flex-start; gap: 8px; }
    }

    @media (max-width: 400px) {
        .mt-card { padding: 16px 12px; }
        .meeting-date-badge { font-size: 0.9rem; }
        .status-pill { font-size: 0.68rem; padding: 5px 9px; }
    }

    @media (prefers-reduced-motion: reduce) {
        .mt-blob { animation: none; }
        .mt-card, .meeting-tile, .action-tile, .feedback-tile, .btn-toggle-action, .action-meter-fill { transition: none; }
    }
</style>

<!-- Ambient Luminous Mesh Backdrop -->
<div class="mt-mesh" aria-hidden="true">
    <div class="mt-grid"></div>
    <div class="mt-blob mt-blob-1"></div>
    <div class="mt-blob mt-blob-2"></div>
    <div class="mt-blob mt-blob-3"></div>
</div>

<div class="meetings-container">
    <?php if ($error): ?>
        <div class="mt-alert mt-alert-error" role="alert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="mt-alert mt-alert-success" role="status">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M5 13l4 4L19 7"/></svg>
            <span><?= htmlspecialchars($success) ?></span>
        </div>
    <?php endif; ?>

    <?php if (!$project): ?>
        <div class="meetings-hero hero-empty">
            <div class="hero-empty-icon">
                <svg width="32" height="32" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
            </div>
            <h3 class="hero-title">No Project Assigned</h3>
            <p class="hero-desc">
                You must be enrolled in an active Capstone squad with an approved project proposal to view scheduled meetings and guidance.
            </p>
            <a href="proposal.php" class="btn btn-primary">Submit Project Proposal &rarr;</a>
        </div>
    <?php else: ?>
        <!-- Hero Header -->
        <div class="meetings-hero">
            <div class="hero-meta-badges">
                <span class="badge badge-info"><?= htmlspecialchars($project['project_code']) ?></span>
                <span class="badge badge-secondary"><?= count($meetings) ?> Sessions Logged</span>
                <span class="badge badge-secondary"><?= $actionTotal ?> Action Items</span>
            </div>
            <h1 class="hero-title">Guide Mentorship Meetings &amp; Feedback Center</h1>
            <p class="hero-desc">
                Coordinate supervision discussions, track post-meeting actionable deliverables, and review faculty guidance trails.
            </p>
        </div>

        <!-- Meetings & Action Items -->
        <?php if (!empty($evaluatorReviews)): ?>
            <div class="mt-card" style="margin-bottom: 24px;">
                <div class="mt-card-header">
                    <h3>
                        <svg width="22" height="22" fill="none" stroke="var(--mt-primary)" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <span>Evaluator Review Meetings</span>
                    </h3>
                    <span class="status-pill pill-neutral"><?= count($evaluatorReviews) ?> Scheduled</span>
                </div>

                <div class="item-stream">
                    <?php foreach ($evaluatorReviews as $rev): ?>
                        <?php $revStatusClass = ($rev['status'] ?? '') === 'completed' ? 'pill-conducted' : 'pill-scheduled'; ?>
                        <div class="meeting-tile">
                            <div class="meeting-tile-top">
                                <div class="meeting-date-badge">
                                    <svg width="16" height="16" fill="none" stroke="var(--mt-primary)" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                    <span><?= !empty($rev['scheduled_datetime']) ? date('d M Y, h:i A', strtotime((string)$rev['scheduled_datetime'])) : 'Date & Time TBA' ?></span>
                                </div>
                                <span class="status-pill <?= $revStatusClass ?>"><?= htmlspecialchars(ucfirst((string)($rev['status'] ?? 'assigned'))) ?></span>
                            </div>

                            <div class="meeting-guide" style="font-weight:700; color:var(--mt-heading);">
                                <?= htmlspecialchars((string)$rev['round_name']) ?> &mdash; Evaluator: <?= htmlspecialchars((string)$rev['evaluator_name']) ?>
                            </div>
                            <?php if (!empty($rev['venue'])): ?>
                                <?php
                                    $venueRaw = trim((string)$rev['venue']);
                                    $isVenueUrl = (bool)preg_match('/^https?:\/\/\S+$/i', $venueRaw);
                                ?>
                                <div style="font-size:0.84rem; color:var(--mt-muted); margin-top:4px;">
                                    Venue:
                                    <?php if ($isVenueUrl): ?>
                                        <a href="<?= htmlspecialchars($venueRaw, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="color:var(--mt-primary); font-weight:700; text-decoration:underline;"><?= htmlspecialchars($venueRaw) ?></a>
                                    <?php else: ?>
                                        <strong><?= htmlspecialchars($venueRaw) ?></strong>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="meetings-grid">
            <!-- Meetings -->
            <div class="mt-card">
                <div class="mt-card-header">
                    <h3>
                        <svg width="22" height="22" fill="none" stroke="var(--mt-primary)" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                        <span>Supervision Meetings</span>
                    </h3>
                    <span class="status-pill pill-neutral"><?= count($meetings) ?> Total</span>
                </div>

                <div class="item-stream">
                    <?php if (empty($meetings)): ?>
                        <div class="empty-state-notice">
                            No mentoring sessions logged yet. Your faculty guide will schedule and record meeting summaries here.
                        </div>
                    <?php else: ?>
                        <?php foreach ($meetings as $m): ?>
                            <?php $statusClass = $m['status'] === 'conducted' ? 'pill-conducted' : 'pill-scheduled'; ?>
                            <div class="meeting-tile">
                                <div class="meeting-tile-top">
                                    <div class="meeting-date-badge">
                                        <svg width="16" height="16" fill="none" stroke="var(--mt-primary)" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                        <span><?= date('d M Y, h:i A', strtotime($m['meeting_date'])) ?></span>
                                    </div>
                                    <span class="status-pill <?= $statusClass ?>"><?= htmlspecialchars(ucfirst((string)$m['status'])) ?></span>
                                </div>

                                <?php if (!empty($m['guide_name'])): ?>
                                    <div class="meeting-guide">With <?= htmlspecialchars($m['guide_name']) ?></div>
                                <?php endif; ?>

                                <div class="meeting-agenda">
                                    <strong>Agenda:</strong>
                                    <?= htmlspecialchars((string)($m['agenda'] ?? '')) ?>
                                </div>

                                <?php if (!empty($m['location_or_link'])): ?>
                                    <?php
                                        $loc = trim((string)$m['location_or_link']);
                                        $isLink = filter_var($loc, FILTER_VALIDATE_URL) !== false && preg_match('/^https?:\/\//i', $loc) === 1;
                                    ?>
                                    <div class="meeting-venue">
                                        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                                        <span>Venue / Link:
                                            <?php if ($isLink): ?>
                                                <a href="<?= htmlspecialchars($loc) ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars($loc) ?></a>
                                            <?php else: ?>
                                                <strong><?= htmlspecialchars($loc) ?></strong>
                                            <?php endif; ?>
                                        </span>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($m['summary'])): ?>
                                    <div class="meeting-minutes-box">
                                        <strong>Minutes of Meeting</strong>
                                        <?= nl2br(htmlspecialchars($m['summary'])) ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Action Items -->
            <div class="mt-card">
                <div class="mt-card-header">
                    <h3>
                        <svg width="22" height="22" fill="none" stroke="var(--mt-emerald)" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <span>Meeting Action Items</span>
                    </h3>
                    <span class="status-pill pill-neutral"><?= $actionTotal ?> Items</span>
                </div>

                <?php if ($actionTotal > 0): ?>
                    <div class="action-meter">
                        <div class="action-meter-meta">
                            <span><?= $actionDone ?> of <?= $actionTotal ?> completed</span>
                            <span><?= $actionPct ?>%</span>
                        </div>
                        <div class="action-meter-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $actionPct ?>">
                            <div class="action-meter-fill <?= $actionPct === 100 ? 'complete' : '' ?>" style="width:<?= $actionPct ?>%;"></div>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="item-stream">
                    <?php if (empty($actionItems)): ?>
                        <div class="empty-state-notice">
                            No open action items assigned from recent supervision meetings.
                        </div>
                    <?php else: ?>
                        <?php foreach ($actionItems as $act): ?>
                            <?php $isDone = $act['status'] === 'completed'; ?>
                            <div class="action-tile <?= $isDone ? 'is-done' : '' ?>">
                                <div class="action-body">
                                    <div class="action-title"><?= htmlspecialchars((string)$act['action_item']) ?></div>
                                    <div class="action-meta">
                                        <span>Assignee: <strong><?= htmlspecialchars($act['assigned_name'] ?? 'Squad') ?></strong></span>
                                        <span aria-hidden="true">&bull;</span>
                                        <span>Due: <strong class="due"><?= !empty($act['due_date']) ? date('M d, Y', strtotime($act['due_date'])) : 'Next Meeting' ?></strong></span>
                                    </div>
                                </div>

                                <?php if ($isLeader): ?>
                                    <form method="POST" action="meetings.php" class="action-form">
                                        <?= Csrf::input() ?>
                                        <input type="hidden" name="action_id" value="<?= (int)$act['id'] ?>">
                                        <input type="hidden" name="status" value="<?= $isDone ? 'open' : 'completed' ?>">
                                        <button type="submit" class="btn-toggle-action <?= $isDone ? 'btn-toggle-reopen' : 'btn-toggle-done' ?>">
                                            <?php if ($isDone): ?>
                                                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                                                <span>Re-open</span>
                                            <?php else: ?>
                                                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                                <span>Mark Done</span>
                                            <?php endif; ?>
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span class="status-badge <?= $isDone ? 'status-approved' : 'status-neutral' ?>">
                                        <?= $isDone ? 'Done' : 'Open' ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Faculty Mentor Feedback Trail -->
        <div class="mt-card">
            <div class="mt-card-header">
                <h3>
                    <svg width="22" height="22" fill="none" stroke="var(--mt-indigo)" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M7 8h10M7 12h4m1 8l-4-4H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-3l-4 4z"/></svg>
                    <span>Faculty Mentor Feedback Trail</span>
                </h3>
                <span class="status-pill pill-neutral"><?= count($feedbackList) ?> Logs</span>
            </div>

            <div class="item-stream">
                <?php if (empty($feedbackList)): ?>
                    <div class="empty-state-notice">
                        No formal feedback or alerts recorded yet by your faculty guide.
                    </div>
                <?php else: ?>
                    <?php foreach ($feedbackList as $fb): ?>
                        <div class="feedback-tile <?= !empty($fb['is_critical']) ? 'is-critical' : '' ?>">
                            <div class="feedback-top-bar">
                                <div class="feedback-tags">
                                    <span class="status-pill pill-neutral"><?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$fb['feedback_type']))) ?></span>
                                    <?php if (!empty($fb['is_critical'])): ?>
                                        <span class="status-pill pill-critical">Immediate Attention Required</span>
                                    <?php endif; ?>
                                </div>
                                <span class="feedback-date"><?= date('d M Y, h:i A', strtotime($fb['created_at'])) ?></span>
                            </div>

                            <?php if (!empty($fb['guide_name'])): ?>
                                <div class="feedback-guide">From <?= htmlspecialchars($fb['guide_name']) ?></div>
                            <?php endif; ?>

                            <div class="feedback-body"><?= nl2br(htmlspecialchars((string)$fb['content'])) ?></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>