<?php
/**
 * Capstone Nexus - Admin MFA Management (admin/mfa_management.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/mfa.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Security\Mfa;

Auth::requireRole('admin');
$admin = Auth::user();
$pdo = Database::getConnection();
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset_mfa') {
    Csrf::enforce();
    $targetId = (int)($_POST['user_id'] ?? 0);
    if ($targetId > 0) {
        Mfa::adminReset($pdo, $targetId, (int)$admin['id']);
        $message = 'MFA reset and sessions revoked for user ID ' . $targetId . '.';
    }
}

$users = $pdo->query("
    SELECT u.id, u.full_name, u.email, r.name AS role_name, u.mfa_enabled, u.status
    FROM users u JOIN roles r ON u.role_id = r.id
    ORDER BY u.id ASC
")->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>
<div class="nexus-card">
    <h2>MFA Management</h2>
    <?php if ($message !== ''): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <table class="nexus-table">
        <thead><tr><th>ID</th><th>Name</th><th>Email</th><th>Role</th><th>MFA</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): ?>
            <tr>
                <td><?= (int)$u['id'] ?></td>
                <td><?= htmlspecialchars((string)$u['full_name']) ?></td>
                <td><?= htmlspecialchars((string)$u['email']) ?></td>
                <td><?= htmlspecialchars((string)$u['role_name']) ?></td>
                <td><?= !empty($u['mfa_enabled']) ? 'Enabled' : 'Disabled' ?></td>
                <td>
                    <?php if (!empty($u['mfa_enabled'])): ?>
                    <form method="POST" action="mfa_management.php" style="margin:0;">
                        <?= Csrf::input() ?>
                        <input type="hidden" name="action" value="reset_mfa">
                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                        <button type="submit" class="btn btn-danger btn-sm">Reset MFA</button>
                    </form>
                    <?php else: ?>
                    <span>—</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>

