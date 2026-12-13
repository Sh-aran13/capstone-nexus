<?php
/**
 * Capstone Nexus - Faculty Supervised Projects (faculty/projects.php)
 * Module 5: Detailed view of faculty allocated projects and team rosters.
 */

declare(strict_types=1);

$pageTitle = 'Supervised Projects';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Utils\Functions;

Auth::requireRole('faculty');
$guideId = Auth::id();
$actionMsg = '';
$actionErr = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['final_defense_action'], $_POST['project_id'])) {
    Csrf::enforce();
    $pid = (int)$_POST['project_id'];
    $act = (string)$_POST['final_defense_action'];

    if ($pid > 0 && in_array($act, ['accept', 'reject'], true)) {
        try {
            $pdo = Database::getConnection();
            $chk = $pdo->prepare("SELECT p.id FROM projects p JOIN guide_allocations ga ON p.id = ga.project_id WHERE p.id = :pid AND ga.faculty_id = :fid AND ga.status = 'active' LIMIT 1");
            $chk->execute([':pid' => $pid, ':fid' => $guideId]);
            if ($chk->fetch()) {
                if ($act === 'accept') {
                    $upd = $pdo->prepare("UPDATE projects SET final_submission_status = 'accepted', status = 'completed' WHERE id = :pid");
                    $upd->execute([':pid' => $pid]);
                    $actionMsg = 'Final defense accepted. Project status is now Completed.';
                } else {
                    $upd = $pdo->prepare("UPDATE projects SET final_submission_status = 'rejected' WHERE id = :pid");
                    $upd->execute([':pid' => $pid]);
                    $actionMsg = 'Final defense rejected. The team has been notified to revise.';
                }
            } else {
                $actionErr = 'You are not authorized to update this project.';
            }
        } catch (\Throwable $e) {
            error_log("Faculty final defense action error: " . $e->getMessage());
            $actionErr = 'Database error while updating final defense status.';
        }
    }
}

require_once __DIR__ . '/../includes/header.php';
$projects = [];

