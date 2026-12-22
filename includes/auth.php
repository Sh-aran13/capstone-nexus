<?php
/**
 * Capstone Nexus - Authentication & Session Authority
 */

declare(strict_types=1);

namespace CapstoneNexus\Auth;

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/rate_limiter.php';

use CapstoneNexus\Config\Database;
use CapstoneNexus\Security\Csrf;
use CapstoneNexus\Security\RateLimiter;
use PDO;

class Auth {
    private static ?bool $sessionValidCache = null;

    public static function init(): void {
        if (session_status() === PHP_SESSION_NONE) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.cookie_httponly', '1');
            ini_set('session.cookie_samesite', 'Lax');
            if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
                ini_set('session.cookie_secure', '1');
            }
        }
        Csrf::initSession();
        require_once __DIR__ . '/security_headers.php';

        if (!empty($_SESSION['user_id'])) {
            $now = time();
            $lastActivity = (int)($_SESSION['last_activity'] ?? $now);
            $loginAt = (int)($_SESSION['login_at'] ?? $now);
            if (($now - $lastActivity) > 1800 || ($now - $loginAt) > 28800) {
                self::logout();
                return;
            }
            $_SESSION['last_activity'] = $now;
        }
    }

    public static function check(): bool {
        self::init();
        if (empty($_SESSION['user_id'])) {
            return false;
        }
        if (self::$sessionValidCache !== null) {
            return self::$sessionValidCache;
        }
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT status, session_version FROM users WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => (int)$_SESSION['user_id']]);
            $row = $stmt->fetch();
            $expectedVer = (int)($_SESSION['session_version'] ?? 1);
            if (!$row || $row['status'] !== 'active' || (int)$row['session_version'] !== $expectedVer) {
                self::logout();
                self::$sessionValidCache = false;
                return false;
            }
            self::$sessionValidCache = true;
            return true;
        } catch (\Throwable $e) {
            error_log('Auth::check session_version error: ' . $e->getMessage());
            self::$sessionValidCache = false;
            return false;
        }
    }

    public static function user(): ?array {
        self::init();
        if (!self::check()) {
            return null;
        }
        return [
            'id'           => $_SESSION['user_id'],
            'email'        => $_SESSION['user_email'],
            'name'         => $_SESSION['user_name'],
            'role_id'      => $_SESSION['user_role_id'],
            'role_name'    => $_SESSION['user_role_name'],
            'role_display' => $_SESSION['user_role_display'],
            'status'       => $_SESSION['user_status'] ?? 'active',
        ];
    }

    public static function id(): ?int {
        self::init();
        return $_SESSION['user_id'] ?? null;
    }

    public static function role(): ?string {
        self::init();
        return $_SESSION['user_role_name'] ?? null;
    }

    /**
     * Authenticate user with rate limiting check and session regeneration.
     */
    public static function attempt(string $email, string $password): array {
        self::init();

        require_once __DIR__ . '/functions.php';
        $ip = \CapstoneNexus\Utils\Functions::getClientIp();
        $rlKey = $ip . '|' . strtolower(trim($email));
        $rl = RateLimiter::check('login', $rlKey, 5, 60);
        if (!$rl['allowed']) {
            $remaining = (int)$rl['remaining'];
            return ['success' => false, 'error' => "Too many failed attempts. Please wait {$remaining} seconds before trying again."];
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT u.id, u.role_id, u.email, u.password_hash, u.full_name, u.status,
                       r.name as role_name, r.display_name as role_display
                FROM users u
                JOIN roles r ON u.role_id = r.id
                WHERE LOWER(u.email) = LOWER(:email)
                LIMIT 1
            ");
            $stmt->execute([':email' => trim($email)]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                RateLimiter::hit('login', $rlKey, 5, 60, 60);
                return ['success' => false, 'error' => 'Invalid email address or password.'];
            }

            if ($user['status'] !== 'active') {
                return ['success' => false, 'error' => "Account is {$user['status']}. Please contact the administrator."];
            }

            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET password_hash = :hash WHERE id = :id")
                    ->execute([':hash' => $newHash, ':id' => (int)$user['id']]);
            }

            // Successful authentication: Reset rate limiting & regenerate session
            RateLimiter::clear('login', $rlKey);
            session_regenerate_id(true);
            self::$sessionValidCache = true;

            $_SESSION['user_id'] = (int)$user['id'];
            $_SESSION['user_email'] = $user['email'];
            $_SESSION['user_name'] = $user['full_name'];
            $_SESSION['user_role_id'] = (int)$user['role_id'];
            $_SESSION['user_role_name'] = $user['role_name'];
            $_SESSION['user_role_display'] = $user['role_display'];
            $_SESSION['user_status'] = $user['status'];
            $_SESSION['session_version'] = (int)($user['session_version'] ?? 1);
            $_SESSION['login_at'] = time();
            $_SESSION['last_activity'] = time();

            // Log successful login
            self::logAudit('USER_LOGIN', 'users', (int)$user['id'], ['email' => $user['email'], 'role' => $user['role_name']]);

            return ['success' => true, 'role' => $user['role_name']];

        } catch (\Throwable $e) {
            error_log("Login error: " . $e->getMessage());
            return ['success' => false, 'error' => 'An internal authentication error occurred. Please verify database connection.'];
        }
    }

    /**
     * Validate credentials without creating an authenticated session (used for 2FA/OTP login).
     */
    public static function verifyCredentials(string $email, string $password): array {
        self::init();

        require_once __DIR__ . '/functions.php';
        $ip = \CapstoneNexus\Utils\Functions::getClientIp();
        $rlKey = $ip . '|' . strtolower(trim($email));
        $rl = RateLimiter::check('login', $rlKey, 5, 60);

        if (!$rl['allowed']) {
            $remaining = (int)$rl['remaining'];
            return [
                'success' => false,
                'locked' => true,
                'remaining' => $remaining,
                'error' => "Too many failed login attempts. Please wait {$remaining} seconds before trying again."
            ];
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT u.id, u.email, u.password_hash, u.full_name, u.status, u.role_id,
                       r.name as role_name, r.display_name as role_display
                FROM users u
                JOIN roles r ON u.role_id = r.id
                WHERE LOWER(u.email) = LOWER(:email)
                LIMIT 1
            ");
            $stmt->execute([':email' => trim($email)]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                RateLimiter::hit('login', $rlKey, 5, 60, 60);
                return ['success' => false, 'error' => 'Invalid email address or password.'];
            }

            if ($user['status'] !== 'active') {
                return ['success' => false, 'error' => 'Your account is currently ' . htmlspecialchars($user['status']) . '. Please contact the administrator.'];
            }

            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET password_hash = :hash WHERE id = :id")
                    ->execute([':hash' => $newHash, ':id' => (int)$user['id']]);
            }

            RateLimiter::clear('login', $rlKey);
            return ['success' => true, 'user' => $user];
        } catch (\Throwable $e) {
            error_log("Verify credentials error: " . $e->getMessage());
            return ['success' => false, 'error' => 'An internal authentication error occurred. Please verify database connection.'];
        }
    }

    /**
     * Finalize authenticated session after OTP verification.
     */
    public static function completeLogin(array $user): void {
        self::init();
        session_regenerate_id(true);
        self::$sessionValidCache = true;

        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_name'] = $user['full_name'];
        $_SESSION['user_role_id'] = (int)$user['role_id'];
        $_SESSION['user_role_name'] = $user['role_name'];
        $_SESSION['user_role_display'] = $user['role_display'];
        $_SESSION['user_status'] = $user['status'];
        $_SESSION['session_version'] = (int)($user['session_version'] ?? 1);
        $_SESSION['login_at'] = time();
        $_SESSION['last_activity'] = time();

        self::logAudit('USER_LOGIN', 'users', (int)$user['id'], ['email' => $user['email'], 'role' => $user['role_name']]);
    }

    /**
     * Terminate session and invalidate cookie.
     */
    public static function logout(): void {
        self::init();
        if (self::check()) {
            self::logAudit('USER_LOGOUT', 'users', (int)$_SESSION['user_id'], ['email' => $_SESSION['user_email'] ?? '']);
        }
        $_SESSION = [];
        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $params["path"], $params["domain"],
                $params["secure"], $params["httponly"]
            );
        }
        session_destroy();
    }

    /**
     * Enforce authentication and role permissions.
     * @param string|array $allowedRoles
     */
    public static function requireRole(string|array $allowedRoles, string $redirect = '../login.php'): void {
        self::init();
        if (!self::check()) {
            header("Location: {$redirect}?msg=unauthenticated");
            exit;
        }

        $roles = is_array($allowedRoles) ? $allowedRoles : [$allowedRoles];
        $currentRole = self::role();

        if (!in_array($currentRole, $roles, true)) {
            http_response_code(403);
            require_once __DIR__ . '/../includes/header.php';
            echo '<div class="nexus-card alert-card"><h2 style="color:var(--danger)">403 Access Denied</h2><p>You do not have authorization to view this resource. Your role is: <strong>' . htmlspecialchars($currentRole ?? 'none') . '</strong>.</p><a href="../' . htmlspecialchars($currentRole ?? 'login') . '/dashboard.php" class="btn btn-primary">Return to Your Dashboard</a></div>';
            require_once __DIR__ . '/../includes/footer.php';
            exit;
        }
    }

    /**
     * Audit log helper
     */
    public static function logAudit(string $action, ?string $entityType = null, ?int $entityId = null, array $details = []): void {
        try {
            $pdo = Database::getConnection();
            $userId = self::id();
            require_once __DIR__ . '/functions.php';
        $ip = \CapstoneNexus\Utils\Functions::getClientIp();
            $stmt = $pdo->prepare("
                INSERT INTO audit_logs (user_id, ip_address, action, entity_type, entity_id, details)
                VALUES (:user_id, :ip, :action, :entity_type, :entity_id, :details)
            ");
            $stmt->execute([
                ':user_id'     => $userId,
                ':ip'          => $ip,
                ':action'      => $action,
                ':entity_type' => $entityType,
                ':entity_id'   => $entityId,
                ':details'     => json_encode($details, JSON_UNESCAPED_SLASHES)
            ]);
        } catch (\Throwable $e) {
            error_log("Audit log failed: " . $e->getMessage());
        }
    }
}
