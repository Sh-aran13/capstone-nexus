<?php
/**
 * Capstone Nexus - Evaluation Scoring Portal (evaluator/evaluation.php)
 * Module 9: Rubric-based scoring, marks boundary validation against configured max marks,
 * feedback on strengths/weaknesses, and evaluation submission.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Hero with project context + collapsible abstract
 * - Rubric criteria as numbered cards with - / + steppers (0.5 step), per-criterion bar,
 *   live out-of-range feedback, and remarks
 * - Sticky bottom score bar (live total / max + Submit) on phones
 * - In-app confirm sheet instead of native confirm()
 * - Inputs keep their values when server-side validation fails (no redirect on error)
 * - 16px inputs (no zoom-on-focus), 48-56px touch targets, safe-area aware
 */

declare(strict_types=1);

$pageTitle = 'Rubric Evaluation & Scoring';
require_once __DIR__ . '/../includes/auth.php';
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
$error = $_SESSION['flash_error'] ?? null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

$assignment = null;
$rubrics = [];
$existingEval = null;
$existingScores = [];
$repopulate = false; // true when a failed POST should keep what the evaluator typed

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
            }

            if ($success !== null) {
                // Post/Redirect/Get after a successful save
                $_SESSION['flash_success'] = $success;
                header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
                exit;
            }

            // Validation failed: re-render with the evaluator's typed values instead of redirecting
            $repopulate = true;
        }
    }

} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Evaluation page error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
    $repopulate = ($_SERVER['REQUEST_METHOD'] === 'POST');
}
require_once __DIR__ . '/../includes/header.php';

// ---- View helpers ----
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$fmt = static function ($n): string {
    $f = (float)$n;
    return floor($f) === $f ? (string)(int)$f : rtrim(rtrim(number_format($f, 2, '.', ''), '0'), '.');
};

$maxTotal = $assignment ? (float)$assignment['max_total_marks'] : 0.0;
$isUpdate = (bool)$existingEval;
$existingPct = ($existingEval && $maxTotal > 0) ? (int)round(min(100, ((float)$existingEval['total_score'] / $maxTotal) * 100)) : 0;

$postedMarks = $repopulate ? (array)($_POST['marks'] ?? []) : [];
$postedRemarks = $repopulate ? (array)($_POST['remarks'] ?? []) : [];
$valText = static function (string $field, $fallback) use ($repopulate): string {
    return $repopulate ? (string)($_POST[$field] ?? '') : (string)($fallback ?? '');
};
$abstract = $assignment ? trim((string)($assignment['abstract'] ?? '')) : '';
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f0f9ff">

