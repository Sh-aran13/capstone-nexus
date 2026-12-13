<?php
/**
 * Capstone Nexus - Department Management (admin/departments.php)
 * Add and manage institutional academic faculties, program codes, and HODs.
 */

declare(strict_types=1);

$pageTitle = 'Department Management';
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

        if ($action === 'create_dept') {
            $code = strtoupper(trim((string)($_POST['code'] ?? '')));
            $name = trim((string)($_POST['name'] ?? ''));
            $hod = trim((string)($_POST['head_of_department'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));

            $validator = new Validator($_POST);
            $validator->required('code')->maxLength('code', 20)->required('name')->maxLength('name', 150);

            if (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                // Check duplicate code
                $stmt = $pdo->prepare("SELECT id FROM departments WHERE UPPER(code) = :code");
                $stmt->execute([':code' => $code]);
                if ($stmt->fetch()) {
                    $error = "Department code '{$code}' already exists.";
                } else {
                    $stmtIns = $pdo->prepare("
                        INSERT INTO departments (code, name, description, head_of_department)
                        VALUES (:code, :name, :description, :hod)
                    ");
                    $stmtIns->execute([
                        ':code'        => $code,
                        ':name'        => $name,
                        ':description' => $description ?: null,
                        ':hod'         => $hod ?: null,
                    ]);
                    Auth::logAudit('DEPARTMENT_CREATED', 'departments', (int)$pdo->lastInsertId(), ['code' => $code, 'name' => $name]);
                    $success = "Department {$code} â€” {$name} created successfully.";
                }
            }
        }
    
            if ($success !== null) { $_SESSION['flash_success'] = $success; }
            if ($error !== null) { $_SESSION['flash_error'] = $error; }
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
            exit;
        }

    $stmtDepts = $pdo->query("
        SELECT d.id, d.code, d.name, d.head_of_department, d.created_at,
               (SELECT COUNT(*) FROM student_profiles WHERE department_id = d.id) as student_count,
               (SELECT COUNT(*) FROM faculty_profiles WHERE department_id = d.id) as faculty_count
        FROM departments d
        ORDER BY d.name ASC
    ");
    $departments = $stmtDepts->fetchAll();

} catch (\Throwable $e) {
    error_log("Departments page error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
    $departments = [];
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
        <h3>Create New Department</h3>
    </div>
    <form method="POST" action="departments.php" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; align-items: flex-end;">
        <?= Csrf::input() ?>
        <input type="hidden" name="action" value="create_dept">

        <div class="form-group" style="margin:0;">
            <label>Department Code (e.g. CSE) *</label>
            <input type="text" name="code" class="form-control" placeholder="CSE" required maxlength="20">
        </div>
        <div class="form-group" style="margin:0;">
            <label>Department Name *</label>
            <input type="text" name="name" class="form-control" placeholder="Computer Science and Engineering" required maxlength="150">
        </div>
        <div class="form-group" style="margin:0;">
            <label>Head of Department (HOD)</label>
            <input type="text" name="head_of_department" class="form-control" placeholder="Dr. Sarah Jenkins">
        </div>
        <div>
            <button type="submit" class="btn btn-primary" style="width:100%; height:42px;">Add Department</button>
        </div>
    </form>
</div>

<div class="nexus-card">
    <div class="card-header-flex">
        <h3>Institutional Academic Departments (<?= count($departments) ?>)</h3>
    </div>
    <div class="nexus-table-wrapper">
        <table class="nexus-table">
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Department Name</th>
                    <th>Head of Department</th>
                    <th>Enrolled Students</th>
                    <th>Faculty Count</th>
                    <th>Created</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($departments)): ?>
                    <tr><td colspan="6" style="text-align:center;padding:24px;">No departments found.</td></tr>
                <?php else: ?>
                    <?php foreach ($departments as $d): ?>
                        <tr>
                            <td><span class="badge badge-info" style="font-size:0.85rem;font-weight:700;"><?= htmlspecialchars($d['code']) ?></span></td>
                            <td style="font-weight:600;color:#ffffff;"><?= htmlspecialchars($d['name']) ?></td>
                            <td><?= htmlspecialchars($d['head_of_department'] ?? 'â€”') ?></td>
                            <td><span class="badge badge-secondary"><?= $d['student_count'] ?> students</span></td>
                            <td><span class="badge badge-secondary"><?= $d['faculty_count'] ?> faculty</span></td>
                            <td><?= date('M d, Y', strtotime($d['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
