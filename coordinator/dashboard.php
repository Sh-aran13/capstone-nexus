<?php
/**
 * Capstone Nexus - Project Coordinator Dashboard
 * Modules 4, 10, 11: Workflow status, proposals pending review, guide allocation alerts,
 * and Chart.js departmental project health analytics.
 */

declare(strict_types=1);

$pageTitle = 'Project Coordinator Dashboard';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Utils\Functions;

Auth::requireRole('coordinator');
require_once __DIR__ . '/../includes/header.php';

$stats = [
    'pending_proposals' => 0,
    'active_projects'   => 0,
    'unassigned_guides' => 0,
    'completed_reviews' => 0,
];

$pendingProposals = [];
$activeCycle = null;
$healthCounts = ['On Track' => 0, 'Needs Attention' => 0, 'Delayed' => 0, 'Insufficient Data' => 0];

try {
    $pdo = Database::getConnection();

    // Active cycle
    $activeCycle = $pdo->query("SELECT id, code, name FROM academic_cycles WHERE is_active = TRUE LIMIT 1")->fetch();
    $cycleId = $activeCycle ? (int)$activeCycle['id'] : 0;

    // Metrics
    $stats['pending_proposals'] = (int)$pdo->query("SELECT COUNT(*) FROM proposals WHERE status = 'pending'")->fetchColumn();
    $stats['active_projects'] = (int)$pdo->query("SELECT COUNT(*) FROM projects WHERE status IN ('proposal_approved', 'in_progress', 'under_review')")->fetchColumn();
    $stats['unassigned_guides'] = (int)$pdo->query("
        SELECT COUNT(*) FROM projects p 
        WHERE p.status != 'proposal_rejected' 
        AND NOT EXISTS (SELECT 1 FROM guide_allocations ga WHERE ga.project_id = p.id AND ga.status = 'active')
    ")->fetchColumn();
    $stats['completed_reviews'] = (int)$pdo->query("SELECT COUNT(*) FROM evaluations WHERE status = 'submitted'")->fetchColumn();

    // Proposals needing review
    $stmtProp = $pdo->query("
        SELECT pr.id, pr.title, pr.created_at, pr.version_number,
               p.project_code, t.team_name, u.full_name as leader_name
        FROM proposals pr
        JOIN projects p ON pr.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        JOIN users u ON t.created_by_student_id = u.id
        WHERE pr.status = 'pending'
        ORDER BY pr.created_at ASC
        LIMIT 5
    ");
    $pendingProposals = $stmtProp->fetchAll();

    // Compute Health Counts for active projects
    $stmtPrjs = $pdo->query("SELECT id FROM projects WHERE status IN ('proposal_approved', 'in_progress')");
    $projects = $stmtPrjs->fetchAll();
    foreach ($projects as $pr) {
        $health = Functions::calculateProjectHealth((int)$pr['id']);
        $statusKey = $health['status'];
        if (isset($healthCounts[$statusKey])) {
            $healthCounts[$statusKey]++;
        }
    }

} catch (\Throwable $e) {
    error_log("Coordinator dashboard error: " . $e->getMessage());
}
?>

<div class="nexus-grid-4">
    <div class="kpi-card">
        <div>
            <div class="kpi-title">Proposals Pending Review</div>
            <div class="kpi-value" style="color:var(--warning);"><?= $stats['pending_proposals'] ?></div>
            <div class="kpi-subtitle">Require coordinator decision</div>
        </div>
    </div>
    <div class="kpi-card">
        <div>
            <div class="kpi-title">Active Capstone Projects</div>
            <div class="kpi-value" style="color:var(--accent);"><?= $stats['active_projects'] ?></div>
            <div class="kpi-subtitle">In current academic phase</div>
        </div>
    </div>
    <div class="kpi-card">
        <div>
            <div class="kpi-title">Unassigned Projects</div>
            <div class="kpi-value" style="color:<?= $stats['unassigned_guides'] > 0 ? 'var(--danger)' : '#ffffff' ?>;"><?= $stats['unassigned_guides'] ?></div>
            <div class="kpi-subtitle">Awaiting guide allocation</div>
        </div>
    </div>
    <div class="kpi-card">
        <div>
            <div class="kpi-title">Evaluations Submitted</div>
            <div class="kpi-value" style="color:var(--success);"><?= $stats['completed_reviews'] ?></div>
            <div class="kpi-subtitle">Completed rubric scorings</div>
        </div>
    </div>
</div>

<div class="nexus-grid-2">
    <!-- Health Analytics Chart (Module 11) -->
    <div class="nexus-card">
        <div class="card-header-flex">
            <h3>Project Health Analytics</h3>
            <span class="badge badge-info">Cycle: <?= htmlspecialchars($activeCycle['code'] ?? 'All') ?></span>
        </div>
        <div style="position:relative; height:260px; display:flex; align-items:center; justify-content:center;">
            <canvas id="healthPieChart"></canvas>
        </div>
    </div>

    <!-- Proposals Pending Review -->
    <div class="nexus-card">
        <div class="card-header-flex">
            <h3>Proposals Awaiting Approval</h3>
            <a href="proposals.php" class="btn btn-secondary btn-sm">Review All &rarr;</a>
        </div>
        <div class="nexus-table-wrapper">
            <table class="nexus-table">
                <thead>
                    <tr>
                        <th>Title / Team</th>
                        <th>Leader</th>
                        <th>Submitted</th>
                        <th style="text-align:right;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($pendingProposals)): ?>
                        <tr><td colspan="4" style="text-align:center;padding:30px;color:var(--text-muted);">No pending proposals. All caught up!</td></tr>
                    <?php else: ?>
                        <?php foreach ($pendingProposals as $p): ?>
                            <tr>
                                <td>
                                    <div style="font-weight:600;color:#ffffff;max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= htmlspecialchars($p['title']) ?></div>
                                    <div style="font-size:0.75rem;color:var(--accent);"><?= htmlspecialchars($p['team_name']) ?> (v<?= $p['version_number'] ?>)</div>
                                </td>
                                <td><?= htmlspecialchars($p['leader_name']) ?></td>
                                <td><?= date('M d, Y', strtotime($p['created_at'])) ?></td>
                                <td style="text-align:right;">
                                    <a href="proposals.php?proposal_id=<?= $p['id'] ?>" class="btn btn-primary btn-sm" style="font-size:0.75rem;">Evaluate</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const ctx = document.getElementById('healthPieChart');
    if (ctx) {
        new Chart(ctx, {
            type: 'doughnut',
            data: {
                labels: ['On Track', 'Needs Attention', 'Delayed', 'Insufficient Data'],
                datasets: [{
                    data: [
                        <?= $healthCounts['On Track'] ?>,
                        <?= $healthCounts['Needs Attention'] ?>,
                        <?= $healthCounts['Delayed'] ?>,
                        <?= $healthCounts['Insufficient Data'] ?>
                    ],
                    backgroundColor: ['#10b981', '#f59e0b', '#ef4444', '#64748b'],
                    borderWidth: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { color: '#cbd5e1', font: { family: 'Inter', size: 12 } }
                    }
                },
                cutout: '65%'
            }
        });
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
