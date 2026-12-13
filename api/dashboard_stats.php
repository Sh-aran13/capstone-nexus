<?php
/**
 * Capstone Nexus - Real-Time Dashboard Statistics JSON API (api/dashboard_stats.php)
 * Module 10: Real authorized database metrics for AJAX polling and KPI refreshes.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;

if (!Auth::check()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthenticated']);
    exit;
}

$user = Auth::user();
$role = $user['role_name'];
$userId = (int)$user['id'];

try {
    $pdo = Database::getConnection();
    $data = [];

    if ($role === 'admin') {
        $data['total_users'] = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        $data['total_projects'] = (int)$pdo->query("SELECT COUNT(*) FROM projects")->fetchColumn();
        $data['active_cycle'] = $pdo->query("SELECT name FROM academic_cycles WHERE is_active = TRUE LIMIT 1")->fetchColumn() ?: 'None';
    } elseif ($role === 'coordinator') {
        $data['pending_proposals'] = (int)$pdo->query("SELECT COUNT(*) FROM proposals WHERE status = 'pending'")->fetchColumn();
        $data['active_projects'] = (int)$pdo->query("SELECT COUNT(*) FROM projects WHERE status IN ('proposal_approved', 'in_progress', 'under_review')")->fetchColumn();
        $data['completed_evaluations'] = (int)$pdo->query("SELECT COUNT(*) FROM evaluations WHERE status = 'submitted'")->fetchColumn();
    } elseif ($role === 'faculty') {
        $stmtP = $pdo->prepare("SELECT COUNT(*) FROM guide_allocations WHERE faculty_id = :fid AND status = 'active'");
        $stmtP->execute([':fid' => $userId]);
        $data['supervised_projects'] = (int)$stmtP->fetchColumn();

        $stmtM = $pdo->prepare("
            SELECT COUNT(*) FROM milestones m
            JOIN guide_allocations ga ON m.project_id = ga.project_id
            WHERE ga.faculty_id = :fid AND ga.status = 'active' AND m.status = 'submitted'
        ");
        $stmtM->execute([':fid' => $userId]);
        $data['pending_submissions'] = (int)$stmtM->fetchColumn();
    } elseif ($role === 'student') {
        $stmtS = $pdo->prepare("
            SELECT p.id, p.status, p.final_submission_status
            FROM team_members tm
            JOIN teams t ON tm.team_id = t.id
            JOIN projects p ON t.id = p.team_id
            WHERE tm.student_id = :sid
            LIMIT 1
        ");
        $stmtS->execute([':sid' => $userId]);
        $prj = $stmtS->fetch();
        $data['project_status'] = $prj ? $prj['status'] : 'No Project';
        $data['final_status'] = $prj ? $prj['final_submission_status'] : 'None';
    } elseif ($role === 'evaluator') {
        $stmtE = $pdo->prepare("SELECT COUNT(*) FROM review_assignments WHERE evaluator_user_id = :eid AND status = 'assigned'");
        $stmtE->execute([':eid' => $userId]);
        $data['pending_reviews'] = (int)$stmtE->fetchColumn();
    }

    echo json_encode(['success' => true, 'role' => $role, 'metrics' => $data]);

} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to query database statistics']);
}
