<?php
/**
 * Capstone Nexus - User Management (admin/users.php)
 * Provision new authorized users, update statuses (activate/deactivate), search and filter.
 */

declare(strict_types=1);

$pageTitle = 'User Management';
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

    // Handle Status Toggle or Create User
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        Csrf::enforce();
        $action = $_POST['action'] ?? '';

        if ($action === 'create_user') {
            $fullName = trim((string)($_POST['full_name'] ?? ''));
            $email = trim((string)($_POST['email'] ?? ''));
            $roleId = (int)($_POST['role_id'] ?? 0);
            $phone = trim((string)($_POST['phone'] ?? ''));
            $password = (string)($_POST['password'] ?? '');

            $validator = new Validator($_POST);
            $validator->required('full_name')->required('email')->email('email')->required('password')->minLength('password', 8);

            if ($roleId <= 0) {
                $error = 'Please select a valid user role.';
            } elseif (!$validator->isValid()) {
                $error = $validator->getFirstError();
            } else {
                // Check duplicate email
                $stmt = $pdo->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(:email)");
                $stmt->execute([':email' => $email]);
                if ($stmt->fetch()) {
                    $error = 'An account with this email address already exists.';
                } else {
                    $passwordHash = password_hash($password, PASSWORD_BCRYPT);
                    $stmtIns = $pdo->prepare("
                        INSERT INTO users (role_id, email, password_hash, full_name, phone, status)
                        VALUES (:role_id, :email, :hash, :name, :phone, 'active')
                    ");
                    $stmtIns->execute([
                        ':role_id' => $roleId,
                        ':email'   => $email,
                        ':hash'    => $passwordHash,
                        ':name'    => $fullName,
                        ':phone'   => $phone ?: null,
                    ]);
                    Auth::logAudit('USER_CREATED', 'users', (int)$pdo->lastInsertId(), ['email' => $email, 'role_id' => $roleId]);
                    $success = "User account {$email} has been provisioned.";
                }
            }
        } elseif ($action === 'toggle_status') {
            $targetUserId = (int)($_POST['target_user_id'] ?? 0);
            $newStatus = $_POST['new_status'] === 'active' ? 'active' : 'inactive';

            if ($targetUserId === Auth::id()) {
                $error = 'You cannot deactivate your own administrative account.';
            } else {
                $stmtToggle = $pdo->prepare("UPDATE users SET status = :status, updated_at = CURRENT_TIMESTAMP WHERE id = :id");
                $stmtToggle->execute([':status' => $newStatus, ':id' => $targetUserId]);
                Auth::logAudit('USER_STATUS_UPDATED', 'users', $targetUserId, ['status' => $newStatus]);
                $success = "User status updated to {$newStatus}.";
            }
        } elseif ($action === 'delete_user') {
            $targetUserId = (int)($_POST['target_user_id'] ?? 0);
            if ($targetUserId === Auth::id()) {
                $error = 'You cannot delete your own administrative account.';
            } elseif ($targetUserId > 0) {
                try {
                    $pdo->beginTransaction();

                    // Remove or nullify all linked records referencing users(id)
                    $fkStmt = $pdo->query("
                        SELECT DISTINCT tc.table_name, kcu.column_name, c.is_nullable
                        FROM information_schema.table_constraints tc
                        JOIN information_schema.key_column_usage kcu
                            ON tc.constraint_name = kcu.constraint_name AND tc.table_schema = kcu.table_schema
                        JOIN information_schema.constraint_column_usage ccu
                            ON ccu.constraint_name = tc.constraint_name AND ccu.table_schema = tc.table_schema
                        JOIN information_schema.columns c
                            ON c.table_schema = tc.table_schema AND c.table_name = tc.table_name AND c.column_name = kcu.column_name
                        WHERE tc.constraint_type = 'FOREIGN KEY'
                          AND tc.table_schema = 'public'
                          AND ccu.table_name = 'users'
                    ");
                    foreach ($fkStmt->fetchAll(\PDO::FETCH_ASSOC) as $fk) {
                        $tbl = '"' . str_replace('"', '""', (string)$fk['table_name']) . '"';
                        $col = '"' . str_replace('"', '""', (string)$fk['column_name']) . '"';
                        if ($fk['is_nullable'] === 'YES') {
                            $stmtCleanup = $pdo->prepare("UPDATE {$tbl} SET {$col} = NULL WHERE {$col} = :id");
                        } else {
                            $stmtCleanup = $pdo->prepare("DELETE FROM {$tbl} WHERE {$col} = :id");
                        }
                        $stmtCleanup->execute([':id' => $targetUserId]);
                    }

                    $stmtDel = $pdo->prepare("DELETE FROM users WHERE id = :id");
                    $stmtDel->execute([':id' => $targetUserId]);
                    if ($stmtDel->rowCount() > 0) {
                        $pdo->exec('SAVEPOINT shift_ids');
                        try {
                            $stmtShift = $pdo->prepare("UPDATE users SET id = id - 1 WHERE id > :id");
                            $stmtShift->execute([':id' => $targetUserId]);
                            $pdo->exec("SELECT setval(pg_get_serial_sequence('users', 'id'), COALESCE((SELECT MAX(id) FROM users), 1), (SELECT COUNT(*) > 0 FROM users))");
                            $pdo->exec('RELEASE SAVEPOINT shift_ids');
                        } catch (\Throwable $shiftEx) {
                            $pdo->exec('ROLLBACK TO SAVEPOINT shift_ids');
                        }
                        $pdo->commit();
                        Auth::logAudit('USER_DELETED', 'users', $targetUserId, []);
                        $success = 'User account and linked records deleted successfully.';
                    } else {
                        $pdo->rollBack();
                        $error = 'User not found.';
                    }
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $error = 'Cannot delete this user: ' . $e->getMessage();
                }
            }
        }
    
            if ($success !== null) { $_SESSION['flash_success'] = $success; }
            if ($error !== null) { $_SESSION['flash_error'] = $error; }
            header('Location: ' . ($_SERVER['REQUEST_URI'] ?? basename(__FILE__)));
            exit;
        }

    // Filters
    $roleFilter = (int)($_GET['role_id'] ?? 0);
    $statusFilter = trim((string)($_GET['status'] ?? ''));
    $search = trim((string)($_GET['search'] ?? ''));

    // Pagination
    $perPage = 5;
    $page = max(1, (int)($_GET['page'] ?? 1));

    $whereSql = " WHERE 1=1";
    $params = [];

    if ($roleFilter > 0) {
        $whereSql .= " AND u.role_id = :role_id";
        $params[':role_id'] = $roleFilter;
    }
    if ($statusFilter !== '') {
        $whereSql .= " AND u.status = :status";
        $params[':status'] = $statusFilter;
    }
    if ($search !== '') {
        $whereSql .= " AND (LOWER(u.full_name) LIKE :q OR LOWER(u.email) LIKE :q)";
        $params[':q'] = '%' . strtolower($search) . '%';
    }

    $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM users u JOIN roles r ON u.role_id = r.id" . $whereSql);
    $stmtCount->execute($params);
    $totalUsers = (int)$stmtCount->fetchColumn();
    $totalPages = max(1, (int)ceil($totalUsers / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $sql = "
        SELECT u.id, u.role_id, u.email, u.full_name, u.phone, u.status, u.created_at,
               r.display_name as role_name
        FROM users u
        JOIN roles r ON u.role_id = r.id
        {$whereSql}
        ORDER BY u.id ASC
        LIMIT :limit OFFSET :offset
    ";
    $stmtUsers = $pdo->prepare($sql);
    foreach ($params as $key => $val) {
        $stmtUsers->bindValue($key, $val);
    }
    $stmtUsers->bindValue(':limit', $perPage, \PDO::PARAM_INT);
    $stmtUsers->bindValue(':offset', $offset, \PDO::PARAM_INT);
    $stmtUsers->execute();
    $users = $stmtUsers->fetchAll();

    // Fetch roles for dropdown
    $roles = $pdo->query("SELECT id, display_name FROM roles ORDER BY id ASC")->fetchAll();

} catch (\Throwable $e) {
    error_log("Users page error: " . $e->getMessage());
    $error = 'Database operation error. Please verify PostgreSQL connection.';
    $users = [];
    $roles = [];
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
        <h3>Provision New Account</h3>
    </div>
    <form method="POST" action="users.php" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; align-items: flex-end;">
        <?= Csrf::input() ?>
        <input type="hidden" name="action" value="create_user">

        <div class="form-group" style="margin:0;">
            <label>Full Name *</label>
            <input type="text" name="full_name" class="form-control" placeholder="Dr. John Doe" required>
        </div>
        <div class="form-group" style="margin:0;">
            <label>Email *</label>
            <input type="email" name="email" class="form-control" placeholder="john@university.edu" required>
        </div>
        <div class="form-group" style="margin:0;">
            <label>Role *</label>
            <select name="role_id" class="form-control" required>
                <option value="">Select Role...</option>
                <?php foreach ($roles as $r): ?>
                    <option value="<?= $r['id'] ?>"><?= htmlspecialchars($r['display_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group" style="margin:0;">
            <label>Temporary Password *</label>
            <input type="password" name="password" class="form-control" placeholder="Min 8 characters" required>
        </div>
        <div>
            <button type="submit" class="btn btn-primary" style="width:100%; height:42px;">Provision User</button>
        </div>
    </form>
</div>

<!-- Search & Filtering -->
<div class="nexus-card" style="margin-bottom: 24px; padding: 16px 20px;">
    <form method="GET" action="users.php" style="display:flex; gap:14px; flex-wrap:wrap; align-items:center;">
        <input type="text" name="search" class="form-control" placeholder="Search by name or email..." value="<?= htmlspecialchars($search) ?>" style="max-width:280px;">
        
        <select name="role_id" class="form-control" style="max-width:180px;">
            <option value="">All Roles</option>
            <?php foreach ($roles as $r): ?>
                <option value="<?= $r['id'] ?>" <?= $roleFilter === (int)$r['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($r['display_name']) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <select name="status" class="form-control" style="max-width:140px;">
            <option value="">All Statuses</option>
            <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
            <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
            <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
        </select>

        <button type="submit" class="btn btn-secondary">Filter</button>
        <a href="users.php" class="btn btn-secondary" style="padding:9px 12px;">Reset</a>
    </form>
</div>

<!-- Users List -->
<div class="nexus-card">
    <div class="card-header-flex">
        <h3>User Directory (<?= count($users) ?> total)</h3>
    </div>
    <div class="nexus-table-wrapper">
        <table class="nexus-table">
            <thead>
                <tr>
                    <th>Name / Email</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Created At</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($users)): ?>
                    <tr><td colspan="5" style="text-align:center;padding:30px;color:var(--text-muted);">No users match the criteria.</td></tr>
                <?php else: ?>
                    <?php foreach ($users as $u): ?>
                        <tr>
                            <td>
                                <div style="font-weight:700;color:#18181B;font-size:0.92rem;"><?= htmlspecialchars($u['full_name']) ?></div>
                                <div style="font-size:0.78rem;color:#52525B;"><?= htmlspecialchars($u['email']) ?></div>
                            </td>
                            <td><span class="badge badge-info"><?= htmlspecialchars($u['role_name']) ?></span></td>
                            <td>
                                <span class="badge <?= $u['status'] === 'active' ? 'badge-success' : ($u['status'] === 'pending' ? 'badge-warning' : 'badge-danger') ?>">
                                    <?= htmlspecialchars(ucfirst($u['status'])) ?>
                                </span>
                            </td>
                            <td><?= date('M d, Y', strtotime($u['created_at'])) ?></td>
                            <td style="text-align:right;">
                                <?php if ($u['id'] !== Auth::id()): ?>
                                    <form method="POST" action="users.php" style="display:inline;">
                                        <?= Csrf::input() ?>
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="target_user_id" value="<?= $u['id'] ?>">
                                        <input type="hidden" name="new_status" value="<?= $u['status'] === 'active' ? 'inactive' : 'active' ?>">
                                        <?php
                                            $btnLabel = $u['status'] === 'active' ? 'Deactivate' : ($u['status'] === 'pending' ? 'Approve' : 'Activate');
                                            $actionMode = $u['status'] === 'active' ? 'deactivate' : ($u['status'] === 'pending' ? 'approve' : 'activate');
                                        ?>
                                        <button type="button" class="btn btn-secondary btn-sm" style="font-size:0.75rem;"
                                                onclick="openUserStatusModal(this.form, '<?= $actionMode ?>', '<?= htmlspecialchars((string)$u['full_name'], ENT_QUOTES) ?>', '<?= htmlspecialchars(ucfirst((string)$u['role_name']), ENT_QUOTES) ?>')">
                                            <?= $btnLabel ?>
                                        </button>
                                    </form>
                                    <form method="POST" action="users.php" style="display:inline-block;margin-left:6px;" onsubmit="return confirm('Permanently delete <?= htmlspecialchars((string)($u['full_name'] ?? $u['name'] ?? 'this user'), ENT_QUOTES) ?>? This cannot be undone.');">
                                        <?= Csrf::input() ?>
                                        <input type="hidden" name="action" value="delete_user">
                                        <input type="hidden" name="target_user_id" value="<?= $u['id'] ?>">
                                        <button type="submit" title="Delete User" aria-label="Delete User" style="display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:8px;border:1px solid rgba(220,38,38,0.28);background:rgba(220,38,38,0.08);color:#DC2626;cursor:pointer;vertical-align:middle;transition:all 0.18s ease;" onmouseover="this.style.background='#DC2626';this.style.color='#FFFFFF';" onmouseout="this.style.background='rgba(220,38,38,0.08)';this.style.color='#DC2626';">
                                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path><line x1="10" y1="11" x2="10" y2="17"></line><line x1="14" y1="11" x2="14" y2="17"></line></svg>
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span style="font-size:0.75rem;color:var(--text-muted);">Current User</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
        <?php
            $queryBase = [];
            if ($roleFilter > 0) $queryBase['role_id'] = $roleFilter;
            if ($statusFilter !== '') $queryBase['status'] = $statusFilter;
            if ($search !== '') $queryBase['search'] = $search;
            $buildPageUrl = static function (int $p) use ($queryBase): string {
                return 'users.php?' . http_build_query(array_merge($queryBase, ['page' => $p]));
            };
            $startItem = $totalUsers > 0 ? $offset + 1 : 0;
            $endItem = min($offset + $perPage, $totalUsers);
        ?>
        <div class="users-pagination" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-top:18px;padding-top:14px;border-top:1px solid var(--border-color);">
            <div style="font-size:0.82rem;color:var(--text-secondary);">
                Showing <strong><?= $startItem ?>–<?= $endItem ?></strong> of <strong><?= $totalUsers ?></strong> users
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
                <?php if ($page > 1): ?>
                    <a href="<?= htmlspecialchars($buildPageUrl($page - 1)) ?>" class="btn btn-secondary btn-sm" style="min-height:36px;padding:6px 12px;">&laquo; Prev</a>
                <?php endif; ?>
                <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                    <a href="<?= htmlspecialchars($buildPageUrl($p)) ?>"
                       class="btn btn-sm <?= $p === $page ? 'btn-primary' : 'btn-secondary' ?>"
                       style="min-width:36px;min-height:36px;padding:6px 10px;justify-content:center;<?= $p === $page ? 'background:var(--orange-primary);color:#fff;border-color:var(--orange-primary);' : '' ?>">
                        <?= $p ?>
                    </a>
                <?php endfor; ?>
                <?php if ($page < $totalPages): ?>
                    <a href="<?= htmlspecialchars($buildPageUrl($page + 1)) ?>" class="btn btn-secondary btn-sm" style="min-height:36px;padding:6px 12px;">Next &raquo;</a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<style>
    .nexus-table th {
        color: #18181B !important;
        font-weight: 700;
    }
    .nexus-table td {
        color: #18181B !important;
        font-weight: 500;
    }
    .nexus-table td span,
    .users-pagination,
    .form-label {
        color: #27272A;
    }
    @media (max-width: 768px) {
        .users-pagination {
            flex-direction: column;
            align-items: flex-start !important;
        }
    }
</style>

<!-- User Status / Approval Confirmation Modal -->
<div id="userStatusModal" style="display:none; position:fixed; inset:0; z-index:9999; background:rgba(2, 6, 23, 0.78); backdrop-filter:blur(6px); align-items:center; justify-content:center; padding:16px;" onclick="if(event.target===this) closeUserStatusModal();">
    <div id="userStatusModalCard" style="background:#0f172a; border:1px solid rgba(16, 185, 129, 0.35); border-radius:16px; max-width:440px; width:100%; padding:28px; box-shadow:0 24px 48px rgba(0,0,0,0.55); animation:modalPopIn 0.18s ease-out;">
        <div id="userStatusModalIcon" style="width:52px; height:52px; border-radius:12px; background:rgba(16, 185, 129, 0.14); border:1px solid rgba(16, 185, 129, 0.3); display:flex; align-items:center; justify-content:center; margin:0 auto 16px; color:#34d399; font-size:24px;">
            &#10003;
        </div>
        <h3 id="userStatusModalTitle" style="margin:0 0 10px; text-align:center; color:#ffffff; font-size:1.25rem; font-weight:700;">
            Approve User Account?
        </h3>
        <p id="userStatusModalDesc" style="margin:0 0 22px; text-align:center; color:#94a3b8; font-size:0.92rem; line-height:1.55;">
        </p>
        <div style="display:flex; gap:12px; justify-content:center;">
            <button type="button" class="btn btn-secondary" onclick="closeUserStatusModal()" style="flex:1; padding:10px 16px;">
                Cancel
            </button>
            <button type="button" id="userStatusConfirmBtn" class="btn btn-success" onclick="submitUserStatusModal()" style="flex:1; padding:10px 16px; font-weight:600;">
                Yes, Approve
            </button>
        </div>
    </div>
</div>

<style>
@keyframes modalPopIn {
    from { opacity: 0; transform: scale(0.94) translateY(8px); }
    to   { opacity: 1; transform: scale(1) translateY(0); }
}
</style>

<script>
let _pendingUserStatusForm = null;
function openUserStatusModal(form, mode, userName, roleName) {
    _pendingUserStatusForm = form;
    const modal = document.getElementById('userStatusModal');
    const card = document.getElementById('userStatusModalCard');
    const icon = document.getElementById('userStatusModalIcon');
    const title = document.getElementById('userStatusModalTitle');
    const desc = document.getElementById('userStatusModalDesc');
    const btn = document.getElementById('userStatusConfirmBtn');

    if (mode === 'deactivate') {
        card.style.borderColor = 'rgba(239, 68, 68, 0.35)';
        icon.style.background = 'rgba(239, 68, 68, 0.14)';
        icon.style.borderColor = 'rgba(239, 68, 68, 0.3)';
        icon.style.color = '#f87171';
        icon.innerHTML = '&#9888;';
        title.textContent = 'Deactivate User Account?';
        desc.innerHTML = 'You are about to deactivate <strong style="color:#fca5a5;">' + escapeHtml(userName) + '</strong> (' + escapeHtml(roleName) + '). They will no longer be able to sign in.';
        btn.className = 'btn btn-danger';
        btn.textContent = 'Yes, Deactivate';
    } else if (mode === 'approve') {
        card.style.borderColor = 'rgba(16, 185, 129, 0.35)';
        icon.style.background = 'rgba(16, 185, 129, 0.14)';
        icon.style.borderColor = 'rgba(16, 185, 129, 0.3)';
        icon.style.color = '#34d399';
        icon.innerHTML = '&#10003;';
        title.textContent = 'Approve Staff Account?';
        desc.innerHTML = 'Approve <strong style="color:#6ee7b7;">' + escapeHtml(userName) + '</strong> as <strong style="color:#ffffff;">' + escapeHtml(roleName) + '</strong>? Their account will become active immediately.';
        btn.className = 'btn btn-success';
        btn.textContent = 'Yes, Approve';
    } else {
        card.style.borderColor = 'rgba(16, 185, 129, 0.35)';
        icon.style.background = 'rgba(16, 185, 129, 0.14)';
        icon.style.borderColor = 'rgba(16, 185, 129, 0.3)';
        icon.style.color = '#34d399';
        icon.innerHTML = '&#10003;';
        title.textContent = 'Activate User Account?';
        desc.innerHTML = 'Re-activate <strong style="color:#6ee7b7;">' + escapeHtml(userName) + '</strong> (' + escapeHtml(roleName) + ') so they can sign in again?';
        btn.className = 'btn btn-success';
        btn.textContent = 'Yes, Activate';
    }

    modal.style.display = 'flex';
}
function closeUserStatusModal() {
    document.getElementById('userStatusModal').style.display = 'none';
    _pendingUserStatusForm = null;
}
function submitUserStatusModal() {
    if (_pendingUserStatusForm) _pendingUserStatusForm.submit();
}
function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closeUserStatusModal();
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
