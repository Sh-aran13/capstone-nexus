<?php
/**
 * Capstone Nexus - Faculty Feedback (faculty/feedback.php)
 * Module 8: Provide structured, categorized feedback to student teams with critical alerts.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Hero stats, compose card with critical-blocker switch and live character counter
 * - Feedback log as cards with search + filter chips and labelled Edit / Delete buttons
 * - Edit dialog and delete confirmation as bottom sheets on phones
 * - Typed text is kept when server-side validation fails (no redirect on error)
 * - Project ownership + category allow-list are now enforced server-side
 * - 16px inputs (no zoom-on-focus), 48-54px touch targets, safe-area aware
 */

declare(strict_types=1);

$pageTitle = 'Project Feedback & Reviews';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Security\Validator;
use CapstoneNexus\Notifications\NotificationManager;

Auth::requireRole('faculty');

$guideId = Auth::id();
$error = $_SESSION['flash_error'] ?? null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

$myProjects = [];
$feedbackList = [];
$repopulate = false; // keep typed values after a failed "submit_feedback"

$feedbackTypes = [
    'general'     => 'General Direction',
    'milestone'   => 'Milestone Deliverable',
    'code_review' => 'Code Architecture & Quality',
    'report'      => 'Report / Thesis Documentation',
    'proposal'    => 'Scope & Methodology',
];

