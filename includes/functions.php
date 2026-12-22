<?php
/**
 * Capstone Nexus - Shared Helper Functions and Security Filters
 */

declare(strict_types=1);

namespace CapstoneNexus\Utils;

require_once __DIR__ . '/../config/database.php';
use CapstoneNexus\Config\Database;
use PDO;

class Functions {
    /**
     * Get base URL of the application.
     */
    public static function baseUrl(string $path = ''): string {
        if (!empty($_SERVER['HTTP_HOST'])) {
            $baseUrl = '';
        } else {
            $baseUrl = rtrim((string)Database::get('APP_URL', 'http://localhost:8000'), '/');
        }
        $path = ltrim($path, '/');
        return $path === '' ? $baseUrl : "{$baseUrl}/{$path}";
    }

    /**
     * Format a timestamp into human-readable date/time.
     */
    public static function formatDate(?string $datetime, string $format = 'M d, Y h:i A'): string {
        if (!$datetime) {
            return '—';
        }
        $timestamp = strtotime($datetime);
        return $timestamp ? date($format, $timestamp) : '—';
    }

    /**
     * Format file size in human readable units.
     */
    public static function formatBytes(int $bytes, int $precision = 2): string {
        $units = ['B', 'KB', 'MB', 'GB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= (1 << (10 * $pow));
        return round($bytes, $precision) . ' ' . $units[$pow];
    }

    /**
     * Calculate Project Health based on milestones, tasks, and deadlines.
     * Rules:
     * - 'On Track': No overdue milestones/tasks, milestone completion on or ahead of time.
     * - 'Needs Attention': 1-2 overdue tasks or approaching deadline without submission.
     * - 'Delayed': At least 1 overdue milestone or >2 overdue tasks.
     * - 'Insufficient Data': 0 milestones defined.
     */
    public static function calculateProjectHealth(int $projectId): array {
        try {
            $pdo = Database::getConnection();

            $stmtProj = $pdo->prepare("SELECT final_submission_status FROM projects WHERE id = :project_id LIMIT 1");
            $stmtProj->execute([':project_id' => $projectId]);
            $proj = $stmtProj->fetch();
            if ($proj && ($proj['final_submission_status'] ?? '') === 'accepted') {
                return [
                    'status' => 'Completed',
                    'badge'  => 'badge-success',
                    'color'  => '#10b981',
                    'reason' => 'Final defense submission has been accepted.'
                ];
            }

            // Fetch milestones count and overdue count
            $stmt = $pdo->prepare("
                SELECT 
                    COUNT(*) as total_milestones,
                    COUNT(*) FILTER (WHERE status = 'approved') as approved_milestones,
                    COUNT(*) FILTER (WHERE due_date < CURRENT_DATE AND status NOT IN ('approved', 'submitted')) as overdue_milestones
                FROM milestones
                WHERE project_id = :project_id
            ");
            $stmt->execute([':project_id' => $projectId]);
            $mStats = $stmt->fetch();

            if (!$mStats || (int)$mStats['total_milestones'] === 0) {
                return [
                    'status' => 'Insufficient Data',
                    'badge'  => 'badge-secondary',
                    'color'  => '#64748b',
                    'reason' => 'Milestones have not yet been defined for this project.'
                ];
            }

            $stmtTasks = $pdo->prepare("
                SELECT 
                    COUNT(*) as total_tasks,
                    COUNT(*) FILTER (WHERE t.status = 'done') as done_tasks,
                    COUNT(*) FILTER (WHERE t.due_date < CURRENT_DATE AND t.status != 'done') as overdue_tasks
                FROM tasks t
                JOIN milestones m ON t.milestone_id = m.id
                WHERE m.project_id = :project_id
            ");
            $stmtTasks->execute([':project_id' => $projectId]);
            $tStats = $stmtTasks->fetch();

            $overdueM = (int)($mStats['overdue_milestones'] ?? 0);
            $overdueT = (int)($tStats['overdue_tasks'] ?? 0);

            if ($overdueM > 0 || $overdueT >= 3) {
                return [
                    'status' => 'Delayed',
                    'badge'  => 'badge-danger',
                    'color'  => '#ef4444',
                    'reason' => "{$overdueM} overdue milestone(s) and {$overdueT} delayed tasks detected."
                ];
            } elseif ($overdueT > 0) {
                return [
                    'status' => 'Needs Attention',
                    'badge'  => 'badge-warning',
                    'color'  => '#f59e0b',
                    'reason' => "{$overdueT} task(s) past deadline require immediate action."
                ];
            } else {
                return [
                    'status' => 'On Track',
                    'badge'  => 'badge-success',
                    'color'  => '#10b981',
                    'reason' => 'All milestones and tasks are progressing within scheduled timelines.'
                ];
            }
        } catch (\Throwable $e) {
            return [
                'status' => 'Insufficient Data',
                'badge'  => 'badge-secondary',
                'color'  => '#64748b',
                'reason' => 'Unable to calculate health metric.'
            ];
        }
    }

    /**
     * Resolve the client's IP address, checking proxy headers and falling back
     * to the local machine's LAN IPv4 address when accessed via loopback.
     */
    public static function getClientIp(): string {
        $remoteAddr = trim((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
        $trustedRaw = (string)(\CapstoneNexus\Config\Database::get('TRUSTED_PROXIES', ''));
        $trustedProxies = array_filter(array_map('trim', explode(',', $trustedRaw)));

        $candidates = [];
        if ($trustedProxies && in_array($remoteAddr, $trustedProxies, true)) {
            if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                foreach (explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']) as $part) {
                    $candidates[] = trim($part);
                }
            }
            if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
                $candidates[] = trim((string)$_SERVER['HTTP_X_REAL_IP']);
            }
        }
        $candidates[] = $remoteAddr;

        $resolved = '127.0.0.1';
        foreach ($candidates as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                $resolved = $ip;
                break;
            }
        }

        if ($resolved === '::1' || $resolved === '127.0.0.1') {
            $host = gethostname();
            if ($host !== false) {
                $lanIp = gethostbyname($host);
                if ($lanIp !== $host && filter_var($lanIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $lanIp !== '127.0.0.1') {
                    return $lanIp;
                }
            }
            return '127.0.0.1';
        }

        return $resolved;
    }
}
