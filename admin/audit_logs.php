<?php
/**
 * Capstone Nexus - Audit History & Security Logs (admin/audit_logs.php)
 * Module 12: System-level immutable audit records, IP logging, action filters, and CSV export.
 */

declare(strict_types=1);

$pageTitle = 'System Audit Trail';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;

Auth::requireRole('admin');
require_once __DIR__ . '/../includes/header.php';

$actionFilter = trim((string)($_GET['action'] ?? ''));
$search = trim((string)($_GET['search'] ?? ''));

$logs = [];
$error = null;

try {
    $pdo = Database::getConnection();

    $sql = "
        SELECT a.id, a.user_id, a.ip_address, a.action, a.entity_type, a.entity_id, a.details, a.created_at,
               u.full_name, u.email
        FROM audit_logs a
        LEFT JOIN users u ON a.user_id = u.id
        WHERE 1=1
    ";
    $params = [];

    if ($actionFilter !== '') {
        $sql .= " AND a.action = :action";
        $params[':action'] = $actionFilter;
    }
    if ($search !== '') {
        $sql .= " AND (LOWER(u.full_name) LIKE :q OR LOWER(u.email) LIKE :q OR a.ip_address LIKE :q)";
        $params[':q'] = '%' . strtolower($search) . '%';
    }

    $sql .= " ORDER BY a.created_at DESC LIMIT 100";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $logs = $stmt->fetchAll();

    // Distinct actions for dropdown
    $actions = $pdo->query("SELECT DISTINCT action FROM audit_logs ORDER BY action ASC")->fetchAll(PDO::FETCH_COLUMN);

} catch (\Throwable $e) {
    error_log("Audit logs error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
    $actions = [];
}
?>

<?php if ($error): ?>
    <div class="nexus-card" style="border-left:4px solid var(--danger);margin-bottom:20px;padding:16px;">
        <span style="color:#fca5a5;"><?= htmlspecialchars($error) ?></span>
    </div>
<?php endif; ?>

<!-- Filter & Export Toolbar -->
<div class="nexus-card" style="margin-bottom: 24px; padding: 16px 20px;">
    <form method="GET" action="audit_logs.php" style="display:flex; gap:14px; flex-wrap:wrap; align-items:center;">
        <input type="text" name="search" class="form-control" placeholder="Search by user or IP address..." value="<?= htmlspecialchars($search) ?>" style="max-width:300px;">
        
        <select name="action" class="form-control" style="max-width:220px;">
            <option value="">All Security & Academic Actions</option>
            <?php foreach ($actions as $act): ?>
                <option value="<?= htmlspecialchars($act) ?>" <?= $actionFilter === $act ? 'selected' : '' ?>>
                    <?= htmlspecialchars($act) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <button type="submit" class="btn btn-secondary">Filter Logs</button>
        <a href="audit_logs.php" class="btn btn-secondary" style="padding:9px 12px;">Reset</a>

        <div style="margin-left:auto;">
            <a href="../coordinator/reports.php?type=audit_export" class="btn btn-primary btn-sm">
                Export Audit Log (CSV)
            </a>
        </div>
    </form>
</div>

<!-- Audit Log Table -->
<div class="nexus-card">
    <div class="card-header-flex">
        <h3>Immutable Audit Trail (Showing last <?= count($logs) ?> entries)</h3>
    </div>
    <div class="nexus-table-wrapper">
        <table class="nexus-table">
            <thead>
                <tr>
                    <th>Log ID</th>
                    <th>Timestamp</th>
                    <th>Action</th>
                    <th>Triggered By</th>
                    <th>IP Address</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr><td colspan="6" style="text-align:center;padding:30px;color:var(--text-muted);">No audit events matching criteria.</td></tr>
                <?php else: ?>
                    <?php foreach ($logs as $l): ?>
                        <tr>
                            <td>#<?= $l['id'] ?></td>
                            <td><?= date('M d, Y h:i:s A', strtotime($l['created_at'])) ?></td>
                            <td>
                                <span class="badge badge-info" style="font-family:monospace;"><?= htmlspecialchars($l['action']) ?></span>
                            </td>
                            <td>
                                <?php if ($l['user_id']): ?>
                                    <div style="font-weight:600;color:#ffffff;"><?= htmlspecialchars($l['full_name']) ?></div>
                                    <div style="font-size:0.75rem;color:var(--text-muted);"><?= htmlspecialchars($l['email']) ?></div>
                                <?php else: ?>
                                    <span style="color:var(--text-muted);">System / Anonymous</span>
                                <?php endif; ?>
                            </td>
                            <td><code><?= htmlspecialchars($l['ip_address'] ?? 'â€”') ?></code></td>
                            <td>
                                <?php if (!empty($l['details'])): ?>
                                    <code style="font-size:0.75rem;color:#cbd5e1;background:#0b1120;padding:4px 8px;border-radius:4px;display:block;max-width:340px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= htmlspecialchars((string)$l['details']) ?>">
                                        <?= htmlspecialchars((string)$l['details']) ?>
                                    </code>
                                <?php else: ?>
                                    &mdash;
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
