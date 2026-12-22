<?php
/**
 * Capstone Nexus - Project Health Status API (api/project_status.php)
 * Module 11: Real-time project health assessment and metric breakdowns.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Utils\Functions;

if (!Auth::check()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthenticated']);
    exit;
}

$projectId = (int)($_GET['project_id'] ?? 0);
if ($projectId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid or missing project_id']);
    exit;
}

$user = Auth::user();
$role = $user['role_name'];
$userId = (int)$user['id'];

$authorized = false;
if (in_array($role, ['admin', 'coordinator'], true)) {
    $authorized = true;
} else {
    $pdo = CapstoneNexus\Config\Database::getConnection();
    if ($role === 'student') {
        $stmt = $pdo->prepare("SELECT 1 FROM projects p JOIN team_members tm ON p.team_id = tm.team_id WHERE p.id = :pid AND tm.student_id = :uid LIMIT 1");
        $stmt->execute([':pid' => $projectId, ':uid' => $userId]);
        $authorized = (bool)$stmt->fetchColumn();
    } elseif ($role === 'faculty') {
        $stmt = $pdo->prepare("SELECT 1 FROM guide_allocations WHERE project_id = :pid AND faculty_id = :uid AND status = 'active' LIMIT 1");
        $stmt->execute([':pid' => $projectId, ':uid' => $userId]);
        $authorized = (bool)$stmt->fetchColumn();
    } elseif ($role === 'evaluator') {
        $stmt = $pdo->prepare("SELECT 1 FROM review_assignments WHERE project_id = :pid AND evaluator_id = :uid LIMIT 1");
        $stmt->execute([':pid' => $projectId, ':uid' => $userId]);
        $authorized = (bool)$stmt->fetchColumn();
    }
}

if (!$authorized) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Access denied for this project']);
    exit;
}

$health = Functions::calculateProjectHealth($projectId);
echo json_encode(['success' => true, 'project_id' => $projectId, 'health' => $health]);
