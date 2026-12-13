<?php
/**
 * Capstone Nexus - Guide Meetings & Action Items (faculty/meetings.php)
 * Module 8: Schedule guide meetings, record agendas, meeting summaries,
 * and track actionable items with assigned student owners.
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
        } elseif ($action === 'complete_meeting') {
            $meetingId = (int)($_POST['meeting_id'] ?? 0);
            $summary = trim((string)($_POST['summary'] ?? ''));
            $actionItem = trim((string)($_POST['action_item'] ?? ''));
            $assignedStudentId = (int)($_POST['assigned_to_user_id'] ?? 0);
            $actionDueDate = trim((string)($_POST['action_due_date'] ?? ''));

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
    
            if ($success !== null) { $_SESSION['flash_success'] = $success; }
            if ($error !== null) { $_SESSION['flash_error'] = $error; }
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
            exit;
        }

    // List meetings
    $stmtMeetings = $pdo->prepare("
        SELECT m.id, m.project_id, m.meeting_date, m.agenda, m.summary, m.status, m.location_or_link,
               p.title as project_title, t.team_name, t.id as team_id
        FROM meetings m
        JOIN projects p ON m.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        WHERE m.guide_user_id = :gid
        ORDER BY m.meeting_date DESC
    ");
    $stmtMeetings->execute([':gid' => $guideId]);
    $meetings = $stmtMeetings->fetchAll();

    $scheduledCount = 0;
    $conductedCount = 0;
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
?>

<?php if ($error): ?>
    <div class="nexus-card" style="border-left:4px solid var(--danger);margin-bottom:20px;padding:16px;">
        <span style="color:#fca5a5;"><?= htmlspecialchars($error) ?></span>
    </div>
<?php endif; ?>

<?php if ($success): ?>
    <div class="nexus-card" style="border-left:4px solid var(--success);margin-bottom:20px;padding:16px;">
        <span style="color:#6ee7b7;"><?= htmlspecialchars($success) ?></span>
    </div>
<?php endif; ?>

<style>
    .meetings-page-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 16px;
        margin-bottom: 24px;
        padding: 20px 24px;
        background: linear-gradient(135deg, rgba(30, 41, 59, 0.92), rgba(15, 23, 42, 0.96));
        border: 1px solid rgba(148, 163, 184, 0.18);
        border-radius: 14px;
        box-shadow: 0 8px 24px rgba(0, 0, 0, 0.25);
    }
    .meetings-page-header h2 {
        margin: 0 0 4px 0;
        font-size: 1.45rem;
        font-weight: 700;
        color: #f8fafc;
        letter-spacing: -0.01em;
    }
    .meetings-page-header p {
        margin: 0;
        font-size: 0.9rem;
        color: #cbd5e1;
    }
    .meeting-stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
        gap: 16px;
        margin-bottom: 24px;
    }
    .meeting-stat-card {
        background: rgba(30, 41, 59, 0.78);
        border: 1px solid rgba(148, 163, 184, 0.16);
        border-top: 3px solid #3b82f6;
        border-radius: 12px;
        padding: 18px 20px;
        display: flex;
        flex-direction: column;
        gap: 6px;
        box-shadow: 0 4px 14px rgba(0, 0, 0, 0.18);
    }
    .meeting-stat-card.stat-scheduled { border-top-color: #38bdf8; }
    .meeting-stat-card.stat-conducted { border-top-color: #10b981; }
    .meeting-stat-label {
        font-size: 0.78rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #cbd5e1;
    }
    .meeting-stat-value {
        font-size: 1.75rem;
        font-weight: 800;
        color: #ffffff;
        line-height: 1.2;
    }
    .nexus-table {
        width: 100%;
        border-collapse: separate;
        border-spacing: 0;
    }
    .nexus-table thead th {
        background: rgba(15, 23, 42, 0.75);
        color: #f1f5f9;
        font-weight: 700;
        font-size: 0.78rem;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        border-bottom: 2px solid rgba(148, 163, 184, 0.24);
        padding: 14px 18px;
        white-space: nowrap;
    }
    .nexus-table tbody tr {
        background: rgba(15, 23, 42, 0.35);
        transition: background-color 0.15s ease;
    }
    .nexus-table tbody tr:nth-child(even) {
        background: rgba(30, 41, 59, 0.55);
    }
    .nexus-table tbody tr:hover {
        background: rgba(51, 65, 85, 0.65);
    }
    .nexus-table tbody td {
        padding: 16px 18px;
        vertical-align: middle;
        border-bottom: 1px solid rgba(148, 163, 184, 0.16);
        color: #f8fafc;
        font-size: 0.92rem;
    }
    .meeting-actions-group {
        display: inline-flex;
        align-items: center;
        justify-content: flex-end;
        gap: 8px;
        flex-wrap: wrap;
    }
    .btn-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 36px;
        height: 36px;
        border-radius: 9px;
        cursor: pointer;
        transition: all 0.15s ease;
        padding: 0;
    }
    .btn-icon:hover {
        transform: translateY(-1px);
    }
    .btn-icon-edit {
        background: rgba(59, 130, 246, 0.16);
        border: 1px solid rgba(59, 130, 246, 0.42);
        color: #60a5fa;
    }
    .btn-icon-edit:hover {
        background: rgba(59, 130, 246, 0.3);
        border-color: #60a5fa;
        color: #ffffff;
    }
    .btn-icon-delete {
        background: rgba(239, 68, 68, 0.16);
        border: 1px solid rgba(239, 68, 68, 0.42);
        color: #f87171;
    }
    .btn-icon-delete:hover {
        background: rgba(239, 68, 68, 0.3);
        border-color: #f87171;
        color: #ffffff;
    }
    .nexus-modal-backdrop {
        position: fixed;
        inset: 0;
        background: rgba(15, 23, 42, 0.8);
        backdrop-filter: blur(5px);
        display: none;
        align-items: center;
        justify-content: center;
        z-index: 1000;
        padding: 16px;
    }
    .nexus-modal-backdrop.open {
        display: flex;
    }
    .nexus-modal-backdrop .nexus-modal {
        background: #1e293b;
        border: 1px solid rgba(148, 163, 184, 0.22);
        border-radius: 14px;
        width: 100%;
        max-width: 520px;
        padding: 24px;
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.55);
        text-align: left;
    }
    .nexus-modal-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 18px;
    }
    .nexus-modal-header h3 {
        margin: 0;
        font-size: 1.15rem;
        color: #f8fafc;
    }
    .nexus-modal-close {
        background: transparent;
        border: none;
        color: #cbd5e1;
        font-size: 1.5rem;
        line-height: 1;
        cursor: pointer;
        padding: 4px;
    }
    .nexus-modal-close:hover {
        color: #ffffff;
    }
    .nexus-modal-footer {
        display: flex;
        justify-content: flex-end;
        gap: 10px;
        margin-top: 20px;
    }
</style>

<!-- Page Header -->
<div class="meetings-page-header">
    <div>
        <h2>Guide Meetings &amp; Action Items</h2>
        <p>Schedule supervision meetings, record discussion summaries, and manage follow-up actions.</p>
    </div>
</div>

<!-- Summary Stats -->
<div class="meeting-stats-grid">
    <div class="meeting-stat-card">
        <span class="meeting-stat-label">Total Meetings</span>
        <span class="meeting-stat-value"><?= count($meetings) ?></span>
    </div>
    <div class="meeting-stat-card stat-scheduled">
        <span class="meeting-stat-label">Scheduled</span>
        <span class="meeting-stat-value" style="color: #38bdf8;"><?= $scheduledCount ?></span>
    </div>
    <div class="meeting-stat-card stat-conducted">
        <span class="meeting-stat-label">Conducted</span>
        <span class="meeting-stat-value" style="color: #34d399;"><?= $conductedCount ?></span>
    </div>
</div>

<!-- Schedule Meeting Form -->
<div class="nexus-card" style="margin-bottom: 24px;">
    <div class="card-header-flex">
        <h3>Schedule Project Meeting</h3>
    </div>
    <form method="POST" action="meetings.php" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; align-items: flex-end;">
        <?= Csrf::input() ?>
        <input type="hidden" name="action" value="schedule_meeting">

        <div class="form-group" style="margin:0;">
            <label>Project / Team *</label>
            <select name="project_id" class="form-control" required>
                <option value="">Select Project...</option>
                <?php foreach ($myProjects as $pr): ?>
                    <option value="<?= $pr['id'] ?>"><?= htmlspecialchars($pr['team_name']) ?> &ndash; <?= htmlspecialchars($pr['title']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group" style="margin:0;">
            <label>Date &amp; Time *</label>
            <input type="datetime-local" name="meeting_date" class="form-control" required>
        </div>

        <div class="form-group" style="margin:0;">
            <label>Agenda *</label>
            <input type="text" name="agenda" class="form-control" placeholder="Milestone 2 progress check..." required>
        </div>

        <div class="form-group" style="margin:0;">
            <label>Location / Link</label>
            <input type="text" name="location_or_link" class="form-control" placeholder="Faculty Cabin 304 / Lab B">
        </div>

        <div>
            <button type="submit" class="btn btn-primary" style="width:100%; height:42px;">+ Schedule Meeting</button>
        </div>
    </form>
</div>

<!-- Meetings Roster -->
<div class="nexus-card">
    <div class="card-header-flex">
        <h3>Supervision Meeting Logs (<?= count($meetings) ?>)</h3>
    </div>
    <div class="nexus-table-wrapper">
        <table class="nexus-table">
            <thead>
                <tr>
                    <th>Date &amp; Time</th>
                    <th>Project / Team</th>
                    <th>Agenda &amp; Location</th>
                    <th>Status</th>
                    <th>Summary / Action Items</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($meetings)): ?>
                    <tr><td colspan="6" style="text-align:center;padding:32px;color:#cbd5e1;">No meetings logged yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($meetings as $m): ?>
                        <tr>
                            <td style="font-weight:700;color:#ffffff;white-space:nowrap;">
                                <?= date('M d, Y', strtotime($m['meeting_date'])) ?>
                                <div style="font-size:0.8rem;font-weight:500;color:#cbd5e1;margin-top:2px;">
                                    <?= date('h:i A', strtotime($m['meeting_date'])) ?>
                                </div>
                            </td>
                            <td>
                                <div style="font-weight:700;color:#ffffff;"><?= htmlspecialchars($m['team_name']) ?></div>
                                <div style="font-size:0.82rem;color:#e2e8f0;margin-top:2px;"><?= htmlspecialchars($m['project_title']) ?></div>
                            </td>
                            <td>
                                <div style="font-weight:600;color:#f8fafc;"><?= htmlspecialchars($m['agenda']) ?></div>
                                <div style="font-size:0.82rem;color:#cbd5e1;margin-top:2px;"><?= htmlspecialchars($m['location_or_link'] ?: 'In-person') ?></div>
                            </td>
                            <td>
                                <span class="badge <?= $m['status'] === 'conducted' ? 'badge-success' : 'badge-info' ?>">
                                    <?= ucfirst($m['status']) ?>
                                </span>
                            </td>
                            <td>
                                <?php if (!empty($m['summary'])): ?>
                                    <div style="font-size:0.86rem;color:#f1f5f9;max-width:250px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= htmlspecialchars($m['summary']) ?>">
                                        <?= htmlspecialchars($m['summary']) ?>
                                    </div>
                                <?php elseif ($m['status'] === 'scheduled'): ?>
                                    <details style="text-align:left;">
                                        <summary class="btn btn-secondary btn-sm" style="font-size:0.78rem;cursor:pointer;display:inline-block;">Conclude Notes</summary>
                                        <form method="POST" action="meetings.php" style="margin-top:10px;background:#0b1120;padding:12px;border-radius:8px;border:1px solid rgba(148,163,184,0.24);min-width:280px;">
                                            <?= Csrf::input() ?>
                                            <input type="hidden" name="action" value="complete_meeting">
                                            <input type="hidden" name="meeting_id" value="<?= $m['id'] ?>">

                                            <div class="form-group" style="margin-bottom:8px;">
                                                <label style="font-size:0.78rem;color:#e2e8f0;">Discussion Summary</label>
                                                <textarea name="summary" class="form-control" style="min-height:60px;font-size:0.82rem;" placeholder="Key discussion points..." required></textarea>
                                            </div>
                                            <div class="form-group" style="margin-bottom:8px;">
                                                <label style="font-size:0.78rem;color:#e2e8f0;">Action Item (optional)</label>
                                                <input type="text" name="action_item" class="form-control" style="font-size:0.82rem;" placeholder="Follow-up task...">
                                            </div>
                                            <div class="form-group" style="margin-bottom:8px;">
                                                <label style="font-size:0.78rem;color:#e2e8f0;">Action Due Date</label>
                                                <input type="date" name="action_due_date" class="form-control" style="font-size:0.82rem;">
                                            </div>
                                            <button type="submit" class="btn btn-success btn-sm" style="width:100%;">Save &amp; Mark Conducted</button>
                                        </form>
                                    </details>
                                <?php else: ?>
                                    <span style="color:#94a3b8;font-size:0.82rem;font-style:italic;">No summary recorded</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:right;">
                                <div class="meeting-actions-group">

                                    <button type="button"
                                            class="btn-icon btn-icon-edit"
                                            title="Edit Meeting"
                                            aria-label="Edit Meeting"
                                            onclick='openEditMeetingModal(<?= json_encode([
                                                "id" => (int)$m["id"],
                                                "meeting_date" => date("Y-m-d\\TH:i", strtotime($m["meeting_date"])),
                                                "agenda" => $m["agenda"],
                                                "location_or_link" => $m["location_or_link"] ?? "",
                                                "summary" => $m["summary"] ?? ""
                                            ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                                            <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
                                        </svg>
                                    </button>

                                    <button type="button"
                                            class="btn-icon btn-icon-delete"
                                            title="Delete Meeting"
                                            aria-label="Delete Meeting"
                                            onclick='openDeleteMeetingModal(<?= (int)$m["id"] ?>, <?= json_encode($m["agenda"], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <polyline points="3 6 5 6 21 6"></polyline>
                                            <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                            <line x1="10" y1="11" x2="10" y2="17"></line>
                                            <line x1="14" y1="11" x2="14" y2="17"></line>
                                        </svg>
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

<!-- Edit Meeting Modal -->
<div id="editMeetingModal" class="nexus-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="editMeetingModalTitle">
    <div class="nexus-modal">
        <div class="nexus-modal-header">
            <h3 id="editMeetingModalTitle">Edit Meeting</h3>
            <button type="button" class="nexus-modal-close" onclick="closeMeetingModal('editMeetingModal')" aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="meetings.php">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="edit_meeting">
            <input type="hidden" name="meeting_id" id="edit_meeting_id">

            <div class="form-group" style="margin-bottom: 14px;">
                <label for="edit_meeting_date">Date &amp; Time *</label>
                <input type="datetime-local" id="edit_meeting_date" name="meeting_date" class="form-control" required>
            </div>
            <div class="form-group" style="margin-bottom: 14px;">
                <label for="edit_meeting_agenda">Agenda *</label>
                <input type="text" id="edit_meeting_agenda" name="agenda" class="form-control" required>
            </div>
            <div class="form-group" style="margin-bottom: 14px;">
                <label for="edit_meeting_location">Location / Link</label>
                <input type="text" id="edit_meeting_location" name="location_or_link" class="form-control" placeholder="Faculty Cabin 304 / Lab B">
            </div>
            <div class="form-group" style="margin-bottom: 0;">
                <label for="edit_meeting_summary">Discussion Summary</label>
                <textarea id="edit_meeting_summary" name="summary" class="form-control" rows="3" placeholder="Key discussion points..."></textarea>
            </div>

            <div class="nexus-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeMeetingModal('editMeetingModal')">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Meeting Confirmation Modal -->
<div id="deleteMeetingModal" class="nexus-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="deleteMeetingModalTitle">
    <div class="nexus-modal" style="max-width: 420px;">
        <div class="nexus-modal-header">
            <h3 id="deleteMeetingModalTitle" style="color: #f87171;">Delete Meeting</h3>
            <button type="button" class="nexus-modal-close" onclick="closeMeetingModal('deleteMeetingModal')" aria-label="Close">&times;</button>
        </div>
        <p style="color: #e2e8f0; font-size: 0.92rem; line-height: 1.5; margin: 0 0 12px 0;">
            Are you sure you want to permanently delete the meeting <strong id="delete_meeting_agenda" style="color:#ffffff;"></strong>?
        </p>
        <p style="color: #94a3b8; font-size: 0.82rem; margin: 0;">
            This will also remove any associated action items and cannot be undone.
        </p>
        <form method="POST" action="meetings.php">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="delete_meeting">
            <input type="hidden" name="meeting_id" id="delete_meeting_id">
            <div class="nexus-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeMeetingModal('deleteMeetingModal')">Cancel</button>
                <button type="submit" class="btn btn-danger" style="background:#dc2626;border-color:#dc2626;color:#fff;">Delete Permanently</button>
            </div>
        </form>
    </div>
</div>

<script>
    function openEditMeetingModal(meeting) {
        document.getElementById('edit_meeting_id').value = meeting.id;
        document.getElementById('edit_meeting_date').value = meeting.meeting_date;
        document.getElementById('edit_meeting_agenda').value = meeting.agenda;
        document.getElementById('edit_meeting_location').value = meeting.location_or_link || '';
        document.getElementById('edit_meeting_summary').value = meeting.summary || '';
        document.getElementById('editMeetingModal').classList.add('open');
    }

    function openDeleteMeetingModal(id, agenda) {
        document.getElementById('delete_meeting_id').value = id;
        document.getElementById('delete_meeting_agenda').textContent = agenda;
        document.getElementById('deleteMeetingModal').classList.add('open');
    }

    function closeMeetingModal(modalId) {
        document.getElementById(modalId).classList.remove('open');
    }

    document.querySelectorAll('.nexus-modal-backdrop').forEach(function (backdrop) {
        backdrop.addEventListener('click', function (e) {
            if (e.target === backdrop) {
                backdrop.classList.remove('open');
            }
        });
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.nexus-modal-backdrop.open').forEach(function (m) {
                m.classList.remove('open');
            });
        }
    });
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
