<?php
/**
 * Capstone Nexus - Student Final Submission & Defense (student/final_submission.php)
 * Module 12: Final thesis deliverables submission, required document verification,
 * defense readiness checklist, and coordinator/faculty sign-off statuses.
 *
 * v4 layout (aligned, Android-first):
 * - Desktop: two-column grid -> checklist + submission form (left), sticky readiness panel (right)
 * - Phones: readiness summary first, horizontal journey, stacked checklist rows,
 *   sticky submit bar that clears the floating bottom dock, bottom-sheet confirmation
 * - Orange / charcoal theme, safe-area aware, 16px inputs, light effects on phones
 * - Server-side readiness enforcement
 */

declare(strict_types=1);

$pageTitle = 'Final Submission & Defense Approval';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Notifications\NotificationManager;

Auth::requireRole('student');

$studentId = Auth::id();
$error = $_SESSION['flash_error'] ?? null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);
$project = null;
$uploadedCategories = [];

try {
    $pdo = Database::getConnection();

    // Fetch project
    $stmtPrj = $pdo->prepare("
        SELECT p.*, t.team_name, tm.role_in_team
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

        // Categories present in documents
        $stmtCats = $pdo->prepare("SELECT DISTINCT category FROM documents WHERE project_id = :pid");
        $stmtCats->execute([':pid' => $projectId]);
        $uploadedCategories = $stmtCats->fetchAll(PDO::FETCH_COLUMN);

        $postReady = in_array('srs', $uploadedCategories, true)
            && in_array('source_code_archive', $uploadedCategories, true)
            && in_array('final_thesis', $uploadedCategories, true);

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Csrf::enforce();

            if ($project['role_in_team'] !== 'leader') {
                $error = 'Authorization Denied: Only the team leader can sign off and submit the final capstone package.';
            } elseif (($project['final_submission_status'] ?? '') === 'accepted') {
                $error = 'Final submission has already been approved and signed off by the coordinator.';
            } elseif (!$postReady) {
                $error = 'All mandatory checklist items (SRS, source code archive, final thesis) must be uploaded before submitting.';
            } else {
                $notes = trim((string)($_POST['final_submission_notes'] ?? ''));

                $stmtSub = $pdo->prepare("
                    UPDATE projects
                    SET final_submission_status = 'submitted',
                        final_submitted_at = CURRENT_TIMESTAMP,
                        final_submission_notes = :notes,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = :pid
                ");
                $stmtSub->execute([':notes' => $notes, ':pid' => $projectId]);

                Auth::logAudit('FINAL_SUBMISSION_POSTED', 'projects', $projectId, [
                    'submitted_by' => $studentId,
                    'notes'        => $notes
                ]);

                // Notify coordinator & guide
                $stmtGuide = $pdo->prepare("SELECT faculty_id FROM guide_allocations WHERE project_id = :pid AND status = 'active'");
                $stmtGuide->execute([':pid' => $projectId]);
                $guideId = $stmtGuide->fetchColumn();
                if ($guideId) {
                    NotificationManager::notify((int)$guideId, "Final Deliverable Package Submitted", "Team {$project['team_name']} uploaded the final thesis, report, and code bundle.", 'info', 'faculty/projects.php');
                }

                $stmtCoord = $pdo->query("SELECT id FROM users WHERE role_id = 2");
                while ($cid = $stmtCoord->fetchColumn()) {
                    NotificationManager::notify((int)$cid, "Final Capstone Deliverable", "Project {$project['project_code']} submitted for final review & oral defense sign-off.", 'info', 'coordinator/projects.php');
                }

                $success = "Final project package submitted successfully for faculty and coordinator defense approval.";
                // Refresh project state
                $stmtPrj->execute([':sid' => $studentId]);
                $project = $stmtPrj->fetch();
            }
        
            if ($success !== null) { $_SESSION['flash_success'] = $success; }
            if ($error !== null) { $_SESSION['flash_error'] = $error; }
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
            exit;
        }
    }

} catch (\Throwable $e) {
    error_log("Final submission error: " . $e->getMessage());
    $error = 'System error: Unable to process final capstone package. Please verify database connectivity.';
}

/* ---------- View helpers & derived state ---------- */
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$finalStatus = (string)($project['final_submission_status'] ?? 'pending');
$isLeader = $project && ($project['role_in_team'] ?? '') === 'leader';
$hasSRS = in_array('srs', $uploadedCategories, true);
$hasCode = in_array('source_code_archive', $uploadedCategories, true);
$hasThesis = in_array('final_thesis', $uploadedCategories, true);
$isReady = $hasSRS && $hasCode && $hasThesis;
$readyCount = ($hasSRS ? 1 : 0) + ($hasCode ? 1 : 0) + ($hasThesis ? 1 : 0);
$readinessPercentage = (int)round(($readyCount / 3) * 100);
$canSubmit = $isReady && $isLeader;

$statusClass = match($finalStatus) {
    'accepted' => 'is-accepted',
    'submitted' => 'is-submitted',
    default => 'is-pending'
};

// Journey: index of the active step; steps before it are done (4 = all complete)
if ($finalStatus === 'accepted') {
    $journeyActive = 4;
} elseif ($finalStatus === 'submitted') {
    $journeyActive = 2;
} elseif ($isReady) {
    $journeyActive = 1;
} else {
    $journeyActive = 0;
}
$journey = [
    ['Documents', 'Upload SRS, source ZIP & thesis'],
    ['Submit',    'Team leader transmits the package'],
    ['Review',    'Faculty & coordinator review'],
    ['Accepted',  'Defense sign-off complete'],
];

