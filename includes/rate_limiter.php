<?php
/**
 * Capstone Nexus - Centralized Database-Backed Rate Limiter (includes/rate_limiter.php)
 * Prevents session-clearing bypasses across login, OTP, password reset, and API endpoints.
 */

declare(strict_types=1);

namespace CapstoneNexus\Security;

use CapstoneNexus\Config\Database;

class RateLimiter
{
    public static function check(string $scope, string $identifier, int $maxAttempts = 5, int $windowSeconds = 60): array
    {
        try {
            $pdo = Database::getConnection();
            $hash = hash('sha256', $scope . '|' . strtolower(trim($identifier)));

            $stmt = $pdo->prepare("
                SELECT attempts,
                       EXTRACT(EPOCH FROM (locked_until - CURRENT_TIMESTAMP))::INTEGER AS lock_remaining,
                       EXTRACT(EPOCH FROM (window_start + (:win || ' seconds')::INTERVAL - CURRENT_TIMESTAMP))::INTEGER AS window_remaining
                FROM rate_limits
                WHERE scope = :scope AND identifier_hash = :hash
                LIMIT 1
            ");
            $stmt->execute([':scope' => $scope, ':hash' => $hash, ':win' => (string)$windowSeconds]);
            $row = $stmt->fetch();

            if (!$row) {
                return ['allowed' => true, 'remaining' => 0];
            }

            if ($row['lock_remaining'] !== null && (int)$row['lock_remaining'] > 0) {
                return ['allowed' => false, 'remaining' => (int)$row['lock_remaining']];
            }

            if ((int)$row['window_remaining'] <= 0) {
                return ['allowed' => true, 'remaining' => 0];
            }

            if ((int)$row['attempts'] >= $maxAttempts) {
                $remaining = max(1, $windowSeconds - (time() - $windowStart));
                return ['allowed' => false, 'remaining' => $remaining];
            }

            return ['allowed' => true, 'remaining' => 0];
        } catch (\Throwable $e) {
            error_log('RateLimiter::check error: ' . $e->getMessage());
            // Fail closed on database error for security-sensitive rate-limit checks
            return ['allowed' => false, 'remaining' => 60];
        }
    }

    public static function hit(string $scope, string $identifier, int $maxAttempts = 5, int $windowSeconds = 60, int $lockSeconds = 60): void
    {
        try {
            $pdo = Database::getConnection();
            $hash = hash('sha256', $scope . '|' . strtolower(trim($identifier)));

            $stmt = $pdo->prepare("
                INSERT INTO rate_limits (scope, identifier_hash, attempts, window_start, locked_until)
                VALUES (:scope, :hash, 1, CURRENT_TIMESTAMP, NULL)
                ON CONFLICT (scope, identifier_hash) DO UPDATE SET
                    attempts = CASE
                        WHEN EXTRACT(EPOCH FROM (CURRENT_TIMESTAMP - rate_limits.window_start)) > :win THEN 1
                        ELSE rate_limits.attempts + 1
                    END,
                    window_start = CASE
                        WHEN EXTRACT(EPOCH FROM (CURRENT_TIMESTAMP - rate_limits.window_start)) > :win THEN CURRENT_TIMESTAMP
                        ELSE rate_limits.window_start
                    END,
                    locked_until = CASE
                        WHEN (CASE WHEN EXTRACT(EPOCH FROM (CURRENT_TIMESTAMP - rate_limits.window_start)) > :win THEN 1 ELSE rate_limits.attempts + 1 END) >= :max_att
                        THEN CURRENT_TIMESTAMP + (:lock_sec || ' seconds')::INTERVAL
                        ELSE NULL
                    END
            ");
            $stmt->execute([
                ':scope'    => $scope,
                ':hash'     => $hash,
                ':win'      => $windowSeconds,
                ':max_att'  => $maxAttempts,
                ':lock_sec' => $lockSeconds,
            ]);
        } catch (\Throwable $e) {
            error_log('RateLimiter::hit error: ' . $e->getMessage());
        }
    }

    public static function clear(string $scope, string $identifier): void
    {
        try {
            $pdo = Database::getConnection();
            $hash = hash('sha256', $scope . '|' . strtolower(trim($identifier)));
            $pdo->prepare('DELETE FROM rate_limits WHERE scope = :scope AND identifier_hash = :hash')
                ->execute([':scope' => $scope, ':hash' => $hash]);
        } catch (\Throwable $e) {
            error_log('RateLimiter::clear error: ' . $e->getMessage());
        }
    }
}
