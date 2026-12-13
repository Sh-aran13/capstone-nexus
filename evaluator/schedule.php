<?php
/**
 * Capstone Nexus - Evaluator Schedule (evaluator/schedule.php)
 * Module 9: Review session schedule, venues, assigned project submissions.
 */

declare(strict_types=1);

$pageTitle = 'Assigned Review Schedule';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;

Auth::requireRole('evaluator');

$evaluatorId = Auth::id();
$assignments = [];

try {
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare("
        SELECT ra.*, rr.round_name, rr.max_total_marks,
               p.project_code, p.title as project_title, p.abstract,
               t.team_name,
               (SELECT total_score FROM evaluations WHERE review_assignment_id = ra.id) as score
        FROM review_assignments ra
        JOIN review_rounds rr ON ra.review_round_id = rr.id
        JOIN projects p ON ra.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        WHERE ra.evaluator_user_id = :eid
        ORDER BY ra.scheduled_datetime ASC NULLS LAST
    ");
    $stmt->execute([':eid' => $evaluatorId]);
    $assignments = $stmt->fetchAll();

} catch (\Throwable $e) {
    error_log("Evaluator schedule error: " . $e->getMessage());
}
?>

<div class="nexus-card" style="margin-bottom:24px;">
    <div class="card-header-flex">
        <div>
            <h3>Assigned Capstone Reviews & Oral Defenses (<?= count($assignments) ?>)</h3>
            <p style="font-size:0.85rem;color:var(--text-muted);margin-top:4px;">
                Review presentation schedules, project abstracts, and submit rubric-based evaluations.
            </p>
        </div>
    </div>
</div>

<div style="display:flex; flex-direction:column; gap:20px;">
    <?php if (empty($assignments)): ?>
        <div class="nexus-card" style="text-align:center;padding:40px;color:var(--text-muted);">
            No review assignments currently allocated to your profile.
        </div>
    <?php else: ?>
        <?php foreach ($assignments as $a): ?>
            <div class="nexus-card">
                <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:12px; flex-wrap:wrap; gap:12px;">
                    <div>
                        <div style="display:flex; align-items:center; gap:8px; margin-bottom:6px;">
                            <span class="badge badge-info"><?= htmlspecialchars($a['round_name']) ?></span>
                            <span class="badge <?= $a['status'] === 'completed' ? 'badge-success' : 'badge-warning' ?>"><?= ucfirst($a['status']) ?></span>
                            <span class="badge badge-secondary">Max: <?= $a['max_total_marks'] ?> marks</span>
                        </div>
                        <h4 style="font-size:1.15rem; color:#ffffff; font-weight:700;"><?= htmlspecialchars($a['project_title']) ?></h4>
                        <div style="font-size:0.82rem; color:var(--text-muted);">
                            Code: <strong style="color:var(--accent);"><?= htmlspecialchars($a['project_code']) ?></strong> &bull; Team: <?= htmlspecialchars($a['team_name']) ?>
                        </div>
                    </div>

                    <div style="text-align:right;">
                        <div style="font-size:0.85rem; color:#ffffff; font-weight:600;">
                            <?= $a['scheduled_datetime'] ? date('M d, Y h:i A', strtotime($a['scheduled_datetime'])) : 'Time TBD' ?>
                        </div>
                        <div style="font-size:0.75rem; color:var(--text-muted); margin-bottom:10px;">
                            Venue: <?= htmlspecialchars($a['venue'] ?? 'TBD') ?>
                        </div>
                        <a href="evaluation.php?assignment_id=<?= $a['id'] ?>" class="btn btn-primary btn-sm">
                            <?= $a['status'] === 'completed' ? 'View / Modify Score' : 'Open Rubric Scoring' ?>
                        </a>
                    </div>
                </div>

                <p style="font-size:0.88rem; color:var(--text-sub); line-height:1.5; background:#0b1120; padding:12px 16px; border-radius:6px; border:1px solid var(--border-color);">
                    <?= nl2br(htmlspecialchars($a['abstract'])) ?>
                </p>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
