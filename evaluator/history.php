<?php
/**
 * Capstone Nexus - Evaluator Evaluation History (evaluator/history.php)
 * Module 9: Review historical evaluations, scores breakdown, and feedback comments.
 */

declare(strict_types=1);

$pageTitle = 'Evaluation History';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;

Auth::requireRole('evaluator');

$evaluatorId = Auth::id();
$history = [];

try {
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare("
        SELECT e.*, rr.round_name, rr.max_total_marks,
               p.project_code, p.title as project_title,
               t.team_name, ra.id as assignment_id
        FROM evaluations e
        JOIN review_assignments ra ON e.review_assignment_id = ra.id
        JOIN review_rounds rr ON ra.review_round_id = rr.id
        JOIN projects p ON ra.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        WHERE ra.evaluator_user_id = :eid
        ORDER BY e.submitted_at DESC
    ");
    $stmt->execute([':eid' => $evaluatorId]);
    $history = $stmt->fetchAll();

} catch (\Throwable $e) {
    error_log("Evaluator history error: " . $e->getMessage());
}
?>

<div class="nexus-card" style="margin-bottom:24px;">
    <div class="card-header-flex">
        <div>
            <h3>Submitted Evaluation Scorecards History (<?= count($history) ?>)</h3>
            <p style="font-size:0.85rem;color:var(--text-muted);margin-top:4px;">
                Review all past project scorecards and jury remarks submitted under your evaluator profile.
            </p>
        </div>
    </div>
</div>

<div class="nexus-card">
    <div class="nexus-table-wrapper">
        <table class="nexus-table">
            <thead>
                <tr>
                    <th>Review Round</th>
                    <th>Project & Team</th>
                    <th>Awarded Score</th>
                    <th>Submitted On</th>
                    <th>Jury Feedback Summary</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($history)): ?>
                    <tr><td colspan="6" style="text-align:center;padding:30px;color:var(--text-muted);">No evaluations submitted yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($history as $h): ?>
                        <tr>
                            <td style="font-weight:700;color:#ffffff;"><?= htmlspecialchars($h['round_name']) ?></td>
                            <td>
                                <div style="font-weight:600;"><?= htmlspecialchars($h['project_title']) ?></div>
                                <div style="font-size:0.75rem;color:var(--text-muted);"><?= htmlspecialchars($h['team_name']) ?> (<?= htmlspecialchars($h['project_code']) ?>)</div>
                            </td>
                            <td>
                                <strong style="color:var(--success);font-size:1.1rem;"><?= $h['total_score'] ?></strong> 
                                <span style="font-size:0.78rem;color:var(--text-muted);">/ <?= $h['max_total_marks'] ?></span>
                            </td>
                            <td><?= date('M d, Y h:i A', strtotime($h['submitted_at'])) ?></td>
                            <td>
                                <?php if ($h['strengths'] || $h['weaknesses']): ?>
                                    <div style="font-size:0.8rem;color:var(--text-sub);max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                                        <?= htmlspecialchars($h['strengths'] ?: $h['weaknesses']) ?>
                                    </div>
                                <?php else: ?>
                                    &mdash;
                                <?php endif; ?>
                            </td>
                            <td style="text-align:right;">
                                <a href="evaluation.php?assignment_id=<?= $h['assignment_id'] ?>" class="btn btn-secondary btn-sm" style="font-size:0.75rem;">View Scorecard</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
