<?php
/**
 * Capstone Nexus - Projects Directory (coordinator/projects.php)
 * Module 5: View all departmental projects, filter by status or cycle,
 * track guide alignment, and inspect project health.
 */

declare(strict_types=1);

$pageTitle = 'Departmental Capstone Projects';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Utils\Functions;

Auth::requireRole('coordinator');
require_once __DIR__ . '/../includes/header.php';

$statusFilter = trim((string)($_GET['status'] ?? ''));
$search = trim((string)($_GET['search'] ?? ''));

$projects = [];
$error = null;

try {
    $pdo = Database::getConnection();

    $sql = "
        SELECT p.id, p.project_code, p.title, p.domain, p.status, p.final_submission_status, p.created_at,
               t.team_name, d.code as dept_code,
               u_guide.full_name as guide_name,
               (SELECT COUNT(*) FROM team_members WHERE team_id = t.id) as member_count
        FROM projects p
        JOIN teams t ON p.team_id = t.id
        JOIN departments d ON p.department_id = d.id
        LEFT JOIN guide_allocations ga ON p.id = ga.project_id AND ga.status = 'active'
        LEFT JOIN users u_guide ON ga.faculty_id = u_guide.id
        WHERE 1=1
    ";
    $params = [];

    if ($statusFilter !== '') {
        $sql .= " AND p.status = :status";
        $params[':status'] = $statusFilter;
    }
    if ($search !== '') {
        $sql .= " AND (LOWER(p.title) LIKE :q OR LOWER(p.project_code) LIKE :q OR LOWER(t.team_name) LIKE :q)";
        $params[':q'] = '%' . strtolower($search) . '%';
    }

    $sql .= " ORDER BY p.created_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $projects = $stmt->fetchAll();

} catch (\Throwable $e) {
    error_log("Projects coordinator page error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
}
?>

<?php if ($error): ?>
    <div class="nexus-card" style="border-left:4px solid var(--danger);margin-bottom:20px;padding:16px;">
        <span style="color:#fca5a5;"><?= htmlspecialchars($error) ?></span>
    </div>
<?php endif; ?>

<!-- Filter Bar -->
<div class="nexus-card" style="margin-bottom: 24px; padding: 16px 20px;">
    <form method="GET" action="projects.php" style="display:flex; gap:14px; flex-wrap:wrap; align-items:center;">
        <input type="text" name="search" class="form-control" placeholder="Search by title, code or team..." value="<?= htmlspecialchars($search) ?>" style="max-width:300px;">
        
        <select name="status" class="form-control" style="max-width:220px;">
            <option value="">All Project Statuses</option>
            <option value="proposal_submitted" <?= $statusFilter === 'proposal_submitted' ? 'selected' : '' ?>>Proposal Submitted</option>
            <option value="proposal_approved" <?= $statusFilter === 'proposal_approved' ? 'selected' : '' ?>>Proposal Approved</option>
            <option value="in_progress" <?= $statusFilter === 'in_progress' ? 'selected' : '' ?>>In Progress</option>
            <option value="under_review" <?= $statusFilter === 'under_review' ? 'selected' : '' ?>>Under Review</option>
            <option value="completed" <?= $statusFilter === 'completed' ? 'selected' : '' ?>>Completed</option>
        </select>

        <button type="submit" class="btn btn-secondary">Filter</button>
        <a href="projects.php" class="btn btn-secondary" style="padding:9px 12px;">Reset</a>
    </form>
</div>

<!-- Project Directory -->
<div class="nexus-card">
    <div class="card-header-flex">
        <h3>Institutional Projects (<?= count($projects) ?>)</h3>
    </div>
    <div class="nexus-table-wrapper">
        <table class="nexus-table">
            <thead>
                <tr>
                    <th>Project Code & Title</th>
                    <th>Team</th>
                    <th>Mentor</th>
                    <th>Lifecycle Status</th>
                    <th>Project Health</th>
                    <th>Final Defense</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($projects)): ?>
                    <tr><td colspan="6" style="text-align:center;padding:30px;color:var(--text-muted);">No projects found.</td></tr>
                <?php else: ?>
                    <?php foreach ($projects as $p): ?>
                        <?php 
                            $health = Functions::calculateProjectHealth((int)$p['id']); 
                            $statusBadge = match($p['status']) {
                                'in_progress' => 'badge-info',
                                'proposal_approved' => 'badge-success',
                                'completed' => 'badge-success',
                                'proposal_rejected' => 'badge-danger',
                                default => 'badge-secondary'
                            };
                        ?>
                        <tr>
                            <td>
                                <div style="font-weight:700;color:#ffffff;"><?= htmlspecialchars($p['title']) ?></div>
                                <div style="font-size:0.75rem;color:var(--text-muted);">
                                    <?= htmlspecialchars($p['project_code']) ?> &bull; <?= htmlspecialchars($p['domain'] ?? 'General') ?>
                                </div>
                            </td>
                            <td>
                                <div><?= htmlspecialchars($p['team_name']) ?></div>
                                <div style="font-size:0.75rem;color:var(--text-muted);"><?= $p['member_count'] ?> members</div>
                            </td>
                            <td>
                                <?php if ($p['guide_name']): ?>
                                    <span style="font-weight:600;color:var(--accent);"><?= htmlspecialchars($p['guide_name']) ?></span>
                                <?php else: ?>
                                    <span class="badge badge-danger">Unassigned</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= $statusBadge ?>"><?= ucfirst(str_replace('_', ' ', $p['status'])) ?></span>
                            </td>
                            <td>
                                <span class="badge <?= $health['badge'] ?>" title="<?= htmlspecialchars($health['reason']) ?>">
                                    <?= $health['status'] ?>
                                </span>
                            </td>
                            <td>
                                <span class="badge <?= $p['final_submission_status'] === 'accepted' ? 'badge-success' : ($p['final_submission_status'] === 'submitted' ? 'badge-warning' : 'badge-secondary') ?>">
                                    <?= ucfirst(str_replace('_', ' ', $p['final_submission_status'])) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