$checklist = [
    ['ok' => $hasSRS,    'title' => 'System Requirements (SRS)',  'desc' => 'IEEE formal architecture, requirements, and use-case specifications.',        'cta' => 'Upload SRS',        'icon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
    ['ok' => $hasCode,   'title' => 'Source Code Archive (.ZIP)', 'desc' => 'Complete runnable project codebase, schema migrations, and documentation.',  'cta' => 'Upload Source ZIP', 'icon' => 'M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4'],
    ['ok' => $hasThesis, 'title' => 'Final Thesis & Report',      'desc' => 'Comprehensive project report, testing benchmarks, and faculty certificates.', 'cta' => 'Upload Thesis PDF', 'icon' => 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253'],
];
require_once __DIR__ . '/../includes/header.php';
?>

<style>
    /* -------------------------------------------------------------
       Final Submission v4 - light glass, orange/charcoal, aligned grid
       ------------------------------------------------------------- */
    .fs-page {
        --fs-glass: rgba(255, 255, 255, 0.86);
        --fs-border: rgba(255, 255, 255, 0.95);
        --fs-line: #E4E4E7;
        --fs-heading: #18181B;
        --fs-body: #52525B;
        --fs-muted: #71717A;
        --fs-primary: #EA580C;
        --fs-primary-dark: #C2410C;
        --fs-orange-bg: #FFF7ED;
        --fs-emerald: #16A34A;
        --fs-amber: #D97706;
        --fs-rose: #DC2626;
        --fs-shadow: 0 20px 45px -14px rgba(24, 24, 27, 0.14), 0 0 0 1px rgba(255, 255, 255, 0.95);
        --fs-shadow-sm: 0 4px 16px -4px rgba(24, 24, 27, 0.09);
        --fs-dock-offset: calc(86px + env(safe-area-inset-bottom, 0px)); /* clears the floating bottom dock */

        max-width: 1180px; width: 100%; margin: 0 auto; position: relative;
        color: var(--fs-body);
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%; text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }
    .fs-page, .fs-page *, .fs-page *::before, .fs-page *::after,
    .fs-sheet-backdrop, .fs-sheet-backdrop *, .fs-sheet-backdrop *::before, .fs-sheet-backdrop *::after { box-sizing: border-box; }
    .fs-page button, .fs-page a, .fs-page textarea { touch-action: manipulation; }

    /* ---------- Alerts ---------- */
    .fs-alert {
        display: flex; align-items: flex-start; gap: 12px;
        margin-bottom: 18px; padding: 14px 16px; border-radius: 16px;
        background: var(--fs-glass); border: 1px solid var(--fs-line);
        box-shadow: var(--fs-shadow-sm); font-size: 0.92rem; font-weight: 600; line-height: 1.45;
    }
    .fs-alert svg { flex-shrink: 0; margin-top: 1px; }
    .fs-alert.error { border-left: 5px solid var(--fs-rose); color: #B91C1C; }
    .fs-alert.success { border-left: 5px solid var(--fs-emerald); color: #15803D; }

    /* ---------- Shared card shell ---------- */
    .fs-hero, .fs-card {
        position: relative;
        background: var(--fs-glass);
        -webkit-backdrop-filter: blur(24px); backdrop-filter: blur(24px);
        border: 1px solid var(--fs-border); border-radius: 24px;
        box-shadow: var(--fs-shadow);
    }
    .fs-hero::before, .fs-card.has-bar::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px; border-radius: 24px 24px 0 0;
        background: linear-gradient(90deg, #EA580C, #F59E0B, #38bdf8);
    }

    /* ---------- Hero ---------- */
    .fs-hero { padding: 30px 34px; margin-bottom: 22px; }
    .fs-chips { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 14px; }
    .fs-title {
        font-family: var(--font-app); font-size: clamp(1.45rem, 5.6vw, 2rem); font-weight: 800;
        letter-spacing: -0.03em; line-height: 1.2; color: var(--fs-heading); margin: 0 0 8px;
    }
    .fs-desc { margin: 0; max-width: 760px; font-size: clamp(0.88rem, 3.5vw, 0.96rem); line-height: 1.6; color: var(--fs-muted); }

    .fs-status {
        display: inline-flex; align-items: center; gap: 7px; white-space: nowrap;
        font-size: 0.72rem; font-weight: 800; letter-spacing: 0.06em; text-transform: uppercase;
        padding: 7px 13px; border-radius: 100px; line-height: 1;
    }
    .fs-status::before { content: ''; width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
    .fs-status.is-accepted { background: rgba(22,163,74,0.12); color: var(--fs-emerald); border: 1px solid rgba(22,163,74,0.3); }
    .fs-status.is-submitted { background: rgba(234,88,12,0.12); color: var(--fs-primary); border: 1px solid rgba(234,88,12,0.3); }
    .fs-status.is-pending { background: rgba(217,119,6,0.12); color: var(--fs-amber); border: 1px solid rgba(217,119,6,0.3); }

    .fs-hero-empty { text-align: center; padding: 52px 22px; }
    .fs-hero-empty .fs-desc { margin: 0 auto 20px; max-width: 440px; }
    .fs-empty-icon {
        width: 68px; height: 68px; border-radius: 50%; margin: 0 auto 16px;
        display: flex; align-items: center; justify-content: center; color: var(--fs-primary);
        background: var(--fs-orange-bg); border: 1px solid rgba(234,88,12,0.22);
    }

    /* ---------- Page grid ---------- */
    .fs-layout {
        display: grid; gap: 22px; align-items: start;
        grid-template-columns: minmax(0, 1fr) 340px;
        grid-template-areas: "main aside";
    }
    .fs-main { grid-area: main; display: flex; flex-direction: column; gap: 22px; min-width: 0; }
    .fs-aside { grid-area: aside; position: sticky; top: 96px; min-width: 0; }

    /* ---------- Card header ---------- */
    .fs-card { padding: 28px 30px; }
    .fs-card-head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 6px 14px; margin-bottom: 20px; padding-bottom: 14px; border-bottom: 1px solid var(--fs-line); }
    .fs-card-title {
        display: flex; align-items: center; gap: 10px; margin: 0; min-width: 0;
        font-family: var(--font-app); font-size: clamp(1.05rem, 4.4vw, 1.25rem); font-weight: 800; letter-spacing: -0.01em; color: var(--fs-heading);
    }
    .fs-card-title svg { flex-shrink: 0; }
    .fs-card-sub { font-size: 0.82rem; color: var(--fs-muted); }

    /* ---------- Readiness aside ---------- */
    .fs-aside-card { padding: 26px 24px; }
    .fs-aside-top { display: flex; flex-direction: column; align-items: center; text-align: center; gap: 12px; padding-bottom: 22px; margin-bottom: 22px; border-bottom: 1px solid var(--fs-line); }
    .fs-ring { position: relative; width: 128px; height: 128px; flex-shrink: 0; }
    .fs-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); }
    .fs-ring-track { fill: none; stroke: rgba(212,212,216,0.6); stroke-width: 9; }
    .fs-ring-fill { fill: none; stroke-width: 9; stroke-linecap: round; animation: fsRing 1s cubic-bezier(0.16,1,0.3,1) both; }
    @keyframes fsRing { from { stroke-dasharray: 0 100; } }
    .fs-ring-text { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; }
    .fs-ring-pct { font-family: var(--font-app); font-size: 1.75rem; font-weight: 800; color: var(--fs-heading); line-height: 1; letter-spacing: -0.02em; }
    .fs-ring-sub { font-size: 0.66rem; font-weight: 800; letter-spacing: 0.06em; text-transform: uppercase; color: var(--fs-muted); margin-top: 5px; }
    .fs-aside-kicker { font-size: 0.7rem; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; color: var(--fs-muted); }
    .fs-aside-line { font-family: var(--font-app); font-size: 1.02rem; font-weight: 800; color: var(--fs-heading); line-height: 1.3; margin-top: 2px; }
    .fs-aside-sub { font-size: 0.82rem; color: var(--fs-muted); margin-top: 3px; line-height: 1.45; }

    /* Journey (vertical in aside, horizontal on small screens) */
    .fs-journey { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; }
    .fs-step { position: relative; display: flex; align-items: flex-start; gap: 14px; padding-bottom: 20px; min-width: 0; }
    .fs-step:last-child { padding-bottom: 0; }
    .fs-step:not(:last-child)::after {
        content: ''; position: absolute; left: 16.5px; top: 36px; bottom: 0; width: 3px; border-radius: 3px; background: rgba(212,212,216,0.7);
    }
    .fs-step.done:not(:last-child)::after { background: linear-gradient(#16A34A, #4ade80); }
    .fs-step-dot {
        width: 36px; height: 36px; flex-shrink: 0; border-radius: 50%; position: relative; z-index: 1;
        display: flex; align-items: center; justify-content: center;
        font-family: var(--font-app); font-size: 0.86rem; font-weight: 800;
        background: #fff; color: var(--fs-muted); border: 2px solid #D4D4D8;
    }
    .fs-step.done .fs-step-dot { background: linear-gradient(135deg, #16A34A, #15803D); color: #fff; border-color: transparent; box-shadow: 0 4px 12px rgba(22,163,74,0.3); }
    .fs-step.active .fs-step-dot { background: linear-gradient(135deg, #F97316, #C2410C); color: #fff; border-color: transparent; box-shadow: 0 0 0 5px rgba(234,88,12,0.15), 0 4px 12px rgba(234,88,12,0.35); }
    .fs-step-text { padding-top: 1px; min-width: 0; }
    .fs-step-label { display: block; font-size: 0.92rem; font-weight: 700; color: var(--fs-muted); line-height: 1.25; }
    .fs-step-sub { display: block; font-size: 0.78rem; color: var(--fs-muted); line-height: 1.4; margin-top: 2px; }
    .fs-step.done .fs-step-label, .fs-step.active .fs-step-label { color: var(--fs-heading); }

    .fs-role {
        display: flex; align-items: flex-start; gap: 10px; margin-top: 22px; padding: 12px 14px;
        border-radius: 14px; background: rgba(250,250,249,0.9); border: 1px solid var(--fs-line);
        font-size: 0.82rem; line-height: 1.5; color: var(--fs-body);
    }
    .fs-role svg { flex-shrink: 0; margin-top: 2px; }
    .fs-role strong { color: var(--fs-heading); }

    /* ---------- Checklist ---------- */
    .fs-checklist { display: flex; flex-direction: column; gap: 12px; }
    .fs-item {
        display: grid; grid-template-columns: 46px minmax(0, 1fr) 172px; align-items: center; gap: 16px;
        padding: 16px 18px; border-radius: 18px;
        background: rgba(255,255,255,0.85); border: 1px solid var(--fs-line); border-left-width: 5px; box-shadow: var(--fs-shadow-sm);
    }
    .fs-item.ok { border-left-color: var(--fs-emerald); }
    .fs-item.missing { border-left-color: var(--fs-rose); background: rgba(254,242,242,0.55); }
    .fs-item-icon { width: 46px; height: 46px; border-radius: 14px; display: flex; align-items: center; justify-content: center; }
    .fs-item.ok .fs-item-icon { background: rgba(22,163,74,0.12); color: var(--fs-emerald); border: 1px solid rgba(22,163,74,0.25); }
    .fs-item.missing .fs-item-icon { background: rgba(220,38,38,0.09); color: var(--fs-rose); border: 1px solid rgba(220,38,38,0.22); }
    .fs-item-title { font-family: var(--font-app); font-size: 0.98rem; font-weight: 700; color: var(--fs-heading); line-height: 1.3; margin: 0 0 3px; }
    .fs-item-desc { font-size: 0.83rem; line-height: 1.5; color: var(--fs-muted); margin: 0; }
    .fs-item-action { display: flex; }
    .fs-pill, .fs-upload-btn {
        width: 100%; display: inline-flex; align-items: center; justify-content: center; gap: 7px; white-space: nowrap;
        min-height: 44px; padding: 0 14px; border-radius: 12px; line-height: 1;
        font-family: var(--font-app); font-size: 0.82rem; font-weight: 700; text-decoration: none;
    }
    .fs-pill { background: rgba(22,163,74,0.1); color: var(--fs-emerald); border: 1px solid rgba(22,163,74,0.28); text-transform: uppercase; letter-spacing: 0.04em; font-weight: 800; font-size: 0.74rem; }
    .fs-upload-btn { color: #fff; background: linear-gradient(135deg, #F97316, #EA580C 55%, #C2410C); box-shadow: 0 6px 16px rgba(234,88,12,0.32); border: 1px solid rgba(255,255,255,0.3); transition: transform .2s ease, box-shadow .2s ease; }
    .fs-upload-btn:active { transform: scale(0.97); color: #fff; }

    /* ---------- Notes & banners ---------- */
    .fs-note {
        display: flex; align-items: flex-start; gap: 10px; margin-bottom: 18px;
        padding: 12px 14px; border-radius: 14px; font-size: 0.86rem; line-height: 1.5; font-weight: 500;
        background: rgba(250,250,249,0.95); border: 1px solid var(--fs-line); color: var(--fs-body);
    }
    .fs-note svg { flex-shrink: 0; margin-top: 2px; }
    .fs-note.warn { background: var(--fs-orange-bg); border-color: rgba(234,88,12,0.3); }

    .fs-accepted { text-align: center; padding: 30px 22px; border-radius: 22px; background: rgba(240,253,244,0.95); border: 1.5px solid rgba(22,163,74,0.35); box-shadow: 0 10px 30px rgba(22,163,74,0.12); }
    .fs-accepted-icon { width: 66px; height: 66px; border-radius: 50%; margin: 0 auto 16px; font-size: 1.9rem; display: flex; align-items: center; justify-content: center; background: rgba(22,163,74,0.12); border: 2px solid rgba(22,163,74,0.3); box-shadow: 0 6px 18px rgba(22,163,74,0.2); }
    .fs-accepted h4 { font-family: var(--font-app); font-size: clamp(1.2rem, 5.2vw, 1.5rem); font-weight: 800; color: #14532D; margin: 0 0 8px; line-height: 1.25; letter-spacing: -0.02em; }
    .fs-accepted p { font-size: 0.94rem; color: #166534; line-height: 1.6; margin: 0 auto; max-width: 540px; }

    /* ---------- Form ---------- */
    .fs-label-row { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; margin-bottom: 8px; }
    .fs-label { font-family: var(--font-app); font-size: 0.88rem; font-weight: 700; color: var(--fs-heading); }
    .fs-counter { font-size: 0.76rem; font-weight: 600; color: var(--fs-muted); white-space: nowrap; }
    .fs-textarea {
        display: block; width: 100%; min-height: 150px; padding: 14px 16px; resize: vertical;
        font-family: var(--font-app); font-size: 16px; line-height: 1.55; color: var(--fs-heading);
        background: rgba(250,250,249,0.95); border: 1px solid var(--fs-line); border-radius: 16px;
        transition: border-color .2s ease, box-shadow .2s ease, background .2s ease;
        -webkit-appearance: none; appearance: none;
    }
    .fs-textarea:focus { outline: none; background: #fff; border-color: var(--fs-primary); box-shadow: 0 0 0 4px rgba(234,88,12,0.2); }
    .fs-textarea[readonly] { background: rgba(244,244,245,0.9); cursor: not-allowed; }

    .fs-submit-bar { margin-top: 18px; display: flex; align-items: center; justify-content: space-between; gap: 14px 18px; flex-wrap: wrap; }
    .fs-hint { display: flex; align-items: flex-start; gap: 8px; flex: 1 1 260px; min-width: 0; font-size: 0.84rem; font-weight: 600; line-height: 1.45; color: var(--fs-rose); }
    .fs-hint svg { flex-shrink: 0; margin-top: 1px; }
    .fs-submit-btn {
        margin-left: auto;
        display: inline-flex; align-items: center; justify-content: center; gap: 10px;
        min-height: 54px; padding: 0 30px; border-radius: 16px; border: 1px solid rgba(255,255,255,0.3);
        font-family: var(--font-app); font-size: 1rem; font-weight: 700; color: #fff; white-space: nowrap;
        background: linear-gradient(135deg, #F97316, #EA580C 55%, #C2410C); box-shadow: 0 10px 24px rgba(234,88,12,0.4);
        cursor: pointer; user-select: none; -webkit-user-select: none;
        transition: transform .2s ease, box-shadow .2s ease, opacity .2s;
    }
    .fs-submit-btn:active:not(:disabled) { transform: scale(0.98); }
    .fs-submit-btn:disabled { opacity: 0.55; cursor: not-allowed; background: #A1A1AA; box-shadow: none; border-color: transparent; }
    .fs-submit-btn:focus-visible, .fs-upload-btn:focus-visible, .fs-sheet-btn:focus-visible { outline: 3px solid rgba(234,88,12,0.5); outline-offset: 2px; }
    .fs-spinner { display: none; width: 18px; height: 18px; border: 2.5px solid rgba(255,255,255,.4); border-top-color: #fff; border-radius: 50%; animation: fsSpin .7s linear infinite; }
    .is-sending .fs-spinner { display: inline-block; }
    .is-sending .fs-send-icon { display: none; }
    @keyframes fsSpin { to { transform: rotate(360deg); } }

    /* ---------- Confirm sheet ---------- */
    .fs-sheet-backdrop {
        position: fixed; inset: 0; z-index: 1100; display: none; align-items: center; justify-content: center; padding: 16px;
        background: rgba(24,24,27,0.55); -webkit-backdrop-filter: blur(5px); backdrop-filter: blur(5px);
        font-family: var(--font-app, 'Inter', sans-serif);
    }
    .fs-sheet-backdrop.open { display: flex; }
    .fs-sheet {
        width: 100%; max-width: 440px; max-height: calc(100vh - 32px); max-height: calc(100dvh - 32px); overflow-y: auto; overscroll-behavior: contain;
        background: #fff; border: 1px solid var(--fs-line, #E4E4E7); border-radius: 24px; padding: 26px 24px;
        box-shadow: 0 30px 70px rgba(24,24,27,0.3); text-align: center; animation: fsPop .24s cubic-bezier(0.16,1,0.3,1);
    }
    @keyframes fsPop { from { opacity: 0; transform: translateY(12px) scale(0.98); } to { opacity: 1; transform: none; } }
    @keyframes fsSheetUp { from { transform: translateY(100%); } to { transform: none; } }
    .fs-sheet-icon { width: 60px; height: 60px; border-radius: 18px; margin: 0 auto 14px; display: flex; align-items: center; justify-content: center; background: #FFF7ED; border: 1px solid rgba(234,88,12,0.28); color: #EA580C; }
    .fs-sheet h3 { margin: 0 0 8px; font-family: var(--font-app); font-size: 1.2rem; font-weight: 800; color: #18181B; }
    .fs-sheet p { margin: 0 0 20px; font-size: 0.92rem; line-height: 1.55; color: #52525B; }
    .fs-sheet-actions { display: flex; gap: 10px; }
    .fs-sheet-btn { flex: 1; min-height: 50px; border-radius: 14px; cursor: pointer; border: 1px solid transparent; font-family: var(--font-app); font-size: 0.95rem; font-weight: 700; }
    .fs-sheet-btn.ghost { background: #fff; color: #52525B; border-color: #D4D4D8; }
    .fs-sheet-btn.go { color: #fff; background: linear-gradient(135deg, #F97316, #C2410C); box-shadow: 0 6px 18px rgba(234,88,12,0.35); }
    body.fs-lock { overflow: hidden; }

    /* ---------- Hover (real hover devices only) ---------- */
    @media (hover: hover) and (pointer: fine) {
        .fs-upload-btn:hover { transform: translateY(-1px); box-shadow: 0 10px 20px rgba(234,88,12,0.42); color: #fff; }
        .fs-submit-btn:hover:not(:disabled) { transform: translateY(-2px); box-shadow: 0 14px 30px rgba(234,88,12,0.5); }
        .fs-item:hover { background: #fff; box-shadow: 0 10px 24px -8px rgba(24,24,27,0.14); }
    }

    /* =============================================================
       Responsive
       ============================================================= */
    @media (max-width: 1000px) {
        .fs-layout { grid-template-columns: minmax(0, 1fr); grid-template-areas: "aside" "main"; gap: 16px; }
        .fs-aside { position: static; }
        .fs-main { gap: 16px; }
        .fs-hero { padding: 26px 24px; margin-bottom: 16px; }
        .fs-card { padding: 24px 22px; }

        /* Readiness panel: ring beside text, journey becomes a horizontal row */
        .fs-aside-card { padding: 22px 20px; }
        .fs-aside-top { flex-direction: row; text-align: left; align-items: center; gap: 18px; padding-bottom: 18px; margin-bottom: 18px; }
        .fs-ring { width: 96px; height: 96px; }
        .fs-ring-pct { font-size: 1.35rem; }
        .fs-journey { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); }
        .fs-step { flex-direction: column; align-items: center; text-align: center; gap: 8px; padding-bottom: 0; }
        .fs-step:not(:last-child)::after { left: calc(50% + 18px); top: 17px; bottom: auto; width: calc(100% - 36px); height: 3px; }
        .fs-step-sub { display: none; }
        .fs-step-label { font-size: 0.76rem; }
        .fs-role { margin-top: 18px; }
    }

    @media (max-width: 720px) {
        .fs-hero, .fs-card { -webkit-backdrop-filter: none; backdrop-filter: none; background: rgba(255,255,255,0.95); }

        .fs-hero { padding: 20px 16px; border-radius: 22px; }
        .fs-card, .fs-aside-card { padding: 18px 14px; border-radius: 22px; }
        .fs-card-head { margin-bottom: 14px; padding-bottom: 12px; }
        .fs-hero::before, .fs-card.has-bar::before { border-radius: 22px 22px 0 0; }

        .fs-aside-top { gap: 14px; }
        .fs-ring { width: 84px; height: 84px; }
        .fs-ring-pct { font-size: 1.2rem; }
        .fs-ring-sub { font-size: 0.58rem; }
        .fs-aside-line { font-size: 0.96rem; }
        .fs-step-dot { width: 32px; height: 32px; }
        .fs-step:not(:last-child)::after { left: calc(50% + 16px); top: 15px; width: calc(100% - 32px); }
        .fs-step-label { font-size: 0.68rem; }

        /* Checklist rows -> stacked cards */
        .fs-item { grid-template-columns: 42px minmax(0, 1fr); gap: 12px 14px; padding: 14px; border-radius: 16px; align-items: start; }
        .fs-item-icon { width: 42px; height: 42px; border-radius: 12px; }
        .fs-item-action { grid-column: 1 / -1; }
        .fs-upload-btn { min-height: 48px; }
        .fs-pill { min-height: 44px; }

        .fs-textarea { min-height: 160px; }

        /* Sticky submit bar floats just above the bottom dock */
        .fs-submit-bar {
            position: sticky; bottom: var(--fs-dock-offset); z-index: 6;
            flex-direction: column-reverse; align-items: stretch; margin-top: 16px; padding: 10px;
            background: rgba(255,255,255,0.98); border: 1px solid var(--fs-line); border-radius: 18px;
            box-shadow: 0 10px 30px -8px rgba(24,24,27,0.25);
        }
        .fs-submit-btn { width: 100%; margin-left: 0; min-height: 54px; padding: 0 16px; font-size: 0.98rem; }
        .fs-hint { flex: 1 1 auto; padding: 2px 4px; font-size: 0.8rem; }

        /* Bottom sheet */
        .fs-sheet-backdrop { align-items: flex-end; padding: 0; }
        .fs-sheet { max-width: 100%; border-radius: 26px 26px 0 0; border-bottom: none; padding: 22px 18px calc(22px + env(safe-area-inset-bottom, 0px)); animation: fsSheetUp .3s cubic-bezier(0.16,1,0.3,1); }
        .fs-sheet::before { content: ''; display: block; width: 42px; height: 4px; border-radius: 4px; background: #D4D4D8; margin: -8px auto 14px; }
        .fs-sheet-actions { flex-direction: column-reverse; }
    }

    @media (max-width: 380px) {
        .fs-aside-top { flex-direction: column; text-align: center; }
        .fs-card, .fs-aside-card { padding: 16px 12px; }
        .fs-step-label { font-size: 0.64rem; }
    }

    @media (prefers-reduced-motion: reduce) {
        .fs-ring-fill, .fs-sheet { animation: none; }
        .fs-submit-btn, .fs-upload-btn { transition: none; }
    }
</style>

<div class="fs-page">
    <?php if ($error): ?>
        <div class="fs-alert error" role="alert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= $e($error) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="fs-alert success" role="status">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M5 13l4 4L19 7"/></svg>
            <span><?= $e($success) ?></span>
        </div>
    <?php endif; ?>

    <?php if (!$project): ?>
        <div class="fs-hero fs-hero-empty">
            <div class="fs-empty-icon">
                <svg width="32" height="32" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
            </div>
            <h3 class="fs-title">No Project Assigned</h3>
            <p class="fs-desc">You must be enrolled in an active Capstone squad with an approved project proposal to submit final deliverables.</p>
            <a href="proposal.php" class="btn btn-primary">Submit Project Proposal &rarr;</a>
        </div>
    <?php else: ?>

        <!-- Hero -->
        <div class="fs-hero">
            <div class="fs-chips">
                <span class="badge badge-info"><?= $e($project['project_code']) ?></span>
                <span class="badge badge-secondary"><?= $e($project['team_name']) ?></span>
                <span class="badge <?= $isLeader ? 'badge-warning' : 'badge-secondary' ?>"><?= $isLeader ? 'Team Leader' : 'Team Member' ?></span>
                <span class="fs-status <?= $statusClass ?>"><?= $e(ucwords(str_replace('_', ' ', $finalStatus))) ?></span>
            </div>
            <h1 class="fs-title">Final Capstone Deliverable &amp; Defense Package</h1>
            <p class="fs-desc">Compile verified academic artifacts, inspect repository packages, and transmit your final thesis for institutional jury defense.</p>
        </div>

        <div class="fs-layout">
            <!-- Readiness + journey (right column on desktop, first on phones) -->
            <aside class="fs-aside" aria-label="Submission readiness">
                <div class="fs-card fs-aside-card has-bar">
                    <div class="fs-aside-top">
                        <div class="fs-ring" role="img" aria-label="Readiness <?= $readinessPercentage ?> percent, <?= $readyCount ?> of 3 items ready">
                            <svg viewBox="0 0 100 100" aria-hidden="true">
                                <defs>
                                    <linearGradient id="fsRingGrad" x1="0" y1="0" x2="1" y2="1">
                                        <stop offset="0%" stop-color="#F59E0B"/>
                                        <stop offset="100%" stop-color="#EA580C"/>
                                    </linearGradient>
                                    <linearGradient id="fsRingDone" x1="0" y1="0" x2="1" y2="1">
                                        <stop offset="0%" stop-color="#4ade80"/>
                                        <stop offset="100%" stop-color="#16A34A"/>
                                    </linearGradient>
                                </defs>
                                <circle class="fs-ring-track" cx="50" cy="50" r="42"/>
                                <circle class="fs-ring-fill" cx="50" cy="50" r="42" pathLength="100"
                                        stroke="url(#<?= $readinessPercentage === 100 ? 'fsRingDone' : 'fsRingGrad' ?>)"
                                        stroke-dasharray="<?= $readinessPercentage ?> 100"/>
                            </svg>
                            <div class="fs-ring-text">
                                <span class="fs-ring-pct"><?= $readinessPercentage ?>%</span>
                                <span class="fs-ring-sub"><?= $readyCount ?>/3 ready</span>
                            </div>
                        </div>
                        <div>
                            <div class="fs-aside-kicker">Submission Readiness</div>
                            <div class="fs-aside-line"><?= $isReady ? 'All documents verified' : ($readyCount . ' of 3 documents verified') ?></div>
                            <div class="fs-aside-sub"><?= $isReady ? 'Your package is ready for transmission.' : 'Upload the remaining items to unlock submission.' ?></div>
                        </div>
                    </div>

                    <ol class="fs-journey" aria-label="Submission progress">
                        <?php foreach ($journey as $i => [$label, $sub]): ?>
                            <?php
                                $isDone = $i < $journeyActive;
                                $isActive = $i === $journeyActive;
                            ?>
                            <li class="fs-step <?= $isDone ? 'done' : ($isActive ? 'active' : '') ?>" <?= $isActive ? 'aria-current="step"' : '' ?>>
                                <span class="fs-step-dot"><?= $isDone ? '&#10003;' : ($i + 1) ?></span>
                                <span class="fs-step-text">
                                    <span class="fs-step-label"><?= $e($label) ?></span>
                                    <span class="fs-step-sub"><?= $e($sub) ?></span>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ol>

                    <div class="fs-role">
                        <svg width="18" height="18" fill="none" stroke="var(--fs-primary)" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                        <span>
                            <?php if ($isLeader): ?>
                                <strong>You are the team leader.</strong> You can transmit the final package once every document is verified.
                            <?php else: ?>
                                <strong>Only the team leader</strong> can submit the final package. You can track readiness here.
                            <?php endif; ?>
                        </span>
                    </div>
                </div>
            </aside>

            <!-- Checklist + submission -->
            <div class="fs-main">
                <div class="fs-card has-bar">
                    <div class="fs-card-head">
                        <h3 class="fs-card-title">
                            <svg width="22" height="22" fill="none" stroke="var(--fs-primary)" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
                            <span>Mandatory Checklist</span>
                        </h3>
                        <span class="fs-card-sub">Institutional accreditation requirements</span>
                    </div>

                    <div class="fs-checklist">
                        <?php foreach ($checklist as $item): ?>
                            <div class="fs-item <?= $item['ok'] ? 'ok' : 'missing' ?>">
                                <div class="fs-item-icon" aria-hidden="true">
                                    <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="<?= $item['icon'] ?>"/></svg>
                                </div>
                                <div>
                                    <h5 class="fs-item-title"><?= $e($item['title']) ?></h5>
                                    <p class="fs-item-desc"><?= $e($item['desc']) ?></p>
                                </div>
                                <div class="fs-item-action">
                                    <?php if ($item['ok']): ?>
                                        <span class="fs-pill">&#10003; Verified</span>
                                    <?php elseif ($isLeader): ?>
                                        <a href="documents.php" class="fs-upload-btn">
                                            <span><?= $e($item['cta']) ?></span>
                                            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                                        </a>
                                    <?php else: ?>
                                        <span class="badge badge-secondary" title="Only the team leader can upload mandatory checklist files">Leader Only</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="fs-card">
                    <div class="fs-card-head">
                        <h3 class="fs-card-title">
                            <svg width="22" height="22" fill="none" stroke="var(--fs-primary)" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                            <span>Submission Statement</span>
                        </h3>
                        <span class="fs-card-sub">Sent to your guide &amp; coordinator</span>
                    </div>

                    <?php if ($finalStatus === 'accepted'): ?>
                        <div class="fs-accepted">
                            <div class="fs-accepted-icon" aria-hidden="true">&#127891;</div>
                            <h4>Final Capstone Accepted &amp; Signed Off</h4>
                            <p>Your engineering project has successfully passed the final project evaluation and defense jury review with full accreditation compliance. Congratulations to the team!</p>
                        </div>
                    <?php else: ?>
                        <?php if ($finalStatus === 'submitted'): ?>
                            <div class="fs-note" role="status">
                                <svg width="18" height="18" fill="none" stroke="var(--fs-primary)" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                <span>Your package has been submitted and is awaiting faculty and coordinator review. You can update the statement and resubmit if needed.</span>
                            </div>
                        <?php endif; ?>
                        <?php if (!$isLeader): ?>
                            <div class="fs-note warn" role="status">
                                <svg width="18" height="18" fill="none" stroke="var(--fs-primary)" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                                <span>Only your team leader can submit the final package. You can review readiness here.</span>
                            </div>
                        <?php endif; ?>

                        <form method="POST" action="final_submission.php" id="finalSubmissionForm">
                            <?= Csrf::input() ?>

                            <div class="fs-label-row">
                                <label for="final_submission_notes" class="fs-label">Defense Summary &amp; Submission Statement</label>
                                <span class="fs-counter" id="fsCounter" aria-live="polite">0 chars</span>
                            </div>
                            <textarea id="final_submission_notes" name="final_submission_notes" class="fs-textarea" placeholder="Detail your project completion summary, oral defense date availability, commit references, and coordinator acknowledgments..." <?= !$isLeader ? 'readonly' : '' ?>><?= $e($project['final_submission_notes'] ?? '') ?></textarea>

                            <div class="fs-submit-bar">
                                <?php if (!$isReady): ?>
                                    <div class="fs-hint">
                                        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                                        <span>Upload all mandatory checklist items before package submission.</span>
                                    </div>
                                <?php endif; ?>

                                <button type="submit" class="fs-submit-btn" id="fsSubmitBtn" <?= !$canSubmit ? 'disabled' : '' ?>>
                                    <span class="fs-spinner" aria-hidden="true"></span>
                                    <svg class="fs-send-icon" width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                    <span id="fsSubmitLabel">Transmit Final Package</span>
                                </button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Confirm sheet (replaces native confirm()) -->
<div class="fs-sheet-backdrop" id="fsConfirm" role="dialog" aria-modal="true" aria-labelledby="fsConfirmTitle">
    <div class="fs-sheet">
        <div class="fs-sheet-icon" aria-hidden="true">
            <svg width="28" height="28" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/></svg>
        </div>
        <h3 id="fsConfirmTitle">Submit final package?</h3>
        <p>Your deliverables and statement will be sent to your faculty guide and the coordinator for defense approval. Once approved, the project record will be closed.</p>
        <div class="fs-sheet-actions">
            <button type="button" class="fs-sheet-btn ghost" id="fsCancel">Not yet</button>
            <button type="button" class="fs-sheet-btn go" id="fsGo">Yes, submit</button>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';
    var form = document.getElementById('finalSubmissionForm');
    var sheet = document.getElementById('fsConfirm');
    var ta = document.getElementById('final_submission_notes');
    var counter = document.getElementById('fsCounter');
    var submitBtn = document.getElementById('fsSubmitBtn');
    var submitLabel = document.getElementById('fsSubmitLabel');
    var confirmed = false;

    function updateCounter() {
        if (ta && counter) { counter.textContent = ta.value.length.toLocaleString() + ' chars'; }
    }
    if (ta) { ta.addEventListener('input', updateCounter); updateCounter(); }

    function openSheet() {
        sheet.classList.add('open');
        document.body.classList.add('fs-lock');
        setTimeout(function () { var g = document.getElementById('fsGo'); if (g) { g.focus({ preventScroll: true }); } }, 60);
    }
    function closeSheet() {
        sheet.classList.remove('open');
        document.body.classList.remove('fs-lock');
        if (submitBtn && !confirmed) { submitBtn.focus({ preventScroll: true }); }
    }

    if (form && sheet) {
        form.addEventListener('submit', function (e) {
            if (confirmed) { return; }
            e.preventDefault();
            if (submitBtn && submitBtn.disabled) { return; }
            openSheet();
        });
        document.getElementById('fsGo').addEventListener('click', function () {
            confirmed = true;
            closeSheet();
            if (submitBtn) {
                submitBtn.classList.add('is-sending');
                if (submitLabel) { submitLabel.textContent = 'Submitting…'; }
            }
            form.submit();
            // disable after the form data has been captured, to stop double taps
            setTimeout(function () { if (submitBtn) { submitBtn.disabled = true; } }, 0);
        });
        document.getElementById('fsCancel').addEventListener('click', closeSheet);
        sheet.addEventListener('click', function (e) { if (e.target === sheet) { closeSheet(); } });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && sheet.classList.contains('open')) { closeSheet(); } });
    }

    // Restore the button if the user returns via the browser's back button
    window.addEventListener('pageshow', function (e) {
        if (e.persisted && submitBtn) {
            confirmed = false;
            submitBtn.classList.remove('is-sending');
            if (submitLabel) { submitLabel.textContent = 'Transmit Final Package'; }
            submitBtn.disabled = <?= $canSubmit ? 'false' : 'true' ?>;
        }
    });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>