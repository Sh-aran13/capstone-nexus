<?php
/**
 * Capstone Nexus - Guide Meetings & Action Items (faculty/meetings.php)
 * Module 8: Schedule guide meetings, record agendas, meeting summaries,
 * and track actionable items with assigned student owners.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Hero stats, schedule form (datetime-local, 16px inputs), search + filter chips
 * - Meetings as cards with date block, status chips, location link, summary box
 * - "Conclude meeting" dialog now includes an assignee picker (team members)
 * - Edit / Conclude / Delete dialogs are bottom sheets on phones
 * - Server-side: project + meeting ownership and assignee membership are verified
 * - Typed values are kept when scheduling fails validation (no redirect on error)
 */

declare(strict_types=1);

$pageTitle = 'Guide Meetings & Action Items';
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
$membersByTeam = [];      // team_id => [ ['id'=>, 'name'=>], ... ]
$memberIdsByTeam = [];    // team_id => [user_id => true]
$meetings = [];
$scheduledCount = 0;
$conductedCount = 0;
$repopulate = false;

try {
    $pdo = Database::getConnection();

    // Faculty projects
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

    // Team members of supervised projects (for the action-item assignee picker)
    $stmtMem = $pdo->prepare("
        SELECT p.team_id, u.id AS user_id, u.full_name
        FROM projects p
        JOIN guide_allocations ga ON p.id = ga.project_id
        JOIN team_members tm ON tm.team_id = p.team_id
        JOIN users u ON u.id = tm.student_id
        WHERE ga.faculty_id = :fid AND ga.status = 'active'
        ORDER BY u.full_name ASC
    ");
    $stmtMem->execute([':fid' => $guideId]);
    foreach ($stmtMem->fetchAll() as $row) {
        $tid = (int)$row['team_id'];
        $membersByTeam[$tid][] = ['id' => (int)$row['user_id'], 'name' => $row['full_name']];
        $memberIdsByTeam[$tid][(int)$row['user_id']] = true;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        Csrf::enforce();
        $action = $_POST['action'] ?? '';

        if ($action === 'schedule_meeting') {
            $projectId = (int)($_POST['project_id'] ?? 0);
            $meetingDate = trim((string)($_POST['meeting_date'] ?? ''));
            $agenda = trim((string)($_POST['agenda'] ?? ''));
            $location = trim((string)($_POST['location_or_link'] ?? ''));

            $validator = new Validator($_POST);
            $validator->required('meeting_date')->required('agenda');

            if ($projectId <= 0) {
                $error = 'Please select a project.';
            } elseif (!in_array($projectId, $myProjectIds, true)) {
                $error = 'You are not authorized to schedule meetings for this project.';
            } elseif (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                $stmtIns = $pdo->prepare("
                    INSERT INTO meetings (project_id, guide_user_id, meeting_date, agenda, status, location_or_link)
                    VALUES (:pid, :gid, :m_date, :agenda, 'scheduled', :loc)
                ");
                $stmtIns->execute([
                    ':pid'    => $projectId,
                    ':gid'    => $guideId,
                    ':m_date' => $meetingDate,
                    ':agenda' => $agenda,
                    ':loc'    => $location ?: null
                ]);

                NotificationManager::notifyTeam(
                    $projectId,
                    "New Supervision Meeting Scheduled",
                    "Meeting scheduled for " . date('M d, Y h:i A', strtotime($meetingDate)) . " on agenda: {$agenda}",
                    'info',
                    'student/meetings.php'
                );

                $success = "Meeting scheduled successfully.";
            }

            if ($error !== null) {
                $repopulate = true; // keep what the mentor typed
            }
        } elseif ($action === 'complete_meeting') {
            $meetingId = (int)($_POST['meeting_id'] ?? 0);
            $summary = trim((string)($_POST['summary'] ?? ''));
            $actionItem = trim((string)($_POST['action_item'] ?? ''));
            $assignedStudentId = (int)($_POST['assigned_to_user_id'] ?? 0);
            $actionDueDate = trim((string)($_POST['action_due_date'] ?? ''));

            // The meeting must belong to this faculty member
            $stmtOwn = $pdo->prepare("
                SELECT p.team_id
                FROM meetings m JOIN projects p ON m.project_id = p.id
                WHERE m.id = :id AND m.guide_user_id = :gid
            ");
            $stmtOwn->execute([':id' => $meetingId, ':gid' => $guideId]);
            $ownRow = $stmtOwn->fetch();

            if (!$ownRow) {
                $error = 'Meeting not found or you do not have permission to update it.';
            } elseif ($summary === '') {
                $error = 'Please enter a discussion summary.';
            } elseif ($actionItem !== '' && $assignedStudentId > 0 && empty($memberIdsByTeam[(int)$ownRow['team_id']][$assignedStudentId])) {
                $error = 'The selected student is not a member of this team.';
            } else {
                $pdo->beginTransaction();

                $stmtUpd = $pdo->prepare("
                    UPDATE meetings 
                    SET status = 'conducted', summary = :summary, updated_at = CURRENT_TIMESTAMP
                    WHERE id = :id AND guide_user_id = :gid
                ");
                $stmtUpd->execute([':summary' => $summary, ':id' => $meetingId, ':gid' => $guideId]);

                // If action item provided, add to meeting_actions
                if ($actionItem !== '') {
                    $stmtAct = $pdo->prepare("
                        INSERT INTO meeting_actions (meeting_id, action_item, assigned_to_user_id, due_date, status)
                        VALUES (:mid, :item, :uid, :due, 'open')
                    ");
                    $stmtAct->execute([
                        ':mid'  => $meetingId,
                        ':item' => $actionItem,
                        ':uid'  => $assignedStudentId > 0 ? $assignedStudentId : null,
                        ':due'  => $actionDueDate ?: null
                    ]);

                    if ($assignedStudentId > 0) {
                        NotificationManager::notify(
                            $assignedStudentId,
                            "New Meeting Action Assigned",
                            "Action Item: {$actionItem} (Due: " . ($actionDueDate ?: 'Next Meeting') . ")",
                            'warning',
                            'student/meetings.php'
                        );
                    }
                }

                $pdo->commit();
                $success = "Meeting marked as conducted and notes recorded.";
            }
        } elseif ($action === 'edit_meeting') {
            $meetingId = (int)($_POST['meeting_id'] ?? 0);
            $meetingDate = trim((string)($_POST['meeting_date'] ?? ''));
            $agenda = trim((string)($_POST['agenda'] ?? ''));
            $location = trim((string)($_POST['location_or_link'] ?? ''));
            $summary = trim((string)($_POST['summary'] ?? ''));

            $validator = new Validator($_POST);
            $validator->required('meeting_date')->required('agenda');

            if ($meetingId <= 0) {
                $error = 'Invalid meeting selected.';
            } elseif (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                $stmtUpd = $pdo->prepare("
                    UPDATE meetings
                    SET meeting_date = :m_date,
                        agenda = :agenda,
                        location_or_link = :loc,
                        summary = :summary,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = :id AND guide_user_id = :gid
                ");
                $stmtUpd->execute([
                    ':m_date'  => $meetingDate,
                    ':agenda'  => $agenda,
                    ':loc'     => $location !== '' ? $location : null,
                    ':summary' => $summary !== '' ? $summary : null,
                    ':id'      => $meetingId,
                    ':gid'     => $guideId
                ]);

                if ($stmtUpd->rowCount() > 0) {
                    $success = 'Meeting updated successfully.';
                } else {
                    $error = 'Meeting not found or you do not have permission to edit it.';
                }
            }
        } elseif ($action === 'delete_meeting') {
            $meetingId = (int)($_POST['meeting_id'] ?? 0);

            if ($meetingId <= 0) {
                $error = 'Invalid meeting selected.';
            } else {
                $pdo->beginTransaction();
                $stmtDelAct = $pdo->prepare("
                    DELETE FROM meeting_actions
                    WHERE meeting_id = :mid
                      AND meeting_id IN (SELECT id FROM meetings WHERE guide_user_id = :gid)
                ");
                $stmtDelAct->execute([':mid' => $meetingId, ':gid' => $guideId]);

                $stmtDel = $pdo->prepare("DELETE FROM meetings WHERE id = :id AND guide_user_id = :gid");
                $stmtDel->execute([':id' => $meetingId, ':gid' => $guideId]);
                $pdo->commit();

                if ($stmtDel->rowCount() > 0) {
                    $success = 'Meeting deleted permanently.';
                } else {
                    $error = 'Meeting not found or you do not have permission to delete it.';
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

    // List meetings
    $stmtMeetings = $pdo->prepare("
        SELECT m.id, m.project_id, m.meeting_date, m.agenda, m.summary, m.status, m.location_or_link,
               p.title as project_title, t.team_name, t.id as team_id,
               (SELECT COUNT(*) FROM meeting_actions ma WHERE ma.meeting_id = m.id) as action_count
        FROM meetings m
        JOIN projects p ON m.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        WHERE m.guide_user_id = :gid
        ORDER BY m.meeting_date DESC
    ");
    $stmtMeetings->execute([':gid' => $guideId]);
    $meetings = $stmtMeetings->fetchAll();

    foreach ($meetings as $mRow) {
        if ($mRow['status'] === 'conducted') {
            $conductedCount++;
        } else {
            $scheduledCount++;
        }
    }

} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Guide meetings error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
}
require_once __DIR__ . '/../includes/header.php';

// ---- View helpers ----
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$now = time();
$needsNotes = 0;
foreach ($meetings as $mRow) {
    if ($mRow['status'] !== 'conducted' && strtotime((string)$mRow['meeting_date']) < $now) { $needsNotes++; }
}

$formProject = $repopulate ? (int)($_POST['project_id'] ?? 0) : (count($myProjects) === 1 ? (int)$myProjects[0]['id'] : 0);
$formDate = $repopulate ? (string)($_POST['meeting_date'] ?? '') : '';
$formAgenda = $repopulate ? (string)($_POST['agenda'] ?? '') : '';
$formLoc = $repopulate ? (string)($_POST['location_or_link'] ?? '') : '';
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f0f9ff">

<style>
    /* Faculty Meetings: Light Glass, Mobile-first (scoped under .mg-page) */
    .mg-page {
        --mg-glass: rgba(255, 255, 255, 0.88);
        --mg-border: rgba(255, 255, 255, 0.95);
        --mg-line: rgba(186, 230, 253, 0.75);
        --mg-heading: #0f172a;
        --mg-body: #475569;
        --mg-muted: #64748b;
        --mg-primary: #EA580C;
        --mg-primary-dark: #C2410C;
        --mg-sky: #38bdf8;
        --mg-indigo: #6366f1;
        --mg-emerald: #059669;
        --mg-amber: #d97706;
        --mg-rose: #e11d48;
        --mg-shadow: 0 20px 45px -12px rgba(14, 165, 233, 0.14), 0 0 0 1px rgba(255, 255, 255, 0.95);
        --mg-shadow-sm: 0 4px 16px -2px rgba(14, 165, 233, 0.1);

        max-width: 1100px;
        width: 100%;
        margin: 0 auto;
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Roboto', sans-serif;
        color: var(--mg-body);
        padding-bottom: calc(2.5rem + env(safe-area-inset-bottom, 0px));
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }
    .mg-page, .mg-page *, .mg-page *::before, .mg-page *::after,
    .mg-backdrop, .mg-backdrop *, .mg-backdrop *::before, .mg-backdrop *::after { box-sizing: border-box; }
    .mg-page button, .mg-page a, .mg-page input, .mg-page textarea, .mg-page select,
    .mg-backdrop button, .mg-backdrop input, .mg-backdrop textarea, .mg-backdrop select { touch-action: manipulation; }

    .mg-alert {
        display: flex; align-items: flex-start; gap: 12px; margin-bottom: 18px; padding: 14px 16px;
        border-radius: 16px; background: var(--mg-glass); border: 1px solid var(--mg-border);
        box-shadow: var(--mg-shadow-sm); font-size: 0.92rem; font-weight: 600; line-height: 1.45;
    }
    .mg-alert svg { flex-shrink: 0; margin-top: 1px; }
    .mg-alert.error { border-left: 5px solid var(--mg-rose); color: var(--mg-rose); }
    .mg-alert.success { border-left: 5px solid var(--mg-emerald); color: var(--mg-emerald); }

    /* Hero */
    .mg-hero {
        position: relative; overflow: hidden;
        background: var(--mg-glass); backdrop-filter: blur(26px); -webkit-backdrop-filter: blur(26px);
        border: 1px solid var(--mg-border); border-radius: 24px;
        padding: 28px 32px; box-shadow: var(--mg-shadow); margin-bottom: 20px;
    }
    .mg-hero::before, .mg-card::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px;
        background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1);
    }
    .mg-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.35rem, 5.6vw, 1.9rem); font-weight: 800; letter-spacing: -0.03em;
        line-height: 1.2; color: var(--mg-heading); margin: 0 0 6px;
    }
    .mg-desc { margin: 0; font-size: clamp(0.88rem, 3.5vw, 0.95rem); line-height: 1.55; color: var(--mg-muted); }
    .mg-stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px; margin-top: 20px; }
    .mg-stat { background: #fff; border: 1px solid var(--mg-line); border-top: 3px solid var(--mg-indigo); border-radius: 18px; padding: 14px 16px; box-shadow: var(--mg-shadow-sm); min-width: 0; }
    .mg-stat.sched { border-top-color: var(--mg-sky); }
    .mg-stat.done { border-top-color: var(--mg-emerald); }
    .mg-stat.notes { border-top-color: var(--mg-amber); }
    .mg-stat-label { display: block; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.66rem; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: var(--mg-muted); }
    .mg-stat-value { display: block; margin-top: 4px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: clamp(1.4rem, 6vw, 1.8rem); font-weight: 800; line-height: 1.1; color: var(--mg-heading); }
    .mg-stat.sched .mg-stat-value { color: #0284c7; }
    .mg-stat.done .mg-stat-value { color: var(--mg-emerald); }
    .mg-stat.notes .mg-stat-value { color: var(--mg-amber); }

    /* Cards */
    .mg-card {
        position: relative; overflow: hidden;
        background: var(--mg-glass); backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
        border: 1px solid var(--mg-border); border-radius: 24px;
        padding: 26px 28px; box-shadow: var(--mg-shadow); margin-bottom: 20px;
    }
    .mg-card-head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px 16px; margin-bottom: 18px; }
    .mg-card-title {
        margin: 0; min-width: 0; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.05rem, 4.6vw, 1.3rem); font-weight: 800; letter-spacing: -0.01em; color: var(--mg-heading);
    }

    /* Form controls */
    .mg-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px 20px; }
    .mg-field { margin-bottom: 16px; min-width: 0; }
    .mg-grid .mg-field { margin-bottom: 0; }
    .mg-label { display: block; margin-bottom: 8px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.86rem; font-weight: 700; color: var(--mg-heading); }
    .mg-label .opt { font-weight: 500; color: var(--mg-muted); }
    .mg-input, .mg-select, .mg-textarea {
        display: block; width: 100%; padding: 12px 14px; font-family: 'Inter', sans-serif; font-size: 16px; line-height: 1.5; color: var(--mg-heading);
        background: rgba(248, 250, 252, 0.95); border: 1px solid rgba(186, 230, 253, 0.95); border-radius: 14px;
        transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
    }
    .mg-input, .mg-select { min-height: 50px; }
    .mg-select {
        -webkit-appearance: none; appearance: none; cursor: pointer; padding-right: 42px;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 24 24' stroke='%23EA580C'%3E%3Cpath stroke-linecap='round' stroke-linejoin='round' stroke-width='2.2' d='M19 9l-7 7-7-7'/%3E%3C/svg%3E");
        background-repeat: no-repeat; background-position: right 14px center; background-size: 16px;
    }
    input[type="datetime-local"].mg-input, input[type="date"].mg-input { -webkit-appearance: none; appearance: none; }
    .mg-textarea { min-height: 120px; resize: vertical; }
    .mg-input:focus, .mg-select:focus, .mg-textarea:focus { outline: none; background-color: #fff; border-color: var(--mg-primary); box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.16); }
    .mg-form-foot { margin-top: 18px; display: flex; justify-content: flex-end; }

    .mg-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px; white-space: nowrap;
        min-height: 50px; padding: 0 26px; border-radius: 14px; border: 1px solid transparent; cursor: pointer; text-decoration: none;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.95rem; font-weight: 700; line-height: 1.2;
        transition: transform 0.2s ease, box-shadow 0.2s ease, background 0.2s ease; user-select: none; -webkit-user-select: none;
    }
    .mg-btn.primary { color: #fff; background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 8px 22px rgba(234, 88, 12, 0.38); }
    .mg-btn.success { color: #fff; background: linear-gradient(135deg, #059669, #047857); box-shadow: 0 8px 20px rgba(5, 150, 105, 0.32); }
    .mg-btn.ghost { color: var(--mg-body); background: #fff; border-color: rgba(148, 163, 184, 0.5); }
    .mg-btn.danger { color: #fff; background: linear-gradient(135deg, #EF4444, #B91C1C); box-shadow: 0 8px 20px rgba(220, 38, 38, 0.38); }
    .mg-btn:active { transform: scale(0.97); }
    .mg-btn[disabled] { opacity: 0.75; cursor: progress; }
    .mg-btn:focus-visible, .mg-filter:focus-visible, .mg-mini:focus-visible { outline: 3px solid rgba(56, 189, 248, 0.65); outline-offset: 2px; }
    @media (hover: hover) {
        .mg-btn.primary:hover:not([disabled]) { transform: translateY(-2px); box-shadow: 0 12px 28px rgba(234, 88, 12, 0.48); }
        .mg-btn.success:hover:not([disabled]) { transform: translateY(-1px); }
        .mg-btn.ghost:hover { background: #f8fafc; }
        .mg-btn.danger:hover:not([disabled]) { transform: translateY(-1px); box-shadow: 0 12px 26px rgba(220, 38, 38, 0.5); }
    }

    /* Search & filters */
    .mg-search { position: relative; flex: 0 1 320px; min-width: 0; }
    .mg-search svg { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: var(--mg-muted); pointer-events: none; }
    .mg-search input { width: 100%; min-height: 46px; padding: 0 14px 0 42px; font-size: 16px; font-family: 'Inter', sans-serif; color: var(--mg-heading); background: rgba(248, 250, 252, 0.95); border: 1px solid rgba(186, 230, 253, 0.9); border-radius: 14px; transition: border-color 0.2s ease, box-shadow 0.2s ease; }
    .mg-search input:focus { outline: none; background: #fff; border-color: var(--mg-primary); box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.16); }
    .mg-filters { display: flex; gap: 8px; margin-bottom: 18px; overflow-x: auto; -webkit-overflow-scrolling: touch; scrollbar-width: none; padding-bottom: 2px; }
    .mg-filters::-webkit-scrollbar { display: none; }
    .mg-filter {
        flex: 0 0 auto; display: inline-flex; align-items: center; gap: 8px; min-height: 42px; padding: 0 15px; border-radius: 100px; cursor: pointer; white-space: nowrap;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.82rem; font-weight: 700; color: var(--mg-muted); background: #fff; border: 1px solid var(--mg-line);
        transition: all 0.2s ease; user-select: none; -webkit-user-select: none;
    }
    .mg-filter .n { font-size: 0.72rem; padding: 3px 8px; border-radius: 100px; background: rgba(100, 116, 139, 0.12); color: var(--mg-muted); line-height: 1; }
    .mg-filter.active { color: #fff; border-color: transparent; background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 4px 12px rgba(234, 88, 12, 0.3); }
    .mg-filter.active .n { background: rgba(255, 255, 255, 0.25); color: #fff; }

    /* Meeting cards */
    .mg-list { display: flex; flex-direction: column; gap: 14px; }
    .mg-item {
        display: grid; grid-template-columns: 72px 1fr; gap: 0 18px;
        background: #fff; border: 1px solid var(--mg-line); border-left: 5px solid var(--mg-sky);
        border-radius: 20px; padding: 18px 20px; box-shadow: var(--mg-shadow-sm);
    }
    .mg-item.is-done { border-left-color: var(--mg-emerald); }
    .mg-item.needs { border-left-color: var(--mg-amber); }
    .mg-date { text-align: center; padding: 10px 6px; border-radius: 16px; background: rgba(240, 249, 255, 0.9); border: 1px solid var(--mg-line); align-self: start; }
    .mg-item.is-done .mg-date { background: rgba(236, 253, 245, 0.9); border-color: rgba(5, 150, 105, 0.25); }
    .mg-item.needs .mg-date { background: rgba(255, 251, 235, 0.95); border-color: rgba(217, 119, 6, 0.3); }
    .mg-date-day { display: block; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.7rem; font-weight: 800; line-height: 1; color: var(--mg-heading); }
    .mg-date-mon { display: block; margin-top: 3px; font-size: 0.7rem; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; color: var(--mg-primary); }
    .mg-date-yr { display: block; font-size: 0.68rem; font-weight: 600; color: var(--mg-muted); }
    .mg-main { min-width: 0; }
    .mg-item-top { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 8px 12px; margin-bottom: 8px; }
    .mg-team { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1rem; font-weight: 800; color: var(--mg-heading); line-height: 1.3; }
    .mg-project { font-size: 0.8rem; color: var(--mg-muted); margin-top: 2px; line-height: 1.4; }
    .mg-badge { display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; line-height: 1; border-radius: 100px; padding: 6px 11px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.7rem; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase; }
    .mg-badge.scheduled { background: rgba(14, 165, 233, 0.1); color: #0284c7; border: 1px solid rgba(14, 165, 233, 0.3); }
    .mg-badge.conducted { background: rgba(5, 150, 105, 0.1); color: var(--mg-emerald); border: 1px solid rgba(5, 150, 105, 0.3); }
    .mg-badge.needs { background: rgba(217, 119, 6, 0.1); color: var(--mg-amber); border: 1px solid rgba(217, 119, 6, 0.3); }
    .mg-agenda { font-weight: 700; font-size: 0.96rem; color: var(--mg-heading); line-height: 1.45; margin-bottom: 10px; }
    .mg-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 4px; }
    .mg-chip { display: inline-flex; align-items: center; gap: 7px; min-width: 0; max-width: 100%; padding: 7px 12px; border-radius: 12px; background: rgba(240, 249, 255, 0.85); border: 1px solid var(--mg-line); font-size: 0.82rem; font-weight: 600; color: var(--mg-heading); line-height: 1.35; text-decoration: none; }
    .mg-chip svg { flex-shrink: 0; color: var(--mg-primary); }
    .mg-chip.link { color: var(--mg-primary); }
    .mg-chip .t { overflow-wrap: anywhere; }
    .mg-summary { margin-top: 12px; padding: 12px 14px; border-radius: 14px; font-size: 0.88rem; line-height: 1.6; color: var(--mg-body); background: rgba(236, 253, 245, 0.7); border: 1px solid rgba(5, 150, 105, 0.22); }
    .mg-summary strong { display: block; margin-bottom: 3px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.68rem; font-weight: 800; letter-spacing: 0.06em; text-transform: uppercase; color: var(--mg-emerald); }
    .mg-nosum { margin-top: 12px; font-size: 0.84rem; color: var(--mg-muted); font-style: italic; }
    .mg-foot { display: flex; align-items: center; justify-content: flex-end; flex-wrap: wrap; gap: 8px; margin-top: 14px; padding-top: 12px; border-top: 1px dashed var(--mg-line); }
    .mg-mini {
        display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-height: 42px; padding: 0 16px; border-radius: 12px; cursor: pointer; white-space: nowrap;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.84rem; font-weight: 700; border: 1px solid transparent;
        transition: background 0.2s ease, transform 0.2s ease, color 0.2s ease;
    }
    .mg-mini.conclude { color: #fff; background: linear-gradient(135deg, #059669, #047857); box-shadow: 0 4px 12px rgba(5, 150, 105, 0.3); }
    .mg-mini.edit { color: #0369a1; background: rgba(56, 189, 248, 0.12); border-color: rgba(56, 189, 248, 0.4); }
    .mg-mini.del { color: #be123c; background: rgba(225, 29, 72, 0.08); border-color: rgba(225, 29, 72, 0.3); }
    .mg-mini:active { transform: scale(0.96); }
    @media (hover: hover) { .mg-mini.edit:hover { background: rgba(56, 189, 248, 0.25); } .mg-mini.del:hover { background: var(--mg-rose); color: #fff; border-color: var(--mg-rose); } .mg-mini.conclude:hover { transform: translateY(-1px); } }

    .mg-empty { text-align: center; padding: 38px 18px; color: var(--mg-muted); font-size: 0.92rem; line-height: 1.55; }
    .mg-empty strong { display: block; color: var(--mg-heading); font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.05rem; margin-bottom: 4px; }
    .mg-no-match { display: none; text-align: center; padding: 28px 16px; color: var(--mg-muted); font-size: 0.9rem; }

    /* Dialogs */
    .mg-backdrop {
        position: fixed; inset: 0; z-index: 1100; display: none; align-items: center; justify-content: center; padding: 16px;
        background: rgba(15, 23, 42, 0.55); backdrop-filter: blur(6px); -webkit-backdrop-filter: blur(6px);
        font-family: 'Inter', -apple-system, 'Roboto', sans-serif;
    }
    .mg-backdrop.open { display: flex; animation: mgFade 0.2s ease; }
    .mg-sheet {
        position: relative; width: 100%; max-width: 520px; max-height: calc(100dvh - 32px); overflow-y: auto; overscroll-behavior: contain;
        background: #fff; border: 1px solid rgba(186, 230, 253, 0.8); border-radius: 26px; padding: 26px 24px 22px;
        box-shadow: 0 40px 90px -20px rgba(15, 23, 42, 0.45); animation: mgPop 0.3s cubic-bezier(0.16, 1, 0.3, 1);
    }
    .mg-sheet.sm { max-width: 440px; text-align: center; }
    .mg-sheet::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1); }
    .mg-sheet.green::before { background: linear-gradient(90deg, #059669, #34d399, #38bdf8); }
    .mg-sheet.sm::before { background: linear-gradient(90deg, #F97316, #DC2626, #BE123C); }
    @keyframes mgFade { from { opacity: 0; } to { opacity: 1; } }
    @keyframes mgPop { from { opacity: 0; transform: translateY(16px) scale(0.96); } to { opacity: 1; transform: none; } }
    @keyframes mgUp { from { transform: translateY(100%); } to { transform: none; } }
    .mg-sheet-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 8px; }
    .mg-sheet-title { margin: 0; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.2rem; font-weight: 800; color: #0f172a; letter-spacing: -0.01em; }
    .mg-sheet-sub { margin: 0 0 16px; font-size: 0.86rem; line-height: 1.5; color: #64748b; overflow-wrap: anywhere; }
    .mg-close { flex: 0 0 auto; width: 42px; height: 42px; border-radius: 50%; border: none; cursor: pointer; display: flex; align-items: center; justify-content: center; background: #f1f5f9; color: #64748b; font-size: 1.5rem; line-height: 1; }
    .mg-sheet label.mg-label { color: #0f172a; }
    .mg-sheet-foot { display: flex; gap: 10px; margin-top: 20px; }
    .mg-sheet-foot .mg-btn { flex: 1; min-height: 52px; padding: 0 16px; }
    .mg-split { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }

    .dl-icon-wrap { position: relative; width: 78px; height: 78px; margin: 0 auto 14px; display: flex; align-items: center; justify-content: center; }
    .dl-icon-wrap::before, .dl-icon-wrap::after { content: ''; position: absolute; inset: 0; border-radius: 50%; background: rgba(220, 38, 38, 0.1); }
    .dl-icon-wrap::after { inset: 10px; background: rgba(220, 38, 38, 0.14); animation: mgPulse 2s ease-in-out infinite; }
    @keyframes mgPulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.1); } }
    .dl-icon { position: relative; z-index: 1; width: 52px; height: 52px; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: #fff; background: linear-gradient(135deg, #EF4444, #B91C1C); box-shadow: 0 8px 20px rgba(220, 38, 38, 0.4); }
    .dl-lead { margin: 6px 0 14px; font-size: 0.92rem; line-height: 1.55; color: #475569; overflow-wrap: anywhere; }
    .dl-lead strong { color: #0f172a; }
    .dl-note { display: flex; align-items: flex-start; gap: 10px; text-align: left; padding: 12px 14px; border-radius: 14px; font-size: 0.84rem; line-height: 1.5; font-weight: 500; background: rgba(255, 247, 237, 0.95); border: 1px solid rgba(234, 88, 12, 0.28); color: #9a3412; }
    .dl-note svg { flex-shrink: 0; margin-top: 2px; }
    body.mg-lock { overflow: hidden; }

    /* ============================================================
       Responsive
       ============================================================ */
    @media (max-width: 900px) {
        .mg-hero { padding: 24px 24px; }
        .mg-card { padding: 22px 20px; }
        .mg-stats { grid-template-columns: repeat(2, 1fr); }
    }

    @media (max-width: 720px) {
        .mg-hero, .mg-card { backdrop-filter: none; -webkit-backdrop-filter: none; background: rgba(255, 255, 255, 0.96); }
        .mg-hero { padding: 22px 16px; border-radius: 22px; margin-bottom: 14px; }
        .mg-stats { gap: 10px; margin-top: 16px; }
        .mg-stat { padding: 12px 12px; border-radius: 16px; }
        .mg-card { padding: 18px 14px; border-radius: 22px; margin-bottom: 14px; }
        .mg-grid { grid-template-columns: 1fr; gap: 16px; }
        .mg-form-foot .mg-btn { width: 100%; min-height: 54px; }

        .mg-search { flex: 1 1 100%; }
        .mg-filters { margin: 0 -14px 16px; padding: 0 14px 2px; }

        /* Meeting card: date block moves to a compact header row */
        .mg-item { grid-template-columns: 1fr; padding: 16px 14px; border-radius: 18px; }
        .mg-date { display: flex; align-items: baseline; justify-content: flex-start; gap: 8px; text-align: left; padding: 8px 14px; margin-bottom: 12px; border-radius: 14px; width: max-content; max-width: 100%; }
        .mg-date-day { font-size: 1.3rem; }
        .mg-date-mon, .mg-date-yr { display: inline; margin: 0; font-size: 0.78rem; }
        .mg-date-time { display: inline; }
        .mg-foot { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .mg-foot .mg-mini { min-height: 48px; font-size: 0.9rem; }
        .mg-foot .mg-mini.conclude { grid-column: 1 / -1; min-height: 52px; font-size: 0.95rem; }

        .mg-backdrop { align-items: flex-end; padding: 0; }
        .mg-sheet, .mg-sheet.sm {
            max-width: 100%; border-radius: 28px 28px 0 0; border-bottom: none;
            padding: 24px 18px calc(20px + env(safe-area-inset-bottom, 0px)); animation: mgUp 0.32s cubic-bezier(0.16, 1, 0.3, 1);
        }
        .mg-sheet::after { content: ''; position: absolute; top: 10px; left: 50%; width: 42px; height: 4px; margin-left: -21px; border-radius: 4px; background: #d4d4d8; }
        .mg-sheet-head { margin-top: 6px; }
        .mg-split { grid-template-columns: 1fr; gap: 0; }
        .mg-split .mg-field { margin-bottom: 16px; }
        .mg-sheet-foot { flex-direction: column-reverse; }
        .mg-sheet-foot .mg-btn { min-height: 54px; }
    }
    @media (min-width: 721px) { .mg-date-time { display: none; } }

    @media (max-width: 380px) {
        .mg-card { padding: 16px 12px; }
        .mg-stat-value { font-size: 1.25rem; }
        .mg-foot { grid-template-columns: 1fr; }
    }

    @media (prefers-reduced-motion: reduce) {
        .mg-sheet, .mg-backdrop.open, .dl-icon-wrap::after { animation: none; }
        .mg-btn, .mg-mini, .mg-filter { transition: none; }
    }
</style>

<div class="mg-page">

    <?php if ($error): ?>
        <div class="mg-alert error" role="alert" id="mgAlert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= $e($error) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="mg-alert success" role="status" id="mgAlert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M5 13l4 4L19 7"/></svg>
            <span><?= $e($success) ?></span>
        </div>
    <?php endif; ?>

    <!-- Hero -->
    <div class="mg-hero">
        <h1 class="mg-title">Guide Meetings &amp; Action Items</h1>
        <p class="mg-desc">Schedule supervision meetings, record discussion summaries, and manage follow-up actions.</p>
        <div class="mg-stats">
            <div class="mg-stat"><span class="mg-stat-label">Total</span><span class="mg-stat-value"><?= count($meetings) ?></span></div>
            <div class="mg-stat sched"><span class="mg-stat-label">Scheduled</span><span class="mg-stat-value"><?= $scheduledCount ?></span></div>
            <div class="mg-stat done"><span class="mg-stat-label">Conducted</span><span class="mg-stat-value"><?= $conductedCount ?></span></div>
            <div class="mg-stat notes"><span class="mg-stat-label">Need Notes</span><span class="mg-stat-value"><?= $needsNotes ?></span></div>
        </div>
    </div>

    <!-- Schedule -->
    <div class="mg-card">
        <div class="mg-card-head"><h3 class="mg-card-title">Schedule Project Meeting</h3></div>

        <?php if (empty($myProjects)): ?>
            <div class="mg-empty"><strong>No Active Projects</strong>You have no active guide allocations yet. Meetings can be scheduled once a project is allocated to you.</div>
        <?php else: ?>
            <form method="POST" action="meetings.php" id="mgScheduleForm">
                <?= Csrf::input() ?>
                <input type="hidden" name="action" value="schedule_meeting">

                <div class="mg-grid">
                    <div class="mg-field">
                        <label class="mg-label" for="mg_project">Project / Team *</label>
                        <select id="mg_project" name="project_id" class="mg-select" required>
                            <option value="">Select project...</option>
                            <?php foreach ($myProjects as $pr): ?>
                                <option value="<?= (int)$pr['id'] ?>" <?= $formProject === (int)$pr['id'] ? 'selected' : '' ?>><?= $e($pr['team_name']) ?> &ndash; <?= $e($pr['title']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mg-field">
                        <label class="mg-label" for="mg_date">Date &amp; Time *</label>
                        <input type="datetime-local" id="mg_date" name="meeting_date" class="mg-input" value="<?= $e($formDate) ?>" required>
                    </div>
                    <div class="mg-field">
                        <label class="mg-label" for="mg_agenda">Agenda *</label>
                        <input type="text" id="mg_agenda" name="agenda" class="mg-input" placeholder="Milestone 2 progress check..." value="<?= $e($formAgenda) ?>" required enterkeyhint="next">
                    </div>
                    <div class="mg-field">
                        <label class="mg-label" for="mg_loc">Location / Link <span class="opt">(optional)</span></label>
                        <input type="text" id="mg_loc" name="location_or_link" class="mg-input" placeholder="Faculty Cabin 304 / Lab B / meet link" value="<?= $e($formLoc) ?>" autocapitalize="none" enterkeyhint="done">
                    </div>
                </div>

                <div class="mg-form-foot">
                    <button type="submit" class="mg-btn primary" id="mgScheduleBtn">
                        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
                        <span id="mgScheduleLabel">Schedule Meeting</span>
                    </button>
                </div>
            </form>
        <?php endif; ?>
    </div>

    <!-- Meetings -->
    <div class="mg-card">
        <div class="mg-card-head">
            <h3 class="mg-card-title">Supervision Meeting Logs (<?= count($meetings) ?>)</h3>
            <?php if (!empty($meetings)): ?>
                <div class="mg-search">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M21 21l-4.35-4.35M17 11a6 6 0 11-12 0 6 6 0 0112 0z"/></svg>
                    <input type="search" id="mgSearch" placeholder="Search team, project or agenda" aria-label="Search meetings" autocomplete="off" enterkeyhint="search">
                </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($meetings)): ?>
            <div class="mg-filters" role="tablist" aria-label="Filter meetings">
                <button type="button" class="mg-filter active" data-filter="all" role="tab" aria-selected="true">All <span class="n"><?= count($meetings) ?></span></button>
                <button type="button" class="mg-filter" data-filter="scheduled" role="tab" aria-selected="false">Scheduled <span class="n"><?= $scheduledCount ?></span></button>
                <?php if ($needsNotes > 0): ?>
                    <button type="button" class="mg-filter" data-filter="needs" role="tab" aria-selected="false">Need Notes <span class="n"><?= $needsNotes ?></span></button>
                <?php endif; ?>
                <button type="button" class="mg-filter" data-filter="conducted" role="tab" aria-selected="false">Conducted <span class="n"><?= $conductedCount ?></span></button>
            </div>
        <?php endif; ?>

        <div class="mg-list">
            <?php if (empty($meetings)): ?>
                <div class="mg-empty"><strong>No Meetings Yet</strong>Meetings you schedule will be logged here.</div>
            <?php else: ?>
                <?php foreach ($meetings as $m): ?>
                    <?php
                        $ts = strtotime((string)$m['meeting_date']);
                        $isDone = $m['status'] === 'conducted';
                        $needs = !$isDone && $ts < $now;
                        $stateKey = $isDone ? 'conducted' : 'scheduled';
                        $loc = trim((string)($m['location_or_link'] ?? ''));
                        $isLink = $loc !== '' && filter_var($loc, FILTER_VALIDATE_URL) !== false && preg_match('/^https?:\/\//i', $loc) === 1;
                        $teamId = (int)$m['team_id'];
                        $members = $membersByTeam[$teamId] ?? [];

                        $editPayload = $e((string)json_encode([
                            'id' => (int)$m['id'],
                            'meeting_date' => date('Y-m-d\TH:i', $ts),
                            'agenda' => $m['agenda'],
                            'location_or_link' => $m['location_or_link'] ?? '',
                            'summary' => $m['summary'] ?? '',
                        ], JSON_UNESCAPED_UNICODE));
                        $concludePayload = $e((string)json_encode([
                            'id' => (int)$m['id'],
                            'agenda' => $m['agenda'],
                            'team' => $m['team_name'],
                            'summary' => $m['summary'] ?? '',
                            'members' => $members,
                        ], JSON_UNESCAPED_UNICODE));
                        $searchBlob = strtolower($m['team_name'] . ' ' . $m['project_title'] . ' ' . $m['agenda'] . ' ' . $loc);
                    ?>
                    <article class="mg-item <?= $isDone ? 'is-done' : ($needs ? 'needs' : '') ?>"
                             data-state="<?= $stateKey ?>" data-needs="<?= $needs ? '1' : '0' ?>" data-search="<?= $e($searchBlob) ?>">
                        <div class="mg-date" aria-hidden="true">
                            <span class="mg-date-day"><?= $e(date('d', $ts)) ?></span>
                            <span class="mg-date-mon"><?= $e(date('M', $ts)) ?></span>
                            <span class="mg-date-yr"><?= $e(date('Y', $ts)) ?></span>
                            <span class="mg-date-time"> &bull; <?= $e(date('h:i A', $ts)) ?></span>
                        </div>

                        <div class="mg-main">
                            <div class="mg-item-top">
                                <div style="min-width:0;">
                                    <div class="mg-team"><?= $e($m['team_name']) ?></div>
                                    <div class="mg-project"><?= $e($m['project_title']) ?></div>
                                </div>
                                <?php if ($isDone): ?>
                                    <span class="mg-badge conducted">&#10003; Conducted</span>
                                <?php elseif ($needs): ?>
                                    <span class="mg-badge needs">Needs notes</span>
                                <?php else: ?>
                                    <span class="mg-badge scheduled">Scheduled</span>
                                <?php endif; ?>
                            </div>

                            <div class="mg-agenda"><?= $e($m['agenda']) ?></div>

                            <div class="mg-chips">
                                <span class="mg-chip">
                                    <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                    <span class="t"><?= $e(date('D, M d, Y', $ts)) ?> &middot; <?= $e(date('h:i A', $ts)) ?></span>
                                </span>
                                <?php if ($isLink): ?>
                                    <a class="mg-chip link" href="<?= $e($loc) ?>" target="_blank" rel="noopener noreferrer">
                                        <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M10 14L21 3m0 0h-6m6 0v6M10 5H5a2 2 0 00-2 2v12a2 2 0 002 2h12a2 2 0 002-2v-5"/></svg>
                                        <span class="t">Open meeting link</span>
                                    </a>
                                <?php else: ?>
                                    <span class="mg-chip">
                                        <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                                        <span class="t"><?= $loc !== '' ? $e($loc) : 'In-person' ?></span>
                                    </span>
                                <?php endif; ?>
                                <?php if ((int)$m['action_count'] > 0): ?>
                                    <span class="mg-chip">
                                        <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                        <span class="t"><?= (int)$m['action_count'] ?> action item<?= (int)$m['action_count'] === 1 ? '' : 's' ?></span>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <?php if (!empty($m['summary'])): ?>
                                <div class="mg-summary"><strong>Discussion summary</strong><?= nl2br($e($m['summary'])) ?></div>
                            <?php elseif ($isDone): ?>
                                <div class="mg-nosum">No summary recorded</div>
                            <?php else: ?>
                                <div class="mg-nosum">Summary will appear here once the meeting is concluded.</div>
                            <?php endif; ?>

                            <div class="mg-foot">
                                <?php if (!$isDone): ?>
                                    <button type="button" class="mg-mini conclude js-conclude" data-meeting="<?= $concludePayload ?>">
                                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        <span>Conclude Notes</span>
                                    </button>
                                <?php endif; ?>
                                <button type="button" class="mg-mini edit js-edit" data-meeting="<?= $editPayload ?>" aria-label="Edit meeting: <?= $e($m['agenda']) ?>">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                    <span>Edit</span>
                                </button>
                                <button type="button" class="mg-mini del js-delete" data-id="<?= (int)$m['id'] ?>" data-agenda="<?= $e($m['agenda']) ?>" data-actions="<?= (int)$m['action_count'] ?>" aria-label="Delete meeting: <?= $e($m['agenda']) ?>">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg>
                                    <span>Delete</span>
                                </button>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div class="mg-no-match" id="mgNoMatch">No meetings match your search.</div>
    </div>
</div>

<!-- Conclude Meeting Dialog -->
<div id="concludeModal" class="mg-backdrop" role="dialog" aria-modal="true" aria-labelledby="concludeTitle">
    <div class="mg-sheet green">
        <div class="mg-sheet-head">
            <h3 class="mg-sheet-title" id="concludeTitle">Conclude Meeting</h3>
            <button type="button" class="mg-close" data-close="concludeModal" aria-label="Close">&times;</button>
        </div>
        <p class="mg-sheet-sub" id="concludeSub"></p>
        <form method="POST" action="meetings.php" id="concludeForm">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="complete_meeting">
            <input type="hidden" name="meeting_id" id="conclude_meeting_id">

            <div class="mg-field">
                <label class="mg-label" for="conclude_summary">Discussion Summary *</label>
                <textarea id="conclude_summary" name="summary" class="mg-textarea" placeholder="Key discussion points..." required></textarea>
            </div>
            <div class="mg-field">
                <label class="mg-label" for="conclude_item">Action Item <span class="opt">(optional)</span></label>
                <input type="text" id="conclude_item" name="action_item" class="mg-input" placeholder="Follow-up task...">
            </div>
            <div class="mg-split">
                <div class="mg-field">
                    <label class="mg-label" for="conclude_assignee">Assign To</label>
                    <select id="conclude_assignee" name="assigned_to_user_id" class="mg-select">
                        <option value="">Whole team</option>
                    </select>
                </div>
                <div class="mg-field">
                    <label class="mg-label" for="conclude_due">Action Due Date</label>
                    <input type="date" id="conclude_due" name="action_due_date" class="mg-input">
                </div>
            </div>

            <div class="mg-sheet-foot">
                <button type="button" class="mg-btn ghost" data-close="concludeModal">Cancel</button>
                <button type="submit" class="mg-btn success" id="concludeBtn">Save &amp; Mark Conducted</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Meeting Dialog -->
<div id="editMeetingModal" class="mg-backdrop" role="dialog" aria-modal="true" aria-labelledby="editMeetingTitle">
    <div class="mg-sheet">
        <div class="mg-sheet-head">
            <h3 class="mg-sheet-title" id="editMeetingTitle">Edit Meeting</h3>
            <button type="button" class="mg-close" data-close="editMeetingModal" aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="meetings.php">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="edit_meeting">
            <input type="hidden" name="meeting_id" id="edit_meeting_id">

            <div class="mg-field">
                <label class="mg-label" for="edit_meeting_date">Date &amp; Time *</label>
                <input type="datetime-local" id="edit_meeting_date" name="meeting_date" class="mg-input" required>
            </div>
            <div class="mg-field">
                <label class="mg-label" for="edit_meeting_agenda">Agenda *</label>
                <input type="text" id="edit_meeting_agenda" name="agenda" class="mg-input" required>
            </div>
            <div class="mg-field">
                <label class="mg-label" for="edit_meeting_location">Location / Link</label>
                <input type="text" id="edit_meeting_location" name="location_or_link" class="mg-input" placeholder="Faculty Cabin 304 / Lab B" autocapitalize="none">
            </div>
            <div class="mg-field" style="margin-bottom:0;">
                <label class="mg-label" for="edit_meeting_summary">Discussion Summary</label>
                <textarea id="edit_meeting_summary" name="summary" class="mg-textarea" rows="4" placeholder="Key discussion points..."></textarea>
            </div>

            <div class="mg-sheet-foot">
                <button type="button" class="mg-btn ghost" data-close="editMeetingModal">Cancel</button>
                <button type="submit" class="mg-btn primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Confirmation Dialog -->
<div id="deleteMeetingModal" class="mg-backdrop" role="alertdialog" aria-modal="true" aria-labelledby="deleteMeetingTitle" aria-describedby="deleteMeetingDesc">
    <div class="mg-sheet sm">
        <div class="dl-icon-wrap" aria-hidden="true">
            <div class="dl-icon">
                <svg width="26" height="26" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
            </div>
        </div>
        <h3 class="mg-sheet-title" id="deleteMeetingTitle" style="margin-bottom:8px;">Delete this meeting?</h3>
        <p class="dl-lead" id="deleteMeetingDesc">You're about to permanently delete <strong id="delete_meeting_agenda"></strong>.</p>
        <div class="dl-note">
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span id="deleteMeetingNote"></span>
        </div>
        <form method="POST" action="meetings.php" id="deleteMeetingForm">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="delete_meeting">
            <input type="hidden" name="meeting_id" id="delete_meeting_id">
            <div class="mg-sheet-foot">
                <button type="button" class="mg-btn ghost" id="deleteMeetingCancel" data-close="deleteMeetingModal">Keep it</button>
                <button type="submit" class="mg-btn danger" id="deleteMeetingConfirm">Yes, delete</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var lastTrigger = null;

    function openModal(id, trigger, focusId) {
        var m = document.getElementById(id);
        if (!m) return;
        lastTrigger = trigger || null;
        m.classList.add('open');
        document.body.classList.add('mg-lock');
        if (focusId) setTimeout(function () { var f = document.getElementById(focusId); if (f) f.focus(); }, 60);
    }
    function closeModal(id) {
        var m = document.getElementById(id);
        if (m) m.classList.remove('open');
        if (!document.querySelector('.mg-backdrop.open')) document.body.classList.remove('mg-lock');
        if (lastTrigger) { lastTrigger.focus(); lastTrigger = null; }
    }
    function parse(btn, attr) { try { return JSON.parse(btn.getAttribute(attr)); } catch (err) { return null; } }

    /* Conclude */
    document.querySelectorAll('.js-conclude').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var m = parse(btn, 'data-meeting'); if (!m) return;
            document.getElementById('conclude_meeting_id').value = m.id;
            document.getElementById('concludeSub').textContent = m.team + ' \u2022 ' + m.agenda;
            document.getElementById('conclude_summary').value = m.summary || '';
            document.getElementById('conclude_item').value = '';
            document.getElementById('conclude_due').value = '';
            var sel = document.getElementById('conclude_assignee');
            sel.innerHTML = '';
            var def = document.createElement('option'); def.value = ''; def.textContent = 'Whole team'; sel.appendChild(def);
            (m.members || []).forEach(function (mem) {
                var o = document.createElement('option'); o.value = mem.id; o.textContent = mem.name; sel.appendChild(o);
            });
            var cb = document.getElementById('concludeBtn'); cb.disabled = false; cb.textContent = 'Save & Mark Conducted';
            openModal('concludeModal', btn, 'conclude_summary');
        });
    });
    var cf = document.getElementById('concludeForm');
    if (cf) cf.addEventListener('submit', function () {
        if (!cf.checkValidity()) return;
        var cb = document.getElementById('concludeBtn'); cb.textContent = 'Saving\u2026';
        setTimeout(function () { cb.disabled = true; }, 0);
    });

    /* Edit */
    document.querySelectorAll('.js-edit').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var m = parse(btn, 'data-meeting'); if (!m) return;
            document.getElementById('edit_meeting_id').value = m.id;
            document.getElementById('edit_meeting_date').value = m.meeting_date;
            document.getElementById('edit_meeting_agenda').value = m.agenda;
            document.getElementById('edit_meeting_location').value = m.location_or_link || '';
            document.getElementById('edit_meeting_summary').value = m.summary || '';
            openModal('editMeetingModal', btn, 'edit_meeting_agenda');
        });
    });

    /* Delete */
    document.querySelectorAll('.js-delete').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var n = parseInt(btn.getAttribute('data-actions') || '0', 10);
            document.getElementById('delete_meeting_id').value = btn.getAttribute('data-id');
            document.getElementById('delete_meeting_agenda').textContent = btn.getAttribute('data-agenda');
            document.getElementById('deleteMeetingNote').textContent = n > 0
                ? 'This cannot be undone. It will also remove ' + n + ' linked action item' + (n === 1 ? '' : 's') + '.'
                : 'This cannot be undone. The team will no longer see this meeting.';
            var c = document.getElementById('deleteMeetingConfirm'); c.disabled = false; c.textContent = 'Yes, delete';
            openModal('deleteMeetingModal', btn, 'deleteMeetingCancel'); // safe option first
        });
    });
    var df = document.getElementById('deleteMeetingForm');
    if (df) df.addEventListener('submit', function () {
        var c = document.getElementById('deleteMeetingConfirm'); c.textContent = 'Deleting\u2026';
        setTimeout(function () { c.disabled = true; }, 0);
    });

    document.querySelectorAll('[data-close]').forEach(function (b) {
        b.addEventListener('click', function () { closeModal(b.getAttribute('data-close')); });
    });
    document.querySelectorAll('.mg-backdrop').forEach(function (bd) {
        bd.addEventListener('click', function (e) { if (e.target === bd) closeModal(bd.id); });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') document.querySelectorAll('.mg-backdrop.open').forEach(function (m) { closeModal(m.id); });
    });

    /* Schedule form loading state */
    var sf = document.getElementById('mgScheduleForm');
    if (sf) sf.addEventListener('submit', function () {
        if (!sf.checkValidity()) return;
        var b = document.getElementById('mgScheduleBtn'), l = document.getElementById('mgScheduleLabel');
        if (l) l.textContent = 'Scheduling\u2026';
        if (b) setTimeout(function () { b.disabled = true; }, 0);
    });
    window.addEventListener('pageshow', function (e) {
        if (e.persisted) {
            var b = document.getElementById('mgScheduleBtn'), l = document.getElementById('mgScheduleLabel');
            if (b) b.disabled = false; if (l) l.textContent = 'Schedule Meeting';
        }
    });

    /* Search + filter */
    var items = document.querySelectorAll('.mg-item');
    var input = document.getElementById('mgSearch');
    var chips = document.querySelectorAll('.mg-filter');
    var none = document.getElementById('mgNoMatch');
    var active = 'all';

    function apply() {
        var q = input ? input.value.trim().toLowerCase() : '';
        var shown = 0;
        items.forEach(function (it) {
            var okF = active === 'all' ||
                      (active === 'needs' && it.getAttribute('data-needs') === '1') ||
                      it.getAttribute('data-state') === active;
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

    var alertEl = document.getElementById('mgAlert');
    if (alertEl) alertEl.scrollIntoView({ block: 'nearest' });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
