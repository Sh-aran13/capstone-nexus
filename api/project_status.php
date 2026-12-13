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

$health = Functions::calculateProjectHealth($projectId);
echo json_encode(['success' => true, 'project_id' => $projectId, 'health' => $health]);
