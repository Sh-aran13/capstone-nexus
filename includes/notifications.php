<?php
/**
 * Capstone Nexus - In-App Notification Manager
 */

declare(strict_types=1);

namespace CapstoneNexus\Notifications;

require_once __DIR__ . '/../config/database.php';
use CapstoneNexus\Config\Database;
use PDO;

class NotificationManager {
    /**
     * Send a notification to a specific user.
     */
    public static function notify(int $userId, string $title, string $message, string $type = 'info', ?string $linkUrl = null): bool {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                INSERT INTO notifications (user_id, title, message, type, link_url, is_read)
                VALUES (:user_id, :title, :message, :type, :link_url, FALSE)
            ");
            return $stmt->execute([
                ':user_id'  => $userId,
                ':title'    => $title,
                ':message'  => $message,
                ':type'     => $type,
                ':link_url' => $linkUrl
            ]);
        } catch (\Throwable $e) {
            error_log("Failed to create notification: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Notify all members of a project team.
     */
    public static function notifyTeam(int $projectId, string $title, string $message, string $type = 'info', ?string $linkUrl = null): void {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT tm.student_id 
                FROM team_members tm
                JOIN projects p ON p.team_id = tm.team_id
                WHERE p.id = :project_id
            ");
            $stmt->execute([':project_id' => $projectId]);
            $members = $stmt->fetchAll(PDO::FETCH_COLUMN);
            foreach ($members as $studentId) {
                self::notify((int)$studentId, $title, $message, $type, $linkUrl);
            }
        } catch (\Throwable $e) {
            error_log("Failed to notify team: " . $e->getMessage());
        }
    }

    /**
     * Get unread notifications for a user.
     */
    public static function getUnread(int $userId, int $limit = 10): array {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT id, title, message, type, link_url, created_at
                FROM notifications
                WHERE user_id = :user_id AND is_read = FALSE
                ORDER BY created_at DESC
                LIMIT :limit
            ");
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Mark a specific notification as read.
     */
    public static function markAsRead(int $notificationId, int $userId): bool {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                UPDATE notifications 
                SET is_read = TRUE, read_at = CURRENT_TIMESTAMP
                WHERE id = :id AND user_id = :user_id
            ");
            return $stmt->execute([':id' => $notificationId, ':user_id' => $userId]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Mark all notifications as read for a user.
     */
    public static function markAllAsRead(int $userId): bool {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                UPDATE notifications 
                SET is_read = TRUE, read_at = CURRENT_TIMESTAMP
                WHERE user_id = :user_id AND is_read = FALSE
            ");
            return $stmt->execute([':user_id' => $userId]);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
