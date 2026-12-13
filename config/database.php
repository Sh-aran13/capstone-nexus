<?php
/**
 * Capstone Nexus - Database Connection & Configuration Manager
 * Handles .env parsing and PDO PostgreSQL connection with robust error logging.
 */

declare(strict_types=1);

namespace CapstoneNexus\Config;

use PDO;
use PDOException;
use RuntimeException;

class Database {
    private static ?PDO $instance = null;
    private static array $env = [];

    /**
     * Load environment variables from .env if present, otherwise fallback to defaults.
     */
    public static function loadEnv(?string $path = null): void {
        if (!empty(self::$env)) {
            return;
        }

        $envFile = $path ?? dirname(__DIR__) . '/.env';
        if (file_exists($envFile) && is_readable($envFile)) {
            $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                if (str_contains($line, '=')) {
                    [$key, $value] = explode('=', $line, 2);
                    $key = trim($key);
                    $value = trim($value);
                    $value = trim($value, '"\'');
                    self::$env[$key] = $value;
                    if (!isset($_ENV[$key])) {
                        $_ENV[$key] = $value;
                    }
                }
            }
        }

        // Apply defaults
        self::$env['DB_HOST'] = self::$env['DB_HOST'] ?? $_ENV['DB_HOST'] ?? '127.0.0.1';
        self::$env['DB_PORT'] = self::$env['DB_PORT'] ?? $_ENV['DB_PORT'] ?? '5432';
        self::$env['DB_NAME'] = self::$env['DB_NAME'] ?? $_ENV['DB_NAME'] ?? 'capstone_nexus';
        self::$env['DB_USER'] = self::$env['DB_USER'] ?? $_ENV['DB_USER'] ?? 'postgres';
        self::$env['DB_PASS'] = self::$env['DB_PASS'] ?? $_ENV['DB_PASS'] ?? 'postgres';
        self::$env['APP_NAME'] = self::$env['APP_NAME'] ?? $_ENV['APP_NAME'] ?? 'Capstone Nexus';
        self::$env['APP_URL'] = self::$env['APP_URL'] ?? $_ENV['APP_URL'] ?? 'http://localhost:8000';
        self::$env['UPLOAD_DIR'] = self::$env['UPLOAD_DIR'] ?? $_ENV['UPLOAD_DIR'] ?? dirname(__DIR__) . '/storage/protected-uploads';
        self::$env['MAX_UPLOAD_SIZE_MB'] = (int)(self::$env['MAX_UPLOAD_SIZE_MB'] ?? $_ENV['MAX_UPLOAD_SIZE_MB'] ?? 15);
    }

    public static function get(string $key, mixed $default = null): mixed {
        self::loadEnv();
        return self::$env[$key] ?? $default;
    }

    /**
     * Get singleton PDO connection for PostgreSQL.
     */
    public static function getConnection(): PDO {
        if (self::$instance !== null) {
            return self::$instance;
        }

        self::loadEnv();

        $host = self::$env['DB_HOST'];
        $port = self::$env['DB_PORT'];
        $dbname = self::$env['DB_NAME'];
        $user = self::$env['DB_USER'];
        $password = self::$env['DB_PASS'];

        $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};options='--client_encoding=UTF8'";

        try {
            $pdo = new PDO($dsn, $user, $password, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            self::$instance = $pdo;
            return self::$instance;
        } catch (PDOException $e) {
            error_log("Database connection failure: " . $e->getMessage());
            throw new RuntimeException("Database connection failure. Please verify database service status and configuration.");
        }
    }

    /**
     * Utility to check if database is currently reachable.
     */
    public static function isConnected(): bool {
        try {
            self::getConnection();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
