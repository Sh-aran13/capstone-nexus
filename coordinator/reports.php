<?php
/**
 * Capstone Nexus - Authorized Reports & CSV Export Center (coordinator/reports.php)
 * Module 12: Generates authorized tabular reports and safe CSV file downloads
 * with formula injection protection against Excel exploitation.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Validator;
use CapstoneNexus\Utils\Functions;

// Accessible by Coordinator and Admin
Auth::requireRole(['coordinator', 'admin']);

$exportType = $_GET['type'] ?? '';

// Handle CSV Exports directly with headers
if ($exportType !== '') {
    $pdo = Database::getConnection();

    if ($exportType === 'projects_export') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="capstone_projects_report_' . date('Ymd_His') . '.csv"');

        $output = fopen('php://output', 'w');
        fputcsv($output, ['Project Code', 'Title', 'Domain', 'Team Name', 'Department', 'Guide', 'Status', 'Final Status', 'Created Date']);

        $stmt = $pdo->query("
            SELECT p.project_code, p.title, p.domain, t.team_name, d.code as dept_code,
                   u_guide.full_name as guide_name, p.status, p.final_submission_status, p.created_at
            FROM projects p
            JOIN teams t ON p.team_id = t.id
            JOIN departments d ON p.department_id = d.id
            LEFT JOIN guide_allocations ga ON p.id = ga.project_id AND ga.status = 'active'
            LEFT JOIN users u_guide ON ga.faculty_id = u_guide.id
            ORDER BY p.created_at DESC
        ");

        while ($row = $stmt->fetch()) {
            fputcsv($output, [
                Validator::sanitizeCsvCell($row['project_code']),
                Validator::sanitizeCsvCell($row['title']),
                Validator::sanitizeCsvCell($row['domain'] ?? 'N/A'),
                Validator::sanitizeCsvCell($row['team_name']),
                Validator::sanitizeCsvCell($row['dept_code']),
                Validator::sanitizeCsvCell($row['guide_name'] ?? 'Unassigned'),
                Validator::sanitizeCsvCell($row['status']),
                Validator::sanitizeCsvCell($row['final_submission_status']),
                Validator::sanitizeCsvCell($row['created_at'])
            ]);
        }
        fclose($output);
        Auth::logAudit('CSV_EXPORT_PROJECTS', 'reports', null, ['type' => 'projects_export']);
        exit;

    } elseif ($exportType === 'evaluations_export') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="evaluations_scores_report_' . date('Ymd_His') . '.csv"');

        $output = fopen('php://output', 'w');
        fputcsv($output, ['Round', 'Project Code', 'Project Title', 'Evaluator', 'Total Score', 'Submission Date']);

        $stmt = $pdo->query("
            SELECT rr.round_name, p.project_code, p.title, u.full_name as evaluator_name, e.total_score, e.submitted_at
            FROM evaluations e
            JOIN review_assignments ra ON e.review_assignment_id = ra.id
            JOIN review_rounds rr ON ra.review_round_id = rr.id
            JOIN projects p ON ra.project_id = p.id
            JOIN users u ON ra.evaluator_user_id = u.id
            ORDER BY e.submitted_at DESC
        ");

        while ($row = $stmt->fetch()) {
            fputcsv($output, [
                Validator::sanitizeCsvCell($row['round_name']),
                Validator::sanitizeCsvCell($row['project_code']),
                Validator::sanitizeCsvCell($row['title']),
                Validator::sanitizeCsvCell($row['evaluator_name']),
                Validator::sanitizeCsvCell((string)$row['total_score']),
                Validator::sanitizeCsvCell($row['submitted_at'])
            ]);
        }
        fclose($output);
        Auth::logAudit('CSV_EXPORT_EVALUATIONS', 'reports', null, ['type' => 'evaluations_export']);
        exit;

    } elseif ($exportType === 'audit_export') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="system_audit_logs_' . date('Ymd_His') . '.csv"');

        $stmt = $pdo->query("
            SELECT a.id, a.created_at, a.action, u.full_name, u.email, a.ip_address, a.entity_type, a.entity_id, a.details
            FROM audit_logs a
            LEFT JOIN users u ON a.user_id = u.id
            ORDER BY a.created_at ASC, a.id ASC
        ");
        $rows = $stmt->fetchAll();

        $output = fopen('php://output', 'w');
        // UTF-8 BOM for clean Excel compatibility
        fwrite($output, "\xEF\xBB\xBF");

        // Attractive Report Header Block
        fputcsv($output, ['CAPSTONE NEXUS - SYSTEM AUDIT LOGS REPORT'], ',', '"', '\\');
        fputcsv($output, ['Generated At', date('Y-m-d H:i:s'), 'Sort Order', 'Ascending (Oldest First)', 'Total Records', (string)count($rows)], ',', '"', '\\');
        fputcsv($output, [], ',', '"', '\\');

        // Column Headers
        fputcsv($output, ['Log ID', 'Timestamp', 'Action', 'Triggered By', 'User Email', 'IP Address', 'Entity Type', 'Entity ID', 'Details'], ',', '"', '\\');

        foreach ($rows as $row) {
            $formattedTime = !empty($row['created_at']) ? date('Y-m-d H:i:s', strtotime((string)$row['created_at'])) : 'N/A';

            $detailsText = '—';
            if (!empty($row['details'])) {
                $decoded = json_decode((string)$row['details'], true);
                if (is_array($decoded)) {
                    $parts = [];
                    foreach ($decoded as $k => $v) {
                        $valStr = is_scalar($v) ? (string)$v : json_encode($v);
                        $parts[] = $k . ': ' . $valStr;
                    }
                    $detailsText = implode(' | ', $parts);
                } else {
                    $detailsText = (string)$row['details'];
                }
                $detailsText = trim((string)preg_replace('/\s+/', ' ', $detailsText));
            }

            fputcsv($output, [
                Validator::sanitizeCsvCell('#' . (string)$row['id']),
                Validator::sanitizeCsvCell($formattedTime),
                Validator::sanitizeCsvCell((string)$row['action']),
                Validator::sanitizeCsvCell($row['full_name'] ?? 'System / Anonymous'),
                Validator::sanitizeCsvCell($row['email'] ?? 'N/A'),
                Validator::sanitizeCsvCell($row['ip_address'] ?? 'N/A'),
                Validator::sanitizeCsvCell($row['entity_type'] ?? 'N/A'),
                Validator::sanitizeCsvCell($row['entity_id'] !== null ? (string)$row['entity_id'] : '—'),
                Validator::sanitizeCsvCell($detailsText)
            ], ',', '"', '\\');
        }
        fclose($output);
        Auth::logAudit('CSV_EXPORT_AUDIT_LOGS', 'reports', null, ['type' => 'audit_export']);
        exit;
    }
}

// Display Web UI if not downloading CSV
$pageTitle = 'Institutional Capstone Reports';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="nexus-card" style="margin-bottom: 24px;">
    <div class="card-header-flex">
        <div>
            <h3>Official University Reports & Analytics Export</h3>
            <p style="font-size:0.85rem;color:var(--text-muted);margin-top:4px;">
                Download authorized CSV summaries for institutional accreditation, grade boards, and departmental records.
            </p>
        </div>
    </div>

    <div class="nexus-grid-4" style="margin-top:16px;">
        <div class="nexus-card" style="background:#0f172a;">
            <h4 style="font-size:1rem;color:#ffffff;margin-bottom:8px;">Capstone Projects Roster</h4>
            <p style="font-size:0.8rem;color:var(--text-muted);margin-bottom:16px;">
                Complete list of registered projects, teams, assigned faculty guides, and completion status.
            </p>
            <a href="reports.php?type=projects_export" class="btn btn-primary btn-sm" style="width:100%;">
                Download Projects CSV
            </a>
        </div>

        <div class="nexus-card" style="background:#0f172a;">
            <h4 style="font-size:1rem;color:#ffffff;margin-bottom:8px;">Evaluation & Marks Sheet</h4>
            <p style="font-size:0.8rem;color:var(--text-muted);margin-bottom:16px;">
                Consolidated rubric scores, review rounds, evaluator comments, and final marks breakdown.
            </p>
            <a href="reports.php?type=evaluations_export" class="btn btn-primary btn-sm" style="width:100%;">
                Download Scores CSV
            </a>
        </div>

        <div class="nexus-card" style="background:#0f172a;">
            <h4 style="font-size:1rem;color:#ffffff;margin-bottom:8px;">System Security Audit Trail</h4>
            <p style="font-size:0.8rem;color:var(--text-muted);margin-bottom:16px;">
                Chronological audit record of logins, proposal decisions, grade entries, and configuration changes.
            </p>
            <a href="reports.php?type=audit_export" class="btn btn-secondary btn-sm" style="width:100%;">
                Download Audit CSV
            </a>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
