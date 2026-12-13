<?php
/**
 * Capstone Nexus - Student Proposal Submission (student/proposal.php)
 * Module 4: Submit formal proposal, problem statement, methodology,
 * and track coordinator approval decisions & revision requests.
 *
 * Mobile-first responsive build (Android Chrome tuned):
 * - Fluid type, 16px form controls (no zoom-on-focus), 46-50px touch targets
 * - Stacked status banners with full-width actions on phones
 * - Light-theme alert colors, sticky submit bar on phones, safe-area aware
 */

declare(strict_types=1);

$pageTitle = 'Project Proposal';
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

Auth::requireRole('student');
require_once __DIR__ . '/../includes/header.php';

$studentId = Auth::id();
$error = null;
$success = null;
$team = null;
$project = null;
$proposal = null;

// Show confirmation after the post-submit redirect
if (($_GET['msg'] ?? '') === 'submitted') {
    $success = 'Proposal submitted for coordinator review.';
}

try {
    $pdo = Database::getConnection();

    // Fetch team
    $stmtTeam = $pdo->prepare("
        SELECT tm.team_id, tm.role_in_team, t.team_name, t.department_id, t.academic_cycle_id
        FROM team_members tm
        JOIN teams t ON tm.team_id = t.id
        WHERE tm.student_id = :sid
        LIMIT 1
    ");
    $stmtTeam->execute([':sid' => $studentId]);
    $team = $stmtTeam->fetch();

    if ($team) {
        // Fetch project and latest proposal
        $stmtPrj = $pdo->prepare("SELECT * FROM projects WHERE team_id = :tid LIMIT 1");
        $stmtPrj->execute([':tid' => $team['team_id']]);
        $project = $stmtPrj->fetch();

        if ($project) {
            $stmtProp = $pdo->prepare("SELECT * FROM proposals WHERE project_id = :pid ORDER BY version_number DESC LIMIT 1");
            $stmtProp->execute([':pid' => $project['id']]);
            $proposal = $stmtProp->fetch();
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        Csrf::enforce();

        if (!$team) {
            $error = 'You must create or join a team first.';
        } elseif ($team['role_in_team'] !== 'leader') {
            $error = 'Only the team leader is authorized to submit proposals.';
        } else {
            $title = trim((string)($_POST['title'] ?? ''));
            $domain = trim((string)($_POST['domain'] ?? ''));
            $problem = trim((string)($_POST['problem_statement'] ?? ''));
            $solution = trim((string)($_POST['proposed_solution'] ?? ''));
            $methodology = trim((string)($_POST['methodology'] ?? ''));
            $technologies = trim((string)($_POST['technologies'] ?? ''));

            $validator = new Validator($_POST);
            $validator->required('title')->required('problem_statement')->required('proposed_solution');

            if (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                $pdo->beginTransaction();

                if (!$project) {
                    // Create Project record first
                    $projectCode = 'PRJ-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(2)));
                    $stmtInsPrj = $pdo->prepare("
                        INSERT INTO projects (project_code, team_id, academic_cycle_id, department_id, title, abstract, domain, status)
                        VALUES (:code, :tid, :cycle_id, :dept_id, :title, :abstract, :domain, 'proposal_submitted')
                        RETURNING id
                    ");
                    $stmtInsPrj->execute([
                        ':code'     => $projectCode,
                        ':tid'      => $team['team_id'],
                        ':cycle_id' => $team['academic_cycle_id'],
                        ':dept_id'  => $team['department_id'],
                        ':title'    => $title,
                        ':abstract' => substr($problem, 0, 500),
                        ':domain'   => $domain ?: null,
                    ]);
                    $projectId = (int)$stmtInsPrj->fetchColumn();
                    $versionNumber = 1;
                } else {
                    $projectId = (int)$project['id'];
                    $versionNumber = $proposal ? ((int)$proposal['version_number'] + 1) : 1;

                    // Update project title and reset status to proposal_submitted
                    $stmtUpdPrj = $pdo->prepare("
                        UPDATE projects 
                        SET title = :title, domain = :domain, status = 'proposal_submitted', updated_at = CURRENT_TIMESTAMP
                        WHERE id = :pid
                    ");
                    $stmtUpdPrj->execute([':title' => $title, ':domain' => $domain ?: null, ':pid' => $projectId]);
                }

                // Insert proposal version
                $stmtInsProp = $pdo->prepare("
                    INSERT INTO proposals (project_id, version_number, title, problem_statement, proposed_solution, methodology, technologies, status)
                    VALUES (:pid, :ver, :title, :prob, :sol, :meth, :tech, 'pending')
                    RETURNING id
                ");
                $stmtInsProp->execute([
                    ':pid'   => $projectId,
                    ':ver'   => $versionNumber,
                    ':title' => $title,
                    ':prob'  => $problem,
                    ':sol'   => $solution,
                    ':meth'  => $methodology ?: null,
                    ':tech'  => $technologies ?: null
                ]);
                $proposalId = (int)$stmtInsProp->fetchColumn();

                Auth::logAudit('PROPOSAL_SUBMITTED', 'proposals', $proposalId, [
                    'version' => $versionNumber,
                    'title'   => $title
                ]);

                // Notify department coordinator (role_id = 2)
                $stmtCoords = $pdo->query("SELECT id FROM users WHERE role_id = 2 AND status = 'active'");
                while ($coordId = $stmtCoords->fetchColumn()) {
                    NotificationManager::notify(
                        (int)$coordId,
                        "New Capstone Proposal Submitted",
                        "Team '{$team['team_name']}' submitted proposal '{$title}' for review.",
                        'info',
                        'coordinator/proposals.php'
                    );
                }

                $pdo->commit();
                if (!headers_sent()) {
                    header("Location: proposal.php?msg=submitted");
                } else {
                    echo '<script>window.location.href = "proposal.php?msg=submitted";</script>';
                }
                exit;
            }
        }
    }

} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Proposal page error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
}

// Derived view state
$status = $proposal['status'] ?? null;
$isLeader = $team && $team['role_in_team'] === 'leader';
$canEdit = $isLeader && (!$proposal || in_array($status, ['pending', 'revision_requested', 'rejected'], true));

// On a failed POST, keep what the student typed instead of wiping the form
$val = static function (string $key, string $fallback = '') use ($error): string {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error !== null && isset($_POST[$key])) {
        return (string)$_POST[$key];
    }
    return $fallback;
};
?>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f0f9ff">

<style>
    /* Proposal page: Light Glass, Mobile-first */
    .proposal-wrap,
    .proposal-wrap *,
    .proposal-wrap *::before,
    .proposal-wrap *::after {
        box-sizing: border-box;
    }

    .proposal-wrap {
        max-width: 960px;
        width: 100%;
        margin: 0 auto;
        padding-bottom: calc(2.5rem + env(safe-area-inset-bottom, 0px));
        overflow-wrap: anywhere;
        -webkit-text-size-adjust: 100%;
        text-size-adjust: 100%;
        -webkit-tap-highlight-color: transparent;
    }

    .proposal-wrap button,
    .proposal-wrap a,
    .proposal-wrap input,
    .proposal-wrap textarea { touch-action: manipulation; }

    /* Alerts & status banners */
    .pr-banner {
        display: flex;
        align-items: flex-start;
        gap: 14px;
        margin-bottom: 20px;
        padding: 16px 20px;
        border-radius: 18px;
        background: var(--surface-glass, rgba(255,255,255,0.85));
        backdrop-filter: blur(20px);
        -webkit-backdrop-filter: blur(20px);
        border: 1px solid var(--border-glass, rgba(255,255,255,0.9));
        box-shadow: var(--shadow-subtle, 0 4px 16px -2px rgba(14,165,233,0.08));
        line-height: 1.5;
    }
    .pr-banner-icon { flex-shrink: 0; margin-top: 1px; }
    .pr-banner-body { flex: 1 1 auto; min-width: 0; }
    .pr-banner-title {
        font-family: var(--font-app);
        font-size: 1.02rem;
        font-weight: 800;
        margin: 0 0 4px;
    }
    .pr-banner-text { font-size: 0.9rem; color: var(--text-body, #475569); margin: 0; }
    .pr-banner-note { margin-top: 10px; font-size: 0.86rem; color: var(--text-muted, #64748b); }
    .pr-banner-note strong { color: var(--text-heading, #0f172a); }
    .pr-banner-action { flex: 0 0 auto; align-self: center; }

    .pr-error   { border-left: 5px solid var(--danger, #e11d48);  } .pr-error   .pr-banner-icon, .pr-error   .pr-banner-title, .pr-error   .pr-banner-text { color: var(--danger, #e11d48); }
    .pr-success { border-left: 5px solid var(--success, #059669); } .pr-success .pr-banner-icon, .pr-success .pr-banner-title, .pr-success .pr-banner-text { color: var(--success, #059669); }
    .pr-warning { border-left: 5px solid var(--warning, #d97706); } .pr-warning .pr-banner-icon, .pr-warning .pr-banner-title { color: var(--warning, #d97706); }
    .pr-info    { border-left: 5px solid var(--primary, #EA580C); } .pr-info    .pr-banner-icon, .pr-info    .pr-banner-title { color: var(--primary, #EA580C); }
    .pr-error .pr-banner-text, .pr-success .pr-banner-text { font-weight: 600; }

    .pr-action-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        min-height: 46px;
        white-space: nowrap;
    }

    /* Main form card */
    .proposal-card {
        background: var(--surface-glass, rgba(255,255,255,0.82));
        backdrop-filter: blur(24px);
        -webkit-backdrop-filter: blur(24px);
        border: 1px solid var(--border-glass, rgba(255,255,255,0.9));
        border-radius: var(--radius-lg, 24px);
        padding: 32px 36px;
        box-shadow: var(--shadow-card);
        position: relative;
        overflow: hidden;
    }
    .proposal-card::before {
        content: '';
        position: absolute;
        top: 0; left: 0; right: 0;
        height: 3px;
        background: linear-gradient(90deg, #EA580C, #38bdf8, #6366f1);
    }

    .proposal-head {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        flex-wrap: wrap;
        gap: 14px;
        margin-bottom: 26px;
        padding-bottom: 18px;
        border-bottom: 1px solid var(--border-subtle, rgba(186,230,253,0.65));
    }
    .proposal-head-text { flex: 1 1 300px; min-width: 0; }
    .proposal-head h3 {
        font-family: var(--font-app);
        font-size: clamp(1.15rem, 5vw, 1.45rem);
        font-weight: 800;
        color: var(--text-heading);
        letter-spacing: -0.02em;
        line-height: 1.25;
        margin: 0;
    }
    .proposal-head p {
        font-size: 0.88rem;
        color: var(--text-muted);
        line-height: 1.5;
        margin: 6px 0 0;
    }
    .proposal-head .badge { white-space: normal; text-align: center; }

    /* Form */
    .proposal-wrap .form-group { margin-bottom: 20px; }
    .proposal-wrap .form-group label {
        display: block;
        font-family: var(--font-app);
        font-size: 0.86rem;
        font-weight: 700;
        color: var(--text-heading);
        margin-bottom: 8px;
    }
    .proposal-wrap .form-group .hint {
        display: block;
        font-family: 'Inter', sans-serif;
        font-size: 0.76rem;
        font-weight: 500;
        color: var(--text-muted);
        margin-top: 2px;
    }
    .proposal-wrap .form-control {
        width: 100%;
        font-size: 16px; /* prevents Android zoom on focus */
        line-height: 1.5;
        min-height: 48px;
    }
    .proposal-wrap textarea.form-control {
        min-height: 130px;
        resize: vertical;
    }
    .proposal-wrap .form-control[readonly] {
        background: rgba(241, 245, 249, 0.8);
        color: var(--text-body);
        cursor: not-allowed;
    }

    .form-grid-2 {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 0 20px;
    }

    .form-actions { margin-top: 8px; }
    .btn-submit-proposal {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 10px;
        min-height: 50px;
        padding: 0 28px;
        font-size: 0.98rem;
    }
    .btn-submit-proposal:active { transform: scale(0.98); }
    .proposal-wrap .btn:focus-visible {
        outline: 3px solid rgba(56, 189, 248, 0.6);
        outline-offset: 2px;
    }

    .readonly-note {
        display: flex;
        align-items: flex-start;
        gap: 10px;
        margin-top: 4px;
        padding: 12px 16px;
        border-radius: 14px;
        background: rgba(240, 249, 255, 0.75);
        border: 1px solid var(--border-subtle);
        font-size: 0.86rem;
        line-height: 1.5;
        color: var(--text-body);
    }

    /* =============================================================
       Responsive breakpoints
       ============================================================= */

    @media (max-width: 900px) {
        .proposal-card { padding: 26px 24px; }
    }

    @media (max-width: 720px) {
        .proposal-wrap { padding-bottom: calc(1.5rem + env(safe-area-inset-bottom, 0px)); }

        .pr-banner {
            flex-wrap: wrap;
            padding: 14px 16px;
            border-radius: 16px;
            gap: 12px;
        }
        .pr-banner-body { flex: 1 1 calc(100% - 44px); }
        .pr-banner-action { flex: 1 1 100%; align-self: stretch; }
        .pr-action-btn { width: 100%; min-height: 50px; }

        /* Lighter blur = smoother scrolling on mid-range Android */
        .proposal-card {
            padding: 20px 16px;
            border-radius: 20px;
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
        }
        .proposal-head { margin-bottom: 20px; padding-bottom: 14px; }
        .proposal-head .badge { width: 100%; padding: 8px 12px; }

        .form-grid-2 { grid-template-columns: 1fr; }
        .proposal-wrap .form-group { margin-bottom: 18px; }
        .proposal-wrap textarea.form-control { min-height: 150px; }

        /* Sticky submit bar keeps the primary action in thumb reach */
        .form-actions {
            position: sticky;
            bottom: 0;
            z-index: 5;
            margin: 6px -16px -20px;
            padding: 12px 16px calc(12px + env(safe-area-inset-bottom, 0px));
            background: linear-gradient(to top, rgba(255,255,255,0.98) 70%, rgba(255,255,255,0));
            border-radius: 0 0 20px 20px;
        }
        .btn-submit-proposal { width: 100%; min-height: 52px; padding: 0 16px; }
    }

    @media (max-width: 400px) {
        .proposal-card { padding: 18px 14px; }
        .form-actions { margin: 6px -14px -18px; padding-left: 14px; padding-right: 14px; }
        .btn-submit-proposal { font-size: 0.92rem; }
    }

    @media (prefers-reduced-motion: reduce) {
        .btn-submit-proposal { transition: none; }
    }
</style>

<div class="proposal-wrap">
    <?php if ($error): ?>
        <div class="pr-banner pr-error" role="alert">
            <svg class="pr-banner-icon" width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <div class="pr-banner-body"><p class="pr-banner-text"><?= htmlspecialchars($error) ?></p></div>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="pr-banner pr-success" role="status">
            <svg class="pr-banner-icon" width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M5 13l4 4L19 7"/></svg>
            <div class="pr-banner-body"><p class="pr-banner-text"><?= htmlspecialchars($success) ?></p></div>
        </div>
    <?php endif; ?>

    <?php if (!$team): ?>
        <div class="pr-banner pr-info" role="status">
            <svg class="pr-banner-icon" width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <div class="pr-banner-body">
                <h3 class="pr-banner-title">Team Required</h3>
                <p class="pr-banner-text">Create or join a Capstone squad before submitting a proposal.</p>
            </div>
            <div class="pr-banner-action">
                <a href="team.php" class="btn btn-primary pr-action-btn">Go to Team Workspace &rarr;</a>
            </div>
        </div>
    <?php elseif (!$isLeader): ?>
        <div class="pr-banner pr-info" role="status">
            <svg class="pr-banner-icon" width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <div class="pr-banner-body">
                <h3 class="pr-banner-title">View Only</h3>
                <p class="pr-banner-text">Only your team leader can submit or revise the proposal. You can review the latest version below.</p>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($proposal && $status === 'approved'): ?>
        <div class="pr-banner pr-success">
            <svg class="pr-banner-icon" width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <div class="pr-banner-body">
                <h3 class="pr-banner-title">Proposal Approved</h3>
                <p class="pr-banner-text" style="font-weight:400;color:var(--text-body);">
                    Your capstone project proposal has been formally approved by the department coordinator.
                </p>
                <?php if (!empty($proposal['reviewer_comments'])): ?>
                    <div class="pr-banner-note">
                        <strong>Coordinator Comments:</strong> <?= nl2br(htmlspecialchars($proposal['reviewer_comments'])) ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="pr-banner-action">
                <a href="workspace.php" class="btn btn-primary pr-action-btn">Go to Project Workspace &rarr;</a>
            </div>
        </div>
    <?php elseif ($proposal && $status === 'revision_requested'): ?>
        <div class="pr-banner pr-warning">
            <svg class="pr-banner-icon" width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
            <div class="pr-banner-body">
                <h3 class="pr-banner-title">Revision Requested by Coordinator</h3>
                <p class="pr-banner-text">
                    <?= nl2br(htmlspecialchars($proposal['reviewer_comments'] ?? 'Please update the problem statement or methodology and resubmit.')) ?>
                </p>
            </div>
        </div>
    <?php elseif ($proposal && $status === 'rejected'): ?>
        <div class="pr-banner pr-error">
            <svg class="pr-banner-icon" width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <div class="pr-banner-body">
                <h3 class="pr-banner-title">Proposal Not Approved</h3>
                <p class="pr-banner-text" style="font-weight:400;">
                    <?= nl2br(htmlspecialchars($proposal['reviewer_comments'] ?? 'Please revise your proposal and submit a new version.')) ?>
                </p>
            </div>
        </div>
    <?php endif; ?>

    <div class="proposal-card">
        <div class="proposal-head">
            <div class="proposal-head-text">
                <h3>Capstone Project Proposal Submission</h3>
                <p>Define problem domain, research methodology, and anticipated software deliverables.</p>
            </div>
            <?php if ($proposal): ?>
                <span class="badge <?= $status === 'approved' ? 'badge-success' : ($status === 'revision_requested' ? 'badge-warning' : 'badge-info') ?>">
                    Status: <?= htmlspecialchars(ucfirst(str_replace('_', ' ', (string)$status))) ?> (v<?= (int)$proposal['version_number'] ?>)
                </span>
            <?php endif; ?>
        </div>

        <form method="POST" action="proposal.php">
            <?= Csrf::input() ?>

            <div class="form-group">
                <label for="title">Project Title *</label>
                <input type="text" id="title" name="title" class="form-control" placeholder="e.g. NeuralShield: Autonomous Deepfake Detection Framework" required maxlength="255" autocomplete="off" value="<?= htmlspecialchars($val('title', $proposal['title'] ?? '')) ?>" <?= !$canEdit ? 'readonly' : '' ?>>
            </div>

            <div class="form-group">
                <label for="domain">Domain / Specialization</label>
                <input type="text" id="domain" name="domain" class="form-control" placeholder="e.g. Artificial Intelligence &amp; Computer Vision" autocomplete="off" value="<?= htmlspecialchars($val('domain', $project['domain'] ?? '')) ?>" <?= !$canEdit ? 'readonly' : '' ?>>
            </div>

            <div class="form-group">
                <label for="problem_statement">Problem Statement &amp; Objectives *</label>
                <textarea id="problem_statement" name="problem_statement" class="form-control" rows="5" placeholder="Detailed background, research gap, and objectives..." required <?= !$canEdit ? 'readonly' : '' ?>><?= htmlspecialchars($val('problem_statement', $proposal['problem_statement'] ?? '')) ?></textarea>
            </div>

            <div class="form-group">
                <label for="proposed_solution">Proposed Solution &amp; Architecture *</label>
                <textarea id="proposed_solution" name="proposed_solution" class="form-control" rows="5" placeholder="Technical approach and system modules..." required <?= !$canEdit ? 'readonly' : '' ?>><?= htmlspecialchars($val('proposed_solution', $proposal['proposed_solution'] ?? '')) ?></textarea>
            </div>

            <div class="form-group">
                <label for="methodology">Methodology &amp; Implementation Phases</label>
                <textarea id="methodology" name="methodology" class="form-control" rows="4" placeholder="Dataset pipelines, training stages, evaluation metrics..." <?= !$canEdit ? 'readonly' : '' ?>><?= htmlspecialchars($val('methodology', $proposal['methodology'] ?? '')) ?></textarea>
            </div>

            <div class="form-group">
                <label for="technologies">Technologies / Tools <span class="hint">Separate with commas</span></label>
                <input type="text" id="technologies" name="technologies" class="form-control" placeholder="e.g. Python, PyTorch, PostgreSQL, Docker, FastAPI" autocomplete="off" value="<?= htmlspecialchars($val('technologies', $proposal['technologies'] ?? '')) ?>" <?= !$canEdit ? 'readonly' : '' ?>>
            </div>

            <?php if ($canEdit): ?>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary btn-submit-proposal">
                        <span><?= $proposal ? 'Submit Revised Proposal (v' . ((int)$proposal['version_number'] + 1) . ')' : 'Submit Proposal for Approval' ?></span>
                        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                    </button>
                </div>
            <?php elseif ($proposal): ?>
                <div class="readonly-note">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="flex-shrink:0;margin-top:2px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                    <span>This proposal is read-only<?= $status === 'approved' ? ' because it has been approved.' : '.' ?></span>
                </div>
            <?php endif; ?>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>