try {
    $pdo = Database::getConnection();

    $stmtP = $pdo->prepare("
        SELECT p.id, p.project_code, p.title, t.team_name
        FROM projects p
        JOIN teams t ON p.team_id = t.id
        JOIN guide_allocations ga ON p.id = ga.project_id
        WHERE ga.faculty_id = :fid AND ga.status = 'active'
        ORDER BY p.title ASC
    ");
    $stmtP->execute([':fid' => $guideId]);
    $myProjects = $stmtP->fetchAll();
    $myProjectIds = array_map(static fn($p): int => (int)$p['id'], $myProjects);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        Csrf::enforce();
        $action = $_POST['action'] ?? '';

        if ($action === 'submit_feedback') {
            $projectId = (int)($_POST['project_id'] ?? 0);
            $type = (string)($_POST['feedback_type'] ?? 'general');
            $content = trim((string)($_POST['content'] ?? ''));
            $isCritical = !empty($_POST['is_critical']);

            if (!array_key_exists($type, $feedbackTypes)) {
                $type = 'general';
            }

            $validator = new Validator($_POST);
            $validator->required('content');

            if ($projectId <= 0) {
                $error = 'Please select a project.';
            } elseif (!in_array($projectId, $myProjectIds, true)) {
                $error = 'You are not authorized to give feedback on this project.';
            } elseif (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                $stmtIns = $pdo->prepare("
                    INSERT INTO feedback (project_id, faculty_user_id, feedback_type, content, is_critical, created_at)
                    VALUES (:pid, :fid, :type, :content, :critical, :created_at)
                ");
                $stmtIns->execute([
                    ':pid'        => $projectId,
                    ':fid'        => $guideId,
                    ':type'       => $type,
                    ':content'    => $content,
                    ':critical'   => $isCritical ? 1 : 0,
                    ':created_at' => date('Y-m-d H:i:s')
                ]);

                $snippet = mb_strlen($content) > 100 ? mb_substr($content, 0, 100) . '...' : $content;
                NotificationManager::notifyTeam(
                    $projectId,
                    $isCritical ? "CRITICAL Guide Feedback Alert" : "New Feedback from Faculty Mentor",
                    "Guide Feedback ({$type}): " . $snippet,
                    $isCritical ? 'danger' : 'info',
                    'student/meetings.php'
                );

                $success = "Feedback successfully submitted and team notified.";
            }

            if ($error !== null) {
                $repopulate = true; // re-render with what the mentor typed
            }
        } elseif ($action === 'edit_feedback') {
            $feedbackId = (int)($_POST['feedback_id'] ?? 0);
            $type = (string)($_POST['feedback_type'] ?? 'general');
            $content = trim((string)($_POST['content'] ?? ''));
            $isCritical = !empty($_POST['is_critical']);

            if (!array_key_exists($type, $feedbackTypes)) {
                $type = 'general';
            }

            $validator = new Validator($_POST);
            $validator->required('content');

            if ($feedbackId <= 0) {
                $error = 'Invalid feedback selected.';
            } elseif (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                $stmtUpd = $pdo->prepare("
                    UPDATE feedback
                    SET feedback_type = :type,
                        content = :content,
                        is_critical = :critical
                    WHERE id = :id AND faculty_user_id = :fid
                ");
                $stmtUpd->execute([
                    ':type'     => $type,
                    ':content'  => $content,
                    ':critical' => $isCritical ? 1 : 0,
                    ':id'       => $feedbackId,
                    ':fid'      => $guideId
                ]);

                if ($stmtUpd->rowCount() > 0) {
                    $success = 'Feedback updated successfully.';
                } else {
                    $error = 'Feedback not found or you do not have permission to edit it.';
                }
            }
        } elseif ($action === 'delete_feedback') {
            $feedbackId = (int)($_POST['feedback_id'] ?? 0);

            if ($feedbackId <= 0) {
                $error = 'Invalid feedback selected.';
            } else {
                $stmtDel = $pdo->prepare("DELETE FROM feedback WHERE id = :id AND faculty_user_id = :fid");
                $stmtDel->execute([':id' => $feedbackId, ':fid' => $guideId]);

                if ($stmtDel->rowCount() > 0) {
                    $success = 'Feedback deleted permanently.';
                } else {
                    $error = 'Feedback not found or you do not have permission to delete it.';
                }
            }
        }

        // Post/Redirect/Get after a successful action; errors re-render in place
        if ($success !== null) {
            $_SESSION['flash_success'] = $success;
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
            exit;
        }
    }

    // List recent feedback
    $stmtFeed = $pdo->prepare("
        SELECT f.*, p.title as project_title, p.project_code, t.team_name
        FROM feedback f
        JOIN projects p ON f.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        WHERE f.faculty_user_id = :fid
        ORDER BY f.created_at DESC
    ");
    $stmtFeed->execute([':fid' => $guideId]);
    $feedbackList = $stmtFeed->fetchAll();

} catch (\Throwable $e) {
    error_log("Faculty feedback error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
}
require_once __DIR__ . '/../includes/header.php';

// ---- View helpers ----
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$typeLabel = static fn(string $t): string => $feedbackTypes[$t] ?? ucfirst(str_replace('_', ' ', $t));

$totalFb = count($feedbackList);
$criticalCount = 0;
$teamSet = [];
$typeCounts = [];
foreach ($feedbackList as $fb) {
    if (!empty($fb['is_critical'])) { $criticalCount++; }
    $teamSet[$fb['team_name']] = true;
    $typeCounts[$fb['feedback_type']] = ($typeCounts[$fb['feedback_type']] ?? 0) + 1;
}
arsort($typeCounts);
$teamCount = count($teamSet);

$formProject = $repopulate ? (int)($_POST['project_id'] ?? 0) : (count($myProjects) === 1 ? (int)$myProjects[0]['id'] : 0);
$formType = $repopulate ? (string)($_POST['feedback_type'] ?? 'general') : 'general';
$formContent = $repopulate ? (string)($_POST['content'] ?? '') : '';
$formCritical = $repopulate ? !empty($_POST['is_critical']) : false;
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f0f9ff">

<style>
    /* Faculty Feedback: Light Glass, Mobile-first (scoped under .fb-page) */
    .fb-page {
        --fb-glass: rgba(255, 255, 255, 0.88);
        --fb-border: rgba(255, 255, 255, 0.95);
        --fb-line: rgba(186, 230, 253, 0.75);
        --fb-heading: #0f172a;
        --fb-body: #475569;
        --fb-muted: #64748b;
        --fb-primary: #EA580C;
        --fb-primary-dark: #C2410C;
        --fb-sky: #38bdf8;
        --fb-indigo: #6366f1;
        --fb-emerald: #059669;
        --fb-amber: #d97706;
        --fb-rose: #e11d48;
        --fb-shadow: 0 20px 45px -12px rgba(14, 165, 233, 0.14), 0 0 0 1px rgba(255, 255, 255, 0.95);
        --fb-shadow-sm: 0 4px 16px -2px rgba(14, 165, 233, 0.1);

        max-width: 1100px;
        width: 100%;
        margin: 0 auto;
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Roboto', sans-serif;
        color: var(--fb-body);
        padding-bottom: calc(2.5rem + env(safe-area-inset-bottom, 0px));
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }
    .fb-page, .fb-page *, .fb-page *::before, .fb-page *::after,
    .fb-backdrop, .fb-backdrop *, .fb-backdrop *::before, .fb-backdrop *::after { box-sizing: border-box; }
    .fb-page button, .fb-page a, .fb-page input, .fb-page textarea, .fb-page select,
    .fb-backdrop button, .fb-backdrop input, .fb-backdrop textarea, .fb-backdrop select { touch-action: manipulation; }

    .fb-alert {
        display: flex; align-items: flex-start; gap: 12px; margin-bottom: 18px; padding: 14px 16px;
        border-radius: 16px; background: var(--fb-glass); border: 1px solid var(--fb-border);
        box-shadow: var(--fb-shadow-sm); font-size: 0.92rem; font-weight: 600; line-height: 1.45;
    }
    .fb-alert svg { flex-shrink: 0; margin-top: 1px; }
    .fb-alert.error { border-left: 5px solid var(--fb-rose); color: var(--fb-rose); }
    .fb-alert.success { border-left: 5px solid var(--fb-emerald); color: var(--fb-emerald); }

    /* Hero */
    .fb-hero {
        position: relative; overflow: hidden;
        background: var(--fb-glass); backdrop-filter: blur(26px); -webkit-backdrop-filter: blur(26px);
        border: 1px solid var(--fb-border); border-radius: 24px;
        padding: 28px 32px; box-shadow: var(--fb-shadow); margin-bottom: 20px;
    }
    .fb-hero::before, .fb-card::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px;
        background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1);
    }
    .fb-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.35rem, 5.6vw, 1.9rem); font-weight: 800; letter-spacing: -0.03em;
        line-height: 1.2; color: var(--fb-heading); margin: 0 0 6px;
    }
    .fb-desc { margin: 0; font-size: clamp(0.88rem, 3.5vw, 0.95rem); line-height: 1.55; color: var(--fb-muted); }
    .fb-stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14px; margin-top: 20px; }
    .fb-stat { background: #fff; border: 1px solid var(--fb-line); border-top: 3px solid var(--fb-sky); border-radius: 18px; padding: 14px 16px; box-shadow: var(--fb-shadow-sm); min-width: 0; }
    .fb-stat.crit { border-top-color: var(--fb-rose); }
    .fb-stat.teams { border-top-color: var(--fb-indigo); }
    .fb-stat-label { display: block; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.68rem; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: var(--fb-muted); }
    .fb-stat-value { display: block; margin-top: 4px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: clamp(1.4rem, 6vw, 1.8rem); font-weight: 800; line-height: 1.1; color: var(--fb-heading); }
    .fb-stat.crit .fb-stat-value { color: var(--fb-rose); }
    .fb-stat.teams .fb-stat-value { color: var(--fb-indigo); }

    /* Cards */
    .fb-card {
        position: relative; overflow: hidden;
        background: var(--fb-glass); backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
        border: 1px solid var(--fb-border); border-radius: 24px;
        padding: 26px 28px; box-shadow: var(--fb-shadow); margin-bottom: 20px;
    }
    .fb-card-head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px 16px; margin-bottom: 18px; }
    .fb-card-title {
        margin: 0; min-width: 0; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.05rem, 4.6vw, 1.3rem); font-weight: 800; letter-spacing: -0.01em; color: var(--fb-heading);
    }

    /* Form controls */
    .fb-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 16px 20px; }
    .fb-field { margin-bottom: 16px; min-width: 0; }
    .fb-label-row { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; margin-bottom: 8px; }
    .fb-label { display: block; margin-bottom: 8px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.86rem; font-weight: 700; color: var(--fb-heading); }
    .fb-label-row .fb-label { margin-bottom: 0; }
    .fb-counter { font-size: 0.76rem; font-weight: 600; color: var(--fb-muted); white-space: nowrap; }
    .fb-input, .fb-select, .fb-textarea {
        display: block; width: 100%; padding: 12px 14px; font-family: 'Inter', sans-serif; font-size: 16px; line-height: 1.5; color: var(--fb-heading);
        background: rgba(248, 250, 252, 0.95); border: 1px solid rgba(186, 230, 253, 0.95); border-radius: 14px;
        transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
    }
    .fb-input, .fb-select { min-height: 50px; }
    .fb-select {
        -webkit-appearance: none; appearance: none; cursor: pointer; padding-right: 42px;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 24 24' stroke='%23EA580C'%3E%3Cpath stroke-linecap='round' stroke-linejoin='round' stroke-width='2.2' d='M19 9l-7 7-7-7'/%3E%3C/svg%3E");
        background-repeat: no-repeat; background-position: right 14px center; background-size: 16px;
    }
    .fb-textarea { min-height: 150px; resize: vertical; }
    .fb-input:focus, .fb-select:focus, .fb-textarea:focus { outline: none; background-color: #fff; border-color: var(--fb-primary); box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.16); }

    /* Critical switch */
    .fb-switch {
        display: flex; align-items: center; gap: 14px; cursor: pointer; padding: 14px 16px; border-radius: 16px;
        background: rgba(255, 241, 242, 0.7); border: 1px solid rgba(225, 29, 72, 0.25);
        transition: background 0.2s ease, border-color 0.2s ease; user-select: none; -webkit-user-select: none;
    }
    .fb-switch input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .fb-switch-ui { flex: 0 0 auto; position: relative; width: 50px; height: 30px; border-radius: 100px; background: #cbd5e1; transition: background 0.2s ease; }
    .fb-switch-ui::after { content: ''; position: absolute; top: 3px; left: 3px; width: 24px; height: 24px; border-radius: 50%; background: #fff; box-shadow: 0 2px 6px rgba(15, 23, 42, 0.3); transition: transform 0.2s ease; }
    .fb-switch input:checked + .fb-switch-ui { background: var(--fb-rose); }
    .fb-switch input:checked + .fb-switch-ui::after { transform: translateX(20px); }
    .fb-switch input:checked ~ .fb-switch-text { color: #be123c; }
    .fb-switch:has(input:checked) { background: rgba(255, 228, 230, 0.95); border-color: rgba(225, 29, 72, 0.5); }
    .fb-switch input:focus-visible + .fb-switch-ui { outline: 3px solid rgba(56, 189, 248, 0.65); outline-offset: 2px; }
    .fb-switch-text { min-width: 0; font-size: 0.88rem; font-weight: 700; line-height: 1.4; color: #9f1239; }
    .fb-switch-text small { display: block; margin-top: 2px; font-size: 0.76rem; font-weight: 500; color: var(--fb-muted); }

    .fb-form-foot { margin-top: 18px; display: flex; justify-content: flex-end; }
    .fb-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px; white-space: nowrap;
        min-height: 50px; padding: 0 26px; border-radius: 14px; border: 1px solid transparent; cursor: pointer; text-decoration: none;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.95rem; font-weight: 700; line-height: 1.2;
        transition: transform 0.2s ease, box-shadow 0.2s ease, background 0.2s ease; user-select: none; -webkit-user-select: none;
    }
    .fb-btn.primary { color: #fff; background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 8px 22px rgba(234, 88, 12, 0.38); }
    .fb-btn.ghost { color: var(--fb-body); background: #fff; border-color: rgba(148, 163, 184, 0.5); }
    .fb-btn.danger { color: #fff; background: linear-gradient(135deg, #EF4444, #B91C1C); box-shadow: 0 8px 20px rgba(220, 38, 38, 0.38); }
    .fb-btn:active { transform: scale(0.97); }
    .fb-btn[disabled] { opacity: 0.75; cursor: progress; }
    .fb-btn:focus-visible, .fb-filter:focus-visible, .fb-mini:focus-visible { outline: 3px solid rgba(56, 189, 248, 0.65); outline-offset: 2px; }
    @media (hover: hover) {
        .fb-btn.primary:hover:not([disabled]) { transform: translateY(-2px); box-shadow: 0 12px 28px rgba(234, 88, 12, 0.48); }
        .fb-btn.ghost:hover { background: #f8fafc; }
        .fb-btn.danger:hover:not([disabled]) { transform: translateY(-1px); box-shadow: 0 12px 26px rgba(220, 38, 38, 0.5); }
    }

    /* Search & filters */
    .fb-search { position: relative; flex: 0 1 320px; min-width: 0; }
    .fb-search svg { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: var(--fb-muted); pointer-events: none; }
    .fb-search input { width: 100%; min-height: 46px; padding: 0 14px 0 42px; font-size: 16px; font-family: 'Inter', sans-serif; color: var(--fb-heading); background: rgba(248, 250, 252, 0.95); border: 1px solid rgba(186, 230, 253, 0.9); border-radius: 14px; transition: border-color 0.2s ease, box-shadow 0.2s ease; }
    .fb-search input:focus { outline: none; background: #fff; border-color: var(--fb-primary); box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.16); }
    .fb-filters { display: flex; gap: 8px; margin-bottom: 18px; overflow-x: auto; -webkit-overflow-scrolling: touch; scrollbar-width: none; padding-bottom: 2px; }
    .fb-filters::-webkit-scrollbar { display: none; }
    .fb-filter {
        flex: 0 0 auto; display: inline-flex; align-items: center; gap: 8px; min-height: 42px; padding: 0 15px; border-radius: 100px; cursor: pointer; white-space: nowrap;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.82rem; font-weight: 700; color: var(--fb-muted); background: #fff; border: 1px solid var(--fb-line);
        transition: all 0.2s ease; user-select: none; -webkit-user-select: none;
    }
    .fb-filter .n { font-size: 0.72rem; padding: 3px 8px; border-radius: 100px; background: rgba(100, 116, 139, 0.12); color: var(--fb-muted); line-height: 1; }
    .fb-filter.active { color: #fff; border-color: transparent; background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 4px 12px rgba(234, 88, 12, 0.3); }
    .fb-filter.active .n { background: rgba(255, 255, 255, 0.25); color: #fff; }

    /* Feedback items */
    .fb-list { display: flex; flex-direction: column; gap: 14px; }
    .fb-item {
        background: #fff; border: 1px solid var(--fb-line); border-left: 5px solid var(--fb-sky);
        border-radius: 20px; padding: 18px 20px; box-shadow: var(--fb-shadow-sm);
    }
    .fb-item.is-critical { border-left-color: var(--fb-rose); background: rgba(255, 251, 251, 0.98); border-color: rgba(225, 29, 72, 0.28); border-left-color: var(--fb-rose); }
    .fb-item-top { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 8px 14px; margin-bottom: 12px; }
    .fb-team { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1rem; font-weight: 800; color: var(--fb-heading); line-height: 1.3; }
    .fb-project { font-size: 0.8rem; color: var(--fb-muted); margin-top: 2px; line-height: 1.4; }
    .fb-badges { display: flex; flex-wrap: wrap; gap: 8px; }
    .fb-badge { display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; line-height: 1; border-radius: 100px; padding: 6px 11px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.7rem; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase; }
    .fb-badge.critical { background: rgba(225, 29, 72, 0.1); color: var(--fb-rose); border: 1px solid rgba(225, 29, 72, 0.3); }
    .fb-badge.type { background: rgba(99, 102, 241, 0.1); color: #4f46e5; border: 1px solid rgba(99, 102, 241, 0.28); }
    .fb-body { font-size: 0.92rem; line-height: 1.65; color: var(--fb-body); }
    .fb-foot { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px 14px; margin-top: 14px; padding-top: 12px; border-top: 1px dashed var(--fb-line); }
    .fb-date { font-size: 0.78rem; font-weight: 600; color: var(--fb-muted); }
    .fb-item-actions { display: flex; gap: 8px; }
    .fb-mini {
        display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-height: 42px; padding: 0 16px; border-radius: 12px; cursor: pointer; white-space: nowrap;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.84rem; font-weight: 700; border: 1px solid transparent;
        transition: background 0.2s ease, transform 0.2s ease, color 0.2s ease;
    }
    .fb-mini.edit { color: #0369a1; background: rgba(56, 189, 248, 0.12); border-color: rgba(56, 189, 248, 0.4); }
    .fb-mini.del { color: #be123c; background: rgba(225, 29, 72, 0.08); border-color: rgba(225, 29, 72, 0.3); }
    .fb-mini:active { transform: scale(0.96); }
    @media (hover: hover) { .fb-mini.edit:hover { background: rgba(56, 189, 248, 0.25); } .fb-mini.del:hover { background: var(--fb-rose); color: #fff; border-color: var(--fb-rose); } }

    .fb-empty { text-align: center; padding: 38px 18px; color: var(--fb-muted); font-size: 0.92rem; line-height: 1.55; }
    .fb-empty strong { display: block; color: var(--fb-heading); font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.05rem; margin-bottom: 4px; }
    .fb-no-match { display: none; text-align: center; padding: 28px 16px; color: var(--fb-muted); font-size: 0.9rem; }

    /* Dialogs */
    .fb-backdrop {
        position: fixed; inset: 0; z-index: 1100; display: none; align-items: center; justify-content: center; padding: 16px;
        background: rgba(15, 23, 42, 0.55); backdrop-filter: blur(6px); -webkit-backdrop-filter: blur(6px);
        font-family: 'Inter', -apple-system, 'Roboto', sans-serif;
    }
    .fb-backdrop.open { display: flex; animation: fbFade 0.2s ease; }
    .fb-sheet {
        position: relative; width: 100%; max-width: 520px; max-height: calc(100dvh - 32px); overflow-y: auto; overscroll-behavior: contain;
        background: #fff; border: 1px solid rgba(186, 230, 253, 0.8); border-radius: 26px; padding: 26px 24px 22px;
        box-shadow: 0 40px 90px -20px rgba(15, 23, 42, 0.45); animation: fbPop 0.3s cubic-bezier(0.16, 1, 0.3, 1);
    }
    .fb-sheet.sm { max-width: 440px; text-align: center; }
    .fb-sheet::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1); }
    .fb-sheet.sm::before { background: linear-gradient(90deg, #F97316, #DC2626, #BE123C); }
    @keyframes fbFade { from { opacity: 0; } to { opacity: 1; } }
    @keyframes fbPop { from { opacity: 0; transform: translateY(16px) scale(0.96); } to { opacity: 1; transform: none; } }
    @keyframes fbUp { from { transform: translateY(100%); } to { transform: none; } }
    .fb-sheet-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
    .fb-sheet-title { margin: 0; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.2rem; font-weight: 800; color: #0f172a; letter-spacing: -0.01em; }
    .fb-close { flex: 0 0 auto; width: 42px; height: 42px; border-radius: 50%; border: none; cursor: pointer; display: flex; align-items: center; justify-content: center; background: #f1f5f9; color: #64748b; font-size: 1.5rem; line-height: 1; }
    .fb-sheet-foot { display: flex; gap: 10px; margin-top: 20px; }
    .fb-sheet-foot .fb-btn { flex: 1; min-height: 52px; padding: 0 16px; }

    .dl-icon-wrap { position: relative; width: 78px; height: 78px; margin: 0 auto 14px; display: flex; align-items: center; justify-content: center; }
    .dl-icon-wrap::before, .dl-icon-wrap::after { content: ''; position: absolute; inset: 0; border-radius: 50%; background: rgba(220, 38, 38, 0.1); }
    .dl-icon-wrap::after { inset: 10px; background: rgba(220, 38, 38, 0.14); animation: fbPulse 2s ease-in-out infinite; }
    @keyframes fbPulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.1); } }
    .dl-icon { position: relative; z-index: 1; width: 52px; height: 52px; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: #fff; background: linear-gradient(135deg, #EF4444, #B91C1C); box-shadow: 0 8px 20px rgba(220, 38, 38, 0.4); }
    .dl-lead { margin: 6px 0 14px; font-size: 0.92rem; line-height: 1.55; color: #475569; overflow-wrap: anywhere; }
    .dl-lead strong { color: #0f172a; }
    .dl-quote { text-align: left; margin-bottom: 14px; padding: 12px 14px; border-radius: 14px; background: #fafaf9; border: 1px solid #e4e4e7; border-left: 4px solid #e11d48; font-size: 0.84rem; line-height: 1.55; color: #52525b; overflow-wrap: anywhere; }
    .dl-note { display: flex; align-items: flex-start; gap: 10px; text-align: left; padding: 12px 14px; border-radius: 14px; font-size: 0.84rem; line-height: 1.5; font-weight: 500; background: rgba(255, 247, 237, 0.95); border: 1px solid rgba(234, 88, 12, 0.28); color: #9a3412; }
    .dl-note svg { flex-shrink: 0; margin-top: 2px; }
    body.fb-lock { overflow: hidden; }

    /* ============================================================
       Responsive
       ============================================================ */
    @media (max-width: 900px) {
        .fb-hero { padding: 24px 24px; }
        .fb-card { padding: 22px 20px; }
    }

    @media (max-width: 720px) {
        .fb-hero, .fb-card { backdrop-filter: none; -webkit-backdrop-filter: none; background: rgba(255, 255, 255, 0.96); }
        .fb-hero { padding: 22px 16px; border-radius: 22px; margin-bottom: 14px; }
        .fb-stats { gap: 10px; margin-top: 16px; }
        .fb-stat { padding: 12px 10px; border-radius: 16px; }
        .fb-stat-label { font-size: 0.62rem; letter-spacing: 0.05em; }
        .fb-card { padding: 18px 14px; border-radius: 22px; margin-bottom: 14px; }
        .fb-grid-2 { grid-template-columns: 1fr; gap: 0; }
        .fb-textarea { min-height: 170px; }
        .fb-switch { padding: 14px; }
        .fb-form-foot .fb-btn { width: 100%; min-height: 54px; }

        .fb-search { flex: 1 1 100%; }
        .fb-filters { margin: 0 -14px 16px; padding: 0 14px 2px; }
        .fb-item { padding: 16px 14px; border-radius: 18px; }
        .fb-item-actions { width: 100%; }
        .fb-item-actions .fb-mini { flex: 1; min-height: 48px; font-size: 0.9rem; }
        .fb-foot { flex-direction: column-reverse; align-items: stretch; }
        .fb-date { text-align: center; }

        .fb-backdrop { align-items: flex-end; padding: 0; }
        .fb-sheet, .fb-sheet.sm {
            max-width: 100%; border-radius: 28px 28px 0 0; border-bottom: none;
            padding: 24px 18px calc(20px + env(safe-area-inset-bottom, 0px)); animation: fbUp 0.32s cubic-bezier(0.16, 1, 0.3, 1);
        }
        .fb-sheet::after { content: ''; position: absolute; top: 10px; left: 50%; width: 42px; height: 4px; margin-left: -21px; border-radius: 4px; background: #d4d4d8; }
        .fb-sheet-head { margin-top: 6px; }
        .fb-sheet-foot { flex-direction: column-reverse; }
        .fb-sheet-foot .fb-btn { min-height: 54px; }
    }

    @media (max-width: 380px) {
        .fb-card { padding: 16px 12px; }
        .fb-stat-value { font-size: 1.25rem; }
    }

    @media (prefers-reduced-motion: reduce) {
        .fb-sheet, .fb-backdrop.open, .dl-icon-wrap::after { animation: none; }
        .fb-btn, .fb-mini, .fb-filter, .fb-switch-ui, .fb-switch-ui::after { transition: none; }
    }
</style>

<div class="fb-page">

    <?php if ($error): ?>
        <div class="fb-alert error" role="alert" id="fbAlert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= $e($error) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="fb-alert success" role="status" id="fbAlert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M5 13l4 4L19 7"/></svg>
            <span><?= $e($success) ?></span>
        </div>
    <?php endif; ?>

    <!-- Hero -->
    <div class="fb-hero">
        <h1 class="fb-title">Mentor Feedback &amp; Reviews</h1>
        <p class="fb-desc">Give structured, categorized guidance to your supervised teams and flag critical blockers for immediate action.</p>
        <div class="fb-stats">
            <div class="fb-stat"><span class="fb-stat-label">Feedback Logs</span><span class="fb-stat-value"><?= $totalFb ?></span></div>
            <div class="fb-stat crit"><span class="fb-stat-label">Critical</span><span class="fb-stat-value"><?= $criticalCount ?></span></div>
            <div class="fb-stat teams"><span class="fb-stat-label">Teams</span><span class="fb-stat-value"><?= $teamCount ?></span></div>
        </div>
    </div>

    <!-- Compose -->
    <div class="fb-card">
        <div class="fb-card-head">
            <h3 class="fb-card-title">Provide Feedback to a Team</h3>
        </div>

        <?php if (empty($myProjects)): ?>
            <div class="fb-empty"><strong>No Active Projects</strong>You have no active guide allocations yet. Feedback can be given once a project is allocated to you.</div>
        <?php else: ?>
            <form method="POST" action="feedback.php" id="fbComposeForm">
                <?= Csrf::input() ?>
                <input type="hidden" name="action" value="submit_feedback">

                <div class="fb-grid-2">
                    <div class="fb-field">
                        <label class="fb-label" for="fb_project">Select Project / Team *</label>
                        <select id="fb_project" name="project_id" class="fb-select" required>
                            <option value="">Select project...</option>
                            <?php foreach ($myProjects as $pr): ?>
                                <option value="<?= (int)$pr['id'] ?>" <?= $formProject === (int)$pr['id'] ? 'selected' : '' ?>><?= $e($pr['team_name']) ?> &ndash; <?= $e($pr['title']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fb-field">
                        <label class="fb-label" for="fb_type">Feedback Category</label>
                        <select id="fb_type" name="feedback_type" class="fb-select">
                            <?php foreach ($feedbackTypes as $k => $label): ?>
                                <option value="<?= $e($k) ?>" <?= $formType === $k ? 'selected' : '' ?>><?= $e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="fb-field">
                    <div class="fb-label-row">
                        <label class="fb-label" for="fb_content">Detailed Feedback &amp; Actionable Recommendations *</label>
                        <span class="fb-counter" id="fbCounter" aria-live="polite">0 / 450 characters</span>
                    </div>
                    <textarea id="fb_content" name="content" class="fb-textarea" placeholder="Specific technical guidance, code refactoring advice, or literature corrections..." required><?= $e($formContent) ?></textarea>
                </div>

                <label class="fb-switch">
                    <input type="checkbox" name="is_critical" value="1" <?= $formCritical ? 'checked' : '' ?>>
                    <span class="fb-switch-ui" aria-hidden="true"></span>
                    <span class="fb-switch-text">Mark as Critical Blocker
                        <small>Sends an urgent alert to the team: immediate action needed.</small>
                    </span>
                </label>

                <div class="fb-form-foot">
                    <button type="submit" class="fb-btn primary" id="fbSubmit">
                        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.4" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/></svg>
                        <span id="fbSubmitLabel">Publish Feedback</span>
                    </button>
                </div>
            </form>
        <?php endif; ?>
    </div>

    <!-- Log -->
    <div class="fb-card">
        <div class="fb-card-head">
            <h3 class="fb-card-title">Past Feedback Logs (<?= $totalFb ?>)</h3>
            <?php if ($totalFb > 0): ?>
                <div class="fb-search">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>
                    <input type="search" id="fbSearch" placeholder="Search team, project or text" aria-label="Search feedback" autocomplete="off" enterkeyhint="search">
                </div>
            <?php endif; ?>
        </div>

        <?php if ($totalFb > 0): ?>
            <div class="fb-filters" role="tablist" aria-label="Filter feedback">
                <button type="button" class="fb-filter active" data-filter="all" role="tab" aria-selected="true">All <span class="n"><?= $totalFb ?></span></button>
                <?php if ($criticalCount > 0): ?>
                    <button type="button" class="fb-filter" data-filter="critical" role="tab" aria-selected="false">Critical <span class="n"><?= $criticalCount ?></span></button>
                <?php endif; ?>
                <?php foreach ($typeCounts as $tk => $tn): ?>
                    <button type="button" class="fb-filter" data-filter="type:<?= $e($tk) ?>" role="tab" aria-selected="false"><?= $e($typeLabel((string)$tk)) ?> <span class="n"><?= (int)$tn ?></span></button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="fb-list">
            <?php if (empty($feedbackList)): ?>
                <div class="fb-empty"><strong>No Feedback Yet</strong>Feedback you publish will be logged here.</div>
            <?php else: ?>
                <?php foreach ($feedbackList as $fb): ?>
                    <?php
                        $crit = !empty($fb['is_critical']);
                        $editPayload = $e((string)json_encode([
                            'id'            => (int)$fb['id'],
                            'feedback_type' => $fb['feedback_type'],
                            'content'       => $fb['content'],
                            'is_critical'   => $crit,
                        ], JSON_UNESCAPED_UNICODE));
                        $snippet = mb_strlen((string)$fb['content']) > 140 ? mb_substr((string)$fb['content'], 0, 140) . '…' : (string)$fb['content'];
                        $searchBlob = strtolower($fb['team_name'] . ' ' . $fb['project_title'] . ' ' . $fb['project_code'] . ' ' . $fb['content']);
                    ?>
                    <article class="fb-item <?= $crit ? 'is-critical' : '' ?>"
                             data-critical="<?= $crit ? '1' : '0' ?>" data-type="<?= $e($fb['feedback_type']) ?>" data-search="<?= $e($searchBlob) ?>">
                        <div class="fb-item-top">
                            <div style="min-width:0;">
                                <div class="fb-team"><?= $e($fb['team_name']) ?></div>
                                <div class="fb-project"><?= $e($fb['project_title']) ?> &bull; <?= $e($fb['project_code']) ?></div>
                            </div>
                            <div class="fb-badges">
                                <?php if ($crit): ?><span class="fb-badge critical">&#9888; Critical</span><?php endif; ?>
                                <span class="fb-badge type"><?= $e($typeLabel((string)$fb['feedback_type'])) ?></span>
                            </div>
                        </div>

                        <div class="fb-body"><?= nl2br($e($fb['content'])) ?></div>

                        <div class="fb-foot">
                            <span class="fb-date"><?= $e(date('d M Y, h:i A', strtotime((string)$fb['created_at']))) ?></span>
                            <div class="fb-item-actions">
                                <button type="button" class="fb-mini edit js-edit-fb" data-feedback="<?= $editPayload ?>" aria-label="Edit feedback for <?= $e($fb['team_name']) ?>">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                    <span>Edit</span>
                                </button>
                                <button type="button" class="fb-mini del js-delete-fb" data-id="<?= (int)$fb['id'] ?>" data-team="<?= $e($fb['team_name']) ?>" data-snippet="<?= $e($snippet) ?>" aria-label="Delete feedback for <?= $e($fb['team_name']) ?>">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg>
                                    <span>Delete</span>
                                </button>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div class="fb-no-match" id="fbNoMatch">No feedback matches your search.</div>
    </div>
</div>

<!-- Edit Feedback Dialog -->
<div id="editFeedbackModal" class="fb-backdrop" role="dialog" aria-modal="true" aria-labelledby="editFeedbackTitle">
    <div class="fb-sheet">
        <div class="fb-sheet-head">
            <h3 class="fb-sheet-title" id="editFeedbackTitle">Edit Feedback</h3>
            <button type="button" class="fb-close" data-close="editFeedbackModal" aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="feedback.php">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="edit_feedback">
            <input type="hidden" name="feedback_id" id="edit_feedback_id">

            <div class="fb-field">
                <label class="fb-label" for="edit_feedback_type">Feedback Category</label>
                <select id="edit_feedback_type" name="feedback_type" class="fb-select">
                    <?php foreach ($feedbackTypes as $k => $label): ?>
                        <option value="<?= $e($k) ?>"><?= $e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fb-field">
                <label class="fb-label" for="edit_feedback_content">Detailed Feedback *</label>
                <textarea id="edit_feedback_content" name="content" class="fb-textarea" rows="5" required></textarea>
            </div>
            <label class="fb-switch">
                <input type="checkbox" id="edit_feedback_critical" name="is_critical" value="1">
                <span class="fb-switch-ui" aria-hidden="true"></span>
                <span class="fb-switch-text">Mark as Critical Blocker<small>Immediate action needed.</small></span>
            </label>

            <div class="fb-sheet-foot">
                <button type="button" class="fb-btn ghost" data-close="editFeedbackModal">Cancel</button>
                <button type="submit" class="fb-btn primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Confirmation Dialog -->
<div id="deleteFeedbackModal" class="fb-backdrop" role="alertdialog" aria-modal="true" aria-labelledby="deleteFeedbackTitle" aria-describedby="deleteFeedbackDesc">
    <div class="fb-sheet sm">
        <div class="dl-icon-wrap" aria-hidden="true">
            <div class="dl-icon">
                <svg width="26" height="26" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
            </div>
        </div>
        <h3 class="fb-sheet-title" id="deleteFeedbackTitle" style="margin-bottom:8px;">Delete this feedback?</h3>
        <p class="dl-lead" id="deleteFeedbackDesc">You're about to permanently delete your feedback for <strong id="delete_feedback_team"></strong>.</p>
        <div class="dl-quote" id="delete_feedback_snippet"></div>
        <div class="dl-note">
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span>This cannot be undone. The team will no longer see this feedback.</span>
        </div>
        <form method="POST" action="feedback.php" id="deleteFeedbackForm">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="delete_feedback">
            <input type="hidden" name="feedback_id" id="delete_feedback_id">
            <div class="fb-sheet-foot">
                <button type="button" class="fb-btn ghost" id="deleteCancel" data-close="deleteFeedbackModal">Keep it</button>
                <button type="submit" class="fb-btn danger" id="deleteConfirm">Yes, delete</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    /* ---------- Compose form: counter + loading state ---------- */
    var ta = document.getElementById('fb_content');
    var counter = document.getElementById('fbCounter');
    function updateCounter() { if (ta && counter) counter.textContent = ta.value.length + ' / 450 characters'; }
    if (ta) { ta.addEventListener('input', updateCounter); updateCounter(); }

    var compose = document.getElementById('fbComposeForm');
    if (compose) {
        compose.addEventListener('submit', function () {
            if (!compose.checkValidity()) return;
            var btn = document.getElementById('fbSubmit');
            var label = document.getElementById('fbSubmitLabel');
            if (label) label.textContent = 'Publishing…';
            if (btn) setTimeout(function () { btn.disabled = true; }, 0);
        });
    }
    window.addEventListener('pageshow', function (e) {
        if (e.persisted) {
            var btn = document.getElementById('fbSubmit'), label = document.getElementById('fbSubmitLabel');
            if (btn) btn.disabled = false;
            if (label) label.textContent = 'Publish Feedback';
        }
    });

    /* ---------- Dialogs ---------- */
    var lastTrigger = null;
    function openModal(id, trigger, focusId) {
        var m = document.getElementById(id);
        if (!m) return;
        lastTrigger = trigger || null;
        m.classList.add('open');
        document.body.classList.add('fb-lock');
        if (focusId) setTimeout(function () { var f = document.getElementById(focusId); if (f) f.focus(); }, 60);
    }
    function closeModal(id) {
        var m = document.getElementById(id);
        if (m) m.classList.remove('open');
        if (!document.querySelector('.fb-backdrop.open')) document.body.classList.remove('fb-lock');
        if (lastTrigger) { lastTrigger.focus(); lastTrigger = null; }
    }

    document.querySelectorAll('.js-edit-fb').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var fb;
            try { fb = JSON.parse(btn.getAttribute('data-feedback')); } catch (err) { return; }
            document.getElementById('edit_feedback_id').value = fb.id;
            document.getElementById('edit_feedback_type').value = fb.feedback_type;
            document.getElementById('edit_feedback_content').value = fb.content;
            document.getElementById('edit_feedback_critical').checked = !!fb.is_critical;
            openModal('editFeedbackModal', btn, 'edit_feedback_content');
        });
    });

    document.querySelectorAll('.js-delete-fb').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('delete_feedback_id').value = btn.getAttribute('data-id');
            document.getElementById('delete_feedback_team').textContent = btn.getAttribute('data-team');
            document.getElementById('delete_feedback_snippet').textContent = btn.getAttribute('data-snippet');
            var c = document.getElementById('deleteConfirm');
            c.disabled = false; c.textContent = 'Yes, delete';
            openModal('deleteFeedbackModal', btn, 'deleteCancel'); // focus the safe option first
        });
    });

    document.querySelectorAll('[data-close]').forEach(function (b) {
        b.addEventListener('click', function () { closeModal(b.getAttribute('data-close')); });
    });
    document.querySelectorAll('.fb-backdrop').forEach(function (bd) {
        bd.addEventListener('click', function (e) { if (e.target === bd) closeModal(bd.id); });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') document.querySelectorAll('.fb-backdrop.open').forEach(function (m) { closeModal(m.id); });
    });
    var delForm = document.getElementById('deleteFeedbackForm');
    if (delForm) delForm.addEventListener('submit', function () {
        var c = document.getElementById('deleteConfirm');
        c.textContent = 'Deleting…';
        setTimeout(function () { c.disabled = true; }, 0);
    });

    /* ---------- Search + filter ---------- */
    var items = document.querySelectorAll('.fb-item');
    var input = document.getElementById('fbSearch');
    var chips = document.querySelectorAll('.fb-filter');
    var none = document.getElementById('fbNoMatch');
    var active = 'all';

    function apply() {
        var q = input ? input.value.trim().toLowerCase() : '';
        var shown = 0;
        items.forEach(function (it) {
            var okF = active === 'all' ||
                      (active === 'critical' && it.getAttribute('data-critical') === '1') ||
                      (active.indexOf('type:') === 0 && it.getAttribute('data-type') === active.slice(5));
            var okQ = q === '' || (it.getAttribute('data-search') || '').indexOf(q) !== -1;
            var show = okF && okQ;
            it.style.display = show ? '' : 'none';
            if (show) shown++;
        });
        if (none) none.style.display = (items.length && shown === 0) ? 'block' : 'none';
    }
    if (input) input.addEventListener('input', apply);
    chips.forEach(function (chip) {
        chip.addEventListener('click', function () {
            active = chip.getAttribute('data-filter');
            chips.forEach(function (c) {
                var on = c === chip;
                c.classList.toggle('active', on);
                c.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            apply();
        });
    });

    var alertEl = document.getElementById('fbAlert');
    if (alertEl) alertEl.scrollIntoView({ block: 'nearest' });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
