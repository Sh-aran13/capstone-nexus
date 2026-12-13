<?php
/**
 * Capstone Nexus - Faculty Milestones & Task Tracking (faculty/milestones.php)
 * Module 6: Define milestones with weightage % and due dates, review student submissions,
 * approve deliverables, assign tasks, and track deadlines.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Light institutional glass theme, consistent with the student pages
 * - Stat tiles (2x2 on phones), full-width project selector, stacked create form
 * - Milestone table collapses into review cards on phones (labelled details,
 *   full-width Approve / Need Work buttons, labelled Edit / Delete)
 * - Edit / Delete dialogs become bottom sheets on phones
 * - 16px form controls (no zoom-on-focus), 44-50px touch targets, safe-area aware
 * - All styles are scoped under .fm-page so nothing leaks into other pages
 */

declare(strict_types=1);

$pageTitle = 'Milestones & Submissions';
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
$selectedProjectId = 0;
$milestones = [];
$totalWeightage = 0;
$approvedCount = 0;
$overdueCount = 0;

try {
    $pdo = Database::getConnection();

    // Fetch faculty projects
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

    // Only allow a project this faculty member actually guides
    $selectedProjectId = (int)($_GET['project_id'] ?? ($myProjects[0]['id'] ?? 0));
    if (!in_array($selectedProjectId, $myProjectIds, true)) {
        $selectedProjectId = $myProjectIds[0] ?? 0;
    }

    // Handle Form Actions
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        Csrf::enforce();
        $action = $_POST['action'] ?? '';

        if ($action === 'create_milestone') {
            $projectId = (int)($_POST['project_id'] ?? 0);
            $title = trim((string)($_POST['title'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            $dueDate = trim((string)($_POST['due_date'] ?? ''));
            $weightage = (int)($_POST['weightage_percent'] ?? 0);

            $validator = new Validator($_POST);
            $validator->required('title')->required('due_date')->numericRange('weightage_percent', 0, 100);

            if ($projectId <= 0) {
                $error = 'Please select a project.';
            } elseif (!in_array($projectId, $myProjectIds, true)) {
                $error = 'You are not authorized to add milestones to this project.';
            } elseif (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                $stmtIns = $pdo->prepare("
                    INSERT INTO milestones (project_id, title, description, due_date, weightage_percent, status, created_by_user_id)
                    VALUES (:pid, :title, :desc, :due_date, :weightage, 'pending', :uid)
                ");
                $stmtIns->execute([
                    ':pid'       => $projectId,
                    ':title'     => $title,
                    ':desc'      => $desc ?: null,
                    ':due_date'  => $dueDate,
                    ':weightage' => $weightage,
                    ':uid'       => $guideId
                ]);

                NotificationManager::notifyTeam(
                    $projectId,
                    "New Milestone Created",
                    "A new project milestone '{$title}' has been added by your faculty mentor.",
                    'info',
                    'student/milestones.php'
                );

                $success = "Milestone '{$title}' created successfully.";
            }
        } elseif ($action === 'approve_milestone') {
            $milestoneId = (int)($_POST['milestone_id'] ?? 0);
            $decision = $_POST['decision'] ?? 'approved'; // 'approved' or 'in_progress'
            if (!in_array($decision, ['approved', 'in_progress'], true)) {
                $decision = 'in_progress';
            }

            $stmtApp = $pdo->prepare("
                UPDATE milestones 
                SET status = :status, updated_at = CURRENT_TIMESTAMP
                WHERE id = :id AND project_id IN (SELECT project_id FROM guide_allocations WHERE faculty_id = :fid AND status = 'active')
            ");
            $stmtApp->execute([':status' => $decision, ':id' => $milestoneId, ':fid' => $guideId]);

            if ($stmtApp->rowCount() > 0) {
                // Fetch project to notify team
                $stmtPrj = $pdo->prepare("SELECT project_id, title FROM milestones WHERE id = :id");
                $stmtPrj->execute([':id' => $milestoneId]);
                $mRow = $stmtPrj->fetch();
                if ($mRow) {
                    NotificationManager::notifyTeam(
                        (int)$mRow['project_id'],
                        "Milestone Review Decision",
                        "Your submission for '{$mRow['title']}' was updated to status: " . ucfirst(str_replace('_', ' ', $decision)),
                        $decision === 'approved' ? 'success' : 'warning',
                        'student/milestones.php'
                    );
                }
                $success = "Milestone status updated to " . ucfirst(str_replace('_', ' ', $decision)) . ".";
            } else {
                $error = 'Milestone not found or you do not have permission to review it.';
            }
        } elseif ($action === 'edit_milestone') {
            $milestoneId = (int)($_POST['milestone_id'] ?? 0);
            $title = trim((string)($_POST['title'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            $dueDate = trim((string)($_POST['due_date'] ?? ''));
            $weightage = (int)($_POST['weightage_percent'] ?? 0);

            $validator = new Validator($_POST);
            $validator->required('title')->required('due_date')->numericRange('weightage_percent', 0, 100);

            if ($milestoneId <= 0) {
                $error = 'Invalid milestone selected.';
            } elseif (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                $stmtUpd = $pdo->prepare("
                    UPDATE milestones
                    SET title = :title,
                        description = :desc,
                        due_date = :due_date,
                        weightage_percent = :weightage,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = :id
                      AND project_id IN (SELECT project_id FROM guide_allocations WHERE faculty_id = :fid AND status = 'active')
                ");
                $stmtUpd->execute([
                    ':title'     => $title,
                    ':desc'      => $desc !== '' ? $desc : null,
                    ':due_date'  => $dueDate,
                    ':weightage' => $weightage,
                    ':id'        => $milestoneId,
                    ':fid'       => $guideId
                ]);

                if ($stmtUpd->rowCount() > 0) {
                    $success = "Milestone '{$title}' updated successfully.";
                } else {
                    $error = 'Milestone not found or you do not have permission to edit it.';
                }
            }
        } elseif ($action === 'delete_milestone') {
            $milestoneId = (int)($_POST['milestone_id'] ?? 0);

            if ($milestoneId <= 0) {
                $error = 'Invalid milestone selected.';
            } else {
                $stmtDel = $pdo->prepare("
                    DELETE FROM milestones
                    WHERE id = :id
                      AND project_id IN (SELECT project_id FROM guide_allocations WHERE faculty_id = :fid AND status = 'active')
                ");
                $stmtDel->execute([':id' => $milestoneId, ':fid' => $guideId]);

                if ($stmtDel->rowCount() > 0) {
                    $success = 'Milestone deleted permanently.';
                } else {
                    $error = 'Milestone not found or you do not have permission to delete it.';
                }
            }
        }
    
            if ($success !== null) { $_SESSION['flash_success'] = $success; }
            if ($error !== null) { $_SESSION['flash_error'] = $error; }
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
            exit;
        }

    // Fetch milestones for selected project
    if ($selectedProjectId > 0) {
        $stmtM = $pdo->prepare("
            SELECT m.*, 
                   (SELECT COUNT(*) FROM tasks WHERE milestone_id = m.id) as total_tasks,
                   (SELECT COUNT(*) FROM tasks WHERE milestone_id = m.id AND status = 'done') as done_tasks
            FROM milestones m
            WHERE m.project_id = :pid
            ORDER BY m.due_date ASC
        ");
        $stmtM->execute([':pid' => $selectedProjectId]);
        $milestones = $stmtM->fetchAll();

        foreach ($milestones as $mRow) {
            $totalWeightage += (int)$mRow['weightage_percent'];
            if ($mRow['status'] === 'approved') {
                $approvedCount++;
            }
            if (strtotime($mRow['due_date']) < time() && !in_array($mRow['status'], ['approved', 'submitted'], true)) {
                $overdueCount++;
            }
        }
    }

} catch (\Throwable $e) {
    error_log("Faculty milestones error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
}
require_once __DIR__ . '/../includes/header.php';
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f0f9ff">

<style>
    /* =============================================================
       Faculty Milestones: Light Institutional Glass, Mobile-first
       All rules are scoped to .fm-page / .fm-modal-* to avoid leaking.
       ============================================================= */
    .fm-page,
    .fm-page *,
    .fm-page *::before,
    .fm-page *::after,
    .fm-modal-backdrop,
    .fm-modal-backdrop *,
    .fm-modal-backdrop *::before,
    .fm-modal-backdrop *::after { box-sizing: border-box; }

    .fm-page {
        --fm-glass: rgba(255, 255, 255, 0.84);
        --fm-border: rgba(255, 255, 255, 0.92);
        --fm-border-subtle: rgba(186, 230, 253, 0.7);
        --fm-heading: #0f172a;
        --fm-body: #475569;
        --fm-muted: #64748b;
        --fm-primary: #EA580C;
        --fm-primary-dark: #C2410C;
        --fm-sky: #38bdf8;
        --fm-emerald: #059669;
        --fm-amber: #d97706;
        --fm-rose: #e11d48;
        --fm-shadow: 0 20px 45px -12px rgba(14, 165, 233, 0.14), 0 0 0 1px rgba(255, 255, 255, 0.95);
        --fm-shadow-sm: 0 4px 16px -2px rgba(14, 165, 233, 0.1);
        --fm-tap: 46px;

        max-width: 1240px;
        width: 100%;
        margin: 0 auto;
        padding-bottom: calc(2.5rem + env(safe-area-inset-bottom, 0px));
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Roboto', sans-serif;
        color: var(--fm-body);
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }
    .fm-page button, .fm-page a, .fm-page select, .fm-page input,
    .fm-modal-backdrop button { touch-action: manipulation; }

    /* ---------- Alerts ---------- */
    .fm-alert {
        display: flex; align-items: flex-start; gap: 12px;
        margin-bottom: 20px; padding: 14px 18px;
        border-radius: 16px;
        background: var(--fm-glass);
        border: 1px solid var(--fm-border);
        box-shadow: var(--fm-shadow-sm);
        font-size: 0.92rem; font-weight: 600; line-height: 1.45;
    }
    .fm-alert svg { flex-shrink: 0; margin-top: 1px; }
    .fm-alert-error { border-left: 5px solid var(--fm-rose); color: var(--fm-rose); }
    .fm-alert-success { border-left: 5px solid var(--fm-emerald); color: var(--fm-emerald); }

    /* ---------- Hero ---------- */
    .fm-hero {
        position: relative; overflow: hidden;
        background: var(--fm-glass);
        backdrop-filter: blur(26px); -webkit-backdrop-filter: blur(26px);
        border: 1px solid var(--fm-border);
        border-radius: 24px;
        padding: 28px 32px;
        box-shadow: var(--fm-shadow);
        margin-bottom: 22px;
    }
    .fm-hero::before, .fm-card::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px;
        background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1);
    }
    .fm-hero h2 {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.35rem, 5.4vw, 1.9rem);
        font-weight: 800; letter-spacing: -0.03em; line-height: 1.2;
        color: var(--fm-heading); margin: 0 0 6px;
    }
    .fm-hero p { margin: 0; font-size: clamp(0.88rem, 3.4vw, 0.95rem); color: var(--fm-muted); line-height: 1.55; }

    /* ---------- Stats ---------- */
    .fm-stats {
        display: grid; grid-template-columns: repeat(4, 1fr);
        gap: 16px; margin-bottom: 22px;
    }
    .fm-stat {
        background: var(--fm-glass);
        border: 1px solid var(--fm-border);
        border-top: 3px solid var(--fm-sky);
        border-radius: 18px;
        padding: 16px 18px;
        box-shadow: var(--fm-shadow-sm);
        display: flex; flex-direction: column; gap: 4px; min-width: 0;
    }
    .fm-stat.is-weight { border-top-color: var(--fm-amber); }
    .fm-stat.is-approved { border-top-color: var(--fm-emerald); }
    .fm-stat.is-overdue { border-top-color: var(--fm-rose); }
    .fm-stat-label {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.72rem; font-weight: 700; letter-spacing: 0.07em;
        text-transform: uppercase; color: var(--fm-muted);
    }
    .fm-stat-value {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.5rem, 6vw, 1.9rem);
        font-weight: 800; line-height: 1.15; color: var(--fm-heading);
    }
    .fm-stat-value.ok { color: var(--fm-emerald); }
    .fm-stat-value.warn { color: var(--fm-amber); }
    .fm-stat-value.bad { color: var(--fm-rose); }
    .fm-stat-value.dim { color: var(--fm-muted); }

    /* ---------- Cards ---------- */
    .fm-card {
        position: relative; overflow: hidden;
        background: var(--fm-glass);
        backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
        border: 1px solid var(--fm-border);
        border-radius: 22px;
        padding: 26px 28px;
        box-shadow: var(--fm-shadow);
        margin-bottom: 22px;
    }
    .fm-card-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.05rem, 4.4vw, 1.25rem);
        font-weight: 800; color: var(--fm-heading);
        letter-spacing: -0.01em; margin: 0 0 16px;
    }

    /* ---------- Controls ---------- */
    .fm-page label {
        display: block;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.82rem; font-weight: 700; color: var(--fm-heading);
        margin-bottom: 7px;
    }
    .fm-input, .fm-modal-backdrop .fm-input {
        width: 100%; min-height: var(--fm-tap);
        padding: 10px 14px;
        font-size: 16px; /* prevents Android zoom on focus */
        font-family: 'Inter', sans-serif; line-height: 1.4;
        color: #0f172a;
        background: rgba(248, 250, 252, 0.92);
        border: 1px solid rgba(186, 230, 253, 0.85);
        border-radius: 12px;
        transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
    }
    .fm-input:focus {
        outline: none; background: #fff;
        border-color: #EA580C; box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.16);
    }
    textarea.fm-input { min-height: 100px; resize: vertical; }

    .fm-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        min-height: var(--fm-tap, 46px); padding: 0 20px;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.9rem; font-weight: 700; line-height: 1;
        border-radius: 12px; border: 1px solid transparent;
        cursor: pointer; user-select: none; -webkit-user-select: none;
        transition: transform 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
        white-space: nowrap;
    }
    .fm-btn:active { transform: scale(0.97); }
    .fm-btn:focus-visible, .fm-input:focus-visible { outline: 3px solid rgba(56, 189, 248, 0.6); outline-offset: 2px; }
    .fm-btn-primary { color: #fff; background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 4px 14px rgba(234, 88, 12, 0.3); }
    .fm-btn-success { color: #fff; background: linear-gradient(135deg, #059669, #047857); box-shadow: 0 4px 12px rgba(5, 150, 105, 0.28); }
    .fm-btn-warn { color: #b45309; background: rgba(217, 119, 6, 0.1); border-color: rgba(217, 119, 6, 0.35); }
    .fm-btn-ghost { color: #475569; background: #fff; border-color: rgba(148, 163, 184, 0.45); }
    .fm-btn-danger { color: #fff; background: linear-gradient(135deg, #e11d48, #be123c); box-shadow: 0 4px 12px rgba(225, 29, 72, 0.28); }
    .fm-btn-edit { color: #0369a1; background: rgba(56, 189, 248, 0.12); border-color: rgba(56, 189, 248, 0.4); }
    .fm-btn-del { color: #be123c; background: rgba(225, 29, 72, 0.08); border-color: rgba(225, 29, 72, 0.3); }
    .fm-btn-sm { min-height: 40px; padding: 0 14px; font-size: 0.84rem; }
    @media (hover: hover) {
        .fm-btn-primary:hover { transform: translateY(-1px); box-shadow: 0 8px 20px rgba(234, 88, 12, 0.42); }
        .fm-btn-success:hover { transform: translateY(-1px); box-shadow: 0 8px 18px rgba(5, 150, 105, 0.4); }
        .fm-btn-edit:hover { background: rgba(56, 189, 248, 0.24); }
        .fm-btn-del:hover { background: rgba(225, 29, 72, 0.16); }
        .fm-btn-warn:hover { background: rgba(217, 119, 6, 0.18); }
        .fm-btn-ghost:hover { background: #f8fafc; }
    }

    /* ---------- Project selector ---------- */
    .fm-selector { padding: 16px 22px; }
    .fm-selector form { display: flex; gap: 12px 16px; align-items: center; flex-wrap: wrap; margin: 0; }
    .fm-selector label { margin: 0; }
    .fm-selector .fm-input { flex: 1 1 280px; max-width: 520px; }

    /* ---------- Create form ---------- */
    .fm-create-grid {
        display: grid; grid-template-columns: 2fr 1fr 1fr 2fr auto;
        gap: 16px; align-items: end;
    }
    .fm-create-grid > div { min-width: 0; }
    .fm-create-grid .fm-btn { width: 100%; }

    /* ---------- Empty ---------- */
    .fm-empty { text-align: center; padding: 36px 18px; color: var(--fm-muted); font-size: 0.92rem; line-height: 1.55; }

    /* ---------- Table (desktop / tablet) ---------- */
    .fm-table-wrap { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 16px; border: 1px solid var(--fm-border-subtle); background: #fff; }
    .fm-table { width: 100%; border-collapse: collapse; text-align: left; }
    .fm-table th {
        background: rgba(240, 246, 255, 0.75);
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.72rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase;
        color: var(--fm-muted); padding: 13px 16px; border-bottom: 1px solid var(--fm-border-subtle);
        white-space: nowrap;
    }
    .fm-table td { padding: 15px 16px; border-bottom: 1px solid var(--fm-border-subtle); vertical-align: middle; font-size: 0.9rem; color: var(--fm-body); }
    .fm-table tbody tr:last-child td { border-bottom: none; }
    @media (hover: hover) { .fm-table tbody tr:hover td { background: rgba(234, 88, 12, 0.03); } }

    .fm-ms-title { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-weight: 800; font-size: 0.98rem; color: var(--fm-heading); line-height: 1.3; }
    .fm-ms-desc { font-size: 0.84rem; color: var(--fm-muted); line-height: 1.5; margin-top: 3px; }
    .fm-due { font-weight: 600; color: var(--fm-heading); white-space: nowrap; }
    .fm-due.overdue {
        display: inline-block; padding: 4px 10px; border-radius: 8px;
        background: rgba(225, 29, 72, 0.08); border: 1px solid rgba(225, 29, 72, 0.25);
        color: var(--fm-rose); font-weight: 700; font-size: 0.82rem;
    }
    .fm-pill, .fm-badge {
        display: inline-flex; align-items: center; justify-content: center;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-weight: 700; line-height: 1; white-space: nowrap; border-radius: 100px;
    }
    .fm-pill { padding: 6px 12px; font-size: 0.8rem; background: rgba(99, 102, 241, 0.1); color: #4f46e5; border: 1px solid rgba(99, 102, 241, 0.28); }
    .fm-badge { padding: 6px 12px; font-size: 0.72rem; letter-spacing: 0.05em; text-transform: uppercase; }
    .fm-badge.success { background: rgba(5, 150, 105, 0.1); color: var(--fm-emerald); border: 1px solid rgba(5, 150, 105, 0.28); }
    .fm-badge.info { background: rgba(234, 88, 12, 0.1); color: var(--fm-primary); border: 1px solid rgba(234, 88, 12, 0.28); }
    .fm-badge.warning { background: rgba(217, 119, 6, 0.1); color: var(--fm-amber); border: 1px solid rgba(217, 119, 6, 0.28); }
    .fm-badge.neutral { background: rgba(100, 116, 139, 0.09); color: var(--fm-muted); border: 1px solid rgba(100, 116, 139, 0.22); }

    .fm-progress { display: flex; flex-direction: column; gap: 6px; min-width: 140px; }
    .fm-progress-meta { font-size: 0.82rem; font-weight: 600; color: var(--fm-body); }
    .fm-progress-track { height: 8px; border-radius: 100px; background: rgba(186, 230, 253, 0.5); overflow: hidden; }
    .fm-progress-fill { height: 100%; border-radius: 100px; background: linear-gradient(90deg, #EA580C, #38bdf8); transition: width 0.5s cubic-bezier(0.16, 1, 0.3, 1); }
    .fm-progress-fill.complete { background: linear-gradient(90deg, #059669, #34d399); }

    .fm-notes {
        font-size: 0.86rem; color: var(--fm-body); line-height: 1.5;
        max-width: 240px;
        display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
    }
    .fm-no-notes { color: #94a3b8; font-size: 0.82rem; font-style: italic; }

    .fm-actions { display: flex; align-items: center; justify-content: flex-end; gap: 8px; flex-wrap: wrap; }
    .fm-actions form { margin: 0; display: inline-flex; }
    .fm-icon-btn { width: 40px; padding: 0; }
    .fm-btn-text { display: none; }

    /* ---------- Modals ---------- */
    .fm-modal-backdrop {
        position: fixed; inset: 0; z-index: 1000;
        display: none; align-items: center; justify-content: center;
        padding: 16px;
        background: rgba(15, 23, 42, 0.5);
        backdrop-filter: blur(5px); -webkit-backdrop-filter: blur(5px);
        font-family: 'Inter', -apple-system, 'Roboto', sans-serif;
    }
    .fm-modal-backdrop.open { display: flex; }
    .fm-modal {
        width: 100%; max-width: 500px; max-height: calc(100dvh - 32px);
        overflow-y: auto; -webkit-overflow-scrolling: touch; overscroll-behavior: contain;
        background: #fff; border: 1px solid rgba(186, 230, 253, 0.8);
        border-radius: 22px; padding: 24px;
        box-shadow: 0 30px 70px rgba(15, 23, 42, 0.3);
        animation: fmPop 0.24s cubic-bezier(0.16, 1, 0.3, 1);
        color: #475569;
    }
    .fm-modal-sm { max-width: 430px; }
    @keyframes fmPop { from { opacity: 0; transform: translateY(12px) scale(0.98); } to { opacity: 1; transform: none; } }
    @keyframes fmSheet { from { transform: translateY(100%); } to { transform: none; } }
    .fm-modal-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 18px; }
    .fm-modal-head h3 { margin: 0; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.15rem; font-weight: 800; color: #0f172a; }
    .fm-modal-head h3.danger { color: #e11d48; }
    .fm-modal-close {
        width: 40px; height: 40px; flex-shrink: 0;
        display: inline-flex; align-items: center; justify-content: center;
        background: #f1f5f9; border: none; border-radius: 50%;
        font-size: 1.5rem; line-height: 1; color: #64748b; cursor: pointer;
    }
    .fm-modal label { display: block; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.82rem; font-weight: 700; color: #0f172a; margin-bottom: 7px; }
    .fm-field { margin-bottom: 14px; }
    .fm-field-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 14px; }
    .fm-modal-foot { display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px; }
    .fm-modal-text { font-size: 0.92rem; line-height: 1.55; margin: 0 0 10px; color: #475569; }
    .fm-modal-text strong { color: #0f172a; }
    .fm-modal-note { font-size: 0.82rem; color: #64748b; margin: 0; }
    body.fm-modal-open { overflow: hidden; }

    /* =============================================================
       Responsive
       ============================================================= */
    @media (max-width: 1100px) {
        .fm-create-grid { grid-template-columns: 1fr 1fr 1fr; }
        .fm-create-grid .fm-col-title, .fm-create-grid .fm-col-desc { grid-column: span 3; }
        .fm-create-grid .fm-col-btn { grid-column: span 3; }
    }

    @media (max-width: 900px) {
        .fm-hero { padding: 24px 24px; }
        .fm-card { padding: 22px 22px; }
        .fm-stats { grid-template-columns: repeat(2, 1fr); gap: 14px; }
    }

    /* Phones */
    @media (max-width: 720px) {
        .fm-hero, .fm-card, .fm-stat {
            backdrop-filter: blur(14px); -webkit-backdrop-filter: blur(14px);
        }
        .fm-hero { padding: 20px 18px; border-radius: 20px; margin-bottom: 16px; }
        .fm-card { padding: 18px 16px; border-radius: 20px; margin-bottom: 16px; }
        .fm-stats { gap: 12px; margin-bottom: 16px; }
        .fm-stat { padding: 14px 14px; border-radius: 16px; }

        .fm-selector { padding: 14px 16px; }
        .fm-selector form { flex-direction: column; align-items: stretch; gap: 8px; }
        .fm-selector .fm-input { flex: 1 1 auto; max-width: 100%; }

        .fm-create-grid { grid-template-columns: 1fr 1fr; gap: 14px; }
        .fm-create-grid .fm-col-title, .fm-create-grid .fm-col-desc, .fm-create-grid .fm-col-btn { grid-column: 1 / -1; }
        .fm-create-grid .fm-btn { min-height: 50px; }

        /* Table -> review cards */
        .fm-table-wrap { border: none; background: transparent; overflow: visible; border-radius: 0; }
        .fm-table, .fm-table tbody, .fm-table tr, .fm-table td { display: block; width: 100%; }
        .fm-table thead { display: none; }
        .fm-table tbody { display: flex; flex-direction: column; gap: 14px; }

        .fm-table tr.fm-row {
            display: grid; grid-template-columns: 1fr auto; column-gap: 10px; align-items: start;
            background: #fff; border: 1px solid var(--fm-border-subtle);
            border-radius: 18px; padding: 16px 16px 14px; box-shadow: var(--fm-shadow-sm);
        }
        .fm-table tr.fm-row.is-submitted { border-color: rgba(234, 88, 12, 0.4); }
        .fm-table td { padding: 0; border-bottom: none; }

        .fm-table td.c-title { grid-column: 1; grid-row: 1; min-width: 0; padding-bottom: 12px; }
        .fm-table td.c-status { grid-column: 2; grid-row: 1; width: auto; padding-bottom: 12px; }
        .fm-ms-title { font-size: 1.02rem; }

        .fm-table td.c-detail {
            grid-column: 1 / -1;
            display: flex; justify-content: space-between; align-items: flex-start; gap: 16px;
            padding: 10px 0; border-top: 1px dashed var(--fm-border-subtle); text-align: right;
        }
        .fm-table td.c-detail::before {
            content: attr(data-label); flex: 0 0 auto; padding-top: 3px;
            font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
            font-size: 0.7rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase;
            color: var(--fm-muted); text-align: left;
        }
        .fm-table td.c-detail .v { min-width: 0; }
        .fm-table td.c-progress .fm-progress { min-width: 0; flex: 1 1 auto; max-width: 62%; }
        .fm-notes { max-width: none; -webkit-line-clamp: 4; text-align: right; }

        .fm-table td.c-actions { grid-column: 1 / -1; padding-top: 12px; border-top: 1px dashed var(--fm-border-subtle); }
        .fm-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; justify-content: stretch; }
        .fm-actions form { display: block; }
        .fm-actions form .fm-btn { width: 100%; }
        .fm-actions .fm-review { display: contents; }
        .fm-actions .fm-btn { min-height: 48px; width: 100%; }
        .fm-icon-btn { width: 100%; padding: 0 14px; }
        .fm-btn-text { display: inline; }

        .fm-empty-row, .fm-empty-row td { display: block; }

        /* Bottom-sheet dialogs */
        .fm-modal-backdrop { align-items: flex-end; padding: 0; }
        .fm-modal, .fm-modal-sm {
            max-width: 100%; max-height: 92dvh;
            border-radius: 24px 24px 0 0; border-bottom: none;
            padding: 20px 18px calc(20px + env(safe-area-inset-bottom, 0px));
            animation: fmSheet 0.3s cubic-bezier(0.16, 1, 0.3, 1);
        }
        .fm-modal::before {
            content: ''; display: block; width: 42px; height: 4px; border-radius: 4px;
            background: #cbd5e1; margin: -8px auto 14px;
        }
        .fm-modal-foot { flex-direction: column-reverse; }
        .fm-modal-foot .fm-btn { width: 100%; min-height: 50px; }
    }

    @media (max-width: 400px) {
        .fm-create-grid { grid-template-columns: 1fr; }
        .fm-field-row { grid-template-columns: 1fr; }
        .fm-stat-label { font-size: 0.68rem; }
    }

    @media (prefers-reduced-motion: reduce) {
        .fm-modal, .fm-progress-fill, .fm-btn { animation: none; transition: none; }
    }
</style>

<div class="fm-page">

    <?php if ($error): ?>
        <div class="fm-alert fm-alert-error" role="alert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="fm-alert fm-alert-success" role="status">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M5 13l4 4L19 7"/></svg>
            <span><?= htmlspecialchars($success) ?></span>
        </div>
    <?php endif; ?>

    <!-- Page Header -->
    <div class="fm-hero">
        <h2>Milestones &amp; Deliverables</h2>
        <p>Define project milestones, track student progress, and review submissions.</p>
    </div>

    <?php if (empty($myProjects)): ?>
        <div class="fm-card">
            <div class="fm-empty">
                <strong style="display:block;color:var(--fm-heading);font-size:1.05rem;margin-bottom:4px;">No Active Projects</strong>
                You have no active guide allocations yet. Milestones can be managed once a project is allocated to you.
            </div>
        </div>
    <?php else: ?>

        <!-- Summary Stats -->
        <div class="fm-stats">
            <div class="fm-stat">
                <span class="fm-stat-label">Total Milestones</span>
                <span class="fm-stat-value"><?= count($milestones) ?></span>
            </div>
            <div class="fm-stat is-weight">
                <span class="fm-stat-label">Total Weightage</span>
                <span class="fm-stat-value <?= $totalWeightage === 100 ? 'ok' : 'warn' ?>"><?= $totalWeightage ?>%</span>
            </div>
            <div class="fm-stat is-approved">
                <span class="fm-stat-label">Approved</span>
                <span class="fm-stat-value ok"><?= $approvedCount ?></span>
            </div>
            <div class="fm-stat is-overdue">
                <span class="fm-stat-label">Overdue</span>
                <span class="fm-stat-value <?= $overdueCount > 0 ? 'bad' : 'dim' ?>"><?= $overdueCount ?></span>
            </div>
        </div>

        <!-- Project Selector -->
        <div class="fm-card fm-selector">
            <form method="GET" action="milestones.php">
                <label for="project_select">Select Project</label>
                <select id="project_select" name="project_id" class="fm-input" onchange="this.form.submit()">
                    <?php foreach ($myProjects as $pr): ?>
                        <option value="<?= (int)$pr['id'] ?>" <?= $selectedProjectId === (int)$pr['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($pr['project_code']) ?> &ndash; <?= htmlspecialchars($pr['title']) ?> (<?= htmlspecialchars($pr['team_name']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>

        <!-- Create Milestone -->
        <div class="fm-card">
            <h3 class="fm-card-title">Create Project Milestone</h3>
            <form method="POST" action="milestones.php?project_id=<?= $selectedProjectId ?>" class="fm-create-grid">
                <?= Csrf::input() ?>
                <input type="hidden" name="action" value="create_milestone">
                <input type="hidden" name="project_id" value="<?= $selectedProjectId ?>">

                <div class="fm-col-title">
                    <label for="new_title">Milestone Title *</label>
                    <input type="text" id="new_title" name="title" class="fm-input" placeholder="e.g. M2: Mid-Term Demo &amp; Code" required maxlength="255" autocomplete="off">
                </div>
                <div class="fm-col-due">
                    <label for="new_due">Due Date *</label>
                    <input type="date" id="new_due" name="due_date" class="fm-input" required>
                </div>
                <div class="fm-col-weight">
                    <label for="new_weight">Weightage %</label>
                    <input type="number" id="new_weight" name="weightage_percent" class="fm-input" value="25" min="0" max="100" inputmode="numeric" required>
                </div>
                <div class="fm-col-desc">
                    <label for="new_desc">Description</label>
                    <input type="text" id="new_desc" name="description" class="fm-input" placeholder="Deliverables and criteria..." autocomplete="off">
                </div>
                <div class="fm-col-btn">
                    <button type="submit" class="fm-btn fm-btn-primary">+ Add Milestone</button>
                </div>
            </form>
        </div>

        <!-- Milestones List -->
        <div class="fm-card">
            <h3 class="fm-card-title">Project Milestones (<?= count($milestones) ?>)</h3>

            <div class="fm-table-wrap">
                <table class="fm-table">
                    <thead>
                        <tr>
                            <th>Milestone</th>
                            <th>Due Date</th>
                            <th>Weight</th>
                            <th>Tasks Progress</th>
                            <th>Status</th>
                            <th>Submission Notes</th>
                            <th style="text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($milestones)): ?>
                            <tr class="fm-empty-row"><td colspan="7" class="fm-empty">No milestones configured for this project yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($milestones as $m): ?>
                                <?php 
                                    $totalTasks = (int)$m['total_tasks'];
                                    $doneTasks = (int)$m['done_tasks'];
                                    $allTasksDone = $totalTasks > 0 && $doneTasks >= $totalTasks;
                                    $displayStatus = ($allTasksDone && !in_array($m['status'], ['approved', 'submitted'], true)) ? 'done' : $m['status'];
                                    $isOverdue = strtotime($m['due_date']) < time() && !in_array($displayStatus, ['approved', 'submitted', 'done'], true); 
                                    $badgeClass = match($displayStatus) {
                                        'approved', 'done' => 'success',
                                        'submitted' => 'info',
                                        'in_progress' => 'warning',
                                        default => 'neutral'
                                    };
                                    $progressPct = $totalTasks > 0 ? (int)round(($doneTasks / $totalTasks) * 100) : 0;
                                    $editPayload = htmlspecialchars((string)json_encode([
                                        'id'                => (int)$m['id'],
                                        'title'             => $m['title'],
                                        'due_date'          => date('Y-m-d', strtotime($m['due_date'])),
                                        'weightage_percent' => (int)$m['weightage_percent'],
                                        'description'       => $m['description'] ?? ''
                                    ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                                ?>
                                <tr class="fm-row <?= $m['status'] === 'submitted' ? 'is-submitted' : '' ?>">
                                    <td class="c-title">
                                        <div class="fm-ms-title"><?= htmlspecialchars($m['title']) ?></div>
                                        <?php if (!empty($m['description'])): ?>
                                            <div class="fm-ms-desc"><?= htmlspecialchars($m['description']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="c-detail c-due" data-label="Due">
                                        <span class="v">
                                            <?php if ($isOverdue): ?>
                                                <span class="fm-due overdue"><?= date('M d, Y', strtotime($m['due_date'])) ?> (OVERDUE)</span>
                                            <?php else: ?>
                                                <span class="fm-due"><?= date('M d, Y', strtotime($m['due_date'])) ?></span>
                                            <?php endif; ?>
                                        </span>
                                    </td>
                                    <td class="c-detail c-weight" data-label="Weight">
                                        <span class="v"><span class="fm-pill"><?= (int)$m['weightage_percent'] ?>%</span></span>
                                    </td>
                                    <td class="c-detail c-progress" data-label="Tasks">
                                        <div class="fm-progress">
                                            <div class="fm-progress-meta"><?= $doneTasks ?> / <?= $totalTasks ?> tasks</div>
                                            <div class="fm-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $progressPct ?>">
                                                <div class="fm-progress-fill <?= $allTasksDone ? 'complete' : '' ?>" style="width:<?= $progressPct ?>%;"></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="c-status">
                                        <span class="fm-badge <?= $badgeClass ?>"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', (string)$displayStatus))) ?></span>
                                    </td>
                                    <td class="c-detail c-notes" data-label="Notes">
                                        <span class="v">
                                            <?php if (!empty($m['submission_notes'])): ?>
                                                <div class="fm-notes" title="<?= htmlspecialchars($m['submission_notes']) ?>"><?= htmlspecialchars($m['submission_notes']) ?></div>
                                            <?php else: ?>
                                                <span class="fm-no-notes">No notes</span>
                                            <?php endif; ?>
                                        </span>
                                    </td>
                                    <td class="c-actions">
                                        <div class="fm-actions">
                                            <?php if ($m['status'] === 'submitted'): ?>
                                                <form method="POST" action="milestones.php?project_id=<?= $selectedProjectId ?>">
                                                    <?= Csrf::input() ?>
                                                    <input type="hidden" name="action" value="approve_milestone">
                                                    <input type="hidden" name="milestone_id" value="<?= (int)$m['id'] ?>">
                                                    <input type="hidden" name="decision" value="approved">
                                                    <button type="submit" class="fm-btn fm-btn-success fm-btn-sm">Approve</button>
                                                </form>
                                                <form method="POST" action="milestones.php?project_id=<?= $selectedProjectId ?>">
                                                    <?= Csrf::input() ?>
                                                    <input type="hidden" name="action" value="approve_milestone">
                                                    <input type="hidden" name="milestone_id" value="<?= (int)$m['id'] ?>">
                                                    <input type="hidden" name="decision" value="in_progress">
                                                    <button type="submit" class="fm-btn fm-btn-warn fm-btn-sm">Need Work</button>
                                                </form>
                                            <?php endif; ?>

                                            <button type="button" class="fm-btn fm-btn-edit fm-btn-sm fm-icon-btn js-edit-milestone"
                                                    data-milestone="<?= $editPayload ?>"
                                                    title="Edit Milestone" aria-label="Edit Milestone">
                                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                                <span class="fm-btn-text">Edit</span>
                                            </button>

                                            <button type="button" class="fm-btn fm-btn-del fm-btn-sm fm-icon-btn js-delete-milestone"
                                                    data-id="<?= (int)$m['id'] ?>"
                                                    data-title="<?= htmlspecialchars($m['title'], ENT_QUOTES, 'UTF-8') ?>"
                                                    title="Delete Milestone" aria-label="Delete Milestone">
                                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path><line x1="10" y1="11" x2="10" y2="17"></line><line x1="14" y1="11" x2="14" y2="17"></line></svg>
                                                <span class="fm-btn-text">Delete</span>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Edit Milestone Modal -->
<div id="editMilestoneModal" class="fm-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="editModalTitle">
    <div class="fm-modal">
        <div class="fm-modal-head">
            <h3 id="editModalTitle">Edit Milestone</h3>
            <button type="button" class="fm-modal-close" data-close="editMilestoneModal" aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="milestones.php?project_id=<?= $selectedProjectId ?>">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="edit_milestone">
            <input type="hidden" name="milestone_id" id="edit_milestone_id">

            <div class="fm-field">
                <label for="edit_title">Milestone Title *</label>
                <input type="text" id="edit_title" name="title" class="fm-input" required maxlength="255" autocomplete="off">
            </div>
            <div class="fm-field-row">
                <div>
                    <label for="edit_due_date">Due Date *</label>
                    <input type="date" id="edit_due_date" name="due_date" class="fm-input" required>
                </div>
                <div>
                    <label for="edit_weightage">Weightage % *</label>
                    <input type="number" id="edit_weightage" name="weightage_percent" class="fm-input" min="0" max="100" inputmode="numeric" required>
                </div>
            </div>
            <div class="fm-field" style="margin-bottom:0;">
                <label for="edit_description">Description</label>
                <textarea id="edit_description" name="description" class="fm-input" rows="3" placeholder="Deliverables and criteria..."></textarea>
            </div>

            <div class="fm-modal-foot">
                <button type="button" class="fm-btn fm-btn-ghost" data-close="editMilestoneModal">Cancel</button>
                <button type="submit" class="fm-btn fm-btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div id="deleteMilestoneModal" class="fm-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="deleteModalTitle">
    <div class="fm-modal fm-modal-sm">
        <div class="fm-modal-head">
            <h3 id="deleteModalTitle" class="danger">Delete Milestone</h3>
            <button type="button" class="fm-modal-close" data-close="deleteMilestoneModal" aria-label="Close">&times;</button>
        </div>
        <p class="fm-modal-text">Are you sure you want to permanently delete <strong id="delete_milestone_title"></strong>?</p>
        <p class="fm-modal-note">This action cannot be undone.</p>
        <form method="POST" action="milestones.php?project_id=<?= $selectedProjectId ?>">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="delete_milestone">
            <input type="hidden" name="milestone_id" id="delete_milestone_id">
            <div class="fm-modal-foot">
                <button type="button" class="fm-btn fm-btn-ghost" data-close="deleteMilestoneModal">Cancel</button>
                <button type="submit" class="fm-btn fm-btn-danger">Delete Permanently</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    function openModal(id, focusId) {
        var el = document.getElementById(id);
        if (!el) return;
        el.classList.add('open');
        document.body.classList.add('fm-modal-open');
        if (focusId) {
            var f = document.getElementById(focusId);
            if (f) setTimeout(function () { f.focus(); }, 60);
        }
    }

    function closeModal(id) {
        var el = document.getElementById(id);
        if (el) el.classList.remove('open');
        if (!document.querySelector('.fm-modal-backdrop.open')) {
            document.body.classList.remove('fm-modal-open');
        }
    }

    document.querySelectorAll('.js-edit-milestone').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var m;
            try { m = JSON.parse(btn.getAttribute('data-milestone')); } catch (e) { return; }
            document.getElementById('edit_milestone_id').value = m.id;
            document.getElementById('edit_title').value = m.title;
            document.getElementById('edit_due_date').value = m.due_date;
            document.getElementById('edit_weightage').value = m.weightage_percent;
            document.getElementById('edit_description').value = m.description || '';
            openModal('editMilestoneModal', 'edit_title');
        });
    });

    document.querySelectorAll('.js-delete-milestone').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('delete_milestone_id').value = btn.getAttribute('data-id');
            document.getElementById('delete_milestone_title').textContent = btn.getAttribute('data-title');
            openModal('deleteMilestoneModal');
        });
    });

    document.querySelectorAll('[data-close]').forEach(function (btn) {
        btn.addEventListener('click', function () { closeModal(btn.getAttribute('data-close')); });
    });

    document.querySelectorAll('.fm-modal-backdrop').forEach(function (backdrop) {
        backdrop.addEventListener('click', function (e) {
            if (e.target === backdrop) closeModal(backdrop.id);
        });
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.fm-modal-backdrop.open').forEach(function (m) { closeModal(m.id); });
        }
    });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>