try {
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare("
        SELECT p.id, p.project_code, p.title, p.abstract, p.domain, p.status, p.final_submission_status,
               t.team_name, t.id as team_id, ga.allocation_type, ga.allocated_at,
               (SELECT COUNT(*) FROM milestones WHERE project_id = p.id) as milestone_count,
               (SELECT COUNT(*) FROM documents WHERE project_id = p.id) as document_count
        FROM projects p
        JOIN teams t ON p.team_id = t.id
        JOIN guide_allocations ga ON p.id = ga.project_id
        WHERE ga.faculty_id = :fid AND ga.status = 'active'
        ORDER BY p.created_at DESC
    ");
    $stmt->execute([':fid' => $guideId]);
    $projects = $stmt->fetchAll();

} catch (\Throwable $e) {
    error_log("Faculty projects error: " . $e->getMessage());
}
?>

<style>
    .projects-toolbar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 16px;
    }
    .projects-filter-group {
        display: flex;
        gap: 10px;
        flex-wrap: wrap;
        align-items: center;
    }
    .projects-search-input {
        padding: 8px 14px;
        border-radius: 10px;
        border: 1px solid var(--border-subtle);
        background: rgba(255, 255, 255, 0.9);
        color: var(--text-heading);
        font-size: 0.85rem;
        min-width: 240px;
        outline: none;
        transition: border-color 0.2s ease, box-shadow 0.2s ease;
    }
    .projects-search-input:focus {
        border-color: var(--primary);
        box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.12);
    }
    .projects-filter-select {
        padding: 8px 12px;
        border-radius: 10px;
        border: 1px solid var(--border-subtle);
        background: rgba(255, 255, 255, 0.9);
        color: var(--text-heading);
        font-size: 0.85rem;
        outline: none;
    }
    .project-card-enhanced {
        transition: transform 0.2s ease, box-shadow 0.2s ease;
        border-top: 3px solid var(--primary);
    }
    .project-card-enhanced:hover {
        transform: translateY(-2px);
        box-shadow: 0 14px 28px -10px rgba(15, 23, 42, 0.10);
    }
    .project-abstract-box {
        font-size: 0.88rem;
        color: var(--text-body);
        line-height: 1.6;
        margin-bottom: 16px;
        background: rgba(240, 246, 255, 0.75);
        padding: 14px 18px;
        border-radius: 10px;
        border: 1px solid var(--border-subtle);
    }
    .member-chip {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        background: rgba(255, 255, 255, 0.85);
        border: 1px solid var(--border-subtle);
        border-radius: 10px;
        padding: 6px 12px;
        font-size: 0.8rem;
    }
    .member-avatar {
        width: 24px;
        height: 24px;
        border-radius: 50%;
        background: linear-gradient(135deg, var(--primary), var(--primary-light));
        color: #ffffff;
        font-weight: 700;
        font-size: 0.7rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
</style>

<div class="nexus-card" style="margin-bottom: 24px;">
    <div class="projects-toolbar">
        <div>
            <h3 style="margin:0;">Active Project Mentorships <span class="badge badge-info" style="margin-left:6px;"><?= count($projects) ?></span></h3>
            <p style="font-size:0.85rem;color:var(--text-muted);margin-top:4px;margin-bottom:0;">
                Review student deliverables, configure project milestones, and supervise academic progress.
            </p>
        </div>
        <div class="projects-filter-group">
            <input type="text" id="projectSearchInput" class="projects-search-input" placeholder="Search title, code, team, or domain...">
            <select id="projectHealthFilter" class="projects-filter-select">
                <option value="all">All Health Statuses</option>
                <option value="On Track">On Track</option>
                <option value="At Risk">At Risk</option>
                <option value="Delayed">Delayed</option>
            </select>
        </div>
    </div>
</div>

<div style="display:flex; flex-direction:column; gap:20px;">
    <?php if (empty($projects)): ?>
        <div class="nexus-card" style="text-align:center;padding:40px;color:var(--text-muted);">
            No projects currently allocated to your supervision portfolio.
        </div>
    <?php else: ?>
        <?php foreach ($projects as $pr): ?>
            <?php 
                $health = Functions::calculateProjectHealth((int)$pr['id']); 
                // Fetch team members
                $stmtM = $pdo->prepare("
                    SELECT u.full_name, u.email, tm.role_in_team, sp.roll_number
                    FROM team_members tm
                    JOIN users u ON tm.student_id = u.id
                    LEFT JOIN student_profiles sp ON u.id = sp.user_id
                    WHERE tm.team_id = :tid
                    ORDER BY 
                        CASE WHEN tm.role_in_team = 'leader' THEN 0 ELSE 1 END ASC,
                        u.full_name ASC
                ");
                $stmtM->execute([':tid' => $pr['team_id']]);
                $members = $stmtM->fetchAll();
            ?>
            <div class="nexus-card project-card-enhanced"
                 data-search="<?= htmlspecialchars(strtolower($pr['title'] . ' ' . $pr['project_code'] . ' ' . $pr['team_name'] . ' ' . ($pr['domain'] ?? ''))) ?>"
                 data-health="<?= htmlspecialchars($health['status']) ?>">
                <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:12px; flex-wrap:wrap; gap:12px;">
                    <div>
                        <div style="display:flex; align-items:center; gap:8px; margin-bottom:8px; flex-wrap:wrap;">
                            <span class="badge badge-info" style="font-size:0.78rem;"><?= htmlspecialchars($pr['project_code']) ?></span>
                            <span class="badge <?= $health['badge'] ?>"><?= $health['status'] ?></span>
                            <span class="badge badge-secondary"><?= ucfirst(str_replace('_', ' ', $pr['allocation_type'])) ?></span>
                            <span class="badge badge-secondary" style="background:rgba(2,132,199,0.08);color:var(--primary);"><?= (int)$pr['document_count'] ?> Docs</span>
                            <?php
                                $fss = $pr['final_submission_status'] ?? 'not_submitted';
                                $fssBadge = $fss === 'accepted' ? 'badge-success' : ($fss === 'submitted' ? 'badge-warning' : ($fss === 'rejected' ? 'badge-danger' : 'badge-secondary'));
                            ?>
                            <span class="badge <?= $fssBadge ?>">Final Defense: <?= ucfirst(str_replace('_', ' ', $fss)) ?></span>
                        </div>
                        <h3 style="font-size:1.2rem; color:var(--text-heading); font-weight:800; margin:0;"><?= htmlspecialchars($pr['title']) ?></h3>
                        <div style="font-size:0.84rem; color:var(--text-muted); margin-top:4px;">
                            Domain: <strong style="color:var(--text-sub);"><?= htmlspecialchars($pr['domain'] ?? 'General') ?></strong> &bull; Team: <strong style="color:var(--text-heading);"><?= htmlspecialchars($pr['team_name']) ?></strong>
                        </div>
                    </div>

                    <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                        <a href="milestones.php?project_id=<?= $pr['id'] ?>" class="btn btn-primary btn-sm">Milestones (<?= $pr['milestone_count'] ?>)</a>
                        <a href="feedback.php?project_id=<?= $pr['id'] ?>" class="btn btn-secondary btn-sm">Provide Feedback</a>
                        <a href="meetings.php?project_id=<?= $pr['id'] ?>" class="btn btn-secondary btn-sm">Log Meeting</a>
                        <a href="documents.php?project_id=<?= $pr['id'] ?>" class="btn btn-secondary btn-sm">Verify Docs</a>
                        <?php if (($pr['final_submission_status'] ?? '') === 'submitted'): ?>
                            <form method="POST" action="projects.php" style="display:inline-flex; gap:6px; margin:0;">
                                <?= Csrf::input() ?>
                                <input type="hidden" name="project_id" value="<?= (int)$pr['id'] ?>">
                                <button type="submit" name="final_defense_action" value="accept" class="btn btn-success btn-sm" onclick="return confirm('Accept final defense and mark this project as Completed?');">Accept Final Defense</button>
                                <button type="submit" name="final_defense_action" value="reject" class="btn btn-danger btn-sm" onclick="return confirm('Reject final defense submission?');">Reject</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <p class="project-abstract-box">
                    <?= nl2br(htmlspecialchars($pr['abstract'])) ?>
                </p>

                <div>
                    <h5 style="font-size:0.74rem; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.06em; margin-bottom:10px; font-weight:700;">Student Team Members (<?= count($members) ?>)</h5>
                    <div style="display:flex; gap:10px; flex-wrap:wrap;">
                        <?php foreach ($members as $m): ?>
                            <?php $initial = strtoupper(substr(trim($m['full_name']), 0, 1)); ?>
                            <div class="member-chip">
                                <span class="member-avatar"><?= htmlspecialchars($initial) ?></span>
                                <strong style="color:var(--text-heading);"><?= htmlspecialchars($m['full_name']) ?></strong>
                                <span style="color:var(--text-muted);">(<?= htmlspecialchars($m['roll_number'] ?? 'N/A') ?>)</span>
                                <?php if ($m['role_in_team'] === 'leader'): ?>
                                    <span class="badge badge-warning" style="margin-left:2px; font-size:0.65rem;">Leader</span>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<script>
(function() {
    const searchInput = document.getElementById('projectSearchInput');
    const healthFilter = document.getElementById('projectHealthFilter');
    const cards = document.querySelectorAll('.project-card-enhanced');

    function filterProjects() {
        const query = (searchInput ? searchInput.value.trim().toLowerCase() : '');
        const health = (healthFilter ? healthFilter.value : 'all');

        cards.forEach(card => {
            const matchesSearch = !query || (card.dataset.search || '').includes(query);
            const matchesHealth = health === 'all' || card.dataset.health === health;
            card.style.display = (matchesSearch && matchesHealth) ? '' : 'none';
        });
    }

    if (searchInput) searchInput.addEventListener('input', filterProjects);
    if (healthFilter) healthFilter.addEventListener('change', filterProjects);
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
