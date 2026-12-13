<?php
/**
 * Capstone Nexus - Student Milestones & Tasks (student/milestones.php)
 * Module 6: View guide milestones, submit milestone deliverables with notes,
 * create and update individual task completion statuses (todo, in_progress, review, done).
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Fluid type scale with clamp(), 16px form controls (prevents Android zoom-on-focus)
 * - 44-48px touch targets, full-width actions on phones
 * - Task table collapses into stacked task cards on small screens
 * - Per-milestone progress bar, safe-area aware, reduced-motion aware
 */

declare(strict_types=1);

$pageTitle = 'Milestones & Tasks Breakdown';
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

Auth::requireRole('student');

$studentId = Auth::id();
$error = $_SESSION['flash_error'] ?? null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);
$project = null;
$milestones = [];
$teamMembers = [];

try {
    $pdo = Database::getConnection();

    // Fetch student project
    $stmtPrj = $pdo->prepare("
        SELECT p.id, p.project_code, p.title, t.id as team_id, tm.role_in_team,
               (SELECT faculty_id FROM guide_allocations WHERE project_id = p.id AND status = 'active' LIMIT 1) as guide_id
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

        // Handle Task / Milestone Submissions
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Csrf::enforce();
            $action = $_POST['action'] ?? '';

            if ($action === 'assign_task') {
                if (!$isLeader) {
                    $error = 'Only the team leader can assign or unassign tasks.';
                } else {
                    $taskId = (int)($_POST['task_id'] ?? 0);
                    $assignedTo = (int)($_POST['assigned_to_user_id'] ?? 0);
                    if ($taskId > 0) {
                        if ($assignedTo > 0) {
                            $stmtAssign = $pdo->prepare("
                                UPDATE tasks
                                SET assigned_to_user_id = :uid
                                WHERE id = :task_id
                                  AND milestone_id IN (SELECT id FROM milestones WHERE project_id = :pid)
                            ");
                            $stmtAssign->execute([
                                ':uid'     => $assignedTo,
                                ':task_id' => $taskId,
                                ':pid'     => $project['id']
                            ]);
                            $success = 'Task assigned to teammate.';
                        } else {
                            $stmtUnassign = $pdo->prepare("
                                UPDATE tasks
                                SET assigned_to_user_id = NULL, status = 'todo'
                                WHERE id = :task_id
                                  AND milestone_id IN (SELECT id FROM milestones WHERE project_id = :pid)
                            ");
                            $stmtUnassign->execute([
                                ':task_id' => $taskId,
                                ':pid'     => $project['id']
                            ]);
                            $stmtResetMs = $pdo->prepare("
                                UPDATE milestones
                                SET status = 'pending'
                                WHERE id = (SELECT milestone_id FROM tasks WHERE id = :task_id)
                                  AND project_id = :pid
                                  AND status != 'approved'
                            ");
                            $stmtResetMs->execute([
                                ':task_id' => $taskId,
                                ':pid'     => $project['id']
                            ]);
                            $success = 'Task unassigned and reset to To-Do.';
                        }
                    } else {
                        $error = 'Invalid task selected.';
                    }
                }
            } elseif ($action === 'submit_milestone') {
                if (!$isLeader) {
                    $error = 'Only the team leader can submit milestone deliverables.';
                } else {
                $milestoneId = (int)($_POST['milestone_id'] ?? 0);
                $notes = trim((string)($_POST['submission_notes'] ?? ''));

                $stmtMSub = $pdo->prepare("
                    UPDATE milestones 
                    SET status = 'submitted', submitted_at = CURRENT_TIMESTAMP, submission_notes = :notes, updated_at = CURRENT_TIMESTAMP
                    WHERE id = :id AND project_id = :pid
                ");
                $stmtMSub->execute([':notes' => $notes, ':id' => $milestoneId, ':pid' => $projectId]);

                if (!empty($project['guide_id'])) {
                    NotificationManager::notify(
                        (int)$project['guide_id'],
                        "Milestone Deliverable Submitted",
                        "Project {$project['project_code']} submitted milestone deliverables for review.",
                        'info',
                        'faculty/milestones.php'
                    );
                }

                $success = "Milestone deliverables successfully transmitted to your faculty guide.";
                }
            } elseif ($action === 'create_task') {
                if (!$isLeader) {
                    $error = 'Only the team leader can add tasks.';
                } else {
                $milestoneId = (int)($_POST['milestone_id'] ?? 0);
                $title = trim((string)($_POST['task_title'] ?? ''));
                $priority = $_POST['priority'] ?? 'medium';
                $assignedTo = (int)($_POST['assigned_to_user_id'] ?? 0);
                $dueDate = trim((string)($_POST['task_due_date'] ?? ''));

                $validator = new Validator($_POST);
                $validator->required('task_title');

                if (!$validator->isValid()) {
                    $error = $validator->getFirstError();
                } else {
                    $stmtTask = $pdo->prepare("
                        INSERT INTO tasks (milestone_id, title, priority, status, assigned_to_user_id, due_date, created_by_user_id)
                        VALUES (:mid, :title, :priority, 'todo', :assigned, :due, :uid)
                    ");
                    $stmtTask->execute([
                        ':mid'      => $milestoneId,
                        ':title'    => $title,
                        ':priority' => $priority,
                        ':assigned' => $assignedTo > 0 ? $assignedTo : null,
                        ':due'      => $dueDate ?: null,
                        ':uid'      => $studentId
                    ]);

                    $success = "Sprint task successfully logged.";
                }
                }
            } elseif ($action === 'update_task_status') {
                $taskId = (int)($_POST['task_id'] ?? 0);
                $newStatus = $_POST['status'] ?? 'todo';

                if (in_array($newStatus, ['todo', 'in_progress', 'review', 'done'], true)) {
                    $stmtLock = $pdo->prepare("
                        SELECT COUNT(*) AS total_tasks,
                               SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) AS done_tasks
                        FROM tasks
                        WHERE milestone_id = (
                            SELECT milestone_id FROM tasks
                            WHERE id = :tid
                              AND milestone_id IN (SELECT id FROM milestones WHERE project_id = :pid)
                        )
                    ");
                    $stmtLock->execute([':tid' => $taskId, ':pid' => $projectId]);
                    $lockRow = $stmtLock->fetch();

                    if ($lockRow && (int)$lockRow['total_tasks'] > 0 && (int)$lockRow['done_tasks'] >= (int)$lockRow['total_tasks']) {
                        $error = 'All tasks in this milestone are completed and locked.';
                    } else {
                        $stmtUpdTask = $pdo->prepare("
                            UPDATE tasks 
                            SET status = :status, updated_at = CURRENT_TIMESTAMP
                            WHERE id = :tid
                              AND assigned_to_user_id = :uid
                              AND milestone_id IN (SELECT id FROM milestones WHERE project_id = :pid)
                        ");
                        $stmtUpdTask->execute([
                            ':status' => $newStatus,
                            ':tid'    => $taskId,
                            ':uid'    => $studentId,
                            ':pid'    => $projectId
                        ]);
                        if ($stmtUpdTask->rowCount() > 0) {
                            $success = "Task status transitioned to " . ucwords(str_replace('_', ' ', $newStatus));
                        } else {
                            $error = "Only the assigned teammate can update this task's status.";
                        }
                    }
                }
            }

            if ($success !== null) {
                $_SESSION['flash_success'] = $success;
            }
            if ($error !== null) {
                $_SESSION['flash_error'] = $error;
            }
            header('Location: milestones.php');
            exit;
        }

        // Fetch team members for task assignment
        $stmtMems = $pdo->prepare("
            SELECT u.id, u.full_name
            FROM team_members tm
            JOIN users u ON tm.student_id = u.id
            WHERE tm.team_id = :tid
            ORDER BY u.full_name ASC
        ");
        $stmtMems->execute([':tid' => $project['team_id']]);
        $teamMembers = $stmtMems->fetchAll();

        // Fetch milestones
        $stmtMilestones = $pdo->prepare("SELECT * FROM milestones WHERE project_id = :pid ORDER BY due_date ASC");
        $stmtMilestones->execute([':pid' => $projectId]);
        $milestones = $stmtMilestones->fetchAll();
    }

} catch (\Throwable $e) {
    error_log("Student milestones error: " . $e->getMessage());
    $error = 'Service unavailable: Unable to complete project milestone operation.';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $_SESSION['flash_error'] = $error;
        header('Location: milestones.php');
        exit;
    }
}

require_once __DIR__ . '/../includes/header.php';
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f0f9ff">

<style>
    /* -------------------------------------------------------------
       Luminous Light-Mode Institutional Workspace Theme (Mobile-first)
       ------------------------------------------------------------- */
    :root {
        --ms-surface-glass: rgba(255, 255, 255, 0.82);
        --ms-surface-glass-sub: rgba(255, 255, 255, 0.65);
        --ms-surface-hover: rgba(255, 255, 255, 0.96);
        --ms-border: rgba(255, 255, 255, 0.9);
        --ms-border-subtle: rgba(186, 230, 253, 0.65);
        --ms-border-highlight: rgba(234, 88, 12, 0.28);
        --ms-text-heading: #0f172a;
        --ms-text-body: #475569;
        --ms-text-muted: #64748b;
        --ms-primary: #EA580C;
        --ms-primary-dark: #C2410C;
        --ms-sky: #38bdf8;
        --ms-indigo: #6366f1;
        --ms-emerald: #059669;
        --ms-amber: #d97706;
        --ms-rose: #e11d48;
        --ms-shadow-card: 0 20px 45px -12px rgba(14, 165, 233, 0.14), 0 0 0 1px rgba(255, 255, 255, 0.95);
        --ms-shadow-hover: 0 24px 50px -10px rgba(234, 88, 12, 0.18), 0 6px 14px -3px rgba(0, 0, 0, 0.04);
        --ms-shadow-subtle: 0 4px 16px -2px rgba(14, 165, 233, 0.08);
        --ms-pad-card: 28px 30px;
        --ms-pad-hero: 32px 36px;
        --ms-radius-card: 22px;
        --ms-tap: 46px;
    }

    .milestone-container,
    .milestone-container *,
    .milestone-container *::before,
    .milestone-container *::after {
        box-sizing: border-box;
    }

    .milestone-container {
        max-width: 1240px;
        width: 100%;
        margin: 0 auto;
        position: relative;
        z-index: 1;
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Roboto', sans-serif;
        color: var(--ms-text-body);
        padding: 0 0 calc(3rem + env(safe-area-inset-bottom, 0px));
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }

    .milestone-container button,
    .milestone-container select,
    .milestone-container summary {
        touch-action: manipulation;
    }

    /* Alerts */
    .ms-alert {
        display: flex;
        align-items: flex-start;
        gap: 12px;
        margin-bottom: 20px;
        padding: 14px 18px;
        border-radius: 16px;
        background: var(--ms-surface-glass);
        border: 1px solid var(--ms-border);
        box-shadow: var(--ms-shadow-subtle);
        font-size: 0.92rem;
        font-weight: 600;
        line-height: 1.45;
    }
    .ms-alert svg { flex-shrink: 0; margin-top: 1px; }
    .ms-alert-error { border-left: 5px solid var(--ms-rose); color: var(--ms-rose); }
    .ms-alert-success { border-left: 5px solid var(--ms-emerald); color: var(--ms-emerald); }

    /* Top Hero Header Card */
    .milestone-hero {
        background: var(--ms-surface-glass);
        backdrop-filter: blur(28px);
        -webkit-backdrop-filter: blur(28px);
        border: 1px solid var(--ms-border);
        border-radius: 24px;
        padding: var(--ms-pad-hero);
        box-shadow: var(--ms-shadow-card);
        margin-bottom: 28px;
        position: relative;
        overflow: hidden;
    }

    .milestone-hero::before {
        content: '';
        position: absolute;
        top: 0; left: 0; right: 0;
        height: 3px;
        background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1);
    }

    .hero-meta-badges {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-bottom: 12px;
        flex-wrap: wrap;
    }

    .hero-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.4rem, 5.4vw, 2rem);
        font-weight: 800;
        color: var(--ms-text-heading);
        letter-spacing: -0.03em;
        line-height: 1.2;
        margin: 0 0 8px;
    }

    .hero-desc {
        font-size: clamp(0.88rem, 3.4vw, 0.95rem);
        color: var(--ms-text-muted);
        line-height: 1.55;
        margin: 0;
    }

    .hero-empty { text-align: center; padding: 56px 24px; }
    .hero-empty-icon {
        width: 68px; height: 68px; border-radius: 50%;
        background: rgba(234, 88, 12, 0.08);
        border: 1px solid rgba(234, 88, 12, 0.2);
        display: flex; align-items: center; justify-content: center;
        margin: 0 auto 18px; color: var(--ms-primary);
    }
    .hero-empty .hero-desc { max-width: 440px; margin: 0 auto 20px; }

    /* Milestone stream */
    .milestone-stream { display: flex; flex-direction: column; gap: 24px; }

    /* Milestone Cards */
    .milestone-card {
        background: var(--ms-surface-glass);
        backdrop-filter: blur(24px);
        -webkit-backdrop-filter: blur(24px);
        border: 1px solid var(--ms-border);
        border-radius: var(--ms-radius-card);
        padding: var(--ms-pad-card);
        box-shadow: var(--ms-shadow-card);
        transition: transform 0.28s cubic-bezier(0.16, 1, 0.3, 1),
                    box-shadow 0.28s cubic-bezier(0.16, 1, 0.3, 1),
                    border-color 0.28s ease;
        position: relative;
        min-width: 0;
    }

    @media (hover: hover) {
        .milestone-card:hover {
            transform: translateY(-2px);
            box-shadow: var(--ms-shadow-hover);
            border-color: rgba(234, 88, 12, 0.3);
        }
    }

    .milestone-card-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        flex-wrap: wrap;
        gap: 16px;
        margin-bottom: 16px;
        padding-bottom: 16px;
        border-bottom: 1px solid var(--ms-border-subtle);
    }

    .milestone-head-main { flex: 1 1 280px; min-width: 0; }

    .milestone-title-row {
        display: flex;
        align-items: center;
        gap: 8px 10px;
        margin-bottom: 8px;
        flex-wrap: wrap;
    }

    .milestone-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.05rem, 4.4vw, 1.25rem);
        font-weight: 800;
        color: var(--ms-text-heading);
        letter-spacing: -0.01em;
        line-height: 1.3;
        margin: 0;
        flex: 1 1 100%;
    }

    .milestone-subinfo {
        font-size: 0.84rem;
        color: var(--ms-text-muted);
        display: flex;
        align-items: center;
        gap: 6px 12px;
        flex-wrap: wrap;
    }

    .due-date-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-weight: 600;
    }

    .due-date-pill.overdue {
        color: var(--ms-rose);
        background: rgba(225, 29, 72, 0.08);
        padding: 3px 9px;
        border-radius: 6px;
        border: 1px solid rgba(225, 29, 72, 0.2);
    }

    /* Progress */
    .ms-progress { margin-top: 14px; }
    .ms-progress-meta {
        display: flex; justify-content: space-between; align-items: center;
        font-size: 0.78rem; font-weight: 600; color: var(--ms-text-muted);
        margin-bottom: 6px;
    }
    .ms-progress-track {
        height: 8px; border-radius: 100px;
        background: rgba(186, 230, 253, 0.45);
        overflow: hidden;
    }
    .ms-progress-fill {
        height: 100%; border-radius: 100px;
        background: linear-gradient(90deg, #EA580C, #38bdf8);
        transition: width 0.6s cubic-bezier(0.16, 1, 0.3, 1);
    }
    .ms-progress-fill.complete { background: linear-gradient(90deg, #059669, #34d399); }

    /* Status badges */
    .status-badge {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.74rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        padding: 6px 12px;
        border-radius: 100px;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        line-height: 1;
        white-space: nowrap;
    }

    .status-approved { background: rgba(5, 150, 105, 0.1); color: var(--ms-emerald); border: 1px solid rgba(5, 150, 105, 0.25); }
    .status-submitted { background: rgba(234, 88, 12, 0.1); color: var(--ms-primary); border: 1px solid rgba(234, 88, 12, 0.25); }
    .status-warning { background: rgba(217, 119, 6, 0.1); color: var(--ms-amber); border: 1px solid rgba(217, 119, 6, 0.25); }
    .status-neutral { background: rgba(100, 116, 139, 0.08); color: var(--ms-text-muted); border: 1px solid rgba(100, 116, 139, 0.2); }

    /* Deliverable submission */
    .deliverable-disclosure { position: relative; flex: 0 0 auto; }
    .deliverable-disclosure summary,
    .add-task-disclosure summary { list-style: none; outline: none; }
    .deliverable-disclosure summary::-webkit-details-marker,
    .add-task-disclosure summary::-webkit-details-marker { display: none; }

    .btn-submit-deliverable {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        min-height: var(--ms-tap);
        padding: 10px 20px;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.88rem;
        font-weight: 700;
        color: #ffffff;
        background: linear-gradient(135deg, #EA580C 0%, #C2410C 100%);
        border: 1px solid rgba(255, 255, 255, 0.3);
        border-radius: 12px;
        box-shadow: 0 4px 14px rgba(234, 88, 12, 0.32);
        cursor: pointer;
        user-select: none;
        -webkit-user-select: none;
        transition: transform 0.24s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.24s ease, background 0.24s ease;
    }

    .btn-submit-deliverable:active { transform: scale(0.97); }
    @media (hover: hover) {
        .btn-submit-deliverable:hover {
            transform: translateY(-1.5px);
            box-shadow: 0 8px 20px rgba(234, 88, 12, 0.45);
            background: linear-gradient(135deg, #C2410C 0%, #9A3412 100%);
        }
    }
    .btn-submit-deliverable:focus-visible,
    .btn-quick-task:focus-visible,
    .btn-save-task:focus-visible,
    .btn-dispatch-deliverable:focus-visible {
        outline: 3px solid rgba(56, 189, 248, 0.6);
        outline-offset: 2px;
    }

    .deliverable-form-panel {
        margin-top: 14px;
        background: rgba(255, 255, 255, 0.97);
        backdrop-filter: blur(20px);
        -webkit-backdrop-filter: blur(20px);
        border: 1px solid var(--ms-border-subtle);
        border-radius: 16px;
        padding: 20px 22px;
        box-shadow: var(--ms-shadow-card);
        width: 100%;
        max-width: 480px;
        animation: dropOpen 0.25s cubic-bezier(0.16, 1, 0.3, 1);
    }

    @keyframes dropOpen {
        from { opacity: 0; transform: translateY(-8px); }
        to { opacity: 1; transform: translateY(0); }
    }

    .deliverable-form-panel label {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.84rem;
        font-weight: 700;
        color: var(--ms-text-heading);
        margin-bottom: 8px;
        display: block;
    }

    .deliverable-textarea {
        width: 100%;
        min-height: 110px;
        padding: 12px 14px;
        font-size: 16px; /* prevents Android/iOS zoom on focus */
        line-height: 1.5;
        font-family: 'Inter', sans-serif;
        color: var(--ms-text-heading);
        background: rgba(248, 250, 252, 0.85);
        border: 1px solid var(--ms-border-subtle);
        border-radius: 12px;
        transition: all 0.2s ease;
        resize: vertical;
        box-shadow: inset 0 2px 4px rgba(0, 0, 0, 0.02);
    }

    .deliverable-textarea:focus {
        outline: none;
        background: #ffffff;
        border-color: var(--ms-primary);
        box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.18);
    }

    .btn-dispatch-deliverable {
        width: 100%;
        min-height: var(--ms-tap);
        margin-top: 12px;
        padding: 11px 18px;
        background: linear-gradient(135deg, #059669 0%, #047857 100%);
        color: #ffffff;
        border: none;
        border-radius: 12px;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.92rem;
        font-weight: 700;
        cursor: pointer;
        box-shadow: 0 4px 12px rgba(5, 150, 105, 0.3);
        transition: all 0.2s ease;
    }
    .btn-dispatch-deliverable:active { transform: scale(0.98); }
    @media (hover: hover) {
        .btn-dispatch-deliverable:hover {
            background: linear-gradient(135deg, #047857 0%, #065f46 100%);
            transform: translateY(-1px);
            box-shadow: 0 6px 16px rgba(5, 150, 105, 0.45);
        }
    }

    .milestone-desc {
        font-size: 0.92rem;
        color: var(--ms-text-body);
        line-height: 1.65;
        margin: 0 0 18px;
    }

    /* Submission notes */
    .submission-notes-box {
        background: rgba(240, 249, 255, 0.65);
        border: 1px solid var(--ms-border-subtle);
        border-radius: 14px;
        padding: 14px 18px;
        font-size: 0.88rem;
        line-height: 1.55;
        color: var(--ms-text-body);
        margin-bottom: 20px;
    }
    .submission-notes-box strong {
        color: var(--ms-text-heading);
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-weight: 700;
    }

    /* Tasks */
    .tasks-subsurface {
        background: rgba(248, 250, 252, 0.7);
        border: 1px solid var(--ms-border-subtle);
        border-radius: 18px;
        padding: 22px;
        margin-top: 16px;
    }

    .tasks-subsurface-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 16px;
        flex-wrap: wrap;
        gap: 12px;
    }

    .tasks-subsurface-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 1rem;
        font-weight: 800;
        color: var(--ms-text-heading);
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }

    .add-task-disclosure { flex: 0 0 auto; }

    .btn-quick-task {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        min-height: 42px;
        padding: 8px 16px;
        background: rgba(255, 255, 255, 0.95);
        border: 1px solid var(--ms-border-subtle);
        border-radius: 10px;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.84rem;
        font-weight: 700;
        color: var(--ms-primary);
        cursor: pointer;
        box-shadow: var(--ms-shadow-subtle);
        user-select: none;
        -webkit-user-select: none;
        transition: all 0.2s ease;
    }
    .btn-quick-task:active { transform: scale(0.97); }
    @media (hover: hover) {
        .btn-quick-task:hover {
            background: #ffffff;
            color: var(--ms-primary-dark);
            border-color: rgba(234, 88, 12, 0.35);
            transform: translateY(-1px);
        }
    }

    .add-task-inline-form {
        margin-top: 14px;
        background: #ffffff;
        border: 1px solid var(--ms-border-subtle);
        border-radius: 16px;
        padding: 18px 20px;
        box-shadow: var(--ms-shadow-subtle);
        display: flex;
        gap: 12px;
        flex-wrap: wrap;
        align-items: flex-end;
        animation: dropOpen 0.22s cubic-bezier(0.16, 1, 0.3, 1);
    }
    .add-task-inline-form .f-title    { flex: 1 1 220px; min-width: 0; }
    .add-task-inline-form .f-priority { flex: 0 1 120px; min-width: 0; }
    .add-task-inline-form .f-assign   { flex: 1 1 160px; min-width: 0; }
    .add-task-inline-form .f-due      { flex: 0 1 150px; min-width: 0; }

    .input-task-item {
        width: 100%;
        min-height: var(--ms-tap);
        padding: 10px 14px;
        font-size: 16px; /* prevents Android zoom on focus */
        font-family: 'Inter', sans-serif;
        color: var(--ms-text-heading);
        background: rgba(248, 250, 252, 0.9);
        border: 1px solid var(--ms-border-subtle);
        border-radius: 12px;
        transition: all 0.2s ease;
    }
    .input-task-item:focus {
        outline: none;
        background: #ffffff;
        border-color: var(--ms-primary);
        box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.15);
    }

    .btn-save-task {
        min-height: var(--ms-tap);
        padding: 10px 22px;
        background: linear-gradient(135deg, #EA580C 0%, #C2410C 100%);
        color: #ffffff;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.9rem;
        font-weight: 700;
        border: none;
        border-radius: 12px;
        cursor: pointer;
        box-shadow: 0 3px 10px rgba(234, 88, 12, 0.3);
        transition: all 0.2s ease;
    }
    .btn-save-task:active { transform: scale(0.98); }
    @media (hover: hover) {
        .btn-save-task:hover {
            background: linear-gradient(135deg, #C2410C 0%, #9A3412 100%);
            transform: translateY(-1px);
            box-shadow: 0 5px 14px rgba(234, 88, 12, 0.45);
        }
    }

    /* Task table (desktop / tablet) */
    .task-table-wrapper {
        width: 100%;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        border-radius: 14px;
        border: 1px solid var(--ms-border-subtle);
        background: #ffffff;
        box-shadow: var(--ms-shadow-subtle);
    }

    .task-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.86rem;
        text-align: left;
    }

    .task-table th {
        background: rgba(240, 246, 255, 0.7);
        color: var(--ms-text-muted);
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.74rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        padding: 12px 16px;
        border-bottom: 1px solid var(--ms-border-subtle);
        white-space: nowrap;
    }

    .task-table td {
        padding: 13px 16px;
        border-bottom: 1px solid var(--ms-border-subtle);
        color: var(--ms-text-body);
        vertical-align: middle;
    }
    .task-table tr:last-child td { border-bottom: none; }
    @media (hover: hover) {
        .task-table tbody tr:hover td { background-color: rgba(234, 88, 12, 0.03); }
    }

    .task-title-cell { color: var(--ms-text-heading); font-weight: 600; font-size: 0.9rem; min-width: 180px; }
    .task-assignee-cell { font-weight: 500; }
    .task-date-cell { font-size: 0.82rem; color: var(--ms-text-muted); white-space: nowrap; }
    .task-status-cell { text-align: right; }

    .select-task-status {
        min-height: 40px;
        padding: 6px 28px 6px 12px;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.82rem;
        font-weight: 700;
        border-radius: 10px;
        border: 1px solid var(--ms-border-subtle);
        background-color: #ffffff;
        color: var(--ms-text-heading);
        cursor: pointer;
        transition: all 0.2s ease;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
    }
    .select-task-status:focus {
        outline: none;
        border-color: var(--ms-primary);
        box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.15);
    }

    .priority-pill {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 4px 9px;
        border-radius: 6px;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 0.72rem;
        font-weight: 700;
        text-transform: uppercase;
    }
    .priority-critical { background: rgba(225, 29, 72, 0.1); color: var(--ms-rose); border: 1px solid rgba(225, 29, 72, 0.25); }
    .priority-high { background: rgba(217, 119, 6, 0.1); color: var(--ms-amber); border: 1px solid rgba(217, 119, 6, 0.25); }
    .priority-medium { background: rgba(234, 88, 12, 0.1); color: var(--ms-primary); border: 1px solid rgba(234, 88, 12, 0.25); }
    .priority-low { background: rgba(100, 116, 139, 0.1); color: var(--ms-text-muted); border: 1px solid rgba(100, 116, 139, 0.2); }

    .empty-state-notice {
        text-align: center;
        padding: 28px 16px;
        color: var(--ms-text-muted);
        font-size: 0.9rem;
        line-height: 1.55;
    }
    .empty-card { text-align: center; padding: 48px 20px; }
    .empty-card-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: 1.1rem; font-weight: 700; color: var(--ms-text-heading); margin-bottom: 4px;
    }
    .empty-card p { font-size: 0.88rem; color: var(--ms-text-muted); margin: 0; }

    /* =============================================================
       Responsive breakpoints
       ============================================================= */

    /* Tablet */
    @media (max-width: 900px) {
        :root { --ms-pad-card: 24px 24px; --ms-pad-hero: 28px 28px; }
        .milestone-hero { margin-bottom: 22px; }
        .milestone-stream { gap: 20px; }
    }

    /* Phones: stacked cards, full-width actions */
    @media (max-width: 720px) {
        :root { --ms-pad-card: 18px 16px; --ms-pad-hero: 22px 18px; --ms-radius-card: 20px; }

        .milestone-hero { border-radius: 20px; margin-bottom: 18px; }
        .hero-empty { padding: 40px 18px; }
        .milestone-stream { gap: 16px; }

        /* Lighter blur = smoother scrolling on mid-range Android */
        .milestone-hero,
        .milestone-card { backdrop-filter: blur(14px); -webkit-backdrop-filter: blur(14px); }

        .milestone-card-header { flex-direction: column; align-items: stretch; gap: 14px; }
        .milestone-head-main { flex: 1 1 auto; }

        .deliverable-disclosure { width: 100%; }
        .deliverable-disclosure summary { width: 100%; }
        .deliverable-form-panel { max-width: 100%; padding: 16px; }

        .tasks-subsurface { padding: 14px; border-radius: 16px; }
        .tasks-subsurface-header { flex-direction: column; align-items: stretch; }
        .add-task-disclosure { width: 100%; }
        .add-task-disclosure summary { width: 100%; }

        .add-task-inline-form {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            padding: 16px;
        }
        .add-task-inline-form .f-title,
        .add-task-inline-form .f-assign { grid-column: 1 / -1; }
        .add-task-inline-form .btn-save-task { grid-column: 1 / -1; width: 100%; }

        /* Table -> task cards */
        .task-table-wrapper { background: transparent; border: none; box-shadow: none; overflow: visible; }
        .task-table, .task-table tbody, .task-table tr, .task-table td { display: block; width: 100%; }
        .task-table thead { display: none; }

        .task-table tbody { display: flex; flex-direction: column; gap: 12px; }
        .task-table tr {
            background: #ffffff;
            border: 1px solid var(--ms-border-subtle);
            border-radius: 16px;
            padding: 14px 16px;
            box-shadow: var(--ms-shadow-subtle);
        }
        .task-table td {
            padding: 8px 0;
            border-bottom: 1px dashed var(--ms-border-subtle);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
            text-align: right;
        }
        .task-table td::before {
            content: attr(data-label);
            flex: 0 0 auto;
            font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: var(--ms-text-muted);
            text-align: left;
        }
        .task-table td.task-title-cell {
            display: block;
            text-align: left;
            font-size: 0.98rem;
            line-height: 1.4;
            min-width: 0;
            padding: 0 0 10px;
        }
        .task-table td.task-title-cell::before { content: none; }
        .task-table td.task-status-cell {
            border-bottom: none;
            padding: 12px 0 0;
        }
        .task-table td.task-status-cell form { flex: 1 1 auto; display: block; }
        .select-task-status { width: 100%; min-height: var(--ms-tap); font-size: 16px; }
        .task-table td.task-status-cell .status-badge { margin-left: auto; }
    }

    /* Small Android phones (≤ 400px) */
    @media (max-width: 400px) {
        .milestone-container { font-size: 0.95rem; }
        .add-task-inline-form { grid-template-columns: 1fr; }
        .status-badge { font-size: 0.7rem; padding: 5px 10px; }
        .btn-submit-deliverable, .btn-quick-task { font-size: 0.84rem; }
    }

    /* Landscape phones: keep panels compact */
    @media (max-height: 480px) and (orientation: landscape) {
        .deliverable-textarea { min-height: 80px; }
    }

    @media (prefers-reduced-motion: reduce) {
        .milestone-card, .btn-submit-deliverable, .btn-quick-task, .btn-save-task,
        .btn-dispatch-deliverable, .ms-progress-fill { transition: none; }
        .deliverable-form-panel, .add-task-inline-form { animation: none; }
    }
</style>

<div class="milestone-container">
    <?php if ($error): ?>
        <div class="ms-alert ms-alert-error" role="alert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="ms-alert ms-alert-success" role="status">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M5 13l4 4L19 7"/></svg>
            <span><?= htmlspecialchars($success) ?></span>
        </div>
    <?php endif; ?>

    <?php if (!$project): ?>
        <div class="milestone-hero hero-empty">
            <div class="hero-empty-icon">
                <svg width="32" height="32" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
            </div>
            <h3 class="hero-title">No Project Assigned</h3>
            <p class="hero-desc">
                You must be enrolled in an active Capstone squad with an approved project proposal to access milestone schedules.
            </p>
            <a href="proposal.php" class="btn btn-primary">Submit Project Proposal &rarr;</a>
        </div>
    <?php else: ?>
        <!-- Hero Header -->
        <div class="milestone-hero">
            <div class="hero-meta-badges">
                <span class="badge badge-info"><?= htmlspecialchars($project['project_code']) ?></span>
                <span class="badge badge-secondary"><?= count($milestones) ?> Milestones Assigned</span>
            </div>
            <h1 class="hero-title">Milestones &amp; Work Breakdown Structure</h1>
            <p class="hero-desc">
                Log development tasks, monitor progress weighting, and transmit finalized deliverables for mentor evaluation.
            </p>
        </div>

        <!-- Milestones Stream -->
        <div class="milestone-stream">
            <?php if (empty($milestones)): ?>
                <div class="milestone-card empty-card">
                    <svg width="40" height="40" fill="none" stroke="var(--ms-text-muted)" viewBox="0 0 24 24" style="margin:0 auto 14px; display:block;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <div class="empty-card-title">No Milestones Configured</div>
                    <p>Your assigned faculty guide has not yet published milestones for this project cycle.</p>
                </div>
            <?php else: ?>
                <?php foreach ($milestones as $m): ?>
                    <?php 
                        // Fetch tasks for this milestone
                        $stmtTasks = $pdo->prepare("
                            SELECT t.*, u.full_name as assigned_name
                            FROM tasks t
                            LEFT JOIN users u ON t.assigned_to_user_id = u.id
                            WHERE t.milestone_id = :mid
                            ORDER BY t.created_at ASC
                        ");
                        $stmtTasks->execute([':mid' => $m['id']]);
                        $tasks = $stmtTasks->fetchAll();

                        $totalTasks = count($tasks);
                        $doneTasks = count(array_filter($tasks, static fn($t): bool => ($t['status'] ?? '') === 'done'));
                        $allTasksDone = $totalTasks > 0 && $doneTasks >= $totalTasks;
                        $progressPct = $totalTasks > 0 ? (int)round(($doneTasks / $totalTasks) * 100) : 0;

                        $displayStatus = ($allTasksDone && !in_array($m['status'], ['approved', 'submitted'], true)) ? 'done' : $m['status'];
                        $isOverdue = strtotime($m['due_date']) < time() && !in_array($displayStatus, ['approved', 'submitted', 'done'], true); 
                        
                        // Status style mapping
                        $statusClass = match($displayStatus) {
                            'approved', 'done' => 'status-approved',
                            'submitted' => 'status-submitted',
                            'in_progress' => 'status-warning',
                            default => 'status-neutral'
                        };
                    ?>
                    <div class="milestone-card">
                        <div class="milestone-card-header">
                            <div class="milestone-head-main">
                                <div class="milestone-title-row">
                                    <h3 class="milestone-title"><?= htmlspecialchars($m['title']) ?></h3>
                                    <span class="status-badge <?= $statusClass ?>">
                                        <?= ucwords(str_replace('_', ' ', $displayStatus)) ?>
                                    </span>
                                    <span class="status-badge status-neutral">
                                        <?= (int)$m['weightage_percent'] ?>% Weight
                                    </span>
                                </div>
                                <div class="milestone-subinfo">
                                    <span class="due-date-pill <?= $isOverdue ? 'overdue' : '' ?>">
                                        <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                                        Due: <?= date('M d, Y', strtotime($m['due_date'])) ?> <?= $isOverdue ? '(OVERDUE)' : '' ?>
                                    </span>
                                    <?php if (!empty($m['submitted_at'])): ?>
                                        <span>&bull; Submitted: <?= date('M d, Y', strtotime($m['submitted_at'])) ?></span>
                                    <?php endif; ?>
                                </div>

                                <?php if ($totalTasks > 0): ?>
                                    <div class="ms-progress">
                                        <div class="ms-progress-meta">
                                            <span><?= $doneTasks ?> of <?= $totalTasks ?> tasks done</span>
                                            <span><?= $progressPct ?>%</span>
                                        </div>
                                        <div class="ms-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $progressPct ?>">
                                            <div class="ms-progress-fill <?= $allTasksDone ? 'complete' : '' ?>" style="width:<?= $progressPct ?>%;"></div>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <?php if ($m['status'] !== 'approved'): ?>
                                <div class="deliverable-disclosure">
                                    <details>
                                        <summary class="btn-submit-deliverable">
                                            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
                                            <span><?= $m['status'] === 'submitted' ? 'Resubmit Deliverables' : 'Submit Deliverables' ?></span>
                                        </summary>
                                        <?php if ($isLeader): ?>
                                        <div class="deliverable-form-panel">
                                            <form method="POST" action="milestones.php">
                                                <?= Csrf::input() ?>
                                                <input type="hidden" name="action" value="submit_milestone">
                                                <input type="hidden" name="milestone_id" value="<?= (int)$m['id'] ?>">

                                                <label for="submission_notes_<?= (int)$m['id'] ?>">Executive Notes / Deliverable Links *</label>
                                                <textarea id="submission_notes_<?= (int)$m['id'] ?>" name="submission_notes" class="deliverable-textarea" placeholder="Detail implemented features, commit tags, repository URLs, or shared doc links..." required><?= htmlspecialchars($m['submission_notes'] ?? '') ?></textarea>

                                                <button type="submit" class="btn-dispatch-deliverable">
                                                    Transmit to Faculty Guide &rarr;
                                                </button>
                                            </form>
                                        </div>
                                        <?php else: ?>
                                        <div class="deliverable-form-panel" style="color:var(--text-secondary);font-size:0.85rem;">
                                            Only the team leader can submit milestone deliverables.
                                        </div>
                                        <?php endif; ?>
                                    </details>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if (!empty($m['description'])): ?>
                            <p class="milestone-desc">
                                <?= nl2br(htmlspecialchars($m['description'])) ?>
                            </p>
                        <?php endif; ?>

                        <?php if (!empty($m['submission_notes']) && $m['status'] === 'submitted'): ?>
                            <div class="submission-notes-box">
                                <strong>Your Recent Submission Notes:</strong><br>
                                <?= nl2br(htmlspecialchars($m['submission_notes'])) ?>
                            </div>
                        <?php endif; ?>

                        <!-- Tasks Subsurface -->
                        <div class="tasks-subsurface">
                            <div class="tasks-subsurface-header">
                                <div class="tasks-subsurface-title">
                                    <svg width="18" height="18" fill="none" stroke="var(--ms-primary)" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
                                    <span>Task Breakdown</span>
                                    <span class="status-badge status-neutral"><?= $totalTasks ?> Tasks</span>
                                </div>

                                <div class="add-task-disclosure">
                                    <details>
                                        <?php if ($isLeader): ?>
                                        <summary class="btn-quick-task">
                                            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
                                            <span>Add Task</span>
                                        </summary>
                                        <form method="POST" action="milestones.php" class="add-task-inline-form">
                                            <?= Csrf::input() ?>
                                            <input type="hidden" name="action" value="create_task">
                                            <input type="hidden" name="milestone_id" value="<?= (int)$m['id'] ?>">

                                            <div class="f-title">
                                                <input type="text" name="task_title" class="input-task-item" placeholder="Task description..." aria-label="Task description" required>
                                            </div>

                                            <div class="f-priority">
                                                <select name="priority" class="input-task-item" aria-label="Priority">
                                                    <option value="low">Low</option>
                                                    <option value="medium" selected>Medium</option>
                                                    <option value="high">High</option>
                                                    <option value="critical">Critical</option>
                                                </select>
                                            </div>

                                            <div class="f-assign">
                                                <select name="assigned_to_user_id" class="input-task-item" aria-label="Assign to teammate">
                                                    <option value="">Assign Peer...</option>
                                                    <?php foreach ($teamMembers as $tm): ?>
                                                        <option value="<?= (int)$tm['id'] ?>"><?= htmlspecialchars($tm['full_name']) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>

                                            <div class="f-due">
                                                <input type="date" name="task_due_date" class="input-task-item" aria-label="Due date">
                                            </div>

                                            <button type="submit" class="btn-save-task">Save Task</button>
                                        </form>
                                        <?php endif; ?>
                                    </details>
                                </div>
                            </div>

                            <?php if (empty($tasks)): ?>
                                <div class="empty-state-notice">
                                    No granular development tasks added yet. Break down this milestone by tapping <strong>+ Add Task</strong>.
                                </div>
                            <?php else: ?>
                                <div class="task-table-wrapper">
                                    <table class="task-table">
                                        <thead>
                                            <tr>
                                                <th>Task Specification</th>
                                                <th>Assignee</th>
                                                <th>Priority</th>
                                                <th>Due Date</th>
                                                <th style="text-align:right;">Status Transition</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($tasks as $t): ?>
                                                <?php 
                                                    $priorityClass = match($t['priority']) {
                                                        'critical' => 'priority-critical',
                                                        'high' => 'priority-high',
                                                        'low' => 'priority-low',
                                                        default => 'priority-medium'
                                                    };
                                                ?>
                                                <tr>
                                                    <td class="task-title-cell" data-label="Task">
                                                        <?= htmlspecialchars($t['title']) ?>
                                                    </td>
                                                    <td class="task-assignee-cell" data-label="Assignee">
                                                        <?php if ($isLeader): ?>
                                                            <form method="POST" action="milestones.php" style="display:inline-block;">
                                                                <?= Csrf::input() ?>
                                                                <input type="hidden" name="action" value="assign_task">
                                                                <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
                                                                <select name="assigned_to_user_id" class="select-task-status" aria-label="Assign teammate" onchange="this.form.submit()">
                                                                    <option value="0" <?= empty($t['assigned_to_user_id']) ? 'selected' : '' ?>>Unassigned</option>
                                                                    <?php foreach ($teamMembers as $tm): ?>
                                                                        <option value="<?= (int)$tm['id'] ?>" <?= (int)($t['assigned_to_user_id'] ?? 0) === (int)$tm['id'] ? 'selected' : '' ?>>
                                                                            <?= htmlspecialchars($tm['full_name']) ?>
                                                                        </option>
                                                                    <?php endforeach; ?>
                                                                </select>
                                                            </form>
                                                        <?php else: ?>
                                                            <?= htmlspecialchars($t['assigned_name'] ?? 'Unassigned') ?>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td data-label="Priority">
                                                        <span class="priority-pill <?= $priorityClass ?>">
                                                            <?= ucfirst($t['priority']) ?>
                                                        </span>
                                                    </td>
                                                    <td class="task-date-cell" data-label="Due">
                                                        <?= !empty($t['due_date']) ? date('M d, Y', strtotime($t['due_date'])) : '&mdash;' ?>
                                                    </td>
                                                    <td class="task-status-cell" data-label="Status">
                                                        <?php if ($allTasksDone && !empty($t['assigned_name'])): ?>
                                                            <span class="status-badge status-approved" title="All tasks completed and locked">
                                                                <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                                                                Done
                                                            </span>
                                                        <?php elseif ((int)($t['assigned_to_user_id'] ?? 0) === (int)$studentId): ?>
                                                            <form method="POST" action="milestones.php" style="display:inline-block;">
                                                                <?= Csrf::input() ?>
                                                                <input type="hidden" name="action" value="update_task_status">
                                                                <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">

                                                                <select name="status" class="select-task-status" aria-label="Task status" onchange="this.form.submit()">
                                                                    <option value="todo" <?= $t['status'] === 'todo' ? 'selected' : '' ?>>To-Do</option>
                                                                    <option value="in_progress" <?= $t['status'] === 'in_progress' ? 'selected' : '' ?>>In Progress</option>
                                                                    <option value="review" <?= $t['status'] === 'review' ? 'selected' : '' ?>>In Review</option>
                                                                    <option value="done" <?= $t['status'] === 'done' ? 'selected' : '' ?>>Done</option>
                                                                </select>
                                                            </form>
                                                        <?php else: ?>
                                                            <?php
                                                                $statusLabels = [
                                                                    'todo' => 'To-Do',
                                                                    'in_progress' => 'In Progress',
                                                                    'review' => 'In Review',
                                                                    'done' => 'Done'
                                                                ];
                                                            ?>
                                                            <span class="status-badge" title="Only the assigned teammate can update this status">
                                                                <?= htmlspecialchars($statusLabels[$t['status']] ?? ucfirst((string)$t['status'])) ?>
                                                            </span>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>