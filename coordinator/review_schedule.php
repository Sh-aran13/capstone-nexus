<?php
/**
 * Capstone Nexus - Review Rounds & Rubrics Management (coordinator/review_schedule.php)
 * Module 9: Create review rounds, configure rubric criteria, schedule evaluation sessions,
 * and assign independent evaluators.
 */

declare(strict_types=1);

$pageTitle = 'Reviews & Evaluation Rubrics';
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

Auth::requireRole('coordinator');

$error = $_SESSION['flash_error'] ?? null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

try {
    $pdo = Database::getConnection();

    // Active cycle
    $activeCycle = $pdo->query("SELECT id, code, name FROM academic_cycles WHERE is_active = TRUE LIMIT 1")->fetch();
    $cycleId = $activeCycle ? (int)$activeCycle['id'] : 0;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        Csrf::enforce();
        $action = $_POST['action'] ?? '';

        if ($action === 'create_round') {
            $roundName = trim((string)($_POST['round_name'] ?? ''));
            $roundNum = (int)($_POST['round_number'] ?? 1);
            $startDate = trim((string)($_POST['start_date'] ?? ''));
            $endDate = trim((string)($_POST['end_date'] ?? ''));
            $maxMarks = (float)($_POST['max_total_marks'] ?? 50.0);

            $validator = new Validator($_POST);
            $validator->required('round_name')->required('start_date')->required('end_date')->dateAfter('end_date', 'start_date');

            if (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                $stmtIns = $pdo->prepare("
                    INSERT INTO review_rounds (academic_cycle_id, round_name, round_number, start_date, end_date, max_total_marks, status)
                    VALUES (:cycle_id, :name, :num, :start, :end, :marks, 'scheduled')
                ");
                $stmtIns->execute([
                    ':cycle_id' => $cycleId,
                    ':name'     => $roundName,
                    ':num'      => $roundNum,
                    ':start'    => $startDate,
                    ':end'      => $endDate,
                    ':marks'    => $maxMarks
                ]);
                Auth::logAudit('REVIEW_ROUND_CREATED', 'review_rounds', (int)$pdo->lastInsertId(), ['name' => $roundName]);
                $success = "Review round '{$roundName}' created.";
            }
        } elseif ($action === 'add_rubric') {
            $roundId = (int)($_POST['review_round_id'] ?? 0);
            $criterionName = trim((string)($_POST['criterion_name'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            $marks = (float)($_POST['max_marks'] ?? 0);

            if ($roundId <= 0 || $criterionName === '' || $marks <= 0) {
                $error = 'Please provide valid rubric criterion name and positive maximum marks.';
            } else {
                $stmtR = $pdo->prepare("
                    INSERT INTO evaluation_rubrics (review_round_id, criterion_name, description, max_marks)
                    VALUES (:round_id, :name, :desc, :marks)
                ");
                $stmtR->execute([
                    ':round_id' => $roundId,
                    ':name'     => $criterionName,
                    ':desc'     => $desc ?: null,
                    ':marks'    => $marks
                ]);
                $success = "Rubric criterion '{$criterionName}' added.";
            }
        } elseif ($action === 'assign_evaluator') {
            $roundId = (int)($_POST['review_round_id'] ?? 0);
            $projectId = (int)($_POST['project_id'] ?? 0);
            $evaluatorId = (int)($_POST['evaluator_user_id'] ?? 0);
            $scheduledTime = trim((string)($_POST['scheduled_datetime'] ?? ''));
            $venue = trim((string)($_POST['venue'] ?? ''));

            if ($roundId <= 0 || $projectId <= 0 || $evaluatorId <= 0) {
                $error = 'Please select review round, project, and evaluator.';
            } else {
                // Prevent duplicate assignment for same round and project
                $stmtDup = $pdo->prepare("SELECT id FROM review_assignments WHERE review_round_id = :rid AND project_id = :pid AND evaluator_user_id = :eid");
                $stmtDup->execute([':rid' => $roundId, ':pid' => $projectId, ':eid' => $evaluatorId]);
                if ($stmtDup->fetch()) {
                    $error = 'This evaluator is already assigned to this project for this review round.';
                } else {
                    $stmtAssign = $pdo->prepare("
                        INSERT INTO review_assignments (review_round_id, project_id, evaluator_user_id, scheduled_datetime, venue, assigned_by_user_id, status)
                        VALUES (:rid, :pid, :eid, :dt, :venue, :assigned_by, 'assigned')
                    ");
                    $stmtAssign->execute([
                        ':rid'         => $roundId,
                        ':pid'         => $projectId,
                        ':eid'         => $evaluatorId,
                        ':dt'          => $scheduledTime ?: null,
                        ':venue'       => $venue ?: null,
                        ':assigned_by' => Auth::id()
                    ]);

                    NotificationManager::notify(
                        $evaluatorId,
                        "New Review Assignment",
                        "You have been assigned to evaluate a project for review round #{$roundId}.",
                        'info',
                        'evaluator/schedule.php'
                    );

                    // Notify team leader and all team members with evaluator, schedule, and venue details
                    $stmtEval = $pdo->prepare("SELECT full_name FROM users WHERE id = :eid");
                    $stmtEval->execute([':eid' => $evaluatorId]);
                    $evalName = (string)($stmtEval->fetchColumn() ?: 'Evaluator');

                    $stmtRound = $pdo->prepare("SELECT round_name FROM review_rounds WHERE id = :rid");
                    $stmtRound->execute([':rid' => $roundId]);
                    $roundName = (string)($stmtRound->fetchColumn() ?: "Review Round #{$roundId}");

                    $stmtTeamStudents = $pdo->prepare("
                        SELECT tm.student_id, p.title AS project_title
                        FROM projects p
                        JOIN team_members tm ON p.team_id = tm.team_id
                        WHERE p.id = :pid
                    ");
                    $stmtTeamStudents->execute([':pid' => $projectId]);
                    $teamRows = $stmtTeamStudents->fetchAll(\PDO::FETCH_ASSOC);

                    $whenText = $scheduledTime !== '' ? date('M d, Y h:i A', strtotime($scheduledTime)) : 'TBA';
                    $venueText = $venue !== '' ? $venue : 'TBA';
                    foreach ($teamRows as $tr) {
                        NotificationManager::notify(
                            (int)$tr['student_id'],
                            "Review Scheduled: {$roundName}",
                            "Evaluator {$evalName} has been assigned to your project ({$tr['project_title']}). Schedule: {$whenText} | Venue: {$venueText}.",
                            'info',
                            'student/workspace.php'
                        );
                    }

                    $success = "Evaluator assigned to project review session.";
                }
            }
        }
    
            if ($success !== null) { $_SESSION['flash_success'] = $success; }
            if ($error !== null) { $_SESSION['flash_error'] = $error; }
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
            exit;
        }

    // Fetch review rounds
    $stmtRounds = $pdo->query("SELECT * FROM review_rounds ORDER BY round_number ASC");
    $reviewRounds = $stmtRounds->fetchAll();

    // Fetch all active projects
    $projects = $pdo->query("SELECT id, project_code, title FROM projects WHERE status NOT IN ('proposal_rejected') ORDER BY title ASC")->fetchAll();

    // Fetch evaluators (role_id = 5)
    $evaluators = $pdo->query("SELECT id, full_name, email FROM users WHERE role_id = 5 AND status = 'active' ORDER BY full_name ASC")->fetchAll();

    // Fetch existing assignments
    $stmtAssignments = $pdo->query("
        SELECT ra.id, ra.scheduled_datetime, ra.venue, ra.status,
               rr.round_name, p.title as project_title, p.project_code,
               u.full_name as evaluator_name,
               (SELECT total_score FROM evaluations WHERE review_assignment_id = ra.id) as score
        FROM review_assignments ra
        JOIN review_rounds rr ON ra.review_round_id = rr.id
        JOIN projects p ON ra.project_id = p.id
        JOIN users u ON ra.evaluator_user_id = u.id
        ORDER BY ra.scheduled_datetime DESC NULLS LAST
    ");
    $assignments = $stmtAssignments->fetchAll();

} catch (\Throwable $e) {
    error_log("Review schedule error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
    $reviewRounds = [];
    $assignments = [];
    $projects = [];
    $evaluators = [];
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

<div class="nexus-grid-2">
    <!-- Create Review Round -->
    <div class="nexus-card">
        <div class="card-header-flex">
            <h3>Create Review Round</h3>
        </div>
        <form method="POST" action="review_schedule.php">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="create_round">

            <div class="form-group">
                <label>Round Name *</label>
                <input type="text" name="round_name" class="form-control" placeholder="Review 2: Mid-Term Demo & Architecture" required>
            </div>
            <div class="form-row" style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                <div class="form-group">
                    <label>Round Number *</label>
                    <input type="number" name="round_number" class="form-control" value="2" min="1" max="10" required>
                </div>
                <div class="form-group">
                    <label>Maximum Total Marks *</label>
                    <input type="number" step="0.5" name="max_total_marks" class="form-control" value="50.00" required>
                </div>
            </div>
            <div class="form-row" style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                <div class="form-group">
                    <label>Start Date *</label>
                    <input type="date" name="start_date" class="form-control" required>
                </div>
                <div class="form-group">
                    <label>End Date *</label>
                    <input type="date" name="end_date" class="form-control" required>
                </div>
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%;">Create Review Round</button>
        </form>
    </div>

    <!-- Assign Evaluator -->
    <div class="nexus-card">
        <div class="card-header-flex">
            <h3>Schedule Review & Assign Evaluator</h3>
        </div>
        <form method="POST" action="review_schedule.php">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="assign_evaluator">

            <div class="form-group">
                <label>Review Round *</label>
                <select name="review_round_id" class="form-control" required>
                    <option value="">Select Round...</option>
                    <?php foreach ($reviewRounds as $rr): ?>
                        <option value="<?= $rr['id'] ?>"><?= htmlspecialchars($rr['round_name']) ?> (Max: <?= $rr['max_total_marks'] ?> marks)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label>Project *</label>
                <select name="project_id" class="form-control" required>
                    <option value="">Select Project...</option>
                    <?php foreach ($projects as $pr): ?>
                        <option value="<?= $pr['id'] ?>"><?= htmlspecialchars($pr['project_code']) ?> &ndash; <?= htmlspecialchars($pr['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label>Evaluator *</label>
                <select name="evaluator_user_id" class="form-control" required>
                    <option value="">Select Evaluator...</option>
                    <?php foreach ($evaluators as $ev): ?>
                        <option value="<?= $ev['id'] ?>"><?= htmlspecialchars($ev['full_name']) ?> (<?= htmlspecialchars($ev['email']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-row" style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                <div class="form-group">
                    <label>Scheduled Date & Time</label>
                    <input type="datetime-local" name="scheduled_datetime" class="form-control">
                </div>
                <div class="form-group">
                    <label>Venue / Link</label>
                    <input type="text" name="venue" class="form-control" placeholder="Lab 4 / Seminar Hall">
                </div>
            </div>

            <button type="submit" class="btn btn-primary" style="width:100%;">Schedule & Assign</button>
        </form>
    </div>
</div>

<!-- Scheduled Assignments Table -->
<div class="nexus-card" style="margin-top:24px;">
    <div class="card-header-flex">
        <h3>Scheduled Review Sessions (<?= count($assignments) ?>)</h3>
    </div>
    <div class="nexus-table-wrapper">
        <table class="nexus-table">
            <thead>
                <tr>
                    <th>Review Round</th>
                    <th>Project</th>
                    <th>Evaluator</th>
                    <th>Date & Time</th>
                    <th>Venue</th>
                    <th>Evaluation Status</th>
                    <th>Score</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($assignments)): ?>
                    <tr><td colspan="7" style="text-align:center;padding:24px;">No reviews scheduled yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($assignments as $a): ?>
                        <tr>
                            <td style="font-weight:600;color:#ffffff;"><?= htmlspecialchars($a['round_name']) ?></td>
                            <td>
                                <div><?= htmlspecialchars($a['project_title']) ?></div>
                                <div style="font-size:0.75rem;color:var(--text-muted);"><?= htmlspecialchars($a['project_code']) ?></div>
                            </td>
                            <td><span style="color:var(--accent);font-weight:600;"><?= htmlspecialchars($a['evaluator_name']) ?></span></td>
                            <td><?= $a['scheduled_datetime'] ? date('M d, Y h:i A', strtotime($a['scheduled_datetime'])) : 'TBD' ?></td>
                            <td><?= htmlspecialchars($a['venue'] ?? 'â€”') ?></td>
                            <td>
                                <span class="badge <?= $a['status'] === 'completed' ? 'badge-success' : 'badge-warning' ?>">
                                    <?= ucfirst($a['status']) ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($a['score'] !== null): ?>
                                    <strong style="color:var(--success);"><?= $a['score'] ?></strong>
                                <?php else: ?>
                                    <span style="color:var(--text-muted);">Pending</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
