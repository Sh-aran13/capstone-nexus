<?php
/**
 * Capstone Nexus - Evaluation Scoring Portal (evaluator/evaluation.php)
 * Module 9: Rubric-based scoring, marks boundary validation against configured max marks,
 * feedback on strengths/weaknesses, and immutable evaluation submission.
 */

declare(strict_types=1);

$pageTitle = 'Rubric Evaluation & Scoring';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Notifications\NotificationManager;

Auth::requireRole('evaluator');

$evaluatorId = Auth::id();
$assignmentId = (int)($_GET['assignment_id'] ?? 0);
$error = null;
$success = null;

$assignment = null;
$rubrics = [];
$existingEval = null;
$existingScores = [];

try {
    $pdo = Database::getConnection();

    // Verify assignment belongs to current evaluator
    $stmtAssign = $pdo->prepare("
        SELECT ra.*, rr.id as round_id, rr.round_name, rr.max_total_marks,
               p.id as project_id, p.project_code, p.title as project_title, p.abstract,
               t.team_name
        FROM review_assignments ra
        JOIN review_rounds rr ON ra.review_round_id = rr.id
        JOIN projects p ON ra.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        WHERE ra.id = :aid AND ra.evaluator_user_id = :eid
        LIMIT 1
    ");
    $stmtAssign->execute([':aid' => $assignmentId, ':eid' => $evaluatorId]);
    $assignment = $stmtAssign->fetch();

    if ($assignment) {
        // Fetch Rubrics
        $stmtR = $pdo->prepare("
            SELECT * FROM evaluation_rubrics 
            WHERE review_round_id = :rid 
            ORDER BY display_order ASC, id ASC
        ");
        $stmtR->execute([':rid' => $assignment['round_id']]);
        $rubrics = $stmtR->fetchAll();

        // Check for existing evaluation
        $stmtE = $pdo->prepare("SELECT * FROM evaluations WHERE review_assignment_id = :aid");
        $stmtE->execute([':aid' => $assignmentId]);
        $existingEval = $stmtE->fetch();

        if ($existingEval) {
            $stmtScores = $pdo->prepare("SELECT rubric_id, awarded_marks, remarks FROM evaluation_scores WHERE evaluation_id = :eid");
            $stmtScores->execute([':eid' => $existingEval['id']]);
            while ($row = $stmtScores->fetch()) {
                $existingScores[$row['rubric_id']] = $row;
            }
        }

        // Handle Scorecard Submission
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Csrf::enforce();

            $strengths = trim((string)($_POST['strengths'] ?? ''));
            $weaknesses = trim((string)($_POST['weaknesses'] ?? ''));
            $recommendations = trim((string)($_POST['recommendations'] ?? ''));
            $submittedMarks = $_POST['marks'] ?? []; // rubric_id => mark
            $submittedRemarks = $_POST['remarks'] ?? [];

            $totalScore = 0.0;
            $hasScoreError = false;

            if (empty($rubrics)) {
                $overallVal = $_POST['overall_marks'] ?? null;
                $maxTotal = (float)$assignment['max_total_marks'];
                if ($overallVal === null || !is_numeric($overallVal) || (float)$overallVal < 0 || (float)$overallVal > $maxTotal) {
                    $error = "Overall score must be between 0 and {$maxTotal}.";
                    $hasScoreError = true;
                } else {
                    $totalScore = (float)$overallVal;
                }
            } else {
                // Validate each rubric mark against maximum boundary
                foreach ($rubrics as $rub) {
                    $rid = (int)$rub['id'];
                    $val = $submittedMarks[$rid] ?? null;

                    if ($val === null || !is_numeric($val) || (float)$val < 0 || (float)$val > (float)$rub['max_marks']) {
                        $error = "Score for '{$rub['criterion_name']}' must be between 0 and {$rub['max_marks']}.";
                        $hasScoreError = true;
                        break;
                    }
                    $totalScore += (float)$val;
                }
            }

            if (!$hasScoreError) {
                $pdo->beginTransaction();

                if ($existingEval) {
                    $evalId = (int)$existingEval['id'];
                    $stmtUpdEval = $pdo->prepare("
                        UPDATE evaluations 
                        SET total_score = :total, strengths = :str, weaknesses = :weak, recommendations = :rec, submitted_at = CURRENT_TIMESTAMP
                        WHERE id = :id
                    ");
                    $stmtUpdEval->execute([
                        ':total' => $totalScore,
                        ':str'   => $strengths ?: null,
                        ':weak'  => $weaknesses ?: null,
                        ':rec'   => $recommendations ?: null,
                        ':id'    => $evalId
                    ]);

                    // Clear and re-insert rubric scores
                    $pdo->prepare("DELETE FROM evaluation_scores WHERE evaluation_id = :id")->execute([':id' => $evalId]);
                } else {
                    $stmtInsEval = $pdo->prepare("
                        INSERT INTO evaluations (review_assignment_id, total_score, strengths, weaknesses, recommendations, status)
                        VALUES (:aid, :total, :str, :weak, :rec, 'submitted')
                        RETURNING id
                    ");
                    $stmtInsEval->execute([
                        ':aid'   => $assignmentId,
                        ':total' => $totalScore,
                        ':str'   => $strengths ?: null,
                        ':weak'  => $weaknesses ?: null,
                        ':rec'   => $recommendations ?: null
                    ]);
                    $evalId = (int)$stmtInsEval->fetchColumn();
                }

                // Insert individual criteria scores
                $stmtInsScore = $pdo->prepare("
                    INSERT INTO evaluation_scores (evaluation_id, rubric_id, awarded_marks, remarks)
                    VALUES (:eid, :rid, :marks, :remarks)
                ");

                foreach ($rubrics as $rub) {
                    $rid = (int)$rub['id'];
                    $stmtInsScore->execute([
                        ':eid'     => $evalId,
                        ':rid'     => $rid,
                        ':marks'   => (float)$submittedMarks[$rid],
                        ':remarks' => trim((string)($submittedRemarks[$rid] ?? '')) ?: null
                    ]);
                }

                // Update assignment status
                $pdo->prepare("UPDATE review_assignments SET status = 'completed' WHERE id = :aid")->execute([':aid' => $assignmentId]);

                Auth::logAudit('EVALUATION_SUBMITTED', 'evaluations', $evalId, [
                    'assignment_id' => $assignmentId,
                    'total_score'   => $totalScore,
                    'project_id'    => $assignment['project_id']
                ]);

                // Notify coordinator & student team
                NotificationManager::notifyTeam(
                    (int)$assignment['project_id'],
                    "Review Evaluation Submitted",
                    "Evaluation scores have been submitted for round {$assignment['round_name']}.",
                    'info',
                    'student/workspace.php'
                );

                $pdo->commit();
                $success = "Evaluation scores submitted successfully! Total score awarded: {$totalScore} / {$assignment['max_total_marks']}";

                // Reload state
                $stmtE->execute([':aid' => $assignmentId]);
                $existingEval = $stmtE->fetch();
            }
        }
    }

} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Evaluation page error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
}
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

<?php if (!$assignment): ?>
    <div class="nexus-card" style="text-align:center;padding:40px;color:var(--text-muted);">
        Review assignment not found or unauthorized access attempt.
    </div>
<?php else: ?>

    <div class="nexus-card" style="margin-bottom:24px;">
        <div class="card-header-flex">
            <div>
                <span class="badge badge-info" style="margin-bottom:6px;"><?= htmlspecialchars($assignment['round_name']) ?></span>
                <h2><?= htmlspecialchars($assignment['project_title']) ?></h2>
                <div style="font-size:0.85rem;color:var(--text-muted);margin-top:4px;">
                    Team: <strong style="color:var(--text-sub);"><?= htmlspecialchars($assignment['team_name']) ?></strong> &bull; Code: <strong><?= htmlspecialchars($assignment['project_code']) ?></strong> &bull; Max Marks: <strong><?= $assignment['max_total_marks'] ?></strong>
                </div>
            </div>

            <?php if ($existingEval): ?>
                <div style="text-align:right;">
                    <div style="font-size:0.8rem;color:var(--text-muted);">Current Awarded Score</div>
                    <div style="font-size:1.8rem;font-weight:800;color:var(--success);">
                        <?= $existingEval['total_score'] ?> <span style="font-size:1rem;color:var(--text-muted);">/ <?= $assignment['max_total_marks'] ?></span>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <form method="POST" action="evaluation.php?assignment_id=<?= $assignment['id'] ?>">
        <?= Csrf::input() ?>

        <div class="nexus-card" style="margin-bottom:24px;">
            <div class="card-header-flex">
                <h3>Institutional Evaluation Rubric Criteria</h3>
            </div>

            <?php if (empty($rubrics)): ?>
                <div style="background:#0b1120; border-radius:8px; border:1px solid var(--border-color); padding:18px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                    <div>
                        <h4 style="font-size:1rem; color:#ffffff; font-weight:700;">Overall Evaluation Score</h4>
                        <p style="font-size:0.85rem; color:var(--text-muted); margin-top:4px;">No individual rubric criteria configured for this round. Enter the overall marks below.</p>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <label for="overallMarksInput" style="font-size:0.85rem; font-weight:600; color:var(--text-sub);">Awarded (Max: <?= $assignment['max_total_marks'] ?>):</label>
                        <input id="overallMarksInput" type="number" step="0.5" min="0" max="<?= $assignment['max_total_marks'] ?>" name="overall_marks" class="form-control js-rubric-mark" style="width:110px; font-weight:700; text-align:center; font-size:1rem;" value="<?= htmlspecialchars((string)($existingEval['total_score'] ?? '')) ?>" required>
                    </div>
                </div>
            <?php else: ?>
                <div style="display:flex; flex-direction:column; gap:20px;">
                    <?php foreach ($rubrics as $index => $rub): ?>
                        <?php 
                            $rid = $rub['id'];
                            $currentMark = $existingScores[$rid]['awarded_marks'] ?? '';
                            $currentRemark = $existingScores[$rid]['remarks'] ?? '';
                        ?>
                        <div style="background:#0b1120; border-radius:8px; border:1px solid var(--border-color); padding:18px;">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:12px; flex-wrap:wrap; gap:12px;">
                                <div>
                                    <h4 style="font-size:1rem; color:#ffffff; font-weight:700;">
                                        Criterion <?= $index + 1 ?>: <?= htmlspecialchars($rub['criterion_name']) ?>
                                    </h4>
                                    <?php if ($rub['description']): ?>
                                        <p style="font-size:0.85rem; color:var(--text-muted); margin-top:4px;">
                                            <?= htmlspecialchars($rub['description']) ?>
                                        </p>
                                    <?php endif; ?>
                                </div>

                                <div style="display:flex; align-items:center; gap:8px;">
                                    <label style="font-size:0.85rem; font-weight:600; color:var(--text-sub);">Awarded (Max: <?= $rub['max_marks'] ?>):</label>
                                    <input type="number" step="0.5" min="0" max="<?= $rub['max_marks'] ?>" name="marks[<?= $rid ?>]" class="form-control js-rubric-mark" style="width:100px; font-weight:700; text-align:center; font-size:1rem;" value="<?= htmlspecialchars((string)$currentMark) ?>" required>
                                </div>
                            </div>

                            <input type="text" name="remarks[<?= $rid ?>]" class="form-control" placeholder="Evaluator observations for this criterion..." value="<?= htmlspecialchars($currentRemark) ?>" style="font-size:0.85rem;">
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div style="margin-top:16px; padding:14px 18px; border-radius:8px; background:rgba(79,70,229,0.12); border:1px solid rgba(79,70,229,0.35); display:flex; justify-content:space-between; align-items:center;">
                <span style="font-size:0.9rem; font-weight:600; color:var(--text-sub);">Calculated Total Score</span>
                <span style="font-size:1.25rem; font-weight:800; color:#ffffff;">
                    <span id="liveTotalScore"><?= htmlspecialchars((string)($existingEval['total_score'] ?? '0')) ?></span>
                    <span style="font-size:0.95rem; color:var(--text-muted); font-weight:600;">/ <?= $assignment['max_total_marks'] ?></span>
                </span>
            </div>
        </div>
        <script>
        (function () {
            var inputs = document.querySelectorAll('.js-rubric-mark');
            var totalEl = document.getElementById('liveTotalScore');
            if (!inputs.length || !totalEl) return;
            function updateTotal() {
                var sum = 0;
                inputs.forEach(function (inp) {
                    var v = parseFloat(inp.value);
                    if (!isNaN(v)) sum += v;
                });
                totalEl.textContent = Number.isInteger(sum) ? String(sum) : sum.toFixed(1);
            }
            inputs.forEach(function (inp) { inp.addEventListener('input', updateTotal); });
            updateTotal();
        })();
        </script>

        <div class="nexus-card" style="margin-bottom:24px;">
            <div class="card-header-flex">
                <h3>Qualitative Jury Assessment & Recommendations</h3>
            </div>

            <div class="nexus-grid-2">
                <div class="form-group">
                    <label>Key Project Strengths</label>
                    <textarea name="strengths" class="form-control" rows="3" placeholder="Methodological rigor, clear execution, strong demo..."><?= htmlspecialchars($existingEval['strengths'] ?? '') ?></textarea>
                </div>
                <div class="form-group">
                    <label>Areas for Technical Improvement</label>
                    <textarea name="weaknesses" class="form-control" rows="3" placeholder="Dataset limitations, insufficient edge-case testing..."><?= htmlspecialchars($existingEval['weaknesses'] ?? '') ?></textarea>
                </div>
            </div>

            <div class="form-group">
                <label>Jury Recommendations for Final Thesis & Defense</label>
                <textarea name="recommendations" class="form-control" rows="3" placeholder="Recommended additions before final submission..."><?= htmlspecialchars($existingEval['recommendations'] ?? '') ?></textarea>
            </div>

            <button type="submit" class="btn btn-primary" style="font-size:1rem; padding:12px 28px;" onclick="return confirm('Submit formal scorecard for this project?');">
                <?= $existingEval ? 'Update Evaluation Scorecard' : 'Submit Final Evaluation' ?>
            </button>
        </div>
    </form>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
