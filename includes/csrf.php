<?php
/**
 * Capstone Nexus - Session Management & CSRF Protection
 * Provides cryptographically secure anti-CSRF tokens and session security guards.
 */

declare(strict_types=1);

namespace CapstoneNexus\Security;

class Csrf {
    public const TOKEN_KEY = '_capstone_csrf_token';

    /**
     * Start secure session if not already active.
     */
    public static function initSession(): void {
        if (session_status() === PHP_SESSION_NONE) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            $cookieParams = [
                'lifetime' => 7200,
                'path'     => '/',
                'domain'   => '',
                'secure'   => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
                'httponly' => true,
                'samesite' => 'Lax'
            ];
            session_set_cookie_params($cookieParams);
            session_start();
        }
    }

    /**
     * Generate or return existing CSRF token.
     */
    public static function getToken(): string {
        self::initSession();
        if (empty($_SESSION[self::TOKEN_KEY])) {
            $_SESSION[self::TOKEN_KEY] = bin2hex(random_bytes(32));
        }
        return $_SESSION[self::TOKEN_KEY];
    }

    /**
     * Return hidden HTML input containing CSRF token.
     */
    public static function input(): string {
        $token = htmlspecialchars(self::getToken(), ENT_QUOTES, 'UTF-8');
        return '<input type="hidden" name="csrf_token" value="' . $token . '">';
    }

    /**
     * Validate request CSRF token against session token.
     */
    public static function validate(?string $token = null): bool {
        self::initSession();
        $submittedToken = $token ?? $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if (!$submittedToken || empty($_SESSION[self::TOKEN_KEY])) {
            return false;
        }
        return hash_equals($_SESSION[self::TOKEN_KEY], $submittedToken);
    }

    /**
     * Enforce CSRF check or terminate with 403 Forbidden.
     */
    public static function enforce(): void {
        if (!self::validate()) {
            http_response_code(403);
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error' => 'Invalid or expired CSRF security token. Please refresh the page.']);
            } else {
                echo '<!DOCTYPE html><html><head><title>403 Forbidden</title><style>body{font-family:sans-serif;padding:40px;background:#0f172a;color:#f8fafc;text-align:center;}a{color:#38bdf8;}</style></head><body><h1>403 Forbidden</h1><p>Security validation failed: Invalid or expired CSRF token.</p><p><a href="javascript:history.back()">Return to previous page</a></p></body></html>';
            }
            exit;
        }
    }
}
