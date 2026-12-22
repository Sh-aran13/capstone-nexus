<?php
/**
 * Capstone Nexus - Notifications JSON API
 * Handles polling for unread notifications and read status mutations.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/notifications.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Notifications\NotificationManager;

if (!Auth::check()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthenticated']);
    exit;
}

$user = Auth::user();
$userId = (int)$user['id'];
$action = $_GET['action'] ?? $_POST['action'] ?? 'unread';

switch ($action) {
    case 'unread':
        $notifications = NotificationManager::getUnread($userId, 10);
        echo json_encode(['success' => true, 'notifications' => $notifications]);
        break;

    case 'mark_read':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'error' => 'Method Not Allowed']);
            exit;
        }
        Csrf::enforce();
        $notifId = (int)($_POST['notification_id'] ?? 0);
        $ok = NotificationManager::markAsRead($notifId, $userId);
        echo json_encode(['success' => $ok]);
        break;

    case 'mark_all':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'error' => 'Method Not Allowed']);
            exit;
        }
        Csrf::enforce();
        $ok = NotificationManager::markAllAsRead($userId);
        echo json_encode(['success' => $ok]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid action parameter']);
        break;
}