<style>
    /* Rubric Scoring: Light Glass, Mobile-first (scoped under .sv-page) */
    .sv-page {
        --sv-glass: rgba(255, 255, 255, 0.88);
        --sv-border: rgba(255, 255, 255, 0.95);
        --sv-line: rgba(186, 230, 253, 0.75);
        --sv-heading: #0f172a;
        --sv-body: #475569;
        --sv-muted: #64748b;
        --sv-primary: #EA580C;
        --sv-primary-dark: #C2410C;
        --sv-sky: #38bdf8;
        --sv-indigo: #6366f1;
        --sv-emerald: #059669;
        --sv-amber: #d97706;
        --sv-rose: #e11d48;
        --sv-shadow: 0 20px 45px -12px rgba(14, 165, 233, 0.14), 0 0 0 1px rgba(255, 255, 255, 0.95);
        --sv-shadow-sm: 0 4px 16px -2px rgba(14, 165, 233, 0.1);

        max-width: 1000px;
        width: 100%;
        margin: 0 auto;
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Roboto', sans-serif;
        color: var(--sv-body);
        padding-bottom: calc(2.5rem + env(safe-area-inset-bottom, 0px));
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }
    .sv-page, .sv-page *, .sv-page *::before, .sv-page *::after,
    .sv-sheet-backdrop, .sv-sheet-backdrop *, .sv-sheet-backdrop *::before, .sv-sheet-backdrop *::after { box-sizing: border-box; }
    .sv-page button, .sv-page a, .sv-page summary, .sv-page input, .sv-page textarea { touch-action: manipulation; }

    /* Alerts */
    .sv-alert {
        display: flex; align-items: flex-start; gap: 12px; margin-bottom: 18px; padding: 14px 16px;
        border-radius: 16px; background: var(--sv-glass); border: 1px solid var(--sv-border);
        box-shadow: var(--sv-shadow-sm); font-size: 0.92rem; font-weight: 600; line-height: 1.45;
    }
    .sv-alert svg { flex-shrink: 0; margin-top: 1px; }
    .sv-alert.error { border-left: 5px solid var(--sv-rose); color: var(--sv-rose); }
    .sv-alert.success { border-left: 5px solid var(--sv-emerald); color: var(--sv-emerald); }

    /* Hero */
    .sv-hero {
        position: relative; overflow: hidden;
        background: var(--sv-glass); backdrop-filter: blur(26px); -webkit-backdrop-filter: blur(26px);
        border: 1px solid var(--sv-border); border-radius: 24px;
        padding: 26px 30px; box-shadow: var(--sv-shadow); margin-bottom: 18px;
    }
    .sv-hero::before, .sv-card::before {
        content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px;
        background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1);
    }
    .sv-hero-row { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 16px 20px; }
    .sv-hero-main { flex: 1 1 340px; min-width: 0; }
    .sv-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px; }
    .sv-chip {
        display: inline-flex; align-items: center; white-space: nowrap; line-height: 1; border-radius: 100px;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.72rem; font-weight: 700;
        letter-spacing: 0.05em; text-transform: uppercase; padding: 6px 11px;
    }
    .sv-chip.round { background: rgba(234, 88, 12, 0.1); color: var(--sv-primary); border: 1px solid rgba(234, 88, 12, 0.28); }
    .sv-chip.marks { background: rgba(99, 102, 241, 0.1); color: #4f46e5; border: 1px solid rgba(99, 102, 241, 0.28); }
    .sv-chip.state-new { background: rgba(217, 119, 6, 0.1); color: var(--sv-amber); border: 1px solid rgba(217, 119, 6, 0.28); }
    .sv-chip.state-done { background: rgba(5, 150, 105, 0.1); color: var(--sv-emerald); border: 1px solid rgba(5, 150, 105, 0.28); }
    .sv-title {
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.3rem, 5.4vw, 1.8rem); font-weight: 800; letter-spacing: -0.03em;
        line-height: 1.25; color: var(--sv-heading); margin: 0 0 6px;
    }
    .sv-meta { font-size: 0.86rem; color: var(--sv-muted); line-height: 1.55; }
    .sv-meta strong { color: var(--sv-heading); font-weight: 700; }
    .sv-meta .code { color: var(--sv-primary); }

    .sv-current {
        flex: 0 0 auto; min-width: 150px; text-align: right; padding: 14px 18px; border-radius: 18px;
        background: rgba(236, 253, 245, 0.9); border: 1px solid rgba(5, 150, 105, 0.3);
    }
    .sv-current-label { font-size: 0.7rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--sv-muted); }
    .sv-current-num { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.9rem; font-weight: 800; line-height: 1.1; color: var(--sv-emerald); }
    .sv-current-num small { font-size: 0.95rem; color: var(--sv-muted); font-weight: 600; }
    .sv-current-pct { font-size: 0.78rem; font-weight: 700; color: var(--sv-emerald); }

    /* Abstract */
    .sv-abs { margin-top: 16px; border: 1px solid var(--sv-line); border-radius: 16px; background: rgba(248, 250, 252, 0.85); overflow: hidden; }
    .sv-abs summary {
        list-style: none; cursor: pointer; display: flex; align-items: center; justify-content: space-between; gap: 12px;
        min-height: 48px; padding: 0 16px; user-select: none; -webkit-user-select: none;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.86rem; font-weight: 700; color: var(--sv-heading);
    }
    .sv-abs summary::-webkit-details-marker { display: none; }
    .sv-abs summary svg { flex-shrink: 0; color: var(--sv-muted); transition: transform 0.25s ease; }
    .sv-abs[open] summary svg { transform: rotate(180deg); }
    .sv-abs-body { padding: 14px 16px 16px; border-top: 1px dashed var(--sv-line); font-size: 0.9rem; line-height: 1.65; color: var(--sv-body); }
    .sv-abs-empty { color: var(--sv-muted); font-style: italic; }

    /* Cards */
    .sv-card {
        position: relative; overflow: hidden;
        background: var(--sv-glass); backdrop-filter: blur(24px); -webkit-backdrop-filter: blur(24px);
        border: 1px solid var(--sv-border); border-radius: 24px;
        padding: 26px 28px; box-shadow: var(--sv-shadow); margin-bottom: 18px;
    }
    .sv-card-head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px 14px; margin-bottom: 18px; }
    .sv-card-title {
        margin: 0; min-width: 0; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif);
        font-size: clamp(1.05rem, 4.6vw, 1.3rem); font-weight: 800; letter-spacing: -0.01em; color: var(--sv-heading);
    }
    .sv-card-sub { font-size: 0.8rem; font-weight: 600; color: var(--sv-muted); }

    /* Rubric criterion */
    .sv-crit-list { display: flex; flex-direction: column; gap: 16px; }
    .sv-crit {
        background: rgba(255, 255, 255, 0.85); border: 1px solid var(--sv-line); border-left: 5px solid var(--sv-sky);
        border-radius: 20px; padding: 18px 20px; box-shadow: var(--sv-shadow-sm);
        transition: border-color 0.2s ease, background 0.2s ease;
    }
    .sv-crit.filled { border-left-color: var(--sv-emerald); }
    .sv-crit.bad { border-left-color: var(--sv-rose); background: rgba(255, 241, 242, 0.6); }
    .sv-crit-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px 20px; flex-wrap: wrap; }
    .sv-crit-info { flex: 1 1 260px; min-width: 0; display: flex; gap: 14px; }
    .sv-crit-num {
        flex: 0 0 auto; width: 36px; height: 36px; border-radius: 12px; display: flex; align-items: center; justify-content: center;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.95rem; font-weight: 800; color: #fff;
        background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 4px 10px rgba(234, 88, 12, 0.3);
    }
    .sv-crit-name { font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1rem; font-weight: 800; color: var(--sv-heading); line-height: 1.3; margin: 0; }
    .sv-crit-desc { font-size: 0.85rem; line-height: 1.55; color: var(--sv-muted); margin: 4px 0 0; }

    .sv-score-box { flex: 0 0 auto; display: flex; flex-direction: column; align-items: flex-end; gap: 6px; }
    .sv-score-label { font-size: 0.74rem; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--sv-muted); }
    .sv-score-label b { color: var(--sv-primary); }
    .sv-stepper { display: flex; align-items: center; gap: 8px; }
    .sv-step-btn {
        flex: 0 0 auto; width: 48px; height: 48px; border-radius: 14px; cursor: pointer; border: 1px solid var(--sv-line);
        display: flex; align-items: center; justify-content: center; background: #fff; color: var(--sv-primary);
        font-size: 1.5rem; font-weight: 700; line-height: 1; user-select: none; -webkit-user-select: none;
        transition: background 0.15s ease, transform 0.15s ease;
    }
    .sv-step-btn:active { transform: scale(0.93); background: rgba(234, 88, 12, 0.12); }
    @media (hover: hover) { .sv-step-btn:hover { background: rgba(234, 88, 12, 0.08); } }
    .sv-mark-input {
        width: 92px; height: 48px; text-align: center; padding: 0 8px; border-radius: 14px;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.2rem; font-weight: 800; color: var(--sv-heading);
        background: rgba(248, 250, 252, 0.95); border: 1.5px solid rgba(186, 230, 253, 0.95);
        transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
        -moz-appearance: textfield;
    }
    .sv-mark-input::-webkit-outer-spin-button, .sv-mark-input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
    .sv-mark-input:focus { outline: none; background: #fff; border-color: var(--sv-primary); box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.16); }
    .sv-crit.bad .sv-mark-input { border-color: var(--sv-rose); background: #fff; box-shadow: 0 0 0 3px rgba(225, 29, 72, 0.14); }
    .sv-warn { display: none; font-size: 0.78rem; font-weight: 700; color: var(--sv-rose); }
    .sv-crit.bad .sv-warn { display: block; }

    .sv-crit-bar { height: 6px; border-radius: 100px; background: rgba(203, 213, 225, 0.5); overflow: hidden; margin: 14px 0 12px; }
    .sv-crit-bar-fill { height: 100%; width: 0; border-radius: 100px; background: linear-gradient(90deg, #38bdf8, #059669); transition: width 0.3s ease; }
    .sv-crit.bad .sv-crit-bar-fill { background: var(--sv-rose); }

    .sv-input, .sv-textarea {
        display: block; width: 100%; padding: 12px 14px; font-family: 'Inter', sans-serif; font-size: 16px; line-height: 1.5; color: var(--sv-heading);
        background: rgba(248, 250, 252, 0.95); border: 1px solid rgba(186, 230, 253, 0.95); border-radius: 14px;
        transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
    }
    .sv-input { min-height: 48px; }
    .sv-textarea { min-height: 120px; resize: vertical; }
    .sv-input:focus, .sv-textarea:focus { outline: none; background: #fff; border-color: var(--sv-primary); box-shadow: 0 0 0 3px rgba(234, 88, 12, 0.16); }

    .sv-overall { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px 20px; padding: 18px 20px; border-radius: 20px; background: rgba(255, 255, 255, 0.85); border: 1px solid var(--sv-line); border-left: 5px solid var(--sv-indigo); }
    .sv-overall h4 { margin: 0; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1rem; font-weight: 800; color: var(--sv-heading); }
    .sv-overall p { margin: 4px 0 0; font-size: 0.85rem; line-height: 1.5; color: var(--sv-muted); max-width: 440px; }

    /* Qualitative */
    .sv-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 16px 20px; }
    .sv-field { margin-bottom: 16px; min-width: 0; }
    .sv-label { display: block; margin-bottom: 8px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.86rem; font-weight: 700; color: var(--sv-heading); }
    .sv-label .tag { margin-left: 6px; font-size: 0.7rem; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase; }
    .sv-label .tag.s { color: var(--sv-emerald); }
    .sv-label .tag.w { color: var(--sv-amber); }

    /* Score / submit bar */
    .sv-bar {
        display: flex; align-items: center; justify-content: space-between; gap: 16px;
        padding: 16px 20px; border-radius: 22px;
        background: var(--sv-glass); border: 1px solid var(--sv-border); box-shadow: var(--sv-shadow);
    }
    .sv-bar-total { flex: 1 1 auto; min-width: 0; }
    .sv-bar-label { display: block; font-size: 0.7rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--sv-muted); }
    .sv-bar-num { display: block; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.5rem; font-weight: 800; line-height: 1.15; color: var(--sv-heading); }
    .sv-bar-num small { font-size: 0.9rem; font-weight: 600; color: var(--sv-muted); }
    .sv-bar-track { height: 7px; border-radius: 100px; background: rgba(203, 213, 225, 0.55); overflow: hidden; margin-top: 8px; max-width: 360px; }
    .sv-bar-fill { height: 100%; width: 0; border-radius: 100px; background: linear-gradient(90deg, #38bdf8, #EA580C 60%, #059669); transition: width 0.3s ease; }
    .sv-submit {
        flex: 0 0 auto; display: inline-flex; align-items: center; justify-content: center; gap: 10px;
        min-height: 54px; padding: 0 28px; border-radius: 16px; border: 1px solid rgba(255, 255, 255, 0.3); cursor: pointer;
        font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1rem; font-weight: 700; color: #fff;
        background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 8px 22px rgba(234, 88, 12, 0.4);
        transition: transform 0.2s ease, box-shadow 0.2s ease; user-select: none; -webkit-user-select: none;
    }
    .sv-submit:active { transform: scale(0.97); }
    @media (hover: hover) { .sv-submit:hover { transform: translateY(-2px); box-shadow: 0 12px 28px rgba(234, 88, 12, 0.5); } }
    .sv-submit .short { display: none; }
    .sv-submit:focus-visible, .sv-step-btn:focus-visible, .sv-abs summary:focus-visible, .sv-sheet-btn:focus-visible { outline: 3px solid rgba(56, 189, 248, 0.65); outline-offset: 2px; }

    /* Empty / not found */
    .sv-empty {
        text-align: center; padding: 48px 20px; border-radius: 24px; background: var(--sv-glass);
        border: 1px solid var(--sv-border); box-shadow: var(--sv-shadow); color: var(--sv-muted); font-size: 0.92rem; line-height: 1.55;
    }
    .sv-empty-icon { width: 64px; height: 64px; border-radius: 50%; margin: 0 auto 14px; color: var(--sv-rose); display: flex; align-items: center; justify-content: center; background: rgba(225, 29, 72, 0.08); border: 1px solid rgba(225, 29, 72, 0.22); }
    .sv-empty strong { display: block; color: var(--sv-heading); font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.1rem; margin-bottom: 4px; }
    .sv-back { display: inline-flex; align-items: center; justify-content: center; min-height: 46px; margin-top: 18px; padding: 0 22px; border-radius: 14px; text-decoration: none; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-weight: 700; font-size: 0.9rem; color: var(--sv-primary); background: rgba(234, 88, 12, 0.08); border: 1px solid rgba(234, 88, 12, 0.28); }

    /* Confirm sheet */
    .sv-sheet-backdrop {
        position: fixed; inset: 0; z-index: 1000; display: none; align-items: center; justify-content: center; padding: 16px;
        background: rgba(15, 23, 42, 0.5); backdrop-filter: blur(5px); -webkit-backdrop-filter: blur(5px);
        font-family: 'Inter', -apple-system, 'Roboto', sans-serif;
    }
    .sv-sheet-backdrop.open { display: flex; }
    .sv-sheet {
        width: 100%; max-width: 440px; max-height: calc(100dvh - 32px); overflow-y: auto; overscroll-behavior: contain;
        background: #fff; border: 1px solid rgba(186, 230, 253, 0.8); border-radius: 24px; padding: 26px 24px; text-align: center;
        box-shadow: 0 30px 70px rgba(15, 23, 42, 0.3); animation: svPop 0.24s cubic-bezier(0.16, 1, 0.3, 1);
    }
    @keyframes svPop { from { opacity: 0; transform: translateY(12px) scale(0.98); } to { opacity: 1; transform: none; } }
    @keyframes svSheetUp { from { transform: translateY(100%); } to { transform: none; } }
    .sv-sheet-icon { width: 60px; height: 60px; border-radius: 18px; margin: 0 auto 14px; display: flex; align-items: center; justify-content: center; background: rgba(234, 88, 12, 0.1); border: 1px solid rgba(234, 88, 12, 0.25); color: #EA580C; }
    .sv-sheet h3 { margin: 0 0 8px; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.2rem; font-weight: 800; color: #0f172a; }
    .sv-sheet p { margin: 0 0 6px; font-size: 0.92rem; line-height: 1.55; color: #475569; }
    .sv-sheet-score { margin: 10px 0 20px !important; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 1.5rem !important; font-weight: 800; color: #059669 !important; }
    .sv-sheet-score small { font-size: 0.95rem; font-weight: 600; color: #64748b; }
    .sv-sheet-actions { display: flex; gap: 10px; }
    .sv-sheet-btn { flex: 1; min-height: 50px; border-radius: 14px; cursor: pointer; border: 1px solid transparent; font-family: var(--font-app, 'Outfit', 'Inter', sans-serif); font-size: 0.95rem; font-weight: 700; }
    .sv-sheet-btn.ghost { background: #fff; color: #475569; border-color: rgba(148, 163, 184, 0.5); }
    .sv-sheet-btn.go { color: #fff; background: linear-gradient(135deg, #EA580C, #C2410C); box-shadow: 0 6px 18px rgba(234, 88, 12, 0.35); }
    body.sv-lock { overflow: hidden; }

    /* ============================================================
       Responsive
       ============================================================ */
    @media (max-width: 900px) {
        .sv-hero { padding: 22px 22px; }
        .sv-card { padding: 22px 20px; }
    }

    @media (max-width: 720px) {
        .sv-hero, .sv-card, .sv-bar { backdrop-filter: none; -webkit-backdrop-filter: none; background: rgba(255, 255, 255, 0.96); }
        .sv-hero { padding: 20px 16px; border-radius: 22px; margin-bottom: 14px; }
        .sv-current { width: 100%; text-align: left; display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 16px; }
        .sv-current-num { font-size: 1.6rem; }
        .sv-card { padding: 18px 14px; border-radius: 22px; margin-bottom: 14px; }

        .sv-crit { padding: 16px 14px; border-radius: 18px; }
        .sv-crit-top { flex-direction: column; gap: 14px; }
        .sv-crit-info { flex: 1 1 auto; width: 100%; }
        .sv-score-box { width: 100%; align-items: stretch; }
        .sv-score-label { text-align: left; }
        .sv-stepper { width: 100%; }
        .sv-step-btn { width: 56px; height: 56px; border-radius: 16px; font-size: 1.7rem; }
        .sv-mark-input { flex: 1 1 auto; width: auto; min-width: 0; height: 56px; font-size: 1.4rem; border-radius: 16px; }

        .sv-grid-2 { grid-template-columns: 1fr; gap: 0; }
        .sv-textarea { min-height: 130px; }
        .sv-overall { padding: 16px 14px; }
        .sv-overall .sv-score-box { width: 100%; }

        /* Sticky score bar in thumb reach */
        .sv-bar {
            position: sticky; bottom: 0; z-index: 8; gap: 12px;
            margin: 0 -2px; padding: 12px 14px calc(12px + env(safe-area-inset-bottom, 0px));
            border-radius: 22px 22px 0 0; border-bottom: none;
            box-shadow: 0 -10px 30px -8px rgba(15, 23, 42, 0.18);
        }
        .sv-bar-num { font-size: 1.3rem; }
        .sv-submit { min-height: 52px; padding: 0 20px; font-size: 0.95rem; }
        .sv-submit .long { display: none; }
        .sv-submit .short { display: inline; }

        .sv-sheet-backdrop { align-items: flex-end; padding: 0; }
        .sv-sheet { max-width: 100%; border-radius: 26px 26px 0 0; border-bottom: none; padding: 22px 18px calc(22px + env(safe-area-inset-bottom, 0px)); animation: svSheetUp 0.3s cubic-bezier(0.16, 1, 0.3, 1); }
        .sv-sheet::before { content: ''; display: block; width: 42px; height: 4px; border-radius: 4px; background: #cbd5e1; margin: -8px auto 14px; }
        .sv-sheet-actions { flex-direction: column-reverse; }
    }

    @media (max-width: 380px) {
        .sv-card { padding: 16px 12px; }
        .sv-crit-num { width: 32px; height: 32px; font-size: 0.85rem; }
        .sv-bar-label { font-size: 0.64rem; }
        .sv-submit { padding: 0 16px; }
    }

    @media (prefers-reduced-motion: reduce) {
        .sv-crit-bar-fill, .sv-bar-fill, .sv-sheet, .sv-submit, .sv-step-btn { transition: none; animation: none; }
    }
</style>

<div class="sv-page">

    <?php if ($error): ?>
        <div class="sv-alert error" role="alert" id="svAlert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <span><?= $e($error) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="sv-alert success" role="status" id="svAlert">
            <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M5 13l4 4L19 7"/></svg>
            <span><?= $e($success) ?></span>
        </div>
    <?php endif; ?>

    <?php if (!$assignment): ?>
        <div class="sv-empty">
            <div class="sv-empty-icon">
                <svg width="30" height="30" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
            </div>
            <strong>Assignment Not Available</strong>
            Review assignment not found or unauthorized access attempt.
            <div><a href="dashboard.php" class="sv-back">&larr; Back to Dashboard</a></div>
        </div>
    <?php else: ?>

        <!-- Hero -->
        <div class="sv-hero">
            <div class="sv-hero-row">
                <div class="sv-hero-main">
                    <div class="sv-chips">
                        <span class="sv-chip round"><?= $e($assignment['round_name']) ?></span>
                        <span class="sv-chip marks">Max <?= $e($fmt($assignment['max_total_marks'])) ?> marks</span>
                        <span class="sv-chip <?= $isUpdate ? 'state-done' : 'state-new' ?>"><?= $isUpdate ? 'Scored' : 'Not scored yet' ?></span>
                    </div>
                    <h1 class="sv-title"><?= $e($assignment['project_title']) ?></h1>
                    <div class="sv-meta">
                        Team: <strong><?= $e($assignment['team_name']) ?></strong> &bull; Code: <strong class="code"><?= $e($assignment['project_code']) ?></strong>
                    </div>
                </div>

                <?php if ($existingEval): ?>
                    <div class="sv-current">
                        <div>
                            <div class="sv-current-label">Current Score</div>
                            <div class="sv-current-pct"><?= $existingPct ?>%</div>
                        </div>
                        <div class="sv-current-num"><?= $e($fmt($existingEval['total_score'])) ?> <small>/ <?= $e($fmt($assignment['max_total_marks'])) ?></small></div>
                    </div>
                <?php endif; ?>
            </div>

            <details class="sv-abs">
                <summary>
                    <span>Project abstract</span>
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7"/></svg>
                </summary>
                <div class="sv-abs-body">
                    <?php if ($abstract !== ''): ?>
                        <?= nl2br($e($abstract)) ?>
                    <?php else: ?>
                        <span class="sv-abs-empty">No abstract provided for this project.</span>
                    <?php endif; ?>
                </div>
            </details>
        </div>

        <form method="POST" action="evaluation.php?assignment_id=<?= (int)$assignment['id'] ?>" id="svForm" novalidate>
            <?= Csrf::input() ?>

            <!-- Rubric -->
            <div class="sv-card">
                <div class="sv-card-head">
                    <h3 class="sv-card-title">Evaluation Rubric</h3>
                    <span class="sv-card-sub"><?= empty($rubrics) ? 'Overall score' : count($rubrics) . ' criteria' ?></span>
                </div>

                <?php if (empty($rubrics)): ?>
                    <?php
                        $overallDefault = $repopulate ? ($_POST['overall_marks'] ?? '') : ($existingEval['total_score'] ?? '');
                        if (!$repopulate && $overallDefault !== '') { $overallDefault = $fmt($overallDefault); }
                    ?>
                    <div class="sv-overall">
                        <div>
                            <h4>Overall Evaluation Score</h4>
                            <p>No individual rubric criteria are configured for this round. Enter the overall marks.</p>
                        </div>
                        <div class="sv-score-box sv-crit" style="border:none;background:none;box-shadow:none;padding:0;border-radius:0;" data-crit data-max="<?= $e($assignment['max_total_marks']) ?>">
                            <span class="sv-score-label">Awarded (Max <b><?= $e($fmt($assignment['max_total_marks'])) ?></b>)</span>
                            <div class="sv-stepper">
                                <button type="button" class="sv-step-btn" data-dir="-1" aria-label="Decrease score">&minus;</button>
                                <input id="overallMarksInput" type="number" inputmode="decimal" step="0.5" min="0" max="<?= $e($assignment['max_total_marks']) ?>" name="overall_marks" class="sv-mark-input js-rubric-mark" value="<?= $e($overallDefault) ?>" required aria-label="Overall marks">
                                <button type="button" class="sv-step-btn" data-dir="1" aria-label="Increase score">+</button>
                            </div>
                            <span class="sv-warn">Enter 0 &ndash; <?= $e($fmt($assignment['max_total_marks'])) ?></span>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="sv-crit-list">
                        <?php foreach ($rubrics as $index => $rub): ?>
                            <?php
                                $rid = (int)$rub['id'];
                                if ($repopulate) {
                                    $currentMark = (string)($postedMarks[$rid] ?? '');
                                    $currentRemark = (string)($postedRemarks[$rid] ?? '');
                                } else {
                                    $currentMark = isset($existingScores[$rid]) ? $fmt($existingScores[$rid]['awarded_marks']) : '';
                                    $currentRemark = (string)($existingScores[$rid]['remarks'] ?? '');
                                }
                            ?>
                            <div class="sv-crit" data-crit data-max="<?= $e($rub['max_marks']) ?>">
                                <div class="sv-crit-top">
                                    <div class="sv-crit-info">
                                        <span class="sv-crit-num"><?= $index + 1 ?></span>
                                        <div>
                                            <h4 class="sv-crit-name"><?= $e($rub['criterion_name']) ?></h4>
                                            <?php if (!empty($rub['description'])): ?>
                                                <p class="sv-crit-desc"><?= $e($rub['description']) ?></p>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <div class="sv-score-box">
                                        <label class="sv-score-label" for="mark_<?= $rid ?>">Awarded (Max <b><?= $e($fmt($rub['max_marks'])) ?></b>)</label>
                                        <div class="sv-stepper">
                                            <button type="button" class="sv-step-btn" data-dir="-1" aria-label="Decrease score for <?= $e($rub['criterion_name']) ?>">&minus;</button>
                                            <input type="number" inputmode="decimal" step="0.5" min="0" max="<?= $e($rub['max_marks']) ?>" id="mark_<?= $rid ?>" name="marks[<?= $rid ?>]" class="sv-mark-input js-rubric-mark" value="<?= $e($currentMark) ?>" required>
                                            <button type="button" class="sv-step-btn" data-dir="1" aria-label="Increase score for <?= $e($rub['criterion_name']) ?>">+</button>
                                        </div>
                                        <span class="sv-warn">Enter 0 &ndash; <?= $e($fmt($rub['max_marks'])) ?></span>
                                    </div>
                                </div>

                                <div class="sv-crit-bar"><div class="sv-crit-bar-fill"></div></div>

                                <input type="text" name="remarks[<?= $rid ?>]" class="sv-input" placeholder="Evaluator observations for this criterion..." value="<?= $e($currentRemark) ?>" aria-label="Remarks for <?= $e($rub['criterion_name']) ?>" autocomplete="off">
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Qualitative -->
            <div class="sv-card">
                <div class="sv-card-head">
                    <h3 class="sv-card-title">Jury Assessment &amp; Recommendations</h3>
                    <span class="sv-card-sub">Optional</span>
                </div>

                <div class="sv-grid-2">
                    <div class="sv-field">
                        <label class="sv-label" for="strengths">Key Project Strengths <span class="tag s">+</span></label>
                        <textarea id="strengths" name="strengths" class="sv-textarea" rows="4" placeholder="Methodological rigor, clear execution, strong demo..."><?= $e($valText('strengths', $existingEval['strengths'] ?? '')) ?></textarea>
                    </div>
                    <div class="sv-field">
                        <label class="sv-label" for="weaknesses">Areas for Technical Improvement <span class="tag w">!</span></label>
                        <textarea id="weaknesses" name="weaknesses" class="sv-textarea" rows="4" placeholder="Dataset limitations, insufficient edge-case testing..."><?= $e($valText('weaknesses', $existingEval['weaknesses'] ?? '')) ?></textarea>
                    </div>
                </div>

                <div class="sv-field" style="margin-bottom:0;">
                    <label class="sv-label" for="recommendations">Jury Recommendations for Final Thesis &amp; Defense</label>
                    <textarea id="recommendations" name="recommendations" class="sv-textarea" rows="4" placeholder="Recommended additions before final submission..."><?= $e($valText('recommendations', $existingEval['recommendations'] ?? '')) ?></textarea>
                </div>
            </div>

            <!-- Score & submit bar -->
            <div class="sv-bar">
                <div class="sv-bar-total">
                    <span class="sv-bar-label">Calculated Total &middot; <span id="svScored">0</span>/<span id="svCount">0</span> scored</span>
                    <span class="sv-bar-num"><span id="liveTotalScore"><?= $e($existingEval ? $fmt($existingEval['total_score']) : '0') ?></span> <small>/ <?= $e($fmt($assignment['max_total_marks'])) ?></small></span>
                    <div class="sv-bar-track"><div class="sv-bar-fill" id="svBarFill"></div></div>
                </div>
                <button type="submit" class="sv-submit">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <span class="long"><?= $isUpdate ? 'Update Evaluation Scorecard' : 'Submit Final Evaluation' ?></span>
                    <span class="short"><?= $isUpdate ? 'Update' : 'Submit' ?></span>
                </button>
            </div>
        </form>
    <?php endif; ?>
</div>

<?php if ($assignment): ?>
<!-- Confirm sheet (replaces native confirm()) -->
<div class="sv-sheet-backdrop" id="svConfirm" role="dialog" aria-modal="true" aria-labelledby="svConfirmTitle">
    <div class="sv-sheet">
        <div class="sv-sheet-icon" aria-hidden="true">
            <svg width="28" height="28" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
        </div>
        <h3 id="svConfirmTitle"><?= $isUpdate ? 'Update this scorecard?' : 'Submit this scorecard?' ?></h3>
        <p>The scores and remarks will be recorded for this project and the team will be notified.</p>
        <p class="sv-sheet-score"><span id="svConfirmTotal">0</span> <small>/ <?= $e($fmt($assignment['max_total_marks'])) ?></small></p>
        <div class="sv-sheet-actions">
            <button type="button" class="sv-sheet-btn ghost" id="svCancel">Review again</button>
            <button type="button" class="sv-sheet-btn go" id="svGo"><?= $isUpdate ? 'Yes, update' : 'Yes, submit' ?></button>
        </div>
    </div>
</div>

<script>
(function () {
    var form = document.getElementById('svForm');
    if (!form) return;

    var crits = Array.prototype.slice.call(form.querySelectorAll('[data-crit]'));
    var totalEl = document.getElementById('liveTotalScore');
    var barFill = document.getElementById('svBarFill');
    var scoredEl = document.getElementById('svScored');
    var countEl = document.getElementById('svCount');
    var maxTotal = <?= json_encode($maxTotal) ?>;
    var sheet = document.getElementById('svConfirm');
    var confirmed = false;

    function fmt(n) { return Number.isInteger(n) ? String(n) : String(Math.round(n * 100) / 100); }

    function update() {
        var sum = 0, scored = 0;
        crits.forEach(function (c) {
            var inp = c.querySelector('.js-rubric-mark');
            var max = parseFloat(c.getAttribute('data-max')) || 0;
            var v = parseFloat(inp.value);
            var has = inp.value !== '' && !isNaN(v);
            var bad = has && (v < 0 || v > max);
            c.classList.toggle('bad', bad);
            c.classList.toggle('filled', has && !bad);
            var fill = c.querySelector('.sv-crit-bar-fill');
            if (fill) fill.style.width = has && max > 0 ? Math.max(0, Math.min(100, (v / max) * 100)) + '%' : '0%';
            if (has) { sum += v; if (!bad) scored++; }
        });
        if (totalEl) totalEl.textContent = fmt(sum);
        if (scoredEl) scoredEl.textContent = scored;
        if (countEl) countEl.textContent = crits.length;
        if (barFill) barFill.style.width = maxTotal > 0 ? Math.max(0, Math.min(100, (sum / maxTotal) * 100)) + '%' : '0%';
        return sum;
    }

    crits.forEach(function (c) {
        var inp = c.querySelector('.js-rubric-mark');
        inp.addEventListener('input', update);
        c.querySelectorAll('.sv-step-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var dir = parseInt(btn.getAttribute('data-dir'), 10);
                var step = parseFloat(inp.step) || 0.5;
                var max = parseFloat(c.getAttribute('data-max')) || 0;
                var cur = parseFloat(inp.value);
                if (isNaN(cur)) cur = dir > 0 ? 0 - step : 0;
                var next = Math.min(max, Math.max(0, Math.round((cur + dir * step) * 100) / 100));
                inp.value = fmt(next);
                update();
            });
        });
    });
    update();

    function openSheet() {
        document.getElementById('svConfirmTotal').textContent = fmt(update());
        sheet.classList.add('open');
        document.body.classList.add('sv-lock');
        setTimeout(function () { var g = document.getElementById('svGo'); if (g) g.focus(); }, 60);
    }
    function closeSheet() { sheet.classList.remove('open'); document.body.classList.remove('sv-lock'); }

    form.addEventListener('submit', function (e) {
        if (confirmed) return;
        e.preventDefault();
        update();
        // Validate every score before showing the confirmation
        var firstBad = null;
        crits.forEach(function (c) {
            var inp = c.querySelector('.js-rubric-mark');
            var max = parseFloat(c.getAttribute('data-max')) || 0;
            var v = parseFloat(inp.value);
            var invalid = inp.value === '' || isNaN(v) || v < 0 || v > max;
            if (invalid) {
                c.classList.add('bad');
                if (!firstBad) firstBad = inp;
            }
        });
        if (firstBad) {
            firstBad.scrollIntoView({ behavior: 'smooth', block: 'center' });
            setTimeout(function () { firstBad.focus(); }, 350);
            return;
        }
        openSheet();
    });

    document.getElementById('svGo').addEventListener('click', function () {
        confirmed = true;
        closeSheet();
        form.submit();
    });
    document.getElementById('svCancel').addEventListener('click', closeSheet);
    sheet.addEventListener('click', function (e) { if (e.target === sheet) closeSheet(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeSheet(); });

    // Bring server-side messages into view on small screens
    var alertEl = document.getElementById('svAlert');
    if (alertEl) alertEl.scrollIntoView({ block: 'nearest' });
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>