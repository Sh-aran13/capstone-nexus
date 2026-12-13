<?php
/**
 * Capstone Nexus - Proposal Approval Workflow (coordinator/proposals.php)
 * Module 4: Review student proposals, approve, reject, or request revisions with comments,
 * and advance project to workspace lifecycle.
 */

declare(strict_types=1);

$pageTitle = 'Proposal Review & Approvals';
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

    // Handle Decision Submission
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        Csrf::enforce();

        $proposalId = (int)($_POST['proposal_id'] ?? 0);
        $decision = $_POST['decision'] ?? '';
        $comments = trim((string)($_POST['reviewer_comments'] ?? ''));

        if (!in_array($decision, ['approved', 'rejected', 'revision_requested'], true)) {
            $error = 'Invalid approval decision selected.';
        } else {
            $pdo->beginTransaction();

            // Fetch proposal and project info
            $stmtP = $pdo->prepare("SELECT project_id, title FROM proposals WHERE id = :id FOR UPDATE");
            $stmtP->execute([':id' => $proposalId]);
            $prop = $stmtP->fetch();

            if (!$prop) {
                $pdo->rollBack();
                $error = 'Proposal not found.';
            } else {
                $projectId = (int)$prop['project_id'];

                // Update proposal status
                $stmtUpd = $pdo->prepare("
                    UPDATE proposals 
                    SET status = :status, 
                        reviewed_by_user_id = :uid, 
                        reviewer_comments = :comments, 
                        reviewed_at = CURRENT_TIMESTAMP
                    WHERE id = :id
                ");
                $stmtUpd->execute([
                    ':status'   => $decision,
                    ':uid'      => Auth::id(),
                    ':comments' => $comments ?: null,
                    ':id'       => $proposalId
                ]);

                // Transition project status accordingly
                $newProjectStatus = match($decision) {
                    'approved'           => 'proposal_approved',
                    'rejected'           => 'proposal_rejected',
                    'revision_requested' => 'proposal_revision_requested'
                };

                $stmtPrj = $pdo->prepare("UPDATE projects SET status = :status, updated_at = CURRENT_TIMESTAMP WHERE id = :id");
                $stmtPrj->execute([':status' => $newProjectStatus, ':id' => $projectId]);

                // Create audit log
                Auth::logAudit('PROPOSAL_REVIEWED', 'proposals', $proposalId, [
                    'decision' => $decision,
                    'project_id' => $projectId
                ]);

                // Notify team students
                $notifType = $decision === 'approved' ? 'success' : ($decision === 'rejected' ? 'danger' : 'warning');
                $decisionMsg = match($decision) {
                    'approved'           => 'Your proposal has been officially approved! You can now proceed with your project workspace.',
                    'rejected'           => 'Your proposal was rejected by the coordinator. Reason: ' . ($comments ?: 'See proposal notes.'),
                    'revision_requested' => 'Revision requested on your proposal. Please update and resubmit.'
                };
                NotificationManager::notifyTeam($projectId, "Proposal " . ucfirst($decision), $decisionMsg, $notifType, 'student/proposal.php');

                $pdo->commit();
                $success = "Proposal decision recorded as: " . strtoupper($decision);
            }
        }
    
            if ($success !== null) { $_SESSION['flash_success'] = $success; }
            if ($error !== null) { $_SESSION['flash_error'] = $error; }
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
            exit;
        }

    // List proposals
    $statusFilter = trim((string)($_GET['status'] ?? ''));
    $selectedProposalId = (int)($_GET['proposal_id'] ?? 0);

    $sql = "
        SELECT pr.id, pr.project_id, pr.version_number, pr.title, pr.problem_statement,
               pr.proposed_solution, pr.methodology, pr.expected_outcomes, pr.technologies,
               pr.status, pr.reviewer_comments, pr.reviewed_at, pr.created_at,
               p.project_code, t.team_name, t.id as team_id,
               u.full_name as leader_name, u.email as leader_email
        FROM proposals pr
        JOIN projects p ON pr.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        JOIN users u ON t.created_by_student_id = u.id
        WHERE 1=1
    ";
    $params = [];
    if ($statusFilter !== '') {
        $sql .= " AND pr.status = :status";
        $params[':status'] = $statusFilter;
    }
    $sql .= " ORDER BY pr.created_at DESC";

    $stmtList = $pdo->prepare($sql);
    $stmtList->execute($params);
    $proposals = $stmtList->fetchAll();

    $activeProposal = null;
    if ($selectedProposalId > 0) {
        foreach ($proposals as $p) {
            if ($p['id'] === $selectedProposalId) {
                $activeProposal = $p;
                break;
            }
        }
    }
    if (!$activeProposal && !empty($proposals)) {
        $activeProposal = $proposals[0];
    }

} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Proposals page error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
    $proposals = [];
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

