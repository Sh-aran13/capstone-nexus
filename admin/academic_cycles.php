<?php
/**
 * Capstone Nexus - Academic Cycle Management (admin/academic_cycles.php)
 * Module 2: Manage academic years, set active cycle with single-active enforcement,
 * and define team size constraints.
 */

declare(strict_types=1);

$pageTitle = 'Academic Cycles';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Security\Validator;

Auth::requireRole('admin');

$error = $_SESSION['flash_error'] ?? null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

try {
    $pdo = Database::getConnection();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        Csrf::enforce();
        $action = $_POST['action'] ?? '';

        if ($action === 'create_cycle') {
            $code = strtoupper(trim((string)($_POST['code'] ?? '')));
            $name = trim((string)($_POST['name'] ?? ''));
            $startDate = trim((string)($_POST['start_date'] ?? ''));
            $endDate = trim((string)($_POST['end_date'] ?? ''));
            $minTeam = (int)($_POST['min_team_size'] ?? 2);
            $maxTeam = (int)($_POST['max_team_size'] ?? 4);
            $isActive = !empty($_POST['is_active']);

            $validator = new Validator($_POST);
            $validator->required('code')->required('name')->required('start_date')->required('end_date')->dateAfter('end_date', 'start_date');

            if ($minTeam <= 0 || $maxTeam < $minTeam) {
                $error = 'Team size bounds are invalid (Min must be >0 and Max >= Min).';
            } elseif (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                $pdo->beginTransaction();

                if ($isActive) {
                    // Enforce institutional single active cycle rule
                    $pdo->exec("UPDATE academic_cycles SET is_active = FALSE");
                }

                $stmtIns = $pdo->prepare("
                    INSERT INTO academic_cycles (code, name, start_date, end_date, is_active, min_team_size, max_team_size)
                    VALUES (:code, :name, :start_date, :end_date, :is_active, :min_size, :max_size)
                ");
                $stmtIns->execute([
                    ':code'       => $code,
                    ':name'       => $name,
                    ':start_date' => $startDate,
                    ':end_date'   => $endDate,
                    ':is_active'  => $isActive ? 1 : 0,
                    ':min_size'   => $minTeam,
                    ':max_size'   => $maxTeam,
                ]);

                Auth::logAudit('ACADEMIC_CYCLE_CREATED', 'academic_cycles', (int)$pdo->lastInsertId(), ['code' => $code, 'active' => $isActive]);
                $pdo->commit();
                $success = "Academic cycle {$code} created successfully.";
            }
        } elseif ($action === 'activate_cycle') {
            $cycleId = (int)($_POST['cycle_id'] ?? 0);
            $pdo->beginTransaction();
            $pdo->exec("UPDATE academic_cycles SET is_active = FALSE");
            $stmtAct = $pdo->prepare("UPDATE academic_cycles SET is_active = TRUE, updated_at = CURRENT_TIMESTAMP WHERE id = :id");
            $stmtAct->execute([':id' => $cycleId]);
            Auth::logAudit('ACADEMIC_CYCLE_ACTIVATED', 'academic_cycles', $cycleId, []);
            $pdo->commit();
            $success = "Active academic cycle switched successfully.";
        }
    
            if ($success !== null) { $_SESSION['flash_success'] = $success; }
            if ($error !== null) { $_SESSION['flash_error'] = $error; }
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
            exit;
        }

    $stmtCycles = $pdo->query("
        SELECT id, code, name, start_date, end_date, is_active, min_team_size, max_team_size, created_at,
               (SELECT COUNT(*) FROM projects WHERE academic_cycle_id = academic_cycles.id) as project_count
        FROM academic_cycles
        ORDER BY is_active DESC, start_date DESC
    ");
    $cycles = $stmtCycles->fetchAll();

} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Cycles page error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
    $cycles = [];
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
        <h3>Create New Academic Cycle</h3>
    </div>
    <form method="POST" action="academic_cycles.php" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 16px; align-items: flex-end;">
        <?= Csrf::input() ?>
        <input type="hidden" name="action" value="create_cycle">

        <div class="form-group" style="margin:0;">
            <label>Cycle Code *</label>
            <input type="text" name="code" class="form-control" placeholder="AY-2026-2027" required>
        </div>
        <div class="form-group" style="margin:0;">
            <label>Cycle Name *</label>
            <input type="text" name="name" class="form-control" placeholder="Academic Year 2026 - 2027" required>
        </div>
        <div class="form-group" style="margin:0;">
            <label>Start Date *</label>
            <input type="date" name="start_date" class="form-control" required>
        </div>
        <div class="form-group" style="margin:0;">
            <label>End Date *</label>
            <input type="date" name="end_date" class="form-control" required>
        </div>
        <div class="form-group" style="margin:0;">
            <label>Team Min/Max</label>
            <div style="display:flex;gap:6px;">
                <input type="number" name="min_team_size" class="form-control" value="2" min="1" max="10" title="Min Members">
                <input type="number" name="max_team_size" class="form-control" value="4" min="1" max="10" title="Max Members">
            </div>
        </div>
        <div class="form-group" style="margin:0;display:flex;align-items:center;height:42px;">
            <label style="display:flex;align-items:center;gap:8px;cursor:pointer;color:#ffffff;margin:0;">
                <input type="checkbox" name="is_active" value="1" style="accent-color:var(--accent);width:18px;height:18px;">
                Set as Active
            </label>
        </div>
        <div>
            <button type="submit" class="btn btn-primary" style="width:100%; height:42px;">Create Cycle</button>
        </div>
    </form>
</div>

<div class="nexus-card">
    <div class="card-header-flex">
        <h3>Institutional Academic Cycles (<?= count($cycles) ?>)</h3>
    </div>
    <div class="nexus-table-wrapper">
        <table class="nexus-table">
            <thead>
                <tr>
                    <th>Code / Name</th>
                    <th>Date Period</th>
                    <th>Team Size Rules</th>
                    <th>Projects</th>
                    <th>Status</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($cycles)): ?>
                    <tr><td colspan="6" style="text-align:center;padding:24px;">No academic cycles found.</td></tr>
                <?php else: ?>
                    <?php foreach ($cycles as $c): ?>
                        <tr>
                            <td>
                                <div style="font-weight:700;color:#ffffff;"><?= htmlspecialchars($c['code']) ?></div>
                                <div style="font-size:0.75rem;color:var(--text-muted);"><?= htmlspecialchars($c['name']) ?></div>
                            </td>
                            <td><?= date('M Y', strtotime($c['start_date'])) ?> &mdash; <?= date('M Y', strtotime($c['end_date'])) ?></td>
                            <td><?= $c['min_team_size'] ?> &ndash; <?= $c['max_team_size'] ?> students</td>
                            <td><span class="badge badge-secondary"><?= $c['project_count'] ?> projects</span></td>
                            <td>
                                <?php if ($c['is_active']): ?>
                                    <span class="badge badge-success">Active Cycle</span>
                                <?php else: ?>
                                    <span class="badge badge-secondary">Inactive / Archived</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:right;">
                                <?php if (!$c['is_active']): ?>
                                    <form method="POST" action="academic_cycles.php" style="display:inline;" onsubmit="return confirm('Activate this cycle? It will become the active institutional period.');">
                                        <?= Csrf::input() ?>
                                        <input type="hidden" name="action" value="activate_cycle">
                                        <input type="hidden" name="cycle_id" value="<?= $c['id'] ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm" style="font-size:0.75rem;">Make Active</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
