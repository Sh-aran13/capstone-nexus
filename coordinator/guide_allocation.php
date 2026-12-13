<?php
/**
 * Capstone Nexus - Faculty Guide Allocation (coordinator/guide_allocation.php)
 * Module 3: Match approved capstone projects with eligible faculty mentors,
 * enforce faculty workload capacity, prevent duplicate active guide allocations.
 */

declare(strict_types=1);

$pageTitle = 'Faculty Guide Allocation';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Notifications\NotificationManager;

Auth::requireRole('coordinator');

$error = $_SESSION['flash_error'] ?? null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

try {
    $pdo = Database::getConnection();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        Csrf::enforce();
        $action = $_POST['action'] ?? '';

        if ($action === 'allocate_guide') {
            $projectId = (int)($_POST['project_id'] ?? 0);
            $facultyId = (int)($_POST['faculty_id'] ?? 0);
            $allocationType = $_POST['allocation_type'] ?? 'primary_guide';
            $notes = trim((string)($_POST['notes'] ?? ''));

            if ($projectId <= 0 || $facultyId <= 0) {
                $error = 'Please select both an eligible project and a faculty mentor.';
            } else {
                // Check faculty capacity
                $stmtCap = $pdo->prepare("
                    SELECT fp.max_teams_capacity, u.full_name,
                           (SELECT COUNT(*) FROM guide_allocations WHERE faculty_id = :fid AND status = 'active') as active_count
                    FROM faculty_profiles fp
                    JOIN users u ON fp.user_id = u.id
                    WHERE fp.user_id = :fid
                ");
                $stmtCap->execute([':fid' => $facultyId]);
                $facultyData = $stmtCap->fetch();

                if (!$facultyData) {
                    $error = 'Selected faculty mentor profile not found.';
                } elseif ((int)$facultyData['active_count'] >= (int)$facultyData['max_teams_capacity']) {
                    $error = "{$facultyData['full_name']} has reached maximum mentoring capacity ({$facultyData['max_teams_capacity']} projects).";
                } else {
                    $pdo->beginTransaction();

                    // Deactivate existing primary guide if re-allocating
                    if ($allocationType === 'primary_guide') {
                        $stmtReassign = $pdo->prepare("
                            UPDATE guide_allocations 
                            SET status = 'reassigned' 
                            WHERE project_id = :pid AND allocation_type = 'primary_guide' AND status = 'active'
                        ");
                        $stmtReassign->execute([':pid' => $projectId]);
                    }

                    // Insert new allocation
                    $stmtAlloc = $pdo->prepare("
                        INSERT INTO guide_allocations (project_id, faculty_id, allocation_type, status, allocated_by_user_id, notes)
                        VALUES (:pid, :fid, :type, 'active', :alloc_by, :notes)
                    ");
                    $stmtAlloc->execute([
                        ':pid'      => $projectId,
                        ':fid'      => $facultyId,
                        ':type'     => $allocationType,
                        ':alloc_by' => Auth::id(),
                        ':notes'    => $notes ?: null
                    ]);

                    // Update project status to in_progress if currently proposal_approved
                    $stmtPrj = $pdo->prepare("UPDATE projects SET status = 'in_progress' WHERE id = :id AND status = 'proposal_approved'");
                    $stmtPrj->execute([':id' => $projectId]);

                    // Audit & Notifications
                    Auth::logAudit('GUIDE_ALLOCATED', 'guide_allocations', (int)$pdo->lastInsertId(), [
                        'project_id' => $projectId,
                        'faculty_id' => $facultyId,
                        'type'       => $allocationType
                    ]);

                    // Notify Faculty
                    NotificationManager::notify(
                        $facultyId,
                        "New Project Mentorship Allocation",
                        "You have been allocated as {$allocationType} for an active capstone project.",
                        'info',
                        'faculty/projects.php'
                    );

                    // Notify Student Team
                    NotificationManager::notifyTeam(
                        $projectId,
                        "Faculty Guide Assigned",
                        "{$facultyData['full_name']} has been officially assigned as your project mentor.",
                        'success',
                        'student/workspace.php'
                    );

                    $pdo->commit();
                    $success = "Faculty guide assigned successfully.";
                }
            }
        }
    
            if ($success !== null) { $_SESSION['flash_success'] = $success; }
            if ($error !== null) { $_SESSION['flash_error'] = $error; }
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
            exit;
        }

    // Projects list with guide status
    $stmtProjects = $pdo->query("
        SELECT p.id, p.project_code, p.title, p.status, t.team_name, d.code as dept_code,
               ga.faculty_id, u.full_name as guide_name, ga.allocation_type, ga.allocated_at
        FROM projects p
        JOIN teams t ON p.team_id = t.id
        JOIN departments d ON p.department_id = d.id
        LEFT JOIN guide_allocations ga ON p.id = ga.project_id AND ga.status = 'active'
        LEFT JOIN users u ON ga.faculty_id = u.id
        WHERE p.status NOT IN ('proposal_rejected')
        ORDER BY ga.faculty_id IS NULL DESC, p.created_at DESC
    ");
    $projects = $stmtProjects->fetchAll();

    // Available faculty with capacities
    $stmtFaculty = $pdo->query("
        SELECT u.id, u.full_name, fp.designation, fp.specialization, fp.max_teams_capacity,
               (SELECT COUNT(*) FROM guide_allocations WHERE faculty_id = u.id AND status = 'active') as active_count
        FROM users u
        JOIN faculty_profiles fp ON u.id = fp.user_id
        WHERE u.status = 'active'
        ORDER BY u.full_name ASC
    ");
    $facultyList = $stmtFaculty->fetchAll();

} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Guide allocation error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
    $projects = [];
    $facultyList = [];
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

<!-- Quick Allocation Widget -->
<div class="nexus-card" style="margin-bottom: 24px;">
    <div class="card-header-flex">
        <h3>Allocate or Reassign Faculty Guide</h3>
    </div>
    <form method="POST" action="guide_allocation.php" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px; align-items: flex-end;">
        <?= Csrf::input() ?>
        <input type="hidden" name="action" value="allocate_guide">

        <div class="form-group" style="margin:0;">
            <label>Capstone Project *</label>
            <select name="project_id" class="form-control" required>
                <option value="">Select Project...</option>
                <?php foreach ($projects as $pr): ?>
                    <option value="<?= $pr['id'] ?>">
                        <?= htmlspecialchars($pr['project_code']) ?> &ndash; <?= htmlspecialchars($pr['title']) ?> (<?= $pr['guide_name'] ? 'Guided by: ' . htmlspecialchars($pr['guide_name']) : 'UNASSIGNED' ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group" style="margin:0;">
            <label>Faculty Mentor *</label>
            <select name="faculty_id" class="form-control" required>
                <option value="">Select Faculty...</option>
                <?php foreach ($facultyList as $fac): ?>
                    <?php $isFull = $fac['active_count'] >= $fac['max_teams_capacity']; ?>
                    <option value="<?= $fac['id'] ?>" <?= $isFull ? 'disabled' : '' ?>>
                        <?= htmlspecialchars($fac['full_name']) ?> (<?= $fac['active_count'] ?>/<?= $fac['max_teams_capacity'] ?> projects) &ndash; <?= htmlspecialchars($fac['designation']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group" style="margin:0;">
            <label>Role</label>
            <select name="allocation_type" class="form-control">
                <option value="primary_guide">Primary Faculty Guide</option>
                <option value="co_guide">Co-Guide</option>
            </select>
        </div>

        <div class="form-group" style="margin:0;">
            <label>Allocation Notes</label>
            <input type="text" name="notes" class="form-control" placeholder="Domain specialization alignment...">
        </div>

        <div>
            <button type="submit" class="btn btn-primary" style="width:100%; height:42px;">Assign Mentor</button>
        </div>
    </form>
</div>

<!-- Project Mentorship Status Table -->
<div class="nexus-card">
    <div class="card-header-flex">
        <h3>Project Allocation Roster (<?= count($projects) ?>)</h3>
    </div>
    <div class="nexus-table-wrapper">
        <table class="nexus-table">
            <thead>
                <tr>
                    <th>Project</th>
                    <th>Team</th>
                    <th>Department</th>
                    <th>Assigned Guide</th>
                    <th>Allocation Status</th>
                    <th>Allocated Date</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($projects)): ?>
                    <tr><td colspan="6" style="text-align:center;padding:24px;">No projects registered.</td></tr>
                <?php else: ?>
                    <?php foreach ($projects as $p): ?>
                        <tr>
                            <td>
                                <div style="font-weight:700;color:#ffffff;"><?= htmlspecialchars($p['title']) ?></div>
                                <div style="font-size:0.75rem;color:var(--text-muted);"><?= htmlspecialchars($p['project_code']) ?></div>
                            </td>
                            <td><?= htmlspecialchars($p['team_name']) ?></td>
                            <td><span class="badge badge-secondary"><?= htmlspecialchars($p['dept_code']) ?></span></td>
                            <td>
                                <?php if ($p['guide_name']): ?>
                                    <div style="font-weight:600;color:var(--accent);"><?= htmlspecialchars($p['guide_name']) ?></div>
                                    <div style="font-size:0.72rem;color:var(--text-muted);"><?= ucfirst(str_replace('_', ' ', $p['allocation_type'])) ?></div>
                                <?php else: ?>
                                    <span class="badge badge-danger">Unassigned</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= $p['guide_name'] ? 'badge-success' : 'badge-warning' ?>">
                                    <?= $p['guide_name'] ? 'Allocated' : 'Needs Allocation' ?>
                                </span>
                            </td>
                            <td><?= $p['allocated_at'] ? date('M d, Y', strtotime($p['allocated_at'])) : 'â€”' ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
