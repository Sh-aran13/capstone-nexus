<?php
/**
 * Capstone Nexus - Faculty Document Inspection & Download (faculty/documents.php)
 * Module 7: Review version-controlled documentation, SRS, architecture charts, and reports.
 */

declare(strict_types=1);

$pageTitle = 'Project Documents';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Utils\Functions;

Auth::requireRole('faculty');
require_once __DIR__ . '/../includes/header.php';

$guideId = Auth::id();
$documents = [];

try {
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare("
        SELECT d.id, d.title, d.category, d.current_version, d.updated_at,
               p.project_code, p.title as project_title, t.team_name,
               dv.original_filename, dv.file_size_bytes, dv.mime_type, dv.uploaded_at,
               u.full_name as uploaded_by_name
        FROM documents d
        JOIN projects p ON d.project_id = p.id
        JOIN teams t ON p.team_id = t.id
        JOIN guide_allocations ga ON p.id = ga.project_id
        JOIN document_versions dv ON d.id = dv.document_id AND dv.version_number = d.current_version
        JOIN users u ON dv.uploaded_by_user_id = u.id
        WHERE ga.faculty_id = :fid AND ga.status = 'active'
        ORDER BY d.updated_at DESC
    ");
    $stmt->execute([':fid' => $guideId]);
    $documents = $stmt->fetchAll();

} catch (\Throwable $e) {
    error_log("Faculty documents error: " . $e->getMessage());
}
?>

<div class="nexus-card" style="margin-bottom: 24px;">
    <div class="card-header-flex">
        <div>
            <h3>Supervised Project Deliverables & Versions (<?= count($documents) ?>)</h3>
            <p style="font-size:0.85rem;color:var(--text-muted);margin-top:4px;">
                Inspect technical documentation and milestone deliverables uploaded by your supervised teams.
            </p>
        </div>
    </div>
</div>

<div class="nexus-card">
    <div class="nexus-table-wrapper">
        <table class="nexus-table">
            <thead>
                <tr>
                    <th>Document Title</th>
                    <th>Project & Team</th>
                    <th>Category</th>
                    <th>Version</th>
                    <th>File Details</th>
                    <th>Uploaded By</th>
                    <th style="text-align:right;">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($documents)): ?>
                    <tr><td colspan="7" style="text-align:center;padding:30px;color:var(--text-muted);">No documents uploaded yet by supervised teams.</td></tr>
                <?php else: ?>
                    <?php foreach ($documents as $doc): ?>
                        <tr>
                            <td>
                                <div style="font-weight:700;color:#ffffff;"><?= htmlspecialchars($doc['title']) ?></div>
                                <div style="font-size:0.75rem;color:var(--text-muted);"><?= htmlspecialchars($doc['original_filename']) ?></div>
                            </td>
                            <td>
                                <div style="font-weight:600;"><?= htmlspecialchars($doc['team_name']) ?></div>
                                <div style="font-size:0.72rem;color:var(--text-muted);"><?= htmlspecialchars($doc['project_code']) ?></div>
                            </td>
                            <td><span class="badge badge-secondary"><?= htmlspecialchars($doc['category']) ?></span></td>
                            <td><span class="badge badge-info">v<?= $doc['current_version'] ?></span></td>
                            <td>
                                <div><?= Functions::formatBytes((int)$doc['file_size_bytes']) ?></div>
                                <div style="font-size:0.72rem;color:var(--text-muted);"><?= date('M d, Y', strtotime($doc['uploaded_at'])) ?></div>
                            </td>
                            <td><?= htmlspecialchars($doc['uploaded_by_name']) ?></td>
                            <td style="text-align:right;">
                                <a href="../student/documents.php?download_version_id=<?= $doc['id'] ?>" class="btn btn-secondary btn-sm" style="font-size:0.75rem;">Download</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
