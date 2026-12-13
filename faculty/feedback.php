<?php
/**
 * Capstone Nexus - Faculty Feedback (faculty/feedback.php)
 * Module 8: Provide structured, categorized feedback to student teams with critical alerts.
 */

declare(strict_types=1);

$pageTitle = 'Project Feedback & Reviews';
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

Auth::requireRole('faculty');

$guideId = Auth::id();
$error = $_SESSION['flash_error'] ?? null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

try {
    $pdo = Database::getConnection();

    $stmtP = $pdo->prepare("
        SELECT p.id, p.project_code, p.title, t.team_name
        FROM projects p
        JOIN teams t ON p.team_id = t.id
        JOIN guide_allocations ga ON p.id = ga.project_id
        WHERE ga.faculty_id = :fid AND ga.status = 'active'
        ORDER BY p.title ASC
    ");
    $stmtP->execute([':fid' => $guideId]);
    $myProjects = $stmtP->fetchAll();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        Csrf::enforce();
        $action = $_POST['action'] ?? '';

        if ($action === 'submit_feedback') {
            $projectId = (int)($_POST['project_id'] ?? 0);
            $type = $_POST['feedback_type'] ?? 'general';
            $content = trim((string)($_POST['content'] ?? ''));
            $isCritical = !empty($_POST['is_critical']);

            $validator = new Validator($_POST);
            $validator->required('content');

            if ($projectId <= 0) {
                $error = 'Please select a project.';
            } elseif (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                $stmtIns = $pdo->prepare("
                    INSERT INTO feedback (project_id, faculty_user_id, feedback_type, content, is_critical, created_at)
                    VALUES (:pid, :fid, :type, :content, :critical, :created_at)
                ");
                $stmtIns->execute([
                    ':pid'        => $projectId,
                    ':fid'        => $guideId,
                    ':type'       => $type,
                    ':content'    => $content,
                    ':critical'   => $isCritical ? 1 : 0,
                    ':created_at' => date('Y-m-d H:i:s')
                ]);

                NotificationManager::notifyTeam(
                    $projectId,
                    $isCritical ? "CRITICAL Guide Feedback Alert" : "New Feedback from Faculty Mentor",
                    "Guide Feedback ({$type}): " . substr($content, 0, 100) . '...',
                    $isCritical ? 'danger' : 'info',
                    'student/meetings.php'
                );

                $success = "Feedback successfully submitted and team notified.";
            }
        } elseif ($action === 'edit_feedback') {
            $feedbackId = (int)($_POST['feedback_id'] ?? 0);
            $type = $_POST['feedback_type'] ?? 'general';
            $content = trim((string)($_POST['content'] ?? ''));
            $isCritical = !empty($_POST['is_critical']);

            $validator = new Validator($_POST);
            $validator->required('content');

            if ($feedbackId <= 0) {
                $error = 'Invalid feedback selected.';
            } elseif (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                $stmtUpd = $pdo->prepare("
                    UPDATE feedback
                    SET feedback_type = :type,
                        content = :content,
                        is_critical = :critical
                    WHERE id = :id AND faculty_user_id = :fid
                ");
                $stmtUpd->execute([
                    ':type'     => $type,
                    ':content'  => $content,
                    ':critical' => $isCritical ? 1 : 0,
                    ':id'       => $feedbackId,
                    ':fid'      => $guideId
                ]);

                if ($stmtUpd->rowCount() > 0) {
                    $success = 'Feedback updated successfully.';
                } else {
                    $error = 'Feedback not found or you do not have permission to edit it.';
                }
            }
        } elseif ($action === 'delete_feedback') {
            $feedbackId = (int)($_POST['feedback_id'] ?? 0);

            if ($feedbackId <= 0) {
                $error = 'Invalid feedback selected.';
            } else {
                $stmtDel = $pdo->prepare("DELETE FROM feedback WHERE id = :id AND faculty_user_id = :fid");
                $stmtDel->execute([':id' => $feedbackId, ':fid' => $guideId]);

                if ($stmtDel->rowCount() > 0) {
                    $success = 'Feedback deleted permanently.';
                } else {
                    $error = 'Feedback not found or you do not have permission to delete it.';
                }
            }
        }
    
            if ($success !== null) { $_SESSION['flash_success'] = $success; }
            if ($error !== null) { $_SESSION['flash_error'] = $error; }
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
            exit;
        }

    // List recent feedback
    $stmtFeed = $pdo->prepare("
        SELECT f.*, p.title as project_title, t.team_name
        FROM feedback f
        JOIN projects p ON f.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        WHERE f.faculty_user_id = :fid
        ORDER BY f.created_at DESC
    ");
    $stmtFeed->execute([':fid' => $guideId]);
    $feedbackList = $stmtFeed->fetchAll();

} catch (\Throwable $e) {
    error_log("Faculty feedback error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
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

<div class="nexus-card" style="margin-bottom: 24px;">
    <div class="card-header-flex">
        <h3>Provide Mentor Feedback to Student Team</h3>
    </div>
    <form method="POST" action="feedback.php">
        <?= Csrf::input() ?>
        <input type="hidden" name="action" value="submit_feedback">

        <div class="nexus-grid-2" style="margin-bottom:0;">
            <div class="form-group">
                <label>Select Project / Team *</label>
                <select name="project_id" class="form-control" required>
                    <option value="">Select Project...</option>
                    <?php foreach ($myProjects as $pr): ?>
                        <option value="<?= $pr['id'] ?>"><?= htmlspecialchars($pr['team_name']) ?> &ndash; <?= htmlspecialchars($pr['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Feedback Category</label>
                <select name="feedback_type" class="form-control">
                    <option value="general">General Direction</option>
                    <option value="milestone">Milestone Deliverable</option>
                    <option value="code_review">Code Architecture & Quality</option>
                    <option value="report">Report / Thesis Documentation</option>
                    <option value="proposal">Scope & Methodology</option>
                </select>
            </div>
        </div>

        <div class="form-group">
            <label>Detailed Feedback & Actionable Recommendations *</label>
            <textarea name="content" class="form-control" placeholder="Specific technical guidance, code refactoring advice, or literature corrections..." required style="min-height:100px;"></textarea>
        </div>

        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px;">
            <label style="display:flex; align-items:center; gap:8px; cursor:pointer; color:#fca5a5; font-size:0.85rem; font-weight:600;">
                <input type="checkbox" name="is_critical" value="1" style="accent-color:var(--danger); width:18px; height:18px;">
                Mark as Critical Blocker / Immediate Action Needed
            </label>
            <button type="submit" class="btn btn-primary">Publish Feedback</button>
        </div>
    </form>
</div>

<style>
    .fb-actions-group {
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .fb-btn-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 32px;
        height: 32px;
        border-radius: 8px;
        cursor: pointer;
        transition: all 0.15s ease;
        padding: 0;
    }
    .fb-btn-edit {
        background: rgba(59, 130, 246, 0.14);
        border: 1px solid rgba(59, 130, 246, 0.38);
        color: #60a5fa;
    }
    .fb-btn-edit:hover {
        background: rgba(59, 130, 246, 0.28);
        border-color: #60a5fa;
        color: #ffffff;
    }
    .fb-btn-delete {
        background: rgba(239, 68, 68, 0.14);
        border: 1px solid rgba(239, 68, 68, 0.38);
        color: #f87171;
    }
    .fb-btn-delete:hover {
        background: rgba(239, 68, 68, 0.28);
        border-color: #f87171;
        color: #ffffff;
    }
    .nexus-modal-backdrop {
        position: fixed;
        inset: 0;
        background: rgba(24, 24, 27, 0.72);
        backdrop-filter: blur(4px);
        display: none;
        align-items: center;
        justify-content: center;
        z-index: 1000;
        padding: 16px;
    }
    .nexus-modal-backdrop.open {
        display: flex;
    }
    .nexus-modal-backdrop .nexus-modal {
        background: #FFFFFF;
        border: 1px solid var(--border-color);
        border-radius: 14px;
        width: 100%;
        max-width: 520px;
        padding: 24px;
        box-shadow: 0 24px 60px rgba(24, 24, 27, 0.25);
        text-align: left;
    }
    .nexus-modal-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 18px;
    }
    .nexus-modal-header h3 {
        margin: 0;
        font-size: 1.15rem;
        color: var(--charcoal-primary);
    }
    .nexus-modal-close {
        background: transparent;
        border: none;
        color: var(--text-secondary);
        font-size: 1.5rem;
        line-height: 1;
        cursor: pointer;
        padding: 4px;
    }
    .nexus-modal-footer {
        display: flex;
        justify-content: flex-end;
        gap: 10px;
        margin-top: 20px;
    }
</style>

<div class="nexus-card">
    <div class="card-header-flex">
        <h3>Past Feedback Logs (<?= count($feedbackList) ?>)</h3>
    </div>
    <div style="display:flex; flex-direction:column; gap:14px;">
        <?php if (empty($feedbackList)): ?>
            <div style="text-align:center;padding:24px;color:var(--text-muted);">No feedback logged yet.</div>
        <?php else: ?>
            <?php foreach ($feedbackList as $fb): ?>
                <div style="padding:16px; border-radius:10px; background:var(--card-bg); border:1px solid <?= $fb['is_critical'] ? 'rgba(220, 38, 38, 0.45)' : 'var(--border-color)' ?>;">
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:10px;">
                        <div>
                            <strong style="color:var(--charcoal-primary); font-size:0.98rem;"><?= htmlspecialchars($fb['team_name']) ?></strong>
                            <span style="font-size:0.8rem;color:var(--text-secondary);margin-left:8px;"><?= htmlspecialchars($fb['project_title']) ?></span>
                        </div>
                        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                            <?php if ($fb['is_critical']): ?>
                                <span class="badge badge-danger">Critical</span>
                            <?php endif; ?>
                            <span class="badge badge-secondary"><?= ucfirst(str_replace('_', ' ', $fb['feedback_type'])) ?></span>
                            <span style="font-size:0.78rem;color:var(--text-secondary);"><?= date('d-m-Y,h-i A', strtotime($fb['created_at'])) ?></span>

                            <div class="fb-actions-group">
                                <button type="button"
                                        class="fb-btn-icon fb-btn-edit"
                                        title="Edit Feedback"
                                        aria-label="Edit Feedback"
                                        onclick='openEditFeedbackModal(<?= json_encode([
                                            "id" => (int)$fb["id"],
                                            "feedback_type" => $fb["feedback_type"],
                                            "content" => $fb["content"],
                                            "is_critical" => (bool)$fb["is_critical"]
                                        ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                                        <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
                                    </svg>
                                </button>
                                <button type="button"
                                        class="fb-btn-icon fb-btn-delete"
                                        title="Delete Feedback"
                                        aria-label="Delete Feedback"
                                        onclick='openDeleteFeedbackModal(<?= (int)$fb["id"] ?>, <?= json_encode($fb["team_name"], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <polyline points="3 6 5 6 21 6"></polyline>
                                        <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                        <line x1="10" y1="11" x2="10" y2="17"></line>
                                        <line x1="14" y1="11" x2="14" y2="17"></line>
                                    </svg>
                                </button>
                            </div>
                        </div>
                    </div>
                    <div style="font-size:0.9rem; color:var(--text-primary); line-height:1.55;">
                        <?= nl2br(htmlspecialchars($fb['content'])) ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<!-- Edit Feedback Modal -->
<div id="editFeedbackModal" class="nexus-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="editFeedbackTitle">
    <div class="nexus-modal">
        <div class="nexus-modal-header">
            <h3 id="editFeedbackTitle">Edit Feedback</h3>
            <button type="button" class="nexus-modal-close" onclick="closeFeedbackModal('editFeedbackModal')" aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="feedback.php">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="edit_feedback">
            <input type="hidden" name="feedback_id" id="edit_feedback_id">

            <div class="form-group" style="margin-bottom:14px;">
                <label for="edit_feedback_type">Feedback Category</label>
                <select id="edit_feedback_type" name="feedback_type" class="form-control">
                    <option value="general">General Direction</option>
                    <option value="milestone">Milestone Deliverable</option>
                    <option value="code_review">Code Architecture &amp; Quality</option>
                    <option value="report">Report / Thesis Documentation</option>
                    <option value="proposal">Scope &amp; Methodology</option>
                </select>
            </div>
            <div class="form-group" style="margin-bottom:14px;">
                <label for="edit_feedback_content">Detailed Feedback *</label>
                <textarea id="edit_feedback_content" name="content" class="form-control" rows="4" required></textarea>
            </div>
            <label style="display:flex; align-items:center; gap:8px; cursor:pointer; color:var(--error); font-size:0.85rem; font-weight:600;">
                <input type="checkbox" id="edit_feedback_critical" name="is_critical" value="1" style="accent-color:var(--error); width:18px; height:18px;">
                Mark as Critical Blocker / Immediate Action Needed
            </label>

            <div class="nexus-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeFeedbackModal('editFeedbackModal')">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Feedback Confirmation Modal -->
<div id="deleteFeedbackModal" class="nexus-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="deleteFeedbackTitle">
    <div class="nexus-modal" style="max-width:420px;">
        <div class="nexus-modal-header">
            <h3 id="deleteFeedbackTitle" style="color:var(--error);">Delete Feedback</h3>
            <button type="button" class="nexus-modal-close" onclick="closeFeedbackModal('deleteFeedbackModal')" aria-label="Close">&times;</button>
        </div>
        <p style="color:var(--text-primary); font-size:0.92rem; line-height:1.5; margin:0 0 12px 0;">
            Are you sure you want to permanently delete this feedback for <strong id="delete_feedback_team"></strong>?
        </p>
        <p style="color:var(--text-secondary); font-size:0.82rem; margin:0;">
            This action cannot be undone.
        </p>
        <form method="POST" action="feedback.php">
            <?= Csrf::input() ?>
            <input type="hidden" name="action" value="delete_feedback">
            <input type="hidden" name="feedback_id" id="delete_feedback_id">
            <div class="nexus-modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeFeedbackModal('deleteFeedbackModal')">Cancel</button>
                <button type="submit" class="btn btn-danger" style="background:var(--error);border-color:var(--error);color:#fff;">Delete Permanently</button>
            </div>
        </form>
    </div>
</div>

<script>
    function openEditFeedbackModal(fb) {
        document.getElementById('edit_feedback_id').value = fb.id;
        document.getElementById('edit_feedback_type').value = fb.feedback_type;
        document.getElementById('edit_feedback_content').value = fb.content;
        document.getElementById('edit_feedback_critical').checked = !!fb.is_critical;
        document.getElementById('editFeedbackModal').classList.add('open');
    }

    function openDeleteFeedbackModal(id, teamName) {
        document.getElementById('delete_feedback_id').value = id;
        document.getElementById('delete_feedback_team').textContent = teamName;
        document.getElementById('deleteFeedbackModal').classList.add('open');
    }

    function closeFeedbackModal(modalId) {
        document.getElementById(modalId).classList.remove('open');
    }

    document.querySelectorAll('.nexus-modal-backdrop').forEach(function (backdrop) {
        backdrop.addEventListener('click', function (e) {
            if (e.target === backdrop) {
                backdrop.classList.remove('open');
            }
        });
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.nexus-modal-backdrop.open').forEach(function (m) {
                m.classList.remove('open');
            });
        }
    });
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