<div class="nexus-card" style="margin-bottom: 24px; padding: 14px 20px;">
    <form method="GET" action="proposals.php" style="display:flex; gap:14px; align-items:center;">
        <label style="font-size:0.85rem;color:var(--text-sub);margin:0;">Filter by Status:</label>
        <select name="status" class="form-control" style="max-width:200px;" onchange="this.form.submit()">
            <option value="">All Proposals</option>
            <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending Review</option>
            <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>Approved</option>
            <option value="revision_requested" <?= $statusFilter === 'revision_requested' ? 'selected' : '' ?>>Revision Requested</option>
            <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
        </select>
        <a href="proposals.php" class="btn btn-secondary btn-sm">Reset</a>
    </form>
</div>

<div class="nexus-grid-2">
    <!-- Proposals List -->
    <div class="nexus-card" style="max-height:850px; overflow-y:auto;">
        <div class="card-header-flex">
            <h3>Submissions (<?= count($proposals) ?>)</h3>
        </div>
        <div style="display:flex; flex-direction:column; gap:12px;">
            <?php if (empty($proposals)): ?>
                <div style="text-align:center;padding:40px;color:var(--text-muted);">No proposals found.</div>
            <?php else: ?>
                <?php foreach ($proposals as $prop): ?>
                    <?php 
                        $isSelected = $activeProposal && $activeProposal['id'] === $prop['id']; 
                        $badgeClass = match($prop['status']) {
                            'approved' => 'badge-success',
                            'rejected' => 'badge-danger',
                            'revision_requested' => 'badge-warning',
                            default => 'badge-info'
                        };
                    ?>
                    <div style="padding:16px; border-radius:8px; border:1px solid <?= $isSelected ? 'var(--accent)' : 'var(--border-color)' ?>; background: <?= $isSelected ? 'rgba(14, 165, 233, 0.08)' : 'rgba(255,255,255,0.02)' ?>; cursor:pointer;" onclick="window.location.href='proposals.php?proposal_id=<?= $prop['id'] ?><?= $statusFilter ? '&status=' . urlencode($statusFilter) : '' ?>'">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:6px;">
                            <h4 style="font-size:0.95rem; font-weight:700; color:#ffffff;"><?= htmlspecialchars($prop['title']) ?></h4>
                            <span class="badge <?= $badgeClass ?>"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $prop['status']))) ?></span>
                        </div>
                        <div style="font-size:0.8rem; color:var(--text-muted); margin-bottom:8px;">
                            Team: <strong style="color:var(--text-sub);"><?= htmlspecialchars($prop['team_name']) ?></strong> &bull; Version <?= $prop['version_number'] ?> &bull; <?= date('M d, Y', strtotime($prop['created_at'])) ?>
                        </div>
                        <div style="font-size:0.8rem; color:#94a3b8; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden;">
                            <?= htmlspecialchars($prop['problem_statement']) ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Active Proposal Details & Decision Form -->
    <div class="nexus-card">
        <?php if ($activeProposal): ?>
            <div class="card-header-flex">
                <div>
                    <h3 style="margin-bottom:4px;"><?= htmlspecialchars($activeProposal['title']) ?></h3>
                    <div style="font-size:0.8rem;color:var(--text-muted);">
                        Project Code: <strong style="color:var(--accent);"><?= htmlspecialchars($activeProposal['project_code']) ?></strong> | Team Leader: <?= htmlspecialchars($activeProposal['leader_name']) ?> (<?= htmlspecialchars($activeProposal['leader_email']) ?>)
                    </div>
                </div>
            </div>

            <div style="margin-bottom:20px;">
                <h5 style="color:var(--accent);font-size:0.85rem;text-transform:uppercase;margin-bottom:6px;">Problem Statement</h5>
                <p style="font-size:0.9rem;color:var(--text-sub);line-height:1.6;background:#0b1120;padding:12px;border-radius:6px;border:1px solid var(--border-color);">
                    <?= nl2br(htmlspecialchars($activeProposal['problem_statement'])) ?>
                </p>
            </div>

            <div style="margin-bottom:20px;">
                <h5 style="color:var(--accent);font-size:0.85rem;text-transform:uppercase;margin-bottom:6px;">Proposed Solution</h5>
                <p style="font-size:0.9rem;color:var(--text-sub);line-height:1.6;background:#0b1120;padding:12px;border-radius:6px;border:1px solid var(--border-color);">
                    <?= nl2br(htmlspecialchars($activeProposal['proposed_solution'])) ?>
                </p>
            </div>

            <?php if (!empty($activeProposal['technologies'])): ?>
            <div style="margin-bottom:20px;">
                <h5 style="color:var(--accent);font-size:0.85rem;text-transform:uppercase;margin-bottom:6px;">Technology Stack</h5>
                <p style="font-size:0.85rem;color:var(--text-muted);">
                    <?= htmlspecialchars($activeProposal['technologies']) ?>
                </p>
            </div>
            <?php endif; ?>

            <?php if ($activeProposal['status'] !== 'pending'): ?>
                <div style="background:rgba(255,255,255,0.03); border:1px solid var(--border-highlight); padding:16px; border-radius:8px; margin-bottom:20px;">
                    <h4 style="font-size:0.9rem; color:#ffffff; margin-bottom:6px;">Decision Already Recorded</h4>
                    <p style="font-size:0.85rem; color:var(--text-muted); margin-bottom:8px;">
                        Status: <strong><?= strtoupper(str_replace('_', ' ', $activeProposal['status'])) ?></strong> on <?= date('M d, Y', strtotime($activeProposal['reviewed_at'])) ?>
                    </p>
                    <?php if ($activeProposal['reviewer_comments']): ?>
                        <div style="font-size:0.85rem; color:var(--text-sub);">
                            <strong>Coordinator Feedback:</strong> <?= htmlspecialchars($activeProposal['reviewer_comments']) ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- Decision Form -->
            <form method="POST" action="proposals.php" style="background:#0b1120; border:1px solid var(--border-color); border-radius:8px; padding:20px;">
                <?= Csrf::input() ?>
                <input type="hidden" name="proposal_id" value="<?= $activeProposal['id'] ?>">
                
                <h4 style="font-size:0.95rem; color:#ffffff; margin-bottom:14px;">Record Coordinator Decision</h4>

                <div class="form-group">
                    <label>Coordinator Comments / Revision Notes</label>
                    <textarea name="reviewer_comments" class="form-control" placeholder="Provide constructive technical guidance, required modifications, or approval notes..."><?= htmlspecialchars($activeProposal['reviewer_comments'] ?? '') ?></textarea>
                </div>

                <div style="display:flex; gap:12px; flex-wrap:wrap;">
                    <button type="submit" name="decision" value="approved" class="btn btn-success" onclick="return confirm('Approve this proposal? This initializes the project workspace.');">
                        Approve Proposal
                    </button>
                    <button type="submit" name="decision" value="revision_requested" class="btn btn-secondary" style="border-color:var(--warning);color:var(--warning);" onclick="return confirm('Request revisions on this proposal?');">
                        Request Revision
                    </button>
                    <button type="submit" name="decision" value="rejected" class="btn btn-danger" onclick="return confirm('Reject this proposal?');">
                        Reject Proposal
                    </button>
                </div>
            </form>

        <?php else: ?>
            <div style="text-align:center;padding:50px;color:var(--text-muted);">
                Select a proposal from the left column to view details and record decisions.
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
