<?php
/**
 * Capstone Nexus - Centralized MFA Workflow Manager (includes/mfa.php)
 */

declare(strict_types=1);

namespace CapstoneNexus\Security;

require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

use CapstoneNexus\Auth\Auth;
use CapstoneNexus\Config\Database;
use PDO;

class Mfa
{
    public static function isEnabled(PDO $pdo, int $userId): bool
    {
        $stmt = $pdo->prepare('SELECT mfa_enabled, mfa_secret_enc FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch();
        return $row && !empty($row['mfa_enabled']) && !empty($row['mfa_secret_enc']);
    }

    public static function verifyUserCode(PDO $pdo, int $userId, string $code): bool
    {
        $stmt = $pdo->prepare('SELECT mfa_enabled, mfa_secret_enc FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch();
        if (!$row || empty($row['mfa_enabled']) || empty($row['mfa_secret_enc'])) {
            return false;
        }
        $secret = Totp::decryptSecret((string)$row['mfa_secret_enc']);
        if (Totp::verifyCode($secret, $code)) {
            return true;
        }
        return Totp::verifyAndConsumeRecoveryCode($pdo, $userId, $code);
    }

    public static function enroll(PDO $pdo, int $userId, string $secret, string $initialCode): ?array
    {
        if (!Totp::verifyCode($secret, $initialCode)) {
            return null;
        }

        $enc = Totp::encryptSecret($secret);
        $recoveryCodes = Totp::generateRecoveryCodes(8);

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET mfa_enabled = TRUE, mfa_secret_enc = :enc, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
            ->execute([':enc' => $enc, ':id' => $userId]);
        $pdo->prepare('DELETE FROM mfa_recovery_codes WHERE user_id = :id')->execute([':id' => $userId]);

        $ins = $pdo->prepare('INSERT INTO mfa_recovery_codes (user_id, code_hash) VALUES (:id, :hash)');
        foreach ($recoveryCodes as $rc) {
            $ins->execute([':id' => $userId, ':hash' => password_hash($rc, PASSWORD_DEFAULT)]);
        }
        $pdo->commit();

        Auth::logAudit('MFA_ENROLLED', 'users', $userId, []);
        return $recoveryCodes;
    }

    public static function disable(PDO $pdo, int $userId, string $password): bool
    {
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);
        $hash = $stmt->fetchColumn();
        if (!$hash || !password_verify($password, (string)$hash)) {
            return false;
        }

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET mfa_enabled = FALSE, mfa_secret_enc = NULL, session_version = session_version + 1, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
            ->execute([':id' => $userId]);
        $pdo->prepare('DELETE FROM mfa_recovery_codes WHERE user_id = :id')->execute([':id' => $userId]);
        $pdo->commit();

        Auth::logAudit('MFA_DISABLED', 'users', $userId, []);
        return true;
    }

    public static function adminReset(PDO $pdo, int $targetUserId, int $adminId): void
    {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET mfa_enabled = FALSE, mfa_secret_enc = NULL, session_version = session_version + 1, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
            ->execute([':id' => $targetUserId]);
        $pdo->prepare('DELETE FROM mfa_recovery_codes WHERE user_id = :id')->execute([':id' => $targetUserId]);
        $pdo->commit();

        Auth::logAudit('MFA_ADMIN_RESET', 'users', $targetUserId, ['reset_by' => $adminId]);
    }
